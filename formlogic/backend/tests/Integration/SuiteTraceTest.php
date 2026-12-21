<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\AppUserService;
use FormLogic\Services\Suites\SuiteRoutes;
use FormLogic\Services\Workspace\{PolicyFailure,SupplyInbox,TraceInbox,WorkspaceService};
use FormLogic\Tests\Suites\SuiteConsentFixture;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/TraceEvidenceTest.php';

final class SuiteTraceTest extends TestCase
{
    use SpecialistFixture, SyntheticGuestRows;

    public static function cases(): iterable
    {
        foreach (TraceEvidenceTest::cases() as $id=>$case) {
            if (!isset(TraceInbox::PLANS[$id])) continue;
            foreach (['acknowledge','decline'] as $op) yield "$id-$op"=>[$op,...$case];
        }
    }

    private function receive(string $b,string $id,string $unit,int $qty): string
    {
        if (TraceInbox::PLANS[$id][1]==='FL-098') {
            $this->populate($b,['skus'=>['sku_code'=>'P01','uom'=>$unit],'bins'=>['bin_code'=>'B1','zone'=>'reserve']]);
            $this->seed($b,"INSERT INTO bins(id,bin_code,zone,aisle,created_at,updated_at) VALUES('2','B2','pick_face','A','t','t')");
            $this->seed($b,"INSERT INTO transfers(id,transfer_number,sku_id,from_bin_id,to_bin_id,requested_qty,transfer_date,due_date,
                created_at,updated_at) VALUES('1','T1','1','1','2',?,'2026-10-01','2026-10-02','t','t')",[$qty]);
            return 'transfers';
        }
        $amount=$qty*1000;
        if ($id==='C115') {
            $this->populate($b,['customers'=>['status'=>'active','full_name'=>'PRIVATE'],'shipments'=>['status'=>'draft'],
                'outputs'=>['status'=>'released','unit'=>$unit,'qty_produced_mu'=>$amount],
                'shipment_lines'=>['status'=>'active','unit'=>$unit,'qty_shipped_mu'=>$amount]]);
            return 'shipment_lines';
        }
        if (in_array($id,['C110','C149'],true)) {
            $this->populate($b,['runs'=>['status'=>'completed','completed_date'=>'2026-10-01'],
                'outputs'=>['status'=>'released','unit'=>$id==='C149'?'packs':$unit,'qty_produced_mu'=>$amount]]);
            return 'outputs';
        }
        $this->populate($b,['lots'=>['status'=>'active','unit'=>$unit,'qty_received_mu'=>$amount,'supplier_name'=>'PRIVATE']]);
        return 'lots';
    }

    private function checkOtherReceipt(WorkspaceService $host,string $a,array $base): void
    {
        $this->native->withDatabase($a,static function(PDO $db) {
            $fields=$db->query("SELECT * FROM receipts WHERE id='1'")->fetch(PDO::FETCH_ASSOC);
            $fields['id']='2';
            $fields['receipt_code']='R2';
            $fields['docket_ref']='D2';
            $db->prepare('INSERT INTO receipts('.implode(',',array_keys($fields)).') VALUES('.
                implode(',',array_fill(0,count($fields),'?')).')')->execute(array_values($fields));
        },true);
        $query=$this->db->prepare("SELECT suite_id FROM suite_route_refs WHERE route_id='C173' AND source_id=?");
        $query->execute([$a]);
        $routes=new SuiteRoutes($this->mysql,$host,$this->native);
        $result=$routes->review($query->fetchColumn(),$this->user,['decisions'=>[[
            'operation'=>'preview','routeId'=>'C173','revision'=>1,'reviewOnly'=>true,'reference'=>'2',
        ]+$base]]);
        self::assertSame('existing_trace_reference',$result['results'][0]['code']??null,json_encode($result));
    }

