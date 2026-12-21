<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\CustodyReader;
use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';

final class CustodyTest extends TestCase
{
    use SpecialistFixture;

    private const STAMP='2026-01-02T00:00:00Z';
    private const ASSETS=['assets','transfers','stocktakes','counts','labels','audit_log'];

    private function context(string $id,array $refs=[],array $excluded=[]): array
    {
        [$source,$target,$c]=$this->pair($id);
        $record=$id==='C311'?'9812':'r';
        $c['actor']=$c['release_actor']=$c['reviewer']=$this->user;
        $c+=['record'=>$record,'mapped_record'=>$record,'version'=>1,'mapped_version'=>1,'unit'=>$id==='C288'?'each':'unit',
            'item_resolved'=>true,'unit_resolved'=>true,'duplicates_checked'=>true,'period_open'=>true,'append_only'=>true,
            'duplicate_history_checked'=>true];
        $c['permitted_fields']=array_values(array_diff($c['permitted_fields'],$excluded));
        if ($refs===[]) return [$source,$target,$c];
        foreach ($refs as $name=>$value) $this->bind($c,$name,$value);
        $tokens=array_map(static fn($b)=>$b['value'],$c['alias_bindings']);
        $this->row($target,'locations',['id'=>'l','location_code'=>'LOC-1','name'=>'Store','capacity_units'=>30]);
        $bindings=['location'=>$tokens['rack_ref']??$tokens['room_ref']??$tokens['location_ref']??'local',
            'asset_code'=>reset($tokens),'asset'=>reset($tokens),'stocktake'=>$tokens['team_ref']??'local',
            'custodian'=>$tokens['worker_ref']??'w'];
        foreach ($bindings as $name=>$subject) {
            $c['local'][$name]=['value'=>['location'=>'l','asset_code'=>'NEW-1'][$name]??$name,
                'authority'=>$target,'revision'=>1,'subject'=>$subject];
            $c['local_revisions'][$name]=1;
        }
        if (in_array($id,['C231','C267','C288'],true)) {
            $this->row($target,'custodians',['id'=>'custodian','custodian_code'=>'CT-1','full_name'=>'Private']);
            $this->row($target,'assets',['id'=>'asset','asset_code'=>'A-1','qr_payload'=>'QR-1','name'=>'Unit','location_id'=>'l',
                'custodian_id'=>$id==='C288'?'custodian':null,'unit'=>$c['unit']]);
        }
        return [$source,$target,$c];
    }

    private function row(string $app,string $table,array $values): void
    {
        $values+=['created_at'=>self::STAMP];
        if ($table!=='stock_categories') $values+=['updated_at'=>self::STAMP];
        $columns=implode(',',array_keys($values));
        $params=implode(',',array_fill(0,count($values),'?'));
        $this->seed($app,"INSERT INTO $table ($columns) VALUES ($params)",array_values($values));
    }

    private function read(array $c,string $op='propose'): array
    {
        return (new CustodyReader($this->native,$this->apps))->read($c['route'],$op,$c,$c['permitted_fields']);
    }

