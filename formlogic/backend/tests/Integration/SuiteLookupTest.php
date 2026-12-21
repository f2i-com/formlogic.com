<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\{AppUserService, FileStorageService, PlanService};
use FormLogic\Services\Suites\{SuiteCatalogue, SuiteHome, SuiteJobs, SuitePlanner, SuiteRoutes, SuiteStore, SuiteWorker};
use FormLogic\Services\Workspace\{FactoryLookup, MiningContract, WorkspaceService};
use FormLogic\Tests\Suites\SuitePackFixture;
use PDO;
use PHPUnit\Framework\TestCase;

final class SuiteLookupTest extends TestCase
{
    use SpecialistFixture { setUp as private prepare; }
    private const SITE='North facility';
    private array $before=[];
    private WorkspaceService $host;
    private SuiteRoutes $routes;
    private array $installation;

    protected function setUp(): void
    {
        $this->before=$_ENV;
        $this->prepare();
        $_ENV['SUITES_DELIVERY']=$_ENV['SUITES_INSTALL']=$_ENV['WORKSPACE_READ']='1';
        $_ENV['WORKSPACE_WRITE']=$_ENV['WORKSPACE_EVENTS']='0';
        $_ENV['WORKSPACE_CONNECTION_EPOCH']=bin2hex(random_bytes(16));
        $_ENV['SUITES_EXTRA_LOOKUPS']='0';
        self::assertSame([],array_intersect_key(MiningContract::recipes(),FactoryLookup::supplementalRecipes()));
        $_ENV['SUITES_EXTRA_LOOKUPS']='1';
    }

    protected function tearDown(): void
    {
        $_ENV=$this->before;
    }

    private function start(array $selections,array $include): array
    {
        $users=new AppUserService($this->mysql);
        $this->host=new WorkspaceService($this->mysql,$this->native,$users);
        $this->routes=new SuiteRoutes($this->mysql,$this->host,$this->native);
        $plans=new PlanService($this->mysql,new FileStorageService(['storagePath'=>"$this->tmp/uploads"]),[]);
        $store=new SuiteStore($this->mysql,$plans);
        $importer=SuitePackFixture::importer($this->mysql,$this->pack,$plans,$this->native);
        $planner=new SuitePlanner($store,$importer);
        $jobs=new SuiteJobs($store,$planner);
        $worker=new SuiteWorker($store,$importer,$this->routes);
        $home=new SuiteHome($store,$this->routes,$jobs,$users,$this->native);
        $all=SuiteCatalogue::select($selections);
        $plan=$planner->plan($this->user,['selections'=>$selections,'siteId'=>self::SITE,
            'exclude'=>array_values(array_diff(array_keys($all['apps']),$include)), 'acknowledgeCustom'=>true,
            'instanceKey'=>bin2hex(random_bytes(8)),'businessName'=>self::SITE]);
        self::assertSame([],$plan['blockers']);
        $job=$jobs->enqueue($this->user,$plan['planId'],$plan['digest'],$plan['planId']);
        $worker->run();
        $result=$jobs->status($this->user,$job['jobId']);
        self::assertSame($result['total'],$result['completed'],json_encode($result));
        $this->installation=$home->show($this->user,$result['installationId']);
        $apps=$this->installation['bindings'];
        self::assertEqualsCanonicalizing($include,array_keys($apps));
        foreach ($apps as $app) $this->api($app,'/api/bootstrap');
        return $apps;
    }

