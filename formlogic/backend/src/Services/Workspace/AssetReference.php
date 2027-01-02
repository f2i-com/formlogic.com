<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use PDO;

/** Destination-initiated, live register lookups. No write or history capability. */
final class AssetReference
{
    public const PACKS = [
        'register'=>['fl-243-business-asset-register',ReviewedApps::VERSION['FL-243'],ReviewedApps::SCHEMA['FL-243'],ReviewedApps::HASH['FL-243']],
        'hire'=>['fl-001-equipment-hire',ReviewedApps::VERSION['FL-001'],ReviewedApps::SCHEMA['FL-001'],ReviewedApps::HASH['FL-001']],
    ];
    // Local keys are evidence of an explicit crosswalk. They never enter the payload.
    private const TARGETS = [
        'C153'=>['shift','FL-111','entries','equipment_tag',"entry_type='equipment_status' AND is_voided=0"],
        'C154'=>['rebuild','FL-113','machines','machine_code',"status='active'"],
        'C155'=>['standby','FL-117','assets','asset_code',"status='active'"],
        'C001'=>['hire','FL-001','assets','sku',"status='active' AND total_qty=1"],
    ];
    private const LIVE = " FROM assets a JOIN locations l ON l.id=a.location_id JOIN settings s ON s.id=1
        WHERE a.status='active' AND l.status='active' AND a.is_demo=0 AND l.is_demo=0
        AND s.setup_completed=1 AND s.default_site_name=l.site_name COLLATE BINARY
        AND a.is_internal=0 AND l.is_internal=0 AND a.quantity=1";

    public static function supports(string $id): bool
    {
        return isset(self::TARGETS[$id]);
    }

    public static function recipes(): array
    {
        $out=[];
        foreach (self::TARGETS as $id=>[$family,$app,$table,$field]) {
            $row=RouteCatalogue::entry($id);
            PolicyFailure::check($row['source']==='FL-243' && $row['destination']===$app && $row['mode']==='Lookup'
                && $row['source_hint']==='assets' && $row['destination_hint']===$table && $row['policies']===['read-only']);
            $fields=$id==='C001' ? ['asset_ref','location_ref'] : ['asset_ref','plant_code','site_ref'];
            if ($id==='C153') $fields[]='location_ref';
            PolicyFailure::check(!array_diff($fields,$row['fields']));
            $out[$id]=['source'=>'register','destination'=>$family,'consumes'=>'assets','provides'=>'asset_register',
                'key'=>'asset_code','targetKey'=>$field,'fields'=>$fields,'targetFields'=>[$field],'actions'=>[],'events'=>[],
                'lookup'=>true,'effect'=>$row['purpose'].'. Only an exact code match at this site is allowed. The receiving app can look up the selected reference. No asset records, personal details or costs are copied.'];
        }
        return $out;
    }

    private static function query(PDO $db,string $sql,array $args): array
    {
        $s=$db->prepare($sql);
        $s->execute($args);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function choices(PDO $db, string $id, bool $source,string $after): array
    {
        [,,$table,$field,$condition]=self::TARGETS[$id];
        $sql=$source ? 'SELECT a.id,a.asset_code AS code,a.asset_code AS label,a.version'.self::LIVE.
            ' AND a.id>? ORDER BY a.id LIMIT 51' :
            "SELECT CAST(id AS TEXT) AS id,$field AS code,$field AS label,version FROM $table WHERE $condition AND is_demo=0
                AND $field<>'' AND CAST(id AS TEXT)>? ORDER BY CAST(id AS TEXT) LIMIT 51";
        return self::query($db,$sql,[$after]);
    }

    public static function source(PDO $db,string $ref): array
    {
        $rows=self::query($db,'SELECT a.id,a.asset_code AS code,a.version,l.version AS locationVersion'.self::LIVE.' AND a.id=?',[$ref]);
        PolicyFailure::check(count($rows)===1 && preg_match('/^[A-Z0-9-]{2,40}$/D',$rows[0]['code']),'mapping_missing',409);
        return $rows[0];
    }

    public static function target(PDO $db,string $id,string $ref,string $code): array
    {
        [,,$table,$field,$condition]=self::TARGETS[$id];
        $rows=self::query($db,"SELECT CAST(id AS TEXT) AS id,$field AS code,version FROM $table WHERE $condition AND is_demo=0 AND CAST(id AS TEXT)=? AND $field=? COLLATE BINARY",[$ref,$code]);
        PolicyFailure::check(count($rows)===1,'exact_code_required',409);
        return $rows[0];
    }

    /** Called only after a fresh, scoped grant and mapping check by WorkspaceService. */
    public static function project(PDO $db,array $link,array $policy,string $actor): array
    {
        $context=OperationalLookup::context($link,$policy,$actor);
        $id=$link['recipe'];
        $ref=$policy['map']['source'];
        $rows=self::query($db,'SELECT a.id,a.asset_code AS code,a.version,l.version AS locationVersion,l.id AS location'.self::LIVE.' AND a.id=?',[$ref['id']]);
        PolicyFailure::check(count($rows)===1 && $rows[0]['version']===$ref['version'] && $rows[0]['code']===$ref['code']
            && $rows[0]['locationVersion']===$ref['locationVersion'],'stale_record',409);
        $left=$policy['source'];
        $selected=$policy['selection']['fields'];
        $token=static fn(string $type,string $key)=>hash_hmac('sha256',
            MiningContract::canonical([$left['business'],$link['id'],$link['revision'],$type,$key]),MiningContract::epoch());
        $source=['asset_ref'=>$token('asset',$ref['id']),'plant_code'=>$ref['code'],
            'site_ref'=>$token('site',$left['site']),'location_ref'=>$token('location',$rows[0]['location'])];
        $bindings=[];
        foreach ($selected as $name) {
            $bindings[$name]=['origin'=>'source','class'=>in_array($name,['asset_ref','plant_code'],true)?'asset':'site'];
            if ($name==='plant_code') $bindings[$name]['values']=[$ref['code']];
        }
        $definition=FieldContract::fromDesign(RouteCatalogue::entry($id),RouteCatalogue::types(),$bindings,$selected);
        $checked=RoutePolicy::project($definition,'lookup',$context,$selected,array_intersect_key($source,$bindings));
        return ['reference'=>$checked['source'],'sourceRevision'=>$ref['version'],'sourceApp'=>$left['app']];
    }
}
