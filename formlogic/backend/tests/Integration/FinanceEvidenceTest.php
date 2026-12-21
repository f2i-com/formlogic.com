<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\FinanceEvidence;
use FormLogic\Services\Workspace\OperationsReview;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';
require_once __DIR__.'/SyntheticGuestRows.php';
require_once __DIR__.'/RequestWizardChecks.php';

/** Generate synthetic records including FK parents against the installed schema. */
final class FinanceEvidenceTest extends TestCase
{
    use SpecialistFixture, SyntheticGuestRows, RequestWizardChecks;

    public static function cases(): iterable
    {
        $cases = [
            'C022'=>['visits'=>['status'=>'completed','started_at'=>'2026-10-01T23:30:00Z','completed_at'=>'2026-10-02T00:00:00Z']],
            'C036'=>[],
            'C048'=>['rolls'=>['material_id'=>1],'allocations'=>['roll_id'=>1,'source_type'=>'roll','status'=>'cut',
                'allocated_length_mm'=>30,'cut_on'=>'2026-10-01']],
            'C054'=>['claims'=>['status'=>'certified'],'assessments'=>['certified_payable_cents'=>30]],
            'C057'=>['dockets'=>['status'=>'verified','tip_cost_cents'=>30]],
            'C119'=>['shifts'=>['status'=>'completed','service_date'=>'2026-10-01'],
                'sales'=>['gross_revenue_cents'=>30,'portions_sold'=>3,'locked_unit_price_cents'=>10]],
            'C263'=>['periods'=>['included_minutes'=>60,'remaining_minutes'=>60],'entries'=>['status'=>'approved','billable_minutes'=>30,'ticket_id'=>'1']],
            'C276'=>['milestones'=>['status'=>'accepted','accepted_at'=>'2026-10-01','fee_cents'=>30]],
            'C294'=>['quotes'=>['status'=>'sent','accepted_version_id'=>'1','accepted_package_id'=>'1',
                'accepted_subtotal_cents'=>30,'accepted_tax_cents'=>3,'accepted_total_cents'=>33],
                'versions'=>['status'=>'accepted'],'acceptances'=>['subtotal_cents_snapshot'=>30,'tax_cents_snapshot'=>3,
                    'total_cents_snapshot'=>33,'accepted_at'=>'2026-10-01']],
            'C309'=>['adjustments'=>['adjustment_type'=>'damage','amount_cents'=>30]],
            'C316'=>['bids'=>['status'=>'awarded'],'prices'=>['amount_cents'=>30,'price_status'=>'priced']],
            'C335'=>['statements'=>['status'=>'issued','currency'=>'AUD'],'expenses'=>['status'=>'posted','statement_id'=>'1','amount_cents'=>30]],
            'C348'=>['markets'=>['status'=>'closed'],'sales'=>['status'=>'recorded','qty'=>3,'unit_price_cents'=>10,'line_total_cents'=>30]],
            'C352'=>['payouts'=>['status'=>'paid','approved_by'=>'Auditor','paid_cents'=>30,'net_payout_cents'=>30,'outstanding_cents'=>0]],
            'C365'=>['statements'=>['status'=>'issued','reviewed_at'=>'2026-10-01','subtotal_cents'=>30]],
            'C376'=>['sales'=>['status'=>'posted','currency'=>'AUD','revenue_cents'=>30]],
            'C394'=>['credits'=>['status'=>'applied','currency'=>'AUD','amount_cents'=>30],
                'sessions'=>['duration_min'=>30,'start_min'=>600,'end_min'=>630,'session_fee_cents'=>30,'deposit_allocated_cents'=>30,'credit_id'=>'1','status'=>'completed','currency'=>'AUD','deposit_applied_cents'=>30]],
            'C396'=>['redemptions'=>['entry_type'=>'redemption','status'=>'applied','value_used_cents'=>30]],
            'C422'=>['screenings'=>['start_minute'=>600,'runtime_min'=>100,'end_minute'=>700,'buffer_end_minute'=>725],'tickets'=>['price_cents'=>30,'payment_status'=>'paid','paid_at'=>'2026-10-01','status'=>'confirmed']],
            'C440'=>[],
            'C446'=>['bookings'=>['start_time'=>'09:00','end_time'=>'10:00'],'readings'=>['reading_type'=>'return','vehicle_id'=>'1','booking_id'=>'1',
                'odometer_km'=>40,'previous_odometer_km'=>10,'delta_km'=>30,'status'=>'recorded']],
            'C450'=>['baskets'=>['issued_at'=>'2026-10-01','status'=>'issued','total_landed_cents'=>30]],
        ];
        foreach ($cases as $id=>$rows) yield $id=>[$id,$rows];
    }

