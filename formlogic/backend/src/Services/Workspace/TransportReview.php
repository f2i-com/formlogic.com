<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/** Reconcile an approved source job with an existing local record. Never create a transport order. */
final class TransportReview extends ReviewedReader
{
    public const PLANS=[
        'C013'=>['FL-007','FL-035','Posted scaffold dispatch','consignment','Freight consignment ready on dispatch date'],
        'C017'=>['FL-009','FL-035','Confirmed cabin relocation','consignment','Freight consignment on the approved route'],
        'C056'=>['FL-032','FL-121','Scheduled bin pickup','stop','Local collection on the scheduled day'],
        'C322'=>['FL-034','FL-036','Scheduled primary delivery','booking','Confirmed bay booking on the delivery date'],
        'C185'=>['FL-134','FL-137','Approved active placement','leg','First pickup leg for the matched animal'],
        'C191'=>['FL-140','FL-137','Cleared poultry entry','leg','Final bird transport leg before judging'],
        'C193'=>['FL-142','FL-148','Home delivery loan','request','Approved installation before the return deadline'],
        'C195'=>['FL-144','FL-239','Planned accessible van trip','booking','Reserved accessible van with matching registration'],
        'C213'=>['FL-162','FL-239','Scheduled dual-control lesson','booking','Reserved matching vehicle for the lesson window'],
        'C068'=>['FL-043','FL-041','Contracted vehicle sale','booking','Booked detailing before delivery'],
        'C330'=>['FL-049','FL-041','Catalogued auction vehicle','booking','Booked detailing before auction'],
    ];

    public const HANDOFF=['C013','C017','C322','C185','C191','C193'];

    // Never infer component counts, cross-install location references or private device/animal identifiers.
    public const OMIT=[
        'C013'=>['component_ref','quantity','unit'],'C017'=>['origin_ref','destination_ref'],'C056'=>['site_ref'],
        'C185'=>['animal_ref','destination_ref'],'C191'=>['animal_ref'],'C193'=>['device_ref','accessory_count'],
        'C068'=>['package_ref'],'C330'=>['vehicle_ref'],
    ];
    private const PACKS=[
        'FL-007'=>['fl-007-scaffolding-hire','settings','business_name','d57208deeb9024471131ae07bc5a4f11773fb3ee70ae3fb894b18f76274e76a5'],
        'FL-009'=>['fl-009-portable-building-hire','settings','company_name','c4b568f75eba0e36de88110564d91075577a21bf8c91746c7979a08e072767dc'],
        'FL-032'=>['fl-032-skip-bin-hire','settings','company_name','3d42aa7f57498eabd6979bced303f30976110968477a65514f84b43fc3f70b9d'],
        'FL-034'=>['fl-034-furniture-delivery-assembly','app_settings','business_name','fa71fb1821f4f86f564558cfe7b3098596ac9ab366035a67a2d114e825f1731c'],
        'FL-035'=>['fl-035-freight-consolidation','settings','origin_depot_name','cb0acc00a64fffb03d029dd111b8837433b140a0961833e315883d352a6e0186'],
        'FL-036'=>['fl-036-loading-dock-appointments','settings','warehouse_name','37c5875fb773cd51cb18daaa0caa93417870acafed82455d4bd7a53482f9f34a'],
        'FL-041'=>['fl-041-car-detailing-bookings','settings','business_name','7a390c94e5c9e91cfa3fa997724b8fde7c48fb57b758a83ad81c6d3c17be5158'],
        'FL-043'=>['fl-043-vehicle-sales-enquiries','settings','dealership_name','22c4b6c2f9e6d97d748c1175e90d7434e0143d90837378c7ed332caaff2a4417'],
        'FL-049'=>['fl-049-vehicle-auction-intake','settings','auction_house_name','81d583033dae499b0c57fde96719deaae19a3d906c73856c7d01f8d24616d0b6'],
        'FL-134'=>['fl-134-animal-rescue-foster','settings','business_name','61a7fdeeb597807ac35e1e7cbf572565c738d12b12b5598d5c341300e3625c44'],
        'FL-140'=>['fl-140-livestock-show-judging','app_settings','show_name','32fd5f2bb99054e5b14002b81993bf8b71eb0dadf211d24bc4933f4cc5dc118b'],
        'FL-142'=>['fl-142-mobility-equipment-loans','settings','service_name','06168a973e119d7a52bcc1b357f7c530859a314b41c8c4d7c3dbf6bbfc6f11db'],
        'FL-144'=>['fl-144-community-transport-bookings','settings','service_name','88233dbcacb91f77ea45c1c027c78a27ebbceea6a57ee1953a61dc6d80cc371e'],
        'FL-148'=>['fl-148-community-equipment-delivery','settings','service_name','efbff18a6a356124e1ffdd7474fbc545498c22d96b3c4b15deed94968721bac6'],
        'FL-162'=>['fl-162-driving-lesson-packages','settings','school_name','bf46842d4e82ec3682634b349a2edd46af4f060c73d689fc51a4f6eee404f119'],
    ];

