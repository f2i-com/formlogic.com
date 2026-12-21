<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use FormLogic\Services\NativeAppService;
use PDO;

/**
 * First-party adapters. User data may bind values but never a table, column,
 * predicate or URI. Read one primary at a time. No SQLite attachment or guest SQL.
 */
final class MiningAdapter
{
    public function __construct(private NativeAppService $native) {}

    private function read(string $app, callable $query): mixed
    {
        PolicyFailure::check(!NativeAppService::hasSandboxRootOverrides()
            && $this->native->databaseAppId($app) === $app && $this->native->hasManagedDatabase($app),
            'independent_primary_required', 409);
        return $this->native->withDatabase($app, static function (PDO $db) use ($query) {
            $db->exec('PRAGMA query_only=ON');
            $db->beginTransaction();
            try { return $query($db); } finally { $db->rollBack(); }
        }, requirePrimary: true);
    }

    private static function rows(PDO $db, string $sql, array $params = []): array
    {
        $s = $db->prepare($sql);
        $s->execute($params);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function one(PDO $db, string $sql, array $params = [], string $reason = 'mapping_missing'): array
    {
        $rows = self::rows($db, $sql, $params);
        PolicyFailure::check(count($rows) === 1, count($rows)>1 ? 'mapping_ambiguous' : $reason, 409);
        return $rows[0];
    }

    public function describe(string $id): array
    {
        $manifest = $this->native->installedManifest($id);
        $type = MiningContract::identity($manifest,$id);
        PolicyFailure::check($type !== null, 'incompatible_package', 409);
        $project = $this->native->project($id);
        $backend = array_filter($project['files'] ?? [], static fn($k) => str_starts_with($k, 'backend/'), ARRAY_FILTER_USE_KEY);
        ksort($backend);
        $reviewed = json_decode((string)file_get_contents(dirname(__DIR__, 3).'/resources/workspace/reviewed-backends.json'), true, 16, JSON_THROW_ON_ERROR);
        if (ShiftAssessment::reviewed($manifest)) $reviewed[$manifest['id']]=ShiftAssessment::candidate()['backend'];
        PolicyFailure::check((AssetReference::PACKS[$type][3] ?? AuthorityLookup::PACKS[$type][3] ?? RouteCards::PACKS[$type][3]
            ?? TicketRequest::PACKS[$type][3] ?? HireHost::PACKS[$type][3] ?? RequestCatalogue::pack($type)['hash'] ?? $reviewed[$manifest['id']] ?? '') === hash('sha256',json_encode($backend,JSON_THROW_ON_ERROR))
            && ($manifest['backend']['entry'] ?? null)==='backend/index.php', 'unreviewed_backend', 409);
        $key = $this->native->projectKey($id);
        PolicyFailure::check($key !== null, 'missing_project', 409);
        $settings = $this->read($id, static function (PDO $db) use ($type) {
            $sql = match ($type) {
                'register' => 'SELECT default_site_name AS site,setup_completed FROM settings',
                'hire','kitHire' => 'SELECT depot_name AS site,setup_completed FROM settings',
                'party' => 'SELECT business_name AS site,setup_completed FROM settings',
                'agency' => 'SELECT agency_name AS site,setup_completed FROM app_settings',
                'branchOps' => 'SELECT organisation_name AS site,setup_completed FROM settings',
                'weighbridge' => 'SELECT quarry_site AS site,weight_unit AS unit,setup_completed FROM settings',
                'stockpile' => 'SELECT site_name AS site,mass_unit AS unit,setup_completed FROM app_settings',
                'workshop'=>'SELECT business_name AS site,setup_completed FROM business_settings',
                'cowork','av','courier','freight','dock','calibration','pest','renewals','barber','beauty','hall','conference','tour','sailings','returns'
                    =>'SELECT '.RouteCards::PACKS[$type][4].' AS site,setup_completed FROM settings',
                default => str_starts_with($type,'FL-') ? RequestCatalogue::siteSql($type)
                    : (isset(AuthorityLookup::PACKS[$type]) ? AuthorityLookup::settings($type)
                    : 'SELECT site_name AS site,setup_completed FROM settings'),
            };
            return self::one($db, $sql, [], 'setup_required');
        });
        return ['type'=>$type, 'version'=>$manifest['version'], 'project'=>$key, 'generation'=>(int)$project['version'], 'site'=>trim((string)$settings['site']),
            'unit'=>$settings['unit'] ?? null, 'ready'=>(bool)$settings['setup_completed']];
    }

    /** Owner-only mapping picker. No amounts, internal notes, personnel or contact details. */
    public function choices(string $app, string $type, string $after, string $recipe=''): array
    {
        if (TicketRequest::supports($recipe)) {
            return $this->read($app,static fn(PDO $db)=>TicketRequest::choices($db,$recipe,$type!=='support',$after));
        }
        if (FactoryLookup::supports($recipe)) {
            $source=MiningContract::recipe($recipe)['source']===$type;
            return $this->read($app,static fn(PDO $db)=>FactoryLookup::choices($db,$recipe,$source,$after));
        }
        if (RequestCatalogue::supports($recipe)) {
            $source=MiningContract::recipe($recipe)['source']===$type;
            return $this->read($app,static fn(PDO $db)=>RequestCatalogue::choices($db,$recipe,$source,$after));
        }
        if (HireHost::supports($recipe)) {
            return $this->read($app,static fn(PDO $db)=>HireHost::rows($db,$recipe,$type==='party',$after));
        }
        if (RouteCards::supports($recipe)) {
            $source=MiningContract::recipe($recipe)['source']===$type;
            return $this->read($app,static fn(PDO $db)=>RouteCards::choices($db,$recipe,$source,$after));
        }
        if ($recipe==='C157') {
            return $this->read($app,static fn(PDO $db)=>ShiftAssessment::choices($db,$type==='rebuild',$after));
        }
        if (OperationalLookup::supports($recipe)) {
            return $this->read($app,static fn(PDO $db)=>OperationalLookup::choices($db,$recipe,MiningContract::recipe($recipe)['source']===$type,$after));
        }
        if (AssetReference::supports($recipe)) {
            return $this->read($app,static fn(PDO $db)=>AssetReference::choices($db,$recipe,$type==='register',$after));
        }
        $sql = match ($type) {
            'shift' => "SELECT id,action_code AS label, equipment_tag AS code, area_id AS area, version FROM actions
                WHERE is_demo=0 AND status IN ('open','in_progress','blocked')",
            'weighbridge' => "SELECT id,product_code AS code, name AS label, version FROM products WHERE is_demo=0 AND status='active'",
            'stockpile' => "SELECT id,pile_code AS code, material AS label,version FROM piles WHERE is_demo=0 AND status='active' AND pile_type='stockpile'",
            'standby' => "SELECT id,asset_code AS code,name AS label,version FROM assets WHERE is_demo=0 AND status='active'",
            'rebuild' => "SELECT id,machine_code AS code,name AS label,version FROM machines WHERE is_demo=0 AND status='active'",
            'road' => "SELECT id,section_code AS code, section_name AS label,version FROM sections WHERE is_demo=0 AND status='active'",
            default => throw new PolicyFailure('unknown_contract', 422),
        };
        return $this->read($app, static fn(PDO $db) => self::rows($db, "$sql AND id>? ORDER BY id LIMIT 51", [$after]));
    }

    public function matchingTargets(string $source,string $destination,string $ref,string $after,string $recipe='C005'): array
    {
        if (MatchedInbox::supports($recipe)) {
            $from=$this->read($source,static fn(PDO $db)=>MatchedInbox::rows($db,$recipe,true,$ref,true));
            return $this->read($destination,static fn(PDO $db)=>MatchedInbox::rows($db,$recipe,false,$after,false,$from));
        }
        $load=$this->read($source,static fn(PDO $db)=>HireHost::rows($db,'C005',true,$ref,true));
        return $this->read($destination,static fn(PDO $db)=>HireHost::rows($db,'C005',false,$after,false,$load));
    }

    /** Bind an exact asset code, work area or product ID. Never match a display name. */
    public function mapping(string $source, string $dest, string $recipe, string $ref, string $target, string $holding): array
    {
        if (TicketRequest::supports($recipe)) {
            return ['source'=>$this->read($source,static fn(PDO $db)=>TicketRequest::choices($db,$recipe,true,$ref,true)),
                'destination'=>$this->read($dest,static fn(PDO $db)=>TicketRequest::choices($db,$recipe,false,$target,true))];
        }
        if (FactoryLookup::supports($recipe)) {
            return ['source'=>$this->read($source,static fn(PDO $db)=>FactoryLookup::choices($db,$recipe,true,$ref,true)),
                'destination'=>$this->read($dest,static fn(PDO $db)=>FactoryLookup::choices($db,$recipe,false,$target,true))];
        }
        if (MatchedInbox::supports($recipe)) {
            $from=$this->read($source,static fn(PDO $db)=>MatchedInbox::rows($db,$recipe,true,$ref,true));
            $to=$this->read($dest,static fn(PDO $db)=>MatchedInbox::rows($db,$recipe,false,$target,true,$from));
            unset($from['serial']);
            return ['source'=>$from,'destination'=>$to];
        }
        if (RequestCatalogue::supports($recipe)) {
            return ['source'=>$this->read($source,static fn(PDO $db)=>RequestCatalogue::bind($db,$recipe,true,$ref)),
                'destination'=>$this->read($dest,static fn(PDO $db)=>RequestCatalogue::bind($db,$recipe,false,$target))];
        }
        if (HireHost::supports($recipe)) {
            $from=$this->read($source,static fn(PDO $db)=>HireHost::rows($db,$recipe,true,$ref,true));
            $to=$this->read($dest,static fn(PDO $db)=>HireHost::rows($db,$recipe,false,$target,true,$from));
            return ['source'=>$from,'destination'=>$to];
        }
        if (RouteCards::supports($recipe)) {
            $from=$this->read($source,static fn(PDO $db)=>RouteCards::bind($db,$recipe,true,$ref));
            $to=$this->read($dest,static fn(PDO $db)=>RouteCards::bind($db,$recipe,false,$target,$from));
            RouteCards::verify($from,$to,$recipe);
            return ['source'=>RouteCards::binding($from),'destination'=>RouteCards::binding($to)];
        }
        if ($recipe==='C157') {
            $from=$this->read($source,static fn(PDO $db)=>ShiftAssessment::bind($db,true,$ref));
            $to=$this->read($dest,static fn(PDO $db)=>ShiftAssessment::bind($db,false,$target));
            PolicyFailure::check($from['code']===$to['code'],'exact_code_required',409);
            return ['source'=>$from,'destination'=>$to];
        }
        if (OperationalLookup::supports($recipe)) {
            $from=$this->read($source,static fn(PDO $db)=>OperationalLookup::bind($db,$recipe,true,$ref));
            $to=$this->read($dest,static fn(PDO $db)=>OperationalLookup::bind($db,$recipe,false,$target));
            PolicyFailure::check($recipe==='C160' || $from['code']===$to['code'],'exact_code_required',409);
            return ['source'=>$from,'destination'=>$to];
        }
        if (AssetReference::supports($recipe)) {
            $from=$this->read($source,static fn(PDO $db)=>AssetReference::source($db,$ref));
            $to=$this->read($dest,static fn(PDO $db)=>AssetReference::target($db,$recipe,$target,$from['code']));
            return ['source'=>$from,'destination'=>$to];
        }
        $from = $this->read($source, static function (PDO $db) use ($recipe, $ref) {
            if ($recipe === 'stockpile') {
                return self::one($db,"SELECT id,product_code AS code,version FROM products WHERE id=? AND status='active' AND is_demo=0",[$ref]);
            }
            $a = self::one($db,"SELECT id,equipment_tag,area_id FROM actions WHERE id=? AND is_demo=0",[$ref]);
            if ($recipe === 'road') {
                return self::one($db,"SELECT id,area_code AS code,version FROM areas WHERE id=? AND status='active' AND is_demo=0",[$a['area_id']]);
            }
            PolicyFailure::check(trim((string)$a['equipment_tag']) !== '', 'missing_plant_code', 409);
            return ['id'=>$a['equipment_tag'],'code'=>$a['equipment_tag']];
        });
        $to = $this->read($dest, static function (PDO $db) use ($recipe,$target,$holding,$from) {
            if ($recipe === 'stockpile') {
                PolicyFailure::check($holding !== '' && $holding !== $target, 'separate_holding_pile_required', 422);
                $sql = "SELECT id,pile_code AS code,material,version FROM piles WHERE id=? AND is_demo=0 AND pile_type='stockpile' AND status='active'";
                $p = self::one($db,$sql,[$target]);
                $p['holding'] = self::one($db,$sql,[$holding]);
                PolicyFailure::check($p['material'] === $p['holding']['material'], 'different_material', 409);
                return $p;
            }
            if ($recipe === 'road') {
                return self::one($db,"SELECT id,section_code AS code,version FROM sections WHERE id=? AND status='active' AND is_demo=0",[$target]);
            }
            $sql = $recipe === 'rebuild' ? 'SELECT id,machine_code AS code FROM machines WHERE machine_code=? COLLATE BINARY'
                : 'SELECT id,asset_code AS code FROM assets WHERE asset_code=? COLLATE BINARY';
            $row = self::one($db, "$sql AND status='active' AND is_demo=0",[$from['code']]);
            PolicyFailure::check($row['id'] === $target && $row['code'] === $from['code'], 'exact_code_required', 409);
            return $row;
        });
        foreach ([$from['id'],$from['code'],$to['id'],$to['code']] as $s) {
            PolicyFailure::check(is_string($s) && $s !== '' && strlen($s)<=100, 'invalid_reference', 422);
        }
        return ['source'=>$from,'destination'=>$to];
    }

    public static function kilograms(mixed $value): int
    {
        PolicyFailure::check(is_int($value) && $value>0 && $value<=999999999999, 'invalid_kg', 422);
        return $value;
    }

    public function document(string $app, string $recipe, array $map, string $id): array
    {
        return $this->read($app, static function (PDO $db) use ($recipe,$map,$id) {
            if ($recipe==='C157') {
                $job=ShiftAssessment::bind($db,true,$id);
                PolicyFailure::check($job===$map['source'],'mapping_changed',409);
                return ['id'=>$id,'version'=>$job['version'],'action_code'=>$job['label'],'status'=>'completed'];
            }
            if ($recipe === 'stockpile') {
                $row=self::one($db, 'SELECT id,docket_number,dispatch_date,net_kg,status,version FROM dockets
                    WHERE id=? AND product_id=? AND is_demo=0',[$id,$map['source']['id']], 'unmapped_record');
                self::kilograms($row['net_kg']);
                if ($row['status']==='voided') {
                    $rev=self::one($db,'SELECT reversal_date,restored_kg FROM reversals WHERE docket_id=? AND is_demo=0',[$id],'missing_reversal');
                    PolicyFailure::check($rev['restored_kg']===$row['net_kg'],'quantity_conflict',409);
                    $row['reversal_date']=$rev['reversal_date'];
                }
                return $row;
            }
            $filter=$recipe==='road' ? 'area_id' : 'equipment_tag';
            return self::one($db,"SELECT id,action_code,status,origin_shift_id,current_shift_id,version
                FROM actions WHERE id=? AND $filter=? COLLATE BINARY AND is_demo=0",[$id,$map['source']['id']], 'unmapped_record');
        });
    }

    public function records(string $app, string $recipe, array $map, string $after): array
    {
        return $this->read($app, static function (PDO $db) use ($recipe,$map,$after) {
            if ($recipe==='stockpile') {
                $sql='SELECT id,docket_number AS code,net_kg,dispatch_date,status,version FROM dockets WHERE product_id=?';
            } else {
                $filter=$recipe==='road' ? 'area_id' : 'equipment_tag';
                $sql="SELECT id,action_code AS code,origin_shift_id,current_shift_id,status,version FROM actions WHERE $filter=? COLLATE BINARY";
            }
            return self::rows($db,"$sql AND is_demo=0 AND id>? ORDER BY id LIMIT 51",[$map['source']['id'],$after]);
        });
    }

    public function cardRecord(string $source,string $recipe,array $mapping): array
    {
        $row=$this->read($source,static fn(PDO $db)=>RouteCards::bind($db,$recipe,true,$mapping['id']));
        PolicyFailure::check(RouteCards::binding($row)===$mapping,'mapping_changed',409);
        return $row;
    }

    public function calendarPair(string $source,string $destination,string $recipe,array $map): array
    {
        $from=$this->cardRecord($source,$recipe,$map['source']);
        $to=$this->read($destination,static fn(PDO $db)=>CalendarLookup::bind($db,$recipe,false,$map['destination']['id'],$from));
        PolicyFailure::check(RouteCards::binding($to)===$map['destination'],'mapping_changed',409);
        return [$from,$to];
    }

    public function lookup(array $link,array $policy,string $actor): array
    {
        if (FactoryLookup::supports($link['recipe'])) {
            $projection=FactoryLookup::read($this->native,$policy);
            return ['references'=>[$projection['source']],'sourceRevision'=>$projection['sourceVersion']];
        }
        if (CalendarLookup::supports($link['recipe'])) {
            [$from,$to]=$this->calendarPair($link['source_id'],$link['destination_id'],$link['recipe'],$policy['map']);
            return CalendarLookup::project($link,$policy,$from,$to,$actor);
        }
        if (RouteCards::supports($link['recipe'])) {
            $row=$this->cardRecord($link['source_id'],$link['recipe'],$policy['map']['source']);
            return RouteCards::project($link,$policy,$row,$actor,'lookup');
        }
        return $this->read($link['source_id'],static fn(PDO $db)=>AssetReference::supports($link['recipe'])
            ? AssetReference::project($db,$link,$policy,$actor) : OperationalLookup::project($db,$link,$policy,$actor));
    }

    public function openActions(string $app, string $recipe, array $map): int
    {
        return $this->read($app, static function (PDO $db) use ($recipe,$map) {
            $key=$recipe==='road' ? 'area_id' : 'equipment_tag';
            $row=self::one($db,"SELECT COUNT(*) AS n FROM actions WHERE $key=? COLLATE BINARY AND is_demo=0
                AND status IN ('open','blocked','in_progress')",[$map['source']['id']]);
            return (int)$row['n'];
        });
    }

    public function snapshot(string $dest, string $recipe, array $map): array
    {
        $target=$map['destination']['id'];
        return $this->read($dest, static function (PDO $db) use ($recipe,$target) {
            if ($recipe==='stockpile') {
                $row=self::one($db,"SELECT opening_kg +
                    COALESCE((SELECT SUM(qty_kg) FROM movements WHERE to_pile_id=p.id AND status='posted' AND is_demo=0),0) -
                    COALESCE((SELECT SUM(qty_kg) FROM movements WHERE from_pile_id=p.id AND status='posted' AND is_demo=0),0) +
                    COALESCE((SELECT SUM(adjustment_kg) FROM adjustments WHERE pile_id=p.id AND status='approved' AND is_demo=0),0)
                    AS balance FROM piles p WHERE id=? AND is_demo=0",[$target]);
                PolicyFailure::check(is_int($row['balance']), 'invalid_balance', 409);
                return ['actualKg'=>$row['balance']];
            }
            if ($recipe==='rebuild') {
                $jobs=self::rows($db,"SELECT DISTINCT r.id,r.rebuild_ref AS code,r.status,r.current_stage AS stage
                    FROM rebuilds r JOIN fitments f ON f.component_id=r.component_id
                    WHERE f.machine_id=? AND f.is_demo=0 AND r.is_demo=0 AND f.fitted_at<=r.opened_at
                    AND (f.removed_at='' OR f.removed_at>=r.opened_at OR NOT EXISTS (
                      SELECT 1 FROM fitments later WHERE later.component_id=f.component_id AND later.is_demo=0
                      AND later.fitted_at>f.fitted_at AND later.fitted_at<=r.opened_at))
                    ORDER BY r.opened_at DESC,r.id LIMIT 50",[$target]);
                return ['jobs'=>$jobs, 'reviewCompletion'=>(bool)array_filter($jobs,static fn($j)=>$j['status']==='completed')];
            }
            if ($recipe==='road') {
                return ['issues'=>self::rows($db,"SELECT id,status FROM requests WHERE section_id=? AND is_demo=0 ORDER BY id LIMIT 50",[$target])];
            }
            $events=self::rows($db,"SELECT id,start_at,end_at,status FROM events WHERE asset_id=? AND is_demo=0
                AND status NOT IN ('void','voided','cancelled') ORDER BY start_at DESC,id LIMIT 501",[$target]);
            $shifts=self::rows($db,"SELECT shift_code,start_at,end_at FROM shifts WHERE is_demo=0 AND status<>'cancelled' ORDER BY start_at DESC,id LIMIT 101");
            $complete=count($events)<=500 && count($shifts)<=100;
            return ['standby'=>array_slice($events,0,50),'minutesByShift'=>$complete ? self::downtime($events,$shifts) : null];
        });
    }

    /** Union intervals first, then clip them to the authoritative site shift boundaries. */
    public static function downtime(array $events, array $shifts): ?array
    {
        if (!$shifts) return null;
        $parsed=[];
        foreach ($events as $row) {
            $a=strtotime($row['start_at']); $b=$row['end_at'] ? strtotime($row['end_at']) : time();
            if (!$a || !$b || $a>$b) return null;
            $parsed[]=[$a,$b];
        }
        sort($parsed);
        $totals=[];
        $ordered=[];
        foreach ($shifts as $s) {
            $lo=strtotime($s['start_at']); $hi=strtotime($s['end_at']);
            if (!$lo || !$hi || $lo>=$hi) return null;
            $ordered[]=[$lo,$hi,$s['shift_code']];
        }
        sort($ordered);
        $previous=null;
        foreach ($ordered as [$lo,$hi,$code]) {
            if (($previous!==null && $lo<$previous) || isset($totals[$code])) return null;
            $last=$lo; $seconds=0;
            foreach ($parsed as [$a,$b]) {
                $seconds+=max(0,min($hi,$b)-max($a,$last));
                $last=max($last,$b);
            }
            $totals[$code]=intdiv($seconds,60);
            $previous=$hi;
        }
        return $totals;
    }
}
