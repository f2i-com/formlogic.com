<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\SourcingReader;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';

/** Real disposable packs. All approvals and seed rows are synthetic. */
final class SourcingRoutesTest extends TestCase
{
    use SpecialistFixture;

    public static function cases(): iterable
    {
        yield 'C015'=>['C015','pieces',2,"UPDATE piece_incidents SET resolved_qty=2"];
        yield 'C221'=>['C221','each',2,"UPDATE exceptions SET status='resolved'"];
        yield 'C226'=>['C226','each',3,"UPDATE belt_orders SET quantity=4 WHERE id='related'"];
        yield 'C390'=>['C390','each',3,"UPDATE frames SET stock_qty=5"];
        yield 'C403'=>['C403','each',5,"UPDATE variants SET stock_on_hand=3",'demand_changed'];
        yield 'C443'=>['C443','each',3,"UPDATE packages SET status='archived'"];
        yield 'C021'=>['C021','L',4,"UPDATE supplies SET stock_qty_tenths=50",'covered'];
        yield 'C037'=>['C037','each',2,"UPDATE pick_lines SET status='loaded'"];
        yield 'C049'=>['C049','sheet',2,"UPDATE quotes SET snapshot_json='changed'",'quote_changed'];
        yield 'C074'=>['C074','each',2,"UPDATE approvals SET status='pending'"];
        yield 'C126'=>['C126','each',1,"UPDATE options SET supplier_po_ref='prior'"];
        yield 'C129'=>['C129','each',2,"UPDATE purchase_lines SET status='ordered'"];
        yield 'C190'=>['C190','each',2,"UPDATE parts SET status='installed'"];
        yield 'C295'=>['C295','unit',1,"UPDATE assets SET status='active' WHERE id='related'"];
        yield 'C328'=>['C328','each',1,"UPDATE components SET condition_status='removed'"];
        yield 'C349'=>['C349','g',300,"UPDATE forecasts SET loaded_portions=5",'demand_changed'];
        yield 'C398'=>['C398','m',3,"UPDATE fabrics SET metres_in_stock_tenths=11",'approved_cut_required'];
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
        } elseif ($route==='C021') {
            $this->row($s,'supplies','src',['sku'=>'CL01','name'=>$name,'stock_qty_tenths'=>12,'unit_label'=>'L','active'=>1]);
        } elseif ($route==='C037') {
            $this->row($s,'jobs','1',['job_code'=>'J01','customer_name'=>$name,'site_address'=>$name,'status'=>'accepted']);
            $this->row($s,'estimates','2',['estimate_code'=>'E01','job_id'=>1,'status'=>'accepted']);
            $this->seed($s,"UPDATE jobs SET accepted_estimate_id=2 WHERE id=1");
            $this->row($s,'pick_lines','3',['job_id'=>1,'estimate_id'=>2,'category'=>'shared_corner_posts',
                'sku'=>'POST-01','item_name'=>$name,'qty_required'=>3,'qty_picked'=>1,'unit'=>'each']);
        } elseif ($route==='C049') {
            $this->row($s,'jobs','job',['job_code'=>'J01','project_name'=>$name,'customer_name'=>$name,
                'site_address'=>$name,'status'=>'accepted']);
            $snapshot='{"colour":"Red"}';
            $this->row($s,'quotes','q',['job_id'=>'job','quote_code'=>'Q01','option_label'=>$name,'valid_until'=>$date,
                'primary_profile_name'=>'Rib','primary_colour_name'=>'Red','primary_swatch_hex'=>'#ff0000','primary_gauge_bmt'=>'0.42',
                'status'=>'accepted','accepted_at'=>'2026-03-20T00:00:00Z','snapshot_json'=>$snapshot,
                'snapshot_seal_hash'=>hash('sha256',$snapshot)]);
            $this->seed($s,"UPDATE jobs SET accepted_quote_id='q' WHERE id='job'");
            $this->row($s,'orders','src',['job_id'=>'job','quote_id'=>'q','order_code'=>'O01','order_colour_name'=>'Blue',
                'order_swatch_hex'=>'#0000ff','accepted_quote_colour_name'=>'Red','accepted_quote_swatch_hex'=>'#ff0000',
                'colour_variation_flag'=>1,'total_sheet_count'=>2,'total_lineal_mm'=>6000]);
            $this->row($s,'order_lines','related',['job_id'=>'job','order_id'=>'src','line_type'=>'sheet_group',
                'profile_name'=>'Rib','colour_name'=>'Blue','gauge_bmt'=>'0.42','item_description'=>$name,'cut_length_mm'=>3000,
                'sheet_count'=>2,'quantity_hundredths'=>200,'unit'=>'sheet','total_lineal_mm'=>6000]);
        } elseif ($route==='C074') {
            $this->row($s,'vehicles','v',['job_number'=>'J01','rego'=>'ABC1','make'=>$name,'model'=>$name,
                'customer_name'=>$name,'intake_date'=>$date,'status'=>'approved']);
            $this->row($s,'stages','s',['vehicle_id'=>'v','stage_code'=>'assembly','stage_name'=>$name,'sequence_order'=>1]);
            $this->row($s,'approvals','a',['vehicle_id'=>'v','authority_ref'=>'A01','approver_name'=>$name,'decided_date'=>$date,
                'requested_cents'=>9900,'approved_cents'=>9900,'status'=>'approved']);
            $this->row($s,'estimates','e',['vehicle_id'=>'v','approval_id'=>'a','line_type'=>'part_oem','description'=>$name,
                'quantity'=>2,'unit_label'=>'each']);
            $this->row($s,'parts','src',['vehicle_id'=>'v','stage_id'=>'s','estimate_id'=>'e','part_number'=>'P01',
                'part_name'=>$name,'quantity'=>2,'unit_label'=>'each','part_type'=>'oem']);
        } elseif ($route==='C126') {
            $this->row($s,'customers','c',['customer_code'=>'C01','full_name'=>$name]);
            $this->row($s,'builds','b',['build_code'=>'B01','customer_id'=>'c','build_title'=>$name,'build_date'=>$date,
                'target_handover_date'=>$date,'status'=>'awaiting_approval']);
            $this->row($s,'components','src',['sku'=>'W01','component_name'=>$name,'category'=>'wheelset',
                'qty_on_hand'=>2,'qty_reserved'=>1]);
            $this->row($s,'options','related',['build_id'=>'b','customer_id'=>'c','category'=>'wheelset','slot_label'=>'W',
                'component_id'=>'src','component_sku_snapshot'=>'W01','qty'=>2,'shortage_status'=>'shortage_ordered']);
        } elseif ($route==='C129') {
            $this->row($s,'titles','t',['isbn'=>'0-306-40615-2','isbn_normalized'=>'0306406152','title'=>$name]);
            $this->row($s,'suppliers','s',['supplier_code'=>'S01','name'=>$name]);
            $this->row($s,'purchase_lines','src',['po_code'=>'P01','title_id'=>'t','supplier_id'=>'s','order_date'=>$date,
                'qty_ordered'=>2,'status'=>'draft']);
        } elseif ($route==='C190') {
            $this->row($s,'sites','site',['site_code'=>'SITE01','client_name'=>$name,'address'=>$name]);
            $this->row($s,'tanks','tank',['tank_code'=>'T01','site_id'=>'site','name'=>$name]);
            $this->row($s,'parts','src',['part_number'=>'P01','site_id'=>'site','tank_id'=>'tank','part_name'=>$name,
                'requested_date'=>$date,'quantity'=>2,'unit'=>'each']);
        } elseif ($route==='C295') {
            $this->row($s,'locations','l',['location_code'=>'L01','site_name'=>'A','name'=>$name]);
            foreach (['related'=>'missing','present'=>'active'] as $key=>$state) {
                $this->row($s,'assets',$key,['asset_code'=>'A-'.$key,'qr_payload'=>'QR-'.$key,'name'=>$name,
                    'location_id'=>'l','unit'=>'unit','quantity'=>1,'status'=>$state]);
            }
            $this->row($s,'stocktakes','src',['stocktake_code'=>'STK01','title'=>$name,'location_id'=>'l','status'=>'open',
                'expected_assets_count'=>2,'counted_assets_count'=>1,'total_scans_count'=>3,'duplicate_scans_count'=>2,
                'missing_assets_count'=>1]);
            $this->row($s,'counts','count',['stocktake_id'=>'src','asset_id'=>'present','scanned_code'=>'A-present',
                'found_location_id'=>'l','scan_count'=>3]);
            $this->seed($s,"UPDATE stocktakes SET status='closed',closed_at='2026-03-20T02:00:00Z' WHERE id='src'");
        } elseif ($route==='C328') {
            $this->row($s,'caravans','v',['vin_chassis'=>'V01','make'=>$name,'model'=>$name,'owner_name'=>$name]);
            $this->row($s,'components','src',['caravan_id'=>'v','name'=>$name,'condition_status'=>'replace_recommended']);
        } elseif ($route==='C349') {
            $this->row($s,'trucks','truck',['truck_code'=>'T01','truck_name'=>$name]);
            $this->row($s,'pitches','pitch',['pitch_code'=>'P01','pitch_name'=>$name]);
            $this->row($s,'shifts','s',['shift_ref'=>'S01','truck_id'=>'truck','pitch_id'=>'pitch','service_date'=>$date,
                'start_time'=>'11:00','end_time'=>'13:00']);
            $this->row($s,'menu_items','m',['sku'=>'M01','item_name'=>$name]);
            $this->row($s,'recipes','related',['menu_item_id'=>'m','ingredient_name'=>$name,'grams_per_portion'=>20]);
            $this->row($s,'forecasts','src',['shift_id'=>'s','menu_item_id'=>'m','forecast_portions'=>20,
                'loaded_portions'=>4,'transferred_in_portions'=>1]);
        } elseif ($route==='C398') {
            $this->row($s,'fabrics','src',['fabric_code'=>'F01','name'=>$name,'metres_in_stock_tenths'=>10]);
            $this->row($s,'clients','client',['client_code'=>'C01','name'=>$name]);
            $this->row($s,'commissions','related',['commission_code'=>'C01','client_id'=>'client','fabric_id'=>'src',
                'order_date'=>$date,'target_collection_date'=>$date,'status'=>'cutting_frozen','cutting_sheet_frozen_date'=>$date]);
            $this->row($s,'measurements','mm',['measurement_code'=>'M01','commission_id'=>'related','client_id'=>'client',
                'measured_date'=>$date,'is_frozen'=>1,'chest_mm'=>980,'waist_mm'=>800,'hip_mm'=>890,'shoulder_mm'=>440,
                'sleeve_left_mm'=>610,'sleeve_right_mm'=>610,'jacket_length_mm'=>690,'trouser_outseam_mm'=>980,
                'trouser_inseam_mm'=>800,'neck_mm'=>390]);
            $this->seed($s,"UPDATE commissions SET frozen_measurement_id='mm' WHERE id='related'");
        }
    }

    #[DataProvider('cases')]
    public function testVerifiedDemand(string $id,string $unit,int $qty,string $change,string $failure='stale_record'): void
    {
        [$s,$d,$c]=$this->pair($id);
        $this->populate($s,$id);
        $this->row($d,'items','target',['item_code'=>'I01','name'=>'Confidential','base_unit'=>$unit,
            'reorder_point_qty'=>5,'default_reorder_qty'=>4]);
        $c+=['record'=>match($id){'C015'=>'2','C037'=>'3',default=>'src'},'version'=>1,'unit'=>$unit,'reference_key'=>random_bytes(32),
            'item_resolved'=>true,'unit_resolved'=>true,'duplicates_checked'=>true,'period_open'=>true,'single_site'=>true];
        $approval=array_intersect_key($c,array_flip(['route','source_install','destination_install','source_business','source_site',
            'record','version','unit']))+['quantity'=>$qty,'item'=>'target','item_version'=>1,'revision'=>2,
            'active'=>true,'outside_orders_checked'=>true,'related'=>'related'];
        $approval+=match($id) {
            'C226'=>['size'=>'00','draft_version'=>1,'minimum_group'=>3],
            'C403'=>['minimum_group'=>3],
            'C049'=>['colour'=>'Blue'],
            'C295'=>['missing_confirmed'=>true,'asset_version'=>1],
            'C328'=>['replacement_approved'=>true],
            'C398'=>['approved_cut_tenths'=>40,'commission_version'=>1],
            default=>[],
        };
        $private=in_array('private',$c['grants'],true);
        if ($private) {
            $approval+=array_intersect_key($c,array_flip(['purpose','expires_at','release_actor','reviewer']));
            $c['aggregates_safe']=true;
            $aliases=match($id) {
                'C015'=>['piece_ref'=>'2','box_ref'=>'1'],
                'C221'=>['component_ref'=>'src','kit_ref'=>'kit'],
                'C390'=>['frame_ref'=>'src'],
                'C403','C443'=>['variant_ref'=>'src','product_ref'=>'product'],
                default=>[],
            };
            foreach ($aliases as $field=>$subject) $this->bind($c,$field,$subject);
        }
        $c['sourcing_approval']=$approval;
        $reader=new SourcingReader($this->native);
        $read=fn(array $override=[],string $op='propose')=>$reader->read($id,$op,$override+$c,$c['permitted_fields']);
        $result=$read();
        self::assertNull($result['command']);
        self::assertSame((string)$qty,$result['fields'][match($id){'C295'=>'shortage_qty','C398'=>'length_qty',default=>'quantity'}]);
        self::assertSame($unit,$result['fields']['unit']);
        self::assertSame($result,$read(['expected_digest'=>$result['digest']]));
        $review=['actor'=>$c['reviewer'],'grants'=>['review',...$c['grants']]];
        $this->denied('stale_preview',fn()=>$read($review,'review'));
        self::assertSame($result,$read(['expected_digest'=>$result['digest']]+$review,'review'));
        self::assertStringNotContainsString('Confidential',json_encode($result,JSON_THROW_ON_ERROR));
        if ($id==='C129') self::assertSame('0306406152',$result['fields']['isbn_no']);
        if ($id==='C226') self::assertSame('00',$result['fields']['belt_size']);
        if ($private) {
            $this->denied('scope_changed',fn()=>$read(['aggregates_safe'=>false]));
            $this->denied('not_permitted',fn()=>$read(['release_confirmed'=>false]));
            if (!empty($c['alias_bindings'])) {
                $bindings=$c['alias_bindings'];
                $first=array_key_first($bindings);
                self::assertSame($bindings[$first]['value'],$result['fields'][$first]);
                $bindings[$first]['active']=false;
                $this->denied('not_permitted',fn()=>$read(['alias_bindings'=>$bindings]));
            }
            if (isset($approval['minimum_group'])) {
                $this->denied('aggregate_withheld',fn()=>$read(['sourcing_approval'=>['minimum_group'=>4]+$approval]));
            }
        }
        $this->denied('operation_not_permitted',fn()=>$read([],'apply'));
        $this->denied('cross_site',fn()=>$read(['destination_site'=>'Site B']));
        $this->denied('cross_business',fn()=>$read(['destination_business'=>'other']));
        $this->denied('instance_changed',fn()=>$read(['destination_project'=>'obsolete']));
        $this->denied('not_permitted',fn()=>$read(['grants_current'=>false]));
        $this->denied('not_permitted',fn()=>$read(['duplicates_checked'=>false]));
        $this->denied('sourcing_approval_required',fn()=>$read(['sourcing_approval'=>null]));
        $this->denied('stale_mapping',fn()=>$read(['sourcing_approval'=>['item_version'=>2]+$approval]));
        $this->denied('stale_preview',fn()=>$read(['expected_digest'=>'stale']));
        $this->denied('unit_mismatch',fn()=>$read(['unit'=>'wrong','sourcing_approval'=>['unit'=>'wrong']+$approval]));
        $this->row($d,'baskets','basket',['basket_code'=>'B01','title'=>'Confidential','status'=>'draft']);
        $this->row($d,'suppliers','supplier',['supplier_code'=>'S01','name'=>'Confidential']);
        $this->row($d,'offers','offer',['offer_code'=>'O01','item_id'=>'target','supplier_id'=>'supplier','pack_size'=>12]);
        $this->row($d,'lines','line',['basket_id'=>'basket','item_id'=>'target','supplier_id'=>'supplier','offer_id'=>'offer',
            'pack_size_snapshot'=>12,'requested_qty'=>2,'packs_ordered'=>1,'effective_units'=>12]);
        $this->denied('unresolved_supply',fn()=>$read());
        $this->seed($d,"UPDATE lines SET is_locked=1,supplier_order_code='SO1' WHERE id='line'");
        $this->seed($d,"UPDATE baskets SET status='issued' WHERE id='basket'");
        $this->row($d,'supplier_orders','po',['order_code'=>'SO1','basket_id'=>'basket','supplier_id'=>'supplier',
            'basket_code_snapshot'=>'B01','supplier_code_snapshot'=>'S01','supplier_name_snapshot'=>'Confidential',
            'status'=>'issued','issued_at'=>'2026-03-20T02:30:00Z']);
        $this->denied('unresolved_supply',fn()=>$read());
        $this->seed($d,"UPDATE supplier_orders SET status='cancelled' WHERE id='po'");
        $this->seed($d,"UPDATE baskets SET status='cancelled' WHERE id='basket'");
        $this->seed($s,$change);
        $this->denied($failure,fn()=>$read());
        $count=$this->native->withDatabase($d,static fn(PDO $db)=>$db->query('SELECT COUNT(*) FROM lines WHERE is_demo=0')->fetchColumn(),true);
        self::assertSame(1,$count);
    }
}
