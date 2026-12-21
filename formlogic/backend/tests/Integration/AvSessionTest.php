<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\AppUserService;
use FormLogic\Services\Workspace\AvSession;
use FormLogic\Services\Workspace\RequestCatalogue;
use FormLogic\Services\Workspace\WorkspaceService;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';
require_once __DIR__.'/SyntheticGuestRows.php';

final class AvSessionTest extends TestCase
{
    use SpecialistFixture, SyntheticGuestRows;

    public static function cases(): iterable
    {
        foreach (AvSession::ROUTES as $id) yield $id=>[$id];
    }

    #[DataProvider('cases')]
    public function testOwnerChecklist(string $id): void
    {
        $env=$_ENV;
        try {
            foreach (['WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS'] as $key) $_ENV[$key]='1';
            $_ENV['WORKSPACE_CONNECTION_EPOCH']=bin2hex(random_bytes(20));
            [$a,$b]=$this->pair($id);
            $plan=RequestCatalogue::plan($id);
            foreach (['source'=>$a,'destination'=>$b] as $side=>$app) {
                $p=RequestCatalogue::pack($plan[$side]);
                $this->seed($app,"UPDATE {$p['settings']} SET setup_completed=1,{$p['site']}='Site A'");
            }
            $this->populate($a,$id==='C246'?[
                'tracks'=>['status'=>'active'],'rooms'=>['status'=>'active'],
                'sessions'=>['status'=>'published','published_at'=>'2089-12-01','session_date'=>'2090-01-03','start_time'=>'10:00',
                    'end_time'=>'11:00','start_min'=>600,'end_min'=>660,'session_format'=>'talk'],
            ]:($id==='C239'?[
                'groups'=>['status'=>'active'],'spaces'=>['status'=>'active','has_av'=>1],
                'sessions'=>['status'=>'scheduled','session_date'=>'2090-01-03','start_time'=>'10:00','end_time'=>'11:00',
                    'start_min'=>600,'end_min'=>660,'day_of_week'=>2],
            ]:[
                'screens'=>['status'=>'active'],'films'=>['status'=>'active','runtime_min'=>60],
                'screenings'=>['screening_date'=>'2090-01-03','start_time'=>'10:00','start_minute'=>600,'runtime_min'=>60,
                    'end_minute'=>660,'buffer_end_minute'=>685,'status'=>'scheduled'],
            ]));
            $this->populate($b,['rooms'=>['status'=>'operational','capacity'=>15,'default_checklist_csv'=>'Screen,Audio']]);
            $this->seed($b,'UPDATE settings SET lead_check_minutes=30');
            $host=new WorkspaceService($this->mysql,$this->native,new AppUserService($this->mysql));
            $run=fn(string $app,string $op,array $body=[])=>$host->run($app,$this->user,['operation'=>$op]+$body);
            $recipe=$run($a,'overview')['recipes'][$id];
            self::assertTrue($recipe['avSessions']);
            $base=['business'=>$run($a,'business',['label'=>'AV preparation'])['id'],'recipe'=>$id,
                'destination'=>$b,'confirmedSite'=>true,'expiresAt'=>time()+360,'zone'=>'Australia/Sydney',
                'reference'=>'1','target'=>'1','selection'=>array_intersect_key($recipe,array_flip(['fields','targetFields']))];
            $plain=$run($a,'preview',$base);
            $base['avSessions']=true;
            $preview=$run($a,'preview',$base);
            self::assertNotSame($plain['digest'],$preview['digest']);
            $link=$run($a,'activate',$base+['enrol'=>true,'confirm'=>$preview['digest']]);
            $q=['link'=>$link['id'],'revision'=>$link['revision']];
            $send=$q+['confirm'=>$preview['digest']];
            $run($a,'enable',$send);
            $run($a,'propose',$send);
            $decision=$run($b,'inspect',$q)['state']['decisionToken'];
            $this->denied('not_permitted',fn()=>$run($b,'prepare_av',$send));
            $run($b,'acknowledge',$q+['confirm'=>$decision]);
            $inspect=fn()=>$run($b,'inspect',$q)['state']['avSession'];
            $prepare=$q+['confirm'=>$inspect()['token'],'title'=>'Workshop','organiser_name'=>'LOCAL-PERSON',
                'conferencing_platform'=>'No conference','attendee_count'=>12];
            $this->denied('not_permitted',fn()=>$run($a,'prepare_av',$prepare));
            $this->denied('not_permitted',fn()=>$run($b,'prepare_hall',$prepare));
            $this->denied('av_details',fn()=>$run($b,'prepare_av',['organiser_name'=>'']+$prepare));
            $this->denied('av_capacity',fn()=>$run($b,'prepare_av',['attendee_count'=>16]+$prepare));
            $run($b,'prepare_av',$prepare);
            $draft=$inspect();
            self::assertSame('09:30',$draft['prep_check_time']);
            self::assertSame('11:00',$draft['end_time']);
            self::assertSame(['Screen','Audio'],$draft['checks']);
            $book=$q+['confirm'=>$draft['token']];
            $this->denied('not_permitted',fn()=>$run($a,'book_av',$book));
            $this->denied('invalid_field',fn()=>$run($b,'book_av',$book+['room_id'=>'other']));
            $this->seed($b,'UPDATE settings SET lead_check_minutes=45');
            $this->denied('stale_preview',fn()=>$run($b,'book_av',$book));
            $this->seed($b,'UPDATE settings SET lead_check_minutes=30');
            $receipt=$run($b,'book_av',$book);
            self::assertSame('delivered',$receipt['status']);
            self::assertSame($receipt,$run($b,'book_av',$book));
            self::assertSame('delivered',$inspect()['status']);
            $this->db->prepare("UPDATE workspace_events SET status='accepted',receipt=NULL WHERE kind='av.session' AND link_id=?")
                ->execute([$q['link']]);
            self::assertSame('recover',$inspect()['status']);
            self::assertSame($receipt,$run($b,'recover_av',$book));
            $sender=json_encode($run($a,'inspect',$q),JSON_THROW_ON_ERROR);
            foreach (['Workshop','LOCAL-PERSON','No conference','attendee_count',$receipt['receipt']] as $str)
                self::assertStringNotContainsString($str,$sender);
            $this->native->withDatabase($b,static function(PDO $db) {
                self::assertSame(1,$db->query("SELECT count(*) FROM events WHERE is_demo=0")->fetchColumn());
                self::assertSame(2,$db->query("SELECT count(*) FROM checks WHERE status='pending' AND is_demo=0")->fetchColumn());
            },true);
            $this->seed($b,"UPDATE events SET organiser_name='Other'");
            $this->denied('receipt_conflict',fn()=>$run($b,'book_av',$book));
        } finally { $_ENV=$env; }
    }
}
