<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use Closure;
use FormLogic\Services\NativeAppService;
use FormLogic\Services\Suites\SuiteFlags;
use PDO;

/** Owner-signed evidence reviews. The receiving team retains scheduling and contact decisions. */
final class ServiceInbox extends ReviewedReader
{
    public const PLANS=[
        'C065'=>['FL-038','FL-031','Scheduled container move','vehicle','Active receiving vehicle'],
        'C082'=>['FL-050','FL-176','Open published ride wave','event','Open event on the ride date'],
        'C169'=>['FL-231','FL-118','Published shift assignment','room','Clean room for accommodation review'],
        'C188'=>['FL-137','FL-131','Acknowledged journey handover','enclosure','Active clean enclosure'],
        'C197'=>['FL-146','FL-149','Accepted on-site booking','room_ref','Practice room without an overlapping booking'],
        'C233'=>['FL-182','FL-190','Confirmed volunteer assignment','slot','Broadcast slot within this shift'],
        'C278'=>['FL-226','FL-149','Scheduled in-person session','room_ref','Practice room without an overlapping booking'],
        'C289'=>['FL-237','FL-059','Signed-in visit','bay_ref','Active visitor bay without a permit'],
        'C297'=>['FL-245','FL-132','Confirmed opening and offer','station','Active salon station'],
        'C445'=>['FL-238','FL-185','Trial result under review','meeting','Draft committee meeting'],
        'C212'=>['FL-161','FL-188','Scheduled class rehearsal','space_ref','Active hall space'],
        'C216'=>['FL-165','FL-239','Active bus on a locked trip','vehicle','Available vehicle with sufficient seats'],
        'C131'=>['FL-089','FL-081','Scheduled bridal fitting','garment_ref','Matching bridal garment and deadline'],
        'C290'=>['FL-238','FL-248','Adopted trial','checklist_ref','Published checklist version'],
        'C360'=>['FL-098','FL-033','Completed pick','consignment','Booked or assigned consignment'],
        'C066'=>['FL-039','FL-220','Unresolved delivery miss','thread','Verified recipient thread'],
        'C172'=>['FL-121','FL-220','Recorded delivery exception','thread','Verified recipient thread'],
        'C201'=>['FL-150','FL-241','Case awaiting review','project','Approved deadline project'],
        'C242'=>['FL-191','FL-078','Latest issued venue snapshot','group','Verified dining group'],
        'C274'=>['FL-222','FL-241','Open matter with clearance','client','Verified local client'],
        'C279'=>['FL-227','FL-241','Active document release','project','Authorised local project'],
    ]+TransportReview::PLANS+ScheduleReview::PLANS;