    public static function quoteCases(): iterable
    {
        $cases = [
            'C023'=>['services'=>['active'=>1,'service_code'=>'mowing','unit_label'=>'each'],
                'properties'=>['status'=>'active'],'stops'=>['property_id'=>'1','status'=>'completed','stop_ref'=>'S-1'],
                'extras'=>['property_id'=>'1','stop_id'=>'1','service_id'=>'1','quantity'=>30,'unit_label'=>'each','crew_verified_by'=>'staff']],
            'C029'=>['quotes'=>['status'=>'accepted','accepted_at'=>'2026-10-01','total_inc_gst_cents'=>30]],
            'C034'=>[],
            'C038'=>[],
            'C050'=>['quotes'=>['status'=>'accepted','accepted_at'=>'2026-10-01','total_cents'=>30],
                'jobs'=>['accepted_quote_id'=>'1']],
            'C055'=>['quotes'=>['status'=>'accepted','total_inc_gst_cents'=>30]],
            'C069'=>['bookings'=>['vehicle_id'=>'1','start_minute'=>600,'end_minute'=>660,'total_duration_mins'=>60],
                'approvals'=>['extra_id'=>'1','status'=>'approved','decided_at'=>'2026-10-01','quoted_price_cents'=>30]],
            'C077'=>['quotes'=>['status'=>'approved','approved_at'=>'2026-10-01','accessories_total_cents'=>30,'grand_total_cents'=>30]],
            'C127'=>[],
            'C298'=>['agreements'=>['status'=>'active','start_date'=>'2026-10-01','end_date'=>'2027-10-01'],
                'quotes'=>['status'=>'accepted','agreement_id'=>'1','proposed_start_date'=>'2027-10-02','proposed_end_date'=>'2028-10-01','successor_agreement_id'=>'2'],
                'decisions'=>['successor_agreement_id'=>'2','outcome'=>'accepted','agreement_id'=>'1']],
            'C326'=>['vehicles'=>['build_year'=>2025],'offers'=>['status'=>'accepted','offer_price_cents'=>30,'net_changeover_cents'=>30]],
            'C354'=>['quotes'=>['status'=>'approved','approved_at'=>'2026-10-01','locked_total_cents'=>30]],
            'C361'=>['prices'=>['tier_id'=>'1','scope_type'=>'tier','status'=>'active','min_cartons'=>1,'effective_from'=>'2025-01-01','negotiated_unit_price_cents'=>30]],
            'C380'=>[],
            'C393'=>['options'=>['category'=>'base_service','pricing_mode'=>'per_set'],'estimates'=>['status'=>'approved','currency'=>'AUD','approved_date'=>'2026-10-01','base_subtotal_cents'=>30,'total_price_cents'=>30]],
            'C426'=>['extras'=>['status'=>'approved','approved_at'=>'2026-10-01','quoted_cents'=>30]],
            'C430'=>['positions'=>['slot_geometry'=>'full_page'],'orders'=>['slot_geometry'=>'full_page','status'=>'confirmed','confirmed_at'=>'2026-10-01','net_total_cents'=>30,'gross_rate_cents'=>30]],
            'C436'=>['estimates'=>['status'=>'approved','requires_approval'=>1,'decided_at'=>'2026-10-01','estimated_mins'=>30,'quoted_cents'=>30]],
            'C439'=>['changes'=>['status'=>'accepted','decided_at'=>'2026-10-01','fee_delta_cents'=>30]],
        ];
        foreach ($cases as $id=>$rows) yield $id=>[$id,$rows];
    }

