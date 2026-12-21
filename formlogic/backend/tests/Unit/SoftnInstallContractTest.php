<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Controllers\MarketplaceController;
use FormLogic\Controllers\PackCatalogController;
use FormLogic\Services\AppService;
use FormLogic\Services\CataloguePresentation;
use FormLogic\Services\MarketplaceCommerceService;
use FormLogic\Services\MarketplaceSandboxService;
use FormLogic\Services\MemberPluginService;
use FormLogic\Services\NativeAppService;
use FormLogic\Services\PackCatalogService;
use FormLogic\Services\PackFileService;
use FormLogic\Services\PackService;
use FormLogic\Services\SoftnInstallContract;
use FormLogic\Services\SoftnPackCatalog;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class SoftnInstallContractTest extends TestCase
{
    private const SLUG = 'property-maintenance-softn';

    public function testModesAreStrictAtTheHttpBoundaryAndOmissionPreservesBundle(): void
    {
        $service = $this->createMock(PackService::class);
        $service->expects(self::once())->method('importPack')->willReturnCallback(function (array $pack) {
            self::assertCount(2, $pack['apps']);
            self::assertNotEmpty($pack['forms']);
            return ['installationId' => 'id', 'apps' => [], 'forms' => []];
        });
        $controller = new MarketplaceController(
            $this->createMock(PackCatalogService::class), $this->createMock(AppService::class),
            $this->createMock(NativeAppService::class), $this->createMock(MarketplaceSandboxService::class),
            $this->createMock(MarketplaceCommerceService::class), $this->createMock(MemberPluginService::class),
            packs: $service
        );
        $req = (new ServerRequestFactory())->createServerRequest('POST', '/install')->withAttribute('userId', 'u');
        foreach ([null, [], 0, false, '', 'BUNDLE', 'bundle ', 'other'] as $illegal) {
            $response = $controller->install($req->withParsedBody(['mode' => $illegal]), new Response(), ['slug' => self::SLUG]);
            self::assertSame(400, $response->getStatusCode());
            self::assertStringContainsString('Invalid install mode', (string)$response->getBody());
        }
        $bad = (new ServerRequestFactory())->createServerRequest('POST', '/install')->withAttribute('userId', 'u');
        $bad->getBody()->write('{"mode":');
        self::assertSame(400, $controller->install($bad, new Response(), ['slug' => self::SLUG])->getStatusCode());
        self::assertSame(201, $controller->install($req, new Response(), ['slug' => self::SLUG])->getStatusCode());
        foreach (['bundle', 'softn_only', 'link_forms'] as $mode) self::assertSame($mode, SoftnInstallContract::mode(['mode' => $mode]));
    }

    public function testRuntimeModesAndVerifiedDownloadRoundTrip(): void
    {
        $catalog = new SoftnPackCatalog();
        $meta = $catalog->getMeta(self::SLUG);
        $plan = SoftnInstallContract::inspect($meta);
        self::assertSame('php', $plan->runtime);
        self::assertSame(['bundle','softn_only','link_forms'], $plan->modes);
        $controller = new PackCatalogController($this->createMock(PackCatalogService::class), $this->createMock(PackFileService::class));
        $req = (new ServerRequestFactory())->createServerRequest('GET', '/download')->withQueryParams(['format'=>'softn']);
        $res = $controller->download($req, new Response(), ['slug'=>self::SLUG]);
        self::assertSame('application/zip', $res->getHeaderLine('content-type'));
        self::assertSame('attachment; filename="' . self::SLUG . '.softn"', $res->getHeaderLine('content-disposition'));
        $tmp = tempnam(sys_get_temp_dir(), 'softn-');
        try {
            file_put_contents($tmp, (string)$res->getBody());
            self::assertSame(hash_file('sha256', $meta['_archivePath']), hash_file('sha256', $tmp));
            $project = NativeAppService::extractProjectFromArchive($tmp);
            // Downloads preserve the reviewed archive. Only new installs get the catalogue's screen styles.
            $expected = $project;
            $expected['files'] = CataloguePresentation::decorate(self::SLUG, $project['files']);
            self::assertStringContainsString('data-fl-app="' . self::SLUG . '"', $expected['files']['index.html']);
            self::assertSame($expected, $catalog->buildInstallablePack(self::SLUG, 'softn_only')['apps'][0]['nativeProject']);
            NativeAppService::validateProject($project);
            self::assertArrayHasKey('manifest.json', $project['files']);
        } finally { unlink($tmp); }

        $install = json_decode(file_get_contents($meta['_installPath']), true);
        $manifest = json_decode($project['files']['manifest.json'], true);
        $manifest['backend']['runtime'] = 'javascript';
        unset($manifest['databases']);
        $project['files']['manifest.json'] = json_encode($manifest);
        $js = SoftnInstallContract::fromProject($meta, $install, $project);
        self::assertSame('javascript', $js->runtime);
        self::assertSame(['softn_only'], $js->modes);
        unset($meta['version']);
        $this->expectException(InvalidArgumentException::class);
        SoftnInstallContract::fromProject($meta, $install, $project);
    }

    public function testLegacyProjectsAcceptOnlyTheHostsOwnInjectedManifestId(): void
    {
        $meta = (new SoftnPackCatalog())->getMeta(self::SLUG);
        $project = NativeAppService::extractProjectFromArchive($meta['_archivePath']);
        $install = json_decode(file_get_contents($meta['_installPath']), true, 128, JSON_THROW_ON_ERROR);
        $source = json_decode($project['files']['manifest.json'], true, 64, JSON_THROW_ON_ERROR);
        unset($source['id']);
        $project['files']['manifest.json'] = json_encode($source, JSON_THROW_ON_ERROR);
        $plan = SoftnInstallContract::fromProject($meta, $install, $project);
        $dir = sys_get_temp_dir() . '/fl-legacy-id-' . bin2hex(random_bytes(8));
        $native = new NativeAppService($dir);
        $committed = [];
        foreach (['same', 'different', 'declared', 'foreign'] as $case) {
            $id = 'e21ed292-7e82-49da-9b29-' . bin2hex(random_bytes(6));
            $manifest = $source;
            if ($case === 'different') $manifest['description'] = 'Different project with identical data tables';
            if ($case === 'declared') $manifest['id'] = 'formlogic.app.' . $id;
            if ($case === 'foreign') $manifest['id'] = 'formlogic.app.other';
            $project['files']['manifest.json'] = json_encode($manifest, JSON_THROW_ON_ERROR);
            try {
                $native->install($id, $project, 0);
                $database = new PDO('sqlite:' . $native->initFormAppDatabase($id));
                $database->exec($project['files'][$source['databases'][0]['seedSql']]);
                $database = null;
                self::assertSame($manifest['id'] ?? 'formlogic.app.' . $id, $native->installedManifest($id)['id']);
                try {
                    $plan->checkTarget($native, $id, 'draft', static function () use (&$committed, $case) { $committed[] = $case; });
                    self::assertSame('same', $case);
                } catch (InvalidArgumentException $error) {
                    if ($case === 'same') throw $error;
                    self::assertStringContainsString('different SoftN app', $error->getMessage());
                }
            } finally {
                $native->remove($id);
            }
        }
        self::assertSame(['same'], $committed);
    }

    public function testDifferentFamilyStaleSchemaWrongAffinityAndKeysAreRejectedBeforeCommit(): void
    {
        $meta = (new SoftnPackCatalog())->getMeta(self::SLUG);
        $project = NativeAppService::extractProjectFromArchive($meta['_archivePath']);
        $install = json_decode(file_get_contents($meta['_installPath']), true);
        $project['files']['manifest.json'] = json_encode($manifest = [
            'engine' => 2, 'id' => 'fl-112-quarry-weighbridge-dockets', 'version' => $meta['version'], 'main' => 'index.html',
            'backend'=>['runtime'=>'php', 'entry'=>'server/public/index.php'],
            'databases'=>[['name'=>'app','engine'=>'sqlite','seedSql'=>'server/migrations/schema.sql','schemaVersion'=>2]],
        ]);
        $project['files']['server/migrations/schema.sql'] = 'CREATE TABLE tickets (id TEXT PRIMARY KEY, grams INTEGER);';
        $install['forms'] = [['settings'=>['nativeTableBinding'=>[
            'appId'=>'@packApp:' . $meta['softnPackAppId'], 'table'=>'tickets',
            'primaryKey'=>['id'], 'columns'=>['g'=>'grams'],
        ]]]];
        $plan = SoftnInstallContract::fromProject($meta, $install, $project);
        $target = $this->createMock(NativeAppService::class);
        $target->method('databaseAppId')->willReturnCallback(fn(string $id)=>$id === 'secondary' ? 'primary' : $id);
        $target->method('installedManifest')->willReturnCallback(fn(string $id)=>match ($id) {
            'shift' => array_replace($manifest, ['id'=>'fl-111-mine-shift-handover']),
            'old' => array_replace($manifest, ['version'=>'0.9.0']),
            default => $manifest,
        });
        $target->method('withDatabase')->willReturnCallback(function ($id, $read) {
            $db = new PDO('sqlite::memory:');
            $db->exec('PRAGMA user_version = ' . ($id === 'stale' ? '1' : '2'));
            $db->exec(match ($id) {
                'table' => 'CREATE TABLE unrelated (id TEXT PRIMARY KEY, grams INTEGER)',
                'missing' => 'CREATE TABLE tickets (id TEXT PRIMARY KEY)',
                'type' => 'CREATE TABLE tickets (id TEXT PRIMARY KEY, grams TEXT)',
                'key' => 'CREATE TABLE tickets (id TEXT, grams INTEGER PRIMARY KEY)',
                default => 'CREATE TABLE tickets (id TEXT PRIMARY KEY, grams INTEGER, owner_note TEXT)',
            });
            return $read($db);
        });
        $commits = 0;
        $commit = static function () use (&$commits) { $commits++; };
        foreach (['shift', 'old', 'archived', 'secondary', 'stale', 'table', 'missing', 'type', 'key'] as $id) {
            try {
                $plan->checkTarget($target, $id, $id === 'archived' ? $id : 'draft', $commit);
                self::fail("Accepted $id");
            } catch (InvalidArgumentException $failure) {
                self::assertNotEmpty($failure->getMessage());
                self::assertSame(0, $commits);
            }
        }
        $plan->checkTarget($target, 'custom', 'draft', $commit);
        self::assertSame(1, $commits);
    }
}
