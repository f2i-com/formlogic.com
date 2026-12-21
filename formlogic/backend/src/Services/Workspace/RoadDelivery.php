<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

/** C159 is separately consented. Existing review-only mappings cannot submit a guest request. */
trait RoadDelivery
{
    private function roadReceipt(array $link,array $policy,array $payload,string $id): ?string
    {
        PolicyFailure::check(isset($payload['road'],$payload['card']) && $payload['mapping']===$policy['map'],'receipt_conflict',409);
        // A later review-only connection may reconcile the same already posted request.
        $body=RoadRequest::body($payload['card'],['road'=>$payload['road']['bounds']]+$policy,$payload['road']['facts']);
        return (new RoadRequest($this->native))->receipt($link['destination_id'],$id,$body);
    }

    private function verifyRoadReceipt(array $event,array $link,array $policy): void
    {
        $payload=json_decode($event['payload_json'],true,32,JSON_THROW_ON_ERROR);
        PolicyFailure::check($event['link_id']===$link['id'] && $event['kind']==='road.requested' && !empty($event['receipt'])
            && $event['receipt']===$this->roadReceipt($link,$policy,$payload,$event['id']),'receipt_conflict',409);
    }

    private function inspectRoadReceipt(array &$event,array $link,array $policy,array $payload): void
    {
        try {
            $receipt=$this->roadReceipt($link,$policy,$payload,$event['id']);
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

    /** Releasing a held item requires fresh review. Recover lost acknowledgements first. */
    private function resumeRoad(array $link,array $policy,array $old,array $payload,string $actor): array
    {
        $id=$old['id'];
        $prior=json_decode($old['payload_json'],true,32,JSON_THROW_ON_ERROR);
        PolicyFailure::check($old['link_id']===$link['id'] && $prior['mapping']===$payload['mapping'],'correction_requires_review',409);
        if (isset($prior['road'])) {
            PolicyFailure::check($actor===$link['approved_by'] && $old['approver']===$actor);
            $receipt=$this->roadReceipt($link,$policy,$prior,$id);
            if ($receipt!==null) {
                $this->sql("UPDATE workspace_events SET status='delivered',receipt=?,failure_code=NULL,retry_at=NULL WHERE id=?",[$receipt,$id]);
                $this->audit($link,$actor,'road_receipt_recovered',$id);
                return ['id'=>$id,'status'=>'delivered','receipt'=>$receipt];
            }
        }
        $this->sql("UPDATE workspace_events SET status='review',mapping_revision=?,payload_json=?,resource_version=?,
            actor=?,approver=NULL,failure_code=NULL,retry_at=NULL,attempts=0,occurred_at=? WHERE id=?",
            [$link['revision'],json_encode($payload,JSON_THROW_ON_ERROR),$payload['document']['version'],$actor,time(),$id]);
        $this->audit($link,$actor,'road_review_required',$id);
        return ['id'=>$id,'status'=>'review'];
    }

    private function roadCommand(string $op,string $actor,array $link,array $policy,array $event,array $in): array
    {
        PolicyFailure::check(isset($policy['road']) && $actor===$link['approved_by'],'review_only',409);
        PolicyFailure::check(MiningContract::flags()['events'],'delivery_disabled');
        $this->authorise($link,$actor,'issue_road');
        $id=$event['id'];
        $request=new RoadRequest($this->native);
        $payload=json_decode($event['payload_json'],true,32,JSON_THROW_ON_ERROR);
        $doc=$payload['document'];
        PolicyFailure::check($payload['mapping']===$policy['map'] && $event['kind']==='road.requested'
            && $event['origin_id']===$link['source_id'] && $event['destination_id']===$link['destination_id']
            && $event['business_id']===$link['business_id'] && $doc['id']===$event['resource_id']
            && $doc['version']===(int)$event['resource_version'],'mapping_changed',409);
        if ($op==='approve') {
            PolicyFailure::check(($in['confirm']??null)===$id && $event['status']==='review','confirmation_required',409);
            PolicyFailure::check(($in['reviewToken']??null)===self::reviewToken($id,(int)$link['revision'],$event['payload_json']),'stale_record',409);
            PolicyFailure::check(!array_diff(array_keys($in),['operation','link','revision','event','confirm','reviewToken','road']),'invalid_road_details',422);
            $request->checkSource($policy,$doc);
            PolicyFailure::check(ShiftAssessment::card($link,$policy,$doc,$actor)===$payload['card'],'stale_record',409);
            $body=RoadRequest::body($payload['card'],$policy,$in['road']??null);
            PolicyFailure::check($request->receipt($link['destination_id'],$id,$body)===null,'orphan_receipt',409);
            $payload['road']=['facts'=>$in['road'],'bounds'=>$policy['road']];
            $this->sql("UPDATE workspace_events SET status='queued',approver=?,payload_json=? WHERE id=?",
                [$actor,json_encode($payload,JSON_THROW_ON_ERROR),$id]);
            $this->audit($link,$actor,'road_request_approved',$id);
            return ['status'=>'queued'];
        }
        PolicyFailure::check(in_array($op,['deliver','retry'],true) && $event['approver']===$actor
            && in_array($event['status'],['queued','failed'],true) && (int)$event['attempts']<5
            && (int)$event['retry_at']<=time(),'not_due',409);
        $attempt=(int)$event['attempts']+1;
        try {
            PolicyFailure::check(($payload['road']['bounds']??null)===$policy['road'],'mapping_changed',409);
            $receipt=$this->roadReceipt($link,$policy,$payload,$id);
            if ($receipt===null) {
                $receipt=$request->checkSource($policy,$doc,static function() use ($request,$link,$policy,$doc,$actor,$event,$payload,$id) {
                    $card=ShiftAssessment::card($link,$policy,$doc,$actor,$event);
                    PolicyFailure::check($card===$payload['card'],'stale_record',409);
                    return $request->post($policy,$id,RoadRequest::body($card,$policy,$payload['road']['facts']));
                });
            }
            PolicyFailure::check($receipt!==null,'receipt_missing',409);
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
        $this->audit($link,$actor,'road_request_opened',$id);
        return ['status'=>'delivered','receipt'=>$receipt];
    }
}