    private function verify(string $id,array $expected): array
    {
        $suite=$this->installation['installationId'];
        $business=$this->installation['businessId'];
        $r=array_column($this->installation['connections'],null,'id')[$id];
        self::assertTrue($r['ready'],json_encode($r));
        $a=$r['sourceId'];
        $b=$r['destinationId'];
        $contract=MiningContract::recipe($id);
        $in=['recipe'=>$id,'business'=>$business,'destination'=>$b,'zone'=>'UTC','factoryMatch'=>true,
            'confirmedSite'=>true,'expiresAt'=>time()+1200,
            'selection'=>array_intersect_key($contract,['fields'=>1,'targetFields'=>1])];
        $ledger=in_array('ledger',$r['policies'],true);
        if ($ledger) $in['checkPeriodConfirmed']=true;
        foreach (['reference'=>$a,'target'=>$b] as $key=>$app) {
            $rows=$this->host->run($a,$this->user,['operation'=>'choices','instance'=>$app]+$in)['rows'];
            self::assertCount(1,$rows,"$id $key ".json_encode($rows));
            self::assertStringNotContainsString('Confidential',json_encode($rows));
            $in[$key]=$rows[0]['id'];
        }
        $this->denied('suite_review_required',fn()=>$this->host->run($a,$this->user,['operation'=>'preview']+$in));
        $review=fn(array $extra)=>$this->routes->review($suite,$this->user,
            ['decisions'=>[$extra+['routeId'=>$id,'revision'=>1,'operation'=>'preview']+$in]])['results'][0];
        self::assertFalse($review(['factoryMatch'=>false])['success']);
        if ($ledger) self::assertSame('period_confirmation_required',$review(['checkPeriodConfirmed'=>false])['code']);
        $preview=$review([]);
        self::assertTrue($preview['success'],"$id ".json_encode($preview));
        $facts=$preview['preview']['reviewFields'];
        self::assertSame($expected,array_keys($facts));
        self::assertStringNotContainsString('Confidential',json_encode($preview));
        $confirm=$preview['preview']['digest'];
        $grant=$review(['operation'=>'activate','enrol'=>true,'confirm'=>$confirm]);
        self::assertTrue($grant['success'],json_encode($grant));
        $ctx=['link'=>$grant['linkId'],'revision'=>$grant['linkRevision']];
        self::assertTrue($this->host->run($a,$this->user,['operation'=>'inspect']+$ctx)['state']['destinationOnly']);
        $inspect=fn()=>$this->host->run($b,$this->user,['operation'=>'inspect']+$ctx);
        $result=$inspect();
        self::assertSame([$facts],$result['state']['references']);
        self::assertFalse($result['canPropose']);
        self::assertSame([],$result['events']);
        fwrite(STDERR,"Inbox proof ".$id.PHP_EOL);
        $_ENV['SUITES_EXTRA_LOOKUPS']='0';
        $this->denied('unknown_contract',$inspect);
        $_ENV['SUITES_EXTRA_LOOKUPS']='1';
        return [$facts,$inspect];
    }

    private function warehouse(string $app,string $unit): void
    {
        $this->api($app,'/api/setup',['warehouse_name'=>'Test warehouse','location_name'=>self::SITE,
            'currency'=>'AUD','quantity_unit'=>'units','version'=>1]);
        $bin=$this->api($app,'/api/bins',['bin_code'=>'A01-01-A','zone'=>'pick_face','aisle'=>'A01',
            'bay'=>'01','level'=>'A','pick_sequence'=>10])['bin']['id'];
        $sku=$this->api($app,'/api/skus',['sku_code'=>'EXAMPLE','name'=>'Test stock','uom'=>$unit,
            'default_pick_bin_id'=>$bin,'unit_price_cents'=>200,'unit_cost_cents'=>110])['sku']['id'];
        $this->api($app,'/api/balances/adjust',['sku_id'=>$sku,'bin_id'=>$bin,'delta_qty'=>10,'min_qty'=>8,
            'target_qty'=>30,'reason'=>'Opening balance']);
    }

    public function testCurrentHold(): void
    {
        ['FL-100'=>$g,'FL-091'=>$f]=$this->start(['S10'],['FL-100','FL-091']);
        $this->api($g,'/api/setup',['facility_name'=>self::SITE,'currency_code'=>'AUD','date_format'=>'DD/MM/YYYY',
            'default_unit_system'=>'metric','gauge_categories'=>['Micrometers'],'default_review_interval_days'=>180]);
        $gauge=$this->api($g,'/api/gauges',['gauge_code'=>'MIC-100','label_name'=>'Outside micrometer',
            'category'=>'Micrometers','asset_tag'=>'AT-100','serial_number'=>'Confidential','review_interval_days'=>180])['data'];
        $this->api($g,"/api/gauges/{$gauge['id']}/hold",['reason_code'=>'out_of_tolerance','reason_detail'=>'Confidential',
            'placed_at'=>gmdate('Y-m-d')]);
        $centre=$this->api($f,'/api/setup',['factory_name'=>'Test works','site_name'=>self::SITE,'currency'=>'AUD',
            'initial_work_centre'=>['centre_code'=>'WC-1','name'=>'Cutting','daily_capacity_mins'=>480,
                'hourly_labour_cost_cents'=>5000]])['work_centres'][0];
        $product=$this->api($f,'/api/products',['sku'=>'PROD-1','name'=>'Bracket','unit_label'=>'units','sale_price_cents'=>2500,
            'unit_material_cost_cents'=>680])['product'];
        $this->api($f,'/api/operations',['product_id'=>$product['id'],'work_centre_id'=>$centre['id'],'seq_no'=>10,
            'operation_name'=>'Cutting','setup_mins'=>10,'run_mins_per_unit'=>3]);
        [$facts,$read]=$this->verify('C142',['gauge_ref','hold_status']);
        self::assertSame('active',$facts['hold_status']);
        $this->seed($g,"UPDATE holds SET status='released' WHERE status='active'");
        $this->denied('stale_record',$read);
    }

