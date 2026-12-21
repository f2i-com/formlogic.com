<?php
declare(strict_types=1);
namespace FormLogic\Services\Suites;

use FormLogic\Support\Environment;

/**
 * An optional, host-managed allowlist. A pilot is always scoped to an existing
 * business and a complete selection, never a name, prefix or union of rules.
 * Omission retains the existing host switches. An empty or invalid value denies.
 */
final class SuiteRollout
{
    private static function rules(): ?array
    {
        $value = Environment::get('SUITES_ROLLOUT');
        if ($value === null) return null;
        if ($value === 'paused') return [];
        static $previous = null, $cached = [];
        if ($previous === $value) return $cached;
        $previous = $value;
        $cached = self::validateRules($value);
        return $cached;
    }

    private static function validateRules(string $value): array
    {
        $rules = json_decode($value, false, 8);
        if (!is_array($rules) || !$rules || count($rules)>500) return [];
        $validated = [];
        foreach ($rules as $rule) {
            if (!$rule instanceof \stdClass) return [];
            $rule = (array)$rule;
            if (array_diff(array_keys($rule),['ownerId','businessId','siteId','release','pins','selections','exclude'])
                || ($rule['release'] ?? null)!==SuiteCatalogue::DIGEST || ($rule['pins'] ?? null)!==SuitePackage::DIGEST) return [];
            foreach (['ownerId'=>36,'businessId'=>36,'siteId'=>100] as $key=>$length) {
                $id = $rule[$key] ?? null;
                if (!is_string($id) || $id==='' || $id!==trim($id) || strlen($id)>$length || preg_match('/[\x00-\x1f\x7f]/',$id)) return [];
            }
            try {
                $keys = SuiteCatalogue::ids($rule['selections'] ?? null);
                $exclude = SuiteCatalogue::ids(($rule+['exclude'=>[]])['exclude']);
                SuiteCatalogue::select($keys,$exclude);
            } catch (SuiteFailure) {
                return [];
            }
            $validated[] = [$rule['ownerId'],$rule['businessId'],$rule['siteId'],$keys,$exclude];
        }
        return $validated;
    }

    public static function mode(): string
    {
        $rules = self::rules();
        if ($rules === null) return 'host';
        if ($rules) return 'pilot';
        return Environment::get('SUITES_ROLLOUT')==='paused' ? 'paused' : 'invalid';
    }

    /** Include the effective policy in the reviewed plan, without persisting the allowlist. */
    public static function fingerprint(): ?string
    {
        $rules = self::rules();
        return $rules === null ? null : SuiteStore::digest($rules);
    }

    public static function requireSelection(string $owner, ?string $business, string $site, array $keys, array $exclude): void
    {
        $rules = self::rules();
        SuiteFailure::check($rules === null || in_array([$owner,$business,$site,$keys,$exclude],$rules,true),
            'suite_rollout_restricted',403);
    }

    public static function requirePlan(array $plan): void
    {
        if (in_array($plan['action'],['pause','detach'],true)) return;
        self::requireSelection($plan['actor'],$plan['businessId'],$plan['siteId'],
            $plan['selection']['selections'],$plan['selection']['exclude']);
    }

    public static function allowsInstallation(array $suite): bool
    {
        $rules = self::rules();
        if ($rules === null) return true;
        if (!$rules || ($suite['release_id'] ?? null)!==SuiteCatalogue::DIGEST) return false;
        $selection = json_decode($suite['selection_json'] ?? '',true,8);
        return in_array([$suite['owner_id'],$suite['business_id'],$suite['site'],
            $selection['selections'] ?? null,$selection['exclude'] ?? null],$rules,true);
    }

    public static function requireInstallation(array $suite): void
    {
        SuiteFailure::check(self::allowsInstallation($suite),'suite_rollout_restricted',403);
    }
}
