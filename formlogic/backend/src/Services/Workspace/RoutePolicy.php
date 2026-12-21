<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

/**
 * Stateless release gate for reviewed capabilities. Only the authenticated
 * host builds $route and $context. Rebuild both for every read and retry.
 * A successful projection neither approves an operation nor executes it.
 */
final class RoutePolicy
{
    private const MODES = ['Lookup'=>'read-only', 'Restricted'=>'private', 'Finance'=>'finance', 'Propose'=>'standard'];
    private const POLICIES = ['standard','read-only','private','finance','vacancy','handoff','ledger','workforce'];
    private const REVIEW = ['review','reject','accept','apply','export'];
    private const WRITE = ['propose','accept','reject','apply'];

    // Field classes constrain a reviewed binding independently of its technical type.
    private const CLASSES = [
        'asset'=>['reference','identifier','serial','code'],
        'site'=>['reference','identifier','code'],
        'item'=>['reference','identifier','serial','code'],
        'product'=>['reference','identifier','code'],
        'pile'=>['reference','identifier','code'],
        'document'=>['reference','identifier'],
        'revision'=>['integer','identifier'],
        'status'=>['code','flag'],
        'date'=>['date'],
        'instant'=>['instant'],
        'window'=>['instant','date'],
        'quantity'=>['decimal','integer'],
        'unit'=>['code'],
        'alias'=>['alias'],
        'aggregate'=>['integer','decimal','code','minor','amount_minor'],
        'amount'=>['minor','amount_minor'],
        'currency'=>['code'],
        'duration'=>['integer'],
        'count'=>['integer'],
        'service'=>['code'],
        'capacity'=>['integer','flag'],
        'route'=>['reference','code','alias'],
        'consignment'=>['reference','alias'],
        'availability'=>['code','flag'],
        'eligibility'=>['code','flag'],
    ];
    private const FIELD_SCOPE = [
        'private'=>['alias','aggregate','window','status','date','instant','capacity','eligibility','availability','route','consignment','amount','quantity','duration','currency','service','unit'],
        'handoff'=>['route','window','consignment','date','instant'],
        'workforce'=>['alias','window','availability','eligibility','date','instant','duration'],
        'vacancy'=>['alias','window','capacity','date','instant','duration','service'],
    ];

    public static function validateDesign(array $entry): void
    {
        $policies = self::policies($entry);
        $mode = $entry['mode'];
        if ($mode !== 'Propose') {
            PolicyFailure::check(in_array(self::MODES[$mode], $entry['policies'], true), 'missing_policy', 422);
        }
        PolicyFailure::check(($mode === 'Lookup') === isset($policies['read-only']), 'unknown_policy', 422);
    }

    /** Check scope before the adapter queries even an aggregate. Project again before releasing any fields. */
    public static function authorizeRead(array $entry, string $op, array $context, ?array $selected = null): void
    {
        self::validateDesign($entry);
        self::authorize(self::policies($entry), $op, $context);
        $granted = $context['permitted_fields'] ?? null;
        $fields = $entry['fields'] ?? null;
        PolicyFailure::check(is_array($granted) && array_is_list($granted) && is_array($fields) && array_is_list($fields));
        if ($selected !== null) {
            PolicyFailure::check($selected !== [] && array_is_list($selected), 'invalid_selection', 422);
            $seen = [];
            foreach ($selected as $key) {
                PolicyFailure::check(is_string($key) && !isset($seen[$key]), 'invalid_contract', 422);
                PolicyFailure::check(in_array($key, $fields, true) && in_array($key, $granted, true));
                $seen[$key] = true;
            }
            foreach ($entry['required'] ?? [] as $required) {
                PolicyFailure::check(is_string($required) && isset($seen[$required]), 'invalid_selection', 422);
            }
            return;
        }
        foreach ($fields as $key) {
            if (is_string($key) && in_array($key, $granted, true)) {
                return;
            }
        }
        throw new PolicyFailure('not_permitted', 403);
    }

