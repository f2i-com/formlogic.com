<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\AppUserService;
use FormLogic\Services\Workspace\{FactoryReader,RequestCatalogue,WorkspaceService};
use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';

/** Two real guest installations per case. Values below are synthetic test records only. */
final class FactoryRoutesTest extends TestCase
{
    use SpecialistFixture;

    private function liveLookup(string $id,string $source,string $destination,callable $invalidate): void
    {
        $old=$_ENV;
        try {
            $_ENV['WORKSPACE_READ']='1';
            $_ENV['WORKSPACE_CONNECTION_EPOCH']=bin2hex(random_bytes(20));
            foreach (['source'=>$source,'destination'=>$destination] as $side=>$app) {
                $pack=RequestCatalogue::pack($this->design['connections'][$id][$side]);
                $this->seed($app,"UPDATE {$pack['settings']} SET setup_completed=1,{$pack['site']}='Site A'");
            }
            $host=new WorkspaceService($this->mysql,$this->native,new AppUserService($this->mysql));
            $run=fn(string $app,string $op,array $body=[])=>$host->run($app,$this->user,['operation'=>$op]+$body);
            $def=$run($source,'overview')['recipes'][$id];
            $in=['business'=>$run($source,'business',['label'=>'Factory'])['id'],'recipe'=>$id,
                'destination'=>$destination,'confirmedSite'=>true,'expiresAt'=>time()+300,
                'selection'=>array_intersect_key($def,array_flip(['fields','targetFields']))];
            foreach (['reference'=>$source,'target'=>$destination] as $key=>$app) {
                $choices=$run($source,'choices',$in+['instance'=>$app])['rows'];
                self::assertCount(1,$choices);
                $in[$key]=$choices[0]['id'];
            }
            $this->denied('missing_mapping',fn()=>$run($source,'preview',$in));
            $in['factoryMatch']=true;
            $preview=$run($source,'preview',$in);
            self::assertStringNotContainsString('confidential',json_encode($preview,JSON_THROW_ON_ERROR));
            $link=$run($source,'activate',$in+['confirm'=>$preview['digest'],'enrol'=>true]);
            $ref=['link'=>$link['id'],'revision'=>$link['revision']];
            self::assertTrue($run($source,'inspect',$ref)['state']['destinationOnly']);
            $baseline=$this->snapshot($destination);
            $view=$run($destination,'inspect',$ref);
            self::assertSame([$preview['reviewFields']],$view['state']['references']);
            self::assertFalse($view['canPropose']);
            $this->denied('read_only',fn()=>$run($destination,'enable',$ref));
            $invalidate();
            $this->denied('stale_record',fn()=>$run($destination,'inspect',$ref));
            self::assertSame($baseline,$this->snapshot($destination));
            $run($destination,'revoke',$ref);
            $this->denied('stale_revision',fn()=>$run($destination,'inspect',$ref));
        } finally {
            $_ENV=$old;
        }
    }

    private function setupPair(string $route, string $unit = 'each'): array
    {
        [$s,$d,$ctx] = $this->pair($route);
        $ctx += [
            'record'=>'src','target'=>'dst','version'=>1,'target_version'=>1,'mapping_revision'=>1,
            'reference_key'=>random_bytes(32),'unit'=>$unit,'item_resolved'=>true,'unit_resolved'=>true,
            'duplicates_checked'=>true,'period_open'=>true,'single_site'=>true,'as_of'=>'2026-08-10',
            'local_revisions'=>['component_ref'=>1],
        ];
        return [$s,$d,$ctx];
    }

    private function card(array $ctx, array $override = []): array
    {
        $c = $override+$ctx;
        $op = $this->design['connections'][$c['route']]['mode'] === 'Lookup' ? 'lookup' : 'propose';
        return (new FactoryReader($this->native))->read($c['route'], $op, $c, $c['permitted_fields']);
    }

    private function assertBoundary(array $c): array
    {
        $db = $c['destination_install'];
        $before = $this->snapshot($db);
        $view = $this->card($c);
        self::assertNull($view['command']);
        self::assertSame($view['digest'], $this->card($c, ['expected_digest'=>$view['digest']])['digest']);
        self::assertSame($before, $this->snapshot($db));
        self::assertStringNotContainsString('confidential', json_encode($view, JSON_THROW_ON_ERROR));
        $this->denied('cross_site', fn() => $this->card($c, ['source_site'=>'X']));
        $this->denied('cross_business', fn() => $this->card($c, ['source_business'=>'other']));
        $this->denied('not_permitted', fn() => $this->card($c, ['grants_current'=>false]));
        $this->denied('not_permitted', fn() => $this->card($c, ['active'=>false]));
        $this->denied('instance_changed', fn() => $this->card($c, ['source_project'=>'old']));
        $this->denied('stale_record', fn() => $this->card($c, ['version'=>13]));
        $this->denied('stale_record', fn() => $this->card($c, ['target_version'=>13]));
        $this->denied('operation_not_permitted', fn() => (new FactoryReader($this->native))->read(
            $c['route'], 'apply', $c, $c['permitted_fields']));
        return $view;
    }

