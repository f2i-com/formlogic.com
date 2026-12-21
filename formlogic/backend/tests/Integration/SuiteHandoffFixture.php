<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\Suites\SuiteCatalogue;
use FormLogic\Services\Workspace\{HandoffInbox, MiningContract, RequestCatalogue};

trait SuiteHandoffFixture
{
    use SuiteLookupFixture { setUp as private init; }

    protected function setUp(): void
    {
        $this->init();
        foreach (['WORKSPACE_WRITE','WORKSPACE_EVENTS','SUITES_REVIEW_INBOX','SUITES_PRIVATE_LOOKUPS'] as $flag) $_ENV[$flag]='1';
    }

    private function prove(string $id,callable $seed,array $decision=[]): void
    {
        [$source,$dest]=HandoffInbox::PLANS[$id];
        $starts=SuiteCatalogue::route($id)['requested_by'];
        $apps=$this->start([end($starts)],[$source,$dest]);
        $a=$apps[$source];
        $b=$apps[$dest];
        foreach ($apps as $number=>$app) {
            $site=RequestCatalogue::pack($number);
            $this->seed($app,"UPDATE {$site['settings']} SET setup_completed=1,{$site['site']}=?",[self::SITE]);
        }
        $seed($a,$b);
        $suite=$this->installation['installationId'];
        $r=array_column($this->installation['connections'],null,'id')[$id];
        self::assertTrue($r['ready'],json_encode($r));
        $call=fn($app,$op,$input)=>$this->host->run($app,$this->user,['operation'=>$op]+$input);
        $recipe=MiningContract::recipe($id);
        $body=$decision+['recipe'=>$id,'business'=>$this->installation['businessId'],'destination'=>$b,'zone'=>'Australia/Sydney',
            'confirmedSite'=>true,'reviewOnly'=>true,'confirmedPrivate'=>true,'confirmedHandoff'=>true,
            'evidenceRef'=>'LOCAL-RELEASE-447','expiresAt'=>time()+900,
            'selection'=>array_intersect_key($recipe,['fields'=>1,'targetFields'=>1])];
        foreach (['reference'=>$a,'target'=>$b] as $key=>$app) {
            $rows=$call($a,'choices',['instance'=>$app]+$body)['rows'];
            self::assertCount(1,$rows,$id.' '.$key.' '.json_encode($rows));
            self::assertDoesNotMatchRegularExpression('/Private|Confidential/i',json_encode($rows));
            $body[$key]=$rows[0]['id'];
        }
        $this->denied('suite_review_required',fn()=>$call($a,'preview',$body));
        $review=fn(array $input)=>$this->routes->review($suite,$this->user,
            ['decisions'=>[$input+['routeId'=>$id,'revision'=>1,'operation'=>'preview']+$body]])['results'][0];
        foreach (['confirmedPrivate','confirmedHandoff'] as $check) {
            self::assertSame('consent_required',$review([$check=>false])['code']);
        }
        self::assertSame('owner_review_required',$review(['delegate'=>'other'])['code']);
        self::assertSame('review_only_consent_required',$review(['reviewOnly'=>false])['code']);
        self::assertSame('evidence_required',$review(['evidenceRef'=>''])['code']);
        if (isset($body['calendarStart'])) self::assertSame('window_required',$review(['calendarStart'=>''])['code']);
        if (isset($body['calendarEnd'])) self::assertSame('window_required',$review(['calendarEnd'=>'00:01'])['code']);
        if ($id==='C081') self::assertSame('collector_verification_required',$review(['collectorVerified'=>false])['code']);
        if ($id==='C425') self::assertSame('window_required',$review(['calendarDate'=>'2090-01-04'])['code']);
        if ($dest==='FL-033') self::assertSame('consent_required',$review(['confirmedHandling'=>false])['code']);
        if ($id==='C124') self::assertSame('run_unavailable',$review(['calendarStart'=>'12:00'])['code']);
        $preview=$review([]);
        self::assertTrue($preview['success'],"$id ".json_encode($preview));
        $facts=$preview['preview']['reviewFields'];
        $expected=match ($id) {
            'C064'=>['booking_ref','window_at'],'C081'=>['lot_ref'],'C094'=>['bay_ref','booking_ref','start_at','end_at'],
            'C249'=>['slot_ref','contractor_ref','start_at','end_at'],'C323'=>['booking_ref','carrier_ref','start_at','end_at'],
            'C417'=>['allocation_ref','arrival_at'],'C425'=>['guest_token'],
            'C016'=>['hold_ref','box_ref'],'C128'=>['packet_ref','ready_at'],'C198'=>['shipment_ref','order_ref'],
            'C219','C395'=>['order_ref'],'C408'=>['bib_ref','order_ref'],
            'C104'=>['item_ref','release_ref'],'C194'=>['dispatch_ref','clinic_ref','ready_at'],
            'C238'=>['pickup_ref'],'C240'=>['fulfilment_ref'],
            'C107'=>['order_ref','ready_at'],'C112'=>['box_ref','dispatch_date'],
            'C124','C347'=>['order_ref'],'C377'=>['item_ref','collection_ref'],
            'C427'=>['work_ref'],'C449'=>['shipment_ref'],
        };
        self::assertSame($expected,array_keys($facts));
        self::assertDoesNotMatchRegularExpression('/Private|Confidential/i',json_encode($facts));
        foreach ($facts as $key=>$value) {
            if ($key==='dispatch_date') self::assertSame('2090-01-03',$value);
            elseif (str_ends_with($key,'_at')) self::assertArrayHasKey('utc',$value);
            else self::assertMatchesRegularExpression('/^[a-f0-9]{40}$/D',$value);
        }
        $activate=['operation'=>'activate','enrol'=>true,'confirm'=>$preview['preview']['digest']];
        self::assertSame('stale_preview',$review(['evidenceRef'=>'NEW']+$activate)['code']);
        $grant=$review($activate);
        self::assertTrue($grant['success'],json_encode($grant));
        $q=['link'=>$grant['linkId'],'revision'=>$grant['linkRevision']];
        $send=$q+['confirm'=>$activate['confirm']];
        $call($a,'enable',$send);
        for ($i=0;$i<2;$i++) self::assertSame('review',$call($a,'propose',$send)['status']);
        $inspect=fn()=>$call($b,'inspect',$q);
        $result=$inspect();
        self::assertStringNotContainsString($body['evidenceRef'],json_encode($result));
        self::assertDoesNotMatchRegularExpression('/Private|Confidential/i',json_encode($result));
        self::assertSame([$facts],$result['state']['references']);
        $accept=$q+['confirm'=>$result['state']['decisionToken']];
        $change=$this->db->prepare('UPDATE workspace_grants SET revision=? WHERE link_id=? AND operation=?');
        foreach (['private','handoff'] as $scope) {
            $change->execute([$q['revision']+1,$q['link'],$scope]);
            $this->denied('not_permitted',fn()=>$call($b,'acknowledge',$accept));
            $change->execute([$q['revision'],$q['link'],$scope]);
        }
        for ($i=0;$i<2;$i++) self::assertSame('reviewed',$call($b,'acknowledge',$accept)['status']);
        self::assertSame('reviewed',$call($a,'inspect',$q)['state']['requestStatus']);
        [$table,$invalidate]=match ($dest) {
            'FL-237'=>['visits','UPDATE hosts SET is_internal=1'],
            'FL-244'=>['orders','UPDATE slots SET is_internal=1'],
            'FL-033'=>['consignments',"UPDATE runs SET status='cancelled' WHERE status='planned'"],
        };
        self::assertSame(0,$this->native->withDatabase($b,static fn($db)=>$db->query("SELECT count(*) FROM $table")->fetchColumn(),true));
        $_ENV['SUITES_PRIVATE_LOOKUPS']='0';
        $this->denied('unknown_contract',$inspect);
        $_ENV['SUITES_PRIVATE_LOOKUPS']='1';
        $this->seed($b,$invalidate);
        $this->denied('mapping_changed',$inspect);
        fwrite(STDERR,"Inbox proof ".$id.PHP_EOL);
    }
}
