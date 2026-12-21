<?php
declare(strict_types=1);

namespace FormLogic\Services\Suites;

use FormLogic\Services\{FolderPackCatalog, NativeAppService, PackService, SoftnInstallContract, SoftnPackCatalog};

/**
 * The suite release consists solely of reviewed, free, open SoftN projects.
 * A same-slug upload, protected listing or v2 package is a different product.
 * Never send that fallback through the first-party importer.
 */
final class SuitePackage
{
    public const DIGEST = 'e24cf8874341676c1dc93b02d849ac977e973f4a1cda96c0d80c53ca19d01212';

    public static function pins(): array
    {
        $bytes = (string)file_get_contents(dirname(__DIR__, 3) . '/resources/suites/pack-pins.json');
        SuiteFailure::check(hash('sha256', str_replace("\r\n", "\n", $bytes)) === self::DIGEST, 'unreviewed_packs', 503);
        return json_decode($bytes, true, 12, JSON_THROW_ON_ERROR);
    }

    /** Compare actual source and media, not just an author-supplied manifest ID.
     * Branding, display names and navigation are owner settings outside this digest.
     */
    public static function projectDigest(array $project): string
    {
        $files = self::portableFiles($project['files']);
        $assets = $project['assets'] ?? [];
        ksort($files, SORT_STRING);
        ksort($assets, SORT_STRING);
        return hash('sha256', json_encode([$files, $assets], JSON_THROW_ON_ERROR));
    }

    // The host inserts reviewed CSS into index.html at install time. A Windows
    // checkout may give that stylesheet CRLF while the release uses LF. Never
    // normalise the guest backend, manifest, migrations or asset bytes.
    private static function portableFiles(array $files): array
    {
        if (isset($files['index.html'])) {
            $files['index.html'] = str_replace("\r\n", "\n", $files['index.html']);
        }
        return $files;
    }

    /** @return array{pin:array,pack:array} */
    public static function inspect(SoftnPackCatalog $catalog, array $folders, string $slug, ?string $copyId = null): array
    {
        SuiteFailure::check(!isset($folders['entries'][$slug]) && !in_array($slug, $folders['hidden'], true)
            && FolderPackCatalog::resolveSlug($folders, $slug) === $slug, 'listing_shadowed');
        $meta = $catalog->getMeta($slug, true);
        SuiteFailure::check($meta && ($meta['id'] ?? '') === $slug && ($meta['slug'] ?? '') === $slug
            && ($meta['itemType'] ?? '') === 'softn_app' && ($meta['formatVersion'] ?? 0) === 1
            && ($meta['sourceVisibility'] ?? '') === 'open' && ($meta['status'] ?? 'published') === 'published'
            && ($meta['visibility'] ?? 'public') === 'public', 'listing_unavailable');
        SuiteFailure::check(($meta['billingModel'] ?? '') === 'free' && ($meta['priceCents'] ?? -1) === 0
            && preg_match('/^[A-Z]{3}$/D', $meta['currency'] ?? ''), 'paid_dependency');
        $contract = SoftnInstallContract::inspect($meta);
        $options = ['revision' => $contract->revision];
        if ($copyId !== null) $options['copyId'] = $copyId;
        $pack = $catalog->openInstall($slug, 'softn_only', null, $options);
        SuiteFailure::check($pack && count($pack['apps']) === 1 && $pack['forms'] === []
            && !array_diff(array_keys($pack), ['formatVersion','packMeta','forms','apps'])
            && !array_diff(array_keys($pack['apps'][0]), ['packAppId','name','description','settings','theme','forms','roles','nativeProject'])
            && !array_diff(array_keys($pack['apps'][0]['settings']), ['softnApp','appKind'])
            && !empty($pack['apps'][0]['settings']['softnApp']), 'unsupported_package_features');
        PackService::validateDefinition($pack);
        $project = $pack['apps'][0]['nativeProject'];
        [$files, $assets, $manifest] = NativeAppService::validateProject($project);
        $size = array_sum(array_map('strlen', self::portableFiles($files))) + array_sum(array_map('strlen', $assets));
        $pin = [
            'version' => $contract->version,
            'revision' => $contract->revision,
            'project' => self::projectDigest($project),
            'runtime' => $contract->runtime,
            'schema' => $manifest['databases'][0]['schemaVersion'] ?? null,
            'currency' => $meta['currency'],
            'priceCents' => 0,
            'storageBytes' => $size,
        ];
        return compact('pin', 'pack');
    }
}