    /** Hash all rows in the test database so a proposal cannot silently change a ledger. */
    private function snapshot(string $app): string
    {
        return $this->native->withDatabase($app, static function(PDO $db): string {
            $data = [];
            foreach ($db->query("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name") as $t) {
                $name = str_replace('"', '""', $t['name']);
                $data[$name] = $db->query('SELECT * FROM "'.$name.'"')->fetchAll(PDO::FETCH_ASSOC);
            }
            return hash('sha256', serialize($data));
        }, true);
    }

    private function row(string $app, string $table, string $id, array $fields): void
    {
        $stamp = '2026-08-01T06:00:00Z';
        $fields = ['id'=>$id] + $fields + ['created_at'=>$stamp];
        if (!in_array($table, ['approvals','inputs','shipment_lines','charges'], true)) {
            $fields += ['updated_at'=>$stamp];
        }
        $this->seed($app, "INSERT INTO $table(".implode(',', array_keys($fields)).') VALUES('.
            implode(',', array_fill(0, count($fields), '?')).')', array_values($fields));
    }

    private function factory(string $app, string $status): void
    {
        $this->row($app, 'customers', 'customer', ['customer_code'=>'C01','company_name'=>'confidential']);
        $this->row($app, 'products', 'prod', ['sku'=>'P01','name'=>'Product','unit_label'=>'each']);
        $this->row($app, 'work_centres', 'area', ['centre_code'=>'A01','name'=>'Bay 1']);
        $this->row($app, 'operations', 'dst', ['product_id'=>'prod','work_centre_id'=>'area','seq_no'=>1,'operation_name'=>'Setup']);
        $this->row($app, 'orders', 'dst', [
            'customer_id'=>'customer','order_code'=>'O01','product_id'=>'prod','product_sku_snapshot'=>'P01',
            'product_name_snapshot'=>'Product','planned_qty'=>10,'status'=>$status,'unit_label_snapshot'=>'each',
            'order_date'=>'2026-07-30','due_date'=>'2026-08-30',
        ]);
    }

    private function runRow(string $app): void
    {
        $this->row($app, 'runs', 'dst', ['run_code'=>'R1','product_name'=>'Example','run_date'=>'2026-08-01']);
    }

    public function testAcceptedBatchExcludesRejectsAndIntermediateOperations(): void
    {
        [$s,$d,$c] = $this->setupPair('C133');
        $this->factory($s, 'completed');
        $this->runRow($d);
        $this->seed($s, "UPDATE orders SET total_rejected_qty=2,completed_good_qty=8,finished_stock_qty=8");
        $batch = ['order_id'=>'dst','work_centre_id'=>'area','work_centre_name_snapshot'=>'Bay 1',
            'operation_name_snapshot'=>'Shape','status'=>'completed'];
        $this->row($s, 'batches', 'earlier', ['seq_no'=>1,'good_qty'=>9,'rejected_qty'=>1]+$batch);
        $this->row($s, 'batches', 'src', ['seq_no'=>2,'good_qty'=>8,'rejected_qty'=>1]+$batch);
        $out = $this->assertBoundary($c);
        self::assertSame('8', $out['source']['quantity']);
        self::assertSame('each', $out['source']['unit']);
        $this->denied('not_actionable', fn() => $this->card($c, ['record'=>'earlier']));
        $this->seed($s, 'UPDATE orders SET finished_stock_qty=10');
        $this->denied('not_actionable', fn() => $this->card($c));
    }

