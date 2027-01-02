<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\Suites\{SuiteCatalogue,SuitePackage,SuiteRoutes};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Standalone route checks in the same guarded, disposable host as the guest workflows. */
final class legacyQualificationTest extends TestCase
{
    public static function routes(): iterable
    {
        foreach (['C004','C153','C154','C155','C156','C157','C158','C159','C160','C161','C162','C371',
                  'C001','C002','C003','C163','C164','C166','C167','C248','C303','C304','C370','C373',
                  'C133','C134','C135','C142','C302'] as $id) {
            yield $id=>[$id];
        }
    }

    #[DataProvider('routes')]
    public function testExactRelease(string $id): void
    {
        $before=$_ENV;
        try {
            self::assertMatchesRegularExpression('/^fl_test_[a-f0-9]{16}$/D',(string)getenv('DB_DATABASE'));
            foreach (['SUITES_DELIVERY','SUITES_REVIEW_INBOX','SUITES_EXTRA_LOOKUPS','SUITES_PRIVATE_LOOKUPS',
                'SUITES_FINANCE_REVIEW','SUITES_ASSET_REVIEW','SUITES_RELEASE_REVIEW',
                'WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS'] as $flag) $_ENV[$flag]='1';
            $_ENV['WORKSPACE_CONNECTION_EPOCH']=bin2hex(random_bytes(16));
            $route=SuiteRoutes::descriptor($id);
            $apps=SuiteCatalogue::release()['apps'];
            $pins=SuitePackage::pins();
            $a=$pins[$apps[$route['source']]['slug']]['version'];
            $b=$pins[$apps[$route['destination']]['slug']]['version'];
            // The packages that the workflows beside this test install must be the pinned ones.
            $packs=getenv('WORKSPACE_TEST_PACKS');
            $tested=array_map(static fn(string $code)=>json_decode((string)file_get_contents("$packs/$code/pack/pack.json"),true)['version']??null,
                [$route['source'],$route['destination']]);
            self::assertSame([$a,$b],$tested,$id.' runs on other packages than the pinned ones');
            $candidate=SuiteRoutes::capability($id,$a,$b);
            self::assertTrue($candidate['ready'],$id.' '.json_encode($candidate));
            self::assertFalse($candidate['enabled']);
            self::assertSame('draft',$candidate['state']);
            self::assertSame(['source'=>$a,'destination'=>$b],$candidate['requiredVersions']);
            foreach ([['999.0.0',$b],[$a,'999.0.0']] as [$source,$dest]) {
                $wrong=SuiteRoutes::capability($id,$source,$dest);
                self::assertFalse($wrong['ready']);
                self::assertSame('adapter_version_unavailable',$wrong['reason']);
            }
            $_ENV['SUITES_DELIVERY']='0';
            self::assertFalse(SuiteRoutes::capability($id,$a,$b)['ready']);
        } finally {
            $_ENV=$before;
        }
    }
}
