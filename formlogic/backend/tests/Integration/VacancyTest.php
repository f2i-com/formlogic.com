<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\VacancyReader;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';

final class VacancyTest extends TestCase
{
    use SpecialistFixture;

    private const DAY='2090-01-03';

    private function context(string $id,string $subject,string $start='09:00',int $minutes=60,int $capacity=1): array
    {
        [$s,$d,$c]=$this->pair($id);
        $this->row($d,'services',['id'=>'svc','service_code'=>'SVC','name'=>'Local','duration_minutes'=>$minutes]);
        $c+=['record'=>'released','version'=>1,'calendar_current'=>true,'confirmed_free'=>true,
            'free_capacity'=>$capacity,'capacity_expires_at'=>time()+180,'approved_code'=>'SVC'];
        $c['local']['service']=['authority'=>$d,'value'=>'svc','revision'=>1];
        $c['local_revisions']=['service'=>1,'service_code'=>1];
        $c['calendar_release']=['route'=>$id,'source'=>$s,'destination'=>$d,'record'=>'released','version'=>1,
            'subject'=>$subject,'day'=>self::DAY,'start'=>$start,'minutes'=>$minutes,'zone'=>$c['zone'],
            'service'=>'svc','revision'=>1,'capacity'=>$capacity,'expires_at'=>$c['capacity_expires_at']];
        foreach ($c['permitted_fields'] as $field) {
            if (str_ends_with($field,'_ref')) $this->bind($c,$field,$subject);
        }
        return [$s,$c];
    }

    /** Static fixture columns only, isolated native databases. */
    private function row(string $s,string $table,array $data,bool $timestamps=true): void
    {
        if ($timestamps) $data+=['created_at'=>'2026-01-01T00:00:00Z','updated_at'=>'2026-01-01T00:00:00Z'];
        $columns=implode(',',array_keys($data));
        $params=implode(',',array_fill(0,count($data),'?'));
        $this->seed($s,"INSERT INTO $table ($columns) VALUES ($params)",array_values($data));
    }

    private function read(array $c): array
    {
        $op=$this->design['connections'][$c['route']]['mode']==='Lookup'?'lookup':'propose';
        return (new VacancyReader($this->native))->read($c['route'],$op,$c,$c['permitted_fields']);
    }

    private function preview(array $c): void
    {
        $facts=$this->read($c);
        self::assertSame(array_values(array_diff($c['permitted_fields'],['service_code'])),array_keys($facts));
        self::assertSame('Australia/Sydney',($facts['start_at']??$facts['window_at'])['zone']);
        if (isset($facts['duration_min'])) self::assertSame($c['calendar_release']['minutes'],$facts['duration_min']);
        if (isset($facts['capacity_count'])) self::assertSame($c['free_capacity'],$facts['capacity_count']);
        foreach ($c['alias_bindings']??[] as $k=>$binding) self::assertSame($binding['value'],$facts[$k]);
        $changed=$c['calendar_release'];
        $changed['version']=2;
        $this->denied('stale_release',fn()=>$this->read(['calendar_release'=>$changed]+$c));
        $this->denied('capacity_unavailable',fn()=>$this->read(['free_capacity'=>0]+$c));
        $this->denied('not_permitted',fn()=>$this->read(['grants_current'=>false]+$c));
    }

    public function testC183SharedBathIsRechecked(): void
    {
        [$s,$c]=$this->context('C183','table');
        $this->row($s,'clients',['id'=>'client','client_code'=>'C-1','full_name'=>'Private']);
        $this->row($s,'pets',['id'=>'pet','pet_code'=>'PET-1','client_id'=>'client','name'=>'Private']);
        foreach (['bath','table'] as $station) {
            $this->row($s,'stations',['id'=>$station,'station_code'=>$station,'station_type'=>$station,'name'=>'Station']);
        }
        $base=['client_id'=>'client','pet_id'=>'pet','booking_date'=>self::DAY,'bath_station_id'=>'bath',
            'bath_start_time'=>'09:00','bath_end_time'=>'09:30','bath_start_min'=>540,'bath_end_min'=>570,
            'groom_station_id'=>'table','groom_start_time'=>'09:30','groom_end_time'=>'10:00','groom_start_min'=>570,'groom_end_min'=>600];
        $this->row($s,'appointments',['id'=>'released','appointment_code'=>'A-1','status'=>'cancelled']+$base);
        $this->preview($c);
        $this->row($s,'appointments',['id'=>'new','appointment_code'=>'A-2']+$base);
        $this->denied('capacity_unavailable',fn()=>$this->read($c));
    }

