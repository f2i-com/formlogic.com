<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\SupportReader;
use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';
require_once __DIR__.'/RequestWizardChecks.php';

final class SupportTest extends TestCase
{
    use SpecialistFixture, RequestWizardChecks;

    private const DAY='2090-01-03';
    private const STAMP='2026-01-02T00:00:00Z';

    private function context(string $id,array $refs,array $excluded=[]): array
    {
        [$s,$d,$c]=$this->pair($id);
        $c['actor']=$c['release_actor']=$c['reviewer']=$this->user;
        $c+=['record'=>'r','mapped_record'=>'r','version'=>1,'mapped_version'=>1,'local_review_only'=>true,
            'local_contact_resolved'=>true,'duplicates_checked'=>true,'destination_zone'=>$c['zone'],'reviewed_language'=>'fr'];
        $c['permitted_fields']=array_values(array_diff($c['permitted_fields'],$excluded));
        foreach ($refs as $name=>$value) $this->bind($c,$name,$value);
        if (!$refs) return [$s,$c];
        $tokens=array_map(static fn($b)=>$b['value'],$c['alias_bindings']);
        foreach (['code'=>'NEW-1','category_code'=>'helpdesk','client'=>'client','project'=>'project','room'=>'room',
                  'device_ref'=>'device','device_type'=>'Laptop','equipment'=>'device','release'=>'release','submission'=>'submission'] as $key=>$value) {
            $subject=match ($key) {
                'room'=>$tokens['room_ref']??$tokens['screen_ref']??'local',
                'client'=>$tokens['site_ref']??$tokens['room_ref']??$tokens['thread_ref']??'local',
                'equipment'=>$tokens['equipment_ref']??'local',
                'submission'=>$tokens['revision_ref']??'local',
                default=>reset($tokens),
            };
            $c['local'][$key]=['value'=>$value,'subject'=>$subject,'authority'=>$d,'revision'=>1];
            $c['local_revisions'][$key]=1;
        }
        switch ($c['destination_pack']) {
            case 'FL-211':
                $this->row($d,'clients',['id'=>'client','client_code'=>'RECEIVER','company_name'=>'Private']);
                break;
            case 'FL-215':
                if ($id==='C266') {
                    $this->row($d,'batches',['id'=>'batch','batch_code'=>'B-1','name'=>'Batch','target_date'=>self::DAY,'status'=>'active']);
                    $this->row($d,'devices',['id'=>'device','asset_tag'=>'A-1','batch_id'=>'batch','model_name'=>'Private']);
                }
                break;
            case 'FL-218':
                $this->row($d,'sites',['id'=>'site','site_code'=>'S-1','site_name'=>'Site','client_name'=>'Private','site_url'=>'https://example.test/']);
                $this->row($d,'releases',['id'=>'release','release_code'=>'R-1','site_id'=>'site','release_version'=>'v1','title'=>'Draft']);
                break;
            case 'FL-219':
                $this->row($d,'rooms',['id'=>'room','room_code'=>'ROOM-1','name'=>'Private']);
                if ($id==='C200') $this->row($d,'devices',['id'=>'device','device_code'=>'D-1','room_id'=>'room','asset_tag'=>'A-1',
                    'device_name'=>'Private','equipment_model'=>'Display']);
                break;
            case 'FL-224':
                $this->row($d,'projects',['id'=>'p','project_code'=>'P-1','title'=>'Private','client_org'=>'Private',
                    'start_date'=>'2026-01-01','baseline_due_date'=>self::DAY,'approved_due_date'=>self::DAY]);
                $this->row($d,'milestones',['id'=>'m','milestone_code'=>'M-1','project_id'=>'p','title'=>'Private',
                    'baseline_due_date'=>self::DAY,'approved_due_date'=>self::DAY,'status'=>'submitted']);
                $this->row($d,'submissions',['id'=>'submission','submission_code'=>'S-1','milestone_id'=>'m','project_id'=>'p',
                    'deliverable_title'=>'Private','submitted_at'=>self::STAMP]);
                break;
            case 'FL-241':
                $this->row($d,'clients',['id'=>'c','client_code'=>'C-1','company_name'=>'Private','workspace_slug'=>'private']);
                $this->row($d,'projects',['id'=>'project','client_id'=>'c','project_code'=>'P-1','title'=>'Private']);
        }
        return [$s,$c];
    }

