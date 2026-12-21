<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\AppUserService;
use FormLogic\Services\Workspace\{MiningContract, WorkspaceService};
use PDO;
use PHPUnit\Framework\TestCase;

final class TicketDeliveryTest extends TestCase
{
    use SpecialistFixture { setUp as private initialise; }
    use SyntheticGuestRows;
    private array $previous=[];
    private WorkspaceService $host;

    protected function setUp(): void
    {
        $this->initialise();
        $this->host=new WorkspaceService($this->mysql,$this->native,new AppUserService($this->mysql));
        foreach (['WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS','WORKSPACE_CONNECTION_EPOCH'] as $k) {
            $this->previous[$k]=$_ENV[$k]??null;
            $_ENV[$k]=$k==='WORKSPACE_CONNECTION_EPOCH'?bin2hex(random_bytes(12)):'1';
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->previous as $k=>$value) {
            if ($value===null) unset($_ENV[$k]); else $_ENV[$k]=$value;
        }
    }

    public static function cases(): array
    {
        return ['C270'=>['C270','218','app_settings','agency_name','sites'],
            'C271'=>['C271','219','settings','building_site','devices'],
            'C300'=>['C300','248','settings','organisation_name','branches']];
    }

    private function source(string $app,string $id): void
    {
        $this->populate($app,match($id) {
            'C270'=>[
                'sites'=>['site_code'=>'SITE-A','site_name'=>'Business site','client_name'=>'Private'],
                'requests'=>['request_code'=>'R-1','title'=>'Private','priority'=>'urgent','change_summary'=>'Private'],
            ],
            'C271'=>[
                'rooms'=>['room_code'=>'MEET-A','name'=>'Main'],
                'devices'=>['device_code'=>'SCREEN-1','room_id'=>'1','device_name'=>'Screen','status'=>'faulty','serial_number'=>'Private'],
                'faults'=>['fault_code'=>'F-1','device_id'=>'1','room_id'=>'1','symptom_summary'=>'Private'],
            ],
            'C300'=>[
                'branches'=>['branch_code'=>'QA','branch_name'=>'Private'],
                'templates'=>['template_code'=>'T','title'=>'Private','branch_id'=>'1'],
                'versions'=>['version_code'=>'V','version_no'=>1,'is_locked'=>1,'status'=>'published','item_count'=>1,
                    'items_json'=>'[{"item_key":"printer","title":"Private","category":"equipment"}]'],
                'runs'=>['run_code'=>'R','template_title_snapshot'=>'Private','started_at'=>'2030-01-01T01:00:00Z','total_items_count'=>1],
                'answers'=>['answer_code'=>'A','item_key'=>'printer','task_title'=>'Private','task_category'=>'equipment','answer_status'=>'failed'],
                'exceptions'=>['exception_code'=>'EXP','answer_id'=>'1','category'=>'equipment','title'=>'Private'],
            ],
        });
        if ($id==='C300') $this->seed($app,"UPDATE runs SET status='completed',completed_at='2030-01-01T02:00:00Z',
            completed_by='Private',completed_items_count=1,failed_items_count=1,open_exceptions_count=1");
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('cases')]
    public function testInstalledTriage(string $route,string $number,string $settings,string $field,string $parent): void
    {
        $source=$this->install($number);
        $this->seed($source,"UPDATE $settings SET $field='Central',setup_completed=1");
        $this->source($source,$route);
        $dest=$this->install('211');
        $this->api($dest,'/api/setup',['version'=>1,'provider_name'=>'Central','default_increment_min'=>15,'currency'=>'AUD']);
        $client=$this->api($dest,'/api/clients',['client_code'=>'TEST','company_name'=>'Private','primary_contact'=>'Local contact'])['client'];
        $business=$this->host->run($source,$this->user,['operation'=>'business','label'=>'Test'])['id'];
        $spec=MiningContract::recipe($route);
        $setup=['business'=>$business,'destination'=>$dest,'recipe'=>$route,'reference'=>'1','target'=>$client['id'],
            'selection'=>['fields'=>$spec['fields'],'targetFields'=>$spec['targetFields']],'confirmedSite'=>true,'expiresAt'=>time()+3600];
        $preview=fn($args)=>$this->host->run($source,$this->user,['operation'=>'preview']+$args);
        $this->denied('ticket_subject_required',fn()=>$preview($setup));
        $setup['ticketSubjectConfirmed']=true;
        if ($route==='C300') {
            $this->denied('classification_required',fn()=>$preview($setup));
            $setup['hardwareConfirmed']=true;
        }
        $card=$preview($setup);
        self::assertSame($spec['fields'],array_keys($card['reviewFields']));
        self::assertDoesNotMatchRegularExpression('/Private|Local contact/',json_encode($card));
        $link=$this->host->run($source,$this->user,['operation'=>'activate','confirm'=>$card['digest'],'enrol'=>true]+$setup);
        $run=fn($app,$op,$data=[])=>$this->host->run($app,$this->user,['operation'=>$op,'link'=>$link['id'],'revision'=>$link['revision']]+$data);
        $view=fn($app)=>$run($app,'inspect')['state'];
        self::assertArrayNotHasKey('subject',$view($dest));
        $run($source,'enable',['confirm'=>$card['digest']]);
        $this->denied('not_permitted',fn()=>$run($dest,'propose'));
        self::assertSame('review',$run($source,'propose',['confirm'=>$view($source)['token']])['status']);
        $read=$view($dest);
        self::assertDoesNotMatchRegularExpression('/Private|Local contact/',json_encode($read));
        $approve=['confirm'=>$read['token']];
        $this->denied('not_permitted',fn()=>$run($source,'approve',$approve));
        $this->denied('invalid_input',fn()=>$run($dest,'approve',$approve+['subject'=>'Private']));
        self::assertSame('accepted',$run($dest,'approve',$approve)['status']);
        $this->denied('stale_preview',fn()=>$run($dest,'openTicket',$approve));
        $apply=['confirm'=>$view($dest)['token']];
        $this->seed($dest,"UPDATE clients SET status='on_hold' WHERE id=?",[$client['id']]);
        $this->denied('stale_record',fn()=>$run($dest,'openTicket',$apply));
        $this->seed($dest,"UPDATE clients SET status='active' WHERE id=?",[$client['id']]);
        $this->seed($source,"UPDATE $parent SET version=version+1");
        $this->denied('mapping_changed',fn()=>$run($dest,'openTicket',$apply));
        $this->seed($source,"UPDATE $parent SET version=version-1");
        $posted=$run($dest,'openTicket',$apply);
        self::assertSame('delivered',$posted['status'],json_encode($posted));
        self::assertSame($posted,$run($dest,'openTicket',$apply));
        $this->db->prepare("UPDATE workspace_events SET status='accepted',receipt=NULL WHERE link_id=?")->execute([$link['id']]);
        $resume=$view($dest);
        self::assertSame('recover',$resume['ticketStatus']);
        self::assertSame($posted,$run($dest,'openTicket',['confirm'=>$resume['token']]));
        $tickets=$this->native->withDatabase($dest,fn(PDO $db)=>$db->query('SELECT * FROM tickets')->fetchAll(PDO::FETCH_ASSOC));
        self::assertCount(1,$tickets);
        $row=$tickets[0];
        self::assertSame($posted['receipt'],$row['id']);
        self::assertSame('Local contact',$row['requester_name']);
        self::assertSame($read['subject'],$row['subject']);
        self::assertSame($route==='C270'?'urgent':'normal',$row['priority']);
        self::assertSame('open',$row['status']);
        self::assertSame(1,$row['is_internal']);
        self::assertNull($row['period_id']);
        self::assertStringNotContainsString('Private',json_encode($row));
        $this->seed($source,"UPDATE $parent SET version=version+1");
        $this->denied('mapping_changed',fn()=>$view($dest));
        $run($source,'revoke');
        $this->denied('stale_revision',fn()=>$view($dest));
    }
}
