<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Controllers\MarketplaceController;
use FormLogic\Services\AppService;
use FormLogic\Services\MarketplaceCommerceService;
use FormLogic\Services\MarketplaceDemoFailure;
use FormLogic\Services\MarketplaceDemoPlan;
use FormLogic\Services\MarketplaceSandboxService;
use FormLogic\Services\MemberPluginService;
use FormLogic\Services\NativeAppService;
use FormLogic\Services\PackCatalogService;
use FormLogic\Services\SoftnPackCatalog;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class MarketplaceDemoPlanTest extends TestCase
{
    private string $tmp;
    private array $calls = [];
    private bool $installed = false;
    private int $removed = 0;
    private int $count = 2;
    private const SLUG = 'fl-112-quarry-weighbridge-dockets';

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/fl-demo-plan-' . bin2hex(random_bytes(8));
        mkdir($this->tmp, 0700);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($this->archive(), \ZipArchive::CREATE));
        $zip->addFromString('manifest.json', '{"name":"Example","main":"index.html","backend":{"runtime":"php","entry":"server/index.php"}}');
        $zip->addFromString('index.html', '<!doctype html><p>Example</p>');
        $zip->addFromString('server/index.php', '<?php echo "{}";');
        $zip->close();
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            if ($file->isLink() || !$file->isDir()) unlink($file->getPathname());
            else rmdir($file->getPathname());
        }
        rmdir($this->tmp);
    }

    private function archive(): string
    {
        return $this->tmp . '/example.softn';
    }

    private function metadata(string $seed = 'required', string $currency = 'AUD'): void
    {
        $demo = ['seed' => $seed, 'defaults' => ['currency' => $currency]];
        if ($seed === 'required') $demo['expectedRows'] = ['tickets' => 2];
        file_put_contents($this->tmp . '/pack.json', json_encode(['currency' => 'GBP', 'demo' => $demo], JSON_THROW_ON_ERROR));
    }

    public function testBadSettingsInvalidateOldUrlsWithoutProvisioningANewTemplate(): void
    {
        $this->metadata();
        $old = SoftnPackCatalog::demoAppIdFor('shop', $this->archive());
        $this->metadata('required', 'XXX');
        self::assertNotSame($old, SoftnPackCatalog::demoAppIdFor('shop', $this->archive()));
        $this->expectException(MarketplaceDemoFailure::class);
        $this->sandbox()->ensureBundledDemoInstalled('shop', $this->archive(), 'Shop');
    }

    public function testAChangedAppGetsAFreshDemoWhereverItCameFrom(): void
    {
        $this->metadata();
        file_put_contents($this->archive(), 'the app as it was');
        $first = SoftnPackCatalog::demoAppIdFor('shop', $this->archive());
        file_put_contents($this->archive(), 'the app with new screens');
        $second = SoftnPackCatalog::demoAppIdFor('shop', $this->archive());
        self::assertNotSame($first, $second);
        self::assertSame($second, SoftnPackCatalog::demoAppIdFor('shop', $this->archive()));
    }

    public function testLocalNameFieldsUseFreshTemplatesWithoutChangingUnrelatedPreviews(): void
    {
        foreach ([
            'fl-001-equipment-hire' => 'depot_name',
            'fl-024-concrete-pour-bookings' => 'company_name',
            'fl-054-physical-key-register' => 'office_name',
            'fl-125-environmental-sample-custody' => 'org_name',
            'fl-153-mobile-wedding-beauty' => 'organisation_name',
            'fl-226-research-interview-management' => 'organisation_name',
            'fl-234-timesheet-project-allocation' => 'organisation_name',
        ] as $slug => $field) {
            $plan = MarketplaceDemoPlan::resolve($slug);
            self::assertSame('Example business', $plan->setup('Example business')[$field]);
            self::assertSame('Demo Workspace', $plan->setup('')[$field]);
            self::assertNotSame('', $plan->revision());
            self::assertNotSame($plan->revision(), MarketplaceDemoPlan::resolve($slug, [], ['currency' => 'AUD'])->revision());
            self::assertSame('optional', $plan->seed);
            self::assertArrayNotHasKey($field, MarketplaceDemoPlan::resolve('other')->setup('Demo'));
        }
        self::assertSame('', MarketplaceDemoPlan::resolve('other')->revision());
    }

    public function testNativeSampleSettingsAndExplicitOverrides(): void
    {
        foreach ([
            'fl-032-skip-bin-hire' => 'company_name',
            'fl-036-loading-dock-appointments' => 'business_name',
            'fl-040-freight-damage-claims' => 'company_name',
            'fl-047-marina-berth-allocation' => 'marina_name',
        ] as $slug => $field) {
            $plan = MarketplaceDemoPlan::resolve($slug);
            self::assertSame('/api/demo/load', $plan->setupPath);
            self::assertSame([], $plan->setup('Sample'));
            $override = MarketplaceDemoPlan::resolve($slug, [], ['currency' => 'AUD']);
            self::assertNotSame($plan->revision(), $override->revision());
            self::assertSame('/api/setup', $override->setupPath);
            self::assertSame('Sample', $override->setup('Sample')[$field]);
            self::assertSame('AUD', $override->setup('Sample')['currency']);
            self::assertSame('/api/setup', MarketplaceDemoPlan::resolve($slug, ['seed' => 'empty'])->setupPath);
        }
    }

    public function testWizardOnlyCreatesRequestedSampleData(): void
    {
        foreach ([
            'fl-130-appliance-reuse-donation', 'fl-197-photo-booth-hire',
            'fl-219-meeting-room-av-checks', 'fl-231-staff-rostering-swaps', 'fl-239-work-vehicle-pool',
        ] as $slug) {
            $plan = MarketplaceDemoPlan::resolve($slug);
            self::assertTrue($plan->setup('Sample')['load_demo']);
            $empty = MarketplaceDemoPlan::resolve($slug, ['seed' => 'empty']);
            self::assertNotSame($plan->revision(), $empty->revision());
            self::assertArrayNotHasKey('load_demo', $empty->setup('Sample'));
            self::assertArrayNotHasKey('initial_categories', $empty->setup('Sample'));
            self::assertArrayNotHasKey('seed_starter_kits', $empty->setup('Sample'));
            if ($slug !== 'fl-197-photo-booth-hire') {
                self::assertArrayNotHasKey('seed_starter_kits', $plan->setup('Sample'));
            }
        }
        $appliances = MarketplaceDemoPlan::resolve('fl-130-appliance-reuse-donation')->setup('Sample');
        self::assertSame(['CAT-WHITE', 'CAT-KITCH', 'CAT-FLOOR'], array_column($appliances['initial_categories'], 'category_code'));
    }

    public function testPhotoBoothSampleSkipsLiveStarterKitsAndUsesOneSetupCall(): void
    {
        $slug = 'fl-197-photo-booth-hire';
        $plan = MarketplaceDemoPlan::resolve($slug);
        self::assertNotSame('', $plan->revision());
        self::assertFalse($plan->setup('Sample')['seed_starter_kits']);
        $this->sandbox(['/api/setup' => [200, '{"demo_counts":{"events":3}}']])
            ->ensureBundledDemoInstalled($slug, $this->archive(), 'Sample');
        // Set up once, then opened once as its owner.
        self::assertSame([['/api/setup', $plan->setup('Sample')], ['/api/team', null]], $this->calls);
        $required = MarketplaceDemoPlan::resolve($slug, ['seed' => 'required', 'expectedRows' => ['events' => 3]]);
        self::assertArrayNotHasKey('seed_starter_kits', $required->setup('Sample'));
        self::assertArrayNotHasKey('load_demo', $required->setup('Sample'));
    }

    /** @dataProvider wizardReplies */
    public function testNestedWizardCountsDetermineGuestStatus(string $reply, string $status): void
    {
        $slug = 'fl-219-meeting-room-av-checks';
        $api = $this->sandbox(['/api/setup' => [200, $reply]]);
        $id = $api->ensureBundledDemoInstalled($slug, $this->archive(), 'Sample');
        $catalog = ['slug' => $slug, 'demo_enabled' => true, 'demo_app_id' => $id];
        self::assertSame($status, $api->createSession($catalog)['seedStatus']);
    }

    public static function wizardReplies(): array
    {
        return [
            ['{"demo":{"loaded":true,"counts":{"rooms":3,"events":2}}}', 'ready'],
            ['{"demo":{"loaded":false,"counts":{"rooms":3}}}', 'partial'],
            ['{"demo":{"loaded":true,"counts":{"rooms":0}}}', 'partial'],
            ['{"demo":{"loaded":true,"counts":{"rooms":"3"}}}', 'partial'],
            ['{"demo":{"loaded":true}}', 'partial'],
            ['{"settings":{"setup_completed":0},"demo":{"loaded":true,"counts":{"rooms":3}}}', 'partial'],
        ];
    }

    public function testBranchChecklistUsesItsOwnCompletionRoute(): void
    {
        $plan = MarketplaceDemoPlan::resolve('fl-248-branch-opening-checklists');
        self::assertSame('/api/setup/complete', $plan->setupPath);
        self::assertNotSame('', $plan->revision());
        self::assertSame('/api/setup', MarketplaceDemoPlan::resolve('other')->setupPath);
    }

    public function testInitialVersionIsOnlySentToTheMatchingFreshTemplates(): void
    {
        $plan = MarketplaceDemoPlan::resolve('fl-186-community-garden-plots');
        self::assertSame(1, $plan->setup('Test')['version']);
        self::assertNotSame('', $plan->revision());
        self::assertArrayNotHasKey('version', MarketplaceDemoPlan::resolve('legacy')->setup('Test'));
        self::assertArrayNotHasKey('version', MarketplaceDemoPlan::resolve('fl-001-equipment-hire')->setup('Test'));
    }

    public function testOnlyDemoSettingsChangeTheTemplateRevision(): void
    {
        self::assertSame('', MarketplaceDemoPlan::resolve('legacy')->revision());
        self::assertSame('UTC', MarketplaceDemoPlan::resolve('legacy')->setup('')['timezone']);
        $defaults = ['currency' => 'CAD', 'timezone' => 'America/New_York', 'locale' => 'en-US', 'units' => 'kg'];
        $quarry = MarketplaceDemoPlan::resolve(self::SLUG, [], $defaults)->setup('Quarry');
        self::assertSame('AUD', $quarry['currency']);
        self::assertSame('Australia/Sydney', $quarry['timezone']);
        self::assertSame('en-AU', $quarry['locale']);
        self::assertSame('DD/MM/YYYY', $quarry['date_format']);
        self::assertSame('t', $quarry['weight_unit']);
        $override = MarketplaceDemoPlan::resolve('custom', ['defaults' => ['currency' => 'NZD']], $defaults);
        self::assertSame('NZD', $override->defaults['currency']);
        self::assertSame('America/New_York', $override->defaults['timezone']);
        $this->metadata();
        $first = SoftnPackCatalog::demoAppIdFor('shop', $this->archive());
        $this->metadata('required', 'USD');
        self::assertNotSame($first, SoftnPackCatalog::demoAppIdFor('shop', $this->archive()));
        $this->metadata();
        self::assertSame($first, SoftnPackCatalog::demoAppIdFor('shop', $this->archive()));
    }

    /** @dataProvider zones */
    public function testRegionalDayBoundariesRespectTheConfiguredZone(string $zone, string $day, int $hours): void
    {
        $setup = MarketplaceDemoPlan::resolve('regional', ['defaults' => ['timezone' => $zone]])->setup('Regional');
        $start = new \DateTimeImmutable($day, new \DateTimeZone($setup['timezone']));
        self::assertSame($hours * 3600, $start->modify('+1 day')->getTimestamp() - $start->getTimestamp());
        self::assertNotSame($day, $start->modify('-1 second')->format('Y-m-d'));
    }

    public static function zones(): array
    {
        return [
            ['Australia/Sydney', '2026-10-04', 23], ['Australia/Sydney', '2026-04-05', 25],
            ['Australia/Brisbane', '2026-10-04', 24], ['Australia/Brisbane', '2026-04-05', 24],
            ['America/New_York', '2026-03-08', 23], ['America/New_York', '2026-11-01', 25],
        ];
    }

    /** @dataProvider invalid */
    public function testBadMetadataFailsClosed(array $demo): void
    {
        $this->expectException(MarketplaceDemoFailure::class);
        MarketplaceDemoPlan::resolve('custom', $demo);
    }

    public static function invalid(): array
    {
        return [
            [['defaults' => ['currency' => 'XXX']]], [['defaults' => ['timezone' => 'Sydney']]],
            [['defaults' => ['locale' => '../en']]], [['defaults' => ['units' => 'watts']]],
            [['defaults' => ['dateFormat' => 'Y']]], [['seed' => 'always']],
            [['seed' => 'required']], [['seed' => 'required', 'expectedRows' => ['tickets' => -1]]],
            [['seed' => 'required', 'expectedRows' => ['not a table' => 2]]],
            [['seed' => 'required', 'expectedRows' => ['sqlite_master' => 1]]],
        ];
    }

    private function sandbox(array $responses = []): MarketplaceSandboxService
    {
        $native = $this->createMock(NativeAppService::class);
        $native->method('project')->willReturnCallback(fn () => $this->installed
            ? ['files' => ['manifest.json' => '{"name":"Example","main":"index.html"}']] : null);
        $native->method('install')->willReturnCallback(function () {
            $this->installed = true;
            return ['version' => 1];
        });
        $native->method('remove')->willReturnCallback(function () {
            $this->installed = false;
            $this->removed++;
        });
        $native->method('containerRequest')->willReturnCallback(function ($id, $request) use ($responses) {
            $this->calls[] = [$request['path'], json_decode(base64_decode($request['bodyBase64']), true)];
            [$status, $body] = $responses[$request['path']] ?? [200, '{"ok":true}'];
            if ($status === 0) throw new \RuntimeException('sensitive backend response');
            return ['status' => $status, 'bodyBase64' => base64_encode($body), 'headers' => []];
        });
        $native->method('snapshotDatabase')->willReturnCallback(function ($id, $path) {
            $db = new \PDO('sqlite:' . $path);
            $db->exec('CREATE TABLE tickets (id INTEGER PRIMARY KEY)');
            for ($i = 0; $i < $this->count; ++$i) $db->exec('INSERT INTO tickets DEFAULT VALUES');
            return ['bytes' => filesize($path)];
        });
        return new MarketplaceSandboxService($native, $this->tmp . '/sandbox', 'test-only');
    }

    /** @dataProvider badResponses */
    public function testInvalidResponsesNeverOpenAnUnverifiedSession(array $responses, string $reason, int $attempts): void
    {
        $this->metadata();
        $sandbox = $this->sandbox($responses);
        try {
            $sandbox->ensureBundledDemoInstalled('shop', $this->archive(), 'Shop');
            self::fail('Unverified session accepted');
        } catch (MarketplaceDemoFailure $e) {
            self::assertSame($reason, $e->reason);
            self::assertStringNotContainsString('sensitive', $e->getMessage());
        }
        self::assertCount($attempts, $this->calls);
    }

    public static function badResponses(): array
    {
        return [
            [['/api/setup' => [0,'']], 'failed', 1], [['/api/setup' => [404,'']], 'setup', 1],
            [['/api/setup' => [200,'<html>sensitive</html>']], 'setup', 1],
            [['/api/setup' => [200,'{"ok":false}']], 'setup', 1],
            [['/api/setup' => [200,'{"ok":true,"settings":{"setup_completed":0}}']], 'setup', 1],
            [['/api/sample/load' => [200,'{"ok":true,"demo_counts":{"tickets":0}}']], 'sample', 2],
            [['/api/sample/load' => [200,'{"demo_counts":{"tickets":"yes"}}']], 'sample', 2],
            [['/api/sample/load' => [403,'']], 'sample', 2],
            [['/api/sample/load' => [429,'']], 'busy', 2],
            [['/api/sample/load' => [200,'{"loaded":false}']], 'sample', 2],
            [['/api/sample/load' => [404,''], '/api/demo/load' => [422,'']], 'sample', 3],
            [['/api/sample/load' => [405,''], '/api/demo/load' => [200,'{}']], 'sample', 3],
        ];
    }

    public function testPartialRowsRequireFreshPreparationBeforeReplayAndReadyTemplatesAreNotReseeded(): void
    {
        $this->metadata();
        $this->count = 1;
        try {
            $this->sandbox()->ensureBundledDemoInstalled('shop', $this->archive(), 'Shop');
            self::fail('Incomplete rows accepted');
        } catch (MarketplaceDemoFailure $e) {
            self::assertSame('partial', $e->reason);
        }
        self::assertFalse($this->calls[0][1]['load_sample']);
        self::assertSame('AUD', $this->calls[0][1]['currency']);
        $this->count = 2;
        $id = $this->sandbox(['/api/sample/load' => [405, '']])->ensureBundledDemoInstalled('shop', $this->archive(), 'Shop');
        self::assertSame(1, $this->removed);
        self::assertSame($id, $this->sandbox()->ensureBundledDemoInstalled('shop', $this->archive(), 'Shop'));
        self::assertSame(['/api/setup','/api/sample/load','/api/setup','/api/sample/load','/api/demo/load','/api/team'], array_column($this->calls, 0));
    }

    public function testLegacyTemplateWithoutStateOpensOnceWithoutReseeding(): void
    {
        $this->installed = true;
        $id = SoftnPackCatalog::demoAppIdFor('shop', $this->archive());
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame($id, $this->sandbox()->ensureBundledDemoInstalled('shop', $this->archive(), 'Shop'));
        }
        self::assertSame(['/api/team'], array_column($this->calls, 0));
        self::assertSame(0, $this->removed);
    }

    public function testDeniedTeamRequestDoesNotMarkTemplateAsOpened(): void
    {
        $id = $this->sandbox(['/api/team' => [403, '']])->ensureBundledDemoInstalled('shop', $this->archive(), 'Shop');
        self::assertSame($id, $this->sandbox()->ensureBundledDemoInstalled('shop', $this->archive(), 'Shop'));
        self::assertSame($id, $this->sandbox()->ensureBundledDemoInstalled('shop', $this->archive(), 'Shop'));
        self::assertSame(['/api/setup', '/api/sample/load', '/api/team', '/api/team'], array_column($this->calls, 0));
        self::assertSame(0, $this->removed);
    }

    /** One prepared before templates were opened once, or that could not be opened then, is opened by the next preview. */
    public function testAReadyTemplateIsOpenedAsItsOwnerOnceAndAFailureToIsTriedAgain(): void
    {
        $id = $this->sandbox(['/api/team' => [0, '']])->ensureBundledDemoInstalled('shop', $this->archive(), 'Shop');
        $opened = fn(): int => count(array_keys(array_column($this->calls, 0), '/api/team', true));
        self::assertSame(1, $opened());
        self::assertSame($id, $this->sandbox(['/api/team' => [500, '']])->ensureBundledDemoInstalled('shop', $this->archive(), 'Shop'));
        self::assertSame(2, $opened());
        self::assertSame($id, $this->sandbox(['/api/team' => [404, '']])->ensureBundledDemoInstalled('shop', $this->archive(), 'Shop'));
        self::assertSame(3, $opened());
        self::assertSame($id, $this->sandbox()->ensureBundledDemoInstalled('shop', $this->archive(), 'Shop'));
        self::assertSame(3, $opened());
        self::assertSame(0, $this->removed);
    }

    public function testOptionalAbsentRoutesAndExplicitEmptyAreDistinct(): void
    {
        $api = $this->sandbox(['/api/setup' => [404,''], '/api/sample/load' => [405,''], '/api/demo/load' => [404,'']]);
        $id = $api->ensureBundledDemoInstalled('shop', $this->archive(), 'Shop');
        $catalog = ['slug' => 'shop', 'demo_enabled' => true, 'demo_app_id' => $id];
        self::assertSame('unsupported', $api->createSession($catalog)['seedStatus']);
        $this->installed = false;
        $this->metadata('empty');
        $catalog['demo_app_id'] = $api->ensureBundledDemoInstalled('shop', $this->archive(), 'Shop');
        self::assertSame('empty', $api->createSession($catalog)['seedStatus']);
        self::assertCount(3, $this->calls);
    }

    /** @dataProvider errors */
    public function testEnvelopeNeverContainsRawMessages(\Throwable $error, string $code, int $status): void
    {
        $catalog = $this->createMock(PackCatalogService::class);
        $catalog->method('getCatalogBySlug')->willReturn(['demo_enabled' => 1]);
        $sandbox = $this->createMock(MarketplaceSandboxService::class);
        $sandbox->method('createSession')->willThrowException($error);
        $controller = new MarketplaceController(
            $catalog, $this->createMock(AppService::class), $this->createMock(NativeAppService::class),
            $sandbox, $this->createMock(MarketplaceCommerceService::class), $this->createMock(MemberPluginService::class)
        );
        $res = $controller->startDemo((new ServerRequestFactory())->createServerRequest('POST', 'https://example.test/'), new Response(), ['slug' => 'shop']);
        self::assertSame($status, $res->getStatusCode());
        $body = (string) $res->getBody();
        self::assertStringNotContainsString('sensitive', $body);
        self::assertSame($code, json_decode($body, true)['code']);
    }

    /** What a visitor's own request in an open preview says: the service's refusals, and nothing internal. */
    public function testAFailedPreviewRequestKeepsInternalWordsToTheLog(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'fl-demo-log');
        $before = ini_set('error_log', $log);
        try {
            foreach ([[new \PDOException('sensitive: no such table'), 500, false], [new \RuntimeException('sensitive path'), 500, false],
                [new \RuntimeException('Sandbox session has expired.', 410), 410, true]] as [$error, $status, $said]) {
                $catalog = $this->createMock(PackCatalogService::class);
                $catalog->method('getCatalogBySlug')->willReturn(['demo_enabled' => 1]);
                $sandbox = $this->createMock(MarketplaceSandboxService::class);
                $sandbox->method('handleBackendRequest')->willThrowException($error);
                $controller = new MarketplaceController(
                    $catalog, $this->createMock(AppService::class), $this->createMock(NativeAppService::class),
                    $sandbox, $this->createMock(MarketplaceCommerceService::class), $this->createMock(MemberPluginService::class)
                );
                $request = (new ServerRequestFactory())->createServerRequest('POST', 'https://example.test/')->withParsedBody(['token' => 't', 'path' => '/api/x']);
                $res = $controller->demoBackendRequest($request, new Response(), ['slug' => 'shop']);
                self::assertSame($status, $res->getStatusCode());
                self::assertSame($said, str_contains((string) $res->getBody(), $error->getMessage()));
                self::assertStringNotContainsString('sensitive', (string) $res->getBody());
                self::assertSame(!$said, str_contains((string) file_get_contents($log), $error->getMessage()));
            }
        } finally {
            ini_set('error_log', (string) $before);
            unlink($log);
        }
    }

    public static function errors(): array
    {
        return [
            [new \RuntimeException('sensitive', 429),'demo_capacity',429],
            [new \RuntimeException('sensitive', 404),'demo_unavailable',404],
            [new MarketplaceDemoFailure('partial'),'demo_partial',503],
            [new MarketplaceDemoFailure('setup'),'demo_setup_failed',503],
        ];
    }
}
