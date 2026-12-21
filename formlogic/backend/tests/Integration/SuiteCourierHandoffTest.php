<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\CourierHandoff;
use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SuiteHandoffFixture.php';

final class SuiteCourierHandoffTest extends TestCase
{
    use SuiteHandoffFixture;

    private const SLOT='2090-01-03';
    private const STAMP='2026-01-01T00:00:00Z';

    private function courierRow(string $app,string $table,array $values): void
    {
        $values+=['created_at'=>self::STAMP];
        if (!in_array($table,['receipts','weights'],true)) $values+=['updated_at'=>self::STAMP];
        $columns=implode(',',array_keys($values));
        $params=implode(',',array_fill(0,count($values),'?'));
        $this->seed($app,"INSERT INTO $table ($columns) VALUES ($params)",array_values($values));
    }

    private function checkCourier(string $id,callable $prepare,string $invalidate): void
    {
        $source=null;
        $this->prove($id,function (string $from,string $to) use ($id,$prepare,&$source) {
            $source=$from;
            $prepare($from);
            $this->courierRow($to,'runs',['id'=>'9010','run_code'=>'NEW-RUN','run_date'=>self::SLOT,'driver_name'=>'Confidential']);
            // Inbound warranty returns do not have a promised day. A paid work may ship from its payment date.
            if ($id!=='C449') {
                $this->courierRow($to,'runs',['id'=>'9011','run_code'=>'WRONG-DAY',
                    'run_date'=>$id==='C427'?'2090-01-01':'2090-01-04','driver_name'=>'Confidential']);
            }
            $this->courierRow($to,'runs',['id'=>'9012','run_code'=>'OLD-RUN','run_date'=>self::SLOT,
                'driver_name'=>'Confidential','status'=>'cancelled']);
        },['confirmedHandling'=>true,'calendarStart'=>'10:00']);
        self::assertIsString($source);
        $this->seed($source,$invalidate);
        $this->native->withDatabase($source,static function (PDO $db) use ($id) {
            self::assertSame([],$db->query(CourierHandoff::query($id,true))->fetchAll(PDO::FETCH_ASSOC));
        },true);
    }

    public function testC104OnlyVerifiedProperty(): void
    {
        $this->checkCourier('C104',function (string $s) {
            $this->courierRow($s,'locations',['id'=>'l','bin_code'=>'L-1','label'=>'Loc']);
            $this->courierRow($s,'items',['id'=>'i','item_ref'=>'I-1','category'=>'Case','public_summary'=>'Case','hidden_identifying_detail'=>'Confidential',
                'found_area'=>'Area','storage_bin_id'=>'l','found_date'=>'2090-01-01','review_due_date'=>self::SLOT,
                'retention_expiry_date'=>'2090-02-01','status'=>'verified']);
            $this->courierRow($s,'claims',['id'=>'c','claim_ref'=>'C-1','item_id'=>'i','claimant_name'=>'Confidential','lost_date'=>'2090-01-01',
                'submitted_description'=>'Confidential','status'=>'verified','verified_at'=>self::STAMP]);
            $this->courierRow($s,'handovers',['id'=>'r','handover_ref'=>'H-1','item_id'=>'i','claim_id'=>'c','method'=>'postage',
                'scheduled_date'=>self::SLOT,'recipient_name'=>'Confidential','shipping_address'=>'Confidential']);
        },"UPDATE claims SET status='denied' WHERE id='c'");
    }

    public function testC194ScheduledDispatchOnly(): void
    {
        $this->checkCourier('C194',function (string $s) {
            $this->courierRow($s,'practices',['id'=>'p','practice_code'=>'P-1','name'=>'Confidential']);
            $this->courierRow($s,'cases',['id'=>'c','case_code'=>'C-1','practice_id'=>'p','practice_ref'=>'Confidential','received_date'=>'2025-12-29',
                'due_date'=>self::SLOT,'status'=>'dispatched','completed_date'=>'2026-01-01','completed_at'=>self::STAMP]);
            $this->courierRow($s,'dispatches',['id'=>'r','dispatch_code'=>'D-1','case_id'=>'c','practice_id'=>'p','dispatch_date'=>self::SLOT]);
        },"UPDATE dispatches SET delivery_status='in_transit' WHERE id='r'");
    }

