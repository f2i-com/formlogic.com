<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Services\CatalogueDiscovery;
use FormLogic\Services\IndustryDirectory;
use FormLogic\Services\SoftnPackCatalog;
use PHPUnit\Framework\TestCase;

final class CatalogueDiscoveryTest extends TestCase
{
    public function testLiteralAliasAndUnicodeSearch(): void
    {
        $row = [
            'slug' => 'fl-112-example', 'name' => 'Registre Éléphant 100%_!',
            'description' => 'Weighbridge', 'category' => 'Mining, quarrying & heavy industry', 'tags' => ['München'],
        ];
        foreach (['FL-112', 'ÉLÉPHANT', 'MÜNCHEN', 'Weigh   ticket', 'docket', 'QUARRYING &   heavy', '100%_!', '', "\t "] as $q) {
            self::assertTrue(CatalogueDiscovery::matches($row, ['search' => $q]), $q);
        }
        foreach (['%___', 'unlisted', 'weigh ticket!', '0_0', 'Münch.en'] as $q) {
            self::assertFalse(CatalogueDiscovery::matches($row, ['search' => $q]), $q);
        }
        self::assertFalse(CatalogueDiscovery::matches($row, ['search' => 'docket', 'pricing' => 'paid']));
    }

    public function testStableOrderingWithUnavailableAndRealMetrics(): void
    {
        $items = [];
        foreach (['z' => 'Alice', 'd' => 'ALICE', 'x' => 'Bravo', 'b' => 'Élodie'] as $slug => $name) {
            $items[] = ['slug' => $slug, 'name' => $name, 'featured' => $slug === 'x',
                'createdAt' => '', 'downloadCount' => 0, 'ratingCount' => 0, 'avgRating' => 0];
        }
        foreach (['popular', 'top_rated', 'newest'] as $sort) {
            $result = CatalogueDiscovery::page(array_reverse($items), $sort, 0, 4);
            self::assertSame('curated', $result['order']);
            self::assertSame(['x', 'd', 'z', 'b'], array_column($result['items'], 'slug'));
        }
        $items[3]['createdAt'] = CatalogueDiscovery::publishedAt('2025-04-05T01:02:03Z');
        self::assertSame('2025-04-05 01:02:03', $items[3]['createdAt']);
        self::assertSame('', CatalogueDiscovery::publishedAt('2025-02-31T01:02:03Z'));
        self::assertSame('b', CatalogueDiscovery::page($items, 'newest', 0, 1)['items'][0]['slug']);
        $items[1]['ratingCount'] = 1;
        $items[1]['avgRating'] = 4.75;
        self::assertSame('d', CatalogueDiscovery::page($items, 'top_rated', 0, 1)['items'][0]['slug']);
    }

    public function testImmutableRevisionPublishRemovalRollbackAndTampering(): void
    {
        $root = sys_get_temp_dir() . '/fl-index-' . bin2hex(random_bytes(6));
        $env = $_ENV;
        try {
            $_ENV['LOCAL_SOFTN_PACKS_DIR'] = '';
            $pins = [];
            foreach (['first', 'second'] as $version) {
                foreach (['old-listing', 'property-maintenance-softn', 'hidden', 'property-maintenance'] as $slug) {
                    $dir = "$root/$version/$slug/pack";
                    mkdir($dir, 0700, true);
                    file_put_contents($dir . '/pack.json', json_encode([
                        'slug' => $slug, 'name' => $version, 'formatVersion' => 1, 'itemType' => 'softn_app',
                        'visibility' => $slug === 'hidden' || ($slug === 'old-listing' && $version === 'second') ? 'private' : 'public',
                    ], JSON_THROW_ON_ERROR));
                    file_put_contents($dir . '/install.json', '{}');
                    file_put_contents($dir . '/' . $slug . '.softn', 'fixture');
                }
                $pins[$version] = SoftnPackCatalog::indexRevision("$root/$version");
            }
            foreach (['first', 'second', 'first'] as $version) {
                $_ENV['PUBLISHED_SOFTN_PACKS_DIR'] = "$root/$version";
                $_ENV['PUBLISHED_SOFTN_PACKS_REVISION'] = $pins[$version];
                $catalogue = new SoftnPackCatalog();
                $listing = $catalogue->loadMeta();
                self::assertArrayNotHasKey('hidden', $listing);
                self::assertArrayNotHasKey('property-maintenance', $listing);
                self::assertFalse($listing['property-maintenance-softn']['_published']);
                self::assertSame($version === 'first', isset($listing['old-listing']['_indexed']));
                self::assertSame($version === 'first', (bool) $catalogue->getMeta('old-listing'));
            }
            unlink("$root/first/old-listing/pack/install.json");
            self::assertNull($catalogue->getMeta('old-listing'));
            $_ENV['PUBLISHED_SOFTN_PACKS_REVISION'] = $pins['second'];
            self::assertArrayNotHasKey('old-listing', $catalogue->loadMeta());
            file_put_contents("$root/first/.formlogic-index.json", '{}');
            $_ENV['PUBLISHED_SOFTN_PACKS_REVISION'] = $pins['first'];
            self::assertArrayNotHasKey('old-listing', $catalogue->loadMeta());
        } finally {
            $_ENV = $env;
            if (is_dir($root)) {
                $tree = new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS);
                foreach (new \RecursiveIteratorIterator($tree, \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                    if ($entry->isDir()) rmdir($entry->getPathname());
                    else unlink($entry->getPathname());
                }
                rmdir($root);
            }
        }
    }

