<?php
declare(strict_types=1);
namespace FormLogic\Services\Suites;

use FormLogic\Services\NativeAppService;
use FormLogic\Services\Workspace\PolicyFailure;

/** One bounded step per lease. The actor lock spans independent importer transactions. */
final class SuiteWorker
{
    public function __construct(private SuiteStore $store, private SuiteImporter $importer, private SuiteRoutes $routes) {}

    public function run(int $limit = 20): int
    {
        SuiteFlags::requireInstall();
        return $this->drain($limit,false);
    }

    /** Drain explicit withdrawals even when all new installations are switched off. */
    public function runCancellations(): int
    {
        SuiteFailure::check(!NativeAppService::hasSandboxRootOverrides(),'workspace_required',403);
        return $this->drain(20,true);
    }

    private function drain(int $limit, bool $cancellationsOnly): int
    {
        $filter = $cancellationsOnly ? 'cancel_requested=1 AND' : '';
        $done = 0;
        while ($done < max(1,min($limit,100))) {
            $due = $this->store->rows("SELECT id,owner_id FROM suite_jobs WHERE $filter
                ((state IN ('queued','retry_wait') AND retry_at<=?) OR (state='running' AND lease_until<=?))
                ORDER BY cancel_requested DESC,updated_at,created_at,id LIMIT 32",[time(),time()]);
            $progress = false;
            foreach ($due as $row) {
                try {
                    $progress = $this->store->exclusive($row['owner_id'],fn()=>$this->execute($row['id'],$cancellationsOnly));
                    if ($progress) break;
                } catch (SuiteFailure $e) {
                    if ($e->getMessage() !== 'suite_busy') throw $e;
                }
            }
            if (!$progress) break;
            ++$done;
        }
        return $done;
    }

    private function execute(string $id, bool $cancellationsOnly): bool
    {
        $s = $this->store;
        [$job,$step] = $s->transaction(function () use ($s,$id,$cancellationsOnly) {
            $job = $s->one('SELECT * FROM suite_jobs WHERE id=? FOR UPDATE',[$id]);
            if (($cancellationsOnly && !$job['cancel_requested']) || in_array($job['state'],SuiteJobs::TERMINAL,true) || (int)$job['lease_until']>time()
                || (int)$job['retry_at']>time()) return [null,null];
            $step = $s->one("SELECT * FROM suite_steps WHERE job_id=? AND state<>'done' ORDER BY position LIMIT 1",[$id]);
            SuiteFailure::check($step,'missing_step',409);
            $job['epoch'] = (int)$job['epoch']+1;
            $s->sql("UPDATE suite_jobs SET state='running',epoch=?,reason=NULL,lease_until=?,updated_at=? WHERE id=?",
                [$job['epoch'],time()+180,time(),$id]);
            $s->sql("UPDATE suite_steps SET state='running',started_at=?,attempts=attempts+1 WHERE job_id=? AND step_key=?",
                [time(),$id,$step['step_key']]);
            return [$job,$step];
        });
        if (!$job) return false;
        $start = hrtime(true);
        $key = $step['step_key'];
        $owner = $job['owner_id'];
        try {
            $row = $s->one('SELECT * FROM suite_plans WHERE id=? AND owner_id=?',[$job['plan_id'],$owner]);
            $p = SuiteStore::decode($row['plan_json']);
            SuiteFailure::check(hash_equals($job['digest'], SuiteStore::digest([$job['plan_id'],$p])) &&
                $p['actor']===$owner && $p['target']===$job['target'], 'plan_integrity',409);
            if ($job['cancel_requested']) {
                $this->cancel($job);
                return true;
            }
            SuiteRollout::requirePlan($p);
            $s->release();
            SuiteFailure::check($p['release'] === SuiteCatalogue::DIGEST && $s->actor($owner)===$p['tokenVersion'] &&
                $p['accessSnapshot']===SuitePlanner::accessSnapshot(),'replan_required',409);
            $result = [];
            if ($key !== 'business') {
                $suite = $s->suite($owner,$job['suite_id']);
                SuiteFailure::check((int)$suite['revision']===$p['revision'] && $suite['state']==='installing'
                    && ($p['businessId']===null || $suite['business_id']===$p['businessId'])
                    && $suite['site']===$p['siteId'] && $suite['label']===$p['businessName'], 'stale_installation',409);
                if (str_starts_with($key,'app:')) {
                    $app = $p['rawApps'][substr($key,4)];
                    // Importer records its receipt in the same transaction as pack_installations.
                    // A lease takeover passes exactly this token to reconcile an interrupted commit.
                    $result = $this->importer->install($owner,$suite['business_id'],$suite['site'],$app,$step['token']);
                }
            }
            $s->transaction(function () use ($s,&$job,$owner,$p,$key,$result,$start) {
                if ($this->fence($job)) {
                    // A cancellation that won the row lock before publication must
                    // take effect. Keep any imported app and its durable receipt.
                    $this->cancelLocked($job);
                    return;
                }
                if ($key==='business') $this->reserve($job,$p);
                elseif (str_starts_with($key,'app:')) $this->enrol($job,$p,substr($key,4),$result);
                elseif ($key==='suspend') $this->routes->stop($job['suite_id'],$owner,$p['suspend'],$p['action']!=='pause');
                elseif ($key==='drafts') $this->validateDrafts($job,$p);
                elseif ($key==='home') $this->finish($job,$p);
                else throw new SuiteFailure('unknown_step',409);
                $s->sql("UPDATE suite_steps SET state='done',result_json=?,reason=NULL,finished_at=?,duration_ms=?
                    WHERE job_id=? AND step_key=?", [SuiteStore::json($result),time(),(int)((hrtime(true)-$start)/1e6),$job['id'],$key]);
                if ($key!=='home') {
                    $s->sql("UPDATE suite_jobs SET state='queued',suite_id=?,lease_until=0,updated_at=? WHERE id=?",
                        [$job['suite_id'],time(),$job['id']]);
                }
                $s->audit($job,$key,$p['revision']+1);
            });
        } catch (\Throwable $error) {
            $this->failed($job,$step,$error);
        }
        return true;
    }

    private function fence(array $job): bool
    {
        $current = $this->store->one('SELECT state,epoch,cancel_requested FROM suite_jobs WHERE id=? FOR UPDATE',[$job['id']]);
        SuiteFailure::check($current['state']==='running' && (int)$current['epoch']===$job['epoch'], 'lease_lost',409);
        return (bool)$current['cancel_requested'];
    }

    private function failed(array $job, array $step, \Throwable $error): void
    {
        $s = $this->store;
        $reason = $error instanceof SuiteFailure || $error instanceof PolicyFailure ? $error->getMessage() : 'operation_uncertain';
        if (!preg_match('/^[a-z0-9_]{1,90}$/D',$reason)) $reason='operation_uncertain';
        $retry = ($error instanceof \PDOException && in_array((int)($error->errorInfo[1] ?? 0),[1205,1213],true)) ||
            ($error instanceof SuiteFailure && $error->getCode()===503 && $reason==='import_retry');
        $wait = $retry && (int)$step['attempts']<4;
        $state = $wait ? 'retry_wait' : ($retry ? 'failed' : 'needs_attention');
        $s->transaction(function () use ($s,$job,$step,$reason,$state,$wait) {
            if ($this->fence($job) && !$job['cancel_requested']) {
                $this->cancelLocked($job);
                return;
            }
            $s->sql('UPDATE suite_steps SET state=?,reason=? WHERE job_id=? AND step_key=?',
                [$state,$reason,$job['id'],$step['step_key']]);
            $s->sql('UPDATE suite_jobs SET state=?,reason=?,lease_until=0,retry_at=?,updated_at=? WHERE id=?',
                [$state,$reason,$wait ? time()+(2**(int)$step['attempts'])+random_int(1,5) : 0,time(),$job['id']]);
            $s->audit($job,$state,$job['epoch'],$reason);
        });
    }

    private function reserve(array &$job, array $p): void
    {
        $s = $this->store;
        $actor = $job['owner_id'];
        if ($job['suite_id']) {
            $suite = $s->suite($actor,$job['suite_id'],true);
            $refs = array_column($s->rows('SELECT * FROM suite_app_refs WHERE suite_id=? ORDER BY logical_id FOR UPDATE',[$suite['id']]),null,'logical_id');
            $links = array_column($s->rows('SELECT * FROM suite_route_refs WHERE suite_id=? ORDER BY route_id FOR UPDATE',[$suite['id']]),null,'route_id');
            SuiteFailure::check((int)$suite['revision']===$p['revision'] && $suite['state']!=='installing' &&
                SuiteStore::digest([$refs,$links])===$p['priorRefs'], 'stale_revision',409);
            $s->sql("UPDATE suite_installations SET state='installing' WHERE id=?",[$suite['id']]);
            return;
        }
        $business = $p['businessId'];
        if ($business === null) {
            SuiteFailure::check(!$s->one('SELECT id FROM workspace_businesses WHERE owner_id=? AND label=? FOR UPDATE',
                [$actor,$p['businessName']]), 'select_existing_business',409);
            $business = SuiteStore::id();
            $s->sql('INSERT INTO workspace_businesses(id,owner_id,label,created_at) VALUES(?,?,?,?)',
                [$business,$actor,$p['businessName'],time()]);
        } else {
            SuiteFailure::check($s->one('SELECT id FROM workspace_businesses WHERE id=? AND owner_id=? AND label=? FOR UPDATE',
                [$business,$actor,$p['businessName']]),'business_not_found',404);
        }
        $job['suite_id'] = SuiteStore::id();
        $s->sql("INSERT INTO suite_installations(id,business_id,owner_id,site,instance_key,release_id,slug,name,selection_json,
            home_id,revision,state,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,0,'installing',?)",
            [$job['suite_id'],$business,$actor,$p['siteId'],$p['instanceKey'],$p['release'],$p['slug'],$p['name'],
            SuiteStore::json($p['selection']),$p['home'],time()]);
    }

    private function enrol(array $job,array $p,string $key,array $result): void
    {
        $s = $this->store;
        $owner = $job['owner_id'];
        $suite = $s->suite($owner,$job['suite_id'],true);
        $id = $result['appId'];
        SuiteFailure::check($result['version']===$p['rawApps'][$key]['version'] && $s->one(
            "SELECT a.id FROM apps a JOIN pack_installations i ON i.user_id=a.owner_id
             AND JSON_CONTAINS(i.app_ids,JSON_QUOTE(a.id)) WHERE a.id=? AND i.id=? AND i.pack_version=? AND a.owner_id=? AND a.status<>'archived' FOR UPDATE",
            [$id,$result['installationId'],$result['version'],$owner]), 'installation_changed',409);
        $existing = $s->one('SELECT * FROM workspace_instances WHERE app_id=? FOR UPDATE',[$id]);
        if ($existing) {
            SuiteFailure::check($existing['business_id']===$suite['business_id'] && $existing['site']===$p['siteId']
                && $existing['enrolled_by']===$owner && $existing['installation_id']===$result['installationId'],'membership_changed',409);
        } else {
            $s->sql('INSERT INTO workspace_instances(app_id,business_id,installation_id,site,enrolled_by,enrolled_at)
                VALUES(?,?,?,?,?,?)',[$id,$suite['business_id'],$result['installationId'],$p['siteId'],$owner,time()]);
        }
    }

    /** Validate the entire graph before publishing any references. Repeat under the home lock. */
    private function validateDrafts(array $job,array $p): array
    {
        $s = $this->store;
        $suite = $s->suite($job['owner_id'],$job['suite_id'],true);
        $iid = $suite['id'];
        $results = [];
        foreach ($s->rows("SELECT step_key,result_json FROM suite_steps WHERE job_id=? AND state='done' AND step_key LIKE 'app:%'",
            [$job['id']]) as $entry) {
            $results[substr($entry['step_key'],4)] = SuiteStore::decode($entry['result_json']);
        }
        foreach ($p['apps'] as $app) {
            $key = $app['id'];
            $this->enrol($job,$p,$key,$results[$key] ?? throw new SuiteFailure('missing_endpoint',409));
        }
        foreach ($p['connections'] as $r) {
            $cap = SuiteRoutes::capability($r['id'],$results[$r['source']]['version'],$results[$r['destination']]['version']);
            SuiteFailure::check($cap['adapterRevision']===$r['adapterRevision'] && $cap['state']===$r['state'],
                'adapter_revision_changed',409);
        }
        return $results;
    }

    private function publish(array $job,array $p): void
    {
        $s = $this->store;
        $suite = $s->suite($job['owner_id'],$job['suite_id'],true);
        $iid = $suite['id'];
        SuiteRollout::requirePlan($p);
        SuiteFailure::check($p['businessId']===null || $suite['business_id']===$p['businessId'],'stale_installation',409);
        $results = $this->validateDrafts($job,$p);
        $this->importer->verifyBindings($suite,$p['rawApps'],$results);
        $previous = array_column($s->rows('SELECT * FROM suite_app_refs WHERE suite_id=? FOR UPDATE',[$iid]),null,'logical_id');
        $s->sql('DELETE FROM suite_app_refs WHERE suite_id=?',[$iid]);
        foreach ($p['apps'] as $app) {
            $key = $app['id'];
            $item = $results[$key];
            $created = $item['created'] || (($previous[$key]['app_id'] ?? null)===$item['appId'] && $previous[$key]['created_here']);
            $s->sql('INSERT INTO suite_app_refs(suite_id,logical_id,app_id,installation_id,version,created_here,selected_by)
                VALUES(?,?,?,?,?,?,?)',[$iid,$key,$item['appId'],$item['installationId'],$item['version'],(int)$created,
                SuiteStore::json($app['selected_by'])]);
        }
        foreach ($p['suspend'] as $key) {
            $s->sql("DELETE FROM suite_route_refs WHERE suite_id=? AND route_id=? AND state='detached'",[$iid,$key]);
        }
        foreach ($p['connections'] as $r) {
            $a = $results[$r['source']];
            $b = $results[$r['destination']];
            $digest = SuiteStore::digest([$suite['business_id'],$suite['site'],$a['installationId'],$b['installationId'],
                $r['id'],$r['adapterRevision'],$r['supportedFields']]);
            $args = [$iid,$r['id']];
            $prior = $s->one('SELECT * FROM suite_route_refs WHERE suite_id=? AND route_id=? FOR UPDATE',$args);
            if ($prior && $prior['state']==='active') {
                SuiteFailure::check($prior['source_id']===$a['appId'] && $prior['destination_id']===$b['appId']
                    && $prior['adapter_revision']===$r['adapterRevision'], 'review_required',409);
                $s->sql('UPDATE suite_route_refs SET selected_by=? WHERE suite_id=? AND route_id=?',
                    [SuiteStore::json($r['requested_by']),...$args]);
                continue;
            }
            if ($prior) $s->sql('DELETE FROM suite_route_refs WHERE suite_id=? AND route_id=?',$args);
            $s->sql('INSERT INTO suite_route_refs(suite_id,route_id,source_id,destination_id,site,adapter_revision,
                mapping_digest,selected_by,state,reason) VALUES(?,?,?,?,?,?,?,?,?,?)',
                [$iid,$r['id'],$a['appId'],$b['appId'],$suite['site'],$r['adapterRevision'],$digest,
                SuiteStore::json($r['requested_by']),$r['state'],$r['reason']]);
        }
    }

