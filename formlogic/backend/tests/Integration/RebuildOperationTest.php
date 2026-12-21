<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Constants\AppPermissions;
use FormLogic\Database\{MySQLConnection, SQLiteConnection};
use FormLogic\Services\{AppService, AppUserService, FileStorageService, FormService, HostedAppService, NativeAppService, PackService, SandboxRunner, SoftnPackCatalog};
use FormLogic\Services\Workspace\{MiningContract, PolicyFailure, WorkspaceService};
use PDO;
use PHPUnit\Framework\TestCase;

/** Run with scripts/test-workspace.py. Never falls through to a developer installation. */
final class RebuildOperationTest extends TestCase
{
    private NativeAppService $native;
    private WorkspaceService $links;
    private PackService $pack;
    private AppService $apps;
    private MySQLConnection $mysql;
    private PDO $db;
    private string $tmp;
    private string $user;
    private array $previous=[];

    protected function setUp(): void
    {
        $root=getenv('WORKSPACE_TEST_ROOT');
        if (!$root) self::markTestSkipped('Use scripts/test-workspace.py with local mining projects.');
        $meta=getenv('WORKSPACE_TEST_PACKS').'/FL-113/pack/pack.json';
        if (!is_file($meta) || json_decode(file_get_contents($meta),true)['version']!=='1.0.2') self::markTestSkipped('Use stage-rebuild.py first.');
        $this->tmp=$root.'/'.bin2hex(random_bytes(6));
        mkdir($this->tmp,0700,true);
        $database=getenv('DB_DATABASE');
        self::assertMatchesRegularExpression('/^fl_test_[a-f0-9]{16}$/D',$database);
        self::assertNotEquals(3306,(int)getenv('DB_PORT'));
        $this->mysql=new MySQLConnection(['host'=>'127.0.0.1','port'=>(int)getenv('DB_PORT'),'database'=>$database,
            'username'=>'root','password'=>getenv('DB_PASSWORD'),'charset'=>'utf8mb4','collation'=>'utf8mb4_unicode_ci']);
        $this->db=$this->mysql->getConnection();
        self::assertSame(realpath("$root/data"),realpath($this->db->query('SELECT @@datadir')->fetchColumn()));
        $this->mysql->ensureSchemaCurrent();
        $this->user='owner-'.bin2hex(random_bytes(8));
        $this->db->prepare("INSERT INTO users (id,email,password_hash,name,plan,cloud_until)
            VALUES(?,?,'x','Example','personal',DATE_ADD(NOW(),INTERVAL 30 DAY))")->execute([$this->user,$this->user.'@example.test']);
        $forms=new FormService($this->mysql,new SQLiteConnection("$this->tmp/forms"),null,new FileStorageService(['storagePath'=>"$this->tmp/uploads"]));
        $this->native=new NativeAppService("$this->tmp/native");
        $users=new AppUserService($this->mysql);
        $this->apps=new AppService($this->mysql,$forms);
        $this->pack=new PackService($this->mysql,$forms,$this->apps,$users,new HostedAppService(new SandboxRunner(),"$this->tmp/hosted"),$this->native);
        $this->links=new WorkspaceService($this->mysql,$this->native,$users);
        foreach (['WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS','WORKSPACE_CONNECTION_EPOCH'] as $key) {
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

    private function install(int $number,string $mode='softn_only'): string
    {
        $root=getenv('WORKSPACE_TEST_PACKS');
        $src=$root.sprintf('/FL-%03d/pack',$number);
        $meta=json_decode(file_get_contents("$src/pack.json"),true,32,JSON_THROW_ON_ERROR);
        $slug=$meta['slug'];
        $dest="$this->tmp/packs-$number/$slug";
        if (!is_dir($dest)) {
            mkdir($dest,0700,true);
            foreach (['pack.json','install.json',$meta['softnArchive']] as $file) self::assertTrue(copy("$src/$file","$dest/$file"));
        }
        $catalog=new SoftnPackCatalog("$this->tmp/packs-$number");
        $bundle=$this->pack->importPack($catalog->buildInstallablePack($slug,$mode),$this->user,approvedConnectorGrants:[]);
        $id=$bundle['apps'][0]['id'];
        $this->api($id,'/api/bootstrap');
        return $id;
    }

    private function api(string $id,string $path,?array $body=null): array
    {
        $who=['appId'=>$id,'userId'=>$this->user,'roleId'=>'owner'];
        $res=$this->native->containerRequest($id,[
            'method'=>$body===null?'GET':'POST','path'=>$path,'query'=>'',
            'headers'=>(object)['content-type'=>'application/json','idempotency-key'=>bin2hex(random_bytes(12))],
            'bodyBase64'=>$body===null?'':base64_encode(json_encode($body,JSON_THROW_ON_ERROR)),
        ],$who+['authenticated'=>true,'userRole'=>'owner','formlogic'=>$who],1);
        $text=base64_decode($res['bodyBase64']);
        self::assertContains($res['status'],[200,201],"$path ".substr($text,0,250));
        return json_decode($text,true,64,JSON_THROW_ON_ERROR);
    }

    private function denied(string $code, callable $call): void
    {
        try { $call(); self::fail("Expected $code"); }
        catch (PolicyFailure $e) { self::assertSame($code,$e->getMessage()); }
    }

    private function member(array $apps, bool $write): string
    {
        $id=bin2hex(random_bytes(16));
        $this->db->prepare("INSERT INTO users (id,email,password_hash,name,plan) VALUES (?,?,'x','Example','personal')")
            ->execute([$id,$id.'@example.test']);
        $permissions=[AppPermissions::VIEW_ALL_RESPONSES];
        if ($write) $permissions[]=AppPermissions::EDIT_RESPONSES;
        foreach ($apps as $app) {
            $role=bin2hex(random_bytes(16));
            $this->db->prepare("INSERT INTO app_roles(id,app_id,name,is_system,sort_order) VALUES (?,?,?,0,0)")
                ->execute([$role,$app,'Member-'.substr($role,0,8)]);
            $this->db->prepare("INSERT INTO app_users(id,app_id,user_id,role_id,status,joined_at) VALUES (UUID(),?,?,?,'active',NOW())")
                ->execute([$app,$id,$role]);
            foreach ($permissions as $permission) {
                $this->db->prepare("INSERT INTO app_role_permissions(id, role_id, form_id, permission) VALUES(UUID(),?,NULL,?)")
                    ->execute([$role,$permission]);
            }
        }
        return $id;
    }

    private function connect(string $app,string $destination,string $recipe,string $ref,string $target,string $holding='',string $delegate='',string $role='read',bool $assessment=true): array
    {
        $business=$this->links->run($app,$this->user,['operation'=>'business','label'=>'Mining A'])['id'];
        $data=compact('business','destination','recipe','target','holding','delegate','role')+['reference'=>$ref];
        $contract=MiningContract::recipe($recipe);
        $data['selection']=array_intersect_key($contract,array_flip(['fields','targetFields']));
        if ($recipe==='C157') {
            $this->denied('completion_consent_required',fn()=>$this->links->run($app,$this->user,$data+['operation'=>'preview']));
            $data['completionEvidence']=true;
        } elseif ($assessment) $data['assessment']=true;
        $preview=$this->links->run($app,$this->user,$data+['operation'=>'preview']);
        $this->denied('stale_preview',fn()=>$this->links->run($app,$this->user,$data+['operation'=>'activate','confirm'=>'invalid','enrol'=>true]));
        $link=$this->links->run($app,$this->user,$data+['operation'=>'activate','confirm'=>$preview['digest'],'enrol'=>true]);
        $ctx=['link'=>$link['id'],'revision'=>$link['revision']];
        self::assertSame('read',$link['status']);
        $this->denied($recipe==='standby'?'not_permitted':'read_only',fn()=>$this->links->run($app,$this->user,$ctx+['operation'=>'propose']));
        if ($recipe!=='standby') $this->links->run($app,$this->user,$ctx+['operation'=>'enable','confirm'=>$preview['digest']]);
        return $ctx;
    }


    private function shiftAndPlant(): array
    {
        $shift=$this->install(111);
        $plant=$this->install(113);
        $this->api($shift,'/api/setup',['version'=>1,'site_name'=>'Site A','site_code'=>'ACT-1',
            'initial_areas'=>[['area_code'=>'PIT-N','name'=>'North pit','zone_type'=>'pit']]]);
        $area=$this->native->withDatabase($shift,fn(PDO $db)=>$db->query("SELECT id FROM areas WHERE area_code='PIT-N'")->fetchColumn());
        $code='CAT-793F-04';
        $machines=[];
        foreach ([$plant=>'Site A'] as $app=>$site) {
            $this->api($app,'/api/setup',['version'=>1,'business_name'=>'Plant','site_name'=>$site,'currency'=>'AUD']);
            $machines[$app]=$this->api($app,'/api/machines',['machine_code'=>$code,'name'=>'Haul truck','smu_hours'=>110])['machine']['id'];
        }
        $s1=$this->api($shift,'/api/shifts',['shift_code'=>'TEST-D','shift_date'=>'2026-04-10','shift_type'=>'day',
            'crew_name'=>'Crew A','supervisor_name'=>'Supervisor A','start_time'=>'06:00','end_time'=>'18:00'])['shift'];
        $action=$this->api($shift,'/api/actions',['shift_id'=>$s1['id'],'area_id'=>$area,'title'=>'Inspect drive bearing',
            'equipment_tag'=>$code,'category'=>'mechanical','priority'=>'critical','original_owner_name'=>'Supervisor A',
            'raised_by'=>'Supervisor A','due_date'=>'2026-04-12'])['action'];
        return [$shift,$plant,$s1,$action,$machines,$code];
    }

    private function core(string $plant,string $machine): array
    {
        $component=$this->api($plant,'/api/components',['serial_number'=>'TEST-ENG001','family'=>'Engine','part_number'=>'3516B',
            'internal_notes'=>'Restricted detail'])['component']['id'];
        $fit=$this->api($plant,'/api/fitments',['component_id'=>$component,'machine_id'=>$machine,
            'position'=>'Engine','fitted_at'=>'2026-04-01','fitted_smu'=>110])['fitment']['id'];
        $this->api($plant,"/api/fitments/$fit/remove",['removed_at'=>'2026-04-10','removed_smu'=>160,
            'removal_reason'=>'scheduled_life','next_status'=>'core']);
        return [$component,$fit];
    }

    private function rawRequest(string $app,array $body,string $user='workspace-rebuild'): array
    {
        $request=['method'=>'POST','path'=>'/api/workspace/assessments','query'=>'',
            'headers'=>(object)['content-type'=>'application/json','idempotency-key'=>$body['event']],
            'bodyBase64'=>base64_encode(json_encode($body,JSON_THROW_ON_ERROR))];
        return $this->native->containerRequest($app,$request,
            ['formlogic'=>['appId'=>$app,'userId'=>$user,'roleId'=>'staff']],1,requirePrimary:true);
    }

    public function testOwnerSelectedCoreNativeReceiptAndExactReturn(): void
    {
        [$shift,$plant,$s1,$action,$machines,$code]=$this->shiftAndPlant();
        $ref=$action['id'];
        $member=$this->member([$shift,$plant],true);
        $ctx=$this->connect($shift,$plant,'rebuild',$ref,$machines[$plant],'',$member,'propose');
        $fields=$this->db->prepare("SELECT fields_json FROM workspace_grants WHERE link_id=? AND operation=?");
        $fields->execute([$ctx['link'],'assess']);
        $approved=json_decode($fields->fetchColumn(),true);
        self::assertContains('component_ref',$approved[1]);
        self::assertContains('fault_code',$approved[1]);
        $fields->execute([$ctx['link'],'read']);
        self::assertStringNotContainsString('fault_code',$fields->fetchColumn());
        $use=fn($op,$args=[])=>$this->links->run($plant,$this->user,$ctx+['operation'=>$op]+$args);
        $propose=['operation'=>'propose','record'=>$ref,'version'=>$action['version']];
        $task=$this->links->run($shift,$member,$ctx+$propose);
        $id=$task['id'];
        self::assertSame('review',$task['status']);
        $view=$use('inspect');
        self::assertSame([],$view['state']['assessment']['components']);
        self::assertSame([],$view['state']['assessment']['faults']);
        $approval=['event'=>$id,'confirm'=>$id,'reviewToken'=>$view['events'][0]['reviewToken']];
        $this->denied('invalid_assessment',fn()=>$use('approve',$approval));
        $this->denied('not_permitted',fn()=>$this->links->run($plant,$member,$ctx+['operation'=>'approve']+$approval));
        $this->denied('receiver_required',fn()=>$this->links->run($shift,$this->user,$ctx+['operation'=>'approve']+$approval));
        [$component,$fit]=$this->core($plant,$machines[$plant]);
        self::assertSame([],$this->api($plant,'/api/workspace/fault-codes'));
        $forbidden=$this->native->containerRequest($plant,['method'=>'GET','path'=>'/api/workspace/fault-codes',
            'query'=>'','bodyBase64'=>'','headers'=>(object)[]],['formlogic'=>['appId'=>$plant,'userId'=>$member,'roleId'=>'staff']],1);
        self::assertSame(403,$forbidden['status']);
        $fault=$this->api($plant,'/api/workspace/fault-codes',['code'=>'BEARING','active'=>true,'version'=>0]);
        self::assertSame([$fault],$this->api($plant,'/api/workspace/fault-codes'));
        $choices=$use('inspect')['state']['assessment'];
        self::assertSame($component,$choices['components'][0]['id']);
        self::assertSame('BEARING',$choices['faults'][0]['code']);
        foreach ([[$plant,$member],[$shift,$this->user]] as [$app,$who]) {
            $restricted=$this->links->run($app,$who,$ctx+['operation'=>'inspect']);
            self::assertArrayNotHasKey('assessment',$restricted['state']);
            self::assertStringNotContainsString('TEST-ENG001',json_encode($restricted));
        }
        $core=$choices['components'][0];
        $facts=['component'=>$component,'componentVersion'=>$core['version'],'fitment'=>$fit,'fitmentVersion'=>$core['fitmentVersion'],
            'opened'=>'2026-04-11','faultCode'=>'BEARING','faultVersion'=>$fault['version'],'omitFault'=>false];
        foreach ([['component'=>'missing'],['componentVersion'=>0],['fitmentVersion'=>0],['opened'=>'2026-04-01']] as $bad) {
            $this->denied('stale_component',fn()=>$use('approve',$approval+['assessment'=>$bad+$facts]));
        }
        $this->denied('stale_fault',fn()=>$use('approve',$approval+['assessment'=>['faultCode'=>'UNKNOWN']+$facts]));
        $this->denied('invalid_assessment',fn()=>$use('approve',$approval+['assessment'=>['faultCode'=>'']+$facts]));
        $this->denied('stale_record',fn()=>$use('approve',['reviewToken'=>'stale']+$approval+['assessment'=>$facts]));
        self::assertSame('queued',$use('approve',$approval+['assessment'=>$facts])['status']);
        $payload=$this->db->query("SELECT payload_json FROM workspace_events WHERE id='$id'")->fetchColumn();
        $body=json_decode($payload,true,32,JSON_THROW_ON_ERROR)['assessment'];
        self::assertSame(403,$this->rawRequest($plant,$body,$member)['status']);
        $posted=$use('deliver',['event'=>$id]);
        self::assertSame('delivered',$posted['status'],json_encode($posted));
        $job=$this->native->withDatabase($plant,fn(PDO $db)=>$db->query('SELECT * FROM rebuilds WHERE is_demo=0')->fetch(PDO::FETCH_ASSOC));
        self::assertSame($job['id'],$posted['receipt']);
        self::assertSame('Component assessment. Fault code BEARING',$job['work_scope']);
        self::assertSame($component,$job['component_id']);
        self::assertSame('open',$job['status']);
        $replayed=$this->rawRequest($plant,$body);
        self::assertSame(201,$replayed['status']);
        self::assertSame($job['id'],json_decode(base64_decode($replayed['bodyBase64']),true)['rebuild_id']);
        self::assertSame(409,$this->rawRequest($plant,['opened'=>'2026-04-12']+$body)['status']);
        self::assertSame($posted,$use('deliver',['event'=>$id]));
        $this->db->prepare("UPDATE workspace_events SET status='queued',receipt=NULL WHERE id=?")->execute([$id]);
        self::assertSame('ack_pending',$use('inspect')['events'][0]['failure_code']);
        self::assertSame(['delivered'=>1],$this->links->drain());
        self::assertSame($job['id'],$this->links->run($shift,$member,$ctx+$propose)['receipt']);
        $s2=$this->api($shift,"/api/shifts/{$s1['id']}/handover",[
            'version'=>$s1['version'],'handed_over_by'=>'Supervisor A','handover_summary'=>'Bearing still outstanding',
            'incoming_shift'=>['shift_code'=>'TEST-N','shift_date'=>'2026-04-10','shift_type'=>'night','crew_name'=>'Crew B',
                'supervisor_name'=>'Supervisor B','start_time'=>'18:00','end_time'=>'06:00']])['incoming_shift'];
        $this->api($shift,"/api/shifts/{$s2['id']}/acknowledge",['version'=>$s2['version'],'incoming_supervisor'=>'Supervisor B',
            'safety_briefing_confirmed'=>true,'critical_risks_reviewed'=>true,'follow_up_assignments'=>[
                ['action_id'=>$ref,'assigned_owner_name'=>'Fitter C','note'=>'Review on night shift']]]);
        $s3=$this->api($shift,'/api/shifts',['shift_code'=>'TEST-D2','shift_date'=>'2026-04-11','shift_type'=>'day',
            'crew_name'=>'Crew C','supervisor_name'=>'Supervisor C','start_time'=>'06:00','end_time'=>'18:00','previous_shift_id'=>$s2['id']])['shift'];
        $carried=$this->api($shift,"/api/actions/$ref")['action'];
        self::assertSame($s1['id'],$carried['origin_shift_id']);
        self::assertSame($s3['id'],$carried['current_shift_id']);
        self::assertSame($action['raised_at'],$carried['raised_at']);
        self::assertSame('Supervisor A',$carried['original_owner_name']);
        self::assertSame('Fitter C',$carried['current_owner_name']);
        self::assertSame(2,$carried['shifts_carried_count']);
        $repeat=$this->links->run($shift,$member,$ctx+['version'=>$carried['version']]+$propose);
        self::assertSame(['id'=>$id]+$posted,$repeat);
        self::assertCount(1,$use('inspect')['events']);
        self::assertSame(1,$this->native->withDatabase($plant,fn(PDO $db)=>$db->query('SELECT COUNT(*) FROM rebuilds WHERE is_demo=0')->fetchColumn()));
        for ($day=12;$day<=15;$day++) {
            $this->api($plant,"/api/rebuilds/{$job['id']}/advance",['entered_at'=>'2026-04-'.$day]);
        }
        $done=$this->api($plant,"/api/rebuilds/{$job['id']}/complete",['completed_at'=>'2026-04-16',
            'outcome'=>'serviceable','actual_cost_cents'=>19240000])['rebuild'];
        $this->db->prepare("UPDATE workspace_events SET receipt='different-job' WHERE id=?")->execute([$id]);
        $this->denied('reviewed_request_required',fn()=>$this->connect($plant,$shift,'C157',$job['id'],$ref));
        $this->db->prepare("UPDATE workspace_events SET receipt=? WHERE id=?")->execute([$job['id'],$id]);
        $completion=$this->connect($plant,$shift,'C157',$job['id'],$ref);
        $fields->execute([$completion['link'],'read']);
        self::assertContains('completion_at',json_decode($fields->fetchColumn(),true)[0]);
        $offer=$this->links->run($plant,$this->user,$completion+['operation'=>'propose','record'=>$job['id'],'version'=>$done['version']]);
        self::assertSame('review',$offer['status']);

        $proof=$this->links->run($shift,$this->user,$completion+['operation'=>'inspect']);
        $return=$proof['events'][0];
        self::assertSame($id,$return['causation_id']);
        self::assertMatchesRegularExpression('/T\d\d:\d\d:\d\dZ$/D',$return['date']);
        self::assertSame('reviewed',$this->links->run($shift,$this->user,$completion+['operation'=>'acknowledge',
            'event'=>$offer['id'],'reviewToken'=>$return['reviewToken']])['status']);
        $after=$this->api($shift,"/api/actions/$ref")['action'];
        self::assertSame($carried['status'],$after['status']);
        self::assertSame($carried['version'],$after['version']);
    }

    public function testReviewOnlyStaleFaultAndDeliberateOmissionAfterReapproval(): void
    {
        [$shift,$plant,,$action,$machines]=$this->shiftAndPlant();
        $ref=$action['id'];
        $ctx=$this->connect($shift,$plant,'rebuild',$ref,$machines[$plant],assessment:false);
        $call=fn($link,$op,$args=[])=>$this->links->run($plant,$this->user,$link+['operation'=>$op]+$args);
        $propose=['record'=>$ref,'version'=>$action['version']];
        $id=$call($ctx,'propose',$propose)['id'];
        self::assertArrayNotHasKey('assessment',$call($ctx,'inspect')['state']);
        $this->denied('review_only',fn()=>$call($ctx,'approve',['event'=>$id,'confirm'=>$id]));
        $call($ctx,'pause');
        $ctx=$this->connect($shift,$plant,'rebuild',$ref,$machines[$plant]);
        $use=fn($op,$args=[])=>$call($ctx,$op,$args);
        self::assertSame($id,$use('propose',$propose)['id']);
        [$component,$fit]=$this->core($plant,$machines[$plant]);
        $this->api($plant,'/api/workspace/fault-codes',['code'=>'COOLING','active'=>true,'version'=>0]);
        $view=$use('inspect');
        $core=$view['state']['assessment']['components'][0];
        $facts=['component'=>$component,'componentVersion'=>$core['version'],'fitment'=>$fit,'fitmentVersion'=>$core['fitmentVersion'],
            'opened'=>'2026-04-11','faultCode'=>'COOLING','faultVersion'=>1,'omitFault'=>false];
        $args=['event'=>$id,'confirm'=>$id,'reviewToken'=>$view['events'][0]['reviewToken'],'assessment'=>$facts];
        self::assertSame('queued',$use('approve',$args)['status']);
        $this->api($plant,'/api/workspace/fault-codes',['code'=>'COOLING','active'=>false,'version'=>1]);
        self::assertSame([['code'=>'COOLING','active'=>0,'version'=>2]],$this->api($plant,'/api/workspace/fault-codes'));
        self::assertSame([],$use('inspect')['state']['assessment']['faults']);
        self::assertSame(['status'=>'conflict','failure'=>'stale_fault'],$use('deliver',['event'=>$id]));
        self::assertSame([],$use('inspect')['state']['jobs']);
        self::assertSame('review',$use('propose',$propose)['status']);
        $args['reviewToken']=$use('inspect')['events'][0]['reviewToken'];
        $args['assessment']=['faultCode'=>'','faultVersion'=>0,'omitFault'=>true]+$facts;
        self::assertSame('queued',$use('approve',$args)['status']);
        self::assertSame(['delivered'=>1],$this->links->drain());
        $restored=$this->api($plant,'/api/workspace/fault-codes',['code'=>'COOLING','active'=>true,'version'=>2]);
        self::assertSame(3,$restored['version']);
        self::assertSame('Component assessment',$this->native->withDatabase($plant,fn(PDO $db)=>
            $db->query('SELECT work_scope FROM rebuilds WHERE is_demo=0')->fetchColumn()));
    }
}
