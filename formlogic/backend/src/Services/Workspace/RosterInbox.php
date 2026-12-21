<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use FormLogic\Services\Suites\SuiteFlags;
use PDO;

/** A schedule release, scoped to one local role, job or employee. Never a shift or payroll edit. */
final class RosterInbox extends ReviewedReader
{
    public const PLANS=RosterShift::PLANS+[
        'C024'=>['FL-012','FL-231','Scheduled mowing stop','s.id'],
        'C204'=>['FL-153','FL-231','Confirmed wedding session','s.session_code'],
        'C217'=>['FL-166','FL-231','Assigned exam duty','s.duty_code'],
        'C245'=>['FL-194','FL-231','Acknowledged crew call','s.call_code'],
        'C283'=>['FL-231','FL-234','Published shift assignment','a.assignment_code'],
        'C284'=>['FL-232','FL-231','Confirmed external placement','s.placement_code'],
        'C292'=>['FL-240','FL-231','Published unavailability','d.decision_code'],
        'C420'=>['FL-196','FL-231','Confirmed party including setup and pack down','s.booking_code'],
        'C423'=>['FL-200','FL-231','Booked room session','s.session_code'],
        'C441'=>['FL-230','FL-231','Scheduled mentoring meeting','s.meeting_code'],
    ];

    private const PACKS=[
        'FL-012'=>['fl-012-lawn-mowing','settings','business_name','da5b2dfc6c839130c4ee77e93a25222c9cd4a0bf2425a21857b26c9143c1124e'],
        'FL-153'=>['fl-153-mobile-wedding-beauty','app_settings','organisation_name','cb1bae2188cc2ac9106f4faa5ed52d5775d71b2a058fb667cbbb240448bd3ccf'],
        'FL-166'=>['fl-166-exam-invigilation-seating','settings','institution_name','3ea6668d8cd280fa04c86d3e0b1ad2168a583b0376dd6d20c8fdb823bf4bc1f2'],
        'FL-194'=>['fl-194-stage-crew-cues','settings','company_name','cee332e4c8fdea87f13a4093e21db9d0b4a2c0587f6d1b4b572a89a2d2b4682f'],
        'FL-196'=>['fl-196-party-entertainment','app_settings','agency_name','077c4ae98a18cfbe2895de78af2a2241b1a2bf1f110ff1d32fbe932de02b9a57'],
        'FL-200'=>['fl-200-escape-room-sessions','settings','venue_name','8da8fab71c7a6f3e76c16fc7fc2b0bffb265f6b5b3eeed06339234e533d1054f'],
        'FL-230'=>['fl-230-induction-mentoring-programmes','settings','programme_name','cc3a59cd3fdd7ba83f119943cdde8ebaf95b3f7ca6ea07b86dad08b232319ef5'],
        'FL-231'=>['fl-231-staff-rostering-swaps','settings','org_name','602f0069b5a127a31c684b79e4d5d54dc6220c6d2cf9416892b8fa67a4bbf80b'],
        'FL-232'=>['fl-232-casual-labour-placements','settings','agency_name','95b6849a87fb1aa4d9b9b11bfca03eb3d97117db23fc7db203a422ccf20ab88a'],
        'FL-234'=>['fl-234-timesheet-project-allocation','settings','organisation_name','efefd01e883522f4b36964de87356aace7947ffd93fba8731cfe6620dbcb92f0'],
        'FL-240'=>['fl-240-employee-leave-planning','settings','organisation_name','8918e4558ef364a9cb2e9d8cadad2adc2e49c0c1e17838a224e568473792e50c'],
    ];

    public static function supports(string $id): bool
    {
        return isset(self::PLANS[$id]) && SuiteFlags::rosterReview();
    }

    public static function packs(): array
    {
        $out=[];
        foreach (self::PACKS as $family=>[$slug,$settings,$site,$hash]) {
            $out[$family]=compact('family','slug','settings','site','hash')
                +['manifest'=>$family==='FL-231'?null:$slug,'version'=>'1.0.0','schema'=>2];
        }
        return $out+RosterShift::packs();
    }

