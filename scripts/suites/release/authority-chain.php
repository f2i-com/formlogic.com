<?php
declare(strict_types=1);

namespace FormLogic\Tests\Suites;

use FormLogic\Database\MySQLConnection;
use FormLogic\Services\{AppUserService,NativeAppService};
use FormLogic\Services\Suites\SuiteRoutes;
use FormLogic\Services\Workspace\{PolicyFailure,WorkspaceService};
use PHPUnit\Framework\Assert;

/** Run only within the real setup endpoint test, after explicit owner issue and before withdrawal. */
final class AuthorityChain
{
    public static function review(MySQLConnection $mysql,NativeAppService $native,SuiteRoutes $routes,string $suite,
        string $id,string $a,string $b,string $owner,string $reviewer,int $expires): callable
    {
        Assert::assertSame('testing',getenv('APP_ENV'));
        Assert::assertNotSame($owner,$reviewer);
        $workspace=new WorkspaceService($mysql,$native,new AppUserService($mysql));
        $source=fn(string $op,array $in=[])=>$workspace->run($a,$owner,['operation'=>$op]+$in);
        $home=array_column($routes->routes($suite,$owner),null,'id')[$id];
        Assert::assertSame([true,true,'draft','review',true,'confirmedRelease',$a,$b,$id],
            [$home['ready'],$home['setupEnabled'],$home['state'],$home['workflow'],$home['reviewOnly'],$home['requires'],
             $home['sourceId'],$home['destinationId'],$home['recipe']]);
        $db=$mysql->getConnection();
        $q=$db->prepare('SELECT business_id,revision FROM suite_installations WHERE id=? AND owner_id=?');
        $q->execute([$suite,$owner]);
        $row=$q->fetch(\PDO::FETCH_ASSOC);
        $recipe=$source('overview')['recipes'][$id];
        $scope=['routeId'=>$id,'recipe'=>$id,'revision'=>(int)$row['revision'],'business'=>$row['business_id'],
            'destination'=>$b,'reviewOnly'=>true,'confirmedRelease'=>true,'confirmedSite'=>true,'zone'=>'Australia/Sydney',
            'evidenceRef'=>'TEST-SIGN-02','reviewerId'=>$reviewer,'expiresAt'=>$expires,
            'selection'=>array_intersect_key($recipe,array_flip(['fields','targetFields']))];
        if ($id==='C075') $scope['checkPeriodConfirmed']=true;
        if (in_array($id,['C176','C253','C260'],true)) $scope['confirmedPrivate']=true;
        foreach (['reference'=>$a,'target'=>$b] as $key=>$app) {
            $choices=$source('choices',['instance'=>$app]+$scope)['rows'];
            Assert::assertCount(1,$choices);
            $scope[$key]=$choices[0]['id'];
        }
        $decision=fn(string $op,array $extra=[])=>$routes->review($suite,$owner,
            ['decisions'=>[['operation'=>$op]+$extra+$scope]])['results'][0];
        Assert::assertSame('consent_required',$decision('preview',['confirmedRelease'=>false])['code']);
        Assert::assertSame('outside_release',$decision('preview',['expiresAt'=>$expires+1])['code']);
        $preview=$decision('preview');
        Assert::assertTrue($preview['success'],json_encode($preview));
        $fields=$preview['preview']['reviewFields'];
        Assert::assertNotEmpty($fields);
        $confirm=$preview['preview']['digest'];
        $activated=$decision('activate',['enrol'=>true,'confirm'=>$confirm]);
        Assert::assertTrue($activated['success'],json_encode($activated));
        $q=['link'=>$activated['linkId'],'revision'=>$activated['linkRevision']];
        $inspect=fn()=>$workspace->run($b,$reviewer,['operation'=>'inspect']+$q)['state'];
        $command=$q+compact('confirm');
        Assert::assertSame('commands',$source('enable',$command)['status']);
        Assert::assertSame('review',$source('propose',$command)['status']);
        $waiting=$inspect();
        Assert::assertTrue($waiting['canRespond']);
        Assert::assertSame([$fields],$waiting['references']);
        $result=$workspace->run($b,$reviewer,['operation'=>'acknowledge','manualApproval'=>true,
            'confirm'=>$waiting['decisionToken']]+$q);
        Assert::assertSame('reviewed',$result['status']);
        Assert::assertSame('reviewed',$inspect()['requestStatus']);
        return static function() use ($inspect,$id): void {
            try {
                $inspect();
                Assert::fail('A withdrawn decision remained visible');
            } catch (PolicyFailure $e) {
                Assert::assertContains($e->getMessage(),['mapping_changed','missing_mapping','outside_release']);
            }
            fwrite(STDERR,"Authority chain proof $id".PHP_EOL);
        };
    }
}
