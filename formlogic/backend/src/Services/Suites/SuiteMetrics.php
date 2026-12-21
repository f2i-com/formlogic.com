<?php
declare(strict_types=1);
namespace FormLogic\Services\Suites;

use FormLogic\Services\NativeAppService;
use FormLogic\Services\Workspace\MiningAdapter;
use PDO;

/**
 * Owner-only, read-only counts. The SQL is entirely host-owned. Each result
 * concerns one independently installed database and never confers a grant.
 * A metric whose business meaning needs additional choices has no fallback.
 */
final class SuiteMetrics
{
    /** Each entry is [logical number, table, filter, precise scope, optional aggregate]. */
    public static function definitions(): array
    {
        $staff = "status='published' AND is_internal=0 AND required_headcount >
            (SELECT COUNT(*) FROM assignments a WHERE a.shift_id=shifts.id AND a.is_demo=0 AND a.status='active')";
        return [
            'S01'=>[
                [1,'asset_units',"status='available' AND EXISTS(SELECT 1 FROM assets a WHERE a.id=asset_id AND a.status='active' AND a.is_demo=0)",'Serialised units marked available'],
                [1,'asset_units',"status='maintenance'",'Serialised units still in maintenance'],
                [33,'runs',"status IN ('planned','dispatched')",'Planned or dispatched runs'],
            ],
            'S02'=>[
                [15,'quotes',"status='sent'",'Sent quotes'],
                [15,'rounds',"status='active' AND trim(coalesce(assigned_cleaner,''))=''",'Active rounds without a cleaner'],
                [234,'jobs',"status='active' AND is_internal=0 AND budget_hours_hundredths>0 AND
                    budget_hours_hundredths < (SELECT SUM(hours_hundredths) FROM entries e WHERE e.job_id=jobs.id AND e.is_demo=0
                    AND e.is_internal=0 AND e.status IN ('approved','exported'))",'Active jobs above budgeted hours using approved time only'],
            ],
            'S03'=>[
                [21,'choices',"status='revision_requested'",'Selection revisions requested'],
                [21,'choices',"status IN ('approved','frozen')",'Approved or frozen choices'],
                [28,'defects',"status<>'accepted_closed'",'Defects without accepted closure'],
            ],
            'S04'=>[
                [36,'bookings',"status NOT IN ('cancelled','departed') AND EXISTS (SELECT 1 FROM bookings b WHERE
                    b.id<>bookings.id AND b.is_demo=0 AND b.bay_id=bookings.bay_id AND b.booking_date=bookings.booking_date
                    AND b.status NOT IN ('cancelled','departed') AND b.start_min<bookings.end_min AND b.end_min>bookings.start_min)",'Bookings overlapping another booking in the same bay'],
                [37,'movements',"lower(trim(unit_label)) IN ('pallet','pallets')",'Positive pallet balances by account and container type','pallets'],
                [40,'discrepancies',"status='active' AND discrepancy_type='damage'",'Deliveries with active damage claims','COUNT(DISTINCT delivery_id)'],
            ],
            'S05'=>[
                [43,'offers',"status IN ('open','countered')",'Open or countered offers'],
                [41,'bookings',"status IN ('booked','in_progress','inspected')",'Active detailing bookings'],
                [49,'lots','1','Registered lots'],
            ],
            'S06'=>[
                [53,'inspection_items',"agent_recorded_at IS NOT NULL AND (is_clean=0 OR is_undamaged=0 OR is_working=0)",'Recorded items with an exception'],
                [52,'actions',"status IN ('open','in_progress')",'Outstanding committee actions'],
                [23,'packages',"status='awarded'",'Awarded work packages'],
            ],
            'S07'=>[
                [64,'services',"status='planned'",'Planned itinerary services'],
                [69,'vouchers',"status IN ('referred','pending_operator_confirmation')",'Vouchers awaiting a response'],
                [66,'sailings',"weather_status='weather_hold' AND status='open'",'Open sailings on weather hold'],
            ],
            'S08'=>[
                [71,'batches',"status IN ('planned','mixing','proofing')",'Unbaked batches'],
                [244,'orders',"is_internal=0 AND status IN ('pending_pack','packed_ready','staged')",'Orders not collected'],
                [71,'packs',"status IN ('pending','packed')",'Packs awaiting dispatch'],
            ],
            'S09'=>[
                [87,'requests',"status NOT IN ('collected','cancelled','archived') AND qty_requested>qty_collected",'Uncollected requests'],
                [244,'orders',"is_internal=0 AND status IN ('packed_ready','staged')",'Ready or staged orders'],
                [247,'requests',"status='open' AND review_stage IN ('received','awaiting_return','under_inspection')",'Requests before a decision'],
            ],
            'S10'=>[
                [91,'orders',"status='in_progress'",'In-progress work orders'],
                [100,'holds',"status='active'",'Gauges on active hold','COUNT(DISTINCT gauge_id)'],
                [94,'outputs',"status='released'",'Released output batches'],
            ],
            'S11'=>[
                [102,'picks',"status='picked'",'Picked bins ahead of receipt'],
                [94,'outputs',"status='released'",'Released output batches'],
                [98,'waves',"status IN ('released','in_progress')",'Released or open picking waves'],
            ],
            'S12'=>[
                [111,'actions',"status IN ('open','in_progress','blocked')",'Unresolved shift actions'],
                [117,'events',"status IN ('open','verified')",'Closed intervals by asset clipped to site shifts','downtime'],
                [113,'rebuilds',"status='open'",'Open rebuild assessments and work'],
            ],
            'S13'=>[
                [130,'items',"status='intake'",'Items at intake'],
                [130,'items',"status='in_repair'",'Items under repair'],
                [130,'items',"status='released'",'Released items'],
            ],
            'S14'=>[
                [131,'stays',"status='booked'",'Booked stays before check-in'],
                [245,'openings',"status IN ('open','offers_sent') AND slot_date>=date('now')",'Unfilled openings from today UTC'],
                [131,'turnovers',"status='recorded'",'Recorded enclosure turnovers'],
            ],
            'S15'=>[
                [142,'loans',"status='active'",'Active loans'],
                [142,'returns',"status='awaiting_review'",'Missing items at pending intake','SUM(missing_accessories_count)'],
                [148,'visits',"status='delivered_open'",'Deliveries without final completion'],
            ],
            'S16'=>[
                [158,'spaces',"status='active' AND space_type='styling_chair' AND NOT EXISTS
                    (SELECT 1 FROM blocks b WHERE b.space_id=spaces.id AND b.status='booked' AND b.is_demo=0 AND b.block_date=date('now'))",
                    'Active chairs without a booked block today UTC. Check availability before reserving'],
                [245,'openings',"status='open' AND slot_date>=date('now')",'Open slots from today UTC'],
                [152,'estimates',"status IN ('sent','revision_requested')",'Design estimates awaiting approval'],
            ],
            'S17'=>[
                [164,'requirements',"status='active' AND EXISTS (SELECT 1 FROM staff s WHERE s.role_id=requirements.role_id
                    AND s.status='active' AND s.is_demo=0 AND NOT EXISTS(SELECT 1 FROM evidence e WHERE e.skill_id=requirements.skill_id
                    AND e.staff_id=s.id AND e.is_demo=0 AND e.status IN ('recorded','reviewed')))",'Requirements with at least one missing staff record'],
                [167,'entries',"status='submitted'",'Submitted apprenticeship entries'],
                [169,'sessions',"status='scheduled' AND session_date>=date('now')",'Scheduled sessions from today UTC'],
            ],
            'S18'=>[
                [171,'fixtures',"status IN ('scheduled','squad_published') AND fixture_date>=date('now')",'Fixtures from today UTC'],
                [181,'renewals',"status='pending'",'Pending membership renewals'],
                [180,'issues',"status='issued'",'Outstanding issue records'],
            ],
            'S19'=>[
                [182,'shifts',"status='published' AND required_volunteers>(SELECT COUNT(*) FROM assignments a
                    WHERE a.shift_id=shifts.id AND a.is_demo=0 AND a.status IN ('confirmed','checked_in','completed'))",'Shifts below confirmed capacity'],
                [186,'allocations',"status='active'",'Distinct plots with active allocations','COUNT(DISTINCT plot_id)'],
                [185,'actions',"status IN ('open','in_progress')",'Unclosed committee actions'],
            ],
            'S20'=>[
                [193,'shows',"status='confirmed' AND show_date>=date('now')",'Confirmed shows from today UTC'],
                [194,'calls',"status='scheduled' AND ack_status IN ('declined','pending')",'Scheduled calls without acknowledgement'],
                [219,'events',"status IN ('scheduled','in_prep','attention_required')",'AV events awaiting readiness'],
            ],
            'S21'=>[
                [205,'briefs',"status='intake'",'Briefs at intake'],
                [205,'extras',"status IN ('draft','quoted')",'Extras not yet approved'],
                [207,'pickups',"status='open'",'Open pickup requests'],
            ],
            'S22'=>[
                [211,'tickets',"is_internal=0 AND status IN ('open','in_progress','awaiting_client')",'Unresolved support tickets'],
                [212,'services',"status='active' AND provider_renewal_date BETWEEN date('now') AND date('now','+30 days')",'Provider renewals in the next 30 days UTC'],
                [211,'entries',"is_internal=0 AND status='logged' AND coalesce(ticket_id,'')=''",'Logged time entries without ticket'],
            ],
            'S23'=>[
                [224,'milestones',"is_internal=0 AND status IN ('planned','in_progress','revisions_requested') AND approved_due_date<=date('now')",'Milestones due through today UTC'],
                [224,'milestones',"is_internal=0 AND status='submitted'",'Milestones awaiting a decision'],
                [224,'projects',"approved_variation_cents<>0 AND status IN ('active','completed')",'Projects with a nonzero approved budget variation'],
            ],
            'S24'=>[
                [231,'shifts',$staff,'Published shifts under assigned headcount'],
                [232,'placements',"is_internal=0 AND status='confirmed'",'Confirmed placements'],
                [234,'timesheets',"is_internal=0 AND status IN ('submitted','partially_approved')",'Submitted or partially approved timesheets'],
            ],
            'S25'=>[
                [246,'agreements',"is_internal=0 AND status='active' AND end_date BETWEEN date('now') AND date('now','+30 days')",'Active agreements ending within 30 days UTC'],
                [242,'quotes',"is_internal=0 AND status='accepted'",'Accepted quotes'],
                [250,'reviews',"is_internal=0 AND status='finalised' AND largest_variance_cents<>0",'Finalised reviews with a nonzero variance'],
            ],
        ];
    }

    public function __construct(private NativeAppService $native) {}

    public static function query(string $suite, int $index): string
    {
        $d = self::definitions()[$suite][$index] ?? throw new SuiteFailure('metric_unavailable');
        [, $table,$filter] = $d;
        $measure = $d[4] ?? 'COUNT(*)';
        if ($measure === 'pallets') {
            return "SELECT SUM(MAX(balance,0)) FROM (SELECT SUM(net_delta) AS balance FROM movements
                WHERE is_demo=0 AND ($filter) GROUP BY account_id,container_id)";
        }
        if ($measure === 'downtime') {
            return "SELECT asset_id,start_at,end_at FROM events WHERE is_demo=0 AND ($filter)
                AND coalesce(end_at,'')<>'' ORDER BY start_at LIMIT 501";
        }
        return "SELECT CASE WHEN EXISTS(SELECT 1 FROM $table WHERE is_demo=0) THEN coalesce($measure,0)
            ELSE NULL END FROM $table WHERE is_demo=0 AND ($filter)";
    }