    #[DataProvider('quoteCases')]
    public function testQuoteReference(string $id,array $rows): void
    {
        [$a,$b,$c]=$this->pair($id);
        $c+=['record'=>'1','version'=>1,'currency'=>'AUD','period'=>'FY27-04','approved_services'=>['mowing'],
            'period_open'=>true,'duplicates_checked'=>true,'originator'=>'sender','finance_reviewer'=>'receiver',
            'approved_version'=>true,'manual_finance_approval'=>true];
        $reader=new FinanceEvidence($this->native);
        $read=static fn(string $op,array $ctx)=>$reader->read($id,$op,$ctx,$ctx['permitted_fields']);
        if (!$rows) {
            $this->denied('measure_unavailable',fn()=>$read('propose',$c));
            return;
        }
        $this->populate($a,$rows);
        foreach ($c['permitted_fields'] as $field) {
            if (str_ends_with($field,'_ref')) $this->bind($c,$field,$field.':1');
        }
        $this->denied('stale_record',fn()=>$read('propose',['version'=>2]+$c));
        $bound=$read('propose',$c);
        if ($id==='C023') {
            $choices=fn()=>$this->native->withDatabase($a,
                static fn(PDO $db)=>OperationsReview::choices($db,'C023',true,''),true);
            self::assertSame(['1'],array_column($choices(),'id'));
            $this->wizardChecks($id,$a,$b,$bound);
            $this->seed($a,"UPDATE properties SET status='paused'");
            self::assertSame([],$choices());
            $this->seed($a,"UPDATE properties SET status='active'");
            $this->seed($a,"UPDATE extras SET crew_verified_by=''");
            self::assertSame([],$choices());
            $this->seed($a,"UPDATE extras SET crew_verified_by='staff',quantity=1.5");
            self::assertSame([],$choices());
        }
        if ($id!=='C023') {
            self::assertSame(['digest'],array_keys($bound));
            $c['actor']='receiver';
            $c['grants'][]='review';
            $this->denied('finance_approval_required',fn()=>$read('review',$c));
            $c['approval']=['by'=>'receiver']+$bound;
            $this->denied('finance_approval_required',fn()=>$read('review',['period'=>'FY27-05']+$c));
            $bound=$read('review',$c);
        }
        self::assertSame($c['permitted_fields'],array_keys($bound));
        if ($id==='C298') self::assertSame('2027-10-02',$bound['effective_date']);
        else self::assertTrue(in_array(30,$bound,true)||in_array('30',$bound,true));
        self::assertSame(0,$this->native->withDatabase($b,static fn(PDO $db)=>(int)$db->query('SELECT COUNT(*) FROM quotes')->fetchColumn(),true));
    }

    #[DataProvider('cases')]
    public function testInstalledPair(string $id,array $rows): void
    {
        [$a,$b,$c]=$this->pair($id);
        $c+=['record'=>'1','version'=>1,'currency'=>'AUD','period'=>'FY27-04','mapped_record'=>'1','mapped_version'=>1,
            'period_open'=>true,'duplicates_checked'=>true,'originator'=>'sender','finance_reviewer'=>'receiver',
            'approved_version'=>true,'manual_finance_approval'=>true,'local_revisions'=>['job_ref'=>1],
            'local'=>['job_ref'=>['value'=>'1','authority'=>$b,'revision'=>1]]];
        $reader=new FinanceEvidence($this->native);
        $read=static fn(string $op,array $ctx)=>$reader->read($id,$op,$ctx,$ctx['permitted_fields']);
        if (!$rows) {
            $this->denied('measure_unavailable',fn()=>$read('propose',$c));
            return;
        }
        $this->populate($b,['jobs'=>['status'=>'active']]);
        $this->populate($a,$rows);
        if ($id==='C294') $this->seed($a,"UPDATE quotes SET status='accepted' WHERE id='1'");
        foreach ($c['permitted_fields'] as $field) {
            if ($field!=='job_ref' && str_ends_with($field,'_ref')) $this->bind($c,$field,$field.':1');
        }
        $this->denied('not_permitted',fn()=>$read('propose',['period_open'=>false]+$c));
        $this->denied('missing_mapping',fn()=>$read('propose',['local'=>[]]+$c));
        $bound=$read('propose',$c);
        self::assertSame(['digest'],array_keys($bound));
        $c['actor']='receiver';
        $c['grants'][]='review';
        $this->denied('finance_approval_required',fn()=>$read('review',$c));
        $c['approval']=['by'=>'receiver']+$bound;
        $evidence=$read('review',$c);
        self::assertSame(array_values(array_diff($c['permitted_fields'],['job_ref'])),array_keys($evidence));
        self::assertTrue(in_array(30,$evidence,true)||in_array('30',$evidence,true));
        if ($id==='C022') self::assertSame('2026-10-02',$evidence['service_date']);
        if ($id==='C294') self::assertSame(3,$evidence['tax_minor']);
        $this->denied('finance_approval_required',fn()=>$read('review',['period'=>'FY27-05']+$c));
        $this->seed($b,"UPDATE jobs SET version=version+1 WHERE id='1'");
        $this->denied('missing_mapping',fn()=>$read('review',$c));
        self::assertSame(0,$this->native->withDatabase($b,static fn(PDO $db)=>(int)$db->query('SELECT COUNT(*) FROM cost_lines')->fetchColumn(),true));
    }
}
