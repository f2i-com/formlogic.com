<?php
declare(strict_types=1);
namespace FormLogic\Tests\Unit;

use FormLogic\Services\Suites\{SuiteCatalogue,SuiteMetrics};
use PDO;
use PHPUnit\Framework\TestCase;

final class SuiteMetricsTest extends TestCase
{
    public function testEveryCoreMetricCompilesUsingVerifiedColumnsWithoutDemoRows(): void
    {
        $suites = array_column(SuiteCatalogue::release()['suites'],null,'id');
        self::assertCount(25,SuiteMetrics::definitions());
        foreach (SuiteMetrics::definitions() as $sid=>$definitions) {
            self::assertCount(3,$definitions);
            foreach ($definitions as $i=>$d) {
                $app = sprintf('FL-%03d',$d[0]);
                self::assertContains($app,$suites[$sid]['core']['apps']);
                $schema = json_decode(file_get_contents(dirname(__DIR__,4)."/docs/connections/schemas/$app.json"),true,64,JSON_THROW_ON_ERROR);
                self::assertSame('verified',$schema['status']);
                $db = new PDO('sqlite::memory:');
                foreach ($schema['tables'] as $name=>$info) {
                    $columns = [];
                    foreach ($info['columns'] as $field=>$type) {
                        self::assertMatchesRegularExpression('/^\w+$/D',$field);
                        $columns[] = '"'.$field.'" '.($type==='INTEGER'?'INTEGER':'TEXT');
                    }
                    self::assertMatchesRegularExpression('/^\w+$/D',$name);
                    $db->exec("CREATE TABLE \"$name\" (".implode(',',$columns).')');
                }
                $sql = SuiteMetrics::query($sid,$i);
                $db->exec("INSERT INTO \"$d[1]\"(is_demo) VALUES (1)");
                $db->exec('PRAGMA query_only=ON');
                $empty = $db->query($sql)->fetchColumn();
                self::assertTrue($empty === null || $empty===false,"$sid $i must omit the sample");
            }
        }
    }

    public function testCountsSeparateNoDataFromARealZero(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE actions(status TEXT,is_demo INT)');
        $query = SuiteMetrics::query('S12',0);
        self::assertNull($db->query($query)->fetchColumn());
        $db->exec("INSERT INTO actions VALUES('resolved',0),('open',1)");
        self::assertSame(0,$db->query($query)->fetchColumn());
        $db->exec("INSERT INTO actions VALUES('blocked',0),('in_progress',0),('open',0)");
        self::assertSame(3,$db->query($query)->fetchColumn());
    }
}