    public function testC186CancelledTravelLineCannotCreateWindow(): void
    {
        [$s,$c]=$this->context('C186','van');
        $this->row($s,'vans',['id'=>'van','van_code'=>'V-1','name'=>'Van']);
        $this->row($s,'households',['id'=>'home','household_code'=>'H-1','contact_name'=>'Private','street_address'=>'Private',
            'suburb'=>'Private','registered_date'=>'2089-01-01']);
        $this->row($s,'pets',['id'=>'pet','pet_code'=>'P-1','household_id'=>'home','name'=>'Private','breed'=>'Private']);
        $base=['van_id'=>'van','household_id'=>'home','route_date'=>self::DAY];
        $this->row($s,'stops',['id'=>'stop','stop_code'=>'S-1','arrival_start_min'=>480]+$base);
        $this->row($s,'bookings',['id'=>'cancel','booking_code'=>'B-1','stop_id'=>'stop','pet_id'=>'pet',
            'status'=>'cancelled','duration_minutes'=>0]+$base);
        $this->denied('route_window_required',fn()=>$this->read(['record'=>'cancel']+$c));
        foreach (['released'=>15,'second'=>25] as $key=>$minutes) {
            $this->row($s,'pets',['id'=>$key,'pet_code'=>'P-'.$key,'household_id'=>'home','name'=>'Private','breed'=>'Private']);
            $this->row($s,'bookings',['id'=>$key,'booking_code'=>'B-'.$key,'stop_id'=>'stop','pet_id'=>$key,
                'duration_minutes'=>$minutes,'water_litres'=>30]+$base);
        }
        $c['calendar_release']+=['travel_minutes'=>20,'required_litres'=>50,'available_until'=>620];
        $this->preview($c);
        $c['calendar_release']['required_litres']=250;
        $this->denied('capacity_unavailable',fn()=>$this->read($c));
    }

    public function testC205NoCreditOrDeposit(): void
    {
        [$s,$c]=$this->context('C205','artist');
        $this->row($s,'artists',['id'=>'artist','artist_code'=>'A-1','display_name'=>'Private']);
        $this->row($s,'requests',['id'=>'req','request_code'=>'R-1','artist_id'=>'artist','client_name'=>'Private',
            'title'=>'Private','enquiry_date'=>'2089-01-01']);
        $this->row($s,'sessions',['id'=>'released','session_code'=>'S-1','request_id'=>'req','artist_id'=>'artist',
            'session_date'=>self::DAY,'start_min'=>540,'end_min'=>600,'duration_min'=>60,'status'=>'cancelled']);
        $this->preview($c);
        $this->seed($s,"UPDATE artists SET status='archived' WHERE id='artist'");
        $this->denied('capacity_unavailable',fn()=>$this->read($c));
    }

    public function testC206VoidedFittingNeedsApprovedSpan(): void
    {
        [$s,$c]=$this->context('C206','released');
        $this->row($s,'clients',['id'=>'client','client_code'=>'C-1','display_name'=>'Private']);
        $this->row($s,'profiles',['id'=>'profile','profile_code'=>'P-1','client_id'=>'client','measured_date'=>'2089-01-02']);
        $this->row($s,'samples',['id'=>'sample','sample_code'=>'S-1','client_id'=>'client','colour_code'=>'BRN']);
        $this->row($s,'orders',['id'=>'order','order_number'=>'O-1','client_id'=>'client','profile_id'=>'profile','sample_id'=>'sample',
            'ordered_date'=>'2089-01-03','supplier_due_date'=>'2089-01-31','fitting_target_date'=>self::DAY]);
        $this->row($s,'revisions',['id'=>'rev','revision_code'=>'R-1','order_id'=>'order','client_id'=>'client']);
        $this->row($s,'fittings',['id'=>'released','fitting_number'=>'F-1','order_id'=>'order','client_id'=>'client',
            'revision_id'=>'rev','fitting_date'=>self::DAY,'fitting_time'=>'09:00','status'=>'voided','voided_at'=>'2089-02-01']);
        $this->denied('release_required',fn()=>$this->read(['calendar_release'=>null]+$c));
        $this->preview($c);
    }

    public function testC208ReadOnlyVoucherWindow(): void
    {
        [$s,$c]=$this->context('C208','released');
        $this->row($s,'vouchers',['id'=>'voucher','voucher_code'=>'V-1','title'=>'Gift','purchaser_name'=>'Private',
            'recipient_name'=>'Private','issued_date'=>'2089-09-01','expiry_date'=>'2090-04-30']);
        $this->row($s,'bookings',['id'=>'released','appointment_ref'=>'A-1','voucher_id'=>'voucher','service_name'=>'Private',
            'client_name'=>'Private','booking_date'=>self::DAY,'start_time'=>'09:00','duration_minutes'=>60,'status'=>'cancelled']);
        $this->preview($c);
        $this->denied('operation_not_permitted',fn()=>(new VacancyReader($this->native))->read('C208','propose',$c,$c['permitted_fields']));
    }

