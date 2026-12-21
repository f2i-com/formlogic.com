<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use Closure;
use FormLogic\Services\NativeAppService;
use FormLogic\Services\Suites\SuiteFlags;
use PDO;

/** Owner-signed evidence reviews. No guest command, collection, transfer or registration. */
final class AssetInbox extends ReviewedReader
{
    public const PLANS=[
        'C006'=>['FL-003','FL-243','Issued gear and checkout','custodian','Matching unassigned asset and receiving custodian'],
        'C231'=>['FL-180','FL-243','Completed team return','stocktake','Open stocktake and uncounted asset'],
        'C267'=>['FL-215','FL-243','Acknowledged handover','custodian','Matching device and local custodian'],
        'C288'=>['FL-236','FL-243','Recorded return','custodian','Matching asset and current holder'],
        'C306'=>['FL-003','FL-243','Available camera equipment','location','Receiving location'],
        'C311'=>['FL-010','FL-243','Available instrument','location','Receiving location'],
        'C336'=>['FL-060','FL-243','Available styling piece','location','Matching warehouse location'],
        'C372'=>['FL-114','FL-243','Stored tray','location','Matching rack location'],
        'C437'=>['FL-219','FL-243','Installed device','location','Matching room location'],
        'C031'=>['FL-016','FL-243','Installed air conditioner','location','Matching site location'],
        'C070'=>['FL-042','FL-243','Latest stored tyre movement','asset','Existing asset and receiving rack'],
        'C109'=>['FL-072','FL-244','Signed pickup order','slot','Matching open collection slot'],
        'C113'=>['FL-075','FL-244','Prepared pack','slot','Collection slot before expiry'],
        'C116'=>['FL-077','FL-244','Ready produce box','slot','Matching open collection slot'],
        'C122'=>['FL-081','FL-244','Completed alteration','slot','Open collection slot'],
        'C123'=>['FL-082','FL-244','Ready laundry on a rail','shelf','Available local shelf'],
        'C353'=>['FL-087','FL-244','Allocated book hold','slot','Collection slot during the hold'],
        'C130'=>['FL-088','FL-091','Approved framing cut','order','Planned factory order in millimetres'],
        'C152'=>['FL-110','FL-035','Dispatched bale','route_ref','Active freight route'],
        'C181'=>['FL-130','FL-187','Cleared donation placement','partner','Active receiving partner'],
        'C234'=>['FL-183','FL-187','Supply and unfilled pantry request','request','Matching open donation request'],
        'C296'=>['FL-244','FL-247','Collected order','order','Matching fulfilled order'],
        'C373'=>['FL-116','FL-120','Scheduled roadwork','job','Matching active shutdown job'],
        'C381'=>['FL-130','FL-097','Failed post-repair test','machine','Matching equipment in maintenance'],
        'C404'=>['FL-170','FL-097','Damaged kit component','machine','Matching equipment in maintenance'],
    ];

