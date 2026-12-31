<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Controllers\PackCatalogController;
use FormLogic\Database\MySQLConnection;
use FormLogic\Services\CatalogueDiscovery;
use FormLogic\Services\IndustryDirectory;
use FormLogic\Services\PackCatalogService;
use FormLogic\Services\PackFileService;
use FormLogic\Services\SoftnPackCatalog;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/** Set FORMLOGIC_CATALOGUE_PROJECTS to a staged release to include the 471 external projects. */
final class CatalogueCoverageTest extends TestCase
{
    private array $env;
    private int $expected;

    protected function setUp(): void
    {
        $this->env = $_ENV;
        $staged = getenv('FORMLOGIC_CATALOGUE_PROJECTS') ?: '';
        $_ENV['LOCAL_SOFTN_PACKS_DIR'] = '';
        $_ENV['SOFTN_CATALOG_ONLY'] = 'false';
        $_ENV['PUBLISHED_SOFTN_PACKS_REVISION'] = '';
        $_ENV['PUBLISHED_SOFTN_PACKS_DIR'] = $staged;
        $this->expected = $staged === '' ? 29 : 500;
    }

    protected function tearDown(): void
    {
        $_ENV = $this->env;
    }

    public function testReviewedSlugsAndIndustryListsAreOneToOne(): void
    {
        $dir = dirname(__DIR__, 2) . '/resources/';
        $guides = json_decode((string)file_get_contents($dir . 'catalogue-industries.json'), true, 16, JSON_THROW_ON_ERROR);
        $terms = json_decode((string)file_get_contents($dir . 'catalogue-search.json'), true, 8, JSON_THROW_ON_ERROR);
        // The suites are reviewed against these 281; apps added since are in a file of their own.
        self::assertCount(281, $terms);
        self::assertSame(281, array_sum(array_map(static fn(array $group): int => count($group['listings']), $guides)));
        $added = json_decode((string)file_get_contents($dir . 'catalogue-additions.json'), true, 8, JSON_THROW_ON_ERROR);
        self::assertSame([], array_diff_key($added, $guides), 'an addition names an industry there is no guide for');
        foreach ($added as $key => $apps) {
            array_push($guides[$key]['listings'], ...array_keys($apps));
            self::assertSame([], array_intersect_key($apps, $terms));
            $terms += $apps;
        }
        self::assertCount(25, $guides);
        self::assertCount(25, array_unique(array_column($guides, 'category')));
        $seen = [];
        foreach ($guides as $key => $group) {
            self::assertNotSame('Business apps', $group['category']);
            foreach ($group['listings'] as $slug) {
                self::assertArrayNotHasKey($slug, $seen);
                $seen[$slug] = true;
                $guide = IndustryDirectory::listing($slug);
                self::assertSame($key, $guide['industry']['slug']);
                self::assertSame($group['category'], $guide['category']);
                self::assertNotEmpty($guide['tags']);
                self::assertSame($terms[$slug], array_values(array_unique($guide['tags'])));
                self::assertNotContains('turnkey', $guide['tags']);
            }
        }
        self::assertCount(500, $seen);
        self::assertSame([], array_diff_key($terms, $seen));
        self::assertSame([], IndustryDirectory::listing('unreviewed-catalogue-pack'));
    }

    public function testVisibleGalleryMatchesTheGuidesAndSearchFilters(): void
    {
        $catalogue = new SoftnPackCatalog();
        $entries = $catalogue->loadMeta();
        self::assertCount($this->expected, $entries);
        $added = array_merge(...array_values(json_decode((string)file_get_contents(
            dirname(__DIR__, 2) . '/resources/catalogue-additions.json'), true, 8, JSON_THROW_ON_ERROR)));
        $groups = IndustryDirectory::browse(null, $catalogue)['groups'];
        self::assertSame($this->expected, array_sum(array_column($groups, 'count')));
        foreach ($entries as $slug => $meta) {
            $listing = SoftnPackCatalog::listing($meta);
            $summary = SoftnPackCatalog::summary($meta);
            // Six pilot archives carry generated labels in their name and tags, and the listing leaves them out.
            $pilot = preg_match('/^(FL-\d{3}) · (.+)$/u', $meta['shortName'], $label) === 1;
            self::assertSame($pilot ? $label[2] : $meta['shortName'], $listing['name'], $slug);
            $generated = $pilot ? [$label[1], strtolower($label[1]), 'softn', 'sqlite', 'shared-database'] : [];
            self::assertNotSame('Business apps', $listing['category'], $slug);
            // An added app is filed under the industry it was put in, whatever its own manifest calls it.
            if (!empty($meta['_published']) && !isset($added[$slug])) self::assertSame($meta['category'], $listing['category'], $slug);
            self::assertSame($listing['industry'], $summary['industry']);
            self::assertSame($listing['tags'], $summary['tags']);
            self::assertSame($listing['category'], $summary['category']);
            self::assertNotEmpty($listing['tags']);
            self::assertSame([], array_diff($meta['tags'], $listing['tags'], $generated), $slug);
            self::assertTrue(CatalogueDiscovery::matches($listing, [
                'industry' => $listing['industry']['slug'], 'category' => $listing['category'],
                'search' => IndustryDirectory::listing($slug)['tags'][0],
            ]), $slug);
        }
        $salon = SoftnPackCatalog::listing($entries['salon-beauty-studio-softn']);
        foreach (['hairdressing', 'HAIRDRESSER', 'stylist appointments', 'hair salon', 'SALON  hairdressing', 'beauty salon'] as $query) {
            self::assertTrue(CatalogueDiscovery::matches($salon, ['search' => $query]), $query);
        }
        self::assertFalse(CatalogueDiscovery::matches($salon, ['industry' => 'trades']));
        self::assertFalse(CatalogueDiscovery::matches($salon, ['search' => 'hairdressing forklifts']));
        self::assertTrue(CatalogueDiscovery::matches($salon, ['category' => 'Business apps']));
        self::assertFalse(CatalogueDiscovery::matches(['name' => 'Wheelchair', 'slug' => 'chair'], ['search' => 'hair']));
    }

