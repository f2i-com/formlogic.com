<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\SpecialistReader;
use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';

final class SpecialistRoutesTest extends TestCase
{
    use SpecialistFixture;

    private function read(array $c,array $extra=[]): array
    {
        $reader=new SpecialistReader($this->native);
        $mode=$this->design['connections'][$c['route']]['mode'];
        return $reader->read($c['route'],$mode==='Lookup'?'lookup':'propose',$extra+$c,$c['permitted_fields']);
    }

    private function restrictions(array $c): void
    {
        $this->denied('cross_site',fn()=>$this->read($c,['destination_site'=>'B']));
        $this->denied('cross_business',fn()=>$this->read($c,['destination_business'=>'other']));
        $this->denied('expired',fn()=>$this->read($c,['expires_at'=>time()-1]));
        $this->denied('not_permitted',fn()=>$this->read($c,['grants_current'=>false]));
        $this->denied('not_permitted',fn()=>$this->read($c,['read'=>false]));
        $this->denied('not_permitted',fn()=>$this->read($c,['active'=>false]));
        $this->denied('not_permitted',fn()=>$this->read($c,['versions_current'=>false]));
        $this->denied('not_permitted',fn()=>$this->read($c,['mapping_verified'=>false]));
        $this->denied('stale_record',fn()=>$this->read($c,['version'=>$c['version']+1]));
        if ($c['alias_bindings']??[]) {
            $this->denied('not_permitted',fn()=>$this->read($c,['actor'=>'stranger']));
            $this->denied('not_permitted',fn()=>$this->read($c,['purpose'=>'other']));
            $this->denied('not_permitted',fn()=>$this->read($c,['alias_bindings'=>[]]));
        }
    }