    private function swim(string $id): array
    {
        [$s,$c]=$this->context($id,'level','09:00',60,2);
        $c['occurrence']=self::DAY;
        $this->row($s,'levels',['id'=>'level','level_code'=>'LV-1','name'=>'First','max_lane_capacity'=>4]);
        $this->row($s,'learners',['id'=>'learner','learner_code'=>'L-1','full_name'=>'Private','current_level_id'=>'level']);
        $this->row($s,'classes',['id'=>'released','class_code'=>'C-1','level_id'=>'level','title'=>'Class',
            'day_of_week'=>'tue','start_time'=>'09:00','duration_min'=>60,'max_capacity'=>2,'term_start_date'=>'2090-01-01','term_end_date'=>'2090-02-01']);
        return [$s,$c];
    }

    public function testC225AvailableClassPlacesRecounted(): void
    {
        [$s,$c]=$this->swim('C225');
        $this->row($s,'bookings',['id'=>'b','booking_code'=>'B-1','class_id'=>'released','level_id'=>'level',
            'learner_id'=>'learner','lesson_date'=>self::DAY,'status'=>'cancelled']);
        $this->preview($c);
        $this->seed($s,"UPDATE bookings SET status='booked' WHERE id='b'");
        $this->denied('capacity_unavailable',fn()=>$this->read($c));
    }

    public function testC407ReleasedPlaceRequiresCompletedTransfer(): void
    {
        [$s,$c]=$this->swim('C407');
        $this->seed($s,"UPDATE classes SET id='prior' WHERE id='released'");
        $this->row($s,'levels',['id'=>'next','level_code'=>'LV-2','name'=>'Next','stage_order'=>2,'max_lane_capacity'=>4]);
        $this->row($s,'classes',['id'=>'after','class_code'=>'C-2','level_id'=>'next','title'=>'Class 2',
            'day_of_week'=>'tue','start_time'=>'11:00','duration_min'=>60,'max_capacity'=>2,'term_start_date'=>'2090-01-01','term_end_date'=>'2090-02-01']);
        $this->row($s,'transfers',['id'=>'released','transfer_code'=>'T-1','learner_id'=>'learner','from_level_id'=>'level',
            'to_level_id'=>'next','from_class_id'=>'prior','to_class_id'=>'after','effective_date'=>self::DAY,'moved_bookings_count'=>1]);
        $this->row($s,'bookings',['id'=>'b','booking_code'=>'B-1','class_id'=>'after','level_id'=>'next','learner_id'=>'learner',
            'lesson_date'=>self::DAY,'transferred_from_class_id'=>'prior','transfer_id'=>'released']);
        $this->preview($c);
        $this->seed($s,"UPDATE transfers SET status='reversed' WHERE id='released'");
        $this->denied('capacity_unavailable',fn()=>$this->read($c));
    }

    public function testC307CostumeFittingNotGarmentAvailability(): void
    {
        [$s,$c]=$this->context('C307','released');
        $this->row($s,'performers',['id'=>'person','full_name'=>'Private']);
        $this->row($s,'garments',['id'=>'piece','garment_code'=>'G-1','name'=>'Hat','size_label'=>'S']);
        $this->row($s,'fittings',['id'=>'released','fitting_ref'=>'F-1','performer_id'=>'person','garment_id'=>'piece',
            'fitting_date'=>self::DAY,'start_time'=>'09:00','end_time'=>'10:00','status'=>'cancelled']);
        $this->preview($c);
    }

    public function testC350CancelledTailoringSlot(): void
    {
        [$s,$c]=$this->context('C350','released');
        $this->row($s,'customers',['id'=>'customer','customer_code'=>'C-1','full_name'=>'Private']);
        $this->row($s,'tickets',['id'=>'ticket','ticket_ref'=>'T-1','customer_id'=>'customer',
            'intake_date'=>'2089-12-21','promised_date'=>'2090-01-09']);
        $this->row($s,'fittings',['id'=>'released','fitting_code'=>'F-1','ticket_id'=>'ticket','customer_id'=>'customer',
            'fitting_date'=>self::DAY,'fitting_time'=>'09:00','status'=>'cancelled']);
        $this->preview($c);
    }

    public function testC384CohortRequiresWithdrawal(): void
    {
        [$s,$c]=$this->context('C384','group');
        $this->row($s,'class_levels',['id'=>'level','level_code'=>'L-1','name'=>'Stage']);
        $this->row($s,'cohorts',['id'=>'group','cohort_code'=>'G-1','title'=>'Course','class_level_id'=>'level','day_of_week'=>'Tuesday',
            'start_time'=>'09:00','start_date'=>'2090-01-01','end_date'=>'2090-02-01','max_dogs'=>4,'status'=>'active']);
        $this->row($s,'sessions',['id'=>'released','session_code'=>'S-1','cohort_id'=>'group','session_date'=>self::DAY,'title'=>'Class']);
        $this->denied('capacity_unavailable',fn()=>$this->read($c));
        $this->row($s,'households',['id'=>'home','household_code'=>'H-1','household_name'=>'Private']);
        $this->row($s,'dogs',['id'=>'dog','dog_code'=>'D-1','household_id'=>'home','name'=>'Private']);
        $this->row($s,'enrolments',['id'=>'entry','enrolment_code'=>'E-1','cohort_id'=>'group','dog_id'=>'dog',
            'household_id'=>'home','enrol_date'=>'2089-01-01','status'=>'withdrawn']);
        $this->preview($c);
    }

