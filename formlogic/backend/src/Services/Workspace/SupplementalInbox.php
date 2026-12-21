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
        'FL-034'=>['fl-034-furniture-delivery-assembly','app_settings','business_name','fa71fb1821f4f86f564558cfe7b3098596ac9ab366035a67a2d114e825f1731c'],
        'FL-060'=>['fl-060-property-styling-staging','settings','studio_name','7daee7d7739674103060e6676e57ca7dcb78f2502c53cf0c476d8f9a30994247'],
        'FL-067'=>['fl-067-group-retreat-planner','app_settings','default_venue_name','8810f95a1b66621db3e4432ce631dc8024bdcfee505b55a59467dd223b261c02'],
        'FL-078'=>['fl-078-restaurant-set-menu-preorders','settings','venue_name','ab02b07a5a50f1c6f81a27a4490757c025040538aec286e044026ce58f07a066'],
        'FL-079'=>['fl-079-food-truck-pitch-prep','settings','business_name','d37a9f9a7c76a9d64a7e98a6c2c56b3eadffd28850754cd6b584664086de3358'],
        'FL-192'=>['fl-192-festival-stallholders','app_settings','organisation_name','54accbd2f785409f9f8dfdcc168bb83042c56d875191fbcb2bc606406b3efe5e'],
        'FL-004'=>['fl-004-costume-hire','settings','studio_name','31be24fcbed07a509e0ae343b97f381a0061b1fc7cf87168def3f586e898c4a5'],
        'FL-010'=>['fl-010-musical-instrument-rental','settings','shop_name','b5d681c099fce77583c7cf46cd67ae8c944e6fc088927d4efe82d8ca214f9889'],
        'FL-014'=>['fl-014-pest-control-visits','settings','business_name','991e3ec568e448da7f907627b7e172132d04dcc9d303e1a0fb4295ae4482e675'],
        'FL-028'=>['fl-028-construction-handover','settings','business_name','cfb4f0b46f3ce4b828f15bc4cc1cb8f7c435d5680ecf849486c2954e12d721ba'],
        'FL-031'=>['fl-031-removalist-quotes','settings','business_name','b9756239588b44fef73df348ba43e445a10c8addd5218bb16c0bfe5f9757be3f'],
        'FL-040'=>['fl-040-freight-damage-claims','settings','company_name','99a088c86e71e49b9703e03601c24f7e80f4efaafe930f118e02a508c2a3eb19'],
        'FL-052'=>['fl-052-strata-requests-committee','settings','scheme_name','2845ece90effad6687298e1352d45d6d34a86a709e280f7847092a387187be1a'],
        'FL-053'=>['fl-053-rental-property-inspections','settings','agency_name','1b5c61fd2c91ba105bb92b79f17dcb04d4e8e1528df7c2abd3e4d5ceac28c5ee'],
        'FL-058'=>['fl-058-holiday-home-owner-statements','app_settings','agency_name','4305474bfab279b46c444dbcc2b86f7954c5cc7a0b9484dd71af0e8a2d158855'],
        'FL-061'=>['fl-061-caravan-park-reservations','settings','park_name','bade40cb6ff715f6b9f75d6121db478902d0d16cc1583ad0d4708cc908522334'],
        'FL-062'=>['fl-062-hostel-bed-allocation','settings','property_name','a6eb45d51621ac6017e11a0477ff11ffc3b6eb9e2ce40c6440298295912a6d09'],
        'FL-065'=>['fl-065-holiday-house-linen-exchange','settings','business_name','679d2100a903871fc14d3b8a74a3545d3b9c9f443ed2d9df3a88a2c655b0007e'],
        'FL-068'=>['fl-068-hotel-lost-property','settings','hotel_name','727affde940b5b2ab778b409a9aa940f4978e36c8e793514d2acd263e9af9e7e'],
        'FL-069'=>['fl-069-visitor-centre-referrals','settings','centre_name','badce58e70fb52c3d6bcaf2d352657fa9f6deeb06332e3b4a9a2cbdf60026f4a'],
        'FL-070'=>['fl-070-luggage-storage-tickets','settings','business_name','398cc9959714ce1b02d566be462b0b6145c9323c5cf9b778da0ca00ba2e418d6'],
        'FL-081'=>['fl-081-clothing-alterations-orders','settings','studio_name','65f105716a8e36a3595bf0de2c49b9f9b44535dfe6538f55a5d5b3c8ca14113a'],
        'FL-082'=>['fl-082-laundry-dry-cleaning','app_settings','shop_name','6c5669d74cca8db45201e05fb87c2a87c9a723b3ea4066b2bbe31648f303ac37'],
        'FL-083'=>['fl-083-florist-orders-deliveries','settings','shop_name','ff1547cf89fe01decc7cd4ee64eff1e2a25826c6a32b7d94429aabdec1d1f557'],
        'FL-097'=>['fl-097-machine-maintenance-spares','settings','plant_name','c7c2afaa3e75d50924abd1dc8c6593b2e53dea3510c29b61fad24749a591b000'],
        'FL-101'=>['fl-101-plant-nursery-propagation','settings','nursery_name','9f3d6c68c140f4804231af592b127e3c28294ebd3b414069630c16db88092cf4'],
        'FL-106'=>['fl-106-cut-flower-farm-orders','app_settings','packhouse_name','7ab53def839a13db1eec16c76fce11acbf31bc27074eecaf5ba83b54ae293e4e'],
        'FL-129'=>['fl-129-habitat-restoration-monitoring','app_settings','organisation_name','a2ed600312c58b22f0ce1c490cc5926caaa352616e119c99261ce6de24bfe935'],
        'FL-131'=>['fl-131-pet-boarding-kennel','settings','facility_name','8f3768a7646de001b199a694d31e4b38ec7c8cd5671432e021988523dd0a0759'],
        'FL-132'=>['fl-132-pet-grooming-styles','app_settings','salon_name','8f752eb6d3028f83f521d8a35f8b214edba52a588473472f492b8a5118152731'],
        'FL-156'=>['fl-156-personal-styling-wardrobe','settings','studio_name','011cdab14163f3edcb62206f50e95ce221d13cefac02e52920c13a3bb6e37778'],
        'FL-159'=>['fl-159-fashion-sample-loans','app_settings','showroom_name','ff9ca7af6e5b512f2710eb4b1c94d60023c669557c55df05e29a898712bebfce'],
        'FL-160'=>['fl-160-made-to-measure-suits','app_settings','atelier_name','158321ddc28a9aac12d6f258d8f2afbca1e96323e0ba536624d39fe1fd5e5be9'],
        'FL-163'=>['fl-163-music-recital-planner','settings','studio_name','b57bf68a4c6251ae14bc73162f4cc702cd8c1382843ba68c3573dc355657474f'],
        'FL-171'=>['fl-171-sports-team-fixtures','settings','club_name','05a76da1f374fb692573cd414b0205d622ea298dcc426584a1923c40b62197e7'],
        'FL-180'=>['fl-180-sports-equipment-issue','settings','club_name','02beec096c8e7f1354aff9f950d5f4ddab940143a3b7a6139e450a98fdd577e7'],
        'FL-188'=>['fl-188-community-hall-bookings','settings','hall_name','0c32be84c512d7d6e354b44bd438ed6cb22ebe46b0e844b5628816627d794c8c'],
        'FL-191'=>['fl-191-wedding-seating-guests','settings','venue_name','eade61808505ba489f414b692c423c5b07abaa99a22a6dd5fa88cc16d11c2d2f'],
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
            $upgraded=$code==='FL-188';
            $manifest=$code==='FL-191'?null:$slug;
            $out[$code]=compact('family','slug','settings','site','hash','manifest')+[
                'version'=>$upgraded?'1.1.0':'1.0.0','schema'=>$upgraded?3:2];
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
