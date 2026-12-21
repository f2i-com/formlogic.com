<?php
declare(strict_types=1);
namespace FormLogic\Services\Suites;

/** No app writes during submission. Job + all intents are committed together. */
final class SuiteJobs
{
    public const TERMINAL = ['succeeded','setup_required','needs_attention','failed','cancelled'];

    public function __construct(private SuiteStore $store, private SuitePlanner $planner) {}

    public function enqueue(string $owner, string $id, string $digest, string $key): array
    {
        $s = $this->store;
        // Lost responses may be recovered during a pause. A fresh queue entry
        // still requires the full write and rollout checks in revalidate().
        $s->actor($owner,false);
        SuiteFailure::check(preg_match('/^[A-Za-z0-9:._-]{1,128}$/D',$key) && preg_match('/^[a-f0-9]{64}$/D',$digest),'invalid_confirmation');
        $key = hash('sha256',$key);
        $match = $s->one('SELECT id FROM suite_jobs WHERE owner_id=? AND plan_id=? AND request_key=? AND digest=?',
            [$owner,$id,$key,$digest]);
        if ($match) return $this->status($owner,$match['id']);
        return $s->exclusive($owner, function () use ($s,$owner,$id,$digest,$key) {
            $row = $s->one('SELECT * FROM suite_plans WHERE owner_id=? AND id=?',[$owner,$id]);
            SuiteFailure::check($row,'plan_not_found',404);
            SuiteFailure::check(hash_equals($row['digest'],$digest), 'plan_changed',409);
            $prior = $s->one('SELECT * FROM suite_jobs WHERE owner_id=? AND (plan_id=? OR (target=? AND request_key=?))',
                [$owner,$id,$row['target'],$key]);
            if ($prior) {
                SuiteFailure::check($prior['plan_id']===$id && $prior['request_key']===$key &&
                    hash_equals($prior['digest'],$digest),'request_conflict',409);
                return $this->status($owner,$prior['id']);
            }
            SuiteFailure::check(!$s->one('SELECT id FROM suite_jobs WHERE active_target=?',[$row['target']]), 'job_in_progress',409);
            $plan = $this->planner->revalidate($row);
            $jobId = SuiteStore::id();
            $s->transaction(function () use ($s,$owner,$id,$key,$digest,$plan,$jobId) {
                $now = time();
                SuiteFailure::check($s->sql("UPDATE suite_plans SET state='queued' WHERE id=? AND owner_id=? AND state='open'
                    AND expires_at>?",[$id,$owner,$now])->rowCount()===1, 'stale_plan',409);
                $s->sql("INSERT INTO suite_jobs (id,owner_id,target,active_target,request_key,digest,plan_id,suite_id,name,state,created_at,updated_at)
                    VALUES(?,?,?,?,?,?,?,?,?,'queued',?,?)",[$jobId,$owner,$plan['target'],$plan['target'],$key,$digest,$id,
                    $plan['installationId'],$plan['name'],$now,$now]);
                $steps = ['business'];
                if ($plan['suspend']) $steps[]='suspend';
                foreach ($plan['rawApps'] as $logical=>$app) $steps[]='app:'.$logical;
                if (!in_array($plan['action'],['detach','pause'],true)) $steps[]='drafts';
                $steps[]='home';
                foreach ($steps as $i=>$name) {
                    $s->sql("INSERT INTO suite_steps(job_id,step_key,position,token,state) VALUES(?,?,?,?,'queued')",
                        [$jobId,$name,$i,bin2hex(random_bytes(32))]);
                }
                $s->audit(['plan_id'=>$id,'id'=>$jobId,'owner_id'=>$owner],'queued',$plan['revision']);
            });
            return $this->status($owner,$jobId);
        });
    }

    public function status(string $owner, string $id): array
    {
        $row = $this->store->one('SELECT j.*,p.plan_json FROM suite_jobs j JOIN suite_plans p ON p.id=j.plan_id
            WHERE j.owner_id=? AND j.id=?',[$owner,$id]);
        SuiteFailure::check($row,'job_not_found',404);
        $plan = SuiteStore::decode($row['plan_json']);
        $accessible = [];
        if ($row['suite_id']) {
            $suite = $this->store->suite($owner,$row['suite_id']);
            $accessible = array_fill_keys(array_column($this->store->rows(
                "SELECT a.id FROM workspace_instances i JOIN apps a ON i.app_id=a.id AND i.enrolled_by=a.owner_id
                WHERE i.business_id=? AND i.site=? AND a.owner_id=? AND a.status<>'archived'",
                [$suite['business_id'],$suite['site'],$owner]),'id'),true);
        }
        $steps = $this->store->rows('SELECT step_key,state,reason,attempts,result_json,duration_ms FROM suite_steps
            WHERE job_id=? ORDER BY position',[$id]);
        $done = 0;
        $names = array_column($plan['apps'],'name','id');
        foreach ($steps as &$step) {
            if ($step['state']==='done') ++$done;
            $name = str_starts_with($step['step_key'],'app:') ? $names[substr($step['step_key'],4)] ?? null : null;
            $result = SuiteStore::decode($step['result_json'] ?? '{}');
            // Keep historical completion without exposing a link to an archived or transferred app.
            if (isset($result['appId']) && !isset($accessible[$result['appId']])) unset($result['appId']);
            $step = ['key'=>$step['step_key'],'state'=>$step['state'],'reason'=>$step['reason'],'attempts'=>(int)$step['attempts'],'name'=>$name,
                'durationMs'=>$step['duration_ms']] + array_intersect_key($result,array_flip(['appId','created','version']));
        }
        unset($step);
        $completed = in_array($row['state'],['succeeded','setup_required'],true);
        return ['jobId'=>$id,'planId'=>$row['plan_id'],'action'=>$plan['action'],
            'createdAt'=>(int)$row['created_at'],'updatedAt'=>(int)$row['updated_at'],
            'retryAt'=>(int)$row['retry_at'],'installationId'=>$row['suite_id'],'state'=>$row['state'],'name'=>$row['name'],
            'reason'=>$row['reason'],'slug'=>$plan['slug'],'completed'=>$done,'total'=>count($steps),'steps'=>$steps,
            'revision'=>$completed ? $plan['revision']+1 : (int)($suite['revision'] ?? $plan['revision']),'statusUrl'=>'/api/suite-jobs/'.$id,
            'cancelRequested'=>(bool)$row['cancel_requested']];
    }

    public function change(string $owner, string $id, string $action): array
    {
        $s = $this->store;
        $s->actor($owner,$action!=='cancel');
        $s->transaction(function () use ($owner,$id,$s,$action) {
            $row = $s->one('SELECT * FROM suite_jobs WHERE owner_id=? AND id=? FOR UPDATE',[$owner,$id]);
            SuiteFailure::check($row,'job_not_found',404);
            if ($row['suite_id']) $s->suite($owner,$row['suite_id']);
            if ($action==='cancel') {
                if (in_array($row['state'],['succeeded','setup_required','cancelled'],true)) return;
                $s->sql("UPDATE suite_jobs SET cancel_requested=1,retry_at=0,
                    state=IF(state='running',state,'queued') WHERE id=?",[$id]);
            } else {
                SuiteFailure::check($action==='retry' && in_array($row['state'],['needs_attention','retry_wait','failed'],true)
                    && !$row['cancel_requested'],'job_not_retryable',409);
                $plan = SuiteStore::decode($s->one('SELECT plan_json FROM suite_plans WHERE id=? AND owner_id=?',
                    [$row['plan_id'],$owner])['plan_json']);
                SuiteRollout::requirePlan($plan);
                $s->sql("UPDATE suite_jobs SET state='queued',retry_at=0,lease_until=0,reason=NULL WHERE id=?",[$id]);
                $s->sql("UPDATE suite_steps SET attempts=0 WHERE job_id=? AND state<>'done'",[$id]);
            }
            $s->audit($row,$action,(int)$row['epoch']);
        });
        return $this->status($owner,$id);
    }
}
