<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use DateTimeImmutable;
use DateTimeZone;
use FormLogic\Services\NativeAppService;
use PDO;

/**
 * Authenticated host only. Read proposals from two independent, pinned primary
 * installations. No endpoint accepts these contexts or database expressions.
 * Each destination needs a separate action review before any command can run.
 */
final class OperationsReader
{
    private const PAIRS = [
        'C117'=>['FL-078','FL-071'], 'C120'=>['FL-080','FL-076'],
        'C299'=>['FL-247','FL-249'], 'C300'=>['FL-248','FL-211'], 'C343'=>['FL-071','FL-094'],
        'C232'=>['FL-181','FL-171'], 'C310'=>['FL-181','FL-008'], 'C410'=>['FL-181','FL-179'],
        'C411'=>['FL-181','FL-172'], 'C414'=>['FL-181','FL-186'],
    ];

    public function __construct(private NativeAppService $native) {}

    public static function contract(string $id): array
    {
        $entry = RouteCatalogue::entry($id);
        PolicyFailure::check(isset(self::PAIRS[$id]) && [$entry['source'], $entry['destination']] === self::PAIRS[$id],
            'unknown_contract', 422);
        $alias = ['origin'=>'source', 'class'=>'alias', 'as_alias'=>true];
        $local = ['origin'=>'local', 'class'=>'product'];
        $instant = ['origin'=>'source', 'class'=>'instant'];
        $unit = match ($id) {
            'C120'=>'ea', 'C299'=>'each', 'C343'=>'packs', default=>null,
        };
        $measure = ['origin'=>'source', 'class'=>'quantity', 'unit'=>$unit, 'scale'=>0];
        $bindings = match ($id) {
            'C117'=>[
                'order_ref'=>['origin'=>'local','class'=>'document'], 'product_ref'=>$local,
                'portions_count'=>['origin'=>'source','class'=>'count','min'=>1,'max'=>1000000], 'due_at'=>$instant,
            ],
            'C120'=>[
                'station_ref'=>['origin'=>'source','class'=>'site'], 'product_ref'=>$local,
                'quantity'=>$measure, 'returned_at'=>$instant,
            ],
            'C299'=>['product_ref'=>$local, 'replacement_qty'=>$measure],
            'C300'=>[
                'branch_ref'=>['origin'=>'source','class'=>'site'],
                'exception_code'=>['origin'=>'source','class'=>'status','values'=>['IT_HARDWARE']],
            ],
            'C343'=>[
                'batch_ref'=>['origin'=>'source','class'=>'document'],
                'product_ref'=>['origin'=>'source','class'=>'product'], 'quantity'=>$measure,
            ],
            default=>['member_ref'=>$alias,'active_flag'=>['origin'=>'source','class'=>'status']],
        };
        if ($unit !== null) {
            $bindings['unit'] = ['origin'=>'source','class'=>'unit','values'=>[$unit]];
        }
        if ($id === 'C232') {
            $bindings['season_ref'] = $alias;
        }
        return FieldContract::fromDesign($entry, RouteCatalogue::types(), $bindings, array_keys($bindings));
    }

    public function read(string $id, string $operation, array $context, array $selected): array
    {
        $route = self::contract($id);
        PolicyFailure::check(($context['route'] ?? null) === $id && !NativeAppService::hasSandboxRootOverrides());
        PolicyFailure::check(in_array($operation, ['propose','review'], true), 'operation_not_permitted');
        RoutePolicy::authorizeRead($route, $operation, $context, $selected);
        PolicyFailure::check(!array_diff($route['required'], $selected), 'fields_required', 422);
        PolicyFailure::check(is_int($context['version'] ?? null) && $context['version'] > 0
            && is_string($context['record'] ?? null) && $context['record'] !== '', 'stale_record', 409);
        PolicyFailure::check(($context['mapped_record'] ?? null) === $context['record']
            && is_string($context['target'] ?? null) && $context['target'] !== ''
            && is_int($context['target_version'] ?? null) && $context['target_version'] > 0, 'missing_mapping', 409);
        foreach (['source','destination'] as $side) {
            $this->assertPack($context[$side.'_install'], $route[$side], $context, $side);
        }
        [$source, $local] = $this->snapshot($context['source_install'], $route['source'], function (PDO $a) use ($route, $id, $context) {
            return $this->snapshot($context['destination_install'], $route['destination'],
                static fn (PDO $b) => match ($id) {
                    'C117'=>self::bakery($a, $b, $context),
                    'C120'=>self::cup($a, $b, $context),
                    'C299'=>self::replacement($a, $b, $context),
                    'C300'=>self::support($a, $b, $context),
                    'C343'=>self::batch($a, $b, $context),
                    default=>self::membership($a, $b, $id, $context),
                }
            );
        });
        return RoutePolicy::project($route, $operation, $context, $selected, $source, $local)
            + ['review_only'=>true];
    }

