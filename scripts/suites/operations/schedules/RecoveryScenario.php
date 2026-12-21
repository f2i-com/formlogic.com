<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

trait RecoveryScenario
{
    public function testS13ApplianceRelease(): void
    {
        $this->install('S13');
        $post = fn($path, $body) => $this->api('FL-130', '/api/'.$path, $body);
        $setup = $post('setup', ['workshop_name'=>'Site A', 'version'=>1, 'coordinator_name'=>'Coordinator',
            'require_test_and_tag'=>true, 'currency'=>'AUD', 'weight_unit'=>'kg', 'date_format'=>'DD/MM/YYYY',
            'initial_categories'=>[['category_code'=>'KITCH', 'name'=>'Kitchen appliances',
                'appliance_class'=>'portable_class_1', 'requires_electrical_test'=>true, 'default_weight_grams'=>4200]],
            'initial_reviewers'=>[
                ['reviewer_code'=>'QA', 'full_name'=>'Mechanical assessor', 'can_approve_electrical'=>false,
                    'role_title'=>'QA', 'qualification_ref'=>'GENERAL'],
                ['reviewer_code'=>'ELEC', 'full_name'=>'Electrical assessor', 'can_approve_electrical'=>true,
                    'role_title'=>'Electrical', 'qualification_ref'=>'ELECTRICAL'],
            ]]);
        $reviewers = array_column($setup['reviewers'], 'id', 'reviewer_code');
        $partner = $post('partners', ['partner_code'=>'AID', 'name'=>'Community Aid', 'partner_type'=>'charity',
            'suburb'=>'Clayton', 'contact_name'=>'Private Partner'])['partner']['id'];
        $donation = $post('donations', ['received_date'=>'2026-11-10', 'donor_type'=>'household',
            'donor_name'=>'Private Donor', 'accessories_summary'=>'Turntable, manual'])['donation']['id'];
        $item = $post('items', ['donation_id'=>$donation, 'category_id'=>$setup['categories'][0]['id'],
            'appliance_type'=>'Microwave', 'serial_no'=>'SN001', 'asset_tag'=>'MW01', 'intake_date'=>'2026-11-10',
            'condition_grade'=>'fair', 'accessories_included'=>'Turntable, manual', 'weight_grams'=>11800])['item']['id'];
        $post("items/$item/assessments", ['assessment_date'=>'2026-11-11', 'assessor_name'=>'Technician',
            'visual_safety_pass'=>true, 'electrical_test_result'=>'pending', 'recommended_pathway'=>'repair_then_donate',
            'fault_summary'=>'Test required']);
        $repair = ['repair_date'=>'2026-11-12', 'technician_name'=>'Technician', 'work_performed'=>'Inspection and repair',
            'volunteer_minutes'=>30];
        $post("items/$item/repairs", ['post_repair_test_result'=>'failed', 'outcome'=>'further_work']+$repair);
        self::assertSame('failed', $this->value('FL-130', 'SELECT test_tag_status FROM items'));
        $review = fn($role, $statuses) => $this->api('FL-130', "/api/items/$item/reviews",
            ['reviewer_id'=>$reviewers[$role], 'review_date'=>'2026-11-13', 'decision'=>'approved_for_donation',
                'electrical_verified'=>true, 'accessories_verified'=>true], statuses:$statuses);
        self::assertSame('electrical_test_required', $review('ELEC', [409])['code']);
        $allocate = fn($key, $statuses) => $this->api('FL-130', '/api/placements',
            ['item_id'=>$item, 'partner_id'=>$partner, 'allocated_date'=>'2026-11-14',
                'scheduled_pickup_date'=>'2026-11-15', 'recipient_contact_name'=>'Private Recipient'], $key, statuses:$statuses);
        $allocate('failed-release', [409]);
        self::assertSame(0, $this->value('FL-130', 'SELECT COUNT(*) FROM placements'));
        $this->maintenance();
        $post("items/$item/repairs", ['repair_date'=>'2026-11-13', 'post_repair_test_result'=>'passed',
            'test_tag_number'=>'TT-001', 'outcome'=>'fixed']+$repair);
        self::assertSame('reviewer_not_electrical_qualified', $review('QA', [409])['code']);
        $allocate('missing-release', [409]);
        $review('ELEC', [201]);
        $ref = $allocate('allocate-released', [201])['placement']['id'];
        self::assertSame($ref, $allocate('allocate-released', [201])['placement']['id']);
        self::assertSame(1, $this->value('FL-130', 'SELECT COUNT(*) FROM placements'));

        $this->api('FL-187', '/api/setup', ['charity_name'=>'Site A', 'hub_region'=>'Melbourne',
            'currency'=>'AUD', 'date_format'=>'DD/MM/YYYY', 'weight_unit'=>'kg', 'seed_demo'=>false,
            'initial_grades'=>[['code'=>'A', 'name'=>'Assessed', 'is_distributable'=>1, 'sort_order'=>1]],
            'initial_partners'=>[['name'=>'Community Aid', 'service_type'=>'Housing', 'suburb'=>'Clayton',
                'contact_name'=>'Private Partner']]]);
        $hub = $this->api('FL-187', '/api/bootstrap')['partners'][0];
        $this->ownerReview('C181', 'FL-130', 'FL-187', ['confirmedAsset'=>true], $hub['id']);
        self::assertSame(0, $this->value('FL-187', 'SELECT COUNT(*) FROM allocations'));
        self::assertSame('allocated', $this->value('FL-130', 'SELECT status FROM items'));
        $handed = $post("placements/$ref/handover", ['handed_over_date'=>'2026-11-15']);
        self::assertSame('handed_over', $handed['placement']['status']);
        self::assertSame('donated', $handed['item']['status']);
        $this->manifest($hub['id']);
    }

