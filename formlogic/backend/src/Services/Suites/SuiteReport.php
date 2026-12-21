<?php
declare(strict_types=1);
namespace FormLogic\Services\Suites;

use FormLogic\Database\MySQLConnection;
use FormLogic\Services\Workspace\MiningContract;
use FormLogic\Services\{FolderPackCatalog,NativeAppService,SoftnPackCatalog};

/** Local operator report. Only public design IDs and aggregate counts may leave this class. */
final class SuiteReport
{
    public function __construct(private MySQLConnection $mysql, private SuiteStore $store, private SuiteRoutes $routes,
        private SoftnPackCatalog $catalog, private NativeAppService $native) {}

    public static function inventory(array $verifiedVersions = [], bool $reviewed = false): array
    {
        $result = [];
        $recipes = MiningContract::recipes();
        foreach (SuiteCatalogue::release()['routes'] as $id=>$row) {
            $d = SuiteRoutes::descriptor($id);
            $a = $verifiedVersions[$d['source']] ?? null;
            $b = $verifiedVersions[$d['destination']] ?? null;
            $cap = SuiteRoutes::capability($id,$a ?? '',$b ?? '');
            $reason = match (true) {
                !$reviewed => 'release_not_reviewed',
                !$a || !$b => 'required_package_unavailable',
                default => $cap['reason'],
            };
            $result[$id] = SuiteReadiness::describe($id,['reason'=>$reason]+$cap,
                ['source'=>$a,'destination'=>$b],$reviewed) + [
                'source'=>$row['source'],'destination'=>$row['destination'],'purpose'=>$row['purpose'],
                'requestedBy'=>$row['requested_by'],'evidence'=>$d['stage'],'installedPath'=>$cap['workflow'],'limited'=>$cap['partial'],'reviewOnly'=>$cap['reviewOnly'],
                'adapter'=>$cap['adapterRevision'],'mappingCompiled'=>(bool)($d['supported'] || $cap['supportedFields']),'subset'=>$cap['supportedFields'],'limit'=>$row['limit'],
                'requiresReviewer'=>!empty($recipes[$cap['recipe']]['requiresReviewer']),
                'tests'=>$d['tests'],'available'=>$reason===null,'reason'=>$reason,
                'reviewed'=>0,'active'=>0,'suspended'=>0,'references'=>0,
            ];
        }
        return $result;
    }

    /** Counts by unique design. Different installations can put a design in multiple columns. */
    public static function totals(array $rows): array
    {
        $out = ['designs'=>count($rows),'presetUsages'=>0,'mappingsCompiled'=>0,'installedTestPath'=>0,
            'eligibleSubset'=>0,'limitedAvailable'=>0,'independentReviews'=>0,'available'=>0,'reviewed'=>0,'active'=>0,'suspended'=>0,'unsupported'=>0];
        foreach ($rows as $row) {
            $out['presetUsages'] += count($row['requestedBy']);
            $out['mappingsCompiled'] += (int)$row['mappingCompiled'];
            $out['installedTestPath'] += (int)(bool)$row['installedPath'];
            $out['eligibleSubset'] += (int)($row['evidence']==='eligible');
            $out['independentReviews'] += (int)!empty($row['requiresReviewer']);
            $out['limitedAvailable'] += (int)($row['available'] && !empty($row['limited']));
            $out['unsupported'] += (int)($row['evidence']!=='eligible' && !$row['available']);
            foreach (['available','reviewed','active','suspended'] as $key) $out[$key] += (int)(bool)$row[$key];
        }
        return $out;
    }

    public function status(): array
    {
        $db = $this->mysql->getConnection();
        $pins = SuitePackage::pins();
        $versions = [];
        $folders = (new FolderPackCatalog())->load();
        if ($this->native->available() && !NativeAppService::hasSandboxRootOverrides()) {
            foreach (SuiteCatalogue::release()['apps'] as $id=>$app) {
                $slug = $app['slug'];
                try {
                    $pin = SuitePackage::inspect($this->catalog,$folders,$slug)['pin'];
                    if ($pin === ($pins[$slug] ?? null)) $versions[$id]=$pin['version'];
                } catch (\Throwable) {
                    // Failed packs are never counted. Do not print local paths, configuration or exception messages.
                }
            }
        }
        $reviewed = SuiteStore::reviewedRelease($db);
        $rows = self::inventory($versions,$reviewed);
        $errors = 0;
        foreach ($this->store->rows("SELECT s.id,s.owner_id,s.state FROM suite_installations s
            JOIN workspace_businesses b ON b.id=s.business_id AND b.owner_id=s.owner_id
            WHERE release_id=? AND s.state<>'detached'",[SuiteCatalogue::DIGEST]) as $s) {
            $health = [];
            if ($s['state']==='active') {
                try {
                    $this->store->actor($s['owner_id'],false);
                    $health = array_column($this->routes->routes($s['id'],$s['owner_id']),null,'id');
                } catch (\Throwable) {
                    ++$errors;
                }
            }
            foreach ($this->store->rows('SELECT route_id,state,link_id FROM suite_route_refs WHERE suite_id=?',[$s['id']]) as $ref) {
                $id = $ref['route_id'];
                if (!isset($rows[$id])) { ++$errors; continue; }
                ++$rows[$id]['references'];
                $current = $health[$id] ?? [];
                $reason=$current['reason'] ?? ($s['state']==='active'?'no_link':'suite_not_active');
                $rows[$id]['installationReasons'][$reason]=($rows[$id]['installationReasons'][$reason] ?? 0)+1;
                if ($ref['state']==='paused' || ($current['state'] ?? '')==='paused') ++$rows[$id]['suspended'];
                if (!$ref['link_id'] || !in_array($current['state'] ?? '', ['active','read'],true)) continue;
                ++$rows[$id]['reviewed'];
                if (!empty($current['enabled'])) ++$rows[$id]['active'];
            }
        }
        return ['rollout'=>SuiteRollout::mode(),'pinDigest'=>SuitePackage::DIGEST,
            'preconfigured'=>count(SuiteBlueprint::all()),'release'=>SuiteCatalogue::DIGEST,'reviewedRelease'=>$reviewed,'checkedAt'=>gmdate('c'),
            'discovery'=>SuiteFlags::discover(),'installation'=>SuiteFlags::install(),'delivery'=>SuiteFlags::delivery(),
            'verifiedPackages'=>count($versions),'healthErrors'=>$errors,'counts'=>self::totals($rows),'routes'=>$rows];
    }
}
