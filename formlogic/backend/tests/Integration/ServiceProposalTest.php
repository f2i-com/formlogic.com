<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\ServiceProposalReader;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';
require_once __DIR__.'/RequestWizardChecks.php';

final class ServiceProposalTest extends TestCase
{
    use SpecialistFixture, RequestWizardChecks;

    private function context(string $route,string $record,string $subject,array $mappings): array
    {
        [$s,$d,$c]=$this->pair($route);
        $c+=['record'=>$record,'mapped_record'=>$record,'mapped_subject'=>$subject,'version'=>1];
        foreach ($mappings as $name=>$key) {
            $c['local'][$name]=['authority'=>$d,'value'=>$key,'revision'=>1];
            $c['local_revisions'][$name]=1;
        }
        return [$s,$d,$c];
    }

    private function read(array $c,string $operation='propose'): array
    {
        return (new ServiceProposalReader($this->native))->read($c['route'],$operation,$c,$c['permitted_fields']);
    }

    /** Table and column names below are test constants. */
    private function row(string $app,string $table,array $values,bool $timestamps=true): void
    {
        if ($timestamps) $values+=['created_at'=>'2026-01-01T00:00:00Z','updated_at'=>'2026-01-01T00:00:00Z'];
        $columns=implode(',',array_keys($values));
        $params=implode(',',array_fill(0,count($values),'?'));
        $this->seed($app,"INSERT INTO $table ($columns) VALUES ($params)",array_values($values));
    }

    public function testC097CleaningChecklistIsNotMeasuredLinen(): void
    {
        [$s,,$c]=$this->context('C097','task','room',[]);
        $this->row($s,'rooms',['id'=>'room','room_code'=>'R-1','room_name'=>'Dorm']);
        $this->row($s,'beds',['id'=>'bed','room_id'=>'room','bed_code'=>'B-1','bed_label'=>'Bed']);
        $this->row($s,'cleaning_tasks',['id'=>'task','room_id'=>'room','bed_id'=>'bed','task_type'=>'midstay_linen',
            'status'=>'completed','due_date'=>'2026-01-01','checklist_json'=>'["10 towels"]']);
        $this->denied('linen_breakdown_required',fn()=>$this->read($c));
        $this->denied('operation_not_permitted',fn()=>$this->read($c,'apply'));
    }

    public function testC099SelectedSailingPreviewRespectsConfirmedSeats(): void
    {
        [$s,$d,$c]=$this->context('C099','cruise','v',['sailing_ref'=>'sail']);
        $this->row($s,'trips',['id'=>'trip','trip_code'=>'TRIP-1','trip_title'=>'Tour','destination_region'=>'Bay',
            'traveller_name'=>'Private','start_date'=>'2090-01-01','end_date'=>'2090-01-03','party_size'=>3]);
        $this->row($s,'versions',['id'=>'v','version_code'=>'V-1','trip_id'=>'trip','option_label'=>'Bay','is_frozen'=>1,'status'=>'selected']);
        $this->seed($s,"UPDATE trips SET status='confirmed',selected_version_id='v' WHERE id='trip'");
        $this->row($s,'days',['id'=>'day','trip_id'=>'trip','version_id'=>'v','day_number'=>2,
            'day_date'=>'2090-01-02','city_or_location'=>'Bay','day_title'=>'Cruise']);
        $this->row($s,'services',['id'=>'cruise','service_code'=>'S-1','trip_id'=>'trip','version_id'=>'v','day_id'=>'day',
            'title'=>'Trip','service_type'=>'cruise','start_time'=>'09:00','quantity'=>3,'net_cost_cents'=>500]);
        $this->row($d,'vessels',['id'=>'boat','vessel_code'=>'B-1','vessel_name'=>'Boat','max_passengers'=>4]);
        $this->row($d,'sailings',['id'=>'sail','sailing_code'=>'SAIL-1','vessel_id'=>'boat','trip_title'=>'Trip',
            'sailing_date'=>'2090-01-02','departure_time'=>'09:00','return_time'=>'12:00','seat_capacity'=>4,
            'seat_price_cents'=>1000,'private_charter_price_cents'=>5000]);
        $this->denied('seat_basis_required',fn()=>$this->read($c));
        $c['quantity_is_passengers']=true;
        self::assertSame(['itinerary_ref'=>'V-1','seat_count'=>3],$this->read($c));
        $this->wizardChecks($c['route'],$s,$d,$this->read($c));
        $this->row($d,'reservations',['id'=>'res','booking_code'=>'BOOK-1','sailing_id'=>'sail','lead_guest_name'=>'Private',
            'booking_type'=>'shared_seat','seat_count'=>2,'unit_price_cents'=>1000,'total_price_cents'=>2000]);
        $this->denied('seats_unavailable',fn()=>$this->read($c));
        $this->seed($s,"UPDATE services SET status='cancelled' WHERE id='cruise'");
        $this->denied('stale_record',fn()=>$this->read($c));
    }

