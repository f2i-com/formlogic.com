<?php

declare(strict_types=1);

namespace FormLogic\Services;

use FormLogic\Database\MySQLConnection;
use FormLogic\Database\SQLiteConnection;
use FormLogic\Models\Form;
use PDO;

class FormService
{
    /**
     * Names one state of a form's fields, for a save to say which one it started from. It isn't
     * updated_at, which moves with every submission to the form.
     */
    public static function fieldsRevision(array $fields): string
    {
        return substr(hash('sha256', (string) json_encode($fields)), 0, 16);
    }

    /**
     * A form's theme holds its logo and background image as data: URLs, kept small by the editor
     * (ThemeEditor.tsx), so a save and a pack of the form take this much. It goes out with every
     * list of forms. A form saved before the limit came down keeps what it has (FormController).
     */
    public const MAX_THEME_BYTES = 262144;

    /** Whether two decoded JSON values hold the same, in any order of keys and to the type. */
    public static function sameJson(mixed $left, mixed $right): bool
    {
        return self::keysSorted($left) === self::keysSorted($right);
    }

    private static function keysSorted(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        ksort($value);
        return array_map([self::class, 'keysSorted'], $value);
    }

    /**
     * Field-id slugs must not collide with the FormLogic expression prelude's globals
     * (a field id like "count"/"sum"/"format" would shadow that builtin in generated
     * expressions). The editor's EXPRESSION_GLOBAL_NAMES (ui/src/lib/utils.ts).
     */
    private const RESERVED_FIELD_IDS = [
        '__isArr', 'validators', 'format', 'compliance', 'finance', 'safety',
        'isEmpty', 'isNotEmpty', 'contains', 'sum', 'avg', 'count', 'value',
        // Field ids become sandbox globals. One that shadows a JavaScript global
        // breaks every expression on the form — `Object` as a field id makes the
        // context installer itself throw — and the validator's stated job is to
        // refuse ids that break scripting, not only the prelude's names.
        'globalThis', 'undefined', 'NaN', 'Infinity', 'eval', 'Object', 'Array',
        'Function', 'String', 'Number', 'Boolean', 'Symbol', 'BigInt', 'JSON',
        'Math', 'Date', 'RegExp', 'Error', 'Promise', 'Map', 'Set', 'WeakMap',
        'WeakSet', 'Reflect', 'Proxy', 'parseInt', 'parseFloat', 'isNaN',
        'isFinite', 'print', 'console', 'ctx',
    ];

    /**
     * Words of the expression language. Show-if rules and calculations are JavaScript expressions
     * with each answer a global named after its field: a field id that is one of these cannot be
     * read there (`class == "5A"` does not parse; `true`, `null` and `this` read the language's
     * value instead). The editor's EXPRESSION_RESERVED_WORDS (ui/src/lib/utils.ts); a test holds
     * the two lists, and RESERVED_FIELD_IDS with the editor's EXPRESSION_GLOBAL_NAMES, equal.
     *
     * Unlike RESERVED_FIELD_IDS these are not refused: fieldIdError() runs on every id of every
     * save, and forms made before the editor avoided them hold such ids (a field labelled Class
     * was given `class`); they keep saving, and imports and restores carry them. An id the server
     * makes itself (newFieldId) is never one of them.
     */
    private const EXPRESSION_RESERVED_WORDS = [
        'break', 'case', 'catch', 'class', 'const', 'continue', 'debugger', 'default', 'delete', 'do',
        'else', 'enum', 'export', 'extends', 'finally', 'for', 'function', 'if', 'import', 'in',
        'instanceof', 'new', 'return', 'super', 'switch', 'throw', 'try', 'typeof', 'var', 'void',
        'while', 'with',
        'true', 'false', 'null', 'this', 'undefined',
        'eval',
    ];

    /** A name the server never gives a field it names itself: refused (RESERVED_FIELD_IDS) or unreadable in an expression. */
    public static function isReservedFieldName(string $id): bool
    {
        return in_array($id, self::RESERVED_FIELD_IDS, true) || in_array($id, self::EXPRESSION_RESERVED_WORDS, true);
    }