    public function testC391ReleasedOccurrenceWithoutEquipment(): void
    {
        [$s,$c]=$this->context('C391','room');
        $c+=['occurrence'=>'booking','occurrence_version'=>1];
        $this->row($s,'rooms',['id'=>'room','room_code'=>'R-1','name'=>'Room']);
        $this->row($s,'practitioners',['id'=>'person','practitioner_code'=>'P-1','full_name'=>'Private','specialty'=>'Private']);
        $base=['room_id'=>'room','practitioner_id'=>'person','start_min'=>540,'end_min'=>600];
        $this->row($s,'series',['id'=>'released','series_code'=>'S-1','title'=>'Private','day_of_week'=>2,
            'start_date'=>'2090-01-01','end_date'=>'2090-02-01']+$base);
        $this->row($s,'bookings',['id'=>'booking','booking_code'=>'B-1','series_id'=>'released','booking_date'=>self::DAY,
            'session_title'=>'Private','released_at'=>'2089-12-01','status'=>'released']+$base);
        $this->preview($c);
        $this->seed($s,"UPDATE series SET default_resource_ids_json='[\"device\"]' WHERE id='released'");
        $this->denied('capacity_unavailable',fn()=>$this->read($c));
    }

    public function testC392BarberQueueHasPriority(): void
    {
        [$s,$c]=$this->context('C392','chair');
        $this->row($s,'barbers',['id'=>'person','barber_code'=>'B-1','display_name'=>'Private']);
        $this->row($s,'chairs',['id'=>'chair','chair_code'=>'C-1','chair_name'=>'Chair','barber_id'=>'person']);
        $this->row($s,'appointments',['id'=>'released','appointment_code'=>'A-1','service_date'=>self::DAY,
            'start_time'=>'09:00','customer_name'=>'Private','service_name'=>'Cut','barber_id'=>'person','chair_id'=>'chair',
            'duration_minutes'=>60,'status'=>'cancelled']);
        $this->preview($c);
        $this->row($s,'tickets',['id'=>'ticket','ticket_code'=>'T-1','display_number'=>1,'service_date'=>self::DAY,
            'customer_name'=>'Private','service_name'=>'Cut','preferred_barber_id'=>'person']);
        $this->denied('capacity_unavailable',fn()=>$this->read($c));
    }

    public function testC399TravelBufferProtectsDrivingLesson(): void
    {
        [$s,$c]=$this->context('C399','vehicle');
        $this->row($s,'locations',['id'=>'pickup','location_code'=>'P-1','name'=>'Private']);
        $this->row($s,'learners',['id'=>'person','learner_code'=>'L-1','full_name'=>'Private']);
        $this->row($s,'vehicles',['id'=>'vehicle','vehicle_code'=>'V-1','name'=>'Car']);
        $base=['learner_id'=>'person','vehicle_id'=>'vehicle','pickup_location_id'=>'pickup',
            'lesson_date'=>self::DAY,'planned_minutes'=>60,'travel_buffer_minutes'=>15];
        $this->row($s,'lessons',['id'=>'released','lesson_code'=>'LESSON-1','start_time'=>'09:00','end_time'=>'10:00',
            'start_min'=>540,'end_min'=>600,'status'=>'cancelled']+$base);
        $this->preview($c);
        $this->row($s,'lessons',['id'=>'other','lesson_code'=>'LESSON-2','start_time'=>'10:10','end_time'=>'11:10',
            'start_min'=>610,'end_min'=>670]+$base);
        $this->denied('capacity_unavailable',fn()=>$this->read($c));
    }

    public function testC412AnonymousPickupWindow(): void
    {
        [$s,$c]=$this->context('C412','released','09:00',120);
        $this->row($s,'households',['id'=>'home','ref_code'=>'PRIVATE-1']);
        $this->row($s,'appointments',['id'=>'released','appointment_code'=>'A-1','household_id'=>'home','pickup_date'=>self::DAY,
            'status'=>'cancelled','cancelled_at'=>'2089-12-01']);
        $this->preview($c);
        $this->seed($s,"UPDATE settings SET pickup_windows='[]' WHERE id=1");
        $this->denied('invalid_window',fn()=>$this->read($c));
    }
}
