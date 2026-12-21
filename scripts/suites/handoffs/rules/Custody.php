<?php
declare(strict_types=1);
namespace App\Handoff;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/** One current custody obligation or a single completed receipt. No access codes, people or fees in facts. */
final class Custody extends Rule
{
    private static function rows(PDO $db,string $sql,array $args): array
    {
        $stmt=$db->prepare($sql);
        $stmt->execute($args);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function returnedKey(PDO $db,string $key): array
    {
        $row=self::one($db,"SELECT r.id,r.version,r.key_id,r.loan_id,r.borrower_id,r.returned_at,r.key_count_in,
            l.version loan_version,l.checked_out_at,l.key_count_out,k.key_code tag,k.version key_version,k.key_count,
            b.borrower_code worker,b.version worker_version,s.timezone,s.version settings_version
            FROM returns r JOIN loans l ON l.id=r.loan_id AND l.return_id=r.id AND l.key_id=r.key_id
            JOIN keys k ON k.id=r.key_id AND k.key_code=l.key_code_snapshot
            JOIN borrowers b ON b.id=l.borrower_id AND b.id=r.borrower_id
            JOIN settings s ON s.id='1' AND s.setup_completed=1
            WHERE r.id=? AND r.is_demo=0 AND l.is_demo=0 AND k.is_demo=0 AND b.is_demo=0
            AND r.is_void=0 AND r.condition='intact' AND l.status='returned' AND l.returned_at=r.returned_at
            AND k.status='in_cabinet' AND k.current_loan_id IS NULL AND k.last_returned_at=r.returned_at
            AND k.last_borrower_id=b.id AND b.status='active' AND b.borrower_type='agent' AND l.borrower_type_snapshot=b.borrower_type
            AND NOT EXISTS (SELECT 1 FROM returns x WHERE x.loan_id=l.id AND x.id<>r.id AND x.is_void=0)",[$key]);
        $time=self::instant($row['returned_at']);
        self::ok($time<=gmdate('Y-m-d\TH:i:s\Z') && $time>=self::instant($row['checked_out_at']));
        self::ok($row['key_count_in']===1 && $row['key_count_out']===1 && $row['key_count']===1);
        self::ok(in_array($row['timezone'],DateTimeZone::listIdentifiers(),true));
        $day=(new DateTimeImmutable($time))->setTimezone(new DateTimeZone($row['timezone']))->format('Y-m-d');
        return [$row,['key_ref'=>$row['key_id'],'return_ref'=>$key,'returned_at'=>$time],1,'each',['day'=>$day]];
    }

    private static function uniform(PDO $db,string $key): array
    {
        $row=self::one($db,"SELECT i.id,i.version,i.qty,i.exchanged_qty,i.returned_qty,i.unit,i.issued_at,
            i.worker_id,i.variant_id,w.employee_code worker,w.version worker_version,v.sku_code tag,v.version sku_version
            FROM issues i JOIN workers w ON w.id=i.worker_id
            JOIN variants v ON v.id=i.variant_id AND v.allowance_id=i.allowance_id AND v.size_label=i.size_label
            WHERE i.id=? AND i.status='issued' AND i.is_demo=0 AND i.is_internal=0
            AND w.is_demo=0 AND w.is_internal=0 AND w.status IN ('active','on_leave','offboarded')
            AND v.is_demo=0 AND v.status='active' AND i.version>=1",[$key]);
        self::ok(self::day($row['issued_at'])<=gmdate('Y-m-d'));
        $history=self::rows($db,"SELECT id,version,return_type,qty,status,worker_id,variant_id,is_demo,is_internal,
            replacement_issue_id FROM returns WHERE issue_id=? ORDER BY id",[$key]);
        $returned=$exchanged=0;
        foreach ($history as $r) {
            self::ok($r['status']==='completed' && !$r['is_demo'] && !$r['is_internal']
                && $r['worker_id']===$row['worker_id'] && $r['variant_id']===$row['variant_id']);
            if ($r['return_type']==='size_exchange') {
                self::ref($r['replacement_issue_id']);
                $exchanged+=self::positive($r['qty']);
            } else {
                self::ok(in_array($r['return_type'],['return_unworn','return_worn'],true));
                $returned+=self::positive($r['qty']);
            }
        }
        self::ok($row['exchanged_qty']===$exchanged && $row['returned_qty']===$returned);
        $remaining=self::positive(self::positive($row['qty'])-$returned-$exchanged);
        $unit=self::ref($row['unit']);
        $row['history']=$history;
        return [$row,['worker_ref'=>$row['worker_id'],'issue_ref'=>$key,'item_ref'=>$row['variant_id'],
            'quantity'=>$remaining,'unit'=>$unit],$remaining,$unit,[]];
    }

    private static function accessory(PDO $db,string $key): array
    {
        $row=self::one($db,"SELECT a.id,a.version,a.worker_id,a.quantity,a.returned_quantity,a.unit_label,
            a.serial_or_sku tag,a.status accessory_status,h.id handover,h.status,h.version handover_version,h.issued_date,h.return_date,h.returned_at,
            d.id device,d.version device_version,w.worker_code worker,w.version worker_version
            FROM accessories a JOIN handovers h ON h.id=a.handover_id AND h.worker_id=a.worker_id AND h.device_id=a.device_id
            JOIN workers w ON w.id=h.worker_id JOIN devices d ON d.id=a.device_id AND d.batch_id=h.batch_id
            WHERE a.id=? AND w.status IN ('active','offboarding')
            AND ((a.status='issued' AND h.status IN ('issued','acknowledged','replacement_pending_return')
              AND h.returned_at='' AND d.status IN ('issued','return_pending') AND d.assigned_worker_id=w.id
              AND a.returned_quantity=0)
             OR (a.status='missing' AND h.status='returned' AND h.returned_at<>'' AND h.return_date<>''
              AND d.status='in_stock' AND d.assigned_worker_id IS NULL))
            AND a.is_demo=0 AND h.is_demo=0 AND w.is_demo=0 AND d.is_demo=0",[$key]);
        self::ok(self::day($row['issued_date'])<=gmdate('Y-m-d') && is_int($row['returned_quantity']) && $row['returned_quantity']>=0);
        if ($row['status']==='returned') {
            self::ok(self::day($row['return_date'])>=$row['issued_date'] && $row['return_date']<=gmdate('Y-m-d')
                && self::instant($row['returned_at'])<=gmdate('Y-m-d\TH:i:s\Z'));
        }
        $remaining=self::positive(self::positive($row['quantity'])-$row['returned_quantity']);
        $unit=self::ref($row['unit_label']);
        return [$row,['worker_ref'=>$row['worker_id'],'accessory_ref'=>$key,'quantity'=>$remaining,'unit'=>$unit],
            $remaining,$unit,[]];
    }

    private static function equipment(PDO $db,string $key): array
    {
        // Confirmations are append-only and have no version. Bind the current task, assignment and starter too.
        $row=self::one($db,"SELECT c.id,c.confirmation_code,c.confirmed_at,c.desk_or_asset_ref tag,c.starter_id,
            t.id task,t.version task_version,a.id assignment,a.version assignment_version,
            s.starter_code worker,s.version worker_version
            FROM confirmations c JOIN starters s ON s.id=c.starter_id
            JOIN tasks t ON t.id=c.task_id AND t.starter_id=s.id AND t.completed_at=c.confirmed_at
            JOIN assignments a ON a.task_id=t.id AND a.starter_id=s.id AND a.department_queue=t.department_queue
            AND a.desk_or_asset_ref=c.desk_or_asset_ref
            WHERE c.id=? AND c.action_type='confirmed' AND t.category='hardware_equipment' AND t.status='completed'
            AND a.status='completed' AND s.status='started'
            AND t.is_demo=0 AND s.is_demo=0 AND c.is_demo=0 AND a.is_demo=0
            AND t.is_internal=0 AND s.is_internal=0 AND c.is_internal=0 AND a.is_internal=0
            AND NOT EXISTS (SELECT 1 FROM confirmations later WHERE later.task_id=t.id
                AND later.id<>c.id AND later.confirmed_at>=c.confirmed_at)",[$key]);
        self::ok(self::instant($row['confirmed_at'])<=gmdate('Y-m-d\TH:i:s\Z'));
        return [$row,['worker_ref'=>$row['starter_id'],'asset_ref'=>self::ref($row['tag']),
            'confirmed_at'=>$row['confirmed_at']],1,'each',[]];
    }

    public static function source(string $route,PDO $db,string $key,array $input): array
    {
        self::ref($key);
        $fields=['workerCode','assetTag','obligationCode','obligationVersion','confirmedWorker','confirmedCustody'];
        if ($route==='C088') array_push($fields,'receiptCode','receiptVersion');
        if ($route==='C444') array_push($fields,'confirmedPhysicalAsset','taskVersion');
        self::keys($input,$fields);
        self::ok($input['confirmedWorker']===true && $input['confirmedCustody']===true);
        self::ok(in_array($route,self::GROUPS['Custody'],true));
        [$row,$facts,$quantity,$unit,$match]=match($route) {
            'C088'=>self::returnedKey($db,$key),
            'C285'=>self::uniform($db,$key),
            'C434'=>self::accessory($db,$key),
            'C444'=>self::equipment($db,$key),
        };
        self::ok(self::ref($input['workerCode'])===$row['worker'] && self::ref($input['assetTag'])===$row['tag']);
        $match+=['worker'=>$row['worker'],'asset'=>$row['tag'],'item'=>self::ref($input['obligationCode']),
            'version'=>self::positive($input['obligationVersion']),'quantity'=>$quantity,'unit'=>$unit];
        if ($route==='C088') {
            $match+=['receipt'=>self::ref($input['receiptCode']),'receiptVersion'=>self::positive($input['receiptVersion'])];
        }
        if ($route==='C444') {
            self::ok($input['confirmedPhysicalAsset']===true && self::positive($input['taskVersion'])===$row['task_version']);
        }
        $claim=$route==='C444' ? hash('sha256',self::ref($row['starter_id']).'|'.$row['tag']) : $key;
        return ['facts'=>$facts,'match'=>$match,'snapshot'=>[$row],'claim'=>$claim];
    }

    public static function target(string $route,PDO $db,string $key,array $facts,array $match): array
    {
        self::ok(in_array($route,self::GROUPS['Custody'],true));
        $receipt=$route==='C088';
        $id=self::ref($key);
        if ($receipt) {
            $r=self::one($db,"SELECT id,item_id,version,receipt_code,received_date,condition_grade FROM receipts
                WHERE id=? AND status='recorded' AND is_demo=0 AND is_internal=0 AND condition_grade IN ('good','fair')",[$id]);
            self::ok($r['receipt_code']===$match['receipt'] && $r['version']===$match['receiptVersion']
                && $r['received_date']===$match['day']);
            $id=$r['item_id'];
        }
        $item=self::one($db,"SELECT i.id,i.item_code,i.asset_tag,i.version,i.status,i.quantity,i.unit_label,i.category,
            i.returned_at,i.worker_id,i.departure_id,d.version departure_version,d.status departure_status,
            w.worker_code,w.version worker_version FROM items i JOIN departures d ON d.id=i.departure_id
            JOIN workers w ON w.id=i.worker_id AND w.id=d.worker_id
            WHERE i.id=? AND d.status IN ('scheduled','in_progress') AND w.status='offboarding'
            AND i.is_demo=0 AND d.is_demo=0 AND w.is_demo=0 AND i.is_internal=0 AND w.is_internal=0 AND d.is_internal=0",[$id]);
        self::ok($item['asset_tag']===$match['asset'] && $item['worker_code']===$match['worker']
            && $item['item_code']===$match['item'] && $item['version']===$match['version']
            && $item['unit_label']===$match['unit']);
        $receipts=self::rows($db,"SELECT id,version,status,worker_id,departure_id,quantity_returned,is_internal,is_demo,
            received_date FROM receipts WHERE item_id=? AND status='recorded' ORDER BY id",[$id]);
        $returned=0;
        foreach ($receipts as $entry) {
            self::ok(!$entry['is_demo'] && !$entry['is_internal'] && $entry['worker_id']===$item['worker_id']
                && $entry['departure_id']===$item['departure_id'] && self::day($entry['received_date'])<=($match['day']??gmdate('Y-m-d')));
            $returned+=self::positive($entry['quantity_returned']);
        }
        $qty=self::positive($item['quantity']);
        if ($receipt) {
            self::ok($item['category']==='Access Keys' && $item['status']==='returned' && $r['received_date']===$item['returned_at']
                && count($receipts)===1 && $receipts[0]['id']===$key && $qty===1 && $returned===1);
            return [$item,$receipts,$r];
        }
        self::ok($item['status']==='outstanding' && $qty-$returned===$match['quantity'] && $returned<$qty);
        if ($route==='C444') {
            self::ok($qty===1 && $item['category']==='Laptops & Devices');
        } else {
            self::ok($facts['quantity']===$match['quantity'] && $facts['unit']===$match['unit']);
            self::ok($route==='C285' ? in_array($item['category'],['Tools & PPE','Uniforms'],true)
                : in_array($item['category'],['Laptops & Devices','Mobile Phones'],true));
        }
        return [$item,$receipts];
    }
}
