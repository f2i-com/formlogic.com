<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\ScheduleReview;
use PHPUnit\Framework\TestCase;

final class SuiteScheduleReviewTest extends TestCase
{
    use SuiteServiceFixture;

    public static function cases(): iterable
    {
        foreach (ScheduleReview::PLANS as $id=>[$source,$dest]) yield $id=>[$id,$source,$dest];
    }

    protected function records(string $id,string $s,string $d): string
    {
        $day=self::DAY;
        $source=match ($id) {
            'C007'=>['sessions'=>['shoot_date'=>$day,'status'=>'scheduled']],
            'C009'=>['costumes'=>['status'=>'active'],'garment_orders'=>['order_date'=>'2089-11-01','status'=>'ordered','quantity'=>1,'size_label'=>'S']],
            'C012'=>['placements'=>['status'=>'active','start_date'=>'2089-01-01'],'visits'=>['scheduled_date'=>$day,'status'=>'scheduled']],
            'C033'=>['collectors'=>['can_collect'=>1,'status'=>'active'],'orders'=>['approved_qty'=>1,'key_ref_label'=>'K-1','status'=>'collected'],
                'envelopes'=>['key_count'=>1,'status'=>'released','sealed_at'=>'2026-01-01T10:00:00Z','released_at'=>self::STAMP],
                'releases'=>['envelope_id'=>'1','outcome'=>'completed','collector_status_at_attempt'=>'active','signature_captured'=>1,'released_qty'=>1]],
            'C046'=>['pours'=>['pour_date'=>$day],'slots'=>['start_time'=>'09:00','end_time'=>'10:00','planned_loads'=>1,'planned_m3_x100'=>50]],
            'C060'=>['routes'=>['route_code'=>'R-1','origin_depot'=>'Origin','destination_depot'=>'Destination'],
                'departures'=>['departure_date'=>'2026-01-02','pallet_positions'=>4,'max_weight_kg'=>1200,
                    'status'=>'dispatched','origin_depot'=>'Origin','destination_depot'=>'Destination'],
                'manifests'=>['origin_depot'=>'Origin','destination_depot'=>'Destination','route_code'=>'R-1','total_positions'=>4,
                    'occupied_positions'=>1,'dispatched_at'=>self::STAMP]],
            'C083'=>['rides'=>['status'=>'published','ride_date'=>$day],'checkpoints'=>['planned_eta'=>'09:15']],
            'C196'=>['visits'=>['status'=>'scheduled','visit_date'=>$day,'scheduled_start_at'=>$day.'T01:00:00Z',
                'scheduled_end_at'=>$day.'T02:00:00Z','agreed_minutes'=>60]],
            'C331'=>['units'=>['status'=>'occupied','active_agreement_id'=>'1','area_m2_x100'=>900],
                'agreements'=>['status'=>'active','move_in_date'=>'2026-01-02']],
        };
        $target=match ($id) {
            'C007'=>['gear'=>['gear_type'=>'lens'],'productions'=>['shoot_start_date'=>$day,'shoot_end_date'=>$day],
                'kit_members'=>['member_status'=>'packed'],'kits'=>['start_date'=>$day,'end_date'=>$day,'status'=>'prep']],
            'C009'=>['garments'=>['size_label'=>'S','circulation_status'=>'ready'],'loans'=>['pickup_date'=>$day,
                'due_return_date'=>'2090-01-05','status'=>'reserved']],
            'C012'=>['containers'=>['container_code'=>'CON-1'],'schedules'=>['effective_from'=>'2089-12-01'],'stops'=>['service_date'=>$day]],
            'C033'=>['keys'=>['key_code'=>'K-1','key_count'=>1,'status'=>'in_cabinet']],
            'C046'=>['routes'=>['route_code'=>'R-1','origin_depot'=>'Origin','destination_depot'=>'Destination'],
                'departures'=>['departure_date'=>$day,'pallet_positions'=>4,'max_weight_kg'=>1200,
                    'origin_depot'=>'Origin','destination_depot'=>'Destination','status'=>'planning']],
            'C060'=>['bays'=>['open_time'=>'07:00','close_time'=>'18:00'],'bookings'=>['status'=>'confirmed','booking_date'=>$day,
                'start_min'=>540,'end_min'=>600,'start_time'=>'09:00','end_time'=>'10:00']],
            'C083'=>['skills'=>['category'=>'role'],'shifts'=>['status'=>'published','required_skill_id'=>'1','published_at'=>self::STAMP,
                'shift_date'=>$day,'start_min'=>540,'end_min'=>600,'start_time'=>'09:00','end_time'=>'10:00']],
            'C196'=>['requests'=>['service_date'=>$day,'pickup_window_start'=>'09:00','pickup_window_end'=>'10:00']],
            'C331'=>['keys'=>['key_code'=>'K-1','current_loan_id'=>'1','status'=>'on_loan'],'loans'=>['key_code_snapshot'=>'K-1',
                'checked_out_at'=>self::STAMP,'due_at'=>$day.'T01:00:00Z','status'=>'on_loan']],
        };
        $this->populate($s,$source);
        $this->populate($d,$target);
        return array_key_last($target);
    }
}
