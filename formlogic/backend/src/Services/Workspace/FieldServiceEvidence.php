<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/** Fixed review queries for field service, construction and delivery discrepancies. */
final class FieldServiceEvidence extends ReviewedReader
{
    use EvidenceReview;

    private const PLANS = [
        'C031'=>"SELECT u.id unit_ref, u.model_number model_code, u.serial_number serial_no, u.site_id site_ref
            FROM units u JOIN sites p ON p.id=u.site_id WHERE u.id=? AND u.version=? AND u.status='active'
            AND u.installed_on<>'' AND u.serial_number<>'' AND u.model_number<>'' AND u.is_demo=0 AND p.is_demo=0
            AND NOT EXISTS (SELECT 1 FROM units x WHERE x.serial_number=u.serial_number AND x.id<>u.id AND x.is_demo=0)",
        'C032'=>"SELECT f.unit_id unit_ref, w.id warranty_ref, f.fault_code
            FROM faults f JOIN units u ON u.id=f.unit_id AND u.site_id=f.site_id JOIN warranties w ON w.unit_id=u.id
            WHERE f.id=? AND f.version=? AND f.status='open' AND u.status='active' AND w.status='active'
            AND f.reported_on BETWEEN w.starts_on AND w.expires_on AND COALESCE(f.warranty_claim_ref,'')=''
            AND f.is_demo=0 AND u.is_demo=0 AND w.is_demo=0",
        'C039'=>"SELECT c.project_id project_ref, a.room_id room_ref, c.id choice_ref, p.id revision_ref
            FROM approvals p JOIN choices c ON p.choice_id=c.id AND p.project_id=c.project_id
            JOIN allowances a ON a.id=c.allowance_id AND p.allowance_id=a.id AND c.project_id=a.project_id
            WHERE p.id=? AND c.version=? AND p.decision='approved' AND c.status IN ('approved','frozen')
            AND a.category='Joinery & Benchtops' AND p.selected_total_cents_snapshot=c.selected_total_cents
            AND p.is_demo=0 AND c.is_demo=0 AND a.is_demo=0",
        'C040'=>"SELECT a.room_id room_ref, c.product_id material_ref, p.approved_at
            FROM choices c JOIN approvals p ON p.choice_id=c.id AND p.project_id=c.project_id
            JOIN allowances a ON a.id=c.allowance_id AND p.allowance_id=a.id AND c.project_id=a.project_id
            WHERE c.id=? AND c.version=? AND p.decision='approved' AND c.status IN ('approved','frozen')
            AND a.category='Tiles & Flooring' AND p.selected_total_cents_snapshot=c.selected_total_cents
            AND c.product_id<>'' AND p.is_demo=0 AND c.is_demo=0 AND a.is_demo=0",
        'C042'=>"SELECT t.drawing_id drawing_ref, t.revision_id revision_ref, i.id issue_ref
            FROM issues i JOIN issue_items t ON t.issue_id=i.id WHERE t.id=? AND i.version=?
            AND i.status='issued' AND i.issued_at<>'' AND t.is_demo=0 AND i.is_demo=0",
        'C047'=>"SELECT job_id job_ref, id pack_ref, packed_panels_count piece_count, packed_at ready_at
            FROM packs WHERE id=? AND version=? AND status='ready' AND packed_panels_count=total_panels_expected
            AND packed_panels_count>0 AND packed_at<>'' AND is_demo=0",
        'C053'=>"SELECT id instrument_ref, next_calibration_due check_due_date FROM instruments
            WHERE id=? AND version=? AND active=1 AND is_demo=0 AND next_calibration_due<>''",
        'C059'=>"SELECT order_id order_ref, item_id item_ref, exception_type exception_code FROM exceptions
            WHERE id=? AND version=? AND status='open' AND item_id<>'' AND exception_type IN ('missing','damaged_in_transit','short_shipped')
            AND COALESCE(supplier_claim_ref,'')='' AND is_demo=0",
        'C063'=>"SELECT d.docket_id docket_ref, c.id container_ref, d.claimed_qty_delta difference_qty, c.unit_label unit
            FROM disputes d JOIN containers c ON c.id=d.container_id WHERE d.id=? AND d.version=? AND d.status='open'
            AND d.dispute_type='count_mismatch' AND d.claimed_qty_delta<>0 AND c.status='active' AND d.is_demo=0 AND c.is_demo=0",
        'C070'=>"SELECT m.set_id set_ref, m.vehicle_id vehicle_ref, m.to_rack_id rack_ref, m.created_at moved_at
            FROM movements m JOIN sets t ON t.id=m.set_id AND t.vehicle_id=m.vehicle_id AND t.rack_id=m.to_rack_id
            WHERE m.id=? AND t.version=? AND t.status='stored' AND m.movement_type='relocate' AND m.is_demo=0 AND t.is_demo=0
            AND NOT EXISTS (SELECT 1 FROM movements n WHERE n.set_id=t.id AND n.id<>m.id AND n.created_at>=m.created_at AND n.is_demo=0)",
    ];

    protected function evidence(string $id,string $op,array $c,array $selected): array
    {
        $route=$this->verifyContext($id,$op,$c,$selected);
        PolicyFailure::check(isset(self::PLANS[$id]),'field_evidence_unavailable',409);
        $row=$this->snapshot($c['source_install'],static fn(PDO $db)=>self::one($db,self::PLANS[$id],[$c['record'],$c['version']]));
        if (($c['hostBindings']??null) instanceof RequestBindings) $c=$c['hostBindings']->bind($c,$row);
        $bindings=$values=[];
        foreach ($selected as $key) {
            $value=$row[$key] ?? null;
            if (str_ends_with($key,'_ref')) {
                $m=$c['alias_bindings'][$key] ?? null;
                PolicyFailure::check($value!==null && $value!=='' && ($m['active'] ?? false)===true
                    && is_int($m['expires_at'] ?? null) && $m['expires_at']>time()
                    && preg_match('/^[a-zA-Z0-9_-]{22,128}$/D',$m['value'] ?? '')===1,'missing_mapping',409);
                foreach (['purpose','source_install','destination_install','source_site','source_business'] as $scope) {
                    PolicyFailure::check(isset($c[$scope]) && ($m[$scope] ?? null)===$c[$scope],'missing_mapping',409);
                }
                $value=self::alias($c,$key,$key.':'.$value);
                $binding=['class'=>'document'];
            } elseif (str_ends_with($key,'_at')) {
                $binding=['class'=>'instant'];
                $value=['value'=>$value,'zone'=>'UTC'];
            } elseif ($key==='difference_qty') {
                PolicyFailure::check(is_int($value) && $value!==0 && $row['unit']===($c['approved_unit'] ?? null),'unit_mismatch',409);
                $binding=['class'=>'quantity','scale'=>0,'unit'=>$row['unit']];
                $value=(string)$value;
            } else {
                $binding=match($key) {
                    'serial_no'=>['class'=>'asset'],
                    'check_due_date'=>['class'=>'date'],
                    'piece_count'=>['class'=>'count','min'=>1,'max'=>100000],
                    'unit'=>['class'=>'unit','values'=>[$c['approved_unit']]],
                    'model_code','fault_code','exception_code'=>['class'=>'status','values'=>$c['approved_codes'][$key] ?? []],
                    default=>throw new PolicyFailure('invalid_contract',422),
                };
            }
            $bindings[$key]=['origin'=>'source']+$binding;
            $values[$key]=$value;
        }
        $contract=FieldContract::fromDesign($route,RouteCatalogue::types(),$bindings,$selected);
        return [$contract,$values,[]];
    }
}
