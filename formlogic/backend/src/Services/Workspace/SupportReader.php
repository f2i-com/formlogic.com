<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use FormLogic\Services\{AppService,NativeAppService};
use PDO;

/** Narrow support previews with named owners. No tickets, emails, releases, attachments or approvals are issued. */
final class SupportReader extends ReviewedReader
{
    use SupportSources;

    private const EXCLUDED=[
        'C090'=>['due_at'], // The guest validates a date, despite the column name.
        'C172'=>['due_at'], // A recorded timestamp is not a deadline.
        'C271'=>['fault_code'], // A generated fault number is not a classification.
        'C275'=>['due_at'], // Date only.
    ];
    private const CODES=[
        'priority_code'=>['low','normal','high','urgent'],
        'category_code'=>['helpdesk','network','security','cloud','hardware','backup','project'],
        'device_type'=>['Laptop','Tablet'],
        'status'=>['active'],
        'decision_code'=>['approved'],
        'exception_code'=>['blocked_entrance','absent_bin','disputed_pickup','overloaded_bin','contaminated_load','locked_gate','unsafe_access'],
    ];

    public function __construct(NativeAppService $native,private AppService|\Closure $apps)
    {
        parent::__construct($native);
    }

    public function read(string $id,string $op,array $c,array $selected): array
    {
        $entry=$this->verifyContext($id,$op,$c,$selected,self::EXCLUDED[$id]??[]);
        $this->owners($op,$c);
        // A mentoring action is neither availability nor eligibility.
        if ($id==='C282') throw new PolicyFailure('workforce_scope_required',403);
        PolicyFailure::check(($c['mapped_record']??null)===$c['record'] && ($c['mapped_version']??null)===$c['version']
            && ($c['duplicates_checked']??null)===true && ($c['local_review_only']??null)===true,'missing_mapping',409);
        $row=$this->snapshot($c['source_install'],static fn(PDO $db)=>self::source($db,$id,$c));
        if (($c['hostBindings']??null) instanceof RequestBindings) $c=$c['hostBindings']->support($c,$row);
        $private=in_array('private',$entry['policies'],true);
        $bindings=$facts=$local=[];
        foreach ($selected as $field) {
            if (in_array($field,['category_code','device_type','device_ref'],true) && in_array($id,['C266','C272','C287'],true)) {
                $local[$field]=self::mapping($c,$field);
                PolicyFailure::check(($local[$field]['subject']??null)===reset($facts),'missing_mapping',409);
                unset($local[$field]['subject']);
                $bindings[$field]=['origin'=>'local']+($field==='device_ref'?['class'=>'asset']
                    :['class'=>'status','values'=>self::CODES[$field]]);
            } elseif (str_ends_with($field,'_ref') || str_ends_with($field,'_token')) {
                $type=$private?['class'=>'alias']:['class'=>'document'];
                if ($private && str_ends_with($field,'_ref')) $type['as_alias']=true;
                $bindings[$field]=['origin'=>'source']+$type;
                $token=self::alias($c,$field,$row[$field]);
                $binding=$c['alias_bindings'][$field];
                PolicyFailure::check(($binding['active']??false)===true && preg_match('/^[a-f0-9]{40}$/D',$token)===1
                    && is_int($binding['expires_at']??null) && $binding['expires_at']>time()
                    && !in_array($token,$facts,true),'alias_required',409);
                foreach (['source_install','destination_install','purpose','source_business','source_site'] as $scope) {
                    PolicyFailure::check(is_string($c[$scope]??null) && $c[$scope]!=='' && ($binding[$scope]??null)===$c[$scope],
                        'alias_required',409);
                }
                $facts[$field]=$token;
            } elseif (str_ends_with($field,'_date')) {
                $bindings[$field]=['origin'=>'source','class'=>'date'];
                $facts[$field]=$row[$field];
            } elseif (in_array($field,['start_at','end_at'],true)) {
                $key=$field==='start_at'?'start':'end';
                $minute=$row[$key.'_min'];
                PolicyFailure::check(is_int($minute) && $minute>=0 && $minute<1440,'invalid_window',409);
                $clock=sprintf('%02d:%02d',intdiv($minute,60),$minute%60);
                $when=self::clock($row['day'],$clock,$c);
                PolicyFailure::check(($row[$key.'_time']??$clock)===$clock && $when->getTimestamp()>time(),'invalid_window',409);
                $bindings[$field]=['origin'=>'source','class'=>'window'];
                $facts[$field]=self::instant($when);
                $row[$key.'_time']=$clock;
            } elseif (str_ends_with($field,'_at')) {
                PolicyFailure::check(is_string($row[$field]) && preg_match('/(?:Z|\+00:00)$/D',$row[$field])===1
                    && strtotime($row[$field])<=time(),'invalid_instant',409);
                $bindings[$field]=['origin'=>'source','class'=>'instant'];
                $facts[$field]=['value'=>$row[$field],'zone'=>'UTC'];
            } else {
                $allowed=self::CODES[$field]??[];
                if ($field==='language_code') {
                    $language=$c['reviewed_language']??null;
                    PolicyFailure::check(is_string($language) && preg_match('/^[a-z]{2,3}(?:-[A-Z]{2})?$/D',$language)===1,
                        'missing_mapping',409);
                    $allowed=[$language];
                }
                $bindings[$field]=['origin'=>'source','class'=>'status','values'=>$allowed];
                $facts[$field]=$row[$field];
            }
        }
        $route=FieldContract::fromDesign($entry,RouteCatalogue::types(),$bindings,$selected);
        $preview=RoutePolicy::project($route,$op,$c,$selected,$facts,$local)['source'];
        $this->snapshot($c['destination_install'],static fn(PDO $db)=>self::target($db,$id,$c,$row,$preview));
        $this->owners($op,$c);
        return RoutePolicy::project($route,$op,$c,$selected,$facts,$local)['source'];
    }

