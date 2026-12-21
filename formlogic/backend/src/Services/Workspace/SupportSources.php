<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/** Explicit source projections. Only the reviewed bindings in SupportReader may leave the source. */
trait SupportSources
{
    private static function source(PDO $db,string $id,array $c): array
    {
        $sql=match ($id) {
            'C066'=>"SELECT r.round_id AS route_ref,m.id AS miss_ref,r.run_date AS delivery_date FROM misses m
                JOIN run_drops x ON x.id=m.run_drop_id AND x.run_id=m.run_id AND x.household_id=m.household_id
                  AND x.subscription_id=m.subscription_id AND x.title_id=m.title_id
                JOIN runs r ON r.id=x.run_id JOIN rounds t ON t.id=r.round_id
                WHERE m.id=? AND m.version=? AND m.resolution='pending' AND m.resolved_at IS NULL AND x.drop_status='missed'
                  AND m.miss_date=r.run_date AND r.status='dispatched' AND t.status='active'
                  AND m.is_demo=0 AND x.is_demo=0 AND r.is_demo=0 AND t.is_demo=0",
            'C090'=>"SELECT c.id AS callback_ref,c.listing_id AS listing_ref FROM callbacks c
                JOIN attendances a ON a.id=c.attendance_id AND a.listing_id=c.listing_id AND a.inspection_id=c.inspection_id AND a.visitor_id=c.visitor_id
                JOIN inspections i ON i.id=a.inspection_id AND i.listing_id=c.listing_id JOIN visitors v ON v.id=c.visitor_id
                JOIN listings l ON l.id=c.listing_id
                WHERE c.id=? AND c.version=? AND c.status='pending' AND c.attempt_count=0 AND a.status='checked_in'
                  AND a.contact_opt_in=1 AND v.global_do_not_contact=0 AND v.status='active' AND l.status='active'
                  AND i.status IN ('open','closed') AND a.contact_preference=c.channel AND c.channel<>'no_contact'
                  AND (a.declined_at IS NULL OR a.reopted_in_at>a.declined_at)
                  AND c.is_demo=0 AND a.is_demo=0 AND i.is_demo=0 AND v.is_demo=0 AND l.is_demo=0",
            'C172'=>"SELECT e.stop_id AS stop_ref,e.exception_reason AS exception_code FROM exceptions e
                JOIN stops s ON s.id=e.stop_id AND s.customer_id=e.customer_id JOIN customers a ON a.id=s.customer_id
                WHERE e.id=? AND e.version=? AND e.status='recorded' AND e.resolution_status='open' AND s.status='missed'
                  AND a.status='active' AND e.is_demo=0 AND s.is_demo=0 AND a.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM retries r WHERE r.exception_id=e.id AND r.status IN ('scheduled','completed'))",
            'C200'=>"SELECT b.room_id AS room_ref,x.resource_id AS equipment_ref,b.booking_date AS day,b.start_min,b.end_min
                FROM bookings b JOIN rooms r ON r.id=b.room_id JOIN practitioners p ON p.id=b.practitioner_id
                JOIN booking_resources x ON x.booking_id=b.id JOIN resources e ON e.id=x.resource_id
                WHERE b.id=? AND b.version=? AND b.status='confirmed' AND r.status='available' AND p.status='active'
                  AND e.status='available' AND (e.is_portable=1 OR e.home_room_id=r.id)
                  AND (e.calibration_due_date IS NULL OR e.calibration_due_date='' OR e.calibration_due_date>=b.booking_date)
                  AND b.is_demo=0 AND x.is_demo=0 AND p.is_demo=0 AND e.is_demo=0 AND r.is_demo=0
                  AND 1=(SELECT COUNT(*) FROM booking_resources m WHERE m.booking_id=b.id)",
            'C239'=>"SELECT s.id AS session_ref,s.space_id AS room_ref,s.session_date AS day,s.start_min,s.end_min,s.start_time,s.end_time
                FROM sessions s JOIN spaces r ON r.id=s.space_id JOIN groups g ON g.id=s.group_id
                WHERE s.id=? AND s.version=? AND s.status='scheduled' AND r.has_av=1 AND r.status='active' AND g.status='active'
                  AND s.is_demo=0 AND r.is_demo=0 AND g.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM closures x WHERE x.status='active' AND x.closure_date=s.session_date
                    AND (x.space_id=r.id OR x.space_id IS NULL) AND x.start_min<s.end_min AND x.end_min>s.start_min)",
            'C250'=>"SELECT s.screen_id AS screen_ref,s.id AS screening_ref,s.screening_date AS day,s.start_minute AS start_min,
                    s.end_minute AS end_min,s.start_time FROM screenings s JOIN screens r ON r.id=s.screen_id JOIN films f ON f.id=s.film_id
                WHERE s.id=? AND s.version=? AND s.status IN ('scheduled','on_sale') AND r.status='active' AND f.status='active'
                  AND s.runtime_min>0 AND s.end_minute=s.start_minute+s.runtime_min AND s.buffer_end_minute>=s.end_minute
                  AND s.is_demo=0 AND r.is_demo=0 AND f.is_demo=0",
            // Reviews have no version. Bind the immutable decision ID to the current accepted asset version.
            'C265'=>"SELECT v.site_id AS site_ref,a.id AS revision_ref,v.id AS decision_ref,v.created_at AS reviewed_at
                FROM reviews v JOIN assets a ON a.id=v.asset_id AND a.site_id=v.site_id AND a.page_id=v.page_id
                    AND a.section_id=v.section_id AND a.request_id=v.request_id
                JOIN requests r ON r.id=a.request_id AND r.accepted_asset_id=a.id AND r.site_id=a.site_id AND r.page_id=a.page_id
                JOIN pages p ON p.id=a.page_id AND p.site_id=a.site_id JOIN sections t ON t.id=a.section_id AND t.page_id=p.id
                JOIN sites s ON s.id=a.site_id
                WHERE v.id=? AND a.version=? AND v.decision='accepted' AND a.status='accepted' AND r.status='accepted'
                  AND p.status='complete' AND t.status='complete' AND s.status='ready_to_export'
                  AND v.is_demo=0 AND a.is_demo=0 AND r.is_demo=0 AND p.is_demo=0 AND s.is_demo=0 AND t.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM reviews x WHERE x.request_id=r.id AND x.id<>v.id AND x.created_at>=v.created_at)
                  AND NOT EXISTS (SELECT 1 FROM assets y WHERE y.request_id=r.id AND y.revision_no>a.revision_no)",
            'C266'=>"SELECT a.id AS seat_ref,a.product_id AS product_ref,a.status FROM assignments a
                JOIN pools p ON p.id=a.pool_id AND p.product_id=a.product_id AND p.contract_id=a.contract_id
                JOIN products i ON i.id=p.product_id AND i.publisher_id=p.publisher_id JOIN publishers u ON u.id=p.publisher_id
                JOIN contracts t ON t.id=p.contract_id AND t.publisher_id=p.publisher_id
                WHERE a.id=? AND a.version=? AND a.status='active' AND a.reclaimed_date IS NULL AND a.assigned_date<=date('now')
                  AND p.licence_type='device' AND i.licence_type='device' AND p.status='active' AND i.status='active' AND u.status='active'
                  AND t.status='active' AND date('now') BETWEEN t.start_date AND t.renewal_date
                  AND a.is_internal=0 AND a.is_demo=0 AND p.is_demo=0 AND t.is_demo=0 AND u.is_demo=0 AND i.is_demo=0
                  AND p.total_seats>=(SELECT COUNT(*) FROM assignments x WHERE x.pool_id=p.id AND x.status='active')",
            'C268'=>"SELECT d.build_id AS build_ref,d.id AS decision_ref,d.decision AS decision_code,d.decided_at,
                    b.build_code,d.passed_runs_count,d.decision_manifest_sha256
                FROM decisions d JOIN builds b ON b.id=d.build_id WHERE d.id=? AND d.version=? AND d.status='issued'
                  AND d.decision='approved' AND b.status='approved' AND d.is_demo=0 AND b.is_demo=0 AND d.passed_runs_count>0
                  AND d.failed_runs_count=0 AND d.waived_runs_count=0 AND d.pending_retests_count=0 AND d.unresolved_exceptions_count=0
                  AND d.unresolved_exceptions_json='[]' AND NOT EXISTS (SELECT 1 FROM decisions x WHERE x.build_id=b.id AND x.id<>d.id AND x.status='issued')
                  AND d.passed_runs_count=(SELECT COUNT(*) FROM runs r WHERE r.build_id=b.id AND r.status<>'archived')
                  AND d.passed_runs_count=(SELECT COUNT(*) FROM runs r JOIN outcomes o ON o.id=r.latest_outcome_id AND o.run_id=r.id
                    WHERE r.build_id=b.id AND r.status='passed' AND r.passed_on_build_id=b.id AND r.latest_outcome_build_id=b.id
                      AND o.build_id=b.id AND o.executed_build_id=b.id AND o.result='passed' AND o.status='recorded'
                      AND o.scenario_id=r.scenario_id AND r.is_internal=0 AND o.is_internal=0 AND r.is_demo=0 AND o.is_demo=0)",
            'C270'=>"SELECT r.id AS request_ref,r.site_id AS site_ref,r.priority AS priority_code FROM requests r JOIN sites s ON s.id=r.site_id
                WHERE r.id=? AND r.version=? AND r.status='submitted' AND r.withdrawn_at='' AND r.released_at=''
                  AND s.status='active' AND r.is_demo=0 AND s.is_demo=0",
            'C271'=>"SELECT f.device_id AS device_ref,f.room_id AS room_ref FROM faults f
                JOIN devices d ON d.id=f.device_id AND d.room_id=f.room_id JOIN rooms r ON r.id=f.room_id
                WHERE f.id=? AND f.version=? AND f.status='open' AND d.status='faulty' AND r.status<>'archived'
                  AND f.is_internal=0 AND f.is_demo=0 AND d.is_demo=0 AND r.is_demo=0",
            'C272'=>"SELECT t.id AS thread_ref,t.priority AS priority_code FROM threads t
                WHERE t.id=? AND t.version=? AND t.status IN ('unassigned','assigned') AND t.is_demo=0
                  AND EXISTS (SELECT 1 FROM messages m WHERE m.thread_id=t.id AND m.direction='inbound' AND m.is_internal=0 AND m.is_demo=0)
                  AND NOT EXISTS (SELECT 1 FROM deliveries d WHERE d.thread_id=t.id)",
            'C273'=>"SELECT r.client_id AS client_ref,r.period_id AS period_ref,r.requirement_id AS requirement_ref,r.due_date
                FROM requests r JOIN periods p ON p.id=r.period_id AND p.client_id=r.client_id AND p.period_key=r.period_key
                JOIN requirements q ON q.id=r.requirement_id AND q.client_id=r.client_id AND q.category=r.category JOIN clients c ON c.id=p.client_id
                WHERE r.id=? AND r.version=? AND r.status='requested' AND p.status='open' AND q.status='active' AND c.status='active'
                  AND r.is_internal=0 AND q.is_internal=0 AND r.is_demo=0 AND p.is_demo=0 AND q.is_demo=0 AND c.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM uploads u WHERE u.request_id=r.id)",
            'C275'=>"SELECT a.project_id AS project_token,l.target_lang_code AS language_code FROM assignments a
                JOIN projects p ON p.id=a.project_id JOIN documents d ON d.id=a.document_id AND d.project_id=p.id
                JOIN languages l ON l.id=a.language_id AND l.source_lang_code=p.source_lang_code
                JOIN versions v ON v.id=a.source_version_id AND v.document_id=d.id AND v.project_id=p.id
                WHERE a.id=? AND a.version=? AND a.status IN ('assigned','translating') AND p.status='in_progress'
                  AND p.quote_status='accepted' AND p.glossary_agreed=1 AND d.status='active' AND l.status='active'
                  AND v.kind='source' AND v.status='current' AND v.id=d.current_source_version_id
                  AND v.revision_number=d.current_source_revision AND v.revision_number=a.source_revision_number
                  AND a.is_internal=0 AND d.is_internal=0 AND v.is_internal=0
                  AND a.is_demo=0 AND p.is_demo=0 AND d.is_demo=0 AND l.is_demo=0 AND v.is_demo=0",
            'C277'=>"SELECT r.case_id AS claim_token,r.id AS request_ref,r.due_date
                FROM requests r JOIN cases c ON c.id=r.case_id JOIN items i ON i.id=r.item_id AND i.case_id=c.id
                WHERE r.id=? AND r.version=? AND r.status='open' AND c.status='assembling' AND i.status='active'
                  AND r.due_date BETWEEN c.incident_date AND c.due_date AND r.is_internal=0 AND r.is_demo=0 AND c.is_demo=0 AND i.is_demo=0",
            'C281'=>"SELECT 1 FROM requirements r JOIN tenders t ON t.id=r.tender_id WHERE r.id=? AND r.version=?
                  AND r.status='approved' AND t.status='submitted' AND r.is_demo=0 AND t.is_demo=0 AND r.is_internal=0",
            'C287'=>"SELECT t.starter_id AS starter_ref,t.due_date FROM tasks t JOIN starters s ON s.id=t.starter_id
                WHERE t.id=? AND t.version=? AND t.category='hardware_equipment' AND t.department_queue='it_access'
                  AND t.status IN ('pending','in_progress') AND s.status IN ('planned','in_preparation') AND t.due_date<=s.start_date
                  AND t.is_internal=0 AND s.is_internal=0 AND t.is_demo=0 AND s.is_demo=0
                  AND (t.depends_on_task_id IS NULL OR EXISTS (SELECT 1 FROM tasks x WHERE x.id=t.depends_on_task_id AND x.starter_id=s.id
                    AND x.status='completed' AND x.is_demo=0))",
            'C293'=>"SELECT a.project_id AS project_ref,a.id AS approval_ref,d.id||':'||d.version AS revision_ref,a.decided_at AS approved_at
                FROM approvals a JOIN projects p ON p.id=a.project_id AND p.client_id=a.client_id
                JOIN documents d ON d.id=a.document_id AND d.project_id=p.id AND d.client_id=p.client_id JOIN clients c ON c.id=p.client_id
                WHERE a.id=? AND a.version=? AND a.status='approved' AND d.status='active' AND d.visibility='shared' AND d.category='deliverable'
                  AND julianday(d.updated_at)<=julianday(a.decided_at) AND p.status IN ('active','waiting_on_firm') AND c.status='active'
                  AND a.is_internal=0 AND d.is_internal=0 AND p.is_internal=0 AND c.is_internal=0
                  AND a.is_demo=0 AND d.is_demo=0 AND p.is_demo=0 AND c.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM approvals x WHERE x.document_id=d.id AND x.id<>a.id AND x.status IN ('pending','changes_requested'))",
            'C448'=>"SELECT n.agreement_id AS agreement_ref,n.scheduled_date AS due_date FROM notices n
                JOIN agreements a ON a.id=n.agreement_id JOIN accounts c ON c.id=a.account_id
                WHERE n.id=? AND n.version=? AND n.status='scheduled' AND n.sent_date IS NULL AND n.notice_kind='upcoming_expiry'
                  AND a.status='active' AND a.renewal_stage IN ('in_term','awaiting_quote','awaiting_decision') AND c.status='active'
                  AND n.scheduled_date BETWEEN a.start_date AND a.end_date
                  AND n.is_internal=0 AND a.is_internal=0 AND c.is_internal=0 AND n.is_demo=0 AND a.is_demo=0 AND c.is_demo=0",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
        $row=self::one($db,$sql,[$c['record'],$c['version']],'source_ineligible');
        if ($id==='C281') throw new PolicyFailure('award_required',409);
        if ($id==='C268') {
            $manifest=['build_id'=>$row['build_ref'],'build_code'=>$row['build_code'],'decision'=>$row['decision_code'],
                'passed'=>$row['passed_runs_count'],'failed'=>0,'pending_retests'=>0,'waived'=>0,'exceptions'=>[]];
            $hash=hash('sha256',json_encode($manifest,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
            PolicyFailure::check(hash_equals($hash,$row['decision_manifest_sha256']),'stale_decision',409);
        }
        return $row;
    }
}
