<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use PDO;

/** Private owner reviews. The source reader rechecks status and consent on
 * both sides of every decision. Destination classifications stay local. */
final class PrivateSupportInbox
{
    private const PACKS=[
        'FL-211'=>['fl-211-it-support-retainers','provider_name','28d76414c13998cbb978133b254b72b0b93a69441da77b5ed245f253ce6ad61f'],
        'FL-214'=>['fl-214-software-licence-seats','org_name','cd9f8e804f76973126ce6040db8365b9c33079291e4ab67784e2134ff1511a02'],
        'FL-215'=>['fl-215-computer-deployment-handover','organisation_name','1e0da0f2e20c4f33a91cee02f76af6332591735b81d48da60017032ebb4836cb'],
        'FL-220'=>['fl-220-shared-inbox-response-review','team_name','58b58d111bbc0fc7ccf5d5e0629cd7ef4243bb128c88af64b642e7adcb7c2bc4'],
        'FL-221'=>['fl-221-bookkeeping-client-docs','practice_name','05b47642071af41496fcbef13561960c4b99c160589dd4a0caeb2470651663c8'],
        'FL-223'=>['fl-223-translation-bilingual-delivery','agency_name','b1c8afc199d8bd151cc4d6b9ca9f7fc47743e1c586df7e8ea62182517960f141'],
        'FL-224'=>['fl-224-consulting-scope-milestones','practice_name','44414df9d80b78314fb370f2312c0b936c45984fd85b485eb7f5b9c19de30bc0'],
        'FL-225'=>['fl-225-insurance-claim-evidence','practice_name','a0e333dbc18254fd2daa484d81e11720333ffa647934aefaf0a4ec2ba75e6bca'],
        'FL-235'=>['fl-235-new-starter-desk-access','organisation_name','17512f63f5a5aa8625e21d8bfc3ff63078e0292af2d7547496019b6235ebbee2'],
        'FL-241'=>['fl-241-client-document-portal','business_name','16f077e83ef9c8f23ea9ef232befbc00feea2050fb51cb26ccf8ac2d90a44735'],
    ];

