<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\CourierReader;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';

final class CourierTest extends TestCase
{
    use SpecialistFixture;

    private const SLOT='2090-01-03';
    private const STAMP='2026-01-01T00:00:00Z';

    private function context(string $id,array $refs): array
    {
        [$s,$d,$c]=$this->pair($id);
        $c+=['record'=>'r','mapped_record'=>'r','version'=>1,'handoff_only'=>true,'local_contact_resolved'=>true,
            'duplicates_checked'=>true,'dispatch_slot'=>['confirmed'=>true,'handling_confirmed'=>true,'same_day_dispatch'=>true,
                'record'=>'r','record_version'=>1,'run'=>'9010','revision'=>1,'day'=>self::SLOT,'time'=>'10:00']];
        $this->row($d,'runs',['id'=>'9010','run_code'=>'NEW-RUN','run_date'=>self::SLOT,'driver_name'=>'Private']);
        $c['permitted_fields']=array_values(array_diff($c['permitted_fields'],['parcel_count','pack_count','fragile_flag','chilled_flag']));
        foreach ($refs as $name=>$value) $this->bind($c,$name,$value);
        $c['local']['route_ref']=['value'=>'9010','authority'=>$d,'revision'=>1];
        $c['local_revisions']=array_fill_keys(['route_ref','window_at','pickup_at'],1);
        return [$s,$c];
    }

    private function row(string $app,string $table,array $values): void
    {
        $values+=['created_at'=>self::STAMP];
        if (!in_array($table,['receipts','weights'],true)) $values+=['updated_at'=>self::STAMP];
        $columns=implode(',',array_keys($values));
        $params=implode(',',array_fill(0,count($values),'?'));
        $this->seed($app,"INSERT INTO $table ($columns) VALUES ($params)",array_values($values));
    }

    private function read(array $c): array
    {
        return (new CourierReader($this->native))->read($c['route'],'propose',$c,$c['permitted_fields']);
    }

    private function preview(array $c,string $invalidate): void
    {
        $fields=array_keys($c['alias_bindings']);
        $payload=$this->read($c);
        if (in_array($c['route'],['C107','C194'],true)) {
            $fields[]='ready_at';
            self::assertSame('2026-01-01T00:00:00.000000Z',$payload['ready_at']['utc']);
        }
        if ($c['route']==='C112') {
            $fields[]='dispatch_date';
            self::assertSame(self::SLOT,$payload['dispatch_date']);
        }
        self::assertSame($fields,array_keys($payload));
        foreach ($c['alias_bindings'] as $key=>$binding) self::assertSame($binding['value'],$payload[$key]);
        $this->denied('missing_mapping',fn()=>$this->read(['local_contact_resolved'=>false]+$c));
        $this->denied('not_permitted',fn()=>$this->read(['handoff_only'=>false]+$c));
        $all=$this->design['connections'][$c['route']]['fields'];
        if ($all!==$c['permitted_fields']) $this->denied('fields_required',fn()=>$this->read(['permitted_fields'=>$all]+$c));
        $bad=$c;
        $bad['dispatch_slot']['handling_confirmed']=false;
        $this->denied('missing_mapping',fn()=>$this->read($bad));
        $bad=$c;
        $bad['alias_bindings'][$fields[0]]['expires_at']=time()-1;
        $this->denied('alias_required',fn()=>$this->read($bad));
        $this->seed($c['destination_install'],"UPDATE runs SET status='cancelled' WHERE id='9010'");
        $this->denied('run_unavailable',fn()=>$this->read($c));
        $this->seed($c['destination_install'],"UPDATE runs SET status='planned' WHERE id='9010'");
        $this->row($c['destination_install'],'consignments',['id'=>'9011','consignment_code'=>'EXISTING',
            'external_ref_id'=>strtoupper($payload[$fields[0]]),'sender_name'=>'Private','recipient_name'=>'Private',
            'pickup_address'=>'Private','delivery_address'=>'Private','booked_on'=>self::SLOT,'status'=>'delivered']);
        $this->denied('already_staged',fn()=>$this->read($c));
        $this->seed($c['source_install'],$invalidate);
        $this->denied('not_dispatchable',fn()=>$this->read($c));
    }

