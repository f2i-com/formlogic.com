<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use PDO;

/** The source owner adopts a specific existing shift as the proposed duty.
 * No personnel, assignment, capacity commitment or free-form notes are shared. */
final class DutyReview extends ReviewedReader
{
    private const PACKS=[
        'FL-173'=>['fl-173-golf-competition-tee-sheets','settings','club_name','05f86baf16cc1eedaeb871fc7d54304a9360edb0a696a7601b0c3aef7ab1a174'],
        'FL-176'=>['fl-176-community-race-timing','settings','organiser_name','9313399877d45e58c8545b9e9999497ac3edc2a7b88f322f92a8f58e910a38be'],
        'FL-179'=>['fl-179-fishing-club-catch-log','app_settings','club_name','6a0d0eb90fb834d80465cd88788cfe9306c2d668fab1a5da23708ebce7b488c1'],
        'FL-185'=>['fl-185-committee-meetings-minutes','settings','org_name','a14822bfc4469305f67967fe507f11efb3310c6b3744e3e59214dc0127dd3c83'],
    ];
    public const PLANS=[
        'C224'=>['FL-173','Tee group',"SELECT g.id,g.group_code code,g.version,c.id event_ref,g.id checkpoint_ref,
            c.version parentVersion,c.comp_date day FROM tee_groups g JOIN competitions c ON c.id=g.competition_id
            WHERE g.is_demo=0 AND c.is_demo=0 AND g.status='open' AND c.status='open'
            AND EXISTS (SELECT 1 FROM starts t WHERE t.tee_group_id=g.id AND t.competition_id=c.id
                AND t.is_demo=0 AND t.status IN ('allocated','checked_in'))"],
        'C227'=>['FL-176','Race wave',"SELECT w.id,w.wave_code code,w.version,e.id event_ref,w.id wave_ref,
            e.version parentVersion,e.event_date day FROM waves w JOIN events e ON e.id=w.event_id
            WHERE e.status='open' AND w.status='active' AND w.is_demo=0 AND e.is_demo=0"],
        'C230'=>['FL-179','Club event',"SELECT id,event_code code,version,id event_ref,start_date day,end_date lastDay
            FROM events WHERE status='active' AND is_demo=0"],
        'C236'=>['FL-185','Committee action',"SELECT a.id,a.action_code code,a.version,a.id action_ref,m.meeting_date day,
            a.due_date lastDay,m.version parentVersion FROM actions a JOIN meetings m ON m.id=a.origin_meeting_id
            AND m.committee_id=a.committee_id WHERE a.status IN ('open','in_progress') AND m.status='minutes_approved'
            AND a.is_demo=0 AND m.is_demo=0"],
        'C237'=>['FL-186','Garden duty',"SELECT d.id,d.duty_code code,d.version,p.id plot_ref,d.id duty_ref,
            p.version parentVersion,d.scheduled_date day,d.duration_mins duration FROM duties d JOIN plots p ON p.id=d.plot_id
            WHERE d.status='scheduled' AND p.status<>'archived' AND d.is_demo=0 AND p.is_demo=0"],
        'C405'=>['FL-172','Social round',"SELECT r.id,r.round_code code,r.version,r.id round_ref,s.session_date day,
            s.version parentVersion,s.start_min earliest,s.end_min latest FROM rounds r JOIN sessions s ON s.id=r.session_id
            WHERE r.status='planned' AND s.status='open' AND s.is_demo=0 AND r.is_demo=0"],
        'C409'=>['FL-177','Scheduled reset',"SELECT r.id,r.reset_code code,r.version,r.section_id section_ref,
            s.version parentVersion,r.scheduled_date day FROM resets r JOIN sections s ON s.id=r.section_id AND s.wall_id=r.wall_id
            WHERE r.status='scheduled' AND s.status='active' AND s.is_demo=0 AND r.is_demo=0
            AND EXISTS (SELECT 1 FROM routes t WHERE t.wall_id=r.wall_id AND t.section_id=r.section_id AND t.is_demo=0 AND t.status='active')"],
    ];

    public static function packs(): array
    {
        $out=[];
        foreach (self::PACKS as $family=>[$slug,$settings,$site,$hash]) {
            $out[$family]=compact('family','slug','settings','site','hash')+['manifest'=>$slug,'schema'=>2,'version'=>'1.0.0'];
        }
        return $out;
    }

    public static function recipe(string $id): array
    {
        $d=RouteCatalogue::entry($id);
        [$source,$label]=self::PLANS[$id];
        PolicyFailure::check($d['source']===$source && $d['destination']==='FL-182'
            && $d['policies']===['standard'] && $d['mode']==='Propose');
        return ['source'=>$source,'destination'=>'FL-182','provides'=>$d['source_hint'],'consumes'=>'shifts',
            'key'=>'id','targetKey'=>'shift','fields'=>$d['fields'],'targetFields'=>['shift'],
            'confirmSite'=>true,'ownerOnly'=>true,'desk'=>true,'title'=>$d['purpose'],'sourceLabel'=>$label,
            'destinationLabel'=>'Proposed duty and times',
            'effect'=>'Confirm a role and time from the volunteer schedule. Review creates no assignment or shift.',
            'actions'=>['propose','accept','reject'],'events'=>['request.review']];
    }

    /** Expose codes and schedule only. The owner confirms the selected interval in the preview. */
    public static function rows(PDO $db,string $id,bool $source,string $key,bool $exact=false,?array $from=null): array
    {
        $sql=self::PLANS[$id][2];
        $args=[];
        if (!$source) {
            PolicyFailure::check($from!==null,'missing_mapping',409);
            $sql="SELECT t.id,t.shift_code code,t.version,t.site_id site,s.version siteVersion,
                t.shift_date day,t.start_time starts,t.end_time ends,t.start_min firstMin,t.end_min lastMin,
                k.id role,k.version roleVersion,k.skill_code skill FROM shifts t
                JOIN sites s ON t.site_id=s.id JOIN skills k ON k.id=t.required_skill_id
                WHERE t.is_demo=0 AND s.is_demo=0 AND k.is_demo=0 AND s.status='active'
                AND t.status IN ('draft','published') AND k.status='active' AND k.category='role'
                AND length(trim(k.skill_code)) BETWEEN 1 AND 48 AND t.shift_date BETWEEN ? AND ?
                AND t.start_min>=? AND t.end_min<=? AND t.end_min>t.start_min";
            $args=[$from['day'],$from['lastDay']??$from['day'],$from['earliest']??0,$from['latest']??1439];
            if (isset($from['duration'])) {
                $sql.=' AND t.end_min-t.start_min=CAST(? AS INTEGER)';
                $args[]=$from['duration'];
            }
        }
        $q=$db->prepare("SELECT * FROM ($sql) WHERE length(trim(code)) BETWEEN 1 AND 100 AND version>0 AND id".
            ($exact?'=? LIMIT 2':'>? ORDER BY id LIMIT 51'));
        $q->execute([...$args,$key]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if ($exact) {
            PolicyFailure::check(count($rows)===1 && $rows[0]['id']===$key,'mapping_changed',409);
            return $rows[0];
        }
        return array_map(static function(array $r) use ($source) {
            $label=$r['day'].($source?'':' '.$r['starts'].' - '.$r['ends'].' / '.$r['skill']);
            return ['id'=>$r['id'],'code'=>$r['code'],'label'=>$label,'version'=>$r['version']];
        },$rows);
    }

    public function project(array $p,array $c,string $op): array
    {
        $id=$p['recipe'];
        PolicyFailure::check(($p['confirmedDuty']??null)===true && isset($p['suite']['adapters'][$id]),'suite_review_required');
        $fields=$c['permitted_fields'];
        $entry=$this->verifyContext($id,$op,$c,$fields);
        $from=$p['map']['source'];
        $shift=$p['map']['destination'];
        $start=self::clock($shift['day'],$shift['starts'],$c);
        $end=self::clock($shift['day'],$shift['ends'],$c);
        $minutes=static fn($d)=>(int)$d->format('H')*60+(int)$d->format('i');
        $duration=$shift['lastMin']-$shift['firstMin'];
        PolicyFailure::check($minutes($start)===$shift['firstMin'] && $minutes($end)===$shift['lastMin']
            && $duration>0 && $end->getTimestamp()-$start->getTimestamp()===$duration*60,'invalid_window',409);
        $subjects=$from+['role_ref'=>$shift['role'],'duty_ref'=>$shift['id']];
        $c=$c['hostBindings']->bind($c,$subjects);
        $payload=$bindings=[];
        foreach ($fields as $key) {
            [$spec,$value]=match($key) {
                'start_at'=>[['class'=>'window'],self::instant($start)],
                'end_at'=>[['class'=>'window'],self::instant($end)],
                'shift_date'=>[['class'=>'date'],$shift['day']],
                'duration_min'=>[['class'=>'duration','min'=>1,'max'=>1440],$duration],
                default=>[['class'=>'document'],self::alias($c,$key,$key.':'.$subjects[$key])],
            };
            $bindings[$key]=['origin'=>'source']+$spec;
            $payload[$key]=$value;
        }
        $contract=FieldContract::fromDesign($entry,RouteCatalogue::types(),$bindings,$fields);
        return RoutePolicy::project($contract,$op,$c,$fields,$payload)['source'];
    }
}
