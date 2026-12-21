<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use DateTimeImmutable;
use DateTimeZone;
use FormLogic\Services\NativeAppService;
use PDO;

/**
 * Host-only, read-only observations from independently installed factories.
 * A card is neither an approved command nor a reservation. No caller-supplied
 * SQL, no registration, no publishing, no implicit business state transitions.
 */
final class FactoryReader
{
    private const BACKENDS = [
        'FL-001'=>'c268d51878738c055c5424ce2dbf63178350022313fad25644ba95839123943d',
        'FL-033'=>'6b6925e64cd80bb3ad2459002a0d4e5a7f862aa411e9d2aea48639653acf6b1a',
        'FL-040'=>'99a088c86e71e49b9703e03601c24f7e80f4efaafe930f118e02a508c2a3eb19',
        'FL-091'=>'7a3dcb6203120a874ace40371021e2bb7c1363bf7fb924ea0675bfe165b5486a',
        'FL-092'=>'b60b61688cde2c18349b6d403b1a19f73bb19e21440c98f8f0efa6c538d16012',
        'FL-093'=>'97d7051ccef7d1936dc3665a13497ae606161951dab20301687e025aaf8363b0',
        'FL-094'=>'47ac7d23a5191b5973e3df1e19ea604211c71706a12d566886f6c047981289dc',
        'FL-095'=>'83ddc87c0ef8bb7e1769e463c79f73b7e491c06874a9f25ee8269b8cf47678c3',
        'FL-096'=>'b4866e47cf46cdd4d9a9743f594d70f3fddc5929d841ae414e4b736170525968',
        'FL-097'=>'c7c2afaa3e75d50924abd1dc8c6593b2e53dea3510c29b61fad24749a591b000',
        'FL-098'=>'2797525eb672ec6293325fbb294588470ab7d9a6d8bc036e0a5b3b94f7a79004',
        'FL-099'=>'63a6b6ea7183f75c9f989b4190fccf5e7ddba0ce744ebef330bf5556904974a0',
        'FL-100'=>'3b2c475b0adc51c1380b41646b2a266ac78bb8992df297764633204948e442cc',
        'FL-120'=>'9aa34897f147292a08fb1906a9a9f8c6d2a1c773347b9eb29c7923261668d1c9',
        'FL-239'=>'186764a388726ba06e535d85bf19984495a0c5a7ca79ff6a1fbb9514a5f60c3d',
        'FL-242'=>'0789ff925e72aa674b314475edc78bb99d1f0e16a9eb1a50b8360e7e36695446',
        'FL-249'=>'a726616352e80df930dc989f8a1644458dbbe599ac9a4cc4a1ee865940ab5744',
        'FL-250'=>'ae4689adbfe65c26f4145797c413d61381c369bad0fe9bdcc6726954631e0d05',
    ];

    private const PAIRS = [
        'C003'=>['FL-001','FL-250'],
        'C133'=>['FL-091','FL-094'], 'C134'=>['FL-092','FL-091'], 'C135'=>['FL-093','FL-091'],
        'C136'=>['FL-094','FL-040'], 'C137'=>['FL-095','FL-092'], 'C138'=>['FL-096','FL-094'], 'C139'=>['FL-097','FL-098'],
        'C140'=>['FL-098','FL-249'], 'C141'=>['FL-099','FL-098'], 'C142'=>['FL-100','FL-091'],
        'C291'=>['FL-239','FL-097'], 'C301'=>['FL-249','FL-092'], 'C302'=>['FL-250','FL-242'],
        'C359'=>['FL-097','FL-120'], 'C360'=>['FL-098','FL-033'],
    ];

    public function __construct(private NativeAppService $native) {}

