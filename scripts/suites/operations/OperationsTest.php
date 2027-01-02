<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../scenarios/InstalledScenarioFixture.php';

/** Exercise installed cores with real guest operations, independent of terminal browser seeds. */
final class OperationsTest extends TestCase
{
    use InstalledScenarioFixture;

    private function submit(string $app,string $path,array $body,string $key,int $expected=200): array
    {
        $actor=['appId'=>$app,'userId'=>$this->user,'roleId'=>'owner'];
        $result=$this->native->containerRequest($app,['method'=>'POST','path'=>$path,'query'=>'',
            'headers'=>(object)['idempotency-key'=>$key,'content-type'=>'application/json'],
            'bodyBase64'=>base64_encode(json_encode((object)$body,JSON_THROW_ON_ERROR))],
            $actor+['authenticated'=>true,'userRole'=>'owner','formlogic'=>$actor],1);
        $response=json_decode(base64_decode($result['bodyBase64']),true,64,JSON_THROW_ON_ERROR);
        self::assertSame($expected,$result['status'],$path.' '.($response['code']??'').' '.($response['message']??''));
        return $response;
    }

    private function scalar(string $app,string $query): mixed
    {
        self::assertStringStartsWith('SELECT ',$query);
        return $this->native->withDatabase($app,static fn(PDO $db)=>$db->query($query)->fetchColumn(),true);
    }

    public function testS04OnePalletFromManifestThroughGateAndReviewedExchange(): void
    {
        ['FL-035'=>$freight,'FL-036'=>$dock,'FL-037'=>$pallets]=$this->provision('S04');
        $boot=$this->api($freight,'/api/bootstrap');
        $day=gmdate('Y-m-d');
        $this->api($freight,'/api/setup',['business_name'=>'Studio','origin_depot_code'=>'MEL-LAV',
            'origin_depot_name'=>'Studio','currency'=>'AUD','weight_unit'=>'kg','version'=>$boot['settings']['version']]);
        $route=$this->api($freight,'/api/routes',['route_code'=>'MEL-SYD','origin_depot'=>'Studio',
            'destination_depot'=>'Destination'])['route']['id'];
        $departure=$this->api($freight,'/api/departures',['route_id'=>$route,'departure_code'=>'TRIAL-04',
            'departure_date'=>$day,'cutoff_time'=>'09:00','trailer_type'=>'Rigid','trailer_rego'=>'TEST-04',
            'pallet_positions'=>12,'max_weight_kg'=>14000,'temp_mode'=>'ambient'])['departure']['id'];
        $load=$this->api($freight,'/api/consignments',['connote_number'=>'STUDIO-04','ready_date'=>$day,
            'route_id'=>$route,'customer_name'=>'Origin','receiver_name'=>'Destination',
            'pallets'=>[['pallet_barcode'=>'00931234567890123401','pallet_type'=>'CHEP','weight_kg'=>400]]]);
        $this->api($freight,"/api/departures/$departure/allocations",['pallet_id'=>$load['pallets'][0]['id'],'position_index'=>1]);
        $this->api($freight,"/api/departures/$departure/dispatch",['seal_number'=>'STUDIO-SEAL']);
        $this->api($dock,'/api/setup',['warehouse_name'=>'Studio','gate_code'=>'GATE-ST','open_time'=>'06:00',
            'close_time'=>'18:00','shift_cutoff_time'=>'14:00','default_slot_minutes'=>60,'currency'=>'AUD',
            'bay_types'=>['b_double_drive_through','ambient_dock'],'version'=>1]);
        $bay=$this->api($dock,'/api/bays',['bay_code'=>'ST-04','bay_name'=>'Studio','bay_type'=>'b_double_drive_through',
            'allowed_vehicle_classes'=>['rigid'],'open_time'=>'06:00','close_time'=>'18:00'])['bay']['id'];
        $carrier=$this->api($dock,'/api/carriers',['carrier_code'=>'CR-04','company_name'=>'Origin'])['carrier']['id'];
        $slot=$this->api($dock,'/api/bookings',['bay_id'=>$bay,'carrier_id'=>$carrier,'booking_date'=>$day,
            'start_time'=>'09:00','end_time'=>'10:00','vehicle_class'=>'rigid','rego_number'=>'TEST-04',
            'pallet_count'=>1,'status'=>'confirmed'])['booking']['id'];
        $this->api($dock,"/api/bookings/$slot/gate-event",['event_type'=>'arrived','event_time'=>'08:55']);
        self::assertSame(1,$this->scalar($dock,"SELECT count(*) FROM gate_events WHERE event_type='arrived'"));
        $boot=$this->api($pallets,'/api/bootstrap');
        $kind=array_column($boot['containers'],'id','container_code')['CHEP-HW'];
        $this->api($pallets,'/api/setup',['business_name'=>'Studio','depot_location'=>'Studio',
            'currency'=>'AUD','require_pod_signature'=>true,'version'=>$boot['settings']['version']]);
        $this->review('C061',$freight,$pallets);
        self::assertSame(0,$this->scalar($pallets,'SELECT count(*) FROM movements'));
        $account=$this->api($pallets,'/api/accounts',['account_code'=>'TEST-04','account_name'=>'Destination'])['account']['id'];
        $body=['account_id'=>$account,'docket_type'=>'exchange','docket_date'=>$day,'driver_name'=>'Operator',
            'vehicle_rego'=>'TEST-04','signed_by_name'=>'Receiver','pod_reference'=>'STUDIO-04',
            'lines'=>[['container_id'=>$kind,'issued_qty'=>1,'returned_good_qty'=>0,'returned_unusable_qty'=>0]]];
        $first=$this->submit($pallets,'/api/dockets',$body,'receipt-S04-001',201);
        $again=$this->submit($pallets,'/api/dockets',$body,'receipt-S04-001',201);
        self::assertSame($first['docket']['id'],$again['docket']['id']);
        self::assertSame(1,$this->scalar($pallets,'SELECT count(*) FROM movements'));
    }

