<?php
declare(strict_types=1);
namespace FormLogic\Tests\Unit;

use FormLogic\Services\Suites\{SuiteCatalogue, SuitePackage, SuitePlanner, SuiteReport, SuiteRoutes};
use FormLogic\Services\Workspace\{MiningContract, OperationalLookup, PickupReview, RequestCatalogue, ReviewedApps};
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Check design-to-host drift and deny-by-default behavior independently of guest qualification. */
final class SuiteAdapterTest extends TestCase
{
    private array $before=[];
    private const REVIEWS=['FINANCE'=>64, 'ASSET'=>25, 'SERVICE'=>41, 'ROSTER'=>20, 'MEDIA'=>8,
        'SOURCING'=>6, 'RELEASE'=>14, 'SUPPLEMENTAL'=>25];

    protected function setUp(): void
    {
        $this->before=$_ENV;
        foreach (self::REVIEWS as $name=>$_) $_ENV["SUITES_{$name}_REVIEW"]='0';
        foreach (['SUITES_DELIVERY','WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS'] as $name) $_ENV[$name]='1';
        $_ENV['WORKSPACE_CONNECTION_EPOCH']='isolated-unit-test-epoch';
        $_ENV['SUITES_X002_TRIAL']=$_ENV['SUITES_PRIVATE_LOOKUPS']=$_ENV['SUITES_REVIEW_INBOX']=$_ENV['SUITES_EXTRA_LOOKUPS']='0';
    }

    protected function tearDown(): void
    {
        $_ENV=$this->before;
    }

    public static function routes(): iterable
    {
        for ($i=1;$i<=450;$i++) {
            $id=sprintf('C%03d',$i);
            yield $id=>[$id];
        }
    }

    #[DataProvider('routes')]
    public function testOwnerReviewCeiling(string $id): void
    {
        $d=SuiteRoutes::descriptor($id);
        $route=SuiteCatalogue::route($id);
        self::assertFalse($route['enabled']);
        self::assertSame($route['source'],$d['source']);
        self::assertSame($route['destination'],$d['destination']);
        self::assertSame([],array_diff($d['supported'],$route['fields']));
        $check=fn()=>SuiteRoutes::capability($id,$d['versions']['source']??'', $d['versions']['destination']??'');
        $cap=$check();
        self::assertFalse($cap['enabled']);
        self::assertSame($d['eligible'],$cap['ready']);
        self::assertSame($d['descriptorRevision'],$cap['adapterRevision']);
        self::assertSame($d['recipe'] ? $d['supported'] : [],$cap['supportedFields']);
        if ($id==='C271') self::assertSame(['device_ref','room_ref'],$cap['supportedFields']);
        self::assertSame($d['eligible']?'draft':'blocked',$cap['state']);
        if ($d['recipe']) {
            self::assertSame($d['recipeDigest'],hash('sha256',MiningContract::canonical(MiningContract::recipe($d['recipe']))));
        }
        if (!$d['eligible']) {
            self::assertSame($d['recipe']?'adapter_review_required':'adapter_unavailable',$cap['reason']);
            return;
        }
        self::assertSame('adapter_version_unavailable',SuiteRoutes::capability($id,'next',$d['versions']['destination'])['reason']);
        self::assertSame('adapter_version_unavailable',SuiteRoutes::capability($id,$d['versions']['source'],'next')['reason']);
        $_ENV['WORKSPACE_EVENTS']='0';
        self::assertSame($route['workflow']==='lookup'?null:'events_disabled',$check()['reason']);
        $_ENV['WORKSPACE_WRITE']='0';
        self::assertSame($route['workflow']==='lookup',$check()['ready']);
        $_ENV['WORKSPACE_READ']='0';
        self::assertSame('connections_disabled',$check()['reason']);
        $_ENV['SUITES_DELIVERY']='0';
        self::assertSame('suite_delivery_paused',$check()['reason']);
    }

