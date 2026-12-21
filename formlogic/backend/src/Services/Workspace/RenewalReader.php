<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/**
 * Read-only FL-246 reminders. Never renew, release a retention, bill a
 * loaner, alter the current agreement or contact anyone.
 */
final class RenewalReader extends ReviewedReader
{
    public function read(string $id,string $op,array $c,array $selected): array
    {
        $entry=$this->verifyContext($id,$op,$c,$selected);
        PolicyFailure::check($entry['destination']==='FL-246' && ($c['mapped_record']??null)===$c['record']
            && ($c['duplicates_checked']??null)===true,'missing_mapping',409);
        $agreement=self::mapping($c,'agreement_ref');
        $r=$this->snapshot($c['source_install'],static fn(PDO $db)=>self::source($db,$id,$c));
        PolicyFailure::check(($c['mapped_subject']??null)===$r['subject'],'stale_mapping',409);
        $t=$this->snapshot($c['destination_install'],static fn(PDO $db)=>self::one($db,
            "SELECT a.start_date,a.end_date FROM agreements a JOIN accounts b ON b.id=a.account_id
                WHERE a.id=? AND a.version=? AND a.status='active' AND a.renewal_stage IN ('in_term','awaiting_quote')
                  AND a.is_internal=0 AND a.is_demo=0 AND b.is_internal=0 AND b.is_demo=0 AND b.status='active'
                  AND NOT EXISTS (SELECT 1 FROM notices n WHERE n.agreement_id=a.id AND n.scheduled_date=?
                    AND n.status IN ('scheduled','sent'))",
            [$agreement['value'],$agreement['revision'],$r['day']],'agreement_unavailable'));
        PolicyFailure::check($r['day']>=$t['start_date'],'date_mismatch',409);
        if (in_array($id,['C431','C433'],true)) {
            // A billing cycle or provider renewal alone never establishes the
            // end of an agreement. Require both dates to have been confirmed.
            PolicyFailure::check(($c['period_boundary_approved']??null)===true && $r['day']===$t['end_date'],'term_unverified',409);
        }
        if (isset($r['service_date'])) PolicyFailure::check($r['service_date']<$r['day'],'date_mismatch',409);
        $bindings=$facts=$local=[];
        $private=in_array('private',$entry['policies'],true);
        foreach ($selected as $key) {
            if ($key==='agreement_ref' && $id==='C264') {
                $bindings[$key]=['class'=>'document','origin'=>'local'];
                $local[$key]=$agreement;
            } elseif (str_ends_with($key,'_date')) {
                $bindings[$key]=['class'=>'date','origin'=>'source'];
                $facts[$key]=$key==='service_date'?$r['service_date']:$r['day'];
            } else {
                $class=match ($key) {
                    'product_ref'=>'product','unit_ref','tank_ref'=>'asset','site_ref'=>'site',default=>'document',
                };
                $bindings[$key]=$private?['class'=>'alias','origin'=>'source','as_alias'=>true]:['class'=>$class,'origin'=>'source'];
                $facts[$key]=$private?self::alias($c,$key,(string)$r[$key]):(string)$r[$key];
            }
        }
        $compiled=FieldContract::fromDesign($entry,RouteCatalogue::types(),$bindings,$selected);
        return RoutePolicy::project($compiled,$op,$c,$selected,$facts,$local)['source'];
    }

