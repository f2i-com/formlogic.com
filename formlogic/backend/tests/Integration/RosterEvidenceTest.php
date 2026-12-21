<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\RosterEvidence;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';
require_once __DIR__.'/SyntheticGuestRows.php';
require_once __DIR__.'/ReviewDecisions.php';

final class RosterEvidenceTest extends TestCase
{
    use SpecialistFixture, SyntheticGuestRows, ReviewDecisions;

    public static function cases(): iterable
    {
        $time=['start_time'=>'09:00','end_time'=>'10:00'];
        $minutes=['start_min'=>540,'end_min'=>600];
        $cases=[
            'C024'=>['services'=>['estimated_minutes'=>60],'cycles'=>['status'=>'active'],
                'stops'=>['cycle_id'=>'1','scheduled_date'=>'2026-10-06','status'=>'scheduled']],
            'C204'=>['events'=>['status'=>'confirmed'],'sessions'=>$minutes+['status'=>'scheduled','duration_min'=>60]],
            'C217'=>['sessions'=>$time+$minutes+['status'=>'locked'],'duties'=>$time+$minutes+['room_id'=>'1','status'=>'assigned']],
            'C245'=>['editions'=>['status'=>'issued'],'calls'=>['edition_id'=>'1','call_time'=>'09:00',
                'duration_min'=>60,'status'=>'scheduled','ack_status'=>'acknowledged']],
            'C284'=>['requests'=>$time,'offers'=>['status'=>'accepted'],'placements'=>$time+['offer_id'=>'1','status'=>'confirmed','shift_minutes'=>60]],
            'C420'=>['enquiries'=>$minutes,'bookings'=>$minutes+['setup_mins'=>15,'packdown_mins'=>15,'status'=>'confirmed','confirmed_at'=>'2026-09-01']],
            'C423'=>['sessions'=>$time+$minutes+['duration_min'=>60,'status'=>'booked']],
            'C441'=>['meetings'=>['status'=>'scheduled','scheduled_time'=>'09:00','duration_mins'=>60]],
        ];
        foreach ($cases as $id=>$rows) yield $id=>[$id,$rows];
        foreach (['C030','C215','C318','C325','C329','C366','C374','C379','C382','C387','C438'] as $id) yield $id=>[$id,[]];
    }

    #[DataProvider('cases')]
    public function testPublishedSchedule(string $id,array $rows): void
    {
        [$a,$b,$c]=$this->pair($id);
        $c+=['record'=>'1','version'=>1,'mapped_record'=>'1','mapped_version'=>1,
            'local'=>['role_ref'=>['value'=>'1','authority'=>$b,'revision'=>1]],'local_revisions'=>['role_ref'=>1]];
        $reader=new RosterEvidence($this->native);
        $read=static fn(array $args)=>$reader->read($id,'propose',$args,$args['permitted_fields']);
        if (!$rows) {
            $this->denied('schedule_unavailable',fn()=>$read($c));
            return;
        }
        $this->populate($b,['roles'=>['status'=>'active']]);
        $this->populate($a,$rows);
        foreach ($c['permitted_fields'] as $key) {
            if (str_ends_with($key,'_ref') && $key!=='role_ref') $this->bind($c,$key,$key.':1');
        }
        $this->denied('not_permitted',fn()=>$read(['published'=>false]+$c));
        $this->denied('not_permitted',fn()=>$read(['release_confirmed'=>false]+$c));
        $this->denied('missing_mapping',fn()=>$read(['mapped_record'=>'other']+$c));
        $out=$read($c);
        $this->decisions($reader,$id,$c,$out);
        self::assertSame(array_values(array_diff($c['permitted_fields'],['role_ref'])),array_keys($out));
        if ($id==='C024') self::assertSame(60,$out['duration_min']);
        else self::assertSame($id==='C420'?5400:3600,strtotime($out['end_at']['utc'])-strtotime($out['start_at']['utc']));
        $this->seed($b,"UPDATE roles SET version=version+1 WHERE id='1'");
        $this->denied('missing_mapping',fn()=>$read($c));
        self::assertSame(0,$this->native->withDatabase($b,static fn(PDO $db)=>(int)$db->query('SELECT COUNT(*) FROM shifts')->fetchColumn(),true));
    }
}
