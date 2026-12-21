<?php
declare(strict_types=1);
namespace FormLogic\Tests\Suites;

use FormLogic\Database\MySQLConnection;
use FormLogic\Services\{AppUserService,FileStorageService,NativeAppService,PackService,PlanService,SoftnPackCatalog};
use FormLogic\Services\Suites\{SuiteCatalogue,SuiteHome,SuiteImporter,SuiteJobs,SuitePlanner,SuiteRoutes,SuiteStore,SuiteWorker};
use FormLogic\Services\Workspace\{PolicyFailure,WorkspaceService};
use PHPUnit\Framework\Assert;
use PDO;

/** Reuse the two real, independently installed apps in a consented custom start.
 * Guest business records are seeded by the existing domain tests. Every subsequent
 * plan, link, preview, decision, retry and receipt uses the production service. */
final class SuiteConsentFixture
{
    private SuiteRoutes $routes;
    private SuiteHome $home;
    private array $scope;
    private string $suite;
    private string $key;

    public static function requested(): bool
    {
        return getenv('FORMLOGIC_TEST_INBOX')==='1' && getenv('APP_ENV')==='testing' && PHP_SAPI==='cli';
    }

    public function __construct(MySQLConnection $mysql, NativeAppService $native, PackService $packs,
        private string $owner, string $tmp, string $a, array $body, string $site='Site A')
    {
        $root=getenv('WORKSPACE_TEST_ROOT');
        Assert::assertTrue(self::requested() && $root && is_dir("$root/data"));
        Assert::assertSame(realpath("$root/data"),realpath($mysql->getConnection()->query('SELECT @@datadir')->fetchColumn()));
        $_ENV['PUBLISHED_SOFTN_PACKS_DIR']=getenv('FORMLOGIC_TEST_CATALOGUE') ?: getenv('WORKSPACE_TEST_PACKS');
        $_ENV['PUBLISHED_SOFTN_PACKS_REVISION']='';
        $_ENV['SUITES_INSTALL']=$_ENV['SUITES_DELIVERY']=$_ENV['SUITES_REVIEW_INBOX']=$_ENV['SUITES_EXTRA_LOOKUPS']='1';
        $plans=new PlanService($mysql,new FileStorageService(['storagePath'=>"$tmp/uploads"]),[]);
        $users=new AppUserService($mysql);
        $store=new SuiteStore($mysql,$plans);
        $importer=new SuiteImporter($mysql,$packs,new SoftnPackCatalog(),$plans,$native);
        $planner=new SuitePlanner($store,$importer);
        $jobs=new SuiteJobs($store,$planner);
        $this->routes=new SuiteRoutes($mysql,new WorkspaceService($mysql,$native,$users),$native);
        $this->home=new SuiteHome($store,$this->routes,$jobs,$users,$native);
        $this->key=$body['recipe'];
        $this->scope=$body;
        $design=SuiteCatalogue::route($this->key);
        $starts=[$design['requested_by'][0]];
        $bindings=[$design['source']=>$a,$design['destination']=>$body['destination']];
        $exclude=array_diff_key(SuiteCatalogue::select($starts)['apps'],$bindings);
        $plan=$planner->plan($owner,[
            'businessId'=>$body['business'],'siteId'=>$site,'selections'=>$starts,'bindings'=>$bindings,
            'acknowledgeCustom'=>true,'exclude'=>array_keys($exclude),'instanceKey'=>bin2hex(random_bytes(6)),
        ]);
        Assert::assertSame([], $plan['blockers'], $this->key.' '.json_encode($plan['blockers']));
        Assert::assertSame(['reuse','reuse'],array_column($plan['apps'],'action'));
        $entry=array_column($plan['connections'],null,'id')[$this->key];
        Assert::assertFalse($entry['enabled']);
        Assert::assertTrue($entry['ready'],$this->key.' '.($entry['reason']??'unavailable'));
        Assert::assertTrue($entry['partial']);
        $job=$jobs->enqueue($owner,$plan['planId'],$plan['digest'],$plan['planId']);
        (new SuiteWorker($store,$importer,$this->routes))->run();
        $job=$jobs->status($owner,$job['jobId']);
        Assert::assertSame('setup_required',$job['state'],$this->key.' '.($job['reason']??'failed'));
        $this->suite=$job['installationId'];
        $home=$this->home->show($owner,$this->suite);
        Assert::assertFalse($home['fullyConnected']);
        Assert::assertSame('draft',array_column($home['connections'],null,'id')[$this->key]['state']);
        $consent=$this->key==='C041' ? 'projectOnly' : 'reviewOnly';
        Assert::assertSame($consent==='reviewOnly' ? 'review_only_consent_required' : 'project_consent_required',
            $this->decision('preview',$body)['code']);
        $this->scope[$consent]=true;
        $extra=\FormLogic\Services\Workspace\MatchedInbox::supports($this->key) ? \FormLogic\Services\Workspace\MatchedInbox::consent($this->key) : null;
        if ($extra) Assert::assertSame('consent_required',$this->decision('preview',[$extra=>false]+$this->scope)['code']);
        Assert::assertSame('owner_review_required',$this->decision('preview',['delegate'=>'other']+$this->scope)['code']);
        Assert::assertSame('stale_revision',$this->decision('preview',['revision'=>2]+$this->scope)['code']);
    }

    private function decision(string $operation,array $input): array
    {
        return $this->routes->review($this->suite,$this->owner,['decisions'=>[
            ['operation'=>$operation,'routeId'=>$this->key]+$input+['revision'=>1],
        ]])['results'][0];
    }

    public function activate(array|callable|null $expected): array
    {
        $p=$this->decision('preview',$this->scope);
        Assert::assertTrue($p['success'],json_encode($p));
        if (is_callable($expected)) $expected($p['preview']['reviewFields']);
        else Assert::assertSame($expected,$p['preview']['reviewFields']);
        $input=['enrol'=>true]+$this->scope;
        Assert::assertSame('stale_preview',$this->decision('activate',['confirm'=>'wrong']+$input)['code']);
        $link=$this->decision('activate',['confirm'=>$p['preview']['digest']]+$input);
        Assert::assertTrue($link['success'],json_encode($link));
        return ['id'=>$link['linkId'],'revision'=>$link['linkRevision'],'digest'=>$p['preview']['digest']];
    }

    public function verify(array $link, callable $inspect): void
    {
        $home=$this->home->show($this->owner,$this->suite);
        $route=array_column($home['connections'],null,'id')[$this->key];
        Assert::assertFalse($home['fullyConnected']);
        Assert::assertTrue($route['enabled'],json_encode($route));
        Assert::assertSame($link['id'],$route['linkId']);
        $flag=$this->key==='C041' ? 'SUITES_EXTRA_LOOKUPS' : 'SUITES_REVIEW_INBOX';
        $_ENV[$flag]='0';
        try {
            try { $inspect(); Assert::fail('Paused route still readable'); }
            catch (PolicyFailure $e) { Assert::assertSame((isset(\FormLogic\Services\Workspace\HireInbox::CONSENT[$this->key]) || isset(\FormLogic\Services\Workspace\DutyReview::PLANS[$this->key]))?'unknown_contract':'adapter_review_required',$e->getMessage()); }
        } finally { $_ENV[$flag]='1'; }
        $inspect();
        fwrite(STDERR,"Inbox proof ".$this->key.PHP_EOL);
    }
}
