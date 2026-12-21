<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\AppUserService;
use FormLogic\Services\Workspace\{DutyReview,RequestCatalogue,WorkspaceService};
use FormLogic\Tests\Suites\SuiteConsentFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';

final class SuiteDutyTest extends TestCase
{
    use SpecialistFixture;

    public static function cases(): iterable
    {
        foreach (DutyReview::PLANS as $id=>$_) yield $id=>[$id];
    }

    private function records(string $a,string $id): void
    {
        $rows=match ($id) {
            'C224'=>[
                "competitions(id,competition_code,name,comp_date,status) VALUES('e','G','PRIVATE','2030-04-18','open')",
                "players(id,player_code,full_name) VALUES('p','P','PRIVATE')",
                "tee_groups(id,group_code,competition_id,tee_time,tee_min) VALUES('g','G','e','18:30',1110)",
                "starts(id,start_code,competition_id,tee_group_id,player_id) VALUES('t','T','e','g','p')"],
            'C227'=>[
                "events(id,event_code,name,event_date,distance_m,status) VALUES('e','E','PRIVATE','2030-04-18',5000,'open')",
                "waves(id,event_id,wave_code,name,gun_start_time,gun_start_sec) VALUES('w','e','W','PRIVATE','18:30:00',66600)"],
            'C230'=>["events(id,event_code,title,start_date,end_date,status) VALUES('e','E','PRIVATE','2030-04-18','2030-04-19','active')"],
            'C236'=>[
                "committees(id,committee_code,name) VALUES('c','C','PRIVATE')",
                "meetings(id,meeting_code,committee_id,title,meeting_date,status) VALUES('m','M','c','PRIVATE','2030-04-17','minutes_approved')",
                "actions(id,action_code,committee_id,origin_meeting_id,title,due_date) VALUES('a','A','c','m','PRIVATE','2030-04-20')"],
            'C237'=>[
                "periods(id,period_code,name,start_date,end_date) VALUES('p','P','PRIVATE','2030-04-01','2030-04-30')",
                "members(id,member_code,full_name) VALUES('m','M','PRIVATE')",
                "plots(id,plot_code,name) VALUES('l','L','PRIVATE')",
                "duties(id,duty_code,period_id,member_id,plot_id,title,scheduled_date,duration_mins) VALUES('d','D','p','m','l','PRIVATE','2030-04-18',60)"],
            'C405'=>[
                "sessions(id,session_code,title,session_date) VALUES('s','S','PRIVATE','2030-04-18')",
                "rounds(id,round_code,session_id,round_number,court_count,active_player_count,playing_count) VALUES('r','R','s',1,1,4,4)"],
            'C409'=>[
                "walls(id,wall_code,name) VALUES('w','W','PRIVATE')",
                "sections(id,section_code,wall_id,name) VALUES('s','S','w','PRIVATE')",
                "routes(id,route_code,wall_id,section_id,name,intended_grade,set_date) VALUES('t','T','w','s','PRIVATE','V2','2030-03-10')",
                "resets(id,reset_code,wall_id,section_id,title,scheduled_date) VALUES('r','R','w','s','PRIVATE','2030-04-18')"],
        };
        foreach ($rows as $row) {
            $this->seed($a,'INSERT INTO '.substr(str_replace(') VALUES(', ",created_at,updated_at) VALUES(", $row),0,-1).",'t','t')");
        }
    }

