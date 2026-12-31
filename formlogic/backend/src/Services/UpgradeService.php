<?php

declare(strict_types=1);

namespace FormLogic\Services;

use FormLogic\Database\MySQLConnection;
use FormLogic\Support\DataEncryption;
use FormLogic\Support\DeploymentLayout;
use PDO;

/**
 * In-place upgrades through the admin panel: upload the CI-built release zip
 * (built UI at the zip root, backend under api/, manifest.json with sha256s),
 * validate + stage it, auto-export the MySQL database, snapshot the current
 * code, apply the new files, and roll back from the snapshot if needed.
 *
 * DATA SAFETY INVARIANTS (the reason this class exists):
 *  - api/.env, api/storage/** (per-form SQLite databases, uploads, packs) and
 *    api/logs/** are NEVER written by apply/rollback — every copy filters them
 *    on BOTH the source and destination side (see PROTECTED_API_PATHS).
 *  - the MySQL database is exported to a backup BEFORE any apply.
 *  - maintenance mode is enabled around an apply so nothing writes mid-swap.
 *  - schema migrations self-apply on the FIRST request served by the new code
 *    (MySQLConnection::ensureSchemaCurrent md5-stamps itself), so this class
 *    never runs new-version migrations from old loaded classes.
 */
class UpgradeService
{
    /** Well under the 4 MB some servers still default max_allowed_packet to. */
    private const DUMP_STATEMENT_BYTES = 1024 * 1024;

    /** Paths (relative to the api root) an upgrade must never write or restore over. */
    private const PROTECTED_API_PATHS = ['.env', 'storage', 'logs'];

    /** Web-root entries never touched when applying the zip-root files (the api
     *  dir is handled by the api-side copy; on dev machines webRoot/api is a junction).
     *  `.well-known` is operator data (ACME challenges etc.) — never managed.
     *  `extensions` holds operator-installed proprietary ZIPP Runtime Extensions
     *  fetched from f2i-com/zipp-extensions after licence acceptance. */
    private const PROTECTED_WEB_PATHS = ['api', '.well-known', 'extensions'];

    /** Package files that live OUTSIDE the manifest inventory (the manifest
     *  cannot list itself; the signature envelope signs the manifest bytes). */
    private const MANIFEST_EXEMPT_FILES = ['manifest.json', 'manifest.sig.json', '.staged-info.json'];

    /** ZIP-root metadata kept beside api/VERSION on a split site. */
    private const PRIVATE_METADATA = ['manifest.json', 'manifest.sig.json', 'engine-identity.json'];

    /** Where the web server is another user than PHP, it has to be able to enter a new folder of assets. */
    private const WEB_DIR_MODE = 0755;

    private const SNAPSHOTS_KEPT = 3;

    /** The first release that can read what DATA_ENCRYPTION_KEY sealed. */
    private const READS_SEALED_DATA_SINCE = '0.1.18';

    /** The first release that holds an app to the passes its settings require (settings.requires). */
    private const GATES_APPS_SINCE = '0.1.23';

    /** gatedApps(), counted once for a listing of the snapshots. */
    private ?int $gatedApps = null;

    /** The end of that refusal, for a page. bin/upgrade.php swaps it for its flag. */
    public const CONFIRM_ROLLBACK = 'Confirm the rollback to go ahead. If nothing asks you to, reload this page.';

    /** Room left for the database export, whose size isn't known until it is written. */
    private const SPARE_DISK_BYTES = 256 * 1024 * 1024;
    /** What every FormLogic release carries (a single-domain package). */
    private const REQUIRED_RELEASE_FILES = ['index.html', 'api/public/index.php', 'api/vendor/autoload.php', 'api/database/schema.sql'];

    private PDO $pdo;
    /** Raw pinned Ed25519 release public key, or null when none is configured. */
    private ?string $releasePublicKeyRaw;
    /** Conspicuous development-only override — force-disabled in production. */
    private bool $allowUnsignedDev;
    private bool $production;

