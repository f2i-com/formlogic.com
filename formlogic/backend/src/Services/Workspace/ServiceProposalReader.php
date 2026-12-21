<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/**
 * Local, read-only scheduling, supply and labour previews. Destination keys
 * are verified separately and never cross the boundary as source fields.
 */
final class ServiceProposalReader extends ReviewedReader
{
    public function read(string $id,string $operation,array $c,array $selected): array
    {
        PolicyFailure::check(in_array($operation,['propose','review'],true),'operation_not_permitted');
        $entry=$this->verifyContext($id,$operation,$c,$selected);
        PolicyFailure::check(($c['mapped_record']??null)===$c['record'],'missing_mapping',409);
        $r=$this->snapshot($c['source_install'],static fn(PDO $db)=>self::source($db,$id,$c));
        PolicyFailure::check(($c['mapped_subject']??null)===$r['subject'],'stale_mapping',409);
        [$source,$local]=$this->snapshot($c['destination_install'],static fn(PDO $db)=>match($id) {
            'C099'=>self::sailing($db,$c,$r),
            'C131'=>self::fitting($db,$c,$r),
            'C192'=>self::vacancy($db,$c,$r),
            'C246'=>self::conference($db,$c,$r),
            'C286'=>self::labour($db,$c,$r),
            'C314'=>self::furnishing($db,$c,$r),
            default=>throw new PolicyFailure('unknown_contract',422),
        });
        $compiled=FieldContract::fromDesign($entry,RouteCatalogue::types(),self::bindings($id),$selected);
        return RoutePolicy::project($compiled,$operation,$c,$selected,$source,$local)['source'];
    }

    private static function bindings(string $id): array
    {
        $doc=['class'=>'document','origin'=>'source'];
        $local=['class'=>'document','origin'=>'local'];
        $room=['class'=>'site','origin'=>'local'];
        $instant=['class'=>'instant','origin'=>'source'];
        $alias=['class'=>'alias','origin'=>'source','as_alias'=>true];
        $minutes=['class'=>'duration','origin'=>'source','min'=>1,'max'=>1440];
        return match($id) {
            'C099'=>['itinerary_ref'=>$doc,'sailing_ref'=>$local,'seat_count'=>['class'=>'count','origin'=>'source','min'=>1,'max'=>1000]],
            'C131'=>['order_ref'=>$alias,'garment_ref'=>['class'=>'item','origin'=>'local'],
                'fitting_at'=>$instant,'due_date'=>['class'=>'date','origin'=>'source']],
            'C192'=>['slot_ref'=>$alias,'resource_ref'=>$local,'start_at'=>$instant,'duration_min'=>$minutes],
            'C246'=>['session_ref'=>$doc,'room_ref'=>$room,'start_at'=>$instant,'end_at'=>$instant],
            'C286'=>['job_ref'=>$local,'period_ref'=>$alias,'duration_min'=>$minutes,
                'cost_minor'=>['class'=>'amount','origin'=>'source','currency'=>'AUD','scale'=>2],
                'currency'=>['class'=>'currency','origin'=>'source','values'=>['AUD']]],
            'C314'=>['room_ref'=>$room,'product_ref'=>['class'=>'product','origin'=>'source'],
                'quantity'=>['class'=>'quantity','origin'=>'source','unit'=>'each','scale'=>0],
                'unit'=>['class'=>'unit','origin'=>'source','values'=>['each']]],
            default=>throw new PolicyFailure('unknown_contract',422),
        };
    }

