<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use DateTimeImmutable;
use DateTimeZone;

/** Context adapters for specialist readers. Called only after host consent
 * and live verification of both selected records by FinanceInbox. */
final class FinanceSupplement extends ReviewedReader
{
    public function read(string $id,string $op,array $p,array $c,array $fields,array $from,array $to): array
    {
        $local=static function(string $key,string $value,int $revision) use (&$c):void {
            $c['local'][$key]=['value'=>$value,'revision'=>$revision,'authority'=>$c['destination_install']];
            $c['local_revisions'][$key]=$revision;
        };
        $c['mapped_subject']=$from['subject']??null;
        switch ($id) {
            case 'C034':
            case 'C380':
                return $this->approvedQuote($id,$op,$c,$fields,$from);
            case 'C038':
                return $this->fence($op,$c,$fields,$from);
            case 'C132':
                $local('slot',$to['id'],$to['version']);
                $c['local_revisions']['release_at']=$to['version'];
                return (new CollectionReader($this->native))->read($id,$op,$c,$fields);
            case 'C163':
            case 'C166':
                PolicyFailure::check($to['lastDay']===$c['period'],'period_required',409);
                $local('contract_ref',$to['contract'],$to['contractVersion']);
                $local('rate_item_ref',$to['rate'],$to['version']);
                $local('period_ref',$to['period'],$to['periodVersion']);
                if ($id==='C166') $c['approved_survey']=$from+['period_version'=>$c['version']];
                return (new MiningSupplyReader($this->native))->read($id,$op,$c,$fields);
            case 'C170':
                $c['approved_currency']='AUD';
                $c['approved_settings_version']=$from['settingsVersion'];
                return (new MiningSupplyReader($this->native))->read($id,$op,$c,$fields);
            case 'C286':
                $c['mapped_timesheet']=$from['period_ref'];
                $c['cost_source']='approved_entry';
                $c['existing_labour_checked']=$p['confirmedLabour'];
                return (new ServiceProposalReader($this->native))->read($id,$op,$c,$fields);
            case 'C003':
            case 'C301':
            case 'C302':
                $c['reference_key']=MiningContract::epoch();
                $c['mapping_revision']=$p['revision'];
                $c['target']=$to['id'];
                $c['target_version']=$to['version'];
                $approval=array_intersect_key($c,array_flip(['source_install','destination_install','version','currency']));
                if ($id==='C003') {
                    $c['approved_internal_cost']=$approval+['active'=>$p['confirmedCost'],'charge'=>$c['record'],
                        'job'=>$c['target'],'charge_minor'=>$p['approvedChargeMinor']];
                } elseif ($id==='C301') {
                    $c['as_of']=$c['period'];
                    $local('component_ref',$to['id'],$to['version']);
                } else {
                    PolicyFailure::check($from['lastDay']===$c['period'] && preg_match('/^[A-Za-z0-9_-]{1,48}$/D',$from['service_code']),
                        'aggregate_not_approved',409);
                    $c['service_codes']=[$from['service_code']];
                    $c['as_of']=(new DateTimeImmutable('now',new DateTimeZone($c['zone'])))->format('Y-m-d');
                    $c['approved_aggregate']=$approval+['active'=>$p['confirmedAggregate'],'period'=>$c['record'],'minimum_jobs'=>2]
                        +array_intersect_key($from,array_flip(['service_code','start','until','jobs','total_minor']));
                }
                return (new FactoryReader($this->native))->read($id,$op,$c,$fields)['source'];
        }
        throw new PolicyFailure('unknown_contract',422);
    }

    /** FL-127's SolarService binds customer acceptance to the whole option
     * revision. Reproduce its documented field order, never the deposit. */
    public static function solarAmount(array $from): int
    {
        $spec=[];
        foreach (['panel_brand','panel_model','panel_watts','panel_count','system_kw_tenths','inverter_brand',
            'inverter_model','inverter_kw_tenths','battery_brand','battery_model','battery_kwh_tenths','est_annual_kwh',
            'gross_price_cents','stc_rebate_cents','gst_cents','net_payable_cents','warranty_years'] as $key) {
            if (str_ends_with($key,'_brand') || str_ends_with($key,'_model')) {
                $value=trim((string)$from[$key]);
                PolicyFailure::check(!str_contains($value,'|'),'measure_unavailable',409);
            } else {
                PolicyFailure::check(is_int($from[$key]) && $from[$key]>=0,'measure_unavailable',409);
                $value=(string)$from[$key];
            }
            $spec[]=$value;
        }
        PolicyFailure::check(hash_equals(hash('sha256',implode('|',$spec)),$from['spec_hash'])
            && $from['gross_price_cents']>=$from['stc_rebate_cents']
            && $from['gross_price_cents']-$from['stc_rebate_cents']+$from['gst_cents']===$from['net_payable_cents'],
            'measure_unavailable',409);
        return $from['net_payable_cents'];
    }

