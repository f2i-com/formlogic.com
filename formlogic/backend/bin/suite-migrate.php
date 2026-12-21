<?php
declare(strict_types=1);

use FormLogic\Database\MySQLConnection;
use FormLogic\Services\Suites\{SuiteFailure,SuiteMigrations};
use FormLogic\Support\Environment;

if (isset($_SERVER['REQUEST_METHOD'])) {
    http_response_code(404);
    exit(1);
}
if (PHP_SAPI !== 'cli') exit(1);
if ($argc!==2 || !in_array($argv[1],['--check','--apply'],true)) {
    fwrite(STDERR,"Usage: php bin/suite-migrate.php --check | --apply\n");
    exit(2);
}
$root=dirname(__DIR__);
require $root.'/vendor/autoload.php';
try {
    Dotenv\Dotenv::createImmutable($root)->safeLoad();
    Environment::bootstrap();
    $settings=(require $root.'/config/settings.php')['settings'];
    // No public/index.php bootstrap here. The inspection path must not run general host migrations.
    $db=(new MySQLConnection($settings['mysql']))->getConnection();
    $report=(new SuiteMigrations($db))->run($argv[1]==='--apply');
    echo json_encode($report,JSON_THROW_ON_ERROR)."\n";
    exit($report['ready'] ? 0 : 2);
} catch (Throwable $e) {
    $reason=$e instanceof SuiteFailure ? $e->getMessage() : 'migration_check_failed';
    fwrite(STDERR,$reason."\n");
    exit(1);
}
