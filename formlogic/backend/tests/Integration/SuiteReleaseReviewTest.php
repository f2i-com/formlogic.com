<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\ReleaseInbox;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SuitePeerFixture.php';
require_once __DIR__.'/SyntheticGuestRows.php';

final class SuiteReleaseReviewTest extends TestCase
{
    use SuitePeerFixture, SyntheticGuestRows;
    private const DAY='2026-01-03';

    public static function cases(): iterable
    {
        foreach (ReleaseInbox::PLANS as $id=>$_) {
            foreach (['acknowledge','decline'] as $op) yield "$id-$op"=>[$id,$op];
        }
    }

    private static function records(string $id): array
    {
        $day=self::DAY;
        $active=['status'=>'active'];
        $vin=['vin'=>'ABCD0123456789012'];
        $solar='de967f95f34fb7aa77e8aa59468b239e9df8cee256004c3fe1dc4d5e9733ab13';
        $approved=['option_id'=>'1','lead_id'=>'1','option_revision_number'=>1,'option_spec_hash'=>$solar];
        return match ($id) {
            'C025'=>[['boards'=>$active+['board_type'=>'main_switchboard','phases'=>'1_phase'],
                'visits'=>['visit_date'=>$day,'job_type'=>'maintenance','status'=>'finalised',
                    'snapshot_locked_at'=>'2026-01-02T19:00:00Z','snapshot_hash'=>hash('sha256','{}|[]'),'board_snapshot_json'=>'{}'],
                'revisions'=>['visit_id'=>'1','entity_kind'=>'board','change_type'=>'visit_finalised','board_id'=>'1','site_id'=>'1']],
                ['defects'=>['status'=>'open']],'defects'],
            'C043'=>[['packages'=>['status'=>'open','package_code'=>'RF1','due_date'=>$day],'bidders'=>$active,
                'scope_items'=>['item_code'=>'S1'],'bids'=>['status'=>'invited']],
                ['tenders'=>['status'=>'draft','open_date'=>'2025-12-01','internal_review_date'=>'2026-01-01','rft_reference'=>'RF1','submission_due_date'=>$day,'submission_due_time'=>'09:30']],'tenders'],
            'C052'=>[['parcels'=>['job_ref'=>'J1','survey_type'=>'feature_level','latest_revision_code'=>'R1','status'=>'issued'],
                'deliverables'=>['revision_code'=>'R1','manifest_seal_sha256'=>hash('sha256','J1|R1|[{"id":"D01"}]'),
                    'file_manifest_snapshot_json'=>'[{"id":"D01"}]','issued_at'=>'2026-01-03T19:00:00Z']],
                ['projects'=>$active],'projects'],
            'C072'=>[['vehicles'=>$vin+['status'=>'available','build_year'=>2019]],['lots'=>$vin+['status'=>'catalogued','year'=>2019]],'lots'],
            'C086'=>[['buildings'=>$active,'requests'=>['scope'=>'common_property','status'=>'approved','building_id'=>'1'],
                'committee_roles'=>$active],
                ['packages'=>['status'=>'open','external_ref_id'=>'M1','issue_date'=>'2026-01-01','due_date'=>$day],
                    'scope_items'=>['item_code'=>'S1']],'scope_items'],
            'C146'=>[['machines'=>$active+['machine_code'=>'M1','machine_type'=>'Harvester','charge_unit'=>'per_hour'],
                'bookings'=>['status'=>'completed','completed_date'=>$day,'machine_id'=>'1','planned_hectares_x100'=>100,'field_id'=>'1'],
                'logs'=>['log_date'=>$day,'entry_type'=>'field_work','hectares_x100'=>100,'work_minutes'=>120,'status'=>'recorded']],
                ['machines'=>$active+['asset_code'=>'M1','meter_unit'=>'hrs','category'=>'other','current_meter_x10'=>99,
                    'lifetime_meter_x10'=>99,'last_reading_date'=>$day,'commissioned_date'=>'2025-12-01'],
                    'readings'=>['machine_id'=>'1','reading_type'=>'normal','reading_date'=>$day,'meter_value_x10'=>99,
                        'lifetime_meter_after_x10'=>99,'previous_meter_x10'=>49,'delta_x10'=>50],
                    'plans'=>$active+['machine_id'=>'1','trigger_mode'=>'hours','interval_meter_x10'=>90,'next_due_lifetime_x10'=>90]],'plans'],
            'C327'=>[['vehicles'=>['job_number'=>'JOB1','status'=>'approved'],
                'approvals'=>['vehicle_id'=>'1','status'=>'approved','authority_ref'=>'A1','decided_date'=>$day],
                'estimates'=>$active+['vehicle_id'=>'1','approval_id'=>'1','line_type'=>'part_aftermarket','unit_label'=>'pcs','quantity'=>2],
                'parts'=>['status'=>'needed','part_type'=>'aftermarket','vehicle_id'=>'1','estimate_id'=>'1','unit_label'=>'pcs',
                    'quantity'=>2,'part_number'=>'S1']],
                ['products'=>$active+['sku'=>'S1','unit_label'=>'pcs','spec_url'=>'https://example.invalid/spec'],
                    'orders'=>['customer_po_ref'=>'JOB1','product_sku_snapshot'=>'S1','product_id'=>'1','planned_qty'=>2,
                        'unit_label_snapshot'=>'pcs','status'=>'planned'],'work_centres'=>$active,
                    'operations'=>$active+['product_id'=>'1','work_centre_id'=>'1']],'orders'],
            'C418'=>[['shows'=>['show_date'=>$day,'status'=>'confirmed']],
                ['clients'=>$active,'jobs'=>['job_type'=>'poster','delivery_date'=>$day,'status'=>'approved_for_print',
                    'width_mm'=>300,'height_mm'=>400,'quantity'=>2,'unit_label'=>'units'],
                    'proofs'=>['status'=>'draft','current_revision_no'=>1],
                    'revisions'=>['revision_no'=>1,'file_checksum'=>'hash1','width_mm'=>300,'height_mm'=>400,'quantity'=>2]],'proofs'],
            'C164'=>[['rebuilds'=>['rebuild_ref'=>'RB1','status'=>'open']],
                ['shutdowns'=>['status'=>'planning'],'jobs'=>['trade'=>'mechanical','status'=>'planned','work_order_ref'=>'RB1'],
                    'requirements'=>['status'=>'pending','is_mandatory'=>1,'part_number'=>'P1','component_category'=>'mechanical',
                        'required_qty'=>2,'unit'=>'ea','job_id'=>'1','shutdown_id'=>'1']],'requirements'],
            'C178'=>[['leads'=>['lead_code'=>'L1','enquiry_date'=>'2026-01-01'],'sites'=>['lead_id'=>'1'],
                'options'=>['option_code'=>'O1','site_id'=>'1','lead_id'=>'1','revision_number'=>1,'spec_hash'=>$solar,
                    'panel_brand'=>'Sun','panel_model'=>'S20','panel_watts'=>400,'panel_count'=>10,'system_kw_tenths'=>40,
                    'inverter_brand'=>'Volt','inverter_model'=>'V40','inverter_kw_tenths'=>40,'battery_brand'=>'','battery_model'=>'',
                    'battery_kwh_tenths'=>0,'est_annual_kwh'=>5700,'gross_price_cents'=>200000,'stc_rebate_cents'=>10000,
                    'gst_cents'=>19000,'net_payable_cents'=>209000,'warranty_years'=>10,'status'=>'approved'],
                'proposals'=>$approved+['issued_date'=>'2026-01-01','valid_until_date'=>'2026-10-31','status'=>'approved'],
                'approvals'=>$approved+['status'=>'active','approval_type'=>'customer_acceptance','proposal_id'=>'1',
                    'approver_name'=>'Private','approved_date'=>$day]],['sites'=>$active],'sites'],
            'C179'=>[['meters'=>$active+['nmi_or_serial'=>'WM1','unit'=>'kL','utility_type'=>'water','meter_role'=>'main'],
                'readings'=>$active+['reading_date'=>$day,'unit'=>'kL','closing_tenths'=>251]],
                ['meters'=>$active+['serial_number'=>'WM1','meter_type'=>'ultrasonic']],'meters'],
            'C199'=>[['visits'=>['status'=>'completed','visit_type'=>'delivery_only','delivered_date'=>$day],
                'signoffs'=>$active+['handover_checklist_ref'=>'LOAN1','outcome'=>'completed','safety_demonstrated'=>1,'anchors_load_tested'=>1,'signer_role'=>'client','signoff_date'=>$day]],
                ['loans'=>$active+['issued_date'=>$day,'loan_code'=>'LOAN1','collection_method'=>'home_delivery']],'loans'],
            'C215'=>[['roles'=>$active+['role_code'=>'R1'],'staff'=>$active+['role_id'=>'1'],
                'skills'=>$active+['assessment_method'=>'practical_observation'],'requirements'=>$active,
                'evidence'=>['status'=>'reviewed','evidence_type'=>'practical_assessment'],
                'reviews'=>['outcome'=>'competent','verification_ref'=>'R1','evidence_id'=>'1','review_date'=>$day,'valid_until_date'=>'2090-01-03']],
                ['roles'=>$active+['role_code'=>'R1','requires_certification'=>1]],'roles'],
            'C368'=>[['events'=>$active+['event_date'=>$day,'start_reading_l'=>100,'end_reading_l'=>200,'volume_used_l'=>100,'duration_minutes'=>60,'is_anomaly'=>0]],
                ['bookings'=>['status'=>'scheduled','field_id'=>'1','planned_hectares_x100'=>100,
                    'scheduled_start_date'=>$day,'scheduled_end_date'=>$day]],'bookings'],
        };
    }

