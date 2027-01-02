<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use FormLogic\Services\NativeAppService;
use FormLogic\Services\Suites\SuiteFlags;
use FormLogic\Support\Environment;
use PDO;

/** Private X002 trial. A sent ticket is a review in the receiving inbox, never a collection. */
final class PickupReview
{
    public const PACKS = [
        'FL-FoodOrders'=>[
            'family'=>'FL-FoodOrders','slug'=>'food-orders','manifest'=>'food-orders','version'=>ReviewedApps::PICKUP['version'],'schema'=>ReviewedApps::PICKUP['schema'],
            'settings'=>'pickup_setup','site'=>'site',
            'hash'=>ReviewedApps::PICKUP['hash'],
        ],
        'FL-244'=>[
            'family'=>'FL-244','slug'=>'fl-244-order-pickup-queue','manifest'=>null,'version'=>ReviewedApps::VERSION['FL-244'],'schema'=>ReviewedApps::SCHEMA['FL-244'],
            'settings'=>'settings','site'=>'store_location',
            'hash'=>ReviewedApps::HASH['FL-244'],
        ],
    ];

    public const PLAN = [
        'source'=>'food-orders','destination'=>'FL-244','local'=>null,'reader'=>'PickupReview',
        'record'=>'o.id','version'=>'o.version','code'=>"'Ready order #'||o.id",
        'eligible'=>"FROM orders o JOIN pickup_ready r ON r.order_id=o.id AND r.version=o.version
            JOIN pickup_setup s ON s.id=1 AND s.site=r.site AND s.setup_completed=1
            WHERE o.is_demo=0 AND o.status='ready'",
    ];

    public const RECIPE = [
        'source'=>'FL-FoodOrders','destination'=>'FL-244','provides'=>'ready_order','consumes'=>'pickup_review',
        'key'=>'id','targetKey'=>'review','fields'=>['order_ref','ready_at','branch_ref'],'targetFields'=>['review_status'],
        'confirmSite'=>true,'ownerOnly'=>true,'desk'=>true,'title'=>'Review a ready pickup order',
        'sourceLabel'=>'Ready order','destinationLabel'=>'Pickup review inbox',
        'effect'=>'Share this order reference, ready time and branch reference for review. Collection must be verified separately.',
        'actions'=>['propose','accept','reject'],'events'=>['request.review'],
    ];

    public static function available(): bool
    {
        return Environment::get('SUITES_X002_TRIAL')==='1' && SuiteFlags::delivery();
    }

    public static function trial(array $descriptor): array
    {
        $descriptor['recipe']='X002';
        $descriptor['recipeDigest']=hash('sha256', MiningContract::canonical(self::RECIPE));
        $descriptor['eligible']=true;
        $descriptor['versions']=['source'=>self::PACKS['FL-FoodOrders']['version'],'destination'=>self::PACKS['FL-244']['version']];
        $descriptor['supported']=self::RECIPE['fields'];
        $descriptor['descriptorRevision']=hash('sha256',MiningContract::canonical([$descriptor,self::PACKS,self::PLAN]));
        return $descriptor;
    }

    /** The suite has authenticated this pinned kitchen, the receiving desk and their common owner. */
    public static function setup(NativeAppService $native,string $app,string $actor,string $site): void
    {
        PolicyFailure::check(self::available() && MiningContract::flags()['events'],'events_disabled');
        $who=['appId'=>$app,'userId'=>$actor,'roleId'=>'owner'];
        $result=$native->containerRequest($app,[
            'method'=>'POST','path'=>'/api/workspace/pickup','query'=>'',
            'headers'=>(object)['content-type'=>'application/json','idempotency-key'=>hash('sha256',$app.'/'.$site)],
            'bodyBase64'=>base64_encode(json_encode(['site'=>$site,'confirmed'=>true],JSON_THROW_ON_ERROR)),
        ],$who+['authenticated'=>true,'userRole'=>'owner','formlogic'=>$who],1);
        PolicyFailure::check($result['status']===200 &&
            (json_decode(base64_decode($result['bodyBase64']),true)['ok']??false)===true,'pickup_setup_required',409);
    }

    public static function project(NativeAppService $native, array $policy, array $context, string $operation): array
    {
        $contract=ExtensionReview::contract('X002');
        $selected=$policy['selection']['fields'];
        $record=$policy['map']['source'];
        $site=$policy['confirmedSite']??null;
        PolicyFailure::check(self::available() && $policy['recipe']==='X002' && $policy['delegate']===''
            && MiningContract::canonical($policy['contract'])===MiningContract::canonical(self::RECIPE)
            && $site!==null && $site===$context['source_site']
            && $site===$context['destination_site'] && $context['source_business']===$context['destination_business']
            && $contract['fields']===$selected && $policy['expiresAt']>time(), 'pickup_scope_required',409);
        // During preview the owner can inspect only their own ready ticket.
        // After activation the separate delivery consent and audit are mandatory.
        $active=isset($policy['suite']);
        if ($active) {
            PolicyFailure::check(isset($policy['suite']['adapters']['X002'],$policy['evidence']), 'pickup_scope_required',409);
            $context['grants'][]='private';
            $context+=['purpose_justified'=>$policy['contract']['effect']===self::RECIPE['effect'],
                'grant_purpose'=>'review-X002','fields_previewed'=>true,'restricted_audit'=>true,
                'release_actor'=>$policy['actor'],'reviewer'=>$policy['actor']];
            RoutePolicy::authorizeRead($contract,$operation,$context,$selected);
        }
        $row=$native->withDatabase($context['source_install'],static function(PDO $db) use($record,$site) {
            $db->exec('PRAGMA query_only=ON');
            $q=$db->prepare('SELECT r.ready_at,r.site,o.status '.self::PLAN['eligible'].' AND o.id=? AND o.version=? AND r.site=?');
            $q->execute([$record['id'],$record['version'],$site]);
            return $q->fetch(PDO::FETCH_ASSOC);
        },requirePrimary:true);
        PolicyFailure::check($row && strtotime($row['ready_at'])<=time(),'stale_record',409);
        $scope=array_intersect_key($context,array_flip(['source_install','destination_install','purpose','source_business',
            'source_site','expires_at','grant_revision']));
        $data=['ready_at'=>['value'=>$row['ready_at'],'zone'=>'UTC']];
        foreach (['order_ref'=>$record['id'],'branch_ref'=>$site] as $field=>$key) {
            $data[$field]=hash_hmac('sha256',MiningContract::canonical([$scope,$field,$key]),MiningContract::epoch());
            $context['alias_bindings'][$field]=$scope+['active'=>true,'value'=>$data[$field]];
        }
        $projection=$active ? RoutePolicy::project($contract,$operation,$context,$selected,$data)
            : FieldContract::project($contract,$selected,$data);
        ExtensionReview::validate('X002',$projection['source'],['ready'=>$row['status']==='ready',
            'collected'=>$row['status']==='collected','pickup'=>$row['site']===$site]);
        return $projection['source'];
    }
}
