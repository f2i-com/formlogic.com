<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/**
 * Privacy-preserving FL-245 previews. Never books, publishes an opening,
 * contacts a customer or changes the calendar. A recent host-verified
 * source release and a live guest check are both required for each read.
 */
final class VacancyReader extends ReviewedReader
{
    public function read(string $id,string $op,array $c,array $selected): array
    {
        $entry=$this->verifyContext($id,$op,$c,$selected);
        PolicyFailure::check($entry['destination']==='FL-245' && in_array('vacancy',$entry['policies'],true),'unknown_contract',422);
        $r=$this->snapshot($c['source_install'],static fn(PDO $db)=>self::release($db,$id,$c));
        $service=self::mapping($c,'service');
        $release=$c['calendar_release']??null;
        // Independently confirmed by the source authority. Duration must be
        // explicit even for fitting calendars that store only a start time.
        PolicyFailure::check(is_array($release) && is_int($release['minutes']??null)
            && $release['minutes']>=10 && $release['minutes']<=480,'release_required',409);
        foreach (['route'=>$id,'source'=>$c['source_install'],'destination'=>$c['destination_install'],
            'record'=>$c['record'],'version'=>$c['version'],'subject'=>$r['subject'],'day'=>$r['day'],
            'start'=>$r['start'],'minutes'=>$r['minutes']??$release['minutes'],'zone'=>$c['zone']??null,
            'service'=>$service['value'],'revision'=>$service['revision'],'capacity'=>$r['capacity']??1,
            'expires_at'=>$c['capacity_expires_at']] as $field=>$expected) {
            PolicyFailure::check(($release[$field]??null)===$expected,'stale_release',409);
        }
        $minutes=$release['minutes'];
        $start=self::clock($r['day'],$r['start'],$c);
        $end=$start->setTimestamp($start->getTimestamp()+60*$minutes);
        PolicyFailure::check($c['capacity_expires_at']<=time()+300 && $c['capacity_expires_at']<$start->getTimestamp()
            && $c['free_capacity']===($r['capacity']??1) && $end->format('Y-m-d')===$r['day']
            && $start->getOffset()===$end->getOffset(),'capacity_unavailable',409);
        $target=$this->snapshot($c['destination_install'],static fn(PDO $db)=>self::one($db,
            "SELECT service_code FROM services s WHERE id=? AND version=? AND status='active' AND is_demo=0 AND duration_minutes=?
                AND NOT EXISTS (SELECT 1 FROM openings o WHERE o.service_id=s.id AND o.slot_date=?
                    AND o.status IN ('open','offers_sent','booked') AND o.start_time<? AND ?<o.end_time)",
            [$service['value'],$service['revision'],$minutes,$r['day'],$end->format('H:i'),$r['start']],'capacity_unavailable'));
        $local=$bindings=$facts=[];
        foreach ($selected as $key) {
            if ($key==='service_code') {
                $code=$target['service_code'];
                PolicyFailure::check(($c['approved_code']??null)===$code,'missing_mapping',409);
                $bindings[$key]=['class'=>'service','origin'=>'local','values'=>[$code]];
                $local[$key]=['value'=>$code,'revision'=>$service['revision'],'authority'=>$service['authority']];
            } elseif ($key==='duration_min' || $key==='capacity_count') {
                $duration=$key==='duration_min';
                $bindings[$key]=['class'=>$duration?'duration':'capacity','origin'=>'source','min'=>1,'max'=>$duration?480:1000];
                $facts[$key]=$duration?$minutes:$r['capacity'];
            } elseif ($key==='start_at' || $key==='window_at') {
                $bindings[$key]=['class'=>'instant','origin'=>'source'];
                $facts[$key]=self::instant($start);
            } else {
                PolicyFailure::check(in_array($key,['level_ref','slot_ref','resource_ref','room_ref','chair_ref','route_ref'],true),'unknown_contract',422);
                $bindings[$key]=['class'=>'alias','origin'=>'source','as_alias'=>true];
                $facts[$key]=self::alias($c,$key,$r['subject']);
            }
        }
        $route=FieldContract::fromDesign($entry,RouteCatalogue::types(),$bindings,$selected);
        return RoutePolicy::project($route,$op,$c,$selected,$facts,$local)['source'];
    }

