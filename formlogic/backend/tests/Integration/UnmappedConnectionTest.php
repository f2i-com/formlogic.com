<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\{AuthorityLookup,FactoryReader,MiningContract};
use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';

/** Preserve the explicit boundary until the missing authority is supplied in a reviewed pack. */
final class UnmappedConnectionTest extends TestCase
{
    use SpecialistFixture;

    private function columns(string $installation,string $table): array
    {
        return $this->native->withDatabase($installation,static function(PDO $db) use ($table) {
            $q=$db->prepare('SELECT name FROM pragma_table_info(?)');
            $q->execute([$table]);
            return $q->fetchAll(PDO::FETCH_COLUMN);
        },true);
    }

    public function testC356ElapsedLogsCannotIssuePayrollTime(): void
    {
        [$source,$receiver,$context]=$this->pair('C356');
        $columns=$this->columns($source,'work_logs');
        self::assertContains('minutes_spent',$columns);
        self::assertContains('operator_name',$columns);
        self::assertNotContains('staff_id',$columns);
        $needed=$this->columns($receiver,'entries');
        self::assertContains('staff_id',$needed);
        self::assertContains('hours_hundredths',$needed);
        self::assertContains('work_date',$needed);
        self::assertArrayNotHasKey('C356',MiningContract::recipes());
        $this->denied('unknown_contract',fn()=>(new FactoryReader($this->native))
            ->read('C356','propose',$context,$context['permitted_fields']));
        self::assertSame(0,$this->native->withDatabase($receiver,
            static fn(PDO $db)=>(int)$db->query('SELECT COUNT(*) FROM entries WHERE is_demo=0')->fetchColumn(),true));
    }

    public function testC435UatApprovalDoesNotAuthoriseAnImportSchema(): void
    {
        [$source,$receiver]=$this->pair('C435');
        $columns=$this->columns($source,'scenarios');
        self::assertContains('acceptance_criteria_ref',$columns);
        self::assertNotContains('approved_schema_id',$columns);
        self::assertNotContains('approved_schema_version',$columns);
        self::assertContains('target_column_id',$this->columns($receiver,'mappings'));
        self::assertFalse(AuthorityLookup::supports('C435'));
        $this->denied('unknown_contract',fn()=>MiningContract::recipe('C435'));
        self::assertSame(0,$this->native->withDatabase($receiver,
            static fn(PDO $db)=>(int)$db->query('SELECT COUNT(*) FROM mappings WHERE is_demo=0')->fetchColumn(),true));
    }
}
