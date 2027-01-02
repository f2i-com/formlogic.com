<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/** One selected service, allocation or interval. The receiver initiates every read. */
final class CalendarLookup
{
    public const PACKS = [
        'workshop'=>['fl-046-caravan-service-accessories',ReviewedApps::VERSION['FL-046'],ReviewedApps::SCHEMA['FL-046'],ReviewedApps::HASH['FL-046'],'business_name'],
        'returns'=>['fl-247-customer-warranty-returns',ReviewedApps::VERSION['FL-247'],ReviewedApps::SCHEMA['FL-247'],ReviewedApps::HASH['FL-247'],'business_name'],
        'tour'=>['fl-063-guided-tour-departures',ReviewedApps::VERSION['FL-063'],ReviewedApps::SCHEMA['FL-063'],ReviewedApps::HASH['FL-063'],'business_name'],
        'sailings'=>['fl-066-charter-boat-seat-sales',ReviewedApps::VERSION['FL-066'],ReviewedApps::SCHEMA['FL-066'],ReviewedApps::HASH['FL-066'],'operator_name'],
        'pest'=>['fl-014-pest-control-visits',ReviewedApps::VERSION['FL-014'],ReviewedApps::SCHEMA['FL-014'],ReviewedApps::HASH['FL-014'],'business_name'],
        'renewals'=>['fl-246-service-contract-renewals',ReviewedApps::VERSION['FL-246'],ReviewedApps::SCHEMA['FL-246'],ReviewedApps::HASH['FL-246'],'organisation_name'],
        'barber'=>['fl-151-barber-walk-in-queue',ReviewedApps::VERSION['FL-151'],ReviewedApps::SCHEMA['FL-151'],ReviewedApps::HASH['FL-151'],'shop_name'],
        'beauty'=>['fl-158-beauty-chair-rentals',ReviewedApps::VERSION['FL-158'],ReviewedApps::SCHEMA['FL-158'],ReviewedApps::HASH['FL-158'],'studio_name'],
        'hall'=>['fl-188-community-hall-bookings',ReviewedApps::VERSION['FL-188'],ReviewedApps::SCHEMA['FL-188'],ReviewedApps::HASH['FL-188'],'hall_name'],
        'conference'=>['fl-195-conference-programme',ReviewedApps::VERSION['FL-195'],ReviewedApps::SCHEMA['FL-195'],ReviewedApps::HASH['FL-195'],'venue_name'],
    ];

    private const LINKS = [
        'C078'=>['workshop','returns','FL-046','FL-247','installations','items','original_sku','sku',
            ['component_ref','installed_date'],
            'Check a fitted item with matching SKU, serial and warranty expiry. This gives installation context only. A return still needs inspection.'],
        'C098'=>['tour','travel','FL-063','FL-064','bookings','services','booking_ref','supplier_ref',
            ['booking_ref','departure_ref','start_at','status'],
            'Check a confirmed tour against the exact supplier reference on the selected itinerary. No traveller details are shared.'],
        'C101'=>['sailings','travel','FL-066','FL-064','sailings','services','sailing_code','supplier_ref',
            ['sailing_ref','departure_at','arrival_at','status'],
            'Check a same-day return sailing on the selected itinerary. Arrival means scheduled return to the marina. This grants no boarding rights.'],
        'C028'=>['pest','renewals','FL-014','FL-246','visits','agreements','external_ref_id','agreement_code',
            ['site_ref','service_code','next_date'],
            'Check the next scheduled routine visit during an active agreement. The service site must carry the exact agreement code.'],
        'C184'=>['riding','boarding','FL-133','FL-136','allocations','horses','horse_code','horse_code',
            ['horse_ref','lesson_ref','start_at','end_at'],
            'Check one assigned lesson on this horse. Riders, contacts, tack and fees stay private.'],
        'C202'=>['barber','beauty','FL-151','FL-158','sessions','blocks','chair_code','space_code',
            ['chair_ref','start_at','end_at'],
            'Check completed chair use within a matching rental block. No client, barber, payment or service information is shared.'],
        'C209'=>['beauty','barber','FL-158','FL-151','blocks','chairs','space_code','chair_code',
            ['chair_ref','start_at','end_at','availability_code'],
            'Check one released chair block. A competing rental or appointment blocks the lookup. This cannot reserve a chair.'],
        'C415'=>['hall','conference','FL-188','FL-195','closures','rooms','space_code','room_code',
            ['room_ref','start_at','end_at'],
            'Read an active room closure on conference dates. No closure reason, door code or guest list is shared.'],
    ];

