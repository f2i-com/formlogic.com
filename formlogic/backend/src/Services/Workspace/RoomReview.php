<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

/** C089 is a manual inbox. No support meeting, charge, calendar action or room reservation is applied. */
trait RoomReview
{
    private function roomReview(string $app,string $actor,string $op,array $link,array $policy,array $input): array
    {
        PolicyFailure::check($link['recipe']==='C089' && $actor===$link['approved_by']
            && in_array($op,['inspect','propose','acknowledge','decline'],true));
        $sending=$app===$link['source_id'];
        $record=$policy['map']['source'];
        $kind='av.check_requested';
        $key=self::eventKey($link,$record['id'],$kind);
        $event=$this->one('SELECT * FROM workspace_events WHERE id=? FOR UPDATE',[$key]);
        $grant=match ($op) {
            'propose'=>'propose','decline'=>'reject','acknowledge'=>'accept',default=>'review',
        };
        $fresh=$this->authorise($link,$actor,$grant);
        $reason=$op==='decline'?self::input($input,'reason'):null;
        $source=$this->adapter->cardRecord($link['source_id'],$link['recipe'],$record);
        $card=RouteCards::project($link,$fresh,$source,$actor,$grant,$reason);
        $payload=MiningContract::canonical($card['references'][0]);
        $current=$event && $event['link_id']===$link['id'] && (int)$event['mapping_revision']===$policy['revision']
            && (int)$event['resource_version']===$record['version'] && $event['payload_json']===$payload;
        PolicyFailure::check(!$event || $current || $event['status']==='held','stale_record',409);
        $state=$current?$event['status']:'unsent';
        $commands=MiningContract::flags()['events'] && $link['status']==='commands';
        if ($op==='inspect') {
            return ['state'=>['avStatus'=>$state,'avSide'=>$sending?'sender':'receiver',
                    'canRespond'=>$commands && !$sending && $state==='review','sourceRevision'=>$record['version']]
                    + ($sending || $current ? $card : []),
                'rows'=>[],'next'=>null,'events'=>[],'audit'=>[],'asOf'=>time(),'expiresAt'=>$policy['expiresAt']??null,
                'map'=>RouteCards::preview($policy['map']),'site'=>$policy['source']['site'],'owner'=>true,
                'canPropose'=>$commands && $sending && $state==='unsent','digest'=>$link['digest']];
        }
        PolicyFailure::check($commands,'events_disabled',403);
        PolicyFailure::check(($input['confirm']??null)===$link['digest'],'stale_preview',409);
        if ($op==='propose') {
            PolicyFailure::check($sending);
            if ($current) return ['status'=>$state];
            $args=[$key,$link['business_id'],$link['id'],$link['source_id'],$link['destination_id'],$record['id'],
                $kind,$record['version'],MiningContract::VERSION,$policy['revision'],$actor,time(),$key,$payload];
            if ($event) {
                // A paused link holds its unreviewed card. Its old projection is not reused after remapping.
                PolicyFailure::check($event['link_id']===$link['id'] && $event['status']==='held');
                $this->sql("UPDATE workspace_events SET resource_version=?,mapping_revision=?,actor=?,occurred_at=?,
                    payload_json=?,status='review',failure_code=NULL WHERE id=?",
                    [$record['version'],$policy['revision'],$actor,time(),$payload,$key]);
            } else {
                $this->sql("INSERT INTO workspace_events(id,business_id,link_id,origin_id,destination_id,resource_id,kind,
                    resource_version,contract_version,mapping_revision,actor,occurred_at,correlation_id,payload_json,status)
                    VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,'review')",$args);
            }
            $this->audit($link,$actor,'av_requested',$key);
            return ['status'=>'review'];
        }
        PolicyFailure::check(!$sending && $current && $state==='review','stale_record',409);
        $next=$op==='decline'?'rejected':'reviewed';
        $this->sql('UPDATE workspace_events SET status=?,approver=?,failure_code=? WHERE id=?',[$next,$actor,$reason,$key]);
        $this->audit($link,$actor,'av_'.$next,$key);
        return ['status'=>$next];
    }
}
