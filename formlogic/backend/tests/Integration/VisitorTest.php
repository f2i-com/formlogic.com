<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\VisitorReader;
use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';

final class VisitorTest extends TestCase
{
    use SpecialistFixture;

    private const DAY='2090-01-03';

    private function context(string $id,array $subjects): array
    {
        [$s,$d,$c]=$this->pair($id);
        $c+=['record'=>'record','version'=>1,'mapped_record'=>'record','local_contact_resolved'=>true,
            'host_reviewed'=>true,'duplicates_checked'=>true,'handoff_only'=>true];
        $c['local']['host']=['value'=>'desk','authority'=>$d,'revision'=>1];
        $c['local_revisions']=array_fill_keys(['host','host_ref','pickup_at','start_at','end_at'],1);
        if ($id==='C081') $c['permitted_fields']=['lot_ref','pickup_at'];
        if (in_array($id,['C081','C425'],true)) {
            $c['visit_window']=['day'=>self::DAY,'start'=>'10:00','end'=>'11:00','subject'=>'record','version'=>1,
                'host'=>'desk','host_revision'=>1,'confirmed'=>true];
        }
        $this->row($d,'hosts',['id'=>'desk','host_code'=>'DESK-1','full_name'=>'Private']);
        foreach ($subjects as $field=>$subject) $this->bind($c,$field,$subject);
        return [$s,$c];
    }

    private function row(string $app,string $table,array $values): void
    {
        if ($table!=='approvals') $values+=['created_at'=>'2026-01-01T00:00:00Z'];
        if (!in_array($table,['settlements','bids','passes','allocation_pitches'],true)) $values+=['updated_at'=>'2026-01-01T00:00:00Z'];
        $columns=implode(',',array_keys($values));
        $params=implode(',',array_fill(0,count($values),'?'));
        $this->seed($app,"INSERT INTO $table ($columns) VALUES ($params)",array_values($values));
    }

    private function read(array $c): array
    {
        return (new VisitorReader($this->native))->read($c['route'],'propose',$c,$c['permitted_fields']);
    }

    private function preview(array $c,array $times=[]): void
    {
        $facts=$this->read($c);
        self::assertSame([...array_keys($c['alias_bindings']),...$times],array_keys($facts));
        foreach ($c['alias_bindings'] as $name=>$binding) self::assertSame($binding['value'],$facts[$name]);
        foreach ($times as $key) self::assertSame('Australia/Sydney',$facts[$key]['zone']);
        $this->denied('missing_mapping',fn()=>$this->read(['host_reviewed'=>false]+$c));
        $this->denied('not_permitted',fn()=>$this->read(['grants_current'=>false]+$c));
        $this->denied('operation_not_permitted',fn()=>(new VisitorReader($this->native))->read($c['route'],'apply',$c,$c['permitted_fields']));
        self::assertSame(0,$this->native->withDatabase($c['destination_install'],static fn(PDO $db)=>
            $db->query("SELECT COUNT(*) FROM visits WHERE is_demo=0")->fetchColumn()));
    }

    public function testC064ContainerMustRemainAtYard(): void
    {
        [$s,$c]=$this->context('C064',['booking_ref'=>'booking']);
        $this->row($s,'locations',['id'=>'loc','bay_code'=>'BAY-1']);
        $this->row($s,'container_sizes',['id'=>'size','size_code'=>'SIZE-1','name'=>'Standard']);
        $this->row($s,'containers',['id'=>'unit','unit_code'=>'U-1','size_id'=>'size','size_code'=>'SIZE-1',
            'location_state'=>'in_yard','current_location_id'=>'loc']);
        $this->row($s,'bookings',['id'=>'booking','booking_code'=>'BOOK-1','container_id'=>'unit','size_id'=>'size',
            'customer_name'=>'Private','site_address'=>'Private','delivery_date'=>'2089-01-01','status'=>'stored_in_yard']);
        $this->seed($s,"UPDATE containers SET current_booking_id='booking' WHERE id='unit'");
        $this->row($s,'access_visits',['id'=>'record','visit_code'=>'V-1','booking_id'=>'booking','container_id'=>'unit',
            'visitor_name'=>'Private','yard_location_id'=>'loc','visit_date'=>self::DAY,'time_window'=>'AM (08:00-12:00)']);
        $this->preview($c,['window_at']);
        try {
            $this->seed($s,"UPDATE containers SET location_state='in_transit' WHERE id='unit'");
            self::fail('Expected a transit container to release its yard location');
        } catch (\PDOException $e) {
            self::assertStringContainsString('current_location_id IS NULL',$e->getMessage());
        }
        $this->seed($s,"UPDATE containers SET location_state='in_transit',current_location_id=NULL WHERE id='unit'");
        $this->denied('visit_not_authorised',fn()=>$this->read($c));
    }

