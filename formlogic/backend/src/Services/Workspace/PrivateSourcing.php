<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/** Private purchasing projections for SourcingReader. No customer or worker fields leave the source. */
trait PrivateSourcing
{
    private const PRIVATE_SOURCES = [
        'C015'=>'FL-008','C221'=>'FL-170','C226'=>'FL-175','C390'=>'FL-147','C403'=>'FL-168','C443'=>'FL-233',
    ];

    private static function privateSource(PDO $db,string $id,array $approval): array
    {
        $ref=$approval['record'];
        $row=match($id) {
            'C015'=>self::one($db,"SELECT p.box_id,p.qty_unit unit,p.version,SUM(i.missing_qty-i.resolved_qty) quantity
                FROM pieces p JOIN boxes b ON b.id=p.box_id JOIN piece_incidents i ON i.piece_id=p.id AND i.box_id=b.id
                WHERE p.id=? AND b.status='missing_pieces' AND p.missing_qty>0 AND p.expected_qty>=p.missing_qty
                AND p.is_demo=0 AND b.is_demo=0 AND i.is_demo=0 AND i.status='open'
                GROUP BY p.id HAVING MIN(i.resolved_qty)>=0 AND MIN(i.missing_qty-i.resolved_qty)>0
                AND SUM(i.missing_qty-i.resolved_qty)=p.missing_qty",[$ref]),
            'C221'=>self::one($db,"SELECT c.version,c.kit_id,c.unit_label unit,SUM(e.missing_qty-e.resolved_qty) quantity
                FROM kit_components c JOIN kits k ON k.id=c.kit_id JOIN exceptions e ON e.kit_id=k.id AND e.kit_component_id=c.id
                WHERE c.id=? AND c.is_required=1 AND c.present_qty>=0 AND c.status='missing'
                AND k.status IN ('incomplete','quarantined') AND e.status='open' AND e.issue_type='missing_required'
                AND c.is_demo=0 AND k.is_demo=0 AND e.is_demo=0
                GROUP BY c.id HAVING MIN(e.resolved_qty)>=0 AND MIN(e.missing_qty-e.resolved_qty)>0
                AND SUM(e.missing_qty-e.resolved_qty)=c.required_qty-c.present_qty",[$ref]),
            'C226'=>self::one($db,"SELECT g.version,b.belt_size,'each' unit,b.quantity,COUNT(DISTINCT d.student_id) contributors,
                    b.version draft_version
                FROM gradings g JOIN belt_orders b ON b.grading_id=g.id JOIN ranks r ON r.id=b.rank_id
                JOIN decisions d ON d.grading_id=g.id AND d.target_rank_id=b.rank_id AND d.awarded_rank_id=b.rank_id
                JOIN invitations i ON i.id=d.invitation_id AND i.grading_id=g.id AND i.student_id=d.student_id
                    AND i.belt_size_snapshot=b.belt_size COLLATE BINARY AND i.target_rank_id=b.rank_id
                WHERE g.id=? AND b.id=? AND g.status='completed' AND b.status='draft' AND d.outcome='pass'
                AND d.awarded_at<>'' AND i.status='attended' AND r.status='active'
                AND g.is_demo=0 AND d.is_demo=0 AND i.is_demo=0 AND b.is_demo=0 AND r.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM belt_orders x WHERE x.grading_id=g.id AND x.rank_id=b.rank_id
                    AND x.belt_size=b.belt_size AND x.status<>'cancelled' AND x.id<>b.id)
                GROUP BY b.id HAVING COUNT(DISTINCT d.student_id)=b.quantity AND COUNT(*)=b.quantity",
                [$ref,$approval['related']??null]),
            'C390'=>self::one($db,"SELECT version,'each' unit,reorder_level-stock_qty quantity FROM frames
                WHERE id=? AND status='active' AND stock_qty>=0 AND reorder_level>stock_qty AND is_demo=0",[$ref]),
            'C403'=>self::one($db,"SELECT v.version,v.product_id,'each' unit,SUM(l.backordered_qty)-v.stock_on_hand quantity,
                COUNT(DISTINCT o.family_id) contributors FROM variants v JOIN products p ON p.id=v.product_id
                JOIN lines l ON l.variant_id=v.id AND l.product_id=p.id AND l.size_label=v.size_label COLLATE BINARY
                JOIN orders o ON o.id=l.order_id AND o.family_id=l.family_id
                WHERE v.id=? AND p.status='active' AND v.status='active' AND v.stock_on_hand>=0 AND p.is_bundle=0
                AND l.line_status='backordered' AND o.status='partially_backordered' AND l.backordered_qty>0
                AND p.is_demo=0 AND v.is_demo=0 AND o.is_demo=0 AND l.is_demo=0
                GROUP BY v.id HAVING MIN(l.allocated_qty)>=0 AND MAX(ABS(l.quantity-l.allocated_qty-l.backordered_qty))=0
                AND SUM(l.backordered_qty)>v.stock_on_hand",[$ref]),
            'C443'=>self::one($db,"SELECT v.version,a.id product_id,a.unit,v.reorder_level-v.stock_on_hand quantity
                FROM variants v JOIN allowances a ON a.id=v.allowance_id JOIN packages p ON p.id=a.package_id
                WHERE v.id=? AND p.status='active' AND a.status='active' AND v.status='active'
                AND v.stock_on_hand>=0 AND v.reorder_level>v.stock_on_hand AND p.is_demo=0 AND a.is_demo=0 AND v.is_demo=0",[$ref]),
            default=>throw new PolicyFailure('unknown_contract',422),
        };
        if (isset($row['contributors'])) {
            // The business must approve a minimum group size for this report.
            $minimum=$approval['minimum_group']??null;
            PolicyFailure::check(is_int($minimum) && $minimum>1 && $row['contributors']>=$minimum,'aggregate_withheld',409);
        }
        if ($id==='C226') {
            PolicyFailure::check($row['belt_size']===($approval['size']??null)
                && $row['draft_version']===($approval['draft_version']??null),'stale_mapping',409);
        }
        $row['refs']=match($id) {
            'C015'=>['piece_ref'=>$ref,'box_ref'=>$row['box_id']],
            'C221'=>['kit_ref'=>$row['kit_id'],'component_ref'=>$ref],
            'C226'=>[],
            'C390'=>['frame_ref'=>$ref],
            'C403','C443'=>['product_ref'=>$row['product_id'],'variant_ref'=>$ref],
            default=>throw new PolicyFailure('unknown_contract',422),
        };
        return $row;
    }
}
