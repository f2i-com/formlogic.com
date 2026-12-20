<?php

declare(strict_types=1);

namespace FormLogic\Services;

use FormLogic\Support\Environment;
use InvalidArgumentException;

/**
 * Loads bundled SoftN packs, site-published projects and loopback development projects.
 *
 * Kept separate from `FolderPackCatalog` so the 29 legacy Form Packs in `resources/packs/`
 * remain 100% intact (including vendor signatures and `FolderPackCatalogTest`), while all 29
 * full-stack SoftN business apps + schema-matched FormLogic Forms appear right beside them
 * in the Marketplace with live interactive sandboxes and 1-click unified install.
 */
final class SoftnPackCatalog
{
    private string $dir;
    private ?string $localDir;
    private ?string $publishedDir;
    /** @var array<string, array<string, mixed>>|null */
    private static ?array $metaCache = null;
    private static ?string $metaCacheDir = null;

    public function __construct(?string $directory = null)
    {
        $this->dir = $directory ?? dirname(__DIR__, 2) . '/resources/softn-packs';
        // An explicit directory is a self-contained catalogue, e.g. a test or a release check.
        $this->localDir = $directory === null ? self::localDirectory() : null;
        $this->publishedDir = $directory === null ? self::publishedDirectory() : null;
    }

    public static function softnOnly(): bool
    {
        return filter_var(Environment::get('SOFTN_CATALOG_ONLY'), FILTER_VALIDATE_BOOLEAN);
    }

    // This separate setting opts a site into publishing the contents of a
    // trusted, administrator-maintained directory, never the development tree.
    private static function publishedDirectory(): ?string
    {
        $path = Environment::nonEmpty('PUBLISHED_SOFTN_PACKS_DIR');
        if ($path === null || !preg_match('~^(?:/|[a-zA-Z]:[/\\\\])~', $path)) return null;
        $root = realpath($path);
        return $root && is_dir($root) && dirname($root) !== $root ? $root : null;
    }

