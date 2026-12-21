<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

trait CommunityScenario
{
    public function testS15SignedEquipmentVisit(): void
    {
        $this->install('S15');
        $loan = fn($path, $body) => $this->api('FL-142', '/api/'.$path, $body)['data'];
        $delivery = fn($path, $body) => $this->api('FL-148', '/api/'.$path, $body)['data'];
        $settings = ['version'=>1, 'service_name'=>'Site A', 'currency'=>'AUD', 'date_format'=>'DD/MM/YYYY', 'load_demo'=>false];
        foreach (['FL-142', 'FL-148'] as $code) $this->api($code, '/api/setup', $settings);
        $device = $loan('devices', ['asset_tag'=>'DEV-01', 'serial_number'=>'SN-01', 'device_type'=>'Manual Wheelchair',
            'model_name'=>'Standard', 'safe_working_load_kg'=>115, 'storage_location'=>'Site A', 'condition_grade'=>'excellent',
            'acquired_date'=>'2026-01-15', 'last_service_date'=>'2026-03-01', 'next_safety_test_date'=>gmdate('Y-m-d', time()+86400*60)])['id'];
        $this->registerAsset('DEV-01', 'Manual Wheelchair');
        $this->privateLookup('C386', 'FL-142', 'FL-243', ['device_ref']);
        self::assertSame(0, $this->value('FL-142', 'SELECT COUNT(*) FROM loans'));
        $accessory = $loan('accessories', ['accessory_code'=>'ACC-01', 'device_id'=>$device, 'name'=>'Cushion',
            'accessory_category'=>'comfort', 'quantity'=>1, 'quantity_unit'=>'each', 'is_mandatory'=>true])['id'];
        $request = $loan('requests', ['request_code'=>'RQ-01', 'borrower_name'=>'Private Client', 'borrower_phone'=>'0400000000',
            'suburb'=>'Newtown', 'requested_device_type'=>'Manual Wheelchair', 'priority'=>'urgent',
            'requested_date'=>'2026-04-01', 'needed_by_date'=>'2026-04-05'])['id'];
        $loan("requests/$request/approve", ['approved_date'=>'2026-04-02']);
        $loan("requests/$request/reserve", ['device_id'=>$device]);
        $loan('loans', ['loan_code'=>'LOAN1', 'request_id'=>$request, 'device_id'=>$device, 'issued_date'=>'2026-04-03',
            'due_date'=>gmdate('Y-m-d', time()+86400*45), 'collection_method'=>'home_delivery', 'issued_accessory_ids'=>[$accessory]]);
        self::assertSame('on_loan', $this->value('FL-142', 'SELECT status FROM devices'));

        $site = $delivery('sites', ['site_code'=>'PLACE-01', 'client_name'=>'Private Client', 'client_phone'=>'0400000000',
            'street_address'=>'Private Address', 'suburb'=>'Newtown', 'registered_date'=>'2026-04-01'])['id'];
        $task = $delivery('requests', ['request_code'=>'INSTALL-01', 'site_id'=>$site, 'kit_template_name'=>'Mobility kit',
            'priority'=>'urgent', 'requested_date'=>'2026-04-02', 'target_install_date'=>'2026-04-10'])['id'];
        $delivery("requests/$task/approve", ['approved_date'=>'2026-04-03']);
        $this->ownerReview('C193', 'FL-142', 'FL-148', ['confirmedServiceReview'=>true, 'confirmedHandoff'=>true,
            'approvedTime'=>'09:30'], $task);
        self::assertSame(0, $this->value('FL-148', 'SELECT COUNT(*) FROM visits'));
        $kit = $delivery('kits', ['kit_code'=>'KIT01', 'request_id'=>$task, 'kit_name'=>'Wheelchair and cushion',
            'warehouse_bay'=>'Site A'])['id'];
        $parts = [];
        foreach (['Wheelchair','Cushion'] as $i=>$name) {
            $parts[] = $delivery('parts', ['part_code'=>'PART'.$i, 'kit_id'=>$kit, 'name'=>$name, 'sku'=>'SKU'.$i,
                'part_role'=>'main_equipment', 'is_mandatory'=>true, 'quantity'=>1, 'quantity_unit'=>'each'])['id'];
        }
        $delivery("kits/$kit/stage", ['staged_date'=>'2026-04-04']);
        $day = '2026-04-08';
        $visit = $delivery('visits', ['visit_code'=>'VIS01', 'request_id'=>$task, 'visit_type'=>'delivery_and_install',
            'installer_name'=>'Installer', 'vehicle_label'=>'Van 1', 'visit_date'=>$day, 'arrival_window'=>'08:30-11:00',
            'estimated_minutes'=>60])['id'];
        foreach ($parts as $part) $delivery("parts/$part/install", ['installed_date'=>$day]);
        $delivery("visits/$visit/record-delivery", ['delivered_date'=>$day, 'access_verified'=>true]);
        self::assertSame(0, $this->value('FL-148', 'SELECT COUNT(*) FROM signoffs'));
        $delivery("visits/$visit/signoff", ['signoff_date'=>$day, 'signed_by_name'=>'Private Client', 'signer_role'=>'client',
            'installer_name'=>'Installer', 'outcome'=>'completed', 'safety_demonstrated'=>true, 'anchors_load_tested'=>true,
            'handover_checklist_ref'=>'LOAN1']);
        self::assertSame('completed', $this->value('FL-148', 'SELECT status FROM visits'));
        $facts = $this->review('C199', 'FL-148', 'FL-142');
        self::assertSame('2026-04-07T23:30:00.000000Z', $facts['signed_at']['utc']);
        self::assertSame('active', $this->value('FL-142', 'SELECT status FROM loans'));
        self::assertSame('on_loan', $this->value('FL-142', 'SELECT status FROM devices'));
        self::assertSame(0, $this->value('FL-142', 'SELECT COUNT(*) FROM returns'));
    }
}
