<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use FormLogic\Services\NativeAppService;
use PDO;

/** No authority to edit a docket, adjust a balance, reopen a period or void a movement. */
final class StockTransfer
{
    public function __construct(private NativeAppService $native) {}

    public static function payload(array $document, array $map, bool $reverse): array
    {
        $a=$map['destination']['id'];
        $b=$map['destination']['holding']['id'];
        PolicyFailure::check(is_string($a) && is_string($b) && $a!=='' && $b!=='' && $a!==$b,'different_piles_required',409);
        $number=$document['docket_number'];
        PolicyFailure::check(is_string($number) && preg_match('~^[A-Za-z0-9][A-Za-z0-9 ./_-]{0,35}$~D',$number)===1, 'unsupported_docket',409);
        $date=$document['dispatch_date'] ?? null;
        $movementDate=$reverse ? ($document['reversal_date'] ?? null) : $date;
        foreach ([$date,$movementDate] as $value) {
            PolicyFailure::check(is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$value,$parts)
                && checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1]),'invalid_date',409);
        }
        PolicyFailure::check($movementDate>=$date,'invalid_date',409);
        return [
            'from_pile_id'=>$reverse ? $b : $a, 'to_pile_id'=>$reverse ? $a : $b,
            'movement_date'=>$movementDate,
            'docket_ref'=>($reverse ? 'REV-' : '').$number, 'qty_kg'=>MiningAdapter::kilograms($document['net_kg']),
        ];
    }

    /**
     * FL-112 can only void an issued docket via a staff-approved reversal. Check
     * that local evidence without exporting the approver, reason or any prices.
     * During posting reserve the source writer until FL-115 has answered, so a
     * concurrent void cannot slip between the last check and the guest action.
     * No business data is modified here. Recovery still uses the guest receipt.
     */
    public function withDocket(string $source,array $policy,array $doc,?callable $post=null): ?string
    {
        return $this->native->withDatabase($source,static function (PDO $db) use ($policy,$doc,$post) {
            if ($post===null) $db->exec('PRAGMA query_only=ON');
            $db->exec($post===null ? 'BEGIN' : 'BEGIN IMMEDIATE');
            try {
                self::checkDocket($db,$policy,$doc);
                return $post===null ? null : $post();
            } finally {
                $db->exec('ROLLBACK');
            }
        },requirePrimary:true);
    }

    private static function checkDocket(PDO $db,array $policy,array $doc,string $projection=''): array
    {
        $extra=match ($projection) {
            'C161'=>',d.created_at AS issued_at',
            'C162'=>',r.reversal_ref,r.created_at AS reversed_at',
            default=>'',
        };
        $s=$db->prepare("SELECT d.status,d.version,r.reversal_date,
                CASE WHEN r.restored_kg=d.net_kg AND trim(r.approved_by)<>'' AND r.is_demo=0
                    AND r.reversal_date>=d.dispatch_date THEN 1 ELSE 0 END AS approved $extra
            FROM dockets d JOIN products p ON d.product_id=p.id
            LEFT JOIN reversals r ON r.docket_id=d.id
            WHERE d.id=? AND d.docket_number=? AND d.dispatch_date=? AND d.net_kg=? AND d.is_demo=0
              AND p.id=? AND p.product_code=? AND p.version=? AND p.status='active' AND p.is_demo=0
              AND EXISTS (SELECT 1 FROM settings WHERE trim(quarry_site)=? AND weight_unit=? AND setup_completed=1)");
        $product=$policy['map']['source'];
        $s->execute([$doc['id'],$doc['docket_number'],$doc['dispatch_date'],$doc['net_kg'],
            $product['id'],$product['code'],$product['version'],$policy['source']['site'],$policy['source']['unit']]);
        $rows=$s->fetchAll(PDO::FETCH_ASSOC);
        PolicyFailure::check(count($rows)===1,'stale_record',409);
        $live=$rows[0];
        if ($live['status']==='voided') {
            PolicyFailure::check($live['approved']===1,'missing_reversal',409);
            if ($doc['status']==='issued' && $live['version']===$doc['version']+1) {
                throw new PolicyFailure('void_before_post',409);
            }
            PolicyFailure::check($live['reversal_date']===($doc['reversal_date']??null),'stale_record',409);
        } else {
            PolicyFailure::check($live['status']==='issued' && $live['reversal_date']===null,'stale_record',409);
        }
        PolicyFailure::check($live['status']===$doc['status'] && $live['version']===$doc['version'],'stale_record',409);
        return $live;
    }

    /**
     * C161/C162 typed domain adapter for the reviewed pack fixture. The caller
     * must supply a freshly authorised host policy and the selected route keys.
     * No HTTP action, implicit grant or guest write is provided by this method.
     * Keep native business dates separate from committed UTC creation instants.
     */
    public function projection(string $route,array $fields,array $policy,string $record,int $version,?array $original=null): array
    {
        $required=match ($route) {
            'C161'=>['docket_ref','product_ref','pile_ref','mass_qty','unit','issued_at'],
            'C162'=>['reversal_ref','docket_ref','movement_ref','mass_qty','unit','reversed_at'],
            default=>throw new PolicyFailure('unknown_contract',422),
        };
        PolicyFailure::check(array_is_list($fields) && count($fields)===count($required),'fields_required',422);
        foreach ($required as $field) {
            PolicyFailure::check(in_array($field,$fields,true),'fields_required',422);
        }
        $source=$policy['source'];
        $destination=$policy['destination'];
        PolicyFailure::check($policy['recipe']==='stockpile' && $source['type']==='weighbridge' && $destination['type']==='stockpile'
            && $source['business'] && $source['business']===$destination['business'] && $source['site']===$destination['site']
            && $policy['epoch']===MiningContract::epoch(),'revalidation_required',409);
        ConnectionScope::expires($policy['expiresAt']??null);
        $adapter=new MiningAdapter($this->native);
        foreach ([$source,$destination] as $instance) {
            $live=$adapter->describe($instance['app']);
            PolicyFailure::check($live===array_intersect_key($instance,$live),'instance_changed',409);
            PolicyFailure::check(in_array($live['unit'],['t','kg'],true),'invalid_units',409);
        }
        $map=$policy['map'];
        PolicyFailure::check($map===$adapter->mapping($source['app'],$destination['app'],'stockpile',
            $policy['reference'],$map['destination']['id'],$map['destination']['holding']['id']),'mapping_changed',409);
        $doc=$adapter->document($source['app'],'stockpile',$map,$record);
        PolicyFailure::check($doc['version']===$version,'stale_record',409);
        $reverse=$route==='C162';
        PolicyFailure::check($doc['status']===($reverse?'voided':'issued'),'not_actionable',409);
        $movement=self::payload($doc,$map,$reverse);
        $local=$this->native->withDatabase($source['app'],static function (PDO $db) use ($route,$doc,$policy) {
            $db->exec('PRAGMA query_only=ON');
            return self::checkDocket($db,$policy,$doc,$route);
        },requirePrimary:true);
        $instant=$local[$reverse?'reversed_at':'issued_at'];
        $format='Y-m-d\TH:i:s\Z';
        $time=is_string($instant) ? \DateTimeImmutable::createFromFormat('!'.$format,$instant,new \DateTimeZone('UTC')) : false;
        PolicyFailure::check($time && $time->format($format)===$instant,'invalid_instant',409);
        $mass=(string)$movement['qty_kg'];
        if (!$reverse) {
            return ['docket_ref'=>$doc['docket_number'],'product_ref'=>$map['source']['id'],'pile_ref'=>$map['destination']['id'],
                'mass_qty'=>$mass,'unit'=>'kg','issued_at'=>$instant];
        }
        PolicyFailure::check($original && $original['kind']==='docket.issued' && $original['status']==='delivered'
            && $original['approver'] && $original['receipt'] && $original['business_id']===$source['business']
            && $original['origin_id']===$source['app'] && $original['destination_id']===$destination['app']
            && $original['resource_id']===$record && (int)$original['resource_version']+1===$version,'missing_dispatch',409);
        $posted=$this->receipt($destination['app'],$original['id'],self::payload($doc,$map,false));
        PolicyFailure::check($posted===$original['receipt'],'dispatch_conflict',409);
        $ref=$local['reversal_ref'];
        PolicyFailure::check(is_string($ref) && preg_match('/^[A-Za-z0-9._-]{1,100}$/D',$ref)===1,'invalid_reference',409);
        return ['reversal_ref'=>$ref,'docket_ref'=>$doc['docket_number'],'movement_ref'=>$posted,
            'mass_qty'=>$mass,'unit'=>'kg','reversed_at'=>$instant];
    }

    /** Capture the one open business period, independently of any displayed date format. */
    private static function openPeriod(PDO $db,string $date): array
    {
        $s=$db->prepare("SELECT id,start_date,end_date,version,status FROM periods WHERE is_demo=0
            AND start_date<=? AND end_date>=? LIMIT 2");
        $s->execute([$date,$date]);
        $rows=$s->fetchAll(PDO::FETCH_ASSOC);
        return count($rows)===1 && $rows[0]['status']==='open'?$rows[0]:[];
    }

    public function period(string $app,string $date): array
    {
        return $this->native->withDatabase($app,static function(PDO $db) use ($date) {
            $db->exec('PRAGMA query_only=ON');
            return self::openPeriod($db,$date);
        },requirePrimary:true);
    }

    /**
     * The native movement.create handler saves its idempotency response inside the
     * same SQLite transaction as the movement. A manual docket reference is NOT a receipt.
     */
    public function receipt(string $app, string $event, array $payload, ?array $approvedPeriod=null): ?string
    {
        PolicyFailure::check($app===$this->native->databaseAppId($app),'independent_primary_required',409);
        return $this->native->withDatabase($app, static function(PDO $db) use ($event,$payload,$approvedPeriod) {
            $db->exec('PRAGMA query_only=ON');
            $db->beginTransaction();
            try {
                return self::readReceipt($db,$event,$payload,$approvedPeriod);
            } finally {
                $db->rollBack();
            }
        }, requirePrimary: true);
    }

    private static function readReceipt(PDO $db,string $event,array $payload,?array $approvedPeriod): ?string
    {
        $s=$db->prepare("SELECT request_hash,response_json FROM idempotency_keys WHERE idem_key=?
            AND scope='movement.create' AND actor_id='workspace-stock' AND status_code=201");
        $s->execute(['movement.create:workspace-stock:'.$event]);
        $body=$s->fetch(PDO::FETCH_ASSOC);
        $r=$db->prepare("SELECT m.id,m.from_pile_id,m.to_pile_id,m.qty_kg,m.movement_date,m.status,m.is_demo,m.recorded_by,
            p.id AS period_id FROM movements m LEFT JOIN periods p ON p.id=m.period_id AND p.is_demo=0
            AND m.movement_date BETWEEN p.start_date AND p.end_date WHERE m.docket_ref=?");
        $r->execute([$payload['docket_ref']]);
        $rows=$r->fetchAll(PDO::FETCH_ASSOC);
        if ($body!==false) {
            // Match SoftnKit Idempotency::execute. This command has scalar fields only.
            ksort($payload);
            $digest=hash('sha256','movement.create|workspace-stock|'.json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
            $id=json_decode($body['response_json'],true,32,JSON_THROW_ON_ERROR)['movement']['id'] ?? null;
            PolicyFailure::check($body['request_hash']===$digest && is_string($id) && count($rows)===1
                && $rows[0]['period_id']!==null && $rows[0]['id']===$id && $rows[0]['status']==='posted'
                && $rows[0]['is_demo']===0 && $rows[0]['recorded_by']==='workspace-stock',
                'receipt_conflict',409);
            foreach (['from_pile_id','to_pile_id','qty_kg','movement_date'] as $field) {
                PolicyFailure::check($rows[0][$field]===$payload[$field],'receipt_conflict',409);
            }
            return $id;
        }
        PolicyFailure::check(!$rows,'manual_movement',409);
        if ($approvedPeriod!==null) {
            PolicyFailure::check($approvedPeriod && self::openPeriod($db,$payload['movement_date'])===$approvedPeriod,
                'period_unavailable',409);
        }
        return null;
    }

    public function post(string $app, int $generation, string $event, array $payload,array $approvedPeriod): string
    {
        if (($found=$this->receipt($app,$event,$payload,$approvedPeriod))!==null) return $found;
        $result=$this->native->containerRequest($app,[
            'method'=>'POST','path'=>'/api/movements','query'=>'',
            'headers'=>(object)['content-type'=>'application/json','idempotency-key'=>$event],
            'bodyBase64'=>base64_encode(json_encode($payload+['idempotency_key'=>$event],JSON_THROW_ON_ERROR)),
        ],['formlogic'=>['appId'=>$app,'userId'=>'workspace-stock','roleId'=>'staff']],$generation, requirePrimary: true);
        if ($result['status']>=500) throw new PolicyFailure('destination_unavailable',503);
        PolicyFailure::check(in_array($result['status'],[200,201],true),'movement_rejected',409);
        return $this->receipt($app,$event,$payload) ?? throw new PolicyFailure('receipt_missing',409);
    }
}
