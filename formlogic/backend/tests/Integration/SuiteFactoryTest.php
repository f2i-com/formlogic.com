<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\{AppUserService, FileStorageService, PlanService};
use FormLogic\Services\Suites\{SuiteHome, SuiteJobs, SuitePlanner, SuiteRoutes, SuiteStore, SuiteWorker};
use FormLogic\Services\Workspace\{MiningContract, WorkspaceService};
use FormLogic\Tests\Suites\SuitePackFixture;
use PDO;
use PHPUnit\Framework\TestCase;

/** Released manufacturing core. Guest APIs create the sample, findings, approval and new revision. */
final class SuiteFactoryTest extends TestCase
{
    use SpecialistFixture { setUp as private prepare; }
    private array $before=[];

    protected function setUp(): void
    {
        $this->before=$_ENV;
        $this->prepare();
        $_ENV['SUITES_DELIVERY']=$_ENV['SUITES_INSTALL']=$_ENV['WORKSPACE_READ']='1';
        $_ENV['WORKSPACE_WRITE']=$_ENV['WORKSPACE_EVENTS']='0';
        $_ENV['WORKSPACE_CONNECTION_EPOCH']=bin2hex(random_bytes(16));
    }

    protected function tearDown(): void
    {
        $_ENV=$this->before;
    }

