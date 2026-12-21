<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\AppUserService;
use FormLogic\Services\Suites\SuiteRoutes;
use FormLogic\Services\Workspace\{ProductionInbox,SupplyInbox,WorkspaceService};
use FormLogic\Tests\Suites\SuiteConsentFixture;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';
require_once __DIR__.'/SyntheticGuestRows.php';

final class SuiteProductionTest extends TestCase
{
    use SpecialistFixture, SyntheticGuestRows;

    public static function cases(): iterable
    {
        $cases=[
            'C133'=>[[
                'orders'=>['order_code'=>'WO1','product_sku_snapshot'=>'P1','status'=>'completed','finished_stock_qty'=>8,
                    'planned_qty'=>10,'total_rejected_qty'=>2,'unit_label_snapshot'=>'each'],
                'batches'=>['seq_no'=>1,'good_qty'=>8,'rejected_qty'=>2,'status'=>'completed'],
            ],['runs'=>['status'=>'planned','product_sku'=>'P1']],['quantity'=>'8','unit'=>'each'],
                "UPDATE batches SET status='cancelled'"],
            'C135'=>[[
                'quotes'=>['status'=>'converted_to_job','approved_at'=>'2026-01-02','selected_break_id'=>'1','selected_qty'=>10],
                'parts'=>['status'=>'active','qty_per_assembly'=>2],
                'price_breaks'=>['quantity'=>10,'is_selected'=>1],
                'jobs'=>['status'=>'queued','ordered_qty'=>10,'due_date'=>'2026-10-12'],
            ],['products'=>['status'=>'active','unit_label'=>'each']],['quantity'=>'20','unit'=>'each','due_date'=>'2026-10-12'],
                "UPDATE jobs SET status='cancelled'"],
            'C139'=>[[
                'machines'=>['status'=>'active'],'orders'=>['status'=>'awaiting_parts','due_date'=>'2026-10-01'],
                'parts'=>['part_sku'=>'BR1','unit_of_measure'=>'ea','status'=>'active'],
            ],['skus'=>['sku_code'=>'BR1','uom'=>'ea']],['quantity'=>'3','unit'=>'ea'],
                "UPDATE orders SET status='open'"],
            'C140'=>[[
                'skus'=>['sku_code'=>'P1','uom'=>'each'],'balances'=>['on_hand_qty'=>5,'min_qty'=>10,'target_qty'=>20],
            ],[
                'items'=>['base_unit'=>'each','status'=>'active'],'suppliers'=>['name'=>'PRIVATE'],
                'packs'=>['unit_count'=>12,'base_unit'=>'each'],
                'offers'=>['pack_size'=>12,'pack_price_cents'=>2400,'unit_price_cents'=>200,'unit_price_micro_cents'=>200000000],
                'baskets'=>['status'=>'draft'],
                'supplier_orders'=>['order_code'=>'PO1','status'=>'issued','supplier_name_snapshot'=>'PRIVATE'],
                'lines'=>['pack_size_snapshot'=>12,'requested_qty'=>10,'packs_ordered'=>1,
                    'effective_units'=>12,'is_locked'=>1,'supplier_order_code'=>'PO1'],
            ],['shortage_qty'=>'3','unit'=>'each'],"UPDATE balances SET on_hand_qty=10"],
            'C141'=>[[
                'orders'=>['status'=>'confirmed','prices_frozen'=>1,'confirmed_at'=>'2026-10-01','company_name_snapshot'=>'PRIVATE'],
                'lines'=>['sku_snapshot'=>'P1','pack_unit_snapshot'=>'cartons','units_per_carton_snapshot'=>12,
                    'allocated_cartons'=>5,'backorder_cartons'=>3,'qty_cartons'=>8,'qty_units'=>96],
            ],['skus'=>['sku_code'=>'P1','uom'=>'cartons']],['quantity'=>'5','unit'=>'cartons'],
                "UPDATE orders SET status='dispatched'"],
            'C291'=>[[
                'vehicles'=>['vehicle_code'=>'V1','depot_location'=>'Site A','registration_plate'=>'PRIVATE',
                    'current_odometer_km'=>1020,'status'=>'active'],
                'readings'=>['reading_code'=>'KM1','reading_type'=>'depot_audit','odometer_km'=>1020,
                    'previous_odometer_km'=>900,'delta_km'=>120,'recorded_at'=>'2026-08-01T03:00:00Z'],
            ],['machines'=>['asset_code'=>'V1','meter_unit'=>'km','current_meter_x10'=>10000]],
                ['reading_qty'=>'1020','unit'=>'km'],"UPDATE vehicles SET current_odometer_km=1100"],
            'C299'=>[[
                'orders'=>['order_code'=>'O1','customer_name'=>'PRIVATE'],
                'items'=>['line_code'=>'L1','sku'=>'P1','unit_label'=>'each','delivered_qty'=>1],
                'requests'=>['rma_code'=>'R1','rma_qty'=>1,'issue_description'=>'PRIVATE','status'=>'decided',
                    'review_stage'=>'decision_issued'],
                'inspections'=>['inspection_code'=>'I1','inspector_name'=>'PRIVATE','inspected_date'=>'2030-03-01',
                    'serial_verified'=>1,'warranty_valid'=>1,'fault_confirmed'=>1,'status'=>'recorded'],
            ],['items'=>['item_code'=>'P1','base_unit'=>'each']],['replacement_qty'=>'1','unit'=>'each'],
                "UPDATE decisions SET status='superseded'"],
            'C343'=>[[
                'products'=>['sku'=>'P01','unit_label'=>'pack'],
                'batches'=>['batch_ref'=>'0003','status'=>'baked','standing_qty'=>10,'exception_delta_qty'=>2,
                    'total_qty'=>12,'locked_at'=>'2030-02-03T08:00:00Z','baked_at'=>'2030-02-03T09:00:00Z'],
            ],['lots'=>['lot_code'=>'L1','supplier_lot_ref'=>'0003','supplier_name'=>'PRIVATE',
                'status'=>'active','unit'=>'packs','qty_received_mu'=>12000]],['quantity'=>'12','unit'=>'packs'],
                "UPDATE batches SET total_qty=11"],
            'C359'=>[[
                'machines'=>['asset_code'=>'M1'],'orders'=>['order_ref'=>'WO1','due_date'=>'2026-10-13','status'=>'open'],
            ],[
                'shutdowns'=>['status'=>'planning','start_date'=>'2026-10-10','end_date'=>'2026-10-18'],
                'jobs'=>['work_order_ref'=>'WO1','equipment_tag'=>'M1','status'=>'planned'],
            ],['due_date'=>'2026-10-13'],"UPDATE orders SET due_date='2026-11-01'"],
        ];
        foreach (array_keys(ProductionInbox::PLANS) as $id) {
            foreach (['acknowledge','decline'] as $op) yield "$id-$op"=>[$id,$op,...$cases[$id]];
        }
    }

