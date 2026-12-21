<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use PDO;

/** Owner publishes an exact appointment for a versioned job. The receiving shift must already
 * exist, be published and uninterrupted, and match both instants. Never infer hours from dates.
 */
final class RosterShift extends ReviewedReader
{
    public const PLANS=[
        'C030'=>['FL-015','FL-231','Scheduled cleaning visit'],
        'C318'=>['FL-028','FL-231','Assigned defect with due date'],
        'C325'=>['FL-039','FL-231','Dispatched paper round'],
        'C329'=>['FL-048','FL-231','Weather-cleared lift'],
        'C366'=>['FL-104','FL-231','Scheduled machine booking'],
        'C374'=>['FL-118','FL-231','Released cleaning task'],
        'C379'=>['FL-126','FL-231','Scheduled tree visit'],
        'C382'=>['FL-131','FL-231','Checked-out enclosure awaiting turnover'],
        'C387'=>['FL-144','FL-231','Confirmed trip assignment'],
        'C438'=>['FL-220','FL-231','Active queue assignment'],
    ];

    private const PACKS=[
        'FL-015'=>['fl-015-window-cleaning-quotes','settings','business_name','11ab09078b75ad8514de0cb1f0ec0077423a99a03a8545007f1002257f3bd5a5'],
        'FL-039'=>['fl-039-newspaper-delivery-rounds','settings','business_name','c5442a537fbe43bc1e832b299fb28314580d11fda1969a42f778062879c12465'],
        'FL-048'=>['fl-048-boat-yard-haul-out','settings','business_name','f3e84dd4033f15b4118edc2e15cf7e7651d746cf24097ebbd68a39e8e4c47716'],
        'FL-104'=>['fl-104-farm-machinery-scheduling','settings','business_name','84741e4f675b2fc13027e12d902176acb37b6c428a9ee708524f7e93cf46e5cf'],
        'FL-118'=>['fl-118-remote-work-camp-rooms','settings','camp_name','a4c1202450a5a0f1bc2e6a9444e3c26165b1121fa2bc5da1b1ff55e6d572c889'],
        'FL-131'=>['fl-131-pet-boarding-kennel','settings','facility_name','8f3768a7646de001b199a694d31e4b38ec7c8cd5671432e021988523dd0a0759'],
        'FL-144'=>['fl-144-community-transport-bookings','settings','service_name','88233dbcacb91f77ea45c1c027c78a27ebbceea6a57ee1953a61dc6d80cc371e'],
        'FL-220'=>['fl-220-shared-inbox-response-review','settings','team_name','58b58d111bbc0fc7ccf5d5e0629cd7ef4243bb128c88af64b642e7adcb7c2bc4'],
    ];

    public static function packs(): array
    {
        $out=[];
        foreach (self::PACKS as $family=>[$slug,$settings,$site,$hash]) {
            $out[$family]=compact('family','slug','settings','site','hash')+['manifest'=>$slug,'version'=>'1.0.0','schema'=>2];
        }
        return $out;
    }

