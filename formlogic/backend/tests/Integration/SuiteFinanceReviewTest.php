<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\AppUserService;
use FormLogic\Services\Workspace\{FinanceInbox,RequestCatalogue,WorkspaceService};
use FormLogic\Tests\Suites\SuiteConsentFixture;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/FinanceEvidenceTest.php';
require_once __DIR__.'/SettlementEvidenceTest.php';
require_once __DIR__.'/SuiteReviewerFixture.php';

/** Only the synthetic, isolated applications installed by SpecialistFixture. */
final class SuiteFinanceReviewTest extends TestCase
{
    use SpecialistFixture, SyntheticGuestRows, SuiteReviewerFixture;

    private const START='2090-01-01';
    private const DAY='2090-02-01';

    public static function cases(): iterable
    {
        $cases=[];
        foreach ([FinanceEvidenceTest::cases(),FinanceEvidenceTest::quoteCases()] as $set) {
            foreach ($set as [$id,$rows]) {
                if (!$rows || $id==='C023') continue;
                $job=FinanceInbox::PLANS[$id][1]==='FL-250';
                $cases[$id]=[$rows,$job?['jobs'=>['status'=>'active']]:[],$job?['job_ref']:[],[]];
            }
        }
        foreach (SettlementEvidenceTest::cases() as [$id,$rows,$dest,$local,$expected]) {
            if ($id==='C111') {
                $dest=['tiers'=>['status'=>'active'],'accounts'=>['status'=>'active','tier_id'=>'1'],'products'=>['status'=>'active']];
            }
            $cases[$id]=[$rows,$dest,array_keys($local),$expected];
        }
        foreach (['C018','C020','C084','C092','C264','C319','C431','C433'] as $id) {
            $cases[$id]=[[],[],$id==='C264'?['agreement_ref']:[],[]];
        }
        foreach ([
            'C003'=>[['job_ref'],['charge_minor'=>2500]],
            'C034'=>[[],['finish_code'=>'WALL01','area_qty'=>'12.25','unit'=>'sqm','price_minor'=>38500]],
            'C380'=>[[],['amount_minor'=>209000]],
            'C038'=>[[],['length_qty'=>'10243','unit'=>'mm','price_minor'=>25300]],
            'C132'=>[['release_at'],[]],
            'C163'=>[['contract_ref','rate_item_ref'],['mass_qty'=>'12.4','unit'=>'t']],
            'C166'=>[['period_ref'],['mass_qty'=>'50.0','unit'=>'t']],
            'C170'=>[['job_ref'],['approved_minor'=>8000]],
            'C286'=>[['job_ref'],['duration_min'=>75,'cost_minor'=>5000]],
            'C301'=>[['component_ref'],['pack_qty'=>'12','price_minor'=>2400]],
            'C302'=>[[],['service_code'=>'ROOF','unit_cost_minor'=>4000]],
        ] as $id=>[$locals,$expected]) $cases[$id]=[[],[],$locals,$expected];
        foreach ($cases as $id=>$data) {
            foreach (['acknowledge','decline'] as $op) yield "$id-$op"=>[$id,$op,...$data];
        }
    }

    private function row(string $app,string $table,array $values): void
    {
        $values+=['created_at'=>'2026-01-01T00:00:00Z'];
        if (!in_array($table,['assessments','retentions','releases','approvals','charges','estimates'],true)) $values+=['updated_at'=>'2026-01-01T00:00:00Z'];
        $params=implode(',',array_fill(0,count($values),'?'));
        $this->seed($app,"INSERT INTO $table (".implode(',',array_keys($values)).") VALUES ($params)",array_values($values));
    }

