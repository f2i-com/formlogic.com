<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use PDO;

/** Match existing production records for owner review only. The installed
 * FactoryReader recomputes every quantity using the underlying guest tables. */
final class ProductionInbox extends ReviewedReader
{
    public const PLANS=[
        'C133'=>['FL-091','FL-094','Completed final batch','Planned run for this SKU'],
        'C135'=>['FL-093','FL-091','Queued fabrication part','Product measured in individual pieces'],
        'C139'=>['FL-097','FL-098','Work order awaiting parts','Warehouse SKU matching an active maintenance part'],
        'C140'=>['FL-098','FL-249','Warehouse stock below minimum','Reorder item in the same unit'],
        'C141'=>['FL-099','FL-098','Confirmed carton allocation','Matching carton SKU'],
        'C291'=>['FL-239','FL-097','Latest vehicle reading','Machine with a lower kilometre reading'],
        'C359'=>['FL-097','FL-120','Open work order','Matching shutdown job and date'],
        'C299'=>['FL-247','FL-249','Completed replacement shipment','Matching restock item'],
        'C343'=>['FL-071','FL-094','Locked bakery batch','Receiving lot with exact batch and pack count'],
    ];

    public const PACKS=[
        'FL-071'=>['fl-071-bakery-wholesale-orders','settings','bakery_name','389579dd31a66887cf833ef290744637f8cb5922fddb8ae1c149aa3977ba226c'],
        'FL-247'=>['fl-247-customer-warranty-returns','settings','business_name','de4ca616f27f7d326b487f35828578cf5944c7ef0b0cac9b5a11039f4b0e4d1c'],
        'FL-093'=>['fl-093-metal-fabrication-quoting','settings','shop_name','97d7051ccef7d1936dc3665a13497ae606161951dab20301687e025aaf8363b0'],
        'FL-099'=>['fl-099-wholesale-price-lists-portal','app_settings','warehouse_name','63a6b6ea7183f75c9f989b4190fccf5e7ddba0ce744ebef330bf5556904974a0'],
    ];

