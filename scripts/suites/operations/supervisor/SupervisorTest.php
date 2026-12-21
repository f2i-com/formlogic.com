<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Controllers\NativeAppController;
use FormLogic\Services\{AppUserService, FileStorageService, FlowService, PlanService, RuntimeEngineService};
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use PDO;
use PHPUnit\Framework\TestCase;

require_once getcwd().'/tests/Integration/SpecialistFixture.php';
require_once getcwd().'/tests/Integration/SuiteReviewerFixture.php';

final class SupervisorTest extends TestCase
{
    use SpecialistFixture, SuiteReviewerFixture;

    private NativeAppController $controller;
    private string $shiftApp;
    private AppUserService $users;

    private function submit(string $user, string $path, array $body, int $expected, string $method='POST', bool $bind=true): array
    {
        $app = $this->apps->getApp($this->shiftApp);
        $role = $user === $this->user ? 'owner' : $this->users->getAppUser($this->shiftApp,$user)['roleId'];
        $identity = ['formlogic'=>['appId'=>$this->shiftApp,'userId'=>$user,'roleId'=>$role]];
        if ($bind) {
            $url = 'http://127.0.0.1:8300/api/app/'.$app['slug'].'/native/request';
            $request = (new ServerRequestFactory())->createServerRequest('POST',$url,['REMOTE_ADDR'=>'127.0.0.1'])
                ->withAttribute('userId',$user)->withHeader('Content-Type','application/json')
                ->withParsedBody(['method'=>$method,'path'=>$path,'body'=>$body,'headers'=>[
                    'content-type'=>'application/json','idempotency-key'=>bin2hex(random_bytes(12)),
                    'x-role'=>'owner','x-formlogic-user-id'=>$this->user]]);
            $answer = $this->controller->runtime($request,new Response(),['slug'=>$app['slug']]);
            $content = (string)$answer->getBody();
            if ($answer->getStatusCode() !== 200) {
                self::assertSame(403,$answer->getStatusCode(),substr($content,0,250));
                self::assertSame(403,$expected,substr($content,0,250));
                return [];
            }
            $raw = json_decode($content,true,24,JSON_THROW_ON_ERROR)['result'];
        } else $raw = $this->native->containerRequest($this->shiftApp,[
            'method'=>$method,'path'=>$path,'query'=>'',
            'headers'=>(object)['content-type'=>'application/json','idempotency-key'=>bin2hex(random_bytes(12)),
                'x-role'=>'owner','x-formlogic-user-id'=>$this->user],
            'bodyBase64'=>base64_encode(json_encode($body,JSON_THROW_ON_ERROR)),
        ], $identity, 1);
        $text = base64_decode($raw['bodyBase64']);
        self::assertSame($expected,$raw['status'],"$method $path ".substr($text,0,260));
        return json_decode($text,true,16,JSON_THROW_ON_ERROR);
    }