    private function owners(string $op,array $c): void
    {
        foreach (['source'=>'release_actor','destination'=>'reviewer'] as $side=>$principal) {
            $owner=$c[$principal]??null;
            if ($this->apps instanceof \Closure) {
                PolicyFailure::check(is_string($owner) && $owner!=='' && ($this->apps)($c[$side.'_install'],$owner)===true,
                    'guest_owner_required',403);
                continue;
            }
            $app=$this->apps->getApp($c[$side.'_install']);
            PolicyFailure::check(is_string($owner) && $owner!=='' && $app && ($app['ownerId']??null)===$owner
                && $this->apps->isRuntimeVisible($app,$owner),'guest_owner_required',403);
        }
        PolicyFailure::check($c['actor']===($op==='propose'?$c['release_actor']:$c['reviewer']),'guest_owner_required',403);
    }

    private static function target(PDO $db,string $id,array $c,array $row,array $preview): array
    {
        // Codes are destination-local reservations, never raw source references.
        $codeQuery=match ($id) {
            'C066','C090','C172','C448'=>'SELECT 1 FROM threads WHERE thread_code=? COLLATE NOCASE',
            'C200','C239','C250'=>'SELECT 1 FROM events WHERE event_code=? COLLATE NOCASE',
            'C270','C271','C272'=>'SELECT 1 FROM tickets WHERE ticket_code=? COLLATE NOCASE',
            'C273','C275','C277'=>'SELECT 1 FROM requests WHERE request_code=? COLLATE NOCASE',
            'C287'=>'SELECT 1 FROM batches WHERE batch_code=? COLLATE NOCASE',
            default=>null,
        };
        if ($codeQuery!==null) {
            $code=self::mapping($c,'code');
            PolicyFailure::check(($code['subject']??null)===reset($preview)
                && preg_match('/^[A-Z0-9][A-Z0-9_-]{0,39}$/D',$code['value'])===1,'missing_mapping',409);
            $q=$db->prepare($codeQuery);
            $q->execute([$code['value']]);
            PolicyFailure::check(!$q->fetchColumn(),'already_staged',409);
        }
        if (in_array($id,['C066','C090','C172','C448'],true)) {
            PolicyFailure::check(($c['local_contact_resolved']??null)===true,'missing_mapping',409);
            return [];
        }
        if (in_array($id,['C200','C239','C250'],true)) {
            $m=self::mapping($c,'room');
            PolicyFailure::check(($m['subject']??null)===($preview['room_ref']??$preview['screen_ref'])
                && ($c['destination_zone']??null)===$c['zone'],'missing_mapping',409);
            // FL-219 reserves preparation as well as the meeting. Its default
            // lead time is site-specific and clamps to midnight on that day.
            $settings=self::one($db,'SELECT lead_check_minutes FROM settings WHERE id=1',[],'room_conflict');
            $lead=$settings['lead_check_minutes'];
            PolicyFailure::check(is_int($lead) && $lead>=0,'room_conflict',409);
            $minute=max(0,$row['start_min']-$lead);
            $prep=sprintf('%02d:%02d',intdiv($minute,60),$minute%60);
            PolicyFailure::check(self::clock($row['day'],$prep,$c)->getTimestamp()>time(),'room_conflict',409);
            $room=self::one($db,"SELECT 1 FROM rooms r WHERE r.id=? AND r.version=? AND r.status='operational' AND r.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM events e WHERE e.room_id=r.id AND e.event_date=? AND e.is_demo=0
                  AND e.status NOT IN ('cancelled','archived','completed')
                  AND MIN(COALESCE(NULLIF(e.prep_check_time,''),e.start_time),e.start_time)<? AND e.end_time>?)",
                [$m['value'],$m['revision'],$row['day'],$row['end_time'],$prep],'room_conflict');
            if ($id==='C200') {
                $device=self::mapping($c,'equipment');
                PolicyFailure::check(($device['subject']??null)===$preview['equipment_ref'],'missing_mapping',409);
                self::one($db,"SELECT 1 FROM devices d WHERE d.id=? AND d.version=? AND d.room_id=? AND d.status='installed' AND d.is_demo=0
                    AND NOT EXISTS (SELECT 1 FROM faults f WHERE f.device_id=d.id AND f.status NOT IN ('resolved','archived'))",
                    [$device['value'],$device['revision'],$m['value']],'equipment_unavailable');
            }
            return $room;
        }
        if (in_array($id,['C270','C271','C272'],true)) {
            $m=self::mapping($c,'client');
            PolicyFailure::check(($m['subject']??null)===($preview['site_ref']??$preview['room_ref']??$preview['thread_ref']),
                'missing_mapping',409);
            return self::one($db,"SELECT 1 FROM clients WHERE id=? AND version=? AND status='active' AND is_demo=0",
                [$m['value'],$m['revision']],'client_unavailable');
        }
        if (in_array($id,['C273','C275','C277'],true)) {
            $m=self::mapping($c,'project');
            PolicyFailure::check(($m['subject']??null)===reset($preview),'missing_mapping',409);
            return self::one($db,"SELECT 1 FROM projects p JOIN clients c ON c.id=p.client_id
                WHERE p.id=? AND p.version=? AND p.status IN ('active','waiting_on_client') AND c.status='active'
                  AND p.is_internal=0 AND c.is_internal=0 AND p.is_demo=0 AND c.is_demo=0",
                [$m['value'],$m['revision']],'project_unavailable');
        }
        if (in_array($id,['C265','C268'],true)) {
            $m=self::mapping($c,'release');
            PolicyFailure::check(($m['subject']??null)===reset($preview),'missing_mapping',409);
            return self::one($db,"SELECT 1 FROM releases r JOIN sites s ON s.id=r.site_id
                WHERE r.id=? AND r.version=? AND r.status='draft' AND s.status='active' AND r.is_demo=0 AND s.is_demo=0",
                [$m['value'],$m['revision']],'release_unavailable');
        }
        if ($id==='C266') {
            $m=self::mapping($c,'device_ref');
            return self::one($db,"SELECT 1 FROM devices d JOIN batches b ON b.id=d.batch_id WHERE d.id=? AND d.version=?
                AND d.status='preparing' AND b.status='active' AND d.is_demo=0 AND b.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM checks k WHERE k.device_id=d.id AND k.category='software' AND k.status<>'archived')",
                [$m['value'],$m['revision']],'device_unavailable');
        }
        if ($id==='C287') {
            $m=self::mapping($c,'device_type');
            $settings=self::one($db,'SELECT device_types_json FROM settings WHERE id=1 AND version=?',
                [$m['revision']],'device_unavailable');
            $types=json_decode($settings['device_types_json'],true);
            PolicyFailure::check(is_array($types) && array_is_list($types) && in_array($m['value'],$types,true),'device_unavailable',409);
            return [];
        }
        if ($id==='C293') {
            $m=self::mapping($c,'submission');
            PolicyFailure::check(($m['subject']??null)===$preview['revision_ref'],'missing_mapping',409);
            return self::one($db,"SELECT 1 FROM submissions s JOIN milestones m ON m.id=s.milestone_id AND m.project_id=s.project_id
                JOIN projects p ON p.id=s.project_id WHERE s.id=? AND s.version=? AND s.status='active' AND m.status='submitted'
                  AND p.status='active' AND p.is_demo=0 AND s.is_demo=0 AND m.is_demo=0 AND s.is_internal=0 AND m.is_internal=0
                  AND NOT EXISTS (SELECT 1 FROM decisions d WHERE d.submission_id=s.id)",
                [$m['value'],$m['revision']],'submission_unavailable');
        }
        throw new PolicyFailure('unknown_contract',422);
    }
}
