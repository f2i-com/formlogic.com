<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use FormLogic\Services\NativeAppService;
use PDO;

/** Confirmed meeting prep using only the AV owner's inputs and the room's own checklist. */
final class AvSession
{
    public const ROUTES=['C239','C246','C250'];
    public const FIELDS=['room_id','event_code','title','organiser_name','attendee_count','conferencing_platform',
        'event_date','start_time','end_time','prep_check_time','seed_checklist','default_checklist_csv','custom_checks'];
    private const ACTOR='workspace-av';

    public function __construct(private NativeAppService $native) {}

    public static function local(array $in): array
    {
        $fields=[];
        foreach (['title'=>180,'organiser_name'=>140,'conferencing_platform'=>80] as $key=>$limit) {
            $v=$in[$key]??null;
            PolicyFailure::check(is_string($v) && trim($v)!=='' && trim($v)===$v
                && strlen($v)<=$limit && preg_match('/^[ -~]+$/D',$v)===1,'av_details',422);
            $fields[$key]=$v;
        }
        $count=$in['attendee_count']??null;
        PolicyFailure::check(is_int($count) && $count>0 && $count<=2000,'av_details',422);
        $fields['attendee_count']=$count;
        return $fields;
    }

    public function draft(array $p,string $event,array $window,array $in): array
    {
        $local=self::local($in);
        $room=$p['map']['destination'];
        $settings=$this->native->withDatabase($p['destination']['app'],static function(PDO $db) use ($room) {
            $q=$db->prepare("SELECT r.capacity,s.lead_check_minutes,
                COALESCE(NULLIF(trim(r.default_checklist_csv),''),s.default_checklist_csv) checks
                FROM rooms r JOIN settings s ON s.id=1 WHERE r.id=? AND r.version=? AND r.status='operational' AND r.is_demo=0");
            $q->execute([$room['id'],$room['version']]);
            $row=$q->fetch(PDO::FETCH_ASSOC);
            PolicyFailure::check($row && !$q->fetch(),'room_conflict',409);
            return $row;
        },requirePrimary:true);
        PolicyFailure::check($local['attendee_count']<=$settings['capacity'],'av_capacity',409);
        $names=array_values(array_filter(array_map('trim',explode(',',(string)$settings['checks'])),static fn($s)=>$s!==''));
        PolicyFailure::check($names && count($names)<=15 && count(array_unique(array_map('strtolower',$names)))===count($names),
            'av_checklist',409);
        foreach ($names as $name) PolicyFailure::check(preg_match('/^[ -~]{1,120}$/D',$name)===1,'av_checklist',409);
        [$h,$m]=explode(':',$window['start_time']);
        $prep=max(0,60*(int)$h+(int)$m-$settings['lead_check_minutes']);
        $body=$local+['event_date'=>$window['session_date'],'room_id'=>$room['id'],'event_code'=>HallSession::code($event),
            'start_time'=>$window['start_time'],'end_time'=>$window['end_time'],'seed_checklist'=>true,'custom_checks'=>$names,
            'prep_check_time'=>sprintf('%02d:%02d',intdiv($prep,60),$prep%60)];
        return ['body'=>$body,'checks'=>$names];
    }

    public function receipt(string $app,string $event,array $body): ?string
    {
        return $this->native->withDatabase($app,static function(PDO $db) use ($event,$body) {
            $db->exec('PRAGMA query_only=ON');
            $db->beginTransaction();
            try {
                $scope='POST:/api/events';
                $actor='staff:'.self::ACTOR;
                $q=$db->prepare('SELECT scope,actor_id,request_hash,status_code,response_json FROM idempotency_keys WHERE idem_key=?');
                $q->execute([$scope.':'.$actor.':'.$event]);
                $ack=$q->fetch(PDO::FETCH_ASSOC);
                $q=$db->prepare("SELECT s.id,s.event_code,s.room_id,s.title,s.organiser_name,s.attendee_count,s.conferencing_platform,
                    s.event_date,s.start_time,s.end_time,s.prep_check_time,s.status,s.version,s.is_demo,
                    EXISTS(SELECT 1 FROM audit_log a WHERE a.actor_id=? AND a.actor_role='staff' AND a.is_demo=0
                        AND a.action='event_created' AND a.entity_type='event' AND a.entity_id=s.id) verified
                    FROM events s WHERE s.event_code=? LIMIT 2");
                $q->execute([self::ACTOR,HallSession::code($event)]);
                $record=$q->fetch(PDO::FETCH_ASSOC);
                if (!$record && !$ack) return null;
                ksort($body);
                $hash=hash('sha256',$scope.'|'.$actor.'|'.json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
                PolicyFailure::check($record && $ack && !$q->fetch() && $ack['scope']===$scope && $ack['actor_id']===$actor
                    && $ack['status_code']===201 && $ack['request_hash']===$hash
                    && (json_decode($ack['response_json'],true,32)['event']['id']??null)===$record['id']
                    && $record['status']==='scheduled' && $record['version']===1 && $record['is_demo']===0
                    && $record['verified']===1,'receipt_conflict',409);
                unset($body['seed_checklist'],$body['custom_checks']);
                foreach ($body as $key=>$value) PolicyFailure::check(($record[$key]??null)===$value,'receipt_conflict',409);
                return $record['id'];
            } finally { $db->rollBack(); }
        },requirePrimary:true);
    }

    public function verifyChecks(string $app,string $id,array $draft): void
    {
        $this->native->withDatabase($app,static function(PDO $db) use ($id,$draft) {
            $q=$db->prepare("SELECT check_name FROM checks WHERE event_id=? AND room_id=? AND is_required=1 AND is_demo=0 ORDER BY check_order");
            $q->execute([$id,$draft['body']['room_id']]);
            PolicyFailure::check($q->fetchAll(PDO::FETCH_COLUMN)===$draft['checks'],'receipt_conflict',409);
        },requirePrimary:true);
    }

    public function create(array $destination,string $event,array $body): string
    {
        $app=$destination['app'];
        $result=$this->native->containerRequest($app,[
            'method'=>'POST','path'=>'/api/events','query'=>'',
            'headers'=>(object)['content-type'=>'application/json','idempotency-key'=>$event],
            'bodyBase64'=>base64_encode(json_encode($body,JSON_THROW_ON_ERROR)),
        ],['formlogic'=>['appId'=>$app,'userId'=>self::ACTOR,'roleId'=>'staff']],$destination['generation'],requirePrimary:true);
        PolicyFailure::check($result['status']===201,'av_conflict',409);
        $receipt=$this->receipt($app,$event,$body);
        PolicyFailure::check($receipt!==null,'av_conflict',503);
        return $receipt;
    }
}
