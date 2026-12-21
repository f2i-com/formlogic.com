<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/** Deliberately small source projections. No equipment issue, production, repair or purchasing command. */
final class MaterialsEvidence extends ReviewedReader
{
    private const OMIT=[
        'C148'=>['ready_at'], // Issuing a customer order sheet does not prove physical readiness.
        'C152'=>['bale_count','weight_qty','unit'], // Handoff permits a reference only on this route.
    ];
    private const BLOCK=[
        'C019'=>'repair_fault_and_instant_unavailable',
        'C146'=>'meter_reading_unavailable',
        'C327'=>'fabrication_authority_unavailable',
        'C351'=>'stem_recipe_unavailable',
    ];

    private const PLANS=[
        'C076'=>"SELECT e.job_id job_ref, e.wrong_part_id part_ref, e.exception_type exception_code
            FROM exceptions e JOIN jobs j ON j.id=e.job_id JOIN parts p ON p.id=e.wrong_part_id
            JOIN van_loads l ON l.id=e.van_load_id AND l.part_id=p.id AND l.job_id=j.id
            WHERE e.id=:record AND e.version=:version AND e.status='open' AND e.exception_type='wrong_variant_sensor'
            AND j.status='mismatch_hold' AND l.status='mismatch_returned' AND l.released_at<>''
            AND e.is_demo=0 AND j.is_demo=0 AND p.is_demo=0 AND l.is_demo=0",

        'C108'=>"SELECT o.id cake_ref, d.id design_ref, o.servings_target portions_count, o.pickup_date, o.pickup_time
            FROM approvals a JOIN orders o ON o.id=a.order_id AND o.approved_revision_id=a.revision_id
                AND o.active_design_id=a.design_id AND o.approved_revision_number=a.revision_number
            JOIN designs d ON d.id=a.design_id AND d.order_id=o.id AND d.latest_revision_id=a.revision_id
                AND d.latest_revision_number=a.revision_number
            JOIN revisions r ON r.id=a.revision_id AND r.design_id=d.id AND r.order_id=o.id AND r.revision_number=a.revision_number
            WHERE a.id=:record AND o.version=:version AND a.decision='approved' AND a.is_active=1 AND COALESCE(a.invalidated_at,'')=''
            AND o.status='design_approved' AND r.status='approved' AND COALESCE(r.superseded_by_revision_id,'')=''
            AND a.is_demo=0 AND o.is_demo=0 AND d.is_demo=0 AND r.is_demo=0
            AND o.servings_target=(SELECT SUM(t.servings) FROM tiers t WHERE t.order_id=o.id AND t.is_demo=0)
            AND (SELECT COUNT(*) FROM approvals x WHERE x.order_id=o.id AND x.decision='approved' AND x.is_active=1)=1",

        'C130'=>"SELECT q.id job_ref, p.id profile_ref, l.cut_width_mm*l.quantity length_qty, 'mm' unit
            FROM cut_lines l JOIN quotes q ON q.id=l.quote_id AND q.selected_design_id=l.design_id
            JOIN designs d ON d.id=l.design_id AND d.quote_id=q.id JOIN profiles p ON p.id=d.profile_id
            WHERE l.id=:record AND l.version=:version AND l.component_type='moulding_rail' AND l.cut_status='pending'
            AND q.status IN ('approved','in_workshop') AND q.approved_at<>'' AND d.is_selected=1 AND p.status='active'
            AND l.quantity=2 AND l.material_code=p.profile_code AND l.cut_width_mm IN (d.frame_outer_width_mm,d.frame_outer_height_mm)
            AND l.cut_height_mm=p.face_width_mm AND l.is_demo=0 AND q.is_demo=0 AND d.is_demo=0 AND p.is_demo=0",

        'C148'=>"SELECT a.order_id order_ref, a.variety_id variety_ref, a.allocated_stems stems_count
            FROM allocations a JOIN orders o ON o.id=a.order_id AND o.variety_id=a.variety_id AND o.harvest_week=a.harvest_week
            JOIN varieties v ON v.id=a.variety_id WHERE a.id=:record AND o.version=:version
            AND a.status='active' AND o.status='issued' AND o.issued_at<>'' AND a.is_demo=0 AND o.is_demo=0 AND v.is_demo=0
            AND a.allocated_stems=o.allocated_stems AND a.stems_per_bunch_snapshot=o.stems_per_bunch_snapshot
            AND a.stems_per_bunch_snapshot>0 AND a.shortage_stems=o.shortage_stems AND a.reserved_stems=o.reserved_stems
            AND a.reserved_stems=a.allocated_stems+a.shortage_stems AND a.shortage_stems>=0
            AND a.allocated_loose_stems=a.allocated_stems%a.stems_per_bunch_snapshot
            AND a.allocated_whole_bunches*a.stems_per_bunch_snapshot+a.allocated_loose_stems=a.allocated_stems
            AND (SELECT COUNT(*) FROM allocations x WHERE x.order_id=o.id AND x.status='active')=1",

        'C152'=>"SELECT d.id dispatch_ref FROM dispatches d JOIN bales b ON b.id=d.bale_id AND b.closed_run_id=d.closing_run_id
            WHERE d.id=:record AND d.version=:version AND d.status='dispatched' AND b.status='closed'
            AND d.net_weight_grams>0 AND d.net_weight_grams=b.net_weight_grams AND d.is_demo=0 AND b.is_demo=0
            AND (SELECT COUNT(*) FROM dispatches x WHERE x.bale_id=b.id AND x.status='dispatched')=1",

        'C175'=>"SELECT d.batch_id batch_ref, d.weight_grams quantity, 'g' unit, d.member_id, d.distribution_date
            FROM distributions d JOIN batches b ON b.id=d.batch_id AND b.site_id=d.site_id JOIN members m ON m.id=d.member_id
            WHERE d.id=:record AND d.version=:version AND d.is_voided=0 AND b.stage IN ('ready','depleted')
            AND m.status='active' AND d.is_demo=0 AND b.is_demo=0 AND m.is_demo=0 AND b.ready_date<>'' AND d.distribution_date>=b.ready_date
            AND b.finished_output_grams>=(SELECT SUM(x.weight_grams) FROM distributions x WHERE x.batch_id=b.id AND x.is_voided=0)",

        'C181'=>"SELECT p.item_id item_ref, p.id placement_ref, v.created_at cleared_at
            FROM placements p JOIN items i ON i.id=p.item_id JOIN reviews v ON v.item_id=i.id
            JOIN release_reviewers u ON u.id=v.reviewer_id JOIN partners h ON h.id=p.partner_id
            WHERE p.id=:record AND p.version=:version AND p.status='allocated' AND i.status='allocated'
            AND i.disposition_pathway='donation' AND i.test_tag_status='passed' AND v.decision='approved_for_donation'
            AND v.status='recorded' AND v.electrical_verified=1 AND v.accessories_verified=1 AND u.can_approve_electrical=1
            AND v.review_date<=p.allocated_date AND v.created_at<=p.created_at AND h.status='active'
            AND p.is_demo=0 AND i.is_demo=0 AND v.is_demo=0 AND u.is_demo=0 AND h.is_demo=0
            AND NOT EXISTS (SELECT 1 FROM reviews x WHERE x.item_id=i.id AND x.status='recorded' AND x.id<>v.id AND x.created_at>=v.created_at)
            AND NOT EXISTS (SELECT 1 FROM salvaged_parts x WHERE x.item_id=i.id AND x.status IN ('recorded','issued_to_repair'))
            AND (SELECT COUNT(*) FROM placements x WHERE x.item_id=i.id AND x.status<>'cancelled')=1",

        // The supply and the unfilled request must already be paired by an authorised reviewer.
        // Never join free-text labels or guess the product from the category.
        'C234'=>"SELECT s.id product_ref, r.requested_qty quantity, s.unit, a.pickup_date need_date
            FROM supplies s JOIN unfilled_requests r ON r.id=:request AND r.version=:request_version
                AND r.category=s.category AND r.unit=s.unit JOIN appointments a ON a.id=r.appointment_id
            WHERE s.id=:record AND s.version=:version AND s.status='active' AND r.status='open' AND a.status='scheduled'
            AND s.is_demo=0 AND r.is_demo=0 AND a.is_demo=0 AND r.requested_qty>s.on_hand_qty-s.reserved_qty",

        'C296'=>"SELECT h.order_id order_ref, h.id handover_ref, h.collected_at
            FROM handovers h JOIN bags b ON b.id=h.bag_id AND b.collected_handover_id=h.id AND b.order_id=h.order_id
            JOIN orders o ON o.id=h.order_id WHERE h.id=:record AND h.version=:version AND h.status='recorded'
            AND b.status='collected' AND b.collected_at=h.collected_at AND o.status='collected'
            AND h.is_demo=0 AND b.is_demo=0 AND o.is_demo=0 AND h.is_internal=0 AND b.is_internal=0 AND o.is_internal=0
            AND (SELECT COUNT(*) FROM handovers x WHERE x.bag_id=b.id AND x.status='recorded')=1",

        'C304'=>"SELECT CAST(i.asset_id AS TEXT) asset_ref, CAST(i.id AS TEXT) inspection_ref, i.return_condition fault_code
            FROM inspections i JOIN returns r ON r.id=i.return_id AND r.booking_id=i.booking_id
            JOIN booking_lines l ON l.id=i.booking_line_id AND l.booking_id=i.booking_id AND l.asset_id=i.asset_id
            JOIN asset_units u ON u.id=i.asset_unit_id AND u.asset_id=l.asset_id AND l.asset_unit_id=u.id
            WHERE i.id=:record AND l.version=:version AND i.return_condition='damaged' AND i.placed_in_maintenance=1
            AND u.status='maintenance' AND u.condition_grade='needs_repair' AND l.status='returned' AND l.qty_returned=l.qty_hired
            AND i.qty_returned=1 AND l.qty_hired=1 AND i.is_demo=0 AND r.is_demo=0 AND l.is_demo=0 AND u.is_demo=0",

        'C317'=>"SELECT p.id panel_ref, p.board_finish_id material_ref, p.qty quantity, 'panel' unit
            FROM panels p JOIN board_finishes f ON f.id=p.board_finish_id JOIN cabinets c ON c.id=p.cabinet_id AND c.job_id=p.job_id
            JOIN jobs j ON j.id=p.job_id WHERE p.id=:record AND p.version=:version AND p.workshop_status='pending'
            AND j.stage='cutting' AND f.status='active' AND c.status='active' AND p.thickness_mm=f.thickness_mm AND p.length_mm>0 AND p.width_mm>0
            AND COALESCE(p.cut_batch_id,'')='' AND COALESCE(p.pack_id,'')='' AND p.is_demo=0 AND f.is_demo=0 AND c.is_demo=0 AND j.is_demo=0",

        'C346'=>"SELECT b.id order_ref, c.meal_id product_ref, c.portions portions_count, b.delivery_date due_date
            FROM choices c JOIN boxes b ON b.id=c.box_id AND b.menu_id=c.menu_id AND b.subscription_id=c.subscription_id
            JOIN subscriptions s ON s.id=b.subscription_id JOIN menus u ON u.id=b.menu_id AND u.delivery_date=b.delivery_date
            JOIN meals m ON m.id=c.meal_id AND m.meal_code=c.meal_code_snapshot
            WHERE c.id=:record AND b.version=:version AND c.status='active' AND b.status='scheduled'
            AND s.status='active' AND m.status='active' AND u.status='open'
            AND c.is_demo=0 AND m.is_demo=0 AND s.is_demo=0 AND u.is_demo=0 AND b.is_demo=0
            AND NOT EXISTS (SELECT 1 FROM pauses p WHERE p.subscription_id=s.id AND p.menu_id=u.id AND p.status='active')
            AND (SELECT COUNT(*) FROM choices x WHERE x.box_id=b.id AND x.meal_id=c.meal_id AND x.status='active')=1",

        'C367'=>"SELECT c.id product_ref, o.cartons_qty carton_count, o.delivery_date
            FROM orders o JOIN cartons c ON c.id=o.carton_id AND c.grade_id=o.grade_id AND c.flock_id=o.flock_id
            WHERE o.id=:record AND o.version=:version AND o.status='confirmed' AND c.status='packed'
            AND o.is_demo=0 AND c.is_demo=0 AND o.pack_size_snapshot=c.pack_size AND o.eggs_total=o.pack_size_snapshot*o.cartons_qty
            AND c.cartons_assigned>=o.cartons_qty AND c.cartons_assigned<=c.cartons_packed AND c.best_before_date>=o.delivery_date",

        'C373'=>"SELECT w.id work_order_ref, s.id section_ref, w.planned_date due_date
            FROM work_orders w JOIN sections s ON s.id=w.primary_section_id AND s.road_id=w.road_id JOIN roads r ON r.id=w.road_id
            WHERE w.id=:record AND w.version=:version AND w.status='scheduled' AND s.status='active' AND r.status='active'
            AND w.is_demo=0 AND s.is_demo=0 AND r.is_demo=0 AND COALESCE(w.completed_date,'')=''",

        'C381'=>"SELECT r.item_id item_ref, r.post_repair_test_result fault_code
            FROM repairs r JOIN items i ON i.id=r.item_id WHERE r.id=:record AND i.version=:version
            AND r.status='recorded' AND r.outcome='further_work' AND r.post_repair_test_result='failed'
            AND i.status='in_repair' AND i.disposition_pathway='unassigned' AND i.test_tag_status='failed'
            AND i.is_demo=0 AND r.is_demo=0
            AND NOT EXISTS (SELECT 1 FROM repairs x WHERE x.item_id=i.id AND x.status='recorded' AND x.id<>r.id AND x.created_at>=r.created_at)
            AND NOT EXISTS (SELECT 1 FROM placements x WHERE x.item_id=i.id AND x.status<>'cancelled')",

        'C404'=>"SELECT k.id kit_ref, c.id component_ref, e.issue_type fault_code
            FROM exceptions e JOIN kits k ON e.kit_id=k.id JOIN kit_components c ON c.id=e.kit_component_id AND c.kit_id=k.id
            JOIN return_checks r ON r.id=e.return_check_id AND r.kit_id=k.id AND r.loan_id=e.loan_id
            WHERE e.id=:record AND e.version=:version AND e.status='open' AND e.issue_type='damaged_required'
            AND r.status='recorded' AND r.outcome='damaged_required' AND k.status IN ('incomplete','quarantined')
            AND c.is_required=1 AND c.status='damaged' AND e.resolved_qty=0
            AND c.is_demo=0 AND k.is_demo=0 AND r.is_demo=0 AND e.is_demo=0",
    ];