    private static function measure(PDO $db, string $id, int $i): int|string
    {
        $db->exec('PRAGMA query_only=ON');
        $db->beginTransaction();
        try {
            $query = $db->query(self::query($id,$i));
            if ($id==='S12' && $i===1) {
                $events = $query->fetchAll(PDO::FETCH_ASSOC);
                if (!$events) return 'No records yet';
                $shifts = $db->query("SELECT shift_code,start_at,end_at FROM shifts WHERE is_demo=0 AND status<>'cancelled'
                    ORDER BY start_at LIMIT 501")->fetchAll(PDO::FETCH_ASSOC);
                if (!$shifts || count($events)>500 || count($shifts)>500) return 'Unavailable';
                $groups = [];
                foreach ($events as $event) $groups[$event['asset_id']][] = $event;
                $total = 0;
                foreach ($groups as $group) {
                    $duration = MiningAdapter::downtime($group,$shifts);
                    if ($duration===null) return 'Unavailable';
                    $total += array_sum($duration);
                }
                return $total;
            }
            $result = $query->fetchColumn();
            return is_int($result) ? $result : 'No records yet';
        } finally {
            $db->rollBack();
        }
    }

    public function tiles(array $spec, array $apps, array $pick, bool $active): array
    {
        $defs = self::definitions()[$spec['id']];
        $pins = SuitePackage::pins();
        $values = [];
        foreach ($spec['tiles'] as $i=>$label) {
            $d = $defs[$i];
            $tile = ['label'=>ucfirst($label),'value'=>'Unavailable'];
            if ($d) {
                $logical = sprintf('FL-%03d',$d[0]);
                $tile['scope'] = $d[3];
                $app = $apps[$logical] ?? null;
                if (isset($pick['apps'][$logical]) && !$app) $tile['value'] = 'Access required';
                if ($active && $app) {
                    $id = $app['appId'];
                    try {
                        $pin = $pins[$app['slug']] ?? null;
                        $project = $this->native->get($id);
                        $verified = $pin && $project && $pin['version']===$app['version']
                            && hash_equals($pin['project'],SuitePackage::projectDigest($project));
                        if (!$verified && $spec['id']==='S12') {
                            $instance = (new MiningAdapter($this->native))->describe($id);
                            $verified = $instance['ready'] && $instance['version']===$app['version'] && $instance['site']===$pick['site'];
                        }
                        if ($verified && !NativeAppService::hasSandboxRootOverrides() && $this->native->hasManagedDatabase($id)) {
                            $tile['value'] = $this->native->withDatabase($id,
                                static fn(PDO $db)=>self::measure($db,$spec['id'],$i),requirePrimary:true);
                        }
                    } catch (\Throwable) {
                        // Each tile can fail independently. Never infer a count from a denied or failed read.
                        $tile['value'] = 'Unavailable';
                    }
                }
            }
            $values[] = $tile;
        }
        return $values;
    }
}
