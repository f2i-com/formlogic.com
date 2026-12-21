<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Middleware\RateLimitMiddleware;
use FormLogic\Models\User;
use FormLogic\Services\ApiKeyService;
use FormLogic\Services\RateLimiter;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as SlimResponse;

/**
 * Per-account limits (keyByUser) and the shared public demo: every demo visitor is the same
 * account, so the demo's reads are keyed by account AND client IP — one busy visitor must not 429
 * the rest (the demo's native records browser showed "Could not load database tables"). Every
 * other account, and the demo's few allowed writes (minting MCP tokens), stay keyed by account
 * alone, so changing IP still cannot buy a fresh budget.
 */
final class RateLimitMiddlewareTest extends TestCase
{
    /** @var array<string, int> hits per limiter key, as the shared store would count them */
    private array $hits = [];

    private function middleware(int $max, bool $demoPostsRead = false): RateLimitMiddleware
    {
        $limiter = $this->createMock(RateLimiter::class);
        $limiter->method('hit')->willReturnCallback(fn (string $key) => $this->hits[$key] = ($this->hits[$key] ?? 0) + 1);
        $limiter->method('secondsUntilReset')->willReturn(30);
        return new RateLimitMiddleware($limiter, $max, 60, 'native_records', true, true, demoPostsRead: $demoPostsRead);
    }

