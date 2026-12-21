<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use PDO;

/** Code-only choices. Re-read and verify the entire bound row (including
 * eligibility predicates) before preparing or acknowledging a request. */
final class SupplementalChoices
{
    private static function source(string $id): string
    {
        return match ($id) {
            'C008'=>"SELECT c.id,c.version,c.run_ref code,c.garment_id garment_ref,c.due_ready_date day,c.cleaning_method method,g.version garmentVersion
                FROM cleaning_runs c JOIN garments g ON g.id=c.garment_id
                WHERE c.status='awaiting_cleaning' AND g.circulation_status='awaiting_cleaning'
                AND c.cleaning_method=g.cleaning_method AND c.due_ready_date<>'' AND c.is_demo=0 AND g.is_demo=0",
            'C019'=>"SELECT r.id,r.version,r.repair_code code,r.instrument_id instrument_ref,r.estimated_ready_date day,i.version assetVersion
                FROM repairs r JOIN instruments i ON i.id=r.instrument_id
                WHERE r.status IN ('logged','in_progress') AND i.status='in_repair'
                AND r.estimated_ready_date<>'' AND r.completed_date='' AND r.is_demo=0 AND i.is_demo=0",
            'C027'=>"SELECT a.id,v.version,v.visit_code||' / '||z.zone_code||' / '||a.id code,v.completed_date day,
                a.site_id site_ref,a.zone_id zone_ref,a.action_type,z.version zoneVersion,s.version siteVersion
                FROM actions a JOIN zones z ON z.id=a.zone_id AND z.site_id=a.site_id JOIN sites s ON s.id=a.site_id
                JOIN visits v ON v.id=a.visit_id AND v.site_id=s.id WHERE v.status='completed' AND v.completed_date<>''
                AND s.property_type='strata' AND s.status='active' AND z.status='active'
                AND a.is_demo=0 AND z.is_demo=0 AND s.is_demo=0 AND v.is_demo=0",
            'C051'=>"SELECT d.id,d.version,d.defect_no code,d.property_id property_ref,d.room_id room_ref,d.severity,r.version roomVersion
                FROM defects d JOIN rooms r ON r.id=d.room_id AND r.property_id=d.property_id
                WHERE r.status='active' AND d.status IN ('open','reopened') AND d.is_demo=0 AND r.is_demo=0",
            'C087','C332'=>"SELECT i.id,i.version,h.report_number||' / '||i.id code,i.property_id property_ref,i.fixture_id fixture_ref,
                i.agent_recorded_at stamp,h.issued_at issued,i.condition_rating rating,h.version reportVersion,f.version fixtureVersion
                FROM inspection_items i JOIN inspections h ON h.id=i.inspection_id AND h.property_id=i.property_id
                JOIN fixtures f ON f.id=i.fixture_id AND f.room_id=i.room_id AND f.property_id=i.property_id
                WHERE i.text_locked=1 AND h.status='finalised' AND f.status='active' AND i.agent_recorded_at<>''
                AND h.issued_at<>'' AND h.finalised_at<>'' AND i.condition_rating IN ('damaged','missing_inoperable')
                AND i.is_demo=0 AND f.is_demo=0 AND h.is_demo=0",
            'C093'=>"SELECT id,version,stay_code code,property_id property_ref,id stay_ref,check_out day FROM stays
                WHERE status='confirmed' AND check_in<check_out AND is_demo=0",
            'C095'=>"SELECT length(l.id)||'-'||l.id||d.id id,h.version,h.property_code||' / '||p.sku code,
                h.id property_ref,p.id piece_ref,l.room_id room_ref,p.sku,d.scheduled_date day,p.version pieceVersion
                FROM placements l JOIN properties h ON h.id=l.property_id JOIN rooms r ON r.id=l.room_id AND r.property_id=h.id
                JOIN pieces p ON p.id=l.piece_id JOIN deliveries d ON d.property_id=h.id AND d.scheduled_date=h.install_date
                WHERE h.status='reserved' AND l.status='reserved' AND l.conflict_flagged=0 AND p.status='active'
                AND d.status='scheduled' AND l.is_demo=0 AND h.is_demo=0 AND r.is_demo=0 AND p.is_demo=0 AND d.is_demo=0",
            'C096'=>"SELECT id,version,booking_number code,id booking_ref,check_in_date start,check_out_date end,
                adults+children people FROM bookings WHERE status IN ('confirmed','checked_in') AND is_demo=0",
            'C097'=>"SELECT id,version,'Task '||id code,room_id room_ref,due_date day FROM cleaning_tasks
                WHERE status IN ('pending','in_progress') AND task_type IN ('checkout_turnover','midstay_linen') AND is_demo=0",
            'C106'=>"SELECT id,version,ticket_code code,id ticket_ref,pickup_window_end end FROM tickets
                WHERE status IN ('stored','partially_collected') AND remaining_count>0 AND is_demo=0",
            'C118'=>"SELECT s.id,s.version,s.shift_ref code,p.id pitch_ref,p.pitch_code pitch,s.service_date day,s.start_time,p.version pitchVersion
                FROM shifts s JOIN pitches p ON p.id=s.pitch_id WHERE s.status='planned' AND p.status='active'
                AND s.is_demo=0 AND p.is_demo=0",
            'C143'=>"SELECT id,version,batch_code code,id batch_ref,available_qty remaining,botanical_name_snapshot species
                FROM batches WHERE stage='saleable' AND available_qty>0 AND botanical_name_snapshot<>'' AND is_demo=0",
            'C182'=>"SELECT s.id,s.version,s.stay_code code,s.pet_id pet_ref,s.id stay_ref,s.check_in_date start,s.check_out_date end,p.version petVersion
                FROM stays s JOIN pets p ON p.id=s.pet_id AND p.owner_id=s.owner_id
                WHERE s.status IN ('booked','checked_in') AND p.status='active' AND s.is_demo=0 AND p.is_demo=0",
            'C207'=>"SELECT id,version,request_code code,look_id look_ref,approved_date day FROM requests
                WHERE status='client_approved' AND approved_date<>'' AND look_id<>'' AND is_demo=0",
            'C211'=>"SELECT f.id,f.version,f.fitting_code code,f.commission_id commission_ref,f.fitting_date day,c.target_collection_date lastDay,c.version commissionVersion
                FROM fittings f JOIN commissions c ON c.id=f.commission_id AND c.client_id=f.client_id
                WHERE f.status='needs_adjustments' AND c.status IN ('in_tailoring','fitting_ready')
                AND f.is_demo=0 AND c.is_demo=0",
            'C222'=>"SELECT f.id,f.version,f.fixture_code code,f.team_id team_ref,f.id fixture_ref,f.fixture_date day,t.team_code team,t.version teamVersion
                FROM fixtures f JOIN teams t ON t.id=f.team_id WHERE t.status='active' AND f.status IN ('scheduled','squad_published')
                AND f.is_demo=0 AND t.is_demo=0",
            'C320'=>"SELECT h.id,m.version,h.handover_code code,h.move_id move_ref,h.id handover_ref,
                h.exceptions_json exceptions,l.load_seq sequence,l.version loadVersion
                FROM handovers h JOIN moves m ON m.id=h.move_id JOIN loading_checklist l ON l.move_id=m.id
                WHERE m.status='completed' AND h.signed_by_name<>'' AND h.damaged_items_count=1 AND h.missing_items_count=0
                AND l.status='damaged' AND h.is_demo=0 AND m.is_demo=0 AND l.is_demo=0",
            'C338'=>"SELECT id,version,stay_ref code,id stay_ref,check_out_date day FROM stays
                WHERE status IN ('confirmed','checked_in') AND check_in_date<check_out_date AND is_demo=0",
            // Validate the whole retreat together. Never disclose a subgroup by dropping mismatches.
            'C103'=>"SELECT r.id,r.version,r.retreat_code code,r.id retreat_ref,r.start_date day,r.end_date until,
                COUNT(*) beds,json_group_array(json_array(a.id,a.version,g.id,g.version,m.id,m.version,m.capacity,
                    a.bed_label)) roster
                FROM retreats r JOIN assignments a ON a.retreat_id=r.id JOIN rooms m ON m.id=a.room_id AND m.retreat_id=r.id
                JOIN guests g ON g.id=a.guest_id AND g.retreat_id=r.id
                WHERE r.status='active' AND r.start_date<r.end_date AND r.is_demo=0 AND a.is_demo=0 AND g.is_demo=0 AND m.is_demo=0
                AND g.status='registered' AND m.status='active' AND m.accommodation_type='shared_bunk'
                AND a.check_in_date=r.start_date AND a.check_out_date=r.end_date AND trim(a.bed_label)<>''
                AND m.capacity>=(SELECT COUNT(*) FROM assignments q WHERE q.room_id=m.id)
                GROUP BY r.id HAVING COUNT(*) BETWEEN 5 AND 9999 AND COUNT(*)=COUNT(DISTINCT g.id)
                AND COUNT(*)=COUNT(DISTINCT json_array(m.id,lower(trim(a.bed_label))))
                AND COUNT(*)=(SELECT COUNT(*) FROM assignments q WHERE q.retreat_id=r.id)",
            'C341'=>"SELECT s.id,s.version,s.session_code code,s.id session_ref,s.session_date day,s.start_time,COUNT(*) portions,
                r.version retreatVersion,group_concat(e.id||':'||e.version||':'||g.version) enrolments
                FROM sessions s JOIN retreats r ON r.id=s.retreat_id JOIN enrolments e ON e.session_id=s.id AND e.retreat_id=s.retreat_id
                JOIN guests g ON g.id=e.guest_id AND g.retreat_id=e.retreat_id
                WHERE r.status='active' AND s.category='meal' AND s.status='scheduled' AND e.status='enrolled'
                AND s.session_date BETWEEN r.start_date AND r.end_date AND g.status IN ('registered','checked_in')
                AND s.is_demo=0 AND e.is_demo=0 AND g.is_demo=0 AND r.is_demo=0 GROUP BY s.id
                HAVING COUNT(*)=COUNT(DISTINCT g.id) AND COUNT(*)>=5 AND COUNT(*)<=s.capacity",
            'C351'=>"SELECT id,version,sku code FROM arrangements WHERE status='active' AND is_demo=0",
            'C397'=>"SELECT length(r.id)||'-'||r.id||p.id id,r.version,r.return_code||' / '||p.piece_code code,
                r.return_date day,r.returned_piece_ids_json pieces,p.id piece,p.version pieceVersion,p.sample_id sample_ref
                FROM returns r JOIN loan_items i ON i.loan_id=r.loan_id JOIN sample_pieces p ON p.id=i.sample_piece_id
                JOIN loans h ON h.id=i.loan_id AND h.sample_id=p.sample_id WHERE r.status='recorded'
                AND i.status='returned' AND i.returned_date=r.return_date AND p.status IN ('in_showroom','repair_cleaning')
                AND r.is_demo=0 AND h.is_demo=0 AND p.is_demo=0 AND i.is_demo=0",
            'C400'=>"SELECT p.id,p.version,p.slot_code code,r.recital_date day,r.start_time,p.duration_sec,r.version recitalVersion
                FROM performances p JOIN recitals r ON r.id=p.recital_id WHERE p.status='scheduled' AND p.duration_sec>0
                AND r.status='programme_locked' AND p.is_demo=0 AND r.is_demo=0",
            'C416'=>"SELECT s.id,s.version,s.snapshot_code code,s.id event_ref,s.confirmed_guests guests,a.event_date day,
                a.version eventVersion,s.checksum_sha256 checksum FROM venue_snapshots s JOIN settings a ON a.id=1
                WHERE s.status='issued' AND s.is_demo=0 AND s.confirmed_guests>=5
                AND s.rowid=(SELECT MAX(rowid) FROM venue_snapshots WHERE is_demo=0)
                AND s.confirmed_guests=(SELECT COUNT(*) FROM guests WHERE status='active' AND rsvp_status='confirmed' AND is_demo=0)",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
    }

    private static function target(string $id): string
    {
        return match ($id) {
            'C008','C397'=>"SELECT id,version,service_code code,category FROM services WHERE status='active' AND is_demo=0",
            'C019'=>"SELECT id,version,asset_code code FROM machines WHERE status IN ('active','in_maintenance') AND is_demo=0",
            'C027','C051','C332'=>"SELECT id,version,building_code code FROM buildings WHERE status='active' AND is_demo=0",
            'C087'=>"SELECT id,version,room_code code FROM rooms WHERE status='active' AND is_demo=0",
            'C093'=>"SELECT id,version,property_code code FROM properties WHERE status='active' AND is_demo=0",
            'C095'=>"SELECT length(a.id)||'-'||a.id||i.id id,a.version,a.appointment_code||' / '||i.sku code,
                a.scheduled_date day,a.time_window slot,i.sku,i.version itemVersion,o.version orderVersion
                FROM appointments a JOIN orders o ON o.id=a.order_id JOIN items i ON i.order_id=o.id
                WHERE a.appointment_type='primary_delivery' AND a.status='scheduled' AND o.status='scheduled' AND o.access_confirmed=1
                AND i.status IN ('arrived','loaded') AND i.qty=1 AND a.is_demo=0 AND o.is_demo=0 AND i.is_demo=0",
            'C096'=>"SELECT o.id,o.version,o.operator_code code FROM operators o WHERE o.status='active' AND o.is_demo=0
                AND EXISTS(SELECT 1 FROM listings l WHERE l.operator_id=o.id AND l.status='active' AND l.needs_info_update=0 AND l.is_demo=0)",
            'C097'=>"SELECT i.id,p.version,h.property_code||' / '||p.pack_code||' / '||i.sku_code code,p.pickup_date day,i.sku_code sku,
                i.qty_delivered-i.qty_collected remaining,h.version propertyVersion,t.version skuVersion
                FROM pack_lines i JOIN packs p ON p.id=i.pack_id JOIN properties h ON h.id=p.property_id
                JOIN linen_types t ON t.id=i.linen_type_id AND i.sku_code=t.sku_code
                WHERE p.status='delivered' AND h.status='active' AND t.status='active' AND i.qty_delivered>i.qty_collected
                AND i.is_demo=0 AND p.is_demo=0 AND h.is_demo=0 AND t.is_demo=0",
            'C106'=>"SELECT id,version,bin_code code FROM locations WHERE status='active' AND is_demo=0",
            'C118'=>"SELECT a.id,a.version,a.allocation_code||' / '||p.pitch_code code,p.pitch_code pitch,e.bump_in_date setup,a.bump_in_slot slot,
                e.event_date day,r.requested_amps amps,e.version eventVersion,r.version requirementVersion,p.version pitchVersion,b.version applicantVersion
                FROM allocations a JOIN events e ON e.id=a.event_id JOIN applicants b ON b.id=a.applicant_id AND b.event_id=e.id
                JOIN requirements r ON r.applicant_id=b.id AND r.event_id=e.id
                JOIN allocation_pitches m ON m.allocation_id=a.id AND m.event_id=e.id AND m.is_active=1
                JOIN pitches p ON p.id=m.pitch_id AND p.event_id=e.id
                WHERE a.status='active' AND e.status='allocated' AND b.status='approved' AND r.status='active'
                AND r.req_type='power' AND r.provision_status='matched' AND p.status='active' AND r.requested_amps>0
                AND b.requested_power_amps=r.requested_amps AND a.pitch_span=1 AND a.start_pitch_id=p.id
                AND a.allocated_power_amps>=r.requested_amps AND p.power_amps>=r.requested_amps
                AND a.is_demo=0 AND b.is_demo=0 AND r.is_demo=0 AND p.is_demo=0 AND e.is_demo=0 AND m.is_demo=0",
            'C143'=>"SELECT id,version,species_code code,botanical_name species FROM species WHERE status='active' AND is_demo=0",
            'C182'=>"SELECT s.id,s.version,p.pet_code||' / '||s.style_code code,s.style_code style,p.version petVersion
                FROM styles s JOIN pets p ON p.id=s.pet_id AND p.client_id=s.client_id
                WHERE p.status='active' AND s.status='active' AND p.is_demo=0 AND s.is_demo=0",
            'C207'=>"SELECT id,version,sample_code code FROM samples WHERE status='in_showroom' AND is_demo=0",
            'C211'=>"SELECT g.id,g.version,g.garment_code||' / '||s.service_code code,s.service_code service,g.due_date due,s.version serviceVersion
                FROM garments g JOIN services s ON s.id=g.service_id WHERE g.status IN ('pinned','in_alteration','awaiting_fitting')
                AND s.status='active' AND g.is_demo=0 AND s.is_demo=0",
            'C222'=>"SELECT i.id,i.version,i.item_code code,t.team_code team,t.version teamVersion FROM stock i JOIN teams t ON t.id=i.team_id
                WHERE i.status='available' AND t.status='active' AND i.is_demo=0 AND t.is_demo=0",
            'C320'=>"SELECT id,version,docket_number code FROM deliveries WHERE status='open' AND damaged_cartons>0 AND is_demo=0",
            'C338'=>"SELECT p.id,p.version,p.position_code code,p.capacity_slots-(
                SELECT COUNT(*) FROM bags b WHERE b.position_id=p.id AND b.status='stored') free
                FROM positions p WHERE p.status='active' AND p.is_demo=0 AND free>0",
            'C103'=>"SELECT x.id,x.version,x.block_ref||' / '||r.room_code code,x.start_date day,x.end_date until,
                r.version roomVersion,COUNT(*) capacity,json_group_array(json_array(b.id,b.version)) inventory
                FROM room_blocks x JOIN rooms r ON r.id=x.room_id JOIN beds b ON b.room_id=r.id
                WHERE x.block_type='private_group' AND x.status='active' AND x.released_at='' AND x.is_demo=0
                AND julianday(x.end_date)-julianday(x.start_date)=x.nights_count AND r.room_type='mixed_dorm'
                AND r.status='active' AND r.is_demo=0 AND b.status='active' AND b.is_demo=0 AND b.turnover_status='ready'
                AND NOT EXISTS (SELECT 1 FROM allocations a WHERE a.room_id=r.id AND a.status IN ('allocated','checked_in')
                    AND a.start_date<x.end_date AND a.end_date>x.start_date)
                AND NOT EXISTS (SELECT 1 FROM room_blocks y WHERE y.room_id=r.id AND y.id<>x.id AND y.status='active'
                    AND y.start_date<x.end_date AND y.end_date>x.start_date)
                GROUP BY x.id HAVING COUNT(*)>=5",
            'C341'=>"SELECT id,version,booking_ref code,service_date day,sitting_time sitting,party_size size
                FROM dining_groups WHERE status='open' AND is_frozen=0 AND is_demo=0",
            'C351'=>"SELECT id,version,variety_code code FROM varieties WHERE status='active' AND is_demo=0",
            'C400'=>"SELECT id,version,asset_tag code,instrument_type instrument FROM instruments
                WHERE status='available' AND instrument_type<>'' AND is_demo=0",
            'C416'=>"SELECT s.id,s.version,s.session_code code,s.session_date day,h.capacity_people capacity,h.version roomVersion
                FROM sessions s JOIN spaces h ON h.id=s.space_id WHERE s.status='scheduled' AND h.status='active'
                AND h.is_demo=0 AND s.is_demo=0",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
    }

    private static function read(PDO $db,string $id,bool $source,string $key,bool $exact): array
    {
        $sql=$source?self::source($id):self::target($id);
        $q=$db->prepare("SELECT * FROM ($sql) p WHERE version>0 AND CAST(id AS TEXT)".($exact?'=? LIMIT 2':'>? ORDER BY CAST(id AS TEXT) LIMIT 51'));
        $q->execute([$key]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['id']=(string)$r['id'];
            $r['code']=trim((string)$r['code']);
            // Older SQLite has no aggregate ORDER BY. Canonicalise related revisions before signing.
            if ($id==='C103' && $exact) {
                $group=$source?'roster':'inventory';
                $members=json_decode($r[$group],true,16,JSON_THROW_ON_ERROR);
                usort($members,static fn(array $a,array $b): int=>strcmp((string)$a[0],(string)$b[0]));
                $r[$group]=$members;
            }
        }
        if (!$exact) return $rows;
        PolicyFailure::check(count($rows)===1 && $rows[0]['id']===$key,'mapping_changed',409);
        return $rows[0];
    }

    private static function seal(string $id,array $row,bool $source): array
    {
        $binding=hash_hmac('sha256',MiningContract::canonical([$id,$source,$row]),MiningContract::epoch());
        return ['id'=>$row['id'],'version'=>$row['version'],'code'=>$row['code'],'binding'=>$binding];
    }

    public static function rows(PDO $db,string $id,bool $source,string $key,bool $exact,?array $from): array
    {
        PolicyFailure::check(SupplementalInbox::supports($id) && ($source || $from!==null),'missing_mapping',409);
        $row=self::read($db,$id,$source,$key,$exact);
        if ($exact) return self::seal($id,$row,$source);
        return array_map(static fn(array $r)=>['id'=>$r['id'],'version'=>$r['version'],'code'=>$r['code'],
            'label'=>$r['day']??($source?'Verify source':'Confirm destination')],$row);
    }

    public static function resolve(PDO $db,string $id,array $match,bool $source): array
    {
        $row=self::read($db,$id,$source,$match['id'],true);
        PolicyFailure::check(self::seal($id,$row,$source)===$match,'mapping_changed',409);
        return $row;
    }
}