    public function testC238ReadyUncollectedManifest(): void
    {
        $this->checkCourier('C238',function (string $s) {
            $this->courierRow($s,'partners',['id'=>'p','partner_code'=>'P-1','name'=>'Confidential']);
            $this->courierRow($s,'donations',['id'=>'d','donation_code'=>'D-1','donor_label'=>'Confidential','received_date'=>'2090-01-01']);
            $this->courierRow($s,'grades',['id'=>'g','grade_code'=>'G-1','name'=>'Distributable','is_distributable'=>1]);
            $this->courierRow($s,'lots',['id'=>'l','grade_id'=>'g','lot_code'=>'L-1','donation_id'=>'d','category'=>'Household','item_name'=>'Item',
                'qty_total'=>5,'qty_allocated'=>2,'assessment_status'=>'approved_ready']);
            $this->courierRow($s,'requests',['id'=>'q','request_code'=>'Q-1','partner_id'=>'p','category'=>'Household','item_summary'=>'Item',
                'qty_requested'=>2,'qty_allocated'=>2,'needed_by_date'=>self::SLOT]);
            $this->courierRow($s,'collection_manifests',['id'=>'m','manifest_code'=>'M-1','partner_id'=>'p','scheduled_date'=>self::SLOT,
                'item_count'=>1,'total_units_promised'=>2,'status'=>'ready']);
            $this->courierRow($s,'allocations',['id'=>'r','allocation_code'=>'A-1','partner_id'=>'p','manifest_id'=>'m','request_id'=>'q',
                'lot_id'=>'l','qty_promised'=>2,'promised_date'=>self::SLOT]);
        },"UPDATE collection_manifests SET status='dispatched' WHERE id='m'");
    }

    public function testC240OnlySettledPhysicalBenefits(): void
    {
        $this->checkCourier('C240',function (string $s) {
            $this->courierRow($s,'campaigns',['id'=>'c','campaign_code'=>'C-1','name'=>'Campaign','start_date'=>'2090-01-01','end_date'=>'2090-01-30']);
            $this->courierRow($s,'supporters',['id'=>'s','supporter_code'=>'S-1','display_name'=>'Confidential']);
            $this->courierRow($s,'benefit_tiers',['id'=>'t','tier_code'=>'T-1','name'=>'Tier']);
            $this->courierRow($s,'benefits',['id'=>'b','benefit_code'=>'B-1','benefit_tier_id'=>'t','category'=>'signage','title'=>'Sign']);
            $this->courierRow($s,'pledges',['id'=>'p','pledge_code'=>'P-1','campaign_id'=>'c','supporter_id'=>'s','benefit_tier_id'=>'t',
                'pledged_cents'=>100,'pledge_date'=>'2090-01-01','expected_fulfil_date'=>self::SLOT]);
            $this->courierRow($s,'receipts',['id'=>'a','receipt_code'=>'A-1','pledge_id'=>'p','campaign_id'=>'c','supporter_id'=>'s',
                'amount_cents'=>100,'receipt_date'=>'2090-01-01']);
            $this->seed($s,"UPDATE pledges SET received_cents=100,status='fulfilled' WHERE id='p'");
            $this->courierRow($s,'fulfilments',['id'=>'r','fulfilment_code'=>'F-1','pledge_id'=>'p','campaign_id'=>'c','supporter_id'=>'s',
                'benefit_id'=>'b','promised_qty'=>1,'due_date'=>self::SLOT]);
        },"UPDATE receipts SET status='voided' WHERE id='a'");
    }

    public function testC107OnlyPackedBatches(): void
    {
        $this->checkCourier('C107',function (string $s) {
            $this->courierRow($s,'accounts',['id'=>'a','account_code'=>'A-1','business_name'=>'Confidential']);
            $this->courierRow($s,'packs',['id'=>'r','pack_ref'=>'P-1','bake_date'=>self::SLOT,'account_id'=>'a','total_units'=>3,
                'status'=>'packed','packed_at'=>self::STAMP]);
        },"UPDATE packs SET status='dispatched' WHERE id='r'");
    }

