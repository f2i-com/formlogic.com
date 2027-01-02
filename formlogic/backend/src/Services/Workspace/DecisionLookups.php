<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

/** An owner must supply each missing policy or exact clock before inspecting a proposed mapping. */
final class DecisionLookups
{
    public const PACKS=[
        'FL-116'=>['family'=>'FL-116','slug'=>'fl-116-haul-road-maintenance','manifest'=>'fl-116-haul-road-maintenance',
            'version'=>ReviewedApps::VERSION['FL-116'],'schema'=>ReviewedApps::SCHEMA['FL-116'],'hash'=>ReviewedApps::HASH['FL-116'],'settings'=>'settings','site'=>'site_name'],
        'FL-117'=>['family'=>'FL-117','slug'=>'fl-117-heavy-equipment-standby','manifest'=>'fl-117-heavy-equipment-standby',
            'version'=>ReviewedApps::VERSION['FL-117'],'schema'=>ReviewedApps::SCHEMA['FL-117'],'hash'=>ReviewedApps::HASH['FL-117'],'settings'=>'settings','site'=>'site_name'],
        'FL-184'=>['family'=>'FL-184','slug'=>'fl-184-community-grant-review','manifest'=>'fl-184-community-grant-review',
            'version'=>ReviewedApps::VERSION['FL-184'],'schema'=>ReviewedApps::SCHEMA['FL-184'],'hash'=>ReviewedApps::HASH['FL-184'],'settings'=>'app_settings','site'=>'organisation_name'],
        'FL-185'=>['family'=>'FL-185','slug'=>'fl-185-committee-meetings-minutes','manifest'=>'fl-185-committee-meetings-minutes',
            'version'=>ReviewedApps::VERSION['FL-185'],'schema'=>ReviewedApps::SCHEMA['FL-185'],'hash'=>ReviewedApps::HASH['FL-185'],'settings'=>'settings','site'=>'org_name'],
    ];

    public const ROUTES=[
        'C134'=>['FL-092','FL-091','revisions','orders','Latest released bill of materials','Planned order for the same product','order_ref',
            'Show the effective revision only when the business makes a bill of materials effective on release. No production or stock changes.'],
        'C167'=>['FL-116','FL-117','work_orders','events','Scheduled roadwork order','Standby event with the same work order code','event_ref',
            'Show only the intersection of the approved roadwork hours and recorded standby interval. No claims or reason details.'],
        'C305'=>['FL-002','FL-188','reservations','sessions','Confirmed event reservation','Scheduled hall session','space_ref',
            'Compare the approved delivery window with an existing hall session. No booking, dispatch or availability changes.'],
        'C413'=>['FL-184','FL-185','rounds','agenda_items','Open grant round','Scheduled item in a draft meeting','agenda_item_ref',
            'Show the grant deadline at the approved local closing time. No applications, applicant details or scores.'],
        'C435'=>['FL-216','FL-217','scenarios','mappings','Passed scenario on an approved build','Signed-off mapping and column version','mapping_ref',
            'Approve one validation column version for this scenario and mapping. Only scoped references are shared. No file or row data.'],
    ];

    public static function consent(string $id,array $in): array
    {
        $ref=$in['evidenceRef']??null;
        PolicyFailure::check(is_string($ref) && preg_match('~^[A-Za-z0-9][A-Za-z0-9_./-]{0,63}$~D',$ref)===1,
            'evidence_reference_required',422);
        $values=['evidenceRef'=>$ref];
        if ($id==='C435') {
            PolicyFailure::check(($in['approveSchema']??null)===true,'schema_approval_required',422);
            $revision=$in['schemaRevision']??null;
            PolicyFailure::check(is_int($revision) && $revision>0,'schema_revision_required',422);
            return $values+['approveSchema'=>true,'schemaRevision'=>$revision];
        }
        if ($id==='C134') {
            PolicyFailure::check(($in['effectiveOnRelease']??null)===true,'effective_date_unresolved',422);
            return $values+['effectiveOnRelease'=>true];
        }
        PolicyFailure::check(isset(self::ROUTES[$id]) && ($in['approveCalendar']??null)===true,'calendar_required',422);
        $values['approveCalendar']=true;
        $formats=['calendarDate'=>'Y-m-d','calendarStart'=>'H:i'];
        if ($id!=='C413') $formats+=['calendarEndDate'=>'Y-m-d','calendarEnd'=>'H:i'];
        foreach ($formats as $key=>$format) {
            $value=$in[$key]??null;
            PolicyFailure::check(is_string($value) && strlen($value)===($format==='H:i'?5:10) && !str_contains($value,"\0"),
                'calendar_required',422);
            $parsed=\DateTimeImmutable::createFromFormat('!'.$format,$value,new \DateTimeZone('UTC'));
            PolicyFailure::check($parsed && $parsed->format($format)===$value,'invalid_calendar',422);
            $values[$key]=$value;
        }
        return $values;
    }

