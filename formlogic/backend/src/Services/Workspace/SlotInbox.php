<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use PDO;

/** Dates without times require a separate authorised slot. This is a request,
 * never a vehicle handover, lift, hold or reservation. */
final class SlotInbox extends ReviewedReader
{
    private const PACKS=[
        'FL-005'=>['fl-005-trailer-hire','business_name','2cc55ba291b6a61a213cd14534b3bf86eed1b062d0b6bd44e1a89b713536b22c'],
        'FL-031'=>['fl-031-removalist-quotes','business_name','b9756239588b44fef73df348ba43e445a10c8addd5218bb16c0bfe5f9757be3f'],
        'FL-048'=>['fl-048-boat-yard-haul-out','business_name','f3e84dd4033f15b4118edc2e15cf7e7651d746cf24097ebbd68a39e8e4c47716'],
        'FL-135'=>['fl-135-mobile-dog-wash-routes','business_name','d57df3a91cce98bfdeb8a7ccd483857eb28ad0f9da728497b14e912c608808aa'],
        'FL-138'=>['fl-138-dog-training-progress','school_name','8343e37fe0f385c3c993129abe1a3774636a3182f5a0049bc402412810b1caca'],
    ];
    public const PLANS=[
        'C010'=>['FL-005','FL-239','Requested transfer','Tow vehicle'],
        'C011'=>['FL-031','FL-005','Booked move','Available trailer and depot'],
        'C079'=>['FL-047','FL-048','Confirmed berth','Registered yard vessel'],
        'C080'=>['FL-048','FL-047','Approved work and relaunch','Registered marina vessel'],
        'C189'=>['FL-138','FL-188','Scheduled training','Training space'],
        'C383'=>['FL-135','FL-239','Scheduled route','Matching wash van'],
        'C406'=>['FL-173','FL-188','Open competition','Clubhouse space'],
    ];

    public static function packs(): array
    {
        $out=[];
        foreach (self::PACKS as $family=>[$slug,$site,$hash]) {
            $out[$family]=compact('family','slug','site','hash')+['settings'=>'settings','manifest'=>$slug,'schema'=>2,'version'=>'1.0.0'];
        }
        return $out;
    }

    public static function recipe(string $id): array
    {
        $d=RouteCatalogue::entry($id);
        [$source,$destination,$sourceLabel,$destinationLabel]=self::PLANS[$id];
        PolicyFailure::check($d['source']===$source && $d['destination']===$destination && $d['policies']===['standard']
            && $d['mode']==='Propose');
        return compact('source','sourceLabel','destinationLabel')+['destination'=>match($destination) {'FL-188'=>'hall','FL-239'=>'pool',default=>$destination},
            'provides'=>$d['source_hint'],'consumes'=>$d['destination_hint'],'key'=>'id','targetKey'=>'resource',
            'fields'=>$d['fields'],'targetFields'=>['resource'],'confirmSite'=>true,'ownerOnly'=>true,'desk'=>true,
            'title'=>$d['purpose'],'effect'=>'Review one authorised time. No booking or movement is made.',
            'actions'=>['propose','accept','reject'],'events'=>['request.review']];
    }

    public static function consent(string $id,array $in): array
    {
        $keys=['calendarDate','calendarStart','evidenceRef'];
        if (!in_array($id,['C079','C080'],true)) $keys[]='calendarEnd';
        foreach ($keys as $k) PolicyFailure::check(is_string($in[$k]??null) && strlen($in[$k])<=64,'slot_required',422);
        PolicyFailure::check(preg_match('~^[A-Za-z0-9][A-Za-z0-9_./-]{0,63}$~D',$in['evidenceRef'])===1,'evidence_required',422);
        return array_intersect_key($in,array_flip($keys));
    }