    public function read(string $id,string $op,array $c,array $selected): array
    {
        $route=$this->verifyContext($id,$op,$c,$selected,self::OMIT[$id]??[]);
        if (isset(self::BLOCK[$id])) throw new PolicyFailure(self::BLOCK[$id],409);
        PolicyFailure::check(isset(self::PLANS[$id]),'unknown_contract',422);
        PolicyFailure::check(($c['mapped_record']??null)===$c['record'] && ($c['mapped_version']??null)===$c['version']
            && ($c['duplicates_checked']??false)===true,'missing_mapping',409);
        $args=['record'=>$c['record'],'version'=>$c['version']];
        if ($id==='C234') {
            $pair=$c['approved_request']??null;
            PolicyFailure::check(is_array($pair) && ($pair['supply']??null)===$c['record'] && ($pair['version']??null)===$c['version']
                && is_string($pair['request']??null) && $pair['request']!=='' && is_int($pair['request_version']??null)
                && ($pair['verified']??false)===true,'missing_mapping',409);
            $args+=['request'=>$pair['request'],'request_version'=>$pair['request_version']];
        }
        $row=$this->snapshot($c['source_install'],static fn(PDO $db)=>self::one($db,self::PLANS[$id],$args));
        if (($c['hostBindings']??null) instanceof RequestBindings) $c=$c['hostBindings']->bind($c,$row);
        $local=$this->localFields($id,$c,$row);
        $facts=$bindings=[];
        $private=in_array('private',$route['policies'],true);
        foreach ($selected as $key) {
            if (isset($local[$key])) {
                $bindings[$key]=['origin'=>'local','class'=>'site'];
                continue;
            }
            $value=$row[$key]??null;
            if (str_ends_with($key,'_ref')) {
                $value=self::reference($c,$key,$value);
                PolicyFailure::check(!in_array($value,$facts,true),'missing_mapping',409);
                $spec=$private?['class'=>'alias','as_alias'=>true]:['class'=>$key==='dispatch_ref'?'consignment':'document'];
            } elseif (in_array($key,['quantity','length_qty'],true)) {
                PolicyFailure::check(is_int($value) && $value>0,'invalid_quantity',409);
                $value=(string)$value;
                $spec=['class'=>'quantity','scale'=>0,'unit'=>$row['unit']];
            } elseif ($key==='unit') {
                PolicyFailure::check($value===($c['unit']??null),'unit_mismatch',409);
                $spec=['class'=>'unit','values'=>[$value]];
            } elseif ($key==='due_at') {
                $value=self::instant(self::clock($row['pickup_date'],$row['pickup_time'],$c));
                $spec=['class'=>'instant'];
            } elseif (in_array($key,['cleared_at','collected_at'],true)) {
                $value=['value'=>$value,'zone'=>'UTC'];
                $spec=['class'=>'instant'];
            } elseif (str_ends_with($key,'_date')) {
                $spec=['class'=>'date'];
            } elseif (str_ends_with($key,'_count')) {
                $spec=['class'=>'count','min'=>1,'max'=>1000000];
            } elseif (in_array($key,['exception_code','fault_code'],true)) {
                $spec=['class'=>'status','values'=>$c['approved_codes'][$key]??[]];
            } else {
                throw new PolicyFailure('invalid_contract',422);
            }
            $facts[$key]=$value;
            $bindings[$key]=['origin'=>'source']+$spec;
        }
        $contract=FieldContract::fromDesign($route,RouteCatalogue::types(),$bindings,$selected);
        return RoutePolicy::project($contract,$op,$c,$selected,$facts,$local)['source'];
    }

