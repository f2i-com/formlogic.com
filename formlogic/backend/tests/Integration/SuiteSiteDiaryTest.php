<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\LocalTrials\SiteDiaryTrial;
use FormLogic\Services\{AppUserService,FileStorageService,PlanService,SoftnPackCatalog};
use FormLogic\Services\Suites\{SuiteFailure,SuiteHome,SuiteImporter,SuiteJobs,SuitePackage,SuitePlanner,SuiteRoutes,SuiteStore,SuiteWorker};
use FormLogic\Services\Workspace\{ReviewedApps,WorkspaceService};
use PHPUnit\Framework\TestCase;

final class SuiteSiteDiaryTest extends TestCase
{
    use SpecialistFixture { setUp as private prepare; }

    private array $previous;

    protected function setUp(): void
    {
        $this->previous=$_ENV;
        if (getenv('FORMLOGIC_DIARY_TRIAL')!=='1' || !getenv('FORMLOGIC_DIARY_SOURCES')) {
            self::markTestSkipped('Opt in on a disposable workspace with reviewed application sources.');
        }
        require_once dirname(__DIR__,4).'/scripts/suites/diary/SiteDiaryTrial.php';
        $this->prepare();
        foreach (['SUITES_INSTALL','SUITES_DELIVERY','WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS'] as $key) {
            $_ENV[$key]='1';
        }
        $_ENV['SUITES_REVIEW_INBOX']=$_ENV['SUITES_EXTRA_LOOKUPS']=$_ENV['SUITES_X002_TRIAL']='0';
        $_ENV['WORKSPACE_CONNECTION_EPOCH']=bin2hex(random_bytes(16));
        $_ENV['PUBLISHED_SOFTN_PACKS_DIR']=getenv('WORKSPACE_TEST_PACKS');
        $_ENV['PUBLISHED_SOFTN_PACKS_REVISION']=$_ENV['LOCAL_SOFTN_PACKS_DIR']='';
    }

    protected function tearDown(): void
    {
        $_ENV=$this->previous;
    }

