<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use PDO;

/** Closed set of owner-facing choices. Readers independently re-evaluate all
 * measures against the pinned guest schema. No amount enters a picker. */
final class FinanceChoices
{
    /** A released proposal must still be backed by the current accepted option. */
    public static function approvedSolar(): string
    {
        return "SELECT p.id,p.version,p.proposal_code code,p.id proposal_ref,o.id optionId,o.revision_number,o.spec_hash,
                o.panel_brand,o.panel_model,o.panel_watts,o.panel_count,o.system_kw_tenths,o.inverter_brand,o.inverter_model,
                o.inverter_kw_tenths,o.battery_brand,o.battery_model,o.battery_kwh_tenths,o.est_annual_kwh,o.gross_price_cents,
                o.stc_rebate_cents,o.gst_cents,o.net_payable_cents,o.warranty_years,s.version settingsVersion,
                a.id approvalId,a.version approvalVersion,a.approved_date day
                FROM proposals p JOIN options o ON o.id=p.option_id AND p.lead_id=o.lead_id
                JOIN approvals a ON a.proposal_id=p.id AND a.option_id=o.id AND a.lead_id=p.lead_id
                JOIN leads l ON l.id=p.lead_id JOIN settings s ON s.id=1 AND s.currency_code='AUD'
                WHERE p.status='approved' AND o.status='approved' AND a.status='active' AND a.approval_type='customer_acceptance'
                AND a.approved_date BETWEEN p.issued_date AND p.valid_until_date AND a.approver_name<>'' AND COALESCE(a.invalidated_at,'')=''
                AND p.option_revision_number=o.revision_number AND a.option_revision_number=o.revision_number
                AND p.option_spec_hash=o.spec_hash AND a.option_spec_hash=o.spec_hash AND o.net_payable_cents>0
                AND p.is_demo=0 AND o.is_demo=0 AND a.is_demo=0 AND l.is_demo=0";
    }