    private function finish(array $job,array $p): void
    {
        $s = $this->store;
        $iid = $job['suite_id'];
        $state = match ($p['action']) { 'pause'=>'paused','detach'=>'detached', default=>'active' };
        // A cancellation between validation and this commit keeps the old selection and its app references together.
        if ($state==='active') $this->publish($job,$p);
        if ($state==='detached') {
            $s->sql('DELETE FROM suite_route_refs WHERE suite_id=?',[$iid]);
            $s->sql('DELETE FROM suite_app_refs WHERE suite_id=?',[$iid]);
        }
        $s->sql('UPDATE suite_installations SET release_id=?,name=?,slug=?,selection_json=?,home_id=?,
            state=?,revision=revision+1,updated_at=? WHERE id=? AND owner_id=?',
            [$p['release'],$p['name'],$p['slug'],SuiteStore::json($p['selection']),$p['home'],$state,time(),$iid,$job['owner_id']]);
        $this->close($job, $p['requiresSetup'] ? 'setup_required' : 'succeeded');
    }

    private function close(array $job,string $state): void
    {
        $s = $this->store;
        $s->sql('UPDATE suite_jobs SET state=?,active_target=NULL,reason=NULL,lease_until=0,updated_at=? WHERE id=?',
            [$state,time(),$job['id']]);
        $s->sql('UPDATE suite_plans SET state=? WHERE id=?',[$state,$job['plan_id']]);
        $s->audit($job,$state,$job['epoch']);
    }

    private function cancel(array $job): void
    {
        $s = $this->store;
        $s->transaction(function () use ($job) {
            $this->fence($job);
            $this->cancelLocked($job);
        });
    }

    private function cancelLocked(array $job): void
    {
        $s = $this->store;
        if ($job['suite_id']) {
            $suite = $s->suite($job['owner_id'],$job['suite_id'],true);
            if ($suite['state']==='installing') {
                // Retain imported apps, receipts and any stopped links. Never restore authority by cancelling.
                $ids = $s->sql('SELECT route_id FROM suite_route_refs WHERE suite_id=?',[$suite['id']])->fetchAll(\PDO::FETCH_COLUMN);
                if ($ids) $this->routes->stop($suite['id'],$job['owner_id'],$ids,false);
                $s->sql("UPDATE suite_installations SET state='paused',revision=revision+1,updated_at=? WHERE id=?",
                    [time(),$suite['id']]);
            }
        }
        $s->sql("UPDATE suite_steps SET state='cancelled' WHERE job_id=? AND state<>'done'",[$job['id']]);
        $this->close($job,'cancelled');
    }
}