    #[DataProvider('cases')]
    public function testOwnerDecision(string $id,string $op,array $source,array $target,array $expected,string $change): void
    {
        if (!SuiteConsentFixture::requested()) self::markTestSkipped('Opt in to disposable suite inbox checks.');
        $old=$_ENV;
        try {
            foreach (['SUITES_REVIEW_INBOX','SUITES_DELIVERY','WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS'] as $flag) $_ENV[$flag]='1';
            $_ENV['WORKSPACE_CONNECTION_EPOCH']=bin2hex(random_bytes(20));
            [$a,$b]=$this->pair($id);
            foreach ([$a=>ProductionInbox::PLANS[$id][0],$b=>ProductionInbox::PLANS[$id][1]] as $app=>$code) {
                $pack=SupplyInbox::packs()[$code];
                $this->seed($app,"UPDATE {$pack['settings']} SET setup_completed=1,{$pack['site']}='Site A'");
            }
            $this->populate($a,$source);
            if ($id==='C299') {
                $this->seed($a,"INSERT INTO decisions(id,decision_code,request_id,inspection_id,order_id,item_id,
                    remedy_type,approved_qty,decided_by,decided_date,rationale,created_at,updated_at)
                    VALUES ('1','D1','1','1','1','1','replacement',1,'PRIVATE','2030-03-02','PRIVATE','t','t')");
                $this->seed($a,"INSERT INTO shipments(id,shipment_code,request_id,order_id,item_id,direction,shipped_qty,
                    status,dispatched_date,delivered_date,created_at,updated_at)
                    VALUES ('1','S1','1','1','1','outbound_replacement',1,'delivered','2030-03-02','2030-03-03','t','t')");
                $this->seed($a,"UPDATE items SET returned_qty=1,replaced_qty=1,status='replaced'");
                $this->seed($a,"UPDATE requests SET status='completed',review_stage='completed',completed_at='2030-03-03',completed_by='PRIVATE'");
            }
            $this->populate($b,$target);
            if ($id==='C140') $this->seed($b,"UPDATE baskets SET status='issued'");
            $snapshot=fn()=>$this->native->withDatabase($b,static function(PDO $db) use ($target) {
                $rows=[];
                foreach ($target as $table=>$_) $rows[$table]=$db->query("SELECT * FROM $table ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
                return $rows;
            },true);
            $before=$snapshot();
            $host=new WorkspaceService($this->mysql,$this->native,new AppUserService($this->mysql));
            $call=fn($app,$action,$in=[])=>$host->run($app,$this->user,['operation'=>$action]+$in);
            $recipe=$call($a,'overview')['recipes'][$id];
            $base=['recipe'=>$id,'business'=>$call($a,'business',['label'=>'Production'])['id'],'destination'=>$b,
                'confirmedSite'=>true,'zone'=>'Australia/Sydney','confirmedProduction'=>true,'expiresAt'=>time()+600,
                'selection'=>array_intersect_key($recipe,array_flip(['fields','targetFields']))];
            if ($id==='C139') $base['approvedPartsQuantity']=3;
            foreach (['reference'=>$a,'target'=>$b] as $key=>$app) {
                $choices=$call($a,'choices',['instance'=>$app]+$base)['rows'];
                self::assertCount(1,$choices,$id.' '.$key);
                self::assertStringNotContainsString('PRIVATE',json_encode($choices));
                $base[$key]=$choices[0]['id'];
            }
            $this->denied('suite_review_required',fn()=>$call($a,'preview',$base));
            $proof=new SuiteConsentFixture($this->mysql,$this->native,$this->pack,$this->user,$this->tmp,$a,$base);
            if ($id==='C139') {
                $query=$this->db->prepare("SELECT suite_id FROM suite_route_refs WHERE route_id='C139' AND source_id=?");
                $query->execute([$a]);
                $routes=new SuiteRoutes($this->mysql,$host,$this->native);
                $result=$routes->review($query->fetchColumn(),$this->user,['decisions'=>[[
                    'operation'=>'preview','routeId'=>'C139','revision'=>1,'reviewOnly'=>true,'approvedPartsQuantity'=>0,
                ]+$base]]);
                self::assertSame('unapproved_demand',$result['results'][0]['code']??null,json_encode($result));
            }
            $link=$proof->activate(static function(array $facts) use ($id,$expected,$recipe) {
                $fields=$id==='C299'?array_values(array_diff($recipe['fields'],['product_ref'])):$recipe['fields'];
                self::assertSame($fields,array_keys($facts));
                self::assertStringNotContainsString('PRIVATE',json_encode($facts));
                foreach ($facts as $key=>$value) if (str_ends_with($key,'_ref')) self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D',$value);
                foreach ($expected as $key=>$value) self::assertSame($value,$facts[$key]);
            });
            $q=['link'=>$link['id'],'revision'=>$link['revision']];
            $send=$q+['confirm'=>$link['digest']];
            $call($a,'enable',$send);
            for ($i=0;$i<2;$i++) self::assertSame('review',$call($a,'propose',$send)['status']);
            $review=$call($b,'inspect',$q)['state'];
            self::assertCount(1,$review['references']);
            $decision=$q+['confirm'=>$review['decisionToken']];
            if ($op==='decline') $decision['reason']='declined';
            $status=$op==='decline'?'rejected':'reviewed';
            $this->denied('stale_preview',fn()=>$call($b,$op,['confirm'=>'stale']+$decision));
            for ($i=0;$i<2;$i++) self::assertSame($status,$call($b,$op,$decision)['status']);
            self::assertSame($status,$call($a,'inspect',$q)['state']['requestStatus']);
            self::assertSame($before,$snapshot());
            $stmt=$this->db->prepare('SELECT COUNT(*) FROM workspace_events WHERE link_id=?');
            $stmt->execute([$link['id']]);
            self::assertSame(1,(int)$stmt->fetchColumn());
            $proof->verify($link,fn()=>$call($a,'inspect',$q));
            $this->seed($a,$change);
            $this->denied('mapping_changed',fn()=>$call($b,'inspect',$q));
        } finally { $_ENV=$old; }
    }
}
