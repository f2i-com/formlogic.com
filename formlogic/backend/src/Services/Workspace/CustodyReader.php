<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use FormLogic\Services\{AppService,NativeAppService};
use PDO;

/**
 * Owner-only reconciliation proposals. Never register, scan, transfer or
 * amend history. The host supplies authenticated actors and approved maps.
 */
final class CustodyReader extends ReviewedReader
{
    private const STAFF_RETURNS=['C088','C285','C434','C444'];
    private const EXCLUDED=[
        'C231'=>[], 'C267'=>[],
        'C288'=>['returned_at'], // FL-236 items.returned_at is a calendar date.
        'C306'=>['model_code'],  // No model code on FL-003 gear.
        'C311'=>['serial_no'],   // Private references must use revocable aliases.
        'C336'=>[], 'C372'=>[], 'C437'=>[],
    ];

    public function __construct(NativeAppService $native,private AppService|\Closure $apps)
    {
        parent::__construct($native);
    }

    public function read(string $id,string $op,array $c,array $selected): array
    {
        $entry=$this->verifyContext($id,$op,$c,$selected,self::EXCLUDED[$id]??[]);
        $this->owners($op,$c);
        if (in_array($id,self::STAFF_RETURNS,true)) {
            // The proposed fields are equipment records, not published schedules,
            // availability or eligibility. Do not read either guest's personnel rows.
            throw new PolicyFailure('workforce_scope_required',403);
        }
        PolicyFailure::check(isset(self::EXCLUDED[$id]) && $entry['destination']==='FL-243'
            && in_array('ledger',$entry['policies'],true),'unknown_contract',422);
        PolicyFailure::check(($c['append_only']??false)===true && ($c['mapped_record']??null)===$c['record']
            && ($c['mapped_version']??null)===$c['version'] && ($c['duplicate_history_checked']??false)===true,
            'missing_mapping',409);
        PolicyFailure::check($c['unit']===($id==='C288'?'each':'unit'),'unit_mismatch',409);
        $row=$this->snapshot($c['source_install'],static fn(PDO $db)=>self::source($db,$id,$c));
        $private=in_array('private',$entry['policies'],true);
        $bindings=$facts=[];
        foreach ($selected as $field) {
            if (str_ends_with($field,'_ref')) {
                $bindings[$field]=['origin'=>'source']+($private
                    ? ['class'=>'alias','as_alias'=>true]
                    : ['class'=>in_array($field,['location_ref','room_ref'],true)?'site':'asset']);
                $token=self::alias($c,$field,$row[$field]);
                $binding=$c['alias_bindings'][$field];
                PolicyFailure::check(($binding['active']??false)===true && preg_match('/^[a-f0-9]{40}$/D',$token)===1
                    && is_int($binding['expires_at']??null) && $binding['expires_at']>time()
                    && !in_array($token,$facts,true),'alias_required',409);
                foreach (['source_install','destination_install','purpose','source_business','source_site'] as $scope) {
                    PolicyFailure::check(is_string($c[$scope]??null) && $c[$scope]!=='' && ($binding[$scope]??null)===$c[$scope],
                        'alias_required',409);
                }
                $facts[$field]=$token;
            } elseif ($field==='unit') {
                $bindings[$field]=['origin'=>'source','class'=>'unit','values'=>['unit']];
                $facts[$field]='unit';
            } elseif ($field==='quantity') {
                // FL-180 stock records represent exactly one physical item.
                $bindings[$field]=['origin'=>'source','class'=>'quantity','scale'=>0,'unit'=>'unit'];
                PolicyFailure::check($row['units']===1,'not_in_custody',409);
                $facts[$field]=(string)$row['units'];
            } elseif ($field==='serial_no') {
                PolicyFailure::check(is_string($row[$field]) && strlen($row[$field])<=100,'invalid_field',422);
                $bindings[$field]=['origin'=>'source','class'=>'asset'];
                $facts[$field]=$row[$field];
            } else {
                PolicyFailure::check(in_array($field,['returned_at','handover_at'],true)
                    && is_string($row[$field]) && preg_match('/Z$/D',$row[$field])===1
                    && strtotime($row[$field])<=time(),'invalid_instant',409);
                $bindings[$field]=['origin'=>'source','class'=>'instant'];
                $facts[$field]=['value'=>$row[$field],'zone'=>'UTC'];
            }
        }
        $route=FieldContract::fromDesign($entry,RouteCatalogue::types(),$bindings,$selected);
        $preview=RoutePolicy::project($route,$op,$c,$selected,$facts)['source'];
        $this->snapshot($c['destination_install'],static fn(PDO $db)=>self::target($db,$id,$c,$row,$preview));
        $this->owners($op,$c);
        return RoutePolicy::project($route,$op,$c,$selected,$facts)['source'];
    }

