<?php

declare(strict_types=1);

/**
 * Adapts and packages all 29 SoftN business applications from f2i-com/softn-Examples
 * (`bundles/business/*`) into Free Unified FormLogic Marketplace Packs under
 * `formlogic/backend/resources/softn-packs/<packId>-softn/`.
 *
 * Each generated pack contains:
 *  - `<slug>.softn` : Validated full-stack SoftN v2 app archive (UI + PHP Slim 4 + SQLite)
 *  - `pack.json`    : Marketplace metadata (Free, Live Sandbox enabled, SQLite tables, companion pack)
 *  - `install.json` : Unified Pack definition with BOTH:
 *      1) The SoftN Application (`@packApp:<slug>-softn`)
 *      2) FormLogic Forms read from the SoftN app's own SQLite schema and PHP controllers (choices, worked-out columns),
 *         bound live via `settings.nativeTableBinding` (`appId: "@packApp:<slug>-softn"`), with `linked_record`
 *         foreign keys and pre-built KPI/Chart dashboards
 *      3) A Companion FormLogic Forms & Reports Management App sharing the exact same SQLite DB
 *
 * It stops when an app here is newer than its source. The sources of the newer ones are inside their .softn files.
 *
 * Usage:
 *   php scripts/build-softn-business-packs.php [path-to-softn-Examples-bundles-business]
 */

$repoRoot = dirname(__DIR__);
require $repoRoot . '/formlogic/backend/vendor/autoload.php';

use FormLogic\Services\NativeAppService;
use FormLogic\Services\PackService;

$sourceBase = rtrim((string) ($argv[1] ?? (getenv('SOFTN_EXAMPLES_BUSINESS_DIR') ?: '')), '/\\');
$legacyPacksBase = $repoRoot . '/formlogic/backend/resources/packs';
$outBase = $repoRoot . '/formlogic/backend/resources/softn-packs';

if ($sourceBase === '' || !is_dir($sourceBase)) {
    fwrite(STDERR, "Usage: php scripts/build-softn-business-packs.php <path-to-softn-Examples/bundles/business>\n");
    fwrite(STDERR, "   or set SOFTN_EXAMPLES_BUSINESS_DIR to that directory.\n");
    if ($sourceBase !== '') {
        fwrite(STDERR, "Source directory not found: {$sourceBase}\n");
    }
    exit(1);
}
if (!is_dir($outBase)) {
    mkdir($outBase, 0755, true);
}

const APP_MAP = [
    'AgriLog'             => 'agrilog-farm',
    'AokieReceptionist'   => 'aokie-receptionist',
    'BrewDesk'            => 'brewdesk-cafe-ops',
    'CaterCraft'          => 'catercraft-catering',
    'CleanShift'          => 'cleanshift-cleaning',
    'ClinicFrontDesk'     => 'clinic-appointment-intake',
    'CounterFlow'         => 'counterflow-retail-ops',
    'EventHub'            => 'event-management',
    'FinanceOSAU'         => 'finance-os-au',
    'FinanceOSUS'         => 'finance-os-us',
    'FitStudio'           => 'fitstudio-coaching',
    'FleetFlow'           => 'fleetflow-fleet',
    'GrillStack'          => 'grillstack-burger-ops',
    'InventoryPOs'        => 'inventory-purchase-orders',
    'JobInvoiceDesk'      => 'job-invoice-management',
    'MechanicWorkshop'    => 'mechanic-workshop',
    'OHSQMS'              => 'ohs-qms',
    'PassMaster'          => 'passmaster-restaurant',
    'PawRoute'            => 'pawroute-pet-care',
    'PeopleHub'           => 'hr-people',
    'PlumbingTrades'      => 'plumbing-field-service',
    'PropertyMaintenance' => 'property-maintenance',
    'RepairBench'         => 'repairbench-device-repair',
    'SalonStudio'         => 'salon-beauty-studio',
    'ServiceDesk'         => 'customer-service',
    'SitePulse'           => 'sitepulse-site-diary',
    'StayReady'           => 'stayready-short-stay',
    'TutorTrack'          => 'tutortrack-tutoring',
    'VenueOps'            => 'venueops-venue-hire',
];

// Tables whose app refuses a second booking of the same time or place
const CLASH_CHECKED = ['ClinicFrontDesk' => 'appointments', 'SalonStudio' => 'appointments', 'StayReady' => 'bookings', 'VenueOps' => 'bookings'];

const SYSTEM_TABLES = ['business_settings', 'team_members', 'audit_log'];
const AUTO_MANAGED_COLS = ['id', 'is_sample', 'created_at', 'updated_at'];

/**
 * Parse SQLite CREATE TABLE definitions from schema.sql.
 *
 * @return array<string, array{primaryKey: list<string>, columns: list<array{name: string, type: string, notNull: bool, default: ?string, isPk: bool, isAuto: bool}>}>
 */
