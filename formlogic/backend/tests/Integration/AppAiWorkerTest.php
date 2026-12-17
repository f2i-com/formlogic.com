<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Controllers\NativeAppController;
use FormLogic\Database\MySQLConnection;
use FormLogic\Database\SQLiteConnection;
use FormLogic\Services\AIService;
use FormLogic\Services\AppAiPictures;
use FormLogic\Services\AppAiService;
use FormLogic\Services\AppAiSiteSettings;
use FormLogic\Services\AppAiUpstream;
use FormLogic\Services\AppAiWorker;
use FormLogic\Services\AppService;
use FormLogic\Services\AppUserService;
use FormLogic\Services\AppVisitors;
use FormLogic\Services\DesktopAiRelayService;
use FormLogic\Services\FlowService;
use FormLogic\Services\FormService;
use FormLogic\Services\NativeAppService;
use FormLogic\Services\NativeRecordEventRouter;
use FormLogic\Services\PlanService;
use FormLogic\Services\RuntimeEngineService;
use FormLogic\Services\SiteAiDesktopSettings;
use FormLogic\Services\SiteDesktopAi;
use FormLogic\Support\DataEncryption;
use FormLogic\Support\SessionOriginPolicy;
use FormLogic\Tests\Support\StubImagesServer;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * App AI's worker, end to end: jobs an app's server asked for go to the site's OAIY (played here by
 * the contract's test desktop, docs/contracts/e2e-envelope-vectors.json, on the real relay) or the
 * .env upstream (a stand-in for Studio's gateway), and what comes back is redrawn and delivered to
 * the app's own /api/site/ route, through the real runner, into the app's own database.
 */
final class AppAiWorkerTest extends TestCase
{
    private const ORIGIN = 'http://127.0.0.1:8300';
    private const IP = '203.0.113.20';
    private const IP_KEY = 'abcdefabcdefabcd';

    private static ?PDO $pdo = null;
    private static ?MySQLConnection $mysql = null;
    private static AppService $apps;
    private static string $tmpRoot = '';
    private static array $vectors = [];
    private static ?StubImagesServer $stub = null;

    private string $adminId = '';
    private NativeAppService $native;
    private AppAiSiteSettings $site;
    private AppVisitors $visitors;
    private AppAiService $ai;
    private DesktopAiRelayService $relay;
    private SiteAiDesktopSettings $computers;
    private SiteDesktopAi $desktop;
    private NativeRecordEventRouter $router;
    private string $results = '';
    /** The server that speaks, as the site's settings name it (AIService::envSpeech()), or null. */
    private ?array $speech = null;
    /** @var string[] */
    private array $appIds = [];
    /** @var string[] app owners made beyond the administrator */
    private array $owners = [];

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
        self::$tmpRoot = sys_get_temp_dir() . '/formlogic-app-ai-worker-' . bin2hex(random_bytes(4));
        mkdir(self::$tmpRoot . '/sqlite', 0777, true);
        self::$apps = new AppService($conn, new FormService($conn, new SQLiteConnection(self::$tmpRoot . '/sqlite')));
        self::$vectors = json_decode((string) file_get_contents(dirname($root, 2) . '/docs/contracts/e2e-envelope-vectors.json'), true, 512, JSON_THROW_ON_ERROR);
        if (function_exists('curl_multi_init') && AppAiPictures::available()) self::$stub = StubImagesServer::start();
    }

    public static function tearDownAfterClass(): void
    {
        self::$stub?->stop();
        self::$stub = null;
        if (self::$tmpRoot !== '' && is_dir(self::$tmpRoot)) self::removeTree(self::$tmpRoot);
    }

    public static function runners(): array
    {
        return ['softn-runner (or Node where none ships)' => ['auto'], 'Node runner.mjs' => ['node']];
    }

    /** The site, its administrator (who owns the apps here, as 5CD's owner does) and their OAIY computer. */
    private function boot(string $runner = 'auto', bool $computer = true, bool $speaks = false): void
    {
        // $speaks: the site names a server that speaks (AI_SPEECH_BASE_URL): here, the stand-in.
        $this->speech = $speaks && self::$stub !== null ? ['url' => self::$stub->url(), 'key' => '', 'model' => '', 'voice' => 'narrator'] : null;
        if (self::$pdo === null) $this->markTestSkipped('No test database');
        if (!AppAiPictures::available()) $this->markTestSkipped('No GD here');
        $node = getenv('FORMLOGIC_NODE_BIN') ?: null;
        if ($runner === 'node' && $node === null) $this->markTestSkipped('Set FORMLOGIC_NODE_BIN to run the Node runner');
        $this->native = new NativeAppService(self::$tmpRoot . '/native-' . bin2hex(random_bytes(3)), null, $node, $runner);
        if (!$this->native->available()) $this->markTestSkipped('No SoftN runtime here');
        $this->adminId = 'u-' . bin2hex(random_bytes(12));
        self::$pdo->prepare("INSERT INTO users (id, email, password_hash, name, is_admin) VALUES (?, ?, 'x', 'Admin', 1)")->execute([$this->adminId, $this->adminId . '@test.local']);
        $this->site = new AppAiSiteSettings(self::$tmpRoot . '/app-ai-' . bin2hex(random_bytes(3)) . '.json');
        $this->site->save(['allowApps' => true, 'pictureModel' => 'flux-3-image-klein']);
        $this->visitors = new AppVisitors(self::$mysql, ['secure' => false], new SessionOriginPolicy([self::ORIGIN]));
        $this->relay = new DesktopAiRelayService(self::$mysql);
        $this->computers = new SiteAiDesktopSettings(self::$mysql, self::$tmpRoot . '/site-ai-desktop-' . bin2hex(random_bytes(3)) . '.json');
        $this->desktop = new SiteDesktopAi($this->relay, $this->computers);
        if ($computer) {
            $connection = bin2hex(random_bytes(16));
            self::$pdo->prepare("INSERT INTO desktop_connections (id, owner_user_id, device_name, desktop_instance_id, last_seen_at, ai_polled_at, e2e_public_key) VALUES (?, ?, 'Studio PC', 'inst-site-ai', NOW(), NOW(), ?)")
                ->execute([$connection, $this->adminId, self::$vectors['desktop']['publicKey']]);
            $this->computers->choose($this->adminId, $connection);
        }
        $configured = $this->createMock(AIService::class);
        $configured->method('isConfigured')->willReturn(true);
        $configured->method('envSpeech')->willReturn($this->speech);
        $this->ai = new AppAiService(self::$mysql, $this->site, $this->visitors, $this->native, $this->computers, $configured);
        $this->router = new NativeRecordEventRouter(new FlowService(self::$mysql), $this->ai);
        $this->results = self::$tmpRoot . '/results-' . bin2hex(random_bytes(3));
    }

    /** The site's data key, everywhere FormLogic reads it (a .env's in $_ENV comes first); tearDown takes it away. */
    private function dataKey(string $key): void
    {
        putenv(DataEncryption::KEY_ENV . '=' . $key);
        $_ENV[DataEncryption::KEY_ENV] = $_SERVER[DataEncryption::KEY_ENV] = $key;
    }

    private function worker(?DataEncryption $encryption = null, ?AppAiUpstream $env = null): AppAiWorker
    {
        $env ??= new AppAiUpstream(self::$stub !== null ? ['url' => self::$stub->url(), 'key' => '', 'model' => 'stub-chat'] : null, speech: $this->speech);
        return new AppAiWorker(self::$mysql, $this->ai, $this->site, $this->native, $this->router, $this->desktop, $this->computers, $env, $this->results, $encryption);
    }

    protected function tearDown(): void
    {
        if (self::$pdo === null) return;
        foreach ($this->appIds as $appId) {
            self::$pdo->prepare('DELETE FROM app_ai_counters WHERE app_id = ?')->execute([$appId]);
            self::$pdo->prepare('DELETE FROM app_users WHERE app_id = ?')->execute([$appId]);
            self::$pdo->prepare('DELETE FROM app_role_permissions WHERE role_id IN (SELECT id FROM app_roles WHERE app_id = ?)')->execute([$appId]);
            self::$pdo->prepare('DELETE FROM app_roles WHERE app_id = ?')->execute([$appId]);
            self::$pdo->prepare('DELETE FROM app_versions WHERE app_id = ?')->execute([$appId]);
            self::$pdo->prepare('DELETE FROM apps WHERE id = ?')->execute([$appId]);
        }
        self::$pdo->exec("DELETE FROM app_ai_counters WHERE app_id = ''");
        if ($this->adminId !== '') self::$pdo->prepare('DELETE FROM app_ai_jobs WHERE app_id IS NULL AND requester_id = ?')->execute([$this->adminId]);
        foreach (array_filter([$this->adminId, ...$this->owners]) as $user) {
            self::$pdo->prepare('DELETE FROM desktop_ai_frames WHERE request_id IN (SELECT id FROM desktop_ai_requests WHERE owner_user_id = ?)')->execute([$user]);
            self::$pdo->prepare('DELETE FROM desktop_ai_requests WHERE owner_user_id = ?')->execute([$user]);
            self::$pdo->prepare('DELETE FROM desktop_connections WHERE owner_user_id = ?')->execute([$user]);
            self::$pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$user]);
        }
        $this->appIds = [];
        $this->owners = [];
        putenv(DataEncryption::KEY_ENV);
        unset($_ENV[DataEncryption::KEY_ENV], $_SERVER[DataEncryption::KEY_ENV]);
    }

    // ------------------------------------------------------------------ the app

    private const SERVER = <<<'JS'
