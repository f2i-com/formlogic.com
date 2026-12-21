<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use App\Handoff\Rows;
use FormLogic\Services\{AppUserService,FileStorageService,PlanService,SoftnPackCatalog};
use FormLogic\Services\Suites\{SuiteCatalogue,SuiteImporter,SuiteJobs,SuitePlanner,SuiteRoutes,SuiteStore,SuiteWorker};
use FormLogic\Services\Workspace\WorkspaceService;
use FormLogic\Controllers\SuiteSetupController;
use FormLogic\Services\Handoffs\SuiteHandoff;
use FormLogic\Tests\Suites\AuthorityFixtures;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PDO;

require_once __DIR__.'/SpecialistFixture.php';
require_once __DIR__.'/SuiteReviewerFixture.php';
require_once dirname(__DIR__,2).'/src/Services/Handoffs/private/Guest.php';
require_once getenv('FORMLOGIC_HANDOFF_ROOT').'/fixtures/Rows.php';
require_once getenv('FORMLOGIC_RELEASE_ROOT').'/authority-fixtures.php';
require_once getenv('FORMLOGIC_RELEASE_ROOT').'/authority-chain.php';

final class SuiteSetupTest extends TestCase
{
    use SpecialistFixture, SuiteReviewerFixture;

    public static function cases(): iterable
    {
        foreach (explode(',',getenv('FORMLOGIC_HANDOFF_IDS')) as $id) yield $id=>[$id];
    }

    #[DataProvider('cases')]
    public function testOwner(string $id): void
    {
        $prior=$_ENV;
        try {
            $this->exercise($id);
        } finally {
            $_ENV=$prior;
        }
    }

