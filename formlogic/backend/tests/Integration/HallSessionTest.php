<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\AppUserService;
use FormLogic\Services\Workspace\HallSession;
use FormLogic\Services\Workspace\RequestCatalogue;
use FormLogic\Services\Workspace\WorkspaceService;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';
require_once __DIR__.'/SyntheticGuestRows.php';

final class HallSessionTest extends TestCase
{
    use SpecialistFixture, SyntheticGuestRows;

    public static function halls(): iterable
    {
        foreach (HallSession::ROUTES as $id) yield $id=>[$id];
    }

    private function fixture(string $id): array
    {
        foreach (['WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS'] as $key) $_ENV[$key]='1';
        $_ENV['WORKSPACE_CONNECTION_EPOCH']=bin2hex(random_bytes(20));
        [$a,$b]=$this->pair($id);
        $plan=RequestCatalogue::plan($id);
        foreach (['source'=>$a,'destination'=>$b] as $side=>$app) {
            $p=RequestCatalogue::pack($plan[$side]);
            $this->seed($app,"UPDATE {$p['settings']} SET setup_completed=1,{$p['site']}='Site A'");
        }
        $times=['start_time'=>'09:00','end_time'=>'10:00'];
        $booking=$times+['booking_date'=>'2090-01-03','status'=>'confirmed'];
        $this->populate($a,match($id) {
            'C102'=>['retreats'=>['status'=>'active'],'sessions'=>$times+['session_date'=>'2090-01-03','status'=>'scheduled']],
            'C223'=>['bookings'=>$booking+['start_min'=>540,'end_min'=>600]],
            'C333'=>['bookings'=>$booking+['duration_minutes'=>60]],
        });
        $this->populate($b,['spaces'=>['status'=>'active','space_code'=>'STUDIO-1'],
            'groups'=>['status'=>'active','group_code'=>'GROUP-01','contact_name'=>'PRIVATE']]);
        $host=new WorkspaceService($this->mysql,$this->native,new AppUserService($this->mysql));
        $run=fn(string $app,string $op,array $body=[])=>$host->run($app,$this->user,['operation'=>$op]+$body);
        $recipe=$run($a,'overview')['recipes'][$id];
        self::assertTrue($recipe['hallSessions']);
        $business=$run($a,'business',['label'=>'Hall session tests'])['id'];
        $base=['business'=>$business,'recipe'=>$id,'destination'=>$b,'confirmedSite'=>true,
            'expiresAt'=>time()+360,'zone'=>'Australia/Sydney','reference'=>'1','target'=>'1',
            'selection'=>array_intersect_key($recipe,array_flip(['fields','targetFields']))];
        $this->denied('invalid_field',fn()=>$run($a,'preview',$base+['hallSessions'=>'true']));
        return [$run,$a,$b,$base];
    }

    private function review(callable $run,string $a,string $b,array $base,bool $opt,bool $accept): array
    {
        $plain=$run($a,'preview',$base);
        self::assertNull($plain['hallFields']);
        $params=$base+['hallSessions'=>$opt];
        $preview=$run($a,'preview',$params);
        if ($opt) {
            self::assertSame(HallSession::FIELDS,$preview['hallFields']);
            $this->denied('stale_preview',fn()=>$run($a,'activate',$params+['enrol'=>true,'confirm'=>$plain['digest']]));
        }
        $link=$run($a,'activate',$params+['enrol'=>true,'confirm'=>$preview['digest']]);
        $q=['link'=>$link['id'],'revision'=>$link['revision']];
        $send=$q+['confirm'=>$preview['digest']];
        $run($a,'enable',$send);
        $run($a,'propose',$send);
        $decision=$run($b,'inspect',$q)['state']['decisionToken'];
        $this->denied('not_permitted',fn()=>$run($b,'book_hall',$q+['confirm'=>$decision]));
        $run($b,$accept?'acknowledge':'decline',$q+['confirm'=>$decision,'reason'=>'declined']);
        return $q;
    }

    private function bookings(string $app): array
    {
        return $this->native->withDatabase($app,static fn(PDO $db)=>$db->query(
            'SELECT id,title,session_date,start_time,end_time,space_id,group_id,status FROM sessions WHERE is_demo=0'
        )->fetchAll(PDO::FETCH_ASSOC),true);
    }

    public static function blocked(): iterable
    {
        foreach (['opt-out','rejected','paused','revoked','grant','stale'] as $case) yield $case=>[$case];
    }

    #[DataProvider('blocked')]
    public function testNoAuthority(string $case): void
    {
        $env=$_ENV;
        try {
            [$run,$a,$b,$base]=$this->fixture('C102');
            $q=$this->review($run,$a,$b,$base,$case!=='opt-out',$case!=='rejected');
            $state=$run($b,'inspect',$q)['state'];
            $prepare=$q+['confirm'=>$state['hallSession']['token']??'missing','groupCode'=>'GROUP-01','title'=>'Private'];
            if ($case==='opt-out' || $case==='rejected') {
                self::assertArrayNotHasKey('hallSession',$state);
                $this->denied('not_permitted',fn()=>$run($b,'prepare_hall',$prepare));
            } else {
                $run($b,'prepare_hall',$prepare);
                $book=$q+['confirm'=>$run($b,'inspect',$q)['state']['hallSession']['token']];
                if ($case==='grant') {
                    $this->db->prepare("DELETE FROM workspace_grants WHERE link_id=? AND operation='hall_book'")->execute([$q['link']]);
                    $this->denied('not_permitted',fn()=>$run($b,'book_hall',$book));
                } elseif ($case==='stale') {
                    $this->seed($a,"UPDATE sessions SET session_date='2090-01-04'");
                    $this->denied('stale_preview',fn()=>$run($b,'book_hall',$book));
                } else {
                    $run($b,$case==='paused'?'pause':'revoke',$q);
                    $this->denied('stale_revision',fn()=>$run($b,'book_hall',$book));
                    $this->denied('already_reviewed',fn()=>$run($a,'preview',$base+['hallSessions'=>true]));
                    $status=$this->db->prepare("SELECT status FROM workspace_events WHERE link_id=? AND kind='hall.session'");
                    $status->execute([$q['link']]);
                    self::assertSame('held',$status->fetchColumn());
                }
            }
            self::assertSame([],$this->bookings($b));
        } finally { $_ENV=$env; }
    }

