<?php
declare(strict_types=1);

namespace FormLogic\Services\SuiteSetup;

use App\Handoff\Rule;
use FormLogic\Constants\AppPermissions;
use FormLogic\Database\MySQLConnection;
use FormLogic\Services\{AppUserService,NativeAppService};
use FormLogic\Services\Handoffs\SuiteHandoff;
use FormLogic\Services\Suites\{SuiteCatalogue,SuitePackage,SuiteRoutes,SuiteStore};
use FormLogic\Services\Workspace\{MiningContract,PolicyFailure};
use PDO;
use PDOStatement;

/** Resolve a fresh installed pair on every operation. Only fixed guest POST routes can write business evidence. */
final class OwnerSetup
{
    private PDO $db;
    private AppUserService $users;
    private SuiteHandoff $handoff;
    private const AUTHORITY=['C075','C176','C253','C260','C281'];

    public function __construct(MySQLConnection $mysql,private NativeAppService $native,private string $secret)
    {
        $this->db=$mysql->getConnection();
        $this->users=new AppUserService($mysql);
        $this->handoff=new SuiteHandoff($mysql,$native,$secret);
    }

    private function sql(string $sql,array $values): PDOStatement
    {
        $q=$this->db->prepare($sql);
        $q->execute($values);
        return $q;
    }

    private function one(string $sql,array $values): array
    {
        $q=$this->sql($sql,$values);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        PolicyFailure::check($row!==false && !$q->fetch(),'membership_changed');
        return $row;
    }

    private static function exact(array $data,array $keys): void
    {
        PolicyFailure::check(count($data)===count($keys) && !array_diff($keys,array_keys($data)),'invalid_input',422);
    }

    private function sign(array $data): string
    {
        return hash_hmac('sha256',MiningContract::canonical($data),$this->secret);
    }

    private function pair(string $actor,string $suite,string $id,bool $revoke): array
    {
        $d=SuiteCatalogue::route($id);
        $p=$this->one("SELECT s.id,s.owner_id,s.revision,s.state,s.business_id,s.site,s.release_id,s.selection_json,
                r.route_id,r.source_id,r.destination_id,r.adapter_revision,r.mapping_digest,r.state route_state,r.link_id,
                a.installation_id ai,b.installation_id bi,a.version av,b.version bv
            FROM suite_installations s JOIN workspace_businesses w ON w.id=s.business_id AND w.owner_id=s.owner_id
            JOIN suite_route_refs r ON r.suite_id=s.id AND r.site=s.site
            JOIN suite_app_refs a ON a.suite_id=s.id AND a.app_id=r.source_id AND a.logical_id=?
            JOIN suite_app_refs b ON b.suite_id=s.id AND b.app_id=r.destination_id AND b.logical_id=?
            WHERE s.id=? AND s.owner_id=? AND r.route_id=? AND r.source_id<>r.destination_id",
            [$d['source'],$d['destination'],$suite,$actor,$id]);
        PolicyFailure::check($p['id']===$suite && $p['owner_id']===$actor && $p['route_id']===$id);
        $authority=in_array($id,self::AUTHORITY,true);
        $p['kind']=$authority?'authority':($id==='C442'?'lookup':'review');
        if (!$revoke) {
            PolicyFailure::check(\FormLogic\Services\Suites\SuiteRollout::allowsInstallation($p),'suite_rollout_restricted');
            $cap=SuiteRoutes::capability($id,$p['av'],$p['bv']);
            PolicyFailure::check($p['state']==='active' && $p['release_id']===SuiteCatalogue::DIGEST
                && SuiteStore::reviewedRelease($this->db) && $cap['ready'] && $cap['adapterRevision']===$p['adapter_revision']
                && ($authority ? $cap['recipe']===$id : ($cap['recipe']===null &&
                    in_array($p['route_state'],['draft','blocked'],true) && !$p['link_id'])),
                'adapter_unavailable',409);
            $p['permission']=$cap['requires'];
        }
        $apps=SuiteCatalogue::release()['apps'];
        foreach (['source'=>'a','destination'=>'b'] as $side=>$prefix) {
            $app=$p[$side.'_id'];
            $info=$apps[$d[$side]];
            $pin=SuitePackage::pins()[$info['slug']];
            $row=$this->one("SELECT a.settings,i.app_ids,i.pack_id
                FROM apps a JOIN workspace_instances w ON w.app_id=a.id AND w.enrolled_by=a.owner_id
                JOIN pack_installations i ON i.id=w.installation_id AND i.user_id=a.owner_id
                WHERE a.id=? AND a.owner_id=? AND a.status<>'archived' AND w.business_id=? AND w.site=?
                  AND i.id=? AND i.catalog_id IS NULL AND i.pack_version=?",
                [$app,$actor,$p['business_id'],$p['site'],$p[$prefix.'i'],$pin['version']]);
            $settings=json_decode($row['settings']?:'{}',true,64,JSON_THROW_ON_ERROR);
            $project=$this->native->get($app);
            PolicyFailure::check($pin['version']===$p[$prefix.'v'] && $project
                && preg_replace('/-(app-only|copy)-[0-9a-f]{6,14}$/D','',$row['pack_id'])===$info['slug']
                && json_decode($row['app_ids'],true,8,JSON_THROW_ON_ERROR)===[$app]
                && empty($settings['sharedDatabaseAppId']) && empty($settings['sourceProtected'])
                && $this->users->isAppOwner($app,$actor) && $this->native->databaseAppId($app)===$app
                && $this->native->hasManagedDatabase($app)
                && hash_equals($pin['project'],SuitePackage::projectDigest($project)),'instance_changed',409);
            $p[$side.'_name']=$info['name'];
            $p[$side.'_version']=(int)($project['version']??1);
            $p[$side.'_schema']=$pin['schema'];
        }
        return $p+['fields'=>$d['fields'],'purpose'=>$d['purpose'],'finance'=>!$authority && in_array('finance',$d['policies'],true)];
    }

