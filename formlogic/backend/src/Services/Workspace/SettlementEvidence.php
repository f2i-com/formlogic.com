<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/**
 * Finance evidence only. The caller must be a trusted host holding fresh field,
 * period, mapping and review decisions. No guest-supplied policy or command.
 */
final class SettlementEvidence extends ReviewedReader
{
    private const PLANS=[
        'C014'=>"SELECT m.site_id, m.component_id, i.unit, f.currency,
            (SELECT SUM(x.on_hire_delta) FROM movements x JOIN dispatches y ON y.id=x.dispatch_id AND y.site_id=x.site_id
                WHERE x.site_id=m.site_id AND x.component_id=m.component_id AND x.effective_date<=:period
                AND x.is_reversed=0 AND x.is_demo=0 AND y.is_demo=0 AND y.status='posted' AND x.movement_type IN ('dispatch','return')) quantity
            FROM movements m JOIN dispatches d ON d.id=m.dispatch_id AND d.site_id=m.site_id
            JOIN components i ON i.id=m.component_id JOIN sites s ON s.id=m.site_id CROSS JOIN settings f
            WHERE m.id=:record AND d.version=:version AND m.is_reversed=0 AND m.movement_type IN ('dispatch','return')
            AND d.status='posted' AND i.status='active' AND s.status='active'
            AND m.is_demo=0 AND d.is_demo=0 AND i.is_demo=0 AND s.is_demo=0 AND m.effective_date<=:period
            AND NOT EXISTS (SELECT 1 FROM movements z WHERE z.site_id=m.site_id AND z.component_id=m.component_id
                AND z.is_reversed=0 AND z.is_demo=0 AND z.movement_type IN ('dispatch','return') AND z.effective_date<=:period
                AND (z.effective_date,z.created_at,z.id)>(m.effective_date,m.created_at,m.id))",

        'C044'=>"SELECT b.id awarded_bid_ref, p.id package_ref, f.currency,
            (SELECT SUM(x.amount_cents) FROM prices x JOIN scope_items i ON i.id=x.scope_item_id
                WHERE i.package_id=p.id AND x.bid_id=b.id AND x.is_demo=0 AND i.is_demo=0) amount_minor
            FROM bids b JOIN packages p ON p.id=b.package_id AND p.awarded_bid_id=b.id CROSS JOIN settings f
            WHERE b.id=:record AND b.version=:version AND b.status='awarded' AND p.status='awarded'
            AND p.awarded_date<>'' AND b.is_demo=0 AND p.is_demo=0
            AND NOT EXISTS (SELECT 1 FROM scope_items i LEFT JOIN prices x ON i.id=x.scope_item_id AND x.bid_id=b.id
                WHERE i.package_id=p.id AND (i.is_demo<>0 OR x.id IS NULL OR x.is_demo<>0
                    OR x.price_status<>'priced' OR x.amount_cents IS NULL OR x.amount_cents<0))
            AND NOT EXISTS (SELECT 1 FROM exclusions e WHERE e.bid_id=b.id AND e.status<>'waived')",

        'C045'=>"SELECT d.id docket_ref, p.id pour_id, d.delivered_m3_x100 volume_qty, 'm3' unit, f.currency
            FROM dockets d JOIN pours p ON p.id=d.pour_id CROSS JOIN settings f
            WHERE d.id=:record AND d.version=:version AND d.status='verified' AND p.status='completed'
            AND d.supplier_norm<>'' AND d.docket_number_norm<>'' AND d.is_demo=0 AND p.is_demo=0
            AND (SELECT COUNT(*) FROM dockets x WHERE x.supplier_norm=d.supplier_norm
                AND x.docket_number_norm=d.docket_number_norm AND x.status<>'voided')=1
            AND NOT EXISTS (SELECT 1 FROM returns r WHERE r.pour_id=p.id AND r.status<>'voided')
            AND NOT EXISTS (SELECT 1 FROM dockets x WHERE x.pour_id=p.id AND x.status='disputed')",

        'C067'=>"SELECT c.id claim_ref, d.id consignment_ref, f.currency,
            (SELECT SUM(t.claimed_value_cents) FROM discrepancies t WHERE t.claim_id=c.id AND t.status='active')-
            (SELECT COALESCE(SUM(CASE WHEN r.recovery_type='replacement_dispatch' THEN r.stock_value_cents
                ELSE r.cash_amount_cents END),0) FROM recoveries r WHERE r.claim_id=c.id AND r.status='recorded') loss_minor
            FROM claims c JOIN deliveries d ON d.id=c.delivery_id CROSS JOIN settings f
            WHERE c.id=:record AND c.version=:version AND c.status IN ('lodged','offer_received') AND c.lodged_date<>''
            AND c.is_demo=0 AND d.is_demo=0 AND d.status='claim_raised'
            AND NOT EXISTS (SELECT 1 FROM discrepancies t WHERE t.claim_id=c.id AND t.status='active'
                AND (t.is_demo<>0 OR t.delivery_id<>d.id OR t.claimed_value_cents<>t.discrepant_qty*t.unit_value_cents))
            AND NOT EXISTS (SELECT 1 FROM recoveries r WHERE r.claim_id=c.id AND r.status='recorded' AND r.is_demo<>0)
            AND NOT EXISTS (SELECT 1 FROM evidence e WHERE e.claim_id=c.id AND e.required_flag=1 AND e.status NOT IN ('uploaded','verified'))",

        'C073'=>"SELECT v.id vehicle_ref, e.id estimate_ref, e.line_total_cents amount_minor, f.currency
            FROM estimates e JOIN approvals p ON p.id=e.approval_id AND p.vehicle_id=e.vehicle_id AND p.approval_type=e.quote_scope
            JOIN vehicles v ON v.id=e.vehicle_id CROSS JOIN settings f
            WHERE e.id=:record AND e.version=:version AND e.status='active' AND p.status='approved'
            AND p.decided_date<>'' AND v.status IN ('approved','in_repair') AND e.is_demo=0 AND p.is_demo=0 AND v.is_demo=0
            AND p.approved_cents=p.requested_cents AND e.line_total_cents=p.approved_cents
            AND (SELECT COUNT(*) FROM estimates x WHERE x.approval_id=p.id AND x.status='active')=1",

        'C100'=>"SELECT p.property_id property_ref, p.id pack_ref, l.charge_cents amount_minor, f.currency
            FROM losses l JOIN packs p ON p.id=l.pack_id AND p.property_id=l.property_id AND p.owner_user_id=l.owner_user_id
            JOIN properties h ON h.id=p.property_id AND h.owner_user_id=p.owner_user_id CROSS JOIN settings f
            WHERE l.id=:record AND p.version=:version AND p.status='reconciled' AND p.reconciled_at<>''
            AND l.status='charged' AND l.is_demo=0 AND p.is_demo=0 AND h.is_demo=0 AND h.status='active'
            AND l.charge_cents=l.qty_lost*l.unit_replacement_cents AND p.loss_charges_cents=l.charge_cents
            AND (SELECT COUNT(*) FROM losses x WHERE x.pack_id=p.id AND x.status='charged')=1",

        'C111'=>"SELECT o.id order_ref, o.account_id account_ref, b.id product_ref, a.quantity_bags quantity, 'bag' unit, f.currency
            FROM orders o JOIN allocations a ON a.order_id=o.id AND a.account_id=o.account_id JOIN accounts h ON h.id=o.account_id
            JOIN bags b ON b.id=a.bag_id AND b.roast_id=a.roast_id CROSS JOIN settings f
            WHERE o.id=:record AND o.version=:version AND o.status IN ('dispatched','delivered') AND o.dispatched_at<>''
            AND a.status='dispatched' AND b.status='packed' AND h.status='active'
            AND o.is_demo=0 AND a.is_demo=0 AND h.is_demo=0 AND b.is_demo=0
            AND a.bag_weight_grams=b.bag_weight_grams AND a.quantity_bags<=b.quantity_packed
            AND a.total_grams=a.quantity_bags*a.bag_weight_grams
            AND (SELECT COUNT(*) FROM allocations x WHERE x.order_id=o.id AND x.status<>'cancelled')=1",

        'C125'=>"SELECT s.id sale_ref, s.item_id, s.seller_proceeds_cents amount_minor, s.gross_sale_cents, f.currency
            FROM sales s JOIN items i ON i.id=s.item_id AND i.consignor_id=s.consignor_id CROSS JOIN settings f
            WHERE s.id=:record AND s.version=:version AND s.status='completed' AND s.settlement_id=''
            AND i.status='sold' AND i.is_demo=0 AND s.is_demo=0 AND s.seller_proceeds_cents<=s.gross_sale_cents
            AND NOT EXISTS (SELECT 1 FROM returns r WHERE r.sale_id=s.id)",

        'C235'=>"SELECT w.id award_ref, w.round_id round_ref, w.approved_cents amount_minor, f.currency
            FROM awards w JOIN rounds r ON r.id=w.round_id JOIN applications a ON a.id=w.application_id
                AND a.round_id=r.id AND a.applicant_id=w.applicant_id CROSS JOIN app_settings f
            WHERE w.id=:record AND w.version=:version AND w.status='approved' AND a.status='approved'
            AND r.status IN ('decided','closed') AND a.eligibility_confirmed=1 AND a.is_demo=0 AND w.is_demo=0 AND r.is_demo=0
            AND w.approved_cents<=a.requested_cents AND w.approved_cents<=r.max_grant_cents
            AND r.budget_cents>=(SELECT SUM(x.approved_cents) FROM awards x WHERE x.round_id=r.id AND x.status='approved')
            AND NOT EXISTS (SELECT 1 FROM conflicts x WHERE x.application_id=a.id AND x.status IN ('declared','confirmed'))",

        'C355'=>"SELECT o.id order_ref, f.currency, o.total_inc_gst_cents-
            (SELECT COALESCE(SUM(p.amount_cents),0) FROM payments p WHERE p.order_id=o.id AND p.status='recorded') amount_minor
            FROM orders o CROSS JOIN settings f WHERE o.id=:record AND o.version=:version AND o.is_demo=0
            AND o.status IN ('ordered','in_production','arrived_in_studio','in_fittings','ready_for_collection')
            AND o.subtotal_cents=o.locked_retail_price_cents+o.rush_fee_cents+o.alterations_allowance_cents
            AND o.total_inc_gst_cents=o.subtotal_cents+o.gst_cents
            AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.order_id=o.id AND p.status='recorded'
                AND (p.client_id<>o.client_id OR p.is_demo<>0 OR p.amount_cents<=0))",

