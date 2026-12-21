<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Tests\Suites\SuiteConsentFixture;

use FormLogic\Services\AppUserService;
use FormLogic\Services\Workspace\{MiningContract,WorkspaceService};
use PHPUnit\Framework\TestCase;

final class ServiceReminderTest extends TestCase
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

    private function row(string $app,string $table,array $values): void
    {
        $values+=['created_at'=>'2025-01-01T00:00:00Z','updated_at'=>'2025-01-01T00:00:00Z'];
        $params=implode(',',array_fill(0,count($values),'?'));
        $this->seed($app,"INSERT INTO $table (".implode(',',array_keys($values)).") VALUES ($params)",array_values($values));
    }

    public static function routes(): array
    {
        return ['C312'=>['C312','company_name','902'],'C385'=>['C385','business_name','reading']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routes')]
    public function testOwnerServiceReview(string $id,string $site,string $ref): void
    {
        [$a,$b]=$this->pair($id);
        $zone='Australia/Sydney';
        $now=new \DateTimeImmutable('today',new \DateTimeZone($zone));
        $day=$now->format('Y-m-d');
        $start=$now->modify('-31 days')->format('Y-m-d');
        $this->seed($a,"UPDATE settings SET setup_completed=1,$site='West'");
        $this->seed($b,"UPDATE settings SET setup_completed=1,organisation_name='West'");
        $this->row($b,'accounts',['id'=>'target','account_code'=>'ACC-1','company_name'=>'Private','contact_name'=>'Private']);
        $this->row($b,'agreements',['id'=>'agreement','agreement_code'=>'AGR-1','account_id'=>'target','title'=>'Private',
            'start_date'=>$start,'end_date'=>$day]);
        if ($id==='C312') {
            $this->row($a,'sites',['id'=>900,'site_code'=>'S-1','site_name'=>'Site','customer_name'=>'Private']);
            $this->row($a,'units',['id'=>901,'site_id'=>900,'asset_tag'=>'TAG-1','serial_number'=>'Private','installed_on'=>$start,
                'last_serviced_on'=>$start,'next_service_due_on'=>$day]);
            $this->row($a,'services',['id'=>902,'service_code'=>'SV-1','site_id'=>900,'unit_id'=>901,'scheduled_on'=>$start,
                'completed_on'=>$start,'status'=>'completed']);
        } else {
            $this->row($a,'sites',['id'=>'site','site_code'=>'S-1','client_name'=>'Private','address'=>'Private']);
            $this->row($a,'visits',['id'=>'r','visit_number'=>'V-1','site_id'=>'site','visit_date'=>$start,'technician_name'=>'Private',
                'next_visit_date'=>$day,'status'=>'completed']);
            foreach (['tank'=>31,'other'=>7] as $key=>$days) {
                $this->row($a,'tanks',['id'=>$key,'tank_code'=>'T-'.$key,'site_id'=>'site','name'=>'Private','service_interval_days'=>$days]);
                $this->row($a,'readings',['id'=>$key==='tank'?'reading':'short','reading_number'=>'R-'.$key,'site_id'=>'site',
                    'tank_id'=>$key,'visit_id'=>'r','recorded_date'=>$start]);
            }
        }
        $spec=MiningContract::recipe($id);
        $data=['business'=>$this->runHost($a,'business',['label'=>'Test'])['id'],'destination'=>$b,'recipe'=>$id,
            'reference'=>$ref,'target'=>'agreement','selection'=>array_intersect_key($spec,['fields'=>true,'targetFields'=>true]),
            'confirmedSite'=>true,'zone'=>$zone,'expiresAt'=>time()+600];
        $page=$this->runHost($a,'choices',$data+['instance'=>$a]);
        self::assertSame([$ref],array_column($page['rows'],'id'));
        $this->denied('service_match_required',fn()=>$this->runHost($a,'preview',$data));
        $data['confirmedService']=true;
        $this->denied('owner_review_required',fn()=>$this->runHost($a,'preview',$data+['delegate'=>'other']));
        $this->seed($b,"UPDATE agreements SET start_date=?",[$now->modify('-29 days')->format('Y-m-d')]);
        $this->denied('service_term_required',fn()=>$this->runHost($a,'preview',$data));
        $this->seed($b,"UPDATE agreements SET start_date=?",[$start]);
        $preview=$this->runHost($a,'preview',$data);
        self::assertSame($day,$preview['reviewFields']['next_date']);
        self::assertSame($spec['fields'],array_keys($preview['reviewFields']));
        self::assertStringNotContainsString('Private',json_encode($preview));
        $proof=null;
        if (SuiteConsentFixture::requested()) {
            $proof=new SuiteConsentFixture($this->mysql,$this->native,$this->pack,$this->user,$this->tmp,$a,$data,'West');
            $link=$proof->activate($preview['reviewFields']);
            $preview['digest']=$link['digest'];
        } else {
            $link=$this->runHost($a,'activate',$data+['enrol'=>true,'confirm'=>$preview['digest']]);
        }
        $args=['link'=>$link['id'],'revision'=>$link['revision']];
        $view=fn()=>$this->runHost($b,'inspect',$args)['state'];
        self::assertSame([],$view()['references']);
        $this->runHost($a,'enable',$args+['confirm'=>$preview['digest']]);
        $offer=$args+['confirm'=>$preview['digest']];
        self::assertSame('review',$this->runHost($a,'propose',$offer)['status']);
        self::assertSame('review',$this->runHost($a,'propose',$offer)['status']);
        $review=$view();
        self::assertArrayNotHasKey('serviceDue',$review);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D',$review['references'][0][$id==='C312'?'unit_ref':'tank_ref']);
        self::assertSame($preview['reviewFields'],$review['references'][0]);
        $token=$args+['confirm'=>$review['decisionToken']];
        $this->denied('not_permitted',fn()=>$this->runHost($a,'acknowledge',$token));
        $this->denied('stale_preview',fn()=>$this->runHost($b,'acknowledge',$args+['confirm'=>'wrong']));
        self::assertSame('reviewed',$this->runHost($b,'acknowledge',$token)['status']);
        self::assertSame('reviewed',$this->runHost($b,'acknowledge',$token)['status']);
        self::assertSame(['date'=>$day,'days'=>0],$view()['serviceDue']);
        self::assertStringNotContainsString('Private',json_encode($view()));
        $this->denied('not_permitted',fn()=>$this->runHost($b,'deliver',$token));
        $this->native->withDatabase($b,static function(\PDO $db) {
            foreach (['notices','quotes','decisions'] as $table) self::assertSame(0,(int)$db->query("SELECT COUNT(*) FROM $table")->fetchColumn());
            self::assertSame(1,(int)$db->query('SELECT version FROM agreements')->fetchColumn());
        });
        $proof?->verify($link,$view);
        $this->row($b,'notices',['id'=>'duplicate','notice_code'=>'N-1','agreement_id'=>'agreement','scheduled_date'=>$day]);
        $this->denied('agreement_unavailable',$view);
        $this->seed($a,$id==='C312'?"UPDATE units SET status='replaced'":"UPDATE tanks SET service_interval_days=14");
        $this->denied('stale_record',$view);
        $this->runHost($a,'revoke',$args);
        $this->denied('stale_revision',$view);
    }
}