function parseSqlSchema(string $sql): array
{
    $tables = [];
    if (!preg_match_all('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?[`"\']?([a-zA-Z_][a-zA-Z0-9_]*)[`"\']?\s*\(([\s\S]*?)\)\s*;/i', $sql, $matches, PREG_SET_ORDER)) {
        return $tables;
    }
    foreach ($matches as $m) {
        $tableName = $m[1];
        $body = $m[2];
        $cols = [];
        $pks = [];
        foreach (preg_split('/\r?\n/', $body) ?: [] as $line) {
            $trim = rtrim(trim($line), ',');
            if ($trim === '' || str_starts_with($trim, '--')) continue;
            if (preg_match('/^(?:PRIMARY|FOREIGN|UNIQUE|CHECK|CONSTRAINT)\b/i', $trim)) {
                if (preg_match('/^PRIMARY\s+KEY\s*\(([^)]+)\)/i', $trim, $pm)) {
                    foreach (explode(',', $pm[1]) as $part) {
                        $pks[] = trim($part, " \t\n\r\"'`");
                    }
                }
                continue;
            }
            if (!preg_match('/^[`"\']?([a-zA-Z_][a-zA-Z0-9_]*)[`"\']?\s+([A-Za-z]+)(.*)$/i', $trim, $cm)) {
                continue;
            }
            $colName = $cm[1];
            $colType = strtoupper($cm[2]);
            $rest = $cm[3];
            $isPk = preg_match('/\bPRIMARY\s+KEY\b/i', $rest) === 1;
            $isAuto = preg_match('/\bAUTOINCREMENT\b/i', $rest) === 1 || ($isPk && $colType === 'INTEGER');
            $notNull = preg_match('/\bNOT\s+NULL\b/i', $rest) === 1;
            $default = null;
            if (preg_match("/\\bDEFAULT\\s+(?:'([^']*)'|\"([^\"]*)\"|([^\\s,]+))/i", $rest, $dm)) {
                $default = ($dm[1] ?? '') !== '' ? $dm[1] : (($dm[2] ?? '') !== '' ? $dm[2] : ($dm[3] ?? ''));
            }
            if ($isPk) {
                $pks[] = $colName;
            }
            $cols[] = [
                'name' => $colName,
                'type' => $colType,
                'notNull' => $notNull,
                'default' => $default,
                'isPk' => $isPk,
                'isAuto' => $isAuto,
            ];
        }
        $tables[$tableName] = [
            'primaryKey' => array_values(array_unique($pks ?: ['id'])),
            'columns' => $cols,
        ];
    }
    return $tables;
}

/** The quoted words of a PHP array literal, or its keys when it is a map. @return list<string> */
function quotedWords(string $php): array
{
    if (preg_match_all('/[\'"]([^\'"]+)[\'"]\s*=>/', $php, $keys) > 0) {
        return array_values(array_unique($keys[1]));
    }
    preg_match_all("/'((?:[^'\\\\]|\\\\.)+)'|\"([^\"]+)\"/", $php, $m, PREG_SET_ORDER);
    return array_values(array_unique(array_map(static fn(array $w): string => stripslashes($w[1] !== '' ? $w[1] : $w[2]), $m)));
}

/** The expressions of the first PHP array literal in a text, split at its own commas. @return list<string> */
function firstArrayItems(string $php): array
{
    $start = strpos($php, '[');
    if ($start === false) {
        return [];
    }
    $items = [''];
    $depth = 0;
    $quote = '';
    for ($i = $start + 1, $n = strlen($php); $i < $n; $i++) {
        $ch = $php[$i];
        if ($quote !== '') {
            $quote = $ch === $quote && $php[$i - 1] !== '\\' ? '' : $quote;
        } elseif ($ch === "'" || $ch === '"') {
            $quote = $ch;
        } elseif (str_contains('([{', $ch)) {
            $depth++;
        } elseif (str_contains(')]}', $ch)) {
            if ($depth-- === 0) {
                break;
            }
        } elseif ($ch === ',' && $depth === 0) {
            $items[] = '';
            continue;
        }
        $items[count($items) - 1] .= $ch;
    }
    $items = array_map('trim', $items);
    return end($items) === '' ? array_slice($items, 0, -1) : $items;
}

/**
 * What the app itself lets into each column: the values of every `V::oneOf(…, LIST, 'column')` in a method
 * that writes the column (or in a helper it calls), and the fixed values its SQL writes there. The same
 * column name means different things in different tables, so choices are kept per table.
 *
 * @param array<string, array{columns: list<array{name: string, default: ?string}>}> $tables
 * It also tells which columns the app takes from a request at all. The others (numbers it hands out, totals,
 * stamps, who did it) it fills in itself.
 *
 * @return array{choices: array<string, array<string, list<string>>>, asked: array<string, array<string, true>>}
 */