    public function testC242ReleasesOnlyFinalMealCounts(): void
    {
        [$s,$d,$c]=$this->pair('C242');
        $this->seed($s,"INSERT INTO households(id,household_code,household_name,invited_count,created_at,updated_at)
            VALUES('home','H01','Do not send',10,'2026-08-11','2026-08-11')");
        foreach (['MAIN'=>'main','PRIVATE'=>'special_diet'] as $key=>$type) {
            $this->seed($s,"INSERT INTO meals(id,meal_code,name,course_type,created_at,updated_at)
                VALUES(?,?,'Sensitive name',?,'2026-08-11','2026-08-11')",[$key,$key,$type]);
        }
        for ($i=0;$i<8;$i++) {
            $this->seed($s,"INSERT INTO guests(id,guest_code,household_id,full_name,rsvp_status,meal_id,dietary_requirements,created_at,updated_at)
                VALUES(?,?,'home','Private guest',?,?,'Private diet','2026-08-11','2026-08-11')",
                ["G$i","G$i",$i===7?'declined':'confirmed',$i===7?null:($i===6?'PRIVATE':'MAIN')]);
        }
        $snapshot=$this->api($s,'/api/venue-snapshots',['label'=>'Final totals'])['snapshot'];
        $c+=['record'=>$snapshot['id'],'version'=>1,'final_snapshot'=>$snapshot['id'],'meal_codes'=>['MAIN','PRIVATE'],'minimum_group'=>5];
        $this->bind($c,'event_ref',$s);
        $rows=$this->read($c);
        self::assertSame([['event_ref'=>$c['alias_bindings']['event_ref']['value'],'meal_code'=>'MAIN','portions_count'=>6]],$rows);
        self::assertSame($rows,$this->read($c));
        $this->restrictions($c);
        $this->denied('not_final',fn()=>$this->read($c,['final_snapshot'=>'another']));
        $this->denied('aggregate_suppressed',fn()=>$this->read($c,['minimum_group'=>7]));
        $this->seed($s,"UPDATE guests SET meal_id='PRIVATE',version=version+1 WHERE id='G0'");
        $this->denied('superseded',fn()=>$this->read($c));
        self::assertSame(0,$this->native->withDatabase($d,fn(PDO $db)=>(int)$db->query("SELECT COUNT(*) FROM choices")->fetchColumn()));
    }

    public function testC292OnlyPublishedUnavailability(): void
    {
        [$s,$d,$c]=$this->pair('C292');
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
        $c+=['record'=>$trial,'version'=>1];
        $this->bind($c,'worker_ref',$worker);
        $this->denied('not_actionable',fn()=>$this->read($c));
        $this->api($s,"/api/decisions/$trial/publish",['version'=>1]);
        $c['version']=2;
        $rows=$this->read($c);
        self::assertSame([['worker_ref'=>$c['alias_bindings']['worker_ref']['value'],
            'start_at'=>['utc'=>'2027-10-02T14:00:00.000000Z','zone'=>'Australia/Sydney'],
            'end_at'=>['utc'=>'2027-10-03T13:00:00.000000Z','zone'=>'Australia/Sydney'],
            'unavailable_flag'=>true]],$rows);
        $this->restrictions($c);
        $this->denied('not_permitted',fn()=>$this->read($c,['published'=>false]));
        $this->denied('not_permitted',fn()=>$this->read($c,['schedule_only'=>false]));
        $this->seed($s,"UPDATE preferences SET leave_days_tenths=5 WHERE id=?",[$request]);
        $this->denied('partial_leave',fn()=>$this->read($c));
        self::assertSame(0,$this->native->withDatabase($d,fn(PDO $db)=>(int)$db->query("SELECT COUNT(*) FROM assignments")->fetchColumn()));
    }

    private function emptyTable(string $app,string $table): void
    {
        self::assertContains($table,['standings','fixtures','entries','requests','projects','approvals','documents']);
        self::assertSame(0,$this->native->withDatabase($app,fn(PDO $db)=>(int)$db->query("SELECT COUNT(*) FROM $table WHERE is_demo=0")->fetchColumn()));
    }

    public function testC229LeagueFixtureIsAReadOnlyReference(): void
    {
        [$s,$d,$c]=$this->pair('C229');
        $this->seed($s,"INSERT INTO seasons(id,season_code,name,start_date,end_date,created_at,updated_at)
            VALUES('s','S01','Season','2026-10-01','2027-06-01','2026-09-01','2026-09-01')");
        foreach (['0007','0008'] as $team) {
            $this->seed($s,"INSERT INTO teams(id,team_code,season_id,name,created_at,updated_at)
                VALUES(?,?,'s','Local team','2026-09-01','2026-09-01')",[$team,$team]);
        }
        $this->seed($s,"INSERT INTO fixtures(id,fixture_code,season_id,match_date,lane_pair,home_team_id,away_team_id,created_at,updated_at)
            VALUES('F01','F01','s','2027-01-04','1-2','0007','0008','2026-09-01','2026-09-01')");
        $c+=['record'=>'F01','version'=>1,'mapped_record'=>'F01','team'=>'0007',
            'local'=>['venue_ref'=>['authority'=>$d,'value'=>'venue-009','revision'=>1]],'local_revisions'=>['venue_ref'=>1]];
        $this->restrictions($c);
        $this->denied('unmapped_record',fn()=>$this->read($c,['team'=>'different']));
        $this->denied('missing_mapping',fn()=>$this->read($c,['local'=>[]]));
        self::assertSame([['fixture_ref'=>'F01','team_ref'=>'0007',
            'start_at'=>['utc'=>'2027-01-04T08:00:00.000000Z','zone'=>'Australia/Sydney']]],$this->read($c));
        $this->emptyTable($s,'standings');
        $this->emptyTable($d,'fixtures');
        $this->seed($s,"UPDATE fixtures SET status='cancelled' WHERE id='F01'");
        $this->denied('not_actionable',fn()=>$this->read($c));
    }

    public function testC201AdministrativeDeadlineOnly(): void
    {
        [$s,$d,$c]=$this->pair('C201');
        $this->seed($s,"INSERT INTO parties(id,party_code,display_name,created_at,updated_at)
            VALUES('party','P01','Private identity','2026-09-01','2026-09-01')");
        $this->seed($s,"INSERT INTO requests(id,request_code,party_id,subject_ref,requested_scope,received_date,due_date,created_at,updated_at)
            VALUES('rq','R01','party','local-only','Private scope','2026-10-01','2026-10-10','2026-10-01','2026-10-01')");
        $c+=['record'=>'rq','version'=>1];
        $this->bind($c,'case_token','rq');
        $this->restrictions($c);
        self::assertSame([['case_token'=>$c['alias_bindings']['case_token']['value'],'due_date'=>'2026-10-10']],$this->read($c));
        $this->seed($s,"UPDATE requests SET status='cancelled' WHERE id='rq'");
        $this->denied('not_actionable',fn()=>$this->read($c));
        $this->emptyTable($d,'requests');
        $this->emptyTable($d,'documents');
    }

    public function testC274MatterRequiresPriorClearance(): void
    {
        [$s,$d,$c]=$this->pair('C274');
        $this->seed($s,"INSERT INTO enquiries(id,enquiry_code,title,client_name,status,screened_at,cleared_at)
            VALUES('e','E01','Private title','Private name','matter_opened','2026-10-01','2026-10-02')");
        $this->seed($s,"INSERT INTO matters(id,matter_code,enquiry_id,title,client_name,responsible_partner,opened_date,conflict_clearance_ref)
            VALUES('mt','M01','e','Private title','Private name','Partner','2026-10-03','CLR-E01')");
        $c+=['record'=>'mt','version'=>1];
        $this->bind($c,'matter_token','mt');
        $this->restrictions($c);
        self::assertSame([['matter_token'=>$c['alias_bindings']['matter_token']['value'],'opened_date'=>'2026-10-03']],$this->read($c));
        $this->seed($s,"UPDATE enquiries SET cleared_at='' WHERE id='e'");
        $this->denied('not_actionable',fn()=>$this->read($c));
        $this->emptyTable($d,'projects');
        $this->emptyTable($d,'documents');
    }

    public function testC279DecisionReferenceCannotGrantFileAccess(): void
    {
        [$s,$d,$c]=$this->pair('C279');
        $this->seed($s,"INSERT INTO buyers(id,buyer_code,full_name,created_at,updated_at)
            VALUES('b','B01','Private identity','2026-10-01','2026-10-01')");
        $this->seed($s,"INSERT INTO listings(id,listing_code,teaser_headline,status,created_at,updated_at)
            VALUES('l','L01','Private business','active','2026-10-01','2026-10-01')");
        $this->seed($s,"INSERT INTO interests(id,interest_code,buyer_id,listing_id,status,nda_status,pack_access_status,created_at,updated_at)
            VALUES('i','I01','b','l','open','verified','none','2026-10-01','2026-10-01')");
        $allow=fn()=>$this->seed($s,"UPDATE interests SET status='pack_released',pack_access_status='approved' WHERE id='i'");
        try {
            $allow();
            self::fail('An enquiry alone must never grant access');
        } catch (\PDOException $error) {
            self::assertStringContainsString('pack_access_requires_nda_and_approval',$error->getMessage());
        }
        $this->seed($s,"INSERT INTO approvals(id,approval_code,interest_id,buyer_id,listing_id,decision,approved_by,nda_verified_snapshot,created_at,updated_at)
            VALUES('a','A01','i','b','l','approved','Private reviewer',1,'2026-10-01T10:00:00Z','2026-10-01T10:00:00Z')");
        $allow();
        $this->seed($s,"INSERT INTO releases(id,release_code,interest_id,approval_id,buyer_id,listing_id,pack_version,document_title,
            document_url,released_by,released_at,created_at,updated_at) VALUES('r','R01','i','a','b','l','v1','Private document',
            'https://example.invalid/private','Private actor','2026-10-01T10:15:00Z','2026-10-01T10:15:00Z','2026-10-01T10:15:00Z')");
        $c+=['record'=>'r','version'=>1];
        $this->bind($c,'deal_token','i');
        $this->bind($c,'release_ref','r');
        $this->restrictions($c);
        self::assertSame([['deal_token'=>$c['alias_bindings']['deal_token']['value'],'release_ref'=>$c['alias_bindings']['release_ref']['value'],
            'approved_at'=>['utc'=>'2026-10-01T10:00:00.000000Z','zone'=>'UTC']]],$this->read($c));
        $this->seed($s,"UPDATE approvals SET status='revoked' WHERE id='a'");
        $this->denied('not_actionable',fn()=>$this->read($c));
        $this->emptyTable($d,'approvals');
        $this->emptyTable($d,'documents');
    }

    public function testC283PlannedShiftDoesNotApproveHours(): void
    {
        [$s,$d,$c]=$this->pair('C283');
        $this->seed($s,"INSERT INTO roles(id,role_code,name,created_at,updated_at) VALUES('r','R01','Staff','2026-10-01','2026-10-01')");
        $this->seed($s,"INSERT INTO employees(id,employee_code,full_name,primary_role_id,created_at,updated_at)
            VALUES('e','E01','Private name','r','2026-10-01','2026-10-01')");
        $this->seed($s,"INSERT INTO shifts(id,shift_code,role_id,assigned_employee_id,shift_date,start_time,end_time,status,created_at,updated_at)
            VALUES('s','S01','r','e','2026-11-02','08:30','16:30','published','2026-10-01','2026-10-01')");
        $this->seed($s,"INSERT INTO assignments(id,assignment_code,shift_id,employee_id,created_at,updated_at)
            VALUES('a','A01','s','e','2026-10-01','2026-10-01')");
        $this->seed($d,"INSERT INTO jobs(id,job_code,name,created_at,updated_at) VALUES('j','J01','Project','2026-10-01','2026-10-01')");
        $c+=['record'=>'a','version'=>1,'shift_version'=>1,'mapped_record'=>'a',
            'local'=>['job_ref'=>['authority'=>$d,'value'=>'j','revision'=>1]],'local_revisions'=>['job_ref'=>1]];
        $this->bind($c,'worker_ref','e');
        $this->bind($c,'shift_ref','s');
        $this->restrictions($c);
        self::assertSame([['worker_ref'=>$c['alias_bindings']['worker_ref']['value'],'shift_ref'=>$c['alias_bindings']['shift_ref']['value'],
            'start_at'=>['utc'=>'2026-11-01T21:30:00.000000Z','zone'=>'Australia/Sydney'],
            'end_at'=>['utc'=>'2026-11-02T05:30:00.000000Z','zone'=>'Australia/Sydney']]],$this->read($c));
        $this->denied('missing_mapping',fn()=>$this->read($c,['local'=>[]]));
        $this->seed($s,"UPDATE shifts SET status='draft' WHERE id='s'");
        $this->denied('not_actionable',fn()=>$this->read($c));
        $this->emptyTable($d,'entries');
    }
}
