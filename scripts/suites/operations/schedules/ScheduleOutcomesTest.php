<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Database\{MySQLConnection, SQLiteConnection};
use FormLogic\Services\{AppService, AppUserService, FileStorageService, FormService, HostedAppService, NativeAppService, PackService, PlanService, SandboxRunner};
use FormLogic\Services\Suites\{SuiteHome, SuiteJobs, SuiteMigrations, SuitePlanner, SuiteRoutes, SuiteStore, SuiteWorker};
use FormLogic\Services\Handoffs\SuiteHandoff;
use FormLogic\Services\SuiteSetup\OwnerSetup;
use FormLogic\Services\Workspace\{PolicyFailure, WorkspaceService};
use FormLogic\Tests\Suites\SuitePackFixture;
use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/PetBoardingScenario.php';
require_once __DIR__.'/CommunityScenario.php';
require_once __DIR__.'/ClubScenario.php';
require_once __DIR__.'/RecoveryScenario.php';
require_once __DIR__.'/TrainingAndAgencyScenario.php';

/** Run against a combined release with scripts/test-workspace.py. All business writes use guest APIs. */
final class ScheduleOutcomesTest extends TestCase
{
    use SuiteReviewerFixture, PetBoardingScenario, CommunityScenario, ClubScenario, RecoveryScenario, TrainingAndAgencyScenario;

    private PDO $db;
    private MySQLConnection $mysql;
    private NativeAppService $native;
    private WorkspaceService $host;
    private SuiteRoutes $routes;
    private SuiteHome $home;
    private string $owner;
    private string $suite;
    private string $business;
    private array $apps;
    private array $old;

    protected function setUp(): void
    {
        $this->old = $_ENV;
    }

    protected function tearDown(): void
    {
        $_ENV = $this->old;
    }

