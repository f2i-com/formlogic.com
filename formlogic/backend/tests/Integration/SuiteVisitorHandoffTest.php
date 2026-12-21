<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use PHPUnit\Framework\TestCase;

final class SuiteVisitorHandoffTest extends TestCase
{
    use SuiteHandoffFixture;

    private const DAY='2090-01-03';

    private function row(string $app,string $table,array $values): void
    {
        if ($table!=='approvals') $values+=['created_at'=>'2026-01-01T00:00:00Z'];
        if (!in_array($table,['settlements','bids','passes','allocation_pitches'],true)) $values+=['updated_at'=>'2026-01-01T00:00:00Z'];
        $columns=implode(',',array_keys($values));
        $params=implode(',',array_fill(0,count($values),'?'));
        $this->seed($app,"INSERT INTO $table ($columns) VALUES ($params)",array_values($values));
    }

    public function testC064ContainerMustRemainAtYard(): void
    {
        $this->prove('C064',function (string $s,string $d) {
            $this->row($d,'hosts',['id'=>'desk','host_code'=>'DESK-1','full_name'=>'Private']);
            $this->row($s,'locations',['id'=>'loc','bay_code'=>'BAY-1']);
            $this->row($s,'container_sizes',['id'=>'size','size_code'=>'SIZE-1','name'=>'Standard']);
            $this->row($s,'containers',['id'=>'unit','unit_code'=>'U-1','size_id'=>'size','size_code'=>'SIZE-1',
                'location_state'=>'in_yard','current_location_id'=>'loc']);
            $this->row($s,'bookings',['id'=>'booking','booking_code'=>'BOOK-1','container_id'=>'unit','size_id'=>'size',
                'customer_name'=>'Private','site_address'=>'Private','delivery_date'=>'2089-01-01','status'=>'stored_in_yard']);
            $this->seed($s,"UPDATE containers SET current_booking_id='booking' WHERE id='unit'");
            $this->row($s,'access_visits',['id'=>'record','visit_code'=>'V-1','booking_id'=>'booking','container_id'=>'unit',
                'visitor_name'=>'Private','yard_location_id'=>'loc','visit_date'=>self::DAY,'time_window'=>'AM (08:00-12:00)']);
        });
    }

    public function testC081SettledLotWithCollectorVerification(): void
    {
        $this->prove('C081',function (string $s,string $d) {
            $this->row($d,'hosts',['id'=>'desk','host_code'=>'DESK-1','full_name'=>'Private']);
            $this->row($s,'auction_sessions',['id'=>'auction','session_code'=>'AU-1','title'=>'Vehicles','auction_date'=>'2089-12-15']);
            $this->row($s,'vendors',['id'=>'vendor','vendor_code'=>'V-1','vendor_name'=>'Private']);
            $this->row($s,'lots',['id'=>'record','lot_number'=>'LOT-1','session_id'=>'auction','vendor_id'=>'vendor','rego_plate'=>'Private',
                'make'=>'Make','model'=>'Model','status'=>'sold','hammer_cents'=>9000,'reserve_cents'=>8000,'high_bid_id'=>'bid',
                'total_buyer_payable_cents'=>9000,'paid_cents'=>9000,'collection_authority_name'=>'Private','collection_authority_ref'=>'Private']);
            $this->row($s,'bids',['id'=>'bid','lot_id'=>'record','bidder_paddle'=>'P-1','bidder_name'=>'Private','amount_cents'=>9000]);
            $this->row($s,'settlements',['id'=>'payment','lot_id'=>'record','payment_date'=>'2089-12-16','amount_cents'=>9000,'status'=>'recorded']);
        },['collectorVerified'=>true,'calendarDate'=>self::DAY,'calendarStart'=>'10:00','calendarEnd'=>'11:00']);
    }

    public function testC094ResidentBayExcluded(): void
    {
        $this->prove('C094',function (string $s,string $d) {
            $this->row($d,'hosts',['id'=>'desk','host_code'=>'DESK-1','full_name'=>'Private']);
            $this->row($s,'households',['id'=>'unit','unit_number'=>'UNIT-1','resident_name'=>'Private']);
            $this->row($s,'bays',['id'=>'bay','bay_code'=>'BAY-1','bay_type'=>'visitor']);
            $this->row($s,'reservations',['id'=>'record','booking_code'=>'BOOK-1','bay_id'=>'bay','household_id'=>'unit','visitor_name'=>'Private',
                'visitor_rego'=>'Private','booking_date'=>self::DAY,'start_time'=>'09:00','end_time'=>'10:30']);
        });
    }

