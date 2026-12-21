<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Services\Workspace\{FieldContract, PolicyFailure, RoutePolicy};
use PHPUnit\Framework\TestCase;

final class RoutePolicyTest extends TestCase
{
    private static function entry(string $id, array $bindings): array
    {
        $design = json_decode(file_get_contents(dirname(__DIR__, 4).'/docs/connections/design/connections.json'),
            true, 64, JSON_THROW_ON_ERROR);
        $entry = array_column($design['connections'], null, 'id')[$id];
        return FieldContract::fromDesign($entry, $design['field_types'], $bindings, array_keys($bindings));
    }

    private static function context(array $route, string $op): array
    {
        return [
            'source_business'=>'business-1','destination_business'=>'business-1','source_site'=>'Site A','destination_site'=>'Site A',
            'source_install'=>'a','destination_install'=>'b','actor'=>'reviewer','read'=>true,'write'=>true,'events'=>true,
            'active'=>true,'owners_approved'=>true,'grants_current'=>true,'versions_current'=>true,'source_current'=>true,
            'mapping_verified'=>true,'authority_verified'=>true,'grants'=>[$op, ...$route['policies']],
            'permitted_fields'=>$route['fields'],'accepted'=>true,'native_action_verified'=>true,
        ];
    }

    private static function privacy(): array
    {
        return [
            'purpose'=>'planning','grant_purpose'=>'planning','purpose_justified'=>true,'expires_at'=>time()+600,
            'release_confirmed'=>true,'fields_previewed'=>true,'restricted_audit'=>true,
            'release_actor'=>'operator','reviewer'=>'reviewer',
        ];
    }

    private static function rejected(callable $f): void
    {
        try {
            $f();
            self::fail('Expected release to fail');
        } catch (PolicyFailure $e) {
            self::assertMatchesRegularExpression('/^[a-z_]+$/D', $e->getMessage());
        }
    }

    public function testNoReadBeforeProvingScopeAndCurrentPermission(): void
    {
        $route = self::entry('C153', ['asset_ref'=>['origin'=>'source','class'=>'asset']]);
        $context = self::context($route, 'lookup');
        RoutePolicy::authorizeRead($route, 'lookup', $context);
        foreach ([
            ['permitted_fields'=>[]], ['permitted_fields'=>['location_ref']], ['source_current'=>false],
            ['destination_install'=>'a'], ['actor'=>''], ['source_site'=>''], ['grants_current'=>1],
            ['grants'=>['propose']], ['expires_at'=>'9999999999'], ['expires_at'=>time()-1],
        ] as $changes) {
            self::rejected(fn() => RoutePolicy::authorizeRead($route, 'lookup', $changes+$context));
        }
        self::rejected(fn() => RoutePolicy::authorizeRead($route, 'lookup', []));
    }

    public function testLocalMappingNeedsSeparateOriginRevisionAndDestinationValidation(): void
    {
        $route = self::entry('C161', [
            'docket_ref'=>['origin'=>'source','class'=>'document'],
            'pile_ref'=>['origin'=>'local','class'=>'pile'],
            'mass_qty'=>['origin'=>'source','class'=>'quantity','unit'=>'t','scale'=>3],
            'unit'=>['origin'=>'source','class'=>'unit','values'=>['t']],
        ]);
        $source = ['docket_ref'=>'0007','mass_qty'=>'18.000','unit'=>'t'];
        $local = ['pile_ref'=>['value'=>'0400','authority'=>'b','revision'=>9]];
        $context = self::context($route, 'apply') + [
            'local_revisions'=>['pile_ref'=>9],'unit'=>'t','item_resolved'=>true,'unit_resolved'=>true,
            'period_open'=>true,'duplicates_checked'=>true,'append_only'=>true,'posting_type'=>'append',
        ];
        $check = static fn(array $changes = [], ?array $input = null, ?array $mapping = null) =>
            RoutePolicy::project($route, 'apply', $changes+$context, $route['fields'], $input ?? $source, $mapping ?? $local);
        self::assertSame(['source'=>$source,'local'=>$local], $check());
        foreach ([
            ['unit'=>'kg'], ['local_revisions'=>['pile_ref'=>10]], ['period_open'=>false],
            ['append_only'=>false], ['posting_type'=>'overwrite'], ['posting_type'=>'compensate'],
            ['unit_resolved'=>false], ['item_resolved'=>false], ['duplicates_checked'=>false],
        ] as $changes) {
            self::rejected(fn() => $check($changes));
        }
        self::rejected(fn() => $check([], $source+['pile_ref'=>'0400'], []));
        self::rejected(fn() => $check([], null, []));
        self::rejected(fn() => $check([], null, ['pile_ref'=>['authority'=>'a']+$local['pile_ref']]));
        self::rejected(fn() => $check([], null, ['pile_ref'=>'0400']));
        self::assertSame($source, $check(['posting_type'=>'compensate','original_receipt'=>'0123'])['source']);
    }