    private function install(string $code): void
    {
        $root = getenv('WORKSPACE_TEST_ROOT');
        $name = (string)getenv('DB_DATABASE');
        $port = (int)getenv('DB_PORT');
        self::assertNotEmpty($root);
        self::assertMatchesRegularExpression('/^fl_test_[a-f0-9]{16}$/D', $name);
        self::assertGreaterThan(1024, $port);
        self::assertNotSame(3306, $port);
        $mysql = new MySQLConnection(['host'=>'127.0.0.1', 'port'=>$port, 'database'=>$name, 'username'=>'root',
            'password'=>getenv('DB_PASSWORD'), 'charset'=>'utf8mb4', 'collation'=>'utf8mb4_unicode_ci']);
        $this->mysql = $mysql;
        $this->db = $mysql->getConnection();
        self::assertDirectoryExists("$root/data");
        self::assertSame(realpath("$root/data"), realpath($this->db->query('SELECT @@datadir')->fetchColumn()));
        $mysql->ensureSchemaCurrent();
        self::assertTrue((new SuiteMigrations($this->db))->run(true)['ready']);

        $files = new FileStorageService(['storagePath'=>"$root/uploads"]);
        $forms = new FormService($mysql, new SQLiteConnection("$root/forms"), null, $files);
        $this->native = new NativeAppService("$root/native");
        $users = new AppUserService($mysql);
        $packs = new PackService($mysql, $forms, new AppService($mysql, $forms), $users,
            new HostedAppService(new SandboxRunner(), "$root/hosted"), $this->native);
        $plans = new PlanService($mysql, $files, ['planEnforced'=>false]);
        foreach (['SUITES_INSTALL', 'SUITES_DISCOVERY', 'SUITES_DELIVERY', 'SUITES_REVIEW_INBOX', 'SUITES_FINANCE_REVIEW',
            'SUITES_ROSTER_REVIEW', 'SUITES_PRIVATE_LOOKUPS', 'SUITES_EXTRA_LOOKUPS',
            'WORKSPACE_READ', 'WORKSPACE_WRITE', 'WORKSPACE_EVENTS'] as $flag) $_ENV[$flag] = '1';
        if ($code === 'S14') $_ENV['SUITES_SERVICE_REVIEW'] = $_ENV['SUITES_SUPPLEMENTAL_REVIEW'] = '1';
        if ($code === 'S15') $_ENV['SUITES_SERVICE_REVIEW'] = $_ENV['SUITES_RELEASE_REVIEW'] = '1';
        if (in_array($code, ['S13', 'S18'], true)) $_ENV['SUITES_ASSET_REVIEW'] = '1';
        if ($code === 'S18') $_ENV['SUITES_SUPPLEMENTAL_REVIEW'] = '1';
        if (in_array($code, ['S17', 'S24'], true)) {
            $_ENV['SUITES_RELEASE_REVIEW'] = '1';
            $_ENV['SUITES_HANDOFF_REVIEW'] = $_ENV['SUITES_OWNER_SETUP'] = '1';
            $_ENV['SUITES_HANDOFF_KEY'] = bin2hex(random_bytes(32));
        }
        $_ENV['WORKSPACE_CONNECTION_EPOCH'] = bin2hex(random_bytes(24));
        $store = new SuiteStore($mysql, $plans);
        $importer = SuitePackFixture::importer($mysql, $packs, $plans, $this->native);
        $this->host = new WorkspaceService($mysql, $this->native, $users);
        $this->routes = new SuiteRoutes($mysql, $this->host, $this->native);
        $planner = new SuitePlanner($store, $importer);
        $jobs = new SuiteJobs($store, $planner);
        $this->home = new SuiteHome($store, $this->routes, $jobs, $users, $this->native);
        $this->owner = SuiteStore::id();
        $this->db->prepare("INSERT INTO users (id,email,password_hash,name,plan,cloud_until)
            VALUES(?,?,'x','Local scheduler','personal',DATE_ADD(NOW(),INTERVAL 30 DAY))")
            ->execute([$this->owner, $this->owner.'@example.test']);
        $plan = $planner->plan($this->owner, ['siteId'=>'Site A', 'businessName'=>'Scheduling test', 'selections'=>[$code]]);
        self::assertSame([], $plan['blockers'], json_encode($plan['blockers']));
        $job = $jobs->enqueue($this->owner, $plan['planId'], $plan['digest'], $plan['planId']);
        (new SuiteWorker($store, $importer, $this->routes))->run(25);
        $status = $jobs->status($this->owner, $job['jobId']);
        self::assertSame('setup_required', $status['state'], json_encode($status));
        $this->suite = $status['installationId'];
        $view = $this->home->show($this->owner, $this->suite);
        $this->business = $view['businessId'];
        $this->apps = $view['bindings'];
        self::assertSame([$code], $view['selections']);
        self::assertFalse($view['fullyConnected']);
    }

    private function api(string $code, string $path, ?array $body = null, string $key = '', string $method = 'POST',
        array $statuses = [200, 201]): array
    {
        $id = $this->apps[$code];
        $who = ['appId'=>$id, 'userId'=>$this->owner, 'roleId'=>'owner'];
        $res = $this->native->containerRequest($id, [
            'method'=>$body === null ? 'GET' : $method, 'path'=>$path, 'query'=>'',
            'headers'=>(object)['content-type'=>'application/json', 'idempotency-key'=>$key ?: bin2hex(random_bytes(12))],
            'bodyBase64'=>$body === null ? '' : base64_encode(json_encode($body, JSON_THROW_ON_ERROR)),
        ], $who+['authenticated'=>true, 'userRole'=>'owner', 'formlogic'=>$who], 1);
        $text = base64_decode($res['bodyBase64']);
        self::assertContains($res['status'], $statuses, "$code $path ".substr($text, 0, 850));
        return json_decode($text, true, 64, JSON_THROW_ON_ERROR);
    }

    private function value(string $code, string $sql): mixed
    {
        return $this->native->withDatabase($this->apps[$code], static fn(PDO $db) => $db->query($sql)->fetchColumn());
    }

    private function denied(string $code, callable $call): void
    {
        try { $call(); self::fail("Expected $code"); }
        catch (PolicyFailure $e) { self::assertSame($code, $e->getMessage()); }
    }

    public function testS02FieldService(): void
    {
        $this->install('S02');
        $this->api('FL-015', '/api/setup', ['business_name'=>'Site A', 'currency'=>'AUD', 'date_format'=>'DD/MM/YYYY',
            'gst_percent'=>10, 'min_callout_cents'=>12000, 'hourly_labour_cents'=>8500, 'version'=>1]);
        $property = $this->api('FL-015', '/api/properties', ['property_code'=>'KIOSK', 'property_name'=>'Coffee window',
            'property_type'=>'storefront', 'client_name'=>'Kiosk', 'start_date'=>'2026-07-01'])['property']['id'];
        $face = $this->api('FL-015', "/api/properties/$property/elevations", ['elevation_name'=>'Front', 'floor_level'=>0])['elevation']['id'];
        $this->api('FL-015', "/api/elevations/$face/panes", ['pane_type'=>'standard', 'pane_count'=>4,
            'access_method'=>'ground', 'include_internal'=>true]);
        $quote = $this->api('FL-015', "/api/properties/$property/quotes", ['quote_date'=>'2026-07-01',
            'valid_until'=>'2026-07-30', 'selected_scope'=>'exterior_only'])['quote']['id'];
        $accept = fn() => $this->api('FL-015', "/api/quotes/$quote/accept", ['frequency'=>'weekly',
            'start_date'=>'2026-07-06', 'generate_visits_count'=>3], 'accept-quote-001')['visits'];
        $visits = $accept();
        self::assertCount(3, $visits);
        self::assertSame(array_column($visits, 'id'), array_column($accept(), 'id'));
        self::assertSame(3, $this->value('FL-015', 'SELECT COUNT(*) FROM visits'));
        self::assertSame('accepted', $this->value('FL-015', 'SELECT status FROM quotes'));
        $role = $this->setupRoster();
        $employee = $this->worker($role, 'Cleaner One');
        $this->roster($role, $employee);
        $visit = $this->review('C030', 'FL-015', 'FL-231', ['scheduledFor'=>'2026-07-06T07:00', 'scheduledEnd'=>'2026-07-06T09:00'],
            $visits[0]['id']);
        self::assertSame('2026-07-05T21:00:00.000000Z', $visit['start_at']['utc']);
        $net = $this->packageQuote();
        $this->approvedHours('Cleaner One', $net);
    }

    private function packageQuote(): int
    {
        $post = fn($path, $body) => $this->api('FL-242', '/api/'.$path, $body);
        $post('setup', ['business_name'=>'Site A', 'currency'=>'AUD', 'date_format'=>'DD/MM/YYYY',
            'quantity_unit'=>'each', 'tax_rate_bps'=>1000, 'default_validity_days'=>30, 'quote_prefix'=>'WIN']);
        $approved = $this->review('C029', 'FL-015', 'FL-242');
        $gross = $approved['price_minor'];
        self::assertGreaterThan(0, $gross);
        self::assertSame(0, $this->value('FL-242', 'SELECT COUNT(*) FROM quotes WHERE is_demo=0'));

        // The operator enters the independently reviewed quote and confirms customer acceptance.
        $valid = gmdate('Y-m-d', time()+30*86400);
        $net = (int)round($gross / 1.10);
        $quote = $post('quotes', ['quote_code'=>'WIN01', 'title'=>'Window service', 'customer_name'=>'Kiosk',
            'valid_until'=>$valid])['quote']['id'];
        $v = $post('versions', ['quote_id'=>$quote, 'version_code'=>'WIN01V1', 'label'=>'Initial quote',
            'issued_date'=>gmdate('Y-m-d'), 'valid_until'=>$valid, 'tax_rate_bps'=>1000])['version']['id'];
        $package = $post('packages', ['version_id'=>$v, 'package_code'=>'CLEAN', 'tier_name'=>'Weekly windows',
            'inclusions_text'=>'Exterior cleaning', 'base_price_cents'=>$net, 'taxable'=>true, 'is_recommended'=>true])['package']['id'];
        $post("quotes/$quote/send", []);
        $choice = ['version_id'=>$v, 'package_id'=>$package];
        $post("quotes/$quote/select-options", ['options'=>[]]+$choice);
        $post("quotes/$quote/accept", ['accepted_by_name'=>'Kiosk']+$choice);
        self::assertSame($gross, $this->value('FL-242', 'SELECT accepted_total_cents FROM quotes WHERE is_demo=0'));
        return $net;
    }

    private function setupRoster(): string
    {
        $this->api('FL-231', '/api/setup', ['version'=>1, 'org_name'=>'Site A', 'workplace_site'=>'Site A',
            'default_roles_csv'=>'Cleaner', 'week_start_day'=>'monday', 'min_rest_hours'=>10, 'max_weekly_hours'=>38,
            'currency'=>'AUD', 'load_demo'=>false]);
        return $this->api('FL-231', '/api/roles')['roles'][0]['id'];
    }

    private function worker(string $role, string $name): string
    {
        return $this->api('FL-231', '/api/employees', ['employee_code'=>'EMP-'.bin2hex(random_bytes(4)), 'full_name'=>$name,
            'primary_role_id'=>$role, 'employment_type'=>'full_time', 'max_weekly_hours'=>38, 'hourly_rate_cents'=>4000])['employee']['id'];
    }

    private function roster(string $role, string $employee, string $day = '2026-07-06'): void
    {
        $shift = $this->api('FL-231', '/api/shifts', ['shift_code'=>'MORNING', 'role_id'=>$role, 'assigned_employee_id'=>$employee,
            'shift_date'=>$day, 'start_time'=>'07:00', 'end_time'=>'09:00', 'break_minutes'=>0,
            'site_location'=>'Site A', 'shift_label'=>'Morning', 'publish'=>true])['shift'];
        self::assertSame('published', $shift['status']);
        self::assertSame($employee, $shift['assigned_employee_id']);
        self::assertSame(1, $this->value('FL-231', "SELECT COUNT(*) FROM assignments WHERE status='active'"));
    }

    public function testS24Workforce(): void
    {
        $this->install('S24');
        $role = $this->setupRoster();
        $away = $this->worker($role, 'Private employee');
        $this->api('FL-240', '/api/settings', ['version'=>1, 'organisation_name'=>'Site A', 'setup_completed'=>true], method:'PATCH');
        $team = $this->api('FL-240', '/api/teams', ['team_code'=>'TEAM', 'team_name'=>'Cleaners', 'default_min_coverage'=>1])['team']['id'];
        $member = fn($code, $name) => $this->api('FL-240', '/api/members', ['member_code'=>$code,
            'team_id'=>$team, 'full_name'=>$name, 'calendar_display_name'=>$name, 'role_title'=>'Cleaner'])['member']['id'];
        $worker = $member('0012', 'Private employee');
        $member('0013', 'Other employee');
        $period = $this->api('FL-240', '/api/periods', ['period_code'=>'WINTER', 'title'=>'Winter break',
            'start_date'=>'2026-07-01', 'end_date'=>'2026-07-10', 'submission_deadline'=>'2026-06-15'])['period']['id'];
        $request = $this->api('FL-240', '/api/preferences', ['preference_code'=>'P01', 'period_id'=>$period,
            'member_id'=>$worker, 'rank_priority'=>1, 'leave_type'=>'annual', 'start_date'=>'2026-07-06',
            'end_date'=>'2026-07-06', 'reason'=>'Private leave reason'])['preference']['id'];
        $trial = $this->api('FL-240', '/api/decisions', ['decision_code'=>'D01', 'preference_id'=>$request,
            'scenario_name'=>'Draft', 'proposed_outcome'=>'approved', 'decision_note'=>'Private decision note'])['decision']['id'];
        $this->api('FL-240', "/api/decisions/$trial/publish", ['version'=>1]);
        $absence = $this->review('C292', 'FL-240', 'FL-231');
        self::assertTrue($absence['unavailable_flag']);
        self::assertSame('2026-07-05T14:00:00.000000Z', $absence['start_at']['utc']);
        self::assertSame('2026-07-06T14:00:00.000000Z', $absence['end_at']['utc']);

        $this->api('FL-232', '/api/settings', ['version'=>1, 'agency_name'=>'Site A', 'setup_completed'=>true], method:'PATCH');
        $client = $this->api('FL-232', '/api/clients', ['client_code'=>'CLI-101', 'company_name'=>'Kiosk',
            'primary_contact_name'=>'Scheduler', 'default_charge_rate_cents'=>5200])['client']['id'];
        $site = $this->api('FL-232', '/api/sites', ['site_code'=>'SITE-A', 'site_name'=>'Site A', 'client_id'=>$client,
            'suburb'=>'Melbourne', 'state_code'=>'VIC', 'address_line'=>'Site A'])['site']['id'];
        $replacement = $this->api('FL-232', '/api/workers', ['worker_code'=>'WRK-101', 'full_name'=>'Relief Cleaner',
            'client_display_name'=>'Relief', 'primary_role'=>'Cleaner', 'availability_days_csv'=>'Mon,Tue,Wed,Thu,Fri',
            'hourly_pay_rate_cents'=>4000])['worker'];
        $vacancy = $this->api('FL-232', '/api/requests', ['request_code'=>'REQ-001', 'client_id'=>$client, 'site_id'=>$site,
            'role_title'=>'Cleaner', 'shift_date'=>'2026-07-06', 'start_time'=>'07:00', 'end_time'=>'09:00',
            'requested_positions'=>1, 'charge_rate_cents'=>5200, 'pay_rate_cents'=>4000])['request'];
        self::assertSame(1, $vacancy['open_vacancies']);
        $offer = $this->api('FL-232', '/api/offers', ['offer_code'=>'OFF-101', 'request_id'=>$vacancy['id'],
            'worker_id'=>$replacement['id'], 'offered_by'=>'Scheduler'])['offer'];
        self::assertSame(0, $this->value('FL-232', 'SELECT COUNT(*) FROM placements'));
        $accept = fn() => $this->api('FL-232', '/api/offers/'.$offer['id'].'/accept',
            ['version'=>$offer['version'], 'response_note'=>'Confirmed by phone'], 'accept-placement-01')['placement'];
        $placement = $accept();
        self::assertSame('confirmed', $placement['status']);
        self::assertSame($placement['id'], $accept()['id']);
        self::assertSame(1, $this->value('FL-232', 'SELECT COUNT(*) FROM placements'));
        $approved = $this->review('C284', 'FL-232', 'FL-231');
        self::assertSame('2026-07-05T21:00:00.000000Z', $approved['start_at']['utc']);
        self::assertSame('2026-07-05T23:00:00.000000Z', $approved['end_at']['utc']);
        self::assertSame(0, $this->value('FL-231', 'SELECT COUNT(*) FROM shifts'));

        // The roster review discloses a time window. The operator matches the worker locally.
        $fill = $this->worker($role, $replacement['full_name']);
        self::assertNotSame($away, $fill);
        $this->roster($role, $fill);
        $this->approvedHours($replacement['full_name']);
    }

    public function testS17Training(): void
    {
        $this->install('S17');
        $day = gmdate('Y-m-d', time() - 86400);
        $this->api('FL-169', '/api/setup', ['provider_name'=>'Site A', 'version'=>1,
            'default_term_start_date'=>$day, 'default_term_end_date'=>$day, 'cert_prefix'=>'CERT',
            'signatory_name'=>'Instructor', 'signatory_title'=>'Director', 'load_demo'=>false]);
        $learner = $this->api('FL-169', '/api/participants', ['participant_code'=>'A01',
            'full_name'=>'Course Learner', 'email'=>'trainee@example.test'])['participant']['id'];
        $course = $this->api('FL-169', '/api/courses', ['course_code'=>'IND', 'title'=>'Induction',
            'start_date'=>$day, 'end_date'=>$day, 'max_seats'=>2, 'attendance_threshold_pct'=>80])['course']['id'];
        $session = $this->api('FL-169', '/api/sessions', ['course_id'=>$course, 'session_number'=>1,
            'title'=>'Introduction', 'session_date'=>$day, 'start_time'=>'09:30', 'duration_min'=>120])['session']['id'];
        $this->api('FL-164', '/api/setup', ['organisation_name'=>'Site A', 'site_name'=>'Site A', 'currency'=>'AUD',
            'default_review_months'=>12, 'skill_categories'=>['Induction'], 'sites'=>['Site A'], 'load_demo'=>false]);
        $role = $this->api('FL-164', '/api/roles', ['role_code'=>'OP', 'role_name'=>'Operator',
            'site_location'=>'Site A', 'default_review_months'=>12])['role']['id'];
        $skill = $this->api('FL-164', '/api/skills', ['skill_code'=>'IND', 'skill_name'=>'Induction', 'category'=>'Induction',
            'assessment_method'=>'licence_verification', 'default_validity_months'=>12, 'requires_practical_assessment'=>false])['skill']['id'];
        $this->api('FL-164', '/api/requirements', ['role_id'=>$role, 'skill_id'=>$skill, 'priority'=>'mandatory',
            'review_period_months'=>12, 'required_before_assignment'=>true]);
        $this->privateLookup('C401', 'FL-164', 'FL-169', ['skill_ref', 'role_ref']);
        self::assertSame(0, $this->value('FL-169', 'SELECT COUNT(*) FROM registrations'));
        $reg = $this->api('FL-169', '/api/registrations', ['course_id'=>$course, 'participant_id'=>$learner,
            'status'=>'enrolled'])['registration']['id'];
        $this->api('FL-169', '/api/attendance', ['session_id'=>$session, 'registration_id'=>$reg, 'mark'=>'present',
            'minutes_attended'=>120]);
        $this->api('FL-169', "/api/sessions/$session/complete", []);
        $this->api('FL-169', "/api/courses/$course/complete", []);
        $issue = fn() => $this->api('FL-169', '/api/certificates', ['registration_id'=>$reg, 'issued_date'=>$day],
            'certificate-01')['certificate'];
        $cert = $issue();
        self::assertSame($cert['id'], $issue()['id']);
        self::assertSame('issued', $cert['status']);
        self::assertSame('threshold_met', $cert['issuance_basis']);
        self::assertSame('enrolled', $this->value('FL-169', 'SELECT status FROM registrations'));
        self::assertSame('certified', $this->value('FL-169', 'SELECT review_status FROM registrations'));
        self::assertSame('completed', $this->value('FL-169', 'SELECT status FROM courses'));

        $person = $this->api('FL-164', '/api/staff', ['employee_code'=>'A01', 'full_name'=>'Course Learner',
            'role_id'=>$role, 'site_location'=>'Site A', 'employment_start_date'=>$day])['staff']['id'];
        $matrix = fn() => $this->api('FL-164', '/api/bootstrap')['matrix'][0];
        self::assertSame('missing', $matrix()['cells'][0]['status']);
        $evidence = $this->api('FL-164', '/api/evidence', ['evidence_code'=>'EV01', 'staff_id'=>$person, 'skill_id'=>$skill,
            'evidence_type'=>'certificate_upload', 'session_title'=>'Induction', 'evidence_date'=>$day,
            'certificate_ref'=>$cert['certificate_number']])['evidence']['id'];
        $before = $matrix();
        self::assertSame('pending_review', $before['cells'][0]['status']);
        self::assertFalse($before['cells'][0]['is_competent']);
        self::assertSame('blocked_gaps', $before['assignment_readiness']);
        $key = $_ENV['SUITES_HANDOFF_KEY'];
        $setup = new OwnerSetup($this->mysql, $this->native, $key);
        $handoff = new SuiteHandoff($this->mysql, $this->native, $key);
        $peer = $this->assign($this->apps['FL-169'], $this->apps['FL-164']);
        $call = fn($op, $input = []) => $setup->run($this->owner, $this->suite, ['operation'=>$op, 'route'=>'C220']+$input);
        self::assertSame([], $call('describe')['targets']);

        // The local assessor explicitly verifies competence before any cross-app release.
        $assessment = $this->api('FL-164', '/api/reviews', ['review_code'=>'RV01', 'staff_id'=>$person, 'skill_id'=>$skill,
            'evidence_id'=>$evidence, 'outcome'=>'competent', 'review_date'=>$day, 'assessor_name'=>'Assessor',
            'verification_ref'=>$cert['certificate_number'], 'findings'=>'Verified course and assessment']);
        $this->setupRoster();
        // The pinned adapter accepts the literal certification flag "1".
        $this->api('FL-231', '/api/roles', ['role_code'=>'OP', 'name'=>'Operator', 'requires_certification'=>'1']);
        $valid = $assessment['review']['valid_until_date'];
        $check = $this->review('C215', 'FL-164', 'FL-231', ['confirmedRelease'=>true, 'scheduledFor'=>$valid.'T09:30']);
        self::assertSame('competent', $check['eligibility_code']);
        self::assertSame(0, $this->value('FL-231', 'SELECT COUNT(*) FROM shifts'));
        $ready = $matrix();
        self::assertSame('competent', $ready['cells'][0]['status']);
        self::assertSame('ready', $ready['assignment_readiness']);
        $choices = $call('describe');
        self::assertSame([$cert['id']], array_column($choices['sources'], 'id'));
        self::assertSame([$evidence], array_column($choices['targets'], 'id'));
        self::assertSame([$peer], array_column($choices['reviewers'], 'id'));
        $scope = ['source'=>$cert['id'], 'target'=>$evidence];
        $form = $call('form', $scope);
        $issued = $day.'T13:00:00Z';
        $scope += ['revision'=>$form['revision'], 'reviewer'=>$peer, 'confirmSite'=>true, 'confirmEvidence'=>true,
            'expires'=>time()+600, 'evidence'=>'IND-01', 'answers'=>['issuedAt'=>$issued, 'utcOffsetMinutes'=>0,
                'confirmIssueInstant'=>true, 'confirmAssessment'=>true]];
        $preview = $call('preview', $scope);
        $grant = $call('grant', ['confirm'=>$preview['confirm'], 'manual'=>true]+$scope);
        self::assertSame('granted', $grant['status']);
        $action = ['id'=>$grant['id'], 'manual'=>true];
        $review = fn($op, $confirm = '', $manual = false) => $handoff->recipient($peer, $op, $grant['id'], $confirm, $manual);
        $this->denied('not_sent', fn() => $review('inspect'));
        for ($i=0; $i<2; $i++) self::assertSame('sent', $call('send', $action)['status']);
        $this->denied('not_permitted', fn() => $handoff->recipient($this->owner, 'inspect', $grant['id'], '', false));
        $pending = $review('inspect');
        self::assertSame('pending', $pending['status']);
        self::assertSame($issued, $pending['fields']['issued_at']);
        $this->denied('manual_approval_required', fn() => $review('reviewed', $pending['confirm']));
        $this->denied('stale_preview', fn() => $review('reviewed', 'wrong', true));
        for ($i=0; $i<2; $i++) self::assertSame('reviewed', $review('reviewed', $pending['confirm'], true)['status']);
        self::assertSame(1, $this->value('FL-164', 'SELECT COUNT(*) FROM suite_handoff_decisions'));
        self::assertSame(1, $this->value('FL-164', 'SELECT COUNT(*) FROM reviews'));
        self::assertSame('revoked', $call('revoke', $action)['status']);
        $this->denied('not_permitted', fn() => $review('inspect'));
        self::assertSame('ready', $matrix()['assignment_readiness']);
    }

    private function privateLookup(string $route, string $source, string $destination, array $fields): void
    {
        $a = $this->apps[$source];
        $b = $this->apps[$destination];
        $call = fn($app, $op, $data = []) => $this->host->run($app, $this->owner, ['operation'=>$op]+$data);
        $recipe = $call($a, 'overview')['recipes'][$route];
        $scope = ['recipe'=>$route, 'business'=>$this->business, 'destination'=>$b, 'zone'=>'Australia/Sydney',
            'confirmedSite'=>true, 'factoryMatch'=>true, 'confirmedPrivate'=>true, 'evidenceRef'=>'MATCH-'.$route,
            'checkPeriodConfirmed'=>true,
            'expiresAt'=>time()+600, 'selection'=>array_intersect_key($recipe, ['fields'=>1, 'targetFields'=>1])];
        foreach (['reference'=>$a, 'target'=>$b] as $key=>$app) {
            $choices = $call($a, 'choices', ['instance'=>$app]+$scope)['rows'];
            self::assertCount(1, $choices, $key);
            $scope[$key] = $choices[0]['id'];
        }
        $review = fn($extra) => $this->routes->review($this->suite, $this->owner, ['decisions'=>[
            $extra+['routeId'=>$route, 'revision'=>1, 'operation'=>'preview']+$scope,
        ]])['results'][0];
        self::assertSame('private_confirmation_required', $review(['confirmedPrivate'=>false])['code']);
        $preview = $review([]);
        self::assertTrue($preview['success'], json_encode($preview));
        $grant = $review(['operation'=>'activate', 'enrol'=>true, 'confirm'=>$preview['preview']['digest']]);
        self::assertTrue($grant['success'], json_encode($grant));
        $ctx = ['link'=>$grant['linkId'], 'revision'=>$grant['linkRevision']];
        $view = $call($b, 'inspect', $ctx);
        self::assertSame($fields, array_keys($view['state']['references'][0]));
        self::assertFalse($view['canPropose']);
        self::assertSame([], $view['events']);
        self::assertSame('revoked', $call($a, 'revoke', $ctx)['status']);
    }

    private function registerAsset(string $code, string $name): array
    {
        $this->api('FL-243', '/api/setup', ['organisation_name'=>'Site A', 'default_site_name'=>'Site A',
            'default_location_code'=>'MAIN', 'asset_prefix'=>'INV', 'default_unit'=>'unit', 'currency'=>'AUD',
            'date_format'=>'DD/MM/YYYY', 'load_demo'=>false]);
        $location = $this->api('FL-243', '/api/locations', ['location_code'=>'MAIN', 'name'=>'Stores', 'site_name'=>'Site A'])['location'];
        return $this->api('FL-243', '/api/assets', ['asset_code'=>$code, 'name'=>$name, 'serial_number'=>'SN-01',
            'location_id'=>$location['id'], 'condition_grade'=>'excellent', 'quantity'=>1, 'unit'=>'unit'])['asset'];
    }

    private function approvedHours(string $name, ?int $net = null): void
    {
        $this->api('FL-234', '/api/setup', ['organisation_name'=>'Site A', 'currency'=>'AUD', 'date_format'=>'DD/MM/YYYY',
            'week_start_day'=>'monday', 'time_unit'=>'hours', 'timezone'=>'Australia/Sydney',
            'default_cost_rate_cents'=>4000, 'default_bill_rate_cents'=>6500]);
        $person = $this->api('FL-234', '/api/staff', ['staff_code'=>'WORKER', 'full_name'=>$name,
            'employment_type'=>'full_time', 'base_pay_rate_cents'=>4000])['staff']['id'];
        $job = $this->api('FL-234', '/api/jobs', ['job_code'=>'JOB01', 'name'=>'Window service', 'client_name'=>'Kiosk'])['job']['id'];

        $shift = $this->review('C283', 'FL-231', 'FL-234');
        self::assertSame('2026-07-05T21:00:00.000000Z', $shift['start_at']['utc']);
        self::assertSame('2026-07-05T23:00:00.000000Z', $shift['end_at']['utc']);
        self::assertSame(0, $this->value('FL-234', 'SELECT COUNT(*) FROM entries'));

        $code = $this->api('FL-234', '/api/codes', ['code'=>'LABOUR', 'label'=>'Cleaner', 'category'=>'engineering',
            'billable'=>true])['code']['id'];
        $this->api('FL-234', '/api/rates', ['rate_code'=>'CLEANING', 'job_id'=>$job, 'code_id'=>$code,
            'effective_from'=>'2026-07-01', 'cost_rate_cents'=>4000, 'bill_rate_cents'=>6500, 'currency'=>'AUD']);
        $sheet = $this->api('FL-234', '/api/timesheets', ['timesheet_code'=>'WEEK01', 'staff_id'=>$person,
            'week_start_date'=>'2026-07-06'])['timesheet']['id'];
        $log = fn($key, $hours, $date) => $this->api('FL-234', '/api/entries', ['timesheet_id'=>$sheet, 'entry_code'=>$key,
            'job_id'=>$job, 'code_id'=>$code, 'work_date'=>$date, 'hours'=>$hours, 'description'=>'Clean windows'])['entry']['id'];
        $ordinary = $log('STANDARD', '2.00', '2026-07-06');
        $extra = $log('UNAPPROVED', '1.00', '2026-07-07');
        $this->api('FL-234', "/api/timesheets/$sheet/submit", []);
        $this->api('FL-234', "/api/entries/$extra/reject", ['reason'=>'Unapproved overtime']);
        $this->api('FL-234', "/api/entries/$ordinary/approve", []);
        self::assertSame(1, $this->value('FL-234', "SELECT COUNT(*) FROM entries WHERE status='rejected'"));
        self::assertSame(8000, $this->value('FL-234', "SELECT SUM(approved_cost_cents) FROM entries WHERE status='approved'"));

        $this->api('FL-250', '/api/settings', ['version'=>1, 'business_name'=>'Site A', 'currency'=>'AUD',
            'labour_rates'=>[['role'=>'Cleaner', 'rate_cents_per_hour'=>4000]], 'default_labour_rate_cents'=>4000,
            'target_margin_pct'=>30, 'date_format'=>'DD/MM/YYYY', 'setup_completed'=>true], method:'PATCH');
        $target = $this->api('FL-250', '/api/jobs', ['job_code'=>'JOB01', 'title'=>'Window service', 'customer_name'=>'Kiosk',
            'accepted_estimate_cents'=>$net ?? 100000, 'invoice_status'=>'unpaid', 'start_date'=>'2026-07-01',
            'target_end_date'=>'2026-09-10'])['data']['id'];
        if ($net !== null) {
            $budget = $this->review('C294', 'FL-242', 'FL-250');
            self::assertSame($net, $budget['net_minor']);
            self::assertSame((int)round($net * 0.10), $budget['tax_minor']);
            self::assertSame($net, $this->value('FL-250', 'SELECT accepted_estimate_cents FROM jobs WHERE is_demo=0'));
        }
        $facts = $this->review('C286', 'FL-234', 'FL-250');
        self::assertSame(120, $facts['duration_min']);
        self::assertSame(8000, $facts['cost_minor']);
        self::assertSame('AUD', $facts['currency']);
        self::assertSame(0, $this->value('FL-250', 'SELECT COUNT(*) FROM time_entries'));

        // C286 is a review. A separate operator action records the corresponding labour line.
        $post = fn() => $this->api('FL-250', '/api/time-entries', ['job_id'=>$target, 'entry_code'=>'STANDARD',
            'worker_name'=>$name, 'labour_role'=>'Cleaner', 'work_date'=>'2026-07-06',
            'hours_worked'=>$facts['duration_min'] / 60], 'record-approved-cost-01');
        $record = $post();
        self::assertSame($record['data']['id'], $post()['data']['id']);
        self::assertSame(1, $this->value('FL-250', 'SELECT COUNT(*) FROM time_entries'));
        self::assertSame($facts['cost_minor'], $this->value('FL-250', "SELECT SUM(labour_cost_cents) FROM time_entries WHERE status='recorded'"));
    }

    /** Scoped owner reviews. Approval here only acknowledges a proposal. */
    private function ownerReview(string $route, string $source, string $destination, array $consent, string $target, ?callable $revise = null): array
    {
        $a = $this->apps[$source];
        $b = $this->apps[$destination];
        $call = fn($app, $op, $data = []) => $this->host->run($app, $this->owner, ['operation'=>$op]+$data);
        $recipe = $call($a, 'overview')['recipes'][$route];
        $in = $consent+['recipe'=>$route, 'business'=>$this->business, 'destination'=>$b, 'confirmedPrivate'=>true,
            'confirmedSite'=>true, 'zone'=>'Australia/Sydney', 'evidenceRef'=>'OWNER-'.$route, 'expiresAt'=>time()+290,
            'selection'=>array_intersect_key($recipe, ['fields'=>1, 'targetFields'=>1])];
        foreach (['reference'=>$a, 'target'=>$b] as $key=>$app) {
            $choices = $call($a, 'choices', ['instance'=>$app]+$in)['rows'];
            if ($key === 'reference') {
                self::assertCount(1, $choices, "$route source");
                $in[$key] = $choices[0]['id'];
            } else {
                self::assertContains($target, array_column($choices, 'id'), "$route destination");
                $in[$key] = $target;
            }
        }
        $review = fn($extra) => $this->routes->review($this->suite, $this->owner, ['decisions'=>[
            $extra+['routeId'=>$route, 'revision'=>1, 'operation'=>'preview']+$in,
        ]])['results'][0];
        self::assertSame('review_only_consent_required', $review([])['code']);
        $extra = ['reviewOnly'=>true];
        $preview = $review($extra);
        self::assertTrue($preview['success'], $route.json_encode($preview));
        $hash = $preview['preview']['digest'];
        $grant = $review($extra+['operation'=>'activate', 'enrol'=>true, 'confirm'=>$hash]);
        self::assertTrue($grant['success'], json_encode($grant));
        $q = ['link'=>$grant['linkId'], 'revision'=>$grant['linkRevision']];
        $send = $q+['confirm'=>$hash];
        $call($a, 'enable', $send);
        for ($i=0; $i<2; $i++) self::assertSame('review', $call($a, 'propose', $send)['status']);
        $pending = $call($b, 'inspect', $q)['state'];
        self::assertSame([$preview['preview']['reviewFields']], $pending['references']);
        self::assertDoesNotMatchRegularExpression('/Private|Belongings/i', json_encode($pending['references']));
        $decision = $q+['confirm'=>$pending['decisionToken']];
        $this->denied('stale_preview', fn() => $call($b, 'acknowledge', ['confirm'=>'old']+$decision));
        for ($i=0; $i<2; $i++) self::assertSame('reviewed', $call($b, 'acknowledge', $decision)['status']);
        if ($revise) {
            $revise();
            $this->denied('mapping_changed', fn() => $call($b, 'inspect', $q));
            $this->denied('mapping_changed', fn() => $call($a, 'propose', $send));
        }
        self::assertSame('revoked', $call($a, 'revoke', $q)['status']);
        return $pending['references'][0];
    }

    private function review(string $id, string $from, string $to, array $extra = [], ?string $record = null): array
    {
        $a = $this->apps[$from];
        $b = $this->apps[$to];
        $finance = in_array($id, ['C029', 'C286', 'C294'], true);
        $reviewer = $this->assign($a, $b);
        $owner = fn($app, $action, $input = []) => $this->host->run($app, $this->owner, ['operation'=>$action]+$input);
        $review = fn($action, $input) => $this->host->run($b, $reviewer, ['operation'=>$action]+$input);
        $recipe = $owner($a, 'overview')['recipes'][$id];
        $base = ['recipe'=>$id, 'business'=>$this->business, 'destination'=>$b, 'confirmedPrivate'=>true,
            'confirmedSite'=>true, 'zone'=>'Australia/Sydney', 'evidenceRef'=>'REF-01', 'reviewerId'=>$reviewer,
            'expiresAt'=>time()+900, 'selection'=>array_intersect_key($recipe, array_flip(['fields','targetFields']))];
        $base += $extra;
        $base += $finance ? ['confirmedFinance'=>true, 'confirmedLabour'=>true, 'financePeriod'=>'2026-07-31']
            : ($id === 'C199' ? ['confirmedRelease'=>true, 'scheduledFor'=>'2026-04-08T09:30'] : ['confirmedRoster'=>true]);
        foreach (['reference'=>$a, 'target'=>$b] as $key=>$app) {
            $choices = $owner($a, 'choices', ['instance'=>$app]+$base)['rows'];
            if ($record !== null && $key === 'reference') {
                self::assertCount(3, $choices);
                $choices = array_values(array_filter($choices, static fn($r) => $r['id'] === $record));
            }
            self::assertCount(1, $choices, "$id $key ".json_encode($choices));
            self::assertDoesNotMatchRegularExpression('/Private|leave reason/i', json_encode($choices));
            $base[$key] = $choices[0]['id'];
        }
        $decision = fn($op, $in) => $this->routes->review($this->suite, $this->owner, ['decisions'=>[
            ['operation'=>$op, 'routeId'=>$id, 'revision'=>1]+$in,
        ]])['results'][0];
        self::assertSame('review_only_consent_required', $decision('preview', $base)['code']);
        $base['reviewOnly'] = true;
        $preview = $decision('preview', $base);
        self::assertTrue($preview['success'], json_encode($preview));
        self::assertDoesNotMatchRegularExpression('/Private|leave reason/i', json_encode($preview));
        $digest = $preview['preview']['digest'];
        $link = $decision('activate', ['confirm'=>$digest, 'enrol'=>true]+$base);
        self::assertTrue($link['success'], json_encode($link));
        $q = ['link'=>$link['linkId'], 'revision'=>$link['linkRevision']];
        $send = $q+['confirm'=>$digest];
        $owner($a, 'enable', $send);
        self::assertSame([], $review('inspect', $q)['state']['references']);
        for ($i=0; $i<2; $i++) self::assertSame('review', $owner($a, 'propose', $send)['status']);
        $pending = $review('inspect', $q)['state'];
        self::assertTrue($pending['canRespond']);
        self::assertDoesNotMatchRegularExpression('/Private|leave reason/i', json_encode($pending['references']));
        if ($finance) self::assertSame(['digest'], array_keys($pending['references'][0]));
        $input = $q+['confirm'=>$pending['decisionToken']];
        $this->denied($finance ? 'finance_approval_required' : 'manual_approval_required', fn() => $review('acknowledge', $input));
        $input['manualApproval'] = true;
        $this->denied('not_permitted', fn() => $owner($b, 'acknowledge', $input));
        $this->denied('stale_preview', fn() => $review('acknowledge', ['confirm'=>'wrong']+$input));
        for ($i=0; $i<2; $i++) self::assertSame('reviewed', $review('acknowledge', $input)['status']);
        $stmt = $this->db->prepare('SELECT actor, approver, status FROM workspace_events WHERE link_id=?');
        $stmt->execute([$q['link']]);
        self::assertSame([[$this->owner, $reviewer, 'reviewed']], $stmt->fetchAll(PDO::FETCH_NUM));
        $facts = $review('inspect', $q)['state']['references'];
        self::assertCount(1, $facts);
        self::assertDoesNotMatchRegularExpression('/Private|leave reason/i', json_encode($facts));
        $view = $this->home->show($this->owner, $this->suite);
        self::assertTrue(array_column($view['connections'], null, 'id')[$id]['enabled']);
        self::assertSame('revoked', $owner($a, 'revoke', $q)['status']);
        $this->denied('stale_revision', fn() => $review('inspect', $q));
        $q['revision']++;
        $this->denied('inactive_link', fn() => $review('inspect', $q));
        return $facts[0];
    }
}
