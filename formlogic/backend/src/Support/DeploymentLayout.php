<?php

declare(strict_types=1);

namespace FormLogic\Support;

/** Resolve deployment paths from the installation, never from an incoming Host header. */
final class DeploymentLayout
{
    public const ROUTING_FILES = ['.htaccess', 'hosted-runtime/.htaccess', 'zipp/.htaccess'];

    /** Windows directory junctions can pass is_link(). Compare the leaf against its resolved parent. */
    public static function isLinkedPath(string $path): bool
    {
        if (is_link($path)) {
            return true;
        }
        if (PHP_OS_FAMILY !== 'Windows' || ($resolved = realpath($path)) === false) {
            return false;
        }
        $expected = rtrim((string) realpath(dirname($path)), '/\\') . DIRECTORY_SEPARATOR . basename($path);
        return strcasecmp($resolved, $expected) !== 0;
    }

    /**
     * A split deployment also includes an explicitly configured, disjoint static root.
     * Keep the development checkout separate: ui/dist may contain an api junction.
     *
     * @return array{apiRoot:string,webRoot:?string,mode:string,supported:bool,split:bool,error?:string}
     */
    public static function detect(string $apiRoot, ?string $override = null): array
    {
        $apiRoot = rtrim($apiRoot, '/\\');
        $fail = static fn(string $reason): array => [
            'apiRoot' => $apiRoot, 'webRoot' => null, 'mode' => 'unknown',
            'supported' => false, 'split' => false, 'error' => $reason,
        ];
        $api = realpath($apiRoot);
        if ($api === false || !is_dir($api)) {
            return $fail('The backend directory could not be resolved.');
        }
        $parent = dirname($api);
        $release = strtolower(basename($api)) === 'api';
        $flat = $release && is_file($parent . '/index.html');
        $split = $release && is_file($parent . '/public/index.html');
        $dev = $parent . '/ui/dist';
        $override = trim((string) $override);
        if ($override !== '') {
            $web = realpath($override);
            if ($web === false || !is_dir($web) || !is_file($web . '/index.html')) {
                return $fail('FORMLOGIC_WEB_ROOT must point to the directory containing the built index.html.');
            }
            $mode = 'env-override';
        } elseif ($flat && $split) {
            return $fail('Both index.html and public/index.html exist. Set FORMLOGIC_WEB_ROOT to the active document root.');
        } elseif ($split) {
            if (self::isLinkedPath($parent . '/public')) {
                return $fail('The public folder is linked. Set FORMLOGIC_WEB_ROOT explicitly to its real directory.');
            }
            $web = $parent . DIRECTORY_SEPARATOR . 'public';
            $mode = 'split';
        } elseif ($flat) {
            $web = $parent;
            $mode = 'deployed';
        } elseif (is_file($dev . '/index.html')) {
            $web = realpath($dev) ?: $dev;
            $mode = 'dev';
        } else {
            return $fail('Could not find the built web app. Set FORMLOGIC_WEB_ROOT to the directory containing index.html.');
        }

        $inside = static fn(string $path, string $root): bool =>
            str_starts_with($path . DIRECTORY_SEPARATOR, $root . DIRECTORY_SEPARATOR);
        $legacy = $release && $web === $parent;
        if (dirname($web) === $web || $inside($web, $api) || (!$legacy && $inside($api, $web))) {
            return $fail('The web root overlaps the private backend. Choose a separate public directory.');
        }
        $separate = !$legacy && ($release || $web !== realpath($dev));
        if (self::isLinkedPath($web . '/index.html')) {
            return $fail('The web root must contain a regular index.html file.');
        }
        if ($separate) {
            foreach (['api', 'backend'] as $private) {
                if (file_exists($web . '/' . $private) || self::isLinkedPath($web . '/' . $private)) {
                    return $fail("The public folder also contains $private. Verify the active backend and remove the duplicate or link before upgrading.");
                }
            }
        }
        return [
            'apiRoot' => $apiRoot, 'webRoot' => $web, 'mode' => $mode,
            'supported' => true, 'split' => $separate,
        ];
    }

    /** Public assets from a verified ZIP. Routing files and operator data are handled separately. */
    public static function isPublicFile(string $relative): bool
    {
        if ($relative === '' || str_contains($relative, '\\') || str_contains($relative, ':')
            || preg_match('~(?:^|/)(?:[.]|/|$)|[\x00-\x1f]~', $relative)
            || preg_match('~[.](?:php\d*|pht(?:ml)?|phar|cgi|pl|shtml|asp|aspx|sh)(?:[.]|/|$)~i', $relative)) {
            return false;
        }
        $parts = explode('/', $relative, 2);
        if (count($parts) === 1) {
            return in_array($relative, ['llms.txt', 'zipp-licenses.txt', 'manifest.webmanifest'], true)
                || preg_match('~[.](?:html|js|mjs|css|ico|png|svg|webp|jpg)$~D', $relative) === 1;
        }
        if (!in_array($parts[0], ['assets', 'images', 'screenshots', 'landing', 'bot', 'hosted-runtime', 'app-editors', 'zipp'], true)) {
            return false;
        }
        return in_array(basename($relative), ['LICENSE', 'NOTICE'], true)
            || preg_match('~[.](?:html|css|js|mjs|json|wasm|wasm[.]br|ttsn|txt|md|png|jpe?g|svg|gif|webp|avif|ico|woff2?|ttf|otf|mp4|webm|mp3|wav)$~iD', $relative) === 1;
    }
}