    #[DataProvider('halls')]
    public function testApprovedOneOffBooking(string $id): void
    {
        $env=$_ENV;
        try {
            [$run,$a,$b,$base]=$this->fixture($id);
            $q=$this->review($run,$a,$b,$base,true,true);
            $inspect=fn()=>$run($b,'inspect',$q)['state']['hallSession'];
            $state=$inspect();
            self::assertSame('ready',$state['status']);
            self::assertSame('2090-01-03',$state['session_date']);
            self::assertSame('09:00',$state['start_time']);
            $prepare=$q+['confirm'=>$state['token'],'groupCode'=>'GROUP-01','title'=>'Workshop / Coffee'];
            $this->denied('hall_title',fn()=>$run($b,'prepare_hall',['title'=>'Workshop / Café']+$prepare));
            $this->denied('not_permitted',fn()=>$run($a,'prepare_hall',$prepare));
            $this->denied('hall_group',fn()=>$run($b,'prepare_hall',['groupCode'=>'MISSING']+$prepare));
            $this->denied('invalid_field',fn()=>$run($b,'prepare_hall',$prepare+['space_id'=>'other']));
            self::assertSame('accepted',$run($b,'prepare_hall',$prepare)['status']);
            self::assertSame('accepted',$run($b,'prepare_hall',$prepare)['status']);
            self::assertSame([],$this->bookings($b));
            $this->denied('stale_preview',fn()=>$run($b,'prepare_hall',['title'=>'Other']+$prepare));
            $prepared=$inspect();
            self::assertSame('accepted',$prepared['status']);
            self::assertStringNotContainsString('PRIVATE',json_encode($prepared,JSON_THROW_ON_ERROR));
            $book=$q+['confirm'=>$prepared['token']];
            $this->denied('stale_preview',fn()=>$run($b,'book_hall',$q+['confirm'=>$state['token']]));
            $this->denied('not_permitted',fn()=>$run($a,'book_hall',$book));
            $this->denied('invalid_field',fn()=>$run($b,'book_hall',$book+['start_time'=>'10:00']));
            $this->denied('receipt_conflict',fn()=>$run($b,'recover_hall',$book));
            $this->seed($b,"UPDATE groups SET version=2");
            $this->denied('stale_preview',fn()=>$run($b,'book_hall',$book));
            $this->seed($b,"UPDATE groups SET version=1");
            $this->populate($b,['closures'=>['space_id'=>null,'closure_date'=>'2090-01-03','start_min'=>540,'end_min'=>600,
                'start_time'=>'09:00','end_time'=>'10:00','status'=>'active']]);
            $this->denied('space_unavailable',fn()=>$run($b,'book_hall',$book));
            $this->seed($b,"UPDATE closures SET start_min=600,end_min=660,start_time='10:00',end_time='11:00'");
            $_ENV['WORKSPACE_EVENTS']='0';
            $this->denied('events_disabled',fn()=>$run($b,'book_hall',$book));
            $_ENV['WORKSPACE_EVENTS']='1';
            $receipt=$run($b,'book_hall',$book);
            self::assertSame('delivered',$receipt['status']);
            self::assertSame($receipt,$run($b,'book_hall',$book));
            self::assertSame('delivered',$inspect()['status']);
            $expected=[['id'=>$receipt['receipt'],'title'=>'Workshop / Coffee','session_date'=>'2090-01-03','start_time'=>'09:00',
                'end_time'=>'10:00','space_id'=>'1','group_id'=>'1','status'=>'scheduled']];
            self::assertSame($expected,$this->bookings($b));
            $sender=json_encode($run($a,'inspect',$q),JSON_THROW_ON_ERROR);
            foreach (['GROUP-01','Workshop','PRIVATE',$receipt['receipt']] as $private) self::assertStringNotContainsString($private,$sender);
            // Guest committed. Simulate host transaction losing its acknowledgement before commit.
            $this->db->prepare("UPDATE workspace_events SET status='accepted',receipt=NULL WHERE kind='hall.session' AND link_id=?")
                ->execute([$q['link']]);
            self::assertSame('recover',$inspect()['status']);
            self::assertSame($receipt,$run($b,'recover_hall',$book));
            self::assertSame($expected,$this->bookings($b));
            $this->seed($b,"UPDATE sessions SET title='Altered locally'");
            $this->denied('receipt_conflict',fn()=>$run($b,'book_hall',$book));
            self::assertCount(1,$this->bookings($b));
        } finally { $_ENV=$env; }
    }
}