    private function localFields(string $id,array $c,array $row): array
    {
        if ($id==='C152') {
            $route=self::mapping($c,'route_ref');
            PolicyFailure::check(($c['local_contact_resolved']??false)===true && ($c['handling_confirmed']??false)===true);
            $this->snapshot($c['destination_install'],static fn(PDO $db)=>self::one($db,
                "SELECT 1 FROM routes WHERE id=? AND version=? AND status='active'",
                [$route['value'],$route['revision']],'missing_mapping'));
        }
        if ($id==='C175') {
            $plot=self::mapping($c,'plot_ref');
            $member=self::mapping($c,'garden_member');
            PolicyFailure::check(($c['collection_member']??null)===$row['member_id'],'missing_mapping',409);
            $this->snapshot($c['destination_install'],static fn(PDO $db)=>self::one($db,
                "SELECT p.id FROM plots p JOIN allocations a ON a.plot_id=p.id JOIN members m ON m.id=a.member_id
                JOIN periods t ON t.id=a.period_id WHERE p.id=? AND p.version=? AND m.id=? AND m.version=?
                AND ? BETWEEN a.start_date AND a.end_date AND ? BETWEEN t.start_date AND t.end_date
                AND p.status='active' AND a.status='active' AND t.status='active' AND m.status='active'
                AND p.is_demo=0 AND a.is_demo=0 AND m.is_demo=0 AND t.is_demo=0",
                [$plot['value'],$plot['revision'],$member['value'],$member['revision'],$row['distribution_date'],$row['distribution_date']],
                'missing_mapping'));
            return ['plot_ref'=>$plot];
        }
        if ($id==='C346') {
            $order=self::mapping($c,'standing_order');
            $product=self::mapping($c,'bakery_product');
            PolicyFailure::check(($c['one_roll_per_portion']??false)===true && ($c['bound_meal']??null)===$row['product_ref']
                && ($c['bound_box']??null)===$row['order_ref'],'missing_mapping',409);
            $this->snapshot($c['destination_install'],static fn(PDO $db)=>self::one($db,
                "SELECT s.id FROM standing_orders s JOIN products p ON p.id=s.product_id JOIN accounts a ON a.id=s.account_id
                WHERE s.id=? AND s.version=? AND p.id=? AND p.version=? AND p.unit_label='roll'
                AND s.day_of_week=((CAST(strftime('%w',?) AS INTEGER)+6)%7)+1
                AND s.status='active' AND p.status='active' AND a.status='active' AND s.is_demo=0 AND p.is_demo=0 AND a.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM exceptions x WHERE x.account_id=a.id AND x.product_id=p.id AND x.bake_date=? AND x.status='active')",
                [$order['value'],$order['revision'],$product['value'],$product['revision'],$row['due_date'],$row['due_date']],
                'missing_mapping'));
        }
        return [];
    }

    private static function reference(array $c,string $key,mixed $id): string
    {
        $binding=$c['alias_bindings'][$key]??null;
        PolicyFailure::check(is_string($id) && $id!=='' && is_array($binding)
            && ($binding['subject']??null)===$key.':'.$id && ($binding['active']??false)===true
            && is_int($binding['expires_at']??null) && $binding['expires_at']>time()
            && is_string($binding['value']??null) && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{21,127}$/D',$binding['value'])===1,
            'missing_mapping',409);
        foreach (['purpose','source_install','destination_install','source_business','source_site'] as $scope) {
            PolicyFailure::check(isset($c[$scope]) && ($binding[$scope]??null)===$c[$scope],'missing_mapping',409);
        }
        return self::alias($c,$key,$key.':'.$id);
    }
}