    private function traceSetup(string $trace): void
    {
        $this->api($trace,'/api/setup',['producer_name'=>self::SITE,'lot_prefix'=>'LOT','run_prefix'=>'RUN',
            'batch_prefix'=>'BAT','shipment_prefix'=>'SHP','default_input_unit'=>'kg','default_output_unit'=>'jars',
            'currency'=>'AUD','date_format'=>'DD/MM/YYYY','default_gst_bps'=>1000]);
    }

    public function testDirectLot(): void
    {
        ['FL-094'=>$trace,'FL-098'=>$wh]=$this->start(['S10'],['FL-094','FL-098']);
        $this->traceSetup($trace);
        $this->warehouse($wh,'kg');
        $this->api($trace,'/api/lots',['lot_code'=>'LOT-01','material_name'=>'Ingredient',
            'supplier_name'=>'Confidential','supplier_lot_ref'=>'S-01','received_date'=>gmdate('Y-m-d'),
            'qty_received_mu'=>15555,'unit'=>'kg','unit_cost_cents'=>1200]);
        [$facts,$read]=$this->verify('C358',['lot_ref','quantity','unit']);
        self::assertSame('15.555',$facts['quantity']);
        self::assertSame('kg',$facts['unit']);
        $this->seed($trace,"UPDATE lots SET qty_consumed_mu=200");
        $this->denied('stale_record',$read);
    }

    public function testCurrentLabel(): void
    {
        ['FL-096'=>$labels,'FL-094'=>$trace]=$this->start(['S10'],['FL-096','FL-094']);
        $this->traceSetup($trace);
        $day=gmdate('Y-m-d');
        $this->api($trace,'/api/runs',['run_code'=>'RUN-1','product_name'=>'Example','product_sku'=>'SKU-500',
            'run_date'=>$day,'operator_name'=>'Test operator']);
        $multiple=getenv('FORMLOGIC_TEST_REPEAT_WRITES')==='1';
        $stages=$multiple?['Artwork QA','Sign-off']:['Artwork QA'];
        $this->api($labels,'/api/setup',['company_name'=>self::SITE,'currency'=>'AUD','date_format'=>'DD/MM/YYYY',
            'dimension_unit'=>'mm','stock_unit'=>'labels','approval_stages'=>$stages,
            'default_languages'=>['en-AU'],'default_sizes'=>['500g'],'version'=>1]);
        $product=$this->api($labels,'/api/products',['product_code'=>'MAC-01','name'=>'Example','brand'=>'Test'])['product']['id'];
        $variant=$this->api($labels,'/api/variants',['product_id'=>$product,'variant_sku'=>'SKU-500','size_code'=>'500g',
            'pack_format'=>'Pouch','label_width'=>110,'label_height'=>75])['variant']['id'];
        $label=$this->api($labels,'/api/labels',['product_id'=>$product,'variant_id'=>$variant,
            'language_code'=>'en-AU','language_name'=>'English','target_market'=>'Australia','placement'=>'Wrap-around'])['label']['id'];
        $revision=$this->api($labels,"/api/labels/$label/revisions",['artwork_filename'=>'Confidential.pdf',
            'file_checksum_sha256'=>str_repeat('a',64),'change_summary'=>'Initial release','effective_date'=>$day])['revision']['id'];
        $this->api($labels,"/api/revisions/$revision/submit",[]);
        foreach ($stages as $index=>$stage) {
            $result=$this->api($labels,"/api/revisions/$revision/review",['decision'=>'approved','comments'=>"Checked $stage"]);
            self::assertSame($index===count($stages)-1?'approved':'in_review',$result['revision']['status']);
        }
        if ($multiple) {
            $this->native->withDatabase($labels,static function(PDO $db) use ($revision) {
                $stmt=$db->prepare('SELECT id FROM revision_reviews WHERE is_demo=0 AND revision_id=? ORDER BY stage_index');
                $stmt->execute([$revision]);
                self::assertCount(2,array_unique($stmt->fetchAll(PDO::FETCH_COLUMN)));
            });
        }
        $this->api($labels,'/api/releases',['label_id'=>$label,'revision_id'=>$revision,'language_code'=>'en-AU',
            'size_code'=>'500g','print_run_code'=>'RUN-1','print_quantity'=>50,'scheduled_print_date'=>$day,
            'required_by_date'=>$day,'print_vendor'=>'Confidential']);
        [$facts,$read]=$this->verify('C138',['product_ref','label_ref','revision_ref','effective_date']);
        self::assertSame($day,$facts['effective_date']);
        $this->seed($labels,"UPDATE labels SET language_code='fr'");
        $this->denied('stale_record',$read);
    }

