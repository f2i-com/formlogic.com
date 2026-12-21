<?php
declare(strict_types=1);
namespace App\Handoff;

use PDO;
use DomainException;

final class StaffingFixture
{
    private static function request(PDO $db,string $day): void
    {
        Rows::fill($db,[
            'requests'=>['request_code'=>'REQ-01','shift_date'=>$day,'role_title'=>'Untrusted free text',
                'start_time'=>'09:00','end_time'=>'17:00','shift_minutes'=>480,'requested_positions'=>2,
                'filled_positions'=>0,'open_vacancies'=>2,'status'=>'open'],
            'sites'=>['site_code'=>'SITE-01','status'=>'active'],
            'clients'=>['status'=>'active']
        ]);
    }

    public static function seed(string $route,PDO $a,PDO $b): array
    {
        $day=gmdate('Y-m-d',time()+14*86400);
        $yesterday=gmdate('Y-m-d',time()-86400);
        $today=gmdate('Y-m-d');
        $last=gmdate('Y-m-d',time()+30*86400);
        $published=gmdate('Y-m-d\TH:i:s\Z',time()-60);
        if ($route==='C282') {
            Rows::fill($a,[
                'cohorts'=>['status'=>'active','start_date'=>$yesterday,'end_date'=>$last,'midpoint_review_date'=>$day],
                'mentees'=>['owner_user_id'=>'user1','status'=>'matched','start_date'=>$today],
                'matches'=>['mentee_user_id'=>'user1','status'=>'active'],
                'actions'=>['mentee_user_id'=>'user1','category'=>'induction_task','assignee_party'=>'mentee',
                    'due_date'=>$day,'status'=>'open']
            ]);
            Rows::fill($b,[
                'starters'=>['starter_code'=>'START-01','owner_user_id'=>'user1','status'=>'in_preparation',
                    'start_date'=>$day,'original_start_date'=>$day],
                'tasks'=>['task_code'=>'TASK-01','category'=>'induction_buddy','department_queue'=>'team_lead',
                    'due_date'=>$day,'original_due_date'=>$day,'status'=>'pending','owner_user_id'=>'user1'],
                'assignments'=>['department_queue'=>'team_lead','assignment_code'=>'TEAM-01',
                    'assignee_name'=>'Example mentor','assigned_at'=>$published,'status'=>'assigned','owner_user_id'=>'user1']
            ]);
            $input=['starterCode'=>'START-01','taskCode'=>'TASK-01','taskVersion'=>1,'assignmentCode'=>'TEAM-01',
                'assignmentVersion'=>1,'confirmedRecipient'=>true,'confirmedInduction'=>true];
            $invalid=[['confirmedRecipient'=>false],['confirmedInduction'=>1],['taskCode'=>'bad/ref'],
                ['taskVersion'=>0],['assignmentVersion'=>'1'],['name'=>'private']];
            $invalidTarget=[['starterCode'=>'START-02'],['taskCode'=>'TASK-02'],['taskVersion'=>2],
                ['assignmentCode'=>'TEAM-02'],['assignmentVersion'=>2]];
            $staleSource="UPDATE actions SET status='completed'";
            $staleTarget="UPDATE starters SET owner_user_id='unrelated'";
        } elseif ($route==='C442') {
            self::request($a,$day);
            Rows::fill($b,[
                'roles'=>['role_code'=>'ROL-01','status'=>'active'],
                'skills'=>['skill_code'=>'SK-01','status'=>'active'],
                'requirements'=>['priority'=>'mandatory','status'=>'active']
            ]);
            $input=['publicationCode'=>'PUB-01','publicationRevision'=>1,'publishedAt'=>$published,'requestVersion'=>1,
                'roleCode'=>'ROL-01','roleVersion'=>1,'skillCode'=>'SK-01','skillVersion'=>1,'requirementVersion'=>1,
                'confirmedPublication'=>true,'confirmedLookupOnly'=>true];
            $invalid=[['confirmedPublication'=>false],['confirmedLookupOnly'=>false],['publicationRevision'=>0],
                ['roleCode'=>'Untrusted free text'],['skillCode'=>''],['publishedAt'=>$day.'T00:00:00Z'],
                ['requestVersion'=>2],['requirementVersion'=>'1'],['workerCode'=>'private']];
            $invalidTarget=[['roleCode'=>'ROL-02'],['skillCode'=>'SK-02'],['skillVersion'=>2],
                ['roleVersion'=>2],['requirementVersion'=>2]];
            $staleSource="UPDATE requests SET status='cancelled'";
            $staleTarget='UPDATE skills SET version=version+1';
        } elseif ($route==='C447') {
            Rows::fill($a,[
                'teams'=>['status'=>'active'],
                'members'=>['member_code'=>'W1','status'=>'active'],
                'periods'=>['period_code'=>'P1','start_date'=>$today,'end_date'=>$last,'submission_deadline'=>$yesterday,
                    'status'=>'published','publish_count'=>1,'published_at'=>gmdate('Y-m-d\TH:i:s\Z',time()-120),
                    'published_by'=>'Test'],
                'minimums'=>['status'=>'active','is_mandatory'=>1,'is_blackout'=>0,'min_staff_required'=>3,
                    'start_date'=>$day,'end_date'=>$day]
            ]);
            self::request($b,$day);
            $input=['rosterRef'=>'ROSTER-01','rosterRevision'=>1,'publishedAt'=>$published,'roleCode'=>'ROL-01',
                'siteCode'=>'SITE-01','startAt'=>$day.'T09:00:00Z','endAt'=>$day.'T17:00:00Z','zone'=>'UTC',
                'assignedMemberCodes'=>['W1'],'shortageCount'=>2,'requestCode'=>'REQ-01','requestVersion'=>1,
                'confirmedSingleRole'=>true,'confirmedRoster'=>true,'confirmedAbsences'=>true,'confirmedNoDuplicate'=>true];
            $invalid=[['confirmedSingleRole'=>false],['confirmedRoster'=>false],['confirmedAbsences'=>false],
                ['confirmedNoDuplicate'=>false],['startAt'=>$day.'T09:00:10Z'],['endAt'=>$day.'T09:00:00Z'],
                ['zone'=>'GMT+4'],['shortageCount'=>1],['assignedMemberCodes'=>['W2']],
                ['assignedMemberCodes'=>['W1','W1'],'shortageCount'=>1],['assignedMemberCodes'=>['member'=>'W1']],
                ['publishedAt'=>$yesterday.'T09:00:00Z'],['publishedAt'=>$day.'T09:00:00Z']];
            $invalidTarget=[['siteCode'=>'SITE-02'],['requestCode'=>'REQ-02'],['requestVersion'=>2],
                ['endAt'=>$day.'T18:00:00Z'],['startAt'=>$day.'T09:30:00Z'],
                ['assignedMemberCodes'=>[],'shortageCount'=>3]];
            $staleSource="UPDATE members SET status='on_leave'";
            $staleTarget="UPDATE requests SET filled_positions=1,open_vacancies=1,status='partially_filled'";
        } else {
            throw new DomainException('Unknown staffing fixture');
        }
        return ['key'=>'1','target'=>'1','input'=>$input,'invalid'=>array_map(fn($bad)=>$bad+$input,$invalid),
            'invalidTarget'=>array_map(fn($bad)=>$bad+$input,$invalidTarget),
            'staleSource'=>$staleSource,'staleTarget'=>$staleTarget];
    }
}
