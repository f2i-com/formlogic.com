<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\CollectionReader;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';

final class CollectionTest extends TestCase
{
    use SpecialistFixture;

    private const SLOT='2090-01-03';
    private const STAMP='2026-01-01T00:00:00Z';

    private function context(string $id,string $record,array $refs,array $excluded=[]): array
    {
        [$s,$d,$c]=$this->pair($id);
        $c+=['record'=>$record,'mapped_record'=>$record,'version'=>1,'handoff_only'=>true,'local_contact_resolved'=>true,
            'approved_version'=>true,'period_open'=>true,'duplicates_checked'=>true,'originator'=>'sender','finance_reviewer'=>'receiver'];
        $this->row($d,'slots',['id'=>'slot','slot_code'=>'S-1','label'=>'Counter','slot_date'=>self::SLOT,
            'start_time'=>'09:00','end_time'=>'12:00','max_orders'=>5]);
        if ($id==='C123') $this->row($d,'shelves',['id'=>'shelf','shelf_code'=>'SH-1','capacity_bags'=>5]);
        $c['permitted_fields']=array_values(array_diff($c['permitted_fields'],$excluded));
        foreach ($refs as $name=>$value) $this->bind($c,$name,$value);
        foreach (['slot','shelf'] as $key) $c['local'][$key]=['value'=>$key,'authority'=>$d,'revision'=>1];
        $c['local_revisions']=array_fill_keys(['slot','shelf','slot_ref','ready_at','release_at'],1);
        return [$s,$c];
    }

    private function row(string $app,string $table,array $values): void
    {
        $values+=['created_at'=>self::STAMP];
        if (!in_array($table,['approvals','revisions','arrivals','weights'],true) || ($table==='revisions' && isset($values['client_id']))) {
            $values+=['updated_at'=>self::STAMP];
        }
        $columns=implode(',',array_keys($values));
        $params=implode(',',array_fill(0,count($values),'?'));
        $this->seed($app,"INSERT INTO $table ($columns) VALUES ($params)",array_values($values));
    }

    private function read(array $c): array
    {
        return (new CollectionReader($this->native))->read($c['route'],'propose',$c,$c['permitted_fields']);
    }

    private function preview(array $c,?string $instant=null): void
    {
        $expected=array_column($c['alias_bindings'],'value');
        $fields=array_keys($c['alias_bindings']);
        if ($instant!==null) $fields[]=$instant;
        $payload=$this->read($c);
        self::assertSame($fields,array_keys($payload));
        foreach ($c['alias_bindings'] as $key=>$binding) self::assertSame($binding['value'],$payload[$key]);
        if ($instant!==null) self::assertArrayHasKey('utc',$payload[$instant]);
        $this->denied('missing_mapping',fn()=>$this->read(['local_contact_resolved'=>false]+$c));
        $this->denied('not_permitted',fn()=>$this->read(['handoff_only'=>false]+$c));
        $all=$this->design['connections'][$c['route']]['fields'];
        if ($all!==$c['permitted_fields']) $this->denied('fields_required',fn()=>$this->read(['permitted_fields'=>$all]+$c));
        $this->row($c['destination_install'],'orders',['id'=>'existing','order_code'=>'O-1','slot_id'=>'slot','customer_name'=>'Local',
            'collection_ref'=>'COUNTER-1','external_order_ref'=>$expected[0]]);
        $this->denied('already_staged',fn()=>$this->read($c));
    }

    public function testC016QuarantinedBoxExcluded(): void
    {
        [$s,$c]=$this->context('C016','9003',['hold_ref'=>'9003','box_ref'=>'9002']);
        $this->row($s,'households',['id'=>9001,'member_number'=>'M-1','family_name'=>'Private','primary_contact_name'=>'Private']);
        $this->row($s,'boxes',['id'=>9002,'box_code'=>'B-1','title'=>'Box']);
        $this->row($s,'holds',['id'=>9003,'hold_code'=>'H-1','household_id'=>9001,'box_id'=>9002,'status'=>'ready',
            'requested_on'=>'2090-01-01','ready_on'=>'2090-01-02','expires_on'=>'2090-01-05']);
        $this->preview($c);
        $this->seed($s,"UPDATE boxes SET status='missing_pieces' WHERE id=9002");
        $this->denied('not_collectable',fn()=>$this->read($c));
    }

