<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Services\SoftnPackCatalog;
use PHPUnit\Framework\TestCase;

final class LocalSoftnPackCatalogTest extends TestCase
{
    private string $root;
    private array $env;
    private array $server;

    protected function setUp(): void
    {
        $this->env = $_ENV;
        $this->server = $_SERVER;
        $this->root = sys_get_temp_dir() . '/fl-local-catalog-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        $_ENV['APP_ENV'] = 'development';
        $_ENV['LOCAL_SOFTN_PACKS_DIR'] = $this->root;
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_X_REAL_IP'], $_SERVER['HTTP_FORWARDED']);
    }

    protected function tearDown(): void
    {
        $_ENV = $this->env;
        $_SERVER = $this->server;
        foreach (glob($this->root . '/*/pack') as $dir) {
            foreach (glob($dir . '/*') as $file) {
                unlink($file);
            }
            rmdir($dir);
            rmdir(dirname($dir));
        }
        rmdir($this->root);
    }

    private function project(string $id, string $slug, array $overrides = []): string
    {
        $dir = "$this->root/$id/pack";
        mkdir($dir, 0700, true);
        file_put_contents("$dir/pack.json", json_encode([
            'slug' => $slug, 'name' => "$id full name", 'shortName' => $id,
            'catalogueId' => $id, 'formatVersion' => 1, 'itemType' => 'softn_app',
            'tags' => ['walks'], 'currency' => 'AUD', ...$overrides,
        ], JSON_THROW_ON_ERROR));
        file_put_contents("$dir/install.json", '{}');
        file_put_contents("$dir/$slug.softn", 'first revision');
        return "$dir/$slug.softn";
    }

    public function testDevelopmentProjectsAreDiscoverableButNeverOfficialOrPartOfReleaseScans(): void
    {
        $archive = $this->project('DogWalking', 'dog-walking');
        $catalog = new SoftnPackCatalog();
        $summary = SoftnPackCatalog::summary($catalog->getMeta('dog-walking'));
        self::assertSame('DogWalking', $summary['name']);
        self::assertSame(['walks', 'turnkey'], $summary['tags']);
        self::assertSame('AUD', $summary['currency']);
        self::assertSame('private', $summary['trustLevel']);
        self::assertFalse($summary['official']);
        self::assertArrayNotHasKey('_archivePath', $summary);
        self::assertSame(realpath($archive), realpath($catalog->archivePath('dog-walking')));
        $first = $catalog->asDemoCatalogRecord('dog-walking')['demo_app_id'];
        file_put_contents($archive, 'second revision');
        self::assertNotSame($first, $catalog->asDemoCatalogRecord('dog-walking')['demo_app_id']);
        $release = new SoftnPackCatalog(dirname(__DIR__, 2) . '/resources/softn-packs');
        self::assertNull($release->getMeta('dog-walking'));
    }

    public function testOnlyRecognisedLocalPreviewFilesAreAvailable(): void
    {
        $dir = dirname($this->project('DogWalking', 'dog-walking'));
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
        file_put_contents("$dir/preview-desktop.png", $png);
        $catalog = new SoftnPackCatalog();
        $summary = SoftnPackCatalog::summary($catalog->getMeta('dog-walking'));
        self::assertSame('/api/packs/catalog/dog-walking/download?format=preview&view=desktop', $summary['screenshot']);
        self::assertSame(['bytes' => $png, 'mime' => 'image/png'], $catalog->localPreview('dog-walking', 'desktop'));
        self::assertNull($catalog->localPreview('dog-walking', 'mobile'));
        self::assertNull($catalog->localPreview('dog-walking', '../install.json'));
        file_put_contents("$dir/preview-desktop.png", '<html>not an image</html>');
        self::assertNull($catalog->localPreview('dog-walking', 'desktop'));
        $_ENV['APP_ENV'] = 'production';
        self::assertNull((new SoftnPackCatalog())->localPreview('dog-walking', 'desktop'));
    }

    /** A new version of an app is another build: its name has to be looked at again. */
    public function testNoAppOfTheRepositorysCatalogueIsShownWithItsCode(): void
    {
        $_ENV['APP_ENV'] = 'production';
        $_ENV['PUBLISHED_SOFTN_PACKS_DIR'] = $root = dirname(__DIR__, 4) . '/catalogue/apps';
        $_ENV['PUBLISHED_SOFTN_PACKS_REVISION'] = hash_file('sha256', $root . '/.formlogic-index.json');
        try {
            $shown = array_map(SoftnPackCatalog::listing(...), (new SoftnPackCatalog())->loadMeta());
            self::assertGreaterThan(471, count($shown));
            $coded = array_filter($shown, static fn(array $row): bool => preg_match('/^FL-\d+/i', $row['name']) === 1);
            self::assertSame([], array_keys($coded));
        } finally {
            unset($_ENV['PUBLISHED_SOFTN_PACKS_DIR'], $_ENV['PUBLISHED_SOFTN_PACKS_REVISION']);
        }
    }

