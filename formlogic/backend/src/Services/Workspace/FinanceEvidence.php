<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Evidence only. Authorised source selectors produce an exact, revision-bound
 * finance preview. Before release a named independent reviewer must attest that
 * same digest, job map and open accounting period. No payments or posting.
 */
final class FinanceEvidence extends ReviewedReader
{
    /** Source expressions are fixed in this service and never come from a pack or request.
     * The fifth element identifies the row or setting that explicitly owns the currency. */
    private const READS = [
        'C022'=>['visits','s.started_at, s.completed_at','s.version',"s.status='completed'",null],
        'C048'=>['allocations JOIN rolls r ON r.id=s.roll_id','r.material_id material_ref, s.allocated_length_mm length_qty',
            's.version',"s.status='cut' AND s.source_type='roll' AND s.cut_on<>'' AND r.is_demo=0",null],
        'C054'=>['assessments JOIN claims p ON p.id=s.claim_id','p.id claim_ref, s.certified_payable_cents approved_minor',
            'p.version',"p.status IN ('certified','paid') AND p.contract_id=s.contract_id AND p.is_demo=0",'settings'],
        'C057'=>['dockets','s.id docket_ref, s.tip_cost_cents fee_minor','s.version',"s.status='verified'",'settings'],
        'C119'=>['sales JOIN shifts h ON h.id=s.shift_id','s.gross_revenue_cents revenue_minor, h.service_date',
            's.version',"h.status='completed' AND h.is_demo=0 AND s.portions_sold*s.locked_unit_price_cents=s.gross_revenue_cents",'settings'],
        'C263'=>['entries','s.ticket_id ticket_ref, s.billable_minutes duration_min','s.version',
            "s.status='approved' AND s.is_internal=0 AND s.ticket_id<>''",null],
        'C276'=>['milestones','s.id milestone_ref, s.fee_cents budget_minor','s.version',
            "s.status='accepted' AND s.accepted_at<>'' AND s.is_internal=0 AND s.payment_status<>'void'",'settings'],
        'C294'=>['acceptances JOIN quotes q ON q.id=s.quote_id JOIN versions v ON v.id=s.version_id AND v.quote_id=q.id',
            'q.id quote_ref, v.id version_ref, s.subtotal_cents_snapshot net_minor, s.tax_cents_snapshot tax_minor',
            'q.version',"q.status='accepted' AND q.accepted_version_id=v.id AND q.accepted_package_id=s.package_id
                AND q.is_demo=0 AND v.is_demo=0 AND q.is_internal=0 AND v.is_internal=0 AND s.accepted_at<>''
                AND q.accepted_subtotal_cents=s.subtotal_cents_snapshot AND q.accepted_tax_cents=s.tax_cents_snapshot
                AND q.accepted_total_cents=s.total_cents_snapshot
                AND s.total_cents_snapshot=s.subtotal_cents_snapshot+s.tax_cents_snapshot",'settings'],
        'C309'=>['adjustments','s.id adjustment_ref, s.amount_cents amount_minor','1','s.voided=0','settings'],
        'C316'=>['prices JOIN bids b ON b.id=s.bid_id','b.id bid_ref, s.amount_cents amount_minor','b.version',
            "b.status='awarded' AND b.is_demo=0 AND s.price_status='priced'",'settings'],
        'C335'=>['expenses JOIN statements p ON p.id=s.statement_id','s.id expense_ref, s.amount_cents amount_minor',
            's.version',"s.status='posted' AND p.status IN ('issued','paid') AND p.owner_id=s.owner_id AND p.is_demo=0",'p.currency'],
        'C348'=>['sales JOIN markets m ON m.id=s.market_id','m.id market_ref, s.line_total_cents revenue_minor','m.version',
            "m.status='closed' AND s.status='recorded' AND m.is_demo=0 AND s.qty*s.unit_price_cents=s.line_total_cents",'settings'],
        'C352'=>['payouts','s.id payout_ref, s.net_payout_cents amount_minor','s.version',
            "s.status='paid' AND s.approved_by<>'' AND s.outstanding_cents=0 AND s.net_payout_cents=s.paid_cents",'settings'],
        'C365'=>['statements','s.id period_ref, s.subtotal_cents revenue_minor','s.version',
            "s.status IN ('issued','paid') AND s.reviewed_at<>'' AND s.waived_cents=0",'settings'],
        'C376'=>['sales','s.id sale_ref, s.revenue_cents revenue_minor','1',"s.status='posted'",'s.currency'],
        'C394'=>['credits','s.amount_cents credit_minor','s.version',
            "s.status='applied' AND s.amount_cents=(SELECT SUM(deposit_applied_cents) FROM sessions
                WHERE credit_id=s.id AND request_id=s.request_id AND currency=s.currency AND status='completed' AND is_demo=0)",'s.currency'],
        'C396'=>['redemptions','s.id redemption_ref, s.value_used_cents amount_minor','s.version',
            "s.entry_type='redemption' AND s.status='applied'",'settings'],
        'C422'=>['tickets','s.screening_id screening_ref, s.price_cents revenue_minor','s.version',
            "s.status='confirmed' AND s.payment_status='paid' AND s.paid_at<>'' AND COALESCE(s.refunded_at,'')=''",'settings'],
        'C446'=>['readings','s.vehicle_id vehicle_ref, s.delta_km distance_qty','s.version',
            "s.reading_type='return' AND s.is_internal=0 AND s.status='recorded' AND s.booking_id<>''
                AND s.delta_km=s.odometer_km-s.previous_odometer_km",null],
        'C450'=>['baskets','s.id basket_ref, s.total_landed_cents amount_minor','s.version',
            "s.status IN ('issued','completed') AND s.is_internal=0 AND s.issued_at<>''",'settings'],
    ];

    /** Protected amounts refer to a single selected snapshot. Nothing creates,
     * sends or modifies an FL-242 quote, package, option or acceptance. */
    private const QUOTES = [
        'C023'=>['extras JOIN services p ON p.id=s.service_id','s.property_id property_ref, p.service_code, CAST(s.quantity AS INTEGER) quantity, s.unit_label unit',
            's.version',"s.status='active' AND s.crew_verified_by<>'' AND p.active=1 AND p.is_demo=0
                AND s.unit_label=p.unit_label AND s.quantity=CAST(s.quantity AS INTEGER) AND s.quantity BETWEEN 1 AND 10000",null],
        'C029'=>['quotes','s.id quote_ref, s.property_id property_ref, s.total_inc_gst_cents price_minor','s.version',
            "s.status='accepted' AND s.accepted_at<>''",'settings'],
        'C050'=>['quotes JOIN jobs j ON j.id=s.job_id','s.id quote_ref, j.id roof_ref, s.total_cents price_minor',
            's.version',"s.status='accepted' AND j.accepted_quote_id=s.id AND s.accepted_at<>'' AND j.is_demo=0",'business_settings'],
        'C055'=>['quotes','s.move_id move_ref, s.id quote_ref, s.total_inc_gst_cents price_minor','s.version',
            "s.status='accepted'",'settings'],
        'C069'=>['approvals JOIN bookings b ON b.id=s.booking_id JOIN extras x ON x.id=s.extra_id',
            'b.vehicle_id vehicle_ref, x.id extra_ref, s.quoted_price_cents amount_minor','s.version',
            "s.status='approved' AND s.decided_at<>'' AND b.status<>'cancelled' AND b.is_demo=0 AND x.is_demo=0",'settings'],
        'C077'=>['quotes JOIN requests r ON r.id=s.request_id','r.caravan_id caravan_ref, s.id quote_ref, s.accessories_total_cents amount_minor',
            's.version',"s.status='approved' AND s.approved_at<>'' AND r.is_demo=0 AND r.status<>'cancelled'",'business_settings'],
        'C298'=>['decisions JOIN quotes q ON q.id=s.quote_id JOIN agreements a ON a.id=s.successor_agreement_id',
            's.agreement_id agreement_ref, s.id decision_ref, a.start_date effective_date','q.version',
            "s.outcome='accepted' AND q.status='accepted' AND q.agreement_id=s.agreement_id AND q.successor_agreement_id=a.id
            AND a.predecessor_agreement_id=s.agreement_id AND q.proposed_start_date=a.start_date AND a.status='active'
            AND s.is_internal=0 AND q.is_internal=0 AND a.is_internal=0 AND q.is_demo=0 AND a.is_demo=0",null],
        'C326'=>['offers','s.vehicle_id vehicle_ref, s.id offer_ref, s.offer_price_cents amount_minor',
            's.version',"s.status='accepted' AND s.trade_in_allowance_cents=0 AND s.finance_required=0",'settings'],
        'C354'=>['quotes','s.id quote_ref, s.locked_total_cents price_minor','s.version',
            "s.status='approved' AND s.approved_at<>''",'settings'],
        'C361'=>['prices','s.product_id product_ref, s.tier_id tier_ref, s.negotiated_unit_price_cents price_minor',
            's.version',"s.scope_type='tier' AND s.status='active' AND s.min_cartons=1 AND COALESCE(s.account_id,'')=''
                AND s.effective_from<=:today AND (COALESCE(s.effective_to,'')='' OR s.effective_to>=:today)",'app_settings'],
        'C393'=>['estimates','s.id estimate_ref, s.total_price_cents amount_minor','s.version',
            "s.status='approved' AND s.approved_date<>''",'s.currency'],
        'C426'=>['extras','s.brief_id brief_ref, s.id extra_ref, s.quoted_cents price_minor','s.version',
            "s.status='approved' AND s.approved_at<>''",'settings'],
        'C430'=>['orders','s.id order_ref, s.position_id position_ref, s.net_total_cents amount_minor','s.version',
            "s.status='confirmed' AND s.confirmed_at<>''",'settings'],
        'C436'=>['estimates','s.request_id request_ref, s.quoted_cents amount_minor','s.version',
            "s.status='approved' AND s.requires_approval=1 AND s.decided_at<>''",'app_settings'],
        'C439'=>['changes','s.project_id job_ref, s.id change_ref, s.fee_delta_cents amount_minor','s.version',
            "s.status='accepted' AND s.decided_at<>'' AND s.is_internal=0",'settings'],
    ];

    public function read(string $id, string $op, array $c, array $fields): array
    {
        $entry = $this->verifyContext($id,$op,$c,$fields);
        $quote = $entry['destination']==='FL-242';
        $plan = ($quote ? self::QUOTES : self::READS)[$id] ?? null;
        PolicyFailure::check($plan !== null,'measure_unavailable',409);
        $local = [];
        if ($quote) {
            PolicyFailure::check(($c['currency'] ?? null)==='AUD' && ($c['period'] ?? '')!=='','missing_mapping',409);
            $this->snapshot($c['destination_install'],static fn(PDO $db) => self::one($db,
                "SELECT 1 FROM settings WHERE currency='AUD'",[],'currency_mismatch'));
        } else {
            $mapping = self::mapping($c,'job_ref');
            PolicyFailure::check(($c['mapped_record'] ?? null) === $c['record'] && ($c['mapped_version'] ?? null) === $c['version']
                && ($c['currency'] ?? null) === 'AUD' && ($c['period'] ?? '') !== '','missing_mapping',409);
            $this->snapshot($c['destination_install'], static fn(PDO $db) => self::one($db,
                "SELECT j.id FROM jobs j CROSS JOIN settings f WHERE j.id=? AND j.version=? AND j.is_demo=0
                AND j.status='active' AND j.is_internal=0 AND f.currency='AUD'",[$mapping['value'],$mapping['revision']],'missing_mapping'));
            $local['job_ref']=$mapping;
        }
        $row = $this->snapshot($c['source_install'],static function(PDO $db) use ($plan,$c) {
            [$tables,$columns,$revision,$predicate,$currency] = $plan;
            $from = explode(' ',$tables,2);
            $tables = $from[0].' s '.($from[1] ?? '');
            if (in_array($currency,['settings','app_settings','business_settings'],true)) {
                $tables .= ' CROSS JOIN '.$currency.' f';
                $currency = 'f.currency';
            }
            if ($currency) $columns .= ', '.$currency.' currency';
            $args=['record'=>$c['record'],'version'=>$c['version']];
            if (str_contains($predicate,':today')) {
                PolicyFailure::check(in_array($c['zone'] ?? null,DateTimeZone::listIdentifiers(),true),'invalid_instant',409);
                $args['today']=(new DateTimeImmutable('now',new DateTimeZone($c['zone'])))->format('Y-m-d');
            }
            return self::one($db,"SELECT $columns FROM $tables WHERE s.is_demo=0 AND s.id=:record AND ($revision)=CAST(:version AS INTEGER)
                 AND ($predicate)",$args);
        });
        if ($id==='C022') $row = self::duration($row,$c);
        [$bindings,$source] = self::values($fields,$row,$c,$local);
        $contract = FieldContract::fromDesign($entry,RouteCatalogue::types(),$bindings,$fields);
        $projection = RoutePolicy::project($contract,$op,$c,$fields,$source,$local);
        if ($id==='C023') return $projection['source'];
        $digest = hash('sha256',json_encode([$id,$c['source_install'],$c['destination_install'],$c['source_business'],
            $c['source_site'],$c['record'],$c['version'],$c['period'],$c['originator'],$c['finance_reviewer'],$projection],
            JSON_THROW_ON_ERROR));
        if ($op==='propose') return ['digest'=>$digest]; // only a binding for the independent approval
        PolicyFailure::check(($c['approval']['digest'] ?? null)===$digest && ($c['approval']['by'] ?? null)===$c['finance_reviewer']
            && ($c['manual_finance_approval'] ?? false)===true, 'finance_approval_required',409);
        return $projection['source'];
    }

    private static function duration(array $row,array $c): array
    {
        $utc=new DateTimeZone('UTC');
        $fmt='Y-m-d\TH:i:s\Z';
        $start=DateTimeImmutable::createFromFormat('!'.$fmt,$row['started_at'] ?? '',$utc);
        $end=DateTimeImmutable::createFromFormat('!'.$fmt,$row['completed_at'] ?? '',$utc);
        PolicyFailure::check($start && $end && $start->format($fmt)===$row['started_at'] && $end->format($fmt)===$row['completed_at']
            && in_array($c['zone'] ?? null,DateTimeZone::listIdentifiers(),true),'invalid_instant',409);
        $seconds=$end->getTimestamp()-$start->getTimestamp();
        PolicyFailure::check($seconds>0 && $seconds%60===0,'invalid_duration',409);
        return ['duration_min'=>intdiv($seconds,60),'service_date'=>$start->setTimezone(new DateTimeZone($c['zone']))->format('Y-m-d')];
    }

    private static function values(array $fields,array $row,array $c,array $local): array
    {
        $bindings = $local ? ['job_ref'=>['class'=>'document','origin'=>'local']] : [];
        $source = [];
        if (in_array('currency',$fields,true)) {
            PolicyFailure::check(($row['currency'] ?? null)==='AUD','currency_mismatch',409);
        }
        foreach ($fields as $key) {
            if (isset($local[$key])) continue;
            $value = $row[$key] ?? null;
            if (str_ends_with($key,'_ref')) {
                $m=$c['alias_bindings'][$key] ?? [];
                PolicyFailure::check(($m['active'] ?? false)===true && ($m['expires_at'] ?? 0)>time()
                    && $value!==null && $value!=='' && ($m['subject'] ?? null)===$key.':'.$value
                    && preg_match('/^[a-zA-Z0-9_-]{22,128}$/D',$m['value'] ?? '')===1,'missing_mapping',409);
                foreach (['source_install','destination_install','source_site','source_business','purpose'] as $scope) {
                    PolicyFailure::check(isset($c[$scope]) && ($m[$scope] ?? null)===$c[$scope],'missing_mapping',409);
                }
                $def=['class'=>'document'];
                $value=$m['value'];
            } elseif (str_ends_with($key,'_minor')) {
                PolicyFailure::check(is_int($value) && ($key==='tax_minor' ? $value>=0 : $value>0),'invalid_amount',409);
                $def=['class'=>'amount','scale'=>2,'currency'=>'AUD'];
            } elseif ($key==='service_code') {
                $def=['class'=>'service','values'=>$c['approved_services'] ?? []];
            } elseif ($key==='quantity') {
                PolicyFailure::check(is_int($value) && $value>0 && in_array($row['unit'],['each','visit','hour'],true),'unit_mismatch',409);
                $def=['class'=>'quantity','unit'=>$row['unit'],'scale'=>0];
                $value=(string)$value;
            } elseif ($key==='unit') {
                $value=$row['unit'] ?? (isset($row['distance_qty'])?'km':'mm');
                $def=['class'=>'unit','values'=>[$value]];
            } elseif (str_ends_with($key,'_qty')) {
                PolicyFailure::check(is_int($value) && $value>0,'invalid_quantity',409);
                $value=(string)$value;
                $def=['class'=>'quantity','scale'=>0,'unit'=>$key==='distance_qty'?'km':'mm'];
            } else {
                $def=match ($key) {
                    'service_date','effective_date'=>['class'=>'date'],
                    'duration_min'=>['class'=>'duration','min'=>1,'max'=>1440],
                    'currency'=>['class'=>'currency','values'=>['AUD']],
                    default=>throw new PolicyFailure('unknown_contract',422),
                };
            }
            $bindings[$key]=$def+['origin'=>'source'];
            $source[$key]=$value;
        }
        return [$bindings,$source];
    }
}
