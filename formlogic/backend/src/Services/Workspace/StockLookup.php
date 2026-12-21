<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/** Source balances stay distinct from the receiving warehouse ledger. */
trait StockLookup
{
    private static function warehouse(PDO $db,string $target): array
    {
        return self::one($db,"SELECT b.version,k.id sku,k.uom,k.version local_version FROM balances b
            JOIN bins n ON n.id=b.bin_id JOIN skus k ON k.id=b.sku_id
            WHERE b.id=? AND n.status='active' AND k.status='active' AND k.is_demo=0 AND n.is_demo=0 AND b.is_demo=0",[$target]);
    }

    private static function stock(PDO $db,string $id,array $b,string $date): array
    {
        $ref=$b['record'];
        if ($id==='C345') {
            // One reviewed pack row. Never sum different grind types, roasts or bag sizes.
            $bag=self::one($db,"SELECT l.version,r.blend_id,r.id roast,r.version roast_version,p.id pack,p.quantity_packed,
                p.bag_weight_grams,p.version pack_version,r.roasted_output_grams-r.sample_cupping_grams-r.wastage_grams usable
                FROM lots l JOIN roasts r ON r.lot_id=l.id JOIN blends m ON m.id=r.blend_id JOIN bags p ON p.roast_id=r.id
                WHERE l.id=? AND p.id=? AND l.status IN ('active','depleted') AND r.status IN ('packing','closed')
                AND m.status='active' AND p.status='packed' AND p.pack_date<=? AND (p.best_before_date='' OR p.best_before_date>=?)
                AND r.sample_cupping_grams>=0 AND r.wastage_grams>=0 AND p.bag_weight_grams>0 AND p.quantity_packed>0
                AND l.is_demo=0 AND m.is_demo=0 AND r.is_demo=0 AND p.is_demo=0",[$ref,$b['related']??null,$date,$date]);
            PolicyFailure::check($bag['pack_version']===($b['related_version']??null)
                && $bag['roast_version']===($b['roast_version']??null),'stale_record',409);
            $total=self::one($db,"SELECT SUM(total_grams) packed,COUNT(CASE WHEN total_grams<>bag_weight_grams*quantity_packed
                OR bag_weight_grams<=0 OR quantity_packed<=0 OR is_demo<>0 THEN 1 END) invalid
                FROM bags WHERE roast_id=? AND status='packed'",[$bag['roast']]);
            PolicyFailure::check($total['invalid']===0 && is_int($total['packed']) && $total['packed']<=$bag['usable'],
                'roast_overallocated',409);
            $used=self::one($db,"SELECT coalesce(SUM(quantity_bags),0) allocated,COUNT(CASE WHEN bag_weight_grams<>?
                OR total_grams<>bag_weight_grams*quantity_bags OR roast_id<>? OR quantity_bags<=0 OR is_demo<>0 THEN 1 END) invalid
                FROM allocations WHERE bag_id=? AND status IN ('reserved','dispatched')",
                [$bag['bag_weight_grams'],$bag['roast'],$bag['pack']]);
            $grams=($bag['quantity_packed']-$used['allocated'])*$bag['bag_weight_grams'];
            PolicyFailure::check($used['invalid']===0 && is_int($grams) && $grams>=0,'roast_overallocated',409);
            return ['version'=>$bag['version'],'refs'=>['lot_ref'=>$ref,'product_ref'=>$bag['blend_id']],
                'values'=>['weight_qty'=>(string)$grams],'unit'=>'g'];
        }
        if ($id==='C358') {
            $lot=self::one($db,"SELECT l.version,l.unit,l.qty_received_mu-l.qty_consumed_mu available
                FROM lots l WHERE l.id=? AND l.status='active' AND l.is_demo=0 AND l.received_date<=?
                AND (coalesce(l.expiry_date,'')='' OR l.expiry_date>=?) AND l.qty_consumed_mu BETWEEN 0 AND l.qty_received_mu
                AND l.qty_consumed_mu=(SELECT coalesce(SUM(i.qty_used_mu),0) FROM inputs i WHERE i.lot_id=l.id)
                AND NOT EXISTS (SELECT 1 FROM inputs i WHERE i.lot_id=l.id AND (i.qty_used_mu<=0 OR i.unit<>l.unit COLLATE BINARY
                    OR i.is_demo<>0 OR i.source_output_id IS NOT NULL))",[$ref,$date,$date]);
            $mu=$lot['available'];
            PolicyFailure::check(is_int($mu),'invalid_field',422);
            return ['version'=>$lot['version'],'refs'=>['lot_ref'=>$ref],
                'values'=>['quantity'=>sprintf('%d.%03d',intdiv($mu,1000),$mu%1000)],'unit'=>$lot['unit']];
        }
        $batch=self::one($db,"SELECT b.version,b.variety_id,b.available_qty FROM batches b
            JOIN varieties v ON v.id=b.variety_id WHERE b.id=? AND b.stage='saleable' AND v.status='active'
            AND b.is_demo=0 AND v.is_demo=0 AND b.available_qty>=0 AND b.initial_qty>=0 AND b.lost_qty>=0
            AND b.dispatched_qty>=0 AND b.potted_out_qty>=0
            AND b.available_qty=b.initial_qty-b.lost_qty-b.dispatched_qty-b.potted_out_qty
            AND b.available_qty=b.initial_qty+(SELECT coalesce(SUM(c.quantity_delta),0) FROM counts c
                 WHERE c.batch_id=b.id AND c.status='recorded' AND c.is_demo=0)
            AND NOT EXISTS (SELECT 1 FROM counts c WHERE c.batch_id=b.id AND c.status='recorded'
                AND (c.available_after<>c.available_before+c.quantity_delta OR c.available_after<0 OR c.is_demo<>0))
            AND b.dispatched_qty=(SELECT coalesce(SUM(d.quantity),0) FROM dispatches d WHERE d.batch_id=b.id
                AND d.status='dispatched' AND d.is_demo=0)",[$ref]);
        PolicyFailure::check(is_int($batch['available_qty']),'invalid_field',422);
        return ['version'=>$batch['version'],'refs'=>['batch_ref'=>$ref,'variety_ref'=>$batch['variety_id']],
            'values'=>['quantity'=>(string)$batch['available_qty']],'unit'=>'each'];
    }
}
