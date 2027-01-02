<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Controllers\PackCatalogController;
use FormLogic\Middleware\SecurityHeadersMiddleware;
use FormLogic\Services\MarketplaceSandboxService;
use FormLogic\Services\NativeAppService;
use FormLogic\Services\PackCatalogService;
use FormLogic\Services\PackFileService;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as SlimResponse;

final class MarketplaceSandboxAndPluginsTest extends TestCase
{
    private string $tmpRoot;
    private NativeAppService $native;
    private MarketplaceSandboxService $sandbox;

    protected function setUp(): void
    {
        $this->tmpRoot = sys_get_temp_dir() . '/fl-mkt-test-' . bin2hex(random_bytes(8));
        mkdir($this->tmpRoot . '/native', 0700, true);
        mkdir($this->tmpRoot . '/sandboxes', 0700, true);
        $this->native = new NativeAppService($this->tmpRoot . '/native');
        $this->sandbox = new MarketplaceSandboxService($this->native, $this->tmpRoot . '/sandboxes', 'test-secret-key-for-unit-tests');
    }

    /** Two previews opened at once both clear the sessions that have ended; neither may fail for it. */
    public function testSessionsThatEndedAreClearedByTwoVisitorsAtOnce(): void
    {
        $root = $this->tmpRoot . '/sandboxes';
        for ($i = 0; $i < 150; $i++) {
            $dir = $root . '/sbx' . str_pad((string) $i, 24, '0', STR_PAD_LEFT);
            mkdir($dir . '/private/data', 0700, true);
            file_put_contents($dir . '/meta.json', '{"expiresAt":1}');
            file_put_contents($dir . '/private/data/application.sqlite', 'x');
        }
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $go = $this->tmpRoot . '/go';
        $code = 'require ' . $autoload . ';'
            . '$s = new FormLogic\Services\MarketplaceSandboxService(new FormLogic\Services\NativeAppService('
            . var_export($this->tmpRoot . '/native', true) . '), ' . var_export($root, true) . ', "test-secret-key-for-unit-tests");'
            . 'echo "ready\n"; $until = microtime(true) + 60;'
            . 'while (!is_file(' . var_export($go, true) . ')) { clearstatcache(); if (microtime(true) > $until) exit(2); }'
            . '$s->sweepExpired(); echo "swept";';
        $script = $this->tmpRoot . '/sweep.php';
        file_put_contents($script, '<?php ' . $code);
        $running = [];
        for ($i = 0; $i < 3; $i++) {
            $process = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', $script], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
            self::assertIsResource($process);
            $running[] = [$process, $pipes[1]];
        }
        foreach ($running as [, $out]) self::assertSame("ready\n", fgets($out));
        touch($go);
        foreach ($running as [$process, $out]) {
            $said = stream_get_contents($out);
            fclose($out);
            proc_close($process);
            self::assertSame('swept', $said);
        }
        // What one of them could not remove while another had it open goes with the next.
        $this->sandbox->sweepExpired();
        self::assertSame([], glob($root . '/sbx*'));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tmpRoot)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->tmpRoot, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $entry) {
                if ($entry->isLink() || !$entry->isDir()) {
                    @unlink($entry->getPathname());
                } else {
                    @rmdir($entry->getPathname());
                }
            }
            @rmdir($this->tmpRoot);
        }
    }

    public function testExtractProjectFromSoftnArchiveStripsWrapperFolderAndValidates(): void
    {
        $zipPath = $this->tmpRoot . '/sample.softn';
        $starter = NativeAppService::starterProject('Archive Notes', 'arch-1', 'classic');
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($zipPath, \ZipArchive::CREATE) === true);
        foreach ($starter['files'] as $rel => $content) {
            $zip->addFromString('archive-notes/' . $rel, $content);
        }
        $zip->close();

        $extracted = NativeAppService::extractProjectFromArchive($zipPath);
        self::assertArrayHasKey('manifest.json', $extracted['files']);
        self::assertArrayHasKey('ui/main.ui', $extracted['files']);
        self::assertArrayHasKey('server/main.logic', $extracted['files']);
    }

    public function testClassicSoftnDomSsrHidesAllSourceAndIsolatesVisitorBackends(): void
    {
        if (!$this->native->available()) {
            self::markTestSkipped('Native SoftN runtime not prepared in this environment.');
        }

        $starter = NativeAppService::starterProject('Private Notes Pro', 'cat-classic-1', 'classic');
        $installed = $this->sandbox->installPrivateBundle('cat-classic-1', $starter);
        self::assertSame('dom_ssr', $installed['meta']['renderMode']);
        self::assertTrue($installed['meta']['hasBackend']);
        self::assertSame('logic', $installed['meta']['backendRuntime']);

        $catalog = [
            'id' => 'cat-classic-1',
            'slug' => 'private-notes-pro',
            'source_visibility' => 'private',
            'demo_enabled' => 1,
            'demo_app_id' => $installed['demoAppId'],
        ];

        $sessionA = $this->sandbox->createSession($catalog);
        $sessionB = $this->sandbox->createSession($catalog);
        self::assertSame('dom_ssr', $sessionA['renderMode']);
        self::assertTrue($sessionA['sourceProtected']);
        self::assertNotSame($sessionA['token'], $sessionB['token']);

        // Render initial DOM for visitor A — ZERO source code may leak
        $frame = $this->sandbox->renderFrame($catalog, $sessionA['token'], '', 'http://localhost:5173');
        self::assertSame(200, $frame['status']);
        self::assertSame(1, $sessionA['frameSignal']);
        self::assertStringContainsString('fl-demo:ready', $frame['body']);
        self::assertStringContainsString('Private Notes Pro', $frame['body']);
        self::assertStringContainsString('Save example item', $frame['body']);
        self::assertStringContainsString('Ready to save your first item', $frame['body']);
        self::assertStringContainsString('data-fl-click="a0"', $frame['body']);

        // Strict zero-source-leak assertions
        foreach (['<App>', '<Stack', '<logic>', 'saveItem', 'createItem', 'softn.net.fetch', 'softn.sql.execute', 'CREATE TABLE items', 'server/main.logic'] as $secret) {
            self::assertStringNotContainsString($secret, $frame['body'], "Rendered DOM leaked private source token: {$secret}");
        }

        // Direct requests for raw project files inside the demo frame must 404
        foreach (['manifest.json', 'ui/main.ui', 'server/main.logic', 'server/migrations/001.sql'] as $blocked) {
            $denied = $this->sandbox->renderFrame($catalog, $sessionA['token'], $blocked, 'http://localhost:5173');
            self::assertSame(404, $denied['status'], "Private file {$blocked} must not be served by demo frame");
        }

        // Visitor A clicks the server-registered opaque action a0 -> invokes isolated backend SQLite DB!
        $ev = $this->sandbox->handleUiEvent($catalog, $sessionA['token'], [
            'type' => 'click',
            'actionId' => 'a0',
            'inputs' => [],
        ]);
        self::assertSame(1, $ev['backendCalls']);
        self::assertStringContainsString('Item saved in your app database', $ev['html']);
        self::assertStringNotContainsString('saveItem', $ev['html']);

        // Visitor A sees the saved row via backend; Visitor B's isolated DB is still empty!
        $listA = $this->sandbox->handleBackendRequest($catalog, $sessionA['token'], ['method' => 'GET', 'path' => '/api/items']);
        self::assertSame(200, $listA['status']);
        self::assertCount(1, $listA['body']['items']);
        self::assertSame('My first item', $listA['body']['items'][0]['title']);

        $listB = $this->sandbox->handleBackendRequest($catalog, $sessionB['token'], ['method' => 'GET', 'path' => '/api/items']);
        self::assertSame(200, $listB['status']);
        self::assertCount(0, $listB['body']['items']);

        // Resetting Visitor A wipes ephemeral SQLite rows and UI state cleanly
        $reset = $this->sandbox->resetSession($catalog, $sessionA['token']);
        self::assertTrue($reset['reset']);
        $listAfterReset = $this->sandbox->handleBackendRequest($catalog, $sessionA['token'], ['method' => 'GET', 'path' => '/api/items']);
        self::assertSame(200, $listAfterReset['status']);
        self::assertCount(0, $listAfterReset['body']['items']);
    }

    public function testWebAppSandboxWithholdsBackendFilesStripsSourceMapsAndRunsBackend(): void
    {
        if (!$this->native->available()) {
            self::markTestSkipped('Native SoftN runtime not prepared in this environment.');
        }

        $starter = NativeAppService::starterProject('Web Inventory', 'cat-web-1', 'javascript');
        $starter['files']['app.js'] .= "\n//# sourceMappingURL=app.js.map\n";
        $installed = $this->sandbox->installPrivateBundle('cat-web-1', $starter);
        self::assertSame('sandbox_web', $installed['meta']['renderMode']);

        $catalog = [
            'id' => 'cat-web-1',
            'slug' => 'web-inventory',
            'source_visibility' => 'private',
            'demo_enabled' => 1,
            'demo_app_id' => $installed['demoAppId'],
        ];

        $session = $this->sandbox->createSession($catalog);
        $html = $this->sandbox->renderFrame($catalog, $session['token'], '', 'http://localhost:5173');
        self::assertSame(200, $html['status']);
        self::assertSame(1, $session['frameSignal']);
        self::assertStringContainsString('fl-demo:failed', $html['body']);
        self::assertStringContainsString('<meta name="formlogic-preview" content="sandbox">', $html['body']);
        // The preview is opened with ?day=…&zone=…. Only a base address with the same query keeps href="#/…" on the page.
        self::assertMatchesRegularExpression('~<base href="[^"]+/">.*document\.querySelector\("base"\)\.href\+=location\.search;~s', $html['body']);
        self::assertStringContainsString('"softn:api"', $html['body']);
        self::assertStringContainsString('["if-match","idempotency-key","x-local-day"]', $html['body']);
        self::assertStringContainsString('query:api.query,headers:headers,body:body', $html['body']);
        self::assertStringContainsString('__fl_softn_api.mjs', $html['body']);
        // FormLogic's own refusals reach the app as a sentence, on both ways an app asks.
        self::assertStringContainsString('Object.assign({},d,{error:d.message})', $html['body']);
        self::assertSame(2, substr_count($html['body'], '.then(said)'));

        // Virtual softn:api bridge module works
        $shim = $this->sandbox->renderFrame($catalog, $session['token'], '__fl_softn_api.mjs', 'http://localhost:5173');
        self::assertSame(200, $shim['status']);
        self::assertStringContainsString('/api/packs/catalog/web-inventory/demo/request', $shim['body']);
        self::assertStringContainsString('Object.fromEntries(new Headers(options.headers))', $shim['body']);

        // sourceMappingURL is stripped from served JS
        $js = $this->sandbox->renderFrame($catalog, $session['token'], 'app.js', 'http://localhost:5173');
        self::assertSame(200, $js['status']);
        self::assertStringNotContainsString('sourceMappingURL', $js['body']);

        // Backend & manifest files are strictly blocked
        foreach (['manifest.json', 'server/main.logic', 'server/migrations/001.sql', 'app.js.map'] as $blocked) {
            $res = $this->sandbox->renderFrame($catalog, $session['token'], $blocked, 'http://localhost:5173');
            self::assertSame(404, $res['status'], "{$blocked} must never be served");
        }

        // Live backend write + read works against isolated ephemeral SQLite
        $create = $this->sandbox->handleBackendRequest($catalog, $session['token'], [
            'method' => 'POST',
            'path' => '/api/items',
            'body' => ['title' => 'Sandbox widget'],
        ]);
        self::assertSame(201, $create['status']);
        $list = $this->sandbox->handleBackendRequest($catalog, $session['token'], [
            'method' => 'GET',
            'path' => '/api/items',
        ]);
        self::assertSame(200, $list['status']);
        self::assertCount(1, $list['body']['items']);
        self::assertSame('Sandbox widget', $list['body']['items'][0]['title']);
    }

    public function testAnAppShippedAsTypeScriptIsServedWithWhatRunsIt(): void
    {
        $files = [
            'manifest.json' => json_encode(['id' => 'source.demo', 'name' => 'Source', 'version' => '1.0.0', 'kind' => 'web', 'main' => 'index.html']),
            'index.html' => '<!doctype html><html><head><title>Source</title></head><body><div id="root"></div>'
                . "\n" . '<script type="module" src="./app/main.tsx"></script></body></html>',
            'app/main.tsx' => "import { label } from './label';\nconst end = '</script><b>\u{2713}</b>';\nexport default <p>{label}{end}</p>;",
            'app/label.ts' => 'export const label: string = "On the page";',
            'app/look.css' => 'p { color: red }',
        ];
        if ($this->native->available()) {
            // With a server of its own, as nearly every such app has.
            $files += ['server/list.json' => '{"SECRET_BACKEND":1}'] + NativeAppService::starterProject('Source', 'cat-source-1', 'javascript')['files'];
            $files['manifest.json'] = NativeAppService::starterProject('Source', 'cat-source-1', 'javascript')['files']['manifest.json'];
            unset($files['app.js']);
        }
        $installed = $this->sandbox->installPrivateBundle('cat-source-1', ['home' => true, 'version' => 0, 'access' => 'members', 'files' => $files, 'assets' => []]);
        $catalog = ['id' => 'cat-source-1', 'slug' => 'source', 'demo_enabled' => 1, 'demo_app_id' => $installed['demoAppId']];
        $token = $this->sandbox->createSession($catalog)['token'];
        $get = fn(array $listing, string $path): array => $this->sandbox->renderFrame($listing, $token, $path, 'https://forms.example.test');

        $page = $get($catalog, '');
        self::assertSame(200, $page['status']);
        self::assertStringNotContainsString('src="./app/main.tsx"', $page['body']);
        self::assertStringContainsString('</script><script defer src="__fl_source_app.js"></script></body>', $page['body']);
        self::assertSame(1, preg_match('~<script type="application/json" id="fl-source-app">([^<]*)</script>~', $page['body'], $m), 'the source must not be able to close its own element');
        $app = json_decode($m[1], true, 8, JSON_THROW_ON_ERROR);
        self::assertSame(['app/main.tsx'], $app['entries']);
        self::assertSame(['app/label.ts' => $files['app/label.ts'], 'app/main.tsx' => $files['app/main.tsx']], [...['app/label.ts' => null, 'app/main.tsx' => null], ...$app['files']]);
        self::assertCount(2, $app['files'], 'only what the page itself runs is sent');
        self::assertStringNotContainsString('SECRET_BACKEND', $page['body']);
        self::assertStringNotContainsString('server/', $m[1]);
        self::assertSame($page['body'], $get($catalog, 'jobs/7')['body'], 'a screen of the app opened by its address is the same page');

        $script = $get($catalog, '__fl_source_app.js');
        // Written by the site's build, which a checkout that only runs these tests has not had.
        $built = is_file(dirname(__DIR__, 2) . '/resources/source-app-preview.js');
        self::assertSame($built ? 200 : 404, $script['status']);
        self::assertSame($built ? 'text/javascript; charset=utf-8' : 'text/plain; charset=utf-8', $script['contentType']);

        // Its owner said nobody is to be given the source.
        $private = $get($catalog + ['source_visibility' => 'private'], '');
        self::assertStringNotContainsString('fl-source-app', $private['body']);
        self::assertStringNotContainsString('On the page', $private['body']);
    }

    /** @return array<string, mixed> a listing whose demo is a page with no backend */
    private function pageListing(): array
    {
        $installed = $this->sandbox->installPrivateBundle('cat-page-1', ['home' => true, 'version' => 0, 'access' => 'members', 'files' => [
            'manifest.json' => json_encode(['id' => 'page.demo', 'name' => 'Page', 'version' => '1.0.0', 'kind' => 'web', 'main' => 'site/index.html']),
            'site/index.html' => '<!doctype html><title>Page</title><p>Hello</p>',
        ], 'assets' => []]);
        return ['id' => 'cat-page-1', 'slug' => 'page', 'demo_enabled' => 1, 'demo_app_id' => $installed['demoAppId']];
    }

    /** @return list<string> the sessions there are */
    private function sessions(): array
    {
        return array_map('basename', glob($this->tmpRoot . '/sandboxes/sbx*', GLOB_ONLYDIR) ?: []);
    }

    public function testOneAddressCannotHoldEveryDemoTheSiteHas(): void
    {
        $listing = $this->pageListing();
        $first = $this->sandbox->createSession($listing, '203.0.113.5')['token'];
        $second = $this->sandbox->createSession($listing, '203.0.113.5')['token'];
        $other = $this->sandbox->createSession($listing, '203.0.113.9')['token'];
        // The first is still being used; the second was opened and left.
        $dir = fn (string $token): string => $this->tmpRoot . '/sandboxes/' . strtok($token, '-');
        file_put_contents($dir($first) . '/ui-state.json', '{}');
        touch($dir($first) . '/ui-state.json', time() + 5);
        for ($n = 0; $n < 40; $n++) {
            $this->sandbox->createSession($listing, '203.0.113.5');
            touch($dir($first) . '/ui-state.json', time() + 5);
        }

        self::assertCount(21, $this->sessions());
        self::assertDirectoryExists($dir($first));
        self::assertDirectoryDoesNotExist($dir($second));
        self::assertDirectoryExists($dir($other), 'somebody else\'s is not touched');
        self::assertStringNotContainsString('203.0.113.5', (string) file_get_contents($dir($first) . '/meta.json'));
    }

    public function testEveryEndedDemoIsRemovedAtOnce(): void
    {
        $listing = $this->pageListing();
        // As many as the site holds, all ended, and two whose record can't be read.
        for ($n = 0; $n < 200; $n++) {
            $dir = $this->tmpRoot . '/sandboxes/sbx' . str_pad(dechex($n), 24, '0', STR_PAD_LEFT);
            mkdir($dir . '/private/data', 0700, true);
            file_put_contents($dir . '/meta.json', $n < 2 ? '{' : json_encode(['expiresAt' => time() - 120, 'createdAt' => time() - 1920]));
            if ($n === 0) touch($dir, time() - 7200);
        }

        $session = $this->sandbox->createSession($listing, '203.0.113.5')['token'];

        self::assertEqualsCanonicalizing([strtok($session, '-'), 'sbx' . str_pad('1', 24, '0', STR_PAD_LEFT)], $this->sessions(), 'one still being made is left');
    }

    public function testDemoFramePolicyIsStrictOpaqueSandboxAndPreservedByMiddleware(): void
    {
        $slug = 'demo-app';
        $token = 'sbx0123456789abcdef01234567-1999999999-0123456789abcdef0123456789abcdef';
        $demoApiPrefix = "/api/packs/catalog/{$slug}/demo/";
        $framePrefix = "{$demoApiPrefix}frame/{$token}/";
        $policy = MarketplaceSandboxService::demoFramePolicy('http://localhost:5173', $framePrefix, $demoApiPrefix);

        self::assertStringContainsString('sandbox allow-scripts allow-forms', $policy);
        self::assertStringNotContainsString('allow-same-origin', $policy);
        self::assertStringNotContainsString('allow-downloads', $policy);
        self::assertStringContainsString("connect-src http://localhost:5173{$demoApiPrefix} https://localhost:5173{$demoApiPrefix}", $policy);

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', "http://localhost:5173{$framePrefix}")
            ->withHeader('Host', 'localhost:5173');
        $handler = new class($policy) implements RequestHandlerInterface {
            public function __construct(private string $policy) {}
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new SlimResponse(200))->withHeader('Content-Security-Policy', $this->policy);
            }
        };

        $mw = new SecurityHeadersMiddleware(false);
        $response = $mw->process($request, $handler);
        self::assertSame($policy, $response->getHeaderLine('Content-Security-Policy'));
        self::assertFalse($response->hasHeader('X-Frame-Options'));
        self::assertSame('no-referrer', $response->getHeaderLine('Referrer-Policy'));
    }

    public function testTheDemoPolicyStaysSmallForAnAppWithALongName(): void
    {
        $demoApiPrefix = '/api/packs/catalog/' . str_repeat('long-name-', 8) . '/demo/';
        $framePrefix = "{$demoApiPrefix}frame/sbx0123456789abcdef01234567-1999999999-0123456789abcdef0123456789abcdef/";
        $policy = MarketplaceSandboxService::demoFramePolicy('https://formlogic.example', $framePrefix, $demoApiPrefix);

        // A proxy such as nginx refuses headers over 4 KB in all; the others need about 1 KB.
        self::assertLessThan(2500, strlen($policy));
        // One http source also covers https, for a site served either way.
        self::assertStringNotContainsString('https://formlogic.example', $policy);
        self::assertStringContainsString("script-src http://formlogic.example{$framePrefix} 'unsafe-inline'", $policy);
        self::assertStringContainsString("connect-src http://formlogic.example{$demoApiPrefix};", $policy);
        self::assertStringContainsString("base-uri http://formlogic.example{$framePrefix};", $policy);
    }

    public function testPrivateSourceListingRefusesDownloadToNonPublisher(): void
    {
        $catalogService = $this->createMock(PackCatalogService::class);
        $catalogService->method('getCatalogBySlug')->with('paid-private-app')->willReturn([
            'id' => 'cat-priv-1',
            'slug' => 'paid-private-app',
            'publisher_id' => 'seller-1',
            'visibility' => 'public',
            'source_visibility' => 'private',
        ]);
        $fileService = $this->createMock(PackFileService::class);
        $controller = new PackCatalogController($catalogService, $fileService);

        $req = (new ServerRequestFactory())
            ->createServerRequest('GET', 'http://localhost:5173/api/packs/catalog/paid-private-app/download')
            ->withAttribute('userId', 'buyer-2');
        $res = $controller->download($req, new SlimResponse(), ['slug' => 'paid-private-app']);

        self::assertSame(403, $res->getStatusCode());
        $payload = json_decode((string) $res->getBody(), true);
        self::assertSame('source_private', $payload['code'] ?? null);
    }

    public function testBidirectionalSandboxTableCrudSyncsWithSoftnBackend(): void
    {
        if (!$this->native->available()) {
            self::markTestSkipped('Native SoftN runtime not prepared in this environment.');
        }

        $starter = NativeAppService::starterProject('Sync Inventory', 'cat-sync-1', 'javascript');
        $installed = $this->sandbox->installPrivateBundle('cat-sync-1', $starter);
        $catalog = [
            'id' => 'cat-sync-1',
            'slug' => 'sync-inventory',
            'source_visibility' => 'private',
            'demo_enabled' => 1,
            'demo_app_id' => $installed['demoAppId'],
        ];

        $sessionA = $this->sandbox->createSession($catalog);
        $sessionB = $this->sandbox->createSession($catalog);

        // 1. Write via SoftN backend -> immediately visible in Management tables
        $createdBySoftn = $this->sandbox->handleBackendRequest($catalog, $sessionA['token'], [
            'method' => 'POST',
            'path' => '/api/items',
            'body' => ['title' => 'Created In SoftN'],
        ]);
        self::assertSame(201, $createdBySoftn['status']);

        $tables1 = $this->sandbox->listSandboxTables($catalog, $sessionA['token']);
        $itemsTable1 = null;
        foreach ($tables1['tables'] as $t) {
            if ($t['name'] === 'items') {
                $itemsTable1 = $t;
                break;
            }
        }
        self::assertNotNull($itemsTable1);
        self::assertSame(1, $itemsTable1['rowCount']);
        self::assertSame('Created In SoftN', $itemsTable1['rows'][0]['title']);

        // 2. Create via Management -> immediately visible in SoftN backend
        $createdByMgmt = $this->sandbox->createSandboxRecord($catalog, $sessionA['token'], 'items', [
            'title' => 'Created In Management',
        ]);
        self::assertSame('Created In Management', $createdByMgmt['title']);

        $softnList = $this->sandbox->handleBackendRequest($catalog, $sessionA['token'], [
            'method' => 'GET',
            'path' => '/api/items',
        ]);
        self::assertSame(200, $softnList['status']);
        $titles = array_column($softnList['body']['items'], 'title');
        self::assertContains('Created In SoftN', $titles);
        self::assertContains('Created In Management', $titles);

        // 3. Update & Delete via Management -> immediately reflected in SoftN backend
        $mgmtId = $createdByMgmt['id'];
        $updated = $this->sandbox->updateSandboxRecord($catalog, $sessionA['token'], 'items', $mgmtId, [
            'title' => 'Edited In Management',
        ]);
        self::assertSame('Edited In Management', $updated['title']);

        $softnAfterUpdate = $this->sandbox->handleBackendRequest($catalog, $sessionA['token'], [
            'method' => 'GET',
            'path' => '/api/items',
        ]);
        self::assertContains('Edited In Management', array_column($softnAfterUpdate['body']['items'], 'title'));

        $deleted = $this->sandbox->deleteSandboxRecord($catalog, $sessionA['token'], 'items', $mgmtId);
        self::assertTrue($deleted['deleted']);

        $softnAfterDelete = $this->sandbox->handleBackendRequest($catalog, $sessionA['token'], [
            'method' => 'GET',
            'path' => '/api/items',
        ]);
        self::assertCount(1, $softnAfterDelete['body']['items']);
        self::assertSame('Created In SoftN', $softnAfterDelete['body']['items'][0]['title']);

        // 4. Visitor B remains completely isolated
        $listB = $this->sandbox->handleBackendRequest($catalog, $sessionB['token'], [
            'method' => 'GET',
            'path' => '/api/items',
        ]);
        self::assertCount(0, $listB['body']['items']);
    }

    public function testNativeTableFormBridgeSandboxOverrideSyncsWithSoftnBackend(): void
    {
        if (!$this->native->available()) {
            self::markTestSkipped('Native SoftN runtime not prepared in this environment.');
        }

        $starter = NativeAppService::starterProject('Bridge Sync', 'cat-bridge-1', 'javascript');
        $installed = $this->sandbox->installPrivateBundle('cat-bridge-1', $starter);
        $catalog = [
            'id' => 'cat-bridge-1',
            'slug' => 'bridge-sync',
            'source_visibility' => 'private',
            'demo_enabled' => 1,
            'demo_app_id' => $installed['demoAppId'],
        ];

        $sessionA = $this->sandbox->createSession($catalog);
        $sessionB = $this->sandbox->createSession($catalog);

        $sandboxDirA = $this->sandbox->resolveVerifiedSandboxDir($catalog, $sessionA['token']);
        self::assertNotNull($sandboxDirA);
        self::assertNull($this->sandbox->resolveVerifiedSandboxDir($catalog, 'invalid-token'));

        $bridge = new \FormLogic\Services\NativeTableFormBridge(new \PDO('sqlite::memory:'), $this->native);
        $fakeLinkedAppId = 'demo-softn-app-bridge-1';
        $binding = [
            'formId' => 'form-items-1',
            'ownerId' => 'owner-1',
            'appId' => $fakeLinkedAppId,
            'databaseAppId' => $fakeLinkedAppId,
            'table' => 'items',
            'primaryKey' => ['id'],
            'columns' => ['title' => 'title'],
            'reverseColumns' => ['title' => 'title'],
            'fieldsById' => [
                'title' => ['id' => 'title', 'type' => 'short_text', 'label' => 'Title', 'required' => true],
            ],
            'createdAtColumn' => 'created_at',
            'statusColumn' => null,
        ];

        // 1. Seed via SoftN backend in Visitor A's sandbox
        $this->sandbox->handleBackendRequest($catalog, $sessionA['token'], [
            'method' => 'POST',
            'path' => '/api/items',
            'body' => ['title' => 'Seeded Via SoftN'],
        ]);

        // 2. Route FormLogic's NativeTableFormBridge into Visitor A's sandbox override
        NativeAppService::setSandboxRootOverride($fakeLinkedAppId, $sandboxDirA);
        try {
            $listed = $bridge->listResponses($binding, ['limit' => 25, 'offset' => 0]);
            self::assertCount(1, $listed);
            self::assertSame('Seeded Via SoftN', $listed[0]['answers']['title']);

            // Create via real FormLogic Form App bridge
            $created = $bridge->createResponse($binding, ['answers' => ['title' => 'Created Via Form App']]);
            self::assertSame('Created Via Form App', $created['answers']['title']);
            self::assertSame(2, $bridge->countResponses($binding));

            // Update via real FormLogic Form App bridge
            $updated = $bridge->updateResponse($binding, (string) $created['id'], ['answers' => ['title' => 'Edited Via Form App']]);
            self::assertNotNull($updated);
            self::assertSame('Edited Via Form App', $updated['answers']['title']);

            // Verify SoftN backend immediately sees the Form App's write + edit
            $softnAfterEdit = $this->sandbox->handleBackendRequest($catalog, $sessionA['token'], [
                'method' => 'GET',
                'path' => '/api/items',
            ]);
            $titles = array_column($softnAfterEdit['body']['items'], 'title');
            self::assertContains('Seeded Via SoftN', $titles);
            self::assertContains('Edited Via Form App', $titles);

            // Delete via real FormLogic Form App bridge
            self::assertTrue($bridge->deleteResponse($binding, (string) $created['id']));
            self::assertSame(1, $bridge->countResponses($binding));
        } finally {
            NativeAppService::clearSandboxRootOverrides();
        }

        // Verify SoftN backend reflects the deletion and Visitor B stays isolated
        $softnFinalA = $this->sandbox->handleBackendRequest($catalog, $sessionA['token'], [
            'method' => 'GET',
            'path' => '/api/items',
        ]);
        self::assertCount(1, $softnFinalA['body']['items']);

        $softnFinalB = $this->sandbox->handleBackendRequest($catalog, $sessionB['token'], [
            'method' => 'GET',
            'path' => '/api/items',
        ]);
        self::assertCount(0, $softnFinalB['body']['items']);
    }
}
