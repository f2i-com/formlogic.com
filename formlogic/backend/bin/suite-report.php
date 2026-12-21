<?php
declare(strict_types=1);

use FormLogic\Services\Suites\SuiteReport;

if (isset($_SERVER['REQUEST_METHOD'])) {
    http_response_code(404);
    exit;
}
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__).'/vendor/autoload.php';
if ($argc!==2 || !in_array($argv[1],['--inventory','--status'],true)) {
    fwrite(STDERR,"Usage: php bin/suite-report.php --inventory | --status\n");
    exit(2);
}
if ($argv[1]==='--inventory') {
    // No dotenv, database bootstrap, grant or package reads.
    $report = SuiteReport::totals(SuiteReport::inventory());
    unset($report['available'],$report['limitedAvailable'],$report['active'],$report['reviewed'],$report['suspended']);
} else {
    define('FORMLOGIC_SUITE_WORKER',true);
    $container = require dirname(__DIR__).'/public/index.php';
    $report = $container->get(SuiteReport::class)->status();
}
echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;