    public function testOnlyExplicitDiaryObservationsAreOfferedForHandoverReview(): void
    {
        $owner=$this->user;
        $users=new AppUserService($this->mysql);
        $plans=new PlanService($this->mysql,new FileStorageService(['storagePath'=>"$this->tmp/uploads"]),[]);
        $store=new SuiteStore($this->mysql,$plans);
        $catalogue=new SoftnPackCatalog();
        $importer=new SuiteImporter($this->mysql,$this->pack,$catalogue,$plans,$this->native);
        $routes=new SuiteRoutes($this->mysql,new WorkspaceService($this->mysql,$this->native,$users),$this->native);
        $planner=new SuitePlanner($store,$importer);
        $jobs=new SuiteJobs($store,$planner);
        $worker=new SuiteWorker($store,$importer,$routes);
        $home=new SuiteHome($store,$routes,$jobs,$users,$this->native);
        $site='Site W';
        $plan=$planner->plan($owner,['selections'=>['S03'],'siteId'=>$site,'businessName'=>'Construction']);
        self::assertSame([],$plan['blockers']);
        $job=$jobs->enqueue($owner,$plan['planId'],$plan['digest'],$plan['planId']);
        $worker->run();
        $result=$jobs->status($owner,$job['jobId']);
        self::assertSame($result['total'],$result['completed'],json_encode($result));
        $suite=$result['installationId'];
        $active=$home->show($owner,$suite);
        $business=$active['businessId'];
        $handover=$active['bindings']['FL-028'];
        self::assertFalse(SuiteRoutes::capability('X001',SuitePackage::pins()['sitepulse-site-diary-softn']['version'],ReviewedApps::VERSION['FL-028'])['ready']);

        // SitePulse is a separate purchase decision. Never add it to public S03.
        $slug='sitepulse-site-diary-softn';
        $plan=$importer->preflight($owner,$business,$site,[$slug=>$slug]);
        self::assertSame([],$plan['blockers']);
        $diary=$store->exclusive($owner,fn()=>$importer->install($owner,$business,$site,$plan['apps'][$slug],
            bin2hex(random_bytes(32))))['appId'];
        $this->api($diary,'/api/setup',['business_name'=>'Construction','owner_name'=>'Local owner','currency'=>'AUD']);
        $addProject=fn($name,$location)=>$this->api($diary,'/api/projects',['project_name'=>$name,'site_address'=>$location,
            'client'=>'PRIVATE CLIENT','status'=>'Active'])['project']['id'];
        $project=$addProject('Project A',$site);
        $second=$addProject('Project B',$site);
        $differentSite=$addProject('Other site','Site E');
        $addDefect=fn($projectId,$title)=>$this->api($diary,'/api/defects',['project_id'=>$projectId,'issue_title'=>$title,
            'status'=>'Open','notes'=>'PRIVATE NOTES'])['defect']['id'];
        $defect=$addDefect($project,'PRIVATE TITLE');
        $differentDefect=$addDefect($differentSite,'Private site E defect');
        $this->api($handover,'/api/setup',['business_name'=>'Construction','defect_liability_days'=>90,
            'default_rooms'=>['Kitchen','Bathroom'],'currency'=>'AUD','date_format'=>'DD/MM/YYYY','version'=>1]);
        $addProperty=fn($code,$location)=>$this->api($handover,'/api/properties',['property_code'=>$code,
            'project_name'=>'Local handover','lot_or_address'=>$location,'state_code'=>'VIC','client_name'=>'PRIVATE CLIENT'])['property']['id'];
        $property=$addProperty('LOT-W',$site);
        $before=$this->api($handover,'/api/bootstrap');
        $trial=new SiteDiaryTrial($this->mysql,$store,$this->native,$importer,$catalogue,getenv('FORMLOGIC_DIARY_SOURCES'));
        $observedAt=gmdate('Y-m-d\TH:i:s\Z',time()-7200);
        $expiresAt=time()+3600;
        $input=compact('suite','diary','project','defect','property','observedAt','expiresAt');
        $preview=fn(array $change=[])=>$trial->preview($owner,$change+$input);
        $this->denied('cross_site',fn()=>$preview(['project'=>$differentSite,'defect'=>$differentDefect]));
        if (getenv('FORMLOGIC_DIARY_MULTI_PROPERTY')==='1') {
            $other=$addProperty('LOT-E','Site E');
            $this->denied('cross_site',fn()=>$preview(['property'=>$other]));
            $before=$this->api($handover,'/api/bootstrap');
        }
        $this->denied('mapping_missing',fn()=>$preview(['project'=>$second]));
        $this->denied('invalid_observation',fn()=>$preview(['observedAt'=>'']));
        $this->denied('invalid_observation',fn()=>$preview(['observedAt'=>gmdate('Y-m-d\TH:i:s\Z',time()+3600)]));
        $this->denied('expired_grant',fn()=>$preview(['expiresAt'=>time()-1]));
        $first=$preview();
        self::assertEqualsCanonicalizing(['site_ref','defect_ref','observed_at'],array_keys($first['fields']));
        self::assertSame(str_replace('Z','.000000Z',$observedAt),$first['fields']['observed_at']['utc']);
        self::assertNotSame($first['fields']['site_ref'],$first['fields']['defect_ref']);
        self::assertDoesNotMatchRegularExpression('/PRIVATE|Site W|LOT-W/',json_encode($first));
        self::assertSame(0,(int)$store->one('SELECT COUNT(*) n FROM workspace_instances WHERE app_id=?',[$diary])['n']);
        $changed=['observedAt'=>gmdate('Y-m-d\TH:i:s\Z',time()-3600)]+$input;
        $this->denied('stale_preview',fn()=>$trial->approve($owner,$changed,$first['digest']));
        $outsider='outside-'.bin2hex(random_bytes(5));
        $store->sql("INSERT INTO users(id,email,password_hash,name,cloud_until) VALUES(?,?,'x','Other owner',DATE_ADD(NOW(),INTERVAL 1 DAY))",
            [$outsider,$outsider.'@example.test']);
        try {
            $trial->preview($outsider,$input);
            self::fail('Wrong owner could inspect the suite');
        } catch (SuiteFailure $failure) {
            self::assertSame('suite_not_found',$failure->getMessage());
        }
        // An owner may manage two businesses at the same physical address.
        $separateBusiness=SuiteStore::id();
        $store->sql('INSERT INTO workspace_businesses(id,owner_id,label,created_at) VALUES(?,?,?,?)',
            [$separateBusiness,$owner,'Separate construction company',time()]);
        $otherPlan=$importer->preflight($owner,$separateBusiness,$site,[$slug=>$slug]);
        self::assertSame([],$otherPlan['blockers']);
        $otherDiary=$store->exclusive($owner,fn()=>$importer->install($owner,$separateBusiness,$site,
            $otherPlan['apps'][$slug],bin2hex(random_bytes(32))))['appId'];
        self::assertNotSame($diary,$otherDiary);
        $this->denied('wrong_installation',fn()=>$preview(['diary'=>$otherDiary]));
        $link=$trial->approve($owner,$input,$first['digest']);
        self::assertSame($link,$trial->approve($owner,$input,$first['digest']));
        $run=fn(string $op,?string $hash=null)=>$trial->run($owner,$link,$op,$hash);
        $this->denied('access_required',fn()=>$trial->run($outsider,$link,'review'));
        $this->denied('review_only',fn()=>$run('apply'));
        $proposal=$run('propose');
        self::assertSame('pending',$proposal['status']);
        self::assertSame($proposal,$run('propose'));
        $review=$run('review');
        self::assertSame($first['fields'],$review['fields']);
        self::assertSame([],$review['local']);
        $this->denied('preview_changed',fn()=>$run('accept','wrong'));
        $store->sql('UPDATE workspace_links SET policy_json=? WHERE id=?',[SuiteStore::json($changed),$link]);
        $this->denied('stale_record',fn()=>$run('accept',$review['digest']));
        $store->sql('UPDATE workspace_links SET policy_json=? WHERE id=?',[SuiteStore::json($input),$link]);
        $_ENV['SUITES_DELIVERY']='0';
        $this->denied('delivery_paused',fn()=>$run('accept',$review['digest']));
        $_ENV['SUITES_DELIVERY']='1';
        self::assertSame('accepted',$run('accept',$review['digest'])['status']);
        $this->denied('already_reviewed',fn()=>$run('accept',$review['digest']));
        $payload=$store->one('SELECT payload_json FROM workspace_events WHERE id=?',[$proposal['id']]);
        self::assertEqualsCanonicalizing(['route','digest'],array_keys(SuiteStore::decode($payload['payload_json'])));
        self::assertGreaterThanOrEqual(4,(int)$store->one('SELECT COUNT(*) n FROM workspace_audit WHERE link_id=?',[$link])['n']);

        $next=['defect'=>$addDefect($project,'Second observation')]+$input;
        $nextLink=$trial->approve($owner,$next,$preview($next)['digest']);
        $trial->run($owner,$nextLink,'propose');
        $decision=$trial->run($owner,$nextLink,'review')['digest'];
        $this->api($diary,'/api/defects/status',['id'=>$next['defect'],'status'=>'Verified']);
        $this->denied('mapping_missing',fn()=>$trial->run($owner,$nextLink,'accept',$decision));
        $store->sql("UPDATE workspace_grants SET fields_json='[]' WHERE link_id=? AND operation='review'",[$link]);
        $this->denied('grant_changed',fn()=>$run('review'));
        $after=$this->api($handover,'/api/bootstrap');
        self::assertSame($before['properties'],$after['properties']);
        self::assertSame([],$after['defects']);
        self::assertSame(0,(int)$this->native->withDatabase($handover,fn(\PDO $db)=>$db->query('SELECT COUNT(*) FROM completion_reports')->fetchColumn()));
    }
}