    private function answer(RateLimitMiddleware $middleware, ?string $email, string $ip, string $method = 'GET'): int
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, 'http://formlogic.local/api/apps/a1/native/records', ['REMOTE_ADDR' => $ip]);
        if ($email !== null) $request = $request->withAttribute('userId', 'account-1')->withAttribute('user', new User(id: 'account-1', email: $email));
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface { return (new SlimResponse())->withStatus(200); }
        };
        return $middleware->process($request, $handler)->getStatusCode();
    }

    private function demoEmail(): string { return $_ENV['DEMO_EMAIL'] ?? 'demo@formlogic.local'; }

    public function testDemoVisitorsFromDifferentAddressesDoNotShareOneBudget(): void
    {
        $limit = $this->middleware(1);
        $this->assertSame(200, $this->answer($limit, $this->demoEmail(), '203.0.113.10'));
        $this->assertSame(200, $this->answer($limit, $this->demoEmail(), '203.0.113.20'), 'a second demo visitor has a budget of their own');
        $this->assertCount(2, $this->hits);
        // Still limited: the same visitor again is refused.
        $this->assertSame(429, $this->answer($limit, $this->demoEmail(), '203.0.113.10'));
    }

    public function testTheDemosAllowedWritesKeepOneSharedBudget(): void
    {
        $limit = $this->middleware(1);
        $this->assertSame(200, $this->answer($limit, $this->demoEmail(), '203.0.113.10', 'POST'));
        $this->assertSame(429, $this->answer($limit, $this->demoEmail(), '2001:db8::2', 'POST'), 'a new address is not a new write budget');
        $this->assertSame(429, $this->answer($limit, $this->demoEmail(), '2001:db8::3', 'DELETE'));
        $this->assertSame(['native_records:u:' . hash('sha256', 'account-1')], array_keys($this->hits));
    }

    /** Reports are POST only because their query rides in the body: every demo visitor runs them. */
    public function testDemoVisitorsDoNotShareOneReportBudget(): void
    {
        $limit = $this->middleware(1, true);
        $this->assertSame(200, $this->answer($limit, $this->demoEmail(), '203.0.113.10', 'POST'));
        $this->assertSame(200, $this->answer($limit, $this->demoEmail(), '203.0.113.20', 'POST'), 'a second demo visitor has a budget of their own');
        $this->assertSame(429, $this->answer($limit, $this->demoEmail(), '203.0.113.10', 'POST'), 'still limited');
    }

    public function testAMembersReportsStayKeyedByAccountAlone(): void
    {
        $limit = $this->middleware(1, true);
        $this->assertSame(200, $this->answer($limit, 'owner@example.com', '203.0.113.10', 'POST'));
        $this->assertSame(429, $this->answer($limit, 'owner@example.com', '203.0.113.20', 'POST'), 'a new address is not a new budget');
    }

    public function testTheReportRoutesCountTheirPostsAsReads(): void
    {
        $index = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        $this->assertMatchesRegularExpression('/\$reportRateLimiter = new RateLimitMiddleware\([^;]*demoPostsRead: true\);/', $index);
    }

    public function testEveryOtherAccountIsStillKeyedByAccountAlone(): void
    {
        $limit = $this->middleware(1);
        $this->assertSame(200, $this->answer($limit, 'owner@example.com', '203.0.113.10'));
        $this->assertSame(429, $this->answer($limit, 'owner@example.com', '203.0.113.20'), 'a new address is not a new budget');
        $this->assertCount(1, $this->hits);
        $this->assertSame(['native_records:u:' . hash('sha256', 'account-1')], array_keys($this->hits));
    }

    /**
     * The records budget: 180 requests a minute for each owner (it was 30). The data manager asks
     * again for every sort, search, filter and page, and reads then saves a record for each cell
     * edited in place.
     */
    public function testTheRecordsBudgetIsOneHundredAndEightyAMinuteForEachOwner(): void
    {
        $index = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        $this->assertStringContainsString("\$nativeRecordLimiter = new RateLimitMiddleware(\$rateLimiter, 180, 60, 'native_records', true, true);", $index);
        $this->assertSame(1, substr_count($index, '->add($nativeRecordLimiter)'), 'the records route alone draws on it');
        $this->assertStringContainsString("\$app->map(['GET', 'POST'], '/api/apps/{id}/native/{operation:records}'", $index);

        $limit = $this->middleware(180);
        for ($request = 1; $request <= 180; $request++) {
            $this->assertSame(200, $this->answer($limit, 'owner@example.com', '203.0.113.10', $request % 3 === 0 ? 'POST' : 'GET'), "request $request");
        }
        $this->assertSame(429, $this->answer($limit, 'owner@example.com', '203.0.113.10'), 'the 181st in the minute');
        $this->assertSame(429, $this->answer($limit, 'owner@example.com', '203.0.113.20', 'POST'), 'reads and writes, from any address, are one budget');
    }

    public function testMarketplaceFrameImportsDoNotSpendPageOrBackendRequests(): void
    {
        $index = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        $this->assertStringContainsString("\$mktSessionLimiter = new RateLimitMiddleware(\$rateLimiter, 15, 60, 'mkt_sandbox_session');", $index);
        $this->assertStringContainsString("\$mktSandboxLimiter = new RateLimitMiddleware(\$rateLimiter, 180, 60, 'mkt_sandbox');", $index);
        $this->assertStringContainsString("\$mktAssetLimiter = new RateLimitMiddleware(\$rateLimiter, 15 * 30, 60, 'mkt_sandbox_assets');", $index);
        $this->assertSame(1, substr_count($index, '->add($mktFrameLimiter)'));
        $this->assertMatchesRegularExpression('/->serveDemoFrame\([^\n]+\n\}\)->add\(\$mktFrameLimiter\);/', $index);
        $this->assertSame(1, preg_match('/\$mktFrameLimiter = (function \(\$request, \$handler\).*?\n\};)/s', $index, $found));

        $limiter = $this->createMock(RateLimiter::class);
        $limiter->method('hit')->willReturnCallback(fn (string $key) => $this->hits[$key] = ($this->hits[$key] ?? 0) + 1);
        $limiter->method('secondsUntilReset')->willReturn(30);
        $mktAssetLimiter = new RateLimitMiddleware($limiter, 450, 60, 'mkt_sandbox_assets');
        $mktSandboxLimiter = new RateLimitMiddleware($limiter, 180, 60, 'mkt_sandbox');
        $getArgs = static fn ($request) => $request->getAttribute('args');
        // Exercise the exact route middleware, as in the native version probe test.
        $frame = eval('return ' . $found[1]);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface { return new SlimResponse(); }
        };
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://formlogic.local/', ['REMOTE_ADDR' => '203.0.113.10']);
        $get = static fn (string $path) => $frame($request->withAttribute('args', ['path' => $path]), $handler);

        // Fifteen previews, each loading the full allowance of CSS and modules.
        foreach (range(1, 15) as $start) {
            $this->assertSame(200, $get('')->getStatusCode());
            foreach (range(0, 29) as $i) {
                $path = ['kit/turnkey.css', 'js/main.js', '__fl_softn_api.mjs', 'lib/vendor.cjs'][$i % 4];
                $this->assertSame(200, $get($path)->getStatusCode());
            }
        }
        $this->assertSame(429, $get('js/main.js')->getStatusCode());
        foreach (['index.html', 'schedule', 'book.js/view', 'index.html?foo=.css#section'] as $path) {
            $this->assertSame('180', $get($path)->getHeaderLine('X-RateLimit-Limit'));
        }
        $this->assertSame('160', $mktSandboxLimiter->process($request->withMethod('POST'), $handler)->getHeaderLine('X-RateLimit-Remaining'));
    }

    public function testARequestWithoutAnAccountIsKeyedByAddress(): void
    {
        $limit = $this->middleware(1);
        $this->assertSame(200, $this->answer($limit, null, '203.0.113.10'));
        $this->assertSame(200, $this->answer($limit, null, '203.0.113.20'));
        $this->assertSame(429, $this->answer($limit, null, '203.0.113.10'));
        $this->assertSame(['native_records:' . hash('sha256', '203.0.113.10'), 'native_records:' . hash('sha256', '203.0.113.20')], array_keys($this->hits));
    }

    /**
     * One IPv6 subscriber is normally handed a whole /64 and can use any address in it, so keying
     * by the full address gave each client 2^64 budgets. Addresses are keyed by their /64; an
     * IPv4 address mapped into IPv6 is its IPv4 address.
     */
    public function testAnIpv6ClientIsKeyedByItsSlash64(): void
    {
        $limit = $this->middleware(1);
        $this->assertSame(200, $this->answer($limit, null, '2001:db8:1:2::10'));
        $this->assertSame(429, $this->answer($limit, null, '2001:db8:1:2:ffff:ffff:ffff:1'), 'another address in the same /64 is not a new budget');
        $this->assertSame(200, $this->answer($limit, null, '2001:db8:1:3::10'), 'the next /64 is another client');
        $this->assertSame(429, $this->answer($limit, null, '[2001:db8:1:2::99]:443'), 'bracketed with a port, the same /64');

        $this->assertSame(200, $this->answer($limit, null, '::ffff:198.51.100.7'));
        $this->assertSame(429, $this->answer($limit, null, '198.51.100.7'), 'an IPv4-mapped address is its IPv4 address');
    }

    /**
     * A token bucket (RateLimiter::take), for an app's page and its backend calls: a refused call
     * is told how long until the next token, in the body the app's page is handed and in the header,
     * and a call that is taken says what is left.
     */
    public function testATokenBucketSaysHowLongToWaitAndLocksNobodyOut(): void
    {
        $answers = [['allowed' => true, 'retryAfter' => 0, 'remaining' => 1], ['allowed' => true, 'retryAfter' => 0, 'remaining' => 0], ['allowed' => false, 'retryAfter' => 1, 'remaining' => 0], ['allowed' => true, 'retryAfter' => 0, 'remaining' => 0]];
        $asked = [];
        $limiter = $this->createMock(RateLimiter::class);
        $limiter->method('take')->willReturnCallback(function (string $key, int $capacity, int $perSeconds) use (&$answers, &$asked): array {
            $asked[] = [$key, $capacity, $perSeconds];
            return array_shift($answers);
        });
        $limiter->expects($this->never())->method('hit');
        $limit = new RateLimitMiddleware($limiter, 120, 60, 'native_apps', true, true, null, true, false, true);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface { return (new SlimResponse())->withStatus(200); }
        };
        $call = function () use ($limit, $handler): ResponseInterface {
            $request = (new ServerRequestFactory())->createServerRequest('POST', 'http://formlogic.local/api/app/logo-maker/native/request', ['REMOTE_ADDR' => '203.0.113.10'])
                ->withAttribute('userId', 'account-1')->withAttribute('user', new User(id: 'account-1', email: 'member@example.com'));
            return $limit->process($request, $handler);
        };

        $first = $call();
        $this->assertSame([200, '120', '1'], [$first->getStatusCode(), $first->getHeaderLine('X-RateLimit-Limit'), $first->getHeaderLine('X-RateLimit-Remaining')]);
        $this->assertSame(200, $call()->getStatusCode());
        $refused = $call();
        $this->assertSame(429, $refused->getStatusCode());
        $this->assertSame(['error' => true, 'message' => 'Too many requests. Please try again later.', 'retryAfter' => 1], json_decode((string) $refused->getBody(), true));
        $this->assertSame(['1', '0'], [$refused->getHeaderLine('Retry-After'), $refused->getHeaderLine('X-RateLimit-Remaining')]);
        $this->assertSame(200, $call()->getStatusCode(), 'the next call a moment later is taken: nobody waits out a minute');
        // One member in one app: the bucket's size and what refills it in a minute.
        $this->assertSame([['native_apps:u:' . hash('sha256', 'account-1') . ':a:' . hash('sha256', 'logo-maker'), 120, 60]], array_values(array_unique($asked, SORT_REGULAR)));
    }

    public function testATokenBucketWhoseStoreFailsRefusesWhereItMust(): void
    {
        $limiter = $this->createMock(RateLimiter::class);
        $limiter->method('take')->willReturn(null);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface { return (new SlimResponse())->withStatus(200); }
        };
        $request = (new ServerRequestFactory())->createServerRequest('POST', 'http://formlogic.local/api/app/logo-maker/native/request', ['REMOTE_ADDR' => '203.0.113.10']);
        $closed = (new RateLimitMiddleware($limiter, 120, 60, 'native_apps', true, true, null, true, false, true))->process($request, $handler);
        $this->assertSame([503, '30'], [$closed->getStatusCode(), $closed->getHeaderLine('Retry-After')]);
        $open = (new RateLimitMiddleware($limiter, 120, 60, 'low_risk', true, false, null, true, false, true))->process($request, $handler);
        $this->assertSame(200, $open->getStatusCode());
    }

    /** An app's page and backend calls are the token bucket; the sustained rate is what it was, 120 a minute. */
    public function testAnAppsPageAndBackendCallsAreCountedAsATokenBucket(): void
    {
        $index = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        $this->assertStringContainsString("\$nativeLimiter = new RateLimitMiddleware(\$rateLimiter, 120, 60, 'native_apps', true, true, null, true, false, true);", $index);
        $this->assertSame(3, substr_count($index, '->add($appAccessGate)->add($nativeLimiter)->add($authOptional);'), 'the app\'s page, its media and its backend calls');
        // Its runtime too, but for the one question every open page asks now and then (`?only=version`),
        // which has a bucket of its own: asking it never spends what the app's calls need.
        $this->assertSame(1, substr_count($index, '->add($appAccessGate)->add($nativeOrVersionLimiter)->add($authOptional);'), 'the app\'s runtime');
        $this->assertStringContainsString("\$nativeVersionLimiter = new RateLimitMiddleware(\$rateLimiter, 120, 60, 'native_version', true, true, null, true, false, true);", $index);
        $this->assertStringContainsString("return (\$probe ? \$nativeVersionLimiter : \$nativeLimiter)->process(\$request, \$handler);", $index);
        // Slim binds a route's middleware closure to the container, which PHP refuses of a static one
        // with a warning that is printed into the answer: written `static`, every request to the site
        // answered 500. No middleware closure in index.php is static.
        $this->assertSame(0, preg_match('/=\s*static\s+function\s*\(\s*\$request\s*,\s*\$handler\s*\)/', $index), 'a middleware closure must not be static');
    }

    /** The choice between the two limiters is a closure Slim can bind, as it binds every route middleware. */
    public function testTheVersionLimitersClosureIsOneSlimCanBind(): void
    {
        $index = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        $this->assertSame(1, preg_match('/\$nativeOrVersionLimiter = (function \(\$request, \$handler\) use \(\$nativeLimiter, \$nativeVersionLimiter\) \{.*?\n\};)/s', $index, $found));
        $limiter = $this->createMock(RateLimiter::class);
        $limiter->method('take')->willReturn(['allowed' => true, 'remaining' => 119, 'retryAfter' => 0]);
        $nativeLimiter = new RateLimitMiddleware($limiter, 120, 60, 'native_apps', true, true, null, true, false, true);
        $nativeVersionLimiter = new RateLimitMiddleware($limiter, 120, 60, 'native_version', true, true, null, true, false, true);
        // The closure exactly as index.php writes it.
        $closure = eval('return ' . rtrim($found[1], ';') . ';');
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool { $warnings[] = $message; return true; });
        try { $bound = \Closure::bind($closure, new \stdClass()); }
        finally { restore_error_handler(); }
        $this->assertSame([], $warnings);
        $this->assertInstanceOf(\Closure::class, $bound);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface { return (new SlimResponse())->withStatus(200); }
        };
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://formlogic.local/api/app/notes/native', ['REMOTE_ADDR' => '203.0.113.10'])->withQueryParams(['only' => 'version']);
        $this->assertSame(200, $bound($request, $handler)->getStatusCode());
    }

    /** The version check and the app's own calls are counted in buckets apart, each per person or address, per app. */
    public function testAskingForAnAppsVersionNeverSpendsItsCalls(): void
    {
        $keys = [];
        $limiter = $this->createMock(RateLimiter::class);
        $limiter->method('take')->willReturnCallback(static function (string $key) use (&$keys): array { $keys[] = $key; return ['allowed' => true, 'remaining' => 119, 'retryAfter' => 0]; });
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface { return (new SlimResponse())->withStatus(200); }
        };
        $calls = new RateLimitMiddleware($limiter, 120, 60, 'native_apps', true, true, null, true, false, true);
        $version = new RateLimitMiddleware($limiter, 120, 60, 'native_version', true, true, null, true, false, true);
        // index.php's choice between the two, as it is written there.
        $either = static function ($request, $handler) use ($calls, $version) {
            $probe = ($request->getQueryParams()['only'] ?? '') === 'version';
            return ($probe ? $version : $calls)->process($request, $handler);
        };
        $at = static fn (string $query) => (new ServerRequestFactory())->createServerRequest('GET', 'http://formlogic.local/api/app/notes/native' . $query, ['REMOTE_ADDR' => '203.0.113.10'])->withQueryParams($query === '' ? [] : ['only' => ltrim(strstr($query, '='), '=')]);
        $either($at('?only=version'), $handler);
        $either($at(''), $handler);
        $either($at('?only=everything'), $handler);
        $this->assertCount(3, $keys);
        $this->assertStringStartsWith('native_version:', $keys[0]);
        $this->assertStringStartsWith('native_apps:', $keys[1]);
        $this->assertSame($keys[1], $keys[2], 'any other word there is an ordinary opening');
        $this->assertStringContainsString(':a:', $keys[0], 'each app apart');
    }

    /**
     * /api/ai/chat takes a session or, failing one, an flk_ key that the controller authenticates
     * itself, so the limiter saw no account for a key and counted it by address: a key used from
     * many addresses had a budget for each. Given the key service, a valid key counts against
     * its owner's account, in the bucket that account's sessions use.
     */
    public function testAnApiKeyIsCountedAgainstItsOwnersAccount(): void
    {
        $key = 'flk_' . str_repeat('a1', 20);
        $keys = $this->createMock(ApiKeyService::class);
        $keys->method('validateKey')->willReturnCallback(fn (string $k) => $k === $key ? ['id' => 'key-1', 'userId' => 'account-1', 'scopes' => ['ai:relay']] : null);
        $limiter = $this->createMock(RateLimiter::class);
        $limiter->method('hit')->willReturnCallback(fn (string $k) => $this->hits[$k] = ($this->hits[$k] ?? 0) + 1);
        $limiter->method('secondsUntilReset')->willReturn(30);
        $limit = new RateLimitMiddleware($limiter, 2, 60, 'ai_chat', true, false, $keys);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface { return (new SlimResponse())->withStatus(200); }
        };
        $send = function (string $ip, ?string $bearer, bool $session = false) use ($limit, $handler): int {
            $request = (new ServerRequestFactory())->createServerRequest('POST', 'http://formlogic.local/api/ai/chat', ['REMOTE_ADDR' => $ip]);
            if ($bearer !== null) $request = $request->withHeader('Authorization', 'Bearer ' . $bearer);
            if ($session) $request = $request->withAttribute('userId', 'account-1')->withAttribute('user', new User(id: 'account-1', email: 'owner@example.com'));
            return $limit->process($request, $handler)->getStatusCode();
        };

        $this->assertSame(200, $send('203.0.113.10', $key));
        $this->assertSame(200, $send('198.51.100.20', null, true), 'the account’s session draws on the same budget');
        $this->assertSame(429, $send('192.0.2.30', $key), 'a new address is not a new budget for the key');
        $this->assertSame(['ai_chat:u:' . hash('sha256', 'account-1')], array_keys($this->hits));

        // A key that does not validate is counted by address, as before; the controller refuses it.
        $this->assertSame(200, $send('192.0.2.40', 'flk_' . str_repeat('b2', 20)));
        $this->assertArrayHasKey('ai_chat:' . hash('sha256', '192.0.2.40'), $this->hits);
    }
}
