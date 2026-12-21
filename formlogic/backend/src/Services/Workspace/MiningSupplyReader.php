<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/**
 * Read-only evidence for two-person review. Context is host-owned (including
 * crosswalk revisions, source approval, unfilled supply checks and site).
 * Never accept it from a guest request or use a result to authorise posting.
 */
final class MiningSupplyReader extends ReviewedReader
{
    public function read(string $id,string $operation,array $context,array $selected): array
    {
        PolicyFailure::check(in_array($operation,['propose','review'],true),'operation_not_permitted');
        $entry=$this->verifyContext($id,$operation,$context,$selected);
        // Neither a component number nor a free-text work scope is a parts list.
        if ($id==='C164') throw new PolicyFailure('parts_schedule_required',409);
        // FL-117 reviews approve a shift snapshot, never one event or payable time.
        if ($id==='C168') throw new PolicyFailure('event_approval_required',409);
        PolicyFailure::check(($context['mapped_record']??null)===$context['record'],'missing_mapping',409);
        $row=$this->snapshot($context['source_install'],static fn(PDO $db) => match ($id) {
            'C163'=>self::docket($db,$context),
            'C166'=>self::survey($db,$context),
            'C170'=>self::claim($db,$context),
            'C171','C375'=>self::shortage($db,$context),
            default=>throw new PolicyFailure('unknown_contract',422),
        });
        PolicyFailure::check($row['subject']===($context['mapped_subject']??null),'stale_mapping',409);
        [$facts,$local]=$this->snapshot($context['destination_install'],static fn(PDO $db) => match ($id) {
            'C163','C166'=>self::measurement($db,$context,$row),
            'C170'=>self::revenue($db,$context,$row),
            default=>self::request($db,$context,$row),
        });
        $compiled=FieldContract::fromDesign($entry,RouteCatalogue::types(),self::bindings($id),$selected);
        return RoutePolicy::project($compiled,$operation,$context,$selected,$facts,$local)['source'];
    }

    private static function bindings(string $id): array
    {
        $doc=['class'=>'document','origin'=>'source'];
        $local=['class'=>'document','origin'=>'local'];
        $mass=['mass_qty'=>['class'=>'quantity','origin'=>'source','unit'=>'t','scale'=>1],
            'unit'=>['class'=>'unit','origin'=>'source','values'=>['t']]];
        $part=['part_ref'=>['class'=>'item','origin'=>'source'],
            'quantity'=>['class'=>'quantity','origin'=>'source','unit'=>'ea','scale'=>0],
            'unit'=>['class'=>'unit','origin'=>'source','values'=>['ea']]];
        return match($id) {
            'C163'=>['docket_ref'=>$doc,'contract_ref'=>$local,'rate_item_ref'=>['class'=>'item','origin'=>'local']]+$mass,
            'C166'=>['survey_ref'=>$doc,'pile_ref'=>['class'=>'pile','origin'=>'source'],'period_ref'=>$local]+$mass,
            'C170'=>['job_ref'=>$local,'claim_ref'=>$doc,'approved_minor'=>['class'=>'amount','origin'=>'source','currency'=>'AUD','scale'=>2],
                'currency'=>['class'=>'currency','origin'=>'source','values'=>['AUD']]],
            'C171'=>['kit_ref'=>$doc,'requirement_ref'=>$doc]+$part,
            'C375'=>$part,
            default=>throw new PolicyFailure('unknown_contract',422),
        };
    }

