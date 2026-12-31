<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use FormLogic\Controllers\ExternalAppApiController;
use FormLogic\Database\MySQLConnection;
use FormLogic\Database\SQLiteConnection;
use FormLogic\Services\AIService;
use FormLogic\Services\AppService;
use FormLogic\Services\CloudFlowRunner;
use FormLogic\Services\DesktopCommandService;
use FormLogic\Services\FileStorageService;
use FormLogic\Services\FlowKvService;
use FormLogic\Services\FlowService;
use FormLogic\Services\FormService;
use FormLogic\Services\NativeAppService;
use FormLogic\Services\NativeRecordEventRouter;
use FormLogic\Services\PlanService;
use FormLogic\Services\ResponseService;
use FormLogic\Services\SandboxRunner;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Flows that follow an app's own database, run in the cloud: the binding that started a run is
 * applied as a browser applies it (condition, input map, timeout, output actions), a run the server
 * cannot do all of waits for a client, a flow that writes the table it follows ends at the lineage
 * depth limit, and one pass of the dispatcher carries a chain of flows to its end.
 * Skipped without a test database or a SoftN runtime.
 */
final class NativeRecordFlowTest extends TestCase
{
    private static ?MySQLConnection $mysql = null;
    private static ?PDO $pdo = null;
    private static string $tmp = '';
    private static FormService $forms;
    private static AppService $apps;
    private static FlowService $flows;
    private static ResponseService $responses;