    private function reviewers(array $p): array
    {
        if ($p['kind']==='authority') return [];
        $rows=$this->sql("SELECT u.id,u.name,a.id aid,b.id bid,a.role_id ar,b.role_id br,r.name role_name
            FROM app_users a JOIN app_users b ON b.user_id=a.user_id JOIN users u ON u.id=a.user_id
            JOIN app_roles l ON l.id=a.role_id AND l.app_id=a.app_id JOIN app_roles r ON r.id=b.role_id AND r.app_id=b.app_id
            WHERE a.app_id=? AND b.app_id=? AND a.status='active' AND b.status='active' AND u.id<>?
            ORDER BY u.name,u.id LIMIT 500",[$p['source_id'],$p['destination_id'],$p['owner_id']]);
        $list=[];
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
            foreach ([$p['source_id'],$p['destination_id']] as $app) {
                if (!$this->users->hasPermission($app,$r['id'],AppPermissions::VIEW_ALL_RESPONSES)
                    || ($p['kind']!=='lookup' && !$this->users->hasPermission($app,$r['id'],AppPermissions::EDIT_RESPONSES))) continue 2;
            }
            $list[$r['id']]=['id'=>$r['id'],'label'=>(trim((string)$r['name'])?:'Member').' · '.$r['role_name'].' · '.substr($r['id'],-6),
                'binding'=>$this->sign($r)];
        }
        return $list;
    }

