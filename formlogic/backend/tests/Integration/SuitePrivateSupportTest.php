<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\AppUserService;
use FormLogic\Services\Workspace\{PolicyFailure,RequestCatalogue,WorkspaceService};
use FormLogic\Tests\Suites\SuiteConsentFixture;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';

final class SuitePrivateSupportTest extends TestCase
{
    use SpecialistFixture;

    private const DAY='2090-01-03';
    private const STAMP='2026-01-02T00:00:00Z';

    public static function cases(): iterable
    {
        foreach (['C090','C200','C266','C272','C273','C275','C277','C287','C293','C448'] as $id) {
            foreach (['acknowledge','decline'] as $op) yield "$id-$op"=>[$id,$op];
        }
    }

    private function row(string $app,string $table,array $values): void
    {
        $values+=['created_at'=>self::STAMP];
        if (!in_array($table,['booking_resources','messages'],true)) $values+=['updated_at'=>self::STAMP];
        $columns=implode(',',array_keys($values));
        $params=implode(',',array_fill(0,count($values),'?'));
        $this->seed($app,"INSERT INTO $table ($columns) VALUES ($params)",array_values($values));
    }

    private function history(string $app,string $id): string
    {
        $table=$this->design['connections'][$id]['destination_hint'];
        return $this->native->withDatabase($app,static function(PDO $db) use ($table) {
            $rows=$db->query("SELECT * FROM $table ORDER BY rowid")->fetchAll(PDO::FETCH_ASSOC);
            return hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));
        },true);
    }

    /** Use the domain fixtures for eligible records. Return the change that should revoke access. */
    private function source(string $s,string $id): string
    {
        switch ($id) {
            case 'C090':
                $this->row($s,'listings',['id'=>'l','listing_code'=>'L-1','property_address'=>'Private','suburb'=>'Private',
                    'vendor_name'=>'Private','checkin_code'=>'Private']);
                $this->row($s,'inspections',['id'=>'i','inspection_code'=>'I-1','listing_id'=>'l','inspection_date'=>'2026-01-02',
                    'start_time'=>'10:00','end_time'=>'11:00','status'=>'closed']);
                $this->row($s,'visitors',['id'=>'v','visitor_code'=>'V-1','full_name'=>'Private']);
                $this->row($s,'attendances',['id'=>'a','listing_id'=>'l','inspection_id'=>'i','visitor_id'=>'v','checked_in_at'=>self::STAMP,
                    'contact_opt_in'=>1,'contact_preference'=>'phone_call']);
                $this->row($s,'callbacks',['id'=>'r','callback_code'=>'R-1','attendance_id'=>'a','inspection_id'=>'i','listing_id'=>'l',
                    'visitor_id'=>'v','due_at'=>self::DAY]);
                return "UPDATE visitors SET global_do_not_contact=1 WHERE id='v'";
            case 'C200':
                $this->row($s,'rooms',['id'=>'a','room_code'=>'A-1','name'=>'Private']);
                $this->row($s,'practitioners',['id'=>'p','practitioner_code'=>'P-1','full_name'=>'Private','specialty'=>'Private']);
                $this->row($s,'resources',['id'=>'e','resource_code'=>'E-1','name'=>'Equipment']);
                $this->row($s,'bookings',['id'=>'r','booking_code'=>'R-1','practitioner_id'=>'p','room_id'=>'a','booking_date'=>self::DAY,
                    'start_min'=>600,'end_min'=>660,'session_title'=>'Private']);
                $this->row($s,'booking_resources',['id'=>'x','booking_id'=>'r','resource_id'=>'e']);
                return "UPDATE resources SET status='maintenance' WHERE id='e'";
            case 'C266':
                $this->row($s,'publishers',['id'=>'u','publisher_code'=>'U-1','name'=>'Private']);
                $this->row($s,'products',['id'=>'p','product_code'=>'P-1','publisher_id'=>'u','name'=>'Product','licence_type'=>'device']);
                $this->row($s,'contracts',['id'=>'t','contract_code'=>'T-1','publisher_id'=>'u','title'=>'Contract','start_date'=>'2026-01-01',
                    'renewal_date'=>self::DAY]);
                $this->row($s,'pools',['id'=>'l','pool_code'=>'L-1','contract_id'=>'t','product_id'=>'p','publisher_id'=>'u','pool_name'=>'Pool',
                    'licence_type'=>'device','total_seats'=>1]);
                $this->row($s,'assignments',['id'=>'r','assignment_code'=>'R-1','pool_id'=>'l','product_id'=>'p','contract_id'=>'t',
                    'assignee_name'=>'Private','assignee_email'=>'staff@example.test','assigned_date'=>'2026-01-02']);
                return "UPDATE assignments SET status='reclaimed' WHERE id='r'";
            case 'C272':
                $this->row($s,'threads',['id'=>'r','thread_code'=>'R-1','subject'=>'Private','customer_name'=>'Private',
                    'received_date'=>'2026-01-02','due_date'=>self::DAY]);
                $this->row($s,'messages',['id'=>'m','message_code'=>'M-1','thread_id'=>'r','sender_name'=>'Private',
                    'message_date'=>'2026-01-02','body_text'=>'Private','direction'=>'inbound']);
                return "UPDATE threads SET status='closed' WHERE id='r'";
            case 'C273':
                $this->row($s,'clients',['id'=>'c','client_code'=>'C-1','business_name'=>'Private']);
                $this->row($s,'periods',['id'=>'p','period_code'=>'P-1','client_id'=>'c','period_key'=>'2026-01','period_label'=>'January',
                    'period_start_date'=>'2026-01-01','period_end_date'=>'2026-01-31','due_date'=>self::DAY]);
                $this->row($s,'requirements',['id'=>'q','requirement_code'=>'Q-1','client_id'=>'c','title'=>'Private']);
                $this->row($s,'requests',['id'=>'r','request_code'=>'R-1','period_id'=>'p','client_id'=>'c','period_key'=>'2026-01',
                    'requirement_id'=>'q','title'=>'Private','due_date'=>self::DAY]);
                return "UPDATE clients SET status='inactive' WHERE id='c'";
            case 'C275':
                $this->row($s,'languages',['id'=>'l','pair_code'=>'L-1','source_lang_code'=>'en','source_lang_name'=>'English',
                    'target_lang_code'=>'fr','target_lang_name'=>'French']);
                $this->row($s,'projects',['id'=>'p','project_code'=>'P-1','title'=>'Private','client_name'=>'Private','source_lang_code'=>'en',
                    'due_date'=>self::DAY,'quote_status'=>'accepted','glossary_agreed'=>1,'status'=>'in_progress']);
                $this->row($s,'documents',['id'=>'d','doc_code'=>'D-1','project_id'=>'p','title'=>'Private','file_name'=>'Private',
                    'word_count'=>12,'current_source_version_id'=>'v']);
                $this->row($s,'versions',['id'=>'v','version_code'=>'V-1','project_id'=>'p','document_id'=>'d','kind'=>'source',
                    'revision_number'=>1,'file_name'=>'Private','word_count'=>12]);
                $this->row($s,'assignments',['id'=>'r','assignment_code'=>'R-1','project_id'=>'p','document_id'=>'d','language_id'=>'l',
                    'word_count_snapshot'=>12,'source_version_id'=>'v','due_date'=>self::DAY]);
                return "UPDATE languages SET status='inactive' WHERE id='l'";
            case 'C277':
                $this->row($s,'cases',['id'=>'q','case_code'=>'Q-1','claim_title'=>'Private','policyholder_name'=>'Private','insurer_name'=>'Private',
                    'incident_date'=>'2026-01-01','due_date'=>self::DAY,'status'=>'assembling']);
                $this->row($s,'items',['id'=>'i','item_code'=>'I-1','case_id'=>'q','item_name'=>'Private']);
                $this->row($s,'requests',['id'=>'r','request_code'=>'R-1','case_id'=>'q','item_id'=>'i','title'=>'Private',
                    'prompt_text'=>'Private','due_date'=>self::DAY]);
                return "UPDATE requests SET status='waived' WHERE id='r'";
            case 'C287':
                $this->row($s,'roles',['id'=>'l','role_code'=>'L-1','title'=>'Private']);
                $this->row($s,'starters',['id'=>'a','starter_code'=>'A-1','full_name'=>'Private','role_id'=>'l','location'=>'Private',
                    'hiring_manager'=>'Private','start_date'=>self::DAY,'original_start_date'=>self::DAY]);
                $this->row($s,'tasks',['id'=>'r','task_code'=>'R-1','starter_id'=>'a','department_queue'=>'it_access','category'=>'hardware_equipment',
                    'title'=>'Private','due_date'=>self::DAY,'original_due_date'=>self::DAY]);
                return "UPDATE tasks SET status='blocked' WHERE id='r'";
            case 'C293':
                $this->row($s,'clients',['id'=>'c','client_code'=>'C-1','company_name'=>'Private','workspace_slug'=>'private']);
                $this->row($s,'projects',['id'=>'p','client_id'=>'c','project_code'=>'P-1','title'=>'Private']);
                $this->row($s,'documents',['id'=>'d','client_id'=>'c','project_id'=>'p','document_code'=>'D-1','title'=>'Private',
                    'file_name'=>'Private','visibility'=>'shared','category'=>'deliverable']);
                $this->row($s,'approvals',['id'=>'r','client_id'=>'c','project_id'=>'p','document_id'=>'d','approval_code'=>'R-1',
                    'title'=>'Private','status'=>'approved','decided_at'=>self::STAMP]);
                return "UPDATE documents SET updated_at='2026-01-03T00:00:00Z' WHERE id='d'";
            case 'C448':
                $this->row($s,'accounts',['id'=>'c','account_code'=>'C-1','company_name'=>'Private','contact_name'=>'Private']);
                $this->row($s,'agreements',['id'=>'a','agreement_code'=>'A-1','account_id'=>'c','title'=>'Private',
                    'start_date'=>'2026-01-01','end_date'=>'2090-03-31']);
                $this->row($s,'notices',['id'=>'r','notice_code'=>'R-1','agreement_id'=>'a','scheduled_date'=>self::DAY,
                    'notice_kind'=>'upcoming_expiry']);
                return "UPDATE notices SET status='sent' WHERE id='r'";
            default: self::fail("Unexpected route $id");
        }
    }

    private function destination(string $d,string $id): void
    {
        switch ($id) {
            case 'C090':
            case 'C448':
                // The active team settings identify the local inbox.
                break;
            case 'C287':
                $this->seed($d,'UPDATE settings SET device_types_json=?',[json_encode(['Laptop'])]);
                break;
            case 'C266':
                $this->row($d,'batches',['id'=>'batch','batch_code'=>'B-1','name'=>'Batch','target_date'=>self::DAY,'status'=>'active']);
                $this->row($d,'devices',['id'=>'device','asset_tag'=>'A-1','batch_id'=>'batch','model_name'=>'Private']);
                break;
            case 'C200':
                $this->row($d,'rooms',['id'=>'room','room_code'=>'ROOM-1','name'=>'Private']);
                $this->row($d,'devices',['id'=>'device','device_code'=>'D-1','room_id'=>'room','asset_tag'=>'A-1',
                    'device_name'=>'Private','equipment_model'=>'Display']);
                break;
            case 'C272':
                $this->row($d,'clients',['id'=>'client','client_code'=>'RECEIVER','company_name'=>'Private']);
                break;
            case 'C293':
                $this->row($d,'projects',['id'=>'p','project_code'=>'P-1','title'=>'Private','client_org'=>'Private',
                    'start_date'=>'2026-01-01','baseline_due_date'=>self::DAY,'approved_due_date'=>self::DAY]);
                $this->row($d,'milestones',['id'=>'m','milestone_code'=>'M-1','project_id'=>'p','title'=>'Private',
                    'baseline_due_date'=>self::DAY,'approved_due_date'=>self::DAY,'status'=>'submitted']);
                $this->row($d,'submissions',['id'=>'submission','submission_code'=>'S-1','milestone_id'=>'m','project_id'=>'p',
                    'deliverable_title'=>'Private','submitted_at'=>self::STAMP]);
                break;
            case 'C273':
            case 'C275':
            case 'C277':
                $this->row($d,'clients',['id'=>'c','client_code'=>'C-1','company_name'=>'Private','workspace_slug'=>'private']);
                $this->row($d,'projects',['id'=>'project','client_id'=>'c','project_code'=>'P-1','title'=>'Private']);
                break;
        }
    }

    private static function projection(string $id,array $facts): void
    {
        $fields=match ($id) {
            'C090'=>['callback_ref','listing_ref'],
            'C200'=>['room_ref','start_at','end_at','equipment_ref'],
            'C266'=>['seat_ref','product_ref','status'],
            'C272'=>['thread_ref','priority_code'],
            'C273'=>['client_ref','period_ref','requirement_ref','due_date'],
            'C275'=>['project_token','language_code'],
            'C277'=>['claim_token','request_ref','due_date'],
            'C287'=>['starter_ref','due_date'],
            'C293'=>['project_ref','approval_ref','revision_ref','approved_at'],
            'C448'=>['agreement_ref','due_date'],
        };
        self::assertSame($fields,array_keys($facts));
        self::assertDoesNotMatchRegularExpression('/Private|staff@example|OK-01/i',json_encode($facts));
        foreach ($facts as $key=>$value) {
            if (str_ends_with($key,'_ref') || str_ends_with($key,'_token')) self::assertMatchesRegularExpression('/^[a-f0-9]{40}$/D',$value);
        }
        if (isset($facts['due_date'])) self::assertSame(self::DAY,$facts['due_date']);
        if ($id==='C200') {
            self::assertSame('Australia/Sydney',$facts['start_at']['zone']);
            self::assertSame('2090-01-02T23:00:00.000000Z',$facts['start_at']['utc']);
            self::assertSame('2090-01-03T00:00:00.000000Z',$facts['end_at']['utc']);
        }
        if ($id==='C266') self::assertSame('active',$facts['status']);
        if ($id==='C272') self::assertSame('normal',$facts['priority_code']);
        if ($id==='C275') self::assertSame('fr',$facts['language_code']);
        if ($id==='C293') self::assertSame('2026-01-02T00:00:00.000000Z',$facts['approved_at']['utc']);
    }

    #[DataProvider('cases')]
    public function testReview(string $id,string $op): void
    {
        if (!SuiteConsentFixture::requested()) self::markTestSkipped('Run the isolated suite inbox check.');
        $old=$_ENV;
        try {
            foreach (['SUITES_REVIEW_INBOX','SUITES_DELIVERY','SUITES_EXTRA_LOOKUPS','SUITES_PRIVATE_LOOKUPS','WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS'] as $flag) $_ENV[$flag]='1';
            $_ENV['WORKSPACE_CONNECTION_EPOCH']=bin2hex(random_bytes(20));
            [$a,$b]=$this->pair($id);
            $route=$this->design['connections'][$id];
            foreach ([$a=>$route['source'],$b=>$route['destination']] as $app=>$family) {
                $p=RequestCatalogue::pack($family);
                $this->seed($app,"UPDATE {$p['settings']} SET setup_completed=1,{$p['site']}='Site A'");
            }
            $invalidate=$this->source($a,$id);
            $this->destination($b,$id);
            $before=$this->history($b,$id);
            $host=new WorkspaceService($this->mysql,$this->native,new AppUserService($this->mysql));
            $call=fn($app,$op,$in=[])=>$host->run($app,$this->user,['operation'=>$op]+$in);
            $recipe=$call($a,'overview')['recipes'][$id];
            $base=['recipe'=>$id,'business'=>$call($a,'business',['label'=>'Support tests'])['id'],'destination'=>$b,
                'confirmedSite'=>true,'zone'=>'Australia/Sydney','confirmedPrivate'=>true,'evidenceRef'=>'OK-01',
                'expiresAt'=>time()+300,
                'selection'=>array_intersect_key($recipe,array_flip(['fields','targetFields']))];
            if ($id==='C275') $base['reviewedLanguage']='fr';
            foreach (['reference'=>$a,'target'=>$b] as $key=>$app) {
                $rows=$call($a,'choices',['instance'=>$app]+$base)['rows'];
                self::assertCount(1,$rows,$id.' '.$key);
                self::assertDoesNotMatchRegularExpression('/Private|staff@example/i',json_encode($rows));
                $base[$key]=$rows[0]['id'];
            }
            $this->denied('suite_review_required',fn()=>$call($a,'preview',$base));
            $proof=new SuiteConsentFixture($this->mysql,$this->native,$this->pack,$this->user,$this->tmp,$a,$base);
            $expected=[];
            $link=$proof->activate(static function(array $facts) use ($id,&$expected) {
                self::projection($id,$facts);
                $expected=$facts;
            });
            $q=['link'=>$link['id'],'revision'=>$link['revision']];
            $send=$q+['confirm'=>$link['digest']];
            $call($a,'enable',$send);
            for ($i=0;$i<2;$i++) self::assertSame('review',$call($a,'propose',$send)['status']);
            $review=$call($b,'inspect',$q)['state'];
            self::assertSame([$expected],$review['references']);
            $decision=$q+['confirm'=>$review['decisionToken']];
            $status='reviewed';
            if ($op==='decline') {
                $decision['reason']='declined';
                $status='rejected';
            }
            $this->denied('stale_preview',fn()=>$call($b,$op,['confirm'=>'stale']+$decision));
            $grant=$this->db->prepare("UPDATE workspace_grants SET revision=? WHERE link_id=? AND operation='private'");
            $grant->execute([$q['revision']+1,$q['link']]);
            self::assertSame(1,$grant->rowCount());
            $this->denied('not_permitted',fn()=>$call($b,$op,$decision));
            $grant->execute([$q['revision'],$q['link']]);
            for ($i=0;$i<2;$i++) self::assertSame($status,$call($b,$op,$decision)['status']);
            self::assertSame($status,$call($a,'inspect',$q)['state']['requestStatus']);
            $proof->verify($link,fn()=>$call($a,'inspect',$q));
            $_ENV['SUITES_PRIVATE_LOOKUPS']='0';
            $this->denied('unknown_contract',fn()=>$call($a,'inspect',$q));
            $_ENV['SUITES_PRIVATE_LOOKUPS']='1';
            $this->seed($a,$invalidate);
            try {
                $call($b,'inspect',$q);
                self::fail("Ineligible source for $id remained visible");
            } catch (PolicyFailure $e) {
                self::assertContains($e->getMessage(),['mapping_changed','source_ineligible']);
            }
            self::assertSame($before,$this->history($b,$id));
        } finally { $_ENV=$old; }
    }
}
