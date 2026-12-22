<?php

declare(strict_types=1);

namespace FormLogic\Services;

use FormLogic\Database\MySQLConnection;
use FormLogic\Database\SQLiteConnection;
use FormLogic\Database\SqliteSnapshot;
use FormLogic\Database\SqliteSnapshotException;
use PDO;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Owner data exports for a custom app ("your data is yours"):
 *
 *  - SQLite bundle (zip): a consistent snapshot of every member form's per-form
 *    SQLite database (wal_checkpoint + copy), the uploaded files, and a
 *    schema.json describing the app + each form's fields — everything needed
 *    to read the data outside FormLogic.
 *  - SQL dump (.sql, MySQL or SQL Server dialect): each form becomes a TABLE
 *    (one column per field + status/tags/metadata/submitted_at/updated_at,
 *    plus script-computed values), each response becomes a ROW — a plain
 *    relational conversion of the per-form SQLite databases so the data can
 *    be loaded straight into a custom system.
 *
 * Ownership is the CONTROLLER's concern (authorizeAppOwnership) — these
 * methods trust the $app row they're handed.
 */
class AppDataExportService
{
    private const ROW_BATCH = 500;
    /** Rows per multi-row INSERT (SQL Server caps row constructors at 1000). */
    private const INSERT_BATCH = 250;
    /** Reserved column names every table carries — field columns are deduped against them. */
    private const META_COLUMNS = ['id', 'status', 'tags', 'metadata', 'submitted_at', 'updated_at'];

    private PDO $mysql;
    private SQLiteConnection $sqlite;
    private FormService $forms;
    private AppService $apps;
    private string $uploadsPath;
    private LoggerInterface $logger;
    private ?FormEncryptionService $formEncryption = null;