    public function testC109CurrentCakeApprovalRequired(): void
    {
        [$s,$c]=$this->context('C109','o',['order_ref'=>'o'],['box_count']);
        $this->row($s,'orders',['id'=>'o','order_number'=>'C-1','customer_name'=>'Private','event_date'=>self::SLOT,
            'pickup_date'=>self::SLOT,'pickup_time'=>'09:30','status'=>'ready','bench_card_signed_by'=>'Private']);
        $this->row($s,'designs',['id'=>'d','order_id'=>'o','design_code'=>'D-1']);
        $this->row($s,'revisions',['id'=>'r','design_id'=>'d','order_id'=>'o','revision_number'=>1,'revision_summary'=>'Private','status'=>'approved']);
        $this->row($s,'approvals',['id'=>'a','order_id'=>'o','design_id'=>'d','revision_id'=>'r','revision_number'=>1,
            'decision'=>'approved','is_active'=>1]);
        $this->seed($s,"UPDATE orders SET active_design_id='d',approved_revision_id='r',approved_revision_number=1 WHERE id='o'");
        $this->seed($s,"UPDATE designs SET latest_revision_id='r',latest_revision_number=1 WHERE id='d'");
        $this->preview($c,'pickup_at');
        $this->seed($s,"UPDATE approvals SET is_active=0 WHERE id='a'");
        $this->denied('not_collectable',fn()=>$this->read($c));
    }

    public function testC113RecordedWeightRequired(): void
    {
        [$s,$c]=$this->context('C113','pack',['order_ref'=>'o','pack_ref'=>'pack']);
        $this->row($s,'customers',['id'=>'buyer','customer_code'=>'C-1','full_name'=>'Private']);
        $this->row($s,'orders',['id'=>'o','order_code'=>'O-1','customer_id'=>'buyer','order_date'=>'2090-01-01','collection_date'=>self::SLOT,
            'status'=>'ready_for_collection','ready_at'=>self::STAMP,'recorded_weight_grams'=>3500]);
        $this->row($s,'cuts',['id'=>'cut','cut_code'=>'CUT-1','name'=>'Cut']);
        $this->row($s,'preferences',['id'=>'pref','order_id'=>'o','cut_id'=>'cut','cut_name_snapshot'=>'Cut']);
        $this->row($s,'packs',['id'=>'pack','pack_code'=>'P-1','order_id'=>'o','preference_id'=>'pref','label_text'=>'Private',
            'storage_location'=>'Private','packed_date'=>'2090-01-02','use_by_date'=>'2090-01-04']);
        $this->denied('not_collectable',fn()=>$this->read($c));
        $this->row($s,'weights',['id'=>'w','order_id'=>'o','preference_id'=>'pref','gross_grams'=>3500,'net_grams'=>3500]);
        $this->preview($c,'ready_at');
    }

    public function testC116DonationCannotStageAsPickup(): void
    {
        [$s,$c]=$this->context('C116','box',['box_ref'=>'box'],['quantity','unit']);
        $this->row($s,'plans',['id'=>'plan','plan_code'=>'PL-1','plan_name'=>'Plan']);
        $this->row($s,'hubs',['id'=>'hub','hub_code'=>'HUB-1','hub_name'=>'Hub']);
        $this->row($s,'households',['id'=>'home','household_code'=>'HOME-1','household_name'=>'Private','primary_contact'=>'Private']);
        $base=['household_id'=>'home','plan_id'=>'plan','hub_id'=>'hub'];
        $this->row($s,'shares',['id'=>'share','share_code'=>'SHARE-1','start_date'=>'2089-01-01','end_date'=>'2090-01-31']+$base);
        $this->row($s,'harvests',['id'=>'h','harvest_code'=>'HRV-1','harvest_date'=>'2090-01-02','pickup_date'=>self::SLOT,'week_label'=>'Week 1']);
        $this->row($s,'boxes',['id'=>'box','box_code'=>'BOX-1','harvest_id'=>'h','share_id'=>'share','fulfilment_status'=>'ready']+$base);
        $this->preview($c);
        $this->seed($s,"UPDATE boxes SET fulfilment_status='donated',donated_at=? WHERE id='box'",[self::STAMP]);
        $this->denied('not_collectable',fn()=>$this->read($c));
    }

