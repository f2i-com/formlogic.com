<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\AppUserService;
use FormLogic\Tests\Suites\SuiteConsentFixture;
use FormLogic\Services\Workspace\RequestCatalogue;
use FormLogic\Services\Workspace\WorkspaceService;

/** Exercise the same commands used by the installed SoftN shell on both sides. */
trait RequestWizardChecks
{
    private function verifyLinkPages(string $a,string $b,string $link,callable $run): void
    {
        // A batch approved in one second must page stably, including older paused links.
        $clone=$this->db->prepare("INSERT INTO workspace_links
            (id,business_id,source_id,destination_id,recipe,binding_key,contract_version,revision,status,approved_by,
              approved_at,digest,policy_json)
            SELECT ?,business_id,source_id,destination_id,recipe,?,contract_version,revision,status,approved_by,
              approved_at,digest,policy_json FROM workspace_links WHERE id=?");
        $grant=$this->db->prepare("INSERT INTO workspace_grants
            (link_id,actor,operation,fields_json,site,revision)
            SELECT ?,actor,operation,fields_json,site,revision FROM workspace_grants WHERE link_id=? AND operation='read'");
        for ($i=0;$i<102;++$i) {
            $clone->execute(['older-'.$i,hash('sha256','archive-'.$i),$link]);
            $grant->execute(['older-'.$i,$link]);
        }
        $page=$run($a,'overview');
        $ids=array_column($page['links'],'id');
        self::assertCount(50,$ids);
        $this->denied('invalid_cursor',fn()=>$run($b,'link_page',['cursor'=>$page['linksNext']]));
        while ($page['linksNext']!==null) {
            self::assertLessThan(103,count($ids));
            $page=$run($a,'link_page',['cursor'=>$page['linksNext']]);
            array_push($ids,...array_column($page['links'],'id'));
        }
        self::assertCount(103,$ids);
        self::assertCount(103,array_unique($ids));
    }

    private function wizardChecks(string $id,string $a,string $b,array $expected): void
    {
        if (!RequestCatalogue::supports($id)) return;
        $env=$_ENV;
        try {
            foreach (['WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS'] as $key) $_ENV[$key]='1';
            $_ENV['WORKSPACE_CONNECTION_EPOCH']=bin2hex(random_bytes(20));
            $plan=RequestCatalogue::plan($id);
            foreach (['source'=>$a,'destination'=>$b] as $side=>$app) {
                $p=RequestCatalogue::pack($plan[$side]);
                $this->seed($app,"UPDATE {$p['settings']} SET setup_completed=1,{$p['site']}='Site A'");
            }
            $host=new WorkspaceService($this->mysql,$this->native,new AppUserService($this->mysql));
            $run=fn(string $app,string $op,array $body=[])=>$host->run($app,$this->user,['operation'=>$op]+$body);
            $recipe=$run($a,'overview')['recipes'][$id];
            $business=$run($a,'business',['label'=>'Request tests'])['id'];
            $base=['business'=>$business,'recipe'=>$id,'destination'=>$b,'confirmedSite'=>true,'zone'=>'Australia/Sydney',
                'selection'=>array_intersect_key($recipe,array_flip(['fields','targetFields']))];
            if (in_array($id,['C085','C228'],true)) $base['scheduledFor']='2090-01-03T09:00';
            if (in_array($id,['C254','C256','C261','C428'],true)) $base['scheduledFor']='2026-03-20T09:00';
            if ($id==='C337') $base['priority']='high';
            foreach (['reference'=>$a,'target'=>$b] as $key=>$app) {
                $choices=$run($a,'choices',$base+['instance'=>$app])['rows'];
                self::assertNotEmpty($choices,$key);
                $base[$key]=$choices[0]['id'];
            }
            if (in_array($id,['C099','C117','C120','C175','C314','C346'],true)) {
                $this->denied('missing_mapping',fn()=>$run($a,'preview',$base));
                $base['materialMatch']=true;
            }
            $this->denied('expiry_and_zone_required',fn()=>$run($a,'preview',$base));
            $base['expiresAt']=time()+300;
            $preview=$run($a,'preview',$base);
            self::assertSame(array_keys($expected),array_keys($preview['reviewFields']));
            foreach ($expected as $field=>$value) {
                if (!str_ends_with($field,'_ref')) self::assertSame($value,$preview['reviewFields'][$field]);
            }
            $this->denied('stale_preview',fn()=>$run($a,'activate',$base+['enrol'=>true,'confirm'=>'wrong']));
            $proof = null;
            if (SuiteConsentFixture::requested() && \FormLogic\Services\Suites\SuiteCatalogue::route($id)['workflow']==='review') {
                $proof=new SuiteConsentFixture($this->mysql,$this->native,$this->pack,$this->user,$this->tmp,$a,$base);
                $link=$proof->activate($preview['reviewFields']);
                $preview['digest']=$link['digest'];
            } else {
                $link=$run($a,'activate',$base+['enrol'=>true,'confirm'=>$preview['digest']]);
            }
            $q=['link'=>$link['id'],'revision'=>$link['revision']];
            $send=$q+['confirm'=>$preview['digest']];
            self::assertSame([],$run($b,'inspect',$q)['state']['references']);
            $this->denied('events_disabled',fn()=>$run($a,'propose',$send));
            $run($a,'enable',$send);
            self::assertTrue($run($a,'inspect',$q)['canPropose']);
            $this->denied('not_permitted',fn()=>$run($b,'propose',$send));
            self::assertSame('review',$run($a,'propose',$send)['status']);
            self::assertSame('review',$run($a,'propose',$send)['status']);
            $review=$run($b,'inspect',$q)['state'];
            self::assertTrue($review['canRespond']);
            self::assertSame([$preview['reviewFields']],$review['references']);
            self::assertStringNotContainsString('PRIVATE',json_encode($review,JSON_THROW_ON_ERROR));
            $this->denied('stale_preview',fn()=>$run($b,'acknowledge',$send));
            $accept=$q+['confirm'=>$review['decisionToken']];
            $this->denied('not_permitted',fn()=>$run($a,'acknowledge',$accept));
            $this->denied('reason_required',fn()=>$run($b,'decline',$accept+['reason'=>'free text']));
            $decline=(int)substr($id,1)%3===0;
            $action=$decline?'decline':'acknowledge';
            $status=$decline?'rejected':'reviewed';
            if ($decline) $accept['reason']='declined';
            self::assertSame($status,$run($b,$action,$accept)['status']);
            self::assertSame($status,$run($b,$action,$accept)['status']);
            self::assertSame($status,$run($a,'inspect',$q)['state']['requestStatus']);
            self::assertFalse($run($b,'inspect',$q)['state']['canRespond']);
            $events=$this->db->prepare('SELECT payload_json FROM workspace_events WHERE link_id=?');
            $events->execute([$q['link']]);
            $payload=$events->fetchAll(\PDO::FETCH_COLUMN);
            self::assertCount(1,$payload);
            self::assertSame(['digest','grant'],array_keys(json_decode($payload[0],true,4,JSON_THROW_ON_ERROR)));
            $proof?->verify($link,fn()=>$run($a,'inspect',$q));
            $run($b,'pause',$q);
            $this->denied('stale_revision',fn()=>$run($a,'inspect',$q));
            $this->denied('already_reviewed',fn()=>$run($a,'preview',$base));
            if ($id==='C053') $this->verifyLinkPages($a,$b,$q['link'],$run);
        } finally {
            $_ENV=$env;
        }
    }
}