    public static function localDirectory(): ?string
    {
        $dir = Environment::nonEmpty('LOCAL_SOFTN_PACKS_DIR');
        if ($dir === null || Environment::get('APP_ENV') !== 'development') {
            return null;
        }
        $loopback = ['127.0.0.1', '::1', '::ffff:127.0.0.1'];
        $remote = $_SERVER['REMOTE_ADDR'] ?? (PHP_SAPI === 'cli' ? '127.0.0.1' : '');
        if (!in_array($remote, $loopback, true) || isset($_SERVER['HTTP_FORWARDED'])) {
            return null;
        }
        // A development proxy on this machine may also be reachable from the LAN.
        foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_CLIENT_IP', 'HTTP_CF_CONNECTING_IP'] as $header) {
            if (isset($_SERVER[$header]) && !in_array($_SERVER[$header], $loopback, true)) {
                return null;
            }
        }
        $root = realpath($dir);
        return $root && is_dir($root) ? $root : null;
    }

    /**
     * Load lightweight metadata (`pack.json`) for every bundled SoftN pack.
     *
     * @return array<string, array<string, mixed>> keyed by slug
     */
    public function loadMeta(): array
    {
        $key = $this->dir . "\0" . $this->localDir . "\0" . $this->publishedDir;
        if (self::$metaCache !== null && self::$metaCacheDir === $key) {
            return self::$metaCache;
        }
        $entries = [];
        $folders = glob($this->dir . '/*', GLOB_ONLYDIR) ?: [];
        sort($folders, SORT_STRING);
        foreach ($folders as $folder) {
            $meta = self::readMeta($folder, false);
            if ($meta !== null) {
                $entries[basename($folder)] = $meta;
            }
        }
        foreach ([$this->publishedDir, $this->localDir] as $root) {
            if ($root === null) continue;
            $reserved ??= array_fill_keys((new FolderPackCatalog())->load()['reserved'], true);
            foreach (glob($root . '/*/pack', GLOB_ONLYDIR) ?: [] as $folder) {
                if (is_link(dirname($folder))) {
                    continue;
                }
                $meta = self::readMeta($folder, true);
                if ($meta !== null && !isset($reserved[$meta['slug']])) {
                    $meta['_published'] = $root === $this->publishedDir;
                    $entries[$meta['slug']] ??= $meta;
                }
            }
        }
        self::$metaCache = $entries;
        self::$metaCacheDir = $key;
        return $entries;
    }

    private static function readMeta(string $folder, bool $local): ?array
    {
        $metaFile = $folder . '/pack.json';
        $installFile = $folder . '/install.json';
        if (is_link($folder) || !is_file($metaFile) || is_link($metaFile)
            || !is_file($installFile) || is_link($installFile)) {
            return null;
        }
        $meta = json_decode((string) @file_get_contents($metaFile), true);
        $slug = $meta['slug'] ?? $meta['id'] ?? null;
        if (!is_string($slug) || !preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/D', $slug)
            || (!$local && $slug !== basename($folder))) {
            return null;
        }
        $archive = $meta['softnArchive'] ?? ($slug . '.softn');
        if (!is_string($archive) || $archive !== basename($archive) || !str_ends_with($archive, '.softn')
            || !is_file($folder . '/' . $archive) || is_link($folder . '/' . $archive)) {
            return null;
        }
        if ($local) {
            $tags = $meta['tags'] ?? [];
            if (($meta['formatVersion'] ?? null) !== 1 || ($meta['itemType'] ?? '') !== 'softn_app'
                || ($meta['id'] ?? $slug) !== $slug || $archive !== $slug . '.softn'
                || !is_string($meta['name'] ?? null) || !is_string($meta['shortName'] ?? '')
                || !is_string($meta['category'] ?? '') || !is_string($meta['description'] ?? '')
                || !is_array($tags) || array_filter($tags, 'is_string') !== $tags) {
                return null;
            }
            $meta['name'] = $meta['shortName'] ?? $meta['name'];
            $meta['tags'] = array_values(array_unique([...$tags, 'turnkey']));
        }
        $meta['slug'] = $slug;
        $meta['_local'] = $local;
        $meta['_published'] = false;
        $meta['_folder'] = $folder;
        $meta['_archivePath'] = $folder . '/' . $archive;
        $meta['_installPath'] = $installFile;
        return $meta;
    }

    /** Only these fixed, opt-in screenshots from a local project may be served. */
    private static function previewFile(array $meta, string $view): ?string
    {
        if (empty($meta['_local']) || !in_array($view, ['desktop', 'mobile'], true)) return null;
        foreach (['jpg', 'png'] as $extension) {
            $file = $meta['_folder'] . '/preview-' . $view . '.' . $extension;
            if (is_file($file) && !is_link($file) && filesize($file) <= 4194304) return $file;
        }
        return null;
    }

    /** @return array{bytes:string,mime:string}|null */
    public function localPreview(string $slug, string $view): ?array
    {
        if ($this->localDir === null && $this->publishedDir === null) return null;
        $file = self::previewFile($this->getMeta($slug) ?? [], $view);
        if ($file === null) return null;
        $bytes = @file_get_contents($file);
        $mime = $bytes ? (@getimagesizefromstring($bytes)['mime'] ?? null) : null;
        return in_array($mime, ['image/jpeg', 'image/png'], true) ? ['bytes' => $bytes, 'mime' => $mime] : null;
    }

    /** Check whether a companion SoftN pack exists for a legacy Form pack slug (e.g. `property-maintenance`). */
    public function companionSoftnSlugFor(string $legacyPackId): ?string
    {
        $candidate = $legacyPackId . '-softn';
        $all = $this->loadMeta();
        return isset($all[$candidate]) ? $candidate : null;
    }

    /** @return array<string, mixed>|null */
    public function getMeta(string $slug): ?array
    {
        $all = $this->loadMeta();
        return $all[$slug] ?? null;
    }

    /**
     * Format a bundled SoftN pack into the exact Marketplace catalog summary shape returned by
     * `PackCatalogService` and `FolderPackCatalog`.
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    public static function summary(array $meta, bool $includeInstallInfo = false): array
    {
        $slug = (string) ($meta['slug'] ?? $meta['id'] ?? '');
        $tables = is_array($meta['tables'] ?? null) ? array_values(array_map('strval', $meta['tables'])) : [];
        $formTitles = [];
        $appNames = [];
        if ($includeInstallInfo && is_string($meta['_installPath'] ?? null) && is_file($meta['_installPath'])) {
            $inst = json_decode((string) @file_get_contents($meta['_installPath']), true);
            if (is_array($inst)) {
                $formTitles = array_values(array_map('strval', array_column($inst['forms'] ?? [], 'title')));
                $appNames = array_values(array_map('strval', array_column($inst['apps'] ?? [], 'name')));
            }
        }
        if ($formTitles === []) {
            $formTitles = array_map(static fn(string $t): string => ucwords(str_replace('_', ' ', (string) preg_replace('/^(?:ak|au|us|ohs)_/', '', $t))), $tables);
        }
        if ($appNames === []) {
            $short = (string) ($meta['shortName'] ?? $meta['name'] ?? $slug);
            $appNames = [$short, $short . ' Forms & Charts'];
        }
        $shots = is_array($meta['screenshots'] ?? null) ? $meta['screenshots'] : [];
        $local = $meta['_local'] ?? false;
        $published = $meta['_published'] ?? false;
        if ($local) {
            $shots = [];
            foreach (['desktop', 'mobile'] as $view) {
                if (self::previewFile($meta, $view) === null) continue;
                $shots[] = ['label' => ucfirst($view), 'url' => "/api/packs/catalog/$slug/download?format=preview&view=$view"];
            }
        }

        return [
            'id' => 'softn-pack-' . $slug,
            'slug' => $slug,
            'name' => (string) ($meta['name'] ?? $slug),
            'description' => (string) ($meta['description'] ?? ''),
            'icon' => $meta['icon'] ?? 'Layers',
            'tags' => is_array($meta['tags'] ?? null) ? array_values($meta['tags']) : [],
            'category' => $meta['category'] ?? 'Business apps',
            'itemType' => 'softn_app',
            'trustLevel' => $published ? 'community' : ($local ? 'private' : 'official'),
            'official' => !$local,
            'folderSource' => true,
            'bundledSoftnPack' => true,
            'visibility' => 'public',
            'sourceVisibility' => 'open',
            'priceCents' => 0,
            'currency' => $meta['currency'] ?? 'USD',
            'billingModel' => 'free',
            'demoEnabled' => true,
            'compatibleWith' => null,
            'pluginMeta' => null,
            'companionPackSlug' => !self::softnOnly() && is_string($meta['companionPackSlug'] ?? null) ? $meta['companionPackSlug'] : null,
            'tables' => $tables,
            'status' => 'published',
            'downloadCount' => 0,
            'avgRating' => 0,
            'ratingCount' => 0,
            'featured' => ($meta['featured'] ?? false) === true,
            'publisherId' => '',
            'publisherName' => $published ? 'Server catalogue' : ($local ? 'Local workspace' : 'FormLogic Official'),
            'latestVersion' => (string) ($meta['version'] ?? '1.0.0'),
            'formatVersion' => 1,
            'formCount' => (int) ($meta['formCount'] ?? count($tables)),
            'appCount' => (int) ($meta['appCount'] ?? 2),
            'nodeCount' => 0,
            'screenshot' => $shots[0]['url'] ?? null,
            'screenshots' => $shots,
            'versions' => [],
            'createdAt' => '',
            'updatedAt' => '',
            'formTitles' => $formTitles,
            'appNames' => $appNames,
        ];
    }

    /**
     * Build a DB-like catalog record for `MarketplaceSandboxService` so bundled Free SoftN packs
     * reuse the exact same sandbox session/frame/backend pipeline as member-published listings.
     *
     * @return array<string, mixed>|null
     */
    public function asDemoCatalogRecord(string $slug): ?array
    {
        $meta = $this->getMeta($slug);
        if ($meta === null) {
            return null;
        }
        return [
            'id' => 'softn-pack-' . $slug,
            'slug' => $slug,
            'name' => (string) ($meta['shortName'] ?? $meta['name'] ?? $slug),
            'item_type' => 'softn_app',
            'source_visibility' => 'open',
            'price_cents' => 0,
            'currency' => $meta['currency'] ?? 'USD',
            'billing_model' => 'free',
            'demo_enabled' => 1,
            'demo_app_id' => self::demoAppIdFor($slug, $meta['_archivePath']),
            '_archivePath' => (string) $meta['_archivePath'],
            '_bundledSoftnPack' => true,
        ];
    }

    public static function demoAppIdFor(string $slug, ?string $archivePath = null): string
    {
        // A bundled demo is installed once and reused. Rebuilt local archives need a fresh
        // demo without invalidating the bundled demos or modifying any user's installed app.
        foreach ([self::localDirectory(), self::publishedDirectory()] as $root) {
            if ($root !== null && $archivePath !== null && str_starts_with($archivePath, $root . '/')) {
                $slug .= ':' . hash_file('sha256', $archivePath);
                break;
            }
        }
        return 'mkt_sbp_' . substr(hash('sha256', $slug), 0, 20);
    }

    /**
     * Load the complete installable pack JSON for `PackService::importPack()`, with the extracted
     * SoftN `nativeProject` attached to the SoftN app.
     *
     * Modes:
     *  - `bundle`: installs BOTH the SoftN App AND all schema-matched FormLogic Forms + Charts App
     *  - `softn_only`: installs only the SoftN App
     *  - `link_forms`: installs only the schema-matched FormLogic Forms + Charts App bound directly
     *                  to an existing owned SoftN app (`$existingTargetAppId`)
     *
     * @return array<string, mixed>|null
     */
    public function buildInstallablePack(string $slug, string $mode = 'bundle', ?string $existingTargetAppId = null): ?array
    {
        $meta = $this->getMeta($slug);
        if ($meta === null) {
            return null;
        }
        $install = json_decode((string) file_get_contents((string) $meta['_installPath']), true, 128, JSON_THROW_ON_ERROR);
        if (!is_array($install)) {
            return null;
        }
        $softnPackAppId = (string) ($meta['softnPackAppId'] ?? ($slug . '-app'));
        $formsPackAppId = (string) ($meta['formsPackAppId'] ?? ($slug . '-forms'));

        if ($mode === 'softn_only') {
            $project = NativeAppService::extractProjectFromArchive((string) $meta['_archivePath']);
            $softnApp = null;
            foreach ($install['apps'] ?? [] as $app) {
                if (($app['packAppId'] ?? '') === $softnPackAppId) {
                    $softnApp = $app;
                    $softnApp['nativeProject'] = $project;
                    break;
                }
            }
            if ($softnApp === null) {
                throw new InvalidArgumentException('SoftN app definition missing in pack.');
            }
            $install['forms'] = [];
            $install['apps'] = [$softnApp];
            $install['packMeta']['id'] = $slug . '-app-only-' . substr(bin2hex(random_bytes(4)), 0, 6);
            return $install;
        }

        if ($mode === 'link_forms') {
            if ($existingTargetAppId === null || trim($existingTargetAppId) === '') {
                throw new InvalidArgumentException('Choose an existing SoftN app to link these forms to.');
            }
            $targetId = trim($existingTargetAppId);
            foreach ($install['forms'] as &$form) {
                if (isset($form['settings']['nativeTableBinding']['appId'])) {
                    $form['settings']['nativeTableBinding']['appId'] = $targetId;
                }
            }
            unset($form);
            $formsApp = null;
            foreach ($install['apps'] ?? [] as $app) {
                if (($app['packAppId'] ?? '') === $formsPackAppId) {
                    $formsApp = $app;
                    $formsApp['settings']['sharedDatabaseAppId'] = $targetId;
                    $formsApp['settings']['linkedSoftnAppId'] = $targetId;
                    break;
                }
            }
            $install['apps'] = $formsApp !== null ? [$formsApp] : [];
            $install['packMeta']['id'] = $slug . '-linked-' . substr(bin2hex(random_bytes(4)), 0, 6);
            return $install;
        }

        // Default `bundle`: both SoftN App + Schema-Matched Forms & Management Charts App
        $project = NativeAppService::extractProjectFromArchive((string) $meta['_archivePath']);
        foreach ($install['apps'] as &$app) {
            if (($app['packAppId'] ?? '') === $softnPackAppId) {
                $app['nativeProject'] = $project;
            }
        }
        unset($app);
        return $install;
    }

    /** Path to the raw `.softn` archive on disk for direct free download. */
    public function archivePath(string $slug): ?string
    {
        $meta = $this->getMeta($slug);
        return $meta !== null && is_string($meta['_archivePath'] ?? null) ? (string) $meta['_archivePath'] : null;
    }
}
