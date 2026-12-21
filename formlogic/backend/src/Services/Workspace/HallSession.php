<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use DateTimeImmutable;
use DateTimeZone;
use FormLogic\Services\NativeAppService;
use PDO;

/** The FL-188 one-off session command. No recurrences, payment, notes or customer fields. */
final class HallSession
{
    public const ROUTES=['C102','C223','C333'];
    public const FIELDS=['group_code','group_id','title','session_code','session_date','start_time','end_time'];
    private const ACTOR='workspace-hall';

    public function __construct(private NativeAppService $native) {}

    public static function window(array $facts,string $zone): array
    {
        $tz=new DateTimeZone($zone);
        $from=(new DateTimeImmutable($facts['start_at']['utc']))->setTimezone($tz);
        $to=(new DateTimeImmutable($facts['end_at']['utc']))->setTimezone($tz);
        // FL-188 accepts HH:mm only, through 23:59 on the same local day.
        PolicyFailure::check($from->getTimestamp()>time() && $from->format('Y-m-d')===$to->format('Y-m-d')
            && $from->format('H:i')<$to->format('H:i') && $from->format('su')==='00000000'
            && $to->format('su')==='00000000','hall_window',409);
        return ['session_date'=>$from->format('Y-m-d'),'start_time'=>$from->format('H:i'),'end_time'=>$to->format('H:i')];
    }

    public function draft(array $p,string $event,array $window,string $code,string $title): array
    {
        PolicyFailure::check(preg_match('/^[A-Z0-9._-]{1,40}$/D',$code)===1,'hall_group',422);
        // FL-188's hosted SQLite bridge double-encodes multibyte text even with escaped JSON.
        PolicyFailure::check(preg_match('/^[ -~]{1,160}$/D',$title)===1,'hall_title',422);
        $group=$this->native->withDatabase($p['destination']['app'],static function(PDO $db) use ($code) {
            $q=$db->prepare("SELECT id,version FROM groups WHERE group_code COLLATE BINARY=?
                AND status='active' AND is_demo=0 LIMIT 2");
            $q->execute([$code]);
            $r=$q->fetch(PDO::FETCH_ASSOC);
            PolicyFailure::check($r && (string)$r['id']!=='' && $r['version']>0 && !$q->fetch(),'hall_group',409);
            return $r;
        },requirePrimary:true);
        $body=$window+['group_id'=>(string)$group['id'],'space_id'=>$p['map']['destination']['id'],
            'title'=>$title,'session_code'=>self::code($event)];
        return ['body'=>$body,'groupCode'=>$code,'groupVersion'=>$group['version']];
    }

    public static function code(string $event): string
    {
        return 'FL-'.strtoupper(substr($event,0,36));
    }

    /** Check the saved request hash, original 201 receipt, audit actor and exact current row in one snapshot. */
    public function receipt(string $app,string $event,array $body): ?string
    {
        return $this->native->withDatabase($app,static function(PDO $db) use ($event,$body) {
            $db->exec('PRAGMA query_only=ON');
            $db->beginTransaction();
            try {
                $scope='POST:/api/sessions';
                $actor='staff:'.self::ACTOR;
                $q=$db->prepare('SELECT scope,actor_id,request_hash,status_code,response_json FROM idempotency_keys WHERE idem_key=?');
                $q->execute([$scope.':'.$actor.':'.$event]);
                $ack=$q->fetch(PDO::FETCH_ASSOC);
                $q=$db->prepare("SELECT s.id,s.session_code,s.group_id,s.space_id,s.title,s.session_date,s.start_time,s.end_time,
                    s.status,s.version,s.is_demo,s.series_id,s.closure_id,
                    EXISTS(SELECT 1 FROM audit_log a WHERE a.actor_id=? AND a.actor_role='staff' AND a.is_demo=0
                        AND a.action='session_created' AND a.entity_type='session' AND a.entity_id=s.id) verified
                    FROM sessions s WHERE s.session_code=? LIMIT 2");
                $q->execute([self::ACTOR,self::code($event)]);
                $s=$q->fetch(PDO::FETCH_ASSOC);
                if (!$s && !$ack) return null;
                ksort($body);
                $hash=hash('sha256',$scope.'|'.$actor.'|'.json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
                PolicyFailure::check($s && $ack && !$q->fetch() && $ack['scope']===$scope && $ack['actor_id']===$actor
                    && $ack['status_code']===201 && $ack['request_hash']===$hash
                    && (json_decode($ack['response_json'],true,16)['session']['id']??null)===$s['id']
                    && $s['status']==='scheduled' && $s['version']===1 && $s['is_demo']===0
                    && $s['series_id']===null && $s['closure_id']===null && $s['verified']===1,'receipt_conflict',409);
                foreach ($body as $key=>$value) PolicyFailure::check(($s[$key]??null)===$value,'receipt_conflict',409);
                return (string)$s['id'];
            } finally { $db->rollBack(); }
        },requirePrimary:true);
    }

    public function create(array $destination,string $event,array $body): string
    {
        $app=$destination['app'];
        $result=$this->native->containerRequest($app,[
            'method'=>'POST','path'=>'/api/sessions','query'=>'',
            'headers'=>(object)['content-type'=>'application/json','idempotency-key'=>$event],
            'bodyBase64'=>base64_encode(json_encode($body,JSON_THROW_ON_ERROR)),
        ],['formlogic'=>['appId'=>$app,'userId'=>self::ACTOR,'roleId'=>'staff']],$destination['generation'],requirePrimary:true);
        PolicyFailure::check($result['status']<500,'hall_pending',503);
        PolicyFailure::check($result['status']===201,'hall_conflict',409);
        $receipt=$this->receipt($app,$event,$body);
        PolicyFailure::check($receipt!==null,'hall_pending',503);
        return $receipt;
    }
}