    private function renewal(string $id,string $s,string $d): void
    {
        $this->row($d,'accounts',['id'=>'target','account_code'=>'ACC-1','company_name'=>'Local','contact_name'=>'Private']);
        $this->row($d,'agreements',['id'=>'agreement','agreement_code'=>'AGR-1','account_id'=>'target','title'=>'Local',
            'start_date'=>'2089-01-01','end_date'=>self::DAY]);
        switch ($id) {
            case 'C018':
                $this->row($s,'sites',['id'=>'site','site_code'=>'S-1','name'=>'Private']);
                $this->row($s,'cabins',['id'=>'unit','unit_code'=>'U-1','serial_number'=>'Private','name'=>'Unit',
                    'cabin_type'=>'Office','home_yard'=>'Local','current_yard'=>'Local','current_site_id'=>'site','movement_status'=>'installed']);
                $this->row($s,'contracts',['id'=>'r','contract_ref'=>'C-1','cabin_id'=>'unit','site_id'=>'site','status'=>'installed',
                    'planned_start_date'=>self::START,'planned_end_date'=>self::DAY]);
                break;
            case 'C020':
                $this->row($s,'accounts',['id'=>900,'account_code'=>'ACC-1','account_holder_name'=>'Private']);
                foreach ([901=>'in_repair',902=>'rented'] as $key=>$status) {
                    $this->row($s,'instruments',['id'=>$key,'asset_tag'=>'T-'.$key,'serial_number'=>'S-'.$key,
                        'instrument_type'=>'Guitar','brand_model'=>'Brand','status'=>$status]);
                }
                $this->row($s,'rentals',['id'=>903,'rental_code'=>'R-1','account_id'=>900,'student_name'=>'Private','instrument_id'=>901,
                    'loaner_instrument_id'=>902,'status'=>'in_repair_with_loaner','start_date'=>self::START,'term_end_date'=>self::DAY]);
                break;
            case 'C084':
                $this->row($s,'units',['id'=>'unit','unit_code'=>'U-1','aisle_code'=>'A','area_m2_x100'=>100,'status'=>'awaiting_cleaning']);
                $this->row($s,'tenants',['id'=>'tenant','tenant_code'=>'T-1','full_name'=>'Private']);
                $this->row($s,'agreements',['id'=>'r','agreement_code'=>'A-1','tenant_id'=>'tenant','unit_id'=>'unit',
                    'locked_period_rate_cents'=>1000,'move_in_date'=>self::START,'status'=>'notice_given','notice_date'=>'2090-01-20']);
                $this->seed($s,"UPDATE agreements SET status='vacated',move_out_date=? WHERE id='r'",[self::DAY]);
                break;
            case 'C092':
                $this->row($s,'premises',['id'=>'site','premises_code'=>'P-1','property_name'=>'Private']);
                $this->row($s,'leases',['id'=>'lease','lease_code'=>'L-1','premises_id'=>'site','tenant_name'=>'Private',
                    'start_date'=>self::START,'expiry_date'=>'2090-03-31','option_notice_date'=>self::DAY]);
                $this->row($s,'milestones',['id'=>'r','lease_id'=>'lease','premises_id'=>'site','milestone_type'=>'option_notice',
                    'title'=>'Review','due_date'=>self::DAY,'confirmation_status'=>'confirmed','confirmed_at'=>self::START]);
                break;
            case 'C264':
                $this->row($s,'clients',['id'=>'client','client_code'=>'CL-1','company_name'=>'Private']);
                $this->row($s,'providers',['id'=>'provider','provider_code'=>'PR-1','name'=>'Private']);
                $this->row($s,'domains',['id'=>'domain','domain_code'=>'D-1','client_id'=>'client','provider_id'=>'provider',
                    'domain_name'=>'example.test','provider_renewal_date'=>self::START]);
                $this->row($s,'decisions',['id'=>'decision','decision_code'=>'DEC-1','client_id'=>'client','asset_type'=>'domain',
                    'domain_id'=>'domain','cycle_renewal_date'=>self::START,'decision_status'=>'approved','execution_status'=>'awaiting_provider']);
                $this->row($s,'renewals',['id'=>'r','renewal_code'=>'R-1','decision_id'=>'decision','client_id'=>'client',
                    'provider_id'=>'provider','asset_type'=>'domain','domain_id'=>'domain','previous_renewal_date'=>self::START,
                    'new_renewal_date'=>self::DAY,'provider_receipt_ref'=>'Private','renewed_at'=>self::START]);
                $this->seed($s,"UPDATE domains SET provider_renewal_date=?,last_provider_ref='Private' WHERE id='domain'",[self::DAY]);
                $this->seed($s,"UPDATE decisions SET execution_status='renewed' WHERE id='decision'");
                break;
            case 'C319':
                $this->row($s,'contracts',['id'=>900,'contract_code'=>'C-1','project_name'=>'Private','subcontractor_name'=>'Private',
                    'status'=>'practical_completion','pc_date'=>self::START,'dlp_expiry_date'=>self::DAY]);
                $this->row($s,'claims',['id'=>901,'claim_code'=>'CL-1','contract_id'=>900,'claim_no'=>1,'period_end_date'=>self::START,
                    'submitted_date'=>self::START,'due_date'=>self::DAY,'claimed_cumulative_cents'=>10000,'gross_this_claim_cents'=>10000,'status'=>'certified']);
                $this->row($s,'assessments',['id'=>902,'assessment_code'=>'A-1','contract_id'=>900,'claim_id'=>901,
                    'assessed_date'=>self::START,'assessor_name'=>'Private','retention_withheld_cents'=>500]);
                $this->row($s,'retentions',['id'=>903,'contract_id'=>900,'claim_id'=>901,'assessment_id'=>902,
                    'amount_cents'=>500,'withheld_date'=>self::START]);
                break;
            case 'C431':
                $this->row($s,'clients',['id'=>'client','client_code'=>'C-1','company_name'=>'Private']);
                $this->row($s,'plans',['id'=>'r','plan_code'=>'P-1','name'=>'Private','included_minutes'=>120]);
                $this->row($s,'periods',['id'=>'cycle','period_code'=>'PER-1','client_id'=>'client','plan_id'=>'r','period_label'=>'Month',
                    'start_date'=>self::START,'end_date'=>self::DAY,'included_minutes'=>120,
                    'consumed_included_minutes'=>45,'remaining_minutes'=>75]);
                break;
            case 'C433':
                $this->row($s,'publishers',['id'=>'publisher','publisher_code'=>'PB-1','name'=>'Private']);
                $this->row($s,'products',['id'=>'product','product_code'=>'PROD-1','publisher_id'=>'publisher','name'=>'Private']);
                $this->row($s,'contracts',['id'=>'r','contract_code'=>'C-1','publisher_id'=>'publisher','title'=>'Private',
                    'start_date'=>self::START,'renewal_date'=>self::DAY]);
                $this->row($s,'pools',['id'=>'pool','pool_code'=>'P-1','contract_id'=>'r','product_id'=>'product',
                    'publisher_id'=>'publisher','pool_name'=>'Private','total_seats'=>10]);
                break;
        }
    }