    /** Host context is rebuilt at every operation. Resolve both sides of the approved crosswalk first. */
    public function read(string $id, string $operation, array $context, array $selected): array
    {
        $entry = RouteCatalogue::entry($id);
        PolicyFailure::check(($context['route'] ?? null) === $id
            && (self::PAIRS[$id] ?? null) === [$entry['source'],$entry['destination']]
            && !NativeAppService::hasSandboxRootOverrides(), 'unknown_contract', 422);
        PolicyFailure::check(in_array($operation, ['propose','review','lookup'], true), 'operation_not_permitted');
        RoutePolicy::authorizeRead($entry, $operation, $context, $selected);
        $required = $id === 'C360' ? ['order_ref','ready_at'] : $entry['fields'];
        if (($context['suite_comparison']??false)===true) {
            PolicyFailure::check(FactoryLookup::available() && in_array($id,['C138','C142'],true),'unknown_contract',422);
            // The actual hold action accepts calendar dates. Never guess an instant.
            if ($id==='C142') $required=['gauge_ref','hold_status'];
        }
        PolicyFailure::check(count($selected) === count($required) && !array_diff($required,$selected), 'fields_required', 422);
        PolicyFailure::check(is_string($context['reference_key'] ?? null) && strlen($context['reference_key']) >= 32
            && is_int($context['mapping_revision'] ?? null) && $context['mapping_revision'] > 0, 'missing_mapping', 409);
        foreach (['record','target'] as $key) {
            PolicyFailure::check(is_string($context[$key] ?? null) && $context[$key] !== '', 'missing_mapping', 409);
        }
        foreach (['version','target_version'] as $key) {
            PolicyFailure::check(is_int($context[$key] ?? null) && $context[$key] > 0, 'stale_record', 409);
        }
        foreach (['source','destination'] as $side) {
            $this->verify($entry[$side], $side, $context);
        }

        $observed = $this->snapshot($context['source_install'], function (PDO $source) use ($id, $context): array {
            return $this->snapshot($context['destination_install'], static function (PDO $destination) use ($source, $id, $context) {
                return match ($id) {
                    'C003' => self::hireCost($source, $destination, $context),
                    'C133' => self::output($source, $destination, $context),
                    'C134' => self::bill($source, $destination, $context),
                    'C135' => self::fabrication($source, $destination, $context),
                    'C136' => self::shipment($source, $destination, $context),
                    'C137' => self::specification($source, $destination, $context),
                    'C138' => self::label($source, $destination, $context),
                    'C139' => self::maintenance($source, $destination, $context),
                    'C140' => self::shortage($source, $destination, $context),
                    'C141' => self::wholesale($source, $destination, $context),
                    'C142' => self::hold($source, $destination, $context),
                    'C291' => self::reading($source, $destination, $context),
                    'C301' => self::offer($source, $destination, $context),
                    'C302' => self::benchmark($source, $destination, $context),
                    'C359' => self::shutdown($source, $destination, $context),
                    'C360' => self::completedPick($source, $destination, $context),
                    default => throw new PolicyFailure('unknown_contract', 422),
                };
            });
        });
        $bindings = $payload = $local = [];
        $dictionary = RouteCatalogue::types();
        foreach ($selected as $key) {
            if ($key === 'component_ref' || ($id === 'C003' && $key === 'job_ref')) {
                $bindings[$key] = ['origin'=>'local','class'=>'item'];
                $local[$key] = ['value'=>$context['target'], 'authority'=>$context['destination_install'],
                    'revision'=>$context['target_version']];
                continue;
            }
            PolicyFailure::check(isset($observed[$key]), 'missing_field', 409);
            $value = $observed[$key];
            $definition = match ($dictionary[$key]) {
                'reference' => ['class'=>$id === 'C360' ? 'consignment' : 'document'],
                'instant' => ['class'=>'instant'],
                'date' => ['class'=>'date'],
                'code' => $key === 'service_code' ? ['class'=>'service','values'=>$context['service_codes']]
                    : ['class'=>'status','values'=>['active']],
                'decimal' => ['class'=>'quantity','scale'=>$id === 'C136' ? 3 : 0,'unit'=>$context['unit']],
                'unit' => ['class'=>'unit','values'=>[$context['unit']]],
                'minor' => ['class'=>'amount','scale'=>2,'currency'=>$context['currency']],
                'currency' => ['class'=>'currency','values'=>[$context['currency']]],
                default => throw new PolicyFailure('unknown_field_type', 422),
            };
            $bindings[$key] = ['origin'=>'source'] + $definition;
            $payload[$key] = match ($dictionary[$key]) {
                'reference' => self::reference($context, $key, $value),
                'instant' => self::instant($value, $context),
                default => $value,
            };
        }
        $contract = FieldContract::fromDesign($entry, $dictionary, $bindings, $selected);
        $review = RoutePolicy::project($contract, $operation, $context, $selected, $payload, $local);
        $digest = hash('sha256', MiningContract::canonical([$id, $context['version'], $context['target_version'],
            self::reference($context, 'record', $context['record']),self::reference($context, 'target', $context['target']),$review]));
        if (array_key_exists('expected_digest', $context)) {
            PolicyFailure::check($context['expected_digest'] === $digest, 'stale_record', 409);
        }
        return $review + ['sourceVersion'=>$context['version'],'observedAt'=>gmdate('Y-m-d\TH:i:s\Z'),
            'digest'=>$digest,'command'=>null];
    }

    private function verify(string $code, string $side, array $c): void
    {
        $app = $c[$side.'_install'];
        PolicyFailure::check(($c[$side.'_pack'] ?? null) === $code && is_string($c[$side.'_project'] ?? null)
            && $c[$side.'_project'] !== '' && $this->native->projectKey($app) === $c[$side.'_project']
            && $this->native->databaseAppId($app) === $app && $this->native->hasManagedDatabase($app),
            'instance_changed', 409);
        $manifest = $this->native->installedManifest($app);
        $files = $this->native->project($app)['files'] ?? [];
        $backend = array_filter($files, static fn($path) => str_starts_with($path, 'backend/'), ARRAY_FILTER_USE_KEY);
        ksort($backend);
        // The reviewed 1.0.1 label pack has the identical backend and schema.
        $version=$code === 'FL-001' ? '1.1.0' : '1.0.0';
        if ($code==='FL-096' && $c['route']==='C138' && ($c['suite_comparison']??false)===true) $version='1.0.1';
        PolicyFailure::check(($manifest['version'] ?? null) === $version
            && ($manifest['databases'][0]['schemaVersion'] ?? null) === ($code === 'FL-001' ? 3 : 2)
            && ($manifest['backend']['entry'] ?? null) === 'backend/index.php'
            && self::BACKENDS[$code] === hash('sha256', json_encode($backend, JSON_THROW_ON_ERROR)),
            'unreviewed_backend', 409);
    }

