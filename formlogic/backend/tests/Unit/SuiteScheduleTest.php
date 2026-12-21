<?php
declare(strict_types=1);
namespace FormLogic\Tests\Unit;

use FormLogic\Services\Suites\{SuiteCatalogue,SuiteReadiness,SuiteSchedule};
use PHPUnit\Framework\TestCase;
use PDO;

final class SuiteScheduleTest extends TestCase
{
    public function testAllScheduleSourcesResolveToVerifiedGuestColumns(): void
    {
        $suites=array_column(SuiteCatalogue::release()['suites'],null,'id');
        self::assertEqualsCanonicalizing(array_keys($suites),array_keys(SuiteSchedule::SOURCES));
        foreach (SuiteSchedule::SOURCES as $id=>$sources) {
            foreach ($sources as $i=>[$number,$table,$date,$filter,$label]) {
                $code=sprintf('FL-%03d',$number);
                self::assertContains($code,$suites[$id]['core']['apps']);
                $schema=json_decode(file_get_contents(dirname(__DIR__,4)."/docs/connections/schemas/$code.json"),true,64,JSON_THROW_ON_ERROR);
                self::assertSame('verified',$schema['status']);
                $columns=array_keys($schema['tables'][$table]['columns']);
                self::assertContains($date,$columns);
                self::assertContains('is_demo',$columns);
                self::assertNotEmpty($label);
                $db=new PDO('sqlite::memory:');
                $db->exec("CREATE TABLE $table (".implode(',',array_map(static fn($k)=>'"'.$k.'" TEXT',$columns)).')');
                self::assertSame([],SuiteSchedule::days($db,$id,$i));
            }
        }
    }

    public function testFreeBarberTimeDoesNotCancelChairBlockOrDiscloseClientData(): void
    {
        $db=new PDO('sqlite::memory:');
        $db->exec("CREATE TABLE appointments(service_date,status,is_demo,customer_name);
            CREATE TABLE blocks(block_date,status,is_demo,renter_id);
            INSERT INTO appointments VALUES (date('now'),'cancelled',0,'private'),(date('now'),'scheduled',1,'demo');
            INSERT INTO blocks VALUES (date('now','+1 day'),'booked',0,'private'),
                (date('now','-1 day'),'booked',0,'past'),(date('now'),'released',0,'old'),
                (date('now','+91 days'),'booked',0,'future')");
        self::assertSame([],SuiteSchedule::days($db,'S16',0));
        $tomorrow=$db->query("SELECT date('now','+1 day')")->fetchColumn();
        self::assertSame([['day'=>$tomorrow,'total'=>1]],SuiteSchedule::days($db,'S16',1));
        self::assertSame(1,$db->query('PRAGMA query_only')->fetchColumn());
    }

    public function testGatesAndVersionFailuresHaveDifferentRemedies(): void
    {
        $pair=['source'=>'1.0.0','destination'=>'1.0.0'];
        $route=['requiredVersions'=>$pair,'reason'=>'suite_delivery_paused','workflow'=>'review'];
        $paused=SuiteReadiness::describe('C203',$route,$pair,true);
        self::assertTrue($paused['releaseMatch']);
        self::assertSame('Send for review',$paused['operation']);
        self::assertSame('unconfirmed',$paused['grantStatus']);
        self::assertStringContainsString('paused',$paused['remedy']);
        $changed=SuiteReadiness::describe('C203',$route,['source'=>'1.0.1']+$pair,true);
        self::assertFalse($changed['releaseMatch']);
        self::assertStringContainsString('upgrade',$changed['remedy']);
    }
}
