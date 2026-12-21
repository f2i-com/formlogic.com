<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Services\Workspace\{FieldContract, PolicyFailure};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FieldContractTest extends TestCase
{
    private static function contract(array $spec): array
    {
        return ['fields'=>['x'], 'required'=>['x'], 'field_types'=>['x'=>$spec+['origin'=>'source','class'=>'asset']]];
    }

    private static function denied(callable $f): void
    {
        try {
            $f();
            self::fail('Expected validation failure');
        } catch (PolicyFailure $e) {
            self::assertMatchesRegularExpression('/^[a-z_]+$/D', $e->getMessage());
        }
    }

    public static function values(): iterable
    {
        yield 'serial' => [['type'=>'serial'], '000-19', [19, '', 'unreviewed comment', 'x@example.test', "code\n", str_repeat('a',129)]];
        yield 'code' => [['type'=>'code','values'=>['0007','ACTIVE']], '0007', [7, '7','active', true]];
        yield 'flag' => [['type'=>'flag'], false, [0,1,'false','true',[],null]];
        yield 'bounded' => [['type'=>'integer','min'=>-2,'max'=>200], -2, [-3,201,1.0,true,'1', PHP_INT_MAX]];
        yield 'local date' => [['type'=>'date'], '2028-02-29', ['2027-02-29','0000-01-01','2027-1-01','01/01/2027','2027-04-31']];
        yield 'exact' => [
            ['type'=>'decimal','scale'=>3,'unit'=>'kg'],
            ['value'=>'18.000','unit'=>'kg'],
            [
                18, '18.000', ['value'=>18.0,'unit'=>'kg'], ['value'=>'18.000','unit'=>'L'],
                ['value'=>'18.000','unit'=>'kg','price'=>20], ['value'=>'18.0001','unit'=>'kg'],
                ['value'=>'1e3','unit'=>'kg'], ['value'=>'-0.00','unit'=>'kg'], ['value'=>'018','unit'=>'kg'],
            ],
        ];
        yield 'money' => [
            ['type'=>'amount_minor','currency'=>'AUD','scale'=>2],
            ['minor'=>12345,'currency'=>'AUD','scale'=>2],
            [
                ['minor'=>12345,'currency'=>'USD','scale'=>2], ['minor'=>12345.0,'currency'=>'AUD','scale'=>2],
                ['minor'=>'12345','currency'=>'AUD','scale'=>2], ['minor'=>12345,'currency'=>'AUD','scale'=>0],
                ['minor'=>12345,'currency'=>'AUD','scale'=>2,'account'=>'secret'], ['minor'=>12345,'scale'=>2],
            ],
        ];
    }

    #[DataProvider('values')]
    public function testTypedValuesPreserveExactRepresentation(array $spec, mixed $value, array $invalid): void
    {
        $run = fn($x) => FieldContract::project(self::contract($spec), ['x'], ['x'=>$x]);
        self::assertSame(['source'=>['x'=>$value],'local'=>[]], $run($value));
        foreach ($invalid as $v) {
            self::denied(fn() => $run($v));
        }
    }

    public function testMalformedDefinitionsFailClosed(): void
    {
        foreach ([
            ['type'=>'free_text'], ['type'=>'boolean'], ['type'=>'integer','min'=>0],
            ['type'=>'integer','min'=>10,'max'=>0], ['type'=>'integer','min'=>0,'max'=>PHP_INT_MAX],
            ['type'=>'decimal','unit'=>'kg','scale'=>-1], ['type'=>'code','values'=>['ok','ok']],
            ['type'=>'code','values'=>['ok',[]]], ['type'=>'flag','default'=>true],
            ['type'=>'amount_minor','currency'=>'USD','scale'=>0], ['type'=>'minor','currency'=>'ZZZ','scale'=>2],
            ['type'=>'flag','origin'=>'local'], ['type'=>'reference','origin'=>'guest'],
        ] as $spec) {
            self::denied(fn() => FieldContract::project(self::contract($spec), ['x'], ['x'=>true]));
        }
    }

    public function testIntervalsUseUtcAcrossBothClockChanges(): void
    {
        $spec = ['type'=>'instant','class'=>'window','origin'=>'source'];
        $keys = ['start_at','end_at'];
        $route = ['fields'=>$keys,'required'=>$keys,'field_types'=>array_fill_keys($keys, $spec)];
        $project = static function (string $start, string $end, string $zone = 'Australia/Sydney') use ($route, $keys): array {
            return FieldContract::project($route, $keys, [
                'start_at'=>['value'=>$start,'zone'=>$zone],
                'end_at'=>['value'=>$end,'zone'=>$zone],
            ])['source'];
        };
        $fall = $project('2026-04-05T02:55:00+11:00', '2026-04-05T02:05:00+10:00');
        self::assertSame('2026-04-04T15:55:00.000000Z', $fall['start_at']['utc']);
        self::assertSame('2026-04-04T16:05:00.000000Z', $fall['end_at']['utc']);
        self::assertSame('Australia/Sydney', $fall['start_at']['zone']);
        $spring = $project('2026-10-04T01:59:59.9+10:00', '2026-10-04T03:00:00+11:00');
        self::assertSame('2026-10-03T15:59:59.900000Z', $spring['start_at']['utc']);
        self::assertSame('2026-10-03T16:00:00.000000Z', $spring['end_at']['utc']);
        self::assertSame('2026-06-15T14:15:00.000000Z',
            $project('2026-06-15T23:45:00+10:00','2026-06-16T00:15:00+10:00')['end_at']['utc']);
        foreach ([
            '2026-10-04T02:10:00+10:00', '2026-10-04T02:10:00+11:00',
            '2026-10-04T03:10:00+10:00', '2026-10-04T03:10:00', '2026-09-31T03:00:00+10:00',
            '2026-10-04T03:00:00+11:00', '2026-10-04T03:01:00+11:00', '2026-10-03T24:00:00+10:00',
        ] as $invalid) {
            self::denied(fn() => $project($invalid, '2026-10-04T03:00:00+11:00'));
        }
        self::denied(fn() => $project('2026-06-15T13:45:00Z','2026-06-15T14:00:00Z', 'Not/A_Zone'));
        self::denied(fn() => $project('2026-04-05T02:05:00+10:00', '2026-04-05T02:55:00+11:00'));
    }

    public function testDateRangeAndRequiredSelection(): void
    {
        $spec = ['type'=>'date','origin'=>'source','class'=>'date'];
        $route = ['fields'=>['start_date','end_date'],'required'=>[],
            'field_types'=>['start_date'=>$spec,'end_date'=>$spec]];
        self::denied(fn() => FieldContract::project($route, [], []));
        self::denied(fn() => FieldContract::project($route, ['start_date'], ['start_date'=>'2026-10-01']));
        self::denied(fn() => FieldContract::project($route, $route['fields'],
            ['start_date'=>'2026-10-02','end_date'=>'2026-10-01']));
        self::assertSame('2026-10-02', FieldContract::project($route, $route['fields'],
            ['start_date'=>'2026-10-01','end_date'=>'2026-10-02'])['source']['end_date']);
    }

    public function testWireCompanionsAndUnreviewedOverrides(): void
    {
        $design = json_decode(file_get_contents(dirname(__DIR__, 4).'/docs/connections/design/connections.json'),
            true, 64, JSON_THROW_ON_ERROR);
        $entry = array_column($design['connections'], null, 'id')['C301'];
        $dictionary = $design['field_types'];
        $bindings = [
            'pack_qty'=>['class'=>'quantity','origin'=>'source','unit'=>'kg','scale'=>3],
            'price_minor'=>['class'=>'amount','origin'=>'source','currency'=>'AUD','scale'=>2],
            'unit'=>['class'=>'unit','origin'=>'source','values'=>['kg','L']],
            'currency'=>['class'=>'currency','origin'=>'source','values'=>['AUD','USD']],
        ];
        $compile = fn(array $row = [], array $binding = [], array $types = []) =>
            FieldContract::fromDesign($row+$entry, $types+$dictionary, $binding+$bindings, ['pack_qty','price_minor']);
        $route = $compile();
        $values = ['pack_qty'=>'3.700','price_minor'=>758,'currency'=>'AUD','unit'=>'kg'];
        $project = static fn($payload) => FieldContract::project($route, array_keys($payload), $payload)['source'];
        self::assertSame($values, $project($values));
        foreach (['unit','currency'] as $key) {
            self::denied(fn() => $project(array_diff_key($values, [$key=>true])));
        }
        foreach ([['pack_qty'=>3.7],['price_minor'=>758.0],['currency'=>'USD'],['unit'=>'L']] as $change) {
            self::denied(fn() => $project($change+$values));
        }
        self::denied(fn() => $compile(['enabled'=>true]));
        self::denied(fn() => $compile(['policies'=>['standard']]));
        self::denied(fn() => $compile(['mode'=>'Future']));
        self::denied(fn() => $compile(['policies'=>['finance','unknown']]));
        self::denied(fn() => $compile([], ['pack_qty'=>['type'=>'integer']+$bindings['pack_qty']]));
        self::denied(fn() => $compile([], [], ['unit'=>'text']));
        self::denied(fn() => $compile([], [], ['currency'=>'unreviewed']));
        self::denied(fn() => $compile([], ['unit'=>['values'=>['boxes']]+$bindings['unit']]));
    }
}