    public function testS05SoldVehicleGetsOneReviewedDetailingSlot(): void
    {
        $_ENV['SUITES_SERVICE_REVIEW']='1';
        ['FL-043'=>$sales,'FL-041'=>$detail]=$this->provision('S05');
        $vin='1HGBH41JXMN109186';
        $seller=$this->api($sales,'/api/bootstrap');
        $this->api($sales,'/api/setup',['dealership_name'=>'Studio','dealer_licence_no'=>'TEST-05',
            'currency'=>'AUD','distance_unit'=>'km','version'=>$seller['settings']['version']]);
        $staff=$this->api($sales,'/api/staff',['full_name'=>'Alex Seller'])['staff']['id'];
        $car=$this->api($sales,'/api/vehicles',['stock_number'=>'ST-05','make'=>'Local','model'=>'Sample',
            'build_year'=>2023,'rego'=>'ST-005','vin'=>$vin,'odometer_km'=>12500,'drive_away_price_cents'=>2100000])['vehicle']['id'];
        $buyer=$this->api($sales,'/api/buyers',['buyer_code'=>'BUY-05','full_name'=>'Test buyer'])['buyer']['id'];
        $this->api($sales,"/api/vehicles/$car/sell",['buyer_id'=>$buyer,'staff_id'=>$staff,
            'sale_date'=>'2027-05-03','delivery_date'=>'2027-05-06','agreed_price_cents'=>2100000]);
        $this->api($detail,'/api/setup',['business_name'=>'Studio','currency'=>'AUD','open_minute'=>420,
            'close_minute'=>1080,'version'=>1]);
        $local=$this->api($detail,'/api/vehicles',['rego_plate'=>'ST-005','make'=>'Local','model'=>'Sample',
            'vin'=>$vin,'vehicle_class_id'=>'vc_hatch_sedan','customer_name'=>'Test buyer'])['vehicle']['id'];
        $booking=['booking_code'=>'ST-05','vehicle_id'=>$local,'bay_id'=>'bay_1','package_id'=>'pkg_full_detail',
            'booking_date'=>'2027-05-04','start_minute'=>540,'condition_grade'=>'standard'];
        $this->api($detail,'/api/bookings',$booking);
        $this->review('C068',$sales,$detail,['confirmedServiceReview'=>true,'confirmedPrivate'=>true,'evidenceRef'=>'LOT-05']);
        $this->submit($detail,'/api/bookings',['booking_code'=>'ST-05-B']+$booking,'second-slot-ST05',409);
        self::assertSame(1,$this->scalar($detail,"SELECT count(*) FROM bookings WHERE status='booked'"));
    }

