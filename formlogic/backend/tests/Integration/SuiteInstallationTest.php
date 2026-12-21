<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Database\{MySQLConnection, SQLiteConnection};
use FormLogic\Services\{AppService, AppUserService, FileStorageService, FormService, HostedAppService, NativeAppService, PackService, PlanService, SandboxRunner};
use FormLogic\Services\Suites\{SuiteCatalogue,SuiteFailure,SuiteJobs,SuiteStore,SuitePlanner,SuiteRoutes,SuiteWorker,SuiteHome};
use FormLogic\Services\Workspace\WorkspaceService;
use FormLogic\Tests\Suites\SuitePackFixture;
use PHPUnit\Framework\TestCase;

final class SuiteInstallationTest extends TestCase
{
    private SuiteStore $store;
    private MySQLConnection $mysql;
    private string $storage;
    private SuiteJobs $jobs;
    private SuitePlanner $planner;
    private SuiteWorker $worker;
    private SuiteHome $home;
    private SuiteRoutes $routes;
    private NativeAppService $native;
    private string $actor;
    private array $previous = [];

    private function start(bool $private = false, bool $hosted = false): void
    {
        $root = getenv('WORKSPACE_TEST_ROOT');
        if (!$root || !getenv('FORMLOGIC_SUITE_REBUILD')) self::markTestSkipped('Use scripts/test-workspace.py with suite fixtures');
        $this->previous = $_ENV;
        $dbName = getenv('DB_DATABASE');
        self::assertMatchesRegularExpression('/^fl_test_[a-f0-9]{16}$/D',$dbName);
        self::assertNotEquals(3306,(int)getenv('DB_PORT'));
        $tmp = $root.'/'.bin2hex(random_bytes(6));
        mkdir($tmp,0700,true);
        $this->storage = $tmp;
        $mysql = new MySQLConnection(['host'=>'127.0.0.1','port'=>(int)getenv('DB_PORT'),'database'=>$dbName,
            'username'=>'root','password'=>getenv('DB_PASSWORD'),'charset'=>'utf8mb4','collation'=>'utf8mb4_unicode_ci']);
        $this->mysql = $mysql;
        $db = $mysql->getConnection();
        self::assertSame(realpath("$root/data"),realpath($db->query('SELECT @@datadir')->fetchColumn()));
        $mysql->ensureSchemaCurrent();
        $this->actor = 'owner-'.bin2hex(random_bytes(8));
        $db->prepare("INSERT INTO users (id,email,password_hash,name,plan,cloud_until)
            VALUES(?,?,'x','Example','personal',DATE_ADD(NOW(),INTERVAL 30 DAY))")->execute([$this->actor,$this->actor.'@example.test']);
        $files = new FileStorageService(['storagePath'=>"$tmp/uploads"]);
        $forms = new FormService($mysql,new SQLiteConnection("$tmp/forms"),null,$files);
        $this->native = new NativeAppService("$tmp/native");
        $users = new AppUserService($mysql);
        $packs = new PackService($mysql,$forms,new AppService($mysql,$forms),$users,new HostedAppService(new SandboxRunner(),"$tmp/hosted"),$this->native);
        $plans = new PlanService($mysql,$files,['planEnforced'=>$hosted]);
        foreach (['WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS','SUITES_INSTALL','SUITES_DELIVERY','SUITES_DISCOVERY'] as $key) $_ENV[$key]='1';
        $_ENV['WORKSPACE_CONNECTION_EPOCH'] = bin2hex(random_bytes(16));
        $this->store = new SuiteStore($mysql,$plans);
        $importer = SuitePackFixture::importer($mysql,$packs,$plans,$this->native,$private);
        $this->routes = new SuiteRoutes($mysql,new WorkspaceService($mysql,$this->native,$users),$this->native);
        $this->planner = new SuitePlanner($this->store,$importer);
        $this->jobs = new SuiteJobs($this->store,$this->planner);
        $this->home = new SuiteHome($this->store,$this->routes,$this->jobs,$users,$this->native);
        $this->worker = new SuiteWorker($this->store,$importer,$this->routes);
    }

    protected function tearDown(): void
    {
        if ($this->previous) $_ENV = $this->previous;
    }

    private function begin(array $plan): string
    {
        self::assertSame([], $plan['blockers'],json_encode($plan['blockers']));
        $job = $this->jobs->enqueue($this->actor,$plan['planId'],$plan['digest'],$plan['planId']);
        self::assertSame($job,$this->jobs->enqueue($this->actor,$plan['planId'],$plan['digest'],$plan['planId']));
        return $job['jobId'];
    }

    private function finish(string $job): string
    {
        $this->worker->run(100);
        $status = $this->jobs->status($this->actor,$job);
        self::assertContains($status['state'],['setup_required','succeeded'],json_encode($status));
        self::assertSame($status['total'],$status['completed']);
        return $status['installationId'];
    }

    private function deny(string $reason, callable $fn): void
    {
        try { $fn(); self::fail('Expected '.$reason); }
        catch (SuiteFailure $e) { self::assertSame($reason,$e->getMessage()); }
    }

    public function testMiningRestartQuarryAndRemoval(): void
    {
        $this->start(true);
        $s = $this->store;
        $actor = $this->actor;
        $input = ['selections'=>['S12'],'businessName'=>'South Mining','siteName'=>'North'];
        $plan = $this->planner->plan($actor,$input);
        self::assertCount(5,$plan['apps']);
        self::assertCount(9,$plan['connections']);
        self::assertSame(['draft'],array_values(array_unique(array_column($plan['connections'],'state'))));
        self::assertFalse((bool)$s->one('SELECT id FROM workspace_businesses WHERE owner_id=?',[$actor]));
        $job = $this->begin($plan);
        self::assertSame(2,$this->worker->run(2));
        self::assertSame(2,$this->jobs->status($actor,$job)['completed'],json_encode($this->jobs->status($actor,$job)));
        // Simulate a process loss between importer commit and step acknowledgement.
        $s->sql("UPDATE suite_steps SET state='running',result_json=NULL WHERE job_id=? AND step_key='app:FL-111'",[$job]);
        $s->sql("UPDATE suite_jobs SET state='running',lease_until=1 WHERE id=?",[$job]);
        $id = $this->finish($job);
        $this->deny('job_not_found',fn()=>$this->jobs->status('stranger',$job));
        $this->deny('suite_not_found',fn()=>$s->suite('stranger',$id));
        self::assertSame(5,(int)$s->sql('SELECT COUNT(*) FROM suite_import_receipts WHERE actor=?',[$actor])->fetchColumn());
        self::assertSame(9,(int)$s->sql('SELECT COUNT(*) FROM suite_route_refs WHERE suite_id=?',[$id])->fetchColumn());
        self::assertFalse((bool)$s->one('SELECT id FROM workspace_links WHERE approved_by=?',[$actor]));
        $this->deny('target_changed',fn()=>$this->planner->plan($actor,['revision'=>1,'siteId'=>'South'],$id));
        $add = $this->planner->plan($actor,['selections'=>['S12','S12-M01'],'revision'=>1],$id);
        self::assertCount(14,$add['connections']);
        self::assertSame(5,count(array_filter($add['apps'],fn($a)=>$a['action']==='reuse')));
        self::assertSame($id,$this->finish($this->begin($add)));
        $remove = $this->planner->plan($actor,['selections'=>['S12'],'revision'=>2],$id);
        self::assertCount(5,$remove['suspend']);
        self::assertSame($id,$this->finish($this->begin($remove)));
        self::assertSame(9,(int)$s->sql('SELECT COUNT(*) FROM suite_route_refs WHERE suite_id=?',[$id])->fetchColumn());
        self::assertSame(9,(int)$s->sql('SELECT COUNT(*) FROM apps WHERE owner_id=?',[$actor])->fetchColumn());
        $this->finish($this->begin($this->planner->plan($actor,['action'=>'pause','revision'=>3],$id)));
        self::assertSame('paused',$s->suite($actor,$id)['state']);
        $this->finish($this->begin($this->planner->plan($actor,['action'=>'detach','revision'=>4],$id)));
        self::assertSame('detached',$s->suite($actor,$id)['state']);
        self::assertSame(9,(int)$s->sql('SELECT COUNT(*) FROM apps WHERE owner_id=?',[$actor])->fetchColumn());
        $this->finish($this->begin($this->planner->plan($actor,['action'=>'resume','revision'=>5],$id)));
        self::assertSame(9,(int)$s->sql('SELECT COUNT(*) FROM apps WHERE owner_id=?',[$actor])->fetchColumn());
    }


    public function testHostedPolicyStopsAfterExpiryAndReusesRetainedImports(): void
    {
        $this->start(hosted:true);
        $s=$this->store;
        $owner=$this->actor;
        $input=['businessName'=>'Hosted owner','siteName'=>'West','selections'=>['S25']];
        $plan=$this->planner->plan($owner,$input);
        self::assertTrue($plan['limits']['enforced']);
        $job=$this->begin($plan);
        self::assertSame(2,$this->worker->run(2));
        $s->sql('UPDATE users SET cloud_until=NULL WHERE id=?',[$owner]);
        self::assertSame(1,$this->worker->run());
        $paused=$this->jobs->status($owner,$job);
        self::assertSame('needs_attention',$paused['state']);
        self::assertSame('cloud_access_required',$paused['reason']);
        $this->deny('cloud_access_required',fn()=>$this->jobs->change($owner,$job,'retry'));
        $this->jobs->change($owner,$job,'cancel');
        $this->worker->run();
        self::assertSame('cancelled',$this->jobs->status($owner,$job)['state']);
        self::assertSame(1,(int)$s->sql('SELECT COUNT(*) FROM apps WHERE owner_id=?',[$owner])->fetchColumn());
        $s->sql('UPDATE users SET cloud_until=DATE_ADD(NOW(),INTERVAL 1 DAY) WHERE id=?',[$owner]);
        $resume=$this->planner->plan($owner,['action'=>'resume','revision'=>1],$paused['installationId']);
        self::assertSame(1,count(array_filter($resume['apps'],fn($app)=>$app['action']==='reuse')));
        $id=$this->finish($this->begin($resume));
        self::assertCount(5,$this->home->show($owner,$id)['apps']);
        self::assertSame(5,(int)$s->sql('SELECT COUNT(*) FROM apps WHERE owner_id=?',[$owner])->fetchColumn());
    }

    public function testSelfHostedStandaloneWithoutBillingOrWorkspaceDelivery(): void
    {
        $this->start();
        $owner=$this->actor;
        $this->store->sql('UPDATE users SET cloud_until=NULL WHERE id=?',[$owner]);
        foreach (['WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS','SUITES_DELIVERY'] as $flag) $_ENV[$flag]='0';
        $plan=$this->planner->plan($owner,['businessName'=>'Local','siteName'=>'West','selections'=>['S01']]);
        self::assertFalse($plan['limits']['enforced']);
        self::assertSame(['blocked'],array_values(array_unique(array_column($plan['connections'],'state'))));
        $home=$this->home->show($owner,$this->finish($this->begin($plan)));
        self::assertCount(5,$home['apps']);
        self::assertSame(['blocked'],array_values(array_unique(array_column($home['connections'],'state'))));
        self::assertFalse($home['fullyConnected']);
        self::assertFalse((bool)$this->store->one('SELECT id FROM workspace_links WHERE approved_by=?',[$owner]));
    }

    public function testExpiryScopeRevalidationAndCancellation(): void
    {
        $this->start();
        $s=$this->store;
        $owner=$this->actor;
        $input=['selections'=>['S12'],'businessName'=>'Inventory','siteName'=>'North'];
        $this->deny('business_not_found',fn()=>$this->planner->plan($owner,['businessId'=>'unrelated']+$input));
        $this->deny('extension_unqualified',fn()=>$this->planner->plan($owner,['selections'=>['S08','X002']]+$input));
        $exclude=$this->planner->plan($owner,['exclude'=>['FL-243']]+$input);
        self::assertFalse($exclude['canInstallApps']);
        self::assertCount(6,$exclude['connections']);
        $this->deny('setup_required',fn()=>$this->jobs->enqueue($owner,$exclude['planId'],$exclude['digest'],'custom'));
        $old=$this->planner->plan($owner,$input);
        $s->sql('UPDATE suite_plans SET expires_at=1 WHERE id=?',[$old['planId']]);
        $this->deny('plan_expired',fn()=>$this->jobs->enqueue($owner,$old['planId'],$old['digest'],'key'));
        $first=$this->planner->plan($owner,$input);
        $again=$this->planner->plan($owner,$input);
        $this->deny('plan_changed',fn()=>$this->jobs->enqueue($owner,$first['planId'],str_repeat('0',64),'key'));
        $_ENV['SUITES_DELIVERY']='0';
        $this->deny('plan_changed',fn()=>$this->jobs->enqueue($owner,$first['planId'],$first['digest'],'key'));
        $_ENV['SUITES_DELIVERY']='1';
        $id=$this->begin($first);
        $this->deny('request_conflict',fn()=>$this->jobs->enqueue($owner,$again['planId'],$again['digest'],$first['planId']));
        $this->deny('job_in_progress',fn()=>$this->jobs->enqueue($owner,$again['planId'],$again['digest'],'second-tab'));
        $this->deny('job_not_found',fn()=>$this->jobs->status('another-owner',$id));
        $s->sql("UPDATE suite_jobs SET state='running',lease_until=? WHERE id=?",[time()+600,$id]);
        self::assertSame(0,$this->worker->run(1));
        $s->sql("UPDATE suite_jobs SET lease_until=0 WHERE id=?",[$id]);
        $_ENV['SUITES_INSTALL']='0';
        $this->deny('suite_install_paused',fn()=>$this->worker->run(1));
        $_ENV['SUITES_INSTALL']='1';
        self::assertSame(2,$this->worker->run(2));
        $s->sql('UPDATE users SET token_version=token_version+1 WHERE id=?',[$owner]);
        $this->worker->run();
        $paused=$this->jobs->status($owner,$id);
        self::assertSame('needs_attention',$paused['state']);
        self::assertSame('replan_required',$paused['reason']);
        $this->jobs->change($owner,$id,'cancel');
        $this->worker->run();
        self::assertSame('cancelled',$this->jobs->status($owner,$id)['state']);
        self::assertSame(1,(int)$s->sql('SELECT COUNT(*) FROM apps WHERE owner_id=?',[$owner])->fetchColumn());
        $resume=$this->planner->plan($owner,['action'=>'resume','revision'=>1],$paused['installationId']);
        $iid=$this->finish($this->begin($resume));
        self::assertSame($paused['installationId'],$iid);
        self::assertCount(5,$this->home->show($owner,$iid)['apps']);
        self::assertSame(5,(int)$s->sql('SELECT COUNT(*) FROM apps WHERE owner_id=?',[$owner])->fetchColumn());
    }

    public function testConcurrentOwnerPlansShareOnlyConfirmedInstallations(): void
    {
        $this->start();
        $s=$this->store;
        $owner=$this->actor;
        $biz=SuiteStore::id();
        $s->sql("INSERT INTO workspace_businesses VALUES(?,?,'Dispatch',?)",[$biz,$owner,time()]);
        $context=['businessId'=>$biz,'siteId'=>'Main'];
        $a=$this->planner->plan($owner,['selections'=>['S02']]+$context);
        $b=$this->planner->plan($owner,['selections'=>['S25']]+$context);
        $ids=[$this->begin($a),$this->begin($b)];
        $this->worker->run(40);
        $jobs=array_map(fn($id)=>$this->jobs->status($owner,$id),$ids);
        self::assertContains('setup_required',array_column($jobs,'state'),json_encode($jobs));
        foreach ($jobs as $job) {
            if ($job['state']==='needs_attention') {
                self::assertSame('import_plan_changed',$job['reason']);
                $this->jobs->change($owner,$job['jobId'],'cancel');
                $this->worker->run();
                $this->finish($this->begin($this->planner->plan($owner,['action'=>'resume','revision'=>1],$job['installationId'])));
            }
        }
        $expected=SuiteCatalogue::select(['S02','S25']);
        self::assertSame(count($expected['apps']),(int)$s->sql('SELECT COUNT(*) FROM apps WHERE owner_id=?',[$owner])->fetchColumn());
        $pairs=$s->rows("SELECT a.source_id,a.destination_id FROM suite_route_refs a JOIN suite_installations b ON b.id=a.suite_id
            WHERE b.business_id=? AND a.route_id='C294'",[$biz]);
        self::assertCount(2,$pairs);
        self::assertSame($pairs[0],$pairs[1]);
        self::assertFalse((bool)$s->one('SELECT id FROM workspace_links WHERE approved_by=?',[$owner]));
    }

    private function secondWorker(): SuiteWorker
    {
        // MySQLConnection caches a single PDO per process. Use a separate session as a second CLI worker would.
        $db = new \PDO('mysql:host=127.0.0.1;port='.(int)getenv('DB_PORT').';dbname='.getenv('DB_DATABASE').';charset=utf8mb4',
            'root',getenv('DB_PASSWORD'),[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE=>\PDO::FETCH_ASSOC,\PDO::ATTR_EMULATE_PREPARES=>false]);
        $db->exec("SET time_zone = '+00:00'");
        $mysql = new class($db) extends MySQLConnection {
            public function __construct(private \PDO $connection) {}
            public function getConnection(): \PDO { return $this->connection; }
        };
        self::assertNotSame($this->mysql->getConnection()->query('SELECT CONNECTION_ID()')->fetchColumn(),
            $db->query('SELECT CONNECTION_ID()')->fetchColumn());
        self::assertSame(realpath(getenv('WORKSPACE_TEST_ROOT').'/data'),realpath($db->query('SELECT @@datadir')->fetchColumn()));
        $files = new FileStorageService(['storagePath'=>$this->storage.'/uploads']);
        $forms = new FormService($mysql,new SQLiteConnection($this->storage.'/forms'),null,$files);
        $native = new NativeAppService($this->storage.'/native');
        $users = new AppUserService($mysql);
        $packs = new PackService($mysql,$forms,new AppService($mysql,$forms),$users,
            new HostedAppService(new SandboxRunner(),$this->storage.'/hosted'),$native);
        $plans = new PlanService($mysql,$files,[]);
        return new SuiteWorker(new SuiteStore($mysql,$plans),SuitePackFixture::importer($mysql,$packs,$plans,$native),
            new SuiteRoutes($mysql,new WorkspaceService($mysql,$native,$users),$native));
    }

    public function testSeparateWorkersRecoverEachDurableBoundary(): void
    {
        $this->start();
        $actor = $this->actor;
        $s = $this->store;
        $plan = $this->planner->plan($actor,['businessName'=>'Shared depot','siteName'=>'Yard','selections'=>['S12']]);
        $job = $this->begin($plan);
        $second = $this->secondWorker();
        self::assertSame(0,$s->exclusive($actor,fn()=>$second->run(1)));
        self::assertSame(0,$this->jobs->status($actor,$job)['completed']);
        $workers=[$this->worker,$second];
        $steps=$this->jobs->status($actor,$job)['steps'];
        foreach ($steps as $i=>$step) {
            // An unexpired claim prevents both workers from picking up the intent.
            $s->sql("UPDATE suite_jobs SET state='running',lease_until=?,epoch=epoch+1 WHERE id=?",[time()+300,$job]);
            $s->sql("UPDATE suite_steps SET state='running' WHERE job_id=? AND step_key=?",[$job,$step['key']]);
            self::assertSame(0,$workers[$i%2]->run(1));
            $s->sql("UPDATE suite_jobs SET lease_until=1 WHERE id=?",[$job]);
            self::assertSame(1,$workers[1-$i%2]->run(1));
            if (str_starts_with($step['key'],'app:')) {
                // The importer uses a separate atomic commit. Lose each step acknowledgement in turn.
                $s->sql("UPDATE suite_steps SET state='running',result_json=NULL WHERE job_id=? AND step_key=?",[$job,$step['key']]);
                $s->sql("UPDATE suite_jobs SET state='running',lease_until=1 WHERE id=?",[$job]);
                self::assertSame(1,$workers[$i%2]->run(1));
            }
            self::assertSame($i+1,$this->jobs->status($actor,$job)['completed']);
        }
        self::assertSame(0,$second->run());
        self::assertSame($job,$this->begin($plan));
        self::assertSame(1,(int)$s->sql('SELECT COUNT(*) FROM workspace_businesses WHERE owner_id=?',[$actor])->fetchColumn());
        self::assertSame(1,(int)$s->sql('SELECT COUNT(*) FROM suite_installations WHERE owner_id=?',[$actor])->fetchColumn());
        self::assertSame(5,(int)$s->sql('SELECT COUNT(*) FROM suite_import_receipts WHERE actor=?',[$actor])->fetchColumn());
        self::assertSame(5,(int)$s->sql('SELECT COUNT(*) FROM apps WHERE owner_id=?',[$actor])->fetchColumn());
        self::assertSame(0,(int)$s->sql('SELECT COUNT(*) FROM workspace_links WHERE approved_by=?',[$actor])->fetchColumn());
        $ids = array_column($this->jobs->status($actor,$job)['steps'],'appId');
        self::assertCount(5,$ids);
        $s->sql("UPDATE apps SET status='archived' WHERE id=?",[$ids[0]]);
        self::assertCount(4,array_column($this->jobs->status($actor,$job)['steps'],'appId'));
    }

    public function testCancelAfterGraphValidationKeepsPriorSelection(): void
    {
        $this->start();
        $owner = $this->actor;
        $id = $this->finish($this->begin($this->planner->plan($owner, [
            'businessName'=>'Quarry test','siteName'=>'North','selections'=>['S12'],
        ])));
        $plan = $this->planner->plan($owner,['revision'=>1,'selections'=>['S12','S12-M01']],$id);
        $job = $this->begin($plan);
        $total = $this->jobs->status($owner,$job)['total'];
        self::assertSame($total-1,$this->worker->run($total-1));
        $this->jobs->change($owner,$job,'cancel');
        $this->worker->run();
        $home = $this->home->show($owner,$id);
        self::assertSame('paused',$home['state']);
        self::assertSame(['S12'],$home['selections']);
        self::assertCount(5,$home['apps']);
        self::assertCount(9,$home['connections']);
        self::assertSame(5,(int)$this->store->sql('SELECT COUNT(*) FROM suite_app_refs WHERE suite_id=?',[$id])->fetchColumn());
        self::assertSame(9,(int)$this->store->sql('SELECT COUNT(*) FROM apps WHERE owner_id=?',[$owner])->fetchColumn());
        $this->finish($this->begin($this->planner->plan($owner,['action'=>'resume','revision'=>2],$id)));
        $again = $this->planner->plan($owner,['revision'=>3,'selections'=>['S12','S12-M01']],$id);
        self::assertSame(['reuse'],array_values(array_unique(array_column($again['apps'],'action'))));
    }

    public function testHostReportAndAvFaultSelection(): void
    {
        $this->start();
        $s = $this->store;
        $scope = ['businessName'=>'Audio company','siteName'=>'North'];
        foreach (['S22','S22-M03'] as $key) {
            $plan = $this->planner->plan($this->actor,['selections'=>[$key]]+$scope);
            $av = array_column($plan['connections'],null,'id')['C271'];
            self::assertSame(['device_ref','room_ref'],$av['supportedFields']);
            $home = $this->home->show($this->actor,$this->finish($this->begin($plan)));
            self::assertSame([$key],$home['selections']);
            $scope = ['businessId'=>$home['businessId'],'siteId'=>'North'];
        }
        $report = new \FormLogic\Services\Suites\SuiteReport($this->mysql,$s,$this->routes,
            new \FormLogic\Services\SoftnPackCatalog(),$this->native);
        $view = $report->status();
        self::assertSame(281,$view['verifiedPackages']);
        self::assertSame(0,$view['healthErrors']);
        self::assertSame(2,$view['routes']['C271']['references']);
        self::assertSame(33,$view['counts']['available']);
        self::assertSame(0,$view['counts']['active']);
        self::assertSame(0,$view['counts']['reviewed']);
        self::assertStringNotContainsString($this->actor,json_encode($view));
        self::assertStringNotContainsString($home['businessId'],json_encode($view));
    }

    public function testEightAppTimings(): void
    {
        $this->start();
        $owner = $this->actor;
        $input=['selections'=>['S10'],'businessName'=>'Eight apps','siteName'=>'West'];
        $samples = getenv('SUITE_PROFILE') ? 20 : 1;
        $timings = [];
        for ($i=0; $i<=$samples; $i++) {
            $t0 = hrtime(true);
            $plan = $this->planner->plan($owner,$input);
            $t1 = hrtime(true);
            $job = $this->jobs->enqueue($owner,$plan['planId'],$plan['digest'],$plan['planId']);
            $t2 = hrtime(true);
            $timings[] = [round(($t1-$t0)/1e6),round(($t2-$t1)/1e6)];
            self::assertCount(8,$plan['apps']);
            self::assertSame('queued',$job['state']);
            self::assertFalse((bool)$this->store->one('SELECT id FROM apps WHERE owner_id=?',[$owner]));
            if ($i<$samples) {
                $this->jobs->change($owner,$job['jobId'],'cancel');
                self::assertSame(1,$this->worker->run());
                self::assertSame('cancelled',$this->jobs->status($owner,$job['jobId'])['state']);
            }
        }
        $start = hrtime(true);
        $home = $this->home->show($owner,$this->finish($job['jobId']));
        $first = round((hrtime(true)-$start)/1e6);
        self::assertCount(8,$home['apps']);
        if (getenv('SUITE_PROFILE')) fwrite(STDERR,'S10 timings '.json_encode([$timings,$first]).PHP_EOL);
    }

    public function testReleasedCoresAndIndependentStarts(): void
    {
        $this->start();
        $actor = $this->actor;
        $cases = $this->store;
        $slugFilter = getenv('SUITE_TEST_SHARD');
        $suites = SuiteCatalogue::release()['suites'];
        $ids = ['S12','S01','S10','S25'];
        foreach ([2,3,4] as $phase) {
            foreach ($suites as $one) if ($one['phase']===$phase) $ids[] = $one['id'];
        }
        self::assertCount(25,$ids);
        $byId = array_column($suites,null,'id');
        $scope = ['siteId'=>'West','businessName'=>'Disposable business'];
        $seen = [];
        foreach ($ids as $n=>$id) {
            if ($slugFilter) {
                [$i,$size] = array_map('intval',explode('/',$slugFilter));
                if ($n%$size!==$i) continue;
            }
            $suite = $byId[$id];
            $all = array_merge([['id'=>$id]+$suite['core']],$suite['options']);
            foreach ($all as $index=>$preset) {
                $key = $preset['id'];
                if ($index && !getenv('SUITE_ALL_STARTS')) continue;
                $input = ['selections'=>[$key]]+$scope;
                $t0 = hrtime(true);
                $plan = $this->planner->plan($actor,$input);
                $t1 = hrtime(true);
                self::assertCount(count($preset['apps']),$plan['apps']);
                self::assertCount(count($preset['routes']),$plan['connections']);
                foreach ($plan['apps'] as $item) {
                    self::assertSame(isset($seen[$item['id']])?'reuse':'create',$item['action'],$key.' '.json_encode($item));
                    $seen[$item['id']] = true;
                }
                if ($key==='S12') {
                    $r = array_column($plan['connections'],null,'id');
                    self::assertSame('adapter_version_unavailable',$r['C156']['reason']);
                }
                $job = $this->begin($plan);
                $t2 = hrtime(true);
                $iid = $this->finish($job);
                $home = $this->home->show($actor,$iid);
                $t3 = hrtime(true);
                self::assertCount(count($preset['apps']),$home['apps']);
                self::assertEqualsCanonicalizing($preset['apps'],array_column($home['apps'],'id'));
                self::assertEqualsCanonicalizing($preset['routes'],array_column($home['connections'],'id'));
                $reviewed = array_column($plan['connections'],null,'id');
                foreach ($home['connections'] as $item) {
                    $route = $reviewed[$item['id']];
                    self::assertSame([$route['source'],$route['destination']],[$item['source'],$item['destination']]);
                    self::assertSame([$key],$item['requested_by']);
                    self::assertFalse($item['enabled']);
                    if (!$route['ready']) {
                        self::assertSame('blocked',$item['state']);
                        self::assertNotEmpty($item['reason']);
                    }
                    if (!$route['recipe']) self::assertSame([],$item['supportedFields']);
                }
                self::assertCount(3,$home['tiles']);
                self::assertContains($home['home'],$preset['apps']);
                self::assertSame([$key],$home['selections']);
                self::assertFalse($home['fullyConnected']);
                self::assertSame(0,count(array_filter(array_column($home['connections'],'enabled'))));
                $scope = ['businessId'=>$home['businessId'],'siteId'=>'West'];
                if (getenv('SUITE_TEST_SHARD')) {
                    fwrite(STDERR,'Verified '.json_encode([$key,count($home['apps']),count($home['connections']),
                        round(($t1-$t0)/1e6),round(($t2-$t1)/1e6),round(($t3-$t2)/1e6)])."\n");
                }
            }
        }
        self::assertSame(count($seen),(int)$cases->sql('SELECT COUNT(*) FROM apps WHERE owner_id=?',[$actor])->fetchColumn());
        self::assertFalse((bool)$cases->one('SELECT id FROM workspace_links WHERE approved_by=?',[$actor]));
        self::assertCount(1,$this->home->context($actor)['businesses']);
    }
}