    public function testC081BelowReserveRequiresVendorDecisionAndNoPass(): void
    {
        [$s,$c]=$this->context('C081',['lot_ref'=>'record']);
        $this->row($s,'auction_sessions',['id'=>'auction','session_code'=>'AU-1','title'=>'Vehicles','auction_date'=>'2089-12-15']);
        $this->row($s,'vendors',['id'=>'vendor','vendor_code'=>'V-1','vendor_name'=>'Private']);
        $this->row($s,'lots',['id'=>'record','lot_number'=>'LOT-1','session_id'=>'auction','vendor_id'=>'vendor','rego_plate'=>'Private',
            'make'=>'Make','model'=>'Model','status'=>'sold','hammer_cents'=>9000,'reserve_cents'=>10000,'high_bid_id'=>'bid',
            'total_buyer_payable_cents'=>9000,'paid_cents'=>9000,'collection_authority_name'=>'Private','collection_authority_ref'=>'Private']);
        $this->row($s,'bids',['id'=>'bid','lot_id'=>'record','bidder_paddle'=>'P-1','bidder_name'=>'Private','amount_cents'=>9000]);
        $this->row($s,'settlements',['id'=>'payment','lot_id'=>'record','payment_date'=>'2089-12-16','amount_cents'=>9000,'status'=>'recorded']);
        $this->denied('visit_not_authorised',fn()=>$this->read($c));
        $this->row($s,'approvals',['id'=>'approval','lot_id'=>'record','bid_id'=>'bid','vendor_id'=>'vendor','bid_cents'=>9000,
            'reserve_cents'=>10000,'shortfall_cents'=>1000,'requested_at'=>'2089-12-15','status'=>'accepted','decided_at'=>'2089-12-16']);
        $this->denied('collector_verification_required',fn()=>$this->read($c));
        $c['collector_verified']=true;
        $this->preview($c);
        $this->denied('fields_required',fn()=>$this->read(['permitted_fields'=>['pass_ref','lot_ref','pickup_at']]+$c));
        $this->row($s,'passes',['id'=>'pass','pass_number'=>'P-1','lot_id'=>'record','release_date'=>self::DAY,
            'collector_name'=>'Private','collector_id_ref'=>'Private']);
        $this->denied('visit_not_authorised',fn()=>$this->read($c));
    }

    public function testC094ResidentBayExcluded(): void
    {
        [$s,$c]=$this->context('C094',['bay_ref'=>'bay','booking_ref'=>'record']);
        $this->row($s,'households',['id'=>'unit','unit_number'=>'UNIT-1','resident_name'=>'Private']);
        $this->row($s,'bays',['id'=>'bay','bay_code'=>'BAY-1','bay_type'=>'visitor']);
        $this->row($s,'reservations',['id'=>'record','booking_code'=>'BOOK-1','bay_id'=>'bay','household_id'=>'unit','visitor_name'=>'Private',
            'visitor_rego'=>'Private','booking_date'=>self::DAY,'start_time'=>'09:00','end_time'=>'10:30']);
        $this->preview($c,['start_at','end_at']);
        $this->seed($s,"UPDATE bays SET bay_type='resident' WHERE id='bay'");
        $this->denied('visit_not_authorised',fn()=>$this->read($c));
    }

    public function testC249ContractorInductionAndInsurance(): void
    {
        [$s,$c]=$this->context('C249',['slot_ref'=>'record','contractor_ref'=>'contractor']);
        $this->row($s,'contractors',['id'=>'contractor','contractor_code'=>'CO-1','company_name'=>'Private',
            'induction_status'=>'inducted','insurance_expiry'=>'2090-07-01']);
        $this->row($s,'access_slots',['id'=>'record','slot_code'=>'S-1','contractor_id'=>'contractor','access_date'=>self::DAY,
            'start_time'=>'10:00','end_time'=>'11:00','duration_mins'=>60,'status'=>'approved']);
        $this->preview($c,['start_at','end_at']);
        $this->seed($s,"UPDATE contractors SET insurance_expiry='2089-12-31' WHERE id='contractor'");
        $this->denied('visit_not_authorised',fn()=>$this->read($c));
    }

