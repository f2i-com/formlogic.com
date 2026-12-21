<?php
declare(strict_types=1);

use App\AppFactory;
use SlimCompat\Psr7\ServerRequest;
use SoftnKit\Db;

function verify(bool $ok,string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

verify(PHP_SAPI==='cli' && getenv('APP_ENV')==='testing','Use the isolated CLI test harness.');
verify($argc===2 || ($argc===5 && $argv[2]==='--fixture'),'Supply a staged source root and optional --fixture <appId> <database>.');
error_reporting(E_ALL);
set_error_handler(static function(int $severity,string $message,string $file,int $line): never {
    throw new ErrorException($message,0,$severity,$file,$line);
});
$backend=realpath($argv[1].'/backend');
verify($backend!==false && is_file($backend.'/src/SuiteAuthority.php'),'A staged FL-125 backend is required.');
require_once $backend.'/vendor/autoload.php';
foreach (['Calendar','CustodyRepository','DemoSeeder','CustodyController','AppFactory'] as $file) require_once $backend.'/src/'.$file.'.php';
$fixture=$argc===5;
$appId='isolated-custody';
$owner='isolated-owner';
if ($fixture) {
    $appId=$argv[3];
    $owner=(string)getenv('FL_SUITE_FIXTURE_OWNER');
    $root=getenv('WORKSPACE_TEST_ROOT');
    $path=realpath($argv[4]);
    verify(is_string($root) && trim($root)!=='' && $owner!=='' && $appId!=='' && $path!==false && is_file($path)
        && !is_link($argv[4]),'Require an installed, disposable FormLogic test app.');
    $root=realpath($root);
    verify($root!==false && dirname($root)!==$root && str_starts_with($path,$root.DIRECTORY_SEPARATOR),
        'Fixture database is outside WORKSPACE_TEST_ROOT.');
    $probe=new PDO('sqlite:'.$path);
    $probe->exec('PRAGMA query_only=ON');
    verify((int)$probe->query('PRAGMA user_version')->fetchColumn()===3,'Use an installed FL-125 v3 test database.');
    foreach (['sites','trips','samples','containers','receipts','transfers','suite_plot_receipts'] as $table) {
        verify((int)$probe->query("SELECT COUNT(*) FROM $table")->fetchColumn()===0,'Only a fresh test guest may receive the fixture.');
    }
    $probe=null;
} else {
    $path=null;
    $legacy=Db::shared('sqlite::memory:');
    $legacy->ensureMigrated($backend.'/migrations',2,$backend.'/schema.sql');
    verify($legacy->userVersion()===2,'Legacy fixture migration failed.');
    $legacy->execute("UPDATE settings SET org_name='Existing organisation' WHERE id=1");
    $legacy=null;
}

$actor=static function(string $appId,string $user,string $role='owner',bool $demo=false): void {
    $ctx=['appId'=>$appId,'userId'=>$user,'roleId'=>$role,'isOwner'=>$role==='owner','demo'=>$demo];
    foreach (['FORMLOGIC_AUTHENTICATED'=>$user===''?'0':'1','FORMLOGIC_ROLE_ID'=>$role,'FORMLOGIC_USER_ROLE'=>$role,
        'FORMLOGIC_USER_ID'=>$user,'FORMLOGIC_APP_ID'=>$appId,'FORMLOGIC_CONTEXT'=>json_encode($ctx,JSON_THROW_ON_ERROR)] as $name=>$value) {
        putenv($name.'='.$value);
        $_ENV[$name]=$value;
    }
};

$actor($appId,$owner);
$app=AppFactory::create($path);
$db=Db::shared();
verify($db->userVersion()===3,'Required v3 schema was not installed.');
if (!$fixture) verify($db->scalar('SELECT org_name FROM settings WHERE id=1')==='Existing organisation','Migration lost organisation settings.');

$call=static function(string $method,string $uri,?array $body=null,int $status=200,?string $key=null) use ($app): array {
    $headers=['content-type'=>'application/json'];
    if ($key!=='') $headers['idempotency-key']=$key??bin2hex(random_bytes(14));
    $req=new ServerRequest($method,$uri,[],$headers,$body===null?'':json_encode($body,JSON_THROW_ON_ERROR));
    $res=$app->handle($req);
    $text=(string)$res->getBody();
    verify($res->getStatusCode()===$status,"$method $uri expected $status, got ".$res->getStatusCode().' '.substr($text,0,280));
    return json_decode($text,true,64,JSON_THROW_ON_ERROR);
};
$settings=$db->first('SELECT setup_completed,version FROM settings WHERE id=1');
if (!(int)$settings['setup_completed']) {
    $call('POST','/api/setup',['org_name'=>'Site A','version'=>$settings['version'],'load_demo'=>false]);
}
$site=$call('POST','/api/sites',['site_code'=>'SITE-A','name'=>'Site A'],201)['site'];
$trip=$call('POST','/api/trips',['trip_code'=>'TRP-001','site_id'=>$site['id'],'planned_date'=>'2025-12-31'],201)['trip'];
$samples=[];
$codes=[];
foreach ($fixture?[1]:[1,2] as $number) {
    $sample=$call('POST','/api/samples',['trip_id'=>$trip['id'],'sample_code'=>'SAMPLE-00'.$number,'collected_date'=>'2025-12-31',
        'collected_time'=>'09:00','sampler_name'=>'Private sampler','field_ph_x100'=>705],201)['sample'];
    $samples[]=$sample;
    $code='CNT-00'.$number;
    $call('POST','/api/containers',['sample_id'=>$sample['id'],'container_code'=>$code],201);
    $codes[]=$code;
}
$intake=$call('POST','/api/trips/'.$trip['id'].'/receipts',['received_date'=>'2026-01-01','received_by'=>'Private recipient',
    'lab_job_ref'=>'PrivateJob','received_container_codes'=>array_reverse($codes),'lab_report_url'=>'https://example.org/Private'],201)['receipt'];
$load=static function(string $sampleId) use ($db,$intake): array {
    $body=$db->first('SELECT site_id,site_version,trip_id,trip_version,sample_id,sample_version,receipt_id,receipt_version,
        manifest_json FROM suite_eligible_receipts WHERE sample_id=? AND receipt_id=?',[$sampleId,$intake['id']]);
    verify(is_array($body),'Complete, matching receipt required.');
    $body['manifest']=json_decode($body['manifest_json'],true,8,JSON_THROW_ON_ERROR);
    unset($body['manifest_json']);
    return $body+['plot_code'=>'PLOT-001','received_at'=>'2026-01-01T14:00:00Z','utc_offset_minutes'=>0,
        'evidence_ref'=>'OWNER-RECEIPT-001','confirm_measurement'=>true,'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+172800)];
};
$body=$load($samples[0]['id']);
$pathApi='/api/suite/plot-receipts';
$total=static fn()=> (int)$db->scalar('SELECT COUNT(*) FROM suite_active_authorities');
verify($total()===0,'Intake on its own must never authorise a plot receipt.');

if (!$fixture) {
    $actor($appId,'','member');
    $call('POST',$pathApi,$body,401);
    $actor($appId,'staff','field_officer');
    $call('POST',$pathApi,['role'=>'owner']+$body,403);
    $actor($appId,$owner,'owner',true);
    $call('POST',$pathApi,$body,403);
    $actor('',$owner);
    $call('POST',$pathApi,$body,403);
    $actor($appId,$owner);
    $call('POST',$pathApi,$body,422,'');
    foreach ([['manifest'=>[]],['manifest'=>['bad']],['plot_code'=>'pot'],['plot_code'=>'PLOT!'],['plot_code'=>''],
        ['confirm_measurement'=>false],['evidence_ref'=>''],['app_id'=>'wrong'],['sample_version'=>'1'],['field_ph_x100'=>710],
        ['expires_at'=>'2020-01-01T00:00:00Z'],['expires_at'=>'2090-02-31T00:00:00Z'],['received_at'=>'2090-02-01T00:00:00Z'],
        ['received_at'=>'2026-01-01'],['received_at'=>'2026-02-30T01:01:01Z'],['utc_offset_minutes'=>'0'],['utc_offset_minutes'=>841]] as $change) {
        $call('POST',$pathApi,$change+$body,422);
    }
    foreach (['site','trip','sample','receipt'] as $name) {
        $call('POST',$pathApi,[$name.'_version'=>$body[$name.'_version']+1]+$body,409);
        $call('POST',$pathApi,[$name.'_id'=>'other']+$body,409);
    }
    $call('POST',$pathApi,['received_at'=>'2025-12-31T23:59:59Z']+$body,409);
    $call('POST',$pathApi,['utc_offset_minutes'=>660]+$body,409);
    $call('POST',$pathApi,['manifest'=>[$body['manifest'][0]]]+$body,409);
    $stale=$body;
    $stale['manifest'][1]['container_version']++;
    $call('POST',$pathApi,$stale,409);
    verify($total()===0,'A rejected plot receipt was recorded.');
}
$snapshot=static function() use ($db): string {
    $hash=hash_init('sha256');
    foreach (['sites','trips','samples','containers','receipts','transfers'] as $table) {
        hash_update($hash,serialize($db->query("SELECT * FROM $table ORDER BY id")));
    }
    return hash_final($hash);
};
$old=$snapshot();
$out=$call('POST',$pathApi,$body,201,'receipt-1');
$receipt=$out['release'];
verify($receipt['status']==='active' && $receipt['version']===1 && $receipt['app_id']===$appId && $total()===1
    && $receipt['plot_code']==='PLOT-001' && $receipt['received_at']==='2026-01-01T14:00:00Z' && $receipt['sample_code']==='SAMPLE-001'
    && !str_contains(json_encode($receipt,JSON_THROW_ON_ERROR),'Private') && $snapshot()===$old,'Incorrect receipt or guest mutation.');
$allowed=$db->first('SELECT * FROM suite_active_authorities WHERE app_id=? AND id=?',[$appId,$receipt['id']]);
verify($allowed['evidence_ref']===$body['evidence_ref'] && json_decode($allowed['manifest_json'],true,8,JSON_THROW_ON_ERROR)===$body['manifest']
    && !array_intersect(['field_ph_x100','lab_report_url','received_by','field_temp_x10','lab_job_ref'],array_keys($allowed))
    && !str_contains(json_encode($allowed,JSON_THROW_ON_ERROR),'Private'),'Unexpected disclosure in source view.');
if ($fixture) {
    echo json_encode($receipt,JSON_THROW_ON_ERROR).PHP_EOL;
    exit;
}

$uri=$pathApi.'/'.$receipt['id'];
$revoke=['version'=>1,'revocation_ref'=>'WITHDRAWN-01'];
$replay=$call('POST',$pathApi,$body,201,'receipt-1');
verify($replay['replayed'] && $receipt===$replay['release'] && $total()===1,'Duplicate plot receipt.');
$call('POST',$pathApi,['plot_code'=>'PLOT-002']+$body,409,'receipt-1');
$call('POST',$pathApi,$body,409,'different-key');
$other=$load($samples[1]['id']);
$call('POST',$pathApi,['received_at'=>'2026-01-01T15:00:00Z','plot_code'=>'PLOT-002']+$other,409);
$actor('other-app',$owner);
$call('GET',$uri,null,404);
$call('POST',$uri.'/revoke',$revoke,404);
$actor($appId,'field','field_officer');
$call('GET',$uri,null,403);
$call('POST',$uri.'/revoke',$revoke,403);
$actor($appId,$owner);
$call('POST',$uri.'/revoke',['version'=>2]+$revoke,409);
verify($call('GET',$uri)['release']===$receipt,'Unauthorised revocation.');
$revoked=$call('POST',$uri.'/revoke',$revoke,200,'withdraw-1')['release'];
verify($revoked['status']==='revoked' && $revoked['version']===2 && $total()===0,'Revocation did not take effect.');
verify($call('POST',$uri.'/revoke',$revoke,200,'withdraw-1')['replayed'],'Revocation retry failed.');
verify($call('POST',$pathApi,$body,201,'receipt-1')['release']['status']==='revoked','Replay revived permission.');
$call('POST',$uri.'/revoke',$revoke,409,'withdraw-again');
verify($snapshot()===$old,'Authority workflow changed custody records.');

$replacement=$call('POST',$pathApi,['evidence_ref'=>'OWNER-RECEIPT-002','received_at'=>'2025-12-31T14:00:00Z',
    'utc_offset_minutes'=>660]+$body,201,'receipt-2')['release'];
$newUri=$pathApi.'/'.$replacement['id'];
verify($replacement['id']!==$receipt['id'] && $total()===1,'Replacement at valid local date not accepted.');
$invalid=["UPDATE sites SET status='archived'","UPDATE samples SET status='void'","UPDATE receipts SET is_demo=1",
    "UPDATE trips SET status='cancelled'","UPDATE trips SET status='partial_receipt'","UPDATE containers SET status='void'",
    "UPDATE containers SET missing_flag=1","UPDATE containers SET custody_status='escalated'",
    "UPDATE containers SET received_receipt_id='other'","UPDATE receipts SET received_count=1",
    "UPDATE receipts SET received_codes_json='bad JSON'","UPDATE receipts SET received_codes_json='[\"CNT-001\",\"CNT-001\"]'",
    "UPDATE receipts SET received_codes_json='[\"CNT-001\",\"cnt-002\"]'","UPDATE receipts SET received_codes_json='[\"CNT-001\",\"OTHER\"]'",
    "UPDATE receipts SET received_codes_json='[\"CNT-001\"]'","UPDATE receipts SET unexpected_codes_json='[\"OTHER\"]'",
    "UPDATE receipts SET missing_codes_json='[\"CNT-002\"]'","UPDATE receipts SET missing_count=1","UPDATE receipts SET mismatched_count=1",
    "UPDATE receipts SET received_date='2026-01-02'","UPDATE settings SET setup_completed=0",
    "UPDATE containers SET version=version+1 WHERE container_code='CNT-002'","UPDATE samples SET version=version+1 WHERE sample_code='SAMPLE-002'"];
foreach (['sites','samples','trips','receipts','containers'] as $table) $invalid[]="UPDATE $table SET version=version+1";
foreach ($invalid as $change) {
    $db->execRaw('SAVEPOINT perturb');
    $db->execRaw($change);
    verify($total()===0 && $call('GET',$newUri)['release']['status']==='stale',"Stale custody accepted for $change.");
    $db->execRaw('ROLLBACK TO perturb');
    $db->execRaw('RELEASE perturb');
    verify($total()===1,'Recovery failed.');
}
$db->execute("UPDATE suite_plot_receipts SET created_at='2026-01-01T01:00:00Z',expires_at='2026-01-02T00:00:00Z' WHERE id=?",[$replacement['id']]);
verify($total()===0 && $call('GET',$newUri)['release']['status']==='expired','Expired proof was still usable.');
$call('POST',$newUri.'/revoke',$revoke);
verify($snapshot()===$old,'Unexpected change to custody data.');
$final=$call('POST',$pathApi,$body,201,'receipt-3')['release'];
$call('POST','/api/receipts/'.$intake['id'].'/void',['reason'=>'Test correction']);
verify($total()===0 && $call('GET',$pathApi.'/'.$final['id'])['release']['status']==='stale','Intake void did not withdraw proof.');
$call('POST',$pathApi,$body,409,'receipt-4');
verify($db->query('PRAGMA foreign_key_check')===[],'Broken authority foreign key.');
echo "FL-125 exact custody, receipt instant, owner, plot scope, revision, expiry, void and revocation checks passed.".PHP_EOL;
