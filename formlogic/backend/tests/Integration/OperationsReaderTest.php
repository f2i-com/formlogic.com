<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\OperationsReader;
use FormLogic\Services\Workspace\OperationsReview;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';
require_once __DIR__.'/RequestWizardChecks.php';

/** Synthetic records live only in the private MySQL runner's freshly installed guests. */
final class OperationsReaderTest extends TestCase
{
    use SpecialistFixture, RequestWizardChecks;

    private function fixture(string $id): array
    {
        [$a, $b, $c] = $this->pair($id);
        foreach (['source'=>$a,'destination'=>$b] as $side=>$app) {
            $settings = in_array($c[$side.'_pack'], ['FL-094','FL-179','FL-181'], true) ? 'app_settings' : 'settings';
            $this->seed($app, "UPDATE $settings SET setup_completed=1");
        }
        return [$a, $b, $c + ['record'=>'ref-01', 'mapped_record'=>'ref-01', 'target'=>'dest-01', 'version'=>1,
            'target_version'=>1, 'item_resolved'=>true, 'unit_resolved'=>true,
            'duplicates_checked'=>true, 'period_open'=>true]];
    }

    /** Fixed test SQL. Never called by a production adapter. */
    private function add(string $app, string $table, array $values): void
    {
        $values += ['created_at'=>'2030-01-01T00:00:00Z'];
        if (!in_array($table, ['freezes','returns','renewal_coverages'], true)) {
            $values += ['updated_at'=>'2030-01-01T00:00:00Z'];
        }
        $columns = implode(',', array_keys($values));
        $params = implode(',', array_fill(0, count($values), '?'));
        $this->seed($app, "INSERT INTO $table ($columns) VALUES ($params)", array_values($values));
    }

    private function read(array $ctx, string $operation='propose'): array
    {
        $id = $ctx['route'];
        return (new OperationsReader($this->native))->read($id, $operation, $ctx, OperationsReader::contract($id)['fields']);
    }

    private function choices(string $app,string $id,bool $source=true): array
    {
        return $this->native->withDatabase($app,
            static fn(PDO $db)=>OperationsReview::choices($db,$id,$source,''),true);
    }

    private function release(array $ctx): array
    {
        $this->denied('cross_site', fn () => $this->read(['destination_site'=>'B']+$ctx));
        $this->denied('cross_business', fn () => $this->read(['destination_business'=>'other']+$ctx));
        $this->denied('not_permitted', fn () => $this->read(['grants_current'=>false]+$ctx));
        $this->denied('not_permitted', fn () => $this->read(['active'=>false]+$ctx));
        $this->denied('not_permitted', fn () => $this->read(['read'=>false]+$ctx));
        $this->denied('missing_mapping', fn () => $this->read(['mapped_record'=>'other']+$ctx));
        $this->denied('stale_record', fn () => $this->read(['version'=>2]+$ctx));
        $this->denied('stale_record', fn () => $this->read(['target_version'=>2]+$ctx));
        $this->denied('not_permitted', fn () => $this->read(['permitted_fields'=>[]]+$ctx));
        $this->denied('instance_changed', fn () => $this->read(['destination_project'=>'old']+$ctx));
        $this->denied('operation_not_permitted', fn () => $this->read($ctx, 'apply'));
        $proposal = $this->read($ctx);
        $review = ['actor'=>'receiver', 'grants'=>['review', ...$ctx['grants']]]+$ctx;
        self::assertSame($proposal, $this->read($review, 'review'));
        self::assertTrue($proposal['review_only']);
        self::assertDoesNotMatchRegularExpression('/private|@example|internal_notes|account_no|refund|deposit|surcharge|customer|price|guest|address/i',
            json_encode($proposal, JSON_THROW_ON_ERROR));
        return $proposal;
    }