    public function testC122OnlyCompletedGarment(): void
    {
        [$s,$c]=$this->context('C122','task',['garment_ref'=>'g','order_ref'=>'ticket']);
        $this->row($s,'customers',['id'=>'buyer','customer_code'=>'C-1','full_name'=>'Private']);
        $this->row($s,'services',['id'=>'svc','service_code'=>'SVC-1','service_name'=>'Alter']);
        $this->row($s,'tickets',['id'=>'ticket','ticket_ref'=>'T-1','customer_id'=>'buyer','intake_date'=>'2089-12-11','promised_date'=>self::SLOT]);
        $base=['ticket_id'=>'ticket','customer_id'=>'buyer','service_id'=>'svc','due_date'=>self::SLOT];
        $this->row($s,'garments',['id'=>'g','garment_code'=>'G-1','garment_label'=>'Trousers','status'=>'ready']+$base);
        $this->row($s,'garments',['id'=>'other','garment_code'=>'G-2','garment_label'=>'Jacket','status'=>'in_alteration']+$base);
        $this->row($s,'tasks',['id'=>'task','garment_id'=>'g','ticket_id'=>'ticket','task_title'=>'Task','status'=>'done','completed_at'=>self::STAMP]);
        $this->preview($c,'ready_at');
        $this->row($s,'tasks',['id'=>'pending','garment_id'=>'g','ticket_id'=>'ticket','task_title'=>'More']);
        $this->denied('not_collectable',fn()=>$this->read($c));
    }

    public function testC123OriginalLaundryTagRequired(): void
    {
        [$s,$c]=$this->context('C123','rail',['order_ref'=>'o','rail_ref'=>'rail']);
        $c+=['garment'=>'g','garment_version'=>1];
        $this->row($s,'customers',['id'=>'buyer','customer_code'=>'C-1','full_name'=>'Private']);
        $this->row($s,'services',['id'=>'svc','service_code'=>'SVC-1','name'=>'Laundry']);
        $this->row($s,'orders',['id'=>'o','order_code'=>'O-1','customer_id'=>'buyer','intake_date'=>'2089-12-11','promised_date'=>self::SLOT,'status'=>'ready']);
        $this->row($s,'rails',['id'=>'rail','rail_code'=>'R-1','zone_name'=>'Private']);
        $this->row($s,'garments',['id'=>'g','order_id'=>'o','service_id'=>'svc','service_name_snapshot'=>'Laundry',
            'garment_description'=>'Private','stage'=>'ready','location_type'=>'rail','rail_id'=>'rail','bagged_at'=>self::STAMP]);
        $this->denied('not_collectable',fn()=>$this->read($c));
        $this->row($s,'tags',['id'=>'tag','tag_number'=>'TAG-1','garment_id'=>'g','order_id'=>'o']);
        $this->preview($c,'ready_at');
    }

    public function testC128RepairCustodyRequired(): void
    {
        [$s,$c]=$this->context('C128','repair',['packet_ref'=>'packet']);
        $this->row($s,'items',['id'=>'item','item_code'=>'IT-1','client_name'=>'Private','item_type'=>'ring','metal_type'=>'Gold']);
        $this->row($s,'packets',['id'=>'packet','packet_number'=>'PK-1','item_id'=>'item','intake_date'=>'2025-12-12','promised_date'=>self::SLOT,
            'intake_by'=>'Private','condition_at_intake'=>'Private','agreed_summary'=>'Private','status'=>'ready_for_collection',
            'custody_location'=>'ready_counter','qc_signed_by'=>'Private','qc_signed_at'=>self::STAMP]);
        $this->row($s,'repairs',['id'=>'repair','packet_id'=>'packet','description'=>'Private','status'=>'completed']);
        $this->preview($c,'ready_at');
        $this->seed($s,"UPDATE packets SET status='at_specialist' WHERE id='packet'");
        $this->denied('not_collectable',fn()=>$this->read($c));
    }

