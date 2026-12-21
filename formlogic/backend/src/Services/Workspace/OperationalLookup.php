<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/** One explicitly mapped authority per local record. No write operations. */
final class OperationalLookup
{
    private const LINKS=[
        'C158'=>['standby','shift','FL-117','FL-111','events','entries','asset_code','equipment_tag',
            ['asset_ref','shift_ref','start_at','end_at'],'Show recorded downtime within the chosen shift. Overlaps count only once.'],
        'C160'=>['road','shift','FL-116','FL-111','inspections','entries','section_code','area_id',
            ['section_ref','inspection_ref','status'],'Read inspection outcomes for a manually selected section. An outcome never declares the road safe.'],
        'C371'=>['rebuild','standby','FL-113','FL-117','fitments','assets','machine_code','asset_code',
            ['asset_ref','component_ref'],'Identify currently fitted components on the exact machine. This cannot release equipment.'],
    ];

    public static function supports(string $id): bool
    {
        return isset(self::LINKS[$id]) || AuthorityLookup::supports($id);
    }

    public static function recipes(): array
    {
        $out=[];
        foreach (self::LINKS as $id=>[$left,$right,$a,$b,$table,$target,$key,$local,$fields,$effect]) {
            $row=RouteCatalogue::entry($id);
            PolicyFailure::check($row['source']===$a && $row['destination']===$b && $row['source_hint']===$table
                && $row['destination_hint']===$target && $row['mode']==='Lookup' && $row['policies']===['read-only']
                && !array_diff($fields,$row['fields']));
            $out[$id]=['source'=>$left,'destination'=>$right,'consumes'=>$target,'provides'=>$table,'key'=>$key,
                'targetKey'=>$local,'fields'=>$fields,'targetFields'=>[$local],'actions'=>[],'events'=>[],
                'lookup'=>true,'effect'=>$effect];
        }
        return $out + AuthorityLookup::recipes();
    }

