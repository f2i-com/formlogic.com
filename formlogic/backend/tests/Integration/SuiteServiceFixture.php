<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\Suites\SuiteCatalogue;
use FormLogic\Services\Workspace\{ServiceInbox, MiningContract, RequestCatalogue, ScheduleReview, TransportReview};
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

trait SuiteServiceFixture
{
    use SuiteLookupFixture { setUp as private init; }
    use SyntheticGuestRows;

    abstract public static function cases(): iterable;
    abstract protected function records(string $id,string $s,string $d): string;

    private const DAY='2090-01-03';
    private const STAMP='2026-01-02T00:00:00Z';

    protected function setUp(): void
    {
        $this->init();
        foreach (['WORKSPACE_WRITE','WORKSPACE_EVENTS','SUITES_REVIEW_INBOX','SUITES_PRIVATE_LOOKUPS','SUITES_SERVICE_REVIEW'] as $flag) $_ENV[$flag]='1';
    }

    private function snapshot(string $app): string
    {
        return $this->native->withDatabase($app,static function(PDO $db) {
            $query="SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name";
            $rows=[];
            foreach ($db->query($query)->fetchAll(PDO::FETCH_COLUMN) as $table) {
                if (preg_match('/^[a-zA-Z0-9_]+$/D',$table)) $rows[$table]=$db->query("SELECT * FROM \"$table\"")->fetchAll(PDO::FETCH_ASSOC);
            }
            return hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));
        },true);
    }

    #[DataProvider('cases')]
    public function testOwnerReview(string $id,string $source,string $dest): void
    {
        $starts=SuiteCatalogue::route($id)['requested_by'];
        $apps=$this->start([end($starts)],[$source,$dest]);
        $a=$apps[$source];
        $b=$apps[$dest];
        foreach ($apps as $number=>$app) {
            $site=RequestCatalogue::pack($number);
            $this->seed($app,"UPDATE {$site['settings']} SET setup_completed=1,{$site['site']}=?",[self::SITE]);
        }
        $table=$this->records($id,$a,$b);
        $history=[$this->snapshot($a),$this->snapshot($b)];
        $suite=$this->installation['installationId'];
        $r=array_column($this->installation['connections'],null,'id')[$id];
        self::assertTrue($r['ready'],json_encode($r));
        $call=fn($app,$op,$input)=>$this->host->run($app,$this->user,['operation'=>$op]+$input);
        $recipe=MiningContract::recipe($id);
        $body=['recipe'=>$id,'business'=>$this->installation['businessId'],'destination'=>$b,'zone'=>'Australia/Sydney',
            'confirmedSite'=>true,'reviewOnly'=>true,'confirmedPrivate'=>true,'confirmedServiceReview'=>true,
            'evidenceRef'=>'LOCAL-REVIEW-447','expiresAt'=>time()+900,
            'selection'=>array_intersect_key($recipe,['fields'=>1,'targetFields'=>1])];
        if (ServiceInbox::handoff($id)) $body['confirmedHandoff']=true;
        if (in_array($id,['C056','C193','C009'],true)) $body['approvedTime']='09:15';
        if ($id==='C007') $body+=['approvedStart'=>'09:00','approvedEnd'=>'11:00'];
        if ($id==='C012') $body['serviceCode']='CON-1';
        if ($id==='C242') $body+=['minimumGroup'=>5,'mealCode'=>'MAIN'];
        if ($id==='C445') $body['measureCode']='M01';
        foreach (['reference'=>$a,'target'=>$b] as $key=>$app) {
            $rows=$call($a,'choices',['instance'=>$app]+$body)['rows'];
            // Some packs ship with active vehicles and visitor bays. Bind only the synthetic record.
            if (in_array($id,['C065','C289'],true) && $key==='target') {
                $rows=array_values(array_filter($rows,static fn($r)=>$r['id']==='1'));
            }
            self::assertCount(1,$rows,$id.' '.$key.' '.json_encode($rows));
            self::assertDoesNotMatchRegularExpression('/Private|Confidential|1HGCM82633A004352|MATCH99/i',json_encode($rows));
            $body[$key]=$rows[0]['id'];
        }
        $this->denied('suite_review_required',fn()=>$call($a,'preview',$body));
        $review=fn(array $input)=>$this->routes->review($suite,$this->user,
            ['decisions'=>[$input+['routeId'=>$id,'revision'=>1,'operation'=>'preview']+$body]])['results'][0];
        foreach (['confirmedServiceReview','confirmedPrivate','confirmedHandoff'] as $check) {
            if (isset($body[$check])) self::assertSame('consent_required',$review([$check=>false])['code']);
        }
        self::assertSame('owner_review_required',$review(['delegate'=>'other'])['code']);
        self::assertSame('review_only_consent_required',$review(['reviewOnly'=>false])['code']);
        self::assertSame('evidence_required',$review(['evidenceRef'=>''])['code']);
        if (isset($body['approvedTime'])) {
            self::assertSame('invalid_instant',$review(['approvedTime'=>''])['code']);
            self::assertSame('invalid_instant',$review(['approvedTime'=>'24:00'])['code']);
        }
        if ($id==='C007') {
            self::assertSame('invalid_window',$review(['approvedEnd'=>'08:00'])['code']);
            self::assertSame('invalid_instant',$review(['approvedStart'=>'oops'])['code']);
        }
        if ($id==='C012') {
            self::assertSame('invalid_field',$review(['serviceCode'=>''])['code']);
            self::assertSame('missing_mapping',$review(['serviceCode'=>'OTHER'])['code']);
        }
        if ($id==='C242') {
            self::assertSame('aggregate_suppressed',$review(['minimumGroup'=>4])['code']);
            self::assertSame('aggregate_suppressed',$review(['minimumGroup'=>7])['code']);
            self::assertSame('aggregate_suppressed',$review(['mealCode'=>'PRIVATE'])['code']);
        }
        if ($id==='C445') {
            self::assertSame('invalid_field',$review(['measureCode'=>''])['code']);
            self::assertFalse($review(['measureCode'=>'OTHER'])['success']);
        }
        $preview=$review([]);
        self::assertTrue($preview['success'],"$id ".json_encode($preview));
        $facts=$preview['preview']['reviewFields'];
        $local=['room_ref','bay_ref','space_ref','garment_ref','checklist_ref','parcel_count','vehicle_type',
            ...($id==='C172'?['due_at']:[]),...(TransportReview::OMIT[$id]??[]),...(ScheduleReview::OMIT[$id]??[])];
        $expected=array_values(array_diff($this->design['connections'][$id]['fields'],$local));
        self::assertSame($expected,array_keys($facts));
        self::assertDoesNotMatchRegularExpression('/Private|Confidential|1HGCM82633A004352|MATCH99/i',json_encode($facts));
        foreach ($facts as $key=>$value) {
            if (str_ends_with($key,'_at')) self::assertArrayHasKey('utc',$value);
            if (str_ends_with($key,'_ref') || str_ends_with($key,'_token')) self::assertMatchesRegularExpression('/^[a-f0-9]{40,64}$/D',$value);
        }
        if ($id==='C242') self::assertSame(['MAIN',6],[$facts['meal_code'],$facts['portions_count']]);
        if ($id==='C216') self::assertSame(32,$facts['seat_count']);
        if ($id==='C445') self::assertSame('M01',$facts['measure_code']);
        if ($id==='C009') self::assertSame(['S','1','each'],[$facts['size_code'],$facts['quantity'],$facts['unit']]);
        if ($id==='C033') self::assertSame(['1','keys'],[$facts['quantity'],$facts['unit']]);
        $activate=['operation'=>'activate','enrol'=>true,'confirm'=>$preview['preview']['digest']];
        self::assertSame('stale_preview',$review(['evidenceRef'=>'NEW']+$activate)['code']);
        if (isset($body['approvedTime'])) self::assertSame('stale_preview',$review(['approvedTime'=>'09:30']+$activate)['code']);
        $grant=$review($activate);
        self::assertTrue($grant['success'],json_encode($grant));
        $q=['link'=>$grant['linkId'],'revision'=>$grant['linkRevision']];
        $send=$q+['confirm'=>$activate['confirm']];
        $call($a,'enable',$send);
        for ($i=0;$i<2;$i++) self::assertSame('review',$call($a,'propose',$send)['status']);
        $inspect=fn()=>$call($b,'inspect',$q);
        $result=$inspect();
        self::assertStringNotContainsString($body['evidenceRef'],json_encode($result));
        self::assertDoesNotMatchRegularExpression('/Private|Confidential|1HGCM82633A004352|MATCH99/i',json_encode($result));
        self::assertSame([$facts],$result['state']['references']);
        $accept=$q+['confirm'=>$result['state']['decisionToken']];
        $change=$this->db->prepare('UPDATE workspace_grants SET revision=? WHERE link_id=? AND operation=?');
        foreach (array_diff(array_unique(['private',...$r['policies']]),['standard']) as $scope) {
            $change->execute([$q['revision']+1,$q['link'],$scope]);
            $this->denied('not_permitted',fn()=>$call($b,'acknowledge',$accept));
            $change->execute([$q['revision'],$q['link'],$scope]);
        }
        for ($i=0;$i<2;$i++) self::assertSame('reviewed',$call($b,'acknowledge',$accept)['status']);
        self::assertSame('reviewed',$call($a,'inspect',$q)['state']['requestStatus']);
        self::assertSame($history,[$this->snapshot($a),$this->snapshot($b)]);
        $_ENV['SUITES_SERVICE_REVIEW']='0';
        $this->denied('unknown_contract',$inspect);
        $_ENV['SUITES_SERVICE_REVIEW']='1';
        $this->seed($b,"UPDATE $table SET version=version+1");
        $this->denied('mapping_changed',$inspect);
        fwrite(STDERR,"Inbox proof ".$id.PHP_EOL);
    }
}
