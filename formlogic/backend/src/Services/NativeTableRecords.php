<?php

declare(strict_types=1);

namespace FormLogic\Services;

use FormLogic\Database\SQLiteConnection;
use PDO;
use RuntimeException;

/**
 * The records of a form kept in an app's table (`settings.nativeTableBinding`,
 * NativeTableFormBridge), for whoever needs them where a form's own records are: a backup, a data
 * export, and the form itself once the app that kept them is deleted.
 *
 * Bound, a form's own database holds none of them, or the copies it had before the table was made
 * for it (FormSqliteDatabaseService::syncSingleFormSchema). Those old copies are what a backup
 * carried, and what the form went back to when its app was deleted.
 */
final class NativeTableRecords
{
    /** What a form's own database keeps for a status, and a restore takes (ResponseService::restoreResponses). */
    private const STATUSES = ['draft', 'submitted', 'reviewed', 'approved', 'rejected', 'spam', 'archived'];

    /** `form_data` key: the last of the form's own rows that was copied to its table. */
    public const COPIED_UP_TO = 'native_table_copied_rowid';

    private NativeTableFormBridge $bridge;

    public function __construct(
        private PDO $mysql,
        private SQLiteConnection $formDatabases,
        private NativeAppService $native,
    ) {
        $this->bridge = new NativeTableFormBridge($mysql, $native);
        $this->bridge->useFormDatabases($formDatabases);
    }

    // ── Reading them where a form's own database is read ─────────────────────

    /**
     * Put a bound form's records into a copy of its own database, in place of what the copy had.
     * Null when it is not bound, and the copy is already all there is. False when its settings
     * name a table that is not there to read (its app is gone): the copy is left as it is, and
     * whoever made it says so.
     *
     * @param string $path the copy, never the form's live database
     * @throws \Throwable when the table is there and cannot be read
     */
    public function copyOver(string $formId, string $path): int|false|null
    {
        $binding = $this->bridge->resolveBinding($formId);
        if ($binding === null) {
            return $this->namesTable($formId) ? false : null;
        }
        if (!$this->hasTable($binding)) {
            return false;
        }
        $copy = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        // A copy of a file no request has opened since the tables were added has none yet.
        $this->formDatabases->migrateFormDatabase($copy);
        return $this->write($binding, $copy);
    }

    /**
     * Every record of a form kept in an app's table, one at a time as a list gives each. False
     * when it is not kept in one, and none was given.
     *
     * @param callable(array<string, mixed>): void $use
     * @throws \Throwable when the table cannot be read
     */
    public function each(string $formId, callable $use): bool
    {
        $binding = $this->bridge->resolveBinding($formId);
        if ($binding === null) {
            return false;
        }
        $this->bridge->eachResponse($binding, $use);
        return true;
    }

    /**
     * A form's binding as NativeTableFormBridge::resolveBinding() gives it, or the one it would
     * be given for `$settings`, a binding as a form's settings hold one.
     *
     * @param array<string, mixed>|null $settings
     * @return array<string, mixed>|null
     */
    public function binding(string $formId, string $ownerId = '', ?array $settings = null): ?array
    {
        return $settings === null ? $this->bridge->resolveBinding($formId) : $this->bridge->bindingFrom($formId, $ownerId, $settings);
    }

    /** How many records a bound form has, null when its table cannot be read, false when it is not bound. */
    public function count(string $formId): int|false|null
    {
        $binding = $this->bridge->resolveBinding($formId);
        return $binding === null ? false : $this->bridge->countRows($binding);
    }

    // ── Giving them back to the form when its app is deleted ─────────────────