    /**
     * The id for a new field with this label, as the editor names one (formStore.ts
     * generateFieldId): the label's slug (lower case, runs of anything but letters and digits as
     * '_', at most 32 characters; 'field' when nothing is left), '_' before a leading digit, and
     * '_1', '_2', ... after it until it is neither in $taken nor a reserved name.
     *
     * @param array<string, mixed> $taken ids already used on the form, as keys
     */
    public static function newFieldId(string $label, array $taken): string
    {
        $base = substr(trim(strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '_', $label)), '_'), 0, 32);
        if ($base === '') {
            $base = 'field';
        }
        if (ctype_digit($base[0])) {
            $base = '_' . $base;
        }
        $id = $base;
        for ($n = 1; isset($taken[$id]) || self::isReservedFieldName($id); $n++) {
            $id = $base . '_' . $n;
        }
        return $id;
    }

    /**
     * Validate an explicit, client-supplied field id against the same constraints the frontend
     * enforces — so API-created / imported forms can't introduce ids that break scripting,
     * json_extract paths, search, or exports. Returns an error message, or null if valid (or
     * empty, in which case the server generates one). Static so it's unit-testable without a DB.
     */
    public static function fieldIdError(string $id): ?string
    {
        if ($id === '') {
            return null; // server generates a safe id for empty values
        }
        if (strlen($id) > 64) {
            return "Field ID is too long (max 64): {$id}";
        }
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $id)) {
            return "Field ID must start with a letter or underscore and use only letters, numbers, and underscores: {$id}";
        }
        if (in_array($id, self::RESERVED_FIELD_IDS, true)) {
            return "Field ID is reserved and cannot be used: {$id}";
        }
        // The sandbox wrappers own the `__` prefix (and refuse such context keys).
        if (str_starts_with($id, '__')) {
            return "Field ID cannot start with two underscores (reserved for the runtime): {$id}";
        }
        return null;
    }

    private PDO $mysql;
    private SQLiteConnection $sqlite;
    private ?WebhookService $webhookService;
    private ?FileStorageService $fileStorageService;
    private StoreOpService $storeOps;
    private ?FormEncryptionService $formEncryption = null;

    /**
     * Legacy field-type aliases accepted from older/imported schemas, normalized to the
     * canonical types on BOTH read and write so old data never reaches the renderer
     * (which only knows the canonical set and would show "Field type not supported").
     */
    private const FIELD_TYPE_ALIASES = [
        'text' => 'short_text',
        'textarea' => 'long_text',
        // The word HTML and most other form tools use for a list to pick one from: what an AI
        // writing a form over MCP reaches for. Unmapped, the field was kept as "select", a type
        // nothing here draws.
        'select' => 'dropdown',
        // One tick box ("Done", "Follow-up required"). The diagram tool, three bundled packs and
        // a sample app write it, and no form screen drew it. It is the list of tick boxes with
        // one box in it: see checkboxProperties for the box it is given when it names none.
        'checkbox' => 'checkboxes',
        // Common AI/import synonyms for multi-section page dividers.
        'section_break' => 'section',
        'page_break' => 'section',
    ];

    /** Map a stored/inbound field type onto its canonical name (identity for current types). */
    public static function normalizeFieldType(string $type): string
    {
        return self::FIELD_TYPE_ALIASES[$type] ?? $type;
    }

    /** The one box a `checkbox` field has when it names none: ticked, the answer holds "yes". */
    public const CHECKBOX_YES = ['id' => 'yes', 'label' => 'Yes', 'value' => 'yes'];

    /**
     * A field's properties as its type is read: a `checkbox` (one tick box, see the aliases)
     * that names no option is given one, "Yes", or as a list of tick boxes it would have nothing
     * to tick. Every other type's properties are handed back as they came.
     *
     * @return array<string, mixed>|list<mixed>
     */
    public static function checkboxProperties(string $type, mixed $properties): array
    {
        $properties = is_array($properties) ? $properties : [];
        if ($type !== 'checkbox') return $properties;
        $options = is_array($properties['options'] ?? null) ? array_values(array_filter($properties['options'], 'is_array')) : [];
        if ($options !== []) return $properties;
        return ['options' => [self::CHECKBOX_YES]] + $properties;
    }

    /** The field types a form screen draws: the same list as `FieldType` in ui/src/types/form.ts. */
    public const FIELD_TYPES = [
        'short_text', 'long_text', 'email', 'phone', 'number', 'url', 'date', 'time', 'datetime', 'dropdown', 'multiple_choice',
        'checkboxes', 'rating', 'scale', 'file_upload', 'signature', 'section', 'statement', 'welcome_screen', 'thank_you', 'calculated',
        'linked_record', 'location', 'hidden',
    ];

    /**
     * Why a tool may not write a field of this type, or null when it may. A type no form screen
     * draws used to be stored as it came: the person filling in the form then met "Field type not
     * supported", and whoever made the form (an AI over MCP, most often) was never told.
     *
     * `$held` is the types the stored form already has, when it is a form being changed: a form
     * made before may hold a type outside the list, and a tool is not stopped from changing its
     * other fields for it. A NEW form is held to the list.
     *
     * @param list<string> $held
     */
    public static function fieldTypeProblem(mixed $type, array $held = []): ?string
    {
        if (!is_string($type) || trim($type) === '') {
            return 'has no type';
        }
        if (in_array($type, self::FIELD_TYPES, true) || isset(self::FIELD_TYPE_ALIASES[$type]) || in_array($type, $held, true)) {
            return null;
        }
        return 'has the type "' . mb_substr($type, 0, 40) . '", which is not a field type here. Use one of: ' . implode(', ', self::FIELD_TYPES);
    }

    /**
     * E2EE post-enable invariant (docs/E2EE_PRIVATE_FORMS_PLAN.md §9.1): a private
     * form can never GAIN a blocked field type (file_upload/camera until P4,
     * linked_record in v1) — the §9.1 preflight bans them at enable time and this
     * gate bans adding them afterwards (enforced on BOTH ends of the invariant).
     *
     * @throws PrivateFormEncryptedException
     */
    private function assertFieldsAllowedOnPrivate(string $formId, mixed $fields): void
    {
        if (!is_array($fields)) {
            return;
        }
        $this->formEncryption ??= new FormEncryptionService($this->mysql);
        if (!$this->formEncryption->isPrivate($formId)) {
            return;
        }
        foreach ($fields as $field) {
            $type = is_array($field) ? (string) ($field['type'] ?? '') : '';
            if (in_array($type, FormEncryptionService::BLOCKED_FIELD_TYPES, true)) {
                throw new PrivateFormEncryptedException(
                    "Field type '{$type}' is not available on private (end-to-end encrypted) forms (private_form_encrypted)."
                );
            }
        }
    }

    /**
     * The canonical sha256 over a fields array, matching how the client's
     * schemaJson is produced (JSON.stringify semantics: no slash/unicode
     * escaping) — the atomic-publish rule compares two of these to decide
     * whether the fields are changing (fieldsDifferFromSigned).
     *
     * @param array<mixed> $fields
     */
    private function canonicalFieldsHash(array $fields): string
    {
        return hash('sha256', (string) json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * A fields list in the shape this service keeps it: what getFormFields() hands back once
     * saveFormFields() has written it — the same ten keys in the same order, a missing text as
     * null, a missing order as the field's place in the list, and the list itself by that order.
     *
     * @param array<mixed> $fields
     * @return array<mixed>
     */
    private function fieldsAsStored(array $fields): array
    {
        $text = static fn (mixed $value): ?string => is_scalar($value) ? (string) $value : null;
        $stored = [];
        foreach ($fields as $index => $field) {
            if (!is_array($field)) {
                $stored[] = $field;
                continue;
            }
            $type = is_scalar($field['type'] ?? null) ? (string) $field['type'] : '';
            $keptType = self::normalizeFieldType($type);
            $stored[] = [
                'id' => $text($field['id'] ?? null),
                'type' => $keptType,
                'label' => $text($field['label'] ?? null),
                'description' => $text($field['description'] ?? null),
                'placeholder' => $text($field['placeholder'] ?? null),
                'required' => (bool) (int) ($field['required'] ?? false),
                'order' => (int) ($field['order'] ?? $index),
                'properties' => self::checkboxProperties($keptType, self::checkboxProperties($type, $field['properties'] ?? [])),
                'validation' => $field['validation'] ?? [],
                'conditionalLogic' => $field['conditionalLogic'] ?? null,
            ];
        }
        // Two fields of one order stay as they were written, as the store reads them back.
        usort($stored, static fn (mixed $a, mixed $b): int => (is_array($a) ? $a['order'] : PHP_INT_MAX) <=> (is_array($b) ? $b['order'] : PHP_INT_MAX));
        return $stored;
    }

    /**
     * Whether these fields are other than the ones the form's latest manifest was signed over.
     * Both lists are put in the stored shape first. The signed snapshot is the editor's own
     * JSON (its key order, no key for a value it does not have) and the fields of a save that
     * sends none are read back from the store, so comparing them as they come called the same
     * fields changed and refused the save with manifest_required.
     *
     * @param array<mixed> $fields
     */
    private function fieldsDifferFromSigned(string $formId, array $fields): bool
    {
        $this->formEncryption ??= new FormEncryptionService($this->mysql);
        $signed = $this->formEncryption->latestManifestSchemaFields($formId);
        return $signed === null
            || $this->canonicalFieldsHash($this->fieldsAsStored($fields)) !== $this->canonicalFieldsHash($this->fieldsAsStored($signed));
    }

    /**
     * Whether an update would give a form a script it does not have now: the question a private
     * form's save is refused on. The script the form already holds is not one. A form made private
     * while it had a script kept it (enabling did not look for one), and the editor sends the
     * form's script back with every title, settings and publish save, so refusing any script at
     * all refused every one of those for good. A script is never run on a private form; sending
     * the kept one back changes nothing, and sending an empty one clears it.
     *
     * @param array<string,mixed> $data
     */
    private static function givesAScript(array $data, mixed $kept): bool
    {
        $script = $data['logicScript'] ?? null;
        return is_string($script) && trim($script) !== '' && $script !== $kept;
    }

    public function __construct(MySQLConnection $mysql, SQLiteConnection $sqlite, ?WebhookService $webhookService = null, ?FileStorageService $fileStorageService = null)
    {
        $this->fileStorageService = $fileStorageService;
        $this->mysql = $mysql->getConnection();
        $this->sqlite = $sqlite;
        $this->webhookService = $webhookService;
        $this->storeOps = new StoreOpService($this->mysql);
    }

    /** The records of forms kept in an app's database, read where these forms' own databases are. */
    public function tableRecords(NativeAppService $native): NativeTableRecords
    {
        return new NativeTableRecords($this->mysql, $this->sqlite, $native);
    }

    /**
     * Get all forms for a user (or all if no user specified)
     * Supports both offset-based and cursor-based pagination.
     * Cursor-based: pass 'cursor' (updated_at|id) for efficient keyset pagination.
     */
    public function getAllForms(?string $userId = null, array $options = []): array
    {
        // is_private rides the SAME query (correlated EXISTS — no N+1): the forms
        // list marks end-to-end-encrypted forms with a lock icon (plan §16-P3).
        $sql = "SELECT forms.*, EXISTS(SELECT 1 FROM form_encryption fe WHERE fe.form_id = forms.id) AS is_private FROM forms";
        $params = [];
        $conditions = [];

        if ($userId) {
            $conditions[] = "user_id = :user_id";
            $params['user_id'] = $userId;
        }

        // Add status filter
        if (!empty($options['status'])) {
            $conditions[] = "status = :status";
            $params['status'] = $options['status'];
        }

        // Cursor-based pagination (keyset on updated_at DESC, id DESC)
        $cursor = $options['cursor'] ?? null;
        if ($cursor && is_string($cursor)) {
            $parts = explode('|', $cursor, 2);
            if (count($parts) === 2) {
                $conditions[] = "(updated_at < :cursor_date OR (updated_at = :cursor_date2 AND id < :cursor_id))";
                $params['cursor_date'] = $parts[0];
                $params['cursor_date2'] = $parts[0];
                $params['cursor_id'] = $parts[1];
            }
        }

        if (!empty($conditions)) {
            $sql .= " WHERE " . implode(" AND ", $conditions);
        }

        $sql .= " ORDER BY updated_at DESC, id DESC";

        // Pagination (clamp to safe ranges)
        $limit = max(1, min((int)($options['limit'] ?? 50), 1000));
        $sql .= " LIMIT :limit";

        // Offset only when not using cursor
        if (!$cursor) {
            $offset = max(0, (int)($options['offset'] ?? 0));
            $sql .= " OFFSET :offset";
        }

        $stmt = $this->mysql->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue('limit', (int)$limit, PDO::PARAM_INT);
        if (!$cursor) {
            $stmt->bindValue('offset', (int)$offset, PDO::PARAM_INT);
        }
        $stmt->execute();

        $includeFields = $options['includeFields'] ?? false;

        $forms = [];
        $backfillIds = [];
        $respBackfillIds = [];
        while ($row = $stmt->fetch()) {
            $isPrivate = !empty($row['is_private']);
            $form = Form::fromArray($row);
            // Only load fields from SQLite when explicitly requested (avoids N+1 for list views)
            if ($includeFields) {
                $form->fields = $this->getFormFields($form->id);
                $form->fieldCount = count($form->fields);
            } elseif ($form->fieldCount === 0) {
                // Backfill field_count for forms migrated before the column existed.
                // Only open a DB that already exists — don't materialize an empty
                // SQLite file for a field-less draft on this read path (mirrors the
                // response_count backfill below).
                try {
                    if ($this->sqlite->formDatabaseExists($form->id)) {
                        $count = (int)$this->sqlite->getFormDatabase($form->id)
                            ->query("SELECT COUNT(*) FROM fields")->fetchColumn();
                        if ($count > 0) {
                            $form->fieldCount = $count;
                            $backfillIds[$form->id] = $count;
                        }
                    }
                } catch (\Throwable $e) {
                    // SQLite DB may not exist yet for empty forms
                }
            }
            // Backfill response_count once for forms that predate the column (NULL =
            // not yet computed; 0 is a valid computed value). Only opens a per-form
            // SQLite DB that already exists (never resurrects one), and persists the
            // result so it runs at most once per form.
            if ($form->responseCount === null) {
                try {
                    $rcnt = $this->sqlite->formDatabaseExists($form->id)
                        ? (int)$this->sqlite->getFormDatabase($form->id)->query("SELECT COUNT(*) FROM responses")->fetchColumn()
                        : 0;
                    $form->responseCount = $rcnt;
                    $respBackfillIds[$form->id] = $rcnt;
                } catch (\Throwable $e) {
                    // Leave NULL; retry on the next list load.
                }
            }
            $out = $form->toArray();
            $out['isPrivate'] = $isPrivate;
            $forms[] = $out;
        }

        // Persist backfilled counts so this only happens once per form. Preserve
        // updated_at (forms.updated_at is ON UPDATE CURRENT_TIMESTAMP) — a one-time
        // count backfill must NOT rewrite every form's "Last Modified" time.
        if (!empty($backfillIds)) {
            $updateStmt = $this->mysql->prepare("UPDATE forms SET field_count = :cnt, updated_at = updated_at WHERE id = :id");
            foreach ($backfillIds as $id => $count) {
                $updateStmt->execute(['cnt' => $count, 'id' => $id]);
            }
        }
        if (!empty($respBackfillIds)) {
            $respUpdateStmt = $this->mysql->prepare("UPDATE forms SET response_count = :cnt, updated_at = updated_at WHERE id = :id");
            foreach ($respBackfillIds as $id => $count) {
                $respUpdateStmt->execute(['cnt' => $count, 'id' => $id]);
            }
        }

        return $forms;
    }

    /**
     * Get a single form by ID
     */
    public function getForm(string $formId): ?array
    {
        $stmt = $this->mysql->prepare("SELECT * FROM forms WHERE id = :id");
        $stmt->execute(['id' => $formId]);
        $row = $stmt->fetch();

        // The collation finds a row under other spellings of its id. Those are not this form: to
        // the file store each is another database, with no fields to check an answer against.
        if (!$row || $row['id'] !== $formId) {
            return null;
        }

        $form = Form::fromArray($row);
        $form->fields = $this->getFormFields($formId);
        $form->fieldCount = count($form->fields);

        return $form->toArray();
    }

    /** Who owns a form, from its row alone, so this works when the form's file doesn't. */
    public function ownerOf(string $formId): ?string
    {
        $stmt = $this->mysql->prepare("SELECT id, user_id FROM forms WHERE id = :id");
        $stmt->execute(['id' => $formId]);
        $row = $stmt->fetch();
        return $row && $row['id'] === $formId && $row['user_id'] !== null ? (string) $row['user_id'] : null;
    }

    /**
     * Batch getForm(): ONE MySQL IN-clause query for all the form rows (instead of one query per
     * form), then the usual per-form field load (fields live in each form's own SQLite database, so
     * they cannot be batched further). Each entry is built through the exact same
     * Form::fromArray → getFormFields → toArray path as getForm(), so per-form output is identical.
     *
     * @param string[] $formIds
     * @return array<string, array<string,mixed>> map of formId => form (missing ids are absent),
     *         ordered to match the (de-duplicated) input order.
     */
    public function getFormsByIds(array $formIds): array
    {
        $formIds = array_values(array_unique(array_filter($formIds, static fn ($id) => is_string($id) && $id !== '')));
        if (empty($formIds)) {
            return [];
        }

        $rowsById = [];
        foreach (array_chunk($formIds, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->mysql->prepare("SELECT * FROM forms WHERE id IN ($placeholders)");
            $stmt->execute($chunk);
            while ($row = $stmt->fetch()) {
                $rowsById[$row['id']] = $row;
            }
        }

        // Emit in input order (SQL IN gives no order guarantee) so callers that iterate the
        // map — e.g. field-map builders — behave exactly like the per-form getForm loop did.
        $map = [];
        foreach ($formIds as $fid) {
            if (!isset($rowsById[$fid])) {
                continue;
            }
            $form = Form::fromArray($rowsById[$fid]);
            $form->fields = $this->getFormFields($fid);
            $form->fieldCount = count($form->fields);
            $map[$fid] = $form->toArray();
        }
        return $map;
    }

    /**
     * Create a new form (or update if it already exists - for sync support)
     *
     * @param bool $keepsItsId this id comes from the bin, from a form this server already held. A
     *   separate argument because $data is a client's body on POST /api/forms.
     */
    public function createForm(array $data, bool $keepsItsId = false): array
    {
        $id = $data['id'] ?? $this->generateUuid();
        if (!is_string($id)) {
            throw new \InvalidArgumentException('Invalid form id');
        }
        self::assertText($data);
        $now = date('Y-m-d H:i:s');

        // Check if form already exists
        $existing = $this->getForm($id);
        if ($existing) {
            // Verify the current user owns this form before allowing update
            $userId = $data['userId'] ?? null;
            if (!$userId || ($existing['userId'] ?? null) !== $userId) {
                throw new \RuntimeException('A form with this ID already exists');
            }
            // This is the call that hands over a whole form, and a page that only had a row of the
            // forms list sent it with no fields: every question went. Emptying a form is an edit of
            // it (updateForm), so here an empty list says nothing about the fields.
            if (($data['fields'] ?? null) === [] && ($existing['fields'] ?? []) !== []) {
                unset($data['fields']);
            }
            return $this->updateForm($id, $data);
        }

        // Clients choose form ids, and an id goes into every URL of this form: it is one path
        // segment, never a path. That holds new ids to a format, and older ones keep working.
        if (!$keepsItsId && (!SQLiteConnection::isFormId($id) || str_replace('_', '', $id) === '')) {
            throw new \InvalidArgumentException('Invalid form id');
        }

        // Clients choose form ids (a form made offline keeps its id when it syncs), and a
        // deleted form's id is free while it sits in its owner's recycle bin. Taking it would
        // make a private form's restore fail for good: its id is baked into its encryption.
        if (isset($data['id'])) {
            $binned = $this->mysql->prepare("SELECT 1 FROM trash_items WHERE kind = 'form' AND original_id = :id AND user_id != :user LIMIT 1");
            $binned->execute(['id' => $id, 'user' => (string) ($data['userId'] ?? '')]);
            if ($binned->fetchColumn() !== false) {
                throw new \RuntimeException('A form with this ID already exists');
            }
            // Upload folders are named by the id's letters, digits and hyphens alone
            // (FileStorageService::folderName), so `team_intake` and `teamintake` would share one,
            // exports and deletion included. Compared by that rule itself, not by underscores only:
            // a new id has nothing else to lose, but older versions let the API choose ids such as
            // `survey.2026`, and `survey2026` would have taken that form's folder.
            $sameFolder = $this->mysql->prepare("SELECT 1 FROM forms WHERE REGEXP_REPLACE(id, '[^a-zA-Z0-9-]', '') = :folder LIMIT 1");
            $sameFolder->execute(['folder' => FileStorageService::folderName($id)]);
            if ($sameFolder->fetchColumn() !== false) {
                throw new \RuntimeException('A form with this ID already exists');
            }
        }

        // Cross-store saga (audit FL-DATA-001): the MySQL insert and the durable op
        // record commit atomically; the SQLite fields save follows, and a failure there
        // COMPENSATES (removes the metadata row + any SQLite file this call created) so
        // a half-created form — visible in lists but missing its fields — is never
        // exposed. Respect an already-open transaction (duplicateForm / pack imports).
        $sqliteExisted = $this->sqlite->formDatabaseExists($id);
        $ownTx = !$this->mysql->inTransaction();
        if ($ownTx) {
            $this->mysql->beginTransaction();
        }
        $opId = null;
        try {
            $opId = $this->storeOps->begin('form_create', 'form', $id, $data['userId'] ?? null, [
                'fieldCount' => count($data['fields'] ?? []),
            ]);

            $customScreen = $this->screenForStorage($data['customScreen'] ?? null);
            $stmt = $this->mysql->prepare("
                INSERT INTO forms (id, user_id, title, description, status, settings, theme, logic_script, logic_prompt, custom_screen, custom_screen_trust, custom_screen_provenance, custom_logic, icon, created_at, updated_at, ever_published_at)
                VALUES (:id, :user_id, :title, :description, :status, :settings, :theme, :logic_script, :logic_prompt, :custom_screen, :custom_screen_trust, :custom_screen_provenance, :custom_logic, :icon, :created_at, :updated_at, :ever_published_at)
            ");

            $stmt->execute([
                'id' => $id,
                'user_id' => $data['userId'] ?? null,
                'title' => $data['title'] ?? 'Untitled Form',
                'description' => $data['description'] ?? null,
                'status' => $data['status'] ?? 'draft',
                // E2EE (plan §7): a form CREATED already-published has publication
                // history from birth — it can never become private.
                'ever_published_at' => (($data['status'] ?? 'draft') === 'published') ? $now : null,
                'settings' => json_encode($data['settings'] ?? []),
                'theme' => json_encode($data['theme'] ?? []),
                'logic_script' => $data['logicScript'] ?? null,
                'logic_prompt' => $data['logicPrompt'] ?? null,
                'custom_screen' => !empty($customScreen) ? json_encode($customScreen) : null,
                'custom_screen_trust' => 'owner',
                'custom_screen_provenance' => !empty($customScreen) ? json_encode(['source' => 'owner']) : null,
                'custom_logic' => !empty($data['customLogic']) ? json_encode($data['customLogic']) : null,
                'icon' => $data['icon'] ?? null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($ownTx) {
                $this->mysql->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTx && $this->mysql->inTransaction()) {
                $this->mysql->rollBack();
            }
            // Two first saves of one id (an offline client syncing twice) both found it free, and
            // the key settles it. The one that lost is now the save that finds the form there.
            if ($ownTx && $e instanceof \PDOException && ($e->errorInfo[1] ?? null) === 1062 && $this->getForm($id) !== null) {
                return $this->createForm($data);
            }
            throw $e;
        }

        // Records may follow with no fields to have made the file (an old form's were all removed).
        if ($keepsItsId) {
            $this->sqlite->getFormDatabase($id, true);
        }

        // Create SQLite database and save fields
        if (!empty($data['fields'])) {
            try {
                $this->saveFormFields($id, $data['fields']);
            } catch (\Throwable $e) {
                try {
                    $delStmt = $this->mysql->prepare("DELETE FROM forms WHERE id = :id");
                    $delStmt->execute(['id' => $id]);
                    if (!$sqliteExisted) {
                        $this->sqlite->deleteFormDatabase($id);
                    }
                    $this->storeOps->finish($opId);
                } catch (\Throwable $compensationError) {
                    // Compensation itself failed — leave the op pending so the
                    // half-created form is operator-visible (reconcile report).
                    $this->storeOps->fail($opId, 'create compensation failed: ' . $compensationError->getMessage());
                    error_log("FormService::createForm — compensation failed for form {$id}: " . $compensationError->getMessage());
                }
                throw $e;
            }
        }

        $this->storeOps->finish($opId);
        return $this->getForm($id);
    }

    /**
     * Update an existing form.
     *
     * E2EE (enable-race + atomic-publish fixes): while the form's encryption row
     * is 'enabling', any field save or status change fails closed with 409
     * encryption_enabling. The optional `encryptionSchema` body key
     * ({schema:{schemaJson,schemaHash}, manifest:{signature,signerKeyId,
     * expiresAt:null}}) is verified against the requester's vault key and
     * applied in the SAME transaction as the field/status save; when the form
     * is private, its fields are changing vs the latest signed schema snapshot,
     * and it is published (or being published), the request MUST carry a valid
     * encryptionSchema — otherwise 409 manifest_required and nothing is saved.
     *
     * @throws EncryptionEnablingException|EncryptionRequestException|PrivateFormEncryptedException
     */
    /** Whether anyone could ever have answered this form. */
    public function everPublished(string $formId): bool
    {
        $stmt = $this->mysql->prepare("SELECT 1 FROM forms WHERE id = :id AND ever_published_at IS NOT NULL");
        $stmt->execute(['id' => $formId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Holds this form's checked saves to one at a time. Comparing what a save started from and
     * writing it are two steps, and two tabs saving together both passed the comparison, so the
     * later one took out the other's work. Null when the wait runs out.
     */
    public function holdFieldSaves(string $formId, int $waitSeconds = 10): ?string
    {
        $hold = 'formlogic_fields_' . substr(hash('sha256', $formId), 0, 40);
        $stmt = $this->mysql->prepare('SELECT GET_LOCK(:hold, :wait)');
        $stmt->execute(['hold' => $hold, 'wait' => $waitSeconds]);
        return (int) $stmt->fetchColumn() === 1 ? $hold : null;
    }

    public function releaseFieldSaves(string $hold): void
    {
        $stmt = $this->mysql->prepare('SELECT RELEASE_LOCK(:hold)');
        $stmt->execute(['hold' => $hold]);
        $stmt->closeCursor();
    }

    /** @param array<string, mixed> $data */
    private static function assertText(array $data): void
    {
        foreach (['title' => 'Form title', 'description' => 'Form description'] as $key => $label) {
            if (isset($data[$key]) && !is_string($data[$key])) {
                throw new \InvalidArgumentException($label . ' must be text');
            }
        }
    }

    public function updateForm(string $formId, array $data, ?string $actorUserId = null): ?array
    {
        // Check form exists
        $existing = $this->getForm($formId);
        if (!$existing) {
            return null;
        }

        self::assertText($data);
        $encryptionSchema = $data['encryptionSchema'] ?? null;
        unset($data['encryptionSchema']);
        $fieldsProvided = isset($data['fields']);
        $statusProvided = isset($data['status']);

        // ── E2EE gates (pre-write; re-checked under the forms-row lock below) ──
        $this->formEncryption ??= new FormEncryptionService($this->mysql);
        $encState = $this->formEncryption->encryptionState($formId);
        if ($fieldsProvided || $statusProvided || $encryptionSchema !== null) {
            if ($encState === 'enabling') {
                throw new EncryptionEnablingException();
            }
        }
        if ($encryptionSchema !== null && $encState === null) {
            throw new EncryptionRequestException('private_form_not_encrypted', 'This form is not a private form.', 404);
        }
        if ($encState === 'active' || $encState === 'enabling') {
            if (self::givesAScript($data, $existing['logicScript'] ?? null)) {
                throw new EncryptionRequestException(
                    'private_form_unsupported_feature',
                    'End-to-end encrypted private forms cannot use server-side onSubmit scripts.',
                    409
                );
            }
            if (array_key_exists('customScreen', $data)) {
                $incomingScreen = $this->screenForStorage($data['customScreen']);
                if (!empty($incomingScreen)) {
                    throw new EncryptionRequestException(
                        'private_form_unsupported_feature',
                        'End-to-end encrypted private forms cannot use custom screens.',
                        409
                    );
                }
            }
        }
        if (($fieldsProvided || ($statusProvided && ($data['status'] ?? null) === 'published')) && $encState === 'active') {
            $currentStatus = (string) ($existing['status'] ?? 'draft');
            $resultingStatus = $statusProvided ? (string) ($data['status'] ?? 'draft') : $currentStatus;
            // A save that sends no fields to a form already live has nothing new to sign: the
            // editor's title, settings and theme saves all carry the status the form has, and
            // each was refused here. The same rule as the check under the lock below.
            if ($resultingStatus === 'published' && ($fieldsProvided || $currentStatus !== 'published')) {
                $effectiveFields = $fieldsProvided ? $data['fields'] : ($existing['fields'] ?? $this->getFormFields($formId));
                $fieldsChanged = $this->fieldsDifferFromSigned($formId, $effectiveFields);
                if ($fieldsChanged && $encryptionSchema === null) {
                    throw new EncryptionRequestException(
                        'manifest_required',
                        'This private form is published and its fields changed — the save must carry a signed encryptionSchema (manifest_required).',
                        409
                    );
                }
            }
        }

        $updates = [];
        $params = ['id' => $formId];

        if (isset($data['title'])) {
            $updates[] = "title = :title";
            $params['title'] = $data['title'];
        }

        if (isset($data['description'])) {
            $updates[] = "description = :description";
            $params['description'] = $data['description'];
        }

        if (isset($data['status'])) {
            // Validate status transition
            $validTransitions = [
                'draft' => ['published', 'archived'],
                'published' => ['draft', 'archived'],
                'archived' => ['draft'],
            ];
            $currentStatus = $existing['status'] ?? 'draft';
            $newStatus = $data['status'];
            if ($newStatus !== $currentStatus) {
                $allowed = $validTransitions[$currentStatus] ?? [];
                if (!in_array($newStatus, $allowed, true)) {
                    throw new \InvalidArgumentException(
                        "Cannot transition from '{$currentStatus}' to '{$newStatus}'"
                    );
                }
            }

            $updates[] = "status = :status";
            $params['status'] = $newStatus;

            if ($newStatus === 'published' && $currentStatus !== 'published') {
                $updates[] = "published_at = :published_at";
                $params['published_at'] = date('Y-m-d H:i:s');
                // E2EE Private Forms (plan §7): durable publication history — set on
                // the FIRST publish only (COALESCE keeps the original stamp), never
                // cleared by unpublish/archive. The private-enable preflight requires
                // ever_published_at IS NULL, making the choice irreversible.
                $updates[] = "ever_published_at = COALESCE(ever_published_at, :ever_published_at)";
                $params['ever_published_at'] = date('Y-m-d H:i:s');
            }
        }

        if (isset($data['settings'])) {
            $updates[] = "settings = :settings";
            $params['settings'] = json_encode($data['settings']);
        }

        if (isset($data['theme'])) {
            $updates[] = "theme = :theme";
            $params['theme'] = json_encode($data['theme']);
        }

        if (array_key_exists('logicScript', $data)) {
            $updates[] = "logic_script = :logic_script";
            $params['logic_script'] = $data['logicScript'];
        }

        if (array_key_exists('logicPrompt', $data)) {
            $updates[] = "logic_prompt = :logic_prompt";
            $params['logic_prompt'] = $data['logicPrompt'];
        }

        if (array_key_exists('customScreen', $data)) {
            $customScreen = $this->screenForStorage($data['customScreen']);
            $current = $this->screenForStorage($existing['customScreen'] ?? null);
            // Re-stamp trust ONLY when the screen body actually changes (the same
            // rule AppService already applies). The key rides along in whole-form
            // PUTs — the offline sync, chat/MCP update_form round trips — and an
            // UNCHANGED pack-installed screen was being promoted from 'untrusted'
            // to 'owner', handing unreviewed third-party code the full record and
            // connector SDK without a single byte of it changing.
            $changed = (empty($customScreen)) !== (empty($current))
                || (!empty($customScreen) && !empty($current) && $customScreen != $current);
            if ($changed) {
                $updates[] = "custom_screen = :custom_screen";
                $params['custom_screen'] = !empty($customScreen) ? json_encode($customScreen) : null;
                $updates[] = "custom_screen_trust = 'owner'";
                $updates[] = "custom_screen_provenance = :custom_screen_provenance";
                $params['custom_screen_provenance'] = !empty($customScreen) ? json_encode(['source' => 'owner']) : null;
            }
        }

        if (array_key_exists('customLogic', $data)) {
            $updates[] = "custom_logic = :custom_logic";
            $params['custom_logic'] = !empty($data['customLogic']) ? json_encode($data['customLogic']) : null;
        }

        if (array_key_exists('icon', $data)) {
            $updates[] = "icon = :icon";
            $params['icon'] = $data['icon'];
        }

        // Cross-store saga (audit FL-DATA-001): SQLite fields first, MySQL metadata
        // second, under a durable op record. Fields-first means a fields failure leaves
        // the MySQL row untouched (previously title/settings committed and the fields
        // silently didn't); a MySQL failure AFTER the fields saved compensates by
        // restoring the previous fields, so the update applies all-or-nothing.
        // E2EE: refuse blocked field types on a private form BEFORE any store write
        // (the preflight bans them at enable; this bans adding them afterwards).
        if ($fieldsProvided) {
            $this->assertFieldsAllowedOnPrivate($formId, $data['fields']);
        }
        $opId = null;
        if ($fieldsProvided || !empty($updates)) {
            $opId = $this->storeOps->begin('form_update', 'form', $formId, $existing['userId'] ?? null, [
                'fields' => $fieldsProvided,
                'metadata' => !empty($updates),
            ]);
        }

        $ownTx = !$this->mysql->inTransaction();
        if ($ownTx) {
            $this->mysql->beginTransaction();
        }
        try {
            // Serialize against a concurrent enable: FormEncryptionService::enable
            // holds the same forms-row lock from preflight to commit, so a publish/
            // field save can never interleave between its check and its writes.
            $lockStmt = $this->mysql->prepare('SELECT status, logic_script FROM forms WHERE id = :id FOR UPDATE');
            $lockStmt->execute(['id' => $formId]);
            $lockedRow = $lockStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $lockedStatus = (string) (($lockedRow['status'] ?? null) ?: ($existing['status'] ?? 'draft'));

            // Re-read authoritative encryption state inside the lock (bypassing process cache)
            // so a concurrent enable() commit cannot race past pre-lock E2EE invariant checks.
            FormEncryptionService::invalidateCache($formId);
            $lockedEncState = $this->formEncryption->encryptionState($formId);
            if (($fieldsProvided || $statusProvided || $encryptionSchema !== null) && $lockedEncState === 'enabling') {
                throw new EncryptionEnablingException();
            }
            if ($lockedEncState === 'active' || $lockedEncState === 'enabling') {
                if (self::givesAScript($data, $lockedRow['logic_script'] ?? null)) {
                    throw new EncryptionRequestException(
                        'private_form_unsupported_feature',
                        'End-to-end encrypted private forms cannot use server-side onSubmit scripts.',
                        409
                    );
                }
                if (array_key_exists('customScreen', $data)) {
                    $incomingScreen = $this->screenForStorage($data['customScreen']);
                    if (!empty($incomingScreen)) {
                        throw new EncryptionRequestException(
                            'private_form_unsupported_feature',
                            'End-to-end encrypted private forms cannot use custom screens.',
                            409
                        );
                    }
                }
                if ($fieldsProvided) {
                    $this->assertFieldsAllowedOnPrivate($formId, $data['fields']);
                }
            }
            if ($lockedEncState === 'active') {
                $resultingStatus = $statusProvided ? (string) ($data['status'] ?? 'draft') : $lockedStatus;
                if ($resultingStatus === 'published' && ($fieldsProvided || $lockedStatus !== 'published')) {
                    $effectiveFields = $fieldsProvided ? $data['fields'] : $this->getFormFields($formId);
                    $fieldsChanged = $this->fieldsDifferFromSigned($formId, $effectiveFields);
                    if ($fieldsChanged && $encryptionSchema === null) {
                        throw new EncryptionRequestException(
                            'manifest_required',
                            'This private form is published and its fields changed — the save must carry a signed encryptionSchema (manifest_required).',
                            409
                        );
                    }
                }
            }

            // Update fields in SQLite if provided
            if ($fieldsProvided) {
                $this->saveFormFields($formId, $data['fields']);
            }

            if (!empty($updates)) {
                $updates[] = "updated_at = :updated_at";
                $params['updated_at'] = date('Y-m-d H:i:s');

                $sql = "UPDATE forms SET " . implode(', ', $updates) . " WHERE id = :id";
                $stmt = $this->mysql->prepare($sql);
                $stmt->execute($params);
            }

            // Atomic publish (enable-race fix): the signed schema version + manifest
            // land in the SAME transaction as the field/status save — a fields change
            // on a published private form can never commit without its new manifest.
            if ($encryptionSchema !== null) {
                $this->formEncryption->applySchemaPublishInTx(
                    $formId,
                    $actorUserId ?? (string) ($existing['userId'] ?? ''),
                    $encryptionSchema
                );
            }

            if ($ownTx) {
                $this->mysql->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTx && $this->mysql->inTransaction()) {
                $this->mysql->rollBack();
            }
            if ($fieldsProvided) {
                // Restore the pre-update fields (idempotent: if the new fields never
                // committed this simply rewrites the old ones) so neither store holds a
                // partial update. field_count re-syncs inside saveFormFields.
                try {
                    $this->saveFormFields($formId, $existing['fields'] ?? []);
                    $this->storeOps->finish($opId);
                } catch (\Throwable $compensationError) {
                    $this->storeOps->fail($opId, 'update compensation failed: ' . $compensationError->getMessage());
                    error_log("FormService::updateForm — field restore failed for form {$formId}: " . $compensationError->getMessage());
                }
            } else {
                // Single-store (MySQL) failure — nothing committed, nothing pending.
                $this->storeOps->finish($opId);
            }
            throw $e;
        }

        $this->storeOps->finish($opId);

        $updatedForm = $this->getForm($formId);

        // Dispatch webhook when form is published (strip sensitive internal fields)
        if ($this->webhookService !== null && isset($data['status']) && $data['status'] === 'published' && $existing['status'] !== 'published' && $updatedForm) {
            $webhookPayload = $updatedForm;
            unset($webhookPayload['logicScript'], $webhookPayload['logicPrompt']);
            $this->webhookService->dispatch($formId, 'form.published', $webhookPayload);
        }

        return $updatedForm;
    }

    public function packJournal(string $lock, NativeAppService $native, HostedAppService $hosting): PackInstallJournal
    {
        return new PackInstallJournal($this->mysql, $lock, $this->sqlite, $native, $hosting);
    }

    /**
     * Delete a form — a durable cross-store saga (audit FL-DATA-001).
     *
     * The delete intent (store_ops row) commits in the SAME transaction as the metadata
     * removal, then the on-disk stores (per-form SQLite DB, uploads dir) are removed and
     * VERIFIED. Success is only reported when every store agrees; a disk failure leaves
     * the pending op as the durable, retryable record (re-issued delete, account-erasure
     * resume, or bin/reconcile.php --fix all complete it) and throws
     * FormDeletionIncompleteException instead of faking success — previously this path
     * logged the failure and returned true, silently leaving deleted-form responses
     * (PII) on disk while account erasure trusted the result and dropped the owner.
     *
     * @return bool false when the form doesn't exist (and no deletion is pending)
     * @throws FormDeletionIncompleteException metadata removed but disk cleanup incomplete
     */
    public function deleteForm(string $formId): bool
    {
        // Resume path: a previous attempt already removed the metadata row but its disk
        // cleanup failed — the pending op IS the deletion; finish the disk phase.
        $pendingOp = $this->storeOps->pendingForEntity('form', $formId, 'form_delete');
        $opId = $pendingOp['id'] ?? null;

        if ($opId === null) {
            $ownTx = !$this->mysql->inTransaction();
            if ($ownTx) {
                $this->mysql->beginTransaction();
            }
            try {
                // Lock the row so a concurrent delete of the same form serializes here.
                $ownerStmt = $this->mysql->prepare("SELECT user_id FROM forms WHERE id = :id FOR UPDATE");
                $ownerStmt->execute(['id' => $formId]);
                $ownerRow = $ownerStmt->fetch();

                if ($ownerRow === false) {
                    if ($ownTx) {
                        $this->mysql->commit();
                    }
                    // No metadata row and no pending deletion: report "not found", but
                    // keep the legacy best-effort sweep of stray on-disk artifacts
                    // (e.g. SQLite files left by a rolled-back pack import).
                    $this->runFormDiskCleanup($formId);
                    return false;
                }

                // Durable delete intent, atomic with the metadata removal: if we crash
                // after this commit, the op row survives as the resumable record.
                $opId = $this->storeOps->begin('form_delete', 'form', $formId, $ownerRow['user_id'] ?? null);

                // Clean up response_links referencing this form (no FK cascade on this table)
                $linkStmt = $this->mysql->prepare("DELETE FROM response_links WHERE source_form_id = :id1 OR target_form_id = :id2");
                $linkStmt->execute(['id1' => $formId, 'id2' => $formId]);

                // Delete from MySQL (cascades to related tables)
                $stmt = $this->mysql->prepare("DELETE FROM forms WHERE id = :id");
                $stmt->execute(['id' => $formId]);

                if ($ownTx) {
                    $this->mysql->commit();
                }
            } catch (\Throwable $e) {
                if ($ownTx && $this->mysql->inTransaction()) {
                    $this->mysql->rollBack();
                }
                throw $e;
            }
        }

        // Disk phase — idempotent and verified.
        $errors = $this->runFormDiskCleanup($formId);
        if (empty($errors)) {
            // The entity is verifiably gone from every store; any older pending op
            // about it (e.g. a crashed create) is moot too.
            $this->storeOps->finishAllForEntity('form', $formId);
            return true;
        }

        $this->storeOps->fail($opId, implode('; ', $errors));
        throw new FormDeletionIncompleteException(
            "Form metadata was deleted, but stored data could not be fully removed (" . implode('; ', $errors) . "). "
            . "The deletion is recorded and will be retried — retry the delete or run bin/reconcile.php --fix."
        );
    }

    /**
     * Remove and VERIFY the form's on-disk stores (per-form SQLite DB + uploads dir).
     *
     * @return string[] human-readable failures; empty = both stores verified clean
     */
    private function runFormDiskCleanup(string $formId): array
    {
        $errors = [];

        try {
            if (!$this->sqlite->deleteFormDatabase($formId)) {
                $errors[] = 'per-form SQLite database still present';
            }
        } catch (\Throwable $e) {
            $errors[] = 'SQLite delete failed: ' . $e->getMessage();
        }

        if ($this->fileStorageService !== null) {
            try {
                $this->fileStorageService->deleteFormFiles($formId);
            } catch (\Throwable $e) {
                // Verification below decides — deleteFormFiles failures are otherwise silent.
            }
            if (!$this->fileStorageService->formFilesRemoved($formId)) {
                $errors[] = 'uploaded-files directory still present';
            }
        }

        return $errors;
    }

    /**
     * Resume a deletion whose metadata row is already gone but whose disk cleanup is
     * still pending — reachable from DELETE /api/forms/{id} after the row vanished, so
     * the owner can self-serve the retry instead of dead-ending on a 404.
     *
     * @return bool|null null = no pending deletion owned by $userId (caller 404s);
     *                   true = cleanup completed; false = still failing (caller 503s)
     */
    public function resumePendingDeletion(string $formId, string $userId): ?bool
    {
        try {
            $op = $this->storeOps->pendingForEntity('form', $formId, 'form_delete');
        } catch (\Throwable $e) {
            return null;
        }
        if ($op === null || (string) ($op['user_id'] ?? '') !== $userId) {
            return null;
        }

        $errors = $this->runFormDiskCleanup($formId);
        if (empty($errors)) {
            $this->storeOps->finishAllForEntity('form', $formId);
            return true;
        }
        $this->storeOps->fail($op['id'], implode('; ', $errors));
        return false;
    }

    /**
     * Retry every pending form-deletion cleanup (optionally one user's) — the account-
     * erasure resume path and the reconcile --fix repair.
     *
     * @return array{retried:int, completed:int, stillPending:int}
     */
    public function retryPendingCleanup(?string $userId = null): array
    {
        $retried = 0;
        $completed = 0;
        foreach ($this->storeOps->listPending('form_delete', $userId) as $op) {
            $retried++;
            $errors = $this->runFormDiskCleanup((string) $op['entity_id']);
            if (empty($errors)) {
                $this->storeOps->finishAllForEntity('form', (string) $op['entity_id']);
                $completed++;
            } else {
                $this->storeOps->fail($op['id'], implode('; ', $errors));
            }
        }
        return [
            'retried' => $retried,
            'completed' => $completed,
            'stillPending' => $retried - $completed,
        ];
    }

    /**
     * Pending cross-store ops attributed to a user — account erasure must retain the
     * owner while this is non-zero (disk PII may still exist for their deleted forms).
     */
    public function pendingCleanupCount(?string $userId = null): int
    {
        return $userId === null
            ? $this->storeOps->countPending()
            : $this->storeOps->countPendingForUser($userId);
    }

    /**
     * Duplicate a form
     */
    public function duplicateForm(string $formId, ?string $userId = null): ?array
    {
        // Use transaction with row lock to prevent race conditions
        // (source form deleted/modified between read and copy)
        $this->mysql->beginTransaction();
        try {
            // Lock the source row to prevent concurrent deletion
            $stmt = $this->mysql->prepare("SELECT * FROM forms WHERE id = :id FOR UPDATE");
            $stmt->execute(['id' => $formId]);
            $row = $stmt->fetch();
            if (!$row) {
                $this->mysql->rollBack();
                return null;
            }

            $original = $this->getForm($formId);
            if (!$original) {
                $this->mysql->rollBack();
                return null;
            }

            $newId = $this->generateUuid();

            // Create new form with copied data
            $idMapping = [];
            $newFields = $this->generateDuplicateFieldIds($original['fields'], $idMapping);

            // Update expressions and scripts that reference old field IDs
            if (!empty($idMapping)) {
                foreach ($newFields as &$field) {
                    // Update conditional logic expressions
                    if (!empty($field['conditionalLogic']['expression'])) {
                        $field['conditionalLogic']['expression'] = $this->replaceFieldIds(
                            $field['conditionalLogic']['expression'], $idMapping
                        );
                    }
                    // Update calculation expressions
                    if (!empty($field['properties']['calculationExpression'])) {
                        $field['properties']['calculationExpression'] = $this->replaceFieldIds(
                            $field['properties']['calculationExpression'], $idMapping
                        );
                    }
                }
                unset($field);
            }

            // Update logic script with new field IDs
            $logicScript = $original['logicScript'] ?? null;
            if ($logicScript && !empty($idMapping)) {
                $logicScript = $this->replaceFieldIds($logicScript, $idMapping);
            }

            // The table an app keeps the original's records in is the original's: a copy that kept
            // the link listed those records as its own, and clearing the copy cleared them.
            $settings = is_array($original['settings'] ?? null) ? $original['settings'] : [];
            unset($settings['nativeTableBinding']);

            $screen = is_array($original['customScreen'] ?? null) ? $original['customScreen'] : null;
            $newData = [
                'id' => $newId,
                'userId' => $userId ?? $original['userId'],
                'title' => mb_substr($original['title'], 0, 248) . ' (Copy)',
                'description' => $original['description'],
                'status' => 'draft',
                'settings' => $settings,
                'theme' => $original['theme'],
                'logicScript' => $logicScript,
                'logicPrompt' => $original['logicPrompt'] ?? null,
                'icon' => $original['icon'] ?? null,
                'customScreen' => $screen === null ? null : $this->copyNamingTheNewForm($screen, $formId, $newId, $idMapping),
                'customLogic' => is_array($original['customLogic'] ?? null)
                    ? $this->copyNamingTheNewForm($original['customLogic'], $formId, $newId, $idMapping)
                    : null,
                'fields' => $newFields,
            ];

            $result = $this->createForm($newData);
            // createForm marks a screen as the owner's own work. A copy of someone else's keeps
            // the limits the original runs under.
            $trust = $screen['_trust'] ?? 'owner';
            if ($result && $trust !== 'owner' && in_array($trust, ['verified', 'untrusted'], true)) {
                $this->setCustomScreenTrust($newId, $trust, is_array($screen['_provenance'] ?? null) ? $screen['_provenance'] : []);
                $result = $this->getForm($newId) ?? $result;
            }
            $this->mysql->commit();
            return $result;
        } catch (\Exception $e) {
            $this->mysql->rollBack();
            throw $e;
        }
    }

    /**
     * Get form fields from SQLite
     */
    private function getFormFields(string $formId): array
    {
        if (!$this->sqlite->formDatabaseExists($formId)) {
            return [];
        }

        $db = $this->sqlite->getFormDatabase($formId);
        $stmt = $db->query("SELECT * FROM fields ORDER BY field_order ASC");

        $fields = [];
        while ($row = $stmt->fetch()) {
            $fields[] = [
                'id' => $row['id'],
                'type' => self::normalizeFieldType((string) $row['type']),
                'label' => $row['label'],
                'description' => $row['description'],
                'placeholder' => $row['placeholder'],
                'required' => (bool)$row['required'],
                'order' => (int)$row['field_order'],
                'properties' => self::checkboxProperties((string) $row['type'], json_decode($row['properties'] ?? '{}', true)),
                'validation' => json_decode($row['validation'] ?? '[]', true),
                'conditionalLogic' => json_decode($row['conditional_logic'] ?? 'null', true),
            ];
        }

        return $fields;
    }

    /**
     * Save form fields to SQLite
     */
    private function saveFormFields(string $formId, array $fields): void
    {
        // Explicit field IDs supplied by the client must be unique among themselves.
        $explicitIds = array_values(array_filter(
            array_column($fields, 'id'),
            static fn($id) => $id !== null && $id !== ''
        ));
        if (count($explicitIds) !== count(array_unique($explicitIds))) {
            throw new \InvalidArgumentException('Field IDs must be unique within a form');
        }

        // Explicit ids must be safe identifiers (matches the frontend) — protects scripting,
        // json_extract paths, search, and exports from API-/import-supplied unsafe ids.
        foreach ($explicitIds as $explicitId) {
            $err = self::fieldIdError((string) $explicitId);
            if ($err !== null) {
                throw new \InvalidArgumentException($err);
            }
        }

        // Resolve a final, unique id for EVERY field before insert. Fields without an id get
        // one named from their label as the editor names one (newFieldId): unique among all
        // ids in use (two id-less fields with one label would otherwise collide on the PRIMARY
        // KEY and roll back the whole save), and one an expression can read.
        $usedIds = array_fill_keys($explicitIds, true);
        foreach ($fields as $i => $field) {
            $id = $field['id'] ?? '';
            if ($id === null || $id === '') {
                $finalId = self::newFieldId((string) ($field['label'] ?? ''), $usedIds);
                $usedIds[$finalId] = true;
                $fields[$i]['id'] = $finalId;
            }
        }

        // Both callers hold this form's row.
        $db = $this->sqlite->getFormDatabase($formId, true);

        // Wrap delete + insert in a transaction to prevent partial field loss on failure
        $db->beginTransaction();
        try {
            // Clear existing fields
            $db->exec("DELETE FROM fields");

            // Insert new fields
            $stmt = $db->prepare("
                INSERT INTO fields (id, type, label, description, placeholder, required, field_order, properties, validation, conditional_logic)
                VALUES (:id, :type, :label, :description, :placeholder, :required, :field_order, :properties, :validation, :conditional_logic)
            ");

            foreach ($fields as $index => $field) {
                $stmt->execute([
                    'id' => $field['id'],
                    'type' => self::normalizeFieldType((string) $field['type']),
                    'label' => $field['label'] ?? null,
                    'description' => $field['description'] ?? null,
                    'placeholder' => $field['placeholder'] ?? null,
                    'required' => (int)($field['required'] ?? false),
                    'field_order' => $field['order'] ?? $index,
                    'properties' => json_encode(self::checkboxProperties((string) $field['type'], $field['properties'] ?? [])),
                    'validation' => json_encode($field['validation'] ?? []),
                    'conditional_logic' => json_encode($field['conditionalLogic'] ?? null),
                ]);
            }
            $db->commit();
        } catch (\Exception $e) {
            $db->rollBack();
            throw $e;
        }

        // Keep field_count in MySQL in sync for list views
        $countStmt = $this->mysql->prepare("UPDATE forms SET field_count = :cnt WHERE id = :id");
        $countStmt->execute(['cnt' => count($fields), 'id' => $formId]);
    }

    /**
     * Field ids for a duplicated form's fields, named again from their labels; every id that
     * changes is rewritten across the copy's rules and script ($idMapping). A field keeps its id
     * when its label still gives it (the plain slug, as older forms were named, or the id the
     * editor's naming gives); any other gets a new id as the editor names one (newFieldId). A
     * kept id is never rewritten: renaming a stored `new` would rewrite every `new` in the script.
     */
    private function generateDuplicateFieldIds(array $fields, array &$idMapping = []): array
    {
        $usedIds = [];
        $result = [];

        foreach ($fields as $field) {
            $oldId = (string) ($field['id'] ?? '');
            $label = (string) ($field['label'] ?? '');
            $named = self::newFieldId($label, $usedIds);
            $finalId = $oldId !== '' && !isset($usedIds[$oldId]) && ($oldId === $named || $oldId === $this->generateHumanFieldId($label))
                ? $oldId
                : $named;
            $usedIds[$finalId] = true;
            if ($oldId !== '' && $oldId !== $finalId) {
                $idMapping[$oldId] = $finalId;
            }
            $field['id'] = $finalId;
            $result[] = $field;
        }

        return $result;
    }

    /**
     * Replace field ID references in an expression or script string.
     * Uses word-boundary matching to avoid partial replacements.
     * In one pass, so that an id just written is never taken for another field's old one: two
     * fields that swap ids both came out as the same field.
     */
    private function replaceFieldIds(string $text, array $idMapping): string
    {
        if ($idMapping === []) {
            return $text;
        }
        $ids = array_map(static fn ($id): string => preg_quote((string) $id, '/'), array_keys($idMapping));
        // The longest first: "a-b" is not the field "a".
        usort($ids, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        return preg_replace_callback(
            '/\b(?:' . implode('|', $ids) . ')\b/',
            static fn (array $found): string => (string) $idMapping[$found[0]],
            $text
        ) ?? $text;
    }

    /**
     * A form's screen or app logic as its copy holds it: field ids that changed are the copy's
     * (a value that is one, and any named in code), and the form it names is the copy.
     *
     * @param array<array-key, mixed> $part
     * @param array<string, string> $idMapping
     * @return array<array-key, mixed>
     */
    private function copyNamingTheNewForm(array $part, string $formId, string $newId, array $idMapping): array
    {
        $isStyle = is_string($part['path'] ?? null) && str_ends_with(strtolower($part['path']), '.css');
        foreach ($part as $key => $value) {
            if (is_array($value)) {
                $part[$key] = $this->copyNamingTheNewForm($value, $formId, $newId, $idMapping);
            } elseif (is_string($value) && isset($idMapping[$value])) {
                $part[$key] = $idMapping[$value];
            } elseif (is_string($value)) {
                $value = str_replace($formId, $newId, $value);
                $isCode = in_array($key, ['html', 'js', 'ts', 'content', 'source', 'code'], true) && !$isStyle;
                $part[$key] = $isCode ? $this->replaceFieldIds($value, $idMapping) : $value;
            }
        }
        return $part;
    }

    /**
     * Generate a human-friendly field ID from a label
     */
    private function generateHumanFieldId(string $label): string
    {
        $id = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', $label));
        $id = trim($id, '_');
        $id = substr($id, 0, 32);
        return $id ?: 'field';
    }

    /** Strip output-only trust metadata; callers cannot self-assert trust. */
    private function screenForStorage(mixed $screen): ?array
    {
        if (!is_array($screen) || $screen === []) {
            return null;
        }
        unset($screen['_trust'], $screen['_provenance']);
        return $screen;
    }

    /** Internal import boundary: persist server-derived screen provenance. */
    public function setCustomScreenTrust(string $formId, string $trust, array $provenance): void
    {
        if (!in_array($trust, ['owner', 'verified', 'untrusted'], true)) {
            throw new \InvalidArgumentException('Invalid custom-screen trust level');
        }
        $stmt = $this->mysql->prepare(
            'UPDATE forms
                SET custom_screen_trust = :trust,
                    custom_screen_provenance = :provenance,
                    updated_at = updated_at
              WHERE id = :id AND custom_screen IS NOT NULL'
        );
        $stmt->execute([
            'trust' => $trust,
            'provenance' => json_encode($provenance, JSON_UNESCAPED_SLASHES),
            'id' => $formId,
        ]);
    }

    /**
     * Generate a UUID v4
     */
    private function generateUuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
