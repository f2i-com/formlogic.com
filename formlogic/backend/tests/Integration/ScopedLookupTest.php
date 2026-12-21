<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\ScopedLookupReader;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';

final class ScopedLookupTest extends TestCase
{
    use SpecialistFixture;

    private const DAY='2026-03-20';
    private const STAMP='2026-03-20T01:00:00Z';

    public static function pairs(): iterable
    {
        yield 'C091'=>['C091',"UPDATE inspections SET status='cancelled'"];
        yield 'C121'=>['C121',"UPDATE stations SET status='closed'"];
        yield 'C167'=>['C167',"UPDATE work_orders SET status='cancelled'"];
        yield 'C180'=>['C180',"UPDATE plantings SET planting_type='replacement'"];
        yield 'C305'=>['C305',"UPDATE reservations SET status='quote'"];
        yield 'C315'=>['C315',"UPDATE revisions SET file_checksum='unverified'",'drawing_unverified'];
        yield 'C345'=>['C345',"UPDATE bags SET total_grams=9250,quantity_packed=37",'roast_overallocated'];
        yield 'C358'=>['C358',"UPDATE lots SET qty_consumed_mu=0"];
        yield 'C363'=>['C363',"UPDATE batches SET available_qty=100"];
        yield 'C370'=>['C370',"UPDATE shifts SET status='cancelled'"];
        yield 'C386'=>['C386',"UPDATE devices SET status='awaiting_review'"];
        yield 'C401'=>['C401',"UPDATE requirements SET status='archived'"];
        yield 'C413'=>['C413',"UPDATE rounds SET status='closed'"];
        yield 'C442'=>['C442',''];
    }

    private function row(string $app,string $table,string $id,array $input): void
    {
        $fields=['id'=>$id]+$input+['created_at'=>self::STAMP];
        if (!in_array($table,['issue_items','revisions','inputs','plantings','counts'],true)) $fields['updated_at']=self::STAMP;
        $this->seed($app,"INSERT INTO $table(".implode(',',array_keys($fields)).') VALUES('.
            implode(',',array_fill(0,count($fields),'?')).')',array_values($fields));
    }

    private function nursery(string $app,string $stage): void
    {
        $this->row($app,'varieties','variety',['variety_code'=>'PL-01','botanical_name'=>'Confidential','common_name'=>'Confidential']);
        $this->row($app,'batches','src',['variety_id'=>'variety','batch_code'=>'B01','sow_date'=>self::DAY,
            'forecast_pot_date'=>self::DAY,'forecast_ready_date'=>self::DAY,'initial_qty'=>100,'available_qty'=>88,
            'lost_qty'=>12,'stage'=>$stage]);
        $this->row($app,'counts','count',['batch_id'=>'src','count_date'=>self::DAY,'event_type'=>'loss','quantity_delta'=>-12,
            'loss_qty_delta'=>12,'available_before'=>100,'available_after'=>88]);
    }

