<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/** Preview a session request. Availability is a point-in-time observation, never a hold. */
final class SessionEvidence extends ReviewedReader
{
    use EvidenceReview;

    private const PLANS=[
        'C102'=>"SELECT s.retreat_id retreat_ref,s.session_date day,s.start_time,s.end_time
            FROM sessions s JOIN retreats r ON r.id=s.retreat_id
            WHERE s.id=? AND s.version=? AND s.status='scheduled' AND r.status='active' AND r.is_demo=0 AND s.is_demo=0",
        'C212'=>"SELECT class_id class_ref,rehearsal_date day,start_time,end_time
            FROM rehearsals WHERE id=? AND version=? AND status='scheduled' AND class_id<>'' AND is_demo=0",
        'C216'=>"SELECT b.trip_id trip_ref,b.capacity seat_count,t.trip_date day,t.depart_time start_time,t.return_time end_time
            FROM buses b JOIN trips t ON t.id=b.trip_id WHERE b.id=? AND b.version=? AND b.status='active'
            AND t.status='locked' AND t.version=? AND b.is_demo=0 AND t.is_demo=0",
        'C223'=>"SELECT court_id court_ref,id booking_ref,booking_date day,start_time,end_time,start_min,end_min
            FROM bookings WHERE id=? AND version=? AND status='confirmed' AND is_demo=0",
        'C333'=>"SELECT booking_date day,start_time,end_time,duration_minutes
            FROM bookings WHERE id=? AND version=? AND status='confirmed' AND is_demo=0",
        'C339'=>"SELECT id departure_ref,departure_date day,start_time,end_time
            FROM departures WHERE id=? AND version=? AND status='scheduled' AND is_demo=0",
    ];

    protected function evidence(string $id,string $op,array $c,array $fields): array
    {
        $entry=$this->verifyContext($id,$op,$c,$fields);
        PolicyFailure::check(isset(self::PLANS[$id]),'session_unavailable',409);
        PolicyFailure::check(($c['mapped_record']??null)===$c['record'] && ($c['mapped_version']??null)===$c['version']
            && ($c['destination_zone']??null)===($c['zone']??null),'missing_mapping',409);
        $args=[$c['record'],$c['version']];
        if ($id==='C216') {
            PolicyFailure::check(is_int($c['trip_version']??null) && $c['trip_version']>0,'stale_record',409);
            $args[]=$c['trip_version'];
        }
        $row=$this->snapshot($c['source_install'],static fn(PDO $db)=>self::one($db,self::PLANS[$id],$args));
        if (($c['hostBindings']??null) instanceof RequestBindings) $c=$c['hostBindings']->bind($c,$row);
        foreach (['day','start_time','end_time'] as $field) {
            PolicyFailure::check(is_string($row[$field]??null),'invalid_window',409);
        }
        $start=self::clock($row['day'],$row['start_time'],$c);
        $end=$row['end_time']==='24:00'
            ? self::clock($start->modify('+1 day')->format('Y-m-d'),'00:00',$c)
            : self::clock($row['day'],$row['end_time'],$c);
        $from=(int)$start->format('H')*60+(int)$start->format('i');
        $to=$row['end_time']==='24:00' ? 1440 : (int)$end->format('H')*60+(int)$end->format('i');
        PolicyFailure::check($to>$from && $end>$start
            && ($id!=='C223' || ($row['start_min']===$from && $row['end_min']===$to))
            && ($id!=='C333' || $end->getTimestamp()-$start->getTimestamp()===$row['duration_minutes']*60),
            'invalid_window',409);
        $local=[];
        if ($entry['destination']==='FL-188') {
            $m=self::mapping($c,'space_ref');
            $this->snapshot($c['destination_install'],static fn(PDO $db)=>self::one($db,
                "SELECT p.id FROM spaces p WHERE p.id=? AND p.version=? AND p.status='active' AND p.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM sessions x WHERE x.space_id=p.id AND x.session_date=? AND x.is_demo=0
                    AND x.status<>'cancelled' AND x.start_min<? AND x.end_min>?)
                AND NOT EXISTS (SELECT 1 FROM closures x WHERE (x.space_id=p.id OR COALESCE(x.space_id,'')='')
                    AND x.closure_date=? AND x.status='active' AND x.is_demo=0 AND x.start_min<? AND x.end_min>?)",
                [$m['value'],$m['revision'],$row['day'],$to,$from,$row['day'],$to,$from],'space_unavailable'));
            if ($id!=='C223') $local['space_ref']=$m;
        } elseif ($id==='C339') {
            $m=self::mapping($c,'role_ref');
            $this->snapshot($c['destination_install'],static fn(PDO $db)=>self::one($db,
                "SELECT id FROM skills WHERE id=? AND version=? AND category='role' AND status='active' AND is_demo=0",
                [$m['value'],$m['revision']],'missing_mapping'));
            $local['role_ref']=$m;
        }
        $bindings=$payload=[];
        foreach ($fields as $key) {
            if (isset($local[$key])) {
                $bindings[$key]=['origin'=>'local','class'=>'document'];
            } elseif (str_ends_with($key,'_at')) {
                $bindings[$key]=['origin'=>'source','class'=>'window'];
                $payload[$key]=self::instant($key==='start_at'?$start:$end);
            } elseif ($key==='seat_count') {
                // Requested seats for one coach. Only the destination can determine free capacity.
                $bindings[$key]=['origin'=>'source','class'=>'aggregate','min'=>1,'max'=>150];
                $payload[$key]=$row[$key];
            } else {
                PolicyFailure::check(isset($row[$key]) && $row[$key]!=='','missing_mapping',409);
                $bindings[$key]=['origin'=>'source']+(in_array('private',$entry['policies'],true)
                    ? ['class'=>'alias','as_alias'=>true] : ['class'=>'document']);
                $payload[$key]=self::alias($c,$key,$key.':'.$row[$key]);
            }
        }
        $contract=FieldContract::fromDesign($entry,RouteCatalogue::types(),$bindings,$fields);
        return [$contract,$payload,$local];
    }
}
