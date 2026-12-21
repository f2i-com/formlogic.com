<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use PDO;

/** A trace review links matching existing receipts, batches or pending transfers.
 * TraceEvidence independently rechecks the original records and conservation rules. */
final class TraceInbox
{
    public const PLANS=[
        'C110'=>['FL-073','FL-094','Roasted coffee bag run','Released output'],
        'C115'=>['FL-077','FL-094','Collected single-item box','Draft shipment line'],
        'C144'=>['FL-102','FL-094','Graded fruit receipt','Received lot'],
        'C147'=>['FL-105','FL-094','Single-harvest honey batch','Received lot'],
        'C149'=>['FL-107','FL-094','Packed egg lot and grade','Released carton packs'],
        'C150'=>['FL-108','FL-094','Posted vineyard load','Received lot'],
        'C173'=>['FL-122','FL-094','Issued metal receipt','Received lot'],
        'C369'=>['FL-110','FL-094','Dispatched closed bale','Received lot'],
        'C378'=>['FL-124','FL-094','Harvested compost batch','Received lot'],
        'C114'=>['FL-076','FL-098','Planned market load','Pending bin transfer'],
        'C324'=>['FL-037','FL-098','Reconciled exchange','Pending bin transfer'],
        'C364'=>['FL-102','FL-098','Allocated harvest bin','Pending bin transfer'],
    ];

    public const PACKS=[
        'FL-037'=>['fl-037-pallet-crate-exchange','settings','business_name','e9307ceb3fc35181f979493a357df83df8fff7e71dd77f6352d656847c757d44'],
        'FL-076'=>['fl-076-market-stall-sales','settings','stall_name','715209fe4024bdf030e3c4ee2e10224345f4ac991eec4dc50d54bb93dc645727'],
        'FL-077'=>['fl-077-csa-box-orders','settings','farm_name','6d645e5b9699ff14b301400b3f4876ef9b7c99511810dee1a3f3445fe5c49142'],
        'FL-094'=>['fl-094-product-batch-traceability','app_settings','producer_name','47ac7d23a5191b5973e3df1e19ea604211c71706a12d566886f6c047981289dc'],
        'FL-102'=>['fl-102-orchard-picking-bin-traceability','app_settings','orchard_name','05c741c9294d200c7085d3708a0fb42e5178356ff105041a8400b1942b17758a'],
        'FL-105'=>['fl-105-beekeeping-apiary-honey','settings','business_name','6a49488865de9e08e85e783ab83e392625261ecc9024366b7792ab44bc649d22'],
        'FL-107'=>['fl-107-farm-gate-egg-sales','settings','farm_name','51b681fbb50c15100abc51edb41d5e34fc680efa1686ac7c6080ccf85e3047d3'],
        'FL-108'=>['fl-108-vineyard-harvest-winery','settings','winery_name','d26fa775b570f99c6641a652d5a2059b8d61a0fb7934ad3c34976bc3a3146bdc'],
        'FL-110'=>['fl-110-shearing-shed-bales','settings','shed_name','4e9a07e6f68748b68b448ad9042c814591001179ec52445e071c41a48fe3bfae'],
        'FL-122'=>['fl-122-scrap-metal-purchasing','app_settings','yard_name','a66f1a912e960828e46b43bd3c398190cd468c178ce154893c5ed82ccd846b25'],
        'FL-124'=>['fl-124-community-compost-tracking','settings','hub_name','c6730967ba89959f61c3cc87fa1ed4a14285bb016242e9c3d51f3a297c3c0bf9'],
    ];