    private static function source(string $id): string
    {
        return match ($id) {
            'C010'=>"SELECT CAST(x.id AS TEXT) id,x.transfer_code code,x.version,x.scheduled_date day,x.trailer_id trailer_ref,
                d.id depot_ref,d.version depotVersion,t.version trailerVersion,y.version receivingVersion FROM transfers x
                JOIN trailers t ON t.id=x.trailer_id AND t.current_depot_id=x.from_depot_id
                JOIN depots d ON d.id=x.from_depot_id JOIN depots y ON y.id=x.to_depot_id
                WHERE x.status='requested' AND t.status='available' AND d.active=1 AND y.active=1 AND d.id<>y.id
                AND x.is_demo=0 AND d.is_demo=0 AND y.is_demo=0 AND t.is_demo=0",
            'C011'=>"SELECT id,version,move_code code,id move_ref,move_date day FROM moves WHERE status='booked' AND is_demo=0",
            'C079'=>"SELECT r.id,r.booking_code code,r.version,r.arrival_date day,r.departure_date lastDay,
                v.id vessel_ref,v.rego_number registration,v.version vesselVersion,b.id berth_ref,b.version berthVersion
                FROM reservations r JOIN berths b ON b.id=r.berth_id JOIN vessels v ON v.id=r.vessel_id
                WHERE b.status='active' AND v.status='active' AND r.status IN ('confirmed','checked_in')
                AND trim(v.rego_number)<>'' AND v.is_demo=0 AND b.is_demo=0 AND r.is_demo=0",
            'C080'=>"SELECT w.id,o.booking_code||' / '||w.work_date code,w.version,o.planned_relaunch_date day,
                v.id vessel_ref,v.registration_no registration,v.version vesselVersion,s.id space_ref,s.version spaceVersion,
                o.version occupancyVersion FROM work_windows w JOIN occupancies o ON o.id=w.occupancy_id AND o.vessel_id=w.vessel_id
                JOIN spaces s ON s.id=o.space_id JOIN vessels v ON v.id=o.vessel_id
                WHERE w.status='approved' AND o.status='ashore' AND s.status='active' AND v.status='active'
                AND trim(v.registration_no)<>'' AND o.conflict_status<>'conflict_flagged' AND w.work_date<o.planned_relaunch_date
                AND w.is_demo=0 AND v.is_demo=0 AND s.is_demo=0 AND o.is_demo=0",
            'C189'=>"SELECT s.id,s.session_code code,s.version,s.session_date day,c.id cohort_ref,c.version cohortVersion
                FROM sessions s JOIN cohorts c ON c.id=s.cohort_id WHERE s.status='scheduled' AND c.status IN ('planned','active')
                AND s.session_date BETWEEN c.start_date AND c.end_date AND s.is_demo=0 AND c.is_demo=0",
            'C383'=>"SELECT s.id,v.van_code code,v.version,v.registration,s.route_date day,v.id van,
                v.id||'/'||s.route_date route_ref FROM stops s JOIN vans v ON v.id=s.van_id
                WHERE s.status='scheduled' AND v.status='active' AND trim(v.registration)<>'' AND v.is_demo=0 AND s.is_demo=0
                AND s.id=(SELECT MIN(x.id) FROM stops x WHERE x.van_id=v.id AND x.route_date=s.route_date
                    AND x.status='scheduled' AND x.is_demo=0)",
            'C406'=>"SELECT id,version,competition_code code,comp_date day FROM competitions WHERE status='open' AND is_demo=0",
        };
    }

