<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\FieldServiceEvidence;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';
require_once __DIR__.'/RequestWizardChecks.php';
require_once __DIR__.'/SyntheticGuestRows.php';
require_once __DIR__.'/ReviewDecisions.php';

final class FieldServiceEvidenceTest extends TestCase
{
    use RequestWizardChecks, SpecialistFixture, SyntheticGuestRows, ReviewDecisions;

    public static function cases(): iterable
    {
        $stamp='2026-10-01T09:30:00Z';
        $choice=['choices'=>['status'=>'approved','product_id'=>'1'],'approvals'=>['decision'=>'approved','approved_at'=>$stamp]];
        $cases=[
            'C031'=>['units'=>['status'=>'active','serial_number'=>'000042','model_number'=>'MX01','installed_on'=>'2026-01-01']],
            'C032'=>['warranties'=>['starts_on'=>'2026-01-01','expires_on'=>'2027-12-31'],
                'faults'=>['status'=>'open','reported_on'=>'2026-09-01','fault_code'=>'F01']],
            'C039'=>['allowances'=>['category'=>'Joinery & Benchtops']]+$choice,
            'C040'=>['allowances'=>['category'=>'Tiles & Flooring']]+$choice,
            'C042'=>['issue_items'=>[],'issues'=>['purpose'=>'for_information','status'=>'issued','issued_at'=>$stamp]],
            'C047'=>['packs'=>['status'=>'ready','packed_panels_count'=>3,'total_panels_expected'=>3,'packed_at'=>$stamp]],
            'C053'=>['instruments'=>['instrument_type'=>'total_station','next_calibration_due'=>'2027-03-01','active'=>1]],
            'C059'=>['exceptions'=>['status'=>'open','exception_type'=>'missing']],
            'C063'=>['containers'=>['status'=>'active','unit_label'=>'crate'],'disputes'=>['status'=>'open','claimed_qty_delta'=>-2]],
            'C070'=>['sets'=>['season_type'=>'winter','status'=>'stored','rack_id'=>'1'],'movements'=>['movement_type'=>'relocate','to_rack_id'=>'1','created_at'=>$stamp]],
        ];
        foreach ($cases as $id=>$rows) yield $id=>[$id,$rows];
        foreach (['C006','C008','C010','C011','C012','C013','C017','C025','C027','C043','C046','C051','C052','C056','C068'] as $id) {
            yield $id=>[$id,[]];
        }
    }

    #[DataProvider('cases')]
    public function testEvidence(string $id,array $rows): void
    {
        [$a,$b,$c]=$this->pair($id);
        $c+=['record'=>'1','version'=>1,'handoff_only'=>true,'approved_unit'=>'crate',
            'approved_codes'=>['exception_code'=>['missing'],'fault_code'=>['F01'],'model_code'=>['MX01']],
            'unit'=>'each','item_resolved'=>true,'unit_resolved'=>true,'period_open'=>true,'duplicates_checked'=>true];
        $reader=new FieldServiceEvidence($this->native);
        $read=static fn(array $args)=>$reader->read($id,'propose',$args,$args['permitted_fields']);
        if (!$rows) {
            $this->denied('field_evidence_unavailable',fn()=>$read($c));
            return;
        }
        $this->populate($a,$rows);
        foreach ($c['permitted_fields'] as $key) {
            if (str_ends_with($key,'_ref')) $this->bind($c,$key,$key.':1');
        }
        $this->denied('not_permitted',fn()=>$read(['grants_current'=>false]+$c));
        $this->denied('stale_record',fn()=>$read(['version'=>2]+$c));
        $out=$read($c);
        $this->wizardChecks($id,$a,$b,$out);
        $this->decisions($reader,$id,$c,$out);
        self::assertSame($c['permitted_fields'],array_keys($out));
        if ($id==='C031') self::assertSame('000042',$out['serial_no']);
        if ($id==='C063') self::assertSame('-2',$out['difference_qty']);
        $this->denied('missing_mapping',fn()=>$read(['alias_bindings'=>[]]+$c));
    }
}