    private static function source(string $id): string
    {
        return match ($id) {
            'C003'=>"SELECT c.id,c.version,'Charge '||c.id code,c.booking_id FROM charges c
                JOIN bookings b ON b.id=c.booking_id WHERE c.charge_type='hire' AND c.status='paid' AND b.status='returned'
                AND c.amount_cents>0 AND c.is_demo=0 AND b.is_demo=0
                AND NOT EXISTS(SELECT 1 FROM charges x WHERE x.booking_id=b.id AND x.charge_type='hire_adjustment' AND x.status<>'voided')",
            'C034'=>"SELECT s.id,s.version,e.estimate_code||' / '||f.finish_code||' / '||s.id code,s.room_id room_ref,
                s.line_total_cents,s.finish_id,s.last_approved_snapshot_json,s.net_area_sqm,e.approved_version_no,
                f.finish_code,f.version finishVersion,e.version estimateVersion,t.version surfaceVersion,r.version roomVersion
                FROM selections s JOIN estimates e ON e.id=s.estimate_id JOIN finishes f ON f.id=s.finish_id
                JOIN rooms r ON r.id=s.room_id AND r.estimate_id=e.id JOIN surfaces t ON t.id=s.surface_id AND t.room_id=r.id
                JOIN settings a ON a.id=1 AND a.currency='AUD'
                WHERE e.status IN ('approved','in_progress','completed') AND e.approved_at<>'' AND e.approved_version_no>0
                AND s.approval_status='approved' AND s.approved_at<>'' AND s.approved_by<>'' AND s.line_total_cents>0
                AND s.net_area_sqm>0 AND s.net_area_sqm*4=CAST(s.net_area_sqm*4 AS INTEGER)
                AND f.active=1 AND t.status='active' AND t.area_unit='sqm' AND r.status='active' AND t.estimate_id=e.id
                AND s.is_demo=0 AND t.is_demo=0 AND e.is_demo=0 AND f.is_demo=0 AND r.is_demo=0",
            'C380'=>self::approvedSolar(),
            'C038'=>"SELECT e.id,e.revision_no version,e.estimate_code code,e.id estimate_ref,e.total_cents,e.summary_json,j.version jobVersion
                FROM estimates e JOIN jobs j ON j.id=e.job_id AND j.accepted_estimate_id=e.id JOIN settings s ON s.id=1
                WHERE e.status='accepted' AND e.accepted_at<>'' AND e.accepted_by_name<>''
                AND e.total_cents>0 AND j.status IN ('accepted','scheduled','in_progress','completed') AND s.currency='AUD' AND e.is_demo=0 AND j.is_demo=0",
            'C132'=>"SELECT p.id,p.version,p.plan_ref code,p.id plan_ref,g.id goods_ref,g.version goodVersion
                FROM plans p JOIN reservations r ON r.plan_id=p.id JOIN goods g ON g.id=r.good_id
                WHERE p.status='ready_for_collection' AND g.inventory_status='reserved' AND r.status='reserved'
                AND p.is_demo=0 AND r.is_demo=0 AND g.is_demo=0 AND p.total_cents>0 AND p.total_cents=(
                    SELECT SUM(CASE WHEN m.payment_type='refund' THEN -m.amount_cents WHEN m.payment_type IN ('deposit','instalment')
                    THEN m.amount_cents ELSE 0 END) FROM payments m WHERE m.plan_id=p.id AND m.status='recorded' AND m.is_demo=0)
                AND NOT EXISTS (SELECT 1 FROM releases x WHERE x.plan_id=p.id)
                AND (SELECT COUNT(*) FROM reservations a WHERE a.plan_id=p.id AND a.status='reserved')=1",
            'C163'=>"SELECT id,version,docket_number code,docket_number docket_ref,product_id subject,dispatch_date day
                FROM dockets WHERE status='issued' AND is_demo=0 AND net_kg>0 AND net_kg%100=0",
            'C166'=>"SELECT s.id,t.version,s.survey_code code,s.survey_code survey_ref,s.survey_code ref,s.pile_id subject,s.pile_id pile_ref,
                s.survey_date day,s.survey_kg kg,a.site_name site,s.period_id,p.version pile_version
                FROM surveys s JOIN piles p ON p.id=s.pile_id JOIN periods t ON t.id=s.period_id JOIN app_settings a ON a.id=1
                WHERE s.status='active' AND t.status='open' AND p.status='active' AND p.pile_type='stockpile'
                AND s.survey_date BETWEEN t.start_date AND t.end_date AND s.is_demo=0 AND p.is_demo=0 AND t.is_demo=0
                AND s.survey_kg>0 AND s.survey_kg%100=0",
            'C170'=>"SELECT a.id,a.version,a.claim_number code,a.claim_number claim_ref,a.contract_id subject,s.version settingsVersion
                FROM claims a JOIN settings s ON s.id=1 WHERE a.status='approved' AND a.approved_at<>'' AND a.is_demo=0 AND s.currency='AUD'",
            'C286'=>"SELECT a.id,e.version,a.approval_code code,a.job_id subject,a.timesheet_id period_ref,e.work_date day
                FROM approvals a JOIN entries e ON e.id=a.entry_id JOIN timesheets t ON t.id=a.timesheet_id AND e.timesheet_id=t.id
                WHERE a.decision='approved' AND e.status='approved' AND e.approved_at=a.created_at
                AND t.status IN ('approved','partially_approved') AND t.payout_status='unpaid'
                AND a.is_demo=0 AND e.is_demo=0 AND t.is_demo=0 AND a.is_internal=0 AND e.is_internal=0 AND t.is_internal=0",
            'C301'=>"SELECT o.id,o.version,o.offer_code code,i.base_unit unit,i.version itemVersion,o.valid_until
                FROM offers o JOIN items i ON i.id=o.item_id WHERE o.status='active' AND i.status='active'
                AND o.is_demo=0 AND o.is_internal=0 AND i.is_demo=0 AND i.is_internal=0",
            'C302'=>"SELECT substr(r.review_date,1,7)||'-'||j.profit_benchmark_tag id,max(r.version) version,
                substr(r.review_date,1,7)||' / '||j.profit_benchmark_tag code,count(*) jobs,
                sum(r.snapshot_actual_cost_cents) total_minor,j.profit_benchmark_tag service_code,
                date(r.review_date,'start of month') start,date(r.review_date,'start of month','+1 month') until,
                date(r.review_date,'start of month','+1 month','-1 day') lastDay
                FROM reviews r JOIN jobs j ON j.id=r.job_id WHERE j.status='completed' AND r.status='finalised'
                AND j.profit_benchmark_tag<>'' AND j.profit_benchmark_tag NOT GLOB '*[^a-zA-Z0-9_-]*'
                AND j.is_demo=0 AND r.is_demo=0 AND j.is_internal=0 AND r.is_internal=0
                GROUP BY substr(r.review_date,1,7),j.profit_benchmark_tag
                HAVING count(DISTINCT j.id)=count(*) AND count(*)>=2 AND sum(r.snapshot_actual_cost_cents)%count(*)=0",
            'C014'=>"SELECT m.id,d.version,d.docket_number||' / '||i.sku code,m.site_id site,m.component_id component,i.unit
                FROM movements m JOIN dispatches d ON d.id=m.dispatch_id AND d.site_id=m.site_id
                JOIN components i ON i.id=m.component_id WHERE m.is_reversed=0 AND m.movement_type IN ('dispatch','return')
                AND d.status='posted' AND i.status='active' AND m.is_demo=0 AND d.is_demo=0 AND i.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM movements z WHERE z.site_id=m.site_id AND z.component_id=m.component_id
                    AND z.is_reversed=0 AND z.is_demo=0 AND z.movement_type IN ('dispatch','return')
                    AND (z.effective_date,z.created_at,z.id)>(m.effective_date,m.created_at,m.id))",
            'C018'=>"SELECT id,version,contract_ref code,contract_ref,site_id site_ref,site_id subject,planned_end_date day
                FROM contracts WHERE status='installed' AND clash_flagged=0 AND is_demo=0",
            'C020'=>"SELECT id,version,rental_code code,id rental_ref,instrument_id instrument_ref,CAST(instrument_id AS TEXT) subject,
                term_end_date day FROM rentals WHERE status IN ('active','in_repair_with_loaner','in_repair_no_loaner') AND is_demo=0",
            'C022'=>"SELECT id,version,visit_ref code FROM visits WHERE status='completed' AND is_demo=0",
            'C029'=>"SELECT id,version,quote_number code,id quote_ref,property_id property_ref FROM quotes
                WHERE status='accepted' AND accepted_at<>'' AND is_demo=0",
            'C044'=>"SELECT b.id,b.version,b.bid_code code,b.id awarded_bid_ref,p.id package_ref
                FROM bids b JOIN packages p ON p.id=b.package_id AND p.awarded_bid_id=b.id
                WHERE b.status='awarded' AND p.status='awarded' AND b.is_demo=0 AND p.is_demo=0",
            'C045'=>"SELECT id,version,docket_number code,id docket_ref,pour_id pour,'m3' unit FROM dockets
                WHERE status='verified' AND is_demo=0",
            'C048'=>"SELECT a.id,a.version,a.allocation_code code,r.material_id material_ref FROM allocations a
                JOIN rolls r ON r.id=a.roll_id WHERE a.status='cut' AND a.source_type='roll' AND a.cut_on<>'' AND a.is_demo=0 AND r.is_demo=0",
            'C050'=>"SELECT q.id,q.version,q.quote_code code,q.id quote_ref,q.job_id roof_ref FROM quotes q
                JOIN jobs j ON j.accepted_quote_id=q.id AND j.id=q.job_id WHERE q.status='accepted' AND q.is_demo=0 AND j.is_demo=0",
            'C054'=>"SELECT a.id,c.version,a.assessment_code code,c.id claim_ref FROM assessments a
                JOIN claims c ON c.id=a.claim_id AND c.contract_id=a.contract_id
                WHERE c.status IN ('certified','paid') AND c.is_demo=0 AND a.is_demo=0",
            'C055'=>"SELECT id,version,quote_number code,id quote_ref,move_id move_ref FROM quotes WHERE status='accepted' AND is_demo=0",
            'C057'=>"SELECT id,version,docket_number code,id docket_ref FROM dockets WHERE status='verified' AND is_demo=0",
            'C067'=>"SELECT id,version,claim_code code,id claim_ref,delivery_id consignment_ref FROM claims
                WHERE status IN ('lodged','offer_received') AND lodged_date<>'' AND is_demo=0",
            'C069'=>"SELECT a.id,a.version,a.extra_code code,b.vehicle_id vehicle_ref,a.extra_id extra_ref
                FROM approvals a JOIN bookings b ON b.id=a.booking_id WHERE a.status='approved' AND a.decided_at<>''
                AND b.status<>'cancelled' AND a.is_demo=0 AND b.is_demo=0",
            'C073'=>"SELECT e.id,e.version,'Estimate '||e.id code,e.id estimate_ref,e.vehicle_id vehicle_ref
                FROM estimates e JOIN approvals a ON a.id=e.approval_id AND a.vehicle_id=e.vehicle_id
                WHERE a.status='approved' AND e.status='active' AND a.is_demo=0 AND e.is_demo=0",
            'C077'=>"SELECT q.id,q.version,q.quote_code code,q.id quote_ref,r.caravan_id caravan_ref
                FROM quotes q JOIN requests r ON r.id=q.request_id WHERE q.status='approved' AND q.approved_at<>''
                AND r.status<>'cancelled' AND q.is_demo=0 AND r.is_demo=0",
            'C084'=>"SELECT id,version,agreement_code code,id agreement_ref,unit_id unit_ref,unit_id subject,move_out_date day
                FROM agreements WHERE status='vacated' AND move_out_date<>'' AND is_demo=0",
            'C092'=>"SELECT m.id,m.version,l.lease_code||' / '||m.due_date code,l.id subject,l.id lease_ref,m.id milestone_ref,m.due_date day
                FROM milestones m JOIN leases l ON l.id=m.lease_id WHERE l.status='active' AND m.status='scheduled'
                AND m.milestone_type='option_notice' AND m.confirmation_status='confirmed' AND m.is_demo=0 AND l.is_demo=0",
            'C100'=>"SELECT l.id,p.version,p.pack_code||' / '||l.sku_code code,p.id pack_ref,p.property_id property
                FROM losses l JOIN packs p ON p.id=l.pack_id AND p.property_id=l.property_id
                WHERE p.status='reconciled' AND l.status='charged' AND p.is_demo=0 AND l.is_demo=0",
            'C111'=>"SELECT o.id,o.version,o.order_ref code,o.id order_ref,o.account_id account_ref,a.bag_id product_ref,'bag' unit
                FROM orders o JOIN allocations a ON a.order_id=o.id AND a.account_id=o.account_id
                WHERE o.status IN ('dispatched','delivered') AND a.status='dispatched' AND o.is_demo=0 AND a.is_demo=0
                AND (SELECT COUNT(*) FROM allocations x WHERE x.order_id=o.id AND x.status='dispatched')=1",
            'C119'=>"SELECT s.id,s.version,h.shift_ref||' / '||s.id code FROM sales s JOIN shifts h ON h.id=s.shift_id
                WHERE h.status='completed' AND h.is_demo=0 AND s.is_demo=0",
            'C125'=>"SELECT id,version,sale_code code,id sale_ref,item_id item FROM sales
                WHERE status='completed' AND settlement_id='' AND is_demo=0",
            'C235'=>"SELECT id,version,award_code code,id award_ref,round_id round_ref FROM awards
                WHERE status='approved' AND is_demo=0",
            'C263'=>"SELECT id,version,entry_code code,ticket_id ticket_ref FROM entries
                WHERE status='approved' AND is_internal=0 AND is_demo=0 AND ticket_id<>''",
            'C264'=>"SELECT id,version,renewal_code code,domain_id domain_ref,domain_id subject,new_renewal_date day
                FROM renewals WHERE status='completed' AND asset_type='domain' AND provider_receipt_ref<>'' AND is_demo=0",
            'C276'=>"SELECT id,version,milestone_code code,id milestone_ref FROM milestones
                WHERE status='accepted' AND accepted_at<>'' AND is_internal=0 AND payment_status<>'void' AND is_demo=0",
            'C294'=>"SELECT a.id,q.version,q.quote_code||' / '||v.version_code code,q.id quote_ref,v.id version_ref
                FROM acceptances a JOIN quotes q ON q.id=a.quote_id JOIN versions v ON v.id=a.version_id AND v.quote_id=q.id
                WHERE q.status='accepted' AND q.accepted_version_id=v.id AND q.accepted_package_id=a.package_id
                AND q.is_demo=0 AND v.is_demo=0 AND a.is_demo=0 AND q.is_internal=0 AND v.is_internal=0",
            'C298'=>"SELECT d.id,q.version,d.decision_code code,d.agreement_id agreement_ref,d.id decision_ref
                FROM decisions d JOIN quotes q ON q.id=d.quote_id WHERE d.outcome='accepted' AND q.status='accepted'
                AND d.is_internal=0 AND q.is_internal=0 AND d.is_demo=0 AND q.is_demo=0",
            'C309'=>"SELECT id,1 version,effective_date||' / '||id code,id adjustment_ref FROM adjustments WHERE voided=0 AND is_demo=0",
            'C316'=>"SELECT p.id,b.version,b.bid_code||' / '||p.id code,b.id bid_ref FROM prices p JOIN bids b ON b.id=p.bid_id
                WHERE b.status='awarded' AND p.price_status='priced' AND b.is_demo=0 AND p.is_demo=0",
            'C319'=>"SELECT id,version,contract_code code,contract_code contract_ref,CAST(id AS TEXT) subject,dlp_expiry_date day
                FROM contracts WHERE status='practical_completion' AND pc_date<>'' AND dlp_expiry_date>pc_date AND is_demo=0",
            'C326'=>"SELECT id,version,offer_code code,id offer_ref,vehicle_id vehicle_ref FROM offers
                WHERE status='accepted' AND trade_in_allowance_cents=0 AND finance_required=0 AND is_demo=0",
            'C335'=>"SELECT id,version,expense_code code,id expense_ref FROM expenses WHERE status='posted' AND is_demo=0",
            'C348'=>"SELECT s.id,m.version,s.sale_ref code,m.id market_ref FROM sales s JOIN markets m ON m.id=s.market_id
                WHERE m.status='closed' AND s.status='recorded' AND m.is_demo=0 AND s.is_demo=0",
            'C352'=>"SELECT id,version,payout_code code,id payout_ref FROM payouts
                WHERE status='paid' AND approved_by<>'' AND outstanding_cents=0 AND is_demo=0",
            'C354'=>"SELECT id,version,quote_number code,id quote_ref FROM quotes WHERE status='approved' AND approved_at<>'' AND is_demo=0",
            'C355'=>"SELECT id,version,order_ref code,id order_ref FROM orders WHERE status='ordered' AND is_demo=0",
            'C357'=>"SELECT s.id,r.version,s.snapshot_code code,s.product_id part_ref,r.id revision_ref
                FROM snapshots s JOIN revisions r ON r.id=s.revision_id AND r.product_id=s.product_id
                WHERE r.status='released' AND s.approved_by<>'' AND r.is_demo=0 AND s.is_demo=0",
            'C361'=>"SELECT p.id,p.version,i.sku||' / '||t.tier_code code,i.id product_ref,t.id tier_ref
                FROM prices p JOIN products i ON i.id=p.product_id JOIN tiers t ON t.id=p.tier_id
                WHERE p.status='active' AND p.scope_type='tier' AND p.min_cartons=1 AND COALESCE(p.account_id,'')=''
                AND p.is_demo=0 AND i.is_demo=0 AND t.is_demo=0",
            'C365'=>"SELECT id,version,statement_number code,id period_ref FROM statements
                WHERE status IN ('issued','paid') AND reviewed_at<>'' AND waived_cents=0 AND is_demo=0",
            'C376'=>"SELECT id,1 version,sale_code code,id sale_ref FROM sales WHERE status='posted' AND is_demo=0",
            'C393'=>"SELECT id,version,estimate_code code,id estimate_ref FROM estimates WHERE status='approved' AND approved_date<>'' AND is_demo=0",
            'C394'=>"SELECT id,version,credit_code code FROM credits WHERE status='applied' AND is_demo=0",
            'C396'=>"SELECT id,version,redemption_code code,id redemption_ref FROM redemptions
                WHERE entry_type='redemption' AND status='applied' AND is_demo=0",
            'C422'=>"SELECT id,version,ticket_code code,screening_id screening_ref FROM tickets
                WHERE status='confirmed' AND payment_status='paid' AND paid_at<>'' AND COALESCE(refunded_at,'')='' AND is_demo=0",
            'C426'=>"SELECT id,version,extra_code code,id extra_ref,brief_id brief_ref FROM extras
                WHERE status='approved' AND approved_at<>'' AND is_demo=0",
            'C430'=>"SELECT id,version,order_code code,id order_ref,position_id position_ref FROM orders
                WHERE status='confirmed' AND confirmed_at<>'' AND is_demo=0",
            'C431'=>"SELECT p.id,h.version,h.plan_code||' / '||p.period_code code,h.id recordId,p.id line,p.version lineVersion,
                p.client_id subject,p.client_id account_ref,h.id plan_ref,p.end_date day
                FROM plans h JOIN periods p ON p.plan_id=h.id WHERE h.status='active' AND p.status='open' AND h.is_demo=0 AND p.is_demo=0",
            'C433'=>"SELECT p.id,h.version,h.contract_code||' / '||p.pool_code code,h.id recordId,p.id line,p.version lineVersion,
                p.product_id subject,p.product_id product_ref,h.id contract_ref,h.renewal_date day
                FROM contracts h JOIN pools p ON p.contract_id=h.id WHERE h.status='active' AND p.status='active'
                AND h.is_demo=0 AND p.is_demo=0",
            'C436'=>"SELECT id,version,estimate_code code,request_id request_ref FROM estimates
                WHERE status='approved' AND requires_approval=1 AND decided_at<>'' AND is_demo=0",
            'C439'=>"SELECT id,version,change_code code,project_id job_ref,id change_ref FROM changes
                WHERE status='accepted' AND decided_at<>'' AND is_internal=0 AND is_demo=0",
            'C446'=>"SELECT id,version,reading_code code,vehicle_id vehicle_ref FROM readings
                WHERE reading_type='return' AND status='recorded' AND is_internal=0 AND is_demo=0 AND booking_id<>''",
            'C450'=>"SELECT id,version,basket_code code,id basket_ref FROM baskets
                WHERE status IN ('issued','completed') AND issued_at<>'' AND is_internal=0 AND is_demo=0",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
    }