    public function testPopulatedUpgrade(): void
    {
        $slug = 'fl-111-mine-shift-handover';
        $project = $this->native->project($this->install('111'));
        $catalog = new \FormLogic\Services\SoftnPackCatalog(dirname(getenv('WORKSPACE_TEST_PACKS')).'/baseline');
        $legacy = $this->pack->importPack($catalog->buildInstallablePack($slug,'softn_only'),$this->user,
            approvedConnectorGrants:[])['apps'][0]['id'];
        self::assertSame(2,$this->api($legacy,'/api/health')['schema_version']);
        $config = $this->api($legacy,'/api/setup',['version'=>1,'site_name'=>'Studio','site_code'=>'WEST',
            'initial_areas'=>[['area_code'=>'PIT-N','name'=>'North pit','zone_type'=>'pit']]]);
        $day = $this->api($legacy,'/api/shifts',['shift_code'=>'DAY','shift_date'=>'2026-04-10','shift_type'=>'day',
            'crew_name'=>'Crew A','supervisor_name'=>'Alex','start_time'=>'06:00','end_time'=>'18:00'])['shift'];
        $fault = $this->api($legacy,'/api/actions',['shift_id'=>$day['id'],'area_id'=>$config['areas'][0]['id'],
            'title'=>'Existing fault','category'=>'mechanical','priority'=>'critical','original_owner_name'=>'Alex',
            'raised_by'=>'Alex'])['action'];
        $path = '/api/actions/'.$fault['id'];
        $snapshot = fn() => $this->native->withDatabase($legacy,static fn(PDO $db)=>array_map(
            static fn($table)=>$db->query("SELECT * FROM $table ORDER BY id")->fetchAll(PDO::FETCH_ASSOC),
            ['actions','action_history','shifts','areas']),true);
        $before = $snapshot();
        $this->native->install($legacy,$project,1);
        $run = function(string $url, ?array $body=null) use ($legacy): array {
            return $this->native->containerRequest($legacy,['method'=>$body === null ? 'GET':'POST','path'=>$url,'query'=>'',
                'headers'=>(object)['content-type'=>'application/json'],
                'bodyBase64'=>$body === null ? '':base64_encode(json_encode($body,JSON_THROW_ON_ERROR))],
                ['formlogic'=>['appId'=>$legacy,'userId'=>$this->user,'roleId'=>'owner']],2);
        };
        $response = $run('/api/health');
        self::assertSame(200,$response['status'],substr(base64_decode($response['bodyBase64']),0,250));
        self::assertSame(3,json_decode(base64_decode($response['bodyBase64']),true)['schema_version']);
        self::assertSame(403,$run("$path/resolve",['version'=>$fault['version']])['status']);
        self::assertSame(0,$this->native->withDatabase($legacy,static fn(PDO $db)=>$db->query(
            "SELECT COUNT(*) FROM critical_origins")->fetchColumn(),true));
        self::assertSame($before,$snapshot());
    }

