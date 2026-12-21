<?php
declare(strict_types=1);

namespace App\Handoff;

use PDO;

/** Explicit evidence for review only. Never create or modify a payable, stock or quote. */
final class Finance extends Rule
{
    public static function source(string $route, PDO $db, string $key, array $input): array
    {
        self::ref($key);
        return match ($route) {
            'C036' => self::labour($db, $key, $input),
            'C127' => self::build($db, $key, $input),
            'C168' => self::standby($db, $key, $input),
            'C440' => self::expense($db, $key, $input),
            default => throw new \DomainException(),
        };
    }

    private static function refs(array $input, array $names): void
    {
        foreach ($names as $name) {
            self::ref($input[$name]);
        }
    }

    private static function approved(mixed $instant, string $earliest): string
    {
        $stamp = self::instant($instant);
        self::ok($stamp >= $earliest && $stamp <= gmdate('Y-m-d\TH:i:s\Z'));
        return $stamp;
    }

    /** Whole-minute, single UTC workday interval. Site-local intervals need a verified offset. */
    private static function minute(string $instant, string $day): int
    {
        if (strlen($instant) === 17 && str_ends_with($instant, 'Z')) {
            $instant = substr($instant, 0, 16) . ':00Z';
        }
        self::ok(substr(self::instant($instant), 0, 10) === $day && substr($instant, 16) === ':00Z');
        return (int) substr($instant, 11, 2) * 60 + (int) substr($instant, 14, 2);
    }