    private function details(array $p,array $in): array
    {
        $id=$p['route_id'];
        $op=$in['operation'];
        $authority=$p['kind']==='authority';
        $reviewers=$this->reviewers($p);
        return $this->native->withDatabase($p['source_id'],function(PDO $a) use ($p,$in,$id,$op,$authority,$reviewers) {
            return $this->native->withDatabase($p['destination_id'],function(PDO $b) use ($a,$p,$in,$id,$op,$authority,$reviewers) {
                foreach (['source'=>$a,'destination'=>$b] as $side=>$db) {
                    PolicyFailure::check((int)$db->query('PRAGMA user_version')->fetchColumn()===$p[$side.'_schema'],'instance_changed',409);
                }
                if ($op==='describe') {
                    return ['route'=>$id,'purpose'=>$p['purpose'],'site'=>$p['site'],'sourceApp'=>$p['source_name'],
                        'destinationApp'=>$p['destination_name'],'kind'=>$p['kind'],'finance'=>$p['finance'],'fields'=>$p['fields'],
                        'sources'=>$authority?AuthorityForms::choices($id,$a):PairForms::choices($id,$a,true),
                        'targets'=>$authority?[]:PairForms::choices($id,$b,false),
                        'reviewers'=>array_values(array_map(static fn($r)=>['id'=>$r['id'],'label'=>$r['label']],$reviewers)),
                        'history'=>$this->records($p)];
                }
                $source=$in['source']??null;
                $target=$in['target']??null;
                PolicyFailure::check(is_string($source) && $source!=='' && strlen($source)<=128
                    && ($authority?$target===null:(is_string($target) && $target!=='' && strlen($target)<=64)),'invalid_input',422);
                $form=$authority?AuthorityForms::describe($id,$a,$source):PairForms::describe($id,$a,$b,$source,$target);
                $revision=$this->sign(['setup-form',MiningContract::epoch(),$p,$form,$source,$target,$reviewers]);
                if ($op==='form') return ['revision'=>$revision,'fields'=>$form['fields'],'summary'=>$form['summary']];
                PolicyFailure::check($revision===$in['revision'],'stale_preview',409);
                $summary=$form['summary'];
                $evidence=$in['evidence'];
                $expires=$in['expires'];
                PolicyFailure::check(is_array($in['answers']) && is_int($expires) && $expires>time() && $expires<=time()+($authority?604800:86400)
                    && is_string($evidence) && preg_match($authority?'~^[a-zA-Z0-9][a-zA-Z0-9._/-]{0,63}$~D':'~^[a-zA-Z0-9][a-zA-Z0-9._-]{0,63}$~D',$evidence)===1
                    && $in['confirmSite']===true && $in['confirmEvidence']===true,'consent_required',422);
                $scope=$facts=$snapshot=[];
                if ($authority) {
                    $path=$form['path'];
                    $body=AuthorityForms::body($id,$form,$in['answers'],$expires,$evidence);
                } else {
                    $reviewer=$in['reviewer'];
                    PolicyFailure::check(is_string($reviewer) && isset($reviewers[$reviewer]),'membership_changed',409);
                    $summary[]='Reviewer · '.$reviewers[$reviewer]['label'];
                    $scope=['suite'=>$p['id'],'route'=>$id,'target'=>$target,'reviewer'=>$reviewer,
                        'permission'=>$p['permission'],'fields'=>$p['fields'],'confirmSite'=>true,'confirmEvidence'=>true];
                    if ($p['finance']) {
                        $day=$in['period'];
                        PolicyFailure::check(is_string($day) && preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D',$day,$m)===1
                            && checkdate((int)$m[2],(int)$m[3],(int)$m[1]) && $in['confirmOpenPeriod']===true
                            && $in['confirmNoDuplicate']===true,'period_required',422);
                        $scope+=['period'=>$day,'confirmOpenPeriod'=>true,'confirmNoDuplicate'=>true];
                        $summary[]='Open period ending '.$day;
                    }
                    $input=PairForms::input($form,$in['answers']);
                    $rule='App\\Handoff\\'.Rule::group($id);
                    $s=$rule::source($id,$a,$source,$input);
                    $local=$rule::target($id,$b,$target,$s['facts'],$s['match']);
                    $snapshot=[$s,$local];
                    $q=$a->prepare('SELECT 1 FROM suite_handoff_releases WHERE route=? AND (claim=? OR evidence=?)');
                    $q->execute([$id,$s['claim'],$evidence]);
                    PolicyFailure::check(!$q->fetchColumn(),'release_unavailable',409);
                    foreach ($p['fields'] as $field) {
                        $value=$s['facts'][$field];
                        $facts[$field]=str_ends_with($field,'_ref')?'Scoped reference · '.substr($this->sign([$p,$field,$value]),0,10):$value;
                    }
                    $path='/api/suite/releases';
                    $body=['route'=>$id,'receiver'=>$p['destination_id'],'key'=>$source,'input'=>$input,
                        'evidence'=>$evidence,'expires'=>$expires,'certify'=>true];
                }
                $summary[]='Evidence · '.$evidence;
                $summary[]='Expires '.gmdate('Y-m-d H:i',$expires).' UTC';
                $confirm=$this->sign(['setup-grant',$revision,$scope,$body,$snapshot,$expires,$evidence]);
                if ($op==='preview') return ['summary'=>$summary,'fields'=>(object)$facts,'confirm'=>$confirm];
                PolicyFailure::check($in['manual']===true && is_string($in['confirm']) && hash_equals($confirm,$in['confirm']),
                    'stale_preview',409);
                return compact('confirm','scope','path','body','source','evidence','expires','snapshot');
            },true);
        },true);
    }

