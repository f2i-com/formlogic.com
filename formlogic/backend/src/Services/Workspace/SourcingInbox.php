<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use FormLogic\Services\Suites\SuiteFlags;
use PDO;

/** Private shortage reviews. Guest histories stay in the originating app. */
final class SourcingInbox extends ReviewedReader
{
    use PrivateSourcing;

    public const PLANS=[
        'C015'=>['FL-008','FL-249','Missing toy pieces'],
        'C221'=>['FL-170','FL-249','Missing kit components'],
        'C226'=>['FL-175','FL-249','Draft belts after grading'],
        'C390'=>['FL-147','FL-249','Optical frame shortage'],
        'C403'=>['FL-168','FL-249','Backordered uniform demand'],
        'C443'=>['FL-233','FL-249','Uniform variant shortage'],
    ];
    private const PACKS=[
        'FL-008'=>['fl-008-community-toy-library','settings','library_name','708095915b2cbce24386d6c088e044f4e4d64d80a19320ef257a2547ff6bab7e'],
        'FL-170'=>['fl-170-school-resource-kits','settings','school_name','83fdbf3107398850049a8ee8017a86cb3bd017f175bdef75a6729eaaaab8d2de'],
        'FL-175'=>['fl-175-martial-arts-grading','app_settings','dojo_name','f0fb9cbc71b8cca1373e23faee584cf6fd21f07e8add83d96b3ba14399df5732'],
        'FL-147'=>['fl-147-optical-frame-orders','settings','practice_name','06db64a0b099fa6eef19190031de13629d20a400e1659ab3e4cc946e7de5d88a'],
        'FL-168'=>['fl-168-school-uniform-orders','app_settings','school_name','4cca257c3d92baea951e4f7f382cfb942f37a1b5204b3995cb89f67f2590e6b4'],
        'FL-233'=>['fl-233-employee-uniform-entitlements','settings','organisation_name','0fb74ab3440e2b1042fd979b04b2fb3ad7fcc6883c5cd461de1339b71626b06f'],
    ];

    public static function supports(string $id): bool
    {
        return isset(self::PLANS[$id]) && SuiteFlags::sourcingReview();
    }

    public static function recipe(string $id): array
    {
        PolicyFailure::check(self::supports($id));
        [$a,$b,$label]=self::PLANS[$id];
        $entry=RouteCatalogue::entry($id);
        PolicyFailure::check([$entry['source'],$entry['destination'],$entry['policies']]===[$a,$b,['private','ledger']]);
        return ['source'=>RequestCatalogue::pack($a)['family'],'destination'=>RequestCatalogue::pack($b)['family'],
            'provides'=>$entry['source_hint'],'consumes'=>$entry['destination_hint'],'key'=>'id','targetKey'=>'item',
            'title'=>$entry['purpose'],'sourceLabel'=>$label,'destinationLabel'=>'Active item in matching units','fields'=>$entry['fields'],
            'targetFields'=>['item'],'ownerOnly'=>true,'confirmSite'=>true,'desk'=>true,'sourcing'=>true,'requiresReviewer'=>true,
            'effect'=>'Review one shortage with an independent person. No basket, purchase, stock or allowance changes.',
            'actions'=>['propose','accept','reject'],'events'=>['request.review']];
    }

    public static function packs(): array
    {
        $out=[];
        foreach (self::PACKS as $family=>[$slug,$settings,$site,$hash]) {
            $out[$family]=compact('family','slug','settings','site','hash')+['manifest'=>$slug,'version'=>'1.0.0','schema'=>2];
        }
        return $out;
    }

    public static function consent(string $id,array $in): array
    {
        $keys=['confirmedSourcing','checkPeriodConfirmed','confirmedPrivate'];
        foreach ($keys as $flag) PolicyFailure::check(($in[$flag]??false)===true,'consent_required',422);
        PolicyFailure::check(is_string($in['evidenceRef']??null)
            && preg_match('~^[A-Za-z0-9][A-Za-z0-9_./-]{0,63}$~D',$in['evidenceRef']),'evidence_required',422);
        PolicyFailure::check(is_string($in['reviewerId']??null) && $in['reviewerId']!=='','reviewer_required',422);
        PolicyFailure::check(self::supports($id));
        return array_intersect_key($in,array_flip([...$keys,'evidenceRef','reviewerId']));
    }

    /** Never choose one belt size arbitrarily. Suppress small groups in both the picker and proof. */
    private static function candidates(string $id): string
    {
        return match ($id) {
            'C015'=>"SELECT CAST(p.id AS TEXT) id,b.box_code||' / '||p.id code,p.version FROM pieces p
                JOIN boxes b ON b.id=p.box_id WHERE b.status='missing_pieces' AND p.missing_qty>0 AND p.is_demo=0 AND b.is_demo=0",
            'C221'=>"SELECT id,component_code code,version FROM kit_components WHERE status='missing' AND is_required=1 AND is_demo=0",
            'C226'=>"SELECT g.id,g.grading_code||' / '||b.belt_size code,g.version,b.belt_size size,b.id related,b.version draft_version
                FROM gradings g JOIN belt_orders b ON b.grading_id=g.id
                WHERE g.status='completed' AND g.is_demo=0 AND b.status='draft' AND b.is_demo=0 AND b.quantity>=3
                AND NOT EXISTS (SELECT 1 FROM belt_orders x WHERE x.grading_id=g.id AND x.id<>b.id AND x.status='draft' AND x.is_demo=0)",
            'C390'=>"SELECT id,frame_sku code,version FROM frames WHERE status='active' AND reorder_level>stock_qty AND is_demo=0",
            'C403'=>"SELECT v.id,v.variant_sku code,v.version FROM variants v JOIN lines l ON l.variant_id=v.id
                WHERE v.status='active' AND v.is_demo=0 AND l.is_demo=0 AND l.line_status='backordered'
                GROUP BY v.id HAVING COUNT(DISTINCT l.family_id)>=3",
            'C443'=>"SELECT id,sku_code code,version FROM variants WHERE status='active' AND reorder_level>stock_on_hand AND is_demo=0",
        };
    }

