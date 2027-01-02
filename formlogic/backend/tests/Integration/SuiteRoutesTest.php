<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\{AppUserService, FileStorageService, PlanService, SoftnPackCatalog};
use FormLogic\Services\Suites\{SuiteCatalogue, SuiteFailure, SuiteRoutes, SuiteStore, SuiteJobs, SuitePlanner, SuiteWorker, SuiteHome};
use FormLogic\Tests\Suites\SuitePackFixture;
use FormLogic\Services\Workspace\{MiningContract, WorkspaceService};
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Real suite queue, pack imports and guest APIs on disposable MySQL and SQLite.
 */
final class SuiteRoutesTest extends TestCase
{
    use SpecialistFixture { setUp as private prepare; }

    private array $previous=[];
    private WorkspaceService $host;
    private SuiteRoutes $routes;
    private string $suite;
    private string $business;
    private array $appsById=[];

    protected function setUp(): void
    {
        if (!getenv('WORKSPACE_TEST_ROOT')) {
            self::markTestSkipped('Use scripts/test-workspace.py with the reviewed catalogue.');
        }
        $this->prepare();
        foreach (['SUITES_REVIEW_INBOX','SUITES_EXTRA_LOOKUPS'] as $key) {
            $this->previous[$key]=$_ENV[$key]??null;
            $_ENV[$key]='0';
        }
        foreach (['SUITES_INSTALL','SUITES_DELIVERY','WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS','WORKSPACE_CONNECTION_EPOCH'] as $key) {
            $this->previous[$key]=$_ENV[$key]??null;
            $_ENV[$key]=$key==='WORKSPACE_CONNECTION_EPOCH'?bin2hex(random_bytes(12)):'1';
        }
        $this->host=new WorkspaceService($this->mysql,$this->native,new AppUserService($this->mysql));
        $this->routes=new SuiteRoutes($this->mysql,$this->host,$this->native);
    }

    protected function tearDown(): void
    {
        foreach ($this->previous as $key=>$value) {
            if ($value===null) unset($_ENV[$key]); else $_ENV[$key]=$value;
        }
    }

    private function guest(int $n): string
    {
        $base=getenv('WORKSPACE_TEST_PACKS');
        $src="$base/FL-$n/pack";
        $meta=json_decode(file_get_contents("$src/pack.json"),true,32,JSON_THROW_ON_ERROR);
        $slug=$meta['slug'];
        self::assertSame(SuiteCatalogue::release()['apps']["FL-$n"]['slug'],$slug);
        $dest="$this->tmp/packs-$n/$slug";
        if (!is_dir($dest)) {
            mkdir($dest,0700,true);
            foreach (['pack.json','install.json',$meta['softnArchive']] as $file) self::assertTrue(copy("$src/$file","$dest/$file"));
        }
        $catalog=new SoftnPackCatalog("$this->tmp/packs-$n");
        $options=isset($this->appsById["FL-$n"])?['copyId'=>bin2hex(random_bytes(16))]:[];
        $bundle=$this->pack->importPack($catalog->openInstall($slug,'softn_only',null,$options),$this->user,approvedConnectorGrants:[]);
        $app=$bundle['apps'][0]['id'];
        $this->appsById["FL-$n"] ??= $app;
        $this->api($app,'/api/bootstrap');
        return $app;
    }

    private SuitePlanner $planner;
    private SuiteJobs $jobs;
    private SuiteWorker $worker;
    private SuiteHome $home;

    private function recordSuite(): string
    {
        $input = ['selections'=>['S12'],'siteId'=>'Site A','instanceKey'=>bin2hex(random_bytes(8))];
        if ($this->appsById) $input += ['businessId'=>$this->business,'bindings'=>$this->appsById];
        else $input['businessName']='Fleet';
        $plan = $this->planner->plan($this->user,$input);
        self::assertSame([],$plan['blockers']);
        self::assertCount(9,$plan['connections']);
        $id = $this->complete($plan);
        $home = $this->home->show($this->user,$id);
        self::assertCount(5,$home['apps']);
        self::assertCount(9,$home['connections']);
        $this->business=$home['businessId'];
        $this->appsById=$home['bindings'];
        return $id;
    }

    private function complete(array $plan): string
    {
        $job = $this->jobs->enqueue($this->user,$plan['planId'],$plan['digest'],$plan['planId']);
        $this->worker->run();
        $result = $this->jobs->status($this->user,$job['jobId']);
        self::assertSame($result['total'],$result['completed'],json_encode($result));
        return $result['installationId'];
    }

    private function decision(array $input): array
    {
        return $this->routes->review($this->suite,$this->user,['decisions'=>[$input+['revision'=>1]]])['results'][0];
    }

