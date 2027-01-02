<?php
declare(strict_types=1);

namespace FormLogic\Tests\Suites;

use FormLogic\Database\MySQLConnection;
use FormLogic\Services\{NativeAppService, PackService, PlanService, SoftnPackCatalog};
use FormLogic\Services\Suites\SuiteImporter;

/** Private candidates exist in the test tree only. A production process cannot opt in by setting an env var. */
final class SuitePackFixture
{
    public static function importer(MySQLConnection $mysql, PackService $packs, PlanService $plans, NativeAppService $native,
        bool $private = false): SuiteImporter
    {
        $tmp = realpath((string)getenv('WORKSPACE_TEST_ROOT'));
        $db = $mysql->getConnection();
        if (PHP_SAPI !== 'cli' || !getenv('WORKSPACE_TEST_ROOT') || !$tmp || !is_dir("$tmp/data")
            || realpath("$tmp/data") !== realpath($db->query('SELECT @@datadir')->fetchColumn())) {
            throw new \RuntimeException('Use scripts/test-workspace.py');
        }
        if (!$private || !self::overlays()) {
            $_ENV['PUBLISHED_SOFTN_PACKS_DIR'] = (string)getenv('WORKSPACE_TEST_PACKS');
            $_ENV['PUBLISHED_SOFTN_PACKS_REVISION'] = '';
            return new SuiteImporter($mysql, $packs, new SoftnPackCatalog(), $plans, $native);
        }
        $dir = "$tmp/candidates-" . bin2hex(random_bytes(5));
        self::stage($dir, (string)getenv('WORKSPACE_TEST_PACKS'));
        return new class($mysql, $packs, new SoftnPackCatalog($dir), $plans, $native) extends SuiteImporter {
            protected function pins(): array
            {
                $pins = parent::pins();
                foreach (SuitePackFixture::overlays() as $fixture) {
                    $path = __DIR__ . '/../fixtures/suites/' . $fixture . '.json';
                    $pins = json_decode(file_get_contents($path), true, 12, JSON_THROW_ON_ERROR) + $pins;
                }
                return $pins;
            }
        };
    }

    public static function overlays(): array
    {
        return getenv('FORMLOGIC_PICKUP_PROJECTS') ? ['pickup'] : [];
    }

    /** Copy only the installable files into a self-contained SoftnPackCatalog test fixture. */
    public static function stage(string $dir, ?string $base = null): array
    {
        if (PHP_SAPI !== 'cli' || file_exists($dir)) throw new \RuntimeException('Use a new private test directory');
        $inputs = [];
        if ($base !== null) {
            $inputs = glob(dirname(__DIR__, 2) . '/resources/softn-packs/*/pack.json');
            foreach (glob("$base/*/pack/pack.json") as $file) $inputs[basename(dirname($file, 2))] = $file;
        }
        if (in_array('pickup', self::overlays(), true)) {
            $path = getenv('FORMLOGIC_PICKUP_PROJECTS');
            $inputs['FoodOrders'] = "$path/FoodOrders/pack/pack.json";
        }
        $slugs = [];
        foreach ($inputs as $file) {
            $meta = json_decode(file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
            $slug = $meta['slug'];
            if (!preg_match('/^[a-z0-9-]{1,79}$/D', $slug) || basename($meta['softnArchive']) !== $meta['softnArchive']
                || isset($slugs[$slug])) throw new \RuntimeException('Invalid test project');
            $slugs[$slug] = true;
            mkdir("$dir/$slug", 0700, true);
            foreach (['pack.json','install.json',$meta['softnArchive']] as $name) {
                if (!copy(dirname($file) . "/$name", "$dir/$slug/$name")) throw new \RuntimeException('Cannot stage test project');
            }
        }
        return array_keys($slugs);
    }
}
