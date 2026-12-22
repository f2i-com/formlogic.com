<?php
declare(strict_types=1);

// A web request never runs this. The folder can be reachable on a server without the bundle's
// rewrites, and a visit would run it with the site's credentials.
if (isset($_SERVER['REQUEST_METHOD'])) {
    http_response_code(404);
    exit;
}

// Recovery for committed native records whose inline queue delivery was interrupted, and the
// runner of the flows they start in the cloud: a record that a flow wrote is delivered here, since
// the request that ran the flow was still holding the app's outbox. Run every minute, or use
// --watch under a process supervisor. Flows the cloud cannot run stay queued for a connected OAIY
// executor or an authenticated app runtime.
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../vendor/autoload.php';
$lockHandle = \FormLogic\Support\CronLock::take('native-record-dispatch');
if ($lockHandle === null) {
    fwrite(STDERR, date('c') . " Another native-record-dispatch instance is already running; exiting\n");
    exit(0);
}
// The web entry point's own services, so a flow runs here with the permissions, limits and settings
// it has in a request (bin/suite-worker.php does the same).
define('FORMLOGIC_SUITE_WORKER', true);
$container = require __DIR__ . '/../public/index.php';
// A cron pass starts no flow after this many seconds, so the next minute's run finds the lock free.
$passSeconds = 50;
$watch = in_array('--watch', $argv, true);
do {
    $failed = false;
    try {
        $mysql = $container->get(\FormLogic\Database\MySQLConnection::class);
        $native = $container->get(\FormLogic\Services\NativeAppService::class);
        // Flows and App AI's jobs alike (NativeRecordEventRouter): an event is acknowledged once delivered.
        $records = $container->get(\FormLogic\Services\NativeRecordEventRouter::class);
        $apps = $mysql->getConnection()->query('SELECT id FROM apps')->fetchAll(PDO::FETCH_COLUMN);
        $pass = $records->drain($native, $apps, microtime(true) + $passSeconds);
        foreach ($pass['delivered'] as $appId => $count) fwrite(STDOUT, date('c') . " Delivered $count record event(s) for app $appId\n");
        if ($pass['ran']) fwrite(STDOUT, date('c') . " Ran {$pass['ran']} flow(s)\n");
        foreach ($pass['failed'] as $appId) {
            $failed = true;
            fwrite(STDERR, date('c') . " Record event delivery pending for app $appId\n");
        }
    } catch (Throwable $error) {
        $failed = true;
        fwrite(STDERR, date('c') . " Record dispatcher unavailable; check database configuration\n");
        // Let the supervisor restart with a fresh PDO connection after an outage.
        if ($watch) exit(1);
    }
    try {
        // Visitors' marketplace demos that have ended, with what they put in them.
        $container->get(\FormLogic\Services\MarketplaceSandboxService::class)->sweepExpired();
    } catch (Throwable $error) {
        fwrite(STDERR, date('c') . " Ended demos could not be removed\n");
    }
    if ($watch) sleep(15);
} while ($watch);
exit($failed ? 1 : 0);