    private static function receiver(string $id,array $from): array
    {
        return match($id) {
            'C189','C406'=>["SELECT id,space_code code,version,id space_ref,id venue_ref FROM spaces WHERE status='active' AND is_demo=0",[]],
            'C010','C383'=>["SELECT id,vehicle_code code,version,registration_plate registration FROM vehicles
                WHERE status='active' AND physical_status='available' AND is_internal=0 AND is_demo=0",[]],
            'C011'=>["SELECT CAST(t.id AS TEXT) id,d.code||' / '||t.trailer_type||' / '||t.rego_plate code,t.version,
                d.id depot_ref,d.version depotVersion,t.trailer_type FROM trailers t JOIN depots d ON d.id=t.current_depot_id
                WHERE d.active=1 AND t.status='available' AND t.is_demo=0 AND d.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM hires h WHERE h.trailer_id=t.id AND h.status IN ('active','reserved')
                    AND h.start_date<=? AND h.end_date>=?)
                AND NOT EXISTS (SELECT 1 FROM transfers x WHERE x.trailer_id=t.id AND x.status IN ('requested','in_transit')
                    AND x.scheduled_date<=?)",array_fill(0,3,$from['day'])],
            'C079'=>["SELECT id,vessel_code code,registration_no registration,version FROM vessels WHERE status='active'
                AND is_demo=0 AND registration_no<>''",[]],
            'C080'=>["SELECT id,'Vessel '||substr(id,1,10) code,rego_number registration,version FROM vessels WHERE status='active'
                AND is_demo=0 AND rego_number<>''",[]],
        };
    }

    public static function rows(PDO $db,string $id,bool $source,string $key,bool $exact,?array $from): array
    {
        if ($source) [$sql,$args]=[self::source($id),[]];
        else {
            PolicyFailure::check(isset($from['day']),'missing_mapping',409);
            [$sql,$args]=self::receiver($id,$from);
        }
        if (!$source && isset($from['registrationKey'])) {
            PolicyFailure::check($db->sqliteCreateFunction('slot_registration',self::registration(...),1),'mapping_changed',409);
            $sql="SELECT * FROM ($sql) WHERE slot_registration(registration)=?";
            $args[]=$from['registrationKey'];
        }
        $q=$db->prepare("SELECT * FROM ($sql) WHERE length(trim(code)) BETWEEN 1 AND 100 AND version>0 AND id".
            ($exact?'=? LIMIT 2':'>? ORDER BY id LIMIT 51'));
        $q->execute([...$args,$key]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if (!$exact) return array_map(static fn($r)=>['id'=>$r['id'],'version'=>$r['version'],'code'=>$r['code'],
            'label'=>($source?$r['day'].' / ':'').$r['code']],$rows);
        PolicyFailure::check(count($rows)===1 && $rows[0]['id']===$key,'mapping_changed',409);
        $r=$rows[0];
        if (array_key_exists('registration',$r)) {
            if ($id!=='C010') $r['registrationKey']=self::registration($r['registration']);
            unset($r['registration']);
        }
        if ($source && $id==='C383') $r+=self::route($db,$r);
        return $r;
    }

    private static function registration(?string $value): string
    {
        return hash_hmac('sha256',trim((string)$value),MiningContract::epoch());
    }

    private static function route(PDO $db,array $row): array
    {
        $q=$db->prepare("SELECT s.id,s.version,s.arrival_start_min-s.travel_minutes firstMin,
            s.arrival_start_min+s.access_delay_minutes+SUM(b.duration_minutes) OVER (PARTITION BY s.id) lastMin,b.id line,b.version lineVersion
            FROM stops s LEFT JOIN bookings b ON b.stop_id=s.id AND b.status<>'cancelled'
                AND b.van_id=s.van_id AND b.route_date=s.route_date AND b.is_demo=0
            WHERE s.van_id=? AND s.route_date=? AND s.status<>'cancelled' AND s.is_demo=0
            ORDER BY s.id,b.id");
        $q->execute([$row['van'],$row['day']]);
        $lines=$q->fetchAll(PDO::FETCH_ASSOC);
        $q=$db->prepare("SELECT id,version,start_min firstMin,start_min+duration_minutes lastMin FROM breaks
            WHERE van_id=? AND route_date=? AND status<>'cancelled' AND is_demo=0 ORDER BY id");
        $q->execute([$row['van'],$row['day']]);
        $breaks=$q->fetchAll(PDO::FETCH_ASSOC);
        PolicyFailure::check($lines!==[],'missing_duration',409);
        foreach ($lines as $line) PolicyFailure::check(is_int($line['lastMin']),'missing_duration',409);
        return ['schedule'=>hash('sha256',MiningContract::canonical([$lines,$breaks])),
            'firstMin'=>min(array_column([...$lines,...$breaks],'firstMin')),
            'lastMin'=>max(array_column([...$lines,...$breaks],'lastMin'))];
    }

    private function calendar(array $c,string $key,string $day,string $from,string $to): void
    {
        $minutes=static fn(string $time)=>60*(int)substr($time,0,2)+(int)substr($time,3);
        $hall=$c['destination_pack']==='FL-188';
        $this->snapshot($c['destination_install'],static function(PDO $db) use ($hall,$key,$day,$from,$to,$minutes) {
            if ($hall) {
                foreach (['sessions'=>['session_date',"status IN ('scheduled','rescheduled','closure_affected')"],
                          'closures'=>['closure_date',"status='active'"]] as $table=>[$column,$status]) {
                    $q=$db->prepare("SELECT 1 FROM $table WHERE (space_id=? OR space_id IS NULL OR space_id='')
                        AND $column=? AND $status AND start_min<? AND end_min>? LIMIT 1");
                    $q->execute([$key,$day,$minutes($to),$minutes($from)]);
                    PolicyFailure::check(!$q->fetchColumn(),'slot_conflict',409);
                }
            } else {
                $q=$db->prepare("SELECT 1 FROM bookings WHERE vehicle_id=? AND booking_date=?
                    AND status NOT IN ('cancelled','returned') AND start_time<? AND end_time>? LIMIT 1");
                $q->execute([$key,$day,$to,$from]);
                PolicyFailure::check(!$q->fetchColumn(),'slot_conflict',409);
            }
            return [];
        });
    }

    public function project(array $p,array $c,string $op): array
    {
        $id=$p['recipe'];
        PolicyFailure::check(($p['confirmedSlot']??null)===true && isset($p['suite']['adapters'][$id]),'suite_review_required');
        $fields=$c['permitted_fields'];
        $entry=$this->verifyContext($id,$op,$c,$fields);
        $r=$p['map']['source'];
        $t=$p['map']['destination'];
        $approval=self::consent($id,$p);
        $day=$approval['calendarDate'];
        $start=self::clock($day,$approval['calendarStart'],$c);
        PolicyFailure::check($day>=$r['day'] && $day<=($r['lastDay']??$r['day']) && $start->getTimestamp()>time(),'outside_schedule',409);
        if (isset($approval['calendarEnd'])) {
            $end=self::clock($day,$approval['calendarEnd'],$c);
            PolicyFailure::check($end>$start && $start->getOffset()===$end->getOffset(),'invalid_window',409);
            if ($id==='C383') {
                $minute=static fn($d)=>(int)$d->format('H')*60+(int)$d->format('i');
                PolicyFailure::check($minute($start)<=$r['firstMin'] && $minute($end)>=$r['lastMin'],'outside_schedule',409);
            }
            if ($id!=='C011') $this->calendar($c,$t['id'],$day,$approval['calendarStart'],$approval['calendarEnd']);
        }
        $subjects=$r+$t;
        $c=$c['hostBindings']->bind($c,$subjects);
        $payload=$bindings=[];
        foreach ($fields as $key) {
            [$spec,$value]=match($key) {
                'available_at','window_at'=>[['class'=>'instant'],self::instant($start)],
                'start_at'=>[['class'=>'window'],self::instant($start)],
                'end_at'=>[['class'=>'window'],self::instant($end??throw new PolicyFailure('incomplete_window',422))],
                'trailer_type'=>[['class'=>'item','values'=>['cage','box','car_carrier','flatbed','enclosed','tipper','horse_float','boat']],$t[$key]],
                default=>[['class'=>'document'],self::alias($c,$key,$key.':'.$subjects[$key])],
            };
            $bindings[$key]=['origin'=>'source']+$spec;
            $payload[$key]=$value;
        }
        $contract=FieldContract::fromDesign($entry,RouteCatalogue::types(),$bindings,$fields);
        return RoutePolicy::project($contract,$op,$c,$fields,$payload)['source'];
    }
}
