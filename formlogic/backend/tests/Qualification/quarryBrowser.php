<?php

declare(strict_types=1);

use FormLogic\Services\MarketplaceSandboxService;
use FormLogic\Services\NativeAppService;
use FormLogic\Services\SoftnPackCatalog;

if (isset($_SERVER['REQUEST_METHOD'])) {
    http_response_code(404);
    exit;
}
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

// Playwright supplies a fresh, private temporary directory and a trusted compiled test archive.
// No web route, MySQL, .env, real auth, external requests or pre-existing native app storage.
$slug = 'fl-112-quarry-weighbridge-dockets';
$root = realpath((string) getenv('QUARRY_RUN_DIR'));
$file = realpath((string) getenv('QUARRY_ARCHIVE'));
if (!$root || dirname($root) !== realpath(sys_get_temp_dir()) || !str_starts_with(basename($root), 'fl-quarry-')
    || !$file || basename($file) !== "$slug.softn" || !is_file($file)) {
    throw new RuntimeException('An isolated run directory and the compiled quarry fixture are required.');
}
$sandbox = new MarketplaceSandboxService(new NativeAppService($root . '/apps'), $root . '/sandboxes', (string) getenv('QUARRY_RUN_KEY'));
$input = json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
$catalog = [
    'slug' => $slug, 'demo_enabled' => true, '_archivePath' => $file,
    '_bundledSoftnPack' => true, 'demo_app_id' => SoftnPackCatalog::demoAppIdFor($slug, $file),
];
$origin = $input['origin'];
if (!preg_match('~^http://127\.0\.0\.1:\d+$~D', $origin)) throw new RuntimeException('Only a loopback fixture is allowed.');
switch ($input['route']) {
    case 'session':
        $catalog['demo_app_id'] = $sandbox->ensureBundledDemoInstalled($slug, $file, 'NSW Quarry', $origin);
        $reply = $sandbox->createSession($catalog);
        break;
    case 'frame':
        $reply = $sandbox->renderFrame($catalog, $input['token'], $input['path'], $origin);
        break;
    case 'request':
        $reply = $sandbox->handleBackendRequest($catalog, $input['payload']['token'], $input['payload'], $origin);
        break;
    default:
        throw new RuntimeException('Unexpected test action');
}
echo json_encode($reply, JSON_THROW_ON_ERROR);
