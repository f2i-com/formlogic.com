<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use DateTimeZone;
use FormLogic\Services\Suites\SuiteFlags;
use PDO;

/** One owner, two installed calendars and one short-lived review. Never creates or offers a slot. */
final class VacancyInbox extends ReviewedReader
{
    public const PLANS=[
        'C183'=>['FL-132','Cancelled grooming appointment'],
        'C192'=>['FL-141','Clinic-approved open slot'],
        'C205'=>['FL-154','Cancelled artist session'],
        'C206'=>['FL-155','Voided fitting'],
        'C225'=>['FL-174','Cancelled class place'],
        'C307'=>['FL-004','Cancelled studio fitting'],
        'C350'=>['FL-081','Cancelled fitting'],
        'C384'=>['FL-138','Cohort with a withdrawal'],
        'C391'=>['FL-149','Released room occurrence'],
        'C392'=>['FL-151','Cancelled chair appointment'],
        'C399'=>['FL-162','Cancelled driving lesson'],
        'C407'=>['FL-174','Completed transfer from class'],
        'C412'=>['FL-183','Cancelled collection window'],
    ];

    private const PACKS=[
        'FL-132'=>['fl-132-pet-grooming-styles','app_settings','salon_name','8f752eb6d3028f83f521d8a35f8b214edba52a588473472f492b8a5118152731','1.0.0',2],
        'FL-141'=>['fl-141-allied-health-waitlist','settings','business_name','e6635ac4a89021b4b76b3dcc1a46a3387f31668ba44b80c861e258e2a44b8d09','1.0.0',2],
        'FL-154'=>['fl-154-tattoo-enquiries-deposits','app_settings','studio_name','4e3d38fe7d934e2fb8fe29f8d3bf2cfad08dcda3b773f355a3c65b9ad612a67c','1.0.0',2],
        'FL-155'=>['fl-155-wig-hairpiece-orders','settings','studio_name','66493ccbde011f1b72dd73388171c3aee6a3bb4bf5a7deed02b626cb3061b576','1.0.0',2],
        'FL-174'=>['fl-174-swimming-school-progression','settings','school_name','d129837ec15e853b49c65c0eddb80cfbf0095ae16701f313100d23e6d1f28263','1.0.0',2],
        'FL-004'=>['fl-004-costume-hire','settings','studio_name','31be24fcbed07a509e0ae343b97f381a0061b1fc7cf87168def3f586e898c4a5','1.0.0',2],
        'FL-081'=>['fl-081-clothing-alterations-orders','settings','studio_name','65f105716a8e36a3595bf0de2c49b9f9b44535dfe6538f55a5d5b3c8ca14113a','1.0.0',2],
        'FL-138'=>['fl-138-dog-training-progress','settings','school_name','8343e37fe0f385c3c993129abe1a3774636a3182f5a0049bc402412810b1caca','1.0.0',2],
        'FL-149'=>['fl-149-practice-room-bookings','app_settings','practice_name','9451584f09e087daeaafac39bbcda870d56c054da3c1ec550792b64c3ce651b5','1.1.0',3],
        'FL-151'=>['fl-151-barber-walk-in-queue','settings','shop_name','8f312bc56864d0e088763c0b03f7764822dfd8b262ecf8a4b7e0e0fcb036748f','1.1.1',3],
        'FL-162'=>['fl-162-driving-lesson-packages','settings','school_name','bf46842d4e82ec3682634b349a2edd46af4f060c73d689fc51a4f6eee404f119','1.0.0',2],
        'FL-183'=>['fl-183-food-pantry-parcels','settings','pantry_name','5bd18c88a22d22bf130d3dfd37f804308d9c8d8bb885e61aea6e5c25ec413dd8','1.0.0',2],
    ];