    public static function supports(string $id): bool
    {
        return isset(self::LINKS[$id]);
    }

    public static function recipes(): array
    {
        $all=[];
        foreach (self::LINKS as $id=>[$from,$to,$a,$b,$table,$target,$key,$local,$fields,$effect]) {
            $row=RouteCatalogue::entry($id);
            PolicyFailure::check($row['source']===$a && $row['destination']===$b && $row['source_hint']===$table
                && $row['destination_hint']===$target && $row['policies']===['read-only']
                && $row['mode']==='Lookup' && !array_diff($fields,$row['fields']));
            $all[$id]=['source'=>$from,'destination'=>$to,'provides'=>$table,'consumes'=>$target,
                'key'=>$key,'targetKey'=>$local,'fields'=>$fields,'targetFields'=>[$local],'confirmSite'=>true,
                'ownerOnly'=>true,'calendar'=>$id!=='C078','lookup'=>true,'effect'=>$effect,'actions'=>[],'events'=>[]];
        }
        return $all;
    }

    private const ITINERARY="SELECT s.id,s.service_code code,s.service_code label,s.version,s.supplier_ref,
        d.day_date,s.start_time,v.version itinerary_revision,t.version trip_revision
        FROM services s JOIN versions v ON v.id=s.version_id AND v.trip_id=s.trip_id
        JOIN trips t ON t.id=s.trip_id AND t.selected_version_id=v.id
        JOIN days d ON d.id=s.day_id AND d.version_id=v.id AND d.trip_id=t.id
        JOIN suppliers p ON p.id=s.supplier_id AND p.service_type=s.service_type
        WHERE s.status='confirmed' AND t.status IN ('confirmed','documents_released')
        AND v.status='selected' AND v.is_frozen=1 AND p.status='active'
        AND s.is_demo=0 AND p.is_demo=0 AND v.is_demo=0 AND t.is_demo=0 AND d.is_demo=0
        AND d.day_date BETWEEN t.start_date AND t.end_date AND trim(s.supplier_ref)<>''";

    private const CHAIR_BLOCK="SELECT b.id,s.space_code code,b.block_code label,b.version,b.space_id,b.block_date booking_date,
        b.start_time,b.end_time,b.start_min,b.end_min,b.end_min-b.start_min duration_minutes,s.version space_revision,
        g.version agreement_revision FROM blocks b JOIN spaces s ON s.id=b.space_id
        JOIN agreements g ON g.id=b.agreement_id AND g.space_id=s.id AND g.renter_id=b.renter_id
        JOIN renters r ON r.id=b.renter_id
        WHERE b.is_demo=0 AND s.is_demo=0 AND g.is_demo=0 AND r.is_demo=0 AND r.status='active'
        AND s.space_type='styling_chair' AND s.status='active' AND g.status='active'
        AND b.block_date BETWEEN g.start_date AND g.end_date AND b.end_min>b.start_min";