    private function row(string $app,string $table,array $values): void
    {
        $values+=['created_at'=>self::STAMP];
        if (!in_array($table,['booking_resources','reviews','messages'],true)) $values+=['updated_at'=>self::STAMP];
        $columns=implode(',',array_keys($values));
        $params=implode(',',array_fill(0,count($values),'?'));
        $this->seed($app,"INSERT INTO $table ($columns) VALUES ($params)",array_values($values));
    }

    private function read(array $c,string $op='propose'): array
    {
        return (new SupportReader($this->native,$this->apps))->read($c['route'],$op,$c,$c['permitted_fields']);
    }

    private function history(array $c): string
    {
        $table=$this->design['connections'][$c['route']]['destination_hint'];
        return $this->native->withDatabase($c['destination_install'],static function(PDO $db) use ($table) {
            $rows=$db->query("SELECT * FROM $table ORDER BY rowid")->fetchAll(PDO::FETCH_ASSOC);
            return hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));
        },true);
    }

    private function preview(array $c,string $invalidate,array $expected=[]): void
    {
        $id=$c['route'];
        $d=$c['destination_install'];
        $before=$this->history($c);
        $p=$this->read($c);
        $this->wizardChecks($c['route'],$c['source_install'],$c['destination_install'],$p);
        $local=match ($id) {
            'C266'=>['device_ref'],'C272'=>['category_code'],'C287'=>['device_type'],default=>[],
        };
        self::assertSame(array_values(array_diff($c['permitted_fields'],$local)),array_keys($p));
        foreach ($c['alias_bindings'] as $field=>$binding) self::assertSame($binding['value'],$p[$field]);
        foreach ($expected as $key=>$value) self::assertSame($value,$p[$key]);
        foreach (['decided_at','reviewed_at','approved_at'] as $field) {
            if (isset($p[$field])) self::assertSame('2026-01-02T00:00:00.000000Z',$p[$field]['utc']);
        }
        if (isset($p['start_at'])) {
            self::assertSame('Australia/Sydney',$p['start_at']['zone']);
            self::assertSame('2090-01-02T23:00:00.000000Z',$p['start_at']['utc']);
            self::assertSame('2090-01-03T00:00:00.000000Z',$p['end_at']['utc']);
        }
        $review=$c;
        $review['grants'][]='review';
        self::assertSame($p,$this->read($review,'review'));
        $this->denied('guest_owner_required',fn()=>$this->read(['reviewer'=>'other']+$c));
        $this->denied('guest_owner_required',fn()=>$this->read(['actor'=>'other','release_actor'=>'other']+$c));
        $this->denied('operation_not_permitted',fn()=>$this->read($c,'apply'));
        $this->denied('missing_mapping',fn()=>$this->read(['duplicates_checked'=>false]+$c));
        $old=$c;
        $old['alias_bindings'][array_key_first($old['alias_bindings'])]['expires_at']=time()-1;
        $this->denied('alias_required',fn()=>$this->read($old));
        $all=$this->design['connections'][$id]['fields'];
        if ($all!==$c['permitted_fields']) $this->denied('fields_required',fn()=>$this->read(['permitted_fields'=>$all]+$c));
        self::assertSame($before,$this->history($c));
        switch ($c['destination_pack']) {
            case 'FL-220':
                $this->row($d,'threads',['id'=>'existing','thread_code'=>'new-1','subject'=>'Private','customer_name'=>'Private',
                    'received_date'=>self::DAY,'due_date'=>self::DAY,'status'=>'closed']);
                $failure='already_staged';
                break;
            case 'FL-219':
                $this->row($d,'events',['id'=>'existing','event_code'=>'EV-1','room_id'=>'room','title'=>'Private','organiser_name'=>'Private',
                    'event_date'=>self::DAY,'start_time'=>$id==='C200'?'09:00':'11:00','end_time'=>$id==='C200'?'09:55':'11:30',
                    'prep_check_time'=>$id==='C200'?'08:30':'10:45']);
                $failure='room_conflict';
                break;
            case 'FL-211':
                $this->seed($d,"UPDATE clients SET status='on_hold' WHERE id='client'");
                $failure='client_unavailable';
                break;
            case 'FL-215':
                if ($id==='C266') {
                    $this->row($d,'checks',['id'=>'k','check_code'=>'K-1','device_id'=>'device','batch_id'=>'batch',
                        'item_label'=>'Private','category'=>'software']);
                    $failure='device_unavailable';
                } else {
                    $this->row($d,'batches',['id'=>'b','batch_code'=>'NEW-1','name'=>'Batch','target_date'=>self::DAY]);
                    $failure='already_staged';
                }
                break;
            case 'FL-218':
                $this->seed($d,"UPDATE releases SET status='cancelled' WHERE id='release'");
                $failure='release_unavailable';
                break;
            case 'FL-224':
                $this->seed($d,"UPDATE submissions SET status='superseded' WHERE id='submission'");
                $failure='submission_unavailable';
                break;
            case 'FL-241':
                $this->seed($d,"UPDATE clients SET status='on_hold' WHERE id='c'");
                $failure='project_unavailable';
                break;
            default: self::fail('Missing target denial fixture');
        }
        $history=$this->history($c);
        $this->denied($failure,fn()=>$this->read($c));
        self::assertSame($history,$this->history($c));
        $this->seed($c['source_install'],$invalidate);
        $this->denied('source_ineligible',fn()=>$this->read($c));
    }

    public function testC066UnresolvedDeliveryMiss(): void
    {
        [$s,$c]=$this->context('C066',['route_ref'=>'a','miss_ref'=>'r']);
        $this->row($s,'rounds',['id'=>'a','round_code'=>'A-1','round_name'=>'Private']);
        $this->row($s,'titles',['id'=>'t','title_code'=>'T-1','name'=>'Title']);
        $this->row($s,'households',['id'=>'h','round_id'=>'a','account_code'=>'H-1','subscriber_name'=>'Private','street_address'=>'Private']);
        $this->row($s,'subscriptions',['id'=>'q','household_id'=>'h','title_id'=>'t','days_mask'=>127,'start_date'=>'2026-01-01']);
        $this->row($s,'runs',['id'=>'b','run_code'=>'B-1','run_date'=>'2026-01-02','day_of_week'=>5,'round_id'=>'a','status'=>'dispatched']);
        $this->row($s,'run_drops',['id'=>'d','run_id'=>'b','household_id'=>'h','subscription_id'=>'q','title_id'=>'t',
            'walk_sequence'=>1,'title_code'=>'T-1','title_name'=>'Private','subscriber_name'=>'Private','street_address'=>'Private',
            'drop_location'=>'letterbox','quantity'=>1,'unit_price_cents'=>100,'line_charge_cents'=>100,'drop_status'=>'missed']);
        $this->row($s,'misses',['id'=>'r','run_id'=>'b','run_drop_id'=>'d','household_id'=>'h','subscription_id'=>'q','title_id'=>'t',
            'miss_date'=>'2026-01-02','reason'=>'short_bundle','reported_by'=>'Private']);
        $this->preview($c,"UPDATE misses SET resolution='redelivered' WHERE id='r'",['delivery_date'=>'2026-01-02']);
    }

    public function testC090CallbackRevocation(): void
    {
        [$s,$c]=$this->context('C090',['callback_ref'=>'r','listing_ref'=>'l'],['due_at']);
        $this->row($s,'listings',['id'=>'l','listing_code'=>'L-1','property_address'=>'Private','suburb'=>'Private',
            'vendor_name'=>'Private','checkin_code'=>'Private']);
        $this->row($s,'inspections',['id'=>'i','inspection_code'=>'I-1','listing_id'=>'l','inspection_date'=>'2026-01-02',
            'start_time'=>'10:00','end_time'=>'11:00','status'=>'closed']);
        $this->row($s,'visitors',['id'=>'v','visitor_code'=>'V-1','full_name'=>'Private']);
        $this->row($s,'attendances',['id'=>'a','listing_id'=>'l','inspection_id'=>'i','visitor_id'=>'v','checked_in_at'=>self::STAMP,
            'contact_opt_in'=>1,'contact_preference'=>'phone_call']);
        $this->row($s,'callbacks',['id'=>'r','callback_code'=>'R-1','attendance_id'=>'a','inspection_id'=>'i','listing_id'=>'l',
            'visitor_id'=>'v','due_at'=>self::DAY]);
        $this->preview($c,"UPDATE visitors SET global_do_not_contact=1 WHERE id='v'");
    }

    public function testC172OpenMissedStop(): void
    {
        [$s,$c]=$this->context('C172',['stop_ref'=>'a'],['due_at']);
        $this->row($s,'customers',['id'=>'c','customer_code'=>'C-1','account_name'=>'Private']);
        $this->row($s,'containers',['id'=>'b','container_code'=>'B-1','container_name'=>'Bin']);
        $this->row($s,'schedules',['id'=>'q','schedule_code'=>'Q-1','customer_id'=>'c','container_id'=>'b',
            'route_name'=>'Private','effective_from'=>'2026-01-01']);
        $this->row($s,'stops',['id'=>'a','stop_code'=>'A-1','schedule_id'=>'q','customer_id'=>'c','container_id'=>'b',
            'service_date'=>'2026-01-02','route_name'=>'Private','status'=>'missed']);
        $this->row($s,'exceptions',['id'=>'r','exception_code'=>'EX-1','stop_id'=>'a','customer_id'=>'c','exception_reason'=>'absent_bin',
            'recorded_timestamp'=>self::STAMP]);
        $this->preview($c,"UPDATE exceptions SET resolution_status='resolved' WHERE id='r'",['exception_code'=>'absent_bin']);
    }

    public function testC200ConfirmedRoomAndOneResource(): void
    {
        [$s,$c]=$this->context('C200',['room_ref'=>'a','equipment_ref'=>'e']);
        $this->row($s,'rooms',['id'=>'a','room_code'=>'A-1','name'=>'Private']);
        $this->row($s,'practitioners',['id'=>'p','practitioner_code'=>'P-1','full_name'=>'Private','specialty'=>'Private']);
        $this->row($s,'resources',['id'=>'e','resource_code'=>'E-1','name'=>'Equipment']);
        $this->row($s,'bookings',['id'=>'r','booking_code'=>'R-1','practitioner_id'=>'p','room_id'=>'a','booking_date'=>self::DAY,
            'start_min'=>600,'end_min'=>660,'session_title'=>'Private']);
        $this->row($s,'booking_resources',['id'=>'x','booking_id'=>'r','resource_id'=>'e']);
        $this->preview($c,"UPDATE resources SET status='maintenance' WHERE id='e'");
    }

    public function testC239AVHallExcludesClosures(): void
    {
        [$s,$c]=$this->context('C239',['session_ref'=>'r','room_ref'=>'a']);
        $this->row($s,'spaces',['id'=>'a','space_code'=>'A-1','name'=>'Private','has_av'=>1]);
        $this->row($s,'groups',['id'=>'g','group_code'=>'G-1','name'=>'Private']);
        $this->row($s,'sessions',['id'=>'r','session_code'=>'R-1','group_id'=>'g','space_id'=>'a','title'=>'Private',
            'session_date'=>self::DAY,'day_of_week'=>2,'start_time'=>'10:00','end_time'=>'11:00','start_min'=>600,'end_min'=>660]);
        $this->preview($c,"UPDATE spaces SET has_av=0 WHERE id='a'");
    }

    public function testC250ProjectionExcludesCleaning(): void
    {
        [$s,$c]=$this->context('C250',['screen_ref'=>'a','screening_ref'=>'r']);
        $this->row($s,'films',['id'=>'f','film_code'=>'F-1','title'=>'Private','runtime_min'=>60]);
        $this->row($s,'screens',['id'=>'a','screen_code'=>'A-1','name'=>'Screen']);
        $this->row($s,'screenings',['id'=>'r','screening_code'=>'R-1','film_id'=>'f','screen_id'=>'a','screening_date'=>self::DAY,
            'start_time'=>'10:00','start_minute'=>600,'runtime_min'=>60,'end_minute'=>660,'buffer_end_minute'=>685]);
        $this->preview($c,"UPDATE screenings SET status='cancelled' WHERE id='r'");
    }

    public function testC265AcceptedContentRevisionOnly(): void
    {
        [$s,$c]=$this->context('C265',['site_ref'=>'s','revision_ref'=>'a','decision_ref'=>'r']);
        $this->row($s,'sites',['id'=>'s','site_code'=>'S-1','client_name'=>'Private','project_title'=>'Private',
            'content_due_date'=>'2026-01-02','launch_date'=>self::DAY,'status'=>'ready_to_export']);
        $this->row($s,'pages',['id'=>'p','page_code'=>'P-1','site_id'=>'s','title'=>'Page','slug'=>'page','status'=>'complete']);
        $this->row($s,'sections',['id'=>'t','section_code'=>'T-1','site_id'=>'s','page_id'=>'p','title'=>'Section','status'=>'complete']);
        $this->row($s,'requests',['id'=>'q','request_code'=>'Q-1','site_id'=>'s','page_id'=>'p','section_id'=>'t','title'=>'Request',
            'content_type'=>'copy','status'=>'accepted','accepted_asset_id'=>'a']);
        $this->row($s,'assets',['id'=>'a','asset_code'=>'A-1','site_id'=>'s','page_id'=>'p','section_id'=>'t','request_id'=>'q',
            'copy_content'=>'Private','status'=>'accepted']);
        $this->row($s,'reviews',['id'=>'r','review_code'=>'R-1','site_id'=>'s','page_id'=>'p','section_id'=>'t','request_id'=>'q',
            'asset_id'=>'a','reviewer_name'=>'Private','reviewer_role'=>'owner','decision'=>'accepted']);
        $this->preview($c,"UPDATE sites SET status='cancelled' WHERE id='s'");
    }

    public function testC266DeviceSeatNoAssignee(): void
    {
        [$s,$c]=$this->context('C266',['seat_ref'=>'r','product_ref'=>'p']);
        $this->row($s,'publishers',['id'=>'u','publisher_code'=>'U-1','name'=>'Private']);
        $this->row($s,'products',['id'=>'p','product_code'=>'P-1','publisher_id'=>'u','name'=>'Product','licence_type'=>'device']);
        $this->row($s,'contracts',['id'=>'t','contract_code'=>'T-1','publisher_id'=>'u','title'=>'Contract','start_date'=>'2026-01-01',
            'renewal_date'=>self::DAY]);
        $this->row($s,'pools',['id'=>'l','pool_code'=>'L-1','contract_id'=>'t','product_id'=>'p','publisher_id'=>'u','pool_name'=>'Pool',
            'licence_type'=>'device','total_seats'=>1]);
        $this->row($s,'assignments',['id'=>'r','assignment_code'=>'R-1','pool_id'=>'l','product_id'=>'p','contract_id'=>'t',
            'assignee_name'=>'Private','assignee_email'=>'staff@example.test','assigned_date'=>'2026-01-02']);
        $this->preview($c,"UPDATE assignments SET status='reclaimed' WHERE id='r'",['status'=>'active']);
    }

    public function testC268OnlyVerifiedDecisionManifest(): void
    {
        [$s,$c]=$this->context('C268',['build_ref'=>'b','decision_ref'=>'r']);
        $this->row($s,'builds',['id'=>'b','build_code'=>'B-1','build_seq'=>905,'release_name'=>'Private']);
        $this->row($s,'scenarios',['id'=>'q','scenario_code'=>'Q-1','title'=>'Scenario']);
        $this->row($s,'runs',['id'=>'u','run_code'=>'U-1','build_id'=>'b','scenario_id'=>'q','build_seq_snapshot'=>905,'status'=>'passed',
            'latest_outcome_id'=>'o','latest_outcome_build_id'=>'b','passed_on_build_id'=>'b']);
        $this->row($s,'outcomes',['id'=>'o','outcome_code'=>'O-1','build_id'=>'b','executed_build_id'=>'b','run_id'=>'u',
            'scenario_id'=>'q','result'=>'passed','actual_outcome'=>'Private','executed_at'=>self::STAMP]);
        $this->seed($s,"UPDATE builds SET status='approved' WHERE id='b'");
        $manifest='{"build_id":"b","build_code":"B-1","decision":"approved","passed":1,"failed":0,"pending_retests":0,"waived":0,"exceptions":[]}';
        $this->row($s,'decisions',['id'=>'r','decision_code'=>'D-1','build_id'=>'b','decision'=>'approved','decided_at'=>self::STAMP,
            'passed_runs_count'=>1,'decision_manifest_sha256'=>hash('sha256',$manifest)]);
        $this->preview($c,"UPDATE builds SET status='superseded' WHERE id='b'",['decision_code'=>'approved']);
    }

    public function testC270NewMaintenanceRequest(): void
    {
        [$s,$c]=$this->context('C270',['request_ref'=>'r','site_ref'=>'a']);
        $this->row($s,'sites',['id'=>'a','site_code'=>'S-1','site_name'=>'Site','client_name'=>'Private','site_url'=>'https://example.test/']);
        $this->row($s,'requests',['id'=>'r','request_code'=>'R-1','site_id'=>'a','title'=>'Private',
            'target_page_url'=>'https://example.test/','change_summary'=>'Private','priority'=>'high']);
        $this->preview($c,"UPDATE sites SET status='paused' WHERE id='a'",['priority_code'=>'high']);
    }

    public function testC271AVFaultSerialExcluded(): void
    {
        [$s,$c]=$this->context('C271',['device_ref'=>'d','room_ref'=>'a'],['fault_code']);
        $this->row($s,'rooms',['id'=>'a','room_code'=>'A-1','name'=>'Room']);
        $this->row($s,'devices',['id'=>'d','device_code'=>'D-1','asset_tag'=>'A-1','device_name'=>'Projector','room_id'=>'a',
            'equipment_model'=>'Private','status'=>'faulty']);
        $this->row($s,'faults',['id'=>'r','fault_code'=>'F-1','room_id'=>'a','device_id'=>'d','symptom_summary'=>'Private']);
        $this->preview($c,"UPDATE faults SET status='resolved' WHERE id='r'");
    }

    public function testC272ThreadBodyNeverTransmitted(): void
    {
        [$s,$c]=$this->context('C272',['thread_ref'=>'r']);
        $this->row($s,'threads',['id'=>'r','thread_code'=>'R-1','subject'=>'Private','customer_name'=>'Private',
            'received_date'=>'2026-01-02','due_date'=>self::DAY]);
        $this->row($s,'messages',['id'=>'m','message_code'=>'M-1','thread_id'=>'r','sender_name'=>'Private',
            'message_date'=>'2026-01-02','body_text'=>'Private','direction'=>'inbound']);
        $this->preview($c,"UPDATE threads SET status='closed' WHERE id='r'",['priority_code'=>'normal']);
    }

    public function testC273MissingPeriodRequirementOnly(): void
    {
        [$s,$c]=$this->context('C273',['client_ref'=>'c','period_ref'=>'p','requirement_ref'=>'q']);
        $this->row($s,'clients',['id'=>'c','client_code'=>'C-1','business_name'=>'Private']);
        $this->row($s,'periods',['id'=>'p','period_code'=>'P-1','client_id'=>'c','period_key'=>'2026-01','period_label'=>'January',
            'period_start_date'=>'2026-01-01','period_end_date'=>'2026-01-31','due_date'=>self::DAY]);
        $this->row($s,'requirements',['id'=>'q','requirement_code'=>'Q-1','client_id'=>'c','title'=>'Private']);
        $this->row($s,'requests',['id'=>'r','request_code'=>'R-1','period_id'=>'p','client_id'=>'c','period_key'=>'2026-01',
            'requirement_id'=>'q','title'=>'Private','due_date'=>self::DAY]);
        $this->preview($c,"UPDATE clients SET status='inactive' WHERE id='c'",['due_date'=>self::DAY]);
    }

    public function testC275CurrentSourceTranslation(): void
    {
        [$s,$c]=$this->context('C275',['project_token'=>'p'],['due_at']);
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
        $this->preview($c,"UPDATE languages SET status='inactive' WHERE id='l'",['language_code'=>'fr']);
    }

    public function testC277ActiveItemEvidenceOnly(): void
    {
        [$s,$c]=$this->context('C277',['claim_token'=>'q','request_ref'=>'r']);
        $this->row($s,'cases',['id'=>'q','case_code'=>'Q-1','claim_title'=>'Private','policyholder_name'=>'Private','insurer_name'=>'Private',
            'incident_date'=>'2026-01-01','due_date'=>self::DAY,'status'=>'assembling']);
        $this->row($s,'items',['id'=>'i','item_code'=>'I-1','case_id'=>'q','item_name'=>'Private']);
        $this->row($s,'requests',['id'=>'r','request_code'=>'R-1','case_id'=>'q','item_id'=>'i','title'=>'Private',
            'prompt_text'=>'Private','due_date'=>self::DAY]);
        $this->preview($c,"UPDATE requests SET status='waived' WHERE id='r'",['due_date'=>self::DAY]);
    }

    public function testC281SubmissionDoesNotEstablishAward(): void
    {
        [$s,$c]=$this->context('C281',[]);
        $this->row($s,'tenders',['id'=>'t','tender_code'=>'T-1','title'=>'Private','issuing_authority'=>'Private','open_date'=>'2026-01-01',
            'internal_review_date'=>'2026-01-02','submission_due_date'=>'2026-01-03']);
        $this->row($s,'requirements',['id'=>'r','requirement_code'=>'R-1','tender_id'=>'t','clause_number'=>'1','section_name'=>'Private',
            'title'=>'Private','internal_due_date'=>'2026-01-02','status'=>'approved','requires_attachment'=>0]);
        $this->row($s,'submission_packs',['id'=>'p','pack_code'=>'P-1','tender_id'=>'t','manifest_json'=>'[]',
            'issued_by'=>'Private','issued_at'=>self::STAMP]);
        $this->seed($s,"UPDATE tenders SET status='submitted' WHERE id='t'");
        $before=$this->history($c);
        $this->denied('award_required',fn()=>$this->read($c));
        self::assertSame($before,$this->history($c));
    }

    public function testC282MentoringOutsideScheduleScope(): void
    {
        [,$c]=$this->context('C282',[]);
        $before=$this->history($c);
        $this->denied('workforce_scope_required',fn()=>$this->read($c));
        self::assertSame($before,$this->history($c));
    }

    public function testC287StarterHardwareNoPersonnelData(): void
    {
        [$s,$c]=$this->context('C287',['starter_ref'=>'a']);
        $this->row($s,'roles',['id'=>'l','role_code'=>'L-1','title'=>'Private']);
        $this->row($s,'starters',['id'=>'a','starter_code'=>'A-1','full_name'=>'Private','role_id'=>'l','location'=>'Private',
            'hiring_manager'=>'Private','start_date'=>self::DAY,'original_start_date'=>self::DAY]);
        $this->row($s,'tasks',['id'=>'r','task_code'=>'R-1','starter_id'=>'a','department_queue'=>'it_access','category'=>'hardware_equipment',
            'title'=>'Private','due_date'=>self::DAY,'original_due_date'=>self::DAY]);
        $this->preview($c,"UPDATE tasks SET status='blocked' WHERE id='r'",['due_date'=>self::DAY]);
    }

    public function testC293OnlyUnchangedSharedRevision(): void
    {
        [$s,$c]=$this->context('C293',['project_ref'=>'p','approval_ref'=>'r','revision_ref'=>'d:1']);
        $this->row($s,'clients',['id'=>'c','client_code'=>'C-1','company_name'=>'Private','workspace_slug'=>'private']);
        $this->row($s,'projects',['id'=>'p','client_id'=>'c','project_code'=>'P-1','title'=>'Private']);
        $this->row($s,'documents',['id'=>'d','client_id'=>'c','project_id'=>'p','document_code'=>'D-1','title'=>'Private',
            'file_name'=>'Private','visibility'=>'shared','category'=>'deliverable']);
        $this->row($s,'approvals',['id'=>'r','client_id'=>'c','project_id'=>'p','document_id'=>'d','approval_code'=>'R-1',
            'title'=>'Private','status'=>'approved','decided_at'=>self::STAMP]);
        $this->preview($c,"UPDATE documents SET updated_at='2026-01-03T00:00:00Z' WHERE id='d'");
    }

    public function testC448NoSentRenewalReminder(): void
    {
        [$s,$c]=$this->context('C448',['agreement_ref'=>'a']);
        $this->row($s,'accounts',['id'=>'c','account_code'=>'C-1','company_name'=>'Private','contact_name'=>'Private']);
        $this->row($s,'agreements',['id'=>'a','agreement_code'=>'A-1','account_id'=>'c','title'=>'Private',
            'start_date'=>'2026-01-01','end_date'=>'2090-03-31']);
        $this->row($s,'notices',['id'=>'r','notice_code'=>'R-1','agreement_id'=>'a','scheduled_date'=>self::DAY,
            'notice_kind'=>'upcoming_expiry']);
        $this->preview($c,"UPDATE notices SET status='sent' WHERE id='r'",['due_date'=>self::DAY]);
    }
}
