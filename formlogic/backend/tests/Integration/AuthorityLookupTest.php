<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Tests\Suites\SuiteConsentFixture;

use FormLogic\Services\AppUserService;
use FormLogic\Services\Workspace\{AuthorityLookup,MiningContract,WorkspaceService};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';

/** Real host preview, activation, live inspection, expiry and revocation with installed disposable packs. */
final class AuthorityLookupTest extends TestCase
{
    use SpecialistFixture;

    private array $previous=[];

    protected function tearDown(): void
    {
        foreach ($this->previous as $name=>$value) {
            if ($value===null) unset($_ENV[$name]); else $_ENV[$name]=$value;
        }
    }

    private function row(string $app,string $table,string $id,array $values): void
    {
        $date='2026-01-01T04:00:00Z';
        $fields=['id'=>$id,'created_at'=>$date] + $values;
        if (!in_array($table,['issue_items','revisions'],true)) $fields['updated_at']=$date;
        $this->seed($app,"INSERT INTO $table(".implode(',',array_keys($fields)).') VALUES('.
            implode(',',array_fill(0,count($fields),'?')).')',array_values($fields));
    }

    private function populate(string $recipe,string $s,string $d): void
    {
        $name='Confidential';
        $date='2026-01-01';
        if ($recipe==='C269') {
            $this->row($s,'imports','source',['import_code'=>'IMP-01','title'=>$name,'client_name'=>$name,'status'=>'in_review',
                'is_internal'=>0]);
            foreach (['first','second','internal','warning','resolved','hidden'] as $index=>$x) {
                $this->row($s,'staged_rows','row'.$x,['row_code'=>'R'.$x,'import_id'=>'source',
                    'row_number'=>$index+1,'is_internal'=>(int)($x==='hidden')]);
                $this->row($s,'issues',$x,['issue_code'=>'I'.$x,'import_id'=>'source','message'=>$name,
                    'staged_row_id'=>'row'.$x,'is_internal'=>(int)($x==='internal'),
                    'status'=>$x==='resolved'?'resolved':'open','severity'=>$x==='warning'?'warning':'error']);
            }
            $this->row($d,'scenarios','sc',['scenario_code'=>'IMP-01','title'=>$name,'status'=>'active','is_internal'=>0]);
            $this->row($d,'builds','build',['build_code'=>'UAT1','build_seq'=>1,'release_name'=>$name,'status'=>'in_testing']);
            $this->row($d,'runs','run',['run_code'=>'RUN1','build_id'=>'build','scenario_id'=>'sc','build_seq_snapshot'=>1,
                'status'=>'failed','latest_outcome_id'=>'target','latest_outcome_build_id'=>'build','is_internal'=>0]);
            $this->row($d,'outcomes','target',['outcome_code'=>'OUT1','build_id'=>'build','executed_build_id'=>'build',
                'run_id'=>'run','scenario_id'=>'sc','result'=>'failed','actual_outcome'=>$name,'executed_at'=>'2026-01-01T04:00:00Z',
                'status'=>'recorded','is_internal'=>0]);
        } elseif ($recipe==='C035') {
            $this->row($s,'customers','c',['customer_code'=>'C01','company_name'=>$name]);
            $this->row($s,'sites','source',['site_code'=>'SUN-01','customer_id'=>'c','site_name'=>$name]);
            $this->row($s,'visits','v',['visit_ref'=>'V01','customer_id'=>'c','site_id'=>'source','scheduled_date'=>$date,
                'completed_date'=>$date,'status'=>'completed']);
            foreach (['a'=>'cleaned','b'=>'skipped'] as $a=>$status) {
                $this->row($s,'arrays',$a,['array_code'=>'A'.$a,'customer_id'=>'c','site_id'=>'source',
                    'roof_section'=>$a,'last_cleaned_date'=>$date]);
                $this->row($s,'sections','sec'.$a,['visit_id'=>'v','site_id'=>'source','array_id'=>$a,
                    'section_status'=>$status,'roof_section_snapshot'=>$a]);
            }
            $this->row($d,'leads','l',['lead_code'=>'L01','customer_name'=>$name,'enquiry_date'=>$date,'stage'=>'site_assessed']);
            $this->row($d,'sites','target',['site_code'=>'SUN-01','lead_id'=>'l','street_address'=>$name,'assessed_date'=>$date]);
        } elseif ($recipe==='C187') {
            $this->row($s,'owners','o',['owner_code'=>'O1','full_name'=>$name]);
            $this->row($s,'horses','source',['horse_code'=>'HOR-01','owner_id'=>'o','name'=>$name]);
            $this->row($s,'board_packages','p',['package_code'=>'P1','name'=>$name]);
            foreach (['first','last'] as $stall) $this->row($s,'stalls',$stall,['stall_code'=>'S'.$stall,'name'=>$name]);
            $this->row($s,'agreements','a',['agreement_code'=>'A1','owner_id'=>'o','horse_id'=>'source',
                'package_id'=>'p','start_date'=>$date,'current_stall_id'=>'last']);
            $this->row($s,'moves','m',['move_code'=>'M1','horse_id'=>'source','agreement_id'=>'a',
                'from_stall_id'=>'first','to_stall_id'=>'last','move_date'=>$date]);
            $this->row($d,'horses','target',['horse_code'=>'HOR-01','name'=>$name]);
        } elseif ($recipe==='C259') {
            $this->row($s,'scripts','s',['script_code'=>'SC01','client_name'=>$name,'voice_artist_name'=>$name,
                'title'=>$name,'session_date'=>$date,'status'=>'in_review']);
            $this->row($s,'lines','l',['line_code'=>'L01','script_id'=>'s','line_number'=>18,'display_label'=>'18',
                'script_text'=>$name,'revision_no'=>3,'status'=>'recorded']);
            $this->row($s,'takes','source',['take_code'=>'TK-01','script_id'=>'s','line_id'=>'l','take_number'=>1,
                'line_revision_no'=>3,'take_ref'=>$name,'file_ref'=>$name,'status'=>'selected']);
            $this->row($d,'projects','p',['project_code'=>'P01','title'=>$name,'artist_name'=>$name]);
            $this->row($d,'tracks','t',['track_code'=>'T01','project_id'=>'p','title'=>$name]);
            $this->row($d,'takes','target',['take_code'=>'TK-01','project_id'=>'p','track_id'=>'t','is_internal'=>0]);
        } elseif ($recipe==='C342') {
            $this->row($s,'operators','source',['operator_code'=>'OP-01','business_name'=>$name,'location_town'=>$name]);
            $this->row($s,'listings','listing',['listing_code'=>'L1','operator_id'=>'source','title'=>$name,
                'location_town'=>$name,'info_verified_at'=>$date,'needs_info_update'=>0]);
            $this->row($d,'suppliers','target',['supplier_code'=>'OP-01','name'=>$name]);
        } elseif ($recipe==='C432') {
            $this->row($s,'clients','source',['client_code'=>'CL-01','company_name'=>$name]);
            $this->row($s,'providers','p',['provider_code'=>'P1','name'=>$name]);
            $this->row($s,'services','service',['service_code'=>'SR1','client_id'=>'source','provider_id'=>'p',
                'service_name'=>$name,'provider_renewal_date'=>'2026-11-07']);
            $this->row($d,'clients','target',['client_code'=>'CL-01','company_name'=>$name]);
        } elseif ($recipe==='C041') {
            $this->row($s,'projects','source',['project_code'=>'DRAW-01','project_name'=>$name]);
            $this->row($s,'drawings','dr',['project_id'=>'source','sheet_number'=>'S1','title'=>$name,
                'current_revision_id'=>'rev','current_revision_code'=>'A']);
            $this->row($s,'revisions','rev',['drawing_id'=>'dr','project_id'=>'source','revision_code'=>'A',
                'revision_seq'=>1,'revision_date'=>$date,'title_snapshot'=>$name]);
            $this->row($s,'issues','iss',['project_id'=>'source','transmittal_ref'=>'ISS01','issue_title'=>$name,
                'purpose'=>'for_construction','issue_date'=>$date,'issued_at'=>'2026-01-01T04:00:00Z','status'=>'issued']);
            $this->row($s,'issue_items','line',['drawing_id'=>'dr','issue_id'=>'iss','revision_id'=>'rev',
                'sheet_number_snapshot'=>'S1','title_snapshot'=>$name,'discipline_snapshot'=>'arch','sheet_size_snapshot'=>'A1',
                'scale_snapshot'=>'A','revision_code_snapshot'=>'A','revision_date_snapshot'=>$date]);
            $this->row($d,'projects','target',['project_code'=>'DRAW-01','client_name'=>$name]);
        } elseif ($recipe==='C071') {
            $this->row($s,'vehicles','source',['vehicle_code'=>'VEH-01','registration_plate'=>'HIDDEN',
                'name'=>$name,'depot_location'=>'Site A','is_internal'=>0]);
            $this->row($d,'vehicles','target',['rego'=>'HIDDEN','make'=>$name,'model'=>$name,'customer_name'=>$name,
                'external_ref_id'=>'VEH-01']);
            $this->row($d,'vehicles','wrong',['rego'=>'HIDDEN-2','make'=>$name,'model'=>$name,'customer_name'=>$name,
                'external_ref_id'=>'VEH-1']);
            $this->row($d,'vehicles','private',['rego'=>'HIDDEN-3','make'=>$name,'model'=>$name,'customer_name'=>$name,
                'external_ref_id'=>'Confidential']);
        } elseif ($recipe==='C151') {
            $this->row($s,'zones','z',['zone_code'=>'Z01','name'=>$name]);
            $this->row($s,'meters','source',['meter_code'=>'WAT-01','zone_id'=>'z','name'=>$name,'install_date'=>$date]);
            $this->row($d,'meters','target',['meter_code'=>'WAT-01','utility_type'=>'water','unit'=>'kL','name'=>$name]);
        } elseif ($recipe==='C174') {
            $this->row($s,'sites','s',['site_code'=>'S01','name'=>$name,'intake_date'=>$date]);
            $this->row($s,'items','source',['tag_code'=>'FUR-01','site_id'=>'s','title'=>$name,'category'=>'Furniture',
                'storage_location'=>$name,'catalogued_date'=>$date,'condition_grade'=>'good']);
            $this->row($d,'rooms','r',['room_code'=>'R1','room_name'=>$name,'client_name'=>$name,'project_name'=>$name]);
            $this->row($d,'products','target',['product_code'=>'FUR-01','room_id'=>'r','item_name'=>$name,
                'category'=>'furniture','is_internal'=>0]);
        } elseif ($recipe==='C210') {
            $this->row($s,'collections','c',['collection_code'=>'C1','name'=>$name]);
            $this->row($s,'samples','sam',['collection_id'=>'c','sample_code'=>'SAM-01','look_name'=>$name,'status'=>'on_loan']);
            $this->row($s,'stylists','sty',['stylist_code'=>'ST1','full_name'=>$name,'publication_or_agency'=>$name]);
            $this->row($s,'loans','source',['loan_code'=>'L01','stylist_id'=>'sty','sample_id'=>'sam','publication'=>$name,
                'shoot_date'=>$date,'dispatched_date'=>$date,'agreed_return_date'=>'2026-02-07','status'=>'out']);
            $this->row($d,'clients','client',['client_code'=>'CL1','full_name'=>$name,'consultation_date'=>$date]);
            $this->row($d,'garments','target',['garment_code'=>'SAM-01','client_id'=>'client','name'=>$name,
                'category'=>'outfit','acquired_date'=>$date]);
        }
    }