    private static function approval(array $row): array
    {
        return ['record'=>$row['id'],'minimum_group'=>3]+array_intersect_key($row,array_flip(['related','size','draft_version']));
    }

    public static function rows(PDO $db,string $id,bool $source,string $key,bool $exact=false,?array $from=null): array
    {
        PolicyFailure::check(self::supports($id) && ($source || $from!==null),'missing_mapping',409);
        $sql=$source?self::candidates($id):"SELECT id,item_code code,version,base_unit unit FROM items
            WHERE status='active' AND is_demo=0 AND is_internal=0 AND base_unit=? AND NOT EXISTS
            (SELECT 1 FROM lines l LEFT JOIN baskets b ON b.id=l.basket_id
             LEFT JOIN supplier_orders o ON o.order_code=l.supplier_order_code AND o.basket_id=b.id AND o.supplier_id=l.supplier_id
             WHERE l.item_id=items.id AND (b.id IS NULL OR b.status='draft' OR o.status IN ('issued','acknowledged')
             OR (b.status<>'cancelled' AND (o.id IS NULL OR l.is_locked<>1 OR o.status NOT IN ('received','cancelled')))))";
        $q=$db->prepare("SELECT * FROM ($sql) WHERE id".($exact?'=? LIMIT 2':'>? ORDER BY id LIMIT 51'));
        $q->execute($source?[$key]:[$from['unit'],$key]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if ($exact) {
            PolicyFailure::check(count($rows)===1 && $rows[0]['id']===$key,'mapping_changed',409);
            $row=$rows[0];
            if (!$source) return $row;
            $need=self::privateSource($db,$id,self::approval($row));
            return $row+['unit'=>$need['unit'],'quantity'=>$need['quantity'],
                'proof'=>hash_hmac('sha256',MiningContract::canonical($need),MiningContract::epoch())];
        }
        return array_map(static fn(array $r)=>['id'=>$r['id'],'code'=>$r['code'],'version'=>$r['version'],
            'label'=>$source?'Check outstanding demand':$r['unit']],$rows);
    }

    public function project(array $p,array $c,string $op,string $read,?string &$receipt): array
    {
        $id=$p['recipe'];
        self::consent($id,$p);
        $a=$p['map']['source'];
        $b=$p['map']['destination'];
        $c['single_site']=$p['confirmedSite']===$c['source_site'];
        $c['reference_key']=MiningContract::epoch();
        $c['actor']=$read==='propose'?$p['actor']:$p['reviewerId'];
        $c['reviewer']=$p['reviewerId'];
        $c['release_actor']=$p['actor'];
        $c['grant_purpose']=$c['purpose'];
        $c['purpose_justified']=$c['fields_previewed']=$c['restricted_audit']=$p['confirmedPrivate'];
        $c['item_resolved']=$c['unit_resolved']=$c['period_open']=$p['checkPeriodConfirmed'];
        $c['unit']=$a['unit'];
        $fields=$p['selection']['fields'];
        $approval=self::approval($a)+array_intersect_key($c,array_flip(['route','version','source_business','source_site',
            'source_install','destination_install','reviewer','release_actor','purpose','expires_at','unit']))+
            ['item'=>$b['id'],'item_version'=>$b['version'],'active'=>$p['confirmedSourcing'],'revision'=>$p['revision'],
                'outside_orders_checked'=>$p['confirmedSourcing'],'quantity'=>$a['quantity']];
        $need=$this->snapshot($c['source_install'],static fn(PDO $db)=>self::privateSource($db,$id,$approval));
        PolicyFailure::check(hash_hmac('sha256',MiningContract::canonical($need),MiningContract::epoch())===$a['proof'],'mapping_changed',409);
        $c['aggregates_safe']=true;
        $c['sourcing_approval']=$approval;
        $c=(new RequestBindings())->bind($c,$need['refs']);
        foreach ($c['alias_bindings']??[] as $field=>$binding) {
            $c['alias_bindings'][$field]['value']=substr($binding['value'],0,40);
            $c['alias_bindings'][$field]['subject']=(string)$need['refs'][$field];
        }
        RoutePolicy::authorizeRead(RouteCatalogue::entry($id),$op,$c,$fields);
        if (isset($p['reviewProof'])) $c['expected_digest']=$p['reviewProof'];
        $result=(new SourcingReader($this->native))->read($id,$read,$c,$fields);
        $receipt=$result['digest'];
        return $result['fields'];
    }
}
