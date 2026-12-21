<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use FormLogic\Services\NativeAppService;
use PDO;

/**
 * C435 qualifies one validation column at one import mapping. The signed-off import
 * and passed scenario are prerequisites. Only the owner's confirmed workspace link
 * records the separate approval, by revision, evidence code and snapshot digest.
 */
final class ValidationApproval
{
    private const FIELDS=['scenario_ref','schema_ref','revision_ref'];

    public static function query(bool $source): string
    {
        if ($source) return "SELECT s.id,s.version,b.id buildId,b.version buildVersion,r.id runId,r.version runVersion,
            o.id outcomeId,o.version outcomeVersion,d.id decisionId,d.version decisionVersion,
            s.scenario_code||' v'||s.version||' / '||b.build_code||' / '||d.decision_code code
            FROM scenarios s JOIN runs r ON r.scenario_id=s.id
            JOIN builds b ON b.id=r.build_id AND b.build_seq=r.build_seq_snapshot
            JOIN outcomes o ON o.id=r.latest_outcome_id AND o.run_id=r.id AND o.scenario_id=s.id
                AND o.build_id=b.id AND o.executed_build_id=b.id
            JOIN decisions d ON d.build_id=b.id
            WHERE s.status='active' AND b.status='approved' AND r.status='passed' AND r.passed_on_build_id=b.id
            AND r.latest_outcome_build_id=b.id AND o.status='recorded' AND o.result='passed'
            AND d.status='issued' AND d.decision='approved' AND d.unresolved_exceptions_count=0
            AND d.pending_retests_count=0 AND d.failed_runs_count=0 AND d.waived_runs_count=0
            AND d.decided_at<>'' AND length(d.decision_manifest_sha256)=64
            AND d.decision_manifest_sha256 NOT GLOB '*[^A-Fa-f0-9]*'
            AND s.updated_at<=d.decided_at
            AND NOT EXISTS (SELECT 1 FROM decisions x WHERE x.build_id=b.id AND x.status='issued'
                AND x.is_demo=0 AND x.id<>d.id)
            AND s.is_internal=0 AND r.is_internal=0 AND o.is_internal=0
            AND s.is_demo=0 AND b.is_demo=0 AND r.is_demo=0 AND o.is_demo=0 AND d.is_demo=0
            AND NOT EXISTS (SELECT 1 FROM runs n JOIN builds j ON j.id=n.build_id
                WHERE n.scenario_id=s.id AND n.is_demo=0 AND j.is_demo=0 AND j.status NOT IN ('cancelled','archived')
                AND n.status<>'archived' AND (j.build_seq>b.build_seq OR (j.build_seq=b.build_seq AND n.id<>r.id)))";
        return "SELECT m.id,m.version,i.id importId,i.version importVersion,c.id columnId,c.version columnVersion,
            i.import_code||' / '||m.mapping_code||' / '||c.column_code||' v'||c.version||' / '||c.data_type code
            FROM mappings m JOIN imports i ON i.id=m.import_id
            JOIN columns c ON c.id=m.target_column_id AND c.column_key=m.target_column_key COLLATE BINARY
            WHERE m.status='active' AND m.is_ignored=0 AND c.status='active' AND i.status='approved'
            AND i.reconciliation_balanced=1 AND i.unresolved_row_count=0 AND trim(i.signoff_ref)<>''
            AND trim(c.validation_rule)<>''
            AND i.is_internal=0 AND i.is_demo=0 AND m.is_demo=0 AND c.is_demo=0
            AND NOT EXISTS (SELECT 1 FROM mappings n WHERE n.import_id=i.id AND n.target_column_id=c.id
                AND n.id<>m.id AND n.status='active' AND n.is_ignored=0 AND n.is_demo=0)";
    }

    private static function snapshot(NativeAppService $native,string $app,bool $source,array $row,string $key): string
    {
        return $native->withDatabase($app,static function(PDO $db) use ($source,$row,$key) {
            $db->exec('PRAGMA query_only=ON');
            $db->beginTransaction();
            try {
                $q=$db->prepare('SELECT * FROM ('.self::query($source).') q WHERE q.id=? LIMIT 2');
                $q->execute([$row['id']]);
                $matches=$q->fetchAll(PDO::FETCH_ASSOC);
                PolicyFailure::check(count($matches)===1 && MiningContract::canonical($matches[0])===MiningContract::canonical($row),
                    'stale_mapping',409);
                // Bind mutable inputs even when an imported file was altered without incrementing its version.
                $q=$db->prepare($source
                    ? "SELECT s.preconditions,s.test_steps,s.expected_result,s.acceptance_criteria_ref,d.decision_manifest_sha256
                        FROM scenarios s CROSS JOIN decisions d WHERE s.id=? AND d.id=?"
                    : "SELECT c.column_key,c.data_type,c.is_required,c.is_matching_key,c.default_transform,c.validation_rule,
                            m.source_column,m.transform_rule,m.fallback_value,i.signoff_ref
                        FROM mappings m JOIN columns c ON c.id=m.target_column_id JOIN imports i ON i.id=m.import_id
                        WHERE m.id=? AND c.id=?");
                $q->execute([$row['id'],$source?$row['decisionId']:$row['columnId']]);
                $rules=$q->fetch(PDO::FETCH_ASSOC);
                PolicyFailure::check($rules!==false,'stale_mapping',409);
                return hash_hmac('sha256',MiningContract::canonical([$row,$rules]),$key);
            } finally {
                $db->rollBack();
            }
        },requirePrimary:true);
    }

    public static function read(NativeAppService $native,array $p,array $c,array $consent): array
    {
        $from=$p['map']['source'];
        $to=$p['map']['destination'];
        PolicyFailure::check($p['recipe']==='C435' && FactoryLookup::available() && $consent['approveSchema']===true
            && $p['selection']['fields']===self::FIELDS && $c['source_pack']==='FL-216' && $c['destination_pack']==='FL-217'
            && $p['confirmedSite']===$c['source_site'] && $p['confirmedSite']===$c['destination_site'],'schema_approval_required',422);
        PolicyFailure::check($consent['schemaRevision']===$to['columnVersion'],'schema_revision_mismatch',409);
        $key=$c['reference_key'];
        $source=self::snapshot($native,$c['source_install'],true,$from,$key);
        $target=self::snapshot($native,$c['destination_install'],false,$to,$key);
        $scope=['C435',$c['source_business'],$c['source_site'],$c['source_install'],$c['destination_install'],$c['mapping_revision']];
        $token=static fn(string $field,array $value)=>hash_hmac('sha256',MiningContract::canonical([$scope,$field,$value]),$key);
        $approval=[$source,$target,$consent,$p['actor'],$p['expiresAt']];
        $values=[
            'scenario_ref'=>$token('scenario',[$from['id'],$from['version']]),
            'schema_ref'=>$token('schema',[$to['columnId'],$to['id']]),
            'revision_ref'=>$token('revision',$approval),
        ];
        $spec=array_fill_keys(self::FIELDS,['class'=>'document','origin'=>'source']);
        $contract=FieldContract::fromDesign(RouteCatalogue::entry('C435'),RouteCatalogue::types(),$spec,self::FIELDS);
        $view=RoutePolicy::project($contract,'lookup',$c,self::FIELDS,$values);
        $digest=$token('approval',[$approval,$view]);
        if (isset($c['expected_digest'])) PolicyFailure::check($digest===$c['expected_digest'],'stale_preview',409);
        return ['source'=>$view['source'],'digest'=>$digest,'sourceVersion'=>$c['version']];
    }
}
