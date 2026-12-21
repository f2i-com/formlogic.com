<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Tests\Suites\SuiteConsentFixture;

use FormLogic\Services\AppUserService;
use FormLogic\Services\Workspace\{AuthorityLookup,MiningContract,RouteCards,WorkspaceService};
use PHPUnit\Framework\TestCase;

final class RouteCardsTest extends TestCase
{
    use SpecialistFixture { setUp as private initialise; }

    private array $previous=[];
    private WorkspaceService $host;

    protected function setUp(): void
    {
        $this->initialise();
        $this->host=new WorkspaceService($this->mysql,$this->native,new AppUserService($this->mysql));
        foreach (['WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS','WORKSPACE_CONNECTION_EPOCH'] as $key) {
            $this->previous[$key]=$_ENV[$key]??null;
            $_ENV[$key]=$key==='WORKSPACE_CONNECTION_EPOCH'?bin2hex(random_bytes(12)):'1';
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->previous as $key=>$value) {
            if ($value===null) unset($_ENV[$key]); else $_ENV[$key]=$value;
        }
    }

    private function runHost(string $app,string $operation,array $data=[]): array
    {
        return $this->host->run($app,$this->user,['operation'=>$operation]+$data);
    }

    private ?SuiteConsentFixture $roomProof=null;

    private function link(string $a,string $b,string $recipe,string $ref,string $target): array
    {
        $definition=MiningContract::recipe($recipe);
        foreach (['source'=>$a,'destination'=>$b] as $side=>$app) {
            $family=$definition[$side];
            $site=RouteCards::PACKS[$family][4]??(isset(AuthorityLookup::PACKS[$family])?explode('.',AuthorityLookup::PACKS[$family][4])[1]:'default_site_name');
            $table=$family==='workshop'?'business_settings':'settings';
            $this->seed($app,"UPDATE $table SET setup_completed=1, $site='West'");
        }
        $business=$this->runHost($a,'business',['label'=>'Test'])['id'];
        $data=['business'=>$business,'destination'=>$b,'recipe'=>$recipe,'reference'=>$ref,'target'=>$target,
            'selection'=>array_intersect_key($definition,array_flip(['fields','targetFields'])),
            'confirmedSite'=>true,'checkPeriodConfirmed'=>true,'zone'=>'Australia/Sydney','expiresAt'=>time()+600];
        foreach ([$a=>$ref,$b=>$target] as $app=>$row) {
            $page=$this->runHost($a,'choices',['instance'=>$app]+$data);
            self::assertContains($row,array_column($page['rows'],'id'));
            self::assertStringNotContainsString('Secret',json_encode($page,JSON_THROW_ON_ERROR));
        }
        $this->denied('site_confirmation_required',fn()=>$this->runHost($a,'preview',['confirmedSite'=>false]+$data));
        $this->denied('owner_review_required',fn()=>$this->runHost($a,'preview',['delegate'=>'Bob']+$data));
        if ($recipe==='C209') $this->denied('chair_expiry_required',
            fn()=>$this->runHost($a,'preview',['expiresAt'=>null]+$data));
        if ($recipe==='C362') $this->denied('period_confirmation_required',
            fn()=>$this->runHost($a,'preview',['checkPeriodConfirmed'=>false]+$data));
        $preview=$this->runHost($a,'preview',$data);
        self::assertStringNotContainsString('Secret',json_encode($preview,JSON_THROW_ON_ERROR));
        $this->denied('stale_preview',fn()=>$this->runHost($a,'activate',['enrol'=>true,'confirm'=>'stale']+$data));
        if ($recipe==='C089' && SuiteConsentFixture::requested()) {
            $this->roomProof=new SuiteConsentFixture($this->mysql,$this->native,$this->pack,$this->user,$this->tmp,$a,$data,'West');
            $live=$this->roomProof->activate($preview['reviewFields']);
            return ['link'=>$live['id'],'revision'=>$live['revision'],'confirm'=>$live['digest']];
        }
        $live=$this->runHost($a,'activate',['enrol'=>true,'confirm'=>$preview['digest']]+$data);
        self::assertSame('read',$live['status']);
        return ['link'=>$live['id'],'revision'=>$live['revision'],'confirm'=>$preview['digest']];
    }

