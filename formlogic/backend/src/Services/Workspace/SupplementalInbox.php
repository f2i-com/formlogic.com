<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use Closure;
use FormLogic\Services\NativeAppService;
use FormLogic\Services\Suites\SuiteFlags;
use PDO;

/** Owner-confirmed evidence reviews. The receiving team retains scheduling and contact decisions. */
final class SupplementalInbox extends ReviewedReader
{
    public const PLANS=[
        'C103'=>['FL-067','FL-062','Shared bunk group for the full retreat','block','Active private group block in a mixed dorm'],
        'C008'=>['FL-004','FL-082','Garment awaiting cleaning','service','Active cleaning service'],
        'C019'=>['FL-010','FL-097','Open instrument repair','machine','Maintenance equipment record'],
        'C027'=>['FL-014','FL-052','Completed strata treatment','building','Common property building'],
        'C051'=>['FL-028','FL-052','Open defect','building','Common property building'],
        'C087'=>['FL-053','FL-028','Final fixture observation','room','Defect room'],
        'C093'=>['FL-058','FL-065','Confirmed stay','property','Active linen property'],
        'C095'=>['FL-060','FL-034','Reserved delivery piece','appointment','Primary delivery with matching SKU'],
        'C096'=>['FL-061','FL-069','Confirmed campsite stay','operator_ref','Approved operator'],
        'C097'=>['FL-062','FL-065','Linen collection task','pack','Delivered pack and SKU'],
        'C106'=>['FL-070','FL-068','Unclaimed baggage ticket','location_ref','Lost property location'],
        'C118'=>['FL-079','FL-192','Planned pitch shift','allocation','Allocated pitch and matched power requirement'],
        'C143'=>['FL-101','FL-129','Saleable batch','species_ref','Matching species'],
        'C182'=>['FL-131','FL-132','Boarded pet','style','Current grooming style'],
        'C207'=>['FL-156','FL-159','Approved styling request','sample_ref','Available sample'],
        'C211'=>['FL-160','FL-081','Fitting needing adjustments','garment_ref','Garment and alteration service'],
        'C222'=>['FL-171','FL-180','Scheduled match','equipment_ref','Available kit item'],
        'C320'=>['FL-031','FL-040','Signed damage handover','delivery','Damaged delivery'],
        'C332'=>['FL-053','FL-052','Final common property observation','building','Affected building'],
        'C338'=>['FL-062','FL-070','Confirmed hostel stay','position','Available bag position'],
        'C341'=>['FL-067','FL-078','Confirmed meal enrolments','group','Open dining group for the same sitting'],
        'C351'=>['FL-083','FL-106','Active arrangement','variety_ref','Available stem variety'],
        'C397'=>['FL-159','FL-082','Returned sample piece','service','Active cleaning service'],
        'C400'=>['FL-163','FL-010','Scheduled recital performance','instrument','Available instrument'],
        'C416'=>['FL-191','FL-188','Issued attendance total','session','Matching hall session'],
    ];