    public function testC104OnlyVerifiedProperty(): void
    {
        [$s,$c]=$this->context('C104',['item_ref'=>'i','release_ref'=>'r']);
        $this->row($s,'locations',['id'=>'l','bin_code'=>'L-1','label'=>'Loc']);
        $this->row($s,'items',['id'=>'i','item_ref'=>'I-1','category'=>'Case','public_summary'=>'Case','hidden_identifying_detail'=>'Private',
            'found_area'=>'Area','storage_bin_id'=>'l','found_date'=>'2090-01-01','review_due_date'=>self::SLOT,
            'retention_expiry_date'=>'2090-02-01','status'=>'verified']);
        $this->row($s,'claims',['id'=>'c','claim_ref'=>'C-1','item_id'=>'i','claimant_name'=>'Private','lost_date'=>'2090-01-01',
            'submitted_description'=>'Private','status'=>'verified','verified_at'=>self::STAMP]);
        $this->row($s,'handovers',['id'=>'r','handover_ref'=>'H-1','item_id'=>'i','claim_id'=>'c','method'=>'postage',
            'scheduled_date'=>self::SLOT,'recipient_name'=>'Private','shipping_address'=>'Private']);
        $this->preview($c,"UPDATE claims SET status='denied' WHERE id='c'");
    }

    public function testC107OnlyPackedBatches(): void
    {
        [$s,$c]=$this->context('C107',['order_ref'=>'r']);
        $this->row($s,'accounts',['id'=>'a','account_code'=>'A-1','business_name'=>'Private']);
        $this->row($s,'packs',['id'=>'r','pack_ref'=>'P-1','bake_date'=>self::SLOT,'account_id'=>'a','total_units'=>3,
            'status'=>'packed','packed_at'=>self::STAMP]);
        $this->preview($c,"UPDATE packs SET status='dispatched' WHERE id='r'");
    }

