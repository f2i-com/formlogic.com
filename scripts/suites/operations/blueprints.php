<?php
declare(strict_types=1);

use FormLogic\Services\Suites\{SuiteCatalogue, SuitePackage, SuiteRoutes};
use FormLogic\Services\Workspace\MiningContract;

// Metadata compiler, guarded CLI only. Never alter the caller's web/worker environment.
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(1);
$host = realpath($argv[1]);
$workspace = realpath(dirname(__DIR__,3).'/.git/workspace');
$api = $host.'/formlogic/backend';
if (!$workspace || !$host || !str_starts_with($host,$workspace.DIRECTORY_SEPARATOR)
    || !is_file($api.'/config/suite-candidate-guard.php') || is_file($api.'/.env')) exit(1);
foreach (['APP_ENV'=>'testing','DB_HOST'=>'127.0.0.1','DB_PORT'=>'13316','DB_DATABASE'=>'fl_test_'.bin2hex(random_bytes(8))]
         as $key=>$value) {
    putenv("$key=$value");
    $_ENV[$key]=$value;
}
require $api.'/vendor/autoload.php';
$flags = ['WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS', ...array_map(
    static fn(string $key): string => 'SUITES_'.$key,
    ['INSTALL','OWNER_SETUP','DELIVERY','REVIEW_INBOX','EXTRA_LOOKUPS','PRIVATE_LOOKUPS','ASSET_REVIEW','SERVICE_REVIEW','ROSTER_REVIEW',
        'MEDIA_REVIEW','SOURCING_REVIEW','FINANCE_REVIEW','SUPPLEMENTAL_REVIEW','RELEASE_REVIEW','HANDOFF_REVIEW'])];
foreach ($flags as $name) $_ENV[$name]='1';
$_ENV['WORKSPACE_CONNECTION_EPOCH']=bin2hex(random_bytes(24));
$_ENV['SUITES_X002_TRIAL']='0';
$catalogue = SuiteCatalogue::release();
$pins = SuitePackage::pins();
$rows = $gates = $contracts = [];
foreach ($catalogue['routes'] as $id=>$design) {
    if ($id[0] !== 'C') continue;
    $versions=[];
    foreach (['source','destination'] as $end) $versions[$end] = $pins[$catalogue['apps'][$design[$end]]['slug']]['version'];
    $args=[$id,...array_values($versions)];
    $cap=SuiteRoutes::runtimeCapability(...$args);
    if (!$cap['ready'] || $cap['enabled'] || $cap['requiredVersions']!==$versions
        || !$cap['supportedFields'] || array_diff($cap['supportedFields'],$design['fields'])) throw new RuntimeException("Review scope $id ".json_encode([$cap,$design["fields"]]));
    $rows[$id]=array_intersect_key($cap,array_flip(['workflow','reviewOnly','partial','requires','supportedFields',
        'requiredVersions','recipe','adapterRevision']));
    $recipe=$cap['recipe'] ? MiningContract::recipe($cap['recipe']) : [];
    $contracts[$id]=['actions'=>$recipe['actions']??[], 'independent'=>!empty($recipe['requiresReviewer']) || !$cap['recipe'],
        'fields'=>$recipe['fields']??[], 'match'=>array_intersect_key($recipe,array_flip(['match','sourceKey','targetKey','relation','scope']))];
    $needed=['WORKSPACE_CONNECTION_EPOCH'];
    foreach ($flags as $flag) {
        $_ENV[$flag]='0';
        $off=SuiteRoutes::runtimeCapability(...$args);
        $_ENV[$flag]='1';
        if (!$off['ready'] || $off['adapterRevision']!==$cap['adapterRevision']) $needed[]=$flag;
    }
    if (!in_array('SUITES_DELIVERY',$needed,true) || !in_array('WORKSPACE_READ',$needed,true)) throw new RuntimeException("Missing gate $id");
    if (!$cap['recipe'] || in_array($id,['C075','C176','C253','C260','C281'],true)) {
        array_push($needed,'SUITES_INSTALL','SUITES_OWNER_SETUP','SUITES_HANDOFF_KEY');
    }
    $gates[$id]=array_values(array_unique($needed));
    $rows[$id]['independent']=$contracts[$id]['independent'];
}
if (count($rows)!==450) throw new RuntimeException('Incomplete catalogue');
echo json_encode(['manifest'=>['catalogue'=>SuiteCatalogue::DIGEST,'pins'=>SuitePackage::DIGEST,
    'adapters'=>SuiteRoutes::releaseDigest(),'routes'=>$rows], 'flags'=>$gates,'contracts'=>$contracts],
    JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
