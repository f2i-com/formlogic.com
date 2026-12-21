<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\MaterialsEvidence;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';
require_once __DIR__.'/RequestWizardChecks.php';
require_once __DIR__.'/SyntheticGuestRows.php';

final class MaterialsEvidenceTest extends TestCase
{
    use RequestWizardChecks, SpecialistFixture, SyntheticGuestRows;

    public static function cases(): iterable
    {
        $day='2026-10-01';
        $stamp=$day.'T09:00:00Z';
        $instant=['utc'=>$day.'T09:00:00.000000Z','zone'=>'UTC'];
        $stems=['stems_per_bunch_snapshot'=>20,'reserved_stems'=>80,'allocated_stems'=>70,'shortage_stems'=>10,'harvest_week'=>$day];
        $term=['start_date'=>'2026-01-01','end_date'=>'2026-12-31','status'=>'active'];
        $cases=[
            'C076'=>[[
                'exceptions'=>['exception_type'=>'wrong_variant_sensor','wrong_part_id'=>'1','van_load_id'=>'1','status'=>'open'],
                'jobs'=>['status'=>'mismatch_hold'],'van_loads'=>['status'=>'mismatch_returned','released_at'=>$stamp],
            ],[],['exception_code'=>'wrong_variant_sensor'],"UPDATE exceptions SET status='resolved'"],
            'C108'=>[[
                'approvals'=>['decision'=>'approved','revision_number'=>1,'is_active'=>1,'invalidated_at'=>''],
                'orders'=>['active_design_id'=>'1','approved_revision_id'=>'1','approved_revision_number'=>1,'servings_target'=>40,
                    'pickup_date'=>$day,'pickup_time'=>'19:00','status'=>'design_approved'],
                'revisions'=>['revision_number'=>1,'status'=>'approved','superseded_by_revision_id'=>null],
                'designs'=>['latest_revision_id'=>'1','latest_revision_number'=>1],'tiers'=>['servings'=>40],
            ],[],['portions_count'=>40,'due_at'=>['utc'=>$instant['utc'],'zone'=>'Australia/Sydney']],"UPDATE approvals SET is_active=0"],
            'C130'=>[[
                'cut_lines'=>['component_type'=>'moulding_rail','cut_status'=>'pending','cut_width_mm'=>600,
                    'cut_height_mm'=>30,'quantity'=>2,'material_code'=>'PR01'],
                'quotes'=>['selected_design_id'=>'1','approved_at'=>$stamp,'status'=>'approved'],
                'designs'=>['is_selected'=>1,'frame_outer_width_mm'=>600,'frame_outer_height_mm'=>400],
                'profiles'=>['profile_code'=>'PR01','face_width_mm'=>30,'status'=>'active'],
            ],[],['length_qty'=>'1200','unit'=>'mm'],"UPDATE cut_lines SET cut_status='cut'"],
            'C148'=>[[
                'allocations'=>$stems+['status'=>'active','allocated_whole_bunches'=>3,'allocated_loose_stems'=>10],
                'orders'=>$stems+['issued_at'=>$stamp,'status'=>'issued'],
            ],[],['stems_count'=>70],"UPDATE allocations SET status='voided'"],
            'C152'=>[[
                'dispatches'=>['status'=>'dispatched','net_weight_grams'=>99000],
                'bales'=>['closed_run_id'=>'1','status'=>'closed','gross_weight_grams'=>100000,'tare_weight_grams'=>1000,'net_weight_grams'=>99000],
            ],['routes'=>['route_code'=>'TEST','status'=>'active']],[],"UPDATE dispatches SET status='voided'"],
            'C175'=>[[
                'batches'=>['stage'=>'ready','finished_output_grams'=>9000,'ready_date'=>$day],
                'distributions'=>['distribution_date'=>$day,'weight_grams'=>4000,'original_weight_grams'=>4000],
                'members'=>['status'=>'active'],
            ],['members'=>['status'=>'active'],'periods'=>$term,'plots'=>['status'=>'active'],'allocations'=>$term+['allocation_share'=>'full']],
                ['quantity'=>'4000','unit'=>'g'],"UPDATE distributions SET is_voided=1"],
            'C181'=>[[
                'items'=>['status'=>'allocated','test_tag_status'=>'passed','disposition_pathway'=>'donation'],
                'placements'=>['status'=>'allocated','allocated_date'=>$day,'recipient_private_phone'=>'PRIVATE','created_at'=>$stamp],
                'release_reviewers'=>['can_approve_electrical'=>1],'partners'=>['status'=>'active'],
                'reviews'=>['decision'=>'approved_for_donation','review_date'=>$day,'electrical_verified'=>1,
                    'accessories_verified'=>1,'status'=>'recorded','created_at'=>$stamp],
            ],[],['cleared_at'=>$instant],"UPDATE placements SET status='cancelled'"],
            'C234'=>[[
                'supplies'=>['category'=>'pantry_staples','unit'=>'tin','on_hand_qty'=>2,'reserved_qty'=>2,'status'=>'active'],
                'appointments'=>['status'=>'scheduled','pickup_date'=>$day],
                'unfilled_requests'=>['appointment_id'=>'1','category'=>'pantry_staples','unit'=>'tin','requested_qty'=>5,
                    'item_label'=>'PRIVATE','status'=>'open'],
            ],[],['quantity'=>'5','unit'=>'tin','need_date'=>$day],"UPDATE unfilled_requests SET status='cancelled'"],
            'C296'=>[[
                'handovers'=>['collected_at'=>$stamp,'status'=>'recorded','collector_name'=>'PRIVATE','is_internal'=>0],
                'orders'=>['status'=>'packed_ready','is_internal'=>0],
                'slots'=>['start_time'=>'08:00','end_time'=>'10:00'],'shelves'=>['status'=>'active'],
                'bags'=>['status'=>'staged','shelf_id'=>'1','is_internal'=>0],
            ],[],['collected_at'=>$instant],"UPDATE handovers SET is_internal=1"],
            'C304'=>[[
                'inspections'=>['asset_unit_id'=>1,'return_condition'=>'damaged','placed_in_maintenance'=>1,'qty_returned'=>1],
                'booking_lines'=>['asset_unit_id'=>1,'status'=>'returned','qty_hired'=>1,'qty_returned'=>1],
                'assets'=>['tracking_mode'=>'serial'],'asset_units'=>['status'=>'maintenance','condition_grade'=>'needs_repair'],
            ],[],['fault_code'=>'damaged'],"UPDATE asset_units SET status='available'"],
            'C317'=>[[
                'jobs'=>['stage'=>'cutting'],'panels'=>['workshop_status'=>'pending','grain_direction'=>'length',
                    'length_mm'=>600,'width_mm'=>400,'thickness_mm'=>16,'qty'=>4],
                'board_finishes'=>['finish_category'=>'veneer','thickness_mm'=>16,'status'=>'active'],
                'cabinets'=>['status'=>'active','cabinet_type'=>'base'],
            ],[],['quantity'=>'4','unit'=>'panel'],"UPDATE panels SET workshop_status='cut'"],
            'C346'=>[[
                'choices'=>['status'=>'active','meal_code_snapshot'=>'R01','portions'=>6],
                'boxes'=>['status'=>'scheduled','delivery_date'=>$day,'total_portions'=>6],'subscriptions'=>['status'=>'active'],
                'menus'=>['status'=>'open','delivery_date'=>$day],'meals'=>['status'=>'active','meal_code'=>'R01'],
            ],['accounts'=>['status'=>'active'],'products'=>['status'=>'active','category'=>'rolls','unit_label'=>'roll'],
                'standing_orders'=>['day_of_week'=>4,'status'=>'active']],
                ['portions_count'=>6,'due_date'=>$day],"UPDATE boxes SET status='paused'"],
            'C367'=>[[
                'orders'=>['status'=>'confirmed','cartons_qty'=>2,'pack_size_snapshot'=>12,'eggs_total'=>24,'delivery_date'=>$day],
                'cartons'=>['status'=>'packed','cartons_packed'=>2,'cartons_assigned'=>2,'eggs_submitted'=>25,'pack_size'=>12,
                    'loose_eggs_remainder'=>1,'best_before_date'=>'2026-10-10'],
            ],[],['carton_count'=>2,'delivery_date'=>$day],"UPDATE orders SET status='cancelled'"],
            'C373'=>[[
                'work_orders'=>['status'=>'scheduled','primary_section_id'=>'1','planned_date'=>$day,'completed_date'=>''],
                'roads'=>['status'=>'active'],'sections'=>['status'=>'active','chainage_start_m'=>0,'chainage_end_m'=>20],
            ],[],['due_date'=>$day],"UPDATE work_orders SET status='completed'"],
            'C381'=>[[
                'repairs'=>['status'=>'recorded','outcome'=>'further_work','post_repair_test_result'=>'failed','created_at'=>$stamp],
                'items'=>['status'=>'in_repair','test_tag_status'=>'failed','disposition_pathway'=>'unassigned'],
            ],[],['fault_code'=>'failed'],"UPDATE repairs SET status='voided'"],
            'C404'=>[[
                'exceptions'=>['status'=>'open','issue_type'=>'damaged_required','loan_id'=>'1','return_check_id'=>'1','resolved_qty'=>0],
                'periods'=>['start_min'=>480,'end_min'=>510],'kits'=>['status'=>'incomplete'],'kit_components'=>['status'=>'damaged','is_required'=>1],
                'loans'=>['status'=>'returned_incomplete'],'return_checks'=>['status'=>'recorded','outcome'=>'damaged_required'],
            ],[],['fault_code'=>'damaged_required'],"UPDATE exceptions SET status='resolved'"],
        ];
        foreach ($cases as $id=>$case) yield $id=>[$id,...$case];
        foreach (['C019'=>'repair_fault_and_instant_unavailable','C146'=>'meter_reading_unavailable',
            'C327'=>'fabrication_authority_unavailable','C351'=>'stem_recipe_unavailable'] as $id=>$reason) {
            yield $id=>[$id,[],[],[],$reason];
        }
    }

