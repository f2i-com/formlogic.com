<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

trait ClubScenario
{
    public function testS18OneKitIssueForRevisedFixture(): void
    {
        $this->install('S18');
        $today = gmdate('Y-m-d');
        $day = static fn(int $offset) => gmdate('Y-m-d', time()+$offset*86400);
        foreach (['FL-181', 'FL-171', 'FL-180'] as $code) {
            $this->api($code, '/api/setup', ['club_name'=>'Site A', 'version'=>1, 'currency'=>'AUD',
                'date_format'=>'DD/MM/YYYY', 'load_demo'=>false]);
        }
        $plan = $this->api('FL-181', '/api/plans', ['plan_code'=>'PLAYER', 'name'=>'Individual',
            'plan_type'=>'individual', 'annual_fee_cents'=>12500, 'max_members'=>1, 'max_dependants'=>0])['item']['id'];
        $season = $this->api('FL-181', '/api/seasons', ['season_code'=>'W1', 'name'=>'Winter membership',
            'start_date'=>$day(-14), 'end_date'=>$day(300), 'renewal_due_date'=>$day(1), 'grace_end_date'=>$day(8)])['item']['id'];
        $member = $this->api('FL-181', '/api/members', ['member_code'=>'M01', 'full_name'=>'Private Player',
            'plan_id'=>$plan, 'joined_date'=>$day(-20)])['item']['id'];
        $charge = $this->api('FL-181', '/api/renewals', ['member_id'=>$member, 'season_id'=>$season,
            'renewed_date'=>$today])['fee_charge'];
        $paid = $this->api('FL-181', '/api/fee-charges/'.$charge['id'].'/payments', [
            'amount_cents'=>12500, 'payment_method'=>'eft', 'payment_ref'=>'Private payment', 'paid_date'=>$today]);
        self::assertSame('active', $paid['renewal']['status']);
        $team = ['team_code'=>'SIDE1', 'name'=>'First team'];
        $teamId = $this->api('FL-171', '/api/teams', $team+['sport_code'=>'football'])['team']['id'];
        $player = ['player_code'=>'P01', 'display_name'=>'Private Player'];
        $playerId = $this->api('FL-171', '/api/players', $player+['team_id'=>$teamId, 'jersey_number'=>7,
            'primary_position'=>'GK'])['player']['id'];
        $membership = $this->ownerReview('C232', 'FL-181', 'FL-171', [], $playerId);
        self::assertTrue($membership['active_flag']);
        $fixture = $this->api('FL-171', '/api/fixtures', ['fixture_code'=>'MATCH1', 'team_id'=>$teamId,
            'round_label'=>'Round 1', 'opponent'=>'United', 'fixture_date'=>$day(10), 'kickoff_time'=>'15:00',
            'meet_time'=>'14:15', 'venue_name'=>'Oval'])['fixture'];
        $side = $this->api('FL-180', '/api/teams', $team+['sport'=>'football', 'squad_size'=>16,
            'equipment_set'=>'full_match_kit'])['team']['id'];
        $holder = $this->api('FL-180', '/api/players', $player+['team_id'=>$side, 'member_ref'=>'M01',
            'preferred_size'=>'L', 'preferred_number'=>7])['player']['id'];
        $stock = $this->api('FL-180', '/api/stock', ['item_code'=>'KIT7', 'team_id'=>$side, 'item_type'=>'jersey',
            'label'=>'Match jersey 7', 'jersey_number'=>7, 'size_code'=>'L', 'condition_grade'=>'new'])['stock']['id'];
        $revise = function () use ($fixture, $day): void {
            $new = $this->api('FL-171', '/api/fixtures/'.$fixture['id'], ['version'=>$fixture['version'],
                'fixture_date'=>$day(11)], method:'PATCH')['fixture'];
            self::assertSame($fixture['id'], $new['id']);
            self::assertSame($day(11), $new['fixture_date']);
            self::assertGreaterThan($fixture['version'], $new['version']);
        };
        $this->ownerReview('C222', 'FL-171', 'FL-180', ['confirmedSupplemental'=>true], $stock, $revise);
        self::assertSame(0, $this->value('FL-180', 'SELECT COUNT(*) FROM issues'));
        $issue = fn() => $this->api('FL-180', '/api/issues', ['stock_id'=>$stock, 'player_id'=>$holder,
            'issued_date'=>$today, 'due_return_date'=>$day(12), 'condition_out'=>'new'], 'issue-kit-7')['issue'];
        $first = $issue();
        self::assertSame($first['id'], $issue()['id']);
        self::assertSame($holder, $first['player_id']);
        self::assertSame(1, $this->value('FL-180', 'SELECT COUNT(*) FROM issues'));
        self::assertSame('issued', $this->value('FL-180', 'SELECT status FROM stock'));
        $returned = $this->api('FL-180', '/api/issues/'.$first['id'].'/return', ['returned_date'=>gmdate('Y-m-d'),
            'condition_in'=>'good', 'wash_required'=>false]);
        self::assertSame('available', $returned['stock']['status']);
        $asset = $this->registerAsset('KIT7', 'Match jersey 7');
        $count = $this->api('FL-243', '/api/stocktakes', ['title'=>'Jersey check', 'location_id'=>$asset['location_id']])['stocktake'];
        $this->ownerReview('C231', 'FL-180', 'FL-243', ['confirmedAsset'=>true, 'checkPeriodConfirmed'=>true],
            $asset['id'].'/'.$count['id']);
        self::assertSame(0, $this->value('FL-243', 'SELECT COUNT(*) FROM counts'));
    }
}
