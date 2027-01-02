<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/** Owner-enrolled, exact-site cards. No arbitrary app SQL, contact fields or guest writes. */
final class RouteCards
{
    public const PACKS = CalendarLookup::PACKS + [
        'dock'=>['fl-036-loading-dock-appointments',ReviewedApps::VERSION['FL-036'],ReviewedApps::SCHEMA['FL-036'],ReviewedApps::HASH['FL-036'],'warehouse_name'],
        'cowork'=>['fl-055-coworking-desks-credits',ReviewedApps::VERSION['FL-055'],ReviewedApps::SCHEMA['FL-055'],ReviewedApps::HASH['FL-055'],'site_address'],
        'av'=>['fl-219-meeting-room-av-checks',ReviewedApps::VERSION['FL-219'],ReviewedApps::SCHEMA['FL-219'],ReviewedApps::HASH['FL-219'],'building_site'],
        'courier'=>['fl-033-courier-dispatch-pod',ReviewedApps::VERSION['FL-033'],ReviewedApps::SCHEMA['FL-033'],ReviewedApps::HASH['FL-033'],'depot_name'],
        'freight'=>['fl-035-freight-consolidation',ReviewedApps::VERSION['FL-035'],ReviewedApps::SCHEMA['FL-035'],ReviewedApps::HASH['FL-035'],'origin_depot_name'],
        'calibration'=>['fl-100-factory-tooling-calibration',ReviewedApps::VERSION['FL-100'],ReviewedApps::SCHEMA['FL-100'],ReviewedApps::HASH['FL-100'],'facility_name'],
    ];

    private const LINKS = [
        'C062'=>['dock','freight','FL-036','FL-035','gate_events','departures','booking_ref','departure_code',
            ['booking_ref','gate_status','occurred_at'],['handoff','read-only'],
            'Verify the outbound booking and same-day departure manually. Only a scoped booking reference, arrival status and time are shared. This cannot authorise loading or dispatch.'],
        'C089'=>['cowork','av','FL-055','FL-219','bookings','events','space_code','room_code',
            ['room_ref','booking_ref','start_at','end_at'],['standard'],
            'Ask the AV team to check a confirmed meeting. The room codes must match. Only a manual review request is created.'],
        'C321'=>['courier','freight','FL-033','FL-035','receipts','consignments','external_ref_id','connote_number',
            ['consignment_ref','receipt_ref','delivered_at'],['handoff','read-only'],
            'Check final delivery from the freight app. The courier external reference must equal the consignment number. Signatures, photos and contacts stay private.'],
        'C362'=>['calibration','register','FL-100','FL-243','checks','assets','asset_tag','asset_code',
            ['gauge_ref','status'],['ledger','read-only'],
            'Check the latest calibration result for a single tagged asset. The source records a date only. This cannot release a hold or certify the asset.'],
    ];

    public static function supports(string $id): bool
    {
        return isset(self::LINKS[$id]) || CalendarLookup::supports($id);
    }

    public static function recipes(): array
    {
        $recipes=[];
        foreach (self::LINKS as $id=>[$left,$right,$a,$b,$source,$dest,$key,$local,$fields,$policies,$effect]) {
            $row=RouteCatalogue::entry($id);
            $lookup=$id!=='C089';
            PolicyFailure::check($row['source']===$a && $row['destination']===$b && $row['source_hint']===$source
                && $row['destination_hint']===$dest && $row['policies']===$policies
                && $row['mode']===($lookup?'Lookup':'Propose') && !array_diff($fields,$row['fields']));
            $recipes[$id]=['source'=>$left,'destination'=>$right,'provides'=>$source,'consumes'=>$dest,
                'key'=>$key,'targetKey'=>$local,'fields'=>$fields,'targetFields'=>[$local],'confirmSite'=>true,
                'ownerOnly'=>true,'lookup'=>$lookup,'effect'=>$effect,'actions'=>$lookup?[]:['request_av_check'],
                'events'=>$lookup?[]:['av.check_requested']];
        }
        return $recipes + CalendarLookup::recipes();
    }

