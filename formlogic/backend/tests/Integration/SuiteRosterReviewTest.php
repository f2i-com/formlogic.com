<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\{RosterInbox,RosterShift};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/RosterEvidenceTest.php';
require_once __DIR__.'/SuitePeerFixture.php';

final class SuiteRosterReviewTest extends TestCase
{
    use SuitePeerFixture, SyntheticGuestRows;

    public static function cases(): iterable
    {
        $rows=iterator_to_array(RosterEvidenceTest::cases());
        foreach (array_diff_key(RosterInbox::PLANS,RosterShift::PLANS) as $id=>$_) {
            foreach (['acknowledge','decline'] as $op) yield "$id-$op"=>[$id,$rows[$id][1]??[],$op];
        }
    }

    private function schedule(string $id,string $s,string $d,array $rows): string
    {
        if ($id==='C283') {
            $this->seed($s,"INSERT INTO roles(id,role_code,name,created_at,updated_at) VALUES('r','R01','Staff','2026-10-01','2026-10-01')");
            $this->seed($s,"INSERT INTO employees(id,employee_code,full_name,primary_role_id,created_at,updated_at)
                VALUES('e','E01','Private name','r','2026-10-01','2026-10-01')");
            $this->seed($s,"INSERT INTO shifts(id,shift_code,role_id,assigned_employee_id,shift_date,start_time,end_time,status,created_at,updated_at)
                VALUES('s','S01','r','e','2026-11-02','08:30','16:30','published','2026-10-01','2026-10-01')");
            $this->seed($s,"INSERT INTO assignments(id,assignment_code,shift_id,employee_id,created_at,updated_at)
                VALUES('a','A01','s','e','2026-10-01','2026-10-01')");
            $this->seed($d,"INSERT INTO jobs(id,job_code,name,created_at,updated_at) VALUES('j','J01','Project','2026-10-01','2026-10-01')");
            return 'jobs';
        }
        if ($id==='C292') {
            $team=$this->api($s,'/api/teams',['team_code'=>'TEAM','team_name'=>'Coverage','default_min_coverage'=>1])['team']['id'];
            $worker=$this->api($s,'/api/members',['member_code'=>'0012','team_id'=>$team,'full_name'=>'Private employee',
                'calendar_display_name'=>'Private employee','role_title'=>'Chef'])['member']['id'];
            $this->seed($s,"INSERT INTO members(id,member_code,team_id,full_name,calendar_display_name,created_at,updated_at)
                VALUES('other','other',?,'Other employee','Other','2026-01-01','2026-01-01')",[$team]);
            $period=$this->api($s,'/api/periods',['period_code'=>'SPRING','title'=>'Spring break','start_date'=>'2027-10-01',
                'end_date'=>'2027-10-10','submission_deadline'=>'2027-09-15'])['period']['id'];
            $request=$this->api($s,'/api/preferences',['preference_code'=>'P01','period_id'=>$period,'member_id'=>$worker,
                'rank_priority'=>1,'leave_type'=>'annual','start_date'=>'2027-10-03','end_date'=>'2027-10-03',
                'reason'=>'Private leave reason'])['preference']['id'];
            $trial=$this->api($s,'/api/decisions',['decision_code'=>'D01','preference_id'=>$request,'scenario_name'=>'Draft',
                'proposed_outcome'=>'approved','decision_note'=>'Private decision note'])['decision']['id'];
            $this->api($s,"/api/decisions/$trial/publish",['version'=>1]);
            $this->populate($d,['employees'=>['employee_code'=>'WORKER','status'=>'active']]);
            return 'employees';
        }
        self::assertNotEmpty($rows);
        $this->populate($s,$rows);
        $this->populate($d,['roles'=>['status'=>'active']]);
        return 'roles';
    }

    #[DataProvider('cases')]
    public function testAssignedReview(string $id,array $rows,string $op): void
    {
        $this->peerCase($id,$op,'SUITES_ROSTER_REVIEW','workforce',['confirmedRoster'=>true,'confirmedPrivate'=>true],
            function(string $a,string $b) use ($id,$rows): callable {
                $table=$this->schedule($id,$a,$b,$rows);
                return fn(string $target)=>$this->seed($b,"UPDATE $table SET version=version+1 WHERE id=?",[$target]);
            }, static function(array $facts) use ($id): void {
                foreach ($facts as $key=>$value) {
                    if (str_ends_with($key,'_ref')) self::assertMatchesRegularExpression('/^[a-f0-9]{40}$/D',$value);
                }
                if ($id==='C024') self::assertSame(60,$facts['duration_min']);
                else self::assertGreaterThan($facts['start_at']['utc'],$facts['end_at']['utc']);
                if ($id==='C292') self::assertTrue($facts['unavailable_flag']);
            });
    }
}
