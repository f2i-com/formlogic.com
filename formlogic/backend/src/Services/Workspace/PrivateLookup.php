<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use FormLogic\Services\NativeAppService;
use FormLogic\Services\Suites\SuiteFlags;

/** An owner can release a single projection to a named receiving installation.
 * Only codes enter the picker. Aliases cannot be reused across approvals.
 */
final class PrivateLookup
{
    public const ROUTES=[
        'C091'=>['Inspection and listing','Staging property','property_ref',
            'Share the next selected inspection time with the matched campaign. Addresses and visitor records stay private.'],
        'C370'=>['Shift','Camp swing','swing_ref',
            'Share one shift window within an existing swing. No crew, supervisor or handover details.'],
        'C386'=>['Available device','Local asset','asset_ref',
            'Verify one equipment match. Neither the serial number nor the model is shared. No custody changes.'],
        'C401'=>['Active requirement','Open course','course_ref',
            'Match one skill and role to a course. No learner, enrolment or eligibility information.'],
        'C186'=>['Last scheduled stop','Available service','service',
            'Check travel, water and time after the final stop. No household details, holds or offers.'],
        'C208'=>['Released appointment','Matching service','service',
            'Check a cancelled time on an otherwise clear calendar day. No voucher or contact details, holds or offers.'],
    ];

    public const PACKS=[
        'FL-056'=>['family'=>'FL-056','slug'=>'fl-056-open-home-follow-up','manifest'=>'fl-056-open-home-follow-up',
            'schema'=>ReviewedApps::SCHEMA['FL-056'],'version'=>ReviewedApps::VERSION['FL-056'],'hash'=>ReviewedApps::HASH['FL-056'],'settings'=>'settings','site'=>'agency_name'],
        'FL-060'=>['family'=>'FL-060','slug'=>'fl-060-property-styling-staging','manifest'=>'fl-060-property-styling-staging',
            'schema'=>ReviewedApps::SCHEMA['FL-060'],'version'=>ReviewedApps::VERSION['FL-060'],'hash'=>ReviewedApps::HASH['FL-060'],'settings'=>'settings','site'=>'studio_name'],
        'FL-111'=>['family'=>'FL-111','slug'=>'fl-111-mine-shift-handover','manifest'=>'fl-111-mine-shift-handover',
            'schema'=>ReviewedApps::SCHEMA['FL-111'],'version'=>ReviewedApps::VERSION['FL-111'],'hash'=>ReviewedApps::HASH['FL-111'],'settings'=>'settings','site'=>'site_name'],
        'FL-118'=>['family'=>'FL-118','slug'=>'fl-118-remote-work-camp-rooms','manifest'=>'fl-118-remote-work-camp-rooms',
            'schema'=>ReviewedApps::SCHEMA['FL-118'],'version'=>ReviewedApps::VERSION['FL-118'],'hash'=>ReviewedApps::HASH['FL-118'],'settings'=>'settings','site'=>'camp_name'],
        'FL-142'=>['family'=>'FL-142','slug'=>'fl-142-mobility-equipment-loans','manifest'=>'fl-142-mobility-equipment-loans',
            'schema'=>ReviewedApps::SCHEMA['FL-142'],'version'=>ReviewedApps::VERSION['FL-142'],'hash'=>ReviewedApps::HASH['FL-142'],'settings'=>'settings','site'=>'service_name'],
        'FL-164'=>['family'=>'FL-164','slug'=>'fl-164-workplace-competency-matrix','manifest'=>'fl-164-workplace-competency-matrix',
            'schema'=>ReviewedApps::SCHEMA['FL-164'],'version'=>ReviewedApps::VERSION['FL-164'],'hash'=>ReviewedApps::HASH['FL-164'],'settings'=>'settings','site'=>'organisation_name'],
        'FL-169'=>['family'=>'FL-169','slug'=>'fl-169-short-course-waitlists','manifest'=>'fl-169-short-course-waitlists',
            'schema'=>ReviewedApps::SCHEMA['FL-169'],'version'=>ReviewedApps::VERSION['FL-169'],'hash'=>ReviewedApps::HASH['FL-169'],'settings'=>'settings','site'=>'provider_name'],
        'FL-135'=>['family'=>'FL-135','slug'=>'fl-135-mobile-dog-wash-routes','manifest'=>'fl-135-mobile-dog-wash-routes',
            'schema'=>ReviewedApps::SCHEMA['FL-135'],'version'=>ReviewedApps::VERSION['FL-135'],'hash'=>ReviewedApps::HASH['FL-135'],'settings'=>'settings','site'=>'business_name'],
        'FL-245'=>['family'=>'FL-245','slug'=>'fl-245-appointment-cancellation-waitlist','manifest'=>'fl-245-appointment-cancellation-waitlist',
            'schema'=>ReviewedApps::SCHEMA['FL-245'],'version'=>ReviewedApps::VERSION['FL-245'],'hash'=>ReviewedApps::HASH['FL-245'],'settings'=>'settings','site'=>'business_name'],
        'FL-157'=>['family'=>'FL-157','slug'=>'fl-157-spa-packages-vouchers','manifest'=>'fl-157-spa-packages-vouchers',
            'schema'=>ReviewedApps::SCHEMA['FL-157'],'version'=>ReviewedApps::VERSION['FL-157'],'hash'=>ReviewedApps::HASH['FL-157'],'settings'=>'settings','site'=>'spa_name'],
    ];

