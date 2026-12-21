<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use PHPUnit\Framework\TestCase;

/** Approved owner decisions are bound to the guest records and to the exact preview. */
final class SuiteDecisionLookupTest extends TestCase
{
    use SuiteLookupFixture;

    private static function day(int $offset=0): string
    {
        return gmdate('Y-m-d',time()+$offset*86400);
    }

    public function testC413GrantClosingTime(): void
    {
        ['FL-184'=>$a,'FL-185'=>$b]=$this->start(['S19-M02'],['FL-184','FL-185']);
        $this->api($a,'/api/setup',['organisation_name'=>self::SITE,'coordinator_name'=>'Manager',
            'currency'=>'AUD','date_format'=>'DD/MM/YYYY','area_unit'=>'km','default_budget_cents'=>1000000,'version'=>1]);
        $day=self::day(14);
        $this->api($a,'/api/rounds',['round_code'=>'RND-01','title'=>'Community projects','fiscal_year'=>'2026-27',
            'open_date'=>self::day(-7),'close_date'=>$day,'decision_date'=>self::day(21),'budget_cents'=>1000000,
            'max_grant_cents'=>50000,'eligibility_questions'=>['Is this a community project?'],'internal_notes'=>'Confidential']);
        $this->api($b,'/api/setup',['org_name'=>self::SITE,'default_location'=>'Hall','default_committee_name'=>'Grants',
            'default_quorum'=>3,'default_meeting_duration_min'=>90,'agenda_sections_csv'=>'Welcome,General Business',
            'duration_unit'=>'minutes','currency'=>'AUD','date_format'=>'DD/MM/YYYY','version'=>1]);
        $committee=$this->api($b,'/api/committees',['committee_code'=>'COM-01','name'=>'Grants',
            'chair_name'=>'Chair','secretary_name'=>'Secretary','quorum_count'=>3,'meeting_cadence'=>'monthly'])['committee']['id'];
        $meeting=$this->api($b,'/api/meetings',['meeting_code'=>'MTG-01','committee_id'=>$committee,
            'title'=>'Weekly meeting','meeting_date'=>self::day(7),'start_time'=>'18:30','duration_min'=>90,
            'quorum_required'=>3,'attendees_present_count'=>5])['meeting']['id'];
        $this->api($b,'/api/agenda-items',['meeting_id'=>$meeting,'section_name'=>'General Business',
            'title'=>'Grant round','presenter_name'=>'Confidential','allocated_min'=>20]);
        [$facts,$read]=$this->verify('C413',['round_ref','closing_at'],['evidenceRef'=>'CLOSE-01','approveCalendar'=>true,
            'calendarDate'=>$day,'calendarStart'=>'16:45'],[
                [['evidenceRef'=>''],'evidence_reference_required'],
                [['approveCalendar'=>false],'calendar_required'],
                [['calendarDate'=>self::day(13)],'calendar_required'],
                [['calendarStart'=>'25:00'],'invalid_calendar'],
            ]);
        self::assertSame($day.'T16:45:00.000000Z',$facts['closing_at']['utc']);
        $this->seed($a,"UPDATE rounds SET close_date=? WHERE is_demo=0",[self::day(15)]);
        $this->denied('mapping_changed',$read);
    }

