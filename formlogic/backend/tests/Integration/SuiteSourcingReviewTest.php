<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\SourcingInbox;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SuitePeerFixture.php';
require_once __DIR__.'/SourcingRoutesTest.php';

final class SuiteSourcingReviewTest extends TestCase
{
    use SuitePeerFixture;

    public static function cases(): iterable
    {
        foreach (SourcingRoutesTest::cases() as $id=>[$key,$unit,$qty]) {
            if (!isset(SourcingInbox::PLANS[$key])) continue;
            foreach (['acknowledge','decline'] as $op) yield "$id-$op"=>[$key,$unit,$qty,$op];
        }
    }

    #[DataProvider('cases')]
    public function testShortage(string $id,string $unit,int $quantity,string $op): void
    {
        $this->peerCase($id,$op,'SUITES_SOURCING_REVIEW','ledger',
            ['confirmedSourcing'=>true,'confirmedPrivate'=>true,'checkPeriodConfirmed'=>true],
            function(string $a,string $b) use ($id,$unit): callable {
                $this->populate($a,$id);
                $this->row($b,'items','target',['item_code'=>'I01','name'=>'Confidential','base_unit'=>$unit,
                    'reorder_point_qty'=>5,'default_reorder_qty'=>4]);
                return fn(string $target)=>$this->seed($b,'UPDATE items SET version=version+1 WHERE id=?',[$target]);
            },static function(array $facts) use ($quantity,$unit): void {
                self::assertSame($unit,$facts['unit']);
                self::assertSame((string)$quantity,$facts['quantity']??$facts['shortage_qty']);
                self::assertStringNotContainsString('Confidential',json_encode($facts));
            });
    }

    private function row(string $app,string $table,string $id,array $data): void
    {
        $stamp='2026-03-20T01:00:00Z';
        $fields=['id'=>$id]+$data+['created_at'=>$stamp];
        if ($table!=='estimates' || !isset($data['estimate_code'])) $fields['updated_at']=$stamp;
        if (in_array($table,['pieces','piece_incidents'],true)) unset($fields['created_at'],$fields['updated_at']);
        $this->seed($app,"INSERT INTO $table(".implode(',',array_keys($fields)).') VALUES('.
            implode(',',array_fill(0,count($fields),'?')).')',array_values($fields));
    }

    private function populate(string $s,string $route): void
    {
        $name='Confidential';
        $date='2026-03-20';
        if ($route==='C015') {
            $this->row($s,'boxes','1',['box_code'=>'BX1','title'=>$name,'status'=>'missing_pieces']);
            $this->row($s,'pieces','2',['box_id'=>1,'piece_name'=>$name,'qty_unit'=>'pieces','expected_qty'=>5,'missing_qty'=>2]);
            $this->row($s,'piece_incidents','3',['box_id'=>1,'piece_id'=>2,'piece_name'=>$name,'missing_qty'=>3,'resolved_qty'=>1]);
        } elseif ($route==='C221') {
            $this->row($s,'kits','kit',['kit_code'=>'K1','name'=>$name,'status'=>'incomplete']);
            $this->row($s,'kit_components','src',['kit_id'=>'kit','component_code'=>'C01','component_name'=>$name,
                'required_qty'=>4,'present_qty'=>2,'is_required'=>1,'status'=>'missing','unit_label'=>'each']);
            $this->row($s,'exceptions','x',['exception_code'=>'X1','kit_id'=>'kit','kit_component_id'=>'src',
                'exception_date'=>$date,'missing_qty'=>3,'resolved_qty'=>1,'issue_type'=>'missing_required']);
        } elseif ($route==='C226') {
            $this->row($s,'gradings','src',['grading_code'=>'G1','title'=>$name,'grading_date'=>$date,'status'=>'completed',
                'completed_date'=>$date]);
            foreach (['first','next'] as $i=>$rank) {
                $this->row($s,'ranks',$rank,['rank_code'=>'R'.$i,'name'=>$rank,'rank_order'=>$i+1]);
            }
            for ($i=1;$i<=4;$i++) {
                $passed=$i<4;
                $this->row($s,'students','p'.$i,['student_code'=>'S'.$i,'student_name'=>$name,'current_rank_id'=>$passed?'next':'first']);
                $identity=['grading_id'=>'src','student_id'=>'p'.$i,'from_rank_id'=>'first','target_rank_id'=>'next'];
                $this->row($s,'invitations','i'.$i,['invitation_code'=>'I'.$i,'invited_date'=>$date,
                    'belt_size_snapshot'=>'00','status'=>'attended']+$identity);
                $decision=$passed?['outcome'=>'pass','awarded_rank_id'=>'next','awarded_at'=>'2026-03-20T02:00:00Z']
                    :['outcome'=>'conditional_pass'];
                $this->row($s,'decisions','d'.$i,['decision_code'=>'D'.$i,'invitation_id'=>'i'.$i,
                    'decided_date'=>$date]+$identity+$decision);
            }
            $this->row($s,'belt_orders','related',['order_code'=>'B1','grading_id'=>'src','rank_id'=>'next','belt_size'=>'00',
                'quantity'=>3,'status'=>'draft']);
        } elseif ($route==='C390') {
            $this->row($s,'frames','src',['frame_sku'=>'F01','brand'=>$name,'model'=>$name,'stock_qty'=>2,'reorder_level'=>5]);
        } elseif ($route==='C403') {
            $this->row($s,'products','product',['product_code'=>'P01','name'=>$name,'is_bundle'=>0]);
            $this->row($s,'variants','src',['variant_sku'=>'V01','product_id'=>'product','size_label'=>'S','stock_on_hand'=>1]);
            for ($i=1;$i<=3;$i++) {
                $this->row($s,'families','f'.$i,['family_code'=>'F'.$i,'family_name'=>$name,'guardian_name'=>$name]);
                $this->row($s,'pupils','p'.$i,['pupil_code'=>'P'.$i,'family_id'=>'f'.$i,'full_name'=>$name]);
                $this->row($s,'orders','o'.$i,['order_code'=>'O'.$i,'family_id'=>'f'.$i,'order_date'=>$date,'status'=>'partially_backordered']);
                $this->row($s,'lines','l'.$i,['line_code'=>'L'.$i,'order_id'=>'o'.$i,'family_id'=>'f'.$i,
                    'pupil_id'=>'p'.$i,'product_id'=>'product','variant_id'=>'src','size_label'=>'S','quantity'=>2,
                    'backordered_qty'=>2,'allocated_qty'=>0,'line_status'=>'backordered']);
            }
        } elseif ($route==='C443') {
            $this->row($s,'packages','pkg',['package_code'=>'P1','package_name'=>$name]);
            $this->row($s,'allowances','product',['allowance_code'=>'A1','item_name'=>$name,'package_id'=>'pkg','unit'=>'each']);
            $this->row($s,'variants','src',['sku_code'=>'V1','allowance_id'=>'product','size_label'=>'S',
                'stock_on_hand'=>2,'reorder_level'=>5]);
        }
    }
}
