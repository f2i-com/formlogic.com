<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use FormLogic\Services\NativeAppService;
use PDO;

/** FL-113 owns serials, fitment history, the fault vocabulary and workshop workflow. */
final class AssessmentTransfer
{
    private const USER='workspace-rebuild';

    public function __construct(private NativeAppService $native) {}

    public function options(array $policy): array
    {
        return $this->native->withDatabase($policy['destination']['app'],static function(PDO $db) use ($policy) {
            $db->exec('PRAGMA query_only=ON');
            $machine=$policy['map']['destination'];
            $q=$db->prepare("SELECT c.id,c.serial_number code,c.family label,c.version,f.id fitment,
                f.version fitmentVersion,f.removed_at removed
                FROM components c JOIN fitments f ON f.component_id=c.id JOIN machines m ON m.id=f.machine_id
                WHERE c.status='core' AND f.status='removed' AND f.removed_at<>'' AND f.removed_at<=date('now')
                    AND m.id=? AND m.machine_code=? COLLATE BINARY AND m.status='active' AND c.is_demo=0 AND f.is_demo=0 AND m.is_demo=0
                    AND NOT EXISTS (SELECT 1 FROM fitments n WHERE n.component_id=c.id AND n.status<>'voided' AND n.id<>f.id
                        AND (n.status='fitted' OR n.fitted_at>=f.fitted_at OR n.removed_at>f.removed_at))
                    AND NOT EXISTS (SELECT 1 FROM rebuilds r WHERE r.component_id=c.id AND (r.status='open' OR r.opened_at>=f.removed_at))
                    AND NOT EXISTS (SELECT 1 FROM workspace_assessments a WHERE a.fitment_id=f.id)
                ORDER BY f.removed_at DESC,c.serial_number LIMIT 250");
            $q->execute([$machine['id'],$machine['code']]);
            return ['components'=>$q->fetchAll(PDO::FETCH_ASSOC),'today'=>gmdate('Y-m-d'),
                'faults'=>$db->query("SELECT code,version FROM workspace_fault_codes WHERE active=1 ORDER BY code")->fetchAll(PDO::FETCH_ASSOC)];
        },requirePrimary:true);
    }

    public function body(array $policy,string $id,mixed $facts): array
    {
        $keys=['component','componentVersion','fitment','fitmentVersion','opened','faultCode','faultVersion','omitFault'];
        PolicyFailure::check(is_array($facts) && count($facts)===count($keys) && !array_diff($keys,array_keys($facts))
            && is_string($facts['opened']) && preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D',$facts['opened'],$m)
            && checkdate((int)$m[2],(int)$m[3],(int)$m[1]) && $facts['opened']<=gmdate('Y-m-d')
            && is_string($facts['faultCode']) && $facts['omitFault']===($facts['faultCode']==='')
            && ($facts['faultCode']!=='' || $facts['faultVersion']===0),'invalid_assessment',422);
        $choices=$this->options($policy);
        $core=array_column($choices['components'],null,'id')[is_string($facts['component'])?$facts['component']:'']??null;
        PolicyFailure::check($core && $core['version']===$facts['componentVersion'] && $core['fitment']===$facts['fitment']
            && $core['fitmentVersion']===$facts['fitmentVersion'] && $core['removed']<=$facts['opened'],'stale_component',409);
        $faults=array_column($choices['faults'],'version','code');
        PolicyFailure::check($facts['omitFault'] || (isset($faults[$facts['faultCode']])
            && $faults[$facts['faultCode']]===$facts['faultVersion']),'stale_fault',409);
        unset($facts['omitFault']);
        return $facts+['event'=>$id,'machine'=>$policy['map']['destination']['id'],
            'machineCode'=>$policy['map']['destination']['code'],'site'=>$policy['destination']['site']];
    }

    public function receipt(array $policy,string $id,array $body): ?string
    {
        PolicyFailure::check($body['event']===$id && $body['machine']===$policy['map']['destination']['id']
            && $body['machineCode']===$policy['map']['destination']['code'] && $body['site']===$policy['destination']['site'],
            'receipt_conflict',409);
        return $this->native->withDatabase($policy['destination']['app'],static function(PDO $db) use ($id,$body) {
            $db->exec('PRAGMA query_only=ON');
            $q=$db->prepare("SELECT a.command_hash,a.rebuild_id,a.machine_id,a.component_id,a.fitment_id,a.fault_code,r.id
                FROM workspace_assessments a
                LEFT JOIN fitments f ON f.id=a.fitment_id AND f.machine_id=a.machine_id AND f.component_id=a.component_id
                    AND f.is_demo=0 AND f.status='removed'
                LEFT JOIN rebuilds r ON r.id=a.rebuild_id AND r.component_id=f.component_id AND r.is_demo=0
                    AND r.opened_by=? AND r.opened_at=? AND r.location='internal'
                WHERE a.event_id=?");
            $q->execute([self::USER,$body['opened'],$id]);
            $row=$q->fetch(PDO::FETCH_ASSOC);
            if (!$row) return null;
            ksort($body);
            PolicyFailure::check($row['id'] && $row['id']===$row['rebuild_id'] && $row['machine_id']===$body['machine']
                && $row['component_id']===$body['component'] && $row['fitment_id']===$body['fitment']
                && ($row['fault_code']??'')===$body['faultCode']
                && $row['command_hash']===hash('sha256',json_encode($body,JSON_THROW_ON_ERROR)),'receipt_conflict',409);
            return $row['id'];
        },requirePrimary:true);
    }

    /** Hold the shift writer during the final validation and native commit. No shift edits. */
    public function post(array $policy,array $doc,array $body): string
    {
        return $this->native->withDatabase($policy['source']['app'],function(PDO $db) use ($policy,$doc,$body) {
            $db->exec('BEGIN IMMEDIATE');
            try {
                $q=$db->prepare("SELECT a.id,a.action_code,a.status,a.origin_shift_id,a.current_shift_id,a.version
                    FROM actions a JOIN shifts o ON o.id=a.origin_shift_id JOIN shifts c ON c.id=a.current_shift_id
                    WHERE a.id=? AND a.equipment_tag=? COLLATE BINARY AND a.status IN ('open','blocked','in_progress') AND a.is_demo=0
                    AND o.is_demo=0 AND o.status<>'cancelled' AND c.is_demo=0 AND c.status<>'cancelled'
                    AND EXISTS (SELECT 1 FROM settings WHERE setup_completed=1 AND trim(site_name)=?)");
                $q->execute([$doc['id'],$body['machineCode'],$body['site']]);
                PolicyFailure::check($q->fetch(PDO::FETCH_ASSOC)===$doc,'stale_record',409);
                ConnectionScope::expires($policy['expiresAt']??null);
                $app=$policy['destination']['app'];
                $response=$this->native->containerRequest($app,[
                    'method'=>'POST','path'=>'/api/workspace/assessments','query'=>'',
                    'headers'=>(object)['content-type'=>'application/json','idempotency-key'=>$body['event']],
                    'bodyBase64'=>base64_encode(json_encode($body,JSON_THROW_ON_ERROR)),
                ],['formlogic'=>['appId'=>$app,'userId'=>self::USER,'roleId'=>'staff']],$policy['destination']['generation'],requirePrimary:true);
                if ($response['status']>=500) throw new PolicyFailure('destination_unavailable',503);
                PolicyFailure::check(in_array($response['status'],[200,201],true),'assessment_rejected',409);
                return $this->receipt($policy,$body['event'],$body) ?? throw new PolicyFailure('receipt_missing',409);
            } finally {
                $db->exec('ROLLBACK');
            }
        },requirePrimary:true);
    }
}