    private const OMIT=['C172'=>['due_at'],'C360'=>['parcel_count']]+TransportReview::OMIT+ScheduleReview::OMIT;
    private const PACKS=[
        'FL-031'=>['fl-031-removalist-quotes','settings','business_name','b9756239588b44fef73df348ba43e445a10c8addd5218bb16c0bfe5f9757be3f'],
        'FL-033'=>['fl-033-courier-dispatch-pod','settings','depot_name','6b6925e64cd80bb3ad2459002a0d4e5a7f862aa411e9d2aea48639653acf6b1a'],
        'FL-038'=>['fl-038-mobile-storage-containers','business_settings','depot_name','234b3461b82b17352a6578c16f064fd0fc4f7258044aaba4c38b4841e0c74dfd'],
        'FL-039'=>['fl-039-newspaper-delivery-rounds','settings','business_name','c5442a537fbe43bc1e832b299fb28314580d11fda1969a42f778062879c12465'],
        'FL-050'=>['fl-050-motorcycle-group-ride','app_settings','club_name','dd88dc7ff741f4f824d64c46c3e649540235d10ec2640036ac3a8b1bca17816a'],
        'FL-059'=>['fl-059-parking-permits-visitor-bookings','settings','building_name','125519c170669b3b337ab138d23ab2edaab7a3f4a7023a887d06b5089b8142b4'],
        'FL-078'=>['fl-078-restaurant-set-menu-preorders','settings','venue_name','ab02b07a5a50f1c6f81a27a4490757c025040538aec286e044026ce58f07a066'],
        'FL-081'=>['fl-081-clothing-alterations-orders','settings','studio_name','65f105716a8e36a3595bf0de2c49b9f9b44535dfe6538f55a5d5b3c8ca14113a'],
        'FL-089'=>['fl-089-bridal-boutique-fittings','settings','boutique_name','550275257dfe8313d078be62c7b8aab8f3adfcff409b992b821bbdcf7e2dd5f7'],
        'FL-098'=>['fl-098-warehouse-picking-replenishment','settings','location_name','2797525eb672ec6293325fbb294588470ab7d9a6d8bc036e0a5b3b94f7a79004'],
        'FL-118'=>['fl-118-remote-work-camp-rooms','settings','camp_name','a4c1202450a5a0f1bc2e6a9444e3c26165b1121fa2bc5da1b1ff55e6d572c889'],
        'FL-121'=>['fl-121-commercial-waste-exceptions','settings','company_name','e1c1a7800e95e36269389bd5841328eb25058235e4b1ab5570a5011273289630'],
        'FL-131'=>['fl-131-pet-boarding-kennel','settings','facility_name','8f3768a7646de001b199a694d31e4b38ec7c8cd5671432e021988523dd0a0759'],
        'FL-132'=>['fl-132-pet-grooming-styles','app_settings','salon_name','8f752eb6d3028f83f521d8a35f8b214edba52a588473472f492b8a5118152731'],
        'FL-137'=>['fl-137-pet-transport-handover','app_settings','company_name','682fdec0786a6bcaaa43c1b63a0b4df252aaaba1bf02c7cb5d82f8b965972f9f'],
        'FL-146'=>['fl-146-interpreter-health-bookings','settings','agency_name','315d532a866f406ef037141f4baf30e90ba783853540cadefbf04aa9fb2a3460'],
        'FL-149'=>['fl-149-practice-room-bookings','app_settings','practice_name','9451584f09e087daeaafac39bbcda870d56c054da3c1ec550792b64c3ce651b5'],
        'FL-150'=>['fl-150-medical-records-requests','app_settings','practice_name','46a637711bafdba0d7afa87fc9b60cbf71fea107cb598d1dfb3ba621a32512e0'],
        'FL-161'=>['fl-161-dance-school-costumes','app_settings','school_name','c4956a9bc42f3ac2638dfb5a111ae2ec61ed17470d2b6aa9a976d9ea75c93468'],
        'FL-165'=>['fl-165-school-excursion-bus','app_settings','school_name','64bd1dd3528cfc3acb62258e22cbd67cb559ecbfa2b482f157093b10a47caf68'],
        'FL-176'=>['fl-176-community-race-timing','settings','organiser_name','9313399877d45e58c8545b9e9999497ac3edc2a7b88f322f92a8f58e910a38be'],
        'FL-182'=>['fl-182-volunteer-shift-coordination','settings','primary_hub_name','6c3ae033edb9608d0b60ca3f5cf8e689456b92e4907d65e16a8d7571c94b4947'],
        'FL-185'=>['fl-185-committee-meetings-minutes','settings','org_name','a14822bfc4469305f67967fe507f11efb3310c6b3744e3e59214dc0127dd3c83'],
        'FL-188'=>['fl-188-community-hall-bookings','settings','hall_name','0c32be84c512d7d6e354b44bd438ed6cb22ebe46b0e844b5628816627d794c8c'],
        'FL-190'=>['fl-190-community-radio-roster','settings','station_name','681b8e8bad830203c963db4792bf14d9b63a2a1e7731d17b7b4b6d5b554c7dd5'],
        'FL-191'=>['fl-191-wedding-seating-guests','settings','venue_name','eade61808505ba489f414b692c423c5b07abaa99a22a6dd5fa88cc16d11c2d2f'],
        'FL-220'=>['fl-220-shared-inbox-response-review','settings','team_name','58b58d111bbc0fc7ccf5d5e0629cd7ef4243bb128c88af64b642e7adcb7c2bc4'],
        'FL-222'=>['fl-222-legal-intake-conflict-review','settings','firm_name','228e76c4bbe9710c2087382878d8c816d613a2bfd283799d34e815cd1fc274af'],
        'FL-226'=>['fl-226-research-interview-management','settings','organisation_name','bd1a6257d7b43606f6014c01d78bf7512976437665ff5a61f277945e6582aed4'],
        'FL-227'=>['fl-227-brokerage-enquiry-access','settings','brokerage_name','e56567a75d1405352b89eb25a9fc85e6b0d97960dc034e6a315f64396f59eb8b'],
        'FL-231'=>['fl-231-staff-rostering-swaps','settings','org_name','602f0069b5a127a31c684b79e4d5d54dc6220c6d2cf9416892b8fa67a4bbf80b'],
        'FL-237'=>['fl-237-workplace-visitor-signin','settings','site_name','e748647b2d6a5918a52dfb960d05dddb014b3135eea18101ab1b8ed96942d0e0'],
        'FL-238'=>['fl-238-staff-suggestions-trials','settings','organisation_name','1c0120ec0d5ad761498aabd707485578d1739e7eb6804c59c87f2655d88d0e70'],
        'FL-239'=>['fl-239-work-vehicle-pool','settings','default_depot','186764a388726ba06e535d85bf19984495a0c5a7ca79ff6a1fbb9514a5f60c3d'],
        'FL-241'=>['fl-241-client-document-portal','settings','business_name','16f077e83ef9c8f23ea9ef232befbc00feea2050fb51cb26ccf8ac2d90a44735'],
        'FL-245'=>['fl-245-appointment-cancellation-waitlist','settings','business_name','9204064b9fe39d9fe6b5932d840a202c502c82aa216a4eba96959cd4ed5f9be7'],
        'FL-248'=>['fl-248-branch-opening-checklists','settings','organisation_name','149cc8b07e0de9beec9cee6108f20d368fdf0c2d32c5445e9ae3c0d29d502774'],
    ];

