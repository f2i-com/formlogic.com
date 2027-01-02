<?php
declare(strict_types=1);
namespace App\Handoff;

use PDO;

/** Correlate signed learning evidence with an independently reviewed FL-164 assessment. */
final class Learning extends Rule
{
    /** Shared FL-167 validation for both learning evidence and time proposals. */
    public static function signedEntry(PDO $db,string $key,bool $decision): array
    {
        $selector=$decision?'d.id':'e.id';
        $entry=self::one($db,"SELECT e.id,e.entry_code,e.root_entry_id,e.revision_number,e.apprentice_id,e.supervisor_id,
                e.category_id,e.work_date,e.duration_minutes,e.version,e.activity_summary,e.site_location,
                d.id decision_id,d.decision_code,d.decided_at,d.decided_date,d.signed_hash,d.signed_evidence_count,
                a.version apprentice_version,a.start_date,c.version category_version,c.category_code,c.qualification_unit,
                s.version supervisor_version
            FROM entries e JOIN decisions d ON d.id=e.signed_decision_id AND d.entry_id=e.id
                AND d.root_entry_id=e.root_entry_id AND d.apprentice_id=e.apprentice_id
                AND d.owner_user_id_snapshot=e.owner_user_id_snapshot AND d.supervisor_id=e.supervisor_id
            JOIN supervisors s ON s.id=e.supervisor_id
            JOIN apprentices a ON a.id=e.apprentice_id
            JOIN categories c ON c.id=e.category_id AND c.category_code=d.signed_category_code
            WHERE $selector=? AND e.status='approved' AND d.decision='approved' AND e.signed_at=d.decided_at
                AND e.superseded_by_entry_id='' AND e.root_entry_id<>'' AND d.decided_by_name<>''
                AND e.work_date=d.signed_work_date AND e.category_id=d.signed_category_id
                AND e.duration_minutes=d.signed_duration_minutes AND e.activity_summary=d.signed_activity_summary
                AND e.site_location=d.signed_site_location AND s.status='active' AND a.status='active' AND c.status='active'
                AND (c.requires_supervisor_licence=0 OR (s.trade_licence_no<>'' AND s.trade_licence_no=d.supervisor_licence_snapshot))
                AND e.is_demo=0 AND d.is_demo=0 AND c.is_demo=0 AND s.is_demo=0 AND a.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM decisions n WHERE n.supersedes_decision_id=d.id)
                AND NOT EXISTS (SELECT 1 FROM entries n WHERE n.root_entry_id=e.root_entry_id
                    AND n.id<>e.id AND (n.status='approved' OR n.revision_number>=e.revision_number))",[$key]);
        self::ok(self::day($entry['start_date'])<=self::day($entry['work_date'])
            && $entry['work_date']<=self::day($entry['decided_date'])
            && $entry['decided_date']<=substr(self::instant($entry['decided_at']),0,10)
            && $entry['decided_at']<=gmdate('Y-m-d\TH:i:s\Z'));
        $q=$db->prepare("SELECT id,version,apprentice_id,is_demo FROM evidence WHERE entry_id=? AND status='active' ORDER BY id");
        $q->execute([$entry['id']]);
        $evidence=$q->fetchAll(PDO::FETCH_ASSOC);
        self::ok(count($evidence)===$entry['signed_evidence_count'] && $evidence!==[]);
        foreach ($evidence as $row) self::ok($row['is_demo']===0 && $row['apprentice_id']===$entry['apprentice_id']);

        // FL-167 Support::computeSignedHash uses this exact field order and encoding.
        $digest=hash('sha256',implode('|',['FL167-SIGNED-V1',$entry['id'],$entry['revision_number'],$entry['apprentice_id'],
            $entry['supervisor_id'],$entry['category_id'],$entry['work_date'],$entry['duration_minutes'],$entry['activity_summary'],
            $entry['site_location'],count($evidence),$entry['decided_at']]));
        self::ok(hash_equals($entry['signed_hash'],$digest));
        unset($entry['activity_summary'],$entry['site_location']);
        return [$entry,$evidence];
    }

