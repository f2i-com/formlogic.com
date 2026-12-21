<?php
declare(strict_types=1);

namespace App;

use SlimCompat\App;
use SoftnKit\AppKernel;
use SoftnKit\AuditLog;
use SoftnKit\Db;
use SoftnKit\HttpException;
use SoftnKit\TrustedContext;
use SoftnKit\Validator;

/** Private FL-113 extension. No call to remove, fit, complete or release a component. */
final class WorkspaceAssessment
{
    private const ACTOR='workspace-rebuild';

    public function __construct(private Db $db, private RebuildRepository $repo) {}

    public function register(App $app): void
    {
        $app->get('/api/workspace/fault-codes',[$this,'listFaults']);
        $app->post('/api/workspace/fault-codes',[$this,'setFault']);
        $app->post('/api/workspace/assessments',[$this,'request']);
    }

    public function listFaults($request,$response)
    {
        $actor=AppKernel::actor($request);
        if (empty($actor['isOwner']) || !empty($actor['isSandboxDemo'])) return $response->withJson(['error_code'=>'not_permitted'],403);
        TrustedContext::requireOwner($actor);
        return $response->withJson($this->db->query('SELECT code,active,version FROM workspace_fault_codes ORDER BY active DESC,code'),200);
    }

    /** Local owner-maintained vocabulary. No seed codes and no automatic text classification. */
    public function setFault($request,$response)
    {
        $actor=AppKernel::actor($request);
        if (empty($actor['isOwner']) || !empty($actor['isSandboxDemo'])) return $response->withJson(['error_code'=>'not_permitted'],403);
        TrustedContext::requireOwner($actor);
        $p=AppKernel::input($request);
        if (!is_string($p['code']??null) || !preg_match('/^[A-Z0-9][A-Z0-9_-]{0,31}$/D',$p['code'])
            || !is_bool($p['active']??null) || !is_int($p['version']??null) || $p['version']<0) {
            return $response->withJson(['error_code'=>'invalid_fault'],422);
        }
        $value=$this->db->transaction(function(Db $db) use ($actor,$p) {
            $db->execute('UPDATE settings SET version=version WHERE id=1');
            $row=$db->first('SELECT * FROM workspace_fault_codes WHERE code=?',[$p['code']]);
            if (($row['version']??0)!==$p['version']) HttpException::conflict('Fault list changed.','stale_version');
            if ($row) {
                $db->execute('UPDATE workspace_fault_codes SET active=?,version=version+1 WHERE code=?',[(int)$p['active'],$p['code']]);
            } else {
                $db->execute('INSERT INTO workspace_fault_codes VALUES(?,?,1)',[$p['code'],(int)$p['active']]);
            }
            $next=$db->first('SELECT * FROM workspace_fault_codes WHERE code=?',[$p['code']]);
            AuditLog::record($db,$actor,'fault.configure','fault',$p['code'],'Updated local fault vocabulary',$row,$next,false);
            return $next;
        });
        return $response->withJson($value,200);
    }

