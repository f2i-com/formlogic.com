<?php
declare(strict_types=1);
namespace FormLogic\Services\Suites;

use FormLogic\Database\MySQLConnection;
use FormLogic\Services\NativeAppService;
use FormLogic\Services\Workspace\{FactoryLookup, MatchedInbox, MiningContract, PickupReview, PolicyFailure, WorkspaceService};
use PDO;

/**
 * Reference the same directional links the installed applications already use.
 * A suite is not an authority. Pack identity, permissions, resource mapping,
 * field scope, expiry, execution approval and receipts stay in WorkspaceService.
 */
final class SuiteRoutes
{
    private const PIN = '9b7cd0a9fdea918a7993bdd5519bc14a859cbd657826a30cfc72aaf6dcdccde5';
    private PDO $db;

    public function __construct(MySQLConnection $mysql, private WorkspaceService $workspace, private NativeAppService $native)
    {
        $this->db = $mysql->getConnection();
    }

    public static function releaseDigest(): string
    {
        return self::PIN;
    }

    public static function descriptor(string $id): array
    {
        static $routes;
        if ($routes === null) {
            $raw = file_get_contents(dirname(__DIR__, 3).'/resources/workspace/suite-adapters.v1.json');
            SuiteFailure::check(is_string($raw) && hash_equals(self::PIN, hash('sha256', str_replace("\r\n", "\n", $raw))),
                'unreviewed_suite_adapters', 503);
            $routes = json_decode($raw, true, 32, JSON_THROW_ON_ERROR)['routes'];
        }
        $row = $routes[$id] ?? throw new SuiteFailure('unknown_route');
        $design = SuiteCatalogue::route($id);
        foreach (['source','destination','workflow','stage','fields'] as $key) {
            SuiteFailure::check($row[$key] === $design[$key], 'adapter_design_changed', 409);
        }
        return $row;
    }

    /** Additive, opt-in trials have their own revision. The original ledger remains the public ceiling. */
    private static function localDescriptor(string $id): array
    {
        $d = self::descriptor($id);
        $inbox=MatchedInbox::supports($id);
        if (!$inbox && (!SuiteFlags::extraLookups() || !FactoryLookup::supplemental($id))) return $d;
        $recipe = $inbox ? MatchedInbox::recipe($id) : FactoryLookup::supplementalRecipes()[$id];
        SuiteFailure::check(!$d['recipe'] && !$d['eligible'] && ($inbox || (($recipe['lookup'] ?? false) && !$recipe['actions']))
            && !array_diff($recipe['fields'],$d['fields']), 'invalid_adapter_trial',409);
        $apps = SuiteCatalogue::release()['apps'];
        $pins = SuitePackage::pins();
        $d['recipe']=$id;
        $d['recipeDigest']=hash('sha256',MiningContract::canonical($recipe));
        $d['workflow']=$inbox?'review':'lookup';
        $d['consent']=$inbox?MatchedInbox::consent($id):'factoryMatch';
        $d['supported']=$recipe['fields'];
        foreach (['source','destination'] as $end) {
            $version=$pins[$apps[$d[$end]]['slug']]['version'];
            // A private overlay must not silently migrate an existing request.
            if (!$inbox) $d['versions'][$end]=$version;
        }
        $d['descriptorRevision']=SuiteStore::digest([$inbox?'suite-matched-inbox-v1':'suite-lookup-v1',$id,$d]);
        return $d;
    }

    public static function capability(string $id, string $sourceVersion, string $destinationVersion): array
    {
        return SuiteBlueprint::describe($id, $sourceVersion, $destinationVersion,
            self::runtimeCapability($id, $sourceVersion, $destinationVersion));
    }