    private function snapshot(string $app, callable $read): array
    {
        return $this->native->withDatabase($app, static function (PDO $db) use ($read) {
            $db->exec('PRAGMA query_only=ON');
            $db->beginTransaction();
            try {
                return $read($db);
            } finally {
                $db->rollBack();
            }
        }, requirePrimary: true);
    }

    private static function one(PDO $db, string $sql, array $params, ?int $version = null): array
    {
        $q = $db->prepare($sql);
        $q->execute($params);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        PolicyFailure::check($row !== false, 'not_actionable', 409);
        PolicyFailure::check($q->fetch() === false, 'ambiguous_mapping', 409);
        PolicyFailure::check($version === null || $row['version'] === $version, 'stale_record', 409);
        return $row;
    }

    private static function reference(array $c, string $key, string $value): string
    {
        PolicyFailure::check($value !== '', 'missing_mapping', 409);
        return hash_hmac('sha256', MiningContract::canonical([$c['source_business'], $c['source_site'], $c['route'],
            $c['source_install'], $c['destination_install'], $c['mapping_revision'], $key, $value]), $c['reference_key']);
    }

    private static function instant(string $utc, array $c): array
    {
        PolicyFailure::check(is_string($c['zone'] ?? null)
            && in_array($c['zone'], DateTimeZone::listIdentifiers(), true), 'invalid_instant', 422);
        $format = 'Y-m-d\TH:i:s\Z';
        $date = DateTimeImmutable::createFromFormat('!'.$format, $utc, new DateTimeZone('UTC'));
        PolicyFailure::check($date && $date->format($format) === $utc, 'invalid_instant', 422);
        return ['value'=>$date->setTimezone(new DateTimeZone($c['zone']))->format('Y-m-d\TH:i:sP'),'zone'=>$c['zone']];
    }

    private static function date(array $c): string
    {
        $value = $c['as_of'] ?? '';
        $date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        PolicyFailure::check($date && $date->format('Y-m-d') === $value, 'invalid_date', 422);
        return $value;
    }

    private static function quantity(array $c, mixed $amount, string $unit): array
    {
        PolicyFailure::check(is_int($amount) && $amount > 0, 'invalid_quantity', 409);
        PolicyFailure::check($unit !== '' && $unit === ($c['unit'] ?? null), 'unit_mismatch', 409);
        return ['quantity'=>(string)$amount, 'unit'=>$unit];
    }

    private static function output(PDO $db, PDO $to, array $c): array
    {
        $row = self::one($db, "SELECT b.id,b.version,o.product_id,o.finished_stock_qty,o.unit_label_snapshot
            FROM batches b JOIN orders o ON b.order_id=o.id
            WHERE b.id=? AND b.status='completed' AND o.status='completed' AND b.is_demo=0 AND o.is_demo=0
            AND NOT EXISTS(SELECT 1 FROM batches x WHERE x.order_id=o.id AND x.id<>b.id AND x.seq_no>=b.seq_no)
            AND o.total_rework_open_qty=0 AND b.rework_open_qty=0
            AND o.total_rejected_qty=(SELECT SUM(rejected_qty) FROM batches WHERE order_id=o.id)
            AND o.finished_stock_qty=min(b.good_qty,max(0,o.planned_qty-o.total_rejected_qty))",
            [$c['record']], $c['version']);
        self::one($to, "SELECT version FROM runs WHERE id=? AND status='planned' AND is_demo=0",
            [$c['target']], $c['target_version']);
        return ['batch_ref'=>$row['id'],'product_ref'=>$row['product_id']]
            + self::quantity($c, $row['finished_stock_qty'], $row['unit_label_snapshot']);
    }

    private static function bill(PDO $db, PDO $to, array $c): array
    {
        // FL-092 has no effective-date column. Require an explicit company rule,
        // and never silently prefer a release with an ambiguous timestamp.
        PolicyFailure::check(($c['effective_on_release'] ?? null) === true, 'effective_date_unresolved', 409);
        $row = self::one($db, "SELECT r.id,r.version,r.product_id,r.released_at,p.output_unit
            FROM revisions r JOIN products p ON p.id=r.product_id
            WHERE r.id=? AND r.status='released' AND p.status='active' AND r.is_demo=0 AND p.is_demo=0
            AND NOT EXISTS(SELECT 1 FROM revisions other WHERE other.product_id=p.id AND other.id<>r.id
                AND other.status='released' AND other.is_demo=0 AND other.released_at>=r.released_at)",
            [$c['record']], $c['version']);
        $order = self::one($to, "SELECT version,unit_label_snapshot FROM orders WHERE id=? AND is_demo=0 AND status='planned'",
            [$c['target']], $c['target_version']);
        PolicyFailure::check($order['unit_label_snapshot'] === $c['unit'] && $row['output_unit'] === $c['unit'],
            'unit_mismatch', 409);
        $date = substr(self::instant($row['released_at'], $c)['value'], 0, 10);
        PolicyFailure::check($date <= self::date($c), 'not_effective', 409);
        return ['product_ref'=>$row['product_id'],'revision_ref'=>$row['id'],'effective_date'=>$date];
    }

