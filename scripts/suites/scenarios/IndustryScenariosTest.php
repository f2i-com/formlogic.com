<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\FinanceInbox;
use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/InstalledScenarioFixture.php';

final class IndustryScenariosTest extends TestCase
{
    use InstalledScenarioFixture;

    public function testS25SignedEstimateAndReviewedBenchmark(): void
    {
        $_ENV['SUITES_FINANCE_REVIEW']='1';
        ['FL-242'=>$quotes,'FL-250'=>$costs] = $this->provision('S25');
        $reviewer = $this->assign($quotes,$costs);
        $period = gmdate('Y-m-d',strtotime('last day of previous month UTC'));
        $finance = fn($id)=>['confirmedFinance'=>true,'evidenceRef'=>'SHELF-001','financePeriod'=>$period,
            'reviewerId'=>$reviewer]+(FinanceInbox::isPrivate($id)?['confirmedPrivate'=>true]:[]);
        $this->api($quotes,'/api/setup',['business_name'=>'Studio','currency'=>'AUD','date_format'=>'DD/MM/YYYY',
            'quantity_unit'=>'each','tax_rate_bps'=>1000,'default_validity_days'=>30,
            'default_deposit_pct'=>25,'quote_prefix'=>'WEST']);
        $this->api($costs,'/api/setup',['business_name'=>'Studio','currency'=>'AUD','date_format'=>'DD/MM/YYYY',
            'cost_categories'=>['Labour','Materials'],'labour_rates'=>[['role'=>'Lead','rate_cents_per_hour'=>10000]],
            'default_labour_rate_cents'=>10000,'target_margin_pct'=>32,'setup_completed'=>true]);
        $expire = gmdate('Y-m-d',time()+86400*30);
        $draft = function ($code) use ($quotes,$expire) {
            $id = $this->api($quotes,'/api/quotes',['quote_code'=>"WEST-$code",'title'=>'Install shelving',
                'customer_name'=>'Example','valid_until'=>$expire])['quote']['id'];
            $version = $this->api($quotes,'/api/versions',['quote_id'=>$id,'version_code'=>"V-$code",'label'=>'First',
                'issued_date'=>gmdate('Y-m-d'),'valid_until'=>$expire,'tax_rate_bps'=>1000])['version']['id'];
            return [$id,$version];
        };
        [$id,$version] = $draft('001');
        $package = $this->api($quotes,'/api/packages',['version_id'=>$version,'package_code'=>'WEST-STD',
            'tier_name'=>'Standard','inclusions_text'=>'Supply and install','base_price_cents'=>50000,
            'cost_price_cents'=>28000,'is_recommended'=>true])['package']['id'];
        $this->api($quotes,"/api/quotes/$id/send",[]);
        $signed = $this->api($quotes,"/api/quotes/$id/accept",['version_id'=>$version,'package_id'=>$package,
            'options'=>[],'accepted_by_name'=>'Example'])['quote'];
        self::assertSame(55000,$signed['accepted_total_cents']);
        $job = fn($n)=>$this->api($costs,'/api/jobs',['job_code'=>"JOB-$n",'title'=>'Shelving','customer_name'=>'Example',
            'accepted_estimate_cents'=>50000,'invoice_status'=>'unpaid','profit_benchmark_tag'=>'SHELVES'])['data'];
        $first = $job(1);
        $facts = $this->review('C294',$quotes,$costs,$finance('C294'));
        self::assertSame(50000,$facts['net_minor']);
        self::assertSame(5000,$facts['tax_minor']);
        self::assertSame('AUD',$facts['currency']);
        $costCount = fn()=>$this->native->withDatabase($costs,fn(PDO $db)=>(int)$db->query('SELECT COUNT(*) FROM cost_lines')->fetchColumn(),true);
        self::assertSame(0,$costCount());
        for ($index=0;$index<3;$index++) {
            $row = $index===0 ? $first : $job($index+1);
            $key = $row['id'];
            $cost = 30000 + $index*1000;
            $this->api($costs,'/api/cost-lines',['job_id'=>$key,'line_code'=>"COST-$index",'category'=>'Materials',
                'description'=>'Panels','incurred_date'=>$period,'actual_qty'=>1,'unit'=>'each','unit_cost_cents'=>$cost]);
            $profit = $this->api($costs,"/api/jobs/$key/profitability")['data'];
            self::assertSame(50000-$cost,$profit['gross_profit_cents']);
            $this->api($costs,"/api/jobs/$key/complete",['version'=>$row['version']]);
            $review = $this->api($costs,'/api/reviews',['job_id'=>$key,'review_code'=>"REVIEW-$index",'review_date'=>$period])['data'];
            $this->api($costs,"/api/reviews/{$review['id']}/finalise",['version'=>$review['version']]);
        }
        [, $future] = $draft('002');
        $option = $this->api($quotes,'/api/options',['version_id'=>$future,'option_code'=>'SHELVES','unit'=>'job',
            'name'=>'Shelving','unit_price_cents'=>56000])['option'];
        $facts = $this->review('C302',$costs,$quotes,$finance('C302')+['confirmedAggregate'=>true]);
        self::assertSame('SHELVES',$facts['service_code']);
        self::assertSame(31000,$facts['unit_cost_minor']);
        self::assertSame(3,$costCount());
        self::assertSame($option,$this->api($quotes,"/api/options/{$option['id']}")['option']);
        self::assertSame($signed,$this->api($quotes,"/api/quotes/$id")['quote']);
    }

