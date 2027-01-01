<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Services\CataloguePresentation;
use FormLogic\Services\NativeAppService;
use FormLogic\Services\SoftnPackCatalog;
use PHPUnit\Framework\TestCase;

final class CataloguePresentationTest extends TestCase
{
    public function testEachReviewedAppHasItsOwnSelfContainedStyle(): void
    {
        $dir = dirname(__DIR__, 2) . '/resources/';
        $registry = json_decode((string) file_get_contents($dir . 'catalogue-appearance.json'), true, 8, JSON_THROW_ON_ERROR);
        $files = glob($dir . 'catalogue-styles/*.css') ?: [];
        self::assertCount(281, $files);
        $designs = [];
        foreach ($files as $file) {
            $slug = basename($file, '.css');
            self::assertArrayHasKey($slug, $registry);
            $css = (string) file_get_contents($file);
            self::assertDoesNotMatchRegularExpression('~</style|@import|url\\(\\s*+(?!["\\x27]?data:image/)~i', $css, $slug);
            $rules = preg_replace('~/\\*.*?\\*/|\\s+~s', '', str_replace($slug, '', $css));
            self::assertNotEmpty($rules);
            $signature = hash('sha256', (string) $rules);
            self::assertArrayNotHasKey($signature, $designs, $slug);
            $designs[$signature] = $slug;
        }
    }

    public function testOnlyReviewedHtmlGetsPresentationAndNewInstallsKeepTheirProject(): void
    {
        $env = $_ENV;
        try {
            $staged = getenv('FORMLOGIC_CATALOGUE_PROJECTS') ?: '';
            $_ENV['LOCAL_SOFTN_PACKS_DIR'] = '';
            $_ENV['PUBLISHED_SOFTN_PACKS_REVISION'] = '';
            $_ENV['PUBLISHED_SOFTN_PACKS_DIR'] = $staged;
            $catalogue = new SoftnPackCatalog();
            $entries = $catalogue->loadMeta();
            self::assertCount($staged === '' ? 29 : 500, $entries);
            $reviewed = CataloguePresentation::registry();
            foreach ($entries as $slug => $meta) {
                $project = NativeAppService::extractProjectFromArchive($meta['_archivePath']);
                $files = $project['files'];
                if (!isset($reviewed[$slug]) || CatalogueBrandTest::hasOwnDesign($slug, $files)) {
                    // Apps that bring their own design are installed as they were published.
                    self::assertSame($files, CataloguePresentation::decorate($slug, $files), $slug);
                    self::assertSame($project, $catalogue->buildInstallablePack($slug, 'softn_only')['apps'][0]['nativeProject'], $slug);
                    continue;
                }
                $styled = CataloguePresentation::decorate($slug, $files);
                self::assertStringContainsString('data-fl-guest=', $styled['index.html'], $slug);
                self::assertStringContainsString('data-fl-app="' . $slug . '"', $styled['index.html']);
                $stylePath = dirname(__DIR__, 2) . '/resources/catalogue-styles/' . $slug . '.css';
                self::assertStringContainsString((string) file_get_contents($stylePath), $styled['index.html'], $slug);
                self::assertStringContainsString('<style media="screen">', $styled['index.html'], $slug);
                if (str_contains($styled['index.html'], 'data-fl-guest="standard"')) {
                    self::assertStringContainsString('--catalogue-icon:url(', $styled['index.html'], $slug);
                }
                self::assertSame($styled, CataloguePresentation::decorate($slug, $styled));
                self::assertSame($files, CataloguePresentation::decorate('not-reviewed', $files));
                $custom = $files;
                $custom['index.html'] .= '<!-- Saved local change -->';
                self::assertSame($custom, CataloguePresentation::decorate($slug, $custom));
                $changed = $files;
                $changed[isset($files['kit/base.css']) ? 'kit/base.css' : 'app.css'] .= '/* custom */';
                self::assertSame($changed, CataloguePresentation::decorate($slug, $changed));
                $install = $catalogue->buildInstallablePack($slug, 'softn_only');
                $installed = $install['apps'][0]['nativeProject'];
                NativeAppService::validateProject($installed);
                self::assertSame($styled, $installed['files'], $slug);
                $installed['files']['index.html'] = $files['index.html'];
                self::assertSame($project, $installed, $slug);
            }
        } finally {
            $_ENV = $env;
        }
    }
}
