<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\DispatchReader;
use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';
require_once __DIR__.'/RequestWizardChecks.php';
require_once __DIR__.'/SuiteHireChecks.php';

final class DispatchRoutesTest extends TestCase
{
    use SpecialistFixture, RequestWizardChecks, SuiteHireChecks;

    private function read(array $c, array $changes = []): array
    {
        $id = $c['route'];
        return (new DispatchReader($this->native))->read($id, $id === 'C062' ? 'lookup' : 'propose',
            $changes + $c, $c['permitted_fields']);
    }

    private function countRows(string $app, string $table): int
    {
        return $this->native->withDatabase($app, static fn(PDO $db) =>
            (int)$db->query("SELECT COUNT(*) FROM $table")->fetchColumn(), true);
    }

    private function hire(string $id): array
    {
        [$a,$b,$c] = $this->pair($id);
        $this->seed($a,"INSERT INTO assets(id,sku,name) VALUES(1,'023','Secret')");
        $this->seed($a,"INSERT INTO asset_units(id,asset_id,serial_number,status,condition_grade,version)
            VALUES(2,1,'0001','maintenance','needs_repair',3)");
        $this->seed($a,"INSERT INTO bookings(id,booking_code,customer_name,start_date,end_date,status,version)
            VALUES(3,'H1','Secret','2026-09-01','2026-09-09','active',3)");
        $this->seed($a,"INSERT INTO booking_lines(id,booking_id,asset_id,asset_unit_id,status,qty_hired,qty_returned,version)
            VALUES(4,3,1,2,'out',1,0,1)");
        return [$a,$b,$c+['record'=>'4','version'=>3,'handoff_only'=>true,'unit'=>'each','item_resolved'=>true,
            'unit_resolved'=>true,'duplicates_checked'=>true,'period_open'=>true]];
    }

    public function testC002(): void
    {
        [$a,$b,$c] = $this->hire('C002');
        $this->seed($a,"INSERT INTO returns(id,return_code,booking_id) VALUES(5,'R1',3)");
        $this->seed($a,"UPDATE booking_lines SET status='returned',qty_returned=1 WHERE id=4");
        $this->seed($a,"INSERT INTO inspections(id,return_id,booking_id,booking_line_id,asset_id,asset_unit_id,
            qty_returned,placed_in_maintenance,return_condition,inspector_notes,inspected_at)
            VALUES(4,5,3,4,1,2,1,1,'damaged','Secret','2026-09-07T08:15:00Z')");
        $this->bind($c,'asset_ref','unit:2');
        $before = $this->countRows($b,'orders');
        $card = $this->read($c);
        self::assertSame('damaged', $card['fault_code']);
        self::assertSame($c['alias_bindings']['asset_ref']['value'], $card['asset_ref']);
        self::assertSame($card, $this->read($c));
        $this->denied('unit_mismatch',fn()=>$this->read($c,['unit'=>'kg']));
        $this->hireInbox('C002',$a,$b);
        $this->seed($a,"UPDATE asset_units SET status='available' WHERE id=2");
        $this->denied('stale_record',fn()=>$this->read($c));
        self::assertSame($before,$this->countRows($b,'orders'));
    }

    public function testC303(): void
    {
        [$a,$b,$c] = $this->hire('C303');
        $this->seed($a,"UPDATE asset_units SET status='available',condition_grade='good' WHERE id=2");
        $this->bind($c,'booking_ref','hire:3');
        $this->bind($c,'asset_ref','piece:4');
        $this->denied('missing_mapping',fn()=>$this->read($c));
        $c += ['mapped_record'=>'4','mapped_version'=>3,'line_version'=>1,'local_revisions'=>['delivery_at'=>2],
            'local'=>['delivery_at'=>['revision'=>2,'authority'=>$b,
                'value'=>['value'=>'2026-09-02T08:00:00+10:00','zone'=>'Australia/Sydney']]]];
        self::assertSame(['booking_ref','asset_ref'],array_keys($this->read($c)));
        $this->denied('stale_mapping',fn()=>$this->read($c,['local_revisions'=>['delivery_at'=>3]]));
        $this->seed($a,"UPDATE booking_lines SET status='returned',qty_returned=1 WHERE id=4");
        $this->denied('stale_record',fn()=>$this->read($c));
        self::assertSame(0,$this->countRows($b,'consignments'));
        if (\FormLogic\Tests\Suites\SuiteConsentFixture::requested()) {
            $this->seed($a,"UPDATE booking_lines SET status='out',qty_returned=0 WHERE id=4");
            $this->hireInbox('C303',$a,$b);
        }
    }

    public function testC058(): void
    {
        [$a,$b,$c] = $this->pair('C058');
        $this->seed($a,"INSERT INTO consignments(id,consignment_code,sender_name,recipient_name,pickup_address,delivery_address,
            booked_on,status,version) VALUES(1,'C1','Hidden','Hidden','Hidden','Hidden','2026-10-01','failed_attempt',2)");
        $this->seed($a,"INSERT INTO attempts(id,attempt_code,consignment_id,outcome,outcome_reason,attempted_at,notes)
            VALUES(7,'A2',1,'failed','Damaged in Transit','2026-10-01T03:00:00Z','Hidden')");
        $c += ['record'=>'7','version'=>2];
        $this->bind($c,'consignment_ref','parcel:1');
        $this->bind($c,'attempt_ref','attempt:7');
        $card=$this->read($c);
        $this->wizardChecks($c['route'],$a,$b,$card);
        self::assertSame('damaged_in_transit',$card['exception_code']);
        self::assertStringNotContainsString('Hidden',json_encode($card));
        $this->denied('missing_mapping',fn()=>$this->read($c,['alias_bindings'=>[]]));
        $this->seed($a,"UPDATE attempts SET outcome_reason='Damaged in Transit and missing' WHERE id=7");
        $this->denied('stale_record',fn()=>$this->read($c));
        self::assertSame(0,$this->countRows($b,'discrepancies'));
    }

    public function testC060(): void
    {
        [, $b,$c] = $this->pair('C060');
        $this->denied('dock_plan_required',fn()=>$this->read($c+['handoff_only'=>true,'record'=>'M1','version'=>1]));
        self::assertSame(0,$this->countRows($b,'bookings'));
    }

    public function testC061(): void
    {
        [$a,$b,$c] = $this->pair('C061');
        $this->seed($a,"INSERT INTO routes(id,route_code,origin_depot,destination_depot) VALUES('R','R1','A','B')");
        $this->seed($a,"INSERT INTO departures(id,departure_code,route_id,origin_depot,destination_depot,departure_date,
            pallet_positions,max_weight_kg,created_at,updated_at,status)
            VALUES('D','D1','R','A','B','2026-10-01',2,500,'t','t','dispatched')");
        $this->seed($a,"INSERT INTO consignments(id,connote_number,route_id,destination_depot,customer_name,receiver_name,
            ready_date,created_at,updated_at,status) VALUES('C','CN1','R','B','Hidden','Hidden','2026-09-30','t','t','in_transit')");
        $this->seed($a,"INSERT INTO pallets(id,pallet_barcode,consignment_id,weight_kg,created_at,updated_at,version,status)
            VALUES('P','000001','C',333,'t','t',3,'dispatched')");
        $this->seed($a,"INSERT INTO allocations(id,departure_id,consignment_id,pallet_id,position_index,position_code,
            allocated_at,created_at,updated_at,status) VALUES('A','D','C','P',1,'001','t','t','t','dispatched')");
        $this->seed($a,"INSERT INTO manifests(id,manifest_number,departure_id,route_code,origin_depot,destination_depot,
            dispatched_at,created_at) VALUES('M','M1','D','R1','A','B','2026-10-01T00:00:00Z','t')");
        $c+=['record'=>'P','version'=>3];
        $this->bind($c,'pallet_ref','pallet:P');
        $this->bind($c,'consignment_ref','freight:C');
        $card=$this->read($c);
        $this->wizardChecks($c['route'],$a,$b,$card);
        self::assertSame('1',$card['quantity']);
        self::assertSame('pallet',$card['unit']);
        $this->seed($a,"UPDATE allocations SET status='unallocated' WHERE id='A'");
        $this->denied('stale_record',fn()=>$this->read($c));
        self::assertSame(0,$this->countRows($b,'movements'));
    }

    public function testC062(): void
    {
        [$a,$b,$c] = $this->pair('C062');
        $this->seed($a,"INSERT INTO bays(id,bay_code,bay_name,created_at,updated_at) VALUES('Y','BY','North','t','t')");
        $this->seed($a,"INSERT INTO carriers(id,carrier_code,company_name,created_at,updated_at) VALUES('K','K1','Secret','t','t')");
        $this->seed($a,"INSERT INTO bookings(id,booking_ref,bay_id,carrier_id,booking_date,start_min,end_min,start_time,end_time,
            created_at,updated_at,status,version,arrived_at)
            VALUES('B','B1','Y','K','2026-10-05',540,600,'09:00','10:00','t','t','arrived',3,'08:45')");
        $this->seed($a,"INSERT INTO gate_events(id,booking_id,event_type,event_time,created_at,notes)
            VALUES('G','B','arrived','08:45','t','Secret')");
        $c+=['record'=>'G','version'=>3,'handoff_only'=>true];
        $this->bind($c,'booking_ref','gate:B');
        $card=$this->read($c);
        self::assertSame('2026-10-04T21:45:00.000000Z',$card['occurred_at']['utc']);
        self::assertSame('arrived',$card['gate_status']);
        $this->denied('stale_record',fn()=>$this->read($c,['version'=>2]));
        $this->seed($a,"UPDATE bookings SET booking_date='2026-04-05',arrived_at='02:15' WHERE id='B'");
        $this->seed($a,"UPDATE gate_events SET event_time='02:15' WHERE id='G'");
        $this->denied('ambiguous_time',fn()=>$this->read($c));
        self::assertSame(0,$this->countRows($b,'departures'));
    }
}
