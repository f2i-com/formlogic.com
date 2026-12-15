<?php

declare(strict_types=1);

use FormLogic\Support\DeploymentLayout;

// Reject web requests before loading any release code, even on a misconfigured host.
if (isset($_SERVER['REQUEST_METHOD'])) {
    http_response_code(404);
    exit;
}

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/Support/DeploymentLayout.php';

// Only unpack verified, official archives. The hashes below check completeness
// and accidental edits. They cannot authenticate the archive containing this CLI.
function installPath(string $path, bool $wizard): ?string
{
    if (preg_match('~(?:^|/)[.]{0,2}(?:/|$)|[\\\\:\x00-\x1f]~', $path)) {
        throw new RuntimeException("Invalid manifest path: $path");
    }
    if (str_starts_with($path, 'api/') && !preg_match('~^api/[.]env(?![.]example$)~i', $path)) {
        return $path;
    }
    if ($path === 'engine-identity.json') {
        return "api/$path";
    }
    if (in_array($path, ['VERSION', 'INSTALL.txt', 'UPGRADE.txt'], true) || ($path === 'install.php' && !$wizard)) {
        return null;
    }
    if (in_array($path, DeploymentLayout::ROUTING_FILES, true)
        || in_array($path, ['.well-known/assetlinks.json', 'install.php'], true)
        || DeploymentLayout::isPublicFile($path)) {
        return "public/$path";
    }
    throw new RuntimeException("Unmapped release file: $path");
}

function apacheConfig(string $site, string $source, bool $wizard): string
{
    $wizardRules = <<<'APACHE'
    # Remove this section after setup, along with public/install.php.
    <IfModule php_module>
        <Files "install.php">
            SetHandler application/x-httpd-php
            Require expr "%{REQUEST_URI} == '/install.php'"
        </Files>
    </IfModule>
APACHE;
    return strtr(file_get_contents("$source/api/resources/apache-public.conf"), [
        '@SITE@' => str_replace('\\', '/', $site),
        '@WIZARD@' => $wizard ? $wizardRules : '',
        '@ROUTES@' => str_replace('%{DOCUMENT_ROOT}/api/', '%{DOCUMENT_ROOT}/../api/', file_get_contents("$source/.htaccess")),
        '@RUNTIME@' => file_get_contents("$source/hosted-runtime/.htaccess"),
        '@ZIPP@' => file_get_contents("$source/zipp/.htaccess"),
    ]);
}

/** Validate all entries before creating anything, including those omitted at install time. */
function releaseFiles(string $source, bool $wizard): array
{
    if (!is_file("$source/manifest.json") || is_link("$source/manifest.json")
        || file_exists("$source/api/.env") || is_link("$source/api/.env")) {
        throw new RuntimeException('Run this command in a freshly extracted release ZIP outside the live site.');
    }
    $release = json_decode(file_get_contents("$source/manifest.json"), true, 512, JSON_THROW_ON_ERROR);
    $files = $release['files'] ?? null;
    if (($release['name'] ?? null) !== 'formlogic' || ($release['layout'] ?? null) !== 'single-domain-v1'
        || empty($release['version']) || !is_array($files) || ($release['fileCount'] ?? null) !== count($files)) {
        throw new RuntimeException('Invalid FormLogic release inventory.');
    }
    foreach (['api/public/index.php', 'api/.env.example', 'api/vendor/autoload.php', 'api/VERSION',
        'api/resources/apache-public.conf', 'index.html', 'install.php', ...DeploymentLayout::ROUTING_FILES] as $required) {
        if (!isset($files[$required])) {
            throw new RuntimeException("Missing required release file: $required");
        }
    }
    $copies = ['manifest.json' => 'api/manifest.json'];
    if (is_file("$source/manifest.sig.json") && !is_link("$source/manifest.sig.json")) {
        $copies['manifest.sig.json'] = 'api/manifest.sig.json';
    }
    foreach ($files as $path => $hash) {
        $destination = installPath($path, $wizard);
        $file = "$source/$path";
        if (!is_file($file) || is_link($file) || realpath($file) !== str_replace('/', DIRECTORY_SEPARATOR, $file)
            || !is_string($hash) || !hash_equals($hash, hash_file('sha256', $file))) {
            throw new RuntimeException("Release integrity check failed for $path");
        }
        if ($destination !== null) {
            $copies[$path] = $destination;
        }
    }
    return $copies;
}