    // The source selector binds the exact record and each local subject used
    // to construct the aliases. Free text and business contacts stay local.
    private static function source(string $id): string
    {
        return match($id) {
            'C110'=>"SELECT b.id,b.version,b.pack_code code,b.roast_id roast_ref,r.lot_id lot_ref,b.total_grams quantity,'g' unit
                FROM bags b JOIN roasts r ON r.id=b.roast_id WHERE b.status='packed' AND r.status IN ('packing','closed')
                AND b.is_demo=0 AND r.is_demo=0 AND b.total_grams=b.quantity_packed*b.bag_weight_grams",
            'C115'=>"SELECT b.id,b.version,b.box_code code,b.id box_ref,b.harvest_id harvest_ref,c.id product_ref,
                    b.packed_weight_grams quantity,'g' unit FROM boxes b JOIN harvests h ON h.id=b.harvest_id
                JOIN contents c ON c.harvest_id=h.id WHERE b.fulfilment_status='collected_by_subscriber'
                AND b.collected_at<>'' AND b.donated_at='' AND b.substitution_notes='' AND h.status='closed'
                AND b.is_demo=0 AND h.is_demo=0 AND c.is_demo=0 AND c.unit_label='g'
                AND (SELECT COUNT(*) FROM contents x WHERE x.harvest_id=h.id)=1",
            'C144'=>"SELECT r.id,r.version,r.receipt_code code,r.bin_id bin_ref,r.block_id block_ref,r.net_weight_g quantity,
                    p.pick_date harvestDate,'g' unit FROM receipts r JOIN picks p ON p.id=r.pick_id
                WHERE r.status='active' AND p.status='received' AND r.is_demo=0 AND p.is_demo=0",
            'C147'=>"SELECT b.id,b.version,b.batch_code code,b.id batch_ref,h.id harvest_ref,b.extracted_weight_g quantity,'g' unit
                FROM batches b JOIN harvests h ON h.batch_id=b.id AND h.site_id=b.primary_site_id
                WHERE b.status IN ('released','depleted') AND b.released_date<>'' AND h.status='extracted'
                AND b.is_demo=0 AND h.is_demo=0 AND (SELECT COUNT(*) FROM harvests x WHERE x.batch_id=b.id)=1",
            'C149'=>"SELECT t.id,c.version,t.pack_lot_code||' / '||g.grade_code||' / '||t.pack_size||' eggs' code,
                    t.id batch_ref,t.cartons_packed quantity,'carton' unit,g.grade_code grade,t.packed_date day
                FROM cartons t JOIN collections c ON c.id=t.collection_id AND c.flock_id=t.flock_id JOIN grades g ON g.id=t.grade_id
                WHERE t.status='packed' AND c.status='reconciled' AND t.is_demo=0 AND g.is_demo=0 AND c.is_demo=0
                  AND g.updated_at<=t.created_at AND t.pack_size IN (6,12,18,30)",
            'C150'=>"SELECT l.id,l.version,l.load_ref code,l.id load_ref,l.block_id block_ref,l.net_weight_kg quantity,'kg' unit
                FROM loads l JOIN weights w ON w.id=l.active_weight_id AND w.load_id=l.id WHERE l.status='posted'
                AND l.posted_at<>'' AND l.quality_grade<>'reject' AND w.reading_status='active' AND w.is_flagged=0
                AND l.is_demo=0 AND w.is_demo=0",
            'C173'=>"SELECT r.id,r.version,r.receipt_code code,r.id receipt_ref,r.grade_id grade_ref,r.net_kg quantity,'kg' unit
                FROM receipts r JOIN grades g ON g.id=r.grade_id AND g.grade_code=r.grade_code_snapshot
                WHERE r.status IN ('issued','paid') AND r.statement_issued_at<>'' AND r.is_demo=0 AND g.is_demo=0",
            'C369'=>"SELECT b.id,b.version,b.bale_number code,b.id bale_ref,b.closed_run_id run_ref,b.net_weight_grams quantity,'g' unit
                FROM bales b JOIN runs r ON r.id=b.closed_run_id JOIN dispatches d ON d.bale_id=b.id AND d.closing_run_id=r.id
                WHERE b.status='closed' AND d.status='dispatched' AND r.status='reconciled'
                AND b.is_demo=0 AND r.is_demo=0 AND d.is_demo=0",
            'C378'=>"SELECT b.id,b.version,b.batch_code code,b.id batch_ref,b.finished_output_grams quantity,'g' unit
                FROM batches b WHERE b.stage IN ('ready','depleted') AND b.ready_date<>'' AND b.is_demo=0",
            'C114'=>"SELECT l.id,l.version,m.market_ref||' / '||l.sku_snapshot code,m.id market_ref,l.product_id product_ref,
                    l.loaded_qty quantity,l.unit_snapshot unit,l.sku_snapshot sku FROM loads l JOIN markets m ON m.id=l.market_id
                JOIN products p ON p.id=l.product_id WHERE m.status='planned' AND p.status='active'
                AND l.is_demo=0 AND m.is_demo=0 AND p.is_demo=0 AND l.sku_snapshot=p.sku AND l.unit_snapshot=p.unit
                AND l.returned_to_store_qty=0 AND l.wasted_qty=0 AND l.donated_or_sampled_qty=0",
            'C324'=>"SELECT m.id,d.version,d.docket_number||' / '||c.container_code code,m.container_id container_ref,
                    m.net_delta quantity,m.unit_label unit FROM movements m JOIN dockets d ON d.id=m.docket_id AND d.account_id=m.account_id
                JOIN containers c ON c.id=m.container_id AND c.unit_label=m.unit_label WHERE d.docket_type='exchange'
                AND d.status='reconciled' AND d.reconciled_at<>'' AND m.is_demo=0 AND d.is_demo=0 AND c.is_demo=0
                AND m.is_reversal=0 AND m.returned_unusable_qty=0 AND m.written_off_qty=0",
            'C364'=>"SELECT b.id,b.version,b.bin_code code,b.id bin_ref,b.current_block_id block_ref,1 quantity,'bin' unit
                FROM bins b JOIN picks p ON p.bin_id=b.id AND p.block_id=b.current_block_id AND p.crew_id=b.current_crew_id
                WHERE b.status='allocated' AND p.status='picked' AND b.is_demo=0 AND p.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM receipts x WHERE x.pick_id=p.id AND x.status='active')",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
    }

