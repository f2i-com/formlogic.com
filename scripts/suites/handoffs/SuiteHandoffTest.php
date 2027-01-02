<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use App\Handoff\{Rule,Rows};
use FormLogic\Services\{AppUserService,FileStorageService,PlanService,SoftnPackCatalog};
use FormLogic\Services\Handoffs\SuiteHandoff;
use FormLogic\Controllers\SuiteHandoffController;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use FormLogic\Services\Suites\{SuiteCatalogue,SuiteImporter,SuiteJobs,SuitePackage,SuitePlanner,SuiteRoutes,SuiteStore,SuiteWorker};
use FormLogic\Services\Workspace\{WorkspaceService,PolicyFailure};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PDO;

require_once __DIR__.'/SpecialistFixture.php';
require_once __DIR__.'/SuiteReviewerFixture.php';
$base=getenv('FORMLOGIC_HANDOFF_ROOT');
require_once dirname(__DIR__,2).'/src/Services/Handoffs/private/Guest.php';
require_once $base.'/fixtures/Rows.php';

final class SuiteHandoffTest extends TestCase
{
    use SpecialistFixture, SuiteReviewerFixture;

    public static function cases(): iterable
    {
        foreach (explode(',',getenv('FORMLOGIC_HANDOFF_IDS')) as $id) {
            require_once dirname(__DIR__,2).'/src/Services/Handoffs/private/rules/'.Rule::group($id).'.php';
            foreach ($id==='C442'?['lookup']:['reviewed','rejected'] as $decision) yield "$id-$decision"=>[$id,$decision];
        }
    }

    private function fixture(string $id,string $a,string $b): array
    {
        return $this->native->withDatabase($a,fn(PDO $left)=>$this->native->withDatabase($b,
            function(PDO $right) use ($left,$id) {
                $fixture=Rows::seed($id,$left,$right);
                $release=SuiteCatalogue::release();
                foreach (['source'=>$left,'destination'=>$right] as $side=>$db) {
                    $schema=SuitePackage::pins()[$release['apps'][SuiteCatalogue::route($id)[$side]]['slug']]['schema'];
                    self::assertGreaterThanOrEqual(3,$schema);
                    self::assertSame($schema,(int)$db->query('PRAGMA user_version')->fetchColumn());
                    $table=$db->query("SELECT name FROM sqlite_master WHERE type='table' AND name IN ('settings','app_settings')")->fetchColumn();
                    if (!$db->query("SELECT COUNT(*) FROM $table")->fetchColumn()) Rows::fill($db,[$table=>[]]);
                    $db->exec("UPDATE $table SET setup_completed=1");
                    self::assertSame(0,(int)$db->query('SELECT COUNT(*) FROM suite_handoff_releases')->fetchColumn());
                }
                return $fixture;
            },true),true);
    }

