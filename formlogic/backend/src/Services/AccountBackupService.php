<?php

declare(strict_types=1);

namespace FormLogic\Services;

use FormLogic\Database\MySQLConnection;
use FormLogic\Database\SQLiteConnection;
use FormLogic\Database\SqliteSnapshot;
use FormLogic\Database\SqliteSnapshotException;
use FormLogic\Helpers\CustomLogicSanitizer;
use FormLogic\Support\DataEncryption;
use FormLogic\Support\DataEncryptionException;
use PDO;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Account backup / export / import (Settings → Backup & restore) + the admin
 * structure-only backup manifest.
 *
 * EXPORT: one zip per account — apps/forms/flows structure (backup.json, all
 * REAL ids), a consistent snapshot of every per-form SQLite database
 * (data/forms/<oldFormId>.sqlite — ONE online-backup/VACUUM INTO read
 * transaction per file via SqliteSnapshot, never checkpoint-and-copy; audit
 * FL-01), the uploaded files (files/<oldFormId>/<storedFilename>) and, since
 * format 2 (audit FL-02), every hosted native SoftN app: its source + media
 * (native/<appId>/project.json), a consistent snapshot of its private database
 * (native/<appId>/application.sqlite) and — ONLY in privileged recovery
 * archives such as the scheduled site backup and recycle-bin captures, never
 * in the user's Settings download — its host key material
 * (native/<appId>/host-config.json). manifest.json indexes every other entry
 * with a sha256 and records each snapshot's provenance separately from the
 * checksum; unlisted entries are rejected on import.
 *
 * CONSISTENCY BOUNDARY: each SQLite file is one point-in-time snapshot. The
 * structure document (MySQL) and the many SQLite files are captured one after
 * another; the archive is NOT one global transaction across all of them.
 * Unsigned v1 by design: a backup only re-enters the importer's OWN account,
 * and the HS256 signing key wouldn't verify on a fresh server — which is the
 * disaster-recovery case this exists for.
 *
 * IMPORT (all-or-nothing): validates the archive, restores the structure in
 * ONE MySQL transaction as NEW resources (never overwrites — a re-import
 * creates copies), then injects the records with a backup-wide id remap
 * (new form ids everywhere; new response ids with linked_record answers
 * remapped through them), keeping every MySQL mirror consistent
 * (response_metadata via ResponseService::restoreResponses, response_links
 * via a post-pass, forms.response_count synced) so the Doctor's dual-store
 * checks stay clean. Any data-phase failure compensates by deleting every
 * created resource.
 *
 * ADMIN MANIFEST: structure + sqlite file PATHS (relative/absolute, sizes)
 * per form — never record contents. Admins have server access, so the path
 * list is what lets them match data up manually.
 */
final class AccountBackupService
{
    public const FORMAT_VERSION = 2;
    /** Older archives (no native app payloads) remain importable; compatibility is explicit, not guessed. */
    public const SUPPORTED_FORMAT_VERSIONS = [1, 2];
    public const KIND = 'formlogic.accountBackup';

    /** Uploaded-file basenames inside the zip: uuid-ish stem + short extension. */
    /** Flow storage carried in backup.json, which restores only up to 64 MiB. */
    private const FLOW_KV_BYTES = 32 * 1024 * 1024;

    private const SAFE_UPLOAD_NAME = '/^[A-Za-z0-9\-]+(\.[A-Za-z0-9]{1,16})?$/';

    private PDO $pdo;
    private LoggerInterface $logger;
    private array $config;
    private SqliteSnapshot $snapshots;
    private NativeAppService $native;
    private NativeTableRecords $tableRecords;

    public function __construct(
        private MySQLConnection $mysql,
        private SQLiteConnection $sqlite,
        private FormService $formService,
        private AppService $appService,
        private AppUserService $appUserService,
        private FlowService $flowService,
        private ResponseService $responseService,
        array $backupConfig,
        private string $formsPath,
        private string $uploadsPath,
        private ?PlanService $planService = null,
        ?LoggerInterface $logger = null,
        ?SqliteSnapshot $snapshotter = null,
        ?NativeAppService $native = null,
        private ?string $hostedPath = null,
    ) {
        $this->pdo = $mysql->getConnection();
        $this->logger = $logger ?? new NullLogger();
        $this->snapshots = $snapshotter ?? new SqliteSnapshot();
        $this->native = $native ?? new NativeAppService();
        $this->tableRecords = new NativeTableRecords($this->pdo, $sqlite, $this->native);
        $this->config = $backupConfig + [
            'maxZipSize' => 200 * 1024 * 1024,
            'maxEntryBytes' => 256 * 1024 * 1024,
            'maxTotalUncompressed' => 1024 * 1024 * 1024,
            'maxResponsesPerForm' => 200000,
            'maxForms' => 500,
            'maxApps' => 100,
            'maxFlows' => 200,
            'maxBindings' => 400,
        ];
    }