    public static function choices(PDO $db,string $id,bool $source,string $key,bool $exact=false): array
    {
        $family=self::LINKS[$id][$source?0:1];
        $version=self::PACKS[$family][2]??AuthorityLookup::PACKS[$family][2];
        PolicyFailure::check((int)$db->query('PRAGMA user_version')->fetchColumn()===$version,'incompatible_package',409);
        $sql=match ([$id,$source]) {
            ['C078',true]=>"SELECT i.id,i.original_sku code,r.job_code label,i.version,i.fitted_serial_number serial,
                i.warranty_expires_on expiry,date(i.fitted_at) installed_date
                FROM installations i JOIN requests r ON r.id=i.request_id AND r.caravan_id=i.caravan_id
                JOIN caravans c ON c.id=r.caravan_id JOIN accessory_catalogue p ON p.id=i.catalogue_id AND p.sku=i.original_sku
                WHERE i.status='installed' AND i.is_substituted=0 AND c.status='active' AND r.status='active'
                AND r.stage='completed' AND trim(r.handover_issued_at)<>'' AND trim(i.fitted_serial_number)<>''
                AND i.warranty_months>0 AND i.warranty_expires_on=date(i.warranty_expires_on,'+0 days')
                AND i.warranty_expires_on>=date('now') AND date(i.fitted_at)<=date('now')
                AND i.fitted_at=strftime('%Y-%m-%dT%H:%M:%SZ',i.fitted_at)
                AND i.is_demo=0 AND c.is_demo=0 AND p.is_demo=0 AND r.is_demo=0
                AND 1=(SELECT COUNT(*) FROM installations j WHERE j.fitted_serial_number=i.fitted_serial_number
                    AND j.status='installed' AND j.is_demo=0)",
            ['C078',false]=>"SELECT i.id,i.sku code,i.line_code label,i.version,i.serial_number serial,i.warranty_expiry_date expiry
                FROM items i JOIN orders o ON o.id=i.order_id WHERE i.status='delivered' AND o.status='fulfilled'
                AND i.is_demo=0 AND o.is_demo=0 AND i.is_internal=0 AND o.is_internal=0 AND trim(i.serial_number)<>''
                AND i.delivered_qty=1 AND i.returned_qty=0 AND i.replaced_qty=0 AND i.warranty_expiry_date>=date('now')
                AND 1=(SELECT COUNT(*) FROM items j WHERE j.serial_number=i.serial_number AND j.is_demo=0
                    AND j.status NOT IN ('archived','cancelled'))",
            ['C098',true]=>"SELECT b.id,b.booking_ref code,d.departure_code label,b.version,d.id departure_id,
                d.version departure_revision,d.departure_date booking_date,d.start_time,d.end_time,b.status,
                (strftime('%s',d.end_time)-strftime('%s',d.start_time))/60 duration_minutes
                FROM bookings b JOIN departures d ON d.id=b.departure_id JOIN tours t ON t.id=d.tour_id
                WHERE b.status='confirmed' AND d.status='scheduled' AND t.status='active'
                AND b.party_size BETWEEN 1 AND d.capacity AND coalesce(b.split_group_id,'')=''
                AND b.is_demo=0 AND d.is_demo=0 AND t.is_demo=0",
            ['C098',false]=>self::ITINERARY." AND s.service_type='activity'",
            ['C101',true]=>"SELECT s.id,s.sailing_code code,s.sailing_code label,s.version,s.status,s.sailing_date booking_date,
                s.departure_time start_time,s.return_time end_time,
                (strftime('%s',s.return_time)-strftime('%s',s.departure_time))/60 duration_minutes
                FROM sailings s JOIN vessels v ON v.id=s.vessel_id WHERE s.status='open' AND s.weather_status='clear'
                AND s.is_demo=0 AND v.is_demo=0 AND v.status='active' AND s.seat_capacity BETWEEN 1 AND v.max_passengers",
            ['C101',false]=>self::ITINERARY." AND s.service_type='cruise'",
            ['C028',true]=>"SELECT CAST(v.id AS TEXT) id,s.site_code code,v.visit_code label,v.version,v.visit_type,
                s.external_ref_id,v.site_id,v.scheduled_date,s.version site_revision
                FROM visits v JOIN sites s ON s.id=v.site_id WHERE v.status='scheduled' AND s.status='active'
                AND v.is_demo=0 AND s.is_demo=0 AND v.visit_type='routine' AND trim(s.external_ref_id)<>''
                AND v.scheduled_date=date(v.scheduled_date,'+0 days')
                AND 1=(SELECT COUNT(*) FROM sites candidate WHERE candidate.external_ref_id=s.external_ref_id
                    AND candidate.status='active' AND candidate.is_demo=0)
                AND NOT EXISTS (SELECT 1 FROM visits x WHERE x.site_id=s.id AND x.id<>v.id AND x.status='scheduled'
                    AND x.is_demo=0 AND x.scheduled_date<=v.scheduled_date)",
            ['C028',false]=>"SELECT a.id,a.agreement_code code,a.agreement_code label,a.version,a.start_date,a.end_date
                FROM agreements a JOIN accounts c ON c.id=a.account_id WHERE a.status='active' AND c.status='active'
                AND a.is_internal=0 AND c.is_internal=0 AND a.is_demo=0 AND c.is_demo=0
                AND a.start_date=date(a.start_date,'+0 days') AND a.end_date=date(a.end_date,'+0 days')",
            ['C184',true]=>"SELECT a.id,h.horse_code code,a.allocation_number label,a.version,l.id lesson_id,h.id horse_id,
                h.version horse_revision,l.version lesson_revision,l.lesson_date booking_date,l.start_time,l.end_time,
                l.start_min,l.end_min,l.end_min-l.start_min duration_minutes FROM allocations a
                JOIN horses h ON h.id=a.horse_id JOIN lessons l ON l.id=a.lesson_id JOIN arenas r ON r.id=l.arena_id
                JOIN riders rider ON rider.id=a.rider_id
                WHERE a.status='assigned' AND a.reallocation_required=0 AND l.status='scheduled'
                AND h.status='active' AND h.availability_status='available' AND r.status='active' AND rider.status='active'
                AND a.is_demo=0 AND l.is_demo=0 AND r.is_demo=0 AND rider.is_demo=0 AND h.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM allocations other JOIN lessons conflict ON conflict.id=other.lesson_id
                    WHERE other.horse_id=h.id AND other.id<>a.id AND other.status='assigned' AND other.is_demo=0
                    AND conflict.status='scheduled' AND conflict.lesson_date=l.lesson_date
                    AND conflict.start_min<l.end_min AND conflict.end_min>l.start_min)",
            ['C184',false]=>"SELECT h.id,h.horse_code code,h.horse_code label,h.version FROM horses h JOIN owners o ON o.id=h.owner_id
                WHERE h.status='active' AND o.status='active' AND h.is_demo=0 AND o.is_demo=0",
            ['C202',true]=>"SELECT s.id,c.chair_code code,s.session_code label,s.version,c.id chair_id,s.service_date booking_date,
                s.started_time start_time,s.ended_time end_time,s.duration_minutes FROM sessions s JOIN chairs c ON c.id=s.chair_id
                WHERE c.status<>'archived' AND c.is_demo=0 AND s.is_demo=0 AND s.status='completed'
                AND s.duration_minutes>0 AND s.started_time<s.ended_time",
            ['C202',false]=>self::CHAIR_BLOCK." AND b.status IN ('booked','completed')",
            ['C209',true]=>self::CHAIR_BLOCK." AND b.status='released' AND trim(b.released_date)<>''
                AND NOT EXISTS (SELECT 1 FROM blocks other WHERE other.space_id=s.id AND other.block_date=b.block_date
                    AND other.id<>b.id AND other.is_demo=0 AND other.status IN ('booked','completed','released')
                    AND other.start_min<b.end_min AND other.end_min>b.start_min)",
            ['C209',false]=>"SELECT id,chair_code code,chair_code label,version FROM chairs WHERE status='available' AND is_demo=0",
            ['C415',true]=>"SELECT c.id,s.space_code code,c.closure_code label,c.version,c.space_id,c.closure_date booking_date,
                c.start_time,c.end_time,c.start_min,c.end_min,c.end_min-c.start_min duration_minutes,s.version space_revision
                FROM closures c JOIN spaces s ON s.id=c.space_id WHERE c.status='active' AND s.status IN ('active','maintenance')
                AND s.is_demo=0 AND c.is_demo=0",
            ['C415',false]=>"SELECT r.id,r.room_code code,r.room_code label,r.version,s.conference_start_date start_date,
                s.conference_end_date end_date FROM rooms r JOIN settings s ON s.id=1
                WHERE r.is_demo=0 AND r.status='active' AND s.conference_start_date=date(s.conference_start_date,'+0 days')
                AND s.conference_end_date=date(s.conference_end_date,'+0 days')",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
        $projection=$exact?'*':'id,code,label,version';
        $q=$db->prepare("SELECT $projection FROM ($sql) WHERE id".($exact?'=?':' > ? ORDER BY id LIMIT 51'));
        $q->execute([$key]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function bind(PDO $db,string $id,bool $source,string $key,?array $from): array
    {
        $rows=self::choices($db,$id,$source,$key,true);
        PolicyFailure::check(count($rows)===1,'mapping_missing',409);
        $row=$rows[0];
        unset($row['label']);
        PolicyFailure::check(is_string($row['code']) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\-\/]{0,99}$/D',$row['code'])===1,
            'invalid_reference',422);
        if (isset($row['start_min'])) {
            foreach (['start','end'] as $side) {
                $n=$row[$side.'_min'];
                PolicyFailure::check(is_int($n) && $n>=0 && $n<1440 &&
                    sprintf('%02d:%02d',intdiv($n,60),$n%60)===$row[$side.'_time'],'invalid_window',409);
            }
        }
        if ($source && $id==='C028') {
            $row['code_match']=hash('sha256',$row['external_ref_id']);
            unset($row['external_ref_id']);
        }
        if (($source && $id==='C202') || (!$source && $id==='C209')) {
            $row['phone_zone']=$db->query('SELECT timezone FROM phone_settings WHERE enabled=1 AND id=1')->fetchColumn()?:null;
        }
        if (!$source && $id==='C209') {
            // Unassigned appointments can use this chair too. Reject malformed appointment times.
            $conflict=$db->prepare("SELECT 1 FROM appointments WHERE is_demo=0 AND service_date=?
                AND status IN ('scheduled','checked_in','in_chair','completed') AND (chair_id=? OR coalesce(chair_id,'')='')
                AND (strftime('%H:%M',start_time) IS NULL OR strftime('%H:%M',start_time)<>start_time OR duration_minutes<=0
                    OR (start_time<? AND CAST(substr(start_time,1,2) AS INTEGER)*60+
                        CAST(substr(start_time,4,2) AS INTEGER)+duration_minutes>CAST(? AS INTEGER))) LIMIT 1");
            $conflict->execute([$from['booking_date'],$row['id'],$from['end_time'],$from['start_min']]);
            PolicyFailure::check(!$conflict->fetchColumn(),'chair_conflict',409);
            $busy=$db->prepare("SELECT 1 FROM sessions WHERE is_demo=0 AND chair_id=? AND status='in_progress' LIMIT 1");
            $busy->execute([$row['id']]);
            PolicyFailure::check(!$busy->fetchColumn(),'chair_conflict',409);
        }
        return $row;
    }

    public static function verify(array $from,array $to,string $id): void
    {
        if (in_array($id,['C098','C101'],true)) {
            PolicyFailure::check($to['supplier_ref']===$from['code'],'exact_code_required',409);
            PolicyFailure::check($to['day_date']===$from['booking_date'] && $to['start_time']===$from['start_time'],
                'out_of_term',409);
            return;
        }
        if ($id==='C078') {
            PolicyFailure::check($from['serial']===$to['serial'] && $from['expiry']===$to['expiry'],'exact_code_required',409);
        }
        PolicyFailure::check($id==='C028'?hash_equals($from['code_match'],hash('sha256',$to['code'])):
            $from['code']===$to['code'],'exact_code_required',409);
        if ($id==='C028' || $id==='C415') {
            $day=$id==='C028'?$from['scheduled_date']:$from['booking_date'];
            PolicyFailure::check($day>=$to['start_date'] && $day<=$to['end_date'],'out_of_term',409);
        }
        if ($id==='C202') {
            PolicyFailure::check($from['booking_date']===$to['booking_date'] && $from['start_time']>=$to['start_time']
                && $from['end_time']<=$to['end_time'],'out_of_term',409);
        }
    }

    /** Check the real local calendar on preview, enrolment and every use. */
    public static function validate(string $id,array $from,array $to,mixed $zone,?int $expiry): array
    {
        self::verify($from,$to,$id);
        if ($id==='C078') return [];
        PolicyFailure::check(is_string($zone) && in_array($zone,DateTimeZone::listIdentifiers(),true),'invalid_instant',422);
        foreach ([$from,$to] as $record) {
            PolicyFailure::check(!isset($record['phone_zone']) || $zone===$record['phone_zone'],'invalid_instant',422);
        }
        if ($id==='C028') {
            $today=(new DateTimeImmutable('now',new DateTimeZone($zone)))->format('Y-m-d');
            PolicyFailure::check($from['scheduled_date']>=$today && $today>=$to['start_date'],'out_of_term',409);
            return [];
        }
        $times=RouteCards::booking($from,$zone,$id==='C202'?'completed':'future');
        if ($id==='C202') RouteCards::booking($to,$zone,'container');
        if ($id==='C209') {
            $starts=(new DateTimeImmutable($times['start_at']['value']))->getTimestamp();
            PolicyFailure::check($expiry!==null && $expiry<=$starts,'chair_expiry_required',422);
        }
        return $times;
    }

    public static function project(array $link,array $policy,array $from,array $to,string $actor): array
    {
        $id=$link['recipe'];
        PolicyFailure::check(self::supports($id) && $actor===$policy['actor'] && $actor===$link['approved_by']
            && $link['status']==='read' && RouteCards::binding($from)===$policy['map']['source']
            && RouteCards::binding($to)===$policy['map']['destination'],'mapping_changed',409);
        $fields=$policy['selection']['fields'];
        $context=OperationalLookup::context($link,$policy,$actor);
        $times=self::validate($id,$from,$to,$policy['zone'],$policy['expiresAt']??null);
        $site=['class'=>'site','origin'=>'source'];
        $asset=['class'=>'asset','origin'=>'source'];
        $window=['class'=>'window','origin'=>'source'];
        $bindings=match ($id) {
            'C078'=>['component_ref'=>$asset,'installed_date'=>['class'=>'date','origin'=>'source']],
            'C098'=>['booking_ref'=>['class'=>'document','origin'=>'source'],'departure_ref'=>['class'=>'route','origin'=>'source'],
                'start_at'=>['class'=>'instant','origin'=>'source'],'status'=>['class'=>'status','origin'=>'source','values'=>['confirmed']]],
            'C101'=>['sailing_ref'=>['class'=>'route','origin'=>'source'],'departure_at'=>['class'=>'instant','origin'=>'source'],
                'arrival_at'=>['class'=>'instant','origin'=>'source'],'status'=>['class'=>'status','origin'=>'source','values'=>['open']]],
            'C028'=>['site_ref'=>$site,'service_code'=>['class'=>'service','origin'=>'source','values'=>['routine']],
                'next_date'=>['class'=>'date','origin'=>'source']],
            'C184'=>['horse_ref'=>$asset,'lesson_ref'=>['class'=>'document','origin'=>'source']],
            'C202','C209'=>['chair_ref'=>$asset],
            'C415'=>['room_ref'=>$site],
            default=>throw new PolicyFailure('unknown_contract',422),
        };
        if ($times && !in_array($id,['C098','C101'],true)) $bindings+=['start_at'=>$window,'end_at'=>$window];
        if ($id==='C209') $bindings['availability_code']=['class'=>'status','origin'=>'source','values'=>['released']];
        $contract=FieldContract::fromDesign(RouteCatalogue::entry($id),RouteCatalogue::types(),$bindings,array_keys($bindings));
        $token=static fn(string $key)=>hash_hmac('sha256',MiningContract::canonical([
            $link['id'],$policy['revision'],$context['source_install'],$context['destination_install'],$key,$from[$key],
        ]),MiningContract::epoch());
        $payload=match ($id) {
            'C078'=>['component_ref'=>$token('id'),'installed_date'=>$from['installed_date']],
            'C098'=>['booking_ref'=>$token('id'),'departure_ref'=>$token('departure_id'),'start_at'=>$times['start_at'],'status'=>$from['status']],
            'C101'=>['sailing_ref'=>$token('id'),'departure_at'=>$times['start_at'],'arrival_at'=>$times['end_at'],'status'=>$from['status']],
            'C028'=>['site_ref'=>$token('site_id'),'service_code'=>$from['visit_type'],'next_date'=>$from['scheduled_date']],
            'C184'=>['horse_ref'=>$token('horse_id'),'lesson_ref'=>$token('lesson_id')],
            'C202'=>['chair_ref'=>$token('chair_id')],
            'C209'=>['chair_ref'=>$token('space_id'),'availability_code'=>'released'],
            'C415'=>['room_ref'=>$token('space_id')],
            default=>throw new PolicyFailure('unknown_contract',422),
        };
        if (!in_array($id,['C098','C101'],true)) $payload+=$times;
        $projected=RoutePolicy::project($contract,'lookup',$context,$fields,$payload);
        return ['references'=>[$projected['source']],'sourceRevision'=>$from['version']];
    }
}
