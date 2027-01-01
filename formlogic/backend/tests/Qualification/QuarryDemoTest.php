<?php

declare(strict_types=1);

namespace FormLogic\Tests\Qualification;

use FormLogic\Services\MarketplaceSandboxService;
use FormLogic\Services\NativeAppService;
use FormLogic\Services\SoftnPackCatalog;
use PHPUnit\Framework\TestCase;

/** Explicitly opt in with a local set of trusted pack sources. No server or existing workspace is used. */
final class QuarryDemoTest extends TestCase
{
    /** @dataProvider pilots */
    public function testReviewedPilotSamplesHaveRowsAndCanReopen(string $code): void
    {
        $root = getenv('FORMLOGIC_QUARRY_FIXTURE');
        self::assertNotEmpty($root);
        $folder = $root . '/' . $code . '/pack';
        $meta = json_decode(file_get_contents($folder . '/pack.json'), true, 64, JSON_THROW_ON_ERROR);
        $slug = $meta['slug'];
        $archive = $folder . '/' . $slug . '.softn';
        self::assertSame($meta['softnArchiveSha256'], hash_file('sha256', $archive));
        $tmp = sys_get_temp_dir() . '/fl-mining-' . bin2hex(random_bytes(12));
        self::assertTrue(mkdir($tmp, 0700));
        try {
            $sandbox = new MarketplaceSandboxService(new NativeAppService($tmp . '/native'), $tmp . '/sessions', 'trial-only');
            $id = $sandbox->ensureBundledDemoInstalled($slug, $archive, $meta['shortName']);
            $rec = ['slug' => $slug, 'demo_enabled' => 1, 'demo_app_id' => $id, '_archivePath' => $archive, '_bundledSoftnPack' => true];
            $session = $sandbox->createSession($rec);
            self::assertSame('ready', $session['seedStatus']);
            $response = $sandbox->handleBackendRequest($rec, $session['token'], ['method' => 'GET', 'path' => '/api/bootstrap']);
            self::assertSame(200, $response['status']);
            self::assertTrue((bool) $response['body']['settings']['setup_completed']);
        } finally {
            $this->cleanup($tmp);
        }
    }

    public static function pilots(): array
    {
        return [['FL-111'], ['FL-113'], ['FL-115'], ['FL-116'], ['FL-117']];
    }

