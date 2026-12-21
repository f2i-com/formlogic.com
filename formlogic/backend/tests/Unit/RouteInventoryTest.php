<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Services\Workspace\{FieldContract, PolicyFailure, RoutePolicy};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Protocol fixtures only. No runtime registration, actual rows, approvals or
 * guessed domain semantics. Endpoint rules are pinned for downstream tests.
 */
final class RouteInventoryTest extends TestCase
{
    private const DESIGN = '/docs/connections/design/connections.json';
    private static array $evidence = [];

    public static function routes(): iterable
    {
        $design = json_decode(file_get_contents(dirname(__DIR__, 4) . self::DESIGN), true, 64, JSON_THROW_ON_ERROR);
        $seen = [];
        foreach ($design['connections'] as $entry) {
            $id = $entry['id'];
            if (isset($seen[$id])) {
                throw new \LogicException('Duplicate design entry');
            }
            $seen[$id] = true;
            yield $id => [
                $entry,
                array_intersect_key($design['field_types'], array_flip($entry['fields'])),
                $design['apps'][$entry['source']]['original_rule'],
                $design['apps'][$entry['destination']]['original_rule'],
            ];
        }
        if (count($seen) !== 450) {
            throw new \LogicException('Unexpected route count');
        }
    }

    #[DataProvider('routes')]
    public function testPolicyBoundary(array $entry, array $dictionary, string $sourceRule, string $destinationRule): void
    {
        self::assertNotSame('', trim($sourceRule));
        self::assertNotSame('', trim($destinationRule));
        self::assertCount(count($entry['fields']), $dictionary);
        self::assertFalse($entry['enabled']);
        [$bindings, $input] = self::fixture($entry, $dictionary);
        $keys = array_keys($bindings);
        self::assertNotEmpty($keys);
        $route = FieldContract::fromDesign($entry, $dictionary, $bindings, $keys);
        $projection = FieldContract::project($route, $keys, $input);
        self::assertSame($keys, array_keys($projection['source']));
        $lookup = $entry['mode'] === 'Lookup';
        $op = $lookup ? 'lookup' : 'propose';
        $context = self::context($route, $input, $op);
        $run = static fn(array $changes = []) => RoutePolicy::project($route, $op, $changes + $context, $keys, $input);
        $expectDenial = static function (callable $attempt, ?string $expected = null): void {
            try {
                $attempt();
                self::fail('A forbidden operation succeeded');
            } catch (PolicyFailure $failure) {
                self::assertMatchesRegularExpression('/^[a-z_]+$/D', $failure->getMessage());
                if ($expected !== null) {
                    self::assertSame($expected, $failure->getMessage());
                }
            }
        };

        // A field set with no evidence of availability or eligibility cannot
        // satisfy workforce scope merely because an alias is available.
        $workforce = in_array('workforce', $entry['policies'], true);
        $limited = $workforce && !array_intersect($keys, ['unavailable_flag','eligibility_code'])
            && !isset($input['start_at'], $input['end_at'])
            && !(isset($input['duration_min']) && array_intersect($keys, ['service_date','work_date','start_at','due_at']));
        if ($limited) {
            $expectDenial(fn() => $run(), 'workforce_scope_required');
        } else {
            self::assertSame($projection, $run());
            self::assertSame($projection, $run(), 'Pure projection replay must not alter the source');
        }

        foreach (['read','active','owners_approved','grants_current','versions_current','mapping_verified','authority_verified'] as $flag) {
            $expectDenial(fn() => $run([$flag=>false]), 'not_permitted');
        }
        $expectDenial(fn() => $run(['destination_business'=>'other']), 'cross_business');
        $expectDenial(fn() => $run(['destination_site'=>'other']), 'cross_site');
        $expectDenial(fn() => $run(['expires_at'=>time()-1]), 'expired');
        $expectDenial(fn() => $run(['grants'=>[]]), 'not_permitted');
        $expectDenial(fn() => $run(['permitted_fields'=>[]]), 'not_permitted');
        foreach (array_intersect($entry['policies'], ['workforce','private','ledger','finance','vacancy','handoff']) as $scope) {
            $expectDenial(fn() => $run(['grants'=>array_values(array_diff($context['grants'], [$scope]))]), 'not_permitted');
        }
        $attempt = static fn(array $selected, array $payload) => RoutePolicy::project($route, $op, $context, $selected, $payload);
        $expectDenial(fn() => $attempt([...$keys, $keys[0]], $input), 'invalid_contract');
        $expectDenial(fn() => $attempt(array_slice($keys, 1), $input), 'invalid_selection');
        $expectDenial(fn() => $attempt($keys, $input+['unexpected'=>'do-not-log']), 'invalid_payload');
        $expectDenial(fn() => $attempt($keys, array_slice($input, 1, null, true)), 'invalid_payload');
        $expectDenial(fn() => FieldContract::fromDesign($entry, $dictionary, $bindings+['unexpected'=>[]], $keys), 'invalid_contract');

        if ($lookup) {
            // Even an otherwise-authorised command cannot make a Lookup write.
            foreach (['propose','accept','apply','reject','export'] as $command) {
                $candidate = self::context($route, $input, $command);
                $expectDenial(fn() => RoutePolicy::project($route, $command, $candidate, $keys, $input), 'operation_not_permitted');
            }
        } else {
            $expectDenial(fn() => $run(['source_current'=>false]), 'not_permitted');
            $expectDenial(fn() => $run(['write'=>false]), 'not_permitted');
            $export = self::context($route, $input, 'export');
            $exported = static fn(array $payload) => RoutePolicy::project($route, 'export', $export, $keys, $payload);
            $expectDenial(fn() => $exported($input+['notes'=>'do-not-log']), 'invalid_payload');
            if (!$limited) {
                self::assertSame($projection, $exported($input));
            }
            $apply = self::context($route, $input, 'apply');
            foreach (['events','accepted','native_action_verified'] as $flag) {
                $expectDenial(fn() => RoutePolicy::project($route, 'apply', [$flag=>false]+$apply, $keys, $input), 'not_permitted');
            }
        }
        if (in_array('private', $entry['policies'], true)) {
            $expectDenial(fn() => $run(['actor'=>'other']), 'not_permitted');
            $expectDenial(fn() => $run(['grant_purpose'=>'other']), 'not_permitted');
        }

        self::$evidence[$entry['id']] = [
            'source'=>$entry['source'], 'destination'=>$entry['destination'],
            'source_rule_sha256'=>hash('sha256', $sourceRule), 'destination_rule_sha256'=>hash('sha256', $destinationRule),
            'mode'=>$entry['mode'], 'policies'=>$entry['policies'], 'wave'=>$entry['wave'],
            'synthetic_selection'=>$keys, 'guard_tests'=>'passed',
            'projection'=>$limited ? 'blocked' : 'passed',
            'reason'=>$limited ? 'workforce_scope_required' : null,
        ];
    }

