<?php
/**
 * FormLogic Installation Wizard
 *
 * A browser-based installer AND upgrader for FormLogic. It runs from these layouts:
 *   - source checkout (WAMP/XAMPP/LAMP): http://localhost/<your-folder>/formlogic/install.php
 *     (default checkout: http://localhost/formlogic-app/formlogic/install.php)
 *   - public document root: public/install.php and public/index.html, with api/ beside public/
 *   - flat release zip: install.php beside api/ at the web root
 * Both deployed layouts use https://your-domain/install.php.
 *
 * Fresh install: checks requirements and file permissions (fixing what it can and printing the
 * exact commands for what it can't — including the execute bit on the Linux sandbox binary, which zip
 * extraction commonly drops), writes the backend .env with generated secrets, creates the database
 * + schema, and finishes with copy-paste cron lines for the maintenance CLIs.
 *
 * Upgrade: when a configured .env + a database with FormLogic's core tables are detected, the
 * wizard offers "Upgrade existing installation" — the same guarded, idempotent schema path as
 * api/bin/upgrade.php (MySQLConnection::initializeSchema + runMigrations), plus the schema_meta
 * stamp (upgrade_source=installer).
 *
 * Who may run it: a first install is run from the server itself (this page opened there as
 * http://localhost/… or 127.0.0.1), or over the network by whoever holds the INSTALL_TOKEN the
 * operator set (`SetEnv INSTALL_TOKEN <a long random secret>` in the web-root .htaccess, then
 * install.php?token=<that secret>). Whoever finishes the wizard owns the site (flInstallerRefusal).
 *
 * IMPORTANT: Delete this file after installation is complete. It also hard-disables itself once a
 * configured .env exists — deliberately re-enable it with INSTALL_ENABLE=1 (e.g. `SetEnv
 * INSTALL_ENABLE 1` in the web-root .htaccess) to use the upgrade mode, then remove that again.
 * While that is set the wizard answers anyone who can reach the site, so an installed site is only
 * inspected and upgraded through it. Its configuration is replaced only from the server itself by
 * a caller that has also proven the INSTALL_TOKEN (flInstallerActionAllowed).
 */

declare(strict_types=1);

// Test harness: define FORMLOGIC_INSTALL_NO_RUN before requiring this file to load
// the function definitions only — every top-level wizard runtime step (guards,
// session, POST handling, HTML) is skipped. PHP hoists unconditional top-level
// function declarations at compile time, so they all remain callable.
if (defined('FORMLOGIC_INSTALL_NO_RUN')) {
    return;
}

// Security headers for every installer response (never framed, never sniffed, never cached).
if (!headers_sent()) {
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
}

/** Writable paths are relative to the backend, even when that directory is outside the web root. */
function flStorageDirs(): array
{
    return [
        'storage/forms', 'storage/hosted-apps', 'storage/native-apps', 'storage/native-app-uploads',
        'storage/packs', 'storage/uploads', 'storage/pack-screenshots', 'logs',
    ];
}

/** PHP's is_link() can miss Windows directory junctions. */
function flInstallerLinkedPath(string $path): bool
{
    if (is_link($path)) return true;
    if (PHP_OS_FAMILY !== 'Windows') return false;
    $resolved = realpath($path);
    if ($resolved === false) return false;
    $expected = rtrim((string) realpath(dirname($path)), '\\/') . DIRECTORY_SEPARATOR . basename($path);
    return strcasecmp($resolved, $expected) !== 0;
}

/**
 * Resolve the backend before checking for an existing installation. In particular, a second
 * api/ accidentally unpacked into public/ must never hide a configured private api/.env.
 * This file also runs standalone, before Composer is available.
 */
function flResolveInstallerBackend(string $root, string $documentRoot = '', bool $expectSplit = false): string
{
    $api = $root . '/api';
    $source = $root . '/backend';
    $sibling = dirname($root) . '/api';
    $hasApi = file_exists($api) || is_link($api);
    $hasSource = file_exists($source) || is_link($source);
    if ($expectSplit || (basename($root) === 'public' && (@file_exists($sibling) || @is_link($sibling)))) {
        if (basename($root) !== 'public' || $hasApi || $hasSource || !@is_dir($sibling)
            || flInstallerLinkedPath($sibling) || flInstallerLinkedPath($root)
            || is_link($root . '/index.html') || !is_file($root . '/index.html')
            || flInstallerLinkedPath($sibling . '/public') || is_link($sibling . '/public/index.php')
            || !is_file($sibling . '/public/index.php')
            || (!is_file($sibling . '/.env.example') && !is_file($sibling . '/.env'))
            || ($documentRoot !== '' && realpath($documentRoot) !== realpath($root))) {
            throw new RuntimeException('Serve only public/ as the document root. Keep index.html and install.php there and a single private api/ beside public/. Check that the release is complete and uses real directories.');
        }
        $backend = $sibling;
    } elseif ($hasApi && !$hasSource && !is_file($root . '/public/index.html')) {
        $backend = $api;
    } elseif ($hasSource && !$hasApi && is_dir($root . '/ui')
        && !flInstallerLinkedPath($root . '/ui') && !is_link($root . '/ui/.env')) {
        $backend = $source;
    } else {
        throw new RuntimeException('Cannot identify a single FormLogic backend. For a public/ installation, put install.php in public/ and api/ beside public/.');
    }
    foreach (['', '.env', '.env.example', 'storage', ...flStorageDirs(), 'logs/installer.log'] as $path) {
        if (flInstallerLinkedPath($path === '' ? $backend : $backend . '/' . $path)) {
            throw new RuntimeException('The installer requires a real backend directory, configuration files and storage paths. Remove symbolic links before continuing.');
        }
    }
    $env = $backend . '/.env';
    if (!is_dir($backend) || !is_readable($backend) || (file_exists($env) && (!is_file($env) || !is_readable($env)))) {
        throw new RuntimeException('Check that PHP can read the backend directory and any existing .env before continuing.');
    }
    return $backend;
}

function flBackendDir(): string
{
    static $backend;
    return $backend ??= flResolveInstallerBackend(
        __DIR__,
        $_SERVER['DOCUMENT_ROOT'] ?? '',
        ($_SERVER['FORMLOGIC_SPLIT_ROOT'] ?? $_SERVER['REDIRECT_FORMLOGIC_SPLIT_ROOT'] ?? getenv('FORMLOGIC_SPLIT_ROOT')) === '1'
    );
}
function flUsesPublicFolder(): bool
{
    return flBackendDir() === dirname(__DIR__) . '/api';
}
function flUiDir(): ?string
{
    return flBackendDir() === __DIR__ . '/backend' ? __DIR__ . '/ui' : null;
}

// Prevent running if already installed and .env exists with a real JWT secret
try {
    if (is_link($_SERVER['SCRIPT_FILENAME'] ?? '')) {
        throw new RuntimeException('Copy install.php into the web root instead of linking to the installer.');
    }
    $envPath = flBackendDir() . '/.env';
} catch (RuntimeException $e) {
    http_response_code(403);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    } else {
        header('Content-Type: text/plain; charset=utf-8');
        echo $e->getMessage();
    }
    exit;
}
$alreadyInstalled = flEnvIsConfigured($envPath);

// ---------------------------------------------------------------------------
// Installer access guard
// ---------------------------------------------------------------------------
// The installer is a powerful setup tool — lock it down so it can't be abused if it's
// accidentally left online (flInstallerRefusal).
//
// A first install is run from the server itself, or by whoever holds the INSTALL_TOKEN the
// operator set in the server environment (`SetEnv INSTALL_TOKEN <a long random secret>` in
// .htaccess): whoever finishes the wizard owns the site. "From the server itself" means a direct
// request for the machine's own name: one that arrives through a proxy or tunnel on the same
// host, or that asks for the site's public name, is not local (flInstallerIsLocalRequest).
//
// Once installed, the web installer is hard-disabled regardless of origin, until INSTALL_ENABLE=1
// in the server environment re-opens its upgrade mode (`SetEnv INSTALL_ENABLE 1`).
$installEnableRaw = getenv('INSTALL_ENABLE');
if ($installEnableRaw === false || $installEnableRaw === '') {
    // Apache `SetEnv INSTALL_ENABLE 1` surfaces here (mod_php / FPM) even when getenv() misses it.
    $installEnableRaw = $_SERVER['INSTALL_ENABLE'] ?? ($_SERVER['REDIRECT_INSTALL_ENABLE'] ?? '');
}
$installEnabled = in_array(strtolower((string) $installEnableRaw), ['1', 'true', 'yes'], true);
$isLocalRequest = flInstallerIsLocalRequest($_SERVER);

// The shared secret (SetEnv INSTALL_TOKEN <random>). Configured, every caller must prove it. It
// is what a first install takes from anywhere but the server itself, and what replacing an
// installed site's configuration takes besides being on the server.
$installTokenRaw = getenv('INSTALL_TOKEN');
if ($installTokenRaw === false || $installTokenRaw === '') {
    $installTokenRaw = $_SERVER['INSTALL_TOKEN'] ?? ($_SERVER['REDIRECT_INSTALL_TOKEN'] ?? '');
}
$installToken = is_string($installTokenRaw) ? trim($installTokenRaw) : '';

// CSRF token & hardened session cookie (started before the post-install guard so the same
// browser session that just completed installation can invoke `delete_installer` once).
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443);
ini_set('session.use_strict_mode', '1');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();

// Whether this caller has proven the token: earlier in this browser session, or with this request.
$tokenProven = false;
if ($installToken !== '') {
    $expectedHash = hash('sha256', $installToken);
    $tokenProven = is_string($_SESSION['install_token_hash'] ?? null)
        && hash_equals($expectedHash, $_SESSION['install_token_hash']);
    if (!$tokenProven) {
        $provided = $_SERVER['HTTP_X_INSTALL_TOKEN']
            ?? ($_POST['install_token'] ?? ($_GET['token'] ?? ''));
        if (is_string($provided) && $provided !== '' && hash_equals($installToken, $provided)) {
            session_regenerate_id(true);
            $_SESSION['install_token_hash'] = $expectedHash;
            $tokenProven = true;
        }
    }
}

// The session that has just finished the install may delete install.php (or run the opted-in
// post-install ZIPP Runtime Extensions fetch): from the server itself, or as the holder of the
// token it installed with (a first install over the network).
$canDeleteAfterInstall = $alreadyInstalled
    && ($isLocalRequest || $installEnabled || $tokenProven)
    && (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST')
    && (
        ((($_POST['action'] ?? '') === 'delete_installer') && !empty($_SESSION['fl_install_completed']))
        || ((($_POST['action'] ?? '') === 'install_extensions') && !empty($_SESSION['fl_install_extensions_allowed']))
    );

$installerDenied = null;
$installerDeniedExtraHtml = '';
$backendRelName = basename(flBackendDir()); // 'api' (deployed zip) or 'backend' (source checkout)
$installerRefusal = flInstallerRefusal($alreadyInstalled, $installEnabled, $isLocalRequest, $installToken !== '', $canDeleteAfterInstall);
if ($installerRefusal === 'installed') {
    $installerDenied = 'FormLogic is already installed. For security the web installer disables itself '
        . 'once a configured ' . $backendRelName . '/.env exists — delete install.php now. '
        . 'To deliberately re-run it (e.g. to use the upgrade mode), set the environment variable INSTALL_ENABLE=1.';
    // The GET page gets the full upgrade story so an operator who lands here knows every path forward.
    $installerDeniedExtraHtml =
        '<h2 style="font-size:1.1rem;margin-top:1.5rem">Upgrading an existing installation?</h2>'
        . (flUsesPublicFolder() ? '<p>Run commands from the site directory above <code>public/</code>. Keep <code>api/</code> beside <code>public/</code> when updating.</p>' : '')
        . '<p>After replacing the files with a new release (keep <code>' . htmlspecialchars($backendRelName, ENT_QUOTES) . '/.env</code>'
        . ' and <code>' . htmlspecialchars($backendRelName, ENT_QUOTES) . '/storage/</code>!), any of these works:</p><ol>'
        . '<li>Recommended — the upgrade CLI, from a shell on the server:<br>'
        . '<code>php ' . htmlspecialchars($backendRelName, ENT_QUOTES) . '/bin/upgrade.php</code></li>'
        . '<li>Or just load the site once — pending schema migrations run automatically on the first request.</li>'
        . '<li>To use this wizard, temporarily set <code>INSTALL_ENABLE=1</code> in the server environment.'
        . ' On Apache use <code>SetEnv INSTALL_ENABLE 1</code> in the virtual host or, where enabled, the web-root'
        . ' <code>.htaccess</code>. Reload this page and run the upgrade. Then'
        . ' <strong>remove that line and delete install.php</strong>.</li></ol>';
} elseif ($installerRefusal === 'not_local') {
    $installerDenied = 'For security, a first install is run from the server itself: open this page there as '
        . 'http://localhost/… (or 127.0.0.1). To install over the network instead, set the environment variable '
        . 'INSTALL_TOKEN to a long random secret of your own and open this page with ?token=<that secret>. '
        . 'A request that reaches the server through a proxy or tunnel, or under the site\'s own name, counts as '
        . 'remote, even from the same machine.'
        // Said to whoever followed the older instructions, so they are not left reloading.
        . ($installEnabled ? ' INSTALL_ENABLE=1 is set, and does not open a first install: it re-opens the wizard on a site that is already installed.' : '');
    $installerDeniedExtraHtml =
        '<p style="margin-top:1rem">Installing over the network (e.g. a release zip uploaded to a remote host, or a'
        . ' server behind a proxy)? Temporarily add this line in the Apache virtual host or, where enabled, the web-root <code>.htaccess</code>,'
        . ' with a long random secret of your own in place of the last word:</p>'
        . '<pre style="background:#f1f5f9;padding:8px 12px;border-radius:8px"><code>SetEnv INSTALL_TOKEN replace-this-with-a-long-random-secret</code></pre>'
        . '<p>Then open <code>install.php?token=</code> followed by that secret. Whoever finishes this wizard owns the'
        . ' site, so the secret is what keeps a stranger from finishing it first.</p>'
        . '<p><strong>Remove the line and delete install.php as soon as you are done.</strong></p>';
}
if ($installerDenied !== null) {
    http_response_code(403);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => $installerDenied]);
    } else {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Installer disabled</title><style>pre{overflow-x:auto}code{overflow-wrap:anywhere}</style>'
            . '<body style="font:16px/1.5 system-ui,sans-serif;max-width:40rem;margin:4rem auto;padding:0 1rem;color:#0f172a">'
            . '<h1 style="font-size:1.4rem">Installer disabled</h1><p>'
            . htmlspecialchars($installerDenied, ENT_QUOTES) . '</p>'
            . $installerDeniedExtraHtml . '</body></html>';
    }
    exit;
}

// A configured INSTALL_TOKEN is asked of every caller the wizard answers, the server's own
// browser included. Past this point `$installToken !== ''` means it has been proven.
if ($installToken !== '' && !$tokenProven) {
    http_response_code(403);
    $tokenMsg = 'Installer token required or invalid. Supply the configured INSTALL_TOKEN via ?token= or X-Install-Token.';
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => $tokenMsg]);
    } else {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Installer token required</title>'
            . '<body style="font:16px/1.5 system-ui,sans-serif;max-width:40rem;margin:4rem auto;padding:0 1rem;color:#0f172a">'
            . '<h1 style="font-size:1.4rem">Installer token required</h1><p>'
            . htmlspecialchars($tokenMsg, ENT_QUOTES) . '</p></body></html>';
    }
    exit;
}

