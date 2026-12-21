<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;
use PDO;

final class ShiftAssessment
{
    public static function candidate(): array
    {
        return json_decode((string)file_get_contents(dirname(__DIR__,3).'/resources/workspace/assessment.v1.json'),true,16,JSON_THROW_ON_ERROR);
    }

    public static function reviewed(array $manifest): bool
    {
        if (($manifest['id']??null)!=='fl-113-mining-component-rebuilds') return false;
        $pin=self::candidate();
        return $manifest['id']===$pin['slug'] && ($manifest['version']??null)===$pin['version']
            && ($manifest['databases'][0]['schemaVersion']??null)===$pin['schema']
            && ($manifest['backend']['runtime']??null)==='php' && ($manifest['backend']['entry']??null)==='backend/index.php'
            && !array_key_exists('workspace',$manifest);
    }

    public static function completion(): array
    {
        $spec = RouteCatalogue::entry('C157');
        PolicyFailure::check($spec['source']==='FL-113' && $spec['destination']==='FL-111'
            && $spec['mode']==='Propose' && $spec['policies']===['standard']);
        return ['source'=>'rebuild','destination'=>'shift','provides'=>'rebuilds','consumes'=>'actions',
            'key'=>'rebuild_ref','targetKey'=>'action_ref','fields'=>['request_ref','action_ref','rebuild_ref'],
            'targetFields'=>['action_ref'],'actions'=>['review_completion'],'events'=>['rebuild.completed'],
            'effect'=>'Review a completed rebuild against a previously reviewed request for this machine. The original action remains open. No safety clearance or plant release.'];
    }

    // A machine is eligible only through the last pre-rebuild fitment.
    private const JOBS="SELECT r.id,r.rebuild_ref AS label,m.machine_code AS code,r.version,m.id machine
        FROM rebuilds r JOIN fitments f ON f.component_id=r.component_id JOIN machines m ON m.id=f.machine_id
        WHERE r.status='completed' AND r.completed_at<>'' AND r.is_demo=0 AND m.is_demo=0 AND m.status='active'
        AND f.is_demo=0 AND f.status='removed' AND f.removed_at<>'' AND f.removed_at<=r.opened_at
        AND NOT EXISTS (SELECT 1 FROM fitments later WHERE later.component_id=r.component_id AND later.is_demo=0
            AND later.status<>'voided' AND later.fitted_at>f.fitted_at AND later.fitted_at<=r.opened_at)";
    private const ACTIONS="SELECT id,action_code AS label,equipment_tag AS code,version FROM actions WHERE is_demo=0
        AND equipment_tag<>'' AND status IN ('open','blocked','in_progress')";

