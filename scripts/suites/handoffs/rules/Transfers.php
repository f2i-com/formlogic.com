<?php
declare(strict_types=1);

namespace App\Handoff;

use PDO;

/** Inbound review of one identified horse or one sealed sample. No custody or location writes. */
final class Transfers extends Rule
{
    public static function source(string $route, PDO $db, string $key, array $input): array
    {
        self::ref($key);
        return match ($route) {
            'C145' => self::horse($db, $key, $input),
            'C165' => self::sample($db, $key, $input),
            default => throw new \DomainException(),
        };
    }

    private static function fields(array $input, array $refs, array $others): void
    {
        self::keys($input, [...$refs, ...$others]);
        foreach ($refs as $field) {
            self::ref($input[$field]);
        }
    }

    private static function horse(PDO $db, string $key, array $i): array
    {
        self::fields($i,
            ['transfer_ref','herd_ref','keeper_code','animal_ref','horse_code','origin_ref','paddock_code',
                'origin_stall_ref','destination_ref','stall_code','arrival_ref'],
            ['microchip','move_date','verified_at','identity_verified','arrival_only']);
        $day = self::day($i['move_date']);
        $verified = self::instant($i['verified_at']);
        self::ok($i['identity_verified'] === true && $i['arrival_only'] === true
            && is_string($i['microchip']) && preg_match('/^[0-9]{15}$/D', $i['microchip']) === 1
            && $i['origin_stall_ref'] !== $i['destination_ref'] && $i['paddock_code'] !== $i['stall_code']
            && substr($verified, 0, 10) === $day && $verified <= gmdate('Y-m-d\TH:i:s\Z'));

        // A herd count is never an individual identity. Require the departure of the
        // same single animal previously received into this precise paddock, plus
        // the externally verified transfer record and matching destination chip.
        $row = self::one($db, "SELECT m.id,m.created_at,m.sequence_no,m.movement_date,m.from_paddock_id,
            h.id herd,h.version herd_version,h.arrival_date,x.id first_movement,x.created_at first_created,
            p.id paddock,p.version paddock_version,p.paddock_code,o.id keeper,o.version keeper_version
            FROM movements m JOIN herds h ON h.id=m.herd_id AND h.owner_id=m.owner_id
            JOIN owners o ON o.id=h.owner_id JOIN paddocks p ON p.id=m.from_paddock_id
            JOIN movements x ON x.herd_id=h.id AND x.owner_id=o.id AND x.to_paddock_id=p.id
            WHERE m.id=? AND h.id=? AND m.movement_date=? AND p.id=? AND p.paddock_code=? AND o.owner_code=?
            AND m.movement_type='departure' AND m.sequence_no=2 AND m.head_delta=-1 AND m.head_count_after=0
            AND m.to_paddock_id IS NULL AND x.movement_type='arrival' AND x.from_paddock_id IS NULL AND x.sequence_no=1
            AND x.head_delta=1 AND x.head_count_after=1 AND x.movement_date=h.arrival_date
            AND h.arrival_date<=m.movement_date AND h.departure_date=m.movement_date
            AND h.species='horses' AND h.status='departed' AND h.current_head_count=0 AND h.current_paddock_id IS NULL
            AND o.status='active' AND p.status='active' AND m.is_voided=0 AND x.is_voided=0
            AND m.is_demo=0 AND x.is_demo=0 AND h.is_demo=0 AND o.is_demo=0 AND p.is_demo=0
            AND NOT EXISTS (SELECT 1 FROM movements y WHERE y.herd_id=h.id AND y.id NOT IN (x.id,m.id))",
            [$key,$i['herd_ref'],$day,$i['origin_ref'],$i['paddock_code'],$i['keeper_code']]);
        return [
            'facts'=>['animal_ref'=>$i['animal_ref'], 'origin_ref'=>$row['from_paddock_id'],
                'destination_ref'=>$i['destination_ref'], 'move_date'=>$day],
            'match'=>['arrival'=>$i['arrival_ref'],'horse'=>$i['horse_code'],'keeper'=>$i['keeper_code'],
                'from'=>$i['origin_stall_ref'],'origin'=>$i['paddock_code'],'destination'=>$i['stall_code'],
                'chip'=>hash('sha256', $i['microchip'])],
            'snapshot'=>[$row], 'claim'=>$key,
        ];
    }

