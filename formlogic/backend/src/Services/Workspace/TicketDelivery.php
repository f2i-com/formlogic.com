<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/** Explicit sender release, receiver decision, and separate idempotent application. */
trait TicketDelivery
{
    private function ticketReview(string $app,string $actor,string $op,array $link,array $p,array $in): array
    {
        $sending=$app===$link['source_id'];
        $grant=match($op) {
            'inspect'=>'review','propose'=>'propose','decline'=>'reject','approve'=>'accept','openTicket'=>'apply',
            default=>throw new PolicyFailure('operation_not_permitted',403),
        };
        PolicyFailure::check($actor===$link['approved_by'] && $p['delegate']==='' && $p['expiresAt']!==null);
        $commands=$link['status']==='commands' && MiningContract::flags()['events'];
        if ($op!=='inspect') {
            PolicyFailure::check($commands,'events_disabled',403);
            PolicyFailure::check($sending===($op==='propose'));
            $keys=['operation','link','revision','confirm'];
            if ($op==='decline') $keys[]='reason';
            PolicyFailure::check(!array_diff(array_keys($in),$keys),'invalid_input',422);
        }
        $this->authorise($link,$actor,$grant);
        if ($op!=='inspect') $this->authorise($link,$actor,'review');
        if ($grant==='apply') $this->authorise($link,$actor,'accept');
        $record=$p['map']['source'];
        $kind=$p['contract']['events'][0];
        $id=self::eventKey($link,$record['id'],$kind);
        $e=$this->one('SELECT * FROM workspace_events WHERE id=? FOR UPDATE',[$id]);
        if ($e) {
            PolicyFailure::check($e['link_id']===$link['id'] && $e['actor']===$actor && $e['business_id']===$link['business_id']
                && $e['origin_id']===$link['source_id'] && $e['destination_id']===$link['destination_id']
                && $e['resource_id']===$record['id'] && $e['kind']===$kind && (int)$e['contract_version']===MiningContract::VERSION,
                'mapping_changed',409);
        }
        $approved=$e && $e['approver']===$actor && in_array($e['status'],['accepted','held','delivered'],true);
        $reason=$op==='decline'?self::input($in,'reason'):null;
        $projection=TicketRequest::project($link,$p,$grant,$reason,$approved);
        $body=TicketRequest::command($id,$p,$projection);
        $payload=MiningContract::canonical(['subject'=>$p['ticketSubject'],'command'=>hash('sha256',MiningContract::canonical($body))]);
        $ticket=new TicketRequest($this->native);
        $receipt=$ticket->receipt($p,$id,$body);
        $same=$e && $e['payload_json']===$payload && (int)$e['resource_version']===$record['version'];
        $current=$same && (int)$e['mapping_revision']===$p['revision'];
        $state='unsent';
        if ($receipt!==null) {
            PolicyFailure::check($approved && $same,'orphan_receipt',409);
            $state=$e['status']==='delivered'?'delivered':'recover';
            PolicyFailure::check($state==='recover' || $e['receipt']===$receipt,'receipt_conflict',409);
        } elseif ($e) {
            PolicyFailure::check($e['status']!=='delivered','receipt_missing',409);
            PolicyFailure::check($current || $e['status']==='held','stale_record',409);
            if ($current) $state=$e['status'];
        }
        $token=self::reviewToken($id,$p['revision'],$payload.$state);
        if ($op==='inspect') {
            $visible=$sending || $state!=='unsent';
            $view=['ticketStatus'=>$state,'sending'=>$sending,'sourceRevision'=>$record['version'],'token'=>$token,
                'canRespond'=>$commands && !$sending && in_array($state,['review','accepted','recover'],true),
                'reason'=>$e['failure_code']??null,'retryAt'=>isset($e['retry_at'])?(int)$e['retry_at']:null];
            if ($visible) $view+=['subject'=>$body['subject'],'ticketCode'=>$body['ticket_code'],'priority'=>$body['priority'],
                'category'=>$body['category'],'references'=>[$projection]];
            if (!$sending && $state==='delivered') $view['ticketId']=$receipt;
            $audit=$this->sql('SELECT action,actor,occurred_at,trace_id FROM workspace_audit WHERE link_id=? AND revision=? ORDER BY occurred_at DESC LIMIT 20',
                [$link['id'],$p['revision']])->fetchAll(PDO::FETCH_ASSOC);
            return ['state'=>$view,'owner'=>true,'asOf'=>time(),'expiresAt'=>$p['expiresAt'],'digest'=>$link['digest'],
                'canPropose'=>$commands && $sending && $state==='unsent','site'=>$p['source']['site'],
                'map'=>['source'=>['code'=>$sending?$record['code']:'Issue'],'destination'=>['code'=>$p['map']['destination']['code']]],
                'events'=>[],'rows'=>[],'audit'=>$audit,'next'=>null];
        }
        if ($op==='openTicket' && $state==='delivered') return ['status'=>'delivered','receipt'=>$receipt];
        PolicyFailure::check(($in['confirm']??null)===$token,'stale_preview',409);
        if ($op==='propose') {
            PolicyFailure::check($state==='unsent','already_reviewed',409);
            if ($e) {
                $this->sql("UPDATE workspace_events SET approver=NULL,status='review',mapping_revision=?,resource_version=?,
                    occurred_at=?,payload_json=?,failure_code=NULL,retry_at=NULL,attempts=0 WHERE id=?",
                    [$p['revision'],$record['version'],time(),$payload,$id]);
            } else {
                $this->sql("INSERT INTO workspace_events(id,business_id,link_id,origin_id,destination_id,resource_id,kind,resource_version,
                    contract_version,mapping_revision,actor,occurred_at,correlation_id,payload_json,status)
                    VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,'review')",[$id,$link['business_id'],$link['id'],$link['source_id'],
                        $link['destination_id'],$record['id'],$kind,$record['version'],MiningContract::VERSION,
                        $p['revision'],$actor,time(),$id,$payload]);
            }
            $this->audit($link,$actor,'ticket_proposed',$id);
            return ['status'=>'review'];
        }
        if ($op==='approve' || $op==='decline') {
            PolicyFailure::check($state==='review','already_reviewed',409);
            $next=$op==='approve'?'accepted':'rejected';
            $this->sql('UPDATE workspace_events SET status=?,approver=?,failure_code=? WHERE id=?',[$next,$actor,$reason,$id]);
            $this->audit($link,$actor,'ticket_'.$next,$id);
            return ['status'=>$next];
        }
        PolicyFailure::check($approved && in_array($state,['accepted','recover'],true),'approval_required',409);
        $attempt=(int)$e['attempts']+1;
        if ($receipt===null) {
            PolicyFailure::check($current && $attempt<=5 && (int)$e['retry_at']<=time(),'retry_later',409);
            try {
                $receipt=$ticket->post($p,$id,$body);
            } catch (\Throwable $error) {
                $code=$error instanceof PolicyFailure?$error->getMessage():'destination_unavailable';
                $retry=$code==='destination_unavailable' && $attempt<5;
                $next=$retry?'accepted':'conflict';
                $this->sql('UPDATE workspace_events SET status=?,attempts=?,failure_code=?,retry_at=? WHERE id=?',
                    [$next,$attempt,$code,$retry?time()+5*(2**$attempt)+random_int(0,5):null,$id]);
                $this->audit($link,$actor,$code,$id);
                return ['status'=>$next,'failure'=>$code];
            }
        }
        $this->sql("UPDATE workspace_events SET status='delivered',receipt=?,attempts=?,retry_at=NULL,failure_code=NULL WHERE id=?",
            [$receipt,$attempt,$id]);
        $this->audit($link,$actor,$state==='recover'?'ticket_recovered':'ticket_opened',$id);
        return ['status'=>'delivered','receipt'=>$receipt];
    }
}