    private function guest(array $p,string $path,array $body,string $key): array
    {
        $app=$p['source_id'];
        $who=['appId'=>$app,'userId'=>$p['owner_id'],'roleId'=>'owner'];
        $res=$this->native->containerRequest($app,[
            'method'=>'POST','path'=>$path,'query'=>'',
            'headers'=>(object)['content-type'=>'application/json','idempotency-key'=>$key],
            'bodyBase64'=>base64_encode(json_encode($body,JSON_THROW_ON_ERROR)),
        ],$who+['authenticated'=>true,'userRole'=>'owner','formlogic'=>$who],$p['source_version'],requirePrimary:true);
        PolicyFailure::check(in_array($res['status']??0,[200,201],true),'release_unavailable',409);
        return json_decode(base64_decode($res['bodyBase64'],true),true,64,JSON_THROW_ON_ERROR);
    }

    private function history(array $row): array
    {
        $state=$row['state'];
        $expires=(int)$row['expires_at'];
        if ($row['kind']!=='authority' && in_array($state,['granted','sent'],true)) {
            $grant=$this->sql('SELECT reviewer_id,revoked_at FROM suite_handoff_grants WHERE id=? AND owner_id=?',
                [$row['id'],$row['owner_id']])->fetch(PDO::FETCH_ASSOC);
            if (!$grant || $grant['revoked_at']!==null) $state='revoked';
            else {
                $row['reviewer_id']=$grant['reviewer_id'];
                $row['reviewer_name']=$this->sql('SELECT name FROM users WHERE id=?',[$grant['reviewer_id']])->fetchColumn();
            }
        }
        $active=in_array($state,['granted','sent'],true) && $expires>time();
        $kind=$row['kind'];
        $label=$row['evidence_ref'].' · '.gmdate('Y-m-d H:i',(int)$row['created_at']).' UTC';
        if (!empty($row['reviewer_id'])) {
            $label.=' · '.(trim((string)$row['reviewer_name'])?:'Member').' · '.substr($row['reviewer_id'],-6);
        }
        $item=['id'=>$row['id'],'label'=>$label,'status'=>($expires<=time() && $state!=='revoked')?'expired':$state,
            'canRevoke'=>$row['release_key']!==null && $state!=='revoked','expires'=>$expires,
            'canSend'=>$active && $kind==='review' && $state==='granted'];
        if ($active && !$item['canSend']) {
            $item['link']=$kind==='authority'?'/suite-installations/'.$row['suite_id']:'/suite-handoffs/'.$row['id'];
        }
        return $item;
    }