    private function assertPack(string $app, string $code, array $context, string $side): void
    {
        static $pins;
        $pins ??= json_decode((string)file_get_contents(dirname(__DIR__, 3).'/resources/workspace/operations.v1.json'),
            true, 16, JSON_THROW_ON_ERROR);
        PolicyFailure::check(isset($pins[$code]) && ($context[$side.'_pack'] ?? null) === $code
            && is_string($context[$side.'_project'] ?? null)
            && $this->native->projectKey($app) === $context[$side.'_project']
            && $this->native->databaseAppId($app) === $app && $this->native->hasManagedDatabase($app), 'instance_changed', 409);
        $pin = $pins[$code];
        $manifest = $this->native->installedManifest($app);
        $files = $this->native->project($app)['files'] ?? [];
        $backend = array_filter($files, static fn ($key) => str_starts_with($key, 'backend/'), ARRAY_FILTER_USE_KEY);
        ksort($backend);
        PolicyFailure::check(($manifest['id'] ?? null) === $pin['slug'] && ($manifest['version'] ?? null) === $pin['version']
            && ($manifest['databases'][0]['schemaVersion'] ?? null) === $pin['schema_version']
            && ($manifest['backend']['entry'] ?? null) === 'backend/index.php'
            && hash('sha256', json_encode($backend, JSON_THROW_ON_ERROR)) === $pin['backend_sha256'],
            'incompatible_package', 409);
    }

    private function snapshot(string $app, string $code, callable $read): array
    {
        return $this->native->withDatabase($app, static function (PDO $db) use ($code, $read) {
            $db->exec('PRAGMA query_only=ON');
            $db->beginTransaction();
            try {
                $table = in_array($code, ['FL-094','FL-179','FL-181'], true) ? 'app_settings' : 'settings';
                PolicyFailure::check((int)$db->query('PRAGMA user_version')->fetchColumn() === 2
                    && (int)$db->query("SELECT COUNT(*) FROM $table WHERE setup_completed=1")->fetchColumn() === 1,
                    'setup_required', 409);
                return $read($db);
            } finally {
                $db->rollBack();
            }
        }, requirePrimary:true);
    }

    private static function one(PDO $db, string $sql, array $args, int $revision): array
    {
        $stmt = $db->prepare($sql);
        $stmt->execute($args);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        PolicyFailure::check(is_array($row) && !$stmt->fetch(), 'not_actionable', 409);
        PolicyFailure::check($row['version'] === $revision, 'stale_record', 409);
        return $row;
    }

    private static function local(array $c, string $value, int $revision): array
    {
        return ['value'=>$value, 'authority'=>$c['destination_install'], 'revision'=>$revision];
    }

    private static function zone(array $c): DateTimeZone
    {
        PolicyFailure::check(in_array($c['zone'] ?? null, DateTimeZone::listIdentifiers(), true), 'invalid_instant', 422);
        return new DateTimeZone($c['zone']);
    }

