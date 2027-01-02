<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Database\WorkspaceSchema;
use FormLogic\Services\Workspace\{MiningAdapter, MiningContract, PolicyFailure, ReviewedApps, StockTransfer};
use PDO;
use PHPUnit\Framework\TestCase;

final class MiningContractTest extends TestCase
{
    public function testExtensionCannotWidenOrChangeTheReviewedContract(): void
    {
        $manifest = MiningContract::manifest();
        self::assertTrue(MiningContract::accepts(array_reverse($manifest,true)));
        $guest = ['id'=>$manifest['apps']['shift'],'version'=>ReviewedApps::VERSION['FL-111'],
            'backend'=>['runtime'=>'php'],'databases'=>[['schemaVersion'=>ReviewedApps::SCHEMA['FL-111']]]];
        self::assertSame('shift',MiningContract::identity($guest));
        self::assertNull(MiningContract::identity(['version'=>'1.0.0']+$guest));
        self::assertNull(MiningContract::identity(['version'=>'next']+$guest));
        self::assertNull(MiningContract::identity(['id'=>'unknown']+$guest));
        self::assertNull(MiningContract::identity(['databases'=>[['schemaVersion'=>ReviewedApps::SCHEMA['FL-111']+1]]]+$guest));
        $manifest['recipes']['stockpile']['fields'][]='price';
        self::assertNull(MiningContract::identity($guest+['workspace'=>$manifest]));
        $this->expectException(PolicyFailure::class);
        MiningContract::recipe('unreviewed');
    }

    public function testDowntimeIntersectsActualShiftBoundariesAndUnionsOverlaps(): void
    {
        $shifts = [
            ['shift_code'=>'night','start_at'=>'2026-04-05T00:00:00+11:00','end_at'=>'2026-04-05T03:00:00+10:00'],
            ['shift_code'=>'day','start_at'=>'2026-04-05T03:00:00+10:00','end_at'=>'2026-04-05T09:00:00+10:00'],
        ];
        $events = [
            ['start_at'=>'2026-04-05T02:00:00+10:00','end_at'=>'2026-04-05T03:15:00+10:00'],
            ['start_at'=>'2026-04-05T01:45:00+11:00','end_at'=>'2026-04-05T02:30:00+10:00'],
        ];
        self::assertSame(['night'=>135,'day'=>15],MiningAdapter::downtime($events,$shifts));
        self::assertNull(MiningAdapter::downtime($events,[]));
        self::assertNull(MiningAdapter::downtime($events,[$shifts[0],$shifts[0]]));
        self::assertNull(MiningAdapter::downtime([['start_at'=>'invalid','end_at'=>'']],$shifts));
    }

    public function testIntegerKgAndFixedFieldsOnly(): void
    {
        foreach ([null,0,'00018',-1,0.25,PHP_INT_MAX,true] as $invalid) {
            try { MiningAdapter::kilograms($invalid); self::fail('Invalid mass accepted'); }
            catch (PolicyFailure $e) { self::assertSame('invalid_kg',$e->getMessage()); }
        }
        $doc=['docket_number'=>'0001','net_kg'=>18000,'dispatch_date'=>'2026-11-01',
            'reversal_date'=>'2026-11-02','customer_name'=>'private','cost'=>1000];
        $map=['destination'=>['id'=>'00002','holding'=>['id'=>'10002']]];
        self::assertSame(['from_pile_id'=>'00002','to_pile_id'=>'10002','movement_date'=>'2026-11-01',
            'docket_ref'=>'0001','qty_kg'=>18000],StockTransfer::payload($doc,$map,false));
        self::assertSame(['from_pile_id'=>'10002','to_pile_id'=>'00002','movement_date'=>'2026-11-02',
            'docket_ref'=>'REV-0001','qty_kg'=>18000],StockTransfer::payload($doc,$map,true));
    }

    public function testSchemaIsAdditiveAndRetainsHistoryAndUnrelatedFields(): void
    {
        $db=new PDO('sqlite::memory:');
        $db->exec("CREATE TABLE apps (id TEXT, custom TEXT); INSERT INTO apps VALUES ('a','mine')");
        WorkspaceSchema::ensure($db);
        $db->exec("INSERT INTO workspace_businesses VALUES ('001','owner','Site A',1)");
        WorkspaceSchema::ensure($db);
        self::assertSame('001',$db->query('SELECT id FROM workspace_businesses')->fetchColumn());
        self::assertSame('mine',$db->query('SELECT custom FROM apps')->fetchColumn());
    }
}