    private static function rows(PDO $db,string $sql,array $args): array
    {
        $q=$db->prepare($sql);
        $q->execute($args);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function choices(PDO $db,string $id,bool $source,string $key,bool $exact=false): array
    {
        if (AuthorityLookup::supports($id)) return AuthorityLookup::choices($db,$id,$source,$key,$exact);
        $sql=match ([$id,$source]) {
            ['C158',true],['C371',false]=>"SELECT id,asset_code code,asset_code label,version FROM assets WHERE is_demo=0 AND status='active'",
            ['C371',true]=>"SELECT id,machine_code code,machine_code label,version FROM machines WHERE is_demo=0 AND status='active'",
            ['C160',true]=>"SELECT s.id,s.section_code code,s.section_code label,s.version FROM sections s JOIN roads r ON s.road_id=r.id
                WHERE s.is_demo=0 AND s.status='active' AND r.is_demo=0 AND r.status='active'",
            ['C158',false]=>"SELECT e.id,e.equipment_tag code,e.entry_code label,e.version,s.shift_code,s.shift_date
                FROM entries e JOIN shifts s ON s.id=e.shift_id WHERE e.is_demo=0 AND e.is_voided=0 AND s.is_demo=0
                AND s.status<>'cancelled' AND e.entry_type='equipment_status' AND e.equipment_tag<>''",
            ['C160',false]=>"SELECT e.id,a.area_code code,e.entry_code label,e.version FROM entries e JOIN areas a ON a.id=e.area_id
                JOIN shifts sh ON sh.id=e.shift_id WHERE sh.is_demo=0 AND sh.status<>'cancelled'
                AND e.is_demo=0 AND e.is_voided=0 AND a.is_demo=0 AND a.status='active'",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
        return self::rows($db,"SELECT * FROM ($sql) WHERE id".($exact?'=?':'>? ORDER BY id LIMIT 51'),[$key]);
    }

    public static function bind(PDO $db,string $id,bool $source,string $key): array
    {
        $rows=self::choices($db,$id,$source,$key,true);
        PolicyFailure::check(count($rows)===1,'mapping_missing',409);
        unset($rows[0]['label']);
        return $rows[0];
    }

    public static function context(array $link,array $policy,string $actor): array
    {
        $left=$policy['source'];
        $right=$policy['destination'];
        $c=['read'=>MiningContract::flags()['read'],'active'=>$link['status']==='read',
            'owners_approved'=>$link['approved_by']===$policy['actor'],'actor'=>$actor,
            'grants_current'=>true,'versions_current'=>true,'mapping_verified'=>true,'authority_verified'=>true,
            'source_install'=>$left['installation'],'destination_install'=>$right['installation'],
            'source_site'=>$left['site'],'destination_site'=>$right['site'],
            'source_business'=>$left['business'],'destination_business'=>$right['business'],
            'grants'=>['lookup'],'permitted_fields'=>$policy['selection']['fields']];
        if (isset($policy['expiresAt'])) $c['expires_at']=$policy['expiresAt'];
        RoutePolicy::authorizeRead(RouteCatalogue::entry($link['recipe']),'lookup',$c,$policy['selection']['fields']);
        return $c;
    }

    private static function utc(string $s): array
    {
        // FL-117 stores UTC instants with either minute or second precision.
        if (preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\dZ$/D',$s)) $s=substr($s,0,-1).':00Z';
        return ['value'=>$s,'zone'=>'UTC'];
    }

    public static function project(PDO $db,array $link,array $policy,string $actor): array
    {
        $c=self::context($link,$policy,$actor);
        $id=$link['recipe'];
        $left=$policy['map']['source'];
        $right=$policy['map']['destination'];
        PolicyFailure::check(self::bind($db,$id,true,$left['id'])===$left,'mapping_changed',409);
        $token=static fn(string $name,string $value)=>hash_hmac('sha256',
            MiningContract::canonical([$link['business_id'],$link['id'],$link['revision'],$name,$value]),MiningContract::epoch());
        $state=['sourceRevision'=>$left['version'],'sourceApp'=>$link['source_id']];
        if (AuthorityLookup::supports($id)) return $state + AuthorityLookup::project($db,$id,$left,$c,$token);
        $snapshots=[];
        if ($id==='C158') {
            $shifts=self::rows($db,"SELECT id,shift_code,start_at,end_at FROM shifts WHERE shift_code=? COLLATE BINARY
                AND shift_date=? AND is_demo=0 AND status<>'cancelled'",[$right['shift_code'],$right['shift_date']]);
            PolicyFailure::check(count($shifts)===1,'calendar_unavailable',409);
            $shift=$shifts[0];
            $events=self::rows($db,"SELECT start_at,end_at FROM events WHERE asset_id=? AND is_demo=0
                AND status IN ('open','verified') AND julianday(start_at)<julianday(?)
                AND (end_at IS NULL OR end_at='' OR julianday(end_at)>julianday(?)) ORDER BY start_at,id LIMIT 501",
                [$left['id'],$shift['end_at'],$shift['start_at']]);
            PolicyFailure::check(count($events)<=500,'calendar_unavailable',409);
            foreach ($events as $e) {
                PolicyFailure::check(!empty($e['end_at']),'open_interval',409);
                $snapshots[]=['asset_ref'=>$token('asset',$left['id']),'shift_ref'=>$token('shift',$shift['id']),
                    'start_at'=>self::utc($e['start_at']),'end_at'=>self::utc($e['end_at'])];
            }
            $minutes=MiningAdapter::downtime($events,$shifts);
            PolicyFailure::check($minutes!==null,'calendar_unavailable',409);
            $state['downtimeMinutes']=$minutes[$shift['shift_code']];
        } elseif ($id==='C160') {
            $rows=self::rows($db,"SELECT i.id,i.outcome FROM inspections i
                JOIN requests r ON r.id=i.request_id AND r.section_id=i.section_id AND r.road_id=i.road_id
                JOIN work_orders w ON w.id=i.work_order_id AND w.road_id=i.road_id
                WHERE i.section_id=? AND i.status='recorded' AND i.is_demo=0 AND r.is_demo=0 AND w.is_demo=0
                ORDER BY i.inspection_date DESC,i.id LIMIT 51",[$left['id']]);
            $state['partial']=count($rows)>50;
            foreach (array_slice($rows,0,50) as $row) {
                $snapshots[]=['section_ref'=>$token('section',$left['id']),'inspection_ref'=>$token('inspection',$row['id']),'status'=>$row['outcome']];
            }
        } elseif ($id==='C371') {
            $rows=self::rows($db,"SELECT f.component_id FROM fitments f JOIN components c ON c.id=f.component_id
                WHERE f.machine_id=? AND f.status='fitted' AND f.is_demo=0 AND c.is_demo=0
                AND c.status='fitted' ORDER BY f.id LIMIT 51",[$left['id']]);
            $state['partial']=count($rows)>50;
            foreach (array_slice($rows,0,50) as $row) {
                $snapshots[]=['asset_ref'=>$token('asset',$left['id']),'component_ref'=>$token('component',$row['component_id'])];
            }
        }
        $fields=$policy['selection']['fields'];
        $bindings=[];
        foreach ($fields as $key) {
            $bindings[$key]=['origin'=>'source','class'=>match ($key) {
                'start_at','end_at'=>'window','status'=>'status','inspection_ref','shift_ref'=>'document',default=>'asset',
            }];
            if ($key==='status') $bindings[$key]['values']=['pass','rework_required'];
        }
        $definition=FieldContract::fromDesign(RouteCatalogue::entry($id),RouteCatalogue::types(),$bindings,$fields,
            $id==='C158'?[['start_at','end_at']]:[]);
        $state['references']=array_map(static fn(array $v)=>RoutePolicy::project($definition,'lookup',$c,$fields,$v)['source'],$snapshots);
        return $state;
    }
}
