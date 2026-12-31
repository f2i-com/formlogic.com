<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Database\MySQLConnection;
use FormLogic\Services\MaintenanceService;
use FormLogic\Services\UpgradeService;
use PDO;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/** Exercise the real staging, verification, installation and snapshot paths with a signed ZIP. */
final class UpgradeServiceSplitLayoutTest extends TestCase
{
    private string $site;
    private string $api;
    private string $web;
    private string $keyPair;
    /** @var array<string,?string> */
    private array $oldEnv = [];
    private UpgradeService $service;

    protected function setUp(): void
    {
        foreach (['FORMLOGIC_WEB_ROOT', 'UPGRADE_SITE_FILES_DIR', 'UPGRADE_SITE_FILES_REVISION'] as $name) {
            $this->oldEnv[$name] = $_ENV[$name] ?? null;
            unset($_ENV[$name]);
        }
        $this->site = sys_get_temp_dir() . '/formlogic-upgrade-' . bin2hex(random_bytes(8));
        $this->api = $this->site . '/api';
        $this->web = $this->site . '/public';
        $this->write($this->site, [
            'public/index.html' => 'old UI',
            'public/assets/old.js' => 'old asset',
            'api/public/index.php' => 'old API',
            'api/src/Old.php' => 'old endpoint',
            'api/VERSION' => '1.0.0',
            'api/.env' => 'private',
            'api/logs/trace' => 'log',
            'api/storage/forms/site.sqlite' => 'live data',
            'public/.well-known/token' => 'ACME',
            'public/extensions/site.js' => 'extension',
        ]);

        // Stand in for MySQL advisory locks and the DB export. All files use the real service.
        $db = new PDO('sqlite::memory:');
        $create = method_exists($db, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction';
        $db->$create('DATABASE', static fn (): string => 'test', 0);
        $db->$create('GET_LOCK', static fn (): int => 1, 2);
        $db->$create('RELEASE_LOCK', static fn (): int => 1, 1);
        $mysql = $this->createStub(MySQLConnection::class);
        $mysql->method('getConnection')->willReturn($db);
        $this->keyPair = sodium_crypto_sign_keypair();
        $key = base64_encode(sodium_crypto_sign_publickey($this->keyPair));
        $maintenance = new MaintenanceService($this->api . '/storage/maintenance.json');
        $this->service = new class ($this->api, $mysql, $maintenance, $key, false, true) extends UpgradeService {
            public function dumpDatabase(string $outGzPath, ?callable $afterTable = null): void
            {
                file_put_contents($outGzPath, gzencode('-- fake export'));
            }
        };
    }

    protected function tearDown(): void
    {
        foreach ($this->oldEnv as $name => $value) {
            if ($value === null) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $value;
            }
        }
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->site, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            if ($file->isDir() && (!$file->isLink() || PHP_OS_FAMILY === 'Windows')) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($this->site);
    }