    public function testTrialNeverEnablesPublishedOrOtherProposedRoutes(): void
    {
        self::assertFalse(PickupReview::available());
        self::assertFalse(RequestCatalogue::supports('X002'));
        $_ENV['SUITES_X002_TRIAL']='1';
        self::assertTrue(PickupReview::available());
        self::assertTrue(RequestCatalogue::supports('X002'));
        $pickup=ReviewedApps::PICKUP['version'];
        $desk=ReviewedApps::VERSION['FL-244'];
        $public=SuitePackage::pins()['food-orders']['version'];
        self::assertNotSame($public,$pickup);
        self::assertTrue(SuiteRoutes::capability('X002',$pickup,$desk)['ready']);
        self::assertFalse(SuiteRoutes::capability('X002',$public,$desk)['ready']);
        self::assertFalse(SuiteRoutes::capability('X002',$pickup,'next')['ready']);
        foreach (array_keys(SuiteCatalogue::release()['routes']) as $id) {
            if ($id[0]!=='X' || $id==='X002') continue;
            self::assertFalse(RequestCatalogue::supports($id));
            self::assertSame('extension_unqualified',SuiteRoutes::capability($id,$pickup,$desk)['reason']);
        }
        $_ENV['WORKSPACE_EVENTS']='0';
        self::assertFalse(SuiteRoutes::capability('X002',$pickup,$desk)['ready']);
        $_ENV['SUITES_DELIVERY']='0';
        self::assertFalse(PickupReview::available());
        self::assertArrayNotHasKey('X002',MiningContract::recipes());
    }

    public function testEnablingTrialsKeepsExistingWorkspaceIdentityAndSite(): void
    {
        $existing=[];
        foreach (array_keys(SuiteCatalogue::release()['apps']) as $id) {
            if ($pack=RequestCatalogue::pack($id)) $existing[$id]=$pack;
        }
        self::assertSame('event_name',$existing['FL-080']['site']);
        $_ENV['SUITES_PRIVATE_LOOKUPS']=$_ENV['SUITES_REVIEW_INBOX']=$_ENV['SUITES_EXTRA_LOOKUPS']='1';
        foreach ($existing as $id=>$pack) self::assertSame($pack,RequestCatalogue::pack($id),$id);
        self::assertSame('event_name',RequestCatalogue::pack('FL-080')['site']);
        self::assertSame('plant_name',RequestCatalogue::pack('FL-097')['site']);
    }

    public function testLimitedWorkflowsRequireDistinctGatesAndNeverConferCommandRights(): void
    {
        $versions=[];
        $pins=SuitePackage::pins();
        foreach (SuiteCatalogue::release()['apps'] as $id=>$app) $versions[$id]=$pins[$app['slug']]['version'];
        $inventory=static fn()=>SuiteReport::inventory($versions,true);
        $off=$inventory();
        self::assertSame(45,SuiteReport::totals($off)['available']);
        $independent=[];
        foreach (['SUITES_REVIEW_INBOX'=>104,'SUITES_EXTRA_LOOKUPS'=>15,'SUITES_PRIVATE_LOOKUPS'=>0] as $flag=>$count) {
            $_ENV[$flag]='1';
            $rows=$inventory();
            $totals=SuiteReport::totals($rows);
            self::assertSame(45+$count,$totals['available']);
            self::assertSame($count,$totals['limitedAvailable']);
            self::assertSame(45,$totals['eligibleSubset']);
            $review=$flag==='SUITES_REVIEW_INBOX';
            foreach ($rows as $id=>$row) {
                if (!$row['available'] || $off[$id]['available']) continue;
                $independent[$id]=$row['installedPath'];
                self::assertTrue($row['limited'],$id);
                self::assertSame($review,$row['reviewOnly']);
                self::assertSame($review?'review':'lookup',$row['installedPath']);
                $d=SuiteCatalogue::route($id);
                $a=$versions[$d['source']];
                $b=$versions[$d['destination']];
                self::assertFalse(SuiteRoutes::capability($id,$a,$b)['enabled']);
                self::assertFalse(SuiteRoutes::capability($id,$a,'later')['ready']);
                self::assertFalse(SuiteRoutes::capability($id,'later',$b)['ready']);
                $_ENV['WORKSPACE_EVENTS']=$_ENV['WORKSPACE_WRITE']='0';
                self::assertSame(!$review,SuiteRoutes::capability($id,$a,$b)['ready']);
                $_ENV['WORKSPACE_READ']='0';
                self::assertFalse(SuiteRoutes::capability($id,$a,$b)['ready']);
                $_ENV['WORKSPACE_READ']=$_ENV['WORKSPACE_EVENTS']=$_ENV['WORKSPACE_WRITE']='1';
            }
            $_ENV[$flag]='0';
        }
        $_ENV['SUITES_PRIVATE_LOOKUPS']=$_ENV['SUITES_REVIEW_INBOX']=$_ENV['SUITES_EXTRA_LOOKUPS']='1';
        $all=$inventory();
        self::assertSame(222,SuiteReport::totals($all)['available']);
        $restricted=['lookup'=>0,'review'=>0];
        foreach ($all as $id=>$row) {
            if (!$row['available'] || $off[$id]['available'] || isset($independent[$id])) continue;
            $scope=$row['reviewOnly']?'review':'lookup';
            $restricted[$scope]++;
            self::assertTrue($all[$id]['limited'] && $all[$id]['available']);
            self::assertSame($scope,$all[$id]['installedPath']);
            $route=SuiteCatalogue::route($id);
            $a=$versions[$route['source']];
            $b=$versions[$route['destination']];
            self::assertFalse(SuiteRoutes::capability($id,$a,$b)['enabled']);
            self::assertFalse(SuiteRoutes::capability($id,$a,'later')['ready']);
            self::assertFalse(SuiteRoutes::capability($id,'later',$b)['ready']);
            foreach (['SUITES_PRIVATE_LOOKUPS','SUITES_EXTRA_LOOKUPS','WORKSPACE_READ','SUITES_DELIVERY'] as $gate) {
                $_ENV[$gate]='0';
                self::assertFalse(SuiteRoutes::capability($id,$a,$b)['ready'],$id.' '.$gate);
                $_ENV[$gate]='1';
            }
            foreach (['SUITES_REVIEW_INBOX','WORKSPACE_WRITE','WORKSPACE_EVENTS'] as $gate) {
                $_ENV[$gate]='0';
                self::assertSame($scope==='lookup',SuiteRoutes::capability($id,$a,$b)['ready'],$id.' '.$gate);
                $_ENV[$gate]='1';
            }
        }
        self::assertSame(['lookup'=>6,'review'=>52],$restricted);
        self::assertFalse($all['C442']['available']);
        $_ENV['SUITES_DELIVERY']='0';
        self::assertSame(0,SuiteReport::totals($inventory())['available']);
        self::assertArrayNotHasKey('C303',MiningContract::recipes());
        self::assertArrayNotHasKey('C224',MiningContract::recipes());
        self::assertArrayNotHasKey('C142',MiningContract::recipes());
    }

