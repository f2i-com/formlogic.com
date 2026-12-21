<?php
declare(strict_types=1);

namespace FormLogic\Services\Suites;

use FormLogic\Database\MySQLConnection;
use FormLogic\Services\{FolderPackCatalog, NativeAppService, PackService, PlanService, SoftnPackCatalog};
use PDO;

/**
 * The worker serialises conflicting targets and invokes one operation per app.
 * This service never enrols an app, configures its guest DB or grants permissions.
 */
class SuiteImporter
{
    private PDO $db;
    private SuiteStore $scope;

    public function __construct(
        MySQLConnection $mysql,
        private PackService $packs,
        private SoftnPackCatalog $catalog,
        private PlanService $plans,
        private NativeAppService $native
    ) {
        $this->db = $mysql->getConnection();
        $this->scope = new SuiteStore($mysql, $plans);
    }

    /** Only the disposable test fixture overrides the public release. */
    protected function pins(): array
    {
        return SuitePackage::pins();
    }

    private function query(string $sql, array $values): \PDOStatement
    {
        $s = $this->db->prepare($sql);
        $s->execute($values);
        return $s;
    }

    private function authorize(string $actor, ?string $businessId, string $site): void
    {
        SuiteFailure::check(!NativeAppService::hasSandboxRootOverrides() && $actor !== '', 'access_required', 403);
        SuiteFailure::check($site !== '' && $site === trim($site) && strlen($site) <= 100, 'invalid_site');
        $this->scope->actor($actor, false);
        if ($businessId !== null) {
            SuiteFailure::check($this->query('SELECT owner_id FROM workspace_businesses WHERE id=?', [$businessId])
                ->fetchColumn() === $actor, 'access_required', 403);
        }
        $this->plans->refreshAccount($actor);
        SuiteFailure::check($this->plans->isCloudActive($actor), 'cloud_access_required', 403);
    }

