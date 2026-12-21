<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use FormLogic\Services\NativeAppService;
use FormLogic\Services\Suites\SuiteFlags;
use PDO;

/** One active membership, matched to one local account. No contact, financial
 * or family details leave the owner's choice of records. */
final class MembershipInbox
{
    public const PLANS=[
        'C232'=>['FL-171','players','player_code','Team player'],
        'C310'=>['FL-008','households','member_number','Library household'],
        'C410'=>['FL-179','anglers','angler_code','Angler'],
        'C411'=>['FL-172','players','player_code','Player'],
        'C414'=>['FL-186','members','member_code','Garden member'],
    ];

    public static function available(): bool
    {
        return SuiteFlags::reviewInbox() && SuiteFlags::privateLookups();
    }

    public static function packs(): array
    {
        static $out;
        if (isset($out)) return $out;
        $pins=json_decode((string)file_get_contents(dirname(__DIR__,3).'/resources/workspace/operations.v1.json'),true,16,JSON_THROW_ON_ERROR);
        $out=[];
        foreach (['FL-008'=>['settings','library_name'],'FL-181'=>['app_settings','club_name']] as $family=>[$settings,$site]) {
            $pin=$pins[$family];
            $out[$family]=compact('family','settings','site')+['manifest'=>$pin['slug'],'slug'=>$pin['slug'],
                'hash'=>$pin['backend_sha256'],'schema'=>$pin['schema_version'],'version'=>$pin['version']];
        }
        return $out;
    }

    public static function recipe(string $id): array
    {
        $d=RouteCatalogue::entry($id);
        [$destination,,,$destinationLabel]=self::PLANS[$id];
        PolicyFailure::check(self::available() && $d['source']==='FL-181' && $d['destination']===$destination
            && $d['policies']===['private'] && $d['mode']==='Restricted');
        return compact('destination','destinationLabel')+['source'=>'FL-181','sourceLabel'=>'Member and season codes',
            'provides'=>$d['source_hint'],'consumes'=>$d['destination_hint'],'title'=>$d['purpose'],
            'effect'=>'Review current coverage for this member. No names, contact details, payments or membership changes.',
            'key'=>'id','targetKey'=>'account','targetFields'=>['account'],'confirmSite'=>true,'ownerOnly'=>true,
            'fields'=>$d['fields'],'desk'=>true,'actions'=>['propose','accept','reject'],'events'=>['request.review']];
    }

    public static function consent(array $in): array
    {
        PolicyFailure::check(self::available() && ($in['confirmedPrivate']??false)===true,'consent_required',422);
        PolicyFailure::check(is_string($in['evidenceRef']??null)
            && preg_match('~^[A-Za-z0-9][A-Za-z0-9_./-]{0,63}$~D',$in['evidenceRef'])===1,'evidence_required',422);
        PolicyFailure::check(is_int($in['expiresAt']??null) && $in['expiresAt']>time() && $in['expiresAt']<=time()+86400,
            'invalid_expiry',422);
        return ['evidenceRef'=>$in['evidenceRef']];
    }

    public static function rows(PDO $db,string $id,bool $source,string $key,bool $exact): array
    {
        [,$table,$code]=self::PLANS[$id];
        $sql=$source?"SELECT c.id,r.version,m.member_code||' / '||s.season_code code,
            m.id member,s.id season,r.id renewal,m.version memberVersion,s.version seasonVersion,p.version planVersion,
            c.coverage_start_date starts,c.coverage_end_date ends
            FROM renewal_coverages c JOIN members m ON m.id=c.member_id JOIN membership_seasons s ON s.id=c.season_id
            JOIN renewals r ON r.id=c.renewal_id AND r.season_id=s.id JOIN plans p ON p.id=r.plan_id AND p.id=m.plan_id
            WHERE c.status='active' AND r.status='active' AND m.status='active' AND s.status='open' AND p.status='active'
            AND c.is_demo=0 AND r.is_demo=0 AND m.is_demo=0 AND s.is_demo=0 AND p.is_demo=0".
            ($id==='C310'?" AND r.billing_scope='household'":'')
            :"SELECT CAST(id AS TEXT) id,version,$code code FROM $table WHERE status='active' AND is_demo=0";
        $q=$db->prepare("SELECT * FROM ($sql) WHERE length(trim(code)) BETWEEN 1 AND 100 AND version>0 AND id".
            ($exact?'=? LIMIT 2':'>? ORDER BY id LIMIT 51'));
        $q->execute([$key]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if (!$exact) return array_map(static fn($r)=>['id'=>$r['id'],'version'=>$r['version'],'code'=>$r['code'],'label'=>$r['code']],$rows);
        PolicyFailure::check(count($rows)===1 && $rows[0]['id']===$key,'mapping_changed',409);
        return $rows[0];
    }

    public static function project(NativeAppService $native,array $p,array $c,string $op,string $read): array
    {
        self::consent($p);
        $id=$p['recipe'];
        $s=$p['map']['source'];
        $d=$p['map']['destination'];
        PolicyFailure::check(isset($p['suite']['adapters'][$id]) && $p['delegate']==='' && $p['confirmedSite']===$c['source_site']
            && $p['confirmedSite']===$c['destination_site'],'suite_review_required');
        $c['record']=$c['mapped_record']=$s['member'];
        $c+=['season'=>$s['season'],'target'=>$d['id'],'target_version'=>$d['version'],
            'reviewer'=>$p['actor'],'release_actor'=>$p['actor'],'grant_purpose'=>$c['purpose'],
            'restricted_audit'=>true,'purpose_justified'=>true,'fields_previewed'=>true];
        $c['grants'][]='private';
        $scope=array_intersect_key($c,array_flip(['purpose','source_install','destination_install','source_business','source_site','expires_at']));
        foreach (['member_ref'=>$s['member'],'season_ref'=>$s['season']] as $key=>$subject) {
            if (!in_array($key,$c['permitted_fields'],true)) continue;
            $value=hash_hmac('sha256',MiningContract::canonical([$scope,$p['revision'],$p['evidenceRef'],$s['id'],$d['id'],$key,$subject]),
                MiningContract::epoch());
            $c['alias_bindings'][$key]=compact('subject','value')+$scope+['active'=>true];
        }
        RoutePolicy::authorizeRead(RouteCatalogue::entry($id),$op,$c,$c['permitted_fields']);
        return (new OperationsReader($native))->read($id,$read,$c,$c['permitted_fields'])['source'];
    }
}
