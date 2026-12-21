<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\{ScheduleReview, ServiceInbox, TransportReview};
use PHPUnit\Framework\TestCase;

final class SuiteServiceReviewTest extends TestCase
{
    use SuiteServiceFixture;

    public static function cases(): iterable
    {
        foreach (array_diff_key(ServiceInbox::PLANS,TransportReview::PLANS,ScheduleReview::PLANS) as $id=>[$source,$dest]) {
            yield $id=>[$id,$source,$dest];
        }
    }

    private function row(string $app,string $table,array $values): void
    {
        if ($table!=='deadlines') $values+=['created_at'=>self::STAMP];
        if ($table!=='decisions') $values+=['updated_at'=>self::STAMP];
        $columns=implode(',',array_keys($values));
        $params=implode(',',array_fill(0,count($values),'?'));
        $this->seed($app,"INSERT INTO $table ($columns) VALUES ($params)",array_values($values));
    }

    protected function records(string $id,string $s,string $d): string
    {
        $cases=iterator_to_array(RequestEvidenceTest::cases())+iterator_to_array(SessionEvidenceTest::cases());
        if (isset($cases[$id])) {
            $rows=$cases[$id][1];
            if ($id==='C082') $rows['rides']['ride_date']='2026-10-01';
            if ($id==='C233') $rows['assignments']['shift_date']=$rows['shifts']['shift_date']='2026-10-01';
            $this->populate($s,$rows);
        }
        if ($id==='C065') {
            $this->seed($s,"INSERT INTO locations(id,bay_code,zone,location_type,max_size_ft,access_grade,status,is_demo,version,created_at,updated_at)
                SELECT '2','bay2',zone,location_type,max_size_ft,access_grade,status,is_demo,version,created_at,updated_at FROM locations");
            $this->seed($s,"UPDATE moves SET to_location_id='2'");
        }
        if ($id==='C131') {
            $this->row($s,'clients',['id'=>'client','client_code'=>'CLIENT-1','bride_name'=>'Private','wedding_date'=>'2090-02-01']);
            $this->row($s,'gowns',['id'=>'gown','style_code'=>'STYLE-1','designer_name'=>'Private','gown_name'=>'Gown']);
            $this->row($s,'orders',['id'=>'order','order_ref'=>'ORDER-1','client_id'=>'client','gown_id'=>'gown','order_date'=>'2089-12-01',
                'wedding_date'=>'2090-02-01','supplier_delivery_date'=>'2090-01-01','status'=>'in_fittings']);
            $this->row($s,'fittings',['id'=>'fit','fitting_code'=>'FIT-1','order_id'=>'order','client_id'=>'client',
                'fitting_date'=>'2090-01-03','fitting_time'=>'10:00','client_notes'=>'Private']);
            $this->row($s,'deadlines',['id'=>'due','order_id'=>'order','client_id'=>'client','milestone_key'=>'first_fitting',
                'milestone_label'=>'First','target_date'=>'2090-01-04','updated_at'=>'2089-12-01']);
            $this->row($d,'customers',['id'=>'client','customer_code'=>'CUST-1','full_name'=>'Private']);
            $this->row($d,'services',['id'=>'service','service_code'=>'ALT-1','service_name'=>'Alteration']);
            $this->row($d,'tickets',['id'=>'ticket','ticket_ref'=>'T-1','customer_id'=>'client','intake_date'=>'2090-01-01','promised_date'=>'2090-01-04']);
            $this->row($d,'garments',['id'=>'garment','garment_code'=>'G-1','ticket_id'=>'ticket','customer_id'=>'client',
                'service_id'=>'service','garment_type'=>'bridal','garment_label'=>'Gown','due_date'=>'2090-01-04','status'=>'awaiting_fitting']);
        }
        if ($id==='C290') {
            $this->row($d,'branches',['id'=>'branch','branch_code'=>'BR-1','branch_name'=>'Branch']);
            $this->row($d,'templates',['id'=>'template','template_code'=>'T-1','title'=>'Checklist','branch_id'=>'branch',
                'current_version_no'=>1,'active_version_id'=>'v1','status'=>'active']);
            $this->row($d,'versions',['id'=>'v1','version_code'=>'V-1','template_id'=>'template','version_no'=>1,
                'effective_from'=>'2025-01-01','items_json'=>'[{"title":"Inspect"}]','item_count'=>1,'status'=>'published','is_locked'=>1]);
            $this->row($s,'suggestions',['id'=>'idea','suggestion_code'=>'S-1','contributor_name'=>'Private','title'=>'Change',
                'problem_statement'=>'Private','proposed_change'=>'Private','status'=>'in_trial']);
            $this->row($s,'trials',['id'=>'r','trial_code'=>'TR-1','suggestion_id'=>'idea','title'=>'Trial',
                'trial_owner_name'=>'Private','start_date'=>'2089-12-01','review_date'=>'2089-12-15','status'=>'in_review']);
            $this->row($s,'measures',['id'=>'measure','measure_code'=>'M-1','trial_id'=>'r','metric_name'=>'Private',
                'baseline_value'=>1,'target_value'=>2,'baseline_captured_date'=>'2089-12-01']);
            $this->row($s,'results',['id'=>'result','result_code'=>'R-1','trial_id'=>'r','measure_id'=>'measure',
                'observed_value'=>2,'observed_date'=>'2089-12-12']);
            $this->row($s,'decisions',['id'=>'decision','decision_code'=>'D-1','trial_id'=>'r','suggestion_id'=>'idea','outcome'=>'adopted',
                'decided_by_name'=>'Private','decided_date'=>'2089-12-16','rationale'=>'Private','rollout_date'=>self::DAY]);
            $this->seed($s,"UPDATE trials SET status='adopted',version=2 WHERE id='r'");
            $this->seed($s,"UPDATE suggestions SET status='adopted',version=2 WHERE id='idea'");
        }
        if ($id==='C360') {
            $this->row($s,'skus',['id'=>'item','sku_code'=>'B','name'=>'Box']);
            $this->row($s,'bins',['id'=>'b','bin_code'=>'B','aisle'=>'Rear']);
            $this->row($s,'waves',['id'=>'w','wave_number'=>'W','title'=>'Morning','wave_date'=>'2026-08-01',
                'released_at'=>'2026-08-01T02:00:00Z','status'=>'completed']);
            $this->row($s,'orders',['id'=>'o','order_number'=>'O','customer_name'=>'confidential',
                'order_date'=>'2026-07-30','due_date'=>'2026-08-01','status'=>'picked']);
            $this->row($s,'lines',['id'=>'line','order_id'=>'o','line_no'=>1,'sku_id'=>'item','ordered_qty'=>4,
                'outstanding_qty'=>0,'picked_qty'=>4,'status'=>'picked']);
            $this->row($s,'picks',['id'=>'src','pick_number'=>'P','wave_id'=>'w','order_id'=>'o','line_id'=>'line','sku_id'=>'item',
                'bin_id'=>'b','requested_qty'=>4,'qty_taken'=>4,'short_qty'=>0,'stock_before_qty'=>5,'stock_after_qty'=>1,
                'picked_date'=>'2026-08-01','picked_by'=>'confidential']);
            $this->row($d,'consignments',['id'=>'9','consignment_code'=>'C','sender_name'=>'confidential',
                'recipient_name'=>'confidential','pickup_address'=>'confidential','delivery_address'=>'confidential','booked_on'=>'2026-08-01']);
        }
        if ($id==='C066') {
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
        }
        if ($id==='C172') {
            $this->row($s,'customers',['id'=>'c','customer_code'=>'C-1','account_name'=>'Private']);
            $this->row($s,'containers',['id'=>'b','container_code'=>'B-1','container_name'=>'Bin']);
            $this->row($s,'schedules',['id'=>'q','schedule_code'=>'Q-1','customer_id'=>'c','container_id'=>'b',
                'route_name'=>'Private','effective_from'=>'2026-01-01']);
            $this->row($s,'stops',['id'=>'a','stop_code'=>'A-1','schedule_id'=>'q','customer_id'=>'c','container_id'=>'b',
                'service_date'=>'2026-01-02','route_name'=>'Private','status'=>'missed']);
            $this->row($s,'exceptions',['id'=>'r','exception_code'=>'EX-1','stop_id'=>'a','customer_id'=>'c','exception_reason'=>'absent_bin',
                'recorded_timestamp'=>self::STAMP]);
        }
        if ($id==='C201') {
            $this->seed($s,"INSERT INTO parties(id,party_code,display_name,created_at,updated_at)
                VALUES('party','P01','Private identity','2026-09-01','2026-09-01')");
            $this->seed($s,"INSERT INTO requests(id,request_code,party_id,subject_ref,requested_scope,received_date,due_date,created_at,updated_at)
                VALUES('rq','R01','party','local-only','Private scope','2026-10-01','2026-10-10','2026-10-01','2026-10-01')");
        }
        if ($id==='C242') {
            $this->seed($s,"INSERT INTO households(id,household_code,household_name,invited_count,created_at,updated_at)
                VALUES('home','H01','Do not send',10,'2026-08-11','2026-08-11')");
            foreach (['MAIN'=>'main','PRIVATE'=>'special_diet'] as $key=>$type) {
                $this->seed($s,"INSERT INTO meals(id,meal_code,name,course_type,created_at,updated_at)
                    VALUES(?,?,'Sensitive name',?,'2026-08-11','2026-08-11')",[$key,$key,$type]);
            }
            for ($i=0;$i<8;$i++) {
                $this->seed($s,"INSERT INTO guests(id,guest_code,household_id,full_name,rsvp_status,meal_id,dietary_requirements,created_at,updated_at)
                    VALUES(?,?,'home','Private guest',?,?,'Private diet','2026-08-11','2026-08-11')",
                    ["G$i","G$i",$i===7?'declined':'confirmed',$i===7?null:($i===6?'PRIVATE':'MAIN')]);
            }
            $this->api($s,'/api/venue-snapshots',['label'=>'Final totals']);
        }
        if ($id==='C274') {
            $this->seed($s,"INSERT INTO enquiries(id,enquiry_code,title,client_name,status,screened_at,cleared_at)
                VALUES('e','E01','Private title','Private name','matter_opened','2026-10-01','2026-10-02')");
            $this->seed($s,"INSERT INTO matters(id,matter_code,enquiry_id,title,client_name,responsible_partner,opened_date,conflict_clearance_ref)
                VALUES('mt','M01','e','Private title','Private name','Partner','2026-10-03','CLR-E01')");
        }
        if ($id==='C279') {
            $this->seed($s,"INSERT INTO buyers(id,buyer_code,full_name,created_at,updated_at)
                VALUES('b','B01','Private identity','2026-10-01','2026-10-01')");
            $this->seed($s,"INSERT INTO listings(id,listing_code,teaser_headline,status,created_at,updated_at)
                VALUES('l','L01','Private business','active','2026-10-01','2026-10-01')");
            $this->seed($s,"INSERT INTO interests(id,interest_code,buyer_id,listing_id,status,nda_status,pack_access_status,created_at,updated_at)
                VALUES('i','I01','b','l','open','verified','none','2026-10-01','2026-10-01')");
            $allow=fn()=>$this->seed($s,"UPDATE interests SET status='pack_released',pack_access_status='approved' WHERE id='i'");
            $this->seed($s,"INSERT INTO approvals(id,approval_code,interest_id,buyer_id,listing_id,decision,approved_by,nda_verified_snapshot,created_at,updated_at)
                VALUES('a','A01','i','b','l','approved','Private reviewer',1,'2026-10-01T10:00:00Z','2026-10-01T10:00:00Z')");
            $allow();
            $this->seed($s,"INSERT INTO releases(id,release_code,interest_id,approval_id,buyer_id,listing_id,pack_version,document_title,
                document_url,released_by,released_at,created_at,updated_at) VALUES('r','R01','i','a','b','l','v1','Private document',
                'https://example.invalid/private','Private actor','2026-10-01T10:15:00Z','2026-10-01T10:15:00Z','2026-10-01T10:15:00Z')");
        }

        $target=match ($id) {
            'C065'=>['vehicles'=>['status'=>'active']],
            'C082'=>['events'=>['status'=>'open','event_date'=>'2026-10-01']],
            'C169'=>['rooms'=>['status'=>'available','clean_status'=>'clean']],
            'C188'=>['enclosures'=>['status'=>'active','species'=>'dog','turnover_status'=>'clean_available']],
            'C197','C278'=>['rooms'=>['status'=>'available']],
            'C233'=>['presenters'=>[],'studios'=>[],'shows'=>['start_time'=>'09:00','end_time'=>'10:00','duration_mins'=>60,'broadcast_day'=>'Thursday'],
                'slots'=>['status'=>'scheduled','broadcast_date'=>'2026-10-01','start_time'=>'09:00','end_time'=>'10:00','duration_mins'=>60]],
            'C289'=>['bays'=>['bay_type'=>'visitor','status'=>'active']],
            'C297'=>['stations'=>['status'=>'active']],
            'C445'=>['meetings'=>['status'=>'draft']],
            'C212'=>['spaces'=>['status'=>'active']],
            'C216'=>['vehicles'=>['status'=>'active','physical_status'=>'available','is_internal'=>0,'seat_capacity'=>32]],
            'C066','C172'=>['threads'=>['status'=>'unassigned']],
            'C201','C279'=>['projects'=>['status'=>'active','is_internal'=>0]],
            'C242'=>['dining_groups'=>['status'=>'open']],
            'C274'=>['clients'=>['status'=>'active','is_internal'=>0]],
            default=>[],
        };
        if ($target) $this->populate($d,$target);
        if ($id==='C233') return 'slots';
        return array_key_first($target)??match($id) {'C131'=>'garments','C290'=>'templates','C360'=>'consignments'};
    }

}
