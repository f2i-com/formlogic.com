<?php
declare(strict_types=1);
namespace FormLogic\Services\Handoffs;

use App\Handoff\{Guest,Rule};
use FormLogic\Constants\AppPermissions;
use FormLogic\Database\MySQLConnection;
use FormLogic\Services\{AppUserService,NativeAppService};
use FormLogic\Services\Suites\{SuiteCatalogue,SuiteFlags,SuitePackage,SuiteStore};
use FormLogic\Services\Workspace\{MiningContract,PolicyFailure};
use FormLogic\Support\Environment;
use PDO;

/**
 * Separately consented guest reviews. Neither a schedule grant nor a legacy recipe
 * permits a single operation here. The rule bundle is present only on a qualified
 * host. No PHP is ever loaded from a customer app or supplied by a caller.
 */
final class SuiteHandoff
{
    private const SCOPES=[
        'C026'=>'time.site','C356'=>'time.production','C388'=>'time.care','C389'=>'time.interpreter','C402'=>'time.apprentice',
        'C088'=>'custody.key','C285'=>'custody.uniform','C434'=>'custody.accessory','C444'=>'custody.starter',
        'C218'=>'learning.signoff','C220'=>'learning.course','C282'=>'induction.task',
        'C442'=>'requirements.read','C447'=>'vacancy.request',
        'C145'=>'transfer.horse','C165'=>'transfer.seal',
        'C036'=>'finance.cleaning','C127'=>'finance.options','C168'=>'finance.standby','C440'=>'finance.expense',
    ];
    private PDO $db;
    private AppUserService $users;

    public function __construct(MySQLConnection $mysql,private NativeAppService $native,private string $secret)
    {
        PolicyFailure::check(strlen($secret)>=32);
        $this->db=$mysql->getConnection();
        $this->users=new AppUserService($mysql);
    }

    /** A handoff needs both exact pinned releases. They hold the guest code and its own receipts table. */
    private static function versions(string $id): array
    {
        $release=SuiteCatalogue::release();
        $pins=SuitePackage::pins();
        return array_map(static fn(string $side): string=>$pins[$release['apps'][$release['routes'][$id][$side]]['slug']]['version'],
            ['source','destination']);
    }

    public static function capability(string $id,string $source,string $destination): ?array
    {
        if (!isset(self::SCOPES[$id]) || self::versions($id)!==[$source,$destination]
            || Environment::get('SUITES_HANDOFF_REVIEW')!=='1' || !SuiteFlags::privateLookups()
            || !is_file(__DIR__.'/private/Guest.php')) return null;
        $d=SuiteCatalogue::route($id);
        $flags=MiningContract::flags();
        $lookup=$id==='C442';
        if (!$flags['read'] || (!$lookup && (!$flags['events'] || !SuiteFlags::reviewInbox()))
            || (in_array('finance',$d['policies'],true) && !SuiteFlags::financeReview())) return null;
        require_once __DIR__.'/private/Guest.php';
        $rule=__DIR__.'/private/rules/'.Rule::group($id).'.php';
        require_once $rule;
        $digest=SuiteStore::digest(['handoff-v1',self::SCOPES[$id],$d,SuitePackage::DIGEST,
            hash_file('sha256',__FILE__),hash_file('sha256',$rule)]);
        return ['state'=>'draft','reason'=>null,'enabled'=>false,'ready'=>true,'adapterRevision'=>$digest,
            'recipe'=>null,'requiredVersions'=>['source'=>$source,'destination'=>$destination],
            'workflow'=>$lookup?'lookup':'review','reviewOnly'=>!$lookup,'partial'=>true,
            'requires'=>self::SCOPES[$id],'supportedFields'=>$d['fields']];
    }

    private function proof(array $value): string
    {
        return hash_hmac('sha256',MiningContract::canonical($value),$this->secret);
    }

