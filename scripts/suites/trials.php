<?php
declare(strict_types=1);

use FormLogic\Services\Suites\{SuiteCatalogue,SuitePackage,SuiteRoutes};
use FormLogic\Services\Workspace\{FactoryLookup,HandoffInbox,MatchedInbox,MembershipInbox,PrivateSupportInbox,SlotInbox,SupplyInbox,VacancyInbox};

if (PHP_SAPI!=='cli') exit(1);
require dirname(__DIR__,2).'/formlogic/backend/vendor/autoload.php';
// Offline capability comparison only. No service container, connections or database.
foreach (['WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS','SUITES_DELIVERY'] as $flag) $_ENV[$flag]='1';
$_ENV['SUITES_X002_TRIAL']='0';
$_ENV['WORKSPACE_CONNECTION_EPOCH']='offline-adapter-qualification';
$pins=SuitePackage::pins();
$data=SuiteCatalogue::release();
$rows=[];
foreach ($data['routes'] as $key=>$r) {
    if ($key[0]!=='C') continue;
    $version=static fn(string $side)=>$pins[$data['apps'][$r[$side]]['slug']]['version'];
    $a=$version('source');
    $b=$version('destination');
    $_ENV['SUITES_PRIVATE_LOOKUPS']=$_ENV['SUITES_REVIEW_INBOX']=$_ENV['SUITES_EXTRA_LOOKUPS']='0';
    $original=SuiteRoutes::capability($key,$a,$b);
    $_ENV['SUITES_PRIVATE_LOOKUPS']=$_ENV['SUITES_REVIEW_INBOX']=$_ENV['SUITES_EXTRA_LOOKUPS']='1';
    $trial=SuiteRoutes::capability($key,$a,$b);
    $row=['baselineMatch'=>$original['ready'],'trial'=>null];
    if ($trial['partial'] && !$original['ready']) {
        $required=$trial['requiredVersions'];
        $available=SuiteRoutes::capability($key,$required['source'],$required['destination']);
        if (!$available['ready'] || $available['enabled']) throw new RuntimeException("$key invalid trial");
        $row['trial']=['group'=>match(true) {
            FactoryLookup::supplemental($key)=>'lookup',
            isset(SupplyInbox::PLANS[$key])=>'supply',
            isset(HandoffInbox::PLANS[$key])=>'handoff',
            isset(PrivateSupportInbox::PLANS[$key])=>'support',
            isset(MembershipInbox::PLANS[$key])=>'membership',
            isset(SlotInbox::PLANS[$key])=>'slot',
            isset(VacancyInbox::PLANS[$key])=>'vacancy',
            MatchedInbox::supports($key)=>'matched',
            $key==='C041'=>'project',
            default=>'inbox',
        },'scope'=>$available['workflow'],'versions'=>$required,'publicVersionMatch'=>$trial['ready'],
        'revision'=>$available['adapterRevision'],'fields'=>$available['supportedFields'],'requires'=>$available['requires']];
    }
    $rows[$key]=$row;
}
ksort($rows);
echo json_encode($rows, JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;
