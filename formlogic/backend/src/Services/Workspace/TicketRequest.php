<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use FormLogic\Services\NativeAppService;
use PDO;

/** C270, C271 and C300 send only internal, unassigned triage tickets. */
final class TicketRequest
{
    public const PACKS=[
        'agency'=>['fl-218-agency-maintenance-portal',ReviewedApps::VERSION['FL-218'],ReviewedApps::SCHEMA['FL-218'],ReviewedApps::HASH['FL-218']],
        'branchOps'=>['fl-248-branch-opening-checklists',ReviewedApps::VERSION['FL-248'],ReviewedApps::SCHEMA['FL-248'],ReviewedApps::HASH['FL-248']],
    ];
    private const ROUTES=[
        'C270'=>['agency','FL-218','requests','Submitted maintenance request and site',['request_ref','site_ref','priority_code']],
        'C271'=>['av','FL-219','faults','Open fault, room and device',['device_ref','room_ref']],
        'C300'=>['branchOps','FL-248','exceptions','Failed equipment check, branch and item key',['branch_ref','exception_code']],
    ];

    public static function supports(string $id): bool
    {
        return isset(self::ROUTES[$id]);
    }

    public static function recipes(): array
    {
        $out=[];
        foreach (self::ROUTES as $id=>[$family,$pack,$table,$label,$fields]) {
            $r=RouteCatalogue::entry($id);
            PolicyFailure::check($r['source']===$pack && $r['source_hint']===$table && $r['destination']==='FL-211'
                && $r['destination_hint']==='tickets' && $r['mode']==='Propose' && $r['policies']===['standard']
                && !array_diff($fields,$r['fields']));
            $out[$id]=['source'=>$family,'destination'=>'support','provides'=>$table,'consumes'=>'tickets',
                'key'=>'id','targetKey'=>'client_code','actions'=>['propose','accept','reject','apply'],
                'events'=>['ticket.'.$id],'fields'=>$fields,'targetFields'=>['client_code','internal_ticket'],
                'title'=>$r['purpose'],'sourceLabel'=>$label,'destinationLabel'=>'Active support client with local contact',
                'ticket'=>true,'ownerOnly'=>true,'confirmSite'=>true,
                'effect'=>'Review one issue in IT Support. After approval the owner can open one internal ticket. No time, payment or retainer period is posted.'];
        }
        return $out;
    }

    private const SOURCES=[
        'C270'=>"SELECT r.id,r.version,r.request_code code,s.id subject,s.site_code subject_code,s.version subject_version,r.priority
            FROM requests r JOIN sites s ON s.id=r.site_id WHERE r.status='submitted' AND r.withdrawn_at='' AND r.released_at=''
            AND s.status='active' AND r.is_demo=0 AND s.is_demo=0",
        'C271'=>"SELECT f.id,f.version,f.fault_code code,r.id subject,r.room_code subject_code,r.version subject_version,
            d.id device,d.device_code device_code,d.version device_version
            FROM faults f JOIN devices d ON d.id=f.device_id AND d.room_id=f.room_id JOIN rooms r ON r.id=f.room_id
            WHERE f.status='open' AND d.status='faulty' AND r.status<>'archived'
            AND f.is_internal=0 AND f.is_demo=0 AND d.is_demo=0 AND r.is_demo=0",
        'C300'=>"SELECT e.id,e.version,e.exception_code code,b.id subject,b.branch_code subject_code,b.version subject_version,
            v.id template_version,a.item_key,a.version answer_version,v.version item_version,r.version run_version
            FROM exceptions e JOIN branches b ON b.id=e.branch_id JOIN runs r ON r.id=e.run_id AND r.branch_id=e.branch_id
            JOIN answers a ON a.id=e.answer_id AND a.run_id=r.id AND a.version_id=r.version_id AND a.branch_id=e.branch_id
            JOIN versions v ON v.id=a.version_id AND v.template_id=r.template_id
            WHERE e.category='equipment' AND r.status='completed' AND trim(r.completed_at)<>'' AND a.answer_status='failed' AND a.status='active'
            AND a.task_category='equipment' AND a.template_version_no=v.version_no AND r.template_version_no=v.version_no
            AND 1=(SELECT COUNT(*) FROM json_each(v.items_json) j WHERE json_extract(j.value,'$.item_key')=a.item_key
                AND json_extract(j.value,'$.category')='equipment')
            AND b.status='active' AND e.status='open' AND v.status IN ('published','superseded') AND v.is_locked=1
            AND b.is_demo=0 AND e.is_demo=0 AND a.is_demo=0 AND r.is_demo=0 AND v.is_demo=0
            AND e.is_internal=0 AND a.is_internal=0 AND b.is_internal=0 AND r.is_internal=0 AND v.is_internal=0",
    ];
    private const CLIENT="SELECT id,version,client_code code FROM clients
        WHERE is_demo=0 AND status='active' AND length(trim(primary_contact)) BETWEEN 1 AND 120";

