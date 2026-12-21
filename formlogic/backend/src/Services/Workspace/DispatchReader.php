<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/** Read-only, pinned adapters. The host supplies fresh grants and scoped references on every read. */
final class DispatchReader extends ReviewedReader
{
    /** Only source keys may cross the link. The courier's appointment stays local. */
    public function read(string $id, string $operation, array $c, array $selected): array
    {
        $route = $this->verifyContext($id, $operation, $c, $selected);
        if ($id === 'C060') {
            // Neither trailer registration nor driver name identifies a carrier.
            // Dispatch time is not ETA. Pallet count is outside the v1 handoff policy.
            throw new PolicyFailure('dock_plan_required', 409);
        }
        $local = [];
        if ($id === 'C303') {
            PolicyFailure::check(($c['mapped_record'] ?? null) === $c['record']
                && ($c['mapped_version'] ?? null) === $c['version']
                && isset($c['local']['delivery_at']), 'missing_mapping', 409);
            $local['delivery_at'] = $c['local']['delivery_at'];
        }
        $facts = $this->snapshot($c['source_install'], static fn(PDO $db) => match ($id) {
            'C002' => self::repair($db, $c),
            'C058' => self::exception($db, $c),
            'C061' => self::pallet($db, $c),
            'C062' => self::arrival($db, $c),
            'C303' => self::issued($db, $c),
            default => throw new PolicyFailure('unknown_contract', 422),
        });
        $bindings = [];
        foreach ($selected as $key) {
            $bindings[$key] = match ($key) {
                'asset_ref' => ['class'=>$id === 'C002' ? 'asset' : 'consignment'],
                'booking_ref' => ['class'=>'consignment'],
                'attempt_ref','pallet_ref','consignment_ref' => ['class'=>'document'],
                'fault_code' => ['class'=>'status','values'=>['damaged']],
                'exception_code' => ['class'=>'status','values'=>['damaged_in_transit']],
                'gate_status' => ['class'=>'route','values'=>['arrived']],
                'occurred_at','inspected_at' => ['class'=>'instant'],
                'delivery_at' => ['origin'=>'local','class'=>'instant'],
                'quantity' => ['class'=>'quantity','scale'=>0,'unit'=>'pallet'],
                'unit' => ['class'=>'unit','values'=>['pallet']],
                default => throw new PolicyFailure('unknown_contract', 422),
            } + ['origin'=>'source'];
        }
        $contract = FieldContract::fromDesign($route, RouteCatalogue::types(), $bindings, $selected);
        return RoutePolicy::project($contract, $operation, $c, $selected, $facts, $local)['source'];
    }

    private static function ref(array $c, string $key, string $subject): string
    {
        if (($c['hostBindings']??null) instanceof RequestBindings && in_array($c['route'],['C002','C303','C058','C061'],true)) {
            $c=$c['hostBindings']->bind($c,[$key=>$subject]);
            $c['alias_bindings'][$key]['subject']=$subject;
        }
        $m = $c['alias_bindings'][$key] ?? [];
        foreach (['source_install','destination_install','source_site','source_business','purpose'] as $scope) {
            PolicyFailure::check(isset($c[$scope]) && ($m[$scope] ?? null) === $c[$scope], 'missing_mapping', 409);
        }
        PolicyFailure::check(($m['active'] ?? false) === true && is_int($m['expires_at'] ?? null)
            && $m['expires_at'] > time() && ($m['subject'] ?? null) === $subject
            && preg_match('/^[a-zA-Z0-9_-]{22,128}$/D', $m['value'] ?? '') === 1, 'missing_mapping', 409);
        return $m['value'];
    }

    private static function repair(PDO $db, array $c): array
    {
        $r = self::one($db, "SELECT i.asset_unit_id, i.inspected_at FROM inspections i
            JOIN asset_units u ON u.id=i.asset_unit_id AND u.asset_id=i.asset_id
            WHERE i.id=? AND u.version=? AND u.status='maintenance' AND u.condition_grade='needs_repair'
            AND i.placed_in_maintenance=1 AND i.return_condition='damaged' AND i.qty_returned=1
            AND i.is_demo=0 AND u.is_demo=0 AND NOT EXISTS
            (SELECT 1 FROM inspections newer WHERE newer.asset_unit_id=u.id AND newer.id>i.id)",
            [$c['record'], $c['version']]);
        PolicyFailure::check($c['unit'] === 'each', 'unit_mismatch', 409);
        return ['asset_ref'=>self::ref($c,'asset_ref','unit:'.$r['asset_unit_id']),
            'fault_code'=>'damaged','inspected_at'=>['value'=>$r['inspected_at'],'zone'=>'UTC']];
    }