    private function request(array $p,string $key): array
    {
        return $this->one('SELECT * FROM suite_setup_requests WHERE suite_id=? AND route_id=? AND owner_id=?
            AND source_id=? AND destination_id=? AND id=?',
            [$p['id'],$p['route_id'],$p['owner_id'],$p['source_id'],$p['destination_id'],$key]);
    }

    private function move(string $key,string $from,string $to): void
    {
        PolicyFailure::check($this->sql('UPDATE suite_setup_requests SET state=?,updated_at=? WHERE id=? AND state=?',
            [$to,time(),$key,$from])->rowCount()===1,'stale_preview',409);
    }

    private function release(array $p,array $details): array
    {
        $id=$p['route_id'];
        $owner=$p['owner_id'];
        $authority=$p['kind']==='authority';
        $key=bin2hex(random_bytes(16));
        $now=time();
        $q=$this->sql("INSERT INTO suite_setup_requests
            (id,suite_id,route_id,owner_id,source_id,destination_id,source_key,evidence_ref,consent,kind,state,created_at,expires_at,updated_at)
            VALUES(?,?,?,?,?,?,?,?,?,?,'preparing',?,?,?) ON DUPLICATE KEY UPDATE id=id",[
            $key,$p['id'],$id,$owner,$p['source_id'],$p['destination_id'],$details['source'],$details['evidence'],
            $details['confirm'],$p['kind'],$now,$details['expires'],$now]);
        PolicyFailure::check($q->rowCount()===1,'stale_preview',409);
        try {
            $body=$details['body'];
            if (!$authority) $body['id']=$key;
            $response=$this->guest($p,$details['path'],$body,$key);
            $release=$authority?AuthorityForms::result($id,$response):$key;
            $version=$id==='C075'?$response['receipt']['version']:1;
            PolicyFailure::check($authority || ($response['id']??null)===$key,'release_unavailable',409);
            $this->sql("UPDATE suite_setup_requests SET state='released',release_key=?,release_version=?,updated_at=?
                WHERE id=? AND state='preparing'",[$release,$version,time(),$key]);
            if ($authority) {
                $this->native->withDatabase($p['source_id'],static function(PDO $db) use ($p,$release,$version) {
                    $query=$db->prepare('SELECT 1 FROM suite_active_authorities WHERE app_id=? AND CAST(id AS TEXT)=? AND version=?');
                    $query->execute([$p['source_id'],$release,$version]);
                    PolicyFailure::check((bool)$query->fetchColumn(),'release_unavailable',409);
                },true);
            } else {
                $scope=$details['scope']+['id'=>$key];
                $preview=$this->handoff->run($owner,'preview',$scope);
                // A guest write occurs after the original preview. Re-read both sides before signing.
                $this->native->withDatabase($p['source_id'],function(PDO $a) use ($p,$details,$scope,$id) {
                    $this->native->withDatabase($p['destination_id'],static function(PDO $b) use ($a,$details,$scope,$id) {
                        $rule='App\\Handoff\\'.Rule::group($id);
                        $s=$rule::source($id,$a,$details['source'],$details['body']['input']);
                        $local=$rule::target($id,$b,$scope['target'],$s['facts'],$s['match']);
                        PolicyFailure::check([$s,$local]===$details['snapshot'],'stale_preview',409);
                    },true);
                },true);
                $this->handoff->run($owner,'grant',$scope,$preview['confirm'],true);
            }
            $this->move($key,'released','granted');
        } catch (\Throwable $e) {
            $this->sql("UPDATE suite_setup_requests SET state='failed',updated_at=? WHERE id=? AND state='preparing'",[time(),$key]);
            // A release alone grants no reviewer access. A failed host grant stays withdrawable.
            throw $e;
        }
        return $this->history($this->request($p,$key));
    }

