<?php
declare(strict_types=1);

use FormLogic\Services\Suites\{SuiteCatalogue,SuitePackage,SuiteRoutes};
use FormLogic\Services\Workspace\{AssetInbox,ReleaseInbox,SupplementalInbox,SourcingInbox,MediaInbox,ServiceInbox,RosterInbox,FinanceInbox,FactoryLookup,HandoffInbox,MatchedInbox,MembershipInbox,PrivateSupportInbox,SlotInbox,SupplyInbox,VacancyInbox};

if (PHP_SAPI!=='cli') exit(1);
require dirname(__DIR__,2).'/formlogic/backend/vendor/autoload.php';
// Offline capability comparison only. No service container, connections or database.
foreach (['WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS','SUITES_DELIVERY'] as $flag) $_ENV[$flag]='1';
$_ENV['SUITES_X002_TRIAL']='0';
$_ENV['WORKSPACE_CONNECTION_EPOCH']='offline-adapter-qualification';
$pins=SuitePackage::pins();
$data=SuiteCatalogue::release();
$versions=[];
foreach ($data['routes'] as $key=>$r) {
    if ($key[0]!=='C') continue;
    $version=static fn(string $side)=>$pins[$data['apps'][$r[$side]]['slug']]['version'];
    $versions[$key]=[$version('source'),$version('destination')];
}
// Keep one capability profile per pass. Rebuilding the full set of recipes twice
// per route is needlessly expensive, particularly on a Windows checkout.
$gates=['SUITES_ROSTER_REVIEW','SUITES_SERVICE_REVIEW','SUITES_MEDIA_REVIEW','SUITES_SOURCING_REVIEW',
    'SUITES_SUPPLEMENTAL_REVIEW','SUITES_RELEASE_REVIEW','SUITES_FINANCE_REVIEW','SUITES_ASSET_REVIEW',
    'SUITES_PRIVATE_LOOKUPS','SUITES_REVIEW_INBOX','SUITES_EXTRA_LOOKUPS'];
foreach ($gates as $name) $_ENV[$name]='0';
$baseline=[];
foreach ($versions as $key=>[$a,$b]) $baseline[$key]=SuiteRoutes::capability($key,$a,$b)['ready'];
foreach ($gates as $name) $_ENV[$name]='1';
$rows=[];
foreach ($versions as $key=>[$a,$b]) {
    $trial=SuiteRoutes::capability($key,$a,$b);
    $row=['baselineMatch'=>$baseline[$key],'trial'=>null];
    if ($trial['partial'] && !$baseline[$key]) {
        $required=$trial['requiredVersions'];
        $available=SuiteRoutes::capability($key,$required['source'],$required['destination']);
        if (!$available['ready'] || $available['enabled']) throw new RuntimeException("$key invalid trial");
        $row['trial']=['group'=>match(true) {
            FactoryLookup::supplemental($key)=>'lookup',
            isset(RosterInbox::PLANS[$key])=>'roster',
            isset(ServiceInbox::PLANS[$key])=>'service',
            isset(MediaInbox::PLANS[$key])=>'media',
            isset(SourcingInbox::PLANS[$key])=>'sourcing',
            isset(SupplementalInbox::PLANS[$key])=>'supplemental',
            isset(ReleaseInbox::PLANS[$key])=>'release',
            isset(FinanceInbox::PLANS[$key])=>'finance',
            isset(AssetInbox::PLANS[$key])=>'assets',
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