    public function testC305HallDelivery(): void
    {
        ['FL-002'=>$a,'FL-188'=>$b]=$this->start(['S01-M01'],['FL-002','FL-188']);
        $day=self::day(3);
        $this->api($a,'/api/setup',['business_name'=>self::SITE,'currency'=>'AUD','date_format'=>'DD/MM/YYYY',
            'turnaround_days'=>1,'delivery_lead_days'=>0,'gst_percent'=>10,'version'=>1]);
        $item=$this->api($a,'/api/components',['sku'=>'TENT-01','name'=>'Marquee','category'=>'Marquees',
            'total_qty'=>1,'quantity_unit'=>'marquees','daily_rate_cents'=>30000,'replacement_cost_cents'=>500000])['component']['id'];
        $kit=$this->api($a,'/api/kits',['code'=>'PKG-01','name'=>'Event kit','guest_capacity'=>60,'package_price_cents'=>35000,
            'items'=>[['component_id'=>$item,'qty_required'=>1]]])['kit']['id'];
        $reservation=$this->api($a,'/api/reservations',['event_name'=>'Gathering','customer_name'=>'Confidential',
            'customer_contact'=>'0411 222 333','venue_address'=>'Confidential','delivery_date'=>$day,'event_date'=>$day,
            'collection_date'=>self::day(4),'kits'=>[['kit_id'=>$kit,'qty'=>1]]])['reservation']['id'];
        $this->api($a,"/api/reservations/$reservation/confirm",[]);
        $this->api($b,'/api/setup',['hall_name'=>self::SITE,'hall_address'=>'Confidential','term_label'=>'Current',
            'default_term_weeks'=>10,'duration_unit'=>'hr_min','currency'=>'AUD','date_format'=>'DD/MM/YYYY','version'=>1]);
        $space=$this->api($b,'/api/spaces',['space_code'=>'MAIN','name'=>'Hall','capacity_people'=>140,
            'access_instructions'=>'Confidential','hourly_rate_cents'=>5000,'bond_cents'=>20000])['space']['id'];
        $group=$this->api($b,'/api/groups',['group_code'=>'GRP-01','name'=>'Club','category'=>'fitness',
            'contact_name'=>'Confidential','contact_email'=>'tester@example.org'])['group']['id'];
        $this->api($b,'/api/sessions',['group_id'=>$group,'space_id'=>$space,'title'=>'Meeting','session_date'=>$day,
            'start_time'=>'18:00','end_time'=>'20:00']);
        [$facts,$read]=$this->verify('C305',['booking_ref','start_at','end_at'],
            ['evidenceRef'=>'SCHEDULE-03','approveCalendar'=>true,'calendarDate'=>$day,'calendarEndDate'=>$day,
                'calendarStart'=>'18:15','calendarEnd'=>'18:45'],[
                    [['approveCalendar'=>false],'calendar_required'],
                    [['calendarStart'=>'17:00'],'outside_session'],
                    [['calendarEnd'=>'18:15'],'invalid_window'],
                    [['calendarEndDate'=>self::day(5)],'invalid_window'],
            ]);
        self::assertSame($day.'T18:15:00.000000Z',$facts['start_at']['utc']);
        self::assertSame($day.'T18:45:00.000000Z',$facts['end_at']['utc']);
        $this->seed($b,"UPDATE sessions SET status='cancelled' WHERE is_demo=0");
        $this->denied('stale_record',$read);
    }

    public function testC134ReleaseRule(): void
    {
        ['FL-092'=>$a,'FL-091'=>$b]=$this->start(['S10'],['FL-092','FL-091']);
        $this->api($a,'/api/setup',['business_name'=>self::SITE,'currency'=>'AUD','date_format'=>'DD/MM/YYYY',
            'unit_system'=>'metric','default_component_unit'=>'ea','default_overhead_pct'=>0,'version'=>1]);
        $revision=$this->api($a,'/api/products',['product_code'=>'ASM-A','name'=>'Assembly','product_type'=>'finished',
            'output_unit'=>'kg','target_sell_price_cents'=>50000,'internal_costing_notes'=>'Confidential'])['revision']['id'];
        $component=$this->api($a,'/api/components',['component_code'=>'CMP-BOX','name'=>'Carton',
            'component_type'=>'packaging','unit'=>'ea','unit_cost_cents'=>500])['component']['id'];
        $this->api($a,"/api/revisions/$revision/lines",['line_type'=>'component','component_id'=>$component,'qty'=>'1']);
        $release=$this->api($a,"/api/revisions/$revision/release",[]);
        $centre=$this->api($b,'/api/setup',['factory_name'=>'Test works','site_name'=>self::SITE,'currency'=>'AUD',
            'initial_work_centre'=>['centre_code'=>'WC-1','name'=>'Cutting','daily_capacity_mins'=>480,
                'hourly_labour_cost_cents'=>5000]])['work_centres'][0];
        $product=$this->api($b,'/api/products',['sku'=>'ASM-A','name'=>'Assembly','unit_label'=>'kg','sale_price_cents'=>2500,
            'unit_material_cost_cents'=>680])['product'];
        $this->api($b,'/api/operations',['product_id'=>$product['id'],'work_centre_id'=>$centre['id'],'seq_no'=>10,
            'operation_name'=>'Packing','setup_mins'=>10,'run_mins_per_unit'=>3]);
        $customer=$this->api($b,'/api/customers',['company_name'=>'Confidential','contact_name'=>'Confidential'])['customer']['id'];
        $this->api($b,'/api/orders',['customer_id'=>$customer,'product_id'=>$product['id'],'planned_qty'=>100,
            'order_date'=>self::day(),'due_date'=>self::day(7),'priority'=>'rush']);
        [$facts,$read]=$this->verify('C134',['product_ref','revision_ref','effective_date'],
            ['effectiveOnRelease'=>true,'evidenceRef'=>'POL-001'],[
                [['effectiveOnRelease'=>false],'effective_date_unresolved'],
                [['evidenceRef'=>'unstructured private text'],'evidence_reference_required'],
                [['zone'=>'invalid'],'invalid_zone'],
            ]);
        self::assertSame(substr($release['revision']['released_at'],0,10),$facts['effective_date']);
        $this->seed($a,"UPDATE revisions SET status='draft' WHERE is_demo=0");
        $this->denied('stale_record',$read);
    }

