<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use DateTimeImmutable;
use DateTimeZone;
use FormLogic\Services\NativeAppService;
use PDO;

/**
 * C004 and C005 are opt-in candidates. Only a trusted host may supply context,
 * approved mapping IDs and the stored acceptance digest. No inbound row payload.
 */
final class HireAdapter
{
    public function __construct(private NativeAppService $native) {}

    public static function contract(string $id): array
    {
        $fields = match ($id) {
            'C004' => [
                'kit_ref'=>['class'=>'asset','origin'=>'source'],
                'component_ref'=>['class'=>'item','origin'=>'source'],
                'quantity'=>['class'=>'quantity','origin'=>'source','unit'=>'each','scale'=>0],
                'start_at'=>['class'=>'window','origin'=>'source'],
                'end_at'=>['class'=>'window','origin'=>'source'],
                'unit'=>['class'=>'unit','origin'=>'source','values'=>['each']],
            ],
            // The handoff policy excludes piece_count. Stop and time stay in FL-033.
            'C005' => [
                'load_ref'=>['class'=>'consignment','origin'=>'source'],
                'stop_ref'=>['class'=>'route','origin'=>'local'],
                'window_at'=>['class'=>'instant','origin'=>'local'],
            ],
            default => throw new PolicyFailure('unknown_contract', 422),
        };
        $entry = RouteCatalogue::entry($id);
        PolicyFailure::check($entry['source'] === 'FL-002' && $entry['mode'] === 'Propose'
            && $entry['destination'] === ($id === 'C004' ? 'FL-001' : 'FL-033')
            && $entry['policies'] === ($id === 'C004' ? ['standard'] : ['handoff']), 'incompatible_package', 409);
        return FieldContract::fromDesign($entry, RouteCatalogue::types(), $fields, array_keys($fields));
    }

    /** Read only. Present source and local values to their respective authorised operators. */
    public function project(string $id, string $operation, array $context, array $mapping): array
    {
        PolicyFailure::check(in_array($operation, ['propose','review','accept','export'], true));
        return $this->run($id, $operation, $context, $mapping, null);
    }

    /** A destination reviewer must have accepted exactly this host preview. */
    public function apply(array $context, array $mapping, string $approvedDigest): string
    {
        return $this->run('C004', 'apply', $context, $mapping, $approvedDigest)['booking_id'];
    }

    private function run(string $id, string $op, array $ctx, array $map, ?string $accepted): array
    {
        $route = self::contract($id);
        $fields = $ctx['selected_fields'] ?? null;
        PolicyFailure::check(($ctx['route'] ?? null) === $id && is_array($fields)
            && is_int($ctx['mapping_revision'] ?? null) && $ctx['mapping_revision'] > 0
            && !NativeAppService::hasSandboxRootOverrides());
        RoutePolicy::authorizeRead($route, $op, $ctx, $fields);
        PolicyFailure::check(!array_diff($route['required'], $fields), 'fields_required', 422);
        $required = $id === 'C004' ? ['reservation','component','kit','asset'] : ['load','stop','consignment'];
        PolicyFailure::check(count($map) === count($required) + 1 && is_string($map['zone'] ?? null)
            && in_array($map['zone'], DateTimeZone::listIdentifiers(), true), 'missing_mapping', 409);
        foreach ($required as $field) {
            PolicyFailure::check(is_string($map[$field] ?? null) && preg_match('/^[1-9][0-9]{0,17}$/D', $map[$field]) === 1,
                'missing_mapping', 409);
        }
        $a = $ctx['source_install'];
        $b = $ctx['destination_install'];
        $source = $this->identity($a, $route['source']);
        $target = $this->identity($b, $route['destination']);
        PolicyFailure::check($source['key'] === ($ctx['source_project'] ?? null)
            && $target['key'] === ($ctx['destination_project'] ?? null), 'stale_record', 409);
        $result = $this->native->withDatabase($a, function (PDO $db) use (
            $source, $target, $a, $b, $ctx, $map, $route, $fields, $op, $accepted
        ) {
            if ($accepted === null) {
                $db->exec('PRAGMA query_only=ON');
            }
            // Reserve the source writer during the final destination operation.
            // Neither the source row nor its app's transaction history is changed.
            $db->exec($accepted === null ? 'BEGIN' : 'BEGIN IMMEDIATE');
            try {
                PolicyFailure::check((int)$db->query('PRAGMA user_version')->fetchColumn() === $source['schema'],
                    'incompatible_package', 409);
                $data = $this->native->withDatabase($b, static function (PDO $other) use ($route, $db, $ctx, $map, $target) {
                    $other->exec('PRAGMA query_only=ON');
                    PolicyFailure::check((int)$other->query('PRAGMA user_version')->fetchColumn() === $target['schema'],
                        'incompatible_package', 409);
                    $other->beginTransaction();
                    try {
                        return $route['id'] === 'C004'
                            ? self::kit($db, $other, $ctx, $map)
                            : self::load($db, $other, $ctx, $map);
                    } finally {
                        $other->rollBack();
                    }
                }, requirePrimary: true);
                $projection = RoutePolicy::project($route, $op, $ctx, $fields, $data['source'], $data['local']);
                $digest = hash('sha256', json_encode([
                    $route, $fields, $ctx['source_business'], $ctx['source_site'], $ctx['mapping_revision'],
                    $a, $source, $b, $target, $map, $data['revisions'], $projection,
                ], JSON_THROW_ON_ERROR));
                if ($accepted === null) {
                    return $projection + ['digest'=>$digest, 'review_only'=>$route['id'] === 'C005']
                        + ($data['evidence'] ?? []);
                }
                PolicyFailure::check(hash_equals($digest, $accepted), 'stale_preview', 409);
                return $this->reserve($b, $target['generation'], $data['command']);
            } finally {
                $db->exec('ROLLBACK');
            }
        }, requirePrimary: true);
        return $result;
    }

