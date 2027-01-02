<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use FormLogic\Constants\AppPermissions;
use FormLogic\Database\MySQLConnection;
use FormLogic\Services\AppUserService;
use FormLogic\Services\NativeAppService;
use FormLogic\Services\Suites\SuiteRoutes;
use PDO;

/** Explicit business membership and opt-in, non-transitive, fixed-field links. */
final class WorkspaceService
{
    use RequestInbox, IndependentReview;
    use TicketDelivery;
    use HireReview;
    use Delivery, BusinessDirectory, RoomReview, RoadDelivery;

    private PDO $db;
    private MiningAdapter $adapter;
    private StockTransfer $stock;

    public function __construct(MySQLConnection $mysql, private NativeAppService $native, private AppUserService $users)
    {
        $this->db=$mysql->getConnection();
        $this->adapter=new MiningAdapter($native);
        $this->stock=new StockTransfer($native);
    }

    private static function uuid(): string
    {
        return bin2hex(random_bytes(16));
    }

    private function sql(string $sql, array $args=[]): \PDOStatement
    {
        $q=$this->db->prepare($sql);
        $q->execute($args);
        return $q;
    }

    private function one(string $sql,array $args=[]): array
    {
        return $this->sql($sql,$args)->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    private static function input(array $data,string $key,int $max=100): string
    {
        $v=$data[$key] ?? null;
        PolicyFailure::check(is_string($v) && trim($v)!=='' && strlen($v)<=$max && !preg_match('/[\x00-\x1f]/',$v),'invalid_input',422);
        return trim($v);
    }

    private function lock(): string
    {
        return $this->db->inTransaction() ? ' FOR UPDATE' : '';
    }

    private function audit(array $link,string $actor,string $action,string $trace=''): void
    {
        $this->sql('INSERT INTO workspace_audit(id,link_id,revision,actor,action,trace_id,occurred_at) VALUES (?,?,?,?,?,?,?)',
            [self::uuid(),$link['id'],$link['revision'],$actor,$action,$trace ?: self::uuid(),time()]);
    }

    private function app(string $id,string $actor,bool $owner=true): array
    {
        $app=$this->one('SELECT id,name,owner_id,slug,status FROM apps WHERE id=?'.$this->lock(),[$id]);
        PolicyFailure::check($app && $app['id']===$id && (!$owner || $app['owner_id']===$actor)
            && $app['status']!=='archived' && $this->users->hasPermission($id,$actor,AppPermissions::VIEW_ALL_RESPONSES));
        return $app;
    }

    /** The app UUID addresses one installation member, not every copy of its pack. */
    private function instance(string $id,string $owner): array
    {
        $this->app($id,$owner);
        $install=$this->sql('SELECT id FROM pack_installations WHERE user_id=? AND JSON_CONTAINS(app_ids, JSON_QUOTE(?))',
            [$owner,$id])->fetchAll(PDO::FETCH_COLUMN);
        PolicyFailure::check(count($install)===1, 'installed_instance_required',409);
        $info=$this->adapter->describe($id);
        PolicyFailure::check($info['ready'] && $info['site']!=='' && strlen($info['site'])<=100,'setup_required',409);
        $member=$this->one('SELECT * FROM workspace_instances WHERE app_id=?'.$this->lock(),[$id]);
        if ($member) PolicyFailure::check($member['installation_id']===$install[0] && $member['enrolled_by']===$owner
            && $member['site']===$info['site'],'membership_changed',409);
        return $info + ['app'=>$id,'installation'=>$install[0],'business'=>$member['business_id'] ?? null];
    }

    private function permission(string $source,string $dest,string $actor,string $op): void
    {
        foreach ([$source,$dest] as $id) {
            $this->app($id,$actor,false);
            if ($op!=='read') PolicyFailure::check($this->users->hasPermission($id,$actor,AppPermissions::EDIT_RESPONSES));
        }
    }

    /** Stable pagination across both app roles. Return metadata only after checking each grant. */
    private function appLinks(string $id,string $actor,bool $owner,mixed $cursor='',?string $only=null): array
    {
        $scope='links/'.$id.'/'.$actor;
        $after=self::decodeCursor($scope,$cursor);
        $args=[$actor,'read',$id,$id];
        $where='';
        if ($only!==null) {
            $where=' AND id=?';
            $args[]=$only;
        } elseif ($after!=='') {
            [$rank,$stamp,$last]=explode('/',$after,3);
            $where=' AND (bucket>? OR (bucket=? AND (approved_at<? OR (approved_at=? AND id>?))))';
            array_push($args,$rank,$rank,$stamp,$stamp,$last);
        }
        $rows=$this->sql("SELECT * FROM (
                SELECT l.*, CASE WHEN l.status IN ('read','commands') THEN 0 ELSE 1 END bucket
                FROM workspace_links l JOIN workspace_grants g ON g.link_id=l.id AND g.actor=? AND g.operation=?
                WHERE l.source_id=? OR l.destination_id=?
            ) permitted WHERE 1=1 $where ORDER BY bucket,approved_at DESC,id LIMIT 51",$args)->fetchAll(PDO::FETCH_ASSOC);
        $next=null;
        if (count($rows)>50) {
            array_pop($rows);
            $last=end($rows);
            $position=implode('/',[$last['bucket'],$last['approved_at'],$last['id']]);
            $next=base64_encode(hash_hmac('sha256',$scope."\0".$position,MiningContract::epoch(),true).$position);
        }
        $links=[];
        foreach ($rows as $link) {
            try {
                $grantPolicy=$this->authorise($link,$actor,'read');
                if (isset($grantPolicy['reviewerId']) && $actor===$grantPolicy['reviewerId'] && $id!==$link['destination_id']) continue;
                $status=$link['status'];
            } catch (\Throwable) {
                if (!$owner || $link['approved_by']!==$actor) continue;
                $status=in_array($link['status'],['paused','revoked'],true) ? $link['status'] : 'incompatible';
            }
            $links[]=['id'=>$link['id'],'recipe'=>$link['recipe'],'revision'=>(int)$link['revision'],'status'=>$status,
                'syncedAt'=>$link['synced_at'],'source'=>$link['source_id'],'destination'=>$link['destination_id'],
                'approvedBy'=>$link['approved_by'],'approvedAt'=>(int)$link['approved_at']];
        }
        return ['links'=>$links,'linksNext'=>$next];
    }

    private function overview(string $id,string $actor,?string $only=null): array
    {
        $app=$this->app($id,$actor,false);
        $owner=$actor===$app['owner_id'];
        $items=$businesses=[];
        if ($owner) {
            $businesses=$this->sql('SELECT id,label FROM workspace_businesses WHERE owner_id=? ORDER BY label LIMIT 100',[$actor])->fetchAll(PDO::FETCH_ASSOC);
            $all=$this->sql("SELECT id,slug,name FROM apps WHERE owner_id=? AND status<>'archived' ORDER BY name,id",[$actor]);
            foreach ($all->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $type=MiningContract::identity($this->native->installedManifest($row['id']),$row['id']);
                if (!$type) continue;
                try {
                    $instance=$this->instance($row['id'],$actor);
                    $row+=['type'=>$type,'site'=>$instance['site'],'version'=>$instance['version'],'business'=>$instance['business'],
                        'installation'=>$instance['installation'],'primary'=>true,'owner'=>$actor];
                } catch (\Throwable $e) {
                    $row+=['type'=>$type,'unavailable'=>$e instanceof PolicyFailure ? $e->getMessage() : 'unavailable'];
                }
                $items[]=$row;
            }
        }
        $page=$this->appLinks($id,$actor,$owner,'',$only);
        $recipes=MiningContract::recipes();
        // Advertise the optional action without changing existing review-only policy digests.
        foreach (HallSession::ROUTES as $key) {
            if (isset($recipes[$key])) $recipes[$key]['hallSessions']=true;
        }
        foreach (AvSession::ROUTES as $key) {
            if (isset($recipes[$key])) $recipes[$key]['avSessions']=true;
        }
        $optional=[];
        foreach (array_keys($recipes) as $key) $optional[$key]=ConnectionScope::optional($key);
        return ['enabled'=>true,'flags'=>MiningContract::flags(),'owner'=>$owner,'instances'=>$items,
            'businesses'=>$businesses,'recipes'=>$recipes,'optionalFields'=>$optional]+$page;
    }

    public function run(string $app,string $actor,array $input=[]): array
    {
        $op=self::input($input+['operation'=>'overview'],'operation',32);
        if (!MiningContract::flags()['read'] || NativeAppService::hasSandboxRootOverrides()) {
            if ($op==='overview') return ['enabled'=>false];
            throw new PolicyFailure('connections_disabled',403);
        }
        PolicyFailure::check($actor!=='' && $app!=='');
        if ($op==='link_page') {
            $owner=$this->app($app,$actor,false)['owner_id']===$actor;
            return $this->appLinks($app,$actor,$owner,$input['cursor']??'');
        }
        if ($op==='overview') return $this->overview($app,$actor,isset($input['link'])?self::input($input,'link'):null);
        $this->db->beginTransaction();
        try {
            $result=$this->command($app,$actor,$op,$input);
            $this->db->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function command(string $app,string $actor,string $op,array $in): array
    {
        if (in_array($op,['directory','pause_business'],true)) {
            return $this->directory($app,$actor,$in,$op==='pause_business');
        }
        if ($op==='business') {
            $this->instance($app,$actor);
            $label=self::input($in,'label');
            $existing=$this->one('SELECT id FROM workspace_businesses WHERE owner_id=? AND label=? FOR UPDATE',[$actor,$label]);
            if ($existing) return $existing;
            $id=self::uuid();
            $this->sql('INSERT INTO workspace_businesses(id,owner_id,label,created_at) VALUES(?,?,?,?)',[$id,$actor,$label,time()]);
            return ['id'=>$id];
        }
        if ($op==='reviewers') return $this->reviewers($app,$actor,$in);
        if ($op==='choices') {
            $this->app($app,$actor);
            $id=self::input($in,'instance');
            $instance=$this->instance($id,$actor);
            $current=$app===$id ? $instance : $this->instance($app,$actor);
            $business=self::input($in,'business');
            PolicyFailure::check((bool)$this->one('SELECT id FROM workspace_businesses WHERE id=? AND owner_id=?',[$business,$actor]));
            $contract=MiningContract::recipe(self::input($in,'recipe'));
            PolicyFailure::check(self::recipeFamily($in['recipe'],$current)===$contract['source'] && ($id===$app ||
                self::matchesReceiver($in['recipe'],$contract,$instance)),'wrong_family',409);
            foreach ([$current,$instance] as $item) PolicyFailure::check(!$item['business'] || $item['business']===$business,'cross_business');
            PolicyFailure::check($current['site']===$instance['site'],'cross_site',409);
            $scope=$id.'/'.$business.'/'.$actor.'/'.$in['recipe'];
            if (($in['recipe']==='C005' || MatchedInbox::supports($in['recipe'])) && $app!==$id) {
                $ref=self::input($in,'reference');
                $scope.='/'.$app.'/'.$ref;
                return self::page($scope,$this->adapter->matchingTargets($app,$id,$ref,self::decodeCursor($scope,$in['cursor']??''),$in['recipe']));
            }
            $after=self::decodeCursor($scope,$in['cursor'] ?? '');
            return self::page($scope,$this->adapter->choices($id,self::recipeFamily($in['recipe'],$instance),$after,$in['recipe']));
        }
        if ($op==='preview' || $op==='activate') {
            return $this->negotiate($app,$actor,$in,$op==='activate');
        }
        $id=self::input($in,'link');
        $link=$this->one('SELECT * FROM workspace_links WHERE id=? FOR UPDATE',[$id]);
        PolicyFailure::check($link && in_array($app,[$link['source_id'],$link['destination_id']],true));
        PolicyFailure::check(($in['revision'] ?? null)===(int)$link['revision'],'stale_revision',409);
        if (in_array($op,['pause','revoke'],true)) {
            PolicyFailure::check($actor===$link['approved_by']);
            $this->app($app,$actor);
            PolicyFailure::check($link['status']!=='revoked','revoked',409);
            $state=$op==='pause'?'paused':'revoked';
            $this->stopLink($link,$actor,$state);
            return ['status'=>$state];
        }
        $policy=$this->authorise($link,$actor,$op==='propose'?'propose':'read');
        if ($op==='export') return $this->exportPage($link,$actor,$in);
        if (TicketRequest::supports($link['recipe']) && $op!=='enable') {
            return $this->ticketReview($app,$actor,$op,$link,$policy,$in);
        }
        if (HireHost::supports($link['recipe']) && $op!=='enable') {
            return $this->hireReview($app,$actor,$op,$link,$policy,$in);
        }
        if (RequestCatalogue::supports($link['recipe']) && $op!=='enable') {
            return $this->requestInbox($app,$actor,$op,$link,$policy,$in);
        }
        if ($link['recipe']==='C089' && $op!=='enable') {
            return $this->roomReview($app,$actor,$op,$link,$policy,$in);
        }
        if ($policy['contract']['lookup']??false) {
            PolicyFailure::check($op==='inspect','read_only',403);
            if ($app===$link['destination_id']) {
                $policy=$this->authorise($link,$actor,'lookup');
                if (isset(PrivateLookup::ROUTES[$link['recipe']])) {
                    $policy=$this->authorise($link,$actor,'private');
                    if (isset($policy['confirmedWindow'])) $policy=$this->authorise($link,$actor,'vacancy');
                }
                if (in_array($link['recipe'],['C062','C321','C362'],true) || isset($policy['checkPeriodConfirmed'])) {
                    $scope=in_array($link['recipe'],['C062','C321'],true)?'handoff':'ledger';
                    $policy=$this->authorise($link,$actor,$scope);
                }
            }
            $state=$app===$link['destination_id'] ? $this->adapter->lookup($link,$policy,$actor) : ['destinationOnly'=>true];
            if ($link['recipe']==='C062') $policy['map']['source']['code']='Gate arrival';
            if (FactoryLookup::supports($link['recipe']) && $app===$link['destination_id']) $policy['map']['source']['code']='Source reference';
            return ['state'=>$state,'rows'=>[],'next'=>null,'events'=>[],'audit'=>[],
                'asOf'=>time(),'expiresAt'=>$policy['expiresAt']??null,'map'=>['source'=>['code'=>$policy['map']['source']['code']],'destination'=>['code'=>$policy['map']['destination']['code']]],'owner'=>$actor===$link['approved_by'],
                'canPropose'=>false,'digest'=>null,'site'=>$policy['source']['site']];
        }
        if ($op==='inspect') return $this->inspect($link,$actor,$policy,$in,$app);
        if ($link['recipe']==='rebuild' && isset($policy['assessment']) && $op==='approve') {
            PolicyFailure::check($app===$link['destination_id'],'receiver_required');
        }
        PolicyFailure::check(MiningContract::flags()['write'],'writes_disabled',403);
        if ($op==='enable') {
            PolicyFailure::check($link['approved_by']===$actor && $link['status']==='read' && $link['recipe']!=='standby'
                && ($in['confirm'] ?? null)===$link['digest'],'confirmation_required',409);
            $this->permission($link['source_id'],$link['destination_id'],$actor,'propose');
            $this->sql("UPDATE workspace_links SET status='commands' WHERE id=?",[$id]);
            $this->audit($link,$actor,'commands_enabled');
            return ['status'=>'commands'];
        }
        PolicyFailure::check($link['status']==='commands','read_only',403);
        return $this->deliverCommand($op,$actor,$link,$policy,$in);
    }

    /**
     * Internal suite calls hold the suite and route locks in this same transaction.
     * There is deliberately no HTTP operation accepting this trusted binding.
     */
    public function suiteCommand(string $source, string $actor, array $in, array $binding): array
    {
        PolicyFailure::check($this->db->inTransaction() && !NativeAppService::hasSandboxRootOverrides());
        $op = $in['operation'] ?? '';
        if (in_array($op, ['pause','revoke'], true)) {
            // Revoking access must still work with reads and delivery switched off.
            $link = $this->one('SELECT * FROM workspace_links WHERE id=? FOR UPDATE', [$in['link']]);
            PolicyFailure::check($link && $actor === $link['approved_by'] && $source === $link['source_id']
                && $binding['business'] === $link['business_id'] && $binding['destination'] === $link['destination_id']
                && $in['revision'] === (int)$link['revision'] && $link['status'] !== 'revoked', 'stale_revision', 409);
            $this->stopLink($link, $actor, $op === 'pause' ? 'paused' : 'revoked');
            return [];
        }
        PolicyFailure::check(MiningContract::flags()['read'], 'connections_disabled');
        if ($op === 'pickupStatus' || $op === 'setupPickup') {
            PolicyFailure::check(PickupReview::available() && isset($binding['adapters']['X002'])
                && $binding['recipe']==='X002','suite_review_required');
            $this->app($source,$actor);
            $install=$this->sql('SELECT id FROM pack_installations WHERE user_id=? AND JSON_CONTAINS(app_ids, JSON_QUOTE(?))',
                [$actor,$source])->fetchAll(PDO::FETCH_COLUMN);
            PolicyFailure::check($install===[$binding['sourceInstallation']] &&
                MiningContract::identity($this->native->installedManifest($source),$source)==='FL-FoodOrders','incompatible_package',409);
            $this->permission($source,$binding['destination'],$actor,'propose');
            $ready=true;
            try {
                // describe() authenticates the exact backend before checking for the setup row.
                $kitchen=$this->adapter->describe($source);
                PolicyFailure::check($kitchen['ready'] && $kitchen['site']===$binding['site'],'cross_site',409);
            } catch (PolicyFailure $e) {
                if ($e->getMessage()!=='setup_required') throw $e;
                $ready=false;
            }
            if ($op==='pickupStatus') return ['configured'=>$ready];
            $desk=$this->instance($binding['destination'],$actor);
            PolicyFailure::check($desk['type']==='FL-244' && $desk['installation']===$binding['destinationInstallation']
                && $desk['version']===$binding['destinationVersion'],'incompatible_package',409);
            PolicyFailure::check(!$desk['business'] || $desk['business']===$binding['business'],'cross_business',409);
            PolicyFailure::check($desk['site']===$binding['site'],'cross_site',409);
            if (!$ready) PickupReview::setup($this->native,$source,$actor,$binding['site']);
            return ['configured'=>true];
        }
        if ($op === 'health') {
            $link = $this->one('SELECT * FROM workspace_links WHERE id=? FOR UPDATE', [$in['link']]);
            PolicyFailure::check($link && $actor === $link['approved_by'] && $source === $link['source_id']
                && $binding['business'] === $link['business_id'] && $binding['destination'] === $link['destination_id']
                && $binding['recipe'] === $link['recipe'] && $in['revision'] === (int)$link['revision'], 'stale_revision', 409);
            $policy = $this->authorise($link, $actor, 'read');
            if ($policy['contract']['lookup'] ?? false) $this->authorise($link, $actor, 'lookup');
            if ($link['status'] === 'commands') $this->authorise($link, $actor, 'propose');
            return $policy;
        }
        PolicyFailure::check(in_array($op, ['preview', 'activate'], true));
        return $this->negotiate($source, $actor, $in, $op === 'activate', $binding);
    }

    /**
     * Seven apps gained a wider family when their mining or kit-hire adapter was added. These recipes were
     * written for the older name and still use it. Nothing is matched by version here: describe() has already
     * refused an app whose version, schema or PHP source is not the reviewed one.
     */
    private static function recipeFamily(string $recipe,array $instance): string
    {
        return match ([$recipe,$instance['type']]) {
            ['C002','kitHire'],['C003','kitHire'],['C248','kitHire'],['C303','kitHire'],['C304','kitHire']=>'hire',
            ['C370','shift']=>'FL-111',
            ['C163','weighbridge']=>'FL-112',
            ['C164','rebuild']=>'FL-113',
            ['C166','stockpile']=>'FL-115',
            ['C167','road'],['C373','road']=>'FL-116',
            ['C167','standby']=>'FL-117',
            default=>$instance['type'],
        };
    }

    private static function matchesReceiver(string $recipe, array $contract, array $receiver): bool
    {
        // The private hire release extends the same assets table. The inverse
        // is deliberately false: an older depot cannot accept kit reservations.
        return self::recipeFamily($recipe,$receiver)===$contract['destination']
            || ($recipe==='C001' && $contract['destination']==='hire' && $receiver['type']==='kitHire');
    }

    private function negotiate(string $source,string $actor,array $in,bool $activate, ?array $suite=null): array
    {
        $business=self::input($in,'business');
        $destination=self::input($in,'destination');
        $recipe=self::input($in,'recipe');
        $contract=MiningContract::recipe($recipe);
        PolicyFailure::check($recipe!=='X002' || isset($suite['adapters']['X002']), 'suite_review_required');
        PolicyFailure::check((bool)$this->one('SELECT id FROM workspace_businesses WHERE id=? AND owner_id=? FOR UPDATE',[$business,$actor]));
        $left=$this->instance($source,$actor);
        $right=$this->instance($destination,$actor);
        PolicyFailure::check(self::recipeFamily($recipe,$left)===$contract['source'] && self::matchesReceiver($recipe,$contract,$right),'wrong_family',409);
        foreach ([$left,$right] as $item) PolicyFailure::check(!$item['business'] || $item['business']===$business,'cross_business');
        PolicyFailure::check($left['site']===$right['site'],'cross_site',409);
        if ($contract['confirmSite']??false) {
            PolicyFailure::check(($in['confirmedSite']??false)===true,'site_confirmation_required',422);
        }
        if ($recipe==='stockpile') {
            foreach ([$left,$right] as $item) PolicyFailure::check(in_array($item['unit'],['t','kg'],true),'invalid_units',409);
        }
        $ref=self::input($in,'reference');
        $target=self::input($in,'target');
        $holding=$recipe==='stockpile'?self::input($in,'holding'):'';
        $delegate=isset($in['delegate']) && $in['delegate']!=='' ? self::input($in,'delegate',36) : '';
        if ($contract['ownerOnly']??false) PolicyFailure::check($delegate==='','owner_review_required');
        $role=$delegate==='' ? '' : self::input($in,'role');
        if ($delegate!=='') {
            PolicyFailure::check($delegate!==$actor && ($role!=='propose' || $contract['actions']) && in_array($role,['read','propose'],true),'invalid_delegate',422);
            $this->permission($source,$destination,$delegate,$role);
        }
        $selection=ConnectionScope::select($recipe,$in['selection']??null);
        $expires=ConnectionScope::expires($in['expiresAt']??null);
        $map=$this->adapter->mapping($source,$destination,$recipe,$ref,$target,$holding);
        $key=hash('sha256',$map['source']['id']);
        if ($contract['lookup']??false) {
            $key=hash('sha256',MiningContract::canonical([$destination,$target]));
            $competing=$this->one("SELECT id FROM workspace_links WHERE business_id=? AND destination_id=? AND recipe=?
                AND binding_key=? AND status IN ('read','commands') AND source_id<>? LIMIT 1 FOR UPDATE",
                [$business,$destination,$recipe,$key,$source]);
            PolicyFailure::check(!$competing,'authority_conflict',409);
        }
        if (AssetReference::supports($recipe)) {
            // One enrolled register per business and site. Lock on the business
            // row above also serialises two simultaneous first activations.
            $other=$this->one("SELECT l.id FROM workspace_links l JOIN workspace_instances i ON i.app_id=l.source_id
                JOIN workspace_mappings m ON m.link_id=l.id AND m.resource='asset_register'
                WHERE l.business_id=? AND i.site=? AND l.source_id<>? AND l.status IN ('read','commands') LIMIT 1 FOR UPDATE",
                [$business,$left['site'],$source]);
            PolicyFailure::check(!$other,'authority_conflict',409);
        }
        $old=$this->one('SELECT * FROM workspace_links WHERE business_id=? AND source_id=? AND recipe=? AND binding_key=? FOR UPDATE',
            [$business,$source,$recipe,$key]);
        PolicyFailure::check(!$old || $old['destination_id']===$destination,'authority_conflict',409);
        $revision=1+(int)($old['revision'] ?? 0);
        $left['business']=$right['business']=$business;
        $policy=['source'=>$left,'destination'=>$right,'reference'=>$ref,'map'=>$map,'recipe'=>$recipe,
            'contract'=>$contract,'delegate'=>$delegate,'role'=>$role,'revision'=>$revision,'actor'=>$actor,
            'epoch'=>MiningContract::epoch(),'selection'=>$selection,'expiresAt'=>$expires];
        if ($contract['confirmSite']??false) $policy['confirmedSite']=$left['site'];
        if (array_key_exists('avSessions',$in)) {
            PolicyFailure::check(is_bool($in['avSessions']) && in_array($recipe,AvSession::ROUTES,true)
                && RequestCatalogue::plan($recipe)['destination']==='FL-219','invalid_field',422);
            if ($in['avSessions']) $policy['avSessions']=AvSession::FIELDS;
        }
        if (array_key_exists('hallSessions',$in)) {
            PolicyFailure::check(is_bool($in['hallSessions']) && in_array($recipe,HallSession::ROUTES,true)
                && RequestCatalogue::plan($recipe)['destination']==='FL-188','invalid_field',422);
            if ($in['hallSessions']) $policy['hallSessions']=HallSession::FIELDS;
        }
        if (TicketRequest::supports($recipe)) {
            PolicyFailure::check($expires!==null && ($in['ticketSubjectConfirmed']??null)===true,'ticket_subject_required',422);
            PolicyFailure::check($recipe!=='C300' || ($in['hardwareConfirmed']??null)===true,'classification_required',422);
            $this->permission($source,$destination,$actor,'propose');
            $policy['ticketSubject']=TicketRequest::subject($policy);
            $reviewFields=TicketRequest::facts($policy);
        }
        if (HireHost::supports($recipe)) {
            $policy['zone']=self::input($in,'zone');
            $policy['hire']=$this->hireConsent($policy,$old);
        }
        if (CalendarLookup::supports($recipe)) {
            $policy['zone']=$recipe==='C078'?'UTC':self::input($in,'zone');
            [$from,$to]=$this->adapter->calendarPair($source,$destination,$recipe,$map);
            CalendarLookup::validate($recipe,$from,$to,$policy['zone'],$expires);
        }
        if (FactoryLookup::supports($recipe)) {
            PolicyFailure::check(($in['factoryMatch']??false)===true,'missing_mapping',409);
            $policy['factoryMatch']=true;
            if (FactoryLookup::supplemental($recipe)) {
                PolicyFailure::check(isset($suite['adapters'][$recipe]),'suite_review_required');
                $policy += FactoryLookup::consent($recipe,$in);
                $policy['suite']=$suite;
            }
            $projection=FactoryLookup::read($this->native,$policy);
            $reviewFields=$projection['source'];
            $policy['factoryDigest']=$projection['digest'];
        }
        if (RequestCatalogue::supports($recipe)) {
            $this->permission($source,$destination,$actor,'propose');
            if (MatchedInbox::supports($recipe)) {
                PolicyFailure::check(isset($suite['adapters'][$recipe]),'suite_review_required');
                $consent=MatchedInbox::consent($recipe);
                PolicyFailure::check(($in[$consent]??null)===true,'consent_required',422);
                if (AssetInbox::supports($recipe)) $policy+=AssetInbox::consent($recipe,$in);
                if (RosterInbox::supports($recipe)) $policy+=RosterInbox::consent($recipe,$in);
                if (ServiceInbox::supports($recipe)) $policy+=ServiceInbox::consent($recipe,$in);
                if (MediaInbox::supports($recipe)) $policy+=MediaInbox::consent($recipe,$in);
                if (SourcingInbox::supports($recipe)) $policy+=SourcingInbox::consent($recipe,$in);
                if (SupplementalInbox::supports($recipe)) $policy+=SupplementalInbox::consent($recipe,$in);
                if (ReleaseInbox::supports($recipe)) $policy+=ReleaseInbox::consent($recipe,$in);
                if (FinanceInbox::supports($recipe)) $policy+=FinanceInbox::consent($recipe,$in);
                if ($contract['requiresReviewer']??false) $policy['reviewerBinding']=$this->reviewerBinding($policy);
                if (VacancyInbox::supports($recipe)) $policy+=VacancyInbox::consent($recipe,$in);
                if (HandoffInbox::supports($recipe)) $policy+=HandoffInbox::consent($recipe,$in);
                $policy[$consent]=true;
                if (isset(PrivateSupportInbox::PLANS[$recipe])) $policy+=PrivateSupportInbox::consent($recipe,$in);
                if (isset(MembershipInbox::PLANS[$recipe])) $policy+=MembershipInbox::consent($in);
                if (isset(SlotInbox::PLANS[$recipe])) $policy+=SlotInbox::consent($recipe,$in);
                $policy['suite']=$suite;
            }
            $policy['zone']=self::input($in,'zone');
            if (in_array($recipe,['C099','C117','C120','C175','C314','C346'],true)) {
                PolicyFailure::check(($in['materialMatch']??null)===true,'missing_mapping',409);
                $policy['materialMatch']=true;
            }
            if (in_array($recipe,['C085','C228','C254','C256','C261','C428'],true)) {
                $stamp=self::input($in,'scheduledFor',16);
                PolicyFailure::check(preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d$/D',$stamp)===1,'schedule_required',422);
                $policy['scheduledFor']=$stamp;
            }
            if ($recipe==='C337') {
                $policy['priority']=self::input($in,'priority');
                PolicyFailure::check(in_array($policy['priority'],['low','medium','high','critical'],true),'invalid_field',422);
            }
            if (isset(ServiceReminder::PLANS[$recipe])) {
                PolicyFailure::check(($in['confirmedService']??null)===true,'service_match_required',422);
                $policy['confirmedService']=true;
            }
            if (in_array($recipe,['C171','C375'],true)) {
                // The business row is locked. A pick log and its requirement describe
                // one shortage. A reviewed request stays final even after disconnection.
                $competing=$this->one("SELECT l.id FROM workspace_links l
                    WHERE l.business_id=? AND l.source_id=? AND l.recipe IN ('C171','C375')
                    AND (l.recipe<>? OR l.binding_key<>?)
                    AND JSON_UNQUOTE(JSON_EXTRACT(l.policy_json,'$.map.source.requirement'))=? COLLATE utf8mb4_bin
                    AND (l.status IN ('read','commands') OR EXISTS (
                        SELECT 1 FROM workspace_events e WHERE e.link_id=l.id AND e.status='reviewed'))
                    LIMIT 1 FOR UPDATE",[$business,$source,$recipe,$key,$map['source']['requirement']]);
                PolicyFailure::check(!$competing,'existing_supply_request',409);
            }
            if (isset(TraceInbox::PLANS[$recipe])) TraceInbox::assertAvailable($this->db,$policy,$key);
            if ($recipe==='C139') $policy['approvedPartsQuantity']=$in['approvedPartsQuantity']??null;
            if ($recipe==='C398') $policy['approvedCutTenths']=$in['approvedCutTenths']??null;
            $receipt=null;
            $reviewFields=$this->requestProjection($policy,'propose',null,$receipt);
            if ($receipt!==null) $policy[isset($policy['reviewerId'])?'reviewProof':'supplyProof']=$receipt;
            if (isset($policy['hallSessions'])) HallSession::window($reviewFields,$policy['zone']);
            $policy['evidence']=hash('sha256',MiningContract::canonical($reviewFields));
        }
        if ($recipe==='C089') {
            $policy['zone']=self::input($in,'zone');
            RouteCards::booking($this->adapter->cardRecord($source,$recipe,$map['source']),$policy['zone']);
        }
        if ($recipe==='road' && ($in['roadRequest']??false)===true) {
            $policy['road']=(new RoadRequest($this->native))->section($policy);
        }
        if ($recipe==='rebuild' && ($in['assessment']??false)===true) {
            PolicyFailure::check($right['version']===ShiftAssessment::candidate()['version'],'incompatible_package',409);
            $policy['assessment']=['component_ref','fault_code'];
        }
        if ($recipe==='C062') {
            PolicyFailure::check($expires!==null && ($in['confirmedGate']??null)===true,'gate_handoff_required',422);
            $policy['zone']=self::input($in,'zone');
            $policy['confirmedGate']=true;
            DispatchReader::gateTime($this->adapter->cardRecord($source,$recipe,$map['source']),$policy['zone']);
            $other=$this->one("SELECT id FROM workspace_links WHERE source_id=? AND recipe='C062' AND status='read'
                AND JSON_UNQUOTE(JSON_EXTRACT(policy_json,'$.reference'))=? AND binding_key<>? LIMIT 1 FOR UPDATE",[$source,$ref,$key]);
            PolicyFailure::check(!$other,'authority_conflict',409);
        }
        if ($recipe==='C362') {
            PolicyFailure::check(($in['checkPeriodConfirmed']??null)===true && $expires!==null,'period_confirmation_required',422);
            $policy['checkPeriodConfirmed']=true;
        }
        if ($recipe==='C157') {
            PolicyFailure::check($delegate==='', 'owner_review_required', 403);
            if ($left['version']===ShiftAssessment::candidate()['version']) {
                PolicyFailure::check(($in['completionEvidence']??false)===true && !empty($map['source']['completion_at']),
                    'completion_consent_required',422);
                $policy['completionEvidence']=true;
            }
            $policy['request']=$this->reviewedRequest($policy,$actor);
        }
        if (self::reconciliationSupported($recipe)) $policy['ownerExport']=true;
        if ($suite !== null) {
            PolicyFailure::check($suite['site'] === $left['site'] && $suite['business'] === $business
                && $suite['recipe'] === $recipe && $suite['destination'] === $destination
                && $suite['sourceInstallation'] === $left['installation'] && $suite['destinationInstallation'] === $right['installation']
                && $suite['sourceVersion'] === $left['version'] && $suite['destinationVersion'] === $right['version'],
                'suite_scope_changed', 409);
            $policy['suite'] = $suite;
        }
        $digest=hash('sha256',MiningContract::canonical($policy));
        if (!$activate) {
            return ['digest'=>$digest,'revision'=>$revision,'fields'=>$selection['fields'],'targetFields'=>$selection['targetFields'],'expiresAt'=>$expires,
                'reviewFields'=>$reviewFields??null,'ownerExport'=>$policy['ownerExport']??false,'road'=>$policy['road']??null,
                'assessment'=>$policy['assessment']??null,'completionEvidence'=>$policy['completionEvidence']??false,
                'map'=>HireHost::supports($recipe)?HireHost::summary($map):(RouteCards::supports($recipe)?RouteCards::preview($map):$map),
                'site'=>$left['site'],'effect'=>$contract['effect'],'matched'=>$old?1:0,'new'=>$old?0:1,
                'hallFields'=>$policy['hallSessions']??null,
                'avFields'=>$policy['avSessions']??null,
                'ambiguous'=>0,'skipped'=>0,'incompatible'=>0,'unit'=>$recipe==='stockpile'?'kg':null];
        }
        PolicyFailure::check(($in['confirm'] ?? null)===$digest && ($in['enrol'] ?? false)===true,'stale_preview',409);
        foreach ([$left,$right] as $item) {
            if (!$this->one('SELECT app_id FROM workspace_instances WHERE app_id=? FOR UPDATE',[$item['app']])) {
                $this->sql('INSERT INTO workspace_instances VALUES (?,?,?,?,?,?)',[$item['app'],$business,$item['installation'],$item['site'],$actor,time()]);
            }
        }
        $id=$old['id'] ?? self::uuid();
        if ($old) {
            PolicyFailure::check(in_array($old['status'],['paused','revoked'],true),'pause_before_remap',409);
            $this->sql("UPDATE workspace_links SET revision=?,approved_by=?,approved_at=?,status='read',digest=?,policy_json=?,synced_at=NULL WHERE id=?",
                [$revision,$actor,time(),$digest,json_encode($policy,JSON_THROW_ON_ERROR),$id]);
            $this->sql('DELETE FROM workspace_grants WHERE link_id=?',[$id]);
            $this->sql('DELETE FROM workspace_mappings WHERE link_id=?',[$id]);
        } else {
            $this->sql("INSERT INTO workspace_links (id,business_id,source_id,destination_id,recipe,binding_key,contract_version,revision,status,approved_by,approved_at,digest,policy_json)
                VALUES(?,?,?,?,?,?,1,?,'read',?,?,?,?)",[$id,$business,$source,$destination,$recipe,$key,$revision,$actor,time(),$digest,json_encode($policy,JSON_THROW_ON_ERROR)]);
        }
        $this->sql('INSERT INTO workspace_mappings VALUES (?,?,?,?,?,?)',
            [$id,$contract['provides'],$map['source']['id'],$target,$map['source']['code'],$revision]);
        $actors=[[$actor,'read']];
        if (TicketRequest::supports($recipe)) foreach (['review','reject','accept','apply'] as $action) $actors[]=[$actor,$action];
        if (HireHost::supports($recipe)) {
            foreach (HireHost::grants($recipe) as $action) $actors[]=[$actor,$action];
        }
        if (self::reconciliationSupported($recipe)) $actors[]=[$actor,'export'];
        if (isset($policy['reviewerId'])) $actors[]=[$policy['reviewerId'],'read'];
        if ($recipe==='C089' || RequestCatalogue::supports($recipe)) {
            foreach (['review','reject','accept'] as $action) $actors[]=[$policy['reviewerId']??$actor,$action];
        }
        foreach (self::extraScopes($recipe) as $scope) {
            $actors[]=[$actor,$scope];
            if (isset($policy['reviewerId'])) $actors[]=[$policy['reviewerId'],$scope];
        }
        if (isset($policy['road'])) $actors[]=[$actor,'issue_road'];
        if (isset($policy['hallSessions'])) $actors[]=[$actor,'hall_book'];
        if (isset($policy['avSessions'])) $actors[]=[$actor,'av_book'];
        if (isset($policy['assessment'])) $actors[]=[$actor,'assess'];
        if (in_array($recipe,['C062','C321','C303'],true)) $actors[]=[$actor,'handoff'];
        if (HandoffInbox::supports($recipe)) {
            $actors[]=[$actor,'private'];
            $actors[]=[$actor,'handoff'];
        }
        if (isset(PrivateSupportInbox::PLANS[$recipe]) || isset(MembershipInbox::PLANS[$recipe]) || isset(PrivateLookup::ROUTES[$recipe]) || VacancyInbox::supports($recipe)) {
            $actors[]=[$actor,'private'];
            if (isset($policy['confirmedWindow'])) $actors[]=[$actor,'vacancy'];
        }
        if (isset(SupplyInbox::PLANS[$recipe]) || (isset($policy['checkPeriodConfirmed']) && !in_array('ledger',self::extraScopes($recipe),true)) ||
            in_array($recipe,['C362','C002'],true)) $actors[]=[$actor,'ledger'];
        if ($delegate!=='') $actors[]=[$delegate,'read'];
        if ($contract['lookup']??false) {
            $actors[]=[$actor,'lookup'];
            if ($delegate!=='') $actors[]=[$delegate,'lookup'];
        }
        if ($contract['actions']) {
            $actors[]=[$actor,'propose'];
            if ($role==='propose') $actors[]=[$delegate,'propose'];
            if ($recipe==='stockpile') $actors[]=['@stock','deliver'];
        }
        foreach ($actors as [$who,$operation]) {
            $this->sql('INSERT INTO workspace_grants VALUES(?,?,?,?,?,?)',
                [$id,$who,$operation,self::fields($selection,$policy,$operation),$left['site'],$revision]);
        }
        $this->audit(['id'=>$id,'revision'=>$revision],$actor,'read_approved');
        return ['id'=>$id,'revision'=>$revision,'status'=>'read'];
    }

    /** A reverse link needs explicit consent and a live, reviewed original request. */
    private function reviewedRequest(array $policy,string $actor): string
    {
        $rows=$this->sql("SELECT l.* ,e.id AS request_id,e.status AS request_status,e.receipt AS job_receipt,e.payload_json AS request_payload
            FROM workspace_links l JOIN workspace_events e ON e.link_id=l.id
            WHERE l.recipe='rebuild' AND l.business_id=? AND l.source_id=? AND l.destination_id=? AND l.status='commands'
            AND e.mapping_revision=l.revision AND e.kind='rebuild.requested' AND e.status IN ('reviewed','delivered')
            AND e.resource_id=? LIMIT 2 FOR UPDATE",[$policy['source']['business'],$policy['destination']['app'],
                $policy['source']['app'],$policy['map']['destination']['id']])->fetchAll(PDO::FETCH_ASSOC);
        PolicyFailure::check(count($rows)===1,'reviewed_request_required',409);
        $prior=$this->authorise($rows[0],$actor,'read');
        if (isset($policy['completionEvidence'])) {
            $request=$rows[0];
            PolicyFailure::check(isset($prior['assessment']) && $request['request_status']==='delivered'
                && $request['job_receipt']===$policy['map']['source']['id'],'reviewed_request_required',409);
            $this->authorise($request,$actor,'assess');
            $payload=json_decode($request['request_payload'],true,32,JSON_THROW_ON_ERROR);
            PolicyFailure::check($this->assessmentReceipt($prior,$payload,$request['request_id'])===$request['job_receipt'],'receipt_conflict',409);
        } else PolicyFailure::check($rows[0]['request_status']==='reviewed','reviewed_request_required',409);
        PolicyFailure::check($prior['map']['destination']['id']===$policy['map']['source']['machine'],'mapping_changed',409);
        return $rows[0]['request_id'];
    }

    private static function fields(array $contract,array $policy,string $operation): string
    {
        if ($operation==='av_book' && isset($policy['avSessions'])) {
            $contract['targetFields']=array_merge($contract['targetFields'],$policy['avSessions']);
        }
        if ($operation==='hall_book' && isset($policy['hallSessions'])) {
            $contract['targetFields']=array_merge($contract['targetFields'],$policy['hallSessions']);
        }
        if ($operation==='assess' && isset($policy['assessment'])) {
            $contract['targetFields']=array_merge($contract['targetFields'],$policy['assessment']);
        }
        if (isset($policy['completionEvidence'])) $contract['fields'][]='completion_at';
        return json_encode([$contract['fields'],$contract['targetFields']],JSON_THROW_ON_ERROR);
    }

    private function authorise(array $link,string $actor,string $operation): array
    {
        PolicyFailure::check(in_array($link['status'],['read','commands'],true),'inactive_link',409);
        $policy=json_decode($link['policy_json'],true,32,JSON_THROW_ON_ERROR);
        $contract=MiningContract::recipe($link['recipe']);
        PolicyFailure::check((int)$link['contract_version']===MiningContract::VERSION
            && $policy['revision']===(int)$link['revision'] && $contract===$policy['contract']
            && (!($contract['confirmSite']??false) || ($policy['confirmedSite']??null)===$policy['source']['site'])
            && $policy['epoch']===MiningContract::epoch() && hash('sha256',MiningContract::canonical($policy))===$link['digest']
            && $policy['actor']===$link['approved_by'] && $policy['source']['business']===$link['business_id'],
            'revalidation_required',409);
        if ($contract['requiresReviewer']??false) {
            $this->checkDecisionRole($policy,$actor,$operation);
        } else PolicyFailure::check($actor===$policy['actor'] || ($policy['delegate']!=='' && $actor===$policy['delegate']
            && (in_array($operation,['read','lookup'],true) || $policy['role']==='propose')) || ($operation==='deliver' && $actor==='@stock'));
        ConnectionScope::expires($policy['expiresAt']??null);
        if (isset($policy['suite'])) SuiteRoutes::guard($this->db, $link, $policy['suite']);
        $selection=ConnectionScope::select($link['recipe'],$policy['selection']??null);
        $grant=$this->one('SELECT * FROM workspace_grants WHERE link_id=? AND actor=? AND operation=?'.$this->lock(),
            [$link['id'],$actor,$operation]);
        PolicyFailure::check($grant && (int)$grant['revision']===(int)$link['revision'] &&
            $grant['site']===$policy['source']['site'] && $grant['fields_json']===self::fields($selection,$policy,$operation));
        $left=$link['source_id']; $right=$link['destination_id'];
        $owner=$policy['actor'];
        if ($actor!=='@stock') $this->permission($left,$right,$actor,$operation==='lookup'?'read':$operation);
        PolicyFailure::check((bool)$this->one('SELECT id FROM workspace_businesses WHERE id=? AND owner_id=?',[$link['business_id'],$owner]));
        PolicyFailure::check($this->instance($left,$owner)===$policy['source'] && $this->instance($right,$owner)===$policy['destination'],
            'instance_changed',409);
        $map=$policy['map'];
        $row=$this->one('SELECT * FROM workspace_mappings WHERE link_id=? AND revision=? AND resource=?',
            [$link['id'],$link['revision'],$contract['provides']]);
        PolicyFailure::check($row && $row['source_ref']===$map['source']['id'] && $row['external_key']===$map['source']['code']
            && $row['destination_ref']===$map['destination']['id']
            && $map===$this->adapter->mapping($left,$right,$link['recipe'],$policy['reference'],$row['destination_ref'],$map['destination']['holding']['id'] ?? ''),
            'mapping_changed',409);
        if ($link['recipe']==='road' && isset($policy['road'])) {
            PolicyFailure::check($policy['road']===(new RoadRequest($this->native))->section($policy),'mapping_changed',409);
        }
        if ($link['recipe']==='C157') PolicyFailure::check($policy['request']===$this->reviewedRequest($policy,$actor),'request_changed',409);
        return $policy;
    }

    private static function page(string $scope, array $rows): array
    {
        $next=null;
        if (count($rows)>50) {
            array_pop($rows);
            $last=(string)end($rows)['id'];
            $next=base64_encode(hash_hmac('sha256',$scope."\0".$last,MiningContract::epoch(),true).$last);
        }
        return ['rows'=>$rows,'next'=>$next];
    }

    private static function decodeCursor(string $scope,mixed $encoded): string
    {
        if ($encoded==='') return '';
        $raw=is_string($encoded) && strlen($encoded)<256 ? base64_decode($encoded,true) : false;
        PolicyFailure::check($raw!==false && strlen($raw)>32 && hash_equals(substr($raw,0,32),
            hash_hmac('sha256',$scope."\0".substr($raw,32),MiningContract::epoch(),true)),'invalid_cursor',422);
        return substr($raw,32);
    }

    /** Combine direct, separately consented links for the same plant at one site.
     * A read of one never grants a read of its sibling or any transitive link.
     */
    private function shiftSummary(array $link, string $actor, array $policy): array
    {
        $recipe=$link['recipe']==='standby'?'rebuild':'standby';
        $other=$this->one("SELECT * FROM workspace_links WHERE business_id=? AND source_id=?
            AND recipe=? AND binding_key=? AND status IN ('read','commands') FOR UPDATE",
            [$link['business_id'],$link['source_id'],$recipe,$link['binding_key']]);
        if (!$other) return [];
        try {
            $second=$this->authorise($other,$actor,'read');
            if ($second['map']['source']!==$policy['map']['source'] ||
                $second['source']['site']!==$policy['source']['site']) return [];
            return ConnectionScope::visible($this->adapter->snapshot($other['destination_id'],$recipe,$second['map']),$second['selection'])
                + ['relatedApp'=>$other['destination_id'],'relatedRecipe'=>$recipe];
        } catch (\Throwable) {
            // Do not reveal the existence of an inaccessible link.
            return [];
        }
    }

    private static function reconciliationSupported(string $recipe): bool
    {
        return in_array($recipe,['stockpile','rebuild','road','C157'],true);
    }

    /** The event cursor is independent of the source picker and record cursor. */
    private function eventPage(array $link,string $actor,array $policy,array $in): array
    {
        $scope='events/'.MiningContract::canonical([$link['business_id'],$link['id'],$link['revision'],$link['digest'],$actor]);
        $cursor=self::decodeCursor($scope,$in['eventCursor']??'');
        $args=[$link['business_id'],$link['source_id'],$link['destination_id'],$link['id'],$link['revision'],
            json_encode($policy['map'],JSON_THROW_ON_ERROR)];
        $after='';
        if ($cursor!=='') {
            PolicyFailure::check(preg_match('/^([0-9]{1,15}):([a-f0-9]{64})$/D',$cursor,$parts)===1,'invalid_cursor',422);
            $after=' AND (occurred_at<? OR (occurred_at=? AND id>?))';
            array_push($args,(int)$parts[1],(int)$parts[1],$parts[2]);
        }
        // Reconnection may show receipts, never commands from a prior revision.
        // Restrict history to this exact authorised mapping, including pile versions.
        $events=$this->sql("SELECT id,resource_id,kind,status,receipt,attempts,retry_at,failure_code,occurred_at,causation_id,payload_json
            FROM workspace_events WHERE business_id=? AND origin_id=? AND destination_id=? AND link_id=?
            AND kind<>'journal.v1' AND (mapping_revision=? OR
                (status IN ('delivered','reviewed') AND JSON_EXTRACT(payload_json,'$.mapping')=JSON_EXTRACT(?,'$')))
            $after ORDER BY occurred_at DESC,id LIMIT 101",$args)->fetchAll(PDO::FETCH_ASSOC);
        $next=null;
        if (count($events)>100) {
            array_pop($events);
            $last=end($events);
            $position=$last['occurred_at'].':'.$last['id'];
            $next=base64_encode(hash_hmac('sha256',$scope."\0".$position,MiningContract::epoch(),true).$position);
        }
        foreach ($events as &$event) {
            $payload=json_decode($event['payload_json'],true,32,JSON_THROW_ON_ERROR);
            if ($link['recipe']!=='stockpile' && $event['status']==='review') {
                $event['reviewToken']=self::reviewToken($event['id'],(int)$link['revision'],$event['payload_json']);
                $event['sourceVersion']=(int)$payload['document']['version'];
            }
            unset($event['payload_json']);
            $event['quantityKg']=$payload['document']['net_kg'] ?? null;
            $event['date']=$payload['document']['reversal_date'] ?? $payload['document']['dispatch_date'] ?? null;
            if (isset($policy['completionEvidence'])) $event['date']=$policy['map']['source']['completion_at'];
            if ($link['recipe']==='rebuild' && isset($payload['assessment']) && in_array($event['status'],['delivered','queued','failed'],true)) {
                $this->inspectAssessment($event,$policy,$payload);
            }
            $event['code']=$payload['document']['docket_number'] ?? $payload['document']['action_code'];
            if ($link['recipe']==='road' && isset($payload['road']) && in_array($event['status'],['delivered','queued','failed'],true)) {
                $this->inspectRoadReceipt($event,$link,$policy,$payload);
            }
            if (isset($payload['movement']) && in_array($event['status'],['delivered','queued','failed','review'],true)) {
                try {
                    $receipt=$this->stock->receipt($link['destination_id'],$event['id'],$payload['movement']);
                    if ($event['status']==='delivered') {
                        if (!$receipt || $receipt!==$event['receipt']) $event['failure_code']='receipt_missing';
                    } elseif ($receipt!==null) {
                        // Display the real ledger state even before a retry acknowledges a lost response.
                        // Only the delivery worker can persist the acknowledgement.
                        $event['receipt']=$receipt;
                        $event['failure_code']='ack_pending';
                    }
                } catch (\Throwable) { $event['failure_code']='receipt_conflict'; }
            }
        }
        unset($event);
        $token=null;
        if ($events && $actor===$link['approved_by'] && ($policy['ownerExport']??false)===true && self::reconciliationSupported($link['recipe'])
            && $this->one("SELECT 1 FROM workspace_grants WHERE link_id=? AND revision=? AND actor=? AND operation='export'
                AND site=? AND fields_json=?",[$link['id'],$link['revision'],$actor,$policy['source']['site'],self::fields($policy['selection'],$policy,'export')])) {
            $token=hash_hmac('sha256',MiningContract::canonical([$scope,$cursor,$events]),MiningContract::epoch());
        }
        return ['events'=>$events,'eventNext'=>$next,'partial'=>$cursor!=='' || $next!==null,'reportToken'=>$token];
    }

    /** Recheck approval, version, mapping and live receipts. Do not trust report rows from a browser. */
    private function exportPage(array $link,string $actor,array $in): array
    {
        PolicyFailure::check($actor===$link['approved_by'] && self::reconciliationSupported($link['recipe']));
        $format=$in['format']??null;
        PolicyFailure::check(in_array($format,['csv','print'],true),'invalid_format',422);
        $policy=$this->authorise($link,$actor,'export');
        $page=$this->eventPage($link,$actor,$policy,$in);
        $token=$page['reportToken'];
        PolicyFailure::check(is_string($token) && is_string($in['confirm']??null) && hash_equals($token,$in['confirm']),
            'report_changed',409);
        ConnectionScope::expires($policy['expiresAt']??null);
        $fields=array_flip(['id','resource_id','kind','code','date','quantityKg','receipt','status','failure_code']);
        $events=array_map(static fn(array $event)=>array_intersect_key($event,$fields),$page['events']);
        $this->audit($link,$actor,'reconciliation_'.$format,hash('sha256',$token));
        return ['events'=>$events,'partial'=>$page['partial'],'asOf'=>time(),'expiresAt'=>$policy['expiresAt']??null];
    }

    private function inspect(array $link,string $actor,array $policy,array $in,string $app): array
    {
        $scope=$link['id'].'/'.$link['revision'];
        if ($link['recipe']==='C157') {
            $job=$policy['map']['source'];
            $rows=[['id'=>$job['id'],'code'=>$job['label'],'version'=>$job['version'],'status'=>'completed']];
            $state=['action'=>$policy['map']['destination']['label']];
        } else {
            $rows=$this->adapter->records($link['source_id'],$link['recipe'],$policy['map'],self::decodeCursor($scope,$in['cursor']??''));
            $state=ConnectionScope::visible($this->adapter->snapshot($link['destination_id'],$link['recipe'],$policy['map']),$policy['selection']);
        }
        $page=self::page($scope,$rows);
        if (!in_array($link['recipe'],['stockpile','C157'],true)) {
            $state['openActions']=$this->adapter->openActions($link['source_id'],$link['recipe'],$policy['map']);
            if ($actor===$link['approved_by'] && $link['recipe']==='rebuild' && isset($policy['assessment'])) {
                $state['assessmentEnabled']=true;
                if ($app===$link['destination_id'] && $link['status']==='commands' && MiningContract::flags()['events']) {
                    $this->authorise($link,$actor,'assess');
                    $state['assessment']=(new AssessmentTransfer($this->native))->options($policy);
                }
            }
            if ($actor===$link['approved_by'] && $link['recipe']==='road' && isset($policy['road'])) {
                $state['road']=array_intersect_key($policy['road'],['start'=>true,'end'=>true]);
            }
        }
        if (($in['includeShiftSummary']??false)===true && in_array($link['recipe'],['standby','rebuild'],true)) {
            $state+=$this->shiftSummary($link,$actor,$policy);
        }
        $eventPage=$this->eventPage($link,$actor,$policy,$in);
        $owner=$actor===$link['approved_by'];
        $auditScope=$owner?'':' AND revision=?';
        $audit=$this->sql("SELECT revision,actor,action,trace_id,occurred_at FROM workspace_audit
            WHERE link_id=?$auditScope ORDER BY occurred_at DESC,id LIMIT 50",
            $owner?[$link['id']]:[$link['id'],$link['revision']])->fetchAll(PDO::FETCH_ASSOC);
        if (!$owner) {
            foreach ($audit as &$entry) {
                $entry['actor']=match ($entry['actor']) {
                    $actor=>'You', $link['approved_by']=>'Owner', '@stock'=>'Stock delivery', default=>'Authorised member',
                };
            }
            unset($entry);
        }
        $this->sql('UPDATE workspace_links SET synced_at=? WHERE id=?',[time(),$link['id']]);
        return $page+$eventPage+['expiresAt'=>$policy['expiresAt']??null,'selection'=>$policy['selection'],'state'=>$state,'map'=>$policy['map'],'asOf'=>time(),
            'audit'=>$audit,'owner'=>$actor===$link['approved_by'],'canPropose'=>$actor===$policy['actor'] || $policy['role']==='propose',
            'digest'=>$actor===$link['approved_by']?$link['digest']:null,'site'=>$policy['source']['site']];
    }
}
