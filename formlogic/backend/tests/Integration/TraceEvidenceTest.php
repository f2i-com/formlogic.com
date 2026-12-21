<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\TraceEvidence;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';
require_once __DIR__.'/SyntheticGuestRows.php';

final class TraceEvidenceTest extends TestCase
{
    use SpecialistFixture, SyntheticGuestRows;

    public static function cases(): iterable
    {
        $day='2026-10-01';
        $stamp=$day.'T09:00:00Z';
        $weight=['gross_weight_grams'=>150000,'tare_weight_grams'=>1000,'net_weight_grams'=>149000];
        $wine=['gross_weight_kg'=>2000,'tare_weight_kg'=>500,'net_weight_kg'=>1500];
        $cases=[
            'C110'=>['g',[
                'lots'=>['initial_green_grams'=>10000,'status'=>'active'],
                'roasts'=>['lot_id'=>'1','status'=>'packing','green_input_grams'=>10000,'expected_output_grams'=>9000,'roasted_output_grams'=>9000],
                'bags'=>['quantity_packed'=>36,'bag_weight_grams'=>250,'total_grams'=>9000,'status'=>'packed'],
            ],['quantity'=>'9000'],"UPDATE roasts SET roasted_output_grams=8999"],
            'C115'=>['g',[
                'harvests'=>['status'=>'closed'],
                'contents'=>['available_qty'=>400,'standard_qty'=>400,'unit_label'=>'g','unit_grams'=>1,'created_at'=>$stamp,'updated_at'=>$stamp],
                'boxes'=>['fulfilment_status'=>'collected_by_subscriber','size_tier'=>'standard','packed_weight_grams'=>400,
                    'donated_at'=>'','collected_at'=>$stamp,'substitution_notes'=>'','created_at'=>$stamp],
            ],['quantity'=>'400'],"UPDATE boxes SET substitution_notes='PRIVATE'"],
            'C144'=>['g',[
                'grades'=>['category'=>'packed'],'receipt_grades'=>['status'=>'active','weight_g'=>290000],
                'receipts'=>['gross_weight_g'=>300000,'tare_weight_g'=>10000,'net_weight_g'=>290000,'status'=>'active'],
                'picks'=>['pick_date'=>$day,'status'=>'received'],
            ],['weight_qty'=>'290000','harvest_date'=>$day],"UPDATE receipt_grades SET weight_g=289999"],
            'C147'=>['g',[
                'batches'=>['primary_site_id'=>'1','extracted_weight_g'=>7500,'jar_size_g'=>500,'jars_filled'=>15,
                    'status'=>'released','released_date'=>$day,'extraction_date'=>$day],
                'harvests'=>['status'=>'extracted','batch_id'=>'1','site_id'=>'1','net_honey_weight_g'=>8000,'gross_weight_g'=>8500],
            ],['weight_qty'=>'7500'],"UPDATE batches SET status='recalled'"],
            'C149'=>['carton',[
                'grades'=>['grade_code'=>'L','updated_at'=>$stamp],'collections'=>['total_collected_eggs'=>25,'status'=>'reconciled'],
                'cartons'=>['created_at'=>$stamp,'status'=>'packed','pack_size'=>12,'eggs_submitted'=>25,'cartons_packed'=>2,'loose_eggs_remainder'=>1,'packed_date'=>$day],
            ],['grade_code'=>'L','carton_count'=>2,'packed_date'=>$day],"UPDATE cartons SET status='voided'"],
            'C150'=>['kg',[
                'loads'=>$wine+['active_weight_id'=>'1','block_id'=>'1','status'=>'posted','quality_grade'=>'A','posted_at'=>$day],
                'weights'=>$wine+['reading_status'=>'active','is_flagged'=>0],
            ],['weight_qty'=>'1500'],"UPDATE weights SET is_flagged=1"],
            'C173'=>['kg',[
                'grades'=>['grade_code'=>'AL'],
                'receipts'=>['status'=>'issued','grade_code_snapshot'=>'AL','gross_kg'=>36,'tare_kg'=>10,'deduction_kg'=>2,
                    'net_kg'=>24,'statement_issued_at'=>$stamp,'supplier_name_snapshot'=>'PRIVATE'],
            ],['weight_qty'=>'24'],"UPDATE receipts SET status='cancelled'"],
            'C369'=>['g',[
                'runs'=>['status'=>'reconciled'],
                'bales'=>$weight+['closed_run_id'=>'1','status'=>'closed'],
                'bale_fills'=>['added_weight_grams'=>50000,'status'=>'recorded'],
                'dispatches'=>$weight+['contributing_shifts'=>2,'status'=>'dispatched'],
            ],['weight_qty'=>'149000'],"UPDATE dispatches SET status='voided'"],
            'C378'=>['g',[
                'batches'=>['stage'=>'ready','ready_date'=>$day,'finished_output_grams'=>7000],
                'batch_events'=>['event_type'=>'harvested','event_date'=>$day,'delta_grams'=>7000],
                'deposits'=>['weight_grams'=>10000,'original_weight_grams'=>10000],
                'allocations'=>['allocation_type'=>'deposit_intake','deposit_id'=>'1','member_id'=>'1','weight_grams'=>10000,'original_weight_grams'=>10000],
            ],['weight_qty'=>'7000'],"UPDATE allocations SET is_voided=1"],
            'C075'=>['pane',[],[],''],
            'C114'=>['each',[
                'products'=>['sku'=>'P01','unit'=>'each','status'=>'active'],'markets'=>['status'=>'planned'],
                'loads'=>['sku_snapshot'=>'P01','unit_snapshot'=>'each','loaded_qty'=>40,'returned_to_store_qty'=>0,'donated_or_sampled_qty'=>0,'wasted_qty'=>0],
            ],['quantity'=>'40'],"UPDATE loads SET returned_to_store_qty=5"],
            'C324'=>['crate',[
                'dockets'=>['status'=>'reconciled','docket_type'=>'exchange','reconciled_at'=>$stamp],
                'movements'=>['issued_qty'=>20,'returned_good_qty'=>14,'returned_unusable_qty'=>0,'written_off_qty'=>0,
                    'net_delta'=>6,'depot_good_delta'=>-6,'depot_unusable_delta'=>0,'is_reversal'=>0,'unit_label'=>'crate'],
                'containers'=>['status'=>'active','unit_label'=>'crate'],
            ],['quantity'=>'6'],"UPDATE movements SET is_reversal=1"],
            'C364'=>['bin',[
                'bins'=>['status'=>'allocated','current_block_id'=>'1','current_crew_id'=>'1'],
                'blocks'=>['status'=>'active'],'picks'=>['status'=>'picked'],
            ],['quantity'=>'1'],"UPDATE picks SET status='received'"],
        ];
        foreach ($cases as $id=>$case) yield $id=>[$id,...$case];
    }