    private static function sample(PDO $db, string $key, array $i): array
    {
        self::fields($i, ['dispatch_code','manifest_ref','sample_ref','sample_code','container_ref',
            'container_code','seal_code','seal_record_ref','trip_ref','transfer_ref'],
            ['matrix','sealed_at','observed_at','time_basis','original_seal','manifest_verified']);
        $sealed = self::instant($i['sealed_at']);
        $observed = self::instant($i['observed_at']);
        self::ok($i['manifest_verified'] === true && $i['original_seal'] === true && $i['time_basis'] === 'UTC'
            && in_array($i['matrix'], ['soil','sediment'], true) && $observed > $sealed
            && $observed <= gmdate('Y-m-d\TH:i:s\Z') && substr($observed, 0, 10) === substr($sealed, 0, 10));

        // A core designation alone is insufficient. Require a single logged,
        // unambiguous soil or sediment interval covering the entire sample.
        $r = self::one($db, "SELECT d.id,d.version,d.dispatch_date,d.courier,d.lab_name,d.consignment_note,d.updated_at,
            s.id sample_id,s.version sample_version,s.sample_code,s.from_mm,s.to_mm,
            h.id hole,h.version hole_version,x.id interval_id,x.version interval_version,x.lithology
            FROM dispatches d JOIN samples s ON s.dispatch_id=d.id JOIN holes h ON h.id=s.hole_id
            JOIN intervals x ON x.hole_id=h.id AND x.from_mm<=s.from_mm AND x.to_mm>=s.to_mm
            WHERE d.id=? AND d.dispatch_code=? AND d.consignment_note=? AND s.id=? AND s.sample_code=?
            AND d.dispatch_date=? AND d.status='dispatched' AND d.received_date='' AND d.courier<>'' AND d.lab_name<>''
            AND s.status='dispatched' AND s.sample_type='whole_core' AND s.requested_date<=d.dispatch_date
            AND h.status IN ('active','completed') AND x.status='active' AND lower(trim(x.lithology))=?
            AND d.is_demo=0 AND s.is_demo=0 AND h.is_demo=0 AND x.is_demo=0
            AND NOT EXISTS (SELECT 1 FROM intervals y WHERE y.hole_id=h.id AND y.id<>x.id AND y.status='active'
                AND y.from_mm<s.to_mm AND y.to_mm>s.from_mm)
            AND NOT EXISTS (SELECT 1 FROM samples y WHERE y.dispatch_id=d.id AND y.id<>s.id)
            AND NOT EXISTS (SELECT 1 FROM dispatches z WHERE z.consignment_note=d.consignment_note AND z.id<>d.id)",
            [$key,$i['dispatch_code'],$i['manifest_ref'],$i['sample_ref'],$i['sample_code'],substr($sealed,0,10),$i['matrix']]);
        self::ok(self::instant($r['updated_at']) >= $sealed);
        return [
            'facts'=>['dispatch_ref'=>$key,'sample_ref'=>$r['sample_id'],'container_ref'=>$i['container_ref'],'sealed_at'=>$sealed],
            'match'=>['trip'=>$i['trip_ref'],'transfer'=>$i['transfer_ref'],'matrix'=>$i['matrix'],'sample'=>$r['sample_code'],
                'container'=>$i['container_code'],'seal'=>$i['seal_code'],'lab'=>$r['lab_name'],'courier'=>$r['courier'],
                'observed'=>$observed],
            'snapshot'=>[$r], 'claim'=>$r['sample_id'],
        ];
    }

