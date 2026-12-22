<?php

declare(strict_types=1);

namespace FormLogic\Database;

use FormLogic\Helpers\AnswerText;
use FormLogic\Services\ResponseService;
use PDO;
use PDOException;

class SQLiteConnection
{
    /**
     * Increment this when adding new migrations in applyMigrations().
     * v1 = base tables (form_data, fields, responses, field_groups)
     * v2 = computed, tags, script_logs tables
     * v3 = compound indexes for common query patterns
     * v4 = expression index for the per-submitter scope
     * v5 = response tombstones and an updated_at index, for clients that sync
     */
    private const SCHEMA_VERSION = 5;

    private string $storagePath;
    private array $connections = [];

    public function __construct(string $storagePath)
    {
        $this->storagePath = $storagePath;

        if (!is_dir($storagePath)) {
            if (!mkdir($storagePath, 0700, true)) {
                throw new \RuntimeException("Failed to create SQLite storage directory: {$storagePath}");
            }
        }
    }

    /** What a form id can be. FormService::createForm holds new ids to it. */
    public const FORM_ID_FORMAT = '/^[a-zA-Z0-9_-]{1,36}$/D';

    public static function isFormId(string $formId): bool
    {
        return preg_match(self::FORM_ID_FORMAT, $formId) === 1;
    }

    /**
     * Whether this may become a form's file when nothing says it is a form. Wider than a new id may
     * be: older versions let the API choose ids such as survey.2026. What it keeps out are the
     * spellings the database folds onto a real id, a trailing space or an accent, which would each
     * get a file. It is no guard on the path, which is hashed from the id (getFormDbPath).
     */
    public static function mayNameForm(string $formId): bool
    {
        return preg_match('/^[a-zA-Z0-9._:-]{1,64}$/D', $formId) === 1;
    }

    /**
     * Get or create a SQLite database for a specific form
     *
     * Opening one that isn't there creates it, and MySQL's collation finds a form under spellings
     * its id doesn't have (a trailing space, an accent). So nothing else may become a file. A file
     * that is there, or a caller holding the form's own row ($formExists), says the id is real
     * whatever it looks like: older versions let the API choose ids with spaces too.
     */
    public function getFormDatabase(string $formId, bool $formExists = false): PDO
    {
        if (isset($this->connections[$formId])) {
            return $this->connections[$formId];
        }

        $dbPath = $this->getFormDbPath($formId);
        $isNew = !file_exists($dbPath);
        if ($isNew && !$formExists && !self::mayNameForm($formId)) {
            throw new \InvalidArgumentException('Invalid form id');
        }

        // Two first requests must not both build a form's file: the second would hit the first's
        // lock, and its cleanup below would delete a database the first is writing to.
        $initLock = null;
        $initLockPath = $dbPath . '.init';
        if ($isNew) {
            $initLock = self::acquireLockFile($initLockPath);
            $isNew = !file_exists($dbPath);
        }

        try {
            $pdo = self::open($dbPath);

            // Enable WAL mode for better concurrent read/write performance
            $pdo->exec('PRAGMA journal_mode = WAL');
            // Wait up to 5s for locks instead of failing immediately
            $pdo->exec('PRAGMA busy_timeout = 5000');
            // Enable foreign keys
            $pdo->exec('PRAGMA foreign_keys = ON');

            if ($isNew) {
                $this->initializeFormSchema($pdo);
            } else {
                $this->ensureSchemaUpToDate($pdo, $dbPath);
            }

            $this->connections[$formId] = $pdo;
            return $pdo;

        } catch (PDOException $e) {
            // A fault during first-time init would otherwise leave a half-built
            // .sqlite that never self-heals (later connects take the non-$isNew
            // path and skip base-table creation). Remove the partial DB so the
            // next request re-initializes cleanly, and preserve the real cause.
            if ($isNew) {
                if (isset($pdo)) {
                    $pdo = null; // close the handle so the file is removable (Windows)
                }
                @unlink($dbPath);
                @unlink($dbPath . '-wal');
                @unlink($dbPath . '-shm');
            }
            throw new PDOException('SQLite Connection failed', 0, $e);
        } finally {
            self::releaseLockFile($initLock, $initLockPath);
        }
    }