    private function owners(string $op,array $c): void
    {
        // FL-243 restricts serial numbers to the owner. Check actual installed
        // ownership on both sides rather than accepting a claimed guest role.
        foreach (['source'=>'release_actor','destination'=>'reviewer'] as $side=>$principal) {
            $owner=$c[$principal]??null;
            if ($this->apps instanceof \Closure) {
                PolicyFailure::check(is_string($owner) && $owner!=='' && ($this->apps)($c[$side.'_install'],$owner)===true,
                    'guest_owner_required',403);
                continue;
            }
            $app=$this->apps->getApp($c[$side.'_install']);
            PolicyFailure::check(is_string($owner) && $owner!=='' && $app && ($app['ownerId']??null)===$owner
                && $this->apps->isRuntimeVisible($app,$owner),'guest_owner_required',403);
        }
        PolicyFailure::check($c['actor']===($op==='propose'?$c['release_actor']:$c['reviewer']),'guest_owner_required',403);
    }

    private static function target(PDO $db,string $id,array $c,array $row,array $preview): array
    {
        $location=self::mapping($c,'location');
        $target=self::one($db,"SELECT capacity_units FROM locations WHERE id=? AND version=? AND status='active'
            AND is_demo=0 AND is_internal=0",[$location['value'],$location['revision']],'location_unavailable');
        if (in_array($id,['C306','C311','C336','C372','C437'],true)) {
            foreach (['location_ref','rack_ref','room_ref'] as $field) {
                if (isset($preview[$field])) PolicyFailure::check(($location['subject']??null)===$preview[$field],'missing_mapping',409);
            }
            $code=self::mapping($c,'asset_code');
            PolicyFailure::check(($code['subject']??null)===reset($preview),'missing_mapping',409);
            // Include retired, cancelled and archived records in collision checks.
            $q=$db->prepare('SELECT 1 FROM assets WHERE trim(asset_code)=? COLLATE NOCASE OR trim(qr_payload)=? COLLATE NOCASE
                OR trim(serial_number)=? COLLATE NOCASE');
            $q->execute([$code['value'],$code['value'],$preview['serial_no']??null]);
            PolicyFailure::check(!$q->fetchColumn(),'asset_exists',409);
            if ($target['capacity_units']>0) {
                $q=$db->prepare("SELECT COALESCE(SUM(quantity),0) FROM assets WHERE location_id=?
                    AND status NOT IN ('cancelled','disposed','archived')");
                $q->execute([$location['value']]);
                PolicyFailure::check($q->fetchColumn()<$target['capacity_units'],'location_unavailable',409);
            }
            return $target;
        }
        $asset=self::mapping($c,'asset');
        PolicyFailure::check(($asset['subject']??null)===($preview['asset_ref']??$preview['device_ref']),'missing_mapping',409);
        $existing=self::one($db,"SELECT a.id,a.location_id,a.custodian_id FROM assets a
            JOIN locations l ON l.id=a.location_id AND l.status='active' AND l.is_demo=0 AND l.is_internal=0
            WHERE a.id=? AND a.version=? AND a.unit=? AND a.quantity=1 AND a.status='active' AND a.is_demo=0 AND a.is_internal=0",
            [$asset['value'],$asset['revision'],$c['unit']],'asset_unavailable');
        if ($id==='C231') {
            $stocktake=self::mapping($c,'stocktake');
            PolicyFailure::check($existing['location_id']===$location['value'] && ($stocktake['subject']??null)===$preview['team_ref'],
                'missing_mapping',409);
            return self::one($db,"SELECT 1 FROM stocktakes s WHERE s.id=? AND s.version=? AND s.location_id=? AND s.status='open'
                AND s.is_internal=0 AND s.is_demo=0 AND NOT EXISTS (SELECT 1 FROM counts x WHERE x.stocktake_id=s.id AND x.asset_id=?)",
                [$stocktake['value'],$stocktake['revision'],$location['value'],$asset['value']],'count_conflict');
        }
        $person=self::mapping($c,'custodian');
        self::one($db,"SELECT 1 FROM custodians WHERE id=? AND version=? AND status='active' AND is_internal=0 AND is_demo=0",
            [$person['value'],$person['revision']],'custody_conflict');
        $issue=$id==='C267';
        PolicyFailure::check($issue
            ? $existing['custodian_id']===null && ($person['subject']??null)===$preview['worker_ref']
            : $existing['custodian_id']===$person['value'] && ($person['subject']??null)===$row['holder'],
            'custody_conflict',409);
        // FL-236 has only a receipt day. A same-day transfer may already
        // represent that receipt. Require local reconciliation in that case.
        $q=$db->prepare("SELECT 1 FROM transfers WHERE asset_id=? AND (julianday(transferred_at) IS NULL
            OR julianday(transferred_at)>=julianday(?))");
        $q->execute([$asset['value'],$issue?$row['handover_at']:$row['day']]);
        PolicyFailure::check(!$q->fetchColumn(),'custody_conflict',409);
        return $existing;
    }

    private static function source(PDO $db,string $id,array $c): array
    {
        $sql=match ($id) {
            'C231'=>"SELECT r.stock_id AS asset_ref,r.team_id AS team_ref,r.created_at AS returned_at,
                    (SELECT COUNT(*) FROM returns y WHERE y.issue_id=r.issue_id AND y.status='completed') AS units
                FROM returns r JOIN issues i ON i.id=r.issue_id AND i.stock_id=r.stock_id AND i.team_id=r.team_id AND i.player_id=r.player_id
                JOIN teams t ON t.id=r.team_id JOIN stock s ON s.id=r.stock_id AND s.team_id=t.id
                WHERE r.id=? AND r.version=? AND r.status='completed' AND r.voided_at IS NULL AND r.wash_required=0
                  AND i.status='returned' AND i.closed_at=r.created_at AND date(r.created_at)=r.returned_date
                  AND t.status='active' AND s.status='available' AND s.current_holder_id IS NULL AND s.current_issue_id IS NULL
                  AND s.laundry_status='clean' AND s.last_inspected_date=r.returned_date
                  AND r.is_demo=0 AND i.is_demo=0 AND t.is_demo=0 AND s.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM issues x WHERE x.stock_id=s.id AND x.id<>i.id
                    AND (x.status='issued' OR x.created_at>=i.closed_at))",
            'C267'=>"SELECT h.device_id AS device_ref,h.worker_id AS worker_ref,h.acknowledged_at AS handover_at
                FROM handovers h JOIN workers w ON w.id=h.worker_id JOIN devices d ON d.id=h.device_id AND d.assigned_worker_id=w.id
                JOIN batches b ON b.id=h.batch_id AND b.id=d.batch_id
                WHERE h.id=? AND h.version=? AND h.status='acknowledged' AND h.returned_at='' AND h.replaced_by_handover_id IS NULL
                  AND date(h.acknowledged_at)>=h.issued_date AND d.status='issued' AND w.status='active' AND b.status IN ('active','completed')
                  AND h.is_demo=0 AND w.is_demo=0 AND d.is_demo=0 AND b.is_demo=0
                  AND EXISTS (SELECT 1 FROM checks k WHERE k.device_id=d.id AND k.batch_id=b.id AND k.is_mandatory=1 AND k.status='passed' AND k.is_demo=0)
                  AND NOT EXISTS (SELECT 1 FROM checks k WHERE k.device_id=d.id AND k.is_mandatory=1 AND k.status<>'passed')",
            'C288'=>"SELECT i.id AS asset_ref,r.id AS receipt_ref,i.worker_id AS holder,r.received_date AS day
                FROM receipts r JOIN items i ON i.id=r.item_id AND i.worker_id=r.worker_id AND i.departure_id=r.departure_id
                JOIN departures d ON d.id=r.departure_id AND d.worker_id=r.worker_id JOIN workers w ON w.id=r.worker_id
                WHERE r.id=? AND r.version=? AND r.status='recorded' AND r.voided_at IS NULL AND r.condition_grade IN ('good','fair')
                  AND r.quantity_returned=1 AND i.quantity=1 AND i.unit_label='each' AND i.status='returned' AND i.returned_at=r.received_date
                  AND i.asset_tag<>'' AND date(r.received_date)=r.received_date AND r.received_date<=date('now')
                  AND d.status IN ('scheduled','in_progress') AND w.status='offboarding'
                  AND r.is_internal=0 AND i.is_internal=0 AND d.is_internal=0 AND w.is_internal=0
                  AND r.is_demo=0 AND i.is_demo=0 AND d.is_demo=0 AND w.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM receipts x WHERE x.item_id=i.id AND x.status='recorded' AND x.id<>r.id)
                  AND NOT EXISTS (SELECT 1 FROM exceptions e WHERE e.item_id=i.id AND e.status IN ('open','escalated'))",
            'C306'=>"SELECT g.id AS gear_ref,g.serial_number AS serial_no FROM gear g
                WHERE g.id=? AND g.version=? AND g.status='available' AND g.condition_grade IN ('excellent','good') AND g.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM kit_members k WHERE k.gear_id=g.id AND k.member_status IN ('packed','issued'))",
            'C311'=>"SELECT CAST(i.id AS TEXT) AS instrument_ref FROM instruments i WHERE i.id=? AND i.version=?
                  AND i.status='available' AND i.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM rentals r WHERE (r.instrument_id=i.id OR r.loaner_instrument_id=i.id)
                    AND r.status IN ('reserved','active','in_repair_with_loaner','in_repair_no_loaner'))
                  AND NOT EXISTS (SELECT 1 FROM repairs r WHERE (r.instrument_id=i.id OR r.loaner_instrument_id=i.id)
                    AND r.status IN ('logged','in_progress','ready_for_pickup'))",
            'C336'=>"SELECT p.id AS piece_ref,p.warehouse_bay AS location_ref FROM pieces p JOIN stock_categories c ON c.id=p.category_id
                WHERE p.id=? AND p.version=? AND p.status='active' AND trim(p.warehouse_bay)<>'' AND c.status='active'
                  AND p.is_demo=0 AND c.is_demo=0 AND NOT EXISTS (SELECT 1 FROM placements x WHERE x.piece_id=p.id AND x.status IN ('reserved','installed'))",
            'C372'=>"SELECT t.id AS tray_ref,t.rack_id AS rack_ref FROM trays t JOIN racks r ON r.id=t.rack_id JOIN holes h ON h.id=t.hole_id
                WHERE t.id=? AND t.version=? AND t.status='stored' AND t.rack_position<>'' AND t.to_mm>t.from_mm
                  AND h.status IN ('active','completed') AND r.status='active' AND t.is_demo=0 AND h.is_demo=0 AND r.is_demo=0
                  AND r.capacity_trays>=(SELECT COUNT(*) FROM trays x WHERE x.rack_id=r.id AND x.status='stored')",
            'C437'=>"SELECT d.id AS device_ref,d.room_id AS room_ref,d.serial_number AS serial_no FROM devices d JOIN rooms r ON r.id=d.room_id
                WHERE d.id=? AND d.version=? AND d.status='installed' AND d.is_loaner_pool=0 AND d.is_demo=0
                  AND r.status='operational' AND r.is_demo=0 AND NOT EXISTS (SELECT 1 FROM faults f WHERE f.device_id=d.id
                    AND f.status NOT IN ('resolved','archived'))
                  AND NOT EXISTS (SELECT 1 FROM loans l WHERE (l.substitute_device_id=d.id OR l.replaces_device_id=d.id)
                    AND l.status IN ('reserved','issued','verified'))",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
        return self::one($db,$sql,[$c['record'],$c['version']],'not_in_custody');
    }
}
