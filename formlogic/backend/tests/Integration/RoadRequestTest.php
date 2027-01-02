<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Constants\AppPermissions;
use FormLogic\Services\{AppUserService,SoftnPackCatalog};
use FormLogic\Services\Workspace\{MiningContract,WorkspaceService};
use PDO;
use PHPUnit\Framework\TestCase;

final class RoadRequestTest extends TestCase
{
    use SpecialistFixture { setUp as private initialise; }

    private array $previous=[];
    private WorkspaceService $host;

    protected function setUp(): void
    {
        $this->initialise();
        $this->host=new WorkspaceService($this->mysql,$this->native,new AppUserService($this->mysql));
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

    private function runHost(string $app,string $operation,array $data=[]): array
    {
        return $this->host->run($app,$this->user,['operation'=>$operation]+$data);
    }

    private function installPilot(int $number): string
    {
        $root=getenv('WORKSPACE_TEST_PACKS');
        $src=$root.sprintf('/FL-%03d/pack',$number);
        $meta=json_decode(file_get_contents("$src/pack.json"),true,32,JSON_THROW_ON_ERROR);
        $slug=$meta['slug'];
        $inventory=json_decode(file_get_contents(dirname(__DIR__,4).'/docs/connections/schemas/index.json'),true,64,JSON_THROW_ON_ERROR);
        $expected=$inventory['apps']["FL-$number"];
        self::assertSame($expected['version'],$meta['version']);
        self::assertSame($expected['slug'],$slug);
        self::assertSame($expected['archive_sha256'],hash_file('sha256',"$src/".$meta['softnArchive']));
        $dest="$this->tmp/packs-$number/$slug";
        mkdir($dest,0700,true);
        foreach (['pack.json','install.json',$meta['softnArchive']] as $file) self::assertTrue(copy("$src/$file","$dest/$file"));
        $catalog=new SoftnPackCatalog("$this->tmp/packs-$number");
        $bundle=$this->pack->importPack($catalog->buildInstallablePack($slug,'softn_only'),$this->user,approvedConnectorGrants:[]);
        $id=$bundle['apps'][0]['id'];
        $this->api($id,'/api/bootstrap');
        return $id;
    }

    private function member(array $apps): string
    {
        $id=bin2hex(random_bytes(16));
        $this->db->prepare("INSERT INTO users (id,email,password_hash,name,plan) VALUES (?,?,'x','Example','personal')")
            ->execute([$id,$id.'@example.test']);
        foreach ($apps as $app) {
            $role=bin2hex(random_bytes(16));
            $this->db->prepare("INSERT INTO app_roles(id,app_id,name,is_system,sort_order) VALUES (?,?,?,0,0)")
                ->execute([$role,$app,'Member-'.substr($role,0,8)]);
            $this->db->prepare("INSERT INTO app_users(id,app_id,user_id,role_id,status,joined_at) VALUES (UUID(),?,?,?,'active',NOW())")
                ->execute([$app,$id,$role]);
            $this->db->prepare("INSERT INTO app_role_permissions(id, role_id, form_id, permission) VALUES(UUID(),?,NULL,?)")
                ->execute([$role,AppPermissions::VIEW_ALL_RESPONSES]);
        }
        return $id;
    }

    private function link(string $source,string $dest,string $business,string $recipe,string $from,string $to,bool $allow=false,string $delegate=''): array
    {
        $contract=MiningContract::recipe($recipe);
        $settings=['business'=>$business,'destination'=>$dest,'recipe'=>$recipe,'reference'=>$from,'target'=>$to,
            'delegate'=>$delegate,'role'=>'read','selection'=>array_intersect_key($contract,['fields'=>true,'targetFields'=>true])];
        $preview=$this->runHost($source,'preview',$settings);
        if ($allow) {
            $settings['roadRequest']=true;
            $this->denied('stale_preview',fn()=>$this->runHost($source,'activate',$settings+['confirm'=>$preview['digest'],'enrol'=>true]));
            $preview=$this->runHost($source,'preview',$settings);
            self::assertSame(0,$preview['road']['start']);
            self::assertGreaterThan(450,$preview['road']['end']);
        }
        $link=$this->runHost($source,'activate',$settings+['confirm'=>$preview['digest'],'enrol'=>true]);
        $args=['link'=>$link['id'],'revision'=>$link['revision']];
        if ($recipe==='road') $this->runHost($source,'enable',$args+['confirm'=>$preview['digest']]);
        return $args;
    }

    private string $section='';

    private function pairRoad(): array
    {
        $shift=$this->installPilot(111);
        $road=$this->installPilot(116);
        $this->api($road,'/api/setup',['version'=>1,'site_name'=>'Site A','currency'=>'AUD']);
        // A mine keeps no roads until somebody enters them.
        $roadId=$this->api($road,'/api/roads',['road_code'=>'HR-NORTH','road_name'=>'North haul road','length_metres'=>4800])['road']['id'];
        $this->section=$this->api($road,'/api/sections',['road_id'=>$roadId,'section_code'=>'SEC-N1','section_name'=>'North exit ramp',
            'chainage_start_m'=>0,'chainage_end_m'=>1600,'target_grade_pct_tenths'=>100,'review_category'=>'corrugations'])['section']['id'];
        $this->api($shift,'/api/setup',['version'=>1,'site_name'=>'Site A','site_code'=>'ACT-1',
            'initial_areas'=>[['area_code'=>'PIT-N','name'=>'North pit','zone_type'=>'pit']]]);
        $area=$this->native->withDatabase($shift,fn(PDO $db)=>$db->query("SELECT id FROM areas WHERE area_code='PIT-N'")->fetchColumn());
        $s=$this->api($shift,'/api/shifts',['shift_code'=>'TEST-D','shift_date'=>'2026-04-10','shift_type'=>'day',
            'crew_name'=>'Crew A','supervisor_name'=>'Supervisor A','start_time'=>'06:00','end_time'=>'18:00'])['shift'];
        $create=fn()=>$this->api($shift,'/api/actions',['shift_id'=>$s['id'],'area_id'=>$area,'title'=>'Private road details',
            'category'=>'logistics','priority'=>'critical','original_owner_name'=>'Supervisor A',
            'raised_by'=>'Supervisor A','due_date'=>'2026-04-12'])['action'];
        $entry=$this->api($shift,'/api/entries',['shift_id'=>$s['id'],'area_id'=>$area,'entry_type'=>'maintenance_note',
            'severity'=>'warning','title'=>'Road condition','details'=>'Private detail','logged_by'=>'Supervisor A'])['entry'];
        $business=$this->runHost($shift,'business',['label'=>'Test'])['id'];
        return [$shift,$road,$business,$create,$entry];
    }

    public function testC159AndC160ApprovedRequestAndLiveInspectionWithoutClearance(): void
    {
        [$shift,$road,$business,$create,$entry]=$this->pairRoad();
        $first=$create();
        $delegate=$this->member([$shift,$road]);
        $link=$this->link($shift,$road,$business,'road',$first['id'],$this->section,true,$delegate);
        $run=fn($op,$data=[])=>$this->runHost($shift,$op,$link+$data);
        $proposal=['record'=>$first['id'],'version'=>$first['version']];
        $id=$run('propose',$proposal)['id'];
        $view=$run('inspect');
        $facts=['category'=>'corrugations','severity'=>'high','metres'=>450];
        $approval=['event'=>$id,'confirm'=>$id,'road'=>$facts,'reviewToken'=>$view['events'][0]['reviewToken']];
        $this->denied('stale_record',fn()=>$run('approve',['reviewToken'=>'old']+$approval));
        $this->denied('invalid_road_details',fn()=>$run('approve',['road'=>['metres'=>999999]+$facts]+$approval));
        $this->denied('invalid_road_details',fn()=>$run('approve',['road'=>['notes'=>'Private']+$facts]+$approval));
        $this->denied('invalid_road_details',fn()=>$run('approve',['status'=>'closed']+$approval));
        $this->denied('not_permitted',fn()=>$this->host->run($road,$delegate,$link+['operation'=>'approve']+$approval));
        $_ENV['WORKSPACE_EVENTS']='0';
        $this->denied('delivery_disabled',fn()=>$run('approve',$approval));
        $_ENV['WORKSPACE_EVENTS']='1';
        self::assertSame('queued',$run('approve',$approval)['status']);
        self::assertSame([],$this->api($road,'/api/bootstrap')['requests']);
        $posted=$run('deliver',['event'=>$id]);
        self::assertSame('delivered',$posted['status'],json_encode($posted));
        $receipt=$posted['receipt'];
        self::assertSame($posted,$run('retry',['event'=>$id]));
        self::assertSame($receipt,$run('propose',$proposal)['receipt']);
        // Simulate loss of the host commit after the guest transaction.
        $this->db->prepare("UPDATE workspace_events SET status='queued',receipt=NULL WHERE id=?")->execute([$id]);
        self::assertSame('ack_pending',$run('inspect')['events'][0]['failure_code']);
        self::assertSame($posted,$run('deliver',['event'=>$id]));
        $requests=$this->api($road,'/api/bootstrap')['requests'];
        self::assertCount(1,$requests);
        $r=$requests[0];
        self::assertSame([$receipt,'open',450,'high',$this->section,'corrugations'],
            [$r['id'],$r['status'],$r['chainage_m'],$r['severity'],$r['section_id'],$r['review_category']]);
        self::assertStringContainsString($first['id'],$r['location_ref']);
        self::assertStringNotContainsString('Private',json_encode($r));
        $back=$this->link($road,$shift,$business,'C160',$this->section,$entry['id']);
        $observe=fn()=>$this->runHost($shift,'inspect',$back)['state']['references'];
        self::assertSame([],$observe());
        $this->denied('not_permitted',fn()=>$this->runHost($shift,'propose',$back));
        $work=$this->api($road,'/api/work-orders',['primary_section_id'=>$this->section,'planned_date'=>$r['reported_date'],
            'grader_unit'=>'Unit 1','crew_name'=>'Crew A','task_summary'=>'Grade corrugations',
            'estimated_hours_tenths'=>10,'request_ids'=>[$receipt]])['work_order'];
        $this->api($road,'/api/inspections',['work_order_id'=>$work['id'],'request_id'=>$receipt,
            'inspection_date'=>$r['reported_date'],'outcome'=>'pass','surface_rating'=>5,'inspection_note'=>'Private inspection details']);
        $observation=$observe();
        self::assertSame(['section_ref','inspection_ref','status'],array_keys($observation[0]));
        self::assertSame('pass',$observation[0]['status']);
        self::assertStringNotContainsString('Private',json_encode($observation));
        self::assertSame('open',$this->api($shift,"/api/actions/{$first['id']}")['action']['status']);
        self::assertSame($posted,$run('deliver',['event'=>$id]));
        $this->seed($road,"UPDATE idempotency_keys SET request_hash='mismatch' WHERE scope='requests.create' AND actor_id='workspace-road'");
        $this->denied('receipt_conflict',fn()=>$run('retry',['event'=>$id]));
        self::assertSame('receipt_conflict',$run('inspect')['events'][0]['failure_code']);
        $this->runHost($road,'revoke',$back);
        $this->denied('stale_revision',$observe);
        self::assertCount(1,$this->api($road,'/api/bootstrap')['requests']);
    }

    public function testC159OriginalConsentHeldApprovalsAndStaleAction(): void
    {
        [$shift,$road,$business,$create]=$this->pairRoad();
        $action=$create();
        $facts=['category'=>'spillage_rock','severity'=>'low','metres'=>90];
        $proposal=['record'=>$action['id'],'version'=>$action['version']];
        $activate=fn($allow)=>$this->link($shift,$road,$business,'road',$action['id'],$this->section,$allow);
        $request=function(array $link) use ($proposal,$facts,$shift) {
            $event=$this->runHost($shift,'propose',$link+$proposal);
            self::assertSame('review',$event['status']);
            $view=$this->runHost($shift,'inspect',$link);
            return $link+['event'=>$event['id'],'confirm'=>$event['id'],'road'=>$facts,'reviewToken'=>$view['events'][0]['reviewToken']];
        };
        $original=$activate(false);
        $review=$request($original);
        $this->denied('review_only',fn()=>$this->runHost($shift,'approve',$review));
        $this->runHost($shift,'pause',$original);
        $link=$activate(true);
        $approved=$request($link);
        self::assertSame('queued',$this->runHost($road,'approve',$approved)['status']);
        $this->runHost($shift,'revoke',$link);
        $this->denied('stale_revision',fn()=>$this->runHost($shift,'deliver',$approved));
        $fresh=$activate(true);
        $replacement=$request($fresh);
        $this->denied('stale_record',fn()=>$this->runHost($shift,'approve',['reviewToken'=>$approved['reviewToken']]+$replacement));
        self::assertSame('queued',$this->runHost($road,'approve',$replacement)['status']);
        $this->db->prepare("UPDATE workspace_grants SET site='Elsewhere' WHERE link_id=? AND operation='issue_road'")->execute([$fresh['link']]);
        $this->denied('not_permitted',fn()=>$this->runHost($shift,'deliver',$fresh+['event'=>$replacement['event']]));
        $this->db->prepare("UPDATE workspace_grants SET site='Site A' WHERE link_id=? AND operation='issue_road'")->execute([$fresh['link']]);
        $this->seed($shift,"UPDATE actions SET version=version+1 WHERE id=?",[$action['id']]);
        self::assertSame(['status'=>'conflict','failure'=>'stale_record'],
            $this->runHost($shift,'deliver',$fresh+['event'=>$replacement['event']]));
        self::assertSame([],$this->api($road,'/api/bootstrap')['requests']);
    }
}
