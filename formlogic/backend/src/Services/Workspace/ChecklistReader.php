<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Read-only FL-248 preparation. Active published checklist versions only.
 * No run mutation, completion, exception resolution, work sign-off or edits
 * to historic answers. Local template selection is distinct from the source.
 */
final class ChecklistReader extends ReviewedReader
{
    public function read(string $id,string $op,array $c,array $selected): array
    {
        $entry=$this->verifyContext($id,$op,$c,$selected);
        PolicyFailure::check($entry['destination']==='FL-248' && ($c['mapped_record']??null)===$c['record']
            && ($c['duplicates_checked']??null)===true,'missing_mapping',409);
        $template=self::mapping($c,'checklist_ref');
        $r=$this->snapshot($c['source_install'],static fn(PDO $db)=>self::source($db,$id,$c));
        PolicyFailure::check((string)$r['subject']===($c['mapped_subject']??null),'stale_mapping',409);
        if (in_array($id,['C085','C228'],true)) {
            // The cleaning queue lacks a due date. Reset timetables only
            // contain a day. Require explicit source scheduling evidence.
            $plan=$c['approved_schedule']??null;
            PolicyFailure::check(is_array($plan) && ($plan['record']??null)===$c['record']
                && ($plan['version']??null)===$c['version'] && ($plan['source']??null)===$c['source_install']
                && ($plan['confirmed']??null)===true && ($plan['zone']??null)===($c['zone']??null)
                && is_string($plan['day']??null) && is_string($plan['time']??null),'schedule_required',409);
            $clock=self::clock($plan['day'],$plan['time'],$c);
            PolicyFailure::check($clock->getTimestamp()>time() && ($id==='C085'?$plan['day']>=$r['day']:$plan['day']===$r['day']),
                'schedule_required',409);
            $r['day']=$plan['day'];
            $r['scheduled_at']=self::instant($clock);
        }
        if ($id==='C251') {
            $clock=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z',$r['started_at'],new DateTimeZone('UTC'));
            PolicyFailure::check($clock && $clock->format('Y-m-d\TH:i:s\Z')===$r['started_at']
                && is_int($r['target_minutes']) && $r['target_minutes']>=1 && $r['target_minutes']<=1440
                && in_array($c['zone']??null,DateTimeZone::listIdentifiers(),true),'invalid_window',409);
            $due=$clock->setTimestamp($clock->getTimestamp()+60*$r['target_minutes'])->setTimezone(new DateTimeZone($c['zone']));
            $r['day']=$due->format('Y-m-d');
            $r['due_at']=self::instant($due);
        }
        $this->snapshot($c['destination_install'],static fn(PDO $db)=>self::one($db,
            "SELECT 1 FROM templates t JOIN branches b ON b.id=t.branch_id JOIN versions v ON v.id=t.active_version_id AND v.template_id=t.id
                WHERE t.id=? AND t.version=? AND v.id=? AND v.version=? AND v.version_no=t.current_version_no
                  AND t.status='active' AND b.status='active' AND v.status='published' AND v.is_locked=1 AND v.item_count>0
                  AND v.effective_from<=? AND t.is_demo=0 AND v.is_demo=0 AND b.is_demo=0
                  AND t.is_internal=0 AND b.is_internal=0 AND v.is_internal=0
                  AND NOT EXISTS (SELECT 1 FROM runs r WHERE r.template_id=t.id AND r.run_date=? AND r.status<>'cancelled')",
            [$template['value'],$template['revision'],$c['published_version']??'',$c['published_revision']??0,$r['day'],$r['day']],
            'checklist_unavailable'));
        $bindings=$facts=$local=[];
        foreach ($selected as $key) {
            if ($key==='checklist_ref') {
                $bindings[$key]=['class'=>'document','origin'=>'local'];
                $local[$key]=$template;
            } elseif ($key==='priority_code') {
                $bindings[$key]=['class'=>'status','origin'=>'local','values'=>['low','medium','high','critical']];
                $local[$key]=self::mapping($c,$key);
            } elseif ($key==='trial_ref') {
                $bindings[$key]=['class'=>'alias','origin'=>'source','as_alias'=>true];
                $facts[$key]=self::alias($c,$key,$r[$key]);
            } elseif (str_ends_with($key,'_at')) {
                $bindings[$key]=['class'=>'instant','origin'=>'source'];
                $facts[$key]=$r[$key];
            } elseif (str_ends_with($key,'_date')) {
                $bindings[$key]=['class'=>'date','origin'=>'source'];
                $facts[$key]=$r['day'];
            } else {
                $bindings[$key]=['class'=>in_array($key,['site_ref','room_ref','section_ref'],true)?'site':'document','origin'=>'source'];
                $facts[$key]=(string)$r[$key];
            }
        }
        $compiled=FieldContract::fromDesign($entry,RouteCatalogue::types(),$bindings,$selected);
        return RoutePolicy::project($compiled,$op,$c,$selected,$facts,$local)['source'];
    }

