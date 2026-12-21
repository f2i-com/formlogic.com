<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Constants\AppPermissions;
use FormLogic\Services\{AppUserService,SoftnPackCatalog};
use FormLogic\Services\Workspace\{MiningContract,WorkspaceService};
use PDO;
use PHPUnit\Framework\TestCase;

final class WorkspaceExportTest extends TestCase
{
    use SpecialistFixture { setUp as private initialise; }

    private array $previous=[];
    private WorkspaceService $host;

    protected function setUp(): void
    {
        $this->initialise();
        $this->host=new WorkspaceService($this->mysql,$this->native,new AppUserService($this->mysql));
        foreach (['WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS','WORKSPACE_CONNECTION_EPOCH'] as $key) {
            $this->previous[$key]=$_ENV[$key]??null;
            $_ENV[$key]=$key==='WORKSPACE_CONNECTION_EPOCH'?bin2hex(random_bytes(12)):'1';
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->previous as $key=>$value) {
            if ($value===null) unset($_ENV[$key]); else $_ENV[$key]=$value;
        }
    }

    private function runHost(string $app,string $operation,array $data=[]): array
    {
        return $this->host->run($app,$this->user,['operation'=>$operation]+$data);
    }

    private function installPilot(int $number): string
    {
        $root=getenv('WORKSPACE_TEST_PACKS');
        $src=$root.sprintf('/FL-%03d/pack',$number);
        $meta=json_decode(file_get_contents("$src/pack.json"),true,32,JSON_THROW_ON_ERROR);
        $slug=$meta['slug'];
        $inventory=json_decode(file_get_contents(dirname(__DIR__,4).'/docs/connections/schemas/pilot.json'),true,64,JSON_THROW_ON_ERROR);
        $expected=$inventory['apps']["FL-$number"];
        if ($meta['version']!==$expected['version']) self::markTestSkipped('Requires privately staged mining pilot projects.');
        self::assertSame($expected['slug'],$slug);
        self::assertSame($expected['archive_sha256'],hash_file('sha256',"$src/".$meta['softnArchive']));
        $dest="$this->tmp/packs-$number/$slug";
        mkdir($dest,0700,true);
        foreach (['pack.json','install.json',$meta['softnArchive']] as $file) self::assertTrue(copy("$src/$file","$dest/$file"));
        $catalog=new SoftnPackCatalog("$this->tmp/packs-$number");
        $bundle=$this->pack->importPack($catalog->buildInstallablePack($slug,'softn_only'),$this->user,approvedConnectorGrants:[]);
        $id=$bundle['apps'][0]['id'];
        $this->api($id,'/api/bootstrap');
        return $id;
    }

    private function member(array $apps): string
    {
        $id=bin2hex(random_bytes(16));
        $this->db->prepare("INSERT INTO users (id,email,password_hash,name,plan) VALUES (?,?,'x','Example','personal')")
            ->execute([$id,$id.'@example.test']);
        foreach ($apps as $app) {
            $role=bin2hex(random_bytes(16));
            $this->db->prepare("INSERT INTO app_roles(id,app_id,name,is_system,sort_order) VALUES (?,?,?,0,0)")
                ->execute([$role,$app,'Member-'.substr($role,0,8)]);
            $this->db->prepare("INSERT INTO app_users(id,app_id,user_id,role_id,status,joined_at) VALUES (UUID(),?,?,?,'active',NOW())")
                ->execute([$app,$id,$role]);
            $this->db->prepare("INSERT INTO app_role_permissions(id, role_id, form_id, permission) VALUES(UUID(),?,NULL,?)")
                ->execute([$role,AppPermissions::VIEW_ALL_RESPONSES]);
        }
        return $id;
    }

    private function quarry(): array
    {
        $a=$this->installPilot(112);
        $b=$this->installPilot(115);
        $this->api($a,'/api/setup',['business_name'=>'Quarry A','quarry_site'=>'Site A','docket_prefix'=>'QA',
            'currency'=>'AUD','date_format'=>'DD/MM/YYYY','weight_unit'=>'t','gst_percent'=>10,'version'=>1]);
        $this->api($b,'/api/setup',['site_name'=>'Site A','operator_name'=>'Mining A','currency'=>'AUD',
            'date_format'=>'DD/MM/YYYY','mass_unit'=>'t','version'=>1,
            'first_period'=>['name'=>'November','start_date'=>'2026-11-01','end_date'=>'2026-11-30'],
            'initial_piles'=>[
                ['pile_code'=>'ROM-1','name'=>'North','pile_type'=>'stockpile','material'=>'Quarry Aggregate','opening_tonnes'=>'100.000'],
                ['pile_code'=>'OUT','name'=>'Outbound holding','pile_type'=>'stockpile','material'=>'Quarry Aggregate','opening_tonnes'=>'0.000'],
            ]]);
        $product=$this->api($a,'/api/products',['product_code'=>'000012','name'=>'Basalt','unit_price_cents_per_tonne'=>4500])['product']['id'];
        $piles=$this->native->withDatabase($b,fn(PDO $db)=>$db->query('SELECT pile_code,id FROM piles')->fetchAll(PDO::FETCH_KEY_PAIR));
        return [$a,$b,$product,$piles];
    }

