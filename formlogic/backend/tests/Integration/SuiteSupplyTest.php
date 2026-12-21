<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\AppUserService;
use FormLogic\Services\Suites\SuiteRoutes;
use FormLogic\Services\Workspace\{SupplyInbox,WorkspaceService};
use FormLogic\Tests\Suites\{SuiteConsentFixture,SupplyReviewRecords};
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';

final class SuiteSupplyTest extends TestCase
{
    use SpecialistFixture, SupplyReviewRecords;

    public static function cases(): iterable
    {
        $evidence=[
            'C171'=>['ea',3,"UPDATE picks SET is_voided=1"],
            'C375'=>['ea',3,"UPDATE requirements SET picked_qty=1"],
            'C021'=>['L',4,"UPDATE supplies SET stock_qty_tenths=50"],
            'C037'=>['each',2,"UPDATE pick_lines SET status='loaded'"],
            'C049'=>['sheet',2,"UPDATE quotes SET snapshot_json='changed'"],
            'C074'=>['each',2,"UPDATE approvals SET status='pending'"],
            'C126'=>['each',1,"UPDATE options SET supplier_po_ref='prior'"],
            'C129'=>['each',2,"UPDATE purchase_lines SET status='ordered'"],
            'C190'=>['each',2,"UPDATE parts SET status='installed'"],
            'C295'=>['unit',1,"UPDATE assets SET status='active' WHERE id='related'"],
            'C328'=>['each',1,"UPDATE components SET condition_status='removed'"],
            'C349'=>['g',300,"UPDATE forecasts SET loaded_portions=5"],
            'C398'=>['m',3,"UPDATE fabrics SET metres_in_stock_tenths=11"],
        ];
        foreach (array_keys($evidence) as $id) {
            foreach (['acknowledge','decline'] as $op) yield "$id-$op"=>[$id,$op,...$evidence[$id]];
        }
    }

    private function prepare(string $id,string $unit): array
    {
        [$a,$b]=$this->pair($id);
        foreach ([$a=>SupplyInbox::PLANS[$id][0],$b=>SupplyInbox::PLANS[$id][1]] as $app=>$code) {
            $pack=SupplyInbox::packs()[$code];
            $this->seed($app,"UPDATE {$pack['settings']} SET setup_completed=1,{$pack['site']}='Site A'");
        }
        $this->populate($a,$id);
        foreach (['target'=>'I01','wrong'=>'BOX'] as $key=>$code) {
            $measure=$key==='wrong'?'box':($id==='C171'?'each':$unit);
            if ($id==='C171') {
                $this->row($b,'skus',$key,['sku_code'=>$code,'name'=>'Confidential','uom'=>$measure]);
            } else {
                $this->row($b,'items',$key,['item_code'=>$code,'name'=>'Confidential','base_unit'=>$measure,
                    'reorder_point_qty'=>5,'default_reorder_qty'=>4]);
            }
        }
        return [$a,$b];
    }

    private function deniedPreview(WorkspaceService $host,string $app,string $error,array $base): void
    {
        $query=$this->db->prepare('SELECT suite_id FROM suite_route_refs WHERE source_id=? AND route_id=? AND destination_id=?');
        $query->execute([$app,$base['recipe'],$base['destination']]);
        $routes=new SuiteRoutes($this->mysql,$host,$this->native);
        $result=$routes->review($query->fetchColumn(),$this->user,['decisions'=>[[
            'operation'=>'preview','routeId'=>$base['recipe'],'revision'=>1,'reviewOnly'=>true,
        ]+$base]]);
        self::assertSame($error,$result['results'][0]['code']??null,json_encode($result));
    }

