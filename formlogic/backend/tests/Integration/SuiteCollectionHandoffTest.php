<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use PHPUnit\Framework\TestCase;

final class SuiteCollectionHandoffTest extends TestCase
{
    use SuiteHandoffFixture;

    private const SLOT='2090-01-03';
    private const STAMP='2026-01-01T00:00:00Z';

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

    public function testC016QuarantinedBoxExcluded(): void
    {
        $this->prove('C016',function (string $s,string $d) {
            $this->row($d,'slots',['id'=>'slot','slot_code'=>'S-1','label'=>'Counter','slot_date'=>self::SLOT,
                'start_time'=>'09:00','end_time'=>'12:00','max_orders'=>5]);
            $this->row($s,'households',['id'=>9001,'member_number'=>'M-1','family_name'=>'Private','primary_contact_name'=>'Private']);
            $this->row($s,'boxes',['id'=>9002,'box_code'=>'B-1','title'=>'Box']);
            $this->row($s,'holds',['id'=>9003,'hold_code'=>'H-1','household_id'=>9001,'box_id'=>9002,'status'=>'ready',
                'requested_on'=>'2090-01-01','ready_on'=>'2090-01-02','expires_on'=>'2090-01-05']);
        });
    }

    public function testC128RepairCustodyRequired(): void
    {
        $this->prove('C128',function (string $s,string $d) {
            $this->row($d,'slots',['id'=>'slot','slot_code'=>'S-1','label'=>'Counter','slot_date'=>self::SLOT,
                'start_time'=>'09:00','end_time'=>'12:00','max_orders'=>5]);
            $this->row($s,'items',['id'=>'item','item_code'=>'IT-1','client_name'=>'Private','item_type'=>'ring','metal_type'=>'Gold']);
            $this->row($s,'packets',['id'=>'packet','packet_number'=>'PK-1','item_id'=>'item','intake_date'=>'2025-12-12','promised_date'=>self::SLOT,
                'intake_by'=>'Private','condition_at_intake'=>'Private','agreed_summary'=>'Private','status'=>'ready_for_collection',
                'custody_location'=>'ready_counter','qc_signed_by'=>'Private','qc_signed_at'=>self::STAMP]);
            $this->row($s,'repairs',['id'=>'repair','packet_id'=>'packet','description'=>'Private','status'=>'completed']);
        });
    }

    public function testC198OpticalPairNeedsChecks(): void
    {
        $this->prove('C198',function (string $s,string $d) {
            $this->row($d,'slots',['id'=>'slot','slot_code'=>'S-1','label'=>'Counter','slot_date'=>self::SLOT,
                'start_time'=>'09:00','end_time'=>'12:00','max_orders'=>5]);
            $this->row($s,'customers',['id'=>'buyer','customer_code'=>'C-1','full_name'=>'Private']);
            $this->row($s,'frames',['id'=>'frame','frame_sku'=>'SKU-1','brand'=>'Brand','model'=>'Model']);
            $this->row($s,'labs',['id'=>'lab','lab_code'=>'L-1','name'=>'Lab']);
            $this->row($s,'orders',['id'=>'order','order_number'=>'O-1','customer_id'=>'buyer','order_date'=>'2089-12-01','status'=>'partially_ready']);
            $this->row($s,'order_pairs',['id'=>'pair','pair_number'=>'P-1','order_id'=>'order','customer_id'=>'buyer','frame_id'=>'frame','lab_id'=>'lab',
                'pair_label'=>'Private','expected_return_date'=>'2090-01-01','collection_slot_date'=>self::SLOT,'status'=>'ready_for_collection']);
            $this->row($s,'shipments',['id'=>'shipment','shipment_number'=>'S-1','order_id'=>'order','pair_id'=>'pair','lab_id'=>'lab',
                'direction'=>'from_lab','dispatched_date'=>'2089-12-29','received_date'=>'2090-01-01','status'=>'received']);
            $this->row($s,'checks',['id'=>'check','check_number'=>'CK-1','order_id'=>'order','pair_id'=>'pair','checked_date'=>'2090-01-02',
                'rx_verified'=>1,'pd_verified'=>1,'frame_aligned'=>1,'result'=>'passed']);
        });
    }

