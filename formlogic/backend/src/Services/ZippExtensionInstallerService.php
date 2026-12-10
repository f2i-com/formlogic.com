<?php

declare(strict_types=1);

namespace FormLogic\Services;

use FormLogic\Support\Environment;

/**
 * Cryptographically verified installer, updater, and runtime configuration
 * manager for proprietary ZIPP Runtime Extension packs distributed from
 * `https://github.com/f2i-com/zipp-extensions`.
 *
 * Security & licensing invariants:
 *  - Core FormLogic releases remain 100% Apache-2.0 and NEVER bundle
 *    proprietary runtime packs. Operators explicitly opt in and accept
 *    `LicenseRef-ZIPP-Runtime-Proprietary` before packs are downloaded.
 *  - Every download is pinned strictly to `f2i-com/zipp-extensions` over HTTPS
 *    with manual per-hop redirect host allowlisting.
 *  - `registry.json` is verified against detached Ed25519 `registry.sig` using
 *    the pinned release public key (`zipp-ext-release-2026-1`) BEFORE JSON
 *    parsing, with monotonic anti-rollback `sequence` checks.
 *  - Each pack archive is verified against `registry.json` SHA-256 + byte
 *    length, `SHA256SUMS`, safe ZIP extraction limits (zip-slip, symlinks,
 *    compression-bomb, forbidden/secret scans), detached Ed25519
 *    `runtime-manifest.sig`, bidirectional file inventory, and `LICENSE.txt`
 *    SHA-256 before being atomically swapped into `<webRoot>/extensions/`.
 */
class ZippExtensionInstallerService
{
    public const REPOSITORY = 'f2i-com/zipp-extensions';
    public const REPOSITORY_URL = 'https://github.com/' . self::REPOSITORY;
    public const RELEASE_KEY_ID = 'zipp-ext-release-2026-1';
    public const RELEASE_PUBLIC_KEY_B64URL = 'GbZ9wrpnTokQtWq2wOy-I7VwMiKsagBxdLvpi6Pj8Zg';
    public const MIN_REGISTRY_SEQUENCE = 14;

    public const PROPRIETARY_LICENSE = ZippExtensionLicenseService::LICENSE_IDENTIFIER;
    public const LICENSE_VERSION = ZippExtensionLicenseService::LICENSE_VERSION;
    public const LICENSE_SHA256 = ZippExtensionLicenseService::LICENSE_SHA256;
    public const LICENSE_URL = ZippExtensionLicenseService::LICENSE_URL;

    /** @var list<string> */
    public const ALLOWLISTED_RUNTIMES = ZippExtensionLicenseService::RUNTIMES;

    /** Default stable packs selected when an operator opts in (excludes experimental zipp-ios). */
    /** @var list<string> */
    public const DEFAULT_INSTALL_RUNTIMES = [
        'zipp-dotnet',
        'zipp-flash',
        'zipp-android',
        'zipp-office',
        'zipp-bi',
    ];

    private const MAX_TEXT_BYTES = 4 * 1024 * 1024;
    private const MAX_ARCHIVE_BYTES = 128 * 1024 * 1024;
    private const MAX_ZIP_ENTRIES = 256;
    private const MAX_SINGLE_FILE_BYTES = 64 * 1024 * 1024;
    private const MAX_TOTAL_EXPANDED_BYTES = 128 * 1024 * 1024;
    private const MAX_COMPRESSION_RATIO = 200;

    /** @var list<string> */
    private const ALLOWED_HOSTS = [
        'api.github.com',
        'github.com',
        'raw.githubusercontent.com',
        'release-assets.githubusercontent.com',
        'objects.githubusercontent.com',
    ];

    /** @var list<string> */
    private const FORBIDDEN_PATH_PATTERNS = [
        '/(?:^|\/)\.(?:git|github)(?:\/|$)/i',
        '/(?:^|\/)(?:src|crates|target|node_modules|fixtures|third-party-(?:apps|apks)|pkg-compiler|pkg-decompiler|pkg-build|toolchain)(?:\/|$)/i',
        '/\.(?:php\d?|phtml|phar|phps|cgi|pl|asp|aspx|jsp|rs|map|pdb|dwp|pem|key|priv|p12|pfx|exe|dll|apk|dex|ipa|swf|abf|pbix|pbit|mdb|accdb|xlsx|xlsm|xlsb|xls)$/i',
        '/(?:^|\/)Cargo\.(?:toml|lock)$/i',
        '/(?:^|\/)\.env(?:\.|$)/i',
    ];

    /** @var list<string> */
    private const SECRET_PATTERNS = [
        '/-----BEGIN (?:[A-Z ]+ )?PRIVATE KEY-----/',
        '/\b(?:ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{30,}\b/',
        '/\bgithub_pat_[A-Za-z0-9_]{30,}\b/',
        '/\bAKIA[0-9A-Z]{16}\b/',
    ];

    /** Static catalog metadata for displaying available packs before querying GitHub. */
    public const RUNTIME_CATALOG = [
        'zipp-dotnet' => [
            'displayName' => 'ZIPP-.NET',
            'description' => '.NET WinForms / CIL (.exe, .dll) with lazy Classic VB6 submodule',
            'formats' => ['pe-managed', 'vb6'],
            'optionalModules' => ['vb6'],
            'experimental' => false,
        ],
        'zipp-flash' => [
            'displayName' => 'ZIPP-Flash',
            'description' => 'Player-only Flash AVM1/AVM2 (.swf, .zbc) WebAssembly runtime',
            'formats' => ['swf', 'zbc'],
            'optionalModules' => [],
            'experimental' => false,
        ],
        'zipp-android' => [
            'displayName' => 'ZIPP-Android',
            'description' => 'Dedicated-Worker APK / DEX / JAR runtime',
            'formats' => ['apk', 'dex', 'jar'],
            'optionalModules' => [],
            'experimental' => false,
        ],
        'zipp-office' => [
            'displayName' => 'ZIPP-Office',
            'description' => 'Clean-room VBA, Access (.mdb, .accdb) & Excel (.xlsx, .xlsm, .xlsb, .xls) runtime',
            'formats' => ['vba-source', 'vba-project', 'vba-project-bin', 'access-bundle', 'mdb', 'accdb', 'xlsx', 'xlsm', 'xlsb', 'xls'],
            'optionalModules' => ['access', 'excel'],
            'experimental' => false,
        ],
        'zipp-bi' => [
            'displayName' => 'ZIPP-BI',
            'description' => 'Clean-room PBIP/PBIR/TMDL & native BI analytics runtime (DAX, Power Query M)',
            'formats' => ['pbip-zip', 'bi-native', 'pbix', 'pbit'],
            'optionalModules' => [],
            'experimental' => false,
        ],
        'zipp-ios' => [
            'displayName' => 'ZIPP-iOS',
            'description' => 'Experimental ARM64 research runtime for authorised unencrypted binaries only',
            'formats' => ['ipa', 'macho-arm64'],
            'optionalModules' => [],
            'experimental' => true,
        ],
    ];

    private string $apiRoot;
    private ?string $webRootOverride;
    private string $statePath;
    private ZippExtensionLicenseService $licenseService;
    /** @var list<array{keyId:string,algorithm:string,publicKeyBase64Url:string,status:string}> */
    private array $trustedReleaseKeys;

    /**
     * @param list<array{keyId:string,algorithm:string,publicKeyBase64Url:string,status:string}>|null $trustedReleaseKeys
     */
    public function __construct(
        ?string $apiRoot = null,
        ?string $webRootOverride = null,
        ?string $statePath = null,
        ?ZippExtensionLicenseService $licenseService = null,
        ?array $trustedReleaseKeys = null,
    ) {
        $this->apiRoot = rtrim($apiRoot ?? dirname(__DIR__, 2), '/\\');
        $this->webRootOverride = $webRootOverride !== null ? rtrim($webRootOverride, '/\\') : null;
        $this->statePath = $statePath ?? ($this->apiRoot . '/storage/zipp-extensions-state.json');
        $this->licenseService = $licenseService ?? new ZippExtensionLicenseService($this->apiRoot . '/storage/zipp-extension-licenses.json');
        $this->trustedReleaseKeys = $trustedReleaseKeys ?? [[
            'keyId' => self::RELEASE_KEY_ID,
            'algorithm' => 'Ed25519',
            'publicKeyBase64Url' => self::RELEASE_PUBLIC_KEY_B64URL,
            'status' => 'active',
        ]];
    }

    /** Plain-language summary displayed alongside the licence acceptance checkbox. */
    public static function licenseMetadata(): array
    {
        return [
            'identifier' => self::PROPRIETARY_LICENSE,
            'version' => self::LICENSE_VERSION,
            'sha256' => self::LICENSE_SHA256,
            'url' => self::LICENSE_URL,
            'repository' => self::REPOSITORY_URL,
            'licensor' => ZippExtensionLicenseService::LICENSOR_NAME,
            'abn' => ZippExtensionLicenseService::LICENSOR_ABN,
            'acn' => ZippExtensionLicenseService::LICENSOR_ACN,
            'summaryPoints' => [
                'Open-source core stays open source: ZIPP Core, SoftN Core, and FormLogic remain free to use without installing these packs.',
                'Proprietary runtime packs: Compiled WebAssembly packs for ZIPP-.NET/VB6, ZIPP-Flash, ZIPP-Android, ZIPP-Office, ZIPP-BI, and ZIPP-iOS are proprietary to Website Live Pty Ltd (ABN 71 656 677 280).',
                'Free local non-commercial dev & 30-day evaluation: Free for personal/educational local development in official SoftN/OAIY distributions, plus one 30-day internal non-production commercial evaluation.',
                'Production & public hosting requires a commercial licence: Any public or production hosting (commercial or non-commercial) requires an appropriate licence and signed entitlement token from https://formlogic.com.',
                'You own your apps and data: Your applications, source code, and data remain yours with no royalties.',
            ],
        ];
    }

    /** Resolve the web-root directory where `/extensions/` is served from. */
    public function resolveWebRoot(): ?string
    {
        if ($this->webRootOverride !== null && $this->webRootOverride !== '') {
            return $this->webRootOverride;
        }
        $override = $this->readEnv('FORMLOGIC_WEB_ROOT');
        if ($override !== '' && is_dir($override)) {
            return realpath($override) ?: rtrim($override, '/\\');
        }
        if (strtolower(basename($this->apiRoot)) === 'api' && is_file(dirname($this->apiRoot) . DIRECTORY_SEPARATOR . 'index.html')) {
            return dirname($this->apiRoot);
        }
        $uiPublic = dirname($this->apiRoot) . DIRECTORY_SEPARATOR . 'ui' . DIRECTORY_SEPARATOR . 'public';
        if (is_dir($uiPublic)) {
            return realpath($uiPublic) ?: $uiPublic;
        }
        $uiDist = dirname($this->apiRoot) . DIRECTORY_SEPARATOR . 'ui' . DIRECTORY_SEPARATOR . 'dist';
        if (is_file($uiDist . DIRECTORY_SEPARATOR . 'index.html')) {
            return realpath($uiDist) ?: $uiDist;
        }
        return null;
    }