    private static function source(PDO $db,string $id,array $c): array
    {
        $query=match ($id) {
            'C085'=>"SELECT i.unit_id AS unit_ref,i.id AS inspection_ref,i.unit_id AS subject,a.move_out_date AS day
                FROM inspections i JOIN units u ON u.id=i.unit_id JOIN agreements a ON a.id=i.agreement_id AND a.unit_id=u.id
                WHERE i.id=? AND i.version=? AND i.inspection_type='vacate_cleaning' AND i.status='pending'
                  AND a.status='vacated' AND a.move_out_date<>'' AND u.status='awaiting_cleaning'
                  AND i.is_demo=0 AND a.is_demo=0 AND u.is_demo=0",
            'C228'=>"SELECT r.section_id AS section_ref,r.section_id AS subject,r.scheduled_date AS day
                FROM resets r JOIN sections s ON s.id=r.section_id AND s.wall_id=r.wall_id JOIN walls w ON w.id=s.wall_id
                WHERE r.id=? AND r.version=? AND r.status='scheduled' AND s.status='active' AND w.status='active'
                  AND r.is_demo=0 AND s.is_demo=0 AND w.is_demo=0",
            'C251'=>"SELECT r.room_id AS room_ref,r.session_id AS session_ref,r.room_id AS subject,r.started_at,r.target_minutes
                FROM resets r JOIN rooms u ON u.id=r.room_id JOIN sessions s ON s.id=r.session_id AND s.room_id=r.room_id
                WHERE r.id=? AND r.version=? AND r.status='in_progress' AND s.status='completed' AND u.status='needs_reset'
                  AND r.is_demo=0 AND s.is_demo=0 AND u.is_demo=0",
            'C290'=>"SELECT t.id AS trial_ref,t.id AS subject,d.rollout_date AS day FROM trials t
                JOIN suggestions s ON s.id=t.suggestion_id JOIN decisions d ON d.trial_id=t.id AND d.suggestion_id=s.id
                WHERE t.id=? AND t.version=? AND t.status='adopted' AND s.status='adopted' AND d.outcome='adopted'
                  AND d.rollout_date<>'' AND d.rollout_date>=d.decided_date AND d.decided_date>=t.start_date
                  AND EXISTS (SELECT 1 FROM results o WHERE o.trial_id=t.id AND o.status='active' AND o.is_demo=0
                    AND o.is_internal=0 AND o.observed_date BETWEEN t.start_date AND d.decided_date)
                  AND s.is_demo=0 AND d.is_demo=0 AND t.is_demo=0 AND t.is_internal=0 AND s.is_internal=0 AND d.is_internal=0",
            'C308'=>"SELECT p.site_id AS site_ref,p.unit_id AS unit_ref,p.unit_id AS subject,p.next_service_due AS day
                FROM placements p JOIN sites s ON s.id=p.site_id JOIN units u ON u.id=p.unit_id
                JOIN visits v ON v.placement_id=p.id AND v.unit_id=u.id AND v.site_id=s.id AND v.scheduled_date=p.next_service_due
                WHERE p.id=? AND p.version=? AND p.status='active' AND s.status='active' AND u.status='on_site'
                  AND v.status='scheduled' AND v.is_demo=0 AND p.is_demo=0 AND u.is_demo=0 AND s.is_demo=0
                  AND (v.is_revisit=0 OR EXISTS (SELECT 1 FROM visits x JOIN exceptions e ON e.visit_id=x.id
                    WHERE x.id=v.parent_visit_id AND x.status='blocked' AND x.placement_id=p.id AND e.revisit_visit_id=v.id
                    AND e.revisit_completed=0 AND x.is_demo=0 AND e.is_demo=0))",
            'C337'=>"SELECT r.requested_site_id AS site_ref,r.id AS request_ref,r.requested_site_id AS subject,b.check_in_date AS day
                FROM requests r JOIN bookings b ON b.id=r.booking_id AND b.guest_id=r.guest_id JOIN sites s ON s.id=r.requested_site_id
                WHERE r.id=? AND r.version=? AND r.request_type='specific_site' AND r.status='pending'
                  AND b.status='confirmed' AND s.status='active' AND b.site_id<>s.id
                  AND b.rig_length_cm>s.max_length_cm AND s.max_length_cm>0 AND r.is_demo=0 AND s.is_demo=0 AND b.is_demo=0",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
        return self::one($db,$query,[$c['record'],$c['version']],'checklist_not_required');
    }
}