    public function testReleasedBillRequiresUnambiguousDateRuleAndCurrentRelease(): void
    {
        [$s,$d,$c] = $this->setupPair('C134');
        $this->factory($d, 'planned');
        $this->row($s, 'products', 'prod', ['product_code'=>'P','name'=>'Product','output_unit'=>'each']);
        $released = ['product_id'=>'prod','status'=>'released','released_at'=>'2026-08-01T18:00:00Z'];
        $this->row($s, 'revisions', 'src', ['revision_code'=>'R1']+$released);
        $this->denied('effective_date_unresolved', fn() => $this->card($c));
        $c['effective_on_release'] = true;
        self::assertSame('2026-08-02', $this->assertBoundary($c)['source']['effective_date']);
        $this->denied('not_effective', fn() => $this->card($c, ['as_of'=>'2026-08-01']));
        $this->row($s, 'revisions', 'ambiguous', ['revision_code'=>'R2']+$released);
        $this->denied('not_actionable', fn() => $this->card($c));
        $this->seed($s, "UPDATE revisions SET status='draft'");
        $this->denied('not_actionable', fn() => $this->card($c));
    }

    public function testApprovedMaintenanceDemandCannotRepickExistingIssues(): void
    {
        [$s,$d,$c] = $this->setupPair('C139', 'ea');
        $this->row($s, 'machines', 'm', ['asset_code'=>'M','name'=>'Mill']);
        $this->row($s, 'orders', 'job', ['order_ref'=>'J1','machine_id'=>'m','title'=>'Bearings','opened_date'=>'2026-08-02',
            'scheduled_date'=>'2026-08-03','due_date'=>'2026-08-04','status'=>'awaiting_parts']);
        $this->row($s, 'parts', 'src', ['part_sku'=>'BR','name'=>'Bearing','unit_of_measure'=>'ea']);
        $this->row($d, 'skus', 'dst', ['sku_code'=>'B1','name'=>'Bearing','uom'=>'ea']);
        $this->denied('unapproved_demand', fn() => $this->card($c));
        $c['approved_demand'] = ['active'=>true,'installation'=>$s,'order'=>'job','order_version'=>1,'part'=>'src',
            'version'=>1,'unit'=>'ea','quantity'=>3];
        self::assertSame('3', $this->assertBoundary($c)['source']['quantity']);
        $this->seed($d, "UPDATE skus SET uom='box'");
        $this->denied('unit_mismatch', fn() => $this->card($c));
        $this->seed($d, "UPDATE skus SET uom='ea'");
        $this->row($s, 'issues', 'done', ['order_id'=>'job','issue_ref'=>'I01','part_id'=>'src','machine_id'=>'m',
            'issued_date'=>'2026-08-04','qty_issued'=>3]);
        $this->denied('not_actionable', fn() => $this->card($c));
    }

    private function supplier(string $app): void
    {
        $this->row($app, 'items', 'dst', ['item_code'=>'I','name'=>'Bolts','base_unit'=>'each']);
        $this->row($app, 'suppliers', 'supplier', ['supplier_code'=>'SUP','name'=>'confidential']);
        $this->row($app, 'packs', 'pack', ['pack_code'=>'PK','label'=>'Box','base_unit'=>'each','unit_count'=>12]);
        $this->row($app, 'offers', 'src', ['offer_code'=>'O1','supplier_id'=>'supplier','item_id'=>'dst','pack_id'=>'pack',
            'pack_size'=>12,'pack_price_cents'=>2400,'unit_price_cents'=>200,'unit_price_micro_cents'=>200000000,
            'valid_until'=>'2026-12-01']);
    }

    public function testShortageCountsIncomingSupplyOnceAndRejectsAmbiguity(): void
    {
        [$s,$d,$c] = $this->setupPair('C140');
        $this->supplier($d);
        $this->row($s, 'skus', 'src', ['sku_code'=>'B','name'=>'Bolts','uom'=>'each']);
        foreach (['x'=>2,'y'=>3] as $bin=>$count) {
            $this->row($s, 'bins', $bin, ['bin_code'=>$bin,'aisle'=>'1']);
            $this->row($s, 'balances', 'bal'.$bin, ['bin_id'=>$bin,'sku_id'=>'src','on_hand_qty'=>$count,'min_qty'=>5,'target_qty'=>10]);
        }
        $this->row($d, 'baskets', 'basket', ['basket_code'=>'B1','title'=>'Restock','status'=>'draft']);
        $this->row($d, 'supplier_orders', 'po', ['order_code'=>'PO1','basket_id'=>'basket','supplier_id'=>'supplier',
            'basket_code_snapshot'=>'B1','supplier_code_snapshot'=>'SUP','supplier_name_snapshot'=>'confidential','issued_at'=>'2026-08-01']);
        $this->row($d, 'lines', 'line', ['basket_id'=>'basket','item_id'=>'dst','supplier_id'=>'supplier','offer_id'=>'src',
            'pack_size_snapshot'=>12,'requested_qty'=>10,'packs_ordered'=>1,'effective_units'=>12,'is_locked'=>1,'supplier_order_code'=>'PO1']);
        $this->denied('unresolved_supply', fn() => $this->card($c));
        $this->seed($d, "UPDATE baskets SET status='issued'");
        $view = $this->assertBoundary($c);
        self::assertSame('3', $view['source']['shortage_qty']);
        $this->seed($d, "UPDATE supplier_orders SET status='acknowledged'");
        self::assertSame('3', $this->card($c)['source']['shortage_qty']);
        $this->seed($s, "UPDATE balances SET on_hand_qty=4");
        $this->denied('covered', fn() => $this->card($c));
        $this->seed($s, "UPDATE balances SET on_hand_qty=5 WHERE bin_id='x'");
        $this->seed($d, "UPDATE supplier_orders SET status='received'");
        self::assertSame('11', $this->card($c)['source']['shortage_qty']);
        $this->denied('stale_record', fn() => $this->card($c, ['expected_digest'=>$view['digest']]));
    }

