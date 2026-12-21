<?php
declare(strict_types=1);

// Copied only into generated trial hosts. No ordinary PHP-FPM, Apache, deployed
// environment, developer dotenv, forwarded traffic or non-test server may run it.
$inventory = PHP_SAPI === 'cli'
    && realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(dirname(__DIR__, 3).'/scripts/suites/pin-packs.php')
    && is_file(dirname(__DIR__, 3).'/scripts/suites/pin-packs.php');
$loopback = PHP_SAPI === 'cli-server' && ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1'
    && preg_match('/^127\.0\.0\.1:[0-9]{1,5}$/D', $_SERVER['HTTP_HOST'] ?? '')
    && !array_intersect(['HTTP_FORWARDED','HTTP_X_FORWARDED_FOR','HTTP_X_REAL_IP','HTTP_X_FORWARDED_HOST'], array_keys($_SERVER));
if (is_file(dirname(__DIR__).'/.env') || !in_array(getenv('APP_ENV'), ['development','testing'], true)
    || (!$inventory && (!(PHP_SAPI === 'cli' || $loopback) || getenv('DB_HOST') !== '127.0.0.1'
        || (int)getenv('DB_PORT') < 1025 || (int)getenv('DB_PORT') === 3306
        || !preg_match('/^fl_test_[a-f0-9]{16}$/D', (string)getenv('DB_DATABASE'))))) {
    http_response_code(403);
    echo "Local suite trial requires a disposable loopback host.\n";
    exit(1);
}
unset($inventory, $loopback);
