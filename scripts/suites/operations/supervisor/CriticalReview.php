<?php
declare(strict_types=1);

namespace Fl111;

use SlimCompat\Psr7\Response;
use SlimCompat\Psr7\ServerRequest;
use SoftnKit\{AppKernel, AuditLog, Db, HttpException, Validator};

/** Only trusted hosted identities can designate or act as a supervisor on this archive. */
final class CriticalReview
{
    public function __construct(private HandoverRepository $repo) {}

    public static function protect(Db $db): void
    {
        $db->execRaw("CREATE TRIGGER IF NOT EXISTS critical_track_origin AFTER INSERT ON actions WHEN NEW.is_demo=0
            BEGIN
                INSERT INTO critical_origins(action_id) VALUES(NEW.id);
                INSERT OR IGNORE INTO critical_owners(action_id,owner_id)
                    SELECT NEW.id,NEW.owner_user_id WHERE COALESCE(NEW.owner_user_id,'')<>'';
            END;");
        $db->execRaw("CREATE TRIGGER IF NOT EXISTS critical_track_owners AFTER UPDATE OF owner_user_id ON actions
            WHEN NEW.is_demo=0 AND COALESCE(NEW.owner_user_id,'')<>''
            BEGIN INSERT OR IGNORE INTO critical_owners VALUES(NEW.id,NEW.owner_user_id); END;");
        $db->execRaw("CREATE TRIGGER IF NOT EXISTS critical_no_terminal_promotion BEFORE UPDATE ON actions
            WHEN OLD.is_demo=0 AND OLD.priority<>'critical' AND NEW.priority='critical'
                AND NEW.status IN ('resolved','cancelled')
            BEGIN SELECT RAISE(ABORT,'reopen_required'); END;");
        $db->execRaw("CREATE TRIGGER IF NOT EXISTS critical_require_review BEFORE UPDATE ON actions
            WHEN OLD.is_demo=0 AND OLD.priority='critical'
            AND (NEW.priority<>'critical' OR NEW.is_demo<>0 OR NEW.status='cancelled'
                 OR (OLD.status<>'resolved' AND NEW.status='resolved' AND NOT EXISTS (
                   SELECT 1 FROM critical_reviews WHERE action_id=OLD.id AND revision=OLD.version
                   AND state='resolved' AND reviewer_id=NEW.resolved_by AND decision_hash<>'')))
            BEGIN SELECT RAISE(ABORT,'critical_review_required'); END;");
    }

    public static function guard(array $row, string $priority, string $target = ''): void
    {
        if ((int)$row['is_demo'] === 0 && $row['priority'] !== 'critical' && $priority === 'critical'
            && !in_array($row['status'], ['open','in_progress','blocked'], true)) {
            HttpException::conflict('Reopen the fault before raising the priority.', 'reopen_required');
        }
        if ((int)$row['is_demo'] === 0 && $row['priority'] === 'critical'
            && ($priority !== 'critical' || in_array($target, ['cancelled','resolved'], true))) {
            HttpException::forbidden('Use an independent supervisor review for this critical fault.');
        }
    }

    private static function allow(bool $ok): void
    {
        if (!$ok) HttpException::forbidden('Independent supervisor authorisation required.');
    }

    private static function current(bool $ok): void
    {
        if (!$ok) HttpException::conflict('Refresh and review the latest fault.', 'stale_critical_review');
    }

    public function handle(ServerRequest $request, Response $response, array $args): Response
    {
        $actor = AppKernel::actor($request);
        $input = AppKernel::input($request);
        $id = (string)$args['id'];
        $ctx = json_decode((string)getenv('FORMLOGIC_CONTEXT'), true);
        $b = $ctx['formlogic']['criticalReview'] ?? [];
        $op = $input['operation'] ?? null;
        self::allow($actor['authenticated'] && $actor['hostMode'] === 'formlogic' && !$actor['isSandboxDemo']
            && ($b['actor'] ?? '') === $actor['userId'] && ($b['app'] ?? '') === $actor['appId']
            && ($b['action'] ?? '') === $id && ($b['operation'] ?? '') === $op);
        $keys = match ($op) {
            'grant'=>['version','reviewerId','confirmIndependent','evidenceRef'],
            'revoke'=>['grantId','confirmRevoke'],
            'preview','status'=>[],
            'resolve'=>['version','grantId','confirm','verified','resolutionNotes'],
            default=>HttpException::forbidden(),
        };
        self::allow(!array_diff(array_keys($input), ['operation', ...$keys]));
        if (in_array($op, ['grant','revoke','status'], true)) {
            self::allow($actor['isOwner'] && $actor['userId'] === $b['owner']);
        } else {
            self::allow(!$actor['isOwner'] && $actor['userId'] === $b['reviewer'] && $actor['roleId'] === $b['role']);
        }
        $result = $this->repo->db()->transaction(function (Db $tx) use ($b,$id,$op,$actor,$input): array {
            $now = time();
            if ($op === 'status') {
                $active = $tx->first("SELECT id,revision,expires_at FROM critical_reviews WHERE app_id=? AND action_id=? AND state='granted'",
                    [$b['app'],$id]);
                if (!$active) return ['status'=>'inactive'];
                return ['status'=>(int)$active['expires_at'] > $now ? 'granted' : 'expired',
                    'grantId'=>$active['id'],'version'=>(int)$active['revision'],'expires'=>(int)$active['expires_at']];
            }
            if ($op === 'revoke') {
                self::allow(($input['confirmRevoke'] ?? null) === true && is_string($input['grantId'] ?? null));
                $r = $tx->execute("UPDATE critical_reviews SET state='revoked' WHERE id=? AND app_id=? AND action_id=? AND state='granted'",
                    [$input['grantId'],$b['app'],$id]);
                self::current($r['changes'] === 1);
                AuditLog::record($tx,$actor,'supervision_revoked','action',$id,'Supervisor approval withdrawn',null,['grant'=>$input['grantId']]);
                return ['status'=>'revoked'];
            }
            $r = $tx->first("SELECT a.id,a.action_code,a.title,a.description,a.category,a.priority,a.equipment_tag,
                a.original_owner_name,a.current_owner_name,a.current_shift_id,a.status,a.version,a.owner_user_id,
                s.shift_code,s.status shift_state,s.version shift_version,w.version area_version
                FROM actions a JOIN critical_origins o ON o.action_id=a.id
                JOIN shifts s ON s.id=a.current_shift_id JOIN areas w ON w.id=a.area_id
                WHERE a.id=? AND a.priority='critical' AND a.is_demo=0 AND s.is_demo=0 AND w.is_demo=0
                AND s.status NOT IN ('cancelled','archived') AND w.status<>'archived'
                AND EXISTS(SELECT 1 FROM audit_log WHERE entity_type='action' AND entity_id=a.id AND action='created' AND actor_id<>'')
                AND NOT EXISTS(SELECT 1 FROM audit_log WHERE entity_type='action' AND entity_id=a.id AND action='created' AND actor_id=?)
                AND NOT EXISTS(SELECT 1 FROM critical_owners WHERE action_id=a.id AND owner_id=?)",
                [$id,$b['reviewer'],$b['reviewer']]);
            self::allow($r !== null && $b['reviewer'] !== $b['owner']);
            $revision = (int)$r['version'];
            $open = in_array($r['status'], ['open','blocked','in_progress'], true);
            $scope = [$b['app'],$id,$b['owner'],$b['reviewer'],$b['member'],$b['role']];
            $grant = $tx->first("SELECT * FROM critical_reviews WHERE app_id=? AND action_id=? AND owner_id=?
                AND reviewer_id=? AND membership_id=? AND role_id=? AND state IN ('granted','resolved')
                ORDER BY revision DESC,granted_at DESC LIMIT 1", $scope);
            if ($op === 'grant') {
                $ref = $input['evidenceRef'] ?? null;
                self::allow(($input['reviewerId'] ?? '') === $b['reviewer'] && ($input['confirmIndependent'] ?? null) === true
                    && is_string($ref) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{1,63}$/D', $ref) === 1);
                self::current($open && $revision === ($input['version'] ?? null));
                $active = $tx->first("SELECT id,expires_at FROM critical_reviews WHERE action_id=? AND state='granted'", [$id]);
                if ($active) {
                    self::current($grant !== null && $grant['id'] === $active['id'] && $grant['evidence_ref'] === $ref
                        && (int)$grant['revision'] === $revision && (int)$active['expires_at'] > $now);
                    return ['status'=>'granted','grantId'=>$active['id'],'expires'=>(int)$active['expires_at']];
                }
                self::current(!$tx->first('SELECT id FROM critical_reviews WHERE action_id=? AND evidence_ref=?', [$id,$ref]));
                $grantId = bin2hex(random_bytes(16));
                $expires = $now + 900;
                $tx->execute("INSERT INTO critical_reviews(id,app_id,action_id,owner_id,reviewer_id,membership_id,
                    role_id,revision,evidence_ref,granted_at,expires_at,state) VALUES(?,?,?,?,?,?,?,?,?,?,?,'granted')",
                    [$grantId,...$scope,$revision,$ref,$now,$expires]);
                AuditLog::record($tx,$actor,'supervision_granted','action',$id,'Supervisor designated',null,
                    ['grant'=>$grantId,'reviewer'=>$b['reviewer'],'revision'=>$revision,'evidence'=>$ref]);
                return ['status'=>'granted','grantId'=>$grantId,'expires'=>$expires];
            }
            self::allow($grant !== null && (int)$grant['expires_at'] > $now);
            $token = hash('sha256',json_encode([$grant['id'],$scope,$r], JSON_THROW_ON_ERROR));
            if ($op === 'preview') {
                self::current($open && $grant['state'] === 'granted' && (int)$grant['revision'] === $revision);
                unset($r['owner_user_id']);
                return ['status'=>'pending','fault'=>$r,'grantId'=>$grant['id'],'confirm'=>$token];
            }
            $note = $input['resolutionNotes'] ?? null;
            self::allow(($input['verified'] ?? null) === true && is_string($note) && trim($note) !== ''
                && strlen($note) <= 1500 && is_string($input['confirm'] ?? null));
            self::current($grant['id'] === ($input['grantId'] ?? '') && (int)$grant['revision'] === ($input['version'] ?? null));
            $digest = hash('sha256',json_encode([$input['confirm'],$note], JSON_THROW_ON_ERROR));
            $receipt = ['status'=>'resolved','grantId'=>$grant['id'],'actionId'=>$id,'version'=>(int)$grant['revision']+1];
            if ($grant['state'] === 'resolved') {
                self::current($r['status'] === 'resolved' && $revision === $receipt['version'] && hash_equals($grant['decision_hash'],$digest));
                return $receipt;
            }
            self::current($open && $revision === (int)$grant['revision'] && hash_equals($token,$input['confirm']));
            $stamp = Validator::nowIso();
            $q = $tx->execute("UPDATE critical_reviews SET state='resolved',decision_hash=? WHERE id=? AND state='granted'", [$digest,$grant['id']]);
            self::current($q['changes'] === 1);
            $q = $tx->execute("UPDATE actions SET status='resolved',resolved_shift_id=current_shift_id,resolved_by=?,
                resolved_at=?,resolution_notes=?,version=version+1,updated_at=? WHERE id=? AND version=?",
                [$actor['userId'],$stamp,$note,$stamp,$id,$revision]);
            self::current($q['changes'] === 1);
            $seq = (int)$tx->scalar('SELECT COALESCE(MAX(sequence_no),0)+1 FROM action_history WHERE action_id=?', [$id]);
            $tx->execute("INSERT INTO action_history (id,action_id,sequence_no,event_type,from_shift_id,to_shift_id,
                previous_owner_name,new_owner_name,previous_status,new_status,note,recorded_by,is_demo,created_at)
                VALUES(?,?,?,'resolved',?,?,?,?,?,'resolved',?,?,0,?)",
                [$this->repo->generateId('ah'),$id,$seq,$r['current_shift_id'],$r['current_shift_id'],$r['current_owner_name'],
                    $r['current_owner_name'],$r['status'],$note,$actor['userId'],$stamp]);
            AuditLog::record($tx,$actor,'resolved','action',$id,'Independent supervisor verified resolution',null,$receipt);
            return $receipt;
        });
        return $response->withJson($result,200);
    }
}
