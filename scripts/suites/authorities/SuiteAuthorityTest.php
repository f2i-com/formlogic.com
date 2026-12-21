<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\AcceptedAuthority;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SuitePeerFixture.php';
require_once __DIR__.'/SyntheticGuestRows.php';

/** Candidate only. Run inside the disposable CLI tree built by stage.py. */
final class SuiteAuthorityTest extends TestCase
{
    use SuitePeerFixture, SyntheticGuestRows;

    public static function cases(): iterable
    {
        foreach (AcceptedAuthority::PLANS as $id=>$_) {
            foreach (['acknowledge','decline'] as $op) yield "$id-$op"=>[$id,$op];
        }
    }

    private function guestRelease(string $application,string $pack): array
    {
        $root=realpath(getenv('WORKSPACE_TEST_ROOT'));
        self::assertSame('testing',getenv('APP_ENV'));
        self::assertIsString($root);
        $path=$this->native->withDatabase($application,static function(PDO $db) {
            return realpath($db->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file']);
        },true);
        self::assertIsString($path);
        self::assertStringStartsWith($root.DIRECTORY_SEPARATOR,$path);
        $fixture=getenv('FORMLOGIC_AUTHORITY_ROOT').'/'.$pack.'/acceptance.php';
        $guest=getenv('FORMLOGIC_AUTHORITY_GUESTS').'/'.$pack;
        self::assertFileExists($fixture);
        self::assertDirectoryExists($guest);
        $env=array_intersect_key(getenv(),array_flip(['PATH','SystemRoot','WINDIR','TEMP','TMP','HOME','USERPROFILE','COMSPEC']));
        $env+=['APP_ENV'=>'testing','WORKSPACE_TEST_ROOT'=>$root,'FORMLOGIC_AUTHORITY_TEST_ROOT'=>$root,
            'FL_SUITE_FIXTURE_ROOT'=>$root,'FL_SUITE_FIXTURE_OWNER'=>$this->user,'FORMLOGIC_USER_ID'=>$this->user];
        $descriptors=[0=>['pipe','r'],1=>['pipe','w'],2=>STDERR];
        $proc=proc_open([PHP_BINARY,$fixture,$guest,'--fixture',$application,$path],$descriptors,$pipes,$root,$env);
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $text=stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0,proc_close($proc),'Guest authority failed');
        return json_decode($text,true,10,JSON_THROW_ON_ERROR);
    }

    #[DataProvider('cases')]
    public function testCurrentRelease(string $id,string $op): void
    {
        $consent=['confirmedRelease'=>true];
        $permission='review';
        if ($id==='C075') {
            $consent['checkPeriodConfirmed']=true;
            $permission='ledger';
        }
        if (in_array($id,['C176','C253','C260'],true)) {
            $consent['confirmedPrivate']=true;
            $permission='private';
        }
        $this->peerCase($id,$op,'SUITES_RELEASE_REVIEW',$permission,$consent,
            function(string $a,string $b) use ($id): callable {
                $guest=$this->guestRelease($a,AcceptedAuthority::PLANS[$id][0]);
                $day=gmdate('Y-m-d');
                $active=['status'=>'active'];
                [$records,$table]=match ($id) {
                    'C075'=>[['skus'=>$active+['sku_code'=>$guest['sku'],'uom'=>'pane'],
                        'orders'=>['order_number'=>'P1','order_date'=>$day,'customer_reference'=>$guest['route_ref'],
                            'due_date'=>$guest['service_date'],'status'=>'open'],
                        'lines'=>['order_id'=>'1','sku_id'=>'1','ordered_qty'=>$guest['quantity'],'picked_qty'=>0,
                            'outstanding_qty'=>$guest['quantity'],'status'=>'open']],'lines'],
                    'C176'=>[['plots'=>$active+['plot_code'=>$guest['plot_code']],'species'=>$active,
                        'cohorts'=>$active+['plot_id'=>'1','original_planted_count'=>1],
                        'visits'=>['plot_id'=>'1','visit_code'=>'VISIT1','visit_date'=>substr($guest['received_at'],0,10),'status'=>'completed'],
                        'observations'=>['status'=>'recorded','plot_id'=>'1','cohort_id'=>'1','visit_id'=>'1','original_planted_snapshot'=>1,
                            'original_surviving_count'=>1,'original_survival_bps'=>10000]],'observations'],
                    'C260'=>[['clients'=>$active,'jobs'=>['job_code'=>'PR2','status'=>'draft','job_type'=>'other',
                        'delivery_date'=>$day,'quantity'=>$guest['quantity'],'unit_label'=>$guest['unit'],
                        'width_mm'=>210,'height_mm'=>297]],'jobs'],
                    'C253'=>[['clients'=>$active,'jobs'=>['job_code'=>'PR1','status'=>'draft','job_type'=>'other',
                        'delivery_date'=>$day,'quantity'=>$guest['quantity'],'unit_label'=>$guest['unit'],
                        'width_mm'=>$guest['width_mm'],'height_mm'=>$guest['height_mm']]],'jobs'],
                    'C281'=>[['projects'=>$active+['start_date'=>$day,'baseline_due_date'=>$guest['deliveryDate'],
                            'approved_due_date'=>$guest['deliveryDate']],
                        'milestones'=>['milestone_code'=>'D1','status'=>'planned','project_id'=>'1','is_internal'=>0,
                            'baseline_due_date'=>$guest['deliveryDate'],'approved_due_date'=>$guest['deliveryDate']]],'milestones'],
                };
                $this->populate($b,$records);
                return fn(string $key)=>$this->seed($b,"UPDATE $table SET version=version+1 WHERE id=?",[$key]);
            },static function(array $facts) use ($id): void {
                foreach ($facts as $key=>$value) {
                    if (str_ends_with($key,'_ref')) self::assertMatchesRegularExpression('/^[0-9a-f]{40,64}$/D',$value);
                }
                if ($id==='C075') self::assertSame(['2','pane'],[$facts['quantity'],$facts['unit']]);
                if ($id==='C253') self::assertSame(['3','prints','A4'],[$facts['quantity'],$facts['unit'],$facts['print_size']]);
                if ($id==='C260') self::assertSame(['5','copies'],[$facts['quantity'],$facts['unit']]);
                if ($id==='C176') {
                    self::assertSame(['plot_ref','sample_ref','receipt_ref','received_at'],array_keys($facts));
                    self::assertStringContainsString('2026-01-01T14:00:00',json_encode($facts['received_at']));
                }
                if ($id==='C281') self::assertGreaterThanOrEqual(gmdate('Y-m-d'),$facts['due_date']);
            });
    }
}