    private function action(array $p,string $key,string $op): array
    {
        $r=$this->request($p,$key);
        $current=$this->history($r);
        $state=$r['state'];
        $owner=$p['owner_id'];
        if ($op==='send') {
            if ($state==='sent') return $current;
            PolicyFailure::check($current['canSend'],'release_unavailable',409);
            $grant=$this->one('SELECT scope_json,consent_digest FROM suite_handoff_grants
                WHERE id=? AND owner_id=? AND suite_id=? AND route_id=? AND revoked_at IS NULL AND expires_at>?',
                [$key,$owner,$p['id'],$p['route_id'],time()]);
            $scope=json_decode($grant['scope_json'],true,12,JSON_THROW_ON_ERROR);
            $this->handoff->run($owner,'send',$scope,$this->sign(['send',$grant['consent_digest']]),true);
            $this->move($key,'granted','sent');
        } else {
            if ($state==='revoked') return $current;
            PolicyFailure::check($current['canRevoke'],'release_unavailable',409);
            if ($state!=='withdrawing') $this->move($key,$state,'withdrawing');
            if ($p['kind']==='authority') {
                $call=AuthorityForms::withdrawal($p['route_id'],['source'=>$r['source_key']],$r['release_key'],
                    (int)$r['release_version'],$r['evidence_ref']);
            } else {
                $this->sql('UPDATE suite_handoff_grants SET revoked_at=? WHERE id=? AND owner_id=? AND revoked_at IS NULL',
                    [time(),$key,$owner]);
                $call=['path'=>'/api/suite/releases/'.$key.'/withdraw','body'=>['confirmWithdrawal'=>true]];
            }
            $this->guest($p,$call['path'],$call['body'],substr($this->sign(['withdraw',$key]),0,32));
            $this->move($key,'withdrawing','revoked');
        }
        return $this->history($this->request($p,$key));
    }

    private function records(array $p, bool $withdrawOnly=false): array
    {
        $rows=$this->sql('SELECT * FROM suite_setup_requests WHERE suite_id=? AND route_id=? AND owner_id=?
            AND source_id=? AND destination_id=? ORDER BY created_at DESC,id DESC LIMIT 100',
            [$p['id'],$p['route_id'],$p['owner_id'],$p['source_id'],$p['destination_id']])->fetchAll(PDO::FETCH_ASSOC);
        $out=[];
        foreach ($rows as $row) {
            $item=$this->history($row);
            if ($withdrawOnly) {
                $item['canSend']=false;
                unset($item['link']);
            }
            $out[]=$item;
        }
        return $out;
    }

    public function run(string $actor,string $suite,array $in): array
    {
        $op=$in['operation'];
        $id=$in['route'];
        PolicyFailure::check(in_array($op,['describe','form','preview','grant','send','revoke','history'],true),'invalid_input',422);
        $p=$this->pair($actor,$suite,$id,in_array($op,['revoke','history'],true));
        $keys=['route','operation'];
        if ($op==='history') {
            self::exact($in,$keys);
            return ['history'=>$this->records($p,true)];
        }
        if (in_array($op,['send','revoke'],true)) {
            self::exact($in,[...$keys,'manual','id']);
            PolicyFailure::check($in['manual']===true && is_string($in['id']) && preg_match('/^[a-f0-9]{32}$/D',$in['id'])===1);
            return $this->action($p,$in['id'],$op);
        }
        if ($op!=='describe') {
            $keys[]='source';
            if ($p['kind']!=='authority') $keys[]='target';
        }
        if (in_array($op,['preview','grant'],true)) {
            $keys=[...$keys,'revision','answers','evidence','expires','confirmSite','confirmEvidence'];
            if ($p['kind']!=='authority') $keys[]='reviewer';
            if ($p['finance']) $keys=[...$keys,'period','confirmOpenPeriod','confirmNoDuplicate'];
        }
        if ($op==='grant') $keys=[...$keys,'manual','confirm'];
        self::exact($in,$keys);
        $details=$this->details($p,$in);
        if ($op!=='grant') return $details;
        PolicyFailure::check($this->pair($actor,$suite,$id,false)===$p,'stale_preview',409);
        return $this->release($p,$details);
    }
}
