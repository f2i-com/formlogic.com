<?php
declare(strict_types=1);
namespace App\Handoff;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/** Separate induction, role-publication and roster-shortage scopes. No worker is offered or assigned. */
final class Staffing extends Rule
{
    private static function induction(PDO $db,string $key,array $input): array
    {
        self::keys($input,['starterCode','taskCode','taskVersion','assignmentCode','assignmentVersion',
            'confirmedRecipient','confirmedInduction']);
        self::ok($input['confirmedInduction']===true && $input['confirmedRecipient']===true);
        $r=self::one($db,"SELECT a.id,a.version,a.due_date,a.status,a.mentee_user_id,
            m.id match_id,m.version match_version,u.id mentee_id,u.version mentee_version,
            c.id cohort_id,c.version cohort_version,c.start_date,c.end_date
            FROM actions a JOIN matches m ON m.id=a.match_id AND m.cohort_id=a.cohort_id
            JOIN mentees u ON u.id=m.mentee_id AND u.cohort_id=a.cohort_id
            JOIN cohorts c ON c.id=a.cohort_id
            WHERE a.id=? AND a.category='induction_task' AND a.assignee_party='mentee'
            AND a.status IN ('open','in_progress') AND COALESCE(a.completed_at,'')=''
            AND a.mentee_user_id=m.mentee_user_id AND m.mentee_user_id=u.owner_user_id
            AND length(trim(u.owner_user_id))>0
            AND m.status='active' AND u.status='matched' AND c.status='active'
            AND a.is_internal=0 AND m.is_internal=0 AND u.is_internal=0 AND c.is_internal=0
            AND a.is_demo=0 AND m.is_demo=0 AND u.is_demo=0 AND c.is_demo=0",[$key]);
        $due=self::day($r['due_date']);
        self::ok($due>=gmdate('Y-m-d') && $due>=self::day($r['start_date']) && $due<=self::day($r['end_date']));
        $match=['user'=>$r['mentee_user_id'],'starter'=>self::ref($input['starterCode']),
            'task'=>self::ref($input['taskCode']),'version'=>self::positive($input['taskVersion']),
            'assignment'=>self::ref($input['assignmentCode']),'revision'=>self::positive($input['assignmentVersion'])];
        return ['facts'=>['starter_ref'=>$match['starter'],'action_ref'=>$key,'due_date'=>$due],
            'match'=>$match,'snapshot'=>[$r],'claim'=>$key];
    }

    private static function task(PDO $db,string $key,array $facts,array $match): array
    {
        $r=self::one($db,"SELECT t.id,t.version,t.status,t.task_code,t.due_date,t.department_queue,
            s.id starter_id,s.version starter_version,s.starter_code,s.owner_user_id,s.status starter_status,
            a.id assignment_id,a.version assignment_version,a.assignment_code,a.status assignment_status
            FROM tasks t JOIN starters s ON s.id=t.starter_id
            JOIN assignments a ON a.task_id=t.id AND a.starter_id=s.id AND a.department_queue=t.department_queue
            WHERE t.id=? AND t.category='induction_buddy' AND t.status IN ('pending','in_progress')
            AND s.status IN ('planned','in_preparation','ready_for_day_one','started')
            AND a.owner_user_id=t.owner_user_id AND t.owner_user_id=s.owner_user_id
            AND a.status IN ('assigned','accepted') AND length(trim(a.assignee_name))>0
            AND t.is_internal=0 AND s.is_internal=0 AND a.is_internal=0
            AND t.is_demo=0 AND s.is_demo=0 AND a.is_demo=0",[$key]);
        self::ok($r['owner_user_id']===$match['user'] && $r['starter_code']===$match['starter']
            && $r['assignment_code']===$match['assignment'] && $r['assignment_version']===$match['revision']
            && $r['task_code']===$match['task'] && $r['version']===$match['version']
            && $r['due_date']===$facts['due_date'] && $r['due_date']>=gmdate('Y-m-d'));
        return [$r];
    }

    private static function request(PDO $db,string $key): array
    {
        return self::one($db,"SELECT r.id,r.version,r.request_code,r.status,r.shift_date,r.start_time,r.end_time,
            r.shift_minutes,r.requested_positions,r.open_vacancies,r.filled_positions,
            s.id site_id,s.site_code,s.version site_version,c.id client_id,c.version client_version
            FROM requests r JOIN sites s ON s.id=r.site_id AND s.client_id=r.client_id
            JOIN clients c ON c.id=s.client_id
            WHERE r.id=? AND r.status IN ('open','partially_filled') AND r.open_vacancies>0
            AND r.is_demo=0 AND r.is_internal=0 AND s.is_demo=0 AND s.is_internal=0 AND c.is_demo=0
            AND s.status='active' AND c.status='active'",[$key]);
    }

    private static function role(PDO $db,string $key,array $input): array
    {
        self::keys($input,['publicationCode','publicationRevision','publishedAt','requestVersion','roleCode','roleVersion',
            'skillCode','skillVersion','requirementVersion','confirmedPublication','confirmedLookupOnly']);
        self::ok($input['confirmedPublication']===true && $input['confirmedLookupOnly']===true);
        $r=self::request($db,$key);
        // No role-title or skills text is parsed. The protected publication supplies both canonical codes.
        $publication=self::ref($input['publicationCode']);
        self::positive($input['publicationRevision']);
        self::ok(self::day($r['shift_date'])>gmdate('Y-m-d') && self::positive($input['requestVersion'])===$r['version']
            && self::instant($input['publishedAt'])<=gmdate('Y-m-d\TH:i:s\Z'));
        $role=self::ref($input['roleCode']);
        $skill=self::ref($input['skillCode']);
        $match=['role'=>$role,'roleVersion'=>self::positive($input['roleVersion']),
            'skill'=>$skill,'skillVersion'=>self::positive($input['skillVersion']),
            'requirementVersion'=>self::positive($input['requirementVersion'])];
        return ['facts'=>['role_ref'=>$role,'skill_ref'=>$skill],'match'=>$match,
            'snapshot'=>[$r,$publication,$input['publicationRevision'],$input['publishedAt']],
            'claim'=>hash('sha256',$key.'|'.$role.'|'.$skill)];
    }

    private static function requirement(PDO $db,string $key,array $match): array
    {
        $r=self::one($db,"SELECT q.id,q.version,q.priority,r.id role_id,r.role_code,r.version role_version,
            s.id skill_id,s.skill_code,s.version skill_version FROM requirements q
            JOIN roles r ON r.id=q.role_id JOIN skills s ON s.id=q.skill_id
            WHERE q.id=? AND q.status='active' AND q.priority IN ('mandatory','role_specific')
            AND r.status='active' AND s.status='active' AND q.is_demo=0 AND s.is_demo=0 AND r.is_demo=0",[$key]);
        self::ok($r['role_code']===$match['role'] && $r['skill_code']===$match['skill']
            && $r['version']===$match['requirementVersion'] && $r['role_version']===$match['roleVersion']
            && $r['skill_version']===$match['skillVersion']);
        return [$r];
    }

    private static function gap(PDO $db,string $key,array $input): array
    {
        self::keys($input,['rosterRef','rosterRevision','publishedAt','roleCode','siteCode','startAt','endAt','zone',
            'assignedMemberCodes','shortageCount','requestCode','requestVersion','confirmedSingleRole',
            'confirmedRoster','confirmedAbsences','confirmedNoDuplicate']);
        foreach (['confirmedSingleRole','confirmedRoster','confirmedAbsences','confirmedNoDuplicate'] as $field) {
            self::ok($input[$field]===true);
        }
        $roster=self::ref($input['rosterRef']);
        $revision=self::positive($input['rosterRevision']);
        $role=self::ref($input['roleCode']);
        $site=self::ref($input['siteCode']);
        $count=self::positive($input['shortageCount']);
        $start=self::instant($input['startAt']);
        $end=self::instant($input['endAt']);
        $now=gmdate('Y-m-d\TH:i:s\Z');
        $published=self::instant($input['publishedAt']);
        self::ok($published<=$now && $start>$now && $start<$end && substr($start,17,2)==='00' && substr($end,17,2)==='00');
        self::ok(in_array($input['zone'],DateTimeZone::listIdentifiers(),true));
        $zone=new DateTimeZone($input['zone']);
        $from=(new DateTimeImmutable($start))->setTimezone($zone);
        $until=(new DateTimeImmutable($end))->setTimezone($zone);
        $day=$from->format('Y-m-d');
        self::ok($day===$until->format('Y-m-d') && $from->getOffset()===$until->getOffset());
        // FL-232 stores a local wall clock only. Reject offsets changing near the shift.
        // Check UTC hours, including both 24-hour boundaries, without a guest transition API.
        $offset=$from->getOffset();
        $first=$from->getTimestamp()-86400;
        $last=$until->getTimestamp()+86400;
        self::ok($last>$first && $last-$first<72*3600);
        for ($ts=$first; ; $ts=min($ts+3600,$last)) {
            $probe=new DateTimeImmutable(gmdate('Y-m-d\TH:i:s\Z',$ts));
            self::ok($probe->setTimezone($zone)->getOffset()===$offset);
            if ($ts===$last) break;
        }
        $m=self::one($db,"SELECT m.id,m.version,m.min_staff_required,m.start_date,m.end_date,t.id team_id,
            t.version team_version,p.id period_id,p.version period_version,p.published_at,p.publish_count
            FROM minimums m JOIN periods p ON p.id=m.period_id JOIN teams t ON t.id=m.team_id
            WHERE m.id=? AND m.status='active' AND m.is_mandatory=1 AND m.is_blackout=0
            AND m.is_demo=0 AND t.is_demo=0 AND p.is_demo=0 AND m.is_internal=0 AND t.is_internal=0 AND p.is_internal=0
            AND t.status='active' AND p.status='published' AND p.publish_count>0
            AND m.start_date>=p.start_date AND m.end_date<=p.end_date
            AND NOT EXISTS (SELECT 1 FROM minimums x WHERE x.team_id=t.id AND x.status='active' AND x.id<>m.id
                            AND ? BETWEEN x.start_date AND x.end_date)",[$key,$day]);
        self::ok(self::instant($m['published_at'])<=$published && $day>=self::day($m['start_date']) && $day<=self::day($m['end_date']));
        // Coverage is supplied by the published roster authority. Team membership alone does not count.
        $assigned=$input['assignedMemberCodes'];
        self::ok(is_array($assigned) && array_is_list($assigned)
            && count($assigned)+$count===self::positive($m['min_staff_required']));
        $snapshot=[$m,$roster,$revision,$published];
        $last='';
        foreach ($assigned as $code) {
            self::ok(strcmp($last,self::ref($code))<0);
            $last=$code;
            $snapshot[]=self::one($db,"SELECT m.id,m.version,m.member_code FROM members m
                WHERE m.team_id=? AND m.member_code=? AND m.status='active' AND m.is_demo=0 AND m.is_internal=0
                AND NOT EXISTS (SELECT 1 FROM preferences f WHERE f.member_id=m.id
                    AND ? BETWEEN f.start_date AND f.end_date AND f.published_status IN ('approved','pending','deferred'))",
                [$m['team_id'],$code,$day]);
        }
        $facts=['role_ref'=>$role,'site_ref'=>$site,'start_at'=>$start,'end_at'=>$end,'shortage_count'=>$count];
        $match=['site'=>$site,'date'=>$day,'start'=>$from->format('H:i'),'end'=>$until->format('H:i'),
            'minutes'=>intdiv($until->getTimestamp()-$from->getTimestamp(),60),
            'request'=>self::ref($input['requestCode']),'version'=>self::positive($input['requestVersion'])];
        return ['facts'=>$facts,'match'=>$match,'snapshot'=>$snapshot,
            // Minimums are day-based. Adjusting the time or spelling of a role cannot release the same gap twice.
            'claim'=>hash('sha256',$key.'|'.$day)];
    }

    private static function capacity(PDO $db,string $key,array $facts,array $match): array
    {
        $r=self::request($db,$key);
        self::ok($r['status']==='open' && $r['site_code']===$match['site'] && $r['request_code']===$match['request']
            && $r['version']===$match['version'] && $r['shift_date']===$match['date'] && $r['start_time']===$match['start']
            && $r['end_time']===$match['end'] && $r['shift_minutes']===$match['minutes']
            && $r['requested_positions']===$facts['shortage_count'] && $r['open_vacancies']===$facts['shortage_count']
            && $r['filled_positions']===0 && self::instant($facts['start_at'])>gmdate('Y-m-d\TH:i:s\Z'));
        // Reject any ambiguous concurrent booking at that site. A free-text role title cannot disambiguate it.
        $conflicts=self::one($db,"SELECT
            (SELECT count(*) FROM offers WHERE request_id=? AND status IN ('offered','accepted')) offers,
            (SELECT count(*) FROM placements WHERE request_id=? AND status IN ('confirmed','checked_in','completed')) placements,
            (SELECT count(*) FROM requests WHERE site_id=? AND id<>? AND status IN ('open','partially_filled','filled')
                AND ((shift_date=? AND start_time<? AND (end_time<=start_time OR end_time>?))
                  OR (shift_date=date(?,'-1 day') AND end_time<=start_time AND end_time>?))) overlaps",
            [$key,$key,$r['site_id'],$key,$match['date'],$match['end'],$match['start'],$match['date'],$match['start']]);
        self::ok($conflicts['offers']===0 && $conflicts['placements']===0 && $conflicts['overlaps']===0);
        return [$r,$conflicts];
    }

    public static function source(string $route,PDO $db,string $key,array $input): array
    {
        self::ref($key);
        return match($route) {
            'C282'=>self::induction($db,$key,$input),
            'C442'=>self::role($db,$key,$input),
            'C447'=>self::gap($db,$key,$input),
            default=>throw new \DomainException('Unsupported staffing scope'),
        };
    }

    public static function target(string $route,PDO $db,string $key,array $facts,array $match): array
    {
        self::ref($key);
        return match($route) {
            'C282'=>self::task($db,$key,$facts,$match),
            'C442'=>self::requirement($db,$key,$match),
            'C447'=>self::capacity($db,$key,$facts,$match),
            default=>throw new \DomainException('Unsupported staffing scope'),
        };
    }
}