    public function testS06ReviewSafetyDefectBeforeOneCommonPropertyRequest(): void
    {
        $_ENV['SUITES_SUPPLEMENTAL_REVIEW']='1';
        ['FL-028'=>$defects,'FL-052'=>$strata]=$this->provision('S06');
        $this->api($defects,'/api/setup',['business_name'=>'Studio','currency'=>'AUD','seed_default_trades'=>true,'version'=>1]);
        $p=$this->api($defects,'/api/properties',['property_code'=>'EAST','project_name'=>'Studio',
            'suburb'=>'Sydney','state_code'=>'NSW','postcode'=>'2000'])['property']['id'];
        $room=$this->api($defects,'/api/rooms',['property_id'=>$p,'room_code'=>'R01','room_name'=>'Entrance'])['room']['id'];
        $issue=$this->api($defects,'/api/defects',['property_id'=>$p,'room_id'=>$room,'title'=>'Loose handrail',
            'severity'=>'safety_critical','trade_category'=>'Carpentry','pin_x'=>40,'pin_y'=>50])['defect'];
        $boot=$this->api($strata,'/api/bootstrap');
        $this->api($strata,'/api/setup',['scheme_name'=>'Studio','strata_plan_no'=>'SP 60006','version'=>$boot['settings']['version']]);
        $building=$this->api($strata,'/api/buildings',['name'=>'North Tower'])['building']['id'];
        $this->review('C051',$defects,$strata,['confirmedSupplemental'=>true,'confirmedPrivate'=>true,
            'instructionCode'=>'safety','instructionPriority'=>'urgent','evidenceRef'=>'SITE-006','target'=>$building]);
        self::assertSame(0,$this->scalar($strata,'SELECT count(*) FROM requests'));
        $ref=(string)$issue['defect_no'];
        $data=['building_id'=>$building,'scope'=>'common_property','category'=>'Repairs','priority'=>'urgent',
            'title'=>'Secure entrance handrail','external_work_order_ref'=>$ref];
        $one=$this->submit($strata,'/api/requests',$data,'common-ST06-001',201);
        $two=$this->submit($strata,'/api/requests',$data,'common-ST06-001',201);
        self::assertSame($one['request']['id'],$two['request']['id']);
        self::assertSame(1,$this->scalar($strata,"SELECT count(*) FROM requests WHERE scope='common_property'"));
        self::assertSame($ref,$this->scalar($strata,'SELECT external_work_order_ref FROM requests'));
    }

    public function testS07TransferIsUnconfirmedUntilTheOperatorAcceptsIt(): void
    {
        ['FL-064'=>$agency,'FL-066'=>$boat]=$this->provision('S07');
        $this->api($agency,'/api/setup',['agency_name'=>'Studio','office_location'=>'Studio','currency'=>'AUD',
            'service_types'=>['transfer','cruise'],'version'=>1]);
        $trip=$this->api($agency,'/api/trips',['trip_title'=>'Island crossing','destination_region'=>'Bay',
            'traveller_name'=>'Synthetic party','party_size'=>2,'start_date'=>'2027-07-07','end_date'=>'2027-07-08'])['trip']['id'];
        $v=$this->api($agency,"/api/trips/$trip/versions",['option_label'=>'Morning launch',
            'option_tier'=>'boutique','is_shared_with_traveller'=>true])['version']['id'];
        $day=$this->api($agency,"/api/versions/$v/days",['day_number'=>1,'day_date'=>'2027-07-07',
            'city_or_location'=>'Bay','day_title'=>'Transfer'])['day']['id'];
        $this->api($agency,"/api/days/$day/services",['service_type'=>'cruise','title'=>'Island launch',
            'start_time'=>'09:00','quantity'=>2,'sell_price_cents'=>6000,'net_cost_cents'=>4500]);
        $selected=$this->api($agency,"/api/trips/$trip/select-version",['version_id'=>$v]);
        $confirmation=$selected['confirmations'][0]['id'];
        $this->api($boat,'/api/setup',['operator_name'=>'Studio','home_marina'=>'Bay','currency'=>'AUD','version'=>1]);
        $vessel=$this->api($boat,'/api/vessels',['vessel_code'=>'MV-TEST','vessel_name'=>'Test launch','max_passengers'=>12])['vessel']['id'];
        $slot=$this->api($boat,'/api/sailings',['sailing_code'=>'SAIL-7','vessel_id'=>$vessel,
            'trip_title'=>'Island launch','sailing_date'=>'2027-07-07','departure_time'=>'09:00',
            'return_time'=>'11:00','booking_mode'=>'shared_seats','seat_capacity'=>4,'seat_price_cents'=>3000,
            'private_charter_price_cents'=>90000])['sailing']['id'];
        $this->review('C099',$agency,$boat,['materialMatch'=>true]);
        self::assertSame(0,$this->scalar($boat,'SELECT count(*) FROM reservations'));
        $this->submit($agency,"/api/trips/$trip/release-documents",[],'trip07-no-seats',409);
        $request=['sailing_id'=>$slot,'lead_guest_name'=>'Synthetic party','booking_type'=>'shared_seat','seat_count'=>2];
        $answer=$this->submit($boat,'/api/reservations',$request,'seats-ST07-001',201)['reservation'];
        self::assertSame('confirmed',$answer['status']);
        self::assertSame($answer['id'],$this->submit($boat,'/api/reservations',$request,'seats-ST07-001',201)['reservation']['id']);
        self::assertSame(2,$this->scalar($boat,"SELECT sum(seat_count) FROM reservations WHERE status='confirmed'"));
        $this->api($agency,"/api/confirmations/$confirmation/confirm",['supplier_booking_ref'=>$answer['id']]);
        $this->submit($agency,"/api/trips/$trip/release-documents",[],'trip07-confirmed',200);
    }