    private function connect(string $id,string $source,string $target,array $options=[]): array
    {
        $d=SuiteRoutes::descriptor($id);
        $recipe=MiningContract::recipe($d['recipe']);
        $selection=array_intersect_key($recipe,['fields'=>1,'targetFields'=>1]);
        if ($id==='C153') $selection['fields']=array_values(array_diff($selection['fields'],['location_ref']));
        $in=$options+['routeId'=>$id,'reference'=>$source,'target'=>$target,'selection'=>$selection,'expiresAt'=>time()+1800];
        if ($d['consent']) $in[$d['consent']]=true;
        $preview=$this->decision(['operation'=>'preview']+$in);
        self::assertTrue($preview['success'],$id.' '.json_encode($preview));
        $digest=$preview['preview']['digest'];
        $accept=$in+['operation'=>'activate','enrol'=>true];
        if ($id==='C153') {
            self::assertSame('stale_revision',$this->decision(['revision'=>2]+$accept)['code']);
            self::assertSame('stale_preview',$this->decision(['confirm'=>'wrong']+$accept)['code']);
            self::assertSame('suite_scope_changed',$this->decision(['destination'=>$this->appsById['FL-117'],'confirm'=>$digest]+$accept)['code']);
            $grants=$this->db->prepare('SELECT COUNT(*) FROM workspace_grants WHERE actor=?');
            $grants->execute([$this->user]);
            self::assertSame(0,(int)$grants->fetchColumn());
        }
        $active=$this->decision($accept+['confirm'=>$digest]);
        self::assertTrue($active['success'],json_encode($active));
        $ctx=['link'=>$active['linkId'],'revision'=>$active['linkRevision']];
        if ($recipe['actions']) {
            $this->host->run($this->appsById[$d['source']],$this->user,$ctx+['operation'=>'enable','confirm'=>$digest]);
        }
        return $ctx;
    }

    private function view(string $app, array $ctx): array
    {
        return $this->host->run($app,$this->user,$ctx+['operation'=>'inspect']);
    }

    public function testHireReservationAndDamagedReturnThroughSuite(): void
    {
        $this->bootInstaller();
        $plan = $this->planner->plan($this->user,[
            'businessName'=>'Drill hire','siteId'=>'West','selections'=>['S01','S01-M01'],
        ]);
        self::assertSame([],$plan['blockers']);
        $this->suite = $this->complete($plan);
        $home = $this->home->show($this->user,$this->suite);
        $this->appsById = $home['bindings'];
        $routes = array_column($home['connections'],null,'id');
        foreach (['C002','C003','C005'] as $id) {
            self::assertSame('blocked',$routes[$id]['state']);
            self::assertFalse($routes[$id]['enabled']);
        }
        ['FL-001'=>$hire,'FL-002'=>$party]=$this->appsById;
        $this->api($hire,'/api/setup',['depot_name'=>'West','currency'=>'AUD']);
        $this->api($party,'/api/setup',['business_name'=>'West','currency'=>'AUD','turnaround_days'=>1]);
        $drills=$this->api($hire,'/api/assets',['sku'=>'DEP-01','name'=>'Drill','tracking_mode'=>'bulk',
            'total_qty'=>3,'quantity_unit'=>'each','daily_rate_cents'=>0])['asset']['id'];
        $component=$this->api($party,'/api/components',['sku'=>'PART-01','name'=>'Set-up drill','total_qty'=>3,
            'daily_rate_cents'=>0,'quantity_unit'=>'each'])['component']['id'];
        $kit=$this->api($party,'/api/kits',['code'=>'KIT-01','name'=>'Display build','guest_capacity'=>30,
            'package_price_cents'=>10000,'items'=>[['component_id'=>$component,'qty_required'=>3]]])['kit']['id'];
        $reservation=$this->api($party,'/api/reservations',['event_name'=>'Show','customer_name'=>'Test guest',
            'customer_contact'=>'Synthetic contact','delivery_date'=>'2030-10-05','event_date'=>'2030-10-06',
            'collection_date'=>'2030-10-07','kits'=>[['kit_id'=>$kit,'qty'=>1]]])['reservation']['id'];
        $this->api($party,"/api/reservations/$reservation/confirm",[]);
        $ctx=$this->connect('C004',"$reservation/$component",(string)$drills,['confirmedSite'=>true,'zone'=>'Australia/Sydney']);
        $ctx+=['confirm'=>$this->view($party,$ctx)['state']['token']];
        $op=fn($app,$action)=>$this->host->run($app,$this->user,['operation'=>$action]+$ctx);
        self::assertSame('review',$op($party,'propose')['status']);
        self::assertSame('review',$op($party,'propose')['status']);
        $this->denied('approval_required',fn()=>$op($hire,'reserve'));
        self::assertSame('accepted',$op($hire,'approve')['status']);
        $event=$op($hire,'reserve');
        self::assertSame('delivered',$event['status']);
        self::assertSame($event,$op($hire,'reserve'));
        $booking=$this->api($hire,'/api/bookings/'.$event['receipt'])['booking'];
        $who=['appId'=>$hire,'userId'=>$this->user,'roleId'=>'owner'];
        $call=function(string $method,string $path,?array $body=null,string $query='') use ($hire,$who) {
            $response=$this->native->containerRequest($hire,[
                'method'=>$method,'path'=>'/api/'.$path,'query'=>$query,
                'headers'=>(object)['content-type'=>'application/json','idempotency-key'=>bin2hex(random_bytes(12))],
                'bodyBase64'=>$body===null?'':base64_encode(json_encode($body,JSON_THROW_ON_ERROR)),
            ],$who+['authenticated'=>true,'userRole'=>'owner','formlogic'=>$who],1);
            $text=base64_decode($response['bodyBase64']);
            self::assertSame(200,$response['status'],substr($text,0,120));
            return json_decode($text,true,64,JSON_THROW_ON_ERROR);
        };
        $path='bookings/'.$event['receipt'];
        $call('PATCH',$path,['status'=>'active','version'=>$booking['version']]);
        $line=['booking_line_id'=>$booking['lines'][0]['id']];
        $this->api($hire,"/api/$path/returns",['lines'=>[$line+['qty_returned'=>2,'return_condition'=>'good']]]);
        $check=fn()=>$call('GET','availability',null,'start_date=2030-10-05&end_date=2030-10-07')['items'][0]['available_qty'];
        self::assertSame(2,$check());
        $this->api($hire,"/api/$path/returns",['lines'=>[$line+['qty_returned'=>1,'return_condition'=>'damaged',
            'placed_in_maintenance'=>true,'inspector_notes'=>'Damaged casing']]]);
        self::assertSame(2,$check());
        self::assertFalse($this->home->show($this->user,$this->suite)['fullyConnected']);
    }