    public function testC131PrivateFittingStopsAtDateConflict(): void
    {
        [$s,$d,$c]=$this->context('C131','fit','gown',['garment_ref'=>'garment']);
        $this->bind($c,'order_ref','order');
        $this->row($s,'clients',['id'=>'client','client_code'=>'CLIENT-1','bride_name'=>'Private','wedding_date'=>'2090-02-01']);
        $this->row($s,'gowns',['id'=>'gown','style_code'=>'STYLE-1','designer_name'=>'Private','gown_name'=>'Gown']);
        $this->row($s,'orders',['id'=>'order','order_ref'=>'ORDER-1','client_id'=>'client','gown_id'=>'gown','order_date'=>'2089-12-01',
            'wedding_date'=>'2090-02-01','supplier_delivery_date'=>'2090-01-01','status'=>'in_fittings']);
        $this->row($s,'fittings',['id'=>'fit','fitting_code'=>'FIT-1','order_id'=>'order','client_id'=>'client',
            'fitting_date'=>'2090-01-03','fitting_time'=>'10:00','client_notes'=>'Private']);
        $this->row($s,'deadlines',['id'=>'due','order_id'=>'order','client_id'=>'client','milestone_key'=>'first_fitting',
            'milestone_label'=>'First','target_date'=>'2090-01-04','updated_at'=>'2089-12-01'],false);
        $this->row($d,'customers',['id'=>'client','customer_code'=>'CUST-1','full_name'=>'Private']);
        $this->row($d,'services',['id'=>'service','service_code'=>'ALT-1','service_name'=>'Alteration']);
        $this->row($d,'tickets',['id'=>'ticket','ticket_ref'=>'T-1','customer_id'=>'client','intake_date'=>'2090-01-01','promised_date'=>'2090-01-04']);
        $this->row($d,'garments',['id'=>'garment','garment_code'=>'G-1','ticket_id'=>'ticket','customer_id'=>'client',
            'service_id'=>'service','garment_type'=>'bridal','garment_label'=>'Gown','due_date'=>'2090-01-04','status'=>'awaiting_fitting']);
        $facts=$this->read($c);
        self::assertSame(['order_ref','fitting_at','due_date'],array_keys($facts));
        self::assertSame($c['alias_bindings']['order_ref']['value'],$facts['order_ref']);
        self::assertSame('2090-01-04',$facts['due_date']);
        $this->seed($s,"UPDATE fittings SET is_impossible=1 WHERE id='fit'");
        $this->denied('stale_record',fn()=>$this->read($c));
    }

