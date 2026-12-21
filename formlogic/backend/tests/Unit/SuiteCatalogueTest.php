<?php
declare(strict_types=1);
namespace FormLogic\Tests\Unit;

use FormLogic\Database\WorkspaceSchema;
use FormLogic\Services\Suites\{SuiteCatalogue as Catalogue, SuiteFailure};
use PHPUnit\Framework\TestCase;

final class SuiteCatalogueTest extends TestCase
{
    public function testMiningAndCustomStarts(): void
    {
        $core = Catalogue::select(['S12']);
        self::assertSame(['FL-111','FL-113','FL-116','FL-117','FL-243'], array_keys($core['apps']));
        self::assertCount(9,$core['routes']);
        $both = Catalogue::select(['S12-M01','S12']);
        self::assertCount(2,$both['groups']);
        self::assertCount(14,$both['routes']);
        self::assertSame($core['groups'][0], $both['groups'][0]);
        $bridged = Catalogue::select(['S12','S12-M01','S12-M05']);
        self::assertCount(1,$bridged['groups']);
        self::assertSame(['S12-M01','S12-M05'], $bridged['routes']['C170']['requested_by']);
        self::assertSame(['S02','S25'], Catalogue::select(['S25','S02'])['routes']['C294']['requested_by']);
        $custom = Catalogue::select(['S12'],['FL-243']);
        self::assertSame(['C153','C154','C155'],$custom['removed']);
        self::assertCount(6,$custom['routes']);
        self::assertSame(['FL-047','FL-048','FL-231'],array_keys(Catalogue::select(['S05-M05'])['apps']));
        self::assertSame(['FL-150','FL-241'],array_keys(Catalogue::select(['S15-M06'])['apps']));
        foreach (['S26','G12','X001','FL-243','C001','mining','',1] as $key) {
            try { Catalogue::select([$key]); self::fail('Invalid preset'); }
            catch (SuiteFailure $e) { self::assertSame(422,$e->getCode()); }
        }
    }

    public function testAllSingletonsAndPairsMatchIndependentCompiler(): void
    {
        $release = Catalogue::release();
        $ids = [];
        foreach ($release['suites'] as $slug=>$s) {
            self::assertSame($slug, Catalogue::select([$s['id']])['slug']);
            self::assertCount(3,$s['tiles']);
            $ids = [...$ids,$s['id'],...array_column($s['options'],'id')];
        }
        self::assertCount(200,$ids);
        sort($ids);
        $all = Catalogue::select($ids);
        self::assertCount(250,$all['apps']);
        self::assertCount(450,$all['routes']);
        self::assertSame(479,array_sum(array_map('count',array_column($all['routes'],'requested_by'))));
        foreach ($release['routes'] as $r) self::assertFalse($r['enabled']);
        $digest = hash_init('sha256');
        foreach ($ids as $i=>$a) {
            foreach (array_slice($ids,$i) as $b) {
                $p = Catalogue::select([$b,$a,$a]);
                self::assertArrayHasKey($p['home'],$p['apps']);
                hash_update($digest,json_encode([$a,$b,array_keys($p['apps']),array_keys($p['routes'])])."\n");
            }
        }
        self::assertSame($release['selectionsDigest'],hash_final($digest));
    }

    public function testAdditiveUpgradePreservesOldRowsAndCanBeRepeated(): void
    {
        $db = new \PDO('sqlite::memory:');
        $db->exec('PRAGMA foreign_keys = ON');
        foreach (WorkspaceSchema::tables() as $name=>$schema) $db->exec("CREATE TABLE $name ($schema)");
        $db->exec("INSERT INTO workspace_businesses VALUES('biz','owner','Site',1)");
        WorkspaceSchema::ensure($db);
        WorkspaceSchema::ensure($db);
        self::assertSame('Site',$db->query('SELECT label FROM workspace_businesses')->fetchColumn());
        self::assertSame(0,$db->query('SELECT COUNT(*) FROM suite_jobs')->fetchColumn());
    }
}
