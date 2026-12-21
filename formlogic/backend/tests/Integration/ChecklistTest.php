<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\ChecklistReader;
use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';
require_once __DIR__.'/RequestWizardChecks.php';

final class ChecklistTest extends TestCase
{
    use SpecialistFixture, RequestWizardChecks;

    private const DAY='2090-01-03';

    private function context(string $id,string $subject,string $record='r'): array
    {
        [$s,$d,$c]=$this->pair($id);
        $c+=['record'=>$record,'mapped_record'=>$record,'mapped_subject'=>$subject,'version'=>1,'duplicates_checked'=>true];
        $c['local']['checklist_ref']=['authority'=>$d,'value'=>'template','revision'=>1];
        $c['local_revisions']['checklist_ref']=1;
        $c+=['published_version'=>'v1','published_revision'=>1];
        $this->row($d,'branches',['id'=>'branch','branch_code'=>'BR-1','branch_name'=>'Branch']);
        $this->row($d,'templates',['id'=>'template','template_code'=>'T-1','title'=>'Checklist','branch_id'=>'branch',
            'current_version_no'=>1,'active_version_id'=>'v1','status'=>'active']);
        $this->row($d,'versions',['id'=>'v1','version_code'=>'V-1','template_id'=>'template','version_no'=>1,
            'effective_from'=>'2025-01-01','items_json'=>'[{"title":"Inspect"}]','item_count'=>1,'status'=>'published','is_locked'=>1]);
        return [$s,$c];
    }

    private function row(string $app,string $table,array $values): void
    {
        $values+=['created_at'=>'2026-01-01T00:00:00Z'];
        if (!in_array($table,['decisions','exceptions'],true)) $values+=['updated_at'=>'2026-01-01T00:00:00Z'];
        $params=implode(',',array_fill(0,count($values),'?'));
        $this->seed($app,"INSERT INTO $table (".implode(',',array_keys($values)).") VALUES ($params)",array_values($values));
    }

    private function approveSchedule(array $c): array
    {
        $this->denied('schedule_required',fn()=>$this->read($c));
        $c['approved_schedule']=['record'=>$c['record'],'version'=>$c['version'],'source'=>$c['source_install'],
            'day'=>self::DAY,'time'=>'09:00','confirmed'=>true,'zone'=>$c['zone']];
        return $c;
    }

    private function read(array $c): array
    {
        return (new ChecklistReader($this->native))->read($c['route'],'propose',$c,$c['permitted_fields']);
    }

    private function preview(array $c,array $expected): void
    {
        self::assertSame($expected,$this->read($c));
        $this->wizardChecks($c['route'],$c['source_install'],$c['destination_install'],$expected);
        $this->denied('checklist_unavailable',fn()=>$this->read(['published_revision'=>2]+$c));
        $this->denied('stale_mapping',fn()=>$this->read(['mapped_subject'=>'other']+$c));
        $this->denied('not_permitted',fn()=>$this->read(['grants_current'=>false]+$c));
        self::assertSame(0,$this->native->withDatabase($c['destination_install'],static fn(PDO $db)=>
            $db->query("SELECT COUNT(*) FROM runs WHERE template_id='template'")->fetchColumn()));
    }

    public function testC085VacatedUnitRequiresPendingCleaning(): void
    {
        [$s,$c]=$this->context('C085','unit');
        $this->row($s,'units',['id'=>'unit','unit_code'=>'U-1','aisle_code'=>'A','area_m2_x100'=>100,'status'=>'awaiting_cleaning']);
        $this->row($s,'tenants',['id'=>'tenant','tenant_code'=>'T-1','full_name'=>'Private']);
        $this->row($s,'agreements',['id'=>'agreement','agreement_code'=>'A-1','tenant_id'=>'tenant','unit_id'=>'unit',
            'locked_period_rate_cents'=>1000,'move_in_date'=>'2089-01-01','status'=>'vacated','move_out_date'=>'2090-01-02']);
        $this->row($s,'inspections',['id'=>'r','agreement_id'=>'agreement','unit_id'=>'unit','inspection_type'=>'vacate_cleaning']);
        $c=$this->approveSchedule($c);
        $this->preview($c,['unit_ref'=>'unit','inspection_ref'=>'r','due_date'=>self::DAY]);
        $this->seed($s,"UPDATE inspections SET status='passed' WHERE id='r'");
        $this->denied('checklist_not_required',fn()=>$this->read($c));
    }