    public static function target(string $route, PDO $db, string $key, array $facts, array $match): array
    {
        self::ref($key);
        if ($route === 'C145') {
            self::ok($key === $match['arrival']);
            $m = self::one($db, "SELECT m.id,m.version,m.move_date,m.from_stall_id,m.to_stall_id,
                a.id agreement,a.version agreement_version,h.id horse,h.version horse_version,h.microchip_no,
                o.id keeper,o.version keeper_version,f.version origin_version,t.version destination_version
                FROM moves m JOIN agreements a ON a.id=m.agreement_id AND a.horse_id=m.horse_id
                JOIN horses h ON h.id=m.horse_id AND h.owner_id=a.owner_id JOIN owners o ON o.id=h.owner_id
                JOIN stalls f ON f.id=m.from_stall_id JOIN stalls t ON t.id=m.to_stall_id
                WHERE m.id=? AND h.id=? AND h.horse_code=? AND o.owner_code=? AND m.move_date=?
                AND f.id=? AND f.stall_code=? AND t.id=? AND t.stall_code=?
                AND m.status='active' AND a.status='active' AND a.current_stall_id=t.id AND a.start_date=m.move_date
                AND h.status='active' AND o.status='active' AND f.stall_type='private_paddock'
                AND f.status='available' AND t.status='available' AND f.id<>t.id
                AND m.is_demo=0 AND a.is_demo=0 AND h.is_demo=0 AND o.is_demo=0 AND f.is_demo=0 AND t.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM horses z WHERE z.id<>h.id AND
                    replace(replace(trim(z.microchip_no),' ',''),'-','')=h.microchip_no)
                AND NOT EXISTS (SELECT 1 FROM moves z WHERE z.agreement_id=a.id AND z.id<>m.id)
                AND NOT EXISTS (SELECT 1 FROM agreements z WHERE z.horse_id=h.id AND z.id<>a.id AND z.status='active')
                AND (SELECT COUNT(*) FROM agreements z WHERE z.current_stall_id=t.id AND z.status='active')<=t.capacity",
                [$key,$facts['animal_ref'],$match['horse'],$match['keeper'],$facts['move_date'],
                    $match['from'],$match['origin'],$facts['destination_ref'],$match['destination']]);
            self::ok(hash('sha256', $m['microchip_no']) === $match['chip']);
            unset($m['microchip_no']);
            return [$m];
        }
        self::ok($route === 'C165' && $key === $match['transfer']);
        $r = self::one($db, "SELECT t.id,t.version,t.transfer_date,t.transfer_time,t.created_at,
            p.id trip,p.version trip_version,e.id site,e.version site_version,
            c.id container,c.version container_version,s.id sample,s.version sample_version,s.collected_time
            FROM transfers t JOIN trips p ON p.id=t.trip_id AND p.site_id=t.site_id JOIN sites e ON e.id=p.site_id
            JOIN containers c ON c.trip_id=p.id AND c.site_id=e.id
            JOIN samples s ON s.id=c.sample_id AND s.trip_id=p.id AND s.site_id=e.id
            WHERE t.id=? AND p.id=? AND c.id=? AND c.container_code=? AND c.seal_code=? AND s.sample_code=?
            AND s.matrix_type=? AND e.matrix_type=s.matrix_type AND p.lab_name=? AND p.courier_name=?
            AND t.transfer_date=? AND t.transfer_date=s.collected_date AND t.transfer_date>=p.planned_date
            AND t.handover_role='field_to_courier' AND t.receiving_party=p.courier_name AND t.handing_party<>''
            AND t.status='recorded' AND t.seal_intact=1 AND p.status='in_transit' AND e.status='active'
            AND s.status='collected' AND c.status='active' AND c.custody_status='in_transit'
            AND c.container_type='soil_jar_250ml' AND c.preservative='none' AND c.volume_ml BETWEEN 1 AND 250
            AND c.missing_flag=0 AND c.received_receipt_id='' AND c.resolution_action='' AND c.resolved_at=''
            AND c.version=2 AND t.version=1 AND c.updated_at=t.created_at
            AND t.is_demo=0 AND p.is_demo=0 AND s.is_demo=0 AND c.is_demo=0 AND e.is_demo=0
            AND NOT EXISTS (SELECT 1 FROM containers z WHERE (z.trip_id=p.id OR z.seal_code=c.seal_code) AND z.id<>c.id)
            AND NOT EXISTS (SELECT 1 FROM samples z WHERE z.trip_id=p.id AND z.id<>s.id)
            AND NOT EXISTS (SELECT 1 FROM transfers z WHERE z.trip_id=p.id AND z.id<>t.id)
            AND NOT EXISTS (SELECT 1 FROM receipts z WHERE z.trip_id=p.id)",
            [$key,$match['trip'],$facts['container_ref'],$match['container'],$match['seal'],$match['sample'],
                $match['matrix'],$match['lab'],$match['courier'],substr($facts['sealed_at'],0,10)]);
        $date = self::day($r['transfer_date']) . 'T';
        $collected = self::instant($date . $r['collected_time'] . ':00Z');
        $transfer = self::instant($date . $r['transfer_time'] . ':00Z');
        self::ok($collected <= $facts['sealed_at'] && $transfer === $match['observed']
            && $transfer <= self::instant($r['created_at']));
        return [$r];
    }
}
