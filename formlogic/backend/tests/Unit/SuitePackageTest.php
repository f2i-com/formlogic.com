<?php
declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Services\SoftnPackCatalog;
use FormLogic\Services\Suites\{SuiteFailure, SuitePackage};
use PHPUnit\Framework\TestCase;

final class SuitePackageTest extends TestCase
{
    private const FOLDERS = ['entries'=>[], 'aliases'=>[], 'hidden'=>[]];

    public function testEveryBundledProjectMatchesItsReviewedPinAndCopyKey(): void
    {
        $catalog = new SoftnPackCatalog(dirname(__DIR__, 2) . '/resources/softn-packs');
        $pins = SuitePackage::pins();
        $slugs = array_keys($catalog->loadMeta());
        self::assertCount(29, $slugs);
        $copy = str_repeat('a', 32);
        foreach ($slugs as $slug) {
            $artifact = SuitePackage::inspect($catalog, self::FOLDERS, $slug, $copy);
            self::assertSame($pins[$slug], $artifact['pin'], $slug);
            self::assertSame($slug . '-copy-' . substr(hash('sha256', $copy), 0, 14), $artifact['pack']['packMeta']['id']);
            self::assertCount(1, $artifact['pack']['apps']);
            self::assertSame([], $artifact['pack']['forms']);
        }
    }

    public function testFolderAliasesAndHiddenListingsCannotSilentlyRedirectAnInstall(): void
    {
        $catalog = new SoftnPackCatalog(dirname(__DIR__, 2) . '/resources/softn-packs');
        $slug = 'property-maintenance-softn';
        foreach (['entries'=>[$slug=>[]], 'aliases'=>[$slug=>'another-listing'], 'hidden'=>[$slug]] as $key=>$value) {
            try {
                SuitePackage::inspect($catalog, [$key=>$value] + self::FOLDERS, $slug);
                self::fail('Unexpected SoftN fallback for ' . $key);
            } catch (SuiteFailure $error) {
                self::assertSame('listing_shadowed', $error->getMessage());
            }
        }
    }

    public function testOnlyDecoratedEntryLineEndingsAndFileOrderArePortable(): void
    {
        $app = ['files'=>['index.html'=>"a\nb", 'api.php'=>"a\nb", 'schema.sql'=>"a\nb"], 'assets'=>['logo.png'=>'YQ==']];
        $hash = SuitePackage::projectDigest($app);
        $app['files'] = array_reverse($app['files'], true);
        $app['files']['index.html'] = "a\r\nb";
        self::assertSame($hash, SuitePackage::projectDigest($app));
        foreach (['index.html'=>"b\r\na", 'api.php'=>"a\r\nb", 'schema.sql'=>"a\r\nb"] as $key=>$value) {
            $modified = $app;
            $modified['files'][$key] = $value;
            self::assertNotSame($hash, SuitePackage::projectDigest($modified));
        }
        $app['assets']['logo.png'] = 'Yg==';
        self::assertNotSame($hash, SuitePackage::projectDigest($app));
    }
}
