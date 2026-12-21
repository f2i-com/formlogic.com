<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

trait PetBoardingScenario
{
    public function testS14Boarding(): void
    {
        $this->install('S14');
        $day = gmdate('Y-m-d', strtotime('next Tuesday +7 days'));
        $start = gmdate('Y-m-d', time() - 86400);
        $end = gmdate('Y-m-d', strtotime("$day +2 days"));
        $this->journey($start);
        $place = $this->api('FL-131', '/api/setup', ['facility_name'=>'Site A', 'business_name'=>'Site A',
            'state_jurisdiction'=>'QLD', 'currency'=>'AUD', 'weight_unit'=>'kg', 'load_demo'=>false, 'version'=>1,
            'initial_enclosures'=>[['enclosure_code'=>'DOG1', 'name'=>'Banksia', 'wing'=>'Dog Wing', 'species'=>'dog',
                'size_class'=>'large', 'max_household_pets'=>1, 'allow_household_sharing'=>false, 'nightly_rate_cents'=>6500]]]);
        $enclosure = $place['enclosures'][0]['id'];
        $this->ownerReview('C188', 'FL-137', 'FL-131', ['confirmedServiceReview'=>true], $enclosure);
        self::assertSame(0, $this->value('FL-131', 'SELECT COUNT(*) FROM stays'));
        $owner = $this->api('FL-131', '/api/owners', ['owner_code'=>'HH-01', 'household_name'=>'Paws Family',
            'primary_contact_name'=>'Private Owner', 'contact_phone'=>'0400000000'])['owner']['id'];
        $pet = $this->api('FL-131', '/api/pets', ['pet_code'=>'PET1', 'owner_id'=>$owner, 'name'=>'Biscuit',
            'species'=>'dog', 'breed'=>'Kelpie', 'size_class'=>'medium', 'weight_grams'=>18000])['pet']['id'];
        $stay = $this->api('FL-131', '/api/stays', ['stay_code'=>'STAY01', 'owner_id'=>$owner, 'pet_id'=>$pet,
            'enclosure_id'=>$enclosure, 'check_in_date'=>$start, 'check_out_date'=>$end])['stay'];
        $this->grooming($day);
        $active = $this->api('FL-131', '/api/stays/'.$stay['id'].'/check-in', ['version'=>$stay['version']])['stay'];
        $out = $this->api('FL-131', '/api/stays/'.$stay['id'].'/check-out', ['version'=>$active['version']]);
        self::assertSame('awaiting_turnover', $out['enclosure']['turnover_status']);
        $role = $this->setupRoster();
        $this->roster($role, $this->worker($role, 'Cleaner'), $end);
        $facts = $this->review('C382', 'FL-131', 'FL-231', ['scheduledFor'=>$end.'T07:00', 'scheduledEnd'=>$end.'T09:00']);
        self::assertSame('Australia/Sydney', $facts['start_at']['zone']);
        self::assertSame(0, $this->value('FL-131', 'SELECT COUNT(*) FROM turnovers'));
    }

    private function journey(string $date): void
    {
        $setup = $this->api('FL-137', '/api/setup', ['company_name'=>'Site A', 'version'=>1, 'dispatch_manager'=>'Manager',
            'transport_hubs'=>['Origin', 'Site A'], 'currency'=>'AUD', 'weight_unit'=>'kg', 'load_demo'=>false,
            'initial_carriers'=>[['carrier_code'=>'CR-01', 'name'=>'Large Crate', 'size_class'=>'large',
                'max_weight_kg'=>30, 'home_hub'=>'Origin']]]);
        $pet = $this->api('FL-137', '/api/pets', ['pet_code'=>'PET1', 'name'=>'Biscuit', 'species'=>'dog', 'breed'=>'Kelpie',
            'weight_kg'=>18, 'owner_name'=>'Private Owner'])['pet']['id'];
        $journey = $this->api('FL-137', '/api/journeys', ['journey_code'=>'TRIP01', 'pet_id'=>$pet, 'origin_hub'=>'Origin',
            'destination_hub'=>'Site A', 'planned_start_date'=>$date, 'belongings_manifest'=>'Private belongings'])['journey']['id'];
        $leg = $this->api('FL-137', '/api/legs', ['leg_code'=>'LEG01', 'journey_id'=>$journey, 'leg_sequence'=>1,
            'carrier_id'=>$setup['carriers'][0]['id'], 'from_hub'=>'Origin', 'to_hub'=>'Site A',
            'scheduled_departure_at'=>$date.'T04:00:00Z', 'scheduled_arrival_at'=>$date.'T05:00:00Z'])['leg']['id'];
        $this->api('FL-137', "/api/legs/$leg/depart", ['departed_at'=>$date.'T04:00:00Z', 'belongings_verified'=>true]);
        $this->api('FL-137', "/api/legs/$leg/arrive", ['arrived_at'=>$date.'T05:00:00Z']);
        $ref = $this->api('FL-137', '/api/handovers', ['handover_code'=>'HAND01', 'journey_id'=>$journey,
            'handover_type'=>'final_delivery', 'from_leg_id'=>$leg, 'hub_name'=>'Site A', 'handed_over_by'=>'Driver',
            'received_by'=>'Manager', 'belongings_checked'=>true, 'pet_condition'=>'calm'])['handover']['id'];
        $this->api('FL-137', "/api/handovers/$ref/acknowledge", ['acknowledged_at'=>$date.'T05:15:00Z',
            'belongings_checked'=>true, 'pet_condition'=>'alert']);
    }