    private static function query(string $id,bool $source): string
    {
        if (!$source) return "SELECT s.id,s.version,s.shift_code code,s.shift_date day,s.start_time first_time,
                s.end_time last_time,s.duration_minutes minutes,s.role_id,r.version role_version,r.role_code
            FROM shifts s JOIN roles r ON r.id=s.role_id WHERE s.status='published' AND s.is_internal=0 AND s.is_demo=0
            AND r.status='active' AND r.is_demo=0 AND s.duration_minutes>0 AND s.break_minutes=0 AND s.end_time>s.start_time";
        return match ($id) {
            'C030'=>"SELECT v.id,v.version,v.visit_code code,v.scheduled_date day,r.id round_ref,r.version round_version
                FROM visits v JOIN rounds r ON r.id=v.round_id AND r.property_id=v.property_id
                WHERE v.status='scheduled' AND r.status='active' AND v.is_demo=0 AND r.is_demo=0",
            'C318'=>"SELECT a.id,d.version,d.defect_no code,a.id assignment_ref,a.due_date day,a.updated_at,a.trade_id
                FROM assignments a JOIN defects d ON d.id=a.defect_id AND d.property_id=a.property_id AND d.assigned_trade_id=a.trade_id
                WHERE a.status IN ('active','reopened') AND d.status IN ('assigned','reopened') AND d.due_date=a.due_date
                  AND a.is_demo=0 AND d.is_demo=0",
            'C325'=>"SELECT r.id,r.version,r.run_code code,r.id run_ref,r.run_date day,b.version round_version
                FROM runs r JOIN rounds b ON b.id=r.round_id WHERE r.status='dispatched' AND b.status='active'
                AND r.is_demo=0 AND b.is_demo=0",
            'C329'=>"SELECT l.id,l.version,l.id code,l.id lift_ref,l.lift_date day,l.lift_window exact_time,
                o.version occupancy_version FROM lifts l JOIN occupancies o ON o.id=l.occupancy_id AND o.vessel_id=l.vessel_id
                WHERE l.status='scheduled' AND l.weather_flag='clear' AND l.is_demo=0 AND o.is_demo=0
                AND o.status IN ('booked','active')",
            'C366'=>"SELECT b.id,b.version,b.booking_ref code,b.machine_id machine_ref,b.scheduled_start_date earliest,
                b.scheduled_end_date latest,m.version machine_version FROM bookings b JOIN machines m ON m.id=b.machine_id
                WHERE b.status='scheduled' AND m.status='active' AND b.is_demo=0 AND m.is_demo=0",
            'C374'=>"SELECT t.id,t.version,t.task_code code,t.room_id room_ref,t.scheduled_date day,t.due_by_time deadline,
                r.version room_version FROM cleaning t JOIN rooms r ON t.room_id=r.id
                WHERE t.status='ready_to_clean' AND r.status='available' AND t.is_demo=0 AND r.is_demo=0",
            'C379'=>"SELECT v.id,v.version,v.visit_number code,v.site_id site_ref,v.visit_date day,r.version request_version
                FROM visits v JOIN requests r ON r.id=v.request_id AND r.site_id=v.site_id AND r.tree_id=v.tree_id
                WHERE v.status='scheduled' AND r.status='scheduled' AND v.is_demo=0 AND r.is_demo=0",
            'C382'=>"SELECT s.id,s.version,e.enclosure_code code,e.id enclosure_ref,e.version enclosure_version,
                s.checked_out_at earliest_stamp FROM stays s JOIN enclosures e ON e.id=s.enclosure_id
                WHERE s.status='checked_out' AND e.status='active' AND e.turnover_status='awaiting_turnover'
                AND e.is_demo=0 AND s.is_demo=0 AND s.checked_out_at<>''
                AND NOT EXISTS (SELECT 1 FROM stays x WHERE x.enclosure_id=e.id AND x.is_demo=0
                    AND (x.status='checked_in' OR (x.status='checked_out' AND x.id<>s.id AND x.checked_out_at>=s.checked_out_at)))
                AND NOT EXISTS (SELECT 1 FROM turnovers t WHERE t.previous_stay_id=s.id AND t.status='recorded' AND t.is_demo=0)",
            'C387'=>"SELECT a.id,a.version,a.assignment_code code,a.trip_id trip_ref,t.version trip_version,
                t.trip_date day,t.shift_window FROM assignments a JOIN trips t ON t.id=a.trip_id AND t.vehicle_id=a.vehicle_id
                WHERE a.status='active' AND t.status IN ('planned','dispatched') AND a.is_demo=0 AND t.is_demo=0",
            'C438'=>"SELECT a.id,t.version,a.assignment_code code,a.assigned_at earliest_stamp,t.due_date latest
                FROM assignments a JOIN threads t ON t.id=a.thread_id AND t.assigned_to_user_id=a.assignee_user_id
                WHERE a.is_active=1 AND t.status IN ('assigned','drafting','in_review') AND t.is_demo=0 AND a.is_demo=0",
        };
    }

    private static function binding(array $row): array
    {
        return ['id'=>$row['id'],'code'=>(string)$row['code'],'version'=>$row['version'],
            'proof'=>hash_hmac('sha256',MiningContract::canonical($row),MiningContract::epoch())]
            +array_intersect_key($row,array_flip(['day','earliest','latest','deadline','exact_time']));
    }