    public static function choices(PDO $db,bool $source,string $id,bool $exact=false): array
    {
        $query=$source?self::JOBS:self::ACTIONS;
        if ($source && $db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='workspace_assessments'")->fetchColumn()) {
            // Only a linked workshop completion may provide a precise timestamp.
            $query="SELECT r.id,r.rebuild_ref AS label,m.machine_code AS code,r.version,m.id machine,z.recorded_at completion_at
                FROM workspace_assessments a JOIN rebuilds r ON r.id=a.rebuild_id AND r.component_id=a.component_id
                JOIN machines m ON m.id=a.machine_id JOIN workspace_rebuild_completions z ON z.rebuild_id=a.rebuild_id
                WHERE r.status='completed' AND r.is_demo=0 AND m.is_demo=0 AND m.status='active' AND r.opened_by='workspace-rebuild'
                    AND z.version=r.version AND z.completed_day=r.completed_at AND r.completed_at<>'' AND z.recorded_at<>''";
        }
        $stmt=$db->prepare("SELECT * FROM ($query) WHERE id".($exact?'=?':'>? ORDER BY id LIMIT 51'));
        $stmt->execute([$id]);
        $rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$exact) foreach ($rows as &$row) unset($row['completion_at']);
        return $rows;
    }

    public static function bind(PDO $db,bool $source,string $ref): array
    {
        $rows=self::choices($db,$source,$ref,true);
        PolicyFailure::check(count($rows)===1,'mapping_missing',409);
        return $rows[0];
    }

    /** Typed proposal or verified owner-approved action. The shift action is never changed. */
    public static function card(array $link,array $policy,array $doc,string $actor,?array $approved=null,?array $assessment=null): array
    {
        $route=match ($link['recipe']) {
            'rebuild'=>'C156','road'=>'C159','C157'=>'C157',
            default=>throw new PolicyFailure('unknown_contract',422),
        };
        $map=$policy['map'];
        $left=$policy['source'];
        $right=$policy['destination'];
        $values=match ($route) {
            'C156'=>['action_ref'=>$doc['id'],'asset_ref'=>$map['destination']['id'],'origin_shift_ref'=>$doc['origin_shift_id']],
            'C159'=>['action_ref'=>$doc['id'],'section_ref'=>$map['destination']['id'],'origin_shift_ref'=>$doc['origin_shift_id']],
            'C157'=>['request_ref'=>$policy['request'],'action_ref'=>$map['destination']['id'],'rebuild_ref'=>$doc['id']],
        };
        if ($route==='C157' && isset($policy['completionEvidence'])) {
            $values['completion_at']=['value'=>$map['source']['completion_at'],'zone'=>'UTC'];
        }
        if ($assessment!==null) {
            PolicyFailure::check($approved!==null && $route==='C156' && isset($policy['assessment']) && $actor===$policy['actor']);
            $values['component_ref']=$assessment['component'];
            if ($assessment['faultCode']!=='') $values['fault_code']=$assessment['faultCode'];
        }
        $selected=array_keys($values);
        $bindings=$input=$local=$revisions=[];
        foreach ($values as $name=>$value) {
            $destination=$name===match($route){'C156'=>'asset_ref','C159'=>'section_ref','C157'=>'action_ref'};
            $destination=$destination || in_array($name,['component_ref','fault_code'],true);
            $bindings[$name]=['origin'=>$destination?'local':'source','class'=>match($name) {
                'asset_ref','component_ref'=>'asset','fault_code'=>'status','completion_at'=>'instant',default=>'document'
            }];
            if ($name==='fault_code') $bindings[$name]['values']=[$value];
            if ($destination) {
                $revisions[$name]=$policy['revision'];
                $local[$name]=['value'=>$value,'revision'=>$policy['revision'],'authority'=>$right['installation']];
            } else $input[$name]=$value;
        }
        $design=RouteCatalogue::entry($route);
        PolicyFailure::check($design['mode']==='Propose' && $design['policies']===['standard']);
        $definition=FieldContract::fromDesign($design,RouteCatalogue::types(),$bindings,$selected);
        $ctx=['read'=>MiningContract::flags()['read'],'write'=>MiningContract::flags()['write'],
            'active'=>$link['status']==='commands','owners_approved'=>$policy['actor']===$link['approved_by'],
            'actor'=>$actor,'grants_current'=>true,'versions_current'=>true,'mapping_verified'=>true,
            'authority_verified'=>true,'source_current'=>true,'grants'=>['propose'],'permitted_fields'=>$selected,
            'source_business'=>$left['business'],'destination_business'=>$right['business'],'source_site'=>$left['site'],
            'destination_site'=>$right['site'],'source_install'=>$left['installation'],'destination_install'=>$right['installation'],
            'local_revisions'=>$revisions];
        if ($approved!==null) {
            PolicyFailure::check($assessment!==null
                ? $approved['kind']==='rebuild.requested' && $approved['id']===$assessment['event']
                : $route==='C159' && isset($policy['road']) && $approved['kind']==='road.requested');
            PolicyFailure::check($approved['approver']===$actor && $actor===$policy['actor']
                && $approved['resource_id']===$doc['id'] && (int)$approved['resource_version']===$doc['version']
                && $approved['link_id']===$link['id'] && (int)$approved['mapping_revision']===$policy['revision']
                && in_array($approved['status'],['queued','failed'],true));
            $ctx['grants']=['apply'];
            $ctx['events']=MiningContract::flags()['events'];
            $ctx['accepted']=$ctx['native_action_verified']=true;
        }
        if (isset($policy['expiresAt'])) $ctx['expires_at']=$policy['expiresAt'];
        $projection=RoutePolicy::project($definition,$approved===null?'propose':'apply',$ctx,$selected,$input,$local);
        return ['route'=>$route]+$projection;
    }
}