    public static function runtimeCapability(string $id, string $sourceVersion, string $destinationVersion): array
    {
        $d = self::localDescriptor($id);
        $review = $d['workflow']==='review';
        $limited = ($review && SuiteFlags::reviewInbox())
            || (SuiteFlags::extraLookups() && ($id==='C041' || FactoryLookup::supplemental($id)));
        $trial = $id === 'X002' && PickupReview::available();
        if ($trial) $d = PickupReview::trial($d);
        $flags = MiningContract::flags();
        $versions = ['source'=>$sourceVersion,'destination'=>$destinationVersion];
        // These exact pairs retain the reviewed schema and backend, or a separately
        // pinned compatible read path. There is no version range or reverse alias.
        $additional = match ($id) {
            'C001' => ['source'=>'1.0.0','destination'=>'1.1.1'],
            'C419' => ['source'=>'1.0.1','destination'=>'1.0.0'],
            'C246' => ['source'=>'1.0.1','destination'=>'1.1.0'],
            'C415' => ['source'=>'1.1.0','destination'=>'1.0.1'],
            'C086'=>['source'=>'1.0.1','destination'=>'1.0.0'],
            'C027','C051','C177','C332','C334' => ['source'=>'1.0.0','destination'=>'1.0.1'],
            'C154' => ['source'=>'1.0.0','destination'=>'1.0.2'],
            'C371' => ['source'=>'1.0.2','destination'=>'1.0.1'],
            default => null,
        };
        $cause = match (true) {
            $id[0] === 'X' && !$trial => 'extension_unqualified',
            !$d['recipe'] => 'adapter_unavailable',
            !$d['eligible'] && !$limited => 'adapter_review_required',
            $d['versions'] !== $versions && $additional !== $versions => 'adapter_version_unavailable',
            !SuiteFlags::delivery() => 'suite_delivery_paused',
            !$flags['read'] => 'connections_disabled',
            !$flags['write'] && $d['workflow'] !== 'lookup' => 'writes_disabled',
            !$flags['events'] && $d['workflow'] !== 'lookup' => 'events_disabled',
            default => null,
        };
        if ($cause === null) {
            $recipe = MiningContract::recipe($d['recipe']);
            if ($d['recipeDigest'] !== hash('sha256', MiningContract::canonical($recipe))) $cause = 'adapter_revision_changed';
            if ($review) {
                // Fail closed if an inbox handler ever acquires a native command.
                $allowed = match ($id) {
                    'C005'=>['request_handoff','acknowledge'],
                    'C089'=>['request_av_check'],
                    default=>['propose','accept','reject'],
                };
                if (empty($recipe['ownerOnly']) || $recipe['actions']!==$allowed) $cause = 'review_scope_changed';
            }
        }
        return ['state'=>$cause ? 'blocked' : 'draft', 'reason'=>$cause, 'enabled'=>false, 'ready'=>!$cause,
            'adapterRevision'=>$d['descriptorRevision'], 'recipe'=>$d['recipe'], 'requiredVersions'=>$additional===$versions ? $versions : $d['versions'],
            'workflow'=>$d['workflow'],'reviewOnly'=>$review,'partial'=>$review || $limited || $trial,
            'requires'=>$id==='C041' ? 'projectOnly' : $d['consent'], 'supportedFields'=>$d['recipe'] ? $d['supported'] : []];
    }