    public function testC167RoadworkOverlap(): void
    {
        ['FL-116'=>$a,'FL-117'=>$b]=$this->start(['S12-M06'],['FL-116','FL-117']);
        $day=self::day();
        $this->api($a,'/api/setup',['site_name'=>self::SITE,'mine_lease_id'=>'ML-01','currency'=>'AUD',
            'date_format'=>'DD/MM/YYYY','distance_unit'=>'km','version'=>1]);
        $road=$this->api($a,'/api/roads',['road_code'=>'HR-01','road_name'=>'Main road','haul_class'=>'primary_haul',
            'length_metres'=>3000,'speed_limit_kph'=>60,'surface_type'=>'gravel'])['road']['id'];
        $section=$this->api($a,'/api/sections',['road_id'=>$road,'section_code'=>'SEC-1','section_name'=>'West ramp',
            'chainage_start_m'=>0,'chainage_end_m'=>1500,'review_category'=>'corrugations'])['section']['id'];
        $wo=$this->api($a,'/api/work-orders',['primary_section_id'=>$section,'planned_date'=>$day,'grader_unit'=>'GR-01','status'=>'scheduled',
            'task_summary'=>'Grade ramp','crew_name'=>'Confidential'])['work_order']['wo_code'];
        $this->api($b,'/api/setup',['site_name'=>self::SITE,'site_code'=>'MINE','region_name'=>'Test',
            'day_shift_start'=>'06:00','day_shift_hours'=>12,'night_shift_start'=>'18:00','shift_pattern'=>'2x12h',
            'currency'=>'AUD','date_format'=>'DD/MM/YYYY','duration_unit'=>'min','version'=>1]);
        $asset=$this->api($b,'/api/assets',['asset_code'=>'EXC-001','name'=>'Excavator','fleet_class'=>'excavator',
            'circuit_area'=>'West','owner_contractor'=>'Confidential'])['asset']['id'];
        $reason=$this->api($b,'/api/reasons',['reason_code'=>'OPS-WAIT','name'=>'Confidential','category'=>'standby',
            'is_billable_standby'=>true,'severity'=>'medium'])['reason']['id'];
        $this->api($b,'/api/events',['asset_id'=>$asset,'primary_reason_id'=>$reason,'work_order_ref'=>$wo,
            'start_at'=>$day.'T08:00Z','end_at'=>$day.'T08:30Z','event_type'=>'unplanned_delay']);
        [$facts,$read]=$this->verify('C167',['section_ref','work_order_ref','start_at','end_at'],
            ['evidenceRef'=>'ROAD-09','approveCalendar'=>true,'calendarDate'=>$day,'calendarStart'=>'08:15',
                'calendarEndDate'=>$day,'calendarEnd'=>'09:00'],[
                    [['approveCalendar'=>false],'calendar_required'],
                    [['calendarStart'=>'08:30'],'no_overlap'],
                    [['calendarDate'=>self::day(1)],'calendar_required'],
                    [['calendarEnd'=>null],'calendar_required'],
            ]);
        self::assertSame($day.'T08:15:00.000000Z',$facts['start_at']['utc']);
        self::assertSame($day.'T08:30:00.000000Z',$facts['end_at']['utc']);
        $this->seed($b,"UPDATE events SET work_order_ref='' WHERE is_demo=0");
        $this->denied('stale_record',$read);
    }

