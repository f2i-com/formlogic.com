<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\{AppUserService, FileStorageService, PlanService, SoftnPackCatalog};
use FormLogic\Services\Suites\{SuiteCatalogue, SuiteImporter, SuitePackage, SuiteReport, SuiteRoutes, SuiteStore};
use FormLogic\Services\Workspace\WorkspaceService;
use FormLogic\Tests\Suites\CombinedSuiteBuild;
use PHPUnit\Framework\TestCase;

/** The production installer and report running in an isolated trial checkout. */
final class SuiteCombinedTest extends TestCase
{
    use SpecialistFixture { setUp as private prepare; }

    private array $previous;
    private PlanService $plans;
    private SuiteImporter $importer;

    protected function setUp(): void
    {
        $this->previous = $_ENV;
        if (getenv('FORMLOGIC_SUITE_COMBINED') !== '1' || !getenv('FORMLOGIC_PUBLIC_PROJECTS')) {
            self::markTestSkipped('Requires scripts/suites/stage-candidates.py --verify');
        }
        $this->prepare();
        $this->plans = new PlanService($this->mysql, new FileStorageService(['storagePath'=>"$this->tmp/uploads"]), []);
        $this->importer = CombinedSuiteBuild::importer($this->mysql, $this->pack, $this->plans, $this->native, true);
        self::assertSame(SuiteImporter::class, get_class($this->importer));
        $_ENV['PUBLISHED_SOFTN_PACKS_DIR'] = getenv('WORKSPACE_TEST_PACKS');
        $_ENV['PUBLISHED_SOFTN_PACKS_REVISION'] = $_ENV['LOCAL_SOFTN_PACKS_DIR'] = '';
        $_ENV['SUITES_REVIEW_INBOX'] = $_ENV['SUITES_EXTRA_LOOKUPS'] = $_ENV['SUITES_X002_TRIAL'] = '0';
        foreach (['WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS','SUITES_INSTALL','SUITES_DELIVERY'] as $key) {
            $_ENV[$key] = '1';
        }
        $_ENV['WORKSPACE_CONNECTION_EPOCH'] = bin2hex(random_bytes(16));
    }

    protected function tearDown(): void
    {
        $_ENV = $this->previous;
    }

    public function testInstalledReportChecksCandidatePackagesAndGrantsIndependently(): void
    {
        $store = new SuiteStore($this->mysql, $this->plans);
        $store->release(true);
        $host = new WorkspaceService($this->mysql, $this->native, new AppUserService($this->mysql));
        $routes = new SuiteRoutes($this->mysql, $host, $this->native);
        $report = new SuiteReport($this->mysql, $store, $routes, new SoftnPackCatalog(), $this->native);
        $status = $report->status();
        self::assertSame(281, $status['verifiedPackages']);
        self::assertSame(0, $status['healthErrors']);
        self::assertSame(0, $status['counts']['active']);
        self::assertSame(0, $status['counts']['reviewed']);
        self::assertFalse($status['routes']['X002']['available']);
        foreach ($status['routes'] as $id=>$route) {
            self::assertSame($route['evidence'] === 'eligible', $route['available'], $id.' '.($route['reason'] ?? ''));
        }
        self::assertSame(45, $status['counts']['available']);
        $_ENV['SUITES_X002_TRIAL'] = '1';
        $trial = $report->status();
        self::assertTrue($trial['routes']['X002']['available']);
        self::assertSame(46, $trial['counts']['available']);
        self::assertSame(0, $trial['counts']['active']);
        self::assertSame(0, $trial['counts']['reviewed']);
        foreach (['C001'=>['1.0.0','1.1.2'],'C004'=>['1.0.0','1.1.0'],'C246'=>['1.0.2','1.1.0'],
                  'C415'=>['1.1.0','1.0.2'],'X002'=>['1.2.1','1.0.0']] as $id=>$versions) {
            self::assertFalse(SuiteRoutes::capability($id, ...$versions)['ready'], $id);
        }
    }

    public function testPublicEquipmentRecordsStayInPlaceAndRequireAnExplicitNewCopy(): void
    {
        $slug = SuiteCatalogue::release()['apps']['FL-001']['slug'];
        $_ENV['PUBLISHED_SOFTN_PACKS_DIR'] = getenv('FORMLOGIC_PUBLIC_PROJECTS');
        $catalogue = new SoftnPackCatalog();
        $pack = $catalogue->openInstall($slug, 'softn_only', null, ['name'=>'Original inventory']);
        self::assertSame('1.1.0', $pack['packMeta']['version']);
        $result = $this->pack->importPack($pack, $this->user, approvedConnectorGrants: []);
        $old = $result['apps'][0]['id'];
        $this->api($old, '/api/setup', ['depot_name'=>'West','currency'=>'AUD']);
        $this->api($old, '/api/assets', ['sku'=>'ORIGINAL-1','name'=>'Owner drill','category'=>'Tools',
            'tracking_mode'=>'bulk','total_qty'=>1,'quantity_unit'=>'each','daily_rate_cents'=>500]);
        $assets = $this->api($old, '/api/bootstrap')['assets'];
        self::assertContains('ORIGINAL-1', array_column($assets, 'sku'));
        $business = bin2hex(random_bytes(16));
        $this->db->prepare('INSERT INTO workspace_businesses (id,owner_id,label,created_at) VALUES (?,?,?,?)')
            ->execute([$business,$this->user,'West hire',time()]);
        $choose = fn(array $bindings) => $this->importer->preflight($this->user, $business, 'West',
            ['FL-001'=>$slug], $bindings)['apps']['FL-001'];
        self::assertSame('choose_instance', $choose([])['reason']);
        self::assertSame('incompatible_instance', $choose(['FL-001'=>$old])['reason']);
        $plan = $choose(['FL-001'=>'new']);
        self::assertSame('create', $plan['action']);
        $token = bin2hex(random_bytes(32));
        $install = fn() => $this->importer->install($this->user, $business, 'West', $plan, $token);
        $new = $install();
        self::assertSame('1.1.1', $new['version']);
        self::assertSame($new, $install());
        self::assertNotSame($old, $new['appId']);
        self::assertSame($assets, $this->api($old, '/api/bootstrap')['assets']);
        self::assertSame('Original inventory', $this->apps->getApp($old)['name']);
        self::assertSame(SuitePackage::pins()[$slug]['project'], SuitePackage::projectDigest($this->native->project($new['appId'])));
        self::assertSame([], $this->api($new['appId'], '/api/bootstrap')['assets']);
    }
}