    public static function choices(PDO $db,string $id,bool $source,string $key,bool $exact=false): array
    {
        $sql=$source?self::SOURCES[$id]:self::CLIENT;
        $q=$db->prepare("SELECT * FROM ($sql) WHERE id".($exact?'=?':'>? ORDER BY id LIMIT 51'));
        $q->execute([$key]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if ($exact) {
            PolicyFailure::check(count($rows)===1 && $rows[0]['id']===$key,'stale_record',409);
            return $rows[0];
        }
        return array_map(static fn($r)=>['id'=>$r['id'],'code'=>$r['code'],'version'=>$r['version'],
            'label'=>implode(' / ',array_filter([$r['subject_code']??$r['code'],$r['device_code']??null,$r['item_key']??null],
                static fn($value)=>$value!==null))],$rows);
    }

    public static function facts(array $policy): array
    {
        $a=$policy['map']['source'];
        return match($policy['recipe']) {
            'C270'=>['request_ref'=>$a['id'],'site_ref'=>$a['subject'],'priority_code'=>$a['priority']],
            'C271'=>['device_ref'=>$a['device'],'room_ref'=>$a['subject']],
            'C300'=>['branch_ref'=>$a['subject'],'exception_code'=>'IT_HARDWARE'],
        };
    }

    public static function project(array $link,array $policy,string $grant,?string $reason,bool $approved): array
    {
        $id=$policy['recipe'];
        $from=$policy['source'];
        $to=$policy['destination'];
        $values=self::facts($policy);
        $selected=$policy['selection']['fields'];
        $bindings=[];
        foreach ($values as $key=>$value) {
            $bindings[$key]=['origin'=>'source','class'=>'document'];
            if (str_ends_with($key,'_code')) {
                $bindings[$key]=['origin'=>'source','class'=>'status',
                    'values'=>$key==='priority_code'?['low','normal','high','urgent']:['IT_HARDWARE']];
            }
        }
        $contract=FieldContract::fromDesign(RouteCatalogue::entry($id),RouteCatalogue::types(),$bindings,array_keys($bindings));
        $ctx=MiningContract::flags()+['active'=>in_array($link['status'],['read','commands'],true),'owners_approved'=>$link['approved_by']===$policy['actor'],
            'grants_current'=>true,'versions_current'=>true,'mapping_verified'=>$policy['ticketSubject']===self::subject($policy),
            'authority_verified'=>true,'source_current'=>true,'actor'=>$policy['actor'],'permitted_fields'=>$selected,
            'source_business'=>$from['business'],'destination_business'=>$to['business'],'source_site'=>$from['site'],'destination_site'=>$to['site'],
            'source_install'=>$from['installation'],'destination_install'=>$to['installation'],'grants'=>[$grant],'reason'=>$reason,
            'expires_at'=>$policy['expiresAt'],'accepted'=>$approved,'native_action_verified'=>true];
        return RoutePolicy::project($contract,$grant,$ctx,$selected,$values)['source'];
    }

    public static function subject(array $p): string
    {
        return hash('sha256',MiningContract::canonical([$p['source'],$p['destination'],$p['recipe'],$p['map'],self::facts($p)]));
    }

    public static function command(string $id,array $policy,array $projection): array
    {
        $category=$policy['recipe']==='C270'?'helpdesk':'hardware';
        $subject=match($policy['recipe']) {
            'C270'=>"Maintenance request {$projection['request_ref']} for site {$projection['site_ref']}",
            'C271'=>"AV device {$projection['device_ref']} in room {$projection['room_ref']} requires triage",
            'C300'=>"Check IT hardware at branch {$projection['branch_ref']}",
        };
        PolicyFailure::check(strlen($subject)<=200 && preg_match('/^[A-Za-z0-9_ .-]+$/D',$subject),'invalid_reference',409);
        return ['ticket_code'=>'FL-'.strtoupper(substr($id,0,30)),'client_id'=>$policy['map']['destination']['id'],
            'subject'=>$subject,'category'=>$category,'priority'=>$projection['priority_code']??'normal','is_internal'=>1];
    }

    public function __construct(private NativeAppService $native) {}

    private const USER='workspace-ticket';
    private const SCOPE='POST:/api/tickets';

    /** Neither the contact nor any local pricing may leave IT Support. */
    public function receipt(array $policy,string $id,array $body): ?string
    {
        return $this->native->withDatabase($policy['destination']['app'],static function(PDO $db) use ($policy,$id,$body) {
            $db->exec('PRAGMA query_only=ON');
            $db->beginTransaction();
            try {
                $client=$policy['map']['destination'];
                PolicyFailure::check(self::choices($db,$policy['recipe'],false,$client['id'],true)===$client,'mapping_changed',409);
                $actor='staff:'.self::USER;
                $q=$db->prepare('SELECT request_hash,response_json FROM idempotency_keys WHERE idem_key=? AND scope=? AND actor_id=? AND status_code=201');
                $q->execute([self::SCOPE.':'.$actor.':'.$id,self::SCOPE,$actor]);
                $r=$q->fetch(PDO::FETCH_ASSOC);
                $q=$db->prepare('SELECT id,client_id,is_demo,is_internal FROM tickets WHERE ticket_code=? COLLATE NOCASE LIMIT 2');
                $q->execute([$body['ticket_code']]);
                $tickets=$q->fetchAll(PDO::FETCH_ASSOC);
                if (!$r) {
                    PolicyFailure::check(!$tickets,'manual_ticket',409);
                    return null;
                }
                ksort($body);
                $hash=hash('sha256',self::SCOPE.'|'.$actor.'|'.json_encode($body,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
                $saved=json_decode($r['response_json'],true,32,JSON_THROW_ON_ERROR)['ticket']??null;
                PolicyFailure::check($r['request_hash']===$hash && is_array($saved) && ($saved['is_internal']??false)===true
                    && ($saved['is_demo']??true)===false && ($saved['status']??null)==='open' && ($saved['period_id']??null)===null
                    && count($tickets)===1 && $tickets[0]['id']===($saved['id']??null) && $tickets[0]['client_id']===$client['id']
                    && $tickets[0]['is_demo']===0 && $tickets[0]['is_internal']===1,'receipt_conflict',409);
                foreach (['subject','client_id','ticket_code','category','priority'] as $k) {
                    PolicyFailure::check(($saved[$k]??null)===$body[$k],'receipt_conflict',409);
                }
                return $tickets[0]['id'];
            } finally {
                $db->rollBack();
            }
        },requirePrimary:true);
    }

    public function post(array $policy,string $id,array $body): string
    {
        return $this->native->withDatabase($policy['source']['app'],function(PDO $db) use ($policy,$id,$body) {
            $db->exec('BEGIN IMMEDIATE');
            try {
                $source=$policy['map']['source'];
                PolicyFailure::check(self::choices($db,$policy['recipe'],true,$source['id'],true)===$source,'stale_record',409);
                if ($receipt=$this->receipt($policy,$id,$body)) return $receipt;
                ConnectionScope::expires($policy['expiresAt']);
                $to=$policy['destination'];
                $result=$this->native->containerRequest($to['app'],[
                    'method'=>'POST','path'=>'/api/tickets','query'=>'',
                    'headers'=>(object)['content-type'=>'application/json','idempotency-key'=>$id],
                    'bodyBase64'=>base64_encode(json_encode($body+['idempotency_key'=>$id],JSON_THROW_ON_ERROR)),
                ],['formlogic'=>['appId'=>$to['app'],'userId'=>self::USER,'roleId'=>'staff']],$to['generation'],requirePrimary:true);
                if ($result['status']>=500) throw new PolicyFailure('destination_unavailable',503);
                PolicyFailure::check(in_array($result['status'],[200,201],true),'ticket_rejected',409);
                return $this->receipt($policy,$id,$body) ?? throw new PolicyFailure('receipt_missing',409);
            } finally {
                $db->exec('ROLLBACK');
            }
        },requirePrimary:true);
    }
}
