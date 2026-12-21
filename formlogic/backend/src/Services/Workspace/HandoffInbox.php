<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use FormLogic\Services\Suites\SuiteFlags;
use PDO;

/** A scoped alias may request local review. Only the receiving application controls access or release. */
final class HandoffInbox extends ReviewedReader
{
    public const PLANS=[
        'C064'=>['FL-038','FL-237','Scheduled yard visit'],
        'C081'=>['FL-049','FL-237','Unreleased auction lot'],
        'C094'=>['FL-059','FL-237','Confirmed visitor bay'],
        'C249'=>['FL-198','FL-237','Approved contractor slot'],
        'C323'=>['FL-036','FL-237','Confirmed dock booking'],
        'C417'=>['FL-192','FL-237','Allocated festival pitch'],
        'C425'=>['FL-204','FL-237','Confirmed guest appearance'],
        'C016'=>['FL-008','FL-244','Ready toy hold'],
        'C128'=>['FL-086','FL-244','Completed repair'],
        'C198'=>['FL-147','FL-244','Received optical shipment'],
        'C219'=>['FL-168','FL-244','Packed uniform order'],
        'C395'=>['FL-155','FL-244','Approved fitting'],
        'C408'=>['FL-176','FL-244','Assigned race packet'],
        'C104'=>['FL-068','FL-033','Arranged property handover'],
        'C194'=>['FL-143','FL-033','Scheduled lab dispatch'],
        'C238'=>['FL-187','FL-033','Promised donation allocation'],
        'C240'=>['FL-189','FL-033','Undelivered signage'],
        'C107'=>['FL-071','FL-033','Packed bakery delivery'],
        'C112'=>['FL-074','FL-033','Packed meal box'],
        'C124'=>['FL-083','FL-033','Wrapped florist order'],
        'C347'=>['FL-075','FL-033','Chilled order ready for collection'],
        'C377'=>['FL-123','FL-033','Picked salvage item'],
        'C427'=>['FL-206','FL-033','Paid original artwork'],
        'C449'=>['FL-247','FL-033','Booked inbound return'],
    ];

    // These proposals retain the same local consent and handling checks as
    // restricted handoffs. Unsupported counts and handling flags never travel.
    private const COURIER_PROPOSALS=[
        'C107'=>['pack_count'],'C112'=>['chilled_flag'],'C124'=>['fragile_flag'],
        'C347'=>['pack_count'],'C377'=>[],'C427'=>['parcel_count','fragile_flag'],'C449'=>['parcel_count'],
    ];

    private const PACKS=[
        'FL-008'=>['fl-008-community-toy-library','settings','library_name','708095915b2cbce24386d6c088e044f4e4d64d80a19320ef257a2547ff6bab7e'],
        'FL-033'=>['fl-033-courier-dispatch-pod','settings','depot_name','6b6925e64cd80bb3ad2459002a0d4e5a7f862aa411e9d2aea48639653acf6b1a'],
        'FL-036'=>['fl-036-loading-dock-appointments','settings','warehouse_name','37c5875fb773cd51cb18daaa0caa93417870acafed82455d4bd7a53482f9f34a'],
        'FL-038'=>['fl-038-mobile-storage-containers','business_settings','depot_name','234b3461b82b17352a6578c16f064fd0fc4f7258044aaba4c38b4841e0c74dfd'],
        'FL-049'=>['fl-049-vehicle-auction-intake','settings','auction_house_name','81d583033dae499b0c57fde96719deaae19a3d906c73856c7d01f8d24616d0b6'],
        'FL-059'=>['fl-059-parking-permits-visitor-bookings','settings','building_name','125519c170669b3b337ab138d23ab2edaab7a3f4a7023a887d06b5089b8142b4'],
        'FL-068'=>['fl-068-hotel-lost-property','settings','hotel_name','727affde940b5b2ab778b409a9aa940f4978e36c8e793514d2acd263e9af9e7e'],
        'FL-075'=>['fl-075-butcher-cut-sheets','app_settings','shop_name','7ec84a1e99c3142115afb4f8842380c4bee5fbd18b5ee51a92de33bc95fb86d1'],
        'FL-123'=>['fl-123-reusable-building-salvage','settings','yard_name','aec434ff6c960a755881e7d2d4b55543f413cb7999fc16c27f7a78f52a1eb959'],
        'FL-086'=>['fl-086-jewellery-repairs-valuables','settings','atelier_name','b0ffa6a24d56972ff9db0337a02aa81b604803c144ded8b248a6be2404015f76'],
        'FL-143'=>['fl-143-dental-lab-case-tracking','app_settings','lab_name','3ca20edc865e3ba467f982e6abe04a8b727383cdca7e8cbb42faeed7bf88b9e7'],
        'FL-147'=>['fl-147-optical-frame-orders','settings','practice_name','06db64a0b099fa6eef19190031de13629d20a400e1659ab3e4cc946e7de5d88a'],
        'FL-155'=>['fl-155-wig-hairpiece-orders','settings','studio_name','66493ccbde011f1b72dd73388171c3aee6a3bb4bf5a7deed02b626cb3061b576'],
        'FL-168'=>['fl-168-school-uniform-orders','app_settings','school_name','4cca257c3d92baea951e4f7f382cfb942f37a1b5204b3995cb89f67f2590e6b4'],
        'FL-176'=>['fl-176-community-race-timing','settings','organiser_name','9313399877d45e58c8545b9e9999497ac3edc2a7b88f322f92a8f58e910a38be'],
        'FL-187'=>['fl-187-charity-donation-sorting','app_settings','charity_name','2a80876219f4d7e3e17bb837537ea055e2ab1b6c33889fcb298528639e6be846'],
        'FL-189'=>['fl-189-fundraising-pledges-benefits','app_settings','org_name','13045f5d5f004557d3840fc40986f913c0bffd3a7aa95b7b66ec607cb4112446'],
        'FL-192'=>['fl-192-festival-stallholders','app_settings','organisation_name','54accbd2f785409f9f8dfdcc168bb83042c56d875191fbcb2bc606406b3efe5e'],
        'FL-198'=>['fl-198-exhibition-stand-orders','settings','event_name','e05454fa6ee97dbab27bc3b3249bdec8d14f21dcf6345115ed3409fa69c501b5'],
        'FL-204'=>['fl-204-podcast-production','app_settings','studio_name','9bcab371386bff002359bead550ec864c22c3db58b9dc49081ab786d492ded5d'],
        'FL-237'=>['fl-237-workplace-visitor-signin','settings','site_name','e748647b2d6a5918a52dfb960d05dddb014b3135eea18101ab1b8ed96942d0e0'],
    ];