    public static function recipe(string $id): array
    {
        PolicyFailure::check(self::supports($id));
        [$left,$right,$label]=self::PLANS[$id];
        $entry=RouteCatalogue::entry($id);
        PolicyFailure::check($entry['source']===$left && $entry['destination']===$right && $entry['policies']===['private','workforce']);
        $shift=isset(RosterShift::PLANS[$id]);
        [$key,$dest]=$shift?['shift','Matching published shift and role']:match ($id) {
            'C283'=>['job_ref','Active local job'],
            'C292'=>['employee','Matching active employee'],
            default=>['role_ref','Active roster role'],
        };
        return ['source'=>RequestCatalogue::pack($left)['family'],'destination'=>RequestCatalogue::pack($right)['family'],
            'provides'=>$entry['source_hint'],'consumes'=>$entry['destination_hint'],'key'=>'id','targetKey'=>$key,
            'title'=>$entry['purpose'],'sourceLabel'=>$label,'destinationLabel'=>$dest,'fields'=>$entry['fields'],
            'targetFields'=>[$key],'ownerOnly'=>true,'confirmSite'=>true,'desk'=>true,'roster'=>true,'requiresReviewer'=>true,'rosterShift'=>$shift,
            'effect'=>'A second member reviews the published schedule. No roster assignment, leave change or time entry.',
            'actions'=>['propose','accept','reject'],'events'=>['request.review']];
    }

    public static function consent(string $id,array $in): array
    {
        PolicyFailure::check(self::supports($id) && ($in['confirmedPrivate']??null)===true && ($in['confirmedRoster']??null)===true,
            'consent_required',422);
        PolicyFailure::check(is_string($in['evidenceRef']??null) && preg_match('~^[A-Za-z0-9][A-Za-z0-9_./-]{0,63}$~D',$in['evidenceRef']),
            'evidence_required',422);
        PolicyFailure::check(is_string($in['reviewerId']??null) && $in['reviewerId']!=='','reviewer_required',422);
        $slot=isset(RosterShift::PLANS[$id])?RosterShift::consent($in):[];
        return $slot+array_intersect_key($in,array_flip(['confirmedPrivate','confirmedRoster','reviewerId','evidenceRef']));
    }

    private static function query(string $id,bool $source): string
    {
        if (!$source) return match ($id) {
            'C283'=>"SELECT id,version,job_code code FROM jobs WHERE status='active' AND is_internal=0 AND is_demo=0",
            'C292'=>"SELECT id,version,employee_code code FROM employees WHERE status='active' AND is_internal=0 AND is_demo=0",
            default=>"SELECT id,version,role_code code FROM roles WHERE status='active' AND is_demo=0",
        };
        if ($id==='C283') return "SELECT a.id,a.version,a.assignment_code code,a.employee_id worker_ref,a.shift_id shift_ref,
            s.version shift_version,s.shift_date,s.start_time,s.end_time FROM assignments a
            JOIN shifts s ON a.shift_id=s.id AND a.employee_id=s.assigned_employee_id
            JOIN employees e ON e.id=a.employee_id JOIN roles r ON r.id=s.role_id
            WHERE a.status='active' AND a.is_demo=0 AND s.status='published' AND s.is_demo=0 AND s.is_internal=0
              AND s.duration_minutes>0 AND e.status='active' AND e.is_demo=0 AND e.is_internal=0 AND r.status='active' AND r.is_demo=0";
        if ($id==='C292') return "SELECT d.id,d.version,d.decision_code code,d.member_id worker_ref,
            p.start_date,p.end_date,p.leave_days_tenths FROM decisions d
            JOIN preferences p ON p.id=d.preference_id AND p.published_decision_id=d.id
            JOIN periods w ON w.id=d.period_id AND w.id=p.period_id
            JOIN members m ON m.id=d.member_id AND m.id=p.member_id
            JOIN teams t ON t.id=d.team_id AND t.id=p.team_id AND m.team_id=t.id
            WHERE d.decision_stage='published' AND d.proposed_outcome='approved' AND p.published_status='approved'
              AND p.published_at=d.published_at AND trim(d.published_by)<>'' AND w.status='published' AND w.publish_count>0
              AND p.start_date>=w.start_date AND p.end_date<=w.end_date AND m.status IN ('active','on_leave') AND t.status='active'
              AND d.is_demo=0 AND p.is_demo=0 AND w.is_demo=0 AND m.is_demo=0 AND t.is_demo=0
              AND d.is_internal=0 AND p.is_internal=0 AND w.is_internal=0 AND m.is_internal=0 AND t.is_internal=0";
        return RosterEvidence::selection($id);
    }