    #[DataProvider('cases')]
    public function testSupply(string $id,string $op,string $unit,int $qty,string $change): void
    {
        if (!SuiteConsentFixture::requested()) self::markTestSkipped('Opt in to disposable suite inbox checks.');
        $old=$_ENV;
        try {
            foreach (['SUITES_REVIEW_INBOX','SUITES_DELIVERY','WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS'] as $flag) $_ENV[$flag]='1';
            $_ENV['WORKSPACE_CONNECTION_EPOCH']=bin2hex(random_bytes(20));
            [$a,$b]=$this->prepare($id,$unit);
            $host=new WorkspaceService($this->mysql,$this->native,new AppUserService($this->mysql));
            $call=fn($app,$action,$in=[])=>$host->run($app,$this->user,['operation'=>$action]+$in);
            $recipe=$call($a,'overview')['recipes'][$id];
            $base=['recipe'=>$id,'business'=>$call($a,'business',['label'=>'Supply desk'])['id'],'destination'=>$b,
                'confirmedSite'=>true,'zone'=>'Australia/Sydney','confirmedSupply'=>true,'expiresAt'=>time()+600,
                'selection'=>array_intersect_key($recipe,array_flip(['fields','targetFields']))];
            if ($id==='C398') $base['approvedCutTenths']=40;
            foreach (['reference'=>$a,'target'=>$b] as $key=>$app) {
                $rows=$call($a,'choices',['instance'=>$app]+$base)['rows'];
                self::assertCount(1,$rows,$id.' '.$key);
                self::assertStringNotContainsString('Confidential',json_encode($rows));
                $base[$key]=$rows[0]['id'];
            }
            self::assertSame('target',$base['target']);
            $this->denied('mapping_changed',fn()=>$call($a,'preview',['target'=>'wrong']+$base));
            $this->denied('suite_review_required',fn()=>$call($a,'preview',$base));
            $proof=new SuiteConsentFixture($this->mysql,$this->native,$this->pack,$this->user,$this->tmp,$a,$base);
            if ($id==='C398') {
                $this->deniedPreview($host,$a,'approved_cut_required',['approvedCutTenths'=>41]+$base);
            }
            $link=$proof->activate(static function(array $facts) use ($id,$unit,$qty,$recipe) {
                self::assertSame($recipe['fields'],array_keys($facts));
                self::assertStringNotContainsString('Confidential',json_encode($facts));
                foreach ($facts as $key=>$value) if (str_ends_with($key,'_ref')) self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D',$value);
                self::assertSame($unit,$facts['unit']);
                self::assertSame((string)$qty,$facts[match($id){'C295'=>'shortage_qty','C398'=>'length_qty',default=>'quantity'}]);
            });
            $q=['link'=>$link['id'],'revision'=>$link['revision']];
            $send=$q+['confirm'=>$link['digest']];
            $call($a,'enable',$send);
            for ($i=0;$i<2;$i++) self::assertSame('review',$call($a,'propose',$send)['status']);
            $review=$call($b,'inspect',$q)['state'];
            self::assertCount(1,$review['references']);
            $decision=$q+['confirm'=>$review['decisionToken']];
            if ($op==='decline') $decision['reason']='declined';
            $expected=$op==='decline'?'rejected':'reviewed';
            $this->denied('stale_preview',fn()=>$call($b,$op,['confirm'=>'stale']+$decision));
            for ($i=0;$i<2;$i++) self::assertSame($expected,$call($b,$op,$decision)['status']);
            self::assertSame($expected,$call($a,'inspect',$q)['state']['requestStatus']);
            self::assertSame(0,(int)$this->native->withDatabase($b,static fn(PDO $db)=>$db->query($id==='C171'
                ?'SELECT (SELECT COUNT(*) FROM picks)+(SELECT COUNT(*) FROM orders)'
                :'SELECT (SELECT COUNT(*) FROM lines)+(SELECT COUNT(*) FROM baskets)')->fetchColumn(),true));
            $stmt=$this->db->prepare('SELECT COUNT(*) FROM workspace_events WHERE link_id=?');
            $stmt->execute([$link['id']]);
            self::assertSame(1,(int)$stmt->fetchColumn());
            $proof->verify($link,fn()=>$call($a,'inspect',$q));
            if ($id==='C171' && $op==='acknowledge') {
                // The same unresolved kit requirement cannot be offered for procurement as well.
                $other=$this->install('249');
                $this->seed($other,"UPDATE settings SET setup_completed=1,business_name='Site A'");
                $this->row($other,'items','target',['item_code'=>'I01','name'=>'Bolt','base_unit'=>'ea']);
                $alternative=['recipe'=>'C375','destination'=>$other,'reference'=>'req',
                    'selection'=>array_intersect_key(SupplyInbox::recipe('C375'),array_flip(['fields','targetFields']))]+$base;
                new SuiteConsentFixture($this->mysql,$this->native,$this->pack,$this->user,$this->tmp,$a,$alternative);
                $this->deniedPreview($host,$a,'existing_supply_request',$alternative);
            }
            if ($op==='decline') {
                $this->db->prepare("DELETE FROM workspace_grants WHERE link_id=? AND operation='ledger'")->execute([$link['id']]);
                $this->denied('not_permitted',fn()=>$call($b,'inspect',$q));
            } else {
                $this->seed($a,$change);
                $this->denied($id==='C049'?'quote_changed':'mapping_changed',fn()=>$call($b,'inspect',$q));
            }
        } finally { $_ENV=$old; }
    }
}