    public function testC192ClinicOnlyReleasesOneFreeSlot(): void
    {
        [$s,$d,$c]=$this->context('C192','slot','Physiotherapy',['resource_ref'=>'service']);
        $this->bind($c,'slot_ref','slot');
        $c+=['calendar_current'=>true,'confirmed_free'=>true,'free_capacity'=>1,'capacity_expires_at'=>time()+150];
        $this->row($s,'slots',['id'=>'slot','slot_code'=>'SLOT-1','service_type'=>'Physiotherapy','clinician_name'=>'Private',
            'slot_date'=>'2090-01-03','day_of_week'=>(new \DateTimeImmutable('2090-01-03'))->format('l'),
            'start_time'=>'09:00','duration_minutes'=>30,'contact_window'=>'Morning','notes'=>'Private']);
        $this->row($d,'services',['id'=>'service','service_code'=>'SVC-1','name'=>'Session','duration_minutes'=>30]);
        $this->denied('clinic_policy_required',fn()=>$this->read($c));
        $c['clinic_release']=true;
        $facts=$this->read($c);
        self::assertSame(['slot_ref','start_at','duration_min'],array_keys($facts));
        self::assertSame($c['alias_bindings']['slot_ref']['value'],$facts['slot_ref']);
        self::assertSame(30,$facts['duration_min']);
        $this->denied('operation_not_permitted',fn()=>$this->read($c,'apply'));
        $this->row($d,'openings',['id'=>'opening','opening_code'=>'OPEN-1','service_id'=>'service','practitioner_name'=>'Private',
            'slot_date'=>'2090-01-03','start_time'=>'09:15','end_time'=>'09:45','duration_minutes'=>30]);
        $this->denied('capacity_unavailable',fn()=>$this->read($c));
        $this->seed($s,"UPDATE slots SET status='held' WHERE id='slot'");
        $this->denied('stale_record',fn()=>$this->read($c));
    }

    public function testC246PublishedSessionNeedsOperationalRoom(): void
    {
        [$s,$d,$c]=$this->context('C246','session','space',['room_ref'=>'room']);
        $this->row($s,'tracks',['id'=>'track','track_code'=>'TR-1','name'=>'Track']);
        $this->row($s,'rooms',['id'=>'space','room_code'=>'ROOM-1','name'=>'Room']);
        $this->row($s,'sessions',['id'=>'session','session_code'=>'SESSION-1','track_id'=>'track','room_id'=>'space',
            'title'=>'Private','session_date'=>'2090-01-03','start_time'=>'09:30','end_time'=>'10:30','start_min'=>570,
            'end_min'=>630,'status'=>'published','published_at'=>'2089-12-01']);
        $this->row($d,'rooms',['id'=>'room','room_code'=>'REMOTE-1','name'=>'Main']);
        $facts=$this->read($c);
        self::assertSame(['session_ref','start_at','end_at'],array_keys($facts));
        self::assertSame('SESSION-1',$facts['session_ref']);
        $this->wizardChecks($c['route'],$s,$d,$this->read($c));
        self::assertSame('Australia/Sydney',$facts['start_at']['zone']);
        $this->row($d,'events',['id'=>'other','event_code'=>'EVT-1','room_id'=>'room','title'=>'Meeting','organiser_name'=>'Private',
            'event_date'=>'2090-01-03','start_time'=>'10:15','end_time'=>'10:45']);
        $this->denied('room_unavailable',fn()=>$this->read($c));
        $this->seed($s,"UPDATE sessions SET status='cancelled' WHERE id='session'");
        $this->denied('stale_record',fn()=>$this->read($c));
    }