    public static function query(string $id,bool $source): string
    {
        return match ([$id,$source]) {
            ['C134',true]=>"SELECT r.id,r.version,p.product_code sku,p.output_unit unit,p.version productVersion,
                p.product_code||' / '||r.revision_code||' / '||p.output_unit code FROM revisions r JOIN products p ON p.id=r.product_id
                WHERE r.status='released' AND p.status='active' AND r.is_demo=0 AND p.is_demo=0 AND r.released_at<>''
                AND NOT EXISTS (SELECT 1 FROM revisions newer WHERE newer.product_id=p.id AND newer.id<>r.id
                  AND newer.status='released' AND newer.is_demo=0 AND newer.released_at>=r.released_at)",
            ['C134',false]=>"SELECT o.id,o.version,o.product_sku_snapshot sku,o.unit_label_snapshot unit,p.version productVersion,
                o.order_code||' / '||o.product_sku_snapshot||' / '||o.unit_label_snapshot code FROM orders o JOIN products p ON p.id=o.product_id
                WHERE o.status='planned' AND p.status='active' AND p.sku=o.product_sku_snapshot COLLATE BINARY
                  AND p.unit_label=o.unit_label_snapshot COLLATE BINARY AND o.is_demo=0 AND p.is_demo=0",
            ['C167',true]=>"SELECT w.id,w.version,w.wo_code||' / '||s.section_code||' / '||w.planned_date code
                FROM work_orders w JOIN sections s ON s.id=w.primary_section_id AND s.road_id=w.road_id
                JOIN roads r ON r.id=w.road_id WHERE w.status IN ('scheduled','in_progress') AND w.planned_date<>''
                AND s.status='active' AND r.status='active' AND w.is_demo=0 AND s.is_demo=0 AND r.is_demo=0",
            ['C167',false]=>"SELECT e.id,e.version,e.event_number||' / '||e.work_order_ref||' / '||e.start_at||' - '||e.end_at code
                FROM events e JOIN assets a ON a.id=e.asset_id WHERE e.status IN ('open','verified')
                AND e.end_at<>'' AND e.work_order_ref<>'' AND a.status='active' AND e.is_demo=0 AND a.is_demo=0",
            ['C305',true]=>"SELECT CAST(id AS TEXT) id,version,reservation_code||' / '||delivery_date code FROM reservations
                WHERE status IN ('confirmed','packed') AND event_date=delivery_date AND is_demo=0",
            ['C305',false]=>"SELECT s.id,s.version,p.id space,p.version spaceVersion,
                s.session_code||' / '||p.space_code||' / '||s.session_date||' / '||s.start_time||' - '||s.end_time code
                FROM sessions s JOIN spaces p ON p.id=s.space_id JOIN groups g ON g.id=s.group_id
                WHERE s.status='scheduled' AND p.status='active' AND g.status='active' AND p.is_demo=0 AND s.is_demo=0 AND g.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM closures c WHERE c.space_id=p.id AND c.closure_date=s.session_date AND c.status='active'
                  AND c.is_demo=0 AND c.start_min<s.end_min AND c.end_min>s.start_min)",
            ['C413',true]=>"SELECT id,version,round_code||' / '||close_date code FROM rounds WHERE status='open' AND is_demo=0",
            ['C413',false]=>"SELECT a.id,a.version,m.version meetingVersion,m.meeting_code||' / '||a.item_code||' / '||m.meeting_date code
                FROM agenda_items a JOIN meetings m ON m.id=a.meeting_id
                JOIN committees c ON c.id=m.committee_id AND c.id=a.committee_id
                WHERE a.status='scheduled' AND m.status='draft' AND c.status='active' AND a.is_demo=0 AND m.is_demo=0 AND c.is_demo=0",
            ['C435',true],['C435',false]=>ValidationApproval::query($source),
            default=>throw new PolicyFailure('unknown_contract',422),
        };
    }

    /** Bind the reviewed decision to the host-selected pair. Caller-supplied binding data is never accepted. */
    public static function calendar(array $binding,array $consent,array $policy): array
    {
        $slot=$binding+[
            'mapping_revision'=>$binding['revision'],'decision'=>$consent['evidenceRef'],'owner'=>$policy['actor'],
            'expires_at'=>$policy['expiresAt'],'zone'=>$consent['zone'],'date'=>$consent['calendarDate'],
            'start'=>$consent['calendarStart'],
        ];
        $slot['approved']=$binding['approved'] && $consent['approveCalendar'];
        if (isset($consent['calendarEnd'])) {
            $slot['end_date']=$consent['calendarEndDate'];
            $slot['end']=$consent['calendarEnd'];
        }
        return $slot;
    }
}
