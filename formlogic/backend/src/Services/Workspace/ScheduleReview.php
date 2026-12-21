<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use DateTimeImmutable;
use DateTimeZone;

/** Owner-authorised cross-checks, limited to exact records and dated local commitments. */
final class ScheduleReview extends ReviewedReader
{
    public const PLANS=[
        'C007'=>['FL-202','FL-003','Scheduled shoot','kit','Prepared kit for this production date'],
        'C009'=>['FL-161','FL-004','Single ordered costume','loan','Reserved loan in the approved size'],
        'C012'=>['FL-006','FL-121','Scheduled service visit','stop','Contracted stop and container code'],
        'C033'=>['FL-017','FL-054','Signed single-key release','key','Matching single key in cabinet'],
        'C046'=>['FL-024','FL-035','Booked pour slot','departure','Planned departure on the pour date'],
        'C060'=>['FL-035','FL-036','Dispatched manifest','booking','Confirmed dock arrival'],
        'C083'=>['FL-050','FL-182','Published ride checkpoint','shift','Published role covering the checkpoint'],
        'C196'=>['FL-145','FL-144','Authorised visit deadline','request','Approved local trip request before the visit'],
        'C331'=>['FL-051','FL-054','Active unit agreement','loan','Outstanding key loan issued at move-in'],
    ];

    public const HANDOFF=['C046','C060','C196'];
    public const OMIT=[
        'C007'=>['kit_ref'],'C033'=>['key_ref'],'C046'=>['site_ref','truck_count'],
        'C060'=>['carrier_ref','pallet_count'],'C083'=>['role_ref'],'C196'=>['pickup_zone_ref','vehicle_type'],
    ];
    private const PACKS=[
        'FL-003'=>['fl-003-camera-lens-rental','settings','house_name','698c37b76062e7d11a80022717fb44b20c6f96c90150ce271e871900a9b8c473'],
        'FL-004'=>['fl-004-costume-hire','settings','studio_name','31be24fcbed07a509e0ae343b97f381a0061b1fc7cf87168def3f586e898c4a5'],
        'FL-006'=>['fl-006-portable-toilet-hire','settings','business_name','5e87f1868e070269921471a858bbe134551c22608661a8436fb6bbf55d1902f1'],
        'FL-017'=>['fl-017-locksmith-key-register','settings','company_name','2685e224600af2e23d857a76c96442b9efcb6354cd45ddc63d352b89551f573c'],
        'FL-024'=>['fl-024-concrete-pour-bookings','settings','company_name','02306fa809ba1c1349b15dcd6c376cc1978e1e0c85029f88c7d3c083c146c2f5'],
        'FL-051'=>['fl-051-self-storage-unit-management','settings','facility_name','4ee65d18840e1bd26a140c4888f42ef174d521a7ec14edd160e1830814b7b813'],
        'FL-054'=>['fl-054-physical-key-register','settings','office_name','9e28a0cd513dcf4c436d8dd89b08d97ffcdc5c7267c8618e32a111c10339c19c'],
        'FL-145'=>['fl-145-home-support-visits','app_settings','organisation_name','0af80c3a1c3b74dcbcc9f8d8495160ddcbf5b9168ae2ac1931146a7af97a3031'],
        'FL-202'=>['fl-202-photography-selections','settings','studio_name','d5f942607e0f718d2d08c1bc48253da6eb8c9686c05a8bff9559aa99f6ee0af7'],
    ];

    public static function packs(): array
    {
        $out=[];
        foreach (self::PACKS as $code=>[$slug,$settings,$site,$hash]) {
            $family=$code;
            $out[$code]=compact('family','slug','settings','site','hash')+['manifest'=>$slug,'version'=>'1.0.0','schema'=>2];
        }
        return $out;
    }

