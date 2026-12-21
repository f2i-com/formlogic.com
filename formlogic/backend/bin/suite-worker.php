<?php
declare(strict_types=1);

use FormLogic\Services\Suites\{SuiteCatalogue,SuiteFlags,SuiteWorker};

if (isset($_SERVER['REQUEST_METHOD'])) {
    http_response_code(404);
    exit;
}
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__).'/vendor/autoload.php';
if ($argc!==2 || !in_array($argv[1],['--once','--dry-run'],true)) {
    fwrite(STDERR,"Usage: php bin/suite-worker.php --dry-run | --once\n");
    exit(2);
}
if ($argv[1]==='--dry-run') {
    Dotenv\Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
    echo json_encode(['discovery'=>SuiteFlags::discover(),'install'=>SuiteFlags::install(),'delivery'=>SuiteFlags::delivery(),
        'release'=>SuiteCatalogue::release()['revision'],'suites'=>count(SuiteCatalogue::release()['suites'])])."\n";
    exit;
}
define('FORMLOGIC_SUITE_WORKER',true);
$container = require dirname(__DIR__).'/public/index.php';
if (!SuiteFlags::install()) {
    fwrite(STDERR,"Installation paused.\n");
    exit(2);
}
echo json_encode(['steps'=>$container->get(SuiteWorker::class)->run()])."\n";