    public function testBakeryAdjustsOnlyAnExistingMappedOrder(): void
    {
        [$a,$b,$c] = $this->fixture('C117');
        $c += ['course'=>'bread', 'product'=>'rolls', 'service_instant'=>'2030-10-04T18:00:00+10:00',
            'local_revisions'=>['order_ref'=>1,'product_ref'=>1]];
        $this->add($a, 'dining_groups', ['id'=>'group','booking_ref'=>'B','group_name'=>'Private',
            'organiser_name'=>'Private', 'service_date'=>'2030-10-04','choice_deadline_date'=>'2030-10-01',
            'sitting_time'=>'18:00', 'party_size'=>12, 'is_frozen'=>1,'status'=>'frozen','frozen_at'=>'2030-10-01T14:00:00Z']);
        $this->add($a, 'freezes', ['id'=>'ref-01','dining_group_id'=>'group','action_type'=>'frozen',
            'resolved_seats_snapshot'=>12,'total_guests_snapshot'=>12,'created_at'=>'2030-10-01T14:00:00Z',
            'course_totals_json'=>'[{"dishes":[{"course_id":"bread","dish_code":"BREAD","count":12,"dietary_tags_csv":"PRIVATE","surcharge_cents":100}]}]']);
        $this->add($b, 'accounts', ['id'=>'c','account_code'=>'C','business_name'=>'Private']);
        $this->add($b, 'products', ['id'=>'rolls','sku'=>'P','product_name'=>'Bread rolls','unit_label'=>'roll']);
        $this->denied('not_actionable', fn () => $this->read($c));
        $this->add($b, 'standing_orders', ['id'=>'dest-01','account_id'=>'c','product_id'=>'rolls','day_of_week'=>5,'quantity'=>16]);
        $proposal = $this->release($c);
        self::assertSame(12, $proposal['source']['portions_count']);
        $choices=$this->choices($a,'C117');
        self::assertSame(['ref-01:bread'],array_column($choices,'id'));
        self::assertStringNotContainsString('PRIVATE',json_encode($choices,JSON_THROW_ON_ERROR));
        self::assertSame(['id','version','code','label'],array_keys($choices[0]));
        $this->wizardChecks('C117',$a,$b,$proposal['source']);
        self::assertSame([16,0],$this->native->withDatabase($b,static fn(PDO $db)=>
            $db->query('SELECT quantity,(SELECT COUNT(*) FROM exceptions) FROM standing_orders')->fetch(PDO::FETCH_NUM),true));
        $this->seed($a,"UPDATE freezes SET unresolved_seats_snapshot=1");
        self::assertSame([],$this->choices($a,'C117'));
        $this->seed($a,"UPDATE freezes SET unresolved_seats_snapshot=0");
        self::assertSame('dest-01', $proposal['local']['order_ref']['value']);
        $this->seed($b, "UPDATE standing_orders SET status='paused' WHERE id='dest-01'");
        self::assertSame([],$this->choices($b,'C117',false));
        $this->denied('not_actionable', fn () => $this->read($c));
    }