    private function seedPair(string $id,string $s,string $d,string $unit): void
    {
        $name='Confidential';
        $day=self::DAY;
        if (in_array($id,['C345','C358','C363'],true)) {
            $this->row($d,'skus','sku',['sku_code'=>'SK-01','name'=>$name,'uom'=>$unit]);
            $this->row($d,'bins','bin',['bin_code'=>'B01','aisle'=>'A']);
            $this->row($d,'balances','dst',['bin_id'=>'bin','sku_id'=>'sku','on_hand_qty'=>73]);
        }
        if ($id==='C091') {
            $this->row($s,'listings','src',['listing_code'=>'L01','property_address'=>$name,'suburb'=>$name,
                'vendor_name'=>$name,'checkin_code'=>'123456']);
            $this->row($s,'inspections','related',['inspection_code'=>'I01','listing_id'=>'src','inspection_date'=>$day,
                'start_time'=>'09:00','end_time'=>'10:00']);
            $this->row($d,'properties','dst',['property_code'=>'P01','address_line'=>$name,'install_date'=>'2026-03-10',
                'pickup_date'=>'2026-04-10','external_campaign_ref'=>'L01']);
        } elseif ($id==='C121') {
            $this->row($s,'stations','src',['station_code'=>'K01','name'=>$name,'zone_location'=>'A01','station_type'=>'return_kiosk']);
            $this->row($d,'events','e',['event_code'=>'E01','title'=>$name,'bump_in_date'=>$day,'event_date'=>$day,'bump_out_date'=>$day]);
            $this->row($d,'pitches','dst',['event_id'=>'e','pitch_code'=>'P01','zone_code'=>'A01','sequence_no'=>1]);
        } elseif ($id==='C167') {
            $this->row($s,'roads','r',['road_code'=>'R01','road_name'=>$name]);
            $this->row($s,'sections','section',['road_id'=>'r','section_code'=>'S01','section_name'=>$name]);
            $this->row($s,'work_orders','src',['wo_code'=>'W01','road_id'=>'r','primary_section_id'=>'section',
                'planned_date'=>$day,'task_summary'=>$name]);
            $this->row($d,'assets','a',['asset_code'=>'A01','name'=>$name]);
            $this->row($d,'reasons','r',['reason_code'=>'R01','name'=>$name]);
            $this->row($d,'events','dst',['event_number'=>'E01','asset_id'=>'a','primary_reason_id'=>'r','work_order_ref'=>'W01',
                'start_at'=>'2026-03-19T22:30Z','end_at'=>'2026-03-19T23:30Z','duration_minutes'=>60]);
        } elseif ($id==='C180') {
            $this->row($s,'plots','plot',['plot_code'=>'P01','name'=>$name]);
            $this->row($s,'species','species',['species_code'=>'PL-01','common_name'=>$name]);
            $this->row($s,'cohorts','cohort',['cohort_code'=>'C01','plot_id'=>'plot','species_id'=>'species',
                'planted_date'=>$day,'original_planted_count'=>70]);
            $this->row($s,'plantings','src',['planting_code'=>'P01','cohort_id'=>'cohort','plot_id'=>'plot',
                'species_id'=>'species','planting_type'=>'original','planting_date'=>$day,'stem_count'=>70]);
            $this->nursery($d,'propagating');
            $this->row($d,'forecasts','dst',['batch_id'=>'src','variety_id'=>'variety','milestone_type'=>'saleable_maturity',
                'target_date'=>$day,'target_month'=>'2026-03']);
        } elseif ($id==='C305') {
            $this->row($s,'reservations','1',['reservation_code'=>'R01','event_name'=>$name,'customer_name'=>$name,
                'delivery_date'=>$day,'event_date'=>$day,'collection_date'=>$day,'hold_end_date'=>$day,'status'=>'confirmed']);
            $this->row($d,'spaces','space',['space_code'=>'S01','name'=>$name]);
            $this->row($d,'groups','g',['group_code'=>'G01','name'=>$name]);
            $this->row($d,'sessions','dst',['session_code'=>'SE01','group_id'=>'g','space_id'=>'space','title'=>$name,
                'session_date'=>$day,'day_of_week'=>5,'start_time'=>'08:00','end_time'=>'11:00','start_min'=>480,'end_min'=>660]);
        } elseif ($id==='C315') {
            $checksum=hash('sha256','Synthetic drawing');
            $this->row($s,'projects','p',['project_code'=>'P01','project_name'=>$name]);
            $this->row($s,'drawings','src',['project_id'=>'p','sheet_number'=>'S1','title'=>$name,
                'current_revision_id'=>'rev','current_revision_code'=>'A']);
            $this->row($s,'revisions','rev',['drawing_id'=>'src','project_id'=>'p','revision_code'=>'A',
                'revision_seq'=>1,'revision_date'=>$day,'title_snapshot'=>$name,'file_checksum'=>$checksum]);
            $this->row($s,'issues','iss',['project_id'=>'p','transmittal_ref'=>'ISS01','issue_title'=>$name,
                'purpose'=>'for_tender','issue_date'=>$day,'issued_at'=>self::STAMP,'status'=>'issued']);
            $this->row($s,'issue_items','line',['drawing_id'=>'src','issue_id'=>'iss','revision_id'=>'rev',
                'sheet_number_snapshot'=>'S1','title_snapshot'=>$name,'discipline_snapshot'=>'arch','sheet_size_snapshot'=>'A1',
                'scale_snapshot'=>'A','revision_code_snapshot'=>'A','revision_date_snapshot'=>$day]);
            $this->row($d,'tenders','t',['tender_code'=>'T01','title'=>$name,'issuing_authority'=>$name,'open_date'=>$day,
                'internal_review_date'=>$day,'submission_due_date'=>$day]);
            $this->row($d,'requirements','req',['requirement_code'=>'R01','tender_id'=>'t','clause_number'=>'1',
                'section_name'=>$name,'title'=>$name,'internal_due_date'=>$day,'status'=>'approved','is_internal'=>0]);
            $this->row($d,'attachments','dst',['attachment_code'=>'A01','requirement_id'=>'req','tender_id'=>'t',
                'file_name'=>$name,'approval_status'=>'approved','approved_at'=>self::STAMP,'checksum_label'=>$checksum,'is_internal'=>0]);
            $this->seed($d,"UPDATE requirements SET approved_attachment_id='dst' WHERE id='req'");
        } elseif ($id==='C345') {
            $this->row($s,'lots','src',['lot_code'=>'LOT1','origin_country'=>$name,'initial_green_grams'=>11000]);
            $this->row($s,'blends','blend',['blend_code'=>'B01','blend_name'=>$name,'primary_lot_id'=>'src']);
            $this->row($s,'roasts','roast',['batch_code'=>'R01','blend_id'=>'blend','lot_id'=>'src','roast_date'=>$day,
                'green_input_grams'=>11000,'expected_output_grams'=>9000,'roasted_output_grams'=>9000,'status'=>'closed']);
            $this->row($s,'bags','related',['pack_code'=>'P01','roast_id'=>'roast','pack_date'=>$day,
                'quantity_packed'=>36,'bag_weight_grams'=>250,'total_grams'=>9000,'best_before_date'=>'2026-05-01']);
            $this->row($s,'accounts','account',['account_code'=>'A01','cafe_name'=>$name]);
            $this->row($s,'orders','o',['order_ref'=>'O01','account_id'=>'account','order_date'=>$day,
                'requested_roast_date'=>$day,'status'=>'allocated']);
            $this->row($s,'allocations','alloc',['order_id'=>'o','bag_id'=>'related','roast_id'=>'roast','account_id'=>'account',
                'quantity_bags'=>2,'bag_weight_grams'=>250,'total_grams'=>500,'status'=>'reserved']);
        } elseif ($id==='C358') {
            $this->row($s,'lots','src',['lot_code'=>'L01','material_name'=>$name,'supplier_name'=>$name,'received_date'=>$day,
                'qty_received_mu'=>15555,'qty_consumed_mu'=>1234,'unit'=>'kg']);
            $this->row($s,'runs','r',['run_code'=>'R01','product_name'=>$name,'run_date'=>$day]);
            $this->row($s,'inputs','input',['run_id'=>'r','lot_id'=>'src','qty_used_mu'=>1234,'unit'=>'kg']);
        } elseif ($id==='C363') {
            $this->nursery($s,'saleable');
        } elseif ($id==='C370') {
            $this->row($s,'shifts','src',['shift_code'=>'S01','shift_date'=>$day,'shift_type'=>'night',
                'start_time'=>'22:00','end_time'=>'06:00','crew_name'=>$name,'supervisor_name'=>$name]);
            $this->row($d,'swings','dst',['swing_code'=>'SW01','swing_name'=>$name,'start_date'=>$day,'end_date'=>'2026-03-26']);
        } elseif ($id==='C386') {
            $this->row($s,'devices','src',['asset_tag'=>'A01','serial_number'=>'000123','device_type'=>'pump',
                'model_name'=>$name,'acquired_date'=>$day,'status'=>'available','condition_grade'=>'good']);
            $this->row($d,'locations','l',['location_code'=>'L01','site_name'=>'A','name'=>$name]);
            $this->row($d,'assets','dst',['asset_code'=>'A01','qr_payload'=>'A01','name'=>$name,'location_id'=>'l',
                'serial_number'=>'000123','unit'=>'unit','quantity'=>1]);
        } elseif ($id==='C401' || $id==='C442') {
            $skills=$id==='C401'?$s:$d;
            $this->row($skills,'roles','role',['role_code'=>'R01','role_name'=>$name]);
            $this->row($skills,'skills','skill',['skill_code'=>'K01','skill_name'=>$name]);
            $this->row($skills,'requirements',$id==='C401'?'src':'dst',['skill_id'=>'skill','role_id'=>'role']);
            if ($id==='C401') {
                $this->row($d,'courses','dst',['course_code'=>'K01','title'=>$name,'start_date'=>$day,'end_date'=>$day]);
            } else {
                $this->row($s,'clients','client',['client_code'=>'C01','company_name'=>$name]);
                $this->row($s,'sites','site',['site_code'=>'S01','client_id'=>'client','site_name'=>$name]);
                $this->row($s,'requests','src',['request_code'=>'R01','client_id'=>'client','site_id'=>'site','role_title'=>$name,
                    'shift_date'=>$day,'start_time'=>'08:00','end_time'=>'17:00','requested_positions'=>6,'open_vacancies'=>2,
                    'filled_positions'=>4,'status'=>'partially_filled']);
            }
        } elseif ($id==='C413') {
            $this->row($s,'rounds','src',['round_code'=>'R01','title'=>$name,'open_date'=>'2026-02-01','close_date'=>$day]);
            $this->row($d,'committees','committee',['committee_code'=>'C01','name'=>$name]);
            $this->row($d,'meetings','meeting',['meeting_code'=>'M01','committee_id'=>'committee','title'=>$name,'meeting_date'=>$day]);
            $this->row($d,'agenda_items','dst',['item_code'=>'I01','meeting_id'=>'meeting','committee_id'=>'committee','title'=>$name]);
        }
    }

