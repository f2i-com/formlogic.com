<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/** Source evidence only. The receiving app remains responsible for availability and any final action. */
final class RequestEvidence extends ReviewedReader
{
    use EvidenceReview;

    private const PLANS=[
        'C065'=>"SELECT container_id container_ref, from_location_id collection_ref, to_location_id delivery_ref, scheduled_date move_date
            FROM moves WHERE id=? AND version=? AND status='scheduled' AND from_location_id<>to_location_id AND is_demo=0",
        'C082'=>"SELECT w.ride_id ride_ref, w.id wave_ref, r.ride_date day, w.departure_time starts, w.capacity capacity_count
            FROM waves w JOIN rides r ON r.id=w.ride_id WHERE w.id=? AND w.version=? AND w.status='open'
            AND r.status='published' AND w.is_demo=0 AND r.is_demo=0",
        'C105'=>"SELECT id voucher_ref, party_adults+party_children party_count, preferred_start_date first_day, preferred_end_date last_day
            FROM vouchers WHERE id=? AND version=? AND status='pending_operator_confirmation' AND party_adults>=0
            AND party_children>=0 AND preferred_start_date<=preferred_end_date AND preferred_end_date<=expiry_date AND is_demo=0",
        'C169'=>"SELECT a.employee_id worker_ref, s.id swing_ref, s.shift_date day, s.start_time starts, s.end_time ends
            FROM assignments a JOIN shifts s ON s.id=a.shift_id AND a.employee_id=s.assigned_employee_id
            WHERE a.id=? AND a.version=? AND a.status='active' AND s.status='published' AND s.is_internal=0 AND a.is_demo=0 AND s.is_demo=0",
        'C177'=>"SELECT site_id site_ref, tree_id tree_ref, id request_ref, priority priority_code FROM requests
            WHERE id=? AND version=? AND status='approved' AND approved_date<>'' AND approved_by<>'' AND is_demo=0",
        'C188'=>"SELECT pet_id pet_ref, journey_id journey_ref, acknowledged_at handover_at FROM handovers
            WHERE id=? AND version=? AND status='acknowledged' AND acknowledged_at<>'' AND is_demo=0",
        'C197'=>"SELECT id booking_ref, session_date day, start_time starts, end_time ends, end_min-start_min duration_min
            FROM bookings WHERE id=? AND version=? AND mode='on_site' AND status='accepted' AND accepted_at<>'' AND is_demo=0",
        'C203'=>"SELECT appointment_date day, start_time starts, end_time ends, duration_min FROM appointments
            WHERE id=? AND version=? AND status='booked' AND is_demo=0",
        'C233'=>"SELECT a.volunteer_id volunteer_ref, a.shift_id shift_ref, a.shift_date day, s.start_time starts, s.end_time ends
            FROM assignments a JOIN shifts s ON s.id=a.shift_id AND s.site_id=a.site_id AND s.shift_date=a.shift_date
            WHERE a.id=? AND a.version=? AND a.status='confirmed' AND s.status='published' AND s.published_at<>''
            AND s.start_min=a.start_min AND s.end_min=a.end_min AND a.is_demo=0 AND s.is_demo=0",
        'C278'=>"SELECT id session_token, scheduled_date day, scheduled_time starts, duration_minutes minutes
            FROM sessions WHERE id=? AND version=? AND status='scheduled' AND channel='in_person' AND is_internal=0 AND is_demo=0",
        'C280'=>"SELECT id order_ref, room_id room_ref, product_id item_ref, expected_delivery_date delivery_date FROM orders
            WHERE id=? AND version=? AND status='ordered' AND expected_delivery_date<>'' AND is_internal=0 AND is_demo=0",
        'C289'=>"SELECT id visit_ref, signed_in_at start_at, expected_checkout_at end_at FROM visits
            WHERE id=? AND version=? AND status='signed_in' AND expected_checkout_at<>'' AND is_internal=0 AND is_demo=0",
        'C297'=>"SELECT b.opening_id slot_ref, b.id booking_ref, b.slot_date day, b.start_time starts
            FROM bookings b JOIN openings o ON o.id=b.opening_id AND o.booked_booking_id=b.id AND o.booked_offer_id=b.offer_id
            JOIN offers f ON f.id=b.offer_id AND f.opening_id=o.id AND f.customer_id=b.customer_id
            WHERE b.id=? AND b.version=? AND b.status='booked' AND b.confirmed_at<>'' AND f.status='accepted'
            AND o.status='booked' AND o.slot_date=b.slot_date AND o.start_time=b.start_time AND o.end_time=b.end_time
            AND b.is_demo=0 AND o.is_demo=0 AND f.is_demo=0 AND b.is_internal=0 AND f.is_internal=0 AND o.is_internal=0",
        'C313'=>"SELECT s.room_id room_ref, f.finish_code, s.id revision_ref FROM selections s JOIN finishes f ON f.id=s.finish_id JOIN estimates e ON e.id=s.estimate_id
            WHERE s.id=? AND s.version=? AND s.approval_status='approved' AND s.approved_at<>'' AND s.revision_no>0
            AND e.status IN ('approved','in_progress') AND e.approved_version_no>0 AND e.is_demo=0
            AND json_valid(s.last_approved_snapshot_json) AND json_extract(s.last_approved_snapshot_json,'$.finish_id')=s.finish_id
            AND json_extract(s.last_approved_snapshot_json,'$.version_no')=e.approved_version_no AND f.active=1 AND s.is_demo=0 AND f.is_demo=0",
        'C334'=>"SELECT l.premises_id premises_ref, t.id task_ref, t.due_date FROM tasks t JOIN leases l ON l.id=t.lease_id
            WHERE t.id=? AND t.version=? AND t.status='open' AND t.due_date<>'' AND l.status='active' AND t.is_demo=0 AND l.is_demo=0",
        'C340'=>"SELECT vessel_id vessel_ref, sailing_date day, departure_time starts, return_time ends FROM sailings
            WHERE id=? AND version=? AND status='open' AND weather_status='clear' AND is_demo=0",
        'C445'=>"SELECT m.trial_id trial_token, m.measure_code FROM results r JOIN measures m ON m.id=r.measure_id AND m.trial_id=r.trial_id
            JOIN trials t ON t.id=m.trial_id WHERE r.id=? AND r.version=? AND r.status='active' AND m.status='active'
            AND t.status='in_review' AND r.sample_size>=10 AND r.is_demo=0 AND m.is_demo=0 AND t.is_demo=0
            AND r.is_internal=0 AND m.is_internal=0 AND t.is_internal=0",
    ];