    private const TARGETS=[
        'FL-237'=>['host','Active local host','No registration, pass, badge or sign-in.'],
        'FL-244'=>['slot','Open collection slot','No order, hold, payment or release.'],
        'FL-033'=>['route_ref','Planned courier run','No consignment, assignment or dispatch.'],
    ];

    public static function packs(): array
    {
        $out=['FL-244'=>PickupReview::PACKS['FL-244']];
        foreach (self::PACKS as $code=>[$slug,$settings,$site,$hash]) {
            $family=match ($code) {'FL-036'=>'dock','FL-033'=>'courier','FL-123'=>'salvage',default=>$code};
            $out[$code]=compact('family','slug','settings','site','hash')+['manifest'=>$slug,'version'=>'1.0.0','schema'=>2];
        }
        return $out;
    }

    public static function available(): bool
    {
        return SuiteFlags::privateLookups() && SuiteFlags::reviewInbox();
    }

    public static function supports(string $id): bool
    {
        return isset(self::PLANS[$id]) && self::available();
    }

    public static function recipe(string $id): array
    {
        $entry=RouteCatalogue::entry($id);
        [$source,$destination,$label]=self::PLANS[$id];
        [$target,$targetLabel,$limit]=self::TARGETS[$destination];
        $proposal=isset(self::COURIER_PROPOSALS[$id]);
        PolicyFailure::check($entry['source']===$source && $entry['destination']===$destination
            && $entry['policies']===($proposal?['handoff']:['private','handoff'])
            && $entry['mode']===($proposal?'Propose':'Restricted'));
        $omit=self::COURIER_PROPOSALS[$id]??match($id) {
            'C081'=>['pass_ref'],'C219'=>['bag_count'],
            'C104','C194','C238','C240'=>['parcel_count'],default=>[],
        };
        return ['source'=>self::packs()[$source]['family']??RequestCatalogue::pack($source)['family'],'destination'=>self::packs()[$destination]['family'],
            'provides'=>$entry['source_hint'],'consumes'=>$entry['destination_hint'],'key'=>'id','targetKey'=>$target,
            'fields'=>array_values(array_diff($entry['fields'],$omit)),'targetFields'=>[$target],
            'confirmSite'=>true,'ownerOnly'=>true,'desk'=>true,'title'=>$label.' review','sourceLabel'=>$label,
            'destinationLabel'=>$targetLabel,'effect'=>'Review one verified handoff. Contacts stay local. '.$limit,
            'actions'=>['propose','accept','reject'],'events'=>['request.review']];
    }

