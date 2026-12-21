<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\RequestEvidence;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';
require_once __DIR__.'/RequestWizardChecks.php';
require_once __DIR__.'/SyntheticGuestRows.php';
require_once __DIR__.'/ReviewDecisions.php';

final class RequestEvidenceTest extends TestCase
{
    use RequestWizardChecks, SpecialistFixture, SyntheticGuestRows, ReviewDecisions;

    public static function cases(): iterable
    {
        $time=['start_time'=>'09:00','end_time'=>'10:00'];
        $mins=['start_min'=>540,'end_min'=>600];
        $stamp='2026-10-01T09:00:00Z';
        $cases=[
            'C065'=>['containers'=>['current_location_id'=>'1'],'moves'=>['status'=>'scheduled','from_location_id'=>'1','to_location_id'=>'1']],
            'C082'=>['rides'=>['status'=>'published'],'waves'=>['departure_time'=>'09:00','capacity'=>25,'status'=>'open']],
            'C105'=>['vouchers'=>['party_adults'=>2,'party_children'=>1,'preferred_start_date'=>'2026-09-30',
                'preferred_end_date'=>'2026-10-02','expiry_date'=>'2026-11-01','status'=>'pending_operator_confirmation']],
            'C169'=>['shifts'=>$time+['assigned_employee_id'=>'1','status'=>'published','is_internal'=>0],
                'assignments'=>['status'=>'active']],
            'C177'=>['requests'=>['status'=>'approved','approved_by'=>'1','approved_date'=>'2026-10-01','priority'=>'normal']],
            'C188'=>['handovers'=>['handover_type'=>'pickup','acknowledged_at'=>$stamp,'status'=>'acknowledged']],
            'C197'=>['bookings'=>$time+$mins+['accepted_at'=>$stamp,'status'=>'accepted','mode'=>'on_site']],
            'C203'=>['options'=>['category'=>'base_service','pricing_mode'=>'per_set'],'appointments'=>$time+['duration_min'=>60,'status'=>'booked']],
            'C233'=>['shifts'=>$time+$mins+['published_at'=>$stamp,'status'=>'published'],
                'assignments'=>$mins+['status'=>'confirmed']],
            'C278'=>['sessions'=>['scheduled_time'=>'09:00','duration_minutes'=>60,'channel'=>'in_person','status'=>'scheduled','is_internal'=>0]],
            'C280'=>['options'=>['status'=>'approved'],'approvals'=>['decision'=>'approved'],'products'=>['category'=>'furniture'],'orders'=>['room_id'=>'1','expected_delivery_date'=>'2026-10-01',
                'status'=>'ordered','is_internal'=>0]],
            'C289'=>['visits'=>['signed_in_at'=>$stamp,'expected_checkout_at'=>'2026-10-01T10:00:00Z','status'=>'signed_in','is_internal'=>0]],
            'C297'=>['openings'=>$time+['booked_offer_id'=>'1','booked_booking_id'=>'1','is_internal'=>0,'status'=>'booked'],
                'offers'=>['is_internal'=>0,'status'=>'accepted'],'bookings'=>$time+['offer_id'=>'1','confirmed_at'=>$stamp,'status'=>'booked','is_internal'=>0]],
            'C313'=>['estimates'=>['status'=>'approved','approved_version_no'=>1],'surfaces'=>['surface_type'=>'walls'],'finishes'=>['finish_code'=>'F01','sheen_level'=>'flat','active'=>1],'selections'=>['sheen_level'=>'flat','revision_no'=>1,'finish_id'=>'1',
                'last_approved_snapshot_json'=>'{"finish_id":"1","version_no":1}','approved_at'=>$stamp,'approval_status'=>'approved']],
            'C334'=>['leases'=>['status'=>'active','premises_id'=>'1'],'tasks'=>['lease_id'=>'1','status'=>'open','due_date'=>'2026-10-01']],
            'C340'=>['sailings'=>['status'=>'open','weather_status'=>'clear','departure_time'=>'09:00','return_time'=>'10:00']],
            'C445'=>['trials'=>['status'=>'in_review','is_internal'=>0],'measures'=>['status'=>'active','is_internal'=>0,
                'measure_code'=>'M01','unit'=>'count','direction'=>'higher_is_better'],'results'=>['status'=>'active','sample_size'=>15,'is_internal'=>0]],
        ];
        foreach ($cases as $id=>$rows) yield $id=>[$id,$rows];
        foreach (explode(' ','C007 C009 C033 C072 C079 C080 C086 C087 C093 C095 C096 C103 C106 C118 C143 C145 C165 C176 C178 C179 C182 C185 C191 C193 C196 C199 C207 C211 C218 C220 C222 C320 C322 C330 C331 C332 C338 C341 C368 C397 C400 C447') as $id) yield $id=>[$id,[]];
    }

    #[DataProvider('cases')]
    public function testRequest(string $id,array $rows): void
    {
        [$a,$b,$c]=$this->pair($id);
        $c+=['record'=>'1','version'=>1,'release_record'=>'1','release_version'=>1,'handoff_only'=>true,'aggregates_safe'=>true,
            'codes'=>['priority_code'=>['normal'],'measure_code'=>['M01'],'finish_code'=>['F01']]];
        $reader=new RequestEvidence($this->native);
        $read=static fn(array $args)=>$reader->read($id,'propose',$args,$args['permitted_fields']);
        if (!$rows) {
            $this->denied('request_unavailable',fn()=>$read($c));
            return;
        }
        $this->populate($a,$rows);
        if ($id==='C065') {
            $this->seed($a,"INSERT INTO locations(id,bay_code,zone,location_type,max_size_ft,access_grade,status,is_demo,version,created_at,updated_at)
                SELECT '2','bay2',zone,location_type,max_size_ft,access_grade,status,is_demo,version,created_at,updated_at FROM locations");
            $this->seed($a,"UPDATE moves SET to_location_id='2'");
        }
        $local=match($id) {
            'C105'=>['departure_ref',['departures'=>['status'=>'scheduled']]],
            'C197','C278'=>['room_ref',['rooms'=>['status'=>'available']]],
            'C203'=>['station_ref',['spaces'=>['space_type'=>'nail_station','status'=>'active']]],
            'C289'=>['bay_ref',['bays'=>['bay_type'=>'visitor','status'=>'active']]],
            default=>null,
        };
        if ($local) {
            $this->populate($b,$local[1]);
            $c['local'][$local[0]]=['value'=>'1','authority'=>$b,'revision'=>1];
            $c['local_revisions'][$local[0]]=1;
            $this->denied('missing_mapping',fn()=>$read(['local'=>[]]+$c));
        }
        foreach ($c['permitted_fields'] as $field) {
            if (str_ends_with($field,'_ref') || str_ends_with($field,'_token')) {
                $this->bind($c,$field,$field.match($field){'delivery_ref'=>':2','revision_ref'=>':1:1',default=>':1'});
            }
        }
        $this->denied('not_permitted',fn()=>$read(['grants_current'=>false]+$c));
        $this->denied('stale_record',fn()=>$read(['version'=>2,'release_version'=>2]+$c));
        $out=$read($c);
        $this->wizardChecks($id,$a,$b,$out);
        $this->decisions($reader,$id,$c,$out);
        self::assertSame(array_values(array_diff($c['permitted_fields'],array_keys($c['local']??[]))),array_keys($out));
        self::assertSame($out,$read($c));
        if ($id==='C105') self::assertSame(3,$out['party_count']);
        if (isset($out['start_at'],$out['end_at'])) self::assertSame(3600,strtotime($out['end_at']['utc'])-strtotime($out['start_at']['utc']));
    }
}
