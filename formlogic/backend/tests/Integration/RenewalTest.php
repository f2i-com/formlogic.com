<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\RenewalReader;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';

final class RenewalTest extends TestCase
{
    use SpecialistFixture;

    private const DAY='2090-02-01';
    private const START='2090-01-01';

    private function context(string $id,string $subject,string $record='r'): array
    {
        [$s,$d,$c]=$this->pair($id);
        $c+=['record'=>$record,'mapped_record'=>$record,'mapped_subject'=>$subject,'version'=>1,
            'originator'=>'sender','finance_reviewer'=>'receiver','approved_version'=>true,'period_open'=>true,'duplicates_checked'=>true];
        $this->row($d,'accounts',['id'=>'target','account_code'=>'ACC-1','company_name'=>'Local','contact_name'=>'Private']);
        $this->row($d,'agreements',['id'=>'agreement','agreement_code'=>'AGR-1','account_id'=>'target','title'=>'Local',
            'start_date'=>'2089-01-01','end_date'=>self::DAY]);
        $c['local']['agreement_ref']=['authority'=>$d,'value'=>'agreement','revision'=>1];
        $c['local_revisions']['agreement_ref']=1;
        return [$s,$c];
    }

    private function row(string $app,string $table,array $values): void
    {
        $values+=['created_at'=>'2026-01-01T00:00:00Z'];
        if (!in_array($table,['assessments','retentions','releases'],true)) $values+=['updated_at'=>'2026-01-01T00:00:00Z'];
        $params=implode(',',array_fill(0,count($values),'?'));
        $this->seed($app,"INSERT INTO $table (".implode(',',array_keys($values)).") VALUES ($params)",array_values($values));
    }

    private function read(array $c): array
    {
        return (new RenewalReader($this->native))->read($c['route'],'propose',$c,$c['permitted_fields']);
    }

    private function preview(array $c,array $expected): void
    {
        self::assertSame($expected,$this->read($c));
        $this->denied('missing_mapping',fn()=>$this->read(['mapped_record'=>'stale']+$c));
        $this->denied('not_permitted',fn()=>$this->read(['grants_current'=>false]+$c));
        $this->seed($c['destination_install'],"UPDATE agreements SET renewal_stage='non_renewing' WHERE id='agreement'");
        $this->denied('agreement_unavailable',fn()=>$this->read($c));
    }

    public function testC018CabinClashExclusion(): void
    {
        [$s,$c]=$this->context('C018','site');
        $this->row($s,'sites',['id'=>'site','site_code'=>'S-1','name'=>'Private']);
        $this->row($s,'cabins',['id'=>'unit','unit_code'=>'U-1','serial_number'=>'Private','name'=>'Unit',
            'cabin_type'=>'Office','home_yard'=>'Local','current_yard'=>'Local','current_site_id'=>'site','movement_status'=>'installed']);
        $this->row($s,'contracts',['id'=>'r','contract_ref'=>'C-1','cabin_id'=>'unit','site_id'=>'site','status'=>'installed',
            'planned_start_date'=>self::START,'planned_end_date'=>self::DAY]);
        $this->preview($c,['contract_ref'=>'C-1','site_ref'=>'site','end_date'=>self::DAY]);
        $this->seed($s,"UPDATE contracts SET clash_flagged=1 WHERE id='r'");
        $this->denied('not_due',fn()=>$this->read($c));
    }

    public function testC020OriginalInstrumentOnly(): void
    {
        [$s,$c]=$this->context('C020','901','903');
        $this->bind($c,'rental_ref','903');
        $this->bind($c,'instrument_ref','901');
        $this->row($s,'accounts',['id'=>900,'account_code'=>'ACC-1','account_holder_name'=>'Private']);
        foreach ([901=>'in_repair',902=>'rented'] as $key=>$status) {
            $this->row($s,'instruments',['id'=>$key,'asset_tag'=>'T-'.$key,'serial_number'=>'S-'.$key,
                'instrument_type'=>'Guitar','brand_model'=>'Brand','status'=>$status]);
        }
        $this->row($s,'rentals',['id'=>903,'rental_code'=>'R-1','account_id'=>900,'student_name'=>'Private','instrument_id'=>901,
            'loaner_instrument_id'=>902,'status'=>'in_repair_with_loaner','start_date'=>self::START,'term_end_date'=>self::DAY]);
        $this->preview($c,['rental_ref'=>$c['alias_bindings']['rental_ref']['value'],
            'instrument_ref'=>$c['alias_bindings']['instrument_ref']['value'],'end_date'=>self::DAY]);
        $this->denied('stale_mapping',fn()=>$this->read(['mapped_subject'=>'902']+$c));
    }