    public function extensionsDir(): ?string
    {
        $webRoot = $this->resolveWebRoot();
        return $webRoot !== null ? $webRoot . DIRECTORY_SEPARATOR . 'extensions' : null;
    }

    /**
     * Admin status payload: installed runtimes, licence acceptance state,
     * site runtime settings, and (when $checkRemote is true) latest signed
     * versions available from `f2i-com/zipp-extensions`.
     */
    public function status(bool $checkRemote = false): array
    {
        $state = $this->readState();
        $remoteRegistry = null;
        $remoteError = null;
        if ($checkRemote) {
            try {
                $remoteRegistry = $this->fetchSignedRegistry($state['lastRegistrySequence']);
            } catch (\Throwable $e) {
                $remoteError = $e->getMessage();
            }
        }
        return $this->buildStatus($state, $remoteRegistry, $remoteError, $checkRemote);
    }

    /**
     * Build the admin status payload from persisted state and an optional
     * already-verified remote registry snapshot (so single-pack updates keep
     * showing available updates on other packs without an extra GitHub call).
     *
     * @param array<string, mixed> $state
     * @param array<string, mixed>|null $remoteRegistry
     */
    private function buildStatus(array $state, ?array $remoteRegistry, ?string $remoteError, bool $checkRemote): array
    {
        $extDir = $this->extensionsDir();
        $catalogue = $extDir !== null ? $this->readInstalledCatalogue($extDir) : null;
        $installedRuntimes = is_array($catalogue['runtimes'] ?? null) ? $catalogue['runtimes'] : [];

        $packs = [];
        $updatesAvailable = 0;
        foreach (self::ALLOWLISTED_RUNTIMES as $id) {
            $meta = self::RUNTIME_CATALOG[$id];
            $inst = is_array($installedRuntimes[$id] ?? null) ? $installedRuntimes[$id] : null;
            $rem = is_array($remoteRegistry['runtimes'][$id] ?? null) ? $remoteRegistry['runtimes'][$id] : null;
            $instVer = is_string($inst['version'] ?? null) ? $inst['version'] : null;
            $remVer = is_string($rem['version'] ?? null) ? $rem['version'] : null;
            $hasUpdate = $instVer !== null && $remVer !== null && (
                $instVer !== $remVer ||
                strtolower((string) ($inst['archiveSha256'] ?? '')) !== strtolower((string) ($rem['archiveSha256'] ?? ''))
            );
            if ($hasUpdate) {
                $updatesAvailable++;
            }
            $packs[] = [
                'runtimeId' => $id,
                'displayName' => $inst['displayName'] ?? $meta['displayName'],
                'description' => $meta['description'],
                'formats' => $inst['formats'] ?? ($rem['formats'] ?? $meta['formats']),
                'optionalModules' => $inst['optionalModules'] ?? ($rem['optionalModules'] ?? $meta['optionalModules']),
                'experimental' => (bool) ($inst['experimental'] ?? ($rem['experimental'] ?? $meta['experimental'])),
                'installed' => $inst !== null,
                'installedVersion' => $instVer,
                'installedTag' => is_string($inst['tag'] ?? null) ? $inst['tag'] : null,
                'installedAt' => is_string($state['installed'][$id]['installedAt'] ?? null) ? $state['installed'][$id]['installedAt'] : null,
                'latestVersion' => $remVer,
                'latestTag' => is_string($rem['tag'] ?? null) ? $rem['tag'] : null,
                'latestArchiveBytes' => is_int($rem['archiveBytes'] ?? null) ? $rem['archiveBytes'] : null,
                'updateAvailable' => $hasUpdate,
            ];
        }

        $acceptance = $state['licenseAcceptance'];
        $acceptedCurrent = is_array($acceptance)
            && ($acceptance['authorityConfirmed'] ?? false) === true
            && hash_equals(self::LICENSE_SHA256, strtolower((string) ($acceptance['licenseSha256'] ?? '')));

        $tokenInfo = $this->siteEntitlementStatus($state);
        $installedIds = array_values(array_keys($installedRuntimes));
        $auth = $this->resolveRuntimeAuthorization($state, $installedIds, $acceptedCurrent, false);

        return [
            'supported' => $extDir !== null,
            'webRootResolved' => $extDir !== null,
            'sodiumAvailable' => function_exists('sodium_crypto_sign_verify_detached'),
            'curlAvailable' => extension_loaded('curl'),
            'zipAvailable' => class_exists(\ZipArchive::class),
            'installedCount' => count($installedRuntimes),
            'installedRuntimes' => $installedIds,
            'catalogueReady' => $catalogue !== null && $installedRuntimes !== [],
            'catalogueUrl' => '/extensions/catalogue.json',
            'active' => $auth['active'],
            'authorizationMode' => $auth['mode'],
            'updatesAvailable' => $updatesAvailable,
            'checkedRemote' => $checkRemote && $remoteRegistry !== null,
            'remoteRegistrySequence' => is_int($remoteRegistry['sequence'] ?? null) ? $remoteRegistry['sequence'] : null,
            'remoteError' => $remoteError,
            'license' => self::licenseMetadata(),
            'licenseAcceptance' => $acceptance,
            'licenseAccepted' => $acceptedCurrent,
            'settings' => [
                'autoUpdateOnUpgrade' => (bool) ($state['autoUpdateOnUpgrade'] ?? true),
                'allowExperimental' => (bool) ($state['allowExperimental'] ?? false),
                'entitlementConfigured' => $tokenInfo['configured'],
                'entitlementSource' => $tokenInfo['source'],
                'entitlementValid' => $tokenInfo['valid'],
                'entitlementReason' => $tokenInfo['reason'],
                'entitlementClaims' => $tokenInfo['claims'],
            ],
            'packs' => $packs,
        ];
    }

    /** Compact summary for AdminUpgrade status payloads (no network calls). */
    public function upgradeSummary(): array
    {
        $st = $this->status(false);
        return [
            'supported' => $st['supported'],
            'installedCount' => $st['installedCount'],
            'installedRuntimes' => $st['installedRuntimes'],
            'licenseAccepted' => $st['licenseAccepted'],
            'autoUpdateOnUpgrade' => $st['settings']['autoUpdateOnUpgrade'],
            'license' => [
                'identifier' => self::PROPRIETARY_LICENSE,
                'version' => self::LICENSE_VERSION,
                'sha256' => self::LICENSE_SHA256,
                'url' => self::LICENSE_URL,
                'licensor' => ZippExtensionLicenseService::LICENSOR_NAME,
                'abn' => ZippExtensionLicenseService::LICENSOR_ABN,
            ],
        ];
    }

    /**
     * Public, runtime-safe configuration passed to the sandboxed SoftN
     * container frame (`HostedAppFrame` → `formlogic:init.extensionRuntime`).
     * Never exposes private keys, file paths, or admin notes.
     */
    public function runtimeConfig(): array
    {
        $extDir = $this->extensionsDir();
        $catalogue = $extDir !== null ? $this->readInstalledCatalogue($extDir) : null;
        $installedRuntimes = is_array($catalogue['runtimes'] ?? null) ? array_values(array_keys($catalogue['runtimes'])) : [];
        if ($catalogue === null || $installedRuntimes === []) {
            return [
                'installed' => false,
                'active' => false,
                'authorizationMode' => 'unlicensed',
                'catalogueUrl' => '/extensions/catalogue.json',
                'installedRuntimes' => [],
                'allowExperimental' => false,
                'preAcceptedLicense' => false,
                'entitlementToken' => null,
                'trustedEntitlementKeys' => null,
            ];
        }

        $state = $this->readState();
        $acceptance = $state['licenseAcceptance'];
        $acceptedCurrent = is_array($acceptance)
            && ($acceptance['authorityConfirmed'] ?? false) === true
            && hash_equals(self::LICENSE_SHA256, strtolower((string) ($acceptance['licenseSha256'] ?? '')));
        $auth = $this->resolveRuntimeAuthorization($state, $installedRuntimes, $acceptedCurrent, true);

        return [
            'installed' => true,
            'active' => $auth['active'],
            'authorizationMode' => $auth['mode'],
            'catalogueUrl' => '/extensions/catalogue.json',
            'installedRuntimes' => $installedRuntimes,
            'allowExperimental' => (bool) ($state['allowExperimental'] ?? false),
            'preAcceptedLicense' => $acceptedCurrent,
            'entitlementToken' => $auth['entitlementToken'],
            'trustedEntitlementKeys' => $auth['trustedEntitlementKeys'],
        ];
    }

