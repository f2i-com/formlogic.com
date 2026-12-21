<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\Suites\SuiteCatalogue;
use FormLogic\Services\Workspace\PrivateLookup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SuitePrivateLookupTest extends TestCase
{
    use SuiteLookupFixture;

    private function row(string $app,string $table,string|array $id,array $input=[]): void
    {
        $stamp='2026-01-01T00:00:00Z';
        $fields=(is_array($id)?$id:['id'=>$id]+$input)+['created_at'=>$stamp,'updated_at'=>$stamp];
        $this->seed($app,"INSERT INTO $table(".implode(',',array_keys($fields)).') VALUES('.
            implode(',',array_fill(0,count($fields),'?')).')',array_values($fields));
    }

    public static function cases(): iterable
    {
        yield 'C091'=>['C091',['listing_ref','open_at'],'inspections'];
        yield 'C370'=>['C370',['site_ref','shift_ref','start_at','end_at'],'shifts'];
        yield 'C386'=>['C386',['device_ref'],'devices'];
        yield 'C401'=>['C401',['skill_ref','role_ref'],'requirements'];
        yield 'C186'=>['C186',['route_ref','window_at','duration_min'],'bookings'];
        yield 'C208'=>['C208',['start_at','duration_min'],'bookings'];
    }

    #[DataProvider('cases')]
    public function testScopedRead(string $id,array $expected,string $table): void
    {
        $_ENV['SUITES_PRIVATE_LOOKUPS']='1';
        $key=SuiteCatalogue::route($id);
        $apps=$this->start([$key['requested_by'][0]],[$key['source'],$key['destination']]);
        foreach ($apps as $family=>$app) {
            $field=PrivateLookup::PACKS[$family]['site']??'default_site_name';
            $this->seed($app,"UPDATE settings SET setup_completed=1,$field=?",[self::SITE]);
        }
        $s=$apps[$key['source']];
        $d=$apps[$key['destination']];
        $name='Confidential';
        $day='2090-01-03';
        if ($id==='C091') {
            $this->row($s,'listings','src',['listing_code'=>'L01','property_address'=>$name,'suburb'=>$name,
                'vendor_name'=>$name,'checkin_code'=>'123456']);
            $this->row($s,'inspections','related',['inspection_code'=>'I01','listing_id'=>'src','inspection_date'=>$day,
                'start_time'=>'09:00','end_time'=>'10:00']);
            $this->row($d,'properties','dst',['property_code'=>'P01','address_line'=>$name,'install_date'=>'2090-01-01',
                'pickup_date'=>'2090-01-31','external_campaign_ref'=>'L01']);
        } elseif ($id==='C370') {
            $this->row($s,'shifts','src',['shift_code'=>'S01','shift_date'=>$day,'shift_type'=>'night',
                'start_time'=>'22:00','end_time'=>'06:00','crew_name'=>$name,'supervisor_name'=>$name]);
            $this->row($d,'swings','dst',['swing_code'=>'SW01','swing_name'=>$name,'start_date'=>$day,'end_date'=>'2090-01-30']);
        } elseif ($id==='C386') {
            $this->row($s,'devices','src',['asset_tag'=>'A01','serial_number'=>'000123','device_type'=>'pump',
                'model_name'=>$name,'acquired_date'=>$day,'status'=>'available','condition_grade'=>'good']);
            $this->row($d,'locations','l',['location_code'=>'L01','site_name'=>self::SITE,'name'=>$name]);
            $this->row($d,'assets','dst',['asset_code'=>'A01','qr_payload'=>'A01','name'=>$name,'location_id'=>'l',
                'serial_number'=>'000123','unit'=>'unit','quantity'=>1]);
        } elseif ($id==='C401') {
            $this->row($s,'roles','role',['role_code'=>'R01','role_name'=>$name]);
            $this->row($s,'skills','skill',['skill_code'=>'K01','skill_name'=>$name]);
            $this->row($s,'requirements','src',['skill_id'=>'skill','role_id'=>'role']);
            $this->row($d,'courses','dst',['course_code'=>'K01','title'=>$name,'start_date'=>$day,'end_date'=>$day]);
        } elseif ($id==='C186') {
            $this->row($s,'vans',['id'=>'van','van_code'=>'V-1','name'=>'Van']);
            $this->row($s,'households',['id'=>'home','household_code'=>'H-1','contact_name'=>'Confidential','street_address'=>'Confidential',
                'suburb'=>'Confidential','registered_date'=>'2089-01-01']);
            $this->row($s,'pets',['id'=>'pet','pet_code'=>'P-1','household_id'=>'home','name'=>'Confidential','breed'=>'Confidential']);
            $base=['van_id'=>'van','household_id'=>'home','route_date'=>$day];
            $this->row($s,'stops',['id'=>'stop','stop_code'=>'S-1','arrival_start_min'=>480]+$base);
            $this->row($s,'bookings',['id'=>'cancel','booking_code'=>'B-1','stop_id'=>'stop','pet_id'=>'pet',
                'status'=>'cancelled','duration_minutes'=>0]+$base);
            foreach (['released'=>15,'second'=>25] as $key=>$minutes) {
                $this->row($s,'pets',['id'=>$key,'pet_code'=>'P-'.$key,'household_id'=>'home','name'=>'Confidential','breed'=>'Confidential']);
                $this->row($s,'bookings',['id'=>$key,'booking_code'=>'B-'.$key,'stop_id'=>'stop','pet_id'=>$key,
                    'duration_minutes'=>$minutes,'water_litres'=>30]+$base);
            }
        } else {
            $this->row($s,'vouchers',['id'=>'voucher','voucher_code'=>'V-1','title'=>'Gift','purchaser_name'=>'Confidential',
                'recipient_name'=>'Confidential','issued_date'=>'2089-09-01','expiry_date'=>'2090-04-30']);
            $this->row($s,'bookings',['id'=>'released','appointment_ref'=>'A-1','voucher_id'=>'voucher','service_name'=>'Confidential',
                'client_name'=>'Confidential','booking_date'=>$day,'start_time'=>'09:00','duration_minutes'=>60,'status'=>'cancelled']);
        }
        $decision=['zone'=>'Australia/Sydney','evidenceRef'=>'APPROVAL-02','confirmedPrivate'=>true];
        $negative=[[['confirmedPrivate'=>false],'private_confirmation_required'],[['evidenceRef'=>''],'evidence_required']];
        if ($table==='bookings') {
            $this->row($d,'services','svc',['service_code'=>'SVC','name'=>'Local','duration_minutes'=>60]);
            $decision+=['confirmedWindow'=>true,'expiresAt'=>time()+260];
            $negative[]=[['expiresAt'=>time()+1500],'window_confirmation_required'];
            if ($id==='C186') $decision+=['travelMinutes'=>20,'requiredLitres'=>50,'availableUntil'=>'10:20'];
        }
        [$facts,$read]=$this->verify($id,$expected,$decision,$negative);
        $_ENV['SUITES_PRIVATE_LOOKUPS']='0';
        $this->denied('unknown_contract',$read);
        $_ENV['SUITES_PRIVATE_LOOKUPS']='1';
        $update=$this->db->prepare("UPDATE workspace_grants SET revision=revision+? WHERE operation='private' AND actor=?");
        try {
            $update->execute([1,$this->user]);
            self::assertSame(1,$update->rowCount());
            $this->denied('not_permitted',$read);
        } finally {
            $update->execute([-1,$this->user]);
        }
        self::assertSame([$facts],$read()['state']['references']);
        $this->seed($s,"UPDATE $table SET version=version+1 WHERE is_demo=0");
        $this->denied('mapping_changed',$read);
    }
}
