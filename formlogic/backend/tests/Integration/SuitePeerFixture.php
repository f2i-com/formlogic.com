<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\AppUserService;
use FormLogic\Services\Workspace\{RequestCatalogue,WorkspaceService};
use FormLogic\Tests\Suites\SuiteConsentFixture;

require_once __DIR__.'/SpecialistFixture.php';
require_once __DIR__.'/SuiteReviewerFixture.php';

/** Two active members, a third unassigned member and an installed suite with isolated guests. */
trait SuitePeerFixture
{
    use SpecialistFixture, SuiteReviewerFixture;

    private function peerCase(string $id,string $op,string $gate,string $permission,array $consent,callable $seed,callable $check): void
    {
        $old=$_ENV;
        try {
            foreach ([$gate,'SUITES_REVIEW_INBOX','SUITES_DELIVERY','SUITES_EXTRA_LOOKUPS',
                'SUITES_PRIVATE_LOOKUPS','WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS'] as $flag) $_ENV[$flag]='1';
            $_ENV['WORKSPACE_CONNECTION_EPOCH']=bin2hex(random_bytes(20));
            [$a,$b]=$this->pair($id);
            $left=$this->design['connections'][$id]['source'];
            $right=$this->design['connections'][$id]['destination'];
            foreach ([$a=>$left,$b=>$right] as $app=>$code) {
                $pack=RequestCatalogue::pack($code);
                $this->seed($app,"UPDATE {$pack['settings']} SET setup_completed=1,{$pack['site']}='Site A'");
            }
            $invalidate=$seed($a,$b);
            $host=new WorkspaceService($this->mysql,$this->native,new AppUserService($this->mysql));
            $reviewer=$this->assign($a,$b);
            $uninvolved=$this->assign($a,$b);
            $call=fn($app,$action,$in=[])=>$host->run($app,$this->user,['operation'=>$action]+$in);
            $review=fn($action,$in)=>$host->run($b,$reviewer,['operation'=>$action]+$in);
            $recipe=$call($a,'overview')['recipes'][$id];
            $scope=$consent+['recipe'=>$id,'business'=>$call($a,'business',['label'=>'Peer review'])['id'],'destination'=>$b,
                'confirmedSite'=>true,'zone'=>'Australia/Sydney',
                'evidenceRef'=>'PUBLISHED-001','reviewerId'=>$reviewer,'expiresAt'=>time()+900,
                'selection'=>array_intersect_key($recipe,array_flip(['fields','targetFields']))];
            foreach (['reference'=>$a,'target'=>$b] as $key=>$app) {
                $choices=$call($a,'choices',['instance'=>$app]+$scope)['rows'];
                self::assertCount(1,$choices,$key);
                self::assertDoesNotMatchRegularExpression('/Private|leave reason/i',json_encode($choices));
                $scope[$key]=$choices[0]['id'];
            }
            $proof=new SuiteConsentFixture($this->mysql,$this->native,$this->pack,$this->user,$this->tmp,$a,$scope);
            $facts=[];
            $link=$proof->activate(static function(array $preview) use ($check,&$facts): void {
                $facts=$preview;
                self::assertDoesNotMatchRegularExpression('/Private|leave reason/i',json_encode($facts));
                $check($facts);
            });
            $q=['link'=>$link['id'],'revision'=>$link['revision']];
            $send=$q+['confirm'=>$link['digest']];
            $call($a,'enable',$send);
            $waiting=$review('inspect',$q)['state'];
            self::assertSame('unsent',$waiting['requestStatus']);
            self::assertSame([],$waiting['references']);
            self::assertFalse($waiting['canRespond']);
            self::assertArrayNotHasKey('evidenceRef',$waiting);
            self::assertArrayNotHasKey('financePeriod',$waiting);
            for ($i=0;$i<2;$i++) self::assertSame('review',$call($a,'propose',$send)['status']);
            $this->denied('not_permitted',fn()=>$host->run($b,$uninvolved,['operation'=>'inspect']+$q));
            $this->denied('not_permitted',fn()=>$host->run($a,$reviewer,['operation'=>'inspect']+$q));
            self::assertSame([$q['link']],array_column($review('overview',$q)['links'],'id'));
            self::assertSame([],$review('overview',['link'=>'other'])['links']);
            $owner=$call($b,'inspect',$q)['state'];
            self::assertFalse($owner['canRespond']);
            self::assertNull($owner['decisionToken']);
            $recipient=$review('inspect',$q)['state'];
            self::assertTrue($recipient['canRespond']);
            self::assertSame([$facts],$recipient['references']);
            $decision=$q+['confirm'=>$recipient['decisionToken']];
            $this->denied('manual_approval_required',fn()=>$review('acknowledge',$decision));
            $this->denied('not_permitted',fn()=>$call($b,$op,$decision));
            $decision+=$op==='decline'?['reason'=>'declined']:['manualApproval'=>true];
            $this->denied('stale_preview',fn()=>$review($op,['confirm'=>'other']+$decision));
            $stmt=$this->db->prepare("UPDATE app_users SET status=? WHERE user_id=? AND app_id=?");
            $stmt->execute(['suspended',$reviewer,$a]);
            $this->denied('reviewer_unavailable',fn()=>$review($op,$decision));
            $stmt->execute(['active',$reviewer,$a]);
            $stmt=$this->db->prepare("UPDATE workspace_grants SET revision=? WHERE link_id=? AND actor=? AND operation=?");
            $stmt->execute([2,$q['link'],$reviewer,$permission]);
            $this->denied('not_permitted',fn()=>$review($op,$decision));
            $stmt->execute([1,$q['link'],$reviewer,$permission]);
            $expected=$op==='decline'?'rejected':'reviewed';
            for ($i=0;$i<2;$i++) self::assertSame($expected,$review($op,$decision)['status']);
            self::assertSame($expected,$call($a,'inspect',$q)['state']['requestStatus']);
            $proof->verify($link,fn()=>$review('inspect',$q));
            $_ENV[$gate]='0';
            $this->denied('unknown_contract',fn()=>$review('inspect',$q));
            $_ENV[$gate]='1';
            $invalidate($scope['target']);
            $this->denied('mapping_changed',fn()=>$review('inspect',$q));
        } finally { $_ENV=$old; }
    }
}
