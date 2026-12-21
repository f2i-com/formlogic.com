<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use PDO;

/** The owner releases one measured need for review. No stock, purchase or ledger command. */
final class SupplyInbox extends ReviewedReader
{
    public const PLANS=TraceInbox::PLANS+ProductionInbox::PLANS+[
        'C171'=>['FL-120','FL-098','Logged shutdown shortage'],
        'C375'=>['FL-120','FL-249','Unfulfilled kit requirement'],
        'C021'=>['FL-011','FL-249','Pool supply below reorder point'],
        'C037'=>['FL-020','FL-249','Outstanding estimate item'],
        'C049'=>['FL-027','FL-249','Accepted roof sheet specification'],
        'C074'=>['FL-044','FL-249','Approved repair part'],
        'C126'=>['FL-085','FL-249','Unreserved bicycle component'],
        'C129'=>['FL-087','FL-249','Unsent book order line'],
        'C190'=>['FL-139','FL-249','Requested aquarium part'],
        'C295'=>['FL-243','FL-249','Asset missing at stocktake'],
        'C328'=>['FL-046','FL-249','Recommended caravan replacement'],
        'C349'=>['FL-079','FL-249','Forecast ingredient shortfall'],
        'C398'=>['FL-160','FL-249','Frozen cutting sheet and stock'],
    ];

    private const PACKS=[
        'FL-011'=>['fl-011-pool-service-rounds','settings','business_name','e183dcfd6613e6983b4c65138b1f73ed2840f6fde5855b9fd6551156fdbb702a'],
        'FL-020'=>['fl-020-fence-installation-quotes','settings','business_name','b6ae5bc9fee7cd84f5759ed3037f3072b92928596cef8e63da532d9c1c3570ac'],
        'FL-027'=>['fl-027-roofing-quotes','business_settings','business_name','77b09b35276a027a5b431a897bacb588ab54076d1c300c5801a7198ccff3ab03'],
        'FL-044'=>['fl-044-panel-beating-estimates-parts','settings','workshop_name','d277a877e0100f7f23f6653d3cde1f57c033b68152c83b2870ec5547675d72e0'],
        'FL-046'=>['fl-046-caravan-service-accessories','business_settings','business_name','d07c5307e4e6ba1923dbbe0efd5aaec1c9c7394638aaceacf4b2b4ed21607f73'],
        'FL-079'=>['fl-079-food-truck-pitch-prep','settings','business_name','d37a9f9a7c76a9d64a7e98a6c2c56b3eadffd28850754cd6b584664086de3358'],
        'FL-085'=>['fl-085-bicycle-custom-builds','settings','shop_name','56662628ca635b76f413336b38fd04483839c8ffabd186d07733232b3bb33302'],
        'FL-087'=>['fl-087-bookshop-special-orders','app_settings','shop_name','dadd4e1f36a56a5dcfb4cd29018ec639c006b41d8372bbdf4471755e8f7ec543'],
        'FL-120'=>['fl-120-industrial-shutdown-kitting','settings','site_name','9aa34897f147292a08fb1906a9a9f8c6d2a1c773347b9eb29c7923261668d1c9'],
        'FL-139'=>['fl-139-aquarium-maintenance-tanks','settings','business_name','7a907161a4a994358cd7afca04bd9ad828ec74aee009a9958c1172a8672babbf'],
        'FL-160'=>['fl-160-made-to-measure-suits','app_settings','atelier_name','158321ddc28a9aac12d6f258d8f2afbca1e96323e0ba536624d39fe1fd5e5be9'],
        'FL-243'=>['fl-243-business-asset-register','settings','default_site_name','435278cb3f0da4b92fd3c0017317abc67e77ab5d4817c79d34e7cd9e4675fd8e'],
        'FL-249'=>['fl-249-supplier-reorder-comparison','settings','business_name','a726616352e80df930dc989f8a1644458dbbe599ac9a4cc4a1ee865940ab5744'],
    ];

