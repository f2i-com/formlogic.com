<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Handoffs\SuiteHandoff;
use FormLogic\Services\SuiteSetup\OwnerSetup;

trait TrainingAndAgencyScenario
{
    private function handoff(string $id, string $from, string $to, array $answers): array
    {
        $lookup = $id === 'C442';
        $key = $_ENV['SUITES_HANDOFF_KEY'];
        $setup = new OwnerSetup($this->mysql, $this->native, $key);
        $exchange = new SuiteHandoff($this->mysql, $this->native, $key);
        $peer = $this->assign($this->apps[$from], $this->apps[$to], !$lookup);
        $call = fn($op, $input = []) => $setup->run($this->owner, $this->suite, ['operation'=>$op, 'route'=>$id]+$input);
        $choices = $call('describe');
        self::assertCount(1, $choices['sources'], $id.' source');
        self::assertCount(1, $choices['targets'], $id.' target');
        self::assertContains($peer, array_column($choices['reviewers'], 'id'));
        $scope = ['source'=>$choices['sources'][0]['id'], 'target'=>$choices['targets'][0]['id']];
        $form = $call('form', $scope);
        $scope += ['revision'=>$form['revision'], 'reviewer'=>$peer, 'confirmSite'=>true, 'confirmEvidence'=>true,
            'expires'=>time()+600, 'evidence'=>'SITE-A-'.$id, 'answers'=>$answers];
        if ($choices['finance']) $scope += ['period'=>gmdate('Y-m-d'), 'confirmOpenPeriod'=>true, 'confirmNoDuplicate'=>true];
        $preview = $call('preview', $scope);
        $grant = $call('grant', ['confirm'=>$preview['confirm'], 'manual'=>true]+$scope);
        self::assertSame('granted', $grant['status']);
        $action = ['id'=>$grant['id'], 'manual'=>true];
        $review = fn($op, $confirm = '', $manual = false) => $exchange->recipient($peer, $op, $grant['id'], $confirm, $manual);
        $this->denied('not_permitted', fn() => $exchange->recipient($this->owner, 'inspect', $grant['id'], '', false));
        if (!$lookup) {
            $this->denied('not_sent', fn() => $review('inspect'));
            for ($i=0; $i<2; $i++) self::assertSame('sent', $call('send', $action)['status']);
        }
        $pending = $review('inspect');
        self::assertSame($id, $pending['route']);
        if (!$lookup) {
            self::assertSame('pending', $pending['status']);
            $this->denied('manual_approval_required', fn() => $review('reviewed', $pending['confirm']));
            $this->denied('stale_preview', fn() => $review('reviewed', 'wrong', true));
            for ($i=0; $i<2; $i++) self::assertSame('reviewed', $review('reviewed', $pending['confirm'], true)['status']);
            self::assertSame(1, $this->value($to, 'SELECT COUNT(*) FROM suite_handoff_decisions'));
        } else {
            self::assertSame($pending['fields'], $review('inspect')['fields']);
        }
        self::assertSame('revoked', $call('revoke', $action)['status']);
        $this->denied('not_permitted', fn() => $review('inspect'));
        return $pending['fields'];
    }

    private function qualification(): array
    {
        $post = fn($path, $body) => $this->api('FL-164', '/api/'.$path, $body);
        $post('setup', ['organisation_name'=>'Site A', 'site_name'=>'Site A', 'currency'=>'AUD',
            'default_review_months'=>12, 'skill_categories'=>['Hands-on'], 'sites'=>['Site A'], 'load_demo'=>false]);
        $role = $post('roles', ['role_code'=>'CLEAN', 'role_name'=>'Cleaner', 'site_location'=>'Site A',
            'default_review_months'=>12])['role']['id'];
        $skill = $post('skills', ['skill_code'=>'WASH', 'skill_name'=>'Surface cleaning', 'category'=>'Hands-on',
            'unit_code'=>'UNIT001', 'assessment_method'=>'practical_observation', 'default_validity_months'=>12,
            'requires_practical_assessment'=>true])['skill']['id'];
        $post('requirements', ['role_id'=>$role, 'skill_id'=>$skill, 'priority'=>'mandatory',
            'review_period_months'=>12, 'required_before_assignment'=>true]);
        return [$role, $skill];
    }

