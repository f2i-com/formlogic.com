<?php

declare(strict_types=1);

if (isset($_SERVER['REQUEST_METHOD'])) {
    http_response_code(404);
    exit;
}
if (PHP_SAPI !== 'cli') exit(1);

require dirname(__DIR__) . '/vendor/autoload.php';

$directory = $argv[1] ?? '';
$root = realpath($directory);
if ($directory === '' || !$root || !is_dir($root) || is_link($directory)) {
    fwrite(STDERR, "Usage: php bin/index-softn-projects.php NEW_STAGING_DIRECTORY\n");
    exit(1);
}
try {
    $revision = FormLogic\Services\SoftnPackCatalog::indexRevision($root);
    echo "PUBLISHED_SOFTN_PACKS_REVISION=$revision\n";
} catch (Throwable $failure) {
    fwrite(STDERR, $failure->getMessage() . "\n");
    exit(1);
}