    public function testOfferRemainsExactAndCannotRewriteHistoricalCost(): void
    {
        [$s,$d,$c] = $this->setupPair('C301');
        $this->supplier($s);
        $this->row($d, 'components', 'dst', ['component_code'=>'C','name'=>'Bolts','unit'=>'each','unit_cost_cents'=>195]);
        $c += ['originator'=>'sender','finance_reviewer'=>'reviewer','approved_version'=>true,'currency'=>'AUD',
            'local_revisions'=>['component_ref'=>1]];
        $view = $this->assertBoundary($c);
        self::assertSame('12', $view['source']['pack_qty']);
        self::assertSame(2400, $view['source']['price_minor']);
        self::assertSame(200, intdiv($view['source']['price_minor'], (int)$view['source']['pack_qty']));
        self::assertArrayNotHasKey('component_ref', $view['source']);
        self::assertSame('dst', $view['local']['component_ref']['value']);
        $this->denied('not_actionable', fn() => $this->card($c, ['as_of'=>'2027-01-01']));
        $this->denied('not_permitted', fn() => $this->card($c, ['period_open'=>false]));
        $this->seed($d, "UPDATE components SET unit='box'");
        $this->denied('unit_mismatch', fn() => $this->card($c));
        $this->seed($s, "UPDATE packs SET unit_count=24");
        $this->denied('not_actionable', fn() => $this->card($c));
    }

    public function testFabricationStartsWithConvertedQuoteAndSelectedQuantityBreak(): void
    {
        [$s,$d,$c] = $this->setupPair('C135');
        $c += ['line'=>'part','piece_unit_confirmed'=>true];
        $this->row($s, 'materials', 'mat', ['material_code'=>'M','material_name'=>'Steel']);
        $this->row($s, 'quotes', 'quote', ['quote_code'=>'Q','customer_name'=>'confidential','quote_title'=>'Confidential',
            'quote_date'=>'2026-07-20','valid_until_date'=>'2026-08-12','status'=>'converted_to_job','approved_at'=>'2026-08-01T09:00:00Z',
            'selected_qty'=>10,'selected_break_id'=>'br']);
        $this->row($s, 'parts', 'part', ['quote_id'=>'quote','material_id'=>'mat','part_code'=>'P','part_name'=>'Bracket','qty_per_assembly'=>2]);
        $this->row($s, 'price_breaks', 'br', ['quote_id'=>'quote','quantity'=>10,'is_selected'=>1]);
        $this->row($s, 'jobs', 'src', ['job_code'=>'J','quote_id'=>'quote','price_break_id'=>'br','customer_name'=>'confidential',
            'job_title'=>'Example','ordered_qty'=>10,'due_date'=>'2026-08-15','status'=>'queued']);
        $this->row($d, 'products', 'dst', ['sku'=>'111','name'=>'Product','unit_label'=>'each']);
        $out = $this->assertBoundary($c);
        self::assertSame('20', $out['source']['quantity']);
        self::assertSame('2026-08-15', $out['source']['due_date']);
        $this->denied('unit_mismatch', fn() => $this->card($c, ['piece_unit_confirmed'=>false]));
        $this->seed($s, "UPDATE jobs SET status='cancelled'");
        $this->denied('not_actionable', fn() => $this->card($c));
    }