    private function grooming(string $day): void
    {
        $salon = $this->api('FL-132', '/api/setup', ['salon_name'=>'Site A', 'version'=>1, 'owner_name'=>'Operator',
            'open_time'=>'08:00', 'close_time'=>'17:30', 'load_demo'=>false, 'initial_stations'=>[
                ['station_code'=>'BATH1', 'name'=>'Bath', 'station_type'=>'bath', 'is_shared'=>true, 'max_weight_grams'=>65000,
                    'default_duration_mins'=>30],
                ['station_code'=>'TABLE1', 'name'=>'Groom', 'station_type'=>'table', 'is_shared'=>true, 'max_weight_grams'=>65000,
                    'default_duration_mins'=>60],
            ]]);
        $stations = array_column($salon['stations'], 'id', 'station_code');
        $client = $this->api('FL-132', '/api/clients', ['client_code'=>'HH-01', 'full_name'=>'Private Owner',
            'phone'=>'0400000000'])['client']['id'];
        $pet = fn($key, $name) => $this->api('FL-132', '/api/pets', ['client_id'=>$client, 'pet_code'=>$key, 'name'=>$name,
            'species'=>'dog', 'breed'=>'Kelpie', 'weight_grams'=>18000])['pet']['id'];
        $first = $pet('PET1', 'Biscuit');
        $style = $this->api('FL-132', '/api/styles', ['pet_id'=>$first, 'title'=>'Summer clip'])['style']['id'];
        $this->ownerReview('C182', 'FL-131', 'FL-132', ['confirmedSupplemental'=>true, 'instructionAt'=>$day.'T09:00'], $style);
        self::assertSame(0, $this->value('FL-132', 'SELECT COUNT(*) FROM appointments'));
        $window = ['booking_date'=>$day, 'bath_station_id'=>$stations['BATH1'], 'bath_start_time'=>'09:00',
            'bath_end_time'=>'09:30', 'groom_station_id'=>$stations['TABLE1'], 'groom_start_time'=>'09:30',
            'groom_end_time'=>'10:30', 'groomer_name'=>'Operator', 'price_cents'=>10500];
        $book = $this->api('FL-132', '/api/appointments', ['pet_id'=>$first, 'style_id'=>$style]+$window)['appointment'];
        $replacement = $pet('PET2', 'Rex');
        $second = ['pet_id'=>$replacement]+$window;
        $this->api('FL-132', '/api/appointments', $second, statuses:[409]);
        self::assertSame(1, $this->value('FL-132', 'SELECT COUNT(*) FROM appointments'));
        $cancel = $this->api('FL-132', '/api/appointments/'.$book['id'].'/cancel', ['reason'=>'Owner rescheduled']);
        self::assertSame('cancelled', $cancel['appointment']['status']);
        $this->waitlist($day, $stations['TABLE1']);
        self::assertSame(1, $this->value('FL-132', 'SELECT COUNT(*) FROM appointments'));
        $fill = fn() => $this->api('FL-132', '/api/appointments', $second, 'fill-slot-001')['appointment'];
        $accepted = $fill();
        self::assertSame($accepted['id'], $fill()['id']);
        self::assertSame($replacement, $accepted['pet_id']);
        self::assertSame(1, $this->value('FL-132', "SELECT COUNT(*) FROM appointments WHERE status<>'cancelled'"));
    }

    private function waitlist(string $day, string $table): void
    {
        $this->api('FL-245', '/api/setup', ['business_name'=>'Site A', 'location'=>'Site A', 'version'=>1, 'load_demo'=>false,
            'default_service_minutes'=>90, 'default_offer_expiry_mins'=>30, 'max_concurrent_offers'=>3]);
        $service = $this->api('FL-245', '/api/services', ['service_code'=>'GROOM90', 'name'=>'Grooming',
            'duration_minutes'=>90, 'default_practitioner'=>'Operator', 'price_cents'=>10500])['service']['id'];
        $this->ownerReview('C183', 'FL-132', 'FL-245', ['confirmedVacancy'=>true, 'confirmedWindow'=>true,
            'calendarDate'=>$day, 'calendarStart'=>'09:00', 'durationMinutes'=>90, 'capacityCount'=>1], $service);
        $client = $this->api('FL-245', '/api/customers', ['customer_code'=>'C01', 'full_name'=>'Private Owner',
            'phone'=>'0400000000'])['customer']['id'];
        $pref = $this->api('FL-245', '/api/preferences', ['preference_code'=>'PREF01', 'customer_id'=>$client,
            'service_id'=>$service, 'preferred_practitioner'=>'Operator', 'days_of_week'=>'tue', 'earliest_time'=>'08:00',
            'latest_time'=>'13:00', 'priority_tier'=>'urgent'])['preference']['id'];
        $open = $this->api('FL-245', '/api/openings', ['opening_code'=>'OPEN01', 'service_id'=>$service,
            'practitioner_name'=>'Operator', 'slot_date'=>$day, 'start_time'=>'09:00', 'end_time'=>'10:30',
            'location_room'=>'Site A', 'cancellation_reason'=>'Owner rescheduled', 'offer_expiry_mins'=>45])['opening']['id'];
        $offer = $this->api('FL-245', '/api/offers', ['offer_code'=>'OFF01', 'opening_id'=>$open, 'customer_id'=>$client,
            'preference_id'=>$pref])['offer']['id'];
        $claim = fn() => $this->api('FL-245', "/api/offers/$offer/accept", ['version'=>1], 'accept-slot-01')['booking'];
        $booking = $claim();
        self::assertSame('booked', $booking['status']);
        self::assertSame($booking['id'], $claim()['id']);
        self::assertSame(1, $this->value('FL-245', 'SELECT COUNT(*) FROM bookings'));
        $this->ownerReview('C297', 'FL-245', 'FL-132', ['confirmedServiceReview'=>true], $table);
    }
}
