<?php
declare(strict_types=1);

namespace FormLogic\LocalTrials;

use FormLogic\Database\MySQLConnection;
use FormLogic\Services\{NativeAppService,SoftnPackCatalog};
use FormLogic\Services\Suites\{SuiteCatalogue,SuiteFlags,SuiteImporter,SuitePackage,SuiteStore};
use FormLogic\Services\Workspace\{ExtensionReview,FieldContract,MiningContract,PolicyFailure,ReviewJournal};
use PDO;

/**
 * Private X001 resolver. The owner attests to a particular observation and
 * approves a live project/property pair. The journal has no sign-off command.
 * Never registered with HTTP, the public catalogue or the delivery worker.
 */
final class SiteDiaryTrial
{
    private const SOURCE = 'sitepulse-site-diary-softn';
    private const TARGET = 'FL-028';
    private const PURPOSE = 'manual-review/X001';
    private const OPS = ['accept','private','propose','reject','review'];
    private PDO $db;

    public function __construct(
        MySQLConnection $mysql,
        private SuiteStore $store,
        private NativeAppService $native,
        private SuiteImporter $importer,
        private SoftnPackCatalog $catalogue,
        private string $projects
    ) {
        $this->db=$mysql->getConnection();
        $root=getenv('WORKSPACE_TEST_ROOT');
        PolicyFailure::check(PHP_SAPI==='cli' && getenv('FORMLOGIC_DIARY_TRIAL')==='1' && getenv('APP_ENV')==='testing'
            && $root && is_dir("$root/data") && realpath("$root/data")===realpath($this->db->query('SELECT @@datadir')->fetchColumn())
            && preg_match('/^fl_test_[a-f0-9]{16}$/D',(string)$this->db->query('SELECT DATABASE()')->fetchColumn())===1
            && get_class($importer)===SuiteImporter::class, 'disposable_host_required');
    }

    private static function seal(array $data): string
    {
        return hash_hmac('sha256',SuiteStore::json($data),MiningContract::epoch());
    }

    /**
     * The design inventory names source archives. The install catalogue pins
     * compiled projects. Validate both independently, then compare every PHP,
     * migration and database definition including the runtime entry point.
     */
    private function evidence(string $side, string $app, array $spec): array
    {
        $item=$spec['evidence'][$side];
        $slug=$item['slug'];
        $meta=$this->catalogue->getMeta($slug,true);
        $original=$side==='destination' ? "$this->projects/FL-028/pack/$slug.softn" : ($meta['_archivePath']??'');
        PolicyFailure::check($meta && is_file($original) && !is_link($original)
            && hash_file('sha256',$original)===$item['archive'], 'endpoint_changed',409);
        $raw=NativeAppService::extractProjectFromArchive($original)['files'];
        $project=$this->native->project($app);
        $pin=SuitePackage::pins()[$slug];
        PolicyFailure::check($project && $pin['version']===$item['version']
            && hash_equals($pin['project'],SuitePackage::projectDigest($project))
            && $this->native->databaseAppId($app)===$app && $this->native->hasManagedDatabase($app),'endpoint_changed',409);
        $built=$project['files'];
        $manifest=static fn(array $files)=>json_decode($files['manifest.json'],true,64,JSON_THROW_ON_ERROR);
        $before=$manifest($raw);
        $now=$manifest($built);
        foreach (['id','version','backend','databases'] as $key) {
            PolicyFailure::check($before[$key]===$now[$key],'endpoint_changed',409);
        }
        $root=$side==='destination'?'backend/':'server/';
        $backend=static function(array $files) use ($root): array {
            $parts=array_filter($files,static fn($name)=>str_starts_with($name,$root),ARRAY_FILTER_USE_KEY);
            ksort($parts);
            return $parts;
        };
        $sql=$built[$now['databases'][0]['seedSql']];
        $schema=hash('sha256',str_starts_with($sql,"\xef\xbb\xbf")?substr($sql,3):$sql);
        PolicyFailure::check($backend($raw)===$backend($built) && $schema===$item['schema'],'endpoint_changed',409);
        return [$side.'_pack'=>$spec[$side],$side.'_version'=>$now['version'],$side.'_schema'=>$schema,
            $side.'_archive'=>hash_file('sha256',$original),$side.'_project'=>$pin['project']];
    }

    private function read(string $app,string $sql,array $args): array
    {
        return $this->native->withDatabase($app,static function(PDO $db) use ($sql,$args) {
            $db->exec('PRAGMA query_only=ON');
            $q=$db->prepare($sql);
            $q->execute($args);
            $row=$q->fetch(PDO::FETCH_ASSOC);
            PolicyFailure::check((bool)$row,'mapping_missing',409);
            return $row;
        },requirePrimary:true);
    }