    public function testCupReturnContainsNoRefund(): void
    {
        [$a,$b,$c] = $this->fixture('C120');
        $c += ['cup_type'=>'cup-small','local_revisions'=>['product_ref'=>1]];
        foreach (['issue','return'] as $station) {
            $this->add($a, 'stations', ['id'=>$station,'station_code'=>$station,'name'=>'Private','bank_account_no'=>'Private']);
        }
        $this->add($a, 'cups', ['id'=>'cup','cup_number'=>'0001','current_station_id'=>'return',
            'cup_type_code'=>'cup-small','status'=>'returned_dirty']);
        $shared = ['cup_id'=>'cup','cup_number'=>'0001','issue_station_id'=>'issue','return_station_id'=>'return',
            'returned_at'=>'2020-04-01T04:00:00Z'];
        $this->add($a, 'issues', $shared+['id'=>'original','issue_code'=>'I','issued_at'=>'2020-04-01T03:00:00Z',
            'issued_by'=>'Private','refunded_by'=>'Private','status'=>'returned_refunded']);
        $this->add($a, 'returns', $shared+['id'=>'ref-01','issue_id'=>'original','return_code'=>'R','is_cross_stall'=>1,
            'refund_cents'=>999,'processed_by'=>'Private']);
        $this->add($b, 'products', ['id'=>'dest-01','sku'=>'QA-CUP','name'=>'Reusable','unit'=>'ea','returnable_to_store'=>1]);
        $proposal = $this->release($c);
        self::assertSame('1', $proposal['source']['quantity']);
        self::assertSame('return', $proposal['source']['station_ref']);
        self::assertSame(['R / cup-small'],array_column($this->choices($a,'C120'),'label'));
        $this->wizardChecks('C120',$a,$b,$proposal['source']);
        self::assertSame(0,$this->native->withDatabase($b,static fn(PDO $db)=>
            (int)$db->query('SELECT COUNT(*) FROM returns')->fetchColumn(),true));
        $this->seed($b,'UPDATE products SET returnable_to_store=0');
        self::assertSame([],$this->choices($b,'C120',false));
        $this->seed($b,'UPDATE products SET returnable_to_store=1');
        $this->seed($a, "UPDATE cups SET status='in_wash' WHERE id='cup'");
        self::assertSame([],$this->choices($a,'C120'));
        $this->denied('not_actionable', fn () => $this->read($c));
        $this->seed($a, "UPDATE cups SET status='returned_dirty' WHERE id='cup'");
        $this->add($a, 'issues', ['id'=>'next','issue_code'=>'J','issue_station_id'=>'return','cup_id'=>'cup','cup_number'=>'0001',
            'issued_at'=>'2020-04-02T03:00:00Z','issued_by'=>'Private','status'=>'issued']);
        self::assertSame([],$this->choices($a,'C120'));
        $this->denied('not_actionable', fn () => $this->read($c));
    }

    public function testReplacementRequiresFinalDecision(): void
    {
        [$a,$b,$c] = $this->fixture('C299');
        $c += ['source_item'=>'i','unit'=>'each','local_revisions'=>['product_ref'=>1]];
        $this->add($a, 'orders', ['id'=>'o','order_code'=>'O','customer_name'=>'Private','order_date'=>'2030-02-03']);
        $this->add($a, 'items', ['id'=>'i','line_code'=>'L','order_id'=>'o','sku'=>'P','product_name'=>'Example','unit_label'=>'each']);
        $line = ['order_id'=>'o','item_id'=>'i'];
        $this->add($a, 'requests', $line+['id'=>'request','rma_code'=>'R','issue_description'=>'Private','rma_qty'=>1,
            'status'=>'decided','review_stage'=>'decision_issued']);
        $line += ['request_id'=>'request'];
        $this->add($a, 'inspections', $line+['id'=>'ref-01','inspection_code'=>'I','inspector_name'=>'Private',
            'inspected_date'=>'2030-03-01','findings_summary'=>'Private','serial_verified'=>1,'warranty_valid'=>1,'fault_confirmed'=>1]);
        $this->add($a, 'decisions', $line+['id'=>'issued','decision_code'=>'D','inspection_id'=>'ref-01','remedy_type'=>'replacement',
            'approved_qty'=>1,'decided_by'=>'Private','decided_date'=>'2030-03-02','rationale'=>'Private']);
        $this->add($b, 'items', ['id'=>'dest-01','item_code'=>'ITEM','name'=>'New','base_unit'=>'each']);
        $this->denied('not_actionable', fn () => $this->read($c));
        $this->seed($a, "UPDATE requests SET status='completed',review_stage='completed',completed_at='2030-03-03',completed_by='Private'");
        self::assertSame('1', $this->release($c)['source']['replacement_qty']);
        $this->denied('not_permitted', fn () => $this->read(['duplicates_checked'=>false]+$c));
        $this->seed($a, "UPDATE decisions SET status='superseded'");
        $this->denied('not_actionable', fn () => $this->read($c));
    }

