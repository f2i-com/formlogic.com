<?php
declare(strict_types=1);

use FormLogic\Services\NativeAppService;
use FormLogic\Services\Suites\{SuiteCatalogue,SuiteFlags,SuiteStore,SuiteWorker,SuiteWorkerHealth};

if (isset($_SERVER['REQUEST_METHOD'])) {
    http_response_code(404);
    exit;
}
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__).'/vendor/autoload.php';
if ($argc!==2 || !in_array($argv[1],['--once','--dry-run','--health','--cancel-only'],true)) {
    fwrite(STDERR,"Usage: php bin/suite-worker.php --dry-run | --once | --health | --cancel-only\n");
    exit(2);
}
if ($argv[1]==='--dry-run') {
    Dotenv\Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
    $config = SuiteWorkerHealth::configuration();
    echo json_encode($config+['suites'=>count(SuiteCatalogue::release()['suites'])],JSON_THROW_ON_ERROR)."\n";
    exit($config['rollout']==='invalid' ? 2 : 0);
}
define('FORMLOGIC_SUITE_WORKER',true);
$container = require dirname(__DIR__).'/public/index.php';
if (NativeAppService::hasSandboxRootOverrides()) {
    fwrite(STDERR,"Sandbox storage is not permitted.\n");
    exit(2);
}
$health = new SuiteWorkerHealth($container->get(SuiteStore::class),dirname(__DIR__).'/storage');
if ($argv[1]==='--health') {
    $report = $health->status();
    echo json_encode($report,JSON_THROW_ON_ERROR)."\n";
    exit($report['alerts'] ? 1 : 0);
}
if ($argv[1]==='--cancel-only') {
    $steps = $container->get(SuiteWorker::class)->runCancellations();
    echo json_encode(['cancelSteps'=>$steps],JSON_THROW_ON_ERROR)."\n";
    exit;
}
if (!SuiteFlags::install()) {
    fwrite(STDERR,"Installation paused.\n");
    exit(2);
}
// Previews nobody confirmed. For a day they can still say that they expired; one with a job is kept as its record.
$container->get(SuiteStore::class)->sql("DELETE FROM suite_plans WHERE state='open' AND expires_at<?",[time()-86400]);
$steps = $container->get(SuiteWorker::class)->run(20);
$health->heartbeat($steps);
echo json_encode(['steps'=>$steps,'health'=>$health->status()],JSON_THROW_ON_ERROR)."\n";
