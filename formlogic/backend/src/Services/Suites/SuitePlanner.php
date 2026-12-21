<?php
declare(strict_types=1);
namespace FormLogic\Services\Suites;

use FormLogic\Services\Workspace\MiningContract;

final class SuitePlanner
{
    public function __construct(private SuiteStore $store, private SuiteImporter $importer) {}

    private static function text(mixed $value, int $length): string
    {
        SuiteFailure::check(is_string($value) && trim($value) !== '' && strlen($value) <= $length &&
            !preg_match('/[\x00-\x1f\x7f]/',$value), 'invalid_scope');
        return trim($value);
    }

    public function plan(string $actor, array $request, ?string $installation = null): array
    {
        $s = $this->store;
        SuiteFailure::check(!array_diff(array_keys($request), ['selections','businessId','businessName','siteId','siteName',
            'bindings','exclude','acknowledgeCustom','instanceKey','folderId','revision','action','restoreJobId']), 'invalid_plan_input');
        SuiteFailure::check(!isset($request['siteId'],$request['siteName']),'invalid_scope');
        $created = time();
        $id = SuiteStore::id();
        $plan = $this->resolve($actor,$request,$installation,$created+900);
        $digest = SuiteStore::digest([$id,$plan]);
        $s->transaction(function () use ($s,$actor,$id,$plan,$request,$created,$digest,$installation) {
            $s->release(true);
            $s->sql("INSERT INTO suite_plans(id,owner_id,release_id,target,digest,request_json,plan_json,created_at,expires_at,state)
                VALUES(?,?,?,?,?,?,?,?,?,'open')",[$id,$actor,SuiteCatalogue::DIGEST,$plan['target'],$digest,
                SuiteStore::json([$request,$installation]),SuiteStore::json($plan),$created,$plan['expiresAt']]);
        });
        unset($plan['actor'],$plan['tokenVersion'],$plan['target'],$plan['accessSnapshot'],$plan['rawApps']);
        return ['planId'=>$id,'digest'=>$digest]+$plan;
    }

    public function revalidate(array $row): array
    {
        SuiteFailure::check((int)$row['expires_at'] > time(), 'plan_expired',410);
        $this->store->release();
        [$request,$installation] = SuiteStore::decode($row['request_json']);
        $next = $this->resolve($row['owner_id'],$request,$installation,(int)$row['expires_at']);
        SuiteFailure::check(hash_equals($row['digest'], SuiteStore::digest([$row['id'],$next])), 'plan_changed',409);
        SuiteFailure::check($next['canInstallApps'], 'setup_required');
        return $next;
    }

    private function resolve(string $actor, array $input, ?string $id, int $expires): array
    {
        $s = $this->store;
        $tokenVersion = $s->actor($actor);
        $row = $id === null ? [] : $s->suite($actor,$id);
        $action = $input['action'] ?? ($id ? 'update' : 'install');
        $revision = (int)($row['revision'] ?? 0);
        $saved = $row ? SuiteStore::decode($row['selection_json']) : [];
        if ($row) {
            SuiteFailure::check(in_array($action,['update','repair','detach','resume','pause','upgrade','rollback'],true),'invalid_action');
            SuiteFailure::check(($input['revision'] ?? null) === $revision, 'stale_revision',409);
            SuiteFailure::check($row['state'] !== 'installing' && ($row['state']!=='detached' || $action==='resume')
                && ($row['state']!=='paused' || in_array($action,['detach','resume'],true))
                && ($action!=='resume' || in_array($row['state'],['paused','detached'],true)), 'invalid_lifecycle',409);
            foreach (['businessId'=>'business_id','siteId'=>'site','instanceKey'=>'instance_key'] as $key=>$column) {
                SuiteFailure::check(($input[$key] ?? $row[$column])===$row[$column], 'target_changed',409);
            }
        } else {
            SuiteFailure::check($action==='install','invalid_action');
        }
        if ($action==='rollback') {
            SuiteFailure::check(!array_diff(array_keys($input),['action','revision','restoreJobId'])
                && is_string($input['restoreJobId'] ?? null), 'invalid_restore_request');
            [$saved,$input['bindings']] = $this->restore($row,$input['restoreJobId']);
        } else {
            SuiteFailure::check(!array_key_exists('restoreJobId',$input), 'invalid_restore_request');
        }
        $change = in_array($action,['install','update'],true);
        $keys = SuiteCatalogue::ids($change ? ($input['selections'] ?? $saved['selections'] ?? []) : $saved['selections']);
        $exclude = SuiteCatalogue::ids($change ? ($input['exclude'] ?? $saved['exclude'] ?? []) : $saved['exclude']);
        $pick = SuiteCatalogue::select($keys, $exclude, $id!==null && in_array($action,['pause','detach'],true));
        if (in_array('X002',$keys,true)) {
            SuiteFailure::check(isset($pick['routes']['X002']),'extension_requires_both_apps');
        }
        $business = $row['business_id'] ?? $input['businessId'] ?? null;
        if ($business !== null) {
            $business = self::text($business,36);
            $company = $s->one('SELECT label FROM workspace_businesses WHERE id=? AND owner_id=?',[$business,$actor]);
            SuiteFailure::check($company, 'business_not_found',404);
            $businessName = $company['label'];
            SuiteFailure::check(($input['businessName'] ?? $businessName)===$businessName,'invalid_scope');
        } else {
            $businessName = self::text($input['businessName'] ?? '',100);
            SuiteFailure::check(!$s->one('SELECT id FROM workspace_businesses WHERE owner_id=? AND label=?',[$actor,$businessName]),
                'select_existing_business',409);
        }
        $site = self::text($row['site'] ?? $input['siteId'] ?? $input['siteName'] ?? '',100);
        if ($row && isset($input['siteName'])) SuiteFailure::check($input['siteName']===$site,'target_changed',409);
        $stopOnly = in_array($action,['pause','detach'],true);
        if (!$stopOnly) SuiteRollout::requireSelection($actor,$business,$site,$keys,$exclude);
        $instance = self::text($row['instance_key'] ?? $input['instanceKey'] ?? $keys[0],64);
        SuiteFailure::check(preg_match('/^[a-zA-Z0-9_.-]+$/D',$instance),'invalid_instance');
        if (!$row && $business) {
            SuiteFailure::check(!$s->one('SELECT id FROM suite_installations WHERE business_id=? AND owner_id=? AND site=? AND instance_key=?',
                [$business,$actor,$site,$instance]), 'use_change_plan',409);
        }
        $target = SuiteStore::digest([$actor,$businessName,$site,$instance]);
        $folder = $row['folder_id'] ?? $input['folderId'] ?? null;
        SuiteFailure::check($folder===null || $folder==='', 'root_folder_only');
        $bindings = $input['bindings'] ?? [];
        SuiteFailure::check(is_array($bindings) && !array_diff_key($bindings,$pick['apps']), 'invalid_binding');
        foreach ($bindings as $key=>$value) $bindings[$key] = self::text($value,36);
        $refs = $id ? array_column($s->rows('SELECT * FROM suite_app_refs WHERE suite_id=? ORDER BY logical_id',[$id]),null,'logical_id') : [];
        $previous = $id ? array_column($s->rows('SELECT * FROM suite_route_refs WHERE suite_id=? ORDER BY route_id',[$id]),null,'route_id') : [];
        $slugs = [];
        foreach ($pick['apps'] as $key=>$app) {
            $slugs[$key] = $app['slug'];
            if (isset($refs[$key])) $bindings[$key] ??= $refs[$key]['app_id'];
        }
        $check = $stopOnly ? ['apps'=>[],'limits'=>[],'blockers'=>[]] :
            $this->importer->preflight($actor,$business,$site,$slugs,$bindings,null);
        $blockers = $warnings = $apps = $connections = [];
        foreach ($check['blockers'] as $blocker) {
            $blockers[] = is_string($blocker) ? $blocker : $blocker['reason'];
        }
        if ($change && $exclude && ($input['acknowledgeCustom'] ?? null)!==true) $blockers[]='confirm_exclusions';
        foreach ($pick['apps'] as $key=>$app) {
            $item = $check['apps'][$key] ?? [];
            if (!$stopOnly && !in_array($item['action'] ?? '',['create','reuse'],true)) {
                $blockers[] = $item['reason'] ?? 'required_app_unavailable';
            }
            if (($item['cost'] ?? 0) !== 0 || ($item['priceCents'] ?? 0) !== 0) $blockers[]='paid_dependency';
            if (isset($refs[$key]) && !$stopOnly && $refs[$key]['app_id']!==($item['appId'] ?? null)
                && in_array($item['action'] ?? '',['create','reuse'],true)) {
                $warnings[] = $app['name'].' will use a different copy. Records stay in the previous app.';
            }
            $apps[$key] = [
                'action'=>($item['reason'] ?? null)==='choose_instance' ? 'choose' : $item['action'] ?? ($stopOnly ? 'reuse' : 'blocked'),
                'appId'=>$item['appId'] ?? $refs[$key]['app_id'] ?? null,
                'version'=>$item['version'] ?? $refs[$key]['version'] ?? '',
                'reason'=>$item['reason'] ?? null,'matches'=>$item['candidates'] ?? [],
                'storageBytes'=>$item['storageBytes'] ?? null,'priceCents'=>0,
            ] + $app;
        }
        foreach ($pick['routes'] as $key=>$r) {
            $cap = SuiteRoutes::capability($key,$apps[$r['source']]['version'],$apps[$r['destination']]['version']);
            if ($key==='X002' && !$cap['ready'] && !$stopOnly) $blockers[]='extension_unqualified';
            $connections[$key] = $cap + $r;
        }
        $drop = $stopOnly ? array_keys($previous) : array_keys(array_diff_key($previous,$connections));
        foreach (array_intersect_key($previous,$connections) as $rid=>$prior) {
            $r = $connections[$rid];
            if ($prior['adapter_revision'] !== (string)$r['adapterRevision'] ||
                $prior['source_id'] !== $apps[$r['source']]['appId'] ||
                $prior['destination_id'] !== $apps[$r['destination']]['appId']) $drop[] = $rid;
        }
        $drop = array_values(array_unique($drop));
        if ($drop) $warnings[] = 'Connections requiring suspension or detachment — '.implode(', ',$drop);
        $removed = $action==='detach' ? array_keys($refs) : array_keys(array_diff_key($refs,$apps));
        if ($removed) $warnings[] = 'Apps kept separately — '.implode(', ',$removed);
        if ($action==='rollback') $warnings[] = 'This restores app choices only. Records and permissions keep their current values.';
        if ($pick['removed']) $warnings[] = 'Excluded connections — '.implode(', ',$pick['removed']);
        if (count($pick['groups'])>1) $warnings[] = count($pick['groups']).' separate workflows. No additional links will be created.';
        if (!$stopOnly && $connections) $warnings[] = 'Connections require separate setup and consent. No historical records will be sent.';
        $request = ['selections'=>$keys,'exclude'=>$exclude];
        return ($action==='rollback' ? ['restoreJobId'=>$input['restoreJobId']] : []) + [
            'actor'=>$actor,'tokenVersion'=>$tokenVersion,'target'=>$target,'action'=>$action,'revision'=>$revision,
            'installationId'=>$id,'expiresAt'=>$expires,'release'=>SuiteCatalogue::DIGEST,
            'accessSnapshot'=>self::accessSnapshot(),'businessId'=>$business,'businessName'=>$businessName,
            'siteId'=>$site,'instanceKey'=>$instance,'folderId'=>null,'selection'=>$request,
            'name'=>$pick['name'],'home'=>$pick['home'],'slug'=>$pick['slug'],'firstTask'=>$pick['firstTask'],
            'groups'=>$pick['groups'],'apps'=>array_values($apps),'rawApps'=>$check['apps'],
            'connections'=>array_values($connections),'suspend'=>$drop,'removedApps'=>$removed,
            'priorRefs'=>SuiteStore::digest([$refs,$previous]),'limits'=>self::limits($check['limits']),'charges'=>0,
            'blockers'=>array_values(array_unique($blockers)),'warnings'=>$warnings,
            'canInstallApps'=>!$blockers,'requiresSetup'=>!$stopOnly && (bool)$connections,
        ];
    }

    /** Restore references from one completed job. Never replay its old grants, code or writes. */
    private function restore(array $suite, string $job): array
    {
        $s = $this->store;
        $source = $s->one("SELECT j.plan_id,j.digest,p.plan_json FROM suite_jobs j JOIN suite_plans p ON p.id=j.plan_id
            AND p.owner_id=j.owner_id AND p.digest=j.digest WHERE j.id=? AND j.suite_id=? AND j.owner_id=?
            AND j.state IN ('succeeded','setup_required')",[$job,$suite['id'],$suite['owner_id']]);
        SuiteFailure::check($source,'restore_job_not_found',404);
        $plan = SuiteStore::decode($source['plan_json']);
        SuiteFailure::check(hash_equals($source['digest'],SuiteStore::digest([$source['plan_id'],$plan]))
            && $plan['actor']===$suite['owner_id'] && $plan['siteId']===$suite['site']
            && ($plan['businessId'] ?? $suite['business_id'])===$suite['business_id']
            && $plan['instanceKey']===$suite['instance_key'] && $plan['revision']+1 < (int)$suite['revision']
            && !in_array($plan['action'],['pause','detach'],true),'restore_unavailable',409);
        $bindings = [];
        foreach ($s->rows("SELECT step_key,result_json FROM suite_steps
            WHERE job_id=? AND state='done' AND step_key LIKE 'app:%'",[$job]) as $step) {
            $key = substr($step['step_key'],4);
            $result = SuiteStore::decode($step['result_json']);
            SuiteFailure::check(isset($plan['rawApps'][$key]) && is_string($result['appId'] ?? null)
                && $result['appId']!=='new','restore_unavailable',409);
            $bindings[$key] = $result['appId'];
        }
        SuiteFailure::check($bindings && !array_diff_key($plan['rawApps'],$bindings),'restore_unavailable',409);
        return [$plan['selection'],$bindings];
    }

    private static function limits(array $limits): array
    {
        if (!$limits) return [];
        return ['enforced'=>$limits['enforced'],'plan'=>$limits['plan'],'formsUsed'=>$limits['forms']['used'],
            'formsLimit'=>$limits['forms']['limit'],'storageUsedBytes'=>$limits['storage']['usedBytes'],
            'storageLimitBytes'=>$limits['storage']['limitBytes'],'requestedBytes'=>$limits['requestedBytes']];
    }

    public static function accessSnapshot(): string
    {
        $snapshot=[MiningContract::flags(),MiningContract::epoch(),SuiteFlags::delivery(),SuiteFlags::reviewInbox(),SuiteFlags::extraLookups(),SuiteFlags::privateLookups()];
        $reviews=[SuiteFlags::financeReview(),SuiteFlags::assetReview(),SuiteFlags::releaseReview(),SuiteFlags::supplementalReview(),SuiteFlags::sourcingReview(),SuiteFlags::mediaReview(),SuiteFlags::serviceReview(),SuiteFlags::rosterReview()];
        if (in_array(true,$reviews,true)) $snapshot[]=$reviews;
        $policy = SuiteRollout::fingerprint();
        if ($policy!==null) $snapshot[]=$policy;
        return SuiteStore::digest([...$snapshot,SuitePackage::DIGEST,SuiteRoutes::releaseDigest()]);
    }
}