    #[DataProvider('cases')]
    public function testMaterials(string $id,array $rows,array $destination,array $expected,string $invalidate): void
    {
        [$a,$b,$c]=$this->pair($id);
        $c+=['record'=>'1','version'=>1,'mapped_record'=>'1','mapped_version'=>1,'item_resolved'=>true,
            'unit_resolved'=>true,'period_open'=>true,'duplicates_checked'=>true,'unit'=>$expected['unit']??'each',
            'handoff_only'=>true,'local_contact_resolved'=>true,'handling_confirmed'=>true,
            'approved_codes'=>['fault_code'=>['failed','damaged','damaged_required'],'exception_code'=>['wrong_variant_sensor']],
            'collection_member'=>'1','one_roll_per_portion'=>true,'bound_meal'=>'1','bound_box'=>'1',
            'approved_request'=>['supply'=>'1','version'=>1,'request'=>'1','request_version'=>1,'verified'=>true]];
        $reader=new MaterialsEvidence($this->native);
        $read=static fn(array $ctx,string $op='propose')=>$reader->read($id,$op,$ctx,$ctx['permitted_fields']);
        $omitted=match ($id) {
            'C148'=>['ready_at'],'C152'=>['bale_count','weight_qty','unit'],default=>[],
        };
        if ($omitted) {
            $this->denied('fields_required',fn()=>$read($c));
            $c['permitted_fields']=array_values(array_diff($c['permitted_fields'],$omitted));
        }
        $this->denied('not_permitted',fn()=>$read(['grants_current'=>false]+$c));
        $this->denied('operation_not_permitted',fn()=>$read($c,'apply'));
        if (!$rows) {
            $this->denied($invalidate,fn()=>$read($c));
            return;
        }
        $this->populate($a,$rows);
        if ($id==='C296') {
            // The guest permits a receipt only while the bag is staged on an active shelf.
            $this->seed($a,"UPDATE bags SET status='collected',shelf_id=NULL,collected_at='2026-10-01T09:00:00Z',collected_handover_id='1'");
            $this->seed($a,"UPDATE orders SET status='collected'");
        }
        if ($destination) $this->populate($b,$destination);
        $localKeys=match ($id) {
            'C152'=>['route_ref'],'C175'=>['plot_ref','garden_member'],'C346'=>['standing_order','bakery_product'],default=>[],
        };
        foreach ($localKeys as $key) {
            $c['local'][$key]=['value'=>'1','revision'=>1,'authority'=>$b];
            $c['local_revisions'][$key]=1;
        }
        $table=$this->design['connections'][$id]['destination_hint'];
        self::assertMatchesRegularExpression('/^[a-z_]+$/D',$table);
        $snapshot=fn()=>$this->native->withDatabase($b,static fn(PDO $db)=>$db->query("SELECT * FROM $table ORDER BY id")->fetchAll(PDO::FETCH_ASSOC),true);
        $before=$snapshot();
        foreach ($c['permitted_fields'] as $key) {
            if (!str_ends_with($key,'_ref') || in_array($key,$localKeys,true)) continue;
            $this->bind($c,$key,$key.':1');
            $expected[$key]=$c['alias_bindings'][$key]['value'];
        }
        $this->denied('stale_record',fn()=>$read(['version'=>2,'mapped_version'=>2,
            'approved_request'=>['version'=>2]+$c['approved_request']]+$c));
        $this->denied('missing_mapping',fn()=>$read(['alias_bindings'=>[]]+$c));
        $this->denied('missing_mapping',fn()=>$read(['mapped_version'=>2]+$c));
        if ($localKeys) $this->denied('missing_mapping',fn()=>$read(['local_revisions'=>[]]+$c));
        if (in_array('private',$c['grants'],true)) $this->denied('not_permitted',fn()=>$read(['release_confirmed'=>false]+$c));
        if (in_array('ledger',$c['grants'],true)) $this->denied('not_permitted',fn()=>$read(['period_open'=>false]+$c));
        if ($id==='C234') $this->denied('missing_mapping',fn()=>$read(['approved_request'=>[]]+$c));
        if ($id==='C346') $this->denied('missing_mapping',fn()=>$read(['one_roll_per_portion'=>false]+$c));
        $out=$read($c);
        $this->wizardChecks($id,$a,$b,$out);
        self::assertSame(array_values(array_diff($c['permitted_fields'],$localKeys)),array_keys($out));
        foreach ($expected as $k=>$v) self::assertSame($v,$out[$k]);
        self::assertStringNotContainsString('PRIVATE',json_encode($out,JSON_THROW_ON_ERROR));
        $c['actor']='receiver';
        $c['grants'][]='review';
        self::assertSame($out,$read($c,'review'));
        $this->seed($a,$invalidate);
        $this->denied('stale_record',fn()=>$read($c,'review'));
        self::assertSame($before,$snapshot());
    }
}