    public function testCriticalSupervisorClosure(): void
    {
        $app = $this->shiftApp = $this->install('111');
        $other = $this->install('113');
        $this->users = new AppUserService($this->mysql);
        if ($this->apps->getApp($app)['status'] === 'draft') {
            $this->apps->publishApp($app,'Isolated supervisor trial',$this->user);
        }
        $plans = new PlanService($this->mysql,new FileStorageService(['storagePath'=>$this->tmp.'/uploads']),[]);
        $this->controller = new NativeAppController($this->apps,$this->users,$this->native,$plans,
            new FlowService($this->mysql),new RuntimeEngineService($this->mysql));
        $supervisor = $this->assign($app,$other);
        $wrong = $this->assign($app,$other);
        $reader = $this->assign($app,$other,false);
        $role = $this->users->getAppUser($app,$wrong)['roleId'];
        $this->db->prepare("UPDATE app_roles SET name='Supervisor' WHERE id=? AND app_id=?")->execute([$role,$app]);
        self::assertSame(3,$this->api($app,'/api/health')['schema_version']);
        $this->api($app,'/api/setup',['version'=>1,'site_name'=>'Studio','site_code'=>'WEST',
            'initial_areas'=>[['area_code'=>'PIT-N','name'=>'North pit','zone_type'=>'pit']]]);
        $value = fn($sql) => $this->native->withDatabase($app,fn(PDO $db)=>$db->query($sql)->fetchColumn(),true);
        $area = $value("SELECT id FROM areas WHERE area_code='PIT-N'");
        $day = $this->api($app,'/api/shifts',['shift_code'=>'TEST-D','shift_date'=>'2026-04-10','shift_type'=>'day',
            'crew_name'=>'Crew A','supervisor_name'=>'Alex','start_time'=>'06:00','end_time'=>'18:00'])['shift'];
        $new = ['shift_id'=>$day['id'],'area_id'=>$area,'title'=>'Steering fault','equipment_tag'=>'TRUCK-01',
            'category'=>'mechanical','priority'=>'critical','original_owner_name'=>'Alex','raised_by'=>'Alex',
            'owner_user_id'=>$wrong,'due_date'=>'2026-04-12'];
        $action = $this->api($app,'/api/actions',$new)['action'];
        $path = '/api/actions/'.$action['id'];
        $supervise = '/api/supervision/'.$action['id'];
        $handover = $this->api($app,'/api/shifts/'.$day['id'].'/handover',[
            'version'=>$day['version'],'handed_over_by'=>'Alex','handover_summary'=>'Steering fault under review',
            'incoming_shift'=>['shift_code'=>'TEST-N','shift_date'=>'2026-04-10','shift_type'=>'night',
                'crew_name'=>'Crew B','supervisor_name'=>'Morgan','start_time'=>'18:00','end_time'=>'06:00']]);
        self::assertCount(1,$handover['carried_actions']);
        $night = $handover['incoming_shift'];
        $this->submit($this->user,'/api/shifts/'.$night['id'].'/acknowledge',['version'=>$night['version'],
            'incoming_supervisor'=>'Morgan','safety_briefing_confirmed'=>true,'critical_risks_reviewed'=>true,
            'follow_up_assignments'=>[['action_id'=>$action['id'],'assigned_owner_name'=>'Jo','priority'=>'low']]],403);
        $before = $this->api($app,$path)['action'];
        self::assertSame(1,$before['shifts_carried_count']);
        $v = ['version'=>$before['version']];
        $this->submit($this->user,"$path/resolve",$v+['resolved_by'=>'Supervisor','resolution_notes'=>'ok'],403);
        $this->submit($wrong,"$path/resolve",$v,403);
        $this->submit($this->user,"$path/cancel",$v+['cancel_reason'=>'Close'],403);
        $this->submit($this->user,"$path/reassign",$v+['current_owner_name'=>'Sam','priority'=>'low'],403);
        $this->submit($this->user,$path,$v+['priority'=>'low'],403,'PATCH');
        $grant = ['operation'=>'grant','reviewerId'=>$supervisor,'confirmIndependent'=>true,'evidenceRef'=>'WORKSHOP01']+$v;
        foreach ([$this->user,$reader,$wrong] as $person) {
            $this->submit($this->user,$supervise,['reviewerId'=>$person]+$grant,403);
        }
        $this->submit($supervisor,$supervise,$grant,403);
        $this->submit($this->user,$supervise,['confirmIndependent'=>false]+$grant,403);
        $this->submit($this->user,$supervise,$grant,403,bind:false);
        $nominate = fn() => $this->submit($this->user,$supervise,$grant,200);
        $initial = $nominate();
        self::assertSame($initial,$nominate());
        $preview = ['operation'=>'preview'];
        $this->submit($wrong,$supervise,$preview,403);
        $this->submit($this->user,$supervise,$preview,403);
        $view = $this->submit($supervisor,$supervise,$preview,200);
        self::assertSame('critical',$view['fault']['priority']);
        self::assertSame('Alex',$view['fault']['original_owner_name']);
        self::assertArrayNotHasKey('owner_user_id',$view['fault']);
        $answer = ['operation'=>'resolve','confirm'=>$view['confirm'],'grantId'=>$view['grantId'],
            'verified'=>true,'resolutionNotes'=>'Independent review recorded']+$v;
        $this->submit($this->user,$supervise,['operation'=>'revoke','grantId'=>$view['grantId'],'confirmRevoke'=>true],200);
        $this->submit($supervisor,$supervise,$answer,403);
        self::assertSame('inactive',$this->submit($this->user,$supervise,['operation'=>'status'],200)['status']);
        $this->submit($this->user,$supervise,$grant,409);
        $fresh = $this->submit($this->user,$supervise,['evidenceRef'=>'WORKSHOP02']+$grant,200);
        self::assertSame($fresh['grantId'],$this->submit($this->user,$supervise,['operation'=>'status'],200)['grantId']);
        self::assertNotSame($initial['grantId'],$fresh['grantId']);
        $this->submit($supervisor,$supervise,$answer,409);
        $view = $this->submit($supervisor,$supervise,$preview,200);
        $answer = ['grantId'=>$fresh['grantId'],'confirm'=>$view['confirm']]+$answer;
        $membership = $this->users->getAppUser($app,$supervisor);
        $active = $this->db->prepare("UPDATE app_users SET status=? WHERE app_id=? AND user_id=?");
        $active->execute(['suspended',$app,$supervisor]);
        $this->submit($supervisor,$supervise,$answer,403);
        $active->execute(['active',$app,$supervisor]);
        $permissions = $this->db->prepare("DELETE FROM app_role_permissions WHERE role_id=? AND permission=?");
        $permissions->execute([$membership['roleId'],\FormLogic\Constants\AppPermissions::EDIT_RESPONSES]);
        $this->submit($supervisor,$supervise,$answer,403);
        $this->db->prepare("INSERT INTO app_role_permissions(id,role_id,form_id,permission) VALUES(UUID(),?,NULL,?)")
            ->execute([$membership['roleId'],\FormLogic\Constants\AppPermissions::EDIT_RESPONSES]);
        $roleChange = $this->db->prepare('UPDATE app_users SET role_id=? WHERE app_id=? AND user_id=?');
        $roleChange->execute([$role,$app,$supervisor]);
        $this->submit($supervisor,$supervise,$answer,403);
        $roleChange->execute([$membership['roleId'],$app,$supervisor]);
        $this->submit($wrong,$supervise,$answer,403);
        $this->submit($this->user,$supervise,$answer,403);
        $this->submit($supervisor,$supervise,['verified'=>false]+$answer,403);
        $this->submit($supervisor,$supervise,['resolutionNotes'=>' ']+$answer,403);
        $this->submit($supervisor,$supervise,['resolved_by'=>'Sam']+$answer,403);
        $this->submit($supervisor,$supervise,['confirm'=>'old']+$answer,409);
        self::assertSame($before,$this->api($app,$path)['action']);
        $resolved = fn() => $this->submit($supervisor,$supervise,$answer,200);
        $receipt = $resolved();
        self::assertSame($receipt,$resolved());
        $this->submit($supervisor,$supervise,['resolutionNotes'=>'Altered']+$answer,409);
        self::assertSame('resolved',$receipt['status']);
        $after = $this->api($app,$path)['action'];
        self::assertSame($before['version']+1,$after['version']);
        self::assertSame('Alex',$after['original_owner_name']);
        self::assertSame($night['id'],$after['resolved_shift_id']);
        self::assertSame($supervisor,$after['resolved_by']);
        self::assertSame(1,$value("SELECT count(*) FROM action_history WHERE event_type='resolved'"));
        self::assertSame($supervisor,$value("SELECT actor_id FROM audit_log WHERE action='resolved'"));
        self::assertSame('critical',$after['priority']);

        $this->api($app,"$path/reopen",['version'=>$after['version'],'note'=>'Follow-up inspection']);
        $this->submit($supervisor,$supervise,$answer,409);
        $reopened = $this->api($app,$path)['action'];
        $nomination = ['version'=>$reopened['version'],'evidenceRef'=>'WORKSHOP03']+$grant;
        $this->submit($this->user,$supervise,$nomination,200);
        $preview = $this->submit($supervisor,$supervise,['operation'=>'preview'],200);
        $this->api($app,"$path/reassign",['version'=>$reopened['version'],'current_owner_name'=>'Night crew']);
        $this->submit($supervisor,$supervise,['version'=>$reopened['version'],'grantId'=>$preview['grantId'],
            'confirm'=>$preview['confirm']]+$answer,409);
        self::assertSame(1,$value("SELECT count(*) FROM action_history WHERE event_type='resolved'"));

        $normal = $this->api($app,'/api/actions',['shift_id'=>$night['id'],'priority'=>'medium','title'=>'Check log']+$new)['action'];
        $this->api($app,'/api/actions/'.$normal['id'].'/resolve',['version'=>$normal['version'],'resolution_notes'=>'Complete']);
        $completed = $this->api($app,'/api/actions/'.$normal['id'])['action'];
        self::assertSame('resolved',$completed['status']);
        $this->submit($this->user,'/api/actions/'.$normal['id'],
            ['version'=>$completed['version'],'priority'=>'critical'],409,'PATCH');
    }
}
