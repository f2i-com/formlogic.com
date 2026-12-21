<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/**
 * FL-244 handoff cards for local approval. No contacts, quantities, prices,
 * receipts or customer references cross the boundary. A destination slot
 * proposes a counter time. It is never proof of collection or authority.
 */
final class CollectionReader extends ReviewedReader
{
    private const EXCLUDED=[
        'C109'=>['box_count'],'C116'=>['quantity','unit'],'C219'=>['bag_count'],
    ];

    public function read(string $id,string $op,array $c,array $selected): array
    {
        $entry=$this->verifyContext($id,$op,$c,$selected,self::EXCLUDED[$id]??[]);
        PolicyFailure::check($entry['destination']==='FL-244' && in_array('handoff',$entry['policies'],true),'unknown_contract',422);
        PolicyFailure::check(($c['mapped_record']??null)===$c['record'] && ($c['duplicates_checked']??null)===true
            && ($c['local_contact_resolved']??null)===true,'missing_mapping',409);
        $r=$this->snapshot($c['source_install'],static fn(PDO $db)=>self::source($db,$id,$c));
        $private=in_array('private',$entry['policies'],true);
        $bindings=$facts=$local=[];
        foreach ($selected as $key) {
            if (str_ends_with($key,'_at') || $key==='slot_ref') continue;
            $bindings[$key]=['class'=>'consignment','origin'=>'source']+($private?['as_alias'=>true]:[]);
            $token=self::alias($c,$key,$r[$key]);
            $binding=$c['alias_bindings'][$key];
            PolicyFailure::check(($binding['active']??false)===true && preg_match('/^[a-f0-9]{40}$/D',$token)===1
                && is_int($binding['expires_at']??null) && $binding['expires_at']>time()
                && !in_array($token,$facts,true),'alias_required',409);
            foreach (['source_install','destination_install','purpose','source_business','source_site'] as $scope) {
                PolicyFailure::check(is_string($c[$scope]??null) && $c[$scope]!=='' && ($binding[$scope]??null)===$c[$scope],
                    'alias_required',409);
            }
            $facts[$key]=$token;
        }
        $key=$id==='C123'?'shelf':'slot';
        $m=self::mapping($c,$key);
        $target=$this->snapshot($c['destination_install'],static function(PDO $db) use ($facts,$key,$m) {
            // Include closed, partially collected and archived receipts in the
            // duplicate check. Never try to revive a previously used token.
            foreach ($facts as $token) {
                $q=$db->prepare('SELECT 1 FROM orders WHERE external_order_ref=? COLLATE NOCASE');
                $q->execute([$token]);
                PolicyFailure::check(!$q->fetchColumn(),'already_staged',409);
            }
            return self::one($db,$key==='shelf'
                ? "SELECT 1 FROM shelves WHERE id=? AND version=? AND status='active' AND occupied_bags<capacity_bags
                    AND is_internal=0 AND is_demo=0"
                : "SELECT s.slot_date,s.start_time,s.end_time FROM slots s
                    WHERE s.id=? AND s.version=? AND s.status='open' AND s.is_internal=0 AND s.is_demo=0
                      AND s.max_orders>(SELECT COUNT(*) FROM orders o WHERE o.slot_id=s.id AND o.status NOT IN ('cancelled','archived'))",
                [$m['value'],$m['revision']],'counter_unavailable');
        });
        if ($key==='slot') {
            $start=self::clock($target['slot_date'],$target['start_time'],$c);
            $end=self::clock($target['slot_date'],$target['end_time'],$c);
            PolicyFailure::check($end>$start && $start->getTimestamp()>time()
                && (!isset($r['day']) || $r['day']===$target['slot_date'])
                && (!isset($r['earliest']) || $r['earliest']<=$target['slot_date'])
                && (!isset($r['latest']) || $target['slot_date']<=$r['latest']),'counter_unavailable',409);
        }
        foreach ($selected as $field) {
            if (isset($facts[$field])) continue;
            if ($field==='slot_ref') {
                $bindings[$field]=['class'=>'route','origin'=>'local'];
                $local[$field]=$m;
            } elseif ($field==='pickup_at') {
                $when=self::clock($r['day'],$r['pickup_time'],$c);
                PolicyFailure::check(isset($start,$end) && $when>=$start && $when<$end,'counter_unavailable',409);
                $bindings[$field]=['class'=>'instant','origin'=>'source'];
                $facts[$field]=self::instant($when);
            } elseif ($field==='ready_at' && isset($r['ready'])) {
                PolicyFailure::check(is_string($r['ready']) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:Z|\+00:00)$/D',$r['ready'])
                    && strtotime($r['ready'])<=time(),'invalid_instant',409);
                $bindings[$field]=['class'=>'instant','origin'=>'source'];
                $facts[$field]=['value'=>$r['ready'],'zone'=>'UTC'];
            } else {
                // Several older guests store only a date. Use the destination's
                // selected future window locally. Do not invent a source time.
                if (!isset($start) || !in_array($field,['ready_at','release_at'],true)) throw new PolicyFailure('counter_unavailable',409);
                $bindings[$field]=['class'=>'instant','origin'=>'local'];
                $local[$field]=['value'=>self::instant($start),'authority'=>$m['authority'],'revision'=>$m['revision']];
            }
        }
        $route=FieldContract::fromDesign($entry,RouteCatalogue::types(),$bindings,$selected);
        return RoutePolicy::project($route,$op,$c,$selected,$facts,$local)['source'];
    }

    private static function source(PDO $db,string $id,array $c): array
    {
        $args=[$c['record'],$c['version']];
        if ($id==='C123') {
            PolicyFailure::check(is_string($c['garment']??null) && is_int($c['garment_version']??null),'missing_mapping',409);
            $args[]=$c['garment'];
            $args[]=$c['garment_version'];
        }
        $sql=match ($id) {
            'C016'=>"SELECT CAST(h.id AS TEXT) AS hold_ref,CAST(h.box_id AS TEXT) AS box_ref,h.ready_on AS earliest,h.expires_on AS latest
                FROM holds h JOIN boxes b ON b.id=h.box_id JOIN households f ON f.id=h.household_id
                WHERE h.id=? AND h.version=? AND h.status='ready' AND h.ready_on<>'' AND h.expires_on<>''
                  AND b.status='available' AND f.status='active' AND h.is_demo=0 AND b.is_demo=0 AND f.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM pieces p WHERE p.box_id=b.id AND p.missing_qty>0)
                  AND NOT EXISTS (SELECT 1 FROM piece_incidents i WHERE i.box_id=b.id AND i.missing_qty>i.resolved_qty)",
            'C109'=>"SELECT o.id AS order_ref,o.pickup_date AS day,o.pickup_time FROM orders o
                JOIN designs d ON d.id=o.active_design_id AND d.order_id=o.id
                JOIN revisions r ON r.id=o.approved_revision_id AND r.order_id=o.id AND r.design_id=d.id
                JOIN approvals a ON a.order_id=o.id AND a.revision_id=r.id AND a.design_id=d.id
                WHERE o.id=? AND o.version=? AND o.fulfilment_type='pickup' AND o.status='ready' AND o.bench_card_signed_by<>''
                  AND d.latest_revision_id=r.id AND r.status='approved' AND r.revision_number=o.approved_revision_number
                  AND a.is_active=1 AND a.decision='approved' AND a.revision_number=r.revision_number
                  AND o.is_demo=0 AND d.is_demo=0 AND r.is_demo=0 AND a.is_demo=0",
            'C113'=>"SELECT p.order_id AS order_ref,p.id AS pack_ref,o.ready_at AS ready,o.collection_date AS day,p.use_by_date AS latest
                FROM packs p JOIN orders o ON o.id=p.order_id WHERE p.id=? AND p.version=? AND p.status='packed'
                  AND o.status='ready_for_collection' AND o.ready_at<>'' AND o.recorded_weight_grams>0
                  AND o.recorded_weight_grams=(SELECT SUM(w.net_grams) FROM weights w WHERE w.order_id=o.id AND w.is_demo=0)
                  AND p.is_demo=0 AND o.is_demo=0 AND NOT EXISTS (SELECT 1 FROM collections c WHERE c.order_id=o.id)",
            // FL-077 pickups are terminal outcomes. Start with a ready box,
            // using the pickup table only to exclude completed or donated rows.
            'C116'=>"SELECT b.id AS box_ref,h.pickup_date AS day FROM boxes b JOIN harvests h ON h.id=b.harvest_id
                JOIN hubs u ON u.id=b.hub_id WHERE b.id=? AND b.version=? AND b.fulfilment_status='ready'
                  AND h.status='open' AND u.status='active' AND b.collected_at='' AND b.donated_at=''
                  AND h.is_demo=0 AND b.is_demo=0 AND u.is_demo=0 AND NOT EXISTS (SELECT 1 FROM pickups p WHERE p.box_id=b.id)",
            'C122'=>"SELECT g.id AS garment_ref,g.ticket_id AS order_ref,t.completed_at AS ready FROM tasks t
                JOIN garments g ON g.id=t.garment_id AND g.ticket_id=t.ticket_id JOIN tickets o ON o.id=t.ticket_id
                WHERE t.id=? AND t.version=? AND t.status='done' AND t.completed_at<>'' AND g.status='ready' AND g.pickup_id IS NULL
                  AND o.status IN ('open','ready','partially_collected') AND g.is_demo=0 AND o.is_demo=0 AND t.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM tasks x WHERE x.garment_id=g.id AND (x.status IN ('pending','in_progress')
                    OR (x.status='done' AND x.completed_at>t.completed_at)))",
            'C123'=>"SELECT g.order_id AS order_ref,r.id AS rail_ref,g.bagged_at AS ready FROM rails r JOIN garments g ON g.rail_id=r.id
                JOIN orders o ON o.id=g.order_id JOIN tags t ON t.garment_id=g.id AND t.order_id=o.id
                WHERE r.id=? AND r.version=? AND g.id=? AND g.version=? AND t.status='active' AND g.stage='ready' AND g.location_type='rail'
                  AND g.bagged_at<>'' AND g.contractor_bag_id='' AND r.status='active'
                  AND o.status IN ('ready','partially_ready','partially_collected')
                  AND r.is_demo=0 AND o.is_demo=0 AND t.is_demo=0 AND g.is_demo=0",
            'C128'=>"SELECT p.id AS packet_ref,p.qc_signed_at AS ready FROM repairs r JOIN packets p ON p.id=r.packet_id
                WHERE r.id=? AND r.version=? AND r.status='completed' AND p.status='ready_for_collection'
                  AND p.custody_location='ready_counter' AND p.qc_signed_by<>'' AND p.qc_signed_at<>''
                  AND p.active_specialist_transfer_id IS NULL AND r.is_demo=0 AND p.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM repairs x WHERE x.packet_id=p.id AND x.status NOT IN ('completed','cancelled'))
                  AND NOT EXISTS (SELECT 1 FROM transfers t WHERE t.packet_id=p.id AND t.transfer_status='open_out')
                  AND NOT EXISTS (SELECT 1 FROM releases x WHERE x.packet_id=p.id)",
            // The native release is a completed handover, not a trigger for a
            // second one. Reconcile paid-but-unreleased reservations instead.
            'C132'=>"SELECT p.id AS plan_ref,g.id AS goods_ref FROM plans p JOIN reservations r ON r.plan_id=p.id
                JOIN goods g ON g.id=r.good_id WHERE p.id=? AND p.version=? AND p.status='ready_for_collection'
                  AND g.inventory_status='reserved' AND r.status='reserved' AND p.is_demo=0 AND r.is_demo=0 AND g.is_demo=0
                  AND p.total_cents>0 AND p.total_cents=(SELECT SUM(CASE WHEN m.payment_type='refund' THEN -m.amount_cents
                    WHEN m.payment_type IN ('deposit','instalment') THEN m.amount_cents ELSE 0 END)
                    FROM payments m WHERE m.plan_id=p.id AND m.status='recorded' AND m.is_demo=0)
                  AND NOT EXISTS (SELECT 1 FROM releases x WHERE x.plan_id=p.id)",
            'C198'=>"SELECT s.id AS shipment_ref,s.order_id AS order_ref,p.collection_slot_date AS day
                FROM shipments s JOIN order_pairs p ON p.id=s.pair_id AND p.order_id=s.order_id JOIN orders o ON o.id=s.order_id
                JOIN checks k ON k.pair_id=p.id AND k.order_id=o.id
                WHERE s.id=? AND s.version=? AND s.direction='from_lab' AND s.status='received' AND s.received_date<>''
                  AND p.status='ready_for_collection' AND o.status IN ('ready','partially_ready','partially_collected')
                  AND k.status='active' AND k.result='passed' AND k.checked_date>=s.received_date
                  AND k.rx_verified=1 AND k.pd_verified=1 AND k.frame_aligned=1
                  AND k.is_demo=0 AND p.is_demo=0 AND s.is_demo=0 AND o.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM collections x WHERE x.pair_id=p.id AND x.status<>'voided')
                  AND NOT EXISTS (SELECT 1 FROM shipments x WHERE x.pair_id=p.id AND x.status='in_transit')",
            'C219'=>"SELECT o.id AS order_ref,c.scheduled_date AS day FROM orders o JOIN collections c ON c.order_id=o.id AND c.family_id=o.family_id
                WHERE o.id=? AND o.version=? AND o.status='packed' AND c.status='ready_for_pickup' AND c.bag_code<>''
                  AND o.is_demo=0 AND c.is_demo=0 AND c.item_count>0 AND c.scheduled_date=o.pickup_date
                  AND c.item_count=(SELECT SUM(x.quantity) FROM lines x WHERE x.order_id=o.id AND x.family_id=o.family_id
                    AND x.line_status='packed' AND x.is_demo=0 AND x.allocated_qty=x.quantity AND x.backordered_qty=0)
                  AND NOT EXISTS (SELECT 1 FROM lines l WHERE l.order_id=o.id AND l.line_status NOT IN ('packed','cancelled'))",
            'C353'=>"SELECT h.request_id AS order_ref,h.title_id AS title_ref,h.allocated_date AS earliest,h.expires_date AS latest
                FROM holds h JOIN arrivals a ON a.id=h.arrival_id AND a.title_id=h.title_id
                JOIN requests r ON r.id=h.request_id AND r.title_id=a.title_id AND r.reader_id=h.reader_id
                WHERE h.id=? AND h.version=? AND h.status='active' AND r.status='on_hold' AND h.qty_held>0
                  AND h.qty_held<=a.qty_allocated AND a.qty_allocated<=a.qty_arrived AND h.qty_held<=r.qty_allocated-r.qty_collected
                  AND h.is_demo=0 AND r.is_demo=0 AND a.is_demo=0",
            'C395'=>"SELECT o.id AS order_ref FROM orders o JOIN revisions r ON r.id=o.active_revision_id AND r.order_id=o.id
                JOIN fittings f ON f.revision_id=r.id AND f.order_id=o.id AND f.client_id=o.client_id
                WHERE o.id=? AND o.version=? AND o.status='ready_for_collection' AND o.delivery_comparison_status='matches_spec'
                  AND r.spec_locked=1 AND f.status='completed' AND f.customer_approved=1 AND f.matches_spec=1
                  AND o.is_demo=0 AND r.is_demo=0 AND f.is_demo=0",
            'C408'=>"SELECT b.id AS bib_ref,e.id AS order_ref,t.event_date AS latest FROM entries e
                JOIN events t ON t.id=e.event_id JOIN bibs b ON b.entry_id=e.id AND b.event_id=t.id
                WHERE e.id=? AND e.version=? AND e.status='registered' AND e.payment_status='paid' AND e.paid_cents=e.entry_fee_cents
                  AND b.status='assigned' AND t.status='open' AND b.is_demo=0 AND e.is_demo=0 AND t.is_demo=0",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
        return self::one($db,$sql,$args,'not_collectable');
    }
}
