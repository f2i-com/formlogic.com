<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\AppUserService;
use FormLogic\Services\Workspace\{SlotInbox,RequestCatalogue,WorkspaceService};
use FormLogic\Tests\Suites\SuiteConsentFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';

final class SuiteSlotTest extends TestCase
{
    use SpecialistFixture, SyntheticGuestRows;

    public static function cases(): iterable
    {
        foreach (SlotInbox::PLANS as $id=>$_) {
            foreach (['acknowledge','decline'] as $op) yield "$id-$op"=>[$id,$op];
        }
    }

    private const DAY='2090-04-18';

    private function records(string $a,string $b,string $id): void
    {
        $day=self::DAY;
        $this->populate($a,match($id) {
            'C010'=>['depots'=>['code'=>'BASE','active'=>1],'trailers'=>['current_depot_id'=>'1','status'=>'available']],
            'C011'=>['moves'=>['move_code'=>'M1','move_date'=>$day,'status'=>'booked','customer_name'=>'PRIVATE']],
            'C079'=>['berths'=>['berth_code'=>'B1'],'vessels'=>['rego_number'=>'PRIVATE','owner_name'=>'PRIVATE'],
                'reservations'=>['booking_code'=>'B1','arrival_date'=>$day,'departure_date'=>'2090-04-19','status'=>'confirmed']],
            'C080'=>['vessels'=>['registration_no'=>'PRIVATE'],'spaces'=>['space_code'=>'S1'],
                'occupancies'=>['booking_code'=>'B1','planned_relaunch_date'=>$day,'status'=>'ashore'],
                'work_windows'=>['work_date'=>'2090-04-17','status'=>'approved','occupancy_id'=>'1','vessel_id'=>'1']],
            'C189'=>['cohorts'=>['cohort_code'=>'C1','day_of_week'=>'Monday','start_date'=>'2090-04-01','end_date'=>'2090-05-01','status'=>'active'],
                'sessions'=>['session_code'=>'T1','session_date'=>$day,'cohort_id'=>'1']],
            'C383'=>['vans'=>['van_code'=>'V1','registration'=>'PRIVATE'],'households'=>['contact_name'=>'PRIVATE'],
                'stops'=>['stop_code'=>'ST1','route_date'=>$day,'van_id'=>'1','arrival_start_min'=>570,'travel_minutes'=>15],
                'bookings'=>['route_date'=>$day,'stop_id'=>'1','duration_minutes'=>40,'van_id'=>'1']],
            'C406'=>['competitions'=>['competition_code'=>'G1','comp_date'=>$day,'status'=>'open']],
        });
        if ($id==='C010') {
            $this->seed($a,"INSERT INTO depots(id,code,name,active,created_at,updated_at) VALUES('2','SECOND','Second',1,'t','t')");
            $this->seed($a,"INSERT INTO transfers(id,transfer_code,trailer_id,from_depot_id,to_depot_id,scheduled_date,status,created_at,updated_at)
                VALUES('1','TR1','1','1','2',?,'requested','t','t')",[$day]);
        }
        $this->populate($b,match($id) {
            'C010','C383'=>['vehicles'=>['vehicle_code'=>'CAR','registration_plate'=>'PRIVATE','physical_status'=>'available',
                'status'=>'active','depot_location'=>'Site A','is_internal'=>0]],
            'C011'=>['depots'=>['code'=>'BASE','active'=>1],'trailers'=>['current_depot_id'=>'1','status'=>'available','trailer_type'=>'box']],
            'C079'=>['vessels'=>['vessel_code'=>'V1','registration_no'=>'PRIVATE']],
            'C080'=>['vessels'=>['rego_number'=>'PRIVATE','owner_name'=>'PRIVATE']],
            'C189','C406'=>['spaces'=>['space_code'=>'S1','name'=>'PRIVATE','capacity_people'=>30]],
        });
    }

    #[DataProvider('cases')]
    public function testReview(string $id,string $op): void
    {
        if (!SuiteConsentFixture::requested()) self::markTestSkipped('Run the isolated suite inbox check.');
        $old=$_ENV;
        try {
            foreach (['SUITES_REVIEW_INBOX','SUITES_DELIVERY','WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS'] as $flag) $_ENV[$flag]='1';
            $_ENV['WORKSPACE_CONNECTION_EPOCH']=bin2hex(random_bytes(20));
            [$a,$b]=$this->pair($id);
            foreach ([$a=>SlotInbox::PLANS[$id][0],$b=>SlotInbox::PLANS[$id][1]] as $app=>$family) {
                $p=RequestCatalogue::pack($family);
                $this->seed($app,"UPDATE {$p['settings']} SET setup_completed=1,{$p['site']}='Site A'");
            }
            $this->records($a,$b,$id);
            $host=new WorkspaceService($this->mysql,$this->native,new AppUserService($this->mysql));
            $call=fn($app,$op,$in=[])=>$host->run($app,$this->user,['operation'=>$op]+$in);
            $recipe=$call($a,'overview')['recipes'][$id];
            $base=['recipe'=>$id,'business'=>$call($a,'business',['label'=>'Slot tests'])['id'],'destination'=>$b,
                'confirmedSite'=>true,'zone'=>'Australia/Sydney','confirmedSlot'=>true,'evidenceRef'=>'OK-01',
                'calendarDate'=>self::DAY,'calendarStart'=>'09:00','calendarEnd'=>'12:00','expiresAt'=>time()+300,
                'selection'=>array_intersect_key($recipe,array_flip(['fields','targetFields']))];
            foreach (['reference'=>$a,'target'=>$b] as $key=>$app) {
                $rows=$call($a,'choices',['instance'=>$app]+$base)['rows'];
                self::assertCount(1,$rows,$id.' '.$key);
                self::assertStringNotContainsString('PRIVATE',json_encode($rows));
                $base[$key]=$rows[0]['id'];
            }
            $this->denied('suite_review_required',fn()=>$call($a,'preview',$base));
            $proof=new SuiteConsentFixture($this->mysql,$this->native,$this->pack,$this->user,$this->tmp,$a,$base);
            $link=$proof->activate(static function(array $facts) use ($recipe,$id) {
                self::assertSame($recipe['fields'],array_keys($facts));
                self::assertStringNotContainsString('PRIVATE',json_encode($facts));
                foreach ($facts as $key=>$value) if (str_ends_with($key,'_ref')) self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D',$value);
                if (isset($facts['end_at'])) self::assertNotSame($facts['start_at'],$facts['end_at']);
                if ($id==='C011') self::assertSame('box',$facts['trailer_type']);
            });
            $q=['link'=>$link['id'],'revision'=>$link['revision']];
            $send=$q+['confirm'=>$link['digest']];
            $call($a,'enable',$send);
            for ($i=0;$i<2;$i++) self::assertSame('review',$call($a,'propose',$send)['status']);
            $review=$call($b,'inspect',$q)['state'];
            self::assertCount(1,$review['references']);
            $decision=$q+['confirm'=>$review['decisionToken']];
            $status='reviewed';
            if ($op==='decline') {
                $decision['reason']='declined';
                $status='rejected';
            }
            $this->denied('stale_preview',fn()=>$call($b,$op,['confirm'=>'stale']+$decision));
            for ($i=0;$i<2;$i++) self::assertSame($status,$call($b,$op,$decision)['status']);
            self::assertSame($status,$call($a,'inspect',$q)['state']['requestStatus']);
            $proof->verify($link,fn()=>$call($a,'inspect',$q));
            if (in_array($id,['C189','C406'],true)) {
                $this->seed($b,"INSERT INTO closures(id,closure_code,space_id,title,closure_date,start_time,end_time,start_min,end_min,created_at,updated_at)
                    VALUES('1','LOCK','1','Closed',?,'10:00','11:00',600,660,'t','t')",[self::DAY]);
                $this->denied('slot_conflict',fn()=>$call($b,'inspect',$q));
            } else {
                $table=match($id) {'C010','C383'=>'vehicles','C079','C080'=>'vessels','C011'=>'trailers'};
                $this->seed($b,"UPDATE $table SET version=version+1");
                $this->denied('mapping_changed',fn()=>$call($b,'inspect',$q));
            }
        } finally { $_ENV=$old; }
    }
}
