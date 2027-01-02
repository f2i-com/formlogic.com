<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use FormLogic\Services\Suites\SuiteFlags;
use PDO;

/** Match actual non-demo hire records. The repair and delivery remain local work. */
final class HireInbox
{
    public const MACHINE = ['family'=>'FL-097','slug'=>'fl-097-machine-maintenance-spares',
        'manifest'=>'fl-097-machine-maintenance-spares','schema'=>ReviewedApps::SCHEMA['FL-097'],'version'=>ReviewedApps::VERSION['FL-097'],
        'settings'=>'settings','site'=>'plant_name','hash'=>ReviewedApps::HASH['FL-097']];
    public const CONSENT = ['C002'=>'checkPeriodConfirmed','C303'=>'confirmedHandoff'];

    public static function supports(string $id): bool
    {
        return isset(self::CONSENT[$id]) && SuiteFlags::reviewInbox();
    }

    public static function recipe(string $id): array
    {
        PolicyFailure::check(self::supports($id));
        $repair=$id==='C002';
        return ['source'=>'hire','destination'=>$repair?'FL-097':'courier',
            'provides'=>$repair?'inspections':'bookings','consumes'=>$repair?'orders':'consignments',
            'key'=>'id','targetKey'=>$repair?'machine':'stop',
            'fields'=>$repair?['asset_ref','fault_code','inspected_at']:['booking_ref','asset_ref','delivery_at'],
            'targetFields'=>$repair?['machine']:['stop'],
            'confirmSite'=>true,'ownerOnly'=>true,'desk'=>true,
            'title'=>$repair?'Request repair after a damaged return':'Check an issued hire delivery',
            'sourceLabel'=>$repair?'Damaged return':'Issued booking line',
            'destinationLabel'=>$repair?'Matching local machine':'Planned delivery stop',
            'effect'=>$repair?'Review one damaged unit. Acceptance does not create a work order or post costs.'
                :'Review one issued line against a planned stop. The appointment and addresses stay with the courier. Acceptance does not dispatch equipment.',
            'actions'=>['propose','accept','reject'],'events'=>['request.review']];
    }

    public static function rows(PDO $db,string $id,bool $source,string $key,bool $exact=false,?array $from=null): array
    {
        PolicyFailure::check(self::supports($id) && ($source || $from!==null),'missing_mapping',409);
        if (!$source && $id==='C303') return HireHost::rows($db,'C005',false,$key,$exact,$from);
        if (!$source) {
            $sql="SELECT id,asset_code code,version,'Matched machine' label FROM machines
                WHERE is_demo=0 AND status IN ('active','in_maintenance','out_of_service')
                AND serial_number=? COLLATE BINARY AND NOT EXISTS (SELECT 1 FROM machines m
                WHERE m.id<>machines.id AND m.serial_number=machines.serial_number COLLATE BINARY AND m.is_demo=0)";
        } elseif ($id==='C002') {
            $sql="SELECT CAST(i.id AS TEXT) id,'Inspection #'||i.id code,u.version,u.serial_number serial,
                'Damaged return' label FROM inspections i JOIN asset_units u ON i.asset_unit_id=u.id AND u.asset_id=i.asset_id
                WHERE u.status='maintenance' AND u.condition_grade='needs_repair' AND i.placed_in_maintenance=1
                AND i.return_condition='damaged' AND i.qty_returned=1 AND i.is_demo=0 AND u.is_demo=0
                AND length(trim(u.serial_number)) BETWEEN 1 AND 120
                AND NOT EXISTS (SELECT 1 FROM inspections newer WHERE newer.asset_unit_id=u.id AND newer.id>i.id)
                AND NOT EXISTS (SELECT 1 FROM asset_units a WHERE a.id<>u.id AND a.is_demo=0 AND a.serial_number=u.serial_number COLLATE BINARY)";
        } else {
            $sql="SELECT CAST(l.id AS TEXT) id,b.booking_code code,b.version,l.version lineVersion,
                b.start_date day,'Issued line #'||l.id label FROM bookings b JOIN booking_lines l ON l.booking_id=b.id
                WHERE b.status='active' AND l.status='out' AND l.qty_hired>0 AND l.qty_returned=0
                AND b.is_demo=0 AND l.is_demo=0";
        }
        $stmt=$db->prepare("SELECT * FROM ($sql) WHERE length(trim(code)) BETWEEN 1 AND 120 AND version>0 AND id".
            ($exact?'=? LIMIT 2':'>? ORDER BY id LIMIT 51'));
        $stmt->execute($source?[$key]:[$from['serial'],$key]);
        $rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$exact) return array_map(static fn(array $row)=>array_intersect_key($row,array_flip(['id','code','label','version'])),$rows);
        PolicyFailure::check(count($rows)===1 && $rows[0]['id']===$key,'mapping_changed',409);
        unset($rows[0]['label']);
        return $rows[0];
    }

    public static function context(array $p,array $c): array
    {
        $id=$p['recipe'];
        PolicyFailure::check(self::supports($id) && ($p[self::CONSENT[$id]]??false)===true
            && isset($p['suite']['adapters'][$id]),'suite_review_required');
        if ($id==='C002') {
            $c['grants'][]='ledger';
            $c['unit']='each';
            return $c+['item_resolved'=>true,'unit_resolved'=>true,'period_open'=>$p['checkPeriodConfirmed']];
        }
        $c['grants'][]='handoff';
        $stop=$p['map']['destination'];
        $c['local']['delivery_at']=['authority'=>$c['destination_install'],'revision'=>$stop['version'],
            'value'=>['value'=>$stop['eta'],'zone'=>$p['zone']]];
        $c['local_revisions']['delivery_at']=$stop['version'];
        return $c+['handoff_only'=>true,'line_version'=>$p['map']['source']['lineVersion']];
    }
}
