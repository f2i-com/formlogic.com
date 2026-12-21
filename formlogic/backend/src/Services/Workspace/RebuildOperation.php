<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

/** C156 requires the receiving owner's separate consent and per-event selection. */
trait RebuildOperation
{
    private function assessmentReceipt(array $policy,array $payload,string $id): ?string
    {
        PolicyFailure::check(isset($payload['assessment']) && $payload['mapping']===$policy['map'],'receipt_conflict',409);
        return (new AssessmentTransfer($this->native))->receipt($policy,$id,$payload['assessment']);
    }

    private function verifyAssessmentReceipt(array $event,array $link,array $policy): void
    {
        $payload=json_decode($event['payload_json'],true,32,JSON_THROW_ON_ERROR);
        PolicyFailure::check($event['link_id']===$link['id'] && $event['kind']==='rebuild.requested' && !empty($event['receipt'])
            && $event['receipt']===$this->assessmentReceipt($policy,$payload,$event['id']),'receipt_conflict',409);
    }

    private function inspectAssessment(array &$event,array $policy,array $payload): void
    {
        try {
            $receipt=$this->assessmentReceipt($policy,$payload,$event['id']);
            if ($event['status']==='delivered') {
                if (!$receipt || $receipt!==$event['receipt']) $event['failure_code']='receipt_missing';
            } elseif ($receipt!==null) {
                $event['receipt']=$receipt;
                $event['failure_code']='ack_pending';
            }
        } catch (\Throwable) {
            $event['failure_code']='receipt_conflict';
        }
    }

    private function resumeAssessment(array $link,array $policy,array $old,array $payload,string $actor): array
    {
        $id=$old['id'];
        $prior=json_decode($old['payload_json'],true,32,JSON_THROW_ON_ERROR);
        PolicyFailure::check($old['link_id']===$link['id'] && $prior['mapping']===$payload['mapping'],'correction_requires_review',409);
        if (isset($prior['assessment'])) {
            PolicyFailure::check($actor===$link['approved_by'] && $old['approver']===$actor);
            $receipt=$this->assessmentReceipt($policy,$prior,$id);
            if ($receipt!==null) {
                $this->sql("UPDATE workspace_events SET status='delivered',receipt=?,failure_code=NULL,retry_at=NULL WHERE id=?",[$receipt,$id]);
                $this->audit($link,$actor,'assessment_receipt_recovered',$id);
                return ['id'=>$id,'status'=>'delivered','receipt'=>$receipt];
            }
        }
        // A remap or conflict never silently reuses the previous component selection.
        $this->sql("UPDATE workspace_events SET status='review',mapping_revision=?,payload_json=?,resource_version=?,
            actor=?,approver=NULL,failure_code=NULL,retry_at=NULL,attempts=0,occurred_at=? WHERE id=?",
            [$link['revision'],json_encode($payload,JSON_THROW_ON_ERROR),$payload['document']['version'],$actor,time(),$id]);
        $this->audit($link,$actor,'assessment_review_required',$id);
        return ['id'=>$id,'status'=>'review'];
    }

    private function rebuildCommand(string $op,string $actor,array $link,array $policy,array $event,array $in): array
    {
        PolicyFailure::check(isset($policy['assessment']) && $actor===$link['approved_by'],'review_only',409);
        PolicyFailure::check(MiningContract::flags()['events'],'delivery_disabled');
        $this->authorise($link,$actor,'assess');
        $id=$event['id'];
        $transfer=new AssessmentTransfer($this->native);
        $payload=json_decode($event['payload_json'],true,32,JSON_THROW_ON_ERROR);
        $doc=$payload['document'];
        PolicyFailure::check($payload['mapping']===$policy['map'] && $event['kind']==='rebuild.requested'
            && $event['origin_id']===$link['source_id'] && $event['destination_id']===$link['destination_id']
            && $event['business_id']===$link['business_id'] && $doc['id']===$event['resource_id']
            && $doc['version']===(int)$event['resource_version'],'mapping_changed',409);
        if ($op==='approve') {
            PolicyFailure::check(($in['confirm']??null)===$id && $event['status']==='review','confirmation_required',409);
            PolicyFailure::check(($in['reviewToken']??null)===self::reviewToken($id,(int)$link['revision'],$event['payload_json']),'stale_record',409);
            PolicyFailure::check(!array_diff(array_keys($in),['operation','link','revision','event','confirm','reviewToken','assessment']),'invalid_assessment',422);
            PolicyFailure::check($this->adapter->document($link['source_id'],'rebuild',$policy['map'],$doc['id'])===$doc
                && ShiftAssessment::card($link,$policy,$doc,$actor)===$payload['card'],'stale_record',409);
            $payload['assessment']=$transfer->body($policy,$id,$in['assessment']??null);
            PolicyFailure::check($this->assessmentReceipt($policy,$payload,$id)===null,'orphan_receipt',409);
            $this->sql("UPDATE workspace_events SET status='queued',approver=?,payload_json=? WHERE id=?",
                [$actor,json_encode($payload,JSON_THROW_ON_ERROR),$id]);
            $this->audit($link,$actor,'assessment_approved',$id);
            return ['status'=>'queued'];
        }
        PolicyFailure::check(in_array($op,['deliver','retry'],true) && $event['approver']===$actor
            && in_array($event['status'],['queued','failed'],true) && (int)$event['attempts']<5
            && (int)$event['retry_at']<=time(),'not_due',409);
        $attempt=(int)$event['attempts']+1;
        try {
            $receipt=$this->assessmentReceipt($policy,$payload,$id);
            if ($receipt===null) {
                $body=$payload['assessment'];
                $facts=array_diff_key($body,array_flip(['event','machine','machineCode','site']));
                $facts['omitFault']=$body['faultCode']==='';
                PolicyFailure::check($transfer->body($policy,$id,$facts)===$body
                    && ShiftAssessment::card($link,$policy,$doc,$actor)===$payload['card'],'stale_record',409);
                $card=ShiftAssessment::card($link,$policy,$doc,$actor,$event,$body);
                PolicyFailure::check($card['local']['component_ref']['value']===$body['component']
                    && ($card['local']['fault_code']['value']??'')===$body['faultCode'],'invalid_assessment',409);
                $receipt=$transfer->post($policy,$doc,$body);
            }
        } catch (\Throwable $e) {
            $code=$e instanceof PolicyFailure ? $e->getMessage() : 'destination_unavailable';
            $retry=$code==='destination_unavailable' && $attempt<5;
            $status=$retry?'failed':'conflict';
            $this->sql('UPDATE workspace_events SET status=?,attempts=?,failure_code=?,retry_at=? WHERE id=?',
                [$status,$attempt,$code,$retry?time()+5*(2**$attempt)+random_int(0,5):null,$id]);
            $this->audit($link,$actor,$code,$id);
            return ['status'=>$status,'failure'=>$code];
        }
        $this->sql("UPDATE workspace_events SET status='delivered',receipt=?,attempts=?,failure_code=NULL,retry_at=NULL WHERE id=?",
            [$receipt,$attempt,$id]);
        $this->audit($link,$actor,'assessment_opened',$id);
        return ['status'=>'delivered','receipt'=>$receipt];
    }
}
