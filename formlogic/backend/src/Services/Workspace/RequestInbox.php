<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

/** Scoped review, inside the host transaction. A receipt never executes a guest mutation. */
trait RequestInbox
{
    use HallSessionReview;
    private function requestKey(array $p): string
    {
        return self::eventKey(['business_id'=>$p['source']['business'],'source_id'=>$p['source']['app'],
            'destination_id'=>$p['destination']['app']],$p['reference'],'request.'.$p['recipe']);
    }

    private function requestProjection(array $p,string $op,?string $reason=null,?string &$receipt=null,?array $approval=null): array
    {
        $id=$p['recipe'];
        $plan=RequestCatalogue::plan($id);
        $a=$p['source'];
        $b=$p['destination'];
        $record=$p['map']['source'];
        $target=$p['map']['destination'];
        $fields=$p['selection']['fields'];
        PolicyFailure::check($p['expiresAt']!==null && in_array($p['zone'],\DateTimeZone::listIdentifiers(),true),
            'expiry_and_zone_required',422);
        $e=$this->one("SELECT status,mapping_revision FROM workspace_events WHERE id=? FOR UPDATE",[$this->requestKey($p)]);
        PolicyFailure::check(!$e || $e['status']==='held' || (int)$e['mapping_revision']===$p['revision'],'already_reviewed',409);
        $read=$op==='propose'?'propose':'review';
        $c=['route'=>$id,'actor'=>$p['actor'],'source_install'=>$a['app'],'destination_install'=>$b['app'],
            'source_project'=>$a['project'],'destination_project'=>$b['project'],'source_pack'=>$plan['source'],
            'destination_pack'=>$plan['destination'],'source_business'=>$a['business'],'destination_business'=>$b['business'],
            'source_site'=>$a['site'],'destination_site'=>$b['site'],'grant_revision'=>$p['revision'],
            'read'=>true,'write'=>true,'active'=>true,'owners_approved'=>true,'grants_current'=>true,'versions_current'=>true,
            'authority_verified'=>true,'mapping_verified'=>true,'source_current'=>true,'duplicates_checked'=>true,
            'permitted_fields'=>$fields,'grants'=>array_values(array_unique([$op,$read])),'reason'=>$reason,
            'purpose'=>'review-'.$id,'release_confirmed'=>true,'expires_at'=>$p['expiresAt'],
            'record'=>$record['id'],'version'=>$record['version'],'release_record'=>$record['id'],'release_version'=>$record['version'],
            'mapped_record'=>$record['id'],'mapped_version'=>$record['version'],'zone'=>$p['zone'],'destination_zone'=>$p['zone'],
            'codes'=>['priority_code'=>['low','normal','high','urgent']],
            'approved_codes'=>['exception_code'=>['missing','damaged_in_transit','short_shipped','wrong_variant_sensor'],
                'fault_code'=>['damaged']],'unit'=>'panel','hostBindings'=>new RequestBindings()];
        $c['grants']=array_merge($c['grants'],self::extraScopes($id));
        if ($plan['reader']==='SourcingInbox') return (new SourcingInbox($this->native))->project($p,$c,$op,$read,$receipt);
        if ($plan['reader']==='ReleaseInbox') return (new ReleaseInbox($this->native))->project($p,$c,$op,$read);
        if ($plan['reader']==='MediaInbox') return (new MediaInbox($this->native))->project($p,$c,$op,$read,$receipt);
        if ($plan['reader']==='RosterInbox') return (new RosterInbox($this->native))->project($p,$c,$op,$read);
        if ($plan['reader']==='FinanceInbox') {
            $c['originator']=$p['actor'];
            $c['finance_reviewer']=$p['reviewerId'];
            if ($op==='review') {
                PolicyFailure::check($approval!==null && $approval['by']===$p['reviewerId'],'finance_approval_required',409);
                $c['actor']=$approval['by'];
                $c['manual_finance_approval']=true;
                $c['approval']=$approval;
            }
            return (new FinanceInbox($this->native))->project($p,$c,$op);
        }
        if (in_array($plan['reader'],['AssetInbox','ServiceInbox','SupplementalInbox'],true)) {
            $owner=function(string $app,string $actor): bool {
                $row=$this->app($app,$actor);
                return $row['owner_id']===$actor && in_array($row['status'],['draft','published'],true);
            };
            $reader=match($plan['reader']) {
                'AssetInbox'=>new AssetInbox($this->native,$owner),
                'ServiceInbox'=>new ServiceInbox($this->native,$owner),
                'SupplementalInbox'=>new SupplementalInbox($this->native,$owner),
            };
            return $reader->project($p,$c,$op,$read);
        }
        if (isset(PrivateSupportInbox::PLANS[$id])) $c=PrivateSupportInbox::context($p,$c);
        if ($plan['reader']==='MembershipInbox') return MembershipInbox::project($this->native,$p,$c,$op,$read);
        if ($plan['reader']==='VacancyInbox') return (new VacancyInbox($this->native))->project($p,$c,$op,$read);
        if ($plan['reader']==='HandoffInbox') return (new HandoffInbox($this->native))->project($p,$c,$op,$read);
        if ($plan['reader']==='SupplyInbox') $c=SupplyInbox::context($p,$c);
        if (HireInbox::supports($id)) $c=HireInbox::context($p,$c);
        if ($id==='X002') return PickupReview::project($this->native,$p,$c,$op);
        if ($key=$plan['local']) {
            $c['local'][$key]=['authority'=>$b['app'],'revision'=>$target['version'],'value'=>$target['id']];
            $c['local_revisions'][$key]=$target['version'];
        }
        if (in_array($id,['C175','C346'],true)) $c=MaterialMapping::resolve($this->native,$p,$c);
        if ($plan['reader']==='ServiceProposalReader') {
            $c['mapped_subject']=$record['subject'];
            if ($id==='C099') $c['quantity_is_passengers']=$p['materialMatch']??false;
            if ($id==='C314') {
                PolicyFailure::check(($p['materialMatch']??false)===true,'missing_mapping',409);
                $c['mapped_product']=$record['product'];
                $c['local']['room_ref']=['authority'=>$b['app'],'revision'=>$target['roomVersion'],'value'=>$target['room']];
                $c['local']['product_ref']=$c['local']['furnishing'];
                $c['local_revisions']['room_ref']=$target['roomVersion'];
                $c['local_revisions']['product_ref']=$target['version'];
            }
        }
        if ($plan['reader']==='ChecklistReader') {
            $c['mapped_subject']=$record['subject'];
            $c['published_version']=$target['publication'];
            $c['published_revision']=$target['publicationVersion'];
            if (isset($p['scheduledFor'])) {
                [$day,$time]=explode('T',$p['scheduledFor']);
                $c['approved_schedule']=['record'=>$record['id'],'version'=>$record['version'],'source'=>$a['app'],
                    'day'=>$day,'time'=>$time,'zone'=>$p['zone'],'confirmed'=>true];
            }
            if (isset($p['priority'])) {
                $c['local']['priority_code']=['authority'=>$b['app'],'revision'=>$p['revision'],'value'=>$p['priority']];
                $c['local_revisions']['priority_code']=$p['revision'];
            }
        }
        if ($plan['reader']==='RenewalReader') $c=ServiceReminder::context($p,$c);
        RoutePolicy::authorizeRead(RouteCatalogue::entry($id),$op,$c,$fields);
        $c+=['reviewer'=>$p['actor'],'release_actor'=>$p['actor'],'local_review_only'=>true];
        if ($plan['reader']==='SupplyInbox') return (new SupplyInbox($this->native))->project($p,$c,$read,$receipt);
        if ($plan['reader']==='SlotInbox') return (new SlotInbox($this->native))->project($p,$c,$read);
        if ($plan['reader']==='DutyReview') return (new DutyReview($this->native))->project($p,$c,$read);
        if ($plan['reader']==='OperationsReview') return (new OperationsReview($this->native))->ownerReview($p,$read,$c,$fields);
        if ($plan['reader']==='MediaReader') return (new MediaReader($this->native))->ownerReview($p,$read,$c,$fields);
        $reader=match($plan['reader']) {
            'ServiceProposalReader'=>new ServiceProposalReader($this->native),
            'SupportReader'=>new SupportReader($this->native,function(string $app,string $owner):bool {
                $row=$this->app($app,$owner);
                return $row['owner_id']===$owner && in_array($row['status'],['draft','published'],true);
            }),
            'RenewalReader'=>new RenewalReader($this->native),
            'DispatchReader'=>new DispatchReader($this->native),
            'ChecklistReader'=>new ChecklistReader($this->native),
            'RequestEvidence'=>new RequestEvidence($this->native),
            'FieldServiceEvidence'=>new FieldServiceEvidence($this->native),
            'SessionEvidence'=>new SessionEvidence($this->native),
            'MaterialsEvidence'=>new MaterialsEvidence($this->native),
            default=>throw new PolicyFailure('unknown_contract',422),
        };
        $facts=$reader->read($id,$read,$c,$fields);
        if ($plan['reader']==='RenewalReader') ServiceReminder::due($p,$facts);
        PolicyFailure::check($facts!==[],'missing_mapping',409);
        if (in_array($plan['reader'],['ChecklistReader','RenewalReader','ServiceProposalReader'],true)) {
            // Source guest keys remain local. Do not disclose an unscoped unit, site or room identifier.
            $bound=(new RequestBindings())->bind($c,$facts);
            foreach ($bound['alias_bindings']??[] as $key=>$binding) $facts[$key]=$binding['value'];
        }
        return $facts;
    }

