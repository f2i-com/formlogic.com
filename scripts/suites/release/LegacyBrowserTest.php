<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\{AppUserService, FileStorageService, PlanService, SoftnPackCatalog};
use FormLogic\Services\Suites\{SuiteCatalogue, SuiteHome, SuiteImporter, SuiteJobs, SuitePlanner, SuiteRoutes, SuiteStore, SuiteWorker};
use FormLogic\Services\Workspace\WorkspaceService;
use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';

/** Populate only synthetic source data in the disposable workspace.
 * The browser must authorise and perform every mapped operation itself.
 */
final class LegacyBrowserTest extends TestCase
{
    use SpecialistFixture;
    private array $seed = [];

    public function testPrepareInstalledWorkflows(): void
    {
        self::assertSame('1', getenv('WORKSPACE_TEST_BROWSER'));
        self::assertSame('testing', getenv('APP_ENV'));
        $file = getenv('WORKSPACE_TEST_ROOT').'/browser.json';
        self::assertFileDoesNotExist($file);
        $ids = explode(',', getenv('FORMLOGIC_HANDOFF_IDS'));
        $password = bin2hex(random_bytes(18));
        $this->db->prepare('UPDATE users SET password_hash=? WHERE id=?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), $this->user]);
        $this->seed = [
            'ownerEmail'=>$this->user.'@example.test', 'ownerPassword'=>$password, 'legacy'=>true,
            'files'=>$this->tmp.'/native', 'epoch'=>bin2hex(random_bytes(24)), 'key'=>bin2hex(random_bytes(32)), 'cases'=>[],
        ];
        if (in_array('C157', $ids, true)) {
            $other = 'outsider-'.bin2hex(random_bytes(8));
            $this->seed['reviewerEmail'] = $other.'@example.test';
            $this->seed['reviewerPassword'] = bin2hex(random_bytes(18));
            $this->db->prepare("INSERT INTO users (id,email,password_hash,name,plan,cloud_until)
                VALUES(?,?,?,'Other business','personal',DATE_ADD(NOW(),INTERVAL 30 DAY))")->execute([
                    $other, $this->seed['reviewerEmail'], password_hash($this->seed['reviewerPassword'], PASSWORD_DEFAULT),
                ]);
        }
        foreach (['SUITES_INSTALL','SUITES_DISCOVERY','SUITES_DELIVERY','WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS'] as $flag) {
            $_ENV[$flag]='1';
        }
        $_ENV['PUBLISHED_SOFTN_PACKS_DIR'] = getenv('FORMLOGIC_TEST_CATALOGUE');
        $_ENV['PUBLISHED_SOFTN_PACKS_REVISION'] = '';
        $_ENV['WORKSPACE_CONNECTION_EPOCH'] = $this->seed['epoch'];
        $_ENV['SUITES_HANDOFF_KEY'] = $this->seed['key'];
        $this->db->exec(file_get_contents(getenv('FORMLOGIC_HANDOFF_ROOT').'/001_grants.sql'));
        $this->db->exec(file_get_contents(getenv('FORMLOGIC_RELEASE_ROOT').'/002_setup.sql'));
        if (in_array('C153', $ids, true)) $this->mine();
        if (in_array('C161', $ids, true)) $this->quarry();
        if (in_array('C004', $ids, true)) $this->hire();
        self::assertSame($ids, array_column($this->seed['cases'], 'route'));
        self::assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM workspace_grants')->fetchColumn());
        self::assertGreaterThan(0, file_put_contents($file, json_encode($this->seed, JSON_THROW_ON_ERROR)));
    }