    public static function rows(PDO $db,string $id,bool $source,string $key,bool $exact,?array $from): array
    {
        PolicyFailure::check($source || $from!==null,'missing_mapping',409);
        $terms=$args=[];
        if (!$source) {
            foreach (['day'=>'day=','earliest'=>'day>=','latest'=>'day<=','deadline'=>'last_time<=','exact_time'=>'first_time='] as $field=>$rule) {
                if (($from[$field]??'')!=='') {
                    $terms[]=$rule.'?';
                    $args[]=$from[$field];
                }
            }
        }
        $terms[]='id'.($exact?'=? LIMIT 2':'>? ORDER BY id LIMIT 51');
        $q=$db->prepare('SELECT * FROM ('.self::query($id,$source).') r WHERE '.implode(' AND ',$terms));
        $q->execute([...$args,$key]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if ($exact) {
            PolicyFailure::check(count($rows)===1 && $rows[0]['id']===$key,'mapping_changed',409);
            return self::binding($rows[0]);
        }
        return array_map(static fn(array $r)=>['id'=>$r['id'],'version'=>$r['version'],'code'=>(string)$r['code'],
            'label'=>$source?($r['day']??$r['earliest']??'Verify appointment')
                :$r['role_code'].' · '.$r['day'].' '.$r['first_time'].'–'.$r['last_time']],$rows);
    }

    public static function consent(array $in): array
    {
        foreach (['scheduledFor','scheduledEnd'] as $name) {
            PolicyFailure::check(is_string($in[$name]??null)
                && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d$/D',$in[$name]),'schedule_required',422);
        }
        return array_intersect_key($in,array_flip(['scheduledFor','scheduledEnd']));
    }

    public function project(array $p,array $c,string $read): array
    {
        $id=$p['recipe'];
        $fields=$c['permitted_fields'];
        $entry=$this->verifyContext($id,$read,$c,$fields);
        $load=function(string $side) use ($p,$c,$id): array {
            $map=$p['map'][$side];
            $row=$this->snapshot($c[$side.'_install'],static fn(PDO $db)=>self::one($db,
                'SELECT * FROM ('.self::query($id,$side==='source').') r WHERE id=?',[$map['id']]));
            PolicyFailure::check($map===self::binding($row),'mapping_changed',409);
            return $row;
        };
        $source=$load('source');
        $slot=$load('destination');
        $day=$slot['day'];
        PolicyFailure::check($p['scheduledFor']===$day.'T'.$slot['first_time'] && $p['scheduledEnd']===$day.'T'.$slot['last_time'],
            'appointment_mismatch',409);
        $start=self::clock($day,$slot['first_time'],$c);
        $end=self::clock($day,$slot['last_time'],$c);
        PolicyFailure::check($slot['minutes']>0 && $end->getTimestamp()-$start->getTimestamp()===60*$slot['minutes'],'invalid_window',409);
        if (isset($source['earliest_stamp'])) {
            $stamp=$source['earliest_stamp'];
            PolicyFailure::check(is_string($stamp) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?Z$/D',$stamp)
                && strtotime($stamp)!==false && strtotime($stamp)<=$start->getTimestamp(),'invalid_window',409);
        }
        $c=(new RequestBindings())->bind($c,$source);
        $bindings=$payload=$local=[];
        foreach ($fields as $field) {
            if ($field==='role_ref') {
                $bindings[$field]=['origin'=>'local','class'=>'document'];
                $local[$field]=['authority'=>$c['destination_install'],'revision'=>$slot['role_version'],'value'=>$slot['role_id']];
                $c['local_revisions'][$field]=$slot['role_version'];
            } elseif ($field==='duration_min') {
                $bindings[$field]=['origin'=>'source','class'=>'duration','min'=>1,'max'=>1440];
                $payload[$field]=$slot['minutes'];
            } elseif (str_ends_with($field,'_at')) {
                $bindings[$field]=['origin'=>'source','class'=>in_array('end_at',$fields,true)?'window':'instant'];
                $payload[$field]=self::instant($field==='start_at'?$start:$end);
            } else {
                $bindings[$field]=['origin'=>'source','class'=>'alias','as_alias'=>true];
                $c['alias_bindings'][$field]['value']=substr($c['alias_bindings'][$field]['value'],0,40);
                $payload[$field]=self::alias($c,$field,$field.':'.$source[$field]);
            }
        }
        $contract=FieldContract::fromDesign($entry,RouteCatalogue::types(),$bindings,$fields);
        return RoutePolicy::project($contract,$read,$c,$fields,$payload,$local)['source'];
    }
}