    public function __construct(
        MySQLConnection $mysql,
        SQLiteConnection $sqlite,
        FormService $forms,
        AppService $apps,
        string $uploadsPath = '',
        ?LoggerInterface $logger = null
    ) {
        $this->mysql = $mysql->getConnection();
        $this->sqlite = $sqlite;
        $this->forms = $forms;
        $this->apps = $apps;
        $this->uploadsPath = rtrim($uploadsPath !== '' ? $uploadsPath : __DIR__ . '/../../storage/uploads', '/\\');
        $this->logger = $logger ?? new NullLogger();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Shared: the app's forms with fields + stable export table names
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * The app's member forms (with fields), each assigned a unique, SQL-friendly
     * export table name derived from its display name.
     *
     * @return array<int, array{form: array, table: string, displayName: string}>
     */
    private function exportForms(array $app): array
    {
        $members = $this->apps->getAppForms((string) $app['id']);
        $ids = array_values(array_unique(array_map(static fn ($m) => (string) $m['formId'], $members)));
        $byId = $this->forms->getFormsByIds($ids);
        $used = [];
        $out = [];
        foreach ($members as $m) {
            $form = $byId[(string) $m['formId']] ?? null;
            if (!$form) {
                continue;
            }
            $display = trim((string) ($m['displayName'] ?? '')) ?: (string) ($form['title'] ?? 'Form');
            $out[] = [
                'form' => $form,
                'table' => $this->uniqueName($this->sqlName($display, 'form'), $used, 55),
                'displayName' => $display,
            ];
        }
        return $out;
    }

    /** Lowercase snake-case identifier from arbitrary text; never empty. */
    private function sqlName(string $raw, string $fallback): string
    {
        $s = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '_', $raw) ?? '', '_'));
        if ($s === '') {
            $s = $fallback;
        }
        if (preg_match('/^[0-9]/', $s) === 1) {
            $s = 'f_' . $s;
        }
        return substr($s, 0, 60);
    }

    /**
     * A constraint name within MySQL's 64-character identifier limit: a name built from a long
     * table and column name keeps its first 51 characters and gains a hash of the whole name, so
     * it stays distinct from its neighbours and is the same on every export.
     */
    private static function constraintName(string $name): string
    {
        return strlen($name) <= 64 ? $name : substr($name, 0, 51) . '_' . substr(hash('sha256', $name), 0, 12);
    }

    /** @param array<string, true> $used */
    private function uniqueName(string $base, array &$used, int $maxLen = 60): string
    {
        $name = substr($base, 0, $maxLen);
        $n = 2;
        while (isset($used[$name])) {
            $suffix = '_' . $n++;
            $name = substr($base, 0, $maxLen - strlen($suffix)) . $suffix;
        }
        $used[$name] = true;
        return $name;
    }

    /**
     * A private copy of a form's database with its records as they are now: one read
     * transaction, as account backups do (a checkpoint and a copy can leave out committed rows,
     * and catch the file mid-write), and the rows of its app's table where they are kept there.
     *
     * @param array{form: array, table: string, displayName: string} $ef
     * @param list<string> $warnings what the copy does not have is added
     * @return bool false when the form has no database
     */
    private function stageForm(array $ef, string $staged, array &$warnings): bool
    {
        $formId = (string) $ef['form']['id'];
        $records = $this->apps->tableRecords();
        if (!$this->sqlite->formDatabaseExists($formId)) {
            if ($records->binding($formId) === null) {
                return false;
            }
            $this->sqlite->getFormDatabase($formId, true);
        }
        $inTable = null;
        $unread = null;
        try {
            (new SqliteSnapshot())->snapshot($this->sqlite->getFormDbPath($formId), $staged, ['responses'], static function (string $copy) use ($records, $formId, &$inTable, &$unread): void {
                try {
                    $inTable = $records->copyOver($formId, $copy);
                } catch (\Throwable $e) {
                    $unread = $e;
                }
            });
        } catch (SqliteSnapshotException $e) {
            throw new \RuntimeException("Could not snapshot the database for \"{$ef['displayName']}\"", 0, $e);
        }
        if ($unread !== null) {
            $this->logger->error('Data export: an app\'s table could not be read', ['formId' => $formId, 'error' => $unread->getMessage()]);
            $warnings[] = "\"{$ef['displayName']}\" keeps its records in an app's database, which could not be read: its current records are not in this export. Export again shortly.";
        } elseif ($inTable === false) {
            $warnings[] = "\"{$ef['displayName']}\" names an app's table that is no longer there: this export has only the records in the form's own database.";
        }
        return true;
    }

    /** Distinct script-computed field names present in a form's data. @return string[] */
    private function computedNames(PDO $db): array
    {
        try {
            return array_map('strval', $db->query('SELECT DISTINCT field_name FROM computed ORDER BY field_name')->fetchAll(PDO::FETCH_COLUMN));
        } catch (\Throwable $e) {
            return [];
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // SQLite bundle
    // ─────────────────────────────────────────────────────────────────────────

    /** Export the app's data as a zip of SQLite snapshots + schema.json (+ uploads). Returns the zip path. */
    public function exportSqliteBundle(array $app): string
    {
        $exportForms = $this->exportForms($app);
        $tmpBase = $this->tmpDir();
        $staging = $tmpBase . '/app-data-' . bin2hex(random_bytes(6));
        if (!mkdir($staging, 0700, true)) {
            throw new \RuntimeException('Could not create export staging directory');
        }
        $zipPath = $tmpBase . '/app-data-' . bin2hex(random_bytes(6)) . '.zip';

        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            $this->removeDir($staging);
            throw new \RuntimeException('Could not create the export archive');
        }

        try {
            $schemaForms = [];
            $warnings = [];
            foreach ($exportForms as $ef) {
                $form = $ef['form'];
                $formId = (string) $form['id'];
                $entry = [
                    'formId' => $formId,
                    'name' => $ef['displayName'],
                    'title' => $form['title'] ?? '',
                    'description' => $form['description'] ?? '',
                    'sqliteFile' => null,
                    'responseCount' => 0,
                    'fields' => array_map(static function ($f) {
                        $entry = [
                            'id' => $f['id'] ?? '',
                            'type' => $f['type'] ?? '',
                            'label' => $f['label'] ?? '',
                            'required' => (bool) ($f['required'] ?? false),
                            'options' => $f['properties']['options'] ?? null,
                        ];
                        if (($f['type'] ?? '') === 'linked_record') {
                            $entry['targetFormId'] = $f['properties']['targetFormId'] ?? null;
                            $entry['allowMultiple'] = (bool) ($f['properties']['allowMultiple'] ?? false);
                        }
                        return $entry;
                    }, $form['fields'] ?? []),
                ];

                $staged = $staging . '/' . $ef['table'] . '.sqlite';
                if ($this->stageForm($ef, $staged, $warnings)) {
                    try {
                        $entry['responseCount'] = (int) (new PDO('sqlite:' . $staged))->query('SELECT COUNT(*) FROM responses')->fetchColumn();
                    } catch (\Throwable $e) {
                        // informational only
                    }
                    $entry['sqliteFile'] = 'data/' . $ef['table'] . '.sqlite';
                    $zip->addFile($staged, $entry['sqliteFile']);

                    // Uploaded files referenced by this form's answers.
                    $dir = $this->uploadsPath . '/' . preg_replace('/[^a-zA-Z0-9\-]/', '', $formId);
                    if (is_dir($dir)) {
                        foreach (scandir($dir) ?: [] as $name) {
                            if ($name === '.' || $name === '..' || $name === '.pending') {
                                continue;
                            }
                            $abs = $dir . '/' . $name;
                            if (is_file($abs) && !is_link($abs) && is_file($dir . '/.pending/' . $name) === false) {
                                $zip->addFile($abs, 'files/' . $ef['table'] . '/' . $name);
                            }
                        }
                    }
                }
                $schemaForms[] = $entry;
            }

            $schema = [
                'kind' => 'formlogic.appDataExport',
                'formatVersion' => 1,
                'exportedAt' => gmdate('c'),
                'app' => [
                    'id' => $app['id'] ?? '',
                    'name' => $app['name'] ?? '',
                    'slug' => $app['slug'] ?? '',
                    'description' => $app['description'] ?? '',
                ],
                'forms' => $schemaForms,
                'warnings' => $warnings,
            ];
            $zip->addFromString('schema.json', json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
            $zip->addFromString('README.txt', $this->bundleReadme()
                . ($warnings === [] ? '' : "\n\nNOT IN THIS EXPORT\n==================\n\n- " . implode("\n- ", $warnings) . "\n"));

            if (!$zip->close()) {
                throw new \RuntimeException('Could not finalize the export archive');
            }
            return $zipPath;
        } catch (\Throwable $e) {
            @$zip->close();
            @unlink($zipPath);
            throw $e;
        } finally {
            $this->removeDir($staging);
        }
    }

    private function bundleReadme(): string
    {
        return <<<TXT
FormLogic app data export
=========================

data/<form>.sqlite   One SQLite database per form. Open with any SQLite client.
                     Tables: responses (id, answers JSON keyed by field id,
                     metadata JSON, status, submitted_at, updated_at — times in
                     UTC), computed (script-set values), tags, fields (the form
                     structure), script_logs.
files/<form>/        Uploaded files. A file_upload answer inside responses.answers
                     references them by storedFilename.
schema.json          The app + every form's field definitions (id, type, label,
                     options) — the key for reading responses.answers. Anything
                     that could not be included is named under "warnings".

Prefer plain SQL? The same export is available as a MySQL or SQL Server dump
(forms as tables, records as rows) from the app's Records page.
TXT;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // SQL dumps (MySQL / SQL Server)
    // ─────────────────────────────────────────────────────────────────────────

    /** Export the app's data as a relational SQL dump. Returns the .sql file path. */
    public function exportSqlDump(array $app, string $dialect): string
    {
        $path = $this->tmpDir() . '/app-data-' . bin2hex(random_bytes(6)) . '.sql';
        $fh = fopen($path, 'wb');
        if ($fh === false) {
            throw new \RuntimeException('Could not create the export file');
        }
        try {
            $this->generateSqlDump($app, $dialect, static function (string $text, bool $isStatement) use ($fh): void {
                fwrite($fh, $isStatement ? $text . ";\n\n" : $text . "\n");
            });
            fclose($fh);
            return $path;
        } catch (\Throwable $e) {
            @fclose($fh);
            @unlink($path);
            throw $e;
        }
    }

    /**
     * Generate the dump through $sink(text, isStatement): statements arrive
     * WITHOUT a terminator (the file writer adds ";"); comments/blank lines
     * arrive with isStatement=false. Split out so tests can execute each
     * statement against a real server.
     */
    public function generateSqlDump(array $app, string $dialect, callable $sink): void
    {
        if (!in_array($dialect, ['mysql', 'mssql'], true)) {
            throw new \InvalidArgumentException('Unknown SQL dialect');
        }
        $staging = $this->tmpDir() . '/app-data-' . bin2hex(random_bytes(6));
        try {
            $this->writeSqlDump($app, $dialect, $sink, $staging);
        } finally {
            if (is_dir($staging)) {
                $this->removeDir($staging);
            }
        }
    }

    /** @param string $staging a directory of this dump's own, made when a form needs a copy */
    private function writeSqlDump(array $app, string $dialect, callable $sink, string $staging): void
    {
        $exportForms = $this->exportForms($app);
        // E2EE §9.2 gate (defensive — a private form can never be attached to an
        // app in P3, but refuse loudly rather than emit per-field columns of
        // ciphertext): SQL dumps interpret answers; the sqlite bundle stays
        // allowed as it copies the database files verbatim.
        $this->formEncryption ??= new FormEncryptionService($this->mysql);
        foreach ($exportForms as $ef) {
            if ($this->formEncryption->isPrivate((string) $ef['form']['id'])) {
                throw new PrivateFormEncryptedException('This app contains a private (end-to-end encrypted) form — SQL dumps are unavailable (private_form_encrypted).');
            }
        }
        $tableByFormId = [];
        foreach ($exportForms as $ef) {
            $tableByFormId[(string) $ef['form']['id']] = $ef['table'];
        }
        $usedTables = array_fill_keys(array_values($tableByFormId), true);

        // Where each form's records are read: its own database, or a copy with those of the app's
        // table it is kept in.
        $warnings = [];
        $databases = [];
        $idLength = 36;
        foreach ($exportForms as $ef) {
            $formId = (string) $ef['form']['id'];
            if ($this->apps->tableRecords()->binding($formId) !== null) {
                if (!is_dir($staging) && !mkdir($staging, 0700, true)) {
                    throw new \RuntimeException('Could not create export staging directory');
                }
                $staged = $staging . '/' . $ef['table'] . '.sqlite';
                $databases[$formId] = $this->stageForm($ef, $staged, $warnings) ? $staged : null;
            } else {
                $databases[$formId] = $this->sqlite->formDatabaseExists($formId) ? $this->sqlite->getFormDbPath($formId) : null;
            }
            if ($databases[$formId] !== null) {
                // An app's own table can have longer keys than the ids given here. All of them get
                // the longer column: SQL Server wants a foreign key as long as what it names.
                $longest = (int) $this->openForm($formId, $databases[$formId])->query('SELECT MAX(LENGTH(id)) FROM responses')->fetchColumn();
                $idLength = max($idLength, $longest > 36 ? 255 : 36);
            }
        }

        $sink('-- FormLogic app data export — ' . ($dialect === 'mysql' ? 'MySQL' : 'SQL Server') . ' dialect', false);
        $sink('-- App: ' . self::commentText((string) ($app['name'] ?? '')) . ' (' . self::commentText((string) ($app['slug'] ?? '')) . ')', false);
        $sink('-- Exported (UTC): ' . gmdate('Y-m-d H:i:s'), false);
        $sink('-- One table per form; one row per record. submitted_at / updated_at are UTC.', false);
        $sink('-- Zone-less datetime answers are the wall-clock time the respondent picked.', false);
        $sink('-- Multi-value answers (checkboxes, files, locations) are JSON text.', false);
        $sink('-- Relations: single linked-record fields are FOREIGN KEY columns; multi-link', false);
        $sink('-- fields also get a <table>_<field>_links junction table (source_id, target_id,', false);
        $sink('-- position). Constraints are added LAST without validating existing rows, so a', false);
        $sink('-- dangling link (deleted target) never blocks the load.', false);
        foreach ($warnings as $warning) {
            $sink('-- WARNING: ' . self::commentText($warning), false);
        }
        $sink('', false);
        if ($dialect === 'mysql') {
            $sink('SET NAMES utf8mb4', true);
            $sink('SET FOREIGN_KEY_CHECKS = 0', true);
            // String literals use backslash escapes (see mysqlString), which a server running
            // with NO_BACKSLASH_ESCAPES reads as plain characters: drop that mode for the load.
            $sink('SET @formlogic_sql_mode = @@SESSION.sql_mode', true);
            $sink("SET SESSION sql_mode = TRIM(BOTH ',' FROM REPLACE(CONCAT(',', @@SESSION.sql_mode, ','), ',NO_BACKSLASH_ESCAPES,', ','))", true);
            $sink('', false);
        }

        $fkAlters = [];
        foreach ($exportForms as $ef) {
            $path = $databases[(string) $ef['form']['id']];
            $db = $path === null ? null : $this->openForm((string) $ef['form']['id'], $path);
            $this->dumpFormTable($ef, $db, $idLength, $dialect, $sink, $tableByFormId, $usedTables, $fkAlters);
        }

        if ($fkAlters !== []) {
            $sink('-- Relations (added last so table order and dangling links never block the load)', false);
            foreach ($fkAlters as $alter) {
                $sink($alter, true);
            }
            $sink('', false);
        }
        if ($dialect === 'mysql') {
            $sink('SET FOREIGN_KEY_CHECKS = 1', true);
            $sink('SET SESSION sql_mode = @formlogic_sql_mode', true);
        }
    }

    /** The database at a path writeSqlDump() read a form's records from: the form's own, or its copy. */
    private function openForm(string $formId, string $path): PDO
    {
        return $path === $this->sqlite->getFormDbPath($formId)
            ? $this->sqlite->getFormDatabase($formId)
            : new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    /**
     * Text placed in a "--" comment line. The comment ends at a line break, so anything after
     * one in a name (a form's display name, an app's name, a linked_record target id, which is
     * free text a pack can ship) would be read by the loading client as SQL. Line breaks and
     * other control characters become spaces; a backslash (mysql client commands) and "$("
     * (sqlcmd variables) are defused too.
     */
    private static function commentText(string $text): string
    {
        $flat = preg_replace('/[\p{Cc}\p{Zl}\p{Zp}]/u', ' ', $text);
        if (!is_string($flat)) {
            $flat = (string) preg_replace('/[^\x20-\x7E]/', '?', $text); // not valid UTF-8
        }
        return str_replace(['\\', '$('], ['/', '$ ('], $flat);
    }

    /**
     * @param array{form: array, table: string, displayName: string} $ef
     * @param array<string,string> $tableByFormId export table name per form id
     * @param array<string,true> $usedTables all table names claimed so far (junction names join it)
     * @param string[] $fkAlters collected ALTER TABLE … FOREIGN KEY statements (emitted last)
     * @param PDO|null $db where the form's records are read, null when it has none
     * @param int $idLength of every column that holds a record's id
     */
    private function dumpFormTable(array $ef, ?PDO $db, int $idLength, string $dialect, callable $sink, array $tableByFormId, array &$usedTables, array &$fkAlters): void
    {
        $form = $ef['form'];
        $formId = (string) $form['id'];
        $table = $ef['table'];
        $q = fn (string $ident): string => $dialect === 'mysql' ? "`{$ident}`" : "[{$ident}]";
        $tq = fn (string $t): string => $dialect === 'mysql' ? "`{$t}`" : "[dbo].[{$t}]";

        $idType = ($dialect === 'mysql' ? 'VARCHAR' : 'NVARCHAR') . "({$idLength})";

        // Columns: field columns first (deduped against the reserved meta names),
        // then script-computed columns, then the meta columns.
        $used = [];
        foreach (self::META_COLUMNS as $m) {
            $used[$m] = true;
        }
        $fieldCols = [];
        foreach ($form['fields'] ?? [] as $f) {
            $type = (string) ($f['type'] ?? '');
            // Display-only pseudo fields hold no data.
            if (in_array($type, ['section', 'statement', 'welcome_screen', 'thank_you'], true)) {
                continue;
            }
            $link = null;
            if ($type === 'linked_record') {
                $targetFormId = (string) ($f['properties']['targetFormId'] ?? '');
                $link = [
                    'targetFormId' => $targetFormId,
                    'targetTable' => $tableByFormId[$targetFormId] ?? null,
                    'multi' => (bool) ($f['properties']['allowMultiple'] ?? false),
                ];
            }
            $fieldCols[] = [
                'column' => $this->uniqueName($this->sqlName((string) ($f['id'] ?? ''), 'field'), $used),
                'fieldId' => (string) ($f['id'] ?? ''),
                'type' => $type,
                'label' => (string) ($f['label'] ?? ''),
                'link' => $link,
            ];
        }
        $computedCols = [];
        foreach ($db ? $this->computedNames($db) : [] as $name) {
            $computedCols[] = [
                'column' => $this->uniqueName($this->sqlName('computed_' . $name, 'computed'), $used),
                'name' => $name,
            ];
        }

        $sink('-- ' . self::commentText((string) $ef['displayName']) . ' (' . self::commentText($formId) . ')', false);
        if ($dialect === 'mysql') {
            $sink("DROP TABLE IF EXISTS {$q($table)}", true);
        } else {
            $sink("IF OBJECT_ID(N'dbo.{$table}', N'U') IS NOT NULL DROP TABLE [dbo].[{$table}]", true);
        }

        $lines = [];
        $lines[] = "  {$q('id')} {$idType} NOT NULL PRIMARY KEY";
        $lines[] = "  {$q('status')} " . ($dialect === 'mysql' ? 'VARCHAR(32)' : 'NVARCHAR(32)') . ' NULL';
        foreach ($fieldCols as $c) {
            $comment = $dialect === 'mysql'
                ? ' COMMENT ' . $this->mysqlString($c['label'] !== '' ? $c['label'] : $c['fieldId'])
                : '';
            // A single linked-record holds ONE target response id → a real,
            // FK-able key column. Multi links stay JSON (junction table below).
            $colType = ($c['link'] !== null && !$c['link']['multi'])
                ? $idType
                : $this->columnType($c['type'], $dialect);
            $lines[] = "  {$q($c['column'])} {$colType} NULL{$comment}";
        }
        foreach ($computedCols as $c) {
            $comment = $dialect === 'mysql' ? ' COMMENT ' . $this->mysqlString('script-computed: ' . $c['name']) : '';
            $lines[] = "  {$q($c['column'])} {$this->textType($dialect)} NULL{$comment}";
        }
        $lines[] = "  {$q('tags')} {$this->textType($dialect)} NULL";
        $lines[] = "  {$q('metadata')} {$this->textType($dialect)} NULL";
        $lines[] = "  {$q('submitted_at')} " . ($dialect === 'mysql' ? 'DATETIME' : 'DATETIME2') . ' NULL';
        $lines[] = "  {$q('updated_at')} " . ($dialect === 'mysql' ? 'DATETIME' : 'DATETIME2') . ' NULL';

        $create = "CREATE TABLE " . ($dialect === 'mysql' ? $q($table) : "[dbo].[{$table}]") . " (\n" . implode(",\n", $lines) . "\n)"
            . ($dialect === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '');
        $sink($create, true);

        // Relations. Single links: an FK straight on the column. Multi links: a
        // junction table (source_id, target_id, position). Constraints land in
        // $fkAlters (emitted after ALL tables + data, unvalidated) so table
        // order and dangling links never block the load. A link whose target
        // form isn't part of this app is documented but not constrained.
        $junctions = [];
        foreach ($fieldCols as $i => $c) {
            if ($c['link'] === null) {
                continue;
            }
            if ($c['link']['targetTable'] === null) {
                $sink("-- note: {$table}.{$c['column']} references form " . self::commentText($c['link']['targetFormId']) . ', which is not part of this app — no constraint emitted', false);
                continue;
            }
            $target = $c['link']['targetTable'];
            if (!$c['link']['multi']) {
                $fkAlters[] = $dialect === 'mysql'
                    ? "ALTER TABLE {$tq($table)} ADD CONSTRAINT `" . self::constraintName("fk_{$table}_{$c['column']}") . "` FOREIGN KEY ({$q($c['column'])}) REFERENCES {$tq($target)} (`id`)"
                    : "ALTER TABLE {$tq($table)} WITH NOCHECK ADD CONSTRAINT [fk_{$table}_{$c['column']}] FOREIGN KEY ({$q($c['column'])}) REFERENCES {$tq($target)} ([id])";
                continue;
            }
            $jt = $this->uniqueName($this->sqlName($table . '_' . $c['column'] . '_links', 'links'), $usedTables);
            $junctions[$i] = self::junction($jt);
            if ($dialect === 'mysql') {
                $sink("DROP TABLE IF EXISTS {$q($jt)}", true);
                $sink("CREATE TABLE {$q($jt)} (\n  `source_id` {$idType} NOT NULL,\n  `target_id` {$idType} NOT NULL,\n  `position` INT NOT NULL,\n  PRIMARY KEY (`source_id`, `position`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci", true);
                $fkAlters[] = "ALTER TABLE {$q($jt)} ADD CONSTRAINT `" . self::constraintName("fk_{$jt}_source") . "` FOREIGN KEY (`source_id`) REFERENCES {$tq($table)} (`id`)";
                $fkAlters[] = "ALTER TABLE {$q($jt)} ADD CONSTRAINT `" . self::constraintName("fk_{$jt}_target") . "` FOREIGN KEY (`target_id`) REFERENCES {$tq($target)} (`id`)";
            } else {
                $sink("IF OBJECT_ID(N'dbo.{$jt}', N'U') IS NOT NULL DROP TABLE [dbo].[{$jt}]", true);
                $sink("CREATE TABLE [dbo].[{$jt}] (\n  [source_id] {$idType} NOT NULL,\n  [target_id] {$idType} NOT NULL,\n  [position] INT NOT NULL,\n  PRIMARY KEY ([source_id], [position])\n)", true);
                $fkAlters[] = "ALTER TABLE [dbo].[{$jt}] WITH NOCHECK ADD CONSTRAINT [fk_{$jt}_source] FOREIGN KEY ([source_id]) REFERENCES {$tq($table)} ([id])";
                $fkAlters[] = "ALTER TABLE [dbo].[{$jt}] WITH NOCHECK ADD CONSTRAINT [fk_{$jt}_target] FOREIGN KEY ([target_id]) REFERENCES {$tq($target)} ([id])";
            }
        }
        $flushJunctions = function () use (&$junctions, $dialect, $sink, $q): void {
            foreach ($junctions as &$j) {
                if ($j['rows'] === []) {
                    continue;
                }
                $head = 'INSERT INTO ' . ($dialect === 'mysql' ? $q($j['table']) : "[dbo].[{$j['table']}]")
                    . ($dialect === 'mysql'
                        ? ' (`source_id`, `target_id`, `position`)'
                        : ' ([source_id], [target_id], [position])')
                    . " VALUES\n";
                foreach (array_chunk($j['rows'], self::INSERT_BATCH) as $chunk) {
                    $sink($head . implode(",\n", $chunk), true);
                }
                $j['rows'] = [];
            }
            unset($j);
        };

        if ($db === null) {
            $sink('', false);
            return;
        }

        $columnList = array_merge(
            [$q('id'), $q('status')],
            array_map(static fn ($c) => $q($c['column']), $fieldCols),
            array_map(static fn ($c) => $q($c['column']), $computedCols),
            [$q('tags'), $q('metadata'), $q('submitted_at'), $q('updated_at')]
        );
        $insertHead = 'INSERT INTO ' . ($dialect === 'mysql' ? $q($table) : "[dbo].[{$table}]")
            . ' (' . implode(', ', $columnList) . ") VALUES\n";

        // Paged from the last row read, not by offset: a record deleted during the dump would hide
        // the row after it.
        $afterRow = 0;
        $rowsBuffer = [];
        while (true) {
            $stmt = $db->prepare('SELECT rowid AS row_number, id, answers, metadata, status, submitted_at, updated_at FROM responses WHERE rowid > :after ORDER BY rowid LIMIT :lim');
            $stmt->bindValue('lim', self::ROW_BATCH, PDO::PARAM_INT);
            $stmt->bindValue('after', $afterRow, PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if ($rows === []) {
                break;
            }
            $afterRow = (int) $rows[array_key_last($rows)]['row_number'];

            [$computedByResponse, $tagsByResponse] = $this->childRows($db, array_column($rows, 'id'));

            foreach ($rows as $row) {
                $answers = json_decode((string) $row['answers'], true);
                $answers = is_array($answers) ? $answers : [];
                $vals = [
                    $this->stringLiteral((string) $row['id'], $dialect),
                    $this->stringLiteral((string) ($row['status'] ?? 'submitted'), $dialect),
                ];
                foreach ($fieldCols as $i => $c) {
                    $v = $answers[$c['fieldId']] ?? null;
                    if ($c['link'] !== null && !$c['link']['multi']) {
                        // Single link: one target id in a key column (a stray
                        // array from legacy data collapses to its first entry).
                        if (is_array($v)) {
                            $v = $v[0] ?? null;
                        }
                        $v = is_int($v) ? (string) $v : $v; // the key of a row in an app's table
                        $vals[] = (is_string($v) && $v !== '') ? $this->stringLiteral($v, $dialect) : 'NULL';
                        continue;
                    }
                    if ($c['link'] !== null && isset($junctions[$i])) {
                        // Multi link: junction rows alongside the JSON column.
                        $ids = is_array($v) ? $v : ($v !== null && $v !== '' ? [$v] : []);
                        $pos = 0;
                        foreach ($ids as $targetId) {
                            $targetId = is_int($targetId) ? (string) $targetId : $targetId;
                            if (is_string($targetId) && $targetId !== '') {
                                $junctions[$i]['rows'][] = '(' . $this->stringLiteral((string) $row['id'], $dialect)
                                    . ', ' . $this->stringLiteral($targetId, $dialect) . ', ' . $pos++ . ')';
                            }
                        }
                    }
                    $vals[] = $this->sqlValue($v, $c['type'], $dialect);
                }
                foreach ($computedCols as $c) {
                    $vals[] = $this->sqlValue($computedByResponse[$row['id']][$c['name']] ?? null, 'computed', $dialect);
                }
                $tags = $tagsByResponse[$row['id']] ?? [];
                $vals[] = $tags === [] ? 'NULL' : $this->stringLiteral(json_encode($tags) ?: '[]', $dialect);
                $meta = (string) ($row['metadata'] ?? '');
                $vals[] = ($meta === '' || $meta === 'null') ? 'NULL' : $this->stringLiteral($meta, $dialect);
                $vals[] = $this->datetimeLiteral((string) ($row['submitted_at'] ?? ''), $dialect);
                $vals[] = $this->datetimeLiteral((string) ($row['updated_at'] ?? ''), $dialect);

                $rowsBuffer[] = '(' . implode(', ', $vals) . ')';
                if (count($rowsBuffer) >= self::INSERT_BATCH) {
                    $sink($insertHead . implode(",\n", $rowsBuffer), true);
                    $rowsBuffer = [];
                }
            }
            $flushJunctions();
        }
        if ($rowsBuffer !== []) {
            $sink($insertHead . implode(",\n", $rowsBuffer), true);
        }
        $flushJunctions();
        $sink('', false);
    }

    /**
     * A multi link's junction table and the row tuples waiting to be written to it.
     * The rows start empty and are added to as responses are read, after the
     * closure that flushes them is made; the shape says what they become, so the
     * flush is analysed as code that runs.
     *
     * @return array{table: string, rows: list<string>}
     */
    private static function junction(string $table): array
    {
        return ['table' => $table, 'rows' => []];
    }

    /**
     * Batch-load computed values + tags for a set of response ids.
     *
     * @param string[] $ids
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, string[]>}
     */
    private function childRows(PDO $db, array $ids): array
    {
        $computed = [];
        $tags = [];
        if ($ids === []) {
            return [$computed, $tags];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        try {
            $stmt = $db->prepare("SELECT response_id, field_name, field_value FROM computed WHERE response_id IN ($ph)");
            $stmt->execute($ids);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $decoded = json_decode((string) $r['field_value'], true);
                $computed[(string) $r['response_id']][(string) $r['field_name']] = $decoded ?? $r['field_value'];
            }
        } catch (\Throwable $e) {
            // computed table may not exist on very old form DBs
        }
        try {
            $stmt = $db->prepare("SELECT response_id, tag FROM tags WHERE response_id IN ($ph) ORDER BY id");
            $stmt->execute($ids);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $tags[(string) $r['response_id']][] = (string) $r['tag'];
            }
        } catch (\Throwable $e) {
            // ditto
        }
        return [$computed, $tags];
    }

    private function textType(string $dialect): string
    {
        return $dialect === 'mysql' ? 'LONGTEXT' : 'NVARCHAR(MAX)';
    }

    /** SQL column type for a field type. Freeform text stays TEXT so no value can overflow the column. */
    private function columnType(string $fieldType, string $dialect): string
    {
        switch ($fieldType) {
            case 'number':
            case 'rating':
            case 'scale':
                return $dialect === 'mysql' ? 'DOUBLE' : 'FLOAT';
            case 'date':
                return 'DATE';
            case 'time':
                return 'TIME';
            case 'datetime':
                return $dialect === 'mysql' ? 'DATETIME' : 'DATETIME2';
            default:
                return $this->textType($dialect);
        }
    }

    /** Render one answer as a SQL literal for its column type (unparseable → NULL for typed columns). */
    private function sqlValue(mixed $v, string $fieldType, string $dialect): string
    {
        if ($v === null || $v === '' || (is_array($v) && $v === [])) {
            return 'NULL';
        }
        switch ($fieldType) {
            case 'number':
            case 'rating':
            case 'scale':
                // "1e999" is numeric to PHP and infinite as a float; INF is no SQL literal.
                return is_numeric($v) && is_finite((float) $v) ? (string) (float) $v : 'NULL';
            case 'date':
                return (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}/', $v) === 1)
                    ? $this->stringLiteral(substr($v, 0, 10), $dialect)
                    : 'NULL';
            case 'time':
                if (is_string($v) && preg_match('/^(\d{2}:\d{2})(:\d{2})?$/', trim($v), $m) === 1) {
                    return $this->stringLiteral($m[1] . ($m[2] ?? ':00'), $dialect);
                }
                return 'NULL';
            case 'datetime':
                return $this->datetimeLiteral(is_string($v) ? $v : '', $dialect);
            default:
                if (is_bool($v)) {
                    return $this->stringLiteral($v ? 'true' : 'false', $dialect);
                }
                if (is_array($v) || is_object($v)) {
                    return $this->stringLiteral(json_encode($v, JSON_UNESCAPED_SLASHES) ?: 'null', $dialect);
                }
                return $this->stringLiteral((string) $v, $dialect);
        }
    }

    /**
     * A DATETIME literal from the stored value. Offset-less values ("Y-m-d H:i:s"
     * server timestamps, "Y-m-dTH:i" datetime-local answers) pass through as the
     * wall clock they are; full ISO instants are converted to UTC.
     */
    private function datetimeLiteral(string $v, string $dialect): string
    {
        $v = trim($v);
        if ($v === '') {
            return 'NULL';
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})(:\d{2})?$/', $v, $m) === 1) {
            return $this->stringLiteral($m[1] . ' ' . $m[2] . ($m[3] ?? ':00'), $dialect);
        }
        if (preg_match('/[Zz]$|[+-]\d{2}:?\d{2}$/', $v) === 1) {
            try {
                $d = new \DateTimeImmutable($v);
                return $this->stringLiteral($d->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $dialect);
            } catch (\Throwable $e) {
                return 'NULL';
            }
        }
        return 'NULL';
    }

    private function stringLiteral(string $s, string $dialect): string
    {
        return $dialect === 'mysql' ? $this->mysqlString($s) : $this->mssqlString($s);
    }

    private function mysqlString(string $s): string
    {
        // A quote is doubled, not backslash-escaped: under NO_BACKSLASH_ESCAPES "\'" is a
        // backslash and then the closing quote, and the rest of the value would be read as
        // SQL. Doubled, it stays inside the literal in either mode (and the dump's header
        // drops that mode, so the backslash escapes load exactly).
        return "'" . str_replace(
            ['\\', "'", "\r", "\n", "\0", "\x1a"],
            ['\\\\', "''", '\\r', '\\n', '\\0', '\\Z'],
            $s
        ) . "'";
    }

    private function mssqlString(string $s): string
    {
        // N'…' (unicode); the only escape is doubling quotes. NULs can't live in
        // a T-SQL literal — strip them.
        $s = str_replace("\0", '', $s);
        if (!preg_match('/[\r\n]|\$\(/', $s)) {
            return "N'" . str_replace("'", "''", $s) . "'";
        }
        // sqlcmd and SSMS read the script line by line before SQL Server sees it: a line that is
        // just GO ends the batch and a `:!!` line runs a command, inside a literal or not, and
        // "$(name)" is replaced anywhere. So a line break is written as NCHAR(13) / NCHAR(10) and
        // "$(" is split across two literals. The NVARCHAR(MAX) start keeps the concatenation from
        // being cut at 4000 characters.
        $out = "CAST(N'' AS NVARCHAR(MAX))";
        foreach (preg_split('/(\r|\n|\$(?=\())/', $s, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $piece) {
            $out .= '+' . match ($piece) {
                "\r" => 'NCHAR(13)',
                "\n" => 'NCHAR(10)',
                '$' => "N'\$'",
                default => "N'" . str_replace("'", "''", $piece) . "'",
            };
        }
        return $out;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Temp-file plumbing (mirrors AccountBackupService)
    // ─────────────────────────────────────────────────────────────────────────

    private function tmpDir(): string
    {
        // In our own storage, not the system's: on a shared machine anyone could make that folder first.
        $dir = dirname(__DIR__, 2) . '/storage/tmp/app-exports';
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Could not create the export temp directory');
        }
        // Opportunistic sweep of leftovers older than 2h (crashed/abandoned exports).
        foreach (glob($dir . '/app-data-*') ?: [] as $old) {
            $mtime = @filemtime($old);
            if ($mtime === false || $mtime >= time() - 7200) {
                continue;
            }
            if (is_dir($old)) {
                $this->removeDir($old);
            } elseif (is_file($old)) {
                @unlink($old);
            }
        }
        return $dir;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $f) {
            if ($f !== '.' && $f !== '..') {
                $p = $dir . '/' . $f;
                is_dir($p) ? $this->removeDir($p) : @unlink($p);
            }
        }
        @rmdir($dir);
    }
}