    private static function source(PDO $db,string $id,array $c): array
    {
        $args=[$c['record'],$c['version']];
        if (in_array($id,['C385','C431','C433'],true)) {
            PolicyFailure::check(is_string($c['line']??null) && is_int($c['line_version']??null),'missing_mapping',409);
            $args[]=$c['line'];
            $args[]=$c['line_version'];
        }
        $sql=match ($id) {
            'C018'=>"SELECT a.contract_ref,a.site_id AS site_ref,a.site_id AS subject,a.planned_end_date AS day
                FROM contracts a JOIN sites s ON s.id=a.site_id JOIN cabins b ON b.id=a.cabin_id AND b.current_site_id=s.id
                WHERE a.id=? AND a.version=? AND a.status='installed' AND a.clash_flagged=0 AND a.planned_end_date>=a.planned_start_date
                  AND s.active=1 AND b.movement_status='installed' AND a.is_demo=0 AND b.is_demo=0 AND s.is_demo=0
                  AND NOT EXISTS (SELECT 1 FROM contracts x WHERE x.cabin_id=a.cabin_id AND x.id<>a.id
                    AND x.status IN ('installed','scheduled','in_transit_out') AND x.planned_start_date<=a.planned_end_date
                    AND x.planned_end_date>=a.planned_start_date)",
            'C020'=>"SELECT a.id AS rental_ref,a.instrument_id AS instrument_ref,CAST(a.instrument_id AS TEXT) AS subject,a.term_end_date AS day
                FROM rentals a JOIN instruments i ON i.id=a.instrument_id WHERE a.id=? AND a.version=?
                  AND ((a.status='active' AND i.status='rented') OR (a.status IN ('in_repair_with_loaner','in_repair_no_loaner')
                    AND i.status='in_repair')) AND a.term_end_date>=a.start_date AND a.is_demo=0 AND i.is_demo=0",
            // A notice date and next billing date are not a move-out date.
            'C084'=>"SELECT a.id AS agreement_ref,a.unit_id AS unit_ref,a.unit_id AS subject,a.move_out_date AS day
                FROM agreements a JOIN units u ON u.id=a.unit_id WHERE a.id=? AND a.version=? AND a.status='vacated'
                  AND a.move_out_date>=a.move_in_date AND a.move_out_date<>'' AND a.is_demo=0 AND u.is_demo=0",
            'C092'=>"SELECT m.lease_id AS lease_ref,m.id AS milestone_ref,m.lease_id AS subject,m.due_date AS day
                FROM milestones m JOIN leases l ON l.id=m.lease_id AND l.premises_id=m.premises_id
                WHERE m.id=? AND m.version=? AND l.status='active' AND m.status='scheduled' AND m.milestone_type='option_notice'
                  AND m.confirmation_status='confirmed' AND m.confirmed_at<>'' AND m.due_date=l.option_notice_date
                  AND m.due_date BETWEEN l.start_date AND l.expiry_date AND m.is_demo=0 AND l.is_demo=0",
            'C264'=>"SELECT r.domain_id AS domain_ref,r.domain_id AS subject,r.new_renewal_date AS day
                FROM renewals r JOIN domains d ON d.id=r.domain_id AND d.client_id=r.client_id AND d.provider_id=r.provider_id
                  JOIN decisions v ON v.id=r.decision_id AND v.domain_id=r.domain_id AND v.client_id=r.client_id
                WHERE r.id=? AND r.version=? AND r.status='completed' AND r.asset_type='domain' AND r.provider_receipt_ref<>''
                  AND v.decision_status='approved' AND v.execution_status='renewed' AND v.status='active'
                  AND d.provider_renewal_date=r.new_renewal_date AND r.provider_receipt_ref=d.last_provider_ref
                  AND r.new_renewal_date>r.previous_renewal_date AND d.status='active' AND r.is_demo=0 AND d.is_demo=0 AND v.is_demo=0",
            'C312'=>"SELECT s.unit_id AS unit_ref,CAST(s.unit_id AS TEXT) AS subject,s.completed_on AS service_date,
                    u.next_service_due_on AS day FROM services s JOIN units u ON u.id=s.unit_id AND u.site_id=s.site_id
                WHERE s.id=? AND s.version=? AND s.status='completed' AND u.status='active'
                  AND u.last_serviced_on=s.completed_on AND s.completed_on<>'' AND u.replaced_by_unit_id IS NULL
                  AND s.is_demo=0 AND u.is_demo=0",
            // Reminder for the outstanding DLP balance. Never infer the amount
            // from a cumulative progress claim or treat eligibility as payment.
            'C319'=>"SELECT h.contract_code AS contract_ref,CAST(h.id AS TEXT) AS subject,h.dlp_expiry_date AS day
                FROM contracts h WHERE h.id=? AND h.version=? AND h.status='practical_completion' AND h.is_demo=0
                  AND h.pc_date<>'' AND h.dlp_expiry_date>h.pc_date
                  AND (SELECT SUM(t.amount_cents) FROM retentions t JOIN claims b ON b.id=t.claim_id AND b.contract_id=h.id
                    JOIN assessments a ON a.id=t.assessment_id AND a.claim_id=b.id AND a.contract_id=h.id
                    WHERE t.contract_id=h.id AND t.status='held' AND a.retention_withheld_cents=t.amount_cents
                      AND b.status IN ('certified','paid') AND t.is_demo=0 AND a.is_demo=0 AND b.is_demo=0)
                    > COALESCE((SELECT SUM(x.amount_cents) FROM releases x WHERE x.contract_id=h.id AND x.status='released'),0)",
            'C385'=>"SELECT t.id AS tank_ref,t.id AS subject,v.visit_date AS service_date,v.next_visit_date AS day
                FROM visits v JOIN readings r ON r.visit_id=v.id AND r.site_id=v.site_id JOIN tanks t ON t.id=r.tank_id AND t.site_id=v.site_id
                WHERE v.id=? AND v.version=? AND r.id=? AND r.version=? AND v.status='completed'
                  AND t.status='active' AND r.status='active' AND v.is_demo=0 AND t.is_demo=0 AND r.is_demo=0
                  AND r.recorded_date=v.visit_date AND v.next_visit_date>v.visit_date
                  AND v.next_visit_date=date(v.visit_date,'+'||t.service_interval_days||' days')
                  AND NOT EXISTS (SELECT 1 FROM readings n WHERE n.tank_id=t.id AND n.status='active' AND n.recorded_date>v.visit_date)",
            'C431'=>"SELECT p.client_id AS account_ref,p.plan_id AS plan_ref,p.client_id AS subject,p.end_date AS day
                FROM plans h JOIN periods p ON p.plan_id=h.id JOIN clients b ON b.id=p.client_id
                WHERE h.id=? AND h.version=? AND p.id=? AND p.version=? AND h.status='active' AND p.status='open'
                  AND b.status='active' AND p.end_date>=p.start_date AND p.is_demo=0 AND b.is_demo=0 AND h.is_demo=0",
            'C433'=>"SELECT h.id AS contract_ref,p.product_id AS product_ref,p.product_id AS subject,h.renewal_date AS day
                FROM contracts h JOIN pools p ON p.contract_id=h.id AND p.publisher_id=h.publisher_id
                  JOIN products g ON g.id=p.product_id AND g.publisher_id=h.publisher_id
                WHERE h.id=? AND h.version=? AND p.id=? AND p.version=? AND h.status='active' AND p.status='active'
                  AND g.status='active' AND h.is_demo=0 AND p.is_demo=0 AND g.is_demo=0 AND h.renewal_date>=h.start_date",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
        return self::one($db,$sql,$args,'not_due');
    }
}