    public function testC084NoticeDateIsNotExpiry(): void
    {
        [$s,$c]=$this->context('C084','unit');
        $this->row($s,'units',['id'=>'unit','unit_code'=>'U-1','aisle_code'=>'A','area_m2_x100'=>100,'status'=>'awaiting_cleaning']);
        $this->row($s,'tenants',['id'=>'tenant','tenant_code'=>'T-1','full_name'=>'Private']);
        $this->row($s,'agreements',['id'=>'r','agreement_code'=>'A-1','tenant_id'=>'tenant','unit_id'=>'unit',
            'locked_period_rate_cents'=>1000,'move_in_date'=>self::START,'status'=>'notice_given','notice_date'=>'2090-01-20']);
        $this->denied('not_due',fn()=>$this->read($c));
        $this->seed($s,"UPDATE agreements SET status='vacated',move_out_date=? WHERE id='r'",[self::DAY]);
        $this->preview($c,['agreement_ref'=>'r','unit_ref'=>'unit','end_date'=>self::DAY]);
    }

    public function testC092VerifiedOptionOnActiveLease(): void
    {
        [$s,$c]=$this->context('C092','lease');
        $this->row($s,'premises',['id'=>'site','premises_code'=>'P-1','property_name'=>'Private']);
        $this->row($s,'leases',['id'=>'lease','lease_code'=>'L-1','premises_id'=>'site','tenant_name'=>'Private',
            'start_date'=>self::START,'expiry_date'=>'2090-03-31','option_notice_date'=>self::DAY]);
        $this->row($s,'milestones',['id'=>'r','lease_id'=>'lease','premises_id'=>'site','milestone_type'=>'option_notice',
            'title'=>'Review','due_date'=>self::DAY,'confirmation_status'=>'confirmed','confirmed_at'=>self::START]);
        $this->preview($c,['lease_ref'=>'lease','milestone_ref'=>'r','due_date'=>self::DAY]);
        $this->seed($s,"UPDATE leases SET status='draft' WHERE id='lease'");
        $this->denied('not_due',fn()=>$this->read($c));
    }

    public function testC264ApprovalAloneDoesNotAdvanceProviderDate(): void
    {
        [$s,$c]=$this->context('C264','domain');
        $this->row($s,'clients',['id'=>'client','client_code'=>'CL-1','company_name'=>'Private']);
        $this->row($s,'providers',['id'=>'provider','provider_code'=>'PR-1','name'=>'Private']);
        $this->row($s,'domains',['id'=>'domain','domain_code'=>'D-1','client_id'=>'client','provider_id'=>'provider',
            'domain_name'=>'example.test','provider_renewal_date'=>self::START]);
        $this->row($s,'decisions',['id'=>'decision','decision_code'=>'DEC-1','client_id'=>'client','asset_type'=>'domain',
            'domain_id'=>'domain','cycle_renewal_date'=>self::START,'decision_status'=>'approved','execution_status'=>'awaiting_provider']);
        $this->denied('not_due',fn()=>$this->read($c));
        $this->row($s,'renewals',['id'=>'r','renewal_code'=>'R-1','decision_id'=>'decision','client_id'=>'client',
            'provider_id'=>'provider','asset_type'=>'domain','domain_id'=>'domain','previous_renewal_date'=>self::START,
            'new_renewal_date'=>self::DAY,'provider_receipt_ref'=>'Private','renewed_at'=>self::START]);
        $this->seed($s,"UPDATE domains SET provider_renewal_date=?,last_provider_ref='Private' WHERE id='domain'",[self::DAY]);
        $this->seed($s,"UPDATE decisions SET execution_status='renewed' WHERE id='decision'");
        $this->preview($c,['domain_ref'=>'domain','renewal_date'=>self::DAY]);
    }

    public function testC312SameUnreplacedUnitOnly(): void
    {
        [$s,$c]=$this->context('C312','901','902');
        $this->row($s,'sites',['id'=>900,'site_code'=>'S-1','site_name'=>'Site','customer_name'=>'Private']);
        $this->row($s,'units',['id'=>901,'site_id'=>900,'asset_tag'=>'TAG-1','serial_number'=>'Private','installed_on'=>'2089-01-01',
            'last_serviced_on'=>self::START,'next_service_due_on'=>self::DAY]);
        $this->row($s,'services',['id'=>902,'service_code'=>'SV-1','site_id'=>900,'unit_id'=>901,'scheduled_on'=>self::START,
            'completed_on'=>self::START,'status'=>'completed']);
        $this->preview($c,['unit_ref'=>'901','service_date'=>self::START,'next_date'=>self::DAY]);
        $this->seed($s,"UPDATE units SET status='replaced' WHERE id=901");
        $this->denied('not_due',fn()=>$this->read($c));
    }