    private static function fabrication(PDO $db, PDO $to, array $c): array
    {
        $row = self::one($db, "SELECT j.id,j.version,j.due_date,j.ordered_qty,p.id part,p.qty_per_assembly
            FROM jobs j JOIN quotes q ON q.id=j.quote_id JOIN parts p ON p.quote_id=q.id
            JOIN price_breaks b ON b.id=j.price_break_id AND b.quote_id=q.id
            WHERE j.id=? AND p.id=? AND p.status='active' AND j.status='queued'
            AND q.status='converted_to_job' AND q.approved_at<>'' AND q.selected_break_id=b.id
            AND b.is_selected=1 AND b.quantity=j.ordered_qty AND q.selected_qty=j.ordered_qty
            AND j.is_demo=0 AND p.is_demo=0 AND q.is_demo=0 AND b.is_demo=0",
            [$c['record'], $c['line'] ?? null], $c['version']);
        $product = self::one($to, "SELECT version,unit_label FROM products WHERE id=? AND status='active' AND is_demo=0",
            [$c['target']], $c['target_version']);
        PolicyFailure::check(($c['piece_unit_confirmed'] ?? null) === true && $row['ordered_qty'] > 0
            && $row['qty_per_assembly'] > 0, 'unit_mismatch', 409);
        return ['job_ref'=>$row['id'],'part_ref'=>$row['part'],'due_date'=>$row['due_date']]
            + self::quantity($c, $row['ordered_qty'] * $row['qty_per_assembly'], $product['unit_label']);
    }

    /** Quantity belongs to one shipped line. Never attribute it to every ingredient in a mixed run. */
    private static function shipment(PDO $db, PDO $to, array $c): array
    {
        $row = self::one($db, "SELECT s.id,s.version,l.qty_shipped_mu,l.unit,t.id lot
            FROM shipments s JOIN shipment_lines l ON l.shipment_id=s.id
            JOIN outputs o ON o.id=l.output_id JOIN runs r ON r.id=o.run_id
            JOIN inputs i ON i.run_id=r.id JOIN lots t ON t.id=i.lot_id
            WHERE s.id=? AND l.id=? AND s.status IN ('dispatched','delivered') AND l.status='active'
            AND o.unit=l.unit AND o.qty_dispatched_mu>=l.qty_shipped_mu AND l.qty_shipped_mu>0
            AND r.status='completed' AND i.source_output_id IS NULL AND i.qty_used_mu>0
            AND NOT EXISTS(SELECT 1 FROM inputs x WHERE x.run_id=r.id AND x.id<>i.id)
            AND s.is_demo=0 AND l.is_demo=0 AND r.is_demo=0 AND o.is_demo=0 AND t.is_demo=0 AND i.is_demo=0",
            [$c['record'],$c['line'] ?? null], $c['version']);
        self::one($to, "SELECT version FROM deliveries WHERE id=? AND status IN ('open','claim_raised') AND is_demo=0",
            [$c['target']], $c['target_version']);
        PolicyFailure::check(is_int($row['qty_shipped_mu']) && $row['unit'] === ($c['unit'] ?? null), 'unit_mismatch', 409);
        $quantity = intdiv($row['qty_shipped_mu'], 1000).'.'.str_pad((string)($row['qty_shipped_mu'] % 1000), 3, '0', STR_PAD_LEFT);
        return ['shipment_ref'=>$row['id'],'lot_ref'=>$row['lot'],'quantity'=>$quantity,'unit'=>$row['unit']];
    }

    private static function specification(PDO $db, PDO $to, array $c): array
    {
        $row = self::one($db, "SELECT r.id,r.version,r.specification_id,r.approved_at
            FROM approvals a JOIN revisions r ON r.id=a.revision_id AND r.specification_id=a.specification_id
            JOIN specifications s ON s.id=a.specification_id
            JOIN samples t ON t.id=a.sample_id AND t.revision_id=r.id AND t.supplier_id=a.supplier_id
            WHERE a.id=? AND a.decision='approved' AND r.approved_for_production=1
            AND r.production_sample_id=a.sample_id AND r.production_supplier_id=a.supplier_id
            AND s.production_approved_revision_id=r.id AND s.latest_revision_id=r.id
            AND s.status='active' AND r.is_latest=1 AND r.approval_status='approved' AND t.status='approved'
            AND a.is_demo=0 AND r.is_demo=0 AND s.is_demo=0 AND t.is_demo=0",
            [$c['record']], $c['version']);
        self::one($to, "SELECT version FROM components WHERE id=? AND is_demo=0 AND status='active'",
            [$c['target']], $c['target_version']);
        return ['spec_ref'=>$row['specification_id'],'revision_ref'=>$row['id'],'approved_at'=>$row['approved_at']];
    }

