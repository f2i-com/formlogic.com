<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use PDO;

/** Owner-only selectors. Codes identify local records, while the signed binding covers related rows. */
final class ServiceChoices
{
    private static function source(string $id): string
    {
        return match ($id) {
            'C065'=>"SELECT id,version,move_code code,container_id container_ref,from_location_id collection_ref,to_location_id delivery_ref FROM moves WHERE status='scheduled' AND from_location_id<>to_location_id AND is_demo=0",
            'C082'=>"SELECT w.id,w.version,w.wave_code code,w.ride_id ride_ref,w.id wave_ref,r.ride_date day,r.version rideVersion FROM waves w JOIN rides r ON r.id=w.ride_id
                WHERE w.status='open' AND r.status='published' AND w.is_demo=0 AND r.is_demo=0",
            'C169'=>"SELECT a.id,a.version,a.assignment_code code,a.employee_id worker_ref,s.id swing_ref,s.version shiftVersion FROM assignments a JOIN shifts s
                ON s.id=a.shift_id AND s.assigned_employee_id=a.employee_id WHERE a.status='active' AND s.status='published'
                AND a.is_demo=0 AND s.is_demo=0 AND s.is_internal=0",
            'C188'=>"SELECT h.id,h.version,h.handover_code code,h.pet_id pet_ref,h.journey_id journey_ref,p.species,p.version petVersion
                FROM handovers h JOIN pets p ON p.id=h.pet_id WHERE h.status='acknowledged' AND h.acknowledged_at<>''
                AND p.status='active' AND p.species IN ('dog','cat') AND p.is_demo=0 AND h.is_demo=0",
            'C197'=>"SELECT id,version,booking_code code,id booking_ref,session_date day,start_min startMin,end_min endMin FROM bookings
                WHERE mode='on_site' AND status='accepted' AND accepted_at<>'' AND is_demo=0",
            'C233'=>"SELECT a.id,a.version,a.assignment_code code,a.volunteer_id volunteer_ref,a.shift_id shift_ref,s.version shiftVersion,a.shift_date day,s.start_time starts,s.end_time ends
                FROM assignments a JOIN shifts s ON s.id=a.shift_id AND s.site_id=a.site_id AND s.shift_date=a.shift_date
                WHERE a.status='confirmed' AND s.status='published' AND s.published_at<>'' AND a.is_demo=0 AND s.is_demo=0",
            'C278'=>"SELECT id,version,session_code code,id session_token,scheduled_date day,
                CAST(substr(scheduled_time,1,2) AS INTEGER)*60+CAST(substr(scheduled_time,4,2) AS INTEGER) startMin,
                CAST(substr(scheduled_time,1,2) AS INTEGER)*60+CAST(substr(scheduled_time,4,2) AS INTEGER)+duration_minutes endMin
                FROM sessions WHERE status='scheduled' AND channel='in_person' AND is_demo=0 AND is_internal=0",
            'C289'=>"SELECT id,version,visit_code code,id visit_ref FROM visits WHERE status='signed_in' AND expected_checkout_at<>'' AND is_demo=0 AND is_internal=0",
            'C297'=>"SELECT b.id,b.version,b.booking_code code,b.opening_id slot_ref,b.id booking_ref,o.version openingVersion,f.version offerVersion FROM bookings b
                JOIN openings o ON o.id=b.opening_id AND o.booked_booking_id=b.id AND o.booked_offer_id=b.offer_id
                JOIN offers f ON f.id=b.offer_id AND f.opening_id=o.id AND f.customer_id=b.customer_id
                WHERE b.status='booked' AND b.confirmed_at<>'' AND o.status='booked' AND f.status='accepted'
                AND b.is_demo=0 AND o.is_demo=0 AND f.is_demo=0 AND b.is_internal=0 AND o.is_internal=0 AND f.is_internal=0",
            'C445'=>"SELECT r.id,r.version,r.result_code||' / '||m.measure_code code,m.trial_id trial_token,
                m.version measureVersion,t.version trialVersion FROM results r JOIN measures m ON m.id=r.measure_id AND m.trial_id=r.trial_id
                JOIN trials t ON t.id=m.trial_id WHERE r.status='active' AND m.status='active' AND t.status='in_review' AND r.sample_size>=10
                AND r.is_demo=0 AND m.is_demo=0 AND t.is_demo=0 AND r.is_internal=0 AND m.is_internal=0 AND t.is_internal=0",
            'C212'=>"SELECT id,version,rehearsal_code code,class_id class_ref FROM rehearsals WHERE status='scheduled' AND class_id<>'' AND is_demo=0",
            'C216'=>"SELECT b.id,b.version,b.bus_code code,b.trip_id trip_ref,b.capacity seats,t.version tripVersion,t.trip_date day,t.depart_time starts,t.return_time ends
                FROM buses b JOIN trips t ON t.id=b.trip_id WHERE b.status='active' AND t.status='locked' AND b.is_demo=0 AND t.is_demo=0",
            'C131'=>"SELECT f.id,f.version,f.fitting_code code,o.gown_id subject,o.id order_ref,d.target_date due,o.version orderVersion,
                d.id deadline,d.updated_at deadlineUpdated FROM fittings f JOIN orders o ON o.id=f.order_id AND o.client_id=f.client_id
                JOIN deadlines d ON d.order_id=o.id AND d.client_id=o.client_id AND d.milestone_key=f.fitting_stage
                WHERE f.status='scheduled' AND f.is_impossible=0 AND o.status IN ('arrived_in_studio','in_fittings')
                AND d.status IN ('upcoming','on_track') AND f.is_demo=0 AND o.is_demo=0 AND d.is_demo=0",
            'C290'=>"SELECT id,version,trial_code code,id trial_ref,id subject FROM trials WHERE status='adopted' AND is_demo=0 AND is_internal=0",
            'C360'=>"SELECT p.id,p.version,p.pick_number code,o.version orderVersion FROM picks p JOIN orders o ON o.id=p.order_id
                WHERE p.status='recorded' AND p.is_short=0 AND o.status='picked' AND p.is_demo=0 AND o.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM picks x WHERE x.order_id=o.id AND x.id<>p.id AND x.status='recorded' AND x.created_at>=p.created_at)",
            'C066'=>"SELECT m.id,m.version,m.miss_date code,m.id miss_ref,r.round_id route_ref,r.version runVersion
                FROM misses m JOIN runs r ON r.id=m.run_id WHERE m.resolution='pending' AND m.resolved_at IS NULL AND r.status='dispatched'
                AND m.is_demo=0 AND r.is_demo=0",
            'C172'=>"SELECT id,version,exception_code code,stop_id stop_ref FROM exceptions
                WHERE status='recorded' AND resolution_status='open' AND is_demo=0",
            'C201'=>"SELECT id,version,request_code code,id case_token FROM requests WHERE status IN ('logged','checks_in_progress')
                AND active_decision_id='' AND released_at='' AND is_demo=0",
            'C242'=>"SELECT id,version,'Issued snapshot' code FROM venue_snapshots WHERE status='issued' AND is_demo=0
                AND rowid=(SELECT MAX(rowid) FROM venue_snapshots WHERE is_demo=0)",
            'C274'=>"SELECT id,version,matter_code code,id matter_token FROM matters
                WHERE status='open' AND ethical_wall_active=0 AND conflict_clearance_ref<>'' AND is_demo=0",
            'C279'=>"SELECT id,version,release_code code,interest_id deal_token,id release_ref FROM releases
                WHERE status='active' AND is_demo=0 AND is_internal=0",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
    }

