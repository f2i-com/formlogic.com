<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\SoftnPackCatalog;
use FormLogic\Services\Suites\SuitePackage;
use PHPUnit\Framework\Attributes\DataProvider;
use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../scenarios/InstalledScenarioFixture.php';

/** Isolated guest API acceptance sections. This is not a browser or connection receipt. */
final class GuestWorkloadsTest extends TestCase
{
    use InstalledScenarioFixture;

    public static function cases(): iterable
    {
        foreach (json_decode(getenv('GUEST_TEST_CASES'),true,32,JSON_THROW_ON_ERROR) as $id=>$cases) {
            yield $id=>[$id,$cases];
        }
    }

    #[DataProvider('cases')]
    public function testApp(string $id,array $targets): void
    {
        $base=realpath((string)getenv('GUEST_API_SOURCE'));
        self::assertNotFalse($base);
        $suite=$id[0]==='S';
        $apps=$suite?$this->provision($id):[];
        $failed=[];
        foreach ($targets as $code=>$fingerprint) {
            self::assertMatchesRegularExpression('/^FL-[0-9]{3}$/D',$code);
            $path="$base/$code/tests/container-suite.mjs";
            self::assertSame($fingerprint,hash('sha256',str_replace("\r\n","\n",file_get_contents($path))));
            $dir=getenv('FORMLOGIC_TEST_CATALOGUE')."/$code/pack";
            $pack=json_decode(file_get_contents("$dir/pack.json"),true,32,JSON_THROW_ON_ERROR);
            self::assertSame($pack['version'],SuitePackage::pins()[$pack['slug']]['version']);
            self::assertSame($pack['softnArchiveSha256'],hash_file('sha256',"$dir/".$pack['softnArchive']));
            if (!$suite) {
                $install=(new SoftnPackCatalog())->buildInstallablePack($pack['slug'],'softn_only');
                $apps[$code]=$this->pack->importPack($install,$this->user,approvedConnectorGrants:[])['apps'][0]['id'];
            }
            $app=$apps[$code];
            self::assertNotEmpty($app);
            // Records some of the apps' own tests work with. A real install starts without them, so add them by hand.
            $records="$base/$code/tests/starting-records.sql";
            if (is_file($records)) {
                $this->native->withDatabase($app,static fn(PDO $db)=>$db->exec(file_get_contents($records)),true);
            }
            $stock=json_decode(file_get_contents(dirname(__DIR__,3).'/docs/connections/schemas/'.$code.'.json'),true,32,JSON_THROW_ON_ERROR);
            $schema=SuitePackage::pins()[$pack['slug']]['schema'];
            $record=$this->workload($path,$app,(int)$schema,(int)$stock['schema_version']);
            if (empty($record['done']) || $record['fingerprint']!==$fingerprint) {
                $failed[]=$code;
            } else {
                $this->api($app,'/api/bootstrap');
            }
            echo 'Guest '.json_encode(['id'=>$code,'start'=>$id,'version'=>$pack['version'],
                'archive'=>$pack['softnArchiveSha256']]+$record,JSON_THROW_ON_ERROR)."\n";
        }
        self::assertSame([],$failed);
    }

    private function workload(string $source,string $app,int $schema,int $original): array
    {
        $driver=__DIR__.'/guest-api.mjs';
        $p=proc_open(['node','--permission','--allow-fs-read='.$driver,'--allow-fs-read='.$source,$driver,$source,(string)$schema,(string)$original],
            [['pipe','r'],['pipe','w'],['file','php://stderr','w']],$pipes,__DIR__,[
                'PATH'=>getenv('PATH'),'SYSTEMROOT'=>getenv('SYSTEMROOT') ?: '',
                'TEMP'=>sys_get_temp_dir(),'TMP'=>sys_get_temp_dir(),
            ],['bypass_shell'=>true]);
        self::assertIsResource($p);
        $owner=['appId'=>$app,'userId'=>$this->user,'roleId'=>'owner'];
        $completed=null;
        try {
            while (($line=fgets($pipes[1]))!==false) {
                $req=json_decode($line,true,64,JSON_THROW_ON_ERROR);
                if (isset($req['failed']) || isset($req['done'])) {
                    $completed=$req;
                    break;
                }
                self::assertContains($req['method'],['GET','POST','PUT','PATCH','DELETE']);
                [$path,$query]=array_pad(explode('?',$req['path'],2),2,'');
                self::assertMatchesRegularExpression('~^/api/[a-zA-Z0-9_./%-]+$~D',$path);
                self::assertStringNotContainsString('..',$path);
                $headers=array_change_key_case($req['headers']??[]);
                $headers=array_intersect_key($headers,array_flip(['content-type','if-match','idempotency-key','accept']));
                $headers+=['content-type'=>'application/json'];
                $body=isset($req['body'])?json_encode($req['body']===[]?(object)[]:$req['body'],JSON_THROW_ON_ERROR):'';
                $res=$this->native->containerRequest($app,['method'=>$req['method'],'path'=>$path,'query'=>$query,
                    'headers'=>(object)$headers,'bodyBase64'=>base64_encode($body)],
                    $owner+['authenticated'=>true,'userRole'=>'owner','formlogic'=>$owner],1);
                $response=json_encode(array_intersect_key($res,['status'=>1,'bodyBase64'=>1,'headers'=>1]),JSON_THROW_ON_ERROR)."\n";
                self::assertSame(strlen($response),fwrite($pipes[0],$response));
            }
        } finally {
            foreach ($pipes as $pipe) fclose($pipe);
            $exit=proc_close($p);
        }
        self::assertIsArray($completed);
        if (!empty($completed['done'])) self::assertSame(0,$exit);
        return $completed;
    }
}
