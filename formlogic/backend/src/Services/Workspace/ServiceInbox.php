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
        'FL-031'=>['fl-031-removalist-quotes','settings','business_name',ReviewedApps::HASH['FL-031']],
        'FL-033'=>['fl-033-courier-dispatch-pod','settings','depot_name',ReviewedApps::HASH['FL-033']],
        'FL-038'=>['fl-038-mobile-storage-containers','business_settings','depot_name',ReviewedApps::HASH['FL-038']],
        'FL-039'=>['fl-039-newspaper-delivery-rounds','settings','business_name',ReviewedApps::HASH['FL-039']],
        'FL-050'=>['fl-050-motorcycle-group-ride','app_settings','club_name',ReviewedApps::HASH['FL-050']],
        'FL-059'=>['fl-059-parking-permits-visitor-bookings','settings','building_name',ReviewedApps::HASH['FL-059']],
        'FL-078'=>['fl-078-restaurant-set-menu-preorders','settings','venue_name',ReviewedApps::HASH['FL-078']],
        'FL-081'=>['fl-081-clothing-alterations-orders','settings','studio_name',ReviewedApps::HASH['FL-081']],
        'FL-089'=>['fl-089-bridal-boutique-fittings','settings','boutique_name',ReviewedApps::HASH['FL-089']],
        'FL-098'=>['fl-098-warehouse-picking-replenishment','settings','location_name',ReviewedApps::HASH['FL-098']],
        'FL-118'=>['fl-118-remote-work-camp-rooms','settings','camp_name',ReviewedApps::HASH['FL-118']],
        'FL-121'=>['fl-121-commercial-waste-exceptions','settings','company_name',ReviewedApps::HASH['FL-121']],
        'FL-131'=>['fl-131-pet-boarding-kennel','settings','facility_name',ReviewedApps::HASH['FL-131']],
        'FL-132'=>['fl-132-pet-grooming-styles','app_settings','salon_name',ReviewedApps::HASH['FL-132']],
        'FL-137'=>['fl-137-pet-transport-handover','app_settings','company_name',ReviewedApps::HASH['FL-137']],
        'FL-146'=>['fl-146-interpreter-health-bookings','settings','agency_name',ReviewedApps::HASH['FL-146']],
        'FL-149'=>['fl-149-practice-room-bookings','app_settings','practice_name',ReviewedApps::HASH['FL-149']],
        'FL-150'=>['fl-150-medical-records-requests','app_settings','practice_name',ReviewedApps::HASH['FL-150']],
        'FL-161'=>['fl-161-dance-school-costumes','app_settings','school_name',ReviewedApps::HASH['FL-161']],
        'FL-165'=>['fl-165-school-excursion-bus','app_settings','school_name',ReviewedApps::HASH['FL-165']],
        'FL-176'=>['fl-176-community-race-timing','settings','organiser_name',ReviewedApps::HASH['FL-176']],
        'FL-182'=>['fl-182-volunteer-shift-coordination','settings','primary_hub_name',ReviewedApps::HASH['FL-182']],
        'FL-185'=>['fl-185-committee-meetings-minutes','settings','org_name',ReviewedApps::HASH['FL-185']],
        'FL-188'=>['fl-188-community-hall-bookings','settings','hall_name',ReviewedApps::HASH['FL-188']],
        'FL-190'=>['fl-190-community-radio-roster','settings','station_name',ReviewedApps::HASH['FL-190']],
        'FL-191'=>['fl-191-wedding-seating-guests','settings','venue_name',ReviewedApps::HASH['FL-191']],
        'FL-220'=>['fl-220-shared-inbox-response-review','settings','team_name',ReviewedApps::HASH['FL-220']],
        'FL-222'=>['fl-222-legal-intake-conflict-review','settings','firm_name',ReviewedApps::HASH['FL-222']],
        'FL-226'=>['fl-226-research-interview-management','settings','organisation_name',ReviewedApps::HASH['FL-226']],
        'FL-227'=>['fl-227-brokerage-enquiry-access','settings','brokerage_name',ReviewedApps::HASH['FL-227']],
        'FL-231'=>['fl-231-staff-rostering-swaps','settings','org_name',ReviewedApps::HASH['FL-231']],
        'FL-237'=>['fl-237-workplace-visitor-signin','settings','site_name',ReviewedApps::HASH['FL-237']],
        'FL-238'=>['fl-238-staff-suggestions-trials','settings','organisation_name',ReviewedApps::HASH['FL-238']],
        'FL-239'=>['fl-239-work-vehicle-pool','settings','default_depot',ReviewedApps::HASH['FL-239']],
        'FL-241'=>['fl-241-client-document-portal','settings','business_name',ReviewedApps::HASH['FL-241']],
        'FL-245'=>['fl-245-appointment-cancellation-waitlist','settings','business_name',ReviewedApps::HASH['FL-245']],
        'FL-248'=>['fl-248-branch-opening-checklists','settings','organisation_name',ReviewedApps::HASH['FL-248']],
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
            $manifest=in_array($code,['FL-191','FL-231','FL-239'],true)?null:$slug;
            $out[$code]=compact('family','slug','settings','site','hash','manifest')+[
                'version'=>ReviewedApps::VERSION[$code],'schema'=>ReviewedApps::SCHEMA[$code]];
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
