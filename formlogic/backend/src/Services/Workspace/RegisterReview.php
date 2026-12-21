<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use PDO;

/** Resolve live register locations, stocktakes, assets and custodian codes. Nothing is posted. */
final class RegisterReview
{
    public static function source(string $id): string
    {
        return match($id) {
            'C006'=>"SELECT e.id,m.version,g.asset_tag||' / '||k.kit_ref code,g.id gear_ref,p.id production_ref,g.asset_tag assetTag,
                g.serial_number serial,g.version gearVersion,k.version kitVersion,p.version productionVersion,k.end_date due,
                m.issued_at issued,e.created_at recorded FROM gear_custody_events e JOIN kit_members m ON m.id=e.kit_member_id
                AND m.gear_id=e.gear_id AND m.kit_id=e.kit_id JOIN gear g ON g.id=e.gear_id
                JOIN kits k ON k.id=e.kit_id AND k.production_id=e.production_id JOIN productions p ON p.id=k.production_id
                JOIN handovers h ON h.id=e.handover_id AND h.kit_id=k.id
                WHERE e.event_type='issued' AND h.handover_type='checkout' AND trim(h.technician_name)<>''
                AND trim(h.counterparty_name)<>'' AND m.member_status='issued' AND m.issued_at<>'' AND COALESCE(m.returned_at,'')=''
                AND g.status='checked_out' AND g.asset_tag<>'' AND trim(g.serial_number)<>''
                AND k.status IN ('checked_out','partially_returned') AND p.status='active'
                AND e.is_demo=0 AND m.is_demo=0 AND g.is_demo=0 AND k.is_demo=0 AND p.is_demo=0 AND h.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM gear_custody_events x WHERE x.gear_id=e.gear_id AND x.id<>e.id
                    AND (julianday(x.created_at) IS NULL OR julianday(x.created_at)>=julianday(e.created_at)))",
            'C231'=>"SELECT r.id,r.version,r.return_code||' / '||s.item_code code,r.stock_id asset_ref,r.team_id team_ref,
                s.item_code assetTag,s.version stockVersion FROM returns r JOIN stock s ON s.id=r.stock_id
                WHERE r.status='completed' AND r.voided_at IS NULL AND r.wash_required=0 AND s.status='available'
                AND r.is_demo=0 AND s.is_demo=0",
            'C267'=>"SELECT h.id,h.version,h.handover_code||' / '||d.asset_tag code,d.id device_ref,h.worker_id worker_ref,
                d.asset_tag assetTag,d.version deviceVersion FROM handovers h JOIN devices d ON d.id=h.device_id
                WHERE h.status='acknowledged' AND d.status='issued' AND h.returned_at='' AND h.is_demo=0 AND d.is_demo=0",
            'C288'=>"SELECT r.id,r.version,r.receipt_code||' / '||i.asset_tag code,i.id asset_ref,r.id receipt_ref,
                i.worker_id holder,i.asset_tag assetTag,i.version itemVersion FROM receipts r JOIN items i ON i.id=r.item_id
                WHERE r.status='recorded' AND r.voided_at IS NULL AND i.status='returned' AND i.asset_tag<>''
                AND r.is_demo=0 AND r.is_internal=0 AND i.is_demo=0 AND i.is_internal=0",
            'C306'=>"SELECT id,version,asset_tag code,id gear_ref,serial_number serial FROM gear
                WHERE status='available' AND serial_number<>'' AND condition_grade IN ('excellent','good') AND is_demo=0",
            'C311'=>"SELECT CAST(id AS TEXT) id,version,asset_tag code,CAST(id AS TEXT) instrument_ref
                FROM instruments WHERE status='available' AND is_demo=0",
            'C336'=>"SELECT id,version,sku code,id piece_ref,warehouse_bay location_ref
                FROM pieces WHERE status='active' AND trim(warehouse_bay)<>'' AND is_demo=0",
            'C372'=>"SELECT t.id,t.version,h.hole_code||' / '||t.tray_number code,t.id tray_ref,t.rack_id rack_ref
                FROM trays t JOIN holes h ON h.id=t.hole_id WHERE t.status='stored' AND t.rack_position<>''
                AND t.is_demo=0 AND h.is_demo=0",
            'C437'=>"SELECT id,version,device_code code,id device_ref,room_id room_ref,serial_number serial
                FROM devices WHERE status='installed' AND serial_number<>'' AND is_loaner_pool=0 AND is_demo=0",
            'C031'=>"SELECT CAST(id AS TEXT) id,version,asset_tag code,serial_number serial,model_number model
                FROM units WHERE status='active' AND installed_on<>'' AND serial_number<>'' AND model_number<>'' AND is_demo=0",
            'C070'=>"SELECT m.id,s.version,s.set_tag||' / '||m.to_rack_code code,s.set_tag assetTag,m.to_rack_code rack,
                m.created_at moved FROM movements m JOIN sets s ON s.id=m.set_id AND s.vehicle_id=m.vehicle_id AND s.rack_id=m.to_rack_id
                WHERE m.movement_type='relocate' AND s.status='stored' AND m.to_rack_code<>'' AND s.is_demo=0 AND m.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM movements n WHERE n.set_id=s.id AND n.id<>m.id AND n.created_at>=m.created_at AND n.is_demo=0)",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
    }

    public static function target(string $id,array $from): array
    {
        $target=AssetInbox::PLANS[$id][3];
        if ($target==='location') return ["SELECT id,version,location_code code FROM locations
            WHERE status='active' AND is_demo=0 AND is_internal=0",[]];
        PolicyFailure::check(is_string($from['assetTag']??null) && trim($from['assetTag'])!=='','missing_mapping',409);
        $joins=match($id) {
            'C231'=>"JOIN stocktakes x ON x.location_id=l.id AND x.status='open' AND x.is_internal=0 AND x.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM counts n WHERE n.stocktake_id=x.id AND n.asset_id=a.id)",
            'C006','C267'=>"JOIN custodians x ON a.custodian_id IS NULL AND x.status='active' AND x.is_internal=0 AND x.is_demo=0",
            'C288'=>"JOIN custodians x ON x.id=a.custodian_id AND x.status='active' AND x.is_internal=0 AND x.is_demo=0",
            'C070'=>'',
        };
        $args=[];
        $at='l.id=a.location_id';
        if ($id==='C070') {
            $at='l.id<>a.location_id AND l.location_code=?';
            $args[]=$from['rack'];
        }
        $args[]=$from['assetTag'];
        $args[]=$id==='C288'?'each':'unit';
        $code=$id==='C231'?'x.stocktake_code':'x.custodian_code';
        $other=$id==='C070' ? 'a.id id,a.asset_code||\' / \'||l.location_code code'
            : "a.id||'/'||x.id id,x.id related,x.version relatedVersion,a.asset_code||' / '||l.location_code||' / '||$code code";
        return ["SELECT $other,a.version,a.id asset,l.id location,l.version locationVersion
            FROM assets a JOIN locations l ON $at AND l.status='active' AND l.is_demo=0 AND l.is_internal=0
            $joins WHERE a.asset_code=? AND a.status='active' AND a.quantity=1 AND a.unit=? AND a.is_demo=0 AND a.is_internal=0",$args];
    }

    public static function bind(PDO $db,string $id,array $p,array $c,array $r,array $to): array
    {
        $alias=array_column($c['alias_bindings']??[],'value');
        $field=array_column($c['alias_bindings']??[],'value','subject');
        $put=static function(string $key,string $value,int $revision,?string $subject=null) use (&$c) {
            $c['local'][$key]=compact('value','revision','subject')+['authority'=>$c['destination_install']];
            $c['local_revisions'][$key]=$revision;
        };
        if (isset($p['assetCode'])) {
            $q=$db->prepare("SELECT 1 FROM assets WHERE trim(asset_code)=? COLLATE NOCASE
                OR trim(qr_payload)=? COLLATE NOCASE OR trim(serial_number)=? COLLATE NOCASE LIMIT 1");
            $q->execute([$p['assetCode'],$p['assetCode'],$r['serial']??null]);
            PolicyFailure::check(!$q->fetchColumn(),'asset_exists',409);
            $q=$db->prepare("SELECT 1 FROM locations l WHERE l.id=? AND l.version=? AND l.status='active'
                AND l.is_demo=0 AND l.is_internal=0 AND (l.capacity_units=0 OR l.capacity_units>(
                    SELECT COALESCE(SUM(quantity),0) FROM assets WHERE location_id=l.id AND status NOT IN ('cancelled','disposed','archived')))");
            $q->execute([$to['id'],$to['version']]);
            PolicyFailure::check((bool)$q->fetchColumn(),'location_unavailable',409);
            if ($id==='C031') {
                PolicyFailure::check($r['model']===$p['modelCode'],'missing_mapping',409);
                $c['approved_codes']['model_code']=[$p['modelCode']];
            } else {
                $subject=$r['location_ref']??$r['rack_ref']??$r['room_ref']??null;
                $put('location',$to['id'],$to['version'],$subject===null?null:$field[$subject]);
                $put('asset_code',$p['assetCode'],$p['revision'],$alias[0]);
            }
        } else {
            $put('location',$to['location'],$to['locationVersion']);
            $put('asset',$to['asset'],$to['version'],$alias[0]??null);
            if ($id==='C070') {
                $q=$db->prepare("SELECT 1 FROM transfers WHERE asset_id=? AND (julianday(transferred_at) IS NULL
                    OR julianday(transferred_at)>=julianday(?))");
                $q->execute([$to['asset'],$r['moved']]);
                PolicyFailure::check(!$q->fetchColumn() && strtotime($r['moved'])!==false && strtotime($r['moved'])<=time(),
                    'custody_conflict',409);
            } else {
                if ($id==='C006') {
                    $q=$db->prepare("SELECT 1 FROM assets WHERE id=? AND version=? AND asset_code=? AND serial_number=?
                        AND custodian_id IS NULL AND NOT EXISTS (SELECT 1 FROM transfers WHERE asset_id=assets.id
                            AND (julianday(transferred_at) IS NULL OR julianday(transferred_at)>=julianday(?)))");
                    $q->execute([$to['asset'],$to['version'],$r['assetTag'],$r['serial'],$r['issued']]);
                    PolicyFailure::check((bool)$q->fetchColumn(),'custody_conflict',409);
                }
                $put($id==='C231'?'stocktake':'custodian',$to['related'],$to['relatedVersion'],$r['holder']??$alias[1]);
            }
        }
        return $c;
    }
}