    private static function bakery(PDO $a, PDO $b, array $c): array
    {
        // Project only the matching anonymous count. The JSON also contains
        // dietary flags, preparation notes and prices that must remain private.
        $row = self::one($a, "SELECT g.version,g.service_date,g.sitting_time,json_extract(d.value,'$.count') AS qty
            FROM freezes f JOIN dining_groups g ON g.id=f.dining_group_id,
            json_each(f.course_totals_json) AS bucket, json_each(bucket.value,'$.dishes') AS d
            WHERE f.id=? AND f.action_type='frozen' AND g.status='frozen' AND g.is_frozen=1 AND g.frozen_at=f.created_at
            AND f.unresolved_seats_snapshot=0 AND f.total_guests_snapshot=f.resolved_seats_snapshot
            AND f.is_demo=0 AND g.is_demo=0 AND json_extract(d.value,'$.course_id')=?
            AND json_extract(d.value,'$.count')<=f.resolved_seats_snapshot
            AND NOT EXISTS (SELECT 1 FROM freezes later WHERE later.dining_group_id=g.id AND later.rowid>f.rowid)",
            [$c['record'], $c['course'] ?? null], $c['version']);
        $zone = self::zone($c);
        $instant = $c['service_instant'] ?? null;
        PolicyFailure::check(is_string($instant) && str_starts_with($instant, $row['service_date'].'T'.$row['sitting_time'].':00'),
            'invalid_instant', 409);
        $order = self::one($b, "SELECT o.version,o.product_id,p.version AS product_revision
            FROM standing_orders o JOIN products p ON p.id=o.product_id JOIN accounts a ON a.id=o.account_id
            WHERE o.id=? AND o.product_id=? AND o.status='active' AND p.status='active' AND a.status='active'
            AND o.is_demo=0 AND p.is_demo=0 AND a.is_demo=0 AND o.day_of_week=CAST(strftime('%w',?,'-1 day') AS INTEGER)+1
            AND NOT EXISTS (SELECT 1 FROM exceptions e WHERE e.account_id=o.account_id AND e.product_id=o.product_id
                AND e.status='active' AND e.bake_date=?)",
            [$c['target'], $c['product'] ?? null, $row['service_date'], $row['service_date']], $c['target_version']);
        return [['portions_count'=>$row['qty'],'due_at'=>['value'=>$instant,'zone'=>$zone->getName()]], [
            'order_ref'=>self::local($c, $c['target'], $order['version']),
            'product_ref'=>self::local($c, $order['product_id'], $order['product_revision']),
        ]];
    }