    public static function pairs(): iterable
    {
        yield 'C035'=>['C035','sites'];
        yield 'C269'=>['C269','imports'];
        yield 'C187'=>['C187','horses'];
        yield 'C259'=>['C259','takes'];
        yield 'C342'=>['C342','operators'];
        yield 'C432'=>['C432','clients'];
        yield 'C041'=>['C041','projects'];
        yield 'C071'=>['C071','vehicles'];
        yield 'C151'=>['C151','meters'];
        yield 'C174'=>['C174','items'];
        yield 'C210'=>['C210','loans'];
    }

    #[DataProvider('pairs')]
    public function testLookupLifecycle(string $recipe,string $sourceTable): void
    {
        [$s,$d]=$this->pair($recipe);
        foreach (['WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_CONNECTION_EPOCH'] as $name) {
            $this->previous[$name]=$_ENV[$name]??null;
            $_ENV[$name]=$name==='WORKSPACE_CONNECTION_EPOCH'?bin2hex(random_bytes(20)):'1';
        }
        $links=new WorkspaceService($this->mysql,$this->native,new AppUserService($this->mysql));
        $spec=MiningContract::recipe($recipe);
        foreach (['source'=>$s,'destination'=>$d] as $side=>$app) {
            [$t,$k]=explode('.',AuthorityLookup::PACKS[$spec[$side]][4]);
            $this->seed($app,"UPDATE $t SET setup_completed=1,$k='Site A'");
        }
        $this->populate($recipe,$s,$d);
        $overview=$links->run($s,$this->user);
        self::assertSame($spec,$overview['recipes'][$recipe]);
        $business=$links->run($s,$this->user,['operation'=>'business','label'=>'Lookup Company'])['id'];
        $input=['recipe'=>$recipe,'business'=>$business,'destination'=>$d,'reference'=>'source','target'=>'target',
            'selection'=>array_intersect_key($spec,array_flip(['fields','targetFields'])),'expiresAt'=>time()+300];
        foreach (['source'=>$s,'target'=>$d] as $id=>$instance) {
            $choices=$links->run($s,$this->user,$input+['operation'=>'choices','instance'=>$instance]);
            self::assertContains($id,array_column($choices['rows'],'id'));
            self::assertStringNotContainsString('Confidential',json_encode($choices,JSON_THROW_ON_ERROR));
        }
        $preview=fn(array $override=[])=>$links->run($s,$this->user,$override+$input+['operation'=>'preview','confirmedSite'=>true]);
        $this->denied('site_confirmation_required',fn()=>$preview(['confirmedSite'=>false]));
        $this->denied('grant_expired',fn()=>$preview(['expiresAt'=>time()-1]));
        [$targetSettings,$site]=explode('.',AuthorityLookup::PACKS[$spec['destination']][4]);
        $this->seed($d,"UPDATE $targetSettings SET $site='Site B'");
        $this->denied('cross_site',fn()=>$preview());
        $this->seed($d,"UPDATE $targetSettings SET $site='Site A'");
        if ($recipe==='C071') $this->denied('exact_code_required',fn()=>$preview(['target'=>'wrong']));
        $activate=$input+['operation'=>'activate','enrol'=>true,'confirmedSite'=>true,'confirm'=>$preview()['digest']];
        $this->denied('stale_preview',fn()=>$links->run($s,$this->user,['confirm'=>'bad']+$activate));
        $proof=null;
        if ($recipe==='C041' && SuiteConsentFixture::requested()) {
            $proof=new SuiteConsentFixture($this->mysql,$this->native,$this->pack,$this->user,$this->tmp,$s,$input+['confirmedSite'=>true]);
            $link=$proof->activate($preview()['reviewFields']);
        } else {
            $link=$links->run($s,$this->user,$activate);
        }
        $request=['link'=>$link['id'],'revision'=>$link['revision']];
        $read=fn(string $app)=>$links->run($app,$this->user,$request+['operation'=>'inspect'])['state'];
        $proof?->verify($link,fn()=>$read($d));
        self::assertTrue($read($s)['destinationOnly']);
        $state=$read($d);
        self::assertSame($state,$read($d));
        self::assertStringNotContainsString('Confidential',json_encode($state,JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('HIDDEN',json_encode($state,JSON_THROW_ON_ERROR));
        self::assertCount(1,$state['references']);
        $ref=$state['references'][0];
        self::assertSame($spec['fields'],array_keys($ref));
        foreach ($ref as $name=>$value) {
            if (str_ends_with($name,'_ref')) self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D',$value);
        }
        if ($recipe==='C035') {
            self::assertSame('2026-01-01',$ref['service_date']);
            $this->seed($s,"UPDATE sections SET section_status='access_delayed' WHERE id='seca'");
            self::assertSame([],$read($d)['references']);
        }
        if ($recipe==='C269') {
            self::assertSame(2,$ref['error_count']);
            $this->seed($s,"UPDATE issues SET status='resolved' WHERE id IN ('first','second')");
            self::assertSame(0,$read($d)['references'][0]['error_count']);
            // The app refuses to edit the run on its own. The build itself can move on.
            $this->seed($d,"UPDATE builds SET build_seq=2");
            $this->denied('mapping_missing',fn()=>$read($d));
            $this->seed($d,"UPDATE builds SET build_seq=1");
        }
        if ($recipe==='C187') {
            $this->seed($s,"UPDATE moves SET status='voided' WHERE id='m'");
            self::assertSame([],$read($d)['references']);
        }
        if ($recipe==='C259') {
            $this->seed($s,"UPDATE lines SET revision_no=4 WHERE id='l'");
            $this->denied('mapping_missing',fn()=>$read($d));
            $this->seed($s,"UPDATE lines SET revision_no=3 WHERE id='l'");
        }
        if ($recipe==='C342') {
            $this->seed($s,"UPDATE listings SET needs_info_update=1 WHERE id='listing'");
            self::assertSame([],$read($d)['references']);
        }
        if ($recipe==='C432') {
            self::assertSame('2026-11-07',$ref['renewal_date']);
            $this->seed($s,"UPDATE providers SET status='inactive' WHERE id='p'");
            self::assertSame([],$read($d)['references']);
        }
        if ($recipe==='C041') {
            self::assertSame('UTC',$ref['issued_at']['zone']);
            $this->seed($s,"UPDATE drawings SET current_revision_code='B' WHERE id='dr'");
            self::assertSame([],$read($d)['references']);
            $this->seed($s,"UPDATE drawings SET current_revision_code='A' WHERE id='dr'");
            $this->seed($s,"UPDATE issues SET status='cancelled' WHERE id='iss'");
            self::assertSame([],$read($d)['references']);
        }
        if ($recipe==='C071') {
            $this->seed($d,"UPDATE vehicles SET external_ref_id='VEH-01' WHERE id='wrong'");
            $this->denied('mapping_missing',fn()=>$read($d));
            $this->seed($d,"UPDATE vehicles SET external_ref_id='VEH-1' WHERE id='wrong'");
        }
        if ($recipe==='C151') {
            self::assertSame('L',$ref['unit']);
            $this->seed($d,"UPDATE meters SET utility_type='electricity',unit='kWh' WHERE id='target'");
            $this->denied('mapping_missing',fn()=>$read($d));
            $this->seed($d,"UPDATE meters SET utility_type='water',unit='kL' WHERE id='target'");
        }
        if ($recipe==='C174') {
            self::assertSame('good',$ref['condition_code']);
            self::assertTrue($ref['available_flag']);
            $this->row($s,'holds','h',['hold_ref'=>'H01','item_id'=>'source','buyer_name'=>'Confidential',
                'hold_date'=>'2026-01-01','expires_on'=>'2026-01-07']);
            self::assertFalse($read($d)['references'][0]['available_flag']);
        }
        if ($recipe==='C210') {
            self::assertSame('2026-02-07',$ref['due_date']);
            $this->seed($s,"UPDATE loans SET status='partially_returned' WHERE id='source'");
            self::assertSame($ref,$read($d)['references'][0]);
            $this->seed($s,"UPDATE loans SET status='returned' WHERE id='source'");
            $this->denied('mapping_missing',fn()=>$read($d));
            $this->seed($s,"UPDATE loans SET status='out' WHERE id='source'");
        }
        $this->denied('read_only',fn()=>$links->run($d,$this->user,$request+['operation'=>'enable']));
        $this->seed($s,"UPDATE $sourceTable SET version=version+1 WHERE id='source'");
        $this->denied('mapping_changed',fn()=>$read($d));
        $links->run($s,$this->user,$request+['operation'=>'revoke']);
        $this->denied('stale_revision',fn()=>$read($d));
        $this->denied('inactive_link',fn()=>$links->run($d,$this->user,
            ['operation'=>'inspect','revision'=>$request['revision']+1]+$request));
    }
}