    private function snapshotTables(string $app,array $tables): string
    {
        return $this->native->withDatabase($app,static function (PDO $db) use ($tables) {
            $data=[];
            foreach ($tables as $table) {
                self::assertMatchesRegularExpression('/^[a-z_]+$/D',$table);
                $data[$table]=$db->query("SELECT * FROM $table ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
            }
            return hash('sha256',serialize($data));
        },true);
    }

    #[DataProvider('cases')]
    public function testTrace(string $id,string $unit,array $rows,array $expected,string $invalidate): void
    {
        [$a,$b,$c]=$this->pair($id);
        $c+=['record'=>'1','version'=>1,'unit'=>$unit,'item_resolved'=>true,'unit_resolved'=>true,
            'period_open'=>true,'duplicates_checked'=>true,'approved_codes'=>['grade_code'=>['L']]];
        $reader=new TraceEvidence($this->native);
        $read=static fn(array $ctx,string $op='propose')=>$reader->read($id,$op,$ctx,$ctx['permitted_fields']);
        $this->denied('not_permitted',fn()=>$read(['grants_current'=>false]+$c));
        $this->denied('not_permitted',fn()=>$read(['period_open'=>false]+$c));
        $this->denied('operation_not_permitted',fn()=>$read($c,'apply'));
        if ($id==='C075') {
            $this->denied('van_route_unavailable',fn()=>$read($c));
            return;
        }
        $this->populate($a,$rows);
        if ($id==='C147') {
            $this->seed($a,"INSERT INTO apiaries(id,site_code,name,created_at,updated_at) VALUES ('2','NEW','Relocated','t','t')");
            $this->seed($a,"UPDATE hives SET current_site_id='2'");
        }
        if ($id==='C369') {
            // One bale started on an earlier shift, closed by the second run and dispatched once.
            $this->seed($a,"INSERT INTO runs(id,run_code,shift_date,mob_name,status,created_at,updated_at)
                VALUES('2','EARLY','2026-09-30','First','reconciled','t','t')");
            $this->seed($a,"UPDATE bales SET opened_run_id='2'");
            $this->seed($a,"INSERT INTO bale_fills(id,bale_id,run_id,fill_date,added_weight_grams,created_at)
                VALUES('2','1','2','2026-09-30',100000,'t')");
        }
        if ($id==='C324') {
            $this->populate($b,['bins'=>['status'=>'active','zone'=>'reserve']]);
            $c['local']['bin_ref']=['value'=>'1','revision'=>1,'authority'=>$b];
            $c['local_revisions']['bin_ref']=1;
        }
        $keys=$c['permitted_fields'];
        foreach ($keys as $key) {
            if (isset($c['local'][$key])) continue;
            if (str_ends_with($key,'_ref')) {
                $this->bind($c,$key,$key.':1');
                $expected[$key]=$c['alias_bindings'][$key]['value'];
            }
        }
        if (in_array('unit',$keys,true)) $expected['unit']=$unit;
        $tables=$c['destination_pack']==='FL-094'?['runs','lots','outputs','inputs','shipments','shipment_lines']:['bins','orders','transfers','balances','picks'];
        $before=$this->snapshotTables($b,$tables);
        $initial=$this->snapshotTables($a,array_keys($rows));
        $out=$read($c);
        self::assertEquals($expected,$out);
        self::assertSame(array_values(array_diff($keys,array_keys($c['local']??[]))),array_keys($out));
        foreach ($expected as $key=>$expectedValue) self::assertSame($expectedValue,$out[$key]);
        self::assertSame($out,$read(['grants'=>['ledger','review'],'actor'=>'receiver']+$c,'review'));
        self::assertStringNotContainsString('PRIVATE',json_encode($out,JSON_THROW_ON_ERROR));
        $this->denied('stale_record',fn()=>$read(['version'=>2]+$c));
        $this->denied('unit_mismatch',fn()=>$read(['unit'=>'wrong']+$c));
        $this->denied('missing_mapping',fn()=>$read(['alias_bindings'=>[]]+$c));
        $revoked=$c;
        $revoked['alias_bindings'][$keys[0]]['expires_at']=time()-5;
        $this->denied('missing_mapping',fn()=>$read($revoked));
        if ($id==='C324') $this->denied('missing_mapping',fn()=>$read(['local_revisions'=>[]]+$c));
        self::assertSame($initial,$this->snapshotTables($a,array_keys($rows)));
        if ($id==='C173') {
            $this->seed($a,"UPDATE grades SET current_buy_price_cents_per_kg=9999");
            self::assertSame($out,$read($c));
        }
        if ($id==='C149') {
            $this->denied('invalid_field',fn()=>$read(['approved_codes'=>['grade_code'=>['OTHER']]]+$c));
            $this->seed($a,"UPDATE grades SET updated_at='2026-10-10T12:00:00Z'");
            $this->denied('stale_record',fn()=>$read($c));
            $this->seed($a,"UPDATE grades SET updated_at='2026-10-01T09:00:00Z'");
        }
        $this->seed($a,$invalidate);
        $this->denied('stale_record',fn()=>$read($c));
        self::assertSame($before,$this->snapshotTables($b,$tables));
    }
}