    /** The records of forms kept in an app's database, as these backups read them. */
    public function tableRecords(): NativeTableRecords
    {
        return $this->tableRecords;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Admin manifest (structure + paths, NEVER record data)
    // ─────────────────────────────────────────────────────────────────────────

    /** @return array|null null when the user doesn't exist */
    public function adminBackupManifest(string $targetUserId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, email, name, plan, created_at FROM users WHERE id = :id');
        $stmt->execute(['id' => $targetUserId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            return null;
        }

        $forms = [];
        $formsStmt = $this->pdo->prepare("
            SELECT f.id, f.title, f.status, f.created_at, f.updated_at, f.response_count,
                   (SELECT GROUP_CONCAT(a.name SEPARATOR ', ')
                      FROM app_forms af JOIN apps a ON a.id = af.app_id
                     WHERE af.form_id = f.id) AS app_names
            FROM forms f WHERE f.user_id = :id ORDER BY f.created_at ASC
        ");
        $formsStmt->execute(['id' => $targetUserId]);
        foreach ($formsStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            // Full structure (fields live in the per-form SQLite) — structure is
            // admin-visible; record contents never are.
            $full = $this->formService->getForm((string) $row['id']);

            $dbPath = $this->sqlite->getFormDbPath((string) $row['id']);
            $walPath = $dbPath . '-wal';
            $uploadsDir = $this->uploadsPath . '/' . $this->sanitizeId((string) $row['id']);
            [$fileCount, $totalBytes] = $this->uploadDirStats($uploadsDir);

            $forms[] = [
                'id' => $row['id'],
                'title' => $row['title'],
                'status' => $row['status'],
                'createdAt' => $row['created_at'],
                'updatedAt' => $row['updated_at'],
                'responseCount' => $row['response_count'] !== null ? (int) $row['response_count'] : null,
                'apps' => $row['app_names'],
                'fields' => $full['fields'] ?? [],
                'settings' => $full['settings'] ?? [],
                'sqlite' => [
                    'relativePath' => 'storage/forms/' . basename($dbPath),
                    'absolutePath' => (realpath($dbPath) ?: $dbPath),
                    'exists' => is_file($dbPath),
                    'sizeBytes' => is_file($dbPath) ? (int) filesize($dbPath) : 0,
                    'walExists' => is_file($walPath),
                    'walSizeBytes' => is_file($walPath) ? (int) filesize($walPath) : 0,
                ],
                'uploads' => [
                    'relativePath' => 'storage/uploads/' . $this->sanitizeId((string) $row['id']),
                    'exists' => is_dir($uploadsDir),
                    'fileCount' => $fileCount,
                    'totalBytes' => $totalBytes,
                ],
            ];
        }

        $apps = $this->pdo->prepare("
            SELECT a.id, a.name, a.slug, a.status, a.created_at,
                   (SELECT COUNT(*) FROM app_forms af WHERE af.app_id = a.id) AS form_count,
                   (SELECT COUNT(*) FROM flow_definitions fd WHERE fd.app_id = a.id) AS flow_count,
                   (SELECT COUNT(*) FROM app_users au WHERE au.app_id = a.id) AS member_count
            FROM apps a WHERE a.owner_id = :id ORDER BY a.created_at ASC
        ");
        $apps->execute(['id' => $targetUserId]);

        $flows = $this->pdo->prepare("
            SELECT fd.id, fd.app_id, fd.name, fd.slug, fd.enabled, fd.version, a.name AS app_name
            FROM flow_definitions fd LEFT JOIN apps a ON a.id = fd.app_id
            WHERE fd.owner_user_id = :id ORDER BY fd.created_at ASC
        ");
        $flows->execute(['id' => $targetUserId]);

        return [
            'kind' => 'formlogic.adminBackupManifest',
            'formatVersion' => 1,
            'generatedAt' => date('c'),
            'user' => [
                'id' => $user['id'],
                'email' => $user['email'],
                'name' => $user['name'],
                'plan' => $user['plan'],
                'createdAt' => $user['created_at'],
            ],
            'forms' => $forms,
            'apps' => array_map(static fn (array $a) => [
                'id' => $a['id'], 'name' => $a['name'], 'slug' => $a['slug'], 'status' => $a['status'],
                'createdAt' => $a['created_at'],
                'formCount' => (int) $a['form_count'], 'flowCount' => (int) $a['flow_count'],
                'memberCount' => (int) $a['member_count'],
            ], $apps->fetchAll(PDO::FETCH_ASSOC)),
            'flows' => array_map(static fn (array $f) => [
                'id' => $f['id'], 'appId' => $f['app_id'], 'appName' => $f['app_name'],
                'name' => $f['name'], 'slug' => $f['slug'],
                'enabled' => (bool) $f['enabled'], 'version' => (int) $f['version'],
            ], $flows->fetchAll(PDO::FETCH_ASSOC)),
            'note' => 'Structure and file paths only. Record data (SQLite contents, answers, uploaded files) is never included.',
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Export
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Build the full account backup. Returns the path to a temp zip the caller
     * streams (or moves) then unlinks.
     *
     * @param array{includeFiles?: bool, includeHostSecrets?: bool} $options
     *        includeFiles=false skips the uploaded-files tree (the scheduled
     *        nightly job's size lever). includeHostSecrets=true adds native app
     *        host key material — ONLY for archives that stay under operator
     *        control (scheduled site backups); never for a user download.
     */
    public function exportAccount(string $userId, array $options = []): string
    {
        return $this->buildZip(
            $this->buildStructure($userId),
            (bool) ($options['includeFiles'] ?? true),
            (bool) ($options['includeHostSecrets'] ?? false),
            true
        );
    }

    /**
     * Scoped snapshot of ONE form/app/flow in the account-backup format — the
     * recycle bin's capture. Same manifest envelope (kind formlogic.accountBackup),
     * so readManifest/validateStructure — and even a manual Settings import, which
     * restores it as a copy — work on it verbatim.
     *
     * - form: the form block + its workspace flow bindings + records db + files,
     *   plus trash.appMemberships — app_forms rows FK-cascade with the form, so a
     *   true undelete must re-attach the form to its surviving apps.
     * - app: the app block (incl. slug — public /app/{slug} URLs survive an
     *   undelete) + its flows + app bindings, all of which cascade-die with the
     *   app. Member FORMS survive an app delete; the block's memberships
     *   reference the surviving form ids.
     * - flow: the flow + its bindings (app or workspace scope).
     *
     * Deliberate gaps (mirrors the account backup's honesty list): webhooks,
     * form version history, and — for a form — role permissions referencing it
     * inside SURVIVING apps (those grants cascade-deleted and aren't captured).
     */
    public function exportScoped(string $userId, string $kind, string $id): string
    {
        $structure = [
            'user' => $this->userBlock($userId),
            'forms' => [],
            'apps' => [],
            'flows' => [],
            'appBindings' => [],
            'formBindings' => [],
            'excluded' => [
                'webhooks (signing secrets)', 'app members and invitations', 'custom domains',
                'API keys and MCP tokens', 'form version history', 'script logs', 'pack installation records',
                'role permissions referencing this resource inside surviving apps',
            ],
            'trash' => ['kind' => $kind, 'originalId' => $id],
        ];

        switch ($kind) {
            case 'form':
                $ownerStmt = $this->pdo->prepare('SELECT user_id FROM forms WHERE id = :id');
                $ownerStmt->execute(['id' => $id]);
                if ($ownerStmt->fetchColumn() !== $userId) {
                    throw new \RuntimeException('Form not found');
                }
                $form = $this->formService->getForm($id);
                if (!$form) {
                    throw new \RuntimeException('Form not found');
                }
                $structure['forms'][] = $this->buildFormBlock($form);
                // E2EE: a private form's trash snapshot must carry its key material
                // (ciphertext/public only) so an undelete restores a DECRYPTABLE form.
                $structure['encryption'] = $this->encryptionBlock($userId, [$id]);
                foreach ($this->flowService->listFormBindings($userId, $id) as $b) {
                    $structure['formBindings'][] = $this->serializeBinding($b);
                }
                $memberships = [];
                $mStmt = $this->pdo->prepare('SELECT app_id, display_name, sort_order, is_visible, settings FROM app_forms WHERE form_id = :f ORDER BY app_id ASC');
                $mStmt->execute(['f' => $id]);
                foreach ($mStmt->fetchAll(PDO::FETCH_ASSOC) as $m) {
                    $memberships[] = [
                        'appId' => $m['app_id'],
                        'displayName' => $m['display_name'],
                        'sortOrder' => (int) $m['sort_order'],
                        'isVisible' => (bool) $m['is_visible'],
                        'settings' => is_array($decoded = json_decode((string) ($m['settings'] ?? '{}'), true)) ? $decoded : [],
                    ];
                }
                $structure['trash']['appMemberships'] = $memberships;
                break;

            case 'app':
                $ownerStmt = $this->pdo->prepare('SELECT owner_id FROM apps WHERE id = :id');
                $ownerStmt->execute(['id' => $id]);
                if ($ownerStmt->fetchColumn() !== $userId) {
                    throw new \RuntimeException('App not found');
                }
                $app = $this->appService->getApp($id);
                if (!$app) {
                    throw new \RuntimeException('App not found');
                }
                $structure['apps'][] = $this->buildAppBlock($app, $this->describeNative($id));
                foreach ($this->flowService->listFlows($id) as $flow) {
                    $structure['flows'][] = $this->serializeFlow($flow);
                }
                foreach ($this->flowService->listBindings($id) as $b) {
                    $structure['appBindings'][] = $this->serializeBinding($b);
                }
                // The forms that keep their records in its database get them back when it is
                // deleted (AppService::deleteApp), and go back to it with the app.
                $structure['trash']['tableForms'] = $this->tableRecords->formsKeptBy($id);
                break;

            case 'flow':
                $flowStmt = $this->pdo->prepare('SELECT app_id FROM flow_definitions WHERE id = :id AND owner_user_id = :o');
                $flowStmt->execute(['id' => $id, 'o' => $userId]);
                $flowRow = $flowStmt->fetch(PDO::FETCH_ASSOC);
                if ($flowRow === false) {
                    throw new \RuntimeException('Flow not found');
                }
                $flow = $flowRow['app_id'] !== null
                    ? $this->flowService->getFlow((string) $flowRow['app_id'], $id)
                    : $this->flowService->getWorkspaceFlow($userId, $id);
                if (!$flow) {
                    throw new \RuntimeException('Flow not found');
                }
                $structure['flows'][] = $this->serializeFlow($flow);
                foreach ($this->flowService->listBindingsForFlow($userId, $id) ?? [] as $b) {
                    if ($flowRow['app_id'] !== null) {
                        $structure['appBindings'][] = $this->serializeBinding($b);
                    } else {
                        $structure['formBindings'][] = $this->serializeBinding($b);
                    }
                }
                break;

            default:
                throw new \RuntimeException("Unknown snapshot kind: {$kind}");
        }

        // Recycle-bin captures never leave the server, so they carry native host
        // keys: an undelete must restore a DECRYPTABLE native app.
        return $this->buildZip($structure, true, true);
    }

    /**
     * What an owner can back up one at a time: names and dates, no contents.
     *
     * @return array{
     *   apps: list<array{id: string, name: string, updatedAt: ?string, forms: int, softn: bool}>,
     *   forms: list<array{id: string, title: string, updatedAt: ?string, inApp: bool, private: bool}>
     * }
     */
    public function sources(string $userId): array
    {
        $members = $this->pdo->prepare('SELECT af.app_id, af.form_id FROM app_forms af JOIN apps a ON a.id = af.app_id WHERE a.owner_id = ?');
        $members->execute([$userId]);
        $formsByApp = [];
        $inApp = [];
        foreach ($members->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $formsByApp[(string) $row['app_id']] = ($formsByApp[(string) $row['app_id']] ?? 0) + 1;
            $inApp[(string) $row['form_id']] = true;
        }

        $apps = [];
        $stmt = $this->pdo->prepare('SELECT id, name, updated_at FROM apps WHERE owner_id = ? ORDER BY name ASC');
        $stmt->execute([$userId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (string) $row['id'];
            $apps[] = [
                'id' => $id,
                'name' => (string) $row['name'],
                'updatedAt' => $row['updated_at'] !== null ? (string) $row['updated_at'] : null,
                'forms' => $formsByApp[$id] ?? 0,
                'softn' => $this->describeNative($id) !== null || is_file(HostedAppService::databasePath($id, $this->hostedPath)),
            ];
        }

        $encryption = new FormEncryptionService($this->pdo);
        $forms = [];
        $stmt = $this->pdo->prepare('SELECT id, title, updated_at FROM forms WHERE user_id = ? ORDER BY title ASC');
        $stmt->execute([$userId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (string) $row['id'];
            $forms[] = [
                'id' => $id,
                'title' => (string) $row['title'],
                'updatedAt' => $row['updated_at'] !== null ? (string) $row['updated_at'] : null,
                'inApp' => isset($inApp[$id]),
                'private' => $encryption->isPrivate($id),
            ];
        }
        return ['apps' => $apps, 'forms' => $forms];
    }

    /**
     * One app with its forms, flows and data, or one form with its own, as a backup that leaves
     * the server. It is an account backup with less in it, so the same restore reads it, and like
     * every download it never carries host keys.
     */
    public function exportSource(string $userId, string $kind, string $id): string
    {
        $structure = $this->buildStructure($userId);
        unset($structure['workspaceFlowKv']); // the account's, not this app's or form's
        $keepForm = static fn (array $form): bool => false;
        if ($kind === 'app') {
            $apps = array_values(array_filter($structure['apps'], static fn (array $app): bool => (string) $app['id'] === $id));
            if ($apps === []) {
                throw new \RuntimeException('App not found');
            }
            $formIds = array_map('strval', array_column($apps[0]['forms'], 'formId'));
            $keepForm = static fn (array $form): bool => in_array((string) $form['id'], $formIds, true);
            $structure['apps'] = $apps;
            $structure['flows'] = array_values(array_filter($structure['flows'], static fn (array $flow): bool => $flow['appId'] === $id));
            $structure['appBindings'] = array_values(array_filter($structure['appBindings'], static fn (array $binding): bool => $binding['appId'] === $id));
            $structure['formBindings'] = [];
        } elseif ($kind === 'form') {
            $keepForm = static fn (array $form): bool => (string) $form['id'] === $id;
            $structure['apps'] = [];
            $structure['appBindings'] = [];
            $structure['formBindings'] = array_values(array_filter($structure['formBindings'], static fn (array $binding): bool => (string) $binding['formId'] === $id));
            $slugs = array_column($structure['formBindings'], 'flow');
            $structure['flows'] = array_values(array_filter($structure['flows'], static fn (array $flow): bool => $flow['appId'] === null && in_array($flow['slug'], $slugs, true)));
        } else {
            throw new \InvalidArgumentException('Back up an app or a form');
        }
        $structure['forms'] = array_values(array_filter($structure['forms'], $keepForm));
        if ($kind === 'form' && $structure['forms'] === []) {
            throw new \RuntimeException('Form not found');
        }
        $structure['encryption'] = $this->encryptionBlock($userId, array_map(static fn (array $form): string => (string) $form['id'], $structure['forms']));
        // Strict: a backup of one app that leaves that app out is no backup.
        return $this->buildZip($structure, true, false, false);
    }

    /** A private path for a file that holds plain backup data. An old one is swept if a worker dies. */
    public function scratchFile(string $suffix): string
    {
        return $this->tmpDir() . '/scratch-' . bin2hex(random_bytes(8)) . $suffix;
    }

    /** The largest zip a restore that isn't server-held takes. */
    public function maxImportBytes(): int
    {
        return (int) $this->config['maxZipSize'];
    }

    /**
     * Zip a structure document + its record databases/files into a temp archive.
     *
     * @param bool $includeHostSecrets add native/<appId>/host-config.json (key material)
     * @param bool $leaveOutStuckApps carry on without a native app waiting on an operator, and say
     *        so. An account's backup does: one app must not cost its owner everything else. A
     *        bin capture doesn't: it is the only copy of what is being deleted.
     */
    private function buildZip(array $structure, bool $includeFiles, bool $includeHostSecrets = false, bool $leaveOutStuckApps = false): string
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('The PHP zip extension is required for backups.');
        }
        @set_time_limit(600);
        $this->sweepTmp();

        $stagingDir = $this->tmpDir() . '/export-' . bin2hex(random_bytes(6));
        if (!mkdir($stagingDir, 0700, true)) {
            throw new \RuntimeException('Could not create the backup staging directory');
        }
        $zipPath = $this->tmpDir() . '/backup-' . bin2hex(random_bytes(6)) . '.zip';

        try {
            $zip = new \ZipArchive();
            if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('Could not create the backup archive');
            }

            $entries = [];
            $snapshots = [];
            $responseTotal = 0;
            $fileTotal = 0;
            $nativeTotal = 0;
            $hostedTotal = 0;
            $undecryptable = 0;
            $warnings = [];

            // Per-form record databases: ONE consistent snapshot each (audit FL-01).
            // The staged copy is private, verified and immutable — safe to hash and
            // add by path (streamed at close()). A snapshot that cannot be produced
            // or verified fails the WHOLE export: there is no successful partial zip.
            foreach ($structure['forms'] as $bf) {
                $formId = (string) $bf['id'];
                if (!$this->sqlite->formDatabaseExists($formId)) {
                    if ($this->tableRecords->binding($formId) === null) {
                        continue;
                    }
                    $this->sqlite->getFormDatabase($formId, true);
                }
                $staged = $stagingDir . '/' . hash('sha256', $formId) . '.sqlite';
                // A form kept in an app's table has its records there: they are put into the copy
                // in place of its own rows, which are the ones it had before the table was made.
                $inTable = null;
                $unread = null;
                try {
                    $snap = $this->snapshots->snapshot($this->sqlite->getFormDbPath($formId), $staged, ['responses'], function (string $copy) use ($formId, $leaveOutStuckApps, &$inTable, &$unread): void {
                        try {
                            $inTable = $this->tableRecords->copyOver($formId, $copy);
                        } catch (\Throwable $e) {
                            // An account's backup goes on and says so. A copy of one thing that
                            // leaves its records out is no copy of it.
                            if (!$leaveOutStuckApps) {
                                throw $e;
                            }
                            $unread = $e;
                        }
                    });
                } catch (SqliteSnapshotException $e) {
                    $this->logger->error('Backup: SQLite snapshot failed', ['formId' => $formId, 'error' => $e->getMessage()]);
                    throw new \RuntimeException("Could not snapshot the database for form {$formId}: " . $e->getMessage(), 0, $e);
                }
                if ($unread !== null || $inTable === false) {
                    $title = (string) ($bf['title'] ?? $formId);
                    $warnings[] = $unread !== null
                        ? "Form '{$title}' keeps its records in an app's database, which could not be read, so its current records are not in this backup."
                        : "Form '{$title}' names an app's table that is no longer there, so this backup has only the records in the form's own database.";
                    if ($unread !== null) {
                        $this->logger->error('Backup: an app\'s table could not be read', ['formId' => $formId, 'error' => $unread->getMessage()]);
                    }
                }
                // Counted from the COMPLETED snapshot so the manifest describes the
                // archive, not whatever the live database held a moment later.
                $responses = $this->snapshots->countRows($staged, 'responses');
                $responseTotal += $responses;
                $name = 'data/forms/' . self::entryId($formId) . '.sqlite';
                $entries[$name] = $snap['sha256'];
                $snapshots[$name] = $this->snapshotRecord($snap) + ['responses' => $responses];
                $zip->addFile($staged, $name);

                // Uploaded files for this form (immutable once written; .pending is staging).
                if ($includeFiles) {
                    foreach ($this->collectUploadFiles($formId) as $entryName => $absPath) {
                        $entries[$entryName] = hash_file('sha256', $absPath);
                        $zip->addFile($absPath, $entryName);
                        $fileTotal++;
                    }
                }
            }

            // Hosted native apps (audit FL-02): source + media, a consistent snapshot
            // of the private database and — privileged archives only — host keys.
            // A declared native app whose payload cannot be captured fails the export.
            foreach ($structure['apps'] as $i => $ba) {
                if (!is_array($ba['native'] ?? null)) {
                    continue;
                }
                $appId = (string) $ba['id'];
                if (!empty($ba['native']['recoveryRequired'])) {
                    if (!$leaveOutStuckApps) {
                        throw new \RuntimeException("Native app {$appId} needs operator recovery before it can be backed up");
                    }
                    $warnings[] = "Hosted native app '" . ($ba['name'] ?? $appId) . "' needs operator recovery, so its source and records are not in this backup.";
                    unset($structure['apps'][$i]['native']);
                    continue;
                }
                // ONE managed capture under the app's management lock (R2-FL-01):
                // source, version, database snapshot and (privileged) host keys
                // all belong to the same installed version.
                $dbStaged = $stagingDir . '/native-' . $appId . '.sqlite';
                $capture = $this->native->captureForBackup($appId, $dbStaged, $this->snapshots, $includeHostSecrets);
                $isSourceProtected = !empty($ba['settings']['sourceProtected']);
                if ($includeHostSecrets || !$isSourceProtected) {
                    $projectJson = json_encode($capture['project'], JSON_UNESCAPED_SLASHES);
                    if ($projectJson === false) {
                        throw new \RuntimeException("Could not serialize the native project for app {$appId}");
                    }
                    $name = 'native/' . $appId . '/project.json';
                    $entries[$name] = hash('sha256', $projectJson);
                    // From a file: the archive holds a string it is given until it is closed, and an account's
                    // apps together can be several times the largest one (tens of megabytes of media each).
                    $projectStaged = $stagingDir . '/native-' . $appId . '.project.json';
                    if (file_put_contents($projectStaged, $projectJson) !== strlen($projectJson)) {
                        throw new \RuntimeException("Could not stage the native project for app {$appId}");
                    }
                    unset($projectJson);
                    $zip->addFile($projectStaged, $name);
                } else {
                    $structure['apps'][$i]['native']['sourceProtected'] = true;
                    $warnings[] = "Hosted native app '" . ($ba['name'] ?? $appId) . "' is source-protected; only its database records were included in this user backup.";
                }
                unset($capture['project']);
                $structure['apps'][$i]['native']['version'] = $capture['version'];
                $structure['apps'][$i]['native']['manifestId'] = $capture['manifestId'];

                $snap = $capture['snapshot'];
                $structure['apps'][$i]['native']['hasDatabase'] = $snap !== null;
                if ($snap !== null) {
                    $name = 'native/' . $appId . '/application.sqlite';
                    $entries[$name] = $snap['sha256'];
                    $snapshots[$name] = $this->snapshotRecord($snap) + ['appVersion' => $capture['version']];
                    $zip->addFile($dbStaged, $name);
                }

                $hostConfig = $capture['hostConfig'];
                $structure['apps'][$i]['native']['hasHostConfig'] = $hostConfig !== null;
                if ($hostConfig !== null) {
                    $configJson = json_encode($hostConfig, JSON_UNESCAPED_SLASHES);
                    if ($configJson === false) {
                        throw new \RuntimeException("Could not serialize the host configuration for app {$appId}");
                    }
                    // The app's key stays out of reach of whoever holds only this archive. On a
                    // server without DATA_ENCRYPTION_KEY it can't be read, and the app gets new keys.
                    $configJson = DataEncryption::fromEnvironment()->seal($configJson, self::hostConfigContext($appId));
                    $name = 'native/' . $appId . '/host-config.json';
                    $entries[$name] = hash('sha256', $configJson);
                    $zip->addFromString($name, $configJson);
                }
                $nativeTotal++;
            }

            // Hosted apps: one database holds their deployment, private actions and records, and
            // nothing else carries any of it. An app that was only ever looked at has no deployment.
            foreach ($structure['apps'] as $ba) {
                $appId = (string) $ba['id'];
                $source = HostedAppService::databasePath($appId, $this->hostedPath);
                if (!is_file($source)) {
                    continue;
                }
                $staged = $stagingDir . '/hosted-' . $appId . '.sqlite';
                try {
                    // Plain in the zip: it may be restored under a new id or on another server.
                    $snap = $this->snapshots->snapshot($source, $staged, ['deployment', 'records'], static function (string $copy) use ($appId): void {
                        HostedAppService::decryptCopy($copy, $appId);
                    });
                    if ($this->snapshots->countRows($staged, 'deployment') === 0) {
                        @unlink($staged);
                        continue;
                    }
                } catch (SqliteSnapshotException $e) {
                    if ($leaveOutStuckApps && $e->getPrevious() instanceof DataEncryptionException) {
                        $warnings[] = "Hosted app '" . ($ba['name'] ?? $appId) . "' could not be decrypted, so its records are not in this backup.";
                        $undecryptable++;
                        continue;
                    }
                    throw new \RuntimeException("Could not snapshot the database for hosted app {$appId}: " . $e->getMessage(), 0, $e);
                }
                $name = 'hosted/' . $appId . '/application.sqlite';
                $entries[$name] = $snap['sha256'];
                $snapshots[$name] = $this->snapshotRecord($snap);
                $zip->addFile($staged, $name);
                $hostedTotal++;
            }

            $structure['warnings'] = $warnings;
            $backupJson = json_encode($structure, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
            if ($backupJson === false) {
                throw new \RuntimeException('Could not serialize the backup structure');
            }
            $entries['backup.json'] = hash('sha256', $backupJson);
            $zip->addFromString('backup.json', $backupJson);

            $manifest = [
                'formatVersion' => self::FORMAT_VERSION,
                'kind' => self::KIND,
                'createdAt' => date('c'),
                'counts' => [
                    'forms' => count($structure['forms']),
                    'apps' => count($structure['apps']),
                    'flows' => count($structure['flows']),
                    'bindings' => count($structure['appBindings']) + count($structure['formBindings']),
                    'responses' => $responseTotal,
                    'files' => $fileTotal,
                    'nativeApps' => $nativeTotal,
                    'hostedApps' => $hostedTotal,
                ],
                'warnings' => $warnings,
                'undecryptableApps' => $undecryptable,
                'entries' => $entries,
                // Audit FL-01: snapshot provenance lives BESIDE the checksums, never
                // inside them — a sha256 proves which bytes were archived; the
                // snapshot record says how (and when) they were taken.
                'snapshots' => $snapshots,
                'consistency' => [
                    'scope' => 'per-database',
                    'detail' => 'Every SQLite entry is one single-read-transaction snapshot (committed WAL content included). backup.json, MySQL-derived metadata and the databases were captured one after another, not as one global transaction.',
                ],
                'includesHostSecrets' => $includeHostSecrets,
            ];
            $zip->addFromString('manifest.json', (string) json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

            if (!$zip->close()) {
                throw new \RuntimeException('Could not finalize the backup archive');
            }

            return $zipPath;
        } catch (\Throwable $e) {
            @unlink($zipPath);
            throw $e;
        } finally {
            $this->removeDir($stagingDir);
        }
    }

    /** @return array<string,mixed> the manifest's per-entry snapshot record */
    private function snapshotRecord(array $snap): array
    {
        return [
            'method' => $snap['method'],
            'snapshotAt' => $snap['completedAt'],
            'consistency' => $snap['consistency'],
            'quickCheck' => $snap['quickCheck'],
            'pageCount' => $snap['pageCount'],
            'attempts' => $snap['attempts'],
        ];
    }

    /** describe() for an app id the native service may reject as unsafe → simply "not native". */
    private function describeNative(string $appId): ?array
    {
        try {
            return $this->native->describe($appId);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Apps in a structure document that declare a hosted native payload.
     *
     * @return array<string,array<string,mixed>> oldAppId => native block (+ 'name')
     */
    private function nativeAppsIn(array $structure): array
    {
        $out = [];
        foreach ($structure['apps'] as $i => $a) {
            if (!array_key_exists('native', $a) || $a['native'] === null) {
                continue;
            }
            $n = $a['native'];
            if (
                !is_array($n) || !is_string($a['id'] ?? null) || !is_string($n['manifestId'] ?? null)
                || !is_bool($n['hasDatabase'] ?? null) || !is_bool($n['hasHostConfig'] ?? null)
            ) {
                throw new \RuntimeException("backup.json app #{$i} has a malformed native block");
            }
            if (!preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $a['id'])) {
                throw new \RuntimeException("backup.json app #{$i} has an unsafe id for a native payload");
            }
            $out[$a['id']] = $n + ['name' => (string) ($a['name'] ?? $a['id'])];
        }
        return $out;
    }

    /** The structure document (backup.json) — all REAL ids; they are the import's remap keys. */
    private function buildStructure(string $userId): array
    {
        $forms = [];
        for ($offset = 0; ; $offset += 500) {
            $page = $this->formService->getAllForms($userId, ['limit' => 500, 'offset' => $offset, 'includeFields' => true]);
            foreach ($page as $f) {
                $forms[] = $this->buildFormBlock($f);
            }
            if (count($page) < 500) {
                break;
            }
        }

        $apps = [];
        $appBindings = [];
        $flows = [];
        $flowKvRoom = self::FLOW_KV_BYTES;
        $appIdsStmt = $this->pdo->prepare('SELECT id FROM apps WHERE owner_id = :o ORDER BY created_at ASC');
        $appIdsStmt->execute(['o' => $userId]);
        foreach ($appIdsStmt->fetchAll(PDO::FETCH_COLUMN) as $appId) {
            $app = $this->appService->getApp((string) $appId);
            if (!$app) {
                continue;
            }
            $apps[] = $this->buildAppBlock($app, $this->describeNative((string) $appId)) + ['flowKv' => $this->flowKvRows($userId, (string) $appId, $flowKvRoom)];

            foreach ($this->flowService->listFlows((string) $appId) as $flow) {
                $flows[] = $this->serializeFlow($flow);
            }
            foreach ($this->flowService->listBindings((string) $appId) as $b) {
                $appBindings[] = $this->serializeBinding($b);
            }
        }

        foreach ($this->flowService->listWorkspaceFlows($userId) as $flow) {
            $flows[] = $this->serializeFlow($flow);
        }

        // Workspace (app_id NULL) bindings on standalone forms, with the flow slug joined in.
        $formBindings = [];
        $fbStmt = $this->pdo->prepare("
            SELECT b.*, fd.slug AS flow_slug
            FROM app_flow_bindings b
            JOIN flow_definitions fd ON fd.id = b.flow_definition_id
            WHERE b.app_id IS NULL AND fd.owner_user_id = :o AND fd.app_id IS NULL
            ORDER BY b.sort_order ASC
        ");
        $fbStmt->execute(['o' => $userId]);
        foreach ($fbStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $formBindings[] = [
                'formId' => $row['form_id'],
                'flow' => $row['flow_slug'],
                'event' => $row['event_name'],
                'mode' => $row['mode'],
                'condition' => $this->decodeJson($row['condition_json'] ?? null),
                'inputMap' => $this->decodeJson($row['input_map_json'] ?? null),
                'outputActions' => $this->decodeJson($row['output_actions_json'] ?? null),
                'timeoutMs' => (int) $row['timeout_ms'],
                'retryPolicy' => $this->decodeJson($row['retry_policy_json'] ?? null),
                'fallbackPolicy' => $this->decodeJson($row['fallback_policy_json'] ?? null),
                'enabled' => (bool) $row['enabled'],
                'sortOrder' => (int) $row['sort_order'],
            ];
        }

        return [
            'user' => $this->userBlock($userId), // informational; NEVER trusted on import
            'forms' => $forms,
            'apps' => $apps,
            'flows' => $flows,
            'appBindings' => $appBindings,
            'formBindings' => $formBindings,
            'workspaceFlowKv' => $this->flowKvRows($userId, '', $flowKvRoom),
            // E2EE (plan §7): vault + per-form key/schema/manifest/grant rows —
            // ciphertext/public material only, required for an id-preserving restore
            // of private forms (their AADs bind these ids byte-for-byte).
            'encryption' => $this->encryptionBlock($userId, array_map(static fn (array $f) => (string) $f['id'], $forms)),
            // Honesty list: what a backup deliberately does NOT carry.
            'excluded' => [
                'webhooks (signing secrets)', 'app members and invitations', 'custom domains',
                'API keys and MCP tokens', 'form version history', 'script logs', 'pack installation records',
                ...($flowKvRoom < 0 ? ['some flow storage: more than a backup holds'] : []),
            ],
        ];
    }

    /**
     * A store's rows, as far as $room bytes of backup.json go: 5,000 keys of 64 KB each would be
     * past what it may hold, and the whole backup couldn't then be restored. In pages, as a store
     * that size needn't all be in memory to find that only some of it fits.
     *
     * @return list<array{scope: string, k: string, v: ?string}>
     */
    private function flowKvRows(string $userId, string $appId, int &$room): array
    {
        $rows = [];
        for ($offset = 0; $room >= 0; $offset += 100) {
            $stmt = $this->pdo->prepare("SELECT scope, k, v FROM flow_kv WHERE owner_user_id = :o AND app_id = :a ORDER BY scope, k LIMIT 100 OFFSET {$offset}");
            $stmt->execute(['o' => $userId, 'a' => $appId]);
            $page = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($page as $row) {
                $room -= strlen((string) json_encode($row));
                if ($room < 0) {
                    return $rows;
                }
                $rows[] = $row;
            }
            if (count($page) < 100) {
                break;
            }
        }
        return $rows;
    }

    /**
     * Back into their stores, under the restored app ids. Workspace keys come back with a whole
     * account, not with one app out of the recycle bin. Nothing here came from this server's own
     * checks if the backup was uploaded, so each row meets them again.
     *
     * @param array<string, string> $appIdMap
     */
    private function restoreFlowKv(array $structure, array $appIdMap, string $userId, bool $wholeAccount): void
    {
        $insert = $this->pdo->prepare('INSERT IGNORE INTO flow_kv (id, owner_user_id, app_id, scope, k, v) VALUES (:id, :o, :a, :s, :k, :v)');
        $stores = $wholeAccount ? [['', $structure['workspaceFlowKv'] ?? []]] : [];
        foreach ($structure['apps'] as $app) {
            $newId = $appIdMap[(string) ($app['id'] ?? '')] ?? null;
            if ($newId !== null) {
                $stores[] = [$newId, $app['flowKv'] ?? []];
            }
        }
        foreach ($stores as [$appId, $rows]) {
            foreach (array_slice(is_array($rows) ? $rows : [], 0, FlowKvService::MAX_KEYS_PER_STORE) as $row) {
                $scope = $row['scope'] ?? null;
                $key = $row['k'] ?? null;
                $value = $row['v'] ?? null;
                if (
                    !is_string($scope) || !preg_match(FlowKvService::SCOPE_PATTERN, $scope)
                    || !is_string($key) || !preg_match(FlowKvService::KEY_PATTERN, $key)
                    || !is_string($value) || strlen($value) > FlowKvService::MAX_VALUE_BYTES || json_decode($value) === null
                ) {
                    continue;
                }
                $insert->execute(['id' => bin2hex(random_bytes(16)), 'o' => $userId, 'a' => $appId, 's' => $scope, 'k' => $key, 'v' => $value]);
            }
        }
    }

    /** @param array $f a formatted form (getAllForms includeFields / getForm shape) */
    private function buildFormBlock(array $f): array
    {
        return [
            'id' => $f['id'],
            'title' => $f['title'],
            'description' => $f['description'],
            'status' => $f['status'],
            'publishedAt' => $f['publishedAt'] ?? null,
            'encryption' => (new FormEncryptionService($this->pdo))->isPrivate((string) $f['id']) ? 'private' : null,
            'icon' => $f['icon'] ?? null,
            'settings' => is_array($f['settings'] ?? null) ? $f['settings'] : [],
            'theme' => is_array($f['theme'] ?? null) ? $f['theme'] : [],
            'logicScript' => $f['logicScript'] ?? null,
            'logicPrompt' => $f['logicPrompt'] ?? null,
            'customScreen' => is_array($f['customScreen'] ?? null) ? $f['customScreen'] : null,
            'customLogic' => is_array($f['customLogic'] ?? null) ? $f['customLogic'] : null,
            'fields' => is_array($f['fields'] ?? null) ? $f['fields'] : [],
        ];
    }

    /**
     * E2EE (docs/E2EE_PRIVATE_FORMS_PLAN.md §7): every encryption row for the given
     * forms + the account vault, exported as ciphertext/public material ONLY
     * (wrapped UMK, sealed grants, wrapped ingestion secrets, exact signed manifest
     * bytes) — the backup never contains an unwrapped key. Binary columns ride as
     * base64 so the exact bytes round-trip (they are baked into envelope AADs).
     * Null vault / absent form ids are simply omitted.
     *
     * @param list<string> $formIds
     * @return array{vault: array<string,mixed>|null, forms: array<string,array<string,mixed>>}
     */
    private function encryptionBlock(string $userId, array $formIds): array
    {
        $vault = null;
        $vStmt = $this->pdo->prepare('SELECT * FROM user_vaults WHERE user_id = :u');
        $vStmt->execute(['u' => $userId]);
        $vRow = $vStmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($vRow)) {
            $vault = [
                'version' => (int) $vRow['version'],
                'kdf' => (string) $vRow['kdf'],
                'kdfSalt' => base64_encode((string) $vRow['kdf_salt']),
                'kdfMemlimit' => (int) $vRow['kdf_memlimit'],
                'kdfOpslimit' => (int) $vRow['kdf_opslimit'],
                'wrappedUmk' => base64_encode((string) $vRow['wrapped_umk']),
                'wrappedUmkRecovery' => $vRow['wrapped_umk_recovery'] !== null ? base64_encode((string) $vRow['wrapped_umk_recovery']) : null,
                'encKeyBundle' => base64_encode((string) $vRow['enc_key_bundle']),
                'x25519Pk' => (string) $vRow['x25519_pk'],
                'ed25519Pk' => (string) $vRow['ed25519_pk'],
            ];
        }

        $forms = [];
        foreach ($formIds as $formId) {
            $eStmt = $this->pdo->prepare('SELECT * FROM form_encryption WHERE form_id = :f');
            $eStmt->execute(['f' => $formId]);
            $enc = $eStmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($enc)) {
                continue;
            }
            $rows = function (string $sql) use ($formId): array {
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute(['f' => $formId]);
                return $stmt->fetchAll(PDO::FETCH_ASSOC);
            };
            $forms[$formId] = [
                'encryption' => [
                    'mode' => (string) $enc['mode'],
                    'currentIngestEpoch' => (int) $enc['current_ingest_epoch'],
                    'currentFkEpoch' => (int) $enc['current_fk_epoch'],
                    'state' => (string) $enc['state'],
                    'enabledBy' => (string) $enc['enabled_by'],
                    'enabledAt' => $enc['enabled_at'] !== null ? (string) $enc['enabled_at'] : null,
                ],
                'schemaVersions' => array_map(static fn (array $r) => [
                    'id' => (string) $r['id'],
                    'version' => (int) $r['version'],
                    // EXACT snapshot bytes, base64 — never re-encoded server-side.
                    'schemaJsonB64' => base64_encode((string) $r['schema_json']),
                    'schemaHash' => (string) $r['schema_hash'],
                    'createdAt' => $r['created_at'] !== null ? (string) $r['created_at'] : null,
                ], $rows('SELECT * FROM form_schema_versions WHERE form_id = :f ORDER BY version ASC')),
                'ingestionKeys' => array_map(static fn (array $r) => [
                    'id' => (string) $r['id'],
                    'epoch' => (int) $r['epoch'],
                    'publicKey' => (string) $r['public_key'],
                    'wrappedSecret' => base64_encode((string) $r['wrapped_secret']),
                    'fkEpoch' => (int) $r['fk_epoch'],
                    'state' => (string) $r['state'],
                    'acceptUntil' => $r['accept_until'] !== null ? (string) $r['accept_until'] : null,
                    'createdAt' => $r['created_at'] !== null ? (string) $r['created_at'] : null,
                ], $rows('SELECT * FROM form_ingestion_keys WHERE form_id = :f ORDER BY epoch ASC')),
                'manifests' => array_map(static fn (array $r) => [
                    'id' => (string) $r['id'],
                    'manifestSeq' => (int) $r['manifest_seq'],
                    'keyId' => (string) $r['key_id'],
                    'ingestEpoch' => (int) $r['ingest_epoch'],
                    'schemaVersion' => (int) $r['schema_version'],
                    'schemaHash' => (string) $r['schema_hash'],
                    'contentSuite' => (string) $r['content_suite'],
                    'wrapSuite' => (string) $r['wrap_suite'],
                    'signerKeyId' => (string) $r['signer_key_id'],
                    'signerPk' => (string) $r['signer_pk'],
                    'signedBytesB64' => base64_encode((string) $r['signed_bytes']),
                    'signature' => base64_encode((string) $r['signature']),
                    'createdAt' => (string) $r['created_at'],
                    'expiresAt' => $r['expires_at'] !== null ? (string) $r['expires_at'] : null,
                    'supersededAt' => $r['superseded_at'] !== null ? (string) $r['superseded_at'] : null,
                ], $rows('SELECT * FROM form_manifests WHERE form_id = :f ORDER BY manifest_seq ASC')),
                'grants' => array_map(static fn (array $r) => [
                    'id' => (string) $r['id'],
                    'userId' => (string) $r['user_id'],
                    'fkEpoch' => (int) $r['fk_epoch'],
                    'wrappedKey' => base64_encode((string) $r['wrapped_key']),
                    'wrapSuite' => (string) $r['wrap_suite'],
                    'role' => (string) $r['role'],
                    'grantorUserId' => (string) $r['grantor_user_id'],
                    'grantorKeyId' => (string) $r['grantor_key_id'],
                    'granteePk' => (string) $r['grantee_pk'],
                    'sigVersion' => (int) $r['sig_version'],
                    'signature' => base64_encode((string) $r['signature']),
                    'expiresAt' => $r['expires_at'] !== null ? (string) $r['expires_at'] : null,
                    'state' => (string) $r['state'],
                    'createdAt' => $r['created_at'] !== null ? (string) $r['created_at'] : null,
                ], $rows('SELECT * FROM form_key_grants WHERE form_id = :f ORDER BY fk_epoch ASC')),
            ];
        }
        return ['vault' => $vault, 'forms' => $forms];
    }

    /** @param array $app a formatted app (getApp shape) */
    /**
     * @param array|null $native NativeAppService::describe() for a hosted native app; the
     *        block is only present for native apps so older readers see no change.
     */
    private function buildAppBlock(array $app, ?array $native = null): array
    {
        $appId = (string) $app['id'];
        // defaultRoleId is instance-local — carry the role NAME instead (pack precedent).
        $settings = is_array($app['settings'] ?? null) ? $app['settings'] : [];
        $defaultRoleName = null;

        $roles = [];
        foreach ($this->appUserService->getRoles($appId) as $role) {
            if (($role['name'] ?? '') === 'Owner') {
                continue; // recreated with all permissions on import
            }
            if (($settings['defaultRoleId'] ?? null) === ($role['id'] ?? '__none__')) {
                $defaultRoleName = $role['name'];
            }
            $roles[] = [
                'name' => $role['name'],
                'description' => $role['description'] ?? null,
                'system' => !empty($role['isSystem']),
                'permissions' => array_map(static fn (array $p) => [
                    'formId' => $p['formId'],
                    'permission' => $p['permission'],
                ], $role['permissions'] ?? []),
            ];
        }
        unset($settings['defaultRoleId']);
        if ($defaultRoleName !== null) {
            $settings['defaultRoleName'] = $defaultRoleName;
        }

        $block = [
            'id' => $app['id'],
            'name' => $app['name'],
            // slug: informational for a plain import; a preserve-ids restore re-claims
            // it when still free, keeping public /app/{slug} URLs alive across undelete.
            'slug' => $app['slug'] ?? null,
            'description' => $app['description'],
            'status' => $app['status'],
            'logoUrl' => $app['logoUrl'],
            'settings' => $settings,
            'theme' => is_array($app['theme'] ?? null) ? $app['theme'] : [],
            'navConfig' => is_array($app['navConfig'] ?? null) ? $app['navConfig'] : [],
            'customScreen' => is_array($app['customScreen'] ?? null) ? $app['customScreen'] : null,
            'customLogic' => is_array($app['customLogic'] ?? null) ? $app['customLogic'] : null,
            'reports' => is_array($app['reports'] ?? null) ? $app['reports'] : [],
            'forms' => array_map(static fn (array $af) => [
                'formId' => $af['formId'],
                'displayName' => $af['displayName'],
                'sortOrder' => $af['sortOrder'],
                'isVisible' => $af['isVisible'],
                'settings' => is_array($af['settings'] ?? null) ? $af['settings'] : [],
            ], $this->appService->getAppForms($appId)),
            'roles' => $roles,
        ];
        if ($native !== null) {
            $block['native'] = [
                'manifestId' => $native['manifestId'],
                'version' => $native['version'],
                'home' => $native['home'],
                'access' => $native['access'],
                'capabilities' => $native['capabilities'],
                // buildZip() sets these to what the archive actually carries.
                'hasDatabase' => $native['hasDatabase'],
                'hasHostConfig' => false,
                'recoveryRequired' => $native['recoveryRequired'],
            ];
        }
        return $block;
    }

    private function userBlock(string $userId): array
    {
        $userStmt = $this->pdo->prepare('SELECT id, email FROM users WHERE id = :id');
        $userStmt->execute(['id' => $userId]);
        $u = $userStmt->fetch(PDO::FETCH_ASSOC) ?: ['id' => $userId, 'email' => ''];
        return ['id' => $u['id'], 'email' => $u['email']];
    }

    private function serializeFlow(array $flow): array
    {
        return [
            'id' => $flow['id'],
            'appId' => $flow['appId'],
            'name' => $flow['name'],
            'slug' => $flow['slug'],
            'description' => $flow['description'],
            'flowJson' => $flow['flowJson'],
            'inputSchema' => $flow['inputSchema'],
            'outputSchema' => $flow['outputSchema'],
            'nodeCapabilities' => $flow['nodeCapabilities'],
            'enabled' => (bool) $flow['enabled'],
        ];
    }

    private function serializeBinding(array $b): array
    {
        return [
            'appId' => $b['appId'],
            'formId' => $b['formId'],
            'connectorId' => $b['connectorId'],
            'flow' => $b['flow'],
            'event' => $b['event'],
            'mode' => $b['mode'],
            'condition' => $b['condition'],
            'inputMap' => $b['inputMap'],
            'outputActions' => $b['outputActions'],
            'timeoutMs' => $b['timeoutMs'],
            'retryPolicy' => $b['retryPolicy'],
            'fallbackPolicy' => $b['fallbackPolicy'],
            'enabled' => (bool) $b['enabled'],
            'sortOrder' => (int) ($b['sortOrder'] ?? 0),
        ];
    }

    /** @return array<string,string> zip entry name => absolute path */
    private function collectUploadFiles(string $formId): array
    {
        $dir = $this->uploadsPath . '/' . $this->sanitizeId($formId);
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..' || $name === '.pending' || $name === '.orphaned') {
                continue;
            }
            $abs = $dir . '/' . $name;
            if (!is_file($abs) || preg_match(self::SAFE_UPLOAD_NAME, $name) !== 1) {
                continue;
            }
            // Uncommitted uploads (still carrying a .pending marker) belong to
            // no persisted response — exporting them would restore permanent,
            // answer-less orphans the sweeper can never reclaim. Orphan-marked
            // files (dropped by an update/delete, awaiting the reference-checked
            // GC) are skipped for the same reason.
            if (is_file($dir . '/.pending/' . $name) || is_file($dir . '/.orphaned/' . $name)) {
                continue;
            }
            $out['files/' . self::entryId($formId) . '/' . $name] = $abs;
        }
        return $out;
    }

    /**
     * What a form is called in an archive's entry names. Its id, unless older versions let that hold
     * a slash or a way up, which there would be folders: a restore reads the id back from one
     * segment of the name, and refuses an archive with a way up in it.
     */
    private static function entryId(string $formId): string
    {
        return preg_match('~[/\\\\\x00]|^\.\.?$~D', $formId) === 1 ? 'id-' . hash('sha256', $formId) : $formId;
    }

    /**
     * @param array<int, array<string, mixed>> $forms
     * @return array<string, string> entryId => form id
     */
    private static function idsByEntry(array $forms): array
    {
        $ids = [];
        foreach ($forms as $form) {
            $ids[self::entryId((string) $form['id'])] = (string) $form['id'];
        }
        return $ids;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Import
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * createForm and createApp mark what they store as the owner's own work, which is true of an
     * edit and not of a restore: a screen a pack installed unreviewed would come back trusted.
     * One the backup says nothing about is not known to be the owner's.
     *
     * @param callable(string, array<string, mixed>): void $apply
     */
    private function restoreScreenTrust(mixed $screen, callable $apply, bool $serverHeld = false): void
    {
        if (!is_array($screen) || $screen === []) {
            return;
        }
        $rawTrust = $screen['_trust'] ?? null;
        if (!$serverHeld) {
            // Untrusted uploaded backup archives must never forge server-verified marketplace trust
            // or arbitrary provenance metadata.
            $trust = $rawTrust === 'untrusted' ? 'untrusted' : ($rawTrust === 'owner' || $rawTrust === 'verified' ? 'owner' : 'untrusted');
            $prov = ['source' => 'backup'];
            if ($trust === 'untrusted' && is_array($screen['_provenance'] ?? null)) {
                $src = $screen['_provenance']['source'] ?? null;
                if (is_string($src) && in_array($src, ['pack', 'backup', 'import'], true)) {
                    $prov = ['source' => $src];
                    if (is_string($screen['_provenance']['packId'] ?? null) && strlen($screen['_provenance']['packId']) <= 120) {
                        $prov['packId'] = $screen['_provenance']['packId'];
                    }
                }
            }
            $apply($trust, $prov);
            return;
        }
        $trust = in_array($rawTrust, ['owner', 'verified', 'untrusted'], true) ? $rawTrust : 'untrusted';
        $apply($trust, is_array($screen['_provenance'] ?? null) ? $screen['_provenance'] : ['source' => 'backup']);
    }

    /**
     * Restore a backup zip into $userId's account as NEW resources (all-or-nothing).
     *
     * $options (all default false — the plain Settings import is byte-identical):
     * the recycle-bin restore passes ALL of them, turning the import into a true
     * undelete of a scoped snapshot.
     * - preserveIds: keep ORIGINAL form/app/flow/response ids when still free
     *   (fresh-id fallback per resource, with a "restored as a copy" warning) and
     *   re-claim the app's original slug when available.
     * - attachExistingForms: app memberships / role permissions / binding scopes
     *   referencing forms NOT in the snapshot re-attach to the caller's surviving
     *   forms of that id (an app snapshot doesn't carry its member forms).
     * - attachExistingApps: flows/bindings referencing an app NOT in the snapshot
     *   restore INTO the caller's surviving app of that id; the app being gone is
     *   a loud failure ("restore the app first") instead of a silent skip.
     * - lenientFormBindings: a form binding whose workspace flow no longer exists
     *   becomes a warning instead of failing the whole restore.
     * - rebuildInboundLinks: final pass re-syncing response_links for surviving
     *   forms that point at restored/re-attached forms (deleteForm/deleteApp purge
     *   links BOTH directions, so inbound links would otherwise stay lost).
     * - serverHeld: this server wrote the archive and kept it (a bin snapshot, a scheduled
     *   backup). The size caps stop a hostile upload, and here they would only stop a large
     *   app from coming back: a native database may be 512 MB. Names and hashes still count.
     *
     * @return array{apps: array<int,array{id:string,name:string}>, forms: array<int,array{id:string,title:string}>,
     *               flows:int, bindings:int, responses:int, files:int, warnings:string[]}
     */
    public function importAccount(string $zipPath, string $userId, array $options = []): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('The PHP zip extension is required for backups.');
        }
        @set_time_limit(600);
        $this->sweepTmp();

        $serverHeld = (bool) ($options['serverHeld'] ?? false);
        $size = is_file($zipPath) ? filesize($zipPath) : false;
        if ($size === false || (!$serverHeld && $size > (int) $this->config['maxZipSize'])) {
            throw new \RuntimeException('Backup exceeds the maximum size of ' . round(((int) $this->config['maxZipSize']) / 1024 / 1024) . 'MB');
        }
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($zipPath);
        if (!in_array($mime, ['application/zip', 'application/x-zip-compressed'], true)) {
            throw new \RuntimeException('Invalid file type. Only backup .zip files are accepted.');
        }

        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new \RuntimeException('Could not open the backup zip');
        }

        $stagingDir = $this->tmpDir() . '/import-' . bin2hex(random_bytes(6));
        if (!mkdir($stagingDir, 0700, true)) {
            $zip->close();
            throw new \RuntimeException('Could not create the import staging directory');
        }

        try {
            PackFileService::assertSafeArchive($zip, $serverHeld ? PHP_INT_MAX : (int) $this->config['maxEntryBytes'], $serverHeld ? PHP_INT_MAX : (int) $this->config['maxTotalUncompressed']);

            $manifest = $this->readManifest($zip);
            $this->verifyEntryHashesStreaming($zip, $manifest['entries']);

            $structure = json_decode($this->readEntryBounded($zip, 'backup.json', 64 * 1024 * 1024), true);
            if (!is_array($structure)) {
                throw new \RuntimeException('backup.json is not valid JSON');
            }
            $this->validateStructure($structure, $manifest['entries'], $serverHeld);

            // Extract + validate every shipped sqlite BEFORE anything is created.
            $stagedDbs = []; // oldFormId => staged path
            $idsByEntry = self::idsByEntry($structure['forms']);
            foreach ($manifest['entries'] as $name => $sha) {
                if (!str_starts_with($name, 'data/forms/') || !str_ends_with($name, '.sqlite')) {
                    continue;
                }
                $entryId = basename($name, '.sqlite');
                $staged = $stagingDir . '/' . hash('sha256', $entryId) . '.sqlite';
                $this->extractEntryStreaming($zip, $name, $staged);
                $this->validateShippedSqlite($staged, $serverHeld);
                $stagedDbs[$idsByEntry[$entryId]] = $staged;
            }

            $allowHostConfig = $serverHeld || (bool) ($options['allowHostConfig'] ?? true);
            $nativePayloads = $this->stageNativePayloads($zip, $structure, $manifest['entries'], $stagingDir, $serverHeld, $allowHostConfig);
            $hostedDatabases = $this->stageHostedDatabases($zip, $manifest['entries'], $stagingDir);
            $nativeMode = (($options['nativeApps'] ?? 'restore') === 'skip') ? 'skip' : 'restore';
            // Only an app with a backend needs the runtime; one that runs in the browser alone
            // restores on any server.
            $withBackends = array_filter($nativePayloads, fn(array $payload) => $payload['backend']);
            if ($withBackends !== [] && $nativeMode === 'restore' && !$this->native->available()) {
                throw new \RuntimeException('This backup contains hosted native apps with backends of their own, and the native app runtime is not prepared on this server. Prepare it first, or import with native apps skipped.');
            }

            $formsInBackup = $structure['forms'];
            if ($this->planService !== null && !$this->planService->canCreateForms($userId, count($formsInBackup))) {
                throw new \RuntimeException('Restoring this backup would exceed your plan\'s form limit.');
            }

            // What the archive said it left out, so a restore says so too.
            $warnings = array_values(array_filter(is_array($structure['warnings'] ?? null) ? $structure['warnings'] : [], 'is_string'));
            $created = ['apps' => [], 'forms' => [], 'workspaceFlows' => [], 'appFlows' => []];
            $opts = [
                'serverHeld' => $serverHeld,
                'preserveIds' => (bool) ($options['preserveIds'] ?? false),
                'attachExistingForms' => (bool) ($options['attachExistingForms'] ?? false),
                'attachExistingApps' => (bool) ($options['attachExistingApps'] ?? false),
                'lenientFormBindings' => (bool) ($options['lenientFormBindings'] ?? false),
                'rebuildInboundLinks' => (bool) ($options['rebuildInboundLinks'] ?? false),
            ];

            // E2EE import-id-preservation guard (plan §7): a private form's form_id,
            // recordIds, key ids and epochs are baked into envelope AADs, so an import
            // must never remint ANY of them. A plain restore keeps such a form's ids or
            // leaves it out and says so: no route offers preserve-ids, and one form
            // that can't come back must not stop the fifty that can.
            $backupOwnerId = is_array($structure['user'] ?? null) ? ($structure['user']['id'] ?? null) : null;
            if (!$opts['preserveIds']) {
                [$structure, $stagedDbs] = $this->setAsidePrivateForms($structure, $stagedDbs, $userId, $backupOwnerId, $warnings);
            }

            // E2EE cross-account guard (security review, blocker 5): the vault's
            // wrapped UMK is AAD-bound to the OWNING account id and every grant to
            // its signed user ids — installed under a different account id, the
            // vault unwraps to nothing and the grants are useless. So that material
            // never crosses accounts. An undelete, which has nothing to fall back on,
            // refuses; a plain restore has already left the private forms out and
            // goes on without it (a vault alone is no reason to stop a move).
            $encBlock = $structure['encryption'] ?? null;
            $hasEncryptionMaterial = is_array($encBlock)
                && (is_array($encBlock['vault'] ?? null)
                    || (is_array($encBlock['forms'] ?? null) && $encBlock['forms'] !== []));
            if ($hasEncryptionMaterial && $backupOwnerId !== $userId) {
                if ($opts['preserveIds']) {
                    throw new EncryptionRequestException(
                        'encryption_not_restorable',
                        'This backup contains end-to-end encrypted (private-form) key material that is cryptographically bound to the account that created it — only a restore into that same account can recover it.',
                        400
                    );
                }
                unset($structure['encryption']);
            }

            // ── Phase 1: structure, in ONE MySQL transaction ──
            $maps = $this->restoreStructure($structure, $userId, $created, $warnings, $opts);

            // ── Phase 2: records + files + links + native apps (compensate fully on failure) ──
            try {
                $summary = $this->restoreRecords($structure, $maps, $stagedDbs, $zip, $manifest['entries'], $warnings, $serverHeld);
                $summary['nativeApps'] = $this->restoreNativeApps($nativePayloads, $maps['appIdMap'], $nativeMode, $warnings, $serverHeld);
                $summary['hostedApps'] = $this->restoreHostedApps($hostedDatabases, $maps['appIdMap'], !$serverHeld);
            } catch (\Throwable $e) {
                // An app undeleted under its own id found its storage already there: it is
                // the app's, with keys no snapshot carries, and stays for the retry.
                $ownIds = array_keys(array_filter($maps['appIdMap'], static fn ($new, $old): bool => $new === (string) $old, ARRAY_FILTER_USE_BOTH));
                $this->compensate($created, $userId, $ownIds);
                throw new \RuntimeException('Backup import failed and was rolled back: ' . $e->getMessage(), 0, $e);
            }

            $this->reconnectToDatabases($structure, $maps, $userId, $serverHeld, $warnings);

            // ── Phase 3 (restore mode): re-sync links from SURVIVING forms into the
            // restored/re-attached ones. Failures degrade to a warning — the restored
            // data itself is intact, so tearing it back down would be worse.
            if ($opts['rebuildInboundLinks']) {
                try {
                    $this->rebuildInboundLinks($userId, $maps, $warnings);
                } catch (\Throwable $e) {
                    $warnings[] = 'Some record links from other forms could not be rebuilt: ' . $e->getMessage();
                    $this->logger->warning('Restore: inbound link rebuild failed', ['error' => $e->getMessage()]);
                }
            }

            try {
                $this->restoreFlowKv($structure, $maps['appIdMap'], $userId, !$opts['preserveIds']);
            } catch (\Throwable $e) {
                $warnings[] = 'Flow storage could not be restored: ' . $e->getMessage();
                $this->logger->warning('Restore: flow storage failed', ['error' => $e->getMessage()]);
            }

            return [
                'apps' => $created['apps'],
                'forms' => $created['forms'],
                'flows' => $maps['flowsCreated'],
                'bindings' => $maps['bindingsCreated'],
                'responses' => $summary['responses'],
                'files' => $summary['files'],
                'nativeApps' => $summary['nativeApps'],
                'hostedApps' => $summary['hostedApps'],
                'warnings' => $warnings,
            ];
        } finally {
            $zip->close();
            $this->removeDir($stagingDir);
        }
    }

    /**
     * Records are in each form's own database now. Those of an app that keeps them in one
     * database of its own go back there, as turning that on moves them. A form that was
     * connected to a table and is not again says so. Nothing here loses a record: what cannot
     * be connected stays readable where it is.
     *
     * @param array{formIdMap: array<string,string>, appIdMap: array<string,string>} $maps
     * @param list<string> $warnings
     */
    private function reconnectToDatabases(array $structure, array $maps, string $userId, bool $serverHeld, array &$warnings): void
    {
        $databases = new FormSqliteDatabaseService($this->mysql, $this->sqlite, $this->appService, $this->formService, $this->native);
        foreach ($structure['apps'] as $ba) {
            $appId = $maps['appIdMap'][(string) $ba['id']] ?? null;
            if ($appId === null) {
                continue;
            }
            try {
                $isItself = $serverHeld && $appId === (string) $ba['id'];
                if ($isItself && is_array($structure['trash']['tableForms'] ?? null)) {
                    array_push($warnings, ...$databases->reconnectForms($appId, $userId, $structure['trash']['tableForms']));
                }
                $settings = $this->appService->getApp($appId)['settings'] ?? [];
                $sharing = is_string($settings['sharedDatabaseAppId'] ?? null) && $settings['sharedDatabaseAppId'] !== ''
                    ? $settings['sharedDatabaseAppId']
                    : null;
                // Not an app with code of its own, whose restored database has these tables
                // already, and which would not know of others made beside them.
                if (!empty($settings['unifiedSqlite']) && ($isItself || $this->describeNative($appId) === null)
                    && ($sharing === null || $this->ownedAppExists($sharing, $userId))) {
                    $databases->syncAppForms($appId, $userId);
                }
            } catch (\Throwable $e) {
                $warnings[] = "The forms of app '" . ($ba['name'] ?? $appId) . "' keep their records themselves: they could not be moved to the app's database. Turn it on again in the app's settings.";
                $this->logger->warning('Restore: forms were not connected to the app\'s database', ['appId' => $appId, 'error' => $e->getMessage()]);
            }
        }
        foreach ($structure['forms'] as $bf) {
            $formId = $maps['formIdMap'][(string) $bf['id']] ?? null;
            if ($formId === null || !is_array($bf['settings']['nativeTableBinding'] ?? null)
                || is_array($this->formService->getForm($formId)['settings']['nativeTableBinding'] ?? null)) {
                continue;
            }
            $warnings[] = "Form '" . ($bf['title'] ?? $formId) . "' was connected to a table of an app's database. It is restored with its records, and is not connected to that table.";
        }
    }

    /**
     * Which private forms a plain restore can bring back: those going back to the account that
     * made them, under an id still free. The rest stay out, with a warning that says why.
     *
     * @param array<string, string> $stagedDbs oldFormId => staged path
     * @param list<string> $warnings
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    private function setAsidePrivateForms(array $structure, array $stagedDbs, string $userId, mixed $backupOwnerId, array &$warnings): array
    {
        $kept = [];
        foreach ($structure['forms'] as $bf) {
            $id = (string) $bf['id'];
            if (($bf['encryption'] ?? null) !== 'private' || ($backupOwnerId === $userId && $this->formIdIsFree($id) && !$this->holdsFormKeys($id))) {
                $kept[] = $bf;
                continue;
            }
            $title = (string) ($bf['title'] ?? $id);
            $warnings[] = $backupOwnerId === $userId
                ? "Private form '{$title}' was left out: it is still in your account or its recycle bin, and an encrypted form can never be restored as a copy."
                : "Private form '{$title}' was left out: its encryption is bound to the account that made it, so it can only be restored there.";
            unset($stagedDbs[$id]);
        }
        $structure['forms'] = $kept;
        return [$structure, $stagedDbs];
    }

    /**
     * Disaster recovery, once the site's MySQL dump is back: puts the apps in one scheduled
     * account archive back on disk under their ORIGINAL ids, so the restored rows, links, members
     * and visitors' saved data find them. importAccount() cannot: it makes new apps. An app
     * with no row here is left out, and storage already there is never replaced.
     *
     * @return array{restored: list<string>, kept: list<string>, noApp: list<string>, warnings: list<string>}
     */
    public function restoreAppStorage(string $zipPath): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('The PHP zip extension is required for backups.');
        }
        @set_time_limit(0);
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new \RuntimeException('Could not open the backup zip');
        }
        $stagingDir = $this->tmpDir() . '/restore-' . bin2hex(random_bytes(6));
        if (!mkdir($stagingDir, 0700, true)) {
            $zip->close();
            throw new \RuntimeException('Could not create the restore staging directory');
        }
        try {
            PackFileService::assertSafeArchive($zip, PHP_INT_MAX, PHP_INT_MAX);
            $manifest = $this->readManifest($zip);
            $this->verifyEntryHashesStreaming($zip, $manifest['entries']);
            $structure = json_decode($this->readEntryBounded($zip, 'backup.json', 64 * 1024 * 1024), true);
            if (!is_array($structure)) {
                throw new \RuntimeException('backup.json is not valid JSON');
            }
            $this->validateStructure($structure, $manifest['entries'], true);
            $native = $this->stageNativePayloads($zip, $structure, $manifest['entries'], $stagingDir, true);
            $hosted = $this->stageHostedDatabases($zip, $manifest['entries'], $stagingDir);

            $result = ['restored' => [], 'kept' => [], 'noApp' => [], 'warnings' => array_values(array_filter(is_array($structure['warnings'] ?? null) ? $structure['warnings'] : [], 'is_string'))];
            $exists = $this->pdo->prepare('SELECT 1 FROM apps WHERE id = :id');
            $present = static function (string $appId) use ($exists): bool {
                $exists->execute(['id' => $appId]);
                return $exists->fetchColumn() !== false;
            };
            foreach ($native as $appId => $payload) {
                if (!$present($appId)) {
                    $result['noApp'][] = $appId;
                } elseif ($this->native->describe($appId) !== null) {
                    $result['kept'][] = $appId;
                } else {
                    // Restoring only one guest can roll back receipts independently of the host.
                    // Older installations without workspace tables have no links to suspend.
                    if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql' &&
                        $this->pdo->query("SELECT 1 FROM information_schema.tables
                          WHERE table_schema=DATABASE() AND table_name='workspace_links'")->fetchColumn()) {
                        Workspace\WorkspaceLifecycle::suspend($this->pdo, (string)$appId);
                    }
                    $this->native->restore($appId, self::stagedProject($payload), $payload['database'], $payload['hostConfig']);
                    $result['restored'][] = $appId;
                }
            }
            foreach ($hosted as $appId => $database) {
                if (!$present($appId)) {
                    $result['noApp'][] = $appId;
                } elseif (HostedAppService::restoreDatabase($appId, $database, $this->hostedPath, false)) {
                    $result['restored'][] = $appId;
                } else {
                    $result['kept'][] = $appId;
                }
            }
            return $result;
        } finally {
            $zip->close();
            $this->removeDir($stagingDir);
        }
    }

    /**
     * Native app payloads (audit FL-02): staged + validated BEFORE anything is created. A
     * declared payload that is missing or damaged is an explicit failure — never a silently
     * partial restore.
     *
     * @param array<string,string> $entries
     * @param bool $keysRequired an archive this server kept: new keys there would silently cost
     *        every value the app sealed, so a key that won't open is a refusal, not a warning
     * @return array<string,array{name:string, projectFile:string, backend:bool, database:?string, hostConfig:?array}>
     *         each project checked and kept on disk, read back for its turn (stagedProject)
     */
    private function stageNativePayloads(\ZipArchive $zip, array $structure, array $entries, string $stagingDir, bool $keysRequired, bool $allowHostConfig = true): array
    {
        $payloads = [];
        foreach ($this->nativeAppsIn($structure) as $oldAppId => $nativeBlock) {
            // A project's JSON carries its media in base64 (a third larger than the media) and its source escaped:
            // twice the largest project NativeAppService admits is room for both.
            NativeAppService::raiseMemoryFor(2 * NativeAppService::MAX_PROJECT_BYTES);
            $raw = $this->readEntryBounded($zip, 'native/' . $oldAppId . '/project.json', 2 * NativeAppService::MAX_PROJECT_BYTES);
            $project = json_decode($raw, true);
            if (!is_array($project)) {
                throw new \RuntimeException("Native project payload for app {$oldAppId} is not valid JSON");
            }
            // Older archives may have included an operator key file in the source.
            // Only the separate authenticated recovery payload can supply a host key.
            $portable = NativeAppService::portableProject($project);
            if ($portable !== $project) {
                $project = $portable;
                $raw = json_encode($project, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            unset($portable);
            try {
                NativeAppService::validateProject($project);
            } catch (\InvalidArgumentException $e) {
                throw new \RuntimeException("Native project payload for app {$oldAppId} is invalid: " . $e->getMessage(), 0, $e);
            }
            // Kept on disk, not here: an account's apps together can be several times the largest one.
            $projectFile = $stagingDir . '/native-' . $oldAppId . '.project.json';
            if (file_put_contents($projectFile, $raw) !== strlen($raw)) {
                throw new \RuntimeException("Could not stage the native project for app {$oldAppId}");
            }
            $backend = NativeAppService::hasBackend($project);
            unset($project, $raw);
            $dbPath = null;
            if (isset($entries['native/' . $oldAppId . '/application.sqlite'])) {
                $dbPath = $stagingDir . '/native-' . $oldAppId . '.sqlite';
                $this->extractEntryStreaming($zip, 'native/' . $oldAppId . '/application.sqlite', $dbPath);
                $check = $this->snapshots->quickCheck($dbPath);
                if ($check !== 'ok') {
                    throw new \RuntimeException("The native database for app {$oldAppId} failed its integrity check");
                }
            }
            $hostConfig = null;
            if ($allowHostConfig && isset($entries['native/' . $oldAppId . '/host-config.json'])) {
                try {
                    $rawHostConfig = $this->readEntryBounded($zip, 'native/' . $oldAppId . '/host-config.json', 64 * 1024);
                    $enc = DataEncryption::fromEnvironment();
                    if ($enc->enabled() && !DataEncryption::isSealed($rawHostConfig)) {
                        throw new \RuntimeException("Native host configuration for app {$oldAppId} must be sealed when DATA_ENCRYPTION_KEY is enabled");
                    }
                    $configJson = $enc->open(
                        $rawHostConfig,
                        self::hostConfigContext($oldAppId)
                    );
                    $hostConfig = json_decode($configJson, true);
                    if (!is_array($hostConfig)) {
                        throw new \RuntimeException("Native host configuration for app {$oldAppId} is not valid JSON");
                    }
                } catch (DataEncryptionException $e) {
                    if ($keysRequired) {
                        throw new \RuntimeException("This backup's native app keys were encrypted under another key. Restore the site's .env, or add that key to DATA_ENCRYPTION_KEY_PREVIOUS, and try again.", 0, $e);
                    }
                    $hostConfig = null;
                }
            }
            $payloads[$oldAppId] = ['name' => $nativeBlock['name'], 'projectFile' => $projectFile, 'backend' => $backend, 'database' => $dbPath, 'hostConfig' => $hostConfig];
        }
        return $payloads;
    }

    /** A project stageNativePayloads checked and kept on disk, read back for its turn. */
    private static function stagedProject(array $payload): array
    {
        NativeAppService::raiseMemoryFor((int) @filesize($payload['projectFile']));
        $project = json_decode((string) @file_get_contents($payload['projectFile']), true);
        if (!is_array($project)) throw new \RuntimeException('A staged native project could not be read back');
        return $project;
    }

    private static function hostConfigContext(string $appId): string
    {
        return 'native-host-config:' . $appId;
    }

    /**
     * Hosted app databases, staged and checked before anything is created.
     *
     * @param array<string,string> $entries
     * @return array<string,string> oldAppId => staged path
     */
    private function stageHostedDatabases(\ZipArchive $zip, array $entries, string $stagingDir): array
    {
        $databases = [];
        foreach (array_keys($entries) as $name) {
            if (!str_starts_with($name, 'hosted/')) {
                continue;
            }
            $oldAppId = explode('/', $name)[1];
            $staged = $stagingDir . '/hosted-' . $oldAppId . '.sqlite';
            $this->extractEntryStreaming($zip, $name, $staged);
            if ($this->snapshots->quickCheck($staged) !== 'ok') {
                throw new \RuntimeException("The hosted database for app {$oldAppId} failed its integrity check");
            }
            $databases[$oldAppId] = $staged;
        }
        return $databases;
    }

    /**
     * Phase 2c: a hosted app's database under its restored id. Undeleting under its own id finds
     * one already there, which stays: it is newer than any snapshot of it.
     *
     * @param array<string,string> $databases oldAppId => staged path
     * @param array<string,string> $appIdMap
     * @param bool $validate hold each deployment to what publishing asks: an uploaded archive
     */
    private function restoreHostedApps(array $databases, array $appIdMap, bool $validate): int
    {
        $restored = 0;
        foreach ($databases as $oldAppId => $path) {
            $newAppId = $appIdMap[$oldAppId] ?? null;
            if ($newAppId === null) {
                throw new \RuntimeException("Hosted app {$oldAppId} has no restored app to attach to");
            }
            if (HostedAppService::restoreDatabase($newAppId, $path, $this->hostedPath, $validate)) {
                $restored++;
            }
        }
        return $restored;
    }

    /**
     * Phase 2b (audit FL-02): re-install every hosted native app under its NEW app id
     * with its restored database. Key material is restored when the archive carried it
     * (privileged recovery) and reissued — with a loud warning — when it did not.
     *
     * @param array<string,array{name:string, projectFile:string, backend:bool, database:?string, hostConfig:?array}> $payloads as stageNativePayloads staged them
     * @param array<string,string> $appIdMap
     * @return list<array{appId:string, name:string, version:int, database:string, cryptoMaterial:string}>
     */
    private function restoreNativeApps(array $payloads, array $appIdMap, string $mode, array &$warnings, bool $serverHeld = false): array
    {
        $restored = [];
        foreach ($payloads as $oldAppId => $payload) {
            $name = $payload['name'];
            if ($mode === 'skip') {
                $warnings[] = "Hosted native app '{$name}' was NOT restored (native apps were skipped). Its source and records remain in the backup.";
                continue;
            }
            $newAppId = $appIdMap[$oldAppId] ?? null;
            if ($newAppId === null) {
                throw new \RuntimeException("Native app '{$name}' has no restored app to attach to");
            }
            // Undeleting under its own id (only the recycle bin keeps ids): what is on disk IS
            // this app, as it was. Installing the snapshot over it was refused, and a retry
            // then lost its keys.
            $kept = $newAppId === $oldAppId ? $this->native->describe($newAppId) : null;
            if ($kept !== null) {
                $restored[] = ['appId' => $newAppId, 'name' => $name, 'version' => $kept['version'], 'database' => $kept['hasDatabase'] ? 'restored' : 'none', 'cryptoMaterial' => NativeAppService::CRYPTO_RESTORED];
                continue;
            }
            $result = $this->native->restore($newAppId, self::stagedProject($payload), $payload['database'], $payload['hostConfig'], $serverHeld);
            // An app with no backend has no records here and seals nothing: what it saves stays in
            // its visitors' browsers, so neither warning is about anything it lost.
            $backend = $payload['backend'];
            if ($backend && $result['cryptoMaterial'] === NativeAppService::CRYPTO_REISSUED) {
                $warnings[] = "Hosted native app '{$name}' was restored with NEW host keys: this backup did not carry its key material, so values the app sealed or signed before cannot be read or verified. Key-preserving recovery uses the scheduled site backup.";
            }
            if ($backend && $result['database'] === 'none') {
                $warnings[] = "Hosted native app '{$name}' was restored without records (the backup carried no database for it).";
            }
            $restored[] = ['appId' => $newAppId, 'name' => $name] + $result;
        }
        return $restored;
    }

    /** @return array{formatVersion:int, entries: array<string,string>} */
    private function readManifest(\ZipArchive $zip): array
    {
        // A line for every entry: a form with thousands of uploads is more than a megabyte, and a
        // bin snapshot is the only copy of it. Parsed before anything else, and no larger than
        // backup.json may be.
        $raw = $this->readEntryBounded($zip, 'manifest.json', 64 * 1024 * 1024);
        $manifest = json_decode($raw, true);
        if (!is_array($manifest)) {
            throw new \RuntimeException('manifest.json is missing or invalid');
        }
        $formatVersion = (int) ($manifest['formatVersion'] ?? 0);
        if (!in_array($formatVersion, self::SUPPORTED_FORMAT_VERSIONS, true) || ($manifest['kind'] ?? '') !== self::KIND) {
            throw new \RuntimeException('Not a FormLogic account backup (or an unsupported version)');
        }
        $entries = $manifest['entries'] ?? null;
        if (!is_array($entries) || $entries === [] || !isset($entries['backup.json'])) {
            throw new \RuntimeException('manifest.json has no entry index');
        }
        foreach ($entries as $name => $sha) {
            if (!is_string($name) || !PackFileService::isSafeZipEntryName($name) || !is_string($sha) || !preg_match('/^[a-f0-9]{64}$/', $sha)) {
                throw new \RuntimeException('manifest.json entry index is malformed');
            }
        }
        return ['formatVersion' => $formatVersion, 'entries' => $entries];
    }

    /** Streaming sha256 of every indexed entry + reject any archive entry that isn't indexed. */
    private function verifyEntryHashesStreaming(\ZipArchive $zip, array $entries): void
    {
        foreach ($entries as $name => $expected) {
            $declared = $this->declaredEntrySize($zip, $name);
            $stream = $zip->getStream($name);
            if ($stream === false) {
                throw new \RuntimeException("Backup entry missing from archive: {$name}");
            }
            $ctx = hash_init('sha256');
            $read = 0;
            while (!feof($stream)) {
                $chunk = fread($stream, 1024 * 1024);
                if ($chunk === false) {
                    fclose($stream);
                    throw new \RuntimeException("Could not read backup entry: {$name}");
                }
                $read += strlen($chunk);
                if ($read > $declared) {
                    fclose($stream);
                    throw new \RuntimeException("Backup entry {$name} is larger than the archive declares");
                }
                hash_update($ctx, $chunk);
            }
            fclose($stream);
            if (!hash_equals($expected, hash_final($ctx))) {
                throw new \RuntimeException("Backup integrity failure: {$name} does not match its checksum");
            }
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if ($name === 'manifest.json' || str_ends_with($name, '/')) {
                continue; // the index itself / directory placeholders
            }
            if (!isset($entries[$name])) {
                throw new \RuntimeException("Backup contains an unlisted entry: {$name}");
            }
        }
    }

    /** The count caps stop a hostile upload. An archive this server wrote holds what the account held. */
    private function validateStructure(array $structure, array $entries, bool $serverHeld = false): void
    {
        foreach (['forms', 'apps', 'flows', 'appBindings', 'formBindings'] as $key) {
            if (!is_array($structure[$key] ?? null)) {
                throw new \RuntimeException("backup.json is missing '{$key}'");
            }
        }
        if (!$serverHeld && count($structure['forms']) > (int) $this->config['maxForms']) {
            throw new \RuntimeException('Backup exceeds the maximum of ' . $this->config['maxForms'] . ' forms');
        }
        if (!$serverHeld && count($structure['apps']) > (int) $this->config['maxApps']) {
            throw new \RuntimeException('Backup exceeds the maximum of ' . $this->config['maxApps'] . ' apps');
        }
        if (!$serverHeld && count($structure['flows']) > (int) $this->config['maxFlows']) {
            throw new \RuntimeException('Backup exceeds the maximum of ' . $this->config['maxFlows'] . ' flows');
        }
        if (!$serverHeld && count($structure['appBindings']) + count($structure['formBindings']) > (int) $this->config['maxBindings']) {
            throw new \RuntimeException('Backup exceeds the maximum of ' . $this->config['maxBindings'] . ' flow bindings');
        }

        $formIds = [];
        foreach ($structure['forms'] as $i => $f) {
            $id = $f['id'] ?? null;
            if (!is_string($id) || $id === '' || !is_string($f['title'] ?? null)) {
                throw new \RuntimeException("backup.json form #{$i} is malformed");
            }
            $formIds[self::entryId($id)] = true;
        }
        $nativeApps = [];
        foreach ($this->nativeAppsIn($structure) as $appId => $n) {
            $nativeApps[$appId] = $n + ['project' => false, 'database' => false, 'hostConfig' => false];
        }
        $appIds = array_flip(array_filter(array_column($structure['apps'], 'id'), 'is_string'));
        // Every data/files/native entry must correspond to a form/app in the structure, with a safe basename.
        foreach ($entries as $name => $sha) {
            if (str_starts_with($name, 'data/forms/')) {
                $oldId = basename($name, '.sqlite');
                if (!str_ends_with($name, '.sqlite') || !isset($formIds[$oldId]) || str_contains($oldId, '/')) {
                    throw new \RuntimeException("Backup data entry does not match a form in backup.json: {$name}");
                }
            } elseif (str_starts_with($name, 'files/')) {
                $parts = explode('/', $name);
                if (count($parts) !== 3 || !isset($formIds[$parts[1]]) || preg_match(self::SAFE_UPLOAD_NAME, $parts[2]) !== 1) {
                    throw new \RuntimeException("Backup file entry is malformed: {$name}");
                }
            } elseif (str_starts_with($name, 'native/')) {
                $parts = explode('/', $name);
                $kinds = ['project.json' => 'project', 'application.sqlite' => 'database', 'host-config.json' => 'hostConfig'];
                if (count($parts) !== 3 || !isset($nativeApps[$parts[1]]) || !isset($kinds[$parts[2]])) {
                    throw new \RuntimeException("Backup native entry is malformed: {$name}");
                }
                $nativeApps[$parts[1]][$kinds[$parts[2]]] = true;
            } elseif (str_starts_with($name, 'hosted/')) {
                $parts = explode('/', $name);
                if (count($parts) !== 3 || $parts[2] !== 'application.sqlite' || !isset($appIds[$parts[1]]) || !preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $parts[1])) {
                    throw new \RuntimeException("Backup hosted entry is malformed: {$name}");
                }
            } elseif ($name !== 'backup.json') {
                throw new \RuntimeException("Backup contains an unexpected entry: {$name}");
            }
        }
        // A declared native payload must be COMPLETE: partial is an explicit failure (audit FL-02).
        foreach ($nativeApps as $appId => $n) {
            if (!$n['project']) {
                throw new \RuntimeException("Backup declares a native app ({$appId}) but its project payload is missing");
            }
            if ($n['hasDatabase'] && !$n['database']) {
                throw new \RuntimeException("Backup declares a native database for app {$appId} but its snapshot is missing");
            }
            if ($n['hasHostConfig'] && !$n['hostConfig']) {
                throw new \RuntimeException("Backup declares native host configuration for app {$appId} but it is missing");
            }
        }
    }

    private function validateShippedSqlite(string $path, bool $serverHeld = false): void
    {
        $src = $this->openSqliteReadOnly($path);
        $check = $src->query('PRAGMA quick_check')->fetchColumn();
        if ($check !== 'ok') {
            throw new \RuntimeException('A backup database failed its integrity check');
        }
        $tables = $src->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('responses', $tables, true)) {
            throw new \RuntimeException('A backup database has no responses table');
        }
        $count = (int) $src->query('SELECT COUNT(*) FROM responses')->fetchColumn();
        if (!$serverHeld && $count > (int) $this->config['maxResponsesPerForm']) {
            throw new \RuntimeException('A backup database exceeds the per-form response limit');
        }
    }

    /**
     * Structure phase: forms → apps (memberships/roles/reports) → flows → bindings,
     * inside ONE MySQL transaction (createForm/createApp respect the open tx).
     *
     * @param array{serverHeld:bool, preserveIds:bool, attachExistingForms:bool, attachExistingApps:bool, lenientFormBindings:bool, rebuildInboundLinks:bool} $opts
     * @return array{formIdMap: array<string,string>, appIdMap: array<string,string>, flowSlugMap: array<string,string>, flowsCreated:int, bindingsCreated:int, attachedForms: string[]}
     */
    private function restoreStructure(array $structure, string $userId, array &$created, array &$warnings, array $opts): array
    {
        $attachedForms = [];
        $this->pdo->beginTransaction();
        try {
            $formIdMap = [];
            foreach ($structure['forms'] as $bf) {
                $oldId = (string) $bf['id'];
                if (($opts['preserveIds'] || ($bf['encryption'] ?? null) === 'private') && $this->formIdIsFree($oldId)) {
                    $formIdMap[$oldId] = $oldId;
                } else {
                    // E2EE: a private form can NEVER be restored as a copy — its id is
                    // baked into every envelope AAD (plan §7). Hard-fail the import.
                    if (($bf['encryption'] ?? null) === 'private') {
                        throw new EncryptionRequestException(
                            'import_remint_refused',
                            "Private form '" . (string) ($bf['title'] ?? $oldId) . "' cannot be restored: its original id is still in use, and an encrypted form can never be restored as a copy.",
                            409
                        );
                    }
                    $formIdMap[$oldId] = $this->generateUuid();
                    if ($opts['preserveIds']) {
                        $warnings[] = "Form '" . (string) ($bf['title'] ?? $oldId) . "' could not keep its original id (still in use) — restored as a copy.";
                    }
                }
            }

            foreach ($structure['forms'] as $bf) {
                $newId = $formIdMap[(string) $bf['id']];
                $status = in_array($bf['status'] ?? 'draft', ['draft', 'published', 'archived'], true) ? $bf['status'] : 'draft';
                // App logic is restored as the backup carries it; a script in a language no
                // runtime runs is refused like a flow node's (formlogic-python/1), failing the
                // import before it is stored rather than being misread later.
                CustomLogicSanitizer::assertSupportedLanguages($bf['customLogic'] ?? null);
                $formSettings = is_array($bf['settings'] ?? null) ? $bf['settings'] : [];
                // A form comes back to the table its records are kept in only as itself, from
                // this server's own copy, and while the table is there. Any other keeps them itself.
                $binding = $formSettings['nativeTableBinding'] ?? null;
                if (!$opts['serverHeld'] || $newId !== (string) $bf['id'] || !is_array($binding) || !$this->tableRecords->isThere($newId, $userId, $binding)) {
                    unset($formSettings['nativeTableBinding']);
                }
                if (!$opts['serverHeld']) {
                    unset($formSettings['sharedDatabaseAppId']);
                }
                $this->formService->createForm([
                    'id' => $newId,
                    'userId' => $userId,
                    'title' => (string) $bf['title'],
                    'description' => is_string($bf['description'] ?? null) ? $bf['description'] : null,
                    'status' => $status,
                    'settings' => $formSettings,
                    'theme' => is_array($bf['theme'] ?? null) ? $bf['theme'] : [],
                    'logicScript' => is_string($bf['logicScript'] ?? null) ? $bf['logicScript'] : null,
                    'logicPrompt' => is_string($bf['logicPrompt'] ?? null) ? $bf['logicPrompt'] : null,
                    'customScreen' => is_array($bf['customScreen'] ?? null) ? $this->deepRemapIds($bf['customScreen'], $formIdMap) : null,
                    'customLogic' => is_array($bf['customLogic'] ?? null) ? $bf['customLogic'] : null,
                    'icon' => is_string($bf['icon'] ?? null) ? $bf['icon'] : null,
                    'fields' => $this->remapFields(is_array($bf['fields'] ?? null) ? $bf['fields'] : [], $formIdMap, $warnings, $opts['preserveIds']),
                // An id that older versions allowed comes back with its form. An uploaded archive says
                // what it likes, so its ids are still held to the format.
                ], $opts['serverHeld'] && $newId === (string) $bf['id']);
                $created['forms'][] = ['id' => $newId, 'title' => (string) $bf['title']];
                $this->restoreScreenTrust($bf['customScreen'] ?? null, fn (string $trust, array $provenance) => $this->formService->setCustomScreenTrust($newId, $trust, $provenance), (bool) $opts['serverHeld']);
                // createForm's INSERT has no published_at column — restore it directly.
                if (!empty($bf['publishedAt']) && is_string($bf['publishedAt'])) {
                    $this->pdo->prepare('UPDATE forms SET published_at = :p, updated_at = updated_at WHERE id = :id')
                        ->execute(['p' => $bf['publishedAt'], 'id' => $newId]);
                }
            }

            // E2EE (plan §7): restore vault + per-form key/schema/manifest/grant rows
            // byte-for-byte (ids/epochs are baked into envelope AADs). Runs inside the
            // same transaction so a malformed encryption block rolls the import back.
            $this->restoreEncryptionRows($structure, $formIdMap, $userId, (bool) $opts['serverHeld']);

            foreach ($structure['apps'] as $ba) {
                CustomLogicSanitizer::assertSupportedLanguages($ba['customLogic'] ?? null); // as for forms
                $settings = is_array($ba['settings'] ?? null) ? $ba['settings'] : [];
                $defaultRoleName = is_string($settings['defaultRoleName'] ?? null) ? $settings['defaultRoleName'] : null;
                unset($settings['defaultRoleName'], $settings['defaultRoleId']);
                if (!$opts['serverHeld']) {
                    unset(
                        $settings['nativeTableBinding'],
                        $settings['sharedDatabaseAppId'],
                        $settings['linkedSoftnAppId'],
                        $settings['companionSoftnPackSlug'],
                        $settings['sourceProtected'],
                        $settings['marketplaceCatalogId'],
                        $settings['marketplaceSlug'],
                        $settings['marketplaceLicenseId']
                    );
                }
                $settings = $this->deepRemapIds($settings, $formIdMap);

                $appPayload = [
                    'name' => (string) $ba['name'],
                    'description' => is_string($ba['description'] ?? null) ? $ba['description'] : null,
                    'logoUrl' => is_string($ba['logoUrl'] ?? null) ? $ba['logoUrl'] : null,
                    'settings' => $settings,
                    'theme' => is_array($ba['theme'] ?? null) ? $ba['theme'] : [],
                    'navConfig' => $this->deepRemapIds(is_array($ba['navConfig'] ?? null) ? $ba['navConfig'] : [], $formIdMap),
                    'customScreen' => is_array($ba['customScreen'] ?? null) ? $this->deepRemapIds($ba['customScreen'], $formIdMap) : null,
                    'customLogic' => is_array($ba['customLogic'] ?? null) ? $ba['customLogic'] : null,
                ];
                if ($opts['preserveIds']) {
                    $origAppId = (string) $ba['id'];
                    $exists = $this->pdo->prepare('SELECT 1 FROM apps WHERE id = :id');
                    $exists->execute(['id' => $origAppId]);
                    if ($exists->fetchColumn() === false) {
                        $appPayload['id'] = $origAppId;
                    } else {
                        $warnings[] = "App '{$ba['name']}' could not keep its original id (still in use) — restored as a copy.";
                    }
                    if (is_string($ba['slug'] ?? null) && $ba['slug'] !== '') {
                        $appPayload['slug'] = $ba['slug']; // createApp regenerates when taken
                    }
                }
                $app = $this->appService->createApp($appPayload, $userId);
                $newAppId = (string) $app['id'];
                $created['apps'][] = ['id' => $newAppId, 'name' => (string) $ba['name']];
                $this->restoreScreenTrust($ba['customScreen'] ?? null, fn (string $trust, array $provenance) => $this->appService->setCustomScreenTrust($newAppId, $trust, $provenance), (bool) $opts['serverHeld']);

                $memberForms = is_array($ba['forms'] ?? null) ? $ba['forms'] : [];
                usort($memberForms, static fn ($a, $b) => ($a['sortOrder'] ?? 0) <=> ($b['sortOrder'] ?? 0));
                foreach ($memberForms as $af) {
                    $oldFormId = (string) ($af['formId'] ?? '');
                    $newFormId = $formIdMap[$oldFormId] ?? null;
                    if ($newFormId === null && $opts['attachExistingForms'] && $this->ownedFormExists($oldFormId, $userId)) {
                        // App snapshots don't carry member forms (they survive an app
                        // delete) — re-attach the caller's surviving form directly.
                        $newFormId = $oldFormId;
                        $attachedForms[$oldFormId] = true;
                    }
                    if ($newFormId === null) {
                        $warnings[] = "App '{$ba['name']}' referenced a form that isn't in the backup — membership skipped.";
                        continue;
                    }
                    $this->appService->addFormToApp($newAppId, $newFormId, is_string($af['displayName'] ?? null) ? $af['displayName'] : null);
                    $this->appService->updateAppForm($newAppId, $newFormId, [
                        'isVisible' => (bool) ($af['isVisible'] ?? true),
                        // af.settings round-trips verbatim (it may carry packFormId machine keys).
                        'settings' => is_array($af['settings'] ?? null) ? $af['settings'] : [],
                    ]);
                }

                // Roles: system roles (Admin/Member) get permission overlays on the ones
                // createApp made; custom roles are recreated. Owner is never in a backup.
                $sysRolesByName = null;
                foreach (is_array($ba['roles'] ?? null) ? $ba['roles'] : [] as $br) {
                    $permissions = [];
                    foreach (is_array($br['permissions'] ?? null) ? $br['permissions'] : [] as $perm) {
                        $pf = $perm['formId'] ?? null;
                        if ($pf !== null) {
                            $mapped = $formIdMap[(string) $pf] ?? null;
                            if ($mapped === null && $opts['attachExistingForms'] && $this->ownedFormExists((string) $pf, $userId)) {
                                $mapped = (string) $pf; // grant on a surviving re-attached form
                            }
                            if ($mapped === null) {
                                continue; // permission on a form outside the backup
                            }
                            $permissions[] = ['formId' => $mapped, 'permission' => $perm['permission']];
                        } else {
                            $permissions[] = ['formId' => null, 'permission' => $perm['permission']];
                        }
                    }
                    if (!empty($br['system'])) {
                        if ($sysRolesByName === null) {
                            $sysRolesByName = [];
                            foreach ($this->appUserService->getRoles($newAppId) as $sr) {
                                if (!empty($sr['isSystem'])) {
                                    $sysRolesByName[$sr['name']] = $sr;
                                }
                            }
                        }
                        $target = $sysRolesByName[$br['name'] ?? ''] ?? null;
                        if ($target && ($target['name'] ?? '') !== 'Owner' && !empty($permissions)) {
                            $this->appUserService->setRolePermissions($target['id'], $permissions, true);
                            $this->appUserService->setConnectorGrants($target['id'], $permissions, true);
                        }
                        continue;
                    }
                    $role = $this->appUserService->createRole($newAppId, [
                        'name' => (string) ($br['name'] ?? 'Role'),
                        'description' => is_string($br['description'] ?? null) ? $br['description'] : null,
                    ]);
                    if (!empty($permissions)) {
                        $this->appUserService->setRolePermissions($role['id'], $permissions, true);
                        $this->appUserService->setConnectorGrants($role['id'], $permissions, true);
                    }
                }

                if ($defaultRoleName !== null && $defaultRoleName !== '') {
                    foreach ($this->appUserService->getRoles($newAppId) as $rn) {
                        if (($rn['name'] ?? null) === $defaultRoleName) {
                            $settings['defaultRoleId'] = $rn['id'];
                            $this->appService->updateApp($newAppId, ['settings' => $settings]);
                            break;
                        }
                    }
                }

                if (!empty($ba['reports']) && is_array($ba['reports'])) {
                    $this->appService->updateApp($newAppId, ['reports' => $this->deepRemapIds($ba['reports'], $formIdMap)]);
                }
                if (($ba['status'] ?? null) === 'published') {
                    $this->appService->updateApp($newAppId, ['status' => 'published']);
                }

                // Remember the app id mapping for flows/bindings.
                $appIdMap[(string) $ba['id']] = $newAppId;
            }
            $appIdMap ??= [];

            // Form-kind trash snapshots carry the form's app memberships
            // (app_forms rows cascade-died with the form) — re-attach the restored
            // form to its SURVIVING apps. Cleanup is free: deleting the restored
            // form cascades these rows, so compensation needs no extra tracking.
            if ($opts['attachExistingApps'] && is_array($structure['trash']['appMemberships'] ?? null)) {
                $origFormId = (string) ($structure['trash']['originalId'] ?? '');
                $restoredFormId = $formIdMap[$origFormId] ?? null;
                foreach ($restoredFormId === null ? [] : $structure['trash']['appMemberships'] as $m) {
                    $memberAppId = (string) ($m['appId'] ?? '');
                    if ($memberAppId === '' || !$this->ownedAppExists($memberAppId, $userId)) {
                        $warnings[] = 'The form was in an app that no longer exists — that app membership was skipped.';
                        continue;
                    }
                    try {
                        $this->appService->addFormToApp($memberAppId, $restoredFormId, is_string($m['displayName'] ?? null) ? $m['displayName'] : null);
                        $this->appService->updateAppForm($memberAppId, $restoredFormId, [
                            'isVisible' => (bool) ($m['isVisible'] ?? true),
                            'settings' => is_array($m['settings'] ?? null) ? $m['settings'] : [],
                        ]);
                    } catch (\Throwable $e) {
                        $warnings[] = 'Could not re-attach the form to one of its apps: ' . $e->getMessage();
                    }
                }
            }

            // Flows: app flows into their new apps; workspace flows with slug dedupe
            // (assertWorkspaceSlugFree throws on a duplicate — a re-import must not fail).
            $flowsCreated = 0;
            $flowSlugMap = [];
            $existingWs = array_map(static fn (array $f) => $f['slug'], $this->flowService->listWorkspaceFlows($userId));
            foreach ($structure['flows'] as $bfl) {
                $data = [
                    'name' => (string) ($bfl['name'] ?? ($bfl['slug'] ?? 'Flow')),
                    'slug' => $bfl['slug'] ?? null,
                    'description' => is_string($bfl['description'] ?? null) ? $bfl['description'] : null,
                    'flowJson' => $this->deepRemapIds(is_array($bfl['flowJson'] ?? null) ? $bfl['flowJson'] : ['nodes' => [], 'edges' => []], $formIdMap),
                    'inputSchema' => is_array($bfl['inputSchema'] ?? null) ? $bfl['inputSchema'] : null,
                    'outputSchema' => is_array($bfl['outputSchema'] ?? null) ? $bfl['outputSchema'] : null,
                    'nodeCapabilities' => is_array($bfl['nodeCapabilities'] ?? null) ? $bfl['nodeCapabilities'] : null,
                    'enabled' => (bool) ($bfl['enabled'] ?? true),
                ];
                if ($opts['preserveIds'] && is_string($bfl['id'] ?? null) && $bfl['id'] !== '' && !$this->flowExists((string) $bfl['id'])) {
                    $data['id'] = (string) $bfl['id'];
                }
                $oldAppId = $bfl['appId'] ?? null;
                if ($oldAppId !== null) {
                    $intoExistingApp = false;
                    $newAppId = $appIdMap[(string) $oldAppId] ?? null;
                    if ($newAppId === null && $opts['attachExistingApps']) {
                        if (!$this->ownedAppExists((string) $oldAppId, $userId)) {
                            throw new \RuntimeException("Flow '{$data['name']}' belongs to an app that no longer exists. Restore the app from the recycle bin first, then this flow.");
                        }
                        $newAppId = (string) $oldAppId;
                        $intoExistingApp = true;
                    }
                    if ($newAppId === null) {
                        $warnings[] = "Flow '{$data['name']}' referenced an app that isn't in the backup — skipped.";
                        continue;
                    }
                    try {
                        $flow = $this->flowService->createFlow($newAppId, $userId, $data);
                    } catch (\InvalidArgumentException $e) {
                        if (!str_contains($e->getMessage(), 'already exists')) {
                            throw $e;
                        }
                        // Slug collision inside the surviving app — one retry, suffixed.
                        $data['slug'] = FlowService::sanitizeSlug(((string) ($data['slug'] ?? $data['name'])) . '-restored');
                        $flow = $this->flowService->createFlow($newAppId, $userId, $data);
                    }
                    if ($intoExistingApp) {
                        // Created into a PRE-EXISTING app: the created app's cascade
                        // won't clean it up, so compensation must delete it directly.
                        $created['appFlows'][] = ['appId' => $newAppId, 'flowId' => (string) $flow['id']];
                    }
                } else {
                    $slug = FlowService::sanitizeSlug($data['slug'] ?? $data['name']);
                    $final = $slug;
                    for ($n = 2; in_array($final, $existingWs, true); $n++) {
                        $final = FlowService::sanitizeSlug($slug . '-' . $n);
                    }
                    $existingWs[] = $final;
                    $flowSlugMap[$slug] = $final;
                    $data['slug'] = $final;
                    $wf = $this->flowService->createWorkspaceFlow($userId, $data);
                    $created['workspaceFlows'][] = (string) $wf['id'];
                }
                $flowsCreated++;
            }

            $bindingsCreated = 0;
            foreach ($structure['appBindings'] as $bb) {
                $oldBindingAppId = (string) ($bb['appId'] ?? '');
                $newAppId = $appIdMap[$oldBindingAppId] ?? null;
                if ($newAppId === null && $opts['attachExistingApps'] && $this->ownedAppExists($oldBindingAppId, $userId)) {
                    $newAppId = $oldBindingAppId;
                }
                if ($newAppId === null) {
                    $warnings[] = 'A flow binding referenced an app that isn\'t in the backup — skipped.';
                    continue;
                }
                $data = $this->bindingData($bb, $formIdMap, $warnings, $opts['attachExistingForms'] ? $userId : null);
                $this->flowService->createBinding($newAppId, $data);
                $bindingsCreated++;
            }
            foreach ($structure['formBindings'] as $bb) {
                $oldBindingFormId = (string) ($bb['formId'] ?? '');
                $newFormId = $formIdMap[$oldBindingFormId] ?? null;
                if ($newFormId === null && $opts['attachExistingForms'] && $this->ownedFormExists($oldBindingFormId, $userId)) {
                    $newFormId = $oldBindingFormId;
                }
                if ($newFormId === null) {
                    $warnings[] = 'A form flow binding referenced a form that isn\'t in the backup — skipped.';
                    continue;
                }
                $data = $this->bindingData($bb, $formIdMap, $warnings, $opts['attachExistingForms'] ? $userId : null);
                // The workspace flow may have been renamed by the slug dedupe above.
                $data['flow'] = $flowSlugMap[(string) ($bb['flow'] ?? '')] ?? $bb['flow'];
                try {
                    $this->flowService->createFormBinding($userId, $newFormId, $data);
                    $bindingsCreated++;
                } catch (\InvalidArgumentException $e) {
                    if (!$opts['lenientFormBindings']) {
                        throw $e;
                    }
                    // Form-kind restore: the binding's workspace flow may itself be
                    // deleted — a warning, not a failed restore.
                    $warnings[] = "A flow binding could not be restored ({$e->getMessage()}) — if its flow is in the recycle bin, restore the flow first.";
                }
            }

            $this->pdo->commit();
            return [
                'formIdMap' => $formIdMap,
                'appIdMap' => $appIdMap,
                'flowSlugMap' => $flowSlugMap,
                'flowsCreated' => $flowsCreated,
                'bindingsCreated' => $bindingsCreated,
                'attachedForms' => array_keys($attachedForms),
            ];
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            // MySQL rolled back, but createForm made per-form SQLite files — clean them.
            foreach ($created['forms'] as $f) {
                try {
                    $this->formService->deleteForm($f['id']);
                } catch (\Throwable $cleanupError) {
                    // best-effort
                }
            }
            $created = ['apps' => [], 'forms' => [], 'workspaceFlows' => [], 'appFlows' => []];
            // Typed E2EE refusals (import_remint_refused) keep their code + status.
            if ($e instanceof EncryptionRequestException) {
                throw $e;
            }
            throw $e instanceof \RuntimeException || $e instanceof \InvalidArgumentException
                ? new \RuntimeException('Backup import failed: ' . $e->getMessage(), 0, $e)
                : $e;
        }
    }

    /**
     * Common binding payload for createBinding/createFormBinding.
     * $attachOwnerId (restore mode): a binding scope on a form OUTSIDE the snapshot
     * re-attaches to that owner's surviving form instead of being cleared.
     */
    /**
     * E2EE import half (plan §7): re-insert the vault + per-form encryption rows
     * from the backup's `encryption` block, byte-for-byte. Rules:
     *  - only forms whose id was PRESERVED get their rows (a reminted id was
     *    already refused for private forms upstream; a stray block for one is skipped);
     *  - the vault is inserted only when the target account has none (an existing
     *    vault is never overwritten — it may be newer);
     *  - per-form rows are inserted only when NO form_encryption row exists yet —
     *    a trash-restore finds its parked rows already present, and TrashService
     *    flips their state back; a clean restore inserts everything;
     *  - 'trashed' states from the backup map back to 'active' (a restored form is live).
     * Malformed base64 fails the whole import (the encryption block is integrity-critical).
     *
     * @param array<string,mixed> $structure
     * @param array<string,string> $formIdMap
     */
    private function restoreEncryptionRows(array $structure, array $formIdMap, string $userId, bool $serverHeld = false): void
    {
        $block = $structure['encryption'] ?? null;
        if (!is_array($block)) {
            return; // pre-E2EE backup — nothing to restore
        }

        $vault = $block['vault'] ?? null;
        $formsBlock = is_array($block['forms'] ?? null) ? $block['forms'] : [];
        if (!is_array($vault) && $formsBlock === []) {
            return;
        }

        // If the backup carries no private forms and the target account already has a vault
        // (e.g. a Data Node owner restoring a plain form), INSERT IGNORE would be a no-op.
        if ($formsBlock === [] && is_array($vault)) {
            $hasVaultStmt = $this->pdo->prepare('SELECT 1 FROM user_vaults WHERE user_id = :u');
            $hasVaultStmt->execute(['u' => $userId]);
            if ($hasVaultStmt->fetchColumn() !== false) {
                return;
            }
        }

        if (!$serverHeld) {
            if (array_key_exists('privateForms', $this->config)) {
                $privateFormsEnabled = (bool) $this->config['privateForms'];
            } else {
                $envPrivate = \FormLogic\Support\Environment::get('PRIVATE_FORMS');
                // Mirror VaultController / FormEncryptionController defaults:
                // production wiring (public/index.php) always injects config['privateForms'],
                // while an explicit PRIVATE_FORMS env var overrides when set; direct test
                // instantiations with empty config default to enabled.
                $privateFormsEnabled = $envPrivate !== null && $envPrivate !== ''
                    ? filter_var($envPrivate, FILTER_VALIDATE_BOOLEAN)
                    : true;
            }
            if (!$privateFormsEnabled) {
                throw new EncryptionRequestException(
                    'private_forms_disabled',
                    'Private forms (end-to-end encryption) are disabled on this server.',
                    403
                );
            }
        }

        $b64 = static function (mixed $value, string $field): string {
            if (!is_string($value)) {
                throw new \RuntimeException("Backup encryption block is malformed ({$field})");
            }
            $decoded = base64_decode($value, true);
            if ($decoded === false) {
                throw new \RuntimeException("Backup encryption block has invalid base64 ({$field})");
            }
            return $decoded;
        };

        if (is_array($vault)) {
            $kdf = (string) ($vault['kdf'] ?? '');
            $ops = (int) ($vault['kdfOpslimit'] ?? 0);
            $mem = (int) ($vault['kdfMemlimit'] ?? 0);
            $salt = $b64($vault['kdfSalt'] ?? null, 'vault.kdfSalt');
            $umk = $b64($vault['wrappedUmk'] ?? null, 'vault.wrappedUmk');
            $umkRec = ($vault['wrappedUmkRecovery'] ?? null) !== null ? $b64($vault['wrappedUmkRecovery'], 'vault.wrappedUmkRecovery') : null;
            $bundle = $b64($vault['encKeyBundle'] ?? null, 'vault.encKeyBundle');
            $xpkStr = (string) ($vault['x25519Pk'] ?? '');
            $edpkStr = (string) ($vault['ed25519Pk'] ?? '');
            $xpkRaw = $b64($xpkStr, 'vault.x25519Pk');
            $edpkRaw = $b64($edpkStr, 'vault.ed25519Pk');

            if (!$serverHeld) {
                if ($kdf !== VaultService::KDF
                    || $ops < VaultService::MIN_OPSLIMIT || $ops > VaultService::MAX_OPSLIMIT
                    || $mem < VaultService::MIN_MEMLIMIT || $mem > VaultService::MAX_MEMLIMIT
                    || strlen($salt) !== VaultService::SALT_BYTES
                    || strlen($umk) !== VaultService::WRAPPED_UMK_BYTES
                    || ($umkRec !== null && strlen($umkRec) !== VaultService::WRAPPED_UMK_BYTES)
                    || strlen($bundle) < VaultService::MIN_KEY_BUNDLE_BYTES || strlen($bundle) > VaultService::MAX_KEY_BUNDLE_BYTES
                    || strlen($xpkRaw) !== VaultService::PUBLIC_KEY_BYTES || base64_encode($xpkRaw) !== $xpkStr
                    || strlen($edpkRaw) !== VaultService::PUBLIC_KEY_BYTES || base64_encode($edpkRaw) !== $edpkStr
                    || (int) ($vault['version'] ?? 1) < 1) {
                    throw new EncryptionRequestException('vault_invalid', 'Backup vault parameters failed validation.', 400);
                }
            }

            $this->pdo->prepare("
                INSERT IGNORE INTO user_vaults
                    (user_id, version, kdf, kdf_salt, kdf_memlimit, kdf_opslimit,
                     wrapped_umk, wrapped_umk_recovery, enc_key_bundle, x25519_pk, ed25519_pk,
                     created_at, updated_at)
                VALUES
                    (:u, :version, :kdf, :salt, :mem, :ops, :umk, :umk_rec, :bundle, :xpk, :edpk, :now, :now2)
            ")->execute([
                'u' => $userId,
                'version' => max(1, (int) ($vault['version'] ?? 1)),
                'kdf' => $kdf !== '' ? $kdf : VaultService::KDF,
                'salt' => $salt,
                'mem' => $mem,
                'ops' => $ops,
                'umk' => $umk,
                'umk_rec' => $umkRec,
                'bundle' => $bundle,
                'xpk' => $xpkStr,
                'edpk' => $edpkStr,
                'now' => date('Y-m-d H:i:s'),
                'now2' => date('Y-m-d H:i:s'),
            ]);
        }

        // Resolve authoritative vault public keys for the target account (for Ed25519 verification on untrusted uploads).
        $vaultStmt = $this->pdo->prepare('SELECT x25519_pk, ed25519_pk FROM user_vaults WHERE user_id = :u');
        $vaultStmt->execute(['u' => $userId]);
        $vaultRow = $vaultStmt->fetch(PDO::FETCH_ASSOC);
        $userEdPkB64 = is_array($vaultRow) ? (string) ($vaultRow['ed25519_pk'] ?? '') : '';
        $userXPkB64 = is_array($vaultRow) ? (string) ($vaultRow['x25519_pk'] ?? '') : '';
        $userEdPkRaw = $userEdPkB64 !== '' ? base64_decode($userEdPkB64, true) : false;
        $userXPkRaw = $userXPkB64 !== '' ? base64_decode($userXPkB64, true) : false;
        $userSignerKeyId = is_string($userEdPkRaw) && strlen($userEdPkRaw) === 32 ? substr(hash('sha256', $userEdPkRaw), 0, 16) : '';

        // Index forms, apps, webhooks, and bindings in backup for §9.1 structural enforcement on untrusted uploads.
        $formsById = [];
        foreach (is_array($structure['forms'] ?? null) ? $structure['forms'] : [] as $bf) {
            if (is_array($bf) && is_string($bf['id'] ?? null)) {
                $formsById[$bf['id']] = $bf;
            }
        }
        $attachedFormIds = [];
        foreach (is_array($structure['apps'] ?? null) ? $structure['apps'] : [] as $ba) {
            if (!is_array($ba)) continue;
            foreach (is_array($ba['forms'] ?? null) ? $ba['forms'] : [] as $af) {
                if (is_array($af) && is_string($af['formId'] ?? null)) $attachedFormIds[$af['formId']] = true;
            }
            foreach (is_array($ba['navConfig'] ?? null) ? $ba['navConfig'] : [] as $nav) {
                if (is_array($nav) && is_string($nav['formId'] ?? null)) $attachedFormIds[$nav['formId']] = true;
            }
        }
        $webhookFormIds = [];
        foreach (is_array($structure['webhooks'] ?? null) ? $structure['webhooks'] : [] as $wh) {
            if (is_array($wh) && is_string($wh['formId'] ?? null)) $webhookFormIds[$wh['formId']] = true;
        }
        $bindingFormIds = [];
        foreach (['bindings', 'formBindings', 'appBindings'] as $bKey) {
            foreach (is_array($structure[$bKey] ?? null) ? $structure[$bKey] : [] as $bb) {
                if (is_array($bb) && is_string($bb['formId'] ?? null) && $bb['formId'] !== '') {
                    $bindingFormIds[$bb['formId']] = true;
                }
            }
        }
        $referenceBlobs = [];
        foreach (is_array($structure['flows'] ?? null) ? $structure['flows'] : [] as $fl) {
            if (is_array($fl) && isset($fl['flowJson'])) {
                $blob = is_string($fl['flowJson']) ? $fl['flowJson'] : json_encode($fl['flowJson']);
                if (is_string($blob) && $blob !== '') $referenceBlobs[] = $blob;
            }
        }
        foreach (is_array($structure['appBindings'] ?? null) ? $structure['appBindings'] : [] as $bb) {
            if (!is_array($bb)) continue;
            foreach (['inputMap', 'outputActions', 'inputMapJson', 'outputActionsJson'] as $k) {
                if (!isset($bb[$k])) continue;
                $blob = is_string($bb[$k]) ? $bb[$k] : json_encode($bb[$k]);
                if (is_string($blob) && $blob !== '') $referenceBlobs[] = $blob;
            }
        }
        foreach (is_array($structure['apps'] ?? null) ? $structure['apps'] : [] as $ba) {
            if (!is_array($ba)) continue;
            foreach (['reports', 'customScreen'] as $k) {
                if (!isset($ba[$k]) || $ba[$k] === null || $ba[$k] === [] || $ba[$k] === '') continue;
                $blob = is_string($ba[$k]) ? $ba[$k] : json_encode($ba[$k]);
                if (is_string($blob) && $blob !== '' && $blob !== '[]' && $blob !== '{}') $referenceBlobs[] = $blob;
            }
        }

        $now = date('Y-m-d H:i:s');
        $active = static fn (string $state): string => $state === 'trashed' ? 'active' : $state;
        $blockedFieldTypes = ['linked_record', 'file_upload', 'camera'];
        foreach ($formsBlock as $oldFormId => $fb) {
            $oldFormId = (string) $oldFormId;
            $formId = $formIdMap[$oldFormId] ?? null;
            if ($formId === null || $formId !== $oldFormId || !is_array($fb)) {
                continue; // only id-preserved forms restore encryption rows
            }
            $exists = $this->pdo->prepare('SELECT 1 FROM form_encryption WHERE form_id = :f');
            $exists->execute(['f' => $formId]);
            if ($exists->fetchColumn() !== false) {
                continue; // parked rows from trash — TrashService flips them back
            }

            if (!$serverHeld) {
                if (!is_string($userEdPkRaw) || strlen($userEdPkRaw) !== 32 || !is_string($userXPkRaw) || strlen($userXPkRaw) !== 32 || !function_exists('sodium_crypto_sign_verify_detached')) {
                    throw new EncryptionRequestException('vault_required', 'A valid vault is required to restore private forms.', 400);
                }
                $formMeta = $formsById[$oldFormId] ?? null;
                if (!is_array($formMeta) || isset($attachedFormIds[$oldFormId]) || isset($webhookFormIds[$oldFormId]) || isset($bindingFormIds[$oldFormId])) {
                    throw new EncryptionRequestException('private_form_invalid', 'Private forms in uploaded backups must be standalone with no app, webhook, or flow bindings.', 400);
                }
                foreach ($referenceBlobs as $blob) {
                    if ($oldFormId !== '' && str_contains($blob, $oldFormId)) {
                        throw new EncryptionRequestException('private_form_invalid', 'Private forms in uploaded backups cannot be referenced by flows, bindings, reports, or app screens.', 400);
                    }
                }
                if (!empty($formMeta['customScreen'])) {
                    throw new EncryptionRequestException('private_form_invalid', 'Private forms cannot carry a custom screen.', 400);
                }
                foreach (is_array($formMeta['fields'] ?? null) ? $formMeta['fields'] : [] as $field) {
                    if (is_array($field) && in_array((string) ($field['type'] ?? ''), $blockedFieldTypes, true)) {
                        throw new EncryptionRequestException('private_form_invalid', 'Private form contains an unsupported field type.', 400);
                    }
                }
            }

            $enc = is_array($fb['encryption'] ?? null) ? $fb['encryption'] : [];
            $encState = $active((string) ($enc['state'] ?? 'active'));
            if (!$serverHeld && !in_array($encState, ['active', 'enabling'], true)) {
                throw new EncryptionRequestException('encryption_payload_invalid', 'Invalid form encryption state in backup.', 400);
            }
            $this->pdo->prepare("
                INSERT INTO form_encryption (form_id, mode, current_ingest_epoch, current_fk_epoch, state, enabled_by, enabled_at)
                VALUES (:f, 'private', :ie, :fe, :state, :by, :at)
            ")->execute([
                'f' => $formId,
                'ie' => max(1, (int) ($enc['currentIngestEpoch'] ?? 1)),
                'fe' => max(1, (int) ($enc['currentFkEpoch'] ?? 1)),
                'state' => $encState,
                // Always bind ownership to the target user on untrusted uploads.
                'by' => $serverHeld ? (string) ($enc['enabledBy'] ?? $userId) : $userId,
                'at' => $enc['enabledAt'] ?? $now,
            ]);

            $verifiedSchemas = [];
            foreach (is_array($fb['schemaVersions'] ?? null) ? $fb['schemaVersions'] : [] as $r) {
                $schemaJson = $b64($r['schemaJsonB64'] ?? null, 'schemaVersions.schemaJsonB64');
                $schemaHash = (string) ($r['schemaHash'] ?? '');
                $version = (int) ($r['version'] ?? 0);
                if (!$serverHeld) {
                    if ($version < 1 || !preg_match('/^[0-9a-f]{64}$/', $schemaHash) || !hash_equals(hash('sha256', $schemaJson), $schemaHash)) {
                        throw new EncryptionRequestException('manifest_invalid', 'Restored schema version hash mismatch.', 400);
                    }
                }
                $verifiedSchemas[$version] = $schemaHash;
                $this->pdo->prepare("
                    INSERT INTO form_schema_versions (id, form_id, version, schema_json, schema_hash, created_at)
                    VALUES (:id, :f, :v, :json, :hash, :at)
                ")->execute([
                    'id' => (string) ($r['id'] ?? ''),
                    'f' => $formId,
                    'v' => $version,
                    'json' => $schemaJson,
                    'hash' => $schemaHash,
                    'at' => $r['createdAt'] ?? $now,
                ]);
            }

            $ingestionKeysById = [];
            foreach (is_array($fb['ingestionKeys'] ?? null) ? $fb['ingestionKeys'] : [] as $r) {
                $keyId = (string) ($r['id'] ?? '');
                $epoch = (int) ($r['epoch'] ?? 0);
                $pkB64 = (string) ($r['publicKey'] ?? '');
                $skRaw = $b64($r['wrappedSecret'] ?? null, 'ingestionKeys.wrappedSecret');
                $kState = $active((string) ($r['state'] ?? 'active'));
                if (!$serverHeld) {
                    $pkRaw = base64_decode($pkB64, true);
                    if ($epoch < 1 || $pkRaw === false || strlen($pkRaw) !== 32 || base64_encode($pkRaw) !== $pkB64
                        || strlen($skRaw) !== FormEncryptionService::WRAPPED_INGESTION_SECRET_BYTES || !in_array($kState, ['active', 'retiring', 'retired'], true)) {
                        throw new EncryptionRequestException('encryption_payload_invalid', 'Restored ingestion key is invalid.', 400);
                    }
                }
                $ingestionKeysById[$keyId] = ['epoch' => $epoch, 'publicKey' => $pkB64];
                $this->pdo->prepare("
                    INSERT INTO form_ingestion_keys (id, form_id, epoch, public_key, wrapped_secret, fk_epoch, state, accept_until, created_at)
                    VALUES (:id, :f, :e, :pk, :sk, :fe, :state, :until, :at)
                ")->execute([
                    'id' => $keyId,
                    'f' => $formId,
                    'e' => $epoch,
                    'pk' => $pkB64,
                    'sk' => $skRaw,
                    'fe' => max(1, (int) ($r['fkEpoch'] ?? 1)),
                    'state' => $kState,
                    'until' => $r['acceptUntil'] ?? null,
                    'at' => $r['createdAt'] ?? $now,
                ]);
            }

