<?php
declare(strict_types=1);
namespace FormLogic\Tests\Suites;

/** Synthetic guest data in the real installed pair, including pending shortages. */
trait SupplyReviewRecords
{
    private function row(string $app,string $table,string $id,array $data): void
    {
        $stamp='2026-03-20T01:00:00Z';
        $fields=['id'=>$id]+$data+['created_at'=>$stamp];
        if ($table!=='estimates' || !isset($data['estimate_code'])) $fields['updated_at']=$stamp;
        $this->seed($app,"INSERT INTO $table(".implode(',',array_keys($fields)).') VALUES('.
            implode(',',array_fill(0,count($fields),'?')).')',array_values($fields));
    }

    private function populate(string $s,string $route): void
    {
        $name='Confidential';
        $date='2026-03-20';
        if ($route==='C171' || $route==='C375') {
            $this->row($s,'shutdowns','sd',['shutdown_code'=>'SD-1','name'=>$name,'start_date'=>'2026-03-24',
                'end_date'=>'2026-03-30','mobilisation_date'=>$date,'planner_name'=>$name]);
            $this->row($s,'jobs','job',['job_code'=>'JOB-1','shutdown_id'=>'sd','title'=>$name]);
            $this->row($s,'kits','kt',['kit_code'=>'KIT-1','shutdown_id'=>'sd','job_id'=>'job','label'=>$name]);
            $this->row($s,'requirements','req',['req_code'=>'REQ-1','shutdown_id'=>'sd','job_id'=>'job','kit_id'=>'kt',
                'part_number'=>'BOLT-8','part_description'=>$name,'required_qty'=>3,'status'=>'shortage']);
            $this->row($s,'picks','pk',['pick_code'=>'PK-1','shutdown_id'=>'sd','kit_id'=>'kt','requirement_id'=>'req',
                'action_type'=>'shortage_log','quantity'=>3,'picked_by'=>$name,'picked_at'=>'2026-03-20T01:00:00Z']);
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
            $this->row($s,'locations','l',['location_code'=>'L01','site_name'=>'Site A','name'=>$name]);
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
            $this->row($s,'components','src',['caravan_id'=>'v','name'=>$name,'model_number'=>'M-5','condition_status'=>'replace_recommended']);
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
}
