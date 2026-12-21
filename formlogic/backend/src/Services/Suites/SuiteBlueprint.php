<?php
declare(strict_types=1);

namespace FormLogic\Services\Suites;

/**
 * Preserve the reviewed direction, version and field ceiling when an installer
 * runs before delivery is enabled. Runtime checks alone can allow a preview.
 * Only the combined build supplies a pinned manifest. Stock eligibility and
 * experimental extensions keep their own rules.
 */
final class SuiteBlueprint
{
    private const HASH = 'uncompiled';

    public static function all(): array
    {
        static $plans;
        if ($plans !== null) return $plans;
        if (self::HASH === 'uncompiled') return [];
        $file = dirname(__DIR__, 3).'/resources/suites/blueprints.v1.json';
        $data = (string)file_get_contents($file);
        SuiteFailure::check(hash_equals(self::HASH, hash('sha256', $data)), 'unreviewed_blueprints', 503);
        $doc = json_decode($data, true, 32, JSON_THROW_ON_ERROR);
        SuiteFailure::check($doc['catalogue'] === SuiteCatalogue::DIGEST && $doc['pins'] === SuitePackage::DIGEST
            && $doc['adapters'] === SuiteRoutes::releaseDigest() && count($doc['routes']) === 450,
            'unreviewed_blueprints', 503);
        return $plans = $doc['routes'];
    }

    public static function describe(string $id, string $source, string $destination, array $runtime): array
    {
        $plan = self::all()[$id] ?? null;
        if (!$plan) return $runtime;
        $reason = $runtime['reason'];
        $match = $plan['requiredVersions'] === ['source'=>$source, 'destination'=>$destination];
        if (!$match) {
            $reason = 'adapter_version_unavailable';
        } elseif ($runtime['ready']) {
            foreach (['adapterRevision','recipe','workflow','supportedFields','requires','requiredVersions'] as $key) {
                if ($runtime[$key] !== $plan[$key]) {
                    $reason = 'adapter_revision_changed';
                    break;
                }
            }
        } elseif (!SuiteFlags::delivery()) {
            $reason = 'suite_delivery_paused';
        }
        if ($reason === null && $runtime['ready']) return $runtime;
        return ['state'=>'blocked', 'reason'=>$reason ?? 'adapter_unavailable', 'enabled'=>false, 'ready'=>false,
            'requiredVersions'=>$plan['requiredVersions']] + ($match ? $plan : []) + $runtime;
    }
}