    private function approvedQuote(string $id,string $op,array $c,array $fields,array $from): array
    {
        $entry=$this->verifyContext($id,$op,$c,$fields);
        $document=['class'=>'document','origin'=>'source'];
        $price=['class'=>'amount','origin'=>'source','currency'=>'AUD','scale'=>2];
        $bindings=['currency'=>['class'=>'currency','origin'=>'source','values'=>['AUD']]];
        if ($id==='C380') {
            $bindings+=['proposal_ref'=>$document,'amount_minor'=>$price];
            $facts=['proposal_ref'=>self::alias($c,'proposal_ref',$c['record']),
                'amount_minor'=>self::solarAmount($from),'currency'=>'AUD'];
        } else {
            $snapshot=json_decode($from['last_approved_snapshot_json'],true,64);
            $area=$snapshot['net_area_sqm']??null;
            $finish=$from['finish_code'];
            // Use only exact binary quarters that can be rendered in two
            // decimal places. No price or quantity is rounded to fit a route.
            PolicyFailure::check(($snapshot['version_no']??null)===$from['approved_version_no']
                && ($snapshot['finish_id']??null)===$from['finish_id']
                && ($snapshot['line_total_cents']??null)===$from['line_total_cents']
                && is_int($from['line_total_cents']) && preg_match('/^[A-Z0-9][A-Z0-9_-]{0,39}$/D',$finish)
                && (is_int($area) || is_float($area)) && $area>0 && $area<=1000000
                && (float)$area===(float)$from['net_area_sqm'] && $area*4==(int)($area*4),'measure_unavailable',409);
            $quarters=(int)($area*4);
            $quantity=intdiv($quarters,4).'.'.str_pad((string)(25*($quarters%4)),2,'0',STR_PAD_LEFT);
            $c['unit']='sqm';
            $bindings+=['room_ref'=>$document,'finish_code'=>['class'=>'service','origin'=>'source','values'=>[$finish]],
                'area_qty'=>['class'=>'quantity','origin'=>'source','scale'=>2,'unit'=>'sqm'],
                'unit'=>['class'=>'unit','origin'=>'source','values'=>['sqm']],'price_minor'=>$price];
            $facts=['room_ref'=>self::alias($c,'room_ref',$from['room_ref']),'finish_code'=>$finish,
                'area_qty'=>$quantity,'unit'=>'sqm','price_minor'=>$from['line_total_cents'],'currency'=>'AUD'];
        }
        $compiled=FieldContract::fromDesign($entry,RouteCatalogue::types(),$bindings,$fields);
        return RoutePolicy::project($compiled,$op,$c,$fields,$facts,[])['source'];
    }

    /** FL-020 stores the takeoff at acceptance. Never recalculate from today's
     * mutable runs or use the rounded total_length_m value. */
    private function fence(string $op,array $c,array $fields,array $from): array
    {
        $entry=$this->verifyContext('C038',$op,$c,$fields);
        $summary=json_decode($from['summary_json'],true,64);
        PolicyFailure::check(is_array($summary) && is_array($summary['run_breakdowns']??null)
            && is_int($summary['total_length_mm']??null) && $summary['total_length_mm']>0
            && is_int($from['total_cents']) && ($summary['total_cents']??null)===$from['total_cents'],'measure_unavailable',409);
        $sum=0;
        foreach ($summary['run_breakdowns'] as $run) {
            PolicyFailure::check(is_int($run['length_mm']??null) && $run['length_mm']>0,'measure_unavailable',409);
            $sum+=$run['length_mm'];
        }
        PolicyFailure::check($sum===$summary['total_length_mm'],'measure_unavailable',409);
        $bindings=[
            'estimate_ref'=>['class'=>'document','origin'=>'source'],
            'length_qty'=>['class'=>'quantity','origin'=>'source','scale'=>0,'unit'=>'mm'],
            'unit'=>['class'=>'unit','origin'=>'source','values'=>['mm']],
            'price_minor'=>['class'=>'amount','origin'=>'source','currency'=>'AUD','scale'=>2],
            'currency'=>['class'=>'currency','origin'=>'source','values'=>['AUD']],
        ];
        $c['unit']='mm';
        $facts=['estimate_ref'=>self::alias($c,'estimate_ref',$c['record']),'length_qty'=>(string)$sum,
            'unit'=>'mm','price_minor'=>$from['total_cents'],'currency'=>'AUD'];
        $compiled=FieldContract::fromDesign($entry,RouteCatalogue::types(),$bindings,$fields);
        return RoutePolicy::project($compiled,$op,$c,$fields,$facts,[])['source'];
    }
}