    public function testC286NoCostFromRosterOrRejectedEntry(): void
    {
        [$s,$d,$c]=$this->context('C286','approval','job',['job_ref'=>'local']);
        $this->bind($c,'period_ref','sheet');
        $c+=['originator'=>'sender','finance_reviewer'=>'receiver','approved_version'=>true,'period_open'=>true,
            'duplicates_checked'=>true,'currency'=>'AUD','mapped_timesheet'=>'sheet','existing_labour_checked'=>true];
        $this->row($s,'staff',['id'=>'staff','staff_code'=>'S-1','full_name'=>'Private']);
        $this->row($s,'jobs',['id'=>'job','job_code'=>'J-1','name'=>'Job']);
        $this->row($s,'codes',['id'=>'code','code'=>'C-1','label'=>'Private']);
        $this->row($s,'timesheets',['id'=>'sheet','timesheet_code'=>'TS-1','staff_id'=>'staff',
            'week_start_date'=>'2026-01-05','week_end_date'=>'2026-01-11','status'=>'approved']);
        $common=['staff_id'=>'staff','timesheet_id'=>'sheet','job_id'=>'job','code_id'=>'code'];
        $this->row($s,'entries',$common+['id'=>'entry','entry_code'=>'E-1','work_date'=>'2026-01-07','hours_hundredths'=>125,
            'approved_at'=>'2026-01-08','approved_by'=>'Manager','approved_cost_rate_cents'=>4000,'approved_cost_cents'=>5000,'status'=>'approved']);
        $this->row($s,'approvals',$common+['id'=>'approval','approval_code'=>'A-1','entry_id'=>'entry','actor_name'=>'Manager',
            'decision'=>'approved','hours_hundredths_snapshot'=>125,'cost_rate_cents_snapshot'=>4000,'cost_cents_snapshot'=>5000,
            'currency_snapshot'=>'AUD','created_at'=>'2026-01-08'],false);
        $this->row($d,'jobs',['id'=>'local','job_code'=>'J-2','title'=>'Job','customer_name'=>'Private']);
        $this->denied('approved_labour_required',fn()=>$this->read(['cost_source'=>'scheduled_shift']+$c));
        $c['cost_source']='approved_entry';
        $facts=$this->read($c);
        self::assertSame(['period_ref'=>$c['alias_bindings']['period_ref']['value'],'duration_min'=>75,
            'cost_minor'=>5000,'currency'=>'AUD'],$facts);
        $this->denied('operation_not_permitted',fn()=>$this->read($c,'apply'));
        try {
            $this->seed($s,"UPDATE entries SET status='rejected' WHERE id='entry'");
            self::fail('Expected native cost invariant');
        } catch (\PDOException $e) {
            self::assertStringContainsString('UNAPPROVED_NONZERO_COST',$e->getMessage());
        }
        $this->seed($s,"UPDATE entries SET status='rejected',approved_at='',approved_by='',
            approved_cost_rate_cents=0,approved_cost_cents=0 WHERE id='entry'");
        $this->denied('stale_record',fn()=>$this->read($c));
    }

    public function testC314ApprovedSelectionOnlyAndExactWholeUnits(): void
    {
        [$s,$d,$c]=$this->context('C314','choice','room',['room_ref'=>'local','product_ref'=>'item']);
        $c['mapped_product']='product';
        $this->row($s,'projects',['id'=>'project','project_code'=>'PR-1','client_name'=>'Private']);
        $this->row($s,'rooms',['id'=>'room','project_id'=>'project','room_code'=>'R-1','name'=>'Room']);
        $this->row($s,'allowances',['id'=>'allow','project_id'=>'project','room_id'=>'room','allowance_code'=>'A-1',
            'category'=>'Furniture','title'=>'Table','status'=>'approved']);
        $this->row($s,'products',['id'=>'product','sku'=>'SKU-1','supplier_name'=>'Private','category'=>'Furniture','name'=>'Table']);
        $this->row($s,'choices',['id'=>'choice','choice_ref'=>'CH-1','project_id'=>'project','allowance_id'=>'allow',
            'product_id'=>'product','product_name'=>'Table','sku'=>'SKU-1','qty_tenths'=>20,'status'=>'approved']);
        $this->row($d,'rooms',['id'=>'local','room_code'=>'R-2','project_name'=>'Project','room_name'=>'Room','client_name'=>'Private']);
        $this->row($d,'products',['id'=>'item','product_code'=>'PROD-1','room_id'=>'local','item_name'=>'Table',
            'required_qty'=>2,'unit_label'=>'each']);
        $this->denied('stale_record',fn()=>$this->read($c));
        $this->row($s,'approvals',['id'=>'approval','approval_ref'=>'AP-1','project_id'=>'project','allowance_id'=>'allow',
            'choice_id'=>'choice','decision'=>'approved','approved_at'=>'2026-01-02','approved_by_id'=>'builder',
            'product_snapshot_json'=>'{"choice_ref":"CH-1","sku":"SKU-1","qty_display":"2.0","unit_label":"each"}'],false);
        self::assertSame(['product_ref'=>'product','quantity'=>'2','unit'=>'each'],$this->read($c));
        $this->wizardChecks($c['route'],$s,$d,$this->read($c));
        $this->seed($s,"UPDATE choices SET qty_tenths=30 WHERE id='choice'");
        $this->denied('approval_mismatch',fn()=>$this->read($c));
        $this->seed($s,"UPDATE choices SET qty_tenths=25 WHERE id='choice'");
        $this->denied('unrepresentable_quantity',fn()=>$this->read($c));
    }
}