    public function testReviewPagesAndExportsUseCurrentOwnerScopeAndLiveRows(): void
    {
        [$a,$b,$product,$piles]=$this->quarry();
        $delegate=$this->member([$a,$b]);
        $business=$this->runHost($a,'business',['label'=>'Test'])['id'];
        $recipe=MiningContract::recipe('stockpile');
        $data=['business'=>$business,'destination'=>$b,'recipe'=>'stockpile','reference'=>$product,
            'target'=>$piles['ROM-1'],'holding'=>$piles['OUT'],'delegate'=>$delegate,'role'=>'read',
            'selection'=>array_intersect_key($recipe,array_flip(['fields','targetFields']))];
        $preview=$this->runHost($a,'preview',$data);
        self::assertTrue($preview['ownerExport']);
        $live=$this->runHost($a,'activate',['enrol'=>true,'confirm'=>$preview['digest']]+$data);
        $ctx=['link'=>$live['id'],'revision'=>$live['revision']];
        $run=fn($op,$in=[])=>$this->runHost($a,$op,$ctx+$in);
        $readAsMember=fn($op,$in=[])=>$this->host->run($a,$delegate,['operation'=>$op]+$ctx+$in);
        self::assertNull($run('inspect')['reportToken']);

        // Many immutable event IDs share a timestamp. These rows are deliberately synthetic.
        $query=$this->db->prepare("INSERT INTO workspace_events(id,business_id,link_id,origin_id,destination_id,
            resource_id,kind,resource_version,contract_version,mapping_revision,actor,occurred_at,correlation_id,payload_json,status)
            VALUES(?,?,?,?,?,?,'docket.issued',1,1,1,?,1712345678,?,?,'review')");
        $prefix=bin2hex(random_bytes(16));
        for ($i=1;$i<=105;$i++) {
            $id=$prefix.sprintf('%032x',$i);
            $payload=json_encode(['document'=>['docket_number'=>'DOC-'.$i,'net_kg'=>1000,'dispatch_date'=>'2026-11-12',
                'version'=>1,'customer'=>'PRIVATE']],JSON_THROW_ON_ERROR);
            $query->execute([$id,$business,$live['id'],$a,$b,'ref-'.$i,$this->user,$id,$payload]);
        }
        $page=$run('inspect');
        self::assertTrue($page['partial']);
        self::assertCount(100,$page['events']);
        self::assertSame('DOC-100',$page['events'][99]['code']);
        self::assertNull($page['next']);
        $older=['eventCursor'=>$page['eventNext']];
        $end=$run('inspect',$older);
        self::assertNull($end['eventNext']);
        self::assertTrue($end['partial']);
        self::assertSame(['DOC-101','DOC-102','DOC-103','DOC-104','DOC-105'],array_column($end['events'],'code'));
        $this->denied('invalid_cursor',fn()=>$run('inspect',['eventCursor'=>'bad']));
        $this->denied('invalid_cursor',fn()=>$run('inspect',['cursor'=>$page['eventNext']]));
        $this->denied('invalid_cursor',fn()=>$readAsMember('inspect',$older));
        self::assertNull($readAsMember('inspect')['reportToken']);
        $csv=['format'=>'csv','confirm'=>$page['reportToken']];
        $this->denied('not_permitted',fn()=>$readAsMember('export',$csv));
        $this->denied('report_changed',fn()=>$run('export',$csv+$older));
        $this->denied('invalid_format',fn()=>$run('export',['format'=>'raw']+$csv));
        $out=$run('export',$csv+['events'=>[['customer'=>'PRIVATE']]]);
        self::assertCount(100,$out['events']);
        self::assertStringNotContainsString('PRIVATE',json_encode($out,JSON_THROW_ON_ERROR));
        self::assertEqualsCanonicalizing(['id','resource_id','kind','code','date','quantityKg','receipt','status','failure_code'],
            array_keys($out['events'][0]));
        $print=$run('export',$older+['format'=>'print','confirm'=>$end['reportToken']]);
        self::assertCount(5,$print['events']);
        self::assertTrue($print['partial']);
        $this->db->prepare("UPDATE workspace_events SET status='rejected' WHERE id=?")->execute([$page['events'][0]['id']]);
        $this->denied('report_changed',fn()=>$run('export',$csv));
        $current=$run('inspect');
        $this->db->prepare("DELETE FROM workspace_grants WHERE link_id=? AND operation='export'")->execute([$live['id']]);
        self::assertNull($run('inspect')['reportToken']);
        $this->denied('not_permitted',fn()=>$run('export',['confirm'=>$current['reportToken']]+$csv));
        $run('pause');
        $this->denied('stale_revision',fn()=>$run('export',$csv));
        $q=$this->db->prepare("SELECT action,trace_id FROM workspace_audit WHERE link_id=? AND revision=?
            AND actor=? AND action LIKE 'reconciliation_%' ORDER BY action");
        $q->execute([$live['id'],$live['revision'],$this->user]);
        self::assertSame([['reconciliation_csv',hash('sha256',$page['reportToken'])],
            ['reconciliation_print',hash('sha256',$end['reportToken'])]],$q->fetchAll(PDO::FETCH_NUM));
    }
}
