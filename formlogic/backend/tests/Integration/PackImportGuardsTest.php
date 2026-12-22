<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Controllers\PackController;
use FormLogic\Database\MySQLConnection;
use FormLogic\Database\SQLiteConnection;
use FormLogic\Services\AppService;
use FormLogic\Services\AppUserService;
use FormLogic\Services\FolderPackCatalog;
use FormLogic\Services\FormService;
use FormLogic\Services\NativeAppService;
use FormLogic\Services\PackService;
use FormLogic\Services\SoftnPackCatalog;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as SlimResponse;

/** What an import refuses, and what it won't take from a pack. */
final class PackImportGuardsTest extends TestCase
{
    private static ?MySQLConnection $mysql = null;
    private static ?PDO $pdo = null;
    /** @var array<string, string> */
    private static array $config = [];
    private static FormService $forms;
    private static PackService $packs;

    private string $userId = '';

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        if (is_file($root . '/.env')) {
            \Dotenv\Dotenv::createImmutable($root)->safeLoad();
        }
        self::$config = [
            'host' => $_ENV['DB_HOST'] ?? '127.0.0.1',
            'port' => $_ENV['DB_PORT'] ?? '3306',
            'database' => $_ENV['DB_TEST_DATABASE'] ?? 'formlogic_test',
            'username' => $_ENV['DB_USERNAME'] ?? 'root',
            'password' => $_ENV['DB_PASSWORD'] ?? '',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
        ];
        try {
            $conn = new MySQLConnection(self::$config);
            $conn->getConnection()->query('SELECT 1');
            $conn->initializeSchema();
            $conn->runMigrations();
        } catch (\Throwable $e) {
            self::markTestSkipped('No test database available: ' . $e->getMessage());
        }
        self::$mysql = $conn;
        self::$pdo = $conn->getConnection();
        $sqlite = new SQLiteConnection(sys_get_temp_dir() . '/fl-pack-guards-' . bin2hex(random_bytes(4)));
        self::$forms = new FormService($conn, $sqlite);
        self::$packs = new PackService($conn, self::$forms, new AppService($conn, self::$forms), new AppUserService($conn));
    }

    protected function setUp(): void
    {
        if (self::$mysql === null) {
            $this->markTestSkipped('No test database');
        }
        $this->userId = 'u-' . bin2hex(random_bytes(12));
        self::$pdo->prepare("INSERT INTO users (id, email, password_hash, name) VALUES (?, ?, 'x', 'T')")
            ->execute([$this->userId, $this->userId . '@test.local']);
    }

    protected function tearDown(): void
    {
        if (self::$pdo === null) {
            return;
        }
        self::$pdo->prepare('DELETE FROM pack_installations WHERE user_id = ?')->execute([$this->userId]);
        self::$pdo->prepare('DELETE FROM forms WHERE user_id = ?')->execute([$this->userId]);
        self::$pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$this->userId]);
    }

    private function pack(array $form = []): array
    {
        return [
            'formatVersion' => 1,
            'packMeta' => ['id' => 'guards-' . bin2hex(random_bytes(6)), 'name' => 'Guards', 'version' => '1.0.0'],
            'forms' => [$form + ['packFormId' => 'f1', 'title' => 'F1', 'fields' => [
                ['id' => 'email', 'type' => 'email', 'label' => 'Email', 'order' => 0, 'properties' => []],
            ]]],
        ];
    }

    private function installations(): int
    {
        $stmt = self::$pdo->prepare('SELECT COUNT(*) FROM pack_installations WHERE user_id = ?');
        $stmt->execute([$this->userId]);
        return (int) $stmt->fetchColumn();
    }

    public function testAnImportThatCannotGetTheLockRefusesInsteadOfInstallingTwice(): void
    {
        $pack = $this->pack();
        $lock = substr('fl_pack_install_' . hash('sha256', $pack['packMeta']['id'] . '|' . $this->userId), 0, 60);
        $other = new PDO(
            sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', self::$config['host'], self::$config['port'], self::$config['database']),
            self::$config['username'],
            self::$config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $other->query("SELECT GET_LOCK('{$lock}', 0)")->fetchAll();

        try {
            self::$packs->importPack($pack, $this->userId);
            self::fail('Another import of this pack has the lock');
        } catch (\RuntimeException $e) {
            self::assertSame(409, $e->getCode());
            self::assertStringContainsString('already installing', $e->getMessage());
        } finally {
            $other->query("SELECT RELEASE_LOCK('{$lock}')")->fetchAll();
        }

        self::assertSame(0, $this->installations());
        self::assertFalse(self::$pdo->inTransaction());
        $forms = self::$pdo->prepare('SELECT COUNT(*) FROM forms WHERE user_id = ?');
        $forms->execute([$this->userId]);
        self::assertSame(0, (int) $forms->fetchColumn(), 'nothing was installed');

        $result = self::$packs->importPack($pack, $this->userId);
        self::assertSame(1, $this->installations(), 'and once the first is done it goes ahead');
        self::$forms->deleteForm($result['forms'][0]['id']);
    }

    public function testInitializingAFreshRoleDoesNotBlockANeighbouringImportsFirstGrant(): void
    {
        $other = new PDO(
            sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', self::$config['host'], self::$config['port'], self::$config['database']),
            self::$config['username'], self::$config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $other->exec('SET SESSION innodb_lock_wait_timeout = 2');
        $apps = new AppService(self::$mysql, self::$forms);
        $roles = new AppUserService(self::$mysql);
        $left = $apps->createApp(['name' => 'First install'], $this->userId)['id'];
        $right = $apps->createApp(['name' => 'Second install'], $this->userId)['id'];
        $prefix = 'zz-' . bin2hex(random_bytes(10));
        $first = $prefix . 'a';
        $second = $prefix . 'b';
        $insert = 'INSERT INTO app_roles(id, app_id, name) VALUES(?, ?, ?)';
        // Both fresh IDs are in the same gap on unique_role_perm. A range
        // DELETE on either empty role prevents the other session inserting.
        self::$pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        self::$pdo->beginTransaction();
        $other->beginTransaction();
        try {
            self::$pdo->prepare($insert)->execute([$first, $left, 'Reporting Viewer']);
            $other->prepare($insert)->execute([$second, $right, 'Reporting Viewer']);
            $roles->initializePackRole($left, $first, $this->userId, [
                ['permission'=>'view_all_responses'], ['permission'=>'connector.example.lookup'],
                ['permission'=>'edit_responses','formId'=>'foreign-form'],
            ]);
            $concurrent = $other->prepare('INSERT INTO app_role_permissions(id, role_id, permission) VALUES(?, ?, ?)');
            $concurrent->execute([$prefix, $second, 'view_all_responses']);
            self::assertSame(1, $concurrent->rowCount());
            $other->rollBack();
            self::assertEqualsCanonicalizing(['view_all_responses','connector.example.lookup'],
                array_column($roles->getRolePermissions($first),'permission'));
            // A second override must replace both grant categories as before.
            $roles->initializePackRole($left, $first, $this->userId, [['permission'=>'view_own_responses']]);
            self::assertSame(['view_own_responses'], array_column($roles->getRolePermissions($first),'permission'));
        } finally {
            if ($other->inTransaction()) $other->rollBack();
            if (self::$pdo->inTransaction()) self::$pdo->rollBack();
            $apps->deleteApp($left);
            $apps->deleteApp($right);
        }
    }

    public function testTheRefusalReachesAClientAsAConflict(): void
    {
        $controller = (new \ReflectionClass(PackController::class))->newInstanceWithoutConstructor();
        $refuse = new \ReflectionMethod(PackController::class, 'importRefusal');

        $installing = $refuse->invoke($controller, new SlimResponse(), new \RuntimeException('This pack is already installing.', 409));
        self::assertSame(409, $installing->getStatusCode());

        $other = $refuse->invoke($controller, new SlimResponse(), new \RuntimeException('This pack is already installed'));
        self::assertSame(400, $other->getStatusCode(), 'every other refusal stays as it was');
    }

    public function testAPackCannotShipAFormWithPublicRecordsOn(): void
    {
        $result = self::$packs->importPack($this->pack([
            'customScreen' => ['enabled' => true, 'html' => '<p>Hi</p>', 'publicRecords' => true, 'publicRecordFields' => ['email']],
        ]), $this->userId);

        $screen = self::$forms->getForm($result['forms'][0]['id'])['customScreen'];
        self::assertSame('<p>Hi</p>', $screen['html'], 'the rest of the screen arrives');
        self::assertArrayNotHasKey('publicRecords', $screen);
        self::assertArrayNotHasKey('publicRecordFields', $screen);
        self::$forms->deleteForm($result['forms'][0]['id']);
    }

    public function testRollbackAtEachCrossStoreBoundaryAndRetry(): void
    {
        $directory = sys_get_temp_dir() . '/fl-boundary-' . bin2hex(random_bytes(8));
        $forms = new FormService(self::$mysql, new SQLiteConnection("$directory/forms"));
        $apps = new AppService(self::$mysql, $forms);
        $native = new NativeAppService("$directory/native");
        $service = new class(self::$mysql, $forms, $apps, new AppUserService(self::$mysql), native: $native) extends PackService {
            public string $fail = '';
            protected function installCheckpoint(string $step): void {
                if ($step === $this->fail) throw new \RuntimeException('fault:' . $step);
            }
        };
        $pack = (new SoftnPackCatalog())->buildInstallablePack('property-maintenance-softn');
        // Exercise the native shared-file branch too. A normal reports app is forms only.
        $pack['apps'][1]['nativeProject'] = $pack['apps'][0]['nativeProject'];
        foreach (['form', 'app', 'binding', 'shared-file', 'settings', 'installation'] as $step) {
            $service->fail = $step;
            try {
                $service->importPack($pack, $this->userId);
                self::fail("Expected failure at $step");
            } catch (\RuntimeException $failure) {
                self::assertSame("fault:$step", $failure->getMessage());
            }
            self::assertSame(0, $this->installations());
            self::assertSame([], $apps->getAllApps($this->userId));
            self::assertSame([], glob("$directory/forms/*.sqlite*"), $step);
            self::assertSame([], glob("$directory/native/*"), $step);
            self::assertSame([], glob("$directory/forms/.pack-*"), $step);
        }
        $service->fail = '';
        $result = $service->importPack($pack, $this->userId);
        self::assertSame(1, $this->installations());
        self::assertSame($result['apps'][0]['id'], $native->databaseAppId($result['apps'][1]['id']));
        $service->uninstallPack($result['installationId'], $this->userId);
    }

    public function testProcessLossBeforeAndAfterCommitRecoversWithoutRemovingOwnerRecords(): void
    {
        $directory = sys_get_temp_dir() . '/fl-restart-' . bin2hex(random_bytes(8));
        $sqlite = new SQLiteConnection("$directory/forms");
        $forms = new FormService(self::$mysql, $sqlite);
        $apps = new AppService(self::$mysql, $forms);
        $native = new NativeAppService("$directory/native");
        $service = new PackService(self::$mysql, $forms, $apps, new AppUserService(self::$mysql), native: $native);
        $pack = (new SoftnPackCatalog())->buildInstallablePack('property-maintenance-softn');
        // Exit in a fresh PHP process, with no catch/finally and a different PDO connection.
        $worker = <<<'PHP'
require "vendor/autoload.php";
[$config, $user, $dir, $step] = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
$db = new FormLogic\Database\MySQLConnection($config);
$forms = new FormLogic\Services\FormService($db, new FormLogic\Database\SQLiteConnection("$dir/forms"));
$service = new class($db, $forms, new FormLogic\Services\AppService($db,$forms), new FormLogic\Services\AppUserService($db), native: new FormLogic\Services\NativeAppService("$dir/native")) extends FormLogic\Services\PackService {
    protected function installCheckpoint(string $phase): void {
        if ($phase === $GLOBALS['step']) exit(75);
    }
};
$service->importPack((new FormLogic\Services\SoftnPackCatalog())->buildInstallablePack('property-maintenance-softn'), $user);
PHP;
        foreach (['installation', 'committed'] as $step) {
            $child = proc_open([PHP_BINARY, '-r', $worker], [['pipe','r'], ['pipe','w'], ['redirect',1]], $pipes, dirname(__DIR__, 2));
            self::assertIsResource($child);
            fwrite($pipes[0], json_encode([self::$config, $this->userId, $directory, $step], JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
            $log = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            self::assertSame(75, proc_close($child), $log);
            self::assertCount(1, glob("$directory/forms/.pack-*.json"));
            if ($step === 'installation') {
                self::assertSame(0, $this->installations());
                $service->importPack($pack, $this->userId);
            } else {
                $kept = $service->getInstalledPacks($this->userId)[0];
                $owner = $sqlite->getFormDatabase($kept['formIds'][0], true);
                $owner->exec("CREATE TABLE user_created(id TEXT PRIMARY KEY); INSERT INTO user_created VALUES('0004')");
                try {
                    $service->importPack($pack, $this->userId);
                    self::fail('A lost acknowledgement must not create another copy.');
                } catch (\RuntimeException $refusal) {
                    self::assertStringContainsString('already installed', $refusal->getMessage());
                }
                self::assertSame('0004', $owner->query('SELECT id FROM user_created')->fetchColumn());
                $owner = null;
            }
            self::assertSame(1, $this->installations());
            self::assertSame([], glob("$directory/forms/.pack-*"));
            self::assertCount(count($pack['forms']), glob("$directory/forms/*.sqlite"));
            self::assertCount(1, glob("$directory/native/*"));
            $after = $service->getInstalledPacks($this->userId)[0];
            $service->uninstallPack($after['id'], $this->userId);
        }
    }

    public function testRealMineAndQuarryReportCompatibilityWhenProjectsAvailable(): void
    {
        $source = getenv('FORMLOGIC_TEST_PILOT_PACKS');
        if (!$source) self::markTestSkipped('Set FORMLOGIC_TEST_PILOT_PACKS to trusted local FL-111 and FL-112 sources.');
        $directory = sys_get_temp_dir() . '/fl-mine-' . bin2hex(random_bytes(8));
        $forms = new FormService(self::$mysql, new SQLiteConnection("$directory/forms"));
        $apps = new AppService(self::$mysql, $forms);
        $native = new NativeAppService("$directory/native");
        $service = new PackService(self::$mysql, $forms, $apps, new AppUserService(self::$mysql), native: $native);
        foreach (['FL-111', 'FL-112'] as $code) {
            $pack = "$source/$code/pack";
            $meta = json_decode(file_get_contents("$pack/pack.json"), true, 128, JSON_THROW_ON_ERROR);
            $slug = $meta['slug'];
            self::assertMatchesRegularExpression('/^fl-11[12]-[a-z0-9-]+$/D', $slug);
            self::assertTrue(mkdir("$directory/catalog/$slug", 0700, true));
            foreach (['pack.json', 'install.json', "$slug.softn"] as $name) {
                self::assertTrue(copy("$pack/$name", "$directory/catalog/$slug/$name"));
            }
        }
        $catalog = new SoftnPackCatalog("$directory/catalog");
        $slugs = array_keys($catalog->loadMeta());
        self::assertCount(2, $slugs);
        $owner = $this->userId;
        $installed = [];
        try {
            foreach ($slugs as $slug) {
                $result = $installed[] = $service->importPack($catalog->buildInstallablePack($slug, 'softn_only'), $owner, approvedConnectorGrants: []);
                $id = $result['apps'][0]['id'];
                $identity = ['appId'=>$id,'roleId'=>'owner','userId'=>$owner];
                $res = $native->containerRequest($id, ['method'=>'GET','path'=>'/api/bootstrap','query'=>'','headers'=>[],'bodyBase64'=>''],
                    $identity + ['authenticated'=>true,'userRole'=>'owner','formlogic'=>$identity], 1);
                self::assertSame(200, $res['status']);
            }
            $quarry = $slugs[1];
            $valid = $installed[1]['apps'][0]['id'];
            $wrong = $installed[0]['apps'][0]['id'];
            $api = new \FormLogic\Controllers\MarketplaceController(
                new \FormLogic\Services\PackCatalogService(self::$mysql), $apps, $native,
                $this->createMock(\FormLogic\Services\MarketplaceSandboxService::class),
                $this->createMock(\FormLogic\Services\MarketplaceCommerceService::class),
                $this->createMock(\FormLogic\Services\MemberPluginService::class),
                packs: $service, softnCatalog: $catalog
            );
            $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET','/')->withAttribute('userId', $owner);
            $list = $api->installOptions($request, new SlimResponse(), ['slug'=>$quarry]);
            $choices = array_column(json_decode((string)$list->getBody(), true)['targets'], 'reason', 'id');
            self::assertCount(2, $choices);
            self::assertNull($choices[$valid]);
            self::assertStringContainsString('different', $choices[$wrong]);
            $version = $native->withDatabase($valid, fn(PDO $db) => (int)$db->query('PRAGMA user_version')->fetchColumn());
            foreach (['wrong', 'stale', 'archived', 'unowned'] as $case) {
                $id = $case === 'wrong' ? $wrong : $valid;
                if ($case === 'stale') $native->withDatabase($valid, fn(PDO $db) => $db->exec('PRAGMA user_version=0'));
                if ($case === 'archived') self::$pdo->prepare("UPDATE apps SET status='archived' WHERE id=?")->execute([$valid]);
                try {
                    $service->importPack($catalog->buildInstallablePack($quarry, 'link_forms', $id),
                        $case === 'unowned' ? 'other' : $owner, approvedConnectorGrants: [], linkFormsTargetId:$id);
                    self::fail("Rejected case unexpectedly installed: $case");
                } catch (\InvalidArgumentException $e) {
                    self::assertNotEmpty($e->getMessage());
                    self::assertSame(2, $this->installations());
                    self::assertSame([], glob("$directory/forms/*.sqlite*"));
                    self::assertCount(2, $apps->getAllApps($owner));
                }
                if ($case === 'stale') $native->withDatabase($valid, fn(PDO $db) => $db->exec('PRAGMA user_version=' . $version));
                if ($case === 'archived') self::$pdo->prepare("UPDATE apps SET status='draft' WHERE id=?")->execute([$valid]);
            }
            $native->withDatabase($valid, fn(PDO $db) => $db->exec('ALTER TABLE products ADD COLUMN owner_extra TEXT'));
            $linked = $installed[] = $service->importPack($catalog->buildInstallablePack($quarry, 'link_forms', $valid),
                $owner, approvedConnectorGrants: [], linkFormsTargetId:$valid);
            self::assertSame($valid, $apps->getApp($linked['apps'][0]['id'])['settings']['linkedSoftnAppId']);
            self::assertNotEmpty($linked['forms']);
        } finally {
            foreach (array_reverse($installed) as $item) $service->uninstallPack($item['installationId'], $owner);
        }
    }

    public function testOnlyTheOwnersSelectedDatabaseSurvivesALinkFormsInstall(): void
    {
        $apps = new AppService(self::$mysql, self::$forms);
        $target = $apps->createApp(['name' => 'Owned database'], $this->userId)['id'];
        $native = new NativeAppService(sys_get_temp_dir() . '/fl-pack-db-' . bin2hex(random_bytes(6)));
        $packs = new PackService(self::$mysql, self::$forms, $apps, new AppUserService(self::$mysql), native: $native);
        try {
            $native->initFormAppDatabase($target);
            $catalog = new SoftnPackCatalog();
            $reports = $catalog->buildInstallablePack('property-maintenance-softn', 'link_forms', $target);
            try {
                $packs->importPack($reports, $this->userId, linkFormsTargetId: $target);
                self::fail('A Form App database is not the matching SoftN family');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('different SoftN app', $e->getMessage());
            }
            $native->remove($target);
            $project = $catalog->buildInstallablePack('property-maintenance-softn', 'softn_only')['apps'][0]['nativeProject'];
            $native->install($target, $project, 0);
            $manifest = $native->installedManifest($target);
            $seed = $project['files'][$manifest['databases'][0]['seedSql']];
            $store = new PDO('sqlite:' . $native->initFormAppDatabase($target));
            $store->exec($seed);
            $store->exec("CREATE TABLE owner_notes(id TEXT PRIMARY KEY); INSERT INTO owner_notes VALUES('keep')");
            $store = null;
            foreach ([null, $target] as $selected) {
                $pack = $catalog->buildInstallablePack('property-maintenance-softn', 'link_forms', $target);
                $result = $packs->importPack($pack, $this->userId, approvedConnectorGrants: [], linkFormsTargetId: $selected);
                try {
                    $settings = $apps->getApp($result['apps'][0]['id'])['settings'];
                    self::assertSame($selected, $settings['sharedDatabaseAppId'] ?? null);
                    self::assertSame($selected, $settings['linkedSoftnAppId'] ?? null);
                    self::assertNotEmpty($result['forms']);
                    foreach ($result['forms'] as $form) {
                        $binding = self::$forms->getForm($form['id'])['settings']['nativeTableBinding'] ?? null;
                        self::assertSame($selected, $binding['appId'] ?? null);
                    }
                } finally {
                    $packs->uninstallPack($result['installationId'], $this->userId);
                }
                self::assertTrue($native->hasManagedDatabase($target));
            }

            try {
                $packs->importPack($pack, 'different-user', approvedConnectorGrants: [], linkFormsTargetId: $target);
                self::fail('Cannot link another owner’s database');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('database you own', $e->getMessage());
            }
            self::assertFalse(self::$pdo->inTransaction());
            self::assertSame('keep', $native->withDatabase($target, fn(PDO $db) => $db->query('SELECT id FROM owner_notes')->fetchColumn()));
        } finally {
            $native->remove($target);
            $apps->deleteApp($target);
        }
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function import(array $pack): array
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/packs/import')
            ->withAttribute('userId', $this->userId)->withParsedBody(['pack' => $pack, 'approvedConnectorGrants' => []]);
        $response = (new PackController(self::$packs))->import($request, new SlimResponse());
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    public function testAWrongTypeIsRefusedByNameBeforeAnythingIsMade(): void
    {
        $long = str_repeat('x', 400);
        $whole = ['apps' => [['packAppId' => 'a1', 'name' => 'A1', 'forms' => [['packFormId' => 'f1']], 'roles' => [['name' => 'Crew', 'permissions' => []]]]]] + $this->pack();
        $cases = [];
        foreach ([7, ['x'], true, $long] as $bad) {
            $cases[] = ['packMeta.id', ['packMeta', 'id'], $bad];
            $cases[] = ['packMeta.name', ['packMeta', 'name'], $bad];
            $cases[] = ['name', ['apps', 0, 'name'], $bad];
            $cases[] = ['displayName', ['apps', 0, 'forms', 0, 'displayName'], $bad];
            $cases[] = ['roles[0].name', ['apps', 0, 'roles', 0, 'name'], $bad];
        }
        foreach ([['x'], $long] as $bad) {
            $cases[] = ['packMeta.version', ['packMeta', 'version'], $bad];
            $cases[] = ['title', ['forms', 0, 'title'], $bad];
        }
        foreach (['x', 7, true] as $bad) {
            $cases[] = ['fields', ['forms', 0, 'fields'], $bad];
            $cases[] = ['fields[0]', ['forms', 0, 'fields', 0], $bad];
            foreach (['settings', 'theme', 'customScreen'] as $key) $cases[] = [$key, ['forms', 0, $key], $bad];
            foreach (['theme', 'customScreen', 'nativeProject'] as $key) $cases[] = [$key, ['apps', 0, $key], $bad];
            foreach (['forms', 'roles'] as $key) $cases[] = [$key, ['apps', 0, $key], $bad];
            $cases[] = ['permissions[0]', ['apps', 0, 'roles', 0, 'permissions', 0], $bad];
        }
        $cases[] = ['fields[0].id', ['forms', 0, 'fields', 0, 'id'], 7];
        $cases[] = ['count', ['forms', 0, 'fields', 0, 'id'], 'count'];
        $cases[] = ['packFormId', ['forms', 0, 'packFormId'], ['x']];
        $cases[] = ['packAppId', ['apps', 0, 'packAppId'], ['x']];
        $cases[] = ['apps', ['apps'], 'x'];
        $cases[] = ['built-in', ['apps', 0, 'roles', 0, 'name'], 'admin'];
        $cases[] = ["named 'crew'", ['apps', 0, 'roles', 1], ['name' => 'crew']];

        foreach ($cases as [$named, $path, $bad]) {
            $pack = $whole;
            $at = &$pack;
            foreach ($path as $key) $at = &$at[$key];
            $at = $bad;
            unset($at);
            [$status, $answer] = $this->import($pack);
            self::assertSame(400, $status, implode('.', $path) . ' ' . json_encode($bad) . ' ' . json_encode($answer));
            self::assertStringContainsString($named, $answer['message']);
        }
        self::assertSame(0, $this->installations());
        $forms = self::$pdo->prepare('SELECT COUNT(*) FROM forms WHERE user_id = ?');
        $forms->execute([$this->userId]);
        self::assertSame(0, (int) $forms->fetchColumn());
    }

    public function testWhatAnImportAlwaysTookIsStillTaken(): void
    {
        $pack = $this->pack(['description' => null, 'settings' => null, 'theme' => null, 'icon' => null, 'customScreen' => null]);
        unset($pack['packMeta']['id']);
        // No id, a name longer than the column the id goes in, and a number for a version.
        $pack['packMeta'] = ['name' => str_repeat('n', 200), 'version' => 2, 'description' => null];
        [$status, $answer] = $this->import($pack);
        self::assertSame(201, $status, json_encode($answer));
        [$status, $answer] = $this->import($pack);
        self::assertSame(409, $status, json_encode($answer));
    }

    public function testEveryBundledPackInstalls(): void
    {
        $root = dirname(__DIR__, 2) . '/resources';
        $folders = (new FolderPackCatalog())->load();
        self::assertSame([], $folders['errors']);
        $packs = array_column($folders['entries'], 'pack', 'id');
        foreach ([...glob("$root/marketplace-packs/*.json"), ...glob("$root/sample-apps/*.json")] as $file) {
            $data = json_decode((string) file_get_contents($file), true);
            $packs[basename($file)] = $data['pack'] ?? $data;
        }
        $softn = new SoftnPackCatalog();
        foreach (array_keys($softn->loadMeta($folders['reserved'])) as $slug) $packs[$slug] = $softn->buildInstallablePack($slug, 'bundle');
        self::assertGreaterThan(60, count($packs));
        foreach ($packs as $name => $pack) {
            try {
                PackService::validateForInstall($pack);
            } catch (\Throwable $e) {
                self::fail("$name: " . $e->getMessage());
            }
        }
    }

    /** @return array{0: PackService, 1: AppService, 2: NativeAppService} */
    private function withStorage(): array
    {
        $native = new NativeAppService(sys_get_temp_dir() . '/fl-pack-db-' . bin2hex(random_bytes(6)));
        $apps = new AppService(self::$mysql, self::$forms);
        $apps->useTableRecords(self::$forms->tableRecords($native));
        return [new PackService(self::$mysql, self::$forms, $apps, new AppUserService(self::$mysql), native: $native), $apps, $native];
    }

    public function testAnUninstallIsRefusedWhileAnotherAppKeepsItsRecordsInAnAppOfThePack(): void
    {
        [$packs, $apps, $native] = $this->withStorage();
        $softn = (new SoftnPackCatalog())->buildInstallablePack('property-maintenance-softn', 'softn_only');
        $installed = $packs->importPack($softn, $this->userId, approvedConnectorGrants: []);
        $host = $installed['apps'][0]['id'];
        $mine = $apps->createApp(['name' => 'My reports', 'settings' => ['sharedDatabaseAppId' => $host]], $this->userId)['id'];
        $controller = new PackController($packs);
        $request = (new ServerRequestFactory())->createServerRequest('DELETE', '/api/packs/x')->withAttribute('userId', $this->userId);
        $uninstall = fn () => $controller->uninstall($request, new SlimResponse(), ['installationId' => $installed['installationId']]);

        $refused = $uninstall();
        self::assertSame(409, $refused->getStatusCode(), (string) $refused->getBody());
        self::assertStringContainsString('My reports', json_decode((string) $refused->getBody(), true)['message']);
        self::assertNotNull($apps->getApp($host));
        self::assertTrue($native->hasManagedDatabase($host));
        self::assertSame(1, $this->installations());

        $apps->deleteApp($mine);
        self::assertSame(200, $uninstall()->getStatusCode());
        self::assertNull($apps->getApp($host));
    }

    public function testAPacksOwnAppsThatShareADatabaseGoTogether(): void
    {
        [$packs, $apps] = $this->withStorage();
        $bundle = (new SoftnPackCatalog())->buildInstallablePack('property-maintenance-softn', 'bundle');
        $installed = $packs->importPack($bundle, $this->userId, approvedConnectorGrants: []);
        self::assertCount(2, $installed['apps']);
        self::assertNotEmpty(array_filter($installed['apps'], fn (array $app) => isset($apps->getApp($app['id'])['settings']['sharedDatabaseAppId'])));

        $result = $packs->uninstallPack($installed['installationId'], $this->userId);
        self::assertSame(2, $result['appsDeleted']);
        self::assertSame(count($installed['forms']), $result['formsDeleted']);
        self::assertSame(0, $this->installations());
    }

    public function testAFormAnotherAppUsesOutlivesThePack(): void
    {
        $apps = new AppService(self::$mysql, self::$forms);
        $pack = $this->pack();
        $pack['forms'][] = ['packFormId' => 'f2', 'title' => 'F2', 'fields' => []];
        $pack['apps'] = [['packAppId' => 'a1', 'name' => 'A1', 'forms' => [['packFormId' => 'f1'], ['packFormId' => 'f2']]]];
        $installed = self::$packs->importPack($pack, $this->userId);
        $mine = $apps->createApp(['name' => 'Mine'], $this->userId)['id'];
        [$shared, $alone] = array_column($installed['forms'], 'id');
        $apps->addFormToApp($mine, $shared);

        $result = self::$packs->uninstallPack($installed['installationId'], $this->userId);

        self::assertSame([1, 1, 1], [$result['appsDeleted'], $result['formsDeleted'], $result['formsKept']]);
        self::assertNotNull(self::$forms->getForm($shared));
        self::assertNull(self::$forms->getForm($alone));
        $apps->deleteApp($mine);
        self::$forms->deleteForm($shared);
    }

    public function testUninstallingAnAdoptedPackKeepsWhatWasThereBefore(): void
    {
        $apps = new AppService(self::$mysql, self::$forms);
        $pack = $this->pack();
        $pack['apps'] = [['packAppId' => 'a1', 'name' => 'A1', 'forms' => []]];
        $form = self::$forms->createForm(['title' => 'F1', 'userId' => $this->userId, 'fields' => []])['id'];
        $app = $apps->createApp(['name' => 'A1'], $this->userId)['id'];

        $adopted = self::$packs->adoptExistingPack($pack, $this->userId);
        self::assertTrue(self::$packs->getInstalledPacks($this->userId)[0]['adopted']);
        $result = self::$packs->uninstallPack($adopted['installationId'], $this->userId);

        self::assertSame([0, 0, 1], [$result['formsDeleted'], $result['appsDeleted'], $result['formsKept']]);
        self::assertNotNull(self::$forms->getForm($form));
        self::assertNotNull($apps->getApp($app));
        self::assertSame(0, $this->installations());

        // One adopted before that was recorded: its form is older than its installation.
        $adopted = self::$packs->adoptExistingPack($pack, $this->userId);
        $imported = self::$packs->importPack($this->pack(), $this->userId);
        self::$pdo->exec('ALTER TABLE pack_installations DROP COLUMN adopted');
        self::$pdo->prepare("UPDATE forms SET created_at = created_at - INTERVAL 3 DAY WHERE id = ?")->execute([$form]);
        self::$mysql->runMigrations();
        self::assertEquals([$adopted['installationId'] => true, $imported['installationId'] => false],
            array_intersect_key(array_column(self::$packs->getInstalledPacks($this->userId), 'adopted', 'id'), [$adopted['installationId'] => 1, $imported['installationId'] => 1]));
        self::$packs->uninstallPack($imported['installationId'], $this->userId);
        $apps->deleteApp($app);
        self::$forms->deleteForm($form);
    }

    public function testAPackWhoseAppWasDeletedInstallsAgain(): void
    {
        [$packs, $apps, $native] = $this->withStorage();
        $pack = (new SoftnPackCatalog())->buildInstallablePack('property-maintenance-softn', 'softn_only');
        $first = $packs->importPack($pack, $this->userId, approvedConnectorGrants: []);
        $app = $first['apps'][0]['id'];
        try {
            $packs->importPack($pack, $this->userId, approvedConnectorGrants: []);
            self::fail('It is installed');
        } catch (\RuntimeException $e) {
            self::assertSame(409, $e->getCode());
        }

        // In the recycle bin its storage stays, and so does its record: it can come back.
        $apps->deleteApp($app);
        $second = $packs->importPack($pack, $this->userId, approvedConnectorGrants: []);
        self::assertSame(2, $this->installations());

        $native->remove($app);
        $apps->deleteApp($second['apps'][0]['id']);
        $native->remove($second['apps'][0]['id']);
        $third = $packs->importPack($pack, $this->userId, approvedConnectorGrants: []);
        self::assertSame(1, $this->installations(), 'nothing is left of the others');
        $packs->uninstallPack($third['installationId'], $this->userId);
    }
}
