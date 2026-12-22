<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Controllers\MarketplaceController;
use FormLogic\Controllers\PackCatalogController;
use FormLogic\Controllers\PackRatingController;
use FormLogic\Database\MySQLConnection;
use FormLogic\Database\SQLiteConnection;
use FormLogic\Services\AppService;
use FormLogic\Services\FormService;
use FormLogic\Services\MarketplaceCommerceService;
use FormLogic\Services\MarketplaceSandboxService;
use FormLogic\Services\MemberPluginService;
use FormLogic\Services\NativeAppService;
use FormLogic\Services\PackCatalogService;
use FormLogic\Services\PackFileService;
use FormLogic\Services\PackRatingService;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as SlimResponse;

/** What a listing may hold, who may rate and count towards it, and what a licence for it is worth. */
final class PackCatalogListingTest extends TestCase
{
    private static ?MySQLConnection $mysql = null;
    private static ?PDO $pdo = null;
    private static PackCatalogService $catalog;
    private static AppService $apps;
    private static NativeAppService $native;
    private static string $tmp;

    private string $seller = '';
    private string $buyer = '';

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        if (is_file($root . '/.env')) {
            \Dotenv\Dotenv::createImmutable($root)->safeLoad();
        }
        try {
            $conn = new MySQLConnection([
                'host' => $_ENV['DB_HOST'] ?? '127.0.0.1',
                'port' => $_ENV['DB_PORT'] ?? '3306',
                'database' => $_ENV['DB_TEST_DATABASE'] ?? 'formlogic_test',
                'username' => $_ENV['DB_USERNAME'] ?? 'root',
                'password' => $_ENV['DB_PASSWORD'] ?? '',
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
            ]);
            $conn->getConnection()->query('SELECT 1');
            $conn->initializeSchema();
            $conn->runMigrations();
        } catch (\Throwable $e) {
            self::markTestSkipped('No test database available: ' . $e->getMessage());
        }
        self::$mysql = $conn;
        self::$pdo = $conn->getConnection();
        self::$catalog = new PackCatalogService($conn);
        self::$tmp = sys_get_temp_dir() . '/fl-listing-' . bin2hex(random_bytes(4));
        mkdir(self::$tmp . '/native', 0700, true);
        mkdir(self::$tmp . '/sandboxes', 0700, true);
        self::$native = new NativeAppService(self::$tmp . '/native');
        self::$apps = new AppService($conn, new FormService($conn, new SQLiteConnection(self::$tmp . '/forms')));
    }

    protected function setUp(): void
    {
        $this->seller = $this->member('Seller');
        $this->buyer = $this->member('Buyer');
    }

    protected function tearDown(): void
    {
        self::$pdo->prepare('DELETE FROM users WHERE id IN (?, ?)')->execute([$this->seller, $this->buyer]);
    }

    private function member(string $name): string
    {
        $id = 'lst-' . bin2hex(random_bytes(12));
        self::$pdo->prepare("INSERT INTO users (id, email, password_hash, name) VALUES (?, ?, 'x', ?)")->execute([$id, $id . '@example.com', $name]);
        return $id;
    }

    private function pack(): array
    {
        return ['formatVersion' => 1, 'packMeta' => ['name' => 'Listed', 'version' => '1.0.0'], 'forms' => [
            ['packFormId' => 'f1', 'title' => 'F1', 'fields' => [['id' => 'email', 'type' => 'email', 'label' => 'Email']]],
        ]];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function call(object $controller, string $method, ?string $userId, array $body = [], array $args = [], string $ip = '203.0.113.5'): array
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/packs/catalog', ['REMOTE_ADDR' => $ip])
            ->withAttribute('userId', $userId)->withParsedBody($body);
        $response = $args === [] ? $controller->$method($request, new SlimResponse()) : $controller->$method($request, new SlimResponse(), $args);
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    private function packs(): PackCatalogController
    {
        return new PackCatalogController(self::$catalog, (new \ReflectionClass(PackFileService::class))->newInstanceWithoutConstructor());
    }

    private function ratings(): PackRatingController
    {
        return new PackRatingController(new PackRatingService(self::$mysql), self::$catalog);
    }

    private function market(): MarketplaceController
    {
        $sandbox = new MarketplaceSandboxService(self::$native, self::$tmp . '/sandboxes', 'test-secret');
        $plugins = new MemberPluginService(self::$mysql, self::$apps, self::$native);
        return new MarketplaceController(self::$catalog, self::$apps, self::$native, $sandbox,
            new MarketplaceCommerceService(self::$mysql, self::$apps, self::$native, $sandbox, $plugins, self::$catalog), $plugins);
    }

    private function publish(array $body = []): array
    {
        [$status, $answer] = $this->call($this->packs(), 'publish', $this->seller, $body + ['name' => 'Listing ' . bin2hex(random_bytes(4)), 'pack' => $this->pack()]);
        self::assertSame(201, $status, json_encode($answer));
        return $answer;
    }

    private function row(string $catalogId): array
    {
        $stmt = self::$pdo->prepare('SELECT * FROM pack_catalog WHERE id = ?');
        $stmt->execute([$catalogId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function testTagsThatAreNotAListAreRefusedAndNeverStopTheCatalogue(): void
    {
        $listing = $this->publish(['tags' => [' farm ', 'farm', '', 'barn']]);
        self::assertSame(['farm', 'barn'], json_decode($this->row($listing['catalogId'])['tags'], true));

        foreach (['oops', [['x']], [7], array_map(strval(...), range(1, 21))] as $tags) {
            [$status, $answer] = $this->call($this->packs(), 'update', $this->seller, ['tags' => $tags], ['slug' => $listing['slug']]);
            self::assertSame(400, $status);
            self::assertStringContainsStringIgnoringCase('tag', $answer['message']);
            self::assertSame(400, $this->call($this->packs(), 'publish', $this->seller, ['name' => 'Bad tags', 'tags' => $tags, 'pack' => $this->pack()])[0]);
        }

        // One stored before they were checked.
        self::$pdo->prepare('UPDATE pack_catalog SET tags = ? WHERE id = ?')->execute(['"oops"', $listing['catalogId']]);
        self::assertArrayHasKey('tags', self::$catalog->getFacets());
        self::assertNotEmpty(self::$catalog->listPublicPacks(['search' => $listing['slug'], 'tag' => ''], 'newest')['packs']);
        self::assertSame([], self::$catalog->getPackDetail($listing['slug'])['tags']);
    }

    public function testAListingsTextFitsItsColumnsAndARefusalNamesTheField(): void
    {
        $listing = $this->publish();
        $long = str_repeat('x', 300);
        foreach ([
            'category' => ['category' => $long], 'version' => ['version' => str_repeat('1', 80)], 'icon' => ['icon' => str_repeat('🚜', 60)],
            'changelog' => ['changelog' => str_repeat('x', 10001)], 'description' => ['description' => str_repeat('x', 5001)],
        ] as $field => $body) {
            [$status, $answer] = $this->call($this->packs(), 'publish', $this->seller, $body + ['name' => 'Too long', 'pack' => $this->pack()]);
            self::assertSame(400, $status, $field);
            self::assertStringContainsStringIgnoringCase($field, $answer['message']);
        }
        foreach (['name' => null, 'icon' => str_repeat('🚜', 60), 'category' => $long, 'description' => ['x']] as $field => $value) {
            [$status, $answer] = $this->call($this->packs(), 'update', $this->seller, [$field => $value], ['slug' => $listing['slug']]);
            self::assertSame(400, $status, $field);
            self::assertStringContainsString($field, $answer['message']);
        }
        foreach ([['changelog' => ['x']], ['version' => str_repeat('2', 80)]] as $body) {
            [$status, $answer] = $this->call($this->packs(), 'publishVersion', $this->seller, $body + ['version' => '2.0.0', 'pack' => $this->pack()], ['slug' => $listing['slug']]);
            self::assertSame(400, $status);
            self::assertStringContainsStringIgnoringCase(array_key_first($body), $answer['message']);
        }
    }

    public function testOnlyAPackThatInstallsIsPublished(): void
    {
        $listing = $this->publish();
        $typed = $this->pack();
        $typed['forms'][0]['fields'] = 'none';
        $reserved = $this->pack();
        $reserved['forms'][0]['fields'][0]['id'] = 'count';
        foreach ([['hello' => 'world'], $typed, $reserved, ['formatVersion' => 2, 'package' => ['id' => 'x']]] as $pack) {
            self::assertSame(400, $this->call($this->packs(), 'publish', $this->seller, ['name' => 'Broken', 'pack' => $pack])[0]);
            self::assertSame(400, $this->call($this->packs(), 'publishVersion', $this->seller, ['version' => '2', 'pack' => $pack], ['slug' => $listing['slug']])[0]);
        }
        $aggregate = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/bundled-extensions/ai-toolkit.json'), true);
        self::assertSame(201, $this->call($this->packs(), 'publish', $this->seller, ['name' => 'Extension', 'pack' => $aggregate])[0]);

        // One stored before it was checked can still be read.
        self::$pdo->prepare("UPDATE pack_versions SET pack_data = '{\"hello\":\"world\"}' WHERE catalog_id = ?")->execute([$listing['catalogId']]);
        self::assertNotNull(self::$catalog->getPackDetail($listing['slug']));
        self::assertSame(['hello' => 'world'], self::$catalog->getPackVersion($listing['catalogId'])['pack_data']);
    }

    public function testASlugIsAnAddressThatOpensThisListing(): void
    {
        foreach (['a/b ../c?', '日本語', str_repeat('long ', 60)] as $slug) {
            $made = $this->publish(['slug' => $slug])['slug'];
            self::assertMatchesRegularExpression('/^[a-z0-9]+(-[a-z0-9]+)*$/D', $made);
            self::assertLessThanOrEqual(100, strlen($made));
        }
        // A bundled pack answers to its own slug, and /mine and /facets are the catalogue's own.
        foreach (['agrilog-farm', 'agrilog-farm-jobs-harvest-tracker', 'mine', 'facets'] as $taken) {
            $made = $this->publish(['slug' => $taken]);
            self::assertStringStartsWith($taken . '-', $made['slug']);
            self::assertSame($made['catalogId'], self::$catalog->getPackDetail($made['slug'])['id']);
        }
    }

    public function testPriceAndBillingAreStoredAsOneAndTrustFollowsVisibility(): void
    {
        $listing = $this->publish(['visibility' => 'private']);
        $update = fn (array $body): array => $this->call($this->packs(), 'update', $this->seller, $body, ['slug' => $listing['slug']]) + [2 => $this->row($listing['catalogId'])];
        self::assertSame('private', $this->row($listing['catalogId'])['trust_level']);
        self::assertSame('community', $update(['visibility' => 'public'])[2]['trust_level']);
        self::assertSame('private', $update(['visibility' => 'private'])[2]['trust_level']);
        $update(['visibility' => 'public']);
        self::$pdo->prepare("UPDATE pack_catalog SET trust_level = 'verified' WHERE id = ?")->execute([$listing['catalogId']]);
        self::assertSame('verified', $update(['visibility' => 'unlisted'])[2]['trust_level'], 'not derived from who published it');

        foreach ([
            [['billingModel' => 'free', 'priceCents' => 900], 'free', 0],
            [['priceCents' => 900], 'one_time', 900],
            [['billingModel' => 'subscription'], 'subscription', 900],
            [['priceCents' => 0], 'free', 0],
        ] as [$body, $billing, $price]) {
            $row = $update($body)[2];
            self::assertSame([$billing, $price], [$row['billing_model'], (int) $row['price_cents']]);
        }
        self::assertSame(400, $update(['priceCents' => ['x']])[0]);
    }

    public function testADownloadCountsOnceADayForEachMemberOrAddressAndNeverForThePublisher(): void
    {
        $listing = $this->publish();
        $download = function (?string $userId, string $ip = '203.0.113.5') use ($listing): int {
            self::assertSame(200, $this->call($this->packs(), 'download', $userId, [], ['slug' => $listing['slug']], $ip)[0]);
            return (int) $this->row($listing['catalogId'])['download_count'];
        };
        self::assertSame(0, $download($this->seller));
        self::assertSame(1, $download($this->buyer));
        self::assertSame(1, $download($this->buyer, '203.0.113.6'));
        self::assertSame(2, $download(null));
        self::assertSame(2, $download(null));
        self::assertSame(3, $download(null, '203.0.113.7'));
    }

    public function testOnlyAMemberWhoHasThePackRatesIt(): void
    {
        $listing = $this->publish();
        $rate = fn (mixed $rating = 5, mixed $review = null): array => $this->call($this->ratings(), 'rate', $this->buyer, ['rating' => $rating, 'review' => $review], ['slug' => $listing['slug']]);

        [$status, $answer] = $rate();
        self::assertSame(403, $status);
        self::assertStringContainsString('Install this pack', $answer['message']);
        self::assertSame(0, (int) $this->row($listing['catalogId'])['rating_count']);

        self::$pdo->prepare("INSERT INTO pack_installations (id, user_id, pack_id, catalog_id, pack_name, form_ids, app_ids) VALUES (?, ?, 'p', ?, 'P', '[]', '[]')")
            ->execute([$installation = 'i-' . bin2hex(random_bytes(12)), $this->buyer, $listing['catalogId']]);
        self::assertSame(200, $rate(5, 'Good')[0]);
        foreach ([[['x'], null], ['many', null], [4.5, null], [5, ['x']], [5, str_repeat('x', 5001)]] as [$rating, $review]) {
            self::assertSame(400, $rate($rating, $review)[0]);
        }

        // Uninstalled because of what it did: the rating given can still say so.
        self::$pdo->prepare('DELETE FROM pack_installations WHERE id = ?')->execute([$installation]);
        self::assertSame(200, $rate(1)[0]);
        self::assertSame('1.00', $this->row($listing['catalogId'])['avg_rating']);
    }

    public function testALicenceOrAnExtensionIsHavingThePack(): void
    {
        $listing = $this->publish();
        self::assertSame(201, $this->call($this->market(), 'purchase', $this->buyer, [], ['slug' => $listing['slug']])[0]);
        self::assertSame(200, $this->call($this->ratings(), 'rate', $this->buyer, ['rating' => 4], ['slug' => $listing['slug']])[0]);

        $aggregate = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/bundled-extensions/ai-toolkit.json'), true);
        $extension = $this->publish(['pack' => $aggregate]);
        self::assertSame(403, $this->call($this->ratings(), 'rate', $this->buyer, ['rating' => 4], ['slug' => $extension['slug']])[0]);
        self::$pdo->prepare("INSERT INTO package_installations (id, user_id, package_id, publisher_id, kind, version, display_name, receipt_json) VALUES (?, ?, ?, 'p', 'extension', '1', 'E', '{}')")
            ->execute(['pi-' . bin2hex(random_bytes(12)), $this->buyer, $aggregate['package']['id']]);
        self::assertSame(200, $this->call($this->ratings(), 'rate', $this->buyer, ['rating' => 4], ['slug' => $extension['slug']])[0]);
    }

    /** @return array<string, mixed> a published SoftN app or plugin */
    private function publishSoftn(array $body = []): array
    {
        [$status, $answer] = $this->call($this->market(), 'publishSoftn', $this->seller, $body + ['name' => 'Notes Pro', 'project' => NativeAppService::starterProject('Notes Pro', 'np-1', 'classic')]);
        self::assertSame(201, $status, json_encode($answer));
        return $answer;
    }

    public function testASoftnListingNeedsNoVisibilityOrBillingModel(): void
    {
        $row = $this->row($this->publishSoftn(['slug' => 'a/b ..'])['catalogId']);
        self::assertSame(['public', 'free'], [$row['visibility'], $row['billing_model']]);
        self::assertMatchesRegularExpression('/^ab(-\d+)?$/D', $row['slug']);
    }

    public function testAnActiveLicenceInstallsAListingNoLongerOffered(): void
    {
        $listing = $this->publishSoftn();
        $forms = $this->publish();
        foreach ([$listing, $forms] as $bought) {
            self::assertSame(201, $this->call($this->market(), 'purchase', $this->buyer, [], ['slug' => $bought['slug']])[0]);
            self::$catalog->archivePack($bought['catalogId'], $this->seller);
        }
        $stranger = $this->member('Stranger');
        self::assertSame(404, $this->call($this->market(), 'install', $stranger, [], ['slug' => $listing['slug']])[0]);
        self::assertSame(404, $this->call($this->packs(), 'download', $stranger, [], ['slug' => $forms['slug']])[0]);
        self::$pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$stranger]);

        [$status, $answer] = $this->call($this->market(), 'install', $this->buyer, [], ['slug' => $listing['slug']]);
        self::assertSame(201, $status, json_encode($answer));
        self::assertSame('softn_app', $answer['kind']);
        self::assertSame(200, $this->call($this->packs(), 'download', $this->buyer, [], ['slug' => $forms['slug']])[0]);

        self::$pdo->prepare("UPDATE marketplace_licenses SET status = 'revoked' WHERE catalog_id = ?")->execute([$listing['catalogId']]);
        self::assertSame(404, $this->call($this->market(), 'install', $this->buyer, [], ['slug' => $listing['slug']])[0]);
    }

    public function testALicenceOutlivesTheSellersAccount(): void
    {
        $listing = $this->publishSoftn();
        self::assertSame(201, $this->call($this->market(), 'purchase', $this->buyer, [], ['slug' => $listing['slug']])[0]);
        self::$pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$this->seller]);

        [$status, $answer] = $this->call($this->market(), 'myLicenses', $this->buyer);
        self::assertSame(200, $status);
        self::assertCount(1, $answer['licenses']);
        self::assertSame([$listing['slug'], 'Notes Pro', null, null], array_map(fn (string $key) => $answer['licenses'][0][$key], ['catalogSlug', 'catalogName', 'catalogId', 'sellerUserId']));
    }

    public function testAPluginForAnAppThatIsNotTheirsInstallsNothing(): void
    {
        $listing = $this->publishSoftn(['itemType' => 'plugin']);
        self::assertSame(404, $this->call($this->market(), 'install', $this->buyer, ['attachToAppId' => 'no-such-app'], ['slug' => $listing['slug']])[0]);
        foreach (['member_plugins' => 'user_id', 'marketplace_licenses' => 'buyer_user_id'] as $table => $column) {
            $stmt = self::$pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE {$column} = ?");
            $stmt->execute([$this->buyer]);
            self::assertSame(0, (int) $stmt->fetchColumn(), $table);
        }
        $app = self::$apps->createApp(['name' => 'Mine'], $this->buyer);
        [$status, $answer] = $this->call($this->market(), 'install', $this->buyer, ['attachToAppId' => $app['id']], ['slug' => $listing['slug']]);
        self::assertSame(201, $status, json_encode($answer));
        self::assertNotNull($answer['attachment']);
    }

    public function testExistingLicencesKeepTheirRowsThroughTheMigration(): void
    {
        $listing = $this->publishSoftn();
        self::assertSame(201, $this->call($this->market(), 'purchase', $this->buyer, [], ['slug' => $listing['slug']])[0]);
        // The table as it was, stopped part way: the listing's key already dropped.
        self::$pdo->exec('ALTER TABLE marketplace_licenses DROP FOREIGN KEY fk_mkt_license_catalog, DROP FOREIGN KEY fk_mkt_license_seller');
        self::$pdo->exec('ALTER TABLE marketplace_licenses DROP COLUMN catalog_slug, DROP COLUMN catalog_name');
        self::$pdo->exec('DELETE FROM marketplace_licenses WHERE catalog_id IS NULL OR seller_user_id IS NULL');
        self::$pdo->exec('ALTER TABLE marketplace_licenses MODIFY catalog_id VARCHAR(36) NOT NULL, MODIFY seller_user_id VARCHAR(36) NOT NULL');
        self::$pdo->exec('ALTER TABLE marketplace_licenses ADD CONSTRAINT fk_mkt_license_seller FOREIGN KEY (seller_user_id) REFERENCES users(id) ON DELETE CASCADE');
        $rows = fn (): array => self::$pdo->query('SELECT id, license_key, catalog_id, seller_user_id, created_at, updated_at FROM marketplace_licenses ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $before = $rows();

        self::$mysql->runMigrations();
        self::$mysql->runMigrations();

        self::assertSame($before, $rows());
        $licence = self::$pdo->query('SELECT catalog_slug, catalog_name FROM marketplace_licenses WHERE catalog_id = ' . self::$pdo->quote($listing['catalogId']))->fetch(PDO::FETCH_NUM);
        self::assertSame([$listing['slug'], 'Notes Pro'], $licence);
        $rules = self::$pdo->query("SELECT CONSTRAINT_NAME, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'marketplace_licenses' ORDER BY CONSTRAINT_NAME")->fetchAll(PDO::FETCH_KEY_PAIR);
        self::assertSame(['fk_mkt_license_buyer' => 'CASCADE', 'fk_mkt_license_catalog' => 'SET NULL', 'fk_mkt_license_seller' => 'SET NULL'], $rules);
    }
}