    /** Also called during delivery, including retries. Legacy manual links have no suite binding. */
    public static function guard(PDO $db, array $link, array $binding): void
    {
        PolicyFailure::check(SuiteFlags::delivery(), 'suite_delivery_paused');
        PolicyFailure::check(SuiteStore::reviewedRelease($db,true),'release_not_reviewed',409);
        $sql = "SELECT r.suite_id,r.route_id,r.adapter_revision,s.release_id,s.owner_id,s.business_id,s.site,s.selection_json
            FROM suite_route_refs r
            JOIN suite_installations s ON s.id=r.suite_id
            JOIN suite_app_refs a ON a.suite_id=s.id AND a.app_id=r.source_id
            JOIN suite_app_refs b ON b.suite_id=s.id AND b.app_id=r.destination_id
            WHERE r.link_id=? AND r.link_revision=? AND r.state='active' AND r.owns_link=1
              AND s.state='active' AND s.release_id=? AND s.business_id=? AND s.owner_id=? AND s.site=? AND r.site=s.site
              AND r.source_id=? AND r.destination_id=?
              AND a.installation_id=? AND b.installation_id=? AND a.version=? AND b.version=?";
        $q = $db->prepare($sql.($db->inTransaction() ? ' FOR UPDATE' : ''));
        $q->execute([$link['id'], $link['revision'], SuiteCatalogue::DIGEST, $link['business_id'], $link['approved_by'], $binding['site'],
            $link['source_id'], $link['destination_id'], $binding['sourceInstallation'], $binding['destinationInstallation'],
            $binding['sourceVersion'], $binding['destinationVersion']]);
        $sets = [];
        $restricted = false;
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!SuiteRollout::allowsInstallation($row)) {
                $restricted = true;
                continue;
            }
            $sets[$row['suite_id']][$row['route_id']] = $row['adapter_revision'];
        }
        $live = false;
        foreach ($sets as $set) {
            if (!array_diff_assoc($binding['adapters'], $set)) $live = true;
        }
        PolicyFailure::check($live || !$restricted, 'suite_rollout_restricted', 403);
        PolicyFailure::check($live && !empty($binding['adapters']), 'suite_not_active', 409);
        foreach ($binding['adapters'] as $id=>$revision) {
            $cap = self::capability($id,$binding['sourceVersion'],$binding['destinationVersion']);
            PolicyFailure::check($cap['ready'] && $cap['adapterRevision']===$revision && $cap['recipe']===$link['recipe'],
                $cap['reason'] ?? 'adapter_revision_changed', 409);
        }
    }

    private function sql(string $sql, array $args): \PDOStatement
    {
        $q = $this->db->prepare($sql);
        $q->execute($args);
        return $q;
    }

    private function transaction(callable $work): mixed
    {
        // Do not nest run() or hold locks while building homes or running imports.
        $this->db->beginTransaction();
        try {
            $result = $work();
            $this->db->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function installation(string $id, string $actor, bool $lock = false): array
    {
        $row = $this->sql('SELECT s.* FROM suite_installations s JOIN workspace_businesses b ON b.id=s.business_id
            WHERE s.id=? AND s.owner_id=? AND b.owner_id=?'.($lock ? ' FOR UPDATE' : ''), [$id,$actor,$actor])->fetch(PDO::FETCH_ASSOC);
        SuiteFailure::check($row && $row['id']===$id && $row['owner_id']===$actor, 'suite_not_found', 404);
        return $row;
    }

    private function refs(string $id, bool $lock = false): array
    {
        $rows = $this->sql('SELECT r.*,a.logical_id src,b.logical_id dst,a.version src_ver,b.version dst_ver,
            a.installation_id src_install,b.installation_id dst_install
            FROM suite_route_refs r LEFT JOIN suite_app_refs a ON r.suite_id=a.suite_id AND a.app_id=r.source_id
            LEFT JOIN suite_app_refs b ON r.suite_id=b.suite_id AND b.app_id=r.destination_id
            WHERE r.suite_id=? ORDER BY r.route_id'.($lock ? ' FOR UPDATE' : ''),[$id])->fetchAll(PDO::FETCH_ASSOC);
        return array_column($rows,null,'route_id');
    }

    private static function binding(array $suite, array $refs, string $id): array
    {
        SuiteFailure::check($suite['state']==='active','suite_not_active',409);
        $r = $refs[$id] ?? throw new SuiteFailure('route_not_selected');
        $ids = in_array($id,['C161','C162'],true) ? ['C161','C162'] : [$id];
        $adapters = [];
        foreach ($ids as $key) {
            $row = $refs[$key] ?? throw new SuiteFailure('stock_pair_required',409);
            $d = self::descriptor($key);
            SuiteFailure::check($row['src']===$d['source'] && $row['dst']===$d['destination']
                && $row['source_id']===$r['source_id'] && $row['destination_id']===$r['destination_id']
                && $row['site']===$suite['site'], 'suite_scope_changed',409);
            $cap = self::capability($key,$row['src_ver'],$row['dst_ver']);
            SuiteFailure::check($cap['ready'],$cap['reason'] ?? 'adapter_unavailable',409);
            SuiteFailure::check(hash_equals($row['adapter_revision'],$cap['adapterRevision']), 'adapter_revision_changed',409);
            $adapters[$key]=$row['adapter_revision'];
        }
        return ['adapters'=>$adapters, 'recipe'=>$cap['recipe'], 'site'=>$suite['site'], 'business'=>$suite['business_id'],
            'destination'=>$r['destination_id'], 'sourceInstallation'=>$r['src_install'], 'destinationInstallation'=>$r['dst_install'],
            'sourceVersion'=>$r['src_ver'], 'destinationVersion'=>$r['dst_ver']];
    }

    private function links(array $suite, array $r, string $recipe): array
    {
        return $this->sql("SELECT * FROM workspace_links WHERE business_id=? AND approved_by=? AND recipe=?
            AND source_id=? AND destination_id=? AND (id=? OR status IN ('read','commands'))
            ORDER BY CASE WHEN id=? THEN 0 ELSE 1 END,id LIMIT 11 FOR UPDATE",
            [$suite['business_id'],$suite['owner_id'],$recipe,$r['source_id'],$r['destination_id'],$r['link_id'],$r['link_id']])
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    private function checked(array $suite, array $r, array $binding, array $link): array
    {
        $grants = $this->workspace->suiteCommand($r['source_id'],$suite['owner_id'],
            ['operation'=>'health','link'=>$link['id'],'revision'=>(int)$link['revision']],$binding);
        SuiteFailure::check($grants['expiresAt'] !== null && $grants['delegate']===''
            && $grants['source']['site']===$binding['site'] && $grants['source']['installation']===$binding['sourceInstallation']
            && $grants['destination']['installation']===$binding['destinationInstallation']
            && $grants['source']['version']===$binding['sourceVersion'] && $grants['destination']['version']===$binding['destinationVersion']
            && (!isset($grants['suite']) || $grants['suite']===$binding),'suite_scope_changed',409);
        $consent = self::localDescriptor($r['route_id'])['consent'];
        if ($consent && $consent!=='stockPair') {
            SuiteFailure::check(!empty($grants[$consent==='roadRequest' ? 'road' : $consent]),'consent_required',409);
        }
        return $grants;
    }

    private function health(array $suite, array $refs, string $id): array
    {
        $r = $refs[$id];
        $binding = self::binding($suite,$refs,$id);
        if ($id==='X002' && !$this->workspace->suiteCommand($r['source_id'],$suite['owner_id'],
            ['operation'=>'pickupStatus'],$binding)['configured']) {
            return ['state'=>'draft','reason'=>'pickup_setup_required','requires'=>'setupPickup','candidates'=>[]];
        }
        $candidates = [];
        $health = ['state'=>'draft', 'reason'=>'approval_required'];
        foreach ($this->links($suite,$r,$binding['recipe']) as $link) {
            $current = $link['id']===$r['link_id'];
            if (!in_array($link['status'], ['read','commands'],true)) {
                if ($current) $health = ['state'=>$link['status'],'reason'=>'approval_required'];
                continue;
            }
            try {
                $policy = $this->checked($suite, $r, $binding, $link);
            } catch (PolicyFailure|SuiteFailure $e) {
                if ($current) $health = ['state'=>'blocked','reason'=>$e->getMessage()];
                continue;
            }
            if (!$current || (int)$r['link_revision']!==(int)$link['revision'] || $r['state']!=='active') {
                if ($current) $health=['state'=>'draft','reason'=>'grant_revision_changed'];
                $candidates[]=['id'=>$link['id'],'revision'=>(int)$link['revision'],'digest'=>$link['digest'],
                    'fields'=>$policy['selection']['fields'],'targetFields'=>$policy['selection']['targetFields'],
                    'expiresAt'=>$policy['expiresAt'],'site'=>$binding['site'],'status'=>$link['status'],
                    'mapping'=>$policy['map']['source']['code'].' → '.$policy['map']['destination']['code']];
                continue;
            }
            $enabled = !$policy['contract']['actions'] || $link['status']==='commands';
            $params = [$link['id'],$suite['business_id'],$link['revision']];
            $extra = in_array($id,['C161','C162'],true) ? ' AND kind=?' : '';
            if ($extra) $params[] = $id==='C161' ? 'docket.issued' : 'docket.voided';
            $counts = $this->sql("SELECT COUNT(CASE WHEN status IN ('review','pending') THEN 1 END) pending,
                COUNT(CASE WHEN status IN ('failed','held','dead','conflict') THEN 1 END) failed,
                MAX(occurred_at) lastEvent FROM workspace_events WHERE link_id=? AND business_id=? AND mapping_revision=?".$extra,
                $params)->fetch(PDO::FETCH_ASSOC);
            $health = ['state'=>$enabled ? 'active' : 'read', 'enabled'=>$enabled, 'reason'=>$enabled ? null : 'enable_commands',
                'grantedFields'=>self::grantedFields($id,$policy),
                'linkId'=>$link['id'],'linkRevision'=>(int)$link['revision'],'status'=>$link['status'],
                'pending'=>(int)$counts['pending'],'failed'=>(int)$counts['failed'],'lastEvent'=>$counts['lastEvent'],
                'expiresAt'=>$policy['expiresAt']];
            break;
        }
        return $health + ['candidates'=>$candidates];
    }

    /** Use the checked grant. Some mining commands map fixed local identifiers outside the picker. */
    private static function grantedFields(string $id,array $policy): array
    {
        $selected = array_merge($policy['selection']['fields'],$policy['selection']['targetFields']);
        $supported = $id==='X002' ? PickupReview::RECIPE['fields'] : self::localDescriptor($id)['supported'];
        return match ($id) {
            // checked() already required the supplemental consent or paired stock scope.
            'C156','C157','C159','C161','C162' => $supported,
            default => array_values(array_intersect($supported,$selected)),
        };
    }

    /** Never substitute zero for inaccessible, unbound or invalidated data. */
    public function routes(string $installationId, string $actor): array
    {
        $suite = $this->installation($installationId,$actor);
        $refs = $this->refs($installationId);
        $reviewed = $suite['release_id']===SuiteCatalogue::DIGEST && SuiteStore::reviewedRelease($this->db);
        $permitted = SuiteRollout::allowsInstallation($suite);
        $out = [];
        foreach ($refs as $id=>$r) {
            $cap = self::capability($id, (string)$r['src_ver'], (string)$r['dst_ver']);
            $health = [];
            if (!$reviewed) {
                $health=['state'=>'blocked','reason'=>'release_not_reviewed','ready'=>false];
            } elseif (!$permitted) {
                $health=['state'=>'blocked','reason'=>'suite_rollout_restricted','ready'=>false];
            } elseif ($cap['ready']) {
                try {
                    $health = $this->transaction(fn() => $this->health($suite,$refs,$id));
                } catch (SuiteFailure|PolicyFailure $e) {
                    $health = ['state'=>'blocked','reason'=>$e->getMessage(),'ready'=>false];
                } catch (\Throwable) {
                    $health = ['state'=>'blocked','reason'=>'route_unavailable','ready'=>false];
                }
            }
            $out[] = ['id'=>$id,'sourceId'=>$r['source_id'],'destinationId'=>$r['destination_id']] + $health + $cap;
        }
        return $out;
    }

    private function decide(string $id, string $actor, array $input): array
    {
        $suite = $this->installation($id,$actor,true);
        SuiteRollout::requireInstallation($suite);
        SuiteFailure::check($suite['release_id']===SuiteCatalogue::DIGEST && SuiteStore::reviewedRelease($this->db,true),
            'release_not_reviewed',409);
        SuiteFailure::check(($input['revision'] ?? null)===(int)$suite['revision'],'stale_revision',409);
        $key = $input['routeId'];
        $refs = $this->refs($id,true);
        $binding = self::binding($suite,$refs,$key);
        $r = $refs[$key];
        $spec = self::localDescriptor($key);
        if ($spec['workflow']==='review') {
            SuiteFailure::check(($input['reviewOnly']??null)===true,'review_only_consent_required');
            SuiteFailure::check(empty($input['hallSessions']) && empty($input['avSessions']),'review_scope_changed',409);
        }
        if ($key==='C041') SuiteFailure::check(($input['projectOnly']??null)===true,'project_consent_required');
        $op = $input['operation'] ?? '';
        if ($op==='attach') {
            SuiteFailure::check(!MatchedInbox::registered($key) && !FactoryLookup::supplemental($key),
                'fresh_approval_required',409);
        }
        SuiteFailure::check(in_array($op,['attach','preview','activate','setupPickup'],true),'unsupported_decision');
        SuiteFailure::check(($input['delegate'] ?? '')==='', 'owner_review_required',403);
        foreach (['destination','recipe','business'] as $name) {
            SuiteFailure::check(!isset($input[$name]) || $input[$name]===$binding[$name],'suite_scope_changed',409);
            $input[$name]=$binding[$name];
        }
        if ($op==='setupPickup') {
            SuiteFailure::check($key==='X002' && ($input['confirmedSite']??null)===true
                && ($input['site']??null)===$binding['site'],'site_confirmation_required');
            $result=$this->workspace->suiteCommand($r['source_id'],$actor,$input,$binding);
            $this->sql('INSERT INTO workspace_audit(id,link_id,revision,actor,action,trace_id,occurred_at) VALUES(?,?,?,?,?,?,?)',
                [bin2hex(random_bytes(16)),$suite['id'],$suite['revision'],$actor,'pickup_setup',$r['source_id'],time()]);
            return $result;
        }
        if ($op!=='preview') {
            SuiteFailure::check(($input['enrol']??null)===true && is_string($input['confirm']??null), 'confirmation_required');
        }
        if ($spec['consent'] && (($op!=='attach' && $spec['consent']!=='stockPair') ||
            ($op!=='preview' && $spec['consent']==='stockPair'))) {
            SuiteFailure::check(($input[$spec['consent']] ?? null)===true,'consent_required');
        }
        if ($op==='attach') {
            $found = null;
            foreach ($this->links($suite,$r,$binding['recipe']) as $link) {
                if ($link['id']!==($input['link']??'') || (int)$link['revision']!==($input['linkRevision']??null)
                    || !hash_equals($link['digest'],$input['confirm'])) continue;
                $found=$link;
                break;
            }
            SuiteFailure::check($found, 'stale_preview',409);
            $policy=$this->checked($suite,$r,$binding,$found);
            $result=['id'=>$found['id'],'revision'=>(int)$found['revision']];
            $owned=isset($policy['suite']);
        } else {
            SuiteFailure::check(is_int($input['expiresAt']??null),'expiry_required');
            $result=$this->workspace->suiteCommand($r['source_id'],$actor,$input,$binding);
            if ($op==='preview') return ['preview'=>$result];
            $owned=true;
        }
        foreach (array_keys($binding['adapters']) as $route) {
            $previous = $refs[$route];
            if (!empty($previous['link_id']) && $previous['link_id']!==$result['id']) {
                $old = $this->sql('SELECT status,revision FROM workspace_links WHERE id=? FOR UPDATE',
                    [$previous['link_id']])->fetch(PDO::FETCH_ASSOC);
                SuiteFailure::check(!$old || (int)$old['revision']!==(int)$previous['link_revision']
                    || !in_array($old['status'],['read','commands'],true),'pause_before_remap',409);
            }
            $this->sql("UPDATE suite_route_refs SET link_id=?,link_revision=?,owns_link=?,state='active',reason=NULL
                WHERE suite_id=? AND route_id=?",[$result['id'],$result['revision'],(int)$owned,$id,$route]);
        }
        $this->sql('INSERT INTO workspace_audit(id,link_id,revision,actor,action,trace_id,occurred_at) VALUES(?,?,?,?,?,?,?)',
            [bin2hex(random_bytes(16)),$result['id'],$result['revision'],$actor,$op==='attach'?'suite_attached':'suite_approved',
                $suite['id'],time()]);
        return ['linkId'=>$result['id'],'linkRevision'=>$result['revision']];
    }

    public function review(string $installationId, string $actor, array $input): array
    {
        SuiteRollout::requireInstallation($this->installation($installationId,$actor));
        $decisions=$input['decisions']??null;
        SuiteFailure::check(is_array($decisions) && array_is_list($decisions) && count($decisions)>0 && count($decisions)<=25,
            'decisions_required');
        $seen=[];
        $scope=null;
        foreach ($decisions as $in) {
            $id=$in['routeId']??null;
            SuiteFailure::check(is_string($id) && !isset($seen[$id]), 'invalid_decision');
            $seen[$id]=true;
            if (count($decisions)>1) {
                // Exact low-risk policy only. Each checked item still has a distinct digest and site mapping.
                $d=SuiteCatalogue::route($id);
                $candidate=[$in['operation']??null,$in['revision']??null,$in['expiresAt']??null];
                $scope ??= $candidate;
                SuiteFailure::check($id!=='C041' && !FactoryLookup::supplemental($id) && $d['mode']==='Lookup' && $d['policies']===['read-only'] &&
                    $scope===$candidate && $scope[0]!=='attach','individual_review_required');
            }
        }
        $results=[];
        foreach ($decisions as $item) {
            $id=$item['routeId'];
            try {
                $result = $this->transaction(fn() => $this->decide($installationId,$actor,$item));
                $results[]=['id'=>$id,'success'=>true]+$result;
            } catch (SuiteFailure|PolicyFailure $e) {
                $results[]=['id'=>$id,'success'=>false,'code'=>$e->getMessage()];
            }
        }
        return ['results'=>$results];
    }

    /**
     * The change worker calls this at a safe boundary, before removing references.
     * Never revoke an independently approved connection, a later revision or a
     * connection still used by another suite. Repeating after a crash is safe.
     */
    public function stop(string $installationId, string $actor, array $routeIds, bool $detach): void
    {
        $apply=function () use ($installationId,$actor,$routeIds,$detach) {
            $suite = $this->installation($installationId,$actor,true);
            SuiteFailure::check($suite['state']==='installing','suite_not_installing',409);
            $refs = $this->refs($installationId,true);
            $targets = array_intersect_key($refs,array_fill_keys($routeIds,true));
            foreach ($targets as $row) {
                if (!(int)$row['owns_link'] || !$row['link_id']) continue;
                $link = $this->sql('SELECT * FROM workspace_links WHERE id=? FOR UPDATE',[$row['link_id']])
                    ->fetch(PDO::FETCH_ASSOC);
                if (!$link || $link['status']==='revoked') continue;
                $paused=$link['status']==='paused';
                if ((int)$link['revision']!==(int)$row['link_revision']+(int)$paused || (!$detach && $paused)) continue;
                $policy = json_decode($link['policy_json'],true,32,JSON_THROW_ON_ERROR);
                $shared = $this->sql("SELECT r.suite_id,r.route_id FROM suite_route_refs r
                    JOIN suite_installations s ON s.id=r.suite_id WHERE r.link_id=? AND r.link_revision=?
                    AND s.state IN ('active','installing') AND r.state='active' FOR UPDATE",
                    [$row['link_id'],$row['link_revision']])->fetchAll(PDO::FETCH_ASSOC);
                foreach ($shared as $other) {
                    if ($other['suite_id']!==$suite['id'] || !isset($targets[$other['route_id']])) continue 2;
                }
                if (!isset($policy['suite']) || $policy['suite']['site']!==$suite['site']) continue;
                $this->workspace->suiteCommand($row['source_id'],$actor,
                    ['operation'=>$detach?'revoke':'pause','link'=>$row['link_id'],'revision'=>(int)$link['revision']],
                    ['business'=>$suite['business_id'],'destination'=>$row['destination_id']]);
            }
            foreach ($targets as $row) {
                $this->sql('UPDATE suite_route_refs SET state=? WHERE suite_id=? AND route_id=?',
                    [$detach?'detached':'paused',$installationId,$row['route_id']]);
            }
        };
        if ($this->db->inTransaction()) $apply();
        else $this->transaction($apply);
    }
}
