<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\{AppUserService, FileStorageService, PlanService};
use FormLogic\Services\Suites\{SuiteHome, SuiteJobs, SuitePlanner, SuiteRoutes, SuiteStore, SuiteWorker};
use FormLogic\Services\Workspace\{MiningContract, PickupReview, ReviewedApps, WorkspaceService};
use FormLogic\Tests\Suites\SuitePackFixture;
use PDO;
use PHPUnit\Framework\TestCase;

/** Private build of Food Orders, unmodified FL-244 and real authenticated guest requests. */
final class SuitePickupReviewTest extends TestCase
{
    use SpecialistFixture { setUp as private prepare; }

    private array $previous=[];

    protected function setUp(): void
    {
        if (!getenv('FORMLOGIC_PICKUP_PROJECTS') || !getenv('WORKSPACE_TEST_ROOT')) {
            self::markTestSkipped('Stage a separate pickup trial first.');
        }
        $this->prepare();
        foreach (['SUITES_REVIEW_INBOX','SUITES_EXTRA_LOOKUPS'] as $key) {
            $this->previous[$key]=$_ENV[$key]??null;
            $_ENV[$key]='0';
        }
        foreach (['SUITES_INSTALL','SUITES_DELIVERY','SUITES_X002_TRIAL','WORKSPACE_READ','WORKSPACE_WRITE',
            'WORKSPACE_EVENTS','WORKSPACE_CONNECTION_EPOCH'] as $key) {
            $this->previous[$key]=$_ENV[$key]??null;
            $_ENV[$key]=$key==='WORKSPACE_CONNECTION_EPOCH'?bin2hex(random_bytes(12)):'1';
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->previous as $key=>$value) {
            if ($value===null) unset($_ENV[$key]); else $_ENV[$key]=$value;
        }
    }