if (empty($_SESSION['install_csrf'])) {
    $_SESSION['install_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['install_csrf'];

// ---------------------------------------------------------------------------
// AJAX action handler
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');

    // Verify CSRF token
    if (!isset($_POST['csrf']) || !is_string($_POST['csrf']) || !hash_equals($csrfToken, $_POST['csrf'])) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Invalid security token. Please refresh the page.']);
        exit;
    }

    $action = is_string($_POST['action']) ? $_POST['action'] : '';
    $allowedPostInstallExt = ($action === 'install_extensions') && !empty($_SESSION['fl_install_extensions_allowed']);
    if (!$allowedPostInstallExt && !flInstallerActionAllowed($action, $alreadyInstalled, $isLocalRequest, $installToken !== '')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'This site is already installed, and the wizard only inspects and '
            . 'upgrades it. To change its configuration, edit ' . $backendRelName . '/.env on the server; or set the '
            . 'environment variable INSTALL_TOKEN to a secret of your own and open this page on the server itself, '
            . 'as http://localhost/…, with ?token=<that secret>.']);
        exit;
    }

    // Keep PHP warnings/fatals out of JSON, and return an actionable reference.
    ini_set('display_errors', '0');
    ob_start();
    $completed = false;
    register_shutdown_function(static function () use (&$completed): void {
        if ($completed) return;
        $last = error_get_last();
        if (!$last || !in_array($last['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) return;
        while (ob_get_level() > 0) ob_end_clean();
        http_response_code(500);
        header('Content-Type: application/json');
        $failure = flInstallerFailure(new RuntimeException($last['message']));
        echo json_encode($failure, JSON_INVALID_UTF8_SUBSTITUTE);
    });
    $result = flInstallerAction($action, $_POST);
    if ($action === 'run_install' && !empty($result['success'])) {
        $_SESSION['fl_install_completed'] = true;
        $_SESSION['fl_install_extensions_allowed'] = true;
    }
    if ($action === 'install_extensions') {
        unset($_SESSION['fl_install_extensions_allowed']);
    }
    ob_end_clean();
    $completed = true;
    if (isset($result['errorId'])) http_response_code(500);
    echo json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

// ---------------------------------------------------------------------------
// Input sanitization helpers
// ---------------------------------------------------------------------------
/** Record diagnostics privately; never echo raw PHP exceptions into the wizard. */
function flInstallerFailure(Throwable $error): array
{
    $id = str_replace('.', '', uniqid('install-', true));
    $line = '[' . $id . '] ' . get_class($error) . ': ' . $error->getMessage();
    error_log($line);
    $log = flBackendDir() . '/logs';
    if (is_dir($log) && is_writable($log)) @error_log($line . PHP_EOL, 3, $log . '/installer.log');
    return ['success' => false, 'errorId' => $id,
        'message' => 'Setup stopped unexpectedly. Reference: ' . $id . '. Check the hosting PHP error log or ' . basename(flBackendDir()) . '/logs/installer.log. Existing files may already have been created; reload and use Upgrade to resume without replacing configuration.'];
}

function flInstallerAction(string $action, array $data): array
{
    try {
        return match ($action) {
            'check_requirements' => checkRequirements(),
            'test_database' => testDatabase($data),
            'run_install' => runInstall($data),
            'install_extensions' => installZippExtensions($data),
            'detect_install' => detectExistingInstall(),
            'run_upgrade' => runUpgrade(),
            'delete_installer' => deleteInstallerSelf(),
            default => ['success' => false, 'message' => 'Unknown action'],
        };
    } catch (Throwable $error) {
        return flInstallerFailure($error);
    }
}

function deleteInstallerSelf(): array
{
    if (!flEnvIsConfigured(flBackendDir() . '/.env')) {
        return ['success' => false, 'message' => 'Complete installation before removing install.php.'];
    }
    if (!@unlink(__FILE__)) {
        return ['success' => false, 'message' => 'Could not delete install.php automatically — delete it manually from your web root.'];
    }
    return ['success' => true, 'message' => 'install.php has been deleted from the server.'];
}

/**
 * Post-install optional step: download, Ed25519-verify, and stage selected
 * ZIPP Runtime Extension packs from https://github.com/f2i-com/zipp-extensions
 * after explicit operator acceptance of LicenseRef-ZIPP-Runtime-Proprietary v1.1.
 */
function installZippExtensions(array $data): array
{
    $backendDir = flBackendDir();
    $autoload = $backendDir . '/vendor/autoload.php';
    if (!is_file($autoload)) {
        return [
            'success' => false,
            'message' => 'PHP dependencies are not installed yet — install ZIPP Runtime Extensions from Admin → Platform → Runtime extensions after running composer install.',
        ];
    }
    require_once $autoload;
    if (!class_exists(\FormLogic\Services\ZippExtensionInstallerService::class)) {
        return ['success' => false, 'message' => 'ZIPP Runtime Extensions installer service is unavailable in this build.'];
    }
    $acceptLicense = !empty($data['ext_accept_license']);
    $authority = !empty($data['ext_accept_license']);
    if (!$acceptLicense) {
        return ['success' => false, 'message' => 'You must accept the ZIPP Runtime Extensions Proprietary Licence (v1.1) before installing.'];
    }
    $rawRuntimes = trim((string) ($data['ext_runtimes'] ?? ''));
    $runtimes = $rawRuntimes !== ''
        ? array_values(array_filter(array_map('trim', explode(',', $rawRuntimes)), static fn (string $s): bool => $s !== ''))
        : null;
    $tokenRaw = trim((string) ($data['ext_entitlement_token'] ?? ''));
    $uiDir = flUiDir();
    $webRoot = $uiDir !== null ? ($uiDir . '/public') : __DIR__;
    try {
        $installer = new \FormLogic\Services\ZippExtensionInstallerService($backendDir, $webRoot);
        $res = $installer->install(
            $runtimes,
            $acceptLicense,
            $authority,
            'installer',
            'install.php',
            true,
            null,
            $tokenRaw !== '' ? $tokenRaw : null,
            true
        );
        $labels = array_map(
            static fn (array $r): string => "{$r['runtimeId']} {$r['version']}",
            $res['installed'] ?? []
        );
        return [
            'success' => true,
            'installed' => $res['installed'] ?? [],
            'message' => 'Installed and verified ' . count($labels) . ' ZIPP Runtime Extension pack(s): ' . implode(', ', $labels),
        ];
    } catch (\Throwable $e) {
        return [
            'success' => false,
            'message' => 'ZIPP Runtime Extensions install did not finish: ' . $e->getMessage() . ' (You can install or retry anytime in Admin → Platform → Runtime extensions.)',
        ];
    }
}

/** A .env that carries a real JWT secret is what marks the site as installed. */
function flEnvIsConfigured(string $envPath): bool
{
    if (!is_file($envPath)) {
        return false;
    }
    $content = @file_get_contents($envPath);
    return is_string($content) && preg_match('/^JWT_SECRET=.{32,}/m', $content) === 1;
}

/**
 * Whether the request comes from the machine itself. REMOTE_ADDR alone does not say so: behind
 * a reverse proxy or a tunnel on the same host (nginx or Caddy in front of Apache, cloudflared,
 * ngrok) every visitor on the internet arrives from 127.0.0.1. Such a hop adds a forwarding
 * header and a browser on the server talking to the web server directly sends none, so a request
 * that carries one is not local. Forging one only makes the sender remote.
 *
 * A hop that adds no header (stunnel, an SSH or kubectl port forward, socat, HAProxy without
 * `option forwardfor`) passes a visitor's request on as it came, and it came for the site's
 * public name. So the name asked for has to be the machine's own too (flInstallerIsLoopbackHost):
 * a visitor who typed the site's address is not local, whatever carried the request here.
 *
 * This narrows who looks local; it proves nothing. The Host header is the sender's to write, and
 * a proxy that rewrites it to its upstream's address (nginx `proxy_pass` with no
 * `proxy_set_header Host`) sends a loopback name for everyone. What must not rest on a guess
 * about the network rests on the INSTALL_TOKEN (flInstallerActionAllowed).
 *
 * @param array<string,mixed> $server $_SERVER
 */
function flInstallerIsLocalRequest(array $server): bool
{
    if (!in_array($server['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1', 'localhost'], true)) {
        return false;
    }
    $forwarding = [
        'HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED_HOST', 'HTTP_X_FORWARDED_PROTO', 'HTTP_FORWARDED',
        'HTTP_X_REAL_IP', 'HTTP_VIA', 'HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP',
        'HTTP_X_CLIENT_IP', 'HTTP_CLIENT_IP',
    ];
    foreach ($forwarding as $header) {
        if (isset($server[$header]) && $server[$header] !== '') {
            return false;
        }
    }
    return flInstallerIsLoopbackHost($server['HTTP_HOST'] ?? null);
}

/**
 * Whether a request's Host names the machine it arrived at: `localhost`, `127.0.0.1` or `[::1]`,
 * with or without a port. No Host at all is not one of them.
 */
function flInstallerIsLoopbackHost(mixed $host): bool
{
    return is_string($host) && preg_match('/^(?:localhost|127\.0\.0\.1|\[::1\])(?::\d{1,5})?$/Di', $host) === 1;
}

/**
 * Why the wizard does not answer a request at all, or null when it does (what it may then be asked
 * is flInstallerActionAllowed's, and a configured INSTALL_TOKEN is asked for after this).
 *
 *  - 'installed': the site is installed, and the wizard is closed until INSTALL_ENABLE=1 opens
 *    its upgrade mode. The one request let through is the browser session that has just finished
 *    the install deleting install.php.
 *  - 'not_local': nothing is installed yet, and whoever finishes the wizard owns the site. That
 *    is for a request from the server itself, or for whoever holds the INSTALL_TOKEN the operator
 *    set, and for nobody else. INSTALL_ENABLE=1 does not open it: that says the wizard may be
 *    reached, to anyone who can reach the site.
 */
function flInstallerRefusal(bool $alreadyInstalled, bool $installEnabled, bool $isLocalRequest, bool $tokenConfigured, bool $deletingAfterInstall = false): ?string
{
    if ($alreadyInstalled) {
        return $installEnabled || $deletingAfterInstall ? null : 'installed';
    }
    return $isLocalRequest || $tokenConfigured ? null : 'not_local';
}

/**
 * What a caller may ask of the wizard. Once the site is installed it is only inspected and
 * upgraded, unless the caller is on the server itself AND has proven the INSTALL_TOKEN.
 * INSTALL_ENABLE=1 on an installed site is how the upgrade mode is reached over the network, and
 * while it is set the wizard answers anyone: without this rule any visitor could replace the
 * site's .env (run_install with overwrite_env) and point it at a database of their own, or use
 * the connection test to probe the server's network.
 *
 * Being on the server is not proof enough for that on its own. It is read from the address the
 * request came from and the absence of a forwarding header (flInstallerIsLocalRequest), and a
 * hop that adds none makes every visitor look local: stunnel, an SSH or kubectl port forward,
 * socat, HAProxy without `option forwardfor`, nginx `proxy_pass` with no `proxy_set_header`.
 * The token is a secret only the operator set, so what replaces a live site's configuration
 * rests on that and not on a guess about the network.
 *
 * @param bool $tokenProven an INSTALL_TOKEN is configured and this caller has supplied it
 */
function flInstallerActionAllowed(string $action, bool $alreadyInstalled, bool $isLocalRequest, bool $tokenProven = false): bool
{
    if (!$alreadyInstalled || ($isLocalRequest && $tokenProven)) {
        return true;
    }
    return in_array($action, ['check_requirements', 'detect_install', 'run_upgrade', 'delete_installer'], true);
}

/**
 * Write the backend .env so that its secrets are never in a file others can read and a failed
 * write never leaves half a file: the content goes to a sibling that is made owner-only while
 * still empty, and takes the real name only once it is complete. The sibling's name starts with
 * ".env." so the web server rules that deny .env deny it too.
 */
function flWriteEnvFile(string $envPath, string $content): bool
{
    $tmp = $envPath . '.tmp-' . bin2hex(random_bytes(6));
    if (@file_put_contents($tmp, '') === false) {
        return false;
    }
    @chmod($tmp, 0600); // no effect on Windows, which has no such bits
    if (@file_put_contents($tmp, $content, LOCK_EX) !== strlen($content) || !@rename($tmp, $envPath)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/**
 * Keep the .env that is about to be replaced, beside it, as .env.backup-<UTC time>. Replacing it
 * generates new secrets and starts again from the template, so without the copy the old audit
 * key (which the existing audit log is signed with) and every setting added by hand would be
 * gone. Returns the backup's file name, or null when the copy could not be made.
 */
function flBackupEnvFile(string $envPath): ?string
{
    $content = @file_get_contents($envPath);
    if ($content === false) {
        return null;
    }
    $backup = $envPath . '.backup-' . gmdate('Ymd-His');
    for ($n = 2; file_exists($backup); $n++) {
        $backup = $envPath . '.backup-' . gmdate('Ymd-His') . '-' . $n;
    }
    return flWriteEnvFile($backup, $content) ? basename($backup) : null;
}

/** Bound optional provisioning below common proxy timeouts; terminate timed-out work. */
function flRunInstallerCommand(array $command, string $cwd, float $timeout = 20.0): array
{
    if (!function_exists('proc_open')) return ['exitCode' => -1, 'timedOut' => false, 'output' => 'PHP proc_open is disabled.'];
    // File-backed output avoids blocking pipe reads on Windows PHP.
    $capture = tempnam(sys_get_temp_dir(), 'fl-install-');
    if ($capture === false) return ['exitCode' => -1, 'timedOut' => false, 'output' => 'Could not create a private command log.'];
    @chmod($capture, 0600);
    try {
        $process = @proc_open($command, [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], 1 => ['file', $capture, 'w'], 2 => ['redirect', 1]], $pipes, $cwd, null, ['bypass_shell' => true]);
        if (!is_resource($process)) return ['exitCode' => -1, 'timedOut' => false, 'output' => 'Could not start PHP CLI.'];
        $started = microtime(true);
        $timedOut = false;
        do {
            $status = proc_get_status($process);
            if (!$status['running']) break;
            if (microtime(true) - $started >= $timeout) {
                $timedOut = true;
                proc_terminate($process, 9);
                break;
            }
            usleep(50000);
        } while (true);
        $closed = proc_close($process);
        clearstatcache(true, $capture);
        $output = file_get_contents($capture, false, null, max(0, (int) filesize($capture) - 8192));
        return ['exitCode' => $timedOut ? -1 : ($status['exitcode'] >= 0 ? $status['exitcode'] : $closed), 'timedOut' => $timedOut, 'output' => $output === false ? '' : $output];
    } finally {
        @unlink($capture);
    }
}

/**
 * The database host as typed into the wizard, checked before it goes into the PDO DSN
 * ("mysql:host=<host>;port=...") and into .env, where the backend builds the same DSN from it. A
 * host name, an IPv4 address or an IPv6 address (bare, or in brackets so a port can follow), with
 * an optional ":port" after a name, an IPv4 address or a bracketed IPv6 address. Anything else is
 * refused: a ';' or '=' in it would add DSN settings of the typer's own (unix_socket=, dbname=).
 *
 * Returns ['host' => what the DSN takes (an IPv6 address without brackets, which is how PDO
 * reads it), 'port' => the port written after it or null], or a message saying what is wrong.
 *
 * @return array{host:string, port:?string}|string
 */
function flParseDbHost(string $value): array|string
{
    $value = trim($value);
    $port = null;
    if (preg_match('/^\[([^\]]*)\](?::(\d{1,5}))?$/D', $value, $m) === 1) {
        $host = $m[1];
        $port = $m[2] ?? null;
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return 'The database host is not an IPv6 address inside the brackets.';
        }
    } elseif (filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
        $host = $value;
    } elseif (preg_match('/^([A-Za-z0-9_](?:[A-Za-z0-9_.-]{0,251}[A-Za-z0-9_])?)(?::(\d{1,5}))?$/D', $value, $m) === 1
        && !str_contains($m[1], '..')) {
        $host = $m[1];
        $port = $m[2] ?? null;
    } else {
        return 'The database host must be a host name or an IP address (an IPv6 address in brackets when a port follows it), optionally followed by :port.';
    }
    if ($port !== null && ((int) $port < 1 || (int) $port > 65535)) {
        return 'The port after the database host must be a number between 1 and 65535.';
    }
    return ['host' => $host, 'port' => $port];
}

function sanitizeIdentifier(string $value): string
{
    // Only allow alphanumeric, underscore, hyphen for DB identifiers
    return preg_replace('/[^a-zA-Z0-9_\-]/', '', $value);
}

function sanitizeEnvValue(string $value): string
{
    // Strip newlines and carriage returns to prevent .env injection
    return str_replace(["\r", "\n", "\0"], '', $value);
}

/**
 * Encode a value for a .env line that vlucas/phpdotenv (used by the backend) will parse back
 * verbatim. Plain values stay bare for readability; anything with characters phpdotenv treats
 * specially — spaces (parse error), '#' (inline comment), quotes, '$' (${VAR} interpolation),
 * or trailing whitespace — is double-quoted with '\', '"' and '$' escaped. Without this, a DB
 * password like "p@ss word" or "a#b" is silently truncated or crashes the backend on boot.
 */
function envEncode(string $value): string
{
    $value = str_replace(["\r", "\n", "\0"], '', $value);
    if ($value === '') {
        return '';
    }
    // A conservative "obviously safe" charset can be written unquoted (covers hosts, ports,
    // typical CORS origins like http://localhost:5173). /D rejects a trailing newline.
    if (preg_match('#^[A-Za-z0-9_.:/@-]+$#D', $value)) {
        return $value;
    }
    return '"' . str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], $value) . '"';
}

/**
 * Render the generated backend .env from the shipped .env.example template.
 *
 * Replacements use preg_replace_callback so each value is treated as a LITERAL — a
 * plain preg_replace interprets '$1'/'\1' in the value as backreferences, which would
 * corrupt any password containing '$' followed by a digit (e.g. "pa$1ss" -> "pass").
 * envEncode() then makes each value safe for phpdotenv to read back exactly.
 *
 * Production-safe by default (audit DEPLOY-001): APP_ENV/APP_DEBUG are ALWAYS
 * written — production/false unless the operator explicitly selected the
 * development install mode — so a deployment can never silently inherit
 * .env.example's development defaults.
 *
 * @param array{devMode:bool,betaMode?:bool,dbHost:string,dbPort:string,dbName:string,dbUser:string,dbPass:string,corsOrigin:string,jwtSecret:string,auditKey:string,dataKey?:string,webRoot?:?string} $values
 */
function flRenderEnvContent(string $template, array $values): string
{
    $replacements = [
        '/^APP_ENV=.*/m' => 'APP_ENV=' . ($values['devMode'] ? 'development' : 'production'),
        '/^APP_DEBUG=.*/m' => 'APP_DEBUG=' . ($values['devMode'] ? 'true' : 'false'),
        '/^DB_HOST=.*/m' => 'DB_HOST=' . envEncode($values['dbHost']),
        '/^DB_PORT=.*/m' => 'DB_PORT=' . $values['dbPort'],             // digit-validated by the caller
        '/^DB_DATABASE=.*/m' => 'DB_DATABASE=' . envEncode($values['dbName']),
        '/^DB_USERNAME=.*/m' => 'DB_USERNAME=' . envEncode($values['dbUser']),
        '/^DB_PASSWORD=.*/m' => 'DB_PASSWORD=' . envEncode($values['dbPass']),
        '/^JWT_SECRET=.*/m' => 'JWT_SECRET=' . $values['jwtSecret'],    // generated hex
        '/^CORS_ORIGIN=.*/m' => 'CORS_ORIGIN=' . envEncode($values['corsOrigin']),
        // Connecting a domain needs this, and the wizard has just been told the site's address.
        '/^# APP_URL=.*/m' => 'APP_URL=' . envEncode($values['corsOrigin']),
        '/^# AUDIT_HMAC_KEY=.*/m' => 'AUDIT_HMAC_KEY=' . $values['auditKey'], // generated hex
        '/^# DATA_ENCRYPTION_KEY=.*/m' => 'DATA_ENCRYPTION_KEY=' . ($values['dataKey'] ?? ''), // generated hex
        // .env.example ships the key commented out; write it explicitly either way so the
        // deployment's sign-up policy is visible in .env rather than inherited from a default.
        '/^# BETA_MODE=.*/m' => 'BETA_MODE=' . (!empty($values['betaMode']) ? 'true' : 'false'),
    ];
    foreach ($replacements as $pattern => $replacement) {
        $template = preg_replace_callback($pattern, static fn () => $replacement, $template, 1);
    }
    if (isset($values['webRoot'])) {
        $setting = 'FORMLOGIC_WEB_ROOT=' . envEncode($values['webRoot']);
        $template = preg_replace_callback('/^#?\h*FORMLOGIC_WEB_ROOT=.*/m', static fn () => $setting, $template, 1, $count);
        if (!$count) {
            $template = rtrim($template, "\r\n") . "\n" . $setting . "\n";
        }
    }
    return $template;
}

// ---------------------------------------------------------------------------
// Requirement checks
// ---------------------------------------------------------------------------
/** The source-build toolchain range in ui/package.json; unrelated to a packaged native runtime's minimum. */
function flSourceNodeVersionSupported(string $version): bool
{
    if (!preg_match('/^v?(\d+)\.(\d+)\.(\d+)$/D', $version, $parts)) return false;
    $normalized = $parts[1] . '.' . $parts[2] . '.' . $parts[3];
    return ((int) $parts[1] === 22 && version_compare($normalized, '22.22.2', '>='))
        || ((int) $parts[1] === 24 && version_compare($normalized, '24.15.0', '>='))
        || (int) $parts[1] >= 26;
}

/** A version check, not a substitute for the native panel's worker/capability/storage preflight. */
function flNativeNodeRequirement(?string $version, ?array $protocol, bool $canStart): array
{
    $minimum = $protocol['minimumNode'] ?? null;
    $knownMinimum = is_string($minimum) && preg_match('/^\d+\.\d+\.\d+$/D', $minimum) === 1;
    $validVersion = is_string($version) && preg_match('/^v?\d+\.\d+\.\d+$/D', $version) === 1;
    return [
        'label' => 'Node.js (native app hosting; optional for forms)',
        'required' => $knownMinimum ? '>= ' . $minimum . ' (bundled runtime)' : 'Prepared native runtime and compatible Node.js',
        'current' => !$canStart ? 'PHP proc_open is disabled' : ($validVersion ? $version : 'Not found or could not be executed'),
        'pass' => $canStart && $knownMinimum && $validVersion && version_compare(ltrim($version, 'v'), $minimum, '>='),
        'help' => (!$knownMinimum ? 'The prepared runtime must include host-protocol.json with minimumNode. ' : '')
            . 'Native apps need Node.js on the server, including a prebuilt release install. Set FORMLOGIC_NODE_BIN for the web server if Node is not in PATH. '
            . 'This checks the version only; run the native app panel preflight before publishing to verify Node options, SQLite, worker startup and storage. Forms and named hosted actions use the bundled sandbox without Node.',
    ];
}

function checkRequirements(): array
{
    $checks = [];

    // PHP version
    $phpVersion = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
    $checks['php_version'] = [
        'label' => 'PHP Version',
        'required' => '>= 8.2',
        'current' => $phpVersion,
        'pass' => version_compare($phpVersion, '8.2.0', '>='),
    ];

    // Extensions
    $requiredExtensions = ['pdo_mysql', 'pdo_sqlite', 'mbstring', 'json', 'openssl', 'fileinfo', 'sodium'];
    foreach ($requiredExtensions as $ext) {
        $checks['ext_' . $ext] = [
            'label' => "PHP Extension: $ext",
            'required' => 'Installed',
            'current' => extension_loaded($ext) ? 'Installed' : 'Missing',
            'pass' => extension_loaded($ext),
        ];
    }

    // sqlite3 is not critical: only updating a native app needs it (a failed update restores the
    // app's database through SQLite's backup API). Its key does not start with ext_, so a missing
    // one is listed as an optional requirement and does not stop the wizard.
    $checks['sqlite3'] = [
        'label' => 'PHP Extension: sqlite3 (updating native apps)',
        'required' => 'Installed',
        'current' => extension_loaded('sqlite3') ? 'Installed' : 'Missing',
        'pass' => extension_loaded('sqlite3'),
        'help' => extension_loaded('sqlite3') ? '' : 'Needed only to update a native app: an update is refused without it. Forms and first native installs work. Enable it (php-sqlite3 on Debian/Ubuntu, extension=sqlite3 in php.ini).',
    ];

    // Composer dependencies
    $backendDir = flBackendDir();
    $backendRel = basename($backendDir);
    $vendorExists = is_dir($backendDir . '/vendor');
    $checks['composer'] = [
        'label' => 'Composer Dependencies',
        'required' => 'Installed',
        'current' => $vendorExists ? 'Installed' : 'Not installed',
        'pass' => $vendorExists,
        'help' => $vendorExists ? '' : "Run: cd {$backendRel} && composer install",
    ];

    // Write permissions — the wizard tries to FIX what it can first (create missing dirs, loosen
    // the mode when PHP owns the dir) and prints the exact commands for anything it can't.
    $isWin = stripos(PHP_OS, 'WIN') === 0;
    if (!is_file($backendDir . '/.env')) {
        $canCreateConfig = is_writable($backendDir);
        $checks['create_config'] = [
            'label' => "Create $backendRel/.env",
            'required' => 'Writable during setup',
            'current' => $canCreateConfig ? 'Writable' : 'Not writable',
            'pass' => $canCreateConfig,
            'help' => $canCreateConfig ? '' : "Grant the PHP user temporary write access to $backendDir so the wizard can save the configuration.",
        ];
    }
    foreach (flStorageDirs() as $path) {
        $dir = $backendRel . '/' . $path;
        $fullPath = $backendDir . '/' . $path;
        $fixed = false;
        if (!is_dir($fullPath) && @mkdir($fullPath, 0750, true)) {
            $fixed = true;
        }
        if (is_dir($fullPath) && !is_writable($fullPath)) {
            @chmod($fullPath, 0770);
            $fixed = is_writable($fullPath);
        }
        $exists = is_dir($fullPath);
        $writable = $exists && is_writable($fullPath);
        $help = '';
        if (!$writable) {
            $help = $isWin
                ? 'Grant the web server user Modify rights on this folder (Properties > Security).'
                : 'Run on the server: sudo mkdir -p "' . $fullPath . '" && sudo chown -R www-data:www-data "' . $fullPath . '"'
                    . ' && sudo chmod -R 0750 "' . $fullPath . '" (use your web user/group, e.g. apache on RHEL)';
        }
        $checks['dir_' . str_replace('/', '_', $dir)] = [
            'label' => "Directory: $dir",
            'required' => 'Writable',
            'current' => !$exists ? 'Does not exist' : ($writable ? ($fixed ? 'Writable (fixed by the wizard)' : 'Writable') : 'Not writable'),
            'pass' => $writable,
            'help' => $help,
        ];
    }

    // FormLogic sandbox binary (the server-side ZIPP script runtime launcher). Presence on every
    // platform; on Linux/macOS ALSO the execute bit — zip extraction commonly drops it — with a
    // chmod attempt before asking the operator to do it. The `qjs` names below are historical
    // (the check key is kept as-is); they refer to this launcher.
    $qjsBin = $isWin
        ? flBackendDir() . '/bin/runtime/formlogic-runtime-windows-x86_64.exe'
        : flBackendDir() . '/bin/runtime/formlogic-runtime-linux-x86_64';
    $qjsExists = file_exists($qjsBin);
    $qjsFixed = false;
    if ($qjsExists && !$isWin && !is_executable($qjsBin)) {
        @chmod($qjsBin, 0755);
        $qjsFixed = is_executable($qjsBin);
    }
    $qjsOk = $qjsExists && ($isWin || is_executable($qjsBin));
    $checks['qjs'] = [
        'label' => 'FormLogic Script Runtime',
        'required' => $isWin ? 'Present' : 'Present & executable',
        'current' => !$qjsExists
            ? 'Missing'
            : ($qjsOk ? ($qjsFixed ? 'Executable (execute bit restored by the wizard)' : 'Present') : 'Present but NOT executable'),
        'pass' => $qjsOk,
        'help' => !$qjsExists
            ? 'Not in git: it ships in the FormLogic release zip under api/bin/runtime (re-upload it to '
                . $backendRel . '/bin/runtime); a source checkout builds it with scripts/build-runtime.sh all (needs Rust)'
            : ($qjsOk ? '' : 'Zip extraction drops the execute bit — run on the server: chmod +x "' . $qjsBin . '"'),
    ];

    // Native hosting: softn-runner, where the runtime carries it for this server (Softn v0.0.26
    // on; Linux or Windows, x86-64), which needs no Node, as NativeAppService decides; otherwise
    // Node, even when the frontend is prebuilt, with its minimum from the runtime being installed
    // (not the UI build floor). The runner's execute bit is lost to zip extraction like the
    // sandbox launcher's above, and restored the same way.
    $runnerName = $isWin ? 'softn-runner-windows-x86_64.exe' : (PHP_OS_FAMILY === 'Linux' ? 'softn-runner-linux-x86_64' : null);
    $runnerBin = $runnerName !== null && in_array(strtolower(php_uname('m')), ['x86_64', 'amd64'], true)
        ? flBackendDir() . '/resources/softn-native/bin/' . $runnerName : null;
    $nativeChoice = strtolower(trim((string) ($_ENV['FORMLOGIC_NATIVE_RUNNER'] ?? (getenv('FORMLOGIC_NATIVE_RUNNER') ?: 'auto'))));
    if ($runnerBin !== null && is_file($runnerBin) && $nativeChoice !== 'node') {
        $runnerFixed = false;
        if (!$isWin && !is_executable($runnerBin)) {
            @chmod($runnerBin, 0755);
            $runnerFixed = is_executable($runnerBin);
        }
        $runnerOk = $isWin || is_executable($runnerBin);
        $checks['node_native'] = [
            'label' => 'Native app runtime (softn-runner; optional for forms)',
            'required' => $isWin ? 'Present' : 'Present & executable',
            'current' => $runnerOk ? ($runnerFixed ? 'Executable (execute bit restored by the wizard)' : 'Present') : 'Present but NOT executable',
            'pass' => $runnerOk,
            'help' => $runnerOk
                ? 'Native apps run on the bundled softn-runner: the server needs no Node.js for them. Run the native app panel preflight before publishing.'
                : 'Zip extraction drops the execute bit — run on the server: chmod +x "' . $runnerBin . '"',
        ];
    } else {
        $protocolPath = flBackendDir() . '/resources/softn-native/host-protocol.json';
        $protocol = is_file($protocolPath) ? json_decode((string) file_get_contents($protocolPath), true) : null;
        $nativeNodeVersion = null;
        if (is_array($protocol) && function_exists('proc_open')) {
            $nodeBinary = $_ENV['FORMLOGIC_NODE_BIN'] ?? (getenv('FORMLOGIC_NODE_BIN') ?: 'node');
            $probe = flRunInstallerCommand([$nodeBinary, '--version'], flBackendDir(), 3.0);
            if ($probe['exitCode'] === 0 && preg_match('/^v?(\d+\.\d+\.\d+)$/D', trim($probe['output']), $match)) {
                $nativeNodeVersion = $match[1];
            }
        }
        $checks['node_native'] = flNativeNodeRequirement($nativeNodeVersion, is_array($protocol) ? $protocol : null, function_exists('proc_open'));
    }

    // npm and the source-build Node range apply only to a source checkout, not the prebuilt SPA.
    if (flUiDir() !== null) {
        $nodeVersion = '';
        $npmVersion = '';
        $nodeOk = false;
        // Initialize so the checks below are safe even when exec() is disabled (shared hosting),
        // which would otherwise leave these unset and emit warnings that corrupt the JSON response.
        $nodeOut = $npmOut = [];
        $nodeRc = $npmRc = 1;
        if (function_exists('exec')) {
            if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
                exec('node -v 2>NUL', $nodeOut, $nodeRc);
                exec('npm -v 2>NUL', $npmOut, $npmRc);
            } else {
                exec('node -v 2>/dev/null', $nodeOut, $nodeRc);
                exec('npm -v 2>/dev/null', $npmOut, $npmRc);
            }
        }
        if ($nodeRc === 0 && !empty($nodeOut[0])) {
            $nodeVersion = trim($nodeOut[0]);
            $nodeOk = flSourceNodeVersionSupported($nodeVersion);
        }
        $checks['node'] = [
            'label' => 'Node.js (only to build the frontend)',
            'required' => '22.22.2+ (22.x), 24.15.0+ (24.x), or 26+',
            'current' => $nodeVersion ?: 'Not found in PATH',
            'pass' => $nodeOk,
            'help' => $nodeOk ? '' : 'Use the Node version pinned in .node-version to build the UI from source. A release bundle already includes the UI; native app hosting has its own server Node requirement above.',
        ];
        $checks['npm'] = [
            'label' => 'npm',
            'required' => 'Installed',
            'current' => (!empty($npmOut[0])) ? trim($npmOut[0]) : 'Not found',
            'pass' => !empty($npmOut[0]),
        ];
    }

    $allPass = true;
    // A fresh install must be able to create its private configuration.
    $criticalPass = true;
    foreach ($checks as $key => $check) {
        if (!$check['pass']) {
            $allPass = false;
            if ($key === 'create_config' || str_starts_with($key, 'php_') || str_starts_with($key, 'ext_')) {
                $criticalPass = false;
            }
        }
    }

    return ['checks' => $checks, 'allPass' => $allPass, 'criticalPass' => $criticalPass];
}