    private static function label(PDO $db, PDO $to, array $c): array
    {
        $asOf = self::date($c);
        $row = self::one($db, "SELECT q.version,q.product_id,q.label_id,q.revision_id,r.effective_date
            FROM releases q JOIN labels l ON l.id=q.label_id AND l.product_id=q.product_id AND l.variant_id=q.variant_id
            JOIN variants v ON v.id=l.variant_id AND v.product_id=l.product_id JOIN products p ON p.id=l.product_id
            JOIN revisions r ON r.id=q.revision_id AND r.label_id=l.id
            WHERE q.id=? AND q.status IN ('queued','printed') AND l.current_approved_revision_id=r.id
            AND r.status='approved' AND l.status='active' AND v.status='active' AND p.status='active'
            AND q.language_code_snapshot=l.language_code AND q.size_code_snapshot=l.size_code AND v.size_code=l.size_code
            AND r.effective_date<=? AND (r.expiry_date='' OR r.expiry_date>=?)
            AND q.is_demo=0 AND l.is_demo=0 AND r.is_demo=0 AND p.is_demo=0 AND v.is_demo=0",
            [$c['record'],$asOf,$asOf], $c['version']);
        self::one($to, "SELECT version FROM runs WHERE id=? AND is_demo=0 AND status='planned'",
            [$c['target']], $c['target_version']);
        return ['product_ref'=>$row['product_id'],'label_ref'=>$row['label_id'],'revision_ref'=>$row['revision_id'],
            'effective_date'=>$row['effective_date']];
    }

    private static function warehouseUnit(PDO $db, array $c): string
    {
        return self::one($db, "SELECT version,uom FROM skus WHERE id=? AND status='active' AND is_demo=0",
            [$c['target']], $c['target_version'])['uom'];
    }

    private static function maintenance(PDO $db, PDO $to, array $c): array
    {
        $request = $c['approved_demand'] ?? null;
        PolicyFailure::check(is_array($request) && ($request['active'] ?? null) === true
            && ($request['part'] ?? null) === $c['record']
            && ($request['installation'] ?? null) === $c['source_install']
            && is_int($request['order_version'] ?? null) && is_string($request['order'] ?? null),
            'unapproved_demand', 409);
        PolicyFailure::check(($request['version'] ?? null) === $c['version'], 'stale_record', 409);
        // FL-097 issues already consume stock. Never use an issue as new demand.
        $row = self::one($db, "SELECT p.version,p.id,p.unit_of_measure,o.id work_order FROM parts p JOIN orders o ON o.id=?
            WHERE p.id=? AND p.status='active' AND o.status='awaiting_parts' AND o.version=?
            AND p.is_demo=0 AND o.is_demo=0
            AND NOT EXISTS(SELECT 1 FROM issues i WHERE i.part_id=p.id AND i.order_id=o.id AND i.status='issued')",
            [$request['order'],$c['record'],$request['order_version']], $c['version']);
        PolicyFailure::check($row['unit_of_measure'] === self::warehouseUnit($to, $c)
            && $row['unit_of_measure'] === ($request['unit'] ?? null), 'unit_mismatch', 409);
        return ['order_ref'=>$row['work_order'],'part_ref'=>$row['id']]
            + self::quantity($c, $request['quantity'] ?? null, $row['unit_of_measure']);
    }

