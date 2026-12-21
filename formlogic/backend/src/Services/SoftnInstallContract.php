<?php

declare(strict_types=1);

namespace FormLogic\Services;

use InvalidArgumentException;
use PDO;

/**
 * A server-generated install plan. Only the catalogue can supply one to the
 * installer. JSON submitted by a pack author cannot create this object.
 */
final class SoftnInstallContract
{
    private function __construct(
        public readonly string $identity,
        public readonly string $version,
        public readonly string $runtime,
        public readonly array $modes,
        public readonly string $revision,
        private readonly ?int $schemaVersion,
        private readonly array $schema
    ) {}

    public static function mode(array $options): string
    {
        if (!array_key_exists('mode', $options)) return 'bundle';
        if (!in_array($options['mode'], ['bundle', 'softn_only', 'link_forms'], true)) {
            throw new InvalidArgumentException('Invalid install mode. Choose bundle, softn_only or link_forms.');
        }
        return $options['mode'];
    }

    public static function inspect(array $meta): self
    {
        $install = json_decode((string)file_get_contents($meta['_installPath']), true, 128, JSON_THROW_ON_ERROR);
        $project = NativeAppService::extractProjectFromArchive($meta['_archivePath']);
        return self::fromProject($meta, $install, $project);
    }

    public static function fromProject(array $meta, array $install, array $project): self
    {
        [$files, , $manifest] = NativeAppService::validateProject($project);
        $slug = $meta['slug'];
        $identity = self::manifestIdentity($manifest);
        $version = $manifest['version'] ?? null;
        $runtime = $manifest['backend']['runtime'] ?? null;
        $hash = hash_file('sha256', $meta['_archivePath']);
        $nativeId = $meta['softnPackAppId'] ?? $slug . '-app';
        $reportId = $meta['formsPackAppId'] ?? $slug . '-forms';
        $ids = array_column($install['apps'] ?? [], 'packAppId');
        if (!is_string($identity) || $identity === '' || !is_string($runtime) || $runtime === ''
            || !is_string($version) || $version === '' || $version !== ($meta['version'] ?? null)
            || $version !== ($install['packMeta']['version'] ?? null) || ($install['packMeta']['id'] ?? null) !== $slug
            || !$hash || $hash !== ($meta['softnArchiveSha256'] ?? $hash)
            || !in_array($nativeId, $ids, true) || count($ids) !== count(array_unique($ids))
            || count($ids) !== count($install['apps'])) {
            throw new InvalidArgumentException('The SoftN installation metadata is incomplete or inconsistent.');
        }
        $db = count($manifest['databases'] ?? []) === 1 ? $manifest['databases'][0] : [];
        $schema = [];
        $modes = ['softn_only'];
        // Older SoftN v2 uses path=db/app.db for its built-in SQLite store.
        $legacyDb = ($manifest['engine'] ?? null) === 2 && ($db['path'] ?? null) === 'db/app.db';
        if (($db['engine'] ?? ($legacyDb ? 'sqlite' : null)) === 'sqlite' && in_array($reportId, $ids, true) && count($ids) === 2
            && !empty($install['forms']) && !empty($db['seedSql'])) {
            $schema = self::reportSchema($db, $files, $install['forms'], $nativeId);
            if ($schema !== []) $modes = ['bundle', 'softn_only', 'link_forms'];
        }
        return new self($identity, $version, $runtime, $modes,
            hash('sha256', $hash . "\n" . json_encode($install, JSON_THROW_ON_ERROR)), $db['schemaVersion'] ?? null, $schema);
    }

