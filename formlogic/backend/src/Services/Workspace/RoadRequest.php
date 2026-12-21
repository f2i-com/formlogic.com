<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use FormLogic\Services\NativeAppService;
use PDO;

/**
 * C159. The only writable guest operation is FL-116 requests.create. Road
 * classification comes from the receiving owner, never from a shift note.
 */
final class RoadRequest
{
    private const USER = 'workspace-road';

    public function __construct(private NativeAppService $native) {}

    public function section(array $policy): array
    {
        $target=$policy['map']['destination'];
        $app=$policy['destination']['app'];
        return $this->native->withDatabase($app,static function(PDO $db) use ($target,$policy) {
            $db->exec('PRAGMA query_only=ON');
            $q=$db->prepare("SELECT s.chainage_start_m AS start,s.chainage_end_m AS end,r.id AS road,r.version
                FROM sections s JOIN roads r ON r.id=s.road_id
                WHERE s.id=? AND s.section_code=? AND s.version=? AND s.status='active' AND s.is_demo=0
                AND r.status='active' AND r.is_demo=0
                AND EXISTS (SELECT 1 FROM settings WHERE trim(site_name)=? AND setup_completed=1)");
            $q->execute([$target['id'],$target['code'],$target['version'],$policy['destination']['site']]);
            $row=$q->fetch(PDO::FETCH_ASSOC);
            PolicyFailure::check($row && $row['start']>=0 && $row['end']>=$row['start'] && $row['end']<=250000,'mapping_changed',409);
            return $row;
        },requirePrimary:true);
    }

    /** Preserve native reference types. Do not turn priority into a road severity. */
    public static function body(array $card,array $policy,mixed $facts): array
    {
        PolicyFailure::check(is_array($facts) && count($facts)===3
            && in_array($facts['category']??null,['pothole_rutting','corrugations','windrow_berm','drainage_washout','dust_visibility','spillage_rock'],true)
            && in_array($facts['severity']??null,['low','medium','high','critical'],true)
            && is_int($facts['metres']??null) && $facts['metres']>=$policy['road']['start'] && $facts['metres']<=$policy['road']['end'],
            'invalid_road_details',422);
        $action=$card['source']['action_ref'];
        $shift=$card['source']['origin_shift_ref'];
        $section=$card['local']['section_ref']['value'];
        PolicyFailure::check($card['route']==='C159' && $section===$policy['map']['destination']['id']
            && preg_match('/^[a-zA-Z0-9_-]{1,54}$/D',$action) && preg_match('/^[a-zA-Z0-9_-]{1,54}$/D',$shift),
            'invalid_reference',409);
        return [
            'section_id'=>$section,'chainage_m'=>$facts['metres'],'review_category'=>$facts['category'],
            'severity'=>$facts['severity'],'location_ref'=>"Shift $shift / action $action",
            'hazard_summary'=>'Shift handover referral. Inspect the reported condition before scheduling work.',
        ];
    }

    /** Match the atomic native receipt AND its referenced live record. Staff can later progress or close it. */
    public function receipt(string $app,string $id,array $body): ?string
    {
        return $this->native->withDatabase($app,static function(PDO $db) use ($id,$body) {
            $db->exec('PRAGMA query_only=ON');
            $db->beginTransaction();
            try {
                $scope='requests.create';
                $q=$db->prepare('SELECT scope,actor_id,request_hash,status_code,response_json FROM idempotency_keys WHERE idem_key=?');
                $q->execute([$scope.':'.self::USER.':'.$id]);
                $row=$q->fetch(PDO::FETCH_ASSOC);
                if (!$row) {
                    $q=$db->prepare('SELECT 1 FROM requests WHERE location_ref=? AND is_demo=0 LIMIT 1');
                    $q->execute([$body['location_ref']]);
                    PolicyFailure::check(!$q->fetchColumn(),'manual_request',409);
                    return null;
                }
                ksort($body);
                $hash=hash('sha256',$scope.'|'.self::USER.'|'.json_encode($body,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
                $saved=json_decode($row['response_json'],true,32,JSON_THROW_ON_ERROR)['request']??null;
                PolicyFailure::check($row['scope']===$scope && $row['actor_id']===self::USER && $row['request_hash']===$hash
                    && $row['status_code']===201 && is_array($saved) && is_string($saved['id']??null)
                    && ($saved['is_demo']??null)===0 && ($saved['status']??null)==='open','receipt_conflict',409);
                foreach ($body as $key=>$value) PolicyFailure::check(($saved[$key]??null)===$value,'receipt_conflict',409);
                $q=$db->prepare('SELECT 1 FROM requests WHERE id=? AND section_id=? AND is_demo=0');
                $q->execute([$saved['id'],$body['section_id']]);
                PolicyFailure::check((bool)$q->fetchColumn(),'receipt_conflict',409);
                return $saved['id'];
            } finally {
                $db->rollBack();
            }
        },requirePrimary:true);
    }

    /** Reserve the source writer during the final check and the native transaction. No source writes. */
    public function checkSource(array $policy,array $doc,?callable $post=null): ?string
    {
        return $this->native->withDatabase($policy['source']['app'],static function(PDO $db) use ($policy,$doc,$post) {
            if (!$post) $db->exec('PRAGMA query_only=ON');
            $db->exec($post?'BEGIN IMMEDIATE':'BEGIN');
            try {
                $area=$policy['map']['source'];
                $q=$db->prepare("SELECT a.id,a.action_code,a.status,a.origin_shift_id,a.current_shift_id,a.version
                    FROM actions a JOIN areas g ON g.id=a.area_id JOIN shifts o ON o.id=a.origin_shift_id JOIN shifts c ON c.id=a.current_shift_id
                    WHERE a.id=? AND a.status IN ('open','blocked','in_progress') AND a.is_demo=0
                    AND g.id=? AND g.area_code=? AND g.version=? AND g.status='active' AND g.is_demo=0
                    AND o.status<>'cancelled' AND c.status<>'cancelled' AND o.is_demo=0 AND c.is_demo=0
                    AND EXISTS (SELECT 1 FROM settings WHERE setup_completed=1 AND trim(site_name)=?)");
                $q->execute([$doc['id'],$area['id'],$area['code'],$area['version'],$policy['source']['site']]);
                PolicyFailure::check($q->fetch(PDO::FETCH_ASSOC)===$doc,'stale_record',409);
                ConnectionScope::expires($policy['expiresAt']??null);
                return $post ? $post() : null;
            } finally {
                $db->exec('ROLLBACK');
            }
        },requirePrimary:true);
    }

    public function post(array $policy,string $id,array $body): string
    {
        $app=$policy['destination']['app'];
        PolicyFailure::check($this->section($policy)===$policy['road'],'mapping_changed',409);
        $response=$this->native->containerRequest($app,[
            'method'=>'POST','path'=>'/api/requests','query'=>'',
            'headers'=>(object)['content-type'=>'application/json','idempotency-key'=>$id],
            'bodyBase64'=>base64_encode(json_encode($body+['idempotency_key'=>$id],JSON_THROW_ON_ERROR)),
        ],['formlogic'=>['appId'=>$app,'userId'=>self::USER,'roleId'=>'staff']],$policy['destination']['generation'],requirePrimary:true);
        if ($response['status']>=500) throw new PolicyFailure('destination_unavailable',503);
        PolicyFailure::check(in_array($response['status'],[200,201],true),'request_rejected',409);
        return $this->receipt($app,$id,$body) ?? throw new PolicyFailure('receipt_missing',409);
    }
}