    private function contract(string $app): void
    {
        $this->seed($app,"INSERT INTO contracts (id,contract_code,contract_name,principal_name,contractor_name,site_location,start_date,created_at,updated_at)
            VALUES ('ct','CON-1','Example','Private','Private','Site A','2026-01-01','2026-01-01','2026-01-01')");
        $this->seed($app,"INSERT INTO rate_items (id,contract_id,item_code,description,material_class,unit,created_at,updated_at)
            VALUES ('rt','ct','RATE-1','Private','ore','t','2026-01-01','2026-01-01')");
        $this->seed($app,"INSERT INTO periods (id,contract_id,period_code,label,start_date,end_date,created_at,updated_at)
            VALUES ('pr','ct','P-1','January','2026-01-01','2026-01-31','2026-01-01','2026-01-01')");
    }

    private function specialist(string $id,string $s,string $d): void
    {
        switch ($id) {
            case 'C003':
                $this->row($s,'bookings',['id'=>'1','booking_code'=>'B1','customer_name'=>'confidential',
                    'start_date'=>'2026-07-30','end_date'=>'2026-08-02','status'=>'returned']);
                $this->row($s,'charges',['id'=>'7','booking_id'=>1,'charge_type'=>'hire','description'=>'confidential',
                    'unit_amount_cents'=>2500,'amount_cents'=>2500,'status'=>'paid']);
                $this->row($d,'jobs',['id'=>'dst','job_code'=>'JOB','title'=>'Install','customer_name'=>'confidential']);
                break;
            case 'C034':
                $this->row($s,'finishes',['id'=>'wall','finish_code'=>'WALL01','name'=>'Wall','sheen_level'=>'matte']);
                $this->row($s,'estimates',['id'=>'est','estimate_code'=>'EST-1','project_name'=>'Private','customer_name'=>'Private',
                    'site_address'=>'Private','suburb'=>'Private','status'=>'approved','approved_version_no'=>1,'approved_at'=>'2026-01-01','updated_at'=>'2026-01-01']);
                $this->row($s,'rooms',['id'=>'room','room_name'=>'Private','estimate_id'=>'est']);
                $this->row($s,'surfaces',['id'=>'surface','estimate_id'=>'est','room_id'=>'room','surface_type'=>'walls',
                    'label'=>'Private','gross_area_sqm'=>12.25]);
                $selection=['finish_id'=>'wall','line_total_cents'=>38500,'net_area_sqm'=>12.25];
                $this->row($s,'selections',$selection+['id'=>'sel','estimate_id'=>'est','room_id'=>'room','surface_id'=>'surface',
                    'paint_brand'=>'Paint','colour_name'=>'Blue','sheen_level'=>'matte','approval_status'=>'approved',
                    'last_approved_snapshot_json'=>json_encode($selection+['version_no'=>1]),'approved_by'=>'Private','approved_at'=>'2026-01-01']);
                break;
            case 'C380':
                $hash='de967f95f34fb7aa77e8aa59468b239e9df8cee256004c3fe1dc4d5e9733ab13';
                $this->row($s,'leads',['id'=>'lead','lead_code'=>'L-1','customer_name'=>'Private','enquiry_date'=>'2026-01-01']);
                $this->row($s,'options',['id'=>'opt','option_code'=>'O-1','lead_id'=>'lead','option_name'=>'Private','spec_hash'=>$hash,
                    'panel_brand'=>'Sun','panel_model'=>'S20','panel_watts'=>400,'panel_count'=>10,'system_kw_tenths'=>40,
                    'inverter_brand'=>'Volt','inverter_model'=>'V40','inverter_kw_tenths'=>40,'battery_brand'=>'','battery_model'=>'',
                    'battery_kwh_tenths'=>0,'est_annual_kwh'=>5700,'gross_price_cents'=>200000,'stc_rebate_cents'=>10000,
                    'gst_cents'=>19000,'net_payable_cents'=>209000,'warranty_years'=>10,'status'=>'approved']);
                $link=['lead_id'=>'lead','option_id'=>'opt','option_revision_number'=>1,'option_spec_hash'=>$hash];
                $this->row($s,'proposals',$link+['id'=>'proposal','proposal_code'=>'P-1','title'=>'Private','issued_date'=>'2026-01-01',
                    'valid_until_date'=>'2026-10-31','status'=>'approved','deposit_cents'=>9000]);
                $this->row($s,'approvals',$link+['id'=>'approval','approval_code'=>'A-1','proposal_id'=>'proposal',
                    'approver_name'=>'Private','approved_date'=>'2026-01-03','updated_at'=>'2026-01-03']);
                break;
            case 'C038':
                $this->row($s,'jobs',['id'=>1,'job_code'=>'JOB-1','customer_name'=>'Private','site_address'=>'Private','status'=>'accepted']);
                $summary=['run_breakdowns'=>[['length_mm'=>5201],['length_mm'=>5042]],'total_length_mm'=>10243,'total_cents'=>25300];
                $this->row($s,'estimates',['id'=>1,'estimate_code'=>'EST-1','job_id'=>1,'summary_json'=>json_encode($summary),
                    'accepted_by_name'=>'Private','accepted_at'=>'2026-01-01','total_cents'=>25300]);
                $this->seed($s,'UPDATE jobs SET accepted_estimate_id=1 WHERE id=1');
                break;
            case 'C132':
                $this->row($d,'slots',['id'=>'slot','slot_code'=>'S-1','label'=>'Counter','slot_date'=>self::DAY,
                    'start_time'=>'09:00','end_time'=>'12:00','max_orders'=>5]);
                $this->row($s,'plans',['id'=>'plan','plan_ref'=>'P-1','customer_name'=>'Private','start_date'=>'2025-12-01',
                    'due_date'=>self::DAY,'status'=>'ready_for_collection','total_cents'=>500]);
                $this->row($s,'goods',['id'=>'good','sku'=>'SKU-1','serial_or_tag'=>'Private','name'=>'Private','inventory_status'=>'reserved']);
                $this->row($s,'reservations',['id'=>'res','plan_id'=>'plan','good_id'=>'good','sku_snapshot'=>'SKU-1',
                    'serial_or_tag_snapshot'=>'Private','item_name_snapshot'=>'Private','reserved_at'=>'2026-01-01T00:00:00Z']);
                $this->row($s,'payments',['id'=>'payment','plan_id'=>'plan','receipt_reference'=>'PAY-1','receipt_ref_norm'=>'pay1',
                    'payment_date'=>'2026-01-01','amount_cents'=>500]);
                break;
            case 'C163':
                $this->contract($d);
                $this->seed($s,"INSERT INTO products (id,product_code,name) VALUES ('ore','ORE','Iron ore')");
                $this->seed($s,"INSERT INTO trucks (id,rego_number,haulier_name) VALUES ('tk','REG-1','Private')");
                $this->seed($s,"INSERT INTO orders (id,order_ref,account_code,customer_name,product_id,order_date,contracted_kg)
                    VALUES ('o','ORDER-1','AC','Private','ore','2026-01-01',50000)");
                $this->seed($s,"INSERT INTO weighings (id,weighing_ref,order_id,truck_id,product_id,weigh_date,gross_kg,tare_kg,net_kg,status)
                    VALUES ('w','W-1','o','tk','ore','2026-01-02',12800,400,12400,'ticketed')");
                $this->seed($s,"INSERT INTO dockets (id,docket_number,weighing_id,order_id,truck_id,product_id,dispatch_date,gross_kg,tare_kg,net_kg)
                    VALUES ('dc','DOCKET-1','w','o','tk','ore','2026-01-02',12800,400,12400)");
                break;
            case 'C166':
                $this->contract($d);
                $this->seed($s,"INSERT INTO periods (id,period_code,name,start_date,end_date,created_at,updated_at)
                    VALUES ('sp','SP-1','January','2026-01-01','2026-01-31','2026-01-01','2026-01-01')");
                $this->seed($s,"INSERT INTO piles (id,pile_code,name,created_at,updated_at) VALUES ('pile','P-1','Pile','2026-01-01','2026-01-01')");
                $this->seed($s,"INSERT INTO surveys (id,survey_code,period_id,pile_id,survey_date,survey_kg,created_at)
                    VALUES ('sv','SURVEY-1','sp','pile','2026-01-29',50000,'2026-01-29')");
                break;
            case 'C170':
                $this->contract($s);
                $this->seed($d,"INSERT INTO jobs (id,job_code,title,customer_name,created_at,updated_at)
                    VALUES ('job','JOB-1','Job','Private','2026-01-01','2026-01-01')");
                $this->seed($s,"INSERT INTO claims (id,claim_number,contract_id,period_id,claim_date,due_date,claimed_subtotal_cents,
                    disputed_subtotal_cents,approved_subtotal_cents,approved_total_cents,approved_by,approved_at,reviewed_by,reviewed_at,
                    status,created_at,updated_at) VALUES ('claim','CLAIM-1','ct','pr','2026-01-03','2026-01-31',10000,2000,
                    8000,8800,'Approver','2026-01-03','Reviewer','2026-01-03','approved','2026-01-03','2026-01-03')");
                $this->seed($s,"INSERT INTO claim_lines (id,claim_id,origin_period_id,rate_item_id,pit_name,material_class,unit,unit_rate_cents,
                    approved_amount_cents,created_at,updated_at) VALUES ('line','claim','pr','rt','Pit','ore','t',8000,8000,'2026-01-03','2026-01-03')");
                break;
            case 'C286':
                $this->row($s,'staff',['id'=>'staff','staff_code'=>'S-1','full_name'=>'Private']);
                $this->row($s,'jobs',['id'=>'job','job_code'=>'J-1','name'=>'Job']);
                $this->row($s,'codes',['id'=>'code','code'=>'C-1','label'=>'Private']);
                $this->row($s,'timesheets',['id'=>'sheet','timesheet_code'=>'TS-1','staff_id'=>'staff',
                    'week_start_date'=>'2026-01-05','week_end_date'=>'2026-01-11','status'=>'approved']);
                $common=['staff_id'=>'staff','timesheet_id'=>'sheet','job_id'=>'job','code_id'=>'code'];
                $this->row($s,'entries',$common+['id'=>'entry','entry_code'=>'E-1','work_date'=>'2026-01-07','hours_hundredths'=>125,
                    'approved_at'=>'2026-01-08','approved_by'=>'Manager','approved_cost_rate_cents'=>4000,'approved_cost_cents'=>5000,'status'=>'approved']);
                $this->row($s,'approvals',$common+['id'=>'approval','approval_code'=>'A-1','entry_id'=>'entry','actor_name'=>'Manager',
                    'decision'=>'approved','hours_hundredths_snapshot'=>125,'cost_rate_cents_snapshot'=>4000,'cost_cents_snapshot'=>5000,
                    'currency_snapshot'=>'AUD','created_at'=>'2026-01-08']);
                $this->row($d,'jobs',['id'=>'local','job_code'=>'J-2','title'=>'Job','customer_name'=>'Private']);
                break;
            case 'C301':
                $this->row($s,'items',['id'=>'dst','item_code'=>'I','name'=>'Bolts','base_unit'=>'each']);
                $this->row($s,'suppliers',['id'=>'supplier','supplier_code'=>'SUP','name'=>'confidential']);
                $this->row($s,'packs',['id'=>'pack','pack_code'=>'PK','label'=>'Box','base_unit'=>'each','unit_count'=>12]);
                $this->row($s,'offers',['id'=>'src','offer_code'=>'O1','supplier_id'=>'supplier','item_id'=>'dst','pack_id'=>'pack',
                    'pack_size'=>12,'pack_price_cents'=>2400,'unit_price_cents'=>200,'unit_price_micro_cents'=>200000000,
                    'valid_until'=>'2026-12-01']);
                $this->row($d,'components',['id'=>'dst','component_code'=>'C','name'=>'Bolts','unit'=>'each','unit_cost_cents'=>195]);
                break;
            case 'C302':
                foreach (['a'=>3000,'b'=>4000,'c'=>5000] as $job=>$minor) {
                    $this->row($s,'jobs',['id'=>$job,'job_code'=>'J'.$job,'title'=>'confidential','customer_name'=>'confidential',
                        'status'=>'completed','profit_benchmark_tag'=>'ROOF']);
                    $this->row($s,'reviews',['id'=>$job,'job_id'=>$job,'review_code'=>'R'.$job,'review_date'=>'2026-07-20',
                        'status'=>'finalised','snapshot_actual_cost_cents'=>$minor,'snapshot_proposed_extras_cents'=>12345]);
                }
                $this->row($d,'quotes',['id'=>'q','quote_code'=>'Q','title'=>'Job','customer_name'=>'confidential','valid_until'=>'2026-12-31']);
                $this->row($d,'versions',['id'=>'v','quote_id'=>'q','version_code'=>'V1','issued_date'=>'2026-08-01','valid_until'=>'2026-12-31']);
                $this->seed($d, "UPDATE quotes SET active_version_id='v'");
                $this->row($d,'options',['id'=>'dst','quote_id'=>'q','version_id'=>'v','name'=>'Job','unit'=>'job','option_code'=>'O1']);
                break;
            default: throw new \LogicException($id);
        }
    }

    private function history(string $app,string $id): string
    {
        $table=$this->design['connections'][$id]['destination_hint'];
        self::assertMatchesRegularExpression('/^[a-z_]+$/D',$table);
        return $this->native->withDatabase($app,static function(PDO $db) use ($table) {
            $rows=$db->query("SELECT * FROM $table ORDER BY rowid")->fetchAll(PDO::FETCH_ASSOC);
            return hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));
        },true);
    }

    private function prepare(string $id,array $source,array $target): array
    {
        [$a,$b]=$this->pair($id);
        foreach ([$a=>FinanceInbox::PLANS[$id][0],$b=>FinanceInbox::PLANS[$id][1]] as $app=>$family) {
            $pin=RequestCatalogue::pack($family);
            $this->seed($app,"UPDATE {$pin['settings']} SET setup_completed=1,{$pin['site']}='Site A'");
        }
        if (!$source && FinanceInbox::PLANS[$id][4]!=='RenewalReader') $this->specialist($id,$a,$b);
        elseif (!$source) $this->renewal($id,$a,$b);
        else $this->populate($a,$source);
        if ($target) $this->populate($b,$target);
        if ($id==='C294') $this->seed($a,"UPDATE quotes SET status='accepted' WHERE id='1'");
        if ($id==='C014') {
            $this->seed($a,"INSERT INTO dispatches(id,docket_number,site_id,effective_date,status,created_at,updated_at)
                VALUES('2','DD-2','1','2026-09-30','posted','t','t')");
            $this->seed($a,"INSERT INTO movements(id,dispatch_id,site_id,component_id,movement_type,effective_date,qty_dispatched,on_hire_delta,created_at)
                VALUES('2','2','1','1','dispatch','2026-09-30',40,40,'t')");
        }
        return [$a,$b];
    }

    private static function facts(string $id,array $facts,array $recipe,array $local,array $expected): void
    {
        self::assertSame(array_values(array_diff($recipe['fields'],$local)),array_keys($facts));
        foreach ($facts as $key=>$value) {
            if (str_ends_with($key,'_ref')) self::assertMatchesRegularExpression($id==='C132'?'/^[a-f0-9]{40}$/D':'/^[a-f0-9]{64}$/D',$value);
            if ($key==='currency') self::assertSame('AUD',$value);
        }
        foreach ($expected as $key=>$value) self::assertSame($value,$facts[$key]);
        if (FinanceInbox::PLANS[$id][4]==='RenewalReader') self::assertContains(self::DAY,$facts);
        elseif ($id==='C298') self::assertSame('2027-10-02',$facts['effective_date']);
        elseif (!$expected && $id!=='C132') self::assertTrue(in_array(30,$facts,true)||in_array('30',$facts,true));
        if ($id==='C022') self::assertSame('2026-10-02',$facts['service_date']);
        if ($id==='C294') self::assertSame(3,$facts['tax_minor']);
        self::assertStringNotContainsStringIgnoringCase('Private',json_encode($facts));
    }

    #[DataProvider('cases')]
    public function testIndependentReview(string $id,string $op,array $source,array $target,array $local,array $expected): void
    {
        if (!SuiteConsentFixture::requested()) self::markTestSkipped('Run the isolated suite inbox check.');
        $old=$_ENV;
        try {
            foreach (['SUITES_FINANCE_REVIEW','SUITES_REVIEW_INBOX','SUITES_DELIVERY','SUITES_EXTRA_LOOKUPS',
                'SUITES_PRIVATE_LOOKUPS','WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS'] as $flag) $_ENV[$flag]='1';
            $_ENV['WORKSPACE_CONNECTION_EPOCH']=bin2hex(random_bytes(20));
            [$a,$b]=$this->prepare($id,$source,$target);
            $before=$this->history($b,$id);
            $host=new WorkspaceService($this->mysql,$this->native,new AppUserService($this->mysql));
            $reviewer=$this->assign($a,$b);
            $this->assign($a,$b,false);
            $call=fn($app,$op,$in=[])=>$host->run($app,$this->user,['operation'=>$op]+$in);
            $review=fn($op,$in)=>$host->run($b,$reviewer,['operation'=>$op]+$in);
            $recipe=$call($a,'overview')['recipes'][$id];
            $base=['recipe'=>$id,'business'=>$call($a,'business',['label'=>'Finance review'])['id'],'destination'=>$b,
                'confirmedSite'=>true,'zone'=>'Australia/Sydney','confirmedFinance'=>true,'evidenceRef'=>'REF-01',
                'financePeriod'=>'2026-10-31','reviewerId'=>$reviewer,'expiresAt'=>time()+900,
                'selection'=>array_intersect_key($recipe,array_flip(['fields','targetFields']))];
            $base=match($id) {
                'C003'=>['confirmedCost'=>true,'approvedChargeMinor'=>2500],
                'C132'=>['confirmedHandoff'=>true],
                'C163','C166'=>['confirmedMeasurement'=>true,'financePeriod'=>'2026-01-31'],
                'C034'=>['confirmedFinish'=>true],
                'C170','C380'=>['confirmedCurrency'=>true],
                'C286'=>['confirmedLabour'=>true],
                'C302'=>['confirmedAggregate'=>true,'financePeriod'=>'2026-07-31'],
                default=>[],
            }+$base;
            if (FinanceInbox::isPrivate($id)) $base['confirmedPrivate']=true;
            if ($id==='C111') $base['confirmedAccount']=true;
            if (in_array($id,['C431','C433'],true)) $base['confirmedPeriodBoundary']=true;
            self::assertSame([$reviewer],array_column($call($a,'reviewers',$base)['reviewers'],'id'));
            foreach (['reference'=>$a,'target'=>$b] as $key=>$app) {
                $rows=$call($a,'choices',['instance'=>$app]+$base)['rows'];
                self::assertCount(1,$rows,$id.' '.$key.' '.json_encode($rows));
                self::assertStringNotContainsStringIgnoringCase('Private',json_encode($rows));
                $base[$key]=$rows[0]['id'];
            }
            $this->denied('suite_review_required',fn()=>$call($a,'preview',$base));
            $proof=new SuiteConsentFixture($this->mysql,$this->native,$this->pack,$this->user,$this->tmp,$a,$base);
            $sealed=[];
            $link=$proof->activate(static function(array $facts) use (&$sealed) {
                self::assertSame(['digest'],array_keys($facts));
                self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D',$facts['digest']);
                $sealed=$facts;
            });
            $q=['link'=>$link['id'],'revision'=>$link['revision']];
            $send=$q+['confirm'=>$link['digest']];
            $call($a,'enable',$send);
            $waiting=$review('inspect',$q)['state'];
            self::assertSame('unsent',$waiting['requestStatus']);
            self::assertSame([],$waiting['references']);
            self::assertFalse($waiting['canRespond']);
            self::assertArrayNotHasKey('evidenceRef',$waiting);
            self::assertArrayNotHasKey('financePeriod',$waiting);
            for ($i=0;$i<2;$i++) self::assertSame('review',$call($a,'propose',$send)['status']);
            $pending=$review('inspect',$q)['state'];
            self::assertSame([$sealed],$pending['references']);
            self::assertTrue($pending['requiresReviewer']);
            self::assertSame($base['financePeriod'],$pending['financePeriod']);
            self::assertSame($base['evidenceRef'],$pending['evidenceRef']);
            self::assertFalse($call($b,'inspect',$q)['state']['canRespond']);
            $decision=$q+['confirm'=>$pending['decisionToken']];
            if ($op==='decline') $decision['reason']='declined';
            else {
                $this->denied('finance_approval_required',fn()=>$review($op,$decision));
                $decision['manualApproval']=true;
            }
            $this->denied('not_permitted',fn()=>$call($b,$op,$decision));
            $this->denied('stale_preview',fn()=>$review($op,['confirm'=>'stale']+$decision));
            $grant=$this->db->prepare('UPDATE workspace_grants SET revision=? WHERE link_id=? AND actor=? AND operation=?');
            foreach (\FormLogic\Services\Workspace\RouteCatalogue::entry($id)['policies'] as $scope) {
                $grant->execute([$q['revision']+1,$q['link'],$reviewer,$scope]);
                self::assertSame(1,$grant->rowCount());
                $this->denied('not_permitted',fn()=>$review($op,$decision));
                $grant->execute([$q['revision'],$q['link'],$reviewer,$scope]);
            }
            $status=$op==='acknowledge'?'reviewed':'rejected';
            for ($i=0;$i<2;$i++) self::assertSame($status,$review($op,$decision)['status']);
            $answer=$review('inspect',$q)['state']['references'];
            if ($op==='decline') self::assertSame([$sealed],$answer);
            else self::facts($id,$answer[0],$recipe,$local,$expected);
            $origin=$call($a,'inspect',$q)['state'];
            self::assertSame($status,$origin['requestStatus']);
            self::assertSame([$sealed],$origin['references']);
            $ledger=$this->db->prepare('SELECT actor,approver,status FROM workspace_events WHERE link_id=?');
            $ledger->execute([$q['link']]);
            self::assertSame([['actor'=>$this->user,'approver'=>$reviewer,'status'=>$status]],$ledger->fetchAll(PDO::FETCH_ASSOC));
            self::assertSame($before,$this->history($b,$id));
            $proof->verify($link,fn()=>$call($a,'inspect',$q));
            $_ENV['SUITES_FINANCE_REVIEW']='0';
            $this->denied('unknown_contract',fn()=>$review('inspect',$q));
            $_ENV['SUITES_FINANCE_REVIEW']='1';
            $table=match ($id) {
                'C069'=>'approvals','C132'=>'plans','C319'=>'contracts',default=>$this->design['connections'][$id]['source_hint'],
            };
            self::assertMatchesRegularExpression('/^[a-z_]+$/D',$table);
            // Accepted quotes and issued baskets have immutable source rows.
            // Revoke the target match instead of trying to rewrite guest history.
            if (in_array($id,['C003','C170','C286','C294','C450'],true)) $this->seed($b,'UPDATE jobs SET version=version+1');
            elseif ($id==='C034') $this->seed($a,'UPDATE selections SET net_area_sqm=12.26');
            elseif ($id==='C380') $this->seed($a,"UPDATE approvals SET status='invalidated'");
            elseif ($id==='C302') $this->seed($b,'UPDATE options SET version=version+1');
            elseif (in_array($id,['C038','C430'],true)) $this->seed($b,'UPDATE settings SET version=version+1');
            else $this->seed($a,"UPDATE $table SET is_demo=1");
            $this->denied('mapping_changed',fn()=>$review('inspect',$q));
        } finally { $_ENV=$old; }
    }
}
