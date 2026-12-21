<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/** Owner-only proposals. The guest databases are opened read-only even for a receiver decision. */
final class OperationsReview extends ReviewedReader
{
    private static function query(string $id,bool $source): string
    {
        // Select only the fields needed for the owner mapping and its revision proof.
        return match ([$id,$source]) {
            ['C023',true]=>"SELECT e.id,e.version,t.stop_ref||' / '||s.service_code||' / '||e.quantity||' '||e.unit_label code,
                e.property_id property_ref,e.service_id,s.service_code,s.version service_version,t.id stop,t.version stop_version,
                p.version property_version,CAST(e.quantity AS INTEGER) quantity,e.unit_label unit
                FROM extras e JOIN services s ON s.id=e.service_id JOIN properties p ON p.id=e.property_id
                JOIN stops t ON t.id=e.stop_id AND t.property_id=p.id
                WHERE e.status='active' AND TRIM(e.crew_verified_by)<>'' AND s.active=1 AND p.status='active' AND t.status='completed'
                    AND e.is_demo=0 AND s.is_demo=0 AND p.is_demo=0 AND t.is_demo=0 AND e.unit_label=s.unit_label
                    AND e.unit_label IN ('each','visit','hour') AND e.quantity=CAST(e.quantity AS INTEGER)
                    AND e.quantity BETWEEN 1 AND 10000 AND TRIM(s.service_code)<>''",
            ['C023',false]=>"SELECT 'review' id,version,'Review inbox' code FROM settings WHERE setup_completed=1",
            ['C117',true]=>"SELECT f.id||':'||json_extract(d.value,'$.course_id') id,g.version,
                g.booking_ref||' / '||json_extract(d.value,'$.dish_code')||' / '||g.service_date||' '||g.sitting_time code,
                f.id freeze_id,g.id group_id,json_extract(d.value,'$.course_id') course,json_extract(d.value,'$.count') portions,
                g.service_date,g.sitting_time
                FROM freezes f JOIN dining_groups g ON g.id=f.dining_group_id,
                    json_each(CASE WHEN json_valid(f.course_totals_json) THEN f.course_totals_json ELSE '[]' END) bucket,
                    json_each(bucket.value,'$.dishes') d
                WHERE f.action_type='frozen' AND g.status='frozen' AND g.is_frozen=1 AND g.frozen_at=f.created_at
                    AND f.unresolved_seats_snapshot=0 AND f.total_guests_snapshot=f.resolved_seats_snapshot
                    AND f.is_demo=0 AND g.is_demo=0 AND TRIM(json_extract(d.value,'$.course_id'))<>''
                    AND TRIM(json_extract(d.value,'$.dish_code'))<>'' AND json_type(d.value,'$.count')='integer'
                    AND json_extract(d.value,'$.count') BETWEEN 1 AND f.resolved_seats_snapshot
                    AND NOT EXISTS (SELECT 1 FROM freezes later WHERE later.dining_group_id=g.id AND later.rowid>f.rowid)",
            ['C117',false]=>"SELECT o.id,o.version,a.account_code||' / '||p.sku||' / '||
                CASE o.day_of_week WHEN 1 THEN 'Mon' WHEN 2 THEN 'Tue' WHEN 3 THEN 'Wed' WHEN 4 THEN 'Thu'
                WHEN 5 THEN 'Fri' WHEN 6 THEN 'Sat' WHEN 7 THEN 'Sun' END code,
                o.account_id,a.version account_version,p.id product,p.version product_version
                FROM standing_orders o JOIN products p ON p.id=o.product_id JOIN accounts a ON a.id=o.account_id
                WHERE o.status='active' AND p.status='active' AND a.status='active' AND p.unit_label='roll'
                    AND o.is_demo=0 AND p.is_demo=0 AND a.is_demo=0",
            ['C120',true]=>"SELECT r.id,i.version,r.return_code||' / '||p.cup_type_code code,
                i.id issue,p.id cup,p.version cup_version,p.cup_type_code cup_type,r.returned_at,
                s.id station,s.version station_version
                FROM returns r JOIN issues i ON i.id=r.issue_id AND i.cup_id=r.cup_id
                JOIN cups p ON p.id=r.cup_id JOIN stations s ON s.id=r.return_station_id
                WHERE i.status='returned_refunded' AND r.cup_condition='good' AND i.returned_at=r.returned_at
                    AND i.issued_at<=r.returned_at AND r.returned_at<=strftime('%Y-%m-%dT%H:%M:%SZ','now')
                    AND r.issue_station_id=i.issue_station_id
                    AND i.cup_number=p.cup_number AND r.cup_number=p.cup_number AND s.status='active'
                    AND NOT EXISTS (SELECT 1 FROM issues newer WHERE newer.cup_id=i.cup_id AND newer.rowid>i.rowid)
                    AND r.return_station_id=i.return_station_id AND p.current_station_id=s.id AND p.status='returned_dirty'
                    AND TRIM(p.cup_type_code)<>'' AND i.is_demo=0 AND p.is_demo=0 AND s.is_demo=0 AND r.is_demo=0",
            ['C120',false]=>"SELECT id,version,sku code FROM products WHERE status='active' AND unit='ea'
                AND returnable_to_store=1 AND is_demo=0",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
    }

    private static function choice(array $row,bool $exact): array
    {
        $item=['id'=>(string)$row['id'],'version'=>$row['version'],'code'=>$row['code']];
        PolicyFailure::check(is_int($item['version']) && $item['version']>0 && $item['id']!=='' && strlen($item['id'])<=100
            && is_string($item['code']) && trim($item['code'])!=='' && strlen($item['code'])<=120,'invalid_record',409);
        return $item+($exact?['proof'=>hash('sha256',MiningContract::canonical($row))]:['label'=>$item['code']]);
    }

    public static function choices(PDO $db,string $id,bool $source,string $key,bool $exact=false): array
    {
        $sql=self::query($id,$source);
        $op=$exact?'=':'>';
        $limit=$exact?2:51;
        $q=$db->prepare("SELECT * FROM ($sql) q WHERE CAST(id AS TEXT)$op? ORDER BY CAST(id AS TEXT) LIMIT $limit");
        $q->execute([$key]);
        return array_map(static fn(array $row)=>self::choice($row,$exact),$q->fetchAll(PDO::FETCH_ASSOC));
    }

    private function bound(array $c,bool $source,array $binding): array
    {
        $app=$c[$source?'source_install':'destination_install'];
        $sql=self::query($c['route'],$source);
        return $this->snapshot($app,static function(PDO $db) use ($sql,$binding) {
            self::one($db,'SELECT 1 FROM settings WHERE setup_completed=1',[],'setup_required');
            $row=self::one($db,"SELECT * FROM ($sql) q WHERE CAST(id AS TEXT)=?",[$binding['id']]);
            PolicyFailure::check(MiningContract::canonical(self::choice($row,true))===MiningContract::canonical($binding),
                'stale_record',409);
            return $row;
        });
    }

    public function ownerReview(array $p,string $operation,array $c,array $fields): array
    {
        $id=$p['recipe'];
        PolicyFailure::check(in_array($operation,['propose','review'],true) && ($c['hostBindings']??null) instanceof RequestBindings);
        $entry=$this->verifyContext($id,$operation,$c,$fields);
        $row=$this->bound($c,true,$p['map']['source']);
        $target=$this->bound($c,false,$p['map']['destination']);
        PolicyFailure::check($c['record']===$row['id'] && $c['version']===$row['version'],'stale_record',409);
        if ($id==='C023') {
            // A verified extra is evidence for a possible future option only. No quote, price or accounting period.
            $c=$c['hostBindings']->bind($c,$row);
            $bindings=[
                'property_ref'=>['origin'=>'source','class'=>'document'],
                'service_code'=>['origin'=>'source','class'=>'service','values'=>[$row['service_code']]],
                'quantity'=>['origin'=>'source','class'=>'quantity','unit'=>$row['unit'],'scale'=>0],
                'unit'=>['origin'=>'source','class'=>'unit','values'=>[$row['unit']]],
            ];
            $contract=FieldContract::fromDesign($entry,RouteCatalogue::types(),$bindings,$fields);
            $facts=['property_ref'=>self::alias($c,'property_ref','property_ref:'.$row['property_ref']),
                'service_code'=>$row['service_code'],'quantity'=>(string)$row['quantity'],'unit'=>$row['unit']];
            return RoutePolicy::project($contract,$operation,$c,$fields,$facts,[])['source'];
        }
        PolicyFailure::check(($p['materialMatch']??false)===true,'missing_mapping',409);
        $c['target']=$target['id'];
        $c['target_version']=$target['version'];
        if ($id==='C117') {
            $c['record']=$c['mapped_record']=$row['freeze_id'];
            $c['course']=$row['course'];
            $c['product']=$target['product'];
            $clock=self::clock($row['service_date'],$row['sitting_time'],$c);
            PolicyFailure::check($clock->getTimestamp()>time(),'not_actionable',409);
            $c['service_instant']=$clock->format(DATE_ATOM);
            $c['local_revisions']=['order_ref'=>$target['version'],'product_ref'=>$target['product_version']];
        } else {
            $c['cup_type']=$row['cup_type'];
            $c['local_revisions']=['product_ref'=>$target['version']];
        }
        $facts=(new OperationsReader($this->native))->read($id,$operation,$c,$fields)['source'];
        if ($id==='C120') {
            $bound=$c['hostBindings']->bind($c,$facts);
            $facts['station_ref']=self::alias($bound,'station_ref','station_ref:'.$row['station']);
        }
        return $facts;
    }
}
