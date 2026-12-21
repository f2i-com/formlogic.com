<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use FormLogic\Services\Suites\SuiteRoutes;

/**
 * Candidate X namespace, separate from first-party C design ceilings.
 * ReviewJournal requires a trusted resolver for the original archive pairs.
 * The separate private X002 kitchen trial reuses only the field contract and
 * pickup predicate. Both paths terminate at a review decision, never apply.
 */
final class ExtensionReview
{
    public static function specification(string $id): array
    {
        static $specs;
        $specs ??= json_decode(file_get_contents(dirname(__DIR__,3).'/resources/workspace/suite-extensions.v1.json'),
            true,32,JSON_THROW_ON_ERROR);
        $spec=$specs[$id]??null;
        PolicyFailure::check(is_array($spec) && SuiteRoutes::descriptor($id)['fingerprint']===
            hash('sha256', MiningContract::canonical($spec)), 'unknown_contract',422);
        return $spec;
    }

    public static function contract(string $id): array
    {
        $spec=self::specification($id);
        $types=[];
        $policies=$id==='X014'?['standard']:['private'];
        if (in_array($id,['X025','X026','X031'],true)) $policies[]='finance';
        foreach ($spec['fields'] as $key) {
            $types[$key]=['origin'=>'source']+match (true) {
                str_ends_with($key,'_ref')=>['type'=>'alias','class'=>'alias'],
                str_ends_with($key,'_date')=>['type'=>'date','class'=>'date'],
                str_ends_with($key,'_at'), str_starts_with($key,'available_'), str_starts_with($key,'window_')
                    =>['type'=>'instant','class'=>'instant'],
                $key==='currency'=>['type'=>'code','class'=>'currency',
                    'values'=>match($id){'X025'=>['AUD'],'X026'=>['USD'],'X031'=>['AUD','USD','NZD']}],
                $key==='unit'=>['type'=>'code','class'=>'unit','values'=>['each','kg','m','l']],
                $key==='status_code'=>['type'=>'code','class'=>'status','values'=>$id==='X011'?
                    ['scheduled','in_progress','completed']:['repaired','quality_checked']],
                in_array($key,['party_size','servings','cup_count','set_count','interval_days','quantity','seat_count','revision'],true)
                    =>['type'=>'integer','class'=>'aggregate','min'=>1,'max'=>$key==='revision'?2147483647:100000],
                default=>throw new PolicyFailure('invalid_contract',422),
            };
        }
        $windows=match($id) {
            'X010'=>[['available_from','available_to']],
            'X016'=>[['window_start','window_end']],
            default=>[],
        };
        return ['id'=>$id,'mode'=>$id==='X014'?'Propose':'Restricted','source'=>$spec['source'],'destination'=>$spec['destination'],
            'fields'=>$spec['fields'],'required'=>$spec['fields'],'policies'=>$policies,'field_types'=>$types,'windows'=>$windows];
    }

    public static function authorize(string $id, string $operation, array $c): void
    {
        $spec=self::specification($id);
        PolicyFailure::check(in_array($operation,['propose','review','accept','reject'],true),'review_only');
        PolicyFailure::check(($c['purpose']??null)==='manual-review/'.$id && ($c['effect']??null)==='review/'.$id
            && ($c['release_confirmed']??false)===true && ($c['source_current']??false)===true
            && is_int($c['expires_at']??null) && $c['expires_at']>time()
            && ($c['actor']??null)===($operation==='propose'?($c['release_actor']??null):($c['reviewer']??null))
            && ($c['requested_version']??0)===($c['version']??null) && ($c['requested_record']??'')===($c['record']??null),
            'reference_required');
        foreach (['source','destination'] as $side) {
            PolicyFailure::check(($c[$side.'_pack']??null)===$spec[$side]
                && ($c[$side.'_version']??null)===$spec['versions'][$side]
                && ($c[$side.'_archive']??null)===$spec['evidence'][$side]['archive']
                && ($c[$side.'_schema']??null)===$spec['evidence'][$side]['schema'], 'endpoint_changed',409);
        }
    }

