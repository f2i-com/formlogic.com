<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/** Exact reviewed hire installs. Older equipment builds keep their separate register lookup. */
final class HireHost
{
    public const PACKS=[
        'party'=>['fl-002-party-hire-packages',ReviewedApps::VERSION['FL-002'],ReviewedApps::SCHEMA['FL-002'],ReviewedApps::HASH['FL-002']],
        'kitHire'=>['fl-001-equipment-hire',ReviewedApps::VERSION['FL-001'],ReviewedApps::SCHEMA['FL-001'],ReviewedApps::HASH['FL-001']],
    ];

    public static function supports(string $id): bool
    {
        return $id==='C004' || $id==='C005';
    }

    public static function recipes(): array
    {
        $common=['source'=>'party','ownerOnly'=>true,'confirmSite'=>true,'lookup'=>false,'hireReview'=>true];
        return [
            'C004'=>$common+['destination'=>'kitHire','provides'=>'reservation_components','consumes'=>'bookings',
                'key'=>'reservation_component','targetKey'=>'sku','fields'=>HireAdapter::contract('C004')['fields'],
                'targetFields'=>['sku'],'actions'=>['request_reservation','approve','reserve'],
                'events'=>['kit.reservation_requested'],
                'effect'=>'Choose one confirmed kit component and one internal bulk asset. The equipment owner reviews the dates and quantity before reserving at zero rate and deposit.'],
            'C005'=>$common+['destination'=>'courier','provides'=>'loads','consumes'=>'stops','key'=>'load_code',
                'targetKey'=>'external_ref_id','fields'=>['load_ref'],'targetFields'=>['stop_ref','window_at'],
                'actions'=>['request_handoff','acknowledge'],'events'=>['kit.handoff_requested'],
                'effect'=>'Choose a ready load. Set its code as the consignment external reference in Courier. Only an opaque load reference is shared. Acknowledgement leaves transport and goods unchanged.'],
        ];
    }

    /** Composite stock identity survives edits to the kit and excludes the destination. */
    private const STOCK="SELECT CAST(r.id AS TEXT)||'/'||c.id AS id,r.reservation_code AS code,r.version,
        CAST(r.id AS TEXT) reservation,CAST(c.id AS TEXT) component,CAST(k.id AS TEXT) kit,
        k.code kit_code,c.sku,k.version kit_rev,c.version component_rev,rc.qty_required quantity,
        r.delivery_date first_day,r.hold_end_date last_day,
        k.code||' / '||c.sku||' · '||rc.qty_required||' each · '||r.delivery_date AS label
        FROM reservations r JOIN reservation_components rc ON rc.reservation_id=r.id
        JOIN components c ON c.id=rc.component_id JOIN reservation_kits rk ON rk.reservation_id=r.id
        JOIN kits k ON k.id=rk.kit_id JOIN kit_items ki ON ki.kit_id=k.id AND ki.component_id=c.id
        WHERE r.status='confirmed' AND rc.source_type='kit' AND c.status='active' AND k.status='active'
        AND rc.qty_returned=0 AND rc.qty_damaged_or_missing=0 AND rc.qty_required BETWEEN 1 AND 1000000
        AND rc.qty_required=rk.qty*ki.qty_required AND c.quantity_unit='each' AND r.delivery_date<=r.hold_end_date
        AND r.is_demo=0 AND rc.is_demo=0 AND rk.is_demo=0 AND c.is_demo=0 AND k.is_demo=0 AND ki.is_demo=0
        AND (SELECT COUNT(*) FROM reservation_kits x JOIN kit_items y ON y.kit_id=x.kit_id
             WHERE x.reservation_id=r.id AND y.component_id=c.id)=1";
    private const ASSET="SELECT CAST(a.id AS TEXT) id,a.sku code,a.version,s.version settings,
        'Internal stock · each' label FROM assets a JOIN settings s ON s.id=1
        WHERE a.status='active' AND a.is_demo=0 AND a.tracking_mode='bulk' AND a.quantity_unit='each'
        AND a.daily_rate_cents=0 AND a.deposit_cents=0 AND s.setup_completed=1";
    private const LOAD="SELECT CAST(l.id AS TEXT) id,l.load_code code,l.version,l.load_date day,l.load_date label
        FROM loads l WHERE l.status='ready' AND l.load_type='delivery' AND l.is_demo=0
        AND (SELECT COUNT(DISTINCT i.reservation_id) FROM load_items i WHERE i.load_id=l.id)=1
        AND NOT EXISTS (SELECT 1 FROM load_items i LEFT JOIN reservations r ON r.id=i.reservation_id
            WHERE i.load_id=l.id AND (i.is_demo<>0 OR i.qty_required<=0 OR i.qty_packed<>i.qty_required OR i.qty_missing<>0
                OR r.id IS NULL OR r.is_demo<>0 OR r.status NOT IN ('confirmed','packed') OR r.delivery_date<>l.load_date))";
    private const STOP="SELECT CAST(s.id AS TEXT) id,c.consignment_code code,s.version,CAST(c.id AS TEXT) consignment,
        c.version consignment_rev,CAST(r.id AS TEXT) run,r.version run_rev,s.eta_window eta,'Pending delivery' label
        FROM stops s JOIN runs r ON r.id=s.run_id JOIN consignments c ON c.id=s.consignment_id
        WHERE s.status='pending' AND s.stop_type='delivery' AND r.status='planned' AND c.status='assigned'
        AND s.is_demo=0 AND c.is_demo=0 AND r.is_demo=0 AND c.external_ref_id=? COLLATE BINARY AND r.run_date=?
        AND s.eta_window LIKE r.run_date||'T%' AND length(s.eta_window)<=32
        AND NOT EXISTS (SELECT 1 FROM consignments x WHERE x.id<>c.id AND x.is_demo=0
            AND x.external_ref_id=c.external_ref_id COLLATE BINARY)
        AND NOT EXISTS (SELECT 1 FROM stops x WHERE x.id<>s.id AND x.consignment_id=c.id
            AND x.status='pending' AND x.stop_type='delivery' AND x.is_demo=0)";