    private static function target(string $id): string
    {
        $destination=FinanceInbox::PLANS[$id][1];
        if ($destination==='FL-250') {
            return "SELECT id,version,job_code code FROM jobs WHERE status='active' AND is_internal=0 AND is_demo=0";
        }
        if ($destination==='FL-246') {
            return "SELECT a.id,a.version,a.agreement_code code,a.start_date firstDay,a.end_date lastDay,b.version accountVersion
                FROM agreements a JOIN accounts b ON b.id=a.account_id WHERE a.status='active'
                AND a.renewal_stage IN ('in_term','awaiting_quote') AND b.status='active'
                AND a.is_demo=0 AND a.is_internal=0 AND b.is_demo=0 AND b.is_internal=0";
        }
        return match ($id) {
            'C132'=>"SELECT id,version,slot_code||' / '||slot_date||' '||start_time code,slot_date day,start_time,end_time FROM slots s
                WHERE status='open' AND is_internal=0 AND is_demo=0 AND max_orders>(
                    SELECT COUNT(*) FROM orders o WHERE o.slot_id=s.id AND o.status NOT IN ('cancelled','archived'))",
            'C163','C166'=>"SELECT length(r.id)||'-'||r.id||p.id id,r.version,h.contract_code||' / '||r.item_code||' / '||p.period_code code,
                h.id contract,h.version contractVersion,r.id rate,p.id period,p.version periodVersion,p.start_date firstDay,p.end_date lastDay
                FROM contracts h JOIN rate_items r ON r.contract_id=h.id JOIN periods p ON p.contract_id=h.id
                JOIN settings s ON s.id=1 AND s.site_name=h.site_location WHERE r.unit='t' AND h.status='active' AND r.status='active'
                AND p.status='open' AND h.is_demo=0 AND r.is_demo=0 AND p.is_demo=0",
            'C301'=>"SELECT id,version,component_code code,unit FROM components WHERE status='active' AND is_demo=0",
            'C302'=>"SELECT o.id,o.version,o.option_code code,q.version quoteVersion,v.version draftVersion
                FROM options o JOIN quotes q ON q.id=o.quote_id JOIN versions v ON v.id=o.version_id AND v.quote_id=q.id
                WHERE o.status='active' AND o.unit='job' AND v.status='draft' AND q.status='draft' AND q.active_version_id=v.id
                AND coalesce(q.accepted_version_id,'')='' AND o.is_demo=0 AND v.is_demo=0 AND q.is_demo=0
                AND o.is_internal=0 AND v.is_internal=0 AND q.is_internal=0",
            'C014'=>"SELECT length(p.id)||'-'||p.id||q.id id,p.version,p.package_code||' / '||q.claim_code||' / '||q.period_end_date code,
                CAST(p.id AS TEXT) package,q.version claimVersion,q.period_end_date period
                FROM packages p JOIN contracts j ON j.id=p.contract_id JOIN claims q ON q.contract_id=j.id
                WHERE p.status='active' AND j.status='active' AND q.status='submitted' AND p.is_demo=0 AND j.is_demo=0 AND q.is_demo=0",
            'C045'=>"SELECT id,version,contract_code code FROM contracts WHERE status='active' AND is_demo=0",
            'C100'=>"SELECT p.id,p.version,p.property_code||' / '||h.owner_code code,h.id owner,h.version ownerVersion
                FROM properties p JOIN owners h ON h.id=p.owner_id
                WHERE p.status='active' AND h.status='active' AND p.is_demo=0 AND h.is_demo=0",
            'C111'=>"SELECT length(a.id)||'-'||a.id||p.id id,p.version,a.account_code||' / '||p.sku code,a.version accountVersion
                FROM accounts a CROSS JOIN products p WHERE a.status='active' AND p.status='active' AND a.is_demo=0 AND p.is_demo=0",
            'C125'=>"SELECT id,version,work_code code FROM works WHERE work_type='original' AND status='sold' AND is_demo=0",
            default=>"SELECT id,version,'AUD review desk' code FROM settings WHERE setup_completed=1 AND currency='AUD'",
        };
    }