function parseColumnUse(string $appDir, array $tables): array
{
    $lists = [];
    $methods = [];
    foreach (glob($appDir . '/server/src/App/*.php') ?: [] as $file) {
        $class = basename($file, '.php');
        $src = (string) file_get_contents($file);
        preg_match_all('/\bconst\s+([A-Z0-9_]+)\s*=\s*\[([\s\S]*?)\]\s*;/', $src, $consts, PREG_SET_ORDER);
        foreach ($consts as $c) {
            $lists[$class . '::' . $c[1]] = quotedWords($c[2]);
        }
        $parts = preg_split('/\bfunction\s+(\w+)\s*\(/', $src, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        for ($i = 1; $i < count($parts); $i += 2) {
            $methods[$class . '::' . $parts[$i]] = $parts[$i + 1];
        }
    }

    // field => values, for each method; a helper's own lists count for the methods that call it
    $own = [];
    foreach ($methods as $name => $body) {
        $class = explode('::', $name)[0];
        preg_match_all('/V::oneOf\s*\([^;]*?(?:(\w+)::([A-Z0-9_]+)|\[([^\[\]]*)\])\s*,\s*[\'"](\w+)[\'"]/', $body, $checks, PREG_SET_ORDER);
        foreach ($checks as $c) {
            $values = $c[2] !== '' ? ($lists[($c[1] === 'self' ? $class : $c[1]) . '::' . $c[2]] ?? []) : quotedWords($c[3]);
            $own[$name][$c[4]] = array_values(array_unique([...($own[$name][$c[4]] ?? []), ...$values]));
        }
    }
    $listsOf = function (string $name, array $seen = []) use (&$listsOf, $methods, $own): array {
        $found = $own[$name] ?? [];
        preg_match_all('/(\w+)::(\w+)\s*\(/', $methods[$name], $calls, PREG_SET_ORDER);
        foreach ($calls as $c) {
            $callee = ($c[1] === 'self' ? explode('::', $name)[0] : $c[1]) . '::' . $c[2];
            if (isset($methods[$callee]) && !isset($seen[$callee]) && $callee !== $name) {
                $found += $listsOf($callee, $seen + [$name => true]);
            }
        }
        return $found;
    };
    // The method with the helpers it calls, as one text
    $textOf = function (string $name, array $seen = []) use (&$textOf, $methods): string {
        $text = $methods[$name];
        preg_match_all('/(?:(\w+)::|\$this->)(\w+)\s*\(/', $methods[$name], $calls, PREG_SET_ORDER);
        foreach ($calls as $c) {
            $callee = (in_array($c[1], ['', 'self'], true) ? explode('::', $name)[0] : $c[1]) . '::' . $c[2];
            if (isset($methods[$callee]) && !isset($seen[$callee]) && $callee !== $name) {
                $text .= $textOf($callee, $seen + [$name => true]);
            }
        }
        return $text;
    };

    $choices = [];
    $asked = [];
    $defaults = [];
    foreach ($tables as $table => $info) {
        $defaults[$table] = array_column($info['columns'], 'default', 'name');
    }
    foreach ($methods as $name => $body) {
        $writes = [];
        preg_match_all('/\bUPDATE\s+(\w+)\s+SET\s+(.*?)(?:\bWHERE\b|["\']\s*[,)])/is', $body, $updates, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($updates as $found) {
            $u = array_column($found, 0);
            preg_match_all("/(\\w+)\\s*=\\s*(\\?|\\\\?'([^'\\\\]*)\\\\?')/", $u[2], $sets, PREG_SET_ORDER);
            $given = firstArrayItems(substr($body, $found[0][1] + strlen($u[0])));
            $given = substr_count($u[2], '?') === count(array_keys(array_column($sets, 2), '?', true)) ? $given : [];
            foreach ($sets as $s) {
                $writes[] = [$u[1], $s[1], $s[2] === '?' ? null : $s[3], $s[2] === '?' ? (string) array_shift($given) : ''];
            }
        }
        preg_match_all('/\bINSERT\s+(?:OR\s+\w+\s+)?INTO\s+(\w+)\s*\(([^)]*)\)\s*VALUES\s*\(([^)]*)\)/i', $body, $inserts, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($inserts as $found) {
            $ins = array_column($found, 0);
            $values = array_map('trim', explode(',', $ins[3]));
            $given = firstArrayItems(substr($body, $found[0][1] + strlen($ins[0])));
            $given = count($given) === count(array_keys($values, '?', true)) ? $given : [];
            foreach (array_map('trim', explode(',', $ins[2])) as $i => $column) {
                $value = $values[$i] ?? '?';
                $writes[] = [$ins[1], $column, preg_match("/^\\\\?'(.*?)\\\\?'$/", $value, $lit) === 1 ? $lit[1] : null,
                    $value === '?' ? (string) array_shift($given) : ''];
            }
        }
        $fields = $listsOf($name);
        $text = $writes === [] ? '' : $textOf($name);
        foreach ($writes as [$table, $column, $literal, $given]) {
            if (!array_key_exists($column, $defaults[$table] ?? [])) {
                continue;
            }
            // Taken by its own name (or the name without the unit), or into the variable the statement stores.
            $names = '[\'"](?:' . $column . '|' . preg_replace('/_(?:cents|json)$/', '', $column) . ')[\'"]';
            if (preg_match('/\$input\[' . $names . '\]|V::\w+\(\s*\$\w+\[' . $names . '\]/', $text) === 1
                || (preg_match('/^(?:\w+::\w+\()?(\$\w+)\)?$/', $given, $var) === 1 && preg_match('/' . preg_quote($var[1], '/') . '\s*=[^;]*\$input\[/', $body) === 1)) {
                $asked[$table][$column] = true;
            }
            $values = $literal !== null ? [$literal] : ($fields[$column] ?? []);
            $choices[$table][$column][$literal !== null ? 'fixed' : 'listed'][$name] = $values;
        }
    }

    $out = [];
    foreach ($choices as $table => $columns) {
        foreach ($columns as $column => $found) {
            $default = (string) ($defaults[$table][$column] ?? '');
            $sets = array_filter($found['listed'] ?? []);
            // A method that writes two tables checks both under one name (a return and the product it puts back
            // both have a "status"). The column's own lists are the ones that hold its default.
            $sets = array_filter($sets, static fn(array $set): bool => in_array($default, $set, true)) ?: $sets;
            if ($sets === []) {
                continue;
            }
            $listed = array_unique(array_merge(...array_values($sets)));
            $fixed = array_unique(array_merge(...array_values($found['fixed'] ?? [[]])));
            $out[$table][$column] = array_values(array_filter(
                array_unique([...$listed, ...$fixed, $default]),
                static fn(string $v): bool => $v !== ''
            ));
        }
    }
    return ['choices' => $out, 'asked' => $asked];
}

function humanize(string $ident): string
{
    $clean = preg_replace('/^(?:ak|au|us|ohs)_/', '', $ident) ?? $ident;
    $label = ucwords(str_replace(['_', '-'], ' ', $clean));
    $replacements = [
        ' Id' => '',
        'Cents' => '(Cents)',
        'Sms' => 'SMS',
        'Po ' => 'PO ',
        'Po' => 'PO',
        'Acat' => 'ACAT',
        'Bdbn' => 'BDBN',
        'Poa' => 'POA',
        'Car' => 'CAR',
        'Ncr' => 'NCR',
        'Ohs' => 'OHS',
        'Kb ' => 'KB ',
        'Wo ' => 'Work Order ',
        'Abn' => 'ABN',
        'Tfn' => 'TFN',
        'Url' => 'URL',
        'Sku' => 'SKU',
    ];
    foreach ($replacements as $from => $to) {
        if ($from === ' Id' && str_ends_with($label, ' Id')) {
            $label = substr($label, 0, -3);
        } elseif ($from !== ' Id' && $from !== 'Po') {
            $label = str_replace($from, $to, $label);
        }
    }
    return trim($label);
}

/**
 * Resolve a `*_id` foreign key column to another domain table in the same app (if any).
 *
 * @param list<string> $domainTables
 */
function resolveForeignTable(string $colName, string $currentTable, array $domainTables): ?string
{
    if (!str_ends_with($colName, '_id') || in_array($colName, ['user_id', 'tax_id', 'external_id', 'device_uid', 'member_id', 'caller_id'], true)) {
        return null;
    }
    $stem = substr($colName, 0, -3);
    if ($stem === '') return null;

    // Candidate table names ordered from most specific to fallback
    $candidates = [
        $stem,
        $stem . 's',
        $stem . 'es',
        str_ends_with($stem, 'y') ? substr($stem, 0, -1) . 'ies' : '',
    ];
    // Handle table prefix (ak_, au_, us_, ohs_)
    $prefix = '';
    if (preg_match('/^([a-z]{2,3}_)/', $currentTable, $pm)) {
        $prefix = $pm[1];
        foreach ([$stem, $stem . 's', $stem . 'es', str_ends_with($stem, 'y') ? substr($stem, 0, -1) . 'ies' : ''] as $c) {
            if ($c !== '') $candidates[] = $prefix . $c;
        }
    }
    foreach ($candidates as $cand) {
        if ($cand !== '' && $cand !== $currentTable && in_array($cand, $domainTables, true)) {
            return $cand;
        }
    }
    // Suffix match (e.g. request_id -> maintenance_requests, order_id -> cafe_orders / shop_orders, job_id -> repair_jobs)
    foreach ($domainTables as $tbl) {
        if ($tbl === $currentTable) continue;
        if (str_ends_with($tbl, '_' . $stem . 's') || str_ends_with($tbl, '_' . $stem) || (str_ends_with($stem, 'y') && str_ends_with($tbl, '_' . substr($stem, 0, -1) . 'ies'))) {
            return $tbl;
        }
    }
    // Common domain aliases
    $aliases = [
        'po' => 'purchase_orders',
        'wo' => 'work_orders',
        'thread' => 'ak_sms_threads',
        'package' => 'menu_packages',
        'table' => 'dining_tables',
        'team' => 'cleaning_teams',
        'staff' => 'brigade_staff',
        'employee' => 'onboardings',
    ];
    if (isset($aliases[$stem]) && in_array($aliases[$stem], $domainTables, true) && $aliases[$stem] !== $currentTable) {
        return $aliases[$stem];
    }
    return null;
}

/**
 * The columns that tell one record from another in a picker or a list: what it is called, then its number,
 * and for a record with neither (an appointment, a visit) when it is and what kind.
 *
 * @param list<array{name: string, type: string}> $cols
 * @return list<string>
 */
function pickDisplayColumns(array $cols, string $table): array
{
    $names = [];
    foreach ($cols as $c) {
        if (!in_array($c['name'], AUTO_MANAGED_COLS, true) && !str_ends_with($c['name'], '_id') && !str_ends_with($c['name'], '_json')) {
            $names[] = $c['name'];
        }
    }
    $matching = static fn(string $pattern): array => array_values(preg_grep($pattern, $names) ?: []);
    // The record's own name: "client_name" in clients, not the customer named on an order
    $own = array_values(array_filter($matching('/_name$/'), static fn(string $n): bool => str_contains($table, substr($n, 0, -5))));
    $people = array_values(array_intersect(['first_name', 'last_name'], $names));
    $called = array_values(array_intersect(['name', 'full_name', 'display_name', 'title', 'business_name', 'company_name'], $names));
    // Not who works on it: that is the same person on many records
    $staff = '(?!assigned|server|adviser|advisor|barista|inspector|interviewer)';
    $number = $matching('/^' . $staff . '\w*_(?:number|code|ref|reference)$|^(?:sku|code|reference|registration|rego|plate_number)$/');
    $about = [...$matching('/^subject$/'), ...$matching('/^' . $staff . '\w*(?:_name|_title)$|^(?:address|item|topic|description|summary)$/')];
    $when = $matching('/(?:_date|^date)$/');

    $what = $called !== [] ? array_slice($called, 0, 1) : ($people !== [] ? $people : array_slice($own ?: $about, 0, 1));
    $picked = array_values(array_unique([...array_slice($number, 0, 1), ...$what]));
    if (count($picked) < 2) {
        $picked = array_values(array_unique([...$picked, ...array_slice($when, 0, 1), ...array_slice($matching('/_time$|^time$/'), 0, 1)]));
    }
    if ($picked === []) {
        $picked = array_slice($names, 0, 3);
    }
    if (count($picked) < 2) {
        $rest = array_diff([...$matching('/_type$|^(?:type|category|email|phone)$/'), ...$names], $picked);
        $picked = [...$picked, ...array_slice($rest, 0, 1)];
    }
    return array_slice($picked, 0, 3) ?: ['id'];
}

/**
 * A column the app fills in itself and never takes from a request: the number it hands out, a total, a score,
 * a stamp, who did it. Links stay on the form, and so does text copied from a linked record, because nothing
 * else would put it in a row made here.
 *
 * @param array{name: string, type: string, notNull: bool, default: ?string} $col
 */
function workedOutByApp(array $col, bool $asked, bool $isFk, bool $copied): bool
{
    if ($isFk) return false;
    if (str_ends_with($col['name'], '_json')) return true;
    if ($asked) return false;
    $isNumber = preg_match('/INT|REAL|FLOA|DOUB|NUMERIC|DECIMAL/', $col['type']) === 1;
    if (!$isNumber && (string) $col['default'] !== '') return true;
    if ($copied) return false;
    return $isNumber
        || preg_match('/_by$|_date$|_deadline$/', $col['name']) === 1
        || ($col['notNull'] && preg_match('/_(?:number|code|ref)$/', $col['name']) === 1);
}

function inferFormFieldType(string $colName, string $sqlType, bool $hasOptions, bool $isFk): string
{
    if ($isFk) return 'linked_record';
    if ($hasOptions) return 'dropdown';
    $l = strtolower($colName);
    if (str_contains($l, 'email')) return 'email';
    if (preg_match('/phone|mobile|tel$/', $l) === 1) return 'phone';
    if (preg_match('/(?:^|_)(?:url|website|link)(?:_|$)/', $l) === 1) return 'url';
    if (preg_match('/rating|score/', $l) === 1 && str_contains($sqlType, 'INT')) return 'number';
    if (preg_match('/_date$|^date$|due_?date|start_?date|end_?date|dob|birth|lease_start|expiry|scheduled_date|reported_date|inspection_date/', $l) === 1) return 'date';
    if (preg_match('/_time$|^time$/', $l) === 1) return 'time';
    if (preg_match('/INT|REAL|FLOA|DOUB|NUMERIC|DECIMAL/', $sqlType) === 1) return 'number';
    if (preg_match('/description|notes|details|body|comment|message|address|summary|work_done|instructions|requirements|findings|action_plan|transcript|content|bio|allergies|dietary/', $l) === 1) return 'long_text';
    return 'short_text';
}

function tablePackFormId(string $table): string
{
    return str_replace('_', '-', $table);
}

$totalPacks = 0;
$totalForms = 0;
$totalZipBytes = 0;

// FormLogic's own copies got new screens in version 1.1.0. Building from an older source would put the old ones back.
foreach (APP_MAP as $softnDir => $legacyPackId) {
    $source = json_decode((string) @file_get_contents("$sourceBase/$softnDir/manifest.json"), true)['version'] ?? '0';
    $here = json_decode((string) @file_get_contents("$outBase/$legacyPackId-softn/pack.json"), true)['version'] ?? '0';
    if (version_compare($source, $here, '<')) {
        fwrite(STDERR, "$softnDir is version $source there and $here here. Nothing was built.\n");
        exit(1);
    }
}

foreach (APP_MAP as $softnDir => $legacyPackId) {
    $srcDir = $sourceBase . '/' . $softnDir;
    $legacyPackPath = $legacyPacksBase . '/' . $legacyPackId . '/pack.json';
    if (!is_dir($srcDir) || !is_file($srcDir . '/manifest.json')) {
        fwrite(STDERR, "Missing SoftN app: {$srcDir}\n");
        exit(1);
    }

    $manifest = json_decode((string) file_get_contents($srcDir . '/manifest.json'), true, 64, JSON_THROW_ON_ERROR);
    $legacyMeta = is_file($legacyPackPath) ? json_decode((string) file_get_contents($legacyPackPath), true, 64, JSON_THROW_ON_ERROR) : [];

    $slug = $legacyPackId . '-softn';
    $outDir = $outBase . '/' . $slug;
    if (!is_dir($outDir)) {
        mkdir($outDir, 0755, true);
    }

    // 1. Package validated .softn archive (ZIP) from the SoftN app folder
    $softnZipPath = $outDir . '/' . $slug . '.softn';
    $zip = new ZipArchive();
    if ($zip->open($softnZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        fwrite(STDERR, "Could not create {$softnZipPath}\n");
        exit(1);
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcDir, FilesystemIterator::SKIP_DOTS));
    $allRelPaths = [];
    foreach ($it as $entry) {
        if (!$entry->isFile() || $entry->isLink()) continue;
        $rel = str_replace('\\', '/', substr($entry->getPathname(), strlen($srcDir) + 1));
        if ($rel === '.htaccess' || str_ends_with($rel, '/.DS_Store') || $rel === '.DS_Store') continue;
        $allRelPaths[] = [$rel, $entry->getPathname()];
    }
    usort($allRelPaths, static fn(array $a, array $b): int => strcmp($a[0], $b[0]));
    foreach ($allRelPaths as [$rel, $abs]) {
        $zip->addFile($abs, $rel);
    }
    $zip->close();

    // Verify archive extracts & passes NativeAppService::validateProject()!
    $extractedProject = NativeAppService::extractProjectFromArchive($softnZipPath);
    $zipSize = (int) filesize($softnZipPath);
    $totalZipBytes += $zipSize;

    // 2. Parse SQLite schema & PHP controller enums to generate 100% schema-matched FormLogic Forms
    $seedRel = is_string($manifest['databases'][0]['seedSql'] ?? null)
        ? (string) $manifest['databases'][0]['seedSql']
        : 'server/migrations/schema.sql';
    $realSrcDir = realpath($srcDir);
    $realSeed = $realSrcDir !== false ? realpath($srcDir . '/' . $seedRel) : false;
    if ($realSrcDir === false || $realSeed === false || !str_starts_with($realSeed, rtrim($realSrcDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
        fwrite(STDERR, "Invalid seedSql path outside {$srcDir}: {$seedRel}\n");
        exit(1);
    }
    $schemaSql = (string) file_get_contents($realSeed);
    $parsedTables = parseSqlSchema($schemaSql);
    $columnUse = parseColumnUse($srcDir, $parsedTables);

    $domainTables = array_values(array_filter(
        array_keys($parsedTables),
        static fn(string $t): bool => !in_array($t, SYSTEM_TABLES, true)
    ));

    $softnPackAppId = $slug . '-app';
    $formsPackAppId = $slug . '-forms';
    $primaryColor = '#4f46e5';
    $theme = [
        'primaryColor' => $primaryColor,
        'backgroundColor' => '#ffffff',
        'textColor' => '#1f2937',
        'fontFamily' => 'Inter',
        'borderRadius' => 'medium',
    ];

    $displayColsByTable = [];
    foreach ($domainTables as $t) {
        $displayColsByTable[$t] = pickDisplayColumns($parsedTables[$t]['columns'], $t);
    }

    $forms = [];
    $appFormsList = [];
    $appReports = [];
    $appDashboardWidgets = [];
    $widgetY = 0;

    foreach ($domainTables as $idx => $tableName) {
        $tInfo = $parsedTables[$tableName];
        $packFormId = tablePackFormId($tableName);
        $title = humanize($tableName);

        // Columns of the records this table links to: the same name here is a copy of theirs
        $linkedColumns = [];
        foreach ($tInfo['columns'] as $col) {
            $linkedTable = resolveForeignTable($col['name'], $tableName, $domainTables);
            if ($linkedTable !== null) {
                array_push($linkedColumns, ...array_column($parsedTables[$linkedTable]['columns'], 'name'));
            }
        }
        $workedOut = [];
        $fields = [];
        $colBinding = [];
        $createdAtCol = null;
        $statusCol = null;
        $categoryFieldId = null;
        $numericFieldId = null;

        foreach ($tInfo['columns'] as $col) {
            $cn = $col['name'];
            $cl = strtolower($cn);
            if ($cl === 'created_at') $createdAtCol = $cn;
            if ($statusCol === null && in_array($cl, ['status', 'state', 'stage'], true)) $statusCol = $cn;

            if (in_array($cn, AUTO_MANAGED_COLS, true) || ($col['isPk'] && $col['isAuto'])) {
                continue;
            }
            if (preg_match('/password|token|secret|hash/i', $cn) === 1) {
                continue;
            }

            $fkTable = resolveForeignTable($cn, $tableName, $domainTables);
            $options = $columnUse['choices'][$tableName][$cn] ?? [];
            $hidden = workedOutByApp($col, isset($columnUse['asked'][$tableName][$cn]), $fkTable !== null, in_array($cn, $linkedColumns, true));
            $fieldType = inferFormFieldType($cn, $col['type'], $options !== [], $fkTable !== null);
            $props = [];
            if ($fkTable !== null) {
                $props = [
                    'targetFormId' => '@pack:' . tablePackFormId($fkTable),
                    'displayFieldIds' => $displayColsByTable[$fkTable] ?? ['id'],
                ];
            } elseif ($options !== []) {
                $optsList = [];
                foreach ($options as $oVal) {
                    $optsList[] = [
                        'id' => strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '_', $oVal)),
                        'label' => $oVal,
                        'value' => $oVal,
                    ];
                }
                $props = ['options' => $optsList];
                if ($col['default'] !== null && in_array($col['default'], $options, true)) {
                    $props['defaultValue'] = $col['default'];
                }
            }

            // Auto-numbered columns (*_number, *_code) should be optional in forms (auto-generated when empty)
            $isAutoSeq = preg_match('/(?:_number|_code|_ref)$/', $cl) === 1;
            $required = $col['notNull'] && $col['default'] === null && !$isAutoSeq;
            if ($hidden) {
                // Never asked for, shown read-only with the record, and filled by the app or the column's default
                $fieldType = 'hidden';
                $props = [];
                $required = false;
                if (preg_match('/_(?:by|at|date|json|number|code|ref)$/', $cl) !== 1) {
                    $workedOut[] = str_replace(' (Cents)', '', humanize($cn));
                }
            }

            $fields[] = [
                'id' => $cn,
                'type' => $fieldType,
                'label' => humanize($cn),
                'required' => $required,
                'properties' => $props === [] ? (object) [] : $props,
            ];
            $colBinding[$cn] = $cn;

            if ($categoryFieldId === null && ($fieldType === 'dropdown' || in_array($cl, ['status', 'priority', 'category', 'type'], true))) {
                $categoryFieldId = $cn;
            }
            if ($numericFieldId === null && $fieldType === 'number' && !str_ends_with($cl, '_id')) {
                $numericFieldId = $cn;
            }
        }

        $welcome = 'Saves straight to the "' . $tableName . '" table of ' . $manifest['name'] . ', so the app shows it at once.';
        if ($workedOut !== []) {
            $welcome .= ' The app works out these itself, and only for records made in it: ' . implode(', ', array_slice($workedOut, 0, 4))
                . (count($workedOut) > 4 ? ' and more.' : '.');
        }
        if ((CLASH_CHECKED[$softnDir] ?? '') === $tableName) {
            $welcome .= ' Clashes are checked only in the app, so make bookings there.';
        }
        array_unshift($fields, [
            'id' => 'welcome',
            'type' => 'welcome_screen',
            'label' => $title,
            'description' => $welcome,
            'required' => false,
            'properties' => (object) [],
        ]);

        // Per-form KPI & Chart dashboard screen using real bound field IDs
        $formWidgets = [
            [
                'id' => 'k1',
                'title' => 'Total ' . $title,
                'layout' => ['x' => 0, 'y' => 0, 'w' => 4, 'h' => 1],
                'kind' => 'report',
                'spec' => ['formId' => '@pack:' . $packFormId, 'viz' => 'kpi', 'measure' => ['fn' => 'count']],
            ],
        ];
        if ($categoryFieldId !== null) {
            $formWidgets[] = [
                'id' => 'c1',
                'title' => $title . ' by ' . humanize($categoryFieldId),
                'layout' => ['x' => 0, 'y' => 1, 'w' => 6, 'h' => 3],
                'kind' => 'report',
                'spec' => [
                    'formId' => '@pack:' . $packFormId,
                    'viz' => 'bar',
                    'groupBy' => ['field' => $categoryFieldId, 'bucket' => 'none'],
                    'measure' => ['fn' => 'count'],
                    'seriesSort' => 'value',
                    'sort' => 'desc',
                    'limit' => 8,
                ],
            ];
        }
        $dispCols = $displayColsByTable[$tableName] ?? [];
        $titleField = $dispCols[0] ?? array_key_first($colBinding) ?? 'id';
        $subtitleField = $dispCols[1] ?? ($categoryFieldId ?? null);
        $listSpec = ['formId' => '@pack:' . $packFormId, 'titleField' => $titleField, 'limit' => 10];
        if (is_string($subtitleField) && $subtitleField !== $titleField) {
            $listSpec['subtitleField'] = $subtitleField;
        }
        $formWidgets[] = [
            'id' => 'l1',
            'title' => 'Recent ' . $title,
            'layout' => ['x' => 0, 'y' => 4, 'w' => 12, 'h' => 3],
            'kind' => 'list',
            'list' => $listSpec,
        ];

        $forms[] = [
            'packFormId' => $packFormId,
            'title' => $title,
            'icon' => $legacyMeta['icon'] ?? 'Table',
            'description' => 'Live FormLogic form synced directly to SQLite table "' . $tableName . '" in ' . $manifest['name'] . '.',
            'settings' => [
                'presentationMode' => 'both',
                'defaultPresentationMode' => 'classic',
                'showProgressBar' => true,
                'allowBackNavigation' => true,
                'submitButtonText' => 'Save ' . $title,
                'isClosed' => false,
                'nativeTableBinding' => [
                    'appId' => '@packApp:' . $softnPackAppId,
                    'table' => $tableName,
                    'primaryKey' => $tInfo['primaryKey'],
                    'columns' => $colBinding,
                    'createdAtColumn' => $createdAtCol,
                    'statusColumn' => $statusCol,
                ],
            ],
            'theme' => $theme,
            'fields' => $fields,
            'customScreen' => [
                'enabled' => true,
                'allowNewResponses' => true,
                'kind' => 'dashboard',
                'dashboard' => [
                    'version' => 1,
                    'cols' => 12,
                    'widgets' => $formWidgets,
                ],
            ],
        ];

        $appFormsList[] = [
            'packFormId' => $packFormId,
            'displayName' => $title,
            'sortOrder' => $idx,
            'isVisible' => true,
        ];

        // Companion Management App KPI + breakdown charts (for first 4 primary tables)
        if ($idx < 4) {
            $kpiSpec = ['formId' => '@pack:' . $packFormId, 'viz' => 'kpi', 'measure' => ['fn' => 'count'], 'color' => ['blue', 'emerald', 'violet', 'amber'][$idx % 4]];
            $appReports[] = [
                'id' => 'kpi_' . $tableName,
                'name' => 'Total ' . $title,
                'type' => 'builder',
                'spec' => $kpiSpec,
            ];
            $appDashboardWidgets[] = [
                'id' => 'wk_' . $idx,
                'kind' => 'report',
                'title' => 'Total ' . $title,
                'layout' => ['x' => ($idx % 4) * 3, 'y' => 0, 'w' => 3, 'h' => 2],
                'spec' => $kpiSpec,
            ];
            if ($categoryFieldId !== null && $idx < 2) {
                $barSpec = [
                    'formId' => '@pack:' . $packFormId,
                    'viz' => 'bar',
                    'groupBy' => ['field' => $categoryFieldId, 'bucket' => 'none'],
                    'measure' => ['fn' => 'count'],
                    'color' => $idx === 0 ? 'indigo' : 'teal',
                    'showDataLabels' => true,
                ];
                $appReports[] = [
                    'id' => 'bar_' . $tableName,
                    'name' => $title . ' by ' . humanize($categoryFieldId),
                    'type' => 'builder',
                    'spec' => $barSpec,
                ];
                $appDashboardWidgets[] = [
                    'id' => 'wc_' . $idx,
                    'kind' => 'report',
                    'title' => $title . ' by ' . humanize($categoryFieldId),
                    'layout' => ['x' => $idx * 6, 'y' => 2, 'w' => 6, 'h' => 4],
                    'spec' => $barSpec,
                ];
            }
        }
    }

    $packName = (string) ($manifest['name'] ?? $softnDir);
    $packDesc = (string) ($manifest['description'] ?? ($legacyMeta['description'] ?? ''));
    $tags = array_values(array_unique(array_merge(
        is_array($legacyMeta['tags'] ?? null) ? $legacyMeta['tags'] : [],
        ['softn', 'sqlite', 'shared-database']
    )));
    $screenshots = is_array($legacyMeta['screenshots'] ?? null) ? $legacyMeta['screenshots'] : [];

    // 3. Build install.json (Unified Pack: SoftN App + Linked FormLogic Management App + Schema-Matched Forms)
    $installDef = [
        'formatVersion' => 1,
        'packMeta' => [
            'id' => $slug,
            'name' => $packName . ' (SoftN + Forms)',
            'description' => $packDesc . ' Includes the full-stack SoftN application plus ' . count($forms) . ' schema-matched FormLogic forms & management charts sharing the same live SQLite database.',
            'version' => (string) ($manifest['version'] ?? '1.0.0'),
            'author' => 'FormLogic',
            'tags' => $tags,
        ],
        'forms' => $forms,
        'apps' => [
            [
                'packAppId' => $softnPackAppId,
                'name' => $packName,
                'description' => $packDesc,
                'settings' => [
                    'softnApp' => true,
                    'appKind' => 'softn',
                ],
                'theme' => $theme,
                'forms' => [],
                'roles' => [],
            ],
            [
                'packAppId' => $formsPackAppId,
                'name' => $packName . ' Forms & Charts',
                'description' => 'FormLogic CRUD forms, tables, and live charts connected directly to ' . $packName . '\'s SQLite database.',
                'settings' => [
                    'appKind' => 'admin',
                    'unifiedSqlite' => true,
                    'sharedDatabaseAppId' => '@packApp:' . $softnPackAppId,
                    'linkedSoftnAppId' => '@packApp:' . $softnPackAppId,
                ],
                'theme' => $theme,
                'forms' => $appFormsList,
                'reports' => $appReports,
                'customScreen' => [
                    'enabled' => true,
                    'mode' => 'dashboard',
                    'dashboard' => [
                        'version' => 1,
                        'cols' => 12,
                        'widgets' => $appDashboardWidgets,
                    ],
                ],
                'roles' => [],
            ],
        ],
    ];

    // Validate the generated install definition with FormLogic's real PackService::validateDefinition()!
    PackService::validateDefinition($installDef);

    file_put_contents(
        $outDir . '/install.json',
        json_encode($installDef, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
    );

    $packMeta = [
        'id' => $slug,
        'slug' => $slug,
        'name' => $packName . ' — SoftN App & Linked Forms',
        'shortName' => $packName,
        'description' => $packDesc . ' Includes the full-stack SoftN application (PHP + SQLite) plus ' . count($forms) . ' schema-matched FormLogic CRUD forms and charts sharing the exact same live SQLite database.',
        'icon' => $legacyMeta['icon'] ?? 'Layers',
        'category' => $legacyMeta['category'] ?? 'Business apps',
        'tags' => $tags,
        'version' => (string) ($manifest['version'] ?? '1.0.0'),
        'formatVersion' => 1,
        'itemType' => 'softn_app',
        'softnArchive' => $slug . '.softn',
        'softnPackAppId' => $softnPackAppId,
        'formsPackAppId' => $formsPackAppId,
        'companionPackSlug' => $legacyPackId,
        'priceCents' => 0,
        'currency' => 'USD',
        'billingModel' => 'free',
        'sourceVisibility' => 'open',
        'demoEnabled' => true,
        'featured' => in_array($legacyPackId, ['property-maintenance', 'brewdesk-cafe-ops', 'job-invoice-management', 'clinic-appointment-intake', 'mechanic-workshop', 'agrilog-farm'], true),
        'tables' => $domainTables,
        'formCount' => count($forms),
        'appCount' => 2,
        'screenshots' => $screenshots,
    ];
    file_put_contents(
        $outDir . '/pack.json',
        json_encode($packMeta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
    );

    $totalPacks++;
    $totalForms += count($forms);
    echo sprintf(
        "OK %-32s | tables=%2d | forms=%2d | .softn=%3dKB\n",
        $slug,
        count($domainTables),
        count($forms),
        (int) round($zipSize / 1024)
    );
}

echo sprintf(
    "\nBuilt %d Free SoftN + Linked Forms packs (%d schema-matched forms, %.2f MB total .softn archives).\n",
    $totalPacks,
    $totalForms,
    $totalZipBytes / (1024 * 1024)
);
