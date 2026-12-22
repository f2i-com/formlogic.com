<?php

declare(strict_types=1);

namespace FormLogic\Services;

use FormLogic\Database\MySQLConnection;
use FormLogic\Database\SQLiteConnection;
use FormLogic\Helpers\RecordLabel;
use PDO;

/**
 * Runs a no-code report spec against a form's response SQLite database — optionally JOINing related
 * forms through their linked_record relationships — and returns a normalised result (table rows /
 * chart series / a single KPI value).
 *
 * SAFE BY CONSTRUCTION — there is NO user SQL:
 *  - field ids are whitelisted (`[A-Za-z0-9_]`) and validated against the form definitions; a ref whose
 *    sanitised form differs is rejected,
 *  - joins are only allowed along a real linked_record relationship (validated by the caller), and joined
 *    rows are status-filtered AND permission-scoped in the ON clause (a view-own caller only sees theirs),
 *  - operators / aggregates / date-buckets / relative-date ops / join types are whitelisted,
 *  - every value is bound as a parameter; comparisons are type-aware (numeric CAST, date normalisation),
 *  - results are row-capped and attached databases are DETACHed afterwards.
 *
 * Field refs: "<fieldId>" (base), "<joinFormId>::<fieldId>" (joined), or the pseudo-fields
 * "__submitted_at" (submission time) and "__status" (workflow status).
 */
class ReportService
{
    private const OPS = ['eq' => '=', 'ne' => '!=', 'gt' => '>', 'lt' => '<', 'gte' => '>=', 'lte' => '<='];
    private const DATE_OPS = ['last_n_days', 'this_month', 'this_year', 'today'];
    private const AGGS = ['count', 'countDistinct', 'sum', 'avg', 'min', 'max'];
    private const BUCKETS = ['none', 'day', 'month', 'year'];
    private const VIZ = ['table', 'bar', 'line', 'area', 'pie', 'donut', 'kpi'];
    // Chart types that group + aggregate into a series (label/value pairs).
    private const SERIES_VIZ = ['bar', 'line', 'area', 'pie', 'donut'];
    private const SKIP_TYPES = ['welcome_screen', 'thank_you', 'statement', 'section', 'signature', 'file_upload'];
    /** A calculated field may hold text too: numeric() and compare() read it as a number where it is one. */
    private const NUMERIC_TYPES = ['number', 'rating', 'scale', 'calculated'];
    private const DATE_TYPES = ['date', 'datetime'];
    // dateRange quick presets that constrain the query ('all' / unknown values add no constraint).
    private const RANGE_PRESETS = ['7d', '30d', '90d', 'thisMonth', 'ytd'];
    // Chart types that accept a seriesBy second dimension (pie/donut/kpi stay single-dimension).
    private const SERIESBY_VIZ = ['bar', 'line', 'area'];
    // Row cap for the two-dimensional (groupBy × seriesBy) aggregation before the PHP pivot.
    private const MAX_PIVOT_CELLS = 2000;
    private const MAX_FILTERS = 25;
    // Drafts + archived never appear in reports; everything else (submitted, reviewed, approved, …) does.
    private const HIDDEN_STATUSES = "('draft', 'archived')";

    /**
     * The most values of one answer a report unnests. Two dimensions multiply, and an answer can
     * be text that merely parses as a long array: unbounded, one row was a trillion steps inside
     * SQLite, where no limit reaches it. No choice field has this many options.
     */
    private const MAX_UNNESTED_VALUES = 100;

    public function __construct(
        private SQLiteConnection $sqlite,
        private ?FormService $formService = null,
        private MySQLConnection|PDO|null $mysql = null,
        private ?NativeAppService $nativeApps = null,
    ) {}

    private ?FormEncryptionService $formEncryption = null;

    /**
     * E2EE §9.2 gate (docs/E2EE_PRIVATE_FORMS_PLAN.md): reports aggregate over
     * `answers` — on a private form that column is ciphertext, so every report
     * (base form AND every joined form) refuses loudly instead of returning
     * wrong/empty aggregates. Skipped only when no MySQL connection was injected
     * (narrow unit fixtures) — every controller wires one.
     *
     * @throws PrivateFormEncryptedException
     */
    private function assertNotPrivateForm(string $formId): void
    {
        if ($formId === '' || $this->mysql === null) {
            return;
        }
        $this->formEncryption ??= new FormEncryptionService($this->mysql);
        if ($this->formEncryption->isPrivate($formId)) {
            throw new PrivateFormEncryptedException('Reports are not available on private (end-to-end encrypted) forms — open the records to view them (private_form_encrypted).');
        }
    }

    /**
     * @param array $spec  { viz, filters, filterMode?, groupBy, measure, columns, joins?, seriesSort?, sort?, having?, limit?, dateRange?, seriesBy? }
     * @param array $fields the base form's field definitions
     * @param array $joins  resolved + authorised joins: [{ formId, via, type:'inner'|'left', scope:'all'|'own', fields, path }]
     * @param ?array $resolvableFormIds  target forms whose linked_record labels the caller may reveal in
     *   table cells: an allowlist (app members → only forms they can view), null = resolve any (owner),
     *   [] = resolve none (default; e.g. public). Others render as an opaque "Linked record" placeholder,
     *   never a raw id.
     */
    public function runReport(array $spec, array $fields, string $formId, string $scope, ?string $userId, array $joins = [], string $timezone = 'UTC', ?array $resolvableFormIds = [], ?array $ownOnlyFormIds = null): array
    {
        $viz = in_array($spec['viz'] ?? null, self::VIZ, true) ? (string) $spec['viz'] : 'table';

        // §9.2: refuse before any SQLite work — base form and every joined form.
        $this->assertNotPrivateForm($formId);
        foreach ($joins as $j) {
            $this->assertNotPrivateForm((string) ($j['formId'] ?? ''));
        }

        // A form, or one joined to it, can keep its records in a table of an app's database
        // (`settings.nativeTableBinding`). Those are read in place, through the same queries.
        $bindings = [];
        foreach ([$formId, ...array_column($joins, 'formId')] as $id) {
            $binding = $this->bridge()?->resolveBinding((string) $id);
            if ($binding !== null) { $bindings[(string) $id] = $binding; }
        }

        return $this->withTables($bindings, fn (array $tables): array => $this->runOver($viz, $tables, $bindings, $spec, $fields, $formId, $scope, $userId, $joins, $timezone, $resolvableFormIds, $ownOnlyFormIds));
    }

    private ?NativeTableFormBridge $bridge = null;

    private function bridge(): ?NativeTableFormBridge
    {
        if ($this->mysql === null) { return null; }
        if ($this->bridge === null) {
            $this->bridge = new NativeTableFormBridge($this->mysql instanceof MySQLConnection ? $this->mysql->getConnection() : $this->mysql, $this->nativeApps ??= new NativeAppService());
            $this->bridge->useFormDatabases($this->sqlite);
        }
        return $this->bridge;
    }