    // Some legacy projects have no explicit identity. Only a byte-equivalent
    // manifest qualifies. A display name or catalogue slug alone never does.
    private static function manifestIdentity(array $manifest): string
    {
        return isset($manifest['id']) && is_string($manifest['id']) && $manifest['id'] !== ''
            ? 'id:' . $manifest['id']
            : 'legacy:' . hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR));
    }

    public function describe(): array
    {
        return ['runtime' => $this->runtime, 'modes' => $this->modes, 'revision' => $this->revision];
    }

    /** Never execute SQL from an archive in the host. Recognise only bounded
     * SQLite column declarations from the seed and additive migrations. Fail
     * closed on any unmapped binding. SQLite type affinity drives comparisons. */
    private static function reportSchema(array $db, array $files, array $forms, string $nativeId): array
    {
        $ddl = $files[$db['seedSql']] ?? '';
        foreach ($db['migrations'] ?? [] as $m) $ddl .= "\n" . ($files[$m['file'] ?? ''] ?? '');
        $ddl = (string)preg_replace('~--[^\n]*|/\*.*?\*/~s', '', $ddl);
        $columns = [];
        $name = '["\x60\[]?([A-Za-z_]\w*)["\x60\]]?';
        preg_match_all('~\bCREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?' . $name . '\s*\(([^;]+)\)\s*(?:STRICT|WITHOUT\s+ROWID)?\s*;~i', $ddl, $tables, PREG_SET_ORDER);
        foreach ($tables as $table) {
            preg_match_all('~(?:^|,)\s*' . $name . '\s+([a-z]+)\b~i', $table[2], $defs, PREG_SET_ORDER);
            foreach ($defs as $def) $columns[$table[1]][$def[1]] = self::affinity($def[2]);
        }
        preg_match_all('~\bALTER\s+TABLE\s+' . $name . '\s+ADD\s+(?:COLUMN\s+)?' . $name . '\s+([a-z]+)\b~i', $ddl, $added, PREG_SET_ORDER);
        foreach ($added as $def) $columns[$def[1]][$def[2]] = self::affinity($def[3]);
        $required = [];
        foreach ($forms as $form) {
            $b = $form['settings']['nativeTableBinding'] ?? [];
            $table = $b['table'] ?? '';
            if (($b['appId'] ?? null) !== '@packApp:' . $nativeId || !isset($columns[$table])
                || empty($b['primaryKey']) || empty($b['columns'])) return [];
            $required[$table]['pk'] = $b['primaryKey'];
            $names = [...$b['primaryKey'], ...array_values($b['columns'])];
            foreach (['createdAtColumn', 'statusColumn'] as $key) {
                if (!empty($b[$key])) $names[] = $b[$key];
            }
            foreach ($names as $column) {
                if (!isset($columns[$table][$column])) return [];
                $required[$table]['fields'][$column] = $columns[$table][$column];
            }
        }
        return $required;
    }

    private static function affinity(string $type): string
    {
        $type = strtoupper($type);
        return match (true) {
            str_contains($type, 'INT') => 'INTEGER',
            preg_match('/CHAR|CLOB|TEXT/', $type) === 1 => 'TEXT',
            $type === '' || str_contains($type, 'BLOB') => 'BLOB',
            preg_match('/REAL|FLOA|DOUB/', $type) === 1 => 'REAL',
            default => 'NUMERIC',
        };
    }

    /** Enforce direct ownership in the caller before inspecting any project or database. */
    public function checkTarget(NativeAppService $native, string $id, string $status, ?callable $commit = null): void
    {
        if ($status === 'archived') throw new InvalidArgumentException('This app is archived.');
        if (!$this->schema) throw new InvalidArgumentException('This version has no verified reporting schema.');
        if ($native->databaseAppId($id) !== $id) throw new InvalidArgumentException('Choose the primary app, not a linked copy.');
        $manifest = $native->installedManifest($id);
        // NativeAppService::runnerFiles adds the per-installation ID only
        // to the staged manifest. Compare all other fields first, then verify
        // the untouched source under the shared lock before using the DB.
        $candidate = $manifest;
        $legacy = str_starts_with($this->identity, 'legacy:');
        if ($legacy && ($candidate['id'] ?? null) === 'formlogic.app.' . $id) unset($candidate['id']);
        if (self::manifestIdentity($candidate) !== $this->identity) throw new InvalidArgumentException('This is a different SoftN app.');
        if (($manifest['version'] ?? null) !== $this->version || ($manifest['databases'][0]['schemaVersion'] ?? null) !== $this->schemaVersion
            || ($manifest['backend']['runtime'] ?? null) !== $this->runtime) {
            throw new InvalidArgumentException('The installed version or database schema differs from these reports.');
        }
        try {
            // Report validation failures outside the callback. On systems that retain
            // exception arguments, throwing through it can keep SQLite handles alive.
            $failure = $native->withDatabase($id, function (PDO $db) use ($native, $manifest, $candidate, $legacy, $id, $commit): ?string {
                if ($native->databaseAppId($id) !== $id || $native->installedManifest($id) !== $manifest || NativeAppService::sandboxRootOverride($id) !== null) {
                    return 'The target has changed. Choose it again.';
                }
                if ($legacy) {
                    // An explicitly declared lookalike ID must never qualify.
                    $original = $native->get($id)['files']['manifest.json'] ?? null;
                    if (!is_string($original) || json_decode($original, true) !== $candidate) {
                        return 'This is a different SoftN app.';
                    }
                }
                $db->exec('PRAGMA query_only=ON');
                $db->beginTransaction();
                if ($this->schemaVersion !== null && (int)$db->query('PRAGMA user_version')->fetchColumn() !== $this->schemaVersion) {
                    return 'Open the app to finish its database upgrade first.';
                }
                foreach ($this->schema as $table => $required) {
                    $type = $db->prepare("SELECT type FROM sqlite_schema WHERE name = ?");
                    $type->execute([$table]);
                    if ($type->fetchColumn() !== 'table') return "Missing table $table.";
                    $pk = $fields = [];
                    foreach ($db->query('PRAGMA table_info(' . $db->quote($table) . ')') as $field) {
                        $fields[$field['name']] = self::affinity($field['type']);
                        if ($field['pk']) $pk[(int)$field['pk']] = $field['name'];
                    }
                    ksort($pk);
                    if (array_values($pk) !== $required['pk']) return "The key for $table has changed.";
                    foreach ($required['fields'] as $column => $affinity) {
                        if (($fields[$column] ?? null) !== $affinity) return "Missing or incompatible column $table.$column.";
                    }
                }
                if ($commit !== null) $commit();
                return null;
            });
            if ($failure !== null) throw new InvalidArgumentException($failure);
        } catch (\RuntimeException $e) {
            if ($commit !== null) throw $e;
            throw new InvalidArgumentException('Open this app to initialise its database, then try again.', 0, $e);
        }
    }
}