    public static function consent(string $id): string
    {
        if (isset(ProductionInbox::PLANS[$id])) return 'confirmedProduction';
        return isset(TraceInbox::PLANS[$id])?'confirmedTrace':'confirmedSupply';
    }

    public static function packs(): array
    {
        $out=['FL-098'=>FactoryLookup::PACKS['FL-098'],'FL-073'=>FactoryLookup::PACKS['FL-073']];
        $out+=['FL-091'=>FactoryLookup::PACKS['FL-091'],'FL-097'=>HireInbox::MACHINE,
            'FL-239'=>['family'=>'pool','manifest'=>null,'slug'=>AuthorityLookup::PACKS['pool'][0],
                'hash'=>AuthorityLookup::PACKS['pool'][3],'settings'=>'settings','site'=>'default_depot','schema'=>2,'version'=>'1.0.0']];
        foreach (self::PACKS+TraceInbox::PACKS+ProductionInbox::PACKS as $code=>[$slug,$settings,$site,$hash]) {
            $family=match($code) { 'FL-243'=>'register','FL-046'=>'workshop','FL-247'=>'returns',default=>$code };
            $out[$code]=compact('family','slug','settings','site','hash')+['manifest'=>$slug,'schema'=>2,'version'=>'1.0.0'];
        }
        return $out;
    }

    public static function recipe(string $id): array
    {
        $entry=RouteCatalogue::entry($id);
        [$source,$destination,$label]=self::PLANS[$id];
        PolicyFailure::check($entry['source']===$source && $entry['destination']===$destination
            && $entry['policies']===['ledger'] && $entry['mode']==='Propose');
        $effect=match(true) {
            $id==='C299'=>'Review internal restocking after the replacement shipment. No new shipment or order is created.',
            $id==='C343'=>'Compare a baked batch with its existing lot. No stock or production data is changed.',
            isset(ProductionInbox::PLANS[$id])=>'Review the selected records. No work order, stock movement, machine update or shutdown kit is created.',
            isset(TraceInbox::PLANS[$id])=>'Review an exact quantity against an existing receiving record. No stock movement, lineage or dispatch is created.',
            default=>'Review the shortage and unit with the receiving owner. No purchase, stock movement or pick is created.',
        };
        return ['source'=>self::packs()[$source]['family'],'destination'=>$destination,'provides'=>$entry['source_hint'],
            'consumes'=>$entry['destination_hint'],'key'=>'id','targetKey'=>'item','fields'=>$entry['fields'],
            'targetFields'=>['item'],'confirmSite'=>true,'ownerOnly'=>true,'desk'=>true,'title'=>$entry['purpose'],
            'sourceLabel'=>$label,'destinationLabel'=>self::PLANS[$id][3]??($id==='C171'?'Matching warehouse SKU':'Matching reorder item'),
            'effect'=>$effect,
            'actions'=>['propose','accept','reject'],'events'=>['request.review']];
    }

