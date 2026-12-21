<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use FormLogic\Services\Suites\SuiteFlags;
use PDO;

/**
 * Named reviewer, evidence only. A proposal discloses only a digest. The
 * receiving account can access the reviewed fields only after its own explicit
 * approval. No route issues a quote, changes an agreement or posts a cost.
 */
final class FinanceInbox extends ReviewedReader
{
    public const PLANS=[
        'C003'=>['FL-001','FL-250','Paid hire on returned booking','Active job','FactoryReader'],
        'C034'=>['FL-018','FL-242','Approved room finish','Quote review desk','FinanceSupplement'],
        'C380'=>['FL-127','FL-242','Accepted solar proposal','Quote review desk','FinanceSupplement'],
        'C038'=>['FL-020','FL-242','Accepted fence takeoff','Quote review desk','FinanceSupplement'],
        'C132'=>['FL-090','FL-244','Paid plan awaiting collection','Open collection slot','CollectionReader'],
        'C163'=>['FL-112','FL-119','Issued quarry docket','Active contract, tonne rate and claim period','MiningSupplyReader'],
        'C166'=>['FL-115','FL-119','Current stockpile survey','Active contract, tonne rate and claim period','MiningSupplyReader'],
        'C170'=>['FL-119','FL-250','Approved contract claim','Active job','MiningSupplyReader'],
        'C286'=>['FL-234','FL-250','Approved unpaid labour','Active job','ServiceProposalReader'],
        'C301'=>['FL-249','FL-092','Active supplier offer','Active component with matching unit','FactoryReader'],
        'C302'=>['FL-250','FL-242','Monthly cost for completed jobs','Active option on draft quote','FactoryReader'],
        'C014'=>['FL-007','FL-030','Latest posted hire balance','Package and claim period','SettlementEvidence'],
        'C018'=>['FL-009','FL-246','Installed cabin contract','Active agreement','RenewalReader'],
        'C020'=>['FL-010','FL-246','Current instrument rental','Active agreement','RenewalReader'],
        'C022'=>['FL-011','FL-250','Completed pool service','Active job','FinanceEvidence'],
        'C029'=>['FL-015','FL-242','Accepted window cleaning quote','Quote review desk','FinanceEvidence'],
        'C044'=>['FL-023','FL-030','Awarded tender','Finance review desk','SettlementEvidence'],
        'C045'=>['FL-024','FL-030','Verified concrete docket','Active contract','SettlementEvidence'],
        'C048'=>['FL-026','FL-250','Cut roll allocation','Active job','FinanceEvidence'],
        'C050'=>['FL-027','FL-242','Accepted roofing quote','Quote review desk','FinanceEvidence'],
        'C054'=>['FL-030','FL-250','Certified assessment','Active job','FinanceEvidence'],
        'C055'=>['FL-031','FL-242','Accepted moving quote','Quote review desk','FinanceEvidence'],
        'C057'=>['FL-032','FL-250','Verified disposal docket','Active job','FinanceEvidence'],
        'C067'=>['FL-040','FL-225','Lodged delivery claim','Finance review desk','SettlementEvidence'],
        'C069'=>['FL-041','FL-242','Approved detailing extra','Quote review desk','FinanceEvidence'],
        'C073'=>['FL-044','FL-225','Approved repair estimate','Finance review desk','SettlementEvidence'],
        'C077'=>['FL-046','FL-242','Approved accessory quote','Quote review desk','FinanceEvidence'],
        'C084'=>['FL-051','FL-246','Vacated storage unit','Active agreement','RenewalReader'],
        'C092'=>['FL-057','FL-246','Confirmed option notice','Active agreement','RenewalReader'],
        'C100'=>['FL-065','FL-058','Reconciled linen loss','Managed property and owner','SettlementEvidence'],
        'C111'=>['FL-073','FL-099','Dispatched wholesale allocation','Account and product','SettlementEvidence'],
        'C119'=>['FL-079','FL-250','Sale from a completed shift','Active job','FinanceEvidence'],
        'C125'=>['FL-084','FL-206','Completed consignment sale','Sold original','SettlementEvidence'],
        'C235'=>['FL-184','FL-185','Approved grant award','Finance review desk','SettlementEvidence'],
        'C263'=>['FL-211','FL-250','Approved billable entry','Active job','FinanceEvidence'],
        'C264'=>['FL-212','FL-246','Completed domain renewal','Active agreement','RenewalReader'],
        'C276'=>['FL-224','FL-250','Accepted milestone','Active job','FinanceEvidence'],
        'C294'=>['FL-242','FL-250','Accepted package version','Active job','FinanceEvidence'],
        'C298'=>['FL-246','FL-242','Accepted successor agreement','Quote review desk','FinanceEvidence'],
        'C309'=>['FL-007','FL-250','Unvoided hire adjustment','Active job','FinanceEvidence'],
        'C316'=>['FL-023','FL-250','Priced item in awarded bid','Active job','FinanceEvidence'],
        'C319'=>['FL-030','FL-246','Outstanding retention period','Active agreement','RenewalReader'],
        'C326'=>['FL-043','FL-242','Accepted cash offer','Quote review desk','FinanceEvidence'],
        'C335'=>['FL-058','FL-250','Posted statement expense','Active job','FinanceEvidence'],
        'C348'=>['FL-076','FL-250','Recorded sale at closed market','Active job','FinanceEvidence'],
        'C352'=>['FL-084','FL-250','Paid consignment payout','Active job','FinanceEvidence'],
        'C354'=>['FL-088','FL-242','Approved framing quote','Quote review desk','FinanceEvidence'],
        'C355'=>['FL-089','FL-090','Outstanding bridal order','Finance review desk','SettlementEvidence'],
        'C357'=>['FL-092','FL-093','Released cost snapshot','Finance review desk','SettlementEvidence'],
        'C361'=>['FL-099','FL-242','Active tier price','Quote review desk','FinanceEvidence'],
        'C365'=>['FL-103','FL-250','Reviewed agistment statement','Active job','FinanceEvidence'],
        'C376'=>['FL-122','FL-250','Posted scrap sale','Active job','FinanceEvidence'],
        'C393'=>['FL-152','FL-242','Approved art estimate','Quote review desk','FinanceEvidence'],
        'C394'=>['FL-154','FL-250','Applied deposit credit','Active job','FinanceEvidence'],
        'C396'=>['FL-157','FL-250','Applied voucher redemption','Active job','FinanceEvidence'],
        'C422'=>['FL-199','FL-250','Paid screening ticket','Active job','FinanceEvidence'],
        'C426'=>['FL-205','FL-242','Approved extra deliverable','Quote review desk','FinanceEvidence'],
        'C430'=>['FL-209','FL-242','Confirmed advertising order','Quote review desk','FinanceEvidence'],
        'C431'=>['FL-211','FL-246','Open retainer period','Active agreement','RenewalReader'],
        'C433'=>['FL-214','FL-246','Active licence pool','Active agreement','RenewalReader'],
        'C436'=>['FL-218','FL-242','Approved maintenance estimate','Quote review desk','FinanceEvidence'],
        'C439'=>['FL-224','FL-242','Accepted fee change','Quote review desk','FinanceEvidence'],
        'C446'=>['FL-239','FL-250','Recorded vehicle return','Active job','FinanceEvidence'],
        'C450'=>['FL-249','FL-250','Issued sourcing basket','Active job','FinanceEvidence'],
    ];

