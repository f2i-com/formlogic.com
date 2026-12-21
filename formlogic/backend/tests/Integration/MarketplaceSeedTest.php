<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\MarketplaceSandboxService;
use FormLogic\Services\NativeAppService;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Real package setup in a disposable template. No site configuration, customers or shared database. */
final class MarketplaceSeedTest extends TestCase
{
    public static function namedTemplates(): iterable
    {
        foreach ([
            '001', '024', '032', '036', '040', '047', '054', '125', '130', '149', '153', '186', '191',
            '193', '197', '202', '209', '215', '219', '222', '223', '226', '228', '231', '234', '235', '239', '245', '248',
        ] as $number) {
            yield 'FL-' . $number => ['FL-' . $number];
        }
    }

    #[DataProvider('namedTemplates')]
    public function testNewGuestStartsWithSampleRecords(string $app): void
    {
        $tmp = getenv('WORKSPACE_TEST_ROOT');
        $packs = getenv('WORKSPACE_TEST_PACKS');
        if (!$tmp || !$packs || getenv('FORMLOGIC_SPECIALIST_PROJECTS') !== '1') {
            self::markTestSkipped('Use scripts/test-workspace.py with the original staged projects.');
        }

        $root = $tmp . '/marketplace-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($root, 0700));
        $archives = glob("$packs/$app/pack/*.softn");
        self::assertCount(1, $archives);
        $slug = basename($archives[0], '.softn');
        self::assertStringStartsWith(strtolower($app) . '-', $slug);
        $native = new NativeAppService($root . '/apps');
        $sandbox = new MarketplaceSandboxService($native, $root . '/sandbox', bin2hex(random_bytes(32)));
        $open = static fn() => $sandbox->ensureBundledDemoInstalled($slug, $archives[0], 'Example business', 'http://127.0.0.1:4444');
        $id = $open();
        $read = static function (PDO $db): array {
            $samples = 0;
            $complete = false;
            $tables = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($tables as $table) {
                if (!preg_match('/^[a-zA-Z_][a-zA-Z_0-9]*$/D', $table)) continue;
                $columns = $db->query("PRAGMA table_info(\"$table\")")->fetchAll(PDO::FETCH_COLUMN, 1);
                if (in_array('setup_completed', $columns, true)) {
                    $complete = (bool) $db->query("SELECT setup_completed FROM \"$table\" LIMIT 1")->fetchColumn();
                }
                if (in_array('is_demo', $columns, true)) {
                    $samples += (int) $db->query("SELECT count(*) FROM \"$table\" WHERE is_demo=1")->fetchColumn();
                }
            }
            return [$complete, $samples];
        };
        [$setup, $count] = $native->withDatabase($id, $read);
        self::assertTrue($setup);
        if ($app === 'FL-149') {
            self::assertSame(0, $count, 'The permanent template must not cache a calendar week');
            $catalog = ['slug' => $slug, 'demo_enabled' => true, 'demo_app_id' => $id,
                '_bundledSoftnPack' => true, '_archivePath' => $archives[0]];
            $session = $sandbox->createSession($catalog);
            foreach (['initial', 'reset'] as $step) {
                if ($step === 'reset') $sandbox->resetSession($catalog, $session['token']);
                $result = $sandbox->handleBackendRequest($catalog, $session['token'], [
                    'method' => 'GET', 'path' => '/api/bootstrap',
                ], 'http://127.0.0.1:4444');
                self::assertSame(200, $result['status']);
                $monday = (new \DateTimeImmutable('monday this week', new \DateTimeZone('UTC')))->format('Y-m-d');
                self::assertSame($monday, $result['body']['week_start']);
                self::assertContains($monday, array_column($result['body']['bookings'], 'booking_date'));
            }
            self::assertSame([true, 0], $native->withDatabase($id, $read));
            return;
        }
        self::assertGreaterThan(0, $count);
        self::assertSame($id, $open());
        self::assertSame([true, $count], $native->withDatabase($id, $read));

        // The app can have sample rows yet open an empty live calendar.
        // Exercise the first request made by a fresh guest, without scope overrides.
        $schedule = match ($app) {
            'FL-197', 'FL-219' => 'events',
            'FL-231' => 'shifts',
            'FL-239' => 'bookings',
            default => null,
        };
        if ($schedule !== null) {
            $catalog = ['slug' => $slug, 'demo_enabled' => true, 'demo_app_id' => $id];
            $session = $sandbox->createSession($catalog);
            $response = $sandbox->handleBackendRequest($catalog, $session['token'], [
                'method' => 'GET', 'path' => '/api/bootstrap',
            ], 'http://127.0.0.1:4444');
            self::assertSame(200, $response['status']);
            self::assertSame('demo', $response['body']['summary_scope']);
            self::assertNotEmpty($response['body'][$schedule]);
            self::assertSame('ready', $session['seedStatus']);
        }
    }
}
