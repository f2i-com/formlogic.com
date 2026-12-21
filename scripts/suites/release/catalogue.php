<?php
declare(strict_types=1);

use FormLogic\Services\Suites\{SuiteCatalogue,SuitePackage,SuiteRoutes};
use FormLogic\Services\Workspace\{MiningContract,WorkspaceService};

if (PHP_SAPI!=='cli' || $argc!==2) exit(1);
$root=realpath($argv[1]);
if (!$root || !str_starts_with($root,realpath(dirname(__DIR__,3).'/.git/workspace').DIRECTORY_SEPARATOR)
    || !is_file($root.'/candidate-build.json') || is_file($root.'/formlogic/backend/.env')) exit(1);
// Run only the static package and declaration checks. Never connect to a database.
foreach (['APP_ENV'=>'testing','DB_HOST'=>'127.0.0.1','DB_PORT'=>'13306','DB_DATABASE'=>'fl_test_'.bin2hex(random_bytes(8))] as $k=>$v) {
    putenv("$k=$v");
    $_ENV[$k]=$v;
}
require_once $root.'/formlogic/backend/vendor/autoload.php';
$release=SuiteCatalogue::release();
$pins=SuitePackage::pins();
$_ENV['WORKSPACE_CONNECTION_EPOCH']=bin2hex(random_bytes(24));
foreach (['DISCOVERY','INSTALL','DELIVERY','OWNER_SETUP','EXTRA_LOOKUPS','PRIVATE_LOOKUPS','REVIEW_INBOX',
    'FINANCE_REVIEW','ASSET_REVIEW','ROSTER_REVIEW','SERVICE_REVIEW','MEDIA_REVIEW','SOURCING_REVIEW',
    'SUPPLEMENTAL_REVIEW','RELEASE_REVIEW','HANDOFF_REVIEW'] as $key) $_ENV['SUITES_'.$key]='1';
foreach (['READ','WRITE','EVENTS'] as $key) $_ENV['WORKSPACE_'.$key]='1';
$all=0;
$blocked=[];
$changes=json_decode(file_get_contents($root.'/candidate-build.json'),true,512,JSON_THROW_ON_ERROR)['changes'];
$identity=[];
$retained=0;
$family=new ReflectionMethod(WorkspaceService::class,'releaseFamily');
$receiver=new ReflectionMethod(WorkspaceService::class,'matchesReceiver');
foreach ($release['routes'] as $id=>$route) {
    if (!preg_match('/^C\d{3}$/D',$id)) continue;
    $versions=[];
    foreach (['source','destination'] as $side) $versions[$side]=$pins[$release['apps'][$route[$side]]['slug']]['version'];
    [$a,$b]=array_values($versions);
    $cap=SuiteRoutes::capability($id,$a,$b);
    if (!$cap['ready'] || $cap['requiredVersions']!==$versions) {
        $blocked[$id]=[$a,$b,$cap['reason']];
        continue;
    }
    if ($cap['enabled'] || SuiteRoutes::capability($id,$a,'999.0.0')['ready']
        || SuiteRoutes::capability($id,'999.0.0',$b)['ready']) throw new RuntimeException("Unsafe version fallback $id");
    $_ENV['SUITES_DELIVERY']='0';
    if (SuiteRoutes::capability($id,$a,$b)['ready']) throw new RuntimeException("Delivery switch $id");
    $_ENV['SUITES_DELIVERY']='1';
    // The version matrix alone cannot verify an installed app's named adapter.
    // Exercise the same pair checks as the wizard for each affected older recipe.
    if ($cap['recipe']) {
        $recipe=$cap['recipe'];
        $contract=MiningContract::recipe($recipe);
        $affected=false;
        foreach ($versions as $side=>$version) {
            $code=$route[$side];
            $slug=$release['apps'][$code]['slug'];
            if (!isset($changes[$slug])) continue;
            $affected=true;
            if (!isset($identity[$slug])) {
                $zip=new ZipArchive();
                if ($zip->open("$root/catalogue/$code/pack/$slug.softn")!==true) throw new RuntimeException($slug);
                $manifest=json_decode($zip->getFromName('manifest.json'),true,512,JSON_THROW_ON_ERROR);
                $zip->close();
                $identity[$slug]=MiningContract::identity($manifest) ?? throw new RuntimeException("Unrecognised package $slug");
            }
            $instance=['type'=>$identity[$slug],'version'=>$version];
            $ok=$side==='source' ? $family->invoke(null,$recipe,$instance)===$contract['source']
                : $receiver->invoke(null,$recipe,$contract,$instance);
            if (!$ok) throw new RuntimeException("Incompatible installed family $id $side $slug");
        }
        if ($affected) $retained++;
    }
    $all++;
}
if ($retained!==108) throw new RuntimeException("Unexpected number of affected wizard routes $retained");
echo "$retained existing wizard recipes match changed guest manifests.\n";
echo "$all exact route declarations, held for manual consent. ".json_encode($blocked)."\n";
exit($all===450?0:1);
