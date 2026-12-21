<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use DateTimeZone;

/** Manual C004 and C005 outbox. Acceptance commits in the host before any guest write is permitted. */
trait HireReview
{
    /** Owner-only setup validates the calendars before any continuing grant exists. */
    private function hireConsent(array $policy,array $old): array
    {
        PolicyFailure::check($policy['expiresAt']!==null,'expiry_required',422);
        PolicyFailure::check(in_array($policy['zone'],DateTimeZone::listIdentifiers(),true),'invalid_instant',422);
        $map=$policy['map'];
        $a=$map['source'];
        $b=$map['destination'];
        if ($policy['recipe']==='C005') {
            $origin=['authority'=>$policy['destination']['app'],'revision'=>$b['version']];
            FieldContract::project(HireAdapter::contract('C005'),['load_ref','stop_ref','window_at'],
                ['load_ref'=>hash('sha256',$a['id'])],[
                    'stop_ref'=>$origin+['value'=>$b['id']],
                    'window_at'=>$origin+['value'=>['value'=>$b['eta'],'zone'=>$policy['zone']]],
                ]);
        }
        // Remaps after an acknowledgement gap must never redirect a receipt or requested stock.
        $pin=hash('sha256',MiningContract::canonical([$policy['recipe'],$policy['source'],$policy['destination'],$policy['zone'],$map]));
        if ($old) {
            $prior=$this->one('SELECT approver,payload_json FROM workspace_events WHERE link_id=? FOR UPDATE',[$old['id']]);
            if ($prior && $prior['approver']!==null) {
                $payload=json_decode($prior['payload_json'],true,16,JSON_THROW_ON_ERROR);
                PolicyFailure::check(($payload['pin']??null)===$pin,'receipt_conflict',409);
            }
        }
        return ['pin'=>$pin];
    }

