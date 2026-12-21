<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use FormLogic\Services\NativeAppService;
use PDO;

/** No inherited approval, claim effect or blended-lot attribution. Resolve the exact pair each time. */
final class FactoryLookup
{
    use SupplementalLookups;

    private const ROUTES=[
        'C136'=>['FL-094','FL-040','shipment_lines','deliveries','Shipment line and unit','Local delivery','delivery_ref',
            'Check a single input lot and the quantity dispatched on one line. No customer, supplier or claim details are shared.'],
        'C137'=>['FL-095','FL-092','approvals','components','Approved specification and revision','Local component','component_ref',
            'View production approval for a specific revision. The receiving component keeps its own approval status.'],
    ];

    public static function supports(string $id): bool
    {
        return isset(self::ROUTES[$id]) || (self::supplemental($id) && self::available());
    }

    public static function recipes(): array
    {
        return self::buildRecipes(self::ROUTES) + (self::available()?self::supplementalRecipes():[]);
    }

    private static function buildRecipes(array $routes): array
    {
        $out=[];
        foreach ($routes as $id=>[$a,$b,$from,$to,$left,$right,$local,$description]) {
            $row=RouteCatalogue::entry($id);
            PolicyFailure::check($row['source']===$a && $row['destination']===$b && $row['mode']==='Lookup'
                && $row['policies']===(in_array($id,self::LEDGER,true)?['ledger','read-only']:['read-only']));
            $family=match ($a) {'FL-100'=>'calibration','FL-022'=>'drawing',default=>$a};
            $out[$id]=['source'=>$family,'destination'=>$b,'title'=>$row['purpose'],'sourceLabel'=>$left,'destinationLabel'=>$right,
                'provides'=>$from,'consumes'=>$to,'fields'=>match ($id) {
                    'C121'=>['station_ref','location_ref'],'C142'=>['gauge_ref','hold_status'],default=>$row['fields'],
                },'targetFields'=>[$local],
                'key'=>'id','targetKey'=>'id','ownerOnly'=>true,'confirmSite'=>true,'factoryLookup'=>true,
                'lookup'=>true,'actions'=>[],'events'=>[],'effect'=>$description];
        }
        return $out;
    }

    public static function choices(PDO $db,string $id,bool $source,string $key,bool $exact=false): array
    {
        $sql=match ([$id,$source]) {
            ['C136',true]=>"SELECT l.id,s.version,s.shipment_code||' / '||o.batch_code||' / '||l.unit code,s.id shipment,l.unit
                FROM shipments s JOIN shipment_lines l ON l.shipment_id=s.id JOIN outputs o ON o.id=l.output_id
                JOIN runs r ON r.id=o.run_id JOIN inputs i ON i.run_id=r.id JOIN lots t ON t.id=i.lot_id
                WHERE s.status IN ('dispatched','delivered') AND l.status='active' AND o.unit=l.unit
                AND o.qty_dispatched_mu>=l.qty_shipped_mu AND l.qty_shipped_mu>0 AND r.status='completed'
                AND i.source_output_id IS NULL AND i.qty_used_mu>0
                AND NOT EXISTS (SELECT 1 FROM inputs x WHERE x.run_id=r.id AND x.id<>i.id)
                AND s.is_demo=0 AND l.is_demo=0 AND o.is_demo=0 AND r.is_demo=0 AND i.is_demo=0 AND t.is_demo=0",
            ['C136',false]=>"SELECT id,version,docket_number code FROM deliveries WHERE status IN ('open','claim_raised') AND is_demo=0",
            ['C137',true]=>"SELECT a.id,r.version,s.spec_code||' / '||r.revision_code code
                FROM approvals a JOIN revisions r ON r.id=a.revision_id AND r.specification_id=a.specification_id
                JOIN specifications s ON s.id=a.specification_id JOIN samples t ON t.id=a.sample_id AND t.revision_id=r.id
                WHERE a.decision='approved' AND r.approved_for_production=1 AND r.production_sample_id=a.sample_id
                AND r.production_supplier_id=a.supplier_id AND t.supplier_id=a.supplier_id
                AND s.production_approved_revision_id=r.id AND s.latest_revision_id=r.id AND s.status='active'
                AND r.is_latest=1 AND r.approval_status='approved' AND t.status='approved'
                AND a.is_demo=0 AND r.is_demo=0 AND s.is_demo=0 AND t.is_demo=0",
            ['C137',false]=>"SELECT id,version,component_code code FROM components WHERE status='active' AND is_demo=0",
            default=>self::query($id,$source),
        };
        $op=$exact?'=':'>';
        $stmt=$db->prepare("SELECT * FROM ($sql) q WHERE id$op? ORDER BY id LIMIT 51");
        $stmt->execute([$key]);
        $rows=[];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            PolicyFailure::check(is_string($r['code']) && trim($r['code'])!=='' && strlen($r['code'])<=120,'missing_mapping',409);
            if (!$exact) {
                $r=array_intersect_key($r,array_flip(['id','code','version']));
                $r['label']=$r['code'];
            } elseif ($id==='C121') {
                $r['festivalKey']=hash_hmac('sha256',MiningContract::canonical([$r['festival'],$r['venue']]),MiningContract::epoch());
                unset($r['festival'],$r['venue']);
            }
            $rows[]=$r;
        }
        if (!$exact) return $rows;
        PolicyFailure::check(count($rows)===1 && $rows[0]['id']===$key,'stale_record',409);
        return $rows[0];
    }

    public static function read(NativeAppService $native,array $p): array
    {
        $id=$p['recipe'];
        $from=$p['map']['source'];
        $to=$p['map']['destination'];
        $entry=RouteCatalogue::entry($id);
        $fields=$p['selection']['fields'];
        PolicyFailure::check($p['expiresAt']!==null && ($p['factoryMatch']??false)===true,'missing_mapping',409);
        $c=['route'=>$id,'actor'=>$p['actor'],'read'=>true,'active'=>true,'owners_approved'=>true,
            'grants_current'=>true,'versions_current'=>true,'authority_verified'=>true,'mapping_verified'=>true,
            'source_current'=>true,'expires_at'=>$p['expiresAt'],'permitted_fields'=>$fields,'grants'=>['lookup'],
            'mapping_revision'=>$p['revision'],'reference_key'=>MiningContract::epoch(),
            'record'=>$from['shipment']??$from['id'],'version'=>$from['version'],'line'=>$from['id'],
            'unit'=>$from['unit']??null,'target'=>$to['id'],'target_version'=>$to['version'],
            'local_revisions'=>['component_ref'=>$to['version']],'zone'=>'UTC'];
        foreach (['source','destination'] as $side) {
            $inst=$p[$side];
            $c[$side.'_pack']=$entry[$side];
            $c[$side.'_install']=$inst['app'];
            foreach (['business','site','project'] as $key) $c[$side.'_'.$key]=$inst[$key];
        }
        if (isset($p['factoryDigest'])) $c['expected_digest']=$p['factoryDigest'];
        if (self::supplemental($id)) return self::comparison($native,$p,$c);
        return (new FactoryReader($native))->read($id,'lookup',$c,$fields);
    }
}