    public function testC132OnlyPaidUnreleasedGoods(): void
    {
        [$s,$c]=$this->context('C132','plan',['plan_ref'=>'plan','goods_ref'=>'good']);
        $this->row($s,'plans',['id'=>'plan','plan_ref'=>'P-1','customer_name'=>'Private','start_date'=>'2025-12-01',
            'due_date'=>self::SLOT,'status'=>'ready_for_collection','total_cents'=>500]);
        $this->row($s,'goods',['id'=>'good','sku'=>'SKU-1','serial_or_tag'=>'Private','name'=>'Private','inventory_status'=>'reserved']);
        $this->row($s,'reservations',['id'=>'res','plan_id'=>'plan','good_id'=>'good','sku_snapshot'=>'SKU-1',
            'serial_or_tag_snapshot'=>'Private','item_name_snapshot'=>'Private','reserved_at'=>self::STAMP]);
        $this->denied('not_collectable',fn()=>$this->read($c));
        $this->row($s,'payments',['id'=>'payment','plan_id'=>'plan','receipt_reference'=>'PAY-1','receipt_ref_norm'=>'pay1',
            'payment_date'=>'2026-01-01','amount_cents'=>500]);
        $this->preview($c);
        $this->row($s,'releases',['id'=>'out','plan_id'=>'plan','authorised_by'=>'Private','collector_name'=>'Private','released_at'=>self::STAMP]);
        $this->denied('not_collectable',fn()=>$this->read($c));
    }

    public function testC198OpticalPairNeedsChecks(): void
    {
        [$s,$c]=$this->context('C198','shipment',['shipment_ref'=>'shipment','order_ref'=>'order']);
        $this->row($s,'customers',['id'=>'buyer','customer_code'=>'C-1','full_name'=>'Private']);
        $this->row($s,'frames',['id'=>'frame','frame_sku'=>'SKU-1','brand'=>'Brand','model'=>'Model']);
        $this->row($s,'labs',['id'=>'lab','lab_code'=>'L-1','name'=>'Lab']);
        $this->row($s,'orders',['id'=>'order','order_number'=>'O-1','customer_id'=>'buyer','order_date'=>'2089-12-01','status'=>'partially_ready']);
        $this->row($s,'order_pairs',['id'=>'pair','pair_number'=>'P-1','order_id'=>'order','customer_id'=>'buyer','frame_id'=>'frame','lab_id'=>'lab',
            'pair_label'=>'Private','expected_return_date'=>'2090-01-01','collection_slot_date'=>self::SLOT,'status'=>'ready_for_collection']);
        $this->row($s,'shipments',['id'=>'shipment','shipment_number'=>'S-1','order_id'=>'order','pair_id'=>'pair','lab_id'=>'lab',
            'direction'=>'from_lab','dispatched_date'=>'2089-12-29','received_date'=>'2090-01-01','status'=>'received']);
        $this->denied('not_collectable',fn()=>$this->read($c));
        $this->row($s,'checks',['id'=>'check','check_number'=>'CK-1','order_id'=>'order','pair_id'=>'pair','checked_date'=>'2090-01-02',
            'rx_verified'=>1,'pd_verified'=>1,'frame_aligned'=>1,'result'=>'passed']);
        $this->preview($c);
    }

    public function testC219UniformPickupWithoutBagCount(): void
    {
        [$s,$c]=$this->context('C219','o',['order_ref'=>'o'],['bag_count']);
        $this->row($s,'families',['id'=>'family','family_code'=>'F-1','family_name'=>'Private','guardian_name'=>'Private']);
        $this->row($s,'orders',['id'=>'o','order_code'=>'O-1','family_id'=>'family','order_date'=>'2090-01-01','pickup_date'=>self::SLOT,'status'=>'packed']);
        $this->row($s,'pupils',['id'=>'pupil','pupil_code'=>'P-1','family_id'=>'family','full_name'=>'Private']);
        $this->row($s,'products',['id'=>'prod','product_code'=>'PROD-1','name'=>'Uniform']);
        $this->row($s,'variants',['id'=>'var','variant_sku'=>'SKU-1','product_id'=>'prod','size_label'=>'S']);
        $this->row($s,'lines',['id'=>'item','line_code'=>'LINE-1','order_id'=>'o','family_id'=>'family','pupil_id'=>'pupil',
            'product_id'=>'prod','variant_id'=>'var','size_label'=>'S','quantity'=>1,'allocated_qty'=>1,'line_status'=>'packed']);
        $this->row($s,'collections',['id'=>'collect','collection_code'=>'C-1','order_id'=>'o','family_id'=>'family','collection_window'=>'Morning',
            'scheduled_date'=>self::SLOT,'bag_code'=>'BAG-1','item_count'=>1,'status'=>'ready_for_pickup']);
        $this->preview($c);
        $this->seed($s,"UPDATE collections SET status='collected' WHERE id='collect'");
        $this->denied('not_collectable',fn()=>$this->read($c));
    }