    private static function target(string $id,array $from): array
    {
        return match ($id) {
            'C065'=>["SELECT id,version,vehicle_code code FROM vehicles WHERE status='active'",[]],
            'C082'=>["SELECT id,version,event_code code FROM events WHERE status='open' AND event_date=? AND is_demo=0",[$from['day']]],
            'C169'=>["SELECT id,version,room_code code FROM rooms WHERE status='available' AND clean_status='clean' AND is_demo=0",[]],
            'C188'=>["SELECT id,version,enclosure_code code FROM enclosures
                WHERE status='active' AND turnover_status='clean_available' AND species=? AND is_demo=0",[$from['species']]],
            'C197','C278'=>["SELECT r.id,r.version,r.room_code code FROM rooms r WHERE r.status='available' AND r.is_demo=0
                AND CAST(? AS INTEGER)<=1440 AND NOT EXISTS (SELECT 1 FROM bookings b WHERE b.room_id=r.id AND b.booking_date=?
                AND b.status IN ('confirmed','checked_in') AND b.start_min<? AND b.end_min>?)",
                [$from['endMin'],$from['day'],$from['endMin'],$from['startMin']]],
            'C233'=>["SELECT id,version,slot_code code FROM slots WHERE status='scheduled' AND broadcast_date=? AND start_time>=?
                AND end_time<=? AND end_time>start_time AND is_demo=0",[$from['day'],$from['starts'],$from['ends']]],
            'C289'=>["SELECT id,version,bay_code code FROM bays WHERE status='active' AND bay_type='visitor'
                AND COALESCE(active_permit_id,'')='' AND is_demo=0",[]],
            'C297'=>["SELECT id,version,station_code code FROM stations WHERE status='active' AND is_demo=0",[]],
            'C445'=>["SELECT id,version,meeting_code code FROM meetings WHERE status='draft' AND is_demo=0",[]],
            'C212'=>["SELECT id,version,space_code code FROM spaces WHERE status='active' AND is_demo=0",[]],
            'C216'=>["SELECT v.id,v.version,v.vehicle_code code FROM vehicles v WHERE v.status='active' AND v.physical_status='available'
                AND v.seat_capacity>=? AND v.is_demo=0 AND v.is_internal=0 AND COALESCE(v.active_booking_id,'')=''
                AND NOT EXISTS (SELECT 1 FROM bookings b WHERE b.vehicle_id=v.id AND b.booking_date=?
                AND b.status NOT IN ('cancelled','returned','archived') AND b.start_time<? AND b.end_time>?)",
                [$from['seats'],$from['day'],$from['ends'],$from['starts']]],
            'C131'=>["SELECT id,version,garment_code code FROM garments
                WHERE status='awaiting_fitting' AND due_date=? AND garment_type='bridal' AND is_demo=0",[$from['due']]],
            'C290'=>["SELECT t.id,t.version,t.template_code code,v.id publication,v.version publicationVersion
                FROM templates t JOIN versions v ON v.id=t.active_version_id AND v.template_id=t.id WHERE t.status='active'
                AND v.status='published' AND v.is_locked=1 AND t.is_demo=0 AND v.is_demo=0 AND t.is_internal=0 AND v.is_internal=0",[]],
            'C360'=>["SELECT CAST(id AS TEXT) id,version,consignment_code code FROM consignments WHERE status IN ('booked','assigned') AND is_demo=0",[]],
            'C066','C172'=>["SELECT id,version,thread_code code FROM threads WHERE status='unassigned' AND is_demo=0",[]],
            'C201','C279'=>["SELECT id,version,project_code code FROM projects WHERE status='active' AND is_internal=0 AND is_demo=0",[]],
            'C242'=>["SELECT id,version,booking_ref code FROM dining_groups WHERE status='open' AND is_demo=0",[]],
            'C274'=>["SELECT id,version,client_code code FROM clients WHERE status='active' AND is_internal=0 AND is_demo=0",[]],
            default=>throw new PolicyFailure('unknown_contract',422),
        };
    }

    private static function selection(string $id,array $r): array
    {
        $binding=hash_hmac('sha256',MiningContract::canonical([$id,$r]),MiningContract::epoch());
        $code=$r['code'].($id==='C066'?' / '.substr($binding,0,8):'');
        return ['id'=>$r['id'],'version'=>$r['version'],'code'=>$code,'binding'=>$binding]
            +array_intersect_key($r,array_flip(['day','startMin','endMin','starts','ends','seats','due','species']));
    }

    public static function rows(PDO $db,string $id,bool $source,string $key,bool $exact=false,?array $from=null): array
    {
        PolicyFailure::check(ServiceInbox::supports($id) && ($source || $from!==null),'missing_mapping',409);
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