    public function testOnlyExplicitlyClassifiedEquipmentCanReachSupport(): void
    {
        [$a,$b,$c] = $this->fixture('C300');
        $this->add($a, 'branches', ['id'=>'branch','branch_code'=>'QA','branch_name'=>'Private']);
        $this->add($a, 'templates', ['id'=>'template','template_code'=>'T','title'=>'Private','branch_id'=>'branch']);
        $this->add($a, 'versions', ['id'=>'v','version_code'=>'V','template_id'=>'template','version_no'=>1,
            'effective_from'=>'2030-01-01','is_locked'=>1,'status'=>'published','item_count'=>1,
            'items_json'=>'[{"item_key":"printer","title":"Private","category":"equipment"}]']);
        $run = ['branch_id'=>'branch','version_id'=>'v','template_version_no'=>1];
        $this->add($a, 'runs', $run+['id'=>'run','run_code'=>'R','template_id'=>'template','run_date'=>'2030-01-01',
            'template_title_snapshot'=>'Private','started_at'=>'2030-01-01T01:00:00Z','total_items_count'=>1]);
        $this->add($a, 'answers', $run+['id'=>'answer','answer_code'=>'A','run_id'=>'run','item_key'=>'printer',
            'task_title'=>'Private','task_category'=>'equipment','answer_status'=>'failed']);
        $this->add($a, 'exceptions', ['id'=>'ref-01','exception_code'=>'EXP','branch_id'=>'branch','run_id'=>'run',
            'answer_id'=>'answer','category'=>'equipment','title'=>'Private']);
        $this->add($b, 'clients', ['id'=>'dest-01','client_code'=>'CLI','company_name'=>'Private']);
        $this->seed($a, "UPDATE runs SET status='completed',completed_at='2030-01-01T02:00:00Z',completed_by='Private',
            completed_items_count=1,failed_items_count=1,open_exceptions_count=1");
        $this->denied('classification_required', fn () => $this->read($c));
        $c += ['branch'=>'branch','classification'=>['approved'=>true,'code'=>'IT_HARDWARE','branch'=>'branch',
            'version_id'=>'v','item_key'=>'printer','source_install'=>$a]];
        self::assertSame('IT_HARDWARE', $this->release($c)['source']['exception_code']);
        $this->seed($a, "UPDATE exceptions SET category='safety'");
        $this->denied('not_actionable', fn () => $this->read($c));
    }

    public function testTraceableBatchOnly(): void
    {
        [$a,$b,$c] = $this->fixture('C343');
        $c += ['product'=>'rolls', 'unit'=>'packs'];
        $this->add($a, 'products', ['id'=>'rolls','sku'=>'SKU','product_name'=>'Packs','unit_label'=>'pack']);
        $this->add($a, 'batches', ['id'=>'ref-01','batch_ref'=>'0003','product_id'=>'rolls','bake_date'=>'2030-02-03',
            'total_qty'=>12,'standing_qty'=>10,'exception_delta_qty'=>2,'status'=>'baked',
            'locked_at'=>'2030-02-03T08:00:00Z','baked_at'=>'2030-02-03T09:00:00Z']);
        $this->add($b, 'lots', ['id'=>'dest-01','lot_code'=>'L','supplier_lot_ref'=>'0003','material_name'=>'Packs',
            'supplier_name'=>'Private','received_date'=>'2030-02-03','unit'=>'packs','qty_received_mu'=>12000]);
        self::assertSame('0003', $this->release($c)['source']['batch_ref']);
        $this->seed($b, "UPDATE lots SET supplier_lot_ref='3'");
        $this->denied('not_actionable', fn () => $this->read($c));
        $this->seed($b, "UPDATE lots SET supplier_lot_ref='0003',unit='kg'");
        $this->denied('not_actionable', fn () => $this->read($c));
    }

    public static function membershipRoutes(): array
    {
        return [['C232'],['C310'],['C410'],['C411'],['C414']];
    }

    #[DataProvider('membershipRoutes')]
    public function testMembershipIsAnAliasOnly(string $id): void
    {
        [$a,$b,$c] = $this->fixture($id);
        $c += ['season'=>'season'];
        $this->add($a, 'plans', ['id'=>'plan','plan_code'=>'P','name'=>'Private','plan_type'=>'family']);
        $this->add($a, 'households', ['id'=>'family','household_code'=>'H','household_name'=>'Private','plan_id'=>'plan']);
        $this->add($a, 'members', ['id'=>'ref-01','member_code'=>'M','full_name'=>'Private','household_id'=>'family',
            'member_role'=>'dependant','plan_id'=>'plan','email'=>'private@example.test']);
        $this->add($a, 'membership_seasons', ['id'=>'season','season_code'=>'S','name'=>'Private','start_date'=>'2000-01-01',
            'end_date'=>'2100-01-01','renewal_due_date'=>'2000-01-01','grace_end_date'=>'2000-01-05']);
        $this->add($a, 'renewals', ['id'=>'renewal','renewal_code'=>'R','season_id'=>'season','billing_scope'=>'household',
            'household_id'=>'family','plan_id'=>'plan','renewed_date'=>'2000-01-01','status'=>'active']);
        $this->add($a, 'renewal_coverages', ['id'=>'cov','renewal_id'=>'renewal','season_id'=>'season','member_id'=>'ref-01',
            'member_role_snapshot'=>'dependant','household_id'=>'family','coverage_start_date'=>'2000-01-01','coverage_end_date'=>'2100-01-01']);
        switch ($id) {
            case 'C232':
                $this->add($b, 'teams', ['id'=>'team','team_code'=>'T','name'=>'Private']);
                $this->add($b, 'players', ['id'=>'dest-01','player_code'=>'P','team_id'=>'team','display_name'=>'Private']);
                $this->bind($c, 'season_ref', 'season');
                break;
            case 'C310':
                $c['target'] = '1';
                $this->add($b, 'households', ['id'=>1,'member_number'=>'QAH','family_name'=>'Private','primary_contact_name'=>'Private']);
                break;
            case 'C410':
                $this->add($b, 'anglers', ['id'=>'dest-01','angler_code'=>'A','full_name'=>'Private']);
                break;
            case 'C411':
                $this->add($b, 'players', ['id'=>'dest-01','player_code'=>'P','display_name'=>'Private']);
                break;
            case 'C414':
                $this->add($b, 'members', ['id'=>'dest-01','member_code'=>'M','full_name'=>'Private']);
                break;
        }
        $this->bind($c, 'member_ref', 'ref-01');
        $proposal = $this->release($c);
        self::assertTrue($proposal['source']['active_flag']);
        self::assertSame($c['alias_bindings']['member_ref']['value'], $proposal['source']['member_ref']);
        self::assertStringNotContainsString('ref-01', json_encode($proposal, JSON_THROW_ON_ERROR));
        $this->denied('not_permitted', fn () => $this->read(['purpose'=>'unrelated']+$c));
        $this->denied('not_permitted', fn () => $this->read(['actor'=>'other']+$c, 'propose'));
        $revoked = $c;
        $revoked['alias_bindings']['member_ref']['active'] = false;
        $this->denied('not_permitted', fn () => $this->read($revoked));
        $this->seed($a, "UPDATE renewal_coverages SET coverage_end_date='2000-12-31'");
        $this->denied('not_actionable', fn () => $this->read($c));
        $this->seed($a, "UPDATE renewal_coverages SET coverage_end_date='2100-01-01'");
        $this->seed($a, "UPDATE renewal_coverages SET status='cancelled'");
        $this->denied('not_actionable', fn () => $this->read($c));
    }
}
