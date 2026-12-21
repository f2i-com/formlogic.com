<?php
declare(strict_types=1);

use Fl202\AppFactory;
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
verify($backend!==false && is_file($backend.'/src/SuiteAuthority.php'),'A staged FL-202 backend is required.');
require_once $backend.'/vendor/autoload.php';
require_once $backend.'/src/AppFactory.php';
$fixture=$argc===5;
$appId='isolated-photo-studio';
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
    verify((int)$probe->query('PRAGMA user_version')->fetchColumn()===3,'Use an installed FL-202 v3 test database.');
    foreach (['sessions','galleries','previews','selections','suite_print_releases'] as $table) {
        verify((int)$probe->query("SELECT COUNT(*) FROM $table")->fetchColumn()===0,'Only a fresh test guest may receive the fixture.');
    }
    $probe=null;
} else {
    $path=null;
    $legacy=Db::shared('sqlite::memory:');
    $legacy->ensureMigrated($backend.'/migrations',2,$backend.'/schema.sql');
    verify($legacy->userVersion()===2,'Legacy fixture migration failed.');
    $legacy->execute("UPDATE settings SET studio_name='Existing studio' WHERE id=1");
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
if (!$fixture) verify($db->scalar('SELECT studio_name FROM settings WHERE id=1')==='Existing studio','Migration lost studio settings.');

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
    $call('POST','/api/setup',['studio_name'=>'Site A','version'=>$settings['version'],'load_demo'=>false]);
}
$package=$call('POST','/api/packages',['package_code'=>'P-TEST','name'=>'Studio test','included_images'=>1,
    'extra_image_cents'=>100,'base_price_cents'=>1000,'preview_long_edge'=>1600],201)['package'];
$session=$call('POST','/api/sessions',['package_id'=>$package['id'],'session_code'=>'S-TEST','client_name'=>'Private client',
    'session_title'=>'Private session','session_type'=>'portrait','shoot_date'=>'2026-01-01','owner_user_id'=>'fixture-client'],201)['session'];
$gallery=$call('POST','/api/galleries',['session_id'=>$session['id'],'gallery_code'=>'G-TEST','title'=>'Private proofing',
    'selection_deadline'=>'2090-01-01'],201)['gallery'];