    public function __construct(
        private string $apiRoot,
        private MySQLConnection $mysql,
        private MaintenanceService $maintenance,
        ?string $releasePublicKeyB64 = null,
        ?bool $allowUnsigned = null,
        ?bool $isProduction = null,
        private ?GitHubReleaseService $githubReleases = null,
        private ?ZippExtensionInstallerService $extensionInstaller = null,
    ) {
        $this->pdo = $mysql->getConnection();
        $keyB64 = $releasePublicKeyB64 ?? (string) ($_ENV['UPGRADE_RELEASE_PUBKEY'] ?? '');
        if ($keyB64 === '') {
            $this->releasePublicKeyRaw = null;
        } else {
            $raw = base64_decode($keyB64, true);
            if (!is_string($raw) || strlen($raw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                throw new \RuntimeException('UPGRADE_RELEASE_PUBKEY must be a base64 32-byte Ed25519 public key');
            }
            $this->releasePublicKeyRaw = $raw;
        }
        $this->production = $isProduction ?? ((string) ($_ENV['APP_ENV'] ?? '') === 'production');
        $override = $allowUnsigned
            ?? filter_var((string) ($_ENV['UPGRADE_ALLOW_UNSIGNED'] ?? ''), FILTER_VALIDATE_BOOLEAN);
        // The override can never be enabled in production, accidentally or not.
        $this->allowUnsignedDev = $override && !$this->production;
    }

    public static function defaultApiRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    // ── layout + status ─────────────────────────────────────────────────────

    /** Resolve the live layout for both apply and rollback, independently of the ZIP layout. */
    public function layout(): array
    {
        return DeploymentLayout::detect($this->apiRoot, $_ENV['FORMLOGIC_WEB_ROOT'] ?? null);
    }

    /** The running app version: api/VERSION (written by the packager) → schema_meta stamp → 'dev'. */
    public function currentVersion(): string
    {
        $file = $this->apiRoot . '/VERSION';
        if (is_file($file)) {
            $v = trim((string) @file_get_contents($file));
            if ($v !== '') {
                return $v;
            }
        }
        try {
            $stmt = $this->pdo->query("SELECT meta_value FROM schema_meta WHERE meta_key = 'app_version'");
            $v = $stmt ? $stmt->fetchColumn() : false;
            if ($v !== false && $v !== null && $v !== '') {
                return (string) $v;
            }
        } catch (\Throwable) {
        }
        return 'dev';
    }

    public function status(): array
    {
        return [
            'currentVersion' => $this->currentVersion(),
            'layout' => $this->layout(),
            'staged' => $this->stagedInfo(),
            'backups' => $this->listBackups(),
            'history' => $this->history(),
            'maintenance' => $this->maintenance->status(),
            'extensions' => $this->extensions()->upgradeSummary(),
        ];
    }

    private function extensions(): ZippExtensionInstallerService
    {
        if ($this->extensionInstaller === null) {
            $layout = $this->layout();
            $this->extensionInstaller = new ZippExtensionInstallerService($this->apiRoot, $layout['webRoot']);
        }
        return $this->extensionInstaller;
    }

    private function github(): GitHubReleaseService
    {
        return $this->githubReleases ??= new GitHubReleaseService();
    }

    public function latestOfficialRelease(): ?array
    {
        $release = $this->github()->latest();
        if ($release !== null) {
            $release['isNewer'] = version_compare($release['version'], $this->normalizeVersion($this->currentVersion()), '>');
        }
        return $release;
    }

    public function stageOfficialRelease(int $releaseId, int $assetId, string $digest): array
    {
        @set_time_limit(240);
        $release = $this->github()->resolve($releaseId, $assetId, $digest);
        if (!is_dir($this->uploadsDir()) && !@mkdir($this->uploadsDir(), 0750, true)) {
            throw new \RuntimeException('Cannot create the release download directory.');
        }
        $download = tempnam($this->uploadsDir(), '.github-');
        if ($download === false) throw new \RuntimeException('Cannot create the release download file.');
        try {
            $this->github()->download($release, $download);
            return $this->stageArchive($download, $release);
        } finally {
            @unlink($download);
        }
    }

    // ── upload + validate + stage ───────────────────────────────────────────

    /**
     * Accept an uploaded package zip, extract it into an IMMUTABLE per-digest
     * package directory, and fully verify it (review FL-006/FL-008): a signed
     * manifest whose inventory covers every file exactly once, verified against
     * the pinned release key. Unsigned/incomplete packages are refused — the
     * development override cannot be enabled in production. Official downloads
     * use the separate GitHub-verified staging path. Returns the staged-package report (packageId +
     * digest bind the later apply to these exact bytes).
     *
     * @throws \RuntimeException on any validation failure (staging is cleared)
     * @throws UpgradeInProgressException when another upgrade operation runs
     */
    public function stageUploadedPackage(string $zipPath): array
    {
        return $this->stageArchive($zipPath);
    }

    private function stageArchive(string $zipPath, ?array $officialRelease = null): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('The PHP zip extension is required for upgrades');
        }
        return $this->withUpgradeLock(function () use ($zipPath, $officialRelease): array {
            $trustedManifest = $officialRelease === null ? null : $this->github()->verifyArchive($zipPath, $officialRelease);
            $digest = (string) hash_file('sha256', $zipPath);
            $packageId = 'pkg-' . substr($digest, 0, 32);
            $dir = $this->packagesDir() . '/' . $packageId;
            $this->rrmdir($dir);
            if (!@mkdir($dir, 0750, true)) {
                throw new \RuntimeException('Cannot create the package staging directory');
            }

            try {
                $zip = new \ZipArchive();
                if ($zip->open($zipPath) !== true) {
                    throw new \RuntimeException('The uploaded file is not a readable zip archive');
                }
                // Zip-slip guard: refuse entries that escape the staging dir.
                $expandedBytes = 0;
                if ($zip->numFiles > 50000) throw new \RuntimeException('The release archive contains too many entries.');
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $entryStat = $zip->statIndex($i);
                    $expandedBytes += $entryStat['size'] ?? 0;
                    if ($expandedBytes > 2 * 1024 * 1024 * 1024) throw new \RuntimeException('The expanded release exceeds 2 GiB.');
                    $name = (string) $zip->getNameIndex($i);
                    $norm = str_replace('\\', '/', $name);
                    if (str_contains($norm, '../') || str_starts_with($norm, '/') || preg_match('/^[a-zA-Z]:/', $norm)) {
                        throw new \RuntimeException("Unsafe path in archive: {$name}");
                    }
                }
                if ($trustedManifest === null) {
                    $this->verifyArchiveBeforeExtraction($zip, null);
                }
                if (!$zip->extractTo($dir)) {
                    throw new \RuntimeException('Could not extract the archive (disk full or permissions?)');
                }
                $zip->close();

                $report = $this->verifyPackageTree($dir, $trustedManifest);
                $siteFiles = $this->siteFiles($dir, $report['version']);

                $info = [
                    'packageId' => $packageId,
                    'digest' => $digest,
                    'version' => $report['version'],
                    'integrity' => $report['integrity'],
                    'verifiedFiles' => $report['verifiedFiles'],
                    'siteFiles' => count($siteFiles),
                    'currentVersion' => $this->currentVersion(),
                    'isDowngrade' => version_compare($this->normalizeVersion($report['version']), $this->normalizeVersion($this->currentVersion()), '<'),
                    'stagedAt' => gmdate('c'),
                    'state' => 'verified',
                    'officialRelease' => $officialRelease,
                ];
                if ($officialRelease !== null && !copy($zipPath, $this->officialArchivePath())) {
                    throw new \RuntimeException('Cannot retain the verified release ZIP for installation.');
                }
                $encoded = (string) json_encode($info);
                if (file_put_contents("{$dir}/.staged-info.json", $encoded) === false
                    || file_put_contents($this->pointerFile(), $encoded) === false
                ) {
                    throw new \RuntimeException('Could not record the staged package');
                }
                if ($officialRelease === null) @unlink($this->officialArchivePath());
                // Exactly one staged package at a time: retire the others.
                foreach (scandir($this->packagesDir()) ?: [] as $entry) {
                    if ($entry !== '.' && $entry !== '..' && $entry !== $packageId) {
                        $this->rrmdir($this->packagesDir() . '/' . $entry);
                    }
                }
                $this->rrmdir($this->legacyStagingDir());
                return $info;
            } catch (\Throwable $e) {
                $this->rrmdir($dir);
                throw $e instanceof \RuntimeException ? $e : new \RuntimeException($e->getMessage(), 0, $e);
            }
        });
    }

    /**
     * Full package-tree verification (review FL-006). Runs at staging AND
     * again immediately before apply:
     *  - structural sanity (single-domain FormLogic package);
     *  - manifest.json present, well-formed, every listed file existing with
     *    the exact sha256, safe paths, no case-variant duplicates;
     *  - NO unlisted regular file anywhere in the tree;
     *  - an Ed25519 signature over the exact manifest bytes by the PINNED
     *    release key (unknown key IDs and bad signatures are refused).
     * Official downloads may instead supply the manifest hash from an archive
     * independently matched to GitHub's digest. Uploaded ZIPs still require a
     * pinned signature, except for the explicit development override.
     *
     * @return array{integrity: string, verifiedFiles: int, version: string}
     */
    private function verifyPackageTree(string $dir, ?string $trustedManifest = null): array
    {
        foreach (self::REQUIRED_RELEASE_FILES as $required) {
            if (!is_file("{$dir}/{$required}")) {
                throw new \RuntimeException("Not a FormLogic release package — missing {$required}");
            }
        }

        $manifestPath = "{$dir}/manifest.json";
        if (!is_file($manifestPath)) {
            if ($this->allowUnsignedDev) {
                $version = trim((string) @file_get_contents("{$dir}/VERSION"));
                if ($version === '') {
                    throw new \RuntimeException('The package carries no version (no manifest.json and no VERSION file)');
                }
                return ['integrity' => 'unsigned-dev-override', 'verifiedFiles' => 0, 'version' => $version];
            }
            throw new \RuntimeException('This package has no manifest.json — unverifiable releases are refused (development installs may set UPGRADE_ALLOW_UNSIGNED=true)');
        }
        $manifestBytes = (string) file_get_contents($manifestPath);
        $manifest = json_decode($manifestBytes, true);
        if (!is_array($manifest) || !is_string($manifest['version'] ?? null) || !is_array($manifest['files'] ?? null)) {
            throw new \RuntimeException('manifest.json is present but malformed');
        }

        $sigPath = "{$dir}/manifest.sig.json";
        $integrity = $this->manifestIntegrity($manifestBytes, is_file($sigPath) ? (string) file_get_contents($sigPath) : null, $trustedManifest);

        // Inventory: complete, exact, and exclusive.
        $verified = 0;
        $listed = [];
        foreach ($manifest['files'] as $rel => $sha) {
            $rel = (string) $rel;
            $norm = str_replace('\\', '/', $rel);
            if (
                $norm === '' || str_contains($norm, '../') || str_starts_with($norm, '/')
                || preg_match('/^[a-zA-Z]:/', $norm) || str_contains($norm, "\0")
            ) {
                throw new \RuntimeException("Unsafe path in manifest: {$rel}");
            }
            $key = strtolower($norm);
            if (isset($listed[$key])) {
                throw new \RuntimeException("Duplicate manifest entry: {$rel}");
            }
            $listed[$key] = true;
            $abs = "{$dir}/{$norm}";
            if (!is_file($abs)) {
                throw new \RuntimeException("Package integrity failure: {$rel} listed in the manifest is missing");
            }
            if (!hash_equals((string) $sha, hash_file('sha256', $abs) ?: '')) {
                throw new \RuntimeException("Package integrity failure: {$rel} does not match its manifest checksum");
            }
            $verified++;
        }
        foreach ($this->walkRelativeFiles($dir) as $rel) {
            if (in_array($rel, self::MANIFEST_EXEMPT_FILES, true)) {
                continue;
            }
            if (!isset($listed[strtolower($rel)])) {
                throw new \RuntimeException("Package integrity failure: {$rel} is not listed in the manifest — refused");
            }
        }

        return ['integrity' => $integrity, 'verifiedFiles' => $verified, 'version' => (string) $manifest['version']];
    }

    /**
     * Whether manifest.json is the one a release vouches for: it matches the manifest of an archive
     * independently matched to GitHub's digest, or carries an Ed25519 signature by the PINNED
     * release key (unknown key IDs and bad signatures are refused), or the explicit development
     * override applies. Returns the integrity label; throws when none holds.
     */
    private function manifestIntegrity(string $manifestBytes, ?string $sigBytes, ?string $trustedManifest): string
    {
        if ($trustedManifest !== null) {
            if (!hash_equals($trustedManifest, hash('sha256', $manifestBytes))) {
                throw new \RuntimeException('The staged manifest no longer matches the verified GitHub release.');
            }
            $integrity = 'github-release';
        } elseif ($this->releasePublicKeyRaw !== null) {
            if ($sigBytes === null) {
                throw new \RuntimeException('This package is unsigned (manifest.sig.json is missing) — refused');
            }
            $sig = json_decode($sigBytes, true);
            if (!is_array($sig) || ($sig['algorithm'] ?? null) !== 'ed25519' || !is_string($sig['signature'] ?? null)) {
                throw new \RuntimeException('manifest.sig.json is malformed');
            }
            $pinnedKeyId = substr(hash('sha256', $this->releasePublicKeyRaw), 0, 16);
            if (($sig['keyId'] ?? null) !== $pinnedKeyId) {
                throw new \RuntimeException('This package is signed by an unknown release key — refused');
            }
            $sigRaw = base64_decode((string) $sig['signature'], true);
            if (
                !is_string($sigRaw) || strlen($sigRaw) !== SODIUM_CRYPTO_SIGN_BYTES
                || !sodium_crypto_sign_verify_detached($sigRaw, $manifestBytes, $this->releasePublicKeyRaw)
            ) {
                throw new \RuntimeException('Package signature verification FAILED — refused');
            }
            $integrity = 'signed';
        } elseif ($this->allowUnsignedDev) {
            $integrity = 'unsigned-dev-override';
        } else {
            throw new \RuntimeException(
                $this->production
                    ? 'Production refuses unverifiable uploaded ZIPs. Use Download and verify for an official GitHub release, or pin UPGRADE_RELEASE_PUBKEY to verify uploaded ZIPs'
                    : 'No release signing key is pinned — set UPGRADE_RELEASE_PUBKEY, or UPGRADE_ALLOW_UNSIGNED=true on a development install'
            );
        }
        return $integrity;
    }

    /**
     * Judge an uploaded release inside the ZIP before any of it is written: the manifest must
     * pass manifestIntegrity(), every entry must be listed in it (bar the manifest files
     * themselves) and be there once, and every entry's bytes, the manifest files' too, read no
     * further than the size its headers declare, must match the listed checksum. A refused
     * archive leaves nothing on disk; the extracted tree is verified again afterwards
     * (verifyPackageTree), and once more before apply.
     */
    private function verifyArchiveBeforeExtraction(\ZipArchive $zip, ?string $trustedManifest): void
    {
        foreach (self::REQUIRED_RELEASE_FILES as $required) {
            if ($zip->locateName($required) === false) {
                throw new \RuntimeException("Not a FormLogic release package — missing {$required}");
            }
        }
        $manifestBytes = $zip->getFromName('manifest.json');
        if ($manifestBytes === false) {
            if ($this->allowUnsignedDev) {
                return; // the development override stages manifest-less trees; verifyPackageTree decides
            }
            throw new \RuntimeException('This package has no manifest.json — unverifiable releases are refused (development installs may set UPGRADE_ALLOW_UNSIGNED=true)');
        }
        $manifest = json_decode($manifestBytes, true);
        if (!is_array($manifest) || !is_string($manifest['version'] ?? null) || !is_array($manifest['files'] ?? null)) {
            throw new \RuntimeException('manifest.json is present but malformed');
        }
        $sigBytes = $zip->getFromName('manifest.sig.json');
        $this->manifestIntegrity($manifestBytes, $sigBytes === false ? null : $sigBytes, $trustedManifest);

        $listed = [];
        foreach ($manifest['files'] as $rel => $sha) {
            $listed[strtolower(str_replace('\\', '/', (string) $rel))] = (string) $sha;
        }
        // A ZIP may hold two entries with one name. A read by name returns the first and
        // extractTo() writes them in order, so the last is what lands on disk: each entry is
        // read by its position, and a name used twice (the manifest files' included, which
        // are read by name above) is refused. No release carries one.
        $seen = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $name = str_replace('\\', '/', (string) ($stat['name'] ?? ''));
            if ($name === '' || str_ends_with($name, '/')) {
                continue;
            }
            if (isset($seen[strtolower($name)])) {
                throw new \RuntimeException("Package integrity failure: {$name} is in the archive more than once — refused");
            }
            $seen[strtolower($name)] = true;
            // The manifest files are not listed in the manifest, so they have no checksum to
            // meet, but they are extracted like the rest and so are held to their declared
            // size like the rest (read by name above, they were read only that far).
            $exempt = in_array($name, self::MANIFEST_EXEMPT_FILES, true);
            $expected = $listed[strtolower($name)] ?? null;
            if ($expected === null && !$exempt) {
                throw new \RuntimeException("Package integrity failure: {$name} is not listed in the manifest — refused");
            }
            $stream = $zip->getStreamIndex($i);
            if ($stream === false) {
                throw new \RuntimeException("Package integrity failure: {$name} could not be read");
            }
            $declared = (int) ($stat['size'] ?? 0);
            $ctx = hash_init('sha256');
            $read = 0;
            while (!feof($stream)) {
                $chunk = fread($stream, 1024 * 1024);
                if ($chunk === false) {
                    break;
                }
                $read += strlen($chunk);
                if ($read > $declared) {
                    fclose($stream);
                    throw new \RuntimeException("Package integrity failure: {$name} is larger than the archive declares");
                }
                hash_update($ctx, $chunk);
            }
            fclose($stream);
            if (!$exempt && !hash_equals((string) $expected, hash_final($ctx))) {
                throw new \RuntimeException("Package integrity failure: {$name} does not match its manifest checksum");
            }
        }
    }

    public function stagedInfo(): ?array
    {
        $file = $this->pointerFile();
        if (!is_file($file)) {
            return null;
        }
        $info = json_decode((string) file_get_contents($file), true);
        if (!is_array($info) || !is_string($info['packageId'] ?? null) || !preg_match('/^pkg-[0-9a-f]{32}$/D', $info['packageId'])) {
            return null;
        }
        if (!is_dir($this->packagesDir() . '/' . $info['packageId'])) {
            return null;
        }
        return $info;
    }

    public function discardStagedPackage(): void
    {
        $this->withUpgradeLock(function (): bool {
            $info = $this->stagedInfo();
            if ($info !== null) {
                $this->rrmdir($this->packagesDir() . '/' . $info['packageId']);
            }
            @unlink($this->pointerFile());
            @unlink($this->officialArchivePath());
            $this->rrmdir($this->legacyStagingDir());
            return true;
        });
    }

    // ── apply ────────────────────────────────────────────────────────────────

    /**
     * Apply the staged package. Steps (each recorded in the returned journal):
     * verify identity + signature again → maintenance on → DB export → code
     * snapshot → copy api/ (protected paths excluded) → remove stale managed
     * files → copy web-root files (+ stale removal) → stamp version → history.
     * Migrations run automatically on the next request served by the new code.
     *
     * Review FL-008: the caller names the exact package (`packageId`, and
     * optionally the upload digest) it reviewed; a concurrent re-stage yields
     * a typed mismatch instead of silently applying different bytes, and the
     * whole operation holds the cross-process upgrade lock. The immutable
     * staged tree is fully re-verified (signature + inventory) immediately
     * before any file is copied (review FL-006).
     *
     * @throws \RuntimeException with the journal context on failure
     */
    /**
     * @param array{syncExtensions?:?bool,acceptExtensionLicense?:bool,extensionRuntimes?:?list<string>} $extensionOptions
     * @throws \RuntimeException with the journal context on failure
     */
    public function apply(string $actingUserId, bool $keepMaintenanceOn = false, ?string $packageId = null, ?string $expectedDigest = null, bool $allowDowngrade = false, array $extensionOptions = []): array
    {
        @set_time_limit(600);
        return $this->withUpgradeLock(function () use ($actingUserId, $keepMaintenanceOn, $packageId, $expectedDigest, $allowDowngrade, $extensionOptions): array {
            $staged = $this->stagedInfo();
            if ($staged === null) {
                throw new \RuntimeException('No validated package is staged — upload one first');
            }
            if ($packageId !== null && $packageId !== $staged['packageId']) {
                throw new StagedPackageMismatchException("expected {$packageId}, staged is {$staged['packageId']}");
            }
            if ($expectedDigest !== null && !hash_equals((string) ($staged['digest'] ?? ''), $expectedDigest)) {
                throw new StagedPackageMismatchException('the content digest differs');
            }
            if (($staged['state'] ?? 'verified') !== 'verified') {
                throw new \RuntimeException("The staged package is in state '{$staged['state']}' — re-stage it");
            }
            $layout = $this->layout();
            if (!$layout['supported']) {
                throw new \RuntimeException($layout['error'] ?? 'This installation layout is not recognized');
            }
            $staging = $this->packagesDir() . '/' . $staged['packageId'];

            // Re-verify the immutable tree RIGHT before touching the live code:
            // signature or fresh GitHub archive verification, complete inventory, no unlisted file.
            $trustedManifest = null;
            if (($staged['integrity'] ?? null) === 'github-release') {
                $selection = $staged['officialRelease'] ?? [];
                $release = $this->github()->resolve(
                    (int) ($selection['releaseId'] ?? 0), (int) ($selection['assetId'] ?? 0), (string) ($staged['digest'] ?? '')
                );
                $trustedManifest = $this->github()->verifyArchive($this->officialArchivePath(), $release);
            }
            $report = $this->verifyPackageTree($staging, $trustedManifest);
            if ($report['version'] !== ($staged['version'] ?? null)) {
                throw new StagedPackageMismatchException('the package version changed on disk');
            }
            // An older release can bring back what a newer one fixed.
            if (!$allowDowngrade && version_compare($this->normalizeVersion($report['version']), $this->normalizeVersion($this->currentVersion()), '<')) {
                throw new DowngradeNotConfirmedException('This package is older than the running version. Confirm the downgrade to install it.');
            }
            $siteFiles = $this->siteFiles($staging, $report['version']);
            $this->assertRoomFor($staging);

            $journal = [];
            $fromVersion = $this->currentVersion();
            $maintenanceWasOn = $this->maintenance->enabled();

            // 1. Close the site so nothing writes mid-swap (kept on if it already was).
            if (!$maintenanceWasOn) {
                $this->maintenance->enable('We are upgrading FormLogic — back in a few minutes.', $actingUserId);
            }
            $journal[] = 'Maintenance mode enabled';
            $this->markPointerState('applying');

            try {
                // 2. Automatic database export + code snapshot = the revert point.
                $backupId = gmdate('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
                $backupDir = $this->backupsDir() . '/' . $backupId;
                @mkdir($backupDir, 0750, true);
                $this->dumpDatabase("{$backupDir}/database.sql.gz");
                $journal[] = 'Database exported to backup';

                $counts = $this->copyTree($this->apiRoot, "{$backupDir}/api", self::PROTECTED_API_PATHS);
                $journal[] = "Backend snapshot taken ({$counts} files)";
                $counts = $this->copyTree($layout['webRoot'], "{$backupDir}/web", self::PROTECTED_WEB_PATHS);
                $journal[] = "Frontend snapshot taken ({$counts} files)";
                file_put_contents("{$backupDir}/backup-info.json", json_encode([
                    'id' => $backupId, 'at' => gmdate('c'), 'version' => $fromVersion, 'by' => $actingUserId,
                ], JSON_PRETTY_PRINT));

                // Read now: the copy below replaces the manifest that says what this install shipped.
                $shipped = $this->shippedFiles($layout);

                // 3. Apply: backend first, then the web root. Protected paths are
                //    excluded on the DESTINATION side, and the package's own (empty)
                //    api/storage skeleton is excluded on the SOURCE side — the
                //    per-form SQLite databases are never written under any input.
                //    After each copy, files the installed release shipped that are
                //    ABSENT from the package are removed (review FL-007: obsolete
                //    public endpoints must not stay deployed). Anything else in these
                //    folders is the host's or the operator's, and stays.
                $counts = $this->copyTree("{$staging}/api", $this->apiRoot, self::PROTECTED_API_PATHS);
                $journal[] = "Backend files applied ({$counts} files)";
                $removed = $this->deleteStale($this->apiRoot, "{$staging}/api", self::PROTECTED_API_PATHS, $shipped['api']);
                $journal[] = "Stale backend files removed ({$removed})";
                foreach ($siteFiles as $rel => $file) {
                    $this->copyEntry($file, "{$this->apiRoot}/{$rel}", 0750);
                }
                if ($siteFiles !== []) {
                    $journal[] = "This site's own files kept (" . count($siteFiles) . ')';
                }
                // The one file under api/storage a release owns: storage/.htaccess, which keeps
                // the directory from being served over HTTP. Nothing is copied into storage/
                // (above), so an install from before that file existed would never get it. It
                // is laid down where there is none; an operator's own is left alone.
                $storageRules = "{$staging}/api/storage/.htaccess";
                $installedRules = $this->apiRoot . '/storage/.htaccess';
                if (is_file($storageRules) && !file_exists($installedRules) && is_dir(dirname($installedRules))
                    && !$this->hasLink($this->apiRoot, 'storage/.htaccess')) {
                    $journal[] = @copy($storageRules, $installedRules)
                        ? 'storage/.htaccess added (nothing under storage/ is served over HTTP)'
                        : 'storage/.htaccess could NOT be written: copy it from the release into api/storage';
                }
                [$counts, $removed] = $this->installWebFiles($staging, $layout, $shipped);
                $journal[] = "Frontend files applied ({$counts} files)";
                $journal[] = "Stale frontend files removed ({$removed})";
                $rules = array_filter(DeploymentLayout::ROUTING_FILES, static fn (string $rel): bool =>
                    isset($shipped['hashes'][$rel]) && $shipped['hashes'][$rel] !== @hash_file('sha256', "{$staging}/{$rel}"));
                if ($rules !== []) {
                    $journal[] = 'This release changes the web server rules (' . implode(', ', $rules)
                        . '). If this server keeps its own copy of them, make the same change there';
                }
                if ($shipped['api'] === [] && $shipped['web'] === []) {
                    $journal[] = 'This install has no manifest.json, so no old files were removed';
                }
                $this->dropCachedCode();

                // 4. Version stamps: api/VERSION already copied; mirror into schema_meta
                //    (the same stamp bin/upgrade.php writes) so --check agrees.
                $this->stampSchemaMeta($staged['version']);
                $journal[] = "Version stamped ({$fromVersion} → {$staged['version']})";

                $this->appendHistory([
                    'action' => 'upgrade', 'at' => gmdate('c'), 'by' => $actingUserId,
                    'fromVersion' => $fromVersion, 'toVersion' => $staged['version'],
                    'backupId' => $backupId, 'integrity' => $staged['integrity'],
                ]);
                $this->rrmdir($staging);
                @unlink($this->pointerFile());
                @unlink($this->officialArchivePath());
                $this->pruneSnapshots();

                // 5. Reopen unless the admin asked to stay closed (or it was already closed).
                if (!$maintenanceWasOn && !$keepMaintenanceOn) {
                    $this->maintenance->disable($actingUserId);
                    $journal[] = 'Maintenance mode disabled';
                } else {
                    $journal[] = 'Maintenance mode left ON (turn it off from the Maintenance tab)';
                }
                $journal[] = 'Schema migrations will run automatically on the next request';

                // 6. Optional/automatic ZIPP Runtime Extensions refresh (non-fatal: a transient
                //    GitHub outage never leaves a completed FormLogic upgrade in maintenance mode).
                $syncExtensions = $extensionOptions['syncExtensions'] ?? null;
                $acceptExtLicense = ($extensionOptions['acceptExtensionLicense'] ?? false) === true;
                $extRuntimes = isset($extensionOptions['extensionRuntimes']) && is_array($extensionOptions['extensionRuntimes'])
                    ? array_values($extensionOptions['extensionRuntimes'])
                    : null;
                if ($syncExtensions !== false) {
                    try {
                        $installer = $this->extensions();
                        if ($syncExtensions === true && $acceptExtLicense) {
                            $extRes = $installer->install(
                                $extRuntimes,
                                true,
                                true,
                                $actingUserId,
                                'admin-upgrade'
                            );
                            $labels = array_map(
                                static fn (array $r): string => "{$r['runtimeId']} {$r['version']}",
                                $extRes['installed']
                            );
                            $journal[] = 'ZIPP Runtime Extensions installed/updated (' . implode(', ', $labels) . ')';
                        } else {
                            $extRes = $installer->refreshInstalledIfAccepted($actingUserId, $syncExtensions === true);
                            if (($extRes['skipped'] ?? true) === false) {
                                $labels = array_map(
                                    static fn (array $r): string => "{$r['runtimeId']} {$r['version']}",
                                    $extRes['updated'] ?? []
                                );
                                $journal[] = 'ZIPP Runtime Extensions refreshed (' . implode(', ', $labels) . ')';
                            } elseif ($syncExtensions === true) {
                                $journal[] = 'ZIPP Runtime Extensions skipped: ' . ($extRes['reason'] ?? 'not installed');
                            }
                        }
                    } catch (\Throwable $extErr) {
                        $journal[] = 'ZIPP Runtime Extensions refresh deferred (' . $extErr->getMessage() . ') — retry from Admin → Platform → Runtime extensions';
                    }
                }

                return [
                    'ok' => true,
                    'fromVersion' => $fromVersion,
                    'toVersion' => $staged['version'],
                    'backupId' => $backupId,
                    'journal' => $journal,
                ];
            } catch (\Throwable $e) {
                // Leave maintenance ON — a half-applied tree must not serve users.
                $this->markPointerState('failed', $e->getMessage());
                $journal[] = 'FAILED: ' . $e->getMessage();
                throw new \RuntimeException(
                    'Upgrade failed (site left in maintenance mode; use Rollback if files were already applied): '
                    . $e->getMessage() . ' | journal: ' . implode(' → ', $journal),
                    0,
                    $e
                );
            }
        });
    }

    // ── rollback / restore ──────────────────────────────────────────────────

    /**
     * Restore the code snapshot from a backup (the DB is NOT auto-restored —
     * see restoreDatabase). Review FL-007: the snapshot is authoritative —
     * files the release being left shipped that were not in the snapshot are
     * REMOVED, so the prior inventory is reconstructed; protected data/config
     * paths and the host's own files stay untouched.
     *
     * @throws DowngradeNotConfirmedException when the snapshot can't read this site's sealed data
     */
    public function rollback(string $backupId, string $actingUserId, bool $allowDowngrade = false): array
    {
        @set_time_limit(600);
        return $this->withUpgradeLock(fn (): array => $this->rollbackLocked($backupId, $actingUserId, $allowDowngrade));
    }

    private function rollbackLocked(string $backupId, string $actingUserId, bool $allowDowngrade): array
    {
        $backupDir = $this->backupDirFor($backupId);
        $layout = $this->layout();
        if (!$layout['supported']) {
            throw new \RuntimeException($layout['error'] ?? 'This installation layout is not recognized');
        }
        if (!is_dir("{$backupDir}/api") || !is_dir("{$backupDir}/web")) {
            throw new \RuntimeException('This backup has no code snapshot to restore');
        }
        // Written last: without it the copy stopped part way, and restoring would delete what it lacks.
        if (!is_file("{$backupDir}/backup-info.json")) {
            throw new \RuntimeException('This backup was never finished. The upgrade that made it had not touched the site yet, so there is nothing to roll back from it.');
        }
        $info = json_decode((string) @file_get_contents("{$backupDir}/backup-info.json"), true);
        $restoredVersion = is_array($info) ? (string) ($info['version'] ?? 'unknown') : 'unknown';
        $warning = $allowDowngrade ? null : $this->rollbackWarning($restoredVersion);
        if ($warning !== null) {
            throw new DowngradeNotConfirmedException($warning . ' ' . self::CONFIRM_ROLLBACK);
        }

        $maintenanceWasOn = $this->maintenance->enabled();
        if (!$maintenanceWasOn) {
            $this->maintenance->enable('We are restoring a previous version — back shortly.', $actingUserId);
        }
        $journal = ['Maintenance mode enabled'];
        $fromVersion = $this->currentVersion();
        $shipped = $this->shippedFiles($layout);

        $counts = $this->copyTree("{$backupDir}/api", $this->apiRoot, self::PROTECTED_API_PATHS);
        $journal[] = "Backend restored ({$counts} files)";
        $removed = $this->deleteStale($this->apiRoot, "{$backupDir}/api", self::PROTECTED_API_PATHS, $shipped['api']);
        $journal[] = "Backend files not in the snapshot removed ({$removed})";
        [$counts, $removed] = $this->installWebFiles("{$backupDir}/web", $layout, $shipped, "{$backupDir}/api");
        $journal[] = "Frontend restored ({$counts} files)";
        $journal[] = "Frontend files not in the snapshot removed ({$removed})";
        $this->dropCachedCode();

        $this->stampSchemaMeta($restoredVersion !== 'unknown' ? $restoredVersion : $fromVersion);

        $this->appendHistory([
            'action' => 'rollback', 'at' => gmdate('c'), 'by' => $actingUserId,
            'fromVersion' => $fromVersion, 'toVersion' => $restoredVersion, 'backupId' => $backupId,
        ]);

        if (!$maintenanceWasOn) {
            $this->maintenance->disable($actingUserId);
            $journal[] = 'Maintenance mode disabled';
        }
        $journal[] = 'Database was NOT restored (records created since the upgrade are intact) — restore it separately only if needed';

        return ['ok' => true, 'restoredVersion' => $restoredVersion, 'journal' => $journal];
    }

    /**
     * What rolling back to $version would break, or null when it breaks nothing. Code from before
     * sealing has no decryption: it hands a sealed two-factor secret to the code check, signs webhooks
     * with sealed text and reads a sealed hosted record as null, and the site reports nothing wrong.
     * A site with no key sealed nothing. A key that can't be used still left behind what the right
     * one sealed. A version that says nothing is asked about, as a staged package is
     * (normalizeVersion): one question costs less than a site whose authenticators have stopped.
     */
    private function rollbackWarning(string $version): ?string
    {
        $warnings = array_filter([$this->sealedDataWarning($version), $this->gatedAppsWarning($version)]);
        return $warnings === [] ? null : implode(' ', $warnings);
    }

    private function sealedDataWarning(string $version): ?string
    {
        $encryption = DataEncryption::fromEnvironment();
        if (($encryption->usable() && !$encryption->enabled())
            || version_compare($this->normalizeVersion($version), self::READS_SEALED_DATA_SINCE, '>=')) {
            return null;
        }
        $snapshot = $this->normalizeVersion($version) === '0.0.0' ? 'doesn\'t record which release it is' : 'is v' . ltrim($version, 'vV');
        return "This snapshot {$snapshot}, and FormLogic before v" . self::READS_SEALED_DATA_SINCE . ' can\'t read what'
            . ' DATA_ENCRYPTION_KEY encrypted. Until the site is back on a newer release: authenticator codes fail (recovery codes still'
            . ' sign in), webhook receivers reject every delivery, hosted apps read their records as empty, and one that saves a record'
            . ' replaces what was there, and encrypted items in the recycle bin can\'t be restored.';
    }

    /**
     * Code from before v0.1.23 has no access gate: an app whose settings require a pass (the Age
     * gate's) lets every member in, and the site says nothing. Its settings keep the requirement,
     * so the gate is back with a newer release. Asked only where an app requires one.
     */
    private function gatedAppsWarning(string $version): ?string
    {
        if (version_compare($this->normalizeVersion($version), self::GATES_APPS_SINCE, '>=')) {
            return null;
        }
        $gated = $this->gatedApps();
        if ($gated === 0) {
            return null;
        }
        return ($gated === 1 ? 'One app requires' : "{$gated} apps require") . ' a pass, such as the Age gate\'s, and FormLogic before v'
            . self::GATES_APPS_SINCE . ' has no gate: until the site is back on a newer release, every member reaches '
            . ($gated === 1 ? 'it' : 'them') . ' without one, and the plugins\' own account is listed in Admin like any other.';
    }

    /** How many apps require a pass (settings.requires, read as AccessGateService reads it). */
    private function gatedApps(): int
    {
        if ($this->gatedApps !== null) {
            return $this->gatedApps;
        }
        $count = 0;
        try {
            $rows = $this->pdo->query("SELECT settings FROM apps WHERE settings LIKE '%\"requires\"%'");
            foreach ($rows === false ? [] : $rows->fetchAll(PDO::FETCH_COLUMN) as $json) {
                $settings = json_decode((string) $json, true);
                if (is_array($settings) && AccessGateService::normalizeRequirements($settings['requires'] ?? null) !== []) {
                    $count++;
                }
            }
        } catch (\PDOException) {
            // A database that can't be read is not what a rollback is asked about.
            $count = 0;
        }
        return $this->gatedApps = $count;
    }

    /**
     * Restore the MySQL export from a backup. DESTRUCTIVE for anything written
     * since that backup — requires the literal confirm phrase. Per-form SQLite
     * databases are untouched (they were never part of the problem).
     */
    public function restoreDatabase(string $backupId, string $confirm, string $actingUserId): array
    {
        if ($confirm !== 'RESTORE-DATABASE') {
            throw new \RuntimeException("Confirmation phrase mismatch — send confirm: 'RESTORE-DATABASE'");
        }
        return $this->withUpgradeLock(function () use ($backupId, $actingUserId): array {
            @set_time_limit(600);
            $dump = $this->backupDirFor($backupId) . '/database.sql.gz';
            if (!is_file($dump)) {
                throw new \RuntimeException('This backup has no database export');
            }

            $maintenanceWasOn = $this->maintenance->enabled();
            if (!$maintenanceWasOn) {
                $this->maintenance->enable('We are restoring data — back shortly.', $actingUserId);
            }

            $gz = gzopen($dump, 'rb');
            if ($gz === false) {
                throw new \RuntimeException('Cannot open the database export');
            }
            $statements = 0;
            try {
                $this->pdo->exec('SET FOREIGN_KEY_CHECKS=0');
                $buffer = '';
                while (!gzeof($gz)) {
                    $buffer .= gzread($gz, 1 << 20);
                    // Our own dump format: exactly one statement per line, ";"-terminated
                    // (newlines inside values are \n-escaped at dump time).
                    while (($nl = strpos($buffer, "\n")) !== false) {
                        $line = substr($buffer, 0, $nl);
                        $buffer = substr($buffer, $nl + 1);
                        $line = rtrim($line, "\r");
                        if ($line === '' || str_starts_with($line, '--')) {
                            continue;
                        }
                        $this->pdo->exec($line);
                        $statements++;
                    }
                }
                if (trim($buffer) !== '' && !str_starts_with(trim($buffer), '--')) {
                    $this->pdo->exec(trim($buffer));
                    $statements++;
                }
            } finally {
                try {
                    $this->pdo->exec('SET FOREIGN_KEY_CHECKS=1');
                } catch (\Throwable) {
                }
                gzclose($gz);
            }

            $this->appendHistory([
                'action' => 'restore-database', 'at' => gmdate('c'), 'by' => $actingUserId, 'backupId' => $backupId,
            ]);
            if (!$maintenanceWasOn) {
                $this->maintenance->disable($actingUserId);
            }
            return ['ok' => true, 'statements' => $statements];
        });
    }

    /** On-demand database export (same dumper the automatic pre-upgrade backup uses). */
    public function exportDatabaseBackup(string $actingUserId): array
    {
        return $this->withUpgradeLock(function () use ($actingUserId): array {
            @set_time_limit(600);
            $backupId = gmdate('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 6) . '-manual';
            $backupDir = $this->backupsDir() . '/' . $backupId;
            @mkdir($backupDir, 0750, true);
            $this->dumpDatabase("{$backupDir}/database.sql.gz");
            file_put_contents("{$backupDir}/backup-info.json", json_encode([
                'id' => $backupId, 'at' => gmdate('c'), 'version' => $this->currentVersion(), 'by' => $actingUserId, 'manual' => true,
            ], JSON_PRETTY_PRINT));
            $this->appendHistory(['action' => 'db-export', 'at' => gmdate('c'), 'by' => $actingUserId, 'backupId' => $backupId]);
            return ['ok' => true, 'backupId' => $backupId];
        });
    }

    public function listBackups(): array
    {
        $dir = $this->backupsDir();
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        foreach (scandir($dir, SCANDIR_SORT_DESCENDING) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || !is_dir("{$dir}/{$entry}")) {
                continue;
            }
            $info = json_decode((string) @file_get_contents("{$dir}/{$entry}/backup-info.json"), true);
            // Only REAL backups belong in this list: anything without an info
            // file, a code snapshot, or a DB export is a stray directory (e.g.
            // a temp/staging folder) — listing it as restorable is misleading.
            if (!is_array($info) && !is_dir("{$dir}/{$entry}/api") && !is_file("{$dir}/{$entry}/database.sql.gz")) {
                continue;
            }
            $out[] = [
                'id' => $entry,
                'at' => is_array($info) ? ($info['at'] ?? null) : null,
                'version' => is_array($info) ? ($info['version'] ?? null) : null,
                'manual' => is_array($info) ? (bool) ($info['manual'] ?? false) : false,
                'hasCode' => is_dir("{$dir}/{$entry}/api"),
                'hasDatabase' => is_file("{$dir}/{$entry}/database.sql.gz"),
                'sizeBytes' => $this->dirSize("{$dir}/{$entry}"),
                // An unreadable info file is an unknown release, as rollback itself reads it.
                'rollbackWarning' => is_dir("{$dir}/{$entry}/api") ? $this->rollbackWarning(is_array($info) ? (string) ($info['version'] ?? 'unknown') : 'unknown') : null,
            ];
        }
        return array_slice($out, 0, 20);
    }

    // ── internals ────────────────────────────────────────────────────────────

    public function uploadsDir(): string
    {
        return $this->apiRoot . '/storage/upgrades';
    }

    /** Original official ZIP stays outside the extracted tree and never enters the web root. */
    private function officialArchivePath(): string
    {
        return $this->uploadsDir() . '/official-release.zip';
    }

    /** Immutable per-digest package directories (review FL-008). */
    private function packagesDir(): string
    {
        $dir = $this->uploadsDir() . '/packages';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        return $dir;
    }

    /** Pointer to the currently staged package (id + digest + state). */
    private function pointerFile(): string
    {
        return $this->uploadsDir() . '/staged.json';
    }

    /** The pre-FL-008 mutable staging dir — only ever cleaned up now. */
    private function legacyStagingDir(): string
    {
        return $this->uploadsDir() . '/staging';
    }

    private function markPointerState(string $state, ?string $error = null): void
    {
        $info = $this->stagedInfo();
        if ($info === null) {
            return;
        }
        $info['state'] = $state;
        if ($error !== null) {
            $info['error'] = substr($error, 0, 300);
        }
        @file_put_contents($this->pointerFile(), json_encode($info));
    }

    /**
     * Cross-process upgrade mutual exclusion (review FL-008): stage, apply,
     * discard, and rollback all hold one DB advisory lock.
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    private function withUpgradeLock(callable $fn)
    {
        try {
            $db = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
            $lockName = 'formlogic.upgrade.' . $db;
            $stmt = $this->pdo->prepare('SELECT GET_LOCK(?, 0)');
            $stmt->execute([$lockName]);
            $got = (int) $stmt->fetchColumn() === 1;
        } catch (\Throwable) {
            throw new UpgradeInProgressException();
        }
        if (!$got) {
            throw new UpgradeInProgressException();
        }
        try {
            return $fn();
        } finally {
            try {
                $release = $this->pdo->prepare('SELECT RELEASE_LOCK(?)');
                $release->execute([$lockName]);
                $release->fetchColumn();
            } catch (\Throwable) {
            }
        }
    }

    /**
     * Every regular file under $dir as a forward-slash relative path
     * (symlinks skipped — they are never package content).
     *
     * @return list<string>
     */
    private function walkRelativeFiles(string $dir): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY,
        );
        $prefix = rtrim($dir, '/\\');
        foreach ($it as $item) {
            /** @var \SplFileInfo $item */
            if (!$item->isFile() || $item->isLink()) {
                continue;
            }
            $rel = substr($item->getPathname(), strlen($prefix) + 1);
            $out[] = str_replace('\\', '/', $rel);
        }
        return $out;
    }

    /**
     * Read the previous inventory before replacing it. A site converted by hand may still
     * have the old release inventory under public/. Do not mistake a host's PWA manifest
     * for that inventory, or consult it in preference to the private copy.
     *
     * @return array{api:list<string>,web:list<string>,hashes:array<string,string>,legacy:list<string>}
     */
    private function shippedFiles(array $layout): array
    {
        $legacy = $layout['split'] && !is_file($layout['apiRoot'] . '/manifest.json');
        $root = $layout['split'] && !$legacy ? $layout['apiRoot'] : $layout['webRoot'];
        $path = "{$root}/manifest.json";
        $manifest = is_link($path) ? null : json_decode((string) @file_get_contents($path), true);
        $shipped = ['api' => [], 'web' => [], 'hashes' => [], 'legacy' => []];
        if (!is_array($manifest['files'] ?? null)) {
            return $shipped;
        }
        if ($legacy) {
            if (!isset($manifest['files']['index.html'], $manifest['files']['api/public/index.php'], $manifest['version'])) {
                return $shipped;
            }
            $shipped['legacy'][] = 'manifest.json';
            $sigPath = "{$root}/manifest.sig.json";
            $sig = is_link($sigPath) ? null : json_decode((string) @file_get_contents($sigPath), true);
            if (($sig['algorithm'] ?? null) === 'ed25519' && ($sig['signedFile'] ?? null) === 'manifest.json') {
                $shipped['legacy'][] = 'manifest.sig.json';
            }
            foreach (['engine-identity.json', 'VERSION', 'install.php', 'INSTALL.txt', 'UPGRADE.txt'] as $name) {
                if ($this->matchesReleaseFile($root, $name, $manifest['files'])) {
                    $shipped['legacy'][] = $name;
                }
            }
        }
        foreach ($manifest['files'] as $rel => $hash) {
            $rel = str_replace('\\', '/', (string) $rel);
            if (!is_string($hash) || preg_match('~(?:^|/)[.]{0,2}(?:/|$)|[:\x00]~', $rel)) {
                continue;
            }
            if (str_starts_with($rel, 'api/')) {
                $shipped['api'][] = substr($rel, 4);
            } else {
                $shipped['web'][] = $rel;
                $shipped['hashes'][$rel] = $hash;
            }
        }
        return $shipped;
    }

    /**
     * The backend files this site keeps its own version of (docs/UPGRADING.md), checked against a
     * package before anything is changed. Only someone with access to the server can name them:
     * the folder comes from .env, and the revision holds its list to the one that was reviewed.
     *
     * Each entry says which release file it stands in for, and `expects` which others it was
     * written against. A package that changes any of those is refused whole: putting an old
     * copy over new code could break the site, and leaving it out would drop what it does.
     *
     * @return array<string,string> path within api/ => the file to put there
     */
    private function siteFiles(string $package, string $version): array
    {
        $dir = rtrim(trim((string) ($_ENV['UPGRADE_SITE_FILES_DIR'] ?? '')), '/\\');
        if ($dir === '') {
            return [];
        }
        $bytes = (string) @file_get_contents("{$dir}/site-files.json");
        $revision = strtolower(trim((string) ($_ENV['UPGRADE_SITE_FILES_REVISION'] ?? '')));
        if (!hash_equals(hash('sha256', $bytes), $revision)) {
            throw new \RuntimeException("The list of this site's own files cannot be read, or is not the one UPGRADE_SITE_FILES_REVISION names. Nothing was changed.");
        }
        $list = json_decode($bytes, true);
        if (!is_array($list) || !is_array($list['files'] ?? null) || $list['files'] === [] || !is_array($list['expects'] ?? [])) {
            throw new \RuntimeException("The list of this site's own files is malformed. Nothing was changed.");
        }

        $files = [];
        $changed = [];
        $inPackage = static fn (string $rel): ?string => is_file("{$package}/{$rel}") ? (hash_file('sha256', "{$package}/{$rel}") ?: '') : null;
        foreach ($list['files'] as $rel => $file) {
            // Code and its data only: never settings, storage, the front controller or vendor code.
            if (!preg_match('~^api/(?:src|resources)(?:/[A-Za-z0-9_-][A-Za-z0-9._-]*)+$~D', (string) $rel)
                || !is_array($file) || !is_string($file['sha256'] ?? null) || !array_key_exists('replaces', $file)) {
                throw new \RuntimeException("This site cannot keep its own version of {$rel}. Nothing was changed.");
            }
            $path = "{$dir}/{$rel}";
            if ($this->hasLink($dir, $rel) || !is_file($path) || hash_file('sha256', $path) !== $file['sha256']) {
                throw new \RuntimeException("This site's own version of {$rel} is missing or has changed. Nothing was changed.");
            }
            if ($inPackage($rel) !== $file['replaces']) {
                $changed[] = $rel;
            }
            $files[substr($rel, 4)] = $path;
        }
        foreach ($list['expects'] ?? [] as $rel => $sha) {
            if ($inPackage((string) $rel) !== $sha) {
                $changed[] = (string) $rel;
            }
        }
        if ($changed !== []) {
            $more = count($changed) - 3;
            throw new \RuntimeException("FormLogic {$version} changes files this site keeps its own version of, or relies on: "
                . implode(', ', array_slice($changed, 0, 3)) . ($more > 0 ? " and {$more} more" : '')
                . ". The site's own files need updating for that version first. Nothing was changed.");
        }
        return $files;
    }

    private function matchesReleaseFile(string $root, string $name, array $hashes): bool
    {
        return is_string($hashes[$name] ?? null) && !$this->hasLink($root, $name)
            && is_file("{$root}/{$name}") && hash_file('sha256', "{$root}/{$name}") === $hashes[$name];
    }

    /**
     * Apply and rollback use the same public boundary. A snapshot from a flat install
     * can contain private files even when the current site uses a separate public/.
     * Only replace routing rules installed by a previous release, never local edits.
     *
     * @return array{int,int} files copied and removed
     */
    private function installWebFiles(string $src, array $layout, array $shipped, ?string $snapshotApi = null): array
    {
        $web = $layout['webRoot'];
        $exclude = array_merge(self::PROTECTED_WEB_PATHS, ['.staged-info.json']);
        $include = null;
        if ($layout['split']) {
            $include = fn (string $rel): bool => DeploymentLayout::isPublicFile($rel)
                || (in_array($rel, DeploymentLayout::ROUTING_FILES, true) && (
                    !file_exists("{$web}/{$rel}") || $this->matchesReleaseFile($web, $rel, $shipped['hashes'])
                ));
        }
        $copied = $this->copyTree($src, $web, $exclude, self::WEB_DIR_MODE, $include);
        $removed = $this->deleteStale($web, $src, $exclude, $shipped['web'], $include);
        if ($layout['split']) {
            // A split snapshot restores private metadata in the backend copy. For an older
            // snapshot migrate only recognized release files. A rollback to a site without
            // a manifest must not keep the inventory of the version we just rolled back.
            $legacy = $snapshotApi === null ? [] : $this->shippedFiles([
                'split' => true, 'apiRoot' => $snapshotApi, 'webRoot' => $src,
            ])['legacy'];
            foreach (self::PRIVATE_METADATA as $name) {
                if ($snapshotApi !== null && is_file("{$snapshotApi}/{$name}")) {
                    continue;
                }
                $dest = $this->apiRoot . '/' . $name;
                if ($snapshotApi === null ? is_file("{$src}/{$name}") : in_array($name, $legacy, true)) {
                    $this->copyEntry("{$src}/{$name}", $dest, 0750);
                } elseif (!is_link($dest) && is_file($dest) && !@unlink($dest)) {
                    throw new \RuntimeException("Cannot remove obsolete metadata {$dest}");
                }
            }
            foreach ($shipped['legacy'] as $name) {
                if (!is_link("{$web}/{$name}") && !@unlink("{$web}/{$name}")) {
                    throw new \RuntimeException("Cannot remove old release metadata from public/{$name}");
                }
            }
        }
        return [$copied, $removed];
    }

    /** Checking the leaf alone still permits deletion through a linked directory. */
    private function hasLink(string $root, string $relative): bool
    {
        foreach (explode('/', $relative) as $part) {
            $root .= '/' . $part;
            if (DeploymentLayout::isLinkedPath($root)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Remove the files in $shipped that have no counterpart in $src (review FL-007), and the
     * folders that leaves empty. A host keeps its own files beside ours: a .user.ini with the
     * upload limits, a robots.txt, the .env.backup-* an upgrade made. Exclusions apply to top-level
     * names as copyTree applies them, so protected data/config paths are never deleted. Returns the
     * number of files removed.
     *
     * @param list<string> $shipped paths relative to $dst
     */
    private function deleteStale(string $dst, string $src, array $excludeTopLevel, array $shipped, ?callable $include = null): int
    {
        $exclude = array_map('strtolower', $excludeTopLevel);
        $removed = 0;
        foreach ($shipped as $rel) {
            if (in_array(strtolower(explode('/', $rel, 2)[0]), $exclude, true) || is_file("{$src}/{$rel}")
                || ($include !== null && !$include($rel))) {
                continue;
            }
            $path = "{$dst}/{$rel}";
            if ($this->hasLink($dst, $rel) || !is_file($path) || !@unlink($path)) {
                continue;
            }
            $removed++;
            for ($dir = dirname($rel); $dir !== '.' && !is_dir("{$src}/{$dir}"); $dir = dirname($dir)) {
                if (!@rmdir("{$dst}/{$dir}")) {
                    break; // not empty
                }
            }
        }
        return $removed;
    }

    /** Before the site closes: the snapshot has to fit, and a database export besides. */
    private function assertRoomFor(string $staging): void
    {
        $free = $this->freeDiskBytes();
        if ($free === null) {
            return;
        }
        $needed = $this->treeBytes($staging) + self::SPARE_DISK_BYTES;
        if ($free < $needed) {
            throw new \RuntimeException(sprintf(
                'Not enough free disk space to upgrade: about %d MB is needed and %d MB is free. Nothing was changed.',
                ceil($needed / 1048576),
                floor($free / 1048576)
            ));
        }
    }

    protected function freeDiskBytes(): ?float
    {
        // A host can disable this, and calling it then is an Error.
        $free = function_exists('disk_free_space') ? @disk_free_space($this->apiRoot) : false;
        return $free === false ? null : $free;
    }

    private function treeBytes(string $dir): int
    {
        $bytes = 0;
        foreach ($this->walkRelativeFiles($dir) as $rel) {
            $bytes += (int) @filesize("{$dir}/{$rel}");
        }
        return $bytes;
    }

    /** Code snapshots add up on the disk the databases live on. The newest few are the ones to go back to. */
    private function pruneSnapshots(): void
    {
        $dir = $this->backupsDir();
        $kept = 0;
        foreach (scandir($dir, SCANDIR_SORT_DESCENDING) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || !is_dir("{$dir}/{$entry}/api")) {
                continue; // database-only exports and the scheduled backups are not ours to prune
            }
            if (++$kept > self::SNAPSHOTS_KEPT) {
                $this->rrmdir("{$dir}/{$entry}");
            }
        }
    }

    private function backupsDir(): string
    {
        return $this->apiRoot . '/storage/backups';
    }

    private function backupDirFor(string $backupId): string
    {
        // Ids are self-generated; still, never let a crafted id escape the backups dir.
        if (!preg_match('/^[a-zA-Z0-9\-]{1,64}$/', $backupId)) {
            throw new \RuntimeException('Invalid backup id');
        }
        $dir = $this->backupsDir() . '/' . $backupId;
        if (!is_dir($dir)) {
            throw new \RuntimeException('Backup not found');
        }
        return $dir;
    }

    /**
     * Recursive copy with top-level exclusions applied to BOTH sides: an entry
     * whose top-level name is protected is neither read from the source nor
     * written over at the destination. A per-file predicate receives the
     * forward-slash path within the tree. Returns the number of files copied.
     */
    private function copyTree(string $src, string $dst, array $excludeTopLevel, int $dirMode = 0750, ?callable $include = null): int
    {
        if (!is_dir($src)) {
            throw new \RuntimeException("Source directory missing: {$src}");
        }
        $exclude = array_map('strtolower', $excludeTopLevel);
        $count = 0;
        $entries = scandir($src) ?: [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (in_array(strtolower(rtrim($entry, '/\\')), $exclude, true)) {
                continue;
            }
            $count += $this->copyEntry("{$src}/{$entry}", "{$dst}/{$entry}", $dirMode, $include, $entry);
        }
        return $count;
    }

    private function copyEntry(string $src, string $dst, int $dirMode, ?callable $include = null, string $relative = ''): int
    {
        if (DeploymentLayout::isLinkedPath($src) || ($include !== null && !is_dir($src) && !$include($relative))) {
            return 0; // never follow links out of the tree
        }
        if (DeploymentLayout::isLinkedPath($dst)) {
            throw new \RuntimeException("Refusing to overwrite a symbolic link: {$dst}");
        }
        if (is_dir($src)) {
            // Filtered trees create directories only for files actually published.
            if ($include === null && !is_dir($dst)) {
                if (!@mkdir($dst, $dirMode, true)) {
                    throw new \RuntimeException("Cannot create directory {$dst}");
                }
                @chmod($dst, $dirMode); // past the umask
            }
            $count = 0;
            foreach (scandir($src) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $count += $this->copyEntry("{$src}/{$entry}", "{$dst}/{$entry}", $dirMode, $include, "{$relative}/{$entry}");
            }
            return $count;
        }
        $dir = dirname($dst);
        if (!is_dir($dir)) {
            if (!@mkdir($dir, $dirMode, true)) {
                throw new \RuntimeException("Cannot create directory {$dir}");
            }
            @chmod($dir, $dirMode);
        }
        if (!@copy($src, $dst)) {
            throw new \RuntimeException("Cannot copy {$src} → {$dst}");
        }
        // ZipArchive::extractTo does not restore unix modes and copy() does not
        // carry them, so an upgrade would silently strip the execute bit from the
        // sandbox launcher: every form evaluation then fails at exec while the
        // health check, which only looks for the file, stays green. Restore it by
        // path — the staged copy has no bit to inherit.
        if (PHP_OS_FAMILY !== 'Windows' && self::isSandboxLauncher($dst)) {
            @chmod($dst, 0755);
        }
        return 1;
    }

    /**
     * Whether an upgrade copies a sandbox launcher or native app runner,
     * both of which must be executable. The
     * SOURCE.json provenance beside it is data and stays as copied.
     */
    public static function isSandboxLauncher(string $path): bool
    {
        return (bool) preg_match(
            '#/(?:bin/runtime/formlogic-runtime-[^/]+|resources/softn-native/bin/softn-runner-linux-x86_64)$#D',
            str_replace('\\', '/', $path)
        );
    }

    /**
     * Pure-PHP MySQL export (no mysqldump dependency): DROP+CREATE per table +
     * chunked INSERTs, one statement per line ("\n"/"\r" inside values are
     * \-escaped so restoreDatabase can split on newlines safely), gzip-written.
     * PUBLIC: shared with ScheduledBackupService (the nightly site dump), which
     * must not create a Backups-panel entry the way exportDatabaseBackup does.
     *
     * Review FL-004: every table is read inside ONE repeatable-read consistent
     * snapshot (a restore can never mix instants), every gzip write is
     * length-checked, the dump is written to a temporary sibling, gzip-verified
     * end-to-end, and only then renamed into place — a short write or disk-full
     * publishes nothing. Non-InnoDB tables (outside the snapshot guarantee) are
     * flagged in the dump header.
     *
     * @param callable(string):void|null $afterTable test hook fired after each
     *   table finishes (used by the concurrent-writer barrier test).
     */
    public function dumpDatabase(string $outGzPath, ?callable $afterTable = null): void
    {
        if ($this->pdo->inTransaction()) {
            // START TRANSACTION would implicitly commit the caller's work and
            // our ROLLBACK would then eat theirs — refuse instead.
            throw new \RuntimeException('dumpDatabase must not run inside an open transaction');
        }
        $tmpPath = $outGzPath . '.tmp-' . bin2hex(random_bytes(4));
        $gz = gzopen($tmpPath, 'wb6');
        if ($gz === false) {
            throw new \RuntimeException('Cannot create the database export file');
        }
        try {
            $write = static function (string $line) use ($gz): void {
                if (gzwrite($gz, $line) !== strlen($line)) {
                    throw new \RuntimeException('Short write while exporting the database');
                }
            };

            $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
            try {
                $write("-- FormLogic database export " . gmdate('c') . "\n");
                $write("SET NAMES utf8mb4;\n");
                // The times below are UTC, as this connection reads them (MySQLConnection pins it).
                // Loaded by hand in a server's own zone, every TIMESTAMP would move, and one in an
                // hour that zone skips at the clock change would stop the load part way.
                $write("SET time_zone = '+00:00';\n");
                $write("SET FOREIGN_KEY_CHECKS=0;\n");
                $engines = $this->pdo
                    ->query('SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')
                    ->fetchAll(PDO::FETCH_KEY_PAIR);
                $tables = $this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
                foreach ($tables as $table) {
                    $engine = $engines[(string) $table] ?? null;
                    if ($engine !== null && strtolower((string) $engine) !== 'innodb') {
                        $write("-- WARNING: table `{$table}` uses ENGINE={$engine}; its rows are read outside the consistent snapshot\n");
                    }
                    $quoted = '`' . str_replace('`', '``', (string) $table) . '`';
                    $create = $this->pdo->query("SHOW CREATE TABLE {$quoted}")->fetch(PDO::FETCH_ASSOC);
                    $createSql = $create['Create Table'] ?? ($create['Create View'] ?? null);
                    if ($createSql === null) {
                        continue;
                    }
                    $write("DROP TABLE IF EXISTS {$quoted};\n");
                    // One line per statement: collapse the pretty-printed CREATE.
                    $write(preg_replace('/\r?\n/', ' ', $createSql) . ";\n");

                    $stmt = $this->pdo->query("SELECT * FROM {$quoted}");
                    $batch = [];
                    $batchBytes = 0;
                    while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                        $values = [];
                        foreach ($row as $value) {
                            if ($value === null) {
                                $values[] = 'NULL';
                            } else {
                                // Escape real newlines so every statement stays on one line.
                                $values[] = str_replace(["\r", "\n"], ['\\r', '\\n'], $this->pdo->quote((string) $value));
                            }
                        }
                        $batch[] = '(' . implode(',', $values) . ')';
                        $batchBytes += strlen($batch[array_key_last($batch)]);
                        // Replaying has to fit a statement in max_allowed_packet, and a table
                        // of whole form versions reaches that long before 200 rows.
                        if (count($batch) >= 200 || $batchBytes >= self::DUMP_STATEMENT_BYTES) {
                            $write("INSERT INTO {$quoted} VALUES " . implode(',', $batch) . ";\n");
                            $batch = [];
                            $batchBytes = 0;
                        }
                    }
                    if ($batch !== []) {
                        $write("INSERT INTO {$quoted} VALUES " . implode(',', $batch) . ";\n");
                    }
                    if ($afterTable !== null) {
                        $afterTable((string) $table);
                    }
                }
                // A restored database may have older, missing or cloned guest files.
                // Preserve the exact snapshot above, then suspend capabilities on import.
                if (in_array('workspace_links', $tables, true)) {
                    $write("-- Require new consent before using restored workspace connections\n");
                    $write("UPDATE workspace_links SET status='paused', revision=revision+1 WHERE status IN ('read','commands');\n");
                    if (in_array('workspace_events', $tables, true)) {
                        $write("UPDATE workspace_events SET status='held', failure_code='restore_review' WHERE status IN ('queued','review','failed','pending','accepted');\n");
                    }
                }
                $write("SET FOREIGN_KEY_CHECKS=1;\n");
            } finally {
                // Read-only snapshot: rolling back simply releases it.
                try {
                    $this->pdo->exec('ROLLBACK');
                } catch (\Throwable) {
                }
            }

            if (!gzclose($gz)) {
                $gz = null;
                throw new \RuntimeException('Could not finalize the database export');
            }
            $gz = null;

            // Verify the gzip stream end-to-end before publishing.
            $check = gzopen($tmpPath, 'rb');
            if ($check === false) {
                throw new \RuntimeException('Database export failed gzip verification');
            }
            while (!gzeof($check)) {
                if (gzread($check, 1 << 20) === false) {
                    gzclose($check);
                    throw new \RuntimeException('Database export failed gzip verification');
                }
            }
            gzclose($check);

            if (!rename($tmpPath, $outGzPath)) {
                // Windows refuses rename-onto-existing; replace explicitly.
                @unlink($outGzPath);
                if (!rename($tmpPath, $outGzPath)) {
                    throw new \RuntimeException('Could not publish the database export');
                }
            }
        } catch (\Throwable $e) {
            if ($gz !== null) {
                @gzclose($gz);
            }
            @unlink($tmpPath);
            throw $e;
        }
    }

    /**
     * The next request must not run the old bytecode of a file that was just replaced. Refused or
     * disabled, nothing is lost: opcache catches up by itself, except with
     * opcache.validate_timestamps off, which is why UPGRADING.md says to restart PHP there.
     */
    private function dropCachedCode(): void
    {
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }

    private function stampSchemaMeta(string $version): void
    {
        try {
            $this->pdo->exec("CREATE TABLE IF NOT EXISTS schema_meta (
                meta_key VARCHAR(64) NOT NULL PRIMARY KEY,
                meta_value TEXT NULL,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $stmt = $this->pdo->prepare("
                INSERT INTO schema_meta (meta_key, meta_value) VALUES
                    ('app_version', :v), ('last_upgrade_at', :at), ('upgrade_source', 'admin-panel')
                ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)
            ");
            $stmt->execute(['v' => $version, 'at' => gmdate('c')]);
        } catch (\Throwable) {
            // stamping is informational — never fail an upgrade over it
        }
    }

    private function history(): array
    {
        $file = $this->uploadsDir() . '/history.json';
        $data = json_decode((string) @file_get_contents($file), true);
        return is_array($data) ? array_slice(array_reverse($data), 0, 20) : [];
    }

    private function appendHistory(array $entry): void
    {
        $file = $this->uploadsDir() . '/history.json';
        @mkdir(dirname($file), 0750, true);
        $data = json_decode((string) @file_get_contents($file), true);
        $data = is_array($data) ? $data : [];
        $data[] = $entry;
        @file_put_contents($file, json_encode(array_slice($data, -100), JSON_PRETTY_PRINT));
    }

    /** "v1.2.3" and sha-date dev versions both become comparable strings. */
    private function normalizeVersion(string $v): string
    {
        $v = ltrim(trim($v), 'vV');
        return preg_match('/^\d+\.\d+/', $v) ? $v : '0.0.0';
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir) || DeploymentLayout::isLinkedPath($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = "{$dir}/{$entry}";
            if (is_dir($path) && !DeploymentLayout::isLinkedPath($path)) {
                $this->rrmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function dirSize(string $dir): int
    {
        $size = 0;
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = "{$dir}/{$entry}";
            if (!DeploymentLayout::isLinkedPath($path)) {
                $size += is_dir($path) ? $this->dirSize($path) : (int) @filesize($path);
            }
        }
        return $size;
    }
}