    public function testS11ReceiveAndGradeOnceBeforeTracingThePackedLot(): void
    {
        $this->traceHarvest(false);
    }

    public function testS11OneReviewedBinThroughPickedOrderAndBookedDispatch(): void
    {
        $this->traceHarvest(true);
    }

    private function traceHarvest(bool $dispatch): void
    {
        if ($dispatch) $_ENV['SUITES_SERVICE_REVIEW']='1';
        ['FL-033'=>$courier,'FL-098'=>$store,'FL-102'=>$orchard,'FL-094'=>$trace]=$this->provision('S11');
        $cfg=$this->api($orchard,'/api/setup',['orchard_name'=>'Studio','bin_prefix'=>'BIN','pick_prefix'=>'PICK',
            'receipt_prefix'=>'RCP','weight_unit'=>'kg','currency'=>'AUD','seed_default_grades'=>true,'version'=>1]);
        $block=$this->api($orchard,'/api/blocks',['block_code'=>'N-11','name'=>'North','variety'=>'Apple'])['block']['id'];
        $crew=$this->api($orchard,'/api/crews',['crew_code'=>'C-11','name'=>'Team','picker_count'=>3])['crew']['id'];
        $bin=$this->api($orchard,'/api/bins',['bin_code'=>'BIN-11','tare_weight_g'=>40000,'capacity_kg'=>450])['bin']['id'];
        $pick=$this->api($orchard,'/api/picks',['docket_code'=>'PICK-11','bin_id'=>$bin,'block_id'=>$block,'crew_id'=>$crew,
            'pick_date'=>'2026-10-15'])['pick']['id'];
        if ($dispatch) {
            $this->api($store,'/api/setup',['warehouse_name'=>'Studio','location_name'=>'Studio','currency'=>'AUD',
                'quantity_unit'=>'units','version'=>1,'auto_create_replenishment'=>false]);
            $addBin=fn($code,$zone)=>$this->api($store,'/api/bins',['bin_code'=>$code,'zone'=>$zone,'aisle'=>'N'])['bin']['id'];
            $reserve=$addBin('Harvest','reserve');
            $face=$addBin('Packing','pick_face');
            $box=$this->api($store,'/api/skus',['sku_code'=>'BIN-11','name'=>'Harvest bin','uom'=>'bin','default_pick_bin_id'=>$face])['sku']['id'];
            $this->api($store,'/api/balances/adjust',['bin_id'=>$reserve,'sku_id'=>$box,'delta_qty'=>1,'reason'=>'Counted before transfer']);
            $day='2026-10-15';
            $pending=$this->api($store,'/api/transfers',['sku_id'=>$box,'from_bin_id'=>$reserve,'to_bin_id'=>$face,
                'requested_qty'=>1,'transfer_date'=>$day,'due_date'=>$day])['transfer'];
            $this->api($orchard,"/api/picks/$pick/mark-picked",[]);
            $this->review('C364',$orchard,$store,['confirmedTrace'=>true]);
            self::assertSame(1,$this->scalar($store,"SELECT count(*) FROM transfers WHERE status='pending' AND transferred_qty=0"));
            $this->api($store,"/api/transfers/{$pending['id']}/complete",['completed_date'=>$day]);
        }
        $data=['receipt_code'=>'RCP-11','pick_id'=>$pick,'received_date'=>'2026-10-15','gross_weight_g'=>440000,
            'tare_weight_g'=>40000,'weighbridge_ticket_ref'=>'WB-011'];
        $receipt=$this->submit($orchard,'/api/receipts',$data,'harvest-ST11-001',201)['receipt'];
        self::assertSame($receipt['id'],$this->submit($orchard,'/api/receipts',$data,'harvest-ST11-001',201)['receipt']['id']);
        $this->submit($orchard,'/api/receipts',['receipt_code'=>'RCP-12','weighbridge_ticket_ref'=>'WB-012']+$data,'harvest-ST11-002',409);
        self::assertSame(400000,$this->scalar($orchard,"SELECT sum(net_weight_g) FROM receipts WHERE status='active'"));
        $grade=array_column($cfg['grades'],'id','category')['packed'];
        $this->api($orchard,"/api/receipts/{$receipt['id']}/grades",['grade_id'=>$grade,'weight_g'=>400000,'cartons_count'=>20]);
        $this->api($trace,'/api/setup',['producer_name'=>'Studio','lot_prefix'=>'LOT','default_input_unit'=>'g',
            'default_output_unit'=>'packs','currency'=>'AUD','version'=>1]);
        $this->api($trace,'/api/lots',['lot_code'=>'LOT-011','material_name'=>'Packed apples','supplier_name'=>'Studio',
            'supplier_lot_ref'=>'RCP-11','received_date'=>'2026-10-15','qty_received_mu'=>400000000,'unit'=>'g']);
        $this->review('C144',$orchard,$trace,['confirmedTrace'=>true]);
        self::assertSame(400000000,$this->scalar($trace,"SELECT sum(qty_received_mu) FROM lots WHERE status='active' AND unit='g'"));
        if (!$dispatch) return;
        $sku=$this->api($store,'/api/skus',['sku_code'=>'APPLES-11','name'=>'Packed apples','uom'=>'g','default_pick_bin_id'=>$face])['sku']['id'];
        $this->api($store,'/api/balances/adjust',['bin_id'=>$face,'sku_id'=>$sku,'delta_qty'=>400000,'reason'=>'Weighed RCP-11']);
        $balance=$this->scalar($store,"SELECT id FROM balances WHERE sku_id=(SELECT id FROM skus WHERE sku_code='APPLES-11')");
        $facts=$this->lookup('C358',$trace,$store,['target'=>$balance,'factoryMatch'=>true,'zone'=>'UTC','checkPeriodConfirmed'=>true]);
        self::assertStringContainsString('400000.000',json_encode($facts));
        $order=$this->api($store,'/api/orders',['customer_name'=>'Market','order_date'=>$day,'due_date'=>$day,
            'lines'=>[['sku_id'=>$sku,'ordered_qty'=>400000]]])['order'];
        $wave=$this->api($store,'/api/waves',['title'=>'Harvest','wave_date'=>$day,'order_ids'=>[$order['id']]])['wave']['id'];
        $line=['line_id'=>$order['lines'][0]['id'],'bin_id'=>$face,'qty_taken'=>400000,'picked_date'=>$day];
        $path="/api/waves/$wave/picks";
        $done=$this->submit($store,$path,$line,'dispatch-apple-01',201);
        self::assertSame($done['pick']['id'],$this->submit($store,$path,$line,'dispatch-apple-01',201)['pick']['id']);
        self::assertSame(0,$done['pick']['stock_after_qty']);
        $this->api($store,"/api/waves/$wave/complete",[]);
        $this->api($courier,'/api/setup',['depot_name'=>'Studio','currency'=>'AUD','weight_unit'=>'kg','version'=>1,
            'service_areas'=>['North']]);
        $this->api($courier,'/api/consignments',['external_ref_id'=>(string)$order['id'],'sender_name'=>'Studio','recipient_name'=>'Market',
            'pickup_address'=>'Packing shed','delivery_address'=>'North Market','service_area'=>'North','booked_on'=>$day,
            'delivery_fee_cents'=>7000,'parcels'=>[['parcel_barcode'=>'PAL-11','description'=>'Pallet of 20 cartons','weight_grams'=>400000]]]);
        $this->review('C360',$store,$courier,['confirmedHandoff'=>true,'confirmedPrivate'=>true,'confirmedServiceReview'=>true,
            'evidenceRef'=>'PAL-11']);
        self::assertSame(1,$this->scalar($courier,"SELECT count(*) FROM consignments WHERE status='booked'"));
        self::assertSame(1,$this->scalar($store,"SELECT count(*) FROM orders WHERE status='picked'"));
    }
}
