<?php
declare(strict_types=1);

use App\AppFactory;
use SlimCompat\App;
use SlimCompat\Psr7\ServerRequest;
use SoftnKit\Db;

if (PHP_SAPI !== 'cli' || !in_array($argc, [2, 5], true) || ($argc === 5 && $argv[2] !== '--fixture')) {
    throw new RuntimeException('Usage: php acceptance.php <staged source> [--fixture <appId> <disposable db>]');
}

$checks = 0;
function check(bool $passed, string $message): void
{
    global $checks;
    if (!$passed) {
        throw new RuntimeException($message);
    }
    ++$checks;
}

function below(string $path, string|false $root): bool
{
    return $root !== false && str_starts_with($path, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);
}

function fixturePath(string $file): string
{
    $env = getenv('FORMLOGIC_AUTHORITY_TEST_ROOT');
    $path = realpath($file);
    $root = $env ? realpath($env) : false;
    check(getenv('APP_ENV') === 'testing' && $root
        && (below($root, realpath(sys_get_temp_dir())) || below($root, realpath(dirname(__DIR__, 4) . '/.git/workspace')))
        && is_dir($root) && !is_link($env) && $path && below($path, $root)
        && is_file($path) && !is_link($file) && stat($path)['nlink'] === 1
        && in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['sqlite', 'sqlite3', 'db'], true),
        'Explicit disposable FORMLOGIC_AUTHORITY_TEST_ROOT and a fresh installed test DB required.');
    return $path;
}

function api(App $app, int $expected, string $path, ?array $body = null, string $key = '', string $code = ''): array
{
    $request = new ServerRequest($body === null ? 'GET' : 'POST', '/api/' . $path, [], [
        'Content-Type' => 'application/json', 'Idempotency-Key' => $key,
        'X-SoftN-Role' => 'owner', 'X-Role' => 'owner', 'X-User-Id' => 'spoofed',
    ], $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR));
    $response = $app->handle($request);
    $output = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    check($response->getStatusCode() === $expected, "$path expected $expected, received " . $response->getStatusCode()
        . ' ' . ($output['code'] ?? '') . ' ' . ($output['error'] ?? ''));
    if ($code !== '') {
        check(($output['code'] ?? '') === $code, "$path expected $code");
    }
    return $output;
}

function stock(Db $db): array
{
    $snapshot = [];
    foreach (['jobs', 'parts', 'vehicles', 'van_loads', 'vans'] as $table) {
        $snapshot[$table] = $db->query("SELECT * FROM $table ORDER BY id");
    }
    return $snapshot;
}