    public static function available(): bool
    {
        return SuiteFlags::privateLookups();
    }

    public static function recipes(): array
    {
        if (!self::available()) return [];
        $out=[];
        foreach (self::ROUTES as $id=>[$left,$right,$target,$effect]) {
            $d=RouteCatalogue::entry($id);
            PolicyFailure::check($d['mode']==='Lookup' && $d['policies']===match($id) {
                'C386'=>['private','ledger','read-only'],
                'C186','C208'=>['private','vacancy','read-only'],
                default=>['private','read-only'],
            });
            $out[$id]=['source'=>$d['source'],'destination'=>$id==='C386'?'register':$d['destination'],
                'provides'=>$d['source_hint'],'consumes'=>$d['destination_hint'],
                'title'=>$d['purpose'],'sourceLabel'=>$left,'destinationLabel'=>$right,'effect'=>$effect,
                'fields'=>$id==='C386'?['device_ref']:$d['fields'],'targetFields'=>[$target],
                'key'=>'id','targetKey'=>'id','ownerOnly'=>true,'confirmSite'=>true,'factoryLookup'=>true,
                'lookup'=>true,'actions'=>[],'events'=>[]];
        }
        return $out;
    }

    public static function consent(string $id,array $input): array
    {
        PolicyFailure::check(self::available() && isset(self::ROUTES[$id]) && ($input['confirmedPrivate']??false)===true,
            'private_confirmation_required',422);
        $ref=$input['evidenceRef']??null;
        PolicyFailure::check(is_string($ref) && preg_match('~^[A-Za-z0-9][A-Za-z0-9_./-]{0,63}$~D',$ref)===1,'evidence_required',422);
        PolicyFailure::check(in_array($input['zone']??null,\DateTimeZone::listIdentifiers(),true),'invalid_zone',422);
        $approval=['confirmedPrivate'=>true,'evidenceRef'=>$ref,'zone'=>$input['zone']];
        if ($id==='C386') {
            PolicyFailure::check(($input['checkPeriodConfirmed']??false)===true,'period_confirmation_required',422);
            $approval['checkPeriodConfirmed']=true;
        }
        if (in_array($id,['C186','C208'],true)) {
            PolicyFailure::check(($input['confirmedWindow']??false)===true && is_int($input['expiresAt']??null)
                && $input['expiresAt']>time() && $input['expiresAt']<=time()+300,'window_confirmation_required',422);
            $approval['confirmedWindow']=true;
            if ($id==='C186') {
                foreach (['travelMinutes','requiredLitres'] as $key) {
                    PolicyFailure::check(is_int($input[$key]??null) && $input[$key]>0 && $input[$key]<=1440,'route_window_required',422);
                    $approval[$key]=$input[$key];
                }
                PolicyFailure::check(is_string($input['availableUntil']??null)
                    && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$input['availableUntil']),'route_window_required',422);
                $approval['availableUntil']=$input['availableUntil'];
            }
        }
        return $approval;
    }

    public static function query(string $id,bool $source): string
    {
        if (!$source) return match($id) {
            'C091'=>"SELECT id,version,property_code code FROM properties WHERE status IN ('reserved','installed') AND is_demo=0",
            'C370'=>"SELECT id,version,swing_code code FROM swings WHERE status IN ('planned','active') AND is_demo=0",
            'C386'=>"SELECT a.id,a.version,a.asset_code code,a.unit FROM assets a JOIN locations l ON l.id=a.location_id
                WHERE a.status='active' AND l.status='active' AND a.quantity=1 AND a.serial_number<>''
                AND a.is_internal=0 AND l.is_internal=0 AND a.is_demo=0 AND l.is_demo=0",
            'C401'=>"SELECT id,version,course_code code FROM courses WHERE status='open' AND is_demo=0",
            'C186','C208'=>"SELECT id,version,service_code code,duration_minutes minutes FROM services
                WHERE status='active' AND is_demo=0 AND duration_minutes BETWEEN 10 AND 480",
        };
        return match($id) {
            'C091'=>"SELECT i.id,l.version,l.id listing,i.version inspectionVersion,
                l.listing_code||' / '||i.inspection_date||' '||i.start_time code FROM listings l
                JOIN inspections i ON i.listing_id=l.id WHERE l.status='active' AND i.status='scheduled'
                AND i.is_demo=0 AND l.is_demo=0",
            'C370'=>"SELECT id,version,shift_code||' / '||shift_date code FROM shifts
                WHERE status IN ('open','handed_over','acknowledged') AND is_demo=0",
            'C386'=>"SELECT id,version,asset_tag code FROM devices WHERE is_demo=0 AND status='available'
                AND condition_grade IN ('excellent','good','fair')",
            'C401'=>"SELECT q.id,q.version,q.role_id,q.skill_id,r.role_code||' / '||s.skill_code code
                FROM requirements q JOIN roles r ON r.id=q.role_id JOIN skills s ON s.id=q.skill_id
                WHERE r.status='active' AND s.status='active' AND q.status='active'
                AND q.is_demo=0 AND s.is_demo=0 AND r.is_demo=0",
            'C208'=>"SELECT b.id,b.version,b.booking_date||' '||b.start_time||' / '||b.duration_minutes||' min' code,
                b.booking_date day,b.start_time starts,b.duration_minutes minutes FROM bookings b
                WHERE b.status='cancelled' AND b.is_demo=0 AND NOT EXISTS (SELECT 1 FROM bookings x
                    WHERE x.booking_date=b.booking_date AND x.status IN ('reserved','redeemed'))",
            'C186'=>"SELECT b.id,b.version,b.route_date||' / '||v.van_code||' / '||s.stop_code code,
                v.id subject,b.route_date day,s.version stopVersion,v.version vanVersion,
                (SELECT MAX(t.arrival_start_min+t.access_delay_minutes+COALESCE(
                  (SELECT SUM(x.duration_minutes) FROM bookings x WHERE x.stop_id=t.id AND x.status<>'cancelled'),0))
                 FROM stops t WHERE t.van_id=v.id AND t.route_date=b.route_date AND t.status<>'cancelled') finish
                FROM bookings b JOIN vans v ON v.id=b.van_id JOIN stops s ON s.id=b.stop_id
                  AND s.van_id=v.id AND s.route_date=b.route_date
                WHERE b.status='scheduled' AND s.status='scheduled' AND v.status='active'
                AND b.is_demo=0 AND s.is_demo=0 AND v.is_demo=0
                AND b.id=(SELECT MIN(x.id) FROM bookings x WHERE x.stop_id=s.id AND x.status='scheduled' AND x.is_demo=0)
                AND NOT EXISTS (SELECT 1 FROM stops x WHERE x.van_id=v.id AND x.route_date=b.route_date
                    AND x.status<>'cancelled' AND x.id<>s.id AND x.arrival_start_min>=s.arrival_start_min)",
        };
    }

    public static function read(NativeAppService $native,array $p,array $c): array
    {
        $id=$p['recipe'];
        $from=$p['map']['source'];
        $to=$p['map']['destination'];
        $consent=self::consent($id,$p);
        PolicyFailure::check(isset($p['suite']['adapters'][$id]) && $p['delegate']===''
            && $p['confirmedSite']===$c['source_site'] && $p['confirmedSite']===$c['destination_site'],'suite_review_required');
        $c['grants'][]='private';
        $c+=['reviewer'=>$p['actor'],'release_actor'=>$p['actor'],'purpose_justified'=>true,'fields_previewed'=>true,
            'restricted_audit'=>true,'release_confirmed'=>$consent['confirmedPrivate'],'grant_purpose'=>'lookup-'.$id,
            'purpose'=>'lookup-'.$id,'requesting_install'=>$c['destination_install'],'single_site'=>true];
        $c['record']=$from['listing']??$from['id'];
        $binding=array_intersect_key($c,array_flip(['route','source_install','destination_install','source_site',
            'source_business','record','version','reviewer','purpose','release_actor','expires_at']))+
            ['revision'=>$p['revision'],'target'=>$to['id'],'target_version'=>$to['version'],'approved'=>true];
        if ($id==='C091') {
            $binding+=['related'=>$from['id'],'related_version'=>$from['inspectionVersion']];
            $c['local']['property_ref']=['authority'=>$c['destination_install'],'revision'=>$to['version'],'value'=>$to['id']];
            $c['local_revisions']['property_ref']=$to['version'];
        }
        if ($id==='C386') {
            $c['grants'][]='ledger';
            $c['unit']=$to['unit'];
            $c+=['unit_resolved'=>true,'item_resolved'=>true,'duplicates_checked'=>true,'period_open'=>$consent['checkPeriodConfirmed']];
        }
        $c['binding']=$binding;
        $subjects=match($id) {
            'C091'=>['listing_ref'=>$from['listing']],
            'C370'=>['site_ref'=>$c['source_site'],'shift_ref'=>$from['id']],
            'C386'=>['device_ref'=>$from['id']],
            'C401'=>['role_ref'=>$from['role_id'],'skill_ref'=>$from['skill_id']],
            'C186'=>['route_ref'=>$from['subject']],
            'C208'=>[],
        };
        foreach ($subjects as $field=>$subject) {
            $c['alias_bindings'][$field]=['active'=>true,'subject'=>$subject,'value'=>hash_hmac('sha256',
                MiningContract::canonical([$binding,$field,$subject,$consent['evidenceRef']]),$c['reference_key'])]
                +array_intersect_key($c,array_flip(['purpose','source_install','destination_install','source_business','source_site','expires_at']));
        }
        if (isset($consent['confirmedWindow'])) {
            $c['grants'][]='vacancy';
            $c+=['confirmed_free'=>true,'calendar_current'=>true,'capacity_expires_at'=>$p['expiresAt'],'free_capacity'=>1];
            $c['local_revisions']=['service'=>$to['version'],'service_code'=>$to['version']];
            $c['local']['service']=['authority'=>$c['destination_install'],'revision'=>$to['version'],'value'=>$to['id']];
            $c['approved_code']=$to['code'];
            $release=['route'=>$id,'source'=>$c['source_install'],'destination'=>$c['destination_install'],
                'record'=>$from['id'],'version'=>$from['version'],'subject'=>$from['subject']??$from['id'],
                'day'=>$from['day'],'zone'=>$c['zone'],'capacity'=>1,'minutes'=>$to['minutes'],
                'service'=>$to['id'],'revision'=>$to['version'],'expires_at'=>$p['expiresAt']];
            if ($id==='C186') {
                [$hours,$minutes]=array_map('intval',explode(':',$consent['availableUntil']));
                $start=$from['finish']+$consent['travelMinutes'];
                $release+=['travel_minutes'=>$consent['travelMinutes'],'required_litres'=>$consent['requiredLitres'],
                    'available_until'=>$hours*60+$minutes,'start'=>sprintf('%02d:%02d',intdiv($start,60),$start%60)];
            } else $release['start']=$from['starts'];
            $c['calendar_release']=$release;
            $fields=(new VacancyReader($native))->read($id,'lookup',$c,$c['permitted_fields']);
            $digest=hash_hmac('sha256',MiningContract::canonical([$binding,$release,$fields]),$c['reference_key']);
            PolicyFailure::check(!isset($c['expected_digest']) || hash_equals($c['expected_digest'],$digest),'stale_preview',409);
        } else {
            $projection=(new ScopedLookupReader($native))->read($id,'lookup',$c,$c['permitted_fields']);
            $fields=$projection['fields'];
            $digest=$projection['digest'];
        }
        return ['source'=>$fields,'digest'=>$digest,'sourceVersion'=>$c['version']];
    }
}