    // Existing registrations take precedence. Never replace an app's established identity.
    private const PACKS=[
        'FL-112'=>['fl-112-quarry-weighbridge-dockets','settings','quarry_site','1385d95102dc0ddd855ba984137d165e236249163ef2469d090f4b3633988992'],
        'FL-115'=>['fl-115-ore-stockpile-reconciliation','app_settings','site_name','b3fa0dac3456358e932cf9f18d09dd399c29d0f53fb47205a2ea506b43e0c392'],
        'FL-127'=>['fl-127-solar-installation-enquiries','settings','company_name','293dcb5b2ca9fbce4e08d451b1a0696394d4ecf94b0996ddf5d72717c9cfc886'],
        'FL-119'=>['fl-119-contract-mining-claims','settings','site_name','cae108370434990a6a2f1ab0c8b0e265cd138e16bb94d9b30b5b8c149eb9bca3'],
        'FL-234'=>['fl-234-timesheet-project-allocation','settings','organisation_name','efefd01e883522f4b36964de87356aace7947ffd93fba8731cfe6620dbcb92f0'],
        'FL-007'=>['fl-007-scaffolding-hire','settings','business_name','d57208deeb9024471131ae07bc5a4f11773fb3ee70ae3fb894b18f76274e76a5'],
        'FL-009'=>['fl-009-portable-building-hire','settings','company_name','c4b568f75eba0e36de88110564d91075577a21bf8c91746c7979a08e072767dc'],
        'FL-010'=>['fl-010-musical-instrument-rental','settings','shop_name','b5d681c099fce77583c7cf46cd67ae8c944e6fc088927d4efe82d8ca214f9889'],
        'FL-015'=>['fl-015-window-cleaning-quotes','settings','business_name','11ab09078b75ad8514de0cb1f0ec0077423a99a03a8545007f1002257f3bd5a5'],
        'FL-023'=>['fl-023-subcontractor-tenders','settings','company_name','3858b5ebc6d1dc1c50bc47234b1ee8fe48cb41460ecf5453b97f1cb68e0e7e9f'],
        'FL-024'=>['fl-024-concrete-pour-bookings','settings','company_name','02306fa809ba1c1349b15dcd6c376cc1978e1e0c85029f88c7d3c083c146c2f5'],
        'FL-030'=>['fl-030-progress-claims-retention','settings','company_name','f0e9b9984e76eff762ca12f1c8cf081e030da28417ef74a422ba61d7441c439a'],
        'FL-032'=>['fl-032-skip-bin-hire','settings','company_name','3d42aa7f57498eabd6979bced303f30976110968477a65514f84b43fc3f70b9d'],
        'FL-041'=>['fl-041-car-detailing-bookings','settings','business_name','7a390c94e5c9e91cfa3fa997724b8fde7c48fb57b758a83ad81c6d3c17be5158'],
        'FL-043'=>['fl-043-vehicle-sales-enquiries','settings','dealership_name','22c4b6c2f9e6d97d748c1175e90d7434e0143d90837378c7ed332caaff2a4417'],
        'FL-058'=>['fl-058-holiday-home-owner-statements','app_settings','agency_name','4305474bfab279b46c444dbcc2b86f7954c5cc7a0b9484dd71af0e8a2d158855'],
        'FL-065'=>['fl-065-holiday-house-linen-exchange','settings','business_name','679d2100a903871fc14d3b8a74a3545d3b9c9f443ed2d9df3a88a2c655b0007e'],
        'FL-084'=>['fl-084-consignment-store-payouts','settings','store_name','8a576d72b47c6bbaf611eb2cb0c7316ba5495869b9849aa8832c1d5f2b0bf6c6'],
        'FL-089'=>['fl-089-bridal-boutique-fittings','settings','boutique_name','550275257dfe8313d078be62c7b8aab8f3adfcff409b992b821bbdcf7e2dd5f7'],
        'FL-090'=>['fl-090-local-shop-layby','settings','store_name','c0437bb2ab48fdeea8051c79c1877acf14a7c611b212ee1e8d74c496c0d68626'],
        'FL-103'=>['fl-103-livestock-agistment-billing','settings','property_name','1fd685c1bafa16365cd48971ec7c4295e574e775cf3ac903018f71e92ead1e57'],
        'FL-154'=>['fl-154-tattoo-enquiries-deposits','app_settings','studio_name','4e3d38fe7d934e2fb8fe29f8d3bf2cfad08dcda3b773f355a3c65b9ad612a67c'],
        'FL-157'=>['fl-157-spa-packages-vouchers','settings','spa_name','f2ce8948a3502eedfd961d443920eb72aa002e84c009789c57b0874555d74872'],
        'FL-184'=>['fl-184-community-grant-review','app_settings','organisation_name','42b98ab82ab16d04ef69bcc43e71b7b6468acbc7c230ca6e53a1286b610c1121'],
        'FL-211'=>['fl-211-it-support-retainers','settings','provider_name','28d76414c13998cbb978133b254b72b0b93a69441da77b5ed245f253ce6ad61f'],
        'FL-212'=>['fl-212-domain-hosting-renewals','app_settings','agency_name','0fe1c093a36b44e7c67bec1d3c45f03ca7237ed327e170ef6c1e3001c7cee526'],
        'FL-214'=>['fl-214-software-licence-seats','settings','org_name','cd9f8e804f76973126ce6040db8365b9c33079291e4ab67784e2134ff1511a02'],
        'FL-224'=>['fl-224-consulting-scope-milestones','settings','practice_name','44414df9d80b78314fb370f2312c0b936c45984fd85b485eb7f5b9c19de30bc0'],
        'FL-225'=>['fl-225-insurance-claim-evidence','settings','practice_name','a0e333dbc18254fd2daa484d81e11720333ffa647934aefaf0a4ec2ba75e6bca'],
        'FL-250'=>['fl-250-job-profitability-review','settings','business_name','ae4689adbfe65c26f4145797c413d61381c369bad0fe9bdcc6726954631e0d05'],
    ];

