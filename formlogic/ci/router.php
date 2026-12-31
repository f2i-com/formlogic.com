<?php
/**
 * Single-origin router for the E2E CI job (and local full-stack smoke) — serves the built SPA and the
 * API from ONE origin so cookies are same-origin (no cross-site Secure-cookie-over-HTTP problem):
 *
 *   php -S 127.0.0.1:8080 -t formlogic/ui/dist formlogic/ci/router.php
 *
 * `/api/*` is handed to the real Slim front controller; existing static files are served by the built-in
 * server; everything else falls back to the SPA's index.html (client-side routing). The SPA must be built
 * with VITE_API_URL=/api so it calls this same origin.
 *
 * The hosted app runtime and the embedded editors are the exception to "let the built-in server serve
 * static files": production gets their headers from ui/public/.htaccess (docs/HOSTED_APPS.md, "static-asset
 * CORS requirements"), which PHP's built-in server never reads. The runtime runs in a sandboxed iframe with
 * an opaque origin, so its module scripts and wasm are cross-origin fetches that need
 * `Access-Control-Allow-Origin: *`, and the entry documents need the framing headers; without them the
 * frame stays blank and no golden path can render a hosted app.
 */

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$dist = __DIR__ . '/../ui/dist';

// API → the real backend entry point (its own __DIR__ keeps autoload/.env resolution correct).
if ($uri === '/api' || str_starts_with($uri, '/api/')) {
    require __DIR__ . '/../backend/public/index.php';
    return true;
}

// OAuth discovery documents for the MCP connector flow — the backend serves these at the domain ROOT
// (mirrors the ui/public/.htaccess well-known rules): the RFC 9728 protected-resource subtree and the
// RFC 8414 authorization-server metadata. /oauth/authorize is an SPA route (fallback below).
if (preg_match('#^/\.well-known/(oauth-protected-resource(/.*)?|oauth-authorization-server(/.*)?|openid-configuration)$#', $uri)) {
    require __DIR__ . '/../backend/public/index.php';
    return true;
}

// Custom-domain launch endpoints the backend answers per Host at the domain root (mirrors the .htaccess
// rules): the signed client manifest, Android App Links, the same-origin PWA manifest, and the Aokie
// Companion's discovery. Served as the SPA here, a domain's manifest was its index.html.
if (preg_match('#^/(manifest\.json|\.well-known/(formlogic-app|assetlinks)\.json|\.well-known/aokie-companion(\.json)?)$#', $uri)) {
    require __DIR__ . '/../backend/public/index.php';
    return true;
}

// The site's root, for everyone (mirrors the .htaccess rule): the site's page from the backend, with a
// domain's app named in its head (AppLookController::sitePage).
if ($uri === '/' && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    require __DIR__ . '/../backend/public/index.php';
    return true;
}

// A link-preview service fetching the root or /app/<slug> (mirrors the .htaccess rule): the app's name,
// description and image (AppLookController::sharePage).
if (preg_match('#^/(app/[^/]+(/native)?/?)?$#', $uri) && preg_match('~(facebookexternalhit|Twitterbot|Slackbot|Discordbot|LinkedInBot|WhatsApp|TelegramBot|SkypeUriPreview|redditbot|Pinterestbot|Embedly|vkShare|Iframely|Mastodon|Bluesky)~i', $_SERVER['HTTP_USER_AGENT'] ?? '')) {
    require __DIR__ . '/../backend/public/index.php';
    return true;
}

// SEO endpoints (robots.txt, sitemap.xml, /app/<slug>/sitemap.xml) and non-static SoftN HTML
// subpages (/about.html, /app/<slug>/about.html) served through the backend (mirrors .htaccess).
if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    if (preg_match('#^/(robots\.txt|sitemap\.xml|app/[^/]+/sitemap\.xml|industries(?:/.*)?)$#', $uri)) {
        require __DIR__ . '/../backend/public/index.php';
        return true;
    }
    if (!is_file($dist . $uri) && preg_match('#^/(app/[^/]+(/native)?/?|.*\.html?)$#i', $uri)) {
        require __DIR__ . '/../backend/public/index.php';
        return true;
    }
}

// Mirror ui/public/.htaccess dot-file and backup/dump blocking (outside /api and /.well-known).
if (preg_match('#(?:^|/)\.(?!well-known(?:/|$))#i', $uri)
    || preg_match('#\.(?:bak|old|orig|save|swp|sql(?:\.gz)?|sqlite3?(?:-wal|-shm)?|db|tar|tar\.gz|tgz|zip|7z|rar)$#i', $uri)) {
    http_response_code(404);
    return true;
}

