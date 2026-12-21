<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\SettlementEvidence;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';
require_once __DIR__.'/SyntheticGuestRows.php';

final class SettlementEvidenceTest extends TestCase
{
    use SpecialistFixture, SyntheticGuestRows;

    public static function cases(): iterable
    {
        $date='2026-10-01';
        $stamp=$date.'T09:30:00Z';
        $contract=['contracts'=>['status'=>'active']];
        $cases=[
            'C014'=>[[
                'components'=>['unit'=>'frame','status'=>'active'],'sites'=>['status'=>'active'],
                'dispatches'=>['docket_type'=>'return','status'=>'posted'],
                'movements'=>['movement_type'=>'return','qty_returned_good'=>15,'on_hire_delta'=>-15],
            ],$contract+['packages'=>['status'=>'active'],'claims'=>['period_end_date'=>'2026-10-31','status'=>'submitted']],
                ['package_ref'=>'1','period_ref'=>'2026-10-31'],['quantity'=>'25','unit'=>'frame'],"UPDATE movements SET is_reversed=1"],
            'C044'=>[[
                'packages'=>['status'=>'awarded','awarded_bid_id'=>'1','awarded_date'=>$date],
                'bids'=>['status'=>'awarded'],'prices'=>['price_status'=>'priced','amount_cents'=>31234],
            ],[],[],['amount_minor'=>31234],"UPDATE prices SET price_status='unpriced',amount_cents=NULL"],
            'C045'=>[[
                'pours'=>['status'=>'completed'],'dockets'=>['status'=>'verified','supplier_norm'=>'ABC',
                    'docket_number_norm'=>'0001','delivered_m3_x100'=>705],
            ],$contract,['contract_ref'=>'1'],['volume_qty'=>'7.05','unit'=>'m3'],"UPDATE dockets SET status='disputed'"],
            'C067'=>[[
                'deliveries'=>['status'=>'claim_raised'],
                'claims'=>['status'=>'lodged','claim_type'=>'shortage','lodged_date'=>$date,'contact_phone'=>'PRIVATE'],
                'discrepancies'=>['status'=>'active','discrepancy_type'=>'shortage','discrepant_qty'=>3,
                    'unit_value_cents'=>200,'claimed_value_cents'=>600],
                'recoveries'=>['status'=>'recorded','recovery_type'=>'replacement_dispatch','replacement_qty'=>1,
                    'stock_value_cents'=>200,'cash_amount_cents'=>0,'discrepancy_id'=>'1'],
            ],[],[],['loss_minor'=>400],"UPDATE claims SET status='cancelled'"],
            'C073'=>[[
                'vehicles'=>['status'=>'approved','customer_phone'=>'PRIVATE'],
                'approvals'=>['approval_type'=>'base','status'=>'approved','approved_cents'=>500,'requested_cents'=>500,'decided_date'=>$date],
                'estimates'=>['approval_id'=>'1','status'=>'active','quote_scope'=>'base','line_total_cents'=>500],
            ],[],[],['amount_minor'=>500],"UPDATE approvals SET status='declined'"],
            'C100'=>[[
                'properties'=>['owner_user_id'=>'o1','status'=>'active'],
                'packs'=>['owner_user_id'=>'o1','status'=>'reconciled','reconciled_at'=>$stamp,'loss_charges_cents'=>4000],
                'losses'=>['owner_user_id'=>'o1','status'=>'charged','charge_cents'=>4000,'qty_lost'=>2,'unit_replacement_cents'=>2000],
            ],['owners'=>['status'=>'active'],'properties'=>['owner_id'=>'1','status'=>'active']],
                ['property_ref'=>'1'],['amount_minor'=>4000],"UPDATE losses SET status='waived'"],
            'C111'=>[[
                'accounts'=>['status'=>'active'],'orders'=>['status'=>'dispatched','dispatched_at'=>$stamp],
                'bags'=>['status'=>'packed','quantity_packed'=>36,'bag_weight_grams'=>250,'total_grams'=>9000],
                'allocations'=>['status'=>'dispatched','quantity_bags'=>4,'bag_weight_grams'=>250,'total_grams'=>1000],
            ],[],[],['quantity'=>'4','unit'=>'bag'],"UPDATE allocations SET status='cancelled'"],
            'C125'=>[[
                'items'=>['status'=>'sold'],'sales'=>['status'=>'completed','settlement_id'=>'','gross_sale_cents'=>16000,
                    'seller_proceeds_cents'=>12000,'store_commission_cents'=>4000],
            ],['works'=>['work_type'=>'original','status'=>'sold'],
                'placements'=>['offering_status'=>'sold','status'=>'active'],'sales'=>['status'=>'sold','gross_price_cents'=>16000,'net_artist_cents'=>12000]],
                ['work_ref'=>'1'],['amount_minor'=>12000],"UPDATE sales SET status='refunded'"],
            'C235'=>[[
                'awards'=>['status'=>'approved','approved_cents'=>50000],
                'rounds'=>['status'=>'decided','budget_cents'=>150000,'max_grant_cents'=>50000],
                'applications'=>['status'=>'approved','eligibility_confirmed'=>1,'requested_cents'=>50000],
                'conflicts'=>['status'=>'cleared','conflict_type'=>'financial'],
            ],[],[],['amount_minor'=>50000],"UPDATE conflicts SET status='declared'"],
            'C355'=>[[
                'orders'=>['status'=>'ordered','total_inc_gst_cents'=>220000,'gst_cents'=>20000,'subtotal_cents'=>200000,
                    'locked_retail_price_cents'=>200000,'alterations_allowance_cents'=>0,'rush_fee_cents'=>0,'client_notes'=>'PRIVATE'],
                'payments'=>['amount_cents'=>20000,'status'=>'recorded','method'=>'cash'],
            ],[],[],['amount_minor'=>200000],"UPDATE orders SET status='cancelled'"],
            'C357'=>[[
                'products'=>['product_type'=>'sub_assembly','status'=>'active','output_unit'=>'kg','batch_size_milli'=>1000,'updated_at'=>$stamp],
                'revisions'=>['status'=>'released','released_at'=>$stamp],
                'snapshots'=>['created_at'=>$stamp,'approved_by'=>'author','material_cost_cents'=>700,'packaging_cost_cents'=>100,
                    'labour_cost_cents'=>200,'overhead_cost_cents'=>10,'total_unit_cost_cents'=>1010],
            ],[],[],['unit_cost_minor'=>1010],"UPDATE products SET output_unit='ea'"],
        ];
        foreach ($cases as $id=>$case) yield $id=>[$id,...$case];
    }

