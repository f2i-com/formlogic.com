<?php

declare(strict_types=1);

namespace FormLogic\Services;

use FormLogic\Database\SqliteSnapshot;
use FormLogic\Support\Environment;
use InvalidArgumentException;
use RuntimeException;
use PDO;

/**
 * Owner-managed native SoftN installations. Runtime code is operator supplied; uploads contain data and DSL source only.
 *
 * Three different questions, answered by three different methods (audit FL-03):
 *  - available()  — are the runtime ARTIFACTS prepared on this host? Cheap file/extension checks only.
 *  - preflight()  — can the runtime actually RUN here? Checks the runner (softn-runner, or the
 *                   configured Node binary and its engine), starts a throw-away app in a temporary
 *                   root and proves private storage is writable. Bounded, non-destructive, briefly
 *                   cached.
 *  - install()'s /api/meta health call — is THIS app's source and migration state usable?
 *
 * The runner: a Softn release from v0.0.26 carries softn-runner (native-runtime/bin), which answers
 * the same requests as Softn's runner.mjs without Node, the app's logic in ZIPP under wasmtime. On a
 * server it is built for (Linux or Windows, x86-64) it is the runner; elsewhere, with an older
 * release, or with FORMLOGIC_NATIVE_RUNNER=node, Node runs runner.mjs as before.
 *
 * Storage layout under root(appId) (audit FL-02 inventory):
 *  - app/                          active source (restorable, portable)
 *  - project.json                  source + media + version/home/access (restorable, portable)
 *  - private/data/application.sqlite   records + migration state + record-event queue (restorable, account data)
 *  - private/config.json           host-generated key material + capabilities (restorable ONLY through a
 *                                  privileged recovery backup; otherwise reissued and reported as such)
 *  - history/                      the versions a later one replaced (NativeAppVersions): host-local,
 *                                  in no backup, kept while the folder is and removed with it
 *  - private/manage.lock, events.lock, staging-*, previous-*, pre-install-*.sqlite,
 *    config.previous-*.json, project.previous-*.json, recovery-required
 *                                  host-local; never archived
 *  - private/install.json          the install journal (FL-S03): written before an update changes
 *                                  anything, advanced at every phase, removed when the update is
 *                                  complete. A process that dies mid-update leaves it behind, and
 *                                  the next operation to take the management lock settles it —
 *                                  rolls the old generation back, or the finished one forward —
 *                                  before anything else runs.
 *
 * Every file this service publishes (project.json, config.json, staged source and media, the
 * journal, the recovery marker) is written completely or not at all (FL-S02): a private temporary
 * file beside the destination, the byte count compared with the byte count intended, flushed,
 * then renamed into place. A short write leaves the previous file and fails the operation.
 *
 * Every entry point takes the management lock FIRST and decides only afterwards (FL-S04): whether
 * the installation exists, whether an update was left unfinished, whether operator recovery is
 * required, and whether the generation the caller was looking at is still the one installed.
 */
class NativeAppService
{
    public const STARTER_TEMPLATES = ['javascript', 'react', 'vue', 'classic'];
    public const UNKNOWN_STARTER = 'Choose a Vanilla JS, React, Vue or classic starter.';
    public const CRYPTO_RESTORED = 'restored';
    public const CRYPTO_REISSUED = 'reissued';

    /**
     * The native hosting protocol this service speaks, and the record-event protocol it
     * understands. Softn's runtime declares its own in host-protocol.json; the prepared
     * runtime is refused unless they agree. The UI keeps the same numbers in
     * formlogic/ui/src/lib/softn/protocol.json (NativeAppServiceTest pins the two together).
     */
    public const NATIVE_PROTOCOL = 1;
    public const RECORD_EVENTS_PROTOCOL = 1;

    /**
     * An app's media, by path: the kinds the SoftN frame serves its page (SoftN's
     * apps/formlogic-host/src/media.ts; the UI's HOSTED_MEDIA is the same list). From SoftN
     * v0.0.41 that includes WebAssembly modules, which the page runs in workers of their own.
     * And `.softn` archives: apps a web app's page nests (`<softn-app src>`), which SoftN's web
     * frame puts in the app's archive under their own paths and runs, from the SoftN release after
     * v0.0.52, each in a container of its own. Here one is a media file like any other: bytes kept
     * under assets/, held to MAX_MEDIA_FILE_BYTES and the project's MAX_PROJECT_BYTES, sent to the
     * page in its media pack, never source, never unpacked and never run by this server.
     */
    public const MEDIA_PATH = '~^assets/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_.-]+\.(?:png|jpe?g|gif|webp|avif|ico|bmp|svg|hdr|exr|mp3|wav|ogg|opus|aac|flac|m4a|mp4|webm|woff2?|ttf|otf|glb|gltf|obj|stl|fbx|bin|wgsl|txt|md|wasm|softn|swf|zbc)$~Di';
    /** Allowlisted binary guest extensions per proprietary ZIPP Runtime Extension (only valid when manifest.applicationRuntime declares that runtime). */
    public const EXTENSION_RUNTIME_EXTENSIONS = [
        'zipp-dotnet' => ['exe', 'dll'],
        'zipp-flash' => ['swf', 'zbc'],
        'zipp-android' => ['apk', 'dex', 'jar'],
        'zipp-ios' => ['ipa'],
        'zipp-office' => ['xlsx', 'xlsm', 'xlsb', 'xls', 'mdb', 'accdb', 'bas', 'cls', 'vba'],
        'zipp-bi' => ['pbix', 'pbit', 'zip'],
    ];

    /** Safe non-private media + Flash extensions permitted outside `assets/` in SoftN v2 container apps (`engine: 2` / `container: true`). */
    private const CONTAINER_MEDIA_EXTENSIONS = [
        'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'ico', 'bmp', 'svg', 'hdr', 'exr',
        'mp3', 'wav', 'ogg', 'opus', 'aac', 'flac', 'm4a', 'mp4', 'webm',
        'woff', 'woff2', 'ttf', 'otf', 'glb', 'gltf', 'obj', 'stl', 'fbx', 'wgsl', 'wasm', 'softn',
        'swf', 'zbc',
    ];
    /** Additional payload extensions permitted in SoftN v2 container apps when explicitly listed in `manifest.files.assets`. */
    private const CONTAINER_DECLARED_ASSET_EXTENSIONS = [
        'txt', 'md', 'bin',
        'exe', 'dll', 'swf', 'zbc', 'apk', 'dex', 'jar', 'ipa',
        'xlsx', 'xlsm', 'xlsb', 'xls', 'mdb', 'accdb', 'bas', 'cls', 'vba', 'pbix', 'pbit', 'zip',
    ];

    /**
     * Validated relative entry path for a standalone `manifest.applicationRuntime` bundle
     * (e.g. `app/SoftNBudgetStudio.exe` for `zipp-dotnet`), or null when absent or invalid.
     *
     * @param array<string, mixed>|null $manifest
     */
    public static function applicationRuntimeEntry(?array $manifest): ?string
    {
        if (!is_array($manifest) || !is_array($manifest['applicationRuntime'] ?? null)) return null;
        $ar = $manifest['applicationRuntime'];
        $id = $ar['id'] ?? null;
        $entry = $ar['entry'] ?? null;
        if (
            !is_string($id) || !isset(self::EXTENSION_RUNTIME_EXTENSIONS[$id])
            || ($ar['adapterApiVersion'] ?? null) !== 1
            || !is_string($entry) || $entry === '' || strlen($entry) > 240 || str_contains($entry, '..')
            || preg_match('~^(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_.-]+$~D', $entry) !== 1
            || preg_match('~^(?:private|server|backend|site)/~i', $entry) === 1
        ) {
            return null;
        }
        $ext = strtolower((string) pathinfo($entry, PATHINFO_EXTENSION));
        if ($ext === '' || !in_array($ext, self::EXTENSION_RUNTIME_EXTENSIONS[$id], true)) {
            return null;
        }
        return $entry;
    }

    /**
     * Whether `$path` is an allowed binary/media asset for either:
     *  - a standalone `manifest.applicationRuntime` bundle (matches its declared runtime + entry folder), or
     *  - a SoftN v2 web container bundle (`engine: 2` or `container: true`) carrying non-private media/Flash
     *    assets (e.g. `icon.svg`, `games/*.swf`) or extension guest binaries declared in `manifest.files.assets`.
     *
     * Always returns false for ordinary v1 apps without `applicationRuntime`, `engine: 2`, or `container: true`.
     *
     * @param array<string, mixed>|null $manifest
     */
    public static function isExtensionRuntimeAsset(mixed $path, ?array $manifest): bool
    {
        if (!is_string($path) || $path === '' || strlen($path) > 240 || str_contains($path, '..')) return false;
        if (preg_match('~^(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_.-]+$~D', $path) !== 1) return false;
        if (preg_match('~^(?:private|server|backend|site)/~i', $path) === 1) return false;
        if (!is_array($manifest)) return false;

        $ext = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
        if ($ext === '') return false;

        // 1. Standalone manifest.applicationRuntime bundle
        if (is_array($manifest['applicationRuntime'] ?? null)) {
            $ar = $manifest['applicationRuntime'];
            $id = $ar['id'] ?? null;
            $entry = $ar['entry'] ?? null;
            if (
                is_string($id) && isset(self::EXTENSION_RUNTIME_EXTENSIONS[$id]) &&
                ($ar['adapterApiVersion'] ?? null) === 1 &&
                is_string($entry) && $entry !== '' && strlen($entry) <= 240 && !str_contains($entry, '..') &&
                preg_match('~^(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_.-]+$~D', $entry) === 1 &&
                preg_match('~^(?:private|server|backend|site)/~i', $entry) !== 1 &&
                in_array($ext, self::EXTENSION_RUNTIME_EXTENSIONS[$id], true)
            ) {
                if ($path === $entry) return true;
                $entryDir = dirname($entry);
                if ($entryDir !== '.' && str_starts_with($path, $entryDir . '/')) return true;
            }
        }

        // 2. SoftN v2 web container bundle: allow safe non-private media or extension-runtime payloads
        //    explicitly declared in `manifest.files.assets` (or `manifest.icon`), e.g. FlashArcade.softn.
        $isV2Container = ($manifest['engine'] ?? null) === 2
            || ($manifest['container'] ?? null) === true
            || is_array($manifest['applicationRuntime'] ?? null);
        if (!$isV2Container) return false;

        $icon = is_string($manifest['icon'] ?? null) ? ltrim(str_replace('\\', '/', $manifest['icon']), './') : null;
        if ($icon !== null && $icon === $path && in_array($ext, self::CONTAINER_MEDIA_EXTENSIONS, true)) {
            return true;
        }
        if (
            in_array($ext, self::CONTAINER_MEDIA_EXTENSIONS, true)
            || in_array($ext, self::CONTAINER_DECLARED_ASSET_EXTENSIONS, true)
        ) {
            $declared = $manifest['files']['assets'] ?? null;
            if (is_array($declared)) {
                foreach ($declared as $item) {
                    if (is_string($item) && ltrim(str_replace('\\', '/', $item), './') === $path) {
                        return true;
                    }
                }
            }
        }
        return false;
    }
    /**
     * A JavaScript app's built files, by path: someone's compiled front end (the dist or build
     * folder of their project), kept whole under site/ whatever its layout. Unlike everything
     * else a project holds, these are documents and scripts a browser runs as they are, so they
     * are never handed to the SoftN frame and never served from this site's own origin as a
     * page: SiteAppController sends each one under a sandbox (no origin, no cookies, no network
     * but the app's own files). The UI's SITE_PATH (lib/siteApps.ts) is the same rule.
     *
     * The kinds are what a build is made of: pages, scripts, styles, data, pictures, fonts,
     * sound, video, 3D models and what a game's build carries (.data, .pck, .unityweb). A file
     * packed for the browser (.br, .gz) is kept as it is and sent as what it holds. The rule reads
     * a name's endings in lower case (isSitePath), so IMG_0001.JPG is a .jpg. Nothing a server
     * runs is among them, and no name holds such an ending in its middle either (SITE_RUNS):
     * a web server that reads every ending of a name would run shell.php.js as PHP, were this
     * folder ever served by one.
     */
    public const SITE_PATH = '~^site/(?:[a-zA-Z0-9_.@+\~-]+/)*[a-zA-Z0-9_.@+\~-]+\.(?:html?|js|mjs|cjs|css|json|map|svg|png|jpe?g|gif|webp|avif|ico|cur|bmp|tiff?|jxl|woff2?|ttf|ttc|otf|eot|mp3|wav|ogg|opus|aac|flac|m4a|midi?|mp4|m4v|mov|webm|ogv|vtt|srt|wasm|txt|xml|webmanifest|md|csv|tsv|ya?ml|toml|geojson|ndjson|rss|atom|ics|pdf|zip|glb|gltf|bin|data|dat|mem|pck|pak|unityweb|atlas|fnt|ktx2?|basis|hdr|obj|mtl|dds|tga|ply|stl|usdz|riv|lottie|glsl|vert|frag|wgsl)(?:\.(?:br|gz))?$~D';
    /** Endings a web server may run, wherever in a name they stand: no site file has one. The UI's SITE_RUNS is the same list. */
    public const SITE_RUNS = '~\.(?:php\d?|phtml|phar|phps|cgi|pl|asp|aspx|ashx|jsp|jspx|shtml)(?:\.|$)~Di';
    /** A site file's name is at most this long, folders included. */
    public const MAX_SITE_PATH_LENGTH = 240;

    /** Whether a path is one a built site may keep: the rule, no `..`, and no folder or file that starts with a dot. */
    public static function isSitePath(mixed $path): bool
    {
        if (!is_string($path) || strlen($path) > self::MAX_SITE_PATH_LENGTH || str_contains($path, '..') || preg_match('~(?:^|/)\.~', $path) === 1) return false;
        if (preg_match(self::SITE_RUNS, $path) === 1) return false;
        // The name's endings are read in lower case: what a camera or an old tool wrote in capitals
        // (.JPG, .PNG) is the same kind of file.
        $name = strrpos($path, '/');
        $dot = strpos($path, '.', $name === false ? 0 : $name + 1);
        return preg_match(self::SITE_PATH, $dot === false ? $path : substr($path, 0, $dot) . strtolower(substr($path, $dot))) === 1;
    }

    /**
     * The first page of a project's built site (`site/…`), or null for a project that has none:
     * a SoftN app. Read from the manifest's `site` block, which an install has already checked.
     *
     * @param array<string, mixed> $project
     */
    public static function siteEntry(array $project): ?string
    {
        $manifest = is_string($project['files']['manifest.json'] ?? null) ? json_decode($project['files']['manifest.json'], true) : null;
        $entry = is_array($manifest) && is_array($manifest['site'] ?? null) ? ($manifest['site']['entry'] ?? null) : null;
        return is_string($entry) && self::isSitePath('site/' . $entry) && isset($project['assets']['site/' . $entry]) ? $entry : null;
    }
    /**
     * What a project may hold, which the app page's import (nativeHosting.ts) reads first and a
     * test holds equal: a game's art and sound run to hundreds of files and tens of megabytes.
     * A source file may be 1,500,000 bytes: an app's server logic is one file (the runner reads
     * `server.entry` and nothing else), and a studio's whole library lives in it. The runner
     * compiles that file for every request, about 160 ms for each 1,000,000 bytes of code.
     * A migration stays at 1,000,000: the runner reads no more of one (its "Migration size").
     */
    public const MAX_SOURCE_FILES = 200;
    /**
     * A source file's name: a SoftN app's pages (`.html`; `.ui` in an app made before SoftN's HTML
     * pages), page logic (`.js`; `.logic` before; `.py`), stylesheets (`.css`), its manifest and
     * other JSON, seed data (`.xdb`), and a backend's `.logic` and `.sql`. All are text the app's
     * frame or its runner is handed; none is ever served as a file of this site. The app page's
     * import reads the same list first (ui/src/lib/nativeHosting.ts).
     */
    public const SOURCE_PATH = '~^(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_.-]+\.(?:html|ui|js|jsx|vue|mjs|cjs|ts|tsx|logic|py|php|phtml|rs|toml|css|json|sql|xdb)$~D';
    /**
     * An `.htaccess` an app with a container backend keeps, in any folder of the project: the
     * rules its author wrote for who may ask for its files. Kept with the source, handed to the
     * runner with it (which refuses a PHP script its `<Files>` rules deny) and never sent to a
     * page; what it denies is not sent to a page either (clientFiles, htaccessRules). The app
     * page's import reads the same name first (ui/src/lib/nativeHosting.ts).
     */
    public const HTACCESS_PATH = '~^(?:[a-zA-Z0-9_-]+/)*\.htaccess$~D';
    /** The most of one `.htaccess` SoftN's runner reads; it skips a longer one whole, rules and all, so one is refused. */
    public const MAX_HTACCESS_BYTES = 64 * 1024;
    /** Sandboxed v2 container backend runtimes executed strictly inside ZIPP WASM safe-sandbox. */
    public const CONTAINER_BACKEND_RUNTIMES = ['php', 'javascript', 'typescript', 'rust', 'python'];
    /**
     * Folders named for what a page loads. A container backend whose entry is kept in one, with
     * no `backend.root` declared, keeps only that entry private and not the folder around it
     * (manifestPrivatePaths). The list is SoftN's (softn-host-rust's container_backend.rs).
     */
    private const ENTRY_FOLDERS_OF_THE_PAGE = ['public', 'assets', 'static', 'js', 'css'];
    /**
     * The longest id a manifest may declare. It is kept in the project and the host configuration,
     * both JSON files, and never in a column or a file's name. An editable copy FormLogic exports
     * of its own app is named `formlogic_` and the hex of where it came from, well past 120
     * characters (ui/src/lib/softn/project.ts); the app page's import holds an id to the same length.
     */
    public const MAX_MANIFEST_ID = 256;
    /**
     * The longest identity an app with a `server` block runs under. Its keys are named after it
     * (the identity and ":hmac:v1"), and the runner refuses such a name over 128 characters.
     */
    public const MAX_BACKEND_IDENTITY = 120;
    /** Said where a file of another kind is refused. */
    public const SOURCE_KINDS = 'An app\'s source files are .html or .ui pages, .js, .jsx, .vue, .mjs, .cjs, .ts, .tsx or .logic source (.py for Python), .css, .json, .xdb seed data, and backend files (server/….logic, server/migrations/….sql, or sandboxed backend/ .php, .js, .ts, .rs, .py, .sql); pictures, sound and other media go under assets/.';
    public const MAX_SOURCE_FILE_BYTES = 1500000;
    public const MAX_MIGRATION_BYTES = 1000000;
    public const MAX_MEDIA_FILES = 1000;
    /**
     * One media file, or one file of a built site. A scene made in Blender is one `.glb` of tens
     * of megabytes (SoftN v0.0.40 plays one directly), so a file may be half of what an app holds.
     * Little goes by the file: an install's memory is asked for by the whole upload
     * (raiseMemoryFor), the page fetches the media as one pack, and a site's file asked for
     * whole is sent as a stream. What is held in memory by the file keeps to
     * MAX_MEDIA_READ_BYTES.
     */
    public const MAX_MEDIA_FILE_BYTES = 32 * 1024 * 1024;
    /**
     * The most of one file this server holds in memory at once: the picture an icon is drawn
     * from (mediaFile), a built site's stylesheet whose addresses are rewritten, and one ranged
     * answer (SiteAppController). A larger picture is no icon, a larger stylesheet is sent as it
     * is, and a longer part is answered a stretch at a time.
     */
    public const MAX_MEDIA_READ_BYTES = 8 * 1024 * 1024;
    public const MAX_PROJECT_BYTES = 64 * 1024 * 1024;
    /**
     * An app's media as one file its page fetches whole (runtimeProject, NativeAppController's
     * media route): these eight bytes, the header's length in four bytes big-endian, the header
     * as JSON ({"files":[{"path","offset","size"}]}, offsets from the end of the header), then
     * each file's bytes in that order. One request and one cached download for the lot, where the
     * page was sent every picture and sound in base64 inside the project's JSON on each opening.
     */
    public const MEDIA_PACK_MAGIC = 'FLMEDIA1';
    private const RUNTIME_CACHE = '/runtime-cache';

    private const PREFLIGHT_TTL = 60;

    /**
     * Waiting out another connection's lock while a rollback restores the database: SQLite's busy
     * timeout in one attempt, the time all attempts may take together, how many attempts there are
     * and the pause between them. The total stays small because the exclusive management lock is
     * held throughout.
     */
    private const RESTORE_BUSY_MS = 1500;
    private const RESTORE_BUDGET_MS = 2500;
    private const RESTORE_ATTEMPTS = 3;
    private const RESTORE_PAUSE_MS = 150;

    /** The install journal, relative to the installation root. */
    private const JOURNAL = '/private/install.json';
    /** The runner's queue of committed record events (SoftN's record_events.rs), delivered by dispatchRecordEvents(). */
    private const RECORD_OUTBOX = '_formlogic_record_events';
    /** A photo waiting to be redrawn once the request holds its worker slots (visitorRequest, invoke); never sent on. */
    private const PHOTO_PENDING = "\0photo";
    /** The tables SQLite keeps for itself that an app's database may have; any other `sqlite_` name is not one. */
    private const SQLITE_OWN = ['sqlite_sequence', 'sqlite_stat1', 'sqlite_stat2', 'sqlite_stat3', 'sqlite_stat4'];


    /** Records browsing: rows per page unless another size is asked for, and the furthest offset a page may start at (NativeRecordStore::browse). */
    public const RECORD_PAGE = NativeRecordStore::PAGE;
    public const RECORD_OFFSET_LIMIT = NativeRecordStore::OFFSET_LIMIT;

    /** The longest a request runs, and so how long an update waits for those already running. */
    private const UPDATE_WAIT_SECONDS = 30;

    /**
     * Environment variables the Node runtime is allowed to inherit from PHP. Everything else
     * (database credentials, API keys, whatever the operator's .env put in the process
     * environment) stays with PHP: the guest cannot read process.env, but the runtime should
     * not hold secrets it has no use for. Compared case-insensitively (Windows).
     */
    private const NODE_ENV_ALLOWLIST = ['PATH', 'SYSTEMROOT', 'WINDIR', 'TEMP', 'TMP', 'TMPDIR', 'HOME', 'USERPROFILE', 'LANG', 'LC_ALL', 'NODE_EXTRA_CA_CERTS', 'SSL_CERT_FILE'];

    /**
     * Workers across every app here, and how many of them any one app may hold. A worker is held
     * for a whole request, and a query can run for about twenty seconds, so without the second
     * number one app's visitors could turn every other app away. A site with one busy app can
     * raise it with NATIVE_WORKERS_PER_APP. That share is each app's, so two apps of one account
     * held all four between them and every other account's apps were answered busy: an account
     * has a share of its own (NATIVE_WORKERS_PER_OWNER, ownerShare()), every worker but one unless
     * the site says otherwise. A site that hosts apps for many accounts sets NATIVE_WORKERS to
     * what its server can run at once (at most MAX_WORKERS).
     */
    private const WORKERS = 4;
    private const WORKERS_PER_APP = 2;
    private const MAX_WORKERS = 64;

    /** softn-runner as a Softn release carries it in native-runtime/bin, by the server it runs on (x86-64). */
    private const RUNNER_BINARIES = ['Linux' => 'softn-runner-linux-x86_64', 'Windows' => 'softn-runner-windows-x86_64.exe'];

    /**
     * $runner: 'auto' starts softn-runner where the runtime carries it for this server, and Node
     * otherwise; 'node' runs runner.mjs under Node whatever the runtime carries; null reads
     * FORMLOGIC_NATIVE_RUNNER (`auto`, the default, or `node`).
     */
    public function __construct(private ?string $storagePath = null, private ?string $runtimePath = null, private ?string $nodeBinary = null, private ?string $runner = null) {}

    /** Private metadata file storing an app's shared-database target app id (JSON: {"appId":"..."}). */
    private const SHARED_DATABASE_FILE = 'shared-database.json';
    /** Private metadata file marking a Form App's managed unified SQLite database. */
    private const FORM_DB_MARKER = 'form-database.json';

