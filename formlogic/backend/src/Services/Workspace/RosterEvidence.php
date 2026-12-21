<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/**
 * Only named roster reviewers may see released scheduling evidence. The role
 * is a receiving-side crosswalk. No employee, licence or attendance mutation.
 */
final class RosterEvidence extends ReviewedReader
{
    use EvidenceReview;

    private const PLANS = [
        'C024'=>"SELECT s.id,s.version,s.id code,c.id cycle_ref, s.scheduled_date service_date, p.estimated_minutes duration_min
            FROM stops s JOIN cycles c ON c.id=s.cycle_id AND s.property_id=c.property_id
            JOIN services p ON p.id=c.service_id AND p.id=s.service_id
            WHERE s.status IN ('scheduled','rescheduled')
                AND c.status='active' AND p.active=1 AND c.is_demo=0 AND p.is_demo=0 AND s.is_demo=0",
        'C204'=>"SELECT s.id,s.version,s.session_code code,e.id event_ref, e.event_date day, s.start_min first_min, s.end_min last_min, s.duration_min minutes
            FROM sessions s JOIN events e ON e.id=s.event_id WHERE e.status='confirmed' AND s.status='scheduled' AND e.is_demo=0 AND s.is_demo=0",
        'C217'=>"SELECT s.id,s.version,s.duty_code code,s.session_id session_ref, s.room_id room_ref, s.duty_date day,
            s.start_min first_min, s.end_min last_min FROM duties s JOIN sessions x ON x.id=s.session_id
            WHERE s.status='assigned' AND x.status='locked'
            AND x.exam_date=s.duty_date AND s.room_id IS NOT NULL AND s.is_demo=0 AND x.is_demo=0",
        'C245'=>"SELECT s.id,s.version,s.call_code code,s.production_id production_ref, s.call_date day, s.call_time first_time, s.duration_min minutes
            FROM calls s JOIN editions e ON e.id=s.edition_id AND e.production_id=s.production_id
            WHERE s.status='scheduled' AND e.status='issued'
            AND s.ack_status='acknowledged' AND s.is_demo=0 AND e.is_demo=0",
        'C284'=>"SELECT s.id,s.version,s.placement_code code,s.worker_id worker_ref, s.site_id site_ref, s.shift_date day,
            s.start_time first_time, s.end_time last_time, s.shift_minutes minutes FROM placements s
            JOIN offers o ON o.id=s.offer_id AND o.request_id=s.request_id AND o.worker_id=s.worker_id AND o.site_id=s.site_id
            WHERE s.status='confirmed' AND s.is_internal=0 AND o.status='accepted' AND o.is_internal=0
            AND s.is_demo=0 AND o.is_demo=0",
        'C420'=>"SELECT s.id,s.version,s.booking_code code,s.id booking_ref, s.party_date day, s.start_min-s.setup_mins first_min,
            s.end_min+s.packdown_mins last_min FROM bookings s WHERE s.status='confirmed' AND s.confirmed_at<>'' AND s.is_demo=0",
        'C423'=>"SELECT s.id,s.version,s.session_code code,s.room_id room_ref, s.session_date day, s.start_min first_min, s.end_min last_min,
            s.duration_min minutes FROM sessions s WHERE s.status='booked' AND s.is_demo=0",
        'C441'=>"SELECT s.id,s.version,s.meeting_code code,s.scheduled_date day, s.scheduled_time first_time, s.duration_mins minutes
            FROM meetings s WHERE s.status='scheduled' AND s.is_internal=0 AND s.is_demo=0",
    ];

    /** The picker and the subsequent decision use exactly the same eligibility predicate. */
    public static function selection(string $id): string
    {
        return self::PLANS[$id]??throw new PolicyFailure('schedule_unavailable',409);
    }

    protected function evidence(string $id,string $op,array $c,array $fields): array
    {
        $entry=$this->verifyContext($id,$op,$c,$fields);
        PolicyFailure::check(isset(self::PLANS[$id]),'schedule_unavailable',409);
        $map=self::mapping($c,'role_ref');
        PolicyFailure::check(($c['mapped_record'] ?? null)===$c['record'] && ($c['mapped_version'] ?? null)===$c['version'],
            'missing_mapping',409);
        $this->snapshot($c['destination_install'],static fn(PDO $db)=>self::one($db,
            "SELECT id FROM roles WHERE id=? AND version=? AND status='active' AND is_demo=0",
            [$map['value'],$map['revision']],'missing_mapping'));
        $row=$this->snapshot($c['source_install'],static fn(PDO $db)=>self::one($db,self::selection($id)." AND s.id=? AND s.version=?",[$c['record'],$c['version']]));
        $bindings=['role_ref'=>['origin'=>'local','class'=>'document']];
        $payload=[];
        if ($id==='C024') {
            $payload=['service_date'=>$row['service_date'],'duration_min'=>$row['duration_min']];
            $bindings['service_date']=['origin'=>'source','class'=>'date'];
            $bindings['duration_min']=['origin'=>'source','class'=>'duration','min'=>1,'max'=>1440];
        } else {
            $payload=self::window($row,$c);
            $bindings['start_at']=$bindings['end_at']=['origin'=>'source','class'=>'window'];
        }
        foreach ($fields as $key) {
            if ($key==='role_ref' || !str_ends_with($key,'_ref')) continue;
            PolicyFailure::check(isset($row[$key]) && $row[$key]!=='','missing_mapping',409);
            $payload[$key]=self::alias($c,$key,$key.':'.$row[$key]);
            $bindings[$key]=['origin'=>'source','class'=>'alias','as_alias'=>true];
        }
        $contract=FieldContract::fromDesign($entry,RouteCatalogue::types(),$bindings,$fields);
        return [$contract,$payload,['role_ref'=>$map]];
    }

    private static function window(array $row,array $c): array
    {
        $day=$row['day'];
        foreach (['first','last'] as $key) {
            if (array_key_exists($key.'_min',$row)) {
                $m=$row[$key.'_min'];
                PolicyFailure::check(is_int($m) && $m>=0 && $m<=($key==='last'?1440:1439),'invalid_window',409);
                $row[$key.'_time']=sprintf('%02d:%02d',intdiv($m,60),$m%60);
            }
        }
        $start=self::clock($day,$row['first_time'],$c);
        if (isset($row['last_time'])) {
            $end=$row['last_time']==='24:00'
                ? self::clock($start->modify('+1 day')->format('Y-m-d'),'00:00',$c)
                : self::clock($day,$row['last_time'],$c);
        } else {
            $mins=$row['minutes']??0;
            PolicyFailure::check(is_int($mins) && $mins>=1 && $mins<=1440,'invalid_duration',409);
            $end=$start->setTimestamp($start->getTimestamp()+60*$mins);
        }
        if (isset($row['minutes'])) {
            PolicyFailure::check($end->getTimestamp()-$start->getTimestamp()===60*$row['minutes'],'invalid_window',409);
        }
        return ['start_at'=>self::instant($start),'end_at'=>self::instant($end)];
    }
}