    public function __construct(NativeAppService $native,private Closure $owner)
    {
        parent::__construct($native);
    }

    public static function packs(): array
    {
        static $cache;
        if (isset($cache)) return $cache;

        $out=[];
        foreach (self::PACKS as $code=>[$slug,$settings,$site,$hash]) {
            $family=match ($code) {
                'FL-033'=>'courier','FL-188'=>'hall','FL-239'=>'pool','FL-248'=>'branchOps',default=>$code,
            };
            $upgraded=in_array($code,['FL-149','FL-188'],true);
            $manifest=in_array($code,['FL-191','FL-231','FL-239'],true)?null:$slug;
            $out[$code]=compact('family','slug','settings','site','hash','manifest')+[
                'version'=>$upgraded?'1.1.0':'1.0.0','schema'=>$upgraded?3:2];
        }
        return $cache=$out+TransportReview::packs()+ScheduleReview::packs();
    }

    public static function available(): bool { return SuiteFlags::serviceReview(); }
    public static function supports(string $id): bool { return isset(self::PLANS[$id]) && self::available(); }
    public static function isPrivate(string $id): bool { return isset(self::PLANS[$id]); }
    public static function ledger(string $id): bool { return false; }
    public static function handoff(string $id): bool
    {
        return $id==='C360' || in_array($id,TransportReview::HANDOFF,true) || in_array($id,ScheduleReview::HANDOFF,true);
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
            && !array_diff($policies,['private','standard','handoff']),'unknown_contract',422);
        $fields=array_values(array_diff($entry['fields'],self::OMIT[$id]??[]));
        return ['source'=>self::packs()[$src]['family'],'destination'=>self::packs()[$dest]['family'],
            'provides'=>$entry['source_hint'],'consumes'=>$entry['destination_hint'],'key'=>'id','targetKey'=>$key,
            'fields'=>$fields,'targetFields'=>[$key],'confirmSite'=>true,'ownerOnly'=>true,'desk'=>true,
            'title'=>$label.' review','sourceLabel'=>$label,'destinationLabel'=>$target,
            'effect'=>'Review one verified record. No reservation, notification, dispatch or guest change.',
            'actions'=>['propose','accept','reject'],'events'=>['request.review']];
    }

    public static function consent(string $id,array $in): array
    {
        PolicyFailure::check(self::supports($id) && ($in['confirmedServiceReview']??null)===true
            && ($in['confirmedPrivate']??null)===true,'consent_required',422);
        PolicyFailure::check(is_string($in['evidenceRef']??null)
            && preg_match('~^[A-Za-z0-9][A-Za-z0-9_./-]{0,63}$~D',$in['evidenceRef']),'evidence_required',422);
        $keys=['confirmedServiceReview','confirmedPrivate','evidenceRef'];

        if (self::handoff($id)) {
            PolicyFailure::check(($in['confirmedHandoff']??null)===true,'consent_required',422);
            $keys[]='confirmedHandoff';
        }
        if ($id==='C056' || $id==='C193') {
            PolicyFailure::check(is_string($in['approvedTime']??null)
                && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$in['approvedTime']),'invalid_instant',422);
            $keys[]='approvedTime';
        }
        if ($id==='C242') {
            PolicyFailure::check(is_int($in['minimumGroup']??null)
                && $in['minimumGroup']>=5 && $in['minimumGroup']<=1000000,'aggregate_suppressed',422);
            $keys[]='minimumGroup';
        }
        if ($id==='C242' || $id==='C445') {
            $field=$id==='C242'?'mealCode':'measureCode';
            PolicyFailure::check(is_string($in[$field]??null)
                && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,39}$/D',$in[$field]),'invalid_field',422);
            $keys[]=$field;
        }
        return array_intersect_key($in,array_flip($keys))+ScheduleReview::consent($id,$in);
    }

    public static function rows(PDO $db,string $id,bool $source,string $key,bool $exact=false,?array $from=null): array
    {
        if (isset(TransportReview::PLANS[$id]) || isset(ScheduleReview::PLANS[$id])) {
            return TransportReview::rows($db,$id,$source,$key,$exact,$from);
        }
        return ServiceChoices::rows($db,$id,$source,$key,$exact,$from);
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
        [,,,$target]=self::PLANS[$id];
        $c+=['reviewer'=>$p['actor'],'release_actor'=>$p['actor'],'grant_purpose'=>$c['purpose'],'restricted_audit'=>true,
            'purpose_justified'=>$p['confirmedPrivate'],'fields_previewed'=>$p['confirmedPrivate']];

        $c['grants'][]='private';
        if (self::handoff($id)) {
            $c['grants'][]='handoff';
            $c+=['handoff_only'=>true,'local_contact_resolved'=>$p['confirmedHandoff'],'handling_confirmed'=>$p['confirmedHandoff']];
        }
        RoutePolicy::authorizeRead(RouteCatalogue::entry($id),$op,$c,$fields);
        if (isset(TransportReview::PLANS[$id]) || isset(ScheduleReview::PLANS[$id])) {
            return (new TransportReview($this->native))->read($p,$c,$read,$fields);
        }
        $r=$this->snapshot($c['source_install'],static fn(PDO $db)=>ServiceChoices::resolve($db,$id,$p['map']['source']));
        $to=$p['map']['destination'];
        $c['local'][$target]=['authority'=>$c['destination_install'],'value'=>$to['id'],'revision'=>$to['version']];
        $c['local_revisions'][$target]=$to['version'];
        if ($id==='C360') {
            $c+=['reference_key'=>MiningContract::epoch(),'mapping_revision'=>$p['revision'],'target'=>$to['id'],
                'target_version'=>$to['version'],'completed_pick_is_ready'=>$p['confirmedHandoff']];
            return (new FactoryReader($this->native))->read($id,$read,$c,$fields)['source'];
        }
        // EvidenceReview projects with the original context. Bind its aliases to these precise rows before reading.
        if (in_array($id,['C065','C082','C169','C188','C197','C233','C289','C297','C212','C216'],true)) {
            $c=$c['hostBindings']->bind($c,$r);
        }
        // Vehicle seats and wave capacity are published limits, never a headcount of actual attendees.
        if ($id==='C082' || $id==='C216') $c['aggregates_safe']=true;
        if ($id==='C212' || $id==='C216') {
            if ($id==='C216') $c['trip_version']=$r['tripVersion'];
            return (new SessionEvidence($this->native))->read($id,$read,$c,$fields);
        }
        if ($id==='C242') {
            $r['event_ref']=$c['source_install'];
            $c+=['final_snapshot'=>$c['record'],'minimum_group'=>$p['minimumGroup'],'meal_codes'=>[$p['mealCode']]];
        }
        $scope=array_intersect_key($c,array_flip(['purpose','source_install','destination_install','source_business','source_site']));
        foreach ($fields as $key) {
            if (isset($c['alias_bindings'][$key])) continue;
            if (!(str_ends_with($key,'_ref') || str_ends_with($key,'_token')) || !isset($r[$key])) continue;
            $subject=$r[$key];
            PolicyFailure::check(is_string($subject) && $subject!=='','missing_mapping',409);
            if ($id==='C278' || $id==='C445') $subject=$key.':'.$subject;
            $value=substr(hash_hmac('sha256',MiningContract::canonical([$scope,$key,$subject]),MiningContract::epoch()),0,40);
            $c['alias_bindings'][$key]=compact('subject','value')+$scope+['active'=>true,'expires_at'=>$p['expiresAt']];
        }
        if ($id==='C131') {
            $c['mapped_subject']=$r['subject'];
            return (new ServiceProposalReader($this->native))->read($id,$read,$c,$fields);
        }
        if ($id==='C290') {
            $c+=['mapped_subject'=>$r['subject'],'published_version'=>$to['publication'],'published_revision'=>$to['publicationVersion']];
            return (new ChecklistReader($this->native))->read($id,$read,$c,$fields);
        }
        if ($id==='C066' || $id==='C172') {
            unset($c['hostBindings']);
            $c+=['local_review_only'=>true,'local_contact_resolved'=>$p['confirmedServiceReview']];
            $first=$c['alias_bindings'][$fields[0]]['value'];
            $c['local']['code']=['subject'=>$first,'authority'=>$c['destination_install'],'revision'=>$p['revision'],
                'value'=>'FL-'.strtoupper(substr($first,0,32))];
            $c['local_revisions']['code']=$p['revision'];
            return (new SupportReader($this->native,$this->owner))->read($id,$read,$c,$fields);
        }
        if (in_array($id,['C201','C242','C274','C279'],true)) {
            $rows=(new SpecialistReader($this->native))->read($id,$read,$c,$fields);
            PolicyFailure::check(count($rows)===1,'missing_mapping',409);
            return $rows[0];
        }
        if ($id==='C445') $c['codes']['measure_code']=[$p['measureCode']];
        return (new RequestEvidence($this->native))->read($id,$read,$c,$fields);
    }
}