    /**
     * Runs $use with the database file of each bound form, every one of them held open as the app
     * itself holds it (its lock, its checks, a demo visitor's own copy) for as long as it is read.
     * One that is not there is left out.
     *
     * @param array<string, array<string, mixed>> $bindings by form id
     * @param callable(array<string, string>): array<string, mixed> $use given paths by form id
     * @param array<string, string> $opened
     * @return array<string, mixed>
     */
    private function withTables(array $bindings, callable $use, array $opened = []): array
    {
        $formId = array_key_first($bindings);
        if ($formId === null) { return $use($opened); }
        $binding = $bindings[$formId];
        unset($bindings[$formId]);
        $isOpen = false;
        try {
            return ($this->nativeApps ??= new NativeAppService())->withDatabase((string) $binding['appId'], function (PDO $db) use ($formId, $bindings, $use, $opened, &$isOpen): array {
                $isOpen = true;
                $path = $db->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'] ?? '';
                return $this->withTables($bindings, $use, $path === '' ? $opened : [...$opened, $formId => (string) $path]);
            });
        } catch (\RuntimeException $e) {
            if ($isOpen) { throw $e; } // the report's own
            error_log("ReportService: the table of form {$formId} could not be opened: " . $e->getMessage());
            return $this->withTables($bindings, $use, $opened);
        }
    }

    /**
     * What a report reads as a form's `responses` when its records are in an app's table: only
     * columns its fields are mapped to, none that is hidden, each value as an answer is stored.
     *
     * @param string $schema the name its database is attached under
     * @param array<string, mixed> $binding
     * @param array<string, array<string, mixed>> $fieldById
     * @return array{from: string, columns: array<string, string>, submitter: bool, time: bool, hides: bool}|null
     *   null when the table is not there
     */
    private function tableSource(PDO $db, string $schema, array $binding, array $fieldById): ?array
    {
        $table = (string) $binding['table'];
        $exists = $db->prepare("SELECT 1 FROM $schema.sqlite_master WHERE type='table' AND name=? AND name NOT LIKE 'sqlite_%' AND substr(name,1,1) != '_'");
        $exists->execute([$table]);
        $isThere = $exists->fetchColumn() !== false;
        $exists->closeCursor();
        if (!$isThere) { return null; }

        $quoted = static fn (string $name): string => '"' . str_replace('"', '""', $name) . '"';
        $shown = [];
        $keys = [];
        $submitter = null;
        foreach ($db->query("PRAGMA $schema.table_info(" . $quoted($table) . ')')->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $name = (string) ($c['name'] ?? '');
            if ($name === '_submitted_by_user_id' || $name === 'submitted_by_user_id') { $submitter ??= $name; }
            if ((int) ($c['pk'] ?? 0) > 0) { $keys[] = $name; }
            if ($name !== '' && !NativeRecordStore::hidden($name) && !str_contains(strtoupper((string) ($c['type'] ?? '')), 'BLOB')) {
                $shown[$name] = 't.' . $quoted($name);
            }
        }
        $keys = $binding['primaryKey'] ?: $keys;
        // Not cast: the column's own index finds the record a link names.
        $selects = [(count($keys) === 1 ? 't.' . $quoted((string) $keys[0]) : 'NULL') . ' AS id'];

        $status = $shown[(string) $binding['statusColumn']] ?? null;
        $selects[] = ($status === null ? "'submitted'" : "COALESCE(NULLIF(CAST($status AS TEXT), ''), 'submitted')") . ' AS status';
        $time = $shown[(string) $binding['createdAtColumn']] ?? null;
        if ($time !== null) {
            $selects[] = NativeTableFormBridge::madeAt($time) . ' AS submitted_at';
        }
        if ($submitter !== null) { $selects[] = 't.' . $quoted($submitter) . ' AS submitter'; }

        $columns = [];
        foreach ($binding['columns'] as $fid => $name) {
            $value = $shown[$name] ?? null;
            if ($value === null || !isset($fieldById[$fid])) { continue; }
            $value = match ($fieldById[$fid]['type'] ?? '') {
                'linked_record' => "CASE WHEN typeof($value) = 'integer' THEN CAST($value AS TEXT) ELSE $value END",
                // Kept as text, whatever it came to.
                'calculated' => 'CASE WHEN ' . self::isNumber($value) . " THEN CAST($value AS NUMERIC) ELSE $value END",
                default => $value,
            };
            $columns[$fid] = 'f' . count($columns);
            $selects[] = "$value AS {$columns[$fid]}";
        }
        return [
            'from' => '(SELECT ' . implode(', ', $selects) . " FROM $schema." . $quoted($table) . ' t)',
            'columns' => $columns,
            'submitter' => $submitter !== null,
            'time' => $time !== null,
            // The statuses of a table of the app's own mean what the app says they do.
            'hides' => $binding['managedByForm'] === true,
        ];
    }

    /** SQL: whether a value is a number, or text that is one ("12.50") and not a date. */
    private static function isNumber(string $expr): string
    {
        return "(typeof($expr) IN ('integer', 'real') OR (typeof($expr) = 'text' AND $expr GLOB '*[0-9]*' AND $expr NOT GLOB '*[^0-9.-]*' AND $expr NOT GLOB '?*-*' AND $expr NOT GLOB '*.*.*'))";
    }

    /** SQL: an answer of one of the NUMERIC_TYPES as a number, null for one that is none. */
    private static function numeric(string $expr, ?array $field): string
    {
        return ($field['type'] ?? '') === 'calculated'
            ? 'CASE WHEN ' . self::isNumber($expr) . " THEN CAST($expr AS REAL) END"
            : "CAST(NULLIF($expr, '') AS REAL)";
    }

