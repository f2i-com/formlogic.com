<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\RosterShift;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SuitePeerFixture.php';
require_once __DIR__.'/SyntheticGuestRows.php';

final class SuiteShiftReviewTest extends TestCase
{
    use SuitePeerFixture, SyntheticGuestRows;
    private const DAY='2090-10-02';

    public static function cases(): iterable
    {
        foreach (RosterShift::PLANS as $id=>$_) {
            foreach (['acknowledge','decline'] as $op) yield "$id-$op"=>[$id,$op];
        }
    }

    private static function source(string $id): array
    {
        $day=self::DAY;
        return match ($id) {
            'C030'=>['rounds'=>['status'=>'active'],'visits'=>['round_id'=>'1','scheduled_date'=>$day,'status'=>'scheduled']],
            'C318'=>['defects'=>['assigned_trade_id'=>'1','status'=>'assigned','due_date'=>$day],
                'assignments'=>['trade_id'=>'1','due_date'=>$day,'status'=>'active']],
            'C325'=>['rounds'=>['status'=>'active'],'runs'=>['round_id'=>'1','run_date'=>$day,'status'=>'dispatched']],
            'C329'=>['occupancies'=>['status'=>'booked'],'lifts'=>['lift_date'=>$day,'lift_window'=>'09:30','status'=>'scheduled','weather_flag'=>'clear']],
            'C366'=>['machines'=>['status'=>'active'],'bookings'=>['status'=>'scheduled','planned_hectares_x100'=>100,'scheduled_start_date'=>$day,'scheduled_end_date'=>$day]],
            'C374'=>['rooms'=>['status'=>'available'],'cleaning'=>['scheduled_date'=>$day,'due_by_time'=>'12:00','status'=>'ready_to_clean']],
            'C379'=>['requests'=>['status'=>'scheduled','site_id'=>'1','tree_id'=>'1'],'visits'=>['visit_date'=>$day,
                'site_id'=>'1','tree_id'=>'1','status'=>'scheduled','request_id'=>'1']],
            'C382'=>['enclosures'=>['status'=>'active','species'=>'dog','size_class'=>'medium','turnover_status'=>'awaiting_turnover'],
                'pets'=>['species'=>'dog','size_class'=>'medium'],'stays'=>['status'=>'checked_out','nights'=>2,
                'checked_out_at'=>'2090-10-01T21:00:00Z','check_in_date'=>'2090-09-30','check_out_date'=>$day]],
            'C387'=>['trips'=>['status'=>'planned','trip_date'=>$day,'vehicle_id'=>'1','shift_window'=>'morning'],
                'assignments'=>['status'=>'active','vehicle_id'=>'1']],
            'C438'=>['threads'=>['status'=>'assigned','assigned_to_user_id'=>'1','due_date'=>$day],
                'assignments'=>['is_active'=>1,'assignee_user_id'=>'1','assigned_at'=>'2090-10-01T21:00:00Z']],
        };
    }

    #[DataProvider('cases')]
    public function testPublishedShift(string $id,string $op): void
    {
        $this->peerCase($id,$op,'SUITES_ROSTER_REVIEW','workforce',[
            'confirmedRoster'=>true,'confirmedPrivate'=>true,'scheduledFor'=>self::DAY.'T09:30','scheduledEnd'=>self::DAY.'T10:30'],
            function(string $a,string $b) use ($id): callable {
                $this->populate($a,self::source($id));
                $this->populate($b,['roles'=>['status'=>'active'],'shifts'=>['role_id'=>'1','status'=>'published',
                    'start_time'=>'09:30','end_time'=>'10:30','duration_minutes'=>60,'shift_date'=>self::DAY,'break_minutes'=>0]]);
                return fn(string $target)=>$this->seed($b,"UPDATE shifts SET start_time='09:00' WHERE id=?",[$target]);
            },static function(array $facts) use ($id): void {
                self::assertArrayNotHasKey('role_ref',$facts);
                self::assertSame('Australia/Sydney',$facts[$id==='C318'?'due_at':'start_at']['zone']);
                if (isset($facts['end_at'])) self::assertSame(3600,strtotime($facts['end_at']['utc'])-strtotime($facts['start_at']['utc']));
                else self::assertSame(60,$facts['duration_min']);
            });
    }
}