    public function testC228ClimbingResetDateNeedsApprovedClock(): void
    {
        [$s,$c]=$this->context('C228','section');
        $this->row($s,'walls',['id'=>'wall','wall_code'=>'W-1','name'=>'Wall']);
        $this->row($s,'sections',['id'=>'section','section_code'=>'S-1','wall_id'=>'wall','name'=>'Section']);
        $this->row($s,'resets',['id'=>'r','reset_code'=>'R-1','wall_id'=>'wall','section_id'=>'section',
            'title'=>'Reset','scheduled_date'=>self::DAY]);
        $c=$this->approveSchedule($c);
        $this->preview($c,['section_ref'=>'section','scheduled_at'=>['utc'=>'2090-01-02T22:00:00.000000Z','zone'=>'Australia/Sydney']]);
        $this->seed($s,"UPDATE resets SET status='cancelled' WHERE id='r'");
        $this->denied('checklist_not_required',fn()=>$this->read($c));
    }

    public function testC251MissingPropNeverMarksRoomReady(): void
    {
        [$s,$c]=$this->context('C251','room');
        $this->row($s,'rooms',['id'=>'room','room_code'=>'RM-1','name'=>'Room']);
        $this->row($s,'parties',['id'=>'team','party_code'=>'P-1','team_name'=>'Private','lead_contact_name'=>'Private']);
        $this->row($s,'sessions',['id'=>'session','session_code'=>'S-1','party_id'=>'team','room_id'=>'room',
            'session_date'=>self::DAY,'start_time'=>'10:00','end_time'=>'11:00','start_min'=>600,'end_min'=>660,'status'=>'completed']);
        $this->row($s,'resets',['id'=>'r','reset_code'=>'R-1','room_id'=>'room','session_id'=>'session',
            'started_at'=>'2090-01-02T23:59:00Z','target_minutes'=>15,'missing_props_count'=>1]);
        $this->preview($c,['room_ref'=>'room','session_ref'=>'session',
            'due_at'=>['utc'=>'2090-01-03T00:14:00.000000Z','zone'=>'Australia/Sydney']]);
        self::assertSame('needs_reset',$this->native->withDatabase($s,static fn(PDO $db)=>
            $db->query("SELECT status FROM rooms WHERE id='room'")->fetchColumn()));
    }

