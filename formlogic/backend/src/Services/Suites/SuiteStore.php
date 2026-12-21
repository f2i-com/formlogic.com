<?php
declare(strict_types=1);
namespace FormLogic\Services\Suites;

use FormLogic\Database\MySQLConnection;
use FormLogic\Services\PlanService;
use FormLogic\Services\Workspace\MiningContract;
use FormLogic\Support\Environment;
use PDO;

/** Orchestration metadata only. Never opens an application database. */
final class SuiteStore
{
    private PDO $db;

    public function __construct(MySQLConnection $mysql, private PlanService $plans)
    {
        $this->db = $mysql->getConnection();
    }

    public static function id(): string { return bin2hex(random_bytes(16)); }
    public static function json(array $value): string { return MiningContract::canonical($value); }
    public static function decode(string $value): array { return json_decode($value,true,64,JSON_THROW_ON_ERROR); }
    public static function digest(array $value): string { return hash('sha256', self::json($value)); }

    public function sql(string $query, array $args = []): \PDOStatement
    {
        $q = $this->db->prepare($query);
        $q->execute($args);
        return $q;
    }

    public function one(string $query, array $args = []): array
    {
        return $this->sql($query, $args)->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    public function rows(string $query, array $args = []): array
    {
        return $this->sql($query,$args)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function transaction(callable $fn): mixed
    {
        $this->db->beginTransaction();
        try {
            $result = $fn();
            $this->db->commit();
            return $result;
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    // One writer across all targets for an owner, even for two different suites
    // requesting the same app. The connection lock survives importer commits.
    public function exclusive(string $owner, callable $fn): mixed
    {
        $key = 'fl-suite-'.substr(hash('sha256',$owner),0,48);
        SuiteFailure::check((int)$this->sql('SELECT GET_LOCK(?,0)',[$key])->fetchColumn() === 1,'suite_busy',409);
        try { return $fn(); }
        finally { $this->sql('SELECT RELEASE_LOCK(?)',[$key]); }
    }

    public function actor(string $owner, bool $write = true): int
    {
        $user = $this->one('SELECT id,email,token_version FROM users WHERE id=?',[$owner]);
        SuiteFailure::check($user && $user['id'] === $owner &&
            strcasecmp($user['email'],Environment::get('DEMO_EMAIL','demo@formlogic.local')) !== 0,
            'owner_required',403);
        if ($write) {
            SuiteFlags::requireInstall();
            $this->plans->refreshAccount($owner);
            SuiteFailure::check(!$this->plans->isEnforced() || $this->plans->isCloudActive($owner),'cloud_access_required',403);
        }
        return (int)$user['token_version'];
    }

    public function release(bool $register = false): void
    {
        $release = SuiteCatalogue::release();
        if ($register) {
            $this->sql("INSERT INTO suite_releases(id,revision,catalogue_revision,contracts_json,state,created_at)
                VALUES(?,?,?,?,'reviewed',?) ON DUPLICATE KEY UPDATE id=id",
                [SuiteCatalogue::DIGEST,$release['revision'],$release['baseline'],self::json(array_keys($release['routes'])),time()]);
        }
        SuiteFailure::check(self::reviewedRelease($this->db),'release_not_reviewed',409);
    }

    public function isReviewed(): bool
    {
        return self::reviewedRelease($this->db);
    }

    public static function reviewedRelease(PDO $db, bool $lock=false): bool
    {
        $release = SuiteCatalogue::release();
        $q = $db->prepare('SELECT * FROM suite_releases WHERE id=?'.($lock && $db->inTransaction()?' FOR UPDATE':''));
        $q->execute([SuiteCatalogue::DIGEST]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        return $row && $row['id']===SuiteCatalogue::DIGEST && $row['state']==='reviewed'
            && $row['revision']===$release['revision'] && $row['catalogue_revision']===$release['baseline']
            && json_decode($row['contracts_json'],true) === array_keys($release['routes']);
    }

    public function suite(string $actor, string $id, bool $lock = false): array
    {
        $row = $this->one('SELECT s.*,b.label FROM suite_installations s
            JOIN workspace_businesses b ON b.id=s.business_id AND b.owner_id=s.owner_id
            WHERE s.id=? AND s.owner_id=?'.($lock ? ' FOR UPDATE' : ''),[$id,$actor]);
        SuiteFailure::check($row,'suite_not_found',404);
        return $row;
    }

    public function audit(array $job, string $event, int $revision, string $reason = ''): void
    {
        $this->sql('INSERT INTO workspace_audit(id,link_id,revision,actor,action,trace_id,occurred_at)
            VALUES(?,?,?,?,?,?,?)',[self::id(),$job['suite_id'] ?? $job['plan_id'],$revision,$job['owner_id'],
            substr('suite:'.$event.($reason ? ':'.$reason : ''),0,50),$job['id'],time()]);
    }
}