    public function testFamilyGatesAreIndependentAndCacheOnlyDeclarations(): void
    {
        $_ENV['SUITES_PRIVATE_LOOKUPS']=$_ENV['SUITES_REVIEW_INBOX']=$_ENV['SUITES_EXTRA_LOOKUPS']='1';
        $versions=[];
        $pins=SuitePackage::pins();
        foreach (SuiteCatalogue::release()['apps'] as $id=>$app) $versions[$id]=$pins[$app['slug']]['version'];
        $available=static fn()=>array_filter(SuiteReport::inventory($versions,true),static fn($r)=>$r['available']);
        $before=$available();
        $old=SuitePlanner::accessSnapshot();
        $recipes=$packs=$snapshots=[];
        foreach ($versions as $app=>$_) {
            if ($pack=RequestCatalogue::pack($app)) $packs[$app]=$pack;
        }
        foreach (self::REVIEWS as $family=>$count) {
            $flag="SUITES_{$family}_REVIEW";
            $_ENV[$flag]='1';
            $snapshots[]=SuitePlanner::accessSnapshot();
            $enabled=$available();
            self::assertSame([],array_diff_key($before,$enabled));
            $added=array_diff_key($enabled,$before);
            self::assertCount($count,$added,$flag);
            foreach ($added as $id=>$entry) {
                self::assertArrayNotHasKey($id,$recipes);
                self::assertTrue($entry['limited'] && $entry['reviewOnly'],$id);
                $recipes[$id]=$recipe=MiningContract::recipe($id);
                self::assertSame(in_array($family,['FINANCE','ROSTER','MEDIA','SOURCING','RELEASE'],true),
                    $recipe['requiresReviewer']??false,$id);
                self::assertSame(['propose','accept','reject'],$recipe['actions'],$id);
                $route=SuiteCatalogue::route($id);
                foreach (['source','destination'] as $end) {
                    $key=$route[$end];
                    $pack=RequestCatalogue::pack($key);
                    if ($pack) {
                        $packs[$key]??=$pack;
                        self::assertSame($packs[$key],$pack,$key);
                    }
                }
                $a=$versions[$route['source']];
                $b=$versions[$route['destination']];
                self::assertFalse(SuiteRoutes::capability($id,$a,$b)['enabled']);
                self::assertFalse(SuiteRoutes::capability($id,$a,'unknown')['ready']);
                self::assertFalse(SuiteRoutes::capability($id,'unknown',$b)['ready']);
            }
            $_ENV[$flag]='0';
            self::assertSame($old,SuitePlanner::accessSnapshot());
            self::assertSame([],array_intersect_key(MiningContract::recipes(),$added));
        }
        self::assertCount(count(self::REVIEWS),array_unique($snapshots));
        foreach (self::REVIEWS as $name=>$_) $_ENV["SUITES_{$name}_REVIEW"]='1';
        $active=SuiteReport::inventory($versions,true);
        $totals=SuiteReport::totals($active);
        self::assertSame(425,$totals['available']);
        self::assertSame(380,$totals['limitedAvailable']);
        self::assertSame(112,$totals['independentReviews']);
        self::assertSame(425,$totals['installedTestPath']);
        foreach ($recipes as $id=>$recipe) {
            self::assertTrue($active[$id]['mappingCompiled'],$id);
            self::assertSame($recipe['requiresReviewer']??false,$active[$id]['requiresReviewer'],$id);
        }
        foreach ($packs as $key=>$pack) self::assertSame($pack,RequestCatalogue::pack($key),$key);
        foreach ($recipes as $id=>$recipe) self::assertSame($recipe,MiningContract::recipe($id),$id);
        foreach (['SUITES_REVIEW_INBOX','SUITES_DELIVERY','WORKSPACE_WRITE','WORKSPACE_READ','WORKSPACE_EVENTS'] as $gate) {
            $_ENV[$gate]='0';
            self::assertSame([],array_intersect_key($available(),$recipes),$gate);
            $_ENV[$gate]='1';
        }
        $_ENV['SUITES_PRIVATE_LOOKUPS']='0';
        foreach (array_intersect_key($available(),$recipes) as $id=>$row) {
            self::assertContains('finance',SuiteCatalogue::route($id)['policies']);
            self::assertNotContains('private',SuiteCatalogue::route($id)['policies']);
        }
    }