    public function testC323DelayedStandbyIsNotConfirmed(): void
    {
        [$s,$c]=$this->context('C323',['booking_ref'=>'record','carrier_ref'=>'carrier']);
        $this->row($s,'bays',['id'=>'bay','bay_code'=>'B-1','bay_name'=>'Bay']);
        $this->row($s,'carriers',['id'=>'carrier','carrier_code'=>'C-1','company_name'=>'Private']);
        $this->row($s,'bookings',['id'=>'record','booking_ref'=>'TRUCK-1','carrier_id'=>'carrier','bay_id'=>'bay',
            'booking_date'=>self::DAY,'start_time'=>'10:00','end_time'=>'11:00','start_min'=>600,'end_min'=>660,'status'=>'confirmed']);
        $this->preview($c,['start_at','end_at']);
        $this->seed($s,"UPDATE bookings SET status='delayed_standby' WHERE id='record'");
        $this->denied('visit_not_authorised',fn()=>$this->read($c));
    }

    public function testC417OnlyFullyAllocatedPreArrival(): void
    {
        [$s,$c]=$this->context('C417',['allocation_ref'=>'record']);
        $this->row($s,'events',['id'=>'event','event_code'=>'EV-1','title'=>'Fair','bump_in_date'=>self::DAY,
            'event_date'=>'2090-01-04','bump_out_date'=>'2090-01-05','status'=>'allocated']);
        $this->row($s,'applicants',['id'=>'app','event_id'=>'event','application_code'=>'AP-1','stall_name'=>'Private',
            'submitted_date'=>'2089-12-01','status'=>'approved']);
        $this->row($s,'pitches',['id'=>'pitch','event_id'=>'event','pitch_code'=>'P-1','zone_code'=>'Z','sequence_no'=>1]);
        $this->row($s,'allocations',['id'=>'record','event_id'=>'event','allocation_code'=>'A-1','applicant_id'=>'app','start_pitch_id'=>'pitch',
            'zone_code'=>'Z','start_seq'=>1,'end_seq'=>1,'pitch_span'=>1,'allocated_date'=>'2089-12-02',
            'bump_in_slot'=>'09:00-09:30','compliance_verified'=>1]);
        $this->denied('visit_not_authorised',fn()=>$this->read($c));
        $this->row($s,'allocation_pitches',['id'=>'link','allocation_id'=>'record','event_id'=>'event','pitch_id'=>'pitch','pitch_seq'=>1]);
        $this->preview($c,['arrival_at']);
        $this->row($s,'arrivals',['id'=>'arrival','arrival_code'=>'ARR-1','event_id'=>'event','allocation_id'=>'record','applicant_id'=>'app',
            'arrival_date'=>self::DAY,'arrival_status'=>'arrived']);
        $this->denied('visit_not_authorised',fn()=>$this->read($c));
    }

    public function testC425GuestPermissionAndExactLocalWindow(): void
    {
        [$s,$c]=$this->context('C425',['guest_token'=>'record']);
        $c+=['appearance'=>'appearance','appearance_version'=>1];
        $this->row($s,'shows',['id'=>'show','show_code'=>'SH-1','title'=>'Show']);
        $this->row($s,'guests',['id'=>'record','guest_code'=>'G-1','full_name'=>'Private','biography'=>'Private',
            'available_from'=>'2090-01-01','available_to'=>'2090-01-07']);
        $this->row($s,'episodes',['id'=>'episode','episode_code'=>'EP-1','show_id'=>'show','title'=>'Private',
            'stage'=>'pre_production','record_date'=>self::DAY]);
        $this->row($s,'appearances',['id'=>'appearance','episode_id'=>'episode','guest_id'=>'record','recording_confirmed'=>1,
            'permission_status'=>'release_signed','permission_signed_date'=>'2089-12-30']);
        $this->preview($c);
        $this->denied('window_required',fn()=>$this->read(['visit_window'=>null]+$c));
        $this->seed($s,"UPDATE appearances SET permission_status='declined' WHERE id='appearance'");
        $this->denied('visit_not_authorised',fn()=>$this->read($c));
    }
}
