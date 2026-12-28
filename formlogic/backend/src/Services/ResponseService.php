<?php

declare(strict_types=1);

namespace FormLogic\Services;

use FormLogic\Database\MySQLConnection;
use FormLogic\Database\SQLiteConnection;
use FormLogic\Helpers\AnswerText;
use FormLogic\Support\CsvUpload;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use PDO;

class ResponseService
{
    /** Statuses that keep a record out of anything the public sees (ReportService hides the same). */
    public const NOT_PUBLIC_STATUSES = ['draft', 'archived'];

    private PDO $mysql;
    private SQLiteConnection $sqlite;
    private ?FormLogicRuntime $runtime;
    private ?WebhookService $webhookService;
    private ?FileStorageService $fileStorageService;
    private ?FlowService $flowService;
    private LoggerInterface $logger;
    private ?FormLogicService $formLogicService = null;

    public function __construct(
        MySQLConnection $mysql,
        SQLiteConnection $sqlite,
        ?FormLogicRuntime $runtime = null,
        ?LoggerInterface $logger = null,
        ?WebhookService $webhookService = null,
        ?FileStorageService $fileStorageService = null,
        ?FlowService $flowService = null
    ) {
        $this->mysql = $mysql->getConnection();
        $this->sqlite = $sqlite;
        $this->runtime = $runtime;
        $this->logger = $logger ?? new NullLogger();
        $this->webhookService = $webhookService;
        $this->fileStorageService = $fileStorageService;
        $this->flowService = $flowService;
    }

    /** Lazily resolve the FormLogic engine (no-arg service). */
    private function getFormLogic(): FormLogicService
    {
        return $this->formLogicService ??= new FormLogicService();
    }

    // ── E2EE Private Forms (docs/E2EE_PRIVATE_FORMS_PLAN.md §8/§9.2) ────────────

    private ?FormEncryptionService $formEncryption = null;

    /**
     * Single source of truth for the §9.2 gates: is this form end-to-end
     * encrypted? Lazily built from this service's own connections so EVERY
     * caller (controllers, external API, chat/MCP tools, cloud flow nodes,
     * imports) is gated even when no FormEncryptionService was injected.
     */
    public function isPrivateForm(string $formId): bool
    {
        $this->formEncryption ??= new FormEncryptionService($this->mysql, $this->sqlite);
        return $this->formEncryption->isPrivate($formId);
    }

    /**
     * Fail closed (plan D6) — never silent. While the form is mid-enable the
     * typed refusal is encryption_enabling (409; the enable-race gate), which
     * extends PrivateFormEncryptedException so every §9.2 catch site still
     * refuses.
     *
     * @throws PrivateFormEncryptedException|EncryptionEnablingException
     */
    private function assertNotPrivate(string $formId): void
    {
        $this->formEncryption ??= new FormEncryptionService($this->mysql, $this->sqlite);
        $this->formEncryption->assertNotEnabling($formId);
        if ($this->isPrivateForm($formId)) {
            throw new PrivateFormEncryptedException();
        }
    }

    /**
     * Store a validated __flenc:1 envelope as a new response row (plan §8 private
     * branch). The caller (ResponseController::createPrivate) has already run
     * EnvelopeValidator — this method NEVER touches plaintext-shaped code: no
     * sanitize/normalize/calculated fields, no onSubmit script, no computed/tags,
     * no webhooks, no flow events, no file commits. Row id = envelope recordId;
     * answers = the envelope serialized EXACTLY as validated; SQLite metadata =
     * submittedByUserId only; the MySQL mirror keeps ip_address for abuse
     * forensics (30-day sweep, plan §12) with user_agent/completion_time NULL.
     *
     * @param array<string,mixed> $envelope
     * @return array{id: string, status: string, submittedAt: string, updatedAt: string}
     * @throws DuplicateResponseIdException when the recordId already exists
     */
    /** N3b op log — injected via DI (setDataOperationLog); null = legacy behaviour. */
    private ?DataOperationLogService $dataOperationLog = null;
    /** Bridge for forms bound directly to a hosted SoftN app SQLite table (`settings.nativeTableBinding`). */
    private ?NativeTableFormBridge $nativeTableBridge = null;

    public function setNativeTableBridge(?NativeTableFormBridge $bridge): void
    {
        $this->nativeTableBridge = $bridge;
        $bridge?->useFormDatabases($this->sqlite);
    }

    /**
     * Wire the signed operation log (docs/FORMLOGIC_DATA_NODES.md §12).
     * Injection-only ON PURPOSE: a lazily self-built instance could resolve a
     * DIFFERENT Cloud signing key path than the DI-configured one and split
     * the signer identity. No injection = no op logging (legacy behaviour).
     */
    public function setDataOperationLog(?DataOperationLogService $service): void
    {
        $this->dataOperationLog = $service;
    }

    /**
     * Undo a create whose MySQL mirror gate refused ON POLICY (not an active
     * private form / duplicate record id): row + its just-appended (never
     * acknowledged) operation + head state, atomically.
     *
     * Audit FL-04: the op rollback is HEAD-GUARDED — if a concurrent append
     * landed after this op, rewinding would corrupt the signed chain beneath
     * op N+1, so BOTH the op and the row are left in place (the policy
     * refusal is still reported to the caller; the anomaly is logged for the
     * operator). Transient mirror failures never reach this method any more —
     * they keep the committed row and defer the mirror to reconciliation.
     */
    private function compensateEncryptedCreate(\PDO $db, string $id, ?array $opContext): void
    {
        try {
            // rollbackAppend reads the head before it writes.
            SQLiteConnection::beginWrite($db);
            if ($opContext !== null && $this->dataOperationLog !== null) {
                if (!$this->dataOperationLog->rollbackAppend($db, $opContext)) {
                    // Head moved: never rewind, never delete the row the chain
                    // now describes (audit FL-04).
                    $db->rollBack();
                    $this->logger->critical('encrypted-create compensation refused: a later append holds the head — row and operation retained for operator review', [
                        'responseId' => $id,
                    ]);
                    return;
                }
            }
            $db->prepare('DELETE FROM responses WHERE id = :id')->execute(['id' => $id]);
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $this->logger->error('encrypted-create compensation failed', ['error' => $e->getMessage()]);
        }
    }

