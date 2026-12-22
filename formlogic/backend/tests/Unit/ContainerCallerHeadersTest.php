<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Services\NativeAppService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * SoftN's business apps read who is calling from `x-softn-user-id` and `x-softn-role-id`, and take a
 * request without them for a visitor alone with a demo, which has the owner's rights. The host says
 * them on every request to a container backend, from what it verified itself, and drops any a caller
 * sent: a member is never the owner, and neither is someone nobody signed in.
 */
final class ContainerCallerHeadersTest extends TestCase
{
    /** @return array<string, string> the headers the backend is given, by name in lower case */
    private static function given(array|object $headers, array $identity): array
    {
        $normalized = (new \ReflectionMethod(NativeAppService::class, 'normalizeContainerIdentity'))->invoke(null, $identity);
        $request = (new \ReflectionMethod(NativeAppService::class, 'withCallerHeaders'))->invoke(null, ['method' => 'GET', 'path' => '/api/session', 'headers' => $headers], $normalized);
        self::assertSame(['GET', '/api/session'], [$request['method'], $request['path']]);
        $names = array_map(static fn(array $pair): string => strtolower($pair[0]), $request['headers']);
        self::assertSame($names, array_values(array_unique($names)), 'each header is said once');
        return array_combine($names, array_column($request['headers'], 1));
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, string>}> */
    public static function callers(): iterable
    {
        yield 'the owner' => [['formlogic' => ['appId' => 'app-1', 'userId' => 'u-1', 'roleId' => 'owner']], ['x-softn-user-id' => 'u-1', 'x-softn-role-id' => 'owner', 'x-softn-app-id' => 'app-1']];
        yield 'a member' => [['formlogic' => ['appId' => 'app-1', 'userId' => 'u-2', 'roleId' => 'role-7']], ['x-softn-user-id' => 'u-2', 'x-softn-role-id' => 'role-7', 'x-softn-app-id' => 'app-1']];
        yield 'a member whose role is not known' => [['formlogic' => ['appId' => 'app-1', 'userId' => 'u-2', 'roleId' => null]], ['x-softn-user-id' => 'u-2', 'x-softn-role-id' => 'member', 'x-softn-app-id' => 'app-1']];
        yield 'the app\'s open API' => [['appId' => 'app-1', 'userId' => null, 'roleId' => 'visitor', 'authenticated' => false], ['x-softn-user-id' => 'visitor', 'x-softn-role-id' => 'visitor', 'x-softn-app-id' => 'app-1']];
        yield 'an app open to anyone' => [[], ['x-softn-user-id' => 'visitor', 'x-softn-role-id' => 'visitor']];
    }

    #[DataProvider('callers')]
    public function testTheHostSaysWhoIsCalling(array $identity, array $expected): void
    {
        // As a page or an API client sends them, and as the site's own calls do.
        foreach ([(object) ['accept' => 'application/json'], ['accept' => 'application/json'], [['accept', 'application/json']]] as $headers) {
            $this->assertSame(['accept' => 'application/json'] + $expected, self::given($headers, $identity));
        }
    }

    public function testWhatACallerClaimsToBeIsDropped(): void
    {
        $member = ['formlogic' => ['appId' => 'app-1', 'userId' => 'u-2', 'roleId' => 'role-7']];
        $claims = ['X-SoftN-User-Id' => 'u-1', 'x-softn-role-id' => 'owner', 'X_SoftN_Role_Id' => 'owner', 'x-softn-user-role' => 'owner', ' x-softn-app-id' => 'other', 'x-softn-theme' => 'dark'];
        $given = self::given($claims, $member);
        $this->assertSame(['x-softn-theme' => 'dark', 'x-softn-user-id' => 'u-2', 'x-softn-role-id' => 'role-7', 'x-softn-app-id' => 'app-1'], $given);
        $pairs = array_map(static fn(string $name): array => [$name, $claims[$name]], array_keys($claims));
        $this->assertSame($given, self::given($pairs, $member));
    }
}