function prepareSite(string $source, string $site, array $copies, bool $wizard): void
{
    $stage = dirname($site) . '/.formlogic-' . bin2hex(random_bytes(10));
    if (!mkdir($stage, 0700)) {
        throw new RuntimeException('Cannot create the staging directory.');
    }
    try {
        foreach ($copies as $path => $relative) {
            $out = "$stage/$relative";
            $private = str_starts_with($relative, 'api/');
            if (!is_dir(dirname($out)) && !mkdir(dirname($out), $private ? 0750 : 0755, true)) {
                throw new RuntimeException("Cannot create directory for $relative");
            }
            $executable = in_array($relative, [
                'api/bin/runtime/formlogic-runtime-linux-x86_64',
                'api/resources/softn-native/bin/softn-runner-linux-x86_64',
            ], true);
            if (file_exists($out) || !copy("$source/$path", $out)
                || !chmod($out, $executable ? 0750 : ($private ? 0640 : 0644))) {
                throw new RuntimeException("Cannot install $relative");
            }
        }
        $config = "$stage/apache-formlogic.conf";
        if (!file_put_contents($config, apacheConfig($site, $source, $wizard)) || !chmod($config, 0640)
            || !chmod($stage, 0750) || file_exists($site) || is_link($site) || !rename($stage, $site)) {
            throw new RuntimeException('Cannot publish the prepared site. Check the destination and its permissions.');
        }
    } finally {
        if (is_dir($stage)) {
            $entries = new RecursiveDirectoryIterator($stage, FilesystemIterator::SKIP_DOTS);
            foreach (new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($stage);
        }
    }
}

try {
    $source = dirname(__DIR__, 2);
    if ($argc === 2 && $argv[1] === '--check') {
        releaseFiles($source, true);
        echo "Public layout verified.\n";
        exit(0);
    }
    $wizard = ($argv[2] ?? '') === '--wizard';
    $configOnly = ($argv[2] ?? '') === '--apache-config';
    if ($argc !== ($wizard || $configOnly ? 3 : 2) || $argv[1] === '' || str_starts_with($argv[1], '-')) {
        throw new RuntimeException('Usage: php api/bin/install-public.php NEW_SITE_DIRECTORY [--wizard] | SITE_DIRECTORY --apache-config | --check');
    }
    $parent = realpath(dirname($argv[1]));
    $name = basename($argv[1]);
    $site = $parent . DIRECTORY_SEPARATOR . $name;
    if (!$parent || !is_dir($parent) || in_array($name, ['', '.', '..'], true)
        || (!$configOnly && file_exists($site)) || DeploymentLayout::isLinkedPath($site)
        || str_starts_with($site . DIRECTORY_SEPARATOR, $source . DIRECTORY_SEPARATOR)
        || preg_match('~["$\x00-\x1f*?\[\]]~', $site) || (DIRECTORY_SEPARATOR === '/' && str_contains($site, '\\'))) {
        throw new RuntimeException('Choose a new site directory outside the extracted ZIP, under an existing parent.');
    }
    $copies = releaseFiles($source, $wizard);
    if ($configOnly) {
        // Regenerate routes only from a verified archive. Never include writable site files in Apache config.
        echo apacheConfig($site, $source, false);
        exit(0);
    }
    // The operator may have a 0077 shell umask. Private directories still need
    // group traversal when Apache and PHP run as a separate service account.
    umask(0022);
    prepareSite($source, $site, $copies, $wizard);
    echo "Prepared $site\nServe only $site/public. Review $site/apache-formlogic.conf before enabling it.\n";
    echo $wizard ? "Protect /install.php with INSTALL_TOKEN. Delete public/install.php after setup.\n"
        : "Configure api/.env and follow the manual setup in INSTALL.txt.\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
