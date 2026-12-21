<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/**
 * Manual reconciliation cursor: no backfill, no polling unapproved rows.
 * The supervisor selects a persisted source ID and version. The outbox is the
 * durable record of that explicit review, not a claim to intercept guest writes.
 */
trait Delivery
{
    use RebuildOperation;

    private static function eventKey(array $link,string $sourceId,string $kind): string
    {
        return hash('sha256',json_encode([$link['business_id'],$link['source_id'],$link['destination_id'],$sourceId,$kind],JSON_THROW_ON_ERROR));
    }

    private static function reviewToken(string $event, int $revision, string $payload): string
    {
        return hash('sha256',json_encode([$event,$revision,$payload],JSON_THROW_ON_ERROR));
    }

    private function proposal(array $link,array $policy,string $actor,array $in): array
    {
        $source=self::input($in,'record');
        $doc=$this->adapter->document($link['source_id'],$link['recipe'],$policy['map'],$source);
        PolicyFailure::check(($in['version']??null)===(int)$doc['version'],'stale_record',409);
        $stock=$link['recipe']==='stockpile';
        $reverse=$stock && $doc['status']==='voided';
        $kind=$policy['contract']['events'][$reverse?1:0] ?? null;
        PolicyFailure::check($kind && ($stock ? in_array($doc['status'],['issued','voided'],true)
            : in_array($doc['status'],$link['recipe']==='C157'?['completed']:['open','in_progress','blocked'],true)), 'not_actionable',409);
        $id=self::eventKey($link,$source,$kind);
        $old=$this->one('SELECT * FROM workspace_events WHERE id=? FOR UPDATE',[$id]);
        if ($old && $old['status']==='delivered') {
            $this->verifyReceipt($old,$link,$policy);
            return ['id'=>$id,'status'=>'delivered','receipt'=>$old['receipt']];
        }
        // A handover moves the same action, never a second rebuild or road issue.
        if ($old && $link['recipe']==='rebuild' && in_array($old['status'],['held','conflict'],true)) {
            return $this->resumeAssessment($link,$policy,$old,['document'=>$doc,'mapping'=>$policy['map'],
                'card'=>ShiftAssessment::card($link,$policy,$doc,$actor)],$actor);
        }
        if ($old && !$stock && !in_array($old['status'],['held','review'],true) && $old['link_id']===$link['id']) {
            return ['id'=>$id,'status'=>$old['status']];
        }
        $trace=$id;
        $prior=null;
        $failure=null;
        $payload=['document'=>$doc,'mapping'=>$policy['map']];
        if (!$stock) {
            $payload['card']=ShiftAssessment::card($link,$policy,$doc,$actor);
            if ($link['recipe']==='C157') $prior=$trace=$policy['request'];
        }
        if ($stock) {
            $payload['movement']=StockTransfer::payload($doc,$policy['map'],$reverse);
            $this->stock->withDocket($link['source_id'],$policy,$doc);
            if ($reverse) {
                $trace=$prior=self::eventKey($link,$source,'docket.issued');
                $dispatch=$this->one("SELECT * FROM workspace_events WHERE id=? AND link_id=? FOR UPDATE",[$prior,$link['id']]);
                if ($dispatch && in_array($dispatch['status'],['held','conflict'],true)) {
                    $priorPayload=$this->sameDispatch($dispatch,$payload);
                    $dispatch=$this->recoverTransfer($link,$dispatch,$priorPayload,$actor);
                }
                if ($dispatch && in_array($dispatch['status'],['review','queued','failed','held','cancelled','conflict'],true)) {
                    // A void is not permission to transfer stock from an unrelated pile.
                    $this->sameDispatch($dispatch,$payload);
                    return $this->cancelUnposted($dispatch,$link,$actor);
                }
                if (!$dispatch || $dispatch['status']!=='delivered') {
                    // A reversal with no original is an exception, never an actionable request.
                    $failure='missing_dispatch';
                } else {
                    $this->original($prior,$link,$payload);
                }
            }
            if ($failure===null) {
                // Validate the typed source fact before queueing. The reviewed
                // destination command keeps its own narrower guest payload.
                $route=$reverse?'C162':'C161';
                $fact=$this->stock->projection($route,RouteCatalogue::entry($route)['fields'],$policy,
                    $source,(int)$doc['version'],$dispatch ?? null);
                PolicyFailure::check($fact['unit']==='kg' && $fact['mass_qty']===(string)$payload['movement']['qty_kg']
                    && $fact['docket_ref']===$doc['docket_number'],'quantity_conflict',409);
            }
            $found=$this->stock->receipt($link['destination_id'],$id,$payload['movement']);
            if ($old) {
                $saved=json_decode($old['payload_json'],true,32,JSON_THROW_ON_ERROR);
                if (isset($saved['period'])) $payload['period']=$saved['period'];
            }
            PolicyFailure::check(!$found || ($old && $old['approver'] && $saved===$payload),'orphan_receipt',409);
            if ($old && $found && in_array($old['status'],['held','conflict'],true)) {
                $posted=$this->recoverTransfer($link,$old,$payload,$actor);
                PolicyFailure::check($posted['status']==='delivered','receipt_conflict',409);
                return ['id'=>$id,'status'=>'delivered','receipt'=>$posted['receipt']];
            }
        }
        if ($old && $link['recipe']==='road' && $old['status']==='held') {
            return $this->resumeRoad($link,$policy,$old,$payload,$actor);
        }
        if ($old && !$stock && $old['status']==='review' && $old['link_id']===$link['id']
            && (int)$old['mapping_revision']===(int)$link['revision']) {
            $saved=json_decode($old['payload_json'],true,32,JSON_THROW_ON_ERROR);
            PolicyFailure::check($saved['mapping']===$payload['mapping'],'correction_requires_review',409);
            if ($saved['document']!==$doc) {
                PolicyFailure::check((int)$old['resource_version']<=(int)$doc['version'],'stale_record',409);
                $this->sql("UPDATE workspace_events SET payload_json=?,resource_version=?,actor=?,occurred_at=?
                    WHERE id=? AND status='review'",
                    [json_encode($payload,JSON_THROW_ON_ERROR),$doc['version'],$actor,time(),$id]);
                $this->audit($link,$actor,'proposal_superseded',$id);
            }
            return ['id'=>$id,'status'=>'review'];
        }
        if ($old) {
            PolicyFailure::check($old['link_id']===$link['id'] && json_decode($old['payload_json'],true)===$payload,'correction_requires_review',409);
            $reviewPeriod=$stock && $old['status']==='conflict' && $old['failure_code']==='period_unavailable'
                && $actor===$link['approved_by'];
            if ($old['status']!=='held' && !$reviewPeriod) {
                $result=['id'=>$id,'status'=>$old['status']];
                if ($old['failure_code']!==null) $result['failure']=$old['failure_code'];
                return $result;
            }
            $this->sql("UPDATE workspace_events SET status='review',mapping_revision=?,actor=?,approver=NULL,failure_code=NULL,retry_at=NULL,attempts=0 WHERE id=?",
                [$link['revision'],$actor,$id]);
        } else {
            $this->sql("INSERT INTO workspace_events (id,business_id,link_id,origin_id,destination_id,resource_id,kind,resource_version,
                    contract_version,mapping_revision,actor,occurred_at,correlation_id,causation_id,payload_json,status)
                VALUES(?,?,?,?,?,?,?,?,1,?,?,?,?,?,?,'review')",
                [$id,$link['business_id'],$link['id'],$link['source_id'],$link['destination_id'],$source,$kind,$doc['version'],
                    $link['revision'],$actor,time(),$trace,$prior,json_encode($payload,JSON_THROW_ON_ERROR)]);
        }
        if ($failure!==null) {
            $this->sql("UPDATE workspace_events SET status='conflict',failure_code=? WHERE id=?",[$failure,$id]);
            $this->audit($link,$actor,$failure,$id);
            return ['id'=>$id,'status'=>'conflict','failure'=>$failure];
        }
        $this->audit($link,$actor,$kind,$id);
        return ['id'=>$id,'status'=>'review'];
    }

    /** A pause can hold a delivery after the guest commit but before the host acknowledgement.
     * An owner may reconcile that exact receipt after re-consent. Never replay a held command. */
    private function recoverTransfer(array $link,array $record,array $payload,string $actor): array
    {
        $receipt=$this->stock->receipt($link['destination_id'],$record['id'],$payload['movement']);
        if ($receipt===null) return $record;
        PolicyFailure::check($actor===$link['approved_by'] && $record['approver']===$actor);
        $this->authorise($link,'@stock','deliver');
        PolicyFailure::check($record['link_id']===$link['id'] && $record['business_id']===$link['business_id']
            && $record['origin_id']===$link['source_id'] && $record['destination_id']===$link['destination_id']
            && $record['id']===self::eventKey($link,$payload['document']['id'],$record['kind'])
            && $record['resource_id']===$payload['document']['id'] && $record['kind']==='docket.'.$payload['document']['status']
            && (int)$record['resource_version']===$payload['document']['version'] && $record['receipt']===null,
            'receipt_conflict',409);
        $this->sql("UPDATE workspace_events SET status='delivered',receipt=?,failure_code=NULL,retry_at=NULL WHERE id=?",
            [$receipt,$record['id']]);
        $this->audit($link,$actor,'transfer_receipt_recovered',$record['id']);
        return ['status'=>'delivered','receipt'=>$receipt]+$record;
    }

    private function verifyReceipt(array $event,array $link,array $policy): void
    {
        if ($link['recipe']==='road') { $this->verifyRoadReceipt($event,$link,$policy); return; }
        if ($link['recipe']==='rebuild') { $this->verifyAssessmentReceipt($event,$link,$policy); return; }
        $saved=json_decode($event['payload_json'],true,32,JSON_THROW_ON_ERROR);
        PolicyFailure::check($event['link_id']===$link['id'] && $saved['mapping']===$policy['map']
            && !empty($event['receipt'])
            && $this->stock->receipt($link['destination_id'],$event['id'],$saved['movement'])===$event['receipt'],
            'receipt_conflict',409);
    }

    /** Compare both immutable identities and the host's local mapping, not the printed number alone. */
    private function sameDispatch(array $record,array $payload): array
    {
        $old=json_decode($record['payload_json'],true,32,JSON_THROW_ON_ERROR);
        PolicyFailure::check($record['kind']==='docket.issued' && $old['mapping']===$payload['mapping'] &&
            $old['document']['status']==='issued' && $payload['document']['status']==='voided' &&
            $old['document']['id']===$payload['document']['id'] &&
            $old['document']['dispatch_date']===$payload['document']['dispatch_date'] &&
            $old['document']['version']+1===$payload['document']['version'] &&
            $old['document']['net_kg']===$payload['document']['net_kg'] &&
            $old['document']['docket_number']===$payload['document']['docket_number'] &&
            $old['movement']===StockTransfer::payload($old['document'],$old['mapping'],false),'dispatch_conflict',409);
        return $old;
    }

    private function original(string $prior,array $link,array $payload): string
    {
        $record=$this->one("SELECT * FROM workspace_events WHERE id=? AND link_id=? AND status='delivered' FOR UPDATE",[$prior,$link['id']]);
        PolicyFailure::check(!empty($record['receipt']) && !empty($record['approver'])
            && $prior===self::eventKey($link,$payload['document']['id'],'docket.issued'),'missing_dispatch',409);
        $old=$this->sameDispatch($record,$payload);
        PolicyFailure::check($this->stock->receipt($link['destination_id'],$prior,$old['movement'])===$record['receipt'],'dispatch_conflict',409);
        return $record['receipt'];
    }

    /** A lost acknowledgement must never be mistaken for an unposted dispatch. */
    private function cancelUnposted(array $event,array $link,string $actor): array
    {
        $id=$event['id'];
        if ($event['status']!=='cancelled') {
            $payload=json_decode($event['payload_json'],true,32,JSON_THROW_ON_ERROR);
            PolicyFailure::check($event['kind']==='docket.issued' && $event['receipt']===null
                && $this->stock->receipt($link['destination_id'],$id,$payload['movement'])===null,'dispatch_pending',409);
            $this->sql("UPDATE workspace_events SET status='cancelled',failure_code='void_before_post',retry_at=NULL WHERE id=?",[$id]);
            $this->audit($link,$actor,'void_before_post',$id);
        }
        return ['id'=>$id,'status'=>'cancelled','failure'=>'void_before_post'];
    }

    private function deliverCommand(string $op,string $actor,array $link,array $policy,array $in): array
    {
        if ($op==='propose') return $this->proposal($link,$policy,$actor,$in);
        PolicyFailure::check($actor===$link['approved_by']);
        $id=self::input($in,'event',64);
        $event=$this->one('SELECT * FROM workspace_events WHERE link_id=? AND id=? FOR UPDATE',[$link['id'],$id]);
        PolicyFailure::check($event && (int)$event['mapping_revision']===(int)$link['revision']
            && $event['id']===self::eventKey($link,$event['resource_id'],$event['kind']),'stale_event',409);
        if ($event['status']==='delivered') {
            $this->verifyReceipt($event,$link,$policy);
            return ['status'=>'delivered','receipt'=>$event['receipt']];
        }
        if ($event['status']==='cancelled') return $this->cancelUnposted($event,$link,$actor);
        if ($link['recipe']!=='stockpile' && in_array($op,['acknowledge','dismiss'],true)) {
            $token=self::reviewToken($id,(int)$link['revision'],$event['payload_json']);
            PolicyFailure::check(($in['reviewToken']??null)===$token,'stale_record',409);
        }
        if ($op==='dismiss') {
            PolicyFailure::check($event['status']==='review','not_pending',409);
            $reason=array_key_exists('reason',$in) ? $in['reason'] : 'reviewer_declined';
            PolicyFailure::check(in_array($reason,['reviewer_declined','incorrect_mapping','duplicate','incorrect_quantity','unauthorised'],true),
                'invalid_reason',422);
            $this->sql("UPDATE workspace_events SET status='dismissed' WHERE id=?",[$id]);
            $this->audit($link,$actor,'dismissed_'.$reason,$id);
            return ['status'=>'dismissed'];
        }
        $this->authorise($link,$event['actor'],'propose');
        $this->permission($link['source_id'],$link['destination_id'],$actor,'propose');
        if ($link['recipe']==='road' && $op!=='acknowledge') return $this->roadCommand($op,$actor,$link,$policy,$event,$in);
        if ($link['recipe']==='rebuild' && $op!=='acknowledge') return $this->rebuildCommand($op,$actor,$link,$policy,$event,$in);
        if ($link['recipe']!=='stockpile') {
            PolicyFailure::check($event['status']==='review' && $op==='acknowledge','review_only',409);
            $current=$this->adapter->document($link['source_id'],$link['recipe'],$policy['map'],$event['resource_id']);
            $existing=json_decode($event['payload_json'],true,32,JSON_THROW_ON_ERROR);
            PolicyFailure::check($current===$existing['document'] && $existing['mapping']===$policy['map'],'stale_record',409);
            $this->sql("UPDATE workspace_events SET status='reviewed',approver=? WHERE id=?",[$actor,$id]);
            $this->audit($link,$actor,'reviewed_no_domain_change',$id);
            return ['status'=>'reviewed'];
        }
        PolicyFailure::check(MiningContract::flags()['events'],'delivery_disabled');
        $this->authorise($link,'@stock','deliver');
        $payload=json_decode($event['payload_json'],true,32,JSON_THROW_ON_ERROR);
        $destination=$link['destination_id'];
        if ($op==='approve') {
            PolicyFailure::check(($in['confirm']??null)===$id && $event['status']==='review', 'confirmation_required',409);
            try {
                $this->stock->withDocket($link['source_id'],$policy,$payload['document']);
            } catch (PolicyFailure $e) {
                if ($e->getMessage()!=='void_before_post') throw $e;
                return $this->cancelUnposted($event,$link,$actor);
            }
            if ($event['kind']==='docket.voided') $this->original((string)$event['causation_id'],$link,$payload);
            // A reopened, replaced or edited period requires a new approval.
            $payload['period']=$this->stock->period($destination,$payload['movement']['movement_date']);
            $this->sql("UPDATE workspace_events SET status='queued',approver=?,payload_json=? WHERE id=?",
                [$actor,json_encode($payload,JSON_THROW_ON_ERROR),$id]);
            $this->audit($link,$actor,'queued',$id);
            return ['status'=>'queued'];
        }
        PolicyFailure::check(in_array($op,['deliver','retry'],true) && $event['approver']===$actor
            && in_array($event['status'],['queued','failed'],true) && (int)$event['attempts']<5
            && (int)$event['retry_at']<=time(),'not_due',409);
        $attempt=(int)$event['attempts']+1;
        try {
            PolicyFailure::check($payload['mapping']===$policy['map'] && $payload['document']['id']===$event['resource_id']
                && $payload['document']['version']===(int)$event['resource_version']
                && $event['kind']==='docket.'.$payload['document']['status'] && $payload['movement']===StockTransfer::payload(
                $payload['document'],$policy['map'],$event['kind']==='docket.voided'),'mapping_changed',409);
            $receipt=$this->stock->receipt($destination,$id,$payload['movement']);
            // Look for a committed receipt BEFORE re-reading a potentially since-voided source.
            if ($receipt===null) {
                if ($event['kind']==='docket.voided') $this->original((string)$event['causation_id'],$link,$payload);
                $receipt=$this->stock->withDocket($link['source_id'],$policy,$payload['document'],
                    fn()=>$this->stock->post($destination,$policy['destination']['generation'],$id,$payload['movement'],$payload['period']??[]));
                PolicyFailure::check($receipt!==null,'receipt_missing',409);
            }
        } catch (\Throwable $e) {
            $code=$e instanceof PolicyFailure?$e->getMessage():'destination_unavailable';
            if ($code==='void_before_post') return $this->cancelUnposted($event,$link,'@stock');
            $retry=$code==='destination_unavailable' && $attempt<5;
            $state=$retry?'failed':'conflict';
            $backoff=5*(2**$attempt);
            $this->sql('UPDATE workspace_events SET status=?,attempts=?,failure_code=?,retry_at=? WHERE id=?',
                [$state,$attempt,$code,$retry?time()+min(300,$backoff+random_int(0,intdiv($backoff,2))):null,$id]);
            $this->audit($link,'@stock',$code,$id);
            return ['status'=>$state,'failure'=>$code];
        }
        $this->sql("UPDATE workspace_events SET status='delivered',receipt=?,attempts=?,failure_code=NULL,retry_at=NULL WHERE id=?",
            [$receipt,$attempt,$id]);
        $this->audit($link,'@stock','delivered',$id);
        return ['status'=>'delivered','receipt'=>$receipt];
    }

    /** CLI and manual delivery use the same policy and locking path, including on retries. */
    public function drain(int $limit=10): array
    {
        PolicyFailure::check(MiningContract::flags()['events'],'delivery_disabled');
        $limit=min(50,max(1,$limit));
        $jobs=$this->sql("SELECT e.id,e.origin_id,e.link_id,e.mapping_revision,e.approver FROM workspace_events e
            JOIN workspace_links l ON l.id=e.link_id AND l.revision=e.mapping_revision
            WHERE l.status='commands' AND e.status IN ('queued','failed') AND e.attempts<5
            AND (e.retry_at IS NULL OR e.retry_at<=?) ORDER BY e.occurred_at,e.id LIMIT $limit",[time()]);
        $counts=[];
        foreach ($jobs->fetchAll(PDO::FETCH_ASSOC) as $job) {
            try {
                $state=$this->run($job['origin_id'],$job['approver'],['operation'=>'deliver','link'=>$job['link_id'],
                    'revision'=>(int)$job['mapping_revision'],'event'=>$job['id']])['status'];
            } catch (\Throwable) {
                $state='blocked';
                // Permission checks can fail before dispatch. Never silently resume a revoked operation.
                $this->sql("UPDATE workspace_events SET status='held',failure_code='revalidation_required'
                    WHERE id=? AND mapping_revision=? AND status IN ('queued','failed')",[$job['id'],$job['mapping_revision']]);
            }
            $counts[$state]=($counts[$state]??0)+1;
        }
        return $counts;
    }
}
