<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\AppUserService;
use FormLogic\Services\Suites\{SuiteFlags, SuiteRoutes};
use FormLogic\Services\Workspace\{MatchedInbox, MiningContract, RouteCatalogue, RoutePolicy, WorkspaceService};
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Negative installed-pair evidence. A failing absence check calls for a new review, never automatic release. */
final class SuiteUnavailableTest extends TestCase
{
    use SpecialistFixture;

    /**
     * Each route specifies the required permission, an actual design field and columns in the two
     * installed databases. A leading ! denotes a missing authoritative column, checked after migrations.
     */
    public static function cases(): iterable
    {
        $cases=[
            'C026'=>['workforce','duration_min',['visits'=>'visit_date board_id snapshot_locked_at !job_id !duration_minutes'],
                ['entries'=>'work_date job_id']],
            'C036'=>['finance','duration_min',['visits'=>'access_delay_minutes completed_date !work_minutes !approved_minutes'],
                ['time_entries'=>'job_id work_date hours_worked']],
            'C075'=>['ledger','route_ref',['van_loads'=>'job_id part_id van_id qty_reserved !route_id !route_ref',
                'jobs'=>'service_zone !route_id','vans'=>'rack_capacity_panes !route_id'],
                ['orders'=>'current_wave_id !route_id !route_ref','waves'=>'aisle_scope !route_id','skus'=>'sku_code uom']],
            'C088'=>['workforce','returned_at',['returns'=>'loan_id key_id returned_at !shift_id !eligibility_id'],
                ['receipts'=>'departure_id item_id worker_id']],
            'C127'=>['finance','option_ref',['options'=>'build_id version component_sku_snapshot !approved_version',
                'approvals'=>'build_id quoted_total_cents !option_id !option_version'],['options'=>'quote_id version_id']],
            'C145'=>['private','animal_ref',['movements'=>'herd_id head_delta head_count_after movement_date !horse_id !animal_id',
                'herds'=>'species current_head_count !microchip_no'],['moves'=>'horse_id from_stall_id to_stall_id','horses'=>'microchip_no']],
            'C165'=>['private','sealed_at',['dispatches'=>'dispatch_date lab_reference !sealed_at !container_id',
                'samples'=>'dispatch_id sample_code !sealed_at !container_id'],['transfers'=>'transfer_time seal_intact','containers'=>'seal_code sample_id']],
            'C168'=>['finance','approved_at',['reviews'=>'shift_id reviewed_date elapsed_downtime_minutes_snapshot !event_id !approved_at !contract_id',
                'standby_claims'=>'shift_id contractor_ref billable_standby_minutes !event_id'],['dockets'=>'contract_id rate_item_id work_date']],
            'C176'=>['private','received_at',['receipts'=>'site_id received_date received_codes_json !received_at !plot_id',
                'containers'=>'received_receipt_id sample_id !plot_id'],['observations'=>'plot_id visit_id !receipt_id']],
            'C218'=>['workforce','verified_at',['decisions'=>'entry_id apprentice_id decided_at signed_category_id !eligibility_id'],
                ['evidence'=>'staff_id skill_id']],
            'C220'=>['workforce','issued_at',['certificates'=>'participant_id issued_date issuance_basis !issued_at !eligibility_id'],
                ['evidence'=>'staff_id skill_id']],
            'C253'=>['private','print_size',['selections'=>'gallery_id preview_id approval_status !release_ref !print_size !print_quantity'],
                ['jobs'=>'job_code job_type']],
            'C260'=>['private','edition_ref',['deliveries'=>'book_id chapter_id file_sha256 !edition_id !approved_print_qty'],
                ['jobs'=>'job_code job_type']],
            'C281'=>['standard','due_date',['requirements'=>'tender_id approved_at !contract_due_date',
                'tenders'=>'submitted_at submission_receipt_ref !awarded_at !contract_id'],['milestones'=>'project_id approved_due_date']],
            'C282'=>['workforce','action_ref',['actions'=>'match_id assignee_party due_date !starter_id !shift_id'],
                ['tasks'=>'starter_id template_id']],
            'C285'=>['workforce','quantity',['issues'=>'worker_id variant_id qty returned_qty !shift_id'],
                ['items'=>'departure_id worker_id category']],
            'C356'=>['workforce','duration_min',['work_logs'=>'order_id work_centre_id minutes_spent log_date !job_id'],
                ['entries'=>'work_date job_id']],
            'C388'=>['workforce','duration_min',['time_entries'=>'visit_id worker_id clock_in_at clock_out_at minutes !job_id'],
                ['entries'=>'work_date job_id']],
            'C389'=>['workforce','duration_min',['times'=>'booking_id work_date actual_minutes billable_minutes approval_status !job_id'],
                ['entries'=>'work_date job_id']],
            'C402'=>['workforce','duration_min',['entries'=>'apprentice_id revision_number work_date duration_minutes !job_id'],
                ['entries'=>'work_date job_id']],
            'C434'=>['workforce','quantity',['accessories'=>'handover_id worker_id quantity returned_quantity !shift_id'],
                ['items'=>'departure_id worker_id category']],
            'C440'=>['finance','amount_minor',['receipts'=>'order_id supplier_id received_qty docket_ref !invoice_line_id !amount_cents',
                'client_invoices'=>'room_id subtotal_cents !supplier_id'],['cost_lines'=>'job_id supplier_name incurred_date']],
            'C442'=>['workforce','skill_ref',['requests'=>'role_title site_id !skill_id !role_id'],['requirements'=>'role_id skill_id']],
            'C444'=>['workforce','confirmed_at',['confirmations'=>'starter_id desk_or_asset_ref confirmed_at !asset_id !version'],
                ['items'=>'departure_id worker_id category']],
            'C447'=>['workforce','shortage_count',['minimums'=>'team_id start_date end_date min_staff_required !site_id !role_id !shortage_count'],
                ['requests'=>'site_id shift_date open_vacancies']],
        ];
        foreach ($cases as $id=>$spec) yield $id=>[$id,...$spec];
    }