    public function testC435ValidationColumnApproval(): void
    {
        ['FL-216'=>$a,'FL-217'=>$b]=$this->start(['S22-M02'],['FL-216','FL-217']);
        $this->api($a,'/api/setup',['workspace_name'=>self::SITE,'release_coordinator_name'=>'Test',
            'product_name'=>'Example','default_reviewer_roles'=>['business_tester','qa_lead','product_owner','release_coordinator'],
            'default_environment'=>'uat','currency'=>'AUD','date_format'=>'DD/MM/YYYY','effort_unit'=>'mins',
            'load_demo'=>false,'version'=>1]);
        $scenario=$this->api($a,'/api/scenarios',['scenario_code'=>'SCN-EMAIL','title'=>'Check email format',
            'module_area'=>'Imports','priority'=>'high','reviewer_role'=>'business_tester','is_mandatory'=>true,
            'expected_result'=>'Reject malformed email addresses'])['id'];
        $build=$this->api($a,'/api/builds',['build_code'=>'RC-01','build_seq'=>1,'release_name'=>'Candidate',
            'environment'=>'uat','uat_start_date'=>self::day(),'target_release_date'=>self::day(7),
            'scenario_ids'=>[$scenario],'internal_notes'=>'Confidential'])['id'];
        $runs=$this->api($a,'/api/runs')['items'];
        $run=array_column($runs,null,'scenario_id')[$scenario]['id'];
        $this->api($a,"/api/runs/$run/outcomes",['executed_build_id'=>$build,'result'=>'passed',
            'actual_outcome'=>'Confidential','duration_mins'=>20]);
        $this->api($a,'/api/decisions',['build_id'=>$build,'decision'=>'approved','summary_notes'=>'Result accepted']);
        $this->api($b,'/api/setup',['practice_name'=>self::SITE,'default_target_profile'=>'Contacts',
            'default_matching_key'=>'email','default_duplicate_policy'=>'flag_for_review','max_preview_rows'=>500,
            'row_unit_label'=>'rows','currency'=>'AUD','date_format'=>'DD/MM/YYYY','seed_starter_columns'=>false,'version'=>1]);
        $this->api($b,'/api/columns',['column_code'=>'COL-EMAIL','column_key'=>'email','label'=>'Email',
            'data_type'=>'email','is_required'=>true,'is_matching_key'=>true,'default_transform'=>'lowercase',
            'validation_rule'=>'Valid email required','internal_notes'=>'Confidential']);
        $import=$this->api($b,'/api/imports',['import_code'=>'IMP-01','title'=>'Contacts','client_name'=>'Confidential',
            'source_file_name'=>'contacts.csv','matching_key'=>'email','duplicate_policy'=>'flag_for_review',
            'csv_text'=>"email\nConfidential@example.org"])['import']['id'];
        $this->api($b,"/api/imports/$import/submit-review",[]);
        $this->api($b,"/api/imports/$import/approve",['signoff_ref'=>'IMPORT-01']);
        [$facts,$read]=$this->verify('C435',['scenario_ref','schema_ref','revision_ref'],
            ['approveSchema'=>true,'schemaRevision'=>1,'evidenceRef'=>'VALIDATE-01'],[
                [['approveSchema'=>false],'schema_approval_required'],
                [['schemaRevision'=>0],'schema_revision_required'],
                [['schemaRevision'=>2],'schema_revision_mismatch'],
                [['evidenceRef'=>''],'evidence_reference_required'],
            ]);
        foreach ($facts as $token) self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D',$token);
        $this->seed($b,"UPDATE columns SET validation_rule='Changed' WHERE is_demo=0");
        $this->denied('stale_preview',$read);
        $this->seed($a,"UPDATE decisions SET status='superseded' WHERE is_demo=0");
        $this->denied('stale_record',$read);
    }
}
