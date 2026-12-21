<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/**
 * Disabled FL-237 review cards. Access, badge availability, host verification,
 * identity and sign-in remain entirely with the receiving front desk.
 */
final class VisitorReader extends ReviewedReader
{
    public function read(string $id,string $op,array $c,array $selected): array
    {
        // FL-049 issues a pass only AFTER final release. Such a pass is not a
        // pre-registration credential, so it is never in the grant or payload.
        $entry=$this->verifyContext($id,$op,$c,$selected,$id==='C081'?['pass_ref']:[]);
        PolicyFailure::check($entry['destination']==='FL-237' && in_array('handoff',$entry['policies'],true),'unknown_contract',422);
        $host=self::mapping($c,'host');
        PolicyFailure::check(($c['mapped_record']??null)===$c['record'] && ($c['local_contact_resolved']??null)===true
            && ($c['host_reviewed']??null)===true && ($c['duplicates_checked']??null)===true,'missing_mapping',409);
        $this->snapshot($c['destination_install'],static fn(PDO $db)=>self::one($db,
            "SELECT 1 FROM hosts WHERE id=? AND version=? AND status='active' AND is_demo=0 AND is_internal=0",
            [$host['value'],$host['revision']],'host_unavailable'));
        $r=$this->snapshot($c['source_install'],static fn(PDO $db)=>self::source($db,$id,$c));
        $localTimes=in_array($id,['C081','C425'],true);
        if ($localTimes) {
            $window=$c['visit_window']??null;
            PolicyFailure::check(is_array($window) && is_string($window['day']??null) && is_string($window['start']??null)
                && is_string($window['end']??null) && ($window['subject']??null)===$c['record']
                && ($window['version']??null)===$c['version'] && ($window['host']??null)===$host['value']
                && ($window['host_revision']??null)===$host['revision'] && ($window['confirmed']??null)===true,'window_required',409);
            if ($id==='C425') {
                PolicyFailure::check($window['day']===$r['day'],'window_required',409);
            } else {
                PolicyFailure::check(($c['collector_verified']??null)===true,'collector_verification_required',409);
            }
            $r+=['day'=>$window['day'],'start'=>$window['start'],'end'=>$window['end']];
        } elseif (isset($r['span'])) {
            $pattern=$id==='C064'?'/^(?:AM |PM )?\((\d\d:\d\d)-(\d\d:\d\d)\)$/D':'/^(\d\d:\d\d)[–-](\d\d:\d\d)$/uD';
            if (!preg_match($pattern,$r['span'],$match)) throw new PolicyFailure('invalid_window',409);
            [$r['start'],$r['end']]=[$match[1],$match[2]];
        }
        $start=self::clock($r['day'],$r['start'],$c);
        $end=self::clock($r['day'],$r['end'],$c);
        PolicyFailure::check($start->getTimestamp()>time() && $end>$start && $end->getOffset()===$start->getOffset(),'invalid_window',409);
        if ($id==='C323') {
            PolicyFailure::check($r['start_min']===60*(int)$start->format('H')+(int)$start->format('i')
                && $r['end_min']===60*(int)$end->format('H')+(int)$end->format('i'),'invalid_window',409);
        }
        if ($id==='C249') PolicyFailure::check(60*$r['duration_mins']===$end->getTimestamp()-$start->getTimestamp(),'invalid_window',409);
        $bindings=$facts=$local=[];
        foreach ($selected as $key) {
            if ($key==='host_ref') {
                $bindings[$key]=['class'=>'route','origin'=>'local'];
                $local[$key]=$host;
            } elseif (str_ends_with($key,'_at')) {
                $bindings[$key]=['class'=>'instant','origin'=>$localTimes?'local':'source'];
                $value=self::instant($key==='end_at'?$end:$start);
                if ($localTimes) $local[$key]=['value'=>$value,'revision'=>$host['revision'],'authority'=>$host['authority']];
                else $facts[$key]=$value;
            } else {
                $bindings[$key]=['class'=>'route','origin'=>'source']+($key==='guest_token'?[]:['as_alias'=>true]);
                $value=self::alias($c,$key,$r[$key]);
                PolicyFailure::check(!in_array($value,$facts,true),'alias_required',409);
                $facts[$key]=$value;
            }
        }
        $route=FieldContract::fromDesign($entry,RouteCatalogue::types(),$bindings,$selected);
        return RoutePolicy::project($route,$op,$c,$selected,$facts,$local)['source'];
    }