    /**
     * @param array<string, string> $tables paths of the app databases the bound forms' tables are in
     * @param array<string, array<string, mixed>> $bindings by form id
     */
    private function runOver(string $viz, array $tables, array $bindings, array $spec, array $fields, string $formId, string $scope, ?string $userId, array $joins, string $timezone, ?array $resolvableFormIds, ?array $ownOnlyFormIds): array
    {
        $baseFieldById = [];
        foreach ($fields as $f) {
            if (!empty($f['id'])) { $baseFieldById[$f['id']] = $f; }
        }
        $nothing = ['viz' => $viz, 'columns' => [], 'rows' => [], 'series' => [], 'value' => 0];
        $responses = static fn (string $from): array => ['from' => $from, 'columns' => null, 'submitter' => true, 'time' => true, 'hides' => true];
        $attached = [];
        $attach = static function (PDO $db, string $path, string $alias) use (&$attached): void {
            $db->exec("ATTACH DATABASE '" . str_replace("'", "''", $path) . "' AS $alias");
            $attached[] = $alias;
        };
        if (isset($bindings[$formId])) {
            if (!isset($tables[$formId])) { return $nothing; }
            $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
            $db->exec('PRAGMA trusted_schema=OFF; PRAGMA cell_size_check=ON; PRAGMA busy_timeout=1500');
            $attach($db, $tables[$formId], 'b0');
            $base = $this->tableSource($db, 'b0', $bindings[$formId], $baseFieldById);
            if ($base === null) { return $nothing; }
        } else {
            if (!$this->sqlite->formDatabaseExists($formId)) { return $nothing; }
            $db = $this->sqlite->getFormDatabase($formId);
            $base = $responses('responses');
        }

        // Relative date filters ("today", "this month", …) are evaluated in the APP's timezone (not the
        // server's UTC), so business users see predictable boundaries. Submission times are UTC instants
        // and move into that zone (localClock). A date answer is a calendar date and a zone-less datetime
        // answer a wall clock: both already say the day they mean, so they never move.
        try { $tz = new \DateTimeZone($timezone !== '' ? $timezone : 'UTC'); } catch (\Throwable $e) { $tz = new \DateTimeZone('UTC'); }
        $nowLocal = new \DateTime('now', $tz);

        // ── ATTACH joined databases ──
        $joinDefs = []; // joinFormId => ['alias','source','via','type','multi','scope','fieldById']
        $ai = 0;
        foreach ($joins as $j) {
            $joinFormId = (string) ($j['formId'] ?? '');
            $path = isset($bindings[$joinFormId]) ? ($tables[$joinFormId] ?? '') : (string) ($j['path'] ?? '');
            if ($path === '' || !is_file($path)) { continue; }
            $via = (string) ($j['via'] ?? '');
            if ($this->clean($via) !== $via || $via === '') { continue; }
            $fb = [];
            foreach (($j['fields'] ?? []) as $f) {
                if (!empty($f['id'])) { $fb[$f['id']] = $f; }
            }
            $alias = 'j' . $ai++;
            try {
                $attach($db, $path, $alias);
                $source = isset($bindings[$joinFormId]) ? $this->tableSource($db, $alias, $bindings[$joinFormId], $fb) : $responses("$alias.responses");
            } catch (\Throwable $e) {
                continue;
            }
            if ($source === null) { continue; }
            $joinDefs[$joinFormId] = [
                'alias' => $alias,
                'source' => $source,
                'via' => $via,
                'type' => (($j['type'] ?? 'left') === 'inner') ? 'INNER' : 'LEFT',
                'multi' => ($baseFieldById[$via]['properties']['allowMultiple'] ?? false) === true,
                'scope' => (($j['scope'] ?? 'all') === 'own') ? 'own' : 'all',
                'fieldById' => $fb,
            ];
        }

        // What each form's records give for an answer, and for who submitted them.
        $answer = static function (string $alias, array $source, string $fid): string {
            if ($source['columns'] === null) { return "json_extract($alias.answers, '$.\"$fid\"')"; }
            return isset($source['columns'][$fid]) ? "$alias.{$source['columns'][$fid]}" : 'NULL';
        };
        $submitter = static function (string $alias, array $source): string {
            if ($source['columns'] === null) { return "json_extract($alias.metadata, '$.submittedByUserId')"; }
            return $source['submitter'] ? "$alias.submitter" : 'NULL'; // nobody's own
        };

        try {
            $instantLocal = $this->localClock($db, $tz, $base['time'] ? $base['from'] : null);

            // Resolve a field ref → SQL expression (or null if invalid), and → its field definition.
            $refExpr = function (string $ref) use ($baseFieldById, $joinDefs, $base, $answer): ?string {
                if ($ref === '__submitted_at') { return $base['time'] ? 'r.submitted_at' : null; }
                if ($ref === '__status') { return 'r.status'; }
                if (str_contains($ref, '::')) {
                    [$jf, $fid] = explode('::', $ref, 2);
                    $jd = $joinDefs[$jf] ?? null;
                    if (!$jd || !isset($jd['fieldById'][$fid]) || $this->clean($fid) !== $fid) { return null; }
                    return $answer($jd['alias'], $jd['source'], $fid);
                }
                if (!isset($baseFieldById[$ref]) || $this->clean($ref) !== $ref) { return null; }
                return $answer('r', $base, $ref);
            };
            $refField = static function (string $ref) use ($baseFieldById, $joinDefs): ?array {
                if ($ref === '__submitted_at') { return ['type' => 'datetime', 'label' => 'Submitted']; }
                if ($ref === '__status') { return ['type' => 'short_text', 'label' => 'Status']; }
                if (str_contains($ref, '::')) {
                    [$jf, $fid] = explode('::', $ref, 2);
                    return $joinDefs[$jf]['fieldById'][$fid] ?? null;
                }
                return $baseFieldById[$ref] ?? null;
            };
            // What a date filter or bucket reads for a date-typed ref. A datetime answer can carry a
            // zone when the API wrote it (the form's own input never does): that one is an instant.
            $calendarExpr = static function (string $ref, string $expr) use ($refField, $instantLocal): string {
                if ($ref === '__submitted_at') { return $instantLocal($expr); }
                if (($refField($ref)['type'] ?? '') !== 'datetime') { return $expr; }
                return "CASE WHEN substr($expr, 11) GLOB '*[Zz+-]*' THEN " . $instantLocal("datetime($expr)") . " ELSE substr($expr, 1, 10) END";
            };

            $params = [];

            // ── FROM + JOINs (joined rows are status-filtered + own-scoped IN THE ON CLAUSE) ──
            $from = "{$base['from']} r";
            $ji = 0;
            foreach ($joinDefs as $jd) {
                $linked = $answer('r', $base, $jd['via']);
                $link = $jd['multi']
                    ? "{$jd['alias']}.id IN (SELECT value FROM json_each(" . ($base['columns'] === null ? "r.answers, '$.\"{$jd['via']}\"'" : $this->unnestable($linked)) . '))'
                    : "{$jd['alias']}.id = $linked";
                $on = $link . ($jd['source']['hides'] ? " AND {$jd['alias']}.status NOT IN " . self::HIDDEN_STATUSES : '');
                if ($jd['scope'] === 'own') {
                    if ($userId !== null && $userId !== '') {
                        $jp = ':juid' . $ji++;
                        $on .= ' AND ' . $submitter($jd['alias'], $jd['source']) . " = $jp";
                        $params[$jp] = $userId;
                    } else {
                        $on .= ' AND 1=0';
                    }
                }
                $from .= " {$jd['type']} JOIN {$jd['source']['from']} {$jd['alias']} ON $on";
            }

            // ── WHERE (base status + scope + validated filters) ──
            $where = [$base['hides'] ? 'r.status NOT IN ' . self::HIDDEN_STATUSES : '1=1'];
            if ($scope === 'own') {
                if ($userId !== null && $userId !== '') {
                    $where[] = $submitter('r', $base) . ' = :uid';
                    $params[':uid'] = $userId;
                } else {
                    $where[] = '1=0';
                }
            }
            $pi = 0;
            $filterConds = []; // conditions from the validated user filters (combined below per filterMode)
            foreach (array_slice((array) ($spec['filters'] ?? []), 0, self::MAX_FILTERS) as $flt) {
                if (!is_array($flt)) { continue; }
                $ref = (string) ($flt['field'] ?? '');
                $expr = $refExpr($ref);
                if ($expr === null) { continue; }
                $fdef = $refField($ref);
                $isNumeric = in_array($fdef['type'] ?? '', self::NUMERIC_TYPES, true);
                $isDate = in_array($fdef['type'] ?? '', self::DATE_TYPES, true) || $ref === '__submitted_at';
                $op = (string) ($flt['op'] ?? 'eq');

                if ($op === 'empty') { $filterConds[] = "($expr IS NULL OR $expr = '' OR $expr = '[]')"; continue; }
                // "is not", with nothing after it, is "is not blank".
                if ($op === 'notempty' || ($op === 'ne' && (string) ($flt['value'] ?? '') === '')) { $filterConds[] = "($expr IS NOT NULL AND $expr != '' AND $expr != '[]')"; continue; }

                // Relative date filters — boundaries computed in the app timezone (PHP), bound as params.
                if (in_array($op, self::DATE_OPS, true)) {
                    $le = $calendarExpr($ref, $expr);
                    if ($op === 'last_n_days') {
                        $n = max(1, min((int) ($flt['value'] ?? 30), 3650));
                        $p = ':p' . $pi++;
                        $today = ':p' . $pi++;
                        $params[$p] = (clone $nowLocal)->modify("-{$n} days")->format('Y-m-d');
                        $params[$today] = $nowLocal->format('Y-m-d');
                        // Up to today: an answer can be a day to come (a due date).
                        $filterConds[] = "date($le) BETWEEN $p AND $today";
                    } elseif ($op === 'this_month') {
                        $p = ':p' . $pi++;
                        $params[$p] = $nowLocal->format('Y-m');
                        $filterConds[] = "strftime('%Y-%m', $le) = $p";
                    } elseif ($op === 'this_year') {
                        $p = ':p' . $pi++;
                        $params[$p] = $nowLocal->format('Y');
                        $filterConds[] = "strftime('%Y', $le) = $p";
                    } elseif ($op === 'today') {
                        $p = ':p' . $pi++;
                        $params[$p] = $nowLocal->format('Y-m-d');
                        $filterConds[] = "date($le) = $p";
                    }
                    continue;
                }

                // Array membership for multi-select / checkbox fields (and any array-valued answer).
                if ($op === 'has' || $op === 'not_has') {
                    $p = ':p' . $pi++;
                    $params[$p] = (string) ($flt['value'] ?? '');
                    $arr = "CASE WHEN json_valid($expr) AND json_type($expr) = 'array' THEN $expr ELSE json_array($expr) END";
                    $cond = "EXISTS (SELECT 1 FROM json_each($arr) WHERE value = $p)";
                    $filterConds[] = $op === 'has' ? $cond : "NOT $cond";
                    continue;
                }

                if ($op === 'contains') {
                    $p = ':p' . $pi++;
                    $filterConds[] = "$expr LIKE $p ESCAPE '!'";
                    $params[$p] = '%' . strtr((string) ($flt['value'] ?? ''), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
                    continue;
                }
                if (isset(self::OPS[$op])) {
                    $p = ':p' . $pi++;
                    $params[$p] = (string) ($flt['value'] ?? '');
                    // A record with no answer is not "Cancelled" either: != would leave it out.
                    $sqlOp = $op === 'ne' ? 'IS NOT' : self::OPS[$op];
                    if (($fdef['type'] ?? '') === 'calculated') {
                        // Text where either side is: "A" is not a number, nor less than one.
                        $asText = in_array($op, ['eq', 'ne'], true) || !is_numeric($params[$p]) ? "$expr $sqlOp $p" : '0';
                        $filterConds[] = is_numeric($params[$p])
                            ? 'CASE WHEN ' . self::isNumber($expr) . " THEN CAST($expr AS REAL) $sqlOp CAST($p AS REAL) ELSE $asText END"
                            : $asText;
                    } elseif ($isNumeric) {
                        $filterConds[] = self::numeric($expr, $fdef) . " $sqlOp CAST($p AS REAL)";
                    } elseif ($isDate) {
                        $filterConds[] = 'date(' . $calendarExpr($ref, $expr) . ") $sqlOp date($p)";
                    } else {
                        $filterConds[] = "$expr $sqlOp $p";
                    }
                }
            }
            // filterMode 'any' (2+ validated filters only) ORs the USER filters together in one
            // parenthesized group; the base status/scope conditions above and the dateRange constraint
            // below always stay AND'd outside it. 'all'/absent/a single surviving filter keeps today's
            // plain AND chain — byte-identical SQL to the legacy behaviour.
            if (($spec['filterMode'] ?? '') === 'any' && count($filterConds) >= 2) {
                $where[] = '(' . implode(' OR ', $filterConds) . ')';
            } else {
                array_push($where, ...$filterConds);
            }
            // ── dateRange quick preset (dashboard range picker) — the boundary is computed in PHP in the
            // app timezone (same machinery as the relative-date filters above) and bound as a parameter;
            // the preset never reaches SQL. 'all' / unknown presets add no constraint (legacy behaviour).
            $drPreset = is_array($spec['dateRange'] ?? null) ? (string) ($spec['dateRange']['preset'] ?? '') : '';
            if (in_array($drPreset, self::RANGE_PRESETS, true)) {
                $dref = (string) ($spec['dateRange']['field'] ?? '__submitted_at');
                // Only a date-typed field (or the submitted-at pseudo-field) can carry the range; anything
                // else — including refs that don't resolve — falls back to submission time.
                if ($refExpr($dref) === null || !in_array($refField($dref)['type'] ?? '', self::DATE_TYPES, true)) {
                    $dref = '__submitted_at';
                }
            }
            // An app's table can have no column that says when a row was made.
            if (isset($dref) && $refExpr($dref) !== null) {
                $le = $calendarExpr($dref, (string) $refExpr($dref));
                $params[':drange'] = match ($drPreset) {
                    '7d' => (clone $nowLocal)->modify('-7 days')->format('Y-m-d'),
                    '30d' => (clone $nowLocal)->modify('-30 days')->format('Y-m-d'),
                    '90d' => (clone $nowLocal)->modify('-90 days')->format('Y-m-d'),
                    'thisMonth' => $nowLocal->format('Y-m-01'),
                    default => $nowLocal->format('Y-01-01'), // ytd
                };
                // This month to its end, the others to today.
                $params[':drangeEnd'] = $drPreset === 'thisMonth' ? $nowLocal->format('Y-m-t') : $nowLocal->format('Y-m-d');
                $where[] = "date($le) BETWEEN :drange AND :drangeEnd";
            }
            $whereSql = implode(' AND ', $where);
            $limit = max(1, min((int) ($spec['limit'] ?? 100), 1000));

            // Aggregate expression. Numeric aggregates only apply to numeric fields (else degrade to
            // COUNT); empty strings become NULL so they don't count as 0 in AVG/MIN.
            $aggExpr = function (array $measure) use ($refExpr, $refField): string {
                $fn = in_array($measure['fn'] ?? 'count', self::AGGS, true) ? (string) $measure['fn'] : 'count';
                if ($fn === 'count') { return 'COUNT(*)'; }
                $mref = (string) ($measure['field'] ?? '');
                $mexpr = $refExpr($mref);
                if ($mexpr === null) { return 'COUNT(*)'; }
                if ($fn === 'countDistinct') { return "COUNT(DISTINCT $mexpr)"; }
                if (!in_array($refField($mref)['type'] ?? '', self::NUMERIC_TYPES, true)) { return 'COUNT(*)'; }
                return strtoupper($fn) . '(' . self::numeric($mexpr, $refField($mref)) . ')';
            };

            // ── KPI ──
            if ($viz === 'kpi') {
                $stmt = $db->prepare("SELECT " . $aggExpr($spec['measure'] ?? ['fn' => 'count']) . " AS val FROM $from WHERE $whereSql");
                $stmt->execute($params);
                $kpi = ['viz' => 'kpi', 'value' => (float) ($stmt->fetchColumn() ?: 0)];
                // Left stepping, the statement keeps a join's database locked: its DETACH then fails,
                // and the next report in a batch can't attach and loses its join with no error.
                $stmt->closeCursor();

                // Sparkline (spec.sparkline + a date-BUCKETED groupBy): also return the bucketed trend so
                // the renderer can draw a mini axis-less area under the big number. Same whitelisted
                // refExpr/bucket machinery as the chart-series path; chronological; capped at 90 buckets.
                if (($spec['sparkline'] ?? null) === true && !empty($spec['groupBy']['field'])) {
                    $gref = (string) $spec['groupBy']['field'];
                    $gcol = $refExpr($gref);
                    $bucket = (string) ($spec['groupBy']['bucket'] ?? 'none');
                    if ($gcol !== null && in_array($bucket, ['day', 'month', 'year'], true)) {
                        $normArr = $this->unnestable($gcol);
                        // Bucket boundaries as the filters above read them ($calendarExpr), so a
                        // day/month/year bucket agrees with a same-field date filter near a boundary.
                        $gIsDate = in_array($refField($gref)['type'] ?? '', self::DATE_TYPES, true) || $gref === '__submitted_at';
                        $gVal = $gIsDate ? $calendarExpr($gref, 'ge.value') : 'ge.value';
                        $key = match ($bucket) {
                            'month' => "strftime('%Y-%m', $gVal)",
                            'year'  => "strftime('%Y', $gVal)",
                            default => "date($gVal)",
                        };
                        // Take the MOST RECENT 90 buckets (ORDER BY k DESC), then re-ascend so the sparkline
                        // still reads oldest→newest — a plain ASC LIMIT would freeze on the OLDEST buckets
                        // once a form has more than 90 buckets of history (same fix as the chart-series path).
                        $sparkInner = "SELECT $key AS k, " . $aggExpr($spec['measure'] ?? ['fn' => 'count']) . " AS v
                             FROM $from, json_each($normArr) ge WHERE $whereSql GROUP BY k";
                        $sq = $db->prepare("SELECT k, v FROM ($sparkInner ORDER BY k DESC LIMIT 90) sub ORDER BY k ASC");
                        $sq->execute($params);
                        $trend = [];
                        foreach ($sq->fetchAll(PDO::FETCH_ASSOC) as $row) {
                            if ($row['k'] === null || $row['k'] === '') { continue; }
                            $trend[] = ['label' => (string) $row['k'], 'value' => (float) $row['v']];
                        }
                        if (count($trend) >= 2) { $kpi['series'] = $trend; }
                    }
                }
                return $kpi;
            }

            // ── chart series (group + aggregate; array group-by values are unnested via json_each) ──
            if (in_array($viz, self::SERIES_VIZ, true) && !empty($spec['groupBy']['field'])) {
                $gref = (string) $spec['groupBy']['field'];
                $gcol = $refExpr($gref);
                if ($gcol === null) { return ['viz' => $viz, 'series' => []]; }
                $bucket = (string) ($spec['groupBy']['bucket'] ?? 'none');
                if (!in_array($bucket, self::BUCKETS, true)) { $bucket = 'none'; }
                $isDateBucket = $bucket !== 'none';
                // Normalise to a JSON array so multi-select answers group per-option and scalars stay 1:1.
                $normArr = $this->unnestable($gcol);
                $groupFrom = "$from, json_each($normArr) ge";
                // Bucket boundaries as the filters above read them ($calendarExpr), so a day/month/year
                // bucket agrees with a same-field date filter near a boundary.
                $gIsDate = in_array($refField($gref)['type'] ?? '', self::DATE_TYPES, true) || $gref === '__submitted_at';
                $gVal = $gIsDate ? $calendarExpr($gref, 'ge.value') : 'ge.value';
                $key = match ($bucket) {
                    'month' => "strftime('%Y-%m', $gVal)",
                    'year'  => "strftime('%Y', $gVal)",
                    'day'   => "date($gVal)",
                    default => 'ge.value',
                };
                $agg = $aggExpr($spec['measure'] ?? ['fn' => 'count']);

                // ── OPTIONAL second dimension (seriesBy) — bar/line/area only. The field passes the SAME
                // whitelist as groupBy (refExpr rejects unknown/undeclared-join refs); the query aggregates
                // by BOTH dims and the series cap + 'Other' bucketing happens in PHP post-aggregation.
                $sbRef = (in_array($viz, self::SERIESBY_VIZ, true) && is_array($spec['seriesBy'] ?? null))
                    ? (string) ($spec['seriesBy']['field'] ?? '') : '';
                $sbExpr = $sbRef !== '' ? $refExpr($sbRef) : null;
                if ($sbExpr !== null) {
                    // Unnest array answers the same way as the primary dimension.
                    $sbNorm = $this->unnestable($sbExpr);
                    $groupFrom .= ", json_each($sbNorm) se";
                    $havingSql = '';
                    if (isset($spec['having']['op']) && isset(self::OPS[$spec['having']['op']])) {
                        $havingSql = " HAVING $agg " . self::OPS[$spec['having']['op']] . " CAST(:hv AS REAL)";
                        $params[':hv'] = (string) ($spec['having']['value'] ?? 0);
                    }
                    $pivotInner = "SELECT $key AS k, se.value AS s, $agg AS v FROM $groupFrom WHERE $whereSql GROUP BY k, s$havingSql";
                    // Date buckets: take the MOST RECENT :lim cells (ORDER BY k DESC), then re-ascend so the
                    // pivot still sees chronological order — a plain ASC LIMIT would keep the OLDEST cells
                    // once a report has more history than MAX_PIVOT_CELLS.
                    $pivotSql = $isDateBucket
                        ? "SELECT k, s, v FROM ($pivotInner ORDER BY k DESC LIMIT :lim) sub ORDER BY k ASC"
                        : "$pivotInner ORDER BY k ASC LIMIT :lim";
                    $stmt = $db->prepare($pivotSql);
                    foreach ($params as $k => $v) { $stmt->bindValue($k, $v); }
                    $stmt->bindValue(':lim', self::MAX_PIVOT_CELLS, PDO::PARAM_INT);
                    $stmt->execute();
                    $pivotRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    $gfield = $refField($gref);
                    $sfield = $refField($sbRef);
                    $gLinkedMap = $this->linkedDimensionLabelMap($gfield, array_column($pivotRows, 'k'), $resolvableFormIds, $ownOnlyFormIds, $userId);
                    $sLinkedMap = $this->linkedDimensionLabelMap($sfield, array_column($pivotRows, 's'), $resolvableFormIds, $ownOnlyFormIds, $userId);
                    return ['viz' => $viz, 'series' => $this->pivotSeries(
                        $pivotRows,
                        $gfield,
                        $sfield,
                        (int) ($spec['seriesBy']['limit'] ?? 5),
                        min($limit, 50),
                        $isDateBucket || (($spec['seriesSort'] ?? '') === 'label'),
                        ($spec['sort'] ?? 'desc') === 'asc',
                        $isDateBucket,
                        $gLinkedMap,
                        $sLinkedMap
                    )];
                }

                // Chronological order for date buckets; else by label if asked, else by value.
                $seriesSort = (string) ($spec['seriesSort'] ?? '');
                if ($isDateBucket || $seriesSort === 'label') {
                    $orderBy = 'k ASC';
                } else {
                    $dir = (($spec['sort'] ?? 'desc') === 'asc') ? 'ASC' : 'DESC';
                    $orderBy = "v $dir";
                }
                $havingSql = '';
                if (isset($spec['having']['op']) && isset(self::OPS[$spec['having']['op']])) {
                    $hp = ':hv';
                    $havingSql = " HAVING $agg " . self::OPS[$spec['having']['op']] . " CAST($hp AS REAL)";
                    $params[$hp] = (string) ($spec['having']['value'] ?? 0);
                }
                $seriesInner = "SELECT $key AS k, $agg AS v FROM $groupFrom WHERE $whereSql GROUP BY k$havingSql";
                // Date buckets: take the MOST RECENT :lim buckets (ORDER BY k DESC), then re-ascend so the
                // chart still reads oldest→newest left-to-right — a plain ASC LIMIT would freeze on the
                // OLDEST buckets once a report has more history than the row cap (the non-date "rank by
                // value" branch above is untouched: it already means the top-N values, not recency).
                $seriesSql = $isDateBucket
                    ? "SELECT k, v FROM ($seriesInner ORDER BY k DESC LIMIT :lim) sub ORDER BY k ASC"
                    : "$seriesInner ORDER BY $orderBy LIMIT :lim";
                $stmt = $db->prepare($seriesSql);
                foreach ($params as $k => $v) { $stmt->bindValue($k, $v); }
                $stmt->bindValue(':lim', min($limit, 50), PDO::PARAM_INT);
                $stmt->execute();
                $gfield = $refField($gref);
                $rawSeries = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $gLinkedMap = $this->linkedDimensionLabelMap($gfield, array_column($rawSeries, 'k'), $resolvableFormIds, $ownOnlyFormIds, $userId);
                $isLinkedGroup = ($gfield['type'] ?? '') === 'linked_record';
                $series = [];
                $maskedIdx = null;
                foreach ($rawSeries as $rrow) {
                    $rawKey = ($rrow['k'] === null || $rrow['k'] === '') ? '' : (string) $rrow['k'];
                    if ($rawKey === '') {
                        $label = '—';
                    } elseif ($isLinkedGroup) {
                        $label = $gLinkedMap[$rawKey] ?? 'Linked record';
                    } else {
                        $label = $this->optLabel($gfield, $rawKey);
                    }
                    $val = (float) $rrow['v'];
                    if ($isLinkedGroup && $label === 'Linked record') {
                        if ($maskedIdx === null) {
                            $maskedIdx = count($series);
                            $series[] = ['label' => 'Linked record', 'value' => $val];
                        } else {
                            $series[$maskedIdx]['value'] += $val;
                        }
                        continue;
                    }
                    $series[] = ['label' => $label, 'value' => $val];
                }
                return ['viz' => $viz, 'series' => $series];
            }

            // ── table ──
            $refs = array_values(array_filter((array) ($spec['columns'] ?? []), fn ($ref) => $refExpr((string) $ref) !== null));
            $refs = array_slice($refs, 0, 30);
            if (empty($refs)) {
                foreach ($fields as $f) {
                    if (count($refs) >= 5) { break; }
                    if (!in_array($f['type'] ?? '', self::SKIP_TYPES, true) && ($base['columns'] === null || isset($base['columns'][$f['id']]))) { $refs[] = $f['id']; }
                }
            }
            if (empty($refs)) { return ['viz' => 'table', 'columns' => [], 'rows' => []]; } // nothing it may show
            $selects = [];
            $columns = [];
            foreach ($refs as $i => $ref) {
                $selects[] = ($ref === '__submitted_at' ? $instantLocal('r.submitted_at') : $refExpr((string) $ref)) . " AS c$i";
                $columns[] = ['id' => "c$i", 'label' => $refField((string) $ref)['label'] ?? (string) $ref];
            }
            $selectSql = implode(', ', $selects);
            // Sort: a chosen column/direction, else newest first.
            $orderSql = $base['time'] ? 'r.submitted_at DESC' : 'r.id DESC';
            if (isset($spec['sort']['by'])) {
                $sortExpr = $refExpr((string) $spec['sort']['by']);
                if ($sortExpr !== null) {
                    $sdir = (($spec['sort']['dir'] ?? 'asc') === 'desc') ? 'DESC' : 'ASC';
                    $orderSql = "$sortExpr $sdir";
                }
            }
            $stmt = $db->prepare("SELECT $selectSql FROM $from WHERE $whereSql ORDER BY $orderSql LIMIT :lim");
            foreach ($params as $k => $v) { $stmt->bindValue($k, $v); }
            $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
            $stmt->execute();
            $rawRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // linked_record columns NEVER render a raw target-record id. When the caller may reveal the
            // target form (permission-gated by $resolvableFormIds) we resolve to a human label; otherwise
            // an opaque "Linked record" placeholder.
            $linkedCols = [];           // "c$i" => ['field' => def, 'resolvable' => bool]
            foreach ($refs as $i => $ref) {
                $f = $refField((string) $ref);
                if (($f['type'] ?? '') === 'linked_record' && !empty($f['properties']['targetFormId'])) {
                    $linkedCols["c$i"] = [
                        'field' => $f,
                        'resolvable' => $this->canResolveForm((string) $f['properties']['targetFormId'], $resolvableFormIds),
                    ];
                }
            }
            $linkedMaps = [];           // "c$i" => [recordId => label]
            foreach ($linkedCols as $col => $info) {
                if (!$info['resolvable']) { continue; }
                $ids = [];
                foreach ($rawRows as $rr) {
                    foreach ($this->linkedIds($rr[$col] ?? null) as $id) { $ids[$id] = $id; }
                }
                $target = (string) $info['field']['properties']['targetFormId'];
                // A label names the record it stands for, so the record's rules apply to it: a member
                // who sees only their own rows there sees only their own names here.
                $linkedMaps[$col] = $this->resolveLinkedLabelMap($info['field'], array_values($ids), $ownOnlyFormIds !== null, in_array($target, $ownOnlyFormIds ?? [], true) ? $userId : null);
            }

            $rows = [];
            foreach ($rawRows as $rrow) {
                $row = [];
                foreach ($refs as $i => $ref) {
                    $col = "c$i";
                    if (isset($linkedCols[$col])) {
                        $ids = $this->linkedIds($rrow[$col] ?? null);
                        if (empty($ids)) { $row[$col] = ''; continue; }
                        $map = $linkedMaps[$col] ?? [];
                        $row[$col] = implode(', ', array_map(fn ($id) => $map[$id] ?? 'Linked record', $ids));
                    } else {
                        $row[$col] = $this->displayValue($refField((string) $ref), $rrow[$col] ?? null);
                    }
                }
                $rows[] = $row;
            }
            return ['viz' => 'table', 'columns' => $columns, 'rows' => $rows];
        } finally {
            foreach ($attached as $alias) {
                try { $db->exec("DETACH DATABASE $alias"); } catch (\Throwable $e) { /* connection closes at request end anyway */ }
            }
        }
    }

    /**
     * Pivot two-dimension grouped rows (k = groupBy key, s = seriesBy key, v = aggregate) into FLAT
     * chart rows { label, value, series }: keeps the top $seriesLimit (clamped 2..8) series by total
     * value, buckets the remainder into a literal 'Other', caps distinct labels, and maps stored values
     * to option labels. Rows arrive ORDER BY k ASC, so insertion order IS chronological/label order.
     *
     * @param array  $rows          [['k' =>, 's' =>, 'v' =>], …] from the two-dim aggregation
     * @param ?array $gfield        groupBy field definition (option-label mapping)
     * @param ?array $sfield        seriesBy field definition
     * @param bool   $byLabel       true = keep chronological/label order; false = order labels by total value
     * @param bool   $asc           value-order direction when !$byLabel
     * @param bool   $chronological true when $byLabel is chronological (a date bucket): the caller already
     *   SQL-capped the rows to the most RECENT cells, so the most-recent $labelLimit labels are the TAIL of
     *   the (ascending) list, not the head — unlike plain label-sort (e.g. alphabetical), which has no
     *   "recency" and keeps the existing head-slice behaviour.
     */
    private function pivotSeries(
        array $rows,
        ?array $gfield,
        ?array $sfield,
        int $seriesLimit,
        int $labelLimit,
        bool $byLabel,
        bool $asc,
        bool $chronological = false,
        ?array $gLinkedMap = null,
        ?array $sLinkedMap = null,
    ): array {
        $seriesLimit = max(2, min($seriesLimit, 8));
        $gIsLinked = ($gfield['type'] ?? '') === 'linked_record';
        $sIsLinked = ($sfield['type'] ?? '') === 'linked_record';
        $formatDim = function (string $raw, ?array $field, bool $isLinked, ?array $linkedMap): string {
            if ($raw === '') {
                return '—';
            }
            if ($isLinked) {
                return $linkedMap[$raw] ?? 'Linked record';
            }
            return $this->optLabel($field, $raw);
        };
        $cells = [];         // display label => display series => summed value
        $labelTotals = [];   // display label => total
        $seriesTotals = [];  // display series => total
        foreach ($rows as $r) {
            $kRaw = $r['k'] === null ? '' : (string) $r['k'];
            $sRaw = $r['s'] === null ? '' : (string) $r['s'];
            $k = $formatDim($kRaw, $gfield, $gIsLinked, $gLinkedMap);
            $s = $formatDim($sRaw, $sfield, $sIsLinked, $sLinkedMap);
            $v = (float) $r['v'];
            $cells[$k][$s] = ($cells[$k][$s] ?? 0.0) + $v;
            $labelTotals[$k] = ($labelTotals[$k] ?? 0.0) + $v;
            $seriesTotals[$s] = ($seriesTotals[$s] ?? 0.0) + $v;
        }
        if (!$byLabel) {
            $asc ? asort($labelTotals) : arsort($labelTotals);
        }
        $labels = $chronological
            ? array_slice(array_keys($labelTotals), -$labelLimit)
            : array_slice(array_keys($labelTotals), 0, $labelLimit);
        arsort($seriesTotals);
        $kept = array_slice(array_keys($seriesTotals), 0, $seriesLimit);

        $out = [];
        foreach ($labels as $label) {
            foreach ($kept as $seriesLabel) {
                if (!isset($cells[$label][$seriesLabel])) { continue; }
                $out[] = [
                    'label' => $label,
                    'value' => (float) $cells[$label][$seriesLabel],
                    'series' => $seriesLabel,
                ];
            }
            $other = null;
            foreach ($cells[$label] as $seriesLabel => $v) {
                if (!in_array($seriesLabel, $kept, true)) { $other = ($other ?? 0.0) + $v; }
            }
            if ($other !== null) { $out[] = ['label' => $label, 'value' => $other, 'series' => 'Other']; }
        }
        return $out;
    }

    /**
     * Resolve permission-gated display labels for a linked_record chart dimension (`groupBy` / `seriesBy`).
     * Returns an empty map when the target form cannot be revealed (caller renders 'Linked record').
     *
     * @param list<mixed> $rawKeys
     * @param ?array<int, string> $resolvableFormIds
     * @param ?array<int, string> $ownOnlyFormIds
     * @return array<string, string>
     */
    private function linkedDimensionLabelMap(?array $field, array $rawKeys, ?array $resolvableFormIds, ?array $ownOnlyFormIds, ?string $userId): array
    {
        if (($field['type'] ?? '') !== 'linked_record' || empty($field['properties']['targetFormId'])) {
            return [];
        }
        $targetFormId = (string) $field['properties']['targetFormId'];
        if (!$this->canResolveForm($targetFormId, $resolvableFormIds)) {
            return [];
        }
        $ids = [];
        foreach ($rawKeys as $raw) {
            if ($raw === null || $raw === '') continue;
            $s = (string) $raw;
            $ids[$s] = $s;
        }
        if ($ids === []) {
            return [];
        }
        $isOwnOnly = in_array($targetFormId, $ownOnlyFormIds ?? [], true);
        if ($isOwnOnly && ($userId === null || $userId === '')) {
            return [];
        }
        return $this->resolveLinkedLabelMap($field, array_values($ids), $ownOnlyFormIds !== null, $isOwnOnly ? $userId : null);
    }

    /**
     * SQL that reads a stored UTC instant on $tz's wall clock. Each row takes the offset in force at
     * its own moment, so a month's total doesn't move when the clocks change. SQLite knows no zones,
     * so the changes come from PHP's zone data, as a CASE over the years this form's rows span.
     *
     * @return \Closure(string): string
     */
    private function localClock(PDO $db, \DateTimeZone $tz, ?string $from = 'responses'): \Closure
    {
        $now = time();
        $first = $from === null ? null : $db->query("SELECT MIN(r.submitted_at) FROM $from r")->fetchColumn();
        $from = min(is_string($first) ? (strtotime($first . ' UTC') ?: $now) : $now, $now);
        // A year ahead for the answers that carry a zone, which can be in the future. A zone given
        // as an offset has no transitions to list.
        $changes = $tz->getTransitions($from, $now + 31536000) ?: [['offset' => $tz->getOffset(new \DateTimeImmutable('now', $tz))]];
        $modifier = static fn (array $change): string => sprintf('%+d seconds', $change['offset']);
        $earliest = array_shift($changes);
        $later = array_reverse($changes);

        return static function (string $instant) use ($earliest, $later, $modifier): string {
            if ($later === []) {
                return $earliest['offset'] === 0 ? $instant : "datetime($instant, '" . $modifier($earliest) . "')";
            }
            $arms = '';
            foreach ($later as $change) {
                $arms .= " WHEN $instant >= '" . gmdate('Y-m-d H:i:s', $change['ts']) . "' THEN '" . $modifier($change) . "'";
            }
            return "datetime($instant, CASE$arms ELSE '" . $modifier($earliest) . "' END)";
        };
    }

    /** Whitelist an identifier to safe chars (matches the field-id rules enforced on write). */
    private function clean(string $id): string
    {
        return preg_replace('/[^A-Za-z0-9_]/', '', $id) ?? '';
    }

    /** Map a stored value to its option label (choice fields) or the value itself. */
    private function optLabel(?array $field, string $val): string
    {
        foreach ($field['properties']['options'] ?? [] as $o) {
            if (is_array($o) && ($o['value'] ?? null) === $val) { return (string) ($o['label'] ?? $val); }
        }
        return $val;
    }

    private function displayValue(?array $field, mixed $val): string
    {
        if ($val === null) { return ''; }
        if (is_array($val)) { $val = json_encode($val) ?: ''; }
        if (is_string($val) && str_starts_with($val, '[')) {
            $decoded = json_decode($val, true);
            if (is_array($decoded)) {
                return implode(', ', array_map(fn ($v) => $this->optLabel($field, (string) $v), $decoded));
            }
        }
        return $this->optLabel($field, (string) $val);
    }

    /** Whether the caller may reveal labels from $targetFormId (see runReport's $resolvableFormIds). */
    /** A SQL expression for json_each over an answer: one value, or the values of a short array. */
    private function unnestable(string $column): string
    {
        return "CASE WHEN json_valid($column) AND json_type($column) = 'array' AND json_array_length($column) <= " . self::MAX_UNNESTED_VALUES . " THEN $column ELSE json_array($column) END";
    }

    private function canResolveForm(string $targetFormId, ?array $resolvableFormIds): bool
    {
        if (!$this->formService) { return false; }            // no way to fetch target fields → don't resolve
        if ($resolvableFormIds === null) { return true; }      // owner: any linked target is theirs
        return in_array($targetFormId, $resolvableFormIds, true);
    }

    /** The referenced target-record id(s) from a stored linked_record value (single id or JSON array). */
    private function linkedIds(mixed $val): array
    {
        if ($val === null || $val === '') { return []; }
        if (is_string($val) && str_starts_with($val, '[')) {
            $decoded = json_decode($val, true);
            if (is_array($decoded)) {
                return array_values(array_filter(
                    array_map(fn ($x) => is_scalar($x) ? (string) $x : '', $decoded),
                    fn ($s) => $s !== ''
                ));
            }
        }
        return [(string) $val];
    }

    /**
     * Build a recordId => human-label map for a linked_record field's referenced ids, reading the target
     * form's fields (FormService) + records (its SQLite). Prefers the field's configured displayFieldIds,
     * else RecordLabel::guess. Records with no derivable label are omitted (caller shows a placeholder).
     *
     * @param string[] $ids
     * @return array<string,string>
     */
    private function resolveLinkedLabelMap(array $field, array $ids, bool $forAMember = false, ?string $onlyOwnedBy = null): array
    {
        $targetFormId = (string) ($field['properties']['targetFormId'] ?? '');
        if ($targetFormId === '' || empty($ids) || !$this->formService) {
            return [];
        }
        $binding = $this->bridge()?->resolveBinding($targetFormId);
        if ($binding === null && !$this->sqlite->formDatabaseExists($targetFormId)) {
            return [];
        }
        if ($this->mysql !== null) {
            $this->formEncryption ??= new FormEncryptionService($this->mysql);
            if ($this->formEncryption->isPrivate($targetFormId)) {
                return [];
            }
        }
        $targetForm = $this->formService->getForm($targetFormId);
        if (!$targetForm) {
            return [];
        }
        $targetFields = is_array($targetForm['fields'] ?? null) ? $targetForm['fields'] : [];
        $displayFieldIds = is_array($field['properties']['displayFieldIds'] ?? null) ? $field['properties']['displayFieldIds'] : null;

        // Its records by id, a part of them at a time.
        $db = $binding === null ? $this->sqlite->getFormDatabase($targetFormId) : null;
        $visible = ($forAMember ? ' AND status NOT IN ' . self::HIDDEN_STATUSES : '')
            . ($onlyOwnedBy !== null ? " AND json_extract(metadata, '$.submittedByUserId') = ?" : '');

        $map = [];
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            if ($db === null) {
                $isHidden = static fn (array $record): bool => $binding['managedByForm'] === true && in_array($record['status'], ['draft', 'archived'], true);
                $found = array_filter($this->bridge()?->getResponses($binding, $chunk) ?? [], static fn (array $record): bool => !($forAMember && $isHidden($record))
                    && ($onlyOwnedBy === null || ($record['metadata']['submittedByUserId'] ?? null) === $onlyOwnedBy));
            } else {
                $placeholders = implode(',', array_fill(0, count($chunk), '?'));
                $stmt = $db->prepare("SELECT id, answers FROM responses WHERE id IN ($placeholders)$visible");
                $stmt->execute($onlyOwnedBy !== null ? [...$chunk, $onlyOwnedBy] : $chunk);
                $found = array_map(static fn (array $row): array => ['id' => $row['id'], 'answers' => json_decode((string) ($row['answers'] ?? '{}'), true)], $stmt->fetchAll(PDO::FETCH_ASSOC));
            }
            foreach ($found as $tr) {
                $answers = $tr['answers'];
                if (!is_array($answers)) { $answers = []; }
                $label = '';
                if ($displayFieldIds) {
                    $parts = [];
                    foreach ($displayFieldIds as $fid) {
                        $tf = null;
                        foreach ($targetFields as $cand) { if (($cand['id'] ?? null) === $fid) { $tf = $cand; break; } }
                        $v = $this->displayValue($tf, $answers[$fid] ?? null);
                        if (trim($v) !== '') { $parts[] = trim($v); }
                    }
                    $label = implode(' · ', $parts);
                }
                if ($label === '') {
                    $label = RecordLabel::guess($targetFields, $answers) ?? '';
                }
                if ($label !== '') { $map[(string) $tr['id']] = $label; }
            }
        }
        return $map;
    }
}