    public function testShippedQuantityIsNotRepeatedAcrossMixedLots(): void
    {
        [$s,$d,$c] = $this->setupPair('C136', 'kg');
        $c['line'] = 'l';
        $this->row($s, 'customers', 'customer', ['customer_code'=>'A','full_name'=>'confidential']);
        $this->row($s, 'runs', 'run', ['run_code'=>'R','product_name'=>'Beans','run_date'=>'2026-07-15','status'=>'completed']);
        $this->row($s, 'lots', 'lot', ['lot_code'=>'L','material_name'=>'Beans','supplier_name'=>'confidential',
            'received_date'=>'2026-07-14','qty_received_mu'=>50000,'qty_consumed_mu'=>50000]);
        $this->row($s, 'inputs', 'input', ['run_id'=>'run','lot_id'=>'lot','qty_used_mu'=>50000]);
        $this->row($s, 'outputs', 'out', ['run_id'=>'run','batch_code'=>'B','product_name'=>'Beans','pack_date'=>'2026-07-15',
            'qty_produced_mu'=>48000,'qty_dispatched_mu'=>11305,'unit'=>'kg']);
        $this->row($s, 'shipments', 'src', ['shipment_code'=>'S','customer_id'=>'customer',
            'shipment_date'=>'2026-07-16','dispatched_date'=>'2026-07-16','status'=>'dispatched']);
        $this->row($s, 'shipment_lines', 'l', ['shipment_id'=>'src','output_id'=>'out','qty_shipped_mu'=>11305,'unit'=>'kg']);
        $this->row($d, 'deliveries', 'dst', ['docket_number'=>'D01','docket_number_norm'=>'D01','carrier_name'=>'confidential',
            'carrier_norm'=>'confidential','supplier_name'=>'confidential','received_date'=>'2026-07-16','expected_cartons'=>1,
            'received_cartons'=>1]);
        self::assertSame('11.305', $this->assertBoundary($c)['source']['quantity']);
        $this->row($s, 'lots', 'second', ['lot_code'=>'L2','material_name'=>'Beans','supplier_name'=>'confidential',
            'received_date'=>'2026-07-14','qty_received_mu'=>1000,'qty_consumed_mu'=>1000]);
        $this->liveLookup('C136',$s,$d,fn()=>$this->row($s, 'inputs', 'extra', ['run_id'=>'run','lot_id'=>'second','qty_used_mu'=>1000]));
        $this->denied('not_actionable', fn() => $this->card($c));
    }

