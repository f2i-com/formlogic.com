<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

/** Consent is for the current host recipe, not for future fields in a newer pack. */
final class ConnectionScope
{
    public static function optional(string $recipe): array
    {
        return match ($recipe) {
            'C153' => ['location_ref'],
            'standby' => ['start_at', 'end_at'],
            'rebuild' => ['current_stage'],
            default => [],
        };
    }

    public static function select(string $recipe, mixed $selection): array
    {
        $contract = MiningContract::recipe($recipe);
        $optional = self::optional($recipe);
        PolicyFailure::check(is_array($selection) && count($selection) === 2, 'fields_required', 422);
        $selected = [];
        foreach (['fields','targetFields'] as $side) {
            $values = $selection[$side] ?? null;
            PolicyFailure::check(is_array($values) && array_is_list($values) && $values !== []
                && count($values) <= count($contract[$side]), 'fields_required', 422);
            foreach ($values as $v) {
                PolicyFailure::check(is_string($v) && in_array($v,$contract[$side],true), 'unknown_field', 422);
            }
            $allowed = array_values(array_intersect($contract[$side], $values));
            PolicyFailure::check(count($allowed) === count($values), 'duplicate_field', 422);
            $missing = array_diff($contract[$side], $values);
            PolicyFailure::check(!$missing || ($side===($recipe==='C153'?'fields':'targetFields') && !array_diff($missing,$optional)
                && count($missing)===count($optional)), 'fields_required', 422);
            $selected[$side] = $allowed;
        }
        return $selected;
    }

    public static function expires(mixed $expiry): ?int
    {
        if ($expiry === null) return null;
        PolicyFailure::check(is_int($expiry) && $expiry > time() && $expiry <= 253402300799, 'grant_expired', 409);
        return $expiry;
    }

    public static function visible(array $state, array $selection): array
    {
        if (!in_array('start_at', $selection['targetFields'], true)) unset($state['standby']);
        if (isset($state['jobs']) && !in_array('current_stage', $selection['targetFields'], true)) {
            foreach ($state['jobs'] as &$job) unset($job['stage']);
            unset($job);
        }
        return $state;
    }
}
