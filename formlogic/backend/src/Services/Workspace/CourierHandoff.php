<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

/**
 * Owner picker for one planned FL-033 run. The binding includes linked revisions
 * so changes at the source require fresh review. CourierReader rechecks eligibility,
 * local time, duplicates and alias scope before any proposal is released.
 */
final class CourierHandoff
{
    public static function query(string $id,bool $source): string
    {
        if (!$source) {
            return "SELECT CAST(id AS TEXT) id,version,run_code||' / '||run_date code,run_date day
                FROM runs WHERE status='planned' AND is_demo=0";
        }
        return match ($id) {
            'C104'=>"SELECT h.id,h.version,h.handover_ref code,h.item_id item_ref,h.id release_ref,
                    h.scheduled_date day,c.version claimVersion,i.version itemVersion
                FROM handovers h JOIN claims c ON c.id=h.claim_id AND c.item_id=h.item_id
                    JOIN items i ON i.id=h.item_id
                WHERE h.method='postage' AND h.status='arranged' AND h.completed_date=''
                    AND c.status='verified' AND c.verified_at<>'' AND i.status='verified'
                    AND i.released_at='' AND i.disposed_at='' AND trim(h.shipping_address)<>''
                    AND h.scheduled_date<=i.retention_expiry_date AND h.is_demo=0 AND c.is_demo=0 AND i.is_demo=0",
            'C194'=>"SELECT d.id,d.version,d.dispatch_code code,d.id dispatch_ref,d.practice_id clinic_ref,
                    d.dispatch_date day,c.version caseVersion,p.version practiceVersion
                FROM dispatches d JOIN cases c ON c.id=d.case_id AND c.practice_id=d.practice_id
                    JOIN practices p ON p.id=d.practice_id
                WHERE d.delivery_status='scheduled' AND d.delivered_date='' AND c.status='dispatched'
                    AND c.completed_at<>'' AND c.completed_date<>'' AND c.completed_date<=d.dispatch_date
                    AND p.status='active' AND d.is_demo=0 AND c.is_demo=0 AND p.is_demo=0
                    AND NOT EXISTS (SELECT 1 FROM dispatches x WHERE x.case_id=c.id AND x.id<>d.id
                        AND x.delivery_status<>'voided')",
            'C238'=>"SELECT a.id,a.version,a.allocation_code code,a.id pickup_ref,a.promised_date day,
                    m.version manifestVersion,l.version lotVersion,r.version requestVersion,
                    d.version donationVersion,g.version gradeVersion,p.version partnerVersion
                FROM allocations a JOIN collection_manifests m ON m.id=a.manifest_id
                    AND m.partner_id=a.partner_id AND m.scheduled_date=a.promised_date
                    JOIN lots l ON l.id=a.lot_id JOIN grades g ON g.id=l.grade_id JOIN donations d ON d.id=l.donation_id
                    JOIN partners p ON p.id=a.partner_id JOIN requests r ON r.id=a.request_id AND r.partner_id=p.id
                WHERE a.status='promised' AND a.qty_picked_up=0 AND a.qty_promised>0
                    AND g.status='active' AND g.is_distributable=1 AND g.is_demo=0 AND d.status<>'archived' AND d.is_demo=0
                    AND l.assessment_status='approved_ready' AND l.qty_allocated-l.qty_picked_up>=a.qty_promised
                    AND (l.expiry_date='' OR l.expiry_date>=a.promised_date)
                    AND p.status='active' AND m.status='ready' AND r.status='open' AND r.qty_allocated>=a.qty_promised
                    AND a.promised_date<=r.needed_by_date AND a.is_demo=0 AND l.is_demo=0 AND r.is_demo=0
                    AND p.is_demo=0 AND m.is_demo=0 AND NOT EXISTS (SELECT 1 FROM pickups x WHERE x.allocation_id=a.id)",
            'C240'=>"SELECT f.id,f.version,f.fulfilment_code code,f.id fulfilment_ref,f.due_date deadline,
                    p.version pledgeVersion,a.version campaignVersion,s.version supporterVersion,b.version benefitVersion
                FROM fulfilments f JOIN pledges p ON p.id=f.pledge_id AND p.campaign_id=f.campaign_id
                    AND p.supporter_id=f.supporter_id
                    JOIN campaigns a ON a.id=f.campaign_id AND a.status='active' AND a.is_demo=0
                    JOIN supporters s ON s.id=f.supporter_id AND s.status='active' AND s.is_demo=0
                    JOIN benefits b ON b.id=f.benefit_id AND b.benefit_tier_id=p.benefit_tier_id
                WHERE f.status='owed' AND f.promised_qty>0 AND f.delivered_qty=0 AND f.completed_date=''
                    AND b.status='active' AND b.category='signage' AND p.status='fulfilled'
                    AND p.received_cents=p.pledged_cents AND p.pledged_cents>0
                    AND p.received_cents=(SELECT SUM(r.amount_cents) FROM receipts r WHERE r.pledge_id=p.id
                        AND r.campaign_id=p.campaign_id AND r.supporter_id=p.supporter_id AND r.status='recorded' AND r.is_demo=0)
                    AND f.is_demo=0 AND p.is_demo=0 AND b.is_demo=0",
            'C107'=>"SELECT p.id,p.version,p.pack_ref code,p.id order_ref,p.bake_date day,a.version accountVersion
                FROM packs p JOIN accounts a ON a.id=p.account_id WHERE p.status='packed' AND p.packed_at<>''
                    AND p.total_units>0 AND p.dispatched_at='' AND p.delivered_at=''
                    AND a.status='active' AND a.is_demo=0 AND p.is_demo=0",
            'C112'=>"SELECT b.id,b.version,b.box_code code,b.id box_ref,b.delivery_date day,
                    s.version subscriptionVersion,m.version menuVersion
                FROM boxes b JOIN subscriptions s ON s.id=b.subscription_id
                    JOIN menus m ON m.id=b.menu_id AND m.delivery_date=b.delivery_date
                WHERE b.status='packed' AND b.packed_at<>'' AND b.delivered_at='' AND b.total_portions>0
                    AND s.status='active' AND m.status='locked' AND b.is_demo=0 AND m.is_demo=0 AND s.is_demo=0
                    AND NOT EXISTS (SELECT 1 FROM pauses p WHERE p.box_id=b.id AND p.status='active')",
            'C124'=>"SELECT d.id,d.version,o.order_ref||' / '||d.window_start_time||'-'||d.window_end_time code,
                    d.order_id order_ref,d.delivery_date day,o.version orderVersion,z.version zoneVersion
                FROM deliveries d JOIN orders o ON o.id=d.order_id AND o.zone_id=d.zone_id JOIN zones z ON z.id=o.zone_id
                WHERE d.status='packed_for_van' AND o.status='wrapped_ready' AND z.status='active'
                    AND o.delivery_date=d.delivery_date AND o.window_start_time=d.window_start_time AND o.window_end_time=d.window_end_time
                    AND d.dispatched_at='' AND d.delivered_at='' AND d.is_demo=0 AND o.is_demo=0 AND z.is_demo=0",
            'C347'=>"SELECT o.id,o.version,o.order_code code,o.id order_ref,o.collection_date day
                FROM orders o WHERE o.status='ready_for_collection' AND o.is_demo=0
                    AND o.ready_at<>'' AND o.collected_at='' AND o.recorded_weight_grams>0
                    AND o.recorded_weight_grams=(SELECT SUM(w.net_grams) FROM weights w WHERE w.order_id=o.id AND w.is_demo=0)
                    AND EXISTS (SELECT 1 FROM packs p WHERE p.order_id=o.id AND p.is_demo=0)
                    AND NOT EXISTS (SELECT 1 FROM packs p WHERE p.order_id=o.id
                        AND (p.status<>'packed' OR p.use_by_date<o.collection_date OR p.is_demo<>0))
                    AND NOT EXISTS (SELECT 1 FROM collections c WHERE c.order_id=o.id)",
            'C377'=>"SELECT c.id,c.version,c.collection_ref code,c.item_id item_ref,c.id collection_ref,
                    c.scheduled_date day,i.version itemVersion FROM collections c JOIN items i ON i.id=c.item_id
                WHERE c.status='picked' AND c.approved_by<>'' AND c.quantity=1 AND c.collected_date=''
                    AND c.item_kind='unique_piece' AND i.item_kind=c.item_kind AND i.status='held'
                    AND i.quantity_total=1 AND i.is_demo=0 AND c.is_demo=0
                    AND NOT EXISTS (SELECT 1 FROM collections x WHERE x.item_id=i.id AND x.id<>c.id AND x.status<>'cancelled')",
            'C427'=>"SELECT s.id,s.version,s.sale_code code,s.work_id work_ref,s.paid_date earliest,
                    w.version workVersion,p.version placementVersion
                FROM sales s JOIN works w ON w.id=s.work_id AND w.artist_id=s.artist_id
                    JOIN placements p ON p.id=s.placement_id AND p.work_id=w.id AND p.artist_id=w.artist_id
                        AND p.exhibition_id=s.exhibition_id
                WHERE s.status='sold' AND s.payment_status='paid' AND COALESCE(s.collected_date,'')=''
                    AND s.gross_price_cents>0 AND s.paid_date<>'' AND w.status='sold' AND w.work_type='original'
                    AND p.offering_status='sold' AND p.status='active' AND s.is_demo=0 AND w.is_demo=0 AND p.is_demo=0
                    AND NOT EXISTS (SELECT 1 FROM sales x WHERE x.work_id=w.id AND x.id<>s.id AND x.status IN ('sold','collected'))",
            'C449'=>"SELECT s.id,s.version,s.shipment_code code,s.id shipment_ref,r.version requestVersion,
                    o.version orderVersion,i.version itemVersion
                FROM shipments s JOIN requests r ON r.id=s.request_id AND r.order_id=s.order_id AND r.item_id=s.item_id
                    JOIN items i ON i.id=s.item_id AND i.order_id=s.order_id JOIN orders o ON o.id=s.order_id
                WHERE s.status='booked' AND s.direction='inbound_return' AND s.dispatched_date='' AND s.delivered_date=''
                    AND r.status='authorised' AND r.review_stage='awaiting_return' AND i.status='delivered'
                    AND s.shipped_qty=r.rma_qty AND s.shipped_qty>0 AND s.shipped_qty<=i.delivered_qty-i.returned_qty
                    AND s.is_demo=0 AND r.is_demo=0 AND i.is_demo=0 AND s.is_internal=0 AND r.is_internal=0 AND i.is_internal=0
                    AND o.is_demo=0 AND o.is_internal=0 AND o.status='fulfilled'
                    AND NOT EXISTS (SELECT 1 FROM shipments x WHERE x.request_id=r.id AND x.direction=s.direction
                        AND x.id<>s.id AND x.status<>'voided')",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
    }

    public static function context(array $p,array $c): array
    {
        $run=$p['map']['destination'];
        PolicyFailure::check(($p['confirmedHandling']??null)===true && is_string($p['calendarStart']??null)
            && ($c['local']['route_ref']['value']??null)===$run['id']
            && ($c['local']['route_ref']['revision']??null)===$run['version'],'missing_mapping',409);
        $c['dispatch_slot']=['confirmed'=>$p['confirmedHandoff'],'handling_confirmed'=>$p['confirmedHandling'],
            'record'=>$c['record'],'record_version'=>$c['version'],'run'=>$run['id'],'revision'=>$run['version'],
            'day'=>$run['day'],'time'=>$p['calendarStart']];
        if ($p['recipe']==='C112') {
            $c['dispatch_slot']['same_day_dispatch']=$p['map']['source']['day']===$run['day'];
        }
        return $c;
    }
}