    private const OMIT=[
        'C288'=>['returned_at'],'C306'=>['model_code'],'C311'=>['serial_no'],'C109'=>['box_count'],
        'C116'=>['quantity','unit'],'C152'=>['bale_count','weight_qty','unit'],
    ];
    private const PACKS=[
        'FL-003'=>['fl-003-camera-lens-rental','settings','house_name','698c37b76062e7d11a80022717fb44b20c6f96c90150ce271e871900a9b8c473'],
        'FL-010'=>['fl-010-musical-instrument-rental','settings','shop_name','b5d681c099fce77583c7cf46cd67ae8c944e6fc088927d4efe82d8ca214f9889'],
        'FL-016'=>['fl-016-air-conditioning-service','settings','company_name','c0e84ebf3f40efed84c818e0a58c9b2c2514b6a1e680196eec03ccc918da9568'],
        'FL-035'=>['fl-035-freight-consolidation','settings','origin_depot_name','cb0acc00a64fffb03d029dd111b8837433b140a0961833e315883d352a6e0186'],
        'FL-042'=>['fl-042-tyre-storage-changeovers','settings','business_name','f4fb17404acd583df5c6ab09f55a18cd075232bfacfcaa8e99919e49a2e66f9b'],
        'FL-060'=>['fl-060-property-styling-staging','settings','studio_name','7daee7d7739674103060e6676e57ca7dcb78f2502c53cf0c476d8f9a30994247'],
        'FL-072'=>['fl-072-custom-cake-orders','settings','bakery_name','d53ee4cd2cec730c5dc40cf891a075a2510531e9fd9f89d54ed563c290d5482d'],
        'FL-075'=>['fl-075-butcher-cut-sheets','app_settings','shop_name','7ec84a1e99c3142115afb4f8842380c4bee5fbd18b5ee51a92de33bc95fb86d1'],
        'FL-077'=>['fl-077-csa-box-orders','settings','farm_name','6d645e5b9699ff14b301400b3f4876ef9b7c99511810dee1a3f3445fe5c49142'],
        'FL-081'=>['fl-081-clothing-alterations-orders','settings','studio_name','65f105716a8e36a3595bf0de2c49b9f9b44535dfe6538f55a5d5b3c8ca14113a'],
        'FL-082'=>['fl-082-laundry-dry-cleaning','app_settings','shop_name','6c5669d74cca8db45201e05fb87c2a87c9a723b3ea4066b2bbe31648f303ac37'],
        'FL-087'=>['fl-087-bookshop-special-orders','app_settings','shop_name','dadd4e1f36a56a5dcfb4cd29018ec639c006b41d8372bbdf4471755e8f7ec543'],
        'FL-088'=>['fl-088-picture-framing-workshop','settings','workshop_name','2f18b26ae438261e0fdabef5b0d893e9dfe6065cf143560f72d60c6e8403ef2b'],
        'FL-091'=>['fl-091-factory-work-orders-routing','app_settings','site_name','7a3dcb6203120a874ace40371021e2bb7c1363bf7fb924ea0675bfe165b5486a'],
        'FL-097'=>['fl-097-machine-maintenance-spares','settings','plant_name','c7c2afaa3e75d50924abd1dc8c6593b2e53dea3510c29b61fad24749a591b000'],
        'FL-110'=>['fl-110-shearing-shed-bales','settings','shed_name','4e9a07e6f68748b68b448ad9042c814591001179ec52445e071c41a48fe3bfae'],
        'FL-114'=>['fl-114-drill-core-sample-register','settings','project_name','b5cf519a5e144f963c7a41f2da79014326ac553f778949d0c32adac906bb4a33'],
        'FL-116'=>['fl-116-haul-road-maintenance','settings','site_name','11495d652bdbcd9f49ebfbbbb632b30c312acf6c9da7b72cd79c9b194a2d5878'],
        'FL-120'=>['fl-120-industrial-shutdown-kitting','settings','site_name','9aa34897f147292a08fb1906a9a9f8c6d2a1c773347b9eb29c7923261668d1c9'],
        'FL-130'=>['fl-130-appliance-reuse-donation','app_settings','workshop_name','5370e47380ce50a1b2d0a73942c4d15342d756af4e9e7e03ccc363c2f672f237'],
        'FL-170'=>['fl-170-school-resource-kits','settings','school_name','83fdbf3107398850049a8ee8017a86cb3bd017f175bdef75a6729eaaaab8d2de'],
        'FL-180'=>['fl-180-sports-equipment-issue','settings','club_name','02beec096c8e7f1354aff9f950d5f4ddab940143a3b7a6139e450a98fdd577e7'],
        'FL-183'=>['fl-183-food-pantry-parcels','settings','pantry_name','5bd18c88a22d22bf130d3dfd37f804308d9c8d8bb885e61aea6e5c25ec413dd8'],
        'FL-187'=>['fl-187-charity-donation-sorting','app_settings','charity_name','2a80876219f4d7e3e17bb837537ea055e2ab1b6c33889fcb298528639e6be846'],
        'FL-215'=>['fl-215-computer-deployment-handover','settings','organisation_name','1e0da0f2e20c4f33a91cee02f76af6332591735b81d48da60017032ebb4836cb'],
        'FL-219'=>['fl-219-meeting-room-av-checks','settings','building_site','05e174a927d84d87453d1b13236c00ffe77f2af251b45fda0c43ac5f54a84708'],
        'FL-236'=>['fl-236-employee-departure-returns','settings','company_name','c04d447ae4977ca0241559f9d508c83828929b96b6c27e9eb621321c4cb62779'],
        'FL-243'=>['fl-243-business-asset-register','settings','default_site_name','435278cb3f0da4b92fd3c0017317abc67e77ab5d4817c79d34e7cd9e4675fd8e'],
        'FL-247'=>['fl-247-customer-warranty-returns','settings','business_name','de4ca616f27f7d326b487f35828578cf5944c7ef0b0cac9b5a11039f4b0e4d1c'],
    ];

    public function __construct(NativeAppService $native,private Closure $owner)
    {
        parent::__construct($native);
    }

    public static function packs(): array
    {
        static $cache;
        if (isset($cache)) return $cache;
        $out=['FL-244'=>PickupReview::PACKS['FL-244']];
        foreach (self::PACKS as $code=>[$slug,$settings,$site,$hash]) {
            $family=match ($code) {
                'FL-035'=>'freight','FL-042'=>'tyre','FL-219'=>'av','FL-243'=>'register','FL-247'=>'returns',default=>$code,
            };
            $av=$code==='FL-219';
            $out[$code]=compact('family','slug','settings','site','hash')+['manifest'=>$av?null:$slug,
                'version'=>$av?'1.1.0':'1.0.0','schema'=>$av?3:2];
        }
        return $cache=$out;
    }