    #[DataProvider('cases')]
    public function testTraceReview(string $op,string $id,string $unit,array $rows,array $expected,string $change): void
    {
        if (!SuiteConsentFixture::requested()) self::markTestSkipped('Opt in to disposable suite inbox checks.');
        $old=$_ENV;
        try {
            foreach (['SUITES_REVIEW_INBOX','SUITES_DELIVERY','WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS'] as $flag) $_ENV[$flag]='1';
            $_ENV['WORKSPACE_CONNECTION_EPOCH']=bin2hex(random_bytes(20));
            [$a,$b]=$this->pair($id);
            foreach ([$a=>TraceInbox::PLANS[$id][0],$b=>TraceInbox::PLANS[$id][1]] as $app=>$code) {
                $pack=SupplyInbox::packs()[$code];
                $this->seed($app,"UPDATE {$pack['settings']} SET setup_completed=1,{$pack['site']}='Site A'");
            }
            $this->populate($a,$rows);
            if ($id==='C369') {
                $this->seed($a,"INSERT INTO runs(id,run_code,shift_date,mob_name,status,created_at,updated_at)
                    VALUES('2','EARLY','2026-09-30','First','reconciled','t','t')");
                $this->seed($a,"UPDATE bales SET opened_run_id='2'");
                $this->seed($a,"INSERT INTO bale_fills(id,bale_id,run_id,fill_date,added_weight_grams,created_at)
                    VALUES('2','1','2','2026-09-30',100000,'t')");
            }
            $quantity=(int)($expected['quantity']??$expected['weight_qty']??$expected['carton_count']);
            $table=$this->receive($b,$id,$unit,$quantity);
            $snapshot=fn()=>$this->native->withDatabase($b,static fn(PDO $db)=>
                $db->query("SELECT * FROM $table ORDER BY id")->fetchAll(PDO::FETCH_ASSOC),true);
            $before=$snapshot();
            $host=new WorkspaceService($this->mysql,$this->native,new AppUserService($this->mysql));
            $call=fn($app,$action,$in=[])=>$host->run($app,$this->user,['operation'=>$action]+$in);
            $recipe=$call($a,'overview')['recipes'][$id];
            $base=['recipe'=>$id,'business'=>$call($a,'business',['label'=>'Trace desk'])['id'],'destination'=>$b,
                'confirmedSite'=>true,'zone'=>'Australia/Sydney','confirmedTrace'=>true,'expiresAt'=>time()+600,
                'selection'=>array_intersect_key($recipe,array_flip(['fields','targetFields']))];
            foreach (['reference'=>$a,'target'=>$b] as $key=>$app) {
                $choices=$call($a,'choices',['instance'=>$app]+$base)['rows'];
                self::assertCount(1,$choices,$id.' '.$key);
                self::assertStringNotContainsString('PRIVATE',json_encode($choices));
                $base[$key]=$choices[0]['id'];
            }
            $this->denied('suite_review_required',fn()=>$call($a,'preview',$base));
            $proof=new SuiteConsentFixture($this->mysql,$this->native,$this->pack,$this->user,$this->tmp,$a,$base);
            $link=$proof->activate(static function(array $facts) use ($id,$unit,$expected,$recipe) {
                $fields=$id==='C324'?array_values(array_diff($recipe['fields'],['bin_ref'])):$recipe['fields'];
                self::assertSame($fields,array_keys($facts));
                self::assertStringNotContainsString('PRIVATE',json_encode($facts));
                foreach ($facts as $key=>$value) if (str_ends_with($key,'_ref')) self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D',$value);
                foreach ($expected as $key=>$value) self::assertSame($value,$facts[$key]);
                if ($id!=='C149') self::assertSame($unit,$facts['unit']);
            });
            $q=['link'=>$link['id'],'revision'=>$link['revision']];
            $send=$q+['confirm'=>$link['digest']];
            $call($a,'enable',$send);
            for ($i=0;$i<2;$i++) self::assertSame('review',$call($a,'propose',$send)['status']);
            $review=$call($b,'inspect',$q)['state'];
            self::assertCount(1,$review['references']);
            $decision=$q+['confirm'=>$review['decisionToken']];
            if ($op==='decline') $decision['reason']='declined';
            $status=$op==='decline'?'rejected':'reviewed';
            $this->denied('stale_preview',fn()=>$call($b,$op,['confirm'=>'stale']+$decision));
            for ($i=0;$i<2;$i++) self::assertSame($status,$call($b,$op,$decision)['status']);
            self::assertSame($status,$call($a,'inspect',$q)['state']['requestStatus']);
            self::assertSame($before,$snapshot());
            $stmt=$this->db->prepare('SELECT COUNT(*) FROM workspace_events WHERE link_id=?');
            $stmt->execute([$link['id']]);
            self::assertSame(1,(int)$stmt->fetchColumn());
            $proof->verify($link,fn()=>$call($a,'inspect',$q));
            if ($op==='decline') {
                $qty=match($table) {
                    'transfers'=>'requested_qty','lots'=>'qty_received_mu',
                    'outputs'=>'qty_produced_mu','shipment_lines'=>'qty_shipped_mu',
                };
                $this->seed($b,"UPDATE $table SET $qty=$qty+1 WHERE id='1'");
                $this->denied('mapping_changed',fn()=>$call($b,'inspect',$q));
            } else {
                if ($id==='C173') $this->checkOtherReceipt($host,$a,$base);
                $this->seed($a,$change);
                try {
                    $call($b,'inspect',$q);
                    self::fail('Superseded source still readable');
                } catch (PolicyFailure $failure) {
                    self::assertContains($failure->getMessage(),['stale_record','mapping_changed']);
                }
            }
        } finally { $_ENV=$old; }
    }
}
