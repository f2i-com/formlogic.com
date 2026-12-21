<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\TransportReview;
use PHPUnit\Framework\TestCase;

final class SuiteTransportReviewTest extends TestCase
{
    use SuiteServiceFixture;

    public static function cases(): iterable
    {
        foreach (TransportReview::PLANS as $id=>[$source,$dest]) yield $id=>[$id,$source,$dest];
    }

    protected function records(string $id,string $s,string $d): string
    {
        $day=self::DAY;
        $key='MATCH99';
        $vin='1HGCM82633A004352';
        $source=match($id) {
            'C013'=>['dispatches'=>['effective_date'=>$day,'total_pieces'=>4,'docket_type'=>'dispatch','status'=>'posted'],
                'movements'=>['movement_type'=>'dispatch','effective_date'=>$day,'qty_dispatched'=>4,'on_hire_delta'=>4]],
            'C017'=>['relocations'=>['movement_type'=>'delivery','origin_label'=>'Origin','destination_label'=>'Destination',
                'scheduled_date'=>$day,'confirmed_date'=>$day,'status'=>'confirmed']],
            'C056'=>['orders'=>['scheduled_pickup_date'=>$day],'stops'=>['stop_type'=>'pickup','scheduled_date'=>$day,'outgoing_bin_id'=>'1']],
            'C322'=>['orders'=>['access_confirmed'=>1,'status'=>'scheduled'],'appointments'=>['scheduled_date'=>$day,'appointment_type'=>'primary_delivery']],
            'C185'=>['animals'=>['species'=>'dog','placement_stage'=>'foster'],'placements'=>['placement_type'=>'foster',
                'status'=>'active','start_date'=>$day,'approved_by'=>'Private']],
            'C191'=>['animals'=>['species'=>'poultry','health_clearance_status'=>'cleared'],'classes'=>['species'=>'poultry',
                'judging_date'=>$day,'start_time'=>'15:00'],'entries'=>['status'=>'entered']],
            'C193'=>['devices'=>['status'=>'available'],'loans'=>['collection_method'=>'home_delivery','issued_date'=>'2089-12-01','due_date'=>'2090-01-05']],
            'C195'=>['vehicles'=>['registration_no'=>$key,'layout_type'=>'accessible_van','wheelchair_bays'=>1,'standard_seats'=>2],
                'trips'=>['trip_date'=>$day,'status'=>'planned']],
            'C213'=>['vehicles'=>['registration'=>$key,'dual_control'=>1],'lessons'=>['lesson_date'=>$day,
                'start_time'=>'09:15','end_time'=>'09:45','start_min'=>555,'end_min'=>585,'planned_minutes'=>30]],
            'C068'=>['vehicles'=>['vin'=>$vin,'status'=>'sold','build_year'=>2026],
                'sales'=>['sale_date'=>'2089-12-01','delivery_date'=>'2090-01-05','status'=>'contracted']],
            'C330'=>['auction_sessions'=>['auction_date'=>'2090-01-05'],'lots'=>['vin'=>$vin,'status'=>'catalogued']],
        };
        $target=match($id) {
            'C013','C017'=>['routes'=>['route_code'=>'LOCAL','origin_depot'=>'Origin','destination_depot'=>'Destination'],
                'consignments'=>['destination_depot'=>'Destination','ready_date'=>$day]],
            'C056'=>['stops'=>['service_date'=>$day,'status'=>'scheduled']],
            'C322'=>['bays'=>['open_time'=>'07:00','close_time'=>'18:00'],'bookings'=>['status'=>'confirmed','booking_date'=>$day,
                'start_min'=>540,'end_min'=>600,'start_time'=>'09:00','end_time'=>'10:00']],
            'C185','C191'=>['pets'=>['species'=>$id==='C185'?'dog':'bird'],'journeys'=>['status'=>'planned','planned_start_date'=>$day,
                'origin_hub'=>'Origin','destination_hub'=>'Destination'],'legs'=>['leg_sequence'=>1,'from_hub'=>'Origin',
                'to_hub'=>'Destination','scheduled_departure_at'=>$day.'T01:00:00Z','scheduled_arrival_at'=>$day.'T02:00:00Z']],
            'C193'=>['requests'=>['installation_status'=>'open','approved_date'=>'2089-12-03','target_install_date'=>$day]],
            'C195','C213'=>['vehicles'=>['registration_plate'=>$key,'status'=>'active','vehicle_class'=>'van','seat_capacity'=>3],
                'bookings'=>['booking_date'=>$day,'start_time'=>'09:00','end_time'=>'10:00','due_return_at'=>$day.'T10:00:00Z','status'=>'reserved']],
            'C068','C330'=>['vehicles'=>['vin'=>$vin],'bookings'=>['booking_date'=>$day,'start_minute'=>540,'end_minute'=>600,
                'total_duration_mins'=>60,'base_duration_mins'=>60,'status'=>'booked']],
        };
        $this->populate($s,$source);
        if ($id==='C193') $this->seed($s,"UPDATE devices SET status='on_loan',version=version+1 WHERE id='1'");
        $this->populate($d,$target);
        return array_key_last($target);
    }
}