    private function hireReview(string $app,string $actor,string $op,array $link,array $policy,array $in): array
    {
        $recipe=$link['recipe'];
        $stock=$recipe==='C004';
        $sending=$app===$link['source_id'];
        $commands=MiningContract::flags()['events'] && $link['status']==='commands';
        PolicyFailure::check($actor===$link['approved_by'] && $policy['delegate']==='' && $policy['expiresAt']!==null);
        $grant=match($op) {
            'inspect'=>'review','propose'=>'propose','decline'=>'reject','approve'=>'accept','reserve'=>'apply',
            default=>throw new PolicyFailure('operation_not_permitted',403),
        };
        PolicyFailure::check($op==='inspect' || ($sending===($op==='propose') && ($stock || $op!=='reserve')));
        if ($op!=='inspect') PolicyFailure::check($commands,'events_disabled',403);
        if (!$stock) $this->authorise($link,$actor,'handoff');
        if ($grant!=='review') $this->authorise($link,$actor,$grant);
        $current=$this->authorise($link,$actor,'review');
        $map=HireHost::mapping($current);
        $adapter=new HireAdapter($this->native);
        $operation=$op==='propose'?'propose':($op==='approve'?'accept':'review');
        $card=$adapter->project($recipe,$operation,HireHost::context($current,$operation),$map);
        $record=$current['map']['source'];
        $kind=$current['contract']['events'][0];
        $key=self::eventKey($link,$record['id'],$kind);
        $event=$this->one('SELECT * FROM workspace_events WHERE id=? FOR UPDATE',[$key]);
        $payload=MiningContract::canonical(['pin'=>$current['hire']['pin'],'digest'=>$card['digest'],
            'commandHash'=>$card['commandHash']??null,'fields'=>$card['source']]);
        $receipt=$card['receipt']??null;
        $state='unsent';
        if ($event) {
            PolicyFailure::check($event['link_id']===$link['id'] && $event['business_id']===$link['business_id']
                && $event['origin_id']===$link['source_id'] && $event['destination_id']===$link['destination_id']
                && $event['kind']===$kind && $event['resource_id']===$record['id'] && $event['actor']===$actor
                && (int)$event['contract_version']===MiningContract::VERSION,'mapping_changed',409);
            $same=(int)$event['mapping_revision']===$current['revision'] && $event['payload_json']===$payload
                && (int)$event['resource_version']===$record['version'];
            $prior=json_decode($event['payload_json'],true,16,JSON_THROW_ON_ERROR);
            $approved=$event['approver']===$actor && ($prior['pin']??null)===$current['hire']['pin']
                && ($prior['fields']??null)===json_decode($payload,true,16,JSON_THROW_ON_ERROR)['fields']
                && ($prior['commandHash']??null)===($card['commandHash']??null);
            $state=$event['status'];
            if ($state==='delivered' || $state==='reviewed') {
                PolicyFailure::check($approved && ($state==='delivered'
                    ? ($stock && $receipt!==null && $event['receipt']===$receipt) : !$stock),'receipt_conflict',409);
            } elseif ($receipt!==null) {
                PolicyFailure::check($approved && in_array($state,['accepted','held'],true),'orphan_receipt',409);
                $state='recover';
            } elseif (!$same && in_array($state,['held','rejected'],true)) {
                $state='unsent';
            } else {
                PolicyFailure::check($same && in_array($state,['review','accepted','rejected'],true),'stale_preview',409);
                if ($state==='accepted') PolicyFailure::check($stock && $approved,'receipt_conflict',409);
            }
        } else {
            PolicyFailure::check($receipt===null,'orphan_receipt',409);
        }
        $token=self::reviewToken($key,$current['revision'],$payload);
        if ($op==='inspect') {
            $visible=$sending || $state!=='unsent';
            $stateView=['hireStatus'=>$state,'hireSide'=>$sending?'sender':'receiver','stock'=>$stock,
                'canRespond'=>$commands && !$sending && in_array($state,['review','accepted','recover'],true),
                'token'=>$token,'failure'=>$event['failure_code']??null,'attempts'=>(int)($event['attempts']??0)];
            if ($stock && $visible) {
                $stateView+=['firstDay'=>$record['first_day'],'lastDay'=>$record['last_day'],'quantity'=>$card['source']['quantity'],
                    'zone'=>$current['zone'],'component'=>$record['sku'],'kit'=>$record['kit_code']];
                if (!$sending && $state==='delivered') $stateView['booking']=$receipt;
            }
            if (!$stock && $visible) {
                $stateView['loadRef']=$card['source']['load_ref'];
                if (!$sending) $stateView['eta']=$card['local']['window_at']['value'];
            }
            $summary=HireHost::summary($current['map']);
            $summary[$sending?'destination':'source']['code']=$stock
                ? ($sending?'Internal stock':'Confirmed kit') : ($sending?'Matched courier stop':'Ready load');
            return ['state'=>$stateView,'map'=>$summary,'rows'=>[],'next'=>null,'events'=>[],'audit'=>[],
                'site'=>$current['source']['site'],'owner'=>true,'asOf'=>time(),'expiresAt'=>$current['expiresAt'],
                'digest'=>$link['digest'],'canPropose'=>$sending && $commands && $state==='unsent'];
        }
        PolicyFailure::check(($in['confirm']??null)===$token,'stale_preview',409);
        if ($op==='propose') {
            if ($state!=='unsent') return ['status'=>$state];
            if ($event) {
                $this->sql("UPDATE workspace_events SET resource_version=?,mapping_revision=?,occurred_at=?,actor=?,approver=NULL,
                    status='review',payload_json=?,failure_code=NULL,attempts=0,retry_at=NULL WHERE id=?",
                    [$record['version'],$current['revision'],time(),$actor,$payload,$key]);
            } else {
                $this->sql("INSERT INTO workspace_events(id,business_id,link_id,origin_id,destination_id,resource_id,kind,
                    resource_version,contract_version,mapping_revision,actor,occurred_at,correlation_id,payload_json,status)
                    VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,'review')",[$key,$link['business_id'],$link['id'],$link['source_id'],
                    $link['destination_id'],$record['id'],$kind,$record['version'],MiningContract::VERSION,
                    $current['revision'],$actor,time(),$key,$payload]);
            }
            $this->audit($link,$actor,'hire_proposed',$key);
            return ['status'=>'review'];
        }
        if ($op==='approve' || $op==='decline') {
            PolicyFailure::check($state==='review','stale_record',409);
            $reason=null;
            if ($op==='decline') {
                $reason=self::input($in,'reason');
                PolicyFailure::check(in_array($reason,['duplicate','stale','incorrect_mapping','ineligible','declined'],true),'reason_required',422);
            }
            $next=$reason!==null?'rejected':($stock?'accepted':'reviewed');
            $this->sql('UPDATE workspace_events SET status=?,approver=?,failure_code=? WHERE id=?',
                [$next,$reason===null?$actor:null,$reason,$key]);
            $this->audit($link,$actor,'hire_'.$next,$key);
            return ['status'=>$next];
        }
        PolicyFailure::check($stock && in_array($state,['accepted','recover','delivered'],true),'approval_required',409);
        if ($state==='delivered') return ['status'=>'delivered','receipt'=>$receipt];
        $attempt=(int)$event['attempts'];
        if ($receipt===null) {
            PolicyFailure::check($attempt<5 && (int)$event['retry_at']<=time(),'retry_later',409);
            $attempt++;
            $live=$this->authorise($link,$actor,'apply');
            $this->authorise($link,$actor,'accept');
            try {
                $receipt=$adapter->apply(HireHost::context($live,'apply'),$map,$card['digest']);
            } catch (\Throwable $error) {
                $code=$error instanceof PolicyFailure?$error->getMessage():'destination_unavailable';
                $this->sql('UPDATE workspace_events SET attempts=?,failure_code=?,retry_at=? WHERE id=?',
                    [$attempt,$code,time()+5*(2**$attempt),$key]);
                $this->audit($link,$actor,'hire_delivery_failed',$key);
                return ['status'=>'accepted','failure'=>$code];
            }
        }
        $this->sql("UPDATE workspace_events SET status='delivered',receipt=?,attempts=?,failure_code=NULL,retry_at=NULL WHERE id=?",
            [$receipt,$attempt,$key]);
        $this->audit($link,$actor,$state==='recover'?'hire_receipt_recovered':'hire_reserved',$key);
        return ['status'=>'delivered','receipt'=>$receipt];
    }
}
