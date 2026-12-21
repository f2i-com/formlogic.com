<?php
declare(strict_types=1);

// Offline benchmark. Namespace wrappers count service-level file lookups in this
// CLI process only. They never intercept filesystem calls in a running site.
namespace FormLogic\Services {
    if (isset($_SERVER['REQUEST_METHOD']) || PHP_SAPI !== 'cli') exit(1);
    function file_get_contents(...$args) { ++$GLOBALS['fileOps']; return \file_get_contents(...$args); }
    function glob(...$args) { ++$GLOBALS['fileOps']; return \glob(...$args); }
    function is_file(...$args) { ++$GLOBALS['fileOps']; return \is_file(...$args); }
    function is_dir(...$args) { ++$GLOBALS['fileOps']; return \is_dir(...$args); }
    function filesize(...$args) { ++$GLOBALS['fileOps']; return \filesize(...$args); }
    function is_link(...$args) { ++$GLOBALS['fileOps']; return \is_link(...$args); }
    function hash_file(...$args) { ++$GLOBALS['fileOps']; return \hash_file(...$args); }
    function file_exists(...$args) { ++$GLOBALS['fileOps']; return \file_exists(...$args); }
}
namespace {
    use FormLogic\Database\MySQLConnection;
    use FormLogic\Services\MarketplaceSandboxService;
    use FormLogic\Services\NativeAppService;
    use FormLogic\Services\PackCatalogService;
    use FormLogic\Services\SoftnPackCatalog;

    require __DIR__ . '/../formlogic/backend/vendor/autoload.php';

    final class BenchDatabase extends MySQLConnection
    {
        private PDO $memory;
        public function __construct() {
            $this->memory = new class extends PDO {
                public function __construct() { parent::__construct('sqlite::memory:'); }
                public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false
                {
                    ++$GLOBALS['queries'];
                    return parent::query($query);
                }
                public function prepare(string $query, array $options = []): PDOStatement|false
                {
                    ++$GLOBALS['queries'];
                    return parent::prepare($query, $options);
                }
            };
            // Pre-change queries name a MySQL-only function even for an empty table.
            // Accept the statement but fail if a database row ever reaches it.
            $this->memory->sqliteCreateFunction('JSON_SEARCH', static fn() => throw new RuntimeException('Unexpected database candidate'));
            $this->memory->exec('CREATE TABLE users (id, name, email);
                CREATE TABLE pack_versions (id, catalog_id, version, format_version, form_count, app_count, node_count, created_at);
                CREATE TABLE pack_catalog (id, name, description, slug, category, tags, publisher_id, visibility, status, item_type,
                    trust_level, billing_model, price_cents, compatible_with, featured, created_at, avg_rating, rating_count, download_count)');
        }
        public function getConnection(): PDO { return $this->memory; }
    }

    function percentile(array $values, int $pct): int|float
    {
        sort($values, SORT_NUMERIC);
        return $values[(int) ceil(count($values) * $pct / 100) - 1];
    }
    function report(array $rows): array
    {
        $result = [];
        foreach (['ms', 'peakBytes', 'queries', 'fileOps', 'payloadBytes'] as $field) {
            $values = array_column($rows, $field);
            $result[$field] = [percentile($values, 50), percentile($values, 95)];
        }
        return $result;
    }
    function fixtures(string $path, int $count): void
    {
        for ($i = 0; $i < $count; ++$i) {
            $dir = "$path/project-$i/pack";
            mkdir($dir, 0700, true);
            $slug = "quarry-$i";
            $meta = [
                'slug' => $slug, 'id' => $slug, 'name' => "Docket register $i",
                'description' => 'Collect dispatch tickets and account breakdowns with daily totals.',
                'formatVersion' => 1, 'version' => '1.0.0', 'category' => 'Mining & quarrying',
                'itemType' => 'softn_app', 'tables' => ['tickets', 'accounts'], 'tags' => ['dispatch'],
                'catalogVersion' => 2, 'readiness' => 'ready',
            ];
            file_put_contents("$dir/pack.json", json_encode($meta));
            file_put_contents("$dir/install.json", '{}');
            // Metadata-only replicas. The install and sandbox below use a real bundled project.
            file_put_contents("$dir/$slug.softn", 'fixture');
        }
    }

