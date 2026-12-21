<?php
declare(strict_types=1);
namespace FormLogic\Services\Suites;

use FormLogic\Services\NativeAppService;
use PDO;

/** Owner-visible dates only. Never return client details, employee names, notes or amounts. */
final class SuiteSchedule
{
    // Fixed, release-reviewed tables. No request or installed package can supply SQL.
    public const SOURCES = [
        'S01'=>[[1,'bookings','start_date',"status IN ('confirmed','active')",'Hire starts']],
        'S02'=>[[15,'visits','scheduled_date',"status='scheduled'",'Service visit']],
        'S03'=>[[28,'defects','due_date',"status IN ('open','assigned','reopened')",'Defect due']],
        'S04'=>[[35,'departures','departure_date',"status IN ('planning','loading')",'Freight departure']],
        'S05'=>[[41,'bookings','booking_date',"status='booked'",'Detail booking']],
        'S06'=>[[28,'defects','due_date',"status IN ('open','assigned','reopened')",'Rectification due']],
        'S07'=>[[63,'departures','departure_date',"status IN ('scheduled','boarding')",'Tour departure']],
        'S08'=>[[71,'batches','bake_date',"status IN ('planned','mixing','proofing')",'Bake day']],
        'S09'=>[[244,'orders','hold_until_date',"is_internal=0 AND status IN ('packed_ready','staged')",'Collection hold ends']],
        'S10'=>[[91,'orders','due_date',"status IN ('planned','in_progress')",'Production due']],
        'S11'=>[[102,'picks','pick_date',"status='allocated'",'Harvest allocation']],
        'S12'=>[[111,'actions','due_date',"status IN ('open','in_progress','blocked')",'Shift action due']],
        'S13'=>[[97,'orders','scheduled_date',"status IN ('open','awaiting_parts')",'Repair scheduled']],
        'S14'=>[[131,'stays','check_in_date',"status='booked'",'Boarding check-in']],
        'S15'=>[[148,'visits','visit_date',"status='scheduled'",'Scheduled visit']],
        'S16'=>[[151,'appointments','service_date',"status='scheduled'",'Barber appointment'],
                [158,'blocks','block_date',"status='booked'",'Space reserved']],
        'S17'=>[[164,'refresher_groups','scheduled_date',"status='planned'",'Refresher session']],
        'S18'=>[[171,'fixtures','fixture_date',"status IN ('scheduled','squad_published')",'Fixture']],
        'S19'=>[[182,'assignments','shift_date',"status='confirmed'",'Confirmed volunteer shift']],
        'S20'=>[[193,'shows','show_date',"status='confirmed'",'Confirmed show']],
        'S21'=>[[203,'tasks','due_date',"status IN ('todo','in_progress')",'Studio task due']],
        'S22'=>[[212,'domains','provider_renewal_date',"status='active'",'Domain renewal']],
        'S23'=>[[224,'milestones','approved_due_date',"is_internal=0 AND status IN ('planned','in_progress','revisions_requested')",'Milestone due']],
        'S24'=>[[231,'shifts','shift_date',"is_internal=0 AND status='published'",'Published shift']],
        'S25'=>[[241,'requests','due_date',"is_internal=0 AND status='open'",'Client request due']],
    ];

    public static function days(PDO $db, string $suite, int $index): array
    {
        [, $table, $column, $where] = self::SOURCES[$suite][$index];
        $db->exec('PRAGMA query_only=ON');
        return $db->query("SELECT $column AS day, COUNT(*) AS total FROM $table
            WHERE is_demo=0 AND ($where) AND $column BETWEEN date('now') AND date('now','+90 days')
            AND $column=date($column,'+0 days') GROUP BY $column ORDER BY $column LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function upcoming(NativeAppService $native, string $suite, array $apps, array $verified): array
    {
        if (NativeAppService::hasSandboxRootOverrides()) return [];
        $items=[];
        foreach (self::SOURCES[$suite] ?? [] as $i=>[$number,,,,$label]) {
            $key=sprintf('FL-%03d',$number);
            if (empty($verified[$key])) continue;
            $app=$apps[$key]['appId'];
            try {
                if (!$native->hasManagedDatabase($app)) continue;
                $days=$native->withDatabase($app, static fn(PDO $db)=>self::days($db,$suite,$i),requirePrimary:true);
                foreach ($days as $day) {
                    $items[]=['date'=>$day['day'],'appId'=>$app,'label'=>$label.($day['total']>1?' × '.$day['total']:'')];
                }
            } catch (\Throwable) {
                // A guest needs repair. Its schedule is unknown, never a declaration of availability.
                continue;
            }
        }
        usort($items,static fn($a,$b)=>strcmp($a['date'],$b['date']));
        return array_slice($items,0,5);
    }
}
