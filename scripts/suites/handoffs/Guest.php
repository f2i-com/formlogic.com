<?php
declare(strict_types=1);
namespace App\Handoff;

use DomainException;
use PDO;
use SlimCompat\App;
use SlimCompat\Psr7\{ServerRequest,Response};
use SoftnKit\{Db,TrustedContext};

require_once __DIR__.'/Rule.php';

/** SoftN owner action. No claim about the origin of an external sign-off is inferred from an app record. */
final class Guest
{
    private static function owner(): array
    {
        $who=TrustedContext::resolve();
        self::check($who['hostMode']==='formlogic' && !$who['isSandboxDemo'] && $who['authenticated']
            && $who['isOwner'] && $who['appId']!=='' && $who['userId']!=='');
        return $who;
    }

    public static function register(App $app,Db $db,array $outgoing): void
    {
        $app->post('/api/suite/releases',static function(ServerRequest $req,Response $res) use ($db,$outgoing) {
            try {
                $who=self::owner();
                $data=$req->getParsedBody();
                self::check(is_array($data) && in_array($data['route']??null,$outgoing,true));
                $result=$db->transaction(fn()=>self::release($db->pdo(),$who,$data));
                return $res->withJson($result,200);
            } catch (DomainException $e) {
                return $res->withJson(['error'=>'release_refused'],409);
            }
        });
        $app->post('/api/suite/releases/{id}/withdraw',static function(ServerRequest $req,Response $res,array $args) use ($db) {
            try {
                $who=self::owner();
                self::check($req->getParsedBody()===['confirmWithdrawal'=>true]);
                $q=$db->pdo()->prepare('INSERT OR IGNORE INTO suite_handoff_withdrawals(release_id,actor,withdrawn)
                    SELECT id,owner,? FROM suite_handoff_releases WHERE id=? AND owner=? AND app=?');
                $q->execute([time(),$args['id'],$who['userId'],$who['appId']]);
                $q=$db->pdo()->prepare('SELECT 1 FROM suite_handoff_withdrawals WHERE release_id=? AND actor=?');
                $q->execute([$args['id'],$who['userId']]);
                self::check((bool)$q->fetchColumn());
                return $res->withJson(['withdrawn'=>true],200);
            } catch (DomainException $e) {
                return $res->withJson(['error'=>'withdrawal_refused'],409);
            }
        });
        // Minimal owner history only. No reviewer, aliases, amounts or protected fields.
        $app->get('/api/suite/inbox',static function(ServerRequest $req,Response $res) use ($db) {
            try {
                $who=self::owner();
                $q=$db->pdo()->prepare("SELECT i.id,i.route,i.created,i.expires,
                    COALESCE(d.outcome,'pending') AS status FROM suite_handoff_inbox i
                    LEFT JOIN suite_handoff_decisions d ON d.receipt=i.id
                    WHERE i.owner=? AND i.app=? ORDER BY i.created DESC,i.id LIMIT 100");
                $q->execute([$who['userId'],$who['appId']]);
                return $res->withJson(['history'=>$q->fetchAll(PDO::FETCH_ASSOC)],200);
            } catch (DomainException $e) {
                return $res->withJson(['error'=>'owner_required'],403);
            }
        });
    }

    private static function check(bool $ok): void
    {
        if (!$ok) throw new DomainException();
    }

    public static function snapshot(array $row): string
    {
        return hash('sha256',json_encode($row,JSON_THROW_ON_ERROR));
    }

    private static function release(PDO $db,array $who,array $data): array
    {
        $fields=['id','route','receiver','key','input','evidence','expires','certify'];
        self::check(count($data)===count($fields) && !array_diff($fields,array_keys($data)));
        foreach (['receiver','key','evidence','id'] as $field) {
            self::check(is_string($data[$field]) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/D',$data[$field])===1);
        }
        $route=$data['route'];
        $now=time();
        self::check($data['receiver']!==$who['appId'] && $data['certify']===true
            && preg_match('/^[0-9a-f]{32}$/D',$data['id'])===1 && is_array($data['input'])
            && is_int($data['expires']) && $data['expires']>$now && $data['expires']<=$now+86400);
        $input=json_encode($data['input'],JSON_THROW_ON_ERROR,12);
        self::check(strlen($input)<=32768);
        $class=Rule::group($route);
        require_once __DIR__."/rules/$class.php";
        $class=__NAMESPACE__.'\\'.$class;
        $s=$class::source($route,$db,$data['key'],$data['input']);
        $record=[$data['id'],$route,$who['userId'],$who['appId'],$data['receiver'],$data['key'],$s['claim'],
            $data['evidence'],$input,self::snapshot($s),$data['expires']];
        $q=$db->prepare('INSERT OR IGNORE INTO suite_handoff_releases
            (id,route,owner,app,receiver,source_key,claim,evidence,supplement,snapshot,expires,created)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
        $q->execute([...$record,$now]);
        $q=$db->prepare('SELECT 1 FROM suite_handoff_releases WHERE id=? AND route=? AND owner=? AND app=?
            AND receiver=? AND source_key=? AND claim=? AND evidence=? AND supplement=? AND snapshot=? AND expires=?
            AND NOT EXISTS (SELECT 1 FROM suite_handoff_withdrawals WHERE release_id=suite_handoff_releases.id)');
        $q->execute($record);
        self::check((bool)$q->fetchColumn());
        return ['id'=>$data['id'],'route'=>$route,'expires'=>$data['expires']];
    }
}