    private function provision(string $start, string $site, array $include): array
    {
        $users = new AppUserService($this->mysql);
        $plans = new PlanService($this->mysql, new FileStorageService(['storagePath'=>$this->tmp.'/uploads']), []);
        $store = new SuiteStore($this->mysql, $plans);
        $importer = new SuiteImporter($this->mysql, $this->pack, new SoftnPackCatalog(), $plans, $this->native);
        $planner = new SuitePlanner($store, $importer);
        $jobs = new SuiteJobs($store, $planner);
        $routes = new SuiteRoutes($this->mysql, new WorkspaceService($this->mysql, $this->native, $users), $this->native);
        $exclude = array_values(array_diff(array_keys(SuiteCatalogue::select([$start])['apps']), $include));
        $plan = $planner->plan($this->user, [
            'businessName'=>'Synthetic '.$site, 'siteId'=>$site, 'selections'=>[$start],
            'exclude'=>$exclude, 'acknowledgeCustom'=>true,
        ]);
        self::assertSame([], $plan['blockers']);
        $job = $jobs->enqueue($this->user, $plan['planId'], $plan['digest'], $plan['planId']);
        (new SuiteWorker($store, $importer, $routes))->run();
        $done = $jobs->status($this->user, $job['jobId']);
        self::assertSame($done['total'], $done['completed']);
        $suite = $done['installationId'];
        $home = (new SuiteHome($store, $routes, $jobs, $users, $this->native))->show($this->user, $suite);
        self::assertEqualsCanonicalizing($include, array_keys($home['bindings']));
        $this->seed['installations'][$suite] = $home['bindings'];
        foreach ($home['bindings'] as $id) $this->api($id, '/api/bootstrap');
        return [$suite, $home['bindings']];
    }

    private function add(string $suite, string $route, string $source, string $target, array $extra = []): void
    {
        $this->seed['cases'][] = [
            'purpose'=>SuiteCatalogue::route($route)['purpose'], 'files'=>$this->seed['files'],
            'route'=>$route, 'setup'=>compact('suite', 'route', 'source', 'target') + $extra,
        ];
    }