    private function identity(string $app, string $code): array
    {
        PolicyFailure::check($this->native->databaseAppId($app) === $app && $this->native->hasManagedDatabase($app),
            'independent_primary_required', 409);
        $pins = json_decode((string)file_get_contents(dirname(__DIR__, 3).'/resources/workspace/hire.v1.json'),
            true, 16, JSON_THROW_ON_ERROR)['apps'][$code];
        $manifest = $this->native->installedManifest($app);
        $project = $this->native->project($app);
        $backend = array_filter($project['files'] ?? [], static fn ($n) => str_starts_with($n, 'backend/'), ARRAY_FILTER_USE_KEY);
        ksort($backend);
        PolicyFailure::check(($manifest['id'] ?? null) === $pins['slug'] && $manifest['version'] === $pins['version']
            && ($manifest['databases'][0]['schemaVersion'] ?? null) === $pins['schema_version']
            && ($manifest['backend']['entry'] ?? null) === 'backend/index.php'
            && $pins['backend_sha256'] === hash('sha256', json_encode($backend, JSON_THROW_ON_ERROR)),
            'incompatible_package', 409);
        $key = $this->native->projectKey($app);
        PolicyFailure::check($key !== null, 'missing_project', 409);
        return ['key'=>$key, 'generation'=>(int)$project['version'], 'schema'=>$pins['schema_version']];
    }

    private static function one(PDO $db, string $sql, array $params): array
    {
        $statement = $db->prepare($sql);
        $statement->execute($params);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        PolicyFailure::check(is_array($row), 'not_actionable', 409);
        PolicyFailure::check(!$statement->fetch(), 'mapping_ambiguous', 409);
        return $row;
    }