    private static function destination(string $id,array $from): array
    {
        $qty=$from['quantity'];
        PolicyFailure::check(is_int($qty) && $qty>0 && $qty<=intdiv(PHP_INT_MAX,1000),'invalid_quantity',409);
        if (self::PLANS[$id][1]==='FL-098') {
            $sql="SELECT t.id,t.version,t.transfer_number||' / '||s.sku_code||' / '||a.bin_code||' to '||b.bin_code code,
                    a.id bin,a.version binVersion,b.id receivingBin,b.version receivingVersion,s.id sku,s.version skuVersion,
                    t.requested_qty quantity,s.uom unit FROM transfers t JOIN skus s ON s.id=t.sku_id
                JOIN bins a ON a.id=t.from_bin_id JOIN bins b ON b.id=t.to_bin_id
                WHERE t.status='pending' AND t.transferred_qty=0 AND a.id<>b.id AND s.status='active'
                    AND a.status='active' AND b.status='active' AND t.is_demo=0 AND a.is_demo=0 AND b.is_demo=0 AND s.is_demo=0
                    AND t.requested_qty=? AND s.uom=? COLLATE BINARY";
            $args=[$qty,$from['unit']];
            if ($id==='C114') {
                $sql.=' AND s.sku_code=? COLLATE BINARY';
                $args[]=$from['sku'];
            }
            return [$sql,$args];
        }
        // FL-094 stores all amounts in integer thousandths. This test is an
        // exact comparison, never a rounding or an inferred pack conversion.
        $sql=match($id) {
            'C110','C149'=>"SELECT o.id,o.version,r.run_code||' / '||o.batch_code code,r.id run,r.version runVersion,
                    o.qty_produced_mu/1000 quantity,o.unit FROM outputs o JOIN runs r ON r.id=o.run_id
                WHERE o.is_demo=0 AND r.is_demo=0 AND r.status='completed' AND o.status='released'
                    AND o.qty_produced_mu=? AND o.unit=? COLLATE BINARY",
            'C115'=>"SELECT l.id,s.version,s.shipment_code||' / '||o.batch_code code,s.id shipment,o.id output,
                    o.version outputVersion,l.qty_shipped_mu/1000 quantity,l.unit FROM shipment_lines l
                JOIN shipments s ON s.id=l.shipment_id JOIN outputs o ON o.id=l.output_id JOIN customers c ON c.id=s.customer_id
                WHERE l.status='active' AND s.status='draft' AND o.status='released' AND c.status='active'
                    AND l.is_demo=0 AND s.is_demo=0 AND o.is_demo=0 AND c.is_demo=0 AND l.unit=o.unit
                    AND l.qty_shipped_mu=? AND l.unit=? COLLATE BINARY",
            default=>"SELECT id,version,lot_code code,qty_received_mu/1000 quantity,unit FROM lots
                WHERE status='active' AND is_demo=0 AND qty_received_mu=? AND unit=? COLLATE BINARY",
        };
        return [$sql,[$qty*1000,$id==='C149'?'packs':$from['unit']]];
    }