    private function requestInbox(string $app,string $actor,string $op,array $link,array $p,array $in): array
    {
        $booking=in_array($op,['prepare_hall','book_hall','recover_hall','prepare_av','book_av','recover_av'],true);
        $sending=$app===$link['source_id'];
        $owner=$actor===$link['approved_by'];
        $independent=isset($p['reviewerId']);
        $finance=FinanceInbox::supports($p['recipe']);
        $reviewer=$independent && $actor===$p['reviewerId'];
        PolicyFailure::check(($owner || ($reviewer && !$sending)) && ($booking || in_array($op,['inspect','propose','acknowledge','decline'],true)));
        if ($independent) {
            PolicyFailure::check(!$booking && ($op==='inspect' || ($op==='propose' ? $owner && $sending : $reviewer && !$sending)));
        }
        $grant=match($op) {
            'propose'=>'propose','acknowledge'=>'accept','decline'=>'reject',default=>($sending || ($independent && $owner))?'propose':'review',
        };
        $this->authorise($link,$actor,$grant);
        foreach (self::extraScopes($p['recipe']) as $scope) $this->authorise($link,$actor,$scope);
        if (HandoffInbox::supports($p['recipe'])) {
            $this->authorise($link,$actor,'private');
            $this->authorise($link,$actor,'handoff');
        }
        if (isset(PrivateSupportInbox::PLANS[$p['recipe']]) || isset(MembershipInbox::PLANS[$p['recipe']])) $this->authorise($link,$actor,'private');
        if (VacancyInbox::supports($p['recipe'])) {
            $this->authorise($link,$actor,'private');
            $this->authorise($link,$actor,'vacancy');
        }
        if (isset(SupplyInbox::PLANS[$p['recipe']])) $this->authorise($link,$actor,'ledger');
        if (HireInbox::supports($p['recipe'])) $this->authorise($link,$actor,$p['recipe']==='C002'?'ledger':'handoff');
        if (in_array($grant,['accept','reject'],true)) $this->authorise($link,$actor,'review');
        $id=$this->requestKey($p);
        $e=$this->one('SELECT * FROM workspace_events WHERE id=? FOR UPDATE',[$id]);
        $rec=$p['map']['source'];
        $payload=MiningContract::canonical(['digest'=>$p['evidence'],'grant'=>$link['digest']]);
        $current=$e && $e['link_id']===$link['id'] && (int)$e['mapping_revision']===$p['revision']
            && (int)$e['resource_version']===$rec['version'] && $e['payload_json']===$payload;
        PolicyFailure::check(!$e || $current || ($e['status']==='held' && $e['link_id']===$link['id']),'stale_record',409);
        $state=$current?$e['status']:'unsent';
        if ($independent && $current) {
            PolicyFailure::check($e['actor']===$p['actor'] && ($state==='review' ? $e['approver']===null : $e['approver']===$p['reviewerId']),
                'decision_changed',409);
        }
        $commands=MiningContract::flags()['events'] && $link['status']==='commands';
        $mayRespond=!$sending && $state==='review' && (!$independent || $reviewer);
        $token=self::reviewToken($id,$p['revision'],$payload);
        $av=isset($p['avSessions']);
        $hall=($av || isset($p['hallSessions'])) && $state==='reviewed';
        if ($booking) {
            PolicyFailure::check(!$sending && $hall && $av===str_ends_with($op,'_av'));
            PolicyFailure::check($commands,'events_disabled',403);
            return $this->hallSession($link,$p,$e,$actor,$op,$in);
        }
        $reason=$grant==='reject'?self::input($in,'reason'):null;
        if ($op!=='inspect') {
            PolicyFailure::check($commands,'events_disabled',403);
            PolicyFailure::check($sending===($op==='propose'));
            PolicyFailure::check(($in['confirm']??null)===($sending?$link['digest']:$token),'stale_preview',409);
            PolicyFailure::check($sending || $current,'stale_record',409);
        }
        if ($independent && $reason!==null) {
            PolicyFailure::check(in_array($reason,['duplicate','stale','incorrect_mapping','ineligible','declined'],true),'reason_required',422);
        }
        if ($independent && $op==='acknowledge') {
            PolicyFailure::check(($in['manualApproval']??null)===true,$finance?'finance_approval_required':'manual_approval_required',409);
            PolicyFailure::check(in_array($state,['review','reviewed'],true),'already_reviewed',409);
        }
        $facts=[];
        // Once accepted, a hall booking may occupy the original space. Only the receiver
        // can verify the native receipt. A fresh projection is mandatory before writing.
        if (!$hall && ($sending || $current)) {
            if ($reviewer) {
                // Recheck the sender's live mandate as well as the member's before reading a proposal.
                foreach (array_merge(['propose'],self::extraScopes($p['recipe'])) as $scope) {
                    $this->authorise($link,$p['actor'],$scope);
                }
            }
            $facts=$this->requestProjection($p,$finance?'propose':$grant,$reason);
            PolicyFailure::check(hash('sha256',MiningContract::canonical($facts))===$p['evidence'],'stale_preview',409);
            if ($finance && $reviewer && ($op==='acknowledge' || ($op==='inspect' && $state==='reviewed'))) {
                // No approval data comes from the guest or from a client-provided identity.
                $receipt=null;
                $facts=$this->requestProjection($p,'review',null,$receipt,['digest'=>$facts['digest'],'by'=>$actor]);
            }
        }
        if ($op==='inspect') {
            $stateData=['requestStatus'=>$state,'sending'=>$sending,'canRespond'=>$commands && $mayRespond,
                'references'=>$facts?[$facts]:[],'sourceRevision'=>$rec['version'],'zone'=>$p['zone'],'localPriority'=>$p['priority']??null,
                'decisionToken'=>$mayRespond?$token:null,'reason'=>$current?$e['failure_code']:null];
            if ($independent) {
                $member=$this->reviewerRows($link['source_id'],$link['destination_id'],$p['actor'],$p['reviewerId']);
                $stateData+=['requiresReviewer'=>true,'reviewerLabel'=>self::reviewerLabel($member[0])];
                if ($owner || $current) {
                    $stateData['evidenceRef']=$p['evidenceRef'];
                    if ($finance) $stateData['financePeriod']=$p['financePeriod'];
                }
            }
            if (!$sending && isset(ServiceReminder::PLANS[$p['recipe']]) && $state==='reviewed') {
                $stateData['serviceDue']=ServiceReminder::due($p,$facts);
            }
            if (isset($p['hallSessions'])) $stateData['hallEnabled']=true;
            if ($av) $stateData['avEnabled']=true;
            if ($hall && !$sending) {
                $stateData[$av?'avSession':'hallSession']=$this->hallSession($link,$p,$e,$actor,$op,$in)+['canBook'=>$commands];
            }
            $map=['destination'=>['code'=>$p['map']['destination']['code']],
                'source'=>['code'=>$sending?$rec['code']:'Source request']];
            $audit=$this->sql('SELECT action,occurred_at,actor,trace_id FROM workspace_audit WHERE link_id=? AND revision=? ORDER BY occurred_at DESC LIMIT 20',
                [$link['id'],$p['revision']])->fetchAll(\PDO::FETCH_ASSOC);
            return ['state'=>$stateData,'rows'=>[],'next'=>null,'events'=>[],'audit'=>$audit,'asOf'=>time(),
                'expiresAt'=>$p['expiresAt'],'map'=>$map,'site'=>$p['source']['site'],'owner'=>$owner,
                'canPropose'=>$owner && $commands && $sending && $state==='unsent','digest'=>$owner?$link['digest']:null];
        }
        if ($sending) {
            if ($current) return ['status'=>$state];
            if ($e) {
                $this->sql("UPDATE workspace_events SET resource_version=?,mapping_revision=?,actor=?,occurred_at=?,
                    payload_json=?,status='review',failure_code=NULL,approver=NULL WHERE id=?",
                    [$rec['version'],$p['revision'],$actor,time(),$payload,$id]);
            } else {
                $this->sql("INSERT INTO workspace_events(id,business_id,link_id,origin_id,destination_id,resource_id,kind,
                    resource_version,contract_version,mapping_revision,actor,occurred_at,correlation_id,payload_json,status)
                    VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,'review')",[$id,$link['business_id'],$link['id'],$link['source_id'],
                    $link['destination_id'],$rec['id'],'request.'.$link['recipe'],$rec['version'],MiningContract::VERSION,
                    $p['revision'],$actor,time(),$id,$payload]);
            }
            $this->audit($link,$actor,'request_sent',$id);
            return ['status'=>'review'];
        }
        $next=$op==='decline'?'rejected':'reviewed';
        if ($state===$next && $reason===$e['failure_code']) return ['status'=>$next];
        PolicyFailure::check($state==='review','already_reviewed',409);
        $this->sql('UPDATE workspace_events SET status=?,approver=?,failure_code=? WHERE id=?',[$next,$actor,$reason,$id]);
        $this->audit($link,$actor,'request_'.$next,$id);
        return ['status'=>$next];
    }
}