    public static function rows(PDO $db,string $id,bool $source,string $key,bool $exact=false,?array $load=null): array
    {
        PolicyFailure::check(self::supports($id));
        $args=[];
        if ($id==='C005' && !$source) {
            PolicyFailure::check($load!==null,'load_required',422);
            $args=[$load['code'],$load['day']];
        }
        $sql=$id==='C004'?($source?self::STOCK:self::ASSET):($source?self::LOAD:self::STOP);
        $q=$db->prepare("SELECT * FROM ($sql) WHERE trim(code)<>'' AND length(code)<=120 AND id".
            ($exact?'=? LIMIT 2':'>? ORDER BY id LIMIT 51'));
        $q->execute([...$args,$key]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if (!$exact) {
            return array_map(static fn(array $row)=>array_intersect_key($row,array_flip(['id','code','label','version'])),$rows);
        }
        PolicyFailure::check(count($rows)===1 && $rows[0]['id']===$key,'mapping_changed',409);
        $row=$rows[0];
        unset($row['label']);
        return $row;
    }

    /** The wizard already checked access, installation identity, business and exact site. */
    public static function mapping(array $policy): array
    {
        $a=$policy['map']['source'];
        $b=$policy['map']['destination'];
        return ['zone'=>$policy['zone']]+($policy['recipe']==='C004'
            ? ['reservation'=>$a['reservation'],'component'=>$a['component'],'kit'=>$a['kit'],'asset'=>$b['id']]
            : ['load'=>$a['id'],'stop'=>$b['id'],'consignment'=>$b['consignment']]);
    }

    public static function grants(string $id): array
    {
        return ['review','accept','reject',$id==='C004'?'apply':'handoff'];
    }

    /** Build from current owner grants and revalidated policy only. Caller never supplies flags or fields. */
    public static function context(array $policy,string $operation): array
    {
        $a=$policy['source'];
        $b=$policy['destination'];
        $id=$policy['recipe'];
        $fields=$policy['selection']['fields'];
        $handoff=$id==='C005';
        if ($handoff) $fields=[...$fields,...$policy['selection']['targetFields']];
        $target=$policy['map']['destination'];
        $flags=MiningContract::flags();
        return [
            'route'=>$id,'actor'=>$policy['actor'],'source_install'=>$a['app'],'destination_install'=>$b['app'],
            'source_project'=>$a['project'],'destination_project'=>$b['project'],'source_business'=>$a['business'],
            'destination_business'=>$b['business'],'source_site'=>$a['site'],'destination_site'=>$b['site'],
            'mapping_revision'=>$policy['revision'],'expires_at'=>$policy['expiresAt'],'active'=>true,'owners_approved'=>true,
            'mapping_verified'=>true,'grants_current'=>true,'versions_current'=>true,'source_current'=>true,'authority_verified'=>true,
            'grants'=>$handoff?[$operation,'handoff']:[$operation],'permitted_fields'=>$fields,'selected_fields'=>$fields,
            'handoff_only'=>$handoff,'native_action_verified'=>!$handoff,'accepted'=>$operation==='apply','host_receipt'=>true,
            'local_revisions'=>$handoff?['stop_ref'=>$target['version'],'window_at'=>$target['version']]:[],
        ]+$flags;
    }

    /** No raw consignment, contact, stop, booking or SKU attributes in the proposal payload. */
    public static function summary(array $map): array
    {
        return ['source'=>['code'=>$map['source']['code']],'destination'=>['code'=>$map['destination']['code']]];
    }
}