    private function find(string $sql,array $values): array
    {
        $q=$this->db->prepare($sql.' FOR UPDATE');
        $q->execute($values);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        PolicyFailure::check($row!==false && $q->fetch()===false,'membership_changed');
        return $row;
    }

    private function binding(string $actor,array $p,string $op): array
    {
        $keys=['suite','route','id','target','reviewer','permission','fields','confirmSite','confirmEvidence'];
        $id=$p['route']??null;
        PolicyFailure::check(is_string($id) && isset(self::SCOPES[$id]),'unknown_contract');
        $d=SuiteCatalogue::route($id);
        $finance=in_array('finance',$d['policies'],true);
        if ($finance) {
            $keys=[...$keys,'period','confirmOpenPeriod','confirmNoDuplicate'];
            PolicyFailure::check(($p['confirmOpenPeriod']??null)===true && ($p['confirmNoDuplicate']??null)===true
                && is_string($p['period']??null) && preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D',$p['period'],$m)===1
                && checkdate((int)$m[2],(int)$m[3],(int)$m[1]),'period_required');
        }
        PolicyFailure::check(!array_diff($keys,array_keys($p)) && count($p)===count($keys)
            && $p['confirmSite']===true && $p['confirmEvidence']===true && $p['fields']===$d['fields']
            && $p['permission']===self::SCOPES[$id],'consent_required');
        foreach (['suite','id','target','reviewer'] as $k) {
            PolicyFailure::check(is_string($p[$k]) && preg_match('/^[A-Za-z0-9_.-]{1,64}$/D',$p[$k])===1);
        }
        $pair=$this->find("SELECT s.id,s.business_id,s.owner_id,s.site,s.revision,s.release_id,s.selection_json,r.source_id,r.destination_id,
            r.adapter_revision,r.mapping_digest,a.version av,b.version bv,a.installation_id ai,b.installation_id bi
            FROM suite_installations s JOIN suite_route_refs r ON r.suite_id=s.id AND r.site=s.site
            JOIN suite_app_refs a ON a.suite_id=s.id AND a.app_id=r.source_id AND a.logical_id=?
            JOIN suite_app_refs b ON b.suite_id=s.id AND b.app_id=r.destination_id AND b.logical_id=?
            JOIN workspace_businesses w ON w.id=s.business_id AND w.owner_id=s.owner_id
            WHERE s.id=? AND s.state='active' AND s.release_id=? AND r.route_id=? AND r.state IN ('draft','blocked')
              AND r.link_id IS NULL AND r.source_id<>r.destination_id",
            [$d['source'],$d['destination'],$p['suite'],SuiteCatalogue::DIGEST,$id]);
        PolicyFailure::check(\FormLogic\Services\Suites\SuiteRollout::allowsInstallation($pair),'suite_rollout_restricted');
        $owner=$pair['owner_id'];
        $lookup=$id==='C442';
        $member=in_array($op,['lookup','inspect','reviewed','rejected'],true);
        PolicyFailure::check($owner!==$p['reviewer'] && $actor===($member?$p['reviewer']:$owner));
        PolicyFailure::check(in_array($op,$lookup?['preview','grant','lookup']:['preview','grant','send','inspect','reviewed','rejected'],true));
        $cap=self::capability($id,$pair['av'],$pair['bv']);
        PolicyFailure::check($cap && $cap['adapterRevision']===$pair['adapter_revision']
            && SuiteStore::reviewedRelease($this->db,true),'adapter_unavailable');
        foreach (['source'=>'ai','destination'=>'bi'] as $side=>$ik) {
            $app=$pair[$side.'_id'];
            $slug=SuiteCatalogue::release()['apps'][$d[$side]]['slug'];
            $pin=SuitePackage::pins()[$slug];
            $record=$this->find("SELECT a.settings,u.role_id,u.id membership_id,i.app_ids,i.pack_id
                FROM apps a JOIN workspace_instances w ON w.app_id=a.id AND w.enrolled_by=a.owner_id
                JOIN pack_installations i ON i.id=w.installation_id AND i.user_id=a.owner_id
                JOIN app_users u ON u.app_id=a.id AND u.status='active' AND u.user_id=?
                WHERE a.id=? AND a.owner_id=? AND a.status<>'archived' AND w.business_id=? AND w.site=?
                  AND i.id=? AND i.catalog_id IS NULL AND i.pack_version=?",
                [$p['reviewer'],$app,$owner,$pair['business_id'],$pair['site'],$pair[$ik],$pin['version']]);
            $settings=json_decode($record['settings']?:'{}',true,64,JSON_THROW_ON_ERROR);
            PolicyFailure::check($pin['version']===$pair[$side==='source'?'av':'bv'] && $pin['schema']>=3
                && preg_replace('/-(app-only|copy)-[0-9a-f]{6,14}$/D','',$record['pack_id'])===$slug
                && json_decode($record['app_ids'],true,8,JSON_THROW_ON_ERROR)===[$app]
                && empty($settings['sharedDatabaseAppId']) && empty($settings['sourceProtected'])
                && $this->native->databaseAppId($app)===$app && $this->native->hasManagedDatabase($app)
                && $this->users->isAppOwner($app,$owner)
                && $this->users->hasPermission($app,$p['reviewer'],AppPermissions::VIEW_ALL_RESPONSES)
                && ($lookup || $this->users->hasPermission($app,$p['reviewer'],AppPermissions::EDIT_RESPONSES)),
                'membership_changed');
            $project=$this->native->get($app);
            PolicyFailure::check($project && hash_equals($pin['project'],SuitePackage::projectDigest($project)),'instance_changed');
            $pair[$side.'_role']=[$record['membership_id'],$record['role_id'],$this->native->projectKey($app)];
        }
        return $pair;
    }