    private static function cup(PDO $a, PDO $b, array $c): array
    {
        // A return belongs to one numbered physical cup. Its issue is unique.
        $row = self::one($a, "SELECT i.version,r.return_station_id,r.returned_at,COUNT(*) AS physical_count
            FROM returns r JOIN issues i ON i.id=r.issue_id AND i.cup_id=r.cup_id
            JOIN cups p ON p.id=r.cup_id JOIN stations s ON s.id=r.return_station_id
            WHERE r.id=? AND i.status='returned_refunded' AND r.cup_condition='good' AND i.returned_at=r.returned_at
            AND i.issued_at<=r.returned_at AND r.issue_station_id=i.issue_station_id
            AND i.cup_number=p.cup_number AND r.cup_number=p.cup_number AND s.status='active'
            AND NOT EXISTS (SELECT 1 FROM issues newer WHERE newer.cup_id=i.cup_id AND newer.rowid>i.rowid)
            AND r.return_station_id=i.return_station_id AND p.current_station_id=s.id AND p.status='returned_dirty'
            AND p.cup_type_code=? AND i.is_demo=0 AND p.is_demo=0 AND s.is_demo=0 AND r.is_demo=0 GROUP BY r.id",
            [$c['record'], $c['cup_type'] ?? null], $c['version']);
        PolicyFailure::check($row['physical_count'] === 1, 'not_actionable', 409);
        $target = self::one($b, "SELECT version FROM products WHERE id=? AND status='active' AND unit='ea'
            AND returnable_to_store=1 AND is_demo=0", [$c['target']], $c['target_version']);
        return [['station_ref'=>$row['return_station_id'], 'quantity'=>(string)$row['physical_count'], 'unit'=>'ea',
            'returned_at'=>['value'=>$row['returned_at'], 'zone'=>'UTC']],
            ['product_ref'=>self::local($c, $c['target'], $target['version'])]];
    }

    private static function replacement(PDO $a, PDO $b, array $c): array
    {
        $row = self::one($a, "SELECT d.version,d.approved_qty,i.unit_label FROM inspections x
            JOIN requests r ON r.id=x.request_id AND r.order_id=x.order_id AND r.item_id=x.item_id
            JOIN decisions d ON d.inspection_id=x.id AND d.request_id=r.id AND d.item_id=x.item_id AND d.order_id=x.order_id
            JOIN items i ON i.id=x.item_id AND i.order_id=x.order_id JOIN orders o ON o.id=x.order_id
            WHERE x.id=? AND x.status='recorded' AND x.warranty_valid=1 AND x.serial_verified=1 AND x.fault_confirmed=1
            AND d.status='issued' AND d.remedy_type='replacement' AND d.approved_qty>0 AND d.approved_qty<=r.rma_qty
            AND trim(d.decided_by)<>'' AND d.decided_date>=x.inspected_date AND r.status='completed' AND r.review_stage='completed'
            AND trim(r.completed_at)<>'' AND trim(r.completed_by)<>'' AND i.unit_label='each' AND i.id=?
            AND i.status NOT IN ('archived','cancelled') AND o.status NOT IN ('archived','cancelled')
            AND d.is_demo=0 AND x.is_demo=0 AND r.is_demo=0 AND i.is_demo=0 AND o.is_demo=0
            AND d.is_internal=0 AND x.is_internal=0 AND r.is_internal=0 AND i.is_internal=0 AND o.is_internal=0",
            [$c['record'], $c['source_item'] ?? null], $c['version']);
        $item = self::one($b, "SELECT version FROM items WHERE id=? AND status='active' AND is_demo=0
            AND is_internal=0 AND base_unit='each'", [$c['target']], $c['target_version']);
        return [['replacement_qty'=>(string)$row['approved_qty'],'unit'=>$row['unit_label']],
            ['product_ref'=>self::local($c, $c['target'], $item['version'])]];
    }

    private static function support(PDO $a, PDO $b, array $c): array
    {
        // There is no native IT category. An approved versioned item taxonomy
        // must identify the failed equipment check. Never infer this from text.
        $tag = $c['classification'] ?? null;
        PolicyFailure::check(is_array($tag) && ($tag['approved'] ?? null) === true
            && ($tag['code'] ?? null) === 'IT_HARDWARE' && ($tag['source_install'] ?? null) === $c['source_install']
            && ($tag['branch'] ?? null) === ($c['branch'] ?? null), 'classification_required', 409);
        $row = self::one($a, "SELECT e.version,e.branch_id FROM exceptions e
            JOIN branches b ON b.id=e.branch_id JOIN runs r ON r.id=e.run_id AND r.branch_id=e.branch_id
            JOIN answers a ON a.id=e.answer_id AND a.run_id=r.id AND a.version_id=r.version_id AND a.branch_id=e.branch_id
            JOIN versions v ON v.id=a.version_id AND v.template_id=r.template_id
            WHERE e.id=? AND e.branch_id=? AND a.version_id=? AND a.item_key=? AND e.category='equipment'
            AND r.status='completed' AND trim(r.completed_at)<>'' AND a.answer_status='failed' AND a.status='active'
            AND a.task_category='equipment' AND a.template_version_no=v.version_no AND r.template_version_no=v.version_no
            AND 1=(SELECT COUNT(*) FROM json_each(v.items_json) j WHERE json_extract(j.value,'$.item_key')=a.item_key
                AND json_extract(j.value,'$.category')='equipment')
            AND b.status='active' AND e.status='open' AND v.status IN ('published','superseded') AND v.is_locked=1
            AND b.is_demo=0 AND e.is_demo=0 AND a.is_demo=0 AND r.is_demo=0 AND v.is_demo=0
            AND e.is_internal=0 AND a.is_internal=0 AND b.is_internal=0 AND r.is_internal=0 AND v.is_internal=0",
            [$c['record'], $c['branch'] ?? null, $tag['version_id'] ?? null, $tag['item_key'] ?? null], $c['version']);
        self::one($b, "SELECT version FROM clients WHERE id=? AND status='active' AND is_demo=0",
            [$c['target']], $c['target_version']);
        return [['branch_ref'=>$row['branch_id'], 'exception_code'=>$tag['code']], []];
    }

    private static function batch(PDO $a, PDO $b, array $c): array
    {
        $row = self::one($a, "SELECT b.version,b.batch_ref,b.product_id,b.total_qty FROM batches b
            JOIN products p ON p.id=b.product_id WHERE b.id=? AND p.id=? AND b.status='baked' AND trim(b.baked_at)<>''
            AND trim(b.locked_at)<>'' AND b.total_qty=b.standing_qty+b.exception_delta_qty
            AND b.total_qty BETWEEN 1 AND 1000000 AND p.unit_label='pack' AND p.status='active'
            AND b.is_demo=0 AND p.is_demo=0", [$c['record'], $c['product'] ?? null], $c['version']);
        self::one($b, "SELECT version FROM lots WHERE id=? AND supplier_lot_ref=? AND status='active'
            AND unit='packs' AND qty_received_mu=? AND is_demo=0",
            [$c['target'], $row['batch_ref'], $row['total_qty'] * 1000], $c['target_version']);
        return [['batch_ref'=>$row['batch_ref'], 'product_ref'=>$row['product_id'],
            'quantity'=>(string)$row['total_qty'], 'unit'=>'packs'], []];
    }

    private static function membership(PDO $a, PDO $b, string $id, array $c): array
    {
        $today = (new DateTimeImmutable('now', self::zone($c)))->format('Y-m-d');
        $row = self::one($a, "SELECT r.version,c.season_id FROM renewal_coverages c
            JOIN members m ON m.id=c.member_id JOIN membership_seasons s ON s.id=c.season_id
            JOIN renewals r ON r.id=c.renewal_id AND r.season_id=s.id
            JOIN plans p ON p.id=r.plan_id AND p.id=m.plan_id
            WHERE m.id=? AND s.id=? AND s.status='open' AND m.status='active' AND p.status='active'
            AND c.status='active' AND r.status='active' AND c.member_role_snapshot=m.member_role
            AND ((r.billing_scope='individual' AND r.member_id=m.id AND m.member_role='individual'
                  AND c.household_id IS NULL AND r.household_id IS NULL AND m.household_id IS NULL AND ?<>'C310')
              OR (r.billing_scope='household' AND r.household_id=m.household_id AND c.household_id=m.household_id
                AND m.member_role IN ('primary','partner','dependant') AND p.plan_type='family'
                AND EXISTS (SELECT 1 FROM households h WHERE h.id=m.household_id AND h.plan_id=p.id
                    AND h.status='active' AND h.is_demo=0)))
            AND s.start_date=date(s.start_date,'+0 days') AND s.end_date=date(s.end_date,'+0 days')
            AND c.coverage_start_date=date(c.coverage_start_date,'+0 days')
            AND c.coverage_end_date=date(c.coverage_end_date,'+0 days') AND r.renewed_date=date(r.renewed_date,'+0 days')
            AND ? BETWEEN s.start_date AND s.end_date AND ? BETWEEN c.coverage_start_date AND c.coverage_end_date
            AND r.renewed_date<=? AND s.is_demo=0 AND p.is_demo=0 AND r.is_demo=0 AND c.is_demo=0 AND m.is_demo=0",
            [$c['record'], $c['season'] ?? null, $id, $today, $today, $today], $c['version']);
        $table = match ($id) {
            'C232','C411'=>'players', 'C410'=>'anglers', 'C310'=>'households', 'C414'=>'members',
            default=>throw new PolicyFailure('unknown_contract', 422),
        };
        self::one($b, "SELECT version FROM $table WHERE id=? AND status='active' AND is_demo=0",
            [$c['target']], $c['target_version']);
        $aliases = ['member_ref'=>$c['record']];
        if ($id === 'C232') {
            $aliases['season_ref'] = $row['season_id'];
        }
        $source = ['active_flag'=>true];
        foreach ($aliases as $key=>$subject) {
            $token = $c['alias_bindings'][$key] ?? null;
            PolicyFailure::check(is_array($token) && ($token['subject'] ?? null) === $subject);
            $source[$key] = $token['value'] ?? null;
        }
        return [$source, []];
    }
}
