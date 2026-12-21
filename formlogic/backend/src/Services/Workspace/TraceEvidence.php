<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/**
 * Small, deliberately narrow previews. No native command, stock mutation or implied posting approval.
 * References come from reviewed bindings in a fresh host context, never from caller-supplied fields.
 */
final class TraceEvidence extends ReviewedReader
{
    private const PLANS = [
        'C110'=>"SELECT r.id roast_ref, l.id lot_ref, b.total_grams quantity, 'g' unit
            FROM bags b JOIN roasts r ON r.id=b.roast_id JOIN lots l ON l.id=r.lot_id
            WHERE b.id=? AND b.version=? AND b.status='packed' AND r.status IN ('packing','closed')
            AND b.is_demo=0 AND r.is_demo=0 AND l.is_demo=0 AND l.status IN ('active','depleted') AND b.quantity_packed>0 AND b.bag_weight_grams>0
            AND b.total_grams=b.quantity_packed*b.bag_weight_grams AND r.sample_cupping_grams>=0 AND r.wastage_grams>=0
            AND r.roasted_output_grams>=r.sample_cupping_grams+r.wastage_grams+
                (SELECT SUM(x.total_grams) FROM bags x WHERE x.roast_id=r.id AND x.status='packed')",

        // This guest stores tier quantities, not individual allocations. A closed, unsubstituted
        // box with exactly one content line can be reconciled against its frozen packed weight.
        'C115'=>"SELECT h.id harvest_ref, b.id box_ref, c.id product_ref,
            CASE b.size_tier WHEN 'small' THEN c.small_qty WHEN 'standard' THEN c.standard_qty WHEN 'family' THEN c.family_qty END quantity,
            c.unit_label unit
            FROM boxes b JOIN harvests h ON h.id=b.harvest_id JOIN contents c ON c.harvest_id=h.id
            WHERE b.id=? AND b.version=? AND b.fulfilment_status='collected_by_subscriber'
            AND b.collected_at<>'' AND b.donated_at='' AND b.substitution_notes='' AND h.status='closed'
            AND b.is_demo=0 AND h.is_demo=0 AND c.is_demo=0 AND c.unit_label='g' AND c.unit_grams=1
            AND c.created_at<=b.created_at AND c.updated_at<=b.created_at AND c.available_qty>=b.packed_weight_grams
            AND b.packed_weight_grams=quantity AND (SELECT COUNT(*) FROM contents x WHERE x.harvest_id=h.id)=1",

        'C144'=>"SELECT p.bin_id bin_ref, p.block_id block_ref, p.pick_date harvest_date, r.net_weight_g weight_qty, 'g' unit
            FROM receipts r JOIN picks p ON p.id=r.pick_id AND p.bin_id=r.bin_id AND p.block_id=r.block_id AND p.crew_id=r.crew_id
            JOIN bins b ON b.id=p.bin_id JOIN blocks k ON k.id=p.block_id
            WHERE r.id=? AND r.version=? AND r.status='active' AND p.status='received'
            AND r.is_demo=0 AND p.is_demo=0 AND b.is_demo=0 AND k.is_demo=0
            AND r.tare_weight_g>=0 AND r.net_weight_g=r.gross_weight_g-r.tare_weight_g AND p.pick_date<=r.received_date
            AND (SELECT COUNT(*) FROM receipts x WHERE x.pick_id=p.id AND x.status='active')=1
            AND NOT EXISTS (SELECT 1 FROM receipt_grades x LEFT JOIN grades y ON y.id=x.grade_id
                WHERE x.receipt_id=r.id AND x.status='active' AND (x.is_demo<>0 OR y.id IS NULL OR y.is_demo<>0 OR x.weight_g<=0))
            AND r.net_weight_g=(SELECT SUM(s.weight_g) FROM receipt_grades s JOIN grades g ON g.id=s.grade_id
                WHERE s.receipt_id=r.id AND s.status='active' AND s.is_demo=0 AND g.is_demo=0 AND s.weight_g>0)",

        'C147'=>"SELECT b.id batch_ref, h.id harvest_ref, b.extracted_weight_g weight_qty, 'g' unit
            FROM batches b JOIN harvests h ON h.batch_id=b.id AND h.site_id=b.primary_site_id
            WHERE b.id=? AND b.version=? AND b.status IN ('released','depleted') AND b.released_date<>''
            AND h.status='extracted' AND b.is_demo=0 AND h.is_demo=0 AND h.harvest_date<=b.extraction_date
            AND b.extracted_weight_g<=h.net_honey_weight_g AND b.jars_filled*b.jar_size_g<=b.extracted_weight_g
            AND (SELECT COUNT(*) FROM harvests x WHERE x.batch_id=b.id)=1",

        'C149'=>"SELECT t.id batch_ref, g.grade_code, t.cartons_packed carton_count, t.packed_date, 'carton' unit
            FROM cartons t JOIN collections c ON c.id=t.collection_id AND c.flock_id=t.flock_id JOIN grades g ON g.id=t.grade_id
            WHERE t.id=? AND c.version=? AND t.status='packed' AND c.status='reconciled'
            AND t.is_demo=0 AND g.is_demo=0 AND c.is_demo=0 AND g.updated_at<=t.created_at AND t.pack_size IN (6,12,18,30)
            AND t.cartons_packed=CAST(t.eggs_submitted/t.pack_size AS INTEGER)
            AND t.loose_eggs_remainder=t.eggs_submitted%t.pack_size
            AND c.total_collected_eggs>=(SELECT SUM(x.eggs_submitted) FROM cartons x WHERE x.collection_id=c.id AND x.status='packed')",

        'C150'=>"SELECT l.id load_ref, b.id block_ref, l.net_weight_kg weight_qty, 'kg' unit
            FROM loads l JOIN blocks b ON b.id=l.block_id AND b.grower_id=l.grower_id
            JOIN weights w ON w.id=l.active_weight_id AND w.load_id=l.id AND w.grower_id=l.grower_id
            WHERE l.id=? AND l.version=? AND l.status='posted' AND l.posted_at<>'' AND l.quality_grade<>'reject'
            AND w.reading_status='active' AND w.is_flagged=0 AND l.is_demo=0 AND b.is_demo=0 AND w.is_demo=0
            AND l.gross_weight_kg=w.gross_weight_kg AND l.tare_weight_kg=w.tare_weight_kg AND l.tare_weight_kg>=0
            AND l.net_weight_kg=w.net_weight_kg AND l.net_weight_kg=l.gross_weight_kg-l.tare_weight_kg
            AND (SELECT COUNT(*) FROM weights x WHERE x.load_id=l.id AND x.reading_status='active')=1",

        'C173'=>"SELECT r.id receipt_ref, r.grade_id grade_ref, r.net_kg weight_qty, 'kg' unit
            FROM receipts r JOIN grades g ON g.id=r.grade_id AND g.grade_code=r.grade_code_snapshot
            WHERE r.id=? AND r.version=? AND r.status IN ('issued','paid') AND r.statement_issued_at<>''
            AND r.is_demo=0 AND g.is_demo=0 AND r.tare_kg>=0 AND r.deduction_kg>=0
            AND r.net_kg=r.gross_kg-r.tare_kg-r.deduction_kg",

        'C369'=>"SELECT b.id bale_ref, b.closed_run_id run_ref, b.net_weight_grams weight_qty, 'g' unit
            FROM bales b JOIN runs r ON r.id=b.closed_run_id JOIN dispatches d ON d.bale_id=b.id AND d.closing_run_id=r.id
            WHERE b.id=? AND b.version=? AND b.status='closed' AND d.status='dispatched' AND r.status='reconciled'
            AND b.is_demo=0 AND r.is_demo=0 AND d.is_demo=0 AND b.line_id=d.line_id
            AND b.gross_weight_grams=d.gross_weight_grams AND b.tare_weight_grams=d.tare_weight_grams AND b.tare_weight_grams>=0
            AND b.net_weight_grams=d.net_weight_grams AND b.net_weight_grams=b.gross_weight_grams-b.tare_weight_grams
            AND (SELECT COUNT(*) FROM dispatches x WHERE x.bale_id=b.id AND x.status='dispatched')=1
            AND b.gross_weight_grams=(SELECT SUM(f.added_weight_grams) FROM bale_fills f WHERE f.bale_id=b.id AND f.status='recorded' AND f.is_demo=0)
            AND d.contributing_shifts=(SELECT COUNT(DISTINCT f.run_id) FROM bale_fills f WHERE f.bale_id=b.id AND f.status='recorded' AND f.is_demo=0)",

        'C378'=>"SELECT b.id batch_ref, b.finished_output_grams weight_qty, 'g' unit FROM batches b
            JOIN batch_events e ON e.batch_id=b.id AND e.site_id=b.site_id
            WHERE b.id=? AND b.version=? AND b.stage IN ('ready','depleted') AND b.ready_date<>''
            AND b.is_demo=0 AND e.is_demo=0 AND e.event_type='harvested' AND b.ready_date=e.event_date
            AND e.delta_grams=b.finished_output_grams AND b.finished_output_grams<=
                (SELECT COALESCE(SUM(a.weight_grams),0) FROM allocations a WHERE a.to_batch_id=b.id AND a.is_voided=0 AND a.is_demo=0)-
                (SELECT COALESCE(SUM(a.weight_grams),0) FROM allocations a WHERE a.from_batch_id=b.id AND a.allocation_type='batch_transfer' AND a.is_voided=0 AND a.is_demo=0)",

        'C114'=>"SELECT m.id market_ref, l.product_id product_ref, l.loaded_qty quantity, l.unit_snapshot unit
            FROM loads l JOIN markets m ON m.id=l.market_id JOIN products p ON p.id=l.product_id
            WHERE l.id=? AND l.version=? AND m.status='planned' AND p.status='active'
            AND l.is_demo=0 AND m.is_demo=0 AND p.is_demo=0 AND l.sku_snapshot=p.sku AND l.unit_snapshot=p.unit
            AND l.returned_to_store_qty=0 AND l.wasted_qty=0 AND l.donated_or_sampled_qty=0
            AND (SELECT COUNT(*) FROM loads x WHERE x.market_id=m.id AND x.product_id=p.id)=1",

        'C324'=>"SELECT m.container_id container_ref, m.net_delta quantity, m.unit_label unit
            FROM movements m JOIN dockets d ON d.id=m.docket_id AND d.account_id=m.account_id
            JOIN containers c ON c.id=m.container_id AND c.unit_label=m.unit_label
            WHERE m.id=? AND d.version=? AND d.docket_type='exchange' AND d.status='reconciled' AND d.reconciled_at<>''
            AND m.is_demo=0 AND d.is_demo=0 AND c.is_demo=0 AND m.is_reversal=0 AND m.returned_good_qty>=0
            AND m.returned_unusable_qty=0 AND m.written_off_qty=0 AND m.depot_unusable_delta=0
            AND m.net_delta=m.issued_qty-m.returned_good_qty AND m.depot_good_delta=-m.net_delta
            AND NOT EXISTS (SELECT 1 FROM dockets x WHERE x.reversed_docket_id=d.id)
            AND NOT EXISTS (SELECT 1 FROM disputes x WHERE x.docket_id=d.id AND x.status IN ('open','under_review'))",

        'C364'=>"SELECT b.id bin_ref, b.current_block_id block_ref, 1 quantity, 'bin' unit
            FROM bins b JOIN picks p ON p.bin_id=b.id AND p.block_id=b.current_block_id AND p.crew_id=b.current_crew_id
            JOIN blocks k ON k.id=p.block_id WHERE b.id=? AND b.version=? AND b.status='allocated' AND p.status='picked'
            AND b.is_demo=0 AND p.is_demo=0 AND k.is_demo=0 AND k.status='active'
            AND (SELECT COUNT(*) FROM picks x WHERE x.bin_id=b.id AND x.status IN ('picked','allocated'))=1
            AND NOT EXISTS (SELECT 1 FROM receipts x WHERE x.pick_id=p.id AND x.status='active')",
    ];

