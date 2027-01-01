<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Services\AppService;
use FormLogic\Services\CatalogueBrand;
use FormLogic\Services\CataloguePresentation;
use FormLogic\Services\NativeAppService;
use FormLogic\Services\SoftnPackCatalog;
use PHPUnit\Framework\TestCase;

final class CatalogueBrandTest extends TestCase
{
    public static function png(int $size = 128): string
    {
        $chunk = static fn (string $name, string $raw): string =>
            pack('N', strlen($raw)) . $name . $raw . pack('N', crc32($name . $raw));
        $data = str_repeat("\0" . str_repeat("\x56\x43\xcc", $size), $size);
        $png = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $size, $size, 8, 2, 0, 0, 0))
            . $chunk('IDAT', (string) gzcompress($data)) . $chunk('IEND', '');
        return 'data:image/png;base64,' . base64_encode($png);
    }

    public function testAppSettingsKeepOnlyValidatedBrandInputs(): void
    {
        $logo = self::png();
        $app = (new \ReflectionClass(AppService::class))->newInstanceWithoutConstructor();
        $sanitize = new \ReflectionMethod(AppService::class, 'sanitizeAppSettings');
        $brand = ['primary' => '#abc321', 'secondary' => '#cde445', 'logo' => $logo];
        $out = $sanitize->invoke($app, ['softnApp' => true, 'softnBrand' => $brand + ['untrusted' => 'no']]);
        self::assertSame($brand, $out['softnBrand']);
        self::assertTrue($out['softnApp']);
        self::assertArrayNotHasKey('softnBrand', $sanitize->invoke($app, ['softnBrand' => []]));
        self::assertSame([], CatalogueBrand::sanitize(['primary' => '#aabbcc;', 'secondary' => '#aaaaaa']));
        self::assertSame([], CatalogueBrand::sanitize(['primary' => '#ffaa00']));
        foreach (['https://example.invalid/a.png', 'data:image/svg+xml,<svg/>', 'data:image/png;base64,abcd',
                  $logo . '"></style>', self::png(64), str_repeat('a', 100001)] as $invalid) {
            self::assertSame([], CatalogueBrand::sanitize(['logo' => $invalid]));
        }
        self::assertSame(['logo' => $logo], CatalogueBrand::sanitize(['logo' => $logo]));
    }

    public function testAllPalettesMatchTheCatalogueAndHaveThreeDistinctChoices(): void
    {
        $table = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/catalogue-palettes.json'), true, 8, JSON_THROW_ON_ERROR);
        self::assertSame(array_keys(CataloguePresentation::registry()), array_keys($table));
        foreach ($table as $slug => $design) {
            self::assertCount(3, array_unique(array_column($design['choices'], 'name')), $slug);
            self::assertCount(3, array_unique(array_column($design['choices'], 'primary')), $slug);
            foreach ([$design, ...$design['choices']] as $scheme) {
                self::assertSame(2, count(CatalogueBrand::sanitize($scheme)), $slug);
            }
        }
    }

    /** The published page is one that brings its own design, not an earlier version that FormLogic styles. */
    public static function hasOwnDesign(string $slug, array $files): bool
    {
        $entry = CataloguePresentation::designs()[$slug] ?? null;
        return $entry !== null && isset($files['app.css'])
            && hash('sha256', str_replace("\r\n", "\n", $files['index.html'] . "\0" . $files['app.css'])) === $entry['sha256'];
    }

    public function testAppsWithTheirOwnDesignOnlyTakeTheColoursAndLogo(): void
    {
        $designs = CataloguePresentation::designs();
        self::assertNotEmpty($designs);
        $brand = ['primary' => '#ffFFff', 'secondary' => '#141418', 'logo' => self::png()];
        $apps = dirname(__DIR__, 4) . '/catalogue/apps/';
        $bundled = dirname(__DIR__, 2) . '/resources/softn-packs';
        $folders = ['dog-walking' => 'DogWalking', 'food-orders' => 'FoodOrders'];
        foreach ($designs as $slug => $design) {
            $folder = $folders[$slug] ?? strtoupper(substr($slug, 0, 6));
            $bare = NativeAppService::clientFiles(NativeAppService::extractProjectFromArchive(
                str_ends_with($slug, '-softn') ? "$bundled/$slug/$slug.softn" : "$apps$folder/pack/$slug.softn"
            ));
            self::assertTrue(self::hasOwnDesign($slug, $bare), "$slug is not the version catalogue-designs.json lists");
            self::assertCount(3, array_unique(array_column($design['choices'], 'primary')), $slug);
            foreach ([$design, ...$design['choices']] as $scheme) {
                self::assertCount(2, CatalogueBrand::sanitize($scheme), $slug);
            }

            // Shown and installed as published, whatever styles an earlier version had here.
            self::assertSame($bare, CataloguePresentation::decorate($slug, $bare), $slug);
            self::assertSame($slug, CatalogueBrand::options($bare)['slug'] ?? null, $slug);
            self::assertSame($design['choices'], CatalogueBrand::options($bare)['choices'], $slug);

            $themed = CatalogueBrand::render($bare, $brand);
            self::assertStringContainsString('<html data-fl-brand data-fl-logo data-fl-app="' . $slug . '"', $themed['index.html'], $slug);
            self::assertStringContainsString('--brand-primary:#ffffff;', $themed['index.html']);
            self::assertStringContainsString('--brand-on:#000000;', $themed['index.html']);
            self::assertStringContainsString($brand['logo'], $themed['index.html']);
            self::assertStringContainsString('.app-mark', $themed['index.html']);
            self::assertStringNotContainsString('data-fl-guest=', $themed['index.html']);
            $themed['index.html'] = $bare['index.html'];
            self::assertSame($bare, $themed, $slug);
            self::assertSame($bare, CatalogueBrand::render($bare, null));

            $preview = CatalogueBrand::preview($slug, $bare);
            self::assertStringContainsString('fl-demo:design', $preview['index.html'], $slug);
            self::assertStringContainsString('data-fl-app="' . $slug . '"', $preview['index.html']);
            self::assertSame($bare, CatalogueBrand::preview('other-app', $bare));

            $custom = $bare;
            $custom['index.html'] .= '<!-- owner change -->';
            self::assertNull(CatalogueBrand::options($custom));
            self::assertSame($custom, CatalogueBrand::render($custom, $brand));
            self::assertSame($custom, CatalogueBrand::preview($slug, $custom));
        }
    }

    public function testNativeRuntimeHonoursBrandWithoutChangingSourcesOrAnotherInstallation(): void
    {
        $env = $_ENV;
        $staged = getenv('FORMLOGIC_CATALOGUE_PROJECTS') ?: '';
        try {
            $_ENV['LOCAL_SOFTN_PACKS_DIR'] = '';
            $_ENV['PUBLISHED_SOFTN_PACKS_REVISION'] = '';
            $_ENV['PUBLISHED_SOFTN_PACKS_DIR'] = $staged;
            $entries = (new SoftnPackCatalog())->loadMeta();
            self::assertCount($staged ? 500 : 29, $entries);
            $brand = ['primary' => '#ffFFff', 'secondary' => '#141418', 'logo' => self::png()];
            foreach ($entries as $slug => $meta) {
                $project = NativeAppService::extractProjectFromArchive($meta['_archivePath']);
                $bare = NativeAppService::clientFiles($project);
                if (self::hasOwnDesign($slug, $bare)) {
                    continue; // testAppsWithTheirOwnDesignOnlyTakeTheColoursAndLogo
                }
                if (!isset(CataloguePresentation::registry()[$slug])) {
                    // No reviewed palette: the app is shown as published, and its owner is offered no colours.
                    self::assertNull(CatalogueBrand::options($bare), $slug);
                    self::assertSame($bare, CatalogueBrand::preview($slug, $bare), $slug);
                    self::assertSame($bare, CatalogueBrand::render($bare, $brand), $slug);
                    continue;
                }
                $installed = CataloguePresentation::decorate($slug, $bare);
                $preview = CatalogueBrand::preview($slug, $bare);
                self::assertStringContainsString('fl-demo:design', $preview['index.html']);
                self::assertStringNotContainsString('fl-demo:design', $installed['index.html']);
                self::assertSame($bare, CatalogueBrand::preview('other-app', $bare));
                $earlier = $installed;
                $earlier['index.html'] = str_replace(' data-fl-app="' . $slug . '"', '', $earlier['index.html']);
                foreach ([$bare, $earlier, $installed] as $source) {
                    self::assertSame($slug, CatalogueBrand::options($source)['slug'] ?? null, $slug);
                    $themed = CatalogueBrand::render($source, $brand);
                    $html = $themed['index.html'];
                    self::assertStringContainsString('data-fl-brand data-fl-logo', $html, $slug);
                    self::assertStringContainsString('--brand-on:#000000;', $html);
                    self::assertStringContainsString('--brand-on-secondary:#ffffff;', $html);
                    self::assertStringContainsString($brand['logo'], $html);
                    self::assertStringContainsString('data-fl-app="' . $slug . '"', $html);
                    self::assertSame($source, CatalogueBrand::render($source, null));
                    $themed['index.html'] = $source['index.html'];
                    self::assertSame($source, $themed);
                }
                $logoOnly = CatalogueBrand::render($installed, ['logo' => $brand['logo']]);
                self::assertStringContainsString('<html data-fl-logo data-fl-guest=', $logoOnly['index.html']);
                $custom = $installed;
                $custom['index.html'] .= '<!-- owner change -->';
                self::assertNull(CatalogueBrand::options($custom));
                self::assertSame($custom, CatalogueBrand::preview($slug, $custom));
                self::assertSame($custom, CatalogueBrand::render($custom, $brand));
            }
        } finally {
            $_ENV = $env;
        }
    }
}