    /** Only synthetic guest databases in this opt-in test run. */
    private function fingerprint(string $app,array $tables): string
    {
        return $this->native->withDatabase($app,static function(PDO $db) use ($tables) {
            $rows=[];
            foreach ($tables as $name) $rows[$name]=$db->query("SELECT * FROM $name ORDER BY rowid")->fetchAll(PDO::FETCH_ASSOC);
            return hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));
        },true);
    }

    private function preview(array $c,string $invalidate): void
    {
        $d=$c['destination_install'];
        $s=$c['source_install'];
        $id=$c['route'];
        $tables=[$this->design['connections'][$id]['source_hint'],'audit_log'];
        $sourceHistory=$this->fingerprint($s,$tables);
        $before=$this->fingerprint($d,self::ASSETS);
        $p=$this->read($c);
        self::assertSame($c['permitted_fields'],array_keys($p));
        foreach ($c['alias_bindings'] as $field=>$binding) self::assertSame($binding['value'],$p[$field]);
        if (isset($p['serial_no'])) self::assertSame('0000712-A',$p['serial_no']);
        if ($id==='C231') {
            self::assertSame('1',$p['quantity']);
            self::assertSame('unit',$p['unit']);
            self::assertSame('2026-01-02T00:00:00.123456Z',$p['returned_at']['utc']);
        }
        if ($id==='C267') self::assertSame('2026-01-02T00:00:00.000000Z',$p['handover_at']['utc']);
        $review=$c;
        $review['grants'][]='review';
        self::assertSame($p,$this->read($review,'review'));
        $this->denied('guest_owner_required',fn()=>$this->read(['release_actor'=>'guest','actor'=>'guest']+$c));
        $this->denied('guest_owner_required',fn()=>$this->read(['reviewer'=>'guest']+$c));
        $this->denied('not_permitted',fn()=>$this->read(['period_open'=>false]+$c));
        $this->denied('unit_mismatch',fn()=>$this->read(['unit'=>'kg']+$c));
        $this->denied('missing_mapping',fn()=>$this->read(['append_only'=>false]+$c));
        $this->denied('operation_not_permitted',fn()=>$this->read($c,'apply'));
        $old=$c;
        $old['alias_bindings'][array_key_first($old['alias_bindings'])]['expires_at']=time()-1;
        $this->denied('alias_required',fn()=>$this->read($old));
        $all=$this->design['connections'][$id]['fields'];
        if ($all!==$c['permitted_fields']) $this->denied('fields_required',fn()=>$this->read(['permitted_fields'=>$all]+$c));
        self::assertSame($before,$this->fingerprint($d,self::ASSETS));
        self::assertSame($sourceHistory,$this->fingerprint($s,$tables));

        if ($id==='C231') {
            $this->row($d,'counts',['id'=>'count','stocktake_id'=>'stocktake','asset_id'=>'asset','scanned_code'=>'A-1','found_location_id'=>'l']);
            $failure='count_conflict';
        } elseif (in_array($id,['C267','C288'],true)) {
            $this->row($d,'transfers',['id'=>'prior','transfer_code'=>'T-1','asset_id'=>'asset','from_location_id'=>'l',
                'to_location_id'=>'l','transferred_at'=>self::STAMP,'status'=>'reversed']);
            $failure='custody_conflict';
        } else {
            $this->row($d,'assets',['id'=>'existing','asset_code'=>isset($p['serial_no'])?'different':'new-1','qr_payload'=>'LOCAL',
                'serial_number'=>strtolower($p['serial_no']??''),'location_id'=>'l','name'=>'Existing','status'=>'disposed']);
            $failure='asset_exists';
        }
        $history=$this->fingerprint($d,self::ASSETS);
        $this->denied($failure,fn()=>$this->read($c));
        self::assertSame($history,$this->fingerprint($d,self::ASSETS));
        $this->seed($s,$invalidate);
        $this->denied('not_in_custody',fn()=>$this->read($c));
    }

    public function testC231StocktakeHasNoDuplicateScans(): void
    {
        [$s,$d,$c]=$this->context('C231',['asset_ref'=>'a','team_ref'=>'t']);
        $this->row($s,'teams',['id'=>'t','team_code'=>'T-1','name'=>'Team']);
        $this->row($s,'players',['id'=>'p','player_code'=>'P-1','team_id'=>'t','display_name'=>'Private']);
        $this->row($s,'stock',['id'=>'a','item_code'=>'A-1','team_id'=>'t','label'=>'Jersey','last_inspected_date'=>'2026-01-02']);
        $this->row($s,'issues',['id'=>'i','issue_code'=>'I-1','team_id'=>'t','stock_id'=>'a','player_id'=>'p','issued_date'=>'2026-01-01',
            'due_return_date'=>'2026-01-02','status'=>'returned','closed_at'=>'2026-01-02T00:00:00.123456Z']);
        $this->row($s,'returns',['id'=>'r','return_code'=>'R-1','issue_id'=>'i','stock_id'=>'a','team_id'=>'t','player_id'=>'p',
            'returned_date'=>'2026-01-02','created_at'=>'2026-01-02T00:00:00.123456Z']);
        $this->row($d,'stocktakes',['id'=>'stocktake','stocktake_code'=>'ST-1','title'=>'Stocktake','location_id'=>'l']);
        $this->preview($c,"UPDATE returns SET status='voided' WHERE id='r'");
    }

    public function testC267OnlyAcknowledgedAssignedDevice(): void
    {
        [$s,,$c]=$this->context('C267',['device_ref'=>'a','worker_ref'=>'w']);
        $this->row($s,'batches',['id'=>'b','batch_code'=>'B-1','name'=>'Batch','target_date'=>'2026-01-02','status'=>'active']);
        $this->row($s,'workers',['id'=>'w','worker_code'=>'W-1','full_name'=>'Private']);
        $this->row($s,'devices',['id'=>'a','asset_tag'=>'A-1','batch_id'=>'b','model_name'=>'Private','assigned_worker_id'=>'w','status'=>'issued']);
        $this->row($s,'checks',['id'=>'k','check_code'=>'K-1','device_id'=>'a','batch_id'=>'b','item_label'=>'Check','status'=>'passed']);
        $this->row($s,'handovers',['id'=>'r','handover_code'=>'H-1','device_id'=>'a','worker_id'=>'w','batch_id'=>'b',
            'issued_date'=>'2026-01-01','acknowledged_at'=>self::STAMP,'status'=>'acknowledged']);
        $this->preview($c,"UPDATE checks SET status='failed' WHERE id='k'");
    }

    public function testC288ReturnDateNeverBecomesAnInstant(): void
    {
        [$s,,$c]=$this->context('C288',['asset_ref'=>'a','receipt_ref'=>'r'],['returned_at']);
        $this->row($s,'workers',['id'=>'w','worker_code'=>'W-1','full_name'=>'Private','status'=>'offboarding']);
        $this->row($s,'departures',['id'=>'d','departure_code'=>'D-1','worker_id'=>'w','final_working_day'=>'2026-01-03','status'=>'in_progress']);
        $this->row($s,'items',['id'=>'a','item_code'=>'I-1','worker_id'=>'w','departure_id'=>'d','item_name'=>'Key','asset_tag'=>'KEY-1',
            'status'=>'returned','returned_at'=>'2026-01-02']);
        $this->row($s,'receipts',['id'=>'r','receipt_code'=>'R-1','worker_id'=>'w','item_id'=>'a','departure_id'=>'d',
            'received_by_name'=>'Private','received_date'=>'2026-01-02','quantity_returned'=>1]);
        $this->preview($c,"UPDATE receipts SET status='voided' WHERE id='r'");
    }

    public function testC306CameraSerialPreservesZeros(): void
    {
        [$s,,$c]=$this->context('C306',['gear_ref'=>'r'],['model_code']);
        $this->row($s,'gear',['id'=>'r','asset_tag'=>'G-1','serial_number'=>'0000712-A','name'=>'Private','gear_type'=>'camera_body']);
        $this->preview($c,"UPDATE gear SET status='service' WHERE id='r'");
    }

    public function testC311PrivateInstrumentOmitsSerial(): void
    {
        [$s,,$c]=$this->context('C311',['instrument_ref'=>'9812'],['serial_no']);
        $this->row($s,'instruments',['id'=>9812,'asset_tag'=>'INST-1','serial_number'=>'0000712-A','instrument_type'=>'Violin','brand_model'=>'Private']);
        $this->preview($c,"UPDATE instruments SET status='retired' WHERE id=9812");
    }

    public function testC336NoWarehouseAddress(): void
    {
        [$s,,$c]=$this->context('C336',['piece_ref'=>'r','location_ref'=>'Private Bay']);
        $this->row($s,'stock_categories',['id'=>'z','name'=>'Decorative plants']);
        $this->row($s,'pieces',['id'=>'r','sku'=>'P-1','category_id'=>'z','name'=>'Private','warehouse_bay'=>'Private Bay']);
        $this->preview($c,"UPDATE pieces SET warehouse_bay='' WHERE id='r'");
    }

    public function testC372NoVoidTrayOrRackLabel(): void
    {
        [$s,,$c]=$this->context('C372',['tray_ref'=>'r','rack_ref'=>'a']);
        $this->row($s,'holes',['id'=>'h','hole_code'=>'H-1']);
        $this->row($s,'racks',['id'=>'a','rack_code'=>'R-1','location'=>'Private']);
        $this->row($s,'trays',['id'=>'r','hole_id'=>'h','tray_number'=>1,'from_mm'=>0,'to_mm'=>1000,
            'rack_id'=>'a','rack_position'=>'A1','status'=>'stored']);
        $this->preview($c,"UPDATE trays SET status='voided' WHERE id='r'");
    }

    public function testC437InstalledOperationalRoomOnly(): void
    {
        [$s,,$c]=$this->context('C437',['device_ref'=>'r','room_ref'=>'a']);
        $this->row($s,'rooms',['id'=>'a','room_code'=>'R-1','name'=>'Private']);
        $this->row($s,'devices',['id'=>'r','device_code'=>'D-1','room_id'=>'a','asset_tag'=>'A-1','device_name'=>'Private',
            'equipment_model'=>'Projector','serial_number'=>'0000712-A']);
        $this->preview($c,"UPDATE rooms SET status='offline' WHERE id='a'");
    }

    private function noStaffReturn(string $id): void
    {
        [$s,$d,$c]=$this->context($id);
        $tables=['receipts','items','departures','audit_log'];
        $history=$this->fingerprint($d,$tables);
        $this->denied('workforce_scope_required',fn()=>$this->read($c));
        $this->denied('guest_owner_required',fn()=>$this->read(['reviewer'=>'other']+$c));
        $this->denied('not_permitted',fn()=>$this->read(['published'=>false]+$c));
        self::assertSame($history,$this->fingerprint($d,$tables));
    }

    public function testC088KeysCannotUseSchedulePermission(): void { $this->noStaffReturn('C088'); }
    public function testC285UniformsCannotUseSchedulePermission(): void { $this->noStaffReturn('C285'); }
    public function testC434AccessoriesCannotUseSchedulePermission(): void { $this->noStaffReturn('C434'); }
    public function testC444OnboardingCannotUseSchedulePermission(): void { $this->noStaffReturn('C444'); }
}
