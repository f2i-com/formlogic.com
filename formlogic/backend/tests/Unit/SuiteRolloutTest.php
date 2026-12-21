<?php
declare(strict_types=1);
namespace FormLogic\Tests\Unit;

use FormLogic\Services\Suites\{SuiteCatalogue,SuiteFailure,SuiteMigrations,SuitePackage,SuiteRollout};
use PHPUnit\Framework\TestCase;

final class SuiteRolloutTest extends TestCase
{
    private array $saved;

    protected function setUp(): void { $this->saved=$_ENV; }
    protected function tearDown(): void { $_ENV=$this->saved; }

    public function testEveryPresetIsScopedSeparately(): void
    {
        $target=['ownerId'=>'owner','businessId'=>'business','siteId'=>'East',
            'release'=>SuiteCatalogue::DIGEST,'pins'=>SuitePackage::DIGEST];
        $rules=[];
        foreach (SuiteCatalogue::release()['suites'] as $suite) {
            foreach ([$suite['id'],...array_column($suite['options'],'id')] as $key) {
                $rules[]=$target+['selections'=>[$key]];
            }
        }
        self::assertCount(200,$rules);
        $_ENV['SUITES_ROLLOUT']=json_encode($rules,JSON_THROW_ON_ERROR);
        self::assertSame('pilot',SuiteRollout::mode());
        $row=['owner_id'=>'owner','business_id'=>'business','site'=>'East','release_id'=>SuiteCatalogue::DIGEST];
        foreach ($rules as $rule) {
            $selection=['selections'=>$rule['selections'],'exclude'=>[]];
            $suite=$row+['selection_json'=>json_encode($selection)];
            self::assertTrue(SuiteRollout::allowsInstallation($suite));
            self::assertFalse(SuiteRollout::allowsInstallation(['site'=>'east']+$suite));
            self::assertFalse(SuiteRollout::allowsInstallation(['owner_id'=>'other']+$suite));
            self::assertFalse(SuiteRollout::allowsInstallation(['business_id'=>'other']+$suite));
            self::assertFalse(SuiteRollout::allowsInstallation(['release_id'=>'other']+$suite));
        }
        $this->expectException(SuiteFailure::class);
        $this->expectExceptionMessage('suite_rollout_restricted');
        SuiteRollout::requireSelection('owner','business','East',['S12','S16'],[]);
    }

    public function testInvalidAndPausedPoliciesDenyNewWork(): void
    {
        $rule=['ownerId'=>'owner','businessId'=>'business','siteId'=>'East',
            'release'=>SuiteCatalogue::DIGEST,'pins'=>SuitePackage::DIGEST,'selections'=>['S12']];
        $plan=['actor'=>'owner','businessId'=>'business','siteId'=>'East','selection'=>['selections'=>['S12'],'exclude'=>[]]];
        foreach (['','paused','{}','[null]','false','[]',json_encode([['pins'=>'other']+$rule]),
            json_encode([$rule,['selections'=>['bogus']]+$rule]),json_encode([$rule+['exclude'=>null]])] as $value) {
            $_ENV['SUITES_ROLLOUT']=$value;
            self::assertSame($value==='paused'?'paused':'invalid',SuiteRollout::mode());
            SuiteRollout::requirePlan($plan+['action'=>'pause']);
            SuiteRollout::requirePlan($plan+['action'=>'detach']);
            try {
                SuiteRollout::requirePlan($plan+['action'=>'install']);
                self::fail('Unapproved pilot');
            } catch (SuiteFailure $e) {
                self::assertSame(403,$e->getCode());
            }
        }
    }

    public function testPackagedMigrationsMatchBothReleaseInputs(): void
    {
        $root=dirname(__DIR__,4);
        $actual=array_values(SuiteMigrations::sources());
        $receipt=json_decode(file_get_contents($root.'/docs/suites/site-14.json'),true,64,JSON_THROW_ON_ERROR);
        self::assertCount(2,$actual);
        foreach (['handoffs/001_grants.sql','release/002_setup.sql'] as $i=>$relative) {
            $original=file_get_contents($root.'/scripts/suites/'.$relative);
            self::assertSame(str_replace("\r\n","\n",$original),$actual[$i]);
            self::assertSame($receipt['migrations']['migrations/'.basename($relative)],hash('sha256',$actual[$i]));
        }
    }
}
