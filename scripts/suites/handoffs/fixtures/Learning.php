<?php
declare(strict_types=1);
namespace App\Handoff;

use PDO;

final class LearningFixture
{
    /** Disposable data with the native FL-167 digest format, shared with the time rule. */
    public static function signedEntry(PDO $db): void
    {
        $day='2026-01-05';
        $stamp='2026-01-06T02:00:00Z';
        $digest=hash('sha256',implode('|',['FL167-SIGNED-V1','1',1,'1','1','1',$day,90,'Workshop activity','Site A',1,$stamp]));
        Rows::fill($db,[
            'supervisors'=>['trade_licence_no'=>'TEST-001','full_name'=>'Test Supervisor'],
            'apprentices'=>['start_date'=>'2025-01-01','primary_supervisor_id'=>'1','full_name'=>'Test Worker'],
            'categories'=>['category_code'=>'LAB','qualification_unit'=>'LAB01'],
            'entries'=>['root_entry_id'=>'1','entry_code'=>'ACT-001','status'=>'submitted','work_date'=>$day,
                'week_commencing'=>$day,'duration_minutes'=>90,'activity_summary'=>'Workshop activity','site_location'=>'Site A',
                'submitted_at'=>'2026-01-05T09:00:00Z'],
            'evidence'=>['entry_id'=>'1','evidence_type'=>'job_sheet','status'=>'active'],
            'decisions'=>['decision_code'=>'DEC-001','root_entry_id'=>'1','decision'=>'approved','decided_at'=>$stamp,
                'decided_date'=>'2026-01-06','decided_by_name'=>'Test Supervisor','decided_by_role'=>'supervisor',
                'supervisor_licence_snapshot'=>'TEST-001','signed_category_code'=>'LAB','signed_work_date'=>$day,
                'signed_duration_minutes'=>90,'signed_activity_summary'=>'Workshop activity','signed_site_location'=>'Site A',
                'signed_evidence_count'=>1,'signed_hash'=>$digest]
        ]);
        // FL-167 locks evidence as soon as the decision is linked to an approved entry.
        $approve=$db->prepare("UPDATE entries SET status='approved',signed_at=?,signed_decision_id='1',
            version=version+1,updated_at=? WHERE id='1' AND status='submitted'");
        $approve->execute([$stamp,$stamp]);
        if ($approve->rowCount()!==1) throw new \RuntimeException('FL-167 sign-off fixture failed');
    }

    public static function seed(string $route,PDO $a,PDO $b): array
    {
        $course=$route==='C220';
        $code=$course?'CERT-001':'DEC-001';
        $day=$course?'2026-01-06':'2026-01-05';
        $until=gmdate('Y-m-d',time()+180*86400);
        $input=['staffId'=>'1','roleId'=>'1','skillId'=>'1','reviewId'=>'1','reviewVersion'=>1,
            'validFrom'=>'2026-01-07','validUntil'=>$until,'sourcePerson'=>'1','sourceSubject'=>'1',
            'confirmAssessment'=>true,'verificationRef'=>$code];
        $bad=[['confirmAssessment'=>false],['sourcePerson'=>'2'],['sourceSubject'=>'2'],['verificationRef'=>'WRONG'],
            ['validFrom'=>'2090-01-01'],['validUntil'=>'2024-01-01'],['reviewVersion'=>'1'],['skillId'=>'']];
        if ($course) {
            Rows::fill($a,[
                'participants'=>['participant_code'=>'LEARNER-1'],
                'courses'=>['title'=>'Skill course','attendance_threshold_pct'=>80,'start_date'=>'2026-01-05',
                    'end_date'=>'2026-01-05','status'=>'completed'],
                'sessions'=>['session_date'=>'2026-01-05','status'=>'completed'],
                'registrations'=>['status'=>'completed','attended_sessions'=>1,'total_sessions'=>1,'attendance_bps'=>10000,
                    'review_status'=>'certified'],
                'attendance'=>['mark'=>'present','minutes_attended'=>120],
                'certificates'=>['certificate_number'=>$code,'course_title_snapshot'=>'Skill course','status'=>'issued',
                    'issued_date'=>$day,'issued_by'=>'Course coordinator','verification_code'=>'DEMO-CHECK-1',
                    'attended_sessions_snapshot'=>1,'total_sessions_snapshot'=>1,'attendance_bps_snapshot'=>10000,
                    'threshold_pct_snapshot'=>80,'issuance_basis'=>'threshold_met']
            ]);
            $input+=['issuedAt'=>'2026-01-05T19:00:00Z','utcOffsetMinutes'=>660,'confirmIssueInstant'=>true];
            $bad=[...$bad,['issuedAt'=>'2026-01-06'],['issuedAt'=>'2026-01-01T00:00:00Z'],
                ['utcOffsetMinutes'=>0],['utcOffsetMinutes'=>'660'],['confirmIssueInstant'=>false]];
            $staleSource="UPDATE certificates SET status='revoked',revoked_at='2026-01-08T01:00:00Z' WHERE id='1'";
            $staleTarget="UPDATE reviews SET outcome='expired' WHERE id='1'";
        } else {
            self::signedEntry($a);
            $staleSource="UPDATE supervisors SET status='archived' WHERE id='1'";
            $staleTarget="UPDATE evidence SET status='superseded' WHERE id='1'";
        }
        Rows::fill($b,[
            'roles'=>['role_code'=>'LAB-ROLE'],
            'staff'=>['role_id'=>'1','employment_start_date'=>'2025-01-01'],
            'skills'=>['skill_code'=>'SKILL-001','unit_code'=>'LAB01','requires_practical_assessment'=>$course?0:1,
                'assessment_method'=>$course?'licence_verification':'practical_observation'],
            'requirements'=>['role_id'=>'1','skill_id'=>'1'],
            'evidence'=>['evidence_type'=>$course?'certificate_upload':'workplace_observation','evidence_date'=>$day,
                'certificate_ref'=>$course?$code:'','status'=>'reviewed'],
            'reviews'=>['outcome'=>'competent','review_date'=>'2026-01-07','valid_until_date'=>$until,
                'assessor_name'=>'Test Assessor','verification_ref'=>$code]
        ]);
        return ['key'=>'1','target'=>'1','input'=>$input,'invalid'=>array_map(fn($patch)=>$patch+$input,$bad),
            'staleSource'=>$staleSource,'staleTarget'=>$staleTarget];
    }
}