    private static function source(string $id): string
    {
        return match($id) {
            'C133'=>"SELECT b.id,b.version,o.order_code||' / '||o.product_sku_snapshot||' / '||b.seq_no code,
                    o.product_sku_snapshot sku,o.finished_stock_qty quantity,o.unit_label_snapshot unit,o.version orderVersion
                FROM batches b JOIN orders o ON b.order_id=o.id WHERE b.status='completed' AND o.status='completed'
                    AND b.is_demo=0 AND o.is_demo=0 AND o.finished_stock_qty>0 AND o.total_rework_open_qty=0 AND b.rework_open_qty=0
                    AND NOT EXISTS(SELECT 1 FROM batches x WHERE x.order_id=o.id AND x.id<>b.id AND x.seq_no>=b.seq_no)",
            'C135'=>"SELECT length(j.id)||'-'||j.id||p.id id,j.id recordId,j.version,j.job_code||' / '||p.part_code code,
                    p.id line,p.version partVersion,j.ordered_qty*p.qty_per_assembly quantity,'each' unit,j.due_date day
                FROM jobs j JOIN quotes q ON q.id=j.quote_id JOIN parts p ON p.quote_id=q.id
                    JOIN price_breaks b ON b.id=j.price_break_id AND b.quote_id=q.id
                WHERE p.status='active' AND j.status='queued' AND q.status='converted_to_job' AND q.approved_at<>''
                    AND q.selected_break_id=b.id AND b.is_selected=1 AND b.quantity=j.ordered_qty AND q.selected_qty=j.ordered_qty
                    AND j.ordered_qty>0 AND p.qty_per_assembly>0 AND j.is_demo=0 AND p.is_demo=0 AND q.is_demo=0 AND b.is_demo=0",
            'C139'=>"SELECT o.id,o.version,o.order_ref||' / '||m.asset_code code,o.due_date day,m.version machineVersion
                FROM orders o JOIN machines m ON m.id=o.machine_id WHERE o.status='awaiting_parts'
                    AND o.is_demo=0 AND m.is_demo=0 AND m.status<>'archived'",
            'C140'=>"SELECT s.id,s.version,s.sku_code code,s.uom unit,SUM(b.on_hand_qty) stock,SUM(b.min_qty) minimum,
                    SUM(b.target_qty) targetStock FROM skus s JOIN balances b ON b.sku_id=s.id JOIN bins n ON n.id=b.bin_id
                WHERE s.status='active' AND n.status='active' AND s.is_demo=0 AND b.is_demo=0 AND n.is_demo=0
                GROUP BY s.id HAVING MIN(b.on_hand_qty)>=0 AND MIN(b.min_qty)>=0 AND MIN(b.target_qty-b.min_qty)>=0
                    AND SUM(b.on_hand_qty)<SUM(b.min_qty)",
            'C141'=>"SELECT l.id,o.id recordId,o.version,o.order_code||' / '||l.sku_snapshot code,l.id line,l.sku_snapshot sku,
                    l.allocated_cartons quantity,l.pack_unit_snapshot unit,l.units_per_carton_snapshot cartonSize
                FROM orders o JOIN lines l ON l.order_id=o.id WHERE o.status='confirmed' AND o.prices_frozen=1
                    AND o.confirmed_at<>'' AND o.is_demo=0 AND l.is_demo=0 AND l.allocated_cartons>0
                    AND l.backorder_cartons>=0 AND l.allocated_cartons+l.backorder_cartons=l.qty_cartons
                    AND l.units_per_carton_snapshot>0 AND l.qty_units=l.qty_cartons*l.units_per_carton_snapshot
                    AND l.pack_unit_snapshot IN ('cartons','carton')",
            'C291'=>"SELECT r.id,r.version,v.vehicle_code||' / '||r.reading_code code,r.odometer_km quantity,
                    'km' unit,r.recorded_at stamp,v.version vehicleVersion FROM readings r
                JOIN vehicles v ON v.id=r.vehicle_id JOIN settings s ON s.default_depot=v.depot_location COLLATE BINARY
                WHERE r.status='recorded' AND v.status='active' AND r.odometer_km=v.current_odometer_km
                    AND r.is_demo=0 AND r.is_internal=0 AND v.is_demo=0 AND v.is_internal=0
                    AND NOT EXISTS(SELECT 1 FROM readings n WHERE n.vehicle_id=r.vehicle_id AND n.id<>r.id
                        AND n.status='recorded' AND n.recorded_at>=r.recorded_at)",
            'C299'=>"SELECT x.id,d.version,x.inspection_code||' / '||i.sku code,i.id item,d.approved_qty quantity,i.unit_label unit,
                    i.sku,i.version itemVersion,r.version requestVersion,x.version inspectionVersion
                FROM inspections x JOIN requests r ON r.id=x.request_id AND r.order_id=x.order_id AND r.item_id=x.item_id
                JOIN decisions d ON d.inspection_id=x.id AND d.request_id=r.id AND d.item_id=x.item_id AND d.order_id=x.order_id
                JOIN items i ON i.id=x.item_id AND i.order_id=x.order_id JOIN orders o ON o.id=x.order_id
                WHERE x.status='recorded' AND x.warranty_valid=1 AND x.serial_verified=1 AND x.fault_confirmed=1
                    AND d.status='issued' AND d.remedy_type='replacement' AND d.approved_qty>0 AND d.approved_qty<=r.rma_qty
                    AND r.status='completed' AND r.review_stage='completed' AND i.unit_label='each'
                    AND i.replaced_qty>=d.approved_qty AND i.returned_qty>=d.approved_qty
                    AND d.is_demo=0 AND x.is_demo=0 AND r.is_demo=0 AND i.is_demo=0 AND o.is_demo=0
                    AND d.is_internal=0 AND x.is_internal=0 AND r.is_internal=0 AND i.is_internal=0 AND o.is_internal=0
                    AND d.approved_qty=(SELECT SUM(h.shipped_qty) FROM shipments h WHERE h.request_id=r.id AND h.order_id=o.id
                        AND h.item_id=i.id AND h.direction='outbound_replacement' AND h.status='delivered' AND h.delivered_date<>'' AND h.is_demo=0 AND h.is_internal=0)",
            'C343'=>"SELECT b.id,b.version,b.batch_ref code,b.product_id product,b.total_qty quantity,'packs' unit
                FROM batches b JOIN products p ON p.id=b.product_id WHERE b.status='baked' AND trim(b.baked_at)<>''
                    AND trim(b.locked_at)<>'' AND b.total_qty=b.standing_qty+b.exception_delta_qty
                    AND b.total_qty BETWEEN 1 AND 1000000 AND p.unit_label='pack' AND p.status='active'
                    AND b.is_demo=0 AND p.is_demo=0",
            'C359'=>"SELECT o.id,o.version,o.order_ref||' / '||m.asset_code code,m.asset_code tag,o.order_ref workOrder,
                    m.version machineVersion,o.due_date day,'job' unit FROM orders o JOIN machines m ON m.id=o.machine_id
                WHERE o.status IN ('open','awaiting_parts') AND o.due_date<>'' AND o.is_demo=0 AND m.is_demo=0 AND m.status<>'archived'",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
    }

    public static function choices(string $id,?array $from): array
    {
        if ($from===null) return [self::source($id),[]];
        return match($id) {
            'C133'=>["SELECT id,version,run_code||' / '||product_sku code,run_date day FROM runs r
                WHERE status='planned' AND is_demo=0 AND product_sku=? COLLATE BINARY
                AND NOT EXISTS(SELECT 1 FROM outputs o WHERE o.run_id=r.id)",[$from['sku']]],
            'C135'=>["SELECT id,version,sku code,unit_label unit FROM products
                WHERE status='active' AND is_demo=0 AND unit_label='each'",[]],
            'C139'=>["SELECT id,version,sku_code code,uom unit FROM skus s WHERE status='active' AND is_demo=0
                AND NOT EXISTS(SELECT 1 FROM lines l JOIN orders o ON o.id=l.order_id
                    WHERE l.sku_id=s.id AND l.is_demo=0 AND o.status NOT IN ('cancelled','dispatched'))",[]],
            'C140'=>["SELECT id,version,item_code code,base_unit unit FROM items
                WHERE status='active' AND is_demo=0 AND is_internal=0 AND base_unit=? COLLATE BINARY",[$from['unit']]],
            'C141'=>["SELECT id,version,sku_code code,uom unit FROM skus
                WHERE status='active' AND is_demo=0 AND uom=? COLLATE BINARY AND sku_code=? COLLATE BINARY",[$from['unit'],$from['sku']]],
            'C291'=>["SELECT id,version,asset_code code,current_meter_x10 meter,meter_unit unit,last_reading_date day
                FROM machines WHERE status IN ('active','in_maintenance') AND is_demo=0 AND meter_unit='km'
                    AND current_meter_x10<CAST(? AS INTEGER)*10 AND last_reading_date<=?",
                    [$from['quantity'],substr($from['stamp'],0,10)]],
            'C299'=>["SELECT i.id,i.version,i.item_code code,i.base_unit unit FROM items i
                WHERE i.item_code=? COLLATE BINARY AND i.status='active' AND i.is_demo=0 AND i.is_internal=0 AND i.base_unit='each'
                    AND NOT EXISTS (SELECT 1 FROM lines l LEFT JOIN baskets b ON b.id=l.basket_id
                        LEFT JOIN supplier_orders o ON o.order_code=l.supplier_order_code
                            AND o.basket_id=l.basket_id AND o.supplier_id=l.supplier_id
                        WHERE l.item_id=i.id AND (b.id IS NULL OR b.status='draft' OR (b.status<>'cancelled'
                            AND (o.id IS NULL OR l.is_locked<>1 OR o.status NOT IN ('received','cancelled')))))",[$from['sku']]],
            'C343'=>["SELECT id,version,lot_code code,qty_received_mu/1000 quantity,unit FROM lots
                WHERE supplier_lot_ref=? COLLATE BINARY AND status='active' AND unit='packs'
                    AND qty_received_mu=? AND is_demo=0",[$from['code'],$from['quantity']*1000]],
            'C359'=>["SELECT j.id,j.version,s.shutdown_code||' / '||j.job_code code,s.version shutdownVersion,
                    s.start_date firstDay,s.end_date lastDay FROM jobs j JOIN shutdowns s ON s.id=j.shutdown_id
                WHERE j.status IN ('planned','kitting') AND s.status IN ('planning','kitting')
                    AND j.work_order_ref=? COLLATE BINARY AND j.equipment_tag=? COLLATE BINARY AND s.start_date<=? AND s.end_date>=?
                    AND s.is_demo=0 AND j.is_demo=0",[$from['workOrder'],$from['tag'],$from['day'],$from['day']]],
            default=>throw new PolicyFailure('unknown_contract',422),
        };
    }

    public static function label(array $row): string
    {
        return match(true) {
            isset($row['meter'])=>($row['meter']/10).' km',
            isset($row['firstDay'])=>$row['firstDay'].' to '.$row['lastDay'],
            isset($row['stock'])=>$row['stock'].' '.$row['unit'].' in stock, target '.$row['targetStock'],
            isset($row['quantity'])=>$row['quantity'].' '.$row['unit'].(isset($row['day'])?' / '.$row['day']:''),
            default=>$row['day']??$row['unit'],
        };
    }

    public static function context(array $p,array $c): array
    {
        $id=$p['recipe'];
        $from=$p['map']['source'];
        $to=$p['map']['destination'];
        $c+=['reference_key'=>MiningContract::epoch(),'mapping_revision'=>$p['revision'],'target'=>$to['id'],
            'target_version'=>$to['version']];
        if ($id==='C135' || $id==='C141') $c['line']=$from['line'];
        if ($id==='C135') $c['piece_unit_confirmed']=true;
        if ($id==='C299') {
            $c['source_item']=$from['item'];
            $c['local_revisions']['product_ref']=$to['version'];
        }
        if ($id==='C343') $c['product']=$from['product'];
        if (isset($p['supplyProof'])) $c['expected_digest']=$p['supplyProof'];
        return $c;
    }

    public function project(array $p,array $c,string $op,?string &$receipt): array
    {
        $fields=$c['permitted_fields'];
        $id=$p['recipe'];
        if ($id==='C299' || $id==='C343') {
            $facts=(new OperationsReader($this->native))->read($id,$op,$c,$fields)['source'];
            $bound=(new RequestBindings())->bind($c,$facts);
            foreach ($bound['alias_bindings']??[] as $key=>$binding) $facts[$key]=$binding['value'];
            return $facts;
        }
        if ($id==='C139') {
            // There is no requisition table. Require one active part matching
            // the chosen SKU and an explicit quantity for this open order.
            $this->verifyContext($id,$op,$c,$fields);
            $qty=$p['approvedPartsQuantity']??null;
            PolicyFailure::check(is_int($qty) && $qty>=1 && $qty<=99999999,'unapproved_demand',422);
            $part=$this->snapshot($c['source_install'],static fn(PDO $db)=>self::one($db,
                "SELECT id,version FROM parts WHERE part_sku=? COLLATE BINARY AND unit_of_measure=? COLLATE BINARY
                    AND status='active' AND is_demo=0",[$p['map']['destination']['code'],$c['unit']],'missing_mapping'));
            $c['approved_demand']=['active'=>true,'installation'=>$c['source_install'],'order'=>$c['record'],
                'order_version'=>$c['version'],'part'=>$part['id'],'version'=>$part['version'],'unit'=>$c['unit'],'quantity'=>$qty];
            $c['record']=$part['id'];
            $c['version']=$part['version'];
        }
        $result=(new FactoryReader($this->native))->read($id,$op,$c,$fields);
        $receipt=$result['digest'];
        return $result['source'];
    }
}
