<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/** Receiver-only step after host review. The approved local details commit before any guest call. */
trait HallSessionReview
{
    private function hallWindow(array $p): array
    {
        $facts=$this->requestProjection($p,'review');
        PolicyFailure::check(hash('sha256',MiningContract::canonical($facts))===$p['evidence'],'stale_preview',409);
        return HallSession::window($facts,$p['zone']);
    }

    private function hallSession(array $link,array $p,array $request,string $actor,string $op,array $in): array
    {
        $av=isset($p['avSessions']);
        $type=$av?'av':'hall';
        PolicyFailure::check($av
            ? in_array($p['recipe'],AvSession::ROUTES,true) && $p['avSessions']===AvSession::FIELDS
            : in_array($p['recipe'],HallSession::ROUTES,true) && $p['hallSessions']===HallSession::FIELDS);
        PolicyFailure::check($request['approver']===$actor
            && $request['actor']===$actor && $request['resource_id']===$p['map']['source']['id']
            && $request['kind']==='request.'.$p['recipe'] && $request['business_id']===$link['business_id']
            && $request['origin_id']===$link['source_id'] && $request['destination_id']===$link['destination_id']
            && (int)$request['contract_version']===MiningContract::VERSION);
        // RequestInbox has already checked read, review, owner and the current request digest.
        $this->authorise($link,$actor,'accept');
        $this->authorise($link,$actor,$type.'_book');
        if ($op!=='inspect') {
            $keys=['operation','link','revision','confirm'];
            if ($op==='prepare_'.$type) $keys=array_merge($keys,$av?['title','organiser_name','attendee_count','conferencing_platform']:['groupCode','title']);
            PolicyFailure::check(!array_diff(array_keys($in),$keys),'invalid_field',422);
        }
        $adapter=$av?new AvSession($this->native):new HallSession($this->native);
        $kind=$type.'.session';
        $id=self::eventKey($link,$request['resource_id'],$kind);
        $event=$this->one('SELECT * FROM workspace_events WHERE id=? FOR UPDATE',[$id]);
        $token=self::reviewToken($id,$p['revision'],$request['payload_json']);
        $app=$link['destination_id'];
        if (!$event) {
            PolicyFailure::check(in_array($op,['inspect','prepare_'.$type],true),'stale_preview',409);
            $window=$this->hallWindow($p);
            if ($op==='inspect') return ['status'=>'ready','token'=>$token]+$window;
            PolicyFailure::check(($in['confirm']??null)===$token,'stale_preview',409);
            $local=$adapter instanceof AvSession?$adapter->draft($p,$id,$window,$in):$adapter->draft($p,$id,$window,self::input($in,'groupCode',40),self::input($in,'title',160));
            PolicyFailure::check($adapter->receipt($app,$id,$local['body'])===null,'receipt_conflict',409);
            $payload=MiningContract::canonical(['approval'=>$token]+$local);
            $this->sql("INSERT INTO workspace_events(id,business_id,link_id,origin_id,destination_id,resource_id,kind,
                resource_version,contract_version,mapping_revision,actor,approver,occurred_at,correlation_id,causation_id,payload_json,status)
                VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'accepted')",[$id,$link['business_id'],$link['id'],$link['source_id'],
                $app,$request['resource_id'],$kind,$request['resource_version'],MiningContract::VERSION,$p['revision'],
                $actor,$actor,time(),$request['id'],$request['id'],$payload]);
            $this->audit($link,$actor,$type.'_prepared',$id);
            return ['status'=>'accepted'];
        }
        $draft=json_decode($event['payload_json'],true,8,JSON_THROW_ON_ERROR);
        $body=$draft['body']??[];
        PolicyFailure::check($event['link_id']===$link['id'] && $event['actor']===$actor && $event['approver']===$actor
            && $event['origin_id']===$link['source_id'] && $event['destination_id']===$app
            && $event['kind']===$kind && $event['business_id']===$link['business_id']
            && (int)$event['mapping_revision']===$p['revision'] && $event['resource_id']===$request['resource_id']
            && (int)$event['resource_version']===(int)$request['resource_version']
            && (int)$event['contract_version']===MiningContract::VERSION && $event['causation_id']===$request['id']
            && $event['correlation_id']===$request['id'] && ($draft['approval']??null)===$token
            && ($body[$av?'room_id':'space_id']??null)===$p['map']['destination']['id'] && ($body[$av?'event_code':'session_code']??null)===HallSession::code($id)
            && in_array($event['status'],['accepted','delivered'],true),'receipt_conflict',409);
        $proof=self::reviewToken($id,$p['revision'],$event['payload_json']);
        if ($op==='prepare_'.$type) {
            PolicyFailure::check(($in['confirm']??null)===$token,'stale_preview',409);
            if ($av) {
                foreach (AvSession::local($in) as $key=>$value) {
                    PolicyFailure::check(($body[$key]??null)===$value,'stale_preview',409);
                }
            } else {
                PolicyFailure::check(($in['groupCode']??null)===$draft['groupCode']
                    && ($in['title']??null)===$body['title'],'stale_preview',409);
            }
            return ['status'=>$event['status']];
        }
        if ($op!=='inspect') PolicyFailure::check(($in['confirm']??null)===$proof,'stale_preview',409);

        // Snapshot the persisted native receipt first. A successful session now overlaps the requested window.
        $receipt=$adapter->receipt($app,$id,$body);
        if ($adapter instanceof AvSession && $receipt!==null) $adapter->verifyChecks($app,$receipt,$draft);
        $sent=$event['status']==='delivered';
        PolicyFailure::check($sent ? $receipt!==null && $receipt===$event['receipt'] : $event['receipt']===null,'receipt_conflict',409);
        $check=function() use ($adapter,$p,$id,$draft,$body,$token) {
            $fresh=$adapter instanceof AvSession?$adapter->draft($p,$id,$this->hallWindow($p),$body)
                :$adapter->draft($p,$id,$this->hallWindow($p),$draft['groupCode'],$body['title']);
            PolicyFailure::check(MiningContract::canonical(['approval'=>$token]+$fresh)===MiningContract::canonical($draft),
                'stale_preview',409);
        };
        if ($op==='inspect') {
            if ($receipt===null) $check();
            if ($av) return ['status'=>$sent?'delivered':($receipt?'recover':'accepted'),'token'=>$proof,
                'checks'=>$draft['checks']]+array_intersect_key($body,array_flip(['title','event_code','event_date','start_time',
                    'end_time','prep_check_time','organiser_name','conferencing_platform','attendee_count']));
            return ['status'=>$sent?'delivered':($receipt?'recover':'accepted'),'token'=>$proof,
                'groupCode'=>$draft['groupCode'],'booking'=>$receipt]+array_intersect_key($body,
                    array_flip(['title','session_code','session_date','start_time','end_time']));
        }
        if (!$sent) {
            $recover=$receipt!==null;
            if (!$recover) {
                PolicyFailure::check($op==='book_'.$type,'receipt_conflict',409);
                $receipt=$this->native->withDatabase($link['source_id'],static function(PDO $db) use ($check,$adapter,$p,$id,$body) {
                    // Keep source cancellations out between the final reviewed projection and destination command.
                    $db->exec('BEGIN IMMEDIATE');
                    try {
                        $check();
                        ConnectionScope::expires($p['expiresAt']);
                        return $adapter->create($p['destination'],$id,$body);
                    } finally { $db->exec('ROLLBACK'); }
                },requirePrimary:true);
            }
            if ($adapter instanceof AvSession) $adapter->verifyChecks($app,$receipt,$draft);
            $this->sql("UPDATE workspace_events SET receipt=?,status='delivered',attempts=attempts+1 WHERE id=?",[$receipt,$id]);
            $this->audit($link,$actor,$type.($recover?'_recovered':'_booked'),$id);
        }
        return ['status'=>'delivered','receipt'=>$receipt];
    }
}
