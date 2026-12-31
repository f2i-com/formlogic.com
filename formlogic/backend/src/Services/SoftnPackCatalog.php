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
    public function loadMeta(?array $reservedSlugs = null): array
    {
        $revision = Environment::nonEmpty('PUBLISHED_SOFTN_PACKS_REVISION');
        $key = $revision . "\0" . $this->dir . "\0" . $this->localDir . "\0" . $this->publishedDir;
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
            $reserved ??= array_fill_keys($reservedSlugs ?? (new FolderPackCatalog())->load()['reserved'], true);
            if ($root === $this->publishedDir && $revision !== null) {
                $snapshot = self::readSnapshot($root, $revision);
                if ($snapshot !== null) {
                    $entries += array_diff_key($snapshot, $reserved);
                    continue;
                }
                // Invalid pin or new schema. Read the current files, never an old index.
            }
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

    private const SNAPSHOT = '/.formlogic-index.json';

    /** Only for a new, unpublished directory. Publish root and digest together. */
    public static function indexRevision(string $root): string
    {
        if (!is_dir($root) || is_link($root) || dirname($root) === $root) throw new InvalidArgumentException('Invalid staging directory');
        $snapshot = ['schema' => 1, 'projects' => []];
        $seen = [];
        foreach (glob($root . '/*/pack', GLOB_ONLYDIR) ?: [] as $folder) {
            if (is_link(dirname($folder))) continue;
            $meta = self::readMeta($folder, true);
            if ($meta === null) continue;
            $project = basename(dirname($folder));
            if (!preg_match('/^[A-Za-z0-9_-]{1,120}$/D', $project) || isset($seen[$meta['slug']])) {
                throw new InvalidArgumentException('Ambiguous project folder or duplicate slug');
            }
            unset($meta['_folder'], $meta['_archivePath'], $meta['_installPath']);
            $seen[$meta['slug']] = true;
            $snapshot['projects'][$project] = $meta;
        }
        $data = json_encode($snapshot, JSON_THROW_ON_ERROR);
        $file = @fopen($root . self::SNAPSHOT, 'xb');
        if (!$file) throw new \RuntimeException('Choose a new writable directory without an existing index');
        try {
            if (fwrite($file, $data) !== strlen($data)) throw new \RuntimeException('Incomplete index');
        } finally {
            fclose($file);
        }
        return hash('sha256', $data);
    }

    /** A pin refers to immutable content under operator control, never to development files. */
    private static function readSnapshot(string $root, string $revision): ?array
    {
        $file = $root . self::SNAPSHOT;
        if (is_link($file) || !is_file($file)) return null;
        $data = @file_get_contents($file);
        if (!is_string($data) || !hash_equals(hash('sha256', $data), $revision)) return null;
        $snapshot = json_decode($data, true);
        if (($snapshot['schema'] ?? null) !== 1 || !is_array($snapshot['projects'] ?? null)) return null;
        $entries = [];
        foreach ($snapshot['projects'] as $project => $meta) {
            $slug = $meta['slug'] ?? null;
            if (!preg_match('/^[A-Za-z0-9_-]{1,120}$/D', (string) $project)
                || !is_string($slug) || !preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/D', $slug)) return null;
            $folder = $root . '/' . $project . '/pack';
            $entries[$slug] = [
                '_published' => true, '_local' => true, '_indexed' => true, '_folder' => $folder,
                '_archivePath' => $folder . '/' . $slug . '.softn', '_installPath' => $folder . '/install.json',
            ] + $meta;
        }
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
            if (($meta['status'] ?? 'published') !== 'published' || ($meta['visibility'] ?? 'public') !== 'public'
                || ($meta['sourceVisibility'] ?? 'open') !== 'open') return null;
            // Legacy projects keep their historic filter membership during migration.
            // From v2, only explicit operator readiness earns that tag. Never infer trust.
            $version = $meta['catalogVersion'] ?? 1;
            $ready = $version === 2 && ($meta['readiness'] ?? null) === 'ready';
            $meta['_readiness'] = $version === 1 ? 'legacy' : ($ready ? 'ready' : 'unverified');
            $tags = array_diff($tags, ['turnkey']);
            if ($version === 1 || $ready) $tags[] = 'turnkey';
            $meta['tags'] = array_values(array_unique($tags));
        }
        unset($meta['_indexed']);
        $meta['slug'] = $slug;
        $meta['_local'] = $local;
        $meta['_published'] = false;
        $meta['_folder'] = $folder;
        $meta['_archivePath'] = $folder . '/' . $archive;
        $meta['_installPath'] = $installFile;
        return $meta;
    }

    // These pilot archives ship generated catalogue labels. Restrict the display
    // correction to the published builds, leaving index and install metadata intact.
    private const PILOT_LABELS = [
        'fl-001-equipment-hire' => ['1.1.1', '9f8f431e76cd0ff5e128de90af161e3309eadc9b709ffef6b28216ddb3a5f3d3'],
        'fl-111-mine-shift-handover' => ['1.0.1', '9ecae95ba4224d6ff3c61dec315093f5d1b3e9424fe3b577273371032034e04c'],
        'fl-112-quarry-weighbridge-dockets' => ['1.0.1', '03eb91968a81be46813c52bc331173b276f3daf18dd2fb094f5c11a7cb763cd9'],
        'fl-113-mining-component-rebuilds' => ['1.0.2', 'c4c42b34b5d10ec3d9968969ace840e25efa41b1ae40870c84fc9a78350fa7a5'],
        'fl-115-ore-stockpile-reconciliation' => ['1.0.1', '2e23bc24ba77b6e6ac8ca76685f0d80a1c903cb529b143e60602792bf7e50d0d'],
        'fl-116-haul-road-maintenance' => ['1.0.1', '8a5d868d56a368dd31532f9fb942df6de0f72c207f69d9e9c18b07f0b7332be9'],
    ];

    /** Browse and sort without probing preview files for hundreds of unseen cards. */
    public static function listing(array $meta): array
    {
        $slug = (string) ($meta['slug'] ?? $meta['id'] ?? '');
        $local = $meta['_local'] ?? false;
        $published = $meta['_published'] ?? false;
        static $profiles = null;
        $profiles ??= json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/catalogue-profiles.json'), true) ?: [];
        $guide = IndustryDirectory::listing($slug);
        if (($meta['demoEnabled'] ?? true) !== true) unset($guide['industry'], $guide['task']);
        // A private project can reuse a public slug. Don't relabel a different development category.
        if ($local && !$published && ($meta['category'] ?? null) !== ($guide['category'] ?? null)) {
            unset($guide['category'], $guide['tags']);
        }
        $tags = is_array($meta['tags'] ?? null) ? array_filter($meta['tags'], 'is_string') : [];
        $name = trim((string) ($meta['shortName'] ?? ''));
        if ($published && (self::PILOT_LABELS[$slug] ?? null) === [$meta['version'] ?? null, $meta['softnArchiveSha256'] ?? null]) {
            $code = substr($slug, 0, 6);
            $prefix = strtoupper($code) . ' · ';
            if (str_starts_with($name, $prefix)) {
                $name = substr($name, strlen($prefix));
                $tags = array_diff($tags, [$code, strtoupper($code), 'softn', 'sqlite', 'shared-database']);
                if ($code === 'fl-001') $meta['featured'] ??= true;
            }
        }
        return [
            'id' => 'softn-pack-' . $slug, 'slug' => $slug, 'name' => $name !== '' ? $name : (string) ($meta['name'] ?? $slug),
            'description' => (string) ($meta['description'] ?? ''),
            'tags' => array_values(array_unique([...$tags, ...($guide['tags'] ?? [])])),
            'category' => $guide['category'] ?? $meta['category'] ?? 'Business apps', 'itemType' => 'softn_app',
            'origin' => $published ? 'published' : ($local ? 'development' : 'bundled'),
            'readiness' => $local ? ($meta['_readiness'] ?? 'unverified') : 'bundled',
            'receptionistMode' => $profiles[$slug] ?? null,
            'trustLevel' => $published ? 'community' : ($local ? 'private' : 'official'),
            'downloadCount' => 0, 'avgRating' => 0, 'ratingCount' => 0,
            'featured' => ($meta['featured'] ?? false) === true,
            'createdAt' => CatalogueDiscovery::publishedAt($meta['publishedAt'] ?? null),
        ] + $guide;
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
    public function getMeta(string $slug, bool $fresh = false): ?array
    {
        $all = $this->loadMeta();
        $meta = $all[$slug] ?? null;
        if ($fresh && $meta !== null) {
            // Queued work must re-read visibility and pricing on every attempt.
            if (is_link(dirname($meta['_folder']))) return null;
            $current = self::readMeta($meta['_folder'], (bool) $meta['_local']);
            if (($current['slug'] ?? null) !== $slug) return null;
            $current['_published'] = $meta['_published'];
            return $current;
        }
        if (!empty($meta['_indexed'])) {
            // Do not use an index as authority for previews, downloads, installs or demos.
            if (is_link(dirname($meta['_folder']))) return null;
            $meta = self::readMeta($meta['_folder'], true);
            if (($meta['slug'] ?? null) !== $slug) return null;
            $meta['_published'] = true;
        }
        return $meta;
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
        $listing = self::listing($meta);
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
            $short = $listing['name'];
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

        return $listing + [
            'icon' => $meta['icon'] ?? 'Layers',
            'official' => !$local,
            'folderSource' => true,
            'bundledSoftnPack' => true,
            'visibility' => 'public',
            'sourceVisibility' => ($meta['sourceVisibility'] ?? 'open') === 'open' ? 'open' : 'private',
            'priceCents' => 0,
            'currency' => $meta['currency'] ?? 'USD',
            'billingModel' => 'free',
            'demoEnabled' => ($meta['demoEnabled'] ?? true) === true,
            'compatibleWith' => null,
            'pluginMeta' => null,
            'companionPackSlug' => !self::softnOnly() && is_string($meta['companionPackSlug'] ?? null) ? $meta['companionPackSlug'] : null,
            'tables' => $tables,
            'status' => 'published',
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
            'name' => self::listing($meta)['name'],
            'item_type' => 'softn_app',
            'source_visibility' => 'open',
            'price_cents' => 0,
            'currency' => $meta['currency'] ?? 'USD',
            'billing_model' => 'free',
            'demo_enabled' => ($meta['demoEnabled'] ?? true) === true ? 1 : 0,
            'demo_app_id' => self::demoAppIdFor($slug, $meta['_archivePath']),
            '_archivePath' => (string) $meta['_archivePath'],
            '_bundledSoftnPack' => true,
        ];
    }

    public static function demoAppIdFor(string $slug, ?string $archivePath = null): string
    {
        try {
            $slug .= MarketplaceDemoPlan::fromPack($slug, $archivePath)->revision();
        } catch (MarketplaceDemoFailure) {
            // Existing frame URLs must stop resolving on a bad config. Provisioning still validates
            // and returns a sanitised configuration error before it can mint any new token.
            $slug .= ':invalid-demo-configuration';
        }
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
    public function buildInstallablePack(string $slug, string $mode = 'bundle', ?string $existingTargetAppId = null, ?string $revision = null): ?array
    {
        $meta = $this->getMeta($slug);
        if ($meta === null) {
            return null;
        }
        $install = json_decode((string) file_get_contents((string) $meta['_installPath']), true, 128, JSON_THROW_ON_ERROR);
        if (!is_array($install)) {
            return null;
        }
        SoftnInstallContract::mode(['mode' => $mode]);
        $project = NativeAppService::extractProjectFromArchive((string) $meta['_archivePath']);
        $contract = SoftnInstallContract::fromProject($meta, $install, $project);
        if ($revision !== null && !hash_equals($contract->revision, $revision)) {
            throw new \RuntimeException('The package changed. Refresh before installing.', 409);
        }
        if (!in_array($mode, $contract->modes, true)) {
            throw new InvalidArgumentException('This project does not support the selected installation mode.');
        }
        if ($mode !== 'link_forms') {
            $project['files'] = CataloguePresentation::decorate($slug, $project['files']);
        }
        $softnPackAppId = (string) ($meta['softnPackAppId'] ?? ($slug . '-app'));
        $formsPackAppId = (string) ($meta['formsPackAppId'] ?? ($slug . '-forms'));

        if ($mode === 'softn_only') {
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
            $install['packMeta']['id'] = $slug . '-app-only-' . substr($contract->revision, 0, 10);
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
            $install['packMeta']['id'] = $slug . '-linked-' . substr(hash('sha256', $targetId . $contract->revision), 0, 12);
            $install['_softnLinkContract'] = $contract;
            return $install;
        }

        // Default `bundle`: both SoftN App + Schema-Matched Forms & Management Charts App
        foreach ($install['apps'] as &$app) {
            if (($app['packAppId'] ?? '') === $softnPackAppId) {
                $app['nativeProject'] = $project;
            }
        }
        unset($app);
        return $install;
    }

    /** The approved first-party path used by both single installs and suites.
     * Target ownership for link_forms is checked by the caller and again by PackService.
     */
    public function openInstall(string $slug, string $mode, ?string $target, array $options): ?array
    {
        $meta = $this->getMeta($slug, true);
        if (!$meta || ($meta['sourceVisibility'] ?? 'open') !== 'open') return null;
        if (isset($options['revision']) && !is_string($options['revision'])) {
            throw new InvalidArgumentException('Invalid project revision.');
        }
        $pack = $this->buildInstallablePack($slug, $mode, $target, $options['revision'] ?? null);
        if ($pack === null) return null;
        if (array_key_exists('copyId', $options)) {
            if ($mode === 'link_forms' || !is_string($options['copyId'])
                || !preg_match('/^[a-f0-9-]{32,36}$/D', $options['copyId'])) {
                throw new InvalidArgumentException('Invalid copy request.');
            }
            $pack['packMeta']['id'] = $slug . '-copy-' . substr(hash('sha256', $options['copyId']), 0, 14);
        }
        $name = is_string($options['name'] ?? null) ? trim($options['name']) : '';
        if ($name !== '' && isset($pack['apps'][0])) $pack['apps'][0]['name'] = mb_substr($name, 0, 120);
        return $pack;
    }

    /**
     * The same pack, its apps given the icon of the listing they were chosen by. With none, the
     * owner's list showed a letter, the same one for the app and its reports.
     * Suites install the pack as it was reviewed, so this is only for a member's own install.
     */
    public function withListingIcon(array $pack, string $slug): array
    {
        $icon = $this->getMeta($slug)['icon'] ?? null;
        if (!is_string($icon)) return $pack;
        foreach (array_keys($pack['apps'] ?? []) as $i) {
            $pack['apps'][$i]['settings']['icon'] ??= $icon;
        }
        return $pack;
    }

    /** Path to the raw `.softn` archive on disk for direct free download. */
    public function archivePath(string $slug): ?string
    {
        $meta = $this->getMeta($slug);
        return $meta !== null && is_string($meta['_archivePath'] ?? null) ? (string) $meta['_archivePath'] : null;
    }
}