        'C357'=>"SELECT p.id part_ref, r.id revision_ref, s.total_unit_cost_cents unit_cost_minor, f.currency
            FROM snapshots s JOIN revisions r ON r.id=s.revision_id AND r.product_id=s.product_id
            JOIN products p ON p.id=s.product_id CROSS JOIN settings f
            WHERE s.id=:record AND r.version=:version AND r.status='released' AND r.released_at<>'' AND s.approved_by<>''
            AND p.status='active' AND p.output_unit='kg' AND p.batch_size_milli=1000 AND p.updated_at<=s.created_at
            AND r.released_at<=s.created_at AND s.is_demo=0 AND r.is_demo=0 AND p.is_demo=0
            AND s.total_unit_cost_cents=s.material_cost_cents+s.packaging_cost_cents+s.labour_cost_cents+s.overhead_cost_cents",
    ];

    public function read(string $id,string $op,array $c,array $fields): array
    {
        $route=$this->verifyContext($id,$op,$c,$fields);
        PolicyFailure::check(isset(self::PLANS[$id]),'settlement_unavailable',409);
        PolicyFailure::check(($c['currency']??null)==='AUD','currency_mismatch',409);
        PolicyFailure::check(is_string($c['period']??null) && preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D',$c['period'],$day)
            && checkdate((int)$day[2],(int)$day[3],(int)$day[1]),'missing_mapping',409);
        if ($id==='C111') PolicyFailure::check(($c['account_scoped']??false)===true);
        PolicyFailure::check(is_string($c['purpose']??null) && $c['purpose']!=='' && is_int($c['expires_at']??null) && $c['expires_at']>time());
        $args=['record'=>$c['record'],'version'=>$c['version']];
        if ($id==='C014') $args['period']=$c['period'];
        $row=$this->snapshot($c['source_install'],static fn(PDO $db)=>self::one($db,self::PLANS[$id],$args));
        PolicyFailure::check($row['currency']==='AUD','currency_mismatch',409);
        $local=$this->receiver($id,$c,$row);
        $private=in_array('private',$route['policies'],true);
        $source=$bindings=[];
        foreach ($fields as $key) {
            if (isset($local[$key])) {
                $bindings[$key]=['origin'=>'local','class'=>'document'];
                continue;
            }
            $value=$row[$key]??null;
            if (str_ends_with($key,'_ref')) {
                $value=self::reference($c,$key,$value);
                $type=$private?['class'=>'alias','as_alias'=>true]:['class'=>'document'];
            } elseif (str_ends_with($key,'_minor')) {
                PolicyFailure::check(is_int($value) && $value>0,'invalid_amount',409);
                $type=['class'=>'amount','currency'=>'AUD','scale'=>2];
            } elseif ($key==='currency') {
                $type=['class'=>'currency','values'=>['AUD']];
            } elseif ($key==='unit') {
                PolicyFailure::check($value===($c['unit']??null),'unit_mismatch',409);
                $type=['class'=>'unit','values'=>[$value]];
            } elseif (in_array($key,['quantity','volume_qty'],true)) {
                PolicyFailure::check(is_int($value) && $value>0,'invalid_quantity',409);
                $scale=$key==='volume_qty'?2:0;
                $type=['class'=>'quantity','scale'=>$scale,'unit'=>$row['unit']];
                $value=$scale?sprintf('%d.%02d',intdiv($value,100),$value%100):(string)$value;
            } else {
                throw new PolicyFailure('invalid_contract',422);
            }
            $source[$key]=$value;
            $bindings[$key]=['origin'=>'source']+$type;
        }
        $contract=FieldContract::fromDesign($route,RouteCatalogue::types(),$bindings,$fields);
        $projection=RoutePolicy::project($contract,$op,$c,$fields,$source,$local);
        $digest=hash('sha256',json_encode([$id,$c['source_install'],$c['source_project'],$c['destination_install'],
            $c['destination_project'],$c['source_business'],$c['source_site'],$c['period'],$c['originator'],$c['finance_reviewer'],
            $c['purpose'],$c['expires_at'],$c['bound_owner']??null,$c['record'],$c['version'],$row,$projection],JSON_THROW_ON_ERROR));
        if ($op==='propose') return ['digest'=>$digest];
        PolicyFailure::check(($c['approval']['by']??null)===$c['finance_reviewer'] && ($c['manual_finance_approval']??false)===true
            && ($c['approval']['digest']??null)===$digest,'finance_approval_required',409);
        return $projection['source'];
    }

    /** Destination-local authority is checked on both proposal and review. */
    private function receiver(string $id,array $c,array $row): array
    {
        return $this->snapshot($c['destination_install'],static function(PDO $db) use ($id,$c,$row) {
            $settings=in_array($id,['C100','C111'],true)?'app_settings':'settings';
            self::one($db,"SELECT 1 FROM $settings WHERE currency='AUD'",[],'currency_mismatch');
            $local=[];
            if ($id==='C014') {
                $p=$local['package_ref']=self::mapping($c,'package_ref');
                $t=$local['period_ref']=self::mapping($c,'period_ref');
                PolicyFailure::check(($c['bound_site']??null)===$row['site_id'] && ($c['bound_component']??null)===$row['component_id']
                    && $c['period']===$t['value'],'missing_mapping',409);
                self::one($db,"SELECT 1 FROM packages p JOIN contracts j ON j.id=p.contract_id JOIN claims q ON q.contract_id=j.id
                    WHERE p.id=? AND p.version=? AND q.period_end_date=? AND q.version=? AND q.status='submitted'
                    AND p.status='active' AND j.status='active' AND p.is_demo=0 AND j.is_demo=0 AND q.is_demo=0",
                    [$p['value'],$p['revision'],$t['value'],$t['revision']],'missing_mapping');
            } elseif ($id==='C045') {
                $p=$local['contract_ref']=self::mapping($c,'contract_ref');
                PolicyFailure::check(($c['bound_pour']??null)===$row['pour_id'],'missing_mapping',409);
                self::one($db,"SELECT id FROM contracts WHERE id=? AND version=? AND status='active' AND is_demo=0",
                    [$p['value'],$p['revision']],'missing_mapping');
            } elseif ($id==='C100') {
                $p=$local['property_ref']=self::mapping($c,'property_ref');
                PolicyFailure::check(($c['bound_property']??null)===$row['property_ref'],'missing_mapping',409);
                self::one($db,"SELECT p.id FROM properties p JOIN owners h ON p.owner_id=h.id
                    WHERE p.id=? AND p.version=? AND h.id=? AND p.status='active' AND h.status='active' AND p.is_demo=0 AND h.is_demo=0",
                    [$p['value'],$p['revision'],$c['bound_owner']??null],'missing_mapping');
            } elseif ($id==='C125') {
                $p=$local['work_ref']=self::mapping($c,'work_ref');
                PolicyFailure::check(($c['bound_item']??null)===$row['item_id'],'missing_mapping',409);
                self::one($db,"SELECT w.id FROM works w JOIN sales s ON s.work_id=w.id AND s.artist_id=w.artist_id
                    JOIN placements g ON g.id=s.placement_id AND g.work_id=w.id AND g.artist_id=w.artist_id AND g.exhibition_id=s.exhibition_id
                    WHERE g.status='active' AND g.offering_status='sold' AND g.is_demo=0 AND w.id=? AND w.version=? AND w.status='sold' AND w.work_type='original' AND s.status IN ('sold','collected')
                    AND w.is_demo=0 AND s.is_demo=0 AND s.gross_price_cents=? AND s.net_artist_cents=?",
                    [$p['value'],$p['revision'],$row['gross_sale_cents'],$row['amount_minor']],'missing_mapping');
            }
            return $local;
        });
    }

    private static function reference(array $c,string $key,mixed $id): string
    {
        $binding=$c['alias_bindings'][$key]??null;
        PolicyFailure::check(is_string($id) && $id!=='' && is_array($binding)
            && ($binding['subject']??null)===$key.':'.$id && ($binding['active']??false)===true
            && is_int($binding['expires_at']??null) && $binding['expires_at']>time()
            && is_string($binding['value']??null) && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{21,127}$/D',$binding['value'])===1,
            'missing_mapping',409);
        foreach (['purpose','source_install','destination_install','source_business','source_site'] as $scope) {
            PolicyFailure::check(isset($c[$scope]) && ($binding[$scope]??null)===$c[$scope],'missing_mapping',409);
        }
        return self::alias($c,$key,$key.':'.$id);
    }
}