    public function testReadyQueueIsOptInAndReviewOnly(): void
    {
        $users=new AppUserService($this->mysql);
        $host=new WorkspaceService($this->mysql,$this->native,$users);
        $routes=new SuiteRoutes($this->mysql,$host,$this->native);
        $plans=new PlanService($this->mysql,new FileStorageService(['storagePath'=>"$this->tmp/uploads"]),[]);
        $store=new SuiteStore($this->mysql,$plans);
        $importer=SuitePackFixture::importer($this->mysql,$this->pack,$plans,$this->native,true);
        $planner=new SuitePlanner($store,$importer);
        $jobs=new SuiteJobs($store,$planner);
        $worker=new SuiteWorker($store,$importer,$routes);
        $home=new SuiteHome($store,$routes,$jobs,$users,$this->native);
        $site='Collins Street';
        $plan=$planner->plan($this->user,['selections'=>['S08','X002'],'siteId'=>$site,
            'instanceKey'=>bin2hex(random_bytes(8)),'businessName'=>'Test Kitchen']);
        self::assertSame([],$plan['blockers']);
        $job=$jobs->enqueue($this->user,$plan['planId'],$plan['digest'],$plan['planId']);
        $worker->run();
        $result=$jobs->status($this->user,$job['jobId']);
        self::assertSame($result['total'],$result['completed'],json_encode($result));
        $suite=$result['installationId'];
        $installed=$home->show($this->user,$suite);
        ['food-orders'=>$food,'FL-244'=>$desk]=$installed['bindings'];
        $business=$installed['businessId'];
        $review=fn(array $in)=>$routes->review($suite,$this->user,
            ['decisions'=>[$in+['routeId'=>'X002','revision'=>1]]])['results'][0];
        $run=fn(string $app,string $op,array $in)=>$host->run($app,$this->user,['operation'=>$op]+$in);

        $this->api($desk,'/api/bootstrap');
        $this->api($desk,'/api/setup',['org_name'=>'Test Kitchen','store_location'=>$site,
            'default_slots_csv'=>'09:00-11:00 Morning (10), 13:00-15:00 Afternoon (12)',
            'default_shelves_csv'=>'A-01 Ambient, C-01 Chilled, S-01 High-Value','hold_days'=>3,
            'require_id_check'=>true,'weight_unit'=>'kg','date_format'=>'DD/MM/YYYY','currency'=>'AUD',
            'abn_reg_no'=>'','late_hold_fee_cents'=>0,'restock_fee_pct'=>10,'pos_settlement_account'=>'POS-MEL-01',
            'security_escalation_contact'=>'Duty Manager','load_demo'=>false]);
        $this->api($food,'/api/bootstrap');
        $item=$this->api($food,'/api/menu',['name'=>'Mushroom pizza','price_cents'=>1950])['id'];
        $new=fn(string $key)=>$this->api($food,'/api/orders',['client_name'=>'Jo Test','phone'=>'0400000000',
            'pickup_date'=>gmdate('Y-m-d',time()+86400),'pickup_time'=>'18:00','source_id'=>$key,
            'lines'=>[['item_id'=>$item,'quantity'=>2,'price_cents'=>1950]]])['id'];
        $advance=fn(int $id,int $version,string $status)=>$this->api($food,"/api/orders/$id/status",compact('version','status'));
        $earlier=$new('earlier-order');
        $advance($earlier,1,'preparing');
        $advance($earlier,2,'ready');
        $route=fn()=>array_column($routes->routes($suite,$this->user),null,'id')['X002'];
        self::assertSame('setupPickup',$route()['requires']);
        $setup=['operation'=>'setupPickup','site'=>$site,'confirmedSite'=>true];
        self::assertSame('site_confirmation_required',$review(['site'=>'Other']+$setup)['code']);
        self::assertSame('site_confirmation_required',$review(['confirmedSite'=>false]+$setup)['code']);
        foreach ([1,2] as $attempt) {
            $configured=$review($setup);
            self::assertTrue($configured['success'],json_encode($configured));
        }
        self::assertNull($route()['requires']);
        $links=$this->db->prepare('SELECT COUNT(*) FROM workspace_links WHERE business_id=?');
        $links->execute([$business]);
        self::assertSame(0,(int)$links->fetchColumn());
        $ticket=$new('aokie-1');
        self::assertSame($ticket,$new('aokie-1'));
        $receipt=$this->api($food,'/api/orders/source/aokie-1')['ticket'];
        self::assertSame($ticket,$receipt['id']);
        self::assertSame(3900,$receipt['total_cents']);
        $incoming=$this->api($food,'/api/bootstrap')['orders'];
        self::assertTrue(array_column($incoming,'via_aokie','id')[$ticket]);
        $choices=fn()=>$run($food,'choices',['instance'=>$food,'business'=>$business,'recipe'=>'X002'])['rows'];
        self::assertSame([],$choices());
        $advance($ticket,1,'preparing');
        self::assertSame([],$choices());
        $advance($ticket,2,'ready');
        self::assertSame([(string)$ticket],array_column($choices(),'id'));
        $selection=array_intersect_key(MiningContract::recipe('X002'),['fields'=>1,'targetFields'=>1]);
        $in=['reference'=>(string)$ticket,'target'=>'review','zone'=>'UTC','confirmedSite'=>true,
            'selection'=>$selection,'expiresAt'=>time()+3600];
        $this->denied('suite_review_required',fn()=>$run($food,'preview',$in+[
            'recipe'=>'X002','business'=>$business,'destination'=>$desk]));
        self::assertSame('owner_review_required',$review(['operation'=>'preview','delegate'=>'different']+$in)['code']);
        self::assertSame('site_confirmation_required',$review(['operation'=>'preview','confirmedSite'=>false]+$in)['code']);
        $preview=$review(['operation'=>'preview']+$in);
        self::assertTrue($preview['success'],json_encode($preview));
        $facts=$preview['preview']['reviewFields'];
        self::assertEqualsCanonicalizing(PickupReview::RECIPE['fields'],array_keys($facts));
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D',$facts['order_ref']);
        self::assertNotSame($facts['branch_ref'],$facts['order_ref']);
        self::assertStringNotContainsString('0400000000',json_encode($preview));
        self::assertStringNotContainsString('Jo Test',json_encode($preview));
        self::assertSame('UTC',$facts['ready_at']['zone']);
        $confirm=$preview['preview']['digest'];
        $active=$review(['operation'=>'activate','enrol'=>true,'confirm'=>$confirm]+$in);
        self::assertTrue($active['success'],json_encode($active));
        $ctx=['link'=>$active['linkId'],'revision'=>$active['linkRevision']];
        $run($food,'enable',$ctx+compact('confirm'));
        self::assertSame('unsent',$run($desk,'inspect',$ctx)['state']['requestStatus']);
        foreach ([1,2] as $attempt) self::assertSame('review',$run($food,'propose',$ctx+compact('confirm'))['status']);
        $events=$this->db->prepare("SELECT COUNT(*) FROM workspace_events WHERE kind='request.X002' AND business_id=?");
        $events->execute([$business]);
        self::assertSame(1,(int)$events->fetchColumn());
        $state=$run($desk,'inspect',$ctx)['state'];
        self::assertSame([$facts],$state['references']);
        self::assertTrue($state['canRespond']);
        $accept=$ctx+['confirm'=>$state['decisionToken']];
        foreach ([1,2] as $attempt) self::assertSame('reviewed',$run($desk,'acknowledge',$accept)['status']);
        self::assertSame(0,$this->native->withDatabase($desk,fn(PDO $db)=>(int)$db->query('SELECT COUNT(*) FROM orders')->fetchColumn()));
        $rows=$this->api($food,'/api/bootstrap')['orders'];
        self::assertSame('ready',array_column($rows,'status','id')[$ticket]);
        $advance($ticket,3,'collected');
        self::assertSame([],$choices());
        $this->denied('stale_record',fn()=>$run($desk,'inspect',$ctx));
        $_ENV['SUITES_X002_TRIAL']='0';
        self::assertArrayNotHasKey('X002',MiningContract::recipes());
        self::assertFalse(SuiteRoutes::capability('X002',ReviewedApps::PICKUP['version'],ReviewedApps::VERSION['FL-244'])['ready']);
    }
}
