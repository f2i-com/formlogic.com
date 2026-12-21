<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Database\{MySQLConnection, SQLiteConnection};
use FormLogic\Services\{AppService, AppUserService, FileStorageService, FormService, HostedAppService, NativeAppService,
    PackService, PlanService, SandboxRunner, SoftnPackCatalog};
use FormLogic\Services\Suites\{SuiteCatalogue, SuiteFailure, SuiteImporter, SuitePackage};
use FormLogic\Tests\Suites\SuitePackFixture;
use PDO;
use PHPUnit\Framework\TestCase;

/** Isolated MySQL 8.4, real SoftN archives, no HTTP calls or developer database. */
final class SuiteImporterTest extends TestCase
{
    private PDO $db;
    private MySQLConnection $mysql;
    private NativeAppService $native;
    private AppService $apps;
    private InterruptibleSuitePacks $packs;
    private PlanService $plans;
    private FileStorageService $files;
    private SuiteImporter $importer;
    private string $actor;
    private string $business;
    private string $source;
    private array $previous = [];

    protected function setUp(): void
    {
        $root = getenv('WORKSPACE_TEST_ROOT');
        if (!$root) self::markTestSkipped('Use scripts/test-workspace.py with the reviewed catalogue stage.');
        $db = getenv('DB_DATABASE');
        self::assertMatchesRegularExpression('/^fl_test_[a-f0-9]{16}$/D', $db);
        self::assertNotSame(3306, (int)getenv('DB_PORT'));
        $this->mysql = new MySQLConnection(['host'=>'127.0.0.1', 'port'=>(int)getenv('DB_PORT'), 'database'=>$db,
            'username'=>'root', 'password'=>getenv('DB_PASSWORD'), 'charset'=>'utf8mb4', 'collation'=>'utf8mb4_unicode_ci']);
        $this->db = $this->mysql->getConnection();
        self::assertDirectoryExists("$root/data");
        self::assertSame(realpath("$root/data"), realpath($this->db->query('SELECT @@datadir')->fetchColumn()));
        $this->mysql->ensureSchemaCurrent();
        $this->source = (string)getenv('WORKSPACE_TEST_PACKS');
        $this->actor = 'owner-' . bin2hex(random_bytes(8));
        $this->business = 'business-' . bin2hex(random_bytes(8));
        $this->db->prepare("INSERT INTO users(id,email,password_hash,name,cloud_until)
            VALUES(?,?,'x','Test owner',DATE_ADD(NOW(),INTERVAL 1 DAY))")->execute([$this->actor, $this->actor.'@example.test']);
        $this->db->prepare("INSERT INTO workspace_businesses VALUES(?,?,'Test mine',?)")
            ->execute([$this->business, $this->actor, time()]);
        $tmp = "$root/" . bin2hex(random_bytes(6));
        mkdir($tmp, 0700);
        $this->files = new FileStorageService(['storagePath'=>"$tmp/uploads"]);
        $forms = new FormService($this->mysql, new SQLiteConnection("$tmp/forms"), null, $this->files);
        $this->apps = new AppService($this->mysql, $forms);
        $this->native = new NativeAppService("$tmp/native");
        $this->plans = new PlanService($this->mysql, $this->files, []);
        $this->packs = new InterruptibleSuitePacks($this->mysql, $forms, $this->apps, new AppUserService($this->mysql),
            new HostedAppService(new SandboxRunner(), "$tmp/hosted"), $this->native);
        foreach (['SUITES_INSTALL','PUBLISHED_SOFTN_PACKS_DIR','PUBLISHED_SOFTN_PACKS_REVISION'] as $key) {
            $this->previous[$key] = $_ENV[$key] ?? null;
        }
        $_ENV['SUITES_INSTALL'] = '1';
        $this->importer = SuitePackFixture::importer($this->mysql, $this->packs, $this->plans, $this->native);
    }

    protected function tearDown(): void
    {
        foreach ($this->previous as $key=>$value) {
            if ($value === null) unset($_ENV[$key]); else $_ENV[$key] = $value;
        }
    }

    private function slugs(string $id): array
    {
        return [$id=>SuiteCatalogue::release()['apps'][$id]['slug']];
    }

    private function denied(string $reason, callable $action): void
    {
        try {
            $action();
            self::fail("Expected $reason");
        } catch (SuiteFailure $e) {
            self::assertSame($reason, $e->getMessage());
        }
    }

    private function countRows(string $table): int
    {
        $field = $table === 'apps' ? 'owner_id' : ($table === 'suite_import_receipts' ? 'actor' : 'user_id');
        $s = $this->db->prepare("SELECT COUNT(*) FROM $table WHERE $field=?");
        $s->execute([$this->actor]);
        return (int)$s->fetchColumn();
    }

    /** Optional distributed qualification. Every shard runs on a separate disposable server. */
    public function testCatalogueInstallationShard(): void
    {
        $shard = getenv('FORMLOGIC_SUITE_IMPORT_SHARD');
        $slugs = array_map(static fn($app) => $app['slug'], SuiteCatalogue::release()['apps']);
        ksort($slugs, SORT_STRING);
        $pins = SuitePackage::pins();
        self::assertCount(281, $pins);
        self::assertSame([], array_diff($slugs, array_keys($pins)));
        if (!$shard) {
            $plan = $this->importer->preflight($this->actor, null, 'North', $slugs);
            self::assertSame([], $plan['blockers']);
            self::assertSame(['create'], array_unique(array_column($plan['apps'], 'action')));
            self::assertSame(0, $this->countRows('apps'));
            return;
        }
        self::assertMatchesRegularExpression('/^[1-8]$/D', $shard);
        $slugs = array_chunk($slugs, 36, true)[(int)$shard - 1];
        $plan = $this->importer->preflight($this->actor, $this->business, 'North', $slugs);
        self::assertSame([], $plan['blockers']);
        $failed = [];
        foreach ($plan['apps'] as $id=>$app) {
            try {
                $token = bin2hex(random_bytes(32));
                $import = fn() => $this->importer->install($this->actor, $this->business, 'North', $app, $token);
                $one = $import();
                self::assertTrue($one['created']);
                self::assertSame($one, $import());
                self::assertNotNull($this->native->project($one['appId']));
                fwrite(STDOUT, "verified $id " . $one['version'] . "\n");
            } catch (SuiteFailure $e) {
                $failed[$id] = $e->getMessage();
            }
        }
        self::assertSame([], $failed);
        self::assertSame(count($slugs), $this->countRows('apps'));
        self::assertSame(count($slugs), $this->countRows('pack_installations'));
        self::assertSame(count($slugs), $this->countRows('suite_import_receipts'));
        self::assertSame(0, $this->countRows('forms'));
    }

    public function testPrivateVariantsNeverSubstitutePublicListings(): void
    {
        if (!getenv('FORMLOGIC_SUITE_REBUILD')) self::markTestSkipped('Supply the reviewed private test paths.');
        $testing = SuitePackFixture::importer($this->mysql, $this->packs, $this->plans, $this->native, true);
        $slugs = ['FL-113'=>'fl-113-mining-component-rebuilds', 'FL-001'=>'fl-001-equipment-hire'];
        $plan = $testing->preflight($this->actor, $this->business, 'North', $slugs);
        self::assertSame([], $plan['blockers']);
        self::assertSame('1.0.2', $plan['apps']['FL-113']['version']);
        self::assertSame('1.1.1', $plan['apps']['FL-001']['version']);
        foreach ($plan['apps'] as $app) {
            $token = bin2hex(random_bytes(32));
            $this->denied('import_plan_changed', fn()=> $this->importer->install($this->actor, $this->business, 'North', $app, $token));
            $result = $testing->install($this->actor, $this->business, 'North', $app, $token);
            self::assertSame($app['version'], $result['version']);
            self::assertSame($result, $testing->install($this->actor, $this->business, 'North', $app, $token));
            $this->denied('import_requires_reconciliation',
                fn()=> $this->importer->install($this->actor, $this->business, 'North', $app, $token));
        }
        self::assertSame(2, $this->countRows('apps'));
    }

    public function testManualReuseRequiresExplicitChoiceAndPreservesOwnerChanges(): void
    {
        $slugs = $this->slugs('FL-243');
        $slug = $slugs['FL-243'];
        $manual = (new SoftnPackCatalog())->openInstall($slug, 'softn_only', null, ['name'=>'Depot register']);
        $result = $this->packs->importPack($manual, $this->actor, approvedConnectorGrants: []);
        $appId = $result['apps'][0]['id'];
        $theme = ['primaryColor'=>'#014F70'];
        $this->apps->updateApp($appId, ['theme'=>$theme]);
        $choose = fn($bindings = []) => $this->importer->preflight($this->actor, $this->business, 'North', $slugs, $bindings)['apps']['FL-243'];
        self::assertSame('choose_instance', $choose()['reason']);
        self::assertSame('binding_unavailable', $choose(['FL-243'=>'missing'])['reason']);
        $existing = $choose(['FL-243'=>$result['installationId']]);
        self::assertSame('reuse', $existing['action']);
        self::assertSame($appId, $existing['appId']);
        $reused = $this->importer->install($this->actor, $this->business, 'North', $existing, bin2hex(random_bytes(32)));
        self::assertFalse($reused['created']);
        self::assertSame($theme, $this->apps->getApp($appId)['theme']);
        self::assertSame('Depot register', $this->apps->getApp($appId)['name']);
        self::assertSame(1, $this->countRows('apps'));
        self::assertSame(0, $this->countRows('suite_import_receipts'));
        $extra = $choose(['FL-243'=>'new']);
        self::assertSame('create', $extra['action']);
        $new = $this->importer->install($this->actor, $this->business, 'North', $extra, bin2hex(random_bytes(32)));
        self::assertNotSame($appId, $new['appId']);
        self::assertSame(2, $this->countRows('apps'));
        self::assertSame('choose_instance', $choose()['reason']);
        self::assertCount(2, $choose()['candidates']);
        $this->db->prepare('UPDATE pack_installations SET pack_version=? WHERE id=?')->execute(['9.9.9', $result['installationId']]);
        self::assertSame('incompatible_instance', $choose(['FL-243'=>$appId])['reason']);
        $this->denied('import_plan_changed', fn()=> $this->importer->install($this->actor, $this->business, 'North',
            $existing, bin2hex(random_bytes(32))));
    }

    public function testPlanLimitsRoleAndPriceAreRecheckedBeforeImport(): void
    {
        $slugs = $this->slugs('FL-111');
        $slug = $slugs['FL-111'];
        $dir = getenv('WORKSPACE_TEST_ROOT') . '/drift-' . bin2hex(random_bytes(4));
        mkdir("$dir/$slug", 0700, true);
        foreach (['pack.json','install.json',"$slug.softn"] as $file) {
            self::assertTrue(copy("$this->source/FL-111/pack/$file", "$dir/$slug/$file"));
        }
        $plans = new PlanService($this->mysql, $this->files, ['planEnforced'=>true, 'maxStorageBytes'=>1]);
        $catalog = new SoftnPackCatalog($dir);
        $guard = new SuiteImporter($this->mysql, $this->packs, $catalog, $plans, $this->native);
        $plan = $guard->preflight($this->actor, $this->business, 'North', $slugs);
        self::assertSame(['storage_limit'], array_column($plan['blockers'], 'reason'));
        $full = $this->importer->preflight($this->actor, $this->business, 'North', $slugs);
        $app = $full['apps']['FL-111'];
        $run = fn()=>$guard->install($this->actor, $this->business, 'North', $app, bin2hex(random_bytes(32)));
        $this->denied('import_plan_changed', $run);
        $this->db->prepare('UPDATE users SET cloud_until=NULL WHERE id=?')->execute([$this->actor]);
        $this->denied('cloud_access_required', $run);
        $this->db->prepare('UPDATE users SET cloud_until=DATE_ADD(NOW(),INTERVAL 1 DAY) WHERE id=?')->execute([$this->actor]);
        $_ENV['SUITES_INSTALL'] = '0';
        $this->denied('suite_install_paused', $run);
        $_ENV['SUITES_INSTALL'] = '1';
        $this->denied('access_required', fn()=> $guard->preflight($this->actor, 'not-mine', 'North', $slugs));
        $this->denied('unknown_suite_app', fn()=> $guard->preflight($this->actor, $this->business, 'North', ['G001'=>$slug]));
        $listing = "$dir/$slug/pack.json";
        $meta = json_decode(file_get_contents($listing), true, 24, JSON_THROW_ON_ERROR);
        $meta['priceCents'] = 250;
        file_put_contents($listing, json_encode($meta, JSON_THROW_ON_ERROR));
        $plan = $guard->preflight($this->actor, $this->business, 'North', $slugs);
        self::assertSame(['paid_dependency'], array_column($plan['blockers'], 'reason'));
        $this->denied('import_plan_changed', $run);
        $meta['priceCents'] = 0;
        $meta['sourceVisibility'] = 'protected';
        file_put_contents($listing, json_encode($meta, JSON_THROW_ON_ERROR));
        $plan = $guard->preflight($this->actor, $this->business, 'North', $slugs);
        self::assertSame(['listing_unavailable'], array_column($plan['blockers'], 'reason'));
        self::assertSame(0, $this->countRows('apps'));
    }

    public function testMiningInterruptionAndRecovery(): void
    {
        $slugs = array_map(static fn($app) => $app['slug'], SuiteCatalogue::select(['S12'])['apps']);
        $plan = $this->importer->preflight($this->actor, $this->business, 'North', $slugs);
        self::assertSame([], $plan['blockers']);
        self::assertCount(5, $plan['apps']);
        self::assertSame('1.0.0', $plan['apps']['FL-113']['version']);
        self::assertSame(0, $this->countRows('apps'));
        self::assertSame(0, $this->countRows('forms'));
        foreach ($plan['apps'] as $id=>$app) {
            $token = bin2hex(random_bytes(32));
            $run = fn() => $this->importer->install($this->actor, $this->business, 'North', $app, $token);
            if ($id === 'FL-111') {
                $this->packs->failAt = 'installation';
                $this->denied('import_retry', $run);
                self::assertSame(0, $this->countRows('suite_import_receipts'));
                self::assertSame(0, $this->countRows('pack_installations'));
                self::assertSame(0, $this->countRows('apps'));
                $this->packs->failAt = 'committed';
            }
            $result = $run();
            self::assertTrue($result['created']);
            self::assertSame($result, $run());
            self::assertNotNull($this->native->project($result['appId']));
            $this->denied('import_receipt_conflict', fn()=> $this->importer->install($this->actor, $this->business, 'South', $app, $token));
            $this->denied('import_receipt_conflict', fn()=> $this->importer->install($this->actor, $this->business, 'North',
                ['version'=>'9.9.9'] + $app, $token));
            $this->db->prepare('INSERT INTO workspace_instances VALUES (?,?,?,?,?,?)')
                ->execute([$result['appId'], $this->business, $result['installationId'], 'North', $this->actor, time()]);
        }
        self::assertSame(5, $this->countRows('apps'));
        self::assertSame(5, $this->countRows('pack_installations'));
        self::assertSame(5, $this->countRows('suite_import_receipts'));
        self::assertSame(0, $this->countRows('forms'));
        $again = $this->importer->preflight($this->actor, $this->business, 'North', $slugs);
        self::assertSame(['reuse'], array_unique(array_column($again['apps'], 'action')));
        $elsewhere = $this->importer->preflight($this->actor, $this->business, 'South', $slugs);
        self::assertSame(['create'], array_unique(array_column($elsewhere['apps'], 'action')));
        self::assertSame([[]], array_values(array_unique(array_column($elsewhere['apps'], 'candidates'), SORT_REGULAR)));
    }
}

final class InterruptibleSuitePacks extends PackService
{
    public string $failAt = '';

    protected function installCheckpoint(string $step): void
    {
        if ($step === $this->failAt) {
            $this->failAt = '';
            throw new \RuntimeException('Simulated worker interruption');
        }
    }
}
