<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/** The owner's review inbox shares the exact eligibility queries with the paired reader. */
trait MediaPicker
{
    // Root key, local display code, related key (when required), receiver key and display code.
    private const PICKERS=[
        'C214'=>['r.id','r.recital_code','p.id','id','production_code'],
        'C241'=>['s.id',"s.show_code||' / '||b.broadcast_date||' '||b.start_time",'b.id','id','show_code'],
        'C252'=>['t.id','t.ticket_code',null,'id','sku'],
        'C255'=>['g.id',"e.episode_code||' / '||g.sort_order||' / '||e.record_date",null,'id','room_code'],
        'C262'=>['d.id',"d.manifest_code||' / '||m.mix_code",'m.id','e.id','e.episode_code'],
        'C419'=>['a.id','a.appearance_code',null,'id','production_code'],
        'C424'=>['e.id','e.edit_code',null,'id','project_code'],
        'C429'=>['h.id','h.chapter_code','d.id','id','pair_code'],
        'C243'=>['a.id','a.allocation_code',null,'s.id','s.service_code'],
        'C244'=>['s.id','s.show_code',null,'id','production_code'],
        'C247'=>['b.id',"b.booking_code||' / '||p.prop_code",'a.id','CAST(id AS TEXT)','code'],
        'C248'=>['q.id','q.item_code',null,'CAST(id AS TEXT)','sku'],
        'C254'=>['t.id',"t.task_code||' / '||m.marker_code||' / '||t.due_date",'m.id','l.id','l.line_code'],
        'C256'=>['d.id',"d.deliverable_code||' / '||b.due_date",null,'id','site_code'],
        'C257'=>['b.id','b.brief_code',null,'id','project_code'],
        'C258'=>['p.id',"p.placement_code||' / '||w.work_code",'w.id','id','profile_code'],
        'C261'=>['a.id',"a.artwork_code||' / '||o.artwork_due_date",null,'j.id','j.job_code'],
        'C344'=>['d.id',"d.design_code||' / '||r.revision_number",'r.id','j.id','j.job_code'],
        'C421'=>['a.id',"a.approval_code||' / '||p.proof_code",'p.id','j.id','j.job_code'],
        'C428'=>['p.id',"p.pickup_code||' / '||p.due_date",null,'id','room_code'],
    ];

    public static function choices(PDO $db,string $id,bool $source,string $key,bool $exact=false): array
    {
        PolicyFailure::check(isset(self::PICKERS[$id]),'unknown_contract',422);
        [$root,$label,$related,$target,$targetLabel]=self::PICKERS[$id];
        $sql=$source?self::sourceSql($id):self::receiverSql($id);
        $pk=$source?$root:$target;
        $code=$source?$label:$targetLabel;
        $rel=$source && $related!==null?$related:null;
        // Replace just the fixed primary-key predicate. Keep every join, proof and status guard.
        $predicate="WHERE $pk=? AND ".($rel===null?'':"$rel=? AND ");
        $sql=str_replace($predicate,'WHERE ',$sql,$changed);
        PolicyFailure::check($changed===1 && !str_contains($sql,'?') && str_starts_with($sql,'SELECT '),'unknown_contract',422);
        $select="CAST($pk AS TEXT) pick_id,$code pick_code,".($rel===null?'':"$rel related,");
        $query='SELECT '.$select.substr($sql,7);
        $cursor=$exact?'pick_id=?':'pick_id>? ORDER BY pick_id LIMIT 51';
        // One owner choice must resolve to exactly one eligible line. Ambiguous markers,
        // allocations or duplicate approvals cannot be silently resolved by row ordering.
        $stmt=$db->prepare("SELECT * FROM (SELECT q.*,COUNT(*) OVER(PARTITION BY pick_id) matches FROM ($query) q)
            WHERE matches=1 AND $cursor");
        $stmt->execute([$key]);
        $rows=[];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            PolicyFailure::check(is_string($r['pick_id']) && $r['pick_id']!=='' && strlen($r['pick_id'])<=100
                && is_string($r['pick_code']) && trim($r['pick_code'])!=='' && strlen($r['pick_code'])<=120
                && is_int($r['version']) && $r['version']>0,'invalid_record',409);
            $pick=['id'=>$r['pick_id'],'version'=>$r['version'],'code'=>$r['pick_code']];
            if ($exact) {
                // The signed host map commits to evidence, not its original values.
                $pick['proof']=hash_hmac('sha256',MiningContract::canonical([$id,$source,$r]),MiningContract::epoch());
                if ($rel!==null) $pick['related']=$r['related'];
            } else {
                $pick['label']=$r['pick_code'];
            }
            $rows[]=$pick;
        }
        return $rows;
    }