    private function maintenance(): void
    {
        $this->api('FL-097', '/api/setup', ['plant_name'=>'Site A', 'currency'=>'AUD', 'date_format'=>'DD/MM/YYYY',
            'default_meter_unit'=>'hrs', 'version'=>1]);
        $machine = $this->api('FL-097', '/api/machines', ['asset_code'=>'MW01', 'name'=>'Microwave',
            'serial_number'=>'SN001', 'category'=>'other', 'location'=>'Site A', 'meter_unit'=>'hrs',
            'initial_meter_value'=>'0.0', 'commissioned_date'=>'2026-11-10', 'status'=>'in_maintenance'])['machine'];
        $this->ownerReview('C381', 'FL-130', 'FL-097', ['confirmedAsset'=>true,
            'checkPeriodConfirmed'=>true], $machine['id']);
        self::assertSame(0, $this->value('FL-097', 'SELECT COUNT(*) FROM orders'));
        $this->api('FL-097', '/api/parts', ['part_sku'=>'PART01', 'name'=>'Seal', 'category'=>'other',
            'unit_of_measure'=>'ea', 'stock_qty'=>0, 'min_stock_qty'=>1, 'unit_cost_cents'=>1200]);
        $job = $this->api('FL-097', '/api/orders', ['machine_id'=>$machine['id'], 'order_type'=>'corrective',
            'priority'=>'high', 'title'=>'Repair', 'opened_date'=>'2026-11-12', 'due_date'=>'2026-11-13'])['order'];
        $this->api('FL-097', '/api/orders/'.$job['id'].'/status', ['status'=>'awaiting_parts']);
        $this->api('FL-098', '/api/setup', ['warehouse_name'=>'Site A', 'location_name'=>'Site A',
            'version'=>1, 'currency'=>'AUD', 'quantity_unit'=>'units']);
        $sku = $this->api('FL-098', '/api/skus', ['sku_code'=>'PART01', 'name'=>'Seal', 'uom'=>'ea'])['sku'];
        $request = $this->ownerReview('C139', 'FL-097', 'FL-098', ['confirmedProduction'=>true,
            'approvedPartsQuantity'=>1], (string)$sku['id']);
        self::assertSame('1', $request['quantity']);
        self::assertSame('ea', $request['unit']);
        self::assertSame(0, $this->value('FL-097', "SELECT stock_qty FROM parts WHERE part_sku='PART01'"));
    }

    private function manifest(string $partner): void
    {
        $post = fn($path, $body) => $this->api('FL-187', '/api/'.$path, $body);
        $day = gmdate('Y-m-d', time()+3*86400);
        $grade = $this->api('FL-187', '/api/bootstrap')['grades'][0];
        $loc = $post('locations', ['location_code'=>'BAY', 'name'=>'Ready bay', 'zone'=>'Storage', 'capacity_units'=>20])['location'];
        $don = $post('donations', ['donor_label'=>'Workshop', 'received_date'=>'2026-11-15'])['donation'];
        $lot = $post('lots', ['donation_id'=>$don['id'], 'category'=>'Appliances', 'item_name'=>'Microwave',
            'unit_label'=>'each', 'qty_total'=>1, 'weight_g'=>11800])['lot'];
        $post('lots/'.$lot['id'].'/assess', ['outcome'=>'approved_ready', 'grade_id'=>$grade['id'], 'location_id'=>$loc['id']]);
        $req = $post('requests', ['partner_id'=>$partner, 'category'=>'Appliances', 'item_summary'=>'Microwave',
            'unit_label'=>'each', 'qty_requested'=>1, 'needed_by_date'=>$day, 'priority'=>'urgent'])['request'];
        $manifest = $post('manifests', ['partner_id'=>$partner, 'scheduled_date'=>$day,
            'dock_location'=>'Bay', 'driver_name'=>'Private Driver'])['manifest'];
        $post('allocations', ['manifest_id'=>$manifest['id'], 'request_id'=>$req['id'], 'lot_id'=>$lot['id'],
            'qty_promised'=>1, 'promised_date'=>$day]);
        $post('manifests/'.$manifest['id'].'/mark-ready', []);
        $this->api('FL-033', '/api/setup', ['depot_name'=>'Site A', 'version'=>1, 'currency'=>'AUD',
            'date_format'=>'DD/MM/YYYY', 'weight_unit'=>'kg', 'service_areas'=>['Melbourne']]);
        $run = $this->api('FL-033', '/api/runs', ['run_code'=>'A01', 'run_date'=>$day, 'driver_name'=>'Private Driver',
            'vehicle_rego'=>'VIC-001', 'service_area'=>'Melbourne'])['run'];
        $fields = $this->ownerReview('C238', 'FL-187', 'FL-033', ['confirmedHandling'=>true, 'confirmedHandoff'=>true,
            'calendarStart'=>'10:00'], (string)$run['id']);
        self::assertSame(['pickup_ref'], array_keys($fields));
        self::assertSame(0, $this->value('FL-187', 'SELECT COUNT(*) FROM pickups'));
        self::assertSame('planned', $this->value('FL-033', 'SELECT status FROM runs'));
    }
}
