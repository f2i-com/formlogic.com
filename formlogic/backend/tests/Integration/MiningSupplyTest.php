<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\MiningSupplyReader;
use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';

final class MiningSupplyTest extends TestCase
{
    use SpecialistFixture;

    private function context(string $route,string $record,string $subject,array $local): array
    {
        [$s,$d,$c]=$this->pair($route);
        $c+=['record'=>$record,'mapped_record'=>$record,'mapped_subject'=>$subject,'version'=>1,
            'originator'=>'sender','finance_reviewer'=>'receiver','approved_version'=>true,'period_open'=>true,
            'duplicates_checked'=>true,'item_resolved'=>true,'unit_resolved'=>true,'unit'=>'t','currency'=>'AUD'];
        foreach ($local as $key=>$value) {
            $c['local'][$key]=['authority'=>$d,'revision'=>1,'value'=>$value];
            $c['local_revisions'][$key]=1;
        }
        return [$s,$d,$c];
    }

    private function read(array $c,string $op='propose'): array
    {
        return (new MiningSupplyReader($this->native))->read($c['route'],$op,$c,$c['permitted_fields']);
    }

    private function contract(string $app): void
    {
        $this->seed($app,"UPDATE settings SET site_name='A' WHERE id=1");
        $this->seed($app,"INSERT INTO contracts (id,contract_code,contract_name,principal_name,contractor_name,site_location,start_date,created_at,updated_at)
            VALUES ('ct','CON-1','Example','Private','Private','A','2026-01-01','2026-01-01','2026-01-01')");
        $this->seed($app,"INSERT INTO rate_items (id,contract_id,item_code,description,material_class,unit,created_at,updated_at)
            VALUES ('rt','ct','RATE-1','Private','ore','t','2026-01-01','2026-01-01')");
        $this->seed($app,"INSERT INTO periods (id,contract_id,period_code,label,start_date,end_date,created_at,updated_at)
            VALUES ('pr','ct','P-1','January','2026-01-01','2026-01-31','2026-01-01','2026-01-01')");
    }

    private function mass(string $route,string $record,string $subject): array
    {
        [$s,$d,$c]=$this->context($route,$record,$subject,['contract_ref'=>'ct','rate_item_ref'=>'rt','period_ref'=>'pr']);
        $this->contract($d);
        return [$s,$d,$c];
    }

    public function testC163IssuedDocketIsExactEvidenceOnce(): void
    {
        [$s,$d,$c]=$this->mass('C163','dc','ore');
        $this->seed($s,"UPDATE settings SET quarry_site='A' WHERE id=1");
        $this->seed($s,"INSERT INTO products (id,product_code,name) VALUES ('ore','ORE','Iron ore')");
        $this->seed($s,"INSERT INTO trucks (id,rego_number,haulier_name) VALUES ('tk','REG-1','Private')");
        $this->seed($s,"INSERT INTO orders (id,order_ref,account_code,customer_name,product_id,order_date,contracted_kg)
            VALUES ('o','ORDER-1','AC','Private','ore','2026-01-01',50000)");
        $this->seed($s,"INSERT INTO weighings (id,weighing_ref,order_id,truck_id,product_id,weigh_date,gross_kg,tare_kg,net_kg,status)
            VALUES ('w','W-1','o','tk','ore','2026-01-02',12800,400,12400,'ticketed')");
        $this->seed($s,"INSERT INTO dockets (id,docket_number,weighing_id,order_id,truck_id,product_id,dispatch_date,gross_kg,tare_kg,net_kg)
            VALUES ('dc','DOCKET-1','w','o','tk','ore','2026-01-02',12800,400,12400)");
        $expected=['docket_ref'=>'DOCKET-1','mass_qty'=>'12.4','unit'=>'t'];
        self::assertSame($expected,$this->read($c));
        $this->denied('not_permitted',fn()=>$this->read(['finance_reviewer'=>'sender']+$c));
        $this->denied('missing_mapping',fn()=>$this->read(['local_revisions'=>['contract_ref'=>2]]+$c));
        $this->denied('stale_mapping',fn()=>$this->read(['mapped_subject'=>'waste']+$c));
        $this->denied('operation_not_permitted',fn()=>$this->read($c,'apply'));
        $review=['actor'=>'receiver','grants'=>['finance','ledger','review']]+$c;
        self::assertSame($expected,$this->read($review,'review'));
        $this->seed($d,"UPDATE rate_items SET unit='BCM' WHERE id='rt'");
        $this->denied('ineligible_period_or_rate',fn()=>$this->read($c));
        $this->seed($d,"UPDATE rate_items SET unit='t' WHERE id='rt'");
        $this->seed($d,"INSERT INTO dockets (id,docket_code,contract_id,period_id,rate_item_id,work_date,pit_name,material_class,submitted_qty_tenths,unit,created_at,updated_at)
            VALUES ('dup','DOCKET-1','ct','pr','rt','2026-01-02','Pit','ore',124,'t','2026-01-02','2026-01-02')");
        $this->denied('duplicate_evidence',fn()=>$this->read($c));
        $this->seed($s,"UPDATE dockets SET status='voided' WHERE id='dc'");
        $this->denied('stale_record',fn()=>$this->read($review,'review'));
    }

    public function testC166SurveyCannotRoundOrReuseApproval(): void
    {
        [$s,$d,$c]=$this->mass('C166','sv','pile');
        $this->seed($s,"UPDATE app_settings SET site_name='A' WHERE id=1");
        $this->seed($s,"INSERT INTO periods (id,period_code,name,start_date,end_date,created_at,updated_at)
            VALUES ('sp','SP-1','January','2026-01-01','2026-01-31','2026-01-01','2026-01-01')");
        $this->seed($s,"INSERT INTO piles (id,pile_code,name,created_at,updated_at) VALUES ('pile','P-1','Pile','2026-01-01','2026-01-01')");
        $this->seed($s,"INSERT INTO surveys (id,survey_code,period_id,pile_id,survey_date,survey_kg,created_at)
            VALUES ('sv','SURVEY-1','sp','pile','2026-01-29',50000,'2026-01-29')");
        $this->denied('stale_record',fn()=>$this->read($c));
        $c['approved_survey']=['id'=>'sv','period_version'=>1,'period_id'=>'sp','ref'=>'SURVEY-1','site'=>'A',
            'day'=>'2026-01-29','kg'=>50000,'subject'=>'pile','pile_version'=>1];
        self::assertSame(['survey_ref'=>'SURVEY-1','pile_ref'=>'pile','mass_qty'=>'50.0','unit'=>'t'],$this->read($c));
        $this->seed($d,"UPDATE periods SET status='closed' WHERE id='pr'");
        $this->denied('ineligible_period_or_rate',fn()=>$this->read($c));
        $this->seed($s,"UPDATE surveys SET survey_kg=50001 WHERE id='sv'");
        $this->denied('stale_record',fn()=>$this->read($c));
        $c['approved_survey']['kg']=50001;
        $this->denied('unrepresentable_quantity',fn()=>$this->read($c));
    }

    public function testC170OnlyApprovedSubtotalForOpenJob(): void
    {
        [$s,$d,$c]=$this->context('C170','claim','ct',['job_ref'=>'job']);
        $this->contract($s);
        $this->seed($d,"INSERT INTO jobs (id,job_code,title,customer_name,created_at,updated_at)
            VALUES ('job','JOB-1','Job','Private','2026-01-01','2026-01-01')");
        $this->seed($s,"INSERT INTO claims (id,claim_number,contract_id,period_id,claim_date,due_date,claimed_subtotal_cents,
            disputed_subtotal_cents,approved_subtotal_cents,approved_total_cents,approved_by,approved_at,reviewed_by,reviewed_at,
            status,created_at,updated_at) VALUES ('claim','CLAIM-1','ct','pr','2026-01-03','2026-01-31',10000,2000,
            8000,8800,'Approver','2026-01-03','Reviewer','2026-01-03','approved','2026-01-03','2026-01-03')");
        $this->denied('claim_mismatch',fn()=>$this->read($c));
        $this->seed($s,"INSERT INTO claim_lines (id,claim_id,origin_period_id,rate_item_id,pit_name,material_class,unit,unit_rate_cents,
            approved_amount_cents,created_at,updated_at) VALUES ('line','claim','pr','rt','Pit','ore','t',8000,8000,'2026-01-03','2026-01-03')");
        $this->denied('currency_mismatch',fn()=>$this->read($c));
        $c+=['approved_currency'=>'AUD','approved_settings_version'=>1];
        self::assertSame(['claim_ref'=>'CLAIM-1','approved_minor'=>8000,'currency'=>'AUD'],$this->read($c));
        $this->seed($d,"UPDATE settings SET currency='USD' WHERE id=1");
        $this->denied('currency_mismatch',fn()=>$this->read($c));
        // The native FL-250 trigger correctly refuses to complete an empty job.
        try {
            $this->seed($d,"UPDATE jobs SET status='completed' WHERE id='job'");
            self::fail('Expected empty-job trigger');
        } catch (\PDOException $e) {
            self::assertStringContainsString('job_complete_empty_blocked',$e->getMessage());
        }
        $this->seed($d,"UPDATE jobs SET status='in_review' WHERE id='job'");
        $this->denied('job_locked',fn()=>$this->read($c));
        $this->seed($s,"UPDATE claims SET status='cancelled' WHERE id='claim'");
        $this->denied('stale_record',fn()=>$this->read($c));
    }

    private function shortage(string $id): array
    {
        [$s,$d,$c]=$this->context($id,$id==='C171'?'pk':'req','P-01',['part_ref'=>'part']);
        $this->seed($s,"INSERT INTO shutdowns (id,shutdown_code,name,start_date,end_date,mobilisation_date,planner_name,created_at,updated_at)
            VALUES ('sd','SD-1','Shutdown','2026-01-25','2026-01-29','2026-01-23','Private','2026-01-01','2026-01-01')");
        $this->seed($s,"INSERT INTO jobs (id,job_code,shutdown_id,title,created_at,updated_at)
            VALUES ('job','JOB-1','sd','Job','2026-01-01','2026-01-01')");
        $this->seed($s,"INSERT INTO kits (id,kit_code,shutdown_id,job_id,label,created_at,updated_at)
            VALUES ('kt','KIT-1','sd','job','Kit','2026-01-01','2026-01-01')");
        $this->seed($s,"INSERT INTO requirements (id,req_code,shutdown_id,job_id,kit_id,part_number,part_description,required_qty,status,created_at,updated_at)
            VALUES ('req','REQ-1','sd','job','kt','P-01','Part',3,'shortage','2026-01-01','2026-01-01')");
        $this->seed($s,"INSERT INTO picks (id,pick_code,shutdown_id,kit_id,requirement_id,action_type,quantity,picked_by,picked_at,created_at,updated_at)
            VALUES ('pk','PK-1','sd','kt','req','shortage_log',3,'Picker','2026-01-01','2026-01-01','2026-01-01')");
        $c['unit']='ea';
        $this->denied('supply_unconfirmed',fn()=>$this->read($c));
        $c['no_open_supply']=true;
        return [$s,$d,$c];
    }

    public function testC171NoSecondPick(): void
    {
        [$s,$d,$c]=$this->shortage('C171');
        $this->seed($d,"INSERT INTO skus (id,sku_code,name,created_at,updated_at)
            VALUES ('part','PART-1','Part','2026-01-01','2026-01-01')");
        $this->denied('unit_mismatch',fn()=>$this->read($c));
        $c['approved_each_alias']=true;
        self::assertSame(['kit_ref'=>'KIT-1','requirement_ref'=>'REQ-1','part_ref'=>'P-01','quantity'=>'3','unit'=>'ea'],$this->read($c));
        $this->seed($s,"UPDATE picks SET action_type='pick' WHERE id='pk'");
        $this->denied('shortage_unconfirmed',fn()=>$this->read($c));
        self::assertSame(0,$this->native->withDatabase($d,static fn(PDO $db)=>$db->query('SELECT COUNT(*) FROM picks WHERE is_demo=0')->fetchColumn()));
    }

    public function testC375NoPackConversionOrPurchase(): void
    {
        [$s,$d,$c]=$this->shortage('C375');
        $this->seed($d,"INSERT INTO items (id,item_code,name,base_unit,created_at,updated_at)
            VALUES ('part','PART-1','Part','ea','2026-01-01','2026-01-01')");
        self::assertSame(['part_ref'=>'P-01','quantity'=>'3','unit'=>'ea'],$this->read($c));
        $this->seed($d,"UPDATE items SET base_unit='box' WHERE id='part'");
        $this->denied('unit_mismatch',fn()=>$this->read($c));
        $this->seed($s,"UPDATE requirements SET picked_qty=1,status='partial' WHERE id='req'");
        $this->denied('shortage_unconfirmed',fn()=>$this->read($c));
        self::assertSame(0,$this->native->withDatabase($d,static fn(PDO $db)=>$db->query('SELECT COUNT(*) FROM lines WHERE is_demo=0')->fetchColumn()));
    }

    public function testC164NoPartsFromUnstructuredScope(): void
    {
        [,,$c]=$this->context('C164','rebuild','component',[]);
        $this->denied('parts_schedule_required',fn()=>$this->read($c));
    }

    public function testC168NoEventPaymentFromShiftReview(): void
    {
        [,,$c]=$this->context('C168','shift','event',[]);
        $this->denied('event_approval_required',fn()=>$this->read($c));
    }
}