    private function snapshot(string $app): string
    {
        return $this->native->withDatabase($app,static function (PDO $db): string {
            $rows=[];
            foreach ($db->query("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name") as $table) {
                $name=str_replace('"','""',$table['name']);
                $rows[$name]=$db->query('SELECT * FROM "'.$name.'"')->fetchAll(PDO::FETCH_ASSOC);
            }
            return hash('sha256',serialize($rows));
        },true);
    }

    #[DataProvider('pairs')]
    public function testRecipientLookup(string $id,string $change,string $error='stale_record'): void
    {
        [$s,$d,$c]=$this->pair($id);
        $unit=match($id) {'C358'=>'kg','C345'=>'g','C363'=>'each','C180'=>'stems',default=>'unit'};
        $this->seedPair($id,$s,$d,$unit);
        $before=$this->snapshot($d);
        $c+=['record'=>$id==='C305'?'1':'src','version'=>1,'reference_key'=>random_bytes(32),'requesting_install'=>$d,
            'as_of'=>self::DAY,'unit'=>$unit,'item_resolved'=>true,'unit_resolved'=>true,'single_site'=>true,
            'duplicates_checked'=>true,'period_open'=>true];
        $binding=array_intersect_key($c,array_flip(['route','record','version','source_business','source_site','source_install',
            'destination_install','reviewer','release_actor','purpose','expires_at']))
            +['target'=>'dst','target_version'=>1,'approved'=>true,'revision'=>3,'unit'=>$unit,
                'related'=>'related','related_version'=>1,'roast_version'=>1,'sku'=>'sku','approved_revision'=>'rev'];
        $c['binding']=$binding;
        $c['permitted_fields']=array_values(array_diff($c['permitted_fields'],match($id){
            'C121'=>['open_at'],'C386'=>['model_code','serial_no'],default=>[],
        }));
        $local=match($id) {
            'C091'=>['property_ref'=>'dst'],'C121'=>['location_ref'=>'dst'],
            'C305'=>['space_ref'=>'space'],'C358'=>['product_ref'=>'sku'],default=>[],
        };
        foreach ($local as $field=>$value) {
            $c['local'][$field]=['value'=>$value,'authority'=>$d,'revision'=>1];
            $c['local_revisions'][$field]=1;
        }
        $aliases=match($id) {
            'C091'=>['listing_ref'=>'src'],'C370'=>['site_ref'=>'A','shift_ref'=>'src'],
            'C386'=>['device_ref'=>'src'],'C401'=>['skill_ref'=>'skill','role_ref'=>'role'],default=>[],
        };
        foreach ($aliases as $name=>$value) $this->bind($c,$name,$value);
        $hasCalendar=in_array($id,['C167','C305','C413'],true);
        if ($hasCalendar) {
            $c['approved_calendar']=['date'=>self::DAY,'start'=>'09:00','end_date'=>self::DAY,'end'=>'10:00',
                'revision'=>8,'mapping_revision'=>3,'decision'=>'calendar-review','zone'=>$c['zone']]+$binding;
        }
        $reader=new ScopedLookupReader($this->native);
        $selected=$c['permitted_fields'];
        $read=fn(array $options=[],string $op='lookup')=>$reader->read($id,$op,$options+$c,$selected);
        $this->denied('operation_not_permitted',fn()=>$read([],'apply'));
        $this->denied('cross_site',fn()=>$read(['source_site'=>'B']));
        $this->denied('cross_business',fn()=>$read(['source_business'=>'other']));
        $this->denied('not_permitted',fn()=>$read(['grants_current'=>false]));
        $this->denied('receiver_required',fn()=>$read(['requesting_install'=>$s]));
        $this->denied('instance_changed',fn()=>$read(['destination_project'=>'obsolete']));
        if ($id==='C442') {
            $this->denied('workforce_scope_required',fn()=>$read());
            self::assertSame($before,$this->snapshot($d));
            return;
        }
        $view=$read();
        self::assertNull($view['command']);
        self::assertSame($view,$read(['expected_digest'=>$view['digest']]));
        self::assertStringNotContainsString('Confidential',json_encode($view,JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('"000123"',json_encode($view['fields'],JSON_THROW_ON_ERROR));
        self::assertEqualsCanonicalizing(array_values(array_diff($selected,array_keys($local))),array_keys($view['fields']));
        $this->denied('stale_mapping',fn()=>$read(['binding'=>['target_version'=>3]+$binding]));
        $this->denied('stale_preview',fn()=>$read(['expected_digest'=>'stale']));
        if ($hasCalendar) {
            $this->denied('calendar_required',fn()=>$read(['approved_calendar'=>null]));
            $this->denied('calendar_required',fn()=>$read(['approved_calendar'=>['date'=>'2026-03-21']+$c['approved_calendar']]));
        }
        if ($aliases) {
            $first=array_key_first($aliases);
            self::assertSame($c['alias_bindings'][$first]['value'],$view['fields'][$first]);
            $bindings=$c['alias_bindings'];
            $bindings[$first]['active']=false;
            $this->denied('not_permitted',fn()=>$read(['alias_bindings'=>$bindings]));
        }
        if ($local) {
            $this->denied('missing_mapping',fn()=>$read(['local'=>[]]));
        }
        $fields=$view['fields'];
        if ($id==='C091') self::assertStringStartsWith('2026-03-19T22:00:00',$fields['open_at']['utc']);
        if ($id==='C167') {
            self::assertStringStartsWith('2026-03-19T22:30:00',$fields['start_at']['utc']);
            self::assertStringStartsWith('2026-03-19T23:00:00',$fields['end_at']['utc']);
            $this->denied('no_overlap',fn()=>$read(['approved_calendar'=>['start'=>'07:00','end'=>'08:00']+$c['approved_calendar']]));
        }
        if ($id==='C180') self::assertSame('70',$fields['quantity']);
        if ($id==='C305') $this->denied('outside_session',fn()=>$read(['approved_calendar'=>['end'=>'13:00']+$c['approved_calendar']]));
        if ($id==='C345') self::assertSame('8500',$fields['weight_qty']);
        if ($id==='C358') self::assertSame('14.321',$fields['quantity']);
        if ($id==='C363') self::assertSame('88',$fields['quantity']);
        if ($id==='C370') {
            self::assertSame(28800,strtotime($fields['end_at']['utc'])-strtotime($fields['start_at']['utc']));
            self::assertSame('Australia/Sydney',$fields['start_at']['zone']);
        }
        if ($id==='C413') self::assertStringStartsWith('2026-03-19T22:00:00',$fields['closing_at']['utc']);
        if (in_array('ledger',$c['grants'],true)) $this->denied('unit_mismatch',fn()=>$read(['unit'=>'wrong']));
        $this->seed($s,$change);
        $this->denied($error,fn()=>$read());
        self::assertSame($before,$this->snapshot($d));
    }
}