    private function write(string $root, array $files): void
    {
        foreach ($files as $name => $bytes) {
            $path = "{$root}/{$name}";
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0755, true);
            }
            file_put_contents($path, $bytes);
        }
    }

    private function manifest(string $version, array $files): array
    {
        $manifest = json_encode([
            'name' => 'formlogic', 'version' => $version,
            'files' => array_map(static fn (string $bytes): string => hash('sha256', $bytes), $files),
        ], JSON_THROW_ON_ERROR);
        $publicKey = sodium_crypto_sign_publickey($this->keyPair);
        return [
            'manifest.json' => $manifest,
            'manifest.sig.json' => json_encode([
                'algorithm' => 'ed25519', 'signedFile' => 'manifest.json',
                'keyId' => substr(hash('sha256', $publicKey), 0, 16), 'publicKey' => base64_encode($publicKey),
                'signature' => base64_encode(sodium_crypto_sign_detached($manifest, sodium_crypto_sign_secretkey($this->keyPair))),
            ], JSON_THROW_ON_ERROR),
        ];
    }

    /** @param array<string,array{0:string,1:?string}> $files path => [this site's bytes, the release's or null] */
    private function siteFiles(array $files, array $expects = []): void
    {
        $sha = static fn (?string $bytes): ?string => $bytes === null ? null : hash('sha256', $bytes);
        $list = json_encode([
            'files' => array_map(static fn (array $file): array => ['sha256' => $sha($file[0]), 'replaces' => $sha($file[1])], $files),
            'expects' => array_map($sha, $expects),
        ], JSON_THROW_ON_ERROR);
        $this->write($this->site . '/own', array_map(static fn (array $file): string => $file[0], $files) + ['site-files.json' => $list]);
        $_ENV['UPGRADE_SITE_FILES_DIR'] = $this->site . '/own';
        $_ENV['UPGRADE_SITE_FILES_REVISION'] = $sha($list);
    }

    /** The update is refused with the site open and every file as it was. */
    private function assertRefused(callable $update, string $message): void
    {
        try {
            $update();
            self::fail('The update should have been refused.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString($message, $error->getMessage());
            self::assertStringContainsString('Nothing was changed.', $error->getMessage());
        }
        self::assertSame('old API', file_get_contents($this->api . '/public/index.php'));
        self::assertSame('old UI', file_get_contents($this->web . '/index.html'));
        self::assertSame('1.0.0', $this->service->currentVersion());
        self::assertFileDoesNotExist($this->api . '/storage/maintenance.json');
        self::assertDirectoryDoesNotExist($this->api . '/storage/backups');
    }

    private function stage(): array
    {
        $files = [
            'index.html' => 'new UI', 'assets/new.js' => 'new asset', 'zipp/run.wasm.br' => 'binary',
            'api/public/index.php' => 'new API', 'api/src/New.php' => 'new endpoint',
            'api/vendor/autoload.php' => 'autoload', 'api/database/schema.sql' => 'schema',
            'api/VERSION' => '2.0.0', 'VERSION' => '2.0.0', 'engine-identity.json' => 'new engine',
            '.htaccess' => 'new routing', 'hosted-runtime/.htaccess' => 'new runtime', 'zipp/.htaccess' => 'new zipp',
            'install.php' => 'installer', 'INSTALL.txt' => 'instructions', 'UPGRADE.txt' => 'instructions',
            '.user.ini' => 'override', 'private/admin.php' => 'private', 'assets/extra.php.js' => 'private',
            '.well-known/token' => 'override', 'extensions/site.js' => 'override',
            'api/.env' => 'override', 'api/logs/trace' => 'override', 'api/storage/forms/site.sqlite' => 'override',
            'api/resources/softn-native/bin/softn-runner-linux-x86_64' => 'runner',
        ];
        $zip = new ZipArchive();
        $path = $this->site . '/release.zip';
        self::assertTrue($zip->open($path, ZipArchive::CREATE));
        foreach ($files + $this->manifest('2.0.0', $files) as $name => $bytes) {
            $zip->addFromString($name, $bytes);
        }
        $zip->close();
        $stage = $this->service->stageUploadedPackage($path);
        self::assertSame('signed', $stage['integrity']);
        return $stage;
    }

    private function apply(array $stage): string
    {
        $result = $this->service->apply('admin', false, $stage['packageId'], $stage['digest'], extensionOptions: ['syncExtensions' => false]);
        self::assertTrue($result['ok']);
        return $result['backupId'];
    }

    public function testSignedUpgradeAndRollbackKeepPrivateFilesOutsidePublicAndRespectRoutingEdits(): void
    {
        $old = $this->manifest('1.0.0', [
            'index.html' => 'old UI', 'assets/old.js' => 'old asset',
            'api/public/index.php' => 'old API', 'api/src/Old.php' => 'old endpoint',
            '.htaccess' => 'old routing', 'hosted-runtime/.htaccess' => 'original runtime',
        ]);
        $this->write($this->api, $old);
        $this->write($this->web, [
            '.htaccess' => 'old routing', 'hosted-runtime/.htaccess' => 'custom runtime', '.user.ini' => 'local config',
        ]);
        self::assertSame('split', $this->service->layout()['mode']);
        $backup = $this->apply($this->stage());
        self::assertSame('new API', file_get_contents($this->api . '/public/index.php'));
        self::assertSame('new UI', file_get_contents($this->web . '/index.html'));
        self::assertSame('new routing', file_get_contents($this->web . '/.htaccess'));
        self::assertSame('custom runtime', file_get_contents($this->web . '/hosted-runtime/.htaccess'));
        self::assertSame('new zipp', file_get_contents($this->web . '/zipp/.htaccess'));
        self::assertSame('local config', file_get_contents($this->web . '/.user.ini'));
        self::assertSame('2.0.0', $this->service->currentVersion());
        self::assertSame('new engine', file_get_contents($this->api . '/engine-identity.json'));
        self::assertFileExists($this->api . '/manifest.sig.json');
        self::assertFileExists($this->web . '/assets/new.js');
        self::assertFileExists($this->web . '/zipp/run.wasm.br');
        self::assertFileDoesNotExist($this->api . '/src/Old.php');
        self::assertFileDoesNotExist($this->web . '/assets/old.js');
        foreach (['api', 'private', 'assets/extra.php.js', 'install.php', 'INSTALL.txt', 'UPGRADE.txt', 'VERSION',
            'manifest.json', 'manifest.sig.json', 'engine-identity.json', '.staged-info.json'] as $name) {
            self::assertFileDoesNotExist($this->web . '/' . $name);
        }
        self::assertSame('private', file_get_contents($this->api . '/.env'));
        self::assertSame('log', file_get_contents($this->api . '/logs/trace'));
        self::assertSame('live data', file_get_contents($this->api . '/storage/forms/site.sqlite'));
        self::assertSame('extension', file_get_contents($this->web . '/extensions/site.js'));
        self::assertSame('ACME', file_get_contents($this->web . '/.well-known/token'));
        if (PHP_OS_FAMILY !== 'Windows') {
            self::assertTrue(is_executable($this->api . '/resources/softn-native/bin/softn-runner-linux-x86_64'));
        }

        $this->write($this->web, ['zipp/.htaccess' => 'edited since upgrade', '.user.ini' => 'changed config']);
        $this->write($this->api, ['storage/forms/site.sqlite' => 'changed data']);
        $this->service->rollback($backup, 'admin');
        self::assertSame('old API', file_get_contents($this->api . '/public/index.php'));
        self::assertSame('old UI', file_get_contents($this->web . '/index.html'));
        self::assertSame('old routing', file_get_contents($this->web . '/.htaccess'));
        self::assertSame('edited since upgrade', file_get_contents($this->web . '/zipp/.htaccess'));
        self::assertSame('changed config', file_get_contents($this->web . '/.user.ini'));
        self::assertSame('changed data', file_get_contents($this->api . '/storage/forms/site.sqlite'));
        self::assertSame($old['manifest.json'], file_get_contents($this->api . '/manifest.json'));
        self::assertFileExists($this->api . '/src/Old.php');
        self::assertFileExists($this->web . '/assets/old.js');
        self::assertFileDoesNotExist($this->api . '/src/New.php');
        self::assertFileDoesNotExist($this->api . '/engine-identity.json');
        self::assertFileDoesNotExist($this->web . '/assets/new.js');
        self::assertFileDoesNotExist($this->web . '/manifest.json');
    }

    public function testAnUpdateKeepsTheFilesASiteHasItsOwnVersionOf(): void
    {
        // Extra.php was in the last release and is not in this one, so only the site's list keeps it.
        $this->write($this->api, $this->manifest('1.0.0', [
            'index.html' => 'old UI', 'api/public/index.php' => 'old API', 'api/src/Old.php' => 'old endpoint',
            'api/src/Extra.php' => 'once shipped',
        ]) + ['src/New.php' => 'site edit', 'src/Extra.php' => 'site edit', 'resources/suites/pins.json' => 'older pins']);
        $this->siteFiles([
            'api/src/New.php' => ['site version', 'new endpoint'],
            'api/src/Extra.php' => ['site extra', null],
            'api/resources/suites/pins.json' => ['site pins', null],
        ], ['api/database/schema.sql' => 'schema']);
        $stage = $this->stage();
        self::assertSame(3, $stage['siteFiles']);
        $result = $this->service->apply('admin', false, $stage['packageId'], $stage['digest'], extensionOptions: ['syncExtensions' => false]);
        self::assertContains("This site's own files kept (3)", $result['journal']);
        self::assertSame('2.0.0', $this->service->currentVersion());
        self::assertSame('new API', file_get_contents($this->api . '/public/index.php'));
        self::assertSame('site version', file_get_contents($this->api . '/src/New.php'));
        self::assertSame('site extra', file_get_contents($this->api . '/src/Extra.php'));
        self::assertSame('site pins', file_get_contents($this->api . '/resources/suites/pins.json'));
        self::assertSame('private', file_get_contents($this->api . '/.env'));
        self::assertSame('live data', file_get_contents($this->api . '/storage/forms/site.sqlite'));
        // The next update is measured against the release's own list of files, not the site's.
        $manifest = json_decode(file_get_contents($this->api . '/manifest.json'), true);
        self::assertSame(hash('sha256', 'new endpoint'), $manifest['files']['api/src/New.php']);

        $this->service->rollback($result['backupId'], 'admin');
        self::assertSame('site edit', file_get_contents($this->api . '/src/New.php'));
        self::assertSame('older pins', file_get_contents($this->api . '/resources/suites/pins.json'));
    }

    public function testAReleaseThatChangesASitesOwnFilesIsRefusedBeforeAnythingChanges(): void
    {
        $this->siteFiles([
            'api/src/New.php' => ['site version', 'an earlier endpoint'],
            'api/VERSION.txt' => ['x', null],
        ]);
        $this->assertRefused(fn () => $this->stage(), 'cannot keep its own version of api/VERSION.txt');
        $this->siteFiles(['api/src/New.php' => ['site version', 'an earlier endpoint']]);
        $this->assertRefused(fn () => $this->stage(), 'FormLogic 2.0.0 changes files this site keeps its own version of, or relies on: api/src/New.php.');
        self::assertNull($this->service->stagedInfo());
        // A release that starts to ship a file the site added, and one that changes what it relies on.
        $this->siteFiles(['api/src/New.php' => ['site version', null]]);
        $this->assertRefused(fn () => $this->stage(), 'api/src/New.php');
        $this->siteFiles(['api/src/Extra.php' => ['site extra', null]], ['api/database/schema.sql' => 'an earlier schema']);
        $this->assertRefused(fn () => $this->stage(), 'api/database/schema.sql');

        // The list can change between the two buttons.
        unset($_ENV['UPGRADE_SITE_FILES_DIR']);
        $stage = $this->stage();
        self::assertSame(0, $stage['siteFiles']);
        $this->siteFiles(['api/src/New.php' => ['site version', 'an earlier endpoint']]);
        $this->assertRefused(fn () => $this->apply($stage), 'api/src/New.php');
    }

    public function testASitesOwnFilesMustBeTheOnesItsListNames(): void
    {
        $this->siteFiles(['api/src/New.php' => ['site version', 'new endpoint']]);
        $stage = $this->stage();
        $this->write($this->site . '/own', ['api/src/New.php' => 'something else']);
        $this->assertRefused(fn () => $this->apply($stage), 'is missing or has changed');
        $_ENV['UPGRADE_SITE_FILES_REVISION'] = str_repeat('0', 64);
        $this->assertRefused(fn () => $this->apply($stage), 'UPGRADE_SITE_FILES_REVISION');
        $_ENV['UPGRADE_SITE_FILES_DIR'] = $this->site . '/missing';
        $this->assertRefused(fn () => $this->apply($stage), 'cannot be read');
        foreach (['api/.env', 'api/storage/forms/site.sqlite', 'api/public/index.php', 'api/src/../.env', 'api/src/.hidden', 'index.html'] as $path) {
            $this->siteFiles([$path => ['x', null]]);
            $this->assertRefused(fn () => $this->apply($stage), "cannot keep its own version of {$path}");
        }
    }

    public function testAnUpdateSaysWhenTheWebServerRulesChange(): void
    {
        $this->write($this->api, $this->manifest('1.0.0', ['index.html' => 'old UI', 'api/public/index.php' => 'old API',
            '.htaccess' => 'old routing', 'zipp/.htaccess' => 'new zipp']));
        $stage = $this->stage();
        $journal = implode("\n", $this->service->apply('admin', false, $stage['packageId'], $stage['digest'], extensionOptions: ['syncExtensions' => false])['journal']);
        self::assertStringContainsString('changes the web server rules (.htaccess)', $journal);
        self::assertStringNotContainsString("site's own files", $journal);
    }

    public function testLegacyReleaseInventoryMovesBehindPublicAndStaysThereOnRollback(): void
    {
        $legacy = [
            'index.html' => 'old UI', 'assets/old.js' => 'old asset', 'VERSION' => '1.0.0',
            'engine-identity.json' => 'old engine', 'install.php' => 'old installer', 'INSTALL.txt' => 'instructions',
        ];
        $old = $this->manifest('1.0.0', $legacy + ['api/public/index.php' => 'old API']);
        $this->write($this->web, ['INSTALL.txt' => 'local notes'] + $legacy + $old);
        $backup = $this->apply($this->stage());
        self::assertFileDoesNotExist($this->web . '/assets/old.js');
        $this->service->rollback($backup, 'admin');
        self::assertSame($old['manifest.json'], file_get_contents($this->api . '/manifest.json'));
        self::assertSame($old['manifest.sig.json'], file_get_contents($this->api . '/manifest.sig.json'));
        self::assertSame('old engine', file_get_contents($this->api . '/engine-identity.json'));
        self::assertSame('local notes', file_get_contents($this->web . '/INSTALL.txt'));
        foreach (['manifest.json', 'manifest.sig.json', 'engine-identity.json', 'VERSION', 'install.php'] as $name) {
            self::assertFileDoesNotExist($this->web . '/' . $name);
        }
    }

    public function testMixedSiteNeedsExplicitRootAndLeavesUnrelatedManifestAlone(): void
    {
        $this->write($this->site, ['index.html' => 'other site', 'public/manifest.json' => '{"name":"PWA"}', 'public/.htaccess' => 'local routing']);
        $stage = $this->stage();
        try {
            $this->apply($stage);
            self::fail('Ambiguous document root should block apply.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('FORMLOGIC_WEB_ROOT', $error->getMessage());
        }
        self::assertFileDoesNotExist($this->api . '/storage/maintenance.json');
        $_ENV['FORMLOGIC_WEB_ROOT'] = $this->web;
        $backup = $this->apply($stage);
        self::assertSame('new UI', file_get_contents($this->web . '/index.html'));
        self::assertSame('other site', file_get_contents($this->site . '/index.html'));
        self::assertSame('local routing', file_get_contents($this->web . '/.htaccess'));
        self::assertFileExists($this->web . '/assets/old.js');
        $this->service->rollback($backup, 'admin');
        self::assertSame('{"name":"PWA"}', file_get_contents($this->web . '/manifest.json'));
        self::assertFileDoesNotExist($this->api . '/manifest.json');
        self::assertFileDoesNotExist($this->api . '/manifest.sig.json');
    }

    public function testStaleCleanupNeverFollowsLinkedDirectories(): void
    {
        $this->write($this->site, ['outside/old.js' => 'unrelated file']);
        if (!@symlink($this->site . '/outside', $this->web . '/assets/linked')) {
            self::markTestSkipped('Creating directory symlinks requires permission on this host.');
        }
        $this->write($this->api, $this->manifest('1.0.0', ['assets/linked/old.js' => 'old asset']));
        $this->apply($this->stage());
        self::assertSame('unrelated file', file_get_contents($this->site . '/outside/old.js'));
    }

    public function testWebFilesAreNeverCopiedThroughLinkedDestinations(): void
    {
        $this->write($this->site, ['outside/run.wasm.br' => 'unrelated file']);
        if (!@symlink($this->site . '/outside', $this->web . '/zipp')) {
            self::markTestSkipped('Creating directory symlinks requires permission on this host.');
        }
        try {
            $this->apply($this->stage());
            self::fail('An upgrade must not write through a linked asset directory.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('symbolic link', $error->getMessage());
        }
        self::assertSame('unrelated file', file_get_contents($this->site . '/outside/run.wasm.br'));
    }
}
