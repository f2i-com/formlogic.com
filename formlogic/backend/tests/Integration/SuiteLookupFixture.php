<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\{AppUserService, FileStorageService, PlanService};
use FormLogic\Services\Suites\{SuiteCatalogue, SuiteHome, SuiteJobs, SuitePlanner, SuiteRoutes, SuiteStore, SuiteWorker};
use FormLogic\Services\Workspace\{FactoryLookup, MiningContract, WorkspaceService};
use FormLogic\Tests\Suites\SuitePackFixture;

trait SuiteLookupFixture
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

    private function verify(string $id,array $expected,array $decision=[],array $negative=[]): array
    {
        $suite=$this->installation['installationId'];
        $business=$this->installation['businessId'];
        $r=array_column($this->installation['connections'],null,'id')[$id];
        self::assertTrue($r['ready'],json_encode($r));
        $a=$r['sourceId'];
        $b=$r['destinationId'];
        $contract=MiningContract::recipe($id);
        $in=$decision+['recipe'=>$id,'business'=>$business,'destination'=>$b,'zone'=>'UTC','factoryMatch'=>true,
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
        foreach ($negative as [$payload,$expectedCode]) {
            self::assertSame($expectedCode,$review($payload)['code'],json_encode($payload));
        }
        $preview=$review([]);
        self::assertTrue($preview['success'],"$id ".json_encode($preview));
        $facts=$preview['preview']['reviewFields'];
        self::assertSame($expected,array_keys($facts));
        self::assertStringNotContainsString('Confidential',json_encode($preview));
        $confirm=$preview['preview']['digest'];
        if ($decision) {
            $changed=$review(['operation'=>'activate','enrol'=>true,'confirm'=>$confirm,'evidenceRef'=>'CHANGED']);
            self::assertSame('stale_preview',$changed['code']);
        }
        $grant=$review(['operation'=>'activate','enrol'=>true,'confirm'=>$confirm]);
        self::assertTrue($grant['success'],json_encode($grant));
        $ctx=['link'=>$grant['linkId'],'revision'=>$grant['linkRevision']];
        self::assertTrue($this->host->run($a,$this->user,['operation'=>'inspect']+$ctx)['state']['destinationOnly']);
        $inspect=fn()=>$this->host->run($b,$this->user,['operation'=>'inspect']+$ctx);
        $result=$inspect();
        self::assertSame([$facts],$result['state']['references']);
        if ($decision) self::assertStringNotContainsString($decision['evidenceRef'],json_encode($result));
        self::assertFalse($result['canPropose']);
        self::assertSame([],$result['events']);
        fwrite(STDERR,"Inbox proof ".$id.PHP_EOL);
        $_ENV['SUITES_EXTRA_LOOKUPS']='0';
        $this->denied('unknown_contract',$inspect);
        $_ENV['SUITES_EXTRA_LOOKUPS']='1';
        return [$facts,$inspect];
    }
}