    private NativeAppService $native;
    private NativeRecordEventRouter $router;
    private string $owner = '';
    private string $app = '';
    /** @var list<string> */
    private array $formIds = [];
    /** The site's answer to an http_request node. */
    private \Closure $site;

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        if (is_file($root . '/.env')) \Dotenv\Dotenv::createImmutable($root)->safeLoad();
        try {
            $conn = new MySQLConnection([
                'host' => $_ENV['DB_HOST'] ?? '127.0.0.1', 'port' => $_ENV['DB_PORT'] ?? '3306', 'database' => $_ENV['DB_TEST_DATABASE'] ?? 'formlogic_test',
                'username' => $_ENV['DB_USERNAME'] ?? 'root', 'password' => $_ENV['DB_PASSWORD'] ?? '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
            ]);
            $conn->getConnection()->query('SELECT 1');
            $conn->initializeSchema();
            $conn->runMigrations();
        } catch (\Throwable $e) {
            self::markTestSkipped('No test database available: ' . $e->getMessage());
        }
        self::$mysql = $conn;
        self::$pdo = $conn->getConnection();
        self::$tmp = sys_get_temp_dir() . '/formlogic-record-flows-' . bin2hex(random_bytes(4));
        mkdir(self::$tmp . '/sqlite', 0777, true);
        $sqlite = new SQLiteConnection(self::$tmp . '/sqlite');
        self::$forms = new FormService($conn, $sqlite);
        self::$apps = new AppService($conn, self::$forms);
        self::$flows = new FlowService($conn);
        self::$responses = new ResponseService($conn, $sqlite, null, null, null, null, self::$flows);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$tmp !== '' && is_dir(self::$tmp)) self::removeTree(self::$tmp);
    }

    protected function setUp(): void
    {
        if (self::$pdo === null) $this->markTestSkipped('No test database');
        $this->native = new NativeAppService(self::$tmp . '/native-' . bin2hex(random_bytes(3)), null, getenv('FORMLOGIC_NODE_BIN') ?: null);
        if (!$this->native->available()) $this->markTestSkipped('No SoftN runtime here');
        $this->owner = 'u-' . bin2hex(random_bytes(12));
        self::$pdo->prepare("INSERT INTO users (id, email, password_hash, name) VALUES (?, ?, 'x', 'Owner')")->execute([$this->owner, $this->owner . '@test.local']);
        $app = self::$apps->createApp(['name' => 'Harvest ' . bin2hex(random_bytes(3)), 'settings' => ['softnApp' => true]], $this->owner);
        $this->app = $app['id'];
        $this->native->install($this->app, ['version' => 0, 'home' => true, 'access' => 'application', 'assets' => [], 'files' => [
            'manifest.json' => json_encode(['name' => 'Harvest', 'version' => '0.0.1', 'main' => 'ui/main.ui', 'server' => [
                'entry' => 'server/main.logic',
                'requires' => ['apiVersion' => 1, 'capabilities' => ['sql']],
                'database' => ['kind' => 'private-sqlite', 'migrations' => ['server/migrations/001.sql']],
                'routes' => [['path' => '/api/touch', 'method' => 'POST', 'handler' => 'touch', 'transaction' => 'write', 'authorization' => 'anonymous']],
            ]], JSON_UNESCAPED_SLASHES),
            'ui/main.ui' => '<Stack><Text>Harvest</Text></Stack>',
            'server/main.logic' => 'function touch(req) { softn.sql.execute("UPDATE loads SET touched = touched + 1", []); return { status: 200, body: {} }; }',
            'server/migrations/001.sql' => 'CREATE TABLE loads(id INTEGER PRIMARY KEY, crop TEXT, touched INTEGER DEFAULT 0); CREATE TABLE notes(id INTEGER PRIMARY KEY, body TEXT);',
        ]], 0);
        $this->site = static fn(): array => ['status' => 200, 'body' => '{}'];
        $this->wire();
    }

    protected function tearDown(): void
    {
        if (self::$pdo === null || $this->owner === '') return;
        self::$pdo->prepare('DELETE e FROM flow_outcome_events e JOIN flow_definitions f ON f.id = e.flow_definition_id WHERE f.owner_user_id = ?')->execute([$this->owner]);
        self::$pdo->prepare('DELETE FROM flow_kv WHERE owner_user_id = ?')->execute([$this->owner]);
        self::$pdo->prepare('DELETE FROM usage_meter WHERE user_id = ?')->execute([$this->owner]);
        self::$pdo->prepare('DELETE FROM app_forms WHERE app_id = ?')->execute([$this->app]);
        self::$pdo->prepare('DELETE FROM app_users WHERE app_id = ?')->execute([$this->app]);
        self::$pdo->prepare('DELETE FROM app_role_permissions WHERE role_id IN (SELECT id FROM app_roles WHERE app_id = ?)')->execute([$this->app]);
        self::$pdo->prepare('DELETE FROM app_roles WHERE app_id = ?')->execute([$this->app]);
        self::$pdo->prepare('DELETE FROM app_versions WHERE app_id = ?')->execute([$this->app]);
        self::$pdo->prepare('DELETE FROM apps WHERE id = ?')->execute([$this->app]);
        foreach ($this->formIds as $id) {
            self::$pdo->prepare('DELETE FROM response_metadata WHERE form_id = ?')->execute([$id]);
            self::$pdo->prepare('DELETE FROM forms WHERE id = ?')->execute([$id]);
        }
        self::$pdo->prepare('DELETE FROM flow_definitions WHERE owner_user_id = ?')->execute([$this->owner]);
        self::$pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$this->owner]);
        $this->formIds = [];
        $this->owner = '';
    }

    // ------------------------------------------------------------------ fixtures

    /** The router and the runner, linked as public/index.php links them. */
    private function wire(?SandboxRunner $sandbox = null): void
    {
        $plans = new PlanService(self::$mysql, new FileStorageService(['storagePath' => self::$tmp . '/uploads']), ['planEnforced' => false]);
        $runner = new CloudFlowRunner(
            self::$mysql, self::$responses, new AIService(), $plans, new DesktopCommandService(self::$mysql), 'https://site.example',
            fn(...$call): array => ($this->site)(...$call), CloudFlowRunner::MAX_WALL_CLOCK_SECONDS, self::$apps, $this->native, $sandbox
        );
        $this->router = new NativeRecordEventRouter(self::$flows, null, $runner);
        $runner->setRecordEventRouter($this->router);
    }

    /** A flow of the app: input, then these nodes one after the other. */
    private function flow(string $slug, array ...$nodes): array
    {
        $all = [['id' => 'in', 'type' => 'input'], ...$nodes];
        $edges = [];
        for ($i = 1; $i < count($all); $i++) $edges[] = ['source' => $all[$i - 1]['id'], 'target' => $all[$i]['id']];
        return self::$flows->createFlow($this->app, $this->owner, ['name' => $slug, 'slug' => $slug, 'flowJson' => ['nodes' => $all, 'edges' => $edges]]);
    }

    private function bind(string $flow, string $event, array $more = []): array
    {
        return self::$flows->createBinding($this->app, ['flow' => $flow, 'event' => $event, 'mode' => 'async'] + $more);
    }

    private static function insertNote(string $body = 'noted'): array
    {
        return ['id' => 'write', 'type' => 'native_record_action', 'data' => ['table' => 'notes', 'operation' => 'create', 'values' => ['body' => $body]]];
    }

    /** A person adds a load; its event is delivered as the request that wrote it delivers it. */
    private function addLoad(string $crop, bool $deliver = true): void
    {
        $this->native->manageRecord($this->app, ['table' => 'loads', 'action' => 'create', 'values' => ['crop' => $crop]], self::$flows->nativeRecordSubscriptions($this->app));
        if ($deliver) $this->native->dispatchRecordEvents($this->app, $this->router->for($this->app));
    }

    /** One pass of bin/native-record-dispatch.php. */
    private function dispatcher(float $seconds = 50, int $rounds = 100): array
    {
        return $this->router->drain($this->native, [$this->app], microtime(true) + $seconds, $rounds);
    }

    /** @return list<array<string, mixed>> */
    private function runs(string $slug): array
    {
        $statement = self::$pdo->prepare('SELECT r.* FROM flow_run_logs r JOIN flow_definitions f ON f.id = r.flow_definition_id WHERE f.app_id = ? AND f.slug = ? ORDER BY r.depth, r.created_at, r.id');
        $statement->execute([$this->app, $slug]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $table): array
    {
        return $this->native->records($this->app, $table, 0, null, ['limit' => 250])['rows'];
    }

    private function creditsUsed(): int
    {
        $statement = self::$pdo->prepare("SELECT COALESCE(SUM(`count`), 0) FROM usage_meter WHERE user_id = ? AND metric = 'cloud_flow_runs'");
        $statement->execute([$this->owner]);
        return (int) $statement->fetchColumn();
    }

    private function needsSandbox(): void
    {
        if (!(new SandboxRunner())->isAvailable()) $this->markTestSkipped('No FormLogic sandbox here');
    }

    // ------------------------------------------------------------------ the binding

    public function testTheBindingsConditionDecidesWhetherTheFlowRuns(): void
    {
        $this->needsSandbox();
        $this->flow('note-canola', self::insertNote());
        $this->bind('note-canola', 'app.record.created.loads', ['condition' => ['type' => 'expression', 'expr' => "event.data.record.crop === 'Canola'"]]);
        $this->addLoad('Wheat');
        $this->assertSame([], $this->rows('notes'));
        [$run] = $this->runs('note-canola');
        $this->assertSame('cancelled', $run['status']);
        $this->assertSame(['code' => 'cancelled', 'message' => 'Binding condition evaluated false at claim time'], json_decode($run['error_json'], true));
        $this->assertNull($run['started_at']);
        $this->assertSame(0, $this->creditsUsed(), 'a run that did not start costs nothing');

        $this->addLoad('Canola');
        $this->assertCount(1, $this->rows('notes'));
        // Both can be queued in the same second, and then nothing stored says which came first.
        $statuses = array_column($this->runs('note-canola'), 'status', 'id');
        $this->assertSame('cancelled', $statuses[$run['id']] ?? null, 'the first run stays cancelled');
        unset($statuses[$run['id']]);
        $this->assertSame(['done'], array_values($statuses));
    }

    public function testAConditionThatFailsOrNeverEndsCancelsTheRun(): void
    {
        $this->needsSandbox();
        $this->flow('note', self::insertNote());
        $this->bind('note', 'app.record.created.loads', ['condition' => ['type' => 'expression', 'expr' => 'event.data.nothing.here']]);
        $this->bind('note', 'app.record.created.loads', ['condition' => ['type' => 'expression', 'expr' => '(() => { for (;;) {} })()']]);
        $this->addLoad('Wheat');
        $this->assertSame(['cancelled', 'cancelled'], array_column($this->runs('note'), 'status'));
        $this->assertSame([], $this->rows('notes'));
    }

    public function testAConditionTheServerCannotEvaluateLeavesTheRunForAClient(): void
    {
        $this->wire(new SandboxRunner(self::$tmp . '/no-such-binary'));
        $this->flow('note', self::insertNote());
        $this->bind('note', 'app.record.created.loads', ['condition' => ['type' => 'expression', 'expr' => 'true']]);
        $this->addLoad('Wheat');
        $this->dispatcher();
        $this->assertSame(['queued'], array_column($this->runs('note'), 'status'));
        $this->assertCount(1, self::$flows->listQueuedRuns($this->app), 'a client can still claim it');
        $this->assertSame([], $this->rows('notes'));
    }

    public function testTheInputMapAndTheEventReachTheFlow(): void
    {
        $this->flow('mapped', ['id' => 'out', 'type' => 'output', 'data' => ['value' => [
            'inputs' => '$inputs', 'crop' => '$event.data.record.crop', 'event' => '$event.name', 'key' => '$event.idempotencyKey',
        ]]]);
        $binding = $this->bind('mapped', 'app.record.created.loads', ['inputMap' => ['kind' => '$event.data.record.crop', 'app' => '$app.id', 'fixed' => 7]]);
        $this->addLoad('Wheat');
        $result = json_decode($this->runs('mapped')[0]['result_json'], true);
        $this->assertEquals(['kind' => 'Wheat', 'app' => $this->app, 'fixed' => 7], $result['inputs']);
        $this->assertSame(['Wheat', 'app.record.created.loads'], [$result['crop'], $result['event']]);
        $this->assertStringEndsWith(':' . $binding['id'], $result['key']);
    }

    public function testWithoutAnInputMapTheFlowStillGetsTheEventAsItsInputs(): void
    {
        $this->flow('plain', ['id' => 'out', 'type' => 'output', 'data' => ['value' => '$inputs.event.data.record.crop']]);
        $this->bind('plain', 'app.record.created.loads');
        $this->addLoad('Wheat');
        $this->assertSame('"Wheat"', $this->runs('plain')[0]['result_json']);
    }

    public function testTheBindingsTimeoutEndsTheRun(): void
    {
        $this->site = static function (): array {
            usleep(400000);
            return ['status' => 200, 'body' => '{}'];
        };
        $this->flow('slow', ['id' => 'call', 'type' => 'http_request', 'data' => ['url' => 'https://site.example/api/health']], self::insertNote());
        $this->bind('slow', 'app.record.created.loads', ['timeoutMs' => 250]);
        $this->addLoad('Wheat');
        [$run] = $this->runs('slow');
        $this->assertSame('timeout', $run['status'], (string) $run['error_json']);
        $this->assertStringContainsString('0.25s', (string) json_decode($run['error_json'], true)['message']);
        $this->assertSame([], $this->rows('notes'));
    }

    public function testOutputActionsFollowTheRun(): void
    {
        $form = self::$forms->createForm(['userId' => $this->owner, 'title' => 'Log', 'status' => 'published', 'fields' => [
            ['id' => 'crop', 'type' => 'short_text', 'label' => 'Crop', 'required' => false, 'order' => 0, 'properties' => []],
        ]]);
        $this->formIds[] = $form['id'];
        self::$apps->addFormToApp($this->app, $form['id']);
        $this->flow('act', ['id' => 'out', 'type' => 'output', 'data' => ['value' => ['crop' => '$event.data.record.crop']]]);
        $this->bind('act', 'app.record.created.loads', ['outputActions' => [
            ['type' => 'formlogic.submitResponse', 'form' => $form['id'], 'answers' => ['crop' => '$result.crop']],
            ['type' => 'formlogic.store', 'key' => 'last', 'value' => '$result.crop'],
            ['type' => 'formlogic.store', 'key' => 'never', 'value' => 1, 'when' => '!$result.crop'],
            ['type' => 'formlogic.submitResponse', 'form' => 'not-a-form', 'answers' => ['crop' => 'x']],
        ]]);
        $this->addLoad('Wheat');
        [$run] = $this->runs('act');
        $this->assertSame('done', $run['status'], (string) $run['error_json']);
        $result = json_decode($run['result_json'], true);
        $this->assertSame('Wheat', $result['crop']);
        $this->assertCount(1, $result['outputActionErrors'], 'the action that failed is named and the others stand');
        $this->assertStringStartsWith('formlogic.submitResponse: ', $result['outputActionErrors'][0]);
        $this->assertSame(['crop' => 'Wheat'], self::$responses->getFormResponses($form['id'])[0]['answers']);
        $kv = new FlowKvService(self::$mysql);
        $this->assertSame(['last' => 'Wheat'], array_column($kv->list($this->owner, $this->app, 'flow:act'), 'v', 'k'));
    }

    public function testAnOutputActionOnlyAClientHasLeavesTheRunForOne(): void
    {
        $this->flow('tell', self::insertNote());
        $this->bind('tell', 'app.record.created.loads', ['outputActions' => [['type' => 'formlogic.toast', 'message' => 'A load came in']]]);
        $this->addLoad('Wheat');
        $this->dispatcher();
        $this->assertSame(['queued'], array_column($this->runs('tell'), 'status'));
        $this->assertSame([], $this->rows('notes'));
    }

    public function testABindingTurnedOffSinceStartsNothing(): void
    {
        $this->flow('note', self::insertNote());
        $binding = $this->bind('note', 'app.record.created.loads');
        $this->native->manageRecord($this->app, ['table' => 'loads', 'action' => 'create', 'values' => ['crop' => 'Wheat']], self::$flows->nativeRecordSubscriptions($this->app));
        $this->assertSame(0, $this->dispatcher(-1)['ran'], 'queued, not run');
        self::$flows->updateBinding($this->app, $binding['id'], ['enabled' => false]);
        $this->dispatcher();
        $this->assertSame(['queued'], array_column($this->runs('note'), 'status'));
    }

    // ------------------------------------------------------------------ chains

    public function testAFlowThatWritesTheTableItFollowsEndsAtTheDepthLimit(): void
    {
        $this->flow('touch', ['id' => 'write', 'type' => 'native_record_action', 'data' => [
            'table' => 'loads', 'operation' => 'update', 'key' => ['id' => '$event.data.record.id'], 'values' => ['crop' => 'Again'],
        ]]);
        $this->bind('touch', 'app.record.updated.loads');
        $this->addLoad('Wheat');
        $row = $this->native->manageRecord($this->app, ['table' => 'loads', 'action' => 'read', 'key' => ['id' => '1']])['record'];
        $this->native->manageRecord($this->app, ['table' => 'loads', 'action' => 'update', 'key' => ['id' => '1'], 'revision' => $row['revision'], 'values' => ['touched' => 1]], self::$flows->nativeRecordSubscriptions($this->app));

        $max = FlowService::RUN_LINEAGE_MAX_DEPTH;
        $pass = $this->dispatcher(300, $max + 10);
        $this->assertSame($max + 1, $pass['ran'], 'depths 0 to ' . $max);
        $runs = $this->runs('touch');
        $this->assertSame(range(0, $max + 1), array_map('intval', array_column($runs, 'depth')));
        $last = array_pop($runs);
        $this->assertSame(['done'], array_values(array_unique(array_column($runs, 'status'))));
        $this->assertSame(['error', null], [$last['status'], $last['started_at']], 'the one past the limit never ran');
        $this->assertSame($runs[$max]['id'], $last['parent_run_id']);
        $this->assertStringContainsString('form or table', json_decode($last['error_json'], true)['message']);
        $this->assertSame(['delivered' => [], 'ran' => 0, 'failed' => []], $this->dispatcher(), 'and nothing is left');
    }

    public function testARecordTheAppsOwnBackendWritesForAFlowCarriesTheRunToo(): void
    {
        $this->flow('ask', ['id' => 'call', 'type' => 'native_app_request', 'data' => ['method' => 'POST', 'path' => '/api/touch']]);
        $this->bind('ask', 'app.record.created.loads');
        $this->bind('ask', 'app.record.updated.loads');
        $this->addLoad('Wheat');
        $this->dispatcher(300, 2);
        $runs = array_slice($this->runs('ask'), 0, 3);
        $this->assertSame([0, 1, 2], array_map('intval', array_column($runs, 'depth')), (string) $runs[0]['error_json']);
        $this->assertSame([null, $runs[0]['id'], $runs[1]['id']], array_column($runs, 'parent_run_id'));
    }

    /** The browser runs flows too, and writes for them through these two calls. */
    public function testAWriteARunInTheBrowserMakesCarriesItsRun(): void
    {
        $this->flow('note', self::insertNote());
        $this->bind('note', 'app.record.created.loads');
        $this->bind('note', 'app.record.updated.loads');
        $this->addLoad('Wheat');
        $first = $this->runs('note')[0];
        $claim = self::$pdo->prepare('UPDATE flow_run_logs SET run_by_user_id = ? WHERE id = ?');
        $claim->execute([$this->owner, $first['id']]);
        $plans = new PlanService(self::$mysql, new FileStorageService(['storagePath' => self::$tmp . '/uploads']), ['planEnforced' => false]);
        $runner = (new \ReflectionClass(CloudFlowRunner::class))->newInstanceWithoutConstructor();
        $calls = new ExternalAppApiController(self::$apps, $this->native, self::$flows, $runner, $plans, $this->router);
        $post = fn(string $method, array $body): array => (static function ($response): array {
            return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
        })($calls->$method((new ServerRequestFactory())->createServerRequest('POST', '/api/flows/internal')->withAttribute('userId', $this->owner)->withParsedBody(['appId' => $this->app] + $body), new Response()));

        [$status, $answer] = $post('browserFlowNativeRecordAction', ['table' => 'loads', 'operation' => 'create', 'values' => ['crop' => 'Oats'], 'flowRunId' => $first['id']]);
        $this->assertSame(200, $status, json_encode($answer));
        [$status, $answer] = $post('browserFlowNativeAppRequest', ['method' => 'POST', 'path' => '/api/touch', 'flowRunId' => $first['id']]);
        $this->assertSame(200, $status, json_encode($answer));
        [, , $viaApp] = $runs = $this->runs('note');
        $this->assertSame([null, $first['id'], $first['id']], array_slice(array_column($runs, 'parent_run_id'), 0, 3));
        $this->assertSame(1, (int) $viaApp['depth']);

        // Only a run of the caller's own, and none is needed for a write no run makes.
        $claim->execute(['someone-else', $first['id']]);
        foreach (['browserFlowNativeRecordAction' => ['table' => 'loads', 'operation' => 'create', 'values' => ['crop' => 'Rye']], 'browserFlowNativeAppRequest' => ['method' => 'POST', 'path' => '/api/touch']] as $method => $body) {
            $this->assertSame([400, 'flowRunId must name a flow run of yours'], [$post($method, $body + ['flowRunId' => $first['id']])[0], $post($method, $body + ['flowRunId' => $first['id']])[1]['message']]);
        }
        $before = count($this->runs('note'));
        $this->assertSame(200, $post('browserFlowNativeRecordAction', ['table' => 'loads', 'operation' => 'create', 'values' => ['crop' => 'Rye']])[0]);
        $added = $this->runs('note');
        $this->assertCount($before + 1, $added);
        $this->assertCount(2, array_filter($added, static fn(array $run): bool => $run['parent_run_id'] === null));
    }

    public function testOnePassRunsAChainOfFlowsToItsEnd(): void
    {
        $this->flow('first', self::insertNote('from the first'));
        $this->flow('second', ['id' => 'write', 'type' => 'native_record_action', 'data' => ['table' => 'loads', 'operation' => 'create', 'values' => ['crop' => 'From the second']]]);
        $this->bind('first', 'app.record.updated.loads');
        $this->bind('second', 'app.record.created.notes');
        $this->addLoad('Wheat');
        $row = $this->native->manageRecord($this->app, ['table' => 'loads', 'action' => 'read', 'key' => ['id' => '1']])['record'];
        $this->native->manageRecord($this->app, ['table' => 'loads', 'action' => 'update', 'key' => ['id' => '1'], 'revision' => $row['revision'], 'values' => ['touched' => 1]], self::$flows->nativeRecordSubscriptions($this->app));
        // The request that wrote the record: it runs the first flow, whose own record then waits.
        $this->native->dispatchRecordEvents($this->app, $this->router->for($this->app));
        $this->assertSame(['done'], array_column($this->runs('first'), 'status'));
        $this->assertSame([], $this->runs('second'));

        $pass = $this->dispatcher();
        $this->assertSame(1, $pass['ran']);
        [$second] = $this->runs('second');
        $this->assertSame(['done', 1, $this->runs('first')[0]['id']], [$second['status'], (int) $second['depth'], $second['parent_run_id']]);
        $this->assertSame(['Wheat', 'From the second'], array_column($this->rows('loads'), 'crop'));
    }

    public function testAPassThatIsOutOfTimeStillDeliversAndTheNextOneRuns(): void
    {
        $this->flow('note', self::insertNote());
        $this->bind('note', 'app.record.created.loads');
        $this->addLoad('Wheat', false);
        $this->assertSame(['delivered' => [$this->app => 1], 'ran' => 0, 'failed' => []], $this->dispatcher(-1));
        $this->assertSame(['queued'], array_column($this->runs('note'), 'status'));
        $this->assertSame(1, $this->dispatcher()['ran']);
        $this->assertCount(1, $this->rows('notes'));
    }

    public function testARunLeftFromBeforeYesterdayWaitsForAClient(): void
    {
        $this->flow('note', self::insertNote());
        $this->bind('note', 'app.record.created.loads');
        $this->addLoad('Wheat', false);
        $this->dispatcher(-1);
        self::$pdo->prepare('UPDATE flow_run_logs SET created_at = NOW() - INTERVAL 2 DAY WHERE app_id = ?')->execute([$this->app]);
        $this->assertSame(0, $this->dispatcher()['ran']);
        $this->assertSame(['queued'], array_column($this->runs('note'), 'status'));
    }

    public function testAnEventQueuedBeforeItCarriedItsRunStillStartsAChain(): void
    {
        $this->flow('note', self::insertNote());
        $binding = $this->bind('note', 'app.record.created.loads');
        $deliver = $this->router->for($this->app);
        $this->assertSame(1, $deliver(bin2hex(random_bytes(16)), 'app.record.created.loads', ['record' => ['crop' => 'Wheat']], [$binding['id']]));
        // One that names a run of another account, or none that exists, starts its own chain too.
        $this->assertSame(1, $deliver(bin2hex(random_bytes(16)), 'app.record.created.loads', ['record' => []], [$binding['id'], FlowService::RUN_BINDING_PREFIX . 'no-such-run']));
        $this->assertSame([['done', 0, null], ['done', 0, null]], array_map(static fn(array $run) => [$run['status'], (int) $run['depth'], $run['parent_run_id']], $this->runs('note')));
    }

    public function testTheListAWriteCarriesStaysWithinWhatItsWritersTake(): void
    {
        $this->flow('note', self::insertNote());
        $id = $this->bind('note', 'app.record.created.loads')['id'];
        $copy = self::$pdo->prepare('INSERT INTO app_flow_bindings (id, app_id, flow_definition_id, event_name, mode) SELECT ?, app_id, flow_definition_id, event_name, mode FROM app_flow_bindings WHERE id = ?');
        for ($i = 0; $i < 105; $i++) $copy->execute([sprintf('b-%05d-%s', $i, bin2hex(random_bytes(6))), $id]);
        $this->assertCount(100, self::$flows->nativeRecordSubscriptionsForApps([$this->app])[0]['bindings']);
        $bindings = self::$flows->nativeRecordSubscriptionsForApps([$this->app], 'run-1')[0]['bindings'];
        $this->assertCount(100, $bindings);
        $this->assertSame('fl-run-run-1', $bindings[99]);
    }

    private static function removeTree(string $path): void
    {
        foreach (scandir($path) ?: [] as $name) {
            if ($name === '.' || $name === '..') continue;
            $child = $path . '/' . $name;
            is_dir($child) && !is_link($child) ? self::removeTree($child) : @unlink($child);
        }
        @rmdir($path);
    }
}