$images=[];
foreach ([1,2] as $i) {
    $images[]=$call('POST','/api/previews',['gallery_id'=>$gallery['id'],'preview_code'=>'PV-'.$i,
        'original_filename'=>'private-'.$i.'.CR3','sequence_no'=>$i,'width_px'=>900,'height_px'=>1200],201)['preview'];
}
$galleryPath='/api/galleries/'.$gallery['id'];
$call('POST',$galleryPath.'/publish',['version'=>$gallery['version']]);
$actor($appId,'fixture-client','member');
$selected=[];
foreach ($images as $image) {
    $selected[]=$call('POST','/api/selections',['gallery_id'=>$gallery['id'],'preview_id'=>$image['id']],201)['selection'];
}
$extra=$selected[1];
verify($extra['approval_status']==='pending_approval','Expected the additional selection to await separate approval.');
$call('POST','/api/selections/'.$extra['id'].'/approve-extra',['version'=>$extra['version'],'approval_reason'=>'Explicit extra selection.']);
$actor($appId,$owner);
$current=$call('GET',$galleryPath)['gallery'];
$call('POST',$galleryPath.'/lock',['version'=>$current['version']]);
$body=$db->first('SELECT selection_id,selection_version,gallery_id,gallery_version,preview_id,preview_version,
    session_id,session_version FROM suite_eligible_selections WHERE selection_id=?',[$extra['id']]);
verify(is_array($body),'A locked gallery and approved selection are required.');
$body+=['print_size'=>'A4','unit'=>'prints','quantity'=>3,'evidence_ref'=>'OWNER-RELEASE-001','confirm_authority'=>true,
    'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+172800)];
$pathApi='/api/suite/print-releases';
$total=static fn()=> (int)$db->scalar('SELECT COUNT(*) FROM suite_active_authorities');
verify($total()===0,'An image selection alone must never authorise printing.');

if (!$fixture) {
    $actor($appId,'','member');
    $call('POST',$pathApi,$body,401);
    $actor($appId,'staff','staff');
    $call('POST',$pathApi,['role'=>'owner']+$body,403);
    $actor($appId,$owner,'owner',true);
    $call('POST',$pathApi,$body,403);
    $actor('',$owner);
    $call('POST',$pathApi,$body,403);
    $actor($appId,$owner);
    $call('POST',$pathApi,$body,422,'');
    foreach ([['quantity'=>0],['quantity'=>10001],['quantity'=>'3'],['quantity'=>1.5],['unit'=>'boxes'],['print_size'=>'pixels'],
        ['confirm_authority'=>false],['evidence_ref'=>''],['app_id'=>'other'],['selection_version'=>'2'],
        ['expires_at'=>'2020-01-01T00:00:00Z'],['expires_at'=>'2090-02-31T00:00:00Z']] as $change) {
        $call('POST',$pathApi,$change+$body,422);
    }
    foreach (['selection','gallery','preview','session'] as $name) {
        $call('POST',$pathApi,[$name.'_version'=>$body[$name.'_version']+1]+$body,409);
    }
    $call('POST',$pathApi,['selection_id'=>$selected[0]['id']]+$body,409);
    $call('POST',$pathApi,['preview_id'=>$images[0]['id']]+$body,409);
    verify($total()===0,'A rejected print release was recorded.');
}
$snapshot=static function() use ($db): string {
    $hash=hash_init('sha256');
    foreach (['sessions','galleries','previews','selections','edits'] as $table) {
        hash_update($hash,serialize($db->query("SELECT * FROM $table ORDER BY id")));
    }
    return hash_final($hash);
};
$old=$snapshot();
$out=$call('POST',$pathApi,$body,201,'print-release-1');
$receipt=$out['release'];
verify($receipt['status']==='active' && $receipt['version']===1 && $receipt['app_id']===$appId && $total()===1
    && $receipt['width_mm']===210 && $receipt['height_mm']===297 && $receipt['quantity']===3 && $receipt['unit']==='prints'
    && !str_contains(json_encode($receipt,JSON_THROW_ON_ERROR),'Private') && $snapshot()===$old,'Invalid scope or guest mutation.');
if ($fixture) {
    echo json_encode($receipt,JSON_THROW_ON_ERROR).PHP_EOL;
    exit;
}

$uri=$pathApi.'/'.$receipt['id'];
$revoke=['version'=>1,'revocation_ref'=>'WITHDRAWN-01'];
$replay=$call('POST',$pathApi,$body,201,'print-release-1');
verify($replay['replayed'] && $receipt===$replay['release'] && $total()===1,'Duplicate print release.');
$call('POST',$pathApi,['quantity'=>4]+$body,409,'print-release-1');
$call('POST',$pathApi,$body,409,'different-key');
$actor('another-studio',$owner);
$call('GET',$uri,null,404);
$call('POST',$uri.'/revoke',$revoke,404);
$actor($appId,'fixture-client','member');
$call('GET',$uri,null,403);
$call('POST',$uri.'/revoke',$revoke,403);
$actor($appId,$owner);
$call('POST',$uri.'/revoke',['version'=>2]+$revoke,409);
verify($call('GET',$uri)['release']===$receipt,'Unauthorised revocation.');
$revoked=$call('POST',$uri.'/revoke',$revoke,200,'withdraw-1')['release'];
verify($revoked['status']==='revoked' && $revoked['version']===2 && $total()===0,'Revocation did not take effect.');
verify($call('POST',$uri.'/revoke',$revoke,200,'withdraw-1')['replayed'],'Revocation retry failed.');
verify($call('POST',$pathApi,$body,201,'print-release-1')['release']['status']==='revoked','Replay revived permission.');
$call('POST',$uri.'/revoke',$revoke,409,'withdraw-again');
verify($snapshot()===$old,'Authority workflow changed studio records.');

$replacement=$call('POST',$pathApi,['evidence_ref'=>'OWNER-RELEASE-002']+$body,201,'print-release-2')['release'];
$newUri=$pathApi.'/'.$replacement['id'];
verify($replacement['id']!==$receipt['id'] && $total()===1,'New authority needs its own identity.');
foreach (['selections','galleries','previews','sessions'] as $table) {
    $db->execRaw("UPDATE $table SET version=version+1");
    verify($total()===0 && $call('GET',$newUri)['release']['status']==='stale',"Stale $table revision accepted.");
    $db->execRaw("UPDATE $table SET version=version-1");
}
$db->execute("UPDATE suite_print_releases SET created_at='2020-01-01T00:00:00Z',expires_at='2020-01-02T00:00:00Z' WHERE id=?",[$replacement['id']]);
verify($total()===0 && $call('GET',$newUri)['release']['status']==='expired','Expired release was still usable.');
$call('POST',$newUri.'/revoke',$revoke);
verify($db->query('PRAGMA foreign_key_check')===[],'Broken authority foreign key.');
echo "FL-202 print release scope, owner checks, retries, expiry, revocation and migration passed.".PHP_EOL;
