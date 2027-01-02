<?php
declare(strict_types=1);

use FormLogic\Services\{SoftnPackCatalog, FolderPackCatalog};
use FormLogic\Services\Suites\SuitePackage;
use FormLogic\Tests\Suites\SuitePackFixture;

if (PHP_SAPI !== 'cli') exit(1);
$api = dirname(__DIR__, 2) . '/formlogic/backend';
require $api . '/vendor/autoload.php';
$args = getopt('', ['projects:', 'test-output:', 'write']);
if (isset($args['projects']) === isset($args['test-output'])) {
    throw new RuntimeException('Supply --projects=<reviewed stage> OR --test-output=<fresh fixture directory>');
}
if (isset($args['projects'])) {
    $root = realpath($args['projects']);
    if (!$root || !is_dir($root)) throw new RuntimeException('Missing stage');
    $_ENV['PUBLISHED_SOFTN_PACKS_DIR'] = $root;
    $_ENV['PUBLISHED_SOFTN_PACKS_REVISION'] = $_ENV['LOCAL_SOFTN_PACKS_DIR'] = '';
    $catalog = new SoftnPackCatalog();
    $industries = json_decode(file_get_contents("$api/resources/catalogue-industries.json"), true, 16, JSON_THROW_ON_ERROR);
    $slugs = array_merge(...array_values(array_column($industries, 'listings')));
    if (count(array_unique($slugs)) !== 281 || count($slugs) !== 281) throw new RuntimeException('Review the industry directory');
    $target = "$api/resources/suites/pack-pins.json";
} else {
    $slugs = SuitePackFixture::stage($args['test-output']);
    $catalog = new SoftnPackCatalog($args['test-output']);
    $overlays = SuitePackFixture::overlays();
    if (count($overlays) !== 1) throw new RuntimeException('Set FORMLOGIC_PICKUP_PROJECTS to the staged pickup trial');
    $target = "$api/tests/fixtures/suites/{$overlays[0]}.json";
}
$folders = (new FolderPackCatalog())->load();
sort($slugs, SORT_STRING);
$pins = [];
foreach ($slugs as $slug) {
    try {
        $pins[$slug] = SuitePackage::inspect($catalog, $folders, $slug)['pin'];
    } catch (Throwable $e) {
        throw new RuntimeException("Check $slug", 0, $e);
    }
}
$output = json_encode($pins, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
if (isset($args['write'])) {
    if (!is_dir(dirname($target))) mkdir(dirname($target), 0755, true);
    if (file_put_contents($target, $output) !== strlen($output)) throw new RuntimeException('Could not save pins');
} elseif ($pins !== json_decode(file_get_contents($target), true, 12, JSON_THROW_ON_ERROR)) {
    throw new RuntimeException("Review changes before updating $target");
}
printf("Checked %d free SoftN packs against %s · sha256 %s\n", count($pins), basename($target), hash('sha256', $output));
if (isset($args['projects']) && !isset($args['write'])) SuitePackage::pins();