    /**
     * Match only direct, active owners and the specific pack installation.
     * A receipt scopes a newly committed app even before the worker can enrol it.
     * An unassigned manual install is offered for an explicit decision, never inferred.
     */
    private function candidates(string $actor, ?string $businessId, string $site, array $slugs, array $pins): array
    {
        $packs = [];
        $installed = $this->query('SELECT id,pack_id,pack_version,app_ids FROM pack_installations
            WHERE user_id=? AND catalog_id IS NULL ORDER BY id', [$actor]);
        while ($row = $installed->fetch(PDO::FETCH_ASSOC)) {
            $slug = preg_replace('/-(app-only|copy)-[0-9a-f]{6,14}$/D', '', $row['pack_id']);
            if (!isset($pins[$slug]) || !in_array($slug, $slugs, true)) continue;
            foreach (json_decode($row['app_ids'], true, 8, JSON_THROW_ON_ERROR) as $id) {
                $packs[$id][] = ['slug'=>$slug, 'version'=>$row['pack_version'], 'install'=>$row['id']];
            }
        }
        if (!$packs) return [];
        $rows = $this->query("SELECT a.id,a.name,a.status,a.settings,a.owner_id,
                i.business_id,i.site,i.installation_id,i.enrolled_by,
                r.business_id AS receipt_business,r.site AS receipt_site,r.actor AS receipt_actor,r.installation_id AS receipt_install
            FROM apps a
            LEFT JOIN workspace_instances i ON i.app_id=a.id
            LEFT JOIN suite_import_receipts r ON r.app_id=a.id
            WHERE a.owner_id=? ORDER BY a.id", [$actor]);
        $result = [];
        while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
            $id = $row['id'];
            if (!isset($packs[$id]) || $row['owner_id'] !== $actor) continue;
            $settings = json_decode($row['settings'] ?? '{}', true);
            if (empty($settings['softnApp']) || !empty($settings['linkedSoftnAppId'])) continue;
            $pack = $packs[$id][0];
            $enrolled = $row['business_id'] !== null;
            $receipted = $row['receipt_business'] !== null;
            if ($enrolled && ($row['business_id'] !== $businessId || $row['site'] !== $site
                || $row['installation_id'] !== $pack['install'] || $row['enrolled_by'] !== $actor)) continue;
            if ($receipted && ($row['receipt_business'] !== $businessId || $row['receipt_site'] !== $site
                || $row['receipt_install'] !== $pack['install'] || $row['receipt_actor'] !== $actor)) continue;
            $pin = $pins[$pack['slug']];
            $compatible = count($packs[$id]) === 1 && $pack['version'] === $pin['version']
                && $row['status'] !== 'archived' && $this->packs->canReadInstallationMember($id, $actor)
                && empty($settings['sharedDatabaseAppId']) && empty($settings['sourceProtected']);
            if ($compatible) {
                try {
                    // Source files only. Planning must never start a guest or run its migrations.
                    $project = $this->native->get($id);
                    $compatible = $project && $this->native->databaseAppId($id) === $id
                        && hash_equals($pin['project'], SuitePackage::projectDigest($project));
                } catch (\Throwable) {
                    $compatible = false;
                }
            }
            $result[$pack['slug']][] = [
                'appId'=>$id, 'installationId'=>$pack['install'], 'name'=>$row['name'],
                'version'=>$pack['version'], 'compatible'=>$compatible, 'enrolled'=>$enrolled,
            ];
        }
        return $result;
    }

    /** Check actual installed versions, ownership, membership and code again at publication. */
    public function verifyBindings(array $suite, array $expected, array $results): void
    {
        $matches = $this->candidates($suite['owner_id'],$suite['business_id'],$suite['site'],
            array_column($expected,'slug'),$this->pins());
        foreach ($expected as $key=>$app) {
            $receipt = $results[$key] ?? throw new SuiteFailure('missing_endpoint',409);
            foreach ($matches[$app['slug']] ?? [] as $item) {
                if ($item['appId']===$receipt['appId'] && $item['installationId']===$receipt['installationId']
                    && $item['version']===$app['version'] && $item['compatible'] && $item['enrolled']) continue 2;
            }
            throw new SuiteFailure('installation_changed',409);
        }
    }

    /** @param array<string,string> $slugs Logical application IDs mapped to the release slugs. */
    public function preflight(string $actor, ?string $businessId, string $site, array $slugs,
        array $bindings = [], ?string $folderId = null): array
    {
        return $this->resolve($actor, $businessId, $site, $slugs, $bindings, $folderId);
    }

    // Prepare the exact verified bytes for one worker step only. Planning does
    // not retain projects, and importing never needs to reopen the catalogue.
    private function resolve(string $actor, ?string $businessId, string $site, array $slugs,
        array $bindings, ?string $folderId, ?string $copyId = null): array
    {
        $this->authorize($actor, $businessId, $site);
        $release = SuiteCatalogue::release()['apps'];
        SuiteFailure::check(!array_diff_key($bindings, $slugs), 'invalid_binding');
        foreach ($slugs as $id=>$slug) {
            SuiteFailure::check(is_string($slug) && ($release[$id]['slug'] ?? null) === $slug, 'unknown_suite_app');
        }
        $pins = $this->pins();
        $existing = $this->candidates($actor, $businessId, $site, $slugs, $pins);
        $folders = (new FolderPackCatalog())->load();
        $limits = $this->plans->usage($actor);
        $limits['requestedBytes'] = 0;
        $apps = $blockers = [];
        foreach ($slugs as $id=>$slug) {
            $pin = $pins[$slug] ?? [];
            $choices = $existing[$slug] ?? [];
            $binding = $bindings[$id] ?? null;
            $action = 'create';
            $selected = $reason = null;
            try {
                SuiteFailure::check($folderId === null, 'folder_not_supported');
                SuiteFailure::check($pin, 'unreviewed_listing');
                $resolved = SuitePackage::inspect($this->catalog, $folders, $slug, $copyId);
                SuiteFailure::check($resolved['pin'] === $pin, 'package_revision_changed');
                if ($copyId !== null) $artifact = $resolved['pack'];
                SuiteFailure::check($this->native->available(), 'runtime_unavailable');
                if ($binding !== null && $binding !== 'new') {
                    $matches = array_values(array_filter($choices, static fn($c) =>
                        $c['appId'] === $binding || $c['installationId'] === $binding));
                    SuiteFailure::check(count($matches) === 1, 'binding_unavailable');
                    $selected = $matches[0];
                } elseif ($binding === null && $choices) {
                    SuiteFailure::check(count($choices) === 1 && $choices[0]['enrolled'], 'choose_instance');
                    $selected = $choices[0];
                }
                if ($selected) {
                    SuiteFailure::check($selected['compatible'], 'incompatible_instance');
                    $action = 'reuse';
                } else {
                    $limits['requestedBytes'] += $pin['storageBytes'];
                }
            } catch (SuiteFailure $e) {
                $reason = $e->getMessage();
            } catch (\Throwable) {
                $reason = 'package_unverified';
            }
            if ($reason) {
                $action = 'blocked';
                $blockers[] = ['id'=>$id, 'reason'=>$reason];
            }
            $apps[$id] = [
                'id'=>$id, 'slug'=>$slug, 'name'=>$release[$id]['name'], 'folderId'=>$folderId,
                'version'=>$pin['version'] ?? null, 'revision'=>$pin['revision'] ?? null,
                'project'=>$pin['project'] ?? null, 'cost'=>$pin['priceCents'] ?? null,
                'currency'=>$pin['currency'] ?? null, 'storageBytes'=>$pin['storageBytes'] ?? 0,
                'action'=>$action, 'binding'=>$binding, 'appId'=>$selected['appId'] ?? null,
                'installationId'=>$selected['installationId'] ?? null, 'candidates'=>$choices, 'reason'=>$reason,
            ];
        }
        $limit = $limits['storage']['limitBytes'];
        if ($limits['requestedBytes'] && $limit !== null && $limits['storage']['usedBytes'] + $limits['requestedBytes'] > $limit) {
            $blockers[] = ['id'=>'storage','reason'=>'storage_limit'];
        }
        return compact('apps', 'limits', 'blockers') + (isset($artifact) ? ['artifact'=>$artifact] : []);
    }

    private static function identity(array $app): array
    {
        return array_map(static fn($key) => $app[$key] ?? null,
            ['id','slug','binding','action','appId','installationId','folderId','version','revision','project','cost','currency','storageBytes']);
    }

    /** A receipt survives app removal. Never repeat a previously committed effect. */
    private function reconcile(array $receipt, string $actor, string $businessId, string $site, array $app, string $digest): array
    {
        SuiteFailure::check($receipt['actor'] === $actor && $receipt['business_id'] === $businessId
            && $receipt['site'] === $site && hash_equals($receipt['digest'], $digest), 'import_receipt_conflict', 409);
        $existing = $this->candidates($actor, $businessId, $site, [$app['slug']], $this->pins());
        foreach ($existing[$app['slug']] ?? [] as $item) {
            if ($item['appId'] === $receipt['app_id'] && $item['installationId'] === $receipt['installation_id']
                && $item['compatible'] && $item['version'] === $app['version']) {
                return ['appId'=>$item['appId'], 'installationId'=>$item['installationId'], 'version'=>$item['version'], 'created'=>true];
            }
        }
        throw new SuiteFailure('import_requires_reconciliation', 409);
    }

    public function install(string $actor, string $businessId, string $site, array $app, string $operationToken): array
    {
        SuiteFlags::requireInstall();
        SuiteFailure::check(!$this->db->inTransaction() && $operationToken !== '', 'invalid_import_context', 409);
        $this->authorize($actor, $businessId, $site);
        $key = hash('sha256', $operationToken);
        $digest = hash('sha256', json_encode([$actor, $businessId, $site, self::identity($app)], JSON_THROW_ON_ERROR));
        $lookup = fn() => $this->query('SELECT * FROM suite_import_receipts WHERE token_hash=?', [$key])->fetch(PDO::FETCH_ASSOC);
        if ($prior = $lookup()) return $this->reconcile($prior, $actor, $businessId, $site, $app, $digest);

        $id = $app['id'];
        $binding = isset($app['binding']) ? [$id=>$app['binding']] : [];
        $fresh = $this->resolve($actor, $businessId, $site, [$id=>$app['slug']], $binding,
            $app['folderId'] ?? null, substr($key, 0, 32));
        $resolved = $fresh['apps'][$id];
        SuiteFailure::check(!$fresh['blockers'] && self::identity($resolved) === self::identity($app), 'import_plan_changed', 409);
        if ($resolved['action'] === 'reuse') {
            $source = $this->native->project($app['appId']);
            SuiteFailure::check($source && hash_equals($app['project'], SuitePackage::projectDigest($source)),
                'incompatible_instance', 409);
            return ['appId'=>$app['appId'], 'installationId'=>$app['installationId'], 'version'=>$app['version'], 'created'=>false];
        }
        // Stable, explicit target. The normal install lock and cross-store journal
        // use this key on every retry, including interruptions before MySQL commit.
        $write = function (PDO $db, string $install, array $ids) use ($actor, $businessId, $site, $key, $digest): void {
            SuiteFlags::requireInstall();
            SuiteFailure::check($db === $this->db && $db->inTransaction() && count($ids) === 1, 'unexpected_import', 409);
            SuiteFailure::check($this->query('SELECT owner_id FROM workspace_businesses WHERE id=? FOR UPDATE',
                [$businessId])->fetchColumn() === $actor, 'access_required', 403);
            $this->query('INSERT INTO suite_import_receipts
                (token_hash,digest,actor,business_id,site,installation_id,app_id,created_at) VALUES(?,?,?,?,?,?,?,?)',
                [$key, $digest, $actor, $businessId, $site, $install, $ids[0], time()]);
        };
        try {
            $this->packs->importPack($fresh['artifact'], $actor, approvedConnectorGrants: [], receipt: $write);
        } catch (\Throwable $e) {
            if ($prior = $lookup()) return $this->reconcile($prior, $actor, $businessId, $site, $app, $digest);
            if ($e instanceof SuiteFailure) throw $e;
            if ($e instanceof \InvalidArgumentException || $e->getCode() === 409) throw new SuiteFailure('import_plan_changed', 409);
            throw new SuiteFailure('import_retry', 503);
        }
        $receipt = $lookup();
        SuiteFailure::check($receipt, 'import_requires_reconciliation', 409);
        return $this->reconcile($receipt, $actor, $businessId, $site, $app, $digest);
    }
}
