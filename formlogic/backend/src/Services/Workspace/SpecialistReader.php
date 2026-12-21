<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/**
 * Disabled-by-default reviewed source queries. No controller, guest mutation,
 * implicit permission or persistence. Only a trusted host may construct the
 * context, including the selected document, pair, aliases and approved zone.
 * Rebuild that context for each read. Results are review cards only.
 */
final class SpecialistReader extends ReviewedReader
{
    /** @return list<array<string,mixed>> */
    public function read(string $id,string $operation,array $context,array $selected): array
    {
        $entry=$this->verifyContext($id,$operation,$context,$selected);
        $local=$this->localValues($id,$context);
        $facts=$this->native->withDatabase($context['source_install'],static function(PDO $db) use ($id,$context) {
            $db->exec('PRAGMA query_only=ON');
            $db->beginTransaction();
            try {
                return match ($id) {
                    'C242'=>self::meals($db,$context),
                    'C292'=>[self::absence($db,$context)],
                    'C229'=>[self::fixture($db,$context)],
                    'C201'=>[self::deadline($db,$context)],
                    'C274'=>[self::matter($db,$context)],
                    'C279'=>[self::release($db,$context)],
                    'C283'=>[self::plannedShift($db,$context)],
                    default=>throw new PolicyFailure('unknown_contract',422),
                };
            } finally { $db->rollBack(); }
        },requirePrimary:true);
        $compiled=FieldContract::fromDesign($entry,RouteCatalogue::types(),self::bindings($id,$context),$selected);
        $results=[];
        if ($id==='C242') $context['aggregates_safe']=true; // verified by meals(), never trust caller counts
        foreach ($facts as $fact) {
            $results[]=RoutePolicy::project($compiled,$operation,$context,$selected,$fact,$local)['source'];
        }
        return $results;
    }

    /** These references have no source field. Verify them locally, never transmit them. */
    private function localValues(string $route,array $c): array
    {
        $key=match($route) { 'C283'=>'job_ref','C229'=>'venue_ref',default=>null };
        if ($key===null) return [];
        $m=$c['local'][$key]??null;
        PolicyFailure::check(is_array($m) && ($m['authority']??null)===$c['destination_install']
            && is_string($m['value']??null) && is_int($m['revision']??null) && $m['revision']>0
            && ($c['local_revisions'][$key]??null)===$m['revision']
            && ($c['mapped_record']??null)===$c['record'],'missing_mapping',409);
        if ($key==='job_ref') {
            $this->native->withDatabase($c['destination_install'],static function (PDO $db) use ($m) {
                $db->exec('PRAGMA query_only=ON');
                $stmt=$db->prepare("SELECT 1 FROM jobs WHERE id=? AND version=? AND status='active' AND is_internal=0 AND is_demo=0");
                $stmt->execute([$m['value'],$m['revision']]);
                PolicyFailure::check((bool)$stmt->fetchColumn(),'missing_mapping',409);
            },requirePrimary:true);
        }
        return [$key=>$m];
    }

    private static function bindings(string $id,array $c): array
    {
        $alias=['class'=>'alias','origin'=>'source','as_alias'=>true];
        $token=['class'=>'alias','origin'=>'source'];
        $date=['class'=>'date','origin'=>'source'];
        $instant=['class'=>'instant','origin'=>'source'];
        $window=['class'=>'window','origin'=>'source'];
        return match ($id) {
            'C242'=>['event_ref'=>$alias,'meal_code'=>['class'=>'status','origin'=>'source','values'=>$c['meal_codes']],
                'portions_count'=>['class'=>'aggregate','origin'=>'source','min'=>5,'max'=>1000000]],
            'C292'=>['worker_ref'=>$alias,'start_at'=>$window,'end_at'=>$window,'unavailable_flag'=>['class'=>'availability','origin'=>'source']],
            'C229'=>['fixture_ref'=>['class'=>'document','origin'=>'source'],'team_ref'=>['class'=>'item','origin'=>'source'],
                'start_at'=>$instant,'venue_ref'=>['class'=>'site','origin'=>'local']],
            'C201'=>['case_token'=>$token,'due_date'=>$date],
            'C274'=>['matter_token'=>$token,'opened_date'=>$date],
            'C279'=>['deal_token'=>$token,'release_ref'=>$alias,'approved_at'=>$instant],
            'C283'=>['worker_ref'=>$alias,'shift_ref'=>$alias,'job_ref'=>['class'=>'item','origin'=>'local'],
                'start_at'=>$window,'end_at'=>$window],
            default=>throw new PolicyFailure('unknown_contract',422),
        };
    }