    public function testC353OnlyAllocatedHeldCopy(): void
    {
        [$s,$c]=$this->context('C353','hold',['order_ref'=>'req','title_ref'=>'title']);
        $this->row($s,'readers',['id'=>'person','reader_code'=>'R-1','full_name'=>'Private']);
        $this->row($s,'titles',['id'=>'title','isbn'=>'9780000000002','isbn_normalized'=>'9780000000002','title'=>'Private']);
        $this->row($s,'requests',['id'=>'req','request_code'=>'REQ-1','title_id'=>'title','reader_id'=>'person',
            'request_date'=>'2089-12-01','qty_allocated'=>1,'status'=>'on_hold']);
        $this->row($s,'arrivals',['id'=>'arrival','arrival_code'=>'A-1','title_id'=>'title','received_date'=>'2090-01-01','qty_arrived'=>2,'qty_allocated'=>2]);
        $this->row($s,'holds',['id'=>'hold','hold_code'=>'H-1','title_id'=>'title','request_id'=>'req','reader_id'=>'person','arrival_id'=>'arrival',
            'allocated_date'=>'2090-01-01','expires_date'=>'2090-01-05','qty_held'=>1]);
        $this->preview($c);
        $this->seed($s,"UPDATE holds SET status='collected' WHERE id='hold'");
        $this->denied('not_collectable',fn()=>$this->read($c));
    }

    public function testC395CurrentApprovedSpecificationOnly(): void
    {
        [$s,$c]=$this->context('C395','o',['order_ref'=>'o']);
        $this->row($s,'clients',['id'=>'client','client_code'=>'C-1','display_name'=>'Private']);
        $this->row($s,'profiles',['id'=>'profile','profile_code'=>'P-1','client_id'=>'client','measured_date'=>'2089-01-02']);
        $this->row($s,'samples',['id'=>'sample','sample_code'=>'S-1','client_id'=>'client','colour_code'=>'BRN']);
        $this->row($s,'orders',['id'=>'o','order_number'=>'O-1','client_id'=>'client','profile_id'=>'profile','sample_id'=>'sample',
            'ordered_date'=>'2089-01-03','supplier_due_date'=>'2089-01-31','fitting_target_date'=>self::SLOT,
            'status'=>'ready_for_collection','delivery_comparison_status'=>'matches_spec']);
        $this->row($s,'revisions',['id'=>'rev','revision_code'=>'R-1','order_id'=>'o','client_id'=>'client','spec_locked'=>1]);
        $this->row($s,'fittings',['id'=>'fit','fitting_number'=>'F-1','order_id'=>'o','client_id'=>'client',
            'revision_id'=>'rev','fitting_date'=>'2090-01-01','status'=>'completed','customer_approved'=>1,'matches_spec'=>1]);
        $this->denied('not_collectable',fn()=>$this->read($c));
        $this->seed($s,"UPDATE orders SET active_revision_id='rev' WHERE id='o'");
        $this->preview($c);
    }

    public function testC408NoRunnerDetailsOrBibNumber(): void
    {
        [$s,$c]=$this->context('C408','entry',['bib_ref'=>'bib','order_ref'=>'entry']);
        $this->row($s,'events',['id'=>'event','event_code'=>'E-1','name'=>'Run','event_date'=>'2090-01-04','distance_m'=>5000]);
        $this->row($s,'waves',['id'=>'wave','event_id'=>'event','wave_code'=>'W-1','name'=>'Start','gun_start_time'=>'09:00:00','gun_start_sec'=>32400]);
        $this->row($s,'entries',['id'=>'entry','entry_code'=>'ENTRY-1','event_id'=>'event','wave_id'=>'wave','runner_name'=>'Private',
            'payment_status'=>'paid','entry_fee_cents'=>1000,'paid_cents'=>1000]);
        $this->row($s,'bibs',['id'=>'bib','event_id'=>'event','entry_id'=>'entry','bib_number'=>101]);
        $this->preview($c);
        $this->seed($s,"UPDATE entries SET status='checked_in' WHERE id='entry'");
        $this->denied('not_collectable',fn()=>$this->read($c));
    }
}