    private static function signedRow(string $id,array $row): array
    {
        return array_intersect_key($row,array_flip(['id','version','code']))+
            ['binding'=>hash_hmac('sha256',MiningContract::canonical([$id,$row]),MiningContract::epoch())];
    }

    public static function rows(PDO $db,string $id,bool $source,string $key,bool $exact=false,?array $from=null): array
    {
        PolicyFailure::check(self::supports($id) && ($source || $from!==null),'missing_mapping',409);
        if (isset(RosterShift::PLANS[$id])) return RosterShift::rows($db,$id,$source,$key,$exact,$from);
        $where=$exact?'id=? LIMIT 2':'id>? ORDER BY id LIMIT 51';
        $q=$db->prepare('SELECT * FROM ('.self::query($id,$source).') r WHERE '.$where);
        $q->execute([$key]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if ($exact) {
            PolicyFailure::check(count($rows)===1 && $rows[0]['id']===$key,'mapping_changed',409);
            return self::signedRow($id,$rows[0]);
        }
        return array_map(static fn(array $row)=>['id'=>$row['id'],'version'=>$row['version'],'code'=>$row['code'],
            'label'=>$source?($row['day']??$row['service_date']??$row['start_date']??$row['shift_date']??'Published schedule'):'Local reference'],$rows);
    }

    public function project(array $p,array $c,string $op,string $read): array
    {
        $id=$p['recipe'];
        self::consent($id,$p);
        $origin=$p['actor'];
        $reviewer=$p['reviewerId'];
        PolicyFailure::check($origin!==$reviewer && isset($p['suite']['adapters'][$id]) && $p['delegate']==='');
        $c['actor']=$read==='propose'?$origin:$reviewer;
        $c['release_actor']=$origin;
        $c['reviewer']=$reviewer;
        $c['purpose_justified']=$c['fields_previewed']=$c['restricted_audit']=$p['confirmedPrivate'];
        $c['grant_purpose']=$c['purpose'];
        $c['published']=$c['schedule_only']=$p['confirmedRoster'];
        $target=$p['map']['destination'];
        $key=$p['contract']['targetKey'];
        $c['local'][$key]=['authority'=>$c['destination_install'],'revision'=>$target['version'],'value'=>$target['id']];
        $c['local_revisions'][$key]=$target['version'];
        $fields=$p['selection']['fields'];
        RoutePolicy::authorizeRead(RouteCatalogue::entry($id),$op,$c,$fields);
        if (isset(RosterShift::PLANS[$id])) return (new RosterShift($this->native))->project($p,$c,$read);
        $row=$this->snapshot($c['source_install'],static fn(PDO $db)=>self::one($db,
            'SELECT * FROM ('.self::query($id,true).') r WHERE id=?',[$c['record']]));
        PolicyFailure::check(self::signedRow($id,$row)===$p['map']['source'],'mapping_changed',409);
        $c=(new RequestBindings())->bind($c,$row);
        foreach ($c['alias_bindings']??[] as $field=>$binding) {
            $c['alias_bindings'][$field]['value']=substr($binding['value'],0,40);
            if (in_array($id,['C292','C283'],true)) $c['alias_bindings'][$field]['subject']=$row[$field];
        }
        if (in_array($id,['C292','C283'],true)) {
            $c['shift_version']=$row['shift_version']??null;
            $facts=(new SpecialistReader($this->native))->read($id,$read,$c,$fields);
            PolicyFailure::check(count($facts)===1,'stale_record',409);
            return $facts[0];
        }
        return (new RosterEvidence($this->native))->read($id,$read,$c,$fields);
    }
}