    public const PLANS=[
        'C090'=>['FL-056','FL-220','Pending callback','Receiving team','team',
            "SELECT id,version,callback_code code FROM callbacks WHERE status='pending' AND attempt_count=0 AND is_demo=0"],
        'C200'=>['FL-149','FL-219','Confirmed room booking','Operational room and device','equipment',
            "SELECT id,version,booking_code code FROM bookings WHERE status='confirmed' AND is_demo=0"],
        'C266'=>['FL-214','FL-215','Active seat','Local device','device_ref',
            "SELECT id,version,assignment_code code FROM assignments WHERE status='active' AND is_internal=0 AND is_demo=0"],
        'C272'=>['FL-220','FL-211','Inbound thread','Helpdesk client','client',
            "SELECT id,version,thread_code code FROM threads WHERE status IN ('unassigned','assigned') AND is_demo=0"],
        'C273'=>['FL-221','FL-241','Requested requirement','Client project','project',
            "SELECT id,version,request_code code FROM requests WHERE status='requested' AND is_internal=0 AND is_demo=0"],
        'C275'=>['FL-223','FL-241','Current translation','Client project','project',
            "SELECT id,version,assignment_code code FROM assignments WHERE status IN ('assigned','translating') AND is_internal=0 AND is_demo=0"],
        'C277'=>['FL-225','FL-241','Open evidence request','Client project','project',
            "SELECT id,version,request_code code FROM requests WHERE status='open' AND is_internal=0 AND is_demo=0"],
        'C287'=>['FL-235','FL-215','IT equipment task','Configured device type','device_type',
            "SELECT id,version,task_code code FROM tasks WHERE status IN ('pending','in_progress') AND department_queue='it_access'
                AND category='hardware_equipment' AND is_internal=0 AND is_demo=0"],
        'C293'=>['FL-241','FL-224','Approved shared revision','Open submission','submission',
            "SELECT id,version,approval_code code FROM approvals WHERE status='approved' AND is_internal=0 AND is_demo=0"],
        'C448'=>['FL-246','FL-220','Unsent expiry reminder','Receiving team','team',
            "SELECT id,version,notice_code code FROM notices WHERE status='scheduled' AND sent_date IS NULL
                AND notice_kind='upcoming_expiry' AND is_internal=0 AND is_demo=0"],
    ];

    public static function packs(): array
    {
        $out=[];
        foreach (self::PACKS as $family=>[$slug,$site,$hash]) {
            $out[$family]=compact('family','slug','site','hash')+['settings'=>'settings','manifest'=>$slug,'schema'=>2,'version'=>'1.0.0'];
        }
        $out['FL-211']['family']='support';
        return $out;
    }

    public static function recipe(string $id): array
    {
        $d=RouteCatalogue::entry($id);
        [$source,$destination,$sourceLabel,$destinationLabel,$key]=self::PLANS[$id];
        PolicyFailure::check(MembershipInbox::available() && $d['source']===$source && $d['destination']===$destination
            && $d['policies']===['private'] && $d['mode']==='Restricted');
        $fields=$d['fields'];
        if ($id==='C090' || $id==='C275') $fields=array_values(array_diff($fields,['due_at']));
        return ['source'=>$source==='FL-246'?'renewals':$source,'destination'=>match($destination) {'FL-219'=>'av','FL-211'=>'support',default=>$destination},
            'provides'=>$d['source_hint'],'consumes'=>$d['destination_hint'],'title'=>$d['purpose'],
            'sourceLabel'=>$sourceLabel,'destinationLabel'=>$destinationLabel,
            'effect'=>'Review approved references only. No messages, tickets, events or assignments are created.',
            'key'=>'id','targetKey'=>$key,'targetFields'=>[$key],'confirmSite'=>true,'ownerOnly'=>true,
            'fields'=>$fields,'desk'=>true,'actions'=>['propose','accept','reject'],'events'=>['request.review']];
    }

    public static function consent(string $id,array $input): array
    {
        $consent=MembershipInbox::consent($input);
        if ($id==='C275') {
            $language=$input['reviewedLanguage']??null;
            PolicyFailure::check(is_string($language) && preg_match('/^[a-z]{2,3}(?:-[A-Z]{2})?$/D',$language)===1,'language_required',422);
            $consent['reviewedLanguage']=$language;
        }
        return $consent;
    }

    public static function rows(PDO $db,string $id,bool $source,string $key,bool $exact): array
    {
        $sql=$source?self::PLANS[$id][5]:match ($id) {
            'C090','C448'=>"SELECT CAST(id AS TEXT) id,version,'Receiving team' code FROM settings WHERE id=1 AND setup_completed=1",
            'C200'=>"SELECT d.id,d.version,r.id room,r.version roomVersion,r.room_code||' / '||d.device_code code
                FROM devices d JOIN rooms r ON r.id=d.room_id WHERE r.status='operational' AND d.status='installed'
                AND r.is_demo=0 AND d.is_demo=0 AND NOT EXISTS (SELECT 1 FROM faults f WHERE f.device_id=d.id AND f.status NOT IN ('resolved','archived'))",
            'C266'=>"SELECT d.id,d.version,d.asset_tag code FROM devices d JOIN batches b ON b.id=d.batch_id
                WHERE d.status='preparing' AND b.status='active' AND d.is_demo=0 AND b.is_demo=0",
            'C272'=>"SELECT id,version,client_code code FROM clients WHERE status='active' AND is_demo=0",
            'C273','C275','C277'=>"SELECT p.id,p.version,p.project_code code FROM projects p JOIN clients c ON c.id=p.client_id
                WHERE p.status IN ('active','waiting_on_client') AND c.status='active' AND p.is_internal=0 AND c.is_internal=0 AND p.is_demo=0 AND c.is_demo=0",
            'C287'=>"SELECT DISTINCT e.value id,s.version,e.value code FROM settings s JOIN json_each(s.device_types_json) e
                WHERE s.id=1 AND e.value IN ('Laptop','Tablet')",
            'C293'=>"SELECT s.id,s.version,s.submission_code code FROM submissions s JOIN milestones m ON m.id=s.milestone_id AND m.project_id=s.project_id
                JOIN projects p ON p.id=s.project_id WHERE s.status='active' AND m.status='submitted' AND p.status='active'
                AND p.is_demo=0 AND s.is_demo=0 AND m.is_demo=0 AND s.is_internal=0 AND m.is_internal=0
                AND NOT EXISTS (SELECT 1 FROM decisions d WHERE d.submission_id=s.id)",
        };
        $q=$db->prepare("SELECT * FROM ($sql) WHERE length(trim(code)) BETWEEN 1 AND 100 AND version>0 AND id".
            ($exact?'=? LIMIT 2':'>? ORDER BY id LIMIT 51'));
        $q->execute([$key]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if (!$exact) return array_map(static fn($r)=>['id'=>$r['id'],'version'=>$r['version'],'code'=>$r['code'],'label'=>$r['code']],$rows);
        PolicyFailure::check(count($rows)===1 && $rows[0]['id']===$key,'mapping_changed',409);
        return $rows[0];
    }

    public static function context(array $p,array $c): array
    {
        $id=$p['recipe'];
        $consent=self::consent($id,$p);
        PolicyFailure::check(isset($p['suite']['adapters'][$id]) && $p['delegate']==='' && $p['confirmedSite']===$c['source_site']
            && $p['confirmedSite']===$c['destination_site'],'suite_review_required');
        $c['grants'][]='private';
        return $c+['release_actor'=>$p['actor'],'reviewer'=>$p['actor'],'restricted_audit'=>true,'purpose_justified'=>true,
            'fields_previewed'=>true,'grant_purpose'=>$c['purpose'],'local_contact_resolved'=>$p['confirmedPrivate'],
            'reviewed_language'=>$consent['reviewedLanguage']??null,'targetSelection'=>$p['map']['destination'],
            'evidenceRef'=>$consent['evidenceRef']];
    }

    /** Run after SupportReader has checked the live application's source row. */
    public static function bind(array $c,array $row): array
    {
        $id=$c['route'];
        $t=$c['targetSelection'];
        $scope=array_intersect_key($c,array_flip(['purpose','source_install','destination_install','source_business','source_site','expires_at']));
        $aliases=[];
        foreach ($c['permitted_fields'] as $key) {
            if (!isset($row[$key]) || !(str_ends_with($key,'_ref') || str_ends_with($key,'_token'))) continue;
            $subject=$row[$key];
            $value=substr(hash_hmac('sha256',MiningContract::canonical([$scope,$c['grant_revision'],$c['record'],$t['id'],
                $c['evidenceRef'],$key,$subject]),MiningContract::epoch()),0,40);
            $aliases[$key]=$value;
            $c['alias_bindings'][$key]=compact('subject','value')+$scope+['active'=>true];
        }
        $first=reset($aliases);
        PolicyFailure::check(is_string($first),'alias_required',409);
        $local=static function(string $k,string $value,int $revision,string $subject) use (&$c): void {
            $c['local'][$k]=compact('value','revision','subject')+['authority'=>$c['destination_install']];
            $c['local_revisions'][$k]=$revision;
        };
        $local('code','FL-'.strtoupper(substr($first,0,32)),$c['grant_revision'],$first);
        if ($id==='C200') $local('room',$t['room'],$t['roomVersion'],$aliases['room_ref']);
        if ($id==='C272') $local('category_code','helpdesk',$c['grant_revision'],$first);
        $subject=match ($id) {
            'C293'=>$aliases['revision_ref'],'C200'=>$aliases['equipment_ref'],default=>$first,
        };
        $local(self::PLANS[$id][4],$t['id'],$t['version'],$subject);
        return $c;
    }
}