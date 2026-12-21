<?php
declare(strict_types=1);
namespace App\Handoff;

use PDO;

/** Only an independently approved work day may reach review on a blank FL-234 day. */
final class Time extends Rule
{
    private static function interval(mixed $start,mixed $end,mixed $offset,array $input): void
    {
        self::ok(is_int($offset) && $offset>=-720 && $offset<=840);
        $from=new \DateTimeImmutable(self::instant($start));
        $to=new \DateTimeImmutable(self::instant($end));
        self::ok($to->getTimestamp()-$from->getTimestamp()===$input['approvedMinutes']*60
            && $from->modify($offset.' minutes')->format('Y-m-d')===$input['workDate']
            && $to->modify($offset.' minutes')->format('Y-m-d')===$input['workDate']
            && $end<=$input['approvedAt']);
    }

    private static function visit(PDO $db,string $key,array $input): array
    {
        $v=self::one($db,"SELECT v.id,v.visit_ref,v.version,v.visit_date,v.site_id,v.board_id,v.snapshot_locked_at,
                v.electrician_name person,v.licence_number,v.snapshot_hash,v.board_snapshot_json,
                b.version board_version,s.version site_version
            FROM visits v JOIN boards b ON b.id=v.board_id AND b.site_id=v.site_id JOIN sites s ON s.id=v.site_id
            WHERE v.id=? AND v.status='finalised' AND v.licence_number<>'' AND b.status='active' AND s.status='active'
                AND v.is_demo=0 AND b.is_demo=0 AND s.is_demo=0",[$key]);
        $archive=json_decode($v['board_snapshot_json'],true,64);
        self::ok(is_array($archive) && ($archive['visit_ref']??null)===$v['visit_ref']
            && ($archive['site']['id']??null)===$v['site_id'] && ($archive['board']['id']??null)===$v['board_id']
            && ($archive['electrician_name']??null)===$v['person'] && ($archive['licence_number']??null)===$v['licence_number']
            && ($archive['visit_date']??null)===$v['visit_date'] && $v['visit_date']===$input['workDate']
            && ($archive['captured_at']??null)===self::instant($v['snapshot_locked_at'])
            && $v['snapshot_locked_at']<=$input['approvedAt'] && $input['licenceNumber']===$v['licence_number']);
        // FL-013 finalisation uses the canonical test columns in this order, before enriching them with visit details.
        $q=$db->prepare("SELECT id,visit_id,'' visit_ref,'' visit_date,'' visit_status,board_id,circuit_id,board_label_snapshot,
            circuit_number_snapshot,circuit_label_snapshot,circuit_type_snapshot,breaker_amps_snapshot,breaker_curve_snapshot,
            rcd_type_snapshot,rcd_rating_ma_snapshot,cable_size_mm2_snapshot,cable_unit_snapshot,insulation_mohm,earth_continuity_ohm,
            rcd_trip_time_ms,polarity_result,fault_loop_ohm,visual_check,overall_result,test_notes,is_demo,created_at,updated_at
            FROM visit_circuit_tests WHERE visit_id=? ORDER BY circuit_number_snapshot ASC,created_at ASC");
        $q->execute([$key]);
        $tests=$q->fetchAll(PDO::FETCH_ASSOC);
        self::ok($tests!==[]);
        foreach ($tests as $test) self::ok($test['is_demo']===0 && $test['board_id']===$v['board_id']);
        $canonical=json_encode($tests,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        self::ok(hash_equals($v['snapshot_hash'],hash('sha256',$v['board_snapshot_json'].'|'.$canonical)));
        unset($v['board_snapshot_json'],$v['licence_number']);
        // Work duration comes from the external time authority. The visit lock only proves finalisation.
        self::interval($input['startedAt'],$input['finishedAt'],$input['utcOffsetMinutes'],$input);
        return $v;
    }

    private static function factory(PDO $db,string $key,array $input): array
    {
        $r=self::one($db,"SELECT w.id,w.order_id,w.batch_id,w.work_centre_id,w.operator_name person,w.minutes_spent,
                w.log_date,w.created_at,w.good_qty,w.rejected_qty,w.rework_qty,b.version batch_version,b.operation_id,
                b.actual_mins,o.order_date,o.version order_version,p.version operation_version,c.version centre_version
            FROM work_logs w JOIN batches b ON b.id=w.batch_id AND b.order_id=w.order_id AND b.work_centre_id=w.work_centre_id
                JOIN orders o ON o.id=w.order_id
                JOIN operations p ON p.id=b.operation_id AND p.product_id=o.product_id AND p.work_centre_id=b.work_centre_id
                    AND p.seq_no=b.seq_no AND p.operation_name=b.operation_name_snapshot
                JOIN work_centres c ON c.id=w.work_centre_id
            WHERE w.id=? AND o.status IN ('in_progress','completed') AND b.status IN ('in_progress','completed')
                AND p.status='active' AND c.status='active' AND w.good_qty+w.rejected_qty+w.rework_qty>0
                AND b.actual_mins=(SELECT sum(t.minutes_spent) FROM work_logs t WHERE t.batch_id=b.id)
                AND w.is_demo=0 AND b.is_demo=0 AND o.is_demo=0 AND p.is_demo=0 AND c.is_demo=0",[$key]);
        self::ok($r['minutes_spent']===$input['approvedMinutes'] && $r['log_date']===$input['workDate']
            && self::day($r['order_date'])<=$r['log_date'] && self::instant($r['created_at'])<=$input['approvedAt']
            && $r['operation_id']===$input['operationId'] && $r['order_id']===$input['orderId']);
        return $r;
    }

    private static function care(PDO $db,string $key,array $input): array
    {
        $r=self::one($db,"SELECT t.id,t.version,t.worker_id,t.clock_in_at,t.clock_out_at,t.minutes,t.visit_id,
                v.version visit_version,v.visit_date,w.full_name person,w.version worker_version
            FROM time_entries t JOIN visits v ON v.id=t.visit_id AND v.worker_id=t.worker_id AND v.client_id=t.client_id
                JOIN workers w ON w.id=t.worker_id
            WHERE t.id=? AND t.status='recorded' AND t.entry_type='visit_log' AND t.void_reason=''
                AND v.status='completed' AND v.cancelled_at='' AND v.arrived_at=t.clock_in_at AND v.departed_at=t.clock_out_at
                AND v.delivered_minutes=t.minutes AND w.status='active'
                AND t.is_demo=0 AND v.is_demo=0 AND w.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM time_entries x WHERE x.visit_id=v.id AND x.id<>t.id AND x.status='recorded')
                AND NOT EXISTS (SELECT 1 FROM exceptions x WHERE x.visit_id=v.id AND x.status='open')",[$key]);
        self::ok($r['worker_id']===$input['workerId'] && $r['minutes']===$input['approvedMinutes']
            && $r['visit_date']===$input['workDate']);
        self::interval($r['clock_in_at'],$r['clock_out_at'],$input['utcOffsetMinutes'],$input);
        return $r;
    }

    private static function minute(string $clock): int
    {
        self::ok(preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/D',$clock,$m)===1);
        return (int)$m[1]*60+(int)$m[2];
    }

    private static function interpreter(PDO $db,string $key,array $input): array
    {
        $r=self::one($db,"SELECT t.id,t.version,t.interpreter_id,t.work_date,t.actual_start_time,t.actual_end_time,t.actual_minutes,
                t.approved_date,t.booking_id,b.version booking_version,b.completed_at,w.full_name person,
                w.version worker_version,q.id request_id,q.version request_version
            FROM times t JOIN bookings b ON b.id=t.booking_id AND b.interpreter_id=t.interpreter_id AND b.clinic_id=t.clinic_id
                JOIN interpreters w ON w.id=b.interpreter_id
                JOIN requests q ON q.id=b.request_id AND q.clinic_id=b.clinic_id AND q.language_id=b.language_id
            WHERE t.id=? AND t.approval_status='approved' AND t.approved_by<>'' AND t.void_reason=''
                AND b.status='completed' AND b.session_date=t.work_date AND b.actual_minutes=t.actual_minutes
                AND b.approved_time_status='approved' AND q.status='fulfilled' AND q.session_date=b.session_date
                AND w.status='active' AND t.is_demo=0 AND b.is_demo=0 AND w.is_demo=0 AND q.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM times x WHERE x.booking_id=b.id AND x.id<>t.id AND x.approval_status<>'voided')",[$key]);
        self::ok($r['interpreter_id']===$input['workerId'] && $r['work_date']===$input['workDate']
            && $r['actual_minutes']===$input['approvedMinutes']
            && self::minute($r['actual_end_time'])-self::minute($r['actual_start_time'])===$r['actual_minutes']
            && self::day($r['approved_date'])>=$r['work_date'] && $r['approved_date']<=substr($input['approvedAt'],0,10)
            && self::instant($r['completed_at'])<=$input['approvedAt']);
        return $r;
    }

    public static function source(string $route,PDO $db,string $key,array $input): array
    {
        self::ref($key);
        $extra=match($route) {
            'C026'=>['startedAt','finishedAt','licenceNumber','utcOffsetMinutes'],
            'C356'=>['orderId','operationId'],
            'C388'=>['workerId','utcOffsetMinutes'],
            'C389','C402'=>['workerId'],
            default=>throw new \DomainException(),
        };
        $refs=['timeApprovalRef','approverRef','staffId','staffCode','jobId','jobCode','costCodeId','costCode'];
        self::keys($input,[...$extra,...$refs,'workDate','approvedAt','approvedMinutes','confirmSignedWork','confirmWorkerMapping']);
        foreach ($refs as $name) self::ref($input[$name]);
        $minutes=self::positive($input['approvedMinutes']);
        $day=self::day($input['workDate']);
        $stamp=self::instant($input['approvedAt']);
        // FL-234 stores integer hundredths of an hour. Never round an approved duration.
        self::ok($minutes<=1440 && $minutes*100%60===0 && $input['confirmSignedWork']===true
            && $input['confirmWorkerMapping']===true && $day<=substr($stamp,0,10) && $stamp<=gmdate('Y-m-d\TH:i:s\Z'));
        $claim=$key;
        $job=$input['jobId'];
        if ($route==='C402') {
            require_once __DIR__.'/Learning.php';
            $snapshot=Learning::signedEntry($db,$key,false);
            $e=$snapshot[0];
            self::ok($e['apprentice_id']===$input['workerId'] && $e['work_date']===$day
                && $e['duration_minutes']===$minutes && $e['decided_at']<=$stamp);
            $person=self::one($db,"SELECT full_name FROM apprentices WHERE id=? AND status='active' AND is_demo=0",
                [$e['apprentice_id']])['full_name'];
            $claim=self::ref($e['root_entry_id']);
        } else {
            $record=match($route) {
                'C026'=>self::visit($db,$key,$input),
                'C356'=>self::factory($db,$key,$input),
                'C388'=>self::care($db,$key,$input),
                'C389'=>self::interpreter($db,$key,$input),
                default=>throw new \DomainException(),
            };
            $person=$record['person'];
            unset($record['person']);
            $snapshot=[$record];
        }
        self::ok(trim($person)!=='');
        $match=['staffId'=>$input['staffId'],'staffCode'=>$input['staffCode'],'jobCode'=>$input['jobCode'],
            'costCodeId'=>$input['costCodeId'],'costCode'=>$input['costCode'],'day'=>$day,'person'=>hash('sha256',$person)];
        $facts=match($route) {
            'C026'=>['job_ref'=>$job,'work_date'=>$day,'duration_min'=>$minutes],
            'C356'=>['job_ref'=>$job,'operation_ref'=>self::ref($input['operationId']),'duration_min'=>$minutes],
            default=>['worker_ref'=>self::ref($input['workerId']),'job_ref'=>$job,'duration_min'=>$minutes]
        };
        return compact('facts','match','snapshot','claim');
    }

    public static function target(string $route,PDO $db,string $key,array $facts,array $match): array
    {
        self::ok(in_array($route,self::GROUPS['Time'],true));
        $day=self::day($match['day']);
        $minutes=self::positive($facts['duration_min']);
        self::ok($day<=gmdate('Y-m-d') && $minutes<=1440 && $minutes*100%60===0
            && ($route!=='C026' || $day===$facts['work_date']));
        // The owning reviewer chooses this exact staff week. A pre-existing day, even a
        // rejected row, needs manual reconciliation instead of another draft.
        $sheet=self::one($db,"SELECT t.id,t.version,t.staff_id,t.week_start_date,t.week_end_date,
                s.staff_code,s.full_name,s.version staff_version,j.id job_id,j.job_code,j.version job_version,
                c.id code_id,c.code,c.version code_version,f.week_start_day,f.version settings_version
            FROM timesheets t JOIN staff s ON s.id=t.staff_id JOIN jobs j ON j.id=? JOIN codes c ON c.id=?
                JOIN settings f ON f.id=1
            WHERE t.id=? AND t.staff_id=? AND t.status='draft' AND t.submitted_at='' AND t.exported_at=''
                AND t.payout_status='unpaid' AND t.paid_at='' AND t.voided_at='' AND t.finance_batch_ref=''
                AND s.status='active' AND j.status='active' AND j.closed_at='' AND c.status='active' AND c.category='labour'
                AND s.is_demo=0 AND t.is_demo=0 AND j.is_demo=0 AND c.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM entries e WHERE (e.staff_id=s.id OR e.timesheet_id=t.id) AND e.work_date=?)
                AND NOT EXISTS (SELECT 1 FROM timesheets n WHERE n.id<>t.id AND n.staff_id=s.id AND n.is_demo=0
                    AND ? BETWEEN n.week_start_date AND n.week_end_date)",
            [self::ref($facts['job_ref']),$match['costCodeId'],$key,$match['staffId'],$day,$day]);
        $week=new \DateTimeImmutable(self::day($sheet['week_start_date']),new \DateTimeZone('UTC'));
        self::ok(strtolower($week->format('l'))===$sheet['week_start_day']
            && $week->modify('+6 days')->format('Y-m-d')===self::day($sheet['week_end_date'])
            && $day>=$sheet['week_start_date'] && $day<=$sheet['week_end_date']
            && $sheet['staff_code']===$match['staffCode'] && $sheet['job_code']===$match['jobCode']
            && $sheet['code']===$match['costCode'] && hash('sha256',$sheet['full_name'])===$match['person']);
        unset($sheet['full_name']);
        return [$sheet];
    }
}