    /** Explicit cancellation remains possible after either installation is suspended. */
    public function revoke(string $owner,string $id): void
    {
        $q=$this->db->prepare('UPDATE suite_handoff_grants SET revoked_at=? WHERE id=? AND owner_id=? AND revoked_at IS NULL');
        $q->execute([time(),$id,$owner]);
        PolicyFailure::check($q->rowCount()===1);
    }

    /** The deep link contains only the opaque grant ID. A link alone confers no access. */
    public function recipient(string $actor,string $operation,string $id,string $confirm,bool $manual): array
    {
        PolicyFailure::check(in_array($operation,['inspect','lookup','reviewed','rejected'],true));
        $q=$this->db->prepare('SELECT scope_json FROM suite_handoff_grants WHERE id=? AND reviewer_id=?
            AND revoked_at IS NULL AND expires_at>?');
        $q->execute([$id,$actor,time()]);
        $json=$q->fetchColumn();
        PolicyFailure::check(is_string($json));
        $scope=json_decode($json,true,12,JSON_THROW_ON_ERROR);
        PolicyFailure::check($scope['id']===$id && $scope['reviewer']===$actor);
        if ($operation==='inspect' && $scope['route']==='C442') $operation='lookup';
        $result=$this->run($actor,$operation,$scope,$confirm,$manual);
        return $result+['route'=>$scope['route'],'purpose'=>SuiteCatalogue::route($scope['route'])['purpose']];
    }

    public function run(string $actor,string $operation,array $scope,string $confirmation='',bool $manual=false): array
    {
        PolicyFailure::check(!$this->db->inTransaction() && $actor!=='');
        $this->db->beginTransaction();
        try {
            $pair=$this->binding($actor,$scope,$operation);
            $result=$this->native->withDatabase($pair['source_id'],function(PDO $a) use ($pair,$scope,$operation,$confirmation,$manual) {
                return $this->native->withDatabase($pair['destination_id'],function(PDO $b) use ($pair,$scope,$operation,$confirmation,$manual,$a) {
                    // Hold both snapshots through verification and the single durable write.
                    $a->exec('BEGIN IMMEDIATE');
                    try {
                        $b->beginTransaction();
                        try {
                            $result=$this->exchange($a,$b,$pair,$scope,$operation,$confirmation,$manual);
                            $b->commit();
                            $this->db->commit();
                            return $result;
                        } finally {
                            if ($b->inTransaction()) $b->rollBack();
                        }
                    } finally { $a->exec('ROLLBACK'); }
                },true);
            },true);
            return $result;
        } catch (\DomainException) {
            throw new PolicyFailure('mapping_changed',409);
        } finally {
            if ($this->db->inTransaction()) $this->db->rollBack();
        }
    }

    private function exchange(PDO $a,PDO $b,array $pair,array $scope,string $op,string $token,bool $manual): array
    {
        $id=$scope['id'];
        $route=$scope['route'];
        $owner=$pair['owner_id'];
        $reviewer=$scope['reviewer'];
        $finance=isset($scope['period']);
        $grant=null;
        if ($op!=='preview') {
            $q=$this->db->prepare('SELECT * FROM suite_handoff_grants WHERE id=? FOR UPDATE');
            $q->execute([$id]);
            $grant=$q->fetch(PDO::FETCH_ASSOC);
            PolicyFailure::check(($op==='grant' && !$grant) || ($grant && $grant['suite_id']===$pair['id']
                && $grant['route_id']===$route && $grant['reviewer_id']===$reviewer && $grant['owner_id']===$owner
                && $grant['permission_code']===$scope['permission'] && !$grant['revoked_at'] && $grant['expires_at']>time()));
        }
        $q=$a->prepare("SELECT * FROM suite_handoff_releases r WHERE r.id=? AND r.route=?
            AND r.owner=? AND r.app=? AND r.receiver=? AND r.created<=? AND r.expires>?
            AND NOT EXISTS (SELECT 1 FROM suite_handoff_withdrawals w WHERE w.release_id=r.id)");
        $q->execute([$id,$route,$owner,$pair['source_id'],$pair['destination_id'],time(),time()]);
        $release=$q->fetch(PDO::FETCH_ASSOC);
        PolicyFailure::check((bool)$release,'release_unavailable');
        foreach (['source'=>$a,'destination'=>$b] as $side=>$db) {
            $schema=SuitePackage::pins()[SuiteCatalogue::release()['apps'][SuiteCatalogue::route($route)[$side]]['slug']]['schema'];
            $table=$db->query("SELECT name FROM sqlite_master WHERE type='table' AND name IN ('settings','app_settings')")->fetchColumn();
            PolicyFailure::check(in_array($table,['settings','app_settings'],true)
                && (int)$db->query('PRAGMA user_version')->fetchColumn()===$schema
                && $db->query("SELECT setup_completed FROM $table")->fetchAll(PDO::FETCH_COLUMN)===[1],'setup_required');
        }
        $rule='App\\Handoff\\'.Rule::group($route);
        $input=json_decode($release['supplement'],true,12,JSON_THROW_ON_ERROR);
        $s=$rule::source($route,$a,$release['source_key'],$input);
        PolicyFailure::check(hash_equals($release['snapshot'],Guest::snapshot($s)) && $s['claim']===$release['claim'],'mapping_changed');
        $local=$rule::target($route,$b,$scope['target'],$s['facts'],$s['match']);
        $facts=[];
        PolicyFailure::check(count($scope['fields'])===count($s['facts']) && $local!==[] && $s['snapshot']!==[],'mapping_changed');
        foreach ($scope['fields'] as $field) {
            $v=$s['facts'][$field]??null;
            PolicyFailure::check((is_string($v) && $v!=='' && strlen($v)<=128) || (is_int($v) && $v>0),'invalid_value');
            $facts[$field]=str_ends_with($field,'_ref')?$this->proof(['ref',$pair,$id,$field,$v]):$v;
        }
        $proof=$this->proof(['owner',MiningContract::epoch(),$pair,$release,$scope,$local,$facts]);
        $digest=$this->proof(['payload',$proof,$facts]);
        if ($op==='preview') {
            return ['fields'=>$facts,'confirm'=>$proof,'expires'=>$release['expires'],'permission'=>$scope['permission']];
        }
        if ($grant) {
            PolicyFailure::check(hash_equals($grant['consent_digest'],$proof) && hash_equals($grant['evidence_digest'],$digest)
                && (int)$grant['expires_at']===(int)$release['expires'],'mapping_changed');
        }
        if ($op==='grant') {
            PolicyFailure::check($manual && hash_equals($proof,$token),'stale_preview');
            if (!$grant) {
                $this->db->prepare('INSERT INTO suite_handoff_grants(id,suite_id,route_id,owner_id,reviewer_id,
                    permission_code,scope_json,evidence_digest,consent_digest,granted_at,expires_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$id,$pair['id'],$route,$owner,$reviewer,$scope['permission'],SuiteStore::json($scope),
                        $digest,$proof,time(),$release['expires']]);
            }
            return ['status'=>'granted','sendToken'=>$this->proof(['send',$proof])];
        }
        if ($op==='lookup') return ['status'=>'lookup','fields'=>$facts];
        $q=$b->prepare('SELECT * FROM suite_handoff_inbox WHERE id=?');
        $q->execute([$id]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        $receipt=[$id,$route,$pair['destination_id'],$reviewer,$owner,$scope['target'],$scope['permission'],(int)$release['expires']];
        if ($row) {
            PolicyFailure::check([$row['id'],$row['route'],$row['app'],$row['reviewer'],$row['owner'],$row['target_key'],
                $row['purpose'],(int)$row['expires']]===$receipt
                && hash_equals($this->proof(['sent',$proof,$receipt,(int)$row['created']]),$row['proof']),'receipt_changed');
        }
        if ($op==='send') {
            PolicyFailure::check(hash_equals($this->proof(['send',$proof]),$token),'stale_preview');
            if (!$row) {
                $now=time();
                $q=$b->prepare('INSERT INTO suite_handoff_inbox(id,route,app,reviewer,owner,target_key,purpose,expires,created,proof)
                    VALUES(?,?,?,?,?,?,?,?,?,?)');
                $q->execute([...$receipt,$now,$this->proof(['sent',$proof,$receipt,$now])]);
            }
            return ['status'=>'sent','receipt'=>$id];
        }
        PolicyFailure::check((bool)$row,'not_sent');
        $confirm=$this->proof(['review',$proof,$row['proof'],$reviewer]);
        $q=$b->prepare('SELECT * FROM suite_handoff_decisions WHERE receipt=?');
        $q->execute([$id]);
        $decision=$q->fetch(PDO::FETCH_ASSOC);
        if ($decision) {
            PolicyFailure::check($decision['actor']===$reviewer && hash_equals(
                $this->proof(['outcome',$confirm,$decision['outcome'],(int)$decision['decided']]),$decision['proof']),'receipt_changed');
        }
        $state=$decision['outcome']??'pending';
        if ($op!=='inspect') {
            PolicyFailure::check($manual,'manual_approval_required');
            PolicyFailure::check(hash_equals($confirm,$token),'stale_preview');
            PolicyFailure::check(!$decision || $state===$op,'already_decided');
            if (!$decision) {
                $now=time();
                $b->prepare('INSERT INTO suite_handoff_decisions(receipt,actor,outcome,decided,proof) VALUES(?,?,?,?,?)')
                    ->execute([$id,$reviewer,$op,$now,$this->proof(['outcome',$confirm,$op,$now])]);
                $state=$op;
            }
        }
        $result=['status'=>$state,'digest'=>$digest,'fields'=>($state==='rejected' || ($finance && $state!=='reviewed'))?[]:$facts];
        if ($state==='pending') {
            $result['confirm']=$confirm;
            if ($finance) $result+=['evidence'=>$release['evidence'],'period'=>$scope['period']];
        }
        return $result;
    }
}