    public function testQuarryUsesItsAustralianSampleCurrencyWithoutMutatingThePackage(): void
    {
        $root = getenv('FORMLOGIC_QUARRY_FIXTURE');
        self::assertNotEmpty($root, 'Set FORMLOGIC_QUARRY_FIXTURE to a local project root containing FL-112/pack.');
        $slug = 'fl-112-quarry-weighbridge-dockets';
        $archive = $root . '/FL-112/pack/' . $slug . '.softn';
        self::assertFileExists($archive);
        $digest = hash_file('sha256', $archive);
        $tmp = sys_get_temp_dir() . '/fl-quarry-' . bin2hex(random_bytes(12));
        self::assertTrue(mkdir($tmp, 0700));
        try {
            $native = new NativeAppService($tmp . '/native');
            self::assertTrue($native->available(), 'Prepare the SoftN runtime before running this qualification.');
            $sandbox = new MarketplaceSandboxService($native, $tmp . '/sessions', 'quarry-demo-test');
            $demoId = $sandbox->ensureBundledDemoInstalled($slug, $archive, 'NSW Quarry');
            self::assertSame(SoftnPackCatalog::demoAppIdFor($slug, $archive), $demoId);
            $catalog = [
                'slug' => $slug, 'demo_enabled' => 1, 'demo_app_id' => $demoId,
                '_archivePath' => $archive, '_bundledSoftnPack' => true,
            ];
            $a = $sandbox->createSession($catalog);
            $b = $sandbox->createSession($catalog);
            self::assertNotSame($a['token'], $b['token']);
            self::assertSame('ready', $a['seedStatus']);
            $call = static function (string $path, array $session, string $method = 'GET') use ($sandbox, $catalog): mixed {
                $reply = $sandbox->handleBackendRequest($catalog, $session['token'], ['method' => $method, 'path' => '/api/' . $path]);
                self::assertSame(200, $reply['status'], $path);
                return $reply['body'];
            };
            $settings = $call('settings', $a)['settings'];
            self::assertSame('AUD', $settings['currency']);
            self::assertSame('DD/MM/YYYY', $settings['date_format']);
            self::assertSame('t', $settings['weight_unit']);
            $recon = $call('reconciliation', $a);
            $totals = $recon['totals'];
            self::assertSame(4, $totals['issued_dockets']);
            self::assertSame(1, $totals['voided_dockets']);
            self::assertSame(100000, $totals['net_kg']);
            self::assertSame(10000, $totals['voided_kg']);
            self::assertSame(441600, $totals['billed_subtotal_cents']);
            self::assertSame(485760, $totals['billed_total_cents']);
            foreach (['by_material' => [32000,68000], 'by_truck' => [18000,82000], 'by_account' => [18000,32000,50000]] as $group => $expected) {
                $actual = array_column($recon[$group], 'net_kg');
                sort($actual);
                self::assertSame($expected, $actual);
            }
            $csv = $call('export/reconciliation', $a);
            self::assertStringContainsString('AUD', $csv);
            self::assertStringNotContainsString('USD', $csv);
            $lines = preg_split('/\r?\n/', trim($csv));
            self::assertCount(6, $lines);
            $exportedCents = 0;
            foreach (array_slice($lines, 1) as $line) {
                $columns = str_getcsv($line, ',', '"', '');
                if ($columns[2] !== 'issued') continue;
                self::assertMatchesRegularExpression('/^\d+\.\d{2}$/', $columns[13]);
                $exportedCents += (int) str_replace('.', '', $columns[13]);
            }
            self::assertSame($totals['billed_total_cents'], $exportedCents);
            // The sample's orders are dated around today, and a docket cannot be older than its order.
            $ordered = array_column($call('orders', $b)['orders'], 'order_date', 'id')['demo_ord_1'];
            $ticket = $sandbox->handleBackendRequest($catalog, $sandbox->createSession($catalog)['token'], [
                'method' => 'POST', 'path' => '/api/dockets', 'headers' => ['idempotency-key' => 'quarry-demo-rounding'],
                'body' => ['order_id' => 'demo_ord_1', 'truck_id' => 'demo_trk_1', 'dispatch_date' => $ordered,
                    'gross_kg' => 14201, 'tare_kg' => 13200, 'reading_source' => 'manual_entry'],
            ]);
            self::assertSame(201, $ticket['status']);
            self::assertSame(1001, $ticket['body']['docket']['net_kg']);
            self::assertSame(4805, $ticket['body']['docket']['subtotal_cents']);
            self::assertSame(481, $ticket['body']['docket']['gst_cents']);
            self::assertSame(5286, $ticket['body']['docket']['total_cents']);
            $call('demo/reset', $a, 'POST');
            self::assertSame(0, $call('reconciliation', $a)['totals']['issued_dockets']);
            self::assertSame($totals, $call('reconciliation', $b)['totals']);
            $sandbox->resetSession($catalog, $a['token']);
            self::assertSame($totals, $call('reconciliation', $a)['totals']);
            self::assertSame($demoId, $sandbox->ensureBundledDemoInstalled($slug, $archive, 'NSW Quarry'));
            self::assertSame($digest, hash_file('sha256', $archive));
        } finally {
            $this->cleanup($tmp);
        }
    }

    private function cleanup(string $tmp): void
    {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $file) {
                if ($file->isLink() || !$file->isDir()) unlink($file->getPathname());
                else rmdir($file->getPathname());
            }
            rmdir($tmp);
    }
}