    public function testRemainingPackedRoast(): void
    {
        ['FL-073'=>$s,'FL-098'=>$wh]=$this->start(['S08-M01'],['FL-073','FL-098']);
        $this->warehouse($wh,'g');
        $day=gmdate('Y-m-d');
        $this->api($s,'/api/setup',['roastery_name'=>self::SITE,'roaster_machine'=>'Loring','currency'=>'AUD',
            'date_format'=>'DD/MM/YYYY','weight_unit'=>'metric','gst_percent'=>10,'default_expected_yield_pct'=>82,
            'bag_weights_grams'=>[250,500,1000],'version'=>1]);
        $lot=$this->api($s,'/api/lots',['lot_code'=>'ROAST-001','origin_country'=>'Kenya','initial_green_grams'=>50000,
            'received_date'=>$day,'supplier_name'=>'Confidential'])['lot']['id'];
        $blend=$this->api($s,'/api/blends',['blend_code'=>'TEST-01','blend_name'=>'Example','primary_lot_id'=>$lot])['blend']['id'];
        $roast=$this->api($s,'/api/roasts',['blend_id'=>$blend,'lot_id'=>$lot,'roast_date'=>$day,
            'roaster_name'=>'Confidential','machine_name'=>'Loring','green_input_grams'=>11000,'roasted_output_grams'=>9000,
            'sample_cupping_grams'=>0,'wastage_grams'=>0,'drop_temp_c_x10'=>2095,'roast_duration_sec'=>645,'status'=>'roasted'])['roast']['id'];
        $this->api($s,"/api/roasts/$roast/bags",['pack_date'=>$day,'bag_weight_grams'=>250,'quantity_packed'=>24,'grind_type'=>'whole_bean']);
        [$facts,$read]=$this->verify('C345',['lot_ref','product_ref','weight_qty','unit']);
        self::assertSame('6000',$facts['weight_qty']);
        self::assertSame('g',$facts['unit']);
        $this->seed($s,"UPDATE bags SET total_grams=9250,quantity_packed=37 WHERE is_demo=0");
        $this->denied('roast_overallocated',$read);
    }

    private function nursery(string $s): string
    {
        $this->api($s,'/api/setup',['nursery_name'=>self::SITE,'currency'=>'AUD','date_format'=>'DD/MM/YYYY',
            'area_unit'=>'sqm','pot_unit'=>'mm','default_bench_capacity_trays'=>48,'default_pot_size_mm'=>140,
            'default_tray_cells'=>50,'default_potting_days'=>28,'default_maturity_days'=>60,'version'=>1]);
        $variety=$this->api($s,'/api/varieties',['variety_code'=>'VAR-TEST-01','botanical_name'=>'Banksia spinulosa',
            'common_name'=>'Hairpin Banksia','parent_stock_ref'=>'TEST','propagation_method'=>'cutting',
            'default_pot_size_mm'=>140,'tray_cells'=>50,'potting_lead_days'=>28,'maturity_lead_days'=>60])['variety']['id'];
        $bench=$this->api($s,'/api/benches',['bench_code'=>'BENCH-01','bench_name'=>'Mist','zone_name'=>'Propagation House',
            'environment_type'=>'mist_heat','length_cm'=>400,'width_cm'=>150,'capacity_trays'=>4,'capacity_pots'=>200])['bench']['id'];
        return $this->api($s,'/api/batches',['variety_id'=>$variety,'bench_id'=>$bench,'parent_stock_ref'=>'TEST',
            'propagation_method'=>'cutting','sow_date'=>gmdate('Y-m-d'),'forecast_pot_date'=>gmdate('Y-m-d',time()+28*86400),
            'forecast_ready_date'=>gmdate('Y-m-d',time()+60*86400),'pot_size_mm'=>140,'tray_count'=>2,'cells_per_tray'=>50,
            'initial_qty'=>100,'grower_notes'=>'Confidential'])['batch']['id'];
    }