    public static function packs(): array
    {
        $out=['FL-245'=>PrivateLookup::PACKS['FL-245']];
        foreach (self::PACKS as $code=>[$slug,$settings,$site,$hash,$version,$schema]) {
            $family=$code==='FL-151'?'barber':$code;
            $out[$code]=compact('family','slug','settings','site','hash','version','schema')+['manifest'=>$slug];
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
        [$source,$label]=self::PLANS[$id];
        PolicyFailure::check($entry['source']===$source && $entry['destination']==='FL-245'
            && $entry['policies']===['private','vacancy'] && $entry['mode']==='Restricted');
        return ['source'=>self::packs()[$source]['family'],'destination'=>'FL-245','provides'=>$entry['source_hint'],
            'consumes'=>$entry['destination_hint'],'key'=>'id','targetKey'=>'service','fields'=>$entry['fields'],
            'targetFields'=>['service'],'confirmSite'=>true,'ownerOnly'=>true,'desk'=>true,'title'=>$label.' review',
            'sourceLabel'=>$label,'destinationLabel'=>'Matching waitlist service',
            'effect'=>'Review one confirmed free window for up to five minutes. No contact, offer, hold or booking.',
            'actions'=>['propose','accept','reject'],'events'=>['request.review']];
    }

    public static function consent(string $id,array $in): array
    {
        PolicyFailure::check(self::supports($id) && ($in['confirmedPrivate']??null)===true
            && ($in['confirmedVacancy']??null)===true && ($in['confirmedWindow']??null)===true,'consent_required',422);
        PolicyFailure::check(is_string($in['evidenceRef']??null)
            && preg_match('~^[A-Za-z0-9][A-Za-z0-9_./-]{0,63}$~D',$in['evidenceRef']),'evidence_required',422);
        $now=time();
        PolicyFailure::check(is_int($in['expiresAt']??null) && $in['expiresAt']>$now && $in['expiresAt']<=$now+300
            && in_array($in['zone']??null,DateTimeZone::listIdentifiers(),true),'expiry_and_zone_required',422);
        PolicyFailure::check(is_string($in['calendarDate']??null)
            && preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D',$in['calendarDate'],$day)
            && checkdate((int)$day[2],(int)$day[3],(int)$day[1])
            && is_string($in['calendarStart']??null) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D',$in['calendarStart'])
            && is_int($in['durationMinutes']??null) && $in['durationMinutes']>=10 && $in['durationMinutes']<=480,
            'invalid_window',422);
        PolicyFailure::check(is_int($in['capacityCount']??null) && $in['capacityCount']>=1 && $in['capacityCount']<=1000
            && ($in['capacityCount']===1 || in_array($id,['C225','C407'],true)),'capacity_unavailable',409);
        return array_intersect_key($in,array_flip(['confirmedPrivate','confirmedVacancy','confirmedWindow','calendarDate',
            'calendarStart','durationMinutes','capacityCount','evidenceRef']));
    }

    public function project(array $p,array $c,string $op,string $read): array
    {
        $id=$p['recipe'];
        self::consent($id,$p);
        PolicyFailure::check(isset($p['suite']['adapters'][$id]) && $p['delegate']===''
            && $p['confirmedSite']===$c['source_site'] && $p['confirmedSite']===$c['destination_site'],'suite_review_required');
        $from=$p['map']['source'];
        $to=$p['map']['destination'];
        PolicyFailure::check($from['day']===$p['calendarDate'] && $from['start']===$p['calendarStart']
            && ($from['minutes']??$p['durationMinutes'])===$p['durationMinutes']
            && $to['minutes']===$p['durationMinutes'],'stale_release',409);
        $c+=['reviewer'=>$p['actor'],'release_actor'=>$p['actor'],'grant_purpose'=>$c['purpose'],'restricted_audit'=>true,
            'purpose_justified'=>$p['confirmedPrivate'],'fields_previewed'=>$p['confirmedPrivate'],
            'calendar_current'=>$p['confirmedWindow'],'confirmed_free'=>$p['confirmedVacancy'],
            'free_capacity'=>$p['capacityCount'],'capacity_expires_at'=>$p['expiresAt'],'approved_code'=>$to['code']];
        $c['grants']=array_merge($c['grants'],['private','vacancy']);
        $fields=$p['selection']['fields'];
        RoutePolicy::authorizeRead(RouteCatalogue::entry($id),$op,$c,$fields);
        $raw=$this->snapshot($c['source_install'],static function(PDO $db) use ($id,$from,$p) {
            if ($id==='C391') {
                $settings=self::one($db,'SELECT timezone FROM app_settings WHERE setup_completed=1',[]);
                PolicyFailure::check($settings['timezone']===$p['zone'],'invalid_window',409);
            }
            return VacancyChoices::resolve($db,$id,$from);
        });
        $c['record']=$c['mapped_record']=$raw['record']??$raw['id'];
        $c['version']=$c['mapped_version']=$raw['recordVersion']??$raw['version'];
        $c['local']['service']=['authority'=>$c['destination_install'],'value'=>$to['id'],'revision'=>$to['version']];
        $c['local_revisions']=['service'=>$to['version'],'service_code'=>$to['version']];
        $c['calendar_release']=['route'=>$id,'source'=>$c['source_install'],'destination'=>$c['destination_install'],
            'record'=>$c['record'],'version'=>$c['version'],'subject'=>$raw['subject'],'day'=>$p['calendarDate'],
            'start'=>$p['calendarStart'],'minutes'=>$p['durationMinutes'],'zone'=>$p['zone'],'service'=>$to['id'],
            'revision'=>$to['version'],'capacity'=>$p['capacityCount'],'expires_at'=>$p['expiresAt']];
        if (in_array($id,['C225','C407'],true)) $c['occurrence']=$raw['day'];
        if ($id==='C391') {
            $c['occurrence']=$raw['id'];
            $c['occurrence_version']=$raw['version'];
        }
        // Aliases expire with this exact release. A different site, service, grant or window gets a new alias.
        $scope=array_intersect_key($c,array_flip(['purpose','source_install','destination_install','source_business','source_site']));
        foreach ($fields as $key) {
            if (!str_ends_with($key,'_ref') || ($id==='C192' && $key==='resource_ref')) continue;
            $subject=$id==='C192'?$raw['id']:$raw['subject'];
            $value=hash_hmac('sha256',MiningContract::canonical([$scope,$p['revision'],$c['calendar_release'],$from['binding'],
                $key,$subject,$p['evidenceRef']]),MiningContract::epoch());
            $c['alias_bindings'][$key]=compact('subject','value')+$scope+['active'=>true,'expires_at'=>$p['expiresAt']];
        }
        if ($id==='C192') {
            $c['clinic_release']=$p['confirmedVacancy'];
            $c['mapped_subject']=$raw['subject'];
            $c['local']['resource_ref']=$c['local']['service'];
            $c['local_revisions']['resource_ref']=$to['version'];
            return (new ServiceProposalReader($this->native))->read($id,$read,$c,$fields);
        }
        return (new VacancyReader($this->native))->read($id,$read,$c,$fields);
    }
}