$fixture = $argc === 5;
$root = realpath($argv[1]);
check($root !== false && is_file($root . '/manifest.json'), 'Staged guest source root required.');
$manifest = json_decode(file_get_contents($root . '/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
$backend = $root . '/backend';
check($manifest['id'] === 'fl-045-windscreen-replacement' && $manifest['databases'][0]['schemaVersion'] === 3
    && in_array('backend/migrations/003_authority.sql', array_column($manifest['databases'][0]['migrations'], 'file'), true)
    && file_get_contents($backend . '/src/SuiteAuthority.php') === str_replace("\r\n", "\n", file_get_contents(__DIR__ . '/SuiteAuthority.php'))
    && file_get_contents($backend . '/migrations/003_authority.sql') === str_replace("\r\n", "\n", file_get_contents(__DIR__ . '/003_authority.sql')),
    'Expected the reviewed FL-045 v3 source extension.');
require_once $backend . '/vendor/autoload.php';
foreach (['Calendar', 'GlassRepository', 'DemoSeeder', 'GlassController', 'SuiteAuthority', 'AppFactory'] as $file) {
    require_once "$backend/src/$file.php";
}

$appId = $fixture ? $argv[3] : 'test-fl-045';
$owner = $fixture && getenv('FORMLOGIC_USER_ID') ? getenv('FORMLOGIC_USER_ID') : 'owner-test';
check(trim($appId) !== '' && trim($owner) !== '', 'Test identity required.');
putenv('FORMLOGIC_AUTHENTICATED=1');
putenv('FORMLOGIC_APP_ID=' . $appId);
putenv('FORMLOGIC_USER_ID=' . $owner);
putenv('FORMLOGIC_ROLE_ID=owner');
putenv('FORMLOGIC_USER_ROLE=owner');
putenv('FORMLOGIC_CONTEXT={}');

if ($fixture) {
    $db = Db::shared('sqlite:' . fixturePath($argv[4]));
    check($db->userVersion() === 3 && $db->first("SELECT 1 FROM settings WHERE id=1
        AND (setup_completed=0 OR (setup_completed=1 AND business_name='Site A'))") !== null,
        'Require a fresh v3 guest.');
    foreach (['jobs', 'vehicles', 'van_loads', 'van_route_receipts', 'audit_log'] as $table) {
        check((int) $db->scalar("SELECT COUNT(*) FROM $table") === 0, "Expected an empty $table table.");
    }
} else {
    Db::shared('sqlite::memory:');
    AppFactory::create();
    check(Db::shared()->userVersion() === 3, 'Fresh migration failed.');
    Db::resetShared();
    $db = Db::shared('sqlite::memory:');
    $db->ensureMigrated($backend . '/migrations', 2, $backend . '/schema.sql');
    check($db->userVersion() === 2, 'Expected original v2.');
    $db->execute("UPDATE parts SET part_name = 'Existing local name' WHERE id = (SELECT min(id) FROM parts)");
    $before = stock($db);
    AppFactory::create();
    check($db->userVersion() === 3 && stock($db) === $before, 'Upgrade changed pre-existing records.');
}
$app = AppFactory::create();
check((int) $db->scalar('SELECT COUNT(*) FROM suite_active_authorities') === 0, 'No implicit route approval.');

$work = static function () use ($app, $db, $fixture, $appId, $owner): array {
    $boot = api($app, 200, 'bootstrap');
    if (!(int) $boot['settings']['setup_completed']) {
        api($app, 200, 'setup', [
            'business_name' => 'Site A', 'currency' => 'AUD', 'date_format' => 'DD/MM/YYYY',
            'service_zones' => ['Bayside & South-East'], 'version' => (int) $boot['settings']['version'],
        ]);
    }
    check($db->scalar('SELECT business_name FROM settings WHERE id=1') === 'Site A', 'Wrong test site.');
    $van = api($app, 201, 'vans', ['van_code' => 'C075-VAN-01', 'van_name' => 'Test van', 'service_zone' => 'Bayside & South-East'])['van'];
    $part = api($app, 201, 'parts', ['part_sku' => 'C075-PANE-01', 'part_name' => 'Test front pane', 'qty_on_hand' => 2])['part'];
    $vehicle = api($app, 201, 'vehicles', [
        'rego' => 'QA-075', 'state_code' => 'VIC', 'make' => 'Test', 'model' => 'Test Ute',
        'year_model' => 2024, 'customer_name' => 'Private test', 'owner_user_id' => 'test-customer',
    ])['vehicle'];
    $job = api($app, 201, 'jobs', [
        'vehicle_id' => $vehicle['id'], 'service_zone' => 'Bayside & South-East', 'service_address' => 'Test site',
        'scheduled_date' => gmdate('Y-m-d', time() + 86400), 'scheduled_window' => '08:00-11:00', 'billing_type' => 'private',
    ])['job'];
    $load = api($app, 201, 'jobs/' . $job['id'] . '/reserve', [
        'part_id' => $part['id'], 'van_id' => $van['id'], 'qty_reserved' => 2,
    ])['van_load'];
    $path = 'van-loads/' . $load['id'] . '/route';
    $before = stock($db);
    $view = api($app, 200, $path);
    check($view['version'] === 0 && $view['state'] === 'unassigned' && $view['route'] === null, 'Route must start empty.');
    $assign = ['source' => $view['source'], 'route_ref' => 'RUN-075-B', 'unit' => 'pane', 'version' => 0, 'confirmed' => true];
    $withdraw = ['confirmed' => true, 'version' => 1];
    $send = static fn (array $data, int $status, string $key = 'decision-01', string $code = '') =>
        api($app, $status, $path . '/assign', $data, $key, $code);
    $cancel = static fn (array $data, int $status, string $key = 'withdraw-01', string $code = '') =>
        api($app, $status, $path . '/withdraw', $data, $key, $code);

    if (!$fixture) {
        putenv('FORMLOGIC_AUTHENTICATED=0');
        $send($assign, 401);
        putenv('FORMLOGIC_AUTHENTICATED');
        unset($_ENV['FORMLOGIC_AUTHENTICATED']);
        $send($assign, 403);
        putenv('FORMLOGIC_AUTHENTICATED=1');
        putenv('FORMLOGIC_ROLE_ID=admin');
        api($app, 403, $path);
        $send(['role' => 'owner'] + $assign, 403);
        putenv('FORMLOGIC_ROLE_ID=owner');
        putenv('FORMLOGIC_CONTEXT={"sandbox":true}');
        $send($assign, 403);
        putenv('FORMLOGIC_CONTEXT={}');
        putenv('FORMLOGIC_APP_ID=');
        $send($assign, 403);
        putenv('FORMLOGIC_APP_ID=' . $appId);
        $send($assign, 422, '');
        $cancel(['version' => 0] + $withdraw, 409, 'withdraw-01', 'no_assignment');
        foreach ([['confirmed' => 1], ['confirmed' => false], ['unit' => 'box'], ['version' => '0'],
            ['actor_id' => 'other'], ['route_ref' => ''], ['route_ref' => 'Site B'], ['route_ref' => 'ID/2']] as $bad) {
            $send($bad + $assign, 422);
        }
        foreach (['route_ref', 'unit', 'confirmed', 'source'] as $missing) {
            $send(array_diff_key($assign, [$missing => true]), 422);
        }
        foreach (['quantity' => '2', 'load_version' => 0, 'job_version' => '2', 'van_id' => [], 'unexpected' => true] as $field => $value) {
            $send(['source' => [$field => $value] + $view['source']] + $assign, 422);
        }
        foreach ($view['source'] as $field => $value) {
            $changed = is_int($value) ? $value + 1 : $value . 'X';
            $send(['source' => [$field => $changed] + $view['source']] + $assign, 409, 'decision-01', 'reservation_changed');
        }
        check((int) $db->scalar('SELECT COUNT(*) FROM van_route_receipts') === 0, 'Rejected decisions wrote receipts.');
    }

    $approved = $send($assign, 200);
    $active = $db->first('SELECT * FROM suite_active_authorities WHERE load_id = ?', [$load['id']]);
    check($active && $active['actor_id'] === $owner && $active['app_id'] === $appId && $active['route_ref'] === 'RUN-075-B'
        && $active['sku'] === 'C075-PANE-01' && $active['unit'] === 'pane' && $active['quantity'] === 2
        && $active['version'] === 1 && $active['id'] === $approved['receipt']['id'], 'Approved receipt did not match source.');
    check($approved['idempotent_replay'] === false && stock($db) === $before, 'Approval changed reservations.');
    if ($fixture) {
        return [
            'id' => $load['id'], 'version' => $active['load_version'], 'receipt_id' => $active['id'],
            'receipt_version' => $active['version'], 'route_ref' => $active['route_ref'], 'unit' => $active['unit'],
        ] + $view['source'];
    }

    $retry = array_reverse($assign, true);
    $retry['source'] = array_reverse($retry['source'], true);
    check($send($retry, 200) === array_replace($approved, ['idempotent_replay' => true]), 'Reordered retry failed.');
    $send(['route_ref' => 'RUN-075-C'] + $assign, 409, 'decision-01', 'idempotency_conflict');
    $cancel($withdraw, 409, 'decision-01', 'idempotency_conflict');
    $send($assign, 409, 'decision-02', 'decision_changed');
    $send(['version' => 1] + $assign, 409, 'decision-02', 'already_assigned');
    putenv('FORMLOGIC_ROLE_ID=staff');
    $send($assign, 403);
    $cancel($withdraw, 403);
    putenv('FORMLOGIC_ROLE_ID=owner');
    putenv('FORMLOGIC_USER_ID=other-owner');
    $send($assign, 409, 'decision-01', 'idempotency_conflict');
    putenv('FORMLOGIC_USER_ID=' . $owner);
    putenv('FORMLOGIC_APP_ID=other-app');
    api($app, 403, $path);
    $cancel($withdraw, 403);
    putenv('FORMLOGIC_APP_ID=' . $appId);

    foreach ([
        'UPDATE van_loads SET version=version+1', 'UPDATE jobs SET version=version+1',
        'UPDATE parts SET version=version+1', 'UPDATE vans SET version=version+1', 'UPDATE vehicles SET version=version+1',
        "UPDATE vans SET status='archived'", "UPDATE jobs SET status='cancelled'", "UPDATE van_loads SET status='released'",
        "UPDATE van_loads SET service_date='2000-01-01'", 'UPDATE van_loads SET qty_reserved=1',
        'UPDATE jobs SET is_demo=1', "UPDATE jobs SET part_id='other'", 'UPDATE parts SET qty_on_hand=0',
        'UPDATE vans SET rack_capacity_panes=1', "UPDATE parts SET part_sku='OTHER' WHERE part_sku='C075-PANE-01'",
        "INSERT INTO van_loads(id, load_code, job_id, van_id, part_id, service_date, created_at, updated_at)
            SELECT 'duplicate', 'DUP', job_id, van_id, part_id, service_date, created_at, updated_at FROM van_loads",
    ] as $drift) {
        $db->execRaw('SAVEPOINT changed');
        $db->execRaw($drift);
        $stale = api($app, 200, $path);
        check($stale['state'] === 'stale' && $stale['route'] === null, "Stale authority after $drift");
        $db->execRaw('ROLLBACK TO changed');
        $db->execRaw('RELEASE changed');
    }
    check(api($app, 200, $path)['state'] === 'assigned', 'Current assignment vanished.');
    $cancel(['version' => 0] + $withdraw, 409, 'withdraw-01', 'decision_changed');
    $cancel(['confirmed' => false] + $withdraw, 422);
    $withdrawn = $cancel($withdraw, 200);
    check($cancel($withdraw, 200) === array_replace($withdrawn, ['idempotent_replay' => true]), 'Withdrawal retry failed.');
    check($send($assign, 200)['idempotent_replay'] && api($app, 200, $path)['state'] === 'withdrawn', 'Retry resurrected withdrawn proof.');
    check(stock($db) === $before, 'Withdrawal changed source records.');
    $send(['version' => 2, 'route_ref' => 'RUN-075-C'] + $assign, 200, 'decision-03');
    check(api($app, 200, $path)['route']['route_ref'] === 'RUN-075-C', 'Wrong reassignment.');
    $cancel($withdraw, 409, 'withdraw-02', 'decision_changed');
    api($app, 200, 'van-loads/' . $load['id'] . '/pick', []);
    check(api($app, 200, $path)['state'] === 'stale', 'A picked pane must not authorize warehouse picking.');
    $cancel(['version' => 3] + $withdraw, 200, 'withdraw-02');
    $send(['version' => 4] + $assign, 409, 'decision-04', 'reservation_changed');
    check((int) $db->scalar('SELECT COUNT(*) FROM van_route_receipts') === 4
        && (int) $db->scalar("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'van_route.%'") === 4
        && (int) $db->scalar('SELECT COUNT(*) FROM suite_active_authorities') === 0, 'Receipt or audit history mismatch.');
    return [];
};

if ($fixture) {
    echo json_encode($db->transaction($work), JSON_THROW_ON_ERROR) . PHP_EOL;
} else {
    $work();
    echo "FL-045 C075 guest passed $checks checks." . PHP_EOL;
}