    public static function choices(string $id,?array $from): array
    {
        return $from===null?[self::source($id),[]]:self::destination($id,$from);
    }

    /** The business is locked by WorkspaceService. One existing receiving line
     * can correspond to one source release, even if two designs share that table. */
    public static function assertAvailable(PDO $db,array $p,string $key): void
    {
        $id=$p['recipe'];
        $group=match($id) {
            'C110','C149'=>['C110','C149'],
            'C115'=>['C115'],
            'C114','C324','C364'=>['C114','C324','C364'],
            default=>['C144','C147','C150','C173','C369','C378'],
        };
        $slots=implode(',',array_fill(0,count($group),'?'));
        $q=$db->prepare("SELECT l.id FROM workspace_links l JOIN workspace_mappings m
                ON m.link_id=l.id AND m.revision=l.revision
            WHERE l.business_id=? AND l.destination_id=? AND m.destination_ref=? AND l.recipe IN ($slots)
              AND (l.recipe<>? OR l.source_id<>? OR l.binding_key<>?)
              AND (l.status IN ('read','commands') OR EXISTS (
                  SELECT 1 FROM workspace_events e WHERE e.link_id=l.id AND e.status='reviewed'))
            LIMIT 1 FOR UPDATE");
        $q->execute([$p['source']['business'],$p['destination']['app'],$p['map']['destination']['id'],
            ...$group,$id,$p['source']['app'],$key]);
        PolicyFailure::check($q->fetchColumn()===false,'existing_trace_reference',409);
    }

    public static function context(array $p,array $c): array
    {
        $from=$p['map']['source'];
        $to=$p['map']['destination'];
        $id=$p['recipe'];
        PolicyFailure::check($from['quantity']===$to['quantity'] && is_int($from['quantity']) && $from['quantity']>0
            && ($id==='C149' ? $to['unit']==='packs' : $from['unit']===$to['unit']),'missing_mapping',409);
        if ($id==='C149') {
            PolicyFailure::check((bool)preg_match('/^[A-Za-z0-9_-]{1,24}$/D',$from['grade']),'invalid_field',422);
            $c['approved_codes']['grade_code']=[$from['grade']];
        }
        if ($id==='C324') {
            $c['local']['bin_ref']=['authority'=>$c['destination_install'],'revision'=>$to['binVersion'],'value'=>$to['bin']];
            $c['local_revisions']['bin_ref']=$to['binVersion'];
        }
        return (new RequestBindings())->bind($c,$from);
    }
}
