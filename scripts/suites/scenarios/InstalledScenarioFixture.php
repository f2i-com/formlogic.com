<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\{AppUserService, FileStorageService, PlanService, SoftnPackCatalog};
use FormLogic\Services\Suites\{SuiteHome, SuiteImporter, SuiteJobs, SuitePlanner, SuiteRoutes, SuiteStore, SuiteWorker};
use FormLogic\Services\Workspace\WorkspaceService;
use PDO;

require_once getcwd().'/tests/Integration/SpecialistFixture.php';
require_once getcwd().'/tests/Integration/SuiteReviewerFixture.php';

/** Full core installs in the isolated candidate. Only the guest APIs write business records. */
trait InstalledScenarioFixture
{
    use SpecialistFixture { setUp as private prepare; }
    use SuiteReviewerFixture;

    protected array $old;
    protected WorkspaceService $host;
    protected SuiteRoutes $routes;
    protected SuiteHome $home;
    protected string $suite;
    protected string $business;

    protected function setUp(): void
    {
        $this->old = $_ENV;
        self::assertSame('testing', getenv('APP_ENV'));
        $this->prepare();
        self::assertDirectoryExists(getenv('FORMLOGIC_TEST_CATALOGUE'));
        $_ENV['PUBLISHED_SOFTN_PACKS_DIR'] = getenv('FORMLOGIC_TEST_CATALOGUE');
        $_ENV['PUBLISHED_SOFTN_PACKS_REVISION'] = '';
        foreach (['SUITES_INSTALL','SUITES_DISCOVERY','SUITES_DELIVERY','SUITES_REVIEW_INBOX','SUITES_EXTRA_LOOKUPS',
            'SUITES_PRIVATE_LOOKUPS','WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS'] as $flag) {
            $_ENV[$flag] = '1';
        }
        $_ENV['WORKSPACE_CONNECTION_EPOCH'] = bin2hex(random_bytes(24));
        $_ENV['SUITES_HANDOFF_KEY'] = bin2hex(random_bytes(32));
        $this->db->exec(file_get_contents(dirname(__DIR__).'/handoffs/001_grants.sql'));
        $this->db->exec(file_get_contents(dirname(__DIR__).'/release/002_setup.sql'));
    }

    protected function tearDown(): void
    {
        $_ENV = $this->old;
    }

    protected function provision(string $id): array
    {
        $users = new AppUserService($this->mysql);
        $plans = new PlanService($this->mysql, new FileStorageService(['storagePath'=>$this->tmp.'/uploads']), []);
        $store = new SuiteStore($this->mysql, $plans);
        $importer = new SuiteImporter($this->mysql, $this->pack, new SoftnPackCatalog(), $plans, $this->native);
        $planner = new SuitePlanner($store, $importer);
        $jobs = new SuiteJobs($store, $planner);
        $this->host = new WorkspaceService($this->mysql, $this->native, $users);
        $this->routes = new SuiteRoutes($this->mysql, $this->host, $this->native);
        $this->home = new SuiteHome($store, $this->routes, $jobs, $users, $this->native);
        $plan = $planner->plan($this->user, ['businessName'=>'Studio','siteId'=>'Studio','selections'=>[$id]]);
        self::assertSame([], $plan['blockers']);
        $job = $jobs->enqueue($this->user, $plan['planId'], $plan['digest'], $plan['planId']);
        (new SuiteWorker($store, $importer, $this->routes))->run();
        $done = $jobs->status($this->user, $job['jobId']);
        self::assertSame($done['total'], $done['completed']);
        $this->suite = $done['installationId'];
        $dashboard = $this->home->show($this->user, $this->suite);
        $this->business = $dashboard['businessId'];
        foreach ($dashboard['connections'] as $route) self::assertFalse($route['enabled']);
        return $dashboard['bindings'];
    }

    protected function runAs(string $app, string $actor, string $operation, array $body): array
    {
        return $this->host->run($app, $actor, ['operation'=>$operation]+$body);
    }