    #[DataProvider('cases')]
    public function testReview(string $id): void
    {
        if (!SuiteConsentFixture::requested()) self::markTestSkipped('Run the isolated suite inbox check.');
        $old=$_ENV;
        try {
            foreach (['SUITES_REVIEW_INBOX','SUITES_DELIVERY','WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS'] as $flag) $_ENV[$flag]='1';
            $_ENV['WORKSPACE_CONNECTION_EPOCH']=bin2hex(random_bytes(20));
            [$a,$b]=$this->pair($id);
            $p=RequestCatalogue::pack(DutyReview::PLANS[$id][0]);
            $this->seed($a,"UPDATE {$p['settings']} SET setup_completed=1,{$p['site']}='Site A'");
            $this->seed($b,"UPDATE settings SET setup_completed=1,primary_hub_name='Site A'");
            $this->records($a,$id);
            $this->seed($b,"INSERT INTO sites(id,site_code,name,created_at,updated_at) VALUES('s','S','PRIVATE','t','t')");
            $this->seed($b,"INSERT INTO skills(id,skill_code,name,created_at,updated_at) VALUES('k','Marshal','PRIVATE','t','t')");
            foreach (['2030-04-18','2030-05-01'] as $i=>$day) $this->seed($b,"INSERT INTO shifts
                (id,shift_code,site_id,title,required_skill_id,shift_date,start_time,end_time,start_min,end_min,created_at,updated_at)
                VALUES(?,?,'s','PRIVATE','k',?,'18:10','19:10',1090,1150,'t','t')",['local'.$i,'SHIFT'.$i,$day]);
            $host=new WorkspaceService($this->mysql,$this->native,new AppUserService($this->mysql));
            $call=fn($app,$op,$in=[])=>$host->run($app,$this->user,['operation'=>$op]+$in);
            $recipe=$call($a,'overview')['recipes'][$id];
            $base=['recipe'=>$id,'business'=>$call($a,'business',['label'=>'Duty tests'])['id'],'destination'=>$b,
                'confirmedSite'=>true,'zone'=>'Australia/Sydney','confirmedDuty'=>true,'expiresAt'=>time()+300,
                'selection'=>array_intersect_key($recipe,array_flip(['fields','targetFields']))];
            foreach (['reference'=>$a,'target'=>$b] as $key=>$app) {
                $rows=$call($a,'choices',['instance'=>$app]+$base)['rows'];
                self::assertCount(1,$rows,$id.' '.$key);
                self::assertStringNotContainsString('PRIVATE',json_encode($rows));
                $base[$key]=$rows[0]['id'];
            }
            self::assertSame('local0',$base['target']);
            $this->denied('suite_review_required',fn()=>$call($a,'preview',$base));
            $proof=new SuiteConsentFixture($this->mysql,$this->native,$this->pack,$this->user,$this->tmp,$a,$base);
            $link=$proof->activate(static function(array $facts) use ($recipe,$id) {
                self::assertSame($recipe['fields'],array_keys($facts));
                self::assertStringNotContainsString('PRIVATE',json_encode($facts));
                foreach ($facts as $key=>$value) if (str_ends_with($key,'_ref')) self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D',$value);
                if ($id==='C236') self::assertSame(['2030-04-18',60],[$facts['shift_date'],$facts['duration_min']]);
                else self::assertNotSame($facts['start_at'],$facts['end_at']);
            });
            $q=['link'=>$link['id'],'revision'=>$link['revision']];
            $send=$q+['confirm'=>$link['digest']];
            $call($a,'enable',$send);
            for ($i=0;$i<2;$i++) self::assertSame('review',$call($a,'propose',$send)['status']);
            $review=$call($b,'inspect',$q)['state'];
            self::assertCount(1,$review['references']);
            $accept=$q+['confirm'=>$review['decisionToken']];
            for ($i=0;$i<2;$i++) self::assertSame('reviewed',$call($b,'acknowledge',$accept)['status']);
            self::assertSame('reviewed',$call($a,'inspect',$q)['state']['requestStatus']);
            self::assertSame([2,0],$this->native->withDatabase($b,static fn($db)=>$db->query(
                'SELECT (SELECT count(*) FROM shifts),(SELECT count(*) FROM assignments)')->fetch(\PDO::FETCH_NUM),true));
            $proof->verify($link,fn()=>$call($a,'inspect',$q));
            $this->seed($b,"UPDATE shifts SET status='cancelled' WHERE id='local0'");
            $this->denied('mapping_changed',fn()=>$call($b,'inspect',$q));
        } finally { $_ENV=$old; }
    }
}