    private static function enableGates(): void
    {
        $_ENV['WORKSPACE_CONNECTION_EPOCH']=bin2hex(random_bytes(20));
        foreach (['WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS','SUITES_DISCOVERY','SUITES_INSTALL','SUITES_DELIVERY',
            'SUITES_REVIEW_INBOX','SUITES_EXTRA_LOOKUPS','SUITES_PRIVATE_LOOKUPS','SUITES_FINANCE_REVIEW','SUITES_ASSET_REVIEW',
            'SUITES_ROSTER_REVIEW','SUITES_SERVICE_REVIEW','SUITES_MEDIA_REVIEW','SUITES_SOURCING_REVIEW',
            'SUITES_SUPPLEMENTAL_REVIEW','SUITES_RELEASE_REVIEW'] as $flag) $_ENV[$flag]='1';
        foreach (['discover','install','delivery','reviewInbox','extraLookups','privateLookups','financeReview','assetReview',
            'rosterReview','serviceReview','mediaReview','sourcingReview','supplementalReview','releaseReview'] as $gate) {
            self::assertTrue(SuiteFlags::$gate(),$gate);
        }
        self::assertSame(['read'=>true,'write'=>true,'events'=>true],MiningContract::flags());
    }

    private function guest(string $app,array $required=[]): string
    {
        return $this->native->withDatabase($app,static function(PDO $db) use ($required) {
            $tables=$db->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")
                ->fetchAll(PDO::FETCH_COLUMN);
            foreach ($required as $table=>$spec) {
                self::assertContains($table,$tables);
                $columns=$db->query("PRAGMA table_info(\"$table\")")->fetchAll(PDO::FETCH_COLUMN,1);
                foreach (explode(' ',$spec) as $name) {
                    if (str_starts_with($name,'!')) self::assertNotContains(substr($name,1),$columns,"Review newly available $table.$name");
                    else self::assertContains($name,$columns,"Missing $table.$name");
                }
            }
            $rows=[];
            foreach ($tables as $table) {
                $name=str_replace('"','""',$table);
                $rows[$table]=$db->query("SELECT * FROM \"$name\"")->fetchAll(PDO::FETCH_ASSOC);
            }
            return hash('sha256',serialize($rows));
        },true);
    }

    private function hostState(): array
    {
        $state=[];
        foreach (['workspace_businesses','workspace_instances','workspace_links','workspace_mappings','workspace_grants',
            'workspace_events','workspace_audit'] as $table) {
            $state[$table]=hash('sha256',serialize($this->db->query("SELECT * FROM $table")->fetchAll(PDO::FETCH_ASSOC)));
        }
        return $state;
    }

    #[DataProvider('cases')]
    public function testUnsupportedRoute(string $id,string $policy,string $field,array $source,array $destination): void
    {
        $before=$_ENV;
        try {
            self::enableGates();
            $design=$this->design['connections'][$id];
            $route=RouteCatalogue::entry($id);
            self::assertSame($design['fields'],$route['fields']);
            self::assertSame($design['policies'],$route['policies']);
            self::assertContains($policy,$route['policies']);
            self::assertContains($field,$route['fields']);
            self::assertArrayHasKey($design['source_hint'],$source);
            self::assertArrayHasKey($design['destination_hint'],$destination);
            [$a,$b,$context]=$this->pair($id);
            self::assertNotSame($a,$b);
            $state=[$this->guest($a,$source),$this->guest($b,$destination),$this->hostState()];
            $cap=SuiteRoutes::capability($id,$this->native->installedManifest($a)['version'],$this->native->installedManifest($b)['version']);
            self::assertSame(['blocked','adapter_unavailable',false,false,null,[]],
                [$cap['state'],$cap['reason'],$cap['ready'],$cap['enabled'],$cap['recipe'],$cap['supportedFields']]);
            self::assertFalse(MatchedInbox::supports($id));
            self::assertArrayNotHasKey($id,MiningContract::recipes());
            $this->denied('unknown_contract',fn()=>MiningContract::recipe($id));
            if ($policy==='workforce') {
                // These designs cannot be reinterpreted as a published availability or eligibility release.
                $op=$design['mode']==='Lookup'?'lookup':'propose';
                $this->denied('not_permitted',fn()=>RoutePolicy::authorizeRead($route,$op,['published'=>false]+$context,$route['fields']));
                if (in_array($id,['C356','C388','C389','C402'],true)) {
                    self::assertSame([],array_intersect(['start_at','end_at','work_date'],$route['fields']));
                }
            }
            $workspace=new WorkspaceService($this->mysql,$this->native,new AppUserService($this->mysql));
            foreach (['preview','activate'] as $op) {
                $this->denied('unknown_contract',fn()=>$workspace->run($a,$this->user,
                    ['operation'=>$op,'recipe'=>$id,'business'=>'unsupported','destination'=>$b,'enrol'=>true]));
            }
            $q=$this->db->prepare('SELECT COUNT(*) FROM workspace_grants WHERE actor=?');
            $q->execute([$this->user]);
            self::assertSame(0,(int)$q->fetchColumn());
            self::assertSame($state,[$this->guest($a),$this->guest($b),$this->hostState()]);
            fwrite(STDERR,"Unavailable proof ".$id.PHP_EOL);
        } finally {
            $_ENV=$before;
        }
    }
}