    private static function fixture(PDO $db,array $c): array
    {
        $row=self::selectedRow($db,"SELECT f.id,f.version,f.match_date,f.start_time,f.home_team_id,f.away_team_id
            FROM fixtures f JOIN seasons s ON f.season_id=s.id
            JOIN teams h ON h.id=f.home_team_id AND h.season_id=f.season_id
            JOIN teams a ON a.id=f.away_team_id AND a.season_id=f.season_id
            WHERE f.id=? AND f.status='scheduled' AND f.has_dispute=0 AND f.is_demo=0
              AND h.id<>a.id AND h.status='active' AND a.status='active' AND h.is_demo=0 AND a.is_demo=0
              AND s.is_demo=0 AND s.status='active' AND f.match_date BETWEEN s.start_date AND s.end_date",$c);
        PolicyFailure::check(in_array($c['team']??null,[$row['home_team_id'],$row['away_team_id']],true),'unmapped_record',409);
        return ['fixture_ref'=>$row['id'],'team_ref'=>$c['team'],
            'start_at'=>self::instant(self::clock($row['match_date'],$row['start_time'],$c))];
    }

    private static function deadline(PDO $db,array $c): array
    {
        $row=self::selectedRow($db,"SELECT r.version,r.due_date FROM requests r JOIN parties p ON p.id=r.party_id
            WHERE r.id=? AND r.status IN ('logged','checks_in_progress') AND r.is_demo=0
              AND p.status='active' AND p.is_demo=0 AND r.active_decision_id='' AND r.released_at=''
              AND r.due_date>=r.received_date AND NOT EXISTS (SELECT 1 FROM releases WHERE request_id=r.id)",$c);
        return ['case_token'=>self::alias($c,'case_token',$c['record']),'due_date'=>$row['due_date']];
    }

    private static function matter(PDO $db,array $c): array
    {
        $row=self::selectedRow($db,"SELECT m.version,m.opened_date FROM matters m JOIN enquiries e ON m.enquiry_id=e.id
            WHERE m.id=? AND m.status='open' AND m.ethical_wall_active=0 AND m.is_demo=0 AND m.conflict_clearance_ref<>''
              AND e.status='matter_opened' AND e.is_demo=0 AND e.is_internal=0 AND e.cleared_at<>'' AND e.screened_at<>''
              AND NOT EXISTS (SELECT 1 FROM matches WHERE enquiry_id=e.id AND status IN ('unresolved','conflict_confirmed'))
              AND NOT EXISTS (SELECT 1 FROM decisions WHERE enquiry_id=e.id AND status='recorded'
                    AND outcome IN ('conflict_declined','cleared_with_wall'))
              AND (EXISTS (SELECT 1 FROM decisions WHERE enquiry_id=e.id AND status='recorded' AND is_demo=0
                    AND decision_code=m.conflict_clearance_ref AND outcome IN ('cleared_no_conflict','cleared_waiver_obtained'))
                OR (m.conflict_clearance_ref='CLR-'||e.enquiry_code AND NOT EXISTS (SELECT 1 FROM matches WHERE enquiry_id=e.id)))",$c);
        return ['matter_token'=>self::alias($c,'matter_token',$c['record']),'opened_date'=>$row['opened_date']];
    }

    private static function release(PDO $db,array $c): array
    {
        $row=self::selectedRow($db,"SELECT r.version,r.interest_id,a.created_at AS approved_at
            FROM releases r JOIN approvals a ON a.id=r.approval_id AND a.interest_id=r.interest_id
              AND a.buyer_id=r.buyer_id AND a.listing_id=r.listing_id
            JOIN interests i ON i.id=r.interest_id AND i.buyer_id=r.buyer_id AND i.listing_id=r.listing_id
            WHERE r.id=? AND r.status='active' AND r.is_demo=0 AND r.is_internal=0 AND trim(r.released_by)<>''
              AND i.is_demo=0 AND i.is_internal=0 AND i.pack_access_status='approved' AND i.nda_status='verified'
              AND i.status IN ('pack_released','under_offer') AND a.status='active' AND a.decision='approved'
              AND a.nda_verified_snapshot=1 AND trim(a.approved_by)<>'' AND a.is_demo=0 AND a.is_internal=0
              AND a.approved_stage IN ('private_im','full_data_room') AND a.created_at<=r.released_at
              AND (r.expires_on IS NULL OR r.expires_on='' OR r.expires_on>=date('now'))
              AND (a.expires_on IS NULL OR a.expires_on='' OR a.expires_on>=date('now'))",$c);
        return ['deal_token'=>self::alias($c,'deal_token',$row['interest_id']),
            'release_ref'=>self::alias($c,'release_ref',$c['record']),'approved_at'=>['value'=>$row['approved_at'],'zone'=>'UTC']];
    }

    private static function plannedShift(PDO $db,array $c): array
    {
        $row=self::selectedRow($db,"SELECT a.version,a.employee_id,a.shift_id,s.shift_date,s.start_time,s.end_time,s.version AS shift_version
            FROM assignments a JOIN shifts s ON a.shift_id=s.id AND a.employee_id=s.assigned_employee_id
            JOIN employees e ON e.id=a.employee_id JOIN roles r ON r.id=s.role_id
            WHERE a.id=? AND a.status='active' AND a.is_demo=0 AND s.status='published' AND s.is_demo=0 AND s.is_internal=0
              AND s.duration_minutes>0 AND e.status='active' AND e.is_demo=0 AND e.is_internal=0
              AND r.status='active' AND r.is_demo=0",$c);
        PolicyFailure::check(($c['shift_version']??null)===$row['shift_version'],'stale_record',409);
        $start=self::clock($row['shift_date'],$row['start_time'],$c);
        $day=$row['end_time']<$row['start_time'] ? $start->modify('+1 day')->format('Y-m-d') : $row['shift_date'];
        $end=self::clock($day,$row['end_time'],$c);
        return ['worker_ref'=>self::alias($c,'worker_ref',$row['employee_id']),
            'shift_ref'=>self::alias($c,'shift_ref',$row['shift_id']),
            'start_at'=>self::instant($start),'end_at'=>self::instant($end)];
    }

    private static function selectedRow(PDO $db,string $sql,array $c): array
    {
        $q=$db->prepare($sql);
        $q->execute([$c['record']]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        PolicyFailure::check(count($rows)===1,'not_actionable',409);
        PolicyFailure::check($rows[0]['version']===$c['version'],'stale_record',409);
        return $rows[0];
    }

    /** Read totals only. The source schema has no final flag so require a designated issued snapshot. */
    private static function meals(PDO $db,array $c): array
    {
        $event=self::alias($c,'event_ref',$c['source_install']);
        PolicyFailure::check(($c['final_snapshot']??null)===$c['record'],'not_final',409);
        $minimum=$c['minimum_group']??null;
        PolicyFailure::check(is_int($minimum) && $minimum>=5 && is_array($c['meal_codes']??null),'aggregate_suppressed',409);
        $row=self::selectedRow($db,"SELECT version,confirmed_guests,meal_totals_json FROM venue_snapshots
            WHERE id=? AND is_demo=0 AND status='issued' AND rowid=(
                SELECT MAX(rowid) FROM venue_snapshots WHERE is_demo=0)",$c);
        // Reject superseded totals even between an RSVP change and the next snapshot.
        $live=$db->query("SELECT g.meal_id,m.meal_code,m.course_type,COUNT(*) AS n
            FROM guests g JOIN households h ON h.id=g.household_id
            LEFT JOIN meals m ON m.id=g.meal_id AND m.status='active' AND m.is_demo=0
            WHERE g.is_demo=0 AND g.status='active' AND g.rsvp_status='confirmed' AND h.status='active' AND h.is_demo=0
            GROUP BY g.meal_id LIMIT 1001")->fetchAll(PDO::FETCH_ASSOC);
        PolicyFailure::check(count($live)<=1000 && array_sum(array_column($live,'n'))===$row['confirmed_guests'],'superseded',409);
        $saved=json_decode($row['meal_totals_json'],true,12,JSON_THROW_ON_ERROR);
        PolicyFailure::check(is_array($saved) && array_is_list($saved),'superseded',409);
        $counts=[];
        foreach ($saved as $m) {
            PolicyFailure::check(is_string($m['meal_id']??null) && is_int($m['count']??null) && $m['count']>=0
                && !isset($counts[$m['meal_id']]),'superseded',409);
            $counts[$m['meal_id']]=[$m['count'],$m['meal_code']??null,$m['course_type']??null];
        }
        $out=[];
        foreach ($live as $group) {
            PolicyFailure::check(($counts[$group['meal_id']]??null)===[$group['n'],$group['meal_code'],$group['course_type']],
                'superseded',409);
            unset($counts[$group['meal_id']]);
            if ($group['course_type']!=='main' || $group['n']<$minimum
                || !in_array($group['meal_code'],$c['meal_codes'],true)) continue;
            $out[]=['event_ref'=>$event,'meal_code'=>$group['meal_code'],'portions_count'=>$group['n']];
        }
        foreach ($counts as $n) PolicyFailure::check($n[0]===0,'superseded',409);
        PolicyFailure::check($out!==[],'aggregate_suppressed',409);
        return $out;
    }

    private static function absence(PDO $db,array $c): array
    {
        $row=self::selectedRow($db,"SELECT d.version,d.member_id,p.start_date,p.end_date,p.leave_days_tenths
            FROM decisions d JOIN preferences p ON p.id=d.preference_id AND p.published_decision_id=d.id
            JOIN periods w ON w.id=d.period_id AND w.id=p.period_id
            JOIN members m ON m.id=d.member_id AND m.id=p.member_id
            JOIN teams t ON t.id=d.team_id AND t.id=p.team_id AND m.team_id=t.id
            WHERE d.id=? AND d.decision_stage='published' AND d.proposed_outcome='approved'
              AND p.published_status='approved' AND p.published_at=d.published_at AND trim(d.published_by)<>''
              AND w.status='published' AND w.publish_count>0 AND p.start_date>=w.start_date AND p.end_date<=w.end_date
              AND m.status IN ('active','on_leave') AND t.status='active'
              AND d.is_demo=0 AND p.is_demo=0 AND w.is_demo=0 AND m.is_demo=0 AND t.is_demo=0
              AND d.is_internal=0 AND p.is_internal=0 AND w.is_internal=0 AND m.is_internal=0 AND t.is_internal=0",$c);
        $start=self::clock($row['start_date'],'00:00',$c);
        $last=self::clock($row['end_date'],'00:00',$c);
        $end=$last->modify('+1 day');
        PolicyFailure::check($end>$start && $row['leave_days_tenths']===(int)$start->diff($end)->days*10,'partial_leave',409);
        return ['worker_ref'=>self::alias($c,'worker_ref',$row['member_id']),'start_at'=>self::instant($start),
            'end_at'=>self::instant($end),'unavailable_flag'=>true];
    }
}
