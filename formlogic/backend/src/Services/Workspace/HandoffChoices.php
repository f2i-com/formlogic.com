<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use PDO;

/** Picker rows contain record codes. Only the exact owner-selected subject can enter a signed review. */
final class HandoffChoices
{
    private static function query(string $id,bool $source): string
    {
        $dest=HandoffInbox::PLANS[$id][1];
        if ($dest==='FL-033') return CourierHandoff::query($id,$source);
        if (!$source) {
            if ($dest==='FL-237') {
                return "SELECT id,version,host_code code FROM hosts WHERE status='active' AND is_demo=0 AND is_internal=0";
            }
            return "SELECT id,version,slot_code||' / '||slot_date||' '||start_time||'-'||end_time code,
                slot_date day,start_time start,end_time finish FROM slots s WHERE status='open' AND is_internal=0 AND is_demo=0
                AND max_orders>(SELECT COUNT(*) FROM orders o WHERE o.slot_id=s.id AND o.status NOT IN ('cancelled','archived'))";
        }
        return match ($id) {
            'C064'=>"SELECT id,version,visit_code code,booking_id booking_ref,visit_date day,time_window span
                FROM access_visits WHERE status='scheduled' AND is_demo=0",
            'C081'=>"SELECT id,version,lot_number code,id lot_ref FROM lots l WHERE status='sold' AND is_demo=0
                AND collection_authority_ref<>'' AND outstanding_cents=0 AND NOT EXISTS (SELECT 1 FROM passes p WHERE p.lot_id=l.id)",
            'C094'=>"SELECT r.id,r.version,r.booking_code code,r.id booking_ref,r.bay_id bay_ref,r.booking_date day,
                r.start_time start,r.end_time finish FROM reservations r JOIN bays b ON b.id=r.bay_id
                WHERE r.status='confirmed' AND b.status='active' AND b.bay_type='visitor' AND r.is_demo=0 AND b.is_demo=0",
            'C249'=>"SELECT id,version,slot_code code,id slot_ref,contractor_id contractor_ref,access_date day,
                start_time start,end_time finish FROM access_slots WHERE status='approved' AND is_demo=0",
            'C323'=>"SELECT id,version,booking_ref code,id booking_ref,carrier_id carrier_ref,booking_date day,
                start_time start,end_time finish FROM bookings WHERE status='confirmed' AND delay_minutes=0 AND is_demo=0",
            'C417'=>"SELECT a.id,a.version,a.allocation_code code,a.id allocation_ref,e.bump_in_date day,a.bump_in_slot span
                FROM allocations a JOIN events e ON e.id=a.event_id WHERE a.status='active' AND e.status='allocated'
                AND a.compliance_verified=1 AND a.service_gap_count=0 AND a.is_demo=0 AND e.is_demo=0",
            'C425'=>"SELECT a.id,a.version,g.guest_code||' / '||e.episode_code code,g.id guest_token,g.version guestVersion,
                e.record_date day,e.version episodeVersion FROM guests g JOIN appearances a ON a.guest_id=g.id
                JOIN episodes e ON e.id=a.episode_id WHERE g.status='active' AND a.status='active'
                AND a.permission_status='release_signed' AND a.permission_signed_date<>'' AND a.recording_confirmed=1
                AND e.status='active' AND e.stage='pre_production' AND g.is_demo=0 AND a.is_demo=0 AND e.is_demo=0",
            'C016'=>"SELECT CAST(id AS TEXT) id,version,hold_code code,CAST(id AS TEXT) hold_ref,
                CAST(box_id AS TEXT) box_ref,ready_on earliest,expires_on latest FROM holds
                WHERE status='ready' AND ready_on<>'' AND expires_on<>'' AND is_demo=0",
            'C128'=>"SELECT r.id,r.version,p.packet_number code,p.id packet_ref,p.version packetVersion,p.qc_signed_at ready
                FROM repairs r JOIN packets p ON p.id=r.packet_id WHERE r.status='completed' AND p.status='ready_for_collection'
                AND p.custody_location='ready_counter' AND p.qc_signed_at<>'' AND p.qc_signed_by<>'' AND r.is_demo=0 AND p.is_demo=0",
            'C198'=>"SELECT s.id,s.version,s.shipment_number code,s.id shipment_ref,s.order_id order_ref,p.collection_slot_date day,
                p.version pairVersion FROM shipments s JOIN order_pairs p ON p.id=s.pair_id AND p.order_id=s.order_id
                WHERE s.direction='from_lab' AND s.status='received' AND p.status='ready_for_collection' AND s.is_demo=0 AND p.is_demo=0",
            'C219'=>"SELECT o.id,o.version,o.order_code code,o.id order_ref,o.pickup_date day,c.version collectionVersion
                FROM orders o JOIN collections c ON c.order_id=o.id AND c.family_id=o.family_id AND c.scheduled_date=o.pickup_date
                WHERE o.status='packed' AND c.status='ready_for_pickup' AND o.is_demo=0 AND c.is_demo=0",
            'C395'=>"SELECT id,version,order_number code,id order_ref,active_revision_id specification
                FROM orders WHERE status='ready_for_collection' AND delivery_comparison_status='matches_spec' AND is_demo=0",
            'C408'=>"SELECT e.id,e.version,e.entry_code code,b.id bib_ref,e.id order_ref,t.event_date latest
                FROM entries e JOIN events t ON t.id=e.event_id JOIN bibs b ON b.entry_id=e.id AND b.event_id=t.id
                WHERE e.status='registered' AND e.payment_status='paid' AND b.status='assigned' AND t.status='open'
                AND e.is_demo=0 AND b.is_demo=0 AND t.is_demo=0",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
    }

    private static function source(string $id,array $r): array
    {
        $binding=hash_hmac('sha256',MiningContract::canonical([$id,$r]),MiningContract::epoch());
        return ['id'=>$r['id'],'version'=>$r['version'],'code'=>$r['code'],'binding'=>$binding]
            +array_intersect_key($r,array_flip(['day','earliest','latest','deadline']));
    }

    public static function rows(PDO $db,string $id,bool $source,string $key,bool $exact=false,?array $from=null): array
    {
        PolicyFailure::check(HandoffInbox::supports($id) && ($source || $from!==null),'missing_mapping',409);
        $sql=self::query($id,$source);
        $where=[];
        $args=[];
        if (!$source && HandoffInbox::PLANS[$id][1]!=='FL-237') {
            foreach (['day'=>'=','earliest'=>'>=','latest'=>'<=','deadline'=>'<='] as $field=>$op) {
                if (isset($from[$field])) {
                    $where[]='day'.$op.'?';
                    $args[]=$from[$field];
                }
            }
        }
        $where[]='id'.($exact?'=? LIMIT 2':'>? ORDER BY id LIMIT 51');
        $q=$db->prepare("SELECT * FROM ($sql) p WHERE ".implode(' AND ',$where));
        $q->execute([...$args,$key]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if ($exact) {
            PolicyFailure::check(count($rows)===1 && $rows[0]['id']===$key,'mapping_changed',409);
            return $source?self::source($id,$rows[0]):$rows[0];
        }
        return array_map(static fn(array $r)=>['id'=>$r['id'],'version'=>$r['version'],'code'=>$r['code'],
            'label'=>$source?($r['day']??'Verify local release'):'Confirm local contact'],$rows);
    }

    public static function resolve(PDO $db,string $id,array $from): array
    {
        $q=$db->prepare('SELECT * FROM ('.self::query($id,true).') p WHERE id=? LIMIT 2');
        $q->execute([$from['id']]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        PolicyFailure::check(count($rows)===1 && self::source($id,$rows[0])===$from,'mapping_changed',409);
        return $rows[0];
    }
}
