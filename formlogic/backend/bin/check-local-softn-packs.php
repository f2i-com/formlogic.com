<?php

declare(strict_types=1);

use FormLogic\Services\NativeAppService;
use FormLogic\Services\PackService;
use FormLogic\Services\SoftnPackCatalog;

// Read-only. Runs without MySQL, never imports a pack or starts an app backend.
if (isset($_SERVER['REQUEST_METHOD'])) {
    http_response_code(404);
    exit;
}
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable(dirname(__DIR__))->safeLoad();

$root = SoftnPackCatalog::localDirectory();
if ($root === null) {
    fwrite(STDERR, "Set APP_ENV=development and LOCAL_SOFTN_PACKS_DIR to a trusted local apps directory.\n");
    exit(1);
}

$catalog = new SoftnPackCatalog();
$byFolder = array_column($catalog->loadMeta(), null, '_folder');
$valid = $errors = $forms = $previews = 0;
foreach (glob($root . '/*/pack', GLOB_ONLYDIR) ?: [] as $folder) {
    try {
        $meta = $byFolder[$folder] ?? null;
        if ($meta === null) {
            throw new RuntimeException('Skipped by catalogue. Check metadata, files and slug collisions.');
        }
        $slug = $meta['slug'];
        foreach (SoftnPackCatalog::summary($meta)['screenshots'] as $shot) {
            $view = strtolower($shot['label']);
            if ($catalog->localPreview($slug, $view) === null) {
                throw new RuntimeException("Invalid local $view preview.");
            }
            $previews++;
        }
        $demo = $catalog->asDemoCatalogRecord($slug);
        if (($demo['_archivePath'] ?? null) !== $catalog->archivePath($slug)
            || (isset($meta['softnArchiveSha256']) && hash_file('sha256', $meta['_archivePath']) !== $meta['softnArchiveSha256'])) {
            throw new RuntimeException('Archive path or checksum mismatch.');
        }
        $pack = $catalog->buildInstallablePack($slug);
        PackService::validateDefinition($pack);
        if ($pack['packMeta']['id'] !== $slug || $pack['packMeta']['version'] !== $meta['version']
            || count($pack['apps']) !== 2 || count($pack['forms']) !== $meta['formCount']
            || !array_filter($pack['apps'], static fn(array $app): bool => !empty($app['nativeProject']))) {
            throw new RuntimeException('Bundle, metadata and project disagree.');
        }
        $standalone = $catalog->buildInstallablePack($slug, 'softn_only');
        $linked = $catalog->buildInstallablePack($slug, 'link_forms', 'local-check');
        PackService::validateDefinition($standalone);
        PackService::validateDefinition($linked);
        if (count($standalone['apps']) !== 1 || empty($standalone['apps'][0]['nativeProject'])
            || $standalone['forms'] !== [] || count($linked['apps']) !== 1
            || ($linked['apps'][0]['settings']['sharedDatabaseAppId'] ?? null) !== 'local-check') {
            throw new RuntimeException('Standalone or linked app failed validation.');
        }
        NativeAppService::validateProject($standalone['apps'][0]['nativeProject']);
        foreach ($linked['forms'] as $form) {
            if (($form['settings']['nativeTableBinding']['appId'] ?? null) !== 'local-check') {
                throw new RuntimeException('Linked form does not refer to the selected database.');
            }
        }
        $forms += count($pack['forms']);
        $valid++;
    } catch (Throwable $error) {
        $errors++;
        fwrite(STDERR, basename(dirname($folder)) . ': ' . $error->getMessage() . "\n");
    }
}
echo "$valid local packs, $forms linked forms, $previews previews, $errors errors\n";
exit($valid && !$errors ? 0 : 1);