    /** Choose the single eligible mapping, then consent to this specific projection. */
    protected function activate(string $id, string $a, string $b, array $options): array
    {
        $recipe = $this->runAs($a, $this->user, 'overview', [])['recipes'][$id];
        $scope = $options + ['recipe'=>$id,'business'=>$this->business,'destination'=>$b,'confirmedSite'=>true,
            'zone'=>'Australia/Sydney','expiresAt'=>time()+900,'selection'=>array_intersect_key($recipe,['fields'=>1,'targetFields'=>1])];
        foreach (['reference'=>$a,'target'=>$b] as $key=>$app) {
            $rows = $this->runAs($a, $this->user, 'choices', ['instance'=>$app]+$scope)['rows'];
            if (isset($options[$key])) {
                $rows = array_values(array_filter($rows,static fn($row)=>$row['id']===$options[$key]));
            }
            self::assertCount(1, $rows, "$id $key ".json_encode($rows));
            $scope[$key] = $rows[0]['id'];
        }
        $decide = fn($op,$body) => $this->routes->review($this->suite,$this->user,['decisions'=>[
            ['operation'=>$op,'routeId'=>$id,'revision'=>1]+$body,
        ]])['results'][0];
        $factory = ($recipe['factoryLookup'] ?? false) === true;
        $plain = !$factory && $id!=='C041' && SuiteRoutes::descriptor($id)['workflow']==='lookup';
        $lookup = $id==='C041' || $factory || $plain;
        if ($plain) {
            self::assertFalse($decide('preview',['confirmedSite'=>false]+$scope)['success']);
        } elseif ($factory) {
            self::assertFalse($decide('preview',['factoryMatch'=>false]+$scope)['success']);
            self::assertTrue($scope['factoryMatch'] ?? false);
        } else {
            self::assertSame($lookup?'project_consent_required':'review_only_consent_required', $decide('preview',$scope)['code']);
            $scope[$lookup?'projectOnly':'reviewOnly'] = true;
        }
        $preview = $decide('preview',$scope);
        self::assertTrue($preview['success'],json_encode($preview));
        $digest = $preview['preview']['digest'];
        $link = $decide('activate',$scope+['confirm'=>$digest,'enrol'=>true]);
        self::assertTrue($link['success'],json_encode($link));
        $q = ['link'=>$link['linkId'],'revision'=>$link['linkRevision']];
        if (!$lookup) $this->runAs($a,$this->user,'enable',$q+['confirm'=>$digest]);
        $dashboard = $this->home->show($this->user,$this->suite);
        $route = array_column($dashboard['connections'],null,'id')[$id];
        self::assertTrue($route['enabled'], json_encode($route));
        self::assertSame($link['linkId'],$route['linkId']);
        return [$q,$digest];
    }

    protected function lookup(string $id, string $a, string $b, array $options): array
    {
        [$q] = $this->activate($id,$a,$b,$options);
        self::assertTrue($this->runAs($a,$this->user,'inspect',$q)['state']['destinationOnly']);
        $snapshot = $this->runAs($b,$this->user,'inspect',$q);
        self::assertFalse($snapshot['canPropose']);
        self::assertSame([],$snapshot['events']);
        self::assertCount(1,$snapshot['state']['references']);
        return $snapshot['state']['references'][0];
    }

    protected function review(string $id, string $a, string $b, array $options=[]): array
    {
        $recipient = $options['reviewerId'] ?? $this->user;
        [$q,$digest] = $this->activate($id,$a,$b,$options);
        $send = $q+['confirm'=>$digest];
        $this->denied('not_permitted',fn()=>$this->runAs($b,$this->user,'propose',$send));
        for ($i=0;$i<2;$i++) {
            self::assertSame('review',$this->runAs($a,$this->user,'propose',$send)['status']);
        }
        $inspect = fn()=>$this->runAs($b,$recipient,'inspect',$q)['state'];
        $pending = $inspect();
        self::assertTrue($pending['canRespond']);
        $approve = $q+['confirm'=>$pending['decisionToken']];
        if ($recipient!==$this->user) {
            $approve['manualApproval'] = true;
            $this->denied('not_permitted',fn()=>$this->runAs($b,$this->user,'acknowledge',$approve));
        }
        for ($i=0;$i<2;$i++) {
            self::assertSame('reviewed',$this->runAs($b,$recipient,'acknowledge',$approve)['status']);
        }
        $receipt = $inspect();
        self::assertSame('reviewed',$receipt['requestStatus']);
        self::assertCount(1,$receipt['references']);
        $ledger = $this->db->prepare('SELECT status FROM workspace_events WHERE link_id=?');
        $ledger->execute([$q['link']]);
        self::assertSame(['reviewed'],$ledger->fetchAll(PDO::FETCH_COLUMN));
        return $receipt['references'][0];
    }
}