    #[DataProvider('cases')]
    public function testInstalled(string $id,string $decision): void
    {
        $prior=$_ENV;
        try {
            foreach (['SUITES_DISCOVERY','SUITES_INSTALL','SUITES_DELIVERY','SUITES_HANDOFF_REVIEW',
                'SUITES_PRIVATE_LOOKUPS','SUITES_REVIEW_INBOX','SUITES_EXTRA_LOOKUPS','WORKSPACE_READ',
                'WORKSPACE_WRITE','WORKSPACE_EVENTS','SUITES_FINANCE_REVIEW'] as $flag) $_ENV[$flag]='1';
            $_ENV['WORKSPACE_CONNECTION_EPOCH']=bin2hex(random_bytes(24));
            $_ENV['PUBLISHED_SOFTN_PACKS_DIR']=getenv('FORMLOGIC_TEST_CATALOGUE');
            $_ENV['PUBLISHED_SOFTN_PACKS_REVISION']='';
            [$a,$b]=$this->pair($id);
            $fixture=$this->fixture($id,$a,$b);
            $reviewer=$this->assign($a,$b,$id!=='C442');
            $other=$this->assign($a,$b);
            $data=['id'=>bin2hex(random_bytes(16)),'route'=>$id,'receiver'=>$b,'key'=>$fixture['key'],
                'input'=>$fixture['input'],'expires'=>time()+1800,'evidence'=>'ATTEST01','certify'=>true];
            $path='/api/suite/releases';
            $guest=$this->api($a,$path,$data);
            self::assertSame($data['id'],$guest['id']);
            self::assertSame($guest,$this->api($a,$path,$data));
            self::assertSame([],$this->api($b,'/api/suite/inbox')['history']);
            $this->db->exec(file_get_contents(getenv('FORMLOGIC_HANDOFF_ROOT').'/001_grants.sql'));
            $design=SuiteCatalogue::route($id);
            $plans=new PlanService($this->mysql,new FileStorageService(['storagePath'=>$this->tmp.'/uploads']),[]);
            $store=new SuiteStore($this->mysql,$plans);
            $importer=new SuiteImporter($this->mysql,$this->pack,new SoftnPackCatalog(),$plans,$this->native);
            $planner=new SuitePlanner($store,$importer);
            $jobs=new SuiteJobs($store,$planner);
            $users=new AppUserService($this->mysql);
            $workspace=new WorkspaceService($this->mysql,$this->native,$users);
            $routes=new SuiteRoutes($this->mysql,$workspace,$this->native);
            $starts=[$design['requested_by'][0]];
            $bindings=[$design['source']=>$a,$design['destination']=>$b];
            $exclude=array_diff_key(SuiteCatalogue::select($starts)['apps'],$bindings);
            $plan=$planner->plan($this->user,['businessName'=>'Handoff trial','siteName'=>'Site A',
                'selections'=>$starts,'bindings'=>$bindings,'acknowledgeCustom'=>true,'exclude'=>array_keys($exclude),
                'instanceKey'=>bin2hex(random_bytes(6))]);
            self::assertSame([],$plan['blockers']);
            self::assertSame(['reuse','reuse'],array_column($plan['apps'],'action'));
            $entry=array_column($plan['connections'],null,'id')[$id];
            self::assertTrue($entry['ready']);
            self::assertTrue($entry['partial']);
            self::assertFalse($entry['enabled']);
            self::assertNull($entry['recipe']);
            $job=$jobs->enqueue($this->user,$plan['planId'],$plan['digest'],$plan['planId']);
            (new SuiteWorker($store,$importer,$routes))->run();
            $job=$jobs->status($this->user,$job['jobId']);
            self::assertSame('setup_required',$job['state'],$job['reason']??'');
            $scope=['suite'=>$job['installationId'],'route'=>$id,'id'=>$data['id'],'target'=>$fixture['target'],
                'reviewer'=>$reviewer,'permission'=>$entry['requires'],'fields'=>$design['fields'],
                'confirmSite'=>true,'confirmEvidence'=>true];
            $finance=in_array('finance',$design['policies'],true);
            if ($finance) $scope+=['period'=>gmdate('Y-m-d'),'confirmOpenPeriod'=>true,'confirmNoDuplicate'=>true];
            $secret=$_ENV['SUITES_HANDOFF_KEY']=bin2hex(random_bytes(32));
            $host=new SuiteHandoff($this->mysql,$this->native,$secret);
            $controller=new SuiteHandoffController($this->mysql,$this->native,$store);
            $post=function(string $actor,array $body,int $expected=200) use ($controller): array {
                $request=(new ServerRequestFactory())->createServerRequest('POST','/api/suite-handoffs')
                    ->withParsedBody($body)->withAttribute('userId',$actor);
                $result=$controller->handle($request,new Response());
                self::assertSame('private, no-store',$result->getHeaderLine('Cache-Control'));
                self::assertSame($expected,$result->getStatusCode(),(string)$result->getBody());
                return json_decode((string)$result->getBody(),true,32,JSON_THROW_ON_ERROR);
            };
            $request=['id'=>$data['id'],'operation'=>'inspect'];
            $owner=fn(string $op,string $token='',bool $manual=false)=>$host->run($this->user,$op,$scope,$token,$manual);
            $member=fn(string $op,string $token='',bool $manual=false)=>$host->run($reviewer,$op,$scope,$token,$manual);
            $preview=$owner('preview');
            self::assertSame($preview,$post($this->user,['operation'=>'preview','scope'=>$scope]));
            $post('', $request,403);
            $facts=$preview['fields'];
            self::assertSame($design['fields'],array_keys($facts));
            foreach ($facts as $field=>$v) {
                if (str_ends_with($field,'_ref')) self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D',$v);
            }
            $access=$decision==='lookup'?'lookup':'inspect';
            $this->denied('not_permitted',fn()=>$member($access));
            $this->denied('consent_required',fn()=>$host->run($this->user,'preview',['permission'=>'workforce']+$scope));
            $this->denied('stale_preview',fn()=>$owner('grant','other',true));
            $grant=$owner('grant',$preview['confirm'],true);
            self::assertSame($grant,$post($this->user,['operation'=>'grant','scope'=>$scope,'manual'=>true,'confirm'=>$preview['confirm']]));
            $post($other,$request,403);
            $post($this->user,$request,403);
            $epoch=$_ENV['WORKSPACE_CONNECTION_EPOCH'];
            $_ENV['WORKSPACE_CONNECTION_EPOCH']=bin2hex(random_bytes(24));
            $this->denied('mapping_changed',fn()=>$member($access));
            $_ENV['WORKSPACE_CONNECTION_EPOCH']=$epoch;
            $this->denied('mapping_changed',fn()=>$host->run($reviewer,$access,['target'=>'missing']+$scope));
            $this->denied('not_permitted',fn()=>$host->run($other,$access,$scope));
            $this->denied('not_permitted',fn()=>$owner($access));
            $suspend=$this->db->prepare('UPDATE app_users SET status=? WHERE user_id=? AND app_id=?');
            $suspend->execute(['suspended',$reviewer,$a]);
            $this->denied('membership_changed',fn()=>$member($access));
            $suspend->execute(['active',$reviewer,$a]);
            if ($decision==='lookup') {
                $_ENV['WORKSPACE_WRITE']=$_ENV['WORKSPACE_EVENTS']='0';
                $this->denied('not_permitted',fn()=>$owner('send',$grant['sendToken']));
                $this->denied('not_permitted',fn()=>$member('reviewed','',true));
                for ($i=0;$i<2;$i++) self::assertSame($facts,$member('lookup')['fields']);
                self::assertSame(['status'=>'lookup','fields'=>$facts,'route'=>$id,'purpose'=>$design['purpose']],$post($reviewer,$request));
                self::assertSame([],$this->api($b,'/api/suite/inbox')['history']);
            } else {
                $this->denied('not_sent',fn()=>$member('inspect'));
                $this->denied('stale_preview',fn()=>$owner('send','old'));
                self::assertSame('sent',$post($this->user,['operation'=>'send','scope'=>$scope,'confirm'=>$grant['sendToken']])['status']);
                self::assertSame('sent',$owner('send',$grant['sendToken'])['status']);
                self::assertSame(['pending'],array_column($this->api($b,'/api/suite/inbox')['history'],'status'));
                $received=$member('inspect');
                self::assertSame($received+['route'=>$id,'purpose'=>$design['purpose']],$post($reviewer,$request));
                self::assertSame($finance?[]:$facts,$received['fields']);
                $confirm=$received['confirm'];
                $this->denied('manual_approval_required',fn()=>$member($decision,$confirm));
                $this->denied('stale_preview',fn()=>$member($decision,'old',true));
                $this->denied('not_permitted',fn()=>$owner($decision,$confirm,true));
                $posted=$post($reviewer,['operation'=>$decision,'id'=>$data['id'],'confirm'=>$confirm,'manual'=>true]);
                self::assertSame($decision,$posted['status']);
                for ($i=0;$i<2;$i++) {
                    $done=$member($decision,$confirm,true);
                    self::assertSame($decision,$done['status']);
                    self::assertSame($decision==='reviewed'?$facts:[],$done['fields']);
                }
                $this->denied('already_decided',fn()=>$member($decision==='reviewed'?'rejected':'reviewed',$confirm,true));
                $history=$this->api($b,'/api/suite/inbox')['history'];
                self::assertSame([$data['id']],array_column($history,'id'));
                self::assertSame([$decision],array_column($history,'status'));
                self::assertArrayNotHasKey('fields',$history[0]);
            }
            $_ENV['SUITES_HANDOFF_REVIEW']='0';
            $this->denied('adapter_unavailable',fn()=>$member($access));
            $_ENV['SUITES_HANDOFF_REVIEW']='1';
            if ($decision==='rejected') {
                $host->revoke($this->user,$data['id']);
                $this->denied('not_permitted',fn()=>$member($access));
            } else {
                $this->api($a,$path.'/'.$data['id'].'/withdraw',['confirmWithdrawal'=>true]);
                $this->denied('release_unavailable',fn()=>$member($access));
            }
            fwrite(STDERR,"Handoff proof $id $decision".PHP_EOL);
        } finally { $_ENV=$prior; }
    }
}