    private static function course(PDO $db,string $key,array $input): array
    {
        $issued=self::instant($input['issuedAt']);
        $offset=$input['utcOffsetMinutes'];
        self::ok($input['confirmIssueInstant']===true && is_int($offset) && $offset>=-720 && $offset<=840
            && $issued<=gmdate('Y-m-d\TH:i:s\Z'));
        $cert=self::one($db,"SELECT c.id,c.certificate_number,c.issued_date,c.course_id,c.participant_id,c.registration_id,
                c.version,c.total_sessions_snapshot,c.attended_sessions_snapshot,c.attendance_bps_snapshot,c.threshold_pct_snapshot,
                p.version participant_version,r.version registration_version,k.version course_version,k.start_date,k.end_date
            FROM certificates c JOIN registrations r ON r.id=c.registration_id AND r.course_id=c.course_id
                AND r.participant_id=c.participant_id AND r.status IN ('enrolled','completed') AND r.review_status='certified'
                AND coalesce(r.withdrawn_at,'')=''
            JOIN courses k ON k.id=c.course_id AND k.status='completed' AND k.title=c.course_title_snapshot
            JOIN participants p ON p.id=c.participant_id AND p.status='active'
            WHERE c.id=? AND c.status='issued' AND coalesce(c.revoked_at,'')='' AND c.revoked_reason=''
                AND c.issued_by<>'' AND c.verification_code<>'' AND c.issuance_basis='threshold_met'
                AND c.attended_sessions_snapshot=r.attended_sessions AND c.total_sessions_snapshot=r.total_sessions
                AND c.attendance_bps_snapshot=r.attendance_bps AND c.threshold_pct_snapshot=k.attendance_threshold_pct
                AND c.is_demo=0 AND p.is_demo=0 AND r.is_demo=0 AND k.is_demo=0",[$key]);
        $local=(new \DateTimeImmutable($issued))->modify($offset.' minutes')->format('Y-m-d');
        self::ok(self::day($cert['issued_date'])===$local && self::day($cert['start_date'])<=self::day($cert['end_date'])
            && $cert['end_date']<=$local);
        $q=$db->prepare("SELECT s.id,s.version,s.session_date,s.status,s.is_demo,s.is_makeup,
                a.id mark_id,a.version mark_version,a.mark,a.is_demo mark_demo,a.participant_id,a.course_id
            FROM sessions s LEFT JOIN attendance a ON a.session_id=s.id AND a.registration_id=?
            WHERE s.course_id=? AND s.status<>'cancelled' ORDER BY s.id");
        $q->execute([$cert['registration_id'],$cert['course_id']]);
        $sessions=$q->fetchAll(PDO::FETCH_ASSOC);
        $total=$count=0;
        foreach ($sessions as $session) {
            self::ok($session['is_demo']===0 && $session['status']==='completed'
                && self::day($session['session_date'])>=$cert['start_date'] && $session['session_date']<=$local);
            if (!$session['is_makeup']) ++$total;
            if ($session['mark_id']===null) continue;
            self::ok($session['mark_demo']===0 && $session['participant_id']===$cert['participant_id']
                && $session['course_id']===$cert['course_id']);
            if (in_array($session['mark'],['present','late','makeup_present'],true)) ++$count;
        }
        // FL-169 counts makeup attendance, caps credit at non-makeup sessions and floors basis points.
        $attended=min($total,$count);
        self::ok($total>0 && $total===$cert['total_sessions_snapshot'] && $attended===$cert['attended_sessions_snapshot']
            && $attended*100>=$cert['threshold_pct_snapshot']*$total && intdiv($attended*10000,$total)===$cert['attendance_bps_snapshot']);
        return [$cert,$sessions];
    }

    public static function source(string $route,PDO $db,string $key,array $input): array
    {
        self::ok(in_array($route,self::GROUPS['Learning'],true));
        $course=$route==='C220';
        self::keys($input,array_merge(['staffId','skillId','roleId','reviewId','reviewVersion','validFrom','validUntil',
            'confirmAssessment','sourcePerson','sourceSubject','verificationRef'],
            $course?['issuedAt','utcOffsetMinutes','confirmIssueInstant']:[]));
        self::ok($input['confirmAssessment']===true);
        $match=[];
        foreach (['staffId','skillId','roleId','reviewId','verificationRef'] as $field) $match[$field]=self::ref($input[$field]);
        $match['reviewVersion']=self::positive($input['reviewVersion']);
        $match['validFrom']=self::day($input['validFrom']);
        $match['validUntil']=self::day($input['validUntil']);
        self::ok($match['validFrom']<=gmdate('Y-m-d') && $match['validUntil']>=gmdate('Y-m-d'));
        if ($course) {
            $snapshot=self::course($db,$key,$input);
            $row=$snapshot[0];
            self::ok($input['sourcePerson']===$row['participant_id'] && $input['sourceSubject']===$row['course_id']
                && $match['verificationRef']===$row['certificate_number']);
            $facts=['worker_ref'=>self::ref($row['participant_id']),'skill_ref'=>$match['skillId'],
                'certificate_ref'=>self::ref($row['id']),'issued_at'=>$input['issuedAt']];
            $match['evidenceDate']=$row['issued_date'];
            $claim='registration-'.self::ref($row['registration_id']);
        } else {
            $snapshot=self::signedEntry($db,$key,true);
            $row=$snapshot[0];
            self::ok($input['sourcePerson']===$row['apprentice_id'] && $input['sourceSubject']===$row['category_id']
                && $match['verificationRef']===$row['decision_code'] && substr($row['decided_at'],0,10)<=$match['validFrom']);
            $facts=['apprentice_ref'=>self::ref($row['apprentice_id']),'category_ref'=>self::ref($row['category_id']),
                'decision_ref'=>self::ref($row['decision_id']),'verified_at'=>$row['decided_at']];
            $match['unit']=self::ref($row['qualification_unit']);
            $match['evidenceDate']=$row['work_date'];
            $claim='learning-'.self::ref($row['root_entry_id']);
        }
        self::ok($match['evidenceDate']<=$match['validFrom']);
        return compact('facts','match','snapshot','claim');
    }

    public static function target(string $route,PDO $db,string $key,array $facts,array $match): array
    {
        self::ok(in_array($route,self::GROUPS['Learning'],true));
        $today=gmdate('Y-m-d');
        $row=self::one($db,"SELECT e.id,e.version,e.evidence_type,e.evidence_date,e.certificate_ref,
                r.id review_id,r.version review_version,r.verification_ref,r.review_date,r.valid_until_date,
                s.id staff_id,s.version staff_version,s.employment_start_date,k.id skill_id,k.version skill_version,k.unit_code,
                k.requires_practical_assessment,j.id role_id,j.version role_version,q.id requirement_id,q.version requirement_version
            FROM evidence e JOIN staff s ON s.id=e.staff_id AND s.status='active'
                JOIN roles j ON j.id=s.role_id AND j.status='active'
                JOIN skills k ON k.id=e.skill_id AND k.status='active'
                JOIN requirements q ON q.role_id=j.id AND q.skill_id=k.id AND q.status='active'
                JOIN reviews r ON r.staff_id=s.id AND r.skill_id=k.id AND r.evidence_id=e.id
            WHERE e.id=? AND e.status='reviewed' AND r.outcome='competent' AND r.assessor_name<>''
                AND e.is_demo=0 AND r.is_demo=0 AND s.is_demo=0 AND k.is_demo=0 AND j.is_demo=0 AND q.is_demo=0
                AND r.id=(SELECT x.id FROM reviews x WHERE x.staff_id=s.id AND x.skill_id=k.id
                    ORDER BY x.review_date DESC,x.created_at DESC,x.id DESC LIMIT 1)
                AND NOT EXISTS (SELECT 1 FROM reviews x WHERE x.staff_id=s.id AND x.skill_id=k.id
                    AND x.id<>r.id AND x.review_date=r.review_date)
                AND NOT EXISTS (SELECT 1 FROM evidence x WHERE x.staff_id=s.id AND x.skill_id=k.id
                    AND x.status IN ('reviewed','recorded') AND x.evidence_type<>'attendance' AND x.evidence_date>r.review_date)",[$key]);
        self::ok($row['skill_id']===$match['skillId'] && $row['staff_id']===$match['staffId'] && $row['role_id']===$match['roleId']
            && $row['review_id']===$match['reviewId'] && $row['review_version']===$match['reviewVersion']
            && $row['verification_ref']===$match['verificationRef'] && $row['evidence_date']===$match['evidenceDate']
            && self::day($row['employment_start_date'])<=$row['review_date'] && $row['evidence_date']<=$row['review_date']
            && self::day($row['review_date'])===$match['validFrom'] && $row['review_date']<=$today
            && self::day($row['valid_until_date'])===$match['validUntil'] && $row['valid_until_date']>=$today);
        if ($route==='C220') {
            self::ok($row['evidence_type']==='certificate_upload' && $row['certificate_ref']===$match['verificationRef']
                && $row['requires_practical_assessment']===0 && $facts['skill_ref']===$row['skill_id']);
        } else {
            self::ok($row['evidence_type']==='workplace_observation' && $row['unit_code']===$match['unit']);
        }
        return [$row];
    }
}
