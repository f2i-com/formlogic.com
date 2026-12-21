<?php
declare(strict_types=1);

// php scripts/suites/release/authority-native.php --stage .git/workspace/authoritiesFinal13 [--candidate .git/workspace/rc37]
use FormLogic\Services\NativeAppService;
use FormLogic\Services\SuiteSetup\AuthorityForms;
use FormLogic\Services\Workspace\PolicyFailure;
use FormLogic\Tests\Suites\AuthorityFixtures;

if (PHP_SAPI!=='cli') exit(1);
$root=dirname(__DIR__,3);
require "$root/formlogic/backend/vendor/autoload.php";
require_once __DIR__.'/authority-fixtures.php';

function verifyNativeForm(bool $ok,string $detail): void
{
    if (!$ok) throw new RuntimeException($detail);
}

function postNativeForm(NativeAppService $native,string $app,string $owner,string $path,array $body,string $key,
    bool $staff=false): array
{
    $who=['appId'=>$app,'userId'=>$staff?'member-123':$owner,'roleId'=>$staff?'staff':'owner'];
    $res=$native->containerRequest($app,['method'=>'POST','path'=>$path,'query'=>'',
        'headers'=>(object)['content-type'=>'application/json','idempotency-key'=>$key],
        'bodyBase64'=>base64_encode(json_encode($body,JSON_THROW_ON_ERROR))],
        $who+['authenticated'=>true,'userRole'=>$who['roleId'],'formlogic'=>$who],1,[],true);
    $text=base64_decode($res['bodyBase64']);
    verifyNativeForm(in_array($res['status'],$staff?[403]:[200,201],true),"$path HTTP {$res['status']} ".substr($text,0,320));
    return json_decode($text,true,32,JSON_THROW_ON_ERROR);
}

function rejectsForm(callable $fn): void
{
    try { $fn(); } catch (PolicyFailure $e) { return; }
    throw new RuntimeException('Invalid form accepted');
}

