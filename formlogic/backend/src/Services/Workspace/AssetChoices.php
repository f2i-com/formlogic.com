<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use PDO;

/** Show only codes; record the exact dependency revisions without storing personal fields in a grant. */
final class AssetChoices
{
    private static function source(string $id): string
    {
        if (AssetInbox::PLANS[$id][1]==='FL-243') return RegisterReview::source($id);
        return match ($id) {
            'C109'=>"SELECT id,version,order_number code,id order_ref,pickup_date day,pickup_time pickup,approved_revision_id rev
                FROM orders WHERE status='ready' AND fulfilment_type='pickup' AND bench_card_signed_by<>'' AND is_demo=0",
            'C113'=>"SELECT p.id,p.version,p.pack_code code,p.id pack_ref,p.order_id order_ref,o.version orderVersion,
                o.collection_date day,p.use_by_date latest FROM packs p JOIN orders o ON o.id=p.order_id
                WHERE p.status='packed' AND o.status='ready_for_collection' AND p.is_demo=0 AND o.is_demo=0",
            'C116'=>"SELECT b.id,b.version,b.box_code code,b.id box_ref,h.pickup_date day,h.version harvestVersion
                FROM boxes b JOIN harvests h ON h.id=b.harvest_id WHERE b.fulfilment_status='ready' AND h.status='open'
                AND b.collected_at='' AND b.donated_at='' AND b.is_demo=0 AND h.is_demo=0",
            'C122'=>"SELECT t.id,t.version,g.garment_code code,g.id garment_ref,g.ticket_id order_ref,g.version garmentVersion
                FROM tasks t JOIN garments g ON g.id=t.garment_id AND g.ticket_id=t.ticket_id
                WHERE t.status='done' AND t.completed_at<>'' AND g.status='ready' AND g.pickup_id IS NULL AND t.is_demo=0 AND g.is_demo=0",
            'C123'=>"SELECT g.id,g.version,r.rail_code||' / '||o.order_code code,g.order_id order_ref,r.id rail_ref,r.version railVersion
                FROM garments g JOIN rails r ON r.id=g.rail_id JOIN orders o ON o.id=g.order_id
                WHERE r.status='active' AND g.stage='ready' AND g.location_type='rail' AND g.bagged_at<>'' AND g.contractor_bag_id=''
                AND r.is_demo=0 AND o.is_demo=0 AND g.is_demo=0",
            'C353'=>"SELECT id,version,hold_code code,request_id order_ref,title_id title_ref,allocated_date earliest,expires_date latest
                FROM holds WHERE status='active' AND qty_held>0 AND is_demo=0",
            'C130'=>"SELECT id,version,line_code||' / '||material_code code,cut_width_mm*quantity length
                FROM cut_lines WHERE component_type='moulding_rail' AND cut_status='pending' AND quantity=2 AND is_demo=0",
            'C152'=>"SELECT id,version,dispatch_code code FROM dispatches WHERE status='dispatched' AND net_weight_grams>0 AND is_demo=0",
            'C181'=>"SELECT id,version,placement_code code FROM placements WHERE status='allocated' AND is_demo=0",
            'C234'=>"SELECT s.id||'/'||r.id id,r.version,s.item_code||' / '||a.appointment_code||' / '||r.requested_qty||' '||s.unit||' / '||a.pickup_date code,
                s.id supply,s.version supplyVersion,r.id request,r.version requestVersion,s.unit,r.requested_qty qty,a.pickup_date need
                FROM supplies s JOIN unfilled_requests r ON r.category=s.category AND r.unit=s.unit
                JOIN appointments a ON a.id=r.appointment_id WHERE s.status='active' AND r.status='open' AND a.status='scheduled'
                AND s.is_demo=0 AND r.is_demo=0 AND a.is_demo=0 AND r.requested_qty>s.on_hand_qty-s.reserved_qty",
            'C296'=>"SELECT h.id,h.version,h.handover_code||' / '||o.order_code code,o.order_code orderCode,o.version orderVersion
                FROM handovers h JOIN orders o ON o.id=h.order_id WHERE h.status='recorded' AND o.status='collected'
                AND h.is_demo=0 AND h.is_internal=0 AND o.is_demo=0 AND o.is_internal=0",
            'C373'=>"SELECT id,version,wo_code code,wo_code wo,planned_date due FROM work_orders
                WHERE status='scheduled' AND is_demo=0 AND COALESCE(completed_date,'')=''",
            'C381'=>"SELECT r.id,i.version,r.repair_code code FROM repairs r JOIN items i ON i.id=r.item_id
                WHERE r.status='recorded' AND r.outcome='further_work' AND r.post_repair_test_result='failed'
                AND r.is_demo=0 AND i.is_demo=0",
            'C404'=>"SELECT id,version,exception_code code FROM exceptions
                WHERE status='open' AND issue_type='damaged_required' AND resolved_qty=0 AND is_demo=0",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
    }

    private static function target(string $id,array $from): array
    {
        $destination=AssetInbox::PLANS[$id][1];
        if ($destination==='FL-243') return RegisterReview::target($id,$from);
        if ($destination==='FL-244' && $id!=='C123') {
            $sql="SELECT id,version,slot_code||' / '||slot_date||' '||start_time||'-'||end_time code FROM slots s
                WHERE status='open' AND is_demo=0 AND is_internal=0 AND max_orders>(SELECT COUNT(*) FROM orders o
                    WHERE o.slot_id=s.id AND o.status NOT IN ('cancelled','archived'))";
            $args=[];
            foreach (['day'=>'=','earliest'=>'>=','latest'=>'<='] as $name=>$op) {
                if (isset($from[$name])) {
                    $sql.=' AND slot_date'.$op.'?';
                    $args[]=$from[$name];
                }
            }
            if ($id==='C109') {
                $sql.=' AND start_time<=? AND end_time>?';
                array_push($args,$from['pickup'],$from['pickup']);
            }
            return [$sql,$args];
        }
        return match($id) {
            'C123'=>["SELECT id,version,shelf_code code FROM shelves
                WHERE status='active' AND is_demo=0 AND is_internal=0 AND occupied_bags<capacity_bags",[]],
            'C130'=>["SELECT id,version,order_code code FROM orders WHERE status='planned' AND unit_label_snapshot='mm' AND is_demo=0",[]],
            'C152'=>["SELECT CAST(id AS TEXT) id,version,route_code code FROM routes WHERE status='active'",[]],
            'C181'=>["SELECT id,version,partner_code code FROM partners WHERE status='active' AND is_demo=0",[]],
            'C234'=>["SELECT r.id,r.version,r.request_code code,p.version partnerVersion FROM requests r JOIN partners p ON p.id=r.partner_id
                WHERE r.status='open' AND p.status='active' AND r.is_demo=0 AND p.is_demo=0 AND r.unit_label=?
                AND r.qty_requested-r.qty_allocated=CAST(? AS INTEGER) AND r.needed_by_date=?",
                [$from['unit'],$from['qty'],$from['need']]],
            'C296'=>["SELECT id,version,order_code code FROM orders
                WHERE status='fulfilled' AND order_code=? AND is_demo=0 AND is_internal=0",[$from['orderCode']]],
            'C373'=>["SELECT j.id,j.version,j.job_code code,s.version shutdownVersion FROM jobs j JOIN shutdowns s ON s.id=j.shutdown_id
                WHERE j.status IN ('planned','kitting') AND s.status IN ('planning','kitting') AND j.work_order_ref=?
                AND ? BETWEEN j.planned_start_date AND j.planned_end_date AND j.is_demo=0 AND s.is_demo=0",[$from['wo'],$from['due']]],
            'C381','C404'=>["SELECT id,version,asset_code code FROM machines WHERE status='in_maintenance' AND is_demo=0",[]],
            default=>throw new PolicyFailure('unknown_contract',422),
        };
    }

    private static function selection(string $id,array $r): array
    {
        $binding=hash_hmac('sha256',MiningContract::canonical([$id,$r]),MiningContract::epoch());
        $code=$r['code'].(in_array($id,['C234','C123','C122'],true)?' / '.substr($binding,0,8):'');
        return ['id'=>$r['id'],'version'=>$r['version'],'code'=>$code,'binding'=>$binding]
            +array_intersect_key($r,array_flip(['assetTag','rack','day','earliest','latest','pickup','unit','need','qty','orderCode','wo','due']));
    }

    public static function rows(PDO $db,string $id,bool $source,string $key,bool $exact=false,?array $from=null): array
    {
        PolicyFailure::check(AssetInbox::supports($id) && ($source || $from!==null),'missing_mapping',409);
        [$sql,$args]=$source?[self::source($id),[]]:self::target($id,$from);
        $q=$db->prepare("SELECT * FROM ($sql) p WHERE id".($exact?'=? LIMIT 2':'>? ORDER BY id LIMIT 51'));
        $q->execute([...$args,$key]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if ($exact) {
            PolicyFailure::check(count($rows)===1 && $rows[0]['id']===$key,'mapping_changed',409);
            return $source?self::selection($id,$rows[0]):$rows[0];
        }
        return array_map(static function(array $r) use ($id,$source) {
            if ($source) $r=self::selection($id,$r);
            return ['id'=>$r['id'],'version'=>$r['version'],'code'=>$r['code'],'label'=>$source?'Verify source':'Confirm mapping'];
        },$rows);
    }

    public static function resolve(PDO $db,string $id,array $from): array
    {
        $q=$db->prepare('SELECT * FROM ('.self::source($id).') p WHERE id=? LIMIT 2');
        $q->execute([$from['id']]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        PolicyFailure::check(count($rows)===1 && self::selection($id,$rows[0])===$from,'mapping_changed',409);
        return $rows[0];
    }
}
