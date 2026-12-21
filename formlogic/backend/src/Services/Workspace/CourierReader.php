<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/** Read-only proposals for FL-033. A planned run is not a dispatch or proof of delivery. */
final class CourierReader extends ReviewedReader
{
    private const EXCLUDED=[
        'C104'=>['parcel_count'],'C107'=>['pack_count'],'C112'=>['chilled_flag'],'C124'=>['fragile_flag'],
        'C194'=>['parcel_count'],'C238'=>['parcel_count'],'C240'=>['parcel_count'],'C347'=>['pack_count'],
        'C377'=>[],'C427'=>['parcel_count','fragile_flag'],'C449'=>['parcel_count'],
    ];

    public function read(string $id,string $op,array $c,array $selected): array
    {
        $entry=$this->verifyContext($id,$op,$c,$selected,self::EXCLUDED[$id]??[]);
        PolicyFailure::check(isset(self::EXCLUDED[$id]) && $entry['destination']==='FL-033'
            && in_array('handoff',$entry['policies'],true),'unknown_contract',422);
        // The trusted host must resolve address, consent and any special handling
        // locally. These flags and the associated identities never leave that host.
        $run=self::mapping($c,'route_ref');
        $slot=$c['dispatch_slot']??[];
        PolicyFailure::check(($c['mapped_record']??null)===$c['record'] && ($c['duplicates_checked']??null)===true
            && ($c['local_contact_resolved']??null)===true && ($slot['confirmed']??null)===true
            && ($slot['handling_confirmed']??null)===true && ($slot['record']??null)===$c['record']
            && ($slot['record_version']??null)===$c['version'] && ($slot['run']??null)===$run['value']
            && ($slot['revision']??null)===$run['revision'] && is_string($slot['time']??null)
            && is_string($slot['day']??null),'missing_mapping',409);
        $r=$this->snapshot($c['source_install'],static fn(PDO $db)=>self::source($db,$id,$c));
        $private=in_array('private',$entry['policies'],true);
        $bindings=$facts=$local=[];
        foreach ($selected as $key) {
            if (!str_ends_with($key,'_ref') || $key==='route_ref') continue;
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
        $this->snapshot($c['destination_install'],static function(PDO $db) use ($run,$slot,$facts) {
            $q=$db->prepare('SELECT 1 FROM consignments WHERE external_ref_id=? COLLATE NOCASE');
            foreach ($facts as $token) {
                $q->execute([$token]);
                PolicyFailure::check(!$q->fetchColumn(),'already_staged',409);
            }
            return self::one($db,"SELECT 1 FROM runs WHERE id=? AND version=? AND run_date=? AND status='planned' AND is_demo=0",
                [$run['value'],$run['revision'],$slot['day']],'run_unavailable');
        });
        $when=self::clock($slot['day'],$slot['time'],$c);
        PolicyFailure::check($when->getTimestamp()>time() && (!isset($r['day']) || $r['day']===$slot['day'])
            && (!isset($r['deadline']) || $slot['day']<=$r['deadline']),'run_unavailable',409);
        if ($id==='C124') {
            PolicyFailure::check($when>=self::clock($r['day'],$r['start_time'],$c)
                && $when<self::clock($r['day'],$r['end_time'],$c),'run_unavailable',409);
        }
        foreach ($selected as $key) {
            if (isset($facts[$key])) continue;
            if ($key==='route_ref') {
                $bindings[$key]=['class'=>'route','origin'=>'local'];
                $local[$key]=$run;
            } elseif ($key==='dispatch_date') {
                PolicyFailure::check(($slot['same_day_dispatch']??null)===true,'missing_mapping',409);
                $bindings[$key]=['class'=>'date','origin'=>'source'];
                $facts[$key]=$r['day'];
            } elseif ($key==='ready_at') {
                PolicyFailure::check(is_string($r['ready']) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:Z|\+00:00)$/D',$r['ready'])
                    && strtotime($r['ready'])<=time(),'invalid_instant',409);
                $bindings[$key]=['class'=>'instant','origin'=>'source'];
                $facts[$key]=['value'=>$r['ready'],'zone'=>'UTC'];
            } else {
                PolicyFailure::check(in_array($key,['window_at','pickup_at'],true),'unknown_contract',422);
                $bindings[$key]=['class'=>'instant','origin'=>'local'];
                $local[$key]=['value'=>self::instant($when),'authority'=>$run['authority'],'revision'=>$run['revision']];
            }
        }
        $route=FieldContract::fromDesign($entry,RouteCatalogue::types(),$bindings,$selected);
        return RoutePolicy::project($route,$op,$c,$selected,$facts,$local)['source'];
    }