    public function testRoomReviewRequiresSpecificConsentAndNeverCreatesAnEventInTheGuest(): void
    {
        [$a,$b]=$this->pair('C089');
        $this->seed($a,"INSERT INTO plans (id,plan_code,plan_name) VALUES ('plan','P','Secret')");
        $this->seed($a,"INSERT INTO spaces (id,space_code,space_name,space_type,capacity) VALUES ('room','R-09','Secret','meeting_room',10)");
        $this->seed($a,"INSERT INTO members (id,member_code,full_name,plan_id,created_at,updated_at) VALUES ('m','M','Secret','plan','X','X')");
        $this->seed($a,"INSERT INTO bookings (id,booking_ref,member_id,space_id,booking_date,start_time,end_time,duration_minutes,purpose,created_at,updated_at)
            VALUES ('booking','B-01','m','room','2090-03-01','10:00','10:30',30,'Secret','X','X')");
        $this->seed($b,"INSERT INTO rooms (id,room_code,name,created_at,updated_at) VALUES ('dest','R-09','Secret','X','X')");
        $link=$this->link($a,$b,'C089','booking','dest');
        $this->denied('events_disabled',fn()=>$this->runHost($a,'propose',$link));
        self::assertSame('unsent',$this->runHost($b,'inspect',$link)['state']['avStatus']);
        self::assertSame('commands',$this->runHost($a,'enable',$link)['status']);
        $this->denied('not_permitted',fn()=>$this->runHost($b,'propose',$link));
        $_ENV['WORKSPACE_EVENTS']='0';
        $this->denied('events_disabled',fn()=>$this->runHost($a,'propose',$link));
        $_ENV['WORKSPACE_EVENTS']='1';
        foreach ([1,2] as $attempt) self::assertSame('review',$this->runHost($a,'propose',$link)['status']);
        $card=$this->runHost($b,'inspect',$link)['state']['references'][0];
        self::assertSame('R-09',$card['room_ref']);
        self::assertSame('Australia/Sydney',$card['start_at']['zone']);
        self::assertStringNotContainsString('Secret',json_encode($card,JSON_THROW_ON_ERROR));
        $this->denied('reason_required',fn()=>$this->runHost($b,'decline',['reason'=>'unsupported']+$link));
        $this->denied('stale_record',fn()=>$this->runHost($a,'acknowledge',$link));
        self::assertSame('reviewed',$this->runHost($b,'acknowledge',$link)['status']);
        $this->denied('stale_record',fn()=>$this->runHost($b,'decline',['reason'=>'declined']+$link));
        self::assertSame(0,$this->native->withDatabase($b,static fn($db)=>$db->query('SELECT COUNT(*) FROM events')->fetchColumn(),true));
        $this->roomProof?->verify(['id'=>$link['link']],fn()=>$this->runHost($b,'inspect',$link));
        $this->seed($a,"UPDATE bookings SET status='cancelled', version=version+1");
        $this->denied('mapping_missing',fn()=>$this->runHost($b,'inspect',$link));
    }

    public function testProofWithoutSignaturesOrPhotos(): void
    {
        [$a,$b]=$this->pair('C321');
        $this->seed($a,"INSERT INTO consignments (id,consignment_code,external_ref_id,sender_name,recipient_name,pickup_address,delivery_address,booked_on,status)
            VALUES (1,'C-01','0008','Secret','Secret','Secret','Secret','2026-03-01','delivered')");
        $this->seed($a,"INSERT INTO parcels (id,consignment_id,parcel_barcode,status) VALUES (1,1,'Secret','delivered')");
        $this->seed($a,"INSERT INTO attempts (id,attempt_code,consignment_id,outcome,attempted_at) VALUES (1,'A',1,'delivered','2026-03-01T03:00:00Z')");
        $this->seed($a,"INSERT INTO receipts (id,receipt_code,consignment_id,attempt_id,signed_by,issued_at,delivered_count,total_pieces,is_final_pod)
            VALUES (1,'R',1,1,'Secret','2026-03-01T03:00:00Z',1,1,1)");
        $this->seed($b,"INSERT INTO routes (id,route_code,origin_depot,destination_depot) VALUES ('route','R','West','East')");
        $this->seed($b,"INSERT INTO consignments (id,connote_number,route_id,destination_depot,customer_name,receiver_name,ready_date,status,created_at,updated_at)
            VALUES ('target','0008','route','East','Secret','Secret','2026-03-01','in_transit','X','X')");
        $link=$this->link($a,$b,'C321','1','target');
        $card=$this->lookup($a,$b,$link);
        self::assertSame(['consignment_ref','receipt_ref','delivered_at'],array_keys($card));
        self::assertSame('2026-03-01T03:00:00.000000Z',$card['delivered_at']['utc']);
        $this->seed($b,"UPDATE consignments SET connote_number='8'");
        $this->denied('exact_code_required',fn()=>$this->runHost($b,'inspect',$link));
        $this->seed($b,"UPDATE consignments SET connote_number='0008'");
        $this->seed($a,"UPDATE receipts SET is_final_pod=0");
        $this->denied('mapping_missing',fn()=>$this->runHost($b,'inspect',$link));
    }

    public function testCalibrationReturnsCurrentCodedResultOnly(): void
    {
        [$a,$b]=$this->pair('C362');
        $this->seed($a,"INSERT INTO gauges (id,gauge_code,label_name,category,asset_tag,last_check_date,created_at,updated_at)
            VALUES ('g','G','Secret','caliper','G-01','2026-01-01','X','X')");
        $this->seed($a,"INSERT INTO checks (id,check_code,gauge_id,checked_date,result,created_at,updated_at)
            VALUES ('check','C','g','2026-01-01','pass','X','X')");
        $this->seed($b,"INSERT INTO locations (id,location_code,name,site_name) VALUES ('loc','L','Secret','West')");
        $this->seed($b,"INSERT INTO assets (id,asset_code,qr_payload,name,location_id) VALUES ('target','G-01','Secret','Secret','loc')");
        $link=$this->link($a,$b,'C362','g','target');
        $card=$this->lookup($a,$b,$link);
        self::assertSame(['gauge_ref','status'],array_keys($card));
        self::assertSame('pass',$card['status']);
        $this->seed($a,"UPDATE gauges SET status='on_hold',version=version+1");
        $this->denied('mapping_changed',fn()=>$this->runHost($b,'inspect',$link));
    }

    private function lookup(string $a,string $b,array $link): array
    {
        self::assertTrue($this->runHost($a,'inspect',$link)['state']['destinationOnly']);
        $policy=$this->db->prepare('SELECT policy_json FROM workspace_links WHERE id=?');
        $policy->execute([$link['link']]);
        $map=json_decode($policy->fetchColumn(),true,32,JSON_THROW_ON_ERROR)['map'];
        foreach ($map as $side) self::assertEqualsCanonicalizing(['id','code','version','evidence'],array_keys($side));
        $this->denied('read_only',fn()=>$this->runHost($a,'enable',$link));
        $_ENV['WORKSPACE_WRITE']='0';
        $record=$this->runHost($b,'inspect',$link)['state']['references'][0];
        $_ENV['WORKSPACE_WRITE']='1';
        self::assertStringNotContainsString('Secret',json_encode($record,JSON_THROW_ON_ERROR));
        return $record;
    }

    public function testBookingRejectsClockGapsAndFolds(): void
    {
        foreach (['2090-10-01','2090-04-02'] as $day) {
            $booking=['booking_date'=>$day,'start_time'=>'02:05','end_time'=>'02:35','duration_minutes'=>30];
            $this->denied('invalid_instant',fn()=>RouteCards::booking($booking,'Australia/Sydney'));
        }
    }

    public function testRenewalReadsTheNextScheduledServiceOnly(): void
    {
        [$a,$b]=$this->pair('C028');
        $this->seed($a,"INSERT INTO sites (id,site_code,external_ref_id,site_name,customer_name,address)
            VALUES (1,'S','A0004','Secret','Secret','Secret')");
        $this->seed($a,"INSERT INTO visits (id,visit_code,site_id,scheduled_date,visit_type) VALUES (1,'V',1,'2090-01-01','routine')");
        $this->seed($b,"INSERT INTO accounts (id,account_code,company_name,contact_name,created_at,updated_at)
            VALUES ('account','K','Secret','Secret','T','T')");
        $this->seed($b,"INSERT INTO agreements (id,agreement_code,account_id,title,start_date,end_date,created_at,updated_at)
            VALUES ('target','A0004','account','Secret','2000-01-01','2090-12-31','T','T')");
        $link=$this->link($a,$b,'C028','1','target');
        $record=$this->lookup($a,$b,$link);
        self::assertSame('2090-01-01',$record['next_date']);
        self::assertSame('routine',$record['service_code']);
        $this->seed($a,"INSERT INTO visits (id,visit_code,site_id,scheduled_date,visit_type) VALUES (2,'V2',1,'2088-01-01','routine')");
        $this->denied('mapping_missing',fn()=>$this->runHost($b,'inspect',$link));
    }

    public function testOnlyAssignedHorseCommitment(): void
    {
        [$a,$b]=$this->pair('C184');
        $this->seed($a,"INSERT INTO horses (id,horse_code,name,created_at,updated_at) VALUES ('horse','H-01','Secret','T','T')");
        $this->seed($a,"INSERT INTO arenas (id,arena_code,name,created_at,updated_at) VALUES ('arena','A','Secret','T','T')");
        $this->seed($a,"INSERT INTO riders (id,rider_code,full_name,created_at,updated_at) VALUES ('rider','R','Secret','T','T')");
        $this->seed($a,"INSERT INTO lessons (id,lesson_code,lesson_date,start_time,end_time,start_min,end_min,arena_id,instructor_name,created_at,updated_at)
            VALUES ('lesson','L','2090-01-01','13:30','14:00',810,840,'arena','Secret','T','T')");
        $this->seed($a,"INSERT INTO allocations (id,allocation_number,lesson_id,rider_id,horse_id,created_at,updated_at)
            VALUES ('alloc','AL','lesson','rider','horse','T','T')");
        $this->seed($b,"INSERT INTO owners (id,owner_code,full_name,created_at,updated_at) VALUES ('o','O','Secret','T','T')");
        $this->seed($b,"INSERT INTO horses (id,horse_code,owner_id,name,created_at,updated_at) VALUES ('target','H-01','o','Secret','T','T')");
        $link=$this->link($a,$b,'C184','alloc','target');
        $record=$this->lookup($a,$b,$link);
        self::assertSame('2090-01-01T02:30:00.000000Z',$record['start_at']['utc']);
        self::assertNotSame('horse',$record['horse_ref']);
        $this->seed($a,"UPDATE allocations SET reallocation_required=1");
        $this->denied('mapping_missing',fn()=>$this->runHost($b,'inspect',$link));
    }

    private function chairRecords(string $barber,string $rental,bool $past): void
    {
        $this->seed($barber,"INSERT INTO barbers (id,barber_code,display_name) VALUES ('worker','W','Secret')");
        $this->seed($barber,"INSERT INTO chairs (id,chair_code,chair_name) VALUES ('chair','Ch-02','Secret')");
        $this->seed($rental,"INSERT INTO spaces (id,space_code,name,space_type,created_at,updated_at)
            VALUES ('space','Ch-02','Secret','styling_chair','T','T')");
        $this->seed($rental,"INSERT INTO renters (id,renter_code,full_name,created_at,updated_at)
            VALUES ('renter','R','Secret','T','T')");
        $this->seed($rental,"INSERT INTO agreements (id,agreement_code,space_id,renter_id,title,start_date,end_date,created_at,updated_at)
            VALUES ('agreement','AG','space','renter','Secret','2000-01-01','2091-01-01','T','T')");
        $this->seed($rental,"INSERT INTO blocks (id,block_code,agreement_id,space_id,renter_id,block_date,status,released_date,created_at,updated_at)
            VALUES ('block','B','agreement','space','renter',?,?,?,'T','T')",
            $past?['2020-01-01','completed','']:['2090-01-01','released','2026-04-01']);
    }

    public function testChairUseMustFitTheRental(): void
    {
        [$a,$b]=$this->pair('C202');
        $this->chairRecords($a,$b,true);
        $this->seed($a,"INSERT INTO sessions (id,session_code,service_date,chair_id,barber_id,service_name,started_time,ended_time,duration_minutes,status)
            VALUES ('session','S','2020-01-01','chair','worker','Secret','10:00','10:30',30,'completed')");
        $link=$this->link($a,$b,'C202','session','block');
        $record=$this->lookup($a,$b,$link);
        self::assertSame('2019-12-31T23:00:00.000000Z',$record['start_at']['utc']);
        $this->seed($b,"UPDATE blocks SET block_date='2020-01-03'");
        $this->denied('out_of_term',fn()=>$this->runHost($b,'inspect',$link));
    }

    public function testRebookingBlocksPreviousChairWindow(): void
    {
        [$a,$b]=$this->pair('C209');
        $this->chairRecords($b,$a,false);
        $link=$this->link($a,$b,'C209','block','chair');
        $record=$this->lookup($a,$b,$link);
        self::assertSame('released',$record['availability_code']);
        $this->seed($b,"INSERT INTO appointments (id,appointment_code,service_date,start_time,customer_name,service_name,barber_id,chair_id)
            VALUES ('new','A','2090-01-01','11:30','Secret','Secret','worker','chair')");
        $this->denied('chair_conflict',fn()=>$this->runHost($b,'inspect',$link));
    }

    public function testOnlyMatchingRoomClosuresOnConferenceDates(): void
    {
        [$a,$b]=$this->pair('C415');
        $this->seed($a,"INSERT INTO spaces (id,space_code,name,created_at,updated_at) VALUES ('space','H','Secret','T','T')");
        $this->seed($a,"INSERT INTO closures (id,closure_code,space_id,title,closure_date,start_time,end_time,start_min,end_min,reason,created_at,updated_at)
            VALUES ('closure','C','space','Secret','2090-01-01','11:00','12:00',660,720,'Secret','T','T')");
        $this->seed($b,"INSERT INTO rooms (id,room_code,name,created_at,updated_at) VALUES ('target','H','Secret','T','T')");
        $this->seed($b,"UPDATE settings SET conference_start_date='2090-01-01',conference_end_date='2090-01-02'");
        $link=$this->link($a,$b,'C415','closure','target');
        self::assertSame('2090-01-01T01:00:00.000000Z',$this->lookup($a,$b,$link)['end_at']['utc']);
        $this->seed($a,"UPDATE closures SET status='lifted'");
        $this->denied('mapping_missing',fn()=>$this->runHost($b,'inspect',$link));
    }

    private function itinerary(string $app,string $type): void
    {
        $this->seed($app,"INSERT INTO trips (id,trip_code,trip_title,destination_region,traveller_name,start_date,end_date,status,created_at,updated_at)
            VALUES ('trip','T','Secret','Secret','Secret','2090-03-01','2090-03-03','confirmed','T','T')");
        $this->seed($app,"INSERT INTO versions (id,version_code,trip_id,option_label,status,is_frozen,created_at,updated_at)
            VALUES ('version','V','trip','Secret','selected',1,'T','T')");
        $this->seed($app,"UPDATE trips SET selected_version_id='version'");
        $this->seed($app,"INSERT INTO days (id,trip_id,version_id,day_number,day_date,city_or_location,day_title,created_at,updated_at)
            VALUES ('day','trip','version',1,'2090-03-01','Secret','Secret','T','T')");
        $this->seed($app,"INSERT INTO suppliers (id,supplier_code,name,service_type,created_at,updated_at)
            VALUES ('supplier','S','Secret',?,'T','T')",[$type]);
        $this->seed($app,"INSERT INTO services (id,service_code,trip_id,version_id,day_id,supplier_id,service_type,title,start_time,supplier_ref,status,created_at,updated_at)
            VALUES ('target','Service','trip','version','day','supplier',?,'Secret','09:10','CODE-009','confirmed','T','T')",[$type]);
    }

    public function testConfirmedTourRequiresTheSelectedItinerary(): void
    {
        [$a,$b]=$this->pair('C098');
        $this->itinerary($b,'activity');
        $this->seed($a,"INSERT INTO tours (id,tour_code,tour_name) VALUES ('tour','T','Secret')");
        $this->seed($a,"INSERT INTO departures (id,departure_code,tour_id,departure_date,start_time,end_time,capacity,created_at,updated_at)
            VALUES ('departure','D','tour','2090-03-01','09:10','10:10',5,'T','T')");
        $this->seed($a,"INSERT INTO bookings (id,booking_ref,departure_id,lead_guest_name,party_size,created_at,updated_at)
            VALUES ('booking','CODE-009','departure','Secret',1,'T','T')");
        $link=$this->link($a,$b,'C098','booking','target');
        $record=$this->lookup($a,$b,$link);
        self::assertSame('confirmed',$record['status']);
        self::assertArrayNotHasKey('end_at',$record);
        $this->seed($b,"UPDATE trips SET status='cancelled'");
        $this->denied('mapping_missing',fn()=>$this->runHost($b,'inspect',$link));
    }

    public function testHeldSailingBecomesUnavailable(): void
    {
        [$a,$b]=$this->pair('C101');
        $this->itinerary($b,'cruise');
        $this->seed($a,"INSERT INTO vessels (id,vessel_code,vessel_name,max_passengers,created_at,updated_at)
            VALUES ('vessel','V','Secret',20,'T','T')");
        $this->seed($a,"INSERT INTO sailings (id,sailing_code,vessel_id,trip_title,sailing_date,departure_time,return_time,
            seat_capacity,seat_price_cents,private_charter_price_cents,created_at,updated_at)
            VALUES ('sail','CODE-009','vessel','Secret','2090-03-01','09:10','13:30',10,100,1000,'T','T')");
        $link=$this->link($a,$b,'C101','sail','target');
        $record=$this->lookup($a,$b,$link);
        self::assertSame('2090-03-01T02:30:00.000000Z',$record['arrival_at']['utc']);
        $this->seed($a,"UPDATE sailings SET weather_status='weather_hold'");
        $this->denied('mapping_missing',fn()=>$this->runHost($b,'inspect',$link));
    }

    public function testFittedSerialNeverLeaksOrMatchesByName(): void
    {
        [$a,$b]=$this->pair('C078');
        $this->seed($a,"INSERT INTO caravans (id,vin_chassis,make,model,owner_name,created_at,updated_at)
            VALUES ('van','VIN','Secret','Secret','Secret','T','T')");
        $this->seed($a,"INSERT INTO requests (id,job_code,caravan_id,service_package,stage,scheduled_date,handover_issued_at,created_at,updated_at)
            VALUES ('job','J','van','Secret','completed','2026-01-01','2026-01-02T14:00:00Z','T','T')");
        $this->seed($a,"INSERT INTO accessory_catalogue (id,sku,name,created_at,updated_at) VALUES ('sku','A-1','Secret','T','T')");
        $this->seed($a,"INSERT INTO installations (id,request_id,caravan_id,catalogue_id,original_sku,original_name,status,fitted_serial_number,
            fitted_at,warranty_months,warranty_expires_on,created_at,updated_at)
            VALUES ('part','job','van','sku','A-1','Secret','installed','Secret-07','2026-01-02T11:00:00Z',120,'2036-01-02','T','T')");
        $this->seed($b,"INSERT INTO orders (id,order_code,customer_name,order_date,created_at,updated_at)
            VALUES ('order','O','Secret','2026-01-03','T','T')");
        $this->seed($b,"INSERT INTO items (id,line_code,order_id,sku,product_name,serial_number,warranty_expiry_date,created_at,updated_at)
            VALUES ('line','L','order','A-1','Secret','Secret-07','2036-01-02','T','T')");
        $link=$this->link($a,$b,'C078','part','line');
        $record=$this->lookup($a,$b,$link);
        self::assertSame('2026-01-02',$record['installed_date']);
        self::assertArrayNotHasKey('warranty_ref',$record);
        $this->seed($b,"UPDATE items SET serial_number='Secret-7'");
        $this->denied('exact_code_required',fn()=>$this->runHost($b,'inspect',$link));
    }
}