    public function testS17SignedApprenticeEntry(): void
    {
        $this->install('S17');
        $today = gmdate('Y-m-d');
        $day = gmdate('Y-m-d', strtotime('last Monday -7 days'));
        $post = fn($path, $body) => $this->api('FL-167', '/api/'.$path, $body);
        $post('setup', ['organisation_name'=>'Site A', 'currency'=>'AUD', 'date_format'=>'DD/MM/YYYY',
            'duration_unit'=>'hours', 'week_start_day'=>'Monday', 'require_evidence_for_approval'=>1, 'seed_demo'=>false]);
        $supervisor = $post('supervisors', ['full_name'=>'Supervisor', 'trade_licence_no'=>'SUP001',
            'host_employer'=>'Site A'])['supervisor']['id'];
        $category = $post('categories', ['category_code'=>'CLEAN', 'name'=>'Surface cleaning',
            'qualification_unit'=>'UNIT001', 'target_minutes'=>2400])['category']['id'];
        $worker = $post('apprentices', ['full_name'=>'Trainee', 'owner_user_id'=>'training-learner',
            'trade_qualification'=>'Cleaning', 'stage_year'=>1, 'host_employer'=>'Site A',
            'primary_supervisor_id'=>$supervisor, 'start_date'=>$day, 'training_contract_no'=>'TRAINEE01'])['apprentice']['id'];
        $entry = $post('entries', ['apprentice_id'=>$worker, 'supervisor_id'=>$supervisor, 'category_id'=>$category,
            'work_date'=>$day, 'duration_minutes'=>120, 'activity_summary'=>'Practical cleaning observation',
            'site_location'=>'Site A', 'submit_now'=>true])['entry']['id'];
        $post("entries/$entry/evidence", ['evidence_type'=>'test_sheet', 'title'=>'Workshop observation',
            'reference_code'=>'TS01', 'evidence_url'=>'https://evidence.example.test/ts01']);
        $decision = $post("entries/$entry/approve", ['comments'=>'Observed and verified',
            'decided_date'=>$today, 'decided_by_name'=>'Supervisor'])['decision'];
        self::assertSame('approved', $decision['decision']);

        [$role, $skill] = $this->qualification();
        $person = $this->api('FL-164', '/api/staff', ['employee_code'=>'T01', 'full_name'=>'Trainee',
            'role_id'=>$role, 'site_location'=>'Site A', 'employment_start_date'=>$day])['staff']['id'];
        $evidence = $this->api('FL-164', '/api/evidence', ['evidence_code'=>'OBS01', 'staff_id'=>$person, 'skill_id'=>$skill,
            'evidence_type'=>'workplace_observation', 'session_title'=>'Workshop observation', 'evidence_date'=>$day,
            'duration_minutes'=>120, 'trainer_name'=>'Supervisor'])['evidence']['id'];
        $this->api('FL-164', '/api/reviews', ['review_code'=>'RV01', 'staff_id'=>$person, 'skill_id'=>$skill,
            'evidence_id'=>$evidence, 'outcome'=>'competent', 'review_date'=>$today, 'assessor_name'=>'Assessor',
            'verification_ref'=>$decision['decision_code'], 'findings'=>'Verified workplace observation']);
        $signed = $this->handoff('C218', 'FL-167', 'FL-164', ['confirmAssessment'=>true]);
        self::assertSame($decision['decided_at'], $signed['verified_at']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $signed['decision_ref']);
        self::assertNotSame($decision['id'], $signed['decision_ref']);
        self::assertSame(1, $this->value('FL-164', 'SELECT COUNT(*) FROM reviews'));

        $this->api('FL-234', '/api/setup', ['organisation_name'=>'Site A', 'currency'=>'AUD', 'date_format'=>'DD/MM/YYYY',
            'week_start_day'=>'monday', 'time_unit'=>'hours', 'timezone'=>'Australia/Sydney']);
        $staff = $this->api('FL-234', '/api/staff', ['staff_code'=>'T01', 'full_name'=>'Trainee',
            'employment_type'=>'full_time', 'base_pay_rate_cents'=>3000])['staff']['id'];
        $job = $this->api('FL-234', '/api/jobs', ['job_code'=>'WASH', 'name'=>'Workshop', 'client_name'=>'Kiosk'])['job']['id'];
        $code = $this->api('FL-234', '/api/codes', ['code'=>'CLEAN', 'label'=>'Cleaning', 'category'=>'labour',
            'billable'=>true])['code']['id'];
        $this->api('FL-234', '/api/timesheets', ['timesheet_code'=>'WEEK01', 'staff_id'=>$staff, 'week_start_date'=>$day]);
        $hours = $this->handoff('C402', 'FL-167', 'FL-234', ['jobId'=>$job, 'costCodeId'=>$code,
            'timeApprovalRef'=>$decision['decision_code'], 'approverRef'=>'SUP001', 'approvedAt'=>gmdate('Y-m-d\TH:i:s\Z'),
            'confirmSignedWork'=>true, 'confirmWorkerMapping'=>true]);
        self::assertSame(120, $hours['duration_min']);
        self::assertSame(0, $this->value('FL-234', 'SELECT COUNT(*) FROM entries'));
        self::assertSame('draft', $this->value('FL-234', 'SELECT status FROM timesheets'));
    }

