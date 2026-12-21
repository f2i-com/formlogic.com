<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Database\{MySQLConnection, SQLiteConnection};
use FormLogic\Services\{AppService,AppUserService,FileStorageService,FormService,HostedAppService,NativeAppService,PackService,PlanService,SandboxRunner};
use FormLogic\Services\Suites\{SuiteBlueprint,SuiteCatalogue,SuiteJobs,SuiteStore,SuitePlanner,SuiteRoutes,SuiteWorker,SuiteHome,SuitePackage};
use FormLogic\Services\Workspace\WorkspaceService;
use FormLogic\Tests\Suites\SuitePackFixture;
use PHPUnit\Framework\TestCase;

/** Release-only test. Each runner owns an ephemeral MySQL server and private guest storage. */
final class InstalledSelectionsTest extends TestCase
{
    public function testReviewedStarts(): void
    {
        $root = getenv('WORKSPACE_TEST_ROOT');
        $dbName = (string)getenv('DB_DATABASE');
        self::assertNotEmpty($root);
        self::assertMatchesRegularExpression('/^fl_test_[a-f0-9]{16}$/D',$dbName);
        self::assertGreaterThan(1024,(int)getenv('DB_PORT'));
        self::assertNotEquals(3306,(int)getenv('DB_PORT'));
        $mysql = new MySQLConnection(['host'=>'127.0.0.1','port'=>(int)getenv('DB_PORT'),'database'=>$dbName,
            'username'=>'root','password'=>getenv('DB_PASSWORD'),'charset'=>'utf8mb4','collation'=>'utf8mb4_unicode_ci']);
        $db = $mysql->getConnection();
        self::assertDirectoryExists("$root/data");
        self::assertSame(realpath("$root/data"),realpath($db->query('SELECT @@datadir')->fetchColumn()));
        $mysql->ensureSchemaCurrent();
        foreach (['handoffs/001_grants.sql','release/002_setup.sql'] as $sql) {
            $db->exec(file_get_contents(__DIR__.'/../'.$sql));
        }
        $migrations=new \FormLogic\Services\Suites\SuiteMigrations($db);
        self::assertTrue($migrations->run(true)['ready']);
        self::assertTrue($migrations->run(false)['ready']);
        $files = new FileStorageService(['storagePath'=>"$root/uploads"]);
        $forms = new FormService($mysql,new SQLiteConnection("$root/forms"),null,$files);
        $native = new NativeAppService("$root/native");
        $users = new AppUserService($mysql);
        $packs = new PackService($mysql,$forms,new AppService($mysql,$forms),$users,new HostedAppService(new SandboxRunner(),"$root/hosted"),$native);
        $plans = new PlanService($mysql,$files,['planEnforced'=>false]);
        $_ENV['SUITES_INSTALL']='1';
        $_ENV['SUITES_DISCOVERY']='1';
        $_ENV['SUITES_DELIVERY']='0';
        $_ENV['WORKSPACE_CONNECTION_EPOCH']=bin2hex(random_bytes(24));
        $store = new SuiteStore($mysql,$plans);
        $importer = SuitePackFixture::importer($mysql,$packs,$plans,$native);
        $routes = new SuiteRoutes($mysql,new WorkspaceService($mysql,$native,$users),$native);
        $planner = new SuitePlanner($store,$importer);
        $jobs = new SuiteJobs($store,$planner);
        $home = new SuiteHome($store,$routes,$jobs,$users,$native);
        $config = json_decode((string)getenv('SUITE_CHECK_IDS'),true,16,JSON_THROW_ON_ERROR);
        self::assertNotEmpty($config);
        $specs=array_column(SuiteCatalogue::release()['suites'],null,'id');
        $pins=SuitePackage::pins();
        $blueprints=SuiteBlueprint::all();
        self::assertCount(450,$blueprints);
        $gates=json_decode(file_get_contents(dirname(getenv('WORKSPACE_TEST_PACKS')).'/capabilities.json'),true,32,JSON_THROW_ON_ERROR)['flags'];
        $_ENV['SUITES_HANDOFF_KEY']=bin2hex(random_bytes(32));
        foreach ($config as $code) {
            $owner=SuiteStore::id();
            $db->prepare("INSERT INTO users (id,email,password_hash,name,plan,cloud_until)
                VALUES(?,?,'x','Local suite test','personal',DATE_ADD(NOW(),INTERVAL 30 DAY))")->execute([$owner,$owner.'@example.test']);
            $scope=['siteId'=>'West','businessName'=>'Disposable business'];
            $seen=[];
            $spec=$specs[$code];
            $core=['id'=>$code]+$spec['core'];
            $cases=getenv('SUITE_PILOT_ONLY') ? [$core] : [$core,...$spec['options']];
            foreach ([$core+['repeat'=>false],$core+['repeat'=>true],...array_slice($cases,1)] as $selection) {
                $key=$selection['id'];
                $repeat=$selection['repeat'] ?? false;
                $request=['selections'=>[$key]]+$scope;
                if ($repeat) $request['instanceKey']='Existing-'.$key;
                $t=hrtime(true);
                $plan=$planner->plan($owner,$request);
                $p=hrtime(true);
                self::assertSame([],$plan['blockers'],$key.json_encode($plan['blockers']));
                self::assertEqualsCanonicalizing($selection['apps'],array_column($plan['apps'],'id'));
                self::assertEqualsCanonicalizing($selection['routes'],array_column($plan['connections'],'id'));
                foreach ($plan['apps'] as $app) {
                    self::assertSame(isset($seen[$app['id']])?'reuse':'create',$app['action'],$key.' '.$app['id']);
                }
                $job=$jobs->enqueue($owner,$plan['planId'],$plan['digest'],$plan['planId']);
                $a=hrtime(true);
                self::assertSame($job,$jobs->enqueue($owner,$plan['planId'],$plan['digest'],$plan['planId']));
                $r=hrtime(true);
                // Recreate the worker across leases so completion cannot rely on process state.
                for ($i=0;$i<10;$i++) {
                    (new SuiteWorker($store,$importer,$routes))->run(5);
                    $status=$jobs->status($owner,$job['jobId']);
                    if (in_array($status['state'],['setup_required','succeeded','failed'],true)) break;
                }
                $w=hrtime(true);
                self::assertContains($status['state'],['setup_required','succeeded'],$key.json_encode($status));
                self::assertSame($status['total'],$status['completed']);
                $iid=$status['installationId'];
                $installed=$home->show($owner,$iid);
                $h=hrtime(true);
                self::assertSame(['West',[$key]],[$installed['siteId'],$installed['selections']]);
                self::assertEqualsCanonicalizing($selection['apps'],array_column($installed['apps'],'id'));
                self::assertEqualsCanonicalizing($selection['routes'],array_column($installed['connections'],'id'));
                self::assertContains($installed['home'],$selection['apps']);
                self::assertCount(3,$installed['tiles']);
                self::assertFalse($installed['fullyConnected']);
                $reopen=new NativeAppService("$root/native");
                $versions=[];
                foreach ($installed['apps'] as $app) {
                    $logical=$app['id'];
                    $id=$app['appId'];
                    if (isset($seen[$logical])) self::assertSame($seen[$logical],$id);
                    $seen[$logical]=$id;
                    $pin=$pins[$app['slug']];
                    self::assertSame($pin['version'],$versions[$logical]=$app['version']);
                    $project=$reopen->get($id);
                    self::assertNotNull($project);
                    self::assertSame($pin['project'],SuitePackage::projectDigest($project));
                    self::assertSame($id,$reopen->databaseAppId($id));
                    if ($reopen->hasManagedDatabase($id)) {
                        self::assertSame('ok',$reopen->withDatabase($id,static fn(\PDO $db)=>$db->query('PRAGMA quick_check')->fetchColumn(),true));
                    }
                }
                $refs=array_column($store->rows('SELECT * FROM suite_route_refs WHERE suite_id=?',[$iid]),null,'route_id');
                foreach ($installed['connections'] as $route) {
                    $id=$route['id'];
                    $ref=$refs[$id];
                    $blueprint=$blueprints[$id];
                    self::assertSame([$seen[$route['source']],$seen[$route['destination']]],[$ref['source_id'],$ref['destination_id']]);
                    self::assertSame('West',$ref['site']);
                    self::assertSame([$key],$route['requested_by']);
                    self::assertSame($blueprint['adapterRevision'],$ref['adapter_revision'],$key.' '.$id);
                    self::assertSame($blueprint['supportedFields'],$route['supportedFields']);
                    self::assertFalse($route['enabled']);
                    self::assertFalse($route['ready']);
                    self::assertNull($ref['link_id']);
                }
                self::assertSame(count($seen),(int)$store->sql('SELECT COUNT(*) FROM apps WHERE owner_id=?',[$owner])->fetchColumn());
                self::assertSame(0,(int)$store->sql('SELECT COUNT(*) FROM workspace_links WHERE approved_by=?',[$owner])->fetchColumn());
                self::assertSame(0,(int)$store->sql('SELECT COUNT(*) FROM suite_handoff_grants WHERE owner_id=?',[$owner])->fetchColumn());
                self::assertFalse($installed['needsRepair'],$key);
                self::assertFalse($installed['deliveryEnabled']);
                $closed=$_ENV;
                try {
                    // Turn on only the gates observed for this precise selection. No customer grant is issued.
                    foreach (array_keys($refs) as $route) {
                        foreach ($gates[$route] as $flag) {
                            if (!in_array($flag,['SUITES_HANDOFF_KEY','WORKSPACE_CONNECTION_EPOCH'],true)) $_ENV[$flag]='1';
                        }
                    }
                    $enabled=$home->show($owner,$iid);
                    foreach ($enabled['connections'] as $route) {
                        self::assertTrue($route['ready'],$key.' '.$route['id'].' '.($route['reason']??'unknown'));
                        self::assertTrue($route['releaseMatch']);
                        self::assertFalse($route['enabled']);
                        self::assertSame($refs[$route['id']]['adapter_revision'],$route['adapterRevision']);
                        self::assertNotEmpty($route['remedy']);
                        self::assertSame($route['requiredVersions'],$route['installedVersions']);
                    }
                    $_ENV['SUITES_ROLLOUT']='paused';
                    foreach ($home->show($owner,$iid)['connections'] as $route) {
                        self::assertFalse($route['ready']);
                        self::assertSame('suite_rollout_restricted',$route['reason']);
                    }
                    self::assertSame(0,(int)$store->sql('SELECT COUNT(*) FROM workspace_links WHERE approved_by=?',[$owner])->fetchColumn());
                } finally {
                    $_ENV=$closed;
                }
                $scope=['businessId'=>$installed['businessId'],'siteId'=>'West'];
                $ms=static fn(int $d)=>round($d/1e6);
                fwrite(STDERR,($repeat?'Populated ':'Selection ').json_encode(['id'=>$key,'versions'=>$versions,'routes'=>array_keys($refs),
                    'plan'=>$ms($p-$t),'ack'=>$ms($a-$p),'replay'=>$ms($r-$a),'provision'=>$ms($w-$r),
                    'home'=>$ms($h-$w),'total'=>$ms($h-$t)]).PHP_EOL);
            }
            self::assertCount(1,$home->context($owner)['businesses']);
        }
    }
}