$opts=getopt('',['stage:','candidate:','only:']);
$stage=realpath($opts['stage']??'missing');
$base=realpath($opts['candidate']??$opts['stage']??'missing');
verifyNativeForm($stage && $base && is_dir($base.'/catalogue'),'Provide original --stage and optional --candidate');
$dir=sys_get_temp_dir().'/fl-workspace-'.bin2hex(random_bytes(10));
verifyNativeForm(mkdir($dir,0700),'Create private temporary root');
putenv('WORKSPACE_TEST_ROOT='.$dir);
putenv('APP_ENV=testing');
putenv('FORMLOGIC_AUTHORITY_STAGE='.$stage);
$read=fn($f)=>json_decode(file_get_contents($f),true,64,JSON_THROW_ON_ERROR);
$cases=$read("$root/docs/suites/authority-trials.json")['cases'];
if (isset($opts['only'])) $cases=array_intersect_key($cases,array_flip(explode(',',$opts['only'])));
verifyNativeForm(count($cases)>0,'Select a source authority');
$native=new NativeAppService("$dir/apps");
$owner='owner-'.bin2hex(random_bytes(8));
$failures=[];
$homes=[];
foreach ($cases as $id=>$case) {
    $app=bin2hex(random_bytes(16));
    $homes[]=hash('sha256',$app);
    try {
        $pack=$case['source'];
        $folder="$base/catalogue/$pack/pack";
        $info=$read("$folder/pack.json");
        $archive=$folder.'/'.$info['softnArchive'];
        $sha=isset($opts['candidate'])?$read("$base/docs/connections/schemas/$pack.json")['staged_archive_sha256']:$case['sourceArchive'];
        verifyNativeForm(basename($archive)===$info['softnArchive'] && $info['softnArchiveSha256']===$sha
            && hash_file('sha256',$archive)===$sha,"Changed candidate $pack");
        $native->install($app,NativeAppService::extractProjectFromArchive($archive),0);
        $native->ownedBy($app,$owner);
        $r=$native->containerRequest($app,['method'=>'GET','path'=>'/api/bootstrap','query'=>'','headers'=>(object)[],'bodyBase64'=>''],
            ['appId'=>$app,'userId'=>$owner,'roleId'=>'owner','authenticated'=>true],1,[],true);
        verifyNativeForm($r['status']===200,"$pack bootstrap ".substr(base64_decode($r['bodyBase64']),0,240));
        [$input,$form]=$native->withDatabase($app,static function(PDO $db) use ($id,$app,$owner) {
            $input=AuthorityFixtures::seed($id,$db,$owner,$app);
            $choices=AuthorityForms::choices($id,$db);
            verifyNativeForm(count($choices)===1 && $choices[0]['id']===$input['source'],'Invalid source choices');
            rejectsForm(fn()=>AuthorityForms::describe($id,$db,'missing'));
            $form=AuthorityForms::describe($id,$db,$input['source']);
            verifyNativeForm(!preg_match('/Private (?:manuscript|chapter)|Private[-.].*docx|Confidential|LOCAL ONLY|Owner-Release|file_name|manifest_json|internal_notes/i',
                json_encode([$form,$choices])),'Disclosure');
            return [$input,$form];
        },true);
        $prepare=fn($answers)=>AuthorityForms::body($id,$form,$answers,$input['expires'],$input['evidence']);
        $answer=$input['answers'];
        rejectsForm(fn()=>$prepare(['unexpected'=>'bad']+$answer));
        rejectsForm(fn()=>AuthorityForms::body($id,$form,$answer,time()+8*86400,$input['evidence']));
        rejectsForm(fn()=>AuthorityForms::body($id,$form,$answer,time()-1,$input['evidence']));
        rejectsForm(fn()=>AuthorityForms::body($id,$form,$answer,$input['expires'],'signed file'));
        rejectsForm(fn()=>AuthorityForms::body($id,['version'=>0]+$form,$answer,$input['expires'],$input['evidence']));
        if ($id==='C176') {
            rejectsForm(fn()=>$prepare(['plot_code'=>'lowercase']+$answer));
            rejectsForm(fn()=>$prepare(['utc_offset_minutes'=>840]+$answer));
        }
        if ($id==='C260') {
            rejectsForm(fn()=>$prepare(['edition_ref'=>strtolower($answer['proof_ref'])]+$answer));
            rejectsForm(fn()=>$prepare(['approved_at'=>'2000-05-03T12:00:00Z']+$answer));
        }
        if ($id==='C281') {
            rejectsForm(fn()=>$prepare(['award_ref'=>strtolower($input['evidence'])]+$answer));
            rejectsForm(fn()=>$prepare(['signed_at'=>'2000-05-03T12:00:00Z']+$answer));
            rejectsForm(fn()=>$prepare(['delivery_date'=>gmdate('Y-m-d')]+$answer));
        }
        foreach ($form['fields'] as $f) {
            $field=$f['key'];
            rejectsForm(fn()=>$prepare(array_diff_key($answer,[$field=>1])));
            $bad=match ($f['type']) {
                'integer'=>[$f['min']-1,$f['max']+1,'3',3.5],
                'check'=>[false,1,'true'],
                'date'=>['2025-02-30','2001-01-01'],
                'instant'=>['2026-02-30T01:02:03Z','12:30','2090-01-01T01:02:03Z'],
                'text'=>['','has spaces','../bad'],
            };
            foreach ($bad as $value) rejectsForm(fn()=>$prepare([$field=>$value]+$answer));
        }
        $body=$prepare($answer);
        $key=bin2hex(random_bytes(12));
        postNativeForm($native,$app,$owner,$form['path'],$body,'staff-'.$key,true);
        $ok=postNativeForm($native,$app,$owner,$form['path'],$body,$key);
        $release=AuthorityForms::result($id,$ok);
        $retry=postNativeForm($native,$app,$owner,$form['path'],$body,$key);
        verifyNativeForm(AuthorityForms::result($id,$retry)===$release && ($retry['replayed']??$retry['idempotent_replay']??false),
            'Issue replay mismatch');
        $current=$native->withDatabase($app,static fn(PDO $db)=>$db->query('SELECT * FROM suite_active_authorities')->fetchAll(PDO::FETCH_ASSOC),true);
        verifyNativeForm(count($current)===1 && (string)$current[0]['id']===$release && $current[0]['app_id']===$app
            && ($current[0]['actor_id']??$current[0]['created_by'])===$owner,'Issue scope');
        $withdraw=AuthorityForms::withdrawal($id,$form,$release,$current[0]['version'],'TEST-VOID-01');
        postNativeForm($native,$app,$owner,$withdraw['path'],$withdraw['body'],'revoke-'.$key);
        verifyNativeForm(!$native->withDatabase($app,static fn(PDO $db)=>$db->query('SELECT 1 FROM suite_active_authorities')->fetchColumn(),true),
            'Still active after withdrawal');
        echo "$id $pack native owner issue, exact replay, staff denial, scope and withdrawal passed\n";
    } catch (Throwable $e) {
        $failures[]=$id;
        fwrite(STDERR,"$id failed ".$e->getMessage()." at ".$e->getFile().':'.$e->getLine().PHP_EOL);
    } finally {
        unset($e);
        gc_collect_cycles();
        $native->remove($app);
    }
}
// The runtime also maintains per-app lock files outside the native application directories.
$slots="$dir/apps/.runtime-slots";
foreach ($homes as $hash) {
    foreach (["$slots/$hash.owner","$slots/$hash-0.lock"] as $name) {
        if (is_file($name)) unlink($name);
    }
}
$account=substr(hash('sha256',$owner),0,32);
foreach (["$slots/0.lock","$slots/owner-$account-0.lock","$dir/apps/.node-version.json"] as $name) if (is_file($name)) unlink($name);
foreach ([$slots,"$dir/apps",$dir] as $folder) if (is_dir($folder)) verifyNativeForm(rmdir($folder),'Unexpected runtime file');
verifyNativeForm($failures===[],'Failed '.implode(',',$failures));