    public function testProductionApprovalCannotPassToAnUnreviewedRevision(): void
    {
        [$s,$d,$c] = $this->setupPair('C137');
        $this->row($s, 'suppliers', 'sup', ['supplier_code'=>'S1','company_name'=>'confidential']);
        $this->row($s, 'specifications', 'spec', ['spec_code'=>'S','product_name'=>'Product']);
        $this->row($s, 'revisions', 'rev', ['specification_id'=>'spec','revision_number'=>1,'revision_code'=>'A',
            'change_summary'=>'confidential','authored_by'=>'confidential','is_latest'=>1]);
        $this->row($s, 'samples', 'sample', ['sample_code'=>'S','specification_id'=>'spec','revision_id'=>'rev',
            'supplier_id'=>'sup','requested_date'=>'2026-07-01','expected_date'=>'2026-07-10','status'=>'approved']);
        $this->row($s, 'findings', 'finding', ['sample_id'=>'sample','revision_id'=>'rev','requirement_key'=>'K',
            'requirement_label'=>'Key','measured_value'=>'confidential','result'=>'pass','reviewer_name'=>'confidential','reviewer_role'=>'owner']);
        $this->row($s, 'approvals', 'src', ['specification_id'=>'spec','revision_id'=>'rev','sample_id'=>'sample',
            'supplier_id'=>'sup','decision'=>'approved','reviewer_name'=>'confidential','reviewer_role'=>'owner',
            'decided_at'=>'2026-08-01T00:00:00Z']);
        $this->seed($s, "UPDATE revisions SET production_sample_id='sample',production_supplier_id='sup', approval_status='approved',
            approved_for_production=1,approved_at='2026-08-03T08:00:00Z'");
        $this->seed($s, "UPDATE specifications SET production_approved_revision_id='rev',latest_revision_id='rev'");
        $this->row($d, 'components', 'dst', ['component_code'=>'C1','name'=>'Component']);
        $output = $this->assertBoundary($c);
        self::assertSame('2026-08-03T08:00:00.000000Z', $output['source']['approved_at']['utc']);
        self::assertSame('dst', $output['local']['component_ref']['value']);
        $this->liveLookup('C137',$s,$d,fn()=>$this->seed($s,"UPDATE revisions SET is_latest=0"));
        $this->denied('not_actionable', fn() => $this->card($c));
    }

    public function testReleaseRequiresCurrentApprovedLabelAndMatchingVariant(): void
    {
        [$s,$d,$c] = $this->setupPair('C138');
        $this->row($s, 'products', 'p', ['product_code'=>'P','name'=>'Product']);
        $this->row($s, 'variants', 'v', ['product_id'=>'p','variant_sku'=>'P1','size_code'=>'XL']);
        $this->row($s, 'labels', 'l', ['label_code'=>'L','product_id'=>'p','variant_id'=>'v','size_code'=>'XL',
            'language_code'=>'en','language_name'=>'English']);
        $this->row($s, 'revisions', 'r', ['label_id'=>'l','revision_number'=>1,'revision_code'=>'R1',
            'artwork_filename'=>'confidential','effective_date'=>'2026-08-01','expiry_date'=>'2026-08-22']);
        $this->seed($s, "UPDATE revisions SET status='approved'");
        $this->seed($s, "UPDATE labels SET current_approved_revision_id='r'");
        $this->row($s, 'releases', 'src', ['release_ref'=>'S','label_id'=>'l','revision_id'=>'r','product_id'=>'p',
            'variant_id'=>'v','size_code_snapshot'=>'XL','language_code_snapshot'=>'en','language_name_snapshot'=>'English',
            'artwork_filename_snapshot'=>'confidential','print_run_code'=>'R','scheduled_print_date'=>'2026-08-10','print_quantity'=>1]);
        $this->runRow($d);
        self::assertSame('2026-08-01', $this->assertBoundary($c)['source']['effective_date']);
        $this->denied('not_actionable', fn() => $this->card($c, ['as_of'=>'2026-08-23']));
        $this->seed($s, "UPDATE labels SET language_code='fr'");
        $this->denied('not_actionable', fn() => $this->card($c));
    }

    public function testWholesaleSharesAllocatedCartonsOnly(): void
    {
        [$s,$d,$c] = $this->setupPair('C141', 'cartons');
        $c['line'] = 'line';
        $this->row($s, 'tiers', 'tier', ['tier_code'=>'T','name'=>'Tier']);
        $this->row($s, 'accounts', 'account', ['account_code'=>'A','company_name'=>'confidential','tier_id'=>'tier','price_list_code'=>'confidential']);
        $this->row($s, 'products', 'p', ['sku'=>'P','name'=>'Product','units_per_carton'=>12]);
        $this->row($s, 'orders', 'src', ['order_code'=>'O','account_id'=>'account','account_code_snapshot'=>'A',
            'company_name_snapshot'=>'confidential','tier_id_snapshot'=>'tier','tier_name_snapshot'=>'confidential',
            'price_list_code_snapshot'=>'confidential','order_date'=>'2026-07-30','requested_delivery_date'=>'2026-08-11',
            'status'=>'confirmed','prices_frozen'=>1,'confirmed_at'=>'2026-08-01T00:00:00Z']);
        $this->row($s, 'lines', 'line', ['order_id'=>'src','product_id'=>'p','sku_snapshot'=>'P',
            'product_name_snapshot'=>'confidential','qty_cartons'=>8,'qty_units'=>96,'pack_unit_snapshot'=>'cartons',
            'units_per_carton_snapshot'=>12,'allocated_cartons'=>5,'backorder_cartons'=>3]);
        $this->row($d, 'skus', 'dst', ['sku_code'=>'P','name'=>'Product','uom'=>'cartons']);
        self::assertSame('5', $this->assertBoundary($c)['source']['quantity']);
        $this->seed($s, "UPDATE orders SET status='dispatched'");
        $this->denied('not_actionable', fn() => $this->card($c));
    }

    public function testGaugeHoldDoesNotConveyReasonsOrReleaseAuthority(): void
    {
        [$s,$d,$c] = $this->setupPair('C142');
        $this->factory($d, 'planned');
        $this->row($s, 'gauges', 'g', ['gauge_code'=>'G','label_name'=>'Gauge','category'=>'Pressure','status'=>'on_hold','active_hold_id'=>'src']);
        $this->row($s, 'holds', 'src', ['hold_code'=>'H','gauge_id'=>'g','reason_code'=>'overdue','reason_detail'=>'confidential',
            'placed_at'=>'2026-08-01T00:00:00Z','placed_by'=>'confidential','status'=>'active']);
        $out = $this->assertBoundary($c);
        self::assertSame('active', $out['source']['hold_status']);
        $this->seed($s, "UPDATE holds SET status='released'");
        $this->denied('not_actionable', fn() => $this->card($c));
    }

    public function testHireChargeRequiresSeparateApprovalForInternalUse(): void
    {
        [$s,$d,$c] = $this->setupPair('C003');
        $c['record'] = '7';
        $c['local_revisions'] = ['job_ref'=>1];
        $c += ['originator'=>'sender','finance_reviewer'=>'finance','approved_version'=>true,'currency'=>'AUD'];
        $this->row($s, 'bookings', '1', ['booking_code'=>'B1','customer_name'=>'confidential',
            'start_date'=>'2026-07-30','end_date'=>'2026-08-02','status'=>'returned']);
        $this->row($s, 'charges', '7', ['booking_id'=>1,'charge_type'=>'hire','description'=>'confidential',
            'unit_amount_cents'=>2500,'amount_cents'=>2500,'status'=>'paid']);
        $this->row($d, 'jobs', 'dst', ['job_code'=>'JOB','title'=>'Install','customer_name'=>'confidential']);
        $this->denied('cost_not_approved', fn() => $this->card($c));
        $c['approved_internal_cost'] = ['active'=>true,'source_install'=>$s,'destination_install'=>$d,
            'charge'=>'7','job'=>'dst','charge_minor'=>2500,'currency'=>'AUD','version'=>1];
        $review = $this->assertBoundary($c);
        self::assertSame(['charge_minor'=>2500,'currency'=>'AUD'], $review['source']);
        self::assertSame('dst', $review['local']['job_ref']['value']);
        $this->seed($s, "UPDATE charges SET status='voided'");
        $this->denied('not_actionable', fn() => $this->card($c));
    }

    public function testFleetReadingCannotResetAnExistingMachineMeter(): void
    {
        [$s,$d,$c] = $this->setupPair('C291', 'km');
        $this->row($s, 'vehicles', 'v', ['vehicle_code'=>'T','registration_plate'=>'confidential',
            'name'=>'Truck','current_odometer_km'=>1020]);
        $this->row($s, 'readings', 'src', ['reading_code'=>'KM1','vehicle_id'=>'v','reading_type'=>'depot_audit',
            'odometer_km'=>1020,'previous_odometer_km'=>900,'delta_km'=>120,'recorded_at'=>'2026-08-01T03:00:00Z']);
        $this->row($d, 'machines', 'dst', ['asset_code'=>'TR','name'=>'Truck','meter_unit'=>'km','current_meter_x10'=>10000]);
        self::assertSame('1020', $this->assertBoundary($c)['source']['reading_qty']);
        $this->seed($d, "UPDATE machines SET current_meter_x10=10201");
        $this->denied('meter_review_required', fn() => $this->card($c));
        $this->seed($d, "UPDATE machines SET meter_unit='hrs'");
        $this->denied('unit_mismatch', fn() => $this->card($c));
    }

    public function testOnlyFinalAggregateGoesToDraftFutureQuote(): void
    {
        [$s,$d,$c] = $this->setupPair('C302');
        $c += ['originator'=>'sender','finance_reviewer'=>'finance','approved_version'=>true,'currency'=>'AUD',
            'service_codes'=>['ROOF'],'approved_aggregate'=>['source_install'=>$s,'destination_install'=>$d,
                'active'=>true,'version'=>1,'period'=>'src','start'=>'2026-07-01','until'=>'2026-08-01',
                'service_code'=>'ROOF','jobs'=>3,'total_minor'=>12000,'minimum_jobs'=>3,'currency'=>'AUD']];
        foreach (['a'=>3000,'b'=>4000,'c'=>5000] as $id=>$minor) {
            $this->row($s, 'jobs', $id, ['job_code'=>'J'.$id,'title'=>'confidential','customer_name'=>'confidential',
                'status'=>'completed','profit_benchmark_tag'=>'ROOF']);
            $this->row($s, 'reviews', $id, ['job_id'=>$id,'review_code'=>'R'.$id,'review_date'=>'2026-07-20',
                'status'=>'finalised','snapshot_actual_cost_cents'=>$minor,'snapshot_proposed_extras_cents'=>12345]);
        }
        $this->row($d, 'quotes', 'q', ['quote_code'=>'Q','title'=>'Job','customer_name'=>'confidential','valid_until'=>'2026-12-31']);
        $this->row($d, 'versions', 'v', ['quote_id'=>'q','version_code'=>'V1','issued_date'=>'2026-08-01','valid_until'=>'2026-12-31']);
        $this->seed($d, "UPDATE quotes SET active_version_id='v'");
        $this->row($d, 'options', 'dst', ['quote_id'=>'q','version_id'=>'v','name'=>'Job','unit'=>'job','option_code'=>'O1']);
        $review = $this->assertBoundary($c);
        self::assertSame(4000, $review['source']['unit_cost_minor']);
        self::assertSame(['service_code','period_ref','unit_cost_minor','currency'], array_keys($review['source']));
        $this->denied('aggregate_changed', fn() => $this->card($c,
            ['approved_aggregate'=>['minimum_jobs'=>4]+$c['approved_aggregate']]));
        $this->seed($d, "UPDATE quotes SET status='accepted'");
        $this->denied('not_actionable', fn() => $this->card($c));
    }

    public function testShutdownRequiresSameMachineWorkOrderAndCalendar(): void
    {
        [$s,$d,$c] = $this->setupPair('C359');
        $this->row($s, 'machines', 'm', ['asset_code'=>'M1','name'=>'Mill']);
        $this->row($s, 'orders', 'src', ['order_ref'=>'WO1','machine_id'=>'m','title'=>'Service','opened_date'=>'2026-08-01',
            'scheduled_date'=>'2026-08-12','due_date'=>'2026-08-13']);
        $this->row($d, 'shutdowns', 'sh', ['shutdown_code'=>'S','name'=>'Shutdown','planner_name'=>'confidential',
            'start_date'=>'2026-08-10','end_date'=>'2026-08-18','mobilisation_date'=>'2026-08-09']);
        $this->row($d, 'jobs', 'dst', ['job_code'=>'J1','shutdown_id'=>'sh','title'=>'Mill service',
            'work_order_ref'=>'WO1','equipment_tag'=>'M1']);
        self::assertSame('2026-08-13', $this->assertBoundary($c)['source']['due_date']);
        $this->seed($d, "UPDATE jobs SET equipment_tag='M2'");
        $this->denied('not_actionable', fn() => $this->card($c));
        $this->seed($d, "UPDATE jobs SET equipment_tag='M1'");
        $this->seed($s, "UPDATE orders SET due_date='2026-08-20'");
        $this->denied('not_actionable', fn() => $this->card($c));
    }

    public function testOnlyFinalCompletedPickCanTriggerAConsignmentWindow(): void
    {
        [$s,$d,$c] = $this->setupPair('C360');
        $c['target'] = '9';
        $c['permitted_fields'] = ['order_ref','ready_at'];
        $c += ['handoff_only'=>true,'completed_pick_is_ready'=>true];
        $this->row($s, 'skus', 'item', ['sku_code'=>'B','name'=>'Box']);
        $this->row($s, 'bins', 'b', ['bin_code'=>'B','aisle'=>'Rear']);
        $this->row($s, 'waves', 'w', ['wave_number'=>'W','title'=>'Morning','wave_date'=>'2026-08-01',
            'released_at'=>'2026-08-01T02:00:00Z','status'=>'completed']);
        $this->row($s, 'orders', 'o', ['order_number'=>'O','customer_name'=>'confidential',
            'order_date'=>'2026-07-30','due_date'=>'2026-08-01','status'=>'picked']);
        $this->row($s, 'lines', 'line', ['order_id'=>'o','line_no'=>1,'sku_id'=>'item','ordered_qty'=>4,
            'outstanding_qty'=>0,'picked_qty'=>4,'status'=>'picked']);
        $this->row($s, 'picks', 'src', ['pick_number'=>'P','wave_id'=>'w','order_id'=>'o','line_id'=>'line','sku_id'=>'item',
            'bin_id'=>'b','requested_qty'=>4,'qty_taken'=>4,'short_qty'=>0,'stock_before_qty'=>5,'stock_after_qty'=>1,
            'picked_date'=>'2026-08-01','picked_by'=>'confidential']);
        $this->row($d, 'consignments', '9', ['consignment_code'=>'C','sender_name'=>'confidential',
            'recipient_name'=>'confidential','pickup_address'=>'confidential','delivery_address'=>'confidential','booked_on'=>'2026-08-01']);
        self::assertSame(['order_ref','ready_at'], array_keys($this->assertBoundary($c)['source']));
        $this->denied('dispatch_review_required', fn() => $this->card($c, ['completed_pick_is_ready'=>false]));
        $this->seed($s, "UPDATE orders SET status='partially_picked'");
        $this->denied('not_actionable', fn() => $this->card($c));
    }
}
