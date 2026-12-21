<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\{AppUserService, FileStorageService, PlanService};
use FormLogic\Services\Suites\{SuiteHome, SuiteJobs, SuitePlanner, SuiteRoutes, SuiteStore, SuiteWorker};
use FormLogic\Services\Workspace\{MiningContract, WorkspaceService};
use FormLogic\Tests\Suites\CombinedSuiteBuild;
use PDO;
use PHPUnit\Framework\TestCase;

final class SuiteQuarryTest extends TestCase
{
    use SpecialistFixture { setUp as private prepare; }
    private array $before=[];

    protected function setUp(): void
    {
        $this->before=$_ENV;
        if (!getenv('FORMLOGIC_SUITE_PILOT') || !getenv('WORKSPACE_TEST_ROOT')) {
            self::markTestSkipped('Requires the isolated pilot pack set.');
        }
        $this->prepare();
        $_ENV['SUITES_REVIEW_INBOX']=$_ENV['SUITES_EXTRA_LOOKUPS']='0';
        foreach (['SUITES_INSTALL','SUITES_DELIVERY','WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS'] as $name) {
            $_ENV[$name]='1';
        }
        $_ENV['WORKSPACE_CONNECTION_EPOCH']=bin2hex(random_bytes(16));
    }

    protected function tearDown(): void
    {
        $_ENV=$this->before;
    }