    /** Test-only choices. No field binding here is a reviewed runtime mapping. */
    public static function fixture(array $entry, array $types): array
    {
        $bindings = $payload = [];
        $private = in_array('private', $entry['policies'], true);
        $handoff = in_array('handoff', $entry['policies'], true);
        $workforce = in_array('workforce', $entry['policies'], true);
        $vacancy = in_array('vacancy', $entry['policies'], true);
        foreach ($types as $field => $kind) {
            if ($handoff && !in_array($kind, ['reference','alias','date','instant'], true)) {
                continue;
            }
            if ($private && $kind === 'text') {
                continue;
            }
            if ($workforce && in_array($kind, ['decimal','unit'], true)) {
                continue;
            }
            $alias = $kind === 'alias' || ($kind === 'reference' && $private);
            $end = str_starts_with($field, 'end_');
            $window = ($kind === 'instant' && in_array($field, ['start_at','end_at'], true)
                && isset($types['start_at'], $types['end_at']));
            $spec = ['origin'=>'source'];
            if ($alias) {
                $spec['class'] = $handoff ? 'consignment' : 'alias';
                if ($kind === 'reference') {
                    $spec['as_alias'] = true;
                }
                $value = 'test_alias_'.substr(hash('sha256', $entry['id'].'/'.$field), 0, 24);
            } elseif ($kind === 'reference' || $kind === 'text') {
                $spec['class'] = $handoff ? 'consignment' : 'asset';
                $value = '00017';
            } elseif ($kind === 'integer') {
                if ($workforce && $field !== 'duration_min') {
                    continue;
                }
                $spec['class'] = match ($field) {
                    'duration_min'=>'duration', 'capacity_count'=>$vacancy ? 'capacity' : 'aggregate',
                    default=>$private ? 'aggregate' : 'count',
                };
                $spec += ['min'=>1, 'max'=>1000];
                $value = 12;
            } elseif ($kind === 'decimal') {
                $spec += ['class'=>'quantity','unit'=>'test','scale'=>3];
                $value = '1.125';
            } elseif ($kind === 'minor') {
                $spec += ['class'=>'amount','currency'=>'AUD','scale'=>2];
                $value = 101;
            } elseif ($kind === 'date') {
                $spec['class'] = 'date';
                $value = $end ? '2026-09-02' : '2026-09-01';
            } elseif ($kind === 'instant') {
                $spec['class'] = $window ? 'window' : 'instant';
                $value = ['value'=>$end ? '2026-09-01T01:00:00Z' : '2026-09-01T00:00:00Z','zone'=>'UTC'];
            } elseif ($kind === 'boolean') {
                $spec['class'] = $workforce ? 'availability' : 'status';
                $value = true;
            } else {
                $spec['class'] = match ($kind) {
                    'currency','unit'=>$kind,
                    default=>$workforce ? 'eligibility' : ($vacancy ? 'service' : 'status'),
                };
                $value = match ($kind) {
                    'currency'=>'AUD','unit'=>'test', default=>'EXAMPLE',
                };
                $spec['values'] = [$value];
            }
            $bindings[$field] = $spec;
            $payload[$field] = $value;
        }
        return [$bindings, $payload];
    }