    public function testOperationalProjectionOnlySignalsTruncationAfterFiftyMatches(): void
    {
        foreach (['C160','C371'] as $id) {
            $db=new PDO('sqlite::memory:');
            if ($id==='C160') {
                $db->exec("CREATE TABLE roads(id,status,is_demo);
                    CREATE TABLE sections(id,road_id,section_code,version,status,is_demo);
                    CREATE TABLE requests(id,section_id,road_id,is_demo);
                    CREATE TABLE work_orders(id,road_id,is_demo);
                    CREATE TABLE inspections(id,request_id,work_order_id,section_id,road_id,status,inspection_date,outcome,is_demo INTEGER);
                    INSERT INTO roads VALUES('r','active',0);
                    INSERT INTO sections VALUES('key','r','North',1,'active',0);
                    INSERT INTO requests VALUES('q','key','r',0);
                    INSERT INTO work_orders VALUES('w','r',0);");
                $add=fn(string $key,int $demo)=>$db->prepare("INSERT INTO inspections
                    VALUES(?,'q','w','key','r','recorded','2026-04-11','pass',?)")->execute([$key,$demo]);
            } else {
                $db->exec("CREATE TABLE machines(id,machine_code,version,status,is_demo);
                    CREATE TABLE fitments(id,component_id,machine_id,status,is_demo INTEGER);
                    CREATE TABLE components(id,status,is_demo);
                    INSERT INTO machines VALUES('key','CAT',1,'active',0);");
                $add=static function(string $key,int $demo) use($db) {
                    $db->prepare("INSERT INTO components VALUES(?,'fitted',0)")->execute([$key]);
                    $db->prepare("INSERT INTO fitments VALUES(?,?,'key','fitted',?)")->execute([$key,$key,$demo]);
                };
            }
            $site=['site'=>'Test pit','business'=>'B'];
            $link=['recipe'=>$id,'id'=>'link','revision'=>1,'source_id'=>'a','business_id'=>'B',
                'approved_by'=>'owner','status'=>'read'];
            $policy=['source'=>$site+['installation'=>'a'],'destination'=>$site+['installation'=>'b'],
                'map'=>['source'=>OperationalLookup::bind($db,$id,true,'key'),'destination'=>[]],
                'actor'=>'owner','selection'=>['fields'=>MiningContract::recipe($id)['fields']]];
            $read=fn()=>OperationalLookup::project($db,$link,$policy,'owner');
            $add('000-demo',1);
            for ($i=1;$i<=50;$i++) $add(sprintf('%03d',$i),0);
            $full=$read();
            self::assertCount(50,$full['references']);
            self::assertFalse($full['partial']);
            $add('051',0);
            $more=$read();
            self::assertSame($full['references'],$more['references']);
            self::assertTrue($more['partial']);
        }
    }
}