// The hosted runtime, the embedded editors and the site's ZIPP folder, with the headers the
// .htaccess files give them in production (ui/public/zipp/.htaccess for the last).
if (preg_match('#^/(hosted-runtime|app-editors|zipp)/#i', $uri)) {
    $root = realpath($dist);
    $candidate = $root !== false ? realpath($root . $uri) : false;
    if ($candidate !== false && is_dir($candidate)) {
        $candidate = realpath($candidate . DIRECTORY_SEPARATOR . 'index.html');
    }
    if ($root !== false && $candidate !== false && str_starts_with($candidate, $root . DIRECTORY_SEPARATOR) && is_file($candidate)) {
        $relPath = '/' . str_replace('\\', '/', substr($candidate, strlen($root) + 1));
        $types = [
            'js' => 'application/javascript', 'mjs' => 'application/javascript', 'wasm' => 'application/wasm',
            'json' => 'application/json', 'css' => 'text/css', 'html' => 'text/html; charset=UTF-8',
            'svg' => 'image/svg+xml', 'png' => 'image/png', 'woff2' => 'font/woff2', 'woff' => 'font/woff',
            'ico' => 'image/x-icon', 'map' => 'application/json', 'txt' => 'text/plain; charset=UTF-8',
            'onnx' => 'application/octet-stream', 'bin' => 'application/octet-stream',
        ];
        $ext = strtolower(pathinfo($candidate, PATHINFO_EXTENSION));
        header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
        header('X-Content-Type-Options: nosniff');
        header('Access-Control-Allow-Origin: *');
        // Mirrors ui/public/.htaccess IS_APP_FRAME, host.html included: the hosted runtime's
        // second entry document serves host-js under a policy carrying 'unsafe-eval', so it is
        // framed under exactly the same rule as index.html and never a looser one.
        if (preg_match('#^/(hosted-runtime/(index\.html|host\.html)|app-editors/(builder|studio)/index\.html)$#i', $relPath)) {
            header('X-Frame-Options: SAMEORIGIN');
            // And .htaccess IS_APP_RUNTIME: the runtime documents sandbox themselves.
            $sandbox = stripos($relPath, '/hosted-runtime/') === 0 ? 'sandbox allow-scripts allow-downloads; ' : '';
            header("Content-Security-Policy: {$sandbox}frame-ancestors 'self'; base-uri 'self'; object-src 'none'");
            // And its no-transform: a CDN leaves the app's documents as they were sent.
            if ($sandbox !== '') header('Cache-Control: no-cache, no-transform');
        }
        // A ZIPP folder is named by its engine, so its files never change.
        // So is a build file named after its content (.htaccess IS_HASHED_FILE).
        if (stripos($relPath, '/zipp/') === 0
            || preg_match('#^/(hosted-runtime/assets|app-editors/[^/]+/assets)/[^/]+-[A-Za-z0-9_-]{8}\.[a-z0-9]+$#', $relPath)) header('Cache-Control: public, max-age=31536000, immutable');
        header('Content-Length: ' . filesize($candidate));
        readfile($candidate);
        return true;
    }
    // Missing build/runtime assets return 404, never the app shell.
    if (preg_match('#^/(hosted-runtime/assets|app-editors/[^/]+/assets|zipp)/#i', $uri)) {
        http_response_code(404);
        return true;
    }
}

// Missing hashed bundle assets return 404 rather than HTML SPA fallback (mirrors .htaccess).
if (preg_match('#^/assets/#i', $uri)) {
    $root = realpath($dist);
    $file = $root !== false ? realpath($root . $uri) : false;
    if ($root === false || $file === false || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !is_file($file)) {
        http_response_code(404);
        return true;
    }
}

// Mirrors ui/public/.htaccess IS_SCREEN_HOST, so the end-to-end suite runs custom screens
// under the framing rule they get on a real server: sandboxed, and framed by anything.
if (strtolower($uri) === '/screen-host.html' && is_file($dist . '/screen-host.html')) {
    header('Content-Type: text/html; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: sandbox allow-scripts; frame-ancestors *; base-uri 'self'; object-src 'none'");
    readfile($dist . '/screen-host.html');
    return true;
}

// Let the built-in server serve a real static asset from the doc root (dist).
if ($uri !== '/') {
    $root = realpath($dist);
    $file = $root !== false ? realpath($root . $uri) : false;
    if ($root !== false && $file !== false && str_starts_with($file, $root . DIRECTORY_SEPARATOR) && is_file($file)) {
        // A player moves to another place in a recording by asking for the bytes from there. Apache answers
        // that; the built-in server sends the whole file again, and the browser goes back to the start.
        $size = (int) filesize($file);
        if (preg_match('#\.mp3$#i', $file) && preg_match('/^bytes=(\d+)-(\d*)$/D', $_SERVER['HTTP_RANGE'] ?? '', $range)) {
            $from = (int) $range[1];
            $to = $range[2] === '' ? $size - 1 : min((int) $range[2], $size - 1);
            if ($from > $to) {
                http_response_code(416);
                header("Content-Range: bytes */$size");
                return true;
            }
            http_response_code(206);
            header('Content-Type: audio/mpeg');
            header('Accept-Ranges: bytes');
            header("Content-Range: bytes $from-$to/$size");
            header('Content-Length: ' . ($to - $from + 1));
            echo file_get_contents($file, false, null, $from, $to - $from + 1);
            return true;
        }
        return false;
    }
}

// SPA fallback (client-side routes), under the app shell's framing rule from ui/public/.htaccess:
// no page of it may be framed, save the public form runtime (/form/..., embeddable anywhere). Sent
// here too so the end-to-end suite runs under it. Without it, a page that framed the app shell
// (the SoftN workspace's preview did, until v0.1.16) worked here and was refused by the browser on
// every real server.
header('Content-Type: text/html; charset=UTF-8');
if (stripos($uri, '/form/') === 0) {
    header("Content-Security-Policy: frame-ancestors *; base-uri 'self'; object-src 'none'");
} else {
    header('X-Frame-Options: DENY');
    header("Content-Security-Policy: frame-ancestors 'none'; base-uri 'self'; object-src 'none'");
}
readfile($dist . '/index.html');
return true;