    public function testC319ReleaseReminderOnlyForOutstandingRetention(): void
    {
        [$s,$c]=$this->context('C319','900','900');
        $this->row($s,'contracts',['id'=>900,'contract_code'=>'C-1','project_name'=>'Private','subcontractor_name'=>'Private',
            'status'=>'practical_completion','pc_date'=>self::START,'dlp_expiry_date'=>self::DAY]);
        $this->row($s,'claims',['id'=>901,'claim_code'=>'CL-1','contract_id'=>900,'claim_no'=>1,'period_end_date'=>self::START,
            'submitted_date'=>self::START,'due_date'=>self::DAY,'claimed_cumulative_cents'=>10000,'gross_this_claim_cents'=>10000,'status'=>'certified']);
        $this->row($s,'assessments',['id'=>902,'assessment_code'=>'A-1','contract_id'=>900,'claim_id'=>901,
            'assessed_date'=>self::START,'assessor_name'=>'Private','retention_withheld_cents'=>500]);
        $this->row($s,'retentions',['id'=>903,'contract_id'=>900,'claim_id'=>901,'assessment_id'=>902,
            'amount_cents'=>500,'withheld_date'=>self::START]);
        $this->preview($c,['contract_ref'=>'C-1','release_date'=>self::DAY]);
        $this->row($s,'releases',['id'=>904,'release_code'=>'REL-1','contract_id'=>900,'release_stage'=>'dlp_final',
            'amount_cents'=>500,'release_date'=>self::DAY,'approved_by'=>'Private']);
        $this->denied('not_due',fn()=>$this->read($c));
    }

    public function testC385DistinctTankIntervals(): void
    {
        [$s,$c]=$this->context('C385','tank');
        $c+=['line'=>'reading','line_version'=>1];
        $this->row($s,'sites',['id'=>'site','site_code'=>'S-1','client_name'=>'Private','address'=>'Private']);
        $this->row($s,'visits',['id'=>'r','visit_number'=>'V-1','site_id'=>'site','visit_date'=>self::START,'technician_name'=>'Private',
            'next_visit_date'=>self::DAY,'status'=>'completed']);
        foreach (['tank'=>31,'other'=>7] as $key=>$days) {
            $this->row($s,'tanks',['id'=>$key,'tank_code'=>'T-'.$key,'site_id'=>'site','name'=>'Private','service_interval_days'=>$days]);
            $this->row($s,'readings',['id'=>$key==='tank'?'reading':'short','reading_number'=>'R-'.$key,'site_id'=>'site',
                'tank_id'=>$key,'visit_id'=>'r','recorded_date'=>self::START]);
        }
        $this->denied('not_due',fn()=>$this->read(['line'=>'short','mapped_subject'=>'other']+$c));
        $this->preview($c,['tank_ref'=>'tank','service_date'=>self::START,'next_date'=>self::DAY]);
    }

    public function testC431PlanMustHaveMatchingRetainerPeriod(): void
    {
        [$s,$c]=$this->context('C431','client');
        $c+=['line'=>'cycle','line_version'=>1];
        $this->row($s,'clients',['id'=>'client','client_code'=>'C-1','company_name'=>'Private']);
        $this->row($s,'plans',['id'=>'r','plan_code'=>'P-1','name'=>'Private','included_minutes'=>120]);
        $this->row($s,'periods',['id'=>'cycle','period_code'=>'PER-1','client_id'=>'client','plan_id'=>'r','period_label'=>'Month',
            'start_date'=>self::START,'end_date'=>self::DAY,'included_minutes'=>120,
            'consumed_included_minutes'=>45,'remaining_minutes'=>75]);
        $this->denied('term_unverified',fn()=>$this->read($c));
        $c['period_boundary_approved']=true;
        $this->preview($c,['account_ref'=>'client','plan_ref'=>'r','end_date'=>self::DAY]);
        self::assertSame(75,$this->native->withDatabase($s,static fn(\PDO $db)=>
            $db->query("SELECT remaining_minutes FROM periods WHERE id='cycle'")->fetchColumn()));
    }

    public function testC433NoSeatOrSubscriberDisclosure(): void
    {
        [$s,$c]=$this->context('C433','product');
        $this->bind($c,'contract_ref','r');
        $this->bind($c,'product_ref','product');
        $c+=['line'=>'pool','line_version'=>1];
        $this->row($s,'publishers',['id'=>'publisher','publisher_code'=>'PB-1','name'=>'Private']);
        $this->row($s,'products',['id'=>'product','product_code'=>'PROD-1','publisher_id'=>'publisher','name'=>'Private']);
        $this->row($s,'contracts',['id'=>'r','contract_code'=>'C-1','publisher_id'=>'publisher','title'=>'Private',
            'start_date'=>self::START,'renewal_date'=>self::DAY]);
        $this->row($s,'pools',['id'=>'pool','pool_code'=>'P-1','contract_id'=>'r','product_id'=>'product',
            'publisher_id'=>'publisher','pool_name'=>'Private','total_seats'=>10]);
        $this->denied('term_unverified',fn()=>$this->read($c));
        $c['period_boundary_approved']=true;
        $this->preview($c,['contract_ref'=>$c['alias_bindings']['contract_ref']['value'],
            'product_ref'=>$c['alias_bindings']['product_ref']['value'],'end_date'=>self::DAY]);
    }
}
