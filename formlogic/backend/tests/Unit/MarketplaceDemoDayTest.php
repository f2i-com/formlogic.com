<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Services\MarketplaceDemoPlan;
use FormLogic\Services\MarketplaceSandboxService;
use FormLogic\Services\NativeAppService;
use PHPUnit\Framework\TestCase;

/**
 * An app's sample is about today: what is due, booked or out on the road now. A preview's copy is
 * made from a template filled once, whose today was soon last week, and which an Australian
 * morning's visitor saw as yesterday from its first day on.
 */
final class MarketplaceDemoDayTest extends TestCase
{
    private const APP = 'mkt_sbp_example';
    private const CATALOG = ['slug' => 'example', 'name' => 'Example', 'demo_enabled' => 1, 'demo_app_id' => self::APP, '_bundledSoftnPack' => true, '_archivePath' => null];

    private string $root;
    /** @var list<string> the time zone of each setup */
    private array $setUpIn = [];
    /** @var list<array{string, string, ?string}> path, method and day of each call to the app's server */
    private array $calls = [];
    private int $sampleStatus = 200;
    /** The app's own server code, and the time zones its setup takes: null is every one. */
    private string $server = '<?php echo "{}";';
    private ?array $zones = null;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/fl-demo-day-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        file_put_contents($this->template(), 'ready');
        file_put_contents($this->template() . '-day', gmdate('Y-m-d'));
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        rmdir($this->root);
    }

    private function template(): string
    {
        return $this->root . '/template-' . hash('sha256', self::APP);
    }

    private static function day(int $away): string
    {
        return gmdate('Y-m-d', time() + $away * 86400);
    }

    private static function write(string $database, string $day): void
    {
        $db = new \PDO('sqlite:' . $database);
        $db->exec('CREATE TABLE IF NOT EXISTS sample (day TEXT)');
        $db->prepare('INSERT INTO sample VALUES (?)')->execute([$day]);
    }

    /** @return list<string> the days the visitor's copy has samples of */
    private function days(string $token): array
    {
        $db = new \PDO('sqlite:' . $this->root . '/' . explode('-', $token)[0] . '/private/data/application.sqlite');
        return $db->query('SELECT day FROM sample ORDER BY rowid')->fetchAll(\PDO::FETCH_COLUMN);
    }

    private function sandbox(): MarketplaceSandboxService
    {
        $native = $this->createMock(NativeAppService::class);
        $native->method('project')->willReturn(['files' => [
            'manifest.json' => '{"name":"Example","main":"index.html","backend":{"runtime":"php","entry":"server/index.php"}}',
            'index.html' => '<!doctype html><html><head></head><body>Example</body></html>',
            'server/index.php' => $this->server,
        ]]);
        $native->method('snapshotDatabase')->willReturnCallback(static function (string $app, string $to): array {
            self::write($to, 'template');
            return [];
        });
        $native->method('sandboxContainerRequest')->willReturnCallback(function (string $app, string $folder, array $request): array {
            $day = array_column($request['headers'], 1, 0)['x-local-day'] ?? null;
            $this->calls[] = [$request['path'], $request['method'], $day];
            if ($request['path'] === '/api/setup') {
                $this->setUpIn[] = $zone = json_decode(base64_decode($request['bodyBase64']), true)['timezone'];
                if ($this->zones !== null && !in_array($zone, $this->zones, true)) return ['status' => 422, 'headers' => [], 'bodyBase64' => ''];
            }
            if ($request['path'] === '/api/sample/load') {
                if ($this->sampleStatus === 200) self::write($folder . '/application.sqlite', (string) $day);
                return ['status' => $this->sampleStatus, 'headers' => [], 'bodyBase64' => base64_encode('{"ok":true}')];
            }
            return ['status' => 200, 'headers' => [], 'bodyBase64' => base64_encode('{"ok":true}')];
        });
        return new MarketplaceSandboxService($native, $this->root, 'demo-day-test-secret');
    }

    private function open(MarketplaceSandboxService $sandbox, string $token, ?string $day, ?string $zone = null): void
    {
        self::assertSame(200, $sandbox->renderFrame(self::CATALOG, $token, '', 'https://forms.example.test', $day, $zone)['status']);
    }

    private static function dayIn(string $zone): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone($zone)))->format('Y-m-d');
    }

    public function testAVisitorSeesTheSampleOfTheirOwnDay(): void
    {
        $sandbox = $this->sandbox();
        $token = $sandbox->createSession(self::CATALOG)['token'];
        self::assertSame(['template'], $this->days($token));
        $this->open($sandbox, $token, self::day(1));
        self::assertSame([self::day(1)], $this->days($token));
        self::assertSame([
            ['/api/setup', 'POST', self::day(1)], ['/api/sample/load', 'POST', self::day(1)], ['/api/team', 'GET', self::day(1)],
        ], $this->calls);

        // The next visitor of that day takes a copy of it, and nothing is made again.
        $next = $sandbox->createSession(self::CATALOG)['token'];
        $this->open($sandbox, $next, self::day(1));
        self::assertSame([self::day(1)], $this->days($next));
        self::assertCount(3, $this->calls);
        self::assertSame([], glob($this->root . '/*.new') ?: []);
        self::assertCount(2, glob($this->root . '/sbx*') ?: []);
    }

    public function testWhatTheVisitorChangedStaysWhenTheFrameLoadsAgain(): void
    {
        $sandbox = $this->sandbox();
        $token = $sandbox->createSession(self::CATALOG)['token'];
        $this->open($sandbox, $token, self::day(1));
        self::write($this->root . '/' . explode('-', $token)[0] . '/private/data/application.sqlite', 'mine');
        $this->open($sandbox, $token, self::day(1));
        self::assertSame([self::day(1), 'mine'], $this->days($token));

        // A reset is a fresh copy, of the same day.
        $sandbox->resetSession(self::CATALOG, $token);
        $this->open($sandbox, $token, self::day(1));
        self::assertSame([self::day(1)], $this->days($token));
    }

    public function testTheTemplatesOwnDayNeedsNoOther(): void
    {
        $sandbox = $this->sandbox();
        foreach ([self::day(0), null, 'tomorrow', '1999-01-01'] as $said) {
            $token = $sandbox->createSession(self::CATALOG)['token'];
            $this->open($sandbox, $token, $said);
            self::assertSame(['template'], $this->days($token));
        }
        self::assertSame([], $this->calls);
    }

    public function testATemplateOfAnEarlierDayIsBroughtToToday(): void
    {
        file_put_contents($this->template() . '-day', self::day(-9));
        $sandbox = $this->sandbox();
        $token = $sandbox->createSession(self::CATALOG)['token'];
        $this->open($sandbox, $token, null);
        self::assertSame([self::day(0)], $this->days($token));

        // So is one made before the day was noted.
        unlink($this->template() . '-day');
        $token = $sandbox->createSession(self::CATALOG)['token'];
        $this->open($sandbox, $token, self::day(0));
        self::assertSame([self::day(0)], $this->days($token));
        self::assertCount(3, $this->calls);
    }

    public function testAPreviewWithoutASampleOfTheDayKeepsTheTemplates(): void
    {
        $this->sampleStatus = 500;
        $sandbox = $this->sandbox();
        $token = $sandbox->createSession(self::CATALOG)['token'];
        $this->open($sandbox, $token, self::day(1));
        self::assertSame(['template'], $this->days($token));
        $calls = count($this->calls);
        $this->open($sandbox, $token, self::day(1));
        self::assertCount($calls, $this->calls);

        // A template that never got its sample is left as it is.
        file_put_contents($this->template(), 'partial');
        $token = $sandbox->createSession(self::CATALOG)['token'];
        $this->open($sandbox, $token, self::day(1));
        self::assertCount($calls, $this->calls);
    }

    public function testAnAppThatKeepsATimeZoneIsSetUpInTheVisitors(): void
    {
        $this->server = '<?php $zone = $settings["timezone"];';
        $sandbox = $this->sandbox();
        foreach (['Pacific/Kiritimati' => 'Pacific/Kiritimati', 'Asia/Calcutta' => 'Asia/Kolkata', 'Pacific/Pago_Pago' => 'Pacific/Pago_Pago'] as $said => $zone) {
            $token = $sandbox->createSession(self::CATALOG)['token'];
            // By today's name: PHP on Linux may not know the old one (Ubuntu keeps those in tzdata-legacy).
            $this->open($sandbox, $token, self::dayIn($zone), $said);
            self::assertSame([self::dayIn($zone)], $this->days($token));
            self::assertSame($zone, end($this->setUpIn));
        }
        // The next one there takes the same; one whose zone is no zone keeps the template's.
        foreach (['Pacific/Kiritimati', '../etc', ''] as $said) {
            $token = $sandbox->createSession(self::CATALOG)['token'];
            $this->open($sandbox, $token, self::day(1), $said);
            self::assertSame([$said === 'Pacific/Kiritimati' ? self::dayIn($said) : 'template'], $this->days($token));
        }
        self::assertCount(3, $this->setUpIn);
    }

    public function testAnAppThatTakesOnlyItsOwnZonesStillHasItsSample(): void
    {
        $this->server = '<?php $zone = $settings["timezone"];';
        $this->zones = ['UTC', 'Australia/Sydney'];
        $sandbox = $this->sandbox();
        $token = $sandbox->createSession(self::CATALOG)['token'];
        $this->open($sandbox, $token, self::dayIn('Asia/Tokyo'), 'Asia/Tokyo');
        self::assertSame(['Asia/Tokyo', 'UTC'], $this->setUpIn);
        self::assertSame([self::dayIn('Asia/Tokyo')], $this->days($token));
    }

    public function testAnAppWithoutATimeZoneIsTheSameInEveryOne(): void
    {
        $sandbox = $this->sandbox();
        foreach (['Asia/Tokyo', 'Australia/Sydney'] as $zone) {
            $token = $sandbox->createSession(self::CATALOG)['token'];
            $this->open($sandbox, $token, self::day(1), $zone);
            self::assertSame([self::day(1)], $this->days($token));
        }
        self::assertSame(['UTC'], $this->setUpIn);
    }

    public function testAZoneThisSiteOrThePackNamesStays(): void
    {
        $named = MarketplaceDemoPlan::resolve('example', ['defaults' => ['timezone' => 'Australia/Perth']]);
        self::assertSame('Australia/Perth', $named->forZone('Asia/Tokyo')->defaults['timezone']);
        $open = MarketplaceDemoPlan::resolve('example', [], ['currency' => 'AUD']);
        $there = $open->forZone('Asia/Tokyo');
        self::assertSame(['Asia/Tokyo', 'AUD'], [$there->setup('Example')['timezone'], $there->setup('Example')['currency']]);
        self::assertSame('UTC', $open->defaults['timezone']);
    }

    public function testADaysSamplesGoOnceItIsOver(): void
    {
        $old = $this->template() . '-' . self::day(-4) . '-' . self::day(-4) . '.sqlite';
        file_put_contents($old, 'x');
        touch($old, time() - 3 * 86400);
        $sandbox = $this->sandbox();
        $token = $sandbox->createSession(self::CATALOG)['token'];
        $this->open($sandbox, $token, self::day(1));
        $sandbox->createSession(self::CATALOG);
        self::assertFileDoesNotExist($old);
        self::assertCount(1, glob($this->root . '/template-*.sqlite') ?: []);
    }

    public function testTheAppsOwnRequestsSayTheDay(): void
    {
        $sandbox = $this->sandbox();
        $token = $sandbox->createSession(self::CATALOG)['token'];
        $page = $sandbox->renderFrame(self::CATALOG, $token, '', 'https://forms.example.test', self::day(1))['body'];
        self::assertStringContainsString('"x-local-day"', $page);
        $this->calls = [];
        $sandbox->handleBackendRequest(self::CATALOG, $token, ['method' => 'GET', 'path' => '/api/items', 'headers' => ['x-local-day' => self::day(1)]]);
        self::assertSame([['/api/items', 'GET', self::day(1)]], $this->calls);
    }
}