    public function testC249ContractorInductionAndInsurance(): void
    {
        $this->prove('C249',function (string $s,string $d) {
            $this->row($d,'hosts',['id'=>'desk','host_code'=>'DESK-1','full_name'=>'Private']);
            $this->row($s,'contractors',['id'=>'contractor','contractor_code'=>'CO-1','company_name'=>'Private',
                'induction_status'=>'inducted','insurance_expiry'=>'2090-07-01']);
            $this->row($s,'access_slots',['id'=>'record','slot_code'=>'S-1','contractor_id'=>'contractor','access_date'=>self::DAY,
                'start_time'=>'10:00','end_time'=>'11:00','duration_mins'=>60,'status'=>'approved']);
        });
    }

    public function testC323DelayedStandbyIsNotConfirmed(): void
    {
        $this->prove('C323',function (string $s,string $d) {
            $this->row($d,'hosts',['id'=>'desk','host_code'=>'DESK-1','full_name'=>'Private']);
            $this->row($s,'bays',['id'=>'bay','bay_code'=>'B-1','bay_name'=>'Bay']);
            $this->row($s,'carriers',['id'=>'carrier','carrier_code'=>'C-1','company_name'=>'Private']);
            $this->row($s,'bookings',['id'=>'record','booking_ref'=>'TRUCK-1','carrier_id'=>'carrier','bay_id'=>'bay',
                'booking_date'=>self::DAY,'start_time'=>'10:00','end_time'=>'11:00','start_min'=>600,'end_min'=>660,'status'=>'confirmed']);
        });
    }

    public function testC417OnlyFullyAllocatedPreArrival(): void
    {
        $this->prove('C417',function (string $s,string $d) {
            $this->row($d,'hosts',['id'=>'desk','host_code'=>'DESK-1','full_name'=>'Private']);
            $this->row($s,'events',['id'=>'event','event_code'=>'EV-1','title'=>'Fair','bump_in_date'=>self::DAY,
                'event_date'=>'2090-01-04','bump_out_date'=>'2090-01-05','status'=>'allocated']);
            $this->row($s,'applicants',['id'=>'app','event_id'=>'event','application_code'=>'AP-1','stall_name'=>'Private',
                'submitted_date'=>'2089-12-01','status'=>'approved']);
            $this->row($s,'pitches',['id'=>'pitch','event_id'=>'event','pitch_code'=>'P-1','zone_code'=>'Z','sequence_no'=>1]);
            $this->row($s,'allocations',['id'=>'record','event_id'=>'event','allocation_code'=>'A-1','applicant_id'=>'app','start_pitch_id'=>'pitch',
                'zone_code'=>'Z','start_seq'=>1,'end_seq'=>1,'pitch_span'=>1,'allocated_date'=>'2089-12-02',
                'bump_in_slot'=>'09:00-09:30','compliance_verified'=>1]);
            $this->row($s,'allocation_pitches',['id'=>'link','allocation_id'=>'record','event_id'=>'event','pitch_id'=>'pitch','pitch_seq'=>1]);
        });
    }

    public function testC425GuestPermissionAndExactLocalWindow(): void
    {
        $this->prove('C425',function (string $s,string $d) {
            $this->row($d,'hosts',['id'=>'desk','host_code'=>'DESK-1','full_name'=>'Private']);
            $this->row($s,'shows',['id'=>'show','show_code'=>'SH-1','title'=>'Show']);
            $this->row($s,'guests',['id'=>'record','guest_code'=>'G-1','full_name'=>'Private','biography'=>'Private',
                'available_from'=>'2090-01-01','available_to'=>'2090-01-07']);
            $this->row($s,'episodes',['id'=>'episode','episode_code'=>'EP-1','show_id'=>'show','title'=>'Private',
                'stage'=>'pre_production','record_date'=>self::DAY]);
            $this->row($s,'appearances',['id'=>'appearance','episode_id'=>'episode','guest_id'=>'record','recording_confirmed'=>1,
                'permission_status'=>'release_signed','permission_signed_date'=>'2089-12-30']);
        },['calendarDate'=>self::DAY,'calendarStart'=>'10:00','calendarEnd'=>'11:00']);
    }
}