    private function resolve(string $owner,array $input,bool $requireEnrolment): array
    {
        $s=$this->store;
        $flags=MiningContract::flags();
        PolicyFailure::check(SuiteFlags::delivery() && $flags['events'] && SuiteStore::reviewedRelease($this->db,true),'delivery_paused');
        $keys=['suite','diary','project','defect','property','observedAt','expiresAt'];
        PolicyFailure::check(count($input)===count($keys) && !array_diff($keys,array_keys($input)),'invalid_observation');
        foreach (['suite','diary','property'] as $key) {
            PolicyFailure::check(is_string($input[$key]) && $input[$key]!=='' && strlen($input[$key])<=100,'invalid_observation');
        }
        foreach (['project','defect','expiresAt'] as $key) {
            PolicyFailure::check(is_int($input[$key]) && $input[$key]>0,'invalid_observation');
        }
        $at=$input['observedAt'];
        PolicyFailure::check(is_string($at) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D',$at)===1
            && ($instant=strtotime($at))!==false && $at===gmdate('Y-m-d\TH:i:s\Z',$instant)
            && $instant>0 && $instant<=time(),'invalid_observation');
        PolicyFailure::check($input['expiresAt']>time() && $input['expiresAt']<=time()+86400,'expired_grant');
        $account=$s->actor($owner);
        $suite=$s->suite($owner,$input['suite'],true);
        PolicyFailure::check($suite['state']==='active' && $suite['release_id']===SuiteCatalogue::DIGEST,'inactive_suite',409);
        $business=$suite['business_id'];
        $site=$suite['site'];
        $source=$input['diary'];
        $receipt=$s->one('SELECT * FROM suite_import_receipts WHERE app_id=? AND actor=? AND business_id=? AND site=? FOR UPDATE',
            [$source,$owner,$business,$site]);
        $bound=$s->one('SELECT * FROM suite_app_refs WHERE suite_id=? AND logical_id=? FOR UPDATE',[$input['suite'],self::TARGET]);
        PolicyFailure::check($receipt!==[] && $bound!==[],'wrong_installation');
        $target=$bound['app_id'];
        $slugs=[self::SOURCE=>self::SOURCE,self::TARGET=>SuiteCatalogue::release()['apps'][self::TARGET]['slug']];
        $pre=$this->importer->preflight($owner,$business,$site,$slugs,[self::SOURCE=>$source,self::TARGET=>$target]);
        PolicyFailure::check(!$pre['blockers'] && $pre['apps'][self::SOURCE]['installationId']===$receipt['installation_id']
            && $pre['apps'][self::TARGET]['installationId']===$bound['installation_id'],'wrong_installation');
        foreach ([$source=>$receipt,$target=>$bound] as $app=>$row) {
            $member=$s->one('SELECT * FROM workspace_instances WHERE app_id=? FOR UPDATE',[$app]);
            if (!$member && $app===$source && !$requireEnrolment) continue;
            PolicyFailure::check($member && $member['business_id']===$business && $member['site']===$site
                && $member['enrolled_by']===$owner && $member['installation_id']===$row['installation_id'],'membership_changed');
        }

        $contract=ExtensionReview::contract('X001');
        $spec=ExtensionReview::specification('X001');
        $context=$this->evidence('source',$source,$spec)+$this->evidence('destination',$target,$spec);
        $defect=$this->read($source,"SELECT d.id,d.project_id,d.status,d.updated_at,p.updated_at AS project_epoch,p.site_address
            FROM defects d JOIN projects p ON p.id=d.project_id JOIN business_settings b ON b.id=1
            WHERE d.id=? AND d.project_id=? AND d.is_sample=0 AND p.is_sample=0 AND d.status IN ('Open','In Progress')
                AND p.status='Active' AND b.setup_done=1",[$input['defect'],$input['project']]);
        $property=$this->read($target,"SELECT p.id,p.version,p.lot_or_address FROM properties p JOIN settings s ON s.id=1
            WHERE p.id=? AND p.is_demo=0 AND p.status='in_handover' AND p.clean_completion_issued_at=''
                AND s.setup_completed=1",[$input['property']]);
        PolicyFailure::check($site!=='' && $site===$defect['site_address'] && $site===$property['lot_or_address'],'cross_site');
        $scope=['source_install'=>$source,'destination_install'=>$target,'purpose'=>self::PURPOSE,
            'source_business'=>$business,'source_site'=>$site,'expires_at'=>$input['expiresAt']];
        $aliases=[];
        $values=['observed_at'=>['value'=>$at,'zone'=>'UTC']];
        foreach (['site_ref'=>[$input['project'],$input['property']],'defect_ref'=>[$input['defect']]] as $field=>$ids) {
            $values[$field]=self::seal([$scope,$field,$ids]);
            $aliases[$field]=$scope+['active'=>true,'value'=>$values[$field]];
        }
        $context+=$scope+['destination_business'=>$business,'destination_site'=>$site,'grant_purpose'=>self::PURPOSE,
            'actor'=>$owner,'release_actor'=>$owner,'reviewer'=>$owner,'effect'=>'review/X001',
            'record'=>(string)$defect['id'],'requested_record'=>(string)$input['defect'],
            'version'=>(int)$defect['updated_at'],'requested_version'=>(int)$defect['updated_at'],
            'alias_bindings'=>$aliases,'permitted_fields'=>$contract['fields'],'proof'=>['approvedSite'=>$values['site_ref']]];
        $fields=FieldContract::project($contract,$contract['fields'],$values)['source'];
        ExtensionReview::validate('X001',$fields,$context['proof']);
        $install=$receipt['installation_id'];
        $digest=self::seal([$contract,$context,$input,$defect,$property,$account,$suite['revision'],$install,$bound['installation_id']]);
        return compact('digest','fields','values','contract','context','install');
    }

    public function preview(string $owner,array $selection): array
    {
        return $this->store->transaction(fn()=>array_intersect_key($this->resolve($owner,$selection,false),
            ['fields'=>true,'digest'=>true]));
    }

    /** One explicit decision scopes this owner, these instances and the three X001 fields. */
    public function approve(string $owner,array $selection,string $confirmation): string
    {
        $s=$this->store;
        return $s->exclusive($owner,fn()=>$s->transaction(function() use ($owner,$selection,$confirmation,$s) {
            $state=$this->resolve($owner,$selection,false);
            PolicyFailure::check(hash_equals($state['digest'],$confirmation),'stale_preview',409);
            $c=$state['context'];
            $key=SuiteStore::digest(['X001',$c['source_install'],$c['destination_install'],$c['record']]);
            $existing=$s->one('SELECT id,digest,status FROM workspace_links WHERE source_id=? AND recipe=? AND binding_key=? FOR UPDATE',
                [$c['source_install'],'X001',$key]);
            if ($existing) {
                PolicyFailure::check(hash_equals($existing['digest'],$confirmation) && $existing['status']==='review','existing_effect',409);
                return $existing['id'];
            }
            if (!$s->one('SELECT app_id FROM workspace_instances WHERE app_id=? FOR UPDATE',[$c['source_install']])) {
                $s->sql('INSERT INTO workspace_instances(app_id,business_id,installation_id,site,enrolled_by,enrolled_at)
                    VALUES(?,?,?,?,?,?)',[$c['source_install'],$c['source_business'],$state['install'],$c['source_site'],$owner,time()]);
            }
            $id=SuiteStore::id();
            $s->sql('INSERT INTO workspace_links
                (id,business_id,source_id,destination_id,recipe,binding_key,contract_version,revision,status,approved_by,approved_at,digest,policy_json)
                VALUES(?,?,?,?,?,?,1,1,?,?,?,?,?)',[$id,$c['source_business'],$c['source_install'],$c['destination_install'],
                    'X001',$key,'review',$owner,time(),$confirmation,SuiteStore::json($selection)]);
            foreach (self::OPS as $op) {
                $s->sql('INSERT INTO workspace_grants(link_id,actor,operation,fields_json,site,revision) VALUES(?,?,?,?,?,1)',
                    [$id,$owner,$op,SuiteStore::json($c['permitted_fields']),$c['source_site']]);
            }
            $s->sql('INSERT INTO workspace_audit(id,link_id,revision,actor,action,trace_id,occurred_at) VALUES(?,?,1,?,?,?,?)',
                [SuiteStore::id(),$id,$owner,'diary_review_approved',$confirmation,time()]);
            return $id;
        }));
    }

    /** Journalled decisions never execute a guest mutation or a sign-off. */
    public function run(string $owner,string $link,string $op,?string $preview=null,?string $reason=null): array
    {
        $s=$this->store;
        return (new ReviewJournal($this->db))->run('X001',$op,function() use ($owner,$link,$reason,$s) {
            $row=$s->one("SELECT * FROM workspace_links WHERE id=? AND approved_by=? AND recipe='X001' AND status='review'
                AND revision=1 AND contract_version=1 FOR UPDATE",[$link,$owner]);
            PolicyFailure::check($row!==[] && $row['approved_by']===$owner,'access_required');
            $grants=$s->rows('SELECT operation,fields_json,site FROM workspace_grants WHERE link_id=? AND actor=? AND revision=1
                ORDER BY operation FOR UPDATE',[$link,$owner]);
            PolicyFailure::check(array_column($grants,'operation')===self::OPS,'grant_changed');
            $state=$this->resolve($owner,SuiteStore::decode($row['policy_json']),true);
            $c=$state['context'];
            PolicyFailure::check(hash_equals($row['digest'],$state['digest']) && $c['source_install']===$row['source_id']
                && $c['destination_install']===$row['destination_id'] && $c['source_business']===$row['business_id'],'stale_record',409);
            foreach ($grants as $grant) {
                PolicyFailure::check($grant['site']===$c['source_site']
                    && SuiteStore::decode($grant['fields_json'])===$c['permitted_fields'],'grant_changed');
            }
            $c+=['link'=>$row['id'],'grant_revision'=>1,'committed_at'=>(int)$row['approved_at'],'replicated'=>false,
                'grants'=>array_column($grants,'operation'),'reason'=>$reason,'read'=>true,'write'=>true,'active'=>true,
                'owners_approved'=>true,'grants_current'=>true,'versions_current'=>true,'mapping_verified'=>true,
                'authority_verified'=>true,'source_current'=>true,'purpose_justified'=>true,'fields_previewed'=>true,
                'restricted_audit'=>true,'release_confirmed'=>true];
            return [$state['contract'],$c,static fn()=>[$state['values'],[]]];
        },$preview);
    }
}
