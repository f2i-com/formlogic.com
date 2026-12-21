<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\SessionEvidence;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';
require_once __DIR__.'/RequestWizardChecks.php';
require_once __DIR__.'/SyntheticGuestRows.php';
require_once __DIR__.'/ReviewDecisions.php';

final class SessionEvidenceTest extends TestCase
{
    use RequestWizardChecks, SpecialistFixture, SyntheticGuestRows, ReviewDecisions;

    public static function cases(): iterable
    {
        $time=['start_time'=>'09:00','end_time'=>'10:00'];
        $cases=[
            'C102'=>['retreats'=>['status'=>'active'],'sessions'=>$time+['status'=>'scheduled']],
            'C212'=>['rehearsals'=>$time+['class_id'=>'1','status'=>'scheduled']],
            'C216'=>['trips'=>['depart_time'=>'09:00','return_time'=>'10:00','status'=>'locked'],
                'buses'=>['capacity'=>32,'status'=>'active']],
            'C223'=>['bookings'=>$time+['start_min'=>540,'end_min'=>600,'status'=>'confirmed']],
            'C333'=>['bookings'=>$time+['duration_minutes'=>60,'status'=>'confirmed']],
            'C339'=>['departures'=>$time+['status'=>'scheduled']],
        ];
        foreach ($cases as $id=>$rows) yield $id=>[$id,$rows];
        foreach (['C026','C083','C189','C195','C213','C224','C227','C230','C236','C237','C383','C388','C389',
            'C402','C405','C406','C409','C416'] as $id) yield $id=>[$id,[]];
    }

    #[DataProvider('cases')]
    public function testSession(string $id,array $rows): void
    {
        [$a,$b,$c]=$this->pair($id);
        $key=$id==='C339'?'role_ref':'space_ref';
        $c+=['record'=>'1','version'=>1,'mapped_record'=>'1','mapped_version'=>1,'trip_version'=>1,'aggregates_safe'=>true,'destination_zone'=>$c['zone'],
            'local'=>[$key=>['value'=>'1','authority'=>$b,'revision'=>1]],'local_revisions'=>[$key=>1]];
        $reader=new SessionEvidence($this->native);
        $read=static fn(array $args)=>$reader->read($id,'propose',$args,$args['permitted_fields']);
        if (!$rows) {
            $this->denied('session_unavailable',fn()=>$read($c));
            return;
        }
        $this->populate($a,$rows);
        if ($id==='C339') $this->populate($b,['skills'=>['category'=>'role','status'=>'active']]);
        elseif ($id!=='C216') $this->populate($b,['spaces'=>['status'=>'active']]);
        foreach ($c['permitted_fields'] as $field) {
            if (str_ends_with($field,'_ref') && $field!==$key) $this->bind($c,$field,$field.':1');
        }
        $this->denied('not_permitted',fn()=>$read(['grants_current'=>false]+$c));
        $this->denied('missing_mapping',fn()=>$read(['mapped_record'=>'other']+$c));
        $this->denied('stale_record',fn()=>$read(['version'=>2,'mapped_version'=>2]+$c));
        $out=$read($c);
        $this->wizardChecks($id,$a,$b,$out);
        $this->decisions($reader,$id,$c,$out);
        self::assertSame(array_values(array_diff($c['permitted_fields'],[$key])),array_keys($out));
        self::assertSame(3600,strtotime($out['end_at']['utc'])-strtotime($out['start_at']['utc']));
        if ($id==='C216') {
            self::assertSame(32,$out['seat_count']);
            $this->denied('not_permitted',fn()=>$read(['aggregates_safe'=>false]+$c));
            $this->denied('stale_record',fn()=>$read(['trip_version'=>2]+$c));
        } elseif ($id==='C339') {
            $this->seed($b,"UPDATE skills SET status='archived'");
            $this->denied('missing_mapping',fn()=>$read($c));
        } else {
            $this->populate($b,['closures'=>['space_id'=>null,'closure_date'=>'2026-10-01','start_min'=>540,'end_min'=>600,
                'start_time'=>'09:00','end_time'=>'10:00','status'=>'active']]);
            $this->denied('space_unavailable',fn()=>$read($c));
            $this->seed($b,"UPDATE closures SET start_min=600,end_min=660,start_time='10:00',end_time='11:00'");
            self::assertSame($out,$read($c));
        }
    }
}