    /**
     * Download, Ed25519-verify, and atomically install/update selected ZIPP
     * Runtime Extension packs from `f2i-com/zipp-extensions`.
     *
     * Requires either prior acceptance of the current licence SHA-256 or
     * explicit `acceptLicense: true` + `authorityConfirmed: true`.
     *
     * @param list<string>|null $requestedRuntimes
     */
    public function install(
        ?array $requestedRuntimes,
        bool $acceptLicense,
        bool $authorityConfirmed,
        string $actor,
        string $source = 'admin',
        ?bool $autoUpdateOnUpgrade = null,
        ?bool $allowExperimental = null,
        mixed $entitlementToken = null,
        bool $mergeWithInstalled = true,
    ): array {
        $this->assertCapabilitiesAvailable();
        $extDir = $this->extensionsDir();
        if ($extDir === null) {
            throw new \RuntimeException('Web root could not be resolved. Set FORMLOGIC_WEB_ROOT in backend/.env.');
        }

        $state = $this->readState();
        $alreadyAccepted = is_array($state['licenseAcceptance'] ?? null)
            && ($state['licenseAcceptance']['authorityConfirmed'] ?? false) === true
            && hash_equals(self::LICENSE_SHA256, strtolower((string) ($state['licenseAcceptance']['licenseSha256'] ?? '')));

        if (!$alreadyAccepted && (!$acceptLicense || !$authorityConfirmed)) {
            throw new \InvalidArgumentException(
                'You must read and accept the ZIPP Runtime Extensions Proprietary Licence (' . self::PROPRIETARY_LICENSE . ' v' . self::LICENSE_VERSION . ') and confirm authority to bind your organisation before installing.'
            );
        }

        // Validate optional entitlement token before doing any network downloads.
        $validatedToken = null;
        if ($entitlementToken !== null && $entitlementToken !== '') {
            $validatedToken = $this->validateSiteEntitlementTokenInput($entitlementToken);
        }

        $runtimes = $this->normalizeRuntimeSelection($requestedRuntimes);
        if ($runtimes === []) {
            throw new \InvalidArgumentException('Select at least one ZIPP Runtime Extension to install.');
        }

        @set_time_limit(300);

        return $this->withLock(function () use (
            $extDir,
            $runtimes,
            $acceptLicense,
            $authorityConfirmed,
            $alreadyAccepted,
            $actor,
            $source,
            $autoUpdateOnUpgrade,
            $allowExperimental,
            $validatedToken,
            $mergeWithInstalled,
        ): array {
            $state = $this->readState();
            $registry = $this->fetchSignedRegistry($state['lastRegistrySequence']);
            $existingCatalogue = $this->readInstalledCatalogue($extDir);
            $catalogueRuntimes = ($mergeWithInstalled && is_array($existingCatalogue['runtimes'] ?? null))
                ? $existingCatalogue['runtimes']
                : [];

            // Download & verify each requested pack into a staging directory first.
            $installedNow = [];
            $sampleLicenseBytes = null;
            foreach ($runtimes as $runtimeId) {
                $regEntry = $registry['runtimes'][$runtimeId] ?? null;
                if (!is_array($regEntry)) {
                    throw new \RuntimeException("Runtime \"{$runtimeId}\" is not published in the signed zipp-extensions registry.");
                }
                if ($this->isReleaseRevoked($registry, $runtimeId, (string) ($regEntry['tag'] ?? ''))) {
                    throw new \RuntimeException("Release {$regEntry['tag']} for {$runtimeId} is listed in revokedReleases.");
                }

                $packResult = $this->downloadVerifyAndStagePack($extDir, $runtimeId, $regEntry);
                $catalogueRuntimes[$runtimeId] = $packResult['catalogueEntry'];
                if ($sampleLicenseBytes === null || ($packResult['licenseVersion'] ?? '') === self::LICENSE_VERSION) {
                    $sampleLicenseBytes = $packResult['licenseBytes'];
                }
                $nowIso = gmdate('Y-m-d\TH:i:s\Z');
                $state['installed'][$runtimeId] = [
                    'version' => $packResult['catalogueEntry']['version'],
                    'tag' => $packResult['catalogueEntry']['tag'],
                    'archiveSha256' => $packResult['catalogueEntry']['archiveSha256'],
                    'manifestSha256' => $packResult['catalogueEntry']['manifestSha256'],
                    'licenseVersion' => $packResult['catalogueEntry']['licenseVersion'] ?? self::LICENSE_VERSION,
                    'licenseSha256' => $packResult['catalogueEntry']['licenseSha256'],
                    'experimental' => $packResult['catalogueEntry']['experimental'],
                    'installedAt' => $nowIso,
                    'installedBy' => $actor,
                ];
                $installedNow[] = [
                    'runtimeId' => $runtimeId,
                    'version' => $packResult['catalogueEntry']['version'],
                    'tag' => $packResult['catalogueEntry']['tag'],
                ];
            }

            // Ensure top-level LICENSE-RUNTIMES.txt, .htaccess, and catalogue.json are written atomically.
            $canonicalLicense = $this->fetchCanonicalLicenseTextOrNull();
            if ($canonicalLicense !== null && hash('sha256', $canonicalLicense) === self::LICENSE_SHA256) {
                $sampleLicenseBytes = $canonicalLicense;
            }
            if ($sampleLicenseBytes !== null) {
                $this->writeFileAtomic($extDir . DIRECTORY_SEPARATOR . 'LICENSE-RUNTIMES.txt', $sampleLicenseBytes);
            }
            $this->writeExtensionsHtaccess($extDir);
            $this->writeCatalogueAtomic($extDir, $catalogueRuntimes);

            $nowIso = gmdate('Y-m-d\TH:i:s\Z');
            if (($acceptLicense && $authorityConfirmed) || !$alreadyAccepted) {
                $state['licenseAcceptance'] = [
                    'schemaVersion' => 1,
                    'license' => self::PROPRIETARY_LICENSE,
                    'licenseVersion' => self::LICENSE_VERSION,
                    'licenseSha256' => self::LICENSE_SHA256,
                    'acceptedAt' => $nowIso,
                    'acceptedBy' => $actor,
                    'authorityConfirmed' => true,
                    'source' => $source,
                ];
                // Mirror acceptance into the licence ledger for §16 compliance.
                foreach ($runtimes as $runtimeId) {
                    try {
                        $this->licenseService->recordAcceptance([
                            'customerId' => 'SITE-OPERATOR',
                            'runtimeId' => $runtimeId,
                            'runtimeVersion' => $state['installed'][$runtimeId]['version'] ?? null,
                            'licenseVersion' => self::LICENSE_VERSION,
                            'licenseSha256' => self::LICENSE_SHA256,
                            'hostKind' => 'formlogic',
                            'usageMode' => 'commercial-production',
                            'authorityConfirmed' => true,
                        ], $actor);
                    } catch (\Throwable) {
                        // Ledger recording must not undo a verified pack install.
                    }
                }
            }

            if (is_int($registry['sequence'] ?? null) && $registry['sequence'] > $state['lastRegistrySequence']) {
                $state['lastRegistrySequence'] = $registry['sequence'];
            }
            if ($autoUpdateOnUpgrade !== null) {
                $state['autoUpdateOnUpgrade'] = $autoUpdateOnUpgrade;
            } elseif (!array_key_exists('autoUpdateOnUpgrade', $state)) {
                $state['autoUpdateOnUpgrade'] = true;
            }
            if ($allowExperimental !== null) {
                $state['allowExperimental'] = $allowExperimental;
            } elseif (in_array('zipp-ios', $runtimes, true)) {
                $state['allowExperimental'] = true;
            }
            if ($validatedToken !== null) {
                $state['entitlementToken'] = $validatedToken;
            }
            $state['selectedRuntimes'] = array_values(array_keys($catalogueRuntimes));
            $this->writeState($state);

            return [
                'installed' => $installedNow,
                'status' => $this->buildStatus($state, $registry, null, true),
            ];
        });
    }

    /**
     * Refresh currently installed ZIPP Runtime Extensions if the operator has
     * already accepted the current licence (used by UpgradeService & CLI).
     * Returns a structured summary and never throws when no extensions are installed.
     */
    public function refreshInstalledIfAccepted(string $actor, bool $force = false): array
    {
        $state = $this->readState();
        $extDir = $this->extensionsDir();
        $catalogue = $extDir !== null ? $this->readInstalledCatalogue($extDir) : null;
        $installedIds = is_array($catalogue['runtimes'] ?? null) ? array_values(array_keys($catalogue['runtimes'])) : [];
        if ($installedIds === []) {
            return ['skipped' => true, 'reason' => 'No ZIPP Runtime Extensions installed.'];
        }
        if (!$force && ($state['autoUpdateOnUpgrade'] ?? true) !== true) {
            return ['skipped' => true, 'reason' => 'Auto-update on upgrade is disabled.'];
        }
        $acceptance = $state['licenseAcceptance'] ?? null;
        $accepted = is_array($acceptance)
            && ($acceptance['authorityConfirmed'] ?? false) === true
            && hash_equals(self::LICENSE_SHA256, strtolower((string) ($acceptance['licenseSha256'] ?? '')));
        if (!$accepted) {
            return ['skipped' => true, 'reason' => 'Licence v' . self::LICENSE_VERSION . ' acceptance is required before refreshing extensions.'];
        }

        $res = $this->install(
            $installedIds,
            false,
            false,
            $actor,
            'upgrade-refresh',
            null,
            null,
            null,
            true
        );

        return [
            'skipped' => false,
            'updated' => $res['installed'],
        ];
    }

    /**
     * Remove one or all installed runtime extension packs. When all packs are
     * removed, `<webRoot>/extensions/` is deleted to restore a pure Apache-2.0
     * core installation.
     *
     * @param list<string>|null $runtimes Null or empty removes all packs.
     */
    public function remove(?array $runtimes, string $actor): array
    {
        $extDir = $this->extensionsDir();
        if ($extDir === null) {
            throw new \RuntimeException('Web root could not be resolved.');
        }

        return $this->withLock(function () use ($extDir, $runtimes): array {
            $state = $this->readState();
            $catalogue = $this->readInstalledCatalogue($extDir);
            $currentRuntimes = is_array($catalogue['runtimes'] ?? null) ? $catalogue['runtimes'] : [];
            $toRemove = ($runtimes === null || $runtimes === [])
                ? array_values(array_unique(array_merge(array_keys($currentRuntimes), array_keys($state['installed']))))
                : $this->normalizeRuntimeSelection($runtimes);

            foreach ($toRemove as $id) {
                $this->rrmdir($extDir . DIRECTORY_SEPARATOR . $id);
                unset($currentRuntimes[$id], $state['installed'][$id]);
            }

            if ($currentRuntimes === []) {
                $this->rrmdir($extDir);
                $state['selectedRuntimes'] = [];
            } else {
                $this->writeCatalogueAtomic($extDir, $currentRuntimes);
                $state['selectedRuntimes'] = array_values(array_keys($currentRuntimes));
            }
            $this->writeState($state);

            return [
                'removed' => $toRemove,
                'status' => $this->status(false),
            ];
        });
    }

    /**
     * Update site-wide runtime extension settings (auto-update on upgrade,
     * experimental `zipp-ios` opt-in, and/or signed site commercial entitlement token).
     */
    public function updateSettings(array $input): array
    {
        $clearToken = ($input['clearEntitlementToken'] ?? false) === true;
        $hasToken = array_key_exists('entitlementToken', $input) && $input['entitlementToken'] !== null && $input['entitlementToken'] !== '';
        $validatedToken = $hasToken ? $this->validateSiteEntitlementTokenInput($input['entitlementToken']) : null;

        return $this->withLock(function () use ($input, $clearToken, $hasToken, $validatedToken): array {
            $state = $this->readState();
            if (array_key_exists('autoUpdateOnUpgrade', $input)) {
                $state['autoUpdateOnUpgrade'] = (bool) $input['autoUpdateOnUpgrade'];
            }
            if (array_key_exists('allowExperimental', $input)) {
                $state['allowExperimental'] = (bool) $input['allowExperimental'];
            }
            if ($clearToken) {
                $state['entitlementToken'] = null;
            } elseif ($hasToken) {
                $state['entitlementToken'] = $validatedToken;
            }
            $this->writeState($state);
            return $this->status(false);
        });
    }

    // ── Cryptographic verification ──────────────────────────────────────────