    private static function docket(PDO $db,array $c): array
    {
        return self::one($db,"SELECT d.docket_number AS ref,d.product_id AS subject,d.dispatch_date AS day,
                d.net_kg AS kg,s.quarry_site AS site
            FROM dockets d JOIN products p ON p.id=d.product_id
            JOIN weighings w ON w.id=d.weighing_id AND w.order_id=d.order_id AND w.product_id=p.id
            JOIN settings s ON s.id=1
            WHERE d.id=? AND d.version=? AND d.status='issued' AND d.is_demo=0
                AND p.status='active' AND p.is_demo=0 AND w.status='ticketed' AND w.is_demo=0
                AND d.net_kg=w.net_kg AND w.truck_id=d.truck_id AND NOT EXISTS
                    (SELECT 1 FROM reversals r WHERE r.docket_id=d.id)",[$c['record'],$c['version']]);
    }

    private static function survey(PDO $db,array $c): array
    {
        $row=self::one($db,"SELECT s.survey_code AS ref,s.pile_id AS subject,s.survey_date AS day,s.survey_kg AS kg,
                a.site_name AS site,s.period_id,p.version AS pile_version
            FROM surveys s JOIN piles p ON p.id=s.pile_id JOIN periods t ON t.id=s.period_id JOIN app_settings a ON a.id=1
            WHERE s.id=? AND t.version=? AND s.status='active' AND t.status='open' AND p.status='active'
                AND p.pile_type='stockpile' AND s.survey_date BETWEEN t.start_date AND t.end_date
                AND s.is_demo=0 AND p.is_demo=0 AND t.is_demo=0",[$c['record'],$c['version']]);
        // Surveys have no version. The reviewed tuple must still exactly match
        // the current measurement and the open period's version.
        $approved=$c['approved_survey']??null;
        PolicyFailure::check(is_array($approved) && ($approved['id']??null)===$c['record']
            && ($approved['period_version']??null)===$c['version'],'stale_record',409);
        foreach ($row as $key=>$value) PolicyFailure::check(($approved[$key]??null)===$value,'stale_record',409);
        return $row;
    }

    private static function measurement(PDO $db,array $c,array $row): array
    {
        $contract=self::mapping($c,'contract_ref');
        $rate=self::mapping($c,'rate_item_ref');
        $period=self::mapping($c,'period_ref');
        $day=$row['day'];
        PolicyFailure::check($row['site']===$c['source_site'] && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$day,$m)
            && checkdate((int)$m[2],(int)$m[3],(int)$m[1]),'source_mismatch',409);
        $kg=$row['kg'];
        PolicyFailure::check(is_int($kg) && $kg>0 && $kg%100===0,'unrepresentable_quantity',409);
        self::one($db,"SELECT 1 FROM contracts h JOIN rate_items r ON r.contract_id=h.id JOIN periods p ON p.contract_id=h.id
            JOIN settings s ON s.id=1 AND s.site_name=h.site_location
            WHERE h.id=? AND h.version=? AND r.id=? AND r.version=? AND p.id=? AND p.version=?
                AND h.site_location=? AND r.unit='t' AND h.status='active' AND r.status='active' AND p.status='open'
                AND h.is_demo=0 AND r.is_demo=0 AND p.is_demo=0
                AND ? BETWEEN p.start_date AND p.end_date AND (p.cutoff_date='' OR ?<=p.cutoff_date)
                AND h.start_date<=? AND (h.end_date='' OR h.end_date>=?)",
            [$contract['value'],$contract['revision'],$rate['value'],$rate['revision'],$period['value'],$period['revision'],
                $c['destination_site'],$day,$day,$day,$day],'ineligible_period_or_rate');
        $docket=$c['route']==='C163';
        $exists=$db->prepare($docket?'SELECT 1 FROM dockets WHERE docket_code=? COLLATE NOCASE'
            :'SELECT 1 FROM surveys WHERE survey_code=? COLLATE NOCASE');
        $exists->execute([$row['ref']]);
        PolicyFailure::check(!$exists->fetchColumn(),'duplicate_evidence',409);
        // FL-119 stores integer tenths, including the zero digit for whole tonnes.
        $mass=['mass_qty'=>intdiv($kg,1000).'.'.intdiv($kg%1000,100),'unit'=>'t'];
        return $docket
            ? [['docket_ref'=>$row['ref']]+$mass,['contract_ref'=>$contract,'rate_item_ref'=>$rate]]
            : [['survey_ref'=>$row['ref'],'pile_ref'=>$row['subject']]+$mass,['period_ref'=>$period]];
    }

    private static function claim(PDO $db,array $c): array
    {
        // FL-119 stores the currency on settings, not on each claim. Never
        // infer a historical claim's denomination after a settings change.
        $row=self::one($db,"SELECT a.claim_number AS ref,a.contract_id AS subject,a.approved_subtotal_cents AS amount,s.currency,
                s.version AS settings_version,
                (SELECT SUM(l.approved_amount_cents) FROM claim_lines l WHERE l.claim_id=a.id AND l.is_demo=0) AS total
            FROM claims a JOIN settings s ON s.id=1 JOIN contracts h ON h.id=a.contract_id
                JOIN periods p ON p.id=a.period_id AND p.contract_id=h.id
            WHERE a.id=? AND a.version=? AND a.status='approved' AND a.is_demo=0 AND a.approved_by<>'' AND a.approved_at<>''
                AND a.reviewed_by<>'' AND a.reviewed_at<>'' AND h.is_demo=0 AND h.status='active'
                AND p.is_demo=0 AND p.status='open'",[$c['record'],$c['version']]);
        PolicyFailure::check(is_int($row['amount']) && $row['amount']>0 && $row['amount']===$row['total'],'claim_mismatch',409);
        PolicyFailure::check(($c['approved_currency']??null)===$row['currency']
            && ($c['approved_settings_version']??null)===$row['settings_version'],'currency_mismatch',409);
        return $row;
    }

    private static function revenue(PDO $db,array $c,array $row): array
    {
        $job=self::mapping($c,'job_ref');
        $target=self::one($db,"SELECT s.currency FROM jobs j JOIN settings s ON s.id=1
            WHERE j.id=? AND j.version=? AND j.status='active' AND j.is_demo=0 AND j.is_internal=0
                AND NOT EXISTS (SELECT 1 FROM reviews r WHERE r.job_id=j.id AND r.status='finalised')",
            [$job['value'],$job['revision']],'job_locked');
        PolicyFailure::check($row['currency']==='AUD' && $target['currency']==='AUD' && ($c['currency']??null)==='AUD',
            'currency_mismatch',409);
        return [['claim_ref'=>$row['ref'],'approved_minor'=>$row['amount'],'currency'=>'AUD'],['job_ref'=>$job]];
    }

    private static function shortage(PDO $db,array $c): array
    {
        // A recorded pick is already a withdrawal. Only an unresolved single
        // shortage report, with no replacement or other live picks, qualifies.
        PolicyFailure::check(($c['no_open_supply']??null)===true,'supply_unconfirmed',409);
        $selector=$c['route']==='C171'?'p.id=? AND p.version=?':'r.id=? AND r.version=?';
        $row=self::one($db,"SELECT k.kit_code,r.req_code,r.part_number AS subject,r.required_qty,r.unit
            FROM requirements r JOIN picks p ON p.requirement_id=r.id AND p.kit_id=r.kit_id AND p.shutdown_id=r.shutdown_id
                JOIN kits k ON k.id=r.kit_id AND k.job_id=r.job_id AND k.shutdown_id=r.shutdown_id
                JOIN jobs j ON j.id=r.job_id AND j.shutdown_id=r.shutdown_id JOIN shutdowns s ON s.id=r.shutdown_id
            WHERE $selector AND r.status='shortage' AND r.picked_qty=0 AND r.returned_qty=0
                AND p.action_type='shortage_log' AND p.is_voided=0 AND p.substitution_id IS NULL
                AND p.quantity=r.required_qty AND p.unit=r.unit AND k.status IN ('open','picking')
                AND s.status IN ('planning','kitting') AND j.status IN ('planned','kitting')
                AND r.is_demo=0 AND p.is_demo=0 AND k.is_demo=0 AND j.is_demo=0 AND s.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM picks o WHERE o.requirement_id=r.id AND o.is_voided=0 AND o.id<>p.id)
                AND NOT EXISTS (SELECT 1 FROM substitutions u WHERE u.requirement_id=r.id AND u.status IN ('pending','approved'))",
            [$c['record'],$c['version']],'shortage_unconfirmed');
        PolicyFailure::check(is_int($row['required_qty']) && $row['required_qty']>0 && $row['unit']==='ea','unit_mismatch',409);
        return $row;
    }

    private static function request(PDO $db,array $c,array $row): array
    {
        $part=self::mapping($c,'part_ref');
        $pick=$c['route']==='C171';
        $target=self::one($db,$pick
            ? "SELECT uom AS unit FROM skus WHERE id=? AND version=? AND is_demo=0 AND status='active'"
            : "SELECT base_unit AS unit FROM items i WHERE i.id=? AND i.version=? AND i.is_demo=0 AND i.status='active' AND i.is_internal=0
                AND NOT EXISTS (SELECT 1 FROM lines l JOIN baskets b ON b.id=l.basket_id WHERE l.item_id=i.id AND b.status IN ('draft','issued'))",
            [$part['value'],$part['revision']],'item_unavailable');
        PolicyFailure::check($target['unit']==='ea'
            || ($target['unit']==='each' && ($c['approved_each_alias']??false)===true),'unit_mismatch',409);
        $refs=$pick?['kit_ref'=>$row['kit_code'],'requirement_ref'=>$row['req_code']]:[];
        return [$refs+['part_ref'=>$row['subject'],'quantity'=>(string)$row['required_qty'],'unit'=>'ea'],[]];
    }
}