    private function mine(): void
    {
        [$suite, $apps] = $this->provision('S12', 'Site A', ['FL-243','FL-111','FL-113','FL-117','FL-116']);
        ['FL-243'=>$register, 'FL-111'=>$shift, 'FL-113'=>$plant, 'FL-117'=>$standby, 'FL-116'=>$road] = $apps;
        $this->api($register, '/api/setup', ['organisation_name'=>'Test mine','default_site_name'=>'Site A',
            'default_location_code'=>'NORTH','asset_prefix'=>'CAT','currency'=>'AUD','default_unit'=>'unit']);
        $location = $this->api($register, '/api/locations', ['location_code'=>'NORTH','name'=>'North','site_name'=>'Site A'])['location']['id'];
        $code = 'CAT-793F-04';
        $ref = $this->api($register, '/api/assets', ['asset_code'=>$code,'name'=>'Truck','category'=>'Plant',
            'location_id'=>$location, 'notes'=>'Private asset'])['asset']['id'];
        $this->api($shift, '/api/setup', ['version'=>1,'site_name'=>'Site A','site_code'=>'ACT-1',
            'initial_areas'=>[['area_code'=>'PIT-N','name'=>'North pit','zone_type'=>'pit']]]);
        $area = $this->native->withDatabase($shift, fn(PDO $db)=>$db->query("SELECT id FROM areas WHERE area_code='PIT-N'")->fetchColumn());
        $this->api($plant, '/api/setup', ['version'=>1,'business_name'=>'Plant','site_name'=>'Site A','currency'=>'AUD']);
        $machine = $this->api($plant, '/api/machines', ['machine_code'=>$code,'name'=>'Truck','smu_hours'=>110])['machine']['id'];
        $day = $this->api($shift, '/api/shifts', ['shift_code'=>'TEST-D','shift_date'=>'2026-04-10','shift_type'=>'day',
            'crew_name'=>'Crew A','supervisor_name'=>'Alex','start_time'=>'06:00','end_time'=>'18:00'])['shift'];
        $action = $this->api($shift, '/api/actions', ['shift_id'=>$day['id'],'area_id'=>$area,'title'=>'Steering fault',
            'equipment_tag'=>$code,'category'=>'mechanical','priority'=>'critical','original_owner_name'=>'Alex',
            'raised_by'=>'Alex','due_date'=>'2026-04-12'])['action']['id'];
        $entry = $this->api($shift, '/api/entries', ['shift_id'=>$day['id'],'area_id'=>$area,'entry_type'=>'equipment_status',
            'severity'=>'critical','equipment_tag'=>$code,'equipment_status'=>'restricted','title'=>'Check steering',
            'details'=>'Private fault report','logged_by'=>'Alex'])['entry']['id'];
        $this->api($standby, '/api/setup', ['version'=>1,'site_name'=>'Site A','site_code'=>'ACT-1','currency'=>'AUD']);
        $asset = $this->api($standby, '/api/assets', ['asset_code'=>$code,'name'=>'Haul truck','fleet_class'=>'haul_truck',
            'circuit_area'=>'North pit','owner_contractor'=>'Test crew'])['asset']['id'];
        $reason = $this->api($standby, '/api/reasons', ['reason_code'=>'MECH-ALT','name'=>'Mechanical','category'=>'mechanical',
            'default_event_type'=>'unplanned_delay'])['reason']['id'];
        $this->api($standby, '/api/shifts', ['shift_code'=>'TEST-D','shift_date'=>'2026-04-10','shift_type'=>'day',
            'crew_name'=>'Crew A','supervisor_name'=>'Alex','start_at'=>'2026-04-10T06:00Z','end_at'=>'2026-04-10T18:00Z']);
        foreach ([['09:00','09:30'],['09:10','09:40']] as [$from,$to]) {
            $this->api($standby, '/api/events', ['asset_id'=>$asset,'primary_reason_id'=>$reason,
                'start_at'=>'2026-04-10T'.$from.'Z','end_at'=>'2026-04-10T'.$to.'Z','event_type'=>'unplanned_delay','notes'=>'Private fault report']);
        }
        $component = $this->api($plant, '/api/components', ['serial_number'=>'STEERING-001','family'=>'Hydraulic Pump','part_number'=>'PUMP-001'])['component']['id'];
        $fit = $this->api($plant, '/api/fitments', ['component_id'=>$component,'machine_id'=>$machine,
            'position'=>'Steering pump','fitted_at'=>'2026-04-01','fitted_smu'=>110])['fitment']['id'];
        $this->api($road, '/api/setup', ['version'=>1,'site_name'=>'Site A','currency'=>'AUD']);
        // A mine keeps no roads until somebody enters them.
        $roadId = $this->api($road, '/api/roads', ['road_code'=>'HR-NORTH','road_name'=>'North haul road','length_metres'=>4800])['road']['id'];
        $section = $this->api($road, '/api/sections', ['road_id'=>$roadId,'section_code'=>'SEC-N1','section_name'=>'North exit ramp',
            'chainage_start_m'=>0,'chainage_end_m'=>1600,'target_grade_pct_tenths'=>100,'review_category'=>'corrugations'])['section']['id'];
        $request = $this->api($road, '/api/requests', ['section_id'=>$section,'reported_date'=>'2026-04-10',
            'chainage_m'=>450,'location_ref'=>'North bend','review_category'=>'corrugations','severity'=>'high','hazard_summary'=>'Private hazard'])['request'];
        $work = $this->api($road, '/api/work-orders', ['primary_section_id'=>$section,'planned_date'=>'2026-04-11',
            'grader_unit'=>'Unit 1','crew_name'=>'Crew A','task_summary'=>'Grade corrugations',
            'estimated_hours_tenths'=>10,'request_ids'=>[$request['id']]])['work_order'];
        $this->api($road, '/api/inspections', ['work_order_id'=>$work['id'],'request_id'=>$request['id'],
            'inspection_date'=>'2026-04-11','outcome'=>'pass','surface_rating'=>5,'inspector_name'=>'Private inspector','inspection_note'=>'Private details']);
        $this->add($suite, 'C153', $ref, $entry);
        $this->add($suite, 'C154', $ref, $machine);
        $this->add($suite, 'C155', $ref, $asset);
        $this->add($suite, 'C158', $asset, $entry);
        $this->add($suite, 'C371', $machine, $asset);
        $this->add($suite, 'C160', $section, $entry);
        $this->add($suite, 'C159', $action, $section, compact('day'));
        $this->add($suite, 'C156', $action, $machine, compact('fit','component'));
        // C157's source can only be obtained from C156's real delivery receipt.
        $this->add($suite, 'C157', '', $action);
    }