    public function testC112NoPausedMealBoxes(): void
    {
        $this->checkCourier('C112',function (string $s) {
            $this->courierRow($s,'subscriptions',['id'=>'s','subscription_code'=>'S-1','household_name'=>'Confidential','allergies'=>'Confidential']);
            $this->courierRow($s,'menus',['id'=>'m','menu_code'=>'M-1','title'=>'Menu','week_start_date'=>'2090-01-01',
                'cutoff_date'=>'2090-01-02','delivery_date'=>self::SLOT,'status'=>'locked']);
            $this->courierRow($s,'boxes',['id'=>'r','box_code'=>'B-1','menu_id'=>'m','subscription_id'=>'s','delivery_date'=>self::SLOT,
                'status'=>'packed','total_portions'=>2,'packed_at'=>self::STAMP]);
        },"INSERT INTO pauses (id,subscription_id,menu_id,box_id,paused_at,created_at,updated_at)
            VALUES ('p','s','m','r','2090-01-01','2090-01-01','2090-01-01')");
    }

    public function testC124EnforceDeliveryWindow(): void
    {
        $this->checkCourier('C124',function (string $s) {
            $this->courierRow($s,'zones',['id'=>'z','zone_code'=>'Z-1','name'=>'Zone']);
            $this->courierRow($s,'arrangements',['id'=>'a','sku'=>'A-1','name'=>'Bouquet']);
            $this->courierRow($s,'orders',['id'=>'o','order_ref'=>'O-1','arrangement_id'=>'a','zone_id'=>'z','arrangement_name_snapshot'=>'Bouquet',
                'sku_snapshot'=>'A-1','purchaser_name'=>'Confidential','delivery_date'=>self::SLOT,'status'=>'wrapped_ready']);
            $this->courierRow($s,'deliveries',['id'=>'r','order_id'=>'o','zone_id'=>'z','recipient_name'=>'Confidential','recipient_address'=>'Confidential',
                'delivery_date'=>self::SLOT,'status'=>'packed_for_van']);
        },"UPDATE orders SET status='cancelled' WHERE id='o'");
    }

    public function testC347AllPacksWithinUseByDate(): void
    {
        $this->checkCourier('C347',function (string $s) {
            $this->courierRow($s,'customers',['id'=>'buyer','customer_code'=>'C-1','full_name'=>'Confidential']);
            $this->courierRow($s,'orders',['id'=>'r','order_code'=>'O-1','customer_id'=>'buyer','order_date'=>'2090-01-01',
                'collection_date'=>self::SLOT,'status'=>'ready_for_collection','ready_at'=>self::STAMP,'recorded_weight_grams'=>3500]);
            $this->courierRow($s,'cuts',['id'=>'cut','cut_code'=>'CUT-1','name'=>'Cut']);
            $this->courierRow($s,'preferences',['id'=>'pref','order_id'=>'r','cut_id'=>'cut','cut_name_snapshot'=>'Cut']);
            $this->courierRow($s,'packs',['id'=>'pack','pack_code'=>'P-1','order_id'=>'r','preference_id'=>'pref','label_text'=>'Confidential',
                'storage_location'=>'Confidential','packed_date'=>'2090-01-02','use_by_date'=>'2090-01-04']);
            $this->courierRow($s,'weights',['id'=>'w','order_id'=>'r','preference_id'=>'pref','gross_grams'=>3500,'net_grams'=>3500]);
        },"UPDATE packs SET use_by_date='2090-01-02' WHERE id='pack'");
    }

    public function testC377OnlyPickedHeldItem(): void
    {
        $this->checkCourier('C377',function (string $s) {
            $this->courierRow($s,'sites',['id'=>'s','site_code'=>'S-1','name'=>'Site','intake_date'=>'2090-01-01']);
            $this->courierRow($s,'items',['id'=>'i','tag_code'=>'I-1','site_id'=>'s','title'=>'Door','category'=>'Timber','storage_location'=>'Confidential',
                'catalogued_date'=>'2090-01-01','status'=>'held']);
            $this->courierRow($s,'collections',['id'=>'r','collection_ref'=>'C-1','item_id'=>'i','buyer_name'=>'Confidential','quantity'=>1,
                'requested_date'=>'2090-01-01','scheduled_date'=>self::SLOT,'status'=>'picked','approved_by'=>'Staff']);
        },"UPDATE items SET status='collected' WHERE id='i'");
    }

    public function testC427NoUnpaidOriginals(): void
    {
        $this->checkCourier('C427',function (string $s) {
            $this->courierRow($s,'artists',['id'=>'a','artist_code'=>'A-1','full_name'=>'Confidential']);
            $this->courierRow($s,'works',['id'=>'w','work_code'=>'W-1','artist_id'=>'a','title'=>'Confidential','consignment_start_date'=>'2090-01-01','status'=>'sold']);
            $this->courierRow($s,'exhibitions',['id'=>'e','exhibition_code'=>'E-1','title'=>'Gallery','opening_date'=>'2090-01-01','closing_date'=>'2090-01-02']);
            $this->courierRow($s,'placements',['id'=>'p','placement_code'=>'P-1','work_id'=>'w','artist_id'=>'a','exhibition_id'=>'e','offering_status'=>'sold']);
            $this->courierRow($s,'sales',['id'=>'r','sale_code'=>'S-1','placement_id'=>'p','work_id'=>'w','artist_id'=>'a','exhibition_id'=>'e',
                'sale_date'=>'2090-01-02','buyer_name'=>'Confidential','status'=>'sold','payment_status'=>'paid',
                'gross_price_cents'=>20000,'paid_date'=>'2090-01-02']);
        },"UPDATE sales SET payment_status='deposit_paid' WHERE id='r'");
    }

    public function testC449InboundReturnOnly(): void
    {
        $this->checkCourier('C449',function (string $s) {
            $this->courierRow($s,'orders',['id'=>'o','order_code'=>'O-1','customer_name'=>'Confidential','order_date'=>'2090-01-01']);
            $this->courierRow($s,'items',['id'=>'i','order_id'=>'o','line_code'=>'L-1','sku'=>'A-1','product_name'=>'Part','delivered_qty'=>1]);
            $this->courierRow($s,'requests',['id'=>'q','rma_code'=>'Q-1','order_id'=>'o','item_id'=>'i','issue_description'=>'Confidential',
                'status'=>'authorised','review_stage'=>'awaiting_return']);
            $this->courierRow($s,'shipments',['id'=>'r','shipment_code'=>'S-1','order_id'=>'o','item_id'=>'i','request_id'=>'q','direction'=>'inbound_return']);
        },"UPDATE shipments SET direction='outbound_replacement' WHERE id='r'");
    }
}