    public static function choices(PDO $db,string $id,bool $source,string $key,bool $exact=false): array
    {
        if (CalendarLookup::supports($id)) return CalendarLookup::choices($db,$id,$source,$key,$exact);
        $family=self::LINKS[$id][$source?0:1];
        $version=self::PACKS[$family][2] ?? AssetReference::PACKS[$family][2];
        PolicyFailure::check((int)$db->query('PRAGMA user_version')->fetchColumn()===$version, 'incompatible_package',409);
        $sql=match ([$id,$source]) {
            ['C089',true]=>"SELECT b.id,s.space_code code,b.booking_ref label,b.version,s.version space_revision,
                b.booking_date,b.start_time,b.end_time,b.duration_minutes,b.attendees_count FROM bookings b JOIN spaces s ON s.id=b.space_id
                WHERE b.is_demo=0 AND s.is_demo=0 AND b.status='confirmed' AND s.status='active'
                AND s.space_type IN ('meeting_room','boardroom') AND b.attendees_count<=s.capacity",
            ['C062',true]=>"SELECT g.id,b.booking_ref code,b.booking_date label,b.version,b.id booking,b.booking_date,g.event_time
                FROM gate_events g JOIN bookings b ON b.id=g.booking_id AND b.arrived_at=g.event_time
                JOIN bays y ON y.id=b.bay_id JOIN carriers c ON c.id=b.carrier_id
                WHERE g.event_type='arrived' AND b.status='arrived' AND b.load_type='outbound_dispatch'
                AND g.is_demo=0 AND b.is_demo=0 AND y.is_demo=0 AND c.is_demo=0 AND y.status='active' AND c.status='active'
                AND 1=(SELECT COUNT(*) FROM gate_events x WHERE x.booking_id=b.id AND x.event_type='arrived' AND x.is_demo=0)",
            ['C062',false]=>"SELECT d.id,d.departure_code code,d.departure_date label,d.version,d.departure_date
                FROM departures d JOIN routes r ON r.id=d.route_id JOIN settings s ON s.id=1
                WHERE d.is_demo=0 AND d.status IN ('planning','loading') AND r.status='active'
                AND d.origin_depot=r.origin_depot COLLATE BINARY AND d.origin_depot=s.origin_depot_name COLLATE BINARY
                AND d.destination_depot=r.destination_depot COLLATE BINARY",
            ['C089',false]=>"SELECT id,room_code code,room_code label,version,capacity FROM rooms WHERE status='operational' AND is_demo=0",
            ['C321',true]=>"SELECT CAST(c.id AS TEXT) id,c.consignment_code code,c.consignment_code label,c.version,
                c.external_ref_id,r.id proof,r.issued_at FROM consignments c
                JOIN receipts r ON r.consignment_id=c.id JOIN attempts a ON a.id=r.attempt_id AND a.consignment_id=c.id
                WHERE c.is_demo=0 AND r.is_demo=0 AND a.is_demo=0 AND c.status='delivered' AND trim(c.external_ref_id)<>''
                AND a.outcome='delivered' AND r.is_final_pod=1 AND a.attempted_at=r.issued_at AND r.missing_count=0
                AND r.total_pieces>0 AND r.delivered_count=r.total_pieces
                AND r.total_pieces=(SELECT COUNT(*) FROM parcels p WHERE p.consignment_id=c.id AND p.status='delivered' AND p.is_demo=0)
                AND NOT EXISTS (SELECT 1 FROM parcels p WHERE p.consignment_id=c.id AND p.status<>'delivered')
                AND 1=(SELECT COUNT(*) FROM receipts x WHERE x.consignment_id=c.id AND x.is_final_pod=1)
                AND 1=(SELECT COUNT(*) FROM consignments y WHERE y.external_ref_id=c.external_ref_id AND y.status<>'cancelled' AND y.is_demo=0)",
            ['C321',false]=>"SELECT CAST(id AS TEXT) id,connote_number code,connote_number label,version FROM consignments
                WHERE is_demo=0 AND status IN ('in_transit','delivered')",
            ['C362',true]=>"SELECT g.id,g.asset_tag code,g.gauge_code label,g.version,x.id check_id,x.version check_revision,
                CASE WHEN g.status='on_hold' OR coalesce(g.active_hold_id,'')<>'' OR EXISTS
                    (SELECT 1 FROM holds h WHERE h.gauge_id=g.id AND h.status='active')
                    THEN 'on_hold' ELSE x.result END result
                FROM gauges g JOIN checks x ON x.gauge_id=g.id AND g.last_check_date=x.checked_date
                WHERE g.is_demo=0 AND x.is_demo=0 AND g.status<>'archived' AND trim(g.asset_tag)<>''
                AND x.check_type IN ('calibration','repair_recheck') AND x.checked_date=date(x.checked_date,'+0 days')
                AND x.checked_date<=date('now') AND x.measurement_unit=g.measurement_unit
                AND 1=(SELECT COUNT(*) FROM checks y WHERE y.gauge_id=g.id AND y.checked_date>=x.checked_date AND y.is_demo=0)
                AND 1=(SELECT COUNT(*) FROM gauges z WHERE z.asset_tag=g.asset_tag AND z.status<>'archived' AND z.is_demo=0)",
            ['C362',false]=>"SELECT a.id,a.asset_code code,a.asset_code label,a.version FROM assets a
                JOIN locations l ON l.id=a.location_id JOIN settings s ON s.id=1
                WHERE a.is_demo=0 AND l.is_demo=0 AND a.status='active' AND l.status='active'
                AND a.is_internal=0 AND l.is_internal=0 AND s.default_site_name=l.site_name COLLATE BINARY
                AND a.quantity=1 AND a.unit='unit'",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
        // Never return the external reference, client text or evidence to a mapping picker.
        $fields=$exact?'*':'id,code,label,version';
        $stmt=$db->prepare("SELECT $fields FROM ($sql) WHERE id".($exact?'=?':' >? ORDER BY id LIMIT 51'));
        $stmt->execute([$key]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function bind(PDO $db,string $id,bool $source,string $key,?array $booking=null): array
    {
        if (CalendarLookup::supports($id)) return CalendarLookup::bind($db,$id,$source,$key,$booking);
        $rows=self::choices($db,$id,$source,$key,true);
        PolicyFailure::check(count($rows)===1,'mapping_missing',409);
        $row=$rows[0];
        PolicyFailure::check(is_string($row['code']) && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._:\-\/]{0,99}$/D',$row['code'])===1,
            'invalid_reference',422);
        if ($source && $id==='C321') {
            $row['code_match']=hash('sha256',$row['external_ref_id']);
            unset($row['external_ref_id']);
        }
        if (!$source && $id==='C062') {
            PolicyFailure::check($booking && $booking['booking_date']===$row['departure_date'],'departure_day_required',409);
        }
        if (!$source && $id==='C089') {
            PolicyFailure::check($booking && $booking['attendees_count']<=$row['capacity'],'room_capacity',409);
            $overlap=$db->prepare("SELECT 1 FROM events WHERE room_id=? AND event_date=? AND is_demo=0
                AND status NOT IN ('cancelled','archived') AND start_time<? AND end_time>? LIMIT 1");
            $overlap->execute([$key,$booking['booking_date'],$booking['end_time'],$booking['start_time']]);
            PolicyFailure::check(!$overlap->fetchColumn(),'room_conflict',409);
        }
        unset($row['label']);
        return $row;
    }

    /** Persist mapping keys and revision evidence only. Never cache a lookup response in policy_json. */
    public static function binding(array $record): array
    {
        $keys=array_intersect_key($record,array_flip(['id','code','version']));
        $keys['evidence']=hash_hmac('sha256',MiningContract::canonical($record),MiningContract::epoch());
        return $keys;
    }

    public static function verify(array $from,array $to,string $id): void
    {
        if (CalendarLookup::supports($id)) {
            CalendarLookup::verify($from,$to,$id);
            return;
        }
        // Arrival and departure have separate namespaces. bind() rechecks both dates before binding each revision.
        if ($id==='C062') return;
        PolicyFailure::check($id==='C321' ? hash_equals($from['code_match'],hash('sha256',$to['code']))
            : $from['code']===$to['code'],'exact_code_required',409);
    }

    /** Consent preview contains mapping evidence only. Internal receipts and check IDs remain on the host. */
    public static function preview(array $map): array
    {
        $keys=array_flip(['id','code','version']);
        return ['source'=>array_intersect_key($map['source'],$keys),'destination'=>array_intersect_key($map['destination'],$keys)];
    }

    /** DST gaps and ambiguous local times cannot be inferred from a clock-only row. */
    public static function booking(array $record,mixed $zone,string $mode='future'): array
    {
        PolicyFailure::check(is_string($zone) && in_array($zone,DateTimeZone::listIdentifiers(),true),'invalid_instant',422);
        $tz=new DateTimeZone($zone);
        $times=[];
        foreach (['start','end'] as $name) {
            $text=$record['booking_date'].'T'.$record[$name.'_time'];
            $date=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$text,$tz);
            PolicyFailure::check($date && $date->format('Y-m-d\TH:i')===$text,'invalid_instant',422);
            $stamp=$date->getTimestamp();
            $offsets=$tz->getTransitions($stamp-86400,$stamp+86400);
            PolicyFailure::check(is_array($offsets),'invalid_instant',422);
            foreach ($offsets as $offset) {
                $alternate=$stamp+$date->getOffset()-$offset['offset'];
                PolicyFailure::check($alternate===$stamp || $date->setTimestamp($alternate)->format('Y-m-d\TH:i')!==$text,
                    'invalid_instant',422);
            }
            $times[$name]=$stamp;
            $out[$name.'_at']=['value'=>$date->format(DATE_ATOM),'zone'=>$zone];
        }
        $valid=match ($mode) {
            'completed'=>$times['end']<=time(),
            'container'=>true,
            default=>$times['start']>time(),
        };
        PolicyFailure::check($valid && $times['end']>$times['start']
            && $times['end']-$times['start']===$record['duration_minutes']*60,'invalid_window',409);
        return $out;
    }

    /** Called only after the owner, current grants and complete fresh binding have been rechecked by the host. */
    public static function project(array $link,array $policy,array $from,string $actor,string $operation,?string $reason=null): array
    {
        $id=$link['recipe'];
        PolicyFailure::check(self::supports($id) && $actor===$link['approved_by'] && $actor===$policy['actor']);
        PolicyFailure::check(self::binding($from)===$policy['map']['source'],'mapping_changed',409);
        $to=$policy['map']['destination'];
        $a=$policy['source'];
        $b=$policy['destination'];
        self::verify($from,$to,$id);
        $flags=MiningContract::flags();
        $context=['read'=>$flags['read'],'write'=>$flags['write'],'active'=>in_array($link['status'],['read','commands'],true),
            'actor'=>$actor,'owners_approved'=>true,'grants_current'=>true,'versions_current'=>true,'mapping_verified'=>true,
            'authority_verified'=>true,'source_current'=>true,'source_install'=>$a['installation'],'destination_install'=>$b['installation'],
            'source_site'=>$a['site'],'destination_site'=>$b['site'],'source_business'=>$a['business'],'destination_business'=>$b['business'],
            'permitted_fields'=>$policy['selection']['fields'],'grants'=>[$operation]];
        if (isset($policy['expiresAt'])) $context['expires_at']=$policy['expiresAt'];
        if ($operation==='reject') $context['reason']=$reason;
        if (in_array($id,['C062','C321'],true)) {
            $context['grants'][]='handoff';
            $context['handoff_only']=true;
        }
        if ($id==='C362') {
            // Binding requires one active unit at this site, a unique asset tag, and an unambiguous
            // current check. This read never opens or posts to an accounting period.
            $context['grants'][]='ledger';
            $context+=['item_resolved'=>true,'unit'=>'unit','unit_resolved'=>true,'duplicates_checked'=>true,
                'period_open'=>$policy['checkPeriodConfirmed']??false];
        }
        $entry=RouteCatalogue::entry($id);
        $fields=$policy['selection']['fields'];
        $doc=['origin'=>'source','class'=>'document'];
        $instant=['origin'=>'source','class'=>'instant'];
        $bindings=match ($id) {
            'C089'=>['room_ref'=>['origin'=>'source','class'=>'site'],'booking_ref'=>$doc,'start_at'=>$instant,'end_at'=>$instant],
            'C062'=>['booking_ref'=>['origin'=>'source','class'=>'consignment'],
                'gate_status'=>['origin'=>'source','class'=>'route','values'=>['arrived']],'occurred_at'=>$instant],
            'C321'=>['consignment_ref'=>['origin'=>'source','class'=>'consignment'],
                'receipt_ref'=>['origin'=>'source','class'=>'route'],'delivered_at'=>$instant],
            'C362'=>['gauge_ref'=>['origin'=>'source','class'=>'asset'],'status'=>['origin'=>'source','class'=>'status',
                'values'=>['pass','pass_adjusted','fail','inconclusive','on_hold']]],
            default=>throw new PolicyFailure('unknown_contract',422),
        };
        $route=FieldContract::fromDesign($entry,RouteCatalogue::types(),$bindings,array_keys($bindings));
        RoutePolicy::authorizeRead($route,$operation,$context,$fields);
        $token=static fn (string $field,string $subject)=>hash_hmac('sha256',MiningContract::canonical([
            $link['id'],$policy['revision'],$a['installation'],$b['installation'],$field,$subject,
        ]),MiningContract::epoch());
        $data=match ($id) {
            'C089'=>['room_ref'=>$from['code'],'booking_ref'=>$token('booking',$from['id'])]+self::booking($from,$policy['zone']),
            'C062'=>['booking_ref'=>$token('booking',$from['booking']),'gate_status'=>'arrived',
                'occurred_at'=>DispatchReader::gateTime($from,$policy['zone'])],
            'C321'=>['consignment_ref'=>$token('consignment',$from['id']),'receipt_ref'=>$token('receipt',(string)$from['proof']),
                'delivered_at'=>['value'=>$from['issued_at'],'zone'=>'UTC']],
            'C362'=>['gauge_ref'=>$token('gauge',$from['id']),'status'=>$from['result']],
            default=>throw new PolicyFailure('unknown_contract',422),
        };
        $projected=RoutePolicy::project($route,$operation,$context,$fields,$data);
        return ['references'=>[$projected['source']],'sourceRevision'=>$from['version']];
    }
}