    /** Typed source and local verification facts are recomputed at every operation. */
    public static function validate(string $id, array $fields, array $proof): void
    {
        $match=static fn(string $key,string $fact)=>isset($fields[$key]) && $fields[$key]===($proof[$fact]??null);
        $current=static fn(string $key)=>isset($proof[$key]) && is_int($proof[$key]) && $proof[$key]>time();
        $require=static fn(string $key)=>($proof[$key]??null)===true;
        $clear=static fn(string $key)=>($proof[$key]??null)===false;
        $ok=match ($id) {
            'X001'=>$match('site_ref','approvedSite'),
            'X002'=>$require('ready') && $require('pickup') && $clear('collected'),
            'X003'=>is_int($fields['cup_count']) && $match('cup_count','verifiedCupCount'),
            'X004'=>is_int($proof['remaining']??null) && $fields['party_size']<=$proof['remaining'],
            'X005'=>$fields['due_at']['utc']>gmdate('Y-m-d\TH:i:s.000000\Z') && $match('servings','approvedServings'),
            'X006'=>$clear('cancelled') && $require('ready') && $require('pickup'),
            'X007'=>$match('tyre_set_ref','setOnThisVehicle'),
            'X008'=>$match('revision','currentQuoteRevision') && $match('quote_ref','issuedQuote'),
            'X009'=>$match('round_ref','approvedRound') && $clear('existingAgreement'),
            'X010'=>$current('availabilityUntil') && $clear('conflictingAllocation'),
            'X011'=>$match('request_ref','approvedStrataRequest') && $clear('committeeDecision'),
            'X012'=>$match('turnover_at','checkoutWindow') && $match('set_count','verifiedSets'),
            'X013'=>$match('revision','saleVersion') && $clear('charge') && $clear('hold'),
            'X014'=>$match('unit','jobUnit') && is_int($proof['available']??null) && $fields['quantity']<=$proof['available'],
            'X015'=>$clear('machineConflict') && $current('availabilityUntil'),
            'X016'=>$require('custodianApproved') && $current('custodianPermissionUntil'),
            'X017'=>$match('zone_ref','approvedZone'),
            'X018'=>$clear('roomConflict') && $require('slotDurationVerified'),
            'X019'=>$clear('chairOverlap') && $match('chair_ref','approvedChair'),
            'X020'=>is_int($proof['remaining']??null) && $fields['seat_count']<=$proof['remaining'] && $clear('enrolment'),
            'X021'=>$require('returnsReconciled') && $require('shortfallVisible'),
            'X022'=>$match('start_at','publishedStart') && $match('end_at','publishedEnd'),
            'X023'=>$clear('recurrenceConflict') && $match('hall_ref','matchedHall'),
            'X024'=>$match('asset_ref','matchedDevice') && $clear('assignment') && $clear('wipe'),
            'X025','X026'=>$match('entity_ref','selectedEntity') && $match('period_ref','openPeriod')
                && $match('currency','entityCurrency') && $clear('posting') && $clear('filing'),
            'X027'=>$require('approvedStart') && $clear('revoked') && $match('start_date','approvedDate'),
            'X028'=>$match('role_ref','approvedRole') && $match('course_ref','approvedCourse') && $clear('certification'),
            'X029'=>$match('product_ref','matchedProduct') && $clear('refund') && $clear('coverageDecision'),
            'X030'=>$require('supportedCapability') && $require('callerAgreement') && $clear('missedCall')
                && $match('confirmed_at','agreementAt') && $current('slotUntil'),
            'X031'=>$match('job_ref','matchedJob') && $match('currency','jobCurrency') && $clear('cost') && $clear('payment'),
            default=>false,
        };
        PolicyFailure::check($ok,'review_prerequisite_changed',409);
    }
}