    private static function source(PDO $db,string $id,array $c): array
    {
        $args=[$c['record'],$c['version']];
        if ($id==='C097') {
            self::one($db,"SELECT 1 FROM cleaning_tasks t JOIN rooms r ON r.id=t.room_id
                WHERE t.id=? AND t.version=? AND t.task_type IN ('midstay_linen','checkout_turnover')
                AND t.status='completed' AND r.status='active' AND t.is_demo=0 AND r.is_demo=0",$args);
            // No SKU, measured item count, unit or time on a cleaning task.
            // A task or occupied bed cannot stand in for a soiled linen count.
            throw new PolicyFailure('linen_breakdown_required',409);
        }
        $query=match ($id) {
            'C099'=>"SELECT v.version_code AS ref,s.version_id AS subject,d.day_date AS day,s.start_time,s.quantity
                FROM services s JOIN trips t ON t.id=s.trip_id AND t.selected_version_id=s.version_id
                JOIN versions v ON v.id=s.version_id AND v.trip_id=t.id
                JOIN days d ON d.id=s.day_id AND d.version_id=v.id AND d.trip_id=t.id
                WHERE s.id=? AND s.version=? AND s.status='planned' AND s.service_type='cruise'
                  AND t.status='confirmed' AND v.status='selected' AND v.is_frozen=1
                  AND s.quantity=t.party_size AND d.day_date BETWEEN t.start_date AND t.end_date
                  AND s.is_demo=0 AND d.is_demo=0 AND t.is_demo=0 AND v.is_demo=0",
            'C131'=>"SELECT o.id AS ref,o.gown_id AS subject,f.fitting_date AS day,f.fitting_time AS start_time,d.target_date
                FROM fittings f JOIN orders o ON o.id=f.order_id AND o.client_id=f.client_id
                JOIN clients c ON c.id=o.client_id AND c.wedding_date=o.wedding_date
                JOIN deadlines d ON d.order_id=o.id AND d.client_id=c.id AND d.milestone_key=f.fitting_stage
                WHERE f.id=? AND f.version=? AND f.status='scheduled' AND f.is_impossible=0
                  AND f.fitting_stage IN ('first_fitting','second_fitting','final_fitting')
                  AND o.status IN ('arrived_in_studio','in_fittings') AND c.status='active'
                  AND d.status IN ('upcoming','on_track') AND d.target_date BETWEEN f.fitting_date AND o.wedding_date
                  AND f.is_demo=0 AND o.is_demo=0 AND c.is_demo=0 AND d.is_demo=0",
            'C192'=>"SELECT s.id AS ref,s.service_type AS subject,s.slot_date AS day,s.day_of_week,s.start_time,s.duration_minutes AS minutes
                FROM slots s WHERE s.id=? AND s.version=? AND s.status='open' AND s.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM offers o WHERE o.slot_id=s.id AND o.status IN ('pending','accepted'))",
            'C246'=>"SELECT s.session_code AS ref,s.room_id AS subject,s.session_date AS day,
                    s.start_time,s.end_time,s.start_min,s.end_min
                FROM sessions s JOIN rooms r ON r.id=s.room_id JOIN tracks t ON t.id=s.track_id
                WHERE s.id=? AND s.version=? AND s.status='published' AND s.published_at<>'' AND r.status='active' AND t.status='active'
                  AND s.is_demo=0 AND t.is_demo=0 AND r.is_demo=0 AND s.session_format<>'break'
                  AND NOT EXISTS (SELECT 1 FROM sessions o WHERE o.room_id=r.id AND o.id<>s.id AND o.session_date=s.session_date
                    AND o.status IN ('scheduled','published') AND o.start_min<s.end_min AND s.start_min<o.end_min)",
            'C286'=>"SELECT a.timesheet_id AS ref,a.job_id AS subject,a.hours_hundredths_snapshot AS hours,
                    a.cost_cents_snapshot AS cost,a.cost_rate_cents_snapshot AS rate,a.currency_snapshot AS currency
                FROM approvals a JOIN entries e ON e.id=a.entry_id AND e.job_id=a.job_id AND e.code_id=a.code_id AND e.staff_id=a.staff_id
                JOIN timesheets t ON t.id=a.timesheet_id AND e.timesheet_id=t.id AND t.staff_id=a.staff_id
                JOIN jobs j ON j.id=e.job_id
                WHERE a.id=? AND e.version=? AND a.decision='approved' AND e.status='approved' AND e.approved_at=a.created_at
                  AND a.actor_name=e.approved_by AND e.approved_by<>'' AND e.work_date BETWEEN t.week_start_date AND t.week_end_date
                  AND a.hours_hundredths_snapshot=e.hours_hundredths AND e.approved_cost_cents=a.cost_cents_snapshot
                  AND e.approved_currency=a.currency_snapshot AND e.approved_cost_rate_cents=a.cost_rate_cents_snapshot
                  AND t.status IN ('approved','partially_approved') AND t.payout_status='unpaid' AND j.status='active'
                  AND a.is_demo=0 AND e.is_demo=0 AND t.is_demo=0 AND j.is_demo=0
                  AND a.is_internal=0 AND e.is_internal=0 AND t.is_internal=0 AND j.is_internal=0
                  AND NOT EXISTS (SELECT 1 FROM approvals o WHERE o.entry_id=e.id AND o.id<>a.id AND o.created_at>=a.created_at)",
            'C314'=>"SELECT ch.product_id AS ref,a.room_id AS subject,ch.choice_ref,ch.qty_tenths,ch.sku,u.product_snapshot_json
                FROM choices ch JOIN projects p ON p.id=ch.project_id
                JOIN allowances a ON a.id=ch.allowance_id AND a.project_id=p.id JOIN rooms r ON r.id=a.room_id AND r.project_id=p.id
                JOIN products g ON g.id=ch.product_id AND ch.sku=g.sku
                JOIN approvals u ON u.choice_id=ch.id AND u.allowance_id=a.id AND u.project_id=p.id
                WHERE ch.id=? AND ch.version=? AND ch.status='approved' AND u.decision='approved'
                  AND u.approved_at<>'' AND u.approved_by_id<>'' AND a.status='approved' AND p.status='active' AND g.active=1
                  AND ch.unit_label='each' AND g.unit_label='each' AND a.unit_label='each' AND ch.order_batch_ref=''
                  AND ch.is_demo=0 AND p.is_demo=0 AND g.is_demo=0 AND a.is_demo=0 AND r.is_demo=0 AND u.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM choices o WHERE o.supersedes_choice_id=ch.id)",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
        return self::one($db,$query,$args);
    }