    /**
     * A connection with the SQL functions record search, sort and ranges are built on (see
     * AnswerText, and ResponseService::inRange).
     *
     * @throws PDOException
     */
    private static function open(string $dbPath): PDO
    {
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ];
        // connect() gives the driver's own class where PHP has one: PDO's sqlite methods are going.
        $connect = [PDO::class, 'connect'];
        $pdo = is_callable($connect) ? $connect("sqlite:$dbPath", null, null, $options) : new PDO("sqlite:$dbPath", null, null, $options);
        $create = method_exists($pdo, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction';
        $pdo->$create('answers_contain', AnswerText::contains(...), 3);
        $pdo->$create('answer_sort_key', AnswerText::sortKey(...), 1);
        $pdo->$create('answers_in_range', ResponseService::inRange(...), 2);
        return $pdo;
    }

    /**
     * Get the path to a form's SQLite database
     *
     * Uses a hash-based approach to prevent:
     * 1. Directory traversal attacks
     * 2. Filename collisions from ID normalization
     * 3. Issues with special characters in form IDs
     */
    public function getFormDbPath(string $formId): string
    {
        // For valid UUID format, use the sanitized version directly for readability
        // UUIDs are guaranteed unique and safe for filenames
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $formId)) {
            $safeFormId = strtolower($formId);
        } else {
            // For non-UUID IDs, use a deterministic hash to prevent collisions
            // The hash is prefixed with a sanitized version for debuggability
            $sanitized = preg_replace('/[^a-zA-Z0-9\-_]/', '', substr($formId, 0, 20));
            $hash = substr(hash('sha256', $formId), 0, 16);
            $safeFormId = ($sanitized ? $sanitized . '_' : '') . $hash;
        }

        return $this->storagePath . '/' . $safeFormId . '.sqlite';
    }

    /**
     * Check if a form database exists
     */
    public function formDatabaseExists(string $formId): bool
    {
        return file_exists($this->getFormDbPath($formId));
    }

    /**
     * Delete a form's SQLite database.
     *
     * Returns true only when the main file AND its WAL/SHM journals are VERIFIED gone
     * (the -wal file holds recent response content, so leaving it behind is the same
     * PII leak as leaving the database itself). Idempotent: true when nothing exists.
     */
    public function deleteFormDatabase(string $formId): bool
    {
        $dbPath = $this->getFormDbPath($formId);

        // Close connection if open
        if (isset($this->connections[$formId])) {
            unset($this->connections[$formId]);
        }

        // Journals and lockfiles first, main file last — a main file without journals is still a
        // valid database, while orphaned journals would be dangling response data.
        foreach ([$dbPath . '-wal', $dbPath . '-shm', $dbPath . '.init', $dbPath . '.migrate', $dbPath] as $path) {
            if (file_exists($path)) {
                @unlink($path);
            }
        }

        return $this->formDatabaseFullyRemoved($formId);
    }

    /**
     * True when no trace of the form's database remains on disk (main + WAL + SHM).
     */
    public function formDatabaseFullyRemoved(string $formId): bool
    {
        $dbPath = $this->getFormDbPath($formId);
        clearstatcache();
        return !file_exists($dbPath)
            && !file_exists($dbPath . '-wal')
            && !file_exists($dbPath . '-shm');
    }

    /**
     * Initialize the schema for a form database
     */
    private function initializeFormSchema(PDO $pdo): void
    {
        // Form structure (fields, groups, etc.)
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS form_data (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                key TEXT NOT NULL UNIQUE,
                value TEXT NOT NULL,
                updated_at TEXT DEFAULT (datetime('now'))
            )
        ");

        // Fields table
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS fields (
                id TEXT PRIMARY KEY,
                type TEXT NOT NULL,
                label TEXT,
                description TEXT,
                placeholder TEXT,
                required INTEGER DEFAULT 0,
                field_order INTEGER NOT NULL,
                properties TEXT,
                validation TEXT,
                conditional_logic TEXT,
                created_at TEXT DEFAULT (datetime('now')),
                updated_at TEXT DEFAULT (datetime('now'))
            )
        ");

        // Create index on field order
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_field_order ON fields(field_order)");

        // Responses table
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS responses (
                id TEXT PRIMARY KEY,
                answers TEXT NOT NULL,
                metadata TEXT,
                status TEXT DEFAULT 'submitted',
                submitted_at TEXT DEFAULT (datetime('now')),
                updated_at TEXT DEFAULT (datetime('now'))
            )
        ");

        // Create index on submitted_at
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_submitted_at ON responses(submitted_at)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_status ON responses(status)");

        // Field groups
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS field_groups (
                id TEXT PRIMARY KEY,
                title TEXT NOT NULL,
                description TEXT,
                collapsible INTEGER DEFAULT 0,
                default_expanded INTEGER DEFAULT 1,
                field_ids TEXT,
                conditional_logic TEXT,
                group_order INTEGER NOT NULL,
                created_at TEXT DEFAULT (datetime('now'))
            )
        ");

        // Computed fields (from script execution)
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS computed (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                response_id TEXT NOT NULL,
                field_name TEXT NOT NULL,
                field_value TEXT,
                created_at TEXT DEFAULT (datetime('now')),
                FOREIGN KEY (response_id) REFERENCES responses(id) ON DELETE CASCADE,
                UNIQUE(response_id, field_name)
            )
        ");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_computed_response ON computed(response_id)");

        // Tags (from script execution)
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS tags (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                response_id TEXT NOT NULL,
                tag TEXT NOT NULL,
                created_at TEXT DEFAULT (datetime('now')),
                FOREIGN KEY (response_id) REFERENCES responses(id) ON DELETE CASCADE,
                UNIQUE(response_id, tag)
            )
        ");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_tags_response ON tags(response_id)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_tags_tag ON tags(tag)");

        // Script execution logs
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS script_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                response_id TEXT NOT NULL,
                success INTEGER DEFAULT 1,
                error_message TEXT,
                execution_time_ms INTEGER,
                instruction_count INTEGER,
                created_at TEXT DEFAULT (datetime('now')),
                FOREIGN KEY (response_id) REFERENCES responses(id) ON DELETE CASCADE
            )
        ");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_script_logs_response ON script_logs(response_id)");

        // Compound indexes for common query patterns
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_responses_status_submitted ON responses(status, submitted_at)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_computed_response_field ON computed(response_id, field_name)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_tags_response_tag ON tags(response_id, tag)");
        // Expression index for the "own responses" scope (app members) — the submitter id
        // lives in the metadata JSON, so without this the list+count full-scan every row.
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_responses_submitted_by ON responses(json_extract(metadata, '$.submittedByUserId'))");

        // A new form's deletions are all recorded, from its first record on.
        $this->createSyncSchema($pdo, '1970-01-01 00:00:00');

        // Record schema version
        $this->setSchemaVersion($pdo, self::SCHEMA_VERSION);
    }

    /**
     * What a client that keeps its own copy of a form's records needs to stay in
     * step (GET /api/v1/forms/{id}/responses?updatedSince=): an index to find
     * what changed since a time, and a tombstone for each record deleted, so a
     * deletion reaches the copy instead of the record coming back from it.
     *
     * The tombstones are written by triggers rather than by deleteResponse, so
     * every path that deletes a row (one record, a bulk clear, the retention
     * purge, a failed create's compensation) leaves one. A tombstone holds the
     * id and the time only. A record put back under the same id (a restore)
     * takes its tombstone away. `tombstones_since` records when this began
     * (`$since`, or now for a form that had records before it), as deletions
     * before it were never recorded.
     */
    private function createSyncSchema(PDO $pdo, ?string $since = null): void
    {
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_responses_updated_at ON responses(updated_at, id)");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS response_tombstones (
                id TEXT PRIMARY KEY,
                deleted_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        ");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_response_tombstones_deleted_at ON response_tombstones(deleted_at, id)");
        $pdo->exec("
            CREATE TRIGGER IF NOT EXISTS responses_tombstone_on_delete AFTER DELETE ON responses
            BEGIN
                INSERT OR REPLACE INTO response_tombstones (id, deleted_at) VALUES (OLD.id, datetime('now'));
            END
        ");
        $pdo->exec("
            CREATE TRIGGER IF NOT EXISTS responses_tombstone_clear_on_insert AFTER INSERT ON responses
            BEGIN
                DELETE FROM response_tombstones WHERE id = NEW.id;
            END
        ");
        $pdo->prepare(
            "INSERT OR IGNORE INTO form_data (key, value, updated_at) "
            . "VALUES ('tombstones_since', COALESCE(:since, datetime('now')), datetime('now'))"
        )->execute(['since' => $since]);
    }

    /**
     * Opens a transaction that holds the write lock from its first statement. For a transaction
     * that reads before it writes: a connection holding a read can't wait for the write lock, so
     * SQLite refuses it at once with "database is locked", whatever busy_timeout says.
     *
     * A write is what takes the lock because a transaction has to be one PDO opened: before PHP
     * 8.4 it can't see exec('BEGIN IMMEDIATE'), so commit() throws and inTransaction() says no.
     */
    public static function beginWrite(PDO $pdo): void
    {
        $pdo->beginTransaction();
        try {
            $pdo->exec('DELETE FROM form_data WHERE 0');
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Run migrations on an existing form database.
     * Kept for backward compatibility — delegates to version-based migration.
     */
    public function migrateFormDatabase(PDO $pdo): void
    {
        $this->ensureSchemaUpToDate($pdo);
    }

    /**
     * Check schema version and apply any pending migrations.
     *
     * Every request that opens the form sees the old version. One migrates and the rest wait for
     * it here: building an index on a large form can outlast busy_timeout, which failed them, reads
     * included. $dbPath names the lock; without it the caller has an open, checked form already.
     */
    private function ensureSchemaUpToDate(PDO $pdo, ?string $dbPath = null): void
    {
        $version = $this->getSchemaVersion($pdo);
        if ($version >= self::SCHEMA_VERSION) {
            return;
        }
        $migrateLockPath = $dbPath !== null ? $dbPath . '.migrate' : null;
        $lock = $migrateLockPath !== null ? self::acquireLockFile($migrateLockPath) : null;
        try {
            $version = $this->getSchemaVersion($pdo);
            if ($version < self::SCHEMA_VERSION) {
                $this->applyMigrations($pdo, $version);
            }
        } finally {
            if ($migrateLockPath !== null) {
                self::releaseLockFile($lock, $migrateLockPath);
            }
        }
    }

    /**
     * Acquire an exclusive lock file, verifying on POSIX that the locked descriptor still matches
     * the directory entry (so unlinking on release cannot let two concurrent lockers proceed on
     * different inodes). Retries transient open failures (e.g. Windows DELETE_PENDING) and fails
     * closed if the lock cannot be acquired within the retry budget.
     *
     * @return resource
     */
    private static function acquireLockFile(string $lockPath)
    {
        for ($attempt = 0; $attempt < 64; $attempt++) {
            $fp = @fopen($lockPath, 'c');
            if ($fp === false) {
                usleep(min(50_000, 2_000 + $attempt * 1_500));
                continue;
            }
            if (!flock($fp, LOCK_EX)) {
                fclose($fp);
                usleep(min(50_000, 2_000 + $attempt * 1_500));
                continue;
            }
            if (PHP_OS_FAMILY === 'Windows') {
                return $fp;
            }
            clearstatcache(true, $lockPath);
            $fdStat = @fstat($fp);
            $pathStat = @stat($lockPath);
            if (is_array($fdStat) && is_array($pathStat)
                && ($fdStat['ino'] ?? -1) === ($pathStat['ino'] ?? -2)
                && ($fdStat['dev'] ?? -1) === ($pathStat['dev'] ?? -2)) {
                return $fp;
            }
            // The previous owner unlinked the file while we waited; close and re-open the current path.
            flock($fp, LOCK_UN);
            fclose($fp);
            usleep(min(25_000, 1_000 + $attempt * 500));
        }
        throw new PDOException('SQLite lock acquisition failed: database is locked');
    }

    /**
     * Release and clean up a lock file acquired via acquireLockFile(). On POSIX, unlinking while
     * still holding LOCK_EX pairs with the inode check above so no stale .init/.migrate file is
     * left behind without introducing a race; on Windows, unlink after fclose().
     *
     * @param resource|false|null $fp
     */
    private static function releaseLockFile($fp, string $lockPath): void
    {
        if (!is_resource($fp)) {
            return;
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            @unlink($lockPath);
        }
        flock($fp, LOCK_UN);
        fclose($fp);
        if (PHP_OS_FAMILY === 'Windows') {
            @unlink($lockPath);
        }
    }

    /**
     * Get the current schema version from form_data table.
     * Returns 0 for pre-versioning databases.
     */
    private function getSchemaVersion(PDO $pdo): int
    {
        try {
            $stmt = $pdo->prepare("SELECT value FROM form_data WHERE key = 'schema_version'");
            $stmt->execute();
            $row = $stmt->fetch();
            return $row ? (int)$row['value'] : 0;
        } catch (PDOException $e) {
            // form_data table might not exist in very old databases
            return 0;
        }
    }

    /**
     * Set the schema version in form_data table.
     */
    private function setSchemaVersion(PDO $pdo, int $version): void
    {
        $stmt = $pdo->prepare(
            "INSERT OR REPLACE INTO form_data (key, value, updated_at) "
            . "VALUES ('schema_version', :version, datetime('now'))"
        );
        $stmt->execute(['version' => (string)$version]);
    }

    /**
     * Apply incremental migrations from $fromVersion to SCHEMA_VERSION.
     * All migrations are idempotent (IF NOT EXISTS).
     */
    private function applyMigrations(PDO $pdo, int $fromVersion): void
    {
        // v0→v2: Add computed, tags, script_logs tables
        if ($fromVersion < 2) {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS computed (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    response_id TEXT NOT NULL,
                    field_name TEXT NOT NULL,
                    field_value TEXT,
                    created_at TEXT DEFAULT (datetime('now')),
                    FOREIGN KEY (response_id) REFERENCES responses(id) ON DELETE CASCADE,
                    UNIQUE(response_id, field_name)
                )
            ");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_computed_response ON computed(response_id)");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS tags (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    response_id TEXT NOT NULL,
                    tag TEXT NOT NULL,
                    created_at TEXT DEFAULT (datetime('now')),
                    FOREIGN KEY (response_id) REFERENCES responses(id) ON DELETE CASCADE,
                    UNIQUE(response_id, tag)
                )
            ");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_tags_response ON tags(response_id)");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_tags_tag ON tags(tag)");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS script_logs (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    response_id TEXT NOT NULL,
                    success INTEGER DEFAULT 1,
                    error_message TEXT,
                    execution_time_ms INTEGER,
                    instruction_count INTEGER,
                    created_at TEXT DEFAULT (datetime('now')),
                    FOREIGN KEY (response_id) REFERENCES responses(id) ON DELETE CASCADE
                )
            ");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_script_logs_response ON script_logs(response_id)");
        }

        // v2→v3: Compound indexes for common query patterns
        if ($fromVersion < 3) {
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_responses_status_submitted ON responses(status, submitted_at)");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_computed_response_field ON computed(response_id, field_name)");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_tags_response_tag ON tags(response_id, tag)");
        }

        // v3→v4: expression index for the "own responses" (per-submitter) scope
        if ($fromVersion < 4) {
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_responses_submitted_by ON responses(json_extract(metadata, '$.submittedByUserId'))");
        }

        // v4→v5: tombstones and an updated_at index, for clients that sync
        if ($fromVersion < 5) {
            $this->createSyncSchema($pdo);
        }

        $this->setSchemaVersion($pdo, self::SCHEMA_VERSION);
    }

    /**
     * Close all connections
     */
    public function closeAll(): void
    {
        $this->connections = [];
    }
}