    public static function packs(): array
    {
        $out=['FL-244'=>PickupReview::PACKS['FL-244']];
        foreach (self::PACKS as $code=>[$slug,$settings,$site,$hash]) {
            $family=match($code) {'FL-127'=>'solar','FL-211'=>'support','FL-212'=>'hosting',default=>$code};
            $out[$code]=compact('family','slug','settings','site','hash')+['manifest'=>$slug,'version'=>'1.0.0','schema'=>2];
        }
        return $out;
    }

    public static function isPrivate(string $id): bool
    {
        return in_array($id,['C020','C067','C073','C286','C355','C394','C433'],true);
    }

    public static function ledger(string $id): bool
    {
        return in_array($id,['C163','C166'],true);
    }

    public static function handoff(string $id): bool
    {
        return $id==='C132';
    }

    public static function available(): bool
    {
        return SuiteFlags::financeReview() && SuiteFlags::reviewInbox();
    }

    public static function supports(string $id): bool
    {
        return isset(self::PLANS[$id]) && self::available() && (!self::isPrivate($id) || SuiteFlags::privateLookups());
    }

    public static function recipe(string $id): array
    {
        PolicyFailure::check(self::supports($id),'unknown_contract',422);
        [$source,$destination,$label,$target,$reader]=self::PLANS[$id];
        $entry=RouteCatalogue::entry($id);
        $private=self::isPrivate($id);
        $policies=$private?['private','finance']:['finance'];
        if (self::ledger($id)) $policies[]='ledger';
        if (self::handoff($id)) $policies[]='handoff';
        PolicyFailure::check($entry['source']===$source && $entry['destination']===$destination
            && $entry['mode']==='Finance' && $entry['policies']===$policies);
        $key=match ($destination) {
            'FL-250'=>'job_ref','FL-246'=>'agreement_ref',default=>match ($id) {
                'C014'=>'package_ref','C045'=>'contract_ref','C100'=>'property_ref','C111'=>'product_ref','C125'=>'work_ref',
                'C132'=>'slot','C163'=>'rate_item_ref','C166'=>'period_ref','C301'=>'component_ref','C302'=>'option',
                default=>'desk',
            },
        };
        return ['source'=>RequestCatalogue::pack($source)['family'],'destination'=>RequestCatalogue::pack($destination)['family'],
            'provides'=>$entry['source_hint'],'consumes'=>$entry['destination_hint'],'key'=>'id','targetKey'=>$key,
            'title'=>$label.' review','sourceLabel'=>$label,'destinationLabel'=>$target,'fields'=>$entry['fields'],
            'targetFields'=>[$key],'ownerOnly'=>true,'confirmSite'=>true,'desk'=>true,'requiresReviewer'=>true,'finance'=>true,'privateFinance'=>$private,
            'effect'=>'The named reviewer verifies this evidence independently. No payment, posting, quote or renewal is made.',
            'actions'=>['propose','accept','reject'],'events'=>['request.review']];
    }