    private static function exception(PDO $db, array $c): array
    {
        $r = self::one($db, "SELECT a.id, a.consignment_id, a.attempted_at FROM attempts a
            JOIN consignments b ON b.id=a.consignment_id WHERE a.id=? AND b.version=?
            AND a.outcome='failed' AND a.outcome_reason='Damaged in Transit'
            AND b.status IN ('failed_attempt','partially_delivered')
            AND a.is_demo=0 AND b.is_demo=0 AND NOT EXISTS
            (SELECT 1 FROM attempts later WHERE later.consignment_id=b.id AND later.id>a.id)",
            [$c['record'], $c['version']]);
        return ['consignment_ref'=>self::ref($c,'consignment_ref','parcel:'.$r['consignment_id']),
            'attempt_ref'=>self::ref($c,'attempt_ref','attempt:'.$r['id']),
            'exception_code'=>'damaged_in_transit','occurred_at'=>['value'=>$r['attempted_at'],'zone'=>'UTC']];
    }

    private static function pallet(PDO $db, array $c): array
    {
        $r = self::one($db, "SELECT p.id, p.consignment_id FROM pallets p
            JOIN allocations a ON a.pallet_id=p.id AND a.consignment_id=p.consignment_id
            JOIN manifests m ON a.departure_id=m.departure_id
            JOIN departures d ON d.id=m.departure_id AND d.is_demo=0 AND d.status='dispatched'
            JOIN consignments b ON b.id=p.consignment_id AND b.is_demo=0 AND b.status IN ('in_transit','split_in_transit')
            WHERE p.id=? AND p.version=? AND p.status='dispatched' AND a.status='dispatched'
            AND p.pallet_type IN ('CHEP','LOSCAM','Plain') AND a.is_demo=0 AND p.is_demo=0 AND m.is_demo=0 AND m.dispatched_at<>''",
            [$c['record'], $c['version']]);
        // Cardinality of one unique physical pallet, never its weight or occupied positions.
        return ['pallet_ref'=>self::ref($c,'pallet_ref','pallet:'.$r['id']),
            'consignment_ref'=>self::ref($c,'consignment_ref','freight:'.$r['consignment_id']),
            'quantity'=>'1','unit'=>'pallet'];
    }

    public static function gateTime(array $record,string $zone): array
    {
        $arrival=self::clock($record['booking_date'],$record['event_time'],['zone'=>$zone]);
        PolicyFailure::check($arrival->getTimestamp()<=time(),'invalid_instant',409);
        return self::instant($arrival);
    }

    private static function arrival(PDO $db, array $c): array
    {
        $r = self::one($db, "SELECT b.id, b.booking_date, g.event_time FROM gate_events g
            JOIN bookings b ON b.id=g.booking_id AND b.arrived_at=g.event_time
            WHERE g.id=? AND b.version=? AND b.status='arrived' AND g.event_type='arrived'
            AND b.is_demo=0 AND g.is_demo=0", [$c['record'], $c['version']]);
        return ['booking_ref'=>self::ref($c,'booking_ref','gate:'.$r['id']),'gate_status'=>'arrived',
            'occurred_at'=>self::instant(self::clock($r['booking_date'], $r['event_time'], $c))];
    }

    private static function issued(PDO $db, array $c): array
    {
        $r = self::one($db, "SELECT b.id, l.id AS line_id FROM bookings b
            JOIN booking_lines l ON l.booking_id=b.id WHERE l.id=? AND b.version=? AND l.version=?
            AND b.status='active' AND l.status='out' AND l.qty_hired>0 AND l.qty_returned=0
            AND b.is_demo=0 AND l.is_demo=0", [$c['record'], $c['version'], $c['line_version'] ?? null]);
        return ['booking_ref'=>self::ref($c,'booking_ref','hire:'.$r['id']),
            'asset_ref'=>self::ref($c,'asset_ref','piece:'.$r['line_id'])];
    }
}
