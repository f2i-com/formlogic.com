<?php

declare(strict_types=1);

namespace FormLogic\Tests\Qualification;

use FormLogic\Database\{MySQLConnection, SQLiteConnection};
use FormLogic\Services\{AppService, AppUserService, FileStorageService, FormService, HostedAppService, MarketplaceDemoPlan, NativeAppService, NativeTableFormBridge, PackService, ResponseService, ResponseVersionConflict, SandboxRunner, SoftnPackCatalog};
use PHPUnit\Framework\TestCase;

/** Uses only the built-in catalog in an isolated server created by scripts/test-workspace.py. */
final class BundledWorkspaceTest extends TestCase
{
    private \PDO $db;
    private NativeAppService $native;
    private PackService $pack;
    private AppService $apps;
    private SoftnPackCatalog $catalog;
    private string $storage;
    private string $user;

    public function testBundledPacks(): void
    {
        $root = getenv('WORKSPACE_TEST_ROOT');
        if (!$root) self::markTestSkipped('Use scripts/test-workspace.py with the bundled softn-packs directory.');
        $catalogDir = realpath(dirname(__DIR__, 2) . '/resources/softn-packs');
        self::assertNotFalse($catalogDir);
        self::assertSame($catalogDir, realpath(getenv('WORKSPACE_TEST_PACKS')));
        $database = getenv('DB_DATABASE');
        self::assertMatchesRegularExpression('/^fl_test_[a-f0-9]{16}$/D', $database);
        self::assertNotEquals(3306, (int) getenv('DB_PORT'));
        $mysql = new MySQLConnection([
            'host' => '127.0.0.1', 'port' => (int) getenv('DB_PORT'), 'database' => $database,
            'username' => 'root', 'password' => getenv('DB_PASSWORD'), 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
        ]);
        $this->db = $mysql->getConnection();
        self::assertDirectoryExists("$root/data");
        self::assertSame(realpath("$root/data"), realpath($this->db->query('SELECT @@datadir')->fetchColumn()));
        $mysql->ensureSchemaCurrent();
        // On Windows an exception trace can retain SQLite handles until the test runner exits.
        // Don't retain arguments or user data from the intentional stale-write failure.
        $this->iniSet('zend.exception_ignore_args', '1');
        $tmp = "$root/bundled-" . bin2hex(random_bytes(6));
        mkdir($tmp, 0700);
        $forms = new FormService($mysql, new SQLiteConnection("$tmp/forms"), null, new FileStorageService(['storagePath' => "$tmp/uploads"]));
        $this->apps = new AppService($mysql, $forms);
        $this->storage = "$tmp/native";
        $this->native = new NativeAppService($this->storage);
        $this->pack = new PackService($mysql, $forms, $this->apps, new AppUserService($mysql),
            new HostedAppService(new SandboxRunner(), "$tmp/hosted"), $this->native);
        $this->catalog = new SoftnPackCatalog($catalogDir);
        $files = glob("$catalogDir/*/pack.json");
        sort($files, SORT_STRING);
        self::assertNotEmpty($files);

        $file = dirname(__DIR__, 4) . '/docs/workspace/bundled.json';
        $shard = getenv('BUNDLED_SHARD');
        if ($shard !== false) {
            self::assertMatchesRegularExpression('/^[0-9]+$/D', $shard);
            self::assertLessThan(count($files), (int) $shard * 10);

        }
        $errors = [];
        $fixture = hash_file('sha256', __FILE__);
        foreach ($files as $index => $path) {
            $slug = basename(dirname($path));
            $batch = intdiv($index, 10);
            if ($shard !== false && $batch !== (int) $shard) continue;
            $start = hrtime(true);
            $row = [
                'outcome' => 'failed', 'version' => null, 'mode' => [], 'shard' => $batch,
                'evidence' => 'formlogic/backend/tests/Qualification/BundledWorkspaceTest.php',
                'fixture' => $fixture, 'testedAtUtc' => gmdate('c'),
                'mysql' => $this->db->query('SELECT VERSION()')->fetchColumn(), 'schemaStamp' => MySQLConnection::SCHEMA_STAMP,
            ];
            try {
                $this->qualify($slug, $row);
                $row['outcome'] = 'passed';
            } catch (\Throwable $e) {
                $row['reason'] = $row['stage'] ?? 'catalog';
                $errors[$slug] = $row['reason'] . ' ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
            }
            unset($row['stage']);
            $row['durationMs'] = (int) round((hrtime(true) - $start) / 1e6);
            // Shards can run in parallel on separate private servers. Merge only finished rows.
            $handle = fopen($file, 'c+');
            try {
                self::assertTrue(flock($handle, LOCK_EX));
                $saved = stream_get_contents($handle);
                $reports = $saved ? json_decode($saved, true, 32, JSON_THROW_ON_ERROR) : [];
                $reports = array_intersect_key($reports, array_flip(array_map(fn($p) => basename(dirname($p)), $files)));
                $reports[$slug] = $row;
                ksort($reports);
                $text = json_encode($reports, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
                rewind($handle);
                self::assertTrue(ftruncate($handle, 0));
                self::assertSame(strlen($text), fwrite($handle, $text));
            } finally {
                fclose($handle);
            }
            if (isset($errors[$slug])) fwrite(STDERR, "$slug " . $errors[$slug] . "\n");
        }
        self::assertSame([], $errors);
    }

    private function qualify(string $slug, array &$row): void
    {
        $meta = $this->catalog->getMeta($slug);
        self::assertSame($slug, $meta['slug']);
        $row['sha256'] = hash_file('sha256', $meta['_archivePath']);
        $row['installSha256'] = hash_file('sha256', $meta['_installPath']);
        $row['version'] = $meta['version'];
        $this->user = 'owner-' . bin2hex(random_bytes(8));
        $this->db->prepare("INSERT INTO users (id,email,password_hash,name,plan,cloud_until)
            VALUES(?,?,'x','Example','personal',DATE_ADD(NOW(),INTERVAL 30 DAY))")
            ->execute([$this->user, $this->user . '@example.test']);
        $installed = [];
        try {
            $row['stage'] = 'bundle';
            $bundle = $installed[] = $this->pack->importPack($this->catalog->buildInstallablePack($slug), $this->user, approvedConnectorGrants: []);
            self::assertCount(2, $bundle['apps']);
            $id = $bundle['apps'][0]['id'];
            $row['stage'] = 'setup';
            $this->api($id, '/api/session');
            $this->api($id, '/api/setup', MarketplaceDemoPlan::fromPack($slug, $meta['_archivePath'])->setup('Sample office'));
            $this->api($id, '/api/sample/load', []);
            $row['stage'] = 'bindings';
            $this->checkBindings($bundle, $id, $meta['formCount']);
            $row['forms'] = $meta['formCount'];
            $row['mode'][] = 'bundle';
            $row['stage'] = 'sample';
            $this->editSample($bundle, $id, $row);

            $row['stage'] = 'softn_only';
            $native = $installed[] = $this->pack->importPack($this->catalog->buildInstallablePack($slug, 'softn_only'),
                $this->user, approvedConnectorGrants: []);
            self::assertCount(1, $native['apps']);
            self::assertEmpty($native['forms']);
            $target = $native['apps'][0]['id'];
            self::assertNotSame($id, $target);
            $this->api($target, '/api/session');
            self::assertTrue($this->native->hasManagedDatabase($target));
            $row['mode'][] = 'softn_only';
            $row['stage'] = 'link_forms';
            $linked = $installed[] = $this->pack->importPack($this->catalog->buildInstallablePack($slug, 'link_forms', $target),
                $this->user, approvedConnectorGrants: [], linkFormsTargetId: $target);
            self::assertCount(1, $linked['apps']);
            $this->checkBindings($linked, $target, $meta['formCount']);
            $row['mode'][] = 'link_forms';
            $row['stage'] = 'uninstall';
        } finally {
            $row['uninstalled'] = 0;
            gc_collect_cycles();
            foreach (array_reverse($installed) as $installation) {
                $result = $this->pack->uninstallPack($installation['installationId'], $this->user);
                self::assertSame(count($installation['apps']), $result['appsDeleted']);
                self::assertSame(count($installation['forms']), $result['formsDeleted']);
                $row['uninstalled']++;
            }
        }
    }

    private function checkBindings(array $installed, string $id, int $count): void
    {
        $report = $this->apps->getApp($installed['apps'][array_key_last($installed['apps'])]['id'])['settings'];
        self::assertSame($id, $report['sharedDatabaseAppId']);
        self::assertSame($id, $report['linkedSoftnAppId']);
        self::assertCount($count, $installed['forms']);
        self::assertGreaterThan(0, $count);
        $bridge = new NativeTableFormBridge($this->db, $this->native, $this->apps);
        $schemas = $this->native->tableSchemas($id);
        foreach ($installed['forms'] as $form) {
            $binding = $bridge->resolveBinding($form['id']);
            self::assertSame($id, $binding['appId']);
            $schema = $schemas[$binding['table']];
            self::assertSame($schema['primaryKey'], $binding['primaryKey']);
            self::assertSame([], array_diff(array_values($binding['columns']), array_column($schema['fields'], 'name')));
        }
    }

    private function editSample(array $bundle, string $id, array &$row): void
    {
        $bridge = new NativeTableFormBridge($this->db, $this->native, $this->apps);
        $form = $bundle['forms'][0]['id'];
        $binding = $bridge->resolveBinding($form);
        $samples = $bridge->listResponses($binding);
        self::assertNotEmpty($samples);
        $row['sampleRows'] = count($samples);
        $row['table'] = $binding['table'];
        $record = $samples[0];
        $fields = array_filter($binding['columns'], static fn($name) =>
            str_ends_with($name, 'name') || in_array($name, ['incident_title', 'address'], true));
        self::assertNotEmpty($fields);
        $field = array_key_first($fields);
        $row['field'] = $binding['columns'][$field];
        $row['stage'] = 'edit';
        $new = 'Example ' . bin2hex(random_bytes(4));
        $before = ResponseService::etagOf($record);
        $edit = $bridge->updateResponse($binding, $record['id'], ['answers' => [$field => $new]], $before);
        self::assertSame($new, $edit['answers'][$field]);
        try {
            $bridge->updateResponse($binding, $record['id'], ['answers' => [$field => 'Stale']], $before);
            self::fail('A stale edit overwrote a confirmed edit');
        } catch (ResponseVersionConflict) {
            $row['staleRejected'] = true;
        }
        $row['stage'] = 'reopen';
        $fresh = new NativeAppService($this->storage);
        $this->api($id, '/api/session', null, $fresh);
        $again = new NativeTableFormBridge($this->db, $fresh, $this->apps);
        $loaded = $again->getResponse($again->resolveBinding($form), $record['id']);
        self::assertSame($new, $loaded['answers'][$field]);
        $row['reopened'] = true;
        $row['stage'] = 'csv';
        $export = $fresh->exportRecords($id, $binding['table'], 'csv');
        try {
            self::assertFalse($export['truncated']);
            self::assertStringContainsString($new, stream_get_contents($export['stream']));
            $row['csv'] = true;
        } finally {
            fclose($export['stream']);
        }
    }

    private function api(string $id, string $path, ?array $body = null, ?NativeAppService $native = null): void
    {
        $identity = ['appId' => $id, 'userId' => $this->user, 'roleId' => 'owner'];
        $result = ($native ?? $this->native)->containerRequest($id, [
            'method' => $body === null ? 'GET' : 'POST', 'path' => $path, 'query' => '',
            'headers' => (object) ['content-type' => 'application/json'],
            'bodyBase64' => $body === null ? '' : base64_encode(json_encode((object) $body, JSON_THROW_ON_ERROR)),
        ], $identity + ['authenticated' => true, 'userRole' => 'owner', 'formlogic' => $identity], 1);
        self::assertContains($result['status'], [200, 201], $path . ' HTTP ' . $result['status']);
        self::assertIsArray(json_decode(base64_decode($result['bodyBase64']), true, 64, JSON_THROW_ON_ERROR));
    }
}
