<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use FormLogic\Services\NativeAppService;
use PDO;

/** Multi-record owner bindings. Keep collection and garden member IDs in their own databases. */
final class MaterialMapping
{
    public const TARGETS=[
        'plot_ref'=>"SELECT a.id,a.version,p.plot_code||' / '||a.allocation_code code FROM allocations a
            JOIN plots p ON p.id=a.plot_id JOIN members m ON m.id=a.member_id JOIN periods t ON t.id=a.period_id
            WHERE p.status='active' AND a.status='active' AND t.status='active' AND m.status='active'
            AND p.is_demo=0 AND a.is_demo=0 AND m.is_demo=0 AND t.is_demo=0",
        'standing_order'=>"SELECT s.id,s.version,a.account_code||' / '||p.sku code FROM standing_orders s
            JOIN products p ON p.id=s.product_id JOIN accounts a ON a.id=s.account_id
            WHERE p.unit_label='roll' AND s.status='active' AND p.status='active' AND a.status='active'
            AND s.is_demo=0 AND p.is_demo=0 AND a.is_demo=0",
    ];

    public static function related(PDO $db,string $id,bool $source,string $key): array
    {
        $sql=match([$id,$source]) {
            ['C175',true]=>"SELECT d.member_id,m.version FROM distributions d JOIN members m ON m.id=d.member_id WHERE d.id=?",
            ['C175',false]=>"SELECT a.plot_id,p.version plot_version,a.member_id,m.version member_version,t.id period,t.version
                FROM allocations a JOIN plots p ON p.id=a.plot_id JOIN members m ON m.id=a.member_id
                JOIN periods t ON t.id=a.period_id WHERE a.id=?",
            ['C346',true]=>"SELECT c.meal_id,c.box_id,m.version FROM choices c JOIN meals m ON m.id=c.meal_id WHERE c.id=?",
            ['C346',false]=>"SELECT p.id product,p.version,s.account_id,a.version account_version
                FROM standing_orders s JOIN products p ON p.id=s.product_id JOIN accounts a ON a.id=s.account_id WHERE s.id=?",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
        $stmt=$db->prepare($sql);
        $stmt->execute([$key]);
        $r=$stmt->fetch(PDO::FETCH_ASSOC);
        PolicyFailure::check(is_array($r) && !$stmt->fetch(),'missing_mapping',409);
        return $r;
    }

    public static function proof(string $id,bool $source,string $key,array $related): string
    {
        return hash_hmac('sha256',MiningContract::canonical([$id,$source,$key,$related]),MiningContract::epoch());
    }

    public static function resolve(NativeAppService $native,array $policy,array $c): array
    {
        PolicyFailure::check(($policy['materialMatch']??false)===true,'missing_mapping',409);
        $id=$policy['recipe'];
        $rows=[];
        foreach (['source','destination'] as $side) {
            $source=$side==='source';
            $m=$policy['map'][$side];
            $row=$native->withDatabase($policy[$side]['app'],static fn(PDO $db)=>self::related($db,$id,$source,$m['id']),requirePrimary:true);
            PolicyFailure::check($m['proof']===self::proof($id,$source,$m['id'],$row),'mapping_changed',409);
            $rows[$side]=$row;
        }
        $a=$rows['source'];
        $b=$rows['destination'];
        if ($id==='C175') {
            $c['collection_member']=$a['member_id'];
            $c['unit']='g';
            $local=['plot_ref'=>[$b['plot_id'],$b['plot_version']],'garden_member'=>[$b['member_id'],$b['member_version']]];
        } else {
            $c['bound_meal']=$a['meal_id'];
            $c['bound_box']=$a['box_id'];
            $c['one_roll_per_portion']=true;
            $local=['bakery_product'=>[$b['product'],$b['version']]];
        }
        foreach ($local as $name=>[$key,$version]) {
            $c['local'][$name]=['authority'=>$c['destination_install'],'revision'=>$version,'value'=>$key];
            $c['local_revisions'][$name]=$version;
        }
        return $c;
    }
}