    public function testC290OnlyAdoptedTrialWithRollout(): void
    {
        [$s,$c]=$this->context('C290','r');
        $this->bind($c,'trial_ref','r');
        $this->row($s,'suggestions',['id'=>'idea','suggestion_code'=>'S-1','contributor_name'=>'Private','title'=>'Change',
            'problem_statement'=>'Private','proposed_change'=>'Private','status'=>'in_trial']);
        $this->row($s,'trials',['id'=>'r','trial_code'=>'TR-1','suggestion_id'=>'idea','title'=>'Trial',
            'trial_owner_name'=>'Private','start_date'=>'2089-12-01','review_date'=>'2089-12-15','status'=>'in_review']);
        $this->denied('checklist_not_required',fn()=>$this->read($c));
        try {
            $this->seed($s,"UPDATE trials SET status='adopted' WHERE id='r'");
            self::fail('Expected native result gate');
        } catch (\PDOException $e) {
            self::assertStringContainsString('observed_result_required',$e->getMessage());
        }
        $this->row($s,'measures',['id'=>'measure','measure_code'=>'M-1','trial_id'=>'r','metric_name'=>'Private',
            'baseline_value'=>1,'target_value'=>2,'baseline_captured_date'=>'2089-12-01']);
        $this->row($s,'results',['id'=>'result','result_code'=>'R-1','trial_id'=>'r','measure_id'=>'measure',
            'observed_value'=>2,'observed_date'=>'2089-12-12']);
        $this->row($s,'decisions',['id'=>'decision','decision_code'=>'D-1','trial_id'=>'r','suggestion_id'=>'idea','outcome'=>'adopted',
            'decided_by_name'=>'Private','decided_date'=>'2089-12-16','rationale'=>'Private','rollout_date'=>self::DAY]);
        $this->seed($s,"UPDATE trials SET status='adopted',version=2 WHERE id='r'");
        $this->seed($s,"UPDATE suggestions SET status='adopted',version=2 WHERE id='idea'");
        $c['version']=2;
        $this->preview($c,['trial_ref'=>$c['alias_bindings']['trial_ref']['value'],'effective_date'=>self::DAY]);
    }

    public function testC308BlockedVisitRequiresScheduledRevisit(): void
    {
        [$s,$c]=$this->context('C308','901','902');
        $this->row($s,'sites',['id'=>900,'site_code'=>'S-1','site_name'=>'Site','customer_name'=>'Private','address'=>'Private']);
        $this->row($s,'units',['id'=>901,'unit_code'=>'U-1','serial_number'=>'SN-1','label'=>'Unit','status'=>'on_site']);
        $this->row($s,'placements',['id'=>902,'unit_id'=>901,'site_id'=>900,'placement_code'=>'P-1',
            'start_date'=>'2089-01-01','next_service_due'=>self::DAY]);
        $base=['unit_id'=>901,'site_id'=>900,'placement_id'=>902];
        $this->row($s,'visits',['id'=>903,'visit_code'=>'V-1','scheduled_date'=>'2090-01-02','status'=>'blocked']+$base);
        $this->denied('checklist_not_required',fn()=>$this->read($c));
        $this->row($s,'visits',['id'=>904,'visit_code'=>'V-2','scheduled_date'=>self::DAY,'is_revisit'=>1,'parent_visit_id'=>903]+$base);
        $this->row($s,'exceptions',['id'=>905,'exception_code'=>'EX-1','visit_id'=>903,'revisit_visit_id'=>904]+$base);
        $this->preview($c,['site_ref'=>'900','unit_ref'=>'901','due_date'=>self::DAY]);
    }

    public function testC337LongRigRemainsUnassignedToShortSite(): void
    {
        [$s,$c]=$this->context('C337','short');
        $c['local']['priority_code']=['authority'=>$c['destination_install'],'value'=>'high','revision'=>1];
        $c['local_revisions']['priority_code']=1;
        foreach (['long'=>900,'short'=>400] as $id=>$length) {
            $this->row($s,'sites',['id'=>$id,'site_code'=>'S-'.$id,'site_name'=>'Site','max_length_cm'=>$length]);
        }
        $this->row($s,'guests',['id'=>'person','guest_code'=>'G-1','full_name'=>'Private']);
        $this->row($s,'bookings',['id'=>'stay','booking_number'=>'B-1','guest_id'=>'person','site_id'=>'long','rig_length_cm'=>800,
            'check_in_date'=>self::DAY,'check_out_date'=>'2090-01-05']);
        $this->row($s,'requests',['id'=>'r','booking_id'=>'stay','guest_id'=>'person','requested_site_id'=>'short','request_type'=>'specific_site']);
        $this->preview($c,['site_ref'=>'short','request_ref'=>'r']);
        self::assertSame('long',$this->native->withDatabase($s,static fn(PDO $db)=>
            $db->query("SELECT site_id FROM bookings WHERE id='stay'")->fetchColumn()));
    }
}