    #[DataProvider('cases')]
    public function testSettlement(string $id,array $rows,array $destination,array $local,array $expected,string $invalidate): void
    {
        [$a,$b,$c]=$this->pair($id);
        $c+=['record'=>'1','version'=>1,'currency'=>'AUD','period'=>'2026-10-31','unit'=>$expected['unit']??null,
            'period_open'=>true,'duplicates_checked'=>true,'originator'=>'sender','finance_reviewer'=>'receiver',
            'approved_version'=>true,'manual_finance_approval'=>true,'account_scoped'=>true,
            'bound_site'=>'1','bound_component'=>'1','bound_pour'=>'1','bound_owner'=>'1','bound_property'=>'1','bound_item'=>'1'];
        $reader=new SettlementEvidence($this->native);
        $read=static fn(string $op,array $ctx)=>$reader->read($id,$op,$ctx,$ctx['permitted_fields']);
        $this->populate($a,$rows);
        if ($destination) $this->populate($b,$destination);
        if ($id==='C014') {
            $this->seed($a,"INSERT INTO dispatches(id,docket_number,site_id,effective_date,status,created_at,updated_at)
                VALUES('2','DD-2','1','2026-09-30','posted','t','t')");
            $this->seed($a,"INSERT INTO movements(id,dispatch_id,site_id,component_id,movement_type,effective_date,qty_dispatched,on_hire_delta,created_at)
                VALUES('2','2','1','1','dispatch','2026-09-30',40,40,'t')");
        }
        $table=$this->design['connections'][$id]['destination_hint'];
        self::assertMatchesRegularExpression('/^[a-z_]+$/D',$table);
        $snapshot=fn()=>$this->native->withDatabase($b,static fn(PDO $db)=>$db->query("SELECT * FROM $table ORDER BY id")->fetchAll(PDO::FETCH_ASSOC),true);
        $before=$snapshot();
        foreach ($c['permitted_fields'] as $key) {
            if (isset($local[$key])) {
                $c['local'][$key]=['value'=>$local[$key],'authority'=>$b,'revision'=>1];
                $c['local_revisions'][$key]=1;
            } elseif (str_ends_with($key,'_ref')) {
                $this->bind($c,$key,$key.':1');
                $expected[$key]=$c['alias_bindings'][$key]['value'];
            }
        }
        if (in_array('currency',$c['permitted_fields'],true)) $expected['currency']='AUD';
        $this->denied('not_permitted',fn()=>$read('propose',['period_open'=>false]+$c));
        $this->denied('not_permitted',fn()=>$read('propose',['finance_reviewer'=>'sender']+$c));
        $this->denied('operation_not_permitted',fn()=>$read('apply',$c));
        if ($id==='C111') $this->denied('not_permitted',fn()=>$read('propose',['account_scoped'=>false]+$c));
        if (in_array('private',$c['grants'],true)) {
            $this->denied('not_permitted',fn()=>$read('propose',['release_confirmed'=>false]+$c));
            $this->denied('not_permitted',fn()=>$read('propose',['grants'=>['finance','propose']]+$c));
        }
        if ($local) $this->denied('missing_mapping',fn()=>$read('propose',['local'=>[]]+$c));
        if (isset($c['alias_bindings'])) $this->denied('missing_mapping',fn()=>$read('propose',['alias_bindings'=>[]]+$c));
        $this->denied('stale_record',fn()=>$read('propose',['version'=>2]+$c));
        $proposal=$read('propose',$c);
        self::assertSame(['digest'],array_keys($proposal));
        $c['actor']='receiver';
        $c['grants'][]='review';
        $this->denied('finance_approval_required',fn()=>$read('review',$c));
        $c['approval']=['by'=>'receiver']+$proposal;
        $this->denied('finance_approval_required',fn()=>$read('review',['manual_finance_approval'=>false]+$c));
        $this->denied('finance_approval_required',fn()=>$read('review',['expires_at'=>$c['expires_at']+10]+$c));
        $out=$read('review',$c);
        self::assertSame(array_values(array_diff($c['permitted_fields'],array_keys($local))),array_keys($out));
        foreach ($expected as $name=>$value) self::assertSame($value,$out[$name]);
        self::assertStringNotContainsString('PRIVATE',json_encode($out,JSON_THROW_ON_ERROR));
        if ($id==='C355') {
            $this->seed($a,"UPDATE payments SET amount_cents=25000");
            $this->denied('finance_approval_required',fn()=>$read('review',$c));
        }
        $this->seed($a,$invalidate);
        $this->denied('stale_record',fn()=>$read('review',$c));
        self::assertSame($before,$snapshot());
    }
}