    public function testApproveTransferAndCompensationAsOneExplicitPair(): void
    {
        $users=new AppUserService($this->mysql);
        $host=new WorkspaceService($this->mysql,$this->native,$users);
        $routes=new SuiteRoutes($this->mysql,$host,$this->native);
        $plans=new PlanService($this->mysql,new FileStorageService(['storagePath'=>"$this->tmp/uploads"]),[]);
        $store=new SuiteStore($this->mysql,$plans);
        $importer=CombinedSuiteBuild::importer($this->mysql,$this->pack,$plans,$this->native,true);
        $planner=new SuitePlanner($store,$importer);
        $jobs=new SuiteJobs($store,$planner);
        $worker=new SuiteWorker($store,$importer,$routes);
        $home=new SuiteHome($store,$routes,$jobs,$users,$this->native);
        $site='North pit';
        $plan=$planner->plan($this->user,['selections'=>['S12-M01'],'siteId'=>$site,
            'instanceKey'=>bin2hex(random_bytes(8)),'businessName'=>'Test quarry']);
        self::assertSame([],$plan['blockers']);
        $job=$jobs->enqueue($this->user,$plan['planId'],$plan['digest'],$plan['planId']);
        $worker->run();
        $result=$jobs->status($this->user,$job['jobId']);
        self::assertSame($result['total'],$result['completed'],json_encode($result));
        $suite=$result['installationId'];
        ['FL-112'=>$scale,'FL-115'=>$yard]=$home->show($this->user,$suite)['bindings'];
        $review=fn(array $in)=>$routes->review($suite,$this->user,
            ['decisions'=>[$in+['routeId'=>'C161','revision'=>1]]])['results'][0];
        $live=fn()=>array_column($routes->routes($suite,$this->user),null,'id');

        $this->api($scale,'/api/bootstrap');
        $this->api($yard,'/api/bootstrap');
        $this->api($scale,'/api/setup',['business_name'=>'Test quarry','quarry_site'=>$site,'docket_prefix'=>'QA',
            'currency'=>'AUD','date_format'=>'DD/MM/YYYY','weight_unit'=>'t','gst_percent'=>10,'version'=>1]);
        $this->api($yard,'/api/setup',['site_name'=>$site,'operator_name'=>'Test quarry','currency'=>'AUD',
            'date_format'=>'DD/MM/YYYY','mass_unit'=>'t','version'=>1,
            'first_period'=>['name'=>'November','start_date'=>'2026-11-01','end_date'=>'2026-11-30'],
            'initial_piles'=>[
                ['pile_code'=>'ROM-1','name'=>'North','pile_type'=>'stockpile','material'=>'Quarry Aggregate','opening_tonnes'=>'100.000'],
                ['pile_code'=>'OUT','name'=>'Outbound','pile_type'=>'stockpile','material'=>'Quarry Aggregate','opening_tonnes'=>'0.000'],
            ]]);
        $product=$this->api($scale,'/api/products',['product_code'=>'000012','name'=>'Basalt','unit_price_cents_per_tonne'=>4500])['product']['id'];
        $truck=$this->api($scale,'/api/trucks',['rego_number'=>'TEST-1','haulier_name'=>'Test fleet','default_tare_kg'=>12000,'max_gvm_kg'=>56000])['truck']['id'];
        $order=$this->api($scale,'/api/orders',['account_code'=>'A01','customer_name'=>'Example','project_site'=>$site,
            'product_id'=>$product,'order_date'=>'2026-11-10','expiry_date'=>'2026-12-31','contracted_kg'=>60000])['order']['id'];
        $piles=$this->native->withDatabase($yard,fn(PDO $db)=>$db->query('SELECT pile_code,id FROM piles')->fetchAll(PDO::FETCH_KEY_PAIR));
        $selection=array_intersect_key(MiningContract::recipe('stockpile'),['fields'=>1,'targetFields'=>1]);
        $in=['reference'=>$product,'target'=>$piles['ROM-1'],'holding'=>$piles['OUT'],'selection'=>$selection,'expiresAt'=>time()+3600];
        $preview=$review(['operation'=>'preview']+$in);
        self::assertTrue($preview['success'],json_encode($preview));
        $confirm=$preview['preview']['digest'];
        $activate=['operation'=>'activate','enrol'=>true,'confirm'=>$confirm]+$in;
        self::assertSame('consent_required',$review($activate)['code']);
        $link=$review(['stockPair'=>true]+$activate);
        self::assertTrue($link['success'],json_encode($link));
        $ctx=['link'=>$link['linkId'],'revision'=>$link['linkRevision']];
        $run=fn(string $op,array $input=[])=>$host->run($scale,$this->user,['operation'=>$op]+$ctx+$input);
        $run('enable',compact('confirm'));
        $pair=$live();
        foreach (['C161','C162'] as $id) {
            self::assertSame('active',$pair[$id]['state'],json_encode($pair[$id]));
            self::assertSame($link['linkId'],$pair[$id]['linkId']);
            self::assertSame($this->design['connections'][$id]['fields'],$pair[$id]['grantedFields']);
        }
        $post=function(array $doc,string $route) use($run,$live): string {
            $event=$run('propose',['record'=>$doc['id'],'version'=>$doc['version']])['id'];
            $pair=$live();
            self::assertSame(1,$pair[$route]['pending']);
            self::assertSame(0,$pair[$route==='C161'?'C162':'C161']['pending']);
            $run('approve',['event'=>$event,'confirm'=>$event]);
            $receipt=$run('deliver',compact('event'));
            self::assertSame('delivered',$receipt['status']);
            self::assertSame($receipt,$run('deliver',compact('event')));
            return $receipt['receipt'];
        };
        $outgoing=fn()=>$this->native->withDatabase($yard,fn(PDO $db)=>(int)$db->query(
            "SELECT SUM(CASE WHEN to_pile_id=(SELECT id FROM piles WHERE pile_code='OUT') THEN qty_kg ELSE -qty_kg END)
             FROM movements WHERE status='posted'")->fetchColumn());
        $doc=$this->api($scale,'/api/dockets',['order_id'=>$order,'truck_id'=>$truck,'dispatch_date'=>'2026-11-12',
            'gross_kg'=>22000,'tare_kg'=>12000,'reading_source'=>'manual_entry','driver_name'=>'Test driver'])['docket'];
        $sent=$post($doc,'C161');
        self::assertSame(10000,$outgoing());
        $this->api($scale,"/api/dockets/{$doc['id']}/void",['reversal_date'=>'2026-11-13','reason'=>'Test reason']);
        self::assertSame(10000,$outgoing());
        $void=$this->api($scale,"/api/dockets/{$doc['id']}")['docket'];
        self::assertNotSame($sent,$post($void,'C162'));
        self::assertSame(0,$outgoing());
    }
}
