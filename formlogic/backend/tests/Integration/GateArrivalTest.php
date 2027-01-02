<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\AppUserService;
use FormLogic\Services\Workspace\{MiningContract,WorkspaceService};
use PHPUnit\Framework\TestCase;

final class GateArrivalTest extends TestCase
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

    public function testC062OutboundArrivalIsScopedToOneDeparture(): void
    {
        [$a,$b]=$this->pair('C062');
        $this->seed($a,"UPDATE settings SET setup_completed=1,warehouse_name='Melbourne (Laverton)'");
        $this->seed($b,"UPDATE settings SET setup_completed=1,origin_depot_name='Melbourne (Laverton)'");
        $this->seed($a,"INSERT INTO bays(id,bay_code,bay_name,created_at,updated_at) VALUES('Y','BY','North','t','t')");
        $this->seed($a,"INSERT INTO carriers(id,carrier_code,company_name,created_at,updated_at) VALUES('K','K1','Secret','t','t')");
        $this->seed($a,"INSERT INTO bookings(id,booking_ref,bay_id,carrier_id,booking_date,start_min,end_min,start_time,end_time,
            created_at,updated_at,status,version,arrived_at,load_type,driver_name)
            VALUES('B','DOCK-BOOKING-1','Y','K','2025-10-06',540,600,'09:00','10:00','t','t','arrived',3,'08:45','outbound_dispatch','Secret')");
        $this->seed($a,"INSERT INTO gate_events(id,booking_id,event_type,event_time,created_at,notes)
            VALUES('G','B','arrived','08:45','t','Secret')");
        // A new freight business has no routes yet.
        $this->seed($b,"INSERT INTO routes(id,route_code,origin_depot,destination_depot) VALUES('rte-mel-syd','MEL-SYD','Melbourne (Laverton)','Sydney (Chullora)')");
        foreach (['D'=>'2025-10-06','N'=>'2025-10-07','X'=>'2025-10-06'] as $id=>$day) {
            $this->seed($b,"INSERT INTO departures(id,departure_code,route_id,origin_depot,destination_depot,departure_date,pallet_positions,
                max_weight_kg,created_at,updated_at) VALUES(?,?,'rte-mel-syd','Melbourne (Laverton)','Sydney (Chullora)',?,10,3000,'t','t')",[$id,$id,$day]);
        }
        $spec=MiningContract::recipe('C062');
        $data=['business'=>$this->runHost($a,'business',['label'=>'Gate'])['id'],'destination'=>$b,'recipe'=>'C062',
            'reference'=>'G','target'=>'D','selection'=>array_intersect_key($spec,['fields'=>true,'targetFields'=>true]),
            'confirmedSite'=>true,'confirmedGate'=>true,'zone'=>'Australia/Sydney','expiresAt'=>time()+300];
        $preview=fn($more=[])=>$this->runHost($a,'preview',$more+$data);
        $this->denied('gate_handoff_required',fn()=>$preview(['confirmedGate'=>false]));
        $this->denied('gate_handoff_required',fn()=>$preview(['expiresAt'=>null]));
        $this->denied('departure_day_required',fn()=>$preview(['target'=>'N']));
        $this->denied('owner_review_required',fn()=>$preview(['delegate'=>'other']));
        $this->denied('invalid_instant',fn()=>$preview(['zone'=>'Australia/Unknown']));
        $link=$this->runHost($a,'activate',$data+['enrol'=>true,'confirm'=>$preview()['digest']]);
        $args=['link'=>$link['id'],'revision'=>$link['revision']];
        $this->denied('authority_conflict',fn()=>$preview(['target'=>'X']));
        $this->denied('read_only',fn()=>$this->runHost($a,'enable',$args));
        self::assertTrue($this->runHost($a,'inspect',$args)['state']['destinationOnly']);
        $get=fn()=>$this->runHost($b,'inspect',$args);
        $view=$get();
        self::assertDoesNotMatchRegularExpression('/DOCK-BOOKING|Secret/',json_encode($view));
        $row=$view['state']['references'][0];
        self::assertSame(['booking_ref','gate_status','occurred_at'],array_keys($row));
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D',$row['booking_ref']);
        self::assertSame('arrived',$row['gate_status']);
        self::assertSame('2025-10-05T21:45:00.000000Z',$row['occurred_at']['utc']);
        $this->db->prepare("UPDATE workspace_grants SET site='Other' WHERE link_id=? AND operation='handoff'")->execute([$link['id']]);
        $this->denied('not_permitted',$get);
        $this->db->prepare("UPDATE workspace_grants SET site='Melbourne (Laverton)' WHERE link_id=? AND operation='handoff'")->execute([$link['id']]);
        $this->seed($a,"UPDATE bookings SET status='on_bay',version=4");
        $this->denied('mapping_missing',$get);
        $this->runHost($a,'revoke',$args);
        $this->denied('stale_revision',$get);
    }
}