// ---------------------------------------------------------------------------
// Database test
// ---------------------------------------------------------------------------
function testDatabase(array $data): array
{
    $parsedHost = flParseDbHost($data['db_host'] ?? 'localhost'); // not text: a TypeError, reported with a reference
    if (is_string($parsedHost)) {
        return ['success' => false, 'message' => $parsedHost];
    }
    $host = $parsedHost['host'];
    $port = $parsedHost['port'] ?? ($data['db_port'] ?? '3306');
    $user = $data['db_user'] ?? 'root';
    $pass = $data['db_pass'] ?? '';
    $name = sanitizeIdentifier($data['db_name'] ?? 'formlogic');

    if (!ctype_digit((string) $port) || (int) $port < 1 || (int) $port > 65535) {
        return ['success' => false, 'message' => 'Port must be a number between 1 and 65535.'];
    }
    if (empty($name)) {
        return ['success' => false, 'message' => 'Database name is required.'];
    }

    try {
        $dsn = "mysql:host=$host;port=$port;charset=utf8mb4";
        $pdoOpts = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5,
        ];
        if (defined('PDO::MYSQL_ATTR_LOCAL_INFILE')) {
            $pdoOpts[PDO::MYSQL_ATTR_LOCAL_INFILE] = false;
        }
        $pdo = new PDO($dsn, $user, $pass, $pdoOpts);

        // Check if database exists
        $stmt = $pdo->query("SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = " . $pdo->quote($name));
        $dbExists = (bool) $stmt->fetch();

        // Check MySQL version
        $versionRow = $pdo->query("SELECT VERSION() AS v")->fetch();
        $mysqlVersion = $versionRow['v'] ?? 'Unknown';

        return [
            'success' => true,
            'message' => 'Connection successful',
            'dbExists' => $dbExists,
            'mysqlVersion' => $mysqlVersion,
        ];
    } catch (\PDOException $e) {
        $msg = $e->getMessage();
        // Return safe error messages, not raw PDO exceptions
        if (str_contains($msg, 'Connection refused')) {
            return ['success' => false, 'message' => "Connection refused. Is MySQL running on $host:$port?"];
        } elseif (str_contains($msg, 'Access denied')) {
            return ['success' => false, 'message' => 'Access denied. Check your username and password.'];
        } elseif (str_contains($msg, 'getaddrinfo')) {
            return ['success' => false, 'message' => "Could not resolve host '$host'."];
        }
        return ['success' => false, 'message' => 'Connection failed. Check your database settings.'];
    }
}