    private const PACKS=[
        'FL-034'=>['fl-034-furniture-delivery-assembly','app_settings','business_name',ReviewedApps::HASH['FL-034']],
        'FL-060'=>['fl-060-property-styling-staging','settings','studio_name',ReviewedApps::HASH['FL-060']],
        'FL-067'=>['fl-067-group-retreat-planner','app_settings','default_venue_name',ReviewedApps::HASH['FL-067']],
        'FL-078'=>['fl-078-restaurant-set-menu-preorders','settings','venue_name',ReviewedApps::HASH['FL-078']],
        'FL-079'=>['fl-079-food-truck-pitch-prep','settings','business_name',ReviewedApps::HASH['FL-079']],
        'FL-192'=>['fl-192-festival-stallholders','app_settings','organisation_name',ReviewedApps::HASH['FL-192']],
        'FL-004'=>['fl-004-costume-hire','settings','studio_name',ReviewedApps::HASH['FL-004']],
        'FL-010'=>['fl-010-musical-instrument-rental','settings','shop_name',ReviewedApps::HASH['FL-010']],
        'FL-014'=>['fl-014-pest-control-visits','settings','business_name',ReviewedApps::HASH['FL-014']],
        'FL-028'=>['fl-028-construction-handover','settings','business_name',ReviewedApps::HASH['FL-028']],
        'FL-031'=>['fl-031-removalist-quotes','settings','business_name',ReviewedApps::HASH['FL-031']],
        'FL-040'=>['fl-040-freight-damage-claims','settings','company_name',ReviewedApps::HASH['FL-040']],
        'FL-052'=>['fl-052-strata-requests-committee','settings','scheme_name',ReviewedApps::HASH['FL-052']],
        'FL-053'=>['fl-053-rental-property-inspections','settings','agency_name',ReviewedApps::HASH['FL-053']],
        'FL-058'=>['fl-058-holiday-home-owner-statements','app_settings','agency_name',ReviewedApps::HASH['FL-058']],
        'FL-061'=>['fl-061-caravan-park-reservations','settings','park_name',ReviewedApps::HASH['FL-061']],
        'FL-062'=>['fl-062-hostel-bed-allocation','settings','property_name',ReviewedApps::HASH['FL-062']],
        'FL-065'=>['fl-065-holiday-house-linen-exchange','settings','business_name',ReviewedApps::HASH['FL-065']],
        'FL-068'=>['fl-068-hotel-lost-property','settings','hotel_name',ReviewedApps::HASH['FL-068']],
        'FL-069'=>['fl-069-visitor-centre-referrals','settings','centre_name',ReviewedApps::HASH['FL-069']],
        'FL-070'=>['fl-070-luggage-storage-tickets','settings','business_name',ReviewedApps::HASH['FL-070']],
        'FL-081'=>['fl-081-clothing-alterations-orders','settings','studio_name',ReviewedApps::HASH['FL-081']],
        'FL-082'=>['fl-082-laundry-dry-cleaning','app_settings','shop_name',ReviewedApps::HASH['FL-082']],
        'FL-083'=>['fl-083-florist-orders-deliveries','settings','shop_name',ReviewedApps::HASH['FL-083']],
        'FL-097'=>['fl-097-machine-maintenance-spares','settings','plant_name',ReviewedApps::HASH['FL-097']],
        'FL-101'=>['fl-101-plant-nursery-propagation','settings','nursery_name',ReviewedApps::HASH['FL-101']],
        'FL-106'=>['fl-106-cut-flower-farm-orders','app_settings','packhouse_name',ReviewedApps::HASH['FL-106']],
        'FL-129'=>['fl-129-habitat-restoration-monitoring','app_settings','organisation_name',ReviewedApps::HASH['FL-129']],
        'FL-131'=>['fl-131-pet-boarding-kennel','settings','facility_name',ReviewedApps::HASH['FL-131']],
        'FL-132'=>['fl-132-pet-grooming-styles','app_settings','salon_name',ReviewedApps::HASH['FL-132']],
        'FL-156'=>['fl-156-personal-styling-wardrobe','settings','studio_name',ReviewedApps::HASH['FL-156']],
        'FL-159'=>['fl-159-fashion-sample-loans','app_settings','showroom_name',ReviewedApps::HASH['FL-159']],
        'FL-160'=>['fl-160-made-to-measure-suits','app_settings','atelier_name',ReviewedApps::HASH['FL-160']],
        'FL-163'=>['fl-163-music-recital-planner','settings','studio_name',ReviewedApps::HASH['FL-163']],
        'FL-171'=>['fl-171-sports-team-fixtures','settings','club_name',ReviewedApps::HASH['FL-171']],
        'FL-180'=>['fl-180-sports-equipment-issue','settings','club_name',ReviewedApps::HASH['FL-180']],
        'FL-188'=>['fl-188-community-hall-bookings','settings','hall_name',ReviewedApps::HASH['FL-188']],
        'FL-191'=>['fl-191-wedding-seating-guests','settings','venue_name',ReviewedApps::HASH['FL-191']],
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
                'FL-014'=>'pest','FL-069'=>'referrals','FL-156'=>'wardrobe','FL-159'=>'samples','FL-188'=>'hall',default=>$code,
            };
            $manifest=$code==='FL-191'?null:$slug;
            $out[$code]=compact('family','slug','settings','site','hash','manifest')+[
                'version'=>ReviewedApps::VERSION[$code],'schema'=>ReviewedApps::SCHEMA[$code]];
        }
        return $cache=$out;
    }

    public static function available(): bool { return SuiteFlags::supplementalReview(); }
    public static function supports(string $id): bool { return isset(self::PLANS[$id]) && self::available(); }
    public static function isPrivate(string $id): bool { return in_array($id,['C019','C103','C106','C211','C332','C338','C341','C400','C416'],true); }
    public static function ledger(string $id): bool { return $id==='C019'; }
    public static function handoff(string $id): bool { return false; }

    public static function recipe(string $id): array
    {
        PolicyFailure::check(self::supports($id),'unknown_contract',422);
        [$src,$dest,$label,$key,$target]=self::PLANS[$id];
        $entry=RouteCatalogue::entry($id);
        $policies=self::isPrivate($id)?['private']:['standard'];
        if (self::ledger($id)) $policies[]='ledger';
        PolicyFailure::check($entry['source']===$src && $entry['destination']===$dest
            && in_array($entry['mode'],['Propose','Restricted'],true)
            && $entry['policies']===$policies,'unknown_contract',422);
        return ['source'=>self::packs()[$src]['family'],'destination'=>self::packs()[$dest]['family'],
            'provides'=>$entry['source_hint'],'consumes'=>$entry['destination_hint'],'key'=>'id','targetKey'=>$key,
            'fields'=>$entry['fields'],'targetFields'=>[$key],'confirmSite'=>true,'ownerOnly'=>true,'desk'=>true,
            'title'=>$label.' review','sourceLabel'=>$label,'destinationLabel'=>$target,
            'effect'=>'The owner requests review of one matched instruction. No booking, stock movement or customer contact.',
            'actions'=>['propose','accept','reject'],'events'=>['request.review']];
    }

    private const DEADLINES=['C008','C019','C093','C097','C118','C182','C211','C338','C400'];
    private const DATES=['C027','C096','C106','C207','C351','C397'];
    private const COUNTS=['C093','C096','C097','C103','C118','C143','C338','C341','C351'];
    private const AGGREGATES=['C103','C341','C416'];

    public static function consent(string $id,array $in): array
    {
        PolicyFailure::check(self::supports($id) && ($in['confirmedSupplemental']??null)===true,'consent_required',422);
        PolicyFailure::check(is_string($in['evidenceRef']??null)
            && preg_match('~^[A-Za-z0-9][A-Za-z0-9_./-]{0,63}$~D',$in['evidenceRef']),'evidence_required',422);
        $out=['confirmedSupplemental'=>true,'evidenceRef'=>$in['evidenceRef']];
        if (self::isPrivate($id)) {
            PolicyFailure::check(($in['confirmedPrivate']??null)===true,'consent_required',422);
            $out['confirmedPrivate']=true;
        }
        if (in_array($id,self::DEADLINES,true)) {
            foreach ($id==='C400'?['instructionAt','instructionEnd']:['instructionAt'] as $key) {
                PolicyFailure::check(is_string($in[$key]??null) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d$/D',$in[$key]),'invalid_instant',422);
                $out[$key]=$in[$key];
            }
        }
        if (in_array($id,self::DATES,true)) {
            $date=$in['instructionDate']??null;
            PolicyFailure::check(is_string($date) && preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D',$date,$m)
                && checkdate((int)$m[2],(int)$m[3],(int)$m[1]),'invalid_date',422);
            $out['instructionDate']=$date;
        }
        if (in_array($id,self::COUNTS,true)) {
            $count=$in['instructionCount']??null;
            PolicyFailure::check(is_int($count) && $count>=1 && $count<=9999,'invalid_quantity',422);
            $out['instructionCount']=$count;
        }
        if ($id==='C019' || $id==='C051') {
            $allowed=$id==='C019'?['mechanical','electrical','structural','other']:['structural','plumbing','electrical','safety','surface','other'];
            PolicyFailure::check(in_array($in['instructionCode']??null,$allowed,true),'invalid_field',422);
            $out['instructionCode']=$in['instructionCode'];
        }
        if ($id==='C051') {
            PolicyFailure::check(in_array($in['instructionPriority']??null,['low','normal','high','urgent'],true),'invalid_field',422);
            $out['instructionPriority']=$in['instructionPriority'];
        }
        if (in_array($id,self::AGGREGATES,true)) {
            $min=$in['minimumGroup']??null;
            PolicyFailure::check(is_int($min) && $min>=5 && $min<=1000000,'aggregate_suppressed',422);
            $out['minimumGroup']=$min;
        }
        if ($id==='C103') {
            PolicyFailure::check(($in['confirmedGroupMapping']??null)===true,'consent_required',422);
            PolicyFailure::check($out['instructionCount']>=$out['minimumGroup'],'aggregate_suppressed',422);
            $out['confirmedGroupMapping']=true;
        }
        return $out;
    }

    public static function rows(PDO $db,string $id,bool $source,string $key,bool $exact=false,?array $from=null): array
    {
        return SupplementalChoices::rows($db,$id,$source,$key,$exact,$from);
    }

    private static function wallTime(string $stamp,array $c): \DateTimeImmutable
    {
        $parts=explode('T',$stamp);
        return self::clock($parts[0],$parts[1],$c);
    }

    private static function slot(string $day,string $range,array $c): array
    {
        self::eligible(preg_match('/^(\d\d:\d\d) *- *(\d\d:\d\d)$/D',$range,$window)===1);
        $start=self::clock($day,$window[1],$c);
        $end=self::clock($day,$window[2],$c);
        self::eligible($end>$start);
        return [$start,$end];
    }

    private static function observation(string $stamp): \DateTimeImmutable
    {
        PolicyFailure::check(preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:Z|[+-]\d\d:\d\d)$/D',$stamp)===1,'invalid_instant',409);
        $value=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP',$stamp);
        PolicyFailure::check($value && $value->format('Y-m-d\TH:i:sP')===str_replace('Z','+00:00',$stamp),'invalid_instant',409);
        return $value->setTimezone(new \DateTimeZone('UTC'));
    }

    private static function eligible(bool $valid): void
    {
        PolicyFailure::check($valid,'instruction_mismatch',409);
    }

    /** Owner inputs are instructions for this new request. They never
     * substitute for an observation, signed handover or published aggregate. */
    private static function instruction(string $id,array $r,array $to,array $p,array $c): array
    {
        $today=(new \DateTimeImmutable('now',new \DateTimeZone($c['zone'])))->format('Y-m-d');
        $count=$p['instructionCount']??0;
        $code=$p['instructionCode']??'';
        $date=$p['instructionDate']??'';
        $due=[];
        $when=null;
        if (isset($p['instructionAt'])) {
            $when=self::wallTime($p['instructionAt'],$c);
            self::eligible($when->getTimestamp()>time());
            $date=$when->format('Y-m-d');
            $due=self::instant($when);
        } elseif ($date!=='') self::eligible($id==='C106'?$date<=$today:$date>=$today);

        switch ($id) {
            case 'C008':
                self::eligible($to['category']===$r['method'] && $date===$r['day']);
                return ['service_code'=>$to['code'],'due_at'=>$due];
            case 'C019':
                self::eligible($date===$r['day']);
                return ['fault_code'=>$code,'due_at'=>$due];
            case 'C027':
                self::eligible($date>=$r['day']);
                return ['action_code'=>'pest_escalation','due_date'=>$date];
            case 'C051':
                self::eligible($r['severity']!=='safety_critical' || $p['instructionPriority']==='urgent');
                return ['defect_code'=>$code,'priority_code'=>$p['instructionPriority']];
            case 'C087':
            case 'C332':
                $stamp=self::observation($r['stamp']);
                self::eligible($stamp->getTimestamp()<=time() && $stamp<=self::observation($r['issued']));
                return [($id==='C087'?'condition_code':'defect_code')=>$r['rating'],'inspected_at'=>self::instant($stamp)];
            case 'C093':
                self::eligible($date===$r['day']);
                return ['checkout_at'=>$due,'pack_count'=>$count];
            case 'C095':
                self::eligible($r['sku']!=='' && $r['sku']===$to['sku'] && $r['day']===$to['day']);
                [$start]=self::slot($r['day'],$to['slot'],$c);
                self::eligible($start->getTimestamp()>time());
                return ['window_at'=>self::instant($start)];
            case 'C096':
                self::eligible($count<=$r['people'] && $date>=$r['start'] && $date<=$r['end']);
                return ['guest_count'=>$count,'visit_date'=>$date];
            case 'C097':
                self::eligible($date===$r['day'] && $date===$to['day'] && $count<=$to['remaining']);
                return ['linen_type'=>$to['sku'],'quantity'=>(string)$count,'due_at'=>$due,'unit'=>'ea'];
            case 'C106':
                $end=self::observation($r['end']);
                self::eligible($end->getTimestamp()<time() && $date>=$end->setTimezone(new \DateTimeZone($c['zone']))->format('Y-m-d'));
                return ['issue_date'=>$date];
            case 'C118':
                PolicyFailure::check($when!==null,'invalid_instant',409);
                [$start,$end]=self::slot($to['setup'],$to['slot'],$c);
                self::eligible($count===$to['amps'] && $when>=$start && $when<$end
                    && $r['pitch']===$to['pitch'] && $date===$to['setup'] && $r['day']===$to['day']
                    && $when<=self::clock($r['day'],$r['start_time'],$c));
                return ['power_qty'=>(string)$to['amps'],'unit'=>'A','arrival_at'=>$due];
            case 'C143':
                self::eligible($count<=$r['remaining'] && $r['species']!=='' && $to['species']===$r['species']);
                return ['quantity'=>(string)$count,'unit'=>'ea'];
            case 'C182':
                self::eligible($date>=$r['start'] && $date<$r['end']);
                return ['service_code'=>$to['style'],'window_at'=>$due];
            case 'C207':
                self::eligible($date>=$r['day']);
                return ['due_date'=>$date];
            case 'C211':
                self::eligible($date>=$r['day'] && $date<=$to['due'] && $date<=$r['lastDay']);
                return ['alteration_code'=>$to['service'],'due_at'=>$due];
            case 'C222':
                self::eligible($r['day']>=$today && $r['team']===$to['team']);
                return ['quantity'=>'1','unit'=>'ea'];
            case 'C320':
                $exceptions=json_decode($r['exceptions'],true,16);
                self::eligible(is_array($exceptions) && count($exceptions)===1 && ($exceptions[0]['status']??null)==='damaged'
                    && ($exceptions[0]['load_seq']??null)===$r['sequence']);
                return ['exception_code'=>'damaged'];
            case 'C338':
                self::eligible($date===$r['day'] && $count<=$to['free']);
                return ['bag_count'=>$count,'pickup_at'=>$due];
            case 'C103':
                // Only an explicitly approved shared_bunk to mixed_dorm mapping can release a total.
                PolicyFailure::check($r['beds']>=$p['minimumGroup'],'aggregate_suppressed',409);
                self::eligible($r['beds']===$count && $count<=$to['capacity'] && $r['day']>$today
                    && $r['day']===$to['day'] && $r['until']===$to['until']);
                return ['room_type'=>'mixed_dorm','bed_count'=>$r['beds'],'start_date'=>$r['day'],'end_date'=>$r['until']];
            case 'C341':
                PolicyFailure::check($r['portions']>=$p['minimumGroup'],'aggregate_suppressed',409);
                self::eligible($r['portions']===$count && $r['day']===$to['day'] && $r['start_time']===$to['sitting'] && $r['portions']<=$to['size']
                    && self::clock($r['day'],$r['start_time'],$c)->getTimestamp()>time());
                return ['portions_count'=>$r['portions']];
            case 'C351':
                return ['stems_count'=>$count,'due_date'=>$date];
            case 'C397':
                $pieces=json_decode($r['pieces'],true,16);
                self::eligible(is_array($pieces) && in_array($r['piece'],$pieces,true) && $date>=$r['day'] && $to['category']==='dry_clean');
                return ['service_code'=>$to['code'],'due_date'=>$date];
            case 'C400':
                $end=self::wallTime($p['instructionEnd'],$c);
                PolicyFailure::check($when!==null,'invalid_instant',409);
                self::eligible($date===$r['day'] && $date===$end->format('Y-m-d')
                    && $end->getTimestamp()-$when->getTimestamp()>=$r['duration_sec']
                    && $when>=self::clock($r['day'],$r['start_time'],$c));
                return ['instrument_type'=>$to['instrument'],'quantity'=>'1','start_at'=>$due,'end_at'=>self::instant($end),'unit'=>'ea'];
            case 'C416':
                PolicyFailure::check($r['guests']>=$p['minimumGroup'],'aggregate_suppressed',409);
                self::eligible($r['day']===$to['day'] && $r['guests']<=$to['capacity'] && $r['day']>=$today);
                return ['guest_count'=>$r['guests']];
        }
        throw new PolicyFailure('unknown_contract',422);
    }

    public function project(array $p,array $c,string $op,string $read): array
    {
        $id=$p['recipe'];
        $approval=self::consent($id,$p);
        PolicyFailure::check(isset($p['suite']['adapters'][$id]) && $p['delegate']===''
            && $p['confirmedSite']===$c['source_site'] && $p['confirmedSite']===$c['destination_site'],'suite_review_required');
        foreach (['source_install','destination_install'] as $key) {
            PolicyFailure::check(($this->owner)($c[$key],$p['actor'])===true,'guest_owner_required',403);
        }
        $fields=$p['selection']['fields'];
        $private=self::isPrivate($id);
        if ($private) {
            $c['grants'][]='private';
            $c+=['reviewer'=>$p['actor'],'release_actor'=>$p['actor'],'grant_purpose'=>$c['purpose'],'restricted_audit'=>true,
                'purpose_justified'=>$approval['confirmedPrivate'],'fields_previewed'=>$approval['confirmedPrivate']];
        }
        if (self::ledger($id)) {
            $c['grants'][]='ledger';
            $c['item_resolved']=$c['unit_resolved']=$c['duplicates_checked']=$c['period_open']=$approval['confirmedSupplemental'];
            $c['unit']='ea';
        }
        RoutePolicy::authorizeRead(RouteCatalogue::entry($id),$op,$c,$fields);
        $entry=$this->verifyContext($id,$read,$c,$fields);
        $from=$p['map']['source'];
        $to=$p['map']['destination'];
        $r=$this->snapshot($c['source_install'],static fn(PDO $db)=>SupplementalChoices::resolve($db,$id,$from,true));
        $target=$this->snapshot($c['destination_install'],static fn(PDO $db)=>SupplementalChoices::resolve($db,$id,$to,false));
        $values=self::instruction($id,$r,$target,$approval,$c);
        if (in_array($id,self::AGGREGATES,true)) $c['aggregates_safe']=true;
        $scope=array_intersect_key($c,array_flip(['purpose','source_install','destination_install','source_business','source_site']));
        $targetKey=self::PLANS[$id][3];
        $bindings=$facts=$local=[];
        $types=RouteCatalogue::types();
        foreach ($fields as $key) {
            $kind=$types[$key];
            if ($kind==='reference' && $key===$targetKey) {
                $bindings[$key]=['origin'=>'local','class'=>'item'];
                $local[$key]=['value'=>$to['id'],'authority'=>$c['destination_install'],'revision'=>$to['version']];
                $c['local_revisions'][$key]=$to['version'];
                continue;
            }
            if ($kind==='reference') {
                $subject=(string)($r[$key]??'');
                PolicyFailure::check($subject!=='','missing_mapping',409);
                $value=hash_hmac('sha256',MiningContract::canonical([$id,$scope,$key,$subject,$from['binding'],
                    $to['binding'],$p['revision'],$approval]),MiningContract::epoch());
                $c['alias_bindings'][$key]=compact('subject','value')+$scope+['active'=>true,'expires_at'=>$p['expiresAt']];
                $bindings[$key]=['origin'=>'source','class'=>'document'];
                if ($private) $bindings[$key]=['origin'=>'source','class'=>'alias','as_alias'=>true];
                $facts[$key]=$value;
                continue;
            }
            PolicyFailure::check(isset($values[$key]),'missing_field',409);
            $value=$values[$key];
            if ($kind==='code' || $kind==='unit') {
                PolicyFailure::check(is_string($value) && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,39}$/D',$value),'invalid_field',409);
            }
            $bindings[$key]=['origin'=>'source']+match($kind) {
                'code'=>['class'=>'service','values'=>[$value]],
                'integer'=>['class'=>in_array($id,self::AGGREGATES,true)?'aggregate':($private?'quantity':'count'),'min'=>1,'max'=>1000000],
                'decimal'=>['class'=>'quantity','unit'=>$values['unit'],'scale'=>0],
                'unit'=>['class'=>'unit','values'=>[$value]],
                'date'=>['class'=>'date'],'instant'=>['class'=>'instant'],
                default=>throw new PolicyFailure('unknown_field_type',422),
            };
            $facts[$key]=$value;
        }
        $compiled=FieldContract::fromDesign($entry,$types,$bindings,$fields);
        return RoutePolicy::project($compiled,$read,$c,$fields,$facts,$local)['source'];
    }
}