    private static function source(PDO $db,string $id,array $c): array
    {
        $args=[$c['record'],$c['version']];
        if ($id==='C425') {
            PolicyFailure::check(is_string($c['appearance']??null) && is_int($c['appearance_version']??null),'missing_mapping',409);
            $args[]=$c['appearance'];
            $args[]=$c['appearance_version'];
        }
        $sql=match ($id) {
            'C064'=>"SELECT v.booking_id AS booking_ref,v.visit_date AS day,v.time_window AS span
                FROM access_visits v JOIN bookings b ON b.id=v.booking_id AND b.container_id=v.container_id
                JOIN containers u ON u.id=b.container_id AND u.current_booking_id=b.id AND u.current_location_id=v.yard_location_id
                JOIN locations l ON l.id=v.yard_location_id
                WHERE v.id=? AND v.version=? AND v.status='scheduled' AND b.status='stored_in_yard'
                  AND u.location_state='in_yard' AND COALESCE(u.active_move_id,'')='' AND l.status='active'
                  AND v.is_demo=0 AND b.is_demo=0 AND u.is_demo=0 AND l.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM containers x WHERE x.id<>u.id AND x.current_location_id=l.id)",
            'C081'=>"SELECT l.id AS lot_ref FROM lots l WHERE l.id=? AND l.version=? AND l.status='sold' AND l.is_demo=0
                AND l.collection_authority_ref<>'' AND l.collection_authority_name<>'' AND l.outstanding_cents=0
                AND l.total_buyer_payable_cents>0 AND l.paid_cents=l.total_buyer_payable_cents
                AND l.paid_cents=(SELECT SUM(s.amount_cents) FROM settlements s WHERE s.lot_id=l.id AND s.is_demo=0 AND s.status='recorded')
                AND (l.hammer_cents>=l.reserve_cents OR EXISTS (SELECT 1 FROM approvals a
                    WHERE a.lot_id=l.id AND a.vendor_id=l.vendor_id AND a.bid_id=l.high_bid_id AND a.bid_cents=l.hammer_cents
                    AND a.reserve_cents=l.reserve_cents AND a.status='accepted' AND a.decided_at<>'' AND a.is_demo=0))
                AND NOT EXISTS (SELECT 1 FROM passes p WHERE p.lot_id=l.id)",
            'C094'=>"SELECT b.id AS bay_ref,r.id AS booking_ref,r.booking_date AS day,r.start_time AS start,r.end_time AS end
                FROM reservations r JOIN bays b ON b.id=r.bay_id
                WHERE r.id=? AND r.version=? AND r.status='confirmed' AND b.status='active' AND b.bay_type='visitor'
                  AND COALESCE(b.active_permit_id,'')='' AND r.is_demo=0 AND b.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM reservations x WHERE x.bay_id=b.id AND x.id<>r.id AND x.booking_date=r.booking_date
                    AND x.status IN ('confirmed','checked_in') AND x.start_time<r.end_time AND r.start_time<x.end_time)",
            'C249'=>"SELECT a.id AS slot_ref,c.id AS contractor_ref,a.access_date AS day,a.start_time AS start,a.end_time AS end,a.duration_mins
                FROM access_slots a JOIN contractors c ON c.id=a.contractor_id
                WHERE a.id=? AND a.version=? AND a.status='approved' AND a.is_demo=0 AND c.is_demo=0
                  AND c.status='active' AND c.induction_status='inducted' AND c.insurance_expiry>=a.access_date
                  AND (a.stand_id IS NULL OR EXISTS (SELECT 1 FROM stands s WHERE s.id=a.stand_id
                    AND s.status IN ('allocated','ready') AND s.is_demo=0))
                  AND NOT EXISTS (SELECT 1 FROM access_slots x WHERE x.id<>a.id AND x.contractor_id=c.id
                    AND x.access_date=a.access_date AND x.status IN ('approved','checked_in')
                    AND x.start_time<a.end_time AND a.start_time<x.end_time)",
            'C323'=>"SELECT b.id AS booking_ref,c.id AS carrier_ref,b.booking_date AS day,b.start_time AS start,
                    b.end_time AS end,b.start_min,b.end_min
                FROM bookings b JOIN carriers c ON c.id=b.carrier_id JOIN bays r ON r.id=b.bay_id
                WHERE b.id=? AND b.version=? AND b.status='confirmed' AND b.delay_minutes=0 AND r.status='active' AND c.status='active'
                  AND b.start_time>=r.open_time AND b.end_time<=r.close_time AND b.is_demo=0 AND c.is_demo=0 AND r.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM bookings x WHERE x.bay_id=r.id AND x.id<>b.id AND x.booking_date=b.booking_date
                    AND x.status IN ('confirmed','arrived','on_bay','unloading') AND x.start_min<b.end_min AND b.start_min<x.end_min)",
            // Expected arrivals may have no physical row until check-in. A live
            // allocation with any final arrival is ineligible for another visit.
            'C417'=>"SELECT a.id AS allocation_ref,e.bump_in_date AS day,a.bump_in_slot AS span
                FROM allocations a JOIN events e ON e.id=a.event_id JOIN applicants p ON p.id=a.applicant_id AND p.event_id=e.id
                WHERE a.id=? AND a.version=? AND a.status='active' AND e.status='allocated' AND p.status='approved'
                  AND a.compliance_verified=1 AND a.service_gap_count=0 AND a.pitch_span>0 AND a.pitch_span=a.end_seq-a.start_seq+1
                  AND a.is_demo=0 AND e.is_demo=0 AND p.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM arrivals r WHERE r.allocation_id=a.id AND r.arrival_status<>'expected')
                  AND a.pitch_span=(SELECT COUNT(DISTINCT q.id) FROM allocation_pitches b JOIN pitches q ON q.id=b.pitch_id AND q.event_id=e.id
                    WHERE b.allocation_id=a.id AND b.event_id=e.id AND b.is_active=1 AND b.is_demo=0 AND q.status='active' AND q.is_demo=0
                    AND q.zone_code=a.zone_code AND q.sequence_no BETWEEN a.start_seq AND a.end_seq
                    AND NOT EXISTS (SELECT 1 FROM allocation_pitches x WHERE x.pitch_id=q.id AND x.allocation_id<>a.id AND x.is_active=1))",
            'C425'=>"SELECT g.id AS guest_token,e.record_date AS day FROM guests g JOIN appearances a ON a.guest_id=g.id
                JOIN episodes e ON e.id=a.episode_id JOIN shows s ON s.id=e.show_id
                WHERE g.id=? AND g.version=? AND a.id=? AND a.version=? AND g.status='active' AND a.status='active'
                  AND a.permission_status='release_signed' AND a.permission_signed_date<>'' AND a.recording_confirmed=1
                  AND e.status='active' AND e.stage='pre_production' AND s.status='active'
                  AND e.record_date BETWEEN g.available_from AND g.available_to
                  AND g.is_demo=0 AND a.is_demo=0 AND e.is_demo=0 AND s.is_demo=0",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
        return self::one($db,$sql,$args,'visit_not_authorised');
    }
}
