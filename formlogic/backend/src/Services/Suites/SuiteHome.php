<?php
declare(strict_types=1);
namespace FormLogic\Services\Suites;

use FormLogic\Constants\AppPermissions;
use FormLogic\Services\{AppUserService,NativeAppService};

/** Business ownership never substitutes for current app or route access. */
final class SuiteHome
{
    public function __construct(private SuiteStore $store, private SuiteRoutes $routes, private SuiteJobs $jobs,
        private AppUserService $users, private NativeAppService $native) {}

    public function context(string $owner): array
    {
        $this->store->actor($owner,false);
        $s = $this->store;
        $businesses = [];
        foreach ($s->rows('SELECT b.id,b.label,i.site FROM workspace_businesses b
            LEFT JOIN workspace_instances i ON i.business_id=b.id AND i.enrolled_by=b.owner_id
            WHERE b.owner_id=? GROUP BY b.id,b.label,i.site ORDER BY b.label,i.site',[$owner]) as $r) {
            $businesses[$r['id']] ??= ['id'=>$r['id'],'name'=>$r['label'],'sites'=>[]];
            if ($r['site']!==null) $businesses[$r['id']]['sites'][] = $r['site'];
        }
        $installations = $s->rows('SELECT s.id installationId,s.name,s.slug,s.state,
            b.label businessName,s.site siteId,s.instance_key instanceKey FROM suite_installations s
            JOIN workspace_businesses b ON b.id=s.business_id AND b.owner_id=s.owner_id
            WHERE s.owner_id=? ORDER BY s.updated_at DESC,s.id',[$owner]);
        $jobs = [];
        foreach ($s->rows("SELECT j.id FROM suite_jobs j LEFT JOIN suite_installations s ON j.suite_id=s.id
            LEFT JOIN workspace_businesses b ON s.business_id=b.id AND b.owner_id=s.owner_id
            WHERE j.owner_id=? AND (j.suite_id IS NULL OR b.owner_id=j.owner_id)
            ORDER BY (j.active_target IS NOT NULL) DESC,j.updated_at DESC LIMIT 25",[$owner]) as $j) {
            $jobs[] = $this->jobs->status($owner,$j['id']);
        }
        return ['businesses'=>array_values($businesses),'folders'=>[],'jobs'=>$jobs,'installations'=>$installations,
            'installEnabled'=>SuiteFlags::install()];
    }

    public function show(string $owner, string $id): array
    {
        $s = $this->store;
        $s->actor($owner,false);
        $suite = $s->suite($owner,$id);
        $selection = SuiteStore::decode($suite['selection_json']);
        $pick = SuiteCatalogue::select($selection['selections'],$selection['exclude'],true);
        $refs = $s->rows("SELECT r.*,a.name FROM suite_app_refs r
            JOIN workspace_instances i ON i.app_id=r.app_id AND i.installation_id=r.installation_id
            JOIN apps a ON a.id=i.app_id AND a.owner_id=i.enrolled_by AND a.status<>'archived'
            JOIN pack_installations p ON p.id=i.installation_id AND p.user_id=a.owner_id AND JSON_CONTAINS(p.app_ids,JSON_QUOTE(a.id))
            WHERE r.suite_id=? AND i.business_id=? AND i.site=? AND i.enrolled_by=?",
            [$id,$suite['business_id'],$suite['site'],$owner]);
        $apps = $bindings = [];
        foreach ($refs as $r) {
            $key = $r['logical_id'];
            if (!isset($pick['apps'][$key]) || !$this->users->hasPermission($r['app_id'],$owner,AppPermissions::VIEW_ALL_RESPONSES)) continue;
            $bindings[$key] = $r['app_id'];
            $apps[$key] = ['name'=>$r['name'],'appId'=>$r['app_id'],'version'=>$r['version'],
                'action'=>$r['created_here'] ? 'create' : 'reuse'] + $pick['apps'][$key];
        }
        // The selected start decides which app leads, even when an alternative is installed alone.
        if (isset($apps[$pick['home']])) $apps = [$pick['home']=>$apps[$pick['home']]] + $apps;
        $health = array_column($this->routes->routes($id,$owner),null,'id');
        $connections = [];
        $full = $suite['state']==='active' && $suite['release_id']===SuiteCatalogue::DIGEST &&
            count($apps)===count($pick['apps']) && count($health)===count($pick['routes']) && (bool)$health;
        $pending = $failed = null;
        $recent = [];
        foreach ($pick['routes'] as $rid=>$design) {
            $r = $health[$rid] ?? ['state'=>'blocked','reason'=>'setup_required'];
            if (!isset($apps[$design['source']],$apps[$design['destination']])) {
                $r = ['state'=>'blocked','reason'=>'access_required'];
            } elseif ($suite['state']!=='active') {
                $r = ['state'=>$suite['state'],'reason'=>'suite_not_active'];
            }
            if (isset($r['pending'],$r['failed'])) {
                $pending = ($pending ?? 0) + $r['pending'];
                $failed = ($failed ?? 0) + $r['failed'];
                if ($r['lastEvent']) $recent[]=['id'=>$rid,'time'=>(int)$r['lastEvent']];
            }
            // A partial projection or review does not satisfy a broader native promise.
            if (!empty($r['partial']) || $r['state']!=='active' || empty($r['enabled']) || !empty($r['failed']) ||
                !in_array($design['workflow'],['lookup','native'],true) ||
                array_diff($design['fields'],$r['grantedFields'] ?? [])) $full=false;
            $connections[] = $r + $design;
        }
        usort($recent,fn($a,$b)=>$b['time'] <=> $a['time']);
        $spec = SuiteCatalogue::release()['suites'][$pick['slug']];
        $tiles = (new SuiteMetrics($this->native))->tiles($spec,$apps,$pick+['site'=>$suite['site']],$suite['state']==='active');
        // An independent start may include none of the core metric sources. Use only
        // authorized shortcuts and this selection's health in place of unrelated tiles.
        $counts = [
            ['Apps available',count($apps),'App shortcuts you can open in this suite'],
            ['Connections active',count(array_filter($connections,static fn($r)=>!empty($r['enabled']) && $r['state']==='active')),
                'Enabled links within this selection'],
            ['Workflows',count($pick['groups']),'Separate groups in the selected design'],
        ];
        foreach (SuiteMetrics::definitions()[$spec['id']] as $i=>$definition) {
            if (isset($pick['apps'][sprintf('FL-%03d',$definition[0])])) continue;
            [$label,$value,$scope] = $counts[$i];
            $tiles[$i] = ['label'=>$label,'value'=>$suite['state']==='active' ? $value : 'Unavailable','scope'=>$scope];
        }
        return ['installationId'=>$id,'businessId'=>$suite['business_id'],'businessName'=>$suite['label'],'siteId'=>$suite['site'],
            'state'=>$suite['state'],'folderId'=>$suite['folder_id'],'slug'=>$suite['slug'],'name'=>$suite['name'],'instanceKey'=>$suite['instance_key'],
            'revision'=>(int)$suite['revision'],'apps'=>array_values($apps),'bindings'=>$bindings,'home'=>$pick['home'],
            'connections'=>$connections,'tiles'=>$tiles,'firstTask'=>$pick['firstTask'],'pendingReviews'=>$pending,
            'failedDeliveries'=>$failed,'recent'=>array_slice($recent,0,10),'fullyConnected'=>$full,'installEnabled'=>SuiteFlags::install()] + $selection;
    }
}