    /** Separately approved work interval. Delay minutes never supply the labour quantity. */
    private static function labour(PDO $db, string $key, array $i): array
    {
        $refs = ['timesheet_ref','visit_code','job_ref','job_code','entry_ref','entry_code'];
        self::keys($i, [...$refs,'work_date','started_at','finished_at','approved_at','approved_minutes','waiting_excluded']);
        self::refs($i, $refs);
        $v = self::one($db, "SELECT v.id,v.version,v.completed_date,v.crew_lead,v.access_delay_minutes,
            s.id site,s.version site_version,c.id customer,c.version customer_version,x.id section,x.cleaned_at,
            a.id array_id,a.version array_version
            FROM visits v JOIN sites s ON s.id=v.site_id AND s.customer_id=v.customer_id
            JOIN customers c ON c.id=v.customer_id JOIN sections x ON x.visit_id=v.id AND x.site_id=s.id
            JOIN arrays a ON a.id=x.array_id AND a.site_id=s.id AND a.customer_id=c.id
            WHERE v.id=? AND v.visit_ref=? AND v.status='completed' AND v.crew_lead<>''
            AND s.status='active' AND c.status='active' AND x.section_status='cleaned' AND x.cleaned_at<>''
            AND v.is_demo=0 AND c.is_demo=0 AND s.is_demo=0 AND x.is_demo=0 AND a.is_demo=0
            AND (SELECT COUNT(*) FROM sections y WHERE y.visit_id=v.id)=1", [$key, $i['visit_code']]);
        $day = self::day($i['work_date']);
        $finish = self::instant($i['finished_at']);
        $minutes = self::minute($finish, $day) - self::minute(self::instant($i['started_at']), $day);
        self::ok($i['waiting_excluded'] === true && $v['completed_date'] === $day
            && self::positive($i['approved_minutes']) === $minutes && $minutes + $v['access_delay_minutes'] <= 1440);
        self::approved($i['approved_at'], max($finish, self::instant($v['cleaned_at'])));
        return [
            'facts' => ['job_ref'=>$i['job_ref'], 'visit_ref'=>$key, 'duration_min'=>$minutes],
            'match' => ['job'=>$i['job_code'], 'entry'=>$i['entry_ref'], 'code'=>$i['entry_code'],
                'day'=>$day, 'worker'=>$v['crew_lead']],
            'snapshot' => [$v], 'claim' => $key,
        ];
    }

    /** Match every option in the signed bill of materials, including quantity and revision. */
    private static function build(PDO $db, string $key, array $i): array
    {
        $refs = ['approval_ref','build_ref','quote_ref','quote_version_ref','quote_option_ref'];
        self::keys($i, [...$refs,'approved_options','approved_at','quote_revision','currency']);
        self::refs($i, $refs);
        $b = self::one($db, "SELECT b.id,b.version,b.parts_subtotal_cents,b.labour_fee_cents,b.gst_percent_snapshot,
            b.subtotal_cents,b.gst_cents,b.total_inc_gst_cents,a.id approval,a.version approval_version,a.decided_at,
            c.id customer,c.version customer_version,s.version settings_version,s.currency,
            (SELECT COUNT(*) FROM options x WHERE x.build_id=b.id) option_count
            FROM builds b JOIN approvals a ON a.build_id=b.id AND a.customer_id=b.customer_id
            JOIN customers c ON c.id=b.customer_id JOIN settings s ON s.id=1
            WHERE b.id=? AND a.id=? AND b.status='parts_reserved' AND a.status='approved'
            AND a.approval_type='initial_spec' AND a.decided_by<>'' AND a.quoted_total_cents=b.total_inc_gst_cents
            AND c.status='active' AND a.is_demo=0 AND b.is_demo=0 AND c.is_demo=0
            AND NOT EXISTS (SELECT 1 FROM approvals x WHERE x.build_id=b.id AND x.id<>a.id)",
            [$i['build_ref'], $i['approval_ref']]);
        self::ok(is_array($i['approved_options']) && array_is_list($i['approved_options'])
            && count($i['approved_options']) === $b['option_count'] && $b['option_count'] <= 64
            && $i['currency'] === $b['currency'] && preg_match('/^[A-Z]{3}$/D', $b['currency']) === 1);
        self::approved($i['approved_at'], self::instant($b['decided_at']));
        $lines = [];
        $total = 0;
        foreach ($i['approved_options'] as $line) {
            self::ok(is_array($line));
            self::keys($line, ['option_ref','version','sku','quantity','unit_minor']);
            $id = self::ref($line['option_ref']);
            self::ok(!isset($lines[$id]));
            $row = self::one($db, "SELECT o.id,o.version,o.qty,o.unit_price_snapshot_cents price,
                p.id component,p.version component_version,p.sku,r.id reservation,r.version reservation_version
                FROM options o JOIN components p ON p.id=o.component_id AND p.sku=o.component_sku_snapshot
                JOIN reservations r ON r.build_id=o.build_id AND r.component_id=p.id AND r.option_id=o.id
                WHERE o.id=? AND o.build_id=? AND o.customer_id=? AND o.shortage_status='reserved'
                AND r.status='reserved' AND r.qty=o.qty AND p.status='active'
                AND o.is_demo=0 AND p.is_demo=0 AND r.is_demo=0",
                [$id, $b['id'], $b['customer']]);
            self::ok(self::positive($line['version']) === $row['version'] && self::ref($line['sku']) === $row['sku']
                && self::positive($line['quantity']) === $row['qty'] && self::positive($line['unit_minor']) === $row['price']);
            $lines[$id] = $row;
            $total += $row['qty'] * $row['price'];
        }
        $subtotal = $total + $b['labour_fee_cents'];
        self::ok(isset($lines[$key]) && $total === $b['parts_subtotal_cents'] && $subtotal === $b['subtotal_cents']
            && $b['gst_cents'] === intdiv($subtotal * $b['gst_percent_snapshot'] + 50, 100)
            && $subtotal + $b['gst_cents'] === $b['total_inc_gst_cents']);
        $line = $lines[$key];
        return [
            'facts'=>['build_ref'=>$b['id'], 'option_ref'=>$key, 'amount_minor'=>self::positive($line['price'] * $line['qty']),
                'currency'=>$b['currency']],
            'match'=>['quote'=>$i['quote_ref'], 'version'=>$i['quote_version_ref'], 'revision'=>self::positive($i['quote_revision']),
                'option'=>$i['quote_option_ref'], 'sku'=>$line['sku'], 'quantity'=>$line['qty'], 'bps'=>$b['gst_percent_snapshot'] * 100],
            'snapshot'=>[$b, array_values($lines)], 'claim'=>$key,
        ];
    }

    /** No prorating. One full verified standby event, one reason, one shift, one approved unpaid claim. */
    private static function standby(PDO $db, string $key, array $i): array
    {
        $refs = ['claim_ref','event_ref','contract_ref','contract_code','rate_ref','docket_ref','contractor_ref'];
        self::keys($i, [...$refs,'duration_min','approved_at','allocation_confirmed']);
        self::refs($i, $refs);
        $r = self::one($db, "SELECT r.id,r.version,r.reviewed_date,r.created_at,r.elapsed_downtime_minutes_snapshot,
            s.id shift_id,s.version shift_version,s.shift_date,s.start_at shift_start,s.end_at shift_end,s.scheduled_minutes,
            e.id event_id,e.version event_version,e.start_at,e.end_at,e.duration_minutes,e.verified_at,
            a.id asset,a.version asset_version,a.asset_code,a.owner_contractor,
            er.id allocation,p.id reason,p.version reason_version,
            c.id claim_id,c.version claim_version,c.claim_date,c.rate_cents_per_hr rate,c.claim_amount_cents,c.updated_at,
            st.currency,st.version settings_version
            FROM reviews r JOIN shifts s ON s.id=r.shift_id
            JOIN events e ON e.start_at>=s.start_at AND e.end_at<=s.end_at
            JOIN assets a ON a.id=e.asset_id JOIN reasons p ON p.id=e.primary_reason_id
            JOIN event_reasons er ON er.event_id=e.id AND er.reason_id=p.id
            JOIN standby_claims c ON c.shift_id=s.id AND c.asset_id=a.id JOIN settings st ON st.id=1
            WHERE r.id=? AND c.id=? AND e.id=? AND c.contractor_ref=? AND r.decision='approved' AND r.status='recorded'
            AND r.reviewer_name<>'' AND r.overlap_deducted_minutes_snapshot=0 AND s.status IN ('reviewed','closed')
            AND e.event_type='standby' AND e.status='verified' AND e.verified_by<>'' AND a.status='active'
            AND r.raw_event_minutes_snapshot=e.duration_minutes AND r.elapsed_downtime_minutes_snapshot=e.duration_minutes
            AND p.status='active' AND p.is_billable_standby=1 AND er.is_primary=1
            AND er.reason_start_at=e.start_at AND er.reason_end_at=e.end_at AND er.attributed_minutes=e.duration_minutes
            AND c.status='approved' AND COALESCE(c.paid_date,'')='' AND c.billable_standby_minutes=e.duration_minutes
            AND c.rate_cents_per_hr>0 AND a.owner_contractor<>'' AND a.asset_code<>''
            AND r.is_demo=0 AND c.is_demo=0 AND s.is_demo=0 AND e.is_demo=0 AND a.is_demo=0 AND er.is_demo=0 AND p.is_demo=0
            AND NOT EXISTS (SELECT 1 FROM event_reasons x WHERE x.event_id=e.id AND x.id<>er.id)
            AND NOT EXISTS (SELECT 1 FROM events x WHERE x.status<>'voided' AND x.is_demo=0
                AND x.start_at<s.end_at AND x.end_at>s.start_at AND x.id<>e.id)
            AND NOT EXISTS (SELECT 1 FROM shifts x WHERE x.status<>'cancelled' AND x.is_demo=0
                AND x.start_at<e.end_at AND x.end_at>e.start_at AND x.id<>s.id)
            AND NOT EXISTS (SELECT 1 FROM reviews x WHERE x.shift_id=s.id AND x.status='recorded' AND x.id<>r.id)
            AND NOT EXISTS (SELECT 1 FROM standby_claims x WHERE x.shift_id=s.id AND x.status<>'cancelled' AND x.id<>c.id)",
            [$key, $i['claim_ref'], $i['event_ref'], $i['contractor_ref']]);
        $day = self::day($r['shift_date']);
        $minutes = self::positive($i['duration_min']);
        self::ok($i['allocation_confirmed'] === true && $minutes === $r['duration_minutes']
            && self::minute($r['end_at'], $day) - self::minute($r['start_at'], $day) === $minutes
            && self::minute($r['shift_end'], $day) - self::minute($r['shift_start'], $day) === $r['scheduled_minutes']
            && $r['claim_amount_cents'] === intdiv($minutes * $r['rate'] + 30, 60)
            && self::day($r['reviewed_date']) >= $day && self::day($r['claim_date']) >= $day);
        $verified = self::instant($r['verified_at']);
        self::ok($verified >= substr($r['end_at'], 0, 16) . ':00Z' && self::instant($r['created_at']) >= $verified);
        $approved = self::approved($i['approved_at'], max($r['created_at'], self::instant($r['updated_at']),
            $r['reviewed_date'] . 'T00:00:00Z', $r['claim_date'] . 'T00:00:00Z'));
        return [
            'facts'=>['event_ref'=>$r['event_id'],'contract_ref'=>$i['contract_ref'],'duration_min'=>$minutes,'approved_at'=>$approved],
            'match'=>['contract'=>$i['contract_code'],'docket'=>$i['docket_ref'],'rate_id'=>$i['rate_ref'],
                'day'=>$day,'fleet'=>$r['asset_code'],'firm'=>$r['owner_contractor'],'rate'=>$r['rate'],'currency'=>$r['currency']],
            'snapshot'=>[$r], 'claim'=>$r['event_id'],
        ];
    }

    /** Single complete, undamaged delivery with a separately reconciled supplier invoice. */
    private static function expense(PDO $db, string $key, array $i): array
    {
        $refs = ['receipt_code','docket_ref','supplier_ref','invoice_ref','invoice_line_ref','job_ref','job_code','expense_ref'];
        self::keys($i, [...$refs,'quantity','unit_minor','amount_minor','currency','invoice_date','reconciled_at','reconciled']);
        self::refs($i, $refs);
        $r = self::one($db, "SELECT r.id,r.version,r.received_qty,r.delivery_date,r.docket_ref,
            o.id order_id,o.version order_version,o.trade_total_cents,p.id product,p.version product_version,
            u.id supplier,u.version supplier_version,u.name,f.id option_id,f.version option_version,f.trade_unit_cost_cents,
            a.id approval,a.decided_at,m.id room,m.version room_version,s.version settings_version,s.currency
            FROM receipts r JOIN orders o ON o.id=r.order_id AND o.product_id=r.product_id
            AND o.room_id=r.room_id AND o.supplier_id=r.supplier_id
            JOIN products p ON p.id=o.product_id AND p.room_id=o.room_id AND p.accepted_option_id=o.option_id
            JOIN suppliers u ON u.id=o.supplier_id JOIN rooms m ON m.id=o.room_id
            JOIN options f ON f.id=o.option_id AND f.supplier_id=u.id AND f.room_id=m.id AND f.product_id=p.id
            JOIN approvals a ON a.id=o.approval_id AND a.option_id=f.id AND a.product_id=p.id AND a.room_id=m.id
            JOIN settings s ON s.id='studio_settings'
            WHERE r.id=? AND r.receipt_code=? AND r.docket_ref=? AND u.id=?
            AND r.status='recorded' AND r.condition_status='good' AND r.remaining_after_qty=0
            AND r.received_qty=o.ordered_qty AND o.received_qty=o.ordered_qty AND p.required_qty=o.ordered_qty
            AND o.order_date<=r.delivery_date AND o.remaining_qty=0 AND o.follow_up_required=0
            AND o.status IN ('fully_received','installed') AND p.status=o.status AND p.category='furniture'
            AND p.unit_label='each' AND f.status='approved' AND f.trade_line_total_cents=o.trade_total_cents
            AND a.decision='approved' AND a.approved_by<>'' AND m.status IN ('in_procurement','ready_for_install','completed')
            AND u.status='active' AND u.name<>'' AND r.is_demo=0 AND o.is_demo=0 AND p.is_demo=0
            AND r.is_internal=0 AND o.is_internal=0 AND p.is_internal=0 AND f.is_internal=0 AND a.is_internal=0
            AND u.is_demo=0 AND m.is_demo=0 AND f.is_demo=0 AND a.is_demo=0
            AND NOT EXISTS (SELECT 1 FROM receipts x WHERE x.order_id=o.id AND x.id<>r.id)",
            [$key, $i['receipt_code'], $i['docket_ref'], $i['supplier_ref']]);
        $quantity = self::positive($i['quantity']);
        $minor = self::positive($i['amount_minor']);
        $date = self::day($i['invoice_date']);
        self::ok($i['reconciled'] === true && $date >= self::day($r['delivery_date']) && $quantity === $r['received_qty']
            && self::positive($i['unit_minor']) === $r['trade_unit_cost_cents'] && $minor === $quantity * $i['unit_minor']
            && $minor === $r['trade_total_cents'] && $i['currency'] === $r['currency']
            && preg_match('/^[A-Z]{3}$/D', $r['currency']) === 1);
        self::approved($i['reconciled_at'], $date . 'T00:00:00Z');
        return [
            'facts'=>['job_ref'=>$i['job_ref'], 'receipt_ref'=>$key, 'amount_minor'=>$minor, 'currency'=>$r['currency']],
            'match'=>['job'=>$i['job_code'],'expense'=>$i['expense_ref'],'invoice'=>$i['invoice_ref'],
                'firm'=>$r['name'],'date'=>$date,'quantity'=>$quantity,'price'=>$i['unit_minor']],
            'snapshot'=>[$r], 'claim'=>$r['order_id'],
        ];
    }

    public static function target(string $route, PDO $db, string $key, array $facts, array $match): array
    {
        $f = $facts;
        $m = $match;
        self::ref($key);
        if ($route === 'C127') {
            self::ok($key === $m['option']);
            return [self::one($db, "SELECT o.id,o.version,o.default_quantity,o.unit_price_cents,o.option_code,
                v.id version_id,v.version revision,q.id quote_id,q.version quote_version,s.version settings_version
                FROM options o JOIN versions v ON v.id=o.version_id AND v.quote_id=o.quote_id
                JOIN quotes q ON q.id=o.quote_id AND q.active_version_id=v.id JOIN settings s ON s.id=1
                WHERE o.id=? AND q.id=? AND v.id=? AND v.version=? AND o.option_code=? AND o.default_quantity=?
                AND o.max_quantity=o.default_quantity AND o.unit='each' AND o.unit_price_cents*o.default_quantity=CAST(? AS INTEGER)
                AND o.taxable=1 AND v.tax_rate_bps=? AND s.currency=?
                AND v.status='draft' AND q.status='draft' AND o.status='active' AND q.accepted_version_id=''
                AND (v.valid_until='' OR v.valid_until>=?) AND o.is_internal=0 AND v.is_internal=0 AND q.is_internal=0
                AND o.is_demo=0 AND v.is_demo=0 AND q.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM selections x WHERE x.option_id=o.id)
                AND NOT EXISTS (SELECT 1 FROM acceptances x WHERE x.quote_id=q.id)",
                [$key,$m['quote'],$m['version'],$m['revision'],$m['sku'],$m['quantity'],$f['amount_minor'],
                    $m['bps'],$f['currency'],gmdate('Y-m-d')])];
        }
        if ($route === 'C168') {
            self::ok($key === $m['docket'] && $f['duration_min'] % 6 === 0);
            return [self::one($db, "SELECT d.id,d.version,d.work_date,d.fleet_ref,d.submitted_qty_tenths,
                p.id period_id,p.version period_version,r.id rate_id,r.version rate_version,c.id contract_id,
                c.version contract_version,s.version settings_version
                FROM dockets d JOIN contracts c ON c.id=d.contract_id JOIN settings s ON s.id=1
                JOIN periods p ON p.id=d.period_id AND p.contract_id=c.id
                JOIN rate_items r ON r.id=d.rate_item_id AND r.contract_id=c.id
                WHERE d.id=? AND c.id=? AND c.contract_code=? AND r.id=? AND d.work_date=? AND d.fleet_ref=?
                AND c.contractor_name=? AND r.unit_rate_cents=? AND s.currency=? AND d.submitted_qty_tenths=?
                AND d.unit='hr' AND r.unit='hr' AND d.material_class='dayworks' AND r.material_class=d.material_class
                AND d.is_voided=0 AND c.status='active' AND r.status='active' AND p.status='open'
                AND d.work_date BETWEEN p.start_date AND p.end_date AND d.work_date BETWEEN c.start_date AND c.end_date
                AND d.work_date<=p.cutoff_date AND d.is_demo=0 AND c.is_demo=0 AND r.is_demo=0 AND p.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM claims x WHERE x.period_id=p.id AND x.status<>'cancelled')
                AND NOT EXISTS (SELECT 1 FROM claim_lines x WHERE x.origin_period_id=p.id AND x.rate_item_id=r.id)
                AND NOT EXISTS (SELECT 1 FROM dockets x WHERE x.id<>d.id AND x.work_date=d.work_date
                    AND x.fleet_ref=d.fleet_ref AND x.is_voided=0 AND x.unit='hr' AND x.is_demo=0)",
                [$key,$f['contract_ref'],$m['contract'],$m['rate_id'],$m['day'],$m['fleet'],$m['firm'],$m['rate'],
                    $m['currency'],intdiv($f['duration_min'],6)])];
        }
        self::ok(in_array($route, ['C036','C440'], true));
        $job = self::one($db, "SELECT j.id,j.version,j.job_code,j.start_date,j.target_end_date,s.currency,s.version settings_version
            FROM jobs j JOIN settings s ON s.id=1 WHERE j.id=? AND j.job_code=? AND j.status='active'
            AND j.is_demo=0 AND j.is_internal=0 AND j.invoice_status='none'
            AND NOT EXISTS (SELECT 1 FROM reviews x WHERE x.job_id=j.id AND x.status='finalised')", [$f['job_ref'],$m['job']]);
        $day = $m['day'] ?? $m['date'];
        self::ok($job['start_date'] <= $day && ($job['target_end_date'] === '' || $job['target_end_date'] >= $day));
        if ($route === 'C036') {
            self::ok($key === $m['entry']);
            $entry = self::one($db, "SELECT t.id,t.version,t.work_date,t.hours_worked,t.hourly_rate_cents,t.labour_cost_cents
                FROM time_entries t WHERE t.id=? AND t.job_id=? AND t.entry_code=? AND t.worker_name=? AND t.work_date=?
                AND t.unit='hours' AND t.status='recorded' AND t.is_demo=0 AND t.is_internal=0 AND t.hourly_rate_cents>0
                AND NOT EXISTS (SELECT 1 FROM time_entries x WHERE x.job_id=t.job_id AND x.worker_name=t.worker_name
                    AND x.work_date=t.work_date AND x.status='recorded' AND x.id<>t.id)",
                [$key,$job['id'],$m['code'],$m['worker'],$day]);
            self::ok((float) $entry['hours_worked'] === $f['duration_min'] / 60.0
                && $entry['labour_cost_cents'] === intdiv($entry['hourly_rate_cents'] * $f['duration_min'] + 30, 60));
            return [$job, $entry];
        }
        self::ok($key === $m['expense'] && $job['currency'] === $f['currency']);
        $line = self::one($db, "SELECT l.id,l.version,l.invoice_ref,l.actual_qty,l.unit_cost_cents,l.total_cost_cents
            FROM cost_lines l WHERE l.id=? AND l.job_id=? AND l.invoice_ref=? AND l.supplier_name=? AND l.incurred_date=?
            AND l.actual_qty=? AND l.unit_cost_cents=? AND l.total_cost_cents=? AND l.unit='each'
            AND l.status='recorded' AND l.is_demo=0 AND l.is_internal=0
            AND NOT EXISTS (SELECT 1 FROM cost_lines x WHERE x.invoice_ref=l.invoice_ref AND x.supplier_name=l.supplier_name
                AND x.status='recorded' AND x.id<>l.id)",
            [$key,$job['id'],$m['invoice'],$m['firm'],$day,$m['quantity'],$m['price'],$f['amount_minor']]);
        return [$job, $line];
    }
}