    public static function packs(): array
    {
        $out=[];
        foreach (self::PACKS as $code=>[$slug,$settings,$site,$hash]) {
            $family=match ($code) {'FL-035'=>'freight','FL-036'=>'dock',default=>$code};
            $out[$code]=compact('family','slug','settings','site','hash')+['manifest'=>$slug,'version'=>'1.0.0','schema'=>2];
        }
        return $out;
    }

    private static function source(string $id): string
    {
        return match ($id) {
            'C013'=>"SELECT d.id,d.version,d.docket_number code,d.site_id site_ref,d.effective_date day,s.version siteVersion
                FROM dispatches d JOIN sites s ON s.id=d.site_id
                WHERE d.docket_type='dispatch' AND d.status='posted' AND d.total_pieces>0 AND s.status='active'
                AND d.is_demo=0 AND s.is_demo=0 AND COALESCE(d.reverses_dispatch_id,'')=''
                AND NOT EXISTS (SELECT 1 FROM dispatches x WHERE x.reverses_dispatch_id=d.id)
                AND d.total_pieces=(SELECT SUM(m.qty_dispatched) FROM movements m WHERE m.dispatch_id=d.id AND m.site_id=d.site_id
                    AND m.movement_type='dispatch' AND m.is_reversed=0 AND m.is_demo=0 AND m.effective_date=d.effective_date)",
            'C017'=>"SELECT id,version,relocation_ref code,cabin_id cabin_ref,confirmed_date day,origin_label origin,destination_label destination FROM relocations
                WHERE status='confirmed' AND confirmed_date<>'' AND trim(origin_label)<>'' AND trim(destination_label)<>''
                AND lower(trim(origin_label))<>lower(trim(destination_label)) AND is_demo=0",
            'C056'=>"SELECT s.id,s.version,o.order_code code,s.outgoing_bin_id bin_ref,s.scheduled_date day,o.version orderVersion
                FROM stops s JOIN orders o ON o.id=s.order_id AND o.scheduled_pickup_date=s.scheduled_date
                WHERE s.stop_type='pickup' AND s.status='scheduled' AND s.outgoing_bin_id<>'' AND s.is_demo=0 AND o.is_demo=0",
            'C322'=>"SELECT a.id,a.version,a.appointment_code code,a.order_id order_ref,a.scheduled_date day,o.version orderVersion
                FROM appointments a JOIN orders o ON o.id=a.order_id WHERE a.status='scheduled' AND o.status='scheduled' AND a.appointment_type='primary_delivery'
                AND o.access_confirmed=1 AND a.is_demo=0 AND o.is_demo=0",
            'C185'=>"SELECT p.id,p.version,p.placement_ref code,p.id transfer_ref,p.start_date day,lower(a.species) species,a.version animalVersion
                FROM placements p JOIN animals a ON a.id=p.animal_id WHERE p.status='active' AND trim(p.approved_by)<>''
                AND a.status IN ('active','adopted') AND lower(a.species) IN ('dog','cat','bird','rabbit','small_mammal')
                AND a.is_demo=0 AND p.is_demo=0",
            'C191'=>"SELECT e.id,e.version,e.entry_code code,e.class_id event_ref,c.judging_date day,c.start_time starts,
                c.version classVersion,a.version animalVersion,'bird' species FROM entries e JOIN animals a ON a.id=e.animal_id
                AND a.exhibitor_id=e.exhibitor_id JOIN classes c ON c.id=e.class_id AND c.species=a.species
                WHERE e.status='entered' AND a.status='active' AND a.species='poultry' AND a.health_clearance_status='cleared'
                AND c.judging_status IN ('open','ring_ready') AND e.is_demo=0 AND c.is_demo=0 AND a.is_demo=0",
            'C193'=>"SELECT l.id,l.version,l.loan_code code,l.id loan_ref,l.due_date day,l.issued_date issued,d.version deviceVersion
                FROM loans l JOIN devices d ON d.id=l.device_id WHERE l.status='active' AND l.collection_method='home_delivery'
                AND l.due_date>=l.issued_date AND d.status='on_loan' AND l.is_demo=0 AND d.is_demo=0",
            'C195'=>"SELECT t.id,t.version,t.trip_code code,t.id trip_ref,t.trip_date day,v.registration_no identityKey,
                v.standard_seats seats,v.version vehicleVersion FROM trips t JOIN vehicles v ON v.id=t.vehicle_id
                WHERE t.status='planned' AND v.status='available' AND v.layout_type='accessible_van' AND v.wheelchair_bays>0
                AND v.standard_seats>0 AND trim(v.registration_no)<>'' AND t.is_demo=0 AND v.is_demo=0",
            'C213'=>"SELECT l.id,l.version,l.lesson_code code,l.id lesson_ref,l.lesson_date day,l.start_time starts,l.end_time ends,
                v.transmission,v.registration identityKey,v.version vehicleVersion FROM lessons l JOIN vehicles v ON v.id=l.vehicle_id
                WHERE l.status='scheduled' AND l.end_min-l.start_min=l.planned_minutes AND l.planned_minutes>0 AND v.dual_control=1
                AND v.status='active' AND v.transmission IN ('automatic','manual') AND trim(v.registration)<>'' AND l.is_demo=0 AND v.is_demo=0",
            'C068'=>"SELECT s.id,s.version,s.contract_number code,s.vehicle_id vehicle_ref,s.delivery_date day,s.sale_date earliest,
                v.vin identityKey,v.version vehicleVersion FROM sales s JOIN vehicles v ON v.id=s.vehicle_id
                WHERE s.status='contracted' AND s.delivery_date>s.sale_date AND v.status='sold' AND length(trim(v.vin))=17
                AND s.is_demo=0 AND v.is_demo=0",
            'C330'=>"SELECT l.id,l.version,l.lot_number code,l.id lot_ref,s.auction_date day,l.vin identityKey,s.version sessionVersion
                FROM lots l JOIN auction_sessions s ON s.id=l.session_id WHERE l.status='catalogued' AND length(trim(l.vin))=17
                AND s.status NOT IN ('closed','cancelled','archived') AND l.is_demo=0 AND s.is_demo=0",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
    }

    private static function target(string $id,array $from): array
    {
        $day=$from['day'];
        return match ($id) {
            'C013','C017'=>["SELECT c.id,c.version,c.connote_number||' / '||r.route_code code,r.version routeVersion,
                r.origin_depot origin,r.destination_depot destination
                FROM consignments c JOIN routes r ON r.id=c.route_id AND c.destination_depot=r.destination_depot
                WHERE c.status='at_depot' AND c.ready_date=? AND r.status='active' AND r.origin_depot<>r.destination_depot AND c.is_demo=0",[$day]],
            'C056'=>["SELECT id,version,stop_code code FROM stops WHERE status='scheduled' AND service_date=? AND is_demo=0",[$day]],
            'C322'=>["SELECT b.id,b.version,b.booking_ref code,b.start_time starts,b.end_time ends,b.start_min startMin,b.end_min endMin,
                d.version bayVersion,r.version carrierVersion FROM bookings b JOIN bays d ON d.id=b.bay_id JOIN carriers r ON r.id=b.carrier_id
                WHERE b.status='confirmed' AND b.booking_date=? AND b.start_time>=d.open_time AND b.end_time<=d.close_time
                AND d.status='active' AND r.status='active' AND b.is_demo=0 AND d.is_demo=0 AND r.is_demo=0",[$day]],
            'C185','C191'=>["SELECT l.id,l.version,j.journey_code||' / '||l.leg_code code,l.scheduled_departure_at dep,l.scheduled_arrival_at arr,
                j.version journeyVersion,p.version petVersion FROM legs l JOIN journeys j ON j.id=l.journey_id AND j.pet_id=l.pet_id
                JOIN pets p ON p.id=j.pet_id WHERE j.status='planned' AND l.status='scheduled' AND p.status='active' AND p.species=?
                AND l.scheduled_departure_at<l.scheduled_arrival_at AND l.is_demo=0 AND j.is_demo=0 AND p.is_demo=0 AND "
                .($id==='C185'?"l.leg_sequence=1 AND j.planned_start_date=? AND l.from_hub=j.origin_hub"
                    :"l.to_hub=j.destination_hub AND j.planned_start_date<=?
                        AND NOT EXISTS (SELECT 1 FROM legs x WHERE x.journey_id=j.id AND x.leg_sequence>l.leg_sequence AND x.status<>'cancelled')"),
                [$from['species'],$day]],
            'C193'=>["SELECT id,version,request_code code FROM requests WHERE installation_status='open' AND approved_date<>''
                AND delivery_status IN ('pending','staged') AND target_install_date BETWEEN ? AND ? AND is_demo=0",[$from['issued'],$day]],
            'C195','C213'=>["SELECT b.id,b.version,b.booking_code code,b.start_time starts,b.end_time ends,v.registration_plate identityKey,
                v.vehicle_class vehicleClass,v.version vehicleVersion FROM bookings b JOIN vehicles v ON v.id=b.vehicle_id
                WHERE b.status='reserved' AND b.booking_date=? AND b.start_time<b.end_time AND v.status='active'
                AND b.is_internal=0 AND v.is_internal=0 AND b.is_demo=0 AND v.is_demo=0 AND "
                .($id==='C195'?"v.vehicle_class='van' AND v.seat_capacity>=?":"v.transmission=? AND b.start_time<=? AND b.end_time>=?"),
                $id==='C195'?[$day,$from['seats']]:[$day,$from['transmission'],$from['starts'],$from['ends']]],
            'C068','C330'=>["SELECT b.id,b.version,b.booking_code||' / '||p.code code,b.booking_date day,b.end_minute endMin,
                v.vin identityKey,v.version vehicleVersion,p.version packageVersion FROM bookings b JOIN vehicles v ON v.id=b.vehicle_id
                JOIN packages p ON p.id=b.package_id WHERE b.status='booked' AND p.active=1 AND b.booking_date<?
                AND b.booking_date>=? AND b.end_minute>b.start_minute AND b.end_minute<1440 AND length(trim(v.vin))=17
                AND b.is_demo=0 AND v.is_demo=0 AND p.is_demo=0",[$day,$from['earliest']??'0001-01-01']],
            default=>throw new PolicyFailure('unknown_contract',422),
        };
    }

    /** Reduce vehicle identity and related revisions to keyed fingerprints before storing mappings. */
    private static function selection(string $id,array $row): array
    {
        $binding=hash_hmac('sha256',MiningContract::canonical([$id,$row]),MiningContract::epoch());
        $safe=['id'=>$row['id'],'version'=>$row['version'],'code'=>(string)$row['code'],'binding'=>$binding];
        if (isset($row['identityKey'])) {
            $safe['match']=hash_hmac('sha256',MiningContract::canonical([$id,strtoupper(trim($row['identityKey']))]),MiningContract::epoch());
        }
        return $safe+array_intersect_key($row,array_flip(['day','starts','ends','issued','species','seats','transmission','earliest','eta','size']));
    }

    private static function fetch(PDO $db,string $id,bool $source,string $key,bool $exact,?array $from): array
    {
        PolicyFailure::check((isset(self::PLANS[$id]) || isset(ScheduleReview::PLANS[$id])) && ServiceInbox::supports($id)
            && ($source || $from!==null),'missing_mapping',409);
        if (isset(ScheduleReview::PLANS[$id])) [$sql,$args]=$source?[ScheduleReview::source($id),[]]:ScheduleReview::target($id,$from);
        else [$sql,$args]=$source?[self::source($id),[]]:self::target($id,$from);
        // Match VIN or registration in this snapshot without writing it to the policy, choices or receiver.
        if (!$source && isset($from['match'])) {
            $db->sqliteCreateFunction('review_matches',static function($value) use ($id,$from) {
                if (!is_string($value) || trim($value)==='') return 0;
                $mac=hash_hmac('sha256',MiningContract::canonical([$id,strtoupper(trim($value))]),MiningContract::epoch());
                return (int)hash_equals($from['match'],$mac);
            },1);
            $sql='SELECT * FROM ('.$sql.') x WHERE review_matches(identityKey)=1';
        }
        $q=$db->prepare("SELECT * FROM ($sql) p WHERE id".($exact?'=? LIMIT 2':'>? ORDER BY id LIMIT 51'));
        $q->execute([...$args,$key]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if ($exact) {
            PolicyFailure::check(count($rows)===1 && $rows[0]['id']===$key,'mapping_changed',409);
            return $rows[0];
        }
        return $rows;
    }

    public static function rows(PDO $db,string $id,bool $source,string $key,bool $exact=false,?array $from=null): array
    {
        $rows=self::fetch($db,$id,$source,$key,$exact,$from);
        if ($exact) return self::selection($id,$rows);
        return array_map(static function(array $row) use ($source) {
            return ['id'=>$row['id'],'version'=>$row['version'],'code'=>(string)$row['code'],
                'label'=>$source?'Verify source':'Confirm local transport'];
        },$rows);
    }

    public function read(array $p,array $c,string $read,array $fields): array
    {
        $id=$p['recipe'];
        $entry=$this->verifyContext($id,$read,$c,$fields,self::OMIT[$id]??ScheduleReview::OMIT[$id]??[]);
        $from=$p['map']['source'];
        $to=$p['map']['destination'];
        $r=$this->snapshot($c['source_install'],static fn(PDO $db)=>self::fetch($db,$id,true,$from['id'],true,null));
        PolicyFailure::check(self::selection($id,$r)===$from,'mapping_changed',409);
        $dest=$this->snapshot($c['destination_install'],static fn(PDO $db)=>self::fetch($db,$id,false,$to['id'],true,$from));
        PolicyFailure::check(self::selection($id,$dest)===$to,'mapping_changed',409);
        if ($id==='C017') {
            // A matching date or similar text alone cannot authorise a change of location.
            PolicyFailure::check($r['origin']===$dest['origin'] && $r['destination']===$dest['destination'],'missing_mapping',409);
        }
        if (isset($from['match'])) {
            PolicyFailure::check(hash_equals($from['match'],$to['match']??''),'missing_mapping',409);
            if ($id==='C068' || $id==='C330') {
                PolicyFailure::check(preg_match('/^[A-HJ-NPR-Z0-9]{17}$/D',strtoupper(trim($r['identityKey'])))===1,'invalid_vin',409);
            }
        }
        $facts=isset(ScheduleReview::PLANS[$id])?ScheduleReview::values($id,$p,$c,$r,$dest):self::schedule($id,$p,$c,$r,$dest);
        $bindings=$local=[];
        $scope=array_intersect_key($c,array_flip(['purpose','source_install','destination_install','source_business','source_site']));
        $handoff=in_array('handoff',$entry['policies'],true);
        $private=in_array('private',$entry['policies'],true);
        $payload=[];
        foreach ($fields as $key) {
            if (str_ends_with($key,'_ref')) {
                $subject=$r[$key]??null;
                PolicyFailure::check(is_string($subject) && $subject!=='','missing_mapping',409);
                $value=hash_hmac('sha256',MiningContract::canonical([$scope,$p['revision'],$key,$subject,$r['id']]),MiningContract::epoch());
                $class=$handoff?($key==='site_ref'?'route':'consignment'):($private?'alias':'document');
                $bindings[$key]=['origin'=>'source','class'=>$class];
                if ($private) {
                    $bindings[$key]['as_alias']=true;
                    $c['alias_bindings'][$key]=compact('subject','value')+$scope+['active'=>true,'expires_at'=>$p['expiresAt']];
                }
                $payload[$key]=$value;
            } elseif ($key==='vehicle_type') {
                // The matched fleet booking proves its own vehicle class. Never infer it from transmission.
                $bindings[$key]=['class'=>'service','origin'=>'local','values'=>['sedan','wagon','suv','ute','van','ev_hatch','minibus']];
                $local[$key]=['authority'=>$c['destination_install'],'revision'=>$dest['vehicleVersion'],'value'=>$dest['vehicleClass']];
                $c['local_revisions'][$key]=$dest['vehicleVersion'];
            } elseif (in_array($key,['size_code','service_code','quantity','unit'],true)) {
                $bindings[$key]=['origin'=>'source']+match ($key) {
                    'quantity'=>['class'=>'quantity','unit'=>$facts['unit'],'scale'=>0],
                    'unit'=>['class'=>'unit','values'=>[$facts['unit']]],
                    default=>['class'=>'service','values'=>[$facts[$key]]],
                };
                $payload[$key]=$facts[$key];
            } elseif (str_ends_with($key,'_date')) {
                $bindings[$key]=['class'=>'date','origin'=>'source'];
                $payload[$key]=$r['day'];
            } else {
                $bindings[$key]=['class'=>in_array('end_at',$fields,true)?'window':'instant','origin'=>'source'];
                $payload[$key]=$facts[$key];
            }
        }
        $contract=FieldContract::fromDesign($entry,RouteCatalogue::types(),$bindings,$fields);
        return RoutePolicy::project($contract,$read,$c,$fields,$payload,$local)['source'];
    }

    private static function schedule(string $id,array $p,array $c,array $r,array $dest): array
    {
        if (in_array($id,['C013','C017'],true)) return [];
        if ($id==='C056' || $id==='C193') {
            $when=self::clock($r['day'],$p['approvedTime'],$c);
            $result=[$id==='C056'?'window_at':'due_at'=>self::instant($when)];
        } elseif ($id==='C185' || $id==='C191') {
            $zone=new DateTimeZone($c['zone']);
            $utc=static function(string $stamp) use ($zone): DateTimeImmutable {
                $dt=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z',$stamp,new DateTimeZone('UTC'));
                PolicyFailure::check($dt && $dt->format('Y-m-d\TH:i:s\Z')===$stamp,'invalid_instant',409);
                return $dt->setTimezone($zone);
            };
            $dep=$utc($dest['dep']);
            $arrival=$utc($dest['arr']);
            PolicyFailure::check($arrival>$dep && ($id==='C185'?$dep->format('Y-m-d')===$r['day']:
                $arrival->format('Y-m-d')===$r['day'] && $arrival<self::clock($r['day'],$r['starts'],$c)),'invalid_window',409);
            $when=$dep;
            $result=$id==='C185'?['pickup_at'=>self::instant($dep)]:['arrival_at'=>self::instant($arrival)];
        } elseif ($id==='C068' || $id==='C330') {
            $n=$dest['endMin'];
            $when=self::clock($dest['day'],sprintf('%02d:%02d',intdiv($n,60),$n%60),$c);
            $result=['due_at'=>self::instant($when)];
        } else {
            $chosen=$id==='C213'?$r:$dest;
            $when=self::clock($r['day'],$chosen['starts'],$c);
            $end=self::clock($r['day'],$chosen['ends'],$c);
            PolicyFailure::check($end>$when,'invalid_window',409);
            if ($id==='C322') {
                foreach (['startMin'=>$when,'endMin'=>$end] as $key=>$time) {
                    PolicyFailure::check($dest[$key]===(int)$time->format('H')*60+(int)$time->format('i'),'invalid_window',409);
                }
            }
            $result=['start_at'=>self::instant($when),'end_at'=>self::instant($end)];
        }
        PolicyFailure::check($when->getTimestamp()>time(),'window_passed',409);
        return $result;
    }
}
