<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\AppUserService;
use FormLogic\Services\Workspace\{MembershipInbox,RequestCatalogue,WorkspaceService};
use FormLogic\Tests\Suites\SuiteConsentFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';

final class SuiteMembershipTest extends TestCase
{
    use SpecialistFixture;

    public static function cases(): iterable
    {
        foreach (MembershipInbox::PLANS as $id=>$_) {
            foreach (['acknowledge','decline'] as $op) yield "$id-$op"=>[$id,$op];
        }
    }

    private function add(string $app, string $table, array $values): void
    {
        $values += ['created_at'=>'2030-01-01T00:00:00Z'];
        if (!in_array($table, ['freezes','returns','renewal_coverages'], true)) {
            $values += ['updated_at'=>'2030-01-01T00:00:00Z'];
        }
        $columns = implode(',', array_keys($values));
        $params = implode(',', array_fill(0, count($values), '?'));
        $this->seed($app, "INSERT INTO $table ($columns) VALUES ($params)", array_values($values));
    }

    private function records(string $a,string $b,string $id): void
    {
        $this->add($a, 'plans', ['id'=>'plan','plan_code'=>'P','name'=>'Private','plan_type'=>'family']);
        $this->add($a, 'households', ['id'=>'family','household_code'=>'H','household_name'=>'Private','plan_id'=>'plan']);
        $this->add($a, 'members', ['id'=>'ref-01','member_code'=>'M','full_name'=>'Private','household_id'=>'family',
            'member_role'=>'dependant','plan_id'=>'plan','email'=>'private@example.test']);
        $this->add($a, 'membership_seasons', ['id'=>'season','season_code'=>'S','name'=>'Private','start_date'=>'2000-01-01',
            'end_date'=>'2100-01-01','renewal_due_date'=>'2000-01-01','grace_end_date'=>'2000-01-05']);
        $this->add($a, 'renewals', ['id'=>'renewal','renewal_code'=>'R','season_id'=>'season','billing_scope'=>'household',
            'household_id'=>'family','plan_id'=>'plan','renewed_date'=>'2000-01-01','status'=>'active']);
        $this->add($a, 'renewal_coverages', ['id'=>'cov','renewal_id'=>'renewal','season_id'=>'season','member_id'=>'ref-01',
            'member_role_snapshot'=>'dependant','household_id'=>'family','coverage_start_date'=>'2000-01-01','coverage_end_date'=>'2100-01-01']);
        switch ($id) {
            case 'C232':
                $this->add($b, 'teams', ['id'=>'team','team_code'=>'T','name'=>'Private']);
                $this->add($b, 'players', ['id'=>'dest-01','player_code'=>'P','team_id'=>'team','display_name'=>'Private']);
                break;
            case 'C310':
                $this->add($b, 'households', ['id'=>1,'member_number'=>'QAH','family_name'=>'Private','primary_contact_name'=>'Private']);
                break;
            case 'C410':
                $this->add($b, 'anglers', ['id'=>'dest-01','angler_code'=>'A','full_name'=>'Private']);
                break;
            case 'C411':
                $this->add($b, 'players', ['id'=>'dest-01','player_code'=>'P','display_name'=>'Private']);
                break;
            case 'C414':
                $this->add($b, 'members', ['id'=>'dest-01','member_code'=>'M','full_name'=>'Private']);
                break;
        }
    }

    #[DataProvider('cases')]
    public function testReview(string $id,string $op): void
    {
        if (!SuiteConsentFixture::requested()) self::markTestSkipped('Run the isolated suite inbox check.');
        $old=$_ENV;
        try {
            foreach (['SUITES_REVIEW_INBOX','SUITES_DELIVERY','SUITES_EXTRA_LOOKUPS','SUITES_PRIVATE_LOOKUPS','WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS'] as $flag) $_ENV[$flag]='1';
            $_ENV['WORKSPACE_CONNECTION_EPOCH']=bin2hex(random_bytes(20));
            [$a,$b]=$this->pair($id);
            foreach ([$a=>'FL-181',$b=>MembershipInbox::PLANS[$id][0]] as $app=>$family) {
                $p=RequestCatalogue::pack($family);
                $this->seed($app,"UPDATE {$p['settings']} SET setup_completed=1,{$p['site']}='Site A'");
            }
            $this->records($a,$b,$id);
            $host=new WorkspaceService($this->mysql,$this->native,new AppUserService($this->mysql));
            $call=fn($app,$op,$in=[])=>$host->run($app,$this->user,['operation'=>$op]+$in);
            $recipe=$call($a,'overview')['recipes'][$id];
            $base=['recipe'=>$id,'business'=>$call($a,'business',['label'=>'Membership tests'])['id'],'destination'=>$b,
                'confirmedSite'=>true,'zone'=>'Australia/Sydney','confirmedPrivate'=>true,'evidenceRef'=>'OK-01',
                'expiresAt'=>time()+300,
                'selection'=>array_intersect_key($recipe,array_flip(['fields','targetFields']))];
            foreach (['reference'=>$a,'target'=>$b] as $key=>$app) {
                $rows=$call($a,'choices',['instance'=>$app]+$base)['rows'];
                self::assertCount(1,$rows,$id.' '.$key);
                self::assertStringNotContainsString('Private',json_encode($rows));
                $base[$key]=$rows[0]['id'];
            }
            $this->denied('suite_review_required',fn()=>$call($a,'preview',$base));
            $proof=new SuiteConsentFixture($this->mysql,$this->native,$this->pack,$this->user,$this->tmp,$a,$base);
            $link=$proof->activate(static function(array $facts) use ($recipe,$id) {
                self::assertSame($recipe['fields'],array_keys($facts));
                self::assertStringNotContainsString('Private',json_encode($facts));
                foreach ($facts as $key=>$value) if (str_ends_with($key,'_ref')) self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D',$value);
                self::assertTrue($facts['active_flag']);
                self::assertStringNotContainsString('ref-01',json_encode($facts));
            });
            $q=['link'=>$link['id'],'revision'=>$link['revision']];
            $send=$q+['confirm'=>$link['digest']];
            $call($a,'enable',$send);
            for ($i=0;$i<2;$i++) self::assertSame('review',$call($a,'propose',$send)['status']);
            $review=$call($b,'inspect',$q)['state'];
            self::assertCount(1,$review['references']);
            $decision=$q+['confirm'=>$review['decisionToken']];
            $status='reviewed';
            if ($op==='decline') {
                $decision['reason']='declined';
                $status='rejected';
            }
            $this->denied('stale_preview',fn()=>$call($b,$op,['confirm'=>'stale']+$decision));
            for ($i=0;$i<2;$i++) self::assertSame($status,$call($b,$op,$decision)['status']);
            self::assertSame($status,$call($a,'inspect',$q)['state']['requestStatus']);
            $proof->verify($link,fn()=>$call($a,'inspect',$q));
            $_ENV['SUITES_PRIVATE_LOOKUPS']='0';
            $this->denied('unknown_contract',fn()=>$call($a,'inspect',$q));
            $_ENV['SUITES_PRIVATE_LOOKUPS']='1';
            $this->seed($a,"UPDATE renewal_coverages SET status='cancelled'");
            $this->denied('mapping_changed',fn()=>$call($b,'inspect',$q));
        } finally { $_ENV=$old; }
    }
}
