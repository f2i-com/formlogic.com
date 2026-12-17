<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Controllers\AuthController;
use FormLogic\Middleware\CsrfMiddleware;
use FormLogic\Models\User;
use FormLogic\Services\AuthService;
use FormLogic\Support\AppDomainSession;
use FormLogic\Support\HostedActorContext;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class AuthCsrfCookieTest extends TestCase
{
    private const SECRET = 'fixture-signing-context';
    private const TOKEN = 'validated-session-fixture';
    private const AUTH = 'narrator_formlogic_auth';
    private const CSRF = 'narrator_formlogic_csrf';
    private AuthController $controller;
    private Request $request;

    protected function setUp(): void
    {
        $user = new User('member-1', 'member@example.test');
        $auth = $this->createStub(AuthService::class);
        $auth->method('userPayload')->willReturn($user->toArray());
        $this->controller = new AuthController($auth, [
            'name' => self::AUTH, 'csrfName' => self::CSRF, 'domain' => 'platform.example.test',
        ], csrfSecret: self::SECRET);
        $this->request = (new ServerRequestFactory())->createServerRequest('GET', '/api/auth/me')
            ->withAttribute('user', $user)
            ->withAttribute(HostedActorContext::SESSION_ATTRIBUTE, HostedActorContext::sessionId(self::TOKEN))
            ->withCookieParams([self::AUTH => self::TOKEN]);
    }

    public function testRepairsAMissingOrStaleCompanionAndKeepsAValidOne(): void
    {
        $expected = CsrfMiddleware::tokenForAuth(self::TOKEN, self::SECRET);
        foreach ([[], [self::CSRF => 'stale'], ['formlogic_csrf' => $expected]] as $other) {
            $request = $this->request->withCookieParams([self::AUTH => self::TOKEN] + $other);
            $response = $this->controller->me($request, new Response());
            self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
            self::assertCount(1, $response->getHeader('Set-Cookie'));
            self::assertStringStartsWith(self::CSRF . '=' . $expected . ';', $response->getHeaderLine('Set-Cookie'));
            self::assertStringContainsString('Domain=platform.example.test', $response->getHeaderLine('Set-Cookie'));
        }
        $current = $this->request->withCookieParams([self::AUTH => self::TOKEN, self::CSRF => $expected]);
        self::assertFalse($this->controller->me($current, new Response())->hasHeader('Set-Cookie'));
    }

    public function testOnlyTheAuthenticatedBrowserCookieCanReceiveACompanion(): void
    {
        foreach ([
            $this->request->withoutAttribute('user'),
            $this->request->withoutAttribute(HostedActorContext::SESSION_ATTRIBUTE),
            $this->request->withCookieParams(['formlogic_auth' => self::TOKEN]),
            $this->request->withCookieParams([self::AUTH => 'different-session']),
            $this->request->withHeader('Authorization', 'Bearer ' . self::TOKEN),
        ] as $request) {
            self::assertFalse($this->controller->me($request, new Response())->hasHeader('Set-Cookie'));
        }
    }

    public function testAppDomainRecoveryAndLogoutKeepTheScopedCookiesHostOnly(): void
    {
        $scoped = $this->request->withAttribute(AppDomainSession::ATTRIBUTE, ['signInId' => 'fixture']);
        $issued = $this->controller->me($scoped, new Response())->getHeader('Set-Cookie');
        self::assertCount(1, $issued);
        self::assertStringStartsWith(self::CSRF . '=', $issued[0]);
        self::assertStringNotContainsString('Domain=', $issued[0]);
        $cleared = $this->controller->logout($scoped->withMethod('POST'), new Response())->getHeader('Set-Cookie');
        self::assertCount(2, $cleared);
        self::assertStringStartsWith(self::AUTH . '=;', $cleared[0]);
        self::assertStringStartsWith(self::CSRF . '=;', $cleared[1]);
        foreach ($cleared as $cookie) self::assertStringNotContainsString('Domain=', $cookie);
    }
}