    $runs = (int) ($argv[1] ?? 10);
    if ($runs < 1 || $runs > 50) throw new InvalidArgumentException('Choose 1 to 50 runs.');
    $root = sys_get_temp_dir() . '/fl-benchmark-' . bin2hex(random_bytes(10));
    mkdir($root, 0700);
    $_ENV['APP_ENV'] = 'development';
    $_ENV['LOCAL_SOFTN_PACKS_DIR'] = '';
    $_ENV['SOFTN_CATALOG_ONLY'] = 'true';
    $GLOBALS['queries'] = $GLOBALS['fileOps'] = 0;
    $catalog = new PackCatalogService(new BenchDatabase());
    $report = ['samples' => $runs, 'values' => ['p50', 'p95'], 'php' => PHP_VERSION, 'system' => PHP_OS_FAMILY];
    $slug = 'property-maintenance-softn';
    $clear = new ReflectionProperty(SoftnPackCatalog::class, 'metaCache');
    try {
        foreach ([30, 300, 1000] as $size) {
            $path = "$root/set-$size";
            fixtures($path, $size);
            $_ENV['PUBLISHED_SOFTN_PACKS_DIR'] = $path;
            $_ENV['PUBLISHED_SOFTN_PACKS_REVISION'] = in_array('--indexed', $argv, true) ? SoftnPackCatalog::indexRevision($path) : '';
            $native = new NativeAppService("$root/native-$size");
            $sandbox = new MarketplaceSandboxService($native, "$root/sessions-$size", bin2hex(random_bytes(32)));
            foreach (['catalogue', 'detail', 'search', 'sandbox'] as $task) {
                if ($task === 'sandbox' && !$native->available()) {
                    $report['sizes'][$size][$task] = ['blocked' => 'No local native runner'];
                    continue;
                }
                foreach (['cold', 'warm'] as $state) {
                    $samples = [];
                    for ($i = 0; $i < $runs; ++$i) {
                        if ($state === 'cold') {
                            $clear->setValue(null, null);
                            clearstatcache(true);
                        }
                        if ($task === 'sandbox' && $state === 'cold') {
                            $sandbox = new MarketplaceSandboxService(new NativeAppService("$root/new-$size-$i"), "$root/demo-$size-$i", bin2hex(random_bytes(32)));
                        }
                        $GLOBALS['queries'] = $GLOBALS['fileOps'] = 0;
                        if (function_exists('memory_reset_peak_usage')) memory_reset_peak_usage();
                        $start = hrtime(true);
                        if ($task === 'sandbox') {
                            $record = (new SoftnPackCatalog())->asDemoCatalogRecord($slug);
                            $record['demo_app_id'] = $sandbox->ensureBundledDemoInstalled($slug, $record['_archivePath'], 'Maintenance');
                            $session = $sandbox->createSession($record);
                            $result = $sandbox->handleBackendRequest($record, $session['token'], ['method' => 'GET', 'path' => '/api/properties']);
                            if ($result['status'] !== 200 || !$result['body']) throw new RuntimeException('Sandbox did not return data.');
                        } elseif ($task === 'detail') {
                            $result = $catalog->getPackDetail($slug);
                            if (!isset($result['slug'])) throw new RuntimeException('Missing detail');
                        } else {
                            $result = $catalog->listPublicPacks($task === 'search' ? ['search' => 'dispatch'] : [], 'popular', 1, 20);
                            if ($result['total'] < $size) throw new RuntimeException('Incomplete inventory');
                        }
                        $payloadBytes = strlen(json_encode($result, JSON_THROW_ON_ERROR));
                        $samples[] = [
                            'ms' => round((hrtime(true) - $start) / 1e6, 2), 'peakBytes' => memory_get_peak_usage(),
                            'queries' => $GLOBALS['queries'], 'fileOps' => $GLOBALS['fileOps'], 'payloadBytes' => $payloadBytes,
                        ];
                        unset($result);
                    }
                    $report['sizes'][$size][$task][$state] = report($samples);
                }
            }
        }
        echo json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
    } finally {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            if ($f->isLink() || !$f->isDir()) unlink($f->getPathname());
            else rmdir($f->getPathname());
        }
        rmdir($root);
    }
}
