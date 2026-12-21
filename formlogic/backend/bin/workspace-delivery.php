<?php

declare(strict_types=1);

use FormLogic\Database\{MySQLConnection,WorkspaceSchema};
use FormLogic\Services\{AppUserService,NativeAppService};
use FormLogic\Services\Workspace\{WorkspaceService,MiningContract};

if (isset($_SERVER['REQUEST_METHOD'])) {
    http_response_code(404);
    exit;
}
if (PHP_SAPI!=='cli') exit(1);
require dirname(__DIR__).'/vendor/autoload.php';
\Dotenv\Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
\FormLogic\Support\Environment::bootstrap();
if ($argc!==2 || !in_array($argv[1],['--dry-run','--once','--pause-all'],true)) {
    fwrite(STDERR,"Usage: php bin/workspace-delivery.php --dry-run | --once | --pause-all\n");
    exit(2);
}
if ($argv[1]==='--dry-run') {
    echo json_encode(['v'=>WorkspaceSchema::VERSION,'tables'=>array_keys(WorkspaceSchema::tables()),
        'flags'=>MiningContract::flags(),'actions'=>'No database writes or deliveries.'],JSON_PRETTY_PRINT)."\n";
    exit;
}
if ($argv[1]==='--once' && !MiningContract::flags()['events']) { fwrite(STDERR,"Delivery disabled.\n"); exit(2); }
$mysql=new MySQLConnection((require dirname(__DIR__).'/config/settings.php')['settings']['mysql']);
if ($argv[1]==='--pause-all') {
    echo json_encode(['paused'=>\FormLogic\Services\Workspace\WorkspaceLifecycle::suspend($mysql->getConnection())])."\n";
    exit;
}
$users=new AppUserService($mysql);
$users->useAccessGate(new \FormLogic\Services\AccessGateService($mysql));
$service=new WorkspaceService($mysql,new NativeAppService(),$users);
echo json_encode($service->drain(),JSON_THROW_ON_ERROR)."\n";