    public static function consent(string $id,array $in): array
    {
        PolicyFailure::check(self::supports($id) && ($in['confirmedFinance']??null)===true,'consent_required',422);
        $keys=['confirmedFinance','reviewerId','financePeriod','evidenceRef'];
        PolicyFailure::check(is_string($in['reviewerId']??null) && preg_match('/^[A-Za-z0-9_-]{1,36}$/D',$in['reviewerId']),
            'reviewer_required',422);
        PolicyFailure::check(is_string($in['financePeriod']??null) && preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D',$in['financePeriod'],$date)
            && checkdate((int)$date[2],(int)$date[3],(int)$date[1]),'period_required',422);
        PolicyFailure::check(is_string($in['evidenceRef']??null)
            && preg_match('~^[A-Za-z0-9][A-Za-z0-9_./-]{0,63}$~D',$in['evidenceRef']),'evidence_required',422);
        if (self::isPrivate($id)) $keys[]='confirmedPrivate';
        if ($id==='C111') $keys[]='confirmedAccount';
        if (in_array($id,['C431','C433'],true)) $keys[]='confirmedPeriodBoundary';
        $proof=match($id) {
            'C003'=>'confirmedCost','C132'=>'confirmedHandoff','C163','C166'=>'confirmedMeasurement',
            'C034'=>'confirmedFinish','C170','C380'=>'confirmedCurrency','C286'=>'confirmedLabour','C302'=>'confirmedAggregate',default=>null,
        };
        if ($proof!==null) $keys[]=$proof;
        foreach (array_slice($keys,4) as $key) PolicyFailure::check(($in[$key]??null)===true,'consent_required',422);
        if ($id==='C003') {
            PolicyFailure::check(is_int($in['approvedChargeMinor']??null)
                && $in['approvedChargeMinor']>=1 && $in['approvedChargeMinor']<=99999999,'cost_not_approved',422);
            $keys[]='approvedChargeMinor';
        }
        return array_intersect_key($in,array_flip($keys));
    }