    public function request($request,$response)
    {
        $actor=AppKernel::actor($request);
        if (($actor['hostMode']??null)!=='formlogic' || ($actor['userId']??null)!==self::ACTOR
            || ($actor['role']??null)!=='staff' || !$this->repo->isStaff($actor) || !empty($actor['isSandboxDemo'])) {
            return $response->withJson(['error_code'=>'not_permitted'],403);
        }
        $p=AppKernel::input($request);
        $keys=['event','site','machine','machineCode','component','componentVersion','fitment','fitmentVersion','opened','faultCode','faultVersion'];
        if (count($keys)!==count($p) || array_diff($keys,array_keys($p))
            || !is_string($p['event']) || !preg_match('/^[0-9a-f]{64}$/D',$p['event'])
            || !is_string($p['opened']) || !preg_match('/^\d{4}-\d\d-\d\d$/D',$p['opened']) || $p['opened']>Validator::todayUtc()
            || !is_int($p['componentVersion']) || !is_int($p['fitmentVersion']) || !is_int($p['faultVersion'])
            || !is_string($p['faultCode']) || ($p['faultCode']==='' && $p['faultVersion']!==0)) {
            return $response->withJson(['error_code'=>'invalid_assessment'],422);
        }
        foreach (['machine','machineCode','component','fitment','site'] as $key) {
            if (!is_string($p[$key]) || trim($p[$key])==='' || strlen($p[$key])>100) {
                return $response->withJson(['error_code'=>'invalid_assessment'],422);
            }
        }
        ksort($p);
        $digest=hash('sha256',json_encode($p,JSON_THROW_ON_ERROR));
        try {
            $id=$this->db->transaction(function(Db $db) use ($actor,$p,$digest) {
                // Reserve the writer before the replay, source genealogy and
                // fault checks. The native rebuild and receipt commit together.
                $db->execute('UPDATE settings SET version=version WHERE id=1');
                $receipt=$db->first('SELECT command_hash,rebuild_id FROM workspace_assessments WHERE event_id=?',[$p['event']]);
                if ($receipt) {
                    if ($receipt['command_hash']!==$digest) HttpException::conflict('Request mismatch.','receipt_conflict');
                    return $receipt['rebuild_id'];
                }
                $eligible=$db->first("SELECT c.id FROM components c JOIN fitments f ON f.component_id=c.id
                    JOIN machines m ON m.id=f.machine_id JOIN settings s ON s.id=1
                    WHERE c.id=? AND c.version=? AND c.status='core' AND f.id=? AND f.version=? AND f.status='removed'
                      AND f.removed_at<>'' AND f.removed_at<=? AND m.id=? AND m.machine_code=? COLLATE BINARY AND m.status='active'
                      AND s.setup_completed=1 AND trim(s.site_name)=? AND c.is_demo=0 AND f.is_demo=0 AND m.is_demo=0
                      AND NOT EXISTS (SELECT 1 FROM fitments n WHERE n.component_id=c.id AND n.status<>'voided' AND n.id<>f.id
                        AND (n.status='fitted' OR n.fitted_at>=f.fitted_at OR n.removed_at>f.removed_at))
                      AND NOT EXISTS (SELECT 1 FROM rebuilds r WHERE r.component_id=c.id AND (r.status='open' OR r.opened_at>=f.removed_at))
                      AND NOT EXISTS (SELECT 1 FROM workspace_assessments a WHERE a.fitment_id=f.id)",
                    [$p['component'],$p['componentVersion'],$p['fitment'],$p['fitmentVersion'],$p['opened'],$p['machine'],$p['machineCode'],$p['site']]);
                if (!$eligible) HttpException::conflict('Check selected core.','stale_component');
                if ($p['faultCode']!=='' && !$db->first('SELECT 1 FROM workspace_fault_codes WHERE code=? AND version=? AND active=1',
                    [$p['faultCode'],$p['faultVersion']])) HttpException::conflict('Check selected code.','stale_fault');
                $scope='Component assessment'.($p['faultCode']===''?'':'. Fault code '.$p['faultCode']);
                $result=$this->repo->createRebuild(['component_id'=>$p['component'],'location'=>'internal',
                    'work_scope'=>$scope,'opened_at'=>$p['opened']],$actor);
                $id=$result['rebuild']['id'];
                $db->execute('INSERT INTO workspace_assessments(event_id,command_hash,machine_id,component_id,fitment_id,fault_code,rebuild_id,recorded_at)
                    VALUES(?,?,?,?,?,?,?,?)',[$p['event'],$digest,$p['machine'],$p['component'],$p['fitment'],
                        $p['faultCode']===''?null:$p['faultCode'],$id,Validator::nowIso()]);
                return $id;
            });
            return $response->withJson(['rebuild_id'=>$id],201);
        } catch (HttpException $e) {
            return $response->withJson(['error_code'=>'assessment_conflict'],409);
        } catch (\Throwable $e) {
            return $response->withJson(['error_code'=>'unavailable'],503);
        }
    }
}