    private static function source(PDO $db,string $id,array $c): array
    {
        $sql=match ($id) {
            'C104'=>"SELECT h.item_id AS item_ref,h.id AS release_ref,h.scheduled_date AS day FROM handovers h
                JOIN claims c ON c.id=h.claim_id AND c.item_id=h.item_id JOIN items i ON i.id=h.item_id
                WHERE h.id=? AND h.version=? AND h.method='postage' AND h.status='arranged' AND h.completed_date=''
                  AND c.status='verified' AND c.verified_at<>'' AND i.status='verified' AND i.released_at='' AND i.disposed_at=''
                  AND h.shipping_address<>'' AND h.scheduled_date<=i.retention_expiry_date AND h.is_demo=0 AND c.is_demo=0 AND i.is_demo=0",
            'C107'=>"SELECT p.id AS order_ref,p.bake_date AS day,p.packed_at AS ready FROM packs p
                JOIN accounts a ON a.id=p.account_id WHERE p.id=? AND p.version=? AND p.status='packed'
                  AND p.total_units>0 AND p.dispatched_at='' AND p.delivered_at='' AND a.status='active' AND a.is_demo=0 AND p.is_demo=0",
            'C112'=>"SELECT b.id AS box_ref,b.delivery_date AS day FROM boxes b JOIN subscriptions s ON s.id=b.subscription_id
                JOIN menus m ON m.id=b.menu_id AND m.delivery_date=b.delivery_date WHERE b.id=? AND b.version=?
                  AND b.status='packed' AND b.packed_at<>'' AND b.delivered_at='' AND b.total_portions>0 AND s.status='active'
                  AND m.status='locked' AND b.is_demo=0 AND m.is_demo=0 AND s.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM pauses p WHERE p.box_id=b.id AND p.status='active')",
            'C124'=>"SELECT d.order_id AS order_ref,d.delivery_date AS day,d.window_start_time AS start_time,d.window_end_time AS end_time
                FROM deliveries d JOIN orders o ON o.id=d.order_id AND o.zone_id=d.zone_id JOIN zones z ON z.id=o.zone_id
                WHERE d.id=? AND d.version=? AND d.status='packed_for_van' AND o.status='wrapped_ready' AND z.status='active'
                  AND o.delivery_date=d.delivery_date AND o.window_start_time=d.window_start_time AND o.window_end_time=d.window_end_time
                  AND d.dispatched_at='' AND d.delivered_at='' AND d.is_demo=0 AND o.is_demo=0 AND z.is_demo=0",
            'C194'=>"SELECT d.id AS dispatch_ref,d.practice_id AS clinic_ref,d.dispatch_date AS day,c.completed_at AS ready
                FROM dispatches d JOIN cases c ON c.id=d.case_id AND c.practice_id=d.practice_id JOIN practices p ON p.id=d.practice_id
                WHERE d.id=? AND d.version=? AND d.delivery_status='scheduled' AND d.delivered_date='' AND c.status='dispatched'
                  AND c.completed_date<>'' AND c.completed_date<=d.dispatch_date AND p.status='active' AND d.is_demo=0 AND c.is_demo=0 AND p.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM dispatches x WHERE x.case_id=c.id AND x.id<>d.id AND x.delivery_status<>'voided')",
            // Pickups are receipts. Only a promised allocation on a ready manifest can initiate a proposal.
            'C238'=>"SELECT a.id AS pickup_ref,a.promised_date AS day FROM allocations a
                JOIN collection_manifests m ON m.id=a.manifest_id AND m.partner_id=a.partner_id AND m.scheduled_date=a.promised_date
                JOIN lots l ON l.id=a.lot_id JOIN grades g ON g.id=l.grade_id JOIN donations d ON d.id=l.donation_id
                JOIN partners p ON p.id=a.partner_id JOIN requests r ON r.id=a.request_id AND r.partner_id=p.id
                WHERE a.id=? AND a.version=? AND a.status='promised' AND a.qty_picked_up=0 AND a.qty_promised>0
                  AND g.status='active' AND g.is_distributable=1 AND g.is_demo=0 AND d.status<>'archived' AND d.is_demo=0
                  AND l.assessment_status='approved_ready' AND l.qty_allocated-l.qty_picked_up>=a.qty_promised AND (l.expiry_date='' OR l.expiry_date>=a.promised_date)
                  AND p.status='active' AND m.status='ready' AND r.status='open' AND r.qty_allocated>=a.qty_promised AND a.promised_date<=r.needed_by_date
                  AND a.is_demo=0 AND l.is_demo=0 AND r.is_demo=0 AND p.is_demo=0 AND m.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM pickups x WHERE x.allocation_id=a.id)",
            'C240'=>"SELECT f.id AS fulfilment_ref,f.due_date AS deadline FROM fulfilments f
                JOIN pledges p ON p.id=f.pledge_id AND p.campaign_id=f.campaign_id AND p.supporter_id=f.supporter_id
                JOIN campaigns a ON a.id=f.campaign_id AND a.status='active' AND a.is_demo=0
                JOIN supporters s ON s.id=f.supporter_id AND s.status='active' AND s.is_demo=0
                JOIN benefits b ON b.id=f.benefit_id AND b.benefit_tier_id=p.benefit_tier_id
                WHERE f.id=? AND f.version=? AND f.status='owed' AND f.promised_qty>0 AND f.delivered_qty=0 AND f.completed_date=''
                  AND b.status='active' AND b.category='signage' AND p.status='fulfilled' AND p.received_cents=p.pledged_cents
                  AND p.pledged_cents>0 AND p.received_cents=(SELECT SUM(r.amount_cents) FROM receipts r WHERE r.pledge_id=p.id
                    AND r.campaign_id=p.campaign_id AND r.supporter_id=p.supporter_id AND r.status='recorded' AND r.is_demo=0)
                  AND f.is_demo=0 AND p.is_demo=0 AND b.is_demo=0",
            'C347'=>"SELECT o.id AS order_ref,o.collection_date AS day FROM orders o WHERE o.id=? AND o.version=?
                  AND o.status='ready_for_collection' AND o.is_demo=0 AND o.ready_at<>'' AND o.collected_at='' AND o.recorded_weight_grams>0
                  AND o.recorded_weight_grams=(SELECT SUM(w.net_grams) FROM weights w WHERE w.order_id=o.id AND w.is_demo=0)
                  AND EXISTS (SELECT 1 FROM packs p WHERE p.order_id=o.id AND p.is_demo=0)
                  AND NOT EXISTS (SELECT 1 FROM packs p WHERE p.order_id=o.id AND (p.status<>'packed' OR p.use_by_date<o.collection_date OR p.is_demo<>0))
                  AND NOT EXISTS (SELECT 1 FROM collections c WHERE c.order_id=o.id)",
            'C377'=>"SELECT c.item_id AS item_ref,c.id AS collection_ref,c.scheduled_date AS day FROM collections c JOIN items i ON i.id=c.item_id
                WHERE c.id=? AND c.version=? AND c.status='picked' AND c.approved_by<>'' AND c.quantity=1 AND c.collected_date=''
                  AND c.item_kind='unique_piece' AND i.item_kind=c.item_kind AND i.status='held' AND i.quantity_total=1 AND i.is_demo=0 AND c.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM collections x WHERE x.item_id=i.id AND x.id<>c.id AND x.status<>'cancelled')",
            'C427'=>"SELECT s.work_id AS work_ref FROM sales s JOIN works w ON w.id=s.work_id AND w.artist_id=s.artist_id
                JOIN placements p ON p.id=s.placement_id AND p.work_id=w.id AND p.artist_id=w.artist_id AND p.exhibition_id=s.exhibition_id
                WHERE s.id=? AND s.version=? AND s.status='sold' AND s.payment_status='paid' AND COALESCE(s.collected_date,'')=''
                  AND s.gross_price_cents>0 AND s.paid_date<>''
                  AND w.status='sold' AND w.work_type='original' AND p.offering_status='sold' AND p.status='active'
                  AND s.is_demo=0 AND w.is_demo=0 AND p.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM sales x WHERE x.work_id=w.id AND x.id<>s.id AND x.status IN ('sold','collected'))",
            'C449'=>"SELECT s.id AS shipment_ref FROM shipments s JOIN requests r ON r.id=s.request_id AND r.order_id=s.order_id AND r.item_id=s.item_id
                JOIN items i ON i.id=s.item_id AND i.order_id=s.order_id JOIN orders o ON o.id=s.order_id
                  AND o.is_demo=0 AND o.is_internal=0 AND o.status='fulfilled'
                WHERE s.id=? AND s.version=? AND s.status='booked' AND s.direction='inbound_return' AND s.dispatched_date='' AND s.delivered_date=''
                  AND r.status='authorised' AND r.review_stage='awaiting_return' AND i.status='delivered'
                  AND s.shipped_qty=r.rma_qty AND s.shipped_qty>0 AND s.shipped_qty<=i.delivered_qty-i.returned_qty
                  AND s.is_demo=0 AND r.is_demo=0 AND i.is_demo=0 AND s.is_internal=0 AND r.is_internal=0 AND i.is_internal=0
                  AND NOT EXISTS (SELECT 1 FROM shipments x WHERE x.request_id=r.id AND x.direction=s.direction AND x.id<>s.id AND x.status<>'voided')",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
        return self::one($db,$sql,[$c['record'],$c['version']],'not_dispatchable');
    }
}