    public function testSaleableBatch(): void
    {
        ['FL-101'=>$s,'FL-098'=>$wh]=$this->start(['S11-M01'],['FL-101','FL-098']);
        $this->warehouse($wh,'each');
        $batch=$this->nursery($s);
        $this->api($s,"/api/batches/$batch/counts",['event_type'=>'loss','quantity'=>12,'count_date'=>gmdate('Y-m-d'),
            'reason_code'=>'damping_off']);
        foreach (['rooted','potted_on','hardening','saleable'] as $next)
            $this->api($s,"/api/batches/$batch/advance-stage",['next_stage'=>$next,'qc_root_checked'=>true,'qc_pest_cleared'=>true]);
        [$facts,$read]=$this->verify('C363',['batch_ref','variety_ref','quantity','unit']);
        self::assertSame('88',$facts['quantity']);
        self::assertSame('each',$facts['unit']);
        $this->seed($s,"UPDATE batches SET available_qty=100 WHERE is_demo=0");
        $this->denied('stale_record',$read);
    }

    public function testPlantingForecast(): void
    {
        ['FL-129'=>$s,'FL-101'=>$n]=$this->start(['S13-M05'],['FL-129','FL-101']);
        $this->nursery($n);
        $day=gmdate('Y-m-d');
        $setup=$this->api($s,'/api/setup',['organisation_name'=>self::SITE,'coordinator_name'=>'Test',
            'catchment_region'=>'Test','currency'=>'AUD','date_format'=>'DD/MM/YYYY','area_unit'=>'m2','version'=>1,
            'initial_plots'=>[['plot_code'=>'PLT-01','name'=>'West','catchment_zone'=>'Riparian',
                'area_sqm'=>2400,'established_date'=>$day,'internal_notes'=>'Confidential']],
            'initial_species'=>[['species_code'=>'VAR-TEST-01','common_name'=>'Hairpin Banksia',
                'botanical_name'=>'Banksia spinulosa','growth_form'=>'midstorey_shrub','provenance'=>'Local']]]);
        $this->api($s,'/api/cohorts',['cohort_code'=>'COH-01','plot_id'=>$setup['plots'][0]['id'],
            'species_id'=>$setup['species'][0]['id'],'planted_date'=>$day,'original_planted_count'=>70,
            'target_survival_pct'=>80,'planting_method'=>'tubestock','guard_type'=>'corflute_guard']);
        [$facts,$read]=$this->verify('C180',['species_ref','quantity','planting_date','unit']);
        self::assertSame('70',$facts['quantity']);
        self::assertSame('stems',$facts['unit']);
        $this->seed($s,"UPDATE plantings SET planting_type='replacement' WHERE is_demo=0");
        $this->denied('stale_record',$read);
    }

