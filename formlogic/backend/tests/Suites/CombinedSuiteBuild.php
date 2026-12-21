<?php
declare(strict_types=1);

namespace FormLogic\Tests\Suites;

use FormLogic\Database\MySQLConnection;
use FormLogic\Services\{NativeAppService,PackService,PlanService,SoftnPackCatalog};
use FormLogic\Services\Suites\{SuiteImporter,SuitePackage};

/** Run the same workflow tests with an ordinary importer in a private staged checkout. */
final class CombinedSuiteBuild
{
    public static function importer(MySQLConnection $mysql, PackService $packs, PlanService $plans,
        NativeAppService $native, bool $private): SuiteImporter
    {
        if (getenv('FORMLOGIC_SUITE_COMBINED') !== '1') {
            return SuitePackFixture::importer($mysql, $packs, $plans, $native, $private);
        }
        $root = dirname(__DIR__, 4);
        $stage = realpath("$root/catalogue");
        $marker = "$root/candidate-build.json";
        $tmp = getenv('WORKSPACE_TEST_ROOT');
        if (PHP_SAPI !== 'cli' || !$tmp || !is_dir("$tmp/data")
            || realpath("$tmp/data") !== realpath($mysql->getConnection()->query('SELECT @@datadir')->fetchColumn())
            || !$stage || $stage !== realpath((string)getenv('WORKSPACE_TEST_PACKS'))
            || !is_file($marker) || json_decode(file_get_contents($marker), true, 12, JSON_THROW_ON_ERROR)['pins'] !== SuitePackage::DIGEST) {
            throw new \RuntimeException('Use a combined candidate checkout and scripts/test-workspace.py');
        }
        $prior = $_ENV;
        try {
            $_ENV['PUBLISHED_SOFTN_PACKS_DIR'] = $stage;
            $_ENV['PUBLISHED_SOFTN_PACKS_REVISION'] = $_ENV['LOCAL_SOFTN_PACKS_DIR'] = '';
            return new SuiteImporter($mysql, $packs, new SoftnPackCatalog(), $plans, $native);
        } finally {
            $_ENV = $prior;
        }
    }
}
