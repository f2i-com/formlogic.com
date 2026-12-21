<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Database\{MySQLConnection, SQLiteConnection};
use FormLogic\Services\{AppService, AppUserService, FileStorageService, FormService, HostedAppService, NativeAppService, PackService, SandboxRunner, SoftnPackCatalog};
use FormLogic\Services\Workspace\PolicyFailure;
use PDO;

/** Run with scripts/test-workspace.py. Never falls through to a developer installation. */
trait SpecialistFixture
{
    private NativeAppService $native;
    private PackService $pack;
    private AppService $apps;
    private MySQLConnection $mysql;
    private PDO $db;
    private string $tmp;
    private string $user;
    private array $design;

    protected function setUp(): void
    {
        $root=getenv('WORKSPACE_TEST_ROOT');
        if (!$root || getenv('FORMLOGIC_SPECIALIST_PROJECTS')!=='1') self::markTestSkipped('Opt-in isolated specialist guest fixtures.');
        $this->tmp=$root.'/'.bin2hex(random_bytes(6));
        mkdir($this->tmp,0700,true);
        $database=getenv('DB_DATABASE');
        self::assertMatchesRegularExpression('/^fl_test_[a-f0-9]{16}$/D',$database);
        self::assertNotEquals(3306,(int)getenv('DB_PORT'));
        $this->mysql=new MySQLConnection(['host'=>'127.0.0.1','port'=>(int)getenv('DB_PORT'),'database'=>$database,
            'username'=>'root','password'=>getenv('DB_PASSWORD'),'charset'=>'utf8mb4','collation'=>'utf8mb4_unicode_ci']);
        $this->db=$this->mysql->getConnection();
        self::assertSame(realpath("$root/data"),realpath($this->db->query('SELECT @@datadir')->fetchColumn()));
        $this->mysql->ensureSchemaCurrent();
        $this->user='owner-'.bin2hex(random_bytes(8));
        $this->db->prepare("INSERT INTO users (id,email,password_hash,name,plan,cloud_until)
            VALUES(?,?,'x','Example','personal',DATE_ADD(NOW(),INTERVAL 30 DAY))")->execute([$this->user,$this->user.'@example.test']);
        $forms=new FormService($this->mysql,new SQLiteConnection("$this->tmp/forms"),null,new FileStorageService(['storagePath'=>"$this->tmp/uploads"]));
        $this->native=new NativeAppService("$this->tmp/native");
        $users=new AppUserService($this->mysql);
        $this->apps=new AppService($this->mysql,$forms);
        $this->pack=new PackService($this->mysql,$forms,$this->apps,$users,new HostedAppService(new SandboxRunner(),"$this->tmp/hosted"),$this->native);
        $this->design=json_decode(file_get_contents(dirname(__DIR__,4).'/docs/connections/design/connections.json'),true,64,JSON_THROW_ON_ERROR);
        $this->design['connections']=array_column($this->design['connections'],null,'id');
    }

    private function install(string $number,string $mode='softn_only'): string
    {
        $src=getenv('WORKSPACE_TEST_PACKS')."/FL-$number/pack";
        $meta=json_decode(file_get_contents("$src/pack.json"),true,32,JSON_THROW_ON_ERROR);
        $slug=$meta['slug'];
        $expected=json_decode(file_get_contents(dirname(__DIR__,4).'/docs/connections/schemas/FL-'.$number.'.json'),true,64,JSON_THROW_ON_ERROR);
        self::assertSame($expected['slug'],$slug);
        self::assertSame($expected['staged_archive_sha256'],hash_file('sha256',"$src/".$meta['softnArchive']));
        self::assertSame($expected['version'],$meta['version']);
        // FL-052 and FL-195 have UI patches. Test the actual released
        // package after validating the original archive and pinning the new one.
        if (in_array($number,['052','195'],true) && \FormLogic\Tests\Suites\SuiteConsentFixture::requested()) {
            $src=getenv('FORMLOGIC_TEST_CATALOGUE')."/FL-$number/pack";
            $meta=json_decode(file_get_contents("$src/pack.json"),true,32,JSON_THROW_ON_ERROR);
            self::assertSame($slug,$meta['slug']);
            self::assertSame('1.0.1',$meta['version']);
            if ($number==='195') self::assertSame('115114ef427c6881c796397d8f73c4c919be3ba623bb3805b2341b8811244594',$meta['softnArchiveSha256']);
            self::assertSame($meta['softnArchiveSha256'],hash_file('sha256',"$src/".$meta['softnArchive']));
        }
        $dest="$this->tmp/packs-$number/$slug";
        if (!is_dir($dest)) {
            mkdir($dest,0700,true);
            foreach (['pack.json','install.json',$meta['softnArchive']] as $file) self::assertTrue(copy("$src/$file","$dest/$file"));
        }
        $catalog=new SoftnPackCatalog("$this->tmp/packs-$number");
        $bundle=$this->pack->importPack($catalog->buildInstallablePack($slug,$mode),$this->user,approvedConnectorGrants:[]);
        $id=$bundle['apps'][0]['id'];
        $this->api($id,'/api/bootstrap');
        return $id;
    }

    private function api(string $id,string $path,?array $body=null): array
    {
        $who=['appId'=>$id,'userId'=>$this->user,'roleId'=>'owner'];
        $res=$this->native->containerRequest($id,[
            'method'=>$body===null?'GET':'POST','path'=>$path,'query'=>'',
            'headers'=>(object)['content-type'=>'application/json','idempotency-key'=>bin2hex(random_bytes(12))],
            'bodyBase64'=>$body===null?'':base64_encode(json_encode($body,JSON_THROW_ON_ERROR)),
        ],$who+['authenticated'=>true,'userRole'=>'owner','formlogic'=>$who],1);
        $text=base64_decode($res['bodyBase64']);
        self::assertContains($res['status'],[200,201],"$path ".substr($text,0,100));
        return json_decode($text,true,64,JSON_THROW_ON_ERROR);
    }

    private function denied(string $code, callable $call): void
    {
        try { $call(); self::fail("Expected $code"); }
        catch (PolicyFailure $e) { self::assertSame($code,$e->getMessage()); }
    }

    /** Fixed synthetic records in the two temporary installations, never a destination action. */
    private function seed(string $app,string $sql,array $values=[]): void
    {
        $this->native->withDatabase($app,static function (PDO $db) use ($sql,$values) {
            $db->prepare($sql)->execute($values);
        },true);
    }

    private function pair(string $id): array
    {
        $route=$this->design['connections'][$id];
        $source=$this->install(substr($route['source'],3));
        $target=$this->install(substr($route['destination'],3));
        $lookup=$route['mode']==='Lookup';
        $c=['read'=>true,'active'=>true,'owners_approved'=>true,'grants_current'=>true,'versions_current'=>true,
            'authority_verified'=>true,'mapping_verified'=>true,'source_current'=>true,'write'=>true,
            'source_site'=>'A','destination_site'=>'A','source_business'=>'same','destination_business'=>'same',
            'source_install'=>$source,'destination_install'=>$target,'actor'=>$lookup?'receiver':'sender','route'=>$id,
            'permitted_fields'=>$route['fields'],'grants'=>[$lookup?'lookup':'propose',...$route['policies']],
            'release_actor'=>'sender','reviewer'=>'receiver','purpose'=>'review-'.$id,'grant_purpose'=>'review-'.$id,
            'purpose_justified'=>true,'fields_previewed'=>true,'restricted_audit'=>true,'release_confirmed'=>true,
            'expires_at'=>time()+300,'zone'=>'Australia/Sydney','schedule_only'=>true,'published'=>true];
        foreach (['source'=>$source,'destination'=>$target] as $key=>$app) {
            $c[$key.'_project']=$this->native->projectKey($app);
            $c[$key.'_pack']=$route[$key];
        }
        return [$source,$target,$c];
    }

    private function bind(array &$context,string $alias,string $key): void
    {
        $context['alias_bindings'][$alias]=['active'=>true,'value'=>bin2hex(random_bytes(20)),'subject'=>$key]
            + array_intersect_key($context,array_flip(['purpose','source_install','destination_install','source_business','source_site','expires_at']));
    }
}