    public function testOnlyPublishedExplicitProfilesAndUsableIndustriesAreListed(): void
    {
        $root = sys_get_temp_dir() . '/fl-discovery-' . bin2hex(random_bytes(6));
        $env = $_ENV;
        try {
            foreach ([
                'fl-112-quarry-weighbridge-dockets' => ['readiness' => 'ready'],
                'fl-111-mine-shift-handover' => ['visibility' => 'private'],
                'fl-113-mining-component-rebuilds' => ['sourceVisibility' => 'private'],
                'fl-117-heavy-equipment-standby' => ['status' => 'draft'],
                'dog-walking' => ['demoEnabled' => false],
                'food-orders' => [],
                'renamed-new-pack' => ['catalogVersion' => 3, 'readiness' => 'ready'],
            ] as $slug => $fields) {
                $dir = $root . '/' . $slug . '/pack';
                mkdir($dir, 0700, true);
                file_put_contents($dir . '/pack.json', json_encode($fields + [
                    'catalogVersion' => 2, 'slug' => $slug, 'name' => 'New name', 'formatVersion' => 1,
                    'itemType' => 'softn_app', 'tags' => ['turnkey'], 'trustLevel' => 'official',
                    'publishedAt' => '2026-01-01T11:22:33Z',
                ], JSON_THROW_ON_ERROR));
                file_put_contents($dir . '/install.json', '{}');
                file_put_contents($dir . '/' . $slug . '.softn', 'fixture');
            }
            $_ENV['PUBLISHED_SOFTN_PACKS_DIR'] = $root;
            $_ENV['LOCAL_SOFTN_PACKS_DIR'] = '';
            $catalogue = new SoftnPackCatalog();
            $packs = $catalogue->loadMeta();
            $directory = IndustryDirectory::browse('mining', $catalogue);
            self::assertCount(1, $directory['selected']['apps']);
            $quarry = $directory['selected']['apps'][0];
            self::assertSame('fl-112-quarry-weighbridge-dockets', $quarry['slug']);
            self::assertSame('published', $quarry['origin']);
            self::assertSame('ready', $quarry['readiness']);
            self::assertSame('community', $quarry['trustLevel']);
            self::assertSame('2026-01-01 11:22:33', $quarry['createdAt']);
            self::assertCount(3, $quarry['task']['outputs']);
            self::assertContains('turnkey', $quarry['tags']);
            foreach (['dog-walking' => 'booking', 'food-orders' => 'order', 'renamed-new-pack' => null] as $slug => $mode) {
                $summary = SoftnPackCatalog::summary($packs[$slug]);
                self::assertNotContains('turnkey', $summary['tags']);
                self::assertSame('unverified', $summary['readiness']);
                self::assertSame($mode, $summary['receptionistMode']);
            }
            self::assertNull(IndustryDirectory::browse('unknown', $catalogue));
            $seo = IndustryDirectory::seo($directory, 'https://operator.example', true);
            self::assertStringContainsString('/packs/fl-112-quarry-weighbridge-dockets', $seo['snapshotHtml']);
            self::assertStringNotContainsString('fl-111', $seo['snapshotHtml']);
            self::assertFalse(IndustryDirectory::seo($directory, 'https://operator.example', false)['indexable']);
            $_ENV['PUBLISHED_SOFTN_PACKS_DIR'] = '';
            self::assertNull(IndustryDirectory::browse('mining'));
        } finally {
            $_ENV = $env;
            foreach (glob($root . '/*/pack') ?: [] as $dir) {
                foreach (glob($dir . '/*') ?: [] as $file) unlink($file);
                rmdir($dir);
                rmdir(dirname($dir));
            }
            if (is_dir($root)) rmdir($root);
        }
    }
}