    // A specific shortage report and the unresolved requirement are different records.
    private static function shortage(string $id): string
    {
        $record=$id==='C171'?'p':'r';
        return "SELECT $record.id,$record.version,r.id requirement,p.id shortage,k.version kitVersion,j.version jobVersion,
                r.version reqVersion,p.version pickVersion,s.version shutdownVersion,k.kit_code||' / '||r.req_code||' / '||r.part_number code,
                r.part_number subject,r.required_qty quantity,r.unit
            FROM requirements r JOIN picks p ON p.requirement_id=r.id AND p.kit_id=r.kit_id AND p.shutdown_id=r.shutdown_id
                JOIN kits k ON k.id=r.kit_id AND k.job_id=r.job_id AND k.shutdown_id=r.shutdown_id
                JOIN jobs j ON j.id=r.job_id AND j.shutdown_id=r.shutdown_id JOIN shutdowns s ON s.id=r.shutdown_id
            WHERE r.status='shortage' AND r.picked_qty=0 AND r.returned_qty=0 AND r.required_qty>0 AND r.unit='ea'
                AND p.action_type='shortage_log' AND p.is_voided=0 AND p.substitution_id IS NULL
                AND p.quantity=r.required_qty AND p.unit=r.unit AND k.status IN ('open','picking')
                AND s.status IN ('planning','kitting') AND j.status IN ('planned','kitting')
                AND r.is_demo=0 AND p.is_demo=0 AND k.is_demo=0 AND j.is_demo=0 AND s.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM picks o WHERE o.requirement_id=r.id AND o.is_voided=0 AND o.id<>p.id)
                AND NOT EXISTS (SELECT 1 FROM substitutions u WHERE u.requirement_id=r.id AND u.status IN ('pending','approved'))";
    }

    // Filter the picker to current, identifiable source lines. The domain readers
    // check the complete joins and the approved facts again at every decision.
    private static function source(string $id): string
    {
        return match($id) {
            'C171','C375'=>self::shortage($id),
            'C021'=>"SELECT id,version,sku code,unit_label unit,stock_qty_tenths stock FROM supplies
                WHERE active=1 AND stock_qty_tenths>=0 AND is_demo=0",
            'C037'=>"SELECT CAST(p.id AS TEXT) id,p.version,j.job_code||' / '||p.sku code,p.unit,p.qty_required-p.qty_picked quantity
                FROM pick_lines p JOIN estimates e ON e.id=p.estimate_id AND e.job_id=p.job_id
                JOIN jobs j ON j.id=p.job_id AND j.accepted_estimate_id=e.id
                WHERE p.status='pending' AND p.is_demo=0 AND e.is_demo=0 AND j.is_demo=0 AND e.status='accepted'
                AND j.status IN ('accepted','scheduled','in_progress') AND p.qty_required>p.qty_picked AND p.qty_picked>=0",
            'C049'=>"SELECT l.id,o.id recordId,l.id related,o.version,o.order_code||' / '||l.profile_name||' / '||
                    l.cut_length_mm||' mm / '||l.colour_name code,l.colour_name colour,l.unit,l.sheet_count quantity
                FROM orders o JOIN order_lines l ON l.order_id=o.id AND l.job_id=o.job_id
                JOIN quotes q ON q.id=o.quote_id AND q.job_id=o.job_id
                WHERE l.line_type='sheet_group' AND l.unit='sheet' AND l.sheet_count>0 AND l.cut_length_mm>0
                    AND o.status='draft' AND q.status='accepted' AND o.is_demo=0 AND q.is_demo=0 AND l.is_demo=0",
            'C074'=>"SELECT p.id,p.version,p.part_number code,p.unit_label unit,p.quantity,a.version approvalVersion
                FROM parts p JOIN estimates e ON e.id=p.estimate_id AND e.vehicle_id=p.vehicle_id
                JOIN approvals a ON a.id=e.approval_id AND a.vehicle_id=p.vehicle_id
                WHERE p.status='needed' AND p.supplier_order_ref='' AND p.ordered_date='' AND p.received_date=''
                    AND e.status='active' AND a.status='approved' AND p.is_demo=0 AND e.is_demo=0 AND a.is_demo=0",
            'C126'=>"SELECT o.id,c.id recordId,o.id related,c.version,b.build_code||' / '||c.sku code,'each' unit,
                    o.qty-(c.qty_on_hand-c.qty_reserved) quantity,o.version optionVersion
                FROM components c JOIN options o ON o.component_id=c.id AND o.component_sku_snapshot=c.sku COLLATE BINARY
                JOIN builds b ON b.id=o.build_id AND b.customer_id=o.customer_id
                WHERE c.status='active' AND o.shortage_status='shortage_ordered' AND o.supplier_po_ref=''
                    AND b.status IN ('spec_draft','awaiting_approval') AND c.qty_on_order=0 AND c.qty_on_hand>=c.qty_reserved
                    AND c.qty_reserved>=0 AND o.qty>c.qty_on_hand-c.qty_reserved AND c.is_demo=0 AND o.is_demo=0 AND b.is_demo=0",
            'C129'=>"SELECT p.id,p.version,p.po_code||' / '||t.isbn_normalized code,'each' unit,p.qty_ordered quantity
                FROM purchase_lines p JOIN titles t ON t.id=p.title_id WHERE p.status='draft' AND p.qty_received=0
                    AND p.qty_ordered>0 AND t.status='active' AND t.is_demo=0 AND p.is_demo=0",
            'C190'=>"SELECT p.id,p.version,t.tank_code||' / '||p.part_number code,p.unit,p.quantity FROM parts p
                JOIN tanks t ON t.id=p.tank_id AND t.site_id=p.site_id
                WHERE p.status='requested' AND coalesce(p.installed_date,'')='' AND coalesce(p.cancelled_at,'')=''
                    AND t.status='active' AND p.is_demo=0 AND t.is_demo=0",
            'C295'=>"SELECT a.id,s.id recordId,a.id related,s.version,s.stocktake_code||' / '||a.asset_code code,
                    a.quantity,a.unit,a.version assetVersion FROM stocktakes s
                JOIN assets a ON a.location_id=s.location_id JOIN locations l ON l.id=s.location_id
                JOIN settings z ON z.default_site_name=l.site_name COLLATE BINARY
                WHERE s.status='closed' AND s.closed_at<>'' AND s.missing_assets_count>0 AND a.status='missing'
                    AND a.quantity=1 AND l.status='active' AND s.is_internal=0 AND a.is_internal=0
                    AND l.is_internal=0 AND s.is_demo=0 AND a.is_demo=0 AND l.is_demo=0
                    AND NOT EXISTS (SELECT 1 FROM stocktakes t WHERE t.location_id=l.id AND t.id<>s.id
                        AND t.is_demo=0 AND (t.status='open' OR (t.status='closed' AND t.closed_at>=s.closed_at)))",
            'C328'=>"SELECT c.id,c.version,coalesce(nullif(c.model_number,''),c.id) code,'each' unit,1 quantity
                FROM components c JOIN caravans v ON v.id=c.caravan_id WHERE c.condition_status='replace_recommended'
                    AND v.status='active' AND c.is_demo=0 AND v.is_demo=0",
            'C349'=>"SELECT length(f.id)||'-'||f.id||r.id id,f.id recordId,r.id related,f.version,s.shift_ref||' / '||r.id code,
                    r.version recipeVersion,'g' unit,(f.forecast_portions-f.loaded_portions-f.transferred_in_portions)*r.grams_per_portion quantity
                FROM forecasts f JOIN recipes r ON r.menu_item_id=f.menu_item_id JOIN shifts s ON s.id=f.shift_id
                WHERE s.status IN ('planned','prepping') AND f.forecast_portions>f.loaded_portions+f.transferred_in_portions
                    AND r.grams_per_portion>0 AND f.is_demo=0 AND r.is_demo=0 AND s.is_demo=0",
            'C398'=>"SELECT c.id,f.id recordId,c.id related,f.version,f.fabric_code||' / '||c.commission_code code,'m' unit,
                    f.metres_in_stock_tenths stock,c.version commissionVersion FROM fabrics f JOIN commissions c ON c.fabric_id=f.id
                WHERE f.status='active' AND c.status='cutting_frozen' AND c.cutting_sheet_frozen_date<>''
                    AND c.frozen_measurement_id<>'' AND f.metres_in_stock_tenths>=0 AND f.is_demo=0 AND c.is_demo=0",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
    }

    private static function destination(string $id,array $from): array
    {
        if ($id==='C171') {
            return ["SELECT s.id,s.version,s.sku_code code,s.uom unit FROM skus s WHERE s.is_demo=0 AND s.status='active'
                AND s.uom IN ('ea','each') AND NOT EXISTS (SELECT 1 FROM lines l LEFT JOIN orders o ON o.id=l.order_id
                  WHERE l.sku_id=s.id AND l.is_demo=0 AND (o.id IS NULL OR o.status NOT IN ('cancelled','completed')))",[]];
        }
        $sql="SELECT i.id,i.version,i.item_code code,i.base_unit unit,i.reorder_point_qty threshold,i.default_reorder_qty reorder
            FROM items i WHERE i.status='active' AND i.is_demo=0 AND i.is_internal=0
            AND NOT EXISTS (SELECT 1 FROM lines l LEFT JOIN baskets b ON b.id=l.basket_id
                LEFT JOIN supplier_orders o ON o.order_code=l.supplier_order_code AND o.basket_id=b.id AND o.supplier_id=l.supplier_id
                WHERE l.item_id=i.id AND (b.id IS NULL OR b.status='draft' OR o.status IN ('issued','acknowledged')
                OR (b.status<>'cancelled' AND (o.id IS NULL OR l.is_locked<>1 OR o.status NOT IN ('received','cancelled')))))";
        if ($id==='C375') return [$sql." AND i.base_unit IN ('ea','each')",[]];
        $sql.=' AND i.base_unit=? COLLATE BINARY';
        $args=[$from['unit']];
        if ($id==='C021') {
            $sql.=' AND i.reorder_point_qty*10>CAST(? AS INTEGER) AND i.default_reorder_qty>0';
            $args[]=$from['stock'];
        }
        return [$sql,$args];
    }

    /** Keep source names, client data, prices, supplier details and free text out of picker responses. */
    public static function rows(PDO $db,string $id,bool $source,string $key,bool $exact=false,?array $from=null): array
    {
        PolicyFailure::check(isset(self::PLANS[$id]) && ($source || $from!==null),'missing_mapping',409);
        if (isset(ProductionInbox::PLANS[$id])) {
            [$sql,$args]=ProductionInbox::choices($id,$source?null:$from);
        } elseif (isset(TraceInbox::PLANS[$id])) {
            [$sql,$args]=TraceInbox::choices($id,$source?null:$from);
            $sql="SELECT * FROM ($sql) WHERE quantity>0";
        } else {
            [$sql,$args]=$source?[self::source($id),[]]:self::destination($id,$from);
        }
        $q=$db->prepare("SELECT * FROM ($sql) WHERE length(trim(code)) BETWEEN 1 AND 100 AND version>0
            AND length(id) BETWEEN 1 AND 100 AND id".($exact?'=? LIMIT 2':'>? ORDER BY id LIMIT 51'));
        $q->execute([...$args,$key]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if ($exact) {
            PolicyFailure::check(count($rows)===1 && $rows[0]['id']===$key,'mapping_changed',409);
            return $rows[0];
        }
        return array_map(static function(array $row) use ($source,$id) {
            $label=match(true) {
                isset(ProductionInbox::PLANS[$id])=>ProductionInbox::label($row),
                !$source && $id==='C021'=>'Reorder '.$row['reorder'].' '.$row['unit'].' below '.$row['threshold'],
                !$source && !isset(TraceInbox::PLANS[$id])=>$row['unit'],
                isset($row['stock'])=>'In stock '.($row['stock']/10).' '.$row['unit'],
                default=>$row['quantity'].' '.$row['unit'],
            };
            return ['id'=>$row['id'],'code'=>$row['code'],'label'=>$label,'version'=>$row['version']];
        },$rows);
    }

    public static function context(array $p,array $c): array
    {
        $id=$p['recipe'];
        PolicyFailure::check(isset(self::PLANS[$id],$p['suite']['adapters'][$id]) && ($p[self::consent($id)]??null)===true
            && $p['confirmedSite']===$c['source_site'] && $c['source_site']===$c['destination_site'],'suite_review_required');
        $from=$p['map']['source'];
        $to=$p['map']['destination'];
        $c['record']=$from['recordId']??$from['id'];
        $c['unit']=$from['unit']??$to['unit'];
        // The owner confirms this period and any outside supply. The persisted
        // ledger grant is verified again for each operation by RequestInbox.
        $c['grants'][]='ledger';
        $c+=['item_resolved'=>true,'unit_resolved'=>true,'single_site'=>true,'period_open'=>true];
        if (isset(ProductionInbox::PLANS[$id])) return ProductionInbox::context($p,$c);
        if (isset(TraceInbox::PLANS[$id])) return TraceInbox::context($p,$c);
        $alias=in_array($id,['C171','C375'],true) && $from['unit']==='ea' && $to['unit']==='each';
        PolicyFailure::check($alias || $from['unit']===$to['unit'],'unit_mismatch',409);
        if ($id==='C171' || $id==='C375') {
            $c['local']['part_ref']=['authority'=>$c['destination_install'],'value'=>$to['id'],'revision'=>$to['version']];
            $c['local_revisions']['part_ref']=$to['version'];
            $c['mapped_subject']=$from['subject'];
            $c['no_open_supply']=true;
            $c['approved_each_alias']=$alias;
            return $c;
        }
        $qty=$id==='C021'?$to['reorder']:($from['quantity']??null);
        if ($id==='C398') {
            $cut=$p['approvedCutTenths']??null;
            PolicyFailure::check(is_int($cut) && $cut>$from['stock'] && $cut<=99999999
                && ($cut-$from['stock'])%10===0,'approved_cut_required',409);
            $qty=intdiv($cut-$from['stock'],10);
        }
        $c['reference_key']=MiningContract::epoch();
        $c['sourcing_approval']=array_intersect_key($c,array_flip(['route','source_install','destination_install',
            'source_business','source_site','record','version','unit']))+['quantity'=>$qty,'item'=>$to['id'],
            'item_version'=>$to['version'],'revision'=>$p['revision'],'active'=>true,'outside_orders_checked'=>true,
            'related'=>$from['related']??null]+match($id) {
                'C049'=>['colour'=>$from['colour']],
                'C295'=>['missing_confirmed'=>true,'asset_version'=>$from['assetVersion']],
                'C328'=>['replacement_approved'=>true],
                'C398'=>['approved_cut_tenths'=>$p['approvedCutTenths'],'commission_version'=>$from['commissionVersion']],
                default=>[],
            };
        return $c;
    }

    public function project(array $p,array $c,string $op,?string &$receipt=null): array
    {
        $id=$p['recipe'];
        if (isset(ProductionInbox::PLANS[$id])) {
            return (new ProductionInbox($this->native))->project($p,$c,$op,$receipt);
        }
        if (isset(TraceInbox::PLANS[$id])) {
            return (new TraceEvidence($this->native))->read($id,$op,$c,$c['permitted_fields']);
        }
        if ($id==='C171' || $id==='C375') {
            $facts=(new MiningSupplyReader($this->native))->read($id,$op,$c,$c['permitted_fields']);
            $bound=(new RequestBindings())->bind($c,$facts);
            foreach ($bound['alias_bindings'] as $key=>$binding) $facts[$key]=$binding['value'];
            return $facts;
        }

        // Bind every reviewed supply fact, including the sealed roof quote,
        // linked asset or frozen measurement revision, to the original preview.
        if (isset($p['supplyProof'])) $c['expected_digest']=$p['supplyProof'];
        $verified=(new SourcingReader($this->native))->read($id,$op,$c,$c['permitted_fields']);
        $receipt=$verified['digest'];
        return $verified['fields'];
    }
}
