<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Controllers\AuthController;
use FormLogic\Models\User;
use FormLogic\Services\AuthService;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class DemoAvailabilityTest extends TestCase
{
    private array $before;

    protected function setUp(): void
    {
        $this->before = $_ENV;
        $_ENV['SOFTN_CATALOG_ONLY'] = 'true';
    }

    protected function tearDown(): void
    {
        $_ENV = $this->before;
    }

    public function testDisabledOrInvalidSettingsNeverStartADemo(): void
    {
        $auth = $this->createMock(AuthService::class);
        $auth->expects(self::never())->method('ensureDemoUser');
        $auth->expects(self::never())->method('issueToken');
        $controller = new AuthController($auth);
        $request = (new ServerRequestFactory())->createServerRequest('POST', 'https://example.test/api/demo/start');

        foreach (['false', 'FALSE', '0', 'off', 'no', '', 'invalid'] as $value) {
            $_ENV['DEMO_ENABLED'] = $value;
            self::assertFalse(AuthController::demoEnabled());
            $response = $controller->demoStart($request, new Response());
            self::assertSame(403, $response->getStatusCode());
            self::assertFalse($response->hasHeader('Set-Cookie'));
        }
    }

    public function testWorkspaceSignInIsIndependentOfCatalogueFilter(): void
    {
        $_ENV['DEMO_ENABLED'] = 'true';
        $_ENV['DEMO_EMAIL'] = 'demo@example.test';
        self::assertTrue(AuthController::demoEnabled());
        $user = new User('demo-user', 'demo@example.test');
        $auth = $this->createMock(AuthService::class);
        $auth->expects(self::once())->method('ensureDemoUser')->with($user->email)->willReturn($user);
        $auth->expects(self::once())->method('issueToken')->with($user)->willReturn('demo-test-token');
        $auth->method('userPayload')->with($user)->willReturn(['isDemo' => true]);

        $controller = new AuthController($auth, csrfSecret: 'demo-test-secret');
        $request = (new ServerRequestFactory())->createServerRequest('POST', 'https://example.test/api/demo/start');
        $response = $controller->demoStart($request, new Response());
        self::assertSame(200, $response->getStatusCode());
        self::assertTrue(json_decode((string) $response->getBody(), true)['user']['isDemo']);
        self::assertCount(2, $response->getHeader('Set-Cookie'));
    }
}