    private static function midnight(string $date, DateTimeZone $zone): DateTimeImmutable
    {
        $value = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $zone);
        PolicyFailure::check($value && $value->format('Y-m-d H:i:s') === $date.' 00:00:00', 'invalid_date', 409);
        return $value;
    }

    private static function kit(PDO $from, PDO $to, array $ctx, array $map): array
    {
        // FL-002 rolls multiple kit contributions into one component line.
        // Only a single unambiguous confirmed kit contribution is transferable.
        $r = self::one($from, "SELECT r.version AS rev, r.delivery_date, r.hold_end_date,
            rc.qty_required, rk.kit_id, c.quantity_unit, c.version AS component_rev, k.version AS kit_rev
            FROM reservations r JOIN reservation_components rc ON rc.reservation_id=r.id
            JOIN components c ON c.id=rc.component_id JOIN reservation_kits rk ON rk.reservation_id=r.id
            JOIN kits k ON k.id=rk.kit_id JOIN kit_items ki ON ki.kit_id=k.id AND ki.component_id=c.id
            WHERE r.id=? AND c.id=? AND r.status='confirmed' AND c.status='active' AND k.status='active'
            AND rc.source_type='kit' AND rc.qty_returned=0 AND rc.qty_damaged_or_missing=0
            AND rc.qty_required=rk.qty*ki.qty_required AND r.is_demo=0 AND c.is_demo=0
            AND rc.is_demo=0 AND rk.is_demo=0 AND k.is_demo=0 AND ki.is_demo=0
            AND EXISTS (SELECT 1 FROM settings WHERE id=1 AND setup_completed=1)",
            [$map['reservation'], $map['component']]);
        PolicyFailure::check((string)$r['kit_id'] === $map['kit'] && $r['quantity_unit'] === 'each'
            && is_int($r['qty_required']) && $r['qty_required'] > 0 && $r['qty_required'] <= 1000000,
            'mapping_changed', 409);
        $a = self::one($to, "SELECT a.version AS asset, s.version AS settings FROM assets a JOIN settings s ON s.id=1
            WHERE a.id=? AND a.tracking_mode='bulk' AND a.status='active' AND a.is_demo=0 AND a.quantity_unit='each'
            AND a.daily_rate_cents=0 AND a.deposit_cents=0 AND s.setup_completed=1 AND trim(s.depot_name)<>''", [$map['asset']]);
        $zone = new DateTimeZone($map['zone']);
        $start = self::midnight($r['delivery_date'], $zone);
        $end = self::midnight($r['hold_end_date'], $zone)->modify('+1 day');
        PolicyFailure::check($start < $end && $end->format('H:i:s') === '00:00:00', 'invalid_date', 409);
        // Both native calendars use inclusive local dates. The wire window is half-open.
        $source = ['kit_ref'=>$map['kit'], 'component_ref'=>$map['component'],
            'quantity'=>(string)$r['qty_required'], 'unit'=>'each',
            'start_at'=>['value'=>$start->format(DATE_ATOM), 'zone'=>$map['zone']],
            'end_at'=>['value'=>$end->format(DATE_ATOM), 'zone'=>$map['zone']]];
        // Exclude mapping, event and reviewer so a reconnect cannot duplicate a reservation.
        $effect = hash('sha256', json_encode(['C004', $ctx['source_install'], $map['reservation'], $map['component']], JSON_THROW_ON_ERROR));
        $command = ['effect'=>$effect, 'asset_id'=>$map['asset'], 'asset_version'=>$a['asset'],
            'settings_version'=>$a['settings'], 'qty'=>$r['qty_required'], 'start_date'=>$r['delivery_date'],
            'end_date'=>$r['hold_end_date']];
        $evidence=[];
        if ($ctx['host_receipt']??false) {
            $hash=hash('sha256',json_encode($command,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
            $evidence=['commandHash'=>$hash,'receipt'=>self::receipt($to,$command,$hash)];
        }
        return ['source'=>$source, 'local'=>[], 'revisions'=>[$r, $a], 'command'=>$command,'evidence'=>$evidence];
    }

    /** A manual booking or mismatched native receipt can never be treated as a successful delivery. */
    private static function receipt(PDO $db,array $command,string $hash): ?string
    {
        $ref='C004-'.$command['effect'];
        $q=$db->prepare("SELECT request_hash,status_code,response_json FROM idempotency_keys
            WHERE idempotency_key=? AND actor_user_id='workspace-kit' AND path='/api/workspace/kit-reservations' AND method='POST'");
        $q->execute([$command['effect']]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        $count=self::one($db,'SELECT count(*) n FROM bookings WHERE customer_ref=?',[$ref])['n'];
        if (!$row) {
            PolicyFailure::check($count===0,'orphan_receipt',409);
            return null;
        }
        $id=json_decode($row['response_json'],true,8)['booking_id']??null;
        PolicyFailure::check($count===1 && is_string($id) && preg_match('/^[1-9][0-9]{0,17}$/D',$id)
            && $row['status_code']===201 && hash_equals($hash,$row['request_hash']),'receipt_conflict',409);
        $line=self::one($db,"SELECT COUNT(*) n FROM bookings b JOIN booking_lines l ON l.booking_id=b.id
            WHERE b.id=? AND b.customer_ref=? AND b.start_date=? AND b.end_date=? AND b.is_demo=0 AND l.is_demo=0
            AND l.asset_id=? AND l.qty_hired=? AND l.quantity_unit='each' AND l.rate_cents=0",
            [$id,$ref,$command['start_date'],$command['end_date'],$command['asset_id'],$command['qty']]);
        PolicyFailure::check($line['n']===1,'receipt_conflict',409);
        return $id;
    }

    private static function load(PDO $from, PDO $to, array $ctx, array $map): array
    {
        $load = self::one($from, "SELECT l.version, l.load_date,l.load_code FROM loads l
            WHERE l.id=? AND l.status='ready' AND l.load_type='delivery' AND l.is_demo=0
            AND EXISTS (SELECT 1 FROM settings WHERE id=1 AND setup_completed=1)
            AND (SELECT COUNT(DISTINCT i.reservation_id) FROM load_items i WHERE i.load_id=l.id)=1
            AND NOT EXISTS (SELECT 1 FROM load_items i LEFT JOIN reservations r ON r.id=i.reservation_id
                WHERE i.load_id=l.id AND (i.is_demo<>0 OR i.qty_required<=0 OR i.qty_packed<>i.qty_required OR i.qty_missing<>0
                    OR r.id IS NULL OR r.is_demo<>0 OR r.delivery_date<>l.load_date OR r.status NOT IN ('confirmed','packed')))", [$map['load']]);
        $stop = self::one($to, "SELECT s.version, s.eta_window, r.version AS run_rev, c.version AS consignment_rev
            FROM stops s JOIN runs r ON r.id=s.run_id JOIN consignments c ON c.id=s.consignment_id
            WHERE s.id=? AND s.status='pending' AND s.stop_type='delivery' AND c.status='assigned'
            AND r.status='planned' AND r.run_date=? AND s.is_demo=0 AND r.is_demo=0 AND c.is_demo=0
            AND c.id=? AND c.external_ref_id=? COLLATE BINARY AND c.external_ref_id<>''
            AND NOT EXISTS (SELECT 1 FROM consignments x WHERE x.id<>c.id AND x.is_demo=0
                AND x.external_ref_id=c.external_ref_id COLLATE BINARY)
            AND NOT EXISTS (SELECT 1 FROM stops x WHERE x.id<>s.id AND x.is_demo=0 AND x.consignment_id=c.id
                AND x.stop_type='delivery' AND x.status='pending')
            AND EXISTS (SELECT 1 FROM settings WHERE setup_completed=1)",
            [$map['stop'], $load['load_date'],$map['consignment'],$load['load_code']]);
        PolicyFailure::check(str_starts_with($stop['eta_window'], $load['load_date'].'T')
            && strlen($stop['eta_window']) <= 32, 'invalid_instant', 409);
        $token = hash('sha256', json_encode(['C005', $ctx['source_business'], $ctx['source_install'],
            $ctx['destination_install'], $map['load'],$map['consignment'],$map['stop']], JSON_THROW_ON_ERROR));
        $origin = ['authority'=>$ctx['destination_install'], 'revision'=>$stop['version']];
        $local = [
            'stop_ref'=>$origin + ['value'=>$map['stop']],
            'window_at'=>$origin + ['value'=>['value'=>$stop['eta_window'], 'zone'=>$map['zone']]],
        ];
        return ['source'=>['load_ref'=>$token], 'local'=>$local, 'revisions'=>[$load, $stop]];
    }

    private function reserve(string $app, int $generation, array $body): array
    {
        $response = $this->native->containerRequest($app, [
            'method'=>'POST', 'path'=>'/api/workspace/kit-reservations', 'query'=>'',
            'headers'=>(object)['content-type'=>'application/json'],
            'bodyBase64'=>base64_encode(json_encode($body, JSON_THROW_ON_ERROR)),
        ], ['formlogic'=>['appId'=>$app, 'userId'=>'workspace-kit', 'roleId'=>'staff']], $generation,
            requirePrimary:true);
        PolicyFailure::check($response['status'] < 500, 'destination_unavailable', 503);
        PolicyFailure::check($response['status'] === 201, 'reservation_conflict', 409);
        $receipt = json_decode((string)base64_decode($response['bodyBase64']), true, 8);
        $id = $receipt['booking_id'] ?? null;
        PolicyFailure::check(is_string($id) && preg_match('/^[1-9][0-9]{0,17}$/D', $id) === 1,
            'ack_pending', 503);
        return ['booking_id'=>$id];
    }
}