    private function quarry(): void
    {
        [$suite, $apps] = $this->provision('S12-M01', 'North pit', ['FL-112','FL-115']);
        ['FL-112'=>$scale,'FL-115'=>$yard] = $apps;
        $this->api($scale, '/api/setup', ['business_name'=>'Test quarry','quarry_site'=>'North pit','docket_prefix'=>'QA',
            'currency'=>'AUD','date_format'=>'DD/MM/YYYY','weight_unit'=>'t','gst_percent'=>10,'version'=>1]);
        $this->api($yard, '/api/setup', ['site_name'=>'North pit','operator_name'=>'Test quarry','currency'=>'AUD',
            'date_format'=>'DD/MM/YYYY','mass_unit'=>'t','version'=>1,
            'first_period'=>['name'=>'November','start_date'=>'2026-11-01','end_date'=>'2026-11-30'],
            'initial_piles'=>[
                ['pile_code'=>'ROM-1','name'=>'North','pile_type'=>'stockpile','material'=>'Quarry Aggregate','opening_tonnes'=>'100.000'],
                ['pile_code'=>'OUT','name'=>'Outbound','pile_type'=>'stockpile','material'=>'Quarry Aggregate','opening_tonnes'=>'0.000'],
            ]]);
        $product = $this->api($scale, '/api/products', ['product_code'=>'000012','name'=>'Basalt','unit_price_cents_per_tonne'=>4500])['product']['id'];
        $truck = $this->api($scale, '/api/trucks', ['rego_number'=>'TEST-1','haulier_name'=>'Test fleet','default_tare_kg'=>12000,'max_gvm_kg'=>56000])['truck']['id'];
        $order = $this->api($scale, '/api/orders', ['account_code'=>'A01','customer_name'=>'Example','project_site'=>'North pit',
            'product_id'=>$product,'order_date'=>'2026-11-10','expiry_date'=>'2026-12-31','contracted_kg'=>60000])['order']['id'];
        $piles = $this->native->withDatabase($yard, fn(PDO $db)=>$db->query('SELECT pile_code,id FROM piles')->fetchAll(PDO::FETCH_KEY_PAIR));
        $doc = $this->api($scale, '/api/dockets', ['order_id'=>$order,'truck_id'=>$truck,'dispatch_date'=>'2026-11-12',
            'gross_kg'=>22000,'tare_kg'=>12000,'reading_source'=>'manual_entry','driver_name'=>'Test driver'])['docket']['id'];
        foreach (['C161','C162'] as $id) {
            $this->add($suite, $id, $product, $piles['ROM-1'], ['holding'=>$piles['OUT'],'docket'=>$doc]);
        }
    }

    private function hire(): void
    {
        [$suite, $apps] = $this->provision('S01-M01', 'West', ['FL-001','FL-002']);
        ['FL-001'=>$hire,'FL-002'=>$party] = $apps;
        $this->api($hire, '/api/setup', ['depot_name'=>'West','currency'=>'AUD']);
        $this->api($party, '/api/setup', ['business_name'=>'West','currency'=>'AUD','turnaround_days'=>1]);
        $asset = $this->api($hire, '/api/assets', ['sku'=>'DEP-01','name'=>'Drill','tracking_mode'=>'bulk',
            'total_qty'=>3,'quantity_unit'=>'each','daily_rate_cents'=>0])['asset']['id'];
        $component = $this->api($party, '/api/components', ['sku'=>'PART-01','name'=>'Set-up drill','total_qty'=>3,
            'daily_rate_cents'=>0,'quantity_unit'=>'each'])['component']['id'];
        $kit = $this->api($party, '/api/kits', ['code'=>'KIT-01','name'=>'Display build','guest_capacity'=>30,
            'package_price_cents'=>10000,'items'=>[['component_id'=>$component,'qty_required'=>3]]])['kit']['id'];
        $reservation = $this->api($party, '/api/reservations', ['event_name'=>'Show','customer_name'=>'Private guest',
            'customer_contact'=>'Synthetic contact','delivery_date'=>'2030-10-05','event_date'=>'2030-10-06',
            'collection_date'=>'2030-10-07','kits'=>[['kit_id'=>$kit,'qty'=>1]]])['reservation']['id'];
        $this->api($party, "/api/reservations/$reservation/confirm", []);
        $this->add($suite, 'C004', "$reservation/$component", (string)$asset);
    }
}