    /** Host-only follow-up in one business. This does not approve a release or call a guest action. */
    public function ownerReview(array $p,string $operation,array $c,array $selected): array
    {
        $id=$p['recipe'];
        PolicyFailure::check(isset(self::PICKERS[$id]) && in_array($operation,['propose','review'],true)
            && ($c['hostBindings']??null) instanceof RequestBindings && ($c['local_review_only']??null)===true
            && ($c['actor']??null)===($p['actor']??null) && ($c['reviewer']??null)===$p['actor']
            && ($c['release_actor']??null)===$p['actor'] && ($p['confirmedSite']??null)===$c['source_site']
            && ($p['revision']??null)===($c['grant_revision']??null) && is_int($p['revision']) && $p['revision']>0
            && is_int($p['expiresAt']??null) && $p['expiresAt']===$c['expires_at'] && ($p['zone']??null)===$c['zone']);
        $entry=$this->verifyContext($id,$operation,$c,$selected,self::OMIT[$id]??[]);
        PolicyFailure::check([$entry['source'],$entry['destination'],$entry['mode'],$entry['policies']]
            ===[self::PAIRS[$id][0],self::PAIRS[$id][1],'Propose',['standard']]);
        $a=$p['map']['source'];
        $b=$p['map']['destination'];
        PolicyFailure::check($a['id']===$c['record'] && $a['version']===$c['version'],'stale_record',409);
        $binding=['record'=>$a['id'],'target'=>$b['id'],'revision'=>$p['revision'],'related'=>$a['related']??null];
        $load=static function(PDO $db,bool $source,array $map) use ($id,$binding): array {
            $rows=self::choices($db,$id,$source,$map['id'],true);
            PolicyFailure::check($rows===[$map],'mapping_changed',409);
            return $source?self::source($db,$id,$binding):self::receiver($db,$id,$binding);
        };
        $target=$this->snapshot($c['destination_install'],static fn(PDO $db)=>$load($db,false,$b));
        $source=$this->snapshot($c['source_install'],static fn(PDO $db)=>$load($db,true,$a));
        if (isset($source['deadline'])) {
            $stamp=$p['scheduledFor']??null;
            PolicyFailure::check(is_string($stamp) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d$/D',$stamp)===1,'schedule_required',422);
            [$binding['approved_date'],$binding['approved_clock']]=explode('T',$stamp);
            $binding['clock_decision']=$stamp;
        }
        if ($id==='C258') $binding['unit']='mm'; // width_mm and height_mm in the source
        $c['reference_key']=MiningContract::epoch();
        foreach (array_intersect_key($target,array_flip($selected)) as $key=>$value) {
            $c['local'][$key]=['authority'=>$c['destination_install'],'revision'=>$target['version'],'value'=>$value];
            $c['local_revisions'][$key]=$target['version'];
        }
        $facts=self::projection($entry,$operation,$c,$selected,$binding,$source,$target)['fields'];
        if ($operation==='review' || isset($p['evidence'])) {
            PolicyFailure::check(($p['evidence']??null)===hash('sha256',MiningContract::canonical($facts)),'stale_preview',409);
        }
        return $facts;
    }
}