    public function testC219UniformPickupWithoutBagCount(): void
    {
        $this->prove('C219',function (string $s,string $d) {
            $this->row($d,'slots',['id'=>'slot','slot_code'=>'S-1','label'=>'Counter','slot_date'=>self::SLOT,
                'start_time'=>'09:00','end_time'=>'12:00','max_orders'=>5]);
            $this->row($s,'families',['id'=>'family','family_code'=>'F-1','family_name'=>'Private','guardian_name'=>'Private']);
            $this->row($s,'orders',['id'=>'o','order_code'=>'O-1','family_id'=>'family','order_date'=>'2090-01-01','pickup_date'=>self::SLOT,'status'=>'packed']);
            $this->row($s,'pupils',['id'=>'pupil','pupil_code'=>'P-1','family_id'=>'family','full_name'=>'Private']);
            $this->row($s,'products',['id'=>'prod','product_code'=>'PROD-1','name'=>'Uniform']);
            $this->row($s,'variants',['id'=>'var','variant_sku'=>'SKU-1','product_id'=>'prod','size_label'=>'S']);
            $this->row($s,'lines',['id'=>'item','line_code'=>'LINE-1','order_id'=>'o','family_id'=>'family','pupil_id'=>'pupil',
                'product_id'=>'prod','variant_id'=>'var','size_label'=>'S','quantity'=>1,'allocated_qty'=>1,'line_status'=>'packed']);
            $this->row($s,'collections',['id'=>'collect','collection_code'=>'C-1','order_id'=>'o','family_id'=>'family','collection_window'=>'Morning',
                'scheduled_date'=>self::SLOT,'bag_code'=>'BAG-1','item_count'=>1,'status'=>'ready_for_pickup']);
        });
    }

    public function testC395CurrentApprovedSpecificationOnly(): void
    {
        $this->prove('C395',function (string $s,string $d) {
            $this->row($d,'slots',['id'=>'slot','slot_code'=>'S-1','label'=>'Counter','slot_date'=>self::SLOT,
                'start_time'=>'09:00','end_time'=>'12:00','max_orders'=>5]);
            $this->row($s,'clients',['id'=>'client','client_code'=>'C-1','display_name'=>'Private']);
            $this->row($s,'profiles',['id'=>'profile','profile_code'=>'P-1','client_id'=>'client','measured_date'=>'2089-01-02']);
            $this->row($s,'samples',['id'=>'sample','sample_code'=>'S-1','client_id'=>'client','colour_code'=>'BRN']);
            $this->row($s,'orders',['id'=>'o','order_number'=>'O-1','client_id'=>'client','profile_id'=>'profile','sample_id'=>'sample',
                'ordered_date'=>'2089-01-03','supplier_due_date'=>'2089-01-31','fitting_target_date'=>self::SLOT,
                'status'=>'ready_for_collection','delivery_comparison_status'=>'matches_spec']);
            $this->row($s,'revisions',['id'=>'rev','revision_code'=>'R-1','order_id'=>'o','client_id'=>'client','spec_locked'=>1]);
            $this->row($s,'fittings',['id'=>'fit','fitting_number'=>'F-1','order_id'=>'o','client_id'=>'client',
                'revision_id'=>'rev','fitting_date'=>'2090-01-01','status'=>'completed','customer_approved'=>1,'matches_spec'=>1]);
            $this->seed($s,"UPDATE orders SET active_revision_id='rev' WHERE id='o'");
        });
    }

    public function testC408NoRunnerDetailsOrBibNumber(): void
    {
        $this->prove('C408',function (string $s,string $d) {
            $this->row($d,'slots',['id'=>'slot','slot_code'=>'S-1','label'=>'Counter','slot_date'=>self::SLOT,
                'start_time'=>'09:00','end_time'=>'12:00','max_orders'=>5]);
            $this->row($s,'events',['id'=>'event','event_code'=>'E-1','name'=>'Run','event_date'=>'2090-01-04','distance_m'=>5000]);
            $this->row($s,'waves',['id'=>'wave','event_id'=>'event','wave_code'=>'W-1','name'=>'Start','gun_start_time'=>'09:00:00','gun_start_sec'=>32400]);
            $this->row($s,'entries',['id'=>'entry','entry_code'=>'ENTRY-1','event_id'=>'event','wave_id'=>'wave','runner_name'=>'Private',
                'payment_status'=>'paid','entry_fee_cents'=>1000,'paid_cents'=>1000]);
            $this->row($s,'bibs',['id'=>'bib','event_id'=>'event','entry_id'=>'entry','bib_number'=>101]);
        });
    }
}