            $manifestsList = is_array($fb['manifests'] ?? null) ? $fb['manifests'] : [];
            if (!$serverHeld && $manifestsList === []) {
                throw new EncryptionRequestException('manifest_invalid', 'Private form backup is missing signed manifests.', 400);
            }
            foreach ($manifestsList as $r) {
                $keyId = (string) ($r['keyId'] ?? '');
                $ingestEpoch = (int) ($r['ingestEpoch'] ?? 0);
                $sv = (int) ($r['schemaVersion'] ?? 0);
                $hash = (string) ($r['schemaHash'] ?? '');
                $content = (string) ($r['contentSuite'] ?? '');
                $wrap = (string) ($r['wrapSuite'] ?? '');
                $skid = (string) ($r['signerKeyId'] ?? '');
                $spk = (string) ($r['signerPk'] ?? '');
                $signedBytes = $b64($r['signedBytesB64'] ?? null, 'manifests.signedBytesB64');
                $sig = $b64($r['signature'] ?? null, 'manifests.signature');
                $exp = $r['expiresAt'] ?? null;

                if (!$serverHeld) {
                    $ik = $ingestionKeysById[$keyId] ?? null;
                    if ($ik === null || $ik['epoch'] !== $ingestEpoch
                        || ($verifiedSchemas[$sv] ?? null) !== $hash
                        || $content !== EnvelopeValidator::CONTENT_SUITE
                        || $wrap !== EnvelopeValidator::WRAP_SUITE
                        || $spk !== $userEdPkB64
                        || $skid !== $userSignerKeyId
                        || strlen($sig) !== 64) {
                        throw new EncryptionRequestException('manifest_invalid', 'Restored manifest metadata failed verification.', 400);
                    }
                    $expectedCanonical = 'flmanifest:1|' . $formId . '|' . $keyId . '|' . $ingestEpoch . '|' . $ik['publicKey']
                        . '|' . EnvelopeValidator::CONTENT_SUITE . '|' . EnvelopeValidator::WRAP_SUITE
                        . '|' . $sv . '|' . $hash . '|' . $skid . '|' . (is_string($exp) && $exp !== '' ? $exp : '-');
                    if ($signedBytes !== $expectedCanonical || !sodium_crypto_sign_verify_detached($sig, $signedBytes, $userEdPkRaw)) {
                        throw new EncryptionRequestException('manifest_invalid', 'Restored manifest Ed25519 signature verification failed.', 400);
                    }
                }

                $this->pdo->prepare("
                    INSERT INTO form_manifests
                        (id, form_id, manifest_seq, key_id, ingest_epoch, schema_version, schema_hash,
                         content_suite, wrap_suite, signer_key_id, signer_pk, signed_bytes, signature,
                         created_at, expires_at, superseded_at)
                    VALUES
                        (:id, :f, :seq, :key, :epoch, :sv, :hash, :content, :wrap, :skid, :spk, :bytes, :sig, :at, :exp, :sup)
                ")->execute([
                    'id' => (string) ($r['id'] ?? ''),
                    'f' => $formId,
                    'seq' => (int) ($r['manifestSeq'] ?? 0),
                    'key' => $keyId,
                    'epoch' => $ingestEpoch,
                    'sv' => $sv,
                    'hash' => $hash,
                    'content' => $content,
                    'wrap' => $wrap,
                    'skid' => $skid,
                    'spk' => $spk,
                    'bytes' => $signedBytes,
                    'sig' => $sig,
                    'at' => $r['createdAt'] ?? $now,
                    'exp' => $exp,
                    'sup' => $r['supersededAt'] ?? null,
                ]);
            }

            $grantsList = is_array($fb['grants'] ?? null) ? $fb['grants'] : [];
            if (!$serverHeld && $grantsList === []) {
                throw new EncryptionRequestException('grant_invalid', 'Private form backup is missing owner key grants.', 400);
            }
            foreach ($grantsList as $r) {
                $grantId = (string) ($r['id'] ?? '');
                $fkEpoch = (int) ($r['fkEpoch'] ?? 1);
                $wk = $b64($r['wrappedKey'] ?? null, 'grants.wrappedKey');
                $wrap = (string) ($r['wrapSuite'] ?? '');
                $role = (string) ($r['role'] ?? 'owner');
                $gkid = (string) ($r['grantorKeyId'] ?? '');
                $gpk = (string) ($r['granteePk'] ?? '');
                $sv = (int) ($r['sigVersion'] ?? 1);
                $sig = $b64($r['signature'] ?? null, 'grants.signature');
                $exp = $r['expiresAt'] ?? null;
                $gState = $active((string) ($r['state'] ?? 'active'));

                if (!$serverHeld) {
                    if ($grantId === '' || $fkEpoch < 1 || strlen($wk) !== 80 || strlen($sig) !== 64
                        || $wrap !== EnvelopeValidator::WRAP_SUITE || $role !== 'owner' || $sv !== 1
                        || $gkid !== $userSignerKeyId || $gpk !== $userXPkB64
                        || !in_array($gState, ['active', 'revoked'], true)) {
                        throw new EncryptionRequestException('grant_invalid', 'Restored key grant metadata failed verification.', 400);
                    }
                    $grantCanonical = 'flgrant:1|' . $grantId . '|' . $formId . '|' . $fkEpoch . '|' . $userId . '|' . $userId
                        . '|' . hash('sha256', $userXPkRaw) . '|' . hash('sha256', $wk)
                        . '|' . EnvelopeValidator::WRAP_SUITE . '|owner|' . (is_string($exp) && $exp !== '' ? $exp : '-');
                    if (!sodium_crypto_sign_verify_detached($sig, $grantCanonical, $userEdPkRaw)) {
                        throw new EncryptionRequestException('grant_invalid', 'Restored key grant Ed25519 signature verification failed.', 400);
                    }
                }

                $this->pdo->prepare("
                    INSERT INTO form_key_grants
                        (id, form_id, user_id, fk_epoch, wrapped_key, wrap_suite, role, grantor_user_id,
                         grantor_key_id, grantee_pk, sig_version, signature, expires_at, state, created_at)
                    VALUES
                        (:id, :f, :u, :fe, :wk, :wrap, :role, :gu, :gkid, :gpk, :sv, :sig, :exp, :state, :at)
                ")->execute([
                    'id' => $grantId,
                    'f' => $formId,
                    'u' => $serverHeld ? (string) ($r['userId'] ?? $userId) : $userId,
                    'fe' => $fkEpoch,
                    'wk' => $wk,
                    'wrap' => $wrap,
                    'role' => $role,
                    'gu' => $serverHeld ? (string) ($r['grantorUserId'] ?? $userId) : $userId,
                    'gkid' => $gkid,
                    'gpk' => $gpk,
                    'sv' => $sv,
                    'sig' => $sig,
                    'exp' => $exp,
                    'state' => $gState,
                    'at' => $r['createdAt'] ?? $now,
                ]);
            }
        }
    }
    private function bindingData(array $bb, array $formIdMap, array &$warnings, ?string $attachOwnerId = null): array
    {
        $formId = null;
        $oldFormId = $bb['formId'] ?? null;
        if (is_string($oldFormId) && $oldFormId !== '') {
            $formId = $formIdMap[$oldFormId] ?? null;
            if ($formId === null && $attachOwnerId !== null && $this->ownedFormExists($oldFormId, $attachOwnerId)) {
                $formId = $oldFormId;
            }
            if ($formId === null) {
                $warnings[] = 'A flow binding was scoped to a form outside the backup — the scope was cleared.';
            }
        }
        return [
            'flow' => $bb['flow'] ?? null,
            'event' => $bb['event'] ?? null,
            'mode' => $bb['mode'] ?? null,
            'formId' => $formId,
            'connectorId' => $bb['connectorId'] ?? null,
            'condition' => $bb['condition'] ?? null,
            'inputMap' => $bb['inputMap'] ?? null,
            'outputActions' => is_array($bb['outputActions'] ?? null) ? $this->deepRemapIds($bb['outputActions'], $formIdMap) : null,
            'timeoutMs' => $bb['timeoutMs'] ?? null,
            'retryPolicy' => $bb['retryPolicy'] ?? null,
            'fallbackPolicy' => $bb['fallbackPolicy'] ?? null,
            'enabled' => (bool) ($bb['enabled'] ?? true),
            'sortOrder' => (int) ($bb['sortOrder'] ?? 0),
        ];
    }

    /**
     * Data phase: per form — remap linked answers through the backup-wide response-id
     * map, normalize (rewrites file urls to the new form id), restore in chunks; then
     * files; then the response_links pass (targets exist by then).
     *
     * @param array{formIdMap: array<string,string>} $maps
     * @return array{responses:int, files:int}
     */
    private function restoreRecords(array $structure, array $maps, array $stagedDbs, \ZipArchive $zip, array $entries, array &$warnings, bool $serverHeld = false): array
    {
        $formIdMap = $maps['formIdMap'];

        // Old field defs per form (they carry the OLD linked-record targets that
        // drive the answer remap) + new (remapped) fields for normalize/links.
        $oldFieldsByForm = [];
        $privateFormsByOldId = [];
        foreach ($structure['forms'] as $bf) {
            $fid = (string) $bf['id'];
            $oldFieldsByForm[$fid] = is_array($bf['fields'] ?? null) ? $bf['fields'] : [];
            if (($bf['encryption'] ?? null) === 'private') {
                $privateFormsByOldId[$fid] = true;
            }
        }
        $envelopeValidator = new EnvelopeValidator();

        // Pre-generate every response id (ids only — memory is 2 uuids per row).
        // A form that kept its ORIGINAL id keeps its original response ids too —
        // the response_metadata PK rows cascade-deleted with the form, so they're
        // free, and surviving forms' linked_record answers still point at them.
        $responseIdMap = [];
        $inTable = [];
        $taken = $this->pdo->prepare('SELECT 1 FROM response_metadata WHERE id = ?');
        foreach ($stagedDbs as $oldFormId => $path) {
            $preserved = ($formIdMap[$oldFormId] ?? null) === $oldFormId;
            // One back in its app's table has its records there, as they are now.
            $inTable[$oldFormId] = $preserved && $this->tableRecords->binding((string) $oldFormId) !== null;
            $src = $this->openSqliteReadOnly($path);
            $responseIdMap[$oldFormId] = [];
            foreach ($src->query('SELECT id FROM responses')->fetchAll(PDO::FETCH_COLUMN) as $oldId) {
                $keepsId = $preserved;
                if ($keepsId && !$inTable[$oldFormId] && preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/i', (string) $oldId) !== 1) {
                    // The key of a row of an app's table ("5"), which another form's record can have too.
                    $taken->execute([(string) $oldId]);
                    $keepsId = strlen((string) $oldId) <= 36 && $taken->fetchColumn() === false;
                }
                $responseIdMap[$oldFormId][(string) $oldId] = $keepsId ? (string) $oldId : $this->generateUuid();
            }
            unset($src);
        }

        $responsesRestored = 0;
        $expectedLinks = [];
        foreach ($stagedDbs as $oldFormId => $path) {
            $newFormId = $formIdMap[$oldFormId];
            if ($inTable[$oldFormId]) {
                $held = (int) ($this->tableRecords->count($newFormId) ?: 0);
                $this->pdo->prepare('UPDATE forms SET response_count = ?, updated_at = updated_at WHERE id = ?')->execute([$held, $newFormId]);
                $responsesRestored += $held;
                continue;
            }
            $newFields = $this->formService->getForm($newFormId)['fields'] ?? [];

            // fieldId => old target form id, for the forms that link records.
            $linkedTargets = [];
            foreach ($oldFieldsByForm[$oldFormId] as $field) {
                if (($field['type'] ?? '') === 'linked_record' && is_string($field['properties']['targetFormId'] ?? null)) {
                    $linkedTargets[(string) $field['id']] = $field['properties']['targetFormId'];
                }
            }

            $src = $this->openSqliteReadOnly($path);
            $hasComputed = $this->sqliteHasTable($src, 'computed');
            $hasTags = $this->sqliteHasTable($src, 'tags');
            $expectedLinks[$newFormId] = 0;

            $isPrivateForm = isset($privateFormsByOldId[$oldFormId]);
            $acceptableManifests = [];
            if ($isPrivateForm && !$serverHeld) {
                $mStmt = $this->pdo->prepare('SELECT key_id, ingest_epoch, schema_version, schema_hash FROM form_manifests WHERE form_id = :f');
                $mStmt->execute(['f' => $newFormId]);
                foreach ($mStmt->fetchAll(PDO::FETCH_ASSOC) as $mrow) {
                    $acceptableManifests[] = [
                        'key_id' => (string) $mrow['key_id'],
                        'ingest_epoch' => (int) $mrow['ingest_epoch'],
                        'schema_version' => (int) $mrow['schema_version'],
                        'schema_hash' => (string) $mrow['schema_hash'],
                    ];
                }
            }

            for ($offset = 0; ; $offset += 500) {
                $rows = $src->query("SELECT id, answers, metadata, status, submitted_at, updated_at FROM responses ORDER BY rowid LIMIT 500 OFFSET {$offset}")
                    ->fetchAll(PDO::FETCH_ASSOC);
                if ($rows === []) {
                    break;
                }
                $oldIds = array_column($rows, 'id');
                $computedByResp = $hasComputed ? $this->childRows($src, 'computed', $oldIds, ['field_name', 'field_value', 'created_at']) : [];
                $tagsByResp = $hasTags ? $this->childRows($src, 'tags', $oldIds, ['tag', 'created_at']) : [];

                $chunk = [];
                foreach ($rows as $row) {
                    $oldId = (string) $row['id'];
                    $answers = json_decode((string) $row['answers'], true);
                    $answers = is_array($answers) ? $answers : [];

                    if ($isPrivateForm && !$serverHeld) {
                        $rev = isset($answers['rev']) && is_int($answers['rev']) && $answers['rev'] >= 1 ? $answers['rev'] : 1;
                        $check = $envelopeValidator->validateEnvelope($answers, $newFormId, $acceptableManifests, $rev > 1 ? $rev - 1 : null);
                        if (!$check['ok']) {
                            throw new EncryptionRequestException(
                                $check['code'] ?? 'envelope_invalid',
                                'Private form backup contains an invalid response envelope: ' . ($check['message'] ?? 'malformed'),
                                400
                            );
                        }
                        if (($answers['recordId'] ?? null) !== $responseIdMap[$oldFormId][$oldId]) {
                            throw new EncryptionRequestException('envelope_invalid', 'Private form envelope recordId does not match response id.', 400);
                        }
                    }

                    // Remap linked_record answers old→new response ids; values that
                    // don't map (dangling at export time) are dropped — they'd be
                    // stale foreign UUIDs in the fresh workspace.
                    foreach ($linkedTargets as $fieldId => $oldTarget) {
                        if (!isset($formIdMap[$oldTarget]) || !array_key_exists($fieldId, $answers)) {
                            continue; // target outside the backup → values left inert
                        }
                        $targetMap = $responseIdMap[$oldTarget] ?? [];
                        $value = $answers[$fieldId];
                        if (is_array($value)) {
                            $mapped = [];
                            foreach ($value as $v) {
                                if (is_string($v) && isset($targetMap[$v])) {
                                    $mapped[] = $targetMap[$v];
                                }
                            }
                            $answers[$fieldId] = $mapped;
                            $expectedLinks[$newFormId] += count($mapped);
                        } elseif (is_string($value)) {
                            $answers[$fieldId] = isset($targetMap[$value]) ? $targetMap[$value] : null;
                            if ($answers[$fieldId] !== null) {
                                $expectedLinks[$newFormId]++;
                            }
                        }
                    }

                    // Re-derives file urls for the NEW form id (same normalize every write path uses).
                    $answers = $this->responseService->normalizeAnswers($newFields, $answers, $newFormId);

                    $metadata = json_decode((string) ($row['metadata'] ?? '{}'), true);
                    $chunk[] = [
                        'id' => $responseIdMap[$oldFormId][$oldId],
                        'answers' => $answers,
                        // metadata (incl. submittedByUserId) is preserved verbatim: ids
                        // of members who don't exist here simply never match a scope
                        // filter, and same-account re-imports keep working.
                        'metadata' => is_array($metadata) ? $metadata : [],
                        'status' => (string) $row['status'],
                        'submittedAt' => (string) $row['submitted_at'],
                        'updatedAt' => (string) ($row['updated_at'] ?? $row['submitted_at']),
                        'computed' => array_map(static fn (array $c) => [
                            'name' => (string) $c['field_name'],
                            'rawValue' => (string) $c['field_value'],
                            'createdAt' => $c['created_at'] ?? null,
                        ], $computedByResp[$oldId] ?? []),
                        'tags' => array_map(static fn (array $t) => [
                            'tag' => (string) $t['tag'],
                            'createdAt' => $t['created_at'] ?? null,
                        ], $tagsByResp[$oldId] ?? []),
                    ];
                }
                $responsesRestored += $this->responseService->restoreResponses($newFormId, $chunk);
            }
            unset($src);
        }

        // Uploaded files → storage/uploads/<new form id>/ (stored names preserved;
        // answers already point at them via the normalize url rewrite).
        $filesRestored = 0;
        $idsByEntry = self::idsByEntry($structure['forms']);
        $uploadsCfg = is_array($this->config['uploads'] ?? null) ? $this->config['uploads'] : [];
        $maxUploadFileBytes = (int) ($uploadsCfg['maxFileSize'] ?? (10 * 1024 * 1024));
        // Refuse active web/executable payloads while preserving safe documents, images, and
        // plain-text attachments (served by FileController with Content-Disposition: attachment + nosniff).
        $disallowedUploadMimes = [
            'text/html',
            'application/xhtml+xml',
            'image/svg+xml',
            'text/xml',
            'application/xml',
            'text/x-php',
            'application/x-php',
            'application/x-httpd-php',
            'application/x-httpd-php-source',
            'application/javascript',
            'text/javascript',
            'application/x-javascript',
            'application/x-sh',
            'application/x-shellscript',
            'application/x-executable',
            'application/x-dosexec',
            'application/x-msdownload',
            'application/x-mach-binary',
            'application/x-elf',
            'application/java-archive',
        ];
        $disallowedUploadExts = [
            'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'pht', 'phtml', 'phps', 'phar',
            'html', 'htm', 'xhtml', 'shtml', 'shtm', 'svg', 'svgz', 'xml', 'xsl', 'xslt',
            'js', 'mjs', 'cjs', 'hta', 'vbs', 'exe', 'com', 'scr', 'msi', 'jar', 'swf',
            'sh', 'bash', 'bat', 'cmd', 'ps1', 'py', 'pl', 'rb', 'inc',
            'dll', 'asp', 'aspx', 'jsp', 'cgi', 'htaccess',
        ];
        $maxFormUploadBytes = 2 * 1024 * 1024 * 1024;
        $bytesPerForm = [];
        $finfo = !$serverHeld ? new \finfo(FILEINFO_MIME_TYPE) : null;
        foreach ($entries as $name => $sha) {
            if (!str_starts_with($name, 'files/')) {
                continue;
            }
            [, $entryId, $basename] = explode('/', $name, 3);
            $oldFormId = $idsByEntry[$entryId] ?? '';
            $newFormId = $formIdMap[$oldFormId] ?? null;
            if ($newFormId === null) {
                continue; // validateStructure guarantees this can't happen; belt and braces
            }
            if (!$serverHeld && isset($privateFormsByOldId[$oldFormId])) {
                throw new EncryptionRequestException('private_form_invalid', 'Private forms cannot carry uploaded files in backup archives.', 400);
            }
            $safeDirName = $this->sanitizeId($newFormId);
            if ($safeDirName === '') {
                throw new \RuntimeException('Invalid restored form id for file storage');
            }
            $dir = $this->uploadsPath . '/' . $safeDirName;
            if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
                throw new \RuntimeException('Could not create the uploads directory for a restored form');
            }
            $dest = $dir . '/' . $basename;
            $this->extractEntryStreaming($zip, $name, $dest);
            if (!$serverHeld) {
                $size = (int) (@filesize($dest) ?: 0);
                if ($size > $maxUploadFileBytes) {
                    @unlink($dest);
                    throw new \RuntimeException("Backup file {$basename} exceeds the maximum upload size.");
                }
                $bytesPerForm[$newFormId] = ($bytesPerForm[$newFormId] ?? 0) + $size;
                if ($bytesPerForm[$newFormId] > $maxFormUploadBytes) {
                    @unlink($dest);
                    throw new \RuntimeException('Restored files exceed the per-form storage limit.');
                }
                $mime = $finfo !== null ? strtolower((string) $finfo->file($dest)) : '';
                $ext = strtolower(pathinfo($basename, PATHINFO_EXTENSION));
                if (in_array($mime, $disallowedUploadMimes, true)
                    || in_array($ext, $disallowedUploadExts, true)) {
                    @unlink($dest);
                    throw new \RuntimeException("Backup file {$basename} has a disallowed type ({$mime}).");
                }
            }
            $filesRestored++;
        }

        // Links pass: every target row exists now, so response_links rebuilds fully.
        foreach ($stagedDbs as $oldFormId => $path) {
            $newFormId = $formIdMap[$oldFormId];
            $form = $this->formService->getForm($newFormId);
            $newFields = $form['fields'] ?? [];
            $hasLinks = false;
            foreach ($newFields as $field) {
                if (($field['type'] ?? '') === 'linked_record') {
                    $hasLinks = true;
                    break;
                }
            }
            if (!$hasLinks) {
                continue;
            }
            $this->syncFormLinks($newFormId, $newFields);
            $expected = $expectedLinks[$newFormId] ?? 0;
            if ($expected > 0) {
                $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM response_links WHERE source_form_id = :f');
                $countStmt->execute(['f' => $newFormId]);
                $actual = (int) $countStmt->fetchColumn();
                if ($actual < $expected) {
                    $warnings[] = "Restored form '" . ($form['title'] ?? $newFormId) . "': {$actual} of {$expected} record links could be rebuilt.";
                }
            }
        }

        return ['responses' => $responsesRestored, 'files' => $filesRestored];
    }

    /**
     * Full compensation after a data-phase failure: delete everything this import created.
     *
     * @param list<string> $keepStorageOf Apps whose storage this import did not create.
     */
    private function compensate(array $created, string $userId, array $keepStorageOf = []): void
    {
        foreach ($created['apps'] as $app) {
            try {
                // A native installation restored for this app (audit FL-02) has no
                // MySQL cascade — remove its storage explicitly (no-op when absent).
                if (!in_array($app['id'], $keepStorageOf, true)) {
                    $this->native->remove($app['id']);
                    HostedAppService::eraseStorage($app['id'], $this->hostedPath);
                }
            } catch (\Throwable $e) {
                $this->logger->warning('Backup import compensation: could not remove native app storage', ['appId' => $app['id'], 'error' => $e->getMessage()]);
            }
            try {
                $this->appService->deleteApp($app['id']);
            } catch (\Throwable $e) {
                $this->logger->warning('Backup import compensation: could not delete app', ['appId' => $app['id'], 'error' => $e->getMessage()]);
            }
        }
        foreach ($created['forms'] as $form) {
            try {
                // deleteForm cleans the sqlite db, uploads, response_metadata and
                // response_links; a failure leaves a durable store_ops record the
                // Doctor surfaces — log and continue, never mask the original error.
                $this->formService->deleteForm($form['id']);
            } catch (\Throwable $e) {
                $this->logger->warning('Backup import compensation: could not delete form', ['formId' => $form['id'], 'error' => $e->getMessage()]);
            }
        }
        foreach ($created['workspaceFlows'] as $flowId) {
            try {
                $this->flowService->deleteWorkspaceFlow($userId, $flowId);
            } catch (\Throwable $e) {
                $this->logger->warning('Backup import compensation: could not delete workspace flow', ['flowId' => $flowId, 'error' => $e->getMessage()]);
            }
        }
        // Flows restored INTO pre-existing apps (attachExistingApps) — the created
        // apps' cascades can't reach them. Their bindings cascade with the flow.
        foreach ($created['appFlows'] ?? [] as $af) {
            try {
                $this->flowService->deleteFlow($af['appId'], $af['flowId']);
            } catch (\Throwable $e) {
                $this->logger->warning('Backup import compensation: could not delete app flow', ['flowId' => $af['flowId'], 'error' => $e->getMessage()]);
            }
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Restore-mode helpers (recycle bin)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * An ORIGINAL form id can be re-claimed only when EVERY trace of it is gone:
     * no forms row, the per-form SQLite fully removed, no uploads directory, and
     * no pending form_delete store-op (a half-finished delete still owns the id —
     * its retry would wipe the restored data).
     */
    private function formIdIsFree(string $formId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM forms WHERE id = :id');
        $stmt->execute(['id' => $formId]);
        if ($stmt->fetchColumn() !== false) {
            return false;
        }
        if (!$this->sqlite->formDatabaseFullyRemoved($formId)) {
            return false;
        }
        // Mirrors FileStorageService::formFilesRemoved (not injected here).
        $safeId = $this->sanitizeId($formId);
        clearstatcache();
        if ($safeId !== '' && is_dir($this->uploadsPath . '/' . $safeId)) {
            return false;
        }
        $op = $this->pdo->prepare("SELECT 1 FROM store_ops WHERE entity_type = 'form' AND entity_id = :id AND op_type = 'form_delete' LIMIT 1");
        $op->execute(['id' => $formId]);
        return $op->fetchColumn() === false;
    }

    /**
     * Whether a form's keys are still here, parked with it in the recycle bin. Restored beside
     * them it would run with them parked, and the bin item's purge would then delete the keys of
     * the live form, with nothing left that can open its records.
     */
    private function holdsFormKeys(string $formId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM form_encryption WHERE form_id = :id LIMIT 1');
        $stmt->execute(['id' => $formId]);
        return $stmt->fetchColumn() !== false;
    }

    private function ownedFormExists(string $formId, string $userId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM forms WHERE id = :id AND user_id = :u');
        $stmt->execute(['id' => $formId, 'u' => $userId]);
        return $stmt->fetchColumn() !== false;
    }

    private function ownedAppExists(string $appId, string $userId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM apps WHERE id = :id AND owner_id = :u');
        $stmt->execute(['id' => $appId, 'u' => $userId]);
        return $stmt->fetchColumn() !== false;
    }

    private function flowExists(string $flowId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM flow_definitions WHERE id = :id');
        $stmt->execute(['id' => $flowId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Restore-mode final pass. deleteForm/deleteApp purge response_links in BOTH
     * directions, so after an undelete two kinds of links are still missing:
     * links FROM surviving forms INTO the restored forms (their answers still
     * hold the preserved response ids), and — after an app restore — the
     * OUTBOUND links of re-attached exclusive forms (deleteApp purged those
     * too). Re-run the idempotent syncResponseLinks over exactly those source
     * forms: any surviving form with a linked_record field targeting a restored/
     * re-attached form, plus the re-attached forms themselves. Forms created by
     * THIS import are skipped — restoreRecords already ran their links pass.
     *
     * @param array{formIdMap: array<string,string>, attachedForms: string[]} $maps
     */
    private function rebuildInboundLinks(string $userId, array $maps, array &$warnings): void
    {
        $targets = [];
        foreach ($maps['formIdMap'] as $newId) {
            $targets[$newId] = true;
        }
        foreach ($maps['attachedForms'] as $fid) {
            $targets[$fid] = true;
        }
        if ($targets === []) {
            return;
        }
        $createdByImport = array_flip(array_values($maps['formIdMap']));
        $attached = array_flip($maps['attachedForms']);

        for ($offset = 0; ; $offset += 500) {
            $page = $this->formService->getAllForms($userId, ['limit' => 500, 'offset' => $offset, 'includeFields' => true]);
            foreach ($page as $f) {
                $fid = (string) $f['id'];
                if (isset($createdByImport[$fid])) {
                    continue;
                }
                $fields = is_array($f['fields'] ?? null) ? $f['fields'] : [];
                $resync = isset($attached[$fid]);
                if (!$resync) {
                    foreach ($fields as $field) {
                        if (($field['type'] ?? '') === 'linked_record'
                            && isset($targets[(string) ($field['properties']['targetFormId'] ?? '')])) {
                            $resync = true;
                            break;
                        }
                    }
                }
                if (!$resync || !$this->sqlite->formDatabaseExists($fid)) {
                    continue;
                }
                $this->syncFormLinks($fid, $fields);
            }
            if (count($page) < 500) {
                break;
            }
        }
    }

    /**
     * Make response_links again from a form's records, wherever they are kept.
     *
     * @param array<int, array<string, mixed>> $fields
     */
    private function syncFormLinks(string $formId, array $fields): void
    {
        $records = [];
        $inTable = $this->tableRecords->each($formId, static function (array $record) use (&$records): void {
            $records[(string) $record['id']] = $record['answers'];
        });
        if ($inTable) {
            // After the read, which holds the app's database: each link looks its target up.
            foreach ($records as $id => $answers) {
                $this->responseService->syncResponseLinks($formId, (string) $id, $fields, $answers);
            }
            return;
        }
        $db = $this->sqlite->getFormDatabase($formId);
        for ($offset = 0; ; $offset += 500) {
            $rows = $db->query("SELECT id, answers FROM responses ORDER BY rowid LIMIT 500 OFFSET {$offset}")->fetchAll(PDO::FETCH_ASSOC);
            if ($rows === []) {
                break;
            }
            foreach ($rows as $row) {
                $answers = json_decode((string) $row['answers'], true);
                $this->responseService->syncResponseLinks($formId, (string) $row['id'], $fields, is_array($answers) ? $answers : []);
            }
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Remap helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Deep remap of form-id references inside arbitrary JSON structure (navConfig,
     * report specs, dashboard widgets, flowJson node data, app settings): any string
     * equal to an old form id becomes the new id, and "oldId::field" refs are
     * rewritten too. Form ids are UUIDs, so a blind string match is unambiguous.
     * Unmapped ids stay as-is (inert references to nothing — same as before export).
     */
    private function deepRemapIds(mixed $value, array $formIdMap): mixed
    {
        if (is_string($value)) {
            if (isset($formIdMap[$value])) {
                return $formIdMap[$value];
            }
            if (str_contains($value, '::')) {
                [$head, $rest] = explode('::', $value, 2);
                if (isset($formIdMap[$head])) {
                    return $formIdMap[$head] . '::' . $rest;
                }
            }
            return $value;
        }
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $value[$k] = $this->deepRemapIds($v, $formIdMap);
            }
            return $value;
        }
        return $value;
    }

    /**
     * linked_record fields: remap targetFormId; a target outside the backup is unset
     * (broken otherwise). In preserve-ids restore mode ($keepUnknownTargets) an
     * out-of-snapshot target is kept RAW — it reconnects to the SURVIVING form of
     * that id (the whole point of an undelete).
     */
    private function remapFields(array $fields, array $formIdMap, array &$warnings, bool $keepUnknownTargets = false): array
    {
        foreach ($fields as &$field) {
            if (($field['type'] ?? '') === 'linked_record') {
                $target = $field['properties']['targetFormId'] ?? null;
                if (is_string($target) && $target !== '') {
                    if (isset($formIdMap[$target])) {
                        $field['properties']['targetFormId'] = $formIdMap[$target];
                    } elseif (!$keepUnknownTargets) {
                        unset($field['properties']['targetFormId']);
                        $warnings[] = "Linked-record field '" . ($field['id'] ?? '?') . "' targeted a form outside the backup — the link target was cleared.";
                    }
                }
            }
        }
        unset($field);
        return $fields;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Small utilities
    // ─────────────────────────────────────────────────────────────────────────

    private function tmpDir(): string
    {
        // NOT under storage/backups/ — the admin Upgrade panel lists every
        // directory there as a restorable backup, so a staging dir showed up
        // as a phantom "tmp" backup entry.
        $dir = dirname(__DIR__, 2) . '/storage/tmp/account-backups';
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Could not create storage/tmp/account-backups');
        }
        return $dir;
    }

    /** Age-based sweep (>2h) — Windows can refuse unlinks while a stream handle lingers. */
    private function sweepTmp(): void
    {
        try {
            $cutoff = time() - 2 * 3600;
            foreach (glob($this->tmpDir() . '/*') ?: [] as $path) {
                if (@filemtime($path) < $cutoff) {
                    is_dir($path) ? $this->removeDir($path) : @unlink($path);
                }
            }
        } catch (\Throwable $e) {
            // sweep is best-effort
        }
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    private function readEntryBounded(\ZipArchive $zip, string $name, int $maxBytes): string
    {
        $stream = $zip->getStream($name);
        if ($stream === false) {
            throw new \RuntimeException("Backup is missing {$name}");
        }
        $data = stream_get_contents($stream, $maxBytes + 1);
        fclose($stream);
        if ($data === false || strlen($data) > $maxBytes) {
            throw new \RuntimeException("Backup entry {$name} is too large");
        }
        return $data;
    }

    /**
     * The uncompressed size an entry's headers declare: what assertSafeArchive capped. libzip
     * streams an entry's real inflated length whatever its headers say, so every streamed
     * read is held to this, or a small upload that under-declares a highly compressible
     * entry writes without limit.
     */
    private function declaredEntrySize(\ZipArchive $zip, string $name): int
    {
        $stat = $zip->statName($name);
        if ($stat === false) {
            throw new \RuntimeException("Backup entry missing from archive: {$name}");
        }
        return (int) ($stat['size'] ?? 0);
    }

    private function extractEntryStreaming(\ZipArchive $zip, string $name, string $dest): void
    {
        $declared = $this->declaredEntrySize($zip, $name);
        $in = $zip->getStream($name);
        if ($in === false) {
            throw new \RuntimeException("Backup is missing {$name}");
        }
        $out = fopen($dest, 'wb');
        if ($out === false) {
            fclose($in);
            throw new \RuntimeException("Could not write {$dest}");
        }
        $copied = stream_copy_to_stream($in, $out, $declared + 1);
        fclose($in);
        fclose($out);
        if ($copied === false || $copied > $declared) {
            @unlink($dest);
            throw new \RuntimeException("Backup entry {$name} is larger than the archive declares");
        }
    }

    private function openSqliteReadOnly(string $path): PDO
    {
        $options = [];
        if (defined('PDO::SQLITE_ATTR_OPEN_FLAGS') && defined('PDO::SQLITE_OPEN_READONLY')) {
            $options[\PDO::SQLITE_ATTR_OPEN_FLAGS] = \PDO::SQLITE_OPEN_READONLY;
        }
        $pdo = new PDO('sqlite:' . $path, null, null, $options);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA trusted_schema = OFF');
        if ($options === []) {
            $pdo->exec('PRAGMA query_only = 1');
        }
        return $pdo;
    }

    private function sqliteHasTable(PDO $db, string $table): bool
    {
        $stmt = $db->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :n");
        $stmt->execute(['n' => $table]);
        return $stmt->fetchColumn() !== false;
    }

    /** @return array<string, array<int, array<string,mixed>>> response_id => child rows */
    private function childRows(PDO $db, string $table, array $responseIds, array $columns): array
    {
        if ($responseIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($responseIds), '?'));
        $cols = implode(', ', array_map(static fn (string $c) => '"' . $c . '"', $columns));
        $stmt = $db->prepare("SELECT response_id, {$cols} FROM \"{$table}\" WHERE response_id IN ({$placeholders})");
        $stmt->execute($responseIds);
        $out = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $out[(string) $row['response_id']][] = $row;
        }
        return $out;
    }

    /** @return array{0:int,1:int} [fileCount, totalBytes] */
    private function uploadDirStats(string $dir): array
    {
        if (!is_dir($dir)) {
            return [0, 0];
        }
        $count = 0;
        $bytes = 0;
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..' || $name === '.pending') {
                continue;
            }
            $abs = $dir . '/' . $name;
            if (is_file($abs)) {
                $count++;
                $bytes += (int) filesize($abs);
            }
        }
        return [$count, $bytes];
    }

    /** Mirrors FileStorageService::sanitizeId — the uploads dir name for a form. */
    private function sanitizeId(string $id): string
    {
        return (string) preg_replace('/[^a-zA-Z0-9\-]/', '', $id);
    }

    private function decodeJson(?string $json): mixed
    {
        if ($json === null || $json === '') {
            return null;
        }
        $decoded = json_decode($json, true);
        return $decoded;
    }

    private function generateUuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