    public function testS08OneCakeOneBatchAndOneStagedPickup(): void
    {
        $_ENV['SUITES_ASSET_REVIEW']='1';
        ['FL-071'=>$oven,'FL-072'=>$cakes,'FL-244'=>$pickup] = $this->provision('S08');
        $day = gmdate('Y-m-d',time()+86400*10);
        $this->api($cakes,'/api/setup',['version'=>1,'bakery_name'=>'Studio','currency'=>'AUD','date_format'=>'DD/MM/YYYY',
            'size_unit'=>'cm','default_deposit_percent'=>0,'gst_percent'=>10,'default_delivery_fee_cents'=>0]);
        $this->api($oven,'/api/setup',['version'=>1,'bakery_name'=>'Studio','currency'=>'AUD','date_format'=>'DD/MM/YYYY',
            'weight_unit'=>'kg','gst_percent'=>10,'order_cutoff_time'=>'15:00','cutoff_lead_days'=>1,'delivery_fee_cents'=>0,
            'delivery_rounds'=>['Pickup']]);
        $counter = $this->api($pickup,'/api/setup',['version'=>1,'org_name'=>'Studio','store_location'=>'Studio',
            'default_slots_csv'=>'09:00-11:00 Morning (10)','default_shelves_csv'=>'C-01 Chilled','hold_days'=>1,
            'require_id_check'=>true,'weight_unit'=>'kg','date_format'=>'DD/MM/YYYY','currency'=>'AUD','load_demo'=>false]);
        $slot = $this->api($pickup,'/api/slots',['slot_code'=>'SLOT-01','slot_date'=>$day,'start_time'=>'09:00',
            'end_time'=>'11:00','label'=>'Event pickup','max_orders'=>1])['slot']['id'];
        $flavour = $this->api($cakes,'/api/flavours',['flavour_code'=>'LEMON','flavour_name'=>'Lemon',
            'sponge_type'=>'Vanilla','filling_description'=>'Lemon curd','allergens_csv'=>'gluten,eggs'])['flavour']['id'];
        $order = $this->api($cakes,'/api/orders',['order_number'=>'CAKE-01','customer_name'=>'Private example',
            'event_type'=>'wedding','event_date'=>$day,'pickup_date'=>$day,'pickup_time'=>'10:00',
            'fulfilment_type'=>'pickup','servings_target'=>40,'tiers'=>[['tier_index'=>1,'tier_size_label'=>'25cm',
                'diameter_mm'=>250,'height_mm'=>100,'shape'=>'round','servings'=>40,'flavour_id'=>$flavour,
                'finish_style'=>'buttercream','tier_price_cents'=>25000]]])['order']['id'];
        $design = $this->api($cakes,"/api/orders/$order/revisions",['theme_title'=>'Botanical',
            'revision_summary'=>'Ivory with green leaves','finish_spec'=>'Buttercream'])['revision']['id'];
        $approval = $this->api($cakes,"/api/revisions/$design/approve",['decided_by_name'=>'Private example']);
        self::assertSame('design_approved',$approval['order']['status']);
        $production = $this->review('C108',$cakes,$oven);
        self::assertSame(40,$production['portions_count']);
        self::assertStringNotContainsString('Private',json_encode($production));
        $batches = fn()=>$this->native->withDatabase($oven,fn(PDO $db)=>(int)$db->query('SELECT COUNT(*) FROM batches')->fetchColumn(),true);
        self::assertSame(0,$batches());

        // The bakery operator books one approved design, not forty cakes.
        $this->api($cakes,"/api/orders/$order/start-production",[]);
        $account = $this->api($oven,'/api/accounts',['account_code'=>'PICKUP','business_name'=>'Pickup'])['account']['id'];
        $product = $this->api($oven,'/api/products',['sku'=>'CAKE-01','product_name'=>'Botanical '.$production['portions_count'].' serves',
            'category'=>'specialty','unit_label'=>'pack','dough_weight_grams'=>1500,'units_per_tray'=>1,
            'wholesale_price_cents'=>25000,'ingredient_cost_cents'=>5000])['product']['id'];
        $this->api($oven,'/api/exceptions',['account_id'=>$account,'product_id'=>$product,'bake_date'=>$day,
            'override_type'=>'set_quantity','override_quantity'=>1]);
        $run = $this->api($oven,'/api/production-runs/lock',['bake_date'=>$day]);
        self::assertCount(1,$run['batches']);
        $batch = $run['batches'][0];
        self::assertSame(1,(int)$batch['total_qty']);
        self::assertSame($product,$batch['product_id']);
        $baked = $this->api($oven,"/api/batches/{$batch['id']}/mark-baked",[]);
        self::assertSame('baked',$baked['batch']['status']);
        $ready = $this->api($cakes,"/api/orders/$order/mark-ready",['bench_card_signed_by'=>'Baker'])['order'];
        self::assertSame('ready',$ready['status']);
        $handoff = $this->review('C109',$cakes,$pickup,['confirmedAsset'=>true,'confirmedPrivate'=>true,
            'confirmedHandoff'=>true,'evidenceRef'=>'COUNTER-01']);
        self::assertArrayNotHasKey('box_count',$handoff);
        self::assertStringNotContainsString('Private',json_encode($handoff));
        self::assertNotSame($order,$handoff['order_ref']);
        self::assertSame($production['due_at'],$handoff['pickup_at']);

        // The authorised counter operator resolves the customer locally and stages a single box.
        $orders = fn()=>$this->native->withDatabase($pickup,fn(PDO $db)=>(int)$db->query('SELECT COUNT(*) FROM orders')->fetchColumn(),true);
        self::assertSame(0,$orders());
        $local = $this->api($pickup,'/api/orders',['order_code'=>'COLLECT-01','slot_id'=>$slot,
            'customer_name'=>'Private example','external_order_ref'=>$handoff['order_ref'],
            'lines'=>[['sku'=>'CAKE-01','item_name'=>'Botanical cake','quantity'=>1,'unit'=>'box','weight_grams'=>1500]]]);
        $packed = $this->api($pickup,'/api/bags',['bag_code'=>'BOX-01','order_id'=>$local['order']['id'],
            'shelf_id'=>$counter['shelves_seeded'][0]['id'],'bag_label'=>'One cake','line_ids'=>[$local['lines'][0]['id']],
            'weight_grams'=>1500,'seal_tag'=>'COOL-01']);
        self::assertSame('staged',$packed['bag']['status']);
        self::assertSame('packed_ready',$packed['order']['status']);
        self::assertSame(1,$orders());
        self::assertSame(1,$batches());
        $dashboard = $this->home->show($this->user,$this->suite);
        self::assertFalse(array_column($dashboard['connections'],null,'id')['C107']['enabled']);
        $deliveries = $this->db->prepare("SELECT COUNT(*) FROM workspace_links l JOIN workspace_events e ON e.link_id=l.id
            WHERE l.business_id=? AND l.recipe='C107'");
        $deliveries->execute([$this->business]);
        self::assertSame(0,(int)$deliveries->fetchColumn());
        self::assertSame('pickup',$this->api($cakes,"/api/orders/$order")['order']['fulfilment_type']);
    }

    public function testS03IssuedDrawingChangesAfterCabinetryApproval(): void
    {
        ['FL-021'=>$builder,'FL-022'=>$architect,'FL-025'=>$workshop] = $this->provision('S03');
        $this->api($architect,'/api/setup',['version'=>1,'practice_name'=>'Studio','currency'=>'AUD','date_format'=>'DD/MM/YYYY',
            'default_sheet_size'=>'A1','revision_scheme'=>'alpha','disciplines'=>[['code'=>'A','name'=>'Architectural']],
            'recipient_roles'=>[['role_title'=>'Builder','default_format'=>'PDF Digital']]]);
        $category = 'Joinery & Benchtops';
        $this->api($builder,'/api/setup',['version'=>1,'business_name'=>'Studio','currency'=>'AUD','date_format'=>'DD/MM/YYYY',
            'area_unit'=>'sqm','room_templates'=>[['name'=>'Kitchen','floor_level'=>'Ground']],
            'default_allowances'=>[['room_name'=>'Kitchen','category'=>$category,'title'=>'Island benchtop',
                'allowance_cents'=>450000,'allowance_type'=>'provisional_sum','unit_label'=>'package']]]);
        $this->api($workshop,'/api/setup',['business_name'=>'Studio','default_unit'=>'mm','default_sheet_length_mm'=>2400,
            'default_sheet_width_mm'=>1200,'default_kerf_mm'=>4,'default_waste_pct'=>12,'currency'=>'AUD','date_format'=>'DD/MM/YYYY']);
        $project = ['project_code'=>'TEST-01','client_name'=>'Private client','site_address'=>'Private site'];
        $build = $this->api($builder,'/api/projects',$project+['suburb'=>'West','selection_deadline'=>'2026-07-31'])['project']['id'];
        $site = $this->api($architect,'/api/projects',$project+['project_name'=>'Kitchen','project_stage'=>'Tender'])['project']['id'];
        $drawing = $this->api($architect,"/api/projects/$site/drawings",['sheet_number'=>'A101','title'=>'Island plan',
            'discipline'=>'Architectural','sheet_size'=>'A1','scale_label'=>'1:50','initial_revision_code'=>'A',
            'initial_revision_date'=>'2026-06-10','initial_change_summary'=>'Initial layout','initial_file_ref'=>'Kitchen_A.pdf'])['drawing'];
        $sheet = $drawing['id'];
        $recipient = $this->api($architect,"/api/projects/$site/recipients",['recipient_code'=>'BUILDER','full_name'=>'Private builder',
            'organisation'=>'Studio','role_title'=>'Builder','email'=>'builder@example.test','delivery_format'=>'PDF Digital'])['recipient']['id'];
        $issue = function ($rev,$letter,$day) use ($architect,$site,$sheet,$recipient) {
            $request = $this->api($architect,"/api/projects/$site/issues",['transmittal_ref'=>"TR-01-$letter",
                'issue_title'=>"Kitchen $letter",'purpose'=>'for_information','issue_date'=>$day,'delivery_method'=>'digital_pdf',
                'items'=>[['drawing_id'=>$sheet,'revision_id'=>$rev,'copies_count'=>1]],'recipient_ids'=>[$recipient]])['issue'];
            $this->api($architect,"/api/issues/{$request['id']}/issue",[]);
        };
        $issue($drawing['current_revision_id'],'A','2026-06-11');
        $room = $this->api($builder,"/api/projects/$build/rooms",['room_code'=>'KITCHEN','name'=>'Kitchen','floor_level'=>'Ground'])['room']['id'];
        $allowance = $this->api($builder,"/api/projects/$build/allowances",['room_id'=>$room,'allowance_code'=>'ISLAND','category'=>$category,
            'allowance_type'=>'provisional_sum','title'=>'Kitchen island','allowance_cents'=>450000,'unit_qty'=>'1.0',
            'unit_label'=>'package','selection_due_date'=>'2026-07-30'])['allowance']['id'];
        $choose = function ($letter,$cost) use ($builder,$category,$allowance) {
            $product = $this->api($builder,'/api/products',['sku'=>"ISLAND-$letter",'supplier_name'=>'Joinery',
                'category'=>$category,'name'=>"Island $letter",'unit_price_cents'=>$cost,'unit_label'=>'package'])['product']['id'];
            return $this->api($builder,"/api/allowances/$allowance/choices",['product_id'=>$product,'qty'=>'1.0',
                'client_notes'=>"Request review against A101 revision $letter"])['choice'];
        };
        $first = $choose('A',465000);
        $approval = $this->api($builder,"/api/choices/{$first['id']}/approve",['notes'=>'Approve against A101-A'])['approval'];
        self::assertSame(465000,(int)$approval['selected_total_cents_snapshot']);
        $frozen = $this->api($builder,"/api/projects/$build/freeze",['notes'=>'Freeze approved cabinetry']);
        self::assertSame(1,(int)$frozen['frozen_count']);
        $review = $this->review('C039',$builder,$workshop);
        self::assertArrayHasKey('choice_ref',$review);
        self::assertStringNotContainsString('Private',json_encode($review));

        // Freezing increments the project version. Match this exact frozen project.
        [$q] = $this->activate('C041',$architect,$builder,[]);
        $read = fn()=>$this->runAs($builder,$this->user,'inspect',$q)['state']['references'];
        $before = $read();
        self::assertCount(1,$before);
        self::assertStringNotContainsString('Private',json_encode($before));

        $next = $this->api($architect,"/api/drawings/$sheet/revisions",['revision_code'=>'B','revision_date'=>'2026-06-18',
            'change_summary'=>'Extend kitchen island by 300 mm','file_ref'=>'Kitchen_B.pdf'])['drawing'];
        self::assertSame('B',$next['current_revision_code']);
        self::assertSame([],$read(),'Suppress the old issued drawing while the new revision remains unissued.');
        $issue($next['current_revision_id'],'B','2026-06-19');
        $after = $read();
        self::assertCount(1,$after);
        self::assertSame($before[0]['drawing_ref'],$after[0]['drawing_ref']);
        self::assertNotSame($before[0]['revision_ref'],$after[0]['revision_ref']);

        // A project-only drawing lookup cannot revise a signed choice. The builder submits the change.
        $change = $choose('B',480000);
        self::assertSame('revision_requested',$change['status']);
        self::assertSame(1,(int)$change['is_late_change']);
        $decline = $this->api($builder,"/api/choices/{$change['id']}/decline",['notes'=>'Await new dimensional check']);
        self::assertSame('frozen',$decline['allowance']['status']);
        $this->native->withDatabase($builder,static function (PDO $db) use ($approval,$first) {
            $rows = $db->query("SELECT p.id,p.selected_total_cents_snapshot,c.id choice,c.status FROM approvals p
                JOIN choices c ON c.id=p.choice_id WHERE p.decision='approved'")->fetchAll(PDO::FETCH_ASSOC);
            self::assertCount(1,$rows);
            self::assertSame($approval['id'],$rows[0]['id']);
            self::assertSame(465000,(int)$rows[0]['selected_total_cents_snapshot']);
            self::assertSame($first['id'],$rows[0]['choice']);
            self::assertSame('frozen',$rows[0]['status']);
        },true);
        self::assertSame(0,$this->native->withDatabase($workshop,fn(PDO $db)=>(int)$db->query('SELECT COUNT(*) FROM batches')->fetchColumn(),true));
        $this->runAs($builder,$this->user,'pause',$q);
        $this->denied('stale_revision',$read);
    }

    public function testS19ApprovedActionAndPendingVolunteerRequest(): void
    {
        ['FL-185'=>$committee,'FL-182'=>$roster] = $this->provision('S19');
        $this->api($committee,'/api/setup',['version'=>1,'org_name'=>'Studio','default_location'=>'Hall',
            'default_committee_name'=>'Outreach','default_quorum'=>2,'default_meeting_duration_min'=>60,
            'agenda_sections_csv'=>'General Business','action_due_days_default'=>14,'auto_carry_forward'=>true,
            'duration_unit'=>'minutes','currency'=>'AUD','date_format'=>'DD/MM/YYYY','load_demo'=>false]);
        $board = $this->api($committee,'/api/committees',['committee_code'=>'OUT','name'=>'Outreach',
            'quorum_count'=>2,'meeting_cadence'=>'monthly','default_location'=>'Hall'])['committee']['id'];
        $member = $this->api($committee,'/api/members',['member_code'=>'SEC','committee_id'=>$board,'full_name'=>'Private name',
            'committee_role'=>'secretary'])['member']['id'];
        $day = gmdate('Y-m-d');
        $duty = gmdate('Y-m-d',time()+86400*5);
        $meeting = $this->api($committee,'/api/meetings',['meeting_code'=>'OUT-01','committee_id'=>$board,
            'title'=>'Open day planning','meeting_date'=>$day,'start_time'=>'09:00','duration_min'=>60,
            'quorum_required'=>2,'attendees_present_count'=>2])['meeting']['id'];
        $this->api($committee,'/api/agenda-items',['meeting_id'=>$meeting,'section_name'=>'General Business',
            'title'=>'Volunteer cover','allocated_min'=>10,'decision_summary'=>'Request a greeter']);
        $this->api($committee,"/api/meetings/$meeting/start-session",['attendees_present_count'=>2]);
        $this->api($committee,'/api/actions',['committee_id'=>$board,'origin_meeting_id'=>$meeting,
            'assigned_member_id'=>$member,'title'=>'Request a greeter','due_date'=>$duty,'priority'=>'normal']);
        $approval = $this->api($committee,"/api/meetings/$meeting/approve-minutes",['approved_date'=>$day,
            'minutes_summary'=>'Request a greeter for open day.']);
        self::assertSame('minutes_approved',$approval['meeting']['status']);
        self::assertSame(1,(int)$approval['edition']['actions_recorded_count']);

        $this->api($roster,'/api/setup',['version'=>1,'org_name'=>'Studio','primary_hub_name'=>'Studio',
            'currency'=>'AUD','date_format'=>'DD/MM/YYYY','distance_unit'=>'km','default_roles'=>['Greeter'],
            'default_min_coverage'=>1,'travel_buffer_minutes'=>0,'load_demo'=>false]);
        $site = $this->api($roster,'/api/sites',['site_code'=>'HALL','name'=>'Hall','default_min_coverage'=>1])['site']['id'];
        $skill = $this->api($roster,'/api/skills',['skill_code'=>'GREETER','name'=>'Greeter','category'=>'role'])['skill']['id'];
        $shift = $this->api($roster,'/api/shifts',['shift_code'=>'OPEN-01','site_id'=>$site,'title'=>'Welcome desk',
            'role_required'=>'Greeter','required_skill_id'=>$skill,'shift_date'=>$duty,'start_time'=>'09:00',
            'end_time'=>'10:00','required_volunteers'=>1,'max_volunteers'=>1])['shift'];
        $this->api($roster,"/api/shifts/{$shift['id']}/publish",['version'=>$shift['version']]);
        $review = $this->review('C236',$committee,$roster,['confirmedDuty'=>true]);
        self::assertSame($duty,$review['shift_date']);
        self::assertSame(60,$review['duration_min']);
        self::assertStringNotContainsString('Private',json_encode($review));
        $assignments = fn()=>$this->native->withDatabase($roster,fn(PDO $db)=>(int)$db->query('SELECT COUNT(*) FROM assignments')->fetchColumn(),true);
        self::assertSame(0,$assignments());

        $volunteer = $this->api($roster,'/api/volunteers',['volunteer_code'=>'VOL-01','full_name'=>'Private volunteer',
            'primary_role'=>'Greeter'])['volunteer']['id'];
        $request = $this->api($roster,'/api/requests',['volunteer_id'=>$volunteer,'shift_id'=>$shift['id'],
            'preferred_role'=>'Greeter','notes'=>'Available to help'])['request'];
        self::assertSame('pending',$request['status']);
        self::assertSame(0,$assignments());
    }

    public function testS09SpecialOrderPickupIsHistoryOnly(): void
    {
        $_ENV['SUITES_ASSET_REVIEW']='1';
        ['FL-087'=>$bookshop,'FL-244'=>$pickup,'FL-247'=>$returns] = $this->provision('S09');
        $today = gmdate('Y-m-d');
        $next = gmdate('Y-m-d',time()+86400*3);
        $settings = $this->api($bookshop,'/api/setup',['shop_name'=>'Studio','currency'=>'AUD','date_format'=>'DD/MM/YYYY',
            'default_hold_days'=>7,'default_gst_bps'=>1000,'default_deposit_bps'=>0,'hold_shelf_slots'=>'Desk',
            'initial_supplier'=>['name'=>'Books','account_number'=>'TRADE-01','lead_time_days'=>1]]);
        $supplier = $settings['suppliers'][0]['id'];
        $title = $this->api($bookshop,'/api/titles',['isbn'=>'9780670079872','title'=>'Example title',
            'preferred_supplier_id'=>$supplier,'rrp_cents'=>4000,'binding'=>'hardback'])['title']['id'];
        $reader = $this->api($bookshop,'/api/readers',['full_name'=>'Private reader',
            'email'=>'reader@example.test','contact_preference'=>'email'])['reader']['id'];
        $request = $this->api($bookshop,'/api/requests',['title_id'=>$title,'reader_id'=>$reader,
            'request_date'=>$today,'qty_requested'=>1])['request'];
        $line = $this->api($bookshop,'/api/purchase-lines',['title_id'=>$title,'supplier_id'=>$supplier,
            'order_date'=>$today,'expected_date'=>$today,'qty_ordered'=>1,'unit_wholesale_cost_cents'=>2000])['purchase_line']['id'];
        $arrival = $this->api($bookshop,'/api/arrivals',['title_id'=>$title,'purchase_line_id'=>$line,
            'received_date'=>$today,'qty_arrived'=>1,'delivery_docket'=>'DOCKET-1','shelf_slot'=>'Desk']);
        self::assertSame([$request['id']],array_column($arrival['holds_created'],'request_id'));

        $counter = $this->api($pickup,'/api/setup',['version'=>1,'org_name'=>'Studio','store_location'=>'Studio',
            'default_slots_csv'=>'09:00-11:00 Morning (10)','default_shelves_csv'=>'A-01 Ambient','hold_days'=>7,
            'require_id_check'=>true,'weight_unit'=>'kg','date_format'=>'DD/MM/YYYY','currency'=>'AUD','load_demo'=>false]);
        $slot = $this->api($pickup,'/api/slots',['slot_code'=>'BOOKS-01','slot_date'=>$next,'start_time'=>'09:00',
            'end_time'=>'11:00','label'=>'Book pickup','max_orders'=>1])['slot']['id'];
        $scope = ['confirmedAsset'=>true,'confirmedPrivate'=>true];
        $handoff = $this->review('C353',$bookshop,$pickup,$scope+['confirmedHandoff'=>true,'evidenceRef'=>'DESK-01','target'=>$slot]);
        self::assertStringNotContainsString('Private',json_encode($handoff));
        self::assertNotSame($request['id'],$handoff['order_ref']);
        $order = $this->api($pickup,'/api/orders',['order_code'=>'COLLECT-01','slot_id'=>$slot,
            'customer_name'=>'Private reader','external_order_ref'=>$handoff['order_ref'],'order_total_cents'=>4000,
            'payment_status'=>'prepaid','payment_ref'=>'PAID-01','lines'=>[['sku'=>'BOOK-01','item_name'=>'Example title',
                'quantity'=>1,'unit'=>'book','weight_grams'=>250,'unit_price_cents'=>4000]]]);
        $packed = $this->api($pickup,'/api/bags',['bag_code'=>'BAG-01','order_id'=>$order['order']['id'],
            'shelf_id'=>$counter['shelves_seeded'][0]['id'],'bag_label'=>'One book','line_ids'=>[$order['lines'][0]['id']],
            'weight_grams'=>250,'seal_tag'=>'BOOK-01']);
        self::assertSame('staged',$packed['bag']['status']);
        self::assertSame('packed_ready',$packed['order']['status']);
        $collected = $this->api($pickup,"/api/orders/{$order['order']['id']}/collect",['collector_name'=>'Private reader',
            'collector_relationship'=>'customer','verification_method'=>'collection_ref_and_id',
            'collection_ref_presented'=>$order['order']['collection_ref']]);
        self::assertSame('collected',$collected['order']['status']);
        self::assertCount(1,$collected['handovers']);

        $this->api($returns,'/api/setup',['version'=>1,'business_name'=>'Studio','currency'=>'AUD','date_format'=>'DD/MM/YYYY',
            'default_warranty_months'=>12,'weight_unit'=>'kg','return_address'=>'Returns desk']);
        $sale = $this->api($returns,'/api/orders',['order_code'=>$order['order']['order_code'],'customer_name'=>'Private reader',
            'order_date'=>$today,'delivered_date'=>$today,'order_total_cents'=>4000])['order'];
        self::assertSame('fulfilled',$sale['status']);
        $history = $this->review('C296',$pickup,$returns,$scope+['evidenceRef'=>'HANDOVER-01']);
        self::assertArrayHasKey('handover_ref',$history);
        self::assertStringNotContainsString('Private',json_encode($history));
        $this->native->withDatabase($returns,static function(PDO $db) {
            self::assertSame(0,(int)$db->query('SELECT COUNT(*) FROM requests')->fetchColumn());
            self::assertSame(0,(int)$db->query('SELECT COUNT(*) FROM decisions')->fetchColumn());
        },true);
    }

    /** A member's role label is not a verified supervisor identity in FL-111. */
    public function testS12NamedMemberCannotCloseCriticalAction(): void
    {
        ['FL-111'=>$shift,'FL-113'=>$workshop] = $this->provision('S12');
        $this->api($shift,'/api/setup',['version'=>1,'site_name'=>'Studio','site_code'=>'WEST',
            'initial_areas'=>[['area_code'=>'PIT-N','name'=>'North pit','zone_type'=>'pit']]]);
        $area = $this->native->withDatabase($shift,fn(PDO $db)=>$db->query("SELECT id FROM areas WHERE area_code='PIT-N'")->fetchColumn(),true);
        $day = $this->api($shift,'/api/shifts',['shift_code'=>'TEST-D','shift_date'=>'2026-04-10','shift_type'=>'day',
            'crew_name'=>'Crew A','supervisor_name'=>'Alex','start_time'=>'06:00','end_time'=>'18:00'])['shift'];
        $action = $this->api($shift,'/api/actions',['shift_id'=>$day['id'],'area_id'=>$area,'title'=>'Steering fault',
            'equipment_tag'=>'TRUCK-01','category'=>'mechanical','priority'=>'critical','original_owner_name'=>'Alex',
            'raised_by'=>'Alex','due_date'=>'2026-04-12'])['action'];
        $path = "/api/actions/{$action['id']}";
        $before = $this->api($shift,$path)['action'];
        $member = $this->assign($shift,$workshop);
        $q = $this->db->prepare("SELECT role_id FROM app_users WHERE app_id=? AND user_id=? AND status='active'");
        $q->execute([$shift,$member]);
        $role = $q->fetchColumn();
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/D',$role);
        $this->db->prepare("UPDATE app_roles SET name='Supervisor' WHERE app_id=? AND id=?")->execute([$shift,$role]);
        $who = ['appId'=>$shift,'userId'=>$member,'roleId'=>$role];
        $resolution = ['version'=>$before['version'],'resolved_by'=>'Sam','resolution_notes'=>'Reviewed repair'];
        // NativeAppController supplies the authenticated app membership ID in its trusted context.
        $response = $this->native->containerRequest($shift,[
            'method'=>'POST','path'=>"$path/resolve",'query'=>'',
            'headers'=>(object)['content-type'=>'application/json','idempotency-key'=>bin2hex(random_bytes(12))],
            'bodyBase64'=>base64_encode(json_encode($resolution,JSON_THROW_ON_ERROR)),
        ],['formlogic'=>$who],1);
        self::assertSame(403,$response['status']);
        self::assertSame($before,$this->api($shift,$path)['action']);
        // The source owner can act manually. This is not independent supervisor approval.
        $this->api($shift,"$path/resolve",$resolution);
        $closed = $this->api($shift,$path)['action'];
        self::assertSame('resolved',$closed['status']);
        self::assertSame('Alex',$closed['original_owner_name']);
    }

    public function testS10ReleasedAssemblyExcludesScrapAndHeldGauge(): void
    {
        ['FL-091'=>$factory,'FL-092'=>$bom,'FL-094'=>$trace,'FL-096'=>$labels,'FL-100'=>$gauges] = $this->provision('S10');
        $day = gmdate('Y-m-d');
        $sku = 'ASM-A';
        $this->api($bom,'/api/setup',['business_name'=>'Studio','currency'=>'AUD','date_format'=>'DD/MM/YYYY',
            'unit_system'=>'metric','default_component_unit'=>'ea','default_overhead_pct'=>0,'version'=>1]);
        $revision = $this->api($bom,'/api/products',['product_code'=>$sku,'name'=>'Assembly','product_type'=>'finished',
            'output_unit'=>'kg','target_sell_price_cents'=>50000])['revision']['id'];
        $component = $this->api($bom,'/api/components',['component_code'=>'CMP-BOX','name'=>'Carton',
            'component_type'=>'packaging','unit'=>'ea','unit_cost_cents'=>500])['component']['id'];
        $this->api($bom,"/api/revisions/$revision/lines",['line_type'=>'component','component_id'=>$component,'qty'=>'1']);
        $release = $this->api($bom,"/api/revisions/$revision/release",[]);
        $centre = $this->api($factory,'/api/setup',['factory_name'=>'Studio','site_name'=>'Studio','currency'=>'AUD',
            'initial_work_centre'=>['centre_code'=>'WC-1','name'=>'Packing','daily_capacity_mins'=>480,
                'hourly_labour_cost_cents'=>5000]])['work_centres'][0];
        $product = $this->api($factory,'/api/products',['sku'=>$sku,'name'=>'Assembly','unit_label'=>'kg','sale_price_cents'=>2500,
            'unit_material_cost_cents'=>680])['product'];
        $this->api($factory,'/api/operations',['product_id'=>$product['id'],'work_centre_id'=>$centre['id'],'seq_no'=>10,
            'operation_name'=>'Packing','setup_mins'=>10,'run_mins_per_unit'=>3]);
        $customer = $this->api($factory,'/api/customers',['company_name'=>'Private','contact_name'=>'Private'])['customer']['id'];
        $order = $this->api($factory,'/api/orders',['customer_id'=>$customer,'product_id'=>$product['id'],'planned_qty'=>10,
            'order_date'=>$day,'due_date'=>gmdate('Y-m-d',time()+86400*7),'priority'=>'rush']);
        $scope = ['factoryMatch'=>true,'zone'=>'UTC','checkPeriodConfirmed'=>true];
        $spec = $this->lookup('C134',$bom,$factory,$scope+['effectiveOnRelease'=>true,'evidenceRef'=>'REL-01']);
        self::assertSame(substr($release['revision']['released_at'],0,10),$spec['effective_date']);

        $this->api($trace,'/api/setup',['producer_name'=>'Studio','lot_prefix'=>'LOT','run_prefix'=>'RUN',
            'batch_prefix'=>'BAT','shipment_prefix'=>'SHP','default_input_unit'=>'kg','default_output_unit'=>'kg',
            'currency'=>'AUD','date_format'=>'DD/MM/YYYY','default_gst_bps'=>1000]);
        $run = $this->api($trace,'/api/runs',['run_code'=>'RUN-1','product_name'=>'Assembly','product_sku'=>$sku,
            'run_date'=>$day,'operator_name'=>'Test operator'])['run']['id'];
        $this->api($labels,'/api/setup',['company_name'=>'Studio','currency'=>'AUD','date_format'=>'DD/MM/YYYY',
            'dimension_unit'=>'mm','stock_unit'=>'labels','approval_stages'=>['Artwork QA','Sign-off'],
            'default_languages'=>['en-AU'],'default_sizes'=>['500g'],'version'=>1]);
        $labelProduct = $this->api($labels,'/api/products',['product_code'=>'MAC-01','name'=>'Assembly','brand'=>'Test'])['product']['id'];
        $variant = $this->api($labels,'/api/variants',['product_id'=>$labelProduct,'variant_sku'=>$sku,'size_code'=>'500g',
            'pack_format'=>'Pouch','label_width'=>110,'label_height'=>75])['variant']['id'];
        $label = $this->api($labels,'/api/labels',['product_id'=>$labelProduct,'variant_id'=>$variant,
            'language_code'=>'en-AU','language_name'=>'English','target_market'=>'Australia','placement'=>'Wrap-around'])['label']['id'];
        $artwork = $this->api($labels,"/api/labels/$label/revisions",['artwork_filename'=>'Art.pdf',
            'file_checksum_sha256'=>str_repeat('a',64),'change_summary'=>'Initial release','effective_date'=>$day])['revision']['id'];
        $this->api($labels,"/api/revisions/$artwork/submit",[]);
        foreach (['Artwork QA'=>'in_review','Sign-off'=>'approved'] as $stage=>$status) {
            $result = $this->api($labels,"/api/revisions/$artwork/review",['decision'=>'approved','comments'=>"Checked $stage"]);
            self::assertSame($status,$result['revision']['status']);
        }
        $this->api($labels,'/api/releases',['label_id'=>$label,'revision_id'=>$artwork,'language_code'=>'en-AU',
            'size_code'=>'500g','print_run_code'=>'RUN-1','print_quantity'=>20,'scheduled_print_date'=>$day,
            'required_by_date'=>$day,'print_vendor'=>'Private']);
        $print = $this->lookup('C138',$labels,$trace,$scope);
        self::assertSame($day,$print['effective_date']);

        $this->api($gauges,'/api/setup',['facility_name'=>'Studio','currency_code'=>'AUD','date_format'=>'DD/MM/YYYY',
            'default_unit_system'=>'metric','gauge_categories'=>['Micrometers'],'default_review_interval_days'=>180]);
        $gauge = $this->api($gauges,'/api/gauges',['gauge_code'=>'MIC-100','label_name'=>'Outside micrometer',
            'category'=>'Micrometers','asset_tag'=>'AT-100','serial_number'=>'Private','review_interval_days'=>180])['data'];
        $this->api($gauges,"/api/gauges/{$gauge['id']}/hold",['reason_code'=>'out_of_tolerance','reason_detail'=>'Private',
            'placed_at'=>$day]);
        $hold = $this->lookup('C142',$gauges,$factory,$scope);
        self::assertSame('active',$hold['hold_status']);
        $who = ['appId'=>$gauges,'userId'=>$this->user,'roleId'=>'owner'];
        $body = ['gauge_id'=>$gauge['id'],'workstation_code'=>'WC-1','operator_name'=>'Operator','issued_at'=>$day];
        $blocked = $this->native->containerRequest($gauges,[
            'method'=>'POST','path'=>'/api/loans','query'=>'',
            'headers'=>(object)['content-type'=>'application/json','idempotency-key'=>bin2hex(random_bytes(12))],
            'bodyBase64'=>base64_encode(json_encode($body,JSON_THROW_ON_ERROR)),
        ],['formlogic'=>$who],1);
        self::assertSame(409,$blocked['status']);
        self::assertSame('gauge_on_hold',json_decode(base64_decode($blocked['bodyBase64']),true)['code']);

        // The packing operation proceeds without issuing the held instrument.
        $work = $order['order']['id'];
        $this->api($factory,"/api/orders/$work/release",[]);
        $this->api($factory,"/api/batches/{$order['batches'][0]['id']}/log",['operator_name'=>'QA','good_qty'=>8,
            'rejected_qty'=>2,'rework_qty'=>0,'reject_reason'=>'Damaged packaging','minutes_spent'=>60,'log_date'=>$day]);
        $done = $this->api($factory,"/api/orders/$work/complete",[])['order'];
        self::assertSame(8,$done['finished_stock_qty']);
        self::assertSame(2,$done['total_rejected_qty']);
        $facts = $this->review('C133',$factory,$trace,['confirmedProduction'=>true]);
        self::assertSame('8',$facts['quantity']);
        self::assertSame('kg',$facts['unit']);

        // A trace operator records only the accepted, reviewed quantity.
        $lot = $this->api($trace,'/api/lots',['lot_code'=>'LOT-01','material_name'=>'Assembly components',
            'supplier_name'=>'Private','supplier_lot_ref'=>'S-01','received_date'=>$day,
            'qty_received_mu'=>10000,'unit'=>'kg','unit_cost_cents'=>1200])['lot']['id'];
        $this->api($trace,"/api/runs/$run/start",[]);
        $this->api($trace,"/api/runs/$run/inputs",['lot_id'=>$lot,'qty_used_mu'=>10000]);
        $output = $this->api($trace,"/api/runs/$run/outputs",['batch_code'=>'BAT-01','product_name'=>'Assembly','pack_date'=>$day,
            'qty_produced_mu'=>1000*(int)$facts['quantity'],'unit'=>$facts['unit'],'unit_price_cents'=>2500,'unit_cost_cents'=>1200])['output'];
        self::assertSame(8000,$output['qty_produced_mu']);
        $this->api($trace,"/api/runs/$run/complete",['completed_date'=>$day]);
        self::assertSame(8000,$this->native->withDatabase($trace,fn(PDO $db)=>(int)$db->query('SELECT SUM(qty_produced_mu) FROM outputs')->fetchColumn(),true));
    }
}