    public function testPublicControllerFacetsAndFiltersUseTheSameListings(): void
    {
        // No customer database or data is needed to exercise the filesystem catalogue.
        $db = new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE users(id, name, email);
            CREATE TABLE pack_catalog(id,slug,name,description,category,tags,visibility,status,item_type,publisher_id,
                trust_level,price_cents,billing_model,compatible_with,download_count,featured,avg_rating,rating_count,created_at);
            CREATE TABLE pack_versions(id,version,format_version,form_count,app_count,node_count,catalog_id,created_at)');
        $connection = $this->createStub(MySQLConnection::class);
        $connection->method('getConnection')->willReturn($db);
        $controller = new PackCatalogController(new PackCatalogService($connection), new PackFileService([]));
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'https://example.test/api/packs/catalog');
        $facets = $controller->facets($request->withQueryParams(['itemType' => 'softn_app']), new Response());
        self::assertSame(200, $facets->getStatusCode());
        $data = json_decode((string)$facets->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame($this->expected, array_sum(array_column($data['categories'], 'count')));
        self::assertSame($this->expected, array_sum(array_column($data['industries'], 'count')));
        self::assertNotContains('Business apps', array_column($data['categories'], 'name'));
        self::assertSame(1, array_column($data['tags'], 'count', 'name')['hairdressing']);
        $query = ['search' => 'hairdressing salon', 'industry' => 'personal-care', 'itemType' => 'softn_app',
            'category' => 'Beauty, fashion & personal care', 'tag' => 'hairdressing'];
        $result = $controller->browse($request->withQueryParams($query), new Response());
        self::assertSame(200, $result->getStatusCode());
        $matches = json_decode((string)$result->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame(1, $matches['total']);
        self::assertSame('salon-beauty-studio-softn', $matches['packs'][0]['slug']);
        self::assertSame('Salon Studio', $matches['packs'][0]['name']);
        self::assertSame('personal-care', $matches['packs'][0]['industry']['slug']);
        $search = $controller->browse($request->withQueryParams(['search' => 'hairdressing', 'itemType' => 'softn_app']), new Response());
        $results = json_decode((string)$search->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertContains('salon-beauty-studio-softn', array_column($results['packs'], 'slug'));
        $detail = $controller->detail($request, new Response(), ['slug' => 'salon-beauty-studio-softn']);
        self::assertSame(200, $detail->getStatusCode());
        $pack = json_decode((string)$detail->getBody(), true, 32, JSON_THROW_ON_ERROR)['pack'];
        foreach (['category', 'industry', 'tags', 'name'] as $key) self::assertSame($matches['packs'][0][$key], $pack[$key]);
        $query['industry'] = 'equipment-hire';
        $empty = $controller->browse($request->withQueryParams($query), new Response());
        self::assertSame(0, json_decode((string)$empty->getBody(), true, 32, JSON_THROW_ON_ERROR)['total']);

        $apps = [];
        for ($page = 1; $page <= ceil($this->expected / 50); ++$page) {
            $catalogue = $controller->browse($request->withQueryParams([
                'page' => $page, 'limit' => 50, 'itemType' => 'softn_app', 'sort' => 'name',
            ]), new Response());
            self::assertSame(200, $catalogue->getStatusCode());
            $batch = json_decode((string)$catalogue->getBody(), true, 32, JSON_THROW_ON_ERROR);
            self::assertSame($this->expected, $batch['total']);
            foreach ($batch['packs'] as $app) {
                self::assertArrayNotHasKey($app['slug'], $apps);
                $apps[$app['slug']] = $app['category'];
            }
        }
        self::assertCount($this->expected, $apps);
        self::assertEquals(array_column($data['categories'], 'count', 'name'), array_count_values($apps));
    }
}
