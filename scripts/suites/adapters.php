<?php
declare(strict_types=1);

/**
 * Offline release compiler. The numbered connection ledger can narrow the
 * existing host registry. It cannot register a reader, handler, SQL or grant.
 */
use FormLogic\Services\Workspace\{MiningContract,RouteCatalogue,AvSession,HallSession};
$root = dirname(__DIR__, 2);
$api = $root.'/formlogic/backend';
require "$api/vendor/autoload.php";
$read = static fn(string $file) => json_decode(file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
$check = static function(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$ledger = $read("$root/docs/connections/ledger.json");
$catalogue = $read("$api/resources/suites/catalogue.v1.json");
$check($catalogue['baseline'] === $ledger['design_sha256'], 'Release baseline mismatch');
$aliases = ['C156'=>'rebuild','C159'=>'road','C161'=>'stockpile','C162'=>'stockpile'];
$consents = ['C156'=>'assessment','C157'=>'completionEvidence','C159'=>'roadRequest',
    'C161'=>'stockPair','C162'=>'stockPair'];
foreach (AvSession::ROUTES as $id) $consents[$id]='avSessions';
foreach (HallSession::ROUTES as $id) $consents[$id]='hallSessions';
$recipes = MiningContract::recipes();
$out = [];
foreach ($ledger['connections'] as $row) {
    $id = $row['id'];
    $spec = RouteCatalogue::entry($id);
    $item = $catalogue['routes'][$id];
    foreach (['source','destination','fields','policies','mode','purpose'] as $key) {
        $check($item[$key] === $spec[$key] && $row[$key] === $spec[$key], "$id $key drift");
    }
    $check(!$item['enabled'] && !$row['enabled'] && !isset($out[$id]), "$id release state");
    $name = $aliases[$id] ?? $id;
    $recipe = $recipes[$name] ?? null;
    $check(($recipe !== null) === isset($row['runtime']), "$id registration drift");
    $check($item['workflow'] === ($row['runtime'] ?? null) && $item['stage'] === $row['stage'], "$id stage");
    $check(!$row['eligible'] || ($row['stage']==='eligible' && $recipe && $row['approval']), "$id eligibility");
    $check(!array_diff(array_keys($row['paths']), $row['fields']), "$id projection");
    $check(!$recipe || ($row['installed_pair'] && ($row['mode']==='Lookup') === ($recipe['lookup'] ?? false)), "$id support");
    // The C271 ledger keeps the incident number in the explanatory path
    // inventory. It is explicitly excluded as a fault classification.
    $supported = array_keys($row['paths']);
    if ($id==='C271') {
        $check(str_starts_with($row['paths']['fault_code'], 'excluded ') &&
            !in_array('fault_code',$recipe['fields'],true), 'Review the C271 fault classification');
        $supported = array_diff($supported,['fault_code']);
    }
    $out[$id] = [
        'source'=>$row['source'], 'destination'=>$row['destination'], 'workflow'=>$item['workflow'],
        'stage'=>$row['stage'], 'recipe'=>$recipe ? $name : null, 'consent'=>$consents[$id] ?? null,
        'versions'=>$row['installed_pair'], 'eligible'=>$row['eligible'], 'fields'=>$row['fields'],
        'supported'=>array_values(array_intersect($row['fields'], $supported)),
        'owner'=>$row['owner'], 'fingerprint'=>$row['fingerprint'],
        'recipeDigest'=>$recipe ? hash('sha256', MiningContract::canonical($recipe)) : null,
        'tests'=>$row['tests'],
    ];
}
$extensions = $read("$api/resources/workspace/suite-extensions.v1.json");
foreach ($extensions as $id=>$extension) {
    $spec = $catalogue['routes'][$id];
    $check(preg_match('/^X\d{3}$/D', $id) === 1 && !$spec['enabled'] && $spec['workflow']===null &&
        $spec['mode']==='review-only' && $spec['fields']===$extension['fields'] && $spec['source']===$extension['source']
        && $spec['destination']===$extension['destination'] && $spec['limit']===$extension['negative'], "$id extension drift");
    $out[$id] = ['source'=>$spec['source'], 'destination'=>$spec['destination'], 'workflow'=>null,
        'stage'=>$spec['stage'], 'recipe'=>null, 'consent'=>null, 'versions'=>$extension['versions'],
        'eligible'=>false,'fields'=>$spec['fields'], 'supported'=>[], 'owner'=>'Business owner and receiving reviewer',
        'fingerprint'=>hash('sha256',MiningContract::canonical($extension)), 'recipeDigest'=>null,
        'tests'=>['SuiteExtensionTest::testReviewBoundaries#'.$id]];
}
$check(count($out)===481 && count($extensions)===31 && count(array_filter(array_column($out, 'recipe')))===100, 'Adapter count');
ksort($out);
foreach ($out as $id=>&$entry) {
    $entry['descriptorRevision'] = hash('sha256',MiningContract::canonical(['v1',$id,$entry]));
}
unset($entry);
$data = json_encode(['version'=>1,'routes'=>$out], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
$file = "$api/resources/workspace/suite-adapters.v1.json";
if (in_array('--check',$argv,true)) $check(str_replace("\r\n","\n",file_get_contents($file))===$data, 'Suite descriptors stale');
else {
    $tmp = tempnam(dirname($file), 'adapters-');
    $check($tmp && file_put_contents($tmp, $data)===strlen($data) && rename($tmp, $file), 'Descriptor update failed');
}
echo "Verified ".count($out)." descriptors, ".count(array_filter(array_column($out,'eligible')))." local subsets.\n";