    public function createEncryptedResponse(string $formId, array $envelope, ?string $submittedByUserId, ?string $ipAddress): array
    {
        if (!$this->formExists($formId)) {
            throw new \RuntimeException('Form not found');
        }
        $id = (string) ($envelope['recordId'] ?? '');
        if ($id === '') {
            throw new \InvalidArgumentException('envelope recordId missing');
        }
        $answersJson = json_encode($envelope, JSON_UNESCAPED_SLASHES);
        if ($answersJson === false) {
            throw new \RuntimeException('Envelope could not be serialized');
        }

        $db = $this->sqlite->getFormDatabase($formId);
        $this->sqlite->migrateFormDatabase($db);
        $now = date('Y-m-d H:i:s');

        // N3b op log (docs/FORMLOGIC_DATA_NODES.md §12): a form with an
        // owner-signed placement appends a signed flop:1 operation in the SAME
        // SQLite transaction as the row (plan §10.2). Legacy forms (no signed
        // placement, or no op-log service wired) keep the exact old path.
        $placement = $this->dataOperationLog?->placementFor($formId);
        if ($placement !== null) {
            $this->dataOperationLog->ensureLogSchema($db);
        }
        $opContext = null;

        $metadata = ($submittedByUserId !== null && $submittedByUserId !== '')
            ? json_encode(['submittedByUserId' => $submittedByUserId])
            : '{}';

        try {
            if ($placement !== null) {
                $db->beginTransaction();
            }
            $stmt = $db->prepare("
                INSERT INTO responses (id, answers, metadata, status, submitted_at, updated_at)
                VALUES (:id, :answers, :metadata, 'submitted', :submitted_at, :updated_at)
            ");
            $stmt->execute([
                'id' => $id,
                'answers' => $answersJson,
                'metadata' => $metadata,
                'submitted_at' => $now,
                'updated_at' => $now,
            ]);
            if ($placement !== null) {
                $opContext = $this->dataOperationLog->appendCreate($db, $formId, $placement, $envelope, $answersJson, $now);
                $db->commit();
            }
        } catch (\PDOException $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            // SQLite UNIQUE violation on the primary key = duplicate client recordId.
            if ($e->getCode() === '23000' || str_contains($e->getMessage(), 'UNIQUE constraint failed')) {
                throw new DuplicateResponseIdException();
            }
            throw $e;
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        // MySQL mirror (metadata minimized per plan §12) with the same compensating
        // delete as the plaintext path so the two stores never diverge. Enable-race
        // gate: the insert is conditional on the form being an ACTIVE private form —
        // a crashed/aborted enable (marker removed) or a mid-enable form (marker
        // still 'enabling') refuses the write instead of stranding an envelope on a
        // form that is (or is becoming) plaintext.
        try {
            $stmt = $this->mysql->prepare("
                INSERT INTO response_metadata (id, form_id, status, submitted_at, ip_address, user_agent, completion_time)
                SELECT :id, :form_id, 'submitted', :submitted_at, :ip_address, NULL, NULL
                FROM DUAL
                WHERE EXISTS (SELECT 1 FROM form_encryption WHERE form_id = :fe_form_id AND state = 'active')
            ");
            $stmt->execute([
                'id' => $id,
                'form_id' => $formId,
                'submitted_at' => $now,
                'ip_address' => $ipAddress,
                'fe_form_id' => $formId,
            ]);
            if ($stmt->rowCount() === 0) {
                $this->compensateEncryptedCreate($db, $id, $opContext);
                $this->formEncryption ??= new FormEncryptionService($this->mysql, $this->sqlite);
                if ($this->formEncryption->encryptionState($formId) === 'enabling') {
                    throw new EncryptionEnablingException();
                }
                throw new PrivateFormEncryptedException(
                    'This form is not an active private form — the envelope cannot be stored (private_form_encrypted).'
                );
            }
        } catch (EncryptionEnablingException | PrivateFormEncryptedException $e) {
            // POLICY refusals from the mirror-gate branch above — compensation
            // (head-guarded) already ran there; the refusal propagates.
            throw $e;
        } catch (\PDOException $e) {
            if ($e->getCode() === '23000' || (isset($e->errorInfo[1]) && (int) $e->errorInfo[1] === 1062)) {
                // POLICY refusal: the recordId already exists in the mirror
                // (e.g. reused across forms) — compensate (head-guarded).
                $this->compensateEncryptedCreate($db, $id, $opContext);
                throw new DuplicateResponseIdException();
            }
            // TRANSIENT mirror failure (audit FL-04): the response + its signed
            // operation are already durably committed — deleting them here was
            // the destructive-compensation defect (a concurrent append after op
            // N made the rewind corrupt the chain, and a crash between stores
            // stranded divergence). The authoritative store WINS: keep the row,
            // report success, and let reconciliation (bin/reconcile.php --fix /
            // ReconcileService) restore the missing metadata mirror idempotently.
            $this->logger->error('encrypted-create mirror insert failed — response committed, mirror deferred to reconciliation (audit FL-04)', [
                'formId' => $formId, 'responseId' => $id, 'error' => $e->getMessage(),
            ]);
        } catch (\Throwable $e) {
            // Same posture for non-PDO transport failures.
            $this->logger->error('encrypted-create mirror insert failed — response committed, mirror deferred to reconciliation (audit FL-04)', [
                'formId' => $formId, 'responseId' => $id, 'error' => $e->getMessage(),
            ]);
        }

        if ($placement !== null) {
            // Cloud anchor redundancy (plan §10.3) — best-effort after commit.
            try {
                $this->dataOperationLog->stageHighWater($db, $formId);
                $this->dataOperationLog->syncHighWater($formId);
            } catch (\Throwable $hwErr) {
                $this->logger->error('data high-water sync failed after create', [
                    'formId' => $formId, 'error' => $hwErr->getMessage(),
                ]);
            }
        }

        // Non-content bookkeeping only: completion analytics + the denormalized count.
        try {
            $this->updateAnalytics($formId, 'completion');
        } catch (\Throwable $analyticsErr) {
            $this->logger->error('Failed to update analytics after encrypted response create', [
                'formId' => $formId, 'error' => $analyticsErr->getMessage(),
            ]);
        }
        $this->syncResponseCount($formId);

        return ['id' => $id, 'status' => 'submitted', 'submittedAt' => $now, 'updatedAt' => $now];
    }

    /**
     * Compare-and-swap envelope update (plan §6): ONE atomic conditional UPDATE —
     * never read-then-write. The stored envelope is replaced only when its current
     * `rev` equals expectedRev; the current rev is fetched ONLY for the conflict
     * error payload.
     *
     * @param array<string,mixed> $envelope validated, carrying rev == expectedRev + 1
     * @return array{ok: bool, found: bool, currentRev: int|null}
     */
    public function updateEncryptedResponse(string $formId, string $responseId, array $envelope, int $expectedRev): array
    {
        if (!$this->sqlite->formDatabaseExists($formId)) {
            return ['ok' => false, 'found' => false, 'currentRev' => null];
        }
        $answersJson = json_encode($envelope, JSON_UNESCAPED_SLASHES);
        if ($answersJson === false) {
            throw new \RuntimeException('Envelope could not be serialized');
        }
        $db = $this->sqlite->getFormDatabase($formId);
        $now = date('Y-m-d H:i:s');
        // N3b op log: placed forms bump row_version in the SAME CAS statement and
        // append the signed response.envelope.put in the same transaction.
        $placement = $this->dataOperationLog?->placementFor($formId);
        if ($placement !== null) {
            $this->dataOperationLog->ensureLogSchema($db);
            $db->beginTransaction();
            try {
                $stmt = $db->prepare("
                    UPDATE responses SET answers = :env, updated_at = :now, row_version = row_version + 1
                    WHERE id = :id AND json_extract(answers, '$.rev') = :expectedRev
                ");
                $stmt->bindValue('env', $answersJson);
                $stmt->bindValue('now', $now);
                $stmt->bindValue('id', $responseId);
                $stmt->bindValue('expectedRev', $expectedRev, PDO::PARAM_INT);
                $stmt->execute();
                if ($stmt->rowCount() === 1) {
                    $rv = $db->prepare('SELECT row_version FROM responses WHERE id = :id');
                    $rv->execute(['id' => $responseId]);
                    $newRowVersion = (int) $rv->fetchColumn();
                    $rv->closeCursor();
                    $this->dataOperationLog->appendEnvelopePut(
                        $db, $formId, $placement, $envelope, $answersJson, $expectedRev, $newRowVersion, $now,
                    );
                    $db->commit();
                    try {
                        $this->dataOperationLog->stageHighWater($db, $formId);
                        $this->dataOperationLog->syncHighWater($formId);
                    } catch (\Throwable $hwErr) {
                        $this->logger->error('data high-water sync failed after update', [
                            'formId' => $formId, 'error' => $hwErr->getMessage(),
                        ]);
                    }
                    return ['ok' => true, 'found' => true, 'currentRev' => $expectedRev + 1];
                }
                // CAS miss: nothing changed, nothing logged.
                $db->rollBack();
            } catch (\Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $e;
            }
            $cur = $db->prepare("SELECT json_extract(answers, '$.rev') FROM responses WHERE id = :id");
            $cur->execute(['id' => $responseId]);
            $rev = $cur->fetchColumn();
            if ($rev === false) {
                return ['ok' => false, 'found' => false, 'currentRev' => null];
            }
            return ['ok' => false, 'found' => true, 'currentRev' => is_numeric($rev) ? (int) $rev : null];
        }
        $stmt = $db->prepare("
            UPDATE responses SET answers = :env, updated_at = :now
            WHERE id = :id AND json_extract(answers, '$.rev') = :expectedRev
        ");
        $stmt->bindValue('env', $answersJson);
        $stmt->bindValue('now', $now);
        $stmt->bindValue('id', $responseId);
        // PARAM_INT is load-bearing: json_extract yields an SQLite INTEGER, and
        // SQLite's strict expression comparison would never match a TEXT-bound '1'.
        $stmt->bindValue('expectedRev', $expectedRev, PDO::PARAM_INT);
        $stmt->execute();
        if ($stmt->rowCount() === 1) {
            return ['ok' => true, 'found' => true, 'currentRev' => $expectedRev + 1];
        }
        $cur = $db->prepare("SELECT json_extract(answers, '$.rev') FROM responses WHERE id = :id");
        $cur->execute(['id' => $responseId]);
        $rev = $cur->fetchColumn();
        if ($rev === false) {
            return ['ok' => false, 'found' => false, 'currentRev' => null];
        }
        return ['ok' => false, 'found' => true, 'currentRev' => is_numeric($rev) ? (int) $rev : null];
    }

    /**
     * JavaScript truthiness for a value the sandbox returned, decoded from JSON.
     *
     * The browser coerces a condition's result with `Boolean(x)`; `(bool)` on the
     * PHP side is not the same function. `(bool) "0"` is false where JS says true;
     * an emptied checkbox arrives as `[]` (an empty JS array or object, which
     * json_decode cannot tell apart) and is false in PHP, true in JS. Either
     * mismatch splits a form in two: the client hides a field the server then
     * requires, or the reverse. Only null, false, 0, NaN and "" are falsy in JS.
     */
    public static function jsTruthy(mixed $value): bool
    {
        if ($value === null || $value === false || $value === '') {
            return false;
        }
        if (is_int($value) || is_float($value)) {
            return $value != 0 && !is_nan((float) $value);
        }
        return true;
    }

    /**
     * Compute per-field visibility & effective-required, mirroring the client's
     * useConditionalLogic hook, so the server doesn't enforce `required` (or
     * type validation) on fields the user can't see. Shared by the public and
     * External API submission paths.
     *
     * @return array<string, array{visible: bool, required: bool}>
     */
    public function computeFieldVisibility(array $fields, array $answers): array
    {
        $vis = [];
        $jobs = [];   // conditional expressions to evaluate: [['id'=>..,'expression'=>..]]
        $meta = [];   // id => ['action'=>?, 'baseRequired'=>bool]

        foreach ($fields as $field) {
            $id = $field['id'] ?? null;
            if (!$id) {
                continue;
            }
            $baseRequired = (bool)($field['required'] ?? false);
            $cond = $field['conditionalLogic'] ?? null;
            $expr = (is_array($cond) ? ($cond['expression'] ?? '') : '');

            if (!is_string($expr) || trim($expr) === '') {
                $vis[$id] = ['visible' => true, 'required' => $baseRequired];
                continue;
            }

            $jobs[] = ['id' => $id, 'expression' => $expr];
            $meta[$id] = [
                'action' => is_array($cond) ? ($cond['action'] ?? null) : null,
                'baseRequired' => $baseRequired,
            ];
        }

        if ($jobs === []) {
            return $vis;
        }

        // Default every field id to null so a condition referencing a field that
        // wasn't submitted (e.g. a partial External API payload) evaluates cleanly
        // instead of throwing -> failing open -> wrongly requiring a hidden field.
        // Mirrors the client (useConditionalLogic).
        $ctx = [];
        foreach ($fields as $field) {
            if (!empty($field['id'])) {
                $ctx[$field['id']] = null;
            }
        }
        // An answer past MAX_ANSWER_DEPTH or MAX_ANSWER_VALUES is withheld: the sandbox would
        // refuse the whole batch for it, and every rule below would then be read as "could not
        // be evaluated".
        $ctx = array_merge($ctx, self::answersForEvaluation($answers));

        // Evaluate ALL conditional expressions in a single sandbox round-trip.
        try {
            $results = $this->getFormLogic()->evaluateBatch($jobs, $ctx);
        } catch (\Throwable $e) {
            $results = [];
        }

        foreach ($meta as $id => $m) {
            $r = $results[$id] ?? null;
            $baseRequired = $m['baseRequired'];
            if ($r === null || !($r['ok'] ?? false)) {
                // Fail OPEN to visible (matches the client) so a malformed/missing
                // result can't create an unrecoverable dead-end.
                $vis[$id] = ['visible' => true, 'required' => $baseRequired];
                continue;
            }
            $result = self::jsTruthy($r['value'] ?? null);

            switch ($m['action']) {
                case 'hide':
                case 'skip':
                    $visible = !$result;
                    $vis[$id] = ['visible' => $visible, 'required' => $baseRequired && $visible];
                    break;
                case 'require':
                    $vis[$id] = ['visible' => true, 'required' => $result || $baseRequired];
                    break;
                case 'show':
                    $visible = $result;
                    $vis[$id] = ['visible' => $visible, 'required' => $baseRequired && $visible];
                    break;
                default:
                    $vis[$id] = ['visible' => true, 'required' => $baseRequired];
                    break;
            }
        }
        return $vis;
    }

    /**
     * Recompute calculated fields server-side from their calculationExpression
     * and merge the results into answers (round-trips into storage/export/
     * analytics; recomputing prevents client tampering). Iterates to a fixed
     * point so calculated fields that depend on other calculated fields resolve
     * regardless of document order. Best-effort — a broken expression is skipped.
     *
     * Also seeds static defaults for hidden fields (type 'hidden', no calc expression)
     * when the client didn't supply a value — so programmatic/API submits get the
     * default the form author configured, not an empty field (the UI seeds it client-side).
     *
     * @param array<string, mixed> $stored on an update, the record's answers as they are. A hidden
     *   field says something about the submission (where it came from, when it was made), so what
     *   it had stays: an edit is not another submission, and the default may be another by now.
     */
    public function applyCalculatedFields(array $fields, array $answers, array $stored = []): array
    {
        [$answers, $jobs] = self::beforeCalculation($fields, $answers, $stored);
        if ($jobs === []) {
            return $answers;
        }

        // Up to N passes (N = number of calculated fields, held to MAX_CALCULATION_PASSES and to
        // CALCULATION_SECONDS) — enough to resolve a dependency chain regardless of document
        // order; stops early once nothing changes. Each pass is ONE sandbox round-trip for
        // all calculated fields (was one process spawn per field per pass). Best-effort — a
        // broken expression is skipped.
        $passes = min(count($jobs), self::MAX_CALCULATION_PASSES);
        $until = microtime(true) + self::CALCULATION_SECONDS;
        // An answer past MAX_ANSWER_DEPTH or MAX_ANSWER_VALUES is withheld, as in
        // computeFieldVisibility. Which ones is settled once: the passes add calculated values,
        // never a submitted one.
        $withheld = array_keys(self::answerShapeProblems($answers));
        for ($pass = 0; $pass < $passes; $pass++) {
            if ($pass > 0 && microtime(true) >= $until) {
                break;
            }
            try {
                $results = $this->getFormLogic()->evaluateBatch($jobs, self::answersForEvaluation($answers, $withheld));
            } catch (\Throwable $e) {
                break;
            }
            $changed = false;
            foreach ($jobs as $job) {
                $id = $job['id'];
                $r = $results[$id] ?? null;
                if ($r === null || !($r['ok'] ?? false)) {
                    continue;
                }
                $value = $r['value'] ?? null;
                if (!array_key_exists($id, $answers) || $answers[$id] !== $value) {
                    $answers[$id] = $value;
                    $changed = true;
                }
            }
            if (!$changed) {
                break;
            }
        }
        return $answers;
    }

    /**
     * The answers with their hidden fields filled in and the ids of linked records as text, and
     * the expressions there are to work out.
     *
     * @param array<string, mixed> $answers
     * @param array<string, mixed> $stored as applyCalculatedFields() takes them
     * @return array{0: array<string, mixed>, 1: list<array{id: string, expression: string}>}
     */
    private static function beforeCalculation(array $fields, array $answers, array $stored = []): array
    {
        $jobs = [];
        foreach ($fields as $field) {
            $type = $field['type'] ?? '';
            if (!in_array($type, ['calculated', 'hidden', 'linked_record'], true) || empty($field['id'])) {
                continue;
            }
            $id = (string) $field['id'];
            if ($type === 'linked_record') {
                // A table keyed by whole numbers has clients that send them. A record's id is text
                // wherever one is looked up.
                $asText = static fn (mixed $ref): mixed => is_int($ref) ? (string) $ref : $ref;
                if (isset($answers[$id])) {
                    $answers[$id] = is_array($answers[$id]) ? array_map($asText, $answers[$id]) : $asText($answers[$id]);
                }
                continue;
            }
            // Calculated fields AND hidden fields can carry a calculationExpression that is
            // computed server-side (authoritative) from the submitted answers.
            $expression = $field['properties']['calculationExpression'] ?? null;
            $isWorkedOut = is_string($expression) && trim($expression) !== '';
            $hasValue = isset($answers[$id]) && $answers[$id] !== '';
            if ($type === 'hidden' && isset($stored[$id]) && ($isWorkedOut || !$hasValue)) {
                $answers[$id] = $stored[$id];
                continue;
            }
            if ($isWorkedOut) {
                $jobs[] = ['id' => $id, 'expression' => $expression];
                continue;
            }
            // A static default, there before anything is computed: a calc that references the
            // hidden field sees it. Only fills when the value is genuinely absent/empty.
            $default = $field['properties']['defaultValue'] ?? null;
            if ($type === 'hidden' && !$hasValue && $default !== null && $default !== '') {
                $answers[$id] = $default;
            }
        }
        return [$answers, $jobs];
    }

    /**
     * The first and last value a scale field offers. The packs' sliders name them min and max, and
     * the page reads either (AppFormView).
     *
     * @param array<string, mixed> $field
     * @return array{0: int|float, 1: int|float}
     */
    public static function scaleRange(array $field): array
    {
        $properties = is_array($field['properties'] ?? null) ? $field['properties'] : [];
        $first = static function (string $name, string $other, int $default) use ($properties): int|float {
            $value = $properties[$name] ?? $properties[$other] ?? $default;
            return is_numeric($value) ? $value + 0 : $default;
        };
        return [$first('scaleStart', 'min', 1), $first('scaleEnd', 'max', 10)];
    }

    /** What one sandbox run of an import is given, at most, and how long all of them may take. */
    private const IMPORT_JOBS_PER_RUN = 1000;
    private const IMPORT_BYTES_PER_RUN = 2_000_000;
    private const IMPORT_CALCULATION_SECONDS = 60.0;

    /**
     * applyCalculatedFields() for the rows of an import, many to a sandbox run: each run starts a
     * process, and one or more for each of a thousand rows would outlast the request.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>> under the same keys
     */
    public function applyCalculatedFieldsToRows(array $fields, array $rows): array
    {
        $jobs = [];
        foreach ($rows as $n => $answers) {
            [$rows[$n], $jobs] = self::beforeCalculation($fields, $answers);
        }
        $until = microtime(true) + self::IMPORT_CALCULATION_SECONDS;
        $pending = $jobs === [] ? [] : array_keys($rows);
        for ($pass = min(count($jobs), self::MAX_CALCULATION_PASSES); $pass > 0 && $pending !== []; $pass--) {
            $runs = [[]];
            $size = $bytes = 0;
            foreach ($pending as $n) {
                $context = self::answersForEvaluation($rows[$n]);
                // Each of a row's expressions carries the row.
                $rowBytes = strlen((string) json_encode($context)) * count($jobs);
                if ($size > 0 && ($size + count($jobs) > self::IMPORT_JOBS_PER_RUN || $bytes + $rowBytes > self::IMPORT_BYTES_PER_RUN)) {
                    $runs[] = [];
                    $size = $bytes = 0;
                }
                $runs[array_key_last($runs)][$n] = $context;
                $size += count($jobs);
                $bytes += $rowBytes;
            }
            $pending = [];
            foreach ($runs as $contexts) {
                foreach ($this->calculateRows($jobs, $contexts, $until) as $n => $values) {
                    foreach ($values as $id => $value) {
                        if (!array_key_exists($id, $rows[$n]) || $rows[$n][$id] !== $value) {
                            $rows[$n][$id] = $value;
                            $pending[$n] = $n;
                        }
                    }
                }
            }
        }
        return $rows;
    }

    /**
     * One pass over some rows. A run that fails as a whole is done again in halves, so that a row
     * whose expression never ends costs that row its values and not the others theirs.
     *
     * @param list<array{id: string, expression: string}> $jobs
     * @param array<int, array<string, mixed>> $contexts the rows' answers
     * @return array<int, array<string, mixed>> the values that could be worked out, by row and field
     */
    private function calculateRows(array $jobs, array $contexts, float $until): array
    {
        if ($contexts === [] || microtime(true) >= $until) {
            return [];
        }
        $items = [];
        foreach ($contexts as $n => $context) {
            foreach ($jobs as $i => $job) {
                $items[] = ['id' => $n . ':' . $i, 'expression' => $job['expression'], 'context' => $context];
            }
        }
        try {
            $results = $this->getFormLogic()->evaluateBatch($items, []);
        } catch (\Throwable) {
            $results = [];
        }
        if ($results === [] && count($contexts) > 1) {
            $half = intdiv(count($contexts), 2);
            return $this->calculateRows($jobs, array_slice($contexts, 0, $half, true), $until)
                + $this->calculateRows($jobs, array_slice($contexts, $half, null, true), $until);
        }
        $values = [];
        foreach ($contexts as $n => $context) {
            foreach ($jobs as $i => $job) {
                $result = $results[$n . ':' . $i] ?? null;
                if ($result !== null && ($result['ok'] ?? false)) {
                    $values[$n][$job['id']] = $result['value'] ?? null;
                }
            }
        }
        return $values;
    }

    /**
     * How many times a submission's calculated fields are worked out, at most, and for how long.
     * Each pass is a sandbox process, and a pass is repeated while any value changed. Nothing
     * makes the values settle: a field that reads the clock, or adds one to its own last value,
     * changes on every pass. The bound was the number of calculated fields alone, which the
     * form's owner chooses, so one anonymous submission to a form of five hundred such fields
     * held a web worker through five hundred sandbox runs. A chain of fields that each read the
     * one before settles in as many passes as it is long when the form lists it backwards, and
     * in two when it lists it forwards; one longer than this, listed backwards, keeps the
     * values of its last pass.
     */
    public const MAX_CALCULATION_PASSES = 12;
    public const CALCULATION_SECONDS = 4.0;

    /**
     * How many levels of lists and objects an answer may have. No field type stores more than
     * two (a file upload is a list of objects of plain values; a location is one object), so
     * this is several times what a form produces and far below what the sandbox will parse:
     * its launcher refuses a job whose JSON nests past its own limit (63 levels in an answer
     * with the launcher of ZIPP v0.0.22), and it refuses the WHOLE batch, which the callers
     * below read as "no rule could be evaluated". One answer nested that deep, in a type whose
     * value carries keys nobody checks (a location, a signature, a file item), switched a
     * form's conditional validation off for whoever sent it.
     */
    public const MAX_ANSWER_DEPTH = 16;

    /**
     * How many values (plain values, lists and objects, counted together) one answer may hold.
     * A field stores a few hundred at most (the options ticked, the files attached with their
     * handful of properties, the records linked). Width fails a batch as depth does: 650,000
     * empty lists are under the 2 MB answer cap and exhaust the sandbox's memory budget.
     */
    public const MAX_ANSWER_VALUES = 10000;

    /**
     * How many values the answers of one submission may hold together. The bound on one answer
     * is not a bound on the submission: fifty answers of 10,000 empty lists each are every one
     * within MAX_ANSWER_VALUES, and together they exhaust the sandbox's memory as one answer of
     * 500,000 does (the batch is refused whole, and the rules read as "none could be
     * evaluated"). A form's answers hold a few thousand values between them.
     */
    public const MAX_SUBMISSION_VALUES = 50000;

    /** The codes of the refusals for an answer past MAX_ANSWER_DEPTH / MAX_ANSWER_VALUES / MAX_SUBMISSION_VALUES. */
    public const ANSWER_TOO_DEEP = 'answer_too_deep';
    public const ANSWER_TOO_MANY_VALUES = 'answer_too_many_values';
    public const ANSWERS_TOO_MANY_VALUES = 'answers_too_many_values';

    /** What is wrong with an answer, to follow the field's name: "is nested too deeply (…)". */
    private static function shapeProblemSentence(string $code): string
    {
        return match ($code) {
            self::ANSWER_TOO_DEEP => 'is nested too deeply (more than ' . self::MAX_ANSWER_DEPTH . ' levels)',
            self::ANSWERS_TOO_MANY_VALUES => 'takes the answers past the number of values one submission may hold (' . self::MAX_SUBMISSION_VALUES . ')',
            default => 'holds too many values (more than ' . self::MAX_ANSWER_VALUES . ')',
        };
    }

    /**
     * The answers past MAX_ANSWER_DEPTH or MAX_ANSWER_VALUES, as fieldId → a message naming the
     * field (empty when there is none). Every path that takes answers refuses on this before
     * it evaluates anything: the app runtime as its first check, the shared validation
     * (validateSubmittedAnswers) and createResponse for the rest.
     *
     * @param array<int, array<string, mixed>> $fields the form's field definitions, for the labels
     * @param array<string, mixed> $answers
     * @return array<string, string>
     */
    public function answerShapeErrors(array $fields, array $answers): array
    {
        $errors = [];
        foreach (self::answerShapeProblems($answers) as $fieldId => $code) {
            $label = (string) $fieldId;
            foreach ($fields as $field) {
                if (is_array($field) && (string) ($field['id'] ?? '') === (string) $fieldId && is_string($field['label'] ?? null) && $field['label'] !== '') {
                    $label = $field['label'];
                    break;
                }
            }
            $errors[(string) $fieldId] = "$label: this answer " . self::shapeProblemSentence($code);
        }
        return $errors;
    }

    /**
     * The 422 body that refuses answers past MAX_ANSWER_DEPTH or MAX_ANSWER_VALUES, or null when
     * none is: the validation shape, with the code of the first problem and its sentence (which
     * names the field) as the message. The app runtime, the public form, the owner's record edit
     * and the External API all refuse with it, as their first check after unknown fields are
     * dropped, so the answer is refused by name before anything evaluates it.
     *
     * @param array<int, array<string, mixed>> $fields
     * @param array<string, mixed> $answers
     * @return array{error: true, code: string, message: string, errors: array<string, string>}|null
     */
    public function answerShapeRefusal(array $fields, array $answers): ?array
    {
        $errors = $this->answerShapeErrors($fields, $answers);
        if ($errors === []) {
            return null;
        }
        $problems = self::answerShapeProblems($answers);
        return [
            'error' => true,
            'code' => (string) reset($problems),
            'message' => (string) reset($errors),
            'errors' => $errors,
        ];
    }

    /**
     * Which answers are past a limit, and which limit: fieldId → ANSWER_TOO_DEEP,
     * ANSWER_TOO_MANY_VALUES, or ANSWERS_TOO_MANY_VALUES for each answer from the one that takes
     * the answers together past MAX_SUBMISSION_VALUES (an answer already past a limit of its own
     * is not counted: it is withheld from every evaluation, so it adds nothing to one).
     *
     * @param array<string, mixed> $answers
     * @return array<int|string, string>
     */
    public static function answerShapeProblems(array $answers): array
    {
        $problems = [];
        $together = self::MAX_SUBMISSION_VALUES;
        foreach ($answers as $fieldId => $value) {
            if (!is_array($value)) {
                continue;
            }
            $budget = self::MAX_ANSWER_VALUES;
            $problem = self::shapeProblem($value, self::MAX_ANSWER_DEPTH, $budget);
            if ($problem !== null) {
                $problems[$fieldId] = $problem;
                continue;
            }
            $held = self::MAX_ANSWER_VALUES - $budget;
            $together -= $held;
            if ($held > 0 && $together < 0) {
                $problems[$fieldId] = self::ANSWERS_TOO_MANY_VALUES;
            }
        }
        return $problems;
    }

    /**
     * Walks a list or object until it is known to fit ($levels levels, $budget values) or not.
     * It stops at the first level or value past a limit, so it is never more than
     * MAX_ANSWER_DEPTH + 1 calls deep nor more than MAX_ANSWER_VALUES + 1 steps long whatever
     * it is given, and it keeps nothing per value: this runs on every submission.
     */
    private static function shapeProblem(array $node, int $levels, int &$budget): ?string
    {
        if ($levels <= 0) {
            return self::ANSWER_TOO_DEEP;
        }
        foreach ($node as $child) {
            if (--$budget < 0) {
                return self::ANSWER_TOO_MANY_VALUES;
            }
            if (is_array($child)) {
                $problem = self::shapeProblem($child, $levels - 1, $budget);
                if ($problem !== null) {
                    return $problem;
                }
            }
        }
        return null;
    }

    /**
     * The answers as an expression may see them: one past MAX_ANSWER_DEPTH or MAX_ANSWER_VALUES
     * is withheld (null), so it can fail neither the batch nor the rules about the other
     * answers. Such an answer is refused before it is stored; this is for the evaluations that
     * run before that refusal, and for a record stored before there was one.
     *
     * @param array<string, mixed> $answers
     * @param list<int|string>|null $withheld the ids to withhold, when the caller has them
     *   (array_keys of answerShapeProblems) and evaluates more than once
     * @return array<string, mixed>
     */
    private static function answersForEvaluation(array $answers, ?array $withheld = null): array
    {
        foreach ($withheld ?? array_keys(self::answerShapeProblems($answers)) as $fieldId) {
            $answers[$fieldId] = null;
        }
        return $answers;
    }

    /** Aggregate answer-size cap (~2 MB) — bounds DB rows + script/runtime memory. */
    public const MAX_ANSWER_BYTES = 2_000_000;

    /** True if the answers payload exceeds the size cap. */
    public function answersTooLarge(array $answers): bool
    {
        return strlen((string) json_encode($answers)) > self::MAX_ANSWER_BYTES;
    }

    /**
     * Normalize answers before persistence — shared by every write path (public form,
     * app runtime, external API):
     *  - Re-derive each file_upload answer's `url` from the trusted formId + id + filename,
     *    so a submitter can't store an attacker-chosen link later rendered to reviewers.
     *  - De-duplicate multi-select (checkboxes) answer arrays.
     */
    public function normalizeAnswers(array $fields, array $answers, string $formId): array
    {
        $fileFieldIds = [];
        $checkboxFieldIds = [];
        foreach ($fields as $field) {
            $id = $field['id'] ?? null;
            if ($id === null) {
                continue;
            }
            $type = $field['type'] ?? '';
            if ($type === 'file_upload') {
                $fileFieldIds[$id] = true;
            } elseif ($type === 'checkboxes') {
                $checkboxFieldIds[$id] = true;
            }
        }
        if (empty($fileFieldIds) && empty($checkboxFieldIds)) {
            return $answers;
        }
        foreach ($answers as $fieldId => $value) {
            // De-duplicate multi-select answers so a crafted payload can't double-count
            // an option in analytics/exports.
            if (isset($checkboxFieldIds[$fieldId]) && is_array($value)) {
                $answers[$fieldId] = array_values(array_unique($value));
                continue;
            }
            if (!isset($fileFieldIds[$fieldId]) || !is_array($value)) {
                continue;
            }
            $kept = [];
            foreach ($value as $item) {
                // Only an item with a server-issued upload id is a file. Anything
                // else — including an item carrying just an attacker-chosen `url` —
                // is dropped rather than stored, so the reviewer-facing link can
                // only ever point at /api/files/.
                if (!is_array($item) || !isset($item['id'], $item['originalFilename'])) {
                    continue;
                }
                $kept[] = $item;
            }
            $answers[$fieldId] = $kept;
            $value = $kept;
            foreach ($value as $i => $item) {
                $answers[$fieldId][$i]['url'] = '/api/files/' . rawurlencode($formId)
                    . '/' . rawurlencode((string) $item['id'])
                    . '/' . rawurlencode((string) $item['originalFilename']);
            }
        }
        return $answers;
    }

    /**
     * Strip non-input answers (calculated/statement/welcome/thank-you/hidden fields and unknown
     * field ids) from a programmatic submission. Shared by the External API and MCP write paths —
     * one implementation so the two owner-programmatic surfaces can't drift.
     */
    public function sanitizeSubmittedAnswers(array $fields, mixed $answers): array
    {
        if (!is_array($answers)) {
            return [];
        }

        $inputFieldIds = [];
        $nonInputTypes = ['calculated', 'section', 'statement', 'welcome_screen', 'thank_you', 'hidden'];
        foreach ($fields as $field) {
            $id = $field['id'] ?? null;
            if (!$id) {
                continue;
            }
            $type = $field['type'] ?? 'short_text';
            if (!in_array($type, $nonInputTypes, true)) {
                $inputFieldIds[$id] = true;
            }
        }

        $sanitized = [];
        foreach ($answers as $fieldId => $value) {
            if (isset($inputFieldIds[$fieldId])) {
                $sanitized[$fieldId] = $value;
            }
        }

        return $sanitized;
    }

    /**
     * What a partial update is refused for: what it sends, and what it makes wrong elsewhere (a
     * choice that makes another field required). Not what was wrong with the record already: a
     * field made required since, or a choice taken away, refused every edit of its other fields.
     *
     * @param array<string, string> $errors of the record as it would be, by field
     * @param array<string, mixed> $given the answers sent
     * @param callable(): array<string, string> $before the errors of the record as it is
     * @return array<string, string>
     */
    public static function errorsOfEdit(array $errors, array $given, callable $before): array
    {
        $elsewhere = array_diff_key($errors, $given);
        return $elsewhere === [] ? $errors : array_diff_key($errors, array_intersect_key($elsewhere, $before()));
    }

    /**
     * Validate answers against the form's field definitions: conditional required/visibility,
     * per-type shape checks, and builder-configured rules. Returns fieldId → error message
     * (empty = valid). Shared by the External API and MCP write paths (the same checks the
     * public submit path applies in ResponseController::validateAnswers).
     */
    public function validateSubmittedAnswers(array $fields, array $answers): array
    {
        // An answer past MAX_ANSWER_DEPTH or MAX_ANSWER_VALUES is refused by name, before
        // anything is evaluated (the evaluation below does not see it either).
        $errors = $this->answerShapeErrors($fields, $answers);

        // Honor conditional visibility (same as the public path) so a
        // conditionally-hidden required field doesn't reject a valid submission.
        $visibility = $this->computeFieldVisibility($fields, $answers);

        foreach ($fields as $field) {
            $fieldId = $field['id'] ?? null;
            if (!$fieldId) continue;
            if (isset($errors[$fieldId])) continue;

            $fieldType = $field['type'] ?? 'short_text';
            if (in_array($fieldType, ['section', 'statement', 'welcome_screen', 'thank_you', 'calculated', 'hidden'], true)) continue;

            // Hidden-by-logic fields lose only their REQUIRED status; an answer that
            // arrives for one is still type-checked (see ResponseController).
            $fieldVis = $visibility[$fieldId] ?? ['visible' => true, 'required' => (bool)($field['required'] ?? false)];
            $isRequired = $fieldVis['visible'] && $fieldVis['required'];
            $value = $answers[$fieldId] ?? null;

            $isEmpty = $value === null || $value === '' || $value === [] || (is_string($value) && trim($value) === '');

            if ($isRequired && $isEmpty) {
                $errors[$fieldId] = 'This field is required';
                continue;
            }

            if ($isEmpty) continue;

            // Scalar-typed fields must receive a scalar value; a submitted
            // array/object would otherwise reach preg_match() and throw an
            // uncaught TypeError. Reject cleanly as a validation error.
            $scalarTypes = ['short_text', 'long_text', 'email', 'url', 'number', 'phone', 'date', 'datetime', 'time'];
            if (in_array($fieldType, $scalarTypes, true) && !is_scalar($value)) {
                $errors[$fieldId] = 'Invalid value';
                continue;
            }

            // Generic oversized-scalar guard (mirrors the public path's 100k cap).
            if (is_scalar($value) && strlen((string) $value) > 100000) {
                $errors[$fieldId] = 'Value is too long';
                continue;
            }

            // Type-specific validation (mirrors ResponseController::validateFieldType)
            switch ($fieldType) {
                case 'email':
                    if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
                        $errors[$fieldId] = 'Invalid email address';
                    }
                    break;
                case 'url':
                    if (!filter_var($value, FILTER_VALIDATE_URL)) {
                        $errors[$fieldId] = 'Invalid URL';
                    }
                    break;
                case 'number':
                    if (!is_numeric($value)) {
                        $errors[$fieldId] = 'Must be a number';
                    } elseif (strlen((string) $value) > 64) {
                        $errors[$fieldId] = 'Number is too long';
                    }
                    break;
                case 'phone':
                    // Accept E.164 format (+[1-9]...) or legacy loose format (must contain at least 6 digits)
                    if (!is_string($value) || !preg_match('/^\+[1-9]\d{6,14}$/', $value) &&
                        !preg_match('/^[\d\s\-\+\(\)\.]+$/', $value)) {
                        $errors[$fieldId] = 'Invalid phone number format';
                    }
                    // Require at least 6 actual digits in loose format
                    if (!isset($errors[$fieldId]) && !preg_match('/^\+[1-9]\d{6,14}$/', $value)) {
                        $digitCount = preg_match_all('/\d/', $value);
                        if ($digitCount < 6) {
                            $errors[$fieldId] = 'Phone number must contain at least 6 digits';
                        }
                    }
                    break;
                case 'date':
                case 'datetime':
                case 'time':
                    if (is_string($value) && strlen($value) > 100) {
                        $errors[$fieldId] = 'Invalid date/time format';
                    }
                    break;
                case 'rating':
                    $properties = $field['properties'] ?? [];
                    $maxStars = $properties['maxStars'] ?? 5;
                    if (!is_numeric($value) || $value < 1 || $value > $maxStars) {
                        $errors[$fieldId] = "Rating must be between 1 and {$maxStars}";
                    }
                    break;
                case 'scale':
                    [$min, $max] = self::scaleRange($field);
                    if (!is_numeric($value) || $value < $min || $value > $max) {
                        $errors[$fieldId] = "Value must be between {$min} and {$max}";
                    }
                    break;
                case 'dropdown':
                case 'multiple_choice':
                    $properties = $field['properties'] ?? [];
                    $options = $properties['options'] ?? [];
                    $allowedValues = array_column($options, 'value');
                    if (!in_array($value, $allowedValues, true)) {
                        $errors[$fieldId] = 'Invalid selection';
                    }
                    break;
                case 'checkboxes':
                    if (!is_array($value)) {
                        $errors[$fieldId] = 'Invalid selection format';
                    } else {
                        $properties = $field['properties'] ?? [];
                        $options = $properties['options'] ?? [];
                        $allowedValues = array_column($options, 'value');
                        if (count($value) > max(count($allowedValues), 1)) {
                            $errors[$fieldId] = 'Too many selections';
                        } else {
                            foreach ($value as $selected) {
                                if (!in_array($selected, $allowedValues, true)) {
                                    $errors[$fieldId] = 'Invalid selection';
                                    break;
                                }
                            }
                        }
                    }
                    break;
                case 'location':
                    if (!is_array($value)) {
                        $errors[$fieldId] = 'Invalid location format';
                    } elseif (!isset($value['latitude'], $value['longitude'])) {
                        $errors[$fieldId] = 'Location must include latitude and longitude';
                    } elseif (!is_numeric($value['latitude']) || !is_numeric($value['longitude'])) {
                        $errors[$fieldId] = 'Latitude and longitude must be numbers';
                    } elseif ($value['latitude'] < -90 || $value['latitude'] > 90) {
                        $errors[$fieldId] = 'Latitude must be between -90 and 90';
                    } elseif ($value['longitude'] < -180 || $value['longitude'] > 180) {
                        $errors[$fieldId] = 'Longitude must be between -180 and 180';
                    }
                    break;
                case 'linked_record':
                    // A reference is a record id, or a list of them. Nested arrays used
                    // to be stored verbatim and then crashed every reader that indexed a
                    // cache with the value (TypeError → 500 on the owner's responses
                    // list, the CSV export and the app record list — permanently).
                    foreach ((is_array($value) ? $value : [$value]) as $ref) {
                        if (is_int($ref)) {
                            continue; // stored as text, see beforeCalculation()
                        }
                        if (!is_string($ref) || $ref === '' || strlen($ref) > 64 || !preg_match('/^[A-Za-z0-9_-]+$/', $ref)) {
                            $errors[$fieldId] = 'Invalid linked record reference';
                            break;
                        }
                    }
                    if (is_array($value) && count($value) > 200) {
                        $errors[$fieldId] = 'Too many linked records';
                    }
                    break;
                case 'file_upload':
                    if (!is_array($value)) {
                        $errors[$fieldId] = 'Invalid file upload format';
                    } else {
                        $props = $field['properties'] ?? [];
                        $maxFiles = $props['maxFiles'] ?? 20;
                        if (empty($props['allowMultiple']) && count($value) > 1) {
                            $errors[$fieldId] = 'Only one file is allowed for this field';
                        } elseif (count($value) > $maxFiles) {
                            $errors[$fieldId] = "Maximum of {$maxFiles} files allowed";
                        } else {
                            foreach ($value as $item) {
                                if (!is_array($item) || !isset($item['id']) || !isset($item['originalFilename'])) {
                                    $errors[$fieldId] = 'Invalid file metadata';
                                    break;
                                }
                                // Filename must be a string within the 255-char cap (mirrors the public path).
                                if (!is_string($item['originalFilename']) || mb_strlen($item['originalFilename']) > 255) {
                                    $errors[$fieldId] = 'Invalid file name';
                                    break;
                                }
                            }
                        }
                    }
                    break;
                case 'short_text':
                case 'long_text':
                    if (is_string($value)) {
                        $maxLength = $fieldType === 'short_text' ? 1000 : 50000;
                        if (mb_strlen($value) > $maxLength) {
                            $errors[$fieldId] = "Text exceeds maximum length of {$maxLength} characters";
                        }
                    }
                    break;
            }

            // Builder-configured rules (min/maxLength, min/max, pattern, number bounds, date format)
            if (!isset($errors[$fieldId])) {
                $ruleError = $this->validateFieldRules($field, $value);
                if ($ruleError) {
                    $errors[$fieldId] = $ruleError;
                }
            }
        }

        return $errors;
    }

    /**
     * Enforce builder-configured validation server-side. The client enforces these rules,
     * but the External API and any crafted POST bypass the client — so every write path
     * must re-check. Returns an error message, or null if the value passes. Call with a
     * non-empty value (required/empty handling lives in each controller's validateAnswers).
     *
     * @param mixed $value
     */
    public function validateFieldRules(array $field, $value): ?string
    {
        $type = $field['type'] ?? 'short_text';
        $p = $field['properties'] ?? [];

        // Number: min/max from properties (the builder only emits these as native input attrs).
        if ($type === 'number' && is_numeric($value)) {
            $n = (float) $value;
            if (isset($p['min']) && $p['min'] !== '' && is_numeric($p['min']) && $n < (float) $p['min']) {
                return 'Minimum value is ' . $p['min'];
            }
            if (isset($p['max']) && $p['max'] !== '' && is_numeric($p['max']) && $n > (float) $p['max']) {
                return 'Maximum value is ' . $p['max'];
            }
        }

        // Date/time/datetime: reject malformed strings rather than storing junk.
        if (is_string($value) && $value !== '') {
            if ($type === 'date' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                return 'Invalid date format';
            }
            if ($type === 'time' && !preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', $value)) {
                return 'Invalid time format';
            }
            if ($type === 'datetime' && !preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{1,2}:\d{2}/', $value)) {
                return 'Invalid date/time format';
            }
        }

        // Builder validation-rules array (minLength/maxLength/min/max/pattern).
        $rules = $field['validation'] ?? null;
        if (!is_array($rules)) {
            return null;
        }
        foreach ($rules as $rule) {
            if (!is_array($rule)) {
                continue;
            }
            $msg = (isset($rule['message']) && $rule['message'] !== '') ? (string) $rule['message'] : 'Invalid value';
            $rval = $rule['value'] ?? null;
            switch ($rule['type'] ?? '') {
                case 'minLength':
                    if (is_string($value) && $value !== '' && $this->browserLength($value) < (int) $rval) {
                        return $msg;
                    }
                    break;
                case 'maxLength':
                    if (is_string($value) && $this->browserLength($value) > (int) $rval) {
                        return $msg;
                    }
                    break;
                case 'min':
                    if (is_numeric($value) && (float) $value < (float) $rval) {
                        return $msg;
                    }
                    break;
                case 'max':
                    if (is_numeric($value) && (float) $value > (float) $rval) {
                        return $msg;
                    }
                    break;
                case 'pattern':
                    if (is_string($value) && $value !== '' && is_string($rval) && $rval !== '') {
                        // PCRE's backtrack limit stops a pattern that runs away, and that fails
                        // closed below, so what a pattern looks like needs no check here.
                        if (strlen($rval) > 500) {
                            return $msg;
                        }
                        $ok = @preg_match($this->pcreFromJs($rval), $value);
                        // What PCRE can't read at all (a lookbehind of no fixed length, say) the
                        // browser has already judged, and refusing here would refuse every answer.
                        if ($ok === false && preg_last_error() === PREG_INTERNAL_ERROR) {
                            break;
                        }
                        if ($ok !== 1) {
                            return $msg; // fail closed on no-match or a pattern that ran away
                        }
                    }
                    break;
                case 'custom':
                    // Not checked, on purpose, and not by any screen either: the public form and
                    // the app runtime skip it, and the builder no longer offers it and marks a saved
                    // one "not checked". Such rules never ran anywhere, under three meanings that
                    // disagree (the editor's test ran a function body, the browser hook an
                    // expression, FormLogicService::validateField read truthy as valid), so turning
                    // them on now would start refusing records on stored forms by code nobody saw
                    // run. A check that must hold belongs in the onSubmit script, which returns
                    // { reject: true, message } to refuse.
                    break;
            }
        }
        return null;
    }

    /**
     * Re-validate each submitted file_upload answer against the constraints of the SPECIFIC
     * field it's attached to, by re-reading the stored file (server-detected MIME + real size).
     * This pins a file to its field at submission time, so a file accepted by a lax upload
     * field can't be reused under a stricter field, and forged/cross-form file ids are rejected.
     * Returns a map of fieldId => error message (empty when all files pass).
     *
     * FILE-PRIV-001 — attachment ownership. $answers is BY REF because every file item's
     * transient `claimToken` (echoed back from the upload response) is verified here and then
     * STRIPPED so it never persists. A referenced file must be attachable by THIS caller:
     *  - still PENDING: the authenticated submitter must be its uploader, or the caller must
     *    present the upload claim token, or be the form owner (who can read every file of the
     *    form anyway). Pre-claim markers ("legacy") stay attachable until the TTL sweeps them.
     *  - already COMMITTED (attached to some response): only re-attachable when kept on the
     *    SAME response being updated ($context['existingResponseId']), by the form owner, or
     *    by the authenticated submitter it already belongs to — so one submitter can never
     *    graft another submitter's file onto their own response.
     * Unauthorized ids get the same message as missing files (no existence oracle).
     *
     * @param array<string,mixed> $answers
     * @param array{submitterUserId?: ?string, isOwner?: bool, existingResponseId?: ?string}|null $context
     *   null = fully anonymous caller (claim tokens only).
     * @return array<string, string>
     */
    public function validateFileAnswers(array $fields, array &$answers, string $formId, ?array $context = null): array
    {
        $errors = [];
        if ($this->fileStorageService === null) {
            return $errors; // no storage access here; the upload-time check already ran
        }
        $submitterUserId = isset($context['submitterUserId']) && is_string($context['submitterUserId']) && $context['submitterUserId'] !== ''
            ? $context['submitterUserId'] : null;
        $isOwner = (bool) ($context['isOwner'] ?? false);
        $existingFileIds = null;
        if (is_string($context['existingResponseId'] ?? null) && $context['existingResponseId'] !== '') {
            $existing = $this->getResponse($formId, $context['existingResponseId']);
            $existingFileIds = is_array($existing['answers'] ?? null)
                ? $this->fileUploadIds($existing['answers'], self::fileFieldIdSet($fields))
                : [];
        }
        foreach ($fields as $field) {
            $id = $field['id'] ?? null;
            if (($field['type'] ?? '') !== 'file_upload' || !$id) {
                continue;
            }
            $value = $answers[$id] ?? null;
            if (!is_array($value) || $value === []) {
                continue;
            }
            $props = $field['properties'] ?? [];
            $accepted = is_array($props['acceptedFileTypes'] ?? null) ? $props['acceptedFileTypes'] : [];
            $maxSize = (int) ($props['maxFileSize'] ?? 0);
            // maxFileSize is bytes from the builder but MB from templates/packs (same heuristic
            // as FileController::fileUploadConstraints).
            if ($maxSize > 0 && $maxSize < 1024) {
                $maxSize *= 1024 * 1024;
            }
            $label = (string) ($field['label'] ?? 'File');
            foreach ($value as $i => $item) {
                if (!is_array($item) || empty($item['id'])) {
                    continue; // metadata shape is validated separately
                }
                // Pull + strip the transient claim token before anything can persist it.
                $claimToken = is_string($item['claimToken'] ?? null) ? $item['claimToken'] : null;
                unset($answers[$id][$i]['claimToken']);
                $fileId = (string) $item['id'];
                $path = $this->fileStorageService->getFilePath($formId, $fileId);
                if ($path === null) {
                    $errors[$id] = "$label: uploaded file could not be found";
                    break;
                }
                if (!$this->mayAttachFile($formId, $fileId, $claimToken, $submitterUserId, $isOwner, $existingFileIds, $fields)) {
                    $errors[$id] = "$label: uploaded file could not be found";
                    break;
                }
                $size = @filesize($path);
                if ($maxSize > 0 && $size !== false && $size > $maxSize) {
                    $errors[$id] = "$label: file exceeds the size limit for this field";
                    break;
                }
                if (!empty($accepted)) {
                    $mime = $this->fileStorageService->getMimeType($path);
                    $name = (string) ($item['originalFilename'] ?? '');
                    if (!$this->fileStorageService->matchesAcceptedType($mime, $name, $accepted)) {
                        $errors[$id] = "$label: file type is not allowed for this field";
                        break;
                    }
                }
            }
        }
        return $errors;
    }

    /**
     * The FILE-PRIV-001 attachment decision for one file id (see validateFileAnswers).
     *
     * @param string[]|null $existingFileIds file ids already on the response being updated
     * @param array<int, array<string, mixed>> $fields the form's field definitions
     */
    private function mayAttachFile(
        string $formId,
        string $fileId,
        ?string $claimToken,
        ?string $submitterUserId,
        bool $isOwner,
        ?array $existingFileIds,
        array $fields
    ): bool {
        if ($isOwner) {
            return true;
        }
        $info = $this->fileStorageService?->uploadClaimInfo($formId, $fileId);
        if ($info === null) {
            return false; // file vanished between checks
        }
        if ($info['pending']) {
            if ($info['legacy']) {
                return true; // pre-claim upload still in its TTL window (deploy grandfather)
            }
            if ($info['uploader'] !== null && $submitterUserId !== null && $info['uploader'] === $submitterUserId) {
                return true;
            }
            return $info['claimHash'] !== null
                && $claimToken !== null
                && hash_equals($info['claimHash'], hash('sha256', $claimToken));
        }
        // Committed file: keeping it on the same response, or re-attaching one's own.
        if ($existingFileIds !== null && in_array($fileId, $existingFileIds, true)) {
            return true;
        }
        return $submitterUserId !== null && $this->userOwnsFile($formId, $fileId, $submitterUserId, $fields);
    }

    /**
     * Get all responses for a form
     */
    /**
     * Indexed answer-equality lookups (audit AOK-FLOW-001): flow list nodes
     * and the app-logic upsert matcher push their eq filters here so a match
     * BEYOND the row limit is found by the database, never silently missed by
     * a client-side scan of the newest N rows. CAST-to-TEXT mirrors the flow
     * node's loose equality (a numeric answer still matches its string form).
     */
    private function applyAnswersEq(array $options, array &$conditions, array &$params): void
    {
        if (empty($options['answersEq']) || !is_array($options['answersEq'])) {
            return;
        }
        $i = 0;
        foreach ($options['answersEq'] as $field => $value) {
            if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', (string) $field)) {
                continue; // field ids are machine keys; ignore anything else
            }
            $i++;
            $conditions[] = "CAST(json_extract(answers, '$.\"" . $field . "\"') AS TEXT) = :ans_eq_{$i}";
            $params["ans_eq_{$i}"] = (string) $value;
        }
    }

    /**
     * Server-side grid sorting: build the ORDER BY for a responses list from
     * `$options['sort']` (a built-in column — 'submittedAt'/'submitted_at',
     * 'status' — or an answer-field machine key) and `$options['sortDir']`
     * ('asc'|'desc', default desc). Sorting happens in the DATABASE so it
     * composes with LIMIT/OFFSET pagination — a grid never has to load every
     * row and sort client-side.
     *
     * SQL-injection posture: ORDER BY cannot take bound parameters, so both
     * interpolated pieces are strictly constrained — the direction collapses
     * to the literal ASC/DESC, and a field key must pass the SAME
     * `[A-Za-z0-9_]{1,64}` allowlist as the answersEq pushdown (anything else
     * falls back to the default order). Answer sorting goes through
     * `answer_sort_key`, so numeric answers sort numerically and text answers
     * sort alphabetically whatever their case or accent; `submitted_at` breaks
     * ties for a stable pagination order across pages.
     */
    public static function buildResponsesOrderBy(array $options): string
    {
        $dir = strtolower((string) ($options['sortDir'] ?? 'desc')) === 'asc' ? 'ASC' : 'DESC';
        $sort = (string) ($options['sort'] ?? '');
        if ($sort === 'submittedAt' || $sort === 'submitted_at') {
            return " ORDER BY submitted_at {$dir}, id {$dir}";
        }
        if ($sort === 'status') {
            return " ORDER BY status COLLATE NOCASE {$dir}, submitted_at DESC";
        }
        if ($sort !== '' && preg_match('/^[A-Za-z0-9_]{1,64}$/', $sort)) {
            return " ORDER BY answer_sort_key(json_extract(answers, '$.\"" . $sort . "\"')) {$dir}, submitted_at DESC";
        }
        return " ORDER BY submitted_at DESC";
    }

    /**
     * §9.2 gate: content-dependent list options (answer filters, answer-field
     * sorting) are refused for private forms — the stored `answers` column is
     * ciphertext, so any json_extract-based filter/sort would silently return
     * wrong/empty results. Listing WITHOUT those options stays allowed (plan:
     * list/paginate by non-content columns is a server responsibility).
     *
     * @throws PrivateFormEncryptedException
     */
    private function assertOptionsReadableOnPrivate(string $formId, array $options): void
    {
        $contentDependent =
            !empty($options['answersEq'])
            || !empty($options['answersGte'])
            || !empty($options['answersLte'])
            || !empty($options['answersPhoneEq'])
            || (
                isset($options['sort'])
                && is_string($options['sort'])
                && $options['sort'] !== ''
                && !in_array($options['sort'], ['submittedAt', 'submitted_at', 'status'], true)
            );
        if ($contentDependent) {
            $this->assertNotPrivate($formId);
        }
    }

    /**
     * The rows public records may draw from: as the reports they sit beside, never a draft or
     * something the owner archived.
     *
     * @return array<int, array<string, mixed>>
     */
    public function publicRows(string $formId, int $limit): array
    {
        $this->assertNotPrivate($formId);
        return array_values(array_filter(
            $this->getFormResponses($formId, ['limit' => $limit]),
            static fn (array $row): bool => !in_array($row['status'] ?? null, self::NOT_PUBLIC_STATUSES, true)
        ));
    }

    public function getFormResponses(string $formId, array $options = []): array
    {
        $this->assertOptionsReadableOnPrivate($formId, $options);
        $options = self::withDateBounds($options);

        if ($this->nativeTableBridge !== null && ($binding = $this->nativeTableBridge->resolveBinding($formId)) !== null) {
            return $this->nativeTableBridge->listResponses($binding, $options);
        }

        if (!$this->sqlite->formDatabaseExists($formId)) {
            return [];
        }

        $db = $this->sqlite->getFormDatabase($formId);

        $sql = "SELECT * FROM responses";
        $params = [];
        $conditions = [];

        // Status filter
        if (!empty($options['status'])) {
            $conditions[] = "status = :status";
            $params['status'] = $options['status'];
        }

        // Scope filter: restrict to responses submitted by a specific user
        if (!empty($options['submittedByUserId'])) {
            $conditions[] = "json_extract(metadata, '$.submittedByUserId') = :submitted_by";
            $params['submitted_by'] = $options['submittedByUserId'];
        }

        self::applyDateBounds($options, $conditions, $params);

        // What changed since a time, for a client keeping its own copy. Paged by
        // (updated_at, id) rather than by offset: a record changed while the
        // client pages moves to the end instead of shifting one it has not read
        // onto a page it already has.
        $changedSince = is_string($options['updatedSince'] ?? null) && $options['updatedSince'] !== '';
        if ($changedSince) {
            if (is_string($options['afterId'] ?? null) && $options['afterId'] !== '') {
                $conditions[] = "(updated_at > :updated_since OR (updated_at = :updated_since_same AND id > :after_id))";
                $params['updated_since'] = $options['updatedSince'];
                $params['updated_since_same'] = $options['updatedSince'];
                $params['after_id'] = $options['afterId'];
            } else {
                $conditions[] = "updated_at >= :updated_since";
                $params['updated_since'] = $options['updatedSince'];
            }
        }

        // The page after a record an export has already read (EXPORT_ORDER, pageEnd).
        if (is_array($options['before'] ?? null)) {
            $conditions[] = "(submitted_at, id) < (:before_at, :before_id)";
            $params['before_at'] = $options['before']['submittedAt'];
            $params['before_id'] = $options['before']['id'];
        }

        // Indexed answer-equality lookups (audit AOK-FLOW-001).
        $this->applyAnswersEq($options, $conditions, $params);
        // Phone-normalized lookups (flow filter op `phone_eq`): a coarse
        // ordered-digit LIKE narrows in SQL, the exact digits check runs below.
        $this->applyAnswersPhoneEq($options, $conditions, $params);
        // Range bounds (flow filter ops `gte`/`lte`).
        $this->applyAnswersRange($options, $conditions, $params);

        if (!empty($conditions)) {
            $sql .= " WHERE " . implode(' AND ', $conditions);
        }

        $sql .= $changedSince ? " ORDER BY updated_at ASC, id ASC" : self::buildResponsesOrderBy($options);

        // Pagination (clamp to safe ranges)
        $limit = max(1, min((int)($options['limit'] ?? 100), 1000));
        $offset = max(0, (int)($options['offset'] ?? 0));
        $sql .= " LIMIT :limit OFFSET :offset";

        $stmt = $db->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue('limit', (int)$limit, PDO::PARAM_INT);
        $stmt->bindValue('offset', (int)$offset, PDO::PARAM_INT);
        $stmt->execute();

        $rows = $stmt->fetchAll();
        // Exact phone check over the coarse SQL candidates (see applyAnswersPhoneEq).
        if (!empty($options['answersPhoneEq']) && is_array($options['answersPhoneEq'])) {
            $rows = array_values(array_filter($rows, function (array $row) use ($options): bool {
                $answers = json_decode((string) ($row['answers'] ?? ''), true);
                if (!is_array($answers)) {
                    return false;
                }
                foreach ($options['answersPhoneEq'] as $field => $wanted) {
                    if (!self::phoneDigitsMatch((string) ($answers[$field] ?? ''), (string) $wanted)) {
                        return false;
                    }
                }
                return true;
            }));
        }
        return $this->formatResponses($db, $rows);
    }

    /**
     * The options with `from` and `to` as a record's times are stored: UTC, YYYY-MM-DD HH:MM:SS. A
     * day alone is all of that day. Compared as they were sent, a `to` of one day left the day out,
     * and an ISO time came after every time of its day.
     *
     * @param array<string, mixed> $options
     * @param int $minutesAhead how far the caller's days are ahead of UTC's
     * @return array<string, mixed>
     * @throws ResponseListRefused when one is neither a date nor a time
     */
    public static function withDateBounds(array $options, int $minutesAhead = 0): array
    {
        foreach (['from' => '00:00:00', 'to' => '23:59:59'] as $name => $endOfDay) {
            $given = $options[$name] ?? null;
            if (empty($given)) {
                continue;
            }
            $value = is_string($given) ? trim($given) : '';
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})([T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?)?$/D', $value, $part) !== 1
                || !checkdate((int) $part[2], (int) $part[3], (int) $part[1])) {
                throw new ResponseListRefused("`{$name}` is a UTC date or time: YYYY-MM-DD, YYYY-MM-DD HH:MM:SS or ISO 8601.");
            }
            try {
                $utc = new \DateTimeZone('UTC');
                $at = isset($part[4])
                    ? (new \DateTimeImmutable($value, $utc))->setTimezone($utc)
                    : (new \DateTimeImmutable("$value $endOfDay", $utc))->modify(sprintf('%+d minutes', -$minutesAhead));
            } catch (\Exception) {
                throw new ResponseListRefused("`{$name}` is not a time there is.");
            }
            $options[$name] = $at->format('Y-m-d H:i:s');
        }
        return $options;
    }

    /** @param array<string, mixed> $options as withDateBounds() gives them */
    private static function applyDateBounds(array $options, array &$conditions, array &$params): void
    {
        foreach (['from' => '>=', 'to' => '<='] as $name => $op) {
            if (!empty($options[$name])) {
                $conditions[] = "submitted_at {$op} :{$name}";
                $params[$name] = $options[$name];
            }
        }
    }

    /**
     * How an export reads a form: newest first, each page starting after the last record of the one
     * before (pageEnd), in getFormResponses' `before`. By offset, every record arriving during the
     * export pushes one already read onto the next page, and every one deleted hides one.
     */
    public const EXPORT_ORDER = ['sort' => 'submittedAt', 'sortDir' => 'desc'];

    /**
     * Where the next page of an export starts.
     *
     * @param array<int, array<string, mixed>> $batch
     * @return array{submittedAt: mixed, id: mixed}|null
     */
    public static function pageEnd(array $batch): ?array
    {
        $last = $batch === [] ? null : $batch[array_key_last($batch)];
        return $last === null ? null : ['submittedAt' => $last['submittedAt'], 'id' => $last['id']];
    }

    private const RETENTION_BATCH = 500;

    /** How many times mergeEdit merges an edit over the stored record before giving up. */
    private const MERGE_ATTEMPTS = 5;

    /** How long a submission waits behind another's script on a capped form: a worker waits with it. */
    private const QUOTA_WAIT_FOR_SCRIPT_SECONDS = 1;

    /** How long a deleted record's tombstone is kept. */
    public const TOMBSTONE_DAYS = 180;

    /**
     * The records of a form deleted at or after `$since` (UTC `Y-m-d H:i:s`),
     * oldest first: `{deleted: [{id, deletedAt}], complete, since}`.
     *
     * `since` is the time from which the list is whole: tombstones are kept for
     * TOMBSTONE_DAYS and were not written before the form's database had them,
     * so a client whose last sync is older than `since` must compare its whole
     * copy instead. `complete` is false when the list was cut at `$limit`.
     *
     * A form kept in an app's table lists the records deleted through FormLogic (one delete, a
     * clear: recordNativeTombstones) whose key no row has been given again. The app deletes rows
     * of its own, and anything else that can write to its database can, unseen: that list is never
     * whole, so it is never `complete`, and `since` is now, the time from which a client is told to
     * compare its whole copy (the rule above, for any client that reads `since` alone).
     *
     * @return array{deleted: list<array{id: string, deletedAt: string}>, complete: bool, since: string}
     */
    public function getResponseTombstones(string $formId, string $since, int $limit = 5000): array
    {
        $now = gmdate('Y-m-d H:i:s');
        if ($this->nativeTableBridge !== null && ($binding = $this->nativeTableBridge->resolveBinding($formId)) !== null) {
            $deleted = [];
            if ($this->sqlite->formDatabaseExists($formId)) {
                $deleted = $this->readTombstones($formId, $since, $limit)[0];
                $gone = array_flip($this->nativeTableBridge->stillGone($binding, array_column($deleted, 'id')));
                $deleted = array_values(array_filter($deleted, static fn (array $d): bool => isset($gone[$d['id']])));
            }
            return ['deleted' => $deleted, 'complete' => false, 'since' => $now];
        }
        if (!$this->sqlite->formDatabaseExists($formId)) {
            // Never had a record, so nothing was ever deleted.
            return ['deleted' => [], 'complete' => true, 'since' => $now];
        }
        [$deleted, $complete, $horizon] = $this->readTombstones($formId, $since, $limit);
        return ['deleted' => $deleted, 'complete' => $complete, 'since' => $horizon];
    }

    /**
     * The tombstones of a form's own database deleted at or after `$since`, oldest first, after
     * those older than TOMBSTONE_DAYS are pruned: the list (at most `$limit`), whether it was not
     * cut at the limit, and the time from which it is whole.
     *
     * @return array{0: list<array{id: string, deletedAt: string}>, 1: bool, 2: string}
     */
    private function readTombstones(string $formId, string $since, int $limit): array
    {
        $now = gmdate('Y-m-d H:i:s');
        $db = $this->sqlite->getFormDatabase($formId);
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::TOMBSTONE_DAYS * 86400);
        try {
            $db->prepare('DELETE FROM response_tombstones WHERE deleted_at < :cutoff')->execute(['cutoff' => $cutoff]);
        } catch (\Throwable $e) {
            // Pruning is housekeeping; the read below is what matters.
            $this->logger->warning('Tombstone prune failed', ['formId' => $formId, 'error' => $e->getMessage()]);
        }
        $began = $db->query("SELECT value FROM form_data WHERE key = 'tombstones_since'")->fetchColumn();
        $horizon = max(is_string($began) && $began !== '' ? $began : $now, $cutoff);

        $stmt = $db->prepare(
            'SELECT id, deleted_at FROM response_tombstones WHERE deleted_at >= :since ORDER BY deleted_at ASC, id ASC LIMIT :limit'
        );
        $stmt->bindValue('since', $since);
        $stmt->bindValue('limit', $limit + 1, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();
        $deleted = array_map(
            static fn (array $r): array => ['id' => (string) $r['id'], 'deletedAt' => (string) $r['deleted_at']],
            array_slice($rows, 0, $limit)
        );
        return [$deleted, count($rows) <= $limit, $horizon];
    }

    /**
     * Tombstones for records of a form kept in an app's table that FormLogic deleted, where a
     * form's own deletions are kept (its database's response_tombstones, which the triggers on its
     * own records fill): the table is the app's, and has no trigger of FormLogic's. Best effort,
     * as the rest of a delete's cross-store cleanup is: the rows are gone already, and a list of a
     * kept table's deletions is never said to be whole (getResponseTombstones).
     *
     * @param list<string> $ids
     */
    private function recordNativeTombstones(string $formId, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $db = null;
        try {
            $db = $this->sqlite->getFormDatabase($formId);
            $at = gmdate('Y-m-d H:i:s');
            $db->beginTransaction();
            $put = $db->prepare('INSERT OR REPLACE INTO response_tombstones (id, deleted_at) VALUES (:id, :at)');
            foreach ($ids as $id) {
                $put->execute(['id' => $id, 'at' => $at]);
            }
            $db->commit();
        } catch (\Throwable $e) {
            if ($db !== null && $db->inTransaction()) {
                $db->rollBack();
            }
            $this->logger->error('Failed to record tombstones after native-table delete', [
                'formId' => $formId, 'count' => count($ids), 'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * A record's version as a client sees it: changes whenever its answers, its
     * status or its updatedAt do. Sent as `etag` by the external API, and
     * matched against `If-Match` before an update is written.
     *
     * A record of an app's table whose row holds no time is given the time it is
     * read (`metadata.timeUnknown`, NativeTableFormBridge::formatRow), which is
     * no version of it: its answers and status are.
     */
    public static function etagOf(array $response): string
    {
        $metadata = is_array($response['metadata'] ?? null) ? $response['metadata'] : [];
        $timeUnknown = isset($metadata['nativeTable']) && ($metadata['timeUnknown'] ?? false) === true;
        $basis = json_encode(
            [$response['answers'] ?? null, $response['status'] ?? null, $timeUnknown ? null : ($response['updatedAt'] ?? null)],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
        );
        return substr(hash('sha256', (string) $basis), 0, 32);
    }

    /**
     * Phone-normalized equality (flow filter op `phone_eq`): both sides reduced
     * to digits, compared on their last-9-digit suffix — the SAME rule the
     * Aokie caller-lookup logic has always used, so '+61 491 570 156' matches
     * '0491570156'. Short numbers (fewer than 6 digits either side) never
     * match: a 3-digit fragment matching everything would be worse than no
     * filter at all.
     */
    public static function phoneDigitsMatch(string $stored, string $wanted): bool
    {
        $a = preg_replace('/\D+/', '', $stored) ?? '';
        $b = preg_replace('/\D+/', '', $wanted) ?? '';
        if (strlen($a) < 6 || strlen($b) < 6) {
            return false;
        }
        return substr($a, -9) === substr($b, -9);
    }

    /**
     * Coarse SQL narrowing for `answersPhoneEq`: the stored value may be
     * formatted arbitrarily ('0491 570 156', '(04) 9157-0156'), so equality
     * can't push down directly. Instead the last four digits of the wanted
     * number, in order with anything between ('%2%4%3%…'), prefilter the rows
     * cheaply; the exact digits comparison runs in PHP over the survivors.
     * False positives just cost a decode — false NEGATIVES are impossible
     * (the true match always contains its own last four digits in order).
     */
    private function applyAnswersPhoneEq(array $options, array &$conditions, array &$params): void
    {
        if (empty($options['answersPhoneEq']) || !is_array($options['answersPhoneEq'])) {
            return;
        }
        $i = 0;
        foreach ($options['answersPhoneEq'] as $field => $value) {
            if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', (string) $field)) {
                continue;
            }
            $digits = preg_replace('/\D+/', '', (string) $value) ?? '';
            if (strlen($digits) < 6) {
                continue; // too short to filter meaningfully; exact check rejects anyway
            }
            $i++;
            $last4 = substr($digits, -4);
            $pattern = '%' . implode('%', str_split($last4)) . '%';
            $conditions[] = "CAST(json_extract(answers, '$.\"" . $field . "\"') AS TEXT) LIKE :ans_ph_{$i}";
            $params["ans_ph_{$i}"] = $pattern;
        }
    }

    /**
     * Range bounds (flow filter ops `gte`/`lte`), pushed down so the window is
     * applied BEFORE the row limit (the aokie business-lookup date window: a
     * capped fetch over a growing Appointments table must not silently drop
     * in-window rows). ISO-date-shaped bounds (YYYY-MM-DD…) narrow in plain SQL
     * — stored ISO dates compare chronologically as TEXT. The rule itself is
     * answers_in_range() (inRange below), which decides every bound: checked on
     * the page that had been read, a price above 100 was looked for among the
     * newest rows only, and the total counted rows that were not in it.
     * `lte` admits missing/NULL fields to mirror the runners (a missing value
     * stringifies to '', which sorts before any bound); `gte` excludes them
     * for the same reason.
     */
    private function applyAnswersRange(array $options, array &$conditions, array &$params): void
    {
        $i = 0;
        $bounds = [];
        foreach (['answersGte' => '>=', 'answersLte' => '<='] as $opt => $cmp) {
            if (empty($options[$opt]) || !is_array($options[$opt])) {
                continue;
            }
            $bounds[$opt] = array_filter($options[$opt], 'is_scalar');
            foreach ($bounds[$opt] as $field => $value) {
                if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', (string) $field)) {
                    continue;
                }
                if (!preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $value)) {
                    continue; // non-date bounds stay client-side
                }
                $i++;
                $path = "json_extract(answers, '$.\"" . $field . "\"')";
                $conditions[] = $cmp === '<='
                    ? "({$path} IS NULL OR CAST({$path} AS TEXT) <= :ans_rng_{$i})"
                    : "CAST({$path} AS TEXT) >= :ans_rng_{$i}";
                $params["ans_rng_{$i}"] = (string) $value;
            }
        }
        if (array_filter($bounds) !== []) {
            $conditions[] = 'answers_in_range(answers, :ans_bounds) = 1';
            $params['ans_bounds'] = json_encode($bounds, JSON_INVALID_UTF8_SUBSTITUTE);
        }
    }

    /** SQL's answers_in_range(answers, bounds), on every form's own database (SQLiteConnection). */
    public static function inRange(?string $answers, ?string $bounds): int
    {
        $answers = json_decode((string) $answers, true);
        return (int) self::answersWithinRange(is_array($answers) ? $answers : [], (array) json_decode((string) $bounds, true));
    }

    /**
     * Whether a record is within its `gte` and `lte` bounds: numeric-first, string-fallback
     * comparison mirroring `numericCompare` in nodes.ts and `numeric_compare` in the desktop
     * runner. A form bound to an app's table checks its rows with this too
     * (NativeTableFormBridge), so both stores answer by the one rule.
     *
     * @param array<array-key, mixed> $answers
     * @param array<string, mixed> $options
     */
    public static function answersWithinRange(array $answers, array $options): bool
    {
        $cmp = static function ($stored, $bound): int {
            if (is_numeric($stored) && is_numeric($bound)) {
                return (float) $stored <=> (float) $bound;
            }
            return strcmp((string) (is_scalar($stored) ? $stored : ''), (string) $bound);
        };
        foreach ((array) ($options['answersGte'] ?? []) as $field => $bound) {
            if ($cmp($answers[$field] ?? '', $bound) < 0) {
                return false;
            }
        }
        foreach ((array) ($options['answersLte'] ?? []) as $field => $bound) {
            if ($cmp($answers[$field] ?? '', $bound) > 0) {
                return false;
            }
        }
        return true;
    }

    /**
     * True if $fileId is attached to a response submitted by $userId on $formId — an UNBOUNDED lookup
     * (no pagination) so a view-own member can reach their own upload no matter how many responses they
     * have (getFormResponses caps at 100).
     *
     * The LIKE is only a cheap PREFILTER: the caller-supplied id could appear as a plain text answer, so
     * a raw substring match would let a view-own member grant themselves access to another user's file by
     * typing its id into a text field. We therefore decode each candidate and require the id to appear as
     * a real file-upload metadata object ({ id, storedFilename }) under one of the form's file_upload
     * fields ($fields, the form's field definitions) — exact ownership, not substring.
     *
     * @param array<int, array<string, mixed>> $fields
     */
    public function userOwnsFile(string $formId, string $fileId, string $userId, array $fields): bool
    {
        $fileFields = self::fileFieldIdSet($fields);
        if ($fileId === '' || $fileFields === []) {
            return false;
        }
        if ($this->nativeTableBridge !== null && ($binding = $this->nativeTableBridge->resolveBinding($formId)) !== null) {
            foreach ($this->nativeTableBridge->responsesHolding($binding, $fileId) ?? [] as ['response' => $record]) {
                if ($userId !== '' && ($record['metadata']['submittedByUserId'] ?? null) === $userId
                    && in_array($fileId, $this->fileUploadIds($record['answers'], $fileFields), true)) {
                    return true;
                }
            }
            return false;
        }
        if (!$this->sqlite->formDatabaseExists($formId)) {
            return false;
        }
        $db = $this->sqlite->getFormDatabase($formId);
        $needle = '%' . strtr($fileId, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';
        $stmt = $db->prepare(
            "SELECT answers FROM responses
             WHERE json_extract(metadata, '$.submittedByUserId') = :uid
               AND answers LIKE :needle ESCAPE '\\'"
        );
        $stmt->bindValue('uid', $userId);
        $stmt->bindValue('needle', $needle);
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $answersJson) {
            $answers = json_decode((string) $answersJson, true);
            if (is_array($answers) && in_array($fileId, $this->fileUploadIds($answers, $fileFields), true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * True if ANY response of $formId still references $fileId as a real file-upload attachment —
     * the authoritative check behind the deferred file GC (FILE-PRIV-001): a physical file may
     * only be deleted once this says no. Same LIKE-prefilter + exact-object-match discipline as
     * userOwnsFile (a bare id in a text answer is not a reference), but under ANY answer key: a
     * file left under a field since deleted or retyped is kept rather than collected.
     *
     * A form kept in an app's table has its records there, so the table is asked as well. When it
     * cannot say (the app is gone, its database cannot be read, a demo's visitor has a copy of
     * it), the file is taken to be referenced: a file kept too long can go later, one deleted
     * cannot come back.
     */
    public function fileIsReferenced(string $formId, string $fileId): bool
    {
        if ($fileId === '') {
            return false;
        }
        if ($this->retentionOf($formId)[1]) {
            $binding = NativeAppService::hasSandboxRootOverrides() ? null : $this->nativeTableBridge?->resolveBinding($formId);
            $held = $binding === null ? null : $this->nativeTableBridge?->responsesHolding($binding, $fileId);
            if ($held === null) {
                return true;
            }
            foreach ($held as ['row' => $row]) {
                $lists = array_map(static fn (mixed $value): mixed => is_string($value) ? json_decode($value, true) : null, $row);
                if (in_array($fileId, $this->fileUploadIds($lists), true)) {
                    return true;
                }
            }
        }
        if (!$this->sqlite->formDatabaseExists($formId)) {
            return false;
        }
        $db = $this->sqlite->getFormDatabase($formId);
        $needle = '%' . strtr($fileId, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';
        $stmt = $db->prepare("SELECT answers FROM responses WHERE answers LIKE :needle ESCAPE '\\'");
        $stmt->bindValue('needle', $needle);
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $answersJson) {
            $answers = json_decode((string) $answersJson, true);
            if (is_array($answers) && in_array($fileId, $this->fileUploadIds($answers), true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The answer-field ids under which $fileId is attached across the form's responses —
     * powers the EXPLICIT public-asset policy (FILE-PRIV-001): a file is only publicly
     * servable when one of these ids is on the form's customScreen.publicRecordFields
     * whitelist. Only the form's file_upload fields ($fields) count. Empty when the file is
     * attached nowhere.
     *
     * @param array<int, array<string, mixed>> $fields
     * @return string[]
     */
    public function fileAttachedFieldIds(string $formId, string $fileId, array $fields, bool $shownPublicly = false): array
    {
        $fileFields = self::fileFieldIdSet($fields);
        if ($fileId === '' || $fileFields === []) {
            return [];
        }
        if ($this->nativeTableBridge !== null && ($binding = $this->nativeTableBridge->resolveBinding($formId)) !== null) {
            $fieldIds = [];
            foreach ($this->nativeTableBridge->responsesHolding($binding, $fileId) ?? [] as ['response' => $record]) {
                if ($shownPublicly && in_array($record['status'], self::NOT_PUBLIC_STATUSES, true)) {
                    continue;
                }
                foreach (array_intersect_key($record['answers'], $fileFields) as $fieldId => $value) {
                    if (in_array($fileId, $this->fileUploadIds([$fieldId => $value]), true)) {
                        $fieldIds[(string) $fieldId] = true;
                    }
                }
            }
            return array_map('strval', array_keys($fieldIds));
        }
        if (!$this->sqlite->formDatabaseExists($formId)) {
            return [];
        }
        $db = $this->sqlite->getFormDatabase($formId);
        $needle = '%' . strtr($fileId, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';
        $hidden = $shownPublicly ? " AND (status IS NULL OR status NOT IN ('" . implode("', '", self::NOT_PUBLIC_STATUSES) . "'))" : '';
        $stmt = $db->prepare("SELECT answers FROM responses WHERE answers LIKE :needle ESCAPE '\\'" . $hidden);
        $stmt->bindValue('needle', $needle);
        $stmt->execute();
        $fieldIds = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $answersJson) {
            $answers = json_decode((string) $answersJson, true);
            if (!is_array($answers)) {
                continue;
            }
            foreach ($answers as $fieldId => $value) {
                if (!is_array($value) || !isset($fileFields[(string) $fieldId])) {
                    continue;
                }
                foreach ($value as $item) {
                    if (is_array($item) && ($item['id'] ?? null) === $fileId && isset($item['storedFilename'])) {
                        $fieldIds[(string) $fieldId] = true;
                    }
                }
            }
        }
        return array_keys($fieldIds);
    }

    /**
     * The ids of the file_upload fields among $fields, as a set. Only those answers attach a
     * file: a location answer may carry extra keys, and a signature or any type the validators
     * pass through may hold any shape, so an {id, storedFilename} object found elsewhere is not
     * an attachment when access to a file is decided.
     *
     * @param array<int, array<string, mixed>> $fields
     * @return array<string, true>
     */
    private static function fileFieldIdSet(array $fields): array
    {
        $ids = [];
        foreach ($fields as $field) {
            if (is_array($field) && ($field['type'] ?? null) === 'file_upload' && is_string($field['id'] ?? null) && $field['id'] !== '') {
                $ids[$field['id']] = true;
            }
        }
        return $ids;
    }

    /**
     * Run the file garbage collectors for one form (FILE-PRIV-001): reclaim abandoned
     * pending uploads and orphan-marked files, both guarded by fileIsReferenced() so
     * neither sweep can ever delete a file a persisted response still points at.
     * Best-effort and internally hour-throttled (pass $ignoreThrottle from the nightly
     * job). Returns how many physical files were reclaimed.
     */
    public function sweepFileGarbage(string $formId, bool $ignoreThrottle = false): int
    {
        if ($this->fileStorageService === null) {
            return 0;
        }
        $reclaimed = 0;
        try {
            $isReferenced = fn (string $fileId): bool => $this->fileIsReferenced($formId, $fileId);
            $reclaimed += $this->fileStorageService->sweepAbandonedUploads(
                $formId,
                FileStorageService::PENDING_TTL_SECONDS,
                $isReferenced,
                $ignoreThrottle
            );
            $reclaimed += $this->fileStorageService->sweepOrphanedFiles(
                $formId,
                $isReferenced,
                FileStorageService::ORPHAN_GRACE_SECONDS,
                $ignoreThrottle
            );
        } catch (\Throwable $e) {
            $this->logger->error('File garbage sweep failed', ['formId' => $formId, 'error' => $e->getMessage()]);
        }
        return $reclaimed;
    }

    /**
     * Decorate a webhook payload's file-upload answer urls with short-lived receipt tokens
     * (FILE-PRIV-001): response uploads are private now, so an integration that downloads
     * attachments from a webhook needs a bearer credential — the `?rt=` token grants that
     * one file for RECEIPT_TTL_SECONDS. Standalone forms only: app-scoped files were always
     * access-controlled and their webhook consumers never could fetch anonymously, so no
     * new anonymous window is opened there. Best-effort — any failure returns the payload
     * with clean (auth-required) urls.
     */
    private function withFileReceiptUrls(string $formId, array $payload): array
    {
        if ($this->fileStorageService === null || !is_array($payload['answers'] ?? null)) {
            return $payload;
        }
        try {
            $stmt = $this->mysql->prepare('SELECT 1 FROM app_forms WHERE form_id = :id LIMIT 1');
            $stmt->execute(['id' => $formId]);
            if ($stmt->fetchColumn() !== false) {
                return $payload; // app-scoped: keep auth-required urls
            }
            foreach ($payload['answers'] as $fieldId => $value) {
                if (!is_array($value)) {
                    continue;
                }
                foreach ($value as $i => $item) {
                    if (!is_array($item) || !isset($item['id'], $item['storedFilename']) || !is_string($item['url'] ?? null)) {
                        continue;
                    }
                    $token = $this->fileStorageService->mintReceiptToken($formId, (string) $item['id']);
                    if ($token !== null && !str_contains($item['url'], '?')) {
                        $payload['answers'][$fieldId][$i]['url'] = $item['url'] . '?rt=' . $token;
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to mint webhook file receipt urls', [
                'formId' => $formId, 'error' => $e->getMessage(),
            ]);
        }
        return $payload;
    }

    /**
     * The stored ids of files actually attached via file_upload fields in $answers — a file_upload answer
     * is an array of { id, storedFilename, … } objects. Mirrors FileStorageService::extractFileIds so a
     * bare id sitting in an unrelated text answer is NOT treated as an attached file. With $fileFields
     * (see fileFieldIdSet), only those answers are read.
     *
     * @param array<string,mixed> $answers
     * @param array<string, true>|null $fileFields
     * @return string[]
     */
    private function fileUploadIds(array $answers, ?array $fileFields = null): array
    {
        $ids = [];
        foreach ($answers as $fieldId => $value) {
            if (!is_array($value) || ($fileFields !== null && !isset($fileFields[(string) $fieldId]))) {
                continue;
            }
            foreach ($value as $item) {
                if (is_array($item) && isset($item['id'], $item['storedFilename']) && is_string($item['id'])) {
                    $ids[] = $item['id'];
                }
            }
        }
        return $ids;
    }

    /**
     * Get responses by specific IDs (batch fetch)
     */
    public function getResponsesByIds(string $formId, array $responseIds): array
    {
        if (empty($responseIds)) {
            return [];
        }
        if ($this->nativeTableBridge !== null && ($binding = $this->nativeTableBridge->resolveBinding($formId)) !== null) {
            // Every id asked for, as below: the first 250 were read and the rest left out.
            return $this->nativeTableBridge->getResponses($binding, $responseIds);
        }
        if (!$this->sqlite->formDatabaseExists($formId)) {
            return [];
        }

        $db = $this->sqlite->getFormDatabase($formId);
        $allRows = [];

        // Chunk to stay within SQLite variable limits
        foreach (array_chunk($responseIds, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $db->prepare("SELECT * FROM responses WHERE id IN ($placeholders)");
            $stmt->execute($chunk);
            while ($row = $stmt->fetch()) {
                $allRows[] = $row;
            }
        }

        return $this->formatResponses($db, $allRows);
    }

    /**
     * Search responses using SQL json_extract for efficient filtering
     */
    /**
     * IDs of a form's responses whose answers contain $term (whole-answers substring match). Used to
     * resolve a search term against a LINKED form so the parent grid can match by the linked record's
     * display/content, not just its stored id. Optionally restricted to a specific submitter (own-scope).
     *
     * @return string[]
     */
    public function findMatchingResponseIds(string $formId, string $term, ?string $ownerUserId = null, int $limit = 2000): array
    {
        $term = trim($term);
        if ($term === '' || !$this->sqlite->formDatabaseExists($formId)) {
            return [];
        }
        // §9.2 gate: whole-answers substring search is content-dependent.
        $this->assertNotPrivate($formId);
        $db = $this->sqlite->getFormDatabase($formId);
        $conditions = ["answers_contain(answers, :q, '') = 1"];
        $params = ['q' => AnswerText::fold($term)];
        if ($ownerUserId !== null) {
            $conditions[] = "json_extract(metadata, '$.submittedByUserId') = :owner";
            $params['owner'] = $ownerUserId;
        }
        $stmt = $db->prepare("SELECT id FROM responses WHERE " . implode(' AND ', $conditions) . " LIMIT :lim");
        foreach ($params as $k => $v) { $stmt->bindValue($k, $v); }
        $stmt->bindValue('lim', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    /**
     * @param array $extraMatches Extra OR-conditions so search matches resolved values (linked-record
     *   display / choice labels): each ['field'=>id, 'values'=>string[], 'multi'=>bool]. A row matches if
     *   its answer for that field equals one of the values (or, for multi, contains one via json_each).
     */
    public function getFormResponsesSearchable(
        string $formId,
        string $searchQuery,
        array $searchFieldIds,
        array $options = [],
        array $extraMatches = []
    ): array {
        // §9.2 gate: answer search is content-dependent; filter/sort options too.
        if ($searchQuery !== '' || $extraMatches !== []) {
            $this->assertNotPrivate($formId);
        }
        $this->assertOptionsReadableOnPrivate($formId, $options);
        $options = self::withDateBounds($options);

        if ($this->nativeTableBridge !== null && ($binding = $this->nativeTableBridge->resolveBinding($formId)) !== null) {
            $opts = $options;
            if ($searchQuery !== '') {
                $opts['search'] = $searchQuery;
            }
            // The rows that match, counted under the conditions they are read by. The table's
            // every row was the total of any filtered list, and a search's was its page's length.
            return $this->nativeTableBridge->listResponsesWithTotal($binding, $opts);
        }

        if (!$this->sqlite->formDatabaseExists($formId)) {
            return ['responses' => [], 'total' => 0];
        }

        $db = $this->sqlite->getFormDatabase($formId);
        $params = [];
        $conditions = [];

        // Status filter
        if (!empty($options['status'])) {
            $conditions[] = "status = :status";
            $params['status'] = $options['status'];
        }

        // Scope filter: restrict to responses submitted by a specific user
        if (!empty($options['submittedByUserId'])) {
            $conditions[] = "json_extract(metadata, '$.submittedByUserId') = :submitted_by";
            $params['submitted_by'] = $options['submittedByUserId'];
        }

        self::applyDateBounds($options, $conditions, $params);

        // Indexed answer-equality lookups (audit AOK-FLOW-001) — same
        // semantics as getFormResponses, so the app-scoped browser runner
        // gets identical pushdown behaviour.
        $this->applyAnswersEq($options, $conditions, $params);
        // Phone-normalized lookups (flow filter op `phone_eq`) — coarse SQL
        // narrowing; the exact digits check runs over the fetched page below.
        $this->applyAnswersPhoneEq($options, $conditions, $params);
        // Range bounds (flow filter ops `gte`/`lte`) — same semantics as
        // getFormResponses (the app route serves the flow runners from HERE:
        // the phone_eq lesson).
        $this->applyAnswersRange($options, $conditions, $params);

        // The answers' values, in the fields asked for or all of them when none are.
        if ($searchQuery !== '') {
            $searchConditions = ['answers_contain(answers, :search_term, :search_fields) = 1'];
            $params['search_term'] = AnswerText::fold($searchQuery);
            $params['search_fields'] = implode("\n", $searchFieldIds);

            // Extra matches (linked-record display / choice labels resolved to stored values by the caller).
            foreach ($extraMatches as $mi => $m) {
                $mfid = preg_replace('/[^a-zA-Z0-9_]/', '', (string)($m['field'] ?? ''));
                $vals = array_values(array_filter((array)($m['values'] ?? []), static fn ($v) => is_string($v) || is_int($v)));
                if ($mfid === '' || empty($vals)) {
                    continue;
                }
                $placeholders = [];
                foreach ($vals as $vi => $v) {
                    $p = "em_{$mi}_{$vi}";
                    $placeholders[] = ":$p";
                    $params[$p] = (string) $v;
                }
                $inList = implode(', ', $placeholders);
                $searchConditions[] = !empty($m['multi'])
                    ? "EXISTS (SELECT 1 FROM json_each(answers, '\$.$mfid') WHERE value IN ($inList))"
                    : "json_extract(answers, '\$.$mfid') IN ($inList)";
            }

            $conditions[] = '(' . implode(' OR ', $searchConditions) . ')';
        }

        $whereClause = !empty($conditions) ? " WHERE " . implode(' AND ', $conditions) : '';

        // Get paginated results
        $limit = max(1, min((int)($options['limit'] ?? 20), 100));
        $offset = max(0, (int)($options['offset'] ?? 0));
        $order = self::buildResponsesOrderBy($options);

        if ($searchQuery !== '') {
            // A search reads every row's answers in PHP. One pass gives the total and the page
            // alike, where a count and then a page would read them twice when matches are few.
            $stmt = $db->prepare("SELECT rowid FROM responses{$whereClause}{$order}");
            foreach ($params as $key => $value) {
                $stmt->bindValue($key, $value);
            }
            $stmt->execute();
            $matches = $stmt->fetchAll(PDO::FETCH_COLUMN);
            $total = count($matches);
            $page = array_flip(array_slice($matches, $offset, $limit));
            $rows = [];
            if ($page !== []) {
                $read = $db->prepare('SELECT rowid AS row_number, * FROM responses WHERE rowid IN (' . implode(',', array_fill(0, count($page), '?')) . ')');
                $read->execute(array_keys($page));
                foreach ($read->fetchAll() as $row) {
                    $rows[$page[$row['row_number']]] = $row;
                }
                ksort($rows);
            }
        } else {
            $countStmt = $db->prepare("SELECT COUNT(*) as total FROM responses{$whereClause}");
            foreach ($params as $key => $value) {
                $countStmt->bindValue($key, $value);
            }
            $countStmt->execute();
            $countRow = $countStmt->fetch();
            $total = $countRow ? (int)$countRow['total'] : 0;

            $stmt = $db->prepare("SELECT * FROM responses{$whereClause}{$order} LIMIT :limit OFFSET :offset");
            foreach ($params as $key => $value) {
                $stmt->bindValue($key, $value);
            }
            $stmt->bindValue('limit', $limit, PDO::PARAM_INT);
            $stmt->bindValue('offset', $offset, PDO::PARAM_INT);
            $stmt->execute();

            $rows = $stmt->fetchAll();
        }
        // Exact phone check over the coarse SQL candidates (mirrors
        // getFormResponses; the total stays the coarse count — the flow
        // runners only consume `responses`, and a rare LIKE false positive
        // over-counting is harmless there).
        if (!empty($options['answersPhoneEq']) && is_array($options['answersPhoneEq'])) {
            $rows = array_values(array_filter($rows, function (array $row) use ($options): bool {
                $answers = json_decode((string) ($row['answers'] ?? ''), true);
                if (!is_array($answers)) {
                    return false;
                }
                foreach ($options['answersPhoneEq'] as $field => $wanted) {
                    if (!self::phoneDigitsMatch((string) ($answers[$field] ?? ''), (string) $wanted)) {
                        return false;
                    }
                }
                return true;
            }));
        }
        return ['responses' => $this->formatResponses($db, $rows), 'total' => $total];
    }

    /**
     * Get a single response by ID
     */
    public function getResponse(string $formId, string $responseId): ?array
    {
        if ($this->nativeTableBridge !== null && ($binding = $this->nativeTableBridge->resolveBinding($formId)) !== null) {
            return $this->nativeTableBridge->getResponse($binding, $responseId);
        }

        if (!$this->sqlite->formDatabaseExists($formId)) {
            return null;
        }

        $db = $this->sqlite->getFormDatabase($formId);
        $stmt = $db->prepare("SELECT * FROM responses WHERE id = :id");
        $stmt->execute(['id' => $responseId]);
        $row = $stmt->fetch();

        if (!$row) {
            return null;
        }

        return $this->formatResponse($db, $row);
    }

    /** Whether a form still exists in MySQL (the source of truth for form lifecycle). */
    /**
     * The SQLite side accepts 'spam' but the MySQL response_metadata ENUM does not: it mirrors as
     * 'archived' (both are closed, report-excluded states) instead of failing a strict-mode write.
     */
    public static function metadataStatus(string $status): string
    {
        return $status === 'spam' ? 'archived' : $status;
    }

    private function formExists(string $formId): bool
    {
        try {
            // The form's own spelling: FormService::getForm says why.
            $stmt = $this->mysql->prepare('SELECT id FROM forms WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $formId]);
            return $stmt->fetchColumn() === $formId;
        } catch (\Throwable $e) {
            // Don't block submissions on a metadata-store error — the MySQL FK on
            // the metadata insert still enforces existence. Fail open.
            $this->logger->error('formExists check failed (allowing submission)', [
                'formId' => $formId, 'error' => $e->getMessage(),
            ]);
            return true;
        }
    }

    /**
     * The flow run a record write names (`flowRunId` in the body), checked against the signed-in
     * caller (FlowService::runForRecordWrite): null when it names none. Without flows wired in, no
     * write starts a run, so there is nothing to carry.
     *
     * @throws \InvalidArgumentException when the run is not one the caller may speak for
     */
    public function runForRecordWrite(mixed $flowRunId, ?string $userId): ?string
    {
        return $this->flowService?->runForRecordWrite($flowRunId, $userId);
    }

    /**
     * Create a new response (form submission)
     *
     * @param string $formId The form ID
     * @param array $data The submission data
     * @param string|null $script Optional FormLogic script to execute
     * @param string|null $sourceRunId The flow run that writes this record: the cloud runner's own
     *   run, or a client's `flowRunId` once runForRecordWrite has checked it. Never read from
     *   $data, which carries the client's body. The runs this record starts are its children.
     * @param int|null $quotaLimit The form's cap on records. It is checked here, under the form's
     *   lock, around the insert alone so that a webhook doesn't hold every other submission up.
     *   With a script the lock starts before it: what a script does can't be taken back, so it
     *   runs for someone who has a place, and a form with both takes them one at a time. Anyone
     *   behind a slow script hears "busy" soon (QUOTA_WAIT_FOR_SCRIPT_SECONDS), so that a rush
     *   on one form doesn't tie up the workers every other page needs.
     * @return array|ScriptRejection The created response or a rejection
     * @throws FormQuotaRefused when $quotaLimit turns the submission away; nothing ran or was stored
     * @throws NotStoredAfterScript when the record can't be stored once the script has acted outside
     */
    public function createResponse(string $formId, array $data, ?string $script = null, ?string $sourceRunId = null, ?int $quotaLimit = null): array|ScriptRejection
    {
        // §9.2 gate: a private form NEVER takes the plaintext pipeline — every entry
        // point (public controller, external API, app runtime, chat/MCP tools, cloud
        // flow nodes, CSV import) funnels through here, so this single check closes
        // them all. Private writes go through createEncryptedResponse() only.
        $this->assertNotPrivate($formId);

        // Guard against a form deleted between the controller's existence check and
        // now: getFormDatabase() would otherwise resurrect a per-form SQLite DB for
        // a form that no longer exists (orphaned file + a guaranteed MySQL FK 500).
        if (!$this->formExists($formId)) {
            throw new \RuntimeException('Form not found');
        }

        // No record is made with an answer past MAX_ANSWER_DEPTH or MAX_ANSWER_VALUES, whichever
        // path led here (the app runtime and the shared validation refuse it earlier, with the
        // field's label): it is not handed to the onSubmit script's job below, nor stored for
        // the next evaluation to trip over. Refused as a rejection is, so every caller already
        // passes the status, the code and the sentence on.
        if (is_array($data['answers'] ?? null)) {
            $problems = self::answerShapeProblems($data['answers']);
            if ($problems !== []) {
                $fieldId = array_key_first($problems);
                return new ScriptRejection(
                    'The answer to "' . $fieldId . '" ' . self::shapeProblemSentence($problems[$fieldId]) . ' and was not stored.',
                    $problems[$fieldId],
                    422
                );
            }
        }

        if ($this->nativeTableBridge !== null && ($binding = $this->nativeTableBridge->resolveBinding($formId)) !== null) {
            $id = $this->generateUuid();
            $now = date('Y-m-d H:i:s');
            $scriptResult = null;
            $runsScript = $this->runtime !== null && $script !== null && trim($script) !== '';
            $quotaLock = $runsScript ? $this->holdQuota($formId, $quotaLimit, self::QUOTA_WAIT_FOR_SCRIPT_SECONDS) : null;
            try {
                if ($runsScript) {
                    $scriptResult = $this->runtime->execute($script, [
                        'answers' => $data['answers'] ?? [],
                        'ipAddress' => $data['ipAddress'] ?? null,
                        'userAgent' => $data['userAgent'] ?? null,
                        'timestamp' => time(),
                        'responseId' => $id,
                        'formId' => $formId,
                    ]);
                    if ($scriptResult->isRejected()) {
                        return new ScriptRejection($scriptResult->rejectionMessage ?? 'Submission rejected', scriptActed: $scriptResult->actedOutside);
                    }
                    if (!$scriptResult->success) {
                        $this->logger->error('onSubmit script did not run; submission refused', [
                            'formId' => $formId,
                            'error' => $scriptResult->error,
                        ]);
                        return $scriptResult->scriptFault
                            ? ScriptRejection::scriptFailed($scriptResult->error ?? 'script error', $scriptResult->actedOutside)
                            : ScriptRejection::unavailable($scriptResult->error ?? 'script error', $scriptResult->actedOutside);
                    }
                    if (!$scriptResult->store) {
                        try {
                            $this->updateAnalytics($formId, 'completion');
                        } catch (\Throwable) {}
                        return [
                            'id' => $id,
                            'status' => 'submitted',
                            'submittedAt' => $now,
                            'updatedAt' => $now,
                            'answers' => $data['answers'] ?? [],
                            'stored' => false,
                        ];
                    }
                    if ($scriptResult->fields !== []) {
                        $mergedAnswers = is_array($data['answers'] ?? null) ? $data['answers'] : [];
                        foreach ($scriptResult->fields as $fname => $fval) {
                            $mergedAnswers[$fname] = $fval;
                        }
                        $data['answers'] = $mergedAnswers;
                    }
                    $allowedStatuses = ['submitted', 'reviewed', 'approved', 'rejected', 'spam', 'archived'];
                    if ($scriptResult->status !== null && in_array($scriptResult->status, $allowedStatuses, true)) {
                        $data['status'] = $scriptResult->status;
                    }
                }
                $quotaLock ??= $this->holdQuota($formId, $quotaLimit);
                $created = $this->nativeTableBridge->createResponse($binding, $data);
                if ($scriptResult !== null && $scriptResult->success && $scriptResult->tags !== []) {
                    $created['tags'] = $scriptResult->tags;
                }
            } catch (\Throwable $e) {
                throw $this->withScriptDone($e, $formId, $scriptResult);
            } finally {
                $this->releaseFormLock($quotaLock);
            }

            if ($this->fileStorageService !== null) {
                try {
                    // From what was submitted: the row gives a file back as its field's type says.
                    $this->fileStorageService->commitResponseFiles($formId, is_array($data['answers'] ?? null) ? $data['answers'] : []);
                } catch (\Throwable $commitErr) {
                    $this->logger->error('Failed to commit uploaded files after native-table response create', [
                        'formId' => $formId, 'responseId' => $created['id'] ?? null, 'error' => $commitErr->getMessage(),
                    ]);
                }
            }
            if ($this->webhookService !== null && !NativeAppService::hasSandboxRootOverrides()) {
                try {
                    $webhookPayload = $created;
                    unset($webhookPayload['metadata']['ipAddress'], $webhookPayload['metadata']['userAgent'], $webhookPayload['metadata']['referrer']);
                    $webhookPayload = $this->withFileReceiptUrls($formId, $webhookPayload);
                    $this->webhookService->dispatch($formId, 'response.created', $webhookPayload);
                } catch (\Throwable $postErr) {
                    $this->logger->error('Post-persist webhook failed after native-table response create', [
                        'formId' => $formId,
                        'responseId' => $created['id'] ?? null,
                        'error' => $postErr->getMessage(),
                    ]);
                }
            }
            if ($this->flowService !== null && !NativeAppService::hasSandboxRootOverrides()) {
                try {
                    $this->flowService->enqueueSubmissionBindings($formId, (string) $created['id'], is_array($created['answers'] ?? null) ? $created['answers'] : [], $sourceRunId);
                    if ($scriptResult !== null && $scriptResult->success && $scriptResult->flowRuns !== []) {
                        $this->flowService->enqueueScriptFlowRuns($formId, (string) $created['id'], $scriptResult->flowRuns, $sourceRunId);
                    }
                } catch (\Throwable) {}
            }
            // The form's count, as a record of its own store recounts it below. Not in a demo
            // sandbox: the table counted would be a visitor's copy, and the count is the real form's.
            if (!NativeAppService::hasSandboxRootOverrides()) {
                $this->syncResponseCount($formId);
                // Records retention, as a record of its own store ages them out below, where it
                // applies: a table made for the form (retentionApplies).
                $this->purgeExpiredFromTableIfDue($formId, $binding);
            }
            return $created;
        }

        $db = $this->sqlite->getFormDatabase($formId);

        // Run migrations to ensure new tables exist
        $this->sqlite->migrateFormDatabase($db);

        // Always generate server-side ID; ignore client-supplied ID to prevent collision attacks
        $id = $this->generateUuid();
        $now = date('Y-m-d H:i:s');

        // 1. Execute script FIRST if exists (to allow rejection)
        $scriptResult = null;
        $runsScript = $this->runtime !== null && $script !== null && trim($script) !== '';
        // Before the script, so that a form with no room, or no way to tell, refuses before it acts.
        $quotaLock = $runsScript ? $this->holdQuota($formId, $quotaLimit, self::QUOTA_WAIT_FOR_SCRIPT_SECONDS) : null;
        try {
            if ($runsScript) {
                $scriptResult = $this->runtime->execute($script, [
                    'answers' => $data['answers'] ?? [],
                    'ipAddress' => $data['ipAddress'] ?? null,
                    'userAgent' => $data['userAgent'] ?? null,
                    'timestamp' => time(),
                    'responseId' => $id,
                    'formId' => $formId,
                ]);

                // Handle rejection
                if ($scriptResult->isRejected()) {
                    return new ScriptRejection($scriptResult->rejectionMessage ?? 'Submission rejected', scriptActed: $scriptResult->actedOutside);
                }

                // FAIL CLOSED when the script produced no verdict. An author who wrote
                // an onSubmit script put a gate on this form — a reject rule, a
                // {store:false} "I forward the data myself" — and an engine failure
                // (runtime missing, watchdog kill, budget exhausted, host-call cap,
                // transport error) must not be a way through that gate. Storing
                // anyway, which is what happened before, meant a submitter whose
                // answers pushed the script over budget got their record stored
                // unjudged, and a store:false form kept plaintext it promised not to.
                // Nothing has been written at this point, so a retry is safe, unless the script
                // got as far as an HTTP request (ScriptRejection says so).
                if (!$scriptResult->success) {
                    $this->logger->error('onSubmit script did not run; submission refused', [
                        'formId' => $formId,
                        'error' => $scriptResult->error,
                    ]);
                    return $scriptResult->scriptFault
                        ? ScriptRejection::scriptFailed($scriptResult->error ?? 'script error', $scriptResult->actedOutside)
                        : ScriptRejection::unavailable($scriptResult->error ?? 'script error', $scriptResult->actedOutside);
                }

                // Script opted out of storage ({store:false}): the submission is
                // ACCEPTED — the respondent sees the normal thank-you — but nothing
                // persists anywhere: no SQLite row, no MySQL mirror, no links,
                // webhooks or flow runs, and uploaded files stay uncommitted (the
                // abandoned-upload sweeper reclaims them). The script owns the data
                // (typically forwarded via ctx.http). Completion analytics still
                // count, so the owner sees the form being used.
                if ($scriptResult->success && !$scriptResult->store) {
                    try {
                        $this->updateAnalytics($formId, 'completion');
                    } catch (\Throwable $analyticsErr) {
                        $this->logger->error('Failed to update analytics after store:false submission', [
                            'formId' => $formId,
                            'error' => $analyticsErr->getMessage(),
                        ]);
                    }
                    return [
                        'id' => $id,
                        'status' => 'submitted',
                        'submittedAt' => $now,
                        'updatedAt' => $now,
                        'answers' => $data['answers'] ?? [],
                        'stored' => false,
                    ];
                }
            }

            // 2. Determine initial status (may be overridden by script)
            $allowedStatuses = ['submitted', 'reviewed', 'approved', 'rejected', 'spam', 'archived'];
            $status = 'submitted'; // Always default to 'submitted' — ignore client-supplied status
            if ($scriptResult !== null && $scriptResult->success && $scriptResult->status !== null) {
                $status = in_array($scriptResult->status, $allowedStatuses, true) ? $scriptResult->status : 'submitted';
            }

            // 3. Insert into SQLite
            $stmt = $db->prepare("
                INSERT INTO responses (id, answers, metadata, status, submitted_at, updated_at)
                VALUES (:id, :answers, :metadata, :status, :submitted_at, :updated_at)
            ");

            // Steps 3-5 atomically: insert the response, then apply script results and
            // log the execution in ONE SQLite transaction. Previously these ran in
            // autocommit, so a throw in applyScriptResult/logScriptExecution left a
            // committed response row with no MySQL metadata (dual-DB divergence) and a
            // 500. Now any failure rolls the whole response back.
            $quotaLock ??= $this->holdQuota($formId, $quotaLimit);
            $db->beginTransaction();
            $stmt->execute([
                'id' => $id,
                'answers' => json_encode($data['answers'] ?? []),
                'metadata' => json_encode([
                    'userAgent' => $data['userAgent'] ?? null,
                    'referrer' => $data['referrer'] ?? null,
                    'completionTime' => $data['completionTime'] ?? null,
                    'ipAddress' => $data['ipAddress'] ?? null,
                    'language' => $data['language'] ?? null,
                    'submittedByUserId' => $data['submittedByUserId'] ?? null,
                ]),
                'status' => $status,
                'submitted_at' => $now,
                'updated_at' => $now,
            ]);

            // 4. Apply script results (computed fields, tags)
            if ($scriptResult !== null && $scriptResult->success) {
                $this->applyScriptResult($db, $id, $scriptResult);
            }

            // 5. Log script execution
            if ($scriptResult !== null) {
                $this->logScriptExecution($db, $id, $scriptResult);
            }

            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $this->withScriptDone($e, $formId, $scriptResult);
        } finally {
            // The count reads this database, so from here on the record is counted.
            $this->releaseFormLock($quotaLock);
        }

        // 6. Also insert metadata into MySQL for global querying.
        // Enable-race gate (plan §9.1): the insert is an ATOMIC conditional write —
        // it lands only while NO form_encryption row exists, so a submission that
        // passed the privacy check before a concurrent enable committed its durable
        // 'enabling' marker can never slip plaintext in behind it (the enabling
        // marker commits before the enable preflight runs, and any write that beat
        // the marker is counted by that preflight and aborts the enable instead).
        $mysqlStmt = $this->mysql->prepare("
            INSERT INTO response_metadata (id, form_id, status, submitted_at, ip_address, user_agent, completion_time)
            SELECT :id, :form_id, :status, :submitted_at, :ip_address, :user_agent, :completion_time
            FROM DUAL
            WHERE NOT EXISTS (SELECT 1 FROM form_encryption WHERE form_id = :fe_form_id)
        ");

        try {
            $mysqlStmt->execute([
                'id' => $id,
                'form_id' => $formId,
                'status' => self::metadataStatus($status),
                'submitted_at' => $now,
                'ip_address' => $data['ipAddress'] ?? null,
                'user_agent' => $data['userAgent'] ?? null,
                // Client-reported; an INT column, so it is coerced and bounded here
                // rather than trusted (a non-numeric value failed the insert under
                // strict sql_mode and 500ed an otherwise valid submission).
                'completion_time' => is_numeric($data['completionTime'] ?? null) ? max(0, min(2147483647, (int) $data['completionTime'])) : null,
                'fe_form_id' => $formId,
            ]);
            if ($mysqlStmt->rowCount() === 0) {
                // Encryption arrived between the privacy check and now — refuse and
                // compensate (the same SQLite cleanup as the failure path below).
                $qid = $db->quote($id);
                $db->exec("DELETE FROM computed WHERE response_id = $qid");
                $db->exec("DELETE FROM tags WHERE response_id = $qid");
                $db->exec("DELETE FROM script_logs WHERE response_id = $qid");
                $db->exec("DELETE FROM responses WHERE id = $qid");
                $this->formEncryption ??= new FormEncryptionService($this->mysql, $this->sqlite);
                if ($this->formEncryption->encryptionState($formId) === 'enabling') {
                    throw new EncryptionEnablingException();
                }
                throw new PrivateFormEncryptedException();
            }
        } catch (\Exception $mysqlErr) {
            // Compensating delete on SQLite if MySQL insert fails. Step 4/5 may
            // already have written child rows (computed/tags/script_logs) keyed
            // by this response id — remove them too, or the failed submission
            // leaves orphaned computed values, tags and a script log with no
            // parent response (SQLite FKs are not enforced by default).
            try {
                $qid = $db->quote($id);
                $db->exec("DELETE FROM computed WHERE response_id = $qid");
                $db->exec("DELETE FROM tags WHERE response_id = $qid");
                $db->exec("DELETE FROM script_logs WHERE response_id = $qid");
                $db->exec("DELETE FROM responses WHERE id = $qid");
            } catch (\Throwable $cleanupErr) {
                // The refusal below is what the caller has to hear, and what stops a queue.
                $this->logger->error('A refused record could not be taken back out', ['formId' => $formId, 'responseId' => $id, 'error' => $cleanupErr->getMessage()]);
            }
            throw $this->withScriptDone($mysqlErr, $formId, $scriptResult);
        }

        // 7. Update analytics (best-effort: the response is already committed, so a
        // failure here must NOT bubble up and turn a saved submission into a 500 —
        // that would make the submitter re-submit and create a duplicate response).
        try {
            $this->updateAnalytics($formId, 'completion');
        } catch (\Throwable $analyticsErr) {
            $this->logger->error('Failed to update analytics after response create', [
                'formId' => $formId,
                'error' => $analyticsErr->getMessage(),
            ]);
        }

        // Keep the denormalized MySQL response_count in sync for list views.
        $this->syncResponseCount($formId);

        // Upload staging (audit FL-006): the response is durably saved, so its
        // files are now REFERENCED — commit them (remove pending markers) so
        // the abandoned-upload sweeper never reclaims them.
        if ($this->fileStorageService !== null) {
            try {
                $this->fileStorageService->commitResponseFiles($formId, $data['answers'] ?? []);
            } catch (\Throwable $commitErr) {
                $this->logger->error('Failed to commit uploaded files after response create', [
                    'formId' => $formId, 'responseId' => $id, 'error' => $commitErr->getMessage(),
                ]);
            }
        }

        // Records retention (audit PRIV-001): every write path funnels through
        // here, so this is where expired rows age out. Hour-throttled, capped,
        // and internally best-effort.
        $this->purgeExpiredIfDue($formId);

        // 8. Read back + dispatch webhook, best-effort: the response is durably
        // saved in both stores by now, so a read/format/delivery error must NOT
        // bubble up and turn a saved submission into a 500 (the submitter would
        // retry and create a duplicate).
        $createdResponse = null;
        try {
            $createdResponse = $this->getResponse($formId, $id);

            if ($this->webhookService !== null && $createdResponse) {
                $webhookPayload = $createdResponse;
                unset($webhookPayload['metadata']['ipAddress'], $webhookPayload['metadata']['userAgent'], $webhookPayload['metadata']['referrer']);
                $webhookPayload = $this->withFileReceiptUrls($formId, $webhookPayload);
                $this->webhookService->dispatch($formId, 'response.created', $webhookPayload);
            }
        } catch (\Throwable $postErr) {
            $this->logger->error('Post-persist read/webhook failed after response create', [
                'formId' => $formId,
                'responseId' => $id,
                'error' => $postErr->getMessage(),
            ]);
        }

        // 9. FormLogic Flows: enqueue 'queued' runs for enabled form.submitted bindings (app +
        // workspace) and for ctx.flows.run() intents the onSubmit script recorded. Best-effort —
        // the response is durably saved, so a flow-enqueue failure must never surface as a 500
        // (and the UNIQUE idempotency keys make any retry-driven replay a no-op).
        if ($this->flowService !== null) {
            try {
                $this->flowService->enqueueSubmissionBindings($formId, $id, $data['answers'] ?? [], $sourceRunId);
                if ($scriptResult !== null && $scriptResult->success && $scriptResult->flowRuns !== []) {
                    $this->flowService->enqueueScriptFlowRuns($formId, $id, $scriptResult->flowRuns, $sourceRunId);
                }
            } catch (\Throwable $flowErr) {
                $this->logger->error('Flow enqueue failed after response create', [
                    'formId' => $formId,
                    'responseId' => $id,
                    'error' => $flowErr->getMessage(),
                ]);
            }
        }

        return $createdResponse ?? [
            'id' => $id,
            'status' => $status,
            'submittedAt' => $now,
            'updatedAt' => $now,
            'answers' => $data['answers'] ?? [],
        ];
    }

    /**
     * Anything that stops a record once its script has acted outside: "try again" would be true of
     * the record and not of the submission (see NotStoredAfterScript). A script that only worked
     * things out can run again, and a private form's refusals keep their own codes.
     */
    private function withScriptDone(\Throwable $e, string $formId, ?ScriptResult $script): \Throwable
    {
        if ($script === null || !$script->actedOutside || $e instanceof EncryptionEnablingException || $e instanceof PrivateFormEncryptedException) {
            return $e;
        }
        $this->logger->error('A record was not stored after its onSubmit script acted', ['formId' => $formId, 'error' => $e->getMessage()]);
        return new NotStoredAfterScript($e);
    }

    /**
     * Takes the form's lock for one submission, when the form has a cap and room under it. Without
     * the lock two submissions could both find one place left, so a lock that can't be had refuses.
     *
     * @return string|null the lock to release, or null when there is no cap
     * @throws FormQuotaRefused
     */
    private function holdQuota(string $formId, ?int $quotaLimit, int $waitSeconds = 5): ?string
    {
        if ($quotaLimit === null || $quotaLimit <= 0) {
            return null;
        }
        $lock = $this->acquireFormLock($formId, $waitSeconds);
        if ($lock === null) {
            throw FormQuotaRefused::busy();
        }
        try {
            $full = $this->getResponseCount($formId) >= $quotaLimit;
        } catch (\Throwable $e) {
            // A chat turn outlives this, and its connection would keep the form locked for that long.
            $this->releaseFormLock($lock);
            throw $e;
        }
        if ($full) {
            $this->releaseFormLock($lock);
            throw FormQuotaRefused::full();
        }
        return $lock;
    }

    /**
     * Sync response_links rows for a response's linked_record fields so inverse
     * "related records" lookups work for submissions made via the standalone
     * public endpoint and the External API. (The app-runtime path syncs these
     * separately in AppResponseService; deleteResponse already purges them.)
     * Best-effort: a link-sync failure must not fail an already-persisted
     * response.
     *
     * @param array $fields The form's field definitions (the caller already has the form)
     */
    public function syncResponseLinks(string $formId, string $responseId, array $fields, array $answers): void
    {
        if ($responseId === '') {
            return;
        }
        $linkedFields = [];
        foreach ($fields as $field) {
            if (($field['type'] ?? '') === 'linked_record' && !empty($field['properties']['targetFormId'])) {
                $linkedFields[] = $field;
            }
        }
        if (empty($linkedFields)) {
            return;
        }

        try {
            $this->mysql->beginTransaction();

            // This form's record, not every record of that id: a form bound to an app's table
            // names its records by the table's key ("5"), which any other account's table has too.
            $del = $this->mysql->prepare("DELETE FROM response_links WHERE source_form_id = :form AND source_response_id = :id");
            $del->execute(['form' => $formId, 'id' => $responseId]);

            $ins = $this->mysql->prepare("
                INSERT INTO response_links (id, source_form_id, source_response_id, target_form_id, target_response_id, field_id)
                VALUES (:id, :source_form_id, :source_response_id, :target_form_id, :target_response_id, :field_id)
            ");

            foreach ($linkedFields as $field) {
                $targetFormId = $field['properties']['targetFormId'];
                $val = $answers[$field['id']] ?? null;
                if ($val === null) {
                    continue;
                }
                $ids = is_array($val) ? $val : [$val];
                foreach ($ids as $targetResponseId) {
                    // A table keyed by whole numbers gives a linked record's id as one.
                    if (is_int($targetResponseId)) {
                        $targetResponseId = (string) $targetResponseId;
                    }
                    if (!is_string($targetResponseId) || $targetResponseId === '') {
                        continue;
                    }
                    // Verify the target actually exists under target_form_id so a
                    // client can't spoof dangling/cross-form link rows.
                    if (!$this->responseExistsInForm($targetFormId, $targetResponseId)) {
                        continue;
                    }
                    $ins->execute([
                        'id' => $this->generateUuid(),
                        'source_form_id' => $formId,
                        'source_response_id' => $responseId,
                        'target_form_id' => $targetFormId,
                        'target_response_id' => $targetResponseId,
                        'field_id' => $field['id'],
                    ]);
                }
            }

            $this->mysql->commit();
        } catch (\Throwable $e) {
            if ($this->mysql->inTransaction()) {
                $this->mysql->rollBack();
            }
            $this->logger->error('Failed to sync response_links', [
                'formId' => $formId,
                'responseId' => $responseId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * How many responses hold a non-empty value for a field. Powers the builder's
     * delete-field warning ("N records have data in this field"). Counts 0/false
     * as data (they ARE values); empty string / empty array / missing key are not.
     */
    public function countResponsesWithFieldValue(string $formId, string $fieldId): int
    {
        // §9.2 gate: json_extract over ciphertext would silently answer 0.
        $this->assertNotPrivate($formId);
        if ($this->nativeTableBridge !== null && ($binding = $this->nativeTableBridge->resolveBinding($formId)) !== null) {
            $count = 0;
            $this->nativeTableBridge->eachResponse($binding, static function (array $record) use (&$count, $fieldId): void {
                $count += (int) !in_array($record['answers'][$fieldId] ?? null, [null, '', []], true);
            });
            return $count;
        }
        if (!$this->sqlite->formDatabaseExists($formId)) {
            return 0;
        }
        $db = $this->sqlite->getFormDatabase($formId);
        $stmt = $db->prepare(
            "SELECT COUNT(*) FROM responses
             WHERE json_extract(answers, :path) IS NOT NULL
               AND json_extract(answers, :path2) NOT IN ('', '[]')"
        );
        $path = '$."' . str_replace('"', '', $fieldId) . '"';
        $stmt->execute(['path' => $path, 'path2' => $path]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Permanently remove one field's data from every response of a form (the
     * builder's "delete field AND its data" option — the structure save alone
     * only orphans the values inside the answers JSON). Also removes
     * script-computed values stored under the same name, deletes uploaded files
     * the values reference (file-upload/photo answers), and drops the field's
     * response_links rows. The field definition itself is the caller's concern
     * (already deleted via the normal structure save). Returns how many
     * responses were touched. A form's records in an app's table are not: with the
     * field gone its column is no longer known, and may be the app's own. The caller
     * says so (ResponseController::purgeFieldData).
     */
    public function purgeFieldData(string $formId, string $fieldId): int
    {
        // §9.2 gate: rewriting per-field values inside `answers` would CORRUPT
        // stored envelopes (their AAD binds the exact ciphertext) — refuse.
        $this->assertNotPrivate($formId);
        if (!$this->sqlite->formDatabaseExists($formId)) {
            return 0;
        }
        $db = $this->sqlite->getFormDatabase($formId);
        $path = '$."' . str_replace('"', '', $fieldId) . '"';

        // Collect uploaded-file ids the doomed values reference BEFORE removing
        // them (shape-sniffed via extractFileIds — the field definition is gone
        // by now, so the value shape is the only signal it was a file field).
        $fileIds = [];
        if ($this->fileStorageService !== null) {
            $sel = $db->prepare("SELECT answers FROM responses WHERE json_extract(answers, :path) IS NOT NULL");
            $sel->execute(['path' => $path]);
            while (($raw = $sel->fetchColumn()) !== false) {
                $answers = json_decode((string) $raw, true);
                $value = is_array($answers) ? ($answers[$fieldId] ?? null) : null;
                if ($value !== null) {
                    foreach ($this->fileStorageService->extractFileIds([$fieldId => $value]) as $fid) {
                        $fileIds[$fid] = true;
                    }
                }
            }
        }

        $db->beginTransaction();
        try {
            $upd = $db->prepare(
                "UPDATE responses SET answers = json_remove(answers, :path), updated_at = :now
                 WHERE json_extract(answers, :path2) IS NOT NULL"
            );
            // A new updated_at is how a copy syncing by updatedSince hears of it.
            $upd->execute(['path' => $path, 'path2' => $path, 'now' => date('Y-m-d H:i:s')]);
            $purged = $upd->rowCount();
            $db->prepare('DELETE FROM computed WHERE field_name = :f')->execute(['f' => $fieldId]);
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        // Inverse-link index rows for this field (no-op unless it was a linked_record).
        try {
            $this->mysql->prepare('DELETE FROM response_links WHERE source_form_id = :form AND field_id = :field')
                ->execute(['form' => $formId, 'field' => $fieldId]);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to remove response_links during field purge', [
                'formId' => $formId, 'fieldId' => $fieldId, 'error' => $e->getMessage(),
            ]);
        }

        // Physical files last — the purged values no longer reference them. Purge is an
        // explicit owner erasure action, so unreferenced files go immediately; a file that
        // is STILL attached elsewhere (another field/response sharing the id) is kept —
        // deleting it would break that surviving attachment (FILE-PRIV-001).
        if ($this->fileStorageService !== null) {
            foreach (array_keys($fileIds) as $fid) {
                try {
                    if (!$this->fileIsReferenced($formId, (string) $fid)) {
                        $this->fileStorageService->deleteFile($formId, (string) $fid);
                    }
                } catch (\Throwable $e) {
                    $this->logger->warning('Failed to delete file during field purge', [
                        'formId' => $formId, 'fileId' => $fid, 'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        return $purged;
    }

    /**
     * Whether a form has a record with this id, in its own database or in the
     * app's table it is kept in. Best-effort (returns false if neither can be
     * read); used to validate linked_record targets before writing inverse-link
     * rows.
     */
    private function responseExistsInForm(string $formId, string $responseId): bool
    {
        try {
            if ($this->nativeTableBridge !== null && ($binding = $this->nativeTableBridge->resolveBinding($formId)) !== null) {
                return $this->nativeTableBridge->getResponse($binding, $responseId) !== null;
            }
            if (!$this->sqlite->formDatabaseExists($formId)) {
                return false;
            }
            $db = $this->sqlite->getFormDatabase($formId);
            $stmt = $db->prepare("SELECT 1 FROM responses WHERE id = :id LIMIT 1");
            $stmt->execute(['id' => $responseId]);
            return $stmt->fetchColumn() !== false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Re-run script on an existing response
     */
    public function recomputeResponse(string $formId, string $responseId, string $script): ScriptResult
    {
        // §9.2 gate: scripts read answers — ciphertext must never feed user code.
        $this->assertNotPrivate($formId);
        $response = $this->getResponse($formId, $responseId);
        if (!$response) {
            return ScriptResult::error('Response not found');
        }

        if ($this->runtime === null) {
            return ScriptResult::error('Script runtime not available');
        }

        $result = $this->runtime->execute($script, [
            'answers' => $response['answers'],
            'responseId' => $responseId,
            'formId' => $formId,
            'timestamp' => time(),
        ]);

        if ($result->success && !$result->isRejected()) {
            $db = $this->sqlite->getFormDatabase($formId);

            // Run migrations to ensure new tables exist
            $this->sqlite->migrateFormDatabase($db);

            // Persist computed data atomically: clear + re-apply + log in one SQLite
            // transaction so a mid-apply failure can't leave the response with
            // partially-cleared / partially-rewritten computed fields or tags.
            $db->beginTransaction();
            try {
                $this->clearComputedData($db, $responseId);
                $this->applyScriptResult($db, $responseId, $result);
                $this->logScriptExecution($db, $responseId, $result);
                $db->commit();
            } catch (\Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $e;
            }

            // Update status if changed — does its own MySQL mirror + webhook, so keep
            // it outside the SQLite transaction.
            if ($result->status !== null) {
                $this->updateResponse($formId, $responseId, ['status' => $result->status]);
            }
        }

        return $result;
    }

    /**
     * Run a script against sample answers WITHOUT persisting anything — powers the
     * ScriptEditor "Test" button so authors can run their onSubmit before saving.
     * ctx.db operations are captured and returned (never written); ctx.http still
     * makes real, SSRF-guarded external calls so the test reflects production.
     *
     * @param array<string, mixed> $answers Sample form answers
     * @param array{ipAddress?: ?string, userAgent?: ?string, formId?: ?string} $meta
     */
    public function testScript(string $script, array $answers, array $meta = []): ScriptResult
    {
        if ($this->runtime === null) {
            return ScriptResult::error('Script runtime not available');
        }
        return $this->runtime->execute($script, [
            'answers' => $answers,
            'ipAddress' => $meta['ipAddress'] ?? null,
            'userAgent' => $meta['userAgent'] ?? null,
            'timestamp' => time(),
            'responseId' => 'test-' . $this->generateUuid(),
            'formId' => $meta['formId'] ?? null,
        ]);
    }

    /**
     * Apply script results to the database
     */
    private function applyScriptResult(PDO $db, string $responseId, ScriptResult $result): void
    {
        // Store computed fields
        foreach ($result->fields as $name => $value) {
            $stmt = $db->prepare("
                INSERT OR REPLACE INTO computed (response_id, field_name, field_value)
                VALUES (:response_id, :field_name, :field_value)
            ");
            $stmt->execute([
                'response_id' => $responseId,
                'field_name' => $name,
                // JSON-encode ALL values (not (string)$value for scalars) so the type
                // round-trips through the json_decode read path — otherwise a bool becomes
                // 1/'' and a leading-zero/"true"-like string is reinterpreted on read.
                'field_value' => json_encode($value),
            ]);
        }

        // Store tags
        foreach ($result->tags as $tag) {
            $stmt = $db->prepare("
                INSERT OR IGNORE INTO tags (response_id, tag)
                VALUES (:response_id, :tag)
            ");
            $stmt->execute([
                'response_id' => $responseId,
                'tag' => $tag,
            ]);
        }
    }

    /**
     * Clear computed data for a response (before recompute)
     */
    private function clearComputedData(PDO $db, string $responseId): void
    {
        $db->prepare("DELETE FROM computed WHERE response_id = :id")->execute(['id' => $responseId]);
        $db->prepare("DELETE FROM tags WHERE response_id = :id")->execute(['id' => $responseId]);
    }

    /**
     * Log script execution for debugging
     */
    private function logScriptExecution(PDO $db, string $responseId, ScriptResult $result): void
    {
        $stmt = $db->prepare("
            INSERT INTO script_logs (response_id, success, error_message, execution_time_ms, instruction_count)
            VALUES (:response_id, :success, :error_message, :execution_time_ms, :instruction_count)
        ");
        $stmt->execute([
            'response_id' => $responseId,
            'success' => $result->success ? 1 : 0,
            'error_message' => $result->error,
            'execution_time_ms' => $result->executionTimeMs,
            'instruction_count' => $result->instructionCount,
        ]);
    }

    /**
     * Answers are keyed by field id, which starts with a letter or an underscore, so no real answers
     * read as a list. An empty list is an empty object once PHP has decoded it.
     */
    public static function isAnswersObject(mixed $answers): bool
    {
        return is_array($answers) && ($answers === [] || !array_is_list($answers));
    }

    /**
     * Update a response
     */
    /**
     * Update a response. With `$ifMatch` (an etag from etagOf) the update is
     * written only if the record is still that version, checked in the UPDATE
     * itself so a write that lands in between cannot be overwritten; otherwise
     * ResponseVersionConflict carries the record as it is now. A form kept in an
     * app's table checks it inside the table's write (NativeTableFormBridge).
     */
    public function updateResponse(string $formId, string $responseId, array $data, ?string $ifMatch = null): ?array
    {
        // Stored as they are, they would take the place of the record, and its files would go.
        if (isset($data['answers']) && !self::isAnswersObject($data['answers'])) {
            throw new \InvalidArgumentException('Answers must be an object');
        }

        // §9.2 gate: private-form updates are envelope CAS writes only
        // (updateEncryptedResponse) — the PATCH-merge plaintext path is refused.
        $this->assertNotPrivate($formId);

        if ($this->nativeTableBridge !== null && ($binding = $this->nativeTableBridge->resolveBinding($formId)) !== null) {
            // A demo visitor's table is a copy of their own, and the files, the webhooks and the
            // links are the real form's.
            $isDemo = NativeAppService::hasSandboxRootOverrides();
            $before = isset($data['answers']) && $this->fileStorageService !== null && !$isDemo
                ? $this->nativeTableBridge->getResponse($binding, $responseId)
                : null;
            $updated = $this->nativeTableBridge->updateResponse($binding, $responseId, $data, $ifMatch);
            if ($updated === null) {
                return null;
            }
            if ($this->fileStorageService !== null && isset($data['answers'])) {
                try {
                    $this->fileStorageService->commitResponseFiles($formId, $data['answers']);
                } catch (\Throwable $commitErr) {
                    $this->logger->error('Failed to commit uploaded files after native-table response update', [
                        'formId' => $formId, 'responseId' => $responseId, 'error' => $commitErr->getMessage(),
                    ]);
                }
                if ($before !== null) {
                    // What the row held and no longer holds: a field left out keeps its column.
                    $this->orphanFiles($formId, array_diff(
                        $this->fileStorageService->extractFileIds($before['answers']),
                        $this->fileStorageService->extractFileIds($updated['answers'])
                    ));
                }
            }
            if ($this->webhookService !== null && !$isDemo && (isset($data['answers']) || isset($data['status']))) {
                try {
                    $webhookPayload = $this->withFileReceiptUrls($formId, $updated);
                    $this->webhookService->dispatch($formId, 'response.updated', $webhookPayload);
                } catch (\Throwable $hookErr) {
                    $this->logger->error('Webhook dispatch failed after native-table response update', [
                        'formId' => $formId, 'responseId' => $responseId, 'error' => $hookErr->getMessage(),
                    ]);
                }
            }
            return $updated;
        }

        if (!$this->sqlite->formDatabaseExists($formId)) {
            return null;
        }

        $db = $this->sqlite->getFormDatabase($formId);

        $expected = null;
        if ($ifMatch !== null) {
            $cur = $db->prepare("SELECT * FROM responses WHERE id = :id");
            $cur->execute(['id' => $responseId]);
            $expected = $cur->fetch(PDO::FETCH_ASSOC) ?: null;
            // Closed before the UPDATE below, as $fetchAns is: a read left open keeps this
            // connection on its snapshot, and SQLite refuses a write from a snapshot that has
            // gone stale at once, without waiting. Two people saving together got a 500 that way.
            $cur->closeCursor();
            if ($expected === null) {
                return null;
            }
            $current = $this->formatResponse($db, $expected);
            if (!hash_equals(self::etagOf($current), $ifMatch)) {
                throw new ResponseVersionConflict($current);
            }
        }

        // If the answers are being replaced and uploads are in play, snapshot the
        // existing answers BEFORE the UPDATE so we can delete any files this update
        // drops/replaces — nothing else garbage-collects them.
        $oldAnswersForFiles = null;
        if (isset($data['answers']) && $this->fileStorageService !== null) {
            $fetchAns = $db->prepare("SELECT answers FROM responses WHERE id = :id");
            $fetchAns->execute(['id' => $responseId]);
            $ansRow = $fetchAns->fetch(PDO::FETCH_ASSOC);
            $fetchAns->closeCursor();
            if ($ansRow && !empty($ansRow['answers'])) {
                $decodedOld = json_decode($ansRow['answers'], true);
                if (is_array($decodedOld)) {
                    $oldAnswersForFiles = $decodedOld;
                }
            }
        }

        $updates = [];
        $params = ['id' => $responseId];

        if (isset($data['answers'])) {
            $updates[] = "answers = :answers";
            $params['answers'] = json_encode($data['answers']);
        }

        if (isset($data['status'])) {
            $allowedStatuses = ['submitted', 'reviewed', 'approved', 'rejected', 'spam', 'archived'];
            if (!in_array($data['status'], $allowedStatuses, true)) {
                throw new \RuntimeException('Invalid status. Allowed: ' . implode(', ', $allowedStatuses));
            }
            $updates[] = "status = :status";
            $params['status'] = $data['status'];
        }

        if (empty($updates)) {
            return $this->getResponse($formId, $responseId);
        }

        $updates[] = "updated_at = :updated_at";
        $params['updated_at'] = date('Y-m-d H:i:s');

        $sql = "UPDATE responses SET " . implode(', ', $updates) . " WHERE id = :id";
        if ($expected !== null) {
            // Compare-and-set on what the etag was made from.
            $sql .= " AND answers IS :cas_answers AND status IS :cas_status AND updated_at IS :cas_updated_at";
            $params['cas_answers'] = $expected['answers'];
            $params['cas_status'] = $expected['status'];
            $params['cas_updated_at'] = $expected['updated_at'];
        }
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        if ($stmt->rowCount() === 0) {
            // Nothing was written: this form has no such record, or (with an etag) it is no longer
            // that version. Stopping here matters for more than the answer. The id came from the
            // caller, and the status mirror below used to run for an id this form does not have.
            $now = $expected !== null ? $this->getResponse($formId, $responseId) : null;
            if ($now === null) {
                return null;
            }
            throw new ResponseVersionConflict($now);
        }

        // Handle files removed/replaced by this update (best-effort; the authoritative
        // row is already updated). FILE-PRIV-001: dropped files are NOT deleted inline —
        // they are orphan-MARKED and reclaimed later by the reference-checked GC, so a
        // concurrent update that raced this one (or a second response sharing the id)
        // can never lose its attachment to this mutation.
        if ($oldAnswersForFiles !== null && $this->fileStorageService !== null) {
            try {
                $newAnswers = is_array($data['answers'] ?? null) ? $data['answers'] : [];
                // Files newly referenced by this update are committed (FL-006)…
                $this->fileStorageService->commitResponseFiles($formId, $newAnswers);
                // …and files the update dropped are handed to the deferred GC.
                $orphaned = array_diff(
                    $this->fileStorageService->extractFileIds($oldAnswersForFiles),
                    $this->fileStorageService->extractFileIds($newAnswers)
                );
                foreach ($orphaned as $orphanId) {
                    $this->fileStorageService->markOrphaned($formId, $orphanId);
                }
                $this->sweepFileGarbage($formId);
            } catch (\Throwable $fileErr) {
                $this->logger->error('Failed to clean up orphaned files after response update', [
                    'formId' => $formId, 'responseId' => $responseId, 'error' => $fileErr->getMessage(),
                ]);
            }
        }

        // Mirror the status into the MySQL metadata index AFTER the authoritative
        // SQLite row is updated. Doing MySQL first meant a failed SQLite UPDATE
        // would leave MySQL showing the new status while SQLite kept the old one,
        // permanently desyncing the global index from the per-form record.
        if (isset($data['status'])) {
            // Best-effort mirror: the authoritative SQLite update already succeeded,
            // so a metadata-index failure must not 500 the caller. Status updates
            // are idempotent, so a retry/reconciliation is safe.
            try {
                // By form as well as id: the index holds every form's records, and an id is only
                // this form's to change.
                $mysqlStmt = $this->mysql->prepare("
                    UPDATE response_metadata SET status = :status WHERE id = :id AND form_id = :form_id
                ");
                $mysqlStmt->execute(['status' => self::metadataStatus((string) $data['status']), 'id' => $responseId, 'form_id' => $formId]);
            } catch (\Throwable $mirrorErr) {
                $this->logger->error('Failed to mirror response status to response_metadata', [
                    'responseId' => $responseId,
                    'error' => $mirrorErr->getMessage(),
                ]);
            }
        }

        $updatedResponse = $this->getResponse($formId, $responseId);

        // Dispatch webhook (strip sensitive metadata from payload); best-effort so a
        // delivery failure doesn't 500 a successful update.
        if ($this->webhookService !== null && $updatedResponse) {
            try {
                $webhookPayload = $updatedResponse;
                unset($webhookPayload['metadata']['ipAddress'], $webhookPayload['metadata']['userAgent'], $webhookPayload['metadata']['referrer']);
                $webhookPayload = $this->withFileReceiptUrls($formId, $webhookPayload);
                $this->webhookService->dispatch($formId, 'response.updated', $webhookPayload);
            } catch (\Throwable $hookErr) {
                $this->logger->error('Webhook dispatch failed after response update', [
                    'formId' => $formId, 'responseId' => $responseId, 'error' => $hookErr->getMessage(),
                ]);
            }
        }

        return $updatedResponse;
    }

    /**
     * Applies a partial edit, which is merged over a stored record: $edit gets the record and the
     * version to pass updateResponse, and works from those alone. When another edit lands first,
     * $edit runs again over the record as it now is, so both edits stay. It can run more than once.
     *
     * With $ifMatch, the caller named the version they mean: $edit gets it, and a conflict is
     * theirs to see. ResponseVersionConflict also means that the attempts ran out. Null when the
     * record isn't there.
     *
     * @template T
     * @param callable(array<string, mixed>, string): T $edit
     * @return T|null
     */
    public function mergeEdit(string $formId, string $responseId, callable $edit, ?string $ifMatch = null): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            $stored = $this->getResponse($formId, $responseId);
            if ($stored === null) {
                return null;
            }
            try {
                return $edit($stored, $ifMatch ?? self::etagOf($stored));
            } catch (ResponseVersionConflict $conflict) {
                if ($ifMatch !== null || $attempt >= self::MERGE_ATTEMPTS) {
                    throw $conflict;
                }
                // Edits that collide tend to arrive together: spread them out.
                usleep(random_int(1000, 15000) * $attempt);
            }
        }
    }

    /**
     * Delete a response
     */
    /**
     * Opportunistic records-retention purge (audit PRIV-001): when the form's
     * settings carry a positive `retentionDays`, responses older than the TTL
     * are removed THROUGH deleteResponse — so MySQL metadata/link rows and
     * uploaded files go with the authoritative SQLite row. Throttled to once
     * per hour per form (a `form_data` marker), capped per sweep, and never
     * fails the caller: a purge problem must not reject a live submission.
     */
    public function purgeExpiredIfDue(string $formId): int
    {
        try {
            $db = $this->sqlite->getFormDatabase($formId);
            $hour = (string) intdiv(time(), 3600);
            $stmt = $db->prepare("SELECT value FROM form_data WHERE key = 'retention_purged_hour'");
            $stmt->execute();
            $purgedHour = (string) $stmt->fetchColumn();
            $stmt->closeCursor();
            if ($purgedHour === $hour) {
                return 0;
            }

            // Read the retention setting BEFORE claiming this hour's slot: if the
            // settings read fails transiently, the throttle marker is NOT burned, so
            // the next submission retries this hour rather than letting expired PII
            // linger an extra hour. (deleteResponse tolerates a concurrent
            // double-purge, so reading before claiming introduces no race.)
            [$days] = $this->retentionOf($formId);

            // Claim this hour's slot now — concurrent submitters skip the work below.
            $claim = $db->prepare(
                "INSERT OR REPLACE INTO form_data (key, value, updated_at) VALUES ('retention_purged_hour', :h, datetime('now'))"
            );
            $claim->execute(['h' => $hour]);

            if ($days <= 0) {
                return 0;
            }

            $deleted = $this->deleteExpiredBatch($db, $formId, $days);
            if ($deleted > 0) {
                $this->logger->info('Retention purge removed expired responses', [
                    'formId' => $formId,
                    'deleted' => $deleted,
                    'retentionDays' => $days,
                ]);
            }
            return $deleted;
        } catch (\Throwable $e) {
            $this->logger->error('Retention purge failed', [
                'formId' => $formId,
                'error' => $e->getMessage(),
            ]);
            return 0;
        }
    }

    /** How the browser measures a string: in UTF-16 units, so an emoji is two. */
    private function browserLength(string $value): int
    {
        return (int) (strlen(mb_convert_encoding($value, 'UTF-16LE', 'UTF-8')) / 2);
    }

    /**
     * A rule's pattern is written for the browser's RegExp, so the same answer has to get the same
     * verdict here. Characters count rather than bytes (/u), which also makes PCRE's \d, \w and \b
     * read Unicode where the browser's read ASCII, so those are spelled out. `$` doesn't match
     * before a trailing newline (/D). What the browser takes as a plain letter or an empty class
     * would mean something else, or not compile, unless it is written its PCRE way.
     */
    private function pcreFromJs(string $pattern): string
    {
        $word = 'A-Za-z0-9_';
        $outside = [
            'd' => '[0-9]', 'D' => '[^0-9]', 'w' => "[{$word}]", 'W' => "[^{$word}]",
            'b' => "(?:(?<=[{$word}])(?![{$word}])|(?<![{$word}])(?=[{$word}]))",
            'B' => "(?:(?<=[{$word}])(?=[{$word}])|(?<![{$word}])(?![{$word}]))",
        ];
        $inside = [
            'd' => '0-9', 'D' => '\x{0}-\x{2F}\x{3A}-\x{10FFFF}', 'w' => $word,
            'W' => '\x{0}-\x{2F}\x{3A}-\x{40}\x{5B}-\x{5E}\x{60}\x{7B}-\x{10FFFF}',
        ];
        $out = '';
        $inClass = false;
        for ($i = 0, $n = strlen($pattern); $i < $n; $i++) {
            $char = $pattern[$i];
            if ($char === '\\' && $i + 1 < $n) {
                $next = $pattern[++$i];
                if ($next === 'u') {
                    if (preg_match('/\G[0-9a-fA-F]{4}/', $pattern, $hex, 0, $i + 1) !== 1) {
                        $out .= 'u'; // to the browser, \u with no code after it is a u
                        continue;
                    }
                    $code = (int) hexdec($hex[0]);
                    $i += 4;
                    if ($code >= 0xD800 && $code <= 0xDBFF && preg_match('/\G\\\\u([dD][c-fC-F][0-9a-fA-F]{2})/', $pattern, $low, 0, $i + 1) === 1) {
                        $code = 0x10000 + (($code - 0xD800) << 10) + ((int) hexdec($low[1]) - 0xDC00);
                        $i += 6;
                    }
                    $out .= sprintf('\x{%X}', $code);
                    continue;
                }
                if (isset(($inClass ? $inside : $outside)[$next])) {
                    $out .= ($inClass ? $inside : $outside)[$next];
                    continue;
                }
                $out .= ctype_alpha($next) && !str_contains($inClass ? 'bsStnvfrcx' : 'sStnvfrcxk', $next) ? $next : '\\' . $next;
                continue;
            }
            if ($inClass) {
                $inClass = $char !== ']';
                $out .= $char === '[' ? '\\[' : ($char === '/' ? '\\/' : $char);
                continue;
            }
            if ($char === '[' && substr($pattern, $i, 2) === '[]') {
                $out .= '(?!)';
                $i++;
            } elseif ($char === '[' && substr($pattern, $i, 3) === '[^]') {
                $out .= '[\s\S]';
                $i += 2;
            } else {
                $inClass = $char === '[';
                $out .= $char === '/' ? '\\/' : $char;
            }
        }
        return '/' . $out . '/uD';
    }

    /**
     * Everything past a form's retention period, for the nightly job: the purge above only runs
     * when a new record arrives, so a form that has gone quiet would keep its old records.
     *
     * A form kept in an app's table is purged there, through the bridge, when the table was made
     * for it (purgeExpiredFromTable). A form that names a table and is read without the bridge is
     * not purged at all: its own file then holds no record of its (or the copies it had before it
     * was bound, under the ids its live records have), and deleting those took the live records'
     * links, sent `response.deleted` for records that were there, and set the count to the file's.
     */
    public function purgeAllExpired(string $formId): int
    {
        [$days, $namesTable] = $this->retentionOf($formId);
        if ($days <= 0) {
            return 0;
        }
        $binding = $this->nativeTableBridge?->resolveBinding($formId);
        if ($binding !== null) {
            $total = 0;
            do {
                $deleted = $this->purgeExpiredFromTable($formId, $binding, $days);
                $total += $deleted;
            } while ($deleted > 0);
            return $total;
        }
        if (($namesTable && $this->nativeTableBridge === null) || !$this->sqlite->formDatabaseExists($formId)) {
            return 0;
        }
        $db = $this->sqlite->getFormDatabase($formId);
        $total = 0;
        do {
            $deleted = $this->deleteExpiredBatch($db, $formId, $days);
            $total += $deleted;
        } while ($deleted === self::RETENTION_BATCH);
        return $total;
    }

    /**
     * A form's retention period in days (0 for none), and whether its settings name an app's
     * table to keep its records in.
     *
     * @return array{0: int, 1: bool}
     */
    private function retentionOf(string $formId): array
    {
        $stmt = $this->mysql->prepare("SELECT settings FROM forms WHERE id = :id");
        $stmt->execute(['id' => $formId]);
        $settings = json_decode((string) ($stmt->fetchColumn() ?: '{}'), true);
        $settings = is_array($settings) ? $settings : [];
        return [(int) ($settings['retentionDays'] ?? 0), is_array($settings['nativeTableBinding'] ?? null)];
    }

    /**
     * Whether a form's retention period deletes its records: always for a form's own store, and
     * for a form kept in a table that was made for it (an app's Unified SQLite database, its own
     * records moved there: `managedByForm`). Never for a form bound to a table of an app's own:
     * those rows are the app's data, which other tables and the app's own code refer to, and an
     * owner who set a period on the form did not set one on the app.
     */
    public static function retentionApplies(array $settings): bool
    {
        $binding = $settings['nativeTableBinding'] ?? null;
        return !is_array($binding) || ($binding['managedByForm'] ?? false) === true;
    }

    /**
     * purgeExpiredIfDue for a form kept in an app's table, after a record is made there: hour by
     * hour, by the same marker in the form's own database, and only where the period applies.
     *
     * @param array<string, mixed> $binding
     */
    private function purgeExpiredFromTableIfDue(string $formId, array $binding): int
    {
        if (($binding['managedByForm'] ?? false) !== true) {
            return 0;
        }
        try {
            // In purgeExpiredIfDue's order: the hour's marker, the setting, then the claim.
            $db = $this->sqlite->getFormDatabase($formId);
            $hour = (string) intdiv(time(), 3600);
            $stmt = $db->prepare("SELECT value FROM form_data WHERE key = 'retention_purged_hour'");
            $stmt->execute();
            $purgedHour = (string) $stmt->fetchColumn();
            $stmt->closeCursor();
            if ($purgedHour === $hour) {
                return 0;
            }
            [$days] = $this->retentionOf($formId);
            $db->prepare("INSERT OR REPLACE INTO form_data (key, value, updated_at) VALUES ('retention_purged_hour', :h, datetime('now'))")
                ->execute(['h' => $hour]);
            if ($days <= 0) {
                return 0;
            }
            return $this->purgeExpiredFromTable($formId, $binding, $days);
        } catch (\Throwable $e) {
            $this->logger->error('Retention purge failed', ['formId' => $formId, 'error' => $e->getMessage()]);
            return 0;
        }
    }

    /**
     * One batch of a form's records past its retention period, from the table it is kept in, each
     * deleted as one delete is (deleteResponse: its links, its tombstone, the count). A record's
     * age is the table's created-at column, as a form's own store ages a record by when it was
     * submitted: with no such column nothing says when a row was made, and none is purged. Never
     * a table of an app's own (retentionApplies).
     *
     * @param array<string, mixed> $binding
     * @return int the records deleted
     */
    private function purgeExpiredFromTable(string $formId, array $binding, int $days): int
    {
        if (($binding['managedByForm'] ?? false) !== true || $this->nativeTableBridge === null) {
            return 0;
        }
        $cutoff = time() - $days * 86400;
        $before = gmdate('Y-m-d H:i:s', $cutoff);
        try {
            // `to` takes the second it names, so the second before the cutoff: older than it.
            $expired = $this->nativeTableBridge->listResponses($binding, [
                'to' => gmdate('Y-m-d H:i:s', $cutoff - 1),
                'sort' => 'submittedAt', 'sortDir' => 'asc',
                'limit' => self::RETENTION_BATCH,
            ]);
        } catch (ResponseListRefused $e) {
            $this->logger->warning('Retention cannot tell how old a form\'s records are', ['formId' => $formId, 'error' => $e->getMessage()]);
            return 0;
        }
        $deleted = 0;
        foreach ($expired as $record) {
            // A row whose time is empty is shown as made now, and is not old.
            if (!is_string($record['submittedAt'] ?? null) || $record['submittedAt'] >= $before) {
                continue;
            }
            try {
                if ($this->deleteResponse($formId, (string) $record['id'])) {
                    $deleted++;
                }
            } catch (\Throwable $e) {
                // One the table will not let go (a row that refers to it) holds no other back.
                $this->logger->error('Retention purge could not delete a record', ['formId' => $formId, 'responseId' => $record['id'], 'error' => $e->getMessage()]);
            }
        }
        if ($deleted > 0) {
            $this->logger->info('Retention purge removed expired responses', ['formId' => $formId, 'deleted' => $deleted, 'retentionDays' => $days]);
        }
        return $deleted;
    }

    private function deleteExpiredBatch(PDO $db, string $formId, int $days): int
    {
        $cutoff = date('Y-m-d H:i:s', time() - $days * 86400);
        $sel = $db->prepare("SELECT id FROM responses WHERE submitted_at < :cutoff LIMIT " . self::RETENTION_BATCH);
        $sel->execute(['cutoff' => $cutoff]);
        $deleted = 0;
        foreach ($sel->fetchAll(PDO::FETCH_COLUMN) ?: [] as $rid) {
            if ($this->deleteResponse($formId, (string) $rid)) {
                $deleted++;
            }
        }
        return $deleted;
    }

    /**
     * Audit FL-05: a PLACED private dataset replicates through the SIGNED op
     * log — a bare row delete would leave replicas/auditors unaware (the data
     * survives remotely and can resurrect on replay). Until signed
     * compare-and-swap tombstone operations ship (data-nodes N3+), permanent
     * deletion on placed datasets REFUSES loudly instead of returning a
     * success that is a lie. Legacy (unplaced) forms keep the exact old path.
     * @throws \RuntimeException 'placement_tombstones_unimplemented'
     */
    private function assertDeletableUnderPlacement(string $formId): void
    {
        if ($this->dataOperationLog?->placementFor($formId) !== null) {
            throw new \RuntimeException(
                'placement_tombstones_unimplemented: this dataset is placed on a data node — '
                . 'permanent deletion requires signed tombstone operations, which are not implemented yet. '
                . 'Nothing was deleted.'
            );
        }
    }

    public function deleteResponse(string $formId, string $responseId): bool
    {
        $this->assertDeletableUnderPlacement($formId);
        if ($this->nativeTableBridge !== null && ($binding = $this->nativeTableBridge->resolveBinding($formId)) !== null) {
            $before = $this->fileStorageService !== null && !NativeAppService::hasSandboxRootOverrides()
                ? $this->nativeTableBridge->getResponse($binding, $responseId)
                : null;
            $deleted = $this->nativeTableBridge->deleteResponse($binding, $responseId);
            // The row's links go with it, as a record's do below and a cleared table's do in
            // deleteAllResponses. Left behind, they pointed at a record that was gone, and at
            // whichever row the table gave that key to next. Not in a demo sandbox: its table is
            // a visitor's copy, and the links are the real form's.
            if ($deleted && !NativeAppService::hasSandboxRootOverrides()) {
                try {
                    $this->deleteResponseLinks($formId, $responseId);
                } catch (\Throwable $linkErr) {
                    $this->logger->error('Cross-store link cleanup failed after native-table response delete', [
                        'formId' => $formId, 'responseId' => $responseId, 'error' => $linkErr->getMessage(),
                    ]);
                }
                // So that a client keeping a copy hears it is gone (getResponseTombstones).
                $this->recordNativeTombstones($formId, [$responseId]);
                if ($before !== null && $this->fileStorageService !== null) {
                    $this->orphanFiles($formId, $this->fileStorageService->extractFileIds($before['answers']));
                }
                if ($this->webhookService !== null) {
                    try {
                        $this->webhookService->dispatch($formId, 'response.deleted', ['id' => $responseId]);
                    } catch (\Throwable $hookErr) {
                        $this->logger->error('Webhook dispatch failed after native-table response delete', [
                            'formId' => $formId, 'responseId' => $responseId, 'error' => $hookErr->getMessage(),
                        ]);
                    }
                }
                // The form's count goes down with it, as below (and likewise not for a visitor's copy).
                $this->syncResponseCount($formId);
            }
            return $deleted;
        }
        if (!$this->sqlite->formDatabaseExists($formId)) {
            return false;
        }

        $db = $this->sqlite->getFormDatabase($formId);

        // Read answers up front (to locate uploaded files) but DON'T delete the
        // files yet: files are unrecoverable, so we remove them only AFTER the
        // authoritative record is gone. Deleting them first risked a surviving
        // response row pointing at already-deleted files on a later failure.
        $answers = null;
        if ($this->fileStorageService !== null) {
            $fetchStmt = $db->prepare("SELECT answers FROM responses WHERE id = :id");
            $fetchStmt->execute(['id' => $responseId]);
            $row = $fetchStmt->fetch(PDO::FETCH_ASSOC);
            $fetchStmt->closeCursor();
            if ($row && !empty($row['answers'])) {
                $decoded = json_decode($row['answers'], true);
                if (is_array($decoded)) {
                    $answers = $decoded;
                }
            }
        }

        // Delete the authoritative SQLite row first (source of truth).
        $stmt = $db->prepare("DELETE FROM responses WHERE id = :id");
        $stmt->execute(['id' => $responseId]);
        $deleted = $stmt->rowCount() > 0;

        if ($deleted) {
            // Cross-store cleanup is best-effort: the source-of-truth row is already
            // gone, so a MySQL hiccup must not abort the method (it would only leave
            // a reconcilable orphan metadata/link row, not corrupt data).
            try {
                // Each by form as well as id: these tables hold every account's records, and an
                // id is not one record across them (see syncResponseLinks).
                $mysqlStmt = $this->mysql->prepare("DELETE FROM response_metadata WHERE id = :id AND form_id = :form");
                $mysqlStmt->execute(['id' => $responseId, 'form' => $formId]);

                $this->deleteResponseLinks($formId, $responseId);
            } catch (\Throwable $metaErr) {
                $this->logger->error('Cross-store cleanup failed after response delete', [
                    'formId' => $formId, 'responseId' => $responseId, 'error' => $metaErr->getMessage(),
                ]);
            }

            // Hand the response's uploaded files to the deferred GC — last, after the
            // record is gone. FILE-PRIV-001: no inline physical delete; the sweep
            // re-proves each file unreferenced first, so a second response that shares
            // a file id (restore/duplicate/legacy data) keeps its attachment.
            if ($this->fileStorageService !== null && is_array($answers)) {
                try {
                    foreach ($this->fileStorageService->extractFileIds($answers) as $fileId) {
                        $this->fileStorageService->markOrphaned($formId, $fileId);
                    }
                    $this->sweepFileGarbage($formId);
                } catch (\Throwable $fileErr) {
                    $this->logger->error('File cleanup failed after response delete', [
                        'formId' => $formId, 'responseId' => $responseId, 'error' => $fileErr->getMessage(),
                    ]);
                }
            }

            // Dispatch webhook (best-effort).
            if ($this->webhookService !== null) {
                try {
                    $this->webhookService->dispatch($formId, 'response.deleted', ['id' => $responseId]);
                } catch (\Throwable $hookErr) {
                    $this->logger->error('Webhook dispatch failed after response delete', [
                        'formId' => $formId, 'responseId' => $responseId, 'error' => $hookErr->getMessage(),
                    ]);
                }
            }

            // Keep the denormalized MySQL response_count in sync for list views.
            $this->syncResponseCount($formId);
        }

        return $deleted;
    }

    /**
     * Files a record no longer holds, handed to the deferred collection, which deletes one only
     * once nothing refers to it (fileIsReferenced). Best effort: the record is already written.
     *
     * @param array<int, string> $fileIds
     */
    private function orphanFiles(string $formId, array $fileIds): void
    {
        if ($this->fileStorageService === null || $fileIds === []) {
            return;
        }
        try {
            foreach (array_unique($fileIds) as $fileId) {
                $this->fileStorageService->markOrphaned($formId, $fileId);
            }
            $this->sweepFileGarbage($formId);
        } catch (\Throwable $fileErr) {
            $this->logger->error('File cleanup failed after a native-table write', ['formId' => $formId, 'error' => $fileErr->getMessage()]);
        }
    }

    /**
     * Forget the links one record holds and the links that point at it. By form as well as id:
     * the table holds every account's records, and an id is not one record across them (a form
     * bound to an app's table names its records by the table's key, "5").
     */
    private function deleteResponseLinks(string $formId, string $responseId): void
    {
        $this->mysql->prepare(
            "DELETE FROM response_links
             WHERE (source_form_id = :form1 AND source_response_id = :id1)
                OR (target_form_id = :form2 AND target_response_id = :id2)"
        )->execute(['form1' => $formId, 'id1' => $responseId, 'form2' => $formId, 'id2' => $responseId]);
    }

    /**
     * Delete EVERY response of a form in bulk — the 'start fresh' testing
     * reset. One SQLite DELETE instead of N requests; the same cross-store
     * hygiene as deleteResponse, batched: chunked response_metadata +
     * response_links cleanup, uploaded files handed to the deferred GC (never
     * inline-deleted, FILE-PRIV-001), ONE garbage sweep, ONE response_count
     * resync. Per-row webhooks are deliberately NOT dispatched (a bulk clear
     * firing hundreds of response.deleted hooks is the pattern this replaces).
     * Returns the number of rows removed.
     */
    public function isNativeTableBound(string $formId): bool
    {
        return $this->nativeTableBridge !== null && $this->nativeTableBridge->resolveBinding($formId) !== null;
    }

    public function deleteAllResponses(string $formId): int
    {
        // Audit FL-05: same refusal as deleteResponse — see that method.
        $this->assertDeletableUnderPlacement($formId);
        if ($this->nativeTableBridge !== null && ($binding = $this->nativeTableBridge->resolveBinding($formId)) !== null) {
            $gone = $fileIds = [];
            if ($this->fileStorageService !== null && !NativeAppService::hasSandboxRootOverrides()) {
                try {
                    $this->nativeTableBridge->eachResponse($binding, function (array $record) use (&$fileIds): void {
                        array_push($fileIds, ...($this->fileStorageService?->extractFileIds($record['answers']) ?? []));
                    });
                } catch (\Throwable) {
                    $fileIds = []; // kept: a table that cannot be read does not say which these are
                }
            }
            $deleted = $this->nativeTableBridge->deleteAllResponses($binding, $gone);
            // As one delete: not in a demo sandbox, whose table is a visitor's copy, while the
            // links, the tombstones and the count are the real form's.
            if (NativeAppService::hasSandboxRootOverrides()) {
                return $deleted;
            }
            try {
                $this->mysql->prepare('DELETE FROM response_links WHERE source_form_id = :f OR target_form_id = :f2')
                    ->execute(['f' => $formId, 'f2' => $formId]);
            } catch (\Throwable $metaErr) {
                $this->logger->error('Cross-store link cleanup failed after native-table bulk delete', [
                    'formId' => $formId, 'error' => $metaErr->getMessage(),
                ]);
            }
            $this->recordNativeTombstones($formId, $gone);
            $this->orphanFiles($formId, $fileIds);
            $this->syncResponseCount($formId);
            return $deleted;
        }
        if (!$this->sqlite->formDatabaseExists($formId)) {
            return 0;
        }
        $db = $this->sqlite->getFormDatabase($formId);

        // Collect ids (for the MySQL mirrors) and file ids (for the GC)
        // BEFORE the rows disappear.
        $ids = [];
        $fileIds = [];
        $rows = $db->query('SELECT id, answers FROM responses')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $ids[] = (string) $row['id'];
            if ($this->fileStorageService !== null && !empty($row['answers'])) {
                $decoded = json_decode((string) $row['answers'], true);
                if (is_array($decoded)) {
                    foreach ($this->fileStorageService->extractFileIds($decoded) as $fid) {
                        $fileIds[] = $fid;
                    }
                }
            }
        }
        if ($ids === []) {
            return 0;
        }

        // Source of truth first.
        $deleted = $db->exec('DELETE FROM responses');
        $deleted = is_int($deleted) ? $deleted : count($ids);

        // Cross-store cleanup is best-effort (same posture as deleteResponse):
        // the authoritative rows are already gone.
        try {
            foreach (array_chunk($ids, 500) as $chunk) {
                $ph = implode(',', array_fill(0, count($chunk), '?'));
                // By form as well as id, as deleteResponse does.
                $ofForm = [$formId, ...$chunk];
                $this->mysql->prepare("DELETE FROM response_metadata WHERE form_id = ? AND id IN ($ph)")->execute($ofForm);
                $this->mysql->prepare("DELETE FROM response_links WHERE source_form_id = ? AND source_response_id IN ($ph)")->execute($ofForm);
                $this->mysql->prepare("DELETE FROM response_links WHERE target_form_id = ? AND target_response_id IN ($ph)")->execute($ofForm);
            }
        } catch (\Throwable $metaErr) {
            $this->logger->error('Cross-store cleanup failed after bulk response delete', [
                'formId' => $formId, 'error' => $metaErr->getMessage(),
            ]);
        }

        if ($this->fileStorageService !== null && $fileIds !== []) {
            try {
                foreach (array_unique($fileIds) as $fid) {
                    $this->fileStorageService->markOrphaned($formId, $fid);
                }
                $this->sweepFileGarbage($formId);
            } catch (\Throwable $fileErr) {
                $this->logger->error('File cleanup failed after bulk response delete', [
                    'formId' => $formId, 'error' => $fileErr->getMessage(),
                ]);
            }
        }

        $this->syncResponseCount($formId);
        return $deleted;
    }

    /**
     * Recompute the per-form response count from the source-of-truth SQLite table
     * and store it on the MySQL forms row (denormalized for list views). Recompute
     * (not increment) so the count can't drift; best-effort so a sync failure never
     * breaks the response create/delete it follows.
     */
    private function syncResponseCount(string $formId): void
    {
        try {
            $count = $this->getResponseCount($formId);
            // Preserve updated_at: submitting/deleting a response is not a form edit,
            // and forms.updated_at is ON UPDATE CURRENT_TIMESTAMP (would otherwise
            // bump the form's "Last Modified" on every submission).
            $stmt = $this->mysql->prepare("UPDATE forms SET response_count = :cnt, updated_at = updated_at WHERE id = :id");
            $stmt->execute(['cnt' => $count, 'id' => $formId]);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to sync response_count', ['formId' => $formId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Get response count for a form
     */
    public function getResponseCount(string $formId, ?string $submittedByUserId = null): int
    {
        return $this->countIn($formId, $this->nativeTableBridge?->resolveBinding($formId), $submittedByUserId);
    }

    /** @param array<string, mixed>|null $binding the app's table that has the form's records (resolveBinding) */
    private function countIn(string $formId, ?array $binding, ?string $submittedByUserId = null): int
    {
        if ($this->nativeTableBridge !== null && $binding !== null) {
            return $this->nativeTableBridge->countResponses($binding, $submittedByUserId);
        }
        if (!$this->sqlite->formDatabaseExists($formId)) {
            return 0;
        }

        $db = $this->sqlite->getFormDatabase($formId);

        if ($submittedByUserId !== null) {
            $stmt = $db->prepare("SELECT COUNT(*) as count FROM responses WHERE json_extract(metadata, '$.submittedByUserId') = :submitted_by");
            $stmt->execute(['submitted_by' => $submittedByUserId]);
        } else {
            $stmt = $db->query("SELECT COUNT(*) as count FROM responses");
        }

        $row = $stmt->fetch();
        return (int)($row['count'] ?? 0);
    }

    /**
     * Per-form advisory lock (MySQL GET_LOCK), used as a cross-process mutex so a
     * quota check + insert can be made atomic and concurrent submissions cannot
     * both pass the check and overshoot the cap. Responses live in SQLite but the
     * mutex is shared via MySQL. Fails open (returns null) so a lock hiccup never
     * blocks submissions; release with releaseFormLock().
     */
    public function acquireFormLock(string $formId, int $timeoutSeconds = 5): ?string
    {
        $name = 'fl_form_submit_' . substr(hash('sha256', $formId), 0, 40);
        try {
            $stmt = $this->mysql->prepare("SELECT GET_LOCK(:n, :t)");
            $stmt->bindValue(':n', $name);
            $stmt->bindValue(':t', $timeoutSeconds, PDO::PARAM_INT);
            $stmt->execute();
            return ((int) $stmt->fetchColumn() === 1) ? $name : null;
        } catch (\Exception $e) {
            return null;
        }
    }

    public function releaseFormLock(?string $name): void
    {
        if ($name === null) {
            return;
        }
        try {
            $stmt = $this->mysql->prepare("SELECT RELEASE_LOCK(:n)");
            $stmt->execute(['n' => $name]);
        } catch (\Exception $e) {
            // best-effort; the lock also releases on connection close
        }
    }

    /** Aggregate only the fields shown on Home. Keep native table counts on the same path as analytics. */
    public function getFormActivity(string $formId, mixed $offset): array
    {
        $binding = $this->nativeTableBridge?->resolveBinding($formId);
        $count = $this->countIn($formId, $binding);
        $times = $count > 0 ? $this->responseTimes($formId, $binding, self::minutesAhead($offset)) : null;
        $last = $times['last'] ?? null;
        return [
            'totalResponses' => $count,
            'lastResponseAt' => $last,
            // Home links the newest response of its latest forms. Null for an app's own table, whose
            // rows the bridge names: Home then asks for that form's list, as it always did.
            'lastResponseId' => $last !== null && $binding === null ? $this->latestResponseId($formId) : null,
            'responsesByDate' => $times['days'] ?? [],
        ];
    }

    /** The response that heads the form's own list (buildResponsesOrderBy). */
    private function latestResponseId(string $formId): ?string
    {
        $id = $this->sqlite->getFormDatabase($formId)
            ->query('SELECT id FROM responses ORDER BY submitted_at DESC LIMIT 1')->fetchColumn();
        return is_string($id) && $id !== '' ? $id : null;
    }

    /** The caller sends its minutes ahead of UTC; 0 for what is no time zone's. */
    private static function minutesAhead(mixed $offset): int
    {
        $minutes = is_numeric($offset) ? (int) $offset : 0;
        return abs($minutes) <= 840 ? $minutes : 0;
    }

    /**
     * When a form's records were made, wherever they are kept: how many on each of the caller's
     * days, how many in all and the last of them. With no `from` or `to`, the days of the last 30.
     *
     * @param array<string, mixed>|null $binding the app's table that has them (resolveBinding)
     * @return array{days: list<array{date: string, count: int}>, count: int, last: ?string}|null
     *   null when nothing says: no database, or an app's table with no such column
     * @throws ResponseListRefused when asked for a time an app's table does not keep
     */
    private function responseTimes(string $formId, ?array $binding, int $minutesAhead, ?string $from = null, ?string $to = null): ?array
    {
        $read = static function (PDO $db, string $times) use ($minutesAhead, $from, $to): array {
            $within = 'FROM (' . $times . ') WHERE (:from IS NULL OR at >= :from) AND (:to IS NULL OR at <= :to)';
            $bounds = ['from' => $from, 'to' => $to];
            $all = $db->prepare("SELECT COUNT(*) AS count, MAX(at) AS last {$within}");
            $all->execute($bounds);
            $all = $all->fetch(PDO::FETCH_ASSOC);
            // Shift both the boundary and the buckets to the same local day, including the first
            // hours of the oldest day on the chart.
            $recent = $from === null && $to === null ? "AND date(at, :tz) >= date('now', :tz, '-30 days')" : '';
            $days = $db->prepare("SELECT date(at, :tz) AS date, COUNT(*) AS count {$within} {$recent} GROUP BY 1 HAVING date IS NOT NULL ORDER BY 1");
            $days->execute($bounds + ['tz' => sprintf('%+d minutes', $minutesAhead)]);
            return [
                'days' => array_map(static fn (array $day): array => ['date' => $day['date'], 'count' => (int) $day['count']], $days->fetchAll(PDO::FETCH_ASSOC)),
                'count' => (int) $all['count'],
                'last' => $all['last'] ?: null,
            ];
        };
        if ($this->nativeTableBridge !== null && $binding !== null) {
            if (($binding['createdAtColumn'] ?? null) === null) {
                if ($from !== null || $to !== null) {
                    throw new ResponseListRefused("This form's records are kept in an app's table with no column that says when a row was made, so they cannot be counted by `from` or `to`.");
                }
                return null;
            }
            return $this->nativeTableBridge->withTimes($binding, $read);
        }
        return $this->sqlite->formDatabaseExists($formId)
            ? $read($this->sqlite->getFormDatabase($formId), 'SELECT submitted_at AS at FROM responses')
            : null;
    }

    /**
     * Get form analytics: of all of it, or of what came `from` one time `to` another.
     *
     * @throws ResponseListRefused
     */
    public function getFormAnalytics(string $formId, array $options = []): array
    {
        $minutesAhead = self::minutesAhead($options['tzOffsetMinutes'] ?? null);
        $options = self::withDateBounds($options, $minutesAhead);
        $from = ($options['from'] ?? null) ?: null;
        $to = ($options['to'] ?? null) ?: null;
        // Default analytics response
        $defaultAnalytics = [
            'totalResponses' => 0,
            'totalViews' => 0,
            'totalStarts' => 0,
            'completionRate' => 0,
            'averageCompletionTime' => 0,
            'responsesByDate' => [],
            'lastResponseAt' => null,
        ];

        try {
            $binding = $this->nativeTableBridge?->resolveBinding($formId);
            $responseCount = $this->countIn($formId, $binding);
            $times = null;
            try {
                // The last submission's exact time (UTC) with them: the days are DAY-granular, so
                // consumers ranking forms by "last activity" (the dashboard) were comparing
                // midnight-of-day against full-precision edit timestamps and losing to any
                // same-day edit.
                $times = $this->responseTimes($formId, $binding, $minutesAhead, $from, $to);
            } catch (ResponseListRefused $e) {
                throw $e;
            } catch (\Exception $e) {
                $this->logger->warning('Analytics response times error', ['formId' => $formId, 'exception' => $e->getMessage()]);
            }
            if ($from !== null || $to !== null) {
                $responseCount = $times['count'] ?? 0;
            }

            // Average completion time: a single DB-side aggregate over ALL rows.
            // Previously fetched up to 1000 full rows via getFormResponses (which
            // also ran computed/tags batch queries + decoded answers/computed for
            // every row) just to average one metadata field — and only over the
            // most-recent 1000. json_extract is used throughout this service.
            // An app's table does not keep it.
            $avgTime = 0;
            try {
                if ($binding === null && $this->sqlite->formDatabaseExists($formId)) {
                    $conditions = ["json_extract(metadata, '$.completionTime') IS NOT NULL"];
                    $params = [];
                    self::applyDateBounds($options, $conditions, $params);
                    $stmt = $this->sqlite->getFormDatabase($formId)->prepare(
                        "SELECT AVG(CAST(json_extract(metadata, '$.completionTime') AS REAL)) FROM responses WHERE " . implode(' AND ', $conditions)
                    );
                    $stmt->execute($params);
                    $avgTime = (float)($stmt->fetchColumn() ?: 0);
                }
            } catch (\Exception $e) {
                // Log but continue - avgTime will remain 0
                $this->logger->warning('Analytics avgTime calculation error', ['formId' => $formId, 'exception' => $e->getMessage()]);
            }

            // Get aggregate stats from MySQL, which keeps them by the day (UTC)
            $mysqlStmt = $this->mysql->prepare("
                SELECT
                    COALESCE(SUM(views), 0) as total_views,
                    COALESCE(SUM(starts), 0) as total_starts,
                    COALESCE(SUM(completions), 0) as total_completions
                FROM form_analytics
                WHERE form_id = :form_id" . ($from === null ? '' : ' AND date >= :from') . ($to === null ? '' : ' AND date <= :to'));
            $mysqlStmt->execute(['form_id' => $formId]
                + ($from === null ? [] : ['from' => substr($from, 0, 10)])
                + ($to === null ? [] : ['to' => substr($to, 0, 10)]));
            $aggregates = $mysqlStmt->fetch() ?: [];

            $totalViews = (int)($aggregates['total_views'] ?? 0);
            $totalStarts = (int)($aggregates['total_starts'] ?? 0);
            $totalCompletions = (int)($aggregates['total_completions'] ?? 0) ?: $responseCount;

            // Completion (conversion) rate = completed submissions vs form views.
            // Capped at 100% because a single view can yield multiple completions
            // (refresh, embeds) and because completions recorded before view
            // tracking shipped have no matching view. Falls back to starts, then
            // to "100% if there are responses" when no view data exists yet.
            $denominator = $totalViews > 0 ? $totalViews : $totalStarts;
            $completionRate = $denominator > 0
                ? min(100, ($totalCompletions / $denominator) * 100)
                : ($responseCount > 0 ? 100 : 0);

            return [
                'totalResponses' => $responseCount,
                'totalViews' => $totalViews,
                'totalStarts' => $totalStarts,
                'completionRate' => round($completionRate, 2),
                'averageCompletionTime' => round((float)$avgTime, 2),
                'responsesByDate' => $times['days'] ?? [],
                'lastResponseAt' => $times['last'] ?? null,
            ];
        } catch (ResponseListRefused $e) {
            throw $e;
        } catch (\Exception $e) {
            // Log the error but return default analytics
            $this->logger->error('Analytics error', ['formId' => $formId, 'exception' => $e->getMessage()]);
            return $defaultAnalytics;
        }
    }

    /**
     * Export responses to CSV format
     */
    /**
     * Export responses as CSV, writing to the provided stream in batches.
     * Returns headers array for Content-Disposition.
     *
     * @param resource $outputStream A writable stream (e.g. php://output)
     * @param ?string $submittedByUserId only this user's own rows (a view-own caller), as the
     *   record list filters them
     * @param array<string, ?string>|null $readableTargets for a caller other than the owner: the
     *   linked-record target forms whose labels they may read, each mapped to null (any record)
     *   or the user id whose own records only (view-own); a target not in the map gives no label.
     *   Null: the owner, whose own forms all resolve.
     */
    public function exportResponsesStreaming(string $formId, array $fields, $outputStream, ?string $submittedByUserId = null, ?array $readableTargets = null, int $maxExportRows = 100000): int
    {
        // §9.2 gate: CSV assembly interprets answers per field — refuse for private
        // forms (client-side decrypt-and-export replaces it; sqlite-bundle and
        // account-backup exports stay allowed as they copy ciphertext verbatim).
        $this->assertNotPrivate($formId);
        // Identify linked_record fields for display value resolution
        $linkedFields = [];
        foreach ($fields as $field) {
            if (($field['type'] ?? '') === 'linked_record' && !empty($field['properties']['targetFormId'])) {
                $linkedFields[$field['id']] = $field;
            }
        }

        // Pre-build value->label maps for choice fields so exports show readable labels
        // (e.g. "Sales Question") instead of stored option values (e.g. "option_3").
        $choiceLabelMaps = [];
        foreach ($fields as $field) {
            if (in_array($field['type'] ?? '', ['dropdown', 'multiple_choice', 'checkboxes'], true)) {
                $map = [];
                foreach ($field['properties']['options'] ?? [] as $opt) {
                    if (isset($opt['value'])) {
                        $map[(string) $opt['value']] = (string) ($opt['label'] ?? $opt['value']);
                    }
                }
                if ($map) {
                    $choiceLabelMaps[$field['id']] = $map;
                }
            }
        }

        // Restrict linked-record resolution to forms owned by THIS form's owner,
        // so a crafted cross-tenant targetFormId can't leak another user's data.
        $exportOwnerId = null;
        if (!empty($linkedFields)) {
            $ownerStmt = $this->mysql->prepare("SELECT user_id FROM forms WHERE id = :id");
            $ownerStmt->execute(['id' => $formId]);
            $exportOwnerId = $ownerStmt->fetchColumn() ?: null;
        }

        // Write UTF-8 BOM so Excel correctly interprets Unicode characters
        fwrite($outputStream, "\xEF\xBB\xBF");

        // Header row (sanitize against CSV formula injection)
        $headers = ['Response ID', 'Submitted At (UTC)', 'Status'];
        foreach ($fields as $field) {
            // Display-only layout fields carry no data — don't emit empty columns for them.
            if (in_array($field['type'] ?? '', ['section', 'statement', 'welcome_screen', 'thank_you'], true)) {
                continue;
            }
            $label = $field['label'] ?? $field['id'];
            // Same neutralization as the data rows below (leading whitespace/TAB/CR
            // before a formula trigger) so the header can't smuggle a formula either.
            if (is_string($label) && preg_match('/^\s*[=+\-@\t\r]/', $label)) {
                $label = "'" . $label;
            }
            $headers[] = $label;
        }
        // Pass the $escape arg explicitly: PHP 8.4 deprecates the implicit default, and ''
        // (no backslash escaping) is the RFC-4180-correct behavior spreadsheets expect.
        fputcsv($outputStream, $headers, ',', '"', '');

        $isNativeBound = $this->isNativeTableBound($formId);
        $batchSize = $isNativeBound ? 250 : 500;
        $totalWritten = 0;

        $batchOptions = $isNativeBound
            ? ['limit' => $batchSize, 'offset' => 0]
            : (self::EXPORT_ORDER + ['limit' => $batchSize]);
        if ($submittedByUserId !== null) {
            $batchOptions['submittedByUserId'] = $submittedByUserId;
        }
        do {
            $batch = $this->getFormResponses($formId, $batchOptions);

            // Resolve linked record display values for this batch
            $linkedDisplayCache = [];
            if (!empty($linkedFields)) {
                $linkedDisplayCache = $this->resolveLinkedRecordDisplayValues($batch, $linkedFields, $exportOwnerId, $readableTargets);
            }

            foreach ($batch as $response) {
                $row = [
                    $response['id'],
                    $response['submittedAt'],
                    $response['status'],
                ];

                foreach ($fields as $field) {
                    // Skip display-only layout fields so row columns stay aligned with the header.
                    if (in_array($field['type'] ?? '', ['section', 'statement', 'welcome_screen', 'thank_you'], true)) {
                        continue;
                    }
                    $value = $response['answers'][$field['id']] ?? '';

                    // Resolve linked record IDs to display text
                    if (isset($linkedFields[$field['id']]) && $value !== '' && $value !== null) {
                        if (is_array($value)) {
                            $displayParts = [];
                            foreach ($value as $refId) {
                                if (!is_scalar($refId)) {
                                    continue;
                                }
                                $displayParts[] = $linkedDisplayCache[$field['id']][$refId] ?? $refId;
                            }
                            $value = implode(', ', $displayParts);
                        } else {
                            $value = $linkedDisplayCache[$field['id']][$value] ?? $value;
                        }
                    } elseif ($field['type'] === 'file_upload' && is_array($value)) {
                        $value = implode(', ', array_map(fn($f) => $f['originalFilename'] ?? 'File', $value));
                    } elseif ($field['type'] === 'location' && is_array($value)) {
                        $lat = $value['latitude'] ?? '';
                        $lng = $value['longitude'] ?? '';
                        $value = $lat !== '' && $lng !== '' ? "$lat, $lng" : '';
                    } elseif (isset($choiceLabelMaps[$field['id']])) {
                        $map = $choiceLabelMaps[$field['id']];
                        $value = is_array($value)
                            ? implode(', ', array_map(fn($v) => $map[(string) $v] ?? (string) $v, $value))
                            : ($map[(string) $value] ?? (string) $value);
                    } elseif ($field['type'] === 'signature' && is_string($value)) {
                        if (str_starts_with($value, 'data:')) {
                            $value = '[signature]';
                        } elseif (str_starts_with($value, 'typed:')) {
                            $value = substr($value, 6);
                        }
                    } elseif (is_array($value)) {
                        $value = implode(', ', array_map(fn($v) => is_array($v) ? json_encode($v) : (string)$v, $value));
                    }

                    $row[] = $value;
                }

                // Prevent CSV formula injection (also check after trimming whitespace/tabs)
                foreach ($row as &$cell) {
                    if (is_string($cell) && preg_match('/^\s*[=+\-@\t\r]/', $cell)) {
                        $cell = "'" . $cell;
                    }
                }
                unset($cell);
                fputcsv($outputStream, $row, ',', '"', '');
                $totalWritten++;
            }

            if ($isNativeBound) {
                $batchOptions['offset'] = $totalWritten;
            } else {
                $batchOptions['before'] = self::pageEnd($batch);
            }
        } while (count($batch) === $batchSize && $totalWritten < $maxExportRows);

        // Stopping has to show in the file, or the owner takes it for the whole form.
        if ($totalWritten >= $maxExportRows && $this->getFormResponses($formId, ['limit' => 1] + $batchOptions) !== []) {
            fputcsv($outputStream, ["Export stopped at {$totalWritten} rows. This form has more: use the SQLite export."], ',', '"', '');
        }

        return $totalWritten;
    }

    /**
     * Resolve linked record IDs to display text for a batch of responses.
     * Returns: [fieldId => [responseId => displayText]]
     */
    private function resolveLinkedRecordDisplayValues(array $responses, array $linkedFields, ?string $ownerId = null, ?array $readableTargets = null): array
    {
        // Collect all referenced IDs grouped by target form
        $refsByForm = []; // targetFormId => [id => true]
        foreach ($responses as $resp) {
            $answers = $resp['answers'] ?? [];
            foreach ($linkedFields as $fieldId => $field) {
                $targetFormId = $field['properties']['targetFormId'];
                $val = $answers[$fieldId] ?? null;
                if ($val === null || $val === '' || $val === []) continue;

                if (!isset($refsByForm[$targetFormId])) {
                    $refsByForm[$targetFormId] = [];
                }

                if (is_array($val)) {
                    foreach ($val as $id) {
                        if (is_string($id) && $id !== '') {
                            $refsByForm[$targetFormId][$id] = true;
                        }
                    }
                } elseif (is_string($val) && $val !== '') {
                    $refsByForm[$targetFormId][$val] = true;
                }
            }
        }

        // Cross-tenant guard: only resolve target forms owned by the exporting
        // user. A linked_record pointing at another tenant's form is skipped
        // (its column shows the raw id rather than leaking that form's data).
        // Fail CLOSED: if the owner is unknown, resolve NOTHING rather than
        // resolving every referenced form (which would leak other tenants' data).
        if (!empty($refsByForm)) {
            if ($ownerId === null) {
                $refsByForm = [];
            } else {
                $targetIds = array_keys($refsByForm);
                $placeholders = implode(',', array_fill(0, count($targetIds), '?'));
                $ownStmt = $this->mysql->prepare("SELECT id FROM forms WHERE id IN ($placeholders) AND user_id = ?");
                $ownStmt->execute(array_merge($targetIds, [$ownerId]));
                $allowed = array_flip($ownStmt->fetchAll(\PDO::FETCH_COLUMN));
                $refsByForm = array_intersect_key($refsByForm, $allowed);
            }
        }
        // A caller other than the owner: only the targets they may read (see exportResponsesStreaming).
        if ($readableTargets !== null) {
            $refsByForm = array_intersect_key($refsByForm, $readableTargets);
        }

        // Batch-fetch and build display text
        $cache = []; // fieldId => [responseId => displayText]
        foreach ($refsByForm as $targetFormId => $idMap) {
            $targetResponses = $this->getResponsesByIds($targetFormId, array_map('strval', array_keys($idMap)));
            $onlyOwnOf = $readableTargets[$targetFormId] ?? null;
            if ($onlyOwnOf !== null) {
                $targetResponses = array_filter($targetResponses, static fn (array $r): bool => ($r['metadata']['submittedByUserId'] ?? null) === $onlyOwnOf);
            }

            // Two fields can link to one form and name its records by other answers of theirs.
            foreach ($linkedFields as $fieldId => $field) {
                if (($field['properties']['targetFormId'] ?? '') !== $targetFormId) {
                    continue;
                }
                $displayFieldIds = $field['properties']['displayFieldIds'] ?? [];
                foreach ($targetResponses as $tr) {
                    $answers = $tr['answers'] ?? [];
                    $parts = [];

                    if (!empty($displayFieldIds)) {
                        foreach ($displayFieldIds as $dfid) {
                            $val = $answers[$dfid] ?? null;
                            if ($val !== null && $val !== '') {
                                $parts[] = is_array($val) ? implode(', ', $val) : (string)$val;
                            }
                        }
                    } else {
                        // Fallback: use the first text-like values
                        $count = 0;
                        foreach ($answers as $val) {
                            if ($count >= 2) break;
                            if (is_string($val) && $val !== '') {
                                $parts[] = $val;
                                $count++;
                            }
                        }
                    }

                    $cache[$fieldId][$tr['id']] = implode(' - ', $parts) ?: ('Record ' . substr($tr['id'], 0, 8));
                }
            }
        }

        return $cache;
    }

    /**
     * @deprecated Use exportResponsesStreaming() for memory-efficient export
     */
    public function exportResponses(string $formId, array $fields): string
    {
        $output = fopen('php://temp', 'r+');
        $this->exportResponsesStreaming($formId, $fields, $output);
        rewind($output);
        $csv = stream_get_contents($output);
        fclose($output);
        return $csv;
    }

    /**
     * Record a form view for analytics. Best-effort — never throws so it can be
     * called inline from public form-serving endpoints without risking the
     * response. Powers the completion/conversion rate in form analytics.
     */
    public function recordView(string $formId): void
    {
        try {
            $this->updateAnalytics($formId, 'view');
        } catch (\Throwable $e) {
            if (self::isNoSuchForm($e)) {
                return;
            }
            $this->logger->warning('Failed to record form view', ['formId' => $formId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Record a form "start" (first interaction) for analytics. Best-effort — never
     * throws. Powers the view → start → completion funnel in form analytics.
     */
    public function recordStart(string $formId): void
    {
        try {
            $this->updateAnalytics($formId, 'start');
        } catch (\Throwable $e) {
            if (self::isNoSuchForm($e)) {
                return;
            }
            $this->logger->warning('Failed to record form start', ['formId' => $formId, 'error' => $e->getMessage()]);
        }
    }

    /** Anyone can name a form that isn't there, and nothing went wrong: no reason to fill the log. */
    private static function isNoSuchForm(\Throwable $e): bool
    {
        return $e instanceof \PDOException && (string) $e->getCode() === '23000';
    }

    /**
     * Update form analytics
     *
     * Note: Uses validated column names in SQL. The column name is strictly
     * controlled by the match statement and validated against a whitelist
     * to prevent any possibility of SQL injection.
     */
    private function updateAnalytics(string $formId, string $type): void
    {
        $today = date('Y-m-d');

        // Map type to column name - strictly controlled
        $column = match ($type) {
            'view' => 'views',
            'start' => 'starts',
            'completion' => 'completions',
            default => null,
        };

        if (!$column) {
            return;
        }

        // Whitelist validation as defense-in-depth
        // This ensures even if the match statement is extended incorrectly,
        // we won't have SQL injection
        $allowedColumns = ['views', 'starts', 'completions'];
        if (!in_array($column, $allowedColumns, true)) {
            $this->logger->warning('Invalid analytics column attempted', ['column' => $column]);
            return;
        }

        // Use separate prepared statements for each column type
        // This avoids any string interpolation in SQL entirely
        $queries = [
            'views' => "
                INSERT INTO form_analytics (id, form_id, date, views)
                VALUES (:id, :form_id, :date, 1)
                ON DUPLICATE KEY UPDATE views = views + 1
            ",
            'starts' => "
                INSERT INTO form_analytics (id, form_id, date, starts)
                VALUES (:id, :form_id, :date, 1)
                ON DUPLICATE KEY UPDATE starts = starts + 1
            ",
            'completions' => "
                INSERT INTO form_analytics (id, form_id, date, completions)
                VALUES (:id, :form_id, :date, 1)
                ON DUPLICATE KEY UPDATE completions = completions + 1
            ",
        ];

        $stmt = $this->mysql->prepare($queries[$column]);
        $stmt->execute([
            'id' => $this->generateUuid(),
            'form_id' => $formId,
            'date' => $today,
        ]);
    }

    /**
     * Batch-format multiple response rows (2 queries total instead of 2-per-row)
     */
    private function formatResponses(PDO $db, array $rows): array
    {
        if (empty($rows)) {
            return [];
        }

        $responseIds = array_column($rows, 'id');

        // Batch-load computed fields
        $computedMap = []; // responseId => [field_name => value]
        try {
            foreach (array_chunk($responseIds, 500) as $chunk) {
                $placeholders = implode(',', array_fill(0, count($chunk), '?'));
                $stmt = $db->prepare("SELECT response_id, field_name, field_value FROM computed WHERE response_id IN ($placeholders)");
                $stmt->execute($chunk);
                while ($field = $stmt->fetch()) {
                    $value = $field['field_value'];
                    $decoded = json_decode($value, true);
                    $computedMap[$field['response_id']][$field['field_name']] =
                        json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
                }
            }
        } catch (\PDOException $e) {
            $this->logger->warning('Computed fields table not ready', ['exception' => $e->getMessage()]);
        }

        // Batch-load tags
        $tagsMap = []; // responseId => [tag, ...]
        try {
            foreach (array_chunk($responseIds, 500) as $chunk) {
                $placeholders = implode(',', array_fill(0, count($chunk), '?'));
                $stmt = $db->prepare("SELECT response_id, tag FROM tags WHERE response_id IN ($placeholders)");
                $stmt->execute($chunk);
                while ($tagRow = $stmt->fetch()) {
                    $tagsMap[$tagRow['response_id']][] = $tagRow['tag'];
                }
            }
        } catch (\PDOException $e) {
            $this->logger->warning('Tags table not ready', ['exception' => $e->getMessage()]);
        }

        // Assemble results
        $responses = [];
        foreach ($rows as $row) {
            $responseId = $row['id'];
            $responses[] = [
                'id' => $responseId,
                'answers' => json_decode($row['answers'], true),
                'status' => $row['status'],
                'submittedAt' => $row['submitted_at'],
                'updatedAt' => $row['updated_at'],
                'metadata' => json_decode($row['metadata'] ?? '{}', true),
                'computed' => $computedMap[$responseId] ?? [],
                'tags' => $tagsMap[$responseId] ?? [],
            ];
        }

        return $responses;
    }

    /**
     * Format a single response row for output (delegates to batch for consistency)
     */
    private function formatResponse(PDO $db, array $row): array
    {
        $result = $this->formatResponses($db, [$row]);
        return $result[0];
    }

    /**
     * What the text of a choice cell means: option value by the text that names it. The export
     * writes labels and the builder names every value option_1, so a label has to be read, and it
     * wins over a value spelled the same. A label two options share names neither: it stays out, and
     * the validator refuses the cell rather than this guessing which was meant.
     *
     * @return array<string, mixed>
     */
    private static function choiceCellMap(array $field): array
    {
        $options = array_values(array_filter(
            is_array($field['properties']['options'] ?? null) ? $field['properties']['options'] : [],
            static fn (mixed $option): bool => is_array($option) && isset($option['value'])
        ));
        $map = [];
        foreach ($options as $option) {
            $map[trim((string) $option['value'])] = $option['value'];
        }
        $labels = array_map(static fn (array $option): string => trim((string) ($option['label'] ?? '')), $options);
        $uses = array_count_values($labels);
        foreach ($options as $i => $option) {
            if ($labels[$i] !== '' && $uses[$labels[$i]] === 1) {
                $map[$labels[$i]] = $option['value'];
            }
        }
        unset($map['']);
        return $map;
    }

    /**
     * The options in a checkbox cell. The export joins labels with ", " and a label can hold a
     * comma itself, so known text is matched first, longest first. Anything else is kept up to the
     * next comma for the validator to name.
     *
     * @param array<string, mixed> $map from choiceCellMap
     * @return list<mixed>
     */
    private static function choicesInCell(string $cell, array $map): array
    {
        $texts = array_map('strval', array_keys($map)); // a numeric key comes back as an int
        usort($texts, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $choices = [];
        $rest = ltrim($cell);
        while ($rest !== '') {
            foreach ($texts as $text) {
                $after = str_starts_with($rest, $text) ? ltrim(substr($rest, strlen($text))) : null;
                if ($after === '' || ($after !== null && $after[0] === ',')) {
                    $choices[] = $map[$text];
                    $rest = ltrim(ltrim($after, ','));
                    continue 2;
                }
            }
            $comma = strpos($rest, ',');
            $unknown = rtrim($comma === false ? $rest : substr($rest, 0, $comma));
            if ($unknown !== '') {
                $choices[] = $unknown;
            }
            $rest = $comma === false ? '' : ltrim(substr($rest, $comma + 1));
        }
        return $choices;
    }

    /**
     * Import responses from CSV data
     *
     * @param string $formId The form to import into
     * @param array $rows Array of CSV rows, each an array of cells
     * @param array $columnMapping Map of a row's key (the controller's rows are keyed by column position) => field ID
     * @param array $fields Form field definitions for type coercion
     * @return array { created: int, skipped: int, total: int, errors: [{row: int, errors: string[]}] }
     */
    public function importResponses(string $formId, array $rows, array $columnMapping, array $fields): array
    {
        // §9.2 gate: CSV import writes PLAINTEXT answers — impossible on a private
        // form (restoreResponses, which re-inserts stored rows verbatim for backup
        // restore, deliberately stays allowed: it moves ciphertext, not plaintext).
        $this->assertNotPrivate($formId);
        if (count($rows) > 1000) {
            throw new \RuntimeException('Maximum 1000 rows allowed per import');
        }

        // Build field type + label maps from fields array (label used in errors so
        // they name the field the user recognizes, not the internal id).
        $fieldTypeMap = [];
        $fieldLabelMap = [];
        $choiceCells = [];
        foreach ($fields as $field) {
            if (isset($field['id']) && isset($field['type'])) {
                $fieldTypeMap[$field['id']] = $field['type'];
                $fieldLabelMap[$field['id']] = $field['label'] ?? $field['id'];
                if (in_array($field['type'], ['dropdown', 'multiple_choice', 'checkboxes'], true)) {
                    $choiceCells[$field['id']] = self::choiceCellMap($field);
                }
            }
        }

        // Don't resurrect a per-form SQLite DB for a form that no longer exists.
        if (!$this->formExists($formId)) {
            throw new \RuntimeException('Form not found');
        }

        $binding = $this->nativeTableBridge?->resolveBinding($formId);
        $db = null;
        if ($binding === null) {
            $db = $this->sqlite->getFormDatabase($formId);
            $this->sqlite->migrateFormDatabase($db);
        }

        $created = 0;
        $skipped = 0;
        $errors = [];
        $total = count($rows);
        $mysqlInsertedIds = []; // Track for cleanup if SQLite commit fails
        $ready = [];
        $mapped = [];
        $imported = [];

        try {
            // Validation can run the sandbox for each row, so it happens before the transaction:
            // holding the write lock across it, public submissions wait, then fail as locked.
            foreach ($rows as $rowIndex => $row) {
                $rowErrors = [];
                $answers = [];

                // Map CSV columns to field IDs using columnMapping. This step only
                // COERCES (CSV cells are strings); validation happens through the
                // canonical validator below (audit FL-16) — a non-numeric number is
                // kept as-is so the validator names the failure. What the export changes on
                // the way out (exportResponsesStreaming) is put back here.
                foreach ($columnMapping as $csvColumn => $fieldId) {
                    if ($fieldId === '' || $fieldId === 'skip') {
                        continue;
                    }

                    $value = CsvUpload::withoutExportApostrophe((string) ($row[$csvColumn] ?? ''));
                    $fieldType = $fieldTypeMap[$fieldId] ?? 'short_text';
                    switch ($fieldType) {
                        case 'number':
                            $value = $value === '' ? null : (is_numeric($value) ? floatval($value) : $value);
                            break;
                        case 'dropdown':
                        case 'multiple_choice':
                            $value = $choiceCells[$fieldId][trim($value)] ?? $value;
                            break;
                        case 'checkboxes':
                            $value = $value !== '' ? self::choicesInCell($value, $choiceCells[$fieldId] ?? []) : [];
                            break;
                        case 'rating':
                        case 'scale':
                            $value = $value === '' ? null : (is_numeric($value) ? intval($value) : $value);
                            break;
                        case 'location':
                            $parts = array_map('trim', explode(',', $value));
                            if (count($parts) === 2 && is_numeric($parts[0]) && is_numeric($parts[1])) {
                                $value = ['latitude' => (float) $parts[0], 'longitude' => (float) $parts[1]];
                            }
                            break;
                        case 'file_upload':
                            // The cell holds file names and no files, so there is nothing to keep
                            // (the wizard says so). A required file field then refuses the row.
                            continue 2;
                        case 'signature':
                            if ($value === '[signature]') {
                                continue 2; // a drawn signature: the export writes this in its place
                            }
                            // A typed signature is stored with this prefix, and exported without it.
                            if ($value !== '' && preg_match('/^(typed|data):/', $value) !== 1) {
                                $value = 'typed:' . $value;
                            }
                            break;
                        default:
                            // Keep as string
                            break;
                    }

                    $answers[$fieldId] = $value;
                }

                // Skip rows where every mapped field is blank. $answers always has
                // the mapped keys (with possibly-empty values), so empty($answers)
                // never catches a blank row — check the VALUES instead.
                $hasValue = false;
                foreach ($answers as $v) {
                    if ($v !== '' && $v !== null && $v !== []) { $hasValue = true; break; }
                }
                if (!$hasValue) {
                    $skipped++;
                    $rowErrors[] = 'No mapped fields had values';
                    $errors[] = ['row' => $rowIndex + 1, 'errors' => $rowErrors];
                    continue;
                }

                // Audit FL-16: CSV import rides the SAME sanitize → validate → normalize
                // pipeline as API/MCP creation — an import must never mint records the
                // other write paths would reject. sanitize strips calculated/hidden/
                // unknown columns (they are computed or non-input, never stored raw);
                // validate applies required/choice/range/email/date/file/builder rules
                // with conditional visibility; INVALID ROWS ARE NEVER INSERTED and are
                // reported with structured per-field errors.
                $mapped[$rowIndex] = $this->sanitizeSubmittedAnswers($fields, $answers);
            }
            // As a submission's are, before its rules are looked at: they can depend on them.
            foreach ($this->applyCalculatedFieldsToRows($fields, $mapped) as $rowIndex => $answers) {
                $rowErrors = [];
                $validationErrors = $this->validateSubmittedAnswers($fields, $answers);
                if ($validationErrors !== []) {
                    foreach ($validationErrors as $errFieldId => $message) {
                        $rowErrors[] = "Field '" . ($fieldLabelMap[$errFieldId] ?? $errFieldId) . "': {$message}";
                    }
                    $skipped++;
                    $errors[] = ['row' => $rowIndex + 1, 'errors' => $rowErrors];
                    continue;
                }
                $answers = $this->normalizeAnswers($fields, $answers, $formId);

                // Explicit JSON-encoding failure handling (audit FL-16): a cell with
                // invalid character data must fail ITS row, not corrupt the store.
                $answersJson = json_encode($answers);
                if ($answersJson === false) {
                    $skipped++;
                    $errors[] = ['row' => $rowIndex + 1, 'errors' => ['Row contains values that cannot be encoded (invalid character data)']];
                    continue;
                }
                $ready[] = [$rowIndex, $answers, $answersJson];
            }

            if ($binding !== null && $this->nativeTableBridge !== null) {
                $now = date('Y-m-d H:i:s');
                foreach ($ready as [$rowIndex, $answers]) {
                    try {
                        // No status: a CSV carries none, and the status column is the table's own,
                        // often one of the columns imported. Sent as 'submitted', it took the place
                        // of the imported value, and a column of numbers refused every row.
                        $record = $this->nativeTableBridge->createResponse($binding, [
                            'answers' => $answers,
                            'metadata' => [
                                'source' => 'csv_import',
                                'importedAt' => $now,
                            ],
                        ]);
                        $created++;
                        $imported[(string) ($record['id'] ?? '')] = $answers;
                    } catch (\Exception $e) {
                        $skipped++;
                        $errors[] = ['row' => $rowIndex + 1, 'errors' => [$e->getMessage()]];
                    }
                }
                usort($errors, static fn (array $a, array $b): int => $a['row'] <=> $b['row']);
                $this->syncImportedLinks($formId, $fields, $imported);
                if ($created > 0) {
                    $this->syncResponseCount($formId);
                }
                return [
                    'created' => $created,
                    'skipped' => $skipped,
                    'total' => $total,
                    'errors' => $errors,
                ];
            }

            assert($db !== null);
            $db->beginTransaction();
            foreach ($ready as [$rowIndex, $answers, $answersJson]) {
                try {
                    $id = $this->generateUuid();
                    $now = date('Y-m-d H:i:s');
                    $metadata = [
                        'source' => 'csv_import',
                        'importedAt' => $now,
                    ];

                    // Insert into SQLite responses table
                    $sqliteStmt = $db->prepare("
                        INSERT INTO responses (id, answers, metadata, status, submitted_at, updated_at)
                        VALUES (:id, :answers, :metadata, :status, :submitted_at, :updated_at)
                    ");

                    $sqliteStmt->execute([
                        'id' => $id,
                        'answers' => $answersJson,
                        'metadata' => json_encode($metadata),
                        'status' => 'submitted',
                        'submitted_at' => $now,
                        'updated_at' => $now,
                    ]);

                    // Atomic enable-race gate (§9.1): refuse plaintext mirror insert if form_encryption arrived.
                    try {
                        $mysqlStmt = $this->mysql->prepare("
                            INSERT INTO response_metadata (id, form_id, status, submitted_at)
                            SELECT :id, :form_id, :status, :submitted_at
                            FROM DUAL
                            WHERE NOT EXISTS (SELECT 1 FROM form_encryption WHERE form_id = :fe_form_id)
                        ");

                        $mysqlStmt->execute([
                            'id' => $id,
                            'form_id' => $formId,
                            'status' => 'submitted',
                            'submitted_at' => $now,
                            'fe_form_id' => $formId,
                        ]);
                        if ($mysqlStmt->rowCount() === 0) {
                            $db->exec("DELETE FROM responses WHERE id = " . $db->quote($id));
                            $this->formEncryption ??= new FormEncryptionService($this->mysql, $this->sqlite);
                            if ($this->formEncryption->encryptionState($formId) === 'enabling') {
                                throw new EncryptionEnablingException();
                            }
                            throw new PrivateFormEncryptedException();
                        }
                        $mysqlInsertedIds[] = $id;
                    } catch (\Exception $mysqlErr) {
                        // Roll back the SQLite insert to keep databases in sync
                        $db->exec("DELETE FROM responses WHERE id = " . $db->quote($id));
                        throw $mysqlErr;
                    }

                    $created++;
                    $imported[$id] = $answers;
                } catch (PrivateFormEncryptedException $e) {
                    throw $e;
                } catch (\Exception $e) {
                    $skipped++;
                    $errors[] = ['row' => $rowIndex + 1, 'errors' => [$e->getMessage()]];
                }
            }

            $db->commit();
            usort($errors, static fn (array $a, array $b): int => $a['row'] <=> $b['row']);
            // Keep the denormalized forms.response_count current after a bulk import
            // (the per-row insert path above bypasses createResponse's own sync).
            if ($created > 0) {
                $this->syncResponseCount($formId);
            }
        } catch (\Exception $e) {
            if ($db !== null && $db->inTransaction()) {
                $db->rollBack();
            }
            // Clean up orphaned MySQL rows from successful inserts before the failure
            if (!empty($mysqlInsertedIds)) {
                try {
                    $placeholders = implode(',', array_fill(0, count($mysqlInsertedIds), '?'));
                    $cleanupStmt = $this->mysql->prepare(
                        "DELETE FROM response_metadata WHERE id IN ($placeholders)"
                    );
                    $cleanupStmt->execute($mysqlInsertedIds);
                } catch (\Exception $cleanupErr) {
                    // Log but don't mask the original error
                    $this->logger->warning('Failed to clean up MySQL rows after import rollback', [
                        'formId' => $formId,
                        'orphanedIds' => count($mysqlInsertedIds),
                        'error' => $cleanupErr->getMessage(),
                    ]);
                }
            }
            if ($e instanceof PrivateFormEncryptedException) {
                throw $e;
            }
            $this->logger->error('Import failed', [
                'formId' => $formId,
                'error' => $e->getMessage(),
            ]);
            throw new \RuntimeException('Import failed. Please check your file format and try again.');
        }
        $this->syncImportedLinks($formId, $fields, $imported);

        return [
            'created' => $created,
            'skipped' => $skipped,
            'total' => $total,
            'errors' => $errors,
        ];
    }

    /**
     * The links the rows of a CSV file make to other records, once all of them are stored: a row
     * can name another of the same form.
     *
     * @param array<array-key, array<string, mixed>> $imported answers by record id
     */
    private function syncImportedLinks(string $formId, array $fields, array $imported): void
    {
        if (!in_array('linked_record', array_column($fields, 'type'), true)) {
            return;
        }
        foreach ($imported as $id => $answers) {
            $this->syncResponseLinks($formId, (string) $id, $fields, $answers);
        }
    }

    /**
     * Structured JSON batch import for database migrations and bulk row uploads.
     *
     * Unlike importResponses() (CSV-only), this returns each created responseId keyed
     * by index / clientKey so callers can remap legacy primary keys into linked_record
     * references across tables, calls syncResponseLinks() so inverse links stay in sync,
     * and supports forms bound to a Unified SQLite / Native SoftN table.
     *
     * Runs with no per-row webhooks, emails, or flow triggers to avoid notification storms.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<int, array<string, mixed>> $fields
     * @param array<int, string> $deferLinkFields Linked-record field IDs deferred to a Pass-2 cyclic patch
     * @return array{created: int, failed: int, total: int, results: array<int, array<string, mixed>>}
     */
    public function batchImportResponses(
        string $formId,
        array $rows,
        array $fields,
        ?string $submittedByUserId = null,
        ?string $ipAddress = null,
        array $deferLinkFields = []
    ): array {
        $this->assertNotPrivate($formId);
        if (count($rows) === 0) {
            throw new \RuntimeException('At least one row is required');
        }
        if (count($rows) > 500) {
            throw new \RuntimeException('Maximum 500 rows allowed per batch');
        }
        if (!$this->formExists($formId)) {
            throw new \RuntimeException('Form not found');
        }

        $fieldTypeMap = [];
        $fieldLabelMap = [];
        $choiceCells = [];
        $linkedFieldIds = [];
        foreach ($fields as $field) {
            if (!isset($field['id'], $field['type'])) {
                continue;
            }
            $fid = (string) $field['id'];
            $ftype = (string) $field['type'];
            $fieldTypeMap[$fid] = $ftype;
            $fieldLabelMap[$fid] = (string) ($field['label'] ?? $fid);
            if (in_array($ftype, ['dropdown', 'multiple_choice', 'checkboxes'], true)) {
                $choiceCells[$fid] = self::choiceCellMap($field);
            }
            if ($ftype === 'linked_record') {
                $linkedFieldIds[$fid] = true;
            }
        }

        // Only allow deferring required checks on verified linked_record fields (for cyclic/self FKs).
        $deferredSet = [];
        foreach ($deferLinkFields as $df) {
            if (is_string($df) && isset($linkedFieldIds[$df])) {
                $deferredSet[$df] = true;
            }
        }
        $validationFields = $fields;
        if ($deferredSet !== []) {
            $validationFields = array_map(static function (array $f) use ($deferredSet): array {
                $fid = (string) ($f['id'] ?? '');
                if ($fid !== '' && isset($deferredSet[$fid])) {
                    $f['required'] = false;
                }
                return $f;
            }, $fields);
        }

        $allowedStatuses = ['submitted', 'reviewed', 'archived'];
        $now = date('Y-m-d H:i:s');
        $results = [];
        $ready = [];
        $failed = 0;
        $read = [];
        $clientKeys = [];

        foreach ($rows as $rowIndex => $row) {
            $clientKey = $clientKeys[$rowIndex] = isset($row['clientKey']) && (is_string($row['clientKey']) || is_int($row['clientKey']))
                ? mb_substr((string) $row['clientKey'], 0, 128)
                : null;
            $rawAnswers = $row['answers'] ?? null;
            if (!is_array($rawAnswers)) {
                $failed++;
                $results[$rowIndex] = [
                    'index' => $rowIndex,
                    'clientKey' => $clientKey,
                    'error' => 'Row answers must be an object',
                ];
                continue;
            }

            // Friendly migration coercion while preserving strict validation below.
            $coerced = [];
            foreach ($rawAnswers as $fieldId => $val) {
                $fid = (string) $fieldId;
                if (!isset($fieldTypeMap[$fid])) {
                    continue;
                }
                if ($val === null || $val === '') {
                    continue;
                }
                $ftype = $fieldTypeMap[$fid];
                switch ($ftype) {
                    case 'number':
                        if (is_bool($val)) {
                            $coerced[$fid] = $val ? 1 : 0;
                        } elseif (is_string($val)) {
                            $trimmed = trim($val);
                            $coerced[$fid] = is_numeric($trimmed) ? (float) $trimmed : $val;
                        } else {
                            $coerced[$fid] = $val;
                        }
                        break;
                    case 'rating':
                    case 'scale':
                        if (is_string($val) && is_numeric(trim($val))) {
                            $coerced[$fid] = (int) round((float) trim($val));
                        } elseif (is_float($val)) {
                            $coerced[$fid] = (int) round($val);
                        } else {
                            $coerced[$fid] = $val;
                        }
                        break;
                    case 'dropdown':
                    case 'multiple_choice':
                        if (is_bool($val)) {
                            $str = $val ? 'true' : 'false';
                            $coerced[$fid] = $choiceCells[$fid][$str] ?? $choiceCells[$fid][$val ? 'Yes' : 'No'] ?? $str;
                        } elseif (is_scalar($val)) {
                            $str = trim((string) $val);
                            $coerced[$fid] = $choiceCells[$fid][$str] ?? $choiceCells[$fid][strtolower($str)] ?? $str;
                        } else {
                            $coerced[$fid] = $val;
                        }
                        break;
                    case 'checkboxes':
                        $cellMap = $choiceCells[$fid] ?? [];
                        if (is_bool($val)) {
                            if ($val) {
                                $first = $cellMap['yes'] ?? $cellMap['Yes'] ?? $cellMap['true'] ?? (count($cellMap) > 0 ? reset($cellMap) : 'yes');
                                $coerced[$fid] = [(string) $first];
                            } else {
                                $coerced[$fid] = [];
                            }
                        } elseif (is_array($val)) {
                            $mapped = [];
                            foreach ($val as $item) {
                                if (!is_scalar($item)) {
                                    continue;
                                }
                                $s = trim((string) $item);
                                if ($s === '') {
                                    continue;
                                }
                                $mapped[] = $cellMap[$s] ?? $cellMap[strtolower($s)] ?? $s;
                            }
                            $coerced[$fid] = array_values(array_unique($mapped));
                        } elseif (is_scalar($val)) {
                            $str = strtolower(trim((string) $val));
                            if (in_array($str, ['1', 'true', 't', 'yes', 'y', 'on'], true) && count($cellMap) <= 2) {
                                $first = $cellMap['yes'] ?? $cellMap['Yes'] ?? $cellMap['true'] ?? (count($cellMap) > 0 ? reset($cellMap) : 'yes');
                                $coerced[$fid] = [(string) $first];
                            } elseif (in_array($str, ['0', 'false', 'f', 'no', 'n', 'off'], true) && count($cellMap) <= 2) {
                                $coerced[$fid] = [];
                            } else {
                                $coerced[$fid] = self::choicesInCell((string) $val, $cellMap);
                            }
                        }
                        break;
                    case 'short_text':
                    case 'long_text':
                    case 'email':
                    case 'phone':
                    case 'url':
                    case 'date':
                    case 'time':
                    case 'datetime':
                        if (is_bool($val)) {
                            $coerced[$fid] = $val ? 'true' : 'false';
                        } elseif (is_array($val)) {
                            $encoded = json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                            $coerced[$fid] = $encoded !== false ? $encoded : '';
                        } else {
                            $coerced[$fid] = (string) $val;
                        }
                        break;
                    case 'file_upload':
                        // Raw file bytes are not migrated inline.
                        break;
                    default:
                        $coerced[$fid] = $val;
                        break;
                }
            }

            $problems = self::answerShapeProblems($coerced);
            if ($problems !== []) {
                $failed++;
                $results[$rowIndex] = [
                    'index' => $rowIndex,
                    'clientKey' => $clientKey,
                    'error' => 'Row payload exceeds nesting or value limits',
                ];
                continue;
            }

            $read[$rowIndex] = $this->sanitizeSubmittedAnswers($fields, $coerced);
        }

        // As a submission's are, before its rules are looked at: they can depend on them.
        foreach ($this->applyCalculatedFieldsToRows($fields, $read) as $rowIndex => $answers) {
            $row = $rows[$rowIndex];
            $clientKey = $clientKeys[$rowIndex];
            $validationErrors = $this->validateSubmittedAnswers($validationFields, $answers);
            if ($validationErrors !== []) {
                $parts = [];
                foreach ($validationErrors as $errFieldId => $msg) {
                    $parts[] = "Field '" . ($fieldLabelMap[$errFieldId] ?? $errFieldId) . "': {$msg}";
                }
                $failed++;
                $results[$rowIndex] = [
                    'index' => $rowIndex,
                    'clientKey' => $clientKey,
                    'error' => implode('; ', $parts),
                ];
                continue;
            }
            $answers = $this->normalizeAnswers($fields, $answers, $formId);

            $answersJson = json_encode($answers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($answersJson === false || strlen($answersJson) > 2_000_000) {
                $failed++;
                $results[$rowIndex] = [
                    'index' => $rowIndex,
                    'clientKey' => $clientKey,
                    'error' => 'Row could not be encoded or exceeds 2 MB limit',
                ];
                continue;
            }

            // The status the row carries, if any: a form's own store gives a row with none
            // 'submitted', and a form kept in an app's table writes none (below).
            $carried = isset($row['status']) && is_string($row['status']) && in_array($row['status'], $allowedStatuses, true)
                ? $row['status']
                : null;
            $status = $carried ?? 'submitted';
            $submittedAt = $now;
            if (isset($row['submittedAt']) && is_string($row['submittedAt']) && trim($row['submittedAt']) !== '') {
                $ts = strtotime(trim($row['submittedAt']));
                if ($ts !== false) {
                    $submittedAt = gmdate('Y-m-d H:i:s', $ts);
                }
            }

            $ready[] = [
                'index' => $rowIndex,
                'clientKey' => $clientKey,
                'answers' => $answers,
                'answersJson' => $answersJson,
                'status' => $status,
                'carriedStatus' => $carried,
                'submittedAt' => $submittedAt,
            ];
        }

        $created = 0;
        $linkQueue = [];

        // Unified SQLite / Native SoftN table binding path.
        if ($this->nativeTableBridge !== null && ($binding = $this->nativeTableBridge->resolveBinding($formId)) !== null) {
            foreach ($ready as $item) {
                try {
                    $record = [
                        'answers' => $item['answers'],
                        'submittedAt' => $item['submittedAt'],
                        'metadata' => [
                            'source' => 'database_import',
                            'importedAt' => $now,
                            'submittedByUserId' => $submittedByUserId,
                        ],
                    ];
                    // A status only where the row carries one. The table's status column is its
                    // own, and with none carried it keeps the value imported for it, or its default.
                    if ($item['carriedStatus'] !== null) {
                        $record['status'] = $item['carriedStatus'];
                    }                    $createdRow = $this->nativeTableBridge->createResponse($binding, $record);
                    $newId = (string) ($createdRow['id'] ?? '');
                    if ($newId !== '') {
                        $created++;
                        $results[$item['index']] = [
                            'index' => $item['index'],
                            'clientKey' => $item['clientKey'],
                            'responseId' => $newId,
                        ];
                        if ($linkedFieldIds !== []) {
                            $linkQueue[] = [$newId, $item['answers']];
                        }
                    } else {
                        $failed++;
                        $results[$item['index']] = [
                            'index' => $item['index'],
                            'clientKey' => $item['clientKey'],
                            'error' => 'Native table insert did not return a record ID',
                        ];
                    }
                } catch (\Throwable $e) {
                    $failed++;
                    $results[$item['index']] = [
                        'index' => $item['index'],
                        'clientKey' => $item['clientKey'],
                        'error' => $e->getMessage(),
                    ];
                }
            }

            foreach ($linkQueue as [$newId, $ans]) {
                $this->syncResponseLinks($formId, $newId, $fields, $ans);
            }
            if ($created > 0) {
                $this->syncResponseCount($formId);
            }
            ksort($results);
            return [
                'created' => $created,
                'failed' => $failed,
                'total' => count($rows),
                'results' => array_values($results),
            ];
        }

        if ($ready === []) {
            ksort($results);
            return [
                'created' => 0,
                'failed' => $failed,
                'total' => count($rows),
                'results' => array_values($results),
            ];
        }

        $db = $this->sqlite->getFormDatabase($formId);
        $this->sqlite->migrateFormDatabase($db);
        $mysqlInsertedIds = [];

        try {
            $db->beginTransaction();
            $sqliteStmt = $db->prepare("
                INSERT INTO responses (id, answers, metadata, status, submitted_at, updated_at)
                VALUES (:id, :answers, :metadata, :status, :submitted_at, :updated_at)
            ");
            $mysqlStmt = $this->mysql->prepare("
                INSERT INTO response_metadata (id, form_id, status, submitted_at)
                SELECT :id, :form_id, :status, :submitted_at
                FROM DUAL
                WHERE NOT EXISTS (SELECT 1 FROM form_encryption WHERE form_id = :fe_form_id)
            ");

            foreach ($ready as $item) {
                try {
                    $id = $this->generateUuid();
                    $meta = [
                        'source' => 'database_import',
                        'importedAt' => $now,
                    ];
                    if ($submittedByUserId !== null && $submittedByUserId !== '') {
                        $meta['submittedByUserId'] = $submittedByUserId;
                    }
                    if ($ipAddress !== null && $ipAddress !== '') {
                        $meta['ipAddress'] = $ipAddress;
                    }

                    $sqliteStmt->execute([
                        'id' => $id,
                        'answers' => $item['answersJson'],
                        'metadata' => json_encode($meta),
                        'status' => $item['status'],
                        'submitted_at' => $item['submittedAt'],
                        'updated_at' => $now,
                    ]);

                    try {
                        $mysqlStmt->execute([
                            'id' => $id,
                            'form_id' => $formId,
                            'status' => $item['status'],
                            'submitted_at' => $item['submittedAt'],
                            'fe_form_id' => $formId,
                        ]);
                        if ($mysqlStmt->rowCount() === 0) {
                            $db->exec('DELETE FROM responses WHERE id = ' . $db->quote($id));
                            $this->formEncryption ??= new FormEncryptionService($this->mysql, $this->sqlite);
                            if ($this->formEncryption->encryptionState($formId) === 'enabling') {
                                throw new EncryptionEnablingException();
                            }
                            throw new PrivateFormEncryptedException();
                        }
                        $mysqlInsertedIds[] = $id;
                    } catch (\Throwable $mysqlErr) {
                        $db->exec('DELETE FROM responses WHERE id = ' . $db->quote($id));
                        throw $mysqlErr;
                    }

                    $created++;
                    $results[$item['index']] = [
                        'index' => $item['index'],
                        'clientKey' => $item['clientKey'],
                        'responseId' => $id,
                    ];
                    if ($linkedFieldIds !== []) {
                        $linkQueue[] = [$id, $item['answers']];
                    }
                } catch (PrivateFormEncryptedException $e) {
                    throw $e;
                } catch (\Throwable $e) {
                    $failed++;
                    $results[$item['index']] = [
                        'index' => $item['index'],
                        'clientKey' => $item['clientKey'],
                        'error' => $e->getMessage(),
                    ];
                }
            }

            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ($mysqlInsertedIds !== []) {
                try {
                    $placeholders = implode(',', array_fill(0, count($mysqlInsertedIds), '?'));
                    $cleanupStmt = $this->mysql->prepare("DELETE FROM response_metadata WHERE id IN ($placeholders)");
                    $cleanupStmt->execute($mysqlInsertedIds);
                } catch (\Throwable $cleanupErr) {
                    $this->logger->warning('Failed to clean up MySQL rows after batch import rollback', [
                        'formId' => $formId,
                        'orphanedIds' => count($mysqlInsertedIds),
                        'error' => $cleanupErr->getMessage(),
                    ]);
                }
            }
            if ($e instanceof PrivateFormEncryptedException) {
                throw $e;
            }
            $this->logger->error('Batch import failed', ['formId' => $formId, 'error' => $e->getMessage()]);
            throw new \RuntimeException('Batch import failed. Please try again.');
        }

        foreach ($linkQueue as [$newId, $ans]) {
            $this->syncResponseLinks($formId, $newId, $fields, $ans);
        }
        if ($created > 0) {
            $this->syncResponseCount($formId);
        }

        ksort($results);
        return [
            'created' => $created,
            'failed' => $failed,
            'total' => count($rows),
            'results' => array_values($results),
        ];
    }

    /**
     * Pass-2 batch patch for linked_record fields (self-referencing or circular FKs).
     * Only touches verified linked_record fields on the target form and refreshes response_links.
     *
     * @param array<int, array<string, mixed>> $updates
     * @param array<int, array<string, mixed>> $fields
     * @return array{updated: int, failed: int, total: int, errors: array<int, array{responseId: string, error: string}>}
     */
    public function batchPatchResponseLinks(string $formId, array $updates, array $fields): array
    {
        $this->assertNotPrivate($formId);
        if (count($updates) === 0) {
            throw new \RuntimeException('At least one link update is required');
        }
        if (count($updates) > 500) {
            throw new \RuntimeException('Maximum 500 link updates allowed per batch');
        }
        if (!$this->formExists($formId)) {
            throw new \RuntimeException('Form not found');
        }

        $linkedFieldsById = [];
        foreach ($fields as $field) {
            if (($field['type'] ?? '') === 'linked_record' && isset($field['id'])) {
                $linkedFieldsById[(string) $field['id']] = $field;
            }
        }
        if ($linkedFieldsById === []) {
            throw new \RuntimeException('This form has no linked_record fields');
        }

        $updated = 0;
        $failed = 0;
        $errors = [];
        $now = date('Y-m-d H:i:s');
        $binding = $this->nativeTableBridge?->resolveBinding($formId);

        if ($binding !== null && $this->nativeTableBridge !== null) {
            foreach ($updates as $item) {
                $responseId = isset($item['responseId']) && is_string($item['responseId']) ? trim($item['responseId']) : '';
                $links = $item['links'] ?? null;
                if ($responseId === '' || !is_array($links)) {
                    $failed++;
                    $errors[] = ['responseId' => $responseId, 'error' => 'Invalid responseId or links payload'];
                    continue;
                }
                $validated = $this->validateLinkPatch($links, $linkedFieldsById);
                if (isset($validated['error'])) {
                    $failed++;
                    $errors[] = ['responseId' => $responseId, 'error' => $validated['error']];
                    continue;
                }
                $existing = $this->nativeTableBridge->getResponse($binding, $responseId);
                if ($existing === null) {
                    $failed++;
                    $errors[] = ['responseId' => $responseId, 'error' => 'Record not found'];
                    continue;
                }
                $merged = array_merge(is_array($existing['answers'] ?? null) ? $existing['answers'] : [], $validated['links']);
                $res = $this->nativeTableBridge->updateResponse($binding, $responseId, ['answers' => $merged]);
                if ($res === null) {
                    $failed++;
                    $errors[] = ['responseId' => $responseId, 'error' => 'Could not update record'];
                    continue;
                }
                $this->syncResponseLinks($formId, $responseId, $fields, $merged);
                $updated++;
            }
            return ['updated' => $updated, 'failed' => $failed, 'total' => count($updates), 'errors' => $errors];
        }

        if (!$this->sqlite->formDatabaseExists($formId)) {
            throw new \RuntimeException('Form has no records yet');
        }
        $db = $this->sqlite->getFormDatabase($formId);
        $this->sqlite->migrateFormDatabase($db);
        $linkQueue = [];

        $selectStmt = $db->prepare('SELECT answers FROM responses WHERE id = :id');
        $updateStmt = $db->prepare('UPDATE responses SET answers = :answers, updated_at = :updated_at WHERE id = :id');

        $db->beginTransaction();
        try {
            foreach ($updates as $item) {
                $responseId = isset($item['responseId']) && is_string($item['responseId']) ? trim($item['responseId']) : '';
                $links = $item['links'] ?? null;
                if ($responseId === '' || !is_array($links)) {
                    $failed++;
                    $errors[] = ['responseId' => $responseId, 'error' => 'Invalid responseId or links payload'];
                    continue;
                }
                $validated = $this->validateLinkPatch($links, $linkedFieldsById);
                if (isset($validated['error'])) {
                    $failed++;
                    $errors[] = ['responseId' => $responseId, 'error' => $validated['error']];
                    continue;
                }
                $selectStmt->execute(['id' => $responseId]);
                $raw = $selectStmt->fetchColumn();
                if ($raw === false) {
                    $failed++;
                    $errors[] = ['responseId' => $responseId, 'error' => 'Record not found'];
                    continue;
                }
                $current = is_string($raw) ? json_decode($raw, true) : [];
                if (!is_array($current)) {
                    $current = [];
                }
                $merged = array_merge($current, $validated['links']);
                $encoded = json_encode($merged, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($encoded === false) {
                    $failed++;
                    $errors[] = ['responseId' => $responseId, 'error' => 'Failed to encode updated answers'];
                    continue;
                }
                $updateStmt->execute([
                    'answers' => $encoded,
                    'updated_at' => $now,
                    'id' => $responseId,
                ]);
                $linkQueue[] = [$responseId, $merged];
                $updated++;
            }
            $this->assertNotPrivate($formId);
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ($e instanceof PrivateFormEncryptedException) {
                throw $e;
            }
            $this->logger->error('Batch link patch failed', ['formId' => $formId, 'error' => $e->getMessage()]);
            throw new \RuntimeException('Batch link patch failed.');
        }

        foreach ($linkQueue as [$rid, $merged]) {
            $this->syncResponseLinks($formId, $rid, $fields, $merged);
        }

        return [
            'updated' => $updated,
            'failed' => $failed,
            'total' => count($updates),
            'errors' => $errors,
        ];
    }

    /**
     * Validate a map of linked_record field updates against the form's linked_record definitions.
     *
     * @param array<string, mixed> $links
     * @param array<string, array<string, mixed>> $linkedFieldsById
     * @return array{links?: array<string, mixed>, error?: string}
     */
    private function validateLinkPatch(array $links, array $linkedFieldsById): array
    {
        $clean = [];
        foreach ($links as $fieldId => $value) {
            $fid = (string) $fieldId;
            if (!isset($linkedFieldsById[$fid])) {
                return ['error' => "Field '{$fid}' is not a linked_record field on this form"];
            }
            if ($value === null || $value === '') {
                $clean[$fid] = null;
                continue;
            }
            $value = is_int($value) ? (string) $value : $value;
            $allowMultiple = !empty($linkedFieldsById[$fid]['properties']['allowMultiple']);
            if (is_array($value)) {
                if (!$allowMultiple && count($value) > 1) {
                    return ['error' => "Field '{$fid}' accepts a single linked record"];
                }
                if (count($value) > 200) {
                    return ['error' => "Field '{$fid}' exceeds 200 linked records"];
                }
                $refs = [];
                foreach ($value as $ref) {
                    $ref = is_int($ref) ? (string) $ref : $ref;
                    if (!is_string($ref) || $ref === '' || strlen($ref) > 64 || !preg_match('/^[A-Za-z0-9_-]+$/', $ref)) {
                        return ['error' => "Invalid linked record reference in '{$fid}'"];
                    }
                    $refs[] = $ref;
                }
                $clean[$fid] = $allowMultiple ? $refs : ($refs[0] ?? null);
            } elseif (is_string($value)) {
                if (strlen($value) > 64 || !preg_match('/^[A-Za-z0-9_-]+$/', $value)) {
                    return ['error' => "Invalid linked record reference in '{$fid}'"];
                }
                $clean[$fid] = $allowMultiple ? [$value] : $value;
            } else {
                return ['error' => "Invalid linked record value in '{$fid}'"];
            }
        }
        return ['links' => $clean];
    }

    /**
     * Account-backup restore: insert fully-formed response rows into a form's
     * stores with ids/timestamps/status/metadata/computed/tags PRESERVED, and
     * with NO side effects — no onSubmit script, webhooks, flow enqueue,
     * analytics, retention purge, or file commit (createResponse must never be
     * used for restores; it fires all of those and regenerates ids).
     *
     * The caller (AccountBackupService) has already remapped linked_record
     * answers and rewritten file urls for the NEW form id, and compensates by
     * deleting the whole form on failure — so this throws loudly rather than
     * skipping rows. The MySQL response_metadata mirror stays strict (per-row
     * compensating delete; bulk cleanup on rollback) so the Doctor's dual-store
     * countDrift check holds after a restore.
     *
     * @param array<int, array{
     *   id: string, answers: array, metadata: array, status: string,
     *   submittedAt: string, updatedAt: string,
     *   computed?: array<int, array{name: string, rawValue: string, createdAt?: ?string}>,
     *   tags?: array<int, array{tag: string, createdAt?: ?string}>
     * }> $rows chunked by the caller (<= 1000 per call)
     * @return int rows created
     */
    public function restoreResponses(string $formId, array $rows): int
    {
        if (count($rows) > 1000) {
            throw new \RuntimeException('Maximum 1000 rows allowed per restore chunk');
        }
        if (!$this->formExists($formId)) {
            throw new \RuntimeException('Form not found');
        }

        // The SQLite side accepts 'spam' but the MySQL response_metadata ENUM
        // does not — mirror it as 'archived' (both are closed, report-excluded
        // states) instead of failing the strict-mode insert.
        $allowedStatuses = ['draft', 'submitted', 'reviewed', 'approved', 'rejected', 'spam', 'archived'];
        $mysqlEnum = ['draft', 'submitted', 'reviewed', 'approved', 'rejected', 'archived'];
        foreach ($rows as $i => $row) {
            $status = (string) ($row['status'] ?? '');
            if (!in_array($status, $allowedStatuses, true)) {
                // A tampered/incompatible backup fails LOUDLY, never coerces silently.
                throw new \RuntimeException("Restore row {$i} has invalid status '{$status}'");
            }
            if (!is_string($row['id'] ?? null) || $row['id'] === '') {
                throw new \RuntimeException("Restore row {$i} is missing an id");
            }
        }

        $db = $this->sqlite->getFormDatabase($formId);
        $this->sqlite->migrateFormDatabase($db);

        $created = 0;
        $mysqlInsertedIds = [];

        $db->beginTransaction();
        try {
            // What was deleted before the backup isn't in it, so a copy that synced before now
            // has to be told this database can't answer for that time.
            $db->prepare("INSERT OR REPLACE INTO form_data (key, value, updated_at) VALUES ('tombstones_since', :now, datetime('now'))")
                ->execute(['now' => gmdate('Y-m-d H:i:s')]);
            $respStmt = $db->prepare("
                INSERT INTO responses (id, answers, metadata, status, submitted_at, updated_at)
                VALUES (:id, :answers, :metadata, :status, :submitted_at, :updated_at)
            ");
            $computedStmt = $db->prepare("
                INSERT OR REPLACE INTO computed (response_id, field_name, field_value, created_at)
                VALUES (:rid, :name, :value, COALESCE(:created_at, datetime('now')))
            ");
            $tagStmt = $db->prepare("
                INSERT OR IGNORE INTO tags (response_id, tag, created_at)
                VALUES (:rid, :tag, COALESCE(:created_at, datetime('now')))
            ");
            $mysqlStmt = $this->mysql->prepare("
                INSERT INTO response_metadata (id, form_id, status, submitted_at, ip_address, user_agent, completion_time)
                VALUES (:id, :form_id, :status, :submitted_at, :ip_address, :user_agent, :completion_time)
            ");

            foreach ($rows as $row) {
                $metadata = is_array($row['metadata'] ?? null) ? $row['metadata'] : [];
                $respStmt->execute([
                    'id' => $row['id'],
                    'answers' => json_encode(is_array($row['answers'] ?? null) ? $row['answers'] : []),
                    'metadata' => json_encode($metadata),
                    'status' => $row['status'],
                    'submitted_at' => $row['submittedAt'],
                    'updated_at' => $row['updatedAt'],
                ]);

                foreach ($row['computed'] ?? [] as $c) {
                    // field_value is the RAW TEXT from the source db (already
                    // json-encoded) — re-encoding would double-encode it.
                    $computedStmt->execute([
                        'rid' => $row['id'],
                        'name' => (string) $c['name'],
                        'value' => (string) $c['rawValue'],
                        'created_at' => $c['createdAt'] ?? null,
                    ]);
                }
                foreach ($row['tags'] ?? [] as $t) {
                    $tagStmt->execute([
                        'rid' => $row['id'],
                        'tag' => (string) $t['tag'],
                        'created_at' => $t['createdAt'] ?? null,
                    ]);
                }

                try {
                    $completion = $metadata['completionTime'] ?? null;
                    $mysqlStmt->execute([
                        'id' => $row['id'],
                        'form_id' => $formId,
                        'status' => in_array($row['status'], $mysqlEnum, true) ? $row['status'] : 'archived',
                        'submitted_at' => $row['submittedAt'],
                        'ip_address' => isset($metadata['ipAddress']) && is_string($metadata['ipAddress']) ? substr($metadata['ipAddress'], 0, 45) : null,
                        'user_agent' => isset($metadata['userAgent']) && is_string($metadata['userAgent']) ? $metadata['userAgent'] : null,
                        'completion_time' => is_numeric($completion) ? (int) $completion : null,
                    ]);
                    $mysqlInsertedIds[] = $row['id'];
                } catch (\Exception $mysqlErr) {
                    // Keep the stores in sync: drop this row's SQLite side, then fail the chunk.
                    $db->exec("DELETE FROM responses WHERE id = " . $db->quote($row['id']));
                    throw $mysqlErr;
                }

                $created++;
            }

            $db->commit();
            if ($created > 0) {
                $this->syncResponseCount($formId);
            }
        } catch (\Exception $e) {
            $db->rollBack();
            if (!empty($mysqlInsertedIds)) {
                try {
                    $placeholders = implode(',', array_fill(0, count($mysqlInsertedIds), '?'));
                    $this->mysql->prepare("DELETE FROM response_metadata WHERE id IN ($placeholders)")
                        ->execute($mysqlInsertedIds);
                } catch (\Exception $cleanupErr) {
                    $this->logger->warning('Failed to clean up MySQL rows after restore rollback', [
                        'formId' => $formId,
                        'orphanedIds' => count($mysqlInsertedIds),
                        'error' => $cleanupErr->getMessage(),
                    ]);
                }
            }
            throw $e instanceof \RuntimeException
                ? $e
                : new \RuntimeException('Restore failed: ' . $e->getMessage(), 0, $e);
        }

        return $created;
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