    #[DataProvider('cases')]
    public function testRelease(string $id,string $op): void
    {
        $scope=['confirmedRelease'=>true];
        $grant='review';
        if (in_array($id,['C072','C199','C215'],true)) {
            $scope['confirmedPrivate']=true;
            $grant='private';
        }
        if (in_array($id,['C146','C164','C327'],true)) {
            $scope['checkPeriodConfirmed']=true;
            $grant='ledger';
        }
        if (in_array($id,['C025','C178','C179','C199','C215','C368'],true)) {
            $scope['scheduledFor']=($id==='C215'?'2090-01-03':self::DAY).'T09:30';
        }
        if ($id==='C368') $scope['scheduledEnd']=self::DAY.'T10:30';
        $this->peerCase($id,$op,'SUITES_RELEASE_REVIEW',$grant,$scope,
            function(string $a,string $b) use ($id): callable {
                [$source,$target,$table]=self::records($id);
                $this->populate($a,$source);
                if ($id==='C086') $this->seed($a,"INSERT INTO decisions(id,motion_number,request_id,meeting_type,decision_date,title,
                    outcome,votes_for,votes_against,quorum_met,decided_by_role_id,created_at,updated_at)
                    VALUES('1','M1','1','committee','2025-11-15','Common property','approved',6,1,1,'1','2025-11-15','2025-11-15')");
                $this->populate($b,$target);
                if ($id==='C418') {
                    $this->seed($b,"INSERT INTO decisions(id,decision_code,revision_id,proof_id,job_id,client_id,decision_type,
                        revision_no,revision_checksum,reviewer_name,reviewer_role,decided_at,created_at) VALUES(
                        '1','D1','1','1','1','1','approved',1,'hash1','Private','client','2026-01-01','2026-01-01')");
                    $this->seed($b,"UPDATE revisions SET status='approved',approved_at='2026-01-01'");
                    $this->seed($b,"UPDATE proofs SET status='approved',approved_revision_id='1',approved_revision_no=1,approved_checksum='hash1'");
                }
                return fn(string $target)=>$this->seed($b,"UPDATE $table SET version=version+1 WHERE id=?",[$target]);
            },static function(array $facts) use ($id): void {
                self::assertNotEmpty($facts);
                self::assertDoesNotMatchRegularExpression('/Private|ABCD0123456789012|LOAN1|WM1/',json_encode($facts));
                if ($id==='C418') self::assertSame(['show_ref'],array_keys($facts));
                if ($id==='C146') self::assertSame(['machine_ref'],array_keys($facts));
                if ($id==='C327') self::assertSame(['2','pcs'],[$facts['quantity'],$facts['unit']]);
                if ($id==='C043') self::assertSame(['package_ref','scope_ref'],array_keys($facts));
                if ($id==='C072') self::assertSame(['vehicle_ref'],array_keys($facts));
                if ($id==='C164') self::assertSame(['rebuild_ref'],array_keys($facts));
                if ($id==='C179') self::assertSame('25.1',$facts['reading_qty']);
                if ($id==='C215') self::assertSame('competent',$facts['eligibility_code']);
            });
    }
}