    public function testC112NoPausedMealBoxes(): void
    {
        [$s,$c]=$this->context('C112',['box_ref'=>'r']);
        $this->row($s,'subscriptions',['id'=>'s','subscription_code'=>'S-1','household_name'=>'Private','allergies'=>'Private']);
        $this->row($s,'menus',['id'=>'m','menu_code'=>'M-1','title'=>'Menu','week_start_date'=>'2090-01-01',
            'cutoff_date'=>'2090-01-02','delivery_date'=>self::SLOT,'status'=>'locked']);
        $this->row($s,'boxes',['id'=>'r','box_code'=>'B-1','menu_id'=>'m','subscription_id'=>'s','delivery_date'=>self::SLOT,
            'status'=>'packed','total_portions'=>2,'packed_at'=>self::STAMP]);
        $bad=$c;
        unset($bad['dispatch_slot']['same_day_dispatch']);
        $this->denied('missing_mapping',fn()=>$this->read($bad));
        $this->preview($c,"INSERT INTO pauses (id,subscription_id,menu_id,box_id,paused_at,created_at,updated_at)
            VALUES ('p','s','m','r','2090-01-01','2090-01-01','2090-01-01')");
    }

    public function testC124EnforceDeliveryWindow(): void
    {
        [$s,$c]=$this->context('C124',['order_ref'=>'o']);
        $this->row($s,'zones',['id'=>'z','zone_code'=>'Z-1','name'=>'Zone']);
        $this->row($s,'arrangements',['id'=>'a','sku'=>'A-1','name'=>'Bouquet']);
        $this->row($s,'orders',['id'=>'o','order_ref'=>'O-1','arrangement_id'=>'a','zone_id'=>'z','arrangement_name_snapshot'=>'Bouquet',
            'sku_snapshot'=>'A-1','purchaser_name'=>'Private','delivery_date'=>self::SLOT,'status'=>'wrapped_ready']);
        $this->row($s,'deliveries',['id'=>'r','order_id'=>'o','zone_id'=>'z','recipient_name'=>'Private','recipient_address'=>'Private',
            'delivery_date'=>self::SLOT,'status'=>'packed_for_van']);
        $bad=$c;
        $bad['dispatch_slot']['time']='12:00';
        $this->denied('run_unavailable',fn()=>$this->read($bad));
        $this->preview($c,"UPDATE orders SET status='cancelled' WHERE id='o'");
    }

    public function testC194ScheduledDispatchOnly(): void
    {
        [$s,$c]=$this->context('C194',['dispatch_ref'=>'r','clinic_ref'=>'p']);
        $this->row($s,'practices',['id'=>'p','practice_code'=>'P-1','name'=>'Private']);
        $this->row($s,'cases',['id'=>'c','case_code'=>'C-1','practice_id'=>'p','practice_ref'=>'Private','received_date'=>'2025-12-29',
            'due_date'=>self::SLOT,'status'=>'dispatched','completed_date'=>'2026-01-01','completed_at'=>self::STAMP]);
        $this->row($s,'dispatches',['id'=>'r','dispatch_code'=>'D-1','case_id'=>'c','practice_id'=>'p','dispatch_date'=>self::SLOT]);
        $this->preview($c,"UPDATE dispatches SET delivery_status='in_transit' WHERE id='r'");
    }

    public function testC238ReadyUncollectedManifest(): void
    {
        [$s,$c]=$this->context('C238',['pickup_ref'=>'r']);
        $this->row($s,'partners',['id'=>'p','partner_code'=>'P-1','name'=>'Private']);
        $this->row($s,'donations',['id'=>'d','donation_code'=>'D-1','donor_label'=>'Private','received_date'=>'2090-01-01']);
        $this->row($s,'grades',['id'=>'g','grade_code'=>'G-1','name'=>'Distributable','is_distributable'=>1]);
        $this->row($s,'lots',['id'=>'l','grade_id'=>'g','lot_code'=>'L-1','donation_id'=>'d','category'=>'Household','item_name'=>'Item',
            'qty_total'=>5,'qty_allocated'=>2,'assessment_status'=>'approved_ready']);
        $this->row($s,'requests',['id'=>'q','request_code'=>'Q-1','partner_id'=>'p','category'=>'Household','item_summary'=>'Item',
            'qty_requested'=>2,'qty_allocated'=>2,'needed_by_date'=>self::SLOT]);
        $this->row($s,'collection_manifests',['id'=>'m','manifest_code'=>'M-1','partner_id'=>'p','scheduled_date'=>self::SLOT,
            'item_count'=>1,'total_units_promised'=>2,'status'=>'ready']);
        $this->row($s,'allocations',['id'=>'r','allocation_code'=>'A-1','partner_id'=>'p','manifest_id'=>'m','request_id'=>'q',
            'lot_id'=>'l','qty_promised'=>2,'promised_date'=>self::SLOT]);
        $this->preview($c,"UPDATE collection_manifests SET status='dispatched' WHERE id='m'");
    }

    public function testC240OnlySettledPhysicalBenefits(): void
    {
        [$s,$c]=$this->context('C240',['fulfilment_ref'=>'r']);
        $this->row($s,'campaigns',['id'=>'c','campaign_code'=>'C-1','name'=>'Campaign','start_date'=>'2090-01-01','end_date'=>'2090-01-30']);
        $this->row($s,'supporters',['id'=>'s','supporter_code'=>'S-1','display_name'=>'Private']);
        $this->row($s,'benefit_tiers',['id'=>'t','tier_code'=>'T-1','name'=>'Tier']);
        $this->row($s,'benefits',['id'=>'b','benefit_code'=>'B-1','benefit_tier_id'=>'t','category'=>'signage','title'=>'Sign']);
        $this->row($s,'pledges',['id'=>'p','pledge_code'=>'P-1','campaign_id'=>'c','supporter_id'=>'s','benefit_tier_id'=>'t',
            'pledged_cents'=>100,'pledge_date'=>'2090-01-01','expected_fulfil_date'=>self::SLOT]);
        $this->row($s,'receipts',['id'=>'a','receipt_code'=>'A-1','pledge_id'=>'p','campaign_id'=>'c','supporter_id'=>'s',
            'amount_cents'=>100,'receipt_date'=>'2090-01-01']);
        $this->seed($s,"UPDATE pledges SET received_cents=100,status='fulfilled' WHERE id='p'");
        $this->row($s,'fulfilments',['id'=>'r','fulfilment_code'=>'F-1','pledge_id'=>'p','campaign_id'=>'c','supporter_id'=>'s',
            'benefit_id'=>'b','promised_qty'=>1,'due_date'=>self::SLOT]);
        $this->preview($c,"UPDATE receipts SET status='voided' WHERE id='a'");
    }

    public function testC347AllPacksWithinUseByDate(): void
    {
        [$s,$c]=$this->context('C347',['order_ref'=>'r']);
        $this->row($s,'customers',['id'=>'buyer','customer_code'=>'C-1','full_name'=>'Private']);
        $this->row($s,'orders',['id'=>'r','order_code'=>'O-1','customer_id'=>'buyer','order_date'=>'2090-01-01',
            'collection_date'=>self::SLOT,'status'=>'ready_for_collection','ready_at'=>self::STAMP,'recorded_weight_grams'=>3500]);
        $this->row($s,'cuts',['id'=>'cut','cut_code'=>'CUT-1','name'=>'Cut']);
        $this->row($s,'preferences',['id'=>'pref','order_id'=>'r','cut_id'=>'cut','cut_name_snapshot'=>'Cut']);
        $this->row($s,'packs',['id'=>'pack','pack_code'=>'P-1','order_id'=>'r','preference_id'=>'pref','label_text'=>'Private',
            'storage_location'=>'Private','packed_date'=>'2090-01-02','use_by_date'=>'2090-01-04']);
        $this->row($s,'weights',['id'=>'w','order_id'=>'r','preference_id'=>'pref','gross_grams'=>3500,'net_grams'=>3500]);
        $this->preview($c,"UPDATE packs SET use_by_date='2090-01-02' WHERE id='pack'");
    }

    public function testC377OnlyPickedHeldItem(): void
    {
        [$s,$c]=$this->context('C377',['item_ref'=>'i','collection_ref'=>'r']);
        $this->row($s,'sites',['id'=>'s','site_code'=>'S-1','name'=>'Site','intake_date'=>'2090-01-01']);
        $this->row($s,'items',['id'=>'i','tag_code'=>'I-1','site_id'=>'s','title'=>'Door','category'=>'Timber','storage_location'=>'Private',
            'catalogued_date'=>'2090-01-01','status'=>'held']);
        $this->row($s,'collections',['id'=>'r','collection_ref'=>'C-1','item_id'=>'i','buyer_name'=>'Private','quantity'=>1,
            'requested_date'=>'2090-01-01','scheduled_date'=>self::SLOT,'status'=>'picked','approved_by'=>'Staff']);
        $this->preview($c,"UPDATE items SET status='collected' WHERE id='i'");
    }

    public function testC427NoUnpaidOriginals(): void
    {
        [$s,$c]=$this->context('C427',['work_ref'=>'w']);
        $this->row($s,'artists',['id'=>'a','artist_code'=>'A-1','full_name'=>'Private']);
        $this->row($s,'works',['id'=>'w','work_code'=>'W-1','artist_id'=>'a','title'=>'Private','consignment_start_date'=>'2090-01-01','status'=>'sold']);
        $this->row($s,'exhibitions',['id'=>'e','exhibition_code'=>'E-1','title'=>'Gallery','opening_date'=>'2090-01-01','closing_date'=>'2090-01-02']);
        $this->row($s,'placements',['id'=>'p','placement_code'=>'P-1','work_id'=>'w','artist_id'=>'a','exhibition_id'=>'e','offering_status'=>'sold']);
        $this->row($s,'sales',['id'=>'r','sale_code'=>'S-1','placement_id'=>'p','work_id'=>'w','artist_id'=>'a','exhibition_id'=>'e',
            'sale_date'=>'2090-01-02','buyer_name'=>'Private','status'=>'sold','payment_status'=>'paid',
            'gross_price_cents'=>20000,'paid_date'=>'2090-01-02']);
        $this->preview($c,"UPDATE sales SET payment_status='deposit_paid' WHERE id='r'");
    }

    public function testC449InboundReturnOnly(): void
    {
        [$s,$c]=$this->context('C449',['shipment_ref'=>'r']);
        $this->row($s,'orders',['id'=>'o','order_code'=>'O-1','customer_name'=>'Private','order_date'=>'2090-01-01']);
        $this->row($s,'items',['id'=>'i','order_id'=>'o','line_code'=>'L-1','sku'=>'A-1','product_name'=>'Part','delivered_qty'=>1]);
        $this->row($s,'requests',['id'=>'q','rma_code'=>'Q-1','order_id'=>'o','item_id'=>'i','issue_description'=>'Private',
            'status'=>'authorised','review_stage'=>'awaiting_return']);
        $this->row($s,'shipments',['id'=>'r','shipment_code'=>'S-1','order_id'=>'o','item_id'=>'i','request_id'=>'q','direction'=>'inbound_return']);
        $this->preview($c,"UPDATE shipments SET direction='outbound_replacement' WHERE id='r'");
    }
}
