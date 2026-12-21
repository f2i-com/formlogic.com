<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/** Only reviewed columns. No script, artwork, audio, contact or publishing content crosses the boundary. */
trait MediaQueries
{
    private static function receiver(PDO $db,string $id,array $b): array
    {
        return self::one($db,self::receiverSql($id),[$b['target']]);
    }

    private static function receiverSql(string $id): string
    {
        return match($id) {
            'C214','C244','C419'=>"SELECT version,opening_date,closing_date FROM productions
                WHERE id=? AND is_demo=0 AND status='draft'",
            'C241'=>"SELECT version,show_code FROM shows WHERE id=? AND status='active' AND is_demo=0",
            'C243'=>"SELECT s.version,s.service_code FROM services s WHERE s.id=? AND s.category='power'
                AND s.status='active' AND s.is_demo=0",
            'C247'=>"SELECT version,CAST(id AS TEXT) kit_ref,code FROM kits WHERE CAST(id AS TEXT)=? AND status='active' AND is_demo=0",
            'C248'=>"SELECT version,sku,quantity_unit FROM assets WHERE CAST(id AS TEXT)=? AND status='active' AND is_demo=0",
            'C252'=>"SELECT version,unit_label FROM products WHERE id=? AND status='active' AND is_demo=0",
            'C254'=>"SELECT l.version,l.id line_ref,l.revision_no FROM lines l JOIN scripts s ON s.id=l.script_id
                WHERE l.id=? AND l.status IN ('recorded','approved') AND s.status IN ('in_review','approved','pickup_required')
                AND s.is_demo=0 AND l.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM pickups x WHERE x.line_id=l.id AND x.status IN ('open','recorded'))",
            'C255','C428'=>"SELECT version FROM rooms WHERE id=? AND status='active' AND is_demo=0",
            'C256'=>"SELECT version,id site_ref,content_due_date FROM sites WHERE id=? AND status='collecting' AND is_demo=0",
            'C257','C424'=>"SELECT version,id project_ref,start_date,delivery_due_date FROM projects WHERE id=? AND status='active' AND is_demo=0",
            'C258'=>"SELECT version,profile_code frame_type FROM profiles WHERE id=? AND status='active' AND is_demo=0",
            'C261','C344','C421'=>"SELECT j.version,j.width_mm,j.height_mm FROM jobs j JOIN clients c ON c.id=j.client_id
                WHERE j.id=? AND j.status='draft' AND c.status='active' AND j.is_demo=0 AND c.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM tickets t WHERE t.job_id=j.id AND t.status<>'cancelled')",
            'C262'=>"SELECT e.version,e.id episode_ref FROM episodes e JOIN shows s ON s.id=e.show_id
                WHERE e.id=? AND e.status='active' AND e.stage='editing' AND e.published_at='' AND s.status='active'
                AND s.is_demo=0 AND e.is_demo=0",
            'C429'=>"SELECT version,target_lang_code language_code FROM languages WHERE id=? AND status='active' AND is_demo=0",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
    }

    private static function source(PDO $db,string $id,array $b): array
    {
        $args=[$b['record']];
        if (in_array($id,['C214','C241','C247','C254','C258','C262','C344','C421','C429'],true)) {
            $args[]=$b['related']??null;
        }
        return self::one($db,self::sourceSql($id),$args);
    }

    private static function sourceSql(string $id): string
    {
        return match($id) {
            'C214'=>"SELECT r.version,r.id recital_ref,p.id slot_ref,p.version related_version,r.recital_date day,r.start_time
                FROM recitals r JOIN performances p ON p.recital_id=r.id JOIN works w ON w.id=p.work_id
                WHERE r.id=? AND p.id=? AND r.status='programme_locked' AND p.status='scheduled' AND w.status='active'
                AND r.is_demo=0 AND p.is_demo=0 AND w.is_demo=0 AND p.duration_sec>0 AND p.slot_order=1
                AND NOT EXISTS (SELECT 1 FROM performances x WHERE x.recital_id=r.id AND x.slot_order<=p.slot_order
                    AND x.status<>'cancelled' AND x.id<>p.id)",
            'C241'=>"SELECT s.version,s.id show_ref,s.show_code,b.id slot_ref,b.version related_version,b.broadcast_date day,
                b.start_time,b.end_time,b.duration_mins duration_min FROM shows s JOIN slots b ON b.show_id=s.id
                JOIN studios u ON u.id=b.studio_id WHERE s.id=? AND b.id=? AND b.status='scheduled' AND s.status='active'
                AND s.is_demo=0 AND u.is_demo=0 AND b.is_demo=0 AND u.status='active'",
            'C243'=>"SELECT a.version,a.start_pitch_id pitch_ref,a.applicant_id exhibitor_ref,e.bump_in_date day,a.bump_in_slot start_time
                FROM allocations a JOIN applicants c ON c.id=a.applicant_id AND c.event_id=a.event_id
                JOIN events e ON e.id=a.event_id JOIN pitches p ON p.id=a.start_pitch_id AND p.event_id=e.id
                JOIN allocation_pitches x ON x.allocation_id=a.id AND x.pitch_id=p.id AND x.event_id=e.id AND x.is_active=1
                WHERE a.id=? AND a.status='active' AND a.pitch_span=1 AND a.start_seq=a.end_seq AND p.sequence_no=a.start_seq
                AND a.compliance_verified=1 AND a.service_gap_count=0 AND a.allocated_power_amps>0
                AND c.status='approved' AND p.status='active' AND e.status='allocated' AND p.power_amps>=a.allocated_power_amps
                AND a.is_demo=0 AND c.is_demo=0 AND e.is_demo=0 AND p.is_demo=0 AND x.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM allocation_pitches y WHERE y.pitch_id=p.id AND y.allocation_id<>a.id AND y.is_active=1)",
            'C244'=>"SELECT s.version,s.id show_ref,s.venue_id venue_ref,s.show_date day,s.doors_time,s.set_time start_time
                FROM shows s JOIN venues v ON v.id=s.venue_id WHERE s.id=? AND s.status='confirmed' AND v.status='active'
                AND s.is_demo=0 AND v.is_demo=0",
            'C247'=>"SELECT b.version,b.id booking_ref,b.party_date day,a.onsite_start_min start_min,a.onsite_end_min end_min,
                a.version related_version,p.prop_code FROM bookings b JOIN prop_allocations a ON a.booking_id=b.id AND a.party_date=b.party_date
                JOIN props p ON p.id=a.prop_id WHERE b.id=? AND a.id=? AND b.status='confirmed' AND b.confirmed_at<>''
                AND a.allocation_status='reserved' AND a.qty_reserved=1 AND p.status='active' AND p.quantity_total>=1
                AND a.onsite_start_min=b.start_min-b.setup_mins AND a.onsite_end_min=b.end_min+b.packdown_mins
                AND b.is_demo=0 AND a.is_demo=0 AND p.is_demo=0",
            'C248'=>"SELECT q.version,q.id equipment_ref,q.item_code,q.unit_label,e.id event_ref,e.event_date day,
                e.bump_in_time start_time,e.packdown_time end_time,e.bump_in_min start_min,e.packdown_min end_min
                FROM equipment q JOIN events e ON e.id=q.event_id JOIN booths b ON b.id=e.booth_id
                WHERE q.id=? AND q.status='active' AND q.pack_stage='to_pack' AND q.quantity=1 AND e.status IN ('confirmed','ready')
                AND b.status='active' AND e.start_min>=e.bump_in_min AND e.end_min<=e.packdown_min AND e.start_min<e.end_min
                AND q.is_demo=0 AND e.is_demo=0 AND b.is_demo=0",
            'C252'=>"SELECT t.version,t.id ticket_ref,p.id proof_ref,r.id revision_ref,t.quantity,t.unit_label unit,
                t.released_checksum FROM tickets t JOIN revisions r ON r.id=t.revision_id AND r.proof_id=t.proof_id
                AND r.job_id=t.job_id AND r.client_id=t.client_id JOIN proofs p ON p.id=t.proof_id AND p.job_id=t.job_id
                AND p.client_id=t.client_id JOIN jobs j ON j.id=t.job_id AND j.client_id=t.client_id JOIN clients c ON c.id=j.client_id
                JOIN decisions d ON d.revision_id=r.id AND d.proof_id=p.id AND d.job_id=j.id AND d.client_id=c.id
                WHERE t.id=? AND t.status='queued' AND p.status='approved' AND r.status='approved' AND d.decision_type='approved'
                AND d.decided_at<>'' AND r.approved_at<>'' AND j.status IN ('approved_for_print','in_production') AND c.status='active'
                AND p.approved_revision_id=r.id AND p.current_revision_no=r.revision_no AND p.approved_revision_no=r.revision_no
                AND d.revision_no=r.revision_no AND t.released_revision_no=r.revision_no AND t.released_checksum=r.file_checksum
                AND d.revision_checksum=r.file_checksum AND p.approved_checksum=r.file_checksum AND r.file_checksum<>''
                AND t.quantity>0 AND t.quantity=r.quantity AND t.quantity=j.quantity AND t.unit_label=j.unit_label
                AND t.width_mm=r.width_mm AND t.height_mm=r.height_mm AND t.bleed_mm=r.bleed_mm
                AND p.is_demo=0 AND t.is_demo=0 AND r.is_demo=0 AND d.is_demo=0 AND j.is_demo=0 AND c.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM decisions x WHERE x.revision_id=r.id AND x.decision_type='revoked')
                AND NOT EXISTS (SELECT 1 FROM revisions x WHERE x.proof_id=p.id AND x.revision_no>r.revision_no)",
            'C254'=>"SELECT t.version,t.source_cut_id cut_ref,m.id marker_ref,m.version related_version,t.due_date deadline
                FROM tasks t JOIN projects p ON p.id=t.project_id JOIN cuts c ON c.id=t.source_cut_id AND c.project_id=p.id
                JOIN markers m ON m.cut_id=c.id AND m.project_id=p.id AND m.timecode_ms=t.timecode_ms AND m.timecode_smpte=t.timecode_smpte
                WHERE t.id=? AND m.id=? AND t.department='sound' AND t.status IN ('todo','in_progress')
                AND t.timecode_ms>=0 AND t.timecode_ms<c.duration_ms AND c.status='in_review' AND p.status='active'
                AND m.category='audio' AND m.status='open' AND m.is_internal=0 AND t.is_demo=0 AND p.is_demo=0 AND c.is_demo=0 AND m.is_demo=0",
            'C255'=>"SELECT g.version,g.episode_id episode_ref,g.id segment_ref,g.duration_secs,e.record_date deadline
                FROM segments g JOIN episodes e ON e.id=g.episode_id JOIN shows s ON s.id=e.show_id
                WHERE g.id=? AND g.status='active' AND e.status='active' AND e.stage='pre_production' AND e.published_at=''
                AND s.status='active' AND g.is_demo=0 AND e.is_demo=0 AND s.is_demo=0",
            'C256'=>"SELECT d.version,d.id deliverable_ref,d.id||':'||d.version revision_ref,b.due_date deadline
                FROM deliverables d JOIN briefs b ON b.id=d.brief_id JOIN clients c ON c.id=b.client_id
                WHERE d.id=? AND d.status='approved' AND d.format_type='Digital' AND b.status='approved' AND c.status='active'
                AND d.is_demo=0 AND b.is_demo=0 AND c.is_demo=0",
            'C257'=>"SELECT b.version,b.id brief_ref,b.due_date FROM briefs b JOIN clients c ON c.id=b.client_id
                WHERE b.id=? AND b.status='in_design' AND c.status='active' AND b.start_date<=b.due_date AND b.is_demo=0 AND c.is_demo=0",
            'C258'=>"SELECT p.version,w.id work_ref,w.version related_version,w.width_mm width_qty,w.height_mm height_qty
                FROM placements p JOIN works w ON w.id=p.work_id AND w.artist_id=p.artist_id JOIN artists a ON a.id=w.artist_id
                JOIN exhibitions e ON e.id=p.exhibition_id WHERE p.id=? AND w.id=? AND w.status='available' AND p.status='active'
                AND p.offering_status='available' AND e.status IN ('planned','open') AND a.status='active'
                AND w.width_mm>0 AND w.height_mm>0 AND w.consignment_start_date<=e.opening_date
                AND (coalesce(w.consignment_end_date,'')='' OR w.consignment_end_date>=e.closing_date)
                AND p.is_demo=0 AND w.is_demo=0 AND a.is_demo=0 AND e.is_demo=0",
            'C261'=>"SELECT a.version,a.id artwork_ref,p.id position_ref,a.id||':'||a.revision_no revision_ref,
                a.width_mm,a.height_mm,o.artwork_due_date deadline FROM artwork a JOIN orders o ON o.id=a.order_id
                AND o.advertiser_id=a.advertiser_id AND o.issue_id=a.issue_id JOIN positions p ON p.id=o.position_id
                JOIN issues i ON i.id=o.issue_id JOIN advertisers c ON c.id=o.advertiser_id
                WHERE a.id=? AND a.status='submitted' AND a.submitted_at<>'' AND a.revision_no>0 AND o.status='confirmed'
                AND p.status='active' AND p.slot_geometry=o.slot_geometry AND i.status='open' AND c.status='active'
                AND a.width_mm=p.trim_width_mm AND a.height_mm=p.trim_height_mm AND o.artwork_due_date<=i.artwork_deadline
                AND a.is_demo=0 AND o.is_demo=0 AND p.is_demo=0 AND i.is_demo=0 AND c.is_demo=0",
            'C262'=>"SELECT d.version,m.id mix_ref,m.id||':'||m.version_no version_ref,m.version related_version,
                d.dispatched_at,d.delivery_date,m.file_checksum,m.deliverable_type FROM deliveries d
                JOIN delivery_items x ON x.delivery_id=d.id AND x.project_id=d.project_id JOIN mixes m ON m.id=x.mix_id
                AND m.track_id=x.track_id AND m.project_id=d.project_id AND m.deliverable_type=x.deliverable_type
                AND x.approved_version_no=m.version_no AND x.approved_checksum=m.file_checksum
                JOIN tracks t ON t.id=m.track_id AND t.project_id=m.project_id JOIN projects p ON p.id=m.project_id
                JOIN approvals a ON a.mix_id=m.id AND a.track_id=m.track_id AND a.project_id=m.project_id
                AND a.deliverable_type=m.deliverable_type AND a.version_no=m.version_no AND a.mix_checksum=m.file_checksum
                WHERE d.id=? AND m.id=? AND d.status='dispatched' AND d.finalised_at<>'' AND d.dispatched_at<>''
                AND d.exclude_raw_sessions=1 AND a.decision_type='approved' AND a.is_internal=0 AND a.decided_at<>''
                AND p.status='active' AND m.status='approved' AND m.approved_at<>'' AND t.status<>'archived' AND m.file_checksum<>''
                AND d.is_demo=0 AND x.is_demo=0 AND p.is_demo=0 AND t.is_demo=0 AND m.is_demo=0 AND a.is_demo=0",
            'C344'=>"SELECT d.version,d.id design_ref,r.id revision_ref FROM designs d JOIN orders o ON o.id=d.order_id
                AND o.active_design_id=d.id JOIN revisions r ON r.id=d.latest_revision_id AND r.design_id=d.id AND r.order_id=o.id
                JOIN approvals a ON a.order_id=o.id AND a.design_id=d.id AND a.revision_id=r.id AND a.revision_number=r.revision_number
                WHERE d.id=? AND r.id=? AND d.latest_revision_number=r.revision_number AND o.approved_revision_id=r.id
                AND o.approved_revision_number=r.revision_number AND o.status='design_approved' AND r.status='approved'
                AND a.decision='approved' AND a.is_active=1 AND coalesce(a.invalidated_at,'')='' AND coalesce(r.superseded_at,'')=''
                AND d.is_demo=0 AND o.is_demo=0 AND r.is_demo=0 AND a.is_demo=0",
            'C419'=>"SELECT a.version,s.id session_ref,s.room_id room_ref,s.session_date day,s.start_time,s.end_time,s.start_min,s.end_min
                FROM appearances a JOIN sessions s ON s.id=a.session_id JOIN speakers p ON p.id=a.speaker_id
                JOIN rooms r ON r.id=s.room_id JOIN tracks t ON t.id=s.track_id WHERE a.id=? AND a.status='confirmed'
                AND a.confirmed=1 AND p.status='active' AND r.status='active' AND t.status='active' AND s.status='published'
                AND s.published_at<>'' AND a.is_demo=0 AND s.is_demo=0 AND r.is_demo=0 AND p.is_demo=0 AND t.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM appearances x JOIN sessions y ON y.id=x.session_id
                    WHERE x.speaker_id=p.id AND x.id<>a.id AND x.status IN ('assigned','confirmed') AND y.session_date=s.session_date
                    AND y.status IN ('scheduled','published') AND y.start_min<s.end_min AND y.end_min>s.start_min)",
            'C421'=>"SELECT a.version,p.id revision_ref,l.id layout_ref,p.version related_version,l.width_mm,l.height_mm
                FROM approvals a JOIN events e ON e.id=a.event_id JOIN proofs p ON p.id=a.proof_id AND p.event_id=e.id
                AND p.layout_id=e.layout_id JOIN layouts l ON l.id=e.layout_id WHERE a.id=? AND p.id=? AND a.status='recorded'
                AND a.decision='approved' AND e.status='ready' AND p.id=e.approved_proof_id AND p.status='approved' AND l.status='active'
                AND a.artwork_ref=p.artwork_ref AND p.artwork_ref=e.approved_artwork_ref AND p.artwork_ref<>''
                AND a.proof_revision=p.revision_number AND e.approved_proof_revision=p.revision_number AND e.approved_at<>''
                AND a.is_demo=0 AND p.is_demo=0 AND e.is_demo=0 AND l.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM proofs x WHERE x.event_id=e.id AND x.revision_number>p.revision_number)",
            'C424'=>"SELECT e.version,s.id selection_ref FROM edits e JOIN selections s ON s.id=e.selection_id
                AND s.gallery_id=e.gallery_id AND s.preview_id=e.preview_id JOIN galleries g ON g.id=e.gallery_id
                JOIN previews p ON p.id=e.preview_id AND p.gallery_id=g.id WHERE e.id=? AND e.status='approved' AND g.status='locked'
                AND s.status='active' AND p.status='active' AND ((s.selection_tier='included' AND s.approval_status='included')
                OR (s.selection_tier='extra' AND s.approval_status='approved' AND s.approved_at<>''))
                AND e.is_demo=0 AND s.is_demo=0 AND p.is_demo=0 AND g.is_demo=0",
            'C428'=>"SELECT p.version,p.script_id script_ref,p.due_date deadline FROM pickups p
                JOIN scripts s ON s.id=p.script_id JOIN lines l ON l.id=p.line_id AND l.script_id=s.id
                WHERE p.id=? AND p.status='open' AND s.status='pickup_required' AND l.status='pickup_required'
                AND p.line_number=l.line_number AND p.line_revision_no=l.revision_no AND p.due_date<>''
                AND p.is_demo=0 AND s.is_demo=0 AND l.is_demo=0",
            'C429'=>"SELECT h.version,h.id chapter_ref,d.id revision_ref,d.version related_version,d.file_sha256
                FROM chapters h JOIN books b ON b.id=h.book_id JOIN deliveries d ON d.id=h.current_delivery_id
                AND d.book_id=b.id AND d.chapter_id=h.id AND d.version_no=h.current_version_no
                WHERE h.id=? AND d.id=? AND h.status='locked' AND b.status='delivered' AND b.delivered_at<>'' AND d.status='current'
                AND b.is_demo=0 AND h.is_demo=0 AND d.is_demo=0 AND EXISTS (SELECT 1 FROM passes p
                    WHERE p.chapter_id=h.id AND p.book_id=b.id AND p.pass_type='proofread' AND p.status='approved'
                    AND p.reviewed_delivery_id=d.id AND p.reviewed_version_no=d.version_no AND p.approved_at<>'' AND p.is_demo=0)
                AND NOT EXISTS (SELECT 1 FROM passes p WHERE p.chapter_id=h.id AND p.status NOT IN ('approved','archived'))",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
    }
}
