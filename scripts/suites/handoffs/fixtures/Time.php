<?php
declare(strict_types=1);
namespace App\Handoff;

use PDO;

final class TimeFixture
{
    private static function site(PDO $db,string $start,string $end,string $day,string $person): void
    {
        $locked='2026-01-05T04:00:00Z';
        $snapshot=json_encode(['captured_at'=>$locked,'visit_ref'=>'VISIT-1','visit_date'=>$day,'electrician_name'=>$person,
            'licence_number'=>'EL-1','site'=>['id'=>'1'],'board'=>['id'=>'1'],'circuits'=>[['id'=>'1','label'=>'Test circuit']]],
            JSON_THROW_ON_ERROR);
        $test=['id'=>'1','visit_id'=>'1','board_id'=>'1','circuit_id'=>'1','board_label_snapshot'=>'Board A',
            'circuit_number_snapshot'=>'C1','circuit_label_snapshot'=>'Test circuit','circuit_type_snapshot'=>'power',
            'breaker_amps_snapshot'=>20,'breaker_curve_snapshot'=>'C','rcd_type_snapshot'=>'RCBO_Type_A','rcd_rating_ma_snapshot'=>30,
            'cable_size_mm2_snapshot'=>'2.5','cable_unit_snapshot'=>'mm2','insulation_mohm'=>'','earth_continuity_ohm'=>'',
            'rcd_trip_time_ms'=>null,'polarity_result'=>'pass','fault_loop_ohm'=>'','visual_check'=>'pass','overall_result'=>'pass',
            'test_notes'=>'','is_demo'=>0,'created_at'=>$start,'updated_at'=>$end];
        $canonical=['id'=>'1','visit_id'=>'1','visit_ref'=>'','visit_date'=>'','visit_status'=>'']+$test;
        $hash=hash('sha256',$snapshot.'|'.json_encode([$canonical],JSON_THROW_ON_ERROR));
        Rows::fill($db,[
            'boards'=>['board_label'=>'Board A'],
            'circuits'=>['circuit_number'=>'C1','label'=>'Test circuit'],
            'visits'=>['visit_ref'=>'VISIT-1','visit_date'=>$day,'status'=>'finalised','electrician_name'=>$person,
                'licence_number'=>'EL-1','board_snapshot_json'=>$snapshot,'snapshot_hash'=>$hash,'snapshot_locked_at'=>$locked],
            'visit_circuit_tests'=>$test
        ]);
    }