    public static function consent(string $id,array $in): array
    {
        if ($id==='C012') {
            PolicyFailure::check(is_string($in['serviceCode']??null)
                && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,39}$/D',$in['serviceCode']),'invalid_field',422);
            return ['serviceCode'=>$in['serviceCode']];
        }
        $fields=match ($id) {'C007'=>['approvedStart','approvedEnd'],'C009'=>['approvedTime'],default=>[]};
        foreach ($fields as $key) {
            PolicyFailure::check(is_string($in[$key]??null) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$in[$key]),'invalid_instant',422);
        }
        if ($id==='C007') PolicyFailure::check($in['approvedStart']<$in['approvedEnd'],'invalid_window',422);
        return array_intersect_key($in,array_flip($fields));
    }

    public static function source(string $id): string
    {
        return match ($id) {
            'C007'=>"SELECT id,version,session_code code,id shoot_ref,shoot_date day FROM sessions
                WHERE status='scheduled' AND is_demo=0",
            'C009'=>"SELECT o.id,o.version,o.order_code||' / '||o.size_label code,o.costume_id costume_ref,o.order_date day,
                o.size_label size,c.version costumeVersion FROM garment_orders o JOIN costumes c ON c.id=o.costume_id
                WHERE o.status='ordered' AND o.quantity=1 AND c.status='active' AND o.is_demo=0 AND c.is_demo=0
                AND length(o.size_label) BETWEEN 1 AND 16 AND o.size_label NOT GLOB '*[^A-Z0-9_-]*'",
            'C012'=>"SELECT CAST(v.id AS TEXT) id,v.version,v.visit_code code,CAST(v.site_id AS TEXT) site_ref,
                CAST(v.unit_id AS TEXT) unit_ref,v.scheduled_date day,p.version placementVersion
                FROM visits v JOIN placements p ON p.id=v.placement_id AND p.site_id=v.site_id AND p.unit_id=v.unit_id
                WHERE v.status='scheduled' AND p.status='active' AND v.scheduled_date>=p.start_date AND v.is_demo=0 AND p.is_demo=0",
            'C033'=>"SELECT r.id,e.version,r.release_ref code,r.id release_ref,o.key_ref_label identityKey,o.version orderVersion,
                r.created_at releasedAt FROM releases r JOIN orders o ON o.id=r.order_id AND o.account_id=r.account_id
                JOIN envelopes e ON e.id=r.envelope_id AND e.order_id=o.id AND e.account_id=o.account_id
                JOIN collectors c ON c.id=r.collector_id AND c.account_id=r.account_id
                WHERE r.outcome='completed' AND r.collector_status_at_attempt='active' AND r.signature_captured=1 AND r.released_qty=1
                AND e.status='released' AND e.key_count=1 AND e.released_at<>'' AND e.unit_label='keys'
                AND o.status='collected' AND o.approved_qty=1 AND o.requested_qty=1 AND o.unit_label=e.unit_label
                AND c.can_collect=1 AND c.status='active' AND trim(o.key_ref_label)<>''
                AND r.is_demo=0 AND e.is_demo=0 AND o.is_demo=0 AND c.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM releases r2 WHERE r2.order_id=o.id AND r2.id<>r.id AND r2.outcome='completed')",
            'C046'=>"SELECT s.id,s.version,p.pour_code||' / '||s.start_time code,s.id slot_ref,p.pour_date day,s.start_time starts,
                s.end_time ends,p.version pourVersion FROM slots s JOIN pours p ON p.id=s.pour_id WHERE s.status='scheduled'
                AND p.status='booked' AND s.planned_loads>0 AND s.planned_m3_x100>0 AND s.is_demo=0 AND p.is_demo=0",
            'C060'=>"SELECT m.id,d.version,m.manifest_number code,m.departure_id departure_ref,d.departure_date day,m.dispatched_at dispatched
                FROM manifests m JOIN departures d ON d.id=m.departure_id AND d.origin_depot=m.origin_depot
                AND d.destination_depot=m.destination_depot JOIN routes r ON r.id=d.route_id AND r.route_code=m.route_code
                WHERE d.status='dispatched' AND m.dispatched_at<>'' AND m.occupied_positions>0 AND m.occupied_positions<=m.total_positions
                AND m.is_demo=0 AND d.is_demo=0",
            'C083'=>"SELECT c.id,c.version,r.ride_code||' / '||c.seq_order code,c.id checkpoint_ref,r.ride_date day,c.planned_eta eta,
                r.version rideVersion FROM checkpoints c JOIN rides r ON r.id=c.ride_id
                WHERE c.planned_eta<>'' AND r.status='published' AND c.is_demo=0 AND r.is_demo=0",
            'C196'=>"SELECT id,version,visit_code code,id visit_ref,visit_date day,scheduled_start_at deadline FROM visits
                WHERE status='scheduled' AND scheduled_start_at<scheduled_end_at AND is_demo=0",
            'C331'=>"SELECT a.id,a.version,a.agreement_code code,a.id agreement_ref,a.unit_id unit_ref,a.move_in_date day,
                u.version unitVersion FROM agreements a JOIN units u ON u.id=a.unit_id AND u.active_agreement_id=a.id
                WHERE a.status='active' AND u.status='occupied' AND a.is_demo=0 AND u.is_demo=0",
        };
    }

    public static function target(string $id,array $from): array
    {
        $day=$from['day']??null;
        return match ($id) {
            'C007'=>["SELECT k.id,k.version,k.kit_ref code,p.version productionVersion,
                (SELECT group_concat(m.id||':'||m.version||':'||g.id||':'||g.version,'|') FROM kit_members m JOIN gear g ON g.id=m.gear_id
                    WHERE m.kit_id=k.id) composition FROM kits k JOIN productions p ON p.id=k.production_id
                WHERE k.status='prep' AND p.status='active' AND ? BETWEEN k.start_date AND k.end_date
                AND ? BETWEEN p.shoot_start_date AND p.shoot_end_date AND k.is_demo=0 AND p.is_demo=0
                AND EXISTS (SELECT 1 FROM kit_members m JOIN gear g ON g.id=m.gear_id WHERE m.kit_id=k.id AND m.member_status='packed'
                    AND m.is_demo=0 AND g.is_demo=0 AND g.status='available')
                AND NOT EXISTS (SELECT 1 FROM kit_members m JOIN gear g ON g.id=m.gear_id WHERE m.kit_id=k.id
                    AND (m.member_status<>'packed' OR g.status<>'available' OR m.is_demo<>0 OR g.is_demo<>0))",[$day,$day]],
            'C009'=>["SELECT l.id,l.version,l.loan_ref code,l.due_return_date due,g.version garmentVersion FROM loans l
                JOIN garments g ON g.id=l.garment_id WHERE l.status='reserved' AND g.circulation_status='ready'
                AND g.size_label=? AND l.pickup_date>=? AND l.due_return_date>=l.pickup_date AND l.is_demo=0 AND g.is_demo=0",[$from['size'],$day]],
            'C012'=>["SELECT t.id,t.version,t.stop_code||' / '||c.container_code code,c.container_code service,c.version containerVersion,
                s.version scheduleVersion FROM stops t JOIN schedules s ON s.id=t.schedule_id AND s.container_id=t.container_id
                AND s.customer_id=t.customer_id JOIN containers c ON c.id=t.container_id WHERE t.service_date=?
                AND t.status='scheduled' AND s.status='active' AND s.effective_from<=t.service_date AND c.status='active'
                AND t.is_demo=0 AND s.is_demo=0 AND c.is_demo=0",[$day]],
            'C033'=>["SELECT id,version,key_code code,key_code identityKey FROM keys WHERE status='in_cabinet'
                AND key_count=1 AND COALESCE(current_loan_id,'')='' AND is_demo=0",[]],
            'C046'=>["SELECT d.id,d.version,d.departure_code code,r.version routeVersion FROM departures d JOIN routes r ON r.id=d.route_id
                WHERE d.departure_date=? AND d.status='planning' AND r.status='active' AND d.is_demo=0
                AND d.pallet_positions>0 AND d.max_weight_kg>0 AND NOT EXISTS (
                    SELECT 1 FROM allocations a WHERE a.departure_id=d.id AND a.is_demo=0)",[$day]],
            'C060'=>["SELECT b.id,b.version,b.booking_ref code,b.booking_date day,b.start_time starts,b.end_time ends,
                a.version bayVersion,c.version carrierVersion FROM bookings b JOIN bays a ON a.id=b.bay_id JOIN carriers c ON c.id=b.carrier_id
                WHERE b.status='confirmed' AND b.booking_date>=? AND b.start_time>=a.open_time AND b.end_time<=a.close_time
                AND a.status='active' AND c.status='active' AND b.is_demo=0 AND a.is_demo=0 AND c.is_demo=0",[$day]],
            'C083'=>["SELECT s.id,s.version,s.shift_code||' / '||k.skill_code code,s.start_time starts,s.end_time ends,k.version skillVersion
                FROM shifts s JOIN skills k ON k.id=s.required_skill_id WHERE k.status='active' AND k.category='role'
                AND s.status='published' AND s.published_at<>'' AND s.shift_date=? AND s.start_time<=? AND s.end_time>?
                AND s.is_demo=0 AND k.is_demo=0",[$day,$from['eta'],$from['eta']]],
            'C196'=>["SELECT id,version,request_code code,pickup_window_start starts,pickup_window_end ends FROM requests
                WHERE status IN ('open','scheduled') AND service_date=? AND trim(pickup_suburb)<>'' AND trim(dropoff_suburb)<>''
                AND pickup_window_start<pickup_window_end AND is_demo=0",[$day]],
            'C331'=>["SELECT l.id,l.version,l.loan_number code,l.checked_out_at issued,l.due_at due,k.version keyVersion
                FROM loans l JOIN keys k ON k.id=l.key_id AND k.current_loan_id=l.id AND k.key_code=l.key_code_snapshot
                WHERE l.status='on_loan' AND k.status='on_loan' AND l.due_at>l.checked_out_at AND l.is_demo=0 AND k.is_demo=0",[]],
        };
    }

    public static function values(string $id,array $p,array $c,array $r,array $dest): array
    {
        $day=$r['day']??'';
        $utc=static function(string $stamp) use ($c): DateTimeImmutable {
            $dt=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z',$stamp,new DateTimeZone('UTC'));
            PolicyFailure::check($dt && $dt->format('Y-m-d\TH:i:s\Z')===$stamp,'invalid_instant',409);
            return $dt->setTimezone(new DateTimeZone($c['zone']));
        };
        if ($id==='C033') return ['quantity'=>'1','unit'=>'keys'];
        if ($id==='C012') {
            PolicyFailure::check($p['serviceCode']===$dest['service'],'missing_mapping',409);
            return ['service_code'=>$p['serviceCode']];
        }
        if ($id==='C007' || $id==='C083') {
            $start=self::clock($day,$id==='C007'?$p['approvedStart']:$dest['starts'],$c);
            $end=self::clock($day,$id==='C007'?$p['approvedEnd']:$dest['ends'],$c);
            if ($id==='C083') {
                $eta=self::clock($day,$r['eta'],$c);
                PolicyFailure::check($start<=$eta && $eta<$end,'invalid_window',409);
            }
            PolicyFailure::check($start<$end && $start->getTimestamp()>time(),'invalid_window',409);
            return ['start_at'=>self::instant($start),'end_at'=>self::instant($end)];
        }
        if ($id==='C009') {
            $when=self::clock($dest['due'],$p['approvedTime'],$c);
            $facts=['size_code'=>$r['size'],'quantity'=>'1','unit'=>'each','due_at'=>self::instant($when)];
        } elseif ($id==='C046') {
            $when=self::clock($day,$r['starts'],$c);
            PolicyFailure::check($when<self::clock($day,$r['ends'],$c),'invalid_window',409);
            $facts=['start_at'=>self::instant($when)];
        } elseif ($id==='C060') {
            $when=self::clock($dest['day'],$dest['starts'],$c);
            $dispatched=$utc($r['dispatched']);
            PolicyFailure::check($dispatched->getTimestamp()<=time() && $when>$dispatched
                && $when<self::clock($dest['day'],$dest['ends'],$c),'invalid_window',409);
            $facts=['eta_at'=>self::instant($when)];
        } elseif ($id==='C196') {
            $when=$utc($r['deadline']);
            $start=self::clock($day,$dest['starts'],$c);
            $end=self::clock($day,$dest['ends'],$c);
            PolicyFailure::check($when->format('Y-m-d')===$day && $start<$end && $end<$when && $start->getTimestamp()>time(),'invalid_window',409);
            $facts=['arrival_at'=>self::instant($when)];
        } elseif ($id==='C331') {
            $when=$utc($dest['due']);
            $issued=$utc($dest['issued']);
            PolicyFailure::check($issued->format('Y-m-d')===$day && $issued->getTimestamp()<=time() && $when>$issued,'invalid_window',409);
            $facts=['due_at'=>self::instant($when)];
        } else throw new PolicyFailure('unknown_contract',422);
        PolicyFailure::check($when->getTimestamp()>time(),'window_passed',409);
        return $facts;
    }
}