    /**
     * The forms whose records are kept through an app: those that name it in their settings, of
     * the account the app belongs to.
     *
     * @return list<array{formId: string, title: string, binding: array<string, mixed>}> the
     *   binding as the form's settings hold it
     */
    public function formsKeptBy(string $appId): array
    {
        $stmt = $this->mysql->prepare("SELECT f.id, f.title, f.settings FROM forms f JOIN apps a ON a.id = ? AND a.owner_id = f.user_id WHERE f.settings LIKE '%nativeTableBinding%' ORDER BY f.created_at, f.id");
        $stmt->execute([$appId]);
        $kept = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $settings = json_decode((string) $row['settings'], true);
            $binding = is_array($settings) ? ($settings['nativeTableBinding'] ?? null) : null;
            if (is_array($binding) && ($binding['appId'] ?? null) === $appId) {
                $kept[] = ['formId' => (string) $row['id'], 'title' => (string) $row['title'], 'binding' => $binding];
            }
        }
        return $kept;
    }

    /** Whether an app has a database of its own: once its storage is erased there is none, and nobody's records to keep. */
    public function hasDatabase(string $appId): bool
    {
        return $this->native->hasManagedDatabase($this->native->databaseAppId($appId));
    }

    /**
     * Copy a bound form's records into its own database, ahead of the binding being cleared: the
     * form still reads its table until then, so a copy that fails has changed nothing it shows.
     *
     * @return array<string, mixed>|null what settle() takes once the binding is gone; null when
     *   there was no table to copy from
     * @throws \Throwable when the table is there and cannot be read
     */
    public function copyHome(string $formId): ?array
    {
        $binding = $this->bridge->resolveBinding($formId);
        if ($binding === null || !$this->hasTable($binding)) {
            return null;
        }
        $db = $this->formDatabases->getFormDatabase($formId, true);
        $this->write($binding, $db);
        // All of them are in the table: none of these was made on the form's own database.
        $db->exec("INSERT OR REPLACE INTO form_data (key, value, updated_at) SELECT '" . self::COPIED_UP_TO . "', COALESCE(MAX(rowid), 0), datetime('now') FROM responses");
        // Nor did it record what the app deleted, so a client that syncs starts again.
        $db->exec("INSERT OR REPLACE INTO form_data (key, value, updated_at) VALUES ('tombstones_since', datetime('now'), datetime('now'))");
        return $binding;
    }

    /**
     * After the form reads its own database again: what reached the table between the copy and
     * then is brought too, and what MySQL keeps beside a form's own records is set right.
     *
     * @param array<string, mixed> $binding from copyHome()
     */
    public function settle(array $binding): void
    {
        $formId = $binding['formId'];
        $db = $this->formDatabases->getFormDatabase($formId, true);
        $this->write($binding, $db, true);

        $ids = [];
        $insert = $this->mysql->prepare('INSERT IGNORE INTO response_metadata (id, form_id, status, submitted_at) VALUES (?, ?, ?, ?)');
        foreach ($db->query('SELECT id, status, submitted_at FROM responses')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $ids[(string) $row['id']] = true;
            // The key an app's table has is not always one this index can hold ("5" is another
            // form's record too). Such a record is left out of the index, and is whole without it.
            if (strlen((string) $row['id']) <= 36) {
                $insert->execute([$row['id'], $formId, ResponseService::metadataStatus((string) $row['status']), $row['submitted_at']]);
            }
        }
        $held = $this->mysql->prepare('SELECT id FROM response_metadata WHERE form_id = ?');
        $held->execute([$formId]);
        $gone = array_filter($held->fetchAll(PDO::FETCH_COLUMN), static fn (mixed $id): bool => !isset($ids[(string) $id]));
        foreach (array_chunk($gone, 500) as $chunk) {
            $this->mysql->prepare('DELETE FROM response_metadata WHERE form_id = ? AND id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')')
                ->execute([$formId, ...$chunk]);
        }
        $this->mysql->prepare('UPDATE forms SET response_count = ?, updated_at = updated_at WHERE id = ?')->execute([count($ids), $formId]);
    }

    /**
     * The last of a bound form's own rows that its table was made from: any after it was made
     * while the form was on its own database, and is not in the table yet.
     *
     * @param array<string, mixed> $binding as resolveBinding() gives it
     */
    public function copiedUpTo(array $binding): int
    {
        $db = $this->formDatabases->getFormDatabase($binding['formId'], true);
        $upTo = $this->copiedMark($db);
        $own = $db->prepare('SELECT rowid FROM responses WHERE id = ?');
        $this->bridge->eachResponse($binding, static function (array $record) use ($own, &$upTo): void {
            $own->execute([(string) $record['id']]);
            $upTo = max($upTo, (int) $own->fetchColumn());
            $own->closeCursor();
        });
        return $upTo;
    }

    /**
     * Whether a form's own database holds the table's rows and no others: nothing was made,
     * changed or deleted on it since they were copied home.
     *
     * @param array<string, mixed> $binding as resolveBinding() would give it for the form
     */
    public function sameAsTable(array $binding): bool
    {
        $db = $this->formDatabases->getFormDatabase($binding['formId'], true);
        $own = $db->prepare('SELECT answers, status FROM responses WHERE id = ?');
        $rows = 0;
        $same = true;
        $this->bridge->eachResponse($binding, static function (array $record) use ($binding, $own, &$rows, &$same): void {
            $rows++;
            if (!$same) {
                return;
            }
            $own->execute([(string) $record['id']]);
            $had = $own->fetch(PDO::FETCH_ASSOC);
            $own->closeCursor();
            $answers = is_array($had) ? json_decode((string) $had['answers'], true) : null;
            $kept = static fn (mixed $given): array => array_filter(array_intersect_key((array) $given, $binding['columns']), static fn (mixed $answer): bool => $answer !== null);
            // Loose: "5" given back for 5 is the same answer.
            $same = is_array($answers) && $kept($answers) == $kept($record['answers']) && $had['status'] === self::keptStatus($record['status']);
        });
        return $same && $rows === (int) $db->query('SELECT COUNT(*) FROM responses')->fetchColumn();
    }

    // ── Taking them away when the form is deleted for good ───────────────────

    /**
     * What a deleted form's bin item has to keep, to know the table its records are in.
     *
     * @return array{appId: string, table: string, managedByForm: bool}|null
     */
    public function tableOf(string $formId): ?array
    {
        $binding = $this->bridge->resolveBinding($formId);
        return $binding === null ? null : ['appId' => $binding['appId'], 'table' => $binding['table'], 'managedByForm' => $binding['managedByForm']];
    }

    /**
     * Drop the table that was made for a form, which is being deleted for good. A table that is
     * an app's own, or that something else still reads, stays with its rows.
     *
     * @param array<string, mixed> $table from tableOf()
     * @return string|null what stays and why, for the person deleting; null when nothing does
     * @throws \Throwable when the table should go and could not be taken out
     */
    public function dropTable(string $formId, string $ownerId, array $table): ?string
    {
        $appId = (string) ($table['appId'] ?? '');
        $name = (string) ($table['table'] ?? '');
        if ($appId === '' || preg_match('/^[A-Za-z][A-Za-z0-9_]{0,62}$/D', $name) !== 1 || !$this->hasDatabase($appId)) {
            return null;
        }
        $databaseAppId = $this->native->databaseAppId($appId);
        $apps = $this->mysql->prepare('SELECT id, name, settings FROM apps WHERE owner_id = ?');
        $apps->execute([$ownerId]);
        $names = [];
        $hasCode = null;
        foreach ($apps->fetchAll(PDO::FETCH_ASSOC) as $app) {
            $names[(string) $app['id']] = (string) $app['name'];
            $shares = json_decode((string) $app['settings'], true)['sharedDatabaseAppId'] ?? null;
            // An app's own code can read any table of its database, and does not say which.
            if (((string) $app['id'] === $databaseAppId || $shares === $databaseAppId) && $this->native->describe((string) $app['id']) !== null) {
                $hasCode ??= (string) $app['name'];
            }
        }
        $kept = 'Its records are still in the table "' . $name . '" of the app "' . ($names[$databaseAppId] ?? $databaseAppId) . '"';
        if (($table['managedByForm'] ?? false) !== true) {
            return $kept . ', which are the app\'s own. Delete them there if they should go too.';
        }
        if ($hasCode !== null) {
            return $kept . ', which "' . $hasCode . '" can still use. Delete them there if they should go too.';
        }
        if ($this->otherFormIn($formId, $ownerId, $databaseAppId, $name)) {
            return $kept . ', which another form still uses.';
        }
        $this->native->withDatabase($databaseAppId, static function (PDO $db) use ($name): void {
            // Its pages are overwritten, as the file of a form's own database is deleted.
            $db->exec('PRAGMA secure_delete=ON');
            $db->exec('DROP TABLE IF EXISTS "' . $name . '"');
            $db->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchAll();
        });
        return null;
    }

    /** Whether a form of the account other than this one, or one of its forms in the recycle bin, has its records in the table. */
    private function otherFormIn(string $formId, string $ownerId, string $databaseAppId, string $table): bool
    {
        $forms = $this->mysql->prepare("SELECT JSON_EXTRACT(settings, '$.nativeTableBinding') FROM forms WHERE user_id = ? AND id <> ? AND settings LIKE '%nativeTableBinding%'");
        $forms->execute([$ownerId, $formId]);
        $binned = $this->mysql->prepare("SELECT JSON_EXTRACT(meta, '$.table') FROM trash_items WHERE user_id = ? AND kind = 'form' AND original_id <> ?");
        $binned->execute([$ownerId, $formId]);
        foreach ([...$forms->fetchAll(PDO::FETCH_COLUMN), ...$binned->fetchAll(PDO::FETCH_COLUMN)] as $json) {
            $other = json_decode((string) $json, true);
            if (is_array($other) && strcasecmp((string) ($other['table'] ?? ''), $table) === 0
                && is_string($other['appId'] ?? null) && $this->native->databaseAppId($other['appId']) === $databaseAppId) {
                return true;
            }
        }
        return false;
    }

    private static function keptStatus(string $status): string
    {
        return in_array($status, self::STATUSES, true) ? $status : 'submitted';
    }

    private function copiedMark(PDO $db): int
    {
        return (int) $db->query("SELECT value FROM form_data WHERE key = '" . self::COPIED_UP_TO . "'")->fetchColumn();
    }

    /** Whether a form's settings name an app's table to keep its records in, and it is not a private form, which never does. */
    private function namesTable(string $formId): bool
    {
        $stmt = $this->mysql->prepare('SELECT settings FROM forms WHERE id = ? AND NOT EXISTS (SELECT 1 FROM form_encryption e WHERE e.form_id = forms.id)');
        $stmt->execute([$formId]);
        $settings = json_decode((string) ($stmt->fetchColumn() ?: ''), true);
        return is_array($settings) && is_array($settings['nativeTableBinding'] ?? null);
    }

    /**
     * Whether the table a form's settings name can be read as that form's.
     *
     * @param array<string, mixed> $settings the binding, as the settings hold it
     */
    public function isThere(string $formId, string $ownerId, array $settings): bool
    {
        try {
            $binding = $this->bridge->bindingFrom($formId, $ownerId, $settings);
            return $binding !== null && $this->hasTable($binding);
        } catch (\Throwable) {
            return false;
        }
    }

    /** @param array<string, mixed> $binding */
    private function hasTable(array $binding): bool
    {
        return $this->native->hasManagedDatabase($this->native->databaseAppId($binding['appId']))
            && isset($this->native->tableSchemas($binding['appId'])[$binding['table']]);
    }

    /**
     * Make a form database's `responses` the table's rows, in one transaction. Ids, dates,
     * statuses and submitters are the rows'. A record both have keeps what only its own copy
     * knows (its IP address, its browser, the answer to a field the table has no column for).
     *
     * One only the form's own database has was deleted from the table, unless it was made after
     * the table was: an app that was deleted and brought back left its forms on their own
     * database for a while. Rows are numbered in the order they came, so those made since are the
     * ones after the last that is known to have been taken across.
     *
     * @param array<string, mixed> $binding
     * @param bool $since only what the table was given since the last time: the form reads its
     *   own database already, and what was done there since stands
     */
    private function write(array $binding, PDO $db, bool $since = false): int
    {
        $written = 0;
        SQLiteConnection::beginWrite($db);
        try {
            $db->exec('CREATE TEMP TABLE IF NOT EXISTS _in_table (id TEXT PRIMARY KEY)');
            $db->exec('DELETE FROM _in_table');
            $upTo = $this->copiedMark($db);
            $keep = $db->prepare('INSERT OR IGNORE INTO _in_table (id) VALUES (?)');
            $own = $db->prepare('SELECT rowid AS row_number, answers, metadata, updated_at, 0 AS gone FROM responses WHERE id = ? UNION ALL SELECT 0, NULL, NULL, NULL, 1 FROM response_tombstones WHERE id = ? LIMIT 1');
            $insert = $db->prepare('INSERT INTO responses (id, answers, metadata, status, submitted_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)');
            $update = $db->prepare('UPDATE responses SET answers = ?, metadata = ?, status = ?, submitted_at = CASE WHEN ? THEN submitted_at ELSE ? END, updated_at = ? WHERE id = ?');
            $this->bridge->eachResponse($binding, function (array $record) use ($binding, $since, $keep, $own, $insert, $update, &$written, &$upTo): void {
                $id = (string) $record['id'];
                $keep->execute([$id]);
                $own->execute([$id, $id]);
                $had = $own->fetch(PDO::FETCH_ASSOC);
                $own->closeCursor();
                if ($since && is_array($had) && ($had['gone'] || $had['updated_at'] >= $record['updatedAt'])) {
                    return;
                }
                if (is_array($had) && $had['gone']) {
                    $had = false; // deleted, and its key given to a row again
                }
                // A column with no value is a question with no answer, which a record leaves out.
                $answers = array_filter($record['answers'], static fn (mixed $answer): bool => $answer !== null);
                $metadata = [];
                if (is_array($had)) {
                    $upTo = max($upTo, (int) $had['row_number']);
                    $hadAnswers = json_decode((string) $had['answers'], true);
                    $answers += array_diff_key(is_array($hadAnswers) ? $hadAnswers : [], $binding['columns']);
                    $hadMetadata = json_decode((string) $had['metadata'], true);
                    $metadata = is_array($hadMetadata) ? $hadMetadata : [];
                }
                $submitter = $record['metadata']['submittedByUserId'] ?? null;
                if ($submitter !== null) {
                    $metadata['submittedByUserId'] = $submitter;
                }
                $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
                $answersJson = json_encode($answers === [] ? new \stdClass() : $answers, $flags);
                $metadataJson = json_encode($metadata === [] ? new \stdClass() : $metadata, $flags);
                $status = self::keptStatus($record['status']);
                if (is_array($had)) {
                    // A row that has no time was given the time of this read.
                    $noTime = isset($record['metadata']['timeUnknown']) ? 1 : 0;
                    $update->execute([$answersJson, $metadataJson, $status, $noTime, $record['submittedAt'], $record['updatedAt'], $id]);
                } else {
                    $insert->execute([$id, $answersJson, $metadataJson, $status, $record['submittedAt'], $record['updatedAt']]);
                }
                $written++;
            });
            if (!$since) {
                $db->exec("DELETE FROM responses WHERE id NOT IN (SELECT id FROM _in_table) AND (rowid <= {$upTo} OR id IN (SELECT id FROM response_tombstones))");
                $db->exec('DELETE FROM computed WHERE response_id NOT IN (SELECT id FROM responses)');
                $db->exec('DELETE FROM tags WHERE response_id NOT IN (SELECT id FROM responses)');
            }
            $db->exec('DELETE FROM _in_table');
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
        return $written;
    }
}