// ---------------------------------------------------------------------------
// Run installation
// ---------------------------------------------------------------------------
function runInstall(array $data): array
{
    $steps = [];
    $backendDir = flBackendDir();
    $uiDir = flUiDir(); // null in the deployed bundle (SPA is already built at the web root)

    // 1. Create storage directories
    foreach (flStorageDirs() as $path) {
        $dir = $backendDir . '/' . $path;
        if (!is_dir($dir)) {
            if (!mkdir($dir, 0750, true)) {
                $steps[] = ['label' => 'Create ' . basename($dir), 'status' => 'error', 'message' => 'Failed to create directory. Check permissions.'];
                return ['success' => false, 'steps' => $steps, 'message' => 'Could not create storage directories. Check permissions.'];
            }
        }
    }
    $steps[] = ['label' => 'Create storage directories', 'status' => 'ok'];

    // 2. Generate secrets
    $jwtSecret = bin2hex(random_bytes(32));
    $auditKey = bin2hex(random_bytes(32));
    $dataKey = bin2hex(random_bytes(32));
    $steps[] = ['label' => 'Generate security keys', 'status' => 'ok'];
    $steps[] = ['label' => 'Data encryption key', 'status' => 'warn',
        'message' => 'Saved in .env as DATA_ENCRYPTION_KEY. Copy it somewhere safe, away from this server, now. Without it, what it encrypted can never be read: no one can reset it.'];

    // 3. Validate and sanitize inputs
    $parsedHost = flParseDbHost($data['db_host'] ?? 'localhost'); // not text: a TypeError, reported with a reference
    if (is_string($parsedHost)) {
        $steps[] = ['label' => 'Validate inputs', 'status' => 'error', 'message' => $parsedHost];
        return ['success' => false, 'steps' => $steps, 'message' => $parsedHost];
    }
    $dbHost = $parsedHost['host'];
    $dbPort = $parsedHost['port'] ?? ($data['db_port'] ?? '3306');
    $dbName = sanitizeIdentifier($data['db_name'] ?? 'formlogic');
    $dbUser = sanitizeEnvValue($data['db_user'] ?? 'root');
    $dbPass = sanitizeEnvValue($data['db_pass'] ?? '');
    $corsOrigin = sanitizeEnvValue($data['cors_origin'] ?? 'http://localhost:5173');
    // Production-safe by default (audit DEPLOY-001): only the explicit, clearly
    // labelled wizard checkbox keeps development mode. Development mode relaxes
    // real security behaviour (non-Secure auth cookies, verbose errors, relaxed
    // destination validation), so a generated deployment must never inherit it
    // from .env.example silently.
    $devMode = !empty($data['dev_mode']);
    // Free public beta: sign-ups open, new accounts get BETA_FREE_DAYS of Cloud, billing stays
    // off. The operator flips BETA_MODE=false in .env when they are ready to charge.
    $betaMode = !empty($data['beta_mode']);

    if (!ctype_digit((string) $dbPort) || (int) $dbPort < 1 || (int) $dbPort > 65535) {
        $dbPort = '3306';
    }
    if (empty($dbName)) {
        $steps[] = ['label' => 'Validate inputs', 'status' => 'error', 'message' => 'Database name is required.'];
        return ['success' => false, 'steps' => $steps, 'message' => 'Invalid database name.'];
    }

    $envTemplate = file_get_contents($backendDir . '/.env.example');
    if ($envTemplate === false) {
        $steps[] = ['label' => 'Read .env.example', 'status' => 'error', 'message' => 'Could not read ' . basename($backendDir) . '/.env.example'];
        return ['success' => false, 'steps' => $steps, 'message' => 'Missing .env.example file'];
    }

    // 4. Create database and import schema. This comes BEFORE the .env is written: a .env with
    //    a JWT secret is what marks the site as installed, and the wizard locks itself once one
    //    exists. Written first, a mistyped password left a locked wizard beside a configuration
    //    that could not reach its database, with no way to run the step again.
    $dbSchemaReady = false; // gate for the optional demo/marketplace seeding below
    if (!empty($dbPass) || $dbUser === 'root') {
        try {
            $dsn = "mysql:host=$dbHost;port=$dbPort;charset=utf8mb4";
            $pdoOpts = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 10, // connect only; an unreachable host must not outlast the request
            ];
            if (defined('PDO::MYSQL_ATTR_LOCAL_INFILE')) {
                $pdoOpts[PDO::MYSQL_ATTR_LOCAL_INFILE] = false;
            }
            $pdo = new PDO($dsn, $dbUser, $dbPass, $pdoOpts);

            // Create database if needed (dbName is already sanitized to alphanumeric/underscore/hyphen)
            $safeName = str_replace('`', '', $dbName);
            $exists = $pdo->prepare('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
            $exists->execute([$safeName]);
            if ($exists->fetchColumn() === false) {
                $pdo->exec("CREATE DATABASE `$safeName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
                $steps[] = ['label' => "Create database '$safeName'", 'status' => 'ok'];
            } else {
                // Shared-hosting accounts often cannot CREATE DATABASE, even when
                // the control panel has already provisioned their database.
                $steps[] = ['label' => "Use existing database '$safeName'", 'status' => 'ok'];
            }

            // Switch to the database
            $pdo->exec("USE `$safeName`");

            // Check if tables exist
            $stmt = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = " . $pdo->quote($dbName));
            $tableCount = (int) $stmt->fetchColumn();

            if ($tableCount === 0) {
                $schemaPath = $backendDir . '/database/schema.sql';
                if (file_exists($schemaPath)) {
                    $sql = file_get_contents($schemaPath);
                    if ($sql !== false && !empty(trim($sql))) {
                        // Execute the full schema file via multi-statement exec
                        // PDO::exec handles multiple statements separated by semicolons
                        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
                        $pdo->exec($sql);
                        $dbSchemaReady = true;
                        $steps[] = ['label' => 'Import database schema', 'status' => 'ok'];
                    } else {
                        $steps[] = ['label' => 'Import schema', 'status' => 'warn', 'message' => 'schema.sql is empty — tables will be auto-created on first request'];
                    }
                } else {
                    $steps[] = ['label' => 'Import schema', 'status' => 'warn', 'message' => 'schema.sql not found — tables will be auto-created on first request'];
                }
            } else {
                $dbSchemaReady = true;
                $steps[] = ['label' => 'Database schema', 'status' => 'skip', 'message' => "Database already has $tableCount tables"];
            }
        } catch (\PDOException $e) {
            $msg = $e->getMessage();
            // Return safe error messages
            if (str_contains($msg, 'Access denied')) {
                $msg = 'Access denied. Check your database credentials.';
            } elseif (str_contains($msg, 'Connection refused')) {
                $msg = 'Connection refused. Is MySQL running?';
            } else {
                // Strip file paths and internal details (both Unix "/path" and Windows "C:\path")
                $msg = preg_replace('#\sin\s+(?:/|[A-Za-z]:\\\\).*$#s', '', $msg);
                $msg = 'Database error: ' . trim(substr($msg, 0, 200));
            }
            $steps[] = ['label' => 'Database setup', 'status' => 'error', 'message' => $msg];
            return ['success' => false, 'steps' => $steps,
                'message' => 'Database setup failed, so ' . basename($backendDir) . '/.env was not written. '
                    . 'Correct the database settings and run the installation again.'];
        }
    } else {
        $steps[] = ['label' => 'Database setup', 'status' => 'skip', 'message' => 'No password provided — set DB_PASSWORD in ' . basename($backendDir) . '/.env and the schema will auto-create on first request'];
    }

    // 5. Create backend .env
    $envContent = flRenderEnvContent($envTemplate, [
        'devMode' => $devMode,
        'betaMode' => $betaMode,
        'dbHost' => $dbHost,
        'dbPort' => $dbPort,
        'dbName' => $dbName,
        'dbUser' => $dbUser,
        'dbPass' => $dbPass,
        'corsOrigin' => $corsOrigin,
        'jwtSecret' => $jwtSecret,
        'auditKey' => $auditKey,
        'dataKey' => $dataKey,
        'webRoot' => flUsesPublicFolder() ? str_replace('\\', '/', __DIR__) : null,
    ]);
    $steps[] = $devMode
        ? ['label' => 'Application mode', 'status' => 'warn',
            'message' => 'DEVELOPMENT mode selected — verbose errors and relaxed security policy. Never use this for a public site; edit APP_ENV=production in ' . basename($backendDir) . '/.env before going live.']
        : ['label' => 'Application mode', 'status' => 'ok', 'message' => 'Production (APP_ENV=production, APP_DEBUG=false)'];
    $steps[] = $betaMode
        ? ['label' => 'Sign-ups', 'status' => 'ok', 'message' => 'Free public beta (BETA_MODE=true): anyone can register, new accounts get BETA_FREE_DAYS of Cloud (default 90), the payment gateway stays off. Set BETA_MODE=false in ' . basename($backendDir) . '/.env when you are ready to charge.']
        : ['label' => 'Sign-ups', 'status' => 'ok', 'message' => 'Standard mode (BETA_MODE=false): sign-ups open, with no plan limits.'];

    // A configured .env is only replaced when the operator asked for that. One that exists but
    // carries no JWT secret (a copy of .env.example nobody filled in) cannot run the site, and
    // leaving it reported "installed" over a configuration that does not boot, so it is replaced
    // too. Either way the file that was there is kept beside the new one.
    $envPath = $backendDir . '/.env';
    if (flEnvIsConfigured($envPath) && empty($data['overwrite_env'])) {
        $steps[] = ['label' => 'Backend .env', 'status' => 'skip', 'message' => 'Already exists (not overwritten)'];
    } else {
        $backupName = null;
        if (file_exists($envPath)) {
            $backupName = flBackupEnvFile($envPath);
            if ($backupName === null) {
                $steps[] = ['label' => 'Keep the existing .env', 'status' => 'error', 'message' => 'Could not copy the existing .env aside, so it was left as it is'];
                return ['success' => false, 'steps' => $steps, 'message' => 'Failed to back up the existing .env file. Check write permissions.'];
            }
        }
        if (!flWriteEnvFile($envPath, $envContent)) {
            $steps[] = ['label' => 'Create backend .env', 'status' => 'error', 'message' => 'Could not write to ' . basename($backendDir) . '/.env'];
            return ['success' => false, 'steps' => $steps, 'message' => 'Failed to create .env file. Check write permissions.'];
        }
        $steps[] = $backupName === null
            ? ['label' => 'Create backend .env', 'status' => 'ok']
            : ['label' => 'Create backend .env', 'status' => 'ok',
                'message' => 'The previous file was kept as ' . basename($backendDir) . '/' . $backupName
                    . ' (its secrets and any settings added by hand are in it; delete it once you no longer need them)'];
    }

    // 6. Create frontend .env (source layout only — the deployed bundle ships a prebuilt SPA that
    //    already calls /api on the same origin, so there's nothing to configure).
    if ($uiDir !== null) {
        $uiEnvPath = $uiDir . '/.env';
        if (!file_exists($uiEnvPath)) {
            $uiEnvExample = $uiDir . '/.env.example';
            if (file_exists($uiEnvExample)) {
                copy($uiEnvExample, $uiEnvPath);
            } else {
                file_put_contents($uiEnvPath, "VITE_API_URL=http://localhost:8080/api\n");
            }
            $steps[] = ['label' => 'Create frontend .env', 'status' => 'ok'];
        } else {
            $steps[] = ['label' => 'Frontend .env', 'status' => 'skip', 'message' => 'Already exists'];
        }
    }

    // 7. Check composer dependencies
    if (!is_dir($backendDir . '/vendor')) {
        $steps[] = ['label' => 'Composer dependencies', 'status' => 'warn', 'message' => 'Not installed. Run: cd ' . basename($backendDir) . ' && composer install'];
    } else {
        $steps[] = ['label' => 'Composer dependencies', 'status' => 'ok'];
    }

    // 8. Check npm dependencies (source layout only — the deployed bundle ships the built SPA).
    if ($uiDir !== null) {
        if (!is_dir($uiDir . '/node_modules')) {
            $steps[] = ['label' => 'npm dependencies', 'status' => 'warn', 'message' => 'Not installed. Run: cd ui && npm install'];
        } else {
            $steps[] = ['label' => 'npm dependencies', 'status' => 'ok'];
        }
    }

    // 9. Check the FormLogic script runtime launcher (on Linux: also fix/report the execute bit)
    $steps[] = flScriptRuntimeStep();

    // Publish the installable catalogue without creating thousands of optional demo
    // records in one HTTP request. Full sample-data setup belongs in the CLI.
    $demoManual = !empty($data['seed_demo']);
    if ($demoManual) {
        $provision = $backendDir . '/bin/provision-demo.php';
        if (!$dbSchemaReady || !is_file($backendDir . '/vendor/autoload.php') || !is_file($provision)) {
            $steps[] = ['label' => 'Marketplace', 'status' => 'warn', 'message' => 'Finish database/dependency setup, then run the marketplace command shown below.'];
        } else {
            $php = PHP_BINDIR . '/php' . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
            if (!is_file($php)) $php = 'php';
            $seed = flRunInstallerCommand([$php, $provision, '--catalog-only'], $backendDir);
            if ($seed['exitCode'] === 0) {
                $steps[] = ['label' => 'Marketplace', 'status' => 'ok', 'message' => 'Published the installable app catalogue. Optional demo accounts and example records can be populated with the command below.'];
            } else {
                $reference = flInstallerFailure(new RuntimeException('Marketplace provisioning: ' . $seed['output']));
                $steps[] = ['label' => 'Marketplace', 'status' => 'warn', 'message' => ($seed['timedOut'] ? 'Reached the web setup time limit.' : 'Automatic catalogue setup could not finish.') . ' Core setup is preserved. Run the command below to complete it. Reference: ' . $reference['errorId']];
            }
        }
    }

    // Confirm that configuration files cannot be downloaded.
    $steps[] = flCheckEnvExposure();

    $hasErrors = false;
    foreach ($steps as $step) {
        if ($step['status'] === 'error') {
            $hasErrors = true;
            break;
        }
    }

    return [
        'success' => !$hasErrors,
        'steps' => $steps,
        'demoManual' => $demoManual,
        'message' => $hasErrors ? 'Installation completed with errors.' : 'Installation completed successfully!',
    ];
}

// ---------------------------------------------------------------------------
// Shared post-install checks
// ---------------------------------------------------------------------------
/**
 * FormLogic script runtime step: presence on every platform, plus the execute bit on Linux/macOS —
 * zip extraction commonly drops it, so try chmod +x first and only then ask the operator to.
 */
function flScriptRuntimeStep(): array
{
    $backendDir = flBackendDir();
    $isWin = stripos(PHP_OS, 'WIN') === 0;
    $qjsBin = $isWin
        ? $backendDir . '/bin/runtime/formlogic-runtime-windows-x86_64.exe'
        : $backendDir . '/bin/runtime/formlogic-runtime-linux-x86_64';
    if (!file_exists($qjsBin)) {
        return ['label' => 'FormLogic script runtime', 'status' => 'warn',
            'message' => 'Binary not present at ' . basename($backendDir) . '/bin/runtime — form logic & scripts will be disabled'
                . ' (it ships in the release zip; a source checkout builds it with scripts/build-runtime.sh all)'];
    }
    if (!$isWin && !is_executable($qjsBin)) {
        @chmod($qjsBin, 0755); // zip extraction drops the exec bit
        if (!is_executable($qjsBin)) {
            return ['label' => 'FormLogic script runtime', 'status' => 'warn',
                'message' => 'Present but not executable (and chmod from PHP failed) — run on the server: chmod +x "' . $qjsBin . '"'];
        }
        return ['label' => 'FormLogic script runtime', 'status' => 'ok', 'message' => 'Execute bit was missing — fixed with chmod +x'];
    }
    return ['label' => 'FormLogic script runtime', 'status' => 'ok'];
}

/**
 * Where the .env self-test sends its request: to this web server's own address and port, never to
 * a host the request names. The request's Host header only says which site on this server is
 * asked for, and goes as a header. Built from the Host header, the URL let anyone who could run
 * install or upgrade (upgrade is open to the network while INSTALL_ENABLE=1) make the server
 * request any address and port and read back whether it answered and with which status.
 *
 * Returns null when the server does not say its own address and port, or when the Host header is
 * not a host name or address with an optional port (anything else would be written into the
 * request as it is, line breaks included).
 *
 * @param array<string,mixed> $server $_SERVER
 * @return array{url:string, host:string, peer:string, shown:string}|null
 */
function flEnvProbeTarget(array $server, string $backendRel): ?array
{
    $addr = is_string($server['SERVER_ADDR'] ?? null) ? $server['SERVER_ADDR'] : '';
    $port = (string) ($server['SERVER_PORT'] ?? '');
    if (filter_var($addr, FILTER_VALIDATE_IP) === false || !ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
        return null;
    }
    // A server listening on every address names the wildcard; it answers on loopback too.
    $addr = ['0.0.0.0' => '127.0.0.1', '::' => '::1'][$addr] ?? $addr;
    $host = is_string($server['HTTP_HOST'] ?? null) ? $server['HTTP_HOST'] : '';
    if (preg_match('/^(\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9_.-]+)(?::\d{1,5})?$/D', $host, $m) !== 1) {
        return null;
    }
    $scheme = (!empty($server['HTTPS']) && $server['HTTPS'] !== 'off') ? 'https' : 'http';
    $dir = str_replace('\\', '/', dirname(is_string($server['SCRIPT_NAME'] ?? null) ? $server['SCRIPT_NAME'] : '/'));
    $segments = array_filter(explode('/', $dir), static fn (string $s): bool => $s !== '' && $s !== '.');
    $path = implode('', array_map(static fn (string $s): string => '/' . rawurlencode($s), $segments));
    $connect = str_contains($addr, ':') ? '[' . $addr . ']' : $addr;
    $file = $path . '/' . rawurlencode($backendRel) . '/.env';
    return [
        'url' => $scheme . '://' . $connect . ':' . $port . $file,
        'host' => $host,
        'peer' => trim($m[1], '[]'), // the name TLS asks for, so the right site's certificate answers
        'shown' => $scheme . '://' . $host . $file, // the address the operator knows the site by
    ];
}

/**
 * Probe the HTTP path even for a private backend, in case a server alias exposes all of api/.
 * The shipped web-root .htaccess can only deny it when overrides are honoured. Non-conclusive
 * results are reported as 'skip' with the manual check to run. The request goes to this server
 * only (flEnvProbeTarget).
 *
 * @param array<string,mixed>|null $server $_SERVER unless given (tests)
 */
function flCheckEnvExposure(?array $server = null): array
{
    $server ??= $_SERVER;
    $backendRel = basename(flBackendDir());
    $label = "Check {$backendRel}/.env is not web-readable";
    if (!file_exists(flBackendDir() . '/.env')) {
        return ['label' => $label, 'status' => 'skip', 'message' => 'No .env exists yet'];
    }
    if (PHP_SAPI === 'cli-server') {
        // php -S is single-threaded — a self-request would deadlock (and it ignores .htaccess anyway).
        return ['label' => $label, 'status' => 'skip',
            'message' => "After deployment, verify that /{$backendRel}/.env returns 403 or 404. The PHP built-in server cannot test itself."];
    }
    $target = flEnvProbeTarget($server, $backendRel);
    if ($target === null || !function_exists('file_get_contents') || ini_get('allow_url_fopen') != '1') {
        return ['label' => $label, 'status' => 'skip',
            'message' => "Could not self-test here. Verify manually that /{$backendRel}/.env returns 403 or 404."];
    }
    $url = $target['url'];
    $ctx = stream_context_create([
        'http' => ['timeout' => 5, 'ignore_errors' => true, 'follow_location' => 0,
            // A Host header given here is the one sent; PHP adds none of its own.
            'header' => 'Host: ' . $target['host'] . "\r\n"],
        // Self-signed certs are common on fresh installs; the probe sends no secrets outbound.
        'ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'peer_name' => $target['peer'], 'SNI_enabled' => true],
    ]);
    $body = @file_get_contents($url, false, $ctx);
    $status = 0;
    if (isset($http_response_header[0]) && preg_match('#^HTTP/\S+\s+(\d{3})#', $http_response_header[0], $m)) {
        $status = (int) $m[1];
    }
    if ($body === false && $status === 0) {
        return ['label' => $label, 'status' => 'skip',
            'message' => "Self-test request failed. Verify manually that {$target['shown']} returns 403 or 404."];
    }
    if (is_string($body) && (str_contains($body, 'JWT_SECRET=') || str_contains($body, 'DB_PASSWORD='))) {
        return ['label' => $label, 'status' => 'warn',
            'message' => "SECURITY: {$target['shown']} is publicly readable! " . (flUsesPublicFolder()
                ? 'Serve only public/ and route API requests to api/public/index.php. Remove any alias exposing the private api/ directory and rotate exposed secrets.'
                : 'Enable the shipped .htaccess deny rules or replicate them on your web server, then rotate exposed secrets.')];
    }
    if (!in_array($status, [403, 404], true)) {
        return ['label' => $label, 'status' => 'skip',
            'message' => "Unexpected HTTP {$status}. Verify manually that {$target['shown']} returns 403 or 404."];
    }
    return ['label' => $label, 'status' => 'ok', 'message' => "HTTP {$status} — not served"];
}

// ---------------------------------------------------------------------------
// Upgrade mode — existing-install detection + the guarded upgrade run
// ---------------------------------------------------------------------------
/** The VERSION file shipped with a release: beside the backend (api/VERSION) or at the zip root. */
function flVersionFile(): ?string
{
    foreach ([flBackendDir() . '/VERSION', __DIR__ . '/VERSION'] as $f) {
        if (is_file($f)) {
            return $f;
        }
    }
    return null;
}

/**
 * Bootstrap the backend the same way public/index.php and bin/upgrade.php do: composer autoloader
 * + .env (phpdotenv) + config/settings.php. Returns ['config' => array] or ['error' => string].
 */
function flBootstrapBackend(): array
{
    $backendDir = flBackendDir();
    $backendRel = basename($backendDir);
    if (!is_file($backendDir . '/vendor/autoload.php')) {
        return ['error' => "Composer dependencies missing ({$backendRel}/vendor). The release zip ships them; "
            . 'in a source checkout run: cd backend && composer install'];
    }
    require_once $backendDir . '/vendor/autoload.php';
    if (class_exists(\Dotenv\Dotenv::class) && is_file($backendDir . '/.env')) {
        \Dotenv\Dotenv::createImmutable($backendDir)->safeLoad();
    }
    try {
        $config = require $backendDir . '/config/settings.php';
    } catch (\Throwable $e) {
        // settings.php fails hard on unsafe production config (placeholder JWT_SECRET / default
        // DB_PASSWORD) — the app itself would refuse to boot too, so surface it.
        return ['error' => 'Configuration error: ' . $e->getMessage() . " — fix {$backendRel}/.env, then retry."];
    }
    return ['config' => $config];
}

/**
 * Load the shared helpers from bin/upgrade.php (formlogicUpgrade*). With FORMLOGIC_UPGRADE_NO_RUN
 * defined, requiring it only defines the functions — the wizard and the CLI literally share one
 * implementation (core-table list, version resolution, table probes).
 */
function flLoadUpgradeHelpers(): bool
{
    $file = flBackendDir() . '/bin/upgrade.php';
    if (!is_file($file) || !is_file(flBackendDir() . '/vendor/autoload.php')) {
        return false;
    }
    // Without the constant bin/upgrade.php answers a web request with a 404 and stops there, and
    // with it the file holds definitions only, in every SAPI (incl. CLI tests).
    if (!defined('FORMLOGIC_UPGRADE_NO_RUN')) {
        define('FORMLOGIC_UPGRADE_NO_RUN', true);
    }
    require_once $file;
    return function_exists('formlogicUpgradeCoreTables')
        && function_exists('formlogicUpgradeTableExists')
        && function_exists('formlogicUpgradeResolveVersion');
}

/**
 * Detect an upgrade candidate: a configured .env AND a reachable database that already has
 * FormLogic's core tables. Feeds the mode chooser in the UI.
 */
function detectExistingInstall(): array
{
    $backendRel = basename(flBackendDir());
    $detect = [
        'configured' => file_exists(flBackendDir() . '/.env'),
        'backendRel' => $backendRel,
        'dbOk' => false,
        'dbName' => '',
        'dbError' => null,
        'coreTablesPresent' => 0,
        'coreTablesTotal' => 0,
        'stampedVersion' => null,
        'shippedVersion' => null,
        'isUpgrade' => false,
    ];
    $versionFile = flVersionFile();
    if ($versionFile !== null) {
        $v = trim((string) @file_get_contents($versionFile));
        $detect['shippedVersion'] = $v !== '' ? $v : null;
    }
    $boot = flBootstrapBackend();
    if (isset($boot['error'])) {
        $detect['dbError'] = $boot['error'];
        return $detect;
    }
    $detect['dbName'] = (string) ($boot['config']['settings']['mysql']['database'] ?? '');
    try {
        $mysql = new \FormLogic\Database\MySQLConnection($boot['config']['settings']['mysql']);
        $pdo = $mysql->getConnection();
        $pdo->query('SELECT 1');
        $detect['dbOk'] = true;
    } catch (\Throwable $e) {
        $detect['dbError'] = "Database unreachable with the credentials in {$backendRel}/.env"
            . ' — check DB_HOST / DB_DATABASE / DB_USERNAME / DB_PASSWORD.';
        return $detect;
    }
    if (flLoadUpgradeHelpers()) {
        $core = formlogicUpgradeCoreTables();
        $detect['coreTablesTotal'] = count($core);
        foreach ($core as $table) {
            if (formlogicUpgradeTableExists($pdo, $table)) {
                $detect['coreTablesPresent']++;
            }
        }
        if (formlogicUpgradeTableExists($pdo, 'schema_meta')) {
            try {
                $stmt = $pdo->query("SELECT meta_value FROM schema_meta WHERE meta_key = 'app_version'");
                $v = $stmt ? $stmt->fetchColumn() : false;
                if (is_string($v) && $v !== '' && $v !== 'unknown') {
                    $detect['stampedVersion'] = $v;
                }
            } catch (\Throwable $e) {
                // informational only
            }
        }
    }
    $detect['isUpgrade'] = $detect['configured'] && $detect['dbOk'] && $detect['coreTablesPresent'] > 0;
    return $detect;
}

/**
 * Upgrade an existing installation: the SAME guarded, idempotent schema path the app runs on boot
 * and bin/upgrade.php runs from a shell (MySQLConnection::initializeSchema + runMigrations),
 * followed by core-table verification and the schema_meta stamp — here with
 * upgrade_source='installer' so the install records HOW it was upgraded. Never touches .env,
 * storage/, or any user data.
 */
function runUpgrade(): array
{
    $steps = [];
    $backendDir = flBackendDir();
    $backendRel = basename($backendDir);

    if (!file_exists($backendDir . '/.env')) {
        $steps[] = ['label' => 'Load configuration', 'status' => 'error',
            'message' => "No {$backendRel}/.env found — nothing to upgrade. Run a fresh install instead."];
        return ['success' => false, 'steps' => $steps, 'message' => 'No existing configuration found.'];
    }

    $boot = flBootstrapBackend();
    if (isset($boot['error'])) {
        $steps[] = ['label' => 'Load configuration', 'status' => 'error', 'message' => $boot['error']];
        return ['success' => false, 'steps' => $steps, 'message' => 'Could not bootstrap the backend.'];
    }
    $steps[] = ['label' => "Load configuration ({$backendRel}/.env + config/settings.php)", 'status' => 'ok'];

    if (!flLoadUpgradeHelpers()) {
        $steps[] = ['label' => 'Load upgrade helpers', 'status' => 'error',
            'message' => "{$backendRel}/bin/upgrade.php is missing or incompatible — re-upload the release files, "
                . "or run from a shell: php {$backendRel}/bin/upgrade.php"];
        return ['success' => false, 'steps' => $steps, 'message' => 'Upgrade helpers unavailable.'];
    }

    $mysqlCfg = $boot['config']['settings']['mysql'];
    $mysql = new \FormLogic\Database\MySQLConnection($mysqlCfg);
    try {
        $pdo = $mysql->getConnection();
        $pdo->query('SELECT 1');
    } catch (\Throwable $e) {
        $steps[] = ['label' => 'Connect to database', 'status' => 'error',
            'message' => sprintf(
                'Database unreachable — check the DB_* values in %s/.env. '
                . 'The upgrade migrates an existing database; it does not create one.',
                $backendRel
            )];
        return ['success' => false, 'steps' => $steps, 'message' => 'Database unreachable.'];
    }
    $steps[] = ['label' => sprintf("Connect to database '%s'", $mysqlCfg['database']), 'status' => 'ok'];

    if (!formlogicUpgradeTableExists($pdo, 'users')) {
        $steps[] = ['label' => 'Existing schema', 'status' => 'warn',
            'message' => 'No core tables found — this will initialize a fresh schema in the configured database'];
    }

    // The migration proper. Big tables can take a while — don't let PHP time out mid-migration.
    if (function_exists('set_time_limit')) @set_time_limit(0);
    try {
        // Under the web app's lock, and leaves schema_stamp, so the first request doesn't
        // run all of this again and bin/upgrade.php --check knows it has run.
        $mysql->ensureSchemaCurrent(true);
        $steps[] = ['label' => 'Ensure base schema', 'status' => 'ok', 'message' => 'MySQLConnection::initializeSchema()'];
        $steps[] = ['label' => 'Run migrations', 'status' => 'ok',
            'message' => 'MySQLConnection::runMigrations() — every step is guarded; already-applied steps are no-ops'];
    } catch (\Throwable $e) {
        // Strip file paths and internal details (both Unix "/path" and Windows "C:\path")
        $msg = preg_replace('#\sin\s+(?:/|[A-Za-z]:\\\\).*$#s', '', $e->getMessage());
        $steps[] = ['label' => 'Schema migration', 'status' => 'error',
            'message' => 'Migration failed: ' . trim(substr((string) $msg, 0, 300))];
        return ['success' => false, 'steps' => $steps,
            'message' => 'Migration failed — check the server logs; restore your backup if needed. Re-running is safe (idempotent).'];
    }

    // Verify the same core-table list the CLI verifies.
    $coreTables = formlogicUpgradeCoreTables();
    $missing = [];
    foreach ($coreTables as $table) {
        if (!formlogicUpgradeTableExists($pdo, $table)) {
            $missing[] = $table;
        }
    }
    $total = count($coreTables);
    if ($missing !== []) {
        $steps[] = ['label' => 'Verify core tables', 'status' => 'error',
            'message' => sprintf('%d/%d present — missing: %s', $total - count($missing), $total, implode(', ', $missing))];
        return ['success' => false, 'steps' => $steps, 'message' => 'Core tables missing after migration.'];
    }
    $steps[] = ['label' => 'Verify core tables', 'status' => 'ok', 'message' => "{$total}/{$total} present"];

    // Stamp schema_meta exactly the way bin/upgrade.php does — but with upgrade_source='installer'.
    try {
        [$version, $versionSource] = formlogicUpgradeResolveVersion([], flVersionFile());
        $previousVersion = null;
        if (formlogicUpgradeTableExists($pdo, 'schema_meta')) {
            try {
                $stmt = $pdo->query("SELECT meta_value FROM schema_meta WHERE meta_key = 'app_version'");
                $v = $stmt ? $stmt->fetchColumn() : false;
                $previousVersion = (is_string($v) && $v !== '') ? $v : null;
            } catch (\Throwable $e) {
                $previousVersion = null;
            }
        }
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS schema_meta (
                meta_key VARCHAR(64) NOT NULL PRIMARY KEY,
                meta_value TEXT NULL,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $stamp = $pdo->prepare(
            'INSERT INTO schema_meta (meta_key, meta_value) VALUES (:k, :v)
             ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)'
        );
        // 'unknown' never overwrites a previously-stamped real version (mirrors the CLI).
        $keptPrevious = ($version === 'unknown' && $previousVersion !== null && $previousVersion !== 'unknown');
        $stampedVersion = $keptPrevious ? $previousVersion : $version;
        $stamp->execute(['k' => 'app_version', 'v' => $stampedVersion]);
        $stamp->execute(['k' => 'last_upgrade_at', 'v' => $now]);
        $stamp->execute(['k' => 'upgrade_source', 'v' => 'installer']);
        $sourceLabel = $keptPrevious
            ? 'kept the existing stamp — no VERSION file shipped'
            : ($versionSource === 'file' ? 'from the VERSION file' : "no VERSION file — stamped 'unknown'");
        $steps[] = ['label' => 'Stamp schema_meta', 'status' => 'ok',
            'message' => sprintf('app_version=%s (%s), upgrade_source=installer', $stampedVersion, $sourceLabel)];
    } catch (\Throwable $e) {
        $steps[] = ['label' => 'Stamp schema_meta', 'status' => 'warn',
            'message' => 'Could not stamp (non-fatal — the schema itself is upgraded)'];
    }

    // Post-upgrade permission/security checks (a new zip's files may have reset them).
    $steps[] = flScriptRuntimeStep();
    $steps[] = flCheckEnvExposure();

    // Refresh already-installed ZIPP Runtime Extensions if the operator previously accepted v1.1.
    if (class_exists(\FormLogic\Services\ZippExtensionInstallerService::class)) {
        try {
            $uiDir = flUiDir();
            $webRoot = $uiDir !== null ? ($uiDir . '/public') : __DIR__;
            $extInstaller = new \FormLogic\Services\ZippExtensionInstallerService($backendDir, $webRoot);
            $extRes = $extInstaller->refreshInstalledIfAccepted('installer-upgrade', false);
            if (($extRes['skipped'] ?? true) === false) {
                $labels = array_map(
                    static fn (array $r): string => "{$r['runtimeId']} {$r['version']}",
                    $extRes['updated'] ?? []
                );
                $steps[] = [
                    'label' => 'Refresh ZIPP Runtime Extensions',
                    'status' => 'ok',
                    'message' => 'Verified and updated from f2i-com/zipp-extensions: ' . implode(', ', $labels),
                ];
            }
        } catch (\Throwable $e) {
            $steps[] = [
                'label' => 'Refresh ZIPP Runtime Extensions',
                'status' => 'warn',
                'message' => 'Could not refresh extensions now (' . trim(substr($e->getMessage(), 0, 220)) . ') — retry in Admin → Platform → Runtime extensions.',
            ];
        }
    }

    $hasErrors = false;
    foreach ($steps as $step) {
        if ($step['status'] === 'error') {
            $hasErrors = true;
            break;
        }
    }

    return [
        'success' => !$hasErrors,
        'steps' => $steps,
        'message' => $hasErrors
            ? 'Upgrade completed with errors.'
            : "Upgrade complete — idempotent, safe to re-run. Verify from a shell with: php {$backendRel}/bin/upgrade.php --check",
    ];
}

// ---------------------------------------------------------------------------
// HTML output
// ---------------------------------------------------------------------------
// Template context.
$backendRelHtml = htmlspecialchars(basename(flBackendDir()), ENT_QUOTES);
$backendAbsHtml = htmlspecialchars(str_replace('\\', '/', flBackendDir()), ENT_QUOTES);
$isBundle = (flUiDir() === null); // deployed release zip (prebuilt SPA at the web root, backend at api/)
// An installed site is only inspected and upgraded, unless the caller is on the server itself and
// has proven the INSTALL_TOKEN (flInstallerActionAllowed).
$canReconfigure = !$alreadyInstalled || ($isLocalRequest && $installToken !== '');
$canSeedDemo = file_exists(flBackendDir() . '/bin/provision-demo.php'); // ships in bin/ (release zip included) since v0.0.1
$defaultCors = 'http://localhost:5173';
if ($isBundle && !empty($_SERVER['HTTP_HOST'])) {
    // Single-domain deploy: the SPA calls /api on the SAME origin — default CORS to this site.
    $defaultCors = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http')
        . '://' . $_SERVER['HTTP_HOST'];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>FormLogic - Installation Wizard</title>
<style>
  *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
  body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background: #f8fafc; color: #1e293b; line-height: 1.6; }
  .container { max-width: 720px; margin: 0 auto; padding: 40px 20px; }
  .logo { text-align: center; margin-bottom: 32px; }
  .logo h1 { font-size: 28px; font-weight: 700; color: #4f46e5; }
  .logo p { color: #64748b; font-size: 14px; margin-top: 4px; }
  .card { background: #fff; border-radius: 12px; box-shadow: 0 1px 3px rgba(0,0,0,0.1); padding: 32px; margin-bottom: 24px; border: 1px solid #e2e8f0; }
  .card h2 { font-size: 18px; font-weight: 600; margin-bottom: 20px; display: flex; align-items: center; gap: 10px; }
  .step-num { display: inline-flex; align-items: center; justify-content: center; width: 28px; height: 28px; border-radius: 50%; background: #4f46e5; color: #fff; font-size: 13px; font-weight: 700; flex-shrink: 0; }
  table.checks { width: 100%; border-collapse: collapse; font-size: 14px; }
  table.checks th { text-align: left; padding: 8px 12px; background: #f8fafc; font-weight: 600; border-bottom: 1px solid #e2e8f0; }
  table.checks td { padding: 8px 12px; border-bottom: 1px solid #f1f5f9; }
  .badge { display: inline-block; padding: 2px 8px; border-radius: 9999px; font-size: 12px; font-weight: 600; }
  .badge-ok { background: #dcfce7; color: #166534; }
  .badge-fail { background: #fee2e2; color: #991b1b; }
  .badge-warn { background: #fef9c3; color: #854d0e; }
  .badge-skip { background: #f1f5f9; color: #475569; }
  .help-text { font-size: 13px; color: #475569; margin-top: 4px; }
  .form-group { margin-bottom: 16px; }
  .form-group label { display: block; font-size: 13px; font-weight: 600; color: #475569; margin-bottom: 4px; }
  .form-group input { width: 100%; padding: 8px 12px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 14px; transition: border-color 0.15s; }
  .form-group input:focus { outline: none; border-color: #4f46e5; box-shadow: 0 0 0 3px rgba(79,70,229,0.1); }
  .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
  .btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; padding: 10px 20px; border-radius: 8px; font-size: 14px; font-weight: 600; cursor: pointer; border: none; transition: all 0.15s; }
  .btn:disabled { opacity: 0.5; cursor: not-allowed; }
  .btn-primary { background: #4f46e5; color: #fff; }
  .btn-primary:hover:not(:disabled) { background: #4338ca; }
  .btn-secondary { background: #f1f5f9; color: #475569; border: 1px solid #d1d5db; }
  .btn-secondary:hover:not(:disabled) { background: #e2e8f0; }
  .btn-group { display: flex; gap: 10px; margin-top: 20px; }
  .alert { padding: 12px 16px; border-radius: 8px; font-size: 14px; margin-bottom: 16px; }
  .alert-warn { background: #fef9c3; color: #854d0e; border: 1px solid #fde68a; }
  .alert-error { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
  .alert-success { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
  .alert-info { background: #eff6ff; color: #1e40af; border: 1px solid #bfdbfe; }
  .connection-status { margin-top: 12px; padding: 10px 14px; border-radius: 8px; font-size: 13px; display: none; }
  .steps-list { list-style: none; }
  .steps-list li { padding: 10px 0; border-bottom: 1px solid #f1f5f9; display: flex; align-items: center; gap: 10px; font-size: 14px; }
  .steps-list li:last-child { border-bottom: none; }
  .step-icon { width: 20px; height: 20px; flex-shrink: 0; }
  .spinner { display: inline-block; width: 20px; height: 20px; border: 2px solid #e2e8f0; border-top-color: #4f46e5; border-radius: 50%; animation: spin 0.6s linear infinite; }
  @keyframes spin { to { transform: rotate(360deg); } }
  .hidden { display: none !important; }
  .next-steps { background: #f8fafc; border-radius: 8px; padding: 16px; margin-top: 16px; }
  .next-steps h3 { font-size: 14px; font-weight: 600; margin-bottom: 8px; }
  .next-steps ol { padding-left: 20px; font-size: 13px; }
  .next-steps li { margin-bottom: 6px; }
  .next-steps code { background: #e2e8f0; padding: 2px 6px; border-radius: 4px; font-size: 12px; font-family: 'SF Mono', Consolas, monospace; }
  .checkbox-group { display: flex; align-items: center; gap: 8px; margin-top: 8px; }
  .checkbox-group input[type="checkbox"] { width: auto; }
  .checkbox-group label { font-weight: normal; margin-bottom: 0; }
  .check-label { display: none; }
  .btn:focus-visible { outline: 2px solid #4f46e5; outline-offset: 3px; }
  .card pre { overflow-x: auto; }
  .card { overflow-wrap: anywhere; }
  .btn-group { flex-wrap: wrap; }
  @media (max-width: 540px) {
    .container { padding: 24px 12px; }
    .logo { margin-bottom: 20px; }
    .card { padding: 16px; margin-bottom: 14px; }
    .form-row { grid-template-columns: minmax(0, 1fr); gap: 0; }
    .form-group input { min-height: 44px; font-size: 16px; }
    .btn { min-height: 44px; }
    .checks thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
    .checks tbody { display: block; }
    .checks tbody tr { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: start; gap: 4px 8px; padding: 10px 0; border-top: 1px solid #e2e8f0; }
    table.checks td { padding: 0; border: 0; }
    .checks td:first-child { grid-column: 1; grid-row: 1; font-weight: 600; }
    .checks td:last-child { grid-column: 2; grid-row: 1; }
    .checks td:nth-child(2), .checks td:nth-child(3) { grid-column: 1 / -1; }
    .check-label { display: inline; font-weight: 500; color: #475569; }
  }
  @media (prefers-reduced-motion: reduce) { .spinner { animation: none; } }
</style>
</head>
<body>
<div class="container">
  <div id="installer-error" class="alert alert-error hidden" role="alert"></div>
  <div class="logo">
    <h1>FormLogic</h1>
    <p>Installation Wizard</p>
  </div>

  <?php if (flUsesPublicFolder()): ?>
  <div class="alert alert-info">
    <strong>Public folder detected.</strong> Serve only <code>public/</code> and route <code>/api</code>
    requests to <code>api/public/index.php</code>. Run the commands below from the site directory
    containing both <code>public/</code> and the private <code>api/</code>.
  </div>
  <?php endif; ?>

  <?php if ($alreadyInstalled): ?>
  <!-- Mode chooser: an existing installation was detected -->
  <div class="card" id="mode-chooser">
    <h2><span class="step-num">!</span> Existing installation detected</h2>
    <p style="font-size:14px;color:#475569;margin-bottom:12px;">
      A configured <code><?= $backendRelHtml ?>/.env</code> was found. Choose what to do:
    </p>
    <div id="detect-summary" class="alert alert-info" style="font-size:13px;">Inspecting the existing installation&hellip;</div>
    <div class="btn-group">
      <button class="btn btn-primary" id="btn-mode-upgrade" onclick="chooseMode('upgrade')">Upgrade existing installation</button>
      <?php if ($canReconfigure): ?>
      <button class="btn btn-secondary" id="btn-mode-fresh" onclick="chooseMode('fresh')">Fresh install / reconfigure</button>
      <?php endif; ?>
    </div>
    <?php if (!$canReconfigure): ?>
    <p class="help-text" style="margin-top:10px;">
      This wizard only inspects and upgrades an installed site. To change its configuration, edit
      <code><?= $backendRelHtml ?>/.env</code> on the server; or set the environment variable
      <code>INSTALL_TOKEN</code> to a secret of your own and open this page on the server itself, as
      <code>http://localhost/&hellip;</code>, with <code>?token=</code> and that secret.
    </p>
    <?php endif; ?>
    <p class="help-text" style="margin-top:10px;">
      <strong>Upgrade</strong> keeps your data and configuration and only applies this release's database
      schema changes — the same guarded, idempotent migrations <code>php <?= $backendRelHtml ?>/bin/upgrade.php</code>
      runs. <strong>Fresh install</strong> walks through the full setup (database, secrets, .env).
    </p>
  </div>

  <!-- Upgrade mode -->
  <div class="card hidden" id="step-upgrade">
    <h2><span class="step-num">&uarr;</span> Upgrade</h2>
    <div class="alert alert-warn" style="font-size:13px;">
      <strong>Back up first.</strong> Dump the database and copy <code><?= $backendRelHtml ?>/.env</code> +
      <code><?= $backendRelHtml ?>/storage/</code> somewhere safe before upgrading (see docs/UPGRADING.md).
    </div>
    <p style="font-size:13px;color:#64748b;margin-bottom:16px;">
      This runs the same schema path the app itself uses on boot (<code>initializeSchema()</code> + guarded
      <code>runMigrations()</code>), verifies the core tables, and stamps <code>schema_meta</code>
      (<code>upgrade_source=installer</code>). Your <code>.env</code>, uploads, and response data are not
      touched. Idempotent — safe to run more than once.
    </p>
    <button class="btn btn-primary" onclick="runUpgrade()" id="btn-upgrade">Run Upgrade</button>
    <div id="upgrade-progress" class="hidden" style="margin-top:20px;">
      <ul class="steps-list" id="upgrade-steps"></ul>
    </div>
    <div id="upgrade-result" class="hidden" style="margin-top:16px;"></div>
  </div>
  <?php endif; ?>

  <!-- Step 1: Requirements (always shown — the permission/script-runtime checks matter for upgrades too) -->
  <div class="card" id="step-requirements">
    <h2><span class="step-num">1</span> System Requirements</h2>
    <div id="req-loading" style="text-align:center;padding:20px;">
      <div class="spinner"></div>
      <p style="margin-top:10px;color:#64748b;font-size:14px;">Checking requirements...</p>
    </div>
    <div id="req-results" class="hidden">
      <table class="checks" role="table" aria-label="System requirement results">
        <thead><tr><th scope="col">Requirement</th><th scope="col">Required</th><th scope="col">Current</th><th scope="col">Status</th></tr></thead>
        <tbody id="req-tbody"></tbody>
      </table>
      <div id="req-message" style="margin-top:16px;"></div>
    </div>
  </div>

  <!-- Fresh-install flow (hidden until chosen when an existing installation was detected) -->
  <?php if ($canReconfigure): ?>
  <div id="fresh-flow" class="<?= $alreadyInstalled ? 'hidden' : '' ?>">

  <!-- Step 2: Database -->
  <div class="card" id="step-database">
    <h2><span class="step-num">2</span> Database Configuration</h2>
    <p style="font-size:13px;color:#64748b;margin-bottom:16px;">
      Enter your MySQL connection details. For WAMP, the default user is usually <code>root</code> with an empty password.
    </p>
    <div class="form-row">
      <div class="form-group">
        <label for="db_host">Host</label>
        <input type="text" id="db_host" value="localhost" />
      </div>
      <div class="form-group">
        <label for="db_port">Port</label>
        <input type="text" id="db_port" value="3306" />
      </div>
    </div>
    <div class="form-group">
      <label for="db_name">Database Name</label>
      <input type="text" id="db_name" value="formlogic" />
    </div>
    <div class="form-row">
      <div class="form-group">
        <label for="db_user">Username</label>
        <input type="text" id="db_user" value="root" />
      </div>
      <div class="form-group">
        <label for="db_pass">Password</label>
        <input type="password" id="db_pass" value="" placeholder="Leave empty if none" />
      </div>
    </div>
    <button class="btn btn-secondary" onclick="testDb()" id="btn-test-db">Test Connection</button>
    <div id="db-status" class="connection-status"></div>
  </div>

  <!-- Step 3: Settings -->
  <div class="card" id="step-settings">
    <h2><span class="step-num">3</span> Application Settings</h2>
    <div class="form-group">
      <label for="cors_origin">Frontend URL (CORS Origin)</label>
      <input type="text" id="cors_origin" value="<?= htmlspecialchars($defaultCors, ENT_QUOTES) ?>" />
      <p class="help-text"><?= $isBundle
          ? 'Single-domain deploy: the app calls /api on the same origin, so this site\'s own URL (pre-filled) is correct.'
          : 'The URL where the frontend dev server runs. Change if using a different port.' ?></p>
    </div>
    <?php if ($canSeedDemo): ?>
    <div class="checkbox-group">
      <input type="checkbox" id="seed_demo" checked />
      <label for="seed_demo" style="font-size:13px;">Populate the marketplace — publish the ready-made apps for installation</label>
    </div>
    <p class="help-text" style="margin-top:6px;">Publishes installable apps during setup. Optional demo accounts and sample records are created separately using the command shown after setup, so hosting timeouts cannot interrupt the installation.</p>
    <?php endif; ?>
    <div class="checkbox-group" style="margin-top:10px;">
      <input type="checkbox" id="beta_mode" checked />
      <label for="beta_mode" style="font-size:13px;">Free public beta — sign-ups are open and free, the payment gateway stays off</label>
    </div>
    <p class="help-text" style="margin-top:6px;">Writes <code>BETA_MODE=true</code>: new accounts get 90 days of Cloud (<code>BETA_FREE_DAYS</code>), plan limits are never enforced, and the sign-up page says "free public beta — no card required". Uncheck for a paid hosted deployment (then configure PayPal in <code>.env</code>). There are no plan limits either way.</p>
    <div class="checkbox-group" style="margin-top:10px;">
      <input type="checkbox" id="dev_mode" />
      <label for="dev_mode" style="font-size:13px;">Local <strong>development</strong> install — enables debug mode and relaxed security policy</label>
    </div>
    <p class="help-text" style="margin-top:6px;">Leave unchecked for any real deployment. The generated configuration defaults to production mode (<code>APP_ENV=production</code>, <code>APP_DEBUG=false</code>): secure cookies, no verbose errors. Check this only for a developer workstation — a public site running development mode fails its health checks.</p>
    <?php if ($alreadyInstalled): ?>
    <div class="checkbox-group">
      <input type="checkbox" id="overwrite_env" />
      <label for="overwrite_env" style="font-size:13px;">Overwrite existing <code><?= $backendRelHtml ?>/.env</code> file</label>
    </div>
    <?php endif; ?>

    <!-- Optional proprietary ZIPP Runtime Extensions (fetched from f2i-com/zipp-extensions after licence acceptance) -->
    <div style="margin-top:20px;padding-top:16px;border-top:1px solid #e2e8f0;">
      <div class="checkbox-group">
        <input type="checkbox" id="install_zipp_extensions" onchange="toggleZippExtensionsBox()" />
        <label for="install_zipp_extensions" style="font-size:13px;font-weight:600;color:#1e293b;">
          Install optional ZIPP Runtime Extensions (Flash, .NET/VB6, Android, Office, BI)
        </label>
      </div>
      <p class="help-text" style="margin-top:6px;">
        Optional. Downloads Ed25519-signed WebAssembly runtime packs from
        <a href="https://github.com/f2i-com/zipp-extensions" target="_blank" rel="noopener noreferrer">f2i-com/zipp-extensions</a>
        into <code>/extensions/</code> so SoftN containers can run Flash (<code>.swf</code>/<code>.zbc</code>), .NET/VB6, Android, Office, and BI apps.
        Leave unchecked for a pure Apache-2.0 core install (you can install them anytime later in Admin &rarr; Platform &rarr; Runtime extensions).
      </p>

      <div id="zipp-ext-panel" class="hidden" style="margin-top:12px;padding:14px;border-radius:10px;border:1px solid #cbd5e1;background:#f8fafc;">
        <div style="font-size:13px;font-weight:600;color:#0f172a;margin-bottom:6px;">
          Proprietary Licence Agreement — <code>LicenseRef-ZIPP-Runtime-Proprietary</code> v1.1
        </div>
        <div style="font-size:12px;color:#334155;line-height:1.5;max-height:140px;overflow-y:auto;padding:10px;border-radius:8px;border:1px solid #e2e8f0;background:#fff;margin-bottom:10px;">
          <p style="margin-bottom:6px;"><strong>Licensor:</strong> Website Live Pty Ltd (ABN 71 656 677 280, ACN 656 677 280) &middot;
            <a href="https://github.com/f2i-com/zipp-extensions/blob/main/LICENSE-RUNTIMES.txt" target="_blank" rel="noopener noreferrer">Read full LICENSE-RUNTIMES.txt</a>
          </p>
          <ul style="padding-left:18px;margin:0;">
            <li><strong>Apache-2.0 core stays free:</strong> ZIPP Core, SoftN Core, and FormLogic remain open source without installing these packs.</li>
            <li><strong>Proprietary binaries:</strong> Compiled runtime packs (ZIPP-.NET/VB6, ZIPP-Flash, ZIPP-Android, ZIPP-Office, ZIPP-BI, ZIPP-iOS) are proprietary to Website Live Pty Ltd.</li>
            <li><strong>Free local non-commercial dev &amp; 30-day evaluation:</strong> Free for personal/educational local development in SoftN &amp; OAIY, plus one 30-day internal non-production commercial evaluation.</li>
            <li><strong>Public / production hosting requires a licence:</strong> Public or production hosting (commercial or non-commercial) requires an appropriate licence and signed entitlement token from <a href="https://formlogic.com" target="_blank" rel="noopener noreferrer">https://formlogic.com</a>.</li>
            <li><strong>You own your apps &amp; data:</strong> Applications, source code, and data remain yours with no royalties.</li>
          </ul>
          <p style="margin-top:6px;font-family:monospace;font-size:11px;color:#64748b;">Licence SHA-256: ea2f3a011efb858b90249ef89ada6b54c50c9ab99549ce786df8b4e9af98beec</p>
        </div>

        <div class="checkbox-group" style="align-items:flex-start;margin-bottom:10px;">
          <input type="checkbox" id="ext_accept_license" style="margin-top:3px;" />
          <label for="ext_accept_license" style="font-size:12px;font-weight:600;color:#0f172a;">
            I have read and accept the ZIPP Runtime Extensions Proprietary Licence (<code>LicenseRef-ZIPP-Runtime-Proprietary</code> v1.1) and confirm I have authority to bind my organisation.
          </label>
        </div>

        <div style="font-size:12px;font-weight:600;color:#475569;margin-bottom:6px;">Select runtime packs to install:</div>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:6px;font-size:12px;margin-bottom:10px;">
          <label style="display:flex;align-items:center;gap:6px;"><input type="checkbox" class="ext-rt" value="zipp-dotnet" checked /> ZIPP-.NET / VB6</label>
          <label style="display:flex;align-items:center;gap:6px;"><input type="checkbox" class="ext-rt" value="zipp-flash" checked /> ZIPP-Flash (.swf/.zbc)</label>
          <label style="display:flex;align-items:center;gap:6px;"><input type="checkbox" class="ext-rt" value="zipp-android" checked /> ZIPP-Android (.apk/.dex)</label>
          <label style="display:flex;align-items:center;gap:6px;"><input type="checkbox" class="ext-rt" value="zipp-office" checked /> ZIPP-Office (VBA/Access/Excel)</label>
          <label style="display:flex;align-items:center;gap:6px;"><input type="checkbox" class="ext-rt" value="zipp-bi" checked /> ZIPP-BI (PBIP/DAX)</label>
          <label style="display:flex;align-items:center;gap:6px;"><input type="checkbox" class="ext-rt" value="zipp-ios" /> ZIPP-iOS (Experimental)</label>
        </div>

        <div class="form-group" style="margin-bottom:0;">
          <label for="ext_entitlement_token" style="font-size:12px;">Commercial Entitlement Token JSON (optional — can also be added later in Admin)</label>
          <textarea id="ext_entitlement_token" rows="2" placeholder='Paste signed Ed25519 entitlement token JSON from formlogic.com (optional)' style="width:100%;padding:8px;border:1px solid #d1d5db;border-radius:8px;font-family:monospace;font-size:11px;"></textarea>
        </div>
      </div>
    </div>
  </div>

  <!-- Step 4: Install -->
  <div class="card" id="step-install">
    <h2><span class="step-num">4</span> Install</h2>
    <p style="font-size:13px;color:#64748b;margin-bottom:16px;">
      Click the button below to create configuration files, set up the database, and generate security keys.
    </p>
    <button class="btn btn-primary" onclick="runInstall()" id="btn-install">
      Run Installation
    </button>
    <div id="install-progress" class="hidden" style="margin-top:20px;">
      <ul class="steps-list" id="install-steps"></ul>
    </div>
    <div id="install-result" class="hidden" style="margin-top:16px;"></div>
  </div>

  </div><!-- /fresh-flow -->
  <?php endif; ?>

  <!-- Final: Next Steps (shown after a successful install OR upgrade) -->
  <div class="card hidden" id="step-next">
    <h2><span class="step-num">&#10003;</span> Next Steps</h2>
    <div class="alert alert-success">
      FormLogic has been configured. Follow the steps below to finish setup.
    </div>
    <div class="next-steps">
      <h3>Complete the setup:</h3>
      <ol>
        <li id="ns-composer" class="hidden">
          Install PHP dependencies:<br>
          <code>cd <?= $backendRelHtml ?> && composer install</code>
        </li>
        <li id="ns-npm" class="hidden">
          Install frontend dependencies:<br>
          <code>cd ui && npm install</code>
        </li>
        <li id="ns-demo" class="hidden">
          Set up the demo &amp; marketplace (installs the sample app packs and seeds example data):<br>
          <code>cd <?= $backendRelHtml ?> && php bin/provision-demo.php</code>
        </li>
        <li id="ns-wasm" class="hidden">
          The FormLogic script runtime binary is missing. It is not in git: it ships
          in the FormLogic release zip, so re-upload the release files to
          <code><?= $backendRelHtml ?>/bin/runtime/</code>. From a source checkout, build it
          for your platform with <code>scripts/build-runtime.sh all</code> (needs Rust; it builds
          from the ZIPP release the installed Softn release names), or copy <code>api/bin/runtime/</code>
          from a release zip built from that same ZIPP release (its <code>engine-identity.json</code>
          names it), or install a Package run's sandbox artifacts (kept 7 days; that run must have
          frozen a Softn release naming the same ZIPP) with <code>gh run download</code>, then
          <code>node scripts/runtime-provenance.mjs provenance</code>, which refuses a sandbox built
          from any other ZIPP release.
        </li>
        <?php if ($isBundle): ?>
        <li>
          Verify the API: open <a href="api/health" target="_blank"><code>/api/health</code></a> on this site —
          it should report <code>"status":"ok"</code> plus storage checks.
        </li>
        <li>
          <a href="./" target="_blank">Open your site</a> and create your account — the sign-up page
          registers the first user. (Auth cookies are Secure-only: login requires HTTPS in production.)
        </li>
        <?php else: ?>
        <li>
          Start the backend API server:<br>
          <code>cd backend && php -S localhost:8080 -t public</code>
        </li>
        <li>
          Start the frontend dev server:<br>
          <code>cd ui && npm run dev</code>
        </li>
        <li>
          Open <a href="http://localhost:5173" target="_blank">http://localhost:5173</a> and create your account.
        </li>
        <?php endif; ?>
      </ol>
    </div>

    <div class="next-steps" style="margin-top:16px;">
      <h3>Scheduled tasks (optional but recommended)</h3>
      <p style="font-size:13px;color:#64748b;margin:0 0 10px;">
        Add these to the crontab of the user the web server runs as, who can write to
        <code><?= $backendRelHtml ?>/logs</code> (<code>crontab -u www-data -e</code> on most Linux servers). If plain
        <code>php</code> isn't on cron's PATH, use the full path to the PHP <em>CLI</em> binary
        (find it with <code>which php</code> — it must be PHP 8.2+ with the same extensions as the
        web PHP). On Windows, use Task Scheduler to run the same commands.
      </p>
      <ol style="padding-left:20px;font-size:13px;">
        <li style="margin-bottom:10px;">
          <strong>Webhook retries</strong> — re-delivers failed webhook events with exponential backoff.
          Safe to run every minute (a lock file prevents overlapping runs):<br>
          <code>* * * * * php <?= $backendAbsHtml ?>/bin/webhook-worker.php &gt;&gt; <?= $backendAbsHtml ?>/logs/formlogic-webhooks.log 2&gt;&amp;1</code><br>
          <span class="help-text">No cron on your host? Run it continuously instead:
          <code>php <?= $backendRelHtml ?>/bin/webhook-worker.php --loop</code> (sleeps 60s between passes).
          It stops if it loses the database or fails three passes in a row, so run it under something
          that starts it again, such as a systemd service with <code>Restart=always</code>, or a shell loop:
          <code>while true; do php <?= $backendRelHtml ?>/bin/webhook-worker.php --loop; sleep 60; done</code></span>
        </li>
        <li style="margin-bottom:10px;">
          <strong>Nightly backup and cleanup</strong> — account and site backups, then the recycle-bin
          purge, upload cleanup, record retention and the webhook log prune, none of which run
          without it:<br>
          <code>15 2 * * * php <?= $backendAbsHtml ?>/bin/backup-accounts.php &gt;&gt; <?= $backendAbsHtml ?>/logs/formlogic-backup.log 2&gt;&amp;1</code>
        </li>
        <li style="margin-bottom:10px;">
          <strong>Native app record events</strong> — retries record events after an interrupted delivery:<br>
          <code>* * * * * php <?= $backendAbsHtml ?>/bin/native-record-dispatch.php &gt;&gt; <?= $backendAbsHtml ?>/logs/formlogic-native-records.log 2&gt;&amp;1</code>
        </li>
        <li style="margin-bottom:10px;">
          <strong>App AI</strong> — sends apps' AI requests (pictures, chat) and delivers the results; each run works for about a minute:<br>
          <code>* * * * * php <?= $backendAbsHtml ?>/bin/app-ai-worker.php &gt;&gt; <?= $backendAbsHtml ?>/logs/formlogic-app-ai.log 2&gt;&amp;1</code>
        </li>
        <li style="margin-bottom:10px;">
          <strong>Offline-sync ledger cleanup</strong> — nightly prune of idempotency rows older than
          30 days (replayed offline submissions no longer need them):<br>
          <code>17 3 * * * php <?= $backendAbsHtml ?>/bin/idempotency-cleanup.php &gt;&gt; <?= $backendAbsHtml ?>/logs/formlogic-idempotency.log 2&gt;&amp;1</code>
        </li>
        <li style="margin-bottom:10px;">
          <strong>Desktop command relay cleanup</strong> — nightly prune of completed/expired
          desktop-command relay rows older than 7 days (also promptly expires any command a desktop
          claimed but crashed/lost connectivity before completing):<br>
          <code>23 3 * * * php <?= $backendAbsHtml ?>/bin/desktop-commands-cleanup.php &gt;&gt; <?= $backendAbsHtml ?>/logs/formlogic-desktop-commands.log 2&gt;&amp;1</code>
        </li>
        <li style="margin-bottom:10px;">
          <strong>Stuck flow-run reclaim</strong> — every 5 minutes, reverts any flow run left at
          'running' for more than 10 minutes (the claiming FormLogic Desktop/browser runtime crashed
          or lost connectivity) to 'error' so anything waiting on it can retry:<br>
          <code>0-59/5 * * * * php <?= $backendAbsHtml ?>/bin/flow-runs-reclaim.php &gt;&gt; <?= $backendAbsHtml ?>/logs/formlogic-flow-runs-reclaim.log 2&gt;&amp;1</code>
        </li>
        <li style="margin-bottom:10px;">
          <strong>Flow outcome recovery</strong> — every 5 minutes, finishes outcome events a crash left pending:<br>
          <code>0-59/5 * * * * php <?= $backendAbsHtml ?>/bin/flow-outcome-dispatch.php &gt;&gt; <?= $backendAbsHtml ?>/logs/formlogic-flow-outcomes.log 2&gt;&amp;1</code>
        </li>
        <li style="margin-bottom:10px;">
          <strong>Flow artifact cleanup</strong> — hourly, removes expired artifacts:<br>
          <code>11 * * * * php <?= $backendAbsHtml ?>/bin/artifact-sweep.php &gt;&gt; <?= $backendAbsHtml ?>/logs/formlogic-artifacts.log 2&gt;&amp;1</code>
        </li>
        <li style="margin-bottom:10px;">
          <strong>Private-form privacy sweep</strong> — nightly null-out of respondent IP addresses
          on end-to-end encrypted (private) forms once they pass the 30-day abuse-forensics window
          (plan §12; skipped entirely when no private forms exist):<br>
          <code>41 3 * * * php <?= $backendAbsHtml ?>/bin/privacy-sweep.php &gt;&gt; <?= $backendAbsHtml ?>/logs/formlogic-privacy-sweep.log 2&gt;&amp;1</code>
        </li>
        <li>
          <strong>Data drift report</strong> — weekly read-only consistency check between MySQL and the
          per-form response databases (exit 1 = drift found; review the log, then run it manually with
          <code>--fix</code> to apply the safe repairs):<br>
          <code>0 4 * * 1 php <?= $backendAbsHtml ?>/bin/reconcile.php &gt;&gt; <?= $backendAbsHtml ?>/logs/formlogic-reconcile.log 2&gt;&amp;1</code>
        </li>
      </ol>
    </div>

    <div class="alert alert-warn" style="margin-top:16px;">
      <strong>Security — delete this file.</strong> Delete <code>install.php</code> from the web root now
      that setup is complete. The wizard also hard-disables itself once a configured
      <code><?= $backendRelHtml ?>/.env</code> exists (re-running it then requires deliberately setting
      <code>INSTALL_ENABLE=1</code>), but deleting the file is the guarantee. If you added a
      <code>SetEnv INSTALL_TOKEN</code> or <code>SetEnv INSTALL_ENABLE</code> line for this session,
      remove it too. On a public folder installation, remove the temporary wizard handler from
      the virtual host configuration, test it and reload Apache.
      <div style="margin-top:12px;">
        <button class="btn btn-secondary" onclick="deleteInstaller()" id="btn-delete-installer">Delete install.php now</button>
        <span id="delete-installer-status" style="margin-left:10px;font-size:13px;"></span>
      </div>
    </div>
  </div>
</div>

<script>
const CSRF_TOKEN = <?= json_encode($csrfToken) ?>;
const ALREADY_INSTALLED = <?= json_encode($alreadyInstalled) ?>;
const CAN_RECONFIGURE = <?= json_encode($canReconfigure) ?>;

// Check requirements on page load; when an existing install was detected, inspect it too.
document.addEventListener('DOMContentLoaded', () => {
  try { const previous = sessionStorage.getItem('formlogic-install-error'); if (previous) { const notice = document.getElementById('installer-error'); notice.textContent = 'Previous attempt: ' + previous; notice.classList.remove('hidden'); } } catch {}
  checkRequirements();
  if (ALREADY_INSTALLED) detectInstall();
});

// ---- Mode chooser (existing installation only) ----------------------------
function chooseMode(mode) {
  const upgradeCard = document.getElementById('step-upgrade');
  const freshFlow = document.getElementById('fresh-flow');
  if (!upgradeCard) return;
  // Over the network an installed site has no fresh-install flow: the page does not carry it
  // and the server refuses its actions, so the upgrade card is the only one to show.
  const upgrade = mode === 'upgrade' || !CAN_RECONFIGURE || !freshFlow;
  upgradeCard.classList.toggle('hidden', !upgrade);
  if (freshFlow) freshFlow.classList.toggle('hidden', upgrade);
  const btnUp = document.getElementById('btn-mode-upgrade');
  const btnFresh = document.getElementById('btn-mode-fresh');
  if (btnUp) btnUp.className = 'btn ' + (upgrade ? 'btn-primary' : 'btn-secondary');
  if (btnFresh) btnFresh.className = 'btn ' + (upgrade ? 'btn-secondary' : 'btn-primary');
}

function detectInstall() {
  const el = document.getElementById('detect-summary');
  if (!el) return;
  post('detect_install').then(d => {
    const parts = [];
    parts.push('Configuration: ' + (d.configured ? esc(d.backendRel) + '/.env found' : 'no ' + esc(d.backendRel) + '/.env'));
    if (d.dbError) {
      parts.push('Database: ' + esc(d.dbError));
    } else if (d.dbOk) {
      parts.push('Database "' + esc(d.dbName) + '": reachable — ' + d.coreTablesPresent + '/' + d.coreTablesTotal + ' core tables present');
      parts.push('Installed version: ' + esc(d.stampedVersion || 'not stamped yet')
        + (d.shippedVersion ? ' &middot; this release: ' + esc(d.shippedVersion) : ''));
    }
    if (d.isUpgrade) {
      el.className = 'alert alert-success';
      parts.push('<strong>Recommended: Upgrade existing installation</strong> — keeps all data, applies only schema changes.');
      chooseMode('upgrade');
    } else {
      el.className = 'alert alert-warn';
      parts.push(CAN_RECONFIGURE
        ? '<strong>No upgradable database found</strong> — a fresh install / reconfigure is probably what you want.'
        : '<strong>No upgradable database found</strong> — check the DB_* values in ' + esc(d.backendRel) + '/.env on the server. Reconfiguring is only offered from the server itself (localhost), with the INSTALL_TOKEN.');
      chooseMode('fresh');
    }
    el.innerHTML = parts.join('<br>');
  }).catch(error => {
    el.className = 'alert alert-warn';
    el.textContent = 'Could not inspect the existing installation — choose a mode below.';
  });
}

// ---- Shared step-list rendering (install + upgrade) ------------------------
function renderStepList(stepsList, steps) {
  stepsList.innerHTML = '';
  const flags = { needComposer: false, needNpm: false, needWasm: false };
  for (const step of steps) {
    const li = document.createElement('li');
    let icon = '';
    if (step.status === 'ok') icon = '<svg class="step-icon" viewBox="0 0 20 20" fill="#16a34a"><path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd"/></svg>';
    else if (step.status === 'error') icon = '<svg class="step-icon" viewBox="0 0 20 20" fill="#dc2626"><path fill-rule="evenodd" d="M4.293 4.293a1 1 0 011.414 0L10 8.586l4.293-4.293a1 1 0 111.414 1.414L11.414 10l4.293 4.293a1 1 0 01-1.414 1.414L10 11.414l-4.293 4.293a1 1 0 01-1.414-1.414L8.586 10 4.293 5.707a1 1 0 010-1.414z" clip-rule="evenodd"/></svg>';
    else if (step.status === 'warn') icon = '<svg class="step-icon" viewBox="0 0 20 20" fill="#d97706"><path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd"/></svg>';
    else icon = '<svg class="step-icon" viewBox="0 0 20 20" fill="#94a3b8"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm1-12a1 1 0 10-2 0v4a1 1 0 00.293.707l2.828 2.829a1 1 0 101.415-1.415L11 9.586V6z" clip-rule="evenodd"/></svg>';

    let text = esc(step.label);
    if (step.message) text += ' <span style="color:#64748b;font-size:12px;">— ' + esc(step.message) + '</span>';
    li.innerHTML = icon + '<span>' + text + '</span>';
    stepsList.appendChild(li);

    if (step.label && step.label.includes('Composer') && step.status === 'warn') flags.needComposer = true;
    if (step.label && step.label.includes('npm') && step.status === 'warn') flags.needNpm = true;
    if (step.label && step.label.includes('script runtime') && step.status === 'warn') flags.needWasm = true;
  }
  return flags;
}

// ---- Upgrade runner ---------------------------------------------------------
function runUpgrade() {
  const btn = document.getElementById('btn-upgrade');
  const progressDiv = document.getElementById('upgrade-progress');
  const stepsList = document.getElementById('upgrade-steps');
  const resultDiv = document.getElementById('upgrade-result');

  btn.disabled = true;
  btn.innerHTML = '<div class="spinner" style="width:16px;height:16px;border-width:2px;"></div> Upgrading...';
  progressDiv.classList.remove('hidden');
  stepsList.innerHTML = '<li><div class="spinner step-icon"></div> Running the upgrade...</li>';
  resultDiv.classList.add('hidden');

  post('run_upgrade').then(result => {
    btn.disabled = false;
    btn.innerHTML = 'Run Upgrade';
    const flags = renderStepList(stepsList, result.steps || []);
    resultDiv.classList.remove('hidden');
    if (result.success) {
      resultDiv.innerHTML = '<div class="alert alert-success">' + esc(result.message) + '</div>';
      const nextCard = document.getElementById('step-next');
      if (flags.needWasm) document.getElementById('ns-wasm').classList.remove('hidden');
      nextCard.classList.remove('hidden');
      nextCard.scrollIntoView({ behavior: 'smooth', block: 'start' });
    } else {
      resultDiv.innerHTML = '<div class="alert alert-error">' + esc(result.message) + '</div>';
    }
  }).catch(error => {
    btn.disabled = false;
    btn.innerHTML = 'Run Upgrade';
    resultDiv.classList.remove('hidden');
    stepsList.innerHTML = '';
    resultDiv.innerHTML = '<div class="alert alert-error">' + esc(error.message) + '</div>';
  });
}

function esc(str) {
  const d = document.createElement('div');
  d.textContent = str;
  return d.innerHTML;
}

async function post(action, data = {}) {
  const form = new URLSearchParams();
  form.append('action', action);
  form.append('csrf', CSRF_TOKEN);
  for (const [k, v] of Object.entries(data)) form.append(k, v);
  try {
    const response = await fetch('install.php', { method: 'POST', body: form, signal: AbortSignal.timeout(90_000) });
    const text = await response.text();
    let result;
    try { result = JSON.parse(text); } catch {
      throw new Error(`Installer returned HTTP ${response.status} without a JSON result. Your host or Cloudflare may have timed out. Check the hosting PHP error log; reload and inspect the existing installation before retrying.`);
    }
    if (!response.ok || !result || typeof result !== 'object' || Array.isArray(result)) {
      throw new Error(result?.message || `Installer request failed (HTTP ${response.status}).`);
    }
    if (result.success === false && !Array.isArray(result.steps)) throw new Error(result.message || 'The installer could not complete this step.');
    return result;
  } catch (error) {
    const message = error.name === 'TimeoutError' || error.name === 'AbortError'
      ? 'The installer request timed out. The server may still be finishing. Reload and inspect the existing installation before retrying; check the hosting PHP error log.'
      : error instanceof TypeError ? 'Could not reach the installer. Check your connection and hosting PHP error log before retrying.' : error.message;
    try { sessionStorage.setItem('formlogic-install-error', message); } catch {}
    const notice = document.getElementById('installer-error');
    if (notice) { notice.textContent = message; notice.classList.remove('hidden'); }
    throw new Error(message);
  }
}

function checkRequirements() {
  post('check_requirements').then(result => {
    const tbody = document.getElementById('req-tbody');
    tbody.innerHTML = '';
    for (const [key, check] of Object.entries(result.checks)) {
      const tr = document.createElement('tr');
      const badgeClass = check.pass ? 'badge-ok' : 'badge-fail';
      const badgeText = check.pass ? 'Pass' : 'Fail';
      tr.innerHTML = `
        <td>${esc(check.label)}</td>
        <td style="color:#64748b"><span class="check-label" aria-hidden="true">Required </span>${esc(check.required)}</td>
        <td><span class="check-label" aria-hidden="true">Current </span>${esc(check.current)}${check.help ? '<div class="help-text">' + esc(check.help) + '</div>' : ''}</td>
        <td><span class="badge ${badgeClass}">${badgeText}</span></td>
      `;
      tbody.appendChild(tr);
    }

    const msgDiv = document.getElementById('req-message');
    if (!result.criticalPass) {
      msgDiv.innerHTML = '<div class="alert alert-error">Resolve the required PHP or configuration access checks above before continuing.</div>';
    } else if (!result.allPass) {
      msgDiv.innerHTML = '<div class="alert alert-info">Some optional requirements are missing. You can continue with the installation and address them later.</div>';
    } else {
      msgDiv.innerHTML = '<div class="alert alert-success">All requirements met!</div>';
    }

    document.getElementById('req-loading').classList.add('hidden');
    document.getElementById('req-results').classList.remove('hidden');
  }).catch(error => {
    document.getElementById('req-loading').classList.add('hidden');
    document.getElementById('req-message').textContent = error.message;
    document.getElementById('req-results').classList.remove('hidden');
  });
}

function testDb() {
  const btn = document.getElementById('btn-test-db');
  const statusDiv = document.getElementById('db-status');
  btn.disabled = true;
  btn.textContent = 'Testing...';
  statusDiv.style.display = 'block';
  statusDiv.className = 'connection-status alert-info';
  statusDiv.textContent = 'Connecting...';

  post('test_database', {
    db_host: document.getElementById('db_host').value,
    db_port: document.getElementById('db_port').value,
    db_name: document.getElementById('db_name').value,
    db_user: document.getElementById('db_user').value,
    db_pass: document.getElementById('db_pass').value,
  }).then(result => {
    btn.disabled = false;
    btn.textContent = 'Test Connection';
    if (result.success) {
      statusDiv.className = 'connection-status alert-success';
      let msg = 'Connected to MySQL ' + result.mysqlVersion + '. ';
      msg += result.dbExists
        ? 'Database "' + document.getElementById('db_name').value + '" exists.'
        : 'Database "' + document.getElementById('db_name').value + '" will be created during installation.';
      statusDiv.textContent = msg;
    } else {
      statusDiv.className = 'connection-status alert-error';
      statusDiv.textContent = result.message;
    }
  }).catch(error => {
    btn.disabled = false;
    btn.textContent = 'Test Connection';
    statusDiv.className = 'connection-status alert-error';
    statusDiv.textContent = error.message;
  });
}

function toggleZippExtensionsBox() {
  const cb = document.getElementById('install_zipp_extensions');
  const panel = document.getElementById('zipp-ext-panel');
  if (cb && panel) panel.classList.toggle('hidden', !cb.checked);
}

function runInstall() {
  const btn = document.getElementById('btn-install');
  const progressDiv = document.getElementById('install-progress');
  const stepsList = document.getElementById('install-steps');
  const resultDiv = document.getElementById('install-result');

  const wantExtensions = !!(document.getElementById('install_zipp_extensions') && document.getElementById('install_zipp_extensions').checked);
  const extAccepted = !!(document.getElementById('ext_accept_license') && document.getElementById('ext_accept_license').checked);
  const selectedExtRuntimes = wantExtensions
    ? [...document.querySelectorAll('.ext-rt:checked')].map(el => el.value)
    : [];
  const extToken = (document.getElementById('ext_entitlement_token')?.value || '').trim();
  if (wantExtensions && !extAccepted) {
    resultDiv.classList.remove('hidden');
    resultDiv.innerHTML = '<div class="alert alert-error">Please read and check the ZIPP Runtime Extensions Licence Agreement (v1.1) box before installing extensions, or uncheck optional extensions to install Apache-2.0 core only.</div>';
    return;
  }
  if (wantExtensions && selectedExtRuntimes.length === 0) {
    resultDiv.classList.remove('hidden');
    resultDiv.innerHTML = '<div class="alert alert-error">Select at least one ZIPP Runtime Extension pack, or uncheck optional extensions.</div>';
    return;
  }

  btn.disabled = true;
  btn.innerHTML = '<div class="spinner" style="width:16px;height:16px;border-width:2px;"></div> Installing...';
  progressDiv.classList.remove('hidden');
  stepsList.innerHTML = '<li><div class="spinner step-icon"></div> Running installation...</li>';
  resultDiv.classList.add('hidden');

  const overwriteEl = document.getElementById('overwrite_env');
  post('run_install', {
    db_host: document.getElementById('db_host').value,
    db_port: document.getElementById('db_port').value,
    db_name: document.getElementById('db_name').value,
    db_user: document.getElementById('db_user').value,
    db_pass: document.getElementById('db_pass').value,
    cors_origin: document.getElementById('cors_origin').value,
    overwrite_env: overwriteEl && overwriteEl.checked ? '1' : '',
    seed_demo: document.getElementById('seed_demo') && document.getElementById('seed_demo').checked ? '1' : '',
    dev_mode: document.getElementById('dev_mode') && document.getElementById('dev_mode').checked ? '1' : '',
    beta_mode: document.getElementById('beta_mode') && document.getElementById('beta_mode').checked ? '1' : '',
  }).then(async result => {
    const steps = [...(result.steps || [])];
    if (result.success && wantExtensions) {
      renderStepList(stepsList, steps);
      const extRow = document.createElement('li');
      extRow.innerHTML = '<div class="spinner step-icon"></div> Downloading &amp; verifying ZIPP Runtime Extensions from GitHub...';
      stepsList.appendChild(extRow);
      try {
        const extRes = await post('install_extensions', {
          ext_accept_license: '1',
          ext_runtimes: selectedExtRuntimes.join(','),
          ext_entitlement_token: extToken,
        });
        steps.push({
          label: 'Install ZIPP Runtime Extensions',
          status: extRes.success ? 'ok' : 'warn',
          message: extRes.message || (extRes.success ? 'Installed' : 'Skipped — retry in Admin → Platform → Runtime extensions'),
        });
      } catch (extErr) {
        steps.push({
          label: 'Install ZIPP Runtime Extensions',
          status: 'warn',
          message: (extErr && extErr.message ? extErr.message : 'Download failed') + ' — retry in Admin → Platform → Runtime extensions.',
        });
      }
    }

    btn.disabled = false;
    btn.innerHTML = 'Run Installation';

    const flags = renderStepList(stepsList, steps);

    // Show result
    resultDiv.classList.remove('hidden');
    if (result.success) {
      resultDiv.innerHTML = '<div class="alert alert-success">' + esc(result.message) + '</div>';
      // Show next steps
      const nextCard = document.getElementById('step-next');
      nextCard.classList.remove('hidden');
      if (flags.needComposer) document.getElementById('ns-composer').classList.remove('hidden');
      if (flags.needNpm) document.getElementById('ns-npm').classList.remove('hidden');
      if (result.demoManual) document.getElementById('ns-demo').classList.remove('hidden');
      if (flags.needWasm) document.getElementById('ns-wasm').classList.remove('hidden');
      nextCard.scrollIntoView({ behavior: 'smooth', block: 'start' });
    } else {
      resultDiv.innerHTML = '<div class="alert alert-error">' + esc(result.message) + '</div>';
    }
  }).catch(error => {
    btn.disabled = false;
    btn.innerHTML = 'Run Installation';
    resultDiv.classList.remove('hidden');
    stepsList.innerHTML = '';
    resultDiv.innerHTML = '<div class="alert alert-error">' + esc(error.message) + '</div>';
  });
}

function deleteInstaller() {
  const btn = document.getElementById('btn-delete-installer');
  const status = document.getElementById('delete-installer-status');
  if (!btn || !status) return;
  btn.disabled = true;
  status.textContent = 'Deleting...';
  post('delete_installer').then(result => {
    if (result.success) {
      status.textContent = result.message;
      btn.textContent = 'Deleted';
    } else {
      btn.disabled = false;
      status.textContent = result.message || 'Could not delete install.php.';
    }
  }).catch(error => {
    btn.disabled = false;
    status.textContent = error.message;
  });
}
</script>
</body>
</html>