    private const LOCAL=[
        'C105'=>['departure_ref',"SELECT id FROM departures WHERE id=? AND version=? AND status='scheduled' AND departure_date BETWEEN ? AND ? AND is_demo=0"],
        'C197'=>['room_ref',"SELECT id FROM rooms WHERE id=? AND version=? AND status='available' AND is_demo=0"],
        'C203'=>['station_ref',"SELECT id FROM spaces WHERE id=? AND version=? AND space_type='nail_station' AND status='active' AND is_demo=0"],
        'C278'=>['room_ref',"SELECT id FROM rooms WHERE id=? AND version=? AND status='available' AND is_demo=0"],
        'C289'=>['bay_ref',"SELECT id FROM bays WHERE id=? AND version=? AND bay_type='visitor' AND status='active' AND is_demo=0"],
    ];

    protected function evidence(string $id,string $op,array $c,array $fields): array
    {
        $entry=$this->verifyContext($id,$op,$c,$fields);
        PolicyFailure::check(isset(self::PLANS[$id]),'request_unavailable',409);
        PolicyFailure::check(($c['release_record']??null)===$c['record'] && ($c['release_version']??null)===$c['version']
            && ($c['release_confirmed']??false)===true,'stale_record',409);
        $row=$this->snapshot($c['source_install'],static fn(PDO $db)=>self::one($db,self::PLANS[$id],[$c['record'],$c['version']]));
        if (($c['hostBindings']??null) instanceof RequestBindings) $c=$c['hostBindings']->bind($c,$row);
        $local=$values=$bindings=[];
        if (isset(self::LOCAL[$id])) {
            [$key,$sql]=self::LOCAL[$id];
            $m=$local[$key]=self::mapping($c,$key);
            $args=[$m['value'],$m['revision']];
            if ($id==='C105') $args=[...$args,$row['first_day'],$row['last_day']];
            $this->snapshot($c['destination_install'],static fn(PDO $db)=>self::one($db,$sql,$args,'missing_mapping'));
        }
        if (isset($row['day'])) {
            $start=self::clock($row['day'],$row['starts'],$c);
            $row['start_at']=self::instant($start);
            if (isset($row['minutes'])) {
                PolicyFailure::check(is_int($row['minutes']) && $row['minutes']>0 && $row['minutes']<=1440,'invalid_duration',409);
                $row['end_at']=self::instant($start->setTimestamp($start->getTimestamp()+60*$row['minutes']));
            } elseif (isset($row['ends'])) {
                $end=$row['ends']==='24:00' ? self::clock($start->modify('+1 day')->format('Y-m-d'),'00:00',$c)
                    : self::clock($row['day'],$row['ends'],$c);
                PolicyFailure::check($end>$start && (!isset($row['duration_min']) ||
                    ($end->getTimestamp()-$start->getTimestamp())===60*$row['duration_min']),'invalid_window',409);
                $row['end_at']=self::instant($end);
            }
        }
        $private=in_array('private',$entry['policies'],true);
        foreach ($fields as $key) {
            if (isset($local[$key])) {
                $bindings[$key]=['origin'=>'local','class'=>'document'];
                continue;
            }
            $v=$row[$key]??null;
            if (str_ends_with($key,'_ref') || str_ends_with($key,'_token')) {
                PolicyFailure::check($v!==null && $v!=='','missing_mapping',409);
                $subject=$key.':'.$v.($key==='revision_ref'?':'.$c['version']:'');
                $v=self::alias($c,$key,$subject);
                $b=$c['alias_bindings'][$key];
                PolicyFailure::check(($b['active']??null)===true && is_int($b['expires_at']??null)
                    && $b['expires_at']>time() && preg_match('/^[a-zA-Z0-9_-]{22,128}$/D',$v)===1,'missing_mapping',409);
                foreach (['purpose','source_install','destination_install','source_site','source_business'] as $scope) {
                    PolicyFailure::check(isset($c[$scope]) && ($b[$scope]??null)===$c[$scope],'missing_mapping',409);
                }
                $def=$private?['class'=>'alias']:['class'=>'document'];
                if ($private && str_ends_with($key,'_ref')) $def['as_alias']=true;
            } elseif (str_ends_with($key,'_at')) {
                $def=['class'=>in_array('end_at',$fields,true)?'window':'instant'];
                if (is_string($v)) $v=['value'=>$v,'zone'=>'UTC'];
            } elseif (str_ends_with($key,'_date')) {
                $def=['class'=>'date'];
            } elseif (str_ends_with($key,'_code')) {
                $def=['class'=>'status','values'=>$c['codes'][$key]??[]];
            } elseif ($key==='duration_min') {
                $def=['class'=>'duration','min'=>1,'max'=>1440];
            } else {
                $def=['class'=>'aggregate','min'=>1,'max'=>10000];
            }
            $bindings[$key]=['origin'=>'source']+$def;
            $values[$key]=$v;
        }
        $contract=FieldContract::fromDesign($entry,RouteCatalogue::types(),$bindings,$fields);
        return [$contract,$values,$local];
    }
}