    public static function seed(string $route,PDO $a,PDO $b): array
    {
        $day='2026-01-05';
        $start='2026-01-05T01:00:00Z';
        $end='2026-01-05T02:30:00Z';
        $person='Test Worker';
        $input=['timeApprovalRef'=>'TIME-001','approverRef'=>'SUP-002','staffId'=>'1','staffCode'=>'STAFF-001',
            'jobId'=>'1','jobCode'=>'JOB-001','costCodeId'=>'1','costCode'=>'LAB','workDate'=>$day,
            'approvedAt'=>'2026-01-07T02:00:00Z','approvedMinutes'=>90,'confirmSignedWork'=>true,'confirmWorkerMapping'=>true];
        $bad=[['timeApprovalRef'=>''],['approverRef'=>''],['staffId'=>''],['jobCode'=>''],['approvedMinutes'=>'90'],
            ['approvedMinutes'=>0],['approvedMinutes'=>91],['approvedMinutes'=>120],['workDate'=>'2026-01-06'],
            ['approvedAt'=>'2026-01-01T05:00:00Z'],['confirmSignedWork'=>false],['confirmWorkerMapping'=>false]];
        $staleTarget="UPDATE timesheets SET status='submitted' WHERE id='1'";
        if ($route==='C026') {
            self::site($a,$start,$end,$day,$person);
            $input+=['startedAt'=>$start,'finishedAt'=>$end,'licenceNumber'=>'EL-1','utcOffsetMinutes'=>660];
            $bad=[...$bad,['licenceNumber'=>'OTHER'],['utcOffsetMinutes'=>-720],['startedAt'=>$end]];
            $staleSource="UPDATE boards SET status='decommissioned' WHERE id='1'";
        } elseif ($route==='C356') {
            Rows::fill($a,[
                'work_centres'=>['name'=>'Assembly'],
                'operations'=>['operation_name'=>'Routing','seq_no'=>1],
                'orders'=>['status'=>'in_progress','order_date'=>'2026-01-01','planned_qty'=>3,'due_date'=>'2026-01-30'],
                'batches'=>['operation_id'=>'1','status'=>'in_progress','actual_mins'=>90,'seq_no'=>1,'good_qty'=>1,
                    'work_centre_name_snapshot'=>'Assembly','operation_name_snapshot'=>'Routing'],
                'work_logs'=>['operator_name'=>$person,'good_qty'=>1,'log_date'=>$day,'minutes_spent'=>90,'created_at'=>$end]
            ]);
            $input+=['operationId'=>'1','orderId'=>'1'];
            $bad=[...$bad,['operationId'=>'wrong'],['orderId'=>'wrong']];
            $staleSource="UPDATE orders SET status='cancelled' WHERE id='1'";
            $staleTarget="UPDATE jobs SET status='closed' WHERE id='1'";
        } elseif ($route==='C388') {
            Rows::fill($a,[
                'workers'=>['full_name'=>$person],
                'visits'=>['status'=>'completed','visit_date'=>$day,'scheduled_start_at'=>$start,'scheduled_end_at'=>$end,
                    'arrived_at'=>$start,'departed_at'=>$end,'agreed_minutes'=>90,'delivered_minutes'=>90],
                'time_entries'=>['clock_in_at'=>$start,'clock_out_at'=>$end,'minutes'=>90,'entry_type'=>'visit_log','status'=>'recorded']
            ]);
            $input+=['workerId'=>'1','utcOffsetMinutes'=>660];
            $bad=[...$bad,['workerId'=>'other'],['utcOffsetMinutes'=>-720]];
            $staleSource="UPDATE visits SET status='cancelled',delivered_minutes=0 WHERE id='1'";
            $staleTarget="UPDATE staff SET staff_code='OTHER' WHERE id='1'";
        } elseif ($route==='C389') {
            $session=['mode'=>'on_site','session_date'=>$day,'start_time'=>'12:00','end_time'=>'13:30','start_min'=>720,'end_min'=>810];
            Rows::fill($a,[
                'interpreters'=>['full_name'=>$person],
                'requests'=>$session+['status'=>'fulfilled','duration_min'=>90],
                'bookings'=>$session+['status'=>'completed','completed_at'=>$end,'actual_minutes'=>90,'approved_time_status'=>'approved',
                    'effective_start_min'=>720,'effective_end_min'=>810],
                'times'=>['work_date'=>$day,'actual_start_time'=>'12:00','actual_end_time'=>'13:30','actual_minutes'=>90,
                    'billable_minutes'=>120,'approval_status'=>'approved','approved_date'=>'2026-01-06','approved_by'=>'Test officer']
            ]);
            $input+=['workerId'=>'1'];
            $bad[]=['workerId'=>'other'];
            $staleSource="UPDATE times SET approval_status='voided' WHERE id='1'";
            $staleTarget="UPDATE timesheets SET week_start_date='2026-01-12',week_end_date='2026-01-18' WHERE id='1'";
        } elseif ($route==='C402') {
            require_once __DIR__.'/Learning.php';
            LearningFixture::signedEntry($a);
            $input+=['workerId'=>'1'];
            $bad=[...$bad,['workerId'=>'other'],['approvedAt'=>'2026-01-06T00:00:00Z']];
            $staleSource="UPDATE categories SET status='archived' WHERE id='1'";
            $staleTarget="UPDATE codes SET status='inactive' WHERE id='1'";
        } else {
            throw new \DomainException();
        }
        Rows::fill($b,[
            'staff'=>['staff_code'=>'STAFF-001','full_name'=>$person],
            'jobs'=>['job_code'=>'JOB-001','status'=>'active'],
            'codes'=>['code'=>'LAB','category'=>'labour'],
            'timesheets'=>['staff_id'=>'1','status'=>'draft','week_start_date'=>$day,'week_end_date'=>'2026-01-11']
        ]);
        return ['key'=>'1','target'=>'1','input'=>$input,'invalid'=>array_map(fn($patch)=>$patch+$input,$bad),
            'staleSource'=>$staleSource,'staleTarget'=>$staleTarget];
    }
}