    public static function consent(string $id,array $in): array
    {
        PolicyFailure::check(self::supports($id) && ($in['confirmedHandoff']??null)===true
            && ($in['confirmedPrivate']??null)===true,'consent_required',422);
        PolicyFailure::check(is_string($in['evidenceRef']??null)
            && preg_match('~^[A-Za-z0-9][A-Za-z0-9_./-]{0,63}$~D',$in['evidenceRef']),'evidence_required',422);
        $keys=['confirmedHandoff','confirmedPrivate','evidenceRef'];
        if (in_array($id,['C081','C425'],true)) {
            if ($id==='C081') {
                PolicyFailure::check(($in['collectorVerified']??null)===true,'collector_verification_required',422);
                $keys[]='collectorVerified';
            }
            PolicyFailure::check(is_string($in['calendarDate']??null) && is_string($in['calendarEnd']??null)
                && is_string($in['calendarStart']??null) && preg_match('/^\d{4}-\d\d-\d\d$/D',$in['calendarDate'])
                && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D',$in['calendarEnd'])
                && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D',$in['calendarStart'])
                && $in['calendarEnd']>$in['calendarStart'],'window_required',422);
            $keys=array_merge($keys,['calendarDate','calendarStart','calendarEnd']);
        }
        if (self::PLANS[$id][1]==='FL-033') {
            PolicyFailure::check(($in['confirmedHandling']??null)===true,'consent_required',422);
            PolicyFailure::check(is_string($in['calendarStart']??null)
                && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D',$in['calendarStart']),'window_required',422);
            $keys=array_merge($keys,['calendarStart','confirmedHandling']);
        }
        return array_intersect_key($in,array_flip($keys));
    }

    private static function visitor(array $p,array $c,array $from,array $to): array
    {
        $id=$p['recipe'];
        $c['host_reviewed']=$p['confirmedHandoff'];
        if ($id==='C425') {
            $c['appearance']=$from['id'];
            $c['appearance_version']=$from['version'];
            $c['record']=$c['mapped_record']=$from['guest_token'];
            $c['version']=$c['mapped_version']=$from['guestVersion'];
        }
        if ($id==='C081') $c['collector_verified']=$p['collectorVerified'];
        if (in_array($id,['C081','C425'],true)) {
            $c['visit_window']=['day'=>$p['calendarDate'],'start'=>$p['calendarStart'],'end'=>$p['calendarEnd'],
                'subject'=>$c['record'],'version'=>$c['version'],'host'=>$to['id'],'host_revision'=>$to['version'],
                'confirmed'=>$p['confirmedHandoff']];
        }
        return $c;
    }

    public function project(array $p,array $c,string $op,string $read): array
    {
        $id=$p['recipe'];
        self::consent($id,$p);
        PolicyFailure::check(isset($p['suite']['adapters'][$id]) && $p['delegate']===''
            && $p['confirmedSite']===$c['source_site'] && $p['confirmedSite']===$c['destination_site'],'suite_review_required');
        $fields=$p['selection']['fields'];
        $to=$p['map']['destination'];
        $destination=self::PLANS[$id][1];
        $target=self::TARGETS[$destination][0];
        $c+=['reviewer'=>$p['actor'],'release_actor'=>$p['actor'],'grant_purpose'=>$c['purpose'],'restricted_audit'=>true,
            'purpose_justified'=>$p['confirmedPrivate'],'fields_previewed'=>$p['confirmedPrivate'],
            'handoff_only'=>$p['confirmedHandoff'],'local_contact_resolved'=>$p['confirmedHandoff']];
        $c['grants']=array_merge($c['grants'],['private','handoff']);
        RoutePolicy::authorizeRead(RouteCatalogue::entry($id),$op,$c,$fields);
        $from=$this->snapshot($c['source_install'],static fn(PDO $db)=>HandoffChoices::resolve($db,$id,$p['map']['source']));
        $c['local'][$target]=['authority'=>$c['destination_install'],'value'=>$to['id'],'revision'=>$to['version']];
        $c['local_revisions']=array_fill_keys([$target,'host_ref','pickup_at','start_at','end_at','ready_at','window_at'],$to['version']);
        $scope=array_intersect_key($c,array_flip(['purpose','source_install','destination_install','source_business','source_site']));
        foreach ($fields as $key) {
            if ((!str_ends_with($key,'_ref') && $key!=='guest_token') || $key==='host_ref' || $key==='route_ref') continue;
            $subject=$from[$key]??null;
            PolicyFailure::check(is_string($subject) && $subject!=='','missing_mapping',409);
            // Stay stable across repeated reviews at this receiver so a matching native receipt blocks re-staging.
            $value=substr(hash_hmac('sha256',MiningContract::canonical([$scope,$key,$subject]),MiningContract::epoch()),0,40);
            $c['alias_bindings'][$key]=compact('subject','value')+$scope+['active'=>true,'expires_at'=>$p['expiresAt']];
        }
        if ($destination==='FL-237') {
            $c=self::visitor($p,$c,$from,$to);
            return (new VisitorReader($this->native))->read($id,$read,$c,$fields);
        }
        if ($destination==='FL-033') {
            $p['map']['source']=$from;
            $c=CourierHandoff::context($p,$c);
            return (new CourierReader($this->native))->read($id,$read,$c,$fields);
        }
        return (new CollectionReader($this->native))->read($id,$read,$c,$fields);
    }
}