    private function exercise(string $id): void
    {
        $browser=getenv('WORKSPACE_TEST_BROWSER')==='1';
        $file=getenv('WORKSPACE_TEST_ROOT').'/browser.json';
        $seed=$browser && is_file($file)?json_decode(file_get_contents($file),true,20,JSON_THROW_ON_ERROR):null;
        if ($browser) {
            // Each synthetic owner can install a pack once. Reuse an owner only
            // when both apps are new to that account. Keep one independent reviewer.
            $route=SuiteCatalogue::route($id);
            $pairApps=[$route['source'],$route['destination']];
            foreach ($seed['owners']??[] as $owner=>$installed) {
                if (!array_intersect($pairApps,$installed)) {
                    $this->user=$owner;
                    break;
                }
            }
        }
        foreach (['SUITES_DISCOVERY','SUITES_INSTALL','SUITES_DELIVERY','SUITES_HANDOFF_REVIEW','SUITES_OWNER_SETUP',
            'SUITES_PRIVATE_LOOKUPS','SUITES_REVIEW_INBOX','SUITES_EXTRA_LOOKUPS','WORKSPACE_READ','SUITES_RELEASE_REVIEW',
            'WORKSPACE_WRITE','WORKSPACE_EVENTS','SUITES_FINANCE_REVIEW'] as $flag) $_ENV[$flag]='1';
        $_ENV['WORKSPACE_CONNECTION_EPOCH']=$seed['epoch']??bin2hex(random_bytes(24));
        $secret=$_ENV['SUITES_HANDOFF_KEY']=$seed['key']??bin2hex(random_bytes(32));
        $_ENV['PUBLISHED_SOFTN_PACKS_DIR']=getenv('FORMLOGIC_TEST_CATALOGUE');
        $_ENV['PUBLISHED_SOFTN_PACKS_REVISION']='';
        $this->db->exec(file_get_contents(getenv('FORMLOGIC_HANDOFF_ROOT').'/001_grants.sql'));
        $this->db->exec(file_get_contents(getenv('FORMLOGIC_RELEASE_ROOT').'/002_setup.sql'));
        [$a,$b]=$this->pair($id);
        $authority=in_array($id,['C075','C176','C253','C260','C281'],true);
        if ($authority) {
            $f=$this->native->withDatabase($a,fn(PDO $db)=>AuthorityFixtures::seed($id,$db,$this->user,$a),true);
            $this->native->withDatabase($b,fn(PDO $db)=>AuthorityFixtures::destination($id,$db,$f),true);
            $pair=['source'=>$f['source']];
        } else {
            $f=$this->native->withDatabase($a,fn(PDO $left)=>$this->native->withDatabase($b,
                static function(PDO $right) use ($left,$id) {
                    $row=Rows::seed($id,$left,$right);
                    foreach ([$left,$right] as $db) {
                        $table=$db->query("SELECT name FROM sqlite_master WHERE type='table' AND name IN ('settings','app_settings')")->fetchColumn();
                        if (!$db->query("SELECT COUNT(*) FROM $table")->fetchColumn()) Rows::fill($db,[$table=>[]]);
                        $db->exec("UPDATE $table SET setup_completed=1");
                    }
                    return $row;
                },true),true);
            $pair=['source'=>$f['key'],'target'=>$f['target']];
        }
        $reviewer=$this->assign($a,$b,$id!=='C442');
        if ($seed) {
            $this->db->prepare('UPDATE app_users SET user_id=? WHERE user_id=? AND app_id IN (?,?)')
                ->execute([$seed['reviewer'],$reviewer,$a,$b]);
            $reviewer=$seed['reviewer'];
        }
        $design=SuiteCatalogue::route($id);
        $plans=new PlanService($this->mysql,new FileStorageService(['storagePath'=>$this->tmp.'/uploads']),[]);
        $store=new SuiteStore($this->mysql,$plans);
        $importer=new SuiteImporter($this->mysql,$this->pack,new SoftnPackCatalog(),$plans,$this->native);
        $planner=new SuitePlanner($store,$importer);
        $jobs=new SuiteJobs($store,$planner);
        $routes=new SuiteRoutes($this->mysql,new WorkspaceService($this->mysql,$this->native,new AppUserService($this->mysql)),$this->native);
        $starts=[$design['requested_by'][0]];
        $bindings=[$design['source']=>$a,$design['destination']=>$b];
        $exclude=array_diff_key(SuiteCatalogue::select($starts)['apps'],$bindings);
        $plan=$planner->plan($this->user,['businessName'=>'Release trial '.$id,'siteName'=>'Site A',
            'selections'=>$starts,'bindings'=>$bindings,'acknowledgeCustom'=>true,'exclude'=>array_keys($exclude),
            'instanceKey'=>bin2hex(random_bytes(6))]);
        self::assertSame([],$plan['blockers']);
        $entry=array_column($plan['connections'],null,'id')[$id];
        self::assertTrue($entry['ready'],$entry['reason']??'');
        $job=$jobs->enqueue($this->user,$plan['planId'],$plan['digest'],$plan['planId']);
        (new SuiteWorker($store,$importer,$routes))->run();
        $job=$jobs->status($this->user,$job['jobId']);
        self::assertSame('setup_required',$job['state'],$job['reason']??'');
        $suite=$job['installationId'];
        $home=array_column($routes->routes($suite,$this->user),null,'id')[$id];
        self::assertTrue($home['setupEnabled'],json_encode($home));
        $controller=new SuiteSetupController($this->mysql,$this->native,$store);
        $post=function(string $op,array $body=[],int $expected=200,?string $actor=null) use ($id,$suite,$controller): array {
            $req=(new ServerRequestFactory())->createServerRequest('POST','/api/suite-installations/'.$suite.'/setup')
                ->withParsedBody(['route'=>$id,'operation'=>$op]+$body)->withAttribute('userId',$actor??$this->user);
            $result=$controller->handle($req,new Response(),$suite);
            self::assertSame('private, no-store',$result->getHeaderLine('Cache-Control'));
            $raw=(string)$result->getBody();
            self::assertSame($expected,$result->getStatusCode(),$op.' '.substr($raw,0,160));
            return json_decode($raw,true,24,JSON_THROW_ON_ERROR);
        };
        $info=$post('describe');
        self::assertContains($pair['source'],array_column($info['sources'],'id'));
        if (!$authority) {
            self::assertContains($pair['target'],array_column($info['targets'],'id'));
            self::assertContains($reviewer,array_column($info['reviewers'],'id'));
        }
        $form=$post('form',$pair);
        $answers=$authority?$f['answers']:array_intersect_key($f['input'],array_flip(array_column($form['fields'],'key')));
        $evidence=$f['evidence']??'CHECK-01';
        $expires=$f['expires']??time()+3600;
        $input=$pair+compact('answers','evidence','expires')+['revision'=>$form['revision'],'confirmSite'=>true,'confirmEvidence'=>true];
        if (!$authority) $input['reviewer']=$reviewer;
        if ($info['finance']) $input+=['period'=>gmdate('Y-m-d'),'confirmOpenPeriod'=>true,'confirmNoDuplicate'=>true];
        $preview=$post('preview',$input);
        self::assertSame([],$post('describe')['history']);
        if ($browser) {
            if (!$seed) {
                $password=bin2hex(random_bytes(18));
                $this->db->prepare('UPDATE users SET password_hash=? WHERE id IN (?,?)')
                    ->execute([password_hash($password,PASSWORD_DEFAULT),$reviewer,$this->user]);
                $seed=['files'=>$this->tmp.'/native','reviewerEmail'=>$reviewer.'@example.test','reviewer'=>$reviewer,
                    'ownerEmail'=>$this->user.'@example.test','owner'=>$this->user,'ownerPassword'=>$password,
                    'reviewerPassword'=>$password,'key'=>$secret,'epoch'=>$_ENV['WORKSPACE_CONNECTION_EPOCH'],'cases'=>[]];
            }
            if (!isset($seed['owners'][$this->user]) && $this->user!==$seed['owner']) {
                $this->db->prepare('UPDATE users SET password_hash=? WHERE id=?')
                    ->execute([password_hash($seed['ownerPassword'],PASSWORD_DEFAULT),$this->user]);
            }
            $seed['owners'][$this->user]=array_merge($seed['owners'][$this->user]??[],$pairApps);
            $seed['cases'][]=['route'=>$id,'ownerEmail'=>$this->user.'@example.test',
                'purpose'=>$design['purpose'],'finance'=>$info['finance'],'files'=>$this->tmp.'/native',
                'setup'=>['suite'=>$suite,'route'=>$id]+$input];
            self::assertGreaterThan(0,file_put_contents($file,json_encode($seed,JSON_THROW_ON_ERROR)));
            fwrite(STDERR,"Owner browser seed $id\n");
            return;
        }
        $post('describe',[],403,$reviewer);
        $_ENV['SUITES_OWNER_SETUP']='0';
        $post('describe',[],409);
        $_ENV['SUITES_OWNER_SETUP']='1';
        $post('preview',['expires'=>time()-1]+$input,422);
        $post('preview',['confirmSite'=>false]+$input,422);
        $post('preview',['unapproved'=>true]+$input,422);
        if (!$authority) $post('preview',['reviewer'=>$this->user]+$input,409);
        if ($info['finance']) $post('preview',['confirmOpenPeriod'=>false]+$input,422);
        $post('preview',['revision'=>'wrong']+$input,409);
        $post('grant',$input+['manual'=>true,'confirm'=>'wrong'],409);
        self::assertSame([],$post('describe')['history']);
        $grant=$post('grant',$input+['manual'=>true,'confirm'=>$preview['confirm']]);
        self::assertSame('granted',$grant['status']);
        $action=['id'=>$grant['id'],'manual'=>true];
        self::assertSame($grant,$post('describe')['history'][0]);
        if (!$authority) {
            if ($id!=='C442') {
                $post('send',['manual'=>false]+$action,403);
                $sent=$post('send',$action);
                self::assertSame('sent',$sent['status']);
                self::assertSame($sent,$post('send',$action));
            }
            $host=new SuiteHandoff($this->mysql,$this->native,$secret);
            $receipt=$host->recipient($reviewer,'inspect',$grant['id'],'',false);
            self::assertSame($id,$receipt['route']);
            if ($id!=='C442') $host->recipient($reviewer,'reviewed',$grant['id'],$receipt['confirm'],true);
        } else {
            self::assertSame('/suite-installations/'.$suite,$grant['link']);
            $checkWithdrawn=\FormLogic\Tests\Suites\AuthorityChain::review(
                $this->mysql,$this->native,$routes,$suite,$id,$a,$b,$this->user,$reviewer,$expires);
        }
        $post('revoke',$action,403,$reviewer);
        self::assertSame('revoked',$post('revoke',$action)['status']);
        self::assertSame('revoked',$post('revoke',$action)['status']);
        self::assertFalse($post('describe')['history'][0]['canRevoke']);
        if ($authority) $checkWithdrawn();
        else $this->denied('not_permitted',fn()=>$host->recipient($reviewer,'inspect',$grant['id'],'',false));
        fwrite(STDERR,"Owner setup proof $id\n");
    }
}
