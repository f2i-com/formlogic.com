<?php
declare(strict_types=1);

use FormLogic\Services\{SoftnPackCatalog,FolderPackCatalog};
use FormLogic\Services\Suites\SuitePackage;

if (PHP_SAPI!=='cli' || $argc<5) exit(1);
require $argv[1].'/vendor/autoload.php';
$_ENV['PUBLISHED_SOFTN_PACKS_DIR']=$argv[2];
$_ENV['PUBLISHED_SOFTN_PACKS_REVISION']=$_ENV['LOCAL_SOFTN_PACKS_DIR']='';
$catalog=new SoftnPackCatalog();
$folders=(new FolderPackCatalog())->load();
$pins=[];
foreach (array_slice($argv,3) as $slug) $pins[$slug]=SuitePackage::inspect($catalog,$folders,$slug)['pin'];
echo json_encode($pins,JSON_THROW_ON_ERROR);