    private static function timeOfDay(mixed $minutes): string
    {
        PolicyFailure::check(is_int($minutes) && $minutes>=0 && $minutes<1440,'invalid_window',409);
        return sprintf('%02d:%02d',intdiv($minutes,60),$minutes%60);
    }

    private static function release(PDO $db,string $id,array $c): array
    {
        $args=[$c['record'],$c['version']];
        if (in_array($id,['C225','C407'],true)) return self::classPlace($db,$id,$c);
        if ($id==='C186') return self::routeWindow($db,$args,$c);
        if ($id==='C391') {
            PolicyFailure::check(is_string($c['occurrence']??null) && is_int($c['occurrence_version']??null),'stale_record',409);
            $args[]=$c['occurrence'];
            $args[]=$c['occurrence_version'];
        }
        $sql=match($id) {
            // Both exclusive resources must be free throughout the original
            // contiguous booking. A bath gap alone cannot be offered.
            'C183'=>"SELECT a.groom_station_id AS subject,a.booking_date AS day,a.bath_start_min AS first_min,
                    a.groom_end_min AS last_min,a.bath_start_time AS start,a.groom_end_time AS finish
                FROM appointments a JOIN stations b ON b.id=a.bath_station_id AND b.station_type='bath'
                    JOIN stations g ON g.id=a.groom_station_id AND g.station_type='table'
                WHERE a.id=? AND a.version=? AND a.status='cancelled' AND a.is_demo=0 AND b.is_demo=0 AND g.is_demo=0
                  AND b.status='active' AND g.status='active' AND a.bath_start_min<a.bath_end_min
                  AND a.bath_end_min=a.groom_start_min AND a.groom_start_min<a.groom_end_min
                  AND NOT EXISTS (SELECT 1 FROM appointments x WHERE x.booking_date=a.booking_date AND x.status NOT IN ('cancelled','no_show')
                    AND ((x.bath_station_id=b.id AND x.bath_start_min<a.bath_end_min AND a.bath_start_min<x.bath_end_min)
                      OR (x.groom_start_min<a.groom_end_min AND a.groom_start_min<x.groom_end_min)))",
            'C205'=>"SELECT s.artist_id AS subject,s.session_date AS day,s.start_min AS first_min,s.end_min AS last_min,s.duration_min AS minutes
                FROM sessions s JOIN artists a ON a.id=s.artist_id WHERE s.id=? AND s.version=? AND s.status='cancelled'
                  AND a.status='active' AND s.is_demo=0 AND a.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM sessions x WHERE x.artist_id=a.id AND x.session_date=s.session_date
                    AND x.status='scheduled' AND x.start_min<s.end_min AND s.start_min<x.end_min)",
            // These fittings lack an end time. Only consider a released day
            // without any other bookings, plus an explicit signed-off span.
            'C206'=>"SELECT f.id AS subject,f.fitting_date AS day,f.fitting_time AS start FROM fittings f
                WHERE f.id=? AND f.version=? AND f.status='voided' AND f.voided_at<>'' AND f.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM fittings x WHERE x.fitting_date=f.fitting_date AND x.status='scheduled')",
            'C350'=>"SELECT f.id AS subject,f.fitting_date AS day,f.fitting_time AS start FROM fittings f
                WHERE f.id=? AND f.version=? AND f.status='cancelled' AND f.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM fittings x WHERE x.fitting_date=f.fitting_date AND x.status='scheduled')",
            // There is no stable therapist/room id. Require a wholly clear
            // booking day instead of matching people or rooms by name.
            'C208'=>"SELECT b.id AS subject,b.booking_date AS day,b.start_time AS start,b.duration_minutes AS minutes FROM bookings b
                WHERE b.id=? AND b.version=? AND b.status='cancelled' AND b.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM bookings x WHERE x.booking_date=b.booking_date AND x.status IN ('reserved','redeemed'))",
            'C307'=>"SELECT f.id AS subject,f.fitting_date AS day,f.start_time AS start,f.end_time AS finish FROM fittings f
                WHERE f.id=? AND f.version=? AND f.status='cancelled' AND f.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM fittings x WHERE x.fitting_date=f.fitting_date AND x.status='scheduled'
                    AND x.start_time<f.end_time AND f.start_time<x.end_time)",
            'C384'=>"SELECT g.id AS subject,s.session_date AS day,g.start_time AS start,g.day_of_week AS weekday
                FROM sessions s JOIN cohorts g ON g.id=s.cohort_id JOIN class_levels l ON l.id=g.class_level_id
                WHERE s.id=? AND s.version=? AND s.status='scheduled' AND g.status='active' AND l.status='active'
                  AND s.is_demo=0 AND g.is_demo=0 AND l.is_demo=0 AND s.session_date BETWEEN g.start_date AND g.end_date
                  AND EXISTS (SELECT 1 FROM enrolments e WHERE e.cohort_id=g.id AND e.status='withdrawn' AND e.is_demo=0)
                  AND (SELECT COUNT(*) FROM enrolments e WHERE e.cohort_id=g.id AND e.status IN ('enrolled','graduated')) < g.max_dogs",
            'C391'=>"SELECT b.room_id AS subject,b.booking_date AS day,b.start_min AS first_min,b.end_min AS last_min,s.day_of_week AS weekday
                FROM series s JOIN bookings b ON b.series_id=s.id AND s.room_id=b.room_id JOIN rooms r ON r.id=b.room_id
                WHERE s.id=? AND s.version=? AND b.id=? AND b.version=? AND b.status='released' AND b.released_at<>'' AND s.status='active'
                  AND r.status='available' AND s.is_demo=0 AND b.is_demo=0 AND r.is_demo=0
                  AND b.booking_date BETWEEN s.start_date AND s.end_date AND b.start_min=s.start_min AND b.end_min=s.end_min
                  AND s.default_resource_ids_json='[]' AND NOT EXISTS (SELECT 1 FROM booking_resources z WHERE z.booking_id=b.id)
                  AND NOT EXISTS (SELECT 1 FROM bookings x WHERE x.room_id=r.id AND x.booking_date=b.booking_date
                    AND x.status IN ('confirmed','checked_in','completed')
                    AND x.start_min<b.end_min+r.cleaning_turnaround_min AND b.start_min<x.end_min+r.cleaning_turnaround_min)",
            'C392'=>"SELECT a.chair_id AS subject,a.service_date AS day,a.start_time AS start,a.duration_minutes AS minutes
                FROM appointments a JOIN chairs r ON r.id=a.chair_id AND r.barber_id=a.barber_id JOIN barbers b ON b.id=a.barber_id
                WHERE a.id=? AND a.version=? AND a.status='cancelled' AND a.is_demo=0 AND r.is_demo=0 AND b.is_demo=0
                  AND r.status='available' AND b.status='active'
                  AND NOT EXISTS (SELECT 1 FROM tickets t WHERE t.service_date=a.service_date AND t.status IN ('queued','called','in_chair'))
                  AND NOT EXISTS (SELECT 1 FROM sessions s WHERE s.service_date=a.service_date AND s.status='in_progress'
                    AND (s.chair_id=r.id OR s.barber_id=b.id))
                  AND NOT EXISTS (SELECT 1 FROM appointments x WHERE x.service_date=a.service_date
                    AND x.status IN ('scheduled','checked_in','in_chair') AND (x.chair_id=r.id OR x.barber_id=b.id))",
            'C399'=>"SELECT l.vehicle_id AS subject,l.lesson_date AS day,l.start_time AS start,l.end_time AS finish,
                    l.start_min AS first_min,l.end_min AS last_min,l.planned_minutes AS minutes
                FROM lessons l JOIN vehicles v ON v.id=l.vehicle_id WHERE l.id=? AND l.version=? AND l.status='cancelled'
                  AND l.is_demo=0 AND v.is_demo=0 AND v.status='active'
                  AND NOT EXISTS (SELECT 1 FROM lessons x WHERE x.lesson_date=l.lesson_date AND x.status IN ('scheduled','completed')
                    AND x.start_min<l.end_min+MAX(x.travel_buffer_minutes,l.travel_buffer_minutes)
                    AND l.start_min<x.end_min+MAX(x.travel_buffer_minutes,l.travel_buffer_minutes))",
            'C412'=>"SELECT a.id AS subject,a.pickup_date AS day,a.pickup_window AS span,s.pickup_windows,s.pickup_days
                FROM appointments a JOIN settings s ON s.id=1 WHERE a.id=? AND a.version=? AND a.status='cancelled'
                  AND a.cancelled_at<>'' AND a.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM appointments x WHERE x.pickup_date=a.pickup_date AND x.status IN ('scheduled','packed','collected'))
                  AND NOT EXISTS (SELECT 1 FROM parcels p WHERE p.appointment_id=a.id AND p.pack_status<>'cancelled')",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
        $r=self::one($db,$sql,$args,'capacity_unavailable');
        if ($id==='C412') {
            $windows=json_decode($r['pickup_windows'],true);
            PolicyFailure::check(is_array($windows) && in_array($r['span'],$windows,true),'invalid_window',409);
            if (!preg_match('/^(\d\d:\d\d)[–-](\d\d:\d\d)$/uD',$r['span'],$times)) throw new PolicyFailure('invalid_window',409);
            [$r['start'],$r['finish']]=[$times[1],$times[2]];
        }
        if (isset($r['first_min'])) {
            $r['start']??=self::timeOfDay($r['first_min']);
            $r['finish']??=self::timeOfDay($r['last_min']);
            PolicyFailure::check($r['start']===self::timeOfDay($r['first_min']) && $r['finish']===self::timeOfDay($r['last_min']),
                'invalid_window',409);
        }
        $start=self::clock($r['day'],$r['start'],$c);
        if (isset($r['weekday'])) {
            $format=$id==='C391'?'N':'l';
            PolicyFailure::check($start->format($format)===(string)$r['weekday'],'invalid_window',409);
        }
        if (isset($r['pickup_days'])) {
            $days=json_decode($r['pickup_days'],true);
            PolicyFailure::check(is_array($days) && in_array($start->format('l'),$days,true),'invalid_window',409);
        }
        if (isset($r['finish'])) {
            $end=self::clock($r['day'],$r['finish'],$c);
            $minutes=intdiv($end->getTimestamp()-$start->getTimestamp(),60);
            PolicyFailure::check($minutes>0 && ($r['minutes']??$minutes)===$minutes,'invalid_window',409);
            $r['minutes']=$minutes;
        }
        return $r;
    }

    /** Only a calendar-confirmed extension after the final active stop is eligible.
     * FL-135 clears cancelled lines. Their old duration is never recoverable here.
     */
    private static function routeWindow(PDO $db,array $args,array $c): array
    {
        $r=self::one($db,"SELECT v.id AS subject,b.route_date AS day,v.water_tank_litres,
                (SELECT MAX(t.arrival_start_min+t.access_delay_minutes+COALESCE(
                    (SELECT SUM(x.duration_minutes) FROM bookings x WHERE x.stop_id=t.id AND x.status<>'cancelled'),0))
                    FROM stops t WHERE t.van_id=v.id AND t.route_date=b.route_date AND t.status<>'cancelled') AS finish,
                (SELECT COALESCE(SUM(y.water_litres),0) FROM bookings y
                    WHERE y.van_id=v.id AND y.route_date=b.route_date AND y.status<>'cancelled') AS used_litres,
                (SELECT MAX(k.start_min+k.duration_minutes) FROM breaks k
                    WHERE k.van_id=v.id AND k.route_date=b.route_date AND k.status<>'cancelled') AS break_end
            FROM bookings b JOIN vans v ON v.id=b.van_id
                JOIN stops s ON s.id=b.stop_id AND s.van_id=v.id AND s.route_date=b.route_date
            WHERE b.id=? AND b.version=? AND s.status='scheduled' AND b.status='scheduled' AND v.status='active'
              AND b.is_demo=0 AND s.is_demo=0 AND v.is_demo=0
              AND NOT EXISTS (SELECT 1 FROM stops o WHERE o.van_id=v.id AND o.route_date=b.route_date AND o.status<>'cancelled'
                  AND o.id<>s.id AND o.arrival_start_min>=s.arrival_start_min)",$args,'route_window_required');
        $release=$c['calendar_release']??null;
        foreach (['travel_minutes','minutes','available_until','required_litres'] as $key) {
            PolicyFailure::check(is_int($release[$key]??null) && $release[$key]>0 && $release[$key]<=1440,'route_window_required',409);
        }
        $start=$r['finish']+$release['travel_minutes'];
        PolicyFailure::check($r['break_end']<=$r['finish'] && $start+$release['minutes']<=$release['available_until']
            && $r['used_litres']+$release['required_litres']<=$r['water_tank_litres'],'capacity_unavailable',409);
        return $r+['start'=>self::timeOfDay($start)];
    }

    private static function classPlace(PDO $db,string $id,array $c): array
    {
        $day=$c['occurrence']??null;
        PolicyFailure::check(is_string($day),'invalid_window',409);
        $r=self::one($db,"SELECT g.id,g.level_id AS subject,g.day_of_week,g.start_time AS start,g.duration_min AS minutes,
                g.max_capacity-(SELECT COUNT(*) FROM bookings b WHERE b.class_id=g.id AND b.lesson_date=? AND b.status<>'cancelled') AS capacity
            FROM classes g JOIN levels l ON l.id=g.level_id
            WHERE g.status='active' AND l.status='active' AND l.is_demo=0 AND g.is_demo=0
                AND g.max_capacity<=l.max_lane_capacity AND ? BETWEEN g.term_start_date AND g.term_end_date AND ".
            ($id==='C225'
                ? "g.id=? AND g.version=? AND EXISTS (SELECT 1 FROM bookings b WHERE b.class_id=g.id
                    AND b.lesson_date=? AND b.status='cancelled' AND b.is_demo=0)"
                : "EXISTS (SELECT 1 FROM transfers t JOIN bookings b ON b.transfer_id=t.id AND b.learner_id=t.learner_id
                    JOIN classes n ON n.id=t.to_class_id AND n.id=b.class_id AND n.day_of_week=g.day_of_week
                    WHERE t.id=? AND t.version=? AND b.lesson_date=? AND b.lesson_date>=t.effective_date AND b.status='booked'
                      AND t.from_class_id=g.id AND b.transferred_from_class_id=g.id AND t.from_level_id=g.level_id
                      AND t.to_class_id<>g.id AND t.status='completed' AND t.moved_bookings_count>0
                      AND t.is_demo=0 AND n.is_demo=0 AND b.is_demo=0)"),
            [$day,$day,$c['record'],$c['version'],$day],'capacity_unavailable');
        $r['day']=$day;
        PolicyFailure::check(strtolower(self::clock($day,$r['start'],$c)->format('D'))===$r['day_of_week']
            && $r['capacity']>0,'capacity_unavailable',409);
        return $r;
    }
}
