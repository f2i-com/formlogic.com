<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use Closure;
use PDO;
use Throwable;

/**
 * Manual-release outbox for reviewed adapters. Only the authenticated host can
 * supply a resolver and source reader. Rebuild the context and lock the link,
 * membership and grants on every invocation, including crash recovery. Only a
 * digest is journalled. Fetch a fresh projection for display or execution.
 * No controller, SQL from guests, or inferred mappings.
 */
final class ReviewJournal
{
    public function __construct(private PDO $db) {}

    private function query(string $sql, array $parameters): \PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($parameters);
        return $statement;
    }

    private static function hash(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }

    /**
     * $resolve(op) supplies [compiled contract, host context, reader].
     * $reader() supplies [source, local] from the committed source revision.
     * $apply(effectKey, projection) must atomically persist a unique receipt
     * WITH the destination action and return that receipt on every replay.
     * A missing native command cannot be made writable by changing a policy.
     */
    public function run(string $id, string $op, Closure $resolve, ?string $preview = null,
                        ?Closure $apply = null): array
    {
        $extension = str_starts_with($id, 'X');
        $entry = $extension ? ExtensionReview::contract($id) : RouteCatalogue::entry($id);
        if ($extension) PolicyFailure::check($apply === null && in_array($op, ['propose','review','accept','reject'], true), 'review_only');
        PolicyFailure::check(in_array($op,['lookup','propose','review','accept','reject','export','apply'],true),
            'operation_not_permitted');
        $this->db->beginTransaction();
        try {
            [$contract, $c, $reader] = $resolve($op);
            if ($extension) {
                PolicyFailure::check($contract === $entry, 'invalid_contract');
                ExtensionReview::authorize($id, $op, $c);
            }
            foreach (['id','mode','source','destination','policies'] as $key) {
                PolicyFailure::check(($contract[$key] ?? null) === $entry[$key], 'invalid_contract');
            }
            PolicyFailure::check(!array_diff($contract['fields'],$entry['fields']),'invalid_contract');
            $fields = $c['permitted_fields'] ?? [];
            RoutePolicy::authorizeRead($contract,$op,$c,$fields);
            foreach (['version','grant_revision','committed_at'] as $key) {
                PolicyFailure::check(is_int($c[$key] ?? null) && $c[$key] > 0,'stale_record',409);
            }
            foreach (['effect','record','link'] as $key) {
                PolicyFailure::check(is_string($c[$key] ?? null) && trim($c[$key]) !== '','invalid_contract',422);
            }
            PolicyFailure::check($c['committed_at'] <= time() && ($c['replicated'] ?? true) === false,
                'uncommitted_or_replicated',409);
            [$source,$local] = $reader();
            $projection = RoutePolicy::project($contract,$op,$c,$fields,$source,$local);
            if ($extension) ExtensionReview::validate($id, $projection['source'], $c['proof'] ?? []);
            if ($op === 'lookup') {
                $result = ['fields'=>$projection['source'],'source'=>$c['source_install'],
                    'revision'=>$c['version'],'as_of'=>time()];
            } else {
                $result = $this->transition($id,$op,$c,$contract,$projection,$preview,$apply);
            }
            $this->db->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function transition(string $id, string $op, array $c, array $contract, array $projection,
                                ?string $preview, ?Closure $apply): array
    {
        // Domain uniqueness survives a reconnected link, a different route,
        // a fresh alias or a different revision. Corrections are new effects.
        $domain = self::hash([$c['source_business'],$c['source_install'],$c['destination_install'],
            $c['record'],$c['effect']]);
        $event = self::hash([$domain,$id,$c['link'],$c['version'],$c['grant_revision']]);
        $digest = self::hash([$event,$contract,$projection,$c['source_site'],$c['purpose'] ?? null,
            $c['reviewer'] ?? null,$c['expires_at'] ?? null,$c['committed_at']]);
        $lock = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $other = $this->query("SELECT * FROM workspace_events WHERE business_id=? AND origin_id=?
            AND destination_id=? AND resource_id=? AND kind='journal.v1'".$lock,
            [$c['source_business'],$c['source_install'],$c['destination_install'],$domain])->fetch(PDO::FETCH_ASSOC);
        $prior=null;
        $correlation=$event;
        if ($other && $op==='propose' && in_array($other['status'],['pending','superseded'],true) && $other['link_id']===$c['link']
            && (int)$other['resource_version']<=$c['version'] && (int)$other['mapping_revision']<=$c['grant_revision']
            && ((int)$other['resource_version']<$c['version'] || (int)$other['mapping_revision']<$c['grant_revision'])) {
            // A fresh deliberate release may replace a pending revision of the
            // same route. Keep its audit trail under a separate immutable key.
            $old=json_decode($other['payload_json'],true,8,JSON_THROW_ON_ERROR);
            PolicyFailure::check($old['route']===$id,'existing_effect',409);
            $prior=$other['id'];
            $correlation=$other['correlation_id'];
            $retired=$this->query("UPDATE workspace_events SET status='superseded',resource_id=?
                WHERE id=? AND link_id=? AND status IN ('pending','superseded')",['superseded:'.$prior,$prior,$c['link']]);
            PolicyFailure::check($retired->rowCount()===1,'already_reviewed',409);
            if ($other['status']==='pending') $this->audit($c,'superseded',$prior);
            $other=false;
        }
        if (!$other) {
            PolicyFailure::check($op === 'propose','missing_proposal',409);
            $this->query("INSERT INTO workspace_events
                (id,business_id,link_id,origin_id,destination_id,resource_id,kind,resource_version,
                 contract_version,mapping_revision,actor,occurred_at,correlation_id,causation_id,payload_json,status)
                VALUES(?,?,?,?,?,?,'journal.v1',?,1,?,?,?,?,?,?,'pending')",
                [$event,$c['source_business'],$c['link'],$c['source_install'],$c['destination_install'],
                 $domain,$c['version'],$c['grant_revision'],$c['actor'],$c['committed_at'],$correlation,$prior,
                 json_encode(['route'=>$id,'digest'=>$digest],JSON_THROW_ON_ERROR)]);
            $this->audit($c,'propose',$event);
            return ['id'=>$event,'status'=>'pending'];
        }
        PolicyFailure::check(hash_equals($other['id'],$event) && $other['link_id'] === $c['link'],
            'existing_effect',409);
        $saved = json_decode($other['payload_json'],true,8,JSON_THROW_ON_ERROR);
        $status = $other['status'];
        $reply = ['id'=>$event,'status'=>$status];
        if (in_array($status,['held','expired','superseded','blocked'],true)) {
            throw new PolicyFailure('review_unavailable',409);
        }
        if (!hash_equals($saved['digest'],$digest)) {
            if ($status === 'pending') {
                $this->change($c,$event,'pending','superseded');
                return ['id'=>$event,'status'=>'superseded'];
            }
            throw new PolicyFailure('stale_record',409);
        }
        if ($op === 'propose' || $op === 'export') {
            if ($op === 'export') $this->audit($c,'export',$event);
            return $reply;
        }
        if ($op === 'review') {
            PolicyFailure::check($status === 'pending','review_unavailable',409);
            $this->audit($c,'review',$event);
            return $reply + ['digest'=>$digest,'fields'=>$projection['source'],'local'=>$projection['local']];
        }
        PolicyFailure::check($preview !== null && hash_equals($digest,$preview),'preview_changed',409);
        if ($op === 'apply') {
            PolicyFailure::check($other['approver'] === $c['actor'] && $apply !== null,'not_permitted');
            if ($status === 'applied') return $reply + ['receipt'=>$other['receipt']];
            PolicyFailure::check($status === 'accepted','not_accepted',409);
            $receipt = $apply($domain,$projection);
            PolicyFailure::check(is_string($receipt) && preg_match('/^[a-f0-9]{64}$/D',$receipt) === 1,
                'invalid_receipt',409);
            $this->change($c,$event,'accepted','applied',$receipt);
            return ['id'=>$event,'status'=>'applied','receipt'=>$receipt];
        }
        PolicyFailure::check($status === 'pending','already_reviewed',409);
        $next = $op === 'accept' ? 'accepted' : 'rejected';
        $this->change($c,$event,'pending',$next,null,$op === 'reject' ? $c['reason'] : null);
        return ['id'=>$event,'status'=>$next];
    }

    private function change(array $c, string $id, string $old, string $new,
                            ?string $receipt = null, ?string $reason = null): void
    {
        $result = $this->query('UPDATE workspace_events SET status=?, approver=?, receipt=?, failure_code=?
            WHERE id=? AND status=? AND link_id=? AND mapping_revision=?',
            [$new,$c['actor'],$receipt,$reason,$id,$old,$c['link'],$c['grant_revision']]);
        PolicyFailure::check($result->rowCount() === 1,'already_reviewed',409);
        $this->audit($c,$new,$id);
    }

    private function audit(array $c,string $action,string $event): void
    {
        $this->query('INSERT INTO workspace_audit(id,link_id,revision,actor,action,trace_id,occurred_at)
            VALUES(?,?,?,?,?,?,?)',[bin2hex(random_bytes(16)),$c['link'],$c['grant_revision'],
            $c['actor'],'journal_'.$action,$event,time()]);
    }
}