    public function testAliasIsValidOnlyForThePairPurposeSiteAndNamedReviewer(): void
    {
        $route = self::entry('C201', ['case_token'=>['origin'=>'source','class'=>'alias']]);
        $source = ['case_token'=>'example_anon_00000000000000001'];
        $context = self::context($route, 'review') + self::privacy();
        $binding = ['active'=>true,'value'=>$source['case_token']] + array_intersect_key($context,
            array_flip(['source_install','destination_install','source_business','source_site','purpose','expires_at']));
        $check = static fn(array $ctx = [], array $alias = [], array $extra = []) => RoutePolicy::project(
            $route, 'review', $ctx+['alias_bindings'=>['case_token'=>$alias+$binding]]+$context, $route['fields'], $source+$extra
        );
        self::assertSame($source, $check()['source']);
        foreach ([
            ['release_confirmed'=>false], ['grant_purpose'=>'scheduling'], ['purpose_justified'=>false],
            ['fields_previewed'=>false], ['restricted_audit'=>false], ['expires_at'=>null], ['reviewer'=>'someone'],
        ] as $change) {
            self::rejected(fn() => $check($change));
        }
        foreach ([
            ['active'=>false], ['value'=>'example_anon_00000000000000002'], ['purpose'=>'other'], ['expires_at'=>time()-5],
            ['destination_install'=>'z'], ['source_install'=>'z'], ['source_site'=>'Site B'], ['source_business'=>'b2'],
        ] as $change) {
            self::rejected(fn() => $check([], $change));
        }
        self::rejected(fn() => $check([], [], ['notes'=>'anything']));
    }

    public function testVacancyMustStillBeFreeAndReservedOnlyBySource(): void
    {
        $route = self::entry('C225', ['capacity_count'=>['origin'=>'source','class'=>'capacity','min'=>0,'max'=>20]]);
        $ctx = self::context($route, 'apply') + self::privacy() + [
            'confirmed_free'=>true,'calendar_current'=>true,'free_capacity'=>2,
            'capacity_expires_at'=>time()+300,'source_atomic_reservation'=>true,
        ];
        $check = static fn(array $changes, int $count = 2) => RoutePolicy::project(
            $route, 'apply', $changes+$ctx, $route['fields'], ['capacity_count'=>$count]
        );
        self::assertSame(2, $check([])['source']['capacity_count']);
        foreach ([
            ['confirmed_free'=>false], ['calendar_current'=>false], ['free_capacity'=>0], ['free_capacity'=>1],
            ['capacity_expires_at'=>time()-1], ['source_atomic_reservation'=>false],
        ] as $changes) {
            self::rejected(fn() => $check($changes));
        }
        self::rejected(fn() => $check([], 0));
    }

    public function testFinanceReviewNeedsDistinctActorOpenPeriodAndMatchingCurrency(): void
    {
        $route = self::entry('C170', [
            'approved_minor'=>['origin'=>'source','class'=>'amount','currency'=>'AUD','scale'=>2],
            'currency'=>['origin'=>'source','class'=>'currency','values'=>['AUD']],
        ]);
        $context = self::context($route, 'accept') + [
            'approved_version'=>true,'period_open'=>true,'duplicates_checked'=>true,'currency'=>'AUD',
            'originator'=>'operator','finance_reviewer'=>'reviewer','manual_finance_approval'=>true,
        ];
        $source = ['approved_minor'=>10000,'currency'=>'AUD'];
        $check = static fn(array $change) => RoutePolicy::project($route, 'accept', $change+$context, $route['fields'], $source);
        self::assertSame($source, $check([])['source']);
        foreach ([
            ['currency'=>'USD'],['manual_finance_approval'=>false],['originator'=>'reviewer'],['finance_reviewer'=>'another'],
            ['approved_version'=>false],['period_open'=>false],['duplicates_checked'=>false],['grants'=>['accept']],
        ] as $change) {
            self::rejected(fn() => $check($change));
        }
    }