    public function testHireUsesExistingRegisterWithoutSerialOrAutomaticRepair(): void
    {
        $this->bootInstaller(false);
        $register=$this->install('243');
        $this->api($register,'/api/setup',['organisation_name'=>'Depot','default_site_name'=>'West',
            'default_location_code'=>'W01','asset_prefix'=>'DRL','currency'=>'AUD','default_unit'=>'unit']);
        $loc=$this->api($register,'/api/locations',['location_code'=>'W01','name'=>'West yard','site_name'=>'West'])['location']['id'];
        $ref=$this->api($register,'/api/assets',['asset_code'=>'DRL-003','name'=>'Drill','category'=>'Tools',
            'location_id'=>$loc,'serial_number'=>'SECRET-00123','purchase_price_cents'=>333333,'notes'=>'Restricted notes'])['asset']['id'];
        $input=['businessName'=>'Existing register','siteId'=>'West','selections'=>['S01']];
        $first=$this->planner->plan($this->user,$input);
        self::assertSame('choose',array_column($first['apps'],null,'id')['FL-243']['action']);
        $plan=$this->planner->plan($this->user,['bindings'=>['FL-243'=>$register]]+$input);
        self::assertSame([],$plan['blockers']);
        self::assertSame('reuse',array_column($plan['apps'],null,'id')['FL-243']['action']);
        $this->suite=$this->complete($plan);
        $this->appsById=$this->home->show($this->user,$this->suite)['bindings'];
        self::assertSame($register,$this->appsById['FL-243']);
        $hire=$this->appsById['FL-001'];
        $this->api($hire,'/api/setup',['depot_name'=>'West','currency'=>'AUD']);
        $item=$this->api($hire,'/api/assets',['sku'=>'DRL-003','name'=>'Fleet item','category'=>'Tools','tracking_mode'=>'bulk',
            'total_qty'=>1,'quantity_unit'=>'each','daily_rate_cents'=>2500])['asset']['id'];
        $choices=$this->host->run($register,$this->user,['operation'=>'choices','recipe'=>'C001','instance'=>$hire,
            'business'=>$this->home->show($this->user,$this->suite)['businessId']]);
        self::assertSame([(string)$item],array_column($choices['rows'],'id'));
        $ctx=$this->connect('C001',(string)$ref,(string)$item);
        $view=$this->view($hire,$ctx);
        self::assertArrayHasKey('asset_ref',$view['state']['reference']);
        self::assertArrayNotHasKey('serial_no',$view['state']['reference']);
        self::assertDoesNotMatchRegularExpression('/SECRET-00123|Restricted notes|333333/',json_encode($view));
        $rows=array_column($this->home->show($this->user,$this->suite)['connections'],null,'id');
        self::assertTrue($rows['C001']['enabled']);
        self::assertFalse($rows['C002']['enabled']);
        self::assertFalse($rows['C003']['enabled']);
        self::assertStringContainsString('assessment',$rows['C002']['limit']);
        self::assertStringContainsString('finance',$rows['C003']['limit']);
    }