    public function testS24FutureAgencyVacancy(): void
    {
        $this->install('S24');
        $day = gmdate('Y-m-d', strtotime('next Wednesday +14 days'));
        $this->api('FL-240', '/api/settings', ['version'=>1, 'organisation_name'=>'Site A', 'setup_completed'=>true], method:'PATCH');
        $post = fn($path, $body) => $this->api('FL-240', '/api/'.$path, $body);
        $team = $post('teams', ['team_code'=>'TEAM', 'team_name'=>'Cleaners', 'default_min_coverage'=>1])['team']['id'];
        $worker = $post('members', ['member_code'=>'0012', 'team_id'=>$team, 'full_name'=>'Private employee',
            'calendar_display_name'=>'Private employee', 'role_title'=>'Cleaner'])['member']['id'];
        $post('members', ['member_code'=>'0013', 'team_id'=>$team, 'full_name'=>'Other employee',
            'calendar_display_name'=>'Other employee', 'role_title'=>'Cleaner']);
        $period = $post('periods', ['period_code'=>'PEAK', 'title'=>'Peak season', 'start_date'=>$day,
            'end_date'=>$day, 'submission_deadline'=>gmdate('Y-m-d')])['period']['id'];
        $post('minimums', ['period_id'=>$period, 'team_id'=>$team, 'minimum_code'=>'MIN01', 'start_date'=>$day,
            'end_date'=>$day, 'min_staff_required'=>1, 'is_mandatory'=>1, 'is_blackout'=>0]);
        $pref = $post('preferences', ['preference_code'=>'P01', 'period_id'=>$period, 'member_id'=>$worker,
            'rank_priority'=>1, 'leave_type'=>'annual', 'start_date'=>$day, 'end_date'=>$day,
            'reason'=>'Private leave reason'])['preference']['id'];
        $post('decisions', ['decision_code'=>'D01', 'preference_id'=>$pref, 'scenario_name'=>'Draft',
            'proposed_outcome'=>'approved', 'decision_note'=>'Private note']);
        $publish = $post("periods/$period/publish", ['version'=>1, 'scenario_name'=>'Draft']);
        self::assertSame('published', $publish['period']['status']);

        $this->api('FL-232', '/api/settings', ['version'=>1, 'agency_name'=>'Site A', 'setup_completed'=>true], method:'PATCH');
        $client = $this->api('FL-232', '/api/clients', ['client_code'=>'CLI-101', 'company_name'=>'Kiosk',
            'primary_contact_name'=>'Scheduler', 'default_charge_rate_cents'=>5200])['client']['id'];
        $site = $this->api('FL-232', '/api/sites', ['site_code'=>'SITE-A', 'site_name'=>'Site A', 'client_id'=>$client,
            'suburb'=>'Melbourne', 'state_code'=>'VIC', 'address_line'=>'Site A'])['site']['id'];
        $this->api('FL-232', '/api/requests', ['request_code'=>'REQ-A', 'client_id'=>$client, 'site_id'=>$site,
            'role_title'=>'Cleaner', 'shift_date'=>$day, 'start_time'=>'07:00', 'end_time'=>'09:00',
            'requested_positions'=>1, 'charge_rate_cents'=>5200, 'pay_rate_cents'=>4000]);
        $this->qualification();
        $stamp = gmdate('Y-m-d\TH:i:s\Z');
        $instant = static fn($time) => (new \DateTimeImmutable("$day $time", new \DateTimeZone('Australia/Sydney')))
            ->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        $facts = $this->handoff('C447', 'FL-240', 'FL-232', ['rosterRef'=>'ROSTER-01', 'rosterRevision'=>1,
            'publishedAt'=>$stamp, 'roleCode'=>'CLEAN', 'zone'=>'Australia/Sydney', 'startAt'=>$instant('07:00'),
            'endAt'=>$instant('09:00'), 'assignedMemberCodes'=>[], 'confirmedSingleRole'=>true,
            'confirmedRoster'=>true, 'confirmedAbsences'=>true, 'confirmedNoDuplicate'=>true]);
        self::assertSame(1, $facts['shortage_count']);
        self::assertDoesNotMatchRegularExpression('/Private|leave/i', json_encode($facts));
        self::assertSame(1, $this->value('FL-232', 'SELECT COUNT(*) FROM requests'));
        $skills = $this->handoff('C442', 'FL-232', 'FL-164', ['publicationCode'=>'ROLE-01', 'publicationRevision'=>1,
            'publishedAt'=>$stamp, 'confirmedPublication'=>true, 'confirmedLookupOnly'=>true]);
        self::assertSame(['role_ref', 'skill_ref'], array_keys($skills));
        foreach ($skills as $alias) self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $alias);
        self::assertNotSame($skills['role_ref'], $skills['skill_ref']);
        self::assertSame(0, $this->value('FL-232', 'SELECT COUNT(*) FROM placements'));
        self::assertSame(0, $this->value('FL-164', 'SELECT COUNT(*) FROM reviews'));
    }
}
