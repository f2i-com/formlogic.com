<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\Suites\SuiteCatalogue;
use FormLogic\Services\Workspace\{MiningContract, VacancyInbox};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SuiteVacancyTest extends TestCase
{
    use SuiteLookupFixture { setUp as private init; }
    private const DAY='2090-01-03';

    protected function setUp(): void
    {
        $this->init();
        foreach (['WORKSPACE_WRITE','WORKSPACE_EVENTS','SUITES_REVIEW_INBOX','SUITES_PRIVATE_LOOKUPS'] as $flag) $_ENV[$flag]='1';
    }

    public static function cases(): iterable
    {
        foreach (VacancyInbox::PLANS as $id=>[$source]) yield $id=>[$id,$source];
    }

    /** Static fixture columns only, isolated native databases. */
    private function row(string $s,string $table,array $data,bool $timestamps=true): void
    {
        if ($timestamps) $data+=['created_at'=>'2026-01-01T00:00:00Z','updated_at'=>'2026-01-01T00:00:00Z'];
        $columns=implode(',',array_keys($data));
        $params=implode(',',array_fill(0,count($data),'?'));
        $this->seed($s,"INSERT INTO $table ($columns) VALUES ($params)",array_values($data));
    }

    private function releaseFixture(string $id,string $s): void
    {
        if (in_array($id,['C225','C407'],true)) {
            $this->row($s,'levels',['id'=>'level','level_code'=>'LV-1','name'=>'First','max_lane_capacity'=>4]);
            $this->row($s,'learners',['id'=>'learner','learner_code'=>'L-1','full_name'=>'Private','current_level_id'=>'level']);
            $this->row($s,'classes',['id'=>'released','class_code'=>'C-1','level_id'=>'level','title'=>'Class',
                'day_of_week'=>'tue','start_time'=>'09:00','duration_min'=>60,'max_capacity'=>2,'term_start_date'=>'2090-01-01','term_end_date'=>'2090-02-01']);
        }
        if ($id==='C183') {
            $this->row($s,'clients',['id'=>'client','client_code'=>'C-1','full_name'=>'Private']);
            $this->row($s,'pets',['id'=>'pet','pet_code'=>'PET-1','client_id'=>'client','name'=>'Private']);
            foreach (['bath','table'] as $station) {
                $this->row($s,'stations',['id'=>$station,'station_code'=>$station,'station_type'=>$station,'name'=>'Station']);
            }
            $base=['client_id'=>'client','pet_id'=>'pet','booking_date'=>self::DAY,'bath_station_id'=>'bath',
                'bath_start_time'=>'09:00','bath_end_time'=>'09:30','bath_start_min'=>540,'bath_end_min'=>570,
                'groom_station_id'=>'table','groom_start_time'=>'09:30','groom_end_time'=>'10:00','groom_start_min'=>570,'groom_end_min'=>600];
            $this->row($s,'appointments',['id'=>'released','appointment_code'=>'A-1','status'=>'cancelled']+$base);
        }
        if ($id==='C192') {
            $this->api($s,'/api/slots',['slot_code'=>'SLT-TUE-01','service_type'=>'Physiotherapy','clinician_name'=>'Private',
                'modality'=>'in_clinic','slot_date'=>self::DAY,'start_time'=>'09:00','duration_minutes'=>30,
                'contact_window'=>'Morning (08:30-12:00)','clinic_room'=>'Private','session_fee_cents'=>16500,
                'internal_notes'=>'Private']);
        }
        if ($id==='C205') {
            $this->row($s,'artists',['id'=>'artist','artist_code'=>'A-1','display_name'=>'Private']);
            $this->row($s,'requests',['id'=>'req','request_code'=>'R-1','artist_id'=>'artist','client_name'=>'Private',
                'title'=>'Private','enquiry_date'=>'2089-01-01']);
            $this->row($s,'sessions',['id'=>'released','session_code'=>'S-1','request_id'=>'req','artist_id'=>'artist',
                'session_date'=>self::DAY,'start_min'=>540,'end_min'=>600,'duration_min'=>60,'status'=>'cancelled']);
        }
        if ($id==='C206') {
            $this->row($s,'clients',['id'=>'client','client_code'=>'C-1','display_name'=>'Private']);
            $this->row($s,'profiles',['id'=>'profile','profile_code'=>'P-1','client_id'=>'client','measured_date'=>'2089-01-02']);
            $this->row($s,'samples',['id'=>'sample','sample_code'=>'S-1','client_id'=>'client','colour_code'=>'BRN']);
            $this->row($s,'orders',['id'=>'order','order_number'=>'O-1','client_id'=>'client','profile_id'=>'profile','sample_id'=>'sample',
                'ordered_date'=>'2089-01-03','supplier_due_date'=>'2089-01-31','fitting_target_date'=>self::DAY]);
            $this->row($s,'revisions',['id'=>'rev','revision_code'=>'R-1','order_id'=>'order','client_id'=>'client']);
            $this->row($s,'fittings',['id'=>'released','fitting_number'=>'F-1','order_id'=>'order','client_id'=>'client',
                'revision_id'=>'rev','fitting_date'=>self::DAY,'fitting_time'=>'09:00','status'=>'voided','voided_at'=>'2089-02-01']);
        }
        if ($id==='C225') {
            $this->row($s,'bookings',['id'=>'b','booking_code'=>'B-1','class_id'=>'released','level_id'=>'level',
                'learner_id'=>'learner','lesson_date'=>self::DAY,'status'=>'cancelled']);
        }
        if ($id==='C307') {
            $this->row($s,'performers',['id'=>'person','full_name'=>'Private']);
            $this->row($s,'garments',['id'=>'piece','garment_code'=>'G-1','name'=>'Hat','size_label'=>'S']);
            $this->row($s,'fittings',['id'=>'released','fitting_ref'=>'F-1','performer_id'=>'person','garment_id'=>'piece',
                'fitting_date'=>self::DAY,'start_time'=>'09:00','end_time'=>'10:00','status'=>'cancelled']);
        }
        if ($id==='C350') {
            $this->row($s,'customers',['id'=>'customer','customer_code'=>'C-1','full_name'=>'Private']);
            $this->row($s,'tickets',['id'=>'ticket','ticket_ref'=>'T-1','customer_id'=>'customer',
                'intake_date'=>'2089-12-21','promised_date'=>'2090-01-09']);
            $this->row($s,'fittings',['id'=>'released','fitting_code'=>'F-1','ticket_id'=>'ticket','customer_id'=>'customer',
                'fitting_date'=>self::DAY,'fitting_time'=>'09:00','status'=>'cancelled']);
        }
        if ($id==='C384') {
            $this->row($s,'class_levels',['id'=>'level','level_code'=>'L-1','name'=>'Stage']);
            $this->row($s,'cohorts',['id'=>'group','cohort_code'=>'G-1','title'=>'Course','class_level_id'=>'level','day_of_week'=>'Tuesday',
                'start_time'=>'09:00','start_date'=>'2090-01-01','end_date'=>'2090-02-01','max_dogs'=>4,'status'=>'active']);
            $this->row($s,'sessions',['id'=>'released','session_code'=>'S-1','cohort_id'=>'group','session_date'=>self::DAY,'title'=>'Class']);
            $this->row($s,'households',['id'=>'home','household_code'=>'H-1','household_name'=>'Private']);
            $this->row($s,'dogs',['id'=>'dog','dog_code'=>'D-1','household_id'=>'home','name'=>'Private']);
            $this->row($s,'enrolments',['id'=>'entry','enrolment_code'=>'E-1','cohort_id'=>'group','dog_id'=>'dog',
                'household_id'=>'home','enrol_date'=>'2089-01-01','status'=>'withdrawn']);
        }
        if ($id==='C391') {
            $this->row($s,'rooms',['id'=>'room','room_code'=>'R-1','name'=>'Room']);
            $this->row($s,'practitioners',['id'=>'person','practitioner_code'=>'P-1','full_name'=>'Private','specialty'=>'Private']);
            $base=['room_id'=>'room','practitioner_id'=>'person','start_min'=>540,'end_min'=>600];
            $this->row($s,'series',['id'=>'released','series_code'=>'S-1','title'=>'Private','day_of_week'=>2,
                'start_date'=>'2090-01-01','end_date'=>'2090-02-01']+$base);
            $this->row($s,'bookings',['id'=>'booking','booking_code'=>'B-1','series_id'=>'released','booking_date'=>self::DAY,
                'session_title'=>'Private','released_at'=>'2089-12-01','status'=>'released']+$base);
        }
        if ($id==='C392') {
            $this->row($s,'barbers',['id'=>'person','barber_code'=>'B-1','display_name'=>'Private']);
            $this->row($s,'chairs',['id'=>'chair','chair_code'=>'C-1','chair_name'=>'Chair','barber_id'=>'person']);
            $this->row($s,'appointments',['id'=>'released','appointment_code'=>'A-1','service_date'=>self::DAY,
                'start_time'=>'09:00','customer_name'=>'Private','service_name'=>'Cut','barber_id'=>'person','chair_id'=>'chair',
                'duration_minutes'=>60,'status'=>'cancelled']);
        }
        if ($id==='C399') {
            $this->row($s,'locations',['id'=>'pickup','location_code'=>'P-1','name'=>'Private']);
            $this->row($s,'learners',['id'=>'person','learner_code'=>'L-1','full_name'=>'Private']);
            $this->row($s,'vehicles',['id'=>'vehicle','vehicle_code'=>'V-1','name'=>'Car']);
            $base=['learner_id'=>'person','vehicle_id'=>'vehicle','pickup_location_id'=>'pickup',
                'lesson_date'=>self::DAY,'planned_minutes'=>60,'travel_buffer_minutes'=>15];
            $this->row($s,'lessons',['id'=>'released','lesson_code'=>'LESSON-1','start_time'=>'09:00','end_time'=>'10:00',
                'start_min'=>540,'end_min'=>600,'status'=>'cancelled']+$base);
        }
        if ($id==='C407') {
            $this->seed($s,"UPDATE classes SET id='prior' WHERE id='released'");
            $this->row($s,'levels',['id'=>'next','level_code'=>'LV-2','name'=>'Next','stage_order'=>2,'max_lane_capacity'=>4]);
            $this->row($s,'classes',['id'=>'after','class_code'=>'C-2','level_id'=>'next','title'=>'Class 2',
                'day_of_week'=>'tue','start_time'=>'11:00','duration_min'=>60,'max_capacity'=>2,'term_start_date'=>'2090-01-01','term_end_date'=>'2090-02-01']);
            $this->row($s,'transfers',['id'=>'released','transfer_code'=>'T-1','learner_id'=>'learner','from_level_id'=>'level',
                'to_level_id'=>'next','from_class_id'=>'prior','to_class_id'=>'after','effective_date'=>self::DAY,'moved_bookings_count'=>1]);
            $this->row($s,'bookings',['id'=>'b','booking_code'=>'B-1','class_id'=>'after','level_id'=>'next','learner_id'=>'learner',
                'lesson_date'=>self::DAY,'transferred_from_class_id'=>'prior','transfer_id'=>'released']);
        }
        if ($id==='C412') {
            $this->row($s,'households',['id'=>'home','ref_code'=>'PRIVATE-1']);
            $this->row($s,'appointments',['id'=>'released','appointment_code'=>'A-1','household_id'=>'home','pickup_date'=>self::DAY,
                'status'=>'cancelled','cancelled_at'=>'2089-12-01']);
        }
    }

    #[DataProvider('cases')]
    public function testPrivateReview(string $id,string $source): void
    {
        $apps=$this->start([SuiteCatalogue::route($id)['requested_by'][0]],[$source,'FL-245']);
        $a=$apps[$source];
        $b=$apps['FL-245'];
        $site=VacancyInbox::packs()[$source];
        $this->seed($a,"UPDATE {$site['settings']} SET setup_completed=1,{$site['site']}=?",[self::SITE]);
        $this->seed($b,"UPDATE settings SET setup_completed=1,business_name=?",[self::SITE]);
        $this->releaseFixture($id,$a);
        $minutes=match($id) {'C412'=>120,'C192'=>30,default=>60};
        $capacity=in_array($id,['C225','C407'],true)?2:1;
        $svc=$this->api($b,'/api/services',['service_code'=>'SVC-001','name'=>'Local service','category'=>'physio',
            'duration_minutes'=>$minutes,'default_practitioner'=>'Private','price_cents'=>14500,
            'internal_cost_cents'=>6200,'internal_notes'=>'Private'])['service']['id'];
        $suite=$this->installation['installationId'];
        $r=array_column($this->installation['connections'],null,'id')[$id];
        self::assertTrue($r['ready'],json_encode($r));
        $call=fn($app,$op,$input)=>$this->host->run($app,$this->user,['operation'=>$op]+$input);
        $recipe=MiningContract::recipe($id);
        $body=['recipe'=>$id,'business'=>$this->installation['businessId'],'destination'=>$b,'zone'=>'Australia/Sydney',
            'confirmedSite'=>true,'reviewOnly'=>true,'confirmedPrivate'=>true,'confirmedVacancy'=>true,'confirmedWindow'=>true,
            'calendarDate'=>self::DAY,'calendarStart'=>'09:00','durationMinutes'=>$minutes,'capacityCount'=>$capacity,
            'evidenceRef'=>'LOCAL-RELEASE-447','expiresAt'=>time()+295,
            'selection'=>array_intersect_key($recipe,['fields'=>1,'targetFields'=>1])];
        foreach (['reference'=>$a,'target'=>$b] as $key=>$app) {
            $rows=$call($a,'choices',['instance'=>$app]+$body)['rows'];
            self::assertCount(1,$rows,$id.' '.$key);
            self::assertStringNotContainsString('Private',json_encode($rows));
            $body[$key]=$rows[0]['id'];
        }
        self::assertSame($svc,$body['target']);
        $this->denied('suite_review_required',fn()=>$call($a,'preview',$body));
        $review=fn(array $input)=>$this->routes->review($suite,$this->user,
            ['decisions'=>[$input+['routeId'=>$id,'revision'=>1,'operation'=>'preview']+$body]])['results'][0];
        foreach (['confirmedPrivate','confirmedVacancy','confirmedWindow'] as $check) {
            self::assertSame('consent_required',$review([$check=>false])['code']);
        }
        self::assertSame('owner_review_required',$review(['delegate'=>'other'])['code']);
        self::assertSame('expiry_and_zone_required',$review(['expiresAt'=>time()+600])['code']);
        self::assertSame('evidence_required',$review(['evidenceRef'=>''])['code']);
        self::assertSame('stale_release',$review(['calendarStart'=>'10:00'])['code']);
        self::assertSame('stale_release',$review(['durationMinutes'=>50])['code']);
        if ($capacity===2) self::assertSame('stale_release',$review(['capacityCount'=>1])['code']);
        else self::assertSame('capacity_unavailable',$review(['capacityCount'=>2])['code']);
        if ($id==='C391') self::assertSame('invalid_window',$review(['zone'=>'UTC'])['code']);
        $preview=$review([]);
        self::assertTrue($preview['success'],"$id ".json_encode($preview));
        $facts=$preview['preview']['reviewFields'];
        $local=$id==='C192'?'resource_ref':'service_code';
        self::assertSame(array_values(array_diff($recipe['fields'],[$local])),array_keys($facts));
        self::assertStringNotContainsString('Private',json_encode($facts));
        foreach ($facts as $key=>$value) if (str_ends_with($key,'_ref')) self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D',$value);
        self::assertSame('Australia/Sydney',$facts['start_at']['zone']);
        if ($capacity===2) self::assertSame($capacity,$facts['capacity_count']);
        else self::assertSame($minutes,$facts['duration_min']);
        $activate=['operation'=>'activate','enrol'=>true,'confirm'=>$preview['preview']['digest']];
        self::assertSame('stale_preview',$review(['evidenceRef'=>'NEW']+$activate)['code']);
        $grant=$review($activate);
        self::assertTrue($grant['success'],json_encode($grant));
        $q=['link'=>$grant['linkId'],'revision'=>$grant['linkRevision']];
        $send=$q+['confirm'=>$activate['confirm']];
        $call($a,'enable',$send);
        for ($i=0;$i<2;$i++) self::assertSame('review',$call($a,'propose',$send)['status']);
        $inspect=fn()=>$call($b,'inspect',$q);
        $result=$inspect();
        self::assertStringNotContainsString($body['evidenceRef'],json_encode($result));
        self::assertStringNotContainsString('Private',json_encode($result));
        self::assertSame([$facts],$result['state']['references']);
        $accept=$q+['confirm'=>$result['state']['decisionToken']];
        $change=$this->db->prepare('UPDATE workspace_grants SET revision=? WHERE link_id=? AND operation=?');
        foreach (['private','vacancy'] as $scope) {
            $change->execute([$q['revision']+1,$q['link'],$scope]);
            $this->denied('not_permitted',fn()=>$call($b,'acknowledge',$accept));
            $change->execute([$q['revision'],$q['link'],$scope]);
        }
        for ($i=0;$i<2;$i++) self::assertSame('reviewed',$call($b,'acknowledge',$accept)['status']);
        self::assertSame('reviewed',$call($a,'inspect',$q)['state']['requestStatus']);
        self::assertSame([0,0],$this->native->withDatabase($b,static fn($db)=>$db->query(
            'SELECT (SELECT count(*) FROM openings),(SELECT count(*) FROM offers)')->fetch(\PDO::FETCH_NUM),true));
        $_ENV['SUITES_PRIVATE_LOOKUPS']='0';
        $this->denied('unknown_contract',$inspect);
        $_ENV['SUITES_PRIVATE_LOOKUPS']='1';
        $this->api($b,'/api/openings',['opening_code'=>'OPN-001','service_id'=>$svc,'practitioner_name'=>'Private',
            'slot_date'=>self::DAY,'start_time'=>'09:00','end_time'=>sprintf('%02d:%02d',9+intdiv($minutes,60),$minutes%60),
            'location_room'=>'Private','cancellation_reason'=>'Private','offer_expiry_mins'=>45]);
        $this->denied('capacity_unavailable',$inspect);
        fwrite(STDERR,"Inbox proof ".$id.PHP_EOL);
    }
}