    private static function shortage(PDO $db, PDO $to, array $c): array
    {
        // One warehouse is one explicitly attested site. Sum active bins once.
        // An internal transfer only moves stock between those bins.
        PolicyFailure::check(($c['single_site'] ?? null) === true, 'site_scope_required', 409);
        $row = self::one($db, "SELECT s.id,s.uom,s.version,sum(b.on_hand_qty) stock,
                sum(b.min_qty) minimum,sum(b.target_qty) target
            FROM skus s JOIN balances b ON b.sku_id=s.id JOIN bins n ON n.id=b.bin_id
            WHERE s.id=? AND s.status='active' AND n.status='active' AND s.is_demo=0 AND b.is_demo=0 AND n.is_demo=0
            GROUP BY s.id HAVING min(b.on_hand_qty)>=0 AND min(b.min_qty)>=0 AND min(b.target_qty-b.min_qty)>=0",
            [$c['record']], $c['version']);
        $item = self::one($to, "SELECT version,base_unit FROM items WHERE id=? AND status='active' AND is_demo=0 AND is_internal=0",
            [$c['target']], $c['target_version']);
        PolicyFailure::check($row['uom'] === $item['base_unit'] && $item['base_unit'] === $c['unit'], 'unit_mismatch', 409);
        $supply = self::one($to, "SELECT
            coalesce(sum(CASE WHEN o.status IN ('issued','acknowledged') THEN l.effective_units ELSE 0 END),0) incoming,
            count(CASE WHEN b.status='draft' OR o.id IS NULL OR l.is_locked<>1 OR l.is_demo<>0 OR o.is_demo<>0
                OR b.is_demo<>0 OR b.is_internal<>0 OR l.pack_size_snapshot<=0 OR l.packs_ordered<=0
                OR l.packs_ordered*l.pack_size_snapshot<>l.effective_units THEN 1 END) uncertain
            FROM lines l JOIN baskets b ON b.id=l.basket_id LEFT JOIN supplier_orders o ON o.order_code=l.supplier_order_code
                AND o.basket_id=l.basket_id AND o.supplier_id=l.supplier_id
            WHERE l.item_id=? AND b.status<>'cancelled'", [$c['target']]);
        PolicyFailure::check($supply['uncertain'] === 0, 'unresolved_supply', 409);
        PolicyFailure::check(is_int($supply['incoming']) && $supply['incoming'] >= 0 && $row['stock'] < $row['minimum']
            && $row['target'] > $row['stock'] + $supply['incoming'], 'covered', 409);
        $remaining = $row['target'] - $row['stock'] - $supply['incoming'];
        return ['product_ref'=>$row['id'],'shortage_qty'=>(string)$remaining,'unit'=>$row['uom']];
    }

    private static function wholesale(PDO $db, PDO $to, array $c): array
    {
        $row = self::one($db, "SELECT o.version,o.id,l.product_id,l.allocated_cartons,l.pack_unit_snapshot
            FROM orders o JOIN lines l ON l.order_id=o.id
            WHERE o.id=? AND l.id=? AND o.status='confirmed' AND o.prices_frozen=1 AND o.confirmed_at<>''
            AND o.is_demo=0 AND l.is_demo=0 AND l.allocated_cartons>0 AND l.backorder_cartons>=0
            AND l.allocated_cartons+l.backorder_cartons=l.qty_cartons AND l.units_per_carton_snapshot>0
            AND l.qty_units=l.qty_cartons*l.units_per_carton_snapshot", [$c['record'],$c['line'] ?? null], $c['version']);
        PolicyFailure::check($row['pack_unit_snapshot'] === self::warehouseUnit($to, $c), 'unit_mismatch', 409);
        return ['order_ref'=>$row['id'],'product_ref'=>$row['product_id']]
            + self::quantity($c, $row['allocated_cartons'], $row['pack_unit_snapshot']);
    }

    private static function hold(PDO $db, PDO $to, array $c): array
    {
        $row = self::one($db, "SELECT h.version,h.gauge_id,h.status,h.placed_at FROM holds h JOIN gauges g ON g.id=h.gauge_id
            WHERE h.id=? AND g.active_hold_id=h.id AND g.status='on_hold' AND h.status='active'
            AND h.is_demo=0 AND g.is_demo=0", [$c['record']], $c['version']);
        self::one($to, "SELECT version FROM operations WHERE id=? AND is_demo=0 AND status='active'",
            [$c['target']], $c['target_version']);
        return ['gauge_ref'=>$row['gauge_id'],'hold_status'=>$row['status'],'effective_at'=>$row['placed_at']];
    }

    private static function offer(PDO $db, PDO $to, array $c): array
    {
        $row = self::one($db, "SELECT o.id,o.version,o.pack_size,o.pack_price_cents,i.base_unit,s.currency
            FROM offers o JOIN items i ON i.id=o.item_id JOIN packs p ON p.id=o.pack_id JOIN suppliers v ON v.id=o.supplier_id
            JOIN settings s ON s.id=1
            WHERE o.id=? AND o.status='active' AND i.status='active' AND v.status='active' AND p.status='active'
            AND o.is_internal=0 AND i.is_internal=0 AND p.is_internal=0 AND v.is_internal=0
            AND o.is_demo=0 AND i.is_demo=0 AND p.is_demo=0 AND v.is_demo=0
            AND p.base_unit=i.base_unit AND p.unit_count=o.pack_size AND o.pack_size>0 AND o.pack_price_cents>=0
            AND (o.valid_until='' OR o.valid_until>=?)", [$c['record'],self::date($c)], $c['version']);
        $component = self::one($to, "SELECT p.version,p.unit,s.currency FROM components p JOIN settings s ON s.id='1'
            WHERE p.id=? AND p.status='active' AND p.is_demo=0", [$c['target']], $c['target_version']);
        PolicyFailure::check($row['base_unit'] === $component['unit'] && $row['base_unit'] === ($c['unit'] ?? null),
            'unit_mismatch', 409);
        PolicyFailure::check($row['currency'] === $component['currency'] && $row['currency'] === ($c['currency'] ?? null),
            'currency_mismatch', 409);
        // A pack price is not a rounded unit rate. Keep the ratio intact.
        return ['offer_ref'=>$row['id'],'pack_qty'=>(string)$row['pack_size'],'unit'=>$row['base_unit'],
            'price_minor'=>$row['pack_price_cents'],'currency'=>$row['currency']];
    }

    /** FL-001 bills a customer. That bill alone is not evidence of a cost incurred by this business. */
    private static function hireCost(PDO $db, PDO $to, array $c): array
    {
        $approval = $c['approved_internal_cost'] ?? null;
        PolicyFailure::check(is_array($approval) && ($approval['active'] ?? null) === true
            && ($approval['source_install'] ?? null) === $c['source_install']
            && ($approval['destination_install'] ?? null) === $c['destination_install']
            && ($approval['charge'] ?? null) === $c['record'] && ($approval['job'] ?? null) === $c['target'],
            'cost_not_approved', 409);
        $row = self::one($db, "SELECT c.version,c.amount_cents,s.currency FROM charges c
            JOIN bookings b ON b.id=c.booking_id JOIN settings s ON s.id=1
            WHERE c.id=? AND c.charge_type='hire' AND c.status='paid' AND b.status='returned'
            AND c.amount_cents>0 AND c.is_demo=0 AND b.is_demo=0
            AND NOT EXISTS(SELECT 1 FROM charges x WHERE x.booking_id=b.id AND x.charge_type='hire_adjustment'
                AND x.status<>'voided')", [$c['record']], $c['version']);
        $target = self::one($to, "SELECT j.version,s.currency FROM jobs j JOIN settings s ON s.id=1
            WHERE j.id=? AND j.status='active' AND j.is_internal=0 AND j.is_demo=0", [$c['target']], $c['target_version']);
        PolicyFailure::check($row['currency'] === $target['currency'] && $row['currency'] === ($c['currency'] ?? null),
            'currency_mismatch', 409);
        PolicyFailure::check($row['amount_cents'] === ($approval['charge_minor'] ?? null)
            && $row['currency'] === ($approval['currency'] ?? null) && $row['version'] === ($approval['version'] ?? null),
            'cost_not_approved', 409);
        return ['charge_minor'=>$row['amount_cents'],'currency'=>$row['currency']];
    }

    private static function reading(PDO $db, PDO $to, array $c): array
    {
        $row = self::one($db, "SELECT r.version,r.vehicle_id,r.odometer_km,r.recorded_at
            FROM readings r JOIN vehicles v ON v.id=r.vehicle_id
            WHERE r.id=? AND r.status='recorded' AND v.status='active' AND r.odometer_km=v.current_odometer_km
            AND r.odometer_km>=r.previous_odometer_km AND r.delta_km=r.odometer_km-r.previous_odometer_km
            AND r.is_demo=0 AND r.is_internal=0 AND v.is_demo=0 AND v.is_internal=0
            AND NOT EXISTS(SELECT 1 FROM readings n WHERE n.vehicle_id=r.vehicle_id AND n.id<>r.id
                AND n.status='recorded' AND n.recorded_at>=r.recorded_at)", [$c['record']], $c['version']);
        $machine = self::one($to, "SELECT version,meter_unit,current_meter_x10,last_reading_date FROM machines
            WHERE id=? AND status IN ('active','in_maintenance') AND is_demo=0", [$c['target']], $c['target_version']);
        PolicyFailure::check($machine['meter_unit'] === 'km' && $c['unit'] === 'km', 'unit_mismatch', 409);
        $date = substr(self::instant($row['recorded_at'], $c)['value'], 0, 10);
        PolicyFailure::check(is_int($row['odometer_km']) && is_int($row['odometer_km'] * 10)
            && $row['odometer_km'] * 10 > $machine['current_meter_x10'] && $date >= $machine['last_reading_date'],
            'meter_review_required', 409);
        return ['vehicle_ref'=>$row['vehicle_id'],'reading_qty'=>(string)$row['odometer_km'],
            'unit'=>'km','recorded_at'=>$row['recorded_at']];
    }

    /** Require an approved multi-job cost snapshot. Never export constituent jobs, revenue, people or free text. */
    private static function benchmark(PDO $db, PDO $to, array $c): array
    {
        $approval = $c['approved_aggregate'] ?? null;
        PolicyFailure::check(is_array($approval) && ($approval['active'] ?? null) === true
            && ($approval['source_install'] ?? null) === $c['source_install']
            && ($approval['destination_install'] ?? null) === $c['destination_install']
            && ($approval['period'] ?? null) === $c['record'] && is_array($c['service_codes'] ?? null)
            && is_string($approval['service_code'] ?? null) && in_array($approval['service_code'], $c['service_codes'], true)
            && is_int($approval['minimum_jobs'] ?? null) && $approval['minimum_jobs'] >= 2
            && ($approval['currency'] ?? null) === ($c['currency'] ?? null), 'aggregate_not_approved', 409);
        PolicyFailure::check(($approval['version'] ?? null) === $c['version'], 'stale_record', 409);
        $start = self::date(['as_of'=>$approval['start'] ?? null]);
        $until = self::date(['as_of'=>$approval['until'] ?? null]);
        PolicyFailure::check($start < $until && $until <= self::date($c), 'unfinished_period', 409);
        $agg = self::one($db, "SELECT count(*) records,count(DISTINCT j.id) jobs,
                sum(r.snapshot_actual_cost_cents) total,min(r.snapshot_actual_cost_cents) lowest
            FROM reviews r JOIN jobs j ON j.id=r.job_id
            WHERE j.status='completed' AND j.profit_benchmark_tag=? AND r.status='finalised'
            AND r.review_date>=? AND r.review_date<? AND j.is_demo=0 AND r.is_demo=0 AND j.is_internal=0 AND r.is_internal=0",
            [$approval['service_code'],$start,$until]);
        PolicyFailure::check($agg['records'] === $agg['jobs'] && $agg['jobs'] >= $approval['minimum_jobs']
            && $agg['jobs'] === ($approval['jobs'] ?? null) && $agg['total'] === ($approval['total_minor'] ?? null)
            && is_int($agg['total']) && $agg['lowest'] >= 0, 'aggregate_changed', 409);
        PolicyFailure::check($agg['total'] % $agg['jobs'] === 0, 'rounding_review_required', 409);
        $source = self::one($db, "SELECT currency FROM settings WHERE id=1", []);
        $option = self::one($to, "SELECT o.version,s.currency FROM options o JOIN quotes q ON q.id=o.quote_id
            JOIN versions v ON v.id=o.version_id AND v.quote_id=q.id JOIN settings s ON s.id=1
            WHERE o.id=? AND o.status='active' AND o.unit='job' AND v.status='draft' AND q.status='draft'
            AND q.active_version_id=v.id AND coalesce(q.accepted_version_id,'')=''
            AND o.is_demo=0 AND v.is_demo=0 AND q.is_demo=0 AND o.is_internal=0 AND v.is_internal=0 AND q.is_internal=0",
            [$c['target']], $c['target_version']);
        PolicyFailure::check($option['currency'] === $source['currency'] && $source['currency'] === ($c['currency'] ?? null),
            'currency_mismatch', 409);
        return ['service_code'=>$approval['service_code'],'period_ref'=>$approval['period'],
            'unit_cost_minor'=>intdiv($agg['total'],$agg['jobs']),'currency'=>$source['currency']];
    }

    private static function shutdown(PDO $db, PDO $to, array $c): array
    {
        $row = self::one($db, "SELECT o.id,o.version,o.machine_id,o.due_date,o.order_ref,m.asset_code
            FROM orders o JOIN machines m ON m.id=o.machine_id WHERE o.id=? AND o.status IN ('open','awaiting_parts')
            AND o.is_demo=0 AND m.is_demo=0 AND m.status<>'archived'", [$c['record']], $c['version']);
        self::one($to, "SELECT j.version FROM jobs j JOIN shutdowns s ON s.id=j.shutdown_id
            WHERE j.id=? AND j.status IN ('planned','kitting') AND s.status IN ('planning','kitting')
            AND j.work_order_ref=? COLLATE BINARY AND j.equipment_tag=? COLLATE BINARY
            AND s.start_date<=? AND s.end_date>=? AND s.is_demo=0 AND j.is_demo=0",
            [$c['target'],$row['order_ref'],$row['asset_code'],$row['due_date'],$row['due_date']], $c['target_version']);
        return ['order_ref'=>$row['id'],'machine_ref'=>$row['machine_id'],'due_date'=>$row['due_date']];
    }

    private static function completedPick(PDO $db, PDO $to, array $c): array
    {
        // A parcel count cannot be derived from picked item quantities.
        PolicyFailure::check(($c['completed_pick_is_ready'] ?? null) === true, 'dispatch_review_required', 409);
        $row = self::one($db, "SELECT p.version,p.order_id,p.created_at FROM picks p JOIN orders o ON o.id=p.order_id
            WHERE p.id=? AND p.status='recorded' AND p.is_short=0 AND o.status='picked' AND p.is_demo=0 AND o.is_demo=0
            AND EXISTS(SELECT 1 FROM lines l WHERE l.id=p.line_id AND l.order_id=o.id AND l.sku_id=p.sku_id)
            AND NOT EXISTS(SELECT 1 FROM picks x WHERE x.order_id=o.id AND x.id<>p.id AND x.status='recorded'
                AND x.created_at>=p.created_at)
            AND NOT EXISTS(SELECT 1 FROM lines l WHERE l.order_id=o.id AND
                (l.is_demo<>0 OR l.status<>'picked' OR l.ordered_qty<>l.picked_qty OR l.outstanding_qty<>0
                OR l.ordered_qty<>coalesce((SELECT sum(x.qty_taken) FROM picks x WHERE x.line_id=l.id AND x.order_id=o.id
                    AND x.sku_id=l.sku_id AND x.status='recorded' AND x.is_demo=0),0)))", [$c['record']], $c['version']);
        self::one($to, "SELECT version FROM consignments WHERE id=? AND status IN ('booked','assigned') AND is_demo=0",
            [$c['target']], $c['target_version']);
        return ['order_ref'=>$row['order_id'],'ready_at'=>$row['created_at']];
    }
}