    public static function available(): bool { return SuiteFlags::assetReview(); }
    public static function supports(string $id): bool { return isset(self::PLANS[$id]) && self::available(); }
    public static function isPrivate(string $id): bool { return isset(self::PLANS[$id]); }
    public static function ledger(string $id): bool
    {
        return isset(self::PLANS[$id]) && (self::PLANS[$id][1]==='FL-243' || in_array($id,['C130','C373','C381','C404'],true));
    }
    public static function handoff(string $id): bool
    {
        return isset(self::PLANS[$id]) && (self::PLANS[$id][1]==='FL-244' || $id==='C152');
    }

    public static function recipe(string $id): array
    {
        [$src,$dest,$label,$key,$target]=self::PLANS[$id];
        $entry=RouteCatalogue::entry($id);
        $policies=$entry['policies'];
        PolicyFailure::check($entry['source']===$src && $entry['destination']===$dest
            && in_array($entry['mode'],['Propose','Restricted'],true)
            && self::ledger($id)===in_array('ledger',$policies,true)
            && self::handoff($id)===in_array('handoff',$policies,true)
            && !array_diff($policies,['private','ledger','handoff']),'unknown_contract',422);
        $fields=array_values(array_diff($entry['fields'],self::OMIT[$id]??[]));
        return ['source'=>self::packs()[$src]['family'],'destination'=>self::packs()[$dest]['family'],
            'provides'=>$entry['source_hint'],'consumes'=>$entry['destination_hint'],'key'=>'id','targetKey'=>$key,
            'fields'=>$fields,'targetFields'=>[$key],'confirmSite'=>true,'ownerOnly'=>true,'desk'=>true,
            'title'=>$label.' review','sourceLabel'=>$label,'destinationLabel'=>$target,
            'effect'=>'Review one verified record. No registration, stock movement, collection or release.',
            'actions'=>['propose','accept','reject'],'events'=>['request.review']];
    }