    public function testCurrentApprovalCannotMoveToAnotherRevision(): void
    {
        $users=new AppUserService($this->mysql);
        $host=new WorkspaceService($this->mysql,$this->native,$users);
        $routes=new SuiteRoutes($this->mysql,$host,$this->native);
        $plans=new PlanService($this->mysql,new FileStorageService(['storagePath'=>"$this->tmp/uploads"]),[]);
        $store=new SuiteStore($this->mysql,$plans);
        $importer=SuitePackFixture::importer($this->mysql,$this->pack,$plans,$this->native);
        $planner=new SuitePlanner($store,$importer);
        $jobs=new SuiteJobs($store,$planner);
        $worker=new SuiteWorker($store,$importer,$routes);
        $home=new SuiteHome($store,$routes,$jobs,$users,$this->native);
        $site='Test engineering';
        $plan=$planner->plan($this->user,['selections'=>['S10'],'siteId'=>$site,
            'instanceKey'=>bin2hex(random_bytes(8)),'businessName'=>$site]);
        self::assertSame([],$plan['blockers']);
        $job=$jobs->enqueue($this->user,$plan['planId'],$plan['digest'],$plan['planId']);
        $worker->run();
        $result=$jobs->status($this->user,$job['jobId']);
        self::assertSame($result['total'],$result['completed'],json_encode($result));
        $suite=$result['installationId'];
        $installed=$home->show($this->user,$suite);
        self::assertCount(8,$installed['apps']);
        self::assertCount(7,$installed['connections']);
        self::assertFalse($installed['fullyConnected']);
        ['FL-095'=>$specs,'FL-092'=>$bom]=$installed['bindings'];
        $review=fn(array $in)=>$routes->review($suite,$this->user,
            ['decisions'=>[$in+['routeId'=>'C137','revision'=>1]]])['results'][0];
        foreach ($installed['connections'] as $row) {
            self::assertFalse($row['enabled']);
            if ($row['id']==='C137') {
                self::assertTrue($row['ready'],json_encode($row));
                continue;
            }
            self::assertSame('blocked',$row['state']);
            $refused=$review(['operation'=>'preview','routeId'=>$row['id']]);
            self::assertFalse($refused['success']);
            self::assertSame($row['reason'],$refused['code']);
        }

        $this->api($specs,'/api/bootstrap');
        $this->api($bom,'/api/bootstrap');
        $this->api($specs,'/api/setup',['company_name'=>$site,'currency'=>'AUD','date_format'=>'DD/MM/YYYY',
            'dimension_unit'=>'mm','default_spec_fields'=>['Diameter'],'reviewer_roles'=>['QA Inspector'],
            'min_passing_findings'=>1,'require_photo_for_approval'=>false,'gst_percent'=>10]);
        $this->api($bom,'/api/setup',['business_name'=>$site,'currency'=>'AUD','date_format'=>'DD/MM/YYYY',
            'unit_system'=>'metric','default_component_unit'=>'ea','default_labour_rate_cents'=>0,
            'default_overhead_pct'=>0,'default_target_margin_pct'=>0,'gst_percent'=>0]);
        $this->api($bom,'/api/components',['component_code'=>'CMP-01','name'=>'Bearing','component_type'=>'material',
            'unit'=>'ea','unit_cost_cents'=>1000,'internal_supplier_notes'=>'Confidential costs']);
        $snapshot=fn()=>$this->native->withDatabase($bom,fn(PDO $db)=>$db->query('SELECT * FROM components ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
        $before=$snapshot();
        $supplier=$this->api($specs,'/api/suppliers',['company_name'=>'Test vendor',
            'internal_supplier_notes'=>'Confidential supplier'])['supplier']['id'];
        $revision=['authored_by'=>'Confidential author','requirements'=>[
            ['key'=>'od','label'=>'Diameter','target'=>'64.00','tolerance'=>'0.05','unit'=>'mm','is_critical'=>true]]];
        $spec=$this->api($specs,'/api/specifications',['product_name'=>'Bearing','category'=>'mechanical',
            'initial_revision'=>['revision_code'=>'Rev A','change_summary'=>'Initial specification']+$revision]);
        $id=$spec['specification']['id'];
        $sample=$this->api($specs,'/api/samples',['specification_id'=>$id,'revision_id'=>$spec['revisions'][0]['id'],
            'supplier_id'=>$supplier,'requested_date'=>gmdate('Y-m-d'),'expected_date'=>gmdate('Y-m-d',time()+432000),
            'quantity_units'=>3,'quoted_unit_cost_cents'=>1320,'tooling_cost_cents'=>45000,'sample_fee_cents'=>12000])['sample'];
        $path='/api/samples/'.$sample['id'];
        $received=$this->api($specs,$path.'/receive',['version'=>$sample['version'],'received_date'=>gmdate('Y-m-d')])['sample'];
        $inspector=['reviewer_name'=>'Confidential inspector','reviewer_role'=>'QA Inspector'];
        $this->api($specs,$path.'/findings',['requirement_key'=>'od','requirement_label'=>'Diameter',
            'target_spec'=>'64.00','measured_value'=>'64.01','unit'=>'mm','result'=>'pass','is_critical'=>true]+$inspector);
        $choices=fn(string $app)=>$host->run($specs,$this->user,['operation'=>'choices','recipe'=>'C137',
            'business'=>$installed['businessId'],'instance'=>$app])['rows'];
        self::assertSame([],$choices($specs));
        $this->api($specs,$path.'/decide',['version'=>$received['version'],'decision'=>'approved',
            'decision_notes'=>'Confidential test decision']+$inspector);
        $eligible=$choices($specs);
        self::assertCount(1,$eligible);
        $local=$choices($bom);
        self::assertCount(1,$local);
        $fields=array_intersect_key(MiningContract::recipe('C137'),['fields'=>1,'targetFields'=>1]);
        $in=['reference'=>$eligible[0]['id'],'target'=>$local[0]['id'],'selection'=>$fields,
            'expiresAt'=>time()+3600,'confirmedSite'=>true,'factoryMatch'=>true];
        self::assertSame('missing_mapping',$review(['operation'=>'preview','factoryMatch'=>false]+$in)['code']);
        self::assertSame('site_confirmation_required',$review(['operation'=>'preview','confirmedSite'=>false]+$in)['code']);
        $offer=$review(['operation'=>'preview']+$in);
        self::assertTrue($offer['success'],json_encode($offer));
        $preview=$offer['preview'];
        self::assertSame(['spec_ref','revision_ref','approved_at'],array_keys($preview['reviewFields']));
        self::assertStringNotContainsString('Confidential',json_encode($preview));
        $grant=$review(['operation'=>'activate','enrol'=>true,'confirm'=>$preview['digest']]+$in);
        self::assertTrue($grant['success'],json_encode($grant));
        $ctx=['link'=>$grant['linkId'],'revision'=>$grant['linkRevision']];
        $inspect=fn()=>$host->run($bom,$this->user,['operation'=>'inspect']+$ctx);
        self::assertSame([$preview['reviewFields']],$inspect()['state']['references']);
        self::assertFalse($inspect()['canPropose']);
        self::assertSame($before,$snapshot());
        $revB=$this->api($specs,"/api/specifications/$id/revisions",
            ['revision_code'=>'Rev B','change_summary'=>'Changed requirements']+$revision)['revision'];
        self::assertSame('unreviewed',$revB['approval_status']);
        self::assertSame(0,$revB['approved_for_production']);
        self::assertSame([],$choices($specs));
        $this->denied('stale_record',$inspect);
        self::assertSame('stale_record',$review(['operation'=>'preview']+$in)['code']);
        self::assertSame($before,$snapshot());
    }
}