    public static function rows(PDO $db,string $id,bool $source,string $key,bool $exact=false,?array $from=null): array
    {
        PolicyFailure::check(self::supports($id),'unknown_contract',422);
        return FinanceChoices::rows($db,$id,$source,$key,$exact,$from);
    }

    /** The host establishes grants, current users and any stored decision. No guest supplies context. */
    public function project(array $p,array $c,string $op): array
    {
        $id=$p['recipe'];
        $attestation=self::consent($id,$p);
        $originator=$p['actor'];
        $reviewer=$attestation['reviewerId'];
        PolicyFailure::check(isset($p['suite']['adapters'][$id]) && ($p['delegate']??'')===''
            && $p['confirmedSite']===$c['source_site'] && $p['confirmedSite']===$c['destination_site'],'suite_review_required');
        PolicyFailure::check(in_array($op,['propose','review'],true) && $originator!==$reviewer
            && ($c['originator']??null)===$originator && ($c['finance_reviewer']??null)===$reviewer
            && $c['actor']===($op==='propose'?$originator:$reviewer),'not_permitted',403);
        $period=$attestation['financePeriod'];
        $c['period']=$period;
        $c['currency']='AUD';
        $c['period_open']=$c['approved_version']=$c['duplicates_checked']=$attestation['confirmedFinance'];
        $c['release_actor']=$originator;
        $c['reviewer']=$reviewer;
        if (self::isPrivate($id)) {
            $c['purpose_justified']=$c['fields_previewed']=$c['restricted_audit']=$attestation['confirmedPrivate'];
            $c['grant_purpose']=$c['purpose'];
        }
        if ($op==='review') {
            PolicyFailure::check(($c['manual_finance_approval']??false)===true
                && ($c['approval']['by']??null)===$reviewer
                && is_string($c['approval']['digest']??null),'finance_approval_required',409);
        }
        if (self::ledger($id)) {
            $c['item_resolved']=$c['unit_resolved']=$attestation['confirmedMeasurement'];
            $c['unit']='t';
        }
        if (self::handoff($id)) $c['handoff_only']=$c['local_contact_resolved']=$attestation['confirmedHandoff'];
        $fields=$p['selection']['fields'];
        RoutePolicy::authorizeRead(RouteCatalogue::entry($id),$op,$c,$fields);
        $map=$p['map'];
        $from=$this->snapshot($c['source_install'],static fn(PDO $db)=>FinanceChoices::resolve($db,$id,$map['source']));
        $to=$map['destination'];
        $c['record']=$c['mapped_record']=$from['recordId']??$from['id'];
        $c['version']=$c['mapped_version']=$from['version'];
        $c['account_scoped']=$attestation['confirmedAccount']??false;
        $c['period_boundary_approved']=$attestation['confirmedPeriodBoundary']??false;
        $reader=self::PLANS[$id][4];
        $renewal=$reader==='RenewalReader';
        $local=static function(string $key,string $value,int $revision) use (&$c):void {
            $c['local'][$key]=['value'=>$value,'revision'=>$revision,'authority'=>$c['destination_install']];
            $c['local_revisions'][$key]=$revision;
        };
        if (self::PLANS[$id][1]==='FL-250') $local('job_ref',$to['id'],$to['version']);
        if ($renewal) {
            $local('agreement_ref',$to['id'],$to['version']);
            $c['mapped_subject']=$from['subject'];
            if (isset($from['line'])) {
                $c['line']=$from['line'];
                $c['line_version']=$from['lineVersion'];
            }
        }
        if ($id==='C014') {
            PolicyFailure::check($to['period']===$period,'missing_mapping',409);
            $local('package_ref',$to['package'],$to['version']);
            $local('period_ref',$period,$to['claimVersion']);
            $c['bound_site']=$from['site'];
            $c['bound_component']=$from['component'];
        } elseif ($id==='C045') {
            $local('contract_ref',$to['id'],$to['version']);
            $c['bound_pour']=$from['pour'];
        } elseif ($id==='C100') {
            $local('property_ref',$to['id'],$to['version']);
            $c['bound_property']=$from['property'];
            $c['bound_owner']=$to['owner'];
        } elseif ($id==='C125') {
            $local('work_ref',$to['id'],$to['version']);
            $c['bound_item']=$from['item'];
        }
        if (isset($from['unit'])) $c['unit']=$from['unit'];

        $scope=array_intersect_key($c,array_flip(['purpose','source_install','destination_install','source_business','source_site','expires_at']));
        foreach ($fields as $key) {
            if (!str_ends_with($key,'_ref') || !isset($from[$key])) continue;
            $raw=(string)$from[$key];
            PolicyFailure::check($raw!=='','missing_mapping',409);
            $subject=in_array($reader,['FinanceEvidence','SettlementEvidence'],true)?$key.':'.$raw:$raw;
            $value=hash_hmac('sha256',MiningContract::canonical([$id,$scope,$originator,$attestation,$p['revision'],
                $c['record'],$c['version'],$to,$key,$subject]),MiningContract::epoch());
            if (self::handoff($id)) {
                // A new review or a different slot cannot create another external order reference.
                $stable=$scope;
                unset($stable['expires_at']);
                $value=substr(hash_hmac('sha256',MiningContract::canonical([$id,$stable,$key,$subject]),MiningContract::epoch()),0,40);
            }
            $c['alias_bindings'][$key]=$scope+compact('value','subject')+['active'=>true];
        }
        if ($reader==='FinanceEvidence') return (new FinanceEvidence($this->native))->read($id,$op,$c,$fields);
        if ($reader==='SettlementEvidence') return (new SettlementEvidence($this->native))->read($id,$op,$c,$fields);

        // The specialist readers also support direct local projections. Seal
        // those fields until the assigned reviewer approves this exact match.
        $facts=$renewal
            ?(new RenewalReader($this->native))->read($id,$op,$c,$fields)
            :(new FinanceSupplement($this->native))->read($id,$op,$p,$c,$fields,$from,$to);
        if ($renewal || $reader==='MiningSupplyReader') foreach ($facts as $key=>$value) {
            if (!str_ends_with($key,'_ref')) continue;
            $alias=$c['alias_bindings'][$key]??[];
            PolicyFailure::check((self::isPrivate($id)?$alias['value']:$alias['subject'])===$value,'stale_mapping',409);
            $facts[$key]=$alias['value'];
        }
        $digest=hash('sha256',MiningContract::canonical([$id,$scope,$originator,$attestation,$map,$facts]));
        if ($op==='propose') return ['digest'=>$digest];
        PolicyFailure::check(hash_equals($digest,$c['approval']['digest']),'finance_approval_required',409);
        return $facts;
    }
}