    /**
     * Verify a detached Ed25519 signature envelope over raw UTF-8 payload bytes
     * BEFORE JSON parsing (matching `sync-extension-assets.mjs` verbatim).
     *
     * @param list<array{keyId:string,algorithm:string,publicKeyBase64Url:string,status:string}>|null $trustedKeys
     * @param list<string> $revokedKeyIds
     * @return array{valid:bool,reason:string,keyId?:string}
     */
    public function verifyDetachedEd25519(
        string $rawBytes,
        mixed $sigEnvelope,
        ?array $trustedKeys = null,
        array $revokedKeyIds = [],
    ): array {
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            return ['valid' => false, 'reason' => 'PHP libsodium extension is unavailable.'];
        }
        if (!is_array($sigEnvelope)) {
            return ['valid' => false, 'reason' => 'Signature envelope must be a JSON object.'];
        }
        if (
            ($sigEnvelope['formatVersion'] ?? null) !== 1 ||
            ($sigEnvelope['algorithm'] ?? null) !== 'Ed25519' ||
            ($sigEnvelope['encoding'] ?? null) !== 'base64url-nopad'
        ) {
            return ['valid' => false, 'reason' => 'Unsupported signature envelope header.'];
        }
        $keyId = trim((string) ($sigEnvelope['keyId'] ?? ''));
        if ($keyId === '') {
            return ['valid' => false, 'reason' => 'Signature envelope missing keyId.'];
        }
        if (in_array($keyId, $revokedKeyIds, true)) {
            return ['valid' => false, 'reason' => "Release signing key \"{$keyId}\" is revoked."];
        }
        $keys = $trustedKeys ?? $this->trustedReleaseKeys;
        $matchedKey = null;
        foreach ($keys as $rec) {
            if (($rec['keyId'] ?? null) === $keyId && ($rec['algorithm'] ?? null) === 'Ed25519' && ($rec['status'] ?? null) === 'active') {
                $matchedKey = $rec;
                break;
            }
        }
        if ($matchedKey === null) {
            return ['valid' => false, 'reason' => "Release signing key \"{$keyId}\" is unknown or inactive."];
        }
        $actualSha = hash('sha256', $rawBytes);
        if (!hash_equals($actualSha, strtolower((string) ($sigEnvelope['payloadSha256'] ?? '')))) {
            return ['valid' => false, 'reason' => 'Signed payload SHA-256 mismatch.'];
        }
        $pubBytes = self::b64urlDecode((string) ($matchedKey['publicKeyBase64Url'] ?? ''));
        $sigBytes = self::b64urlDecode((string) ($sigEnvelope['signature'] ?? ''));
        if ($pubBytes === null || $sigBytes === null || strlen($pubBytes) !== 32 || strlen($sigBytes) !== 64) {
            return ['valid' => false, 'reason' => 'Malformed base64url key or Ed25519 signature length.'];
        }
        if (!sodium_crypto_sign_verify_detached($sigBytes, $rawBytes, $pubBytes)) {
            return ['valid' => false, 'reason' => 'Ed25519 signature verification failed.'];
        }
        return ['valid' => true, 'reason' => 'verified', 'keyId' => $keyId];
    }

    /**
     * Fetch and cryptographically verify `registry.json` + `registry.sig` from
     * `f2i-com/zipp-extensions`.
     */
    public function fetchSignedRegistry(int $minSequence = self::MIN_REGISTRY_SEQUENCE): array
    {
        $rawRegistry = $this->fetchRepoFile('registry.json');
        $rawSig = $this->fetchRepoFile('registry.sig');
        $sigEnvelope = json_decode($rawSig, true);
        $sigResult = $this->verifyDetachedEd25519($rawRegistry, $sigEnvelope);
        if (!$sigResult['valid']) {
            throw new \RuntimeException('zipp-extensions registry.sig verification failed: ' . $sigResult['reason']);
        }
        $registry = json_decode($rawRegistry, true);
        if (!is_array($registry) || ($registry['schemaVersion'] ?? null) !== 1) {
            throw new \RuntimeException('zipp-extensions registry.json has unsupported schemaVersion.');
        }
        if (($registry['repository'] ?? null) !== self::REPOSITORY_URL) {
            throw new \RuntimeException('zipp-extensions registry.json repository mismatch.');
        }
        $seq = $registry['sequence'] ?? null;
        $floor = max(self::MIN_REGISTRY_SEQUENCE, $minSequence);
        if (!is_int($seq) || $seq < $floor) {
            throw new \RuntimeException("zipp-extensions registry sequence rollback refused (got " . json_encode($seq) . ", minimum {$floor}).");
        }
        if (!is_array($registry['runtimes'] ?? null)) {
            throw new \RuntimeException('zipp-extensions registry.json missing runtimes map.');
        }
        return $registry;
    }

    // ── Pack download, verification, and atomic staging ─────────────────────

    private function downloadVerifyAndStagePack(string $extDir, string $runtimeId, array $regEntry): array
    {
        $tag = self::assertSafeSegment((string) ($regEntry['tag'] ?? ''), "{$runtimeId}.tag");
        $version = self::assertSafeSegment((string) ($regEntry['version'] ?? ''), "{$runtimeId}.version");
        $archiveFile = self::assertSafeSegment((string) ($regEntry['archiveFile'] ?? ''), "{$runtimeId}.archiveFile");
        $expectedArchiveSha = strtolower((string) ($regEntry['archiveSha256'] ?? ''));
        $expectedManifestSha = strtolower((string) ($regEntry['manifestSha256'] ?? ''));
        $expectedSumsSha = isset($regEntry['sumsSha256']) ? strtolower((string) $regEntry['sumsSha256']) : null;
        $expectedArchiveBytes = $regEntry['archiveBytes'] ?? null;
        $expectedLicenseSha = isset($regEntry['licenseSha256']) ? strtolower((string) $regEntry['licenseSha256']) : null;

        if (!self::isHex64($expectedArchiveSha) || !self::isHex64($expectedManifestSha)) {
            throw new \RuntimeException("{$runtimeId}: signed registry entry missing valid SHA-256 digests.");
        }

        $tmpDir = $this->apiRoot . '/storage/zipp-ext-tmp';
        if (!is_dir($tmpDir) && !@mkdir($tmpDir, 0750, true) && !is_dir($tmpDir)) {
            throw new \RuntimeException('Could not create temporary extension download directory.');
        }
        $zipPath = $tmpDir . DIRECTORY_SEPARATOR . $runtimeId . '-' . bin2hex(random_bytes(6)) . '.zip';

        try {
            $maxBytes = (is_int($expectedArchiveBytes) && $expectedArchiveBytes > 0)
                ? min($expectedArchiveBytes, self::MAX_ARCHIVE_BYTES)
                : self::MAX_ARCHIVE_BYTES;
            $this->downloadReleaseAssetToFile($tag, $archiveFile, $zipPath, $maxBytes);

            clearstatcache(true, $zipPath);
            $actualSize = filesize($zipPath);
            if ($actualSize === false || (is_int($expectedArchiveBytes) && $actualSize !== $expectedArchiveBytes)) {
                throw new \RuntimeException("{$runtimeId}: downloaded archive byte length mismatch.");
            }
            $actualArchiveSha = strtolower((string) hash_file('sha256', $zipPath));
            if (!hash_equals($expectedArchiveSha, $actualArchiveSha)) {
                throw new \RuntimeException("{$runtimeId}: archive SHA-256 mismatch against signed registry.");
            }

            $sumsRaw = $this->fetchReleaseAssetBytes($tag, 'SHA256SUMS', $expectedSumsSha === null, 1024 * 1024);
            if ($expectedSumsSha !== null && $sumsRaw === null) {
                throw new \RuntimeException("{$runtimeId}: SHA256SUMS is pinned in registry but missing.");
            }
            if ($sumsRaw !== null) {
                if ($expectedSumsSha !== null && !hash_equals($expectedSumsSha, hash('sha256', $sumsRaw))) {
                    throw new \RuntimeException("{$runtimeId}: SHA256SUMS digest mismatch.");
                }
                $sumsMap = self::parseSums($sumsRaw);
                if (!isset($sumsMap[$archiveFile]) || !hash_equals($actualArchiveSha, $sumsMap[$archiveFile])) {
                    throw new \RuntimeException("{$runtimeId}: SHA256SUMS does not match archive digest.");
                }
            }

            $sigRaw = $this->fetchReleaseAssetBytes($tag, 'runtime-manifest.sig', false, 64 * 1024);
            $sigEnvelope = is_string($sigRaw) ? json_decode($sigRaw, true) : null;
            if (!is_array($sigEnvelope)) {
                throw new \RuntimeException("{$runtimeId}: malformed or missing runtime-manifest.sig.");
            }

            $verified = $this->verifyZipContents(
                $zipPath,
                $runtimeId,
                $version,
                $expectedManifestSha,
                $expectedLicenseSha,
                $sigEnvelope
            );

            $manifest = $verified['manifest'];
            $files = $verified['files'];
            $runtimeParent = $extDir . DIRECTORY_SEPARATOR . $runtimeId;
            $destDir = $runtimeParent . DIRECTORY_SEPARATOR . $manifest['runtimeVersion'];
            $this->stageFilesAtomically($destDir, $files);

            // Clean up any older version directories under `<webRoot>/extensions/<runtimeId>/`.
            if (is_dir($runtimeParent)) {
                foreach (scandir($runtimeParent) ?: [] as $entry) {
                    if ($entry === '.' || $entry === '..' || $entry === $manifest['runtimeVersion'] || str_starts_with($entry, '.')) {
                        continue;
                    }
                    $this->rrmdir($runtimeParent . DIRECTORY_SEPARATOR . $entry);
                }
            }

            $prefix = "{$runtimeId}/{$manifest['runtimeVersion']}/";
            $optionalModules = is_array($manifest['optionalModules'] ?? null)
                ? array_values(array_keys($manifest['optionalModules']))
                : [];
            sort($optionalModules);

            $catalogueEntry = [
                'runtimeId' => $runtimeId,
                'displayName' => (string) ($manifest['displayName'] ?? self::RUNTIME_CATALOG[$runtimeId]['displayName']),
                'version' => (string) $manifest['runtimeVersion'],
                'adapterApiVersion' => (int) $manifest['adapterApiVersion'],
                'tag' => $tag,
                'basePath' => $prefix,
                'entry' => (string) $manifest['entry'],
                'manifestPath' => $prefix . 'runtime-manifest.json',
                'licensePath' => $prefix . 'LICENSE.txt',
                'noticesPath' => $prefix . 'THIRD-PARTY-NOTICES.txt',
                'archiveSha256' => $actualArchiveSha,
                'manifestSha256' => $verified['manifestSha256'],
                'signed' => true,
                'experimental' => ($manifest['experimental'] ?? false) === true,
                'experimentalNotice' => is_string($manifest['experimentalNotice'] ?? null) ? $manifest['experimentalNotice'] : null,
                'executionModel' => is_string($manifest['executionModel'] ?? null) ? $manifest['executionModel'] : 'dedicated-worker',
                'formats' => is_array($manifest['supportedInputKinds'] ?? null) ? array_values($manifest['supportedInputKinds']) : [],
                'optionalModules' => $optionalModules,
                'capabilities' => $manifest['capabilities'] ?? ['defaultGranted' => []],
                'resourceDefaults' => $manifest['resourceDefaults'] ?? new \stdClass(),
                'sizes' => is_array($manifest['sizes'] ?? null) ? $manifest['sizes'] : new \stdClass(),
                'license' => self::PROPRIETARY_LICENSE,
                'licenseSha256' => $verified['licenseSha256'],
                'licensing' => $manifest['licensing'],
            ];
            if (is_string($manifest['licenseVersion'] ?? null) && $manifest['licenseVersion'] !== '') {
                $catalogueEntry['licenseVersion'] = $manifest['licenseVersion'];
            }

            return [
                'catalogueEntry' => $catalogueEntry,
                'licenseBytes' => $files['LICENSE.txt'],
                'licenseVersion' => is_string($manifest['licenseVersion'] ?? null) ? $manifest['licenseVersion'] : null,
            ];
        } finally {
            @unlink($zipPath);
        }
    }

    /**
     * Inspect and cryptographically verify every file inside a downloaded pack
     * ZIP before anything is written to webroot.
     *
     * @return array{files:array<string,string>,manifest:array<string,mixed>,manifestSha256:string,licenseSha256:string}
     */
    private function verifyZipContents(
        string $zipPath,
        string $runtimeId,
        string $expectedVersion,
        string $expectedManifestSha,
        ?string $expectedLicenseSha,
        array $sigEnvelope,
    ): array {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new \RuntimeException("{$runtimeId}: downloaded archive is not a valid ZIP.");
        }
        try {
            if ($zip->numFiles > self::MAX_ZIP_ENTRIES) {
                throw new \RuntimeException("{$runtimeId}: archive exceeds entry limit (" . self::MAX_ZIP_ENTRIES . ').');
            }
            $files = [];
            $seenLower = [];
            $totalExpanded = 0;

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (!is_array($stat)) {
                    throw new \RuntimeException("{$runtimeId}: corrupt ZIP entry {$i}.");
                }
                if (($stat['encryption_method'] ?? \ZipArchive::EM_NONE) !== \ZipArchive::EM_NONE) {
                    throw new \RuntimeException("{$runtimeId}: encrypted ZIP entries are forbidden.");
                }
                $name = (string) $stat['name'];
                $opsys = 0;
                $attr = 0;
                if ($zip->getExternalAttributesIndex($i, $opsys, $attr)) {
                    $unixMode = ($opsys === \ZipArchive::OPSYS_UNIX || $opsys === 19) ? (($attr >> 16) & 0170000) : 0;
                    if ($unixMode === 0120000 || ($attr & 0x0400) !== 0) {
                        throw new \RuntimeException("{$runtimeId}: symlink entry forbidden: \"{$name}\".");
                    }
                }
                if (str_ends_with($name, '/')) {
                    continue;
                }
                $pathErr = self::validatePackPath($name);
                if ($pathErr !== null) {
                    throw new \RuntimeException("{$runtimeId}: {$pathErr}");
                }
                if (isset($files[$name])) {
                    throw new \RuntimeException("{$runtimeId}: duplicate ZIP entry \"{$name}\".");
                }
                $lower = strtolower($name);
                if (isset($seenLower[$lower])) {
                    throw new \RuntimeException("{$runtimeId}: case collision \"{$name}\" vs \"{$seenLower[$lower]}\".");
                }
                $seenLower[$lower] = $name;

                $uncomp = (int) ($stat['size'] ?? 0);
                $comp = (int) ($stat['comp_size'] ?? 0);
                if ($uncomp > self::MAX_SINGLE_FILE_BYTES) {
                    throw new \RuntimeException("{$runtimeId}: entry \"{$name}\" exceeds per-file size limit.");
                }
                if ($totalExpanded + $uncomp > self::MAX_TOTAL_EXPANDED_BYTES) {
                    throw new \RuntimeException("{$runtimeId}: archive exceeds total expanded size limit.");
                }
                if ($comp > 0 && $uncomp > 1024 * 1024 && ($uncomp / $comp) > self::MAX_COMPRESSION_RATIO) {
                    throw new \RuntimeException("{$runtimeId}: compression bomb threshold exceeded on \"{$name}\".");
                }

                $content = $zip->getFromIndex($i);
                if (!is_string($content) || strlen($content) !== $uncomp) {
                    throw new \RuntimeException("{$runtimeId}: could not read ZIP entry \"{$name}\".");
                }
                $totalExpanded += strlen($content);
                if ($totalExpanded > self::MAX_TOTAL_EXPANDED_BYTES) {
                    throw new \RuntimeException("{$runtimeId}: actual expanded size exceeds limit.");
                }

                foreach (self::FORBIDDEN_PATH_PATTERNS as $pat) {
                    if (preg_match($pat, $name) === 1) {
                        throw new \RuntimeException("{$runtimeId}: forbidden file in archive: \"{$name}\".");
                    }
                }
                if (preg_match('/\.(?:js|mjs|css|json|txt|ts)$/i', $name) === 1 && strlen($content) <= 8 * 1024 * 1024) {
                    foreach (self::SECRET_PATTERNS as $sec) {
                        if (preg_match($sec, $content) === 1) {
                            throw new \RuntimeException("{$runtimeId}: potential secret detected in \"{$name}\".");
                        }
                    }
                }
                $files[$name] = $content;
            }
        } finally {
            $zip->close();
        }

        if (!isset($files['runtime-manifest.json'])) {
            throw new \RuntimeException("{$runtimeId}: archive missing runtime-manifest.json.");
        }
        $manifestBytes = $files['runtime-manifest.json'];
        $actualManifestSha = hash('sha256', $manifestBytes);
        if (!hash_equals($expectedManifestSha, $actualManifestSha)) {
            throw new \RuntimeException("{$runtimeId}: runtime-manifest.json SHA-256 mismatch against signed registry.");
        }

        $sigRes = $this->verifyDetachedEd25519($manifestBytes, $sigEnvelope);
        if (!$sigRes['valid']) {
            throw new \RuntimeException("{$runtimeId}: runtime-manifest.sig invalid: {$sigRes['reason']}");
        }

        $manifest = json_decode($manifestBytes, true);
        if (!is_array($manifest) || ($manifest['manifestSchemaVersion'] ?? null) !== 1) {
            throw new \RuntimeException("{$runtimeId}: unsupported manifestSchemaVersion.");
        }
        if (($manifest['runtimeId'] ?? null) !== $runtimeId) {
            throw new \RuntimeException("{$runtimeId}: manifest runtimeId mismatch.");
        }
        if (($manifest['runtimeVersion'] ?? null) !== $expectedVersion) {
            throw new \RuntimeException("{$runtimeId}: manifest version mismatch.");
        }
        if (($manifest['adapterApiVersion'] ?? null) !== 1) {
            throw new \RuntimeException("{$runtimeId}: unsupported adapterApiVersion.");
        }
        if (($manifest['license'] ?? null) !== self::PROPRIETARY_LICENSE) {
            throw new \RuntimeException("{$runtimeId}: manifest license must be " . self::PROPRIETARY_LICENSE . '.');
        }
        if (($manifest['licensing']['sourceAvailable'] ?? null) !== false || ($manifest['licensing']['commercialLicenseRequired'] ?? null) !== true) {
            throw new \RuntimeException("{$runtimeId}: manifest licensing policy is incomplete.");
        }
        if ($runtimeId === 'zipp-ios' && ($manifest['experimental'] ?? false) !== true) {
            throw new \RuntimeException('zipp-ios manifest must declare experimental=true.');
        }
        if (!is_array($manifest['capabilities']['defaultGranted'] ?? null) || $manifest['capabilities']['defaultGranted'] !== []) {
            throw new \RuntimeException("{$runtimeId}: manifest must declare empty defaultGranted capabilities.");
        }

        $listed = [];
        foreach (is_array($manifest['files'] ?? null) ? $manifest['files'] : [] as $item) {
            if (!is_array($item)) {
                throw new \RuntimeException("{$runtimeId}: malformed manifest file inventory entry.");
            }
            $rel = (string) ($item['path'] ?? '');
            if ($rel === 'runtime-manifest.json' || $rel === 'runtime-manifest.sig') {
                throw new \RuntimeException("{$runtimeId}: self-referential hash for {$rel}.");
            }
            if (!isset($files[$rel])) {
                throw new \RuntimeException("{$runtimeId}: missing inventoried file \"{$rel}\".");
            }
            if (strlen($files[$rel]) !== ($item['bytes'] ?? -1)) {
                throw new \RuntimeException("{$runtimeId}: byte length mismatch for \"{$rel}\".");
            }
            if (!hash_equals(strtolower((string) ($item['sha256'] ?? '')), hash('sha256', $files[$rel]))) {
                throw new \RuntimeException("{$runtimeId}: SHA-256 mismatch for \"{$rel}\".");
            }
            $listed[$rel] = true;
        }
        foreach (array_keys($files) as $rel) {
            if ($rel === 'runtime-manifest.json') {
                continue;
            }
            if (!isset($listed[$rel])) {
                throw new \RuntimeException("{$runtimeId}: unexpected unlisted file \"{$rel}\".");
            }
        }
        $entryPath = (string) ($manifest['entry'] ?? '');
        if (!isset($listed['LICENSE.txt']) || !isset($listed['THIRD-PARTY-NOTICES.txt']) || $entryPath === '' || !isset($listed[$entryPath])) {
            throw new \RuntimeException("{$runtimeId}: archive missing required LICENSE.txt, THIRD-PARTY-NOTICES.txt, or entry module.");
        }

        $actualLicenseSha = hash('sha256', $files['LICENSE.txt']);
        if (isset($manifest['licenseSha256'])) {
            $mLicSha = strtolower((string) $manifest['licenseSha256']);
            if (!self::isHex64($mLicSha) || !hash_equals($mLicSha, $actualLicenseSha)) {
                throw new \RuntimeException("{$runtimeId}: manifest.licenseSha256 mismatch against LICENSE.txt.");
            }
        }
        if ($expectedLicenseSha !== null && !hash_equals($expectedLicenseSha, $actualLicenseSha)) {
            throw new \RuntimeException("{$runtimeId}: LICENSE.txt SHA-256 mismatch against signed registry.");
        }

        return [
            'files' => $files,
            'manifest' => $manifest,
            'manifestSha256' => $actualManifestSha,
            'licenseSha256' => $actualLicenseSha,
        ];
    }

    // ── Network helpers (overridable in unit tests) ─────────────────────────

    protected function fetchRepoFile(string $relPath): string
    {
        $clean = ltrim($relPath, '/');
        $rawUrl = 'https://raw.githubusercontent.com/' . self::REPOSITORY . '/main/' . $clean;
        try {
            return $this->httpRequest($rawUrl, null, self::MAX_TEXT_BYTES, 'text/plain');
        } catch (\RuntimeException) {
            $apiUrl = 'https://api.github.com/repos/' . self::REPOSITORY . '/contents/' . $clean;
            $json = $this->httpRequest($apiUrl, null, self::MAX_TEXT_BYTES, 'application/vnd.github+json');
            $decoded = json_decode($json, true);
            if (!is_array($decoded) || !is_string($decoded['content'] ?? null)) {
                throw new \RuntimeException("Could not fetch {$clean} from " . self::REPOSITORY . '.');
            }
            $bytes = base64_decode((string) preg_replace('/\s+/', '', $decoded['content']), true);
            if (!is_string($bytes)) {
                throw new \RuntimeException("GitHub returned invalid base64 content for {$clean}.");
            }
            return $bytes;
        }
    }

    protected function fetchCanonicalLicenseTextOrNull(): ?string
    {
        try {
            return $this->fetchRepoFile('LICENSE-RUNTIMES.txt');
        } catch (\Throwable) {
            return null;
        }
    }

    protected function fetchReleaseAssetBytes(string $tag, string $fileName, bool $optional, int $maxBytes): ?string
    {
        $apiAssetUrl = $this->resolveReleaseAssetApiUrl($tag, $fileName);
        if ($apiAssetUrl !== null) {
            try {
                return $this->httpRequest($apiAssetUrl, null, $maxBytes, 'application/octet-stream');
            } catch (\RuntimeException $e) {
                if (str_contains($e->getMessage(), 'download limit')) {
                    throw $e;
                }
            }
        }
        $direct = self::REPOSITORY_URL . '/releases/download/' . rawurlencode($tag) . '/' . rawurlencode($fileName);
        try {
            return $this->httpRequest($direct, null, $maxBytes, 'application/octet-stream');
        } catch (\RuntimeException $e) {
            if ($optional && !str_contains($e->getMessage(), 'download limit')) {
                return null;
            }
            throw new \RuntimeException("Could not fetch {$tag}/{$fileName} from " . self::REPOSITORY . ': ' . $e->getMessage(), 0, $e);
        }
    }

    protected function downloadReleaseAssetToFile(string $tag, string $fileName, string $destPath, int $maxBytes): void
    {
        $apiAssetUrl = $this->resolveReleaseAssetApiUrl($tag, $fileName);
        if ($apiAssetUrl !== null) {
            try {
                $this->httpRequest($apiAssetUrl, $destPath, $maxBytes, 'application/octet-stream');
                return;
            } catch (\RuntimeException $e) {
                if (str_contains($e->getMessage(), 'download limit')) {
                    throw $e;
                }
            }
        }
        $direct = self::REPOSITORY_URL . '/releases/download/' . rawurlencode($tag) . '/' . rawurlencode($fileName);
        $this->httpRequest($direct, $destPath, $maxBytes, 'application/octet-stream');
    }

    private function resolveReleaseAssetApiUrl(string $tag, string $fileName): ?string
    {
        $prefix = 'https://api.github.com/repos/' . self::REPOSITORY . '/releases/assets/';
        try {
            $json = $this->httpRequest(
                'https://api.github.com/repos/' . self::REPOSITORY . '/releases/tags/' . rawurlencode($tag),
                null,
                self::MAX_TEXT_BYTES,
                'application/vnd.github+json'
            );
            $decoded = json_decode($json, true);
            if (!is_array($decoded['assets'] ?? null)) {
                return null;
            }
            foreach ($decoded['assets'] as $asset) {
                if (is_array($asset) && ($asset['name'] ?? null) === $fileName && is_string($asset['url'] ?? null) && str_starts_with($asset['url'], $prefix)) {
                    return $asset['url'];
                }
            }
        } catch (\Throwable) {
            // Fall through to direct GitHub release download URL.
        }
        return null;
    }

    /** Bounded HTTPS transfer with manual per-hop redirect allowlisting. */
    protected function httpRequest(string $url, ?string $destination, int $limit, string $accept): string
    {
        if (!extension_loaded('curl')) {
            throw new \RuntimeException('The PHP curl extension is required to fetch ZIPP Runtime Extensions.');
        }
        $file = $destination === null ? null : @fopen($destination, 'wb');
        if ($destination !== null && $file === false) {
            throw new \RuntimeException('Cannot write downloaded extension file.');
        }
        $token = $this->readEnv('GITHUB_TOKEN');
        if ($token === '') {
            $token = $this->readEnv('GH_TOKEN');
        }
        $deadline = time() + ($destination === null ? 30 : 180);
        try {
            for ($hop = 0; $hop < 5; $hop++) {
                $parts = parse_url($url);
                if (
                    $parts === false ||
                    ($parts['scheme'] ?? '') !== 'https' ||
                    isset($parts['user']) ||
                    isset($parts['pass']) ||
                    (isset($parts['port']) && $parts['port'] !== 443) ||
                    !in_array($parts['host'] ?? '', self::ALLOWED_HOSTS, true)
                ) {
                    throw new \RuntimeException('Refused redirect outside official GitHub hosts.');
                }
                if (time() >= $deadline) {
                    throw new \RuntimeException('GitHub extension download timed out.');
                }
                $body = '';
                $location = null;
                $received = 0;
                if (is_resource($file)) {
                    ftruncate($file, 0);
                    rewind($file);
                }
                $headers = ['Accept: ' . $accept, 'X-GitHub-Api-Version: 2022-11-28'];
                // Only send GitHub auth token to api.github.com (never to S3/release-assets redirects).
                if ($token !== '' && ($parts['host'] ?? '') === 'api.github.com') {
                    $headers[] = 'Authorization: Bearer ' . $token;
                }
                $curl = curl_init($url);
                curl_setopt_array($curl, [
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_CONNECTTIMEOUT => 10,
                    CURLOPT_TIMEOUT => max(1, $deadline - time()),
                    CURLOPT_USERAGENT => 'FormLogic-ZippExtensions',
                    CURLOPT_HTTPHEADER => $headers,
                    CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$location): int {
                        if (stripos($line, 'Location:') === 0) {
                            $location = trim(substr($line, 9));
                        }
                        return strlen($line);
                    },
                    CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$received, $file, $limit): int {
                        $received += strlen($chunk);
                        if ($received > $limit) {
                            return 0;
                        }
                        if (is_resource($file)) {
                            return fwrite($file, $chunk) ?: 0;
                        }
                        $body .= $chunk;
                        return strlen($chunk);
                    },
                ]);
                $caBundle = $this->apiRoot . '/resources/cacert.pem';
                if (trim((string) ini_get('curl.cainfo')) === '' && is_file($caBundle)) {
                    curl_setopt($curl, CURLOPT_CAINFO, $caBundle);
                }
                $ok = curl_exec($curl);
                $curlErr = curl_errno($curl);
                $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
                curl_close($curl);

                if ($curlErr === 60) {
                    throw new \RuntimeException('GitHub TLS certificate verification failed.');
                }
                if ($ok === false) {
                    throw new \RuntimeException('GitHub transfer failed or exceeded the download limit.');
                }
                if (in_array($status, [301, 302, 303, 307, 308], true) && is_string($location) && $location !== '') {
                    $url = $location;
                    continue;
                }
                if ($status !== 200) {
                    throw new \RuntimeException("GitHub returned HTTP {$status}.");
                }
                return $body;
            }
            throw new \RuntimeException('GitHub returned too many redirects.');
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
        }
    }

    // ── Site entitlement & filesystem helpers ───────────────────────────────

    private function validateSiteEntitlementTokenInput(mixed $raw): array
    {
        $envelope = $raw;
        if (is_string($raw)) {
            $decoded = json_decode(trim($raw), true);
            if (!is_array($decoded)) {
                throw new \InvalidArgumentException('Entitlement token must be valid JSON.');
            }
            $envelope = $decoded;
        }
        if (!is_array($envelope)) {
            throw new \InvalidArgumentException('Entitlement token must be a JSON object or string.');
        }
        $check = $this->licenseService->verify($envelope, ['audience' => 'formlogic']);
        if (($check['valid'] ?? false) !== true) {
            $reason = (string) ($check['reason'] ?? 'invalid signature or claims');
            if (stripos($reason, 'audience') !== false) {
                $reason .= ' (FormLogic sites require target audience "formlogic", matching SoftN formlogic-host.)';
            }
            throw new \InvalidArgumentException('Entitlement token rejected: ' . $reason);
        }
        return [
            'tokenVersion' => 1,
            'algorithm' => 'Ed25519',
            'keyId' => (string) $envelope['keyId'],
            'payloadBase64Url' => (string) $envelope['payloadBase64Url'],
            'signature' => (string) $envelope['signature'],
        ];
    }

    /**
     * Resolve effective runtime authorization for SoftN containers in priority order:
     *  1. Official commercial entitlement token configured via env or Admin Panel (`commercial-token`)
     *  2. Official server signing key mounted on this FormLogic host (`server-key-auto`)
     *  3. Operator-accepted `LicenseRef-ZIPP-Runtime-Proprietary` v1.1 local-install acceptance token (`license-accepted`)
     *  4. Otherwise `unlicensed` (active=false, no token issued)
     *
     * @param list<string> $installedRuntimes
     * @return array{active:bool,mode:string,entitlementToken:?array,trustedEntitlementKeys:?list<array{keyId:string,algorithm:string,publicKeyBase64Url:string,status:string}>}
     */
    private function resolveRuntimeAuthorization(
        array $state,
        array $installedRuntimes,
        bool $acceptedCurrent,
        bool $mintToken,
    ): array {
        if ($installedRuntimes === []) {
            return [
                'active' => false,
                'mode' => 'unlicensed',
                'entitlementToken' => null,
                'trustedEntitlementKeys' => null,
            ];
        }

        // Tier 1: Explicit commercial entitlement token (env or saved in Admin Panel)
        $siteEnvelope = $this->resolveSiteEntitlementEnvelope($state);
        if ($siteEnvelope !== null) {
            $check = $this->licenseService->verify($siteEnvelope, ['audience' => 'formlogic']);
            if (($check['valid'] ?? false) === true) {
                $keyStatus = $this->licenseService->keyStatus();
                $needsCustomKey = $keyStatus['keyId'] !== ZippExtensionLicenseService::DEFAULT_KEY_ID
                    || $keyStatus['publicKeyBase64Url'] !== ZippExtensionLicenseService::DEFAULT_PUBLIC_KEY_B64URL;
                return [
                    'active' => true,
                    'mode' => 'commercial-token',
                    'entitlementToken' => $mintToken ? $siteEnvelope : null,
                    'trustedEntitlementKeys' => ($mintToken && $needsCustomKey) ? [[
                        'keyId' => (string) $keyStatus['keyId'],
                        'algorithm' => 'Ed25519',
                        'publicKeyBase64Url' => (string) $keyStatus['publicKeyBase64Url'],
                        'status' => 'active',
                    ]] : null,
                ];
            }
        }

        // Tier 2: Official entitlement signing key mounted directly on this server (e.g. formlogic.com)
        if ($acceptedCurrent) {
            $keyStatus = $this->licenseService->keyStatus();
            if (($keyStatus['configured'] ?? false) === true) {
                $autoToken = $mintToken
                    ? $this->licenseService->signEphemeralHostToken($installedRuntimes, ZippExtensionLicenseService::MODULES, 86400)
                    : null;
                if (!$mintToken || $autoToken !== null) {
                    $needsCustomKey = $keyStatus['keyId'] !== ZippExtensionLicenseService::DEFAULT_KEY_ID
                        || $keyStatus['publicKeyBase64Url'] !== ZippExtensionLicenseService::DEFAULT_PUBLIC_KEY_B64URL;
                    return [
                        'active' => true,
                        'mode' => 'server-key-auto',
                        'entitlementToken' => $autoToken,
                        'trustedEntitlementKeys' => ($mintToken && $needsCustomKey) ? [[
                            'keyId' => (string) $keyStatus['keyId'],
                            'algorithm' => 'Ed25519',
                            'publicKeyBase64Url' => (string) $keyStatus['publicKeyBase64Url'],
                            'status' => 'active',
                        ]] : null,
                    ];
                }
            }
        }

        // Tier 3: Operator accepted LicenseRef-ZIPP-Runtime-Proprietary v1.1 on this installation
        if ($acceptedCurrent && function_exists('sodium_crypto_sign_seed_keypair')) {
            if (!$mintToken) {
                return [
                    'active' => true,
                    'mode' => 'license-accepted',
                    'entitlementToken' => null,
                    'trustedEntitlementKeys' => null,
                ];
            }
            $local = $this->mintLocalAcceptanceAuthorization($installedRuntimes);
            if ($local !== null) {
                return [
                    'active' => true,
                    'mode' => 'license-accepted',
                    'entitlementToken' => $local['entitlementToken'],
                    'trustedEntitlementKeys' => $local['trustedEntitlementKeys'],
                ];
            }
        }

        return [
            'active' => false,
            'mode' => 'unlicensed',
            'entitlementToken' => null,
            'trustedEntitlementKeys' => null,
        ];
    }

    /**
     * Mint a rolling 24-hour installation-bound Ed25519 acceptance token after
     * the operator has explicitly accepted `LicenseRef-ZIPP-Runtime-Proprietary` v1.1.
     *
     * This keypair is distinct from Website Live Pty Ltd's official commercial
     * key (`zipp-ext-entitlement-2026-1`) and is stored privately in `api/storage/`.
     *
     * @param list<string> $installedRuntimes
     * @return array{entitlementToken:array<string,mixed>,trustedEntitlementKeys:list<array{keyId:string,algorithm:string,publicKeyBase64Url:string,status:string}>}|null
     */
    private function mintLocalAcceptanceAuthorization(array $installedRuntimes): ?array
    {
        if (!function_exists('sodium_crypto_sign_seed_keypair') || $installedRuntimes === []) {
            return null;
        }
        $keyData = $this->loadOrCreateLocalAcceptanceKey();
        if ($keyData === null) {
            return null;
        }
        $seed = self::b64urlDecode($keyData['seedBase64Url']);
        if ($seed === null || strlen($seed) !== 32) {
            return null;
        }
        $now = time();
        $keyId = $keyData['keyId'];
        $claims = [
            'tokenVersion' => 1,
            'licenseId' => 'ACCEPTED-' . strtoupper(substr(hash('sha256', $keyId), 0, 8)),
            'customerId' => 'site-operator',
            'iss' => 'local-acceptance://formlogic',
            'aud' => 'formlogic',
            'usageClass' => 'commercial-self-hosted',
            'licenseIdentifier' => self::PROPRIETARY_LICENSE,
            'licenseVersion' => self::LICENSE_VERSION,
            'licenseSha256' => self::LICENSE_SHA256,
            'allowedRuntimes' => $installedRuntimes,
            'allowedModules' => ZippExtensionLicenseService::MODULES,
            'iat' => $now,
            'nbf' => $now - 60,
            'exp' => $now + 86400,
            'offlineGraceSeconds' => 3600,
        ];
        $payloadJson = json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $kp = sodium_crypto_sign_seed_keypair($seed);
        try {
            $sk = sodium_crypto_sign_secretkey($kp);
            $sig = sodium_crypto_sign_detached($payloadJson, $sk);
            sodium_memzero($sk);
        } finally {
            sodium_memzero($seed);
            sodium_memzero($kp);
        }
        return [
            'entitlementToken' => [
                'tokenVersion' => 1,
                'algorithm' => 'Ed25519',
                'keyId' => $keyId,
                'payloadBase64Url' => self::b64urlEncode($payloadJson),
                'signature' => self::b64urlEncode($sig),
            ],
            'trustedEntitlementKeys' => [[
                'keyId' => $keyId,
                'algorithm' => 'Ed25519',
                'publicKeyBase64Url' => $keyData['publicKeyBase64Url'],
                'status' => 'active',
            ]],
        ];
    }

    /** @return array{keyId:string,seedBase64Url:string,publicKeyBase64Url:string}|null */
    private function loadOrCreateLocalAcceptanceKey(): ?array
    {
        $keyPath = dirname($this->statePath) . DIRECTORY_SEPARATOR . 'zipp-extensions-local-key.json';
        if (is_file($keyPath)) {
            $raw = @file_get_contents($keyPath);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (
                is_array($decoded) &&
                is_string($decoded['keyId'] ?? null) && $decoded['keyId'] !== '' &&
                is_string($decoded['seedBase64Url'] ?? null) &&
                is_string($decoded['publicKeyBase64Url'] ?? null)
            ) {
                return [
                    'keyId' => $decoded['keyId'],
                    'seedBase64Url' => $decoded['seedBase64Url'],
                    'publicKeyBase64Url' => $decoded['publicKeyBase64Url'],
                ];
            }
        }
        $seed = random_bytes(32);
        $kp = sodium_crypto_sign_seed_keypair($seed);
        $pk = sodium_crypto_sign_publickey($kp);
        $record = [
            'schemaVersion' => 1,
            'keyId' => 'formlogic-local-acceptance-' . bin2hex(random_bytes(4)),
            'seedBase64Url' => self::b64urlEncode($seed),
            'publicKeyBase64Url' => self::b64urlEncode($pk),
            'createdAt' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
        sodium_memzero($seed);
        sodium_memzero($kp);

        $dir = dirname($keyPath);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return null;
        }
        $json = json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        $tmp = $dir . DIRECTORY_SEPARATOR . '.zipp-ext-local-key-' . bin2hex(random_bytes(4));
        try {
            if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
                return null;
            }
            @chmod($tmp, 0600);
            try {
                self::renameWithRetry($tmp, $keyPath);
            } catch (\RuntimeException) {
                if (@file_put_contents($keyPath, $json, LOCK_EX) === false) {
                    return null;
                }
                @chmod($keyPath, 0600);
            }
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
        return [
            'keyId' => $record['keyId'],
            'seedBase64Url' => $record['seedBase64Url'],
            'publicKeyBase64Url' => $record['publicKeyBase64Url'],
        ];
    }

    private static function b64urlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function resolveSiteEntitlementEnvelope(array $state): ?array
    {
        $envRaw = $this->readEnv('ZIPP_EXT_ENTITLEMENT_TOKEN');
        if ($envRaw !== '') {
            $decoded = json_decode($envRaw, true);
            if (is_array($decoded) && ($decoded['tokenVersion'] ?? null) === 1 && ($decoded['algorithm'] ?? null) === 'Ed25519') {
                return $decoded;
            }
        }
        $stored = $state['entitlementToken'] ?? null;
        if (is_array($stored) && ($stored['tokenVersion'] ?? null) === 1 && ($stored['algorithm'] ?? null) === 'Ed25519') {
            return $stored;
        }
        return null;
    }

    private function siteEntitlementStatus(array $state): array
    {
        $source = 'none';
        $envelope = null;
        $envRaw = $this->readEnv('ZIPP_EXT_ENTITLEMENT_TOKEN');
        if ($envRaw !== '') {
            $source = 'env';
            $decoded = json_decode($envRaw, true);
            $envelope = is_array($decoded) ? $decoded : null;
        } elseif (is_array($state['entitlementToken'] ?? null)) {
            $source = 'admin';
            $envelope = $state['entitlementToken'];
        }
        if ($envelope === null) {
            return [
                'configured' => false,
                'source' => $source,
                'valid' => false,
                'reason' => null,
                'claims' => null,
            ];
        }
        $res = $this->licenseService->verify($envelope, ['audience' => 'formlogic']);
        return [
            'configured' => true,
            'source' => $source,
            'valid' => ($res['valid'] ?? false) === true,
            'reason' => (string) ($res['reason'] ?? ''),
            'claims' => is_array($res['claims'] ?? null) ? $res['claims'] : null,
        ];
    }

    private function assertCapabilitiesAvailable(): void
    {
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            throw new \RuntimeException('The PHP sodium extension is required to verify Ed25519 signatures on ZIPP Runtime Extensions.');
        }
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('The PHP zip extension is required to install ZIPP Runtime Extensions.');
        }
    }

    /**
     * @param list<string>|null $requested
     * @return list<string>
     */
    private function normalizeRuntimeSelection(?array $requested): array
    {
        if ($requested === null) {
            return self::DEFAULT_INSTALL_RUNTIMES;
        }
        $out = [];
        foreach ($requested as $item) {
            if (!is_string($item) || !in_array($item, self::ALLOWLISTED_RUNTIMES, true)) {
                throw new \InvalidArgumentException('Unsupported runtime extension ID: ' . (is_scalar($item) ? (string) $item : 'invalid'));
            }
            if (!in_array($item, $out, true)) {
                $out[] = $item;
            }
        }
        return $out;
    }

    private function isReleaseRevoked(array $registry, string $runtimeId, string $tag): bool
    {
        foreach (is_array($registry['revokedReleases'] ?? null) ? $registry['revokedReleases'] : [] as $rev) {
            if (is_string($rev) && ($rev === $tag || $rev === "{$runtimeId}@{$tag}")) {
                return true;
            }
            if (is_array($rev) && ($rev['tag'] ?? null) === $tag && (!isset($rev['runtimeId']) || $rev['runtimeId'] === $runtimeId)) {
                return true;
            }
        }
        return false;
    }

    private function writeExtensionsHtaccess(string $extDir): void
    {
        $htaccess = implode("\n", [
            'Options -Indexes',
            '<IfModule mod_mime.c>',
            '  AddType application/wasm .wasm',
            '  AddType text/javascript .mjs',
            '</IfModule>',
            '<IfModule mod_headers.c>',
            '  Header always set Access-Control-Allow-Origin "*"',
            '  Header always set X-Content-Type-Options "nosniff"',
            '</IfModule>',
            '',
        ]);
        $this->writeFileAtomic($extDir . DIRECTORY_SEPARATOR . '.htaccess', $htaccess);
    }

    private function writeCatalogueAtomic(string $extDir, array $runtimes): void
    {
        ksort($runtimes);
        $catalogue = [
            'catalogueSchemaVersion' => 1,
            'generatedAt' => gmdate('Y-m-d\TH:i:s\Z'),
            'repository' => self::REPOSITORY_URL,
            'license' => self::PROPRIETARY_LICENSE,
            'runtimes' => $runtimes,
        ];
        $json = json_encode($catalogue, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        $this->writeFileAtomic($extDir . DIRECTORY_SEPARATOR . 'catalogue.json', $json);
    }

    private function readInstalledCatalogue(string $extDir): ?array
    {
        $path = $extDir . DIRECTORY_SEPARATOR . 'catalogue.json';
        if (!is_file($path) || is_link($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || ($decoded['catalogueSchemaVersion'] ?? null) !== 1 || ($decoded['license'] ?? null) !== self::PROPRIETARY_LICENSE) {
            return null;
        }
        return $decoded;
    }

    /** @param array<string,string> $files */
    private function stageFilesAtomically(string $destDir, array $files): void
    {
        $parent = dirname($destDir);
        if (!is_dir($parent) && !@mkdir($parent, 0755, true) && !is_dir($parent)) {
            throw new \RuntimeException("Could not create extensions directory: {$parent}");
        }
        // Stage outside <webRoot> (under api/storage/zipp-ext-tmp) so file watchers
        // such as Vite dev server or AV scanners watching public/ cannot lock the
        // staging tree mid-install. If directory rename still fails (Windows locks or
        // cross-volume mounts), fall back to verified in-place writes.
        $stageRoot = $this->apiRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'zipp-ext-tmp';
        if (!is_dir($stageRoot) && !@mkdir($stageRoot, 0750, true) && !is_dir($stageRoot)) {
            $stageRoot = $parent;
        }
        $suffix = bin2hex(random_bytes(5));
        $tmpDir = $stageRoot . DIRECTORY_SEPARATOR . 'stage-' . basename($destDir) . '-' . $suffix;
        $prevDir = $parent . DIRECTORY_SEPARATOR . '.' . basename($destDir) . '.old-' . $suffix;
        $movedExisting = false;
        try {
            if (!@mkdir($tmpDir, 0755, true) && !is_dir($tmpDir)) {
                throw new \RuntimeException('Could not create staging directory.');
            }
            foreach ($files as $rel => $bytes) {
                $target = $tmpDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                $dir = dirname($target);
                if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                    throw new \RuntimeException("Could not create subdirectory for {$rel}.");
                }
                if (file_put_contents($target, $bytes) === false) {
                    throw new \RuntimeException("Could not write staged file {$rel}.");
                }
                @chmod($target, 0644);
            }

            $renamed = false;
            try {
                if (is_dir($destDir)) {
                    self::renameWithRetry($destDir, $prevDir);
                    $movedExisting = true;
                }
                self::renameWithRetry($tmpDir, $destDir);
                $renamed = true;
            } catch (\RuntimeException) {
                // Restore existing directory if we moved it before the second rename failed,
                // then fall through to the verified in-place sync fallback.
                if ($movedExisting && !is_dir($destDir) && is_dir($prevDir)) {
                    try {
                        self::renameWithRetry($prevDir, $destDir);
                        $movedExisting = false;
                    } catch (\Throwable) {
                        // syncFilesInPlace will recreate $destDir with verified contents below.
                    }
                }
            }

            if (!$renamed) {
                $this->syncFilesInPlace($destDir, $files);
                $this->rrmdir($tmpDir);
            }
            if (is_dir($prevDir)) {
                $this->rrmdir($prevDir);
            }
        } catch (\Throwable $e) {
            $this->rrmdir($tmpDir);
            if ($movedExisting && !is_dir($destDir) && is_dir($prevDir)) {
                try {
                    self::renameWithRetry($prevDir, $destDir);
                } catch (\Throwable) {
                    // leave original exception visible
                }
            }
            throw $e;
        }
    }

    /**
     * Verified copy-in-place fallback when atomic directory rename is refused
     * (e.g. Windows dev-server / antivirus directory locks, or cross-filesystem mounts).
     *
     * @param array<string,string> $files
     */
    private function syncFilesInPlace(string $destDir, array $files): void
    {
        if (!is_dir($destDir) && !@mkdir($destDir, 0755, true) && !is_dir($destDir)) {
            throw new \RuntimeException("Could not create runtime directory: {$destDir}");
        }
        $expectedRel = [];
        foreach ($files as $rel => $bytes) {
            $expectedRel[str_replace('\\', '/', $rel)] = true;
            $target = $destDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            $this->writeFileAtomic($target, $bytes);
            $actualSha = hash_file('sha256', $target);
            if (!is_string($actualSha) || !hash_equals(hash('sha256', $bytes), $actualSha)) {
                throw new \RuntimeException("Post-write SHA-256 verification failed for {$rel}.");
            }
        }
        // Remove any stale files left over from a previous install in $destDir.
        $basePrefix = rtrim($destDir, '/\\') . DIRECTORY_SEPARATOR;
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($destDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            $full = $item->getPathname();
            $rel = str_replace('\\', '/', substr($full, strlen($basePrefix)));
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($full);
            } elseif (!isset($expectedRel[$rel])) {
                @unlink($full);
            }
        }
    }

    private function writeFileAtomic(string $dest, string $bytes): void
    {
        $dir = dirname($dest);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException("Could not create directory {$dir}.");
        }
        $tmp = $dir . DIRECTORY_SEPARATOR . '.' . basename($dest) . '.partial-' . bin2hex(random_bytes(4));
        try {
            if (file_put_contents($tmp, $bytes, LOCK_EX) === false) {
                throw new \RuntimeException("Could not write temporary file for {$dest}.");
            }
            @chmod($tmp, 0644);
            try {
                self::renameWithRetry($tmp, $dest);
            } catch (\RuntimeException $renameErr) {
                // On Windows, replacing a file while a watcher briefly holds a read handle can
                // fail rename() even when direct write succeeds. Verify SHA-256 after writing.
                if (file_put_contents($dest, $bytes, LOCK_EX) === false) {
                    throw $renameErr;
                }
                @chmod($dest, 0644);
            }
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /** @return array{schemaVersion:int,lastRegistrySequence:int,licenseAcceptance:?array,installed:array<string,array>,selectedRuntimes:list<string>,autoUpdateOnUpgrade:bool,allowExperimental:bool,entitlementToken:?array} */
    private function readState(): array
    {
        $default = [
            'schemaVersion' => 1,
            'lastRegistrySequence' => self::MIN_REGISTRY_SEQUENCE,
            'licenseAcceptance' => null,
            'installed' => [],
            'selectedRuntimes' => [],
            'autoUpdateOnUpgrade' => true,
            'allowExperimental' => false,
            'entitlementToken' => null,
        ];
        if (!is_file($this->statePath)) {
            return $default;
        }
        $raw = @file_get_contents($this->statePath);
        if (!is_string($raw) || trim($raw) === '') {
            return $default;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return $default;
        }
        return [
            'schemaVersion' => 1,
            'lastRegistrySequence' => is_int($decoded['lastRegistrySequence'] ?? null)
                ? max(self::MIN_REGISTRY_SEQUENCE, $decoded['lastRegistrySequence'])
                : self::MIN_REGISTRY_SEQUENCE,
            'licenseAcceptance' => is_array($decoded['licenseAcceptance'] ?? null) ? $decoded['licenseAcceptance'] : null,
            'installed' => is_array($decoded['installed'] ?? null) ? $decoded['installed'] : [],
            'selectedRuntimes' => is_array($decoded['selectedRuntimes'] ?? null) ? array_values($decoded['selectedRuntimes']) : [],
            'autoUpdateOnUpgrade' => ($decoded['autoUpdateOnUpgrade'] ?? true) === true,
            'allowExperimental' => ($decoded['allowExperimental'] ?? false) === true,
            'entitlementToken' => is_array($decoded['entitlementToken'] ?? null) ? $decoded['entitlementToken'] : null,
        ];
    }

    private function writeState(array $state): void
    {
        $dir = dirname($this->statePath);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Could not create storage directory for extension state.');
        }
        $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        $tmp = $dir . DIRECTORY_SEPARATOR . '.zipp-ext-state-' . bin2hex(random_bytes(4));
        try {
            if (file_put_contents($tmp, $json, LOCK_EX) === false) {
                throw new \RuntimeException('Could not write extension state file.');
            }
            @chmod($tmp, 0640);
            try {
                self::renameWithRetry($tmp, $this->statePath);
            } catch (\RuntimeException $renameErr) {
                if (file_put_contents($this->statePath, $json, LOCK_EX) === false) {
                    throw $renameErr;
                }
                @chmod($this->statePath, 0640);
            }
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /**
     * @template T
     * @param callable():T $fn
     * @return T
     */
    private function withLock(callable $fn): mixed
    {
        $dir = dirname($this->statePath);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Extension storage directory is unavailable.');
        }
        $lockFp = @fopen($this->statePath . '.lock', 'c+');
        if ($lockFp === false) {
            throw new \RuntimeException('Could not open extension installation lock.');
        }
        try {
            if (!flock($lockFp, LOCK_EX)) {
                throw new \RuntimeException('Could not acquire extension installation lock.');
            }
            return $fn();
        } finally {
            @flock($lockFp, LOCK_UN);
            @fclose($lockFp);
        }
    }

    private function rrmdir(string $dir): void
    {
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);
            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $this->rrmdir($dir . DIRECTORY_SEPARATOR . $entry);
        }
        @rmdir($dir);
    }

    private function readEnv(string $name): string
    {
        if (class_exists(Environment::class)) {
            $v = Environment::get($name, '');
            if (is_string($v) && trim($v) !== '') {
                return trim($v);
            }
        }
        $g = getenv($name);
        if (is_string($g) && trim($g) !== '') {
            return trim($g);
        }
        $e = $_ENV[$name] ?? '';
        return is_string($e) ? trim($e) : '';
    }

    private static function renameWithRetry(string $src, string $dest): void
    {
        $attempts = PHP_OS_FAMILY === 'Windows' ? 8 : 1;
        for ($i = 0; $i < $attempts; $i++) {
            if (@rename($src, $dest)) {
                return;
            }
            if ($i < $attempts - 1) {
                usleep(35000 * ($i + 1));
            }
        }
        throw new \RuntimeException("Could not move {$src} into place at {$dest}.");
    }

    private static function validatePackPath(string $name): ?string
    {
        if ($name === '' || str_starts_with($name, '/') || str_contains($name, '\\') || str_contains($name, ':')) {
            return "unsafe non-normalized path \"{$name}\"";
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            return "control character in path \"{$name}\"";
        }
        if (strlen($name) > 512) {
            return 'path exceeds 512 chars';
        }
        $unsafe = ['', '.', '..', '__proto__', 'constructor', 'prototype'];
        foreach (explode('/', $name) as $seg) {
            if (in_array($seg, $unsafe, true)) {
                return "unsafe path segment \"{$seg}\" in \"{$name}\"";
            }
        }
        return null;
    }

    private static function assertSafeSegment(string $value, string $label): string
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/', $value) !== 1 || $value === '.' || $value === '..' || str_contains($value, '..')) {
            throw new \RuntimeException("Unsafe {$label}: \"{$value}\"");
        }
        return $value;
    }

    /** @return array<string,string> */
    private static function parseSums(string $text): array
    {
        $out = [];
        foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
            if (preg_match('/^([0-9a-f]{64})\s+\*?(.+?)\s*$/i', trim($line), $m) === 1) {
                $out[$m[2]] = strtolower($m[1]);
            }
        }
        return $out;
    }

    private static function isHex64(string $v): bool
    {
        return preg_match('/^[0-9a-f]{64}$/', $v) === 1;
    }

    private static function b64urlDecode(string $input): ?string
    {
        if ($input === '' || preg_match('/^[A-Za-z0-9_-]+$/', $input) !== 1) {
            return null;
        }
        $pad = (4 - (strlen($input) % 4)) % 4;
        $decoded = base64_decode(strtr($input, '-_', '+/') . str_repeat('=', $pad), true);
        return $decoded === false ? null : $decoded;
    }
}