    public static function context(array $route, array $input, string $operation): array
    {
        $context = [
            'source_business'=>'company','destination_business'=>'company','source_site'=>'A','destination_site'=>'A',
            'source_install'=>'one','destination_install'=>'two','actor'=>$operation === 'propose' ? 'sender' : 'reviewer',
            'read'=>true,'active'=>true,'owners_approved'=>true,'grants_current'=>true,'versions_current'=>true,
            'authority_verified'=>true,'mapping_verified'=>true,'permitted_fields'=>array_keys($input),
            'grants'=>[$operation,...$route['policies']],'source_current'=>true,'write'=>true,'events'=>true,
            'accepted'=>true,'native_action_verified'=>true,
            'purpose'=>'example','grant_purpose'=>'example','reviewer'=>'reviewer','release_actor'=>'sender',
            'purpose_justified'=>true,'fields_previewed'=>true,'restricted_audit'=>true,'release_confirmed'=>true,
            'aggregates_safe'=>true,'expires_at'=>time()+3600,'originator'=>'sender','finance_reviewer'=>'reviewer',
            'approved_version'=>true,'period_open'=>true,'duplicates_checked'=>true,'manual_finance_approval'=>true,
            'currency'=>'AUD','unit'=>'test','item_resolved'=>true,'unit_resolved'=>true,
            'posting_type'=>in_array('finance', $route['policies'], true) ? 'evidence' : 'append',
            'append_only'=>true,'confirmed_free'=>true,'calendar_current'=>true,'free_capacity'=>12,
            'capacity_expires_at'=>time()+3600,'source_atomic_reservation'=>true,'handoff_only'=>true,
            'local_contact_resolved'=>true,'published'=>true,'schedule_only'=>true,
        ];
        foreach ($route['field_types'] as $key => $spec) {
            if ($spec['type'] === 'alias') {
                $context['alias_bindings'][$key] = ['active'=>true,'value'=>$input[$key]]
                    + array_intersect_key($context, array_flip(['purpose','source_install','destination_install','source_business','source_site','expires_at']));
            }
        }
        return $context;
    }

    public static function tearDownAfterClass(): void
    {
        if (getenv('FORMLOGIC_ROUTE_EVIDENCE') !== '1' || count(self::$evidence) !== 450) {
            return;
        }
        $root = dirname(__DIR__, 4);
        $base = dirname(__DIR__, 2).'/src/Services/Workspace/';
        $report = [
            'scope'=>'Synthetic fields and host policy only. Original business rules are pinned but not executed. No pack or delivery evidence.',
            'design_sha256'=>hash_file('sha256', $root.self::DESIGN),
            'test_sha256'=>hash_file('sha256', __FILE__),
            'field_contract_sha256'=>hash_file('sha256', $base.'FieldContract.php'),
            'route_policy_sha256'=>hash_file('sha256', $base.'RoutePolicy.php'),
            'projection_counts'=>array_count_values(array_column(self::$evidence, 'projection')),
            'routes'=>self::$evidence,
        ];
        file_put_contents($root.'/docs/connections/policy-evidence.json',
            json_encode($report, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n", LOCK_EX);
    }
}