    private static function sailing(PDO $db,array $c,array $r): array
    {
        $s=self::mapping($c,'sailing_ref');
        PolicyFailure::check(($c['quantity_is_passengers']??false)===true,'seat_basis_required',409);
        $start=self::clock($r['day'],$r['start_time'],$c);
        PolicyFailure::check($start->getTimestamp()>time(),'departure_passed',409);
        self::one($db,"SELECT 1 FROM sailings s JOIN vessels v ON v.id=s.vessel_id
            WHERE s.id=? AND s.version=? AND s.sailing_date=? AND s.departure_time=? AND s.status='open'
              AND s.booking_mode='shared_seats' AND s.weather_status='clear' AND s.is_demo=0 AND v.is_demo=0 AND v.status='active'
              AND v.max_passengers>=s.seat_capacity AND s.seat_capacity>=? + COALESCE((SELECT SUM(b.seat_count)
                FROM reservations b WHERE b.sailing_id=s.id AND b.status IN ('confirmed','checked_in')),0)
              AND NOT EXISTS (SELECT 1 FROM reservations b WHERE b.sailing_id=s.id AND b.status IN ('confirmed','checked_in')
                AND b.booking_type='private_charter')",
            [$s['value'],$s['revision'],$r['day'],$r['start_time'],$r['quantity']],'seats_unavailable');
        return [['itinerary_ref'=>$r['ref'],'seat_count'=>$r['quantity']],['sailing_ref'=>$s]];
    }

    private static function fitting(PDO $db,array $c,array $r): array
    {
        $g=self::mapping($c,'garment_ref');
        $start=self::clock($r['day'],$r['start_time'],$c);
        PolicyFailure::check($start->getTimestamp()>time(),'fitting_passed',409);
        self::one($db,"SELECT 1 FROM garments g JOIN tickets t ON t.id=g.ticket_id AND t.customer_id=g.customer_id
            WHERE g.id=? AND g.version=? AND g.due_date=? AND g.garment_type='bridal' AND g.status='awaiting_fitting'
              AND t.status='open' AND t.is_demo=0 AND g.is_demo=0
              AND NOT EXISTS (SELECT 1 FROM fittings f WHERE f.garment_id=g.id AND f.status='scheduled')",
            [$g['value'],$g['revision'],$r['target_date']],'garment_unavailable');
        return [['order_ref'=>self::alias($c,'order_ref',$r['ref']),'fitting_at'=>self::instant($start),
            'due_date'=>$r['target_date']],['garment_ref'=>$g]];
    }

    private static function vacancy(PDO $db,array $c,array $r): array
    {
        PolicyFailure::check(($c['clinic_release']??null)===true && $c['free_capacity']===1,'clinic_policy_required',409);
        $service=self::mapping($c,'resource_ref');
        $start=self::clock($r['day'],$r['start_time'],$c);
        PolicyFailure::check($start->getTimestamp()>$c['capacity_expires_at'] && $start->format('l')===$r['day_of_week']
            && is_int($r['minutes']) && $r['minutes']>0 && $r['minutes']<=1440,'capacity_unavailable',409);
        $end=$start->setTimestamp($start->getTimestamp()+60*$r['minutes']);
        PolicyFailure::check($end->format('Y-m-d')===$r['day'] && $start->getOffset()===$end->getOffset(),'invalid_window',409);
        self::one($db,"SELECT 1 FROM services s WHERE s.id=? AND s.version=? AND s.duration_minutes=?
            AND s.is_demo=0 AND s.status='active'
            AND NOT EXISTS (SELECT 1 FROM openings o WHERE o.service_id=s.id AND o.slot_date=?
                AND o.status IN ('open','offers_sent','booked') AND o.start_time<? AND ?<o.end_time)",
            [$service['value'],$service['revision'],$r['minutes'],$r['day'],$end->format('H:i'),$r['start_time']],'capacity_unavailable');
        return [['slot_ref'=>self::alias($c,'slot_ref',$r['ref']),'start_at'=>self::instant($start),
            'duration_min'=>$r['minutes']],['resource_ref'=>$service]];
    }