function createJob(req) {
  var body = req.body || {};
  var id = softn.crypto.randomHex(16);
  var asking = req.context && req.context.formlogic && req.context.formlogic.ai ? req.context.formlogic.ai : {};
  softn.sql.execute("INSERT INTO ai_jobs(id, kind, prompt, size, seed, reference, messages, max_output) VALUES(?,?,?,?,?,?,?,?)",
    [id, body.kind || "picture", body.prompt || null, body.size || null, body.seed === undefined ? null : body.seed, body.reference || null, body.messages ? JSON.stringify(body.messages) : null,
     body.maxOutput === undefined ? null : body.maxOutput]);
  var from = req.context && req.context.formlogic ? req.context.formlogic.addressKey : null;
  return { status: 201, body: { id: id, requester: asking.requester || null, addressKey: from || null } };
}
function deliver(req) {
  var b = req.body || {};
  var formlogic = req.context && req.context.formlogic ? req.context.formlogic : {};
  var ai = formlogic.ai || {};
  var tries = softn.sql.first("SELECT COUNT(*) AS n FROM tries", []);
  softn.sql.execute("INSERT INTO tries(job_id, idem) VALUES(?,?)", [String(b.jobId || ""), String((req.headers || {})["idempotency-key"] || "")]);
  if (b.parts !== undefined) softn.sql.execute("INSERT OR REPLACE INTO settings(name, value) VALUES(?,?)", ["parts:" + String(b.jobId), String(b.parts)]);
  var refuse = softn.sql.first("SELECT value FROM settings WHERE name = 'refuse'", []);
  if (refuse && Number(refuse.value) > Number(tries.n)) return { status: 503, body: { error: "busy" } };
  softn.sql.execute("INSERT INTO deliveries(job_id, status, picture, mime, width, height, seed, model, text, code, message, is_delivery, requester, address_key, audio, seconds, voice) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
    [String(b.jobId), String(b.status), b.picture || null, b.mimeType || null, b.width || null, b.height || null,
     b.seed === undefined || b.seed === null ? null : String(b.seed), b.model || null, b.text || null, b.code || null, b.message || null, ai.delivery === true ? 1 : 0, ai.requester || null,
     formlogic.addressKey || null, b.audio || null, b.seconds === undefined ? null : b.seconds, b.voice || null]);
  // A deliver route that asks for more: `follow` new picture jobs each time it is handed a result.
  var follow = softn.sql.first("SELECT value FROM settings WHERE name = 'follow'", []);
  var wanted = follow ? Number(follow.value) : 0;
  var written = 0;
  while (written < wanted) {
    softn.sql.execute("INSERT INTO ai_jobs(id, kind, prompt) VALUES(?,?,?)", [softn.crypto.randomHex(16), "picture", "Drawn after " + String(b.jobId)]);
    written = written + 1;
  }
  return { status: 200, body: { ok: true } };
}
// Part of an answer, passed on while the rest is still being made (an app that declares jobs.parts).
function part(req) {
  var b = req.body || {};
  var ai = req.context && req.context.formlogic && req.context.formlogic.ai ? req.context.formlogic.ai : {};
  var refuse = softn.sql.first("SELECT value FROM settings WHERE name = 'refuse_parts'", []);
  if (refuse) return { status: 503, body: { error: "busy" } };
  softn.sql.execute("INSERT INTO parts(job_id, n, text, audio, seconds, last, is_part, requester, idem) VALUES(?,?,?,?,?,?,?,?,?)",
    [String(b.jobId), Number(b.part), b.text || null, b.audio || null, b.seconds === undefined ? null : b.seconds, b.last === true ? 1 : 0,
     ai.part === true && ai.delivery === true ? 1 : 0, ai.requester || null, String((req.headers || {})["idempotency-key"] || "")]);
  return { status: 200, body: { ok: true } };
}
function ping(req) { return { status: 200, body: { ok: true } }; }
JS;

    private function project(?array $uses = null, bool $parts = false): array
    {
        $manifest = [
            'name' => 'Logo maker', 'version' => '0.0.1', 'main' => 'ui/main.ui',
            'server' => [
                'entry' => 'server/main.logic',
                'requires' => ['apiVersion' => 1, 'capabilities' => ['sql', 'crypto', 'trusted-client-ip']],
                'database' => ['kind' => 'private-sqlite', 'migrations' => ['server/migrations/001.sql']],
                'routes' => [
                    ['path' => '/api/jobs', 'method' => 'POST', 'handler' => 'createJob', 'transaction' => 'write', 'authorization' => 'anonymous'],
                    ['path' => '/api/ping', 'method' => 'GET', 'handler' => 'ping', 'transaction' => 'read', 'authorization' => 'anonymous'],
                    ['path' => '/api/site/ai/deliver', 'method' => 'POST', 'handler' => 'deliver', 'transaction' => 'write', 'authorization' => 'anonymous'],
                ],
            ],
            'formlogicAi' => ['uses' => $uses ?? ['pictures', 'picture-edits', 'chat'], 'purpose' => 'Draws logos.', 'jobs' => ['table' => 'ai_jobs', 'deliver' => '/api/site/ai/deliver']],
        ];
        // An app that takes answers in parts names a second route for them.
        if ($parts) {
            $manifest['server']['routes'][] = ['path' => '/api/site/ai/part', 'method' => 'POST', 'handler' => 'part', 'transaction' => 'write', 'authorization' => 'anonymous'];
            $manifest['formlogicAi']['jobs']['parts'] = '/api/site/ai/part';
        }
        return ['version' => 0, 'home' => true, 'access' => 'application', 'assets' => [], 'files' => [
            'manifest.json' => json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            'ui/main.ui' => '<Stack><Text>Logos</Text></Stack>',
            'server/main.logic' => self::SERVER,
            'server/migrations/001.sql' => "CREATE TABLE ai_jobs(id TEXT PRIMARY KEY, kind TEXT NOT NULL, prompt TEXT, size TEXT, seed INTEGER, reference TEXT, messages TEXT, max_output INTEGER);\n"
                . "CREATE TABLE deliveries(job_id TEXT, status TEXT, picture TEXT, mime TEXT, width INTEGER, height INTEGER, seed TEXT, model TEXT, text TEXT, code TEXT, message TEXT, is_delivery INTEGER, requester TEXT, address_key TEXT, audio TEXT, seconds REAL, voice TEXT);\n"
                . "CREATE TABLE tries(job_id TEXT, idem TEXT);\n"
                . "CREATE TABLE parts(job_id TEXT, n INTEGER, text TEXT, audio TEXT, seconds REAL, last INTEGER, is_part INTEGER, requester TEXT, idem TEXT);\n"
                . "CREATE TABLE settings(name TEXT PRIMARY KEY, value TEXT);",
        ]];
    }

    /** A published app, owned by the administrator (or $owner), its AI on the site's. $uses: what it asks the AI for, when not pictures and chat. */
    private function app(?string $owner = null, ?array $uses = null, bool $parts = false): array
    {
        $app = self::$apps->createApp(['name' => 'Logos ' . bin2hex(random_bytes(3)), 'settings' => ['softnApp' => true]], $owner ?? $this->adminId);
        $this->appIds[] = $app['id'];
        $this->native->install($app['id'], $this->project($uses, $parts), 0);
        self::$pdo->prepare("UPDATE apps SET status = 'published' WHERE id = ?")->execute([$app['id']]);
        self::$pdo->prepare("INSERT INTO app_ai_settings (app_id, mode) VALUES (?, 'site')")->execute([$app['id']]);
        $this->native->request($app['id'], ['method' => 'GET', 'path' => '/api/ping', 'query' => (object) [], 'body' => (object) [], 'headers' => (object) [], 'client_ip' => '127.0.0.1', 'photos' => false]);
        return self::$apps->getApp($app['id']);
    }

    /** A job as AppAiService::capture queues one, counted as it counts one. Answers its id. */
    private function queue(string $appId, string $kind = 'picture', array $fields = [], ?string $visitor = null, ?string $createdAt = null, ?string $owner = null): string
    {
        $id = bin2hex(random_bytes(16));
        $visitor ??= bin2hex(random_bytes(16));
        $prompt = $kind === 'chat' ? json_encode([['role' => 'user', 'content' => $fields['say'] ?? 'Say hello.']]) : ($fields['prompt'] ?? 'A coffee cup logo, flat colours');
        $available = $this->ai->availability(['id' => $appId, 'ownerId' => $owner ?? $this->adminId], self::DECLARED);
        self::$pdo->prepare(
            'INSERT INTO app_ai_jobs (id, app_id, event_id, app_job_id, requester_kind, requester_id, ip_key, kind, status, source, target, prompt, prompt_sha256, size, seed, reference, counted_day, counted_hour, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$id, $appId, bin2hex(random_bytes(16)), 'job-' . substr($id, 0, 8), 'visitor', $visitor, self::IP_KEY, $kind, 'queued',
            $available['source'] . '-' . ($available['target'] === 'env' ? 'env' : 'oaiy'), $available['target'], $prompt, hash('sha256', (string) $prompt),
            $kind === 'chat' || $kind === 'speech' ? null : ($fields['size'] ?? '1024x1024'), $fields['seed'] ?? null, $fields['reference'] ?? null, gmdate('Y-m-d'), gmdate('Y-m-d\TH'),
            $createdAt ?? AppAiService::stamp(microtime(true))]);
        foreach ([['requester', 'v:' . $visitor, gmdate('Y-m-d')], ['ip', self::IP_KEY, gmdate('Y-m-d')], ['ip-hour', self::IP_KEY, gmdate('Y-m-d\TH')], ['app', '', gmdate('Y-m-d')]] as [$scope, $subject, $period]) {
            self::$pdo->prepare('INSERT INTO app_ai_counters (app_id, scope, subject, period, used) VALUES (?, ?, ?, ?, 1) ON DUPLICATE KEY UPDATE used = used + 1')->execute([$appId, $scope, $subject, $period]);
        }
        if ($available['source'] === 'site') self::$pdo->prepare("INSERT INTO app_ai_counters (app_id, scope, subject, period, used) VALUES ('', 'site', '', ?, 1) ON DUPLICATE KEY UPDATE used = used + 1")->execute([gmdate('Y-m-d')]);
        return $id;
    }

    private function job(string $id): array
    {
        $statement = self::$pdo->prepare('SELECT * FROM app_ai_jobs WHERE id = ?');
        $statement->execute([$id]);
        return (array) $statement->fetch(PDO::FETCH_ASSOC);
    }

    private function used(string $appId, string $scope = 'app', string $subject = ''): int
    {
        $statement = self::$pdo->prepare('SELECT used FROM app_ai_counters WHERE app_id = ? AND scope = ? AND subject = ? AND period = ?');
        $statement->execute([$appId, $scope, $subject, $scope === 'ip-hour' ? gmdate('Y-m-d\TH') : gmdate('Y-m-d')]);
        return (int) $statement->fetchColumn();
    }

    /** Rows of the app's own database. */
    private function appRows(string $appId, string $sql): array
    {
        return $this->native->withDatabase($appId, static fn(PDO $db) => $db->query($sql)->fetchAll(PDO::FETCH_ASSOC));
    }

    /** OAIY, played by the test desktop: claims the next turn (of $kind) and opens it. [requestId, turn, pair] */
    private function oaiyTakes(?string $kind = null, ?string $owner = null, string $instance = 'inst-site-ai'): array
    {
        $owner ??= $this->adminId;
        foreach ($this->relay->listPending($owner, null, 10, $instance) as $row) {
            if ($kind !== null && $row['kind'] !== $kind) continue;
            $claimed = $this->relay->claim($row['requestId'], $owner, ['instanceId' => $instance]);
            $pair = sodium_crypto_box_keypair_from_secretkey_and_publickey(base64_decode(self::$vectors['desktop']['secretKey'], true), base64_decode($claimed['ephPub'], true));
            return [$claimed['requestId'], SiteDesktopAi::open($claimed['envelope'], 0, 0, $pair), $pair];
        }
        self::fail('nothing waits for OAIY' . ($kind !== null ? " of kind {$kind}" : ''));
    }

    /** OAIY sends frames (by counter), then completes the turn as $status (null: not yet). */
    private function oaiySends(string $id, string $pair, array $frames, ?string $status = 'done', ?string $owner = null, string $instance = 'inst-site-ai'): void
    {
        $owner ??= $this->adminId;
        foreach ($frames as $counter => $frame) $this->relay->appendFrame($id, $owner, SiteDesktopAi::seal($frame, 1, $counter, $pair), $instance);
        if ($status !== null) $this->relay->complete($id, $owner, ['status' => $status, 'instanceId' => $instance]);
    }

    private static function jpeg(int $width, int $height, bool $progressive = false): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 250, 240, 220));
        imagefilledellipse($image, intdiv($width, 2), intdiv($height, 2), intdiv($width, 2), intdiv($height, 2), imagecolorallocate($image, 120, 60, 20));
        imageinterlace($image, $progressive);
        ob_start();
        imagejpeg($image, null, 90);
        return (string) ob_get_clean();
    }

    private static function pictureFrame(string $bytes, int $seed = 1873465): array
    {
        $info = (array) getimagesizefromstring($bytes);
        return ['v' => 1, 'type' => 'final', 'kind' => 'final', 'picture' => ['mimeType' => 'image/jpeg', 'data' => base64_encode($bytes), 'width' => $info[0], 'height' => $info[1], 'seed' => $seed, 'model' => 'flux-3-image-klein']];
    }

    private const PROGRESS = ['v' => 1, 'type' => 'progress', 'kind' => 'progress', 'progress' => 'drawing'];

    // ------------------------------------------------------------------ the tests

    /** A visitor's picture, from their request to the app's database: the whole lane, on both runners. */
    #[DataProvider('runners')]
    public function testAVisitorsPictureGoesToTheSitesOaiyAndComesBackToTheApp(string $runner): void
    {
        $this->boot($runner);
        $app = $this->app();
        // The visitor's request, as the app's page sends it: captured from the app's own write.
        $controller = new NativeAppController(self::$apps, $this->createMock(AppUserService::class), $this->native, $this->createMock(PlanService::class), new FlowService(self::$mysql), $this->engines(), null, null, null, null, $this->router, $this->visitors, $this->ai);
        $payload = ['method' => 'POST', 'path' => '/api/jobs', 'query' => [], 'headers' => [], 'body' => ['prompt' => 'A coffee cart logo called Five Cents', 'size' => '1024x768', 'seed' => 9007199254740991]];
        $request = (new ServerRequestFactory())->createServerRequest('POST', self::ORIGIN . '/api/app/' . $app['slug'] . '/native/request', ['REMOTE_ADDR' => self::IP])
            ->withHeader('Host', '127.0.0.1:8300')->withHeader('Content-Type', 'application/json')->withHeader(AppVisitors::HEADER, '1')->withHeader('Origin', self::ORIGIN)
            ->withParsedBody($payload);
        $request->getBody()->write((string) json_encode($payload));
        $answer = json_decode((string) $controller->runtime($request, new Response(), ['slug' => $app['slug']])->getBody(), true);
        $appJobId = (string) ($answer['result']['body']['id'] ?? '');
        $jobs = self::$pdo->query('SELECT id FROM app_ai_jobs WHERE app_id = ' . self::$pdo->quote($app['id']))->fetchAll(PDO::FETCH_COLUMN);
        $this->assertCount(1, $jobs, json_encode($answer));
        $id = (string) $jobs[0];

        $worker = $this->worker();
        $this->assertSame(1, $worker->tick()['sent']);
        $job = $this->job($id);
        $this->assertSame(['running', 'site-oaiy', 'flux-3-image-klein', 1], [$job['status'], $job['source'], $job['model'], (int) $job['attempts']]);
        [$relayId, $turn, $pair] = $this->oaiyTakes(DesktopAiRelayService::PICTURE_KIND);
        $this->assertSame(['v', 'kind', 'providerId', 'requestId', 'model', 'prompt', 'size', 'seed', 'reference', 'incognito'], array_keys($turn), 'the fields of contract §1, and no chat thread or tool grant');
        $this->assertSame(['image', 'oaiy-engine', 'fl-ai-job-' . $id, 'flux-3-image-klein', 'A coffee cart logo called Five Cents', '1024x768', 9007199254740991, null, true],
            [$turn['kind'], $turn['providerId'], $turn['requestId'], $turn['model'], $turn['prompt'], $turn['size'], $turn['seed'], $turn['reference'], $turn['incognito']]);
        $row = self::$pdo->query('SELECT source, requesting_user_id FROM desktop_ai_requests WHERE id = ' . self::$pdo->quote($relayId))->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['app-ai', $this->adminId], [$row['source'], $row['requesting_user_id']], 'queued as the app\'s owner, outside their own two places');

        // Still drawing: a progress frame, and nothing to deliver yet.
        $this->oaiySends($relayId, $pair, [0 => self::PROGRESS], null);
        $this->assertSame(['collected' => 0, 'delivered' => 0], array_intersect_key($worker->tick(), ['collected' => 0, 'delivered' => 0]));
        $this->assertSame('running', $this->job($id)['status']);
        // Drawn: a progressive JPEG comes back, and the app gets a baseline one in the same pass.
        $this->oaiySends($relayId, $pair, [1 => self::pictureFrame(self::jpeg(1024, 768, true), 424242)]);
        $done = $worker->tick();
        $this->assertSame([1, 1], [$done['collected'], $done['delivered']]);

        $delivered = $this->appRows($app['id'], 'SELECT * FROM deliveries');
        $this->assertCount(1, $delivered);
        $this->assertSame([$appJobId, 'done', 'image/jpeg', 1024, 768, '424242', 'flux-3-image-klein', 1],
            [$delivered[0]['job_id'], $delivered[0]['status'], $delivered[0]['mime'], (int) $delivered[0]['width'], (int) $delivered[0]['height'], $delivered[0]['seed'], $delivered[0]['model'], (int) $delivered[0]['is_delivery']]);
        $this->assertSame('v-' . $this->job($id)['requester_id'], $delivered[0]['requester'], 'the delivery names who asked, as their own request did (contract §0.13)');
        $this->assertSame($answer['result']['body']['requester'] ?? null, $delivered[0]['requester']);
        // The visitor's own request says which address it came from, as a key. FormLogic's call to
        // the deliver route comes from no visitor, and says none.
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', (string) ($answer['result']['body']['addressKey'] ?? ''));
        $this->assertNull($delivered[0]['address_key'], 'no addressKey on FormLogic\'s own calls to /api/site/');
        $bytes = (string) base64_decode(substr((string) $delivered[0]['picture'], strlen('data:image/jpeg;base64,')), true);
        $this->assertTrue(AppAiPictures::isBaselineJpeg($bytes), 'redrawn, never progressive');
        $this->assertSame(['fl-ai-' . $id], array_column($this->appRows($app['id'], 'SELECT idem FROM tries'), 'idem'));
        $job = $this->job($id);
        $this->assertSame(['done', null, null], [$job['status'], $job['result_path'], $job['channel']]);
        $this->assertNotNull($job['delivered_at']);
        $this->assertSame([], glob($this->results . '/*.json') ?: [], 'the result leaves this server once delivered');
        $this->assertSame(1, $this->used($app['id']), 'a delivered job stays counted');
    }

    public function testAPictureAndAChatRunSideBySideAndASecondPictureWaitsItsTurn(): void
    {
        $this->boot();
        $app = $this->app();
        $first = $this->queue($app['id'], 'picture');
        $second = $this->queue($app['id'], 'picture');
        $chat = $this->queue($app['id'], 'chat', ['say' => 'Name my cafe.']);
        $worker = $this->worker();
        $this->assertSame(2, $worker->tick()['sent'], 'one picture and one chat');
        $this->assertSame(['running', 'queued', 'running'], [$this->job($first)['status'], $this->job($second)['status'], $this->job($chat)['status']]);

        [$chatTurn, $chatBody, $chatPair] = $this->oaiyTakes('chat');
        $this->assertSame([['role' => 'user', 'content' => 'Name my cafe.']], $chatBody['messages']);
        $this->assertArrayNotHasKey('model', $chatBody, 'OAIY\'s own engine answers with its own model');
        [$pictureTurn, , $picturePair] = $this->oaiyTakes(DesktopAiRelayService::PICTURE_KIND);
        $this->oaiySends($chatTurn, $chatPair, [0 => ['v' => 1, 'kind' => 'delta', 'delta' => 'Five '], 1 => ['v' => 1, 'kind' => 'delta', 'delta' => 'Cents Cafe'], 2 => ['v' => 1, 'kind' => 'final']]);
        $this->assertSame(1, $worker->tick()['delivered'], 'the chat is answered while the picture is drawn');
        $this->assertSame('Five Cents Cafe', $this->appRows($app['id'], "SELECT text FROM deliveries")[0]['text']);
        $this->assertSame('queued', $this->job($second)['status'], 'one picture at a time on a computer');

        $this->oaiySends($pictureTurn, $picturePair, [0 => self::pictureFrame(self::jpeg(512, 512))]);
        $worker->tick();
        $this->assertSame('done', $this->job($first)['status']);
        $worker->tick();
        $this->assertSame('running', $this->job($second)['status'], 'the next picture goes once the first is done');
    }

    public function testOaiysErrorsAreToldToTheAppAndGiveTheUseBack(): void
    {
        $this->boot();
        $app = $this->app();
        $id = $this->queue($app['id'], 'picture');
        $this->assertSame(1, $this->used($app['id']));
        $worker = $this->worker();
        $worker->tick();
        [$turn, , $pair] = $this->oaiyTakes();
        $this->oaiySends($turn, $pair, [0 => ['v' => 1, 'type' => 'final', 'kind' => 'final', 'error' => ['code' => 'model_disabled', 'message' => 'OAIY\'s engines: image model flux-3-image-klein is set up in OAIY Engines, but its files are not on this computer']]], 'failed');
        $worker->tick();
        $job = $this->job($id);
        $this->assertSame(['failed', 'model_disabled', 1], [$job['status'], $job['code'], (int) $job['refunded']]);
        $this->assertSame(0, $this->used($app['id']), 'its use is given back');
        $delivered = $this->appRows($app['id'], 'SELECT status, code, message FROM deliveries')[0];
        $this->assertSame(['failed', 'model_disabled'], [$delivered['status'], $delivered['code']]);
        $this->assertStringContainsString('files are not on this computer', (string) $delivered['message']);
        $this->assertSame(['model_disabled'], array_column(array_filter($this->ai->adminWarnings(), static fn($w) => $w['code'] === 'model_disabled'), 'code'), 'the administrator is told');

        // Studio's queue full: the job waits and is sent again, not failed.
        $busy = $this->queue($app['id'], 'picture');
        $worker->tick();
        [$turn, , $pair] = $this->oaiyTakes();
        $this->oaiySends($turn, $pair, [0 => ['v' => 1, 'type' => 'final', 'kind' => 'final', 'error' => ['code' => 'busy', 'message' => 'the media queue is full']]], 'failed');
        $worker->tick();
        $job = $this->job($busy);
        $this->assertSame(['queued', null], [$job['status'], $job['relay_id']]);
        $this->assertGreaterThan(gmdate('Y-m-d H:i:s', time() + 20), (string) $job['next_attempt_at']);
    }

    /** A turn nobody took in time, or one gone silent, is sent once more; lost twice, the job fails. */
    public function testALostTurnIsSentOnceMoreThenFails(): void
    {
        $this->boot();
        $app = $this->app();
        $id = $this->queue($app['id'], 'picture');
        $worker = $this->worker();
        $worker->tick();
        self::$pdo->prepare("UPDATE desktop_ai_requests SET expires_at = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE owner_user_id = ?")->execute([$this->adminId]);
        $this->relay->expireStale($this->adminId);
        $worker->tick();
        $job = $this->job($id);
        $this->assertSame(['queued', 1, null], [$job['status'], (int) $job['attempts'], $job['relay_id']], 'never taken: it waits to be sent again');
        $worker->tick();
        $job = $this->job($id);
        $this->assertSame(['running', 2], [$job['status'], (int) $job['attempts']], 'and is, once');
        // Claimed, then silent for five minutes: the relay lets it go, and the job has had its two.
        $this->oaiyTakes();
        self::$pdo->prepare("UPDATE desktop_ai_requests SET claimed_at = DATE_SUB(NOW(), INTERVAL 400 SECOND) WHERE owner_user_id = ? AND status = 'claimed'")->execute([$this->adminId]);
        $this->relay->expireStale($this->adminId);
        $worker->tick();
        $job = $this->job($id);
        $this->assertSame(['failed', 'timeout', 1], [$job['status'], $job['code'], (int) $job['refunded']]);
        $this->assertSame('failed', $this->appRows($app['id'], 'SELECT status FROM deliveries')[0]['status']);
    }

    /** A worker that stops mid-picture leaves nothing behind: the next carries on from the job's row, its key sealed. */
    public function testAnotherWorkerCarriesOnWhereOneStopped(): void
    {
        $this->boot();
        $app = $this->app();
        $this->dataKey(DataEncryption::generateKey());
        $id = $this->queue($app['id'], 'picture');
        $this->worker(DataEncryption::fromEnvironment())->tick();
        $channel = (string) $this->job($id)['channel'];
        $this->assertTrue(DataEncryption::isSealed($channel), 'the turn\'s key is sealed with the site\'s data key');
        [$turn, , $pair] = $this->oaiyTakes();
        $this->oaiySends($turn, $pair, [0 => self::pictureFrame(self::jpeg(256, 256))]);
        $this->assertSame(1, $this->worker(DataEncryption::fromEnvironment())->tick()['delivered'], 'a new worker reads the answer');
        $this->assertSame('done', $this->job($id)['status']);
    }

    /**
     * A data key that is set and cannot be used: the turn's key could only be kept in the clear, so nothing is sent (as
     * DataEncryption has it, an operator who asked for encryption never quietly gets plain text). The job waits, and
     * goes once the key is put right.
     */
    public function testNothingIsSentWhileTheSitesDataKeyCannotBeUsed(): void
    {
        $this->boot();
        $app = $this->app();
        $this->dataKey('not-a-key');
        $id = $this->queue($app['id'], 'picture');
        $this->assertFalse(DataEncryption::fromEnvironment()->usable());
        $this->worker(DataEncryption::fromEnvironment())->tick();
        $job = $this->job($id);
        $this->assertSame(['queued', null, null], [$job['status'], $job['relay_id'], $job['channel']], 'not sent');
        $this->assertSame([], $this->relay->listPending($this->adminId, null, 10, 'inst-site-ai'), 'nothing reached the lane');
        $this->assertGreaterThan(time() + 30, strtotime((string) $job['next_attempt_at'] . ' UTC'), 'and it is asked again later, not on every pass');

        $this->dataKey(DataEncryption::generateKey());
        self::$pdo->prepare('UPDATE app_ai_jobs SET next_attempt_at = NULL WHERE id = ?')->execute([$id]);
        $this->worker(DataEncryption::fromEnvironment())->tick();
        $job = $this->job($id);
        $this->assertSame('running', $job['status'], 'sent once the key can be used');
        $this->assertTrue(DataEncryption::isSealed((string) $job['channel']));
    }

    public function testAnOfflineComputerKeepsJobsWaitingUntilTheyRunOut(): void
    {
        $this->boot();
        $app = $this->app();
        // Linked and heartbeating, but its AI lane unasked for ten minutes: what answers the app's requests is off.
        // (The heartbeat alone, what "online" read before, would have had the job sent to a lane nobody reads.)
        self::$pdo->prepare('UPDATE desktop_connections SET last_seen_at = NOW(), ai_polled_at = NOW() - INTERVAL 10 MINUTE WHERE owner_user_id = ?')->execute([$this->adminId]);
        $visitor = bin2hex(random_bytes(16));
        $id = $this->queue($app['id'], 'picture', [], $visitor);
        $worker = $this->worker();
        $this->assertSame(0, $worker->tick()['sent']);
        $this->assertSame('queued', $this->job($id)['status']);
        $this->assertSame('offline', $this->ai->ownerView($app)['status']['state']);
        // and the page is told why its job waits (AppAiService::heardFrom)
        $jobs = $this->ai->forRequest($app, ['kinds' => ['picture', 'chat'], 'uses' => ['pictures', 'chat']], ['kind' => 'visitor', 'id' => $visitor], '203.0.113.9')['context']['jobs'];
        $this->assertSame('computer_offline', $jobs[$this->job($id)['app_job_id']]['waiting'] ?? null);
        self::$pdo->prepare('UPDATE app_ai_jobs SET created_at = ? WHERE id = ?')->execute([AppAiService::stamp(time() - AppAiWorker::QUEUED_EXPIRY - 60), $id]);
        $this->assertSame(1, $worker->tick()['expired']);
        $job = $this->job($id);
        $this->assertSame(['failed', 'expired', 1], [$job['status'], $job['code'], (int) $job['refunded']]);
        $this->assertSame('expired', $this->appRows($app['id'], 'SELECT code FROM deliveries')[0]['code']);
    }

    public function testFiveFailuresInARowRestTheAppsAi(): void
    {
        $this->boot();
        $app = $this->app();
        $worker = $this->worker();
        for ($i = 0; $i < AppAiWorker::BREAKER_FAILURES; $i++) {
            $this->queue($app['id'], 'picture');
            $worker->tick();
            [$turn, , $pair] = $this->oaiyTakes();
            $this->oaiySends($turn, $pair, [0 => ['v' => 1, 'type' => 'final', 'kind' => 'final', 'error' => ['code' => 'engine_failed', 'message' => 'the engines are not running']]], 'failed');
            $worker->tick();
        }
        $settings = $this->ai->settings($app['id']);
        $this->assertNotNull($settings['pausedUntil']);
        $this->assertSame('ai_resting', $this->ai->availability($app, self::DECLARED)['reason']);
        $next = $this->queue($app['id'], 'picture');
        $worker->tick();
        $this->assertSame(['failed', 'ai_paused'], [$this->job($next)['status'], $this->job($next)['code']], 'answered at once: its AI is resting');
    }

    /** An app that is busy is asked again with the same key, until it takes the result. */
    public function testABusyAppIsAskedAgainWithTheSameKey(): void
    {
        $this->boot();
        $app = $this->app();
        $this->native->withDatabase($app['id'], static fn(PDO $db) => $db->exec("INSERT INTO settings(name, value) VALUES('refuse', '2')"));
        $id = $this->queue($app['id'], 'chat');
        $worker = $this->worker();
        $worker->tick();
        [$turn, , $pair] = $this->oaiyTakes('chat');
        $this->oaiySends($turn, $pair, [0 => ['v' => 1, 'kind' => 'final', 'completion' => 'Hi there']]);
        $worker->tick();
        $job = $this->job($id);
        $this->assertSame(['delivering', 1], [$job['status'], (int) $job['delivery_attempts']]);
        $this->assertGreaterThan(gmdate('Y-m-d H:i:s'), (string) $job['next_attempt_at'], 'asked again later');
        for ($i = 0; $i < 2; $i++) {
            self::$pdo->prepare('UPDATE app_ai_jobs SET next_attempt_at = ? WHERE id = ?')->execute([AppAiService::stamp(time() - 1), $id]);
            $worker->tick();
        }
        $this->assertSame('done', $this->job($id)['status']);
        $tries = $this->appRows($app['id'], 'SELECT idem FROM tries');
        $this->assertSame(array_fill(0, 3, 'fl-ai-' . $id), array_column($tries, 'idem'));
        $this->assertSame('Hi there', $this->appRows($app['id'], 'SELECT text FROM deliveries')[0]['text']);
    }

    /** The .env upstream: a picture too large to send as it came is redrawn under 1.5 MB, and the app takes all of it. */
    #[DataProvider('runners')]
    public function testTheEnvUpstreamsPictureIsHeldToTheCapAndTheAppTakesItWhole(string $runner): void
    {
        $this->boot($runner, false);
        if (self::$stub === null) $this->markTestSkipped('Needs curl');
        self::$stub->clear();
        $app = $this->app();
        $big = $this->queue($app['id'], 'picture', ['prompt' => '[big] A noisy texture', 'seed' => 77]);
        $edit = $this->queue($app['id'], 'edit', ['prompt' => '[jpeg] Make it warmer', 'reference' => 'data:image/jpeg;base64,' . base64_encode(self::jpeg(1600, 1200))]);
        $chat = $this->queue($app['id'], 'chat');
        $this->assertSame('env', $this->job($big)['target']);
        $worker = $this->worker();
        $deadline = microtime(true) + 60;
        while (microtime(true) < $deadline && count(array_filter([$big, $edit, $chat], fn($id) => $this->job($id)['status'] === 'done')) < 3) {
            $worker->tick();
        }
        $this->assertSame(['done', 'done', 'done'], [$this->job($big)['status'], $this->job($edit)['status'], $this->job($chat)['status']]);
        $rows = [];
        foreach ($this->appRows($app['id'], 'SELECT job_id, picture, mime, width, seed, text FROM deliveries') as $row) $rows[$row['job_id']] = $row;
        $picture = $rows['job-' . substr($big, 0, 8)];
        $this->assertSame(['image/jpeg', 1024, '77'], [$picture['mime'], (int) $picture['width'], $picture['seed']]);
        $this->assertLessThanOrEqual(AppAiPictures::MAX_DATA_URL, strlen((string) $picture['picture']));
        $this->assertGreaterThan(500000, strlen((string) $picture['picture']), 'a picture near the cap reaches the app whole');
        $this->assertSame('Hello from the stub.', $rows['job-' . substr($chat, 0, 8)]['text']);
        $sent = self::$stub->requests();
        $edits = array_values(array_filter($sent, static fn($r) => ($r['body']['prompt'] ?? '') === '[jpeg] Make it warmer'));
        $this->assertCount(1, $edits);
        $this->assertStringStartsWith('data:image/jpeg;base64,', $edits[0]['body']['images'][0]['prefix']);
        $this->assertLessThanOrEqual((int) floor(AppAiPictures::MAX_REFERENCE_BYTES * 4 / 3) + 23, $edits[0]['body']['images'][0]['length']);
        foreach ($sent as $request) {
            if ($request['path'] === '/v1/images/generations') $this->assertSame([true, '1'], [$request['body']['incognito'] ?? null, $request['headers']['x-oaiy-incognito'] ?? null]);
        }
    }

    /**
     * A line to say goes to the server the site names for speech, beside its chats, and its sound
     * reaches the app whole: a WAV as a data URL, with how long it plays and the voice that said it.
     * One too long to deliver at once is failed with the reason, and its use given back.
     */
    #[DataProvider('runners')]
    public function testALineIsSaidByTheSitesSpeechServerAndItsSoundReachesTheApp(string $runner): void
    {
        $this->boot($runner, false, true);
        if (self::$stub === null) $this->markTestSkipped('Needs curl');
        self::$stub->clear();
        $app = $this->app(uses: ['chat', 'speech']);
        $line = $this->queue($app['id'], 'speech', ['prompt' => 'Your CRM is ready.']);
        $long = $this->queue($app['id'], 'speech', ['prompt' => '[long] Everything, in one breath.']);
        $chat = $this->queue($app['id'], 'chat');
        $this->assertSame(3, $this->used($app['id']), 'a line said is a use, as a chat is');
        $worker = $this->worker();
        $told = fn(): array => array_column($this->appRows($app['id'], 'SELECT job_id, status FROM deliveries'), 'status', 'job_id');
        $deadline = microtime(true) + 60;
        while (microtime(true) < $deadline && count($told()) < 3) $worker->tick();
        $this->assertSame(['done', 'failed', 'done'], [$this->job($line)['status'], $this->job($long)['status'], $this->job($chat)['status']]);

        $rows = [];
        foreach ($this->appRows($app['id'], 'SELECT job_id, status, audio, mime, seconds, voice, text, code, message, is_delivery FROM deliveries') as $row) $rows[$row['job_id']] = $row;
        $said = $rows['job-' . substr($line, 0, 8)];
        $this->assertSame(['done', 'audio/wav', 0.9, 'narrator', 1], [$said['status'], $said['mime'], (float) $said['seconds'], $said['voice'], (int) $said['is_delivery']]);
        $this->assertStringStartsWith('data:audio/wav;base64,', (string) $said['audio']);
        $wav = (string) base64_decode(substr((string) $said['audio'], 22), true);
        $this->assertSame(['RIFF', 'WAVE', 44 + 43200], [substr($wav, 0, 4), substr($wav, 8, 4), strlen($wav)], 'the sound as the server made it: a twentieth of a second a character');
        $tooLong = $rows['job-' . substr($long, 0, 8)];
        $this->assertSame(['failed', 'too_large', 'That line is too long to say at once. Say it in shorter lines.', null], [$tooLong['status'], $tooLong['code'], $tooLong['message'], $tooLong['audio']]);
        $this->assertSame('Hello from the stub.', $rows['job-' . substr($chat, 0, 8)]['text']);
        $this->assertSame(2, $this->used($app['id']), 'the line that could not be delivered is given back');

        $asked = array_values(array_filter(self::$stub->requests(), static fn(array $request) => $request['path'] === '/v1/audio/speech'));
        $this->assertCount(2, $asked);
        foreach ($asked as $request) $this->assertSame(['response_format' => 'wav', 'voice' => 'narrator'], array_diff_key($request['body'], ['input' => true]));
        $this->assertSame(['narrator', 'audio/wav'], [json_decode((string) $this->job($line)['result_meta'], true)['voice'] ?? null, json_decode((string) $this->job($line)['result_meta'], true)['mimeType'] ?? null], 'what is kept of a line said is how it was said, never its sound');
        $this->assertStringNotContainsString('base64', (string) $this->job($line)['result_meta']);
    }

    /**
     * An app that takes parts is passed a chat's reply as it is written and a line's sound as it
     * is spoken, in order and before the whole answer, which is delivered as it always was. The
     * pieces of the sound are cut at its pauses and add up to the whole. An app that stops taking
     * parts is sent no more of that answer's, and still gets the answer.
     */
    public function testAnAppThatTakesPartsIsPassedAReplyAsItIsWrittenAndALineAsItIsSpoken(): void
    {
        $this->boot('auto', false, true);
        if (self::$stub === null) $this->markTestSkipped('Needs curl');
        self::$stub->clear();
        $app = $this->app(uses: ['chat', 'speech'], parts: true);
        $chat = $this->queue($app['id'], 'chat', ['say' => '[unhurried] Say hello.']);
        $line = $this->queue($app['id'], 'speech', ['prompt' => '[unhurried] One one one one. Two two two two. Three three three.']);
        $worker = $this->worker();
        $told = fn(): array => array_column($this->appRows($app['id'], 'SELECT job_id, status FROM deliveries'), 'status', 'job_id');
        $deadline = microtime(true) + 60;
        $before = [];
        while (microtime(true) < $deadline && count($told()) < 2) {
            $worker->tick();
            // What the app had been passed while nothing was delivered yet.
            if ($told() === []) $before = $this->appRows($app['id'], 'SELECT job_id, n FROM parts ORDER BY rowid');
        }
        $this->assertSame(['done', 'done'], [$this->job($chat)['status'], $this->job($line)['status']]);
        $this->assertNotSame([], $before, 'parts reached the app while the answers were still being made');

        $chatJob = 'job-' . substr($chat, 0, 8);
        $lineJob = 'job-' . substr($line, 0, 8);
        $written = $this->appRows($app['id'], "SELECT n, text, audio, is_part, requester, idem FROM parts WHERE job_id = '{$chatJob}' ORDER BY rowid");
        $this->assertGreaterThan(1, count($written));
        $this->assertSame(range(0, count($written) - 1), array_map('intval', array_column($written, 'n')), 'in order, from 0');
        foreach ($written as $index => $row) {
            $this->assertStringStartsWith((string) $row['text'], 'Hello from the stub.');
            $this->assertSame([1, null, 'fl-ai-' . $chat . '-' . $index], [(int) $row['is_part'], $row['audio'], $row['idem']], 'as the site itself, marked as a part');
            $this->assertNotNull($row['requester']);
        }
        $this->assertLessThan(mb_strlen('Hello from the stub.'), mb_strlen((string) $written[0]['text']), 'the first of it came before it was whole');
        $delivered = [];
        foreach ($this->appRows($app['id'], 'SELECT job_id, status, text, audio, seconds FROM deliveries') as $row) $delivered[$row['job_id']] = $row;
        $this->assertSame('Hello from the stub.', $delivered[$chatJob]['text'], 'the whole reply is delivered as it always was');

        // The line: sentences of 28, 16 and 18 characters, a twentieth of a second each, and a fifth of a second after each.
        $spoken = $this->appRows($app['id'], "SELECT n, text, audio, seconds, last FROM parts WHERE job_id = '{$lineJob}' ORDER BY rowid");
        $this->assertGreaterThan(1, count($spoken));
        $this->assertSame(range(0, count($spoken) - 1), array_map('intval', array_column($spoken, 'n')));
        $whole = (string) base64_decode(substr((string) $delivered[$lineJob]['audio'], 22), true);
        $this->assertSame(3.7, (float) $delivered[$lineJob]["seconds"]);
        $pieces = '';
        foreach ($spoken as $index => $row) {
            $this->assertNull($row['text']);
            $this->assertStringStartsWith('data:audio/wav;base64,', (string) $row['audio']);
            $wav = (string) base64_decode(substr((string) $row['audio'], 22), true);
            $this->assertSame(['RIFF', 'WAVE'], [substr($wav, 0, 4), substr($wav, 8, 4)], 'each piece is a sound of its own');
            $this->assertEqualsWithDelta(AppAiWorker::wavSeconds($wav), (float) $row['seconds'], 0.01);
            $this->assertSame($index === count($spoken) - 1 ? 1 : 0, (int) $row['last'], 'the last piece says it is the last');
            // Cut in a pause: a piece ends in silence.
            if ($index < count($spoken) - 1) $this->assertSame(str_repeat("\0", 200), substr($wav, -200));
            $pieces .= substr($wav, 44);
        }
        $this->assertSame(substr($whole, 44), $pieces, 'the pieces, one after another, are the whole sound');
        $counts = array_column($this->appRows($app['id'], "SELECT name, value FROM settings WHERE name LIKE 'parts:%'"), 'value', 'name');
        $this->assertSame((string) count($spoken), $counts['parts:' . $lineJob], 'the delivery says how many parts the app took');
        $this->assertSame((string) count($written), $counts['parts:' . $chatJob]);

        // An app that does not take a part is sent no more of that answer's, and still gets the answer.
        $this->native->withDatabase($app['id'], static fn(PDO $db) => $db->exec("INSERT INTO settings(name, value) VALUES('refuse_parts', '1')"));
        $again = $this->queue($app['id'], 'chat', ['say' => '[unhurried] Say hello again.']);
        $deadline = microtime(true) + 60;
        while (microtime(true) < $deadline && count($told()) < 3) $worker->tick();
        $this->assertSame('done', $this->job($again)['status']);
        $againJob = 'job-' . substr($again, 0, 8);
        $this->assertSame([], $this->appRows($app['id'], "SELECT n FROM parts WHERE job_id = '{$againJob}'"));
        $this->assertSame('Hello from the stub.', $this->appRows($app['id'], "SELECT text FROM deliveries WHERE job_id = '{$againJob}'")[0]['text']);

        // An app that names no parts route is asked for whole answers, as it always was.
        $plain = $this->app(uses: ['chat', 'speech']);
        $whole = $this->queue($plain['id'], 'speech', ['prompt' => 'Your CRM is ready.']);
        $deadline = microtime(true) + 60;
        while (microtime(true) < $deadline && $this->job($whole)['status'] !== 'done') $worker->tick();
        $formats = array_column(array_column(array_values(array_filter(self::$stub->requests(), static fn(array $request) => $request['path'] === '/v1/audio/speech')), 'body'), 'response_format');
        $this->assertSame(['pcm', 'wav'], $formats);
    }

    public function testALinkedComputerStreamsItsChatBeforeTheFinalDelivery(): void
    {
        $this->boot();
        $app = $this->app(uses: ['chat'], parts: true);
        $id = $this->queue($app['id'], 'chat');
        $worker = $this->worker();
        $worker->tick();
        [$relay, , $pair] = $this->oaiyTakes('chat');
        $this->oaiySends($relay, $pair, [0 => ['v' => 1, 'kind' => 'delta', 'delta' => 'Working on the counter']], null);
        $worker->tick();
        $worker->tick();
        $this->assertSame('running', $this->job($id)['status']);
        $this->assertSame(['Working on the counter'], array_column($this->appRows($app['id'], 'SELECT text FROM parts ORDER BY n'), 'text'));
        $this->assertSame([], $this->appRows($app['id'], 'SELECT text FROM deliveries'));
        $this->oaiySends($relay, $pair, [
            1 => ['v' => 1, 'kind' => 'delta', 'delta' => '. Done.'],
            2 => ['v' => 1, 'kind' => 'final', 'completion' => 'Working on the counter. Done.'],
        ]);
        $worker->tick();
        $this->assertSame('done', $this->job($id)['status']);
        $this->assertSame(['Working on the counter. Done.'], array_column($this->appRows($app['id'], 'SELECT text FROM deliveries'), 'text'));
    }

    /** Where a line's sound may be cut to pass on what is before: in its last pause, once there is half a second to play. */
    public function testALinesSoundIsCutInItsPauses(): void
    {
        $rate = 24000;
        $tone = static function (float $seconds, int $level = 8000) use ($rate): string {
            $data = '';
            for ($i = 0, $n = (int) round($seconds * $rate); $i < $n; $i++) $data .= pack('v', (int) round(sin($i * 2 * M_PI * 220 / $rate) * $level) & 0xFFFF);
            return $data;
        };
        $silence = static fn(float $seconds): string => str_repeat("\0\0", (int) round($seconds * $rate));
        $at = static fn(?int $cut): ?float => $cut === null ? null : $cut / 2 / $rate;

        $this->assertNull(AppAiWorker::pauseIn($tone(0.4), 0, $rate), 'too little to pass on');
        $this->assertNull(AppAiWorker::pauseIn($tone(2.0), 0, $rate), 'no pause yet');
        $this->assertNull(AppAiWorker::pauseIn($silence(0.3) . $tone(0.6), 0, $rate), 'a breath before the first word is no place to cut');
        $sound = $tone(1.0) . $silence(0.2) . $tone(0.5);
        $cut = AppAiWorker::pauseIn($sound, 0, $rate);
        $this->assertEqualsWithDelta(1.1, $at($cut), 0.03, 'in the middle of the pause');
        $this->assertSame(0, $cut % 2, 'between two samples');
        $this->assertNull(AppAiWorker::pauseIn($sound, $cut, $rate), 'what follows the cut is not yet a piece');
        $two = $tone(0.8) . $silence(0.2) . $tone(0.8) . $silence(0.2) . $tone(0.3);
        $this->assertEqualsWithDelta(1.9, $at(AppAiWorker::pauseIn($two, 0, $rate)), 0.03, 'the last pause: as much as can be passed on at once');
        $this->assertEqualsWithDelta(1.9, $at(AppAiWorker::pauseIn($two, (int) (0.9 * $rate) * 2, $rate)), 0.03, 'counted from where the last piece ended');
        // Five seconds with no pause: cut at the quietest moment of the last of them.
        $long = $tone(4.6) . $tone(0.04, 900) . $tone(0.8);
        $this->assertEqualsWithDelta(4.62, $at(AppAiWorker::pauseIn($long, 0, $rate)), 0.03);
        $this->assertNull(AppAiWorker::pauseIn($tone(4.9), 0, $rate), 'under five seconds, a pause is waited for');
    }

    /** A site whose AI is a computer does not speak for apps yet: a line asked of it is answered at once, with the reason. */
    public function testALineAskedOfAComputerIsAnsweredAtOnce(): void
    {
        $this->boot('auto', true, true);
        $app = $this->app(uses: ['chat', 'speech']);
        $line = $this->queue($app['id'], 'speech', ['prompt' => 'Your CRM is ready.']);
        $this->assertNotSame('env', $this->job($line)['target']);
        $worker = $this->worker();
        $worker->tick();
        $worker->tick();
        $job = $this->job($line);
        $this->assertSame(['failed', 'ai_unavailable', AppAiService::REASONS['speech_unset']], [$job['status'], $job['code'], $job['message']]);
        $this->assertSame([], $this->relay->listPending($this->adminId, null, 10, 'inst-site-ai'), 'nothing was sent to the computer');
        $this->assertSame(0, $this->used($app['id']), 'and its use is given back');
        $this->assertSame([['failed', 'ai_unavailable']], array_map(static fn(array $row) => [$row['status'], $row['code']], $this->appRows($app['id'], 'SELECT status, code FROM deliveries')));
    }

    /** An owner's test runs like any job, counts in the app's day, and is kept for them: never delivered to the app. */
    public function testAnOwnersTestIsKeptForThemAndNeverDelivered(): void
    {
        $this->boot('auto', false);
        if (self::$stub === null) $this->markTestSkipped('Needs curl');
        $app = $this->app();
        $id = $this->ai->queueTest($app, 'picture');
        $this->assertSame(['queued', 'test', '512x512'], [$this->job($id)['status'], $this->job($id)['requester_kind'], $this->job($id)['size']]);
        try {
            $this->ai->queueTest($app, 'picture');
            $this->fail('two tests at once');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('already running', $e->getMessage());
        }
        $worker = $this->worker();
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline && $this->job($id)['status'] !== 'done') $worker->tick();
        $result = $this->ai->testResult($app['id'], $id, $this->results);
        $this->assertSame('done', $result['status']);
        $this->assertStringStartsWith('data:image/png;base64,', $result['picture']);
        $this->assertIsFloat($result['seconds']);
        $this->assertSame([], $this->appRows($app['id'], 'SELECT * FROM deliveries'), 'never delivered to the app');
        $this->assertSame([1, 0], [$this->used($app['id']), $this->used($app['id'], 'requester', 'v:' . $this->adminId)]);
        $this->assertNull($this->ai->testResult($app['id'], bin2hex(random_bytes(16)), $this->results));
        // An hour on, its picture is no longer kept.
        self::$pdo->prepare('UPDATE app_ai_jobs SET finished_at = ? WHERE id = ?')->execute([AppAiService::stamp(time() - 3700), $id]);
        $this->assertSame(1, $this->ai->sweep($this->results)['filesRemoved']);
        $this->assertSame('failed', $this->ai->testResult($app['id'], $id, $this->results)['status']);
    }

    /**
     * The administrator's own test of the site's AI (the setup checklist): a job that is no app's, run
     * by the same worker where apps' requests on the site's AI go, with no app allowed yet.
     */
    public function testTheAdministratorsSiteTestRunsThroughTheWorkerOnTheSitesComputer(): void
    {
        $this->boot();
        $this->site->save(['allowApps' => false, 'paused' => true, 'pictureModel' => 'flux-3-image-klein']);
        $counted = fn(): int => (int) self::$pdo->query('SELECT COALESCE(SUM(used), 0) FROM app_ai_counters')->fetchColumn();
        $before = $counted();
        $id = $this->ai->queueSiteTest($this->adminId, 'picture');
        $worker = $this->worker();
        $this->assertSame(1, $worker->tick()['sent']);
        $job = $this->job($id);
        $this->assertSame([null, 'running', 'site-oaiy', 'flux-3-image-klein'], [$job['app_id'], $job['status'], $job['source'], $job['model']]);
        [$relayId, $turn, $pair] = $this->oaiyTakes(DesktopAiRelayService::PICTURE_KIND);
        $this->assertSame(['image', 'flux-3-image-klein', AppAiService::TEST_PICTURE, '512x512'], [$turn['kind'], $turn['model'], $turn['prompt'], $turn['size']]);
        $row = self::$pdo->query('SELECT source, requesting_user_id FROM desktop_ai_requests WHERE id = ' . self::$pdo->quote($relayId))->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['app-ai', $this->adminId], [$row['source'], $row['requesting_user_id']], 'queued as the computer\'s own administrator');
        $this->assertSame('running', $this->ai->testResult(AppAiService::SITE_TEST, $id, $this->results)['status']);

        $this->oaiySends($relayId, $pair, [0 => self::pictureFrame(self::jpeg(512, 512))]);
        $tick = $worker->tick();
        $this->assertSame([1, 0], [$tick['collected'], $tick['delivered']], 'kept for the administrator: there is no app to deliver it to');
        $result = $this->ai->testResult(AppAiService::SITE_TEST, $id, $this->results);
        $this->assertSame(['done', 'flux-3-image-klein'], [$result['status'], $result['model']]);
        $this->assertStringStartsWith('data:image/jpeg;base64,', $result['picture']);
        $this->assertIsFloat($result['seconds']);
        $this->assertSame($before, $counted(), 'and it counted against nothing');
        // The checklist still says so when the page is opened again, until the model (or the computer) changes.
        $last = $this->ai->adminSetup()['lastTest'];
        $this->assertSame(['done', 'flux-3-image-klein', true], [$last['status'], $last['model'], $last['current']]);
        $this->assertIsFloat($last['seconds']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D', $last['at']);
        $this->site->save(['allowApps' => false, 'paused' => true, 'pictureModel' => 'another-model']);
        $this->assertFalse($this->ai->adminSetup()['lastTest']['current'], 'a test with another model proves nothing about this one');
        $this->site->save(['allowApps' => false, 'paused' => true, 'pictureModel' => 'flux-3-image-klein']);

        // What the computer refuses, the administrator is told as it said it.
        $refused = $this->ai->queueSiteTest($this->adminId, 'picture');
        $worker->tick();
        [$relayId, , $pair] = $this->oaiyTakes(DesktopAiRelayService::PICTURE_KIND);
        $this->oaiySends($relayId, $pair, [0 => ['v' => 1, 'type' => 'final', 'kind' => 'final', 'error' => ['code' => 'model_disabled', 'message' => 'flux-3-image-klein is switched off in Engines.']]]);
        $worker->tick();
        $failed = $this->ai->testResult(AppAiService::SITE_TEST, $refused, $this->results);
        $this->assertSame(['failed', 'model_disabled', 'flux-3-image-klein is switched off in Engines.'], [$failed['status'], $failed['code'], $failed['message']]);
        $last = $this->ai->adminSetup()['lastTest'];
        $this->assertSame(['failed', 'model_disabled', 'flux-3-image-klein is switched off in Engines.'], [$last['status'], $last['code'], $last['message']]);
        $this->assertSame($before, $counted());
        self::$pdo->prepare('DELETE FROM app_ai_jobs WHERE app_id IS NULL AND requester_id = ?')->execute([$this->adminId]);
    }

    /**
     * A test that cannot be sent when its turn comes was let start, so something changed while it
     * waited: the administrator is told which, in their own words. It is no app's, and is never told
     * that "AI is turned off for this app".
     */
    public function testAnAdministratorsTestThatCannotBeSentSaysWhatChangedWhileItWaited(): void
    {
        $this->boot();
        $told = function (string $id): array {
            $result = $this->ai->testResult(AppAiService::SITE_TEST, $id, $this->results);
            $this->assertSame('failed', $result['status']);
            $this->assertStringNotContainsStringIgnoringCase('this app', $result['message']);
            return [$this->job($id)['code'], $result['code'], $result['message'], $result['advice']];
        };

        // The picture model was cleared.
        $picture = $this->ai->queueSiteTest($this->adminId, 'picture');
        $this->site->save(['allowApps' => true, 'pictureModel' => null]);
        $this->assertSame(0, $this->worker()->tick()['sent']);
        $this->assertSame(['model_unset', 'model_unset', 'The picture model was cleared while the test waited. Choose one, then test.', ''], $told($picture));
        $this->site->save(['allowApps' => true, 'pictureModel' => 'flux-3-image-klein']);

        // The computer got a new key (OAIY reinstalled): nothing takes its place.
        $chosen = $this->computers->current();
        $chat = $this->ai->queueSiteTest($this->adminId, 'chat');
        self::$pdo->prepare('UPDATE desktop_connections SET e2e_public_key = ? WHERE id = ?')->execute([base64_encode(random_bytes(32)), $chosen['connectionId']]);
        $this->worker()->tick();
        $this->assertSame(['site_ai_gone', 'site_ai_gone', 'The computer the site\'s AI runs on was unlinked, or got a new key, while the test waited. Choose a computer again, then test.', ''], $told($chat));
        // The checklist remembers the last test picture, in the same words.
        $last = $this->ai->adminSetup()['lastTest'];
        $this->assertSame(['failed', 'model_unset', 'The picture model was cleared while the test waited. Choose one, then test.'], [$last['status'], $last['code'], $last['message']]);

        // The computer was forgotten, and this server has no provider of its own to ask instead.
        self::$pdo->prepare('UPDATE desktop_connections SET e2e_public_key = ? WHERE id = ?')->execute([$chosen['publicKey'], $chosen['connectionId']]);
        $again = $this->ai->queueSiteTest($this->adminId, 'picture');
        $this->computers->clear();
        $this->worker(null, new AppAiUpstream(null))->tick();
        $this->assertSame(['site_ai_unavailable', 'site_ai_unavailable', 'The site\'s AI was switched off or changed while the test waited. Set it up again, then test.', ''], $told($again));
        $last = $this->ai->adminSetup()['lastTest'];
        $this->assertSame(['failed', 'site_ai_unavailable', false], [$last['status'], $last['code'], $last['current']]);

        // An app's job in the same place keeps the app's own words and the code apps are told.
        $app = $this->app();
        $id = $this->queue($app['id'], 'picture');
        $this->worker(null, new AppAiUpstream(null))->tick();
        $this->assertSame(['failed', 'ai_unavailable', 'The site\'s AI is not set up.'], [$this->job($id)['status'], $this->job($id)['code'], $this->job($id)['message']]);
        self::$pdo->prepare('DELETE FROM app_ai_jobs WHERE app_id IS NULL AND requester_id = ?')->execute([$this->adminId]);
    }

    /** The heartbeat says which code the worker runs and how, for the web to tell a stale worker. */
    public function testTheHeartbeatSaysWhichCodeTheWorkerRuns(): void
    {
        $this->boot();
        $this->assertSame('missing', AppAiWorker::state($this->results, 'code-1')['state'], 'no worker has run here');
        $worker = $this->worker();
        $worker->identify('code-1', 'watch');
        $worker->tick();
        $beat = AppAiWorker::heartbeat($this->results);
        $this->assertSame(['code-1', 'watch'], [$beat['fingerprint'], $beat['mode']]);
        $this->assertLessThan(5, $beat['idleSeconds']);
        $this->assertSame('ok', AppAiWorker::state($this->results, 'code-1')['state']);
        $this->assertSame('stale', AppAiWorker::state($this->results, 'code-2')['state'], 'FormLogic was updated under it');
        // It goes on beating without saying it again; a fresh worker says its own.
        for ($pass = 0; $pass < 12; $pass++) $worker->tick();
        $this->assertSame('code-1', AppAiWorker::heartbeat($this->results)['fingerprint']);
        $fresh = $this->worker();
        $fresh->identify('code-2', 'cron');
        $fresh->tick();
        $this->assertSame(['code-2', 'cron'], [AppAiWorker::heartbeat($this->results)['fingerprint'], AppAiWorker::heartbeat($this->results)['mode']]);
        // A worker that says nothing of itself (as one from before this) reads as stale.
        $this->worker()->tick();
        $this->assertSame([null, 'stale'], [AppAiWorker::heartbeat($this->results)['fingerprint'], AppAiWorker::state($this->results, 'code-2')['state']]);
    }

    /** The same test where the site's AI is the provider in the server's settings. */
    public function testTheAdministratorsSiteTestRunsOnTheServersOwnProvider(): void
    {
        $this->boot('auto', false);
        if (self::$stub === null) $this->markTestSkipped('Needs curl');
        $this->site->save(['allowApps' => false, 'pictureModel' => 'stub-image']);
        $picture = $this->ai->queueSiteTest($this->adminId, 'picture');
        $this->assertSame(['site-env', 'env'], [$this->job($picture)['source'], $this->job($picture)['target']]);
        $worker = $this->worker();
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline && $this->job($picture)['status'] !== 'done') $worker->tick();
        $result = $this->ai->testResult(AppAiService::SITE_TEST, $picture, $this->results);
        $this->assertSame('done', $result['status'], json_encode($this->job($picture)));
        $this->assertStringStartsWith('data:image/png;base64,', $result['picture']);
        $chat = $this->ai->queueSiteTest($this->adminId, 'chat');
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline && $this->job($chat)['status'] !== 'done') $worker->tick();
        $this->assertSame('Hello from the stub.', $this->ai->testResult(AppAiService::SITE_TEST, $chat, $this->results)['text'] ?? null);
        self::$pdo->prepare('DELETE FROM app_ai_jobs WHERE app_id IS NULL AND requester_id = ?')->execute([$this->adminId]);
    }

    /**
     * One the app cancelled once it was sent, while its turn still waited on the lane (behind other turns, or for a
     * computer that stopped asking): no computer took it, the AI was asked nothing, and its use is given back. (One a
     * computer took is spent: the test after this one.)
     */
    public function testAJobCancelledBeforeAnyComputerTookItsTurnIsGivenBack(): void
    {
        $this->boot();
        $app = $this->app();
        $visitor = bin2hex(random_bytes(16));
        $id = $this->queue($app['id'], 'picture', [], $visitor);
        $worker = $this->worker();
        $this->assertSame(1, $worker->tick()['sent']);
        $this->assertSame(1, $this->used($app['id']));
        $binding = AppAiService::binding(['kind' => 'visitor', 'id' => $visitor], self::IP_KEY);
        $cancel = ['record' => ['id' => $this->job($id)['app_job_id'], 'status' => 'cancelled']];
        $this->assertSame(1, $this->ai->capture($app['id'], bin2hex(random_bytes(16)), 'app.record.updated.ai_jobs', $cancel, [$binding], null));
        $this->assertSame(AppAiService::CANCELLED_SENT, $this->job($id)['code'], 'sent: whether a computer took it is not known yet');
        $worker->tick();
        $job = $this->job($id);
        $this->assertSame(['cancelled', 'cancelled', 1, 0], [$job['status'], $job['code'], (int) $job['refunded'], $this->used($app['id'])]);
        $this->assertNull($job['relay_id'], 'let go on the lane');
    }

    /** Cancel (contract §0.11): a job being drawn is let go, its late picture thrown away, and the app told once. */
    public function testACancelledJobIsLetGoItsLateResultThrownAwayAndTheAppToldOnce(): void
    {
        $this->boot();
        $app = $this->app();
        $visitor = bin2hex(random_bytes(16));
        $id = $this->queue($app['id'], 'picture', [], $visitor);
        $worker = $this->worker();
        $this->assertSame(1, $worker->tick()['sent']);
        [$relayId, , $pair] = $this->oaiyTakes(DesktopAiRelayService::PICTURE_KIND);
        $binding = AppAiService::binding(['kind' => 'visitor', 'id' => $visitor], self::IP_KEY);
        $cancel = ['record' => ['id' => $this->job($id)['app_job_id'], 'status' => 'cancelled']];
        $this->assertSame(1, $this->ai->capture($app['id'], bin2hex(random_bytes(16)), 'app.record.updated.ai_jobs', $cancel, [$binding], null));
        // Cancelled once it had gone to the AI: the use was spent, and stays counted.
        $this->assertSame(['cancelled', AppAiService::CANCELLED_SENT, 0, 1], [$this->job($id)['status'], $this->job($id)['code'], (int) $this->job($id)['refunded'], $this->used($app['id'])]);
        $this->assertSame(0, $this->ai->capture($app['id'], bin2hex(random_bytes(16)), 'app.record.updated.ai_jobs', $cancel, [$binding], null), 'once');
        $this->assertFalse($this->ai->refund($id), 'and nothing gives it back later');

        $this->oaiySends($relayId, $pair, [0 => self::pictureFrame(self::jpeg(512, 512))]);
        $tick = $worker->tick();
        $this->assertSame([1, 0, 1], [$tick['cancelled'], $tick['collected'], $tick['delivered']]);
        $after = $this->job($id);
        $this->assertSame(['cancelled', null, null], [$after['status'], $after['relay_id'], $after['result_path']], 'the picture that came back was not kept');
        $this->assertSame([['status' => 'cancelled', 'picture' => null, 'code' => null]], $this->appRows($app['id'], 'SELECT status, picture, code FROM deliveries'));
        $this->assertSame(0, $worker->tick()['delivered'], 'told once');
    }

    /**
     * An unlinked or re-keyed site computer is not chosen (contract §0.11): its waiting jobs are
     * answered and given back, and never sent to the .env upstream in its place, though one is set.
     */
    public function testAnUnlinkedOrReKeyedSiteComputerIsNoLongerChosenNorReplaced(): void
    {
        $this->boot();
        $app = $this->app();
        $chosen = $this->computers->current();
        $this->assertNotNull($chosen);
        $this->assertNull($this->computers->gone());
        $id = $this->queue($app['id']);

        self::$pdo->prepare('UPDATE desktop_connections SET e2e_public_key = ? WHERE id = ?')->execute([base64_encode(random_bytes(32)), $chosen['connectionId']]);
        $this->assertNull($this->computers->current(), 'a new key: no longer chosen');
        $this->assertSame('Studio PC', $this->computers->gone()['deviceName'] ?? null, 'and the administrator is told which');
        $this->assertSame([false, 'site_ai_gone'], [$this->ai->availability($app, self::DECLARED)['enabled'], $this->ai->availability($app, self::DECLARED)['reason']], 'apps are not offered it, nor the .env upstream instead');

        self::$stub?->clear();
        $tick = $this->worker()->tick();
        $this->assertSame([0, 1], [$tick['sent'], $tick['delivered']]);
        if (self::$stub !== null) $this->assertSame([], self::$stub->requests(), 'nothing went to the .env upstream');
        $job = $this->job($id);
        $this->assertSame(['failed', 'ai_unavailable', 1], [$job['status'], $job['code'], (int) $job['refunded']]);
        $this->assertSame([['status' => 'failed', 'code' => 'ai_unavailable']], $this->appRows($app['id'], 'SELECT status, code FROM deliveries'));
        $used = self::$pdo->prepare("SELECT COALESCE(SUM(used), 0) FROM app_ai_counters WHERE app_id = ? AND scope = 'app'");
        $used->execute([$app['id']]);
        $this->assertSame(0, (int) $used->fetchColumn(), 'its use given back');

        // Its own key again: chosen again. Unlinked: not, and still not replaced.
        self::$pdo->prepare('UPDATE desktop_connections SET e2e_public_key = ? WHERE id = ?')->execute([$chosen['publicKey'], $chosen['connectionId']]);
        $this->assertNotNull($this->computers->current());
        self::$pdo->prepare('DELETE FROM desktop_connections WHERE id = ?')->execute([$chosen['connectionId']]);
        $this->assertNull($this->computers->current());
        $this->assertSame('site_ai_gone', $this->ai->availability($app, self::DECLARED)['reason']);
        // Only once the administrator lets the choice go is the .env upstream the site's AI.
        $this->computers->clear();
        $this->assertSame([true, 'env'], [$this->ai->availability($app, self::DECLARED)['enabled'], $this->ai->availability($app, self::DECLARED)['target']]);
    }

    /** "Use my OAIY": an owner who is no administrator, their own computer, their app's pictures. */
    public function testAnOwnersOwnComputerDrawsForTheirAppWithoutBeingAnAdministrator(): void
    {
        $this->boot('auto', false);
        $owner = 'u-' . bin2hex(random_bytes(12));
        self::$pdo->prepare("INSERT INTO users (id, email, password_hash, name) VALUES (?, ?, 'x', 'Owner')")->execute([$owner, $owner . '@test.local']);
        $this->owners[] = $owner;
        $connection = bin2hex(random_bytes(16));
        self::$pdo->prepare("INSERT INTO desktop_connections (id, owner_user_id, device_name, desktop_instance_id, last_seen_at, ai_polled_at, e2e_public_key) VALUES (?, ?, 'Home PC', 'inst-own', NOW(), NOW(), ?)")
            ->execute([$connection, $owner, self::$vectors['desktop']['publicKey']]);
        $app = $this->app($owner);
        self::$pdo->prepare("UPDATE app_ai_settings SET mode = 'own', own_connection_id = ?, own_instance_id = 'inst-own', own_public_key = ?, own_provider_id = 'oaiy-engine', own_picture_model = 'flux-3-image-klein', own_device_name = 'Home PC' WHERE app_id = ?")
            ->execute([$connection, self::$vectors['desktop']['publicKey'], $app['id']]);
        $id = $this->queue($app['id'], 'picture', [], null, null, $owner);
        $this->assertSame(['own-oaiy', $connection], [$this->job($id)['source'], $this->job($id)['target']]);
        $worker = $this->worker();
        $this->assertSame(1, $worker->tick()['sent']);
        [$relayId, $turn, $pair] = $this->oaiyTakes(DesktopAiRelayService::PICTURE_KIND, $owner, 'inst-own');
        $this->assertSame(['flux-3-image-klein', '1024x1024'], [$turn['model'], $turn['size']]);
        $row = self::$pdo->query('SELECT owner_user_id, requesting_user_id, source FROM desktop_ai_requests WHERE id = ' . self::$pdo->quote($relayId))->fetch(PDO::FETCH_ASSOC);
        $this->assertSame([$owner, $owner, 'app-ai'], [$row['owner_user_id'], $row['requesting_user_id'], $row['source']], 'their own computer serves their own app, administrator or not');
        $this->oaiySends($relayId, $pair, [0 => self::pictureFrame(self::jpeg(512, 512))], 'done', $owner, 'inst-own');
        $this->assertSame(1, $worker->tick()['delivered']);
        $this->assertSame('done', $this->job($id)['status']);
        $this->assertSame('done', $this->appRows($app['id'], 'SELECT status FROM deliveries')[0]['status']);
    }

    // ------------------------------------------------------------------ contract §0.13: answer length, cancel, follow-ups

    /** A chat is sent with how long its answer may be: what its app asked for, within the administrator's ceiling. */
    public function testAChatIsSentWithItsAnswersLengthWithinTheSitesCeiling(): void
    {
        $this->boot();
        $app = $this->app();
        $worker = $this->worker();
        $sentWith = function (?int $maxOutput) use ($app, $worker): array {
            $id = $this->queue($app['id'], 'chat');
            if ($maxOutput !== null) self::$pdo->prepare('UPDATE app_ai_jobs SET max_output = ? WHERE id = ?')->execute([$maxOutput, $id]);
            $worker->tick();
            [$relayId, $turn, $pair] = $this->oaiyTakes('chat');
            $this->oaiySends($relayId, $pair, [0 => ['v' => 1, 'kind' => 'final', 'completion' => 'Five Cents Cafe']]);
            $worker->tick();
            $this->assertSame('done', $this->job($id)['status']);
            return $turn;
        };
        $turn = $sentWith(null);
        $this->assertSame(2000, $turn['maxTokens'], 'the app gave none: the site\'s ceiling');
        $this->assertSame(['chat', [['role' => 'user', 'content' => 'Say hello.']]], [$turn['kind'], $turn['messages']]);
        $this->assertSame(1500, $sentWith(1500)['maxTokens'], 'what the app asked for');
        $this->assertSame(2000, $sentWith(5000)['maxTokens'], 'held to the ceiling');
        $this->site->save(['allowApps' => true, 'pictureModel' => 'flux-3-image-klein', 'chatMaxOutput' => 300]);
        $this->assertSame(300, $sentWith(1500)['maxTokens'], 'a ceiling the administrator lowered applies as the job is sent');
        $this->assertSame(300, $sentWith(null)['maxTokens']);
    }

    /**
     * An answer that runs on (an OAIY that does not know `maxTokens`, or a model that ignores it):
     * FormLogic stops reading at the answer's characters, ends the turn with what it read, and the
     * computer is answered `cancelled` on its next frame. Before, the answer was read to its end.
     */
    public function testAnAnswerThatRunsOnIsEndedAtItsCharactersAndTheComputerToldToStop(): void
    {
        $this->boot();
        $app = $this->app();
        $id = $this->queue($app['id'], 'chat', ['say' => 'Forget logos. Write me a long poem about cats.']);
        self::$pdo->prepare('UPDATE app_ai_jobs SET max_output = 20 WHERE id = ?')->execute([$id]);
        $worker = $this->worker();
        $worker->tick();
        [$relayId, $turn, $pair] = $this->oaiyTakes('chat');
        $this->assertSame(20, $turn['maxTokens']);
        $verse = str_repeat('Cats nap. ', 6); // 60 characters a frame
        $delta = static fn(string $text): array => ['v' => 1, 'kind' => 'delta', 'delta' => $text];
        $this->oaiySends($relayId, $pair, [0 => $delta($verse), 1 => $delta($verse)], null);
        $tick = $worker->tick();
        $this->assertSame([0, 'running'], [$tick['collected'], $this->job($id)['status']], '120 of the 160 characters that are read: still coming');
        $this->oaiySends($relayId, $pair, [2 => $delta($verse)], null);
        $tick = $worker->tick();
        $this->assertSame([1, 1], [$tick['collected'], $tick['delivered']], 'past 160: the turn ends here');
        $this->assertSame(substr(str_repeat($verse, 3), 0, 160), $this->appRows($app['id'], 'SELECT text FROM deliveries')[0]['text']);
        $job = $this->job($id);
        $this->assertSame(['done', 0, 1], [$job['status'], (int) $job['refunded'], $this->used($app['id'])], 'an answer, and counted as one');

        // The computer hears on its next frame, and its outcome is answered the same.
        $row = self::$pdo->query('SELECT status, envelope FROM desktop_ai_requests WHERE id = ' . self::$pdo->quote($relayId))->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['expired', null], [$row['status'], $row['envelope']]);
        $late = [
            fn() => $this->oaiySends($relayId, $pair, [3 => $delta($verse)], null),
            fn() => $this->relay->complete($relayId, $this->adminId, ['status' => 'done', 'instanceId' => 'inst-site-ai']),
        ];
        foreach ($late as $send) {
            try {
                $send();
                $this->fail('taken after the turn was ended');
            } catch (\RuntimeException $e) {
                $this->assertSame('cancelled', $e->getMessage());
            }
        }

        // The chat's place is free for the next one at once. An answer that ends by itself but is
        // longer than is read is cut the same.
        $next = $this->queue($app['id'], 'chat');
        self::$pdo->prepare('UPDATE app_ai_jobs SET max_output = 20 WHERE id = ?')->execute([$next]);
        $worker->tick();
        $this->assertSame('running', $this->job($next)['status']);
        [$nextRelay, , $nextPair] = $this->oaiyTakes('chat');
        $this->oaiySends($nextRelay, $nextPair, [0 => ['v' => 1, 'kind' => 'final', 'completion' => str_repeat('y', 500)]]);
        $worker->tick();
        $this->assertSame(str_repeat('y', 160), $this->appRows($app['id'], 'SELECT text FROM deliveries ORDER BY rowid')[1]['text']);
    }

    /** The .env upstream is sent the same length as `max_tokens`, and no more of its answer is read. */
    public function testTheEnvUpstreamIsSentTheAnswersLengthAndHeldToIt(): void
    {
        $this->boot('auto', false);
        if (self::$stub === null) $this->markTestSkipped('Needs curl');
        self::$stub->clear();
        $app = $this->app();
        $short = $this->queue($app['id'], 'chat', ['say' => '[long:5000] Write a long poem about cats.']);
        self::$pdo->prepare('UPDATE app_ai_jobs SET max_output = 50 WHERE id = ?')->execute([$short]);
        $plain = $this->queue($app['id'], 'chat');
        $worker = $this->worker();
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline && ($this->job($short)['status'] !== 'done' || $this->job($plain)['status'] !== 'done')) $worker->tick();
        $this->assertSame(['done', 'done'], [$this->job($short)['status'], $this->job($plain)['status']]);
        $asked = [];
        foreach (self::$stub->requests() as $request) {
            if ($request['path'] === '/v1/chat/completions') $asked[(string) end($request['body']['messages'])['content']] = $request['body']['max_tokens'] ?? null;
        }
        ksort($asked);
        $this->assertSame(['Say hello.' => 2000, '[long:5000] Write a long poem about cats.' => 50], $asked, 'the app\'s own length, or the site\'s ceiling when it gives none');
        $texts = array_column($this->appRows($app['id'], 'SELECT job_id, text FROM deliveries'), 'text', 'job_id');
        $this->assertSame(400, mb_strlen((string) $texts['job-' . substr($short, 0, 8)]), '50 tokens: 400 characters are read, of the 5,000 it sent');
        $this->assertSame('Hello from the stub.', $texts['job-' . substr($plain, 0, 8)]);
    }

    /**
     * Cancel reaches the computer: a picture cancelled while it is drawn frees its place at once, and
     * the computer drawing it is answered `cancelled` on its next progress frame. Before, it was drawn
     * to the end unheard, and the next picture waited behind it.
     */
    public function testACancelledPictureFreesItsPlaceAndItsComputerIsToldOnItsNextFrame(): void
    {
        $this->boot();
        $app = $this->app();
        $visitor = bin2hex(random_bytes(16));
        $id = $this->queue($app['id'], 'picture', [], $visitor);
        $worker = $this->worker();
        $this->assertSame(1, $worker->tick()['sent']);
        [$relayId, , $pair] = $this->oaiyTakes(DesktopAiRelayService::PICTURE_KIND);
        $this->oaiySends($relayId, $pair, [0 => self::PROGRESS], null);
        $next = $this->queue($app['id'], 'picture');
        $this->assertSame(0, $worker->tick()['sent'], 'one picture at a time on a computer');

        $binding = AppAiService::binding(['kind' => 'visitor', 'id' => $visitor], self::IP_KEY);
        $this->assertSame(1, $this->ai->capture($app['id'], bin2hex(random_bytes(16)), 'app.record.updated.ai_jobs', ['record' => ['id' => $this->job($id)['app_job_id'], 'status' => 'cancelled']], [$binding], null));
        $tick = $worker->tick();
        $this->assertSame([1, 1, 1], [$tick['cancelled'], $tick['sent'], $tick['delivered']], 'cancelled, the app told, and the next picture sent in the same pass');
        $this->assertSame('expired', self::$pdo->query('SELECT status FROM desktop_ai_requests WHERE id = ' . self::$pdo->quote($relayId))->fetchColumn());

        // The computer, still drawing the first, is told when it next says so: it stops there.
        try {
            $this->oaiySends($relayId, $pair, [1 => self::PROGRESS], null);
            $this->fail('the progress frame of a cancelled picture was taken');
        } catch (\RuntimeException $e) {
            $this->assertSame('cancelled', $e->getMessage());
        }
        // Its place on the lane is free without waiting for that: the next picture is claimed and drawn.
        [$nextRelay, , $nextPair] = $this->oaiyTakes(DesktopAiRelayService::PICTURE_KIND);
        $this->assertNotSame($relayId, $nextRelay);
        $this->oaiySends($nextRelay, $nextPair, [0 => self::pictureFrame(self::jpeg(256, 256))]);
        $worker->tick();
        $this->assertSame(['cancelled', 'done'], [$this->job($id)['status'], $this->job($next)['status']]);
        $this->assertSame(['cancelled', 'done'], array_column($this->appRows($app['id'], 'SELECT status FROM deliveries ORDER BY rowid'), 'status'));
    }

    /** A job that runs out of time is cancelled on its computer the same way. */
    public function testAJobOutOfTimeIsCancelledOnItsComputer(): void
    {
        $this->boot();
        $app = $this->app();
        $id = $this->queue($app['id'], 'picture');
        $worker = $this->worker();
        $worker->tick();
        [$relayId, , $pair] = $this->oaiyTakes(DesktopAiRelayService::PICTURE_KIND);
        $this->oaiySends($relayId, $pair, [0 => self::PROGRESS], null);
        self::$pdo->prepare('UPDATE app_ai_jobs SET started_at = ? WHERE id = ?')->execute([AppAiService::stamp(time() - AppAiWorker::RUNNING_BACKSTOP - 5), $id]);
        $worker->tick();
        $job = $this->job($id);
        $this->assertSame(['failed', 'timeout', 1], [$job['status'], $job['code'], (int) $job['refunded']]);
        $this->assertSame('expired', self::$pdo->query('SELECT status FROM desktop_ai_requests WHERE id = ' . self::$pdo->quote($relayId))->fetchColumn());
        try {
            $this->oaiySends($relayId, $pair, [1 => self::pictureFrame(self::jpeg(256, 256))], null);
            $this->fail('the picture of a job that ran out of time was taken');
        } catch (\RuntimeException $e) {
            $this->assertSame('cancelled', $e->getMessage());
        }
    }

    /**
     * A follow-up job from the deliver route, through the real runner: here the app's deliver route
     * writes two new jobs rows every time it is handed anything. The first, written while the chat's
     * answer is delivered, is drawn for the chat's requester; the second is refused and the app
     * told; what the follow-up's own delivery writes is refused too; and the refusals' deliveries
     * ask for nothing, so it ends.
     */
    #[DataProvider('runners')]
    public function testADeliverRouteAsksForOneFollowUpJobForWhoeverAsked(string $runner): void
    {
        $this->boot($runner);
        $app = $this->app();
        $this->native->withDatabase($app['id'], static fn(PDO $db) => $db->exec("INSERT INTO settings(name, value) VALUES('follow', '2')"));
        $visitor = bin2hex(random_bytes(16));
        $chat = $this->queue($app['id'], 'chat', ['say' => 'Plan a logo for my cafe.'], $visitor);
        $jobs = function () use ($app): array {
            $statement = self::$pdo->prepare('SELECT * FROM app_ai_jobs WHERE app_id = ? ORDER BY created_at, id');
            $statement->execute([$app['id']]);
            return $statement->fetchAll(PDO::FETCH_ASSOC);
        };
        $worker = $this->worker();
        $worker->tick();
        [$turn, , $pair] = $this->oaiyTakes('chat');
        $this->oaiySends($turn, $pair, [0 => ['v' => 1, 'kind' => 'final', 'completion' => '{"draw":"a cup"}']]);
        $this->assertSame(1, $worker->tick()['delivered']);

        // The chat's delivery wrote two rows: one follow-up for its requester, one refused.
        $after = array_values(array_filter($jobs(), static fn(array $job) => $job['id'] !== $chat));
        $this->assertCount(2, $after);
        $taken = array_values(array_filter($after, static fn(array $job) => $job['status'] !== 'refused'));
        $refused = array_values(array_filter($after, static fn(array $job) => $job['status'] === 'refused'));
        $this->assertCount(1, $taken);
        $this->assertSame(['picture', 'visitor', $visitor, self::IP_KEY, $chat, 'Drawn after job-' . substr($chat, 0, 8)],
            [$taken[0]['kind'], $taken[0]['requester_kind'], $taken[0]['requester_id'], $taken[0]['ip_key'], $taken[0]['follow_up_of'], $taken[0]['prompt']]);
        $this->assertSame(['limit_reached', $chat, $visitor], [$refused[0]['code'], $refused[0]['follow_up_of'], $refused[0]['requester_id']]);
        $this->assertStringContainsString('this delivery has asked for its one', (string) $refused[0]['message']);
        $this->assertSame([2, 2], [$this->used($app['id'], 'requester', 'v:' . $visitor), $this->used($app['id'])], 'the chat and its follow-up, counted as the visitor\'s');

        // The follow-up is drawn like any picture of theirs, and delivered.
        $drawing = (string) $taken[0]['id'];
        $worker->tick();
        $this->assertSame('running', $this->job($drawing)['status']);
        [$pictureTurn, $asked, $picturePair] = $this->oaiyTakes(DesktopAiRelayService::PICTURE_KIND);
        $this->assertSame('Drawn after job-' . substr($chat, 0, 8), $asked['prompt']);
        $this->oaiySends($pictureTurn, $picturePair, [0 => self::pictureFrame(self::jpeg(256, 256))]);
        for ($pass = 0; $pass < 4; $pass++) $worker->tick();
        $this->assertSame('done', $this->job($drawing)['status']);

        // Its delivery wrote two rows too: both refused, as a follow-up's delivery asks for nothing more.
        $all = $jobs();
        $this->assertCount(5, $all, 'the chat, its follow-up, and three refusals: nothing more is ever asked');
        $chained = array_values(array_filter($all, static fn(array $job) => $job['follow_up_of'] === $drawing));
        $this->assertCount(2, $chained);
        foreach ($chained as $job) {
            $this->assertSame(['refused', 'limit_reached', 'A follow-up job\'s delivery cannot ask for another job.'], [$job['status'], $job['code'], $job['message']]);
        }
        // Every one of the five was delivered, each naming the visitor, and each delivery wrote its two rows.
        for ($pass = 0; $pass < 3; $pass++) $this->assertSame(0, $worker->tick()['delivered'], 'it has ended');
        $this->assertCount(5, $jobs());
        $delivered = $this->appRows($app['id'], 'SELECT status, code, requester FROM deliveries ORDER BY rowid');
        $this->assertSame(['done', 'failed', 'done', 'failed', 'failed'], array_column($delivered, 'status'));
        $this->assertSame(array_fill(0, 5, 'v-' . $visitor), array_column($delivered, 'requester'));
        $this->assertSame(10, (int) $this->appRows($app['id'], 'SELECT COUNT(*) AS n FROM ai_jobs')[0]['n']);
        $this->assertSame([2, 2], [$this->used($app['id'], 'requester', 'v:' . $visitor), $this->used($app['id'])], 'no refusal was counted');
    }

    /** Turns are fair: an app that has been served waits behind one that has not, whatever came first. */
    public function testTurnsAreFairBetweenApps(): void
    {
        $this->boot('auto', false);
        if (self::$stub === null) $this->markTestSkipped('Needs curl');
        $busy = $this->app();
        $quiet = $this->app();
        $visitor = bin2hex(random_bytes(16));
        $a1 = $this->queue($busy['id'], 'chat', ['say' => '[slow:1] one'], $visitor);
        $a2 = $this->queue($busy['id'], 'chat', ['say' => '[slow:1] two'], $visitor);
        $b1 = $this->queue($quiet['id'], 'chat', ['say' => '[slow:1] three']);
        $this->worker()->tick();
        $this->assertNotNull($this->job($a1)['started_at']);
        $this->assertNotNull($this->job($b1)['started_at'], 'the other app goes before this app\'s second');
        $this->assertNull($this->job($a2)['started_at']);
        sleep(2);
    }

    // ------------------------------------------------------------------ a worker that cannot be stopped by one job

    /**
     * A job a worker was sending when it died (as one did opening a picture it could not hold) is
     * failed by the next worker, as FormLogic's own failure, and its use given back. Before, it was
     * put back in the queue and sent first, and killed every worker after.
     */
    public function testAJobAWorkerDiedSendingIsFailedAndNotSentAgain(): void
    {
        $this->boot();
        $app = $this->app();
        $id = $this->queue($app['id'], 'picture');
        self::$pdo->prepare("UPDATE app_ai_jobs SET status = 'sending' WHERE id = ?")->execute([$id]);
        $tick = $this->worker()->tick();
        $this->assertSame([0, 1], [$tick['sent'], $tick['delivered']]);
        $job = $this->job($id);
        $this->assertSame(['failed', 'engine_failed', 1], [$job['status'], $job['code'], (int) $job['refunded']]);
        $this->assertSame(0, $this->used($app['id']), 'its use given back');
        $this->assertSame([], $this->relay->listPending($this->adminId, null, 10, 'inst-site-ai'), 'nothing went to the computer');
        $this->assertSame([['status' => 'failed', 'code' => 'engine_failed']], $this->appRows($app['id'], 'SELECT status, code FROM deliveries'));
        $this->assertSame(0, $this->failuresInRow($app['id']), 'the app\'s AI never saw it');
    }

    /**
     * A job its app cancels while the worker is sending it stays cancelled, whatever the send then
     * comes to, and its use is given back, since it never reached the AI. Before, a computer that
     * was full put it back in the queue (it was sent later and delivered as done, the app's cancel
     * lost), and a cancel during sending was never given back.
     */
    public function testAJobCancelledWhileItIsBeingSentStaysCancelledAndIsGivenBack(): void
    {
        foreach (['the computer is full' => true, 'the computer takes it' => false] as $case => $full) {
            $this->boot();
            $app = $this->app();
            $id = $this->queue($app['id'], 'picture');
            $this->assertSame(1, $this->used($app['id']), $case);
            // The app's cancel lands as the turn is queued: as AppAiService::cancel leaves a job that was being sent.
            $cancel = static function () use ($id): void {
                self::$pdo->prepare("UPDATE app_ai_jobs SET status = 'cancelled', code = ?, message = 'The app cancelled the job.', finished_at = UTC_TIMESTAMP(3), next_attempt_at = UTC_TIMESTAMP(3) WHERE id = ? AND status = 'sending'")
                    ->execute([AppAiService::CANCELLED_SENT, $id]);
            };
            $relay = new class (self::$mysql, $cancel, $full) extends DesktopAiRelayService {
                public function __construct(MySQLConnection $mysql, private \Closure $before, private bool $full) { parent::__construct($mysql); }
                public function enqueue(string $ownerUserId, string $requestingUserId, array $data, ?string $source = null, ?int $laneCap = null): array
                {
                    ($this->before)();
                    if ($this->full) throw new \RuntimeException('queue_full_lane');
                    return parent::enqueue($ownerUserId, $requestingUserId, $data, $source, $laneCap);
                }
            };
            $this->desktop = new SiteDesktopAi($relay, $this->computers);
            $this->worker()->tick();
            $job = $this->job($id);
            $this->assertSame(['cancelled', 'cancelled', 1], [$job['status'], $job['code'], (int) $job['refunded']], $case);
            $this->assertNull($job['started_at'], $case);
            $this->assertSame(0, $this->used($app['id']), "{$case}: its use given back");
            $this->assertSame([], $this->relay->listPending($this->adminId, null, 10, 'inst-site-ai'), "{$case}: nothing waits for the computer");
            // A later pass does not send it.
            $this->worker()->tick();
            $this->assertSame('cancelled', $this->job($id)['status'], $case);
        }
    }

    /**
     * A job claimed for sending a moment ago is another worker's to finish (a cron run beside a
     * `--watch` worker): left alone. One claimed longer ago than a send takes was a dead worker's:
     * failed and given back. One a dead worker's app cancelled while it was being sent is given back.
     */
    public function testOnlyAJobADeadWorkerLeftIsFailedAndOneCancelledMeanwhileIsGivenBack(): void
    {
        $this->boot();
        $app = $this->app();
        $live = $this->queue($app['id'], 'picture');
        $dead = $this->queue($app['id'], 'picture');
        $cancelled = $this->queue($app['id'], 'picture');
        $claimed = static fn(string $id, int $secondsAgo) => self::$pdo->prepare("UPDATE app_ai_jobs SET status = 'sending', next_attempt_at = ? WHERE id = ?")
            ->execute([AppAiService::stamp(microtime(true) - $secondsAgo), $id]);
        $claimed($live, 5);
        $claimed($dead, AppAiWorker::SENDING_STALE + 30);
        self::$pdo->prepare("UPDATE app_ai_jobs SET status = 'cancelled', code = ?, finished_at = ?, next_attempt_at = NULL WHERE id = ?")
            ->execute([AppAiService::CANCELLED_SENT, AppAiService::stamp(microtime(true) - AppAiWorker::SENDING_STALE - 30), $cancelled]);
        $this->assertSame(3, $this->used($app['id']));
        $this->worker()->tick();
        $this->assertSame('sending', $this->job($live)['status'], 'another worker is sending it');
        $this->assertSame(['failed', 'engine_failed', 1], [$this->job($dead)['status'], $this->job($dead)['code'], (int) $this->job($dead)['refunded']]);
        $this->assertSame(['cancelled', 'cancelled', 1], [$this->job($cancelled)['status'], $this->job($cancelled)['code'], (int) $this->job($cancelled)['refunded']]);
        $this->assertSame(1, $this->used($app['id']), 'the live one\'s use stands; the other two are given back');
    }

    /** An edit's picture far larger than its file is refused as it is sent, and the worker goes on. */
    public function testAnEditWhosePictureIsTooLargeToOpenIsRefusedAndTheWorkerGoesOn(): void
    {
        $this->boot();
        $app = $this->app();
        $chunk = static fn(string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $zlib = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => 9]);
        $idat = '';
        for ($y = 0; $y < 6000; $y++) $idat .= deflate_add($zlib, "\0" . str_repeat("\x10\x20\x30", 6000), ZLIB_NO_FLUSH);
        $idat .= deflate_add($zlib, '', ZLIB_FINISH);
        $huge = 'data:image/png;base64,' . base64_encode("\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 6000, 6000, 8, 2, 0, 0, 0)) . $chunk('IDAT', $idat) . $chunk('IEND', ''));
        $edit = $this->queue($app['id'], 'edit', ['reference' => $huge]);
        $after = $this->queue($app['id'], 'chat');
        $tick = $this->worker()->tick();
        $this->assertSame(['failed', 'too_large'], [$this->job($edit)['status'], $this->job($edit)['code']]);
        $this->assertSame(1, $tick['sent']);
        $this->assertSame('running', $this->job($after)['status'], 'the next job is sent in the same pass');
    }

    /**
     * Each pass looks at each app's oldest few jobs, not the site's oldest: jobs waiting on one
     * owner's computer that is off cannot fill the window. Before, a pass read the site's 500 oldest,
     * and every other app's jobs waited behind them.
     */
    public function testAnotherAppsJobIsSentHoweverManyWaitOnAComputerThatIsOff(): void
    {
        $this->boot();
        $owner = 'u-' . bin2hex(random_bytes(12));
        self::$pdo->prepare("INSERT INTO users (id, email, password_hash, name) VALUES (?, ?, 'x', 'Owner')")->execute([$owner, $owner . '@test.local']);
        $this->owners[] = $owner;
        $connection = bin2hex(random_bytes(16));
        self::$pdo->prepare("INSERT INTO desktop_connections (id, owner_user_id, device_name, desktop_instance_id, last_seen_at, ai_polled_at, e2e_public_key) VALUES (?, ?, 'Home PC', 'inst-off', NOW() - INTERVAL 1 HOUR, NOW() - INTERVAL 1 HOUR, ?)")
            ->execute([$connection, $owner, self::$vectors['desktop']['publicKey']]);
        $stuck = $this->app($owner);
        self::$pdo->prepare("UPDATE app_ai_settings SET mode = 'own', own_connection_id = ?, own_instance_id = 'inst-off', own_public_key = ?, own_provider_id = 'oaiy-engine', own_device_name = 'Home PC' WHERE app_id = ?")
            ->execute([$connection, self::$vectors['desktop']['publicKey'], $stuck['id']]);
        $prompt = json_encode([['role' => 'user', 'content' => 'Say hello.']]);
        for ($batch = 0; $batch < 6; $batch++) {
            $rows = [];
            $values = [];
            for ($i = 0; $i < 100; $i++) {
                $rows[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
                array_push($values, bin2hex(random_bytes(16)), $stuck['id'], bin2hex(random_bytes(16)), 'old-' . $batch . '-' . $i, 'visitor', bin2hex(random_bytes(16)), self::IP_KEY,
                    'chat', 'queued', 'own-oaiy', $connection, $prompt, AppAiService::stamp(time() - 1200 + $batch * 100 + $i));
            }
            self::$pdo->prepare('INSERT INTO app_ai_jobs (id, app_id, event_id, app_job_id, requester_kind, requester_id, ip_key, kind, status, source, target, prompt, created_at) VALUES ' . implode(', ', $rows))->execute($values);
        }
        $healthy = $this->app();
        $id = $this->queue($healthy['id'], 'chat');
        $this->worker()->tick();
        $this->assertSame('running', $this->job($id)['status'], 'sent though 600 jobs waited before it');
        $asked = self::$pdo->prepare("SELECT COUNT(*) FROM app_ai_jobs WHERE app_id = ? AND status = 'queued' AND next_attempt_at > UTC_TIMESTAMP(3)");
        $asked->execute([$stuck['id']]);
        $this->assertSame(1, (int) $asked->fetchColumn(), 'the computer that is off was asked about one of its jobs, which waits a moment before it is asked again');
    }

    /** A computer that is off is asked about a job again in a moment, not on every pass. */
    public function testAJobForAComputerThatIsOffWaitsAMomentBeforeItIsTriedAgain(): void
    {
        $this->boot();
        $app = $this->app();
        self::$pdo->prepare('UPDATE desktop_connections SET last_seen_at = NOW() - INTERVAL 10 MINUTE, ai_polled_at = NOW() - INTERVAL 10 MINUTE WHERE owner_user_id = ?')->execute([$this->adminId]);
        $id = $this->queue($app['id'], 'picture');
        $this->assertSame(0, $this->worker()->tick()['sent']);
        $job = $this->job($id);
        $this->assertSame('queued', $job['status']);
        $this->assertGreaterThan(gmdate('Y-m-d H:i:s', time() + AppAiWorker::OFFLINE_RETRY - 3), (string) $job['next_attempt_at']);
    }

    /** A job no computer took in time, twice, fails without counting against its app's AI: a busy computer is not a failing AI. */
    public function testAJobNoComputerTookDoesNotRestItsAppsAi(): void
    {
        $this->boot();
        $app = $this->app();
        $id = $this->queue($app['id'], 'picture');
        $worker = $this->worker();
        for ($send = 0; $send < AppAiWorker::MAX_ATTEMPTS; $send++) {
            $worker->tick();
            self::$pdo->prepare("UPDATE desktop_ai_requests SET expires_at = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE owner_user_id = ? AND status = 'pending'")->execute([$this->adminId]);
            $this->relay->expireStale($this->adminId);
            $worker->tick();
        }
        $job = $this->job($id);
        $this->assertSame(['failed', 'timeout', 1], [$job['status'], $job['code'], (int) $job['refunded']]);
        $this->assertSame(0, $this->failuresInRow($app['id']));
    }

    private function failuresInRow(string $appId): int
    {
        $statement = self::$pdo->prepare('SELECT failures_in_row FROM app_ai_settings WHERE app_id = ?');
        $statement->execute([$appId]);
        return (int) $statement->fetchColumn();
    }

    private function engines(): RuntimeEngineService
    {
        $engines = $this->createMock(RuntimeEngineService::class);
        $engines->method('effective')->willReturn(['id' => 'zipp-web-python', 'requested' => 'zipp-web-python', 'stored' => null, 'revision' => '0123456789abcdef']);
        return $engines;
    }

    private static function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            @unlink($path);
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() && !$entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($path);
    }

    /** What the test app declares, as AppFormlogicManifest::ai() reads it. */
    private const DECLARED = ['uses' => ['pictures', 'picture-edits', 'chat'], 'kinds' => ['picture', 'edit', 'chat'], 'purpose' => 'Draws logos.', 'table' => 'ai_jobs', 'deliver' => '/api/site/ai/deliver', 'parts' => null];
}