    public function testSalonCancellationCannotOverrideAnIndependentRental(): void
    {
        $this->bootInstaller(false);
        $this->suite=$this->complete($this->planner->plan($this->user,[
            'businessName'=>'West salon','siteId'=>'West','selections'=>['S16']]));
        $home=fn()=>$this->home->show($this->user,$this->suite);
        $this->appsById=$home()['bindings'];
        self::assertCount(5,$this->appsById);
        foreach ($this->appsById as $app) $this->api($app,'/api/bootstrap');
        ['FL-151'=>$barber,'FL-158'=>$rental]=$this->appsById;
        $day=gmdate('Y-m-d',time()+30*86400);
        // Only synthetic starting data is seeded. Cancellations, releases, rebooking,
        // authorisations and all cross-app reads use the installed runtime.
        $this->seed($barber,"UPDATE settings SET setup_completed=1, shop_name='West'");
        $this->seed($rental,"UPDATE settings SET setup_completed=1, studio_name='West'");
        $this->seed($barber,"INSERT INTO barbers (id,barber_code,display_name) VALUES ('worker','W','Private')");
        $this->seed($barber,"INSERT INTO chairs (id,chair_code,chair_name) VALUES ('chair','Ch-02','Private')");
        $this->seed($rental,"INSERT INTO spaces (id,space_code,name,space_type,created_at,updated_at)
            VALUES ('space','Ch-02','Private','styling_chair','T','T')");
        $this->seed($rental,"INSERT INTO renters (id,renter_code,full_name,created_at,updated_at)
            VALUES ('renter','R','Private','T','T')");
        $this->seed($rental,"INSERT INTO agreements (id,agreement_code,space_id,renter_id,title,start_date,end_date,created_at,updated_at)
            VALUES ('agreement','AG','space','renter','Private','2000-01-01','2091-01-01','T','T')");
        $this->seed($rental,"INSERT INTO blocks (id,block_code,agreement_id,space_id,renter_id,block_date,status,created_at,updated_at)
            VALUES ('block','B','agreement','space','renter',?,'booked','T','T')",[$day]);
        $this->seed($barber,"INSERT INTO appointments (id,appointment_code,service_date,start_time,customer_name,service_name,barber_id,chair_id)
            VALUES ('appointment','A',?,'11:30','Private','Cut','worker','chair')",[$day]);
        $labels=fn()=>array_column($home()['upcoming'],'label');
        self::assertContains('Barber appointment',$labels());
        $this->api($barber,'/api/appointments/appointment/cancel',['version'=>1]);
        self::assertSame(['Space reserved'],$labels());
        $options=['zone'=>'Australia/Sydney','confirmedSite'=>true,'checkPeriodConfirmed'=>true];
        $recipe=MiningContract::recipe('C209');
        $preview=$this->decision(['operation'=>'preview','routeId'=>'C209','reference'=>'block','target'=>'chair',
            'selection'=>array_intersect_key($recipe,['fields'=>1,'targetFields'=>1]),'expiresAt'=>time()+1800]+$options);
        self::assertFalse($preview['success']);
        self::assertSame('mapping_missing',$preview['code']);
        self::assertSame(0,(int)$this->db->query("SELECT COUNT(*) FROM workspace_links WHERE recipe='C209'")->fetchColumn());
        $this->api($rental,'/api/blocks/block/release',['version'=>1]);
        self::assertSame([],$labels());
        $ctx=$this->connect('C209','block','chair',$options);
        $record=$this->view($barber,$ctx)['state']['references'][0];
        self::assertSame('released',$record['availability_code']);
        self::assertStringNotContainsString('Private',json_encode($record,JSON_THROW_ON_ERROR));
        self::assertSame($record,$this->view($barber,$ctx)['state']['references'][0]);
        $this->api($rental,'/api/blocks/block/reopen',['version'=>2]);
        self::assertSame(['Space reserved'],$labels());
        $this->denied('mapping_missing',fn()=>$this->view($barber,$ctx));
        self::assertSame(['cancelled'],$this->native->withDatabase($barber,
            static fn(PDO $db)=>$db->query('SELECT status FROM appointments')->fetchAll(PDO::FETCH_COLUMN),true));
    }

    public function testConferenceSessionAndHallClosureUseActualGuestRecords(): void
    {
        $this->bootInstaller(false);
        $selections=['S20','S19-M04'];
        $other=array_diff(array_keys(SuiteCatalogue::select($selections)['apps']), ['FL-188','FL-195','FL-219']);
        $plan=$this->planner->plan($this->user,['businessName'=>'Conference','siteId'=>'West',
            'selections'=>$selections,'exclude'=>array_values($other),'acknowledgeCustom'=>true]);
        self::assertSame([],$plan['blockers']);
        $this->suite=$this->complete($plan);
        $home=$this->home->show($this->user,$this->suite);
        $this->appsById=$home['bindings'];
        ['FL-188'=>$hall,'FL-195'=>$conference,'FL-219'=>$av]=$this->appsById;
        $this->api($hall,'/api/setup',['version'=>1,'hall_name'=>'West','hall_address'=>'West','term_label'=>'Quarter 1',
            'default_term_weeks'=>10,'default_regular_groups_target'=>8,'default_notice_days'=>7,
            'duration_unit'=>'hr_min','currency'=>'AUD','date_format'=>'DD/MM/YYYY','default_hourly_rate_cents'=>0]);
        $space=$this->api($hall,'/api/spaces',['space_code'=>'MAIN','name'=>'Hall','capacity_people'=>90,
            'hourly_rate_cents'=>0,'bond_cents'=>0])['space']['id'];
        $date=gmdate('Y-m-d',time()+86400*90);
        $closure=$this->api($hall,'/api/closures',['space_id'=>$space,'closure_code'=>'CL-1','title'=>'Repairs',
            'closure_date'=>$date,'start_time'=>'14:00','end_time'=>'15:00','reason'=>'Restricted maintenance note'])['closure']['id'];
        $this->api($conference,'/api/setup',['conference_name'=>'Summit','edition_label'=>'Next','venue_name'=>'West',
            'conference_start_date'=>$date,'conference_end_date'=>gmdate('Y-m-d',time()+86400*91),
            'default_tracks_csv'=>'Engineering, Design','default_session_length_min'=>45,'lightning_length_min'=>15,
            'workshop_length_min'=>90,'changeover_buffer_min'=>15,'reviews_per_submission'=>2,
            'duration_unit'=>'min','currency'=>'AUD','date_format'=>'DD/MM/YYYY','load_demo'=>false]);
        $track=$this->api($conference,'/api/tracks')['tracks'][0]['id'];
        $room=$this->api($conference,'/api/rooms',['room_code'=>'MAIN','name'=>'Hall','capacity_seats'=>90,
            'stage_access_code'=>'SECRET-123','hire_cost_cents'=>0])['room']['id'];
        $session=$this->api($conference,'/api/sessions',['session_code'=>'SESSION-1','track_id'=>$track,
            'room_id'=>$room,'title'=>'Design panel','session_format'=>'talk','session_date'=>$date,
            'start_time'=>'10:00','end_time'=>'10:45'])['session']['id'];
        $this->api($av,'/api/setup',['org_name'=>'Event support','building_site'=>'West',
            'default_rooms_csv'=>'Main meeting room','default_checklist_csv'=>'Screen, Audio','lead_check_minutes'=>30,
            'response_sla_minutes'=>15,'cable_length_unit'=>'m','currency'=>'AUD','date_format'=>'DD/MM/YYYY',
            'default_support_rate_cents'=>0,'default_loaner_fee_cents'=>0,'load_demo'=>false]);
        $avRoom=$this->api($av,'/api/bootstrap')['rooms'][0]['id'];
        $options=['confirmedSite'=>true,'zone'=>'Australia/Sydney'];
        $ctxClosure=$this->connect('C415',$closure,$room,$options);
        $card=$this->view($conference,$ctxClosure)['state']['references'][0];
        self::assertEqualsCanonicalizing(['room_ref','start_at','end_at'],array_keys($card));
        self::assertStringNotContainsString('Restricted maintenance note',json_encode($card));
        self::assertSame(3600,strtotime($card['end_at']['utc'])-strtotime($card['start_at']['utc']));
        $choices=fn()=>$this->host->run($conference,$this->user,['operation'=>'choices','instance'=>$conference,
            'recipe'=>'C246','business'=>$home['businessId']])['rows'];
        self::assertSame([],$choices());
        $this->api($conference,"/api/sessions/$session/publish",[]);
        self::assertSame([$session],array_column($choices(),'id'));
        $ctx=$this->connect('C246',$session,$avRoom,$options);
        $run=fn($app,$op,$input=[])=>$this->host->run($app,$this->user,['operation'=>$op]+$ctx+$input);
        $run($conference,'propose',['confirm'=>$this->view($conference,$ctx)['digest']]);
        $review=$this->view($av,$ctx)['state'];
        self::assertStringNotContainsString('SECRET-123',json_encode($review));
        $run($av,'acknowledge',['confirm'=>$review['decisionToken']]);
        $check=fn()=>$this->view($av,$ctx)['state']['avSession'];
        $run($av,'prepare_av',['confirm'=>$check()['token'],'title'=>'Design panel','organiser_name'=>'Local organiser',
            'conferencing_platform'=>'No conference','attendee_count'=>4]);
        $draft=$check();
        self::assertSame('09:30',$draft['prep_check_time']);
        self::assertSame('10:45',$draft['end_time']);
        $book=['confirm'=>$draft['token']];
        $receipt=$run($av,'book_av',$book);
        self::assertSame('delivered',$receipt['status']);
        self::assertSame($receipt,$run($av,'book_av',$book));
        self::assertCount(1,$this->api($av,'/api/bootstrap')['events']);
        $this->api($hall,"/api/closures/$closure/lift",[]);
        $this->denied('mapping_missing',fn()=>$this->view($conference,$ctxClosure));
    }

    public function testSmallBusinessEstimateIsImmutableAndFinanceStaysManual(): void
    {
        $this->bootInstaller(false);
        $plan=$this->planner->plan($this->user,[
            'businessName'=>'Studio','siteId'=>'West','selections'=>['S25'],
        ]);
        self::assertSame([],$plan['blockers']);
        $this->suite=$this->complete($plan);
        $home=$this->home->show($this->user,$this->suite);
        ['FL-242'=>$quotes,'FL-250'=>$costs]=$home['bindings'];
        self::assertSame('blocked',array_column($home['connections'],null,'id')['C294']['state']);
        $this->api($quotes,'/api/setup',['business_name'=>'Studio','currency'=>'AUD','date_format'=>'DD/MM/YYYY',
            'quantity_unit'=>'each','tax_rate_bps'=>1000,'default_validity_days'=>30,
            'default_deposit_pct'=>25,'quote_prefix'=>'WEST']);
        $this->api($costs,'/api/setup',['business_name'=>'Studio','currency'=>'AUD','date_format'=>'DD/MM/YYYY',
            'cost_categories'=>['Labour','Materials'],'labour_rates'=>[['role'=>'Lead','rate_cents_per_hour'=>10000]],
            'default_labour_rate_cents'=>10000,'target_margin_pct'=>32,'setup_completed'=>true]);
        $expire=gmdate('Y-m-d',time()+86400*30);
        $id=$this->api($quotes,'/api/quotes',['quote_code'=>'WEST-001','title'=>'Install shelving',
            'customer_name'=>'Example','valid_until'=>$expire])['quote']['id'];
        $version=$this->api($quotes,'/api/versions',['quote_id'=>$id,'version_code'=>'WEST-V1','label'=>'First',
            'issued_date'=>gmdate('Y-m-d'),'valid_until'=>$expire,'tax_rate_bps'=>1000])['version']['id'];
        $package=$this->api($quotes,'/api/packages',['version_id'=>$version,'package_code'=>'WEST-STD',
            'tier_name'=>'Standard','inclusions_text'=>'Supply and install','base_price_cents'=>50000,
            'cost_price_cents'=>28000,'is_recommended'=>true])['package']['id'];
        $this->api($quotes,"/api/quotes/$id/send",[]);
        $accepted=$this->api($quotes,"/api/quotes/$id/accept",['version_id'=>$version,'package_id'=>$package,
            'options'=>[],'accepted_by_name'=>'Example'])['quote'];
        self::assertSame(55000,$accepted['accepted_total_cents']);
        self::assertSame(50000,$accepted['accepted_subtotal_cents']);
        self::assertSame(0,$this->native->withDatabase($costs,static fn(PDO $db)=>
            (int)$db->query("SELECT COUNT(*) FROM jobs")->fetchColumn(),true));
        // Separate user action with a synthetic amount. No authority to post via C294.
        $job=$this->api($costs,'/api/jobs',['job_code'=>'JOB-01','title'=>'Shelving','customer_name'=>'Example',
            'accepted_estimate_cents'=>50000,'invoice_status'=>'unpaid','profit_benchmark_tag'=>'shelves'])['data']['id'];
        $this->api($costs,'/api/cost-lines',['job_id'=>$job,'line_code'=>'CST-1','category'=>'Materials',
            'description'=>'Panels','incurred_date'=>gmdate('Y-m-d'),'actual_qty'=>3,'unit'=>'each','unit_cost_cents'=>10000]);
        $this->api($costs,'/api/extras',['job_id'=>$job,'extra_code'=>'EXT-1','title'=>'Additional shelf',
            'qty'=>1,'unit'=>'lot','amount_cents'=>20000,'estimated_extra_cost_cents'=>10000,'proposed_date'=>gmdate('Y-m-d')]);
        $profit=$this->api($costs,"/api/jobs/$job/profitability")['data'];
        self::assertSame(0,$profit['approved_extras_cents']);
        self::assertSame(20000,$profit['gross_profit_cents']);
        $new=$this->api($costs,"/api/jobs/$job/clone-estimate-from-actuals",[
            'job_code'=>'JOB-02','title'=>'Next estimate','customer_name'=>'Future','accepted_estimate_cents'=>65000])['data'];
        self::assertSame($job,$new['job']['reused_from_job_id']);
        self::assertCount(1,$new['estimates']);
        $snapshot=$this->api($quotes,"/api/quotes/$id")['quote'];
        self::assertSame($accepted['accepted_total_cents'],$snapshot['accepted_total_cents']);
        self::assertSame($version,$snapshot['accepted_version_id']);
        $home=$this->home->show($this->user,$this->suite);
        self::assertSame(1,$home['tiles'][1]['value']);
        self::assertFalse($home['fullyConnected']);
    }

    private function bootInstaller(bool $private=true): void
    {
        $plans=new PlanService($this->mysql,new FileStorageService(['storagePath'=>"$this->tmp/uploads"]),[]);
        $store=new SuiteStore($this->mysql,$plans);
        $importer=SuitePackFixture::importer($this->mysql,$this->pack,$plans,$this->native,$private);
        $this->planner=new SuitePlanner($store,$importer);
        $this->jobs=new SuiteJobs($store,$this->planner);
        $this->worker=new SuiteWorker($store,$importer,$this->routes);
        $this->home=new SuiteHome($store,$this->routes,$this->jobs,new AppUserService($this->mysql),$this->native);
    }

    public function testOwnerReviewCurrentMappingsAndRecovery(): void
    {
        $this->bootInstaller();
        $this->suite=$this->recordSuite();
        foreach ($this->appsById as $app) $this->api($app,'/api/bootstrap');
        ['FL-243'=>$register,'FL-111'=>$shift,'FL-113'=>$plant,'FL-117'=>$standby,'FL-116'=>$road]=$this->appsById;
        $other=$this->guest(113);
        $this->api($register,'/api/setup',['organisation_name'=>'Fixture','default_site_name'=>'Site A',
            'default_location_code'=>'NORTH','asset_prefix'=>'CAT','currency'=>'AUD','default_unit'=>'unit']);
        $loc=$this->api($register,'/api/locations',['location_code'=>'NORTH','name'=>'North yard','site_name'=>'Site A'])['location']['id'];
        $code='CAT-793F-04';
        $ref=$this->api($register,'/api/assets',['asset_code'=>$code,'name'=>'Truck','category'=>'Plant','location_id'=>$loc])['asset']['id'];
        $this->api($shift,'/api/setup',['version'=>1,'site_name'=>'Site A','site_code'=>'ACT-1',
            'initial_areas'=>[['area_code'=>'PIT-N','name'=>'North pit','zone_type'=>'pit']]]);
        $area=$this->native->withDatabase($shift,fn(PDO $db)=>$db->query("SELECT id FROM areas WHERE area_code='PIT-N'")->fetchColumn());
        foreach ([$plant=>'Site A',$other=>'Site B'] as $app=>$site) {
            $this->api($app,'/api/setup',['version'=>1,'business_name'=>'Plant','site_name'=>$site,'currency'=>'AUD']);
            $machines[$app]=$this->api($app,'/api/machines',['machine_code'=>$code,'name'=>'Truck','smu_hours'=>110])['machine']['id'];
        }
        $machine=$machines[$plant];
        $day=$this->api($shift,'/api/shifts',['shift_code'=>'TEST-D','shift_date'=>'2026-04-10','shift_type'=>'day',
            'crew_name'=>'Crew A','supervisor_name'=>'Alex','start_time'=>'06:00','end_time'=>'18:00'])['shift'];
        $action=$this->api($shift,'/api/actions',['shift_id'=>$day['id'],'area_id'=>$area,'title'=>'Inspect drive bearing',
            'equipment_tag'=>$code,'category'=>'mechanical','priority'=>'critical','original_owner_name'=>'Alex',
            'raised_by'=>'Alex','due_date'=>'2026-04-12'])['action'];
        $entry=$this->api($shift,'/api/entries',['shift_id'=>$day['id'],'area_id'=>$area,'entry_type'=>'equipment_status',
            'severity'=>'critical','equipment_tag'=>$code,'equipment_status'=>'restricted','title'=>'Check bearing',
            'details'=>'Recorded in shift','logged_by'=>'Alex'])['entry']['id'];
        $this->api($standby,'/api/setup',['version'=>1,'site_name'=>'Site A','site_code'=>'ACT-1','currency'=>'AUD']);
        $asset=$this->api($standby,'/api/assets',['asset_code'=>$code,'name'=>'Haul truck','fleet_class'=>'haul_truck',
            'circuit_area'=>'North pit','owner_contractor'=>'Test crew'])['asset']['id'];
        $this->api($road,'/api/setup',['version'=>1,'site_name'=>'Site A','currency'=>'AUD']);
        // A mine keeps no roads until somebody enters them.
        $roadId=$this->api($road,'/api/roads',['road_code'=>'HR-NORTH','road_name'=>'North haul road','length_metres'=>4800])['road']['id'];
        $this->section=$this->api($road,'/api/sections',['road_id'=>$roadId,'section_code'=>'SEC-N1','section_name'=>'North exit ramp',
            'chainage_start_m'=>0,'chainage_end_m'=>1600,'target_grade_pct_tenths'=>100,'review_category'=>'corrugations'])['section']['id'];
        self::assertCount(9,$this->routes->routes($this->suite,$this->user));
        try {
            $this->routes->routes($this->suite,'other-account');
            self::fail('Cross-owner route disclosure');
        } catch (SuiteFailure $e) { self::assertSame(404,$e->getCode()); }
        $link=$this->connect('C153',$ref,$entry);
        $view=$this->view($shift,$link)['state']['reference'];
        self::assertSame(['asset_ref','plant_code','site_ref'],array_keys($view));
        $health=fn()=>array_column($this->routes->routes($this->suite,$this->user),null,'id');
        self::assertSame(array_keys($view),$health()['C153']['grantedFields']);
        $this->previous['SUITES_ROLLOUT']=$_ENV['SUITES_ROLLOUT']??null;
        $_ENV['SUITES_ROLLOUT']='paused';
        $this->denied('suite_rollout_restricted',fn()=>$this->view($shift,$link));
        self::assertSame('suite_rollout_restricted',$health()['C153']['reason']);
        unset($_ENV['SUITES_ROLLOUT']);
        self::assertSame($view,$this->view($shift,$link)['state']['reference']);
        $switch=$this->db->prepare('UPDATE suite_releases SET state=? WHERE id=?');
        $switch->execute(['suspended',SuiteCatalogue::DIGEST]);
        $this->denied('release_not_reviewed',fn()=>$this->view($shift,$link));
        self::assertFalse($health()['C153']['ready']);
        self::assertSame('release_not_reviewed',$this->decision(['routeId'=>'C153','operation'=>'preview'])['code']);
        $switch->execute(['reviewed',SuiteCatalogue::DIGEST]);
        $bad=['operation'=>'preview','recipe'=>'C154','destination'=>$other,'business'=>$this->business,
            'reference'=>$ref,'target'=>$machines[$other]];
        $this->denied('cross_site',fn()=>$this->host->run($register,$this->user,$bad));
        $machineLink=$this->connect('C154',$ref,$machine);
        self::assertArrayNotHasKey('model_code',$this->view($plant,$machineLink)['state']['reference']);
        self::assertSame($code,$this->view($standby,$this->connect('C155',$ref,$asset))['state']['reference']['plant_code']);
        $this->lookups($shift,$entry,$road,$plant,$machine,$standby,$asset);
        $this->assessment($shift,$plant,$machine,$action,$day);
        self::assertSame(['action_ref','section_ref','origin_shift_ref'],$health()['C159']['grantedFields']);
        $this->sharedLink($shift,$link);
    }

    private function lookups(string $shift,string $entry,string $road,string $plant,string $machine,string $standby,string $asset): void
    {
        $reason=$this->api($standby,'/api/reasons',['reason_code'=>'MECH-ALT','name'=>'Mechanical','category'=>'mechanical',
            'default_event_type'=>'unplanned_delay'])['reason']['id'];
        $this->api($standby,'/api/shifts',['shift_code'=>'TEST-D','shift_date'=>'2026-04-10','shift_type'=>'day',
            'crew_name'=>'Crew A','supervisor_name'=>'Alex','start_at'=>'2026-04-10T06:00Z','end_at'=>'2026-04-10T18:00Z']);
        foreach ([['09:00','09:30'],['09:10','09:40']] as [$from,$to]) {
            $this->api($standby,'/api/events',['asset_id'=>$asset,'primary_reason_id'=>$reason,
                'start_at'=>'2026-04-10T'.$from.'Z','end_at'=>'2026-04-10T'.$to.'Z','event_type'=>'unplanned_delay','notes'=>'No details shared']);
        }
        $summary=$this->view($shift,$this->connect('C158',$asset,$entry))['state'];
        self::assertSame(40,$summary['downtimeMinutes']);
        self::assertStringNotContainsString('No details shared',json_encode($summary));
        $component=$this->api($plant,'/api/components',['serial_number'=>'REGISTER-ENG001','family'=>'Engine','part_number'=>'3516B'])['component']['id'];
        $fit=$this->api($plant,'/api/fitments',['component_id'=>$component,'machine_id'=>$machine,
            'position'=>'Engine','fitted_at'=>'2026-04-01','fitted_smu'=>110])['fitment']['id'];
        $components=$this->connect('C371',$machine,$asset);
        self::assertSame(['asset_ref','component_ref'],array_keys($this->view($standby,$components)['state']['references'][0]));
        $this->api($plant,"/api/fitments/$fit/remove",['removed_at'=>'2026-04-10','removed_smu'=>160,
            'removal_reason'=>'scheduled_life','next_status'=>'core']);
        $this->denied('mapping_changed',fn()=>$this->view($standby,$components));
        $this->host->run($plant,$this->user,['operation'=>'pause']+$components);
        self::assertSame([],$this->view($standby,$this->connect('C371',$machine,$asset))['state']['references']);
        $request=$this->api($road,'/api/requests',['section_id'=>$this->section,'reported_date'=>'2026-04-10',
            'chainage_m'=>450,'location_ref'=>'North bend','review_category'=>'corrugations','severity'=>'high',
            'hazard_summary'=>'Private note'])['request'];
        $work=$this->api($road,'/api/work-orders',['primary_section_id'=>$this->section,'planned_date'=>'2026-04-11',
            'grader_unit'=>'Unit 1','crew_name'=>'Crew A','task_summary'=>'Grade corrugations',
            'estimated_hours_tenths'=>10,'request_ids'=>[$request['id']]])['work_order'];
        $this->api($road,'/api/inspections',['work_order_id'=>$work['id'],'request_id'=>$request['id'],
            'inspection_date'=>'2026-04-11','outcome'=>'pass','surface_rating'=>5,'inspector_name'=>'Private inspector','inspection_note'=>'Private details']);
        $inspection=$this->view($shift,$this->connect('C160',$this->section,$entry))['state'];
        self::assertSame('pass',$inspection['references'][0]['status']);
        self::assertArrayNotHasKey('inspected_at',$inspection['references'][0]);
    }

    private string $section='';

    private function assessment(string $shift,string $plant,string $machine,array $action,array $day): void
    {
        $ref=$action['id'];
        $night=$this->api($shift,"/api/shifts/{$day['id']}/handover",['version'=>$day['version'],'handed_over_by'=>'Alex',
            'handover_summary'=>'Bearing still outstanding','incoming_shift'=>['shift_code'=>'TEST-N',
            'shift_date'=>'2026-04-10','shift_type'=>'night','crew_name'=>'Crew B','supervisor_name'=>'Sam',
            'start_time'=>'18:00','end_time'=>'06:00']])['incoming_shift'];
        $this->api($shift,"/api/shifts/{$night['id']}/acknowledge",['version'=>$night['version'],'incoming_supervisor'=>'Sam',
            'safety_briefing_confirmed'=>true,'critical_risks_reviewed'=>true,'follow_up_assignments'=>[
            ['action_id'=>$ref,'assigned_owner_name'=>'Sam','note'=>'Review on night shift']]]);
        $carried=$this->api($shift,"/api/actions/$ref")['action'];
        self::assertSame([$day['id'],'Alex','Sam'],[$carried['origin_shift_id'],$carried['original_owner_name'],$carried['current_owner_name']]);
        $this->connect('C159',$ref,$this->section);
        $ctx=$this->connect('C156',$ref,$machine);
        $task=$this->host->run($shift,$this->user,$ctx+['operation'=>'propose','record'=>$ref,'version'=>$carried['version']]);
        $id=$task['id'];
        $view=$this->view($plant,$ctx);
        $approval=['operation'=>'approve','event'=>$id,'confirm'=>$id,'reviewToken'=>$view['events'][0]['reviewToken']];
        $this->denied('invalid_assessment',fn()=>$this->host->run($plant,$this->user,$ctx+$approval));
        $core=$view['state']['assessment']['components'][0];
        $facts=['component'=>$core['id'],'componentVersion'=>$core['version'],'fitment'=>$core['fitment'],
            'fitmentVersion'=>$core['fitmentVersion'],'opened'=>'2026-04-11','faultCode'=>'','faultVersion'=>0,'omitFault'=>true];
        self::assertSame('queued',$this->host->run($plant,$this->user,$ctx+$approval+['assessment'=>$facts])['status']);
        $deliver=$ctx+['operation'=>'deliver','event'=>$id];
        $_ENV['SUITES_DELIVERY']='0';
        $this->denied('suite_delivery_paused',fn()=>$this->host->run($plant,$this->user,$deliver));
        $_ENV['SUITES_DELIVERY']='1';
        $post=$this->host->run($plant,$this->user,$deliver);
        self::assertSame('delivered',$post['status']);
        self::assertSame($post,$this->host->run($plant,$this->user,$deliver));
        self::assertSame(1,$this->native->withDatabase($plant,fn(PDO $db)=>$db->query('SELECT COUNT(*) FROM rebuilds WHERE is_demo=0')->fetchColumn()));
        $job=$post['receipt'];
        for ($n=12;$n<=15;$n++) $this->api($plant,"/api/rebuilds/$job/advance",['entered_at'=>'2026-04-'.$n]);
        $done=$this->api($plant,"/api/rebuilds/$job/complete",['completed_at'=>'2026-04-16','outcome'=>'serviceable','actual_cost_cents'=>100])['rebuild'];
        $home=array_column($this->routes->routes($this->suite,$this->user),null,'id');
        self::assertSame('draft',$home['C157']['state']);
        $return=$this->connect('C157',$job,$ref);
        $offer=$this->host->run($plant,$this->user,$return+['operation'=>'propose','record'=>$job,'version'=>$done['version']]);
        self::assertSame('review',$offer['status']);
        self::assertSame($id,$this->view($shift,$return)['events'][0]['causation_id']);
        self::assertSame($carried['status'],$this->api($shift,"/api/actions/$ref")['action']['status']);
        self::assertSame(1,array_column($this->routes->routes($this->suite,$this->user),null,'id')['C157']['pending']);
    }

    private function sharedLink(string $shift,array $link): void
    {
        $second=$this->recordSuite();
        $candidate=array_column($this->routes->routes($second,$this->user),null,'id')['C153']['candidates'][0];
        $attach=['routeId'=>'C153','operation'=>'attach','revision'=>1,'link'=>$candidate['id'],'linkRevision'=>$candidate['revision'],
            'confirm'=>$candidate['digest'],'enrol'=>true];
        self::assertTrue($this->routes->review($second,$this->user,['decisions'=>[$attach]])['results'][0]['success']);
        foreach ([$this->suite,$second] as $id) {
            $this->complete($this->planner->plan($this->user,['action'=>'detach','revision'=>1],$id));
            if ($id===$this->suite) self::assertNotEmpty($this->view($shift,$link)['state']['reference']);
        }
        $this->denied('stale_revision',fn()=>$this->view($shift,$link));
    }
}