    /**
     * Only the returned source subset is transmissible. Local values stay at the destination.
     * @return array{source:array,local:array}
     */
    public static function project(
        array $route,
        string $operation,
        array $context,
        array $selected,
        array $source,
        array $local = []
    ): array {
        self::authorizeRead($route, $operation, $context, $selected);
        $policies = self::policies($route);

        $result = FieldContract::project($route, $selected, $source, $local);
        $classes = [];
        foreach ($selected as $key) {
            $definition = $route['field_types'][$key];
            $class = $definition['class'];
            $type = $definition['type'];
            PolicyFailure::check(in_array($type, self::CLASSES[$class] ?? [], true), 'field_not_permitted');
            if ($definition['origin'] === 'local') {
                $localRevision = $context['local_revisions'][$key] ?? null;
                PolicyFailure::check($result['local'][$key]['authority'] === $context['destination_install']
                    && $result['local'][$key]['revision'] === $localRevision, 'stale_mapping', 409);
                continue;
            }
            $classes[$class] = true;
            $value = $result['source'][$key];
            foreach (self::FIELD_SCOPE as $policy => $allowed) {
                PolicyFailure::check(!isset($policies[$policy]) || in_array($class, $allowed, true), 'field_not_permitted');
            }
            if (isset($policies['private'])) {
                PolicyFailure::check(!in_array($type, ['reference','identifier','serial'], true), 'field_not_permitted');
                if ($class === 'aggregate') {
                    self::requireFlags($context, ['aggregates_safe']);
                }
            }
            if ($type === 'alias') {
                self::checkAlias($context, $key, $value);
            }
            if ($type === 'amount_minor' || $type === 'minor' || $class === 'currency') {
                $currency = $class === 'currency' ? $value : $definition['currency'];
                PolicyFailure::check(isset($policies['finance']) && $currency === ($context['currency'] ?? null));
            }
            if ($class === 'capacity') {
                PolicyFailure::check(isset($policies['vacancy']) && ($value === true || (is_int($value) && $value > 0)));
                if (is_int($value)) {
                    PolicyFailure::check($value <= $context['free_capacity']);
                }
            }
            if ($class === 'duration') {
                PolicyFailure::check($value > 0, 'invalid_duration', 422);
            }
            if (in_array($class, ['availability','eligibility'], true)) {
                PolicyFailure::check(isset($policies['workforce']));
            }
            if ($class === 'consignment') {
                PolicyFailure::check(isset($policies['handoff']));
            }
            if (isset($policies['ledger'])) {
                if ($type === 'decimal' || $class === 'unit') {
                    $unit = $class === 'unit' ? $value : $definition['unit'];
                    PolicyFailure::check($unit === $context['unit'], 'unit_mismatch', 409);
                }
                PolicyFailure::check($class !== 'quantity' || $type === 'decimal', 'unit_mismatch', 409);
            }
        }
        PolicyFailure::check(!isset($policies['vacancy']) || isset($classes['capacity']) || isset($classes['window'])
            || isset($classes['instant'], $classes['duration']));
        PolicyFailure::check(!isset($policies['workforce']) || isset($classes['availability'])
            || isset($classes['eligibility']) || isset($classes['window'])
            || (isset($classes['duration']) && (isset($classes['instant']) || isset($classes['date']))),
            'workforce_scope_required');
        return $result;
    }

    /** @return array<string, true> */
    private static function policies(array $route): array
    {
        $mode = $route['mode'] ?? null;
        $list = $route['policies'] ?? null;
        PolicyFailure::check(is_string($mode) && isset(self::MODES[$mode])
            && is_array($list) && array_is_list($list) && $list !== [], 'unknown_policy', 422);
        $policies = [];
        foreach ($list as $name) {
            PolicyFailure::check(in_array($name, self::POLICIES, true) && !isset($policies[$name]), 'unknown_policy', 422);
            $policies[$name] = true;
        }
        // A route may add constraints, never drop the protection implied by its mode.
        $policies[self::MODES[$mode]] = true;
        return $policies;
    }