    public function testLedgerFinanceIntersectionPermitsEvidenceOnly(): void
    {
        $route = self::entry('C163', [
            'mass_qty'=>['origin'=>'source','class'=>'quantity','unit'=>'t','scale'=>3],
            'unit'=>['origin'=>'source','class'=>'unit','values'=>['t']],
        ]);
        $context = self::context($route, 'apply') + [
            'approved_version'=>true,'period_open'=>true,'duplicates_checked'=>true,'unit'=>'t',
            'originator'=>'operator','finance_reviewer'=>'reviewer','manual_finance_approval'=>true,
            'unit_resolved'=>true,'item_resolved'=>true,'append_only'=>true,
        ];
        $source = ['mass_qty'=>'18.000','unit'=>'t'];
        $check = static fn(string $posting) => RoutePolicy::project($route, 'apply',
            ['posting_type'=>$posting]+$context, $route['fields'], $source);
        self::assertSame($source, $check('evidence')['source']);
        self::rejected(fn() => $check('append'));
        self::rejected(fn() => $check('compensate'));
    }

    public function testHandoffCannotSendOtherDesignDataOrGrantCollectionAuthority(): void
    {
        $spec = ['load_ref'=>['origin'=>'source','class'=>'consignment']];
        $route = self::entry('C005', $spec);
        $wide = self::entry('C005', $spec + ['piece_count'=>['origin'=>'source','class'=>'count','min'=>0,'max'=>12]]);
        $ctx = self::context($wide, 'apply') + ['handoff_only'=>true,'local_contact_resolved'=>true];
        $check = static fn(array $r, array $context = [], array $extra = []) =>
            RoutePolicy::project($r, 'apply', $context+$ctx, $r['fields'], ['load_ref'=>'00033']+$extra);
        self::assertSame('00033', $check($route)['source']['load_ref']);
        self::rejected(fn() => $check($route, ['handoff_only'=>false]));
        self::rejected(fn() => $check($route, ['local_contact_resolved'=>false]));
        self::rejected(fn() => $check($wide, [], ['piece_count'=>9]));
        self::rejected(fn() => $check($route, [], ['price_minor'=>912]));
        self::rejected(fn() => $check($route, [], ['access_code'=>'secret']));
    }

    public function testDeliveryWindowCanBelongToTheDestinationOnly(): void
    {
        $route = self::entry('C005', [
            'load_ref'=>['origin'=>'source','class'=>'consignment'],
            'window_at'=>['origin'=>'local','class'=>'instant'],
        ]);
        $ctx = self::context($route, 'review') + ['handoff_only'=>true,'local_revisions'=>['window_at'=>9]];
        $source = ['load_ref'=>'0008'];
        $local = ['window_at'=>['value'=>['value'=>'2026-08-01T08:00:00+10:00','zone'=>'Australia/Sydney'],
            'authority'=>'b','revision'=>9]];
        $result = RoutePolicy::project($route, 'review', $ctx, $route['fields'], $source, $local);
        self::assertSame($source, $result['source']);
        self::assertSame('2026-07-31T22:00:00.000000Z', $result['local']['window_at']['value']['utc']);
        self::rejected(fn() => FieldContract::project(['policies'=>['standard']]+$route, $route['fields'], $source, $local));
        self::rejected(fn() => RoutePolicy::authorizeRead($route, 'review', $ctx, ['load_ref']));
        self::rejected(fn() => RoutePolicy::authorizeRead($route, 'review',
            ['permitted_fields'=>['window_at']]+$ctx, $route['fields']));
    }

    public function testWorkforceAndAggregateGuardsAreEnforcedOnEveryRead(): void
    {
        $route = self::entry('C292', ['unavailable_flag'=>['origin'=>'source','class'=>'availability']]);
        $context = self::context($route, 'review') + self::privacy() + ['schedule_only'=>true,'published'=>true];
        $check = static fn(array $change = [], array $extra = []) =>
            RoutePolicy::project($route, 'review', $change+$context, $route['fields'], ['unavailable_flag'=>true]+$extra);
        self::assertTrue($check()['source']['unavailable_flag']);
        self::rejected(fn() => $check(['published'=>false]));
        self::rejected(fn() => $check(['schedule_only'=>false]));
        self::rejected(fn() => $check([], ['reason'=>'secret']));
        $aggregate = self::entry('C242', ['portions_count'=>['origin'=>'source','class'=>'aggregate','min'=>0,'max'=>100]]);
        $ctx = self::context($aggregate, 'review') + self::privacy();
        self::rejected(fn() => RoutePolicy::project($aggregate, 'review', $ctx, $aggregate['fields'], ['portions_count'=>1]));
    }

    public function testRejectionCannotCarryArbitraryFreeText(): void
    {
        $route = self::entry('C156', ['asset_ref'=>['origin'=>'source','class'=>'asset']]);
        $context = self::context($route, 'reject');
        self::rejected(fn() => RoutePolicy::authorizeRead($route, 'reject', $context));
        self::rejected(fn() => RoutePolicy::authorizeRead($route, 'reject', ['reason'=>'a private note']+$context));
        RoutePolicy::authorizeRead($route, 'reject', ['reason'=>'duplicate']+$context);
    }
}