    public function testTenderRevision(): void
    {
        ['FL-022'=>$s,'FL-229'=>$t]=$this->start(['S03-M01'],['FL-022','FL-229']);
        $day=gmdate('Y-m-d');
        $after=static fn(int $days)=>gmdate('Y-m-d',time()+86400*$days);
        $sum=hash('sha256','Example drawing');
        $this->api($s,'/api/setup',['practice_name'=>self::SITE,'currency'=>'AUD','date_format'=>'DD/MM/YYYY',
            'default_sheet_size'=>'A1','revision_scheme'=>'alpha','disciplines'=>[['code'=>'A','name'=>'Architectural']],
            'recipient_roles'=>[['role_title'=>'Builder','default_format'=>'PDF Digital']],'version'=>1]);
        $project=$this->api($s,'/api/projects',['project_code'=>'PRJ-001','project_name'=>'Example',
            'client_name'=>'Confidential','site_address'=>'1 Example St','project_stage'=>'Tender'])['project']['id'];
        $drawing=$this->api($s,"/api/projects/$project/drawings",['sheet_number'=>'A101','title'=>'Site plan',
            'discipline'=>'Architectural','sheet_size'=>'A1','scale_label'=>'1:200','initial_revision_code'=>'A',
            'initial_revision_date'=>$day,'initial_change_summary'=>'Original','initial_file_ref'=>'Confidential.pdf',
            'initial_file_checksum'=>$sum])['drawing'];
        $contact=$this->api($s,"/api/projects/$project/recipients",['recipient_code'=>'REC-001','full_name'=>'Test',
            'organisation'=>'Test','role_title'=>'Builder','email'=>'builder@example.org','delivery_format'=>'PDF Digital'])['recipient']['id'];
        $issue=$this->api($s,"/api/projects/$project/issues",['transmittal_ref'=>'TR-001','issue_title'=>'Tender',
            'purpose'=>'for_tender','issue_date'=>$day,'delivery_method'=>'digital_pdf','items'=>[['drawing_id'=>$drawing['id'],
                'revision_id'=>$drawing['current_revision_id'],'copies_count'=>1]],'recipient_ids'=>[$contact]])['issue']['id'];
        $this->api($s,"/api/issues/$issue/issue",[]);
        $this->api($t,'/api/setup',['practice_name'=>self::SITE,'default_sections_csv'=>'Executive Summary,Compliance',
            'internal_review_lead_days'=>5,'draft_cutoff_lead_days'=>8,'size_unit'=>'kb','currency'=>'AUD',
            'date_format'=>'DD/MM/YYYY','default_portal_channel'=>'AusTender','version'=>1]);
        $owner=$this->api($t,'/api/owners',['owner_code'=>'OWN-001','full_name'=>'Tester','role_title'=>'Lead',
            'organisation'=>'Example','section_specialty'=>'Compliance','owner_user_id'=>$this->user])['owner']['id'];
        $tender=$this->api($t,'/api/tenders',['tender_code'=>'TND-001','rft_reference'=>'ATM-001','title'=>'Tender',
            'issuing_authority'=>'Test','submission_portal'=>'AusTender','bid_manager_name'=>'Tester','open_date'=>$day,
            'internal_review_date'=>$after(14),'submission_due_date'=>$after(21),'submission_due_time'=>'14:00'])['tender']['id'];
        $req=$this->api($t,'/api/requirements',['tender_id'=>$tender,'assigned_owner_id'=>$owner,'clause_number'=>'1.1',
            'schedule_code'=>'SCH-01','section_name'=>'Compliance','submission_order'=>1,'title'=>'Site plan',
            'criteria_text'=>'Provide current plan','weighting_pct'=>25,'is_mandatory'=>true,'requires_attachment'=>true,
            'internal_due_date'=>$after(7)])['requirement']['id'];
        $file=$this->api($t,'/api/attachments',['requirement_id'=>$req,'file_name'=>'Confidential.pdf',
            'document_label'=>'Site plan','file_url'=>'https://example.org/site.pdf','file_size_kb'=>200,
            'document_date'=>$day,'expiry_date'=>$after(42),'checksum_label'=>$sum])['attachment']['id'];
        $this->api($t,'/api/reviews',['requirement_id'=>$req,'attachment_id'=>$file,
            'decision'=>'approved','review_note'=>'Checked revision']);
        [$facts,$read]=$this->verify('C315',['drawing_ref','revision_ref']);
        self::assertStringNotContainsString($sum,json_encode($facts));
        $this->seed($t,"UPDATE attachments SET checksum_label='other' WHERE is_demo=0");
        $this->denied('drawing_unverified',$read);
    }

    public function testCupKiosk(): void
    {
        ['FL-080'=>$s,'FL-192'=>$t]=$this->start(['S08-M08'],['FL-080','FL-192']);
        $this->api($s,'/api/setup',['organiser_name'=>'Private organiser','event_name'=>self::SITE,'location_name'=>'Confidential',
            'currency'=>'AUD','date_format'=>'DD/MM/YYYY','volume_unit'=>'ml','cup_prefix'=>'CUP','version'=>1]);
        $this->api($s,'/api/stations',['name'=>'West gate','station_type'=>'return_kiosk','zone_location'=>'W',
            'contact_name'=>'Confidential','opening_float_cents'=>5000]);
        $this->api($t,'/api/setup',['organisation_name'=>self::SITE,'coordinator_name'=>'Tester',
            'default_pitch_frontage_mm'=>3000,'default_pitch_depth_mm'=>3000,'vendor_categories'=>['Food','Drinks'],
            'currency'=>'AUD','date_format'=>'DD/MM/YYYY','length_unit'=>'m','version'=>1]);
        $event=$this->api($t,'/api/events',['event_code'=>'EVT-01','title'=>self::SITE,'venue_name'=>'Confidential',
            'application_close_date'=>gmdate('Y-m-d',time()-86400),'bump_in_date'=>gmdate('Y-m-d'),
            'event_date'=>gmdate('Y-m-d',time()+86400),'bump_out_date'=>gmdate('Y-m-d',time()+172800)])['event']['id'];
        $this->api($t,'/api/pitches',['event_id'=>$event,'pitch_code'=>'W-01','zone_code'=>'W','zone_label'=>'West',
            'sequence_no'=>1,'frontage_mm'=>3000,'depth_mm'=>3000]);
        [$facts,$read]=$this->verify('C121',['station_ref']);
        self::assertNotEmpty($facts['station_ref']);
        $this->seed($s,"UPDATE stations SET zone_location='E' WHERE is_demo=0");
        $this->denied('mapping_changed',$read);
    }

