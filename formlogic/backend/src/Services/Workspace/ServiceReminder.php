<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Service follow-up in the receiving owner's review queue. FL-246 notices
 * are outbound communications and do not have a service-reminder kind.
 */
final class ServiceReminder
{
    public const PACKS=[
        'FL-139'=>['family'=>'FL-139','slug'=>'fl-139-aquarium-maintenance-tanks','manifest'=>'fl-139-aquarium-maintenance-tanks',
            'version'=>ReviewedApps::VERSION['FL-139'],'schema'=>ReviewedApps::SCHEMA['FL-139'],'hash'=>ReviewedApps::HASH['FL-139'],
            'settings'=>'settings','site'=>'business_name'],
        'FL-246'=>['family'=>'renewals','slug'=>'fl-246-service-contract-renewals','manifest'=>'fl-246-service-contract-renewals',
            'version'=>ReviewedApps::VERSION['FL-246'],'schema'=>ReviewedApps::SCHEMA['FL-246'],'hash'=>ReviewedApps::HASH['FL-246'],
            'settings'=>'settings','site'=>'organisation_name'],
    ];
    public const PLANS=[
        'C312'=>['source'=>'FL-016','destination'=>'FL-246','local'=>'agreement_ref','reader'=>'RenewalReader'],
        'C385'=>['source'=>'FL-139','destination'=>'FL-246','local'=>'agreement_ref','reader'=>'RenewalReader'],
    ];

    public static function catalogue(array $data): array
    {
        $data['apps']+=self::PACKS;
        $data['routes']+=self::PLANS;
        return $data;
    }

    private const AGREEMENTS="SELECT a.id,a.version,a.agreement_code code,b.version account_version,a.start_date,a.end_date
        FROM agreements a JOIN accounts b ON b.id=a.account_id
        WHERE a.status='active' AND a.renewal_stage IN ('in_term','awaiting_quote')
          AND a.is_internal=0 AND a.is_demo=0 AND b.is_internal=0 AND b.is_demo=0 AND b.status='active'";
    private const SOURCES=[
        'C312'=>"SELECT CAST(s.id AS TEXT) id,s.version,s.service_code||' / '||u.asset_tag code,CAST(s.unit_id AS TEXT) subject,
            u.version subject_version,p.version site_version FROM services s JOIN units u ON u.id=s.unit_id AND u.site_id=s.site_id
            JOIN sites p ON p.id=s.site_id WHERE s.status='completed' AND u.status='active' AND p.status='active'
            AND u.last_serviced_on=s.completed_on AND s.completed_on<>'' AND u.replaced_by_unit_id IS NULL
            AND u.next_service_due_on>s.completed_on AND s.is_demo=0 AND u.is_demo=0 AND p.is_demo=0
            AND NOT EXISTS (SELECT 1 FROM services x WHERE x.unit_id=u.id AND x.status='completed' AND x.is_demo=0
                AND x.completed_on>=s.completed_on AND x.id<>s.id)",
        'C385'=>"SELECT r.id,v.version,v.visit_number||' / '||t.tank_code code,t.id subject,
            t.version subject_version,p.version site_version,v.id visit,r.version reading_version
            FROM visits v JOIN readings r ON r.visit_id=v.id AND r.site_id=v.site_id JOIN tanks t ON t.id=r.tank_id AND t.site_id=v.site_id
            JOIN sites p ON p.id=v.site_id WHERE v.status='completed' AND t.status='active' AND r.status='active' AND p.status='active'
            AND v.is_demo=0 AND t.is_demo=0 AND r.is_demo=0 AND p.is_demo=0 AND r.recorded_date=v.visit_date
            AND v.next_visit_date>v.visit_date AND v.next_visit_date=date(v.visit_date,'+'||t.service_interval_days||' days')
            AND NOT EXISTS (SELECT 1 FROM readings n WHERE n.tank_id=t.id AND n.status='active'
                AND n.recorded_date>=r.recorded_date AND n.id<>r.id AND n.is_demo=0)",
    ];

    public static function choices(PDO $db,string $id,bool $source,string $key,bool $exact): array
    {
        $sql=$source?self::SOURCES[$id]:self::AGREEMENTS;
        $q=$db->prepare("SELECT * FROM ($sql) WHERE id".($exact?'=?':'>? ORDER BY id LIMIT 51'));
        $q->execute([$key]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            PolicyFailure::check(is_string($row['code']) && strlen($row['code'])<=120 && trim($row['code'])!==''
                && is_string($row['id']) && strlen($row['id'])<=100,'invalid_reference',409);
            if (!$exact) $row=['id'=>$row['id'],'version'=>$row['version'],'code'=>$row['code'],'label'=>$row['code']];
        }
        return $rows;
    }

    public static function context(array $p,array $ctx): array
    {
        $row=$p['map']['source'];
        PolicyFailure::check(($p['confirmedService']??false)===true,'service_match_required',422);
        $ctx['mapped_subject']=$row['subject'];
        if ($p['recipe']==='C385') {
            // A visit can cover several tanks. The owner selects exactly one reading.
            $ctx['record']=$ctx['mapped_record']=$ctx['release_record']=$row['visit'];
            $ctx['line']=$row['id'];
            $ctx['line_version']=$row['reading_version'];
        }
        return $ctx;
    }

    public static function due(array $p,array $facts): array
    {
        $zone=new DateTimeZone($p['zone']);
        $today=new DateTimeImmutable('today',$zone);
        $due=new DateTimeImmutable($facts['next_date'],$zone);
        $agreement=$p['map']['destination'];
        PolicyFailure::check($facts['service_date']<=$today->format('Y-m-d') && $facts['service_date']>=$agreement['start_date']
            && $facts['next_date']<=$agreement['end_date'] && $today->format('Y-m-d')<=$agreement['end_date'],'service_term_required',409);
        return ['date'=>$facts['next_date'],'days'=>(int)$today->diff($due)->format('%r%a')];
    }
}
