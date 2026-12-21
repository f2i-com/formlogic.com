<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/**
 * Reviewed purchase candidates. A verified decision binds both records, units
 * and quantity. Never accepts a guest request or creates a basket or order.
 */
final class SourcingReader extends ReviewedReader
{
    use PrivateSourcing;

    private const SOURCES = [
        'C021'=>'FL-011','C037'=>'FL-020','C049'=>'FL-027','C074'=>'FL-044','C126'=>'FL-085',
        'C129'=>'FL-087','C190'=>'FL-139','C295'=>'FL-243','C328'=>'FL-046','C349'=>'FL-079','C398'=>'FL-160',
    ];

    public function read(string $id,string $operation,array $context,array $selected): array
    {
        $restricted=isset(self::PRIVATE_SOURCES[$id]);
        PolicyFailure::check($restricted || isset(self::SOURCES[$id]),'unknown_contract',422);
        $entry=$this->verifyContext($id,$operation,$context,$selected);
        if ($operation==='review') PolicyFailure::check(is_string($context['expected_digest']??null),'stale_preview',409);
        PolicyFailure::check($entry['source']===(self::PRIVATE_SOURCES[$id]??self::SOURCES[$id]) && $entry['destination']==='FL-249'
            && $entry['destination_hint']==='lines' && $entry['policies']===($restricted?['private','ledger']:['ledger'])
            && $entry['mode']==='Propose');
        $approval=$context['sourcing_approval']??null;
        PolicyFailure::check(($context['single_site']??false)===true && is_string($context['reference_key']??null)
            && strlen($context['reference_key'])>=32 && is_array($approval) && ($approval['active']??false)===true
            && is_int($approval['revision']??null) && $approval['revision']>0
            && is_int($approval['quantity']??null) && $approval['quantity']>0 && $approval['quantity']<=99999999
            && ($approval['outside_orders_checked']??false)===true
            && is_string($approval['item']??null) && $approval['item']!=='' && is_int($approval['item_version']??null)
            && $approval['item_version']>0,'sourcing_approval_required',409);
        foreach (['route','source_install','destination_install','source_business','source_site','record','version','unit'] as $key) {
            PolicyFailure::check(($approval[$key]??null)===$context[$key],'stale_mapping',409);
        }
        if ($restricted) {
            PolicyFailure::check(($context['aggregates_safe']??false)===true && ($approval['purpose']??null)===$context['purpose']
                && ($approval['expires_at']??null)===$context['expires_at']
                && ($approval['reviewer']??null)===$context['reviewer']
                && ($approval['release_actor']??null)===$context['release_actor']
                && $context['reviewer']!==$context['release_actor'],'scope_changed',409);
        }
        $item=$this->snapshot($context['destination_install'],static function(PDO $db) use ($approval): array {
            $item=self::one($db,"SELECT id,version,base_unit,reorder_point_qty,default_reorder_qty FROM items
                WHERE id=? AND status='active' AND is_internal=0 AND is_demo=0",[$approval['item']]);
            PolicyFailure::check($item['version']===$approval['item_version'],'stale_mapping',409);
            PolicyFailure::check($item['base_unit']===$approval['unit'],'unit_mismatch',409);
            // A locked line is already purchasing. Refuse unresolved, anonymous and draft lines too.
            $prior=self::one($db,"SELECT COUNT(*) n FROM lines l LEFT JOIN baskets b ON b.id=l.basket_id
                LEFT JOIN supplier_orders o ON o.order_code=l.supplier_order_code AND o.basket_id=b.id AND o.supplier_id=l.supplier_id
                WHERE l.item_id=? AND (b.id IS NULL OR b.status='draft' OR o.status IN ('issued','acknowledged')
                OR (b.status<>'cancelled' AND (o.id IS NULL OR l.is_locked<>1 OR o.status NOT IN ('received','cancelled'))))",
                [$item['id']]);
            PolicyFailure::check($prior['n']===0,'unresolved_supply',409);
            return $item;
        });
        $source=$this->snapshot($context['source_install'],static fn(PDO $db)=>$restricted
            ? self::privateSource($db,$id,$approval) : self::source($db,$id,$approval,$item));
        PolicyFailure::check($source['version']===$context['version'],'stale_record',409);
        PolicyFailure::check($source['unit']===$approval['unit'],'unit_mismatch',409);
        PolicyFailure::check($source['quantity']===$approval['quantity'],'demand_changed',409);
        $refs=$source['refs'];
        $keys=[];
        $values=[];
        $token=static fn(string $field,string $subject)=>hash_hmac('sha256',MiningContract::canonical([
            $id,$context['source_business'],$context['source_site'],$context['source_install'],$context['destination_install'],
            $approval['revision'],$field,$subject]),$context['reference_key']);
        foreach ($selected as $field) {
            if ($restricted && isset($refs[$field])) {
                $keys[$field]=['origin'=>'source','class'=>'alias','as_alias'=>true];
                $values[$field]=self::alias($context,$field,(string)$refs[$field]);
            } elseif ($id==='C226' && $field==='belt_size') {
                $keys[$field]=['origin'=>'source','class'=>'aggregate','values'=>['00','0','1','2','3','4','5','6','7']];
                $values[$field]=$source['belt_size'];
            } elseif (isset($refs[$field])) {
                $keys[$field]=['origin'=>'source','class'=>$field==='build_ref'?'document':'item'];
                $values[$field]=$token($field,(string)$refs[$field]);
            } elseif ($field==='isbn_no') {
                $keys[$field]=['origin'=>'source','class'=>'item'];
                $values[$field]=$source['isbn'];
            } elseif ($field==='unit') {
                $keys[$field]=['origin'=>'source','class'=>'unit','values'=>[$approval['unit']]];
                $values[$field]=$approval['unit'];
            } elseif (in_array($field,['quantity','shortage_qty','length_qty'],true)) {
                $keys[$field]=['origin'=>'source','class'=>$restricted?'aggregate':'quantity','unit'=>$approval['unit'],'scale'=>0];
                $values[$field]=(string)$source['quantity'];
            } else {
                throw new PolicyFailure('unknown_field',422);
            }
        }
        $definition=FieldContract::fromDesign($entry,RouteCatalogue::types(),$keys,$selected);
        $fields=RoutePolicy::project($definition,$operation,$context,$selected,$values)['source'];
        $digest=$token('review',MiningContract::canonical([$context['record'],$source,$item,$approval,$fields]));
        if (array_key_exists('expected_digest',$context)) {
            PolicyFailure::check($context['expected_digest']===$digest,'stale_preview',409);
        }
        return ['route'=>$id,'fields'=>$fields,'digest'=>$digest,'command'=>null];
    }

    /** Read only the reviewed fact, never a contact, note, cost, address or price. */
    private static function source(PDO $db,string $id,array $a,array $item): array
    {
        $ref=$a['record'];
        $related=$a['related']??null;
        $row=match($id) {
            'C021'=>self::one($db,"SELECT version,unit_label unit,stock_qty_tenths stock FROM supplies
                WHERE id=? AND active=1 AND stock_qty_tenths>=0 AND is_demo=0",[$ref]),
            'C037'=>self::one($db,"SELECT p.version,p.unit,p.qty_required-p.qty_picked quantity,p.sku,e.id estimate
                FROM pick_lines p JOIN estimates e ON e.id=p.estimate_id AND e.job_id=p.job_id
                JOIN jobs j ON j.id=p.job_id AND j.accepted_estimate_id=e.id
                WHERE p.id=? AND p.is_demo=0 AND e.is_demo=0 AND j.is_demo=0 AND p.status='pending'
                AND j.status IN ('accepted','scheduled','in_progress') AND e.status='accepted'
                AND p.qty_required>p.qty_picked AND p.qty_picked>=0 AND p.sku<>''",[$ref]),
            'C049'=>self::one($db,"SELECT o.version,l.id sheet,l.unit,l.sheet_count quantity,l.colour_name,l.profile_name,l.gauge_bmt,
                l.cut_length_mm,q.snapshot_json,q.snapshot_seal_hash FROM orders o JOIN jobs j ON j.id=o.job_id
                JOIN quotes q ON q.id=o.quote_id AND q.job_id=j.id AND q.id=j.accepted_quote_id
                JOIN order_lines l ON l.order_id=o.id AND l.job_id=o.job_id
                WHERE o.id=? AND l.id=? AND l.line_type='sheet_group' AND l.unit='sheet' AND l.sheet_count>0
                AND l.quantity_hundredths=l.sheet_count*100 AND l.total_lineal_mm=l.cut_length_mm*l.sheet_count
                AND l.cut_length_mm>0 AND l.colour_name=o.order_colour_name COLLATE BINARY
                AND o.accepted_quote_colour_name=q.primary_colour_name COLLATE BINARY
                AND j.status='accepted' AND o.status='draft' AND q.status='accepted' AND q.accepted_at<>''
                AND o.is_demo=0 AND j.is_demo=0 AND q.is_demo=0 AND l.is_demo=0",[$ref,$related]),
            'C074'=>self::one($db,"SELECT p.version,p.unit_label unit,p.quantity,p.part_number,a.id approval,a.version av
                FROM parts p JOIN vehicles v ON v.id=p.vehicle_id JOIN stages s ON s.id=p.stage_id AND s.vehicle_id=v.id
                JOIN estimates e ON e.id=p.estimate_id AND e.vehicle_id=v.id JOIN approvals a ON a.id=e.approval_id AND a.vehicle_id=v.id
                WHERE p.id=? AND p.status='needed' AND p.supplier_order_ref='' AND p.ordered_date='' AND p.received_date=''
                AND s.status='pending' AND v.status IN ('approved','in_repair') AND e.status='active'
                AND e.line_type='part_'||p.part_type AND e.quantity=p.quantity AND e.unit_label=p.unit_label COLLATE BINARY
                AND a.status='approved' AND a.approved_cents>=a.requested_cents AND a.decided_date<>''
                AND p.is_demo=0 AND v.is_demo=0 AND e.is_demo=0 AND a.is_demo=0 AND s.is_demo=0",[$ref]),
            'C126'=>self::one($db,"SELECT c.version,'each' unit,o.qty-(c.qty_on_hand-c.qty_reserved) quantity,b.id build,o.version ov
                FROM components c JOIN options o ON o.component_id=c.id AND o.component_sku_snapshot=c.sku COLLATE BINARY
                JOIN builds b ON b.id=o.build_id AND b.customer_id=o.customer_id
                WHERE c.id=? AND o.id=? AND c.status='active' AND o.shortage_status='shortage_ordered'
                AND o.supplier_po_ref='' AND b.status IN ('spec_draft','awaiting_approval')
                AND c.qty_on_order=0 AND c.qty_on_hand>=c.qty_reserved AND c.qty_reserved>=0 AND o.qty>c.qty_on_hand-c.qty_reserved
                AND c.is_demo=0 AND o.is_demo=0 AND b.is_demo=0 AND NOT EXISTS
                  (SELECT 1 FROM reservations r WHERE r.option_id=o.id AND r.status IN ('reserved','fitted'))",[$ref,$related]),
            'C129'=>self::one($db,"SELECT p.version,p.title_id,t.isbn_normalized isbn,p.qty_ordered quantity,'each' unit
                FROM purchase_lines p JOIN titles t ON t.id=p.title_id JOIN suppliers s ON s.id=p.supplier_id
                WHERE p.id=? AND p.status='draft' AND p.qty_received=0 AND t.status='active' AND s.status='active'
                AND t.is_demo=0 AND p.is_demo=0 AND s.is_demo=0 AND NOT EXISTS
                    (SELECT 1 FROM purchase_lines l WHERE l.title_id=t.id AND l.id<>p.id
                     AND l.status IN ('draft','ordered','partially_received'))",[$ref]),
            'C190'=>self::one($db,"SELECT p.version,p.unit,p.quantity,p.tank_id,p.part_number FROM parts p
                JOIN tanks t ON t.id=p.tank_id AND t.site_id=p.site_id JOIN sites s ON s.id=p.site_id
                WHERE p.id=? AND p.status='requested' AND coalesce(p.installed_date,'')='' AND coalesce(p.cancelled_at,'')=''
                AND t.status='active' AND s.status='active' AND p.is_demo=0 AND t.is_demo=0 AND s.is_demo=0",[$ref]),
            'C295'=>self::one($db,"SELECT s.version,a.id asset,a.quantity,a.unit,a.version asset_version,l.site_name
                FROM stocktakes s JOIN locations l ON l.id=s.location_id JOIN assets a ON a.location_id=l.id
                WHERE s.id=? AND a.id=? AND s.status='closed' AND s.closed_at<>'' AND s.missing_assets_count>0
                AND s.missing_assets_count=s.expected_assets_count-s.counted_assets_count AND a.status='missing'
                AND s.counted_assets_count=(SELECT COUNT(DISTINCT z.asset_id) FROM counts z WHERE z.stocktake_id=s.id AND z.is_demo=0)
                AND a.quantity=1 AND l.status='active' AND l.site_name=? COLLATE BINARY
                AND s.is_internal=0 AND a.is_internal=0 AND l.is_internal=0 AND s.is_demo=0 AND a.is_demo=0 AND l.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM counts c WHERE c.asset_id=a.id AND (c.stocktake_id=s.id OR c.last_scanned_at>=s.closed_at))
                AND NOT EXISTS (SELECT 1 FROM stocktakes t WHERE t.location_id=l.id AND t.id<>s.id
                    AND t.is_demo=0 AND (t.status='open' OR (t.status='closed' AND t.closed_at>=s.closed_at)))",[$ref,$related,$a['source_site']]),
            'C328'=>self::one($db,"SELECT c.version,c.model_number,c.caravan_id FROM components c JOIN caravans v ON v.id=c.caravan_id
                WHERE c.id=? AND c.condition_status='replace_recommended' AND v.status='active' AND c.is_demo=0 AND v.is_demo=0",[$ref]),
            'C349'=>self::one($db,"SELECT f.version,r.id ingredient,r.version recipe_version,'g' unit,
                (f.forecast_portions-f.loaded_portions-f.transferred_in_portions)*r.grams_per_portion quantity,s.id shift,s.pitch_id
                FROM forecasts f JOIN recipes r ON r.menu_item_id=f.menu_item_id JOIN shifts s ON s.id=f.shift_id
                JOIN menu_items m ON m.id=r.menu_item_id JOIN pitches p ON p.id=s.pitch_id JOIN trucks t ON t.id=s.truck_id
                WHERE f.id=? AND r.id=? AND s.status IN ('planned','prepping') AND m.status='active'
                AND t.status='active' AND p.status='active' AND f.forecast_portions>f.loaded_portions+f.transferred_in_portions
                AND r.grams_per_portion>0 AND f.loaded_portions>=0 AND f.transferred_in_portions>=0
                AND f.is_demo=0 AND r.is_demo=0 AND m.is_demo=0 AND p.is_demo=0 AND s.is_demo=0 AND t.is_demo=0",[$ref,$related]),
            'C398'=>self::one($db,"SELECT f.version,f.metres_in_stock_tenths stock,c.version commission_version
                FROM fabrics f JOIN commissions c ON c.fabric_id=f.id JOIN measurements m ON m.id=c.frozen_measurement_id
                AND m.client_id=c.client_id AND m.commission_id=c.id
                WHERE f.id=? AND c.id=? AND f.status='active' AND m.is_frozen=1 AND m.is_demo=0
                AND c.status='cutting_frozen' AND c.cutting_sheet_frozen_date<>'' AND c.frozen_measurement_id<>''
                AND f.metres_in_stock_tenths>=0 AND f.is_demo=0 AND c.is_demo=0",[$ref,$related]),
            default=>throw new PolicyFailure('unknown_contract',422),
        };
        if ($id==='C021') {
            PolicyFailure::check($row['stock']<$item['reorder_point_qty']*10,'covered',409);
            $row['quantity']=$item['default_reorder_qty'];
        } elseif ($id==='C049') {
            PolicyFailure::check(hash('sha256',$row['snapshot_json'])===$row['snapshot_seal_hash']
                && ($a['colour']??null)===$row['colour_name'],'quote_changed',409);
            unset($row['snapshot_json']);
        } elseif ($id==='C129') {
            PolicyFailure::check((bool)preg_match('/^(?:[0-9]{9}[0-9X]|[0-9]{13})$/D',$row['isbn']),'isbn_required',409);
        } elseif ($id==='C295') {
            PolicyFailure::check(($a['asset_version']??null)===$row['asset_version'] && ($a['missing_confirmed']??false)===true,
                'missing_confirmation',409);
        } elseif ($id==='C328') {
            PolicyFailure::check(($a['replacement_approved']??false)===true,'missing_confirmation',409);
            $row+=['unit'=>'each','quantity'=>1];
        } elseif ($id==='C398') {
            $required=$a['approved_cut_tenths']??null;
            PolicyFailure::check(is_int($required) && $required>0 && $required<=99999999 && $required>$row['stock']
                && ($a['commission_version']??null)===$row['commission_version'] && ($required-$row['stock'])%10===0,
                'approved_cut_required',409);
            $row+=['unit'=>'m','quantity'=>intdiv($required-$row['stock'],10)];
        }
        $row['refs']=match($id) {
            'C021'=>['product_ref'=>$ref],
            'C037'=>['component_ref'=>$row['sku']],
            'C049'=>['sheet_ref'=>$row['sheet']],
            'C074'=>['part_ref'=>$ref],
            'C328'=>['component_ref'=>$ref],
            'C126'=>['build_ref'=>$row['build'],'component_ref'=>$ref],
            'C129'=>['title_ref'=>$row['title_id']],
            'C190'=>['tank_ref'=>$row['tank_id'],'part_ref'=>$ref],
            'C295'=>['product_ref'=>$row['asset']],
            'C349'=>['ingredient_ref'=>$row['ingredient']],
            'C398'=>['fabric_ref'=>$ref],
            default=>throw new PolicyFailure('unknown_contract',422),
        };
        return $row;
    }
}