    public function testScheduledFixture(): void
    {
        ['FL-178'=>$s,'FL-171'=>$t]=$this->start(['S18-M02'],['FL-178','FL-171']);
        $day=gmdate('Y-m-d',time()+86400);
        $season=$this->api($s,'/api/setup',['centre_name'=>self::SITE,'alley_location'=>'Lanes',
            'state_jurisdiction'=>'VIC','currency'=>'AUD','date_format'=>'DD/MM/YYYY','weight_unit'=>'lb',
            'scoring_method'=>'per_game_plus_series','games_per_fixture'=>3,'bowlers_per_team'=>3,'version'=>1,
            'initial_season'=>['season_code'=>'TEST-01','name'=>'League','division_name'=>'Division 1',
                'league_night'=>gmdate('l',time()+86400),'start_date'=>gmdate('Y-m-d'),'end_date'=>gmdate('Y-m-d',time()+86400*100)]
        ])['seasons'][0]['id'];
        $home=$this->api($s,'/api/teams',['team_code'=>'HOME','season_id'=>$season,'name'=>'Home team',
            'captain_name'=>'Confidential'])['team']['id'];
        if (getenv('FORMLOGIC_TEST_REPEAT_WRITES')==='1') {
            $away=$this->api($s,'/api/teams',['team_code'=>'AWAY','season_id'=>$season,'name'=>'Away team',
                'captain_name'=>'Confidential'])['team']['id'];
            self::assertNotSame($home,$away);
        } else {
            // The released guest can reuse its first row ID on a second teams POST.
            // Exercise reads of an existing league. No approval or fixture is seeded.
            $away='away-team';
            $this->seed($s,"INSERT INTO teams(id,team_code,season_id,name,created_at,updated_at)
                VALUES(?,'AWAY',?,'Away team',?,?)",[$away,$season,$day,$day]);
        }
        $this->api($s,'/api/fixtures',['fixture_code'=>'FX-01','season_id'=>$season,'round_number'=>1,
            'match_date'=>$day,'start_time'=>'19:00','lane_pair'=>'Lanes 1-2','home_team_id'=>$home,'away_team_id'=>$away]);
        $this->api($t,'/api/setup',['club_name'=>self::SITE,'default_sport'=>'other','default_starting_slots'=>3,
            'default_reserve_slots'=>2,'distance_unit'=>'km','currency'=>'AUD','date_format'=>'DD/MM/YYYY','version'=>1]);
        $team=$this->api($t,'/api/teams',['team_code'=>'HOME','name'=>'Home team','sport_code'=>'other',
            'starting_slots'=>3,'reserve_slots'=>2])['team']['id'];
        $this->api($t,'/api/fixtures',['fixture_code'=>'FIX-01','team_id'=>$team,'round_label'=>'Round 1',
            'opponent'=>'Away team','fixture_date'=>$day,'kickoff_time'=>'19:00','meet_time'=>'18:00',
            'venue_name'=>'Confidential','is_home'=>true,'starting_slots'=>3,'reserve_slots'=>2]);
        [$facts,$read]=$this->verify('C229',['fixture_ref','team_ref','start_at']);
        self::assertSame($day.'T19:00:00.000000Z',$facts['start_at']['utc']);
        self::assertNotSame($home,$facts['team_ref']);
        $this->seed($s,"UPDATE fixtures SET has_dispute=1 WHERE is_demo=0");
        $this->denied('stale_record',$read);
    }
}