    public function testPublishedPilotPresentationSurvivesIndexingWithoutChangingInstallerMetadata(): void
    {
        $slug = 'fl-001-equipment-hire';
        $title = 'Equipment Hire & Rental Management';
        $generated = 'FL-001 · ' . $title;
        $archive = $this->project('FL-001', $slug, [
            'shortName' => $generated, 'version' => '1.2.0',
            'softnArchiveSha256' => 'e046038be4a3263de7b83a59ec12307da3e6a26508eac6571b6e9dfae4e55111',
            'tags' => ['fl-001', 'FL-001', 'tool rental', 'plant hire', 'softn', 'sqlite', 'shared-database'],
        ]);
        $local = new SoftnPackCatalog();
        self::assertSame($generated, SoftnPackCatalog::listing($local->getMeta($slug))['name']);
        $_ENV['APP_ENV'] = 'production';
        $_ENV['PUBLISHED_SOFTN_PACKS_DIR'] = $this->root;
        $_ENV['PUBLISHED_SOFTN_PACKS_REVISION'] = SoftnPackCatalog::indexRevision($this->root);
        try {
            $catalog = new SoftnPackCatalog();
            $indexed = $catalog->loadMeta()[$slug];
            self::assertTrue($indexed['_indexed']);
            self::assertSame($generated, $indexed['shortName']);
            $row = SoftnPackCatalog::listing($indexed);
            self::assertTrue($row['featured']);
            self::assertSame($title, $row['name']);
            self::assertContains('tool rental', $row['tags']);
            self::assertContains('plant hire', $row['tags']);
            self::assertSame([], array_intersect(['fl-001','FL-001','sqlite','softn','shared-database'], $row['tags']));
            $raw = $catalog->getMeta($slug, true);
            self::assertSame($generated, $raw['shortName']);
            self::assertContains('sqlite', $raw['tags']);
            self::assertArrayNotHasKey('featured', $raw);
            $detail = SoftnPackCatalog::summary($raw, true);
            self::assertSame($title, $detail['name']);
            self::assertSame($title, $detail['appNames'][0]);
            self::assertSame($row['tags'], $detail['tags']);
            self::assertSame($title, $catalog->asDemoCatalogRecord($slug)['name']);
            self::assertSame('first revision', file_get_contents($archive));
            foreach ([['slug'=>'fl-001-alternate'], ['version'=>'1.1.1'], ['softnArchiveSha256'=>str_repeat('0',64)],
                       ['shortName'=>'Custom hire']] as $override) {
                $other = SoftnPackCatalog::listing($override + $raw);
                self::assertSame($override['shortName'] ?? $generated, $other['name']);
                self::assertContains('sqlite', $other['tags']);
                self::assertFalse($other['featured']);
            }
            self::assertFalse(SoftnPackCatalog::listing(['featured'=>false] + $raw)['featured']);
        } finally {
            unlink($this->root . '/.formlogic-index.json');
        }
    }

    public function testLocalCacheIsExcludedForProductionMissingConfigurationAndRemoteRequests(): void
    {
        $this->project('FL-001', 'fl-001-hire');
        self::assertNotNull((new SoftnPackCatalog())->getMeta('fl-001-hire'));
        $_SERVER['REMOTE_ADDR'] = '192.0.2.45';
        self::assertNull((new SoftnPackCatalog())->getMeta('fl-001-hire'));
        $_SERVER['REMOTE_ADDR'] = '::1';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '192.0.2.45';
        self::assertNull((new SoftnPackCatalog())->getMeta('fl-001-hire'));
        unset($_SERVER['HTTP_X_FORWARDED_FOR']);
        $_ENV['APP_ENV'] = 'production';
        self::assertNull((new SoftnPackCatalog())->getMeta('fl-001-hire'));
        $_ENV['APP_ENV'] = 'development';
        $_ENV['LOCAL_SOFTN_PACKS_DIR'] = '';
        self::assertNull((new SoftnPackCatalog())->getMeta('fl-001-hire'));
    }

    public function testPublishedProjectsAreExplicitAndNeverReplaceBundledOrFormPacks(): void
    {
        $_ENV['APP_ENV'] = 'production';
        $_SERVER['REMOTE_ADDR'] = '192.0.2.45';
        $path = $this->project('Walks', 'walks');
        $this->project('B', 'property-maintenance-softn');
        $this->project('C', 'property-maintenance');
        $_ENV['PUBLISHED_SOFTN_PACKS_DIR'] = './relative';
        self::assertNull((new SoftnPackCatalog())->getMeta('walks'));
        $_ENV['PUBLISHED_SOFTN_PACKS_DIR'] = $this->root;
        $catalog = new SoftnPackCatalog();
        $card = SoftnPackCatalog::summary($catalog->getMeta('walks'));
        self::assertSame('Server catalogue', $card['publisherName']);
        self::assertFalse($card['official']);
        self::assertContains('turnkey', $card['tags']);
        self::assertSame('community', $card['trustLevel']);
        self::assertNull($catalog->getMeta('property-maintenance'));
        self::assertTrue(SoftnPackCatalog::summary($catalog->getMeta('property-maintenance-softn'))['official']);
        $before = $catalog->asDemoCatalogRecord('walks')['demo_app_id'];
        file_put_contents($path, 'updated');
        self::assertNotSame($before, $catalog->asDemoCatalogRecord('walks')['demo_app_id']);
        self::assertNull((new SoftnPackCatalog(dirname(__DIR__, 2) . '/resources/softn-packs'))->getMeta('walks'));
        unset($_ENV['PUBLISHED_SOFTN_PACKS_DIR']);
        self::assertNull((new SoftnPackCatalog())->getMeta('walks'));
    }

    public function testBrokenProjectsAndCollisionsNeverReplaceBundledPacks(): void
    {
        $this->project('A', 'property-maintenance-softn');
        $this->project('B', 'property-maintenance');
        $this->project('C', 'broken-project', ['softnArchive' => '../broken-project.softn']);
        $this->project('D', 'missing-archive');
        unlink($this->root . '/D/pack/missing-archive.softn');
        $catalog = new SoftnPackCatalog();
        self::assertTrue(SoftnPackCatalog::summary($catalog->getMeta('property-maintenance-softn'))['official']);
        self::assertNull($catalog->getMeta('property-maintenance'));
        self::assertNull($catalog->getMeta('broken-project'));
        self::assertNull($catalog->getMeta('missing-archive'));
    }
}