    private static function authorize(array $policies, string $op, array $c): void
    {
        self::requireFlags($c, ['read','active','owners_approved','grants_current','versions_current',
            'mapping_verified','authority_verified']);
        foreach (['source_business','source_site','source_install','destination_install','actor'] as $key) {
            PolicyFailure::check(self::identifier($c[$key] ?? null));
        }
        PolicyFailure::check($c['source_install'] !== $c['destination_install']);
        PolicyFailure::check($c['source_business'] === ($c['destination_business'] ?? null), 'cross_business');
        PolicyFailure::check($c['source_site'] === ($c['destination_site'] ?? null), 'cross_site');
        if (array_key_exists('expires_at', $c) || isset($policies['private'])) {
            self::unexpired($c['expires_at'] ?? null);
        }

        $allowed = isset($policies['read-only']) ? ['lookup'] : ['propose', ...self::REVIEW];
        PolicyFailure::check(in_array($op, $allowed, true), 'operation_not_permitted');
        $grants = $c['grants'] ?? null;
        PolicyFailure::check(is_array($grants) && array_is_list($grants) && in_array($op, $grants, true));
        foreach (['private','finance','workforce','ledger','vacancy','handoff'] as $scope) {
            PolicyFailure::check(!isset($policies[$scope]) || in_array($scope, $grants, true));
        }

        if (in_array($op, self::WRITE, true)) {
            self::requireFlags($c, ['write','source_current']);
        } elseif (array_key_exists('source_current', $c)) {
            self::requireFlags($c, ['source_current']);
        }
        if ($op === 'reject') {
            PolicyFailure::check(in_array($c['reason'] ?? null, ['duplicate','stale','incorrect_mapping','ineligible','declined'], true),
                'reason_required', 422);
        }
        if ($op === 'apply') {
            self::requireFlags($c, ['events','accepted','native_action_verified']);
        }
        if (isset($policies['private'])) {
            self::requireFlags($c, ['purpose_justified','fields_previewed','restricted_audit','release_confirmed']);
            PolicyFailure::check(self::identifier($c['purpose'] ?? null) && $c['purpose'] === ($c['grant_purpose'] ?? null)
                && self::identifier($c['reviewer'] ?? null) && self::identifier($c['release_actor'] ?? null));
            PolicyFailure::check($c['actor'] === ($op === 'propose' ? $c['release_actor'] : $c['reviewer']));
        }
        if (isset($policies['finance'])) {
            self::requireFlags($c, ['approved_version','period_open','duplicates_checked']);
            PolicyFailure::check(self::identifier($c['originator'] ?? null) && self::identifier($c['finance_reviewer'] ?? null)
                && $c['originator'] !== $c['finance_reviewer']);
            PolicyFailure::check($c['actor'] === ($op === 'propose' ? $c['originator'] : $c['finance_reviewer']));
            if (in_array($op, ['accept','apply'], true)) {
                self::requireFlags($c, ['manual_finance_approval']);
                if (isset($policies['ledger'])) {
                    // Cost evidence must never become a second inventory movement.
                    PolicyFailure::check(($c['posting_type'] ?? null) === 'evidence', 'evidence_only');
                }
            }
        }
        if (isset($policies['vacancy'])) {
            self::requireFlags($c, ['confirmed_free','calendar_current']);
            PolicyFailure::check(is_int($c['free_capacity'] ?? null) && $c['free_capacity'] > 0, 'capacity_unavailable', 409);
            self::unexpired($c['capacity_expires_at'] ?? null);
            if ($op === 'apply') {
                self::requireFlags($c, ['source_atomic_reservation']);
            }
        }
        if (isset($policies['handoff'])) {
            self::requireFlags($c, ['handoff_only']);
            if ($op === 'apply') {
                self::requireFlags($c, ['local_contact_resolved']);
            }
        }
        if (isset($policies['workforce'])) {
            self::requireFlags($c, ['published','schedule_only']);
        }
        if (isset($policies['ledger'])) {
            self::requireFlags($c, ['item_resolved','unit_resolved','duplicates_checked','period_open']);
            PolicyFailure::check(self::identifier($c['unit'] ?? null));
            if ($op === 'apply' && !isset($policies['finance'])) {
                self::requireFlags($c, ['append_only']);
                PolicyFailure::check(in_array($c['posting_type'] ?? null, ['append','compensate'], true));
                if ($c['posting_type'] === 'compensate') {
                    PolicyFailure::check(self::identifier($c['original_receipt'] ?? null), 'missing_original', 409);
                }
            }
        }
    }

    private static function checkAlias(array $c, string $key, string $value): void
    {
        $binding = $c['alias_bindings'][$key] ?? null;
        PolicyFailure::check(is_array($binding) && ($binding['active'] ?? null) === true
            && ($binding['value'] ?? null) === $value && self::identifier($c['purpose'] ?? null));
        foreach (['source_install','destination_install','purpose','source_business','source_site'] as $name) {
            PolicyFailure::check(($binding[$name] ?? null) === $c[$name]);
        }
        self::unexpired($binding['expires_at'] ?? null);
    }

    private static function identifier(mixed $id): bool
    {
        return is_string($id) && trim($id) !== '' && trim($id) === $id
            && strlen($id) <= 128 && !preg_match('/[\x00-\x1f\x7f]/', $id);
    }

    private static function requireFlags(array $context, array $keys): void
    {
        foreach ($keys as $key) {
            PolicyFailure::check(($context[$key] ?? null) === true, 'not_permitted');
        }
    }

    private static function unexpired(mixed $expires): void
    {
        PolicyFailure::check(is_int($expires) && $expires > time(), 'expired');
    }
}