    /** Return source projection only. C324's receiver-local bin never leaves its installation. */
    public function read(string $id,string $op,array $context,array $selected): array
    {
        $route=$this->verifyContext($id,$op,$context,$selected);
        PolicyFailure::check($id!=='C075','van_route_unavailable',409);
        PolicyFailure::check(isset(self::PLANS[$id]),'trace_unavailable',409);
        $row=$this->snapshot($context['source_install'],static fn(PDO $db)=>self::one(
            $db,self::PLANS[$id],[$context['record'],$context['version']]
        ));
        $unit=$row['unit'];
        PolicyFailure::check($unit===$context['unit'] && is_string($unit)
            && preg_match('/^[a-zA-Z][a-zA-Z0-9]{0,23}$/D',$unit)===1,'unit_mismatch',409);
        $bindings=$local=$source=[];
        foreach ($selected as $key) {
            if ($id==='C324' && $key==='bin_ref') {
                $bin=self::mapping($context,$key);
                $this->snapshot($context['destination_install'],static fn(PDO $db)=>self::one($db,
                    "SELECT id FROM bins WHERE id=? AND version=? AND status='active' AND is_demo=0",
                    [$bin['value'],$bin['revision']],'missing_mapping'));
                $bindings[$key]=['class'=>'site','origin'=>'local'];
                $local[$key]=$bin;
                continue;
            }
            $value=$row[$key]??null;
            if (str_ends_with($key,'_ref')) {
                $value=self::reference($context,$key,$value);
                $binding=['class'=>'document'];
            } elseif (in_array($key,['quantity','weight_qty'],true)) {
                PolicyFailure::check(is_int($value) && $value>0,'invalid_quantity',409);
                $value=(string)$value;
                $binding=['class'=>'quantity','scale'=>0,'unit'=>$unit];
            } else {
                $binding=match($key) {
                    'unit'=>['class'=>'unit','values'=>[$unit]],
                    'grade_code'=>['class'=>'status','values'=>$context['approved_codes'][$key]??[]],
                    'carton_count'=>['class'=>'count','min'=>1,'max'=>83333],
                    'packed_date','harvest_date'=>['class'=>'date'],
                    default=>throw new PolicyFailure('invalid_contract',422),
                };
            }
            $bindings[$key]=['origin'=>'source']+$binding;
            $source[$key]=$value;
        }
        $contract=FieldContract::fromDesign($route,RouteCatalogue::types(),$bindings,$selected);
        return RoutePolicy::project($contract,$op,$context,$selected,$source,$local)['source'];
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