    private static function read(PDO $db,string $id,bool $source,string $key,bool $exact,?array $from): array
    {
        $sql=$source?self::source($id):self::target($id);
        $args=[];
        $filter='';
        if (!$source && FinanceInbox::ledger($id)) {
            PolicyFailure::check(is_string($from['day']??null),'missing_mapping',409);
            $filter='? BETWEEN firstDay AND lastDay AND ';
            $args[]=$from['day'];
        }
        if (!$source && FinanceInbox::PLANS[$id][1]==='FL-246') {
            PolicyFailure::check(is_string($from['day']??null),'missing_mapping',409);
            $filter='firstDay<=? AND ';
            $args[]=$from['day'];
            if (in_array($id,['C431','C433'],true)) {
                $filter.='lastDay=? AND ';
                $args[]=$from['day'];
            }
        }
        $q=$db->prepare("SELECT * FROM ($sql) WHERE ".$filter."version>0 AND CAST(id AS TEXT)".
            ($exact?'=? LIMIT 2':'>? ORDER BY CAST(id AS TEXT) LIMIT 51'));
        $q->execute([...$args,$key]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['id']=(string)$row['id'];
            $row['code']=trim((string)$row['code']);
            if ($row['code']==='') $row['code']='Record '.$row['id'];
        }
        if (!$exact) return $rows;
        PolicyFailure::check(count($rows)===1 && $rows[0]['id']===$key,'mapping_changed',409);
        return $rows[0];
    }

    private static function seal(string $id,array $r): array
    {
        $binding=hash_hmac('sha256',MiningContract::canonical([$id,$r]),MiningContract::epoch());
        return ['id'=>$r['id'],'version'=>$r['version'],'code'=>$r['code'],'binding'=>$binding]
            +array_intersect_key($r,['day'=>1]);
    }

    public static function rows(PDO $db,string $id,bool $source,string $key,bool $exact,?array $from): array
    {
        $result=self::read($db,$id,$source,$key,$exact,$from);
        if ($exact) return $source?self::seal($id,$result):$result;
        return array_map(static fn(array $r)=>['id'=>$r['id'],'version'=>$r['version'],'code'=>$r['code'],
            'label'=>$r['day']??($r['lastDay']??$r['code'])],$result);
    }

    public static function resolve(PDO $db,string $id,array $from): array
    {
        $row=self::read($db,$id,true,$from['id'],true,null);
        PolicyFailure::check(self::seal($id,$row)===$from,'mapping_changed',409);
        return $row;
    }
}
