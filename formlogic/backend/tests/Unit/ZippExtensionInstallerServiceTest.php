<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Services\ZippExtensionInstallerService;
use FormLogic\Services\ZippExtensionLicenseService;
use PHPUnit\Framework\TestCase;

final class ZippExtensionInstallerServiceTest extends TestCase
{
    private string $tmpDir;
    private string $apiRoot;
    private string $webRoot;
    private string $releaseSk;
    private string $releasePkB64;
    private string $entitlementPem;
    private ZippExtensionLicenseService $licenseService;

    protected function setUp(): void
    {
        if (!function_exists('sodium_crypto_sign_seed_keypair')) {
            $this->markTestSkipped('libsodium extension not available');
        }
        if (!class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('PHP zip extension not available');
        }

        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fl-zipp-ext-' . bin2hex(random_bytes(5));
        $this->apiRoot = $this->tmpDir . DIRECTORY_SEPARATOR . 'api';
        $this->webRoot = $this->tmpDir . DIRECTORY_SEPARATOR . 'web';
        mkdir($this->apiRoot . DIRECTORY_SEPARATOR . 'storage', 0750, true);
        mkdir($this->webRoot, 0750, true);

        $relSeed = random_bytes(32);
        $relKp = sodium_crypto_sign_seed_keypair($relSeed);
        $this->releaseSk = sodium_crypto_sign_secretkey($relKp);
        $relPk = sodium_crypto_sign_publickey($relKp);
        $this->releasePkB64 = rtrim(strtr(base64_encode($relPk), '+/', '-_'), '=');

        $entSeed = random_bytes(32);
        $der = hex2bin('302e020100300506032b657004220420') . $entSeed;
        $this->entitlementPem = "-----BEGIN PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PRIVATE KEY-----\n";
        $this->licenseService = new ZippExtensionLicenseService(
            $this->apiRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'licenses.json',
            $this->entitlementPem,
            'zipp-ext-entitlement-test-1'
        );
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->tmpDir);
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }

    private function signDetached(string $bytes, string $keyId = 'zipp-ext-release-test-1'): string
    {
        $sig = sodium_crypto_sign_detached($bytes, $this->releaseSk);
        return json_encode([
            'formatVersion' => 1,
            'algorithm' => 'Ed25519',
            'encoding' => 'base64url-nopad',
            'keyId' => $keyId,
            'payloadSha256' => hash('sha256', $bytes),
            'signature' => rtrim(strtr(base64_encode($sig), '+/', '-_'), '='),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }

    /**
     * Build a cryptographically valid pack ZIP + manifest signature + SHA256SUMS + registry entry.
     *
     * @param array<string,string> $extraZipFiles Optional extra/unlisted files injected into the ZIP (for negative tests).
     * @return array{entry:array<string,mixed>,assets:array<string,string>}
     */
    private function buildPack(
        string $runtimeId,
        string $version,
        string $tag,
        array $extraZipFiles = [],
        bool $tamperManifestSig = false,
        bool $tamperArchiveSha = false,
    ): array {
        $licenseText = "ZIPP Runtime Extensions Proprietary Licence v1.1 (test fixture)\n";
        $noticesText = "Third-party notices\n";
        $adapterText = "export function createRuntime() { return { runtimeId: '{$runtimeId}' }; }\n";
        $wasmBytes = "\x00asm\x01\x00\x00\x00";

        $packFiles = [
            'LICENSE.txt' => $licenseText,
            'THIRD-PARTY-NOTICES.txt' => $noticesText,
            'adapter.mjs' => $adapterText,
            'runtime.wasm' => $wasmBytes,
        ];

        $inventory = [];
        foreach ($packFiles as $rel => $content) {
            $inventory[] = [
                'path' => $rel,
                'bytes' => strlen($content),
                'sha256' => hash('sha256', $content),
            ];
        }

        $manifest = [
            'manifestSchemaVersion' => 1,
            'runtimeId' => $runtimeId,
            'displayName' => $runtimeId === 'zipp-flash' ? 'ZIPP-Flash' : 'ZIPP-.NET',
            'runtimeVersion' => $version,
            'adapterApiVersion' => 1,
            'entry' => 'adapter.mjs',
            'executionModel' => 'dedicated-worker',
            'supportedInputKinds' => $runtimeId === 'zipp-flash' ? ['swf', 'zbc'] : ['pe-managed', 'vb6'],
            'optionalModules' => $runtimeId === 'zipp-dotnet' ? ['vb6' => ['entry' => 'adapter.mjs']] : [],
            'capabilities' => ['defaultGranted' => []],
            'experimental' => false,
            'license' => ZippExtensionInstallerService::PROPRIETARY_LICENSE,
            'licenseVersion' => ZippExtensionInstallerService::LICENSE_VERSION,
            'licenseSha256' => hash('sha256', $licenseText),
            'licensing' => [
                'sourceAvailable' => false,
                'commercialLicenseRequired' => true,
            ],
            'files' => $inventory,
        ];
        $manifestBytes = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        $manifestSig = $this->signDetached($tamperManifestSig ? ($manifestBytes . 'x') : $manifestBytes);

        $archiveFile = "{$runtimeId}-{$version}.zip";
        $tmpZip = $this->tmpDir . DIRECTORY_SEPARATOR . 'fixture-' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($tmpZip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        $zip->addFromString('runtime-manifest.json', $manifestBytes);
        foreach ($packFiles as $rel => $content) {
            $zip->addFromString($rel, $content);
        }
        foreach ($extraZipFiles as $rel => $content) {
            $zip->addFromString($rel, $content);
        }
        $zip->close();
        $zipBytes = (string) file_get_contents($tmpZip);
        @unlink($tmpZip);

        $archiveSha = hash('sha256', $zipBytes);
        $sumsBytes = "{$archiveSha}  {$archiveFile}\n";

        $entry = [
            'version' => $version,
            'tag' => $tag,
            'archiveFile' => $archiveFile,
            'archiveSha256' => $tamperArchiveSha ? str_repeat('0', 64) : $archiveSha,
            'archiveBytes' => strlen($zipBytes),
            'manifestSha256' => hash('sha256', $manifestBytes),
            'sumsSha256' => hash('sha256', $sumsBytes),
            'licenseSha256' => hash('sha256', $licenseText),
        ];

        return [
            'entry' => $entry,
            'assets' => [
                "{$tag}/{$archiveFile}" => $zipBytes,
                "{$tag}/SHA256SUMS" => $sumsBytes,
                "{$tag}/runtime-manifest.sig" => $manifestSig,
            ],
        ];
    }

    /**
     * @param array<string,array<string,mixed>> $runtimes
     * @param array<string,string> $assets
     */
    private function makeStubInstaller(
        array $runtimes,
        array $assets,
        int $sequence = 15,
        bool $tamperRegistrySig = false,
    ): ZippExtensionInstallerService {
        $registry = [
            'schemaVersion' => 1,
            'sequence' => $sequence,
            'repository' => ZippExtensionInstallerService::REPOSITORY_URL,
            'license' => ZippExtensionInstallerService::PROPRIETARY_LICENSE,
            'runtimes' => $runtimes,
        ];
        $registryBytes = json_encode($registry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        $registrySig = $this->signDetached($tamperRegistrySig ? ($registryBytes . 'tamper') : $registryBytes);

        $repoFiles = [
            'registry.json' => $registryBytes,
            'registry.sig' => $registrySig,
            'LICENSE-RUNTIMES.txt' => "Canonical ZIPP Runtime Extensions Proprietary Licence v1.1\n",
        ];

        $trustedKeys = [[
            'keyId' => 'zipp-ext-release-test-1',
            'algorithm' => 'Ed25519',
            'publicKeyBase64Url' => $this->releasePkB64,
            'status' => 'active',
        ]];

        return new class (
            $this->apiRoot,
            $this->webRoot,
            $this->apiRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'zipp-extensions-state.json',
            $this->licenseService,
            $trustedKeys,
            $repoFiles,
            $assets
        ) extends ZippExtensionInstallerService {
            /** @var array<string,string> */
            private array $repoFiles;
            /** @var array<string,string> */
            private array $releaseAssets;

            /**
             * @param list<array{keyId:string,algorithm:string,publicKeyBase64Url:string,status:string}> $trustedKeys
             * @param array<string,string> $repoFiles
             * @param array<string,string> $releaseAssets
             */
            public function __construct(
                string $apiRoot,
                string $webRoot,
                string $statePath,
                ZippExtensionLicenseService $licenseService,
                array $trustedKeys,
                array $repoFiles,
                array $releaseAssets,
            ) {
                parent::__construct($apiRoot, $webRoot, $statePath, $licenseService, $trustedKeys);
                $this->repoFiles = $repoFiles;
                $this->releaseAssets = $releaseAssets;
            }

            protected function fetchRepoFile(string $relPath): string
            {
                $clean = ltrim($relPath, '/');
                if (!isset($this->repoFiles[$clean])) {
                    throw new \RuntimeException("Stub repo file not found: {$clean}");
                }
                return $this->repoFiles[$clean];
            }

            protected function fetchReleaseAssetBytes(string $tag, string $fileName, bool $optional, int $maxBytes): ?string
            {
                $key = "{$tag}/{$fileName}";
                if (!isset($this->releaseAssets[$key])) {
                    if ($optional) {
                        return null;
                    }
                    throw new \RuntimeException("Stub release asset not found: {$key}");
                }
                return $this->releaseAssets[$key];
            }

            protected function downloadReleaseAssetToFile(string $tag, string $fileName, string $destPath, int $maxBytes): void
            {
                $key = "{$tag}/{$fileName}";
                if (!isset($this->releaseAssets[$key])) {
                    throw new \RuntimeException("Stub release asset not found: {$key}");
                }
                file_put_contents($destPath, $this->releaseAssets[$key]);
            }
        };
    }

    public function testRequiresExplicitLicenseAcceptanceBeforeInstalling(): void
    {
        $flash = $this->buildPack('zipp-flash', '0.0.3', 'flash-v0.0.3');
        $installer = $this->makeStubInstaller(['zipp-flash' => $flash['entry']], $flash['assets']);

        $initial = $installer->status(false);
        $this->assertSame(0, $initial['installedCount']);
        $this->assertFalse($initial['licenseAccepted']);
        $this->assertFalse($installer->runtimeConfig()['installed']);

        try {
            $installer->install(['zipp-flash'], false, true, 'admin-1');
            $this->fail('Expected InvalidArgumentException when license is not accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('LicenseRef-ZIPP-Runtime-Proprietary', $e->getMessage());
        }
        $this->assertDirectoryDoesNotExist($this->webRoot . DIRECTORY_SEPARATOR . 'extensions');
    }

    public function testFullInstallUpgradeEntitlementAndRemoveLifecycle(): void
    {
        $flashV3 = $this->buildPack('zipp-flash', '0.0.3', 'flash-v0.0.3');
        $dotnetV2 = $this->buildPack('zipp-dotnet', '0.0.2', 'dotnet-v0.0.2');

        $issued = $this->licenseService->issue([
            'customerId' => 'CUST-SITE-1',
            'audience' => 'formlogic',
            'usageClass' => 'formlogic-hosted',
            'allowedRuntimes' => ['zipp-flash', 'zipp-dotnet'],
            'allowedModules' => ['vb6'],
            'validDays' => 365,
        ], 'admin-1');

        $installer = $this->makeStubInstaller(
            [
                'zipp-flash' => $flashV3['entry'],
                'zipp-dotnet' => $dotnetV2['entry'],
            ],
            array_merge($flashV3['assets'], $dotnetV2['assets']),
            15
        );

        $result = $installer->install(
            ['zipp-flash', 'zipp-dotnet'],
            true,
            true,
            'admin-1',
            'admin-panel',
            true,
            false,
            $issued['token']
        );

        $this->assertCount(2, $result['installed']);
        $this->assertTrue($result['status']['licenseAccepted']);
        $this->assertSame(2, $result['status']['installedCount']);
        $this->assertTrue($result['status']['catalogueReady']);
        $this->assertTrue($result['status']['settings']['entitlementConfigured']);
        $this->assertTrue($result['status']['settings']['entitlementValid']);

        // Files written into <webRoot>/extensions/
        $extDir = $this->webRoot . DIRECTORY_SEPARATOR . 'extensions';
        $this->assertFileExists($extDir . DIRECTORY_SEPARATOR . 'catalogue.json');
        $this->assertFileExists($extDir . DIRECTORY_SEPARATOR . '.htaccess');
        $this->assertFileExists($extDir . DIRECTORY_SEPARATOR . 'LICENSE-RUNTIMES.txt');
        $this->assertFileExists($extDir . DIRECTORY_SEPARATOR . 'zipp-flash' . DIRECTORY_SEPARATOR . '0.0.3' . DIRECTORY_SEPARATOR . 'adapter.mjs');
        $this->assertFileExists($extDir . DIRECTORY_SEPARATOR . 'zipp-dotnet' . DIRECTORY_SEPARATOR . '0.0.2' . DIRECTORY_SEPARATOR . 'runtime.wasm');

        $catalogue = json_decode((string) file_get_contents($extDir . DIRECTORY_SEPARATOR . 'catalogue.json'), true);
        $this->assertIsArray($catalogue);
        $this->assertSame(1, $catalogue['catalogueSchemaVersion']);
        $this->assertArrayHasKey('zipp-flash', $catalogue['runtimes']);
        $this->assertSame('0.0.3', $catalogue['runtimes']['zipp-flash']['version']);

        // Public runtimeConfig returns installed config + verified token (no private fields)
        $cfg = $installer->runtimeConfig();
        $this->assertTrue($cfg['installed']);
        $this->assertSame('/extensions/catalogue.json', $cfg['catalogueUrl']);
        $this->assertTrue($cfg['preAcceptedLicense']);
        $this->assertSame($issued['token'], $cfg['entitlementToken']);

        // Server-side licence acceptance audit trail mirrored into ZippExtensionLicenseService
        $overview = $this->licenseService->overview();
        $this->assertGreaterThanOrEqual(2, count($overview['acceptances']));

        // Simulate new release flash-v0.0.4 at sequence 16 and refresh during FormLogic upgrade
        $flashV4 = $this->buildPack('zipp-flash', '0.0.4', 'flash-v0.0.4');
        $installerV4 = $this->makeStubInstaller(
            [
                'zipp-flash' => $flashV4['entry'],
                'zipp-dotnet' => $dotnetV2['entry'],
            ],
            array_merge($flashV4['assets'], $dotnetV2['assets']),
            16
        );
        $remoteStatus = $installerV4->status(true);
        $this->assertSame(1, $remoteStatus['updatesAvailable']);

        $refresh = $installerV4->refreshInstalledIfAccepted('upgrade-cli', true);
        $this->assertFalse($refresh['skipped']);
        $this->assertFileExists($extDir . DIRECTORY_SEPARATOR . 'zipp-flash' . DIRECTORY_SEPARATOR . '0.0.4' . DIRECTORY_SEPARATOR . 'adapter.mjs');
        $this->assertDirectoryDoesNotExist($extDir . DIRECTORY_SEPARATOR . 'zipp-flash' . DIRECTORY_SEPARATOR . '0.0.3');

        // Partial remove leaves zipp-flash intact
        $afterOne = $installerV4->remove(['zipp-dotnet'], 'admin-1');
        $this->assertSame(['zipp-flash'], $afterOne['status']['installedRuntimes']);
        $this->assertDirectoryDoesNotExist($extDir . DIRECTORY_SEPARATOR . 'zipp-dotnet');

        // Remove all restores core-only mode
        $afterAll = $installerV4->remove(null, 'admin-1');
        $this->assertSame(0, $afterAll['status']['installedCount']);
        $this->assertFalse($installerV4->runtimeConfig()['installed']);
        $this->assertDirectoryDoesNotExist($extDir);
    }

    public function testRejectsTamperedRegistrySignatureAndRollbackSequence(): void
    {
        $flash = $this->buildPack('zipp-flash', '0.0.3', 'flash-v0.0.3');

        $tampered = $this->makeStubInstaller(['zipp-flash' => $flash['entry']], $flash['assets'], 15, true);
        try {
            $tampered->install(['zipp-flash'], true, true, 'admin-1');
            $this->fail('Expected tampered registry.sig rejection');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('registry.sig', $e->getMessage());
        }

        $rollback = $this->makeStubInstaller(['zipp-flash' => $flash['entry']], $flash['assets'], 10, false);
        try {
            $rollback->install(['zipp-flash'], true, true, 'admin-1');
            $this->fail('Expected rollback sequence rejection');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('rollback', strtolower($e->getMessage()));
        }
    }

    public function testRejectsTamperedArchiveTamperedManifestSigZipSlipAndForbiddenPhp(): void
    {
        // 1. Tampered archive SHA-256
        $badSha = $this->buildPack('zipp-flash', '0.0.3', 'flash-v0.0.3', [], false, true);
        $i1 = $this->makeStubInstaller(['zipp-flash' => $badSha['entry']], $badSha['assets']);
        try {
            $i1->install(['zipp-flash'], true, true, 'admin-1');
            $this->fail('Expected archive SHA-256 mismatch');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('SHA-256 mismatch', $e->getMessage());
        }

        // 2. Tampered runtime-manifest.sig
        $badSig = $this->buildPack('zipp-flash', '0.0.3', 'flash-v0.0.3', [], true, false);
        $i2 = $this->makeStubInstaller(['zipp-flash' => $badSig['entry']], $badSig['assets']);
        try {
            $i2->install(['zipp-flash'], true, true, 'admin-1');
            $this->fail('Expected runtime-manifest.sig rejection');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('runtime-manifest.sig', $e->getMessage());
        }

        // 3. Zip-slip traversal path
        $zipSlip = $this->buildPack('zipp-flash', '0.0.3', 'flash-v0.0.3', ['../escape.js' => 'alert(1)']);
        $i3 = $this->makeStubInstaller(['zipp-flash' => $zipSlip['entry']], $zipSlip['assets']);
        try {
            $i3->install(['zipp-flash'], true, true, 'admin-1');
            $this->fail('Expected zip-slip rejection');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('unsafe path segment', strtolower($e->getMessage()));
        }

        // 4. Forbidden PHP file inside ZIP
        $phpPack = $this->buildPack('zipp-flash', '0.0.3', 'flash-v0.0.3', ['shell.php' => '<?php phpinfo();']);
        $i4 = $this->makeStubInstaller(['zipp-flash' => $phpPack['entry']], $phpPack['assets']);
        try {
            $i4->install(['zipp-flash'], true, true, 'admin-1');
            $this->fail('Expected forbidden PHP file rejection');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('forbidden file', strtolower($e->getMessage()));
        }
    }

    public function testAcceptedLicenseWithoutCommercialKeyMintsVerifiableLocalAcceptanceToken(): void
    {
        // Use a license service WITHOUT a private signing key (typical self-hosted / local install).
        $unconfiguredLic = new ZippExtensionLicenseService(
            $this->apiRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'licenses-unconf.json',
            ''
        );
        $flash = $this->buildPack('zipp-flash', '0.0.3', 'flash-v0.0.3');
        $dotnet = $this->buildPack('zipp-dotnet', '0.0.2', 'dotnet-v0.0.2');

        $origLic = $this->licenseService;
        $this->licenseService = $unconfiguredLic;
        try {
            $installer = $this->makeStubInstaller(
                ['zipp-flash' => $flash['entry'], 'zipp-dotnet' => $dotnet['entry']],
                array_merge($flash['assets'], $dotnet['assets']),
                15
            );
            $res = $installer->install(['zipp-flash', 'zipp-dotnet'], true, true, 'local-admin', 'admin');
            $this->assertTrue($res['status']['active']);
            $this->assertSame('license-accepted', $res['status']['authorizationMode']);

            $cfg = $installer->runtimeConfig();
            $this->assertTrue($cfg['installed']);
            $this->assertTrue($cfg['active']);
            $this->assertSame('license-accepted', $cfg['authorizationMode']);
            $this->assertIsArray($cfg['entitlementToken']);
            $this->assertIsArray($cfg['trustedEntitlementKeys']);
            $this->assertCount(1, $cfg['trustedEntitlementKeys']);

            // Verify Ed25519 signature and claims match SoftN @softn/container requirements.
            $key = $cfg['trustedEntitlementKeys'][0];
            $tok = $cfg['entitlementToken'];
            $this->assertSame($key['keyId'], $tok['keyId']);
            $pad = static fn (string $s): string => base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
            $payloadBytes = $pad($tok['payloadBase64Url']);
            $sigBytes = $pad($tok['signature']);
            $pkBytes = $pad($key['publicKeyBase64Url']);
            $this->assertTrue(sodium_crypto_sign_verify_detached($sigBytes, $payloadBytes, $pkBytes));

            $claims = json_decode($payloadBytes, true);
            $this->assertSame('formlogic', $claims['aud']);
            $this->assertSame('commercial-self-hosted', $claims['usageClass']);
            $this->assertSame('LicenseRef-ZIPP-Runtime-Proprietary', $claims['licenseIdentifier']);
            $this->assertSame('1.1', $claims['licenseVersion']);
            $this->assertContains('zipp-flash', $claims['allowedRuntimes']);
            $this->assertContains('zipp-dotnet', $claims['allowedRuntimes']);
            $this->assertContains('vb6', $claims['allowedModules']);

            // Must NOT pass official Website Live Pty Ltd commercial verifier.
            $this->assertFalse($unconfiguredLic->verify($tok)['valid']);
        } finally {
            $this->licenseService = $origLic;
        }
    }
}