    private function root(string $appId): string
    {
        if (!preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $appId)) throw new InvalidArgumentException('Invalid app identity');
        return ($this->storagePath ?? dirname(__DIR__, 2) . '/storage/native-apps') . '/' . hash('sha256', $appId);
    }

    /**
     * Another app whose SQLite database this app is linked to share, or null when this app uses
     * its own private database. Single-hop only (a shared target cannot itself be linked).
     */
    public function sharedDatabaseAppId(string $appId): ?string
    {
        $path = $this->root($appId) . '/private/' . self::SHARED_DATABASE_FILE;
        if (!is_file($path) || is_link($path)) return null;
        $decoded = json_decode((string) @file_get_contents($path), true);
        $target = is_array($decoded) && is_string($decoded['appId'] ?? null) ? $decoded['appId'] : '';
        if ($target === '' || $target === $appId || !preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $target)) return null;
        return $target;
    }

    /** The canonical app id whose `private/data/application.sqlite` stores records for `$appId`. */
    public function databaseAppId(string $appId): string
    {
        return $this->sharedDatabaseAppId($appId) ?? $appId;
    }

    /**
     * Link or unlink `$appId` to share `$targetAppId`'s SQLite database. Caller must already have
     * verified same-account ownership and that `$targetAppId` is not itself linked to another DB.
     */
    public function setSharedDatabaseLink(string $appId, ?string $targetAppId): void
    {
        $root = $this->root($appId);
        $file = $root . '/private/' . self::SHARED_DATABASE_FILE;
        if ($targetAppId === null || $targetAppId === '') {
            if (!is_file($file) || is_link($file)) return;
            $lock = $this->exclusiveLock($root, 'The app is busy. Try again shortly.');
            try {
                if (!unlink($file)) throw new RuntimeException('Could not unlink the database.');
            } finally {
                flock($lock, LOCK_UN); fclose($lock);
            }
            return;
        }
        if ($targetAppId === $appId || !preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $targetAppId)) {
            throw new InvalidArgumentException('Choose another app to share a database with.');
        }
        if ($this->sharedDatabaseAppId($targetAppId) !== null) {
            throw new InvalidArgumentException('That app already shares another app\'s database. Link directly to the primary database app instead.');
        }
        $this->directory($root);
        $lock = $this->exclusiveLock($root, 'The app is busy. Try again shortly.');
        try {
            $this->writeExact($file, json_encode(['appId' => $targetAppId, 'linkedAt' => gmdate('c')], JSON_THROW_ON_ERROR), 0600);
        } finally {
            flock($lock, LOCK_UN); fclose($lock);
        }
    }

    /**
     * Acquire shared management locks for `$appId` and (when linked) its shared database app in
     * deterministic sorted order to prevent deadlocks across concurrent requests.
     *
     * @return array{0:string, 1:string, 2:string, 3:list<resource>, 4:array|null}
     *         [appRoot, dbAppId, dbRoot, locks, appProject]
     */
    private function openWithDatabase(string $appId, ?int $generation = null, bool $requireProject = false): array
    {
        $dbAppId = $this->databaseAppId($appId);
        if ($dbAppId === $appId) {
            [$root, $lock, $project] = $this->openShared($appId, $generation, $requireProject);
            if ($lock === null) throw new RuntimeException('Native app not found', 404);
            return [$root, $appId, $root, [$lock], $project];
        }
        $first = strcmp($appId, $dbAppId) <= 0 ? $appId : $dbAppId;
        $second = $first === $appId ? $dbAppId : $appId;
        $locks = [];
        try {
            [$r1, $l1, $p1] = $this->openShared($first, $first === $appId ? $generation : null, $first === $appId ? $requireProject : false);
            if ($l1 === null) throw new RuntimeException($first === $dbAppId ? 'Shared database app not found' : 'Native app not found', 404);
            $locks[] = $l1;
            [$r2, $l2, $p2] = $this->openShared($second, $second === $appId ? $generation : null, $second === $appId ? $requireProject : false);
            if ($l2 === null) throw new RuntimeException($second === $dbAppId ? 'Shared database app not found' : 'Native app not found', 404);
            $locks[] = $l2;
            $appRoot = $first === $appId ? $r1 : $r2;
            $dbRoot = $first === $dbAppId ? $r1 : $r2;
            $project = $first === $appId ? $p1 : $p2;
            return [$appRoot, $dbAppId, $dbRoot, $locks, $project];
        } catch (\Throwable $e) {
            foreach ($locks as $l) { flock($l, LOCK_UN); fclose($l); }
            throw $e;
        }
    }

    /** @param list<resource> $locks */
    private static function releaseLocks(array $locks): void
    {
        foreach ($locks as $lock) {
            if (is_resource($lock)) { flock($lock, LOCK_UN); fclose($lock); }
        }
    }

    /** Node command for FormLogic's shared-DB / container-event supervisor in `bin/shared-native-runner.mjs`. */
    public static function sharedRunnerCommand(string $node): array
    {
        return [$node, '--max-old-space-size=128', '--disable-proto=throw', '--no-wasm-tier-up', '--no-wasm-dynamic-tiering', dirname(__DIR__, 2) . '/bin/shared-native-runner.mjs'];
    }

    public function available(): bool
    {
        return function_exists('proc_open') && extension_loaded('pdo_sqlite') && is_file($this->runtime() . '/host-protocol.json') && is_file($this->runtime() . '/runner.mjs') && is_file($this->runtime() . '/wasm/zipp_wasm_bg.wasm');
    }

    private function runtime(): string { return $this->runtimePath ?? dirname(__DIR__, 2) . '/resources/softn-native'; }

    private function storageRoot(): string { return $this->storagePath ?? dirname(__DIR__, 2) . '/storage/native-apps'; }

    // ── Backup / restore surface (audit FL-02) ────────────────────────────────

    /**
     * What a backup can carry for this app, or null when no native installation exists.
     * Never returns key material; hostConfig() is the separate, privileged read.
     *
     * @return array{manifestId:string, version:int, home:bool, access:string, capabilities:list<string>, hasDatabase:bool, recoveryRequired:bool, updateUnfinished:bool}|null
     */
    public function describe(string $appId): ?array
    {
        $project = $this->get($appId);
        if (!$project) return null;
        $root = $this->root($appId);
        $sharedDbAppId = $this->sharedDatabaseAppId($appId);
        $dbRoot = $sharedDbAppId !== null ? $this->root($sharedDbAppId) : $root;
        $manifest = json_decode((string) ($project['files']['manifest.json'] ?? ''), true);
        $capabilities = is_array($manifest['server']['requires']['capabilities'] ?? null) ? array_values(array_map('strval', $manifest['server']['requires']['capabilities'])) : [];
        $described = [
            'manifestId' => (string) ($manifest['id'] ?? ''),
            'version' => (int) ($project['version'] ?? 0),
            'home' => (bool) ($project['home'] ?? false),
            'access' => (string) ($project['access'] ?? 'application'),
            'capabilities' => $capabilities,
            'hasDatabase' => is_file($dbRoot . '/private/data/application.sqlite'),
            'recoveryRequired' => is_file($root . '/private/recovery-required') || ($this->readJournal($root)['phase'] ?? null) === 'recovery',
            'updateUnfinished' => is_file($root . self::JOURNAL),
        ];
        if ($sharedDbAppId !== null) {
            $described['sharedDatabaseAppId'] = $sharedDbAppId;
        }
        return $described;
    }

    /**
     * The private host configuration (key material + capabilities) for a PRIVILEGED recovery backup.
     * Callers must never place this in a user-downloadable export.
     */
    public function hostConfig(string $appId): ?array
    {
        $path = $this->root($appId) . '/private/config.json';
        if (!is_file($path)) return null;
        $config = json_decode((string) file_get_contents($path), true);
        return is_array($config) ? $config : null;
    }

    /**
     * Consistent snapshot of the app's private database into $destination (audit FL-01 helper),
     * taken under the shared management lock so an in-progress install cannot interleave.
     *
     * @return array|null SqliteSnapshot metadata, or null when the app has no database yet
     */
    public function snapshotDatabase(string $appId, string $destination, ?SqliteSnapshot $snapshotter = null): ?array
    {
        [$root, $lock] = $this->openShared($appId, null, false);
        if ($lock === null) return null;
        try { return $this->snapshotDatabaseLocked($root, $destination, $snapshotter); }
        finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    /** Shared management lock, or a 409 while an install/removal holds it exclusively. */
    private function sharedLock(string $root)
    {
        $this->directory($root . '/private');
        $pending = $root . '/private/update.pending';
        clearstatcache(true, $pending);
        if (is_file($pending) && (int) filemtime($pending) > time() - self::UPDATE_WAIT_SECONDS) {
            throw new RuntimeException('The app is being updated. Try again shortly.', 409);
        }
        $lock = fopen($root . '/private/manage.lock', 'c');
        if (!$lock || !flock($lock, LOCK_SH | LOCK_NB)) { if ($lock) fclose($lock); throw new RuntimeException('The app is being updated. Try again shortly.', 409); }
        return $lock;
    }

    /** Exclusive management lock for an install, restore or removal; a 409 when anyone else holds it. */
    private function exclusiveLock(string $root, string $busy, bool $wait = false)
    {
        $this->directory($root . '/private');
        $lock = fopen($root . '/private/manage.lock', 'c');
        $held = $lock && flock($lock, LOCK_EX | LOCK_NB);
        if ($lock && !$held && $wait) {
            // Requests overlap on a busy app, so a holder could always be found: new ones are
            // turned away (see sharedLock) while the ones running finish. A crash leaves the
            // marker behind, and it stops counting after the same time.
            $pending = $root . '/private/update.pending';
            touch($pending);
            for ($until = microtime(true) + self::UPDATE_WAIT_SECONDS; !$held && microtime(true) < $until; $held = flock($lock, LOCK_EX | LOCK_NB)) {
                usleep(100000);
            }
            @unlink($pending);
        }
        if (!$held) { if ($lock) fclose($lock); throw new RuntimeException($busy, 409); }
        return $lock;
    }

    /**
     * The one way in for every operation that reads or uses an installation (FL-S04): take the
     * shared management lock, THEN decide. An unfinished update left by a terminated process is
     * settled under an exclusive lock first (rolled back, or rolled forward when it had reached
     * its last step), then the shared lock is taken again and the checks run against what is
     * actually installed: the recovery marker, the project, and — when the caller names the
     * generation it was looking at — that this is still that generation.
     *
     * project.json (every file and base64 asset) is decoded only when the caller needs the project
     * or a generation check; event delivery and database snapshots need neither.
     *
     * @return array{0:string, 1:resource|null, 2:array|null} root, the held shared lock, the project (null when not read)
     */
    /**
     * Initialize (or verify) a managed SQLite database for a FormLogic Form App so its forms act
     * directly as live SQLite tables that SoftN apps, API backends, and other Form apps can share.
     * Returns the absolute path to `private/data/application.sqlite`.
     */
    public function initFormAppDatabase(string $appId): string
    {
        $root = $this->root($appId);
        $this->directory($root);
        $this->directory($root . '/private');
        $this->directory($root . '/private/data');

        $configPath = $root . '/private/config.json';
        if (!is_file($configPath)) {
            $identity = 'formlogic.formdb.' . preg_replace('/[^a-zA-Z0-9._-]/', '', $appId);
            $config = [
                'appId' => $identity,
                'development' => false,
                'keyHex' => bin2hex(random_bytes(32)),
                'capabilities' => ['sql', 'time'],
                'cryptoDomains' => ['hmac' => $identity . ':hmac:v1', 'seal' => $identity . ':seal:v1'],
            ];
            $this->writeExact($configPath, json_encode($config, JSON_THROW_ON_ERROR), 0600);
        }
        $markerPath = $root . '/private/' . self::FORM_DB_MARKER;
        if (!is_file($markerPath)) {
            $this->writeExact($markerPath, json_encode(['appId' => $appId, 'kind' => 'form_app_sqlite', 'createdAt' => gmdate('c')], JSON_THROW_ON_ERROR), 0600);
        }

        $dbPath = $root . '/private/data/application.sqlite';
        if (!is_file($dbPath)) {
            $pdo = new PDO('sqlite:' . $dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            try {
                $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA foreign_keys=ON; PRAGMA busy_timeout=3000;');
                $pdo->exec('CREATE TABLE IF NOT EXISTS _formlogic_meta (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
                $stmt = $pdo->prepare('INSERT OR REPLACE INTO _formlogic_meta(key, value) VALUES(?, ?)');
                $stmt->execute(['kind', 'form_app_sqlite']);
                $stmt->execute(['app_id', $appId]);
                $stmt->execute(['initialized_at', gmdate('c')]);
            } finally {
                $pdo = null;
            }
            @chmod($dbPath, 0600);
        }

        return $dbPath;
    }

    /** Whether `$appId` owns a managed SQLite database (either a SoftN app or a SQLite-backed Form App). */
    public function hasManagedDatabase(string $appId): bool
    {
        $root = $this->root($appId);
        if (is_file($root . '/private/' . self::FORM_DB_MARKER)) {
            return true;
        }
        if (is_file($root . '/private/data/application.sqlite') && !is_link($root . '/private/data/application.sqlite')) {
            return true;
        }
        $summary = $this->summary($appId);
        return $summary !== null && (self::hasBackend($summary) || self::hasContainerBackend($summary));
    }

    /** Whether `$appId` has a Form App managed SQLite database marker. */
    public function isFormAppDatabase(string $appId): bool
    {
        $root = $this->root($appId);
        return is_file($root . '/private/' . self::FORM_DB_MARKER) && !is_file($root . '/project.json');
    }

    /**
     * Lightweight database summary for ANY app (SoftN App OR SQLite-backed Form App).
     * Unlike `glance()`, returns non-null for Form Apps that enabled Unified SQLite without a native project.
     *
     * @return array{tables: int|null, bytes: int|null, formDatabase: bool, hasNativeApp: bool, sharedDatabaseAppId: ?string}|null
     */
    public function databaseGlance(string $appId): ?array
    {
        $sharedDbAppId = $this->sharedDatabaseAppId($appId);
        $dbAppId = $sharedDbAppId ?? $appId;
        $hasNative = is_file($this->root($appId) . '/project.json');
        $isFormDb = $this->isFormAppDatabase($dbAppId);
        if (!$hasNative && !$this->hasManagedDatabase($dbAppId)) {
            return null;
        }
        $result = [
            'tables' => null,
            'bytes' => null,
            'formDatabase' => $isFormDb,
            'hasNativeApp' => $hasNative,
            'sharedDatabaseAppId' => $sharedDbAppId,
        ];
        try {
            [$root, $lock] = $this->openShared($dbAppId, null, false);
        } catch (RuntimeException) {
            return $result;
        }
        if ($lock === null) return $result;
        try {
            $path = $root . '/private/data/application.sqlite';
            if (!is_file($path) || self::linkedDatabase($path)) return $result;
            $store = NativeRecordStore::open($path, readSnapshot: true, busyTimeout: 250);
            try {
                $result['tables'] = count($store->tables());
            } finally {
                $store->close();
            }
            clearstatcache(true, $path);
            $result['bytes'] = (int) filesize($path);
            return $result;
        } catch (\PDOException) {
            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function openShared(string $appId, ?int $generation = null, bool $requireProject = true): array
    {
        $root = $this->root($appId);
        $hasFormDb = !$requireProject && is_file($root . '/private/' . self::FORM_DB_MARKER);
        if (!is_file($root . '/project.json') && !is_file($root . self::JOURNAL) && !$hasFormDb) {
            if ($requireProject) throw new RuntimeException('Native app not found', 404);
            return [$root, null, null];
        }
        $this->beforeLock($root, 'shared');
        $lock = null;
        for ($attempt = 0; $attempt < 2 && $lock === null; $attempt++) {
            $lock = $this->sharedLock($root);
            if (!is_file($root . self::JOURNAL)) break;
            flock($lock, LOCK_UN); fclose($lock); $lock = null;
            $exclusive = $this->exclusiveLock($root, 'The app is being updated. Try again shortly.');
            try { $this->resolveJournal($root); }
            finally { flock($exclusive, LOCK_UN); fclose($exclusive); }
        }
        if ($lock === null) throw new RuntimeException('The app is being updated. Try again shortly.', 409);
        try {
            if (is_file($root . self::JOURNAL)) throw new RuntimeException('The app is being updated. Try again shortly.', 409);
            $this->assertNotRecoveryRequired($root);
            $project = $requireProject || $generation !== null ? $this->get($appId) : null;
            if ($project === null && $requireProject) throw new RuntimeException('Native app not found', 404);
            if ($generation !== null && (int) ($project['version'] ?? 0) !== $generation) throw new RuntimeException('The app was updated while this request was in flight. Reload and try again.', 409);
            return [$root, $lock, $project];
        } catch (\Throwable $error) {
            flock($lock, LOCK_UN); fclose($lock);
            throw $error;
        }
    }

    private function assertNotRecoveryRequired(string $root, string $message = 'The app database needs operator recovery'): void
    {
        if (is_file($root . '/private/recovery-required')) throw new RuntimeException($message);
    }

    /** A seam for deterministic tests: called after the pre-lock existence check and before the lock is taken. */
    protected function beforeLock(string $root, string $operation): void {}

    /** Caller holds the management lock. */
    private function snapshotDatabaseLocked(string $root, string $destination, ?SqliteSnapshot $snapshotter): ?array
    {
        $path = $root . '/private/data/application.sqlite';
        if (!is_file($path)) return null;
        self::assertOwnDatabase($path);
        return ($snapshotter ?? new SqliteSnapshot())->snapshot($path, $destination);
    }

    /**
     * An app's database is the file in its own data folder, never a link. PHP follows a link when
     * it opens, snapshots or vacuums the database, so one left there (by the app's own server
     * logic, were it ever to get out of its sandbox) would hand the app's owner another app's
     * records, or any SQLite file this account can read, through the records, backup and update
     * paths. The runner refuses such a database too and, locked down on Linux, cannot make a link
     * at all; this is FormLogic's own side of that boundary.
     */
    private static function linkedDatabase(string $path): bool
    {
        return is_link($path) || is_link(dirname($path)) || is_link(dirname($path, 2));
    }

    private static function assertOwnDatabase(string $path): void
    {
        if (self::linkedDatabase($path)) throw new RuntimeException('The app\'s database is a link, not its own file', 409);
    }

    /**
     * ONE managed recovery snapshot of an installation (R2-FL-01): the project
     * source and media, the app version, the private host configuration and a
     * consistent database snapshot are captured under a single shared
     * management lock, so an install (which holds the lock exclusively while
     * it activates source and runs migrations) cannot complete between two
     * captures and leave an archive whose source and schema belong to
     * different versions. The lock is released before the caller compresses.
     *
     * @return array{project: array, version: int, manifestId: string, databasePath: ?string, snapshot: ?array, hostConfig: ?array}
     */
    public function captureForBackup(string $appId, string $databaseDestination, ?SqliteSnapshot $snapshotter = null, bool $includeHostSecrets = false): array
    {
        [$root, $lock, $project] = $this->openShared($appId);
        try {
            if ($project === null) throw new RuntimeException('Native app not found', 404);
            $manifest = json_decode((string) ($project['files']['manifest.json'] ?? ''), true);
            $snapshot = $this->snapshotDatabaseLocked($root, $databaseDestination, $snapshotter);
            $hostConfig = $includeHostSecrets ? $this->hostConfig($appId) : null;
            if ($includeHostSecrets && $hostConfig === null) throw new RuntimeException('The native host configuration is missing; the app cannot be captured consistently');
            // The version read AFTER every capture must still be the version read
            // before: with the lock held it cannot differ, and this is the check
            // that says so in the archive.
            $after = $this->get($appId);
            if (($after['version'] ?? null) !== ($project['version'] ?? null)) throw new RuntimeException('The native app changed during capture; retry the backup');
            return [
                'project' => ['files' => is_array($project['files'] ?? null) ? $project['files'] : [], 'assets' => is_array($project['assets'] ?? null) ? $project['assets'] : [], 'version' => (int) ($project['version'] ?? 1), 'home' => (bool) ($project['home'] ?? false), 'access' => (string) ($project['access'] ?? 'application')],
                'version' => (int) ($project['version'] ?? 1),
                'manifestId' => (string) ($manifest['id'] ?? ''),
                'databasePath' => $snapshot !== null ? $databaseDestination : null,
                'snapshot' => $snapshot,
                'hostConfig' => $hostConfig,
            ];
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    /**
     * Disaster-recovery restore of an installation captured by describe()/get()/snapshotDatabase().
     *
     * - Never overwrites: an existing installation for $appId is an explicit error.
     * - $databaseSnapshot (a closed, verified SQLite file) becomes the private database; without it the
     *   app starts empty and the result says so.
     * - $hostConfig restores the original key material ("restored"); without it a NEW key is generated
     *   and the result reports "reissued" — values sealed/HMACed by the old installation are then
     *   unverifiable, which the caller must surface rather than hide.
     * - Everything is cleaned up on failure; a half-restored app never remains.
     *
     * @return array{version:int, database:string, cryptoMaterial:string}
     */
    public function restore(string $appId, array $project, ?string $databaseSnapshot, ?array $hostConfig, bool $trustedSnapshot = true): array
    {
        $project = self::portableProject($project);
        [$files, $decoded, $manifest, $capabilities] = self::validateProject($project);
        $isContainerBackend = is_array($manifest['backend'] ?? null) && !array_is_list($manifest['backend']);
        // An app with no backend runs nothing on this server: it needs no runner to be restored.
        if (array_key_exists('server', $manifest) && !$this->available()) throw new RuntimeException('Prepare the native app runtime before restoring native apps');
        // Restored under a new app id: an app that declares no id keeps the identity its keys were
        // made under, which the captured configuration names. That identity is the runner's to
        // compare, so it is held to the form a manifest id has before it is used anywhere.
        $longest = array_key_exists('server', $manifest) ? self::MAX_BACKEND_IDENTITY : self::MAX_MANIFEST_ID;
        $captured = is_string($hostConfig['appId'] ?? null) && preg_match('/^[a-zA-Z0-9._-]{1,' . $longest . '}$/D', $hostConfig['appId']) ? $hostConfig['appId'] : null;
        $identity = self::identity($manifest, $appId, $captured);
        $root = $this->root($appId);
        if (is_dir($root) && (is_file($root . '/project.json') || is_dir($root . '/app') || is_file($root . '/private/data/application.sqlite'))) {
            throw new RuntimeException('A native installation already exists for this app; remove it before restoring');
        }
        if ($databaseSnapshot !== null) {
            if (!is_file($databaseSnapshot)) throw new RuntimeException('The native database snapshot is missing');
            $this->assertSnapshotHealthy($databaseSnapshot);
            if (!$trustedSnapshot) {
                self::assertImportableDatabase($databaseSnapshot, $manifest, $files, array_key_exists('server', $manifest) && !$isContainerBackend);
            }
        }
        if ($hostConfig !== null) {
            if (!is_string($hostConfig['keyHex'] ?? null) || !preg_match('/^[0-9a-f]{64}$/', $hostConfig['keyHex']) || ($hostConfig['appId'] ?? null) !== $identity) {
                throw new InvalidArgumentException('The native host configuration does not belong to this app');
            }
        }
        $this->directory($root);
        $this->directory($root . '/private');
        $this->directory($root . '/private/data');
        $this->beforeLock($root, 'restore');
        $lock = $this->exclusiveLock($root, 'The app is busy. Try again shortly.');
        $staging = $root . '/staging-' . bin2hex(random_bytes(8));
        $writing = false;
        try {
            // Decided under the lock, not before it: an unfinished update is settled first, and
            // the create-only rule is checked against what is there now. Until it passes nothing
            // of ours has been written, so a refusal must not clean anything up.
            $this->resolveJournal($root);
            if (is_file($root . '/project.json') || is_dir($root . '/app') || is_file($root . '/private/data/application.sqlite')) {
                throw new RuntimeException('A native installation already exists for this app; remove it before restoring');
            }
            $writing = true;
            // Construct host config strictly from an explicit allowlist: never carry over
            // `development: true` or arbitrary properties from backup payloads.
            $cryptoDomains = ['hmac' => $identity . ':hmac:v1', 'seal' => $identity . ':seal:v1'];
            if (is_array($hostConfig['cryptoDomains'] ?? null)
                && is_string($hostConfig['cryptoDomains']['hmac'] ?? null) && preg_match('/^[!-~]{1,128}$/', $hostConfig['cryptoDomains']['hmac'])
                && is_string($hostConfig['cryptoDomains']['seal'] ?? null) && preg_match('/^[!-~]{1,128}$/', $hostConfig['cryptoDomains']['seal'])
                && $hostConfig['cryptoDomains']['hmac'] !== $hostConfig['cryptoDomains']['seal']) {
                $cryptoDomains = ['hmac' => $hostConfig['cryptoDomains']['hmac'], 'seal' => $hostConfig['cryptoDomains']['seal']];
            }
            $config = [
                'appId' => $identity,
                'development' => false,
                'keyHex' => $hostConfig !== null ? (string) $hostConfig['keyHex'] : bin2hex(random_bytes(32)),
                'cryptoDomains' => $cryptoDomains,
                'capabilities' => $capabilities,
                'enableHostContext' => true,
                'containerPrimaryDatabase' => 'application.sqlite',
            ];
            $this->writeHostConfig($root . '/private/config.json', json_encode($config, JSON_THROW_ON_ERROR));
            $database = 'none';
            if ($databaseSnapshot !== null) {
                $target = $root . '/private/data/application.sqlite';
                if (!copy($databaseSnapshot, $target) || !$this->sameSize($target, $databaseSnapshot)) throw new RuntimeException('Could not place the restored app database');
                if (!$trustedSnapshot) {
                    self::scrubUntrustedHostTables($target);
                }
                $database = 'restored';
            }
            $this->stageProject($staging, array_merge(self::runnerFiles($files, $manifest, $identity), $decoded));
            if (!rename($staging, $root . '/app')) throw new RuntimeException('Could not activate restored app source');
            // A client-only app has no backend to start, so there is nothing for the runner to check.
            if (array_key_exists('server', $manifest) || $isContainerBackend) {
                $health = $this->invoke($root, ['method' => 'GET', 'path' => '/api/meta', 'query' => (object) [], 'body' => (object) [], 'headers' => (object) [], 'client_ip' => '127.0.0.1', 'photos' => false], [], [], false, $isContainerBackend);
                if (($health['status'] ?? 500) !== 200) throw new RuntimeException('Restored native app failed validation: ' . ($health['body']['diagnostic'] ?? 'runtime unavailable'), 422);
            }
            $version = max(1, (int) ($project['version'] ?? 1));
            $saved = ['home' => ($project['home'] ?? false) === true, 'version' => $version, 'updatedAt' => gmdate('c'), 'files' => $files, 'assets' => is_array($project['assets'] ?? null) ? $project['assets'] : [], 'access' => ($project['access'] ?? '') === 'members' ? 'members' : 'application'];
            $this->writeExact($root . '/project.json', json_encode($saved, JSON_THROW_ON_ERROR), 0600);
            return ['version' => $version, 'database' => $database, 'cryptoMaterial' => $hostConfig !== null ? self::CRYPTO_RESTORED : self::CRYPTO_REISSUED];
        } catch (\Throwable $error) {
            flock($lock, LOCK_UN); fclose($lock); $lock = null;
            if ($writing) { try { $this->remove($appId); } catch (\Throwable $cleanup) { error_log('Native restore cleanup: ' . $cleanup->getMessage()); } }
            throw $error;
        } finally {
            if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
        }
    }

    /**
     * Whether a copy landed whole. The sizes are read after clearing PHP's stat
     * cache for both paths: an earlier is_file()/filesize() on the destination
     * leaves its old size cached, and copy() does not invalidate it (PHP 8.2
     * answered the stale size and called a complete restore short).
     */
    private function sameSize(string $copy, string $original): bool
    {
        clearstatcache(true, $copy);
        clearstatcache(true, $original);
        return filesize($copy) === filesize($original);
    }

    /**
     * Updating an installed app snapshots its database first and, when the update fails, restores
     * it from that snapshot through SQLite's backup API (the sqlite3 extension; PDO has none).
     * Refused before anything is created, locked or changed, so a host without the extension
     * leaves the installation as it was. A first install has no database to restore, and serving
     * and restore() never use the backup API, so none of them needs the extension.
     */
    private function assertCanRestoreDatabase(string $database): void
    {
        if (is_file($database) && !extension_loaded('sqlite3')) {
            throw new RuntimeException('Updating this app needs the sqlite3 PHP extension (it restores the database if an update fails). Enable it and try again.', 422);
        }
    }

    /**
     * A snapshot is used only if SQLite can open it, it holds at least one page and `quick_check`
     * passes. A lock on the snapshot is waited out like the restore's own locks; one that does not
     * clear is reported as a snapshot that could not be checked, not as a damaged one.
     */
    private function assertSnapshotHealthy(string $path, int $busyMs = self::RESTORE_BUSY_MS): void
    {
        // Explicitly closed handle (see SqliteSnapshot::readRows for why that matters on Windows).
        $pages = 0;
        $check = '';
        $locked = null;
        if (class_exists(\SQLite3::class)) {
            try { $db = new \SQLite3($path, SQLITE3_OPEN_READONLY); }
            catch (\Throwable $e) { throw new RuntimeException('The snapshot could not be opened: ' . $e->getMessage(), 0, $e); }
            try {
                $db->enableExceptions(true);
                $db->busyTimeout($busyMs);
                $db->exec('PRAGMA trusted_schema = OFF');
                $pages = (int) $db->querySingle('PRAGMA page_count');
                $check = (string) $db->querySingle('PRAGMA quick_check');
            } catch (\Throwable $e) {
                $code = $db->lastErrorCode();
                if (self::isTransientSqliteError($code)) $locked = [$e->getMessage(), $code];
                else $check = $e->getMessage();
            }
            finally { $db->close(); }
        } else {
            $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            try {
                $pdo->exec('PRAGMA busy_timeout=' . $busyMs);
                $pdo->exec('PRAGMA trusted_schema = OFF');
                $pages = (int) $pdo->query('PRAGMA page_count')->fetchColumn();
                $check = (string) $pdo->query('PRAGMA quick_check')->fetchColumn();
            } catch (\Throwable $e) {
                $code = $e instanceof \PDOException ? (int) ($e->errorInfo[1] ?? 0) : 0;
                if (self::isTransientSqliteError($code)) $locked = [$e->getMessage(), $code];
                else $check = $e->getMessage();
            }
            $pdo = null;
        }
        if ($locked !== null) throw new RuntimeException('The native database snapshot could not be checked because it is locked: ' . $locked[0], $locked[1]);
        if ($check !== 'ok') throw new RuntimeException('The native database snapshot failed its integrity check: ' . $check);
        // A snapshot with no pages passes quick_check as an empty database, and restoring it would
        // empty the live one. VACUUM INTO and SqliteSnapshot never write one.
        if ($pages < 1) throw new RuntimeException('The native database snapshot is empty (it has no pages)');
    }

    /** SQLite's BUSY (5) and LOCKED (6), whichever extended code carries them: another connection holds a lock, which can pass. */
    private static function isTransientSqliteError(int $code): bool
    {
        return in_array($code & 0xFF, [5, 6], true);
    }

    // ── Runtime preflight (audit FL-03) ───────────────────────────────────────

    /**
     * Bounded, non-destructive capability preflight. Distinct failures for: missing/unsupported
     * artifacts, an unrunnable or too-old Node binary, missing built-in modules, a worker that cannot
     * start the engine, and unwritable private storage. Results are cached briefly (invalidated when
     * the runtime files, binary or storage path change) so a public page never forks a worker.
     *
     * Messages name relative files only — never absolute paths or secrets — so they can be shown to
     * an app owner. Operators get the same structure through the admin tooling.
     *
     * `ok` means the runtime can run here. A check marked `warning` (not ok, listed in `checks` and
     * repeated in `warnings`) limits something without stopping it, and does not count against `ok`.
     *
     * @return array{ok:bool, checkedAt:string, cached:bool, checks:list<array{id:string,ok:bool,warning?:bool,message:string}>, warnings:list<string>, runtime:array<string,mixed>}
     */
    public function preflight(bool $fresh = false): array
    {
        $cacheFile = $this->storageRoot() . '/.preflight.json';
        $key = $this->preflightKey();
        if (!$fresh && is_file($cacheFile)) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached) && ($cached['key'] ?? null) === $key && (int) ($cached['at'] ?? 0) > time() - self::PREFLIGHT_TTL && is_array($cached['result'] ?? null)) {
                return ['cached' => true] + $cached['result'];
            }
        }
        $result = $this->runPreflight();
        try {
            $this->directory($this->storageRoot());
            $pending = $cacheFile . '.' . bin2hex(random_bytes(4));
            if (file_put_contents($pending, json_encode(['key' => $key, 'at' => time(), 'result' => $result], JSON_THROW_ON_ERROR)) !== false && !@rename($pending, $cacheFile)) @unlink($pending); // Windows refuses while another request reads it
        } catch (\Throwable $e) { /* caching is best effort */ }
        return ['cached' => false] + $result;
    }

    /**
     * The command a native request's worker is started with. One definition: preflight starts
     * Node with the same options, so a Node that refuses one fails the check and not every
     * request.
     *
     * The two wasm options keep V8's optimizing compiler off the engine. A worker lives for one
     * request, and the engine's dispatch loop is one WebAssembly function of 280 KB: V8 begins
     * optimizing it as soon as it runs hot, which takes about 450 ms and over 100 MB, and a
     * process cannot exit while that compile runs. So every request waited about a third of a
     * second after its answer was written, with a core busy, for code nothing would run. Both
     * options are needed: without tier-up alone V8 still tiers up dynamically, and without
     * dynamic tiering alone it optimizes everything. A request that runs past about three
     * quarters of a second misses the optimized code and is slower for it (Softn's own PHP host,
     * which starts its runner the same way, measured up to a quarter).
     * @return list<string>
     */
    public static function runnerCommand(string $node, string $runtime): array
    {
        return [$node, '--max-old-space-size=128', '--disable-proto=throw', '--no-wasm-tier-up', '--no-wasm-dynamic-tiering', $runtime . '/runner.mjs'];
    }

    private function nodeBinary(): string
    {
        return $this->nodeBinary ?? ($_ENV['FORMLOGIC_NODE_BIN'] ?? getenv('FORMLOGIC_NODE_BIN') ?: 'node');
    }

    /**
     * The softn-runner binary that runs the runtime on this server, or null when Node runs it: the
     * runtime carries none for this server (an older release, or not Linux/Windows on x86-64), or
     * Node was asked for. Zip extraction and the release fetch drop the execute bit; it is put back
     * here, as install.php does for the sandbox launcher, and preflight says when it cannot be.
     */
    private function runnerBinary(): ?string
    {
        $choice = $this->runner ?? ($_ENV['FORMLOGIC_NATIVE_RUNNER'] ?? getenv('FORMLOGIC_NATIVE_RUNNER') ?: 'auto');
        if (strtolower(trim((string) $choice)) === 'node') return null;
        $name = self::RUNNER_BINARIES[PHP_OS_FAMILY] ?? null;
        if ($name === null || !in_array(strtolower(php_uname('m')), ['x86_64', 'amd64'], true)) return null;
        $path = $this->runtime() . '/bin/' . $name;
        if (!is_file($path)) return null;
        if (PHP_OS_FAMILY !== 'Windows' && !is_executable($path)) @chmod($path, 0755);
        return $path;
    }

    private function preflightKey(): string
    {
        $runner = $this->runnerBinary();
        $parts = [$this->runtime(), $this->storageRoot(), $runner ?? $this->nodeBinary()];
        foreach (['host-protocol.json', 'runner.mjs', 'request-worker.mjs', 'provenance.json', 'wasm/zipp_wasm_bg.wasm', ...($runner !== null ? ['bin/' . basename($runner)] : [])] as $file) {
            $path = $this->runtime() . '/' . $file;
            $parts[] = is_file($path) ? $file . ':' . filemtime($path) . ':' . filesize($path) : $file . ':missing';
        }
        return hash('sha256', implode('|', $parts));
    }

    private function runPreflight(): array
    {
        $checks = [];
        $warnings = [];
        $runtime = [];
        $fail = static function (string $id, string $message) use (&$checks): void { $checks[] = ['id' => $id, 'ok' => false, 'message' => $message]; };
        $pass = static function (string $id, string $message) use (&$checks): void { $checks[] = ['id' => $id, 'ok' => true, 'message' => $message]; };
        // A check that is not met but does not stop the runtime: listed with the others (not ok, marked
        // as a warning), its message repeated in `warnings`, and left out of the verdict.
        $warn = static function (string $id, string $message) use (&$checks, &$warnings): void { $checks[] = ['id' => $id, 'ok' => false, 'warning' => true, 'message' => $message]; $warnings[] = $message; };
        $failed = static fn (array $check): bool => !$check['ok'] && empty($check['warning']);

        function_exists('proc_open') ? $pass('php.proc_open', 'PHP can start worker processes') : $fail('php.proc_open', 'PHP proc_open() is disabled; the native runtime cannot start');
        extension_loaded('pdo_sqlite') ? $pass('php.pdo_sqlite', 'PDO SQLite is available') : $fail('php.pdo_sqlite', 'The pdo_sqlite PHP extension is not loaded');
        extension_loaded('sqlite3') ? $pass('php.sqlite3', 'SQLite online restore is available') : $warn('php.sqlite3', 'The sqlite3 PHP extension is not loaded. Apps can be installed for the first time and served without it, but updating an app that already has a database needs it to restore that database if the update fails. Enable it (the php-sqlite3 package, or extension=sqlite3 in php.ini).');

        $missing = [];
        foreach (['host-protocol.json', 'runner.mjs', 'request-worker.mjs', 'wasm-host.mjs', 'migrations.mjs', 'wasm/zipp_wasm.mjs', 'wasm/zipp_wasm_bg.wasm'] as $file) {
            if (!is_file($this->runtime() . '/' . $file)) $missing[] = $file;
        }
        $missing ? $fail('runtime.files', 'Native runtime is not prepared; missing ' . implode(', ', $missing) . ' (run scripts/prepare-native-runtime.mjs)') : $pass('runtime.files', 'Native runtime artifacts are present');

        $protocol = $missing ? null : json_decode((string) file_get_contents($this->runtime() . '/host-protocol.json'), true);
        if (!is_array($protocol) || ($protocol['nativeProtocol'] ?? null) !== self::NATIVE_PROTOCOL) {
            if (!$missing) $fail('runtime.protocol', 'The prepared runtime does not speak native hosting protocol ' . self::NATIVE_PROTOCOL);
        } else {
            $runtime['nativeProtocol'] = self::NATIVE_PROTOCOL;
            $runtime['recordEvents'] = ($protocol['recordEvents'] ?? null) === self::RECORD_EVENTS_PROTOCOL && is_file($this->runtime() . '/record-events.mjs') ? self::RECORD_EVENTS_PROTOCOL : 0;
            $pass('runtime.protocol', 'Native hosting protocol ' . self::NATIVE_PROTOCOL . ($runtime['recordEvents'] === self::RECORD_EVENTS_PROTOCOL ? ' with record automations' : ' (record automations unavailable)'));
        }
        $provenance = is_file($this->runtime() . '/provenance.json') ? json_decode((string) file_get_contents($this->runtime() . '/provenance.json'), true) : null;
        if (is_array($provenance)) $runtime['zipp'] = ['version' => $provenance['zipp']['version'] ?? null, 'sha256' => $provenance['zipp']['sha256'] ?? null];

        $node = $this->nodeBinary();
        $runner = $this->runnerBinary();
        $version = $runner !== null ? null : $this->runBounded([$node, '--version'], 8);
        if ($runner !== null) {
            // softn-runner needs no Node: whether it can start is the worker probe below.
            $runtime['runner'] = basename($runner);
            if (PHP_OS_FAMILY === 'Windows' || is_executable($runner)) $pass('runner.executable', 'The native runtime runs on softn-runner, without Node.js');
            else $fail('runner.executable', 'Zip extraction drops the execute bit and it could not be restored: run chmod +x on resources/softn-native/bin/' . basename($runner) . ' in the API folder');
        } elseif ($version === null || $version['exit'] !== 0 || !preg_match('/^v?(\d+\.\d+\.\d+)/', trim($version['stdout']), $m)) {
            $fail('node.executable', 'The configured Node.js binary could not be executed (set FORMLOGIC_NODE_BIN to a working Node.js install)');
        } else {
            $runtime['node'] = $m[1];
            $pass('node.executable', 'The configured Node.js binary runs');
            $minimum = is_array($protocol) && is_string($protocol['minimumNode'] ?? null) ? $protocol['minimumNode'] : null;
            if ($minimum !== null && version_compare($m[1], $minimum, '<')) $fail('node.version', 'Node.js ' . $m[1] . ' is older than the runtime minimum ' . $minimum);
            else $pass('node.version', 'Node.js ' . $m[1] . ($minimum !== null ? ' meets the runtime minimum ' . $minimum : ''));
            // The options a worker is started with (runnerCommand): a Node that refuses one would
            // refuse to start for every request, and say so only in a file nobody reads.
            $options = array_slice(self::runnerCommand($node, $this->runtime()), 1, -1);
            $accepted = $this->runBounded([$node, ...$options, '-e', '0'], 8);
            if ($accepted === null || $accepted['exit'] !== 0) $fail('node.options', 'Node.js refused an option the native runtime is started with (' . implode(' ', $options) . '): update Node.js');
            else $pass('node.options', 'Node.js accepts the options the native runtime is started with');
            if (!$missing) {
                $probe = 'const m=[];for(const n of ["node:sqlite","node:worker_threads","node:crypto"]){try{await import(n)}catch{m.push(n)}}'
                    . 'if(typeof WebAssembly!=="object")m.push("WebAssembly");'
                    . 'if(m.length){console.log(JSON.stringify({missing:m}));process.exit(2)}'
                    . 'const fs=await import("node:fs");try{await WebAssembly.compile(fs.readFileSync(process.argv[1]))}catch(e){console.log(JSON.stringify({missing:["zipp-wasm:"+String(e.message).slice(0,80)]}));process.exit(3)}'
                    . 'console.log(JSON.stringify({missing:[]}))';
                $caps = $this->runBounded([$node, '--no-warnings', '--input-type=module', '-e', $probe, $this->runtime() . '/wasm/zipp_wasm_bg.wasm'], 15);
                $decoded = $caps !== null ? json_decode(trim((string) strrchr("\n" . rtrim($caps['stdout']), "\n")), true) : null;
                if ($caps === null) $fail('node.capabilities', 'Node.js did not finish the capability probe within its deadline');
                elseif (!is_array($decoded)) $fail('node.capabilities', 'Node.js could not run the capability probe');
                elseif (!empty($decoded['missing'])) $fail('node.capabilities', 'Node.js is missing required built-ins: ' . implode(', ', array_map('strval', $decoded['missing'])));
                else $pass('node.capabilities', 'Node.js provides SQLite, worker threads, crypto and can compile the ZIPP engine');
            }
        }

        $storageOk = false;
        try {
            $this->directory($this->storageRoot());
            $probeRoot = $this->storageRoot() . '/.preflight-' . bin2hex(random_bytes(6));
            $this->directory($probeRoot);
            try {
                $this->directory($probeRoot . '/private/data');
                if (file_put_contents($probeRoot . '/private/probe.txt', 'ok') !== 2) throw new RuntimeException('write failed');
                $dbPath = $probeRoot . '/private/data/probe.sqlite';
                if (class_exists(\SQLite3::class)) { $db = new \SQLite3($dbPath); try { $db->enableExceptions(true); $db->exec('CREATE TABLE probe(id INTEGER)'); } finally { $db->close(); } }
                else { $pdo = new PDO('sqlite:' . $dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); $pdo->exec('CREATE TABLE probe(id INTEGER)'); $pdo = null; }
                $storageOk = true;
                $pass('storage.writable', 'Private app storage is writable');
                // Only when everything else passed: start a minimal isolated app in the throw-away root.
                if (!array_filter($checks, $failed)) {
                    $started = $this->probeWorker($probeRoot);
                    $started === null ? $pass('worker.startup', 'A minimal native app started and answered /api/meta') : $fail('worker.startup', $started);
                }
            } finally {
                $this->removeProbeRoot($probeRoot);
            }
        } catch (\Throwable $e) {
            if (!$storageOk) $fail('storage.writable', 'Private app storage is not writable: ' . $e->getMessage());
        }

        $ok = !array_filter($checks, $failed);
        return ['ok' => $ok, 'checkedAt' => gmdate('c'), 'checks' => $checks, 'warnings' => $warnings, 'runtime' => $runtime];
    }

    /** Start a real worker against a throw-away app root; null on success, else the operator message. */
    private function probeWorker(string $root): ?string
    {
        try {
            $manifest = ['id' => 'formlogic.preflight', 'version' => '1.0.0', 'main' => 'ui/main.ui', 'server' => ['entry' => 'server/main.logic', 'requires' => ['apiVersion' => 1, 'capabilities' => ['sql']], 'database' => ['kind' => 'private-sqlite', 'migrations' => []], 'routes' => []]];
            $files = ['manifest.json' => json_encode($manifest, JSON_THROW_ON_ERROR), 'ui/main.ui' => '<Text>Preflight</Text>', 'server/main.logic' => 'function noop() { return { status: 200, body: {} }; }'];
            foreach ($files as $path => $source) { $this->directory(dirname($root . '/app/' . $path)); file_put_contents($root . '/app/' . $path, $source); }
            $this->writeHostConfig($root . '/private/config.json', json_encode(['appId' => 'formlogic.preflight', 'development' => false, 'keyHex' => bin2hex(random_bytes(32)), 'capabilities' => ['sql'], 'cryptoDomains' => ['hmac' => 'formlogic.preflight:hmac:v1', 'seal' => 'formlogic.preflight:seal:v1'], 'enableHostContext' => true], JSON_THROW_ON_ERROR));
            $health = $this->invoke($root, ['method' => 'GET', 'path' => '/api/meta', 'query' => (object) [], 'body' => (object) [], 'headers' => (object) [], 'client_ip' => '127.0.0.1', 'photos' => false]);
            if (($health['status'] ?? 500) !== 200) return 'The native worker started but could not validate a minimal app: ' . (string) ($health['body']['diagnostic'] ?? 'runtime unavailable');
            return null;
        } catch (\Throwable $e) {
            return 'The native worker could not start: ' . $e->getMessage();
        }
    }

    private function removeProbeRoot(string $root): void
    {
        $resolved = realpath($root);
        if (!$resolved || !str_starts_with(basename($resolved), '.preflight-')) return;
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($resolved, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) { if ($entry->isLink() || !$entry->isDir()) @unlink($entry->getPathname()); else @rmdir($entry->getPathname()); }
        @rmdir($resolved);
    }

    /** Run a command with a hard deadline; null when it did not finish in time. @return array{exit:int, stdout:string}|null */
    /**
     * The version of the configured Node binary, cached on disk for PREFLIGHT_TTL under a key
     * that names the binary (path, and its mtime/size when the path is a file), so a request
     * costs one `node --version` per minute at most rather than one per request. Null when the
     * binary does not run.
     */
    private function nodeVersion(): ?string
    {
        $node = $this->nodeBinary();
        $key = $node . '|' . (is_file($node) ? filemtime($node) . ':' . filesize($node) : 'path');
        $cacheFile = $this->storageRoot() . '/.node-version.json';
        if (is_file($cacheFile)) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached) && ($cached['key'] ?? null) === $key && (int) ($cached['at'] ?? 0) > time() - self::PREFLIGHT_TTL && is_string($cached['version'] ?? null)) return $cached['version'];
        }
        $result = $this->runBounded([$node, '--version'], 8);
        if ($result === null || $result['exit'] !== 0 || !preg_match('/^v?(\d+\.\d+\.\d+)/', trim($result['stdout']), $m)) return null;
        try {
            $this->directory($this->storageRoot());
            $pending = $cacheFile . '.' . bin2hex(random_bytes(4));
            if (file_put_contents($pending, json_encode(['key' => $key, 'at' => time(), 'version' => $m[1]], JSON_THROW_ON_ERROR)) !== false && !@rename($pending, $cacheFile)) @unlink($pending); // Windows refuses while another request reads it
        } catch (\Throwable $e) { /* caching is best effort */ }
        return $m[1];
    }

    /**
     * Refuse to start the runtime on a Node binary older than the runtime's own minimum
     * (host-protocol.json `minimumNode`). Preflight reports the same condition for operators,
     * but its result is cached and the binary can change underneath it; a request that would
     * otherwise fail deep inside the worker (node:sqlite is Node 22.5+) gets a clear message.
     */
    private function assertNodeMeetsMinimum(?array $protocol): void
    {
        $minimum = is_array($protocol) && is_string($protocol['minimumNode'] ?? null) ? $protocol['minimumNode'] : null;
        if ($minimum === null) return;
        $version = $this->nodeVersion();
        if ($version === null) throw new RuntimeException('The native runtime\'s Node.js binary could not be executed (set FORMLOGIC_NODE_BIN to a working Node.js install)', 503);
        if (version_compare($version, $minimum, '<')) throw new RuntimeException('Node.js ' . $version . ' is older than the native runtime minimum ' . $minimum . '; update Node.js or FORMLOGIC_NODE_BIN', 503);
    }

    /**
     * The environment the Node runtime is started with: the allowlisted subset of `$source`
     * (normally PHP's own environment) plus the host's own variables, which always win.
     *
     * @param array<string, mixed> $source
     * @param array<string, string> $host
     * @return array<string, string>
     */
    public static function nodeEnvironment(array $source, array $host): array
    {
        $env = [];
        foreach ($source as $name => $value) {
            if (!is_string($name) || !is_scalar($value) || !in_array(strtoupper($name), self::NODE_ENV_ALLOWLIST, true)) continue;
            $env[$name] = (string) $value;
        }
        return array_merge($env, ['NODE_NO_WARNINGS' => '1'], $host);
    }

    private function runBounded(array $command, int $seconds, ?array $environment = null): ?array
    {
        if (!function_exists('proc_open')) return null;
        $out = tempnam(sys_get_temp_dir(), 'fl-preflight-');
        $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $out, 'a']], $pipes, null, $environment, ['bypass_shell' => true]);
        if (!is_resource($process)) { @unlink($out); return null; }
        fclose($pipes[0]);
        $deadline = microtime(true) + $seconds;
        try {
            do {
                $status = proc_get_status($process);
                if (!$status['running']) break;
                if (microtime(true) >= $deadline) { proc_terminate($process); return null; }
                usleep(20000);
            } while (true);
            $exit = (int) $status['exitcode'];
            return ['exit' => $exit, 'stdout' => (string) file_get_contents($out)];
        } finally {
            if (is_resource($process)) proc_close($process);
            @unlink($out);
        }
    }

    private function directory(string $path): void
    {
        if (is_link($path)) throw new RuntimeException('App storage is unavailable');
        if (is_dir($path)) return;
        // A file (or anything else) where the directory belongs: mkdir would only warn.
        if (file_exists($path)) throw new RuntimeException('App storage is unavailable');
        if (!mkdir($path, 0700, true) && !is_dir($path)) throw new RuntimeException('App storage is unavailable');
    }

    /** Replace private configuration atomically so a failed write cannot truncate its keys. */
    private function writeHostConfig(string $path, string $source): void
    {
        try { $this->writeExact($path, $source, 0600); }
        catch (RuntimeException $error) { throw new RuntimeException('Could not save host configuration: ' . $error->getMessage(), 0, $error); }
    }

    /**
     * Write $bytes to $path completely or not at all (FL-S02). The bytes go to a private
     * temporary file beside the destination; the count written is compared with the count
     * intended; the data is flushed to disk; only then does the file take the destination's
     * name. A short write — a full disk, a quota, a signal — leaves the previous file in place
     * and throws. PHP's own warning on a partial write is not a signal anyone reads.
     */
    private function writeExact(string $path, string $bytes, int $mode = 0644): void
    {
        $pending = $path . '.pending-' . bin2hex(random_bytes(6));
        try {
            $stream = @fopen($pending, 'xb');
            if ($stream === false) throw new RuntimeException('Could not create a private file in app storage');
            try {
                $written = $this->writeStream($pending, $stream, $bytes);
                if ($written !== strlen($bytes)) throw new RuntimeException('Short write to ' . basename($path) . ': ' . (int) $written . ' of ' . strlen($bytes) . ' bytes');
                if (!fflush($stream)) throw new RuntimeException('Could not flush ' . basename($path));
                if (function_exists('fsync')) fsync($stream);
            } finally { fclose($stream); }
            clearstatcache(true, $pending);
            if (filesize($pending) !== strlen($bytes)) throw new RuntimeException('Short write to ' . basename($path) . ': the file is not the size intended');
            if (!chmod($pending, $mode)) throw new RuntimeException('Could not set permissions on ' . basename($path));
            if (!rename($pending, $path)) throw new RuntimeException('Could not replace ' . basename($path));
        } finally { if (is_file($pending)) @unlink($pending); }
    }

    /**
     * The raw write behind writeExact, in a loop until every byte is out or the stream refuses.
     * A seam: tests make it come up short for a chosen path. @return int|false bytes written
     */
    protected function writeStream(string $path, $stream, string $bytes): int|false
    {
        $total = 0;
        $length = strlen($bytes);
        while ($total < $length) {
            $count = fwrite($stream, substr($bytes, $total));
            if ($count === false || $count === 0) return $total;
            $total += $count;
        }
        return $total;
    }

    /**
     * The files the runner is given: the project's own, except that a manifest declaring no id
     * names the identity the installation runs under, which the runner holds its configuration
     * to. The project as stored (and as its owner downloads it) is left exactly as uploaded.
     *
     * @param array<string, string> $files
     * @return array<string, string>
     */
    private static function runnerFiles(array $files, array $manifest, string $identity): array
    {
        // A manifest that names its id is given as it is, byte for byte.
        if (is_string($manifest['id'] ?? null)) return $files;
        try {
            // Decoded again as objects, so an empty object stays one in the runner's copy.
            $object = json_decode($files['manifest.json'], false, 64, JSON_THROW_ON_ERROR);
            if (!$object instanceof \stdClass) return $files;
            $object->id = $identity;
            $files['manifest.json'] = json_encode($object, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (\JsonException) {
            // A key PHP cannot keep as a property, or a number too large to write back.
            throw new InvalidArgumentException('manifest.json declares no id and cannot be read back to name one: give it an id, such as "id": "com.example.notes"');
        }
        return $files;
    }

    /** Stage every source and media file of a project into $staging, each written completely or not at all. */
    private function stageProject(string $staging, array $entries): void
    {
        $this->directory($staging);
        foreach ($entries as $path => $source) {
            $this->directory(dirname($staging . '/' . $path));
            $this->writeExact($staging . '/' . $path, $source, 0644);
        }
    }

    /** rename() with its result as the answer; a seam so a test can make a rollback step fail. */
    protected function renameChecked(string $from, string $to): bool
    {
        return @rename($from, $to);
    }

    // ── The install journal (FL-S03) ─────────────────────────────────────────

    /** file_get_contents() with false as the failure; a seam so a test can make a read fail. */
    protected function readChecked(string $path): string|false
    {
        return @file_get_contents($path);
    }

    private function readJournal(string $root): ?array
    {
        $path = $root . self::JOURNAL;
        if (!is_file($path)) return null;
        $raw = $this->readChecked($path);
        // What was read is the journal only if it is all of it. On Windows a file another handle holds under a lock
        // opens and reads as nothing, not as a failure: taken as read, that was "an unreadable journal", and the app
        // was closed until an operator came, for a lock that passes. A read shorter than the file is a read that failed.
        if ($raw !== false) {
            clearstatcache(true, $path);
            $size = @filesize($path);
            if ($size !== false && strlen($raw) < $size) $raw = false;
        }
        if ($raw === false) {
            // A read that failed says nothing about the journal's content. Gone since the check (an
            // update retired it while describe(), which holds no lock, was reading): no journal.
            // Still there: busy, try again — never recovery for what may be a passing error.
            clearstatcache(true, $path);
            if (!is_file($path)) return null;
            throw new RuntimeException('The app is being updated. Try again shortly.', 409);
        }
        $journal = json_decode($raw, true);
        // A journal that reads but does not decode is still an unfinished update: nothing may run until an operator looks.
        if (!is_array($journal) || !is_string($journal['phase'] ?? null) || !is_string($journal['operation'] ?? null)) return ['operation' => 'unreadable', 'phase' => 'recovery', 'problems' => ['the install journal could not be read'], 'reason' => 'an unfinished update left an unreadable journal', 'staging' => '', 'previous' => null, 'snapshot' => null, 'configBackup' => null, 'projectBackup' => null, 'hadConfig' => true, 'hadDatabase' => true, 'firstInstall' => false];
        return $journal;
    }

    private function writeJournal(string $root, array $journal): void
    {
        $this->writeExact($root . self::JOURNAL, json_encode($journal, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), 0600);
    }

    private function clearJournal(string $root): void
    {
        $path = $root . self::JOURNAL;
        if (is_file($path) && !unlink($path)) throw new RuntimeException('Could not retire the install journal');
    }

    /** Move the update to its next phase, durably, before the phase's work begins. */
    private function advance(string $root, array &$journal, string $phase): void
    {
        $journal['phase'] = $phase;
        $this->writeJournal($root, $journal);
        $this->afterPhase($root, $phase);
    }

    /** A seam for termination tests: called once the named phase is durable. */
    protected function afterPhase(string $root, string $phase): void {}

    /**
     * A seam for termination tests: called inside a phase once one of its steps has changed the
     * disk and before the next phase is durable — `config-created` (a first install's
     * config.json, phase staged), `backups-written` (the configuration and project backups, phase
     * staged), `snapshot-taken` (VACUUM INTO, before its health check, phase config-changed),
     * `project-written` (the new project.json, phase migrated).
     */
    protected function afterStep(string $root, string $step): void {}

    /**
     * Settle whatever a terminated update left behind. Caller holds the exclusive lock.
     * A journal that reached metadata-promoted describes a complete new generation and is rolled
     * forward; any earlier phase is rolled back to the previous generation. A journal in phase
     * recovery — left so, undecodable, or because this rollback could not complete — IS recovery
     * required: the marker is written again if an operator removed it without finishing (or it
     * could not be written), and this throws either way. Nothing runs, overwrites the journal or
     * retires the inputs it names until the journal itself is gone.
     */
    private function resolveJournal(string $root): void
    {
        $journal = $this->readJournal($root);
        if ($journal === null) {
            foreach (glob($root . '/staging-*', GLOB_ONLYDIR) ?: [] as $orphan) {
                try { $this->removeStagedSource($root, $orphan); } catch (\Throwable $e) { error_log('Native source cleanup: ' . $e->getMessage()); }
            }
            return;
        }
        if ($journal['phase'] === 'metadata-promoted') $this->rollForward($root, $journal);
        elseif ($journal['phase'] !== 'recovery') $this->rollBack($root, $journal, 'the previous update was interrupted at phase ' . $journal['phase']);
        $marker = $root . '/private/recovery-required';
        if ($journal['phase'] === 'recovery' && !is_file($marker)) {
            try { $this->writeExact($marker, $this->recoveryMessage($journal), 0600); } catch (\Throwable $e) { error_log('Native recovery marker: ' . $e->getMessage()); }
        }
        if ($journal['phase'] === 'recovery' || is_file($marker)) throw new RuntimeException('The app needs operator recovery: ' . $this->withoutPaths($root, is_file($marker) ? trim((string) file_get_contents($marker)) : $this->recoveryMessage($journal)));
    }

    /**
     * $text with this installation's absolute location (and app storage's) replaced by a relative
     * label. The recovery refusal reaches the app's owner, and the reason it carries can be a live
     * install's exception naming a file by its full path (SQLite's VACUUM INTO does); a marker
     * written before this may hold one too. The journal, the marker and the log keep the full text
     * for the operator.
     */
    private function withoutPaths(string $root, string $text): string
    {
        $labels = [];
        foreach ([[$root, 'the installation'], [$this->storageRoot(), 'app storage']] as [$path, $label]) {
            foreach (array_filter([$path, realpath($path)]) as $location) {
                foreach ([$location, str_replace('\\', '/', $location), str_replace('/', '\\', $location)] as $spelling) {
                    $labels[$spelling . '/'] = $labels[$spelling . '\\'] = $label . '\'s ';
                    $labels[$spelling] = $label;
                }
            }
        }
        return str_ireplace(array_keys($labels), array_values($labels), $text);
    }

    /** What the recovery marker says about a journal in phase recovery. */
    private function recoveryMessage(array $journal): string
    {
        return 'An update could not be rolled back (' . (string) ($journal['reason'] ?? 'no reason was recorded') . '). Unfinished: ' . implode('; ', array_map('strval', (array) ($journal['problems'] ?? []))) . '. Inputs are kept under the installation\'s private/ folder and its staging/previous directories; see private/install.json.';
    }

    /** Delete each file the journal names that exists: the snapshot and the configuration and project backups. */
    private function retireBackups(string $root, array $journal): void
    {
        foreach (['snapshot', 'configBackup', 'projectBackup'] as $artifact) {
            if (is_string($journal[$artifact] ?? null) && is_file($root . '/private/' . $journal[$artifact])) unlink($root . '/private/' . $journal[$artifact]);
        }
    }

    /** The new generation is complete: retire what the rollback would have needed. Never throws. */
    private function rollForward(string $root, array $journal): void
    {
        // ── History hook 2 of 3 (NativeAppVersions): the install succeeded, so the version it
        // replaced is now kept. Never throws; a journal settled by a later process comes here too.
        NativeAppVersions::commit($root, (string) ($journal['operation'] ?? ''));
        try {
            $this->retireBackups($root, $journal);
            // Keep one previous source version — this update's — and discard older ones and every staging directory.
            $keep = is_string($journal['previous'] ?? null) ? $journal['previous'] : null;
            foreach (array_merge(glob($root . '/previous-*', GLOB_ONLYDIR) ?: [], glob($root . '/staging-*', GLOB_ONLYDIR) ?: []) as $directory) {
                if ($keep !== null && basename($directory) === $keep) continue;
                try { $this->removeStagedSource($root, $directory); } catch (\Throwable $e) { error_log('Native source cleanup: ' . $e->getMessage()); }
            }
            $this->clearJournal($root);
        } catch (\Throwable $error) {
            error_log('Native install journal could not be retired: ' . $error->getMessage());
        }
    }

    /**
     * Put the previous generation back: source, database, configuration, project metadata, in that
     * order, each step checked. What the filesystem says happened decides what to undo, so this
     * serves both an exception in a live install and a journal left by a terminated one. When any
     * step cannot be completed $journal moves to phase `recovery` — on disk and in the recovery
     * marker (naming the problems) when those writes succeed, in the caller's $journal regardless —
     * and every input the operator needs (staging, previous source, snapshot, configuration and
     * project backups) is retained. Never throws.
     */
    private function rollBack(string $root, array &$journal, string $reason): void
    {
        // ── History hook 3 of 3 (NativeAppVersions): the install did not happen, so neither did
        // its record of the version it would have replaced. Never throws.
        NativeAppVersions::discard($root, (string) ($journal['operation'] ?? ''));
        $problems = [];
        $phase = (string) $journal['phase'];
        $staging = $root . '/' . $journal['staging'];
        $previous = is_string($journal['previous'] ?? null) ? $root . '/' . $journal['previous'] : null;
        $database = $root . '/private/data/application.sqlite';
        $sourceTouched = in_array($phase, ['activating', 'source-activated', 'migrated'], true);
        if ($sourceTouched) {
            // The new source is in app/ exactly when staging/ is gone; the old one is in previous/ exactly when it was moved.
            if (is_dir($root . '/app') && !is_dir($staging) && !$this->renameChecked($root . '/app', $staging)) $problems[] = 'move the new source aside';
            if ($previous !== null) {
                if (is_dir($root . '/app')) { if (is_dir($previous)) $problems[] = 'the new source is still active'; }
                elseif (!is_dir($previous)) $problems[] = 'the previous source is missing';
                elseif (!$this->renameChecked($previous, $root . '/app')) $problems[] = 'restore the previous source';
            }
        }
        if (in_array($phase, ['source-activated', 'migrated'], true)) {
            // Migrations may have run: the database goes back to the verified pre-install snapshot,
            // or, for a first install, away.
            if (!empty($journal['hadDatabase'])) {
                $snapshot = is_string($journal['snapshot'] ?? null) ? $root . '/private/' . $journal['snapshot'] : null;
                if ($snapshot === null || !is_file($snapshot)) $problems[] = 'the pre-install database snapshot is missing';
                else {
                    try {
                        $this->restoreDatabaseWithRetry($snapshot, $database);
                    } catch (\Throwable $error) { $problems[] = 'restore the database: ' . $error->getMessage(); }
                }
            } else {
                foreach (['', '-wal', '-shm'] as $suffix) if (is_file($database . $suffix) && !unlink($database . $suffix)) $problems[] = 'remove the first install\'s database';
            }
        }
        $configPath = $root . '/private/config.json';
        if (empty($journal['hadConfig'])) {
            // A first install creates config.json while still staged: it goes in every phase.
            if (is_file($configPath) && !unlink($configPath)) $problems[] = 'remove the first install\'s configuration';
        } elseif ($phase !== 'staged') {
            $backup = is_string($journal['configBackup'] ?? null) ? $root . '/private/' . $journal['configBackup'] : null;
            if ($backup === null || !is_file($backup)) $problems[] = 'the configuration backup is missing';
            else {
                try { $this->writeHostConfig($configPath, (string) file_get_contents($backup)); }
                catch (\Throwable $error) { $problems[] = 'restore the configuration: ' . $error->getMessage(); }
            }
        }
        if ($phase === 'migrated') {
            // project.json is replaced in this phase. It is written whole or not at all, so it names
            // either the old version (nothing to undo — also how a journal from before project
            // backups existed settles) or the new one, which goes: removed for a first install,
            // otherwise replaced by the exact bytes kept before the update changed anything.
            $projectPath = $root . '/project.json';
            $installed = empty($journal['firstInstall']) && is_file($projectPath) ? json_decode((string) file_get_contents($projectPath), true) : null;
            if (!empty($journal['firstInstall'])) {
                if (is_file($projectPath) && !unlink($projectPath)) $problems[] = 'remove the first install\'s project metadata';
            } elseif ((int) ($installed['version'] ?? -1) !== (int) ($journal['oldVersion'] ?? 0)) {
                $backup = is_string($journal['projectBackup'] ?? null) ? $root . '/private/' . $journal['projectBackup'] : null;
                if ($backup === null || !is_file($backup)) $problems[] = 'the project metadata backup is missing';
                else {
                    try { $this->writeExact($projectPath, (string) file_get_contents($backup), 0600); }
                    catch (\Throwable $error) { $problems[] = 'restore the project metadata: ' . $error->getMessage(); }
                }
            }
        }
        if ($problems) {
            $journal['phase'] = 'recovery';
            $journal['problems'] = $problems;
            $journal['reason'] = $reason;
            $message = $this->recoveryMessage($journal);
            try { $this->writeJournal($root, $journal); } catch (\Throwable $e) { error_log('Native install journal: ' . $e->getMessage()); }
            try { $this->writeExact($root . '/private/recovery-required', $message, 0600); } catch (\Throwable $e) { error_log('Native recovery marker: ' . $e->getMessage()); }
            error_log('Native app recovery required: ' . $message);
            return;
        }
        // Everything is back: retire the update's inputs and the journal.
        try {
            if (is_dir($staging)) $this->removeStagedSource($root, $staging);
            $this->retireBackups($root, $journal);
            $this->clearJournal($root);
        } catch (\Throwable $error) {
            error_log('Native install rollback cleanup: ' . $error->getMessage());
        }
    }

    /**
     * Restore the database for a rollback, waiting out another connection's lock. SQLite reports
     * BUSY (5) or LOCKED (6) while an editor, a backup tool or a worker holds the live file, and
     * that usually passes, so it is retried: at most RESTORE_ATTEMPTS attempts inside
     * RESTORE_BUDGET_MS in all, each on fresh handles with a busy timeout that fits what is left of
     * the budget. Every other failure (a damaged or empty snapshot, a read-only or missing
     * database, a failed health check) ends at once, since another attempt cannot change it. A
     * lock that outlasts the budget is thrown with the SQLite code, for the caller to record as a
     * problem: the journal goes to recovery and the snapshot stays.
     */
    protected function restoreDatabaseWithRetry(string $snapshot, string $database): void
    {
        $started = hrtime(true);
        for ($attempt = 1; ; $attempt++) {
            $left = self::RESTORE_BUDGET_MS - (int) ((hrtime(true) - $started) / 1_000_000);
            try {
                $this->restoreDatabaseSnapshot($snapshot, $database, max(100, min(self::RESTORE_BUSY_MS, $left)));
                return;
            } catch (\Throwable $error) {
                if (!self::isTransientSqliteError((int) $error->getCode())) throw $error;
                $elapsed = (int) ((hrtime(true) - $started) / 1_000_000);
                if ($attempt >= self::RESTORE_ATTEMPTS || $elapsed + self::RESTORE_PAUSE_MS + 250 > self::RESTORE_BUDGET_MS) {
                    throw new RuntimeException($error->getMessage() . '. It stayed locked for ' . number_format($elapsed / 1000, 1) . ' s over ' . $attempt . ' attempt' . ($attempt === 1 ? '' : 's') . '. The snapshot is kept: stop whatever has the app database open, then restore the snapshot as docs/NATIVE_ROLLBACK_SAFETY.md describes', (int) $error->getCode(), $error);
                }
                usleep(self::RESTORE_PAUSE_MS * 1000);
            }
        }
    }

    /**
     * One attempt to restore into the existing SQLite file under SQLite's own write transaction.
     * The caller holds the exclusive management lock. Retained WAL readers may finish their old
     * snapshot; competing writers (and rollback-journal readers) make it fail, within $busyMs of
     * lock waiting. Never checkpoint/unlink sidecars or overwrite/rename the live file outside
     * SQLite: a checkpoint is not an exclusion lock, and even an idle connection may retain its
     * handles. The recovery snapshot remains untouched until the entire rollback has succeeded.
     * Any failure is a RuntimeException that says which file it concerns (the snapshot or the live
     * database, whether it could not be opened or the restore failed) and, once the backup has
     * started, carries SQLite's code.
     */
    protected function restoreDatabaseSnapshot(string $snapshot, string $database, int $busyMs = self::RESTORE_BUSY_MS): void
    {
        if (!class_exists(\SQLite3::class)) throw new RuntimeException('The sqlite3 PHP extension is required to restore the database from its snapshot');
        $this->assertSnapshotHealthy($snapshot, $busyMs);
        try { $source = new \SQLite3($snapshot, SQLITE3_OPEN_READONLY); }
        catch (\Throwable $e) { throw new RuntimeException('The snapshot could not be opened: ' . $e->getMessage(), 0, $e); }
        try {
            $source->enableExceptions(true);
            $source->busyTimeout($busyMs);
            // Do not CREATE a new file beside orphan sidecars or an unlinked retained handle.
            try { $destination = new \SQLite3($database, SQLITE3_OPEN_READWRITE); }
            catch (\Throwable $e) { throw new RuntimeException('The live database could not be opened: ' . $e->getMessage(), 0, $e); }
            try {
                try {
                    $destination->enableExceptions(true);
                    $destination->busyTimeout($busyMs);
                    $destination->exec('PRAGMA synchronous=FULL');
                    $restored = $this->backupDatabaseChecked($source, $destination);
                    // PHP can report true when backup_init failed: it reads the source error even
                    // though SQLite records initialization failures on the destination. Read both
                    // errors immediately, before any health query can reset them.
                    $sourceError = $source->lastErrorCode();
                    $destinationError = $destination->lastErrorCode();
                    if (!$restored || $sourceError !== 0 || $destinationError !== 0) {
                        throw new RuntimeException('SQLite did not report the restore as complete');
                    }
                    if ($destination->querySingle('PRAGMA quick_check') !== 'ok') throw new RuntimeException('The restored database failed its health check');
                } catch (\Throwable $failure) {
                    throw $this->databaseRestoreFailure($failure, $source, $destination);
                }
            } finally { $destination->close(); }
        } finally { $source->close(); }
    }

    /**
     * The failure of a restore attempt, as the live database's: SQLite records a failed backup on
     * the destination handle (PHP's message says "source database is busy" for a busy
     * destination, and "not an error" for a read-only one), so its code and its own message are
     * what is read. Called before the handles are closed, which discards both.
     */
    private function databaseRestoreFailure(\Throwable $cause, \SQLite3 $source, \SQLite3 $destination): RuntimeException
    {
        $code = $destination->lastErrorCode();
        $message = $destination->lastErrorMsg();
        if ($code === 0) { $code = $source->lastErrorCode(); $message = $source->lastErrorMsg(); }
        $detail = $code !== 0 ? $message . ' (SQLite error ' . $code . ')' : $cause->getMessage();
        return new RuntimeException('The live database could not be restored: ' . $detail, $code, $cause);
    }

    /** SQLite's atomic copy, with a seam for rollback fault injection. */
    protected function backupDatabaseChecked(\SQLite3 $source, \SQLite3 $destination): bool
    {
        return $source->backup($destination);
    }

    /**
     * The files a member's frame receives: never the private server tree, never schema. Defined
     * here, beside the project, because two things must agree about it — the runtime GET's response
     * and the languages the engine decision is clamped on. A `.py` under `server/` is not the app's
     * client logic and must not make a member's frame look like a Python app.
     *
     * @return array<string, string>
     */
    public static function clientFiles(array $project): array
    {
        $files = is_array($project['files'] ?? null) ? $project['files'] : [];
        // A container's backend need not live under server/, backend/ or private/: its manifest
        // says where it is, and what it names is as private as those folders are.
        $declared = self::manifestPrivatePaths(is_string($files['manifest.json'] ?? null) ? json_decode($files['manifest.json']) : null);
        // What the app's own `.htaccess` files deny. SoftN's hosts answer 403 for such a file; here
        // a page is handed its files rather than asking for them, so one that is denied is not handed over.
        $rules = self::htaccessRules($files);
        $publicPath = static function ($path) use ($declared, $rules): bool {
            if (!is_string($path)) return true;
            if (preg_match('~^(?:__softn_generated__/)?(?:server|backend|private)/|\.(?:sql|php|phtml|rs)$|(?:^|/)Cargo\.toml$~i', $path)) return false;
            $name = strtolower(ltrim(str_replace('\\', '/', $path), '/'));
            // The manifest is the frame's own, sent with its private parts taken out below.
            if ($name === 'manifest.json') return true;
            // The rules themselves are the host's to read, and say what their author keeps private.
            if (preg_match('~(?:^|/)\.htaccess$~', $name)) return false;
            if ($rules !== [] && self::htaccessDeniedBy($rules, $path)) return false;
            if (isset($declared['exact'][$name])) return false;
            if ($declared['root'] !== '' && str_starts_with($name, $declared['root'])) return false;
            // Beside a backend, SoftN keeps these folders and seed names for it, and no page of
            // an app that runs there is ever served one.
            if ($declared['backend'] && preg_match('~^(?:__softn_generated__/)?(?:db|database|migrations)/|(?:^|/)(?:database\.)?seed\.json$~', $name)) return false;
            return true;
        };
        $client = array_filter($files, $publicPath, ARRAY_FILTER_USE_KEY);
        $manifest = is_string($client['manifest.json'] ?? null) ? json_decode($client['manifest.json']) : null;
        if (is_object($manifest)) {
            $changed = property_exists($manifest, 'server') || property_exists($manifest, 'backend') || property_exists($manifest, 'databases') || ($manifest->engine ?? null) === 2;
            // The runtime and public directory remove engine preferences (the host owns
            // that choice). Preserve SoftN's format declaration under its canonical alias.
            if (($manifest->engine ?? null) === 2) $manifest->container = true;
            unset($manifest->server, $manifest->databases);
            if (is_object($manifest->backend ?? null)) {
                // Keep only minimal routing metadata for @softn/container so fetch('/api/...')
                // dispatches over FormLogic's authenticated MessagePort without leaking backend entry paths.
                $publicBackend = new \stdClass();
                if (is_string($manifest->backend->runtime ?? null)) $publicBackend->runtime = $manifest->backend->runtime;
                elseif (is_string($manifest->backend->engine ?? null)) $publicBackend->runtime = $manifest->backend->engine;
                if (is_string($manifest->backend->mode ?? null)) $publicBackend->mode = $manifest->backend->mode;
                if (is_array($manifest->backend->routes ?? null)) $publicBackend->routes = array_values(array_filter($manifest->backend->routes, 'is_string'));
                if (is_array($manifest->backend->interceptOrigins ?? null)) $publicBackend->interceptOrigins = array_values(array_filter($manifest->backend->interceptOrigins, 'is_string'));
                $manifest->backend = $publicBackend;
            }
            if (is_object($manifest->files ?? null)) {
                if (property_exists($manifest->files, 'server')) { unset($manifest->files->server); $changed = true; }
                foreach ($manifest->files as $group => $paths) {
                    if (!is_array($paths)) continue;
                    $public = array_values(array_filter($paths, $publicPath));
                    if ($public !== $paths) { $manifest->files->{$group} = $public; $changed = true; }
                }
            }
            if ($changed) $client['manifest.json'] = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
        return $client;
    }

    /**
     * What a manifest itself names as private, by SoftN's own rule (@softn/container's archive:
     * isManifestPrivatePath and isBackendPrivatePath): the container backend's entry wherever it
     * is kept, everything under backend.root, and each database's file and seeds. Names are held
     * as SoftN compares them — lower case, forward slashes, no leading slash — and `root` ends in
     * a slash, so it is a folder and never a name that merely begins the same way.
     *
     * A backend that declares no root is taken to live in the folder its entry is kept in, as
     * SoftN's own host takes it (softn-host-rust, where a static file is refused): what sits
     * beside `api/handler.js` (`api/lib/keys.js`) is the backend's too, and no page is sent it.
     * By that host's exceptions the entry alone stays private when hiding its folder would hide
     * the app: an entry at the top of the project, one kept in the manifest's `frontendRoot`, or
     * one in a folder named for what a page loads (ENTRY_FOLDERS_OF_THE_PAGE). An app that keeps
     * page files beside its entry says where its backend really is with `backend.root`.
     *
     * @return array{exact: array<string, true>, root: string, backend: bool}
     */
    private static function manifestPrivatePaths(mixed $manifest): array
    {
        $private = ['exact' => [], 'root' => '', 'backend' => false];
        if (!is_object($manifest)) return $private;
        $name = static fn (string $path): string => strtolower(ltrim(str_replace('\\', '/', $path), '/'));
        $backend = $manifest->backend ?? null;
        if (is_object($backend)) {
            $private['backend'] = true;
            foreach ([$backend->entry ?? null, $backend->entrypoint ?? null] as $entry) {
                if (is_string($entry) && $name($entry) !== '') $private['exact'][$name($entry)] = true;
            }
            $root = is_string($backend->root ?? null) ? trim($name($backend->root), '/') : '';
            if ($root === '') {
                // The entry the backend is started from. `entrypoint` is the name this host once
                // took for it (validateProject refuses it now): a project installed with it keeps
                // its backend out of the page all the same.
                $entry = $backend->entry ?? $backend->entrypoint ?? null;
                $entry = is_string($entry) ? $name($entry) : '';
                $folder = str_contains($entry, '/') ? substr($entry, 0, (int) strrpos($entry, '/')) : '';
                $frontend = is_string($manifest->frontendRoot ?? null) ? trim($name($manifest->frontendRoot), '/') : '';
                if ($folder !== '' && $folder !== $frontend && !in_array($folder, self::ENTRY_FOLDERS_OF_THE_PAGE, true)) $root = $folder;
            }
            if ($root !== '') $private['root'] = $root . '/';
        }
        foreach (is_array($manifest->databases ?? null) ? $manifest->databases : [] as $database) {
            if (!is_object($database)) continue;
            foreach ([$database->file ?? null, $database->seedSql ?? null, $database->seedJson ?? null] as $path) {
                if (!is_string($path) || $name($path) === '') continue;
                // SQLite's own companions of a database file are that database too.
                foreach (['', '-wal', '-shm', '-journal'] as $suffix) $private['exact'][$name($path) . $suffix] = true;
            }
        }
        return $private;
    }

    /**
     * What a project's `.htaccess` files deny, by the folder each is kept in ('' for the project's
     * own). Read by the rule SoftN's hosts read one for access (softn-host-rust's parse_htaccess,
     * softn-host-php's isDeniedByHtaccess): `Require all denied` or `Deny from all` written for the
     * folder denies everything under it; written inside `<Files name>`, `<Files ~ regex>` or
     * `<FilesMatch regex>`, it denies the files so named, there and below. As on those hosts a deny
     * is never lifted by a later `granted`, a section whose condition is not evaluated (`<Limit>`,
     * `<LimitExcept>`, `<If>` and its `<ElseIf>`/`<Else>`) is skipped, `<IfModule>` and the like
     * apply as written, and a pattern that cannot be read denies nothing. Rewrites and redirects
     * are the runner's, and are not read here.
     *
     * @param array<array-key, mixed> $files
     * @return array<string, array{all: bool, names: list<string>}>
     */
    private static function htaccessRules(array $files): array
    {
        $rules = [];
        foreach ($files as $path => $text) {
            if (!is_string($path) || !is_string($text) || preg_match(self::HTACCESS_PATH, $path) !== 1) continue;
            $denials = ['all' => false, 'names' => []];
            // The <Files>/<FilesMatch> block being read: [its pattern, or null when it cannot be read; whether it denies].
            $block = null;
            $unevaluated = 0;
            foreach (preg_split('/\r?\n/', $text) ?: [] as $raw) {
                $line = trim($raw);
                if ($line === '' || $line[0] === '#') continue;
                if (preg_match('~^<(/?)([A-Za-z]+)(.*)$~s', $line, $tag) === 1) {
                    $section = strtolower($tag[2]);
                    $args = trim($tag[3]);
                    if (str_ends_with($args, '>')) $args = trim(substr($args, 0, -1));
                    if (in_array($section, ['limit', 'limitexcept', 'if', 'elseif', 'else'], true)) {
                        $unevaluated = $tag[1] === '/' ? max(0, $unevaluated - 1) : $unevaluated + 1;
                    } elseif ($unevaluated === 0 && ($section === 'files' || $section === 'filesmatch')) {
                        if ($tag[1] !== '/') {
                            $block = [self::htaccessNamePattern($section, $args), false];
                        } else {
                            if ($block !== null && $block[1] && $block[0] !== null) $denials['names'][] = $block[0];
                            $block = null;
                        }
                    }
                    continue;
                }
                if ($unevaluated > 0 || preg_match('/^(?:Require\s+all\s+denied|Deny\s+from\s+all)\b/i', $line) !== 1) continue;
                if ($block === null) $denials['all'] = true;
                else $block[1] = true;
            }
            $rules[$path === '.htaccess' ? '' : substr($path, 0, -strlen('/.htaccess'))] = $denials;
        }
        return $rules;
    }

    /**
     * The pattern a `<Files>` or `<FilesMatch>` header names files by, for preg_match against a
     * file's own name: `<Files name>` takes a wildcard name, `<FilesMatch regex>` and
     * `<Files ~ regex>` a regular expression. Without regard to case, as SoftN's hosts match one.
     * Null for one that cannot be read (too long, or not a pattern), which then denies nothing.
     */
    private static function htaccessNamePattern(string $section, string $args): ?string
    {
        $tilde = $section === 'files' && preg_match('/^~\s/', $args) === 1;
        $pattern = trim(trim($tilde ? substr($args, 1) : $args), "\"'");
        // \x01 delimits the pattern: nothing an author writes in one, where any printable mark might be.
        if ($pattern === '' || strlen($pattern) > 256 || str_contains($pattern, "\x01")) return null;
        if ($section === 'files' && !$tilde) {
            return "\x01^" . str_replace(['\\*', '\\?'], ['.*', '.'], preg_quote($pattern)) . "$\x01iD";
        }
        $compiled = "\x01" . $pattern . "\x01i";
        return @preg_match($compiled, '') === false ? null : $compiled;
    }

    /**
     * A path's folders and its name, as the runner reads an address for a file of the bundle (its
     * normalizeVfsKey): either slash, no empty or `.` part, and `..` taking the part before it.
     *
     * @return list<string>
     */
    private static function pathSegments(string $path): array
    {
        $segments = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
            if ($segment === '' || $segment === '.') continue;
            if ($segment === '..') array_pop($segments);
            else $segments[] = $segment;
        }
        return $segments;
    }

    /**
     * Whether the rules (htaccessRules) deny the file or the address at $path: those of the
     * project's own folder and of every folder on the way to it.
     *
     * @param array<string, array{all: bool, names: list<string>}> $rules
     */
    private static function htaccessDeniedBy(array $rules, string $path): bool
    {
        $segments = self::pathSegments($path);
        if ($segments === []) return false;
        $name = $segments[count($segments) - 1];
        $folder = '';
        foreach ($segments as $segment) {
            $rule = $rules[$folder] ?? null;
            if ($rule !== null) {
                if ($rule['all']) return true;
                foreach ($rule['names'] as $pattern) {
                    if (@preg_match($pattern, $name) === 1) return true;
                }
            }
            $folder = $folder === '' ? $segment : $folder . '/' . $segment;
        }
        return false;
    }

    /**
     * The answer to a request for a PHP container backend that the app's `.htaccess` refuses, as
     * the runner words its own refusal, or null when nothing refuses it. The runner this host is
     * given reads the same files and refuses a script a `<Files>` block denies by the name asked
     * for; up to SoftN v0.0.52 it does not read a deny written for a whole folder, nor look again
     * at the script a name without its ending resolves to (`/install` for `install.php`). Both
     * are asked here first, so `includes/.htaccess` saying `Require all denied` keeps
     * `includes/config.php` from being run by its address whichever runner is installed. Only
     * PHP runs a script by its address: every other backend answers all of its routes itself.
     *
     * @param array<string, mixed> $project
     * @param array<string, mixed> $request
     * @return array{status: int, headers: list<array{0: string, 1: string}>, bodyBase64: string}|null
     */
    private static function refusedByHtaccess(array $project, array $request): ?array
    {
        $files = is_array($project['files'] ?? null) ? $project['files'] : [];
        $manifest = is_string($files['manifest.json'] ?? null) ? json_decode($files['manifest.json'], true) : null;
        $backend = is_array($manifest) && is_array($manifest['backend'] ?? null) ? $manifest['backend'] : [];
        if (strtolower(trim((string) ($backend['runtime'] ?? $backend['engine'] ?? ''))) !== 'php') return null;
        $rules = self::htaccessRules($files);
        $path = implode('/', self::pathSegments(is_string($request['path'] ?? null) ? $request['path'] : ''));
        if ($rules === [] || $path === '') return null;
        if (!self::htaccessDeniedBy($rules, $path) && !(isset($files[$path . '.php']) && self::htaccessDeniedBy($rules, $path . '.php'))) return null;
        return ['status' => 403, 'headers' => [['Content-Type', 'application/json; charset=utf-8']], 'bodyBase64' => base64_encode('{"error":"Forbidden.","code":"forbidden"}')];
    }

    /**
     * What the installed project's client logic is written in, by the one rule
     * ({@see RuntimeEngineService::languagesOf}) applied to those same names. Read without the
     * management lock, like entry(): every caller is deciding an engine, not serving source, and
     * the locked read that serves a request answers for itself. Never throws — an absent or
     * unreadable project is not a Python app.
     *
     * @return list<string>
     */
    public function clientLanguages(string $appId): array
    {
        try { $project = $this->summary($appId); }
        catch (\Throwable) { $project = null; }
        return RuntimeEngineService::languagesOf(self::clientFiles($project ?? []));
    }

    /** Source inspection requires owner authorization at the controller. Keys and database contents are never included. */
    public function get(string $appId): ?array
    {
        $project = $this->readInstalledProject($appId);
        return $project === null ? null : self::portableProject($project);
    }

    /** History identifies older installations by the digest of their original, complete source. */
    private function readInstalledProject(string $appId): ?array
    {
        $file = $this->root($appId) . '/project.json';
        if (!is_file($file)) return null;
        // The whole project, media and all, and usually sent on or copied after: room for it first.
        self::raiseMemoryFor((int) @filesize($file));
        return json_decode(file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
    }

    /**
     * The installed project, read the way every other entry point reads it (FL-S04): under the
     * shared management lock, after an update a terminated process left unfinished is settled.
     * get() alone can serve a project.json the journal is about to roll back. Null when nothing
     * is installed; busy (409) and recovery required throw as they do for a request.
     */
    public function project(string $appId): ?array
    {
        try { [, $lock, $project] = $this->openShared($appId); }
        catch (RuntimeException $missing) { if ($missing->getCode() === 404) return null; throw $missing; }
        flock($lock, LOCK_UN); fclose($lock);
        return $project;
    }

    /**
     * What a page needs to run the installed app, read as project() reads (FL-S04), without its
     * media: the project's source, version, access and home, and its media pack (the file, its
     * SHA-256, size and file count). Both are made from project.json the first time it is opened
     * and read from then on, so an opening does not decode every picture and sound in the project:
     * a game's runs to tens of megabytes, and PHP held several copies of it per request.
     *
     * With `$openMedia`, the media pack is also opened for reading (`media.stream`), for the caller to send and close.
     *
     * @return array{project: array<string, mixed>, media: array{file: string, sha256: string, size: int, count: int, stream?: resource}}|null
     */
    public function runtimeProject(string $appId, bool $openMedia = false): ?array
    {
        try { [$root, $lock] = $this->openShared($appId, null, false); }
        catch (RuntimeException $missing) { if ($missing->getCode() === 404) return null; throw $missing; }
        if ($lock === null) return null;
        try {
            $runtime = $this->runtimeCache($root);
            $runtime['project'] = self::portableProject($runtime['project']);
            // Opened while the lock is held: an update cannot replace or remove this pack before it is
            // being read, and what is read is the pack the project it was admitted for names.
            if ($openMedia) {
                $stream = @fopen($runtime['media']['file'], 'rb');
                if ($stream === false) throw new RuntimeException('The app\'s media could not be read');
                $runtime['media']['stream'] = $stream;
            }
            return $runtime;
        }
        finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    /**
     * The installed project as its owner's page reads it (GET …/native?media=refs): its source and
     * settings, and in place of each media file's base64 what names it, `{kept, size}`: the SHA-256 of
     * its bytes and how many there are. The page shows media by name and size, and reads a file's
     * bytes only to download the app or open it in an editor (ownerMediaFile). It was sent every
     * file in base64 on every visit: a game's tens of megabytes, for a list of names. Read as
     * runtimeProject() reads, from the runtime cache. Null when nothing is installed.
     *
     * @return array<string, mixed>|null
     */
    public function ownerProject(string $appId): ?array
    {
        try { [$root, $lock] = $this->openShared($appId, null, false); }
        catch (RuntimeException $missing) { if ($missing->getCode() === 404) return null; throw $missing; }
        if ($lock === null) return null;
        try {
            $runtime = $this->runtimeCache($root);
            return self::portableProject($runtime['project']) + ['assets' => (object) $runtime['kept']];
        }
        finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    /** Whether a project names any media file rather than sending it (withKeptMedia has something to do). */
    public static function namesKeptMedia(array $project): bool
    {
        foreach (is_array($project['assets'] ?? null) ? $project['assets'] : [] as $value) if (is_array($value)) return true;
        return false;
    }

    /**
     * A project its owner's page sends with media it left as they were: `{kept: <SHA-256>}` in place
     * of a file's base64, as ownerProject() named it. Each is given its bytes back, found by that
     * SHA-256 under the lock: in the project installed at `$expectedVersion` (the file of that name, or
     * another with the same bytes: a file renamed), or else in the app's history (a draft made before
     * the app was changed elsewhere, whose files the version installed since no longer has). A file
     * neither has is refused by name, and a project that is no longer at that version is refused as
     * install() refuses it (409). The cheap checks come first: how many files, their names, and what
     * the project would hold (a few names can stand for one large file many times over, which a body
     * of base64 never could), before project.json is read or a file decoded. Files sent as base64
     * are left as they came, and a project that names none is returned untouched, unread.
     *
     * Also returned: what names each media file of the project returned, for an answer that sends
     * names rather than bytes (mediaRefs). Null where none was named.
     *
     * @return array{0: array<string, mixed>, 1: array<string, array{kept: string, size: int}>|null}
     */
    public function withKeptMedia(string $appId, array $project, int $expectedVersion): array
    {
        $assets = $project['assets'] ?? null;
        if (!is_array($assets)) return [$project, null];
        $wanted = [];
        $manifestJson = is_string($project['files']['manifest.json'] ?? null) ? json_decode($project['files']['manifest.json'], true) : null;
        $manifestArr = is_array($manifestJson) ? $manifestJson : null;
        foreach ($assets as $path => $value) {
            if (!is_array($value)) continue;
            $plain = is_string($path) && preg_match('~^[\w./@+\~-]{1,240}$~', $path) === 1;
            if (!is_string($path) || !is_string($value['kept'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $value['kept']) !== 1) throw new InvalidArgumentException('The content of ' . ($plain ? $path : 'a media file') . ' is neither base64 nor a file this app already has.');
            // Held to validateProject's rules for a name now, before anything is read for it.
            if (!(preg_match(self::MEDIA_PATH, $path) && !str_contains($path, '..')) && !self::isSitePath($path) && !self::isExtensionRuntimeAsset($path, $manifestArr)) throw new InvalidArgumentException($plain ? "Invalid media file: {$path}" : 'Invalid media file');
            $wanted[$path] = $value['kept'];
        }
        if ($wanted === []) return [$project, null];
        if (count($assets) > self::MAX_MEDIA_FILES) throw new InvalidArgumentException('Include at most ' . self::MAX_MEDIA_FILES . ' media files');
        // Nothing installed: nothing was kept, and the page saw a project that has since gone.
        try { [$root, $lock] = $this->openShared($appId, null, false); }
        catch (RuntimeException $missing) { if ($missing->getCode() === 404) throw new RuntimeException('The project changed. Reload before importing.', 409); throw $missing; }
        if ($lock === null) throw new RuntimeException('The project changed. Reload before importing.', 409);
        try {
            $runtime = $this->runtimeCache($root);
            if ((int) ($runtime['project']['version'] ?? 0) !== $expectedVersion) throw new RuntimeException('The project changed. Reload before importing.', 409);
            $byHash = [];
            foreach ($runtime['kept'] as $path => $ref) $byHash[$ref['kept']] ??= $path;
            // Where each file's bytes are, and what the project would hold, before any is read.
            $total = 0;
            foreach ($assets as $value) if (is_string($value)) $total += self::decodedLength($value) ?? 0;
            $from = [];
            $known = [];
            foreach ($wanted as $path => $hash) {
                $installedPath = ($runtime['kept'][$path]['kept'] ?? null) === $hash ? $path : ($byHash[$hash] ?? null);
                $size = $installedPath !== null ? $runtime['kept'][$installedPath]['size'] : NativeAppVersions::keptFileSize($root, $hash);
                if ($size === null) {
                    $shown = preg_match('~^[\w./@+\~-]{1,240}$~', $path) === 1 ? $path : 'A media file';
                    throw new InvalidArgumentException("{$shown} is no longer on the server as this page had it. Add the file again, or reload the page.");
                }
                $total += $size;
                if ($total > self::MAX_PROJECT_BYTES) throw new InvalidArgumentException('Native project exceeds ' . intdiv(self::MAX_PROJECT_BYTES, 1024 * 1024) . ' MB');
                $from[$path] = $installedPath;
                $known[$path] = ['kept' => $hash, 'size' => $size];
            }
            // Room for the project as it will be held, its media as base64, before any of it is read. get() asks for room
            // only where a file comes from the installed version, and by the installed project's size: a draft whose media
            // came from the history (the app changed elsewhere since) ran out of PHP's memory in install(), a bare 500.
            $held = (int) ceil($total * 4 / 3);
            if (!self::raiseMemoryFor($held)) throw new RuntimeException(self::memoryRefusal($held), 413);
            // The installed project's own text where it has the file (the same base64 is kept), else the history's bytes.
            $installed = array_filter($from, static fn (?string $at): bool => $at !== null) !== [] ? $this->get($appId) : null;
            foreach ($from as $path => $installedPath) {
                $encoded = $installedPath !== null ? ($installed['assets'][$installedPath] ?? null) : null;
                if (!is_string($encoded)) {
                    $bytes = NativeAppVersions::keptFile($root, $wanted[$path]);
                    if ($bytes === null) throw new InvalidArgumentException((preg_match('~^[\w./@+\~-]{1,240}$~', $path) === 1 ? $path : 'A media file') . ' is no longer on the server as this page had it. Add the file again, or reload the page.');
                    $encoded = base64_encode($bytes);
                }
                $project['assets'][$path] = $encoded;
            }
            return [$project, $known];
        }
        finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    /**
     * An installed project as ownerProject() sends it: each media file named by `{kept, size}` in place
     * of its base64. `$known` names files already read (withKeptMedia); every other is decoded once
     * for its SHA-256.
     *
     * @param array<string, array{kept: string, size: int}> $known
     * @return array<string, mixed>
     */
    public static function mediaRefs(array $project, array $known = []): array
    {
        $refs = [];
        foreach (is_array($project['assets'] ?? null) ? $project['assets'] : [] as $path => $encoded) {
            if (isset($known[$path])) { $refs[$path] = $known[$path]; continue; }
            $bytes = is_string($encoded) ? base64_decode($encoded, true) : false;
            if ($bytes === false) continue;
            $refs[$path] = ['kept' => hash('sha256', $bytes), 'size' => strlen($bytes)];
        }
        return ['assets' => (object) $refs] + $project;
    }

    /**
     * One media file, for its owner's page (a picture it shows): the bytes `$kept` names, the SHA-256
     * the page was given (ownerProject). They are found as a save finds them (withKeptMedia): the
     * installed file named `$path`, another of the project's files with those bytes (a file renamed
     * in a draft), or an earlier version's in the app's history; `$path` is only what the page calls
     * it. Each is checked against `$kept` as it is read, so a page is never given other bytes for it.
     * Where the page has them already (`$have`), or asks only how many there are (`$body` false),
     * nothing is read. The caller sends the stream and closes it. Null where nothing has those bytes.
     *
     * @return array{stream: resource, size: int, kept: string}|array{unchanged: true, size: int, kept: string}|array{size: int, kept: string}|null
     */
    public function ownerMediaFile(string $appId, string $path, string $kept, ?string $have = null, bool $body = true): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $kept) !== 1) return null;
        try { [$root, $lock] = $this->openShared($appId, null, false); }
        catch (RuntimeException $missing) { if ($missing->getCode() === 404) return null; throw $missing; }
        if ($lock === null) return null;
        try {
            $runtime = $this->runtimeCache($root);
            $from = ($runtime['kept'][$path]['kept'] ?? null) === $kept ? $path : null;
            if ($from === null) foreach ($runtime['kept'] as $other => $ref) if ($ref['kept'] === $kept) { $from = $other; break; }
            $size = $from !== null ? $runtime['kept'][$from]['size'] : NativeAppVersions::keptFileSize($root, $kept);
            if ($size === null) return null;
            if ($have !== null && hash_equals($kept, $have)) return ['unchanged' => true, 'size' => $size, 'kept' => $kept];
            if (!$body) return ['size' => $size, 'kept' => $kept];
            $pack = $packIndex = $project = null;
            try {
                $bytes = $from !== null ? $this->installedFile($appId, $root, $runtime, $from, $pack, $packIndex, $project) : NativeAppVersions::keptFile($root, $kept);
            } catch (\Throwable $unread) {
                error_log('Native app media file not read: ' . $unread->getMessage());
                return null;
            } finally { if (is_resource($pack)) fclose($pack); }
            if ($bytes === null) return null;
            $out = self::temporaryStream();
            if (fwrite($out, $bytes) !== strlen($bytes)) { fclose($out); return null; }
            rewind($out);
            return ['stream' => $out, 'size' => strlen($bytes), 'kept' => $kept];
        }
        finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    /** What the owner's page is told when the app's media cannot be read whole (ownerMediaPack). */
    public const MEDIA_UNREADABLE = 'The app\'s media could not be read. Try again in a moment.';

    /**
     * Every media file of the installed project in one pack, for its owner's page to download the
     * app or open it in an editor: one request, where a file at a time would be hundreds for a game.
     * Laid out as the runtime's media pack (MEDIA_PACK_MAGIC), a built site's files included, and
     * each file's entry in its index names its SHA-256 (`kept`): how the page finds the files it was
     * given names for (ownerProject). Made once for the project as it is (`owner-<key>.pack` in the
     * runtime cache, gone with it when the project changes), every file checked against its SHA-256
     * as it is written, and read from then on: a request costs a file opened, not the app's media
     * copied again. `etag` names the project; where it is `$have`, or only its size is asked
     * (`$body` false), nothing is made or read. The caller sends the stream and closes it. Throws
     * MEDIA_UNREADABLE (503) where a file cannot be read whole as the bytes it is named by.
     *
     * @return array{stream: resource, size: int, etag: string}|array{unchanged: true, etag: string}|array{size: int, etag: string}|null
     */
    public function ownerMediaPack(string $appId, ?string $have = null, bool $body = true): ?array
    {
        try { [$root, $lock] = $this->openShared($appId, null, false); }
        catch (RuntimeException $missing) { if ($missing->getCode() === 404) return null; throw $missing; }
        if ($lock === null) return null;
        try {
            $runtime = $this->runtimeCache($root);
            $key = (string) $this->runtimeKey($root);
            if ($have !== null && $key !== '' && hash_equals($key, $have)) return ['unchanged' => true, 'etag' => $key];
            [$head, $size] = self::ownerPackHead($runtime['kept']);
            if (!$body) return ['size' => $size, 'etag' => $key];
            $dir = $root . self::RUNTIME_CACHE;
            $file = $dir . '/owner-' . $key . '.pack';
            clearstatcache(true, $file);
            if (!is_file($file) || filesize($file) !== $size) {
                $building = @fopen($dir . '/build.lock', 'c');
                if ($building !== false) flock($building, LOCK_EX);
                try {
                    clearstatcache(true, $file);
                    if (!is_file($file) || filesize($file) !== $size) $this->buildOwnerPack($appId, $root, $runtime, $head, $file);
                } finally {
                    if ($building !== false) { flock($building, LOCK_UN); fclose($building); }
                }
            }
            // Opened while the lock is held, as the runtime's pack is: an update cannot replace it before it is being read.
            $stream = @fopen($file, 'rb');
            if ($stream === false) throw new RuntimeException(self::MEDIA_UNREADABLE, 503);
            return ['stream' => $stream, 'size' => $size, 'etag' => $key];
        }
        finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    /**
     * The owner's pack's head (magic, the index's length, the index) for the files named, in their
     * order, and the whole pack's size.
     *
     * @param array<string, array{kept: string, size: int}> $kept
     * @return array{0: string, 1: int}
     */
    private static function ownerPackHead(array $kept): array
    {
        $index = [];
        $offset = 0;
        foreach ($kept as $path => $ref) {
            $index[] = ['path' => $path, 'offset' => $offset, 'size' => $ref['size'], 'kept' => $ref['kept']];
            $offset += $ref['size'];
        }
        $header = json_encode(['files' => $index], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $head = self::MEDIA_PACK_MAGIC . pack('N', strlen($header)) . $header;
        return [$head, strlen($head) + $offset];
    }

    /** Writes the owner's pack (ownerMediaPack) by way of a pending file renamed into place, so a reader sees a whole file or none. */
    private function buildOwnerPack(string $appId, string $root, array $runtime, string $head, string $file): void
    {
        $pending = $file . '.pending-' . bin2hex(random_bytes(6));
        $pack = $packIndex = $project = null;
        try {
            $out = @fopen($pending, 'xb');
            if ($out === false) throw new RuntimeException('Could not write the owner\'s media pack');
            try {
                if ($this->writeStream($pending, $out, $head) !== strlen($head)) throw new RuntimeException('Short write to the owner\'s media pack');
                foreach (array_keys($runtime['kept']) as $path) {
                    $bytes = $this->installedFile($appId, $root, $runtime, (string) $path, $pack, $packIndex, $project);
                    if ($this->writeStream($pending, $out, $bytes) !== strlen($bytes)) throw new RuntimeException('Short write to the owner\'s media pack');
                }
                if (!fflush($out)) throw new RuntimeException('Could not flush the owner\'s media pack');
            } finally { fclose($out); }
            @chmod($pending, 0600);
            if (!@rename($pending, $file) && !(is_file($file) && filesize($file) === filesize($pending))) throw new RuntimeException('Could not place the owner\'s media pack');
        } catch (\Throwable $unread) {
            error_log('Native app owner media pack not made: ' . $unread->getMessage());
            throw new RuntimeException(self::MEDIA_UNREADABLE, 503);
        } finally {
            if (is_resource($pack)) fclose($pack);
            if (is_file($pending)) @unlink($pending);
        }
    }

    /** A stream for what is sent: held in memory up to 4 MB, then in a temporary file. */
    private static function temporaryStream()
    {
        $stream = fopen('php://temp/maxmemory:' . (4 * 1024 * 1024), 'w+b');
        if ($stream === false) throw new RuntimeException('Could not prepare the app\'s media');
        return $stream;
    }

    /**
     * One of the installed project's media or built files, as the bytes its SHA-256 (the runtime
     * cache's `kept`) names: read where the cache keeps it (a media file from the media pack, a built
     * site's file from the copy install() placed in the app's folder), else from project.json itself,
     * where that copy is not those bytes (two of a site's files whose names differ only in case are
     * one file on a disk that does not tell them apart; a damaged pack). Throws where neither is.
     * The caller holds the lock, and closes `$pack` once it is done with every file.
     *
     * @param array{media: array{file: string}, kept: array<string, array{kept: string, size: int}>} $runtime
     * @param resource|null $pack the media pack, opened on the first media file asked for ($packIndex its index)
     * @param array<mixed>|null $project project.json (as get() reads it), read on the first file that needs it
     */
    private function installedFile(string $appId, string $root, array $runtime, string $path, &$pack, ?array &$packIndex, ?array &$project): string
    {
        $ref = $runtime['kept'][$path] ?? throw new RuntimeException('Not a file of the app: ' . $path);
        $bytes = null;
        if (str_starts_with($path, 'site/')) {
            $copy = $root . '/app/' . $path;
            if (is_file($copy) && !is_link($copy) && filesize($copy) === $ref['size']) $bytes = @file_get_contents($copy);
        } else {
            if ($pack === null) {
                $opened = @fopen($runtime['media']['file'], 'rb');
                if ($opened !== false) { $pack = $opened; $packIndex = self::packIndex($pack); }
            }
            [$at, $size] = $packIndex['files'][$path] ?? [-1, -1];
            if (is_resource($pack) && $at >= 0 && $size === $ref['size'] && fseek($pack, $packIndex['base'] + $at) === 0) $bytes = $size === 0 ? '' : stream_get_contents($pack, $size);
        }
        if (is_string($bytes) && strlen($bytes) === $ref['size'] && hash_equals($ref['kept'], hash('sha256', $bytes))) return $bytes;
        $project ??= $this->get($appId) ?? [];
        $encoded = $project['assets'][$path] ?? null;
        $bytes = is_string($encoded) ? base64_decode($encoded, true) : false;
        if (is_string($bytes) && strlen($bytes) === $ref['size'] && hash_equals($ref['kept'], hash('sha256', $bytes))) return $bytes;
        throw new RuntimeException('Not the bytes named: ' . $path);
    }

    /**
     * The installed project without its media, for what reads only its source or settings on the
     * way to a page (entry, the engine's choice): the runtime cache when there is one for the
     * project as it is, otherwise project.json itself. Unlocked, like get().
     */
    public function summary(string $appId): ?array
    {
        $root = $this->root($appId);
        $key = $this->runtimeKey($root);
        if ($key === null) return null;
        $file = $root . self::RUNTIME_CACHE . '/client-' . $key . '.json';
        if (is_file($file)) {
            $cached = json_decode((string) @file_get_contents($file), true);
            if (is_array($cached['project'] ?? null)) return self::portableProject($cached['project']);
        }
        return $this->get($appId);
    }

    /**
     * Asks PHP for room to handle a project whose JSON is `$bytes` long, where the host allows it:
     * the request, its decoded copy and the project as written each hold about that much. True when
     * there is room (or no limit), false when the host would not give it.
     */
    public static function raiseMemoryFor(int $bytes): bool
    {
        $need = 96 * 1024 * 1024 + 4 * max(0, $bytes);
        $limit = self::memoryBytes((string) ini_get('memory_limit'));
        if ($limit < 0 || $limit >= $need) return true;
        // Up to 1.5 GB, and never below what the host already gives.
        $target = min($need, 1536 * 1024 * 1024);
        if ($target > $limit) @ini_set('memory_limit', (string) $target);
        $now = self::memoryBytes((string) ini_get('memory_limit'));
        return $now < 0 || $now >= $need;
    }

    /** What a request is told where the host would not give raiseMemoryFor() room for a project of `$bytes` (a 413). */
    public static function memoryRefusal(int $bytes): string
    {
        $needed = (int) ceil((96 * 1024 * 1024 + 4 * max(0, $bytes)) / 1048576);
        return sprintf('This server lets PHP use %s of memory, and an app this size needs about %d MB. Raise memory_limit in PHP\'s settings, or make the app smaller.', ini_get('memory_limit'), $needed);
    }

    /** php.ini's shorthand (128M, 1G, -1) in bytes; -1 for no limit. */
    public static function memoryBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') return -1;
        $number = (int) $value;
        return match (strtolower(substr($value, -1))) { 'g' => $number * 1024 ** 3, 'm' => $number * 1024 ** 2, 'k' => $number * 1024, default => $number };
    }

    /** The runtime cache's name for the project as installed: a hash of project.json, quick enough for every opening. */
    private function runtimeKey(string $root): ?string
    {
        $file = $root . '/project.json';
        return is_file($file) ? (hash_file('xxh128', $file) ?: null) : null;
    }

    /** The installed project's key (runtimeKey), for a caller that asks derivedState() several things at once. */
    public function projectKey(string $appId): ?string
    {
        return $this->runtimeKey($this->root($appId));
    }

    /** @return array{project: array<string, mixed>, media: array{file: string, sha256: string, size: int, count: int}, kept: array<string, array{kept: string, size: int}>} */
    private function runtimeCache(string $root): array
    {
        $key = $this->runtimeKey($root) ?? throw new RuntimeException('Native app not found', 404);
        $dir = $root . self::RUNTIME_CACHE;
        $clientFile = $dir . '/client-' . $key . '.json';
        $packFile = $dir . '/media-' . $key . '.pack';
        $client = self::readRuntimeSummary($clientFile, $packFile);
        if ($client === null) {
            // One build at a time: right after an update every visitor's request found no cache, and
            // each decoded the whole project (raising PHP's memory for it) to write the same files.
            // A request that waited finds them written.
            if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('Could not prepare the app\'s media');
            $building = @fopen($dir . '/build.lock', 'c');
            if ($building !== false) flock($building, LOCK_EX);
            try {
                $client = self::readRuntimeSummary($clientFile, $packFile);
                if ($client === null) {
                    $this->buildRuntimeCache($root, $dir, $key);
                    $client = self::readRuntimeSummary($clientFile, $packFile) ?? throw new RuntimeException('The app\'s media could not be read');
                }
            } finally {
                if ($building !== false) { flock($building, LOCK_UN); fclose($building); }
            }
        }
        return ['project' => $client['project'], 'media' => $client['media'] + ['file' => $packFile], 'kept' => $client['kept']];
    }

    /**
     * The runtime cache's summary of the project (buildRuntimeCache), or null where there is none for
     * it, it cannot be read, or it was written before it named each media file (`kept`): that one is
     * made again, once.
     *
     * @return array{project: array<string, mixed>, media: array<string, mixed>, kept: array<string, array{kept: string, size: int}>}|null
     */
    private static function readRuntimeSummary(string $clientFile, string $packFile): ?array
    {
        if (!is_file($clientFile) || !is_file($packFile)) return null;
        $client = json_decode((string) @file_get_contents($clientFile), true, 64);
        if (!is_array($client) || !is_array($client['project'] ?? null) || !is_array($client['media'] ?? null) || !is_array($client['kept'] ?? null)) return null;
        return $client;
    }

    /**
     * Writes the runtime cache for project.json as it is: the client summary and the media pack
     * (MEDIA_PACK_MAGIC), each by way of a pending file renamed into place, so a reader sees a whole
     * file or none. Any other project's cache in the folder goes. Sizes come from the base64's length
     * (validateProject admits strict base64 only), so the header is written before a byte is decoded,
     * and one file at a time is held decoded.
     */
    private function buildRuntimeCache(string $root, string $dir, string $key): void
    {
        $source = $root . '/project.json';
        self::raiseMemoryFor((int) @filesize($source));
        $project = json_decode((string) file_get_contents($source), true, 64, JSON_THROW_ON_ERROR);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('Could not prepare the app\'s media');
        $assets = is_array($project['assets'] ?? null) ? $project['assets'] : [];
        $index = [];
        // Each media file's SHA-256 and size, a built site's files too, in the project's order: what its
        // owner's page is given in place of the bytes (ownerProject), and what a save that leaves a file
        // as it was names it by (withKeptMedia).
        $kept = [];
        $offset = 0;
        foreach ($assets as $path => $encoded) {
            if (!is_string($path) || !is_string($encoded)) continue;
            $kept[$path] = null;
            // A built site's files are served one by one from their own address (siteFile): they
            // are not media the frame is handed, and a page would otherwise download the whole
            // site a second time as a pack it never opens.
            if (str_starts_with($path, 'site/')) continue;
            $size = self::decodedLength($encoded);
            if ($size === null) throw new RuntimeException('The app\'s media could not be read: ' . $path);
            $index[] = ['path' => $path, 'offset' => $offset, 'size' => $size];
            $offset += $size;
        }
        $header = json_encode(['files' => $index], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $packFile = $dir . '/media-' . $key . '.pack';
        $pending = $packFile . '.pending-' . bin2hex(random_bytes(6));
        try {
            $stream = @fopen($pending, 'xb');
            if ($stream === false) throw new RuntimeException('Could not write the app\'s media');
            try {
                $write = function (string $bytes) use ($stream, $pending): void {
                    if ($this->writeStream($pending, $stream, $bytes) !== strlen($bytes)) throw new RuntimeException('Short write to the app\'s media');
                };
                $write(self::MEDIA_PACK_MAGIC . pack('N', strlen($header)) . $header);
                foreach ($index as $file) {
                    $bytes = base64_decode($assets[$file['path']], true);
                    if ($bytes === false || strlen($bytes) !== $file['size']) throw new RuntimeException('The app\'s media could not be read: ' . $file['path']);
                    $kept[$file['path']] = ['kept' => hash('sha256', $bytes), 'size' => strlen($bytes)];
                    $write($bytes);
                }
                if (!fflush($stream)) throw new RuntimeException('Could not flush the app\'s media');
            } finally { fclose($stream); }
            @chmod($pending, 0600);
            // Two first openings can build at once (each under the shared lock) and make the same bytes;
            // where the other's is in place and cannot be replaced (Windows, while it is being sent), it stands.
            if (!@rename($pending, $packFile) && !(is_file($packFile) && filesize($packFile) === filesize($pending))) throw new RuntimeException('Could not place the app\'s media');
        } finally { if (is_file($pending)) @unlink($pending); }
        // A built site's files are not in the pack: decoded here, one at a time, for their SHA-256 alone.
        foreach ($assets as $path => $encoded) {
            if (!is_string($path) || !is_string($encoded) || !str_starts_with($path, 'site/')) continue;
            $bytes = base64_decode($encoded, true);
            if ($bytes === false) throw new RuntimeException('The app\'s files could not be read: ' . $path);
            $kept[$path] = ['kept' => hash('sha256', $bytes), 'size' => strlen($bytes)];
        }
        unset($assets, $bytes);
        $kept = array_filter($kept, static fn (?array $ref): bool => $ref !== null);
        $summary = ['files' => is_array($project['files'] ?? null) ? $project['files'] : []];
        foreach (['version', 'home', 'access', 'updatedAt'] as $field) if (array_key_exists($field, $project)) $summary[$field] = $project[$field];
        $media = ['sha256' => (string) hash_file('sha256', $packFile), 'size' => (int) filesize($packFile), 'count' => count($index)];
        $this->writeExact($dir . '/client-' . $key . '.json', json_encode(['project' => $summary, 'media' => $media, 'kept' => (object) $kept], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 0600);
        // Another project's cache is of no use now: what this folder holds is for project.json as it is.
        foreach (scandir($dir) ?: [] as $name) {
            // What was drawn from it (derived(): look-<key>-...) goes with it.
            // The owner's pack of every file (ownerMediaPack: owner-<key>.pack) goes too.
            if (preg_match('/^(?:(?:client|media|owner)-([a-f0-9]+)\.(?:json|pack)|look-([a-f0-9]+)-[a-f0-9]+\.bin)(?:\.pending-[a-f0-9]+)?$/D', $name, $match) && (($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? '')) !== $key) @unlink($dir . '/' . $name);
        }
    }

    /**
     * The index of an open media pack ({path => [offset, size]}, offsets from the end of the
     * index), read from its head, or null where it is not one.
     *
     * @param resource $stream at the start of the pack
     * @return array{base: int, files: array<string, array{0: int, 1: int}>}|null
     */
    private static function packIndex($stream): ?array
    {
        $head = fread($stream, 12);
        if (!is_string($head) || strlen($head) !== 12 || substr($head, 0, 8) !== self::MEDIA_PACK_MAGIC) return null;
        $length = (int) unpack('N', substr($head, 8, 4))[1];
        if ($length < 2 || $length > 8 * 1024 * 1024) return null;
        $index = json_decode((string) stream_get_contents($stream, $length), true);
        if (!is_array($index['files'] ?? null)) return null;
        $files = [];
        foreach ($index['files'] as $file) {
            if (is_array($file) && is_string($file['path'] ?? null) && is_int($file['offset'] ?? null) && is_int($file['size'] ?? null)) {
                $files[$file['path']] = [$file['offset'], $file['size']];
            }
        }
        return ['base' => 12 + $length, 'files' => $files];
    }

    /** The paths of the app's media files, as its media pack lists them; [] when it has none. */
    public function mediaPaths(string $appId): array
    {
        $stream = $this->runtimeProject($appId, true)['media']['stream'] ?? null;
        if (!is_resource($stream)) return [];
        try { return array_keys(self::packIndex($stream)['files'] ?? []); }
        finally { fclose($stream); }
    }

    /**
     * The app's media files and how large each is, as its media pack lists them; [] when it has
     * none. For what names an app's media without sending them (an AI reading the project).
     *
     * @return array<string, int> path to size in bytes
     */
    public function mediaSizes(string $appId): array
    {
        $stream = $this->runtimeProject($appId, true)['media']['stream'] ?? null;
        if (!is_resource($stream)) return [];
        try { return array_map(static fn (array $at): int => $at[1], self::packIndex($stream)['files'] ?? []); }
        finally { fclose($stream); }
    }

    /**
     * One of the app's media files, byte for byte as it was installed, read from its media pack
     * under the app's lock; null when it has no such file. For what is drawn from it, such as the
     * icon a page and a home screen show (AppLookService).
     */
    public function mediaFile(string $appId, string $path): ?string
    {
        $stream = $this->runtimeProject($appId, true)['media']['stream'] ?? null;
        if (!is_resource($stream)) return null;
        try {
            $index = self::packIndex($stream);
            [$offset, $size] = $index['files'][$path] ?? [-1, -1];
            if ($offset < 0 || $size < 0 || $size > self::MAX_MEDIA_READ_BYTES) return null;
            if ($size === 0) return '';
            if (fseek($stream, $index['base'] + $offset) !== 0) return null;
            $bytes = stream_get_contents($stream, $size);
            return is_string($bytes) && strlen($bytes) === $size ? $bytes : null;
        } finally { fclose($stream); }
    }

    /**
     * Something drawn from the project as installed (an icon at a size, a share image), kept beside
     * its media pack and removed with it when the project changes: $make draws it the first time,
     * and it is read from then on. $name says what it is, its inputs included. Null when nothing is
     * installed or $make draws nothing.
     *
     * @param callable(): ?string $make
     */
    public function derived(string $appId, string $name, callable $make): ?string
    {
        $root = $this->root($appId);
        $key = $this->runtimeKey($root);
        if ($key === null) return null;
        $dir = $root . self::RUNTIME_CACHE;
        $file = $dir . '/look-' . $key . '-' . hash('xxh128', $name) . '.bin';
        // What could not be drawn is kept too, as one byte that no image is: a broken image is not
        // decoded again for every request that names it.
        $kept = static function () use ($file): array {
            if (!is_file($file)) return [false, null];
            $bytes = @file_get_contents($file);
            if (!is_string($bytes) || $bytes === '') return [false, null];
            // A failure is tried again after a day: the server may have changed (memory, GD's formats).
            if ($bytes === "\0") return @filemtime($file) > time() - 86400 ? [true, null] : [false, null];
            return [true, $bytes];
        };
        [$found, $bytes] = $kept();
        if ($found) return $bytes;
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) { $made = $make(); return is_string($made) && $made !== '' ? $made : null; }
        // One drawing at a time for each thing: the others wait, then read what it drew.
        $lock = @fopen($dir . '/look.lock', 'c');
        if ($lock !== false) flock($lock, LOCK_EX);
        try {
            [$found, $bytes] = $kept();
            if ($found) return $bytes;
            $made = $make();
            $bytes = is_string($made) && $made !== '' ? $made : null;
            // Filed under the project it was drawn from: one installed meanwhile gets its own.
            if ($this->runtimeKey($root) === $key) {
                try { $this->writeExact($file, $bytes ?? "\0", 0600); } catch (\Throwable) { /* Drawn again next time. */ }
            }
            return $bytes;
        } finally {
            if ($lock !== false) { flock($lock, LOCK_UN); fclose($lock); }
        }
    }
    /**
     * Whether derived() has $name for the project as installed: true where it was drawn, false where
     * it could not be, null where nobody has asked yet. Read without the drawing itself.
     */
    public function derivedState(string $appId, string $name, ?string $key = null): ?bool
    {
        $root = $this->root($appId);
        $key ??= $this->runtimeKey($root);
        if ($key === null) return null;
        $file = $root . self::RUNTIME_CACHE . '/look-' . $key . '-' . hash('xxh128', $name) . '.bin';
        clearstatcache(true, $file);
        $size = @filesize($file);
        if ($size === false || $size === 0) return null;
        if ($size > 1 || @file_get_contents($file) !== "\0") return true;
        return @filemtime($file) > time() - 86400 ? false : null;
    }
    /**
     * How many bytes a file's base64 decodes to: from its length where it is canonical (no line breaks,
     * its padding in place), otherwise by decoding it, as validateProject() accepts both (PHP's strict
     * base64 skips whitespace and needs no padding). Null where it is not base64 at all.
     */
    private static function decodedLength(string $encoded): ?int
    {
        $length = strlen($encoded);
        $body = strspn($encoded, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/');
        $tail = substr($encoded, $body);
        if ($length % 4 === 0 && ($tail === '' || $tail === '=' || $tail === '==')) return intdiv($length, 4) * 3 - strlen($tail);
        $bytes = base64_decode($encoded, true);
        return $bytes === false ? null : strlen($bytes);
    }

    /**
     * Whether a project declares a sandboxed SoftN v2 Container backend (`manifest.backend`)
     * executed on the server inside ZIPP WASM safe-sandbox against `private/data/application.sqlite`.
     */
    public static function hasContainerBackend(array $project): bool
    {
        $manifest = json_decode((string) ($project['files']['manifest.json'] ?? ''), true);
        if (!is_array($manifest) || !is_array($manifest['backend'] ?? null) || array_is_list($manifest['backend'])) return false;
        $runtime = strtolower(trim((string) ($manifest['backend']['runtime'] ?? $manifest['backend']['engine'] ?? '')));
        return in_array($runtime, self::CONTAINER_BACKEND_RUNTIMES, true);
    }

    /**
     * Whether a project has a backend: a `server` block (v1 `.logic`) or a `backend` block
     * (v2 sandboxed container backend). A SoftN app without either is all client and runs in
     * the member's frame alone.
     */
    public static function hasBackend(array $project): bool
    {
        $manifest = json_decode((string) ($project['files']['manifest.json'] ?? ''), true);
        return is_array($manifest) && (array_key_exists('server', $manifest) || self::hasContainerBackend($project));
    }

    /** Early uploads could include an earlier host's key file among the author's source. */
    public static function portableFiles(array $files): array
    {
        foreach (array_keys($files) as $path) {
            if (self::isHostConfig((string) $path)) unset($files[$path]);
        }
        return $files;
    }

    public static function isHostConfig(string $path): bool
    {
        return strcasecmp($path, 'private/config.json') === 0;
    }

    public static function portableProject(array $project): array
    {
        if (is_array($project['files'] ?? null)) $project['files'] = self::portableFiles($project['files']);
        return $project;
    }

    /**
     * The identity an installation runs under: its manifest's id. SoftN makes the id optional and
     * most apps declare none; such an app keeps the one its installation already has ($configured,
     * from its host configuration, which a restore under a new app id carries over), and a new
     * installation takes one named after this app, as the starter's is. The runner is told it
     * through its copy of the manifest (runnerFiles).
     */
    private static function identity(array $manifest, string $appId, ?string $configured = null): string
    {
        if (is_string($manifest['id'] ?? null)) return $manifest['id'];
        return $configured ?? 'formlogic.app.' . preg_replace('/[^a-zA-Z0-9._-]/', '', $appId);
    }

    /** The identity the installation's host configuration names, or null before it has one. */
    private static function configuredIdentity(string $configPath): ?string
    {
        if (!is_file($configPath)) return null;
        $config = json_decode((string) file_get_contents($configPath), true);
        return is_array($config) && is_string($config['appId'] ?? null) ? $config['appId'] : null;
    }

    /**
     * Source/schema validation only; never starts a VM, applies migrations or writes storage.
     * A manifest with no `server` block is a client-only app (capabilities: none); one with a
     * `server` block is held to every rule a backend must meet.
     */
    public static function validateProject(array $project): array
    {
        if (isset($project['access']) && !in_array($project['access'], ['members', 'application'], true)) {
            throw new InvalidArgumentException('Project access must be "members" or "application".');
        }
        $files = $project['files'] ?? null;
        if (!is_array($files) || count($files) > self::MAX_SOURCE_FILES || !is_string($files['manifest.json'] ?? null)) throw new InvalidArgumentException('Include the app manifest and at most ' . self::MAX_SOURCE_FILES . ' source files');
        $bytes = 0;
        // The project's `.htaccess` files, held to a container backend once the manifest is read.
        $rules = [];
        foreach ($files as $path => $source) {
            if (is_string($path) && self::isHostConfig($path)) {
                throw new InvalidArgumentException('private/config.json is a host key file. Remove it from the project source. Use the data import to bring an existing host key.');
            }
            // An `.htaccess` is not a source file by its name, and is kept as its author's rules.
            if (is_string($path) && preg_match(self::HTACCESS_PATH, $path) === 1 && is_string($source)) {
                // The runner reads no rule of a longer one, and would run what it was written to refuse.
                if (strlen($source) > self::MAX_HTACCESS_BYTES) throw new InvalidArgumentException("{$path} is larger than this host reads of an .htaccess (64 KB), so none of its rules would be applied. Shorten it.");
                $rules[] = $path;
                $bytes += strlen($source);
                continue;
            }
            // `.xdb` is an app's seed data (its local collections), JSON text the app is shipped with.
            // `.html`, `.js` and `.css` are a SoftN app's pages, page logic and stylesheets as SoftN has
            // written them since its HTML pages (`.ui` and `.logic` before): text the app's frame is
            // handed with the rest and reads as SoftN, never a document or a script this site serves.
            if (!is_string($path) || !preg_match(self::SOURCE_PATH, $path) || str_contains($path, '..') || !is_string($source)) throw new InvalidArgumentException(is_string($path) && preg_match('~^[\w./-]{1,200}$~', $path) ? "Invalid app source file: {$path}. " . (str_contains($path, '..') ? 'A name may not have two dots together.' : (preg_match(self::SOURCE_PATH, $path) ? 'Its content must be text.' : self::SOURCE_KINDS . ' A name is letters, digits, \'-\', \'_\' and \'.\', in folders.')) : 'Invalid app source file. ' . self::SOURCE_KINDS);
            // Said as the app page's import says it (nativeHosting.ts), which reads the same limit first.
            if (strlen($source) > self::MAX_SOURCE_FILE_BYTES) throw new InvalidArgumentException(preg_match('~^[\w./-]{1,200}$~', $path) ? "{$path} is larger than this host keeps (1.5 MB per source file)." : 'A source file is larger than this host keeps (1.5 MB per source file).');
            // The runner takes a migration of at most this size, and would refuse a larger one as
            // the app is installed, with nothing to say which file it was.
            if (str_starts_with($path, 'server/migrations/') && str_ends_with($path, '.sql') && strlen($source) > self::MAX_MIGRATION_BYTES) throw new InvalidArgumentException("{$path} is larger than a migration may be (1 MB). Split it into two migrations.");
            $bytes += strlen($source);
        }
        $assets = $project['assets'] ?? [];
        if (!is_array($assets) || count($assets) > self::MAX_MEDIA_FILES) throw new InvalidArgumentException('Include at most ' . self::MAX_MEDIA_FILES . ' media files');
        $manifestForAssets = json_decode((string) ($files['manifest.json'] ?? ''), true);
        $manifestArrForAssets = is_array($manifestForAssets) ? $manifestForAssets : null;
        $decoded = [];
        foreach ($assets as $path => $encoded) {
            // The media the SoftN frame serves an app's page (from Softn v0.0.28): pictures, sound,
            // video, fonts, 3D models, and WGSL, text and Markdown files. Nothing that runs in the
            // page: a WebAssembly module (SoftN v0.0.41) or ZIPP runtime extension guest binary runs
            // only in a worker of its own.
            // A built site's files (SITE_PATH) are kept beside the media and are never the frame's:
            // SiteAppController serves them, each under a sandbox.
            $media = is_string($path) && (
                (preg_match(self::MEDIA_PATH, $path) === 1 && !str_contains($path, '..'))
                || self::isExtensionRuntimeAsset($path, $manifestArrForAssets)
            );
            // A site file whose name is right and whose content is not text: said as that, not as a bad name.
            if (!$media && is_string($path) && self::isSitePath($path) && !is_string($encoded)) throw new InvalidArgumentException("The content of {$path} is not base64 text.");
            if ((!$media && !self::isSitePath($path)) || !is_string($encoded)) {
                // A built site's file is named in the refusal whatever its name holds (a space, a
                // bracket): that is the file its owner has to rename. What is shown of it is cut
                // and held to plain printable characters.
                if (is_string($path) && str_starts_with($path, 'site/')) {
                    $shown = substr((string) preg_replace('/[^\x20-\x7E]/', '?', $path), 0, 160);
                    throw new InvalidArgumentException("Invalid site file: {$shown}. A built site keeps web files (pages, scripts, styles, pictures, fonts, sound, video, data) named with letters, digits and - _ . @ + ~, in folders, with no name that starts with a dot.");
                }
                throw new InvalidArgumentException(is_string($path) && preg_match('~^[\w./@+\~-]{1,240}$~', $path) ? "Invalid media file: {$path}" : 'Invalid media file');
            }
            $value = base64_decode($encoded, true);
            // Each says which file it is about, in the words the app page's import uses first
            // (nativeHosting.ts, siteApps.ts): a name is shown only when it is plain to show.
            // A built site's file is a file, not media.
            $plain = preg_match('~^[\w./@+\~-]{1,240}$~', $path) === 1;
            $kind = $media ? 'media file' : 'file';
            if ($value === false) throw new InvalidArgumentException('Invalid media data: the content of ' . ($plain ? $path : "a {$kind}") . ' is not base64.');
            if (strlen($value) > self::MAX_MEDIA_FILE_BYTES) throw new InvalidArgumentException(($plain ? $path : "A {$kind}") . ' is larger than this host keeps (' . intdiv(self::MAX_MEDIA_FILE_BYTES, 1024 * 1024) . " MB per {$kind}).");
            $bytes += strlen($value);
            // Refused as soon as it is over, not after every file is decoded: one held too many
            // times over is not held in memory to be refused.
            if ($bytes > self::MAX_PROJECT_BYTES) throw new InvalidArgumentException('Native project exceeds ' . intdiv(self::MAX_PROJECT_BYTES, 1024 * 1024) . ' MB');
            $decoded[$path] = $value;
        }
        if ($bytes > self::MAX_PROJECT_BYTES) throw new InvalidArgumentException('Native project exceeds ' . intdiv(self::MAX_PROJECT_BYTES, 1024 * 1024) . ' MB');
        // Each refusal says which part of the manifest it is about: whoever wrote it, a person or an AI, has only this to go on.
        try { $manifest = json_decode($files['manifest.json'], true, 64, JSON_THROW_ON_ERROR); }
        catch (\JsonException $unreadable) { throw new InvalidArgumentException('manifest.json is not valid JSON (' . $unreadable->getMessage() . ').'); }
        if (!is_array($manifest) || array_is_list($manifest)) throw new InvalidArgumentException('manifest.json must be a JSON object.');
        if (isset($manifest['id']) && (!is_string($manifest['id']) || !preg_match('/^[a-zA-Z0-9._-]{1,' . self::MAX_MANIFEST_ID . '}$/D', $manifest['id']))) throw new InvalidArgumentException('manifest.json\'s id can only be letters, digits, \'.\', \'_\' and \'-\' (up to ' . self::MAX_MANIFEST_ID . ' of them).');
        // A JavaScript app: its pages are a built site under site/, named by the manifest's `site`
        // block, and it has no SoftN page for "main" to name. The two are told apart here, once:
        // site files with no block to name their first page are files nothing would ever show.
        $siteFiles = array_filter(array_keys($decoded), static fn ($path): bool => str_starts_with((string) $path, 'site/'));
        $site = $manifest['site'] ?? null;
        if ($site !== null) {
            if (!is_array($site) || array_is_list($site) || !is_string($site['entry'] ?? null)) throw new InvalidArgumentException('manifest.json\'s site must be an object that names the first page: {"entry": "index.html"}.');
            $entry = 'site/' . $site['entry'];
            if (!self::isSitePath($entry) || !preg_match('/\.html?$/Di', $entry)) throw new InvalidArgumentException('manifest.json\'s site.entry must be a page of the built site (a .html file, such as "index.html").');
            if (!isset($decoded[$entry])) throw new InvalidArgumentException('manifest.json\'s site.entry names ' . $site['entry'] . ', which is not among the site\'s files (they are kept under site/).');
            // Other sites the app may reach (an API it calls, a font service): each one address
            // of a site, as the policy its pages are sent under takes them. One that is not is
            // named, so whoever wrote it can put it right, and is never quietly left out.
            if (array_key_exists('outside', $site)) {
                $outside = $site['outside'];
                if (!is_array($outside) || !array_is_list($outside)) throw new InvalidArgumentException('manifest.json\'s site.outside must be a list of sites the app may reach, such as ["https://api.example.com"].');
                if (count($outside) > \FormLogic\Middleware\SecurityHeadersMiddleware::SITE_OUTSIDE_MOST) throw new InvalidArgumentException('manifest.json\'s site.outside names more than ' . \FormLogic\Middleware\SecurityHeadersMiddleware::SITE_OUTSIDE_MOST . ' sites.');
                foreach ($outside as $one) {
                    if (!is_string($one) || \FormLogic\Middleware\SecurityHeadersMiddleware::siteOutside([$one]) === []) {
                        $shown = is_string($one) ? substr((string) preg_replace('/[^\x20-\x7E]/', '?', $one), 0, 120) : '(not text)';
                        throw new InvalidArgumentException("manifest.json's site.outside has \"{$shown}\", which is not a site's address. Write each as https://name (or wss://name for a live connection), with no path: https://api.example.com");
                    }
                    // One of this installation's own names, as far as it knows them here (the
                    // one a visitor comes in on is known only then, and is left out of the
                    // policy there): refused in words, where it would otherwise sit on the
                    // list as though allowed.
                    if (\FormLogic\Middleware\SecurityHeadersMiddleware::siteOutsideIsOwn(strtolower(trim($one)), \FormLogic\Middleware\SecurityHeadersMiddleware::ownNames())) {
                        $shown = substr((string) preg_replace('/[^\x20-\x7E]/', '?', $one), 0, 120);
                        throw new InvalidArgumentException("manifest.json's site.outside has \"{$shown}\", which is this site's own address. An app is never given it: it reaches its own backend at /api/… and nothing else here.");
                    }
                }
            }
        } elseif ($siteFiles) {
            throw new InvalidArgumentException('The project has built site files (site/…) but manifest.json has no site block to name their first page. Add "site": {"entry": "index.html"}.');
        }
        $runtimeEntry = self::applicationRuntimeEntry($manifest);
        if (array_key_exists('applicationRuntime', $manifest) && $runtimeEntry === null) {
            throw new InvalidArgumentException('manifest.json\'s applicationRuntime must declare an allowlisted runtime id, adapterApiVersion 1, and a safe relative entry file.');
        }
        if ($runtimeEntry !== null && !isset($decoded[$runtimeEntry])) {
            throw new InvalidArgumentException('manifest.json\'s applicationRuntime.entry names ' . $runtimeEntry . ', which is not among the app\'s assets.');
        }
        $main = $manifest['main'] ?? null;
        // A site or standalone applicationRuntime bundle needs no SoftN HTML/UI page; when one names
        // a page all the same (other than the applicationRuntime binary entry), it is held to the usual rules.
        $isRuntimeEntryMain = $runtimeEntry !== null && ($main === null || $main === '' || $main === $runtimeEntry);
        if (!$isRuntimeEntryMain && ($site === null || $main !== null)) {
        if (!is_string($main) || $main === '') throw new InvalidArgumentException('manifest.json names no first page: give it "main", the path of a page in the app (such as "index.html" or "ui/main.ui").');
        if (!preg_match('/\.(?:ui|html)$/D', $main)) throw new InvalidArgumentException('manifest.json\'s main must be a page (a .html or .ui file): it names ' . (preg_match('~^[\w./-]{1,200}$~', $main) ? $main : 'something else') . '.');
        if (!isset($files[$main])) throw new InvalidArgumentException('manifest.json\'s main names ' . (preg_match('~^[\w./-]{1,200}$~', $main) ? $main : 'a page') . ', which is not among the app\'s files.');
        }
        // What the app asks of FormLogic itself (App AI, payments): FormLogic's sections, held to
        // their rules here so a malformed one is refused at install with the reason.
        AppFormlogicManifest::validate($manifest);
        if (($manifest['engine'] ?? null) === 2 || ($manifest['container'] ?? null) === true) {
            self::checkComponentModules($files);
        }
        $hasServer = array_key_exists('server', $manifest);
        $hasContainerBackend = array_key_exists('backend', $manifest);
        if ($hasServer && $hasContainerBackend) {
            throw new InvalidArgumentException('Declare either a server block or a backend block in manifest.json, not both.');
        }
        // SoftN reads a backend's `runtime` and `entry`, and nothing else for them. This host once
        // took `engine` and `entrypoint` in their place: the runner did not, so such an app passed
        // here, was refused as it was installed for a capability it never asked for, and would
        // run on no other SoftN host either. Said here, by the name to write. (An installed
        // project that has one is still read as a backend: hasContainerBackend, clientFiles.)
        if ($hasContainerBackend && is_array($manifest['backend']) && !array_is_list($manifest['backend'])) {
            foreach (['engine' => 'runtime', 'entrypoint' => 'entry'] as $alias => $key) {
                if (array_key_exists($alias, $manifest['backend']) && !array_key_exists($key, $manifest['backend'])) {
                    throw new InvalidArgumentException("manifest.json's backend names its {$key} as \"{$alias}\", which SoftN does not read, so the app would run on no SoftN host. Rename \"{$alias}\" to \"{$key}\".");
                }
            }
        }
        $containerRuntime = $hasContainerBackend && is_array($manifest['backend']) && !array_is_list($manifest['backend'])
            ? strtolower(trim((string) ($manifest['backend']['runtime'] ?? '')))
            : '';
        // An `.htaccess` is read only for a container backend. Kept for any other app, its rules
        // would be applied by nothing and its author would not know.
        if ($rules !== [] && !$hasContainerBackend) {
            throw new InvalidArgumentException("{$rules[0]}: this host applies an .htaccess only for an app with a container backend (a \"backend\" block in manifest.json). Remove it, since nothing here would apply its rules.");
        }
        // `.py` under server/backend/private is only permitted for a Python sandboxed container backend.
        foreach (array_keys($files) as $path) {
            if (is_string($path) && str_ends_with($path, '.py') && preg_match('~^(?:server|backend|private)/~i', $path)) {
                if (!($hasContainerBackend && $containerRuntime === 'python' && preg_match('~^backend/~i', $path))) {
                    throw new InvalidArgumentException('Python is a client logic language; the app backend stays JavaScript');
                }
            }
        }
        if ($hasContainerBackend) {
            $backend = $manifest['backend'];
            if (!is_array($backend) || array_is_list($backend)) {
                throw new InvalidArgumentException('manifest.json\'s backend must be a JSON object.');
            }
            if (!in_array($containerRuntime, self::CONTAINER_BACKEND_RUNTIMES, true)) {
                throw new InvalidArgumentException('manifest.json\'s backend.runtime must be one of: ' . implode(', ', self::CONTAINER_BACKEND_RUNTIMES) . '.');
            }
            $entry = is_string($backend['entry'] ?? null) ? $backend['entry'] : '';
            if ($entry === '' || str_contains($entry, '..') || !isset($files[$entry]) || preg_match(self::HTACCESS_PATH, $entry) === 1) {
                throw new InvalidArgumentException('manifest.json\'s backend.entry must name an existing file in the project.');
            }
            // The folder the backend lives in, which stays on the server (manifestPrivatePaths): a folder
            // of the project, named as its folders are, as the importer (nativeHosting.ts backendProblem)
            // holds it. Pages are kept from what is under it while the runner refuses to run scripts there,
            // and the runner collapses "..", so a root such as "a/../api" kept different files private on
            // each side. Missing, null or empty is none declared.
            $backendRoot = $backend['root'] ?? null;
            if ($backendRoot !== null && $backendRoot !== '' && (!is_string($backendRoot) || strlen($backendRoot) > 240 || preg_match('~^(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+/?$~D', $backendRoot) !== 1)) {
                throw new InvalidArgumentException('manifest.json\'s backend.root must name a folder in the project, such as "api" or "server/api": no "..", no leading "/" or drive letter, and at most 240 characters.');
            }
            if (array_key_exists('routes', $backend)) {
                if (!is_array($backend['routes']) || !array_is_list($backend['routes']) || count($backend['routes']) > 64) {
                    throw new InvalidArgumentException('manifest.json\'s backend.routes must be a list of up to 64 route prefixes.');
                }
                foreach ($backend['routes'] as $route) {
                    if (!is_string($route) || !str_starts_with($route, '/') || strlen($route) > 256) {
                        throw new InvalidArgumentException('Each entry in manifest.json\'s backend.routes must be a path starting with "/".');
                    }
                }
            }
            if (array_key_exists('databases', $manifest)) {
                if (!is_array($manifest['databases']) || !array_is_list($manifest['databases']) || count($manifest['databases']) > 8) {
                    throw new InvalidArgumentException('manifest.json\'s databases must be a list of database definitions.');
                }
                foreach ($manifest['databases'] as $dbDef) {
                    if (!is_array($dbDef) || array_is_list($dbDef)) {
                        throw new InvalidArgumentException('Each entry in manifest.json\'s databases must be an object.');
                    }
                    $seedSql = $dbDef['seedSql'] ?? null;
                    if ($seedSql !== null && (!is_string($seedSql) || $seedSql === '' || str_contains($seedSql, '..') || !isset($files[$seedSql]))) {
                        throw new InvalidArgumentException('A database seedSql must name an existing .sql file in the project.');
                    }
                }
            }
            return [$files, $decoded, $manifest, ['sql']];
        }
        if (!$hasServer) {
            // Client only. A private tree with no server block to run it would be source no runtime
            // ever starts, kept as if it were a backend: refused, so the owner adds the block.
            foreach (array_keys($files) as $path) {
                if (preg_match('~^(?:server|backend|private)/~i', $path)) throw new InvalidArgumentException("{$path} is backend code, but manifest.json has no server block to run it. Add one, or remove the file.");
            }
            return [$files, $decoded, $manifest, []];
        }
        if (is_string($manifest['id'] ?? null) && strlen($manifest['id']) > self::MAX_BACKEND_IDENTITY) throw new InvalidArgumentException('manifest.json\'s id is longer than an app with a server block can run under (' . self::MAX_BACKEND_IDENTITY . ' characters): its keys are named after it. Give it a shorter id.');
        // Preserve the JSON distinction between an object and a list, including {} and [].
        try { $server = json_decode($files['manifest.json'], false, 64, JSON_THROW_ON_ERROR)->server; }
        catch (\JsonException $unreadable) { throw new InvalidArgumentException('manifest.json contains a property this host cannot read (' . $unreadable->getMessage() . ').'); }
        if (($server->requires->apiVersion ?? null) !== 1 || !is_string($server->entry ?? null) || !isset($files[$server->entry]) || !str_starts_with($server->entry, 'server/') || !str_ends_with($server->entry, '.logic')) throw new InvalidArgumentException('Include a server API v1 .logic entry');
        $capabilities = $server->requires->capabilities ?? null;
        if (!is_array($capabilities) || array_filter($capabilities, static fn ($cap) => !in_array($cap, ['sql', 'crypto', 'time', 'trusted-client-ip', 'transaction-scope', 'photos'], true)) || ($server->sync->enabled ?? false)) throw new InvalidArgumentException('Unsupported native capabilities');
        if (($server->database->kind ?? null) !== 'private-sqlite') throw new InvalidArgumentException('This host requires private SQLite storage');
        $migrations = $server->database->migrations ?? [];
        if (!is_array($migrations)) throw new InvalidArgumentException('server.database.migrations must be a list of SQL files under server/migrations/.');
        $seen = [];
        foreach ($migrations as $migration) {
            if (!is_string($migration) || !str_starts_with($migration, 'server/migrations/') || !str_ends_with($migration, '.sql') || !preg_match(self::SOURCE_PATH, $migration) || str_contains($migration, '..')) {
                throw new InvalidArgumentException('A declared migration must name an existing SQL file under server/migrations/.');
            }
            if (isset($seen[$migration])) throw new InvalidArgumentException("{$migration} is listed more than once in server.database.migrations.");
            if (!isset($files[$migration])) throw new InvalidArgumentException("{$migration} is listed in server.database.migrations but is missing from the project.");
            $seen[$migration] = true;
        }
        return [$files, $decoded, $manifest, $capabilities];
    }

    public function packStorageExists(string $appId): bool
    {
        $root = $this->root($appId);
        return file_exists($root) || is_link($root);
    }

    /** Caller must own and be deleting this app, or be rolling back its newly generated ID. */
    public function remove(string $appId): void
    {
        $root = $this->root($appId);
        if (!is_dir($root)) return;
        $resolved = realpath($root);
        $parent = realpath(dirname($root));
        if (!$resolved || !$parent || is_link($root) || dirname($resolved) !== $parent || basename($resolved) !== hash('sha256', $appId)) throw new RuntimeException('Unexpected new installation directory');
        $lockPath = $resolved . '/private/manage.lock';
        $lock = is_dir($resolved . '/private') ? fopen($lockPath, 'c') : null;
        if ($lock === false) throw new RuntimeException('Could not lock app storage for removal');
        if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) { fclose($lock); throw new RuntimeException('The app is busy. Try removing it again shortly.', 409); }
        try {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($resolved, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($iterator as $entry) {
                $path = str_replace('\\', '/', $entry->getPathname());
                if ($lock && ($path === str_replace('\\', '/', $lockPath) || $path === str_replace('\\', '/', $resolved . '/private'))) continue;
                if ($entry->isLink() || !$entry->isDir()) { if (!unlink($entry->getPathname())) throw new RuntimeException('Could not remove app storage'); }
                elseif (!rmdir($entry->getPathname())) throw new RuntimeException('Could not remove app storage');
            }
        } finally { if ($lock) { flock($lock, LOCK_UN); fclose($lock); } }
        if (is_file($lockPath)) unlink($lockPath);
        if (is_dir($resolved . '/private')) rmdir($resolved . '/private');
        if (!rmdir($resolved)) throw new RuntimeException('Could not remove app storage');
    }

    /**
     * The starter project (resources/native-app-starter.json) as a new SoftN app named $appName
     * begins: an interface, a private backend and one migration that work as they are, named
     * after the app and given a manifest id of its own. Open at the app's address (home), for
     * members only until the owner says otherwise.
     *
     * @return array{home: bool, version: int, files: array<string, string>, assets: array<string, string>, access: string}
     */
    public static function starterProject(string $appName, string $appId, string $template = 'classic'): array
    {
        $starter = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/native-app-starter.json'), true, 64, JSON_THROW_ON_ERROR);
        $name = trim(preg_replace('/\s+/u', ' ', $appName) ?? '');
        $name = $name === '' ? 'My app' : mb_substr($name, 0, 120);
        $manifest = json_decode($starter['files']['manifest.json'], true, 64, JSON_THROW_ON_ERROR);
        $manifest['name'] = $name;
        $manifest['id'] = 'formlogic.app.' . preg_replace('/[^a-zA-Z0-9._-]/', '', $appId);
        if ($template !== 'classic' && in_array($template, self::STARTER_TEMPLATES, true)) {
            $manifest['engine'] = 2;
            $manifest['main'] = 'index.html';
            unset($starter['files']['ui/main.ui']);
            $directory = dirname(__DIR__, 2) . '/resources/web-app-starter/';
            if ($template === 'javascript') {
                $manifest['files'] = ['ui' => ['index.html'], 'logic' => ['app.js']];
                foreach (['index.html', 'app.js', 'styles.css'] as $file) {
                    $source = file_get_contents($directory . $file);
                    if ($source === false) throw new RuntimeException('The JavaScript starter files are missing from this installation.');
                    $starter['files'][$file] = $source;
                }
            } else {
                // Source, local framework library and matching preview module, as exported by the editors.
                $snapshot = file_get_contents($directory . $template . '.json');
                if ($snapshot === false) throw new RuntimeException('The selected starter is missing from this installation.');
                $component = json_decode($snapshot, true, 64, JSON_THROW_ON_ERROR);
                $manifest['files'] = $component['manifest']['files'];
                $manifest['description'] = $component['manifest']['description'];
                $manifest['config'] += $component['manifest']['config'];
                $starter['files'] += $component['files'];
            }
            $starter['files']['index.html'] = str_replace('My app', htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $starter['files']['index.html']);
        } elseif ($template === 'classic') {
            // Classic markup reads braces as expressions, so they cannot be interpolated into the heading.
            $heading = trim(str_replace(['<', '>', '{', '}', '&', '"', '`'], '', $name));
            if ($heading !== '') $starter['files']['ui/main.ui'] = str_replace('<Text>My app</Text>', '<Text>' . $heading . '</Text>', $starter['files']['ui/main.ui']);
        } else {
            throw new InvalidArgumentException(self::UNKNOWN_STARTER);
        }
        $starter['files']['manifest.json'] = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return ['home' => true, 'version' => 0, 'files' => $starter['files'], 'assets' => $starter['assets'] ?? [], 'access' => $starter['access'] ?? 'members'];
    }

    /**
     * Starter project for a secondary SoftN API Backend app linked to an existing app's shared
     * SQLite database. Declares no migrations of its own so it operates immediately on the shared
     * tables and exposes clean JSON endpoints callable via FormLogic API keys (`apps:invoke`) or Flows.
     *
     * @param array<string, list<string>> $tableSchemas map of table name => non-hidden column names
     * @return array{home: bool, version: int, files: array<string, string>, assets: array<string, string>, access: string}
     */
    public static function sharedApiBackendStarter(string $appName, string $appId, array $tableSchemas = []): array
    {
        $name = trim(preg_replace('/\s+/u', ' ', $appName) ?? '');
        $name = $name === '' ? 'Shared API Backend' : mb_substr($name, 0, 120);
        $identity = 'formlogic.api.' . preg_replace('/[^a-zA-Z0-9._-]/', '', $appId);
        $cleanSchemas = [];
        foreach ($tableSchemas as $table => $cols) {
            if (!is_string($table) || preg_match('/^[A-Za-z][A-Za-z0-9_]{0,62}$/D', $table) !== 1 || !is_array($cols)) {
                continue;
            }
            $safeCols = [];
            foreach ($cols as $col) {
                if (is_string($col) && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,62}$/D', $col) === 1 && !NativeRecordStore::hidden($col)) {
                    $safeCols[] = $col;
                }
            }
            if ($safeCols !== []) {
                $cleanSchemas[$table] = array_values(array_unique($safeCols));
            }
        }
        $tableNames = array_keys($cleanSchemas);
        $firstTable = $tableNames[0] ?? '';

        $manifest = [
            'name' => $name,
            'id' => $identity,
            'version' => '1.0.0',
            'description' => 'Secondary SoftN API backend sharing a FormLogic app SQLite database.',
            'engine' => 2,
            'main' => 'index.html',
            'files' => ['ui' => ['index.html'], 'logic' => []],
            'server' => [
                'entry' => 'server/main.logic',
                'requires' => [
                    'apiVersion' => 1,
                    'capabilities' => ['sql', 'time'],
                ],
                'database' => [
                    'kind' => 'private-sqlite',
                    'migrations' => [],
                ],
                'routes' => [
                    ['method' => 'GET', 'path' => '/api/health', 'handler' => 'health', 'transaction' => 'read', 'authorization' => 'application'],
                    ['method' => 'GET', 'path' => '/api/tables', 'handler' => 'listTables', 'transaction' => 'read', 'authorization' => 'application'],
                    ['method' => 'GET', 'path' => '/api/records', 'handler' => 'listRecords', 'transaction' => 'read', 'authorization' => 'application'],
                    ['method' => 'POST', 'path' => '/api/records', 'handler' => 'createRecord', 'transaction' => 'write', 'authorization' => 'application'],
                ],
            ],
        ];

        $schemasLiteral = json_encode($cleanSchemas === [] ? (object) [] : $cleanSchemas, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $defaultTableLiteral = json_encode($firstTable, JSON_THROW_ON_ERROR);
        $logic = <<<LOGIC
"use strict";

var SHARED_TABLES = {$schemasLiteral};

function health(req, ctx) {
  return {
    status: 200,
    body: {
      ok: true,
      tables: Object.keys(SHARED_TABLES),
      now: softn.time.now()
    }
  };
}

function listTables(req, ctx) {
  return {
    status: 200,
    body: {
      tables: Object.keys(SHARED_TABLES),
      columns: SHARED_TABLES
    }
  };
}

function listRecords(req, ctx) {
  var table = (req.query && req.query.table) ? String(req.query.table) : {$defaultTableLiteral};
  var cols = SHARED_TABLES[table];
  if (!cols || cols.length === 0) {
    return { status: 404, body: { error: "Unknown table: " + table, tables: Object.keys(SHARED_TABLES) } };
  }
  var quoted = [];
  for (var i = 0; i < cols.length; i++) {
    quoted.push('"' + cols[i] + '"');
  }
  var limit = parseInt((req.query && req.query.limit) ? req.query.limit : "50", 10);
  if (!(limit >= 1 && limit <= 250)) limit = 50;
  var rows = softn.sql.query('SELECT ' + quoted.join(', ') + ' FROM "' + table + '" LIMIT ?', [limit]);
  return { status: 200, body: { table: table, count: rows.length, records: rows } };
}

function createRecord(req, ctx) {
  var body = req.body || {};
  var table = typeof body.table === "string" ? body.table : {$defaultTableLiteral};
  var cols = SHARED_TABLES[table];
  var values = body.values && typeof body.values === "object" ? body.values : null;
  if (!cols || !values) {
    return { status: 400, body: { error: "Send { table, values: { ... } } for a configured table.", tables: Object.keys(SHARED_TABLES) } };
  }
  var allowed = {};
  for (var i = 0; i < cols.length; i++) allowed[cols[i]] = true;
  var names = [];
  var placeholders = [];
  var params = [];
  var keys = Object.keys(values);
  for (var j = 0; j < keys.length; j++) {
    var k = keys[j];
    if (!allowed[k]) continue;
    names.push('"' + k + '"');
    placeholders.push('?');
    params.push(values[k]);
  }
  if (names.length === 0) {
    return { status: 400, body: { error: "No writable columns provided.", columns: cols } };
  }
  softn.sql.execute(
    'INSERT INTO "' + table + '" (' + names.join(', ') + ') VALUES (' + placeholders.join(', ') + ')',
    params
  );
  return { status: 201, body: { ok: true, table: table } };
}
LOGIC;

        $escapedName = htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = <<<HTML
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <title>{$escapedName}</title>
  <style>
    body { font-family: system-ui, sans-serif; margin: 0; padding: 2rem; background: #f8fafc; color: #0f172a; }
    .card { max-width: 680px; margin: 0 auto; background: #fff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 1.5rem; }
    h1 { margin: 0 0 0.5rem; font-size: 1.35rem; }
    p { margin: 0.4rem 0; color: #475569; line-height: 1.5; }
    code { background: #f1f5f9; padding: 0.15rem 0.4rem; border-radius: 6px; font-size: 0.85em; }
    ul { padding-left: 1.2rem; color: #334155; }
  </style>
</head>
<body>
  <div class="card">
    <h1>{$escapedName}</h1>
    <p>This secondary SoftN API backend is connected to your shared SQLite database.</p>
    <ul>
      <li><code>GET /api/health</code> — check backend status &amp; shared tables</li>
      <li><code>GET /api/tables</code> — list available database tables &amp; columns</li>
      <li><code>GET /api/records?table=...&amp;limit=50</code> — query table rows</li>
      <li><code>POST /api/records</code> — insert rows into a shared table</li>
    </ul>
    <p>Invoke these endpoints externally with a FormLogic API key (<code>apps:invoke</code>) or call them from any Flow.</p>
  </div>
</body>
</html>
HTML;

        return [
            'home' => true,
            'version' => 0,
            'files' => [
                'manifest.json' => json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'index.html' => $html,
                'server/main.logic' => $logic,
            ],
            'assets' => [],
            'access' => 'members',
        ];
    }

    /**
     * Build a full interactive SoftN v2 web app + backend API scaffolded specifically for a
     * FormLogic Form App's Unified SQLite database, so the SoftN app and the FormLogic Forms
     * read and write the exact same SQLite tables live.
     *
     * @param array<string, list<string>> $tableSchemas
     * @return array{home: bool, version: int, files: array<string, string>, assets: array<string, string>, access: string}
     */
    public static function formDatabaseSoftnStarter(string $appName, string $appId, array $tableSchemas = []): array
    {
        $name = trim(preg_replace('/\s+/u', ' ', $appName) ?? '');
        $name = $name === '' ? 'Form Data App' : mb_substr($name, 0, 120);
        $identity = 'formlogic.app.' . preg_replace('/[^a-zA-Z0-9._-]/', '', $appId);
        $cleanSchemas = [];
        foreach ($tableSchemas as $table => $cols) {
            if (!is_string($table) || preg_match('/^[A-Za-z][A-Za-z0-9_]{0,62}$/D', $table) !== 1 || !is_array($cols)) {
                continue;
            }
            $safeCols = [];
            foreach ($cols as $col) {
                if (is_string($col) && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,62}$/D', $col) === 1 && !NativeRecordStore::hidden($col)) {
                    $safeCols[] = $col;
                }
            }
            if ($safeCols !== []) {
                $cleanSchemas[$table] = array_values(array_unique($safeCols));
            }
        }
        $tableNames = array_keys($cleanSchemas);
        $firstTable = $tableNames[0] ?? '';

        $manifest = [
            'name' => $name,
            'id' => $identity,
            'version' => '1.0.0',
            'description' => 'Interactive SoftN app sharing a FormLogic Form App SQLite database.',
            'engine' => 2,
            'main' => 'index.html',
            'files' => ['ui' => ['index.html'], 'logic' => ['app.js']],
            'server' => [
                'entry' => 'server/main.logic',
                'requires' => [
                    'apiVersion' => 1,
                    'capabilities' => ['sql', 'time'],
                ],
                'database' => [
                    'kind' => 'private-sqlite',
                    'migrations' => [],
                ],
                'routes' => [
                    ['method' => 'GET', 'path' => '/api/health', 'handler' => 'health', 'transaction' => 'read', 'authorization' => 'application'],
                    ['method' => 'GET', 'path' => '/api/tables', 'handler' => 'listTables', 'transaction' => 'read', 'authorization' => 'application'],
                    ['method' => 'GET', 'path' => '/api/records', 'handler' => 'listRecords', 'transaction' => 'read', 'authorization' => 'application'],
                    ['method' => 'POST', 'path' => '/api/records', 'handler' => 'createRecord', 'transaction' => 'write', 'authorization' => 'application'],
                    ['method' => 'DELETE', 'path' => '/api/records', 'handler' => 'deleteRecord', 'transaction' => 'write', 'authorization' => 'application'],
                ],
            ],
        ];

        $schemasLiteral = json_encode($cleanSchemas === [] ? (object) [] : $cleanSchemas, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $defaultTableLiteral = json_encode($firstTable, JSON_THROW_ON_ERROR);
        $logic = <<<LOGIC
"use strict";

var SHARED_TABLES = {$schemasLiteral};

function health(req, ctx) {
  return { status: 200, body: { ok: true, tables: Object.keys(SHARED_TABLES), now: softn.time.now() } };
}

function listTables(req, ctx) {
  return { status: 200, body: { tables: Object.keys(SHARED_TABLES), columns: SHARED_TABLES } };
}

function listRecords(req, ctx) {
  var table = (req.query && req.query.table) ? String(req.query.table) : {$defaultTableLiteral};
  var cols = SHARED_TABLES[table];
  if (!cols || cols.length === 0) {
    return { status: 404, body: { error: "Unknown table: " + table, tables: Object.keys(SHARED_TABLES) } };
  }
  var quoted = [];
  for (var i = 0; i < cols.length; i++) quoted.push('"' + cols[i] + '"');
  var limit = parseInt((req.query && req.query.limit) ? req.query.limit : "100", 10);
  if (!(limit >= 1 && limit <= 250)) limit = 100;
  var rows = softn.sql.query('SELECT ' + quoted.join(', ') + ' FROM "' + table + '" LIMIT ?', [limit]);
  return { status: 200, body: { table: table, columns: cols, count: rows.length, records: rows } };
}

function createRecord(req, ctx) {
  var body = req.body || {};
  var table = typeof body.table === "string" ? body.table : {$defaultTableLiteral};
  var cols = SHARED_TABLES[table];
  var values = body.values && typeof body.values === "object" ? body.values : null;
  if (!cols || !values) {
    return { status: 400, body: { error: "Send { table, values: { ... } }", tables: Object.keys(SHARED_TABLES) } };
  }
  var allowed = {};
  for (var i = 0; i < cols.length; i++) allowed[cols[i]] = true;
  if (allowed["id"] && (values.id === undefined || values.id === "")) {
    values.id = "rec_" + String(softn.time.now()) + "_" + String(Math.floor(Math.random() * 100000));
  }
  var nowStr = new Date().toISOString().slice(0, 19).replace("T", " ");
  if (allowed["created_at"] && !values.created_at) values.created_at = nowStr;
  if (allowed["updated_at"] && !values.updated_at) values.updated_at = nowStr;
  if (allowed["status"] && !values.status) values.status = "submitted";
  var names = [];
  var placeholders = [];
  var params = [];
  var keys = Object.keys(values);
  for (var j = 0; j < keys.length; j++) {
    var k = keys[j];
    if (!allowed[k]) continue;
    names.push('"' + k + '"');
    placeholders.push('?');
    params.push(values[k]);
  }
  if (names.length === 0) {
    return { status: 400, body: { error: "No writable columns provided.", columns: cols } };
  }
  softn.sql.execute('INSERT INTO "' + table + '" (' + names.join(', ') + ') VALUES (' + placeholders.join(', ') + ')', params);
  return { status: 201, body: { ok: true, table: table, id: values.id || null } };
}

function deleteRecord(req, ctx) {
  var body = req.body || {};
  var table = typeof body.table === "string" ? body.table : ((req.query && req.query.table) ? String(req.query.table) : {$defaultTableLiteral});
  var id = body.id !== undefined ? body.id : (req.query ? req.query.id : null);
  var cols = SHARED_TABLES[table];
  if (!cols || id === null || id === undefined || String(id) === "") {
    return { status: 400, body: { error: "Send table and id to delete." } };
  }
  softn.sql.execute('DELETE FROM "' + table + '" WHERE "id" = ?', [id]);
  return { status: 200, body: { ok: true, table: table, id: id } };
}
LOGIC;

        $escapedName = htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = <<<HTML
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>{$escapedName}</title>
  <style>
    :root { --bg: #f8fafc; --card: #ffffff; --border: #e2e8f0; --ink: #0f172a; --muted: #64748b; --accent: #4f46e5; }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: system-ui, -apple-system, sans-serif; background: var(--bg); color: var(--ink); }
    header { background: var(--card); border-bottom: 1px solid var(--border); padding: 16px 24px; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; }
    h1 { margin: 0; font-size: 18px; font-weight: 700; }
    .sub { font-size: 13px; color: var(--muted); }
    main { max-width: 1100px; margin: 20px auto; padding: 0 20px 40px; }
    .tabs { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 16px; }
    .tab { padding: 8px 14px; border-radius: 10px; border: 1px solid var(--border); background: var(--card); cursor: pointer; font-weight: 600; font-size: 13px; color: var(--ink); }
    .tab.active { background: var(--accent); color: #fff; border-color: var(--accent); }
    .card { background: var(--card); border: 1px solid var(--border); border-radius: 14px; padding: 18px; margin-bottom: 16px; }
    .form-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: 10px; margin-bottom: 12px; }
    label { display: flex; flex-direction: column; gap: 4px; font-size: 12px; font-weight: 600; color: var(--muted); }
    input { padding: 8px 10px; border-radius: 8px; border: 1px solid var(--border); font-size: 13px; color: var(--ink); }
    .btn { padding: 9px 16px; border-radius: 9px; border: none; background: var(--accent); color: #fff; font-weight: 600; cursor: pointer; font-size: 13px; }
    .btn-ghost { background: #f1f5f9; color: #334155; }
    .btn-danger { background: #fee2e2; color: #b91c1c; padding: 4px 9px; font-size: 12px; }
    table { width: 100%; border-collapse: collapse; font-size: 13px; }
    th, td { text-align: left; padding: 9px 10px; border-bottom: 1px solid var(--border); }
    th { font-size: 11px; text-transform: uppercase; letter-spacing: 0.04em; color: var(--muted); background: #f8fafc; }
    .table-wrap { overflow-x: auto; }
    .empty { text-align: center; padding: 28px; color: var(--muted); }
  </style>
</head>
<body>
  <header>
    <div>
      <h1>{$escapedName}</h1>
      <div class="sub">Live SoftN workspace connected to your FormLogic SQLite database</div>
    </div>
    <button id="refreshBtn" class="btn btn-ghost" type="button">Refresh</button>
  </header>
  <main>
    <div id="tabs" class="tabs"></div>
    <div class="card">
      <h2 id="formHeading" style="margin:0 0 12px;font-size:15px;">Add Record</h2>
      <form id="addForm">
        <div id="formFields" class="form-grid"></div>
        <button class="btn" type="submit">Save to SQLite</button>
      </form>
    </div>
    <div class="card">
      <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:10px;">
        <h2 id="tableHeading" style="margin:0;font-size:15px;">Records</h2>
        <span id="rowCount" class="sub"></span>
      </div>
      <div id="recordsWrap" class="table-wrap"></div>
    </div>
  </main>
  <script type="module" src="./app.js"></script>
</body>
</html>
HTML;

        $js = <<<'JS'
import { api } from 'softn:api';

let tables = [];
let columnsByTable = {};
let activeTable = '';

const tabsEl = document.getElementById('tabs');
const fieldsEl = document.getElementById('formFields');
const addForm = document.getElementById('addForm');
const recordsWrap = document.getElementById('recordsWrap');
const tableHeading = document.getElementById('tableHeading');
const formHeading = document.getElementById('formHeading');
const rowCount = document.getElementById('rowCount');

function esc(v) {
  return String(v ?? '').replace(/[&<>"']/g, c => ({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' }[c]));
}

function renderTabs() {
  tabsEl.innerHTML = tables.map(t =>
    `<button type="button" class="tab${t === activeTable ? ' active' : ''}" data-table="${esc(t)}">${esc(t)}</button>`
  ).join('');
  tabsEl.querySelectorAll('.tab').forEach(btn => {
    btn.addEventListener('click', () => {
      activeTable = btn.dataset.table;
      renderTabs();
      renderForm();
      loadRecords();
    });
  });
}

function renderForm() {
  const cols = (columnsByTable[activeTable] || []).filter(c => !['id','created_at','updated_at','is_sample'].includes(c));
  formHeading.textContent = activeTable ? `Add row to ${activeTable}` : 'Add Record';
  fieldsEl.innerHTML = cols.map(c =>
    `<label>${esc(c)}<input name="${esc(c)}" placeholder="${esc(c)}" /></label>`
  ).join('');
}

async function loadRecords() {
  if (!activeTable) return;
  tableHeading.textContent = `${activeTable} records`;
  const res = await api.fetch(`/api/records?table=${encodeURIComponent(activeTable)}&limit=100`);
  const data = await res.json();
  const cols = data.columns || columnsByTable[activeTable] || [];
  const rows = data.records || [];
  rowCount.textContent = `${rows.length} row${rows.length === 1 ? '' : 's'}`;
  if (rows.length === 0) {
    recordsWrap.innerHTML = '<div class="empty">No records yet. Add one above or submit the linked FormLogic form!</div>';
    return;
  }
  const visible = cols.slice(0, 8);
  recordsWrap.innerHTML = `<table><thead><tr>${visible.map(c => `<th>${esc(c)}</th>`).join('')}<th></th></tr></thead><tbody>` +
    rows.map(r => `<tr>${visible.map(c => `<td>${esc(r[c])}</td>`).join('')}<td>${r.id !== undefined ? `<button type="button" class="btn btn-danger" data-del="${esc(r.id)}">Delete</button>` : ''}</td></tr>`).join('') +
    '</tbody></table>';
  recordsWrap.querySelectorAll('[data-del]').forEach(btn => {
    btn.addEventListener('click', async () => {
      await api.fetch('/api/records', { method: 'DELETE', body: JSON.stringify({ table: activeTable, id: btn.dataset.del }) });
      await loadRecords();
    });
  });
}

addForm.addEventListener('submit', async (e) => {
  e.preventDefault();
  if (!activeTable) return;
  const fd = new FormData(addForm);
  const values = {};
  for (const [k, v] of fd.entries()) {
    if (String(v).trim() !== '') values[k] = String(v);
  }
  await api.fetch('/api/records', { method: 'POST', body: JSON.stringify({ table: activeTable, values }) });
  addForm.reset();
  await loadRecords();
});

document.getElementById('refreshBtn').addEventListener('click', () => loadRecords());

(async () => {
  const res = await api.fetch('/api/tables');
  const data = await res.json();
  tables = data.tables || [];
  columnsByTable = data.columns || {};
  activeTable = tables[0] || '';
  renderTabs();
  renderForm();
  await loadRecords();
})();
JS;

        return [
            'home' => true,
            'version' => 0,
            'files' => [
                'manifest.json' => json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'index.html' => $html,
                'app.js' => $js,
                'server/main.logic' => $logic,
            ],
            'assets' => [],
            'access' => 'members',
        ];
    }

    /**
     * What an app's author can do about the startup stage its host stopped at, as the owner reads
     * it where the version was refused. The stage is kept at the end for whoever supports them.
     */
    public static function startupFailure(string $stage, bool $container = false): string
    {
        // A container backend (manifest.json's `backend`) has no `server` block, capabilities or
        // routes file of the kind the messages below speak of, and its own start failing is a
        // matter of its manifest, not of the runtime: told to "ask your administrator", an author
        // whose seedSql failed had nothing to fix and nobody to ask.
        $containerMessage = !$container ? null : match ($stage) {
            'container_backend' => "The app's container backend could not start: backend.entry must name a file in the project, and each database's seedSql or seedJson must run. Check them in manifest.json, or ask AI Studio to.",
            'manifest_read' => "manifest.json could not be read: check that it is valid JSON.",
            'application_identity' => "manifest.json's id is not the id this app was created with. Keep the app's own id, or ask your administrator.",
            default => null,
        };
        if ($containerMessage !== null) return "{$containerMessage} ({$stage})";
        $message = match ($stage) {
            'application_source' => "The app's backend could not start: its code (server/main.logic) has an error, or a route names a function it does not define. Fix it in the source editor, or ask AI Studio to.",
            'route_configuration' => "A route in manifest.json is not one the app host serves: paths are under /api/ and matched exactly, methods are GET, POST, PUT or DELETE, and each route names a function in the backend.",
            'database_migrations' => "A database migration could not run: check its SQL. Migrations may create and alter tables and indexes and insert rows; triggers, views and PRAGMAs are not supported.",
            'migration_stopped' => "A database migration did not finish within the app host's time limit and is no longer retried. Split it into smaller migrations (one large INSERT or index build to a file) and publish again.",
            'application_capabilities' => "The backend asks for a capability this server does not offer. Remove it from manifest.json's server.requires.capabilities, or ask your administrator.",
            'manifest_read', 'application_identity' => "manifest.json's server block could not be read: check its entry, requires, database and routes.",
            '' => 'The app host did not start and gave no reason. Ask your administrator to check the native app runtime.',
            default => 'The app host could not start this version. Ask your administrator to check the native app runtime.',
        };
        return $stage === '' ? $message : "{$message} ({$stage})";
    }

    /** Run only for changed, uncompiled source. The editors themselves already export matching modules. */
    public function compileComponentSources(array $sources): array
    {
        $input = tempnam(sys_get_temp_dir(), 'fl-components-');
        if ($input === false) throw new RuntimeException('Could not prepare the component source.');
        try {
            $data = json_encode($sources, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (file_put_contents($input, $data) !== strlen($data)) throw new RuntimeException('Could not write the component source.');
            $command = [$this->nodeBinary(), '--experimental-vm-modules', '--no-warnings', '--max-old-space-size=192', dirname(__DIR__, 2) . '/bin/compile-components.mjs', $input];
            $process = $this->runBounded($command, 15, self::nodeEnvironment(getenv() ?: [], []));
            $answer = json_decode($process['stdout'] ?? '', true);
            if (is_string($answer['error'] ?? null)) throw new InvalidArgumentException($answer['error']);
            if (($process['exit'] ?? -1) !== 0 || array_keys($answer['compiled'] ?? []) !== array_keys($sources)) {
                throw new RuntimeException('The source compiler could not complete. Check the installed Studio and Node runtime, or save the component in Studio or Builder.');
            }
            return $answer['compiled'];
        } finally {
            @unlink($input);
        }
    }

    /** The editors bind generated JavaScript to its original filename and UTF-8 source. */
    private static function checkComponentModules(array $files, ?array $previous = null): void
    {
        $header = "// Generated by SoftN from component source.\n";
        $digestLine = $header . '// SoftN source SHA-256: ';
        foreach ($files as $path => $source) {
            if (!preg_match('~\.(?:jsx|vue)$~iD', $path) || preg_match('~^(?:server|backend|private|__softn_generated__)/~i', $path)) continue;
            $modulePath = '__softn_generated__/' . $path . '.js';
            $module = $files[$modulePath] ?? '';
            if (!str_starts_with($module, $header)) continue;
            if (str_starts_with($module, $digestLine)) {
                if ($previous !== null) continue; // Already checked by validateProject before taking the install lock.
                $text = str_starts_with($source, "\xEF\xBB\xBF") ? substr($source, 3) : $source;
                if (str_starts_with($module, $digestLine . hash('sha256', $path . "\0" . $text) . "\n")) continue;
            } else {
                // Older exports have no digest. Detect an edit that carries its exact previous module
                // forward. A historical version is still restorable as a whole.
                if ($previous === null || !isset($previous[$path]) || $previous[$path] === $source || ($previous[$modulePath] ?? null) !== $module) continue;
            }
            throw new InvalidArgumentException($path . ' has changed since its JavaScript was generated. Open the project in AI Studio or Visual Builder and save it again.');
        }
    }

    /**
     * The migrations the installed version ran on this app's database: each must stay listed and
     * unchanged in an update, or the host refuses to start (its ledger holds their checksums).
     * Said here, by name and with the way forward, instead of as the host's startup stage.
     *
     * @param array<string, string> $oldFiles
     * @param array<string, string> $newFiles
     */
    private static function assertMigrationsKept(array $oldFiles, array $newFiles): void
    {
        $applied = json_decode($oldFiles['manifest.json'] ?? '{}', true)['server']['database']['migrations'] ?? [];
        if (!is_array($applied) || $applied === []) return;
        $listed = json_decode($newFiles['manifest.json'] ?? '{}', true)['server']['database']['migrations'] ?? [];
        $listed = is_array($listed) ? $listed : [];
        $highest = 0;
        foreach (array_merge($applied, $listed) as $path) {
            if (is_string($path) && preg_match('~(\d+)[^/]*\.sql$~', $path, $number)) $highest = max($highest, (int) $number[1]);
        }
        $next = 'server/migrations/' . str_pad((string) ($highest + 1), 3, '0', STR_PAD_LEFT) . '.sql';
        $lastApplied = max($applied);
        $suggestion = strcmp($next, $lastApplied) > 0 ? "such as {$next}" : "with a filename that sorts after {$lastApplied}";
        foreach ($applied as $path) {
            if (!is_string($path) || !isset($oldFiles[$path])) continue;
            if (!isset($newFiles[$path]) || !in_array($path, $listed, true)) {
                throw new InvalidArgumentException("{$path} has already run on this app's database, so the new version must keep it, listed in manifest.json. Put it back and add changes as a new migration, {$suggestion}.");
            }
            if ($newFiles[$path] !== $oldFiles[$path]) {
                throw new InvalidArgumentException("{$path} has already run on this app's database, so it cannot change. Put it back as it was and add the change as a new migration, {$suggestion} (for a new column: ALTER TABLE … ADD COLUMN …).");
            }
        }
        // The runners sort paths bytewise. An inserted path before the applied
        // prefix would execute at a different point on a clean installation.
        foreach (array_diff($listed, $applied) as $path) {
            if (strcmp($path, $lastApplied) < 0) {
                throw new InvalidArgumentException("{$path} sorts before the applied migration {$lastApplied}. Give the new migration a filename that sorts after {$lastApplied} so a new install applies the same changes in the same order.");
            }
        }
    }

    /**
     * Bring an app's data from where it ran before: its SQLite database (application.sqlite), and
     * with it, optionally, the key its host kept it under (importedKey()), so what that host sealed
     * or keyed still reads. It is installed as an update of the version in place, through install()'s
     * journal: the database and configuration are snapshotted first and put back if the app does not
     * start on what came, and the version number goes up, so a page open on the old data reloads.
     *
     * @param array{appId: ?string, keyHex: string, cryptoDomains: array{hmac: string, seal: string}}|null $key
     * @param string|null $by who is bringing it, for the app's history of versions
     */
    public function importData(string $appId, string $databasePath, ?array $key, ?string $by = null): array
    {
        $project = $this->get($appId);
        if ($project === null) throw new RuntimeException('Install the app before bringing its data', 409);
        $manifest = json_decode((string) ($project['files']['manifest.json'] ?? ''), true);
        if (!is_array($manifest) || !array_key_exists('server', $manifest)) throw new InvalidArgumentException('This app has no backend, so it keeps no database to bring.');
        $identity = self::configuredIdentity($this->root($appId) . '/private/config.json') ?? self::identity($manifest, $appId, null);
        if ($key !== null && $key['appId'] !== null && $key['appId'] !== $identity) throw new InvalidArgumentException("That key belongs to {$key['appId']}, and this app runs as {$identity}.");
        self::assertImportableDatabase($databasePath, $manifest, is_array($project['files'] ?? null) ? $project['files'] : []);
        return $this->install($appId, $project, (int) ($project['version'] ?? 0), ['database' => $databasePath, 'key' => $key], ['by' => $by, 'how' => 'import', 'summary' => 'Data brought from another host']);
    }

    /**
     * What an earlier host's private configuration (its private/config.json) gives an import: the
     * key and its two domains. Nothing else of it is taken here: an operator's hooks and flags are
     * that host's. (What it kept for the app's sign-in codes is for the plugin that sends them to
     * name: NativePhoneVerification::heldIn reads only that.)
     *
     * @return array{key: array{appId: ?string, keyHex: string, cryptoDomains: array{hmac: string, seal: string}}}
     */
    public static function importedKey(string $json): array
    {
        $config = json_decode($json, true);
        if (!is_array($config)) throw new InvalidArgumentException('That key file is not the JSON configuration the app host keeps (private/config.json).');
        $keyHex = is_string($config['keyHex'] ?? null) ? strtolower($config['keyHex']) : '';
        if (!preg_match('/^[0-9a-f]{64}$/D', $keyHex)) throw new InvalidArgumentException('That configuration holds no key (keyHex, 64 hexadecimal characters).');
        $domains = $config['cryptoDomains'] ?? null;
        $domain = static fn(mixed $value): bool => is_string($value) && preg_match('/^[\x21-\x7e]{1,120}$/D', $value) === 1;
        if (!is_array($domains) || !$domain($domains['hmac'] ?? null) || !$domain($domains['seal'] ?? null)) throw new InvalidArgumentException('That configuration names no crypto domains (cryptoDomains.hmac and .seal), which its key is used with.');
        $appId = is_string($config['appId'] ?? null) && preg_match('/^[a-zA-Z0-9._-]{1,120}$/D', $config['appId']) ? $config['appId'] : null;
        return ['key' => ['appId' => $appId, 'keyHex' => $keyHex, 'cryptoDomains' => ['hmac' => $domains['hmac'], 'seal' => $domains['seal']]]];
    }

    /** Where an uploaded database waits for importData(), in the app's private folder; the caller removes it. */
    public function importDropPath(string $appId): string
    {
        $private = $this->root($appId) . '/private';
        if (!is_dir($private)) throw new RuntimeException('Install the app before bringing its data', 409);
        // What an import that never finished left (its process ended mid-way): an hour old is no one's now.
        foreach ([...(glob($private . '/import-*.sqlite*') ?: []), ...(glob($private . '/data/importing-*.sqlite*') ?: [])] as $left) {
            if (is_file($left) && !is_link($left) && filemtime($left) < time() - 3600) @unlink($left);
        }
        return $private . '/import-' . bin2hex(random_bytes(8)) . '.sqlite';
    }

    /**
     * A database an app may be given: SQLite's own file, sound, holding only what migrations make
     * (tables and indexes: a trigger or a view would run, or answer, on the app's behalf, and no
     * migration may make one), with no host table but the runner's, and having run only migrations
     * this version of the app lists, each the same file. The runner checks the last again as it starts.
     */
    private static function assertImportableDatabase(string $path, array $manifest, array $files, bool $requireMigrations = true): void
    {
        $head = @file_get_contents($path, false, null, 0, 100);
        if (!is_string($head) || strlen($head) < 100 || substr($head, 0, 16) !== "SQLite format 3\0") throw new InvalidArgumentException('That file is not a SQLite database.');
        // Judged from SQLite's own list of what is in the file before anything in it is read, so no
        // view (one named _migrations, say) runs; read-only, trusting nothing the schema names.
        // Read, then closed, then judged: a connection an exception still referred to kept the
        // file open, and on Windows the upload could then not be removed.
        $check = $objects = $ledger = [];
        $failure = $problem = null;
        $tables = [];
        try {
            $db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
            $db->exec('PRAGMA busy_timeout=1500');
            $db->exec('PRAGMA trusted_schema=OFF');
            $objects = $db->query('SELECT type, name, rootpage, sql FROM sqlite_master')->fetchAll();
            foreach ($objects as $object) {
                $name = (string) $object['name'];
                if ($object['type'] === 'trigger' || $object['type'] === 'view') { $problem = "That database has a {$object['type']} ({$name}), which no app migration makes: it would run on the app's behalf. Bring the database the app's own host kept."; break; }
                if ($object['type'] !== 'table') continue;
                // A virtual table has no pages of its own, whatever its CREATE statement says (and
                // a real table may say "virtual" in a comment or a value).
                if ((int) $object['rootpage'] <= 0) { $problem = "That database has a virtual table ({$name}), which the app host does not support."; break; }
                if (str_starts_with(strtolower($name), 'sqlite_')) {
                    if (!in_array(strtolower($name), self::SQLITE_OWN, true)) { $problem = "That database has a table named as SQLite's own ({$name}), which SQLite never makes."; break; }
                    continue;
                }
                if (str_starts_with($name, '_') && !in_array($name, ['_migrations', '_request_limits', self::RECORD_OUTBOX], true)) { $problem = "That database has a table the host keeps for itself ({$name}), which does not belong to this host."; break; }
                $tables[$name] = true;
            }
            if ($problem === null) {
                $check = $db->query('PRAGMA quick_check')->fetchAll(PDO::FETCH_COLUMN);
                // A table now, if it is there at all: the list above refused every other kind.
                if (isset($tables['_migrations'])) $ledger = $db->query('SELECT name, sha256 FROM _migrations')->fetchAll();
            }
        } catch (\PDOException $error) {
            $failure = $error->getMessage();
        } finally {
            $db = null;
        }
        if ($problem !== null) throw new InvalidArgumentException($problem);
        if ($failure !== null || $check !== ['ok']) throw new InvalidArgumentException('That database could not be read, or is damaged (SQLite\'s check failed). Copy it again from the old site, with the old site stopped.');
        if ($requireMigrations) {
            $wanted = [];
            foreach (is_array($manifest['server']['database']['migrations'] ?? null) ? $manifest['server']['database']['migrations'] : [] as $migration) {
                if (is_string($migration) && is_string($files[$migration] ?? null)) $wanted[$migration] = hash('sha256', $files[$migration]);
            }
            if ($ledger === [] && array_diff(array_keys($tables), ['_migrations', '_request_limits', self::RECORD_OUTBOX]) !== []) {
                throw new InvalidArgumentException('That database has tables but no record of the migrations that made them (_migrations), so it was not created by a compatible app host.');
            }
            foreach ($ledger as $row) {
                $name = (string) $row['name'];
                if (!isset($wanted[$name])) throw new InvalidArgumentException("That database has run a migration this version of the app does not list ({$name}). Upload the version of the app it came from, or a later one.");
                if ($wanted[$name] !== (string) $row['sha256']) throw new InvalidArgumentException("The migration {$name} that made that database is not this version's file of that name.");
            }
        }
    }

    /** Clear host-managed outbox and rate-limit tables in an untrusted restored SQLite file. */
    private static function scrubUntrustedHostTables(string $path): void
    {
        $db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        try {
            $db->exec('PRAGMA busy_timeout=1500; PRAGMA trusted_schema=OFF;');
            $existing = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name IN ('_request_limits', '" . self::RECORD_OUTBOX . "')")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($existing as $tbl) {
                if ($tbl === '_request_limits' || $tbl === self::RECORD_OUTBOX) {
                    $db->exec('DELETE FROM "' . $tbl . '"');
                }
            }
        } finally {
            $db = null;
        }
    }


    /**
     * Inside install(), once the new source is active and before the app starts: the imported
     * key into the configuration, and the imported database in place of the app's. The journal's
     * backups of both are put back if the start that follows fails.
     */
    private function placeImport(string $root, array $import, string $configPath): void
    {
        if (is_array($import['key'] ?? null)) {
            $config = json_decode((string) file_get_contents($configPath), true, 64, JSON_THROW_ON_ERROR);
            $config['keyHex'] = $import['key']['keyHex'];
            $config['cryptoDomains'] = $import['key']['cryptoDomains'];
            $this->writeHostConfig($configPath, json_encode($config, JSON_THROW_ON_ERROR));
        }
        $source = (string) $import['database'];
        $target = $root . '/private/data/application.sqlite';
        self::assertOwnDatabase($target);
        // The app's own page size: a failed start puts the app's database back through SQLite's
        // backup API, which cannot write into a database of another page size once the runner has
        // made it WAL, and the app would be left needing recovery.
        $pageSize = null;
        if (is_file($target)) {
            try { $live = new PDO('sqlite:' . $target, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); $pageSize = (int) $live->query('PRAGMA page_size')->fetchColumn(); }
            finally { $live = null; }
        }
        $placing = $root . '/private/data/importing-' . bin2hex(random_bytes(6)) . '.sqlite';
        try {
            if (!copy($source, $placing) || !$this->sameSize($placing, $source)) throw new RuntimeException('Could not place the imported database');
            try {
                $db = new PDO('sqlite:' . $placing, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                // Its earlier host's queued automation events, if it was a FormLogic: not this site's to deliver.
                if ($db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name=" . $db->quote(self::RECORD_OUTBOX))->fetchColumn()) $db->exec('DELETE FROM ' . self::RECORD_OUTBOX);
                $db->exec('PRAGMA journal_mode=DELETE');
                if ($pageSize !== null && $pageSize > 0 && (int) $db->query('PRAGMA page_size')->fetchColumn() !== $pageSize) {
                    $db->exec('PRAGMA page_size=' . $pageSize);
                    $db->exec('VACUUM');
                }
            } finally {
                $db = null;
            }
            foreach (['-wal', '-shm', '-journal'] as $suffix) if (is_file($target . $suffix)) @unlink($target . $suffix);
            if (!@rename($placing, $target)) throw new RuntimeException('Could not place the imported database');
        } finally {
            foreach (['', '-journal', '-wal', '-shm'] as $suffix) if (is_file($placing . $suffix)) @unlink($placing . $suffix);
        }
    }

    /**
     * $origin: who is installing this version, how, and a line saying what for
     * (['by' => user id, 'how' => one of NativeAppVersions::HOW, 'summary' => text]), kept with
     * the app's history of versions. Nothing else here reads it.
     */
    public function install(string $appId, array $project, int $expectedVersion, ?array $import = null, ?array $origin = null): array
    {
        [$files, $decoded, $manifest, $capabilities] = self::validateProject($project);
        // An app with no backend runs nothing on this server, so a server that cannot start the
        // runner (no proc_open, say) still hosts it.
        if (array_key_exists('server', $manifest) && !$this->available()) throw new RuntimeException('Prepare the native app runtime before importing this project');
        $assets = $project['assets'] ?? [];
        $root = $this->root($appId);
        $database = $root . '/private/data/application.sqlite';
        $this->assertCanRestoreDatabase($database);
        $this->directory($root);
        $this->directory($root . '/private');
        $this->directory($root . '/private/data');
        $this->beforeLock($root, 'install');
        $lock = $this->exclusiveLock($root, 'The app is busy. Try again shortly.', true);
        $operation = bin2hex(random_bytes(8));
        $staging = $root . '/staging-' . $operation;
        $configPath = $root . '/private/config.json';
        $journal = null;
        try {
            // Decided under the lock (FL-S04): an update a terminated process left behind is
            // settled first, then the marker, the version and the identity are checked.
            $this->resolveJournal($root);
            $this->assertNotRecoveryRequired($root, 'Restore the app database before installing another update');
            $this->assertCanRestoreDatabase($database);
            $old = $this->readInstalledProject($appId);
            if (($old['version'] ?? 0) !== $expectedVersion) throw new RuntimeException('The project changed. Reload before importing.', 409);
            // An app that had a backend or a database keeps its identity: its data and keys are
            // held to it. One that had neither kept nothing under it, so it may take a new one.
            $configured = self::configuredIdentity($configPath);
            $identity = self::identity($manifest, $appId, $configured);
            $identityFree = $old !== null && !self::hasBackend($old) && !is_file($database);
            $kept = $old ? self::identity(json_decode($old['files']['manifest.json'], true) ?: [], $appId, $configured) : null;
            // Named, because a manifest with no id does not show the one the app runs under.
            if ($old && $kept !== $identity && !$identityFree) throw new InvalidArgumentException("This app runs as {$kept}, and its data and keys are kept under that identity: give manifest.json that id, or none.");
            // The manifest's own id was held to this where it was read. An app that took a longer
            // one while it had no server block, and now declares none, would keep running under it.
            if (array_key_exists('server', $manifest) && strlen($identity) > self::MAX_BACKEND_IDENTITY) throw new InvalidArgumentException('This app runs as an identity longer than one with a server block can run under (' . self::MAX_BACKEND_IDENTITY . ' characters): its keys are named after it. Give manifest.json a shorter id.');
            // A database whose migrations have run keeps its backend: the runner holds every later
            // version to those migrations, and only a server block can list them.
            if ($old && self::hasBackend($old) && !array_key_exists('server', $manifest) && (json_decode($old['files']['manifest.json'], true)['server']['database']['migrations'] ?? []) !== [] && is_file($database)) {
                throw new InvalidArgumentException('This app has a backend whose database migrations have already run, so a version without its server block cannot replace it. Keep the server block (its migrations listed), or create a new app for a version with no backend.');
            }
            if ($old && ($origin['how'] ?? '') !== 'rollback' && (($manifest['engine'] ?? null) === 2 || ($manifest['container'] ?? null) === true)) {
                self::checkComponentModules($files, $old['files']);
            }
            if ($old) self::assertMigrationsKept($old['files'], $files);
            $this->stageProject($staging, array_merge(self::runnerFiles($files, $manifest, $identity), $decoded));
            // The journal is the durable intent (FL-S03): written before anything active changes,
            // advanced before each phase, so a process that dies leaves a record of how far it got.
            // It names every file the update may create before that file exists, so whichever way
            // the journal is settled retires them all; a backup is only restored from in a phase
            // that follows its completion (the snapshot's, after its health check).
            $hadConfig = is_file($configPath);
            $hadDatabase = is_file($database);
            $journal = ['operation' => $operation, 'startedAt' => gmdate('c'), 'phase' => 'staged', 'firstInstall' => $old === null, 'oldVersion' => (int) ($old['version'] ?? 0), 'newVersion' => $expectedVersion + 1, 'staging' => basename($staging), 'previous' => null, 'snapshot' => $hadDatabase ? 'pre-install-' . $operation . '.sqlite' : null, 'configBackup' => $hadConfig ? 'config.previous-' . $operation . '.json' : null, 'projectBackup' => $old !== null ? 'project.previous-' . $operation . '.json' : null, 'hadConfig' => $hadConfig, 'hadDatabase' => $hadDatabase];
            $this->writeJournal($root, $journal);
            $this->afterPhase($root, 'staged');
            if (!$hadConfig) {
                $config = ['appId' => $identity, 'development' => false, 'keyHex' => bin2hex(random_bytes(32)), 'capabilities' => $capabilities, 'cryptoDomains' => ['hmac' => $identity . ':hmac:v1', 'seal' => $identity . ':seal:v1']];
                $this->writeHostConfig($configPath, json_encode($config, JSON_THROW_ON_ERROR));
                $this->afterStep($root, 'config-created');
            }
            $originalConfig = file_get_contents($configPath);
            if ($originalConfig === false) throw new RuntimeException('Could not read host configuration');
            if ($hadConfig) $this->writeExact($root . '/private/' . $journal['configBackup'], $originalConfig, 0600);
            if ($old !== null) {
                // The exact bytes a rollback of phase migrated puts back if project.json was replaced.
                $installed = file_get_contents($root . '/project.json');
                if ($installed === false) throw new RuntimeException('Could not read the installed project');
                $this->writeExact($root . '/private/' . $journal['projectBackup'], $installed, 0600);
                unset($installed);
            }
            $this->afterStep($root, 'backups-written');
            // ── History hook 1 of 3 (NativeAppVersions): the version this install replaces is laid
            // by and its record written as pending. rollForward() keeps it and rollBack() removes
            // it, both by the journal. Never throws: a history that cannot be written does not
            // stop the install (that one version is then not kept, and the log says so).
            // Source-only saves keep the settings of the installed app. History receives the
            // same effective settings that will be promoted with this version.
            $project['home'] = ($project['home'] ?? $old['home'] ?? false) === true;
            $project['access'] ??= $old['access'] ?? 'members';
            NativeAppVersions::prepare($root, $operation, $old, $project, $files, $decoded, $expectedVersion + 1, $origin);
            $this->advance($root, $journal, 'config-changed');
            $config = json_decode($originalConfig, true, 64, JSON_THROW_ON_ERROR);
            // Owner-authorized updates use the same validated capabilities as a new install.
            // Retain the app identity and cryptographic keys across source updates. The check above
            // lets the identity change only where nothing is held to it (no backend, no database):
            // then the configuration takes the new one, which the runner requires to match.
            $config['capabilities'] = $capabilities;
            $config['enableHostContext'] = true;
            $config['containerPrimaryDatabase'] = 'application.sqlite';
            if ($identityFree && ($config['appId'] ?? null) !== $identity) {
                $config['appId'] = $identity;
                $config['cryptoDomains'] = ['hmac' => $identity . ':hmac:v1', 'seal' => $identity . ':seal:v1'];
            }
            $this->writeHostConfig($configPath, json_encode($config, JSON_THROW_ON_ERROR));
            if ($hadDatabase) {
                $snapshot = $root . '/private/' . $journal['snapshot'];
                self::assertOwnDatabase($database);
                $db = new PDO('sqlite:' . $database, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $db->exec('PRAGMA busy_timeout=1500');
                $db->exec('VACUUM INTO ' . $db->quote($snapshot));
                $db = null;
                $this->afterStep($root, 'snapshot-taken');
                // Checked before the journal leaves this phase: only source-activated and migrated,
                // which follow the check, restore the database from it.
                $this->assertSnapshotHealthy($snapshot);
            }
            $journal['previous'] = is_dir($root . '/app') ? 'previous-' . $journal['oldVersion'] . '-' . $operation : null;
            $this->advance($root, $journal, 'activating');
            if ($journal['previous'] !== null && !rename($root . '/app', $root . '/' . $journal['previous'])) throw new RuntimeException('Could not stage the update');
            if (!rename($staging, $root . '/app')) throw new RuntimeException('Could not activate app source');
            $this->advance($root, $journal, 'source-activated');
            if ($import !== null) $this->placeImport($root, $import, $configPath);
            // This runs the native host's manifest and migration validation, using its real SQLite
            // database. A client-only app has no backend to start, so nothing runs for it.

            $isContainerBackend = is_array($manifest['backend'] ?? null) && !array_is_list($manifest['backend']);
            if (array_key_exists('server', $manifest) || $isContainerBackend) {
                $sharedDbAppId = $this->sharedDatabaseAppId($appId);
                $sharedDataDir = $sharedDbAppId !== null ? $this->root($sharedDbAppId) . '/private/data' : null;
                $health = $this->invoke($root, ['method' => 'GET', 'path' => '/api/meta', 'query' => (object) [], 'body' => (object) [], 'headers' => (object) [], 'client_ip' => '127.0.0.1', 'photos' => false], [], [], false, $isContainerBackend || $sharedDataDir !== null, $sharedDataDir);
                if (($health['status'] ?? 500) !== 200) throw new RuntimeException(self::startupFailure((string) ($health['body']['diagnostic'] ?? ''), $isContainerBackend), 422);
            }
            $this->advance($root, $journal, 'migrated');
            $saved = ['home' => $project['home'], 'version' => $expectedVersion + 1, 'updatedAt' => gmdate('c'), 'files' => $files, 'assets' => $assets, 'access' => $project['access']];
            $this->writeExact($root . '/project.json', json_encode($saved, JSON_THROW_ON_ERROR), 0600);
            $this->afterStep($root, 'project-written');
            $this->advance($root, $journal, 'metadata-promoted');
            $this->rollForward($root, $journal);
            $journal = null;
            return $saved;
        } catch (\Throwable $error) {
            if ($journal !== null) {
                if ($journal['phase'] === 'metadata-promoted') $this->rollForward($root, $journal);
                else $this->rollBack($root, $journal, $error->getMessage());
            } elseif (is_dir($staging)) {
                try { $this->removeStagedSource($root, $staging); } catch (\Throwable $cleanupError) { error_log('Native source cleanup: ' . $cleanupError->getMessage()); }
            }
            throw $error;
        } finally {
            flock($lock, LOCK_UN); fclose($lock);
        }
    }

    private function removeStagedSource(string $root, string $directory): void
    {
        $resolved = realpath($directory);
        if (!$resolved || is_link($directory) || dirname($resolved) !== realpath($root) || !preg_match('/^(staging|previous)-[a-zA-Z0-9-]+$/D', basename($resolved))) throw new RuntimeException('Unexpected staging directory');
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($resolved, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            if ($entry->isLink() || !$entry->isDir()) unlink($entry->getPathname());
            else rmdir($entry->getPathname());
        }
        rmdir($resolved);
    }

    /**
     * Run one app request. $generation, when given, is the project version the caller's access
     * decision was made against: the request is refused (409) if the installation has moved on.
     * $bodyAsWritten: the answer's body keeps the backend's objects as objects, for a caller that
     * sends it on as JSON (the app's page); otherwise it is read as arrays.
     */
    /**
     * $from: 'app' for a request from the app's own page (visitorRequest), 'plugin' for one from a
     * plugin's page (held to the 2 MB its route always had), null for this site's own calls.
     */
    public function request(string $appId, array $request, array $identity = [], array $subscriptions = [], ?int $generation = null, bool $bodyAsWritten = false, ?string $from = null): array
    {
        // The project without its media (runtimeCache), read under the same lock: this call needs its
        // version and its manifest's server block, and decoding every picture and sound for them on
        // each call kept a PHP worker busy with a game's tens of megabytes, where it had no backend.
        [$root, $dbAppId, $dbRoot, $locks] = $this->openWithDatabase($appId, null, false);
        try {
            $project = $this->runtimeCache($root)['project'];
            if ($generation !== null && (int) ($project['version'] ?? 0) !== $generation) throw new RuntimeException('The app was updated while this request was in flight. Reload and try again.', 409);
            if (!self::hasBackend($project)) throw new RuntimeException('This app has no backend', 404);
            if ($from === 'app') $request = self::visitorRequest($project, $request);
            elseif ($from === 'plugin' && strlen(json_encode($request['body'] ?? (object) [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) > 2 * 1024 * 1024) throw new RuntimeException('This request is larger than the app accepts.', 413);
            $sharedDataDir = $dbAppId !== $appId ? $dbRoot . '/private/data' : null;
            return $this->invoke($root, $request, $identity, $subscriptions, $bodyAsWritten, $sharedDataDir !== null, $sharedDataDir);
        }
        finally { self::releaseLocks($locks); }
    }

    /**
     * A request from the app's own page, as SoftN's hosts give it: held to its route's body limit,
     * told whether this server can take photos, and on a photo upload route (`upload: "photo"`)
     * carrying the photo this server redrew (PhotoSanitizer) instead of the person's file, or saying
     * that it was refused, which the backend counts and answers. The image itself goes no further.
     */
    private static function visitorRequest(array $project, array $request): array
    {
        $manifest = json_decode((string) ($project['files']['manifest.json'] ?? ''), true);
        $manifest = is_array($manifest) ? $manifest : [];
        $route = null;
        foreach (is_array($manifest['server']['routes'] ?? null) ? $manifest['server']['routes'] : [] as $candidate) {
            if (is_array($candidate) && ($candidate['path'] ?? null) === ($request['path'] ?? null) && ($candidate['method'] ?? null) === ($request['method'] ?? null)) { $route = $candidate; break; }
        }
        $upload = $route !== null && ($route['upload'] ?? null) === 'photo' && ($request['method'] ?? '') === 'POST';
        // Every other route as before: the 2 MB this site has always taken. A photo route takes what
        // it and the app declare, up to SoftN's 5.6 MB.
        $limit = $upload ? self::uploadLimit($route['maxBodySize'] ?? null, $manifest['config']['server']['maxBodySize'] ?? null) : 2 * 1024 * 1024;
        $size = strlen(json_encode($request['body'] ?? (object) [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        if ($limit === null || $size > $limit) throw new RuntimeException('This request is larger than the app accepts.', 413);
        $request['photos'] = \FormLogic\Support\PhotoSanitizer::available();
        unset($request['upload'], $request['refused'], $request[self::PHOTO_PENDING]);
        if (!$upload) return $request;
        if (!$request['photos']) throw new RuntimeException('Photo uploads need PHP\'s GD extension with JPEG, PNG and WebP support on this server.', 501);
        $body = $request['body'] ?? null;
        $dataUrl = is_object($body) ? ($body->data_url ?? null) : (is_array($body) ? ($body['data_url'] ?? null) : null);
        // Redrawn once the request holds its worker slots (invoke): no more photos are decoded at
        // once than requests run, however many arrive.
        $request[self::PHOTO_PENDING] = $dataUrl;
        $request['body'] = (object) [];
        return $request;
    }

    /** A photo route's body limit (SoftN's softn_body_limit): the smaller of the two declared, at most 5,600,100 bytes; null for a value that is not a size. */
    private static function uploadLimit(mixed $route, mixed $global): ?int
    {
        $declared = [];
        foreach ([$route, $global] as $value) {
            if ($value === null) continue;
            if (is_string($value) && preg_match('/^[0-9]{1,15}$/D', $value)) $value = (int) $value;
            if (!is_int($value) && !(is_float($value) && floor($value) === $value)) return null;
            if ($value < 0) return null;
            $declared[] = (int) $value;
        }
        return $declared === [] ? 5600100 : min(5600100, ...$declared);
    }

    /** @var array<string, string> Request-scoped verified ephemeral sandbox directories keyed by databaseAppId. */
    private static array $sandboxRootOverrides = [];

    /** Bind a verified per-visitor Demo sandbox root directory for `$appId` during the current HTTP request. */
    public static function setSandboxRootOverride(string $appId, string $sandboxDir): void
    {
        if ($appId !== '' && $sandboxDir !== '' && is_dir($sandboxDir) && !is_link($sandboxDir)) {
            self::$sandboxRootOverrides[$appId] = $sandboxDir;
        }
    }

    /** Clear all request-scoped Demo sandbox overrides. */
    public static function clearSandboxRootOverrides(): void
    {
        self::$sandboxRootOverrides = [];
    }

    /** Return the active verified Demo sandbox root for `$appId`, if any. */
    public static function sandboxRootOverride(string $appId): ?string
    {
        return self::$sandboxRootOverrides[$appId] ?? null;
    }

    /** True while any request-scoped Demo sandbox override is active. */
    public static function hasSandboxRootOverrides(): bool
    {
        return self::$sandboxRootOverrides !== [];
    }

    /**
     * Run $use with a connection to the app's database, under the shared management lock, as the
     * runner works on it: for the host's own steps around a request (NativePhoneVerification).
     *
     * @template T
     * @param callable(PDO): T $use
     * @return T
     */
    public function withDatabase(string $appId, callable $use, bool $requirePrimary = false): mixed
    {
        $dbAppId = $this->databaseAppId($appId);
        if ($requirePrimary && ($appId !== $dbAppId || self::hasSandboxRootOverrides())) {
            throw new RuntimeException('Independent primary required', 409);
        }
        if (($sandboxRoot = self::sandboxRootOverride($dbAppId)) !== null) {
            $path = $sandboxRoot . '/private/data/application.sqlite';
            if (!is_file($path)) throw new RuntimeException('This demo sandbox has no database yet', 409);
            self::assertOwnDatabase($path);
            $db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $db->exec('PRAGMA trusted_schema=OFF; PRAGMA cell_size_check=ON; PRAGMA busy_timeout=5000');
            try { return $use($db); } finally { $db = null; }
        }
        [$root, $lock] = $this->openShared($dbAppId, null, false);
        if ($lock === null) throw new RuntimeException('Native app not found', 404);
        try {
            $path = $root . '/private/data/application.sqlite';
            if (!is_file($path)) throw new RuntimeException('This app has no database yet', 409);
            self::assertOwnDatabase($path);
            $db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $db->exec('PRAGMA trusted_schema=OFF; PRAGMA cell_size_check=ON; PRAGMA busy_timeout=5000');
            try { return $use($db); } finally { $db = null; }
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    /**
     * Read non-hidden table schemas (`[table => NativeRecordStore::schema($table)]`) for `$appId`
     * (following any shared database link). Returns empty array if no database exists yet.
     *
     * @return array<string, array{fields: list<array<string, mixed>>, primaryKey: list<string>, canCreate: bool}>
     */
    public function tableSchemas(string $appId): array
    {
        $dbAppId = $this->databaseAppId($appId);
        if (($sandboxRoot = self::sandboxRootOverride($dbAppId)) !== null) {
            $path = $sandboxRoot . '/private/data/application.sqlite';
            if (!is_file($path) || self::linkedDatabase($path)) return [];
            $store = NativeRecordStore::open($path, readSnapshot: true, busyTimeout: 1500);
            try {
                $out = [];
                foreach ($store->tables() as $table) {
                    $out[$table] = $store->schema($table);
                }
                return $out;
            } finally {
                $store->close();
            }
        }
        try {
            [$root, $lock] = $this->openShared($dbAppId, null, false);
        } catch (RuntimeException) {
            return [];
        }
        if ($lock === null) return [];
        try {
            $path = $root . '/private/data/application.sqlite';
            if (!is_file($path) || self::linkedDatabase($path)) return [];
            $store = NativeRecordStore::open($path, readSnapshot: true, busyTimeout: 1500);
            try {
                $out = [];
                foreach ($store->tables() as $table) {
                    $out[$table] = $store->schema($table);
                }
                return $out;
            } finally {
                $store->close();
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * ── History (NativeAppVersions) ── Run $use on the installation's folder for the app's
     * history of versions, as every other read of an installation runs: under the shared
     * management lock, after an update a terminated process left unfinished is settled. An
     * install holds that lock exclusively from before it prepares its record to after it commits
     * it, so nothing run here falls between the two. $use is given the folder and the installed
     * project without its media.
     *
     * @template T
     * @param callable(string, array<string, mixed>): T $use
     * @return T
     */
    public function withHistory(string $appId, callable $use): mixed
    {
        [$root, $lock] = $this->openShared($appId, null, false);
        if ($lock === null) throw new RuntimeException('Native app not found', 404);
        try { return $use($root, $this->runtimeCache($root)['project']); }
        finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    /** The installed app's manifest, as its source holds it now. */
    public function installedManifest(string $appId): array
    {
        $text = @file_get_contents($this->root($appId) . '/app/manifest.json');
        $manifest = is_string($text) ? json_decode($text, true) : null;
        return is_array($manifest) ? $manifest : [];
    }

    /**
     * FormLogic's own small settings for an installed app, kept in its private folder beside its keys
     * (never the app's configuration, which the runner reads): a name such as a plugin's app
     * settings (`plugin-….json`, PluginAppSettings).
     */
    public function readPrivateFile(string $appId, string $name): ?string
    {
        $path = $this->privateFile($appId, $name);
        if (!is_file($path) || is_link($path)) return null;
        $text = @file_get_contents($path);
        return is_string($text) ? $text : null;
    }

    public function writePrivateFile(string $appId, string $name, string $text): void
    {
        $path = $this->privateFile($appId, $name);
        if (!is_dir(dirname($path)) || !is_file($this->root($appId) . '/project.json')) throw new RuntimeException('Install the app before changing its settings', 409);
        $this->writeExact($path, $text, 0600);
    }

    public function removePrivateFile(string $appId, string $name): void
    {
        $path = $this->privateFile($appId, $name);
        if (is_file($path) && !@unlink($path)) throw new RuntimeException('Could not remove the setting');
    }

    /**
     * The names of an installed app's private files (as readPrivateFile() takes them) that start
     * with $prefix, in order: all of a kind of FormLogic's settings, such as every plugin's.
     *
     * @return list<string>
     */
    public function privateFileNames(string $appId, string $prefix): array
    {
        if (!preg_match('/^[a-z][a-z0-9-]{0,30}$/D', $prefix)) throw new InvalidArgumentException('Invalid private setting name');
        $folder = $this->root($appId) . '/private';
        $names = [];
        foreach (is_dir($folder) ? (scandir($folder) ?: []) : [] as $name) {
            if (str_starts_with($name, $prefix) && preg_match('/^[a-z][a-z0-9-]{0,30}\.json$/D', $name) && $name !== 'config.json'
                && is_file($folder . '/' . $name) && !is_link($folder . '/' . $name)) $names[] = $name;
        }
        sort($names);
        return $names;
    }

    /**
     * Remove one of FormLogic's private files from every installed app that has it, and the lock
     * beside it: a plugin removed from the site takes each app's settings for it along. How many.
     */
    public function removePrivateFileEverywhere(string $name): int
    {
        if (!preg_match('/^[a-z][a-z0-9-]{0,30}\.json$/D', $name) || $name === 'config.json') throw new InvalidArgumentException('Invalid private setting name');
        $root = $this->storageRoot();
        $removed = 0;
        foreach (is_dir($root) ? (scandir($root) ?: []) : [] as $folder) {
            if (!preg_match('/^[0-9a-f]{64}$/D', $folder)) continue;
            $path = $root . '/' . $folder . '/private/' . $name;
            if (is_file($path) && !is_link($path) && @unlink($path)) $removed++;
            $lock = substr($path, 0, -5) . '.lock';
            if (is_file($lock) && !is_link($lock)) @unlink($lock);
        }
        return $removed;
    }

    /**
     * Run $work holding an exclusive lock on one of an installed app's private files (a `.lock`
     * beside it), so a read-modify-write of it is never interleaved with another's.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function withPrivateFileLock(string $appId, string $name, callable $work): mixed
    {
        $path = $this->privateFile($appId, $name);
        if (!is_dir(dirname($path))) throw new RuntimeException('Install the app before changing its settings', 409);
        $lock = @fopen(substr($path, 0, -5) . '.lock', 'c');
        if ($lock === false) throw new RuntimeException('Could not lock the setting');
        try {
            if (!flock($lock, LOCK_EX)) throw new RuntimeException('Could not lock the setting');
            return $work();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function privateFile(string $appId, string $name): string
    {
        if (!preg_match('/^[a-z][a-z0-9-]{0,30}\.json$/D', $name) || $name === 'config.json') throw new InvalidArgumentException('Invalid private setting name');
        return $this->root($appId) . '/private/' . $name;
    }


    /**
     * Deliver committed events only. Failed delivery leaves the event available for retry.
     * $deliver(id, event, data, bindings, readRow) is called for each, in order, and the event is
     * acknowledged when it returns. readRow(table, column, value) reads the whole current row from
     * the app's database on this dispatcher's own connection (an event carries only a preview: 40
     * columns, text cut at 400 characters), or null when there is none.
     */
    public function dispatchRecordEvents(string $appId, callable $deliver, int $limit = 100): int
    {
        $dbAppId = $this->databaseAppId($appId);
        $path = $this->root($dbAppId) . '/private/data/application.sqlite';
        if (!is_file($path)) return 0;
        try { [$root, $manage] = $this->openShared($dbAppId, null, false); }
        catch (RuntimeException $busy) { if ($busy->getCode() === 409) return 0; throw $busy; }
        if ($manage === null) return 0;
        $dispatch = fopen($root . '/private/events.lock', 'c');
        try {
            // The database is checked again under the lock: settling an unfinished first install
            // removes it, and opening it here would create an empty one in its place.
            if (!$dispatch || !flock($dispatch, LOCK_EX | LOCK_NB) || !is_file($path) || self::linkedDatabase($path)) return 0;
            $store = NativeRecordStore::open($path);
            try { return $store->dispatchEvents($deliver, $limit); }
            finally { $store->close(); }
        } finally {
            foreach ([$dispatch, $manage] as $lock) if (is_resource($lock)) { flock($lock, LOCK_UN); fclose($lock); }
        }
    }

    /** The app root whose worker slots withSlots() holds now: invoke() takes none of its own for it. */
    private ?string $heldRoot = null;

    /** Whether the runtime itself ended the last run uncommitted (lastRunRolledBack()). */
    private bool $lastRolledBack = false;

    /**
     * Whether the last request this service ran was ended by the runtime itself, so committed
     * nothing: its handler threw or failed a host call and was rolled back, or it never got as far
     * as its handler. Read from the runner's error channel (saysRolledBack()), which the app's code
     * cannot write to; never from the app's answer, which the app writes (NativeAppCharges gives a
     * charge back on it).
     */
    public function lastRunRolledBack(): bool
    {
        return $this->lastRolledBack;
    }

    /**
     * The startup stages a runner names that end before a handler can run, in the order both bundled
     * runners pass them (SoftN v0.0.38: request-worker.mjs, and softn-runner's worker.rs): a run
     * that stopped in one of them committed nothing of the app's. `request_integration`, the stage
     * after them, is left out: under Node it lasts through the handler and what follows its COMMIT
     * (the engine's dispose, the answer being written), so it says nothing about what was committed.
     * A stage a later SoftN adds is not here either, until it is read and found to end before the
     * handler.
     */
    public const STAGES_BEFORE_HANDLER = [
        'configuration_read', 'configuration_values', 'bundle_directory', 'manifest_read', 'application_identity',
        'application_capabilities', 'crypto_domains', 'route_configuration', 'application_source', 'data_directory',
        'request_input', 'database_open', 'database_lock', 'database_migrations', 'migration_stopped', 'request_limits',
        'record_events', 'wasm_initialization',
    ];

    /**
     * Whether a runner's error output carries the runtime's own word that the run committed nothing:
     * its `softn: handler <name>: …` line, written as it rolls back a handler that threw or failed a
     * host call, or a `softn: startup stage <stage>: …` line naming a stage that ends before the
     * handler (STAGES_BEFORE_HANDLER). Any other line, `softn: startup stage request_integration`
     * among them, is not that word: the run may have committed, and a paid charge is kept (a retry
     * is told it is paid already).
     */
    public static function saysRolledBack(string $errors): bool
    {
        return preg_match('/^softn: (?:handler |startup stage (?:' . implode('|', self::STAGES_BEFORE_HANDLER) . '): )/m', $errors) === 1;
    }

    /**
     * Run $work with one of the app's worker slots, and one of the site's, held from start to end:
     * every request $work makes runs in them (NativeAppCharges: both runs of a charge, so a debit is
     * never followed by a second run turned away busy). Waits up to three seconds for them, as a
     * request does, and throws 429 when none frees.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function withSlots(string $appId, callable $work): mixed
    {
        $root = $this->root($appId);
        if ($this->heldRoot === $root) return $work();
        $slots = $this->takeSlots($root);
        $this->heldRoot = $root;
        try {
            return $work();
        } finally {
            $this->heldRoot = null;
            $this->releaseSlots($slots);
        }
    }

    /**
     * The accounts this service has been told own an app, by the app's root (ownedBy).
     *
     * @var array<string, string>
     */
    private array $owners = [];

    /**
     * Whose app this is, for the workers one account may hold at once (takeSlots). This service
     * keeps apps by their id and knows nothing of accounts, so whoever serves an app and knows its
     * owner says so before it asks for a worker: the app's own page and its API, a flow that calls
     * the app, a member's plugin. The answer is kept beside the worker locks, so a request that
     * comes with no owner to name (a delivery from a worker, a version restored) is counted for
     * the same account. An app nobody has named an owner for has no account's share to be held
     * to, only its own.
     */
    public function ownedBy(string $appId, string $ownerId): void
    {
        if ($ownerId === '') return;
        $root = $this->root($appId);
        // Never the id itself in a file's name: what an account is called is not this folder's to say.
        $account = substr(hash('sha256', $ownerId), 0, 32);
        if (($this->owners[$root] ?? null) === $account) return;
        $this->owners[$root] = $account;
        $note = dirname($root) . '/.runtime-slots/' . basename($root) . '.owner';
        if (is_file($note) && @file_get_contents($note) === $account) return;
        try {
            $this->directory(dirname($note));
            $pending = $note . '.pending-' . bin2hex(random_bytes(6));
            // Renamed into place, so a request reading it at this moment reads a whole note or the last one.
            if (@file_put_contents($pending, $account) === false || !@rename($pending, $note)) @unlink($pending);
        } catch (\Throwable) {
            // Storage that cannot be written to refuses the request that follows, in its own words.
        }
    }

    /** The account an app's root was last said to belong to (ownedBy), or null when nobody has said. */
    private function ownerOf(string $root): ?string
    {
        if (isset($this->owners[$root])) return $this->owners[$root];
        $note = dirname($root) . '/.runtime-slots/' . basename($root) . '.owner';
        $account = is_file($note) ? @file_get_contents($note) : false;
        return is_string($account) && preg_match('/^[a-f0-9]{32}$/D', $account) === 1 ? $account : null;
    }

    /**
     * How many of the site's $workers one account's apps may hold between them, or 0 for no share
     * of an account's own. NATIVE_WORKERS_PER_OWNER says: a number (at most the workers there
     * are), or 0 for a site that hosts one account's apps and wants all of them for it. Unset, or
     * anything else: every worker but one, so one is always left for another account's app; a
     * site with a single worker has none to leave, and no share.
     */
    private static function ownerShare(int $workers): int
    {
        $set = Environment::nonEmpty('NATIVE_WORKERS_PER_OWNER');
        $asked = $set === null ? false : filter_var($set, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $share = $asked === false ? $workers - 1 : $asked;
        // Every worker is no share at all, and there is nothing to count.
        return $share >= $workers ? 0 : $share;
    }

    /**
     * One of the app's worker slots, one of its account's and one of the site's, waiting up to three
     * seconds for them: most requests run in well under a second, so a burst (a screen loading four
     * lists at once) is served, not answered busy. An app or an account already holding its share
     * waits for one of its own to finish, and is answered busy like any other when none does.
     *
     * @return list<resource|null>
     */
    private function takeSlots(string $root): array
    {
        $slots = dirname($root) . '/.runtime-slots';
        $this->directory($slots);
        $take = static function (string $prefix, int $count) use ($slots) {
            for ($index = 0; $index < $count; $index++) {
                $candidate = fopen($slots . '/' . $prefix . $index . '.lock', 'c');
                if ($candidate && flock($candidate, LOCK_EX | LOCK_NB)) return $candidate;
                if ($candidate) fclose($candidate);
            }
            return null;
        };
        $appSlot = null;
        $ownerSlot = null;
        $slot = null;
        $workers = filter_var(Environment::nonEmpty('NATIVE_WORKERS'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $workers = min(self::MAX_WORKERS, $workers === false ? self::WORKERS : $workers);
        $perApp = filter_var(Environment::nonEmpty('NATIVE_WORKERS_PER_APP'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $perApp = min($workers, $perApp === false ? self::WORKERS_PER_APP : $perApp);
        $perOwner = self::ownerShare($workers);
        $owner = $perOwner > 0 ? $this->ownerOf($root) : null;
        $waitUntil = microtime(true) + 3;
        while (true) {
            $appSlot ??= $take(basename($root) . '-', $perApp);
            if ($appSlot && $owner !== null) $ownerSlot ??= $take('owner-' . $owner . '-', $perOwner);
            if ($appSlot && ($owner === null || $ownerSlot)) $slot = $take('', $workers);
            if ($slot || microtime(true) >= $waitUntil) break;
            usleep(50000);
        }
        if (!$slot) {
            $this->releaseSlots([$appSlot, $ownerSlot]);
            throw new RuntimeException('The native host is busy. Try again shortly.', 429);
        }
        return [$slot, $appSlot, $ownerSlot];
    }

    /** @param list<resource|null> $slots */
    private function releaseSlots(array $slots): void
    {
        foreach ($slots as $lock) {
            if (is_resource($lock)) { flock($lock, LOCK_UN); fclose($lock); }
        }
    }

    /**
     * Dispatch one sandboxed SoftN v2 Container HTTP request through Node `runner.mjs` ->
     * `container-backend.mjs` (ZIPP WASM safe-sandbox + `private/data/application.sqlite` +
     * verified `SOFTN_HOST_CONTEXT`). When `$appId` shares another app's database or `$subscriptions`
     * is non-empty, routes through `bin/shared-native-runner.mjs` so shared DBs and container
     * record-event diff capture work seamlessly.
     *
     * @return array{status: int, headers: list<array{0: string, 1: string}>, bodyBase64: string}
     */
    public function containerRequest(string $appId, array $request, array $identity = [], ?int $generation = null, array $subscriptions = [], bool $requirePrimary = false): array
    {
        [$root, $dbAppId, $dbRoot, $locks] = $this->openWithDatabase($appId, null, false);
        try {
            if ($requirePrimary && ($appId !== $dbAppId || self::hasSandboxRootOverrides())) {
                throw new RuntimeException('Independent primary required', 409);
            }
            $project = $this->runtimeCache($root)['project'];
            if ($generation !== null && (int) ($project['version'] ?? 0) !== $generation) throw new RuntimeException('The app was updated while this request was in flight. Reload and try again.', 409);
            if (!self::hasContainerBackend($project)) throw new RuntimeException('This app has no container backend', 404);
            // What the app's own .htaccess refuses is answered here, and no worker is asked for.
            if (($refused = self::refusedByHtaccess($project, $request)) !== null) return $refused;
            $sharedDataDir = $dbAppId !== $appId ? $dbRoot . '/private/data' : null;
            $containerIdentity = self::normalizeContainerIdentity($identity);
            return $this->invokeContainer($root, self::withCallerHeaders($request, $containerIdentity), $containerIdentity, $subscriptions, $sharedDataDir);
        } finally {
            self::releaseLocks($locks);
        }
    }

    /**
     * The `host` and `https` of a container request, from the address this site is reached by
     * (an origin, or the site's configured URL): the name with its port when that is not the
     * scheme's own, and whether the scheme is https. Without them the runner tells a PHP backend
     * it is http://localhost, and every absolute link the backend writes says so. For a caller
     * that has no request in hand (a flow run in the cloud) or is not a controller (a member's
     * plugin); the app's page and its API read them from the request. Nothing for no address, so
     * the request is as it was.
     *
     * @return array{}|array{host: string, https: bool}
     */
    public static function containerAddress(string $address): array
    {
        $parts = parse_url(trim($address));
        if (!is_array($parts)) return [];
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || !in_array($scheme, ['http', 'https'], true) || preg_match('/^[a-z0-9.\-\[\]:]+$/', $host) !== 1) return [];
        $port = $parts['port'] ?? null;
        $ownPort = $port === null || $port === ($scheme === 'https' ? 443 : 80);
        return ['host' => $host . ($ownPort ? '' : ':' . $port), 'https' => $scheme === 'https'];
    }

    /**
     * Expose verified FormLogic identity fields both at the top level (`userId`, `roleId`, `appId`,
     * `authenticated`) where `container-backend.mjs` reads them AND under `formlogic` for callers
     * expecting the nested shape.
     *
     * @param array<string, mixed> $identity
     * @return array<string, mixed>
     */
    private static function normalizeContainerIdentity(array $identity): array
    {
        $nested = is_array($identity['formlogic'] ?? null) ? $identity['formlogic'] : [];
        $flat = $identity;
        foreach (['appId', 'userId', 'roleId', 'userRole', 'authenticated', 'via'] as $k) {
            if (!array_key_exists($k, $flat) && array_key_exists($k, $nested)) {
                $flat[$k] = $nested[$k];
            }
        }
        if (!array_key_exists('authenticated', $flat) && !empty($flat['userId'])) {
            $flat['authenticated'] = true;
        }
        return $flat;
    }

    /**
     * Who is calling, under the names SoftN's own apps read it by (`x-softn-user-id`, `-role-id`
     * and `-app-id`), beside the `x-formlogic-*` ones the runner writes. The business apps take a
     * request without them for a visitor trying the app out alone in a browser, whose workspace it
     * is, so every member, and anyone the app's API lets in, was given the owner's rights. They are
     * always said here, and never by the caller: a caller nobody signed in is a visitor.
     *
     * @param array<string, mixed> $request
     * @param array<string, mixed> $identity from normalizeContainerIdentity()
     * @return array<string, mixed>
     */
    private static function withCallerHeaders(array $request, array $identity): array
    {
        $said = static fn(string $key): string => is_scalar($identity[$key] ?? null) ? (string) $identity[$key] : '';
        $user = $said('userId');
        $caller = [
            'x-softn-user-id' => $user !== '' ? $user : 'visitor',
            // (a member whose role is not known is a member: an empty role reads as the owner's)
            'x-softn-role-id' => $user === '' ? 'visitor' : ($said('roleId') !== '' ? $said('roleId') : 'member'),
            'x-softn-app-id' => $said('appId'),
        ];
        // The two shapes a caller hands headers over in: pairs, or a map.
        $sent = is_object($request['headers'] ?? null) ? get_object_vars($request['headers']) : (array) ($request['headers'] ?? []);
        $pairs = [];
        foreach ($sent as $name => $value) {
            [$name, $value] = is_array($value) ? [$value[0] ?? '', $value[1] ?? ''] : [$name, $value];
            if (!is_scalar($name) || preg_match('/^x[-_]softn[-_](user|role|app)([-_]|$)/i', trim((string) $name)) === 1) continue;
            $pairs[] = [(string) $name, $value];
        }
        foreach ($caller as $name => $value) if ($value !== '') $pairs[] = [$name, $value];
        return ['headers' => $pairs] + $request;
    }

    private function invoke(string $root, array $request, array $identity = [], array $subscriptions = [], bool $bodyAsWritten = false, bool $nodeOnly = false, ?string $sharedDataDir = null): array
    {
        $protocol = json_decode((string) file_get_contents($this->runtime() . '/host-protocol.json'), true);
        if ($subscriptions && (!is_file($this->runtime() . '/record-events.mjs') || ($protocol['recordEvents'] ?? null) !== self::RECORD_EVENTS_PROTOCOL)) throw new RuntimeException('Update the native runtime to enable record automations', 503);
        $useSharedRunner = $sharedDataDir !== null;
        $runner = ($nodeOnly || $useSharedRunner) ? null : $this->runnerBinary();
        if ($runner === null) $this->assertNodeMeetsMinimum(is_array($protocol) ? $protocol : null);
        $base = $root . '/private/request-' . bin2hex(random_bytes(12));
        $input = json_encode($request, JSON_THROW_ON_ERROR);
        if (strlen($input) > 6000000) throw new InvalidArgumentException('Request exceeds the native host limit');
        $process = null;
        // Bound concurrent native workers across every app in this storage root: a request takes a
        // slot of its own, unless withSlots() holds one for this app already.
        $slots = $this->heldRoot === $root ? [] : $this->takeSlots($root);
        $this->lastRolledBack = false;
        $answered = false;
        try {
            // A photo is redrawn here, with the slots held (visitorRequest): what is not taken is a
            // refusal the backend counts and answers.
            if (array_key_exists(self::PHOTO_PENDING, $request)) {
                $dataUrl = $request[self::PHOTO_PENDING];
                unset($request[self::PHOTO_PENDING]);
                try { $request['upload'] = \FormLogic\Support\PhotoSanitizer::sanitize($dataUrl); }
                catch (\RuntimeException) { $request['refused'] = 'photo'; }
                unset($dataUrl);
                $input = json_encode($request, JSON_THROW_ON_ERROR);
            }
            file_put_contents($base . '.in', $input);
            unset($input);
            $node = $this->nodeBinary();
            // Only the allowlisted variables reach the runtime (see NODE_ENV_ALLOWLIST); the
            // SOFTN_* values are the whole host context the worker reads.
            // An operator's cap on what one worker may use; the runner's own limit otherwise.
            $memory = Environment::nonEmpty('SOFTN_RUNNER_MEMORY_MB');
            $hostEnv = [
                'SOFTN_BACKEND_ROOT' => $root,
                'SOFTN_HOST_CONTEXT' => json_encode($identity, JSON_THROW_ON_ERROR),
                'SOFTN_RECORD_EVENTS' => json_encode($subscriptions, JSON_THROW_ON_ERROR),
            ];
            if ($useSharedRunner) {
                $hostEnv['SOFTN_DATA_ROOT'] = $sharedDataDir;
                $hostEnv['SOFTN_RUNTIME_DIR'] = $this->runtime();
            }
            if ($memory !== null) $hostEnv['SOFTN_RUNNER_MEMORY_MB'] = $memory;
            $env = self::nodeEnvironment(getenv(), $hostEnv);
            $command = $runner !== null
                ? [$runner]
                : ($useSharedRunner ? self::sharedRunnerCommand($node) : self::runnerCommand($node, $this->runtime()));
            $process = proc_open($command, [0 => ['file', $base . '.in', 'r'], 1 => ['file', $base . '.out', 'w'], 2 => ['file', $base . '.err', 'w']], $pipes, $root, $env, ['bypass_shell' => true]);
            // Coded: it never ran, so it committed nothing (NativeAppCharges gives a charge back for it).
            if (!is_resource($process)) throw new RuntimeException('Native runtime could not start', 503);
            $deadline = microtime(true) + 25;
            do {
                $status = proc_get_status($process);
                if (!$status['running']) break;
                if (microtime(true) >= $deadline) { proc_terminate($process); throw new RuntimeException('Native request timed out'); }
                usleep(20000);
            } while (true);
            // The runtime's own word, out of the app's reach, that it rolled this run back (lastRunRolledBack).
            $errors = is_file($base . '.err') ? (string) file_get_contents($base . '.err', false, null, 0, 16384) : '';
            $this->lastRolledBack = self::saysRolledBack($errors);
            $output = is_file($base . '.out') ? file_get_contents($base . '.out', false, null, 0, 3200000) : '';
            $result = json_decode($output, true);
            if (!is_array($result) || !is_int($result['status'] ?? null) || !array_key_exists('body', $result)) throw new RuntimeException('Native runtime returned no response');
            // For the app's own page, the body as the backend wrote it: read as arrays, `{}` and
            // `[]` are one, and an empty object reached the page as a list.
            if ($bodyAsWritten) $result['body'] = json_decode($output, false, 512, JSON_THROW_ON_ERROR)->body;
            $answered = true;
            return $result;
        } finally {
            if (is_resource($process)) proc_close($process);
            $this->releaseSlots($slots);
            // A visitor gets a general error, so this is all anyone will have to go on.
            if (!$answered && is_file($base . '.err') && filesize($base . '.err') > 0) {
                error_log('Native runner failed in ' . basename($root) . ': ' . file_get_contents($base . '.err', false, null, 0, 4096));
            }
            foreach (['.in', '.out', '.err'] as $suffix) if (is_file($base . $suffix)) unlink($base . $suffix);
        }
    }

    /**
     * Execute one v2 container backend HTTP request via Node `runner.mjs` -> `container-backend.mjs`
     * (or `bin/shared-native-runner.mjs` when using a shared DB or capturing record events).
     *
     * @return array{status: int, headers: list<array{0: string, 1: string}>, bodyBase64: string}
     */
    private function invokeContainer(string $root, array $request, array $identity = [], array $subscriptions = [], ?string $sharedDataDir = null): array
    {
        $protocol = json_decode((string) file_get_contents($this->runtime() . '/host-protocol.json'), true);
        if (!is_file($this->runtime() . '/container-backend.mjs')) {
            throw new RuntimeException('Update the native runtime to enable container backends', 503);
        }
        $this->assertNodeMeetsMinimum(is_array($protocol) ? $protocol : null);
        $base = $root . '/private/request-' . bin2hex(random_bytes(12));
        $input = json_encode($request, JSON_THROW_ON_ERROR);
        if (strlen($input) > 7800000) throw new InvalidArgumentException('Request exceeds the native host limit');
        $process = null;
        $slots = $this->heldRoot === $root ? [] : $this->takeSlots($root);
        $this->lastRolledBack = false;
        $answered = false;
        $useSharedRunner = $sharedDataDir !== null || $subscriptions !== [] || strlen($input) > 5900000;
        $captureLock = null;
        try {
            if ($subscriptions !== [] && in_array(strtoupper((string) ($request['method'] ?? 'GET')), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                $lockDir = $sharedDataDir !== null ? dirname($sharedDataDir) : $root . '/private';
                $captureLock = @fopen($lockDir . '/container-events.lock', 'c');
                if (is_resource($captureLock)) flock($captureLock, LOCK_EX);
            }
            file_put_contents($base . '.in', $input);
            unset($input);
            $node = $this->nodeBinary();
            $memory = Environment::nonEmpty('SOFTN_RUNNER_MEMORY_MB');
            $hostEnv = [
                'SOFTN_BACKEND_ROOT' => $root,
                'SOFTN_HOST_CONTEXT' => json_encode($identity, JSON_THROW_ON_ERROR),
                'SOFTN_RECORD_EVENTS' => json_encode($subscriptions, JSON_THROW_ON_ERROR),
            ];
            if ($useSharedRunner) {
                $hostEnv['SOFTN_RUNTIME_DIR'] = $this->runtime();
                if ($sharedDataDir !== null) {
                    $hostEnv['SOFTN_DATA_ROOT'] = $sharedDataDir;
                }
            }
            if ($memory !== null) $hostEnv['SOFTN_RUNNER_MEMORY_MB'] = $memory;
            $env = self::nodeEnvironment(getenv(), $hostEnv);
            $command = $useSharedRunner
                ? self::sharedRunnerCommand($node)
                : self::runnerCommand($node, $this->runtime());
            $process = proc_open($command, [0 => ['file', $base . '.in', 'r'], 1 => ['file', $base . '.out', 'w'], 2 => ['file', $base . '.err', 'w']], $pipes, $root, $env, ['bypass_shell' => true]);
            if (!is_resource($process)) throw new RuntimeException('Native runtime could not start', 503);
            $deadline = microtime(true) + 25;
            do {
                $status = proc_get_status($process);
                if (!$status['running']) break;
                if (microtime(true) >= $deadline) { proc_terminate($process); throw new RuntimeException('Native request timed out'); }
                usleep(20000);
            } while (true);
            $output = is_file($base . '.out') ? file_get_contents($base . '.out', false, null, 0, 8000000) : '';
            $result = self::containerAnswer((string) $output);
            if ($result === null) throw new RuntimeException('Native container runtime returned no response');
            // A failure the runner itself answered for says why on its error stream: left as
            // unanswered here, so that is logged below, as it was when this was thrown.
            $answered = !$result['own'] || $result['status'] < 500;
            unset($result['own']);
            return $result;
        } finally {
            if (is_resource($process)) proc_close($process);
            if (is_resource($captureLock)) { flock($captureLock, LOCK_UN); fclose($captureLock); }
            $this->releaseSlots($slots);
            if (!$answered && is_file($base . '.err') && filesize($base . '.err') > 0) {
                error_log('Native container runner failed in ' . basename($root) . ': ' . file_get_contents($base . '.err', false, null, 0, 4096));
            }
            foreach (['.in', '.out', '.err'] as $suffix) if (is_file($base . $suffix)) unlink($base . $suffix);
        }
    }

    /**
     * What the container runner wrote, as the response every caller reads. The backend's own
     * answer is `{status, headers, bodyBase64}`. The runner's own is `{status, body}`: what
     * /api/meta says, and every refusal it makes before the backend runs (a busy database, a
     * backend that could not start, a budget spent). That one is a JSON response too, as SoftN's
     * PHP host serves it, so the code a client retries on (`database_busy`) and the stage a
     * failure names reach the app instead of a general error. `own` says which it was.
     *
     * @return array{status: int, headers: list<array{0: string, 1: string}>, bodyBase64: string, own: bool}|null
     */
    public static function containerAnswer(string $output): ?array
    {
        $result = json_decode($output, true);
        if (!is_array($result) || !is_int($result['status'] ?? null)) return null;
        if (is_array($result['headers'] ?? null) && is_string($result['bodyBase64'] ?? null)) {
            return ['status' => $result['status'], 'headers' => $result['headers'], 'bodyBase64' => $result['bodyBase64'], 'own' => false];
        }
        if (!array_key_exists('body', $result) || $result['status'] < 200 || $result['status'] > 599) return null;
        // Read again as objects: read as arrays, a body's `{}` and `[]` are one.
        $body = json_encode(json_decode($output, false)->body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($body === false) return null;
        return ['status' => $result['status'], 'headers' => [['content-type', 'application/json; charset=utf-8']], 'bodyBase64' => base64_encode($body), 'own' => true];
    }

    /**
     * Browse the same database used by ZIPP; host metadata and auth secrets are excluded from the table view.
     *
     * $options is what the data manager asks beyond a table and an offset. With no table,
     * `summary` adds each table's row count, the database's size and how many tables are not
     * listed. With one, `view` => 'structure' answers how the table is made, and `limit`, `sort`,
     * `dir`, `q` and `filter` are NativeRecordStore::browse()'s. Null is the answer as it was
     * before the data manager, for a caller that reads rows and nothing else (the AI's tool:
     * a page of stamps is some 1,500 tokens no model has a use for).
     */
    public function records(string $appId, ?string $table = null, int $offset = 0, ?int $generation = null, ?array $options = null): array
    {
        $dbAppId = $this->databaseAppId($appId);
        if (($sandboxRoot = self::sandboxRootOverride($dbAppId)) !== null) {
            if (!is_file($sandboxRoot . '/private/data/application.sqlite')) {
                if ($table !== null) throw new RuntimeException('Demo sandbox database not found', 404);
                return ['installed' => true, 'tables' => [], 'backend' => true];
            }
            $sandboxDb = $sandboxRoot . '/private/data/application.sqlite';
            $answer = $this->readRecords($sandboxRoot, $table, $offset, $options ?? [], hash('sha256', 'demo-sandbox-rev|' . $sandboxDb));
            return $options === null ? array_diff_key($answer, ['total' => 0, 'matching' => 0, 'stamps' => 0, 'cut' => 0, 'sort' => 0, 'hiddenColumns' => 0]) : $answer;
        }
        if ($dbAppId === $appId) {
            $isFormDb = $this->isFormAppDatabase($appId);
            [$root, $lock, $project] = $this->openShared($appId, $isFormDb ? null : $generation, !$isFormDb);
            if ($lock === null) throw new RuntimeException('Native app not found', 404);
            try {
                // A client-only app keeps its data in its members' browsers: there is no database here
                // (unless an earlier version with a backend left one, which is still shown).
                if (!$isFormDb && !self::hasBackend($project ?? []) && !is_file($root . '/private/data/application.sqlite')) {
                    if ($table !== null) throw new RuntimeException('This app has no database', 404);
                    return ['installed' => true, 'tables' => [], 'backend' => false];
                }
                $answer = $this->readRecords($root, $table, $offset, $options ?? []);
                return $options === null ? array_diff_key($answer, ['total' => 0, 'matching' => 0, 'stamps' => 0, 'cut' => 0, 'sort' => 0, 'hiddenColumns' => 0]) : $answer;
            }
            finally { flock($lock, LOCK_UN); fclose($lock); }
        }
        [$dbRoot, $lock] = $this->openShared($dbAppId, null, false);
        if ($lock === null) throw new RuntimeException('Shared database app not found', 404);
        try {
            if (!is_file($dbRoot . '/private/data/application.sqlite')) {
                if ($table !== null) throw new RuntimeException('Shared database not found', 404);
                return ['installed' => true, 'tables' => [], 'backend' => true, 'sharedDatabaseAppId' => $dbAppId];
            }
            $answer = $this->readRecords($dbRoot, $table, $offset, $options ?? []);
            $answer['sharedDatabaseAppId'] = $dbAppId;
            return $options === null ? array_diff_key($answer, ['total' => 0, 'matching' => 0, 'stamps' => 0, 'cut' => 0, 'sort' => 0, 'hiddenColumns' => 0]) : $answer;
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    /**
     * A table as a file (`csv` or `json`), or every shown table as JSON with no table named, built
     * under the shared lock into a temporary stream the caller sends and closes: whether a limit
     * cut it short is only known at its end, and the answer's headers must say so. $options are a
     * list's search, filters and sort (NativeRecordStore::export()).
     *
     * @return array{stream: resource, truncated: bool}
     */
    public function exportRecords(string $appId, ?string $table, string $format, array $options = [], ?int $generation = null): array
    {
        $dbAppId = $this->databaseAppId($appId);
        $isFormDb = $this->isFormAppDatabase($dbAppId);
        [$root, $lock, $project] = $this->openShared($dbAppId, ($dbAppId === $appId && !$isFormDb) ? $generation : null, ($dbAppId === $appId) && !$isFormDb);
        if ($lock === null) throw new RuntimeException('App database not found', 404);
        try {
            $path = $root . '/private/data/application.sqlite';
            if (!is_file($path)) throw new RuntimeException(self::hasBackend($project ?? []) ? 'App database not found' : 'This app has no database', 404);
            self::assertOwnDatabase($path);
            $stream = null;
            $store = NativeRecordStore::open($path, readSnapshot: true);
            try {
                // In memory up to PHP's two megabytes, then a temporary file that goes when the stream is closed.
                $stream = fopen('php://temp', 'w+b');
                if ($stream === false) throw new RuntimeException('The export could not be started');
                $truncated = $store->export($stream, $table, $format, $options);
                rewind($stream);
                return ['stream' => $stream, 'truncated' => $truncated];
            } catch (\Throwable $error) {
                if (is_resource($stream)) fclose($stream);
                throw $error;
            } finally {
                // Closed before the lock is given up: an installer that takes it next may replace the file.
                $store->close();
            }
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    /**
     * What a list of apps shows of an installation, kept cheap, because the apps list asks it of
     * every app an owner has: the project without its media (summary(), as an app's entry reads
     * it), and of its database the file's size and how many tables it lists, read under the shared
     * management lock as every read of it is. No row is counted and no runtime started. Null when
     * nothing is installed. `tables` and `bytes` are null without a database, and when the
     * installation is being updated or its database cannot be read just now: a list is not failed
     * for one app.
     *
     * @return array{version: int|null, access: string|null, backend: bool, tables: int|null, bytes: int|null, sharedDatabaseAppId?: string|null}|null
     */
    public function glance(string $appId): ?array
    {
        $project = $this->summary($appId);
        if ($project === null) return null;
        $sharedDbAppId = $this->sharedDatabaseAppId($appId);
        $glance = ['version' => is_int($project['version'] ?? null) ? $project['version'] : null, 'access' => is_string($project['access'] ?? null) ? $project['access'] : null,
            'backend' => self::hasBackend($project), 'tables' => null, 'bytes' => null];
        if ($sharedDbAppId !== null) {
            $glance['sharedDatabaseAppId'] = $sharedDbAppId;
        }
        $dbAppId = $sharedDbAppId ?? $appId;
        try { [$root, $lock] = $this->openShared($dbAppId, null, false); }
        catch (RuntimeException) { return $glance; }
        if ($lock === null) return $glance;
        try {
            $path = $root . '/private/data/application.sqlite';
            if (!is_file($path) || self::linkedDatabase($path)) return $glance;
            $store = NativeRecordStore::open($path, readSnapshot: true, busyTimeout: 250);
            try {
                $tables = count($store->tables());
            } finally { $store->close(); }
            clearstatcache(true, $path);
            return ['tables' => $tables, 'bytes' => (int) filesize($path)] + $glance;
        } catch (\PDOException) {
            return $glance;
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    /**
     * What a record's revision is keyed with (NativeRecordStore): a key of its own, derived from the
     * installation's key, which only this server holds and which stays the same from version to
     * version, so a revision read before an update of the app still names the record after it. Null
     * where the installation has no key to read: the revision is then unkeyed, as it was.
     */
    private static function revisionKey(string $configPath): ?string
    {
        if (!is_file($configPath)) return null;
        $config = json_decode((string) @file_get_contents($configPath), true);
        $key = is_array($config) && is_string($config['keyHex'] ?? null) && preg_match('/^[a-f0-9]{64}$/Di', $config['keyHex']) ? hex2bin($config['keyHex']) : false;
        return $key === false ? null : hash_hmac('sha256', 'formlogic:record-revision:v1', $key, true);
    }

    // ── A JavaScript app's built site ─────────────────────────────────────────────────────────

    /** The key one app's built site has its addresses signed with: made from this installation's own secret and the app's identity. */
    public function siteKey(string $appId): ?string
    {
        $secret = $this->siteSecret();
        return $secret === null ? null : hash_hmac('sha256', 'formlogic:site-address:v1|' . $appId, $secret, true);
    }

    /**
     * This installation's own secret for signing built sites' addresses: made once, on first
     * need, and kept beside the apps' folders, in none of them. An app's own key will not do:
     * its owner can bring one in with an import, and could then write addresses for the app
     * that never run out, and the proof that goes with them. Null where the apps' folder is not
     * there yet (no app has been installed) or the secret cannot be read.
     */
    private function siteSecret(): ?string
    {
        $file = ($this->storagePath ?? dirname(__DIR__, 2) . '/storage/native-apps') . '/site-addresses.key';
        $read = static function () use ($file): ?string {
            $hex = trim((string) @file_get_contents($file));
            return preg_match('/^[a-f0-9]{64}$/D', $hex) === 1 ? (string) hex2bin($hex) : null;
        };
        $there = is_file($file);
        if ($there && ($kept = $read()) !== null) return $kept;
        if (!is_dir(dirname($file))) return null;
        // Written whole under another name first, so nobody ever reads half of it and a write
        // that fails (a full disk) leaves nothing behind. Then given its name: by a link when
        // there is none yet, which only the first of two requests gets, so both end up reading
        // the same one; in place of a file that is there and is no secret (cut short, damaged).
        $writing = $file . '.' . bin2hex(random_bytes(6));
        if (@file_put_contents($writing, bin2hex(random_bytes(32))) !== 64) { @unlink($writing); return null; }
        @chmod($writing, 0600);
        if ($there || (!@link($writing, $file) && !is_file($file))) @rename($writing, $file);
        if (is_file($writing)) @unlink($writing);
        return $read();
    }

    /**
     * What is needed to answer for an installed project's built site, read from the small runtime
     * summary and never from the whole project (which holds every file): the version, the site's
     * first page, and the key its addresses are signed with. Null when the app has no project, no
     * built site, or no key to sign with.
     *
     * @return array{version: int, entry: string, key: string, outside: list<string>}|null
     */
    public function site(string $appId): ?array
    {
        $root = $this->root($appId);
        // This is asked with every file of a page, hundreds of times for one opening, and working
        // it out names the runtime cache by a hash of the whole project. So the answer is kept
        // beside that cache under the project file's size and time, and read from there. Only
        // once the project file is a few seconds old: before that a second install in the same
        // second could leave the same size and time, and the kept answer would be the old one's.
        clearstatcache(true, $root . '/project.json');
        $stat = @stat($root . '/project.json');
        $settled = $stat !== false && time() - (int) $stat['mtime'] > 2;
        $note = $root . self::RUNTIME_CACHE . '/site.json';
        if ($settled && is_file($note)) {
            $kept = json_decode((string) @file_get_contents($note), true);
            if (is_array($kept) && ($kept['size'] ?? null) === $stat['size'] && ($kept['mtime'] ?? null) === $stat['mtime'] && array_key_exists('entry', $kept) && array_key_exists('outside', $kept)) {
                if (!is_string($kept['entry']) || !self::isSitePath('site/' . $kept['entry'])) return null;
                $key = $this->siteKey($appId);
                return $key === null ? null : ['version' => (int) ($kept['version'] ?? 0), 'entry' => $kept['entry'], 'key' => $key, 'outside' => \FormLogic\Middleware\SecurityHeadersMiddleware::siteOutside(is_array($kept['outside']) ? $kept['outside'] : [])];
            }
        }
        try { [$root, $lock] = $this->openShared($appId, null, false); }
        catch (RuntimeException $missing) { if ($missing->getCode() === 404) return null; throw $missing; }
        if ($lock === null) return null;
        try {
            try { $runtime = $this->runtimeCache($root); }
            catch (RuntimeException $missing) { if ($missing->getCode() === 404) return null; throw $missing; }
            $manifest = json_decode((string) ($runtime['project']['files']['manifest.json'] ?? ''), true);
            $entry = is_array($manifest) && is_array($manifest['site'] ?? null) && is_string($manifest['site']['entry'] ?? null) ? $manifest['site']['entry'] : null;
            if ($entry !== null && (!self::isSitePath('site/' . $entry) || !is_file($root . '/app/site/' . $entry))) $entry = null;
            $version = (int) ($runtime['project']['version'] ?? 0);
            // The other sites its owner lets it reach (manifest site.outside), as the policy takes them.
            $outside = \FormLogic\Middleware\SecurityHeadersMiddleware::siteOutside(is_array($manifest) && is_array($manifest['site']['outside'] ?? null) ? $manifest['site']['outside'] : []);
            // Kept for the next file asked for, when the project file is still the one read above.
            clearstatcache(true, $root . '/project.json');
            $now = @stat($root . '/project.json');
            if ($settled && $now !== false && $now['size'] === $stat['size'] && $now['mtime'] === $stat['mtime'] && is_dir(dirname($note))) {
                $writing = $note . '.' . bin2hex(random_bytes(6));
                if (@file_put_contents($writing, json_encode(['size' => $stat['size'], 'mtime' => $stat['mtime'], 'version' => $version, 'entry' => $entry, 'outside' => $outside])) === false || !@rename($writing, $note)) @unlink($writing);
            }
            if ($entry === null) return null;
            $key = $this->siteKey($appId);
            return $key === null ? null : ['version' => $version, 'entry' => $entry, 'key' => $key, 'outside' => $outside];
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    /**
     * One file of the installed project's built site, opened for reading while the project cannot
     * be replaced under it (the caller sends it and closes it). `$path` is inside the site: it is
     * held to the rule every site file's name was held to when it was installed, so nothing
     * outside the site's own folder can be named. Null when there is no such file.
     *
     * @return array{stream: resource, size: int}|null
     */
    public function siteFile(string $appId, string $path): ?array
    {
        if (!self::isSitePath('site/' . $path)) return null;
        try { [$root, $lock] = $this->openShared($appId, null, false); }
        catch (RuntimeException $missing) { if ($missing->getCode() === 404) return null; throw $missing; }
        if ($lock === null) return null;
        try {
            $file = $root . '/app/site/' . $path;
            if (!is_file($file) || is_link($file)) return null;
            $stream = @fopen($file, 'rb');
            if ($stream === false) return null;
            return ['stream' => $stream, 'size' => (int) filesize($file)];
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    /**
     * The part of a built site's address that admits a request for it. The site's page runs with
     * no origin, so its requests carry no session: the address itself says they may be answered.
     * It names the version it is for and the last UTC day it works (tomorrow, so an address is
     * good for one to two days), under a signature only this installation can make. It is given
     * out with the runtime descriptor, to whoever may open the app.
     *
     * Its last part is the frame it was made for (`$frame`): a value the browser that opens the
     * app chose and keeps for that app, or one made here when it sent none. Every address under
     * the ticket carries it, so two people who open the same app have different addresses, and
     * what one of them can read from their own (the proof below) is of no use against the other.
     * A browser that keeps its value keeps its address for the day, and the files it has fetched.
     */
    public static function siteTicket(string $key, string $appId, int $version, ?int $now = null, ?string $frame = null): string
    {
        $until = intdiv($now ?? time(), 86400) + 1;
        if ($frame === null || preg_match(self::SITE_FRAME_VALUE, $frame) !== 1) $frame = bin2hex(random_bytes(16));
        return 'v' . $version . '-' . $until . '-' . substr(hash_hmac('sha256', "site|{$appId}|{$version}|{$until}|{$frame}", $key), 0, 40) . '-' . $frame;
    }

    /** What a frame's value is made of: 32 characters, as the page that opens an app makes one. */
    public const SITE_FRAME_VALUE = '/^[a-f0-9]{32}$/D';

    /**
     * The version a ticket is for, when the ticket is this app's, signed here, and in its days:
     * today or tomorrow, never further off (nobody is handed one that is). Null for any other.
     * Read from the ticket alone, before anything of the app is opened.
     */
    public static function siteTicketVersion(string $ticket, string $key, string $appId, ?int $now = null): ?int
    {
        if (preg_match('/^v(\d{1,9})-(\d{1,7})-([a-f0-9]{40})-([a-f0-9]{32})$/D', $ticket, $part) !== 1) return null;
        $today = intdiv($now ?? time(), 86400);
        if ((int) $part[2] < $today || (int) $part[2] > $today + 1) return null;
        return hash_equals(substr(hash_hmac('sha256', "site|{$appId}|{$part[1]}|{$part[2]}|{$part[4]}", $key), 0, 40), $part[3]) ? (int) $part[1] : null;
    }

    /** Whether a ticket is this app's, for this version, signed here and in its days. */
    public static function siteTicketAnswers(string $ticket, string $key, string $appId, int $version, ?int $now = null): bool
    {
        return self::siteTicketVersion($ticket, $key, $appId, $now) === $version;
    }

    /**
     * What a page served under a ticket shows the page that frames it, to be given the app's line
     * to its backend. A page the visitor navigated to inside the frame was not served from here
     * and cannot know it, and neither can anyone who opens the app in a browser of their own:
     * their ticket is another (see `$frame` above), and so is their proof.
     */
    public static function siteProof(string $key, string $ticket): string
    {
        return substr(hash_hmac('sha256', 'site-proof|' . $ticket, $key), 0, 32);
    }

    public function manageRecord(string $appId, array $input, array $subscriptions = [], ?int $generation = null): array
    {
        $dbAppId = $this->databaseAppId($appId);
        if (($sandboxRoot = self::sandboxRootOverride($dbAppId)) !== null) {
            $path = $sandboxRoot . '/private/data/application.sqlite';
            if (!is_file($path)) throw new RuntimeException('Demo sandbox database not found', 404);
            self::assertOwnDatabase($path);
            $store = NativeRecordStore::open($path, hash('sha256', 'demo-sandbox-rev|' . $path));
            try { return $store->operate($input, $subscriptions); }
            finally { $store->close(); }
        }
        $isFormDb = $this->isFormAppDatabase($dbAppId);
        [$root, $lock] = $this->openShared($dbAppId, ($dbAppId === $appId && !$isFormDb) ? $generation : null, ($dbAppId === $appId) && !$isFormDb);
        if ($lock === null) throw new RuntimeException('App database not found', 404);
        try {
            $path = $root . '/private/data/application.sqlite';
            if (!is_file($path)) throw new RuntimeException('App database not found', 404);
            self::assertOwnDatabase($path);
            $store = NativeRecordStore::open($path, self::revisionKey($root . '/private/config.json'));
            try { return $store->operate($input, $subscriptions); }
            finally { $store->close(); }
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    /**
     * Dispatch one classic `.logic` backend request against an isolated ephemeral sandbox data
     * directory (used by MarketplaceSandboxService so visitors demo private apps without touching
     * the listing's seed database or any user's data).
     */
    public function sandboxRequest(string $appId, string $sandboxDataDir, array $request, array $identity = [], bool $bodyAsWritten = false): array
    {
        [$root, $lock] = $this->openShared($appId, null, false);
        if ($lock === null) throw new RuntimeException('Native app not found', 404);
        try {
            $project = $this->runtimeCache($root)['project'];
            if (!self::hasBackend($project)) throw new RuntimeException('This app has no backend', 404);
            $request = self::visitorRequest($project, $request);
            return $this->invoke($root, $request, $identity, [], $bodyAsWritten, true, $sandboxDataDir);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Dispatch one v2 container backend request against an isolated ephemeral sandbox data
     * directory (used by MarketplaceSandboxService).
     *
     * @return array{status: int, headers: list<array{0: string, 1: string}>, bodyBase64: string}
     */
    public function sandboxContainerRequest(string $appId, string $sandboxDataDir, array $request, array $identity = []): array
    {
        [$root, $lock] = $this->openShared($appId, null, false);
        if ($lock === null) throw new RuntimeException('Native app not found', 404);
        try {
            $project = $this->runtimeCache($root)['project'];
            if (!self::hasContainerBackend($project)) throw new RuntimeException('This app has no container backend', 404);
            if (($refused = self::refusedByHtaccess($project, $request)) !== null) return $refused;
            $containerIdentity = self::normalizeContainerIdentity($identity);
            return $this->invokeContainer($root, self::withCallerHeaders($request, $containerIdentity), $containerIdentity, [], $sandboxDataDir);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Internal paths for a hosted native installation (used by MarketplaceSandboxService for
     * server-side DOM rendering and ephemeral SQLite seed cloning). Never expose these paths to clients.
     *
     * @return array{root: string, app: string, seedDatabase: string, runtime: string, node: string}|null
     */
    public function internalPaths(string $appId): ?array
    {
        $root = $this->root($appId);
        if (!is_file($root . '/project.json') || !is_dir($root . '/app')) {
            return null;
        }
        return [
            'root' => $root,
            'app' => $root . '/app',
            'seedDatabase' => $root . '/private/data/application.sqlite',
            'runtime' => $this->runtime(),
            'node' => $this->nodeBinary(),
        ];
    }

    /**
     * Parse a `.softn` / `.zip` archive on disk into a validated NativeAppService project array.
     * Supports flat archives (`manifest.json` at root) as well as archives wrapped in a single
     * top-level directory (`my-app/manifest.json`).
     *
     * @return array{home: bool, version: int, files: array<string, string>, assets: array<string, string>, access: string}
     */
    public static function extractProjectFromArchive(string $zipPath): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new RuntimeException('ZipArchive PHP extension is required to upload .softn packages.');
        }
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new InvalidArgumentException('Could not open archive. Upload a valid .softn or .zip file.');
        }
        $files = [];
        $assets = [];
        $rules = [];
        $totalBytes = 0;
        try {
            $count = $zip->numFiles;
            if ($count <= 0 || $count > self::MAX_SOURCE_FILES + self::MAX_MEDIA_FILES + 200) {
                throw new InvalidArgumentException('Archive contains too many or too few entries.');
            }
            $entries = [];
            for ($i = 0; $i < $count; $i++) {
                $name = $zip->getNameIndex($i);
                if (!is_string($name)) continue;
                $norm = ltrim(str_replace('\\', '/', $name), '/');
                if ($norm === '' || str_ends_with($norm, '/')) continue;
                if (str_starts_with($norm, '__MACOSX/') || str_ends_with($norm, '/.DS_Store') || $norm === '.DS_Store') continue;
                if (str_contains($norm, '..') || str_contains($norm, "\0")) {
                    throw new InvalidArgumentException('Archive contains an unsafe file path.');
                }
                $entries[] = [$i, $norm];
            }
            // Strip a single common wrapper directory when manifest.json sits one level deep.
            $prefix = '';
            $hasRootManifest = false;
            foreach ($entries as [, $norm]) {
                if ($norm === 'manifest.json') { $hasRootManifest = true; break; }
            }
            if (!$hasRootManifest) {
                foreach ($entries as [, $norm]) {
                    if (preg_match('#^([^/]+)/manifest\.json$#', $norm, $m) === 1) {
                        $prefix = $m[1] . '/';
                        break;
                    }
                }
            }
            foreach ($entries as [$i, $norm]) {
                if ($prefix !== '') {
                    if (!str_starts_with($norm, $prefix)) continue;
                    $norm = substr($norm, strlen($prefix));
                }
                if ($norm === '' || str_contains($norm, '..')) continue;
                $stat = $zip->statIndex($i);
                $declaredSize = is_array($stat) ? (int) ($stat['size'] ?? 0) : 0;
                if ($declaredSize > self::MAX_MEDIA_FILE_BYTES) {
                    throw new InvalidArgumentException("{$norm} exceeds the maximum allowed file size.");
                }
                try {
                    $bytes = PackFileService::readEntryBounded($zip, $i, self::MAX_MEDIA_FILE_BYTES, $norm);
                } catch (RuntimeException $e) {
                    throw new InvalidArgumentException("{$norm} exceeds the maximum allowed file size.", 0, $e);
                }
                if ($bytes === null) continue;
                $totalBytes += strlen($bytes);
                if ($totalBytes > self::MAX_PROJECT_BYTES) {
                    throw new InvalidArgumentException('Archive exceeds the maximum allowed project size.');
                }

                if (preg_match(self::SOURCE_PATH, $norm) === 1 && !str_starts_with($norm, 'site/') && !str_starts_with($norm, 'assets/')) {
                    $files[$norm] = $bytes;
                } elseif (preg_match(self::MEDIA_PATH, $norm) === 1 || self::isSitePath($norm)) {
                    $assets[$norm] = base64_encode($bytes);
                } elseif (preg_match(self::HTACCESS_PATH, $norm) === 1) {
                    $rules[$norm] = $bytes;
                } else {
                    $extCandidates[$norm] = $bytes;
                }
            }
        } finally {
            $zip->close();
        }
        if (!isset($files['manifest.json'])) {
            throw new InvalidArgumentException('This .softn archive is missing manifest.json.');
        }
        $parsedArchiveManifest = json_decode($files['manifest.json'], true);
        $archiveManifestArr = is_array($parsedArchiveManifest) ? $parsedArchiveManifest : null;
        foreach ($extCandidates ?? [] as $candPath => $candBytes) {
            if (self::isExtensionRuntimeAsset($candPath, $archiveManifestArr)) {
                $assets[$candPath] = base64_encode($candBytes);
            }
        }
        // A container backend's app keeps its `.htaccess` files, which the host applies. Any other
        // archive's is the one a static package carries for the server it was made for, and is
        // left out as every file of no kind here is.
        if (self::hasContainerBackend(['files' => $files])) $files += $rules;
        $project = [
            'home' => true,
            'version' => 0,
            'access' => 'members',
            'files' => $files,
            'assets' => $assets,
        ];
        self::validateProject($project);
        return $project;
    }

    /**
     * Caller holds the shared lock from openShared(), which has already required the project.
     * Read-only, in one transaction, so a page's rows, counts and keys are of one moment.
     */
    private function readRecords(string $root, ?string $table, int $offset, array $options, ?string $revisionKey = null): array
    {
        $path = $root . '/private/data/application.sqlite';
        if (!is_file($path)) throw new RuntimeException('App database not found', 404);
        self::assertOwnDatabase($path);
        $store = NativeRecordStore::open($path, $revisionKey ?? self::revisionKey($root . '/private/config.json'), readSnapshot: true);
        try {
            if ($table === null) {
                $answer = ['installed' => true, 'tables' => $store->tables()];
                if (!empty($options['summary'])) {
                    $overview = $store->overview();
                    clearstatcache(true, $path);
                    // The database's file, as glance() measures it for the apps list.
                    $answer['summary'] = ['tables' => $overview['tables'], 'bytes' => (int) filesize($path), 'hiddenTables' => $overview['hiddenTables']];
                }
                return $answer;
            }
            return ($options['view'] ?? null) === 'structure' ? $store->structure($table) : $store->browse($table, $offset, $options);
        } finally {
            // An error or a reference held by the driver can outlive the request.
            // Release this read snapshot before the next edit needs its write lock.
            $store->close();
        }
    }
}