    private static function conference(PDO $db,array $c,array $r): array
    {
        $room=self::mapping($c,'room_ref');
        $start=self::clock($r['day'],$r['start_time'],$c);
        $end=self::clock($r['day'],$r['end_time'],$c);
        foreach ([[$start,'start_min'],[$end,'end_min']] as [$time,$key]) {
            PolicyFailure::check($r[$key]===60*(int)$time->format('H')+(int)$time->format('i'),'time_mismatch',409);
        }
        PolicyFailure::check($end>$start && $start->getTimestamp()>time(),'invalid_window',409);
        self::one($db,"SELECT 1 FROM rooms r WHERE r.id=? AND r.version=? AND r.status='operational' AND r.is_demo=0
            AND NOT EXISTS (SELECT 1 FROM events e WHERE e.room_id=r.id AND e.event_date=? AND e.status NOT IN ('cancelled','archived')
                AND e.start_time<? AND ?<e.end_time)",
            [$room['value'],$room['revision'],$r['day'],$r['end_time'],$r['start_time']],'room_unavailable');
        return [['session_ref'=>$r['ref'],'start_at'=>self::instant($start),'end_at'=>self::instant($end)],['room_ref'=>$room]];
    }

    private static function labour(PDO $db,array $c,array $r): array
    {
        $job=self::mapping($c,'job_ref');
        PolicyFailure::check(($c['mapped_timesheet']??null)===$r['ref'] && ($c['cost_source']??null)==='approved_entry'
            && ($c['existing_labour_checked']??null)===true,'approved_labour_required',409);
        $hours=$r['hours'];
        PolicyFailure::check(is_int($hours) && $hours>0 && $hours<=2400 && $hours%5===0,'inexact_minutes',409);
        PolicyFailure::check(is_int($r['rate']) && $r['rate']>0 && $r['rate']<=intdiv(PHP_INT_MAX-50,$hours)
            && $r['cost']===intdiv($hours*$r['rate']+50,100) && $r['cost']>0,'amount_mismatch',409);
        PolicyFailure::check(($c['currency']??null)==='AUD' && $r['currency']==='AUD','currency_mismatch',409);
        self::one($db,"SELECT 1 FROM jobs j JOIN settings s ON s.id=1
            WHERE j.id=? AND j.version=? AND j.status='active' AND s.currency='AUD' AND j.is_demo=0 AND j.is_internal=0
              AND NOT EXISTS (SELECT 1 FROM reviews r WHERE r.job_id=j.id AND r.status='finalised')",
            [$job['value'],$job['revision']],'job_locked');
        return [['period_ref'=>self::alias($c,'period_ref',$r['ref']),'duration_min'=>intdiv($hours,5)*3,
            'cost_minor'=>$r['cost'],'currency'=>'AUD'],['job_ref'=>$job]];
    }

    private static function furnishing(PDO $db,array $c,array $r): array
    {
        $room=self::mapping($c,'room_ref');
        $product=self::mapping($c,'product_ref');
        $q=$r['qty_tenths'];
        PolicyFailure::check(is_int($q) && $q>0 && $q%10===0,'unrepresentable_quantity',409);
        $approval=json_decode($r['product_snapshot_json'],true);
        PolicyFailure::check(($c['mapped_product']??null)===$r['ref'] && is_array($approval) && ($approval['sku']??null)===$r['sku']
            && ($approval['unit_label']??null)==='each' && ($approval['choice_ref']??null)===$r['choice_ref']
            && ($approval['qty_display']??null)===intdiv($q,10).'.0','approval_mismatch',409);
        self::one($db,"SELECT 1 FROM products p JOIN rooms r ON r.id=p.room_id
            WHERE r.id=? AND r.version=? AND p.id=? AND p.version=? AND p.required_qty=? AND p.unit_label='each'
              AND p.status='options_open' AND r.status='specifying' AND p.is_demo=0 AND r.is_demo=0 AND p.is_internal=0
              AND NOT EXISTS (SELECT 1 FROM options o WHERE o.product_id=p.id AND o.status IN ('proposed','approved'))",
            [$room['value'],$room['revision'],$product['value'],$product['revision'],intdiv($q,10)],'sourcing_unavailable');
        return [['product_ref'=>$r['ref'],'quantity'=>(string)intdiv($q,10),'unit'=>'each'],['room_ref'=>$room]];
    }
}