    public static function consent(string $id,array $in): array
    {
        PolicyFailure::check(self::supports($id) && ($in['confirmedAsset']??null)===true
            && ($in['confirmedPrivate']??null)===true,'consent_required',422);
        PolicyFailure::check(is_string($in['evidenceRef']??null)
            && preg_match('~^[A-Za-z0-9][A-Za-z0-9_./-]{0,63}$~D',$in['evidenceRef']),'evidence_required',422);
        $keys=['confirmedAsset','confirmedPrivate','evidenceRef'];
        if ($id==='C006') {
            PolicyFailure::check(is_string($in['approvedTime']??null)
                && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$in['approvedTime']),'invalid_instant',422);
            $keys[]='approvedTime';
        }
        if (self::ledger($id)) {
            PolicyFailure::check(($in['checkPeriodConfirmed']??null)===true,'period_confirmation_required',422);
            $keys[]='checkPeriodConfirmed';
        }
        if (self::handoff($id)) {
            PolicyFailure::check(($in['confirmedHandoff']??null)===true,'consent_required',422);
            $keys[]='confirmedHandoff';
        }
        if ($id==='C152') {
            PolicyFailure::check(($in['confirmedHandling']??null)===true,'consent_required',422);
            $keys[]='confirmedHandling';
        }
        foreach (['assetCode'=>self::PLANS[$id][3]==='location','modelCode'=>$id==='C031'] as $field=>$required) {
            if (!$required) continue;
            PolicyFailure::check(is_string($in[$field]??null)
                && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,39}$/D',$in[$field]),'invalid_field',422);
            $keys[]=$field;
        }
        return array_intersect_key($in,array_flip($keys));
    }

    public static function rows(PDO $db,string $id,bool $source,string $key,bool $exact=false,?array $from=null): array
    {
        return AssetChoices::rows($db,$id,$source,$key,$exact,$from);
    }

    public function project(array $p,array $c,string $op,string $read): array
    {
        $id=$p['recipe'];
        self::consent($id,$p);
        PolicyFailure::check(isset($p['suite']['adapters'][$id]) && $p['delegate']===''
            && $p['confirmedSite']===$c['source_site'] && $p['confirmedSite']===$c['destination_site'],'suite_review_required');
        foreach (['source_install','destination_install'] as $key) {
            PolicyFailure::check(($this->owner)($c[$key],$p['actor'])===true,'guest_owner_required',403);
        }
        $fields=$p['selection']['fields'];
        [, $destination,,$target]=self::PLANS[$id];
        $c+=['reviewer'=>$p['actor'],'release_actor'=>$p['actor'],'grant_purpose'=>$c['purpose'],'restricted_audit'=>true,
            'purpose_justified'=>$p['confirmedPrivate'],'fields_previewed'=>$p['confirmedPrivate']];
        $c['grants'][]='private';
        if (self::ledger($id)) {
            $c['grants'][]='ledger';
            $c+=['period_open'=>$p['checkPeriodConfirmed'],'item_resolved'=>$p['confirmedAsset'],'unit_resolved'=>$p['confirmedAsset'],
                'duplicate_history_checked'=>$p['confirmedAsset'],'append_only'=>true];
        }
        if (self::handoff($id)) {
            $c['grants'][]='handoff';
            $c+=['handoff_only'=>true,'local_contact_resolved'=>$p['confirmedHandoff'],'handling_confirmed'=>$p['confirmedHandling']??false];
        }
        $c['unit']=match ($id) {'C288'=>'each','C130'=>'mm',default=>'unit'};
        RoutePolicy::authorizeRead(RouteCatalogue::entry($id),$op,$c,$fields);
        $r=$this->snapshot($c['source_install'],static fn(PDO $db)=>AssetChoices::resolve($db,$id,$p['map']['source']));
        $to=$p['map']['destination'];
        $c['local'][$target]=['authority'=>$c['destination_install'],'value'=>$to['id'],'revision'=>$to['version']];
        $c['local_revisions']=array_fill_keys([$target,'slot_ref','ready_at'],$to['version']);
        $scope=array_intersect_key($c,array_flip(['purpose','source_install','destination_install','source_business','source_site']));
        foreach ($fields as $key) {
            if (!str_ends_with($key,'_ref') || !isset($r[$key])) continue;
            $subject=$r[$key];
            PolicyFailure::check(is_string($subject) && $subject!=='','missing_mapping',409);
            $value=substr(hash_hmac('sha256',MiningContract::canonical([$scope,$key,$subject]),MiningContract::epoch()),0,40);
            $c['alias_bindings'][$key]=compact('subject','value')+$scope+['active'=>true,'expires_at'=>$p['expiresAt']];
        }
        if ($destination==='FL-243') {
            $c=$this->snapshot($c['destination_install'],static fn(PDO $db)=>RegisterReview::bind($db,$id,$p,$c,$r,$to));
            if ($id==='C006') {
                $entry=$this->verifyContext($id,$read,$c,$fields);
                $due=self::clock($r['due'],$p['approvedTime'],$c);
                $issued=strtotime($r['issued']);
                $recorded=strtotime($r['recorded']);
                PolicyFailure::check($issued!==false && $recorded!==false && $issued<=$recorded && $recorded<=time()
                    && $due->getTimestamp()>time(),'invalid_window',409);
                $values=['gear_ref'=>self::alias($c,'gear_ref',$r['gear_ref']),
                    'production_ref'=>self::alias($c,'production_ref',$r['production_ref']),'due_at'=>self::instant($due)];
                $contract=FieldContract::fromDesign($entry,RouteCatalogue::types(),[
                    'gear_ref'=>['class'=>'asset','origin'=>'source'],'production_ref'=>['class'=>'document','origin'=>'source'],
                    'due_at'=>['class'=>'instant','origin'=>'source']],$fields);
                return RoutePolicy::project($contract,$read,$c,$fields,$values)['source'];
            }
            if (in_array($id,['C031','C070'],true)) return (new FieldServiceEvidence($this->native))->read($id,$read,$c,$fields);
            return (new CustodyReader($this->native,$this->owner))->read($id,$read,$c,$fields);
        }
        if ($destination==='FL-244') {
            if ($id==='C123') {
                $c['garment']=$r['id'];
                $c['garment_version']=$r['version'];
                $c['record']=$r['rail_ref'];
                $c['version']=$r['railVersion'];
                $c['mapped_record']=$c['record'];
                $c['mapped_version']=$c['version'];
            }
            return (new CollectionReader($this->native))->read($id,$read,$c,$fields);
        }
        if ($id==='C234') {
            $c['unit']=$r['unit'];
            $c['record']=$c['mapped_record']=$r['supply'];
            $c['version']=$c['mapped_version']=$r['supplyVersion'];
            $c['approved_request']=['supply'=>$r['supply'],'version'=>$r['supplyVersion'],'request'=>$r['request'],
                'request_version'=>$r['requestVersion'],'verified'=>$p['confirmedAsset']];
        }
        $c['approved_codes']['fault_code']=['failed','damaged_required'];
        return (new MaterialsEvidence($this->native))->read($id,$read,$c,$fields);
    }
}
