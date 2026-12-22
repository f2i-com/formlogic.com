<?php

declare(strict_types=1);

namespace FormLogic\Services;

use FormLogic\Database\MySQLConnection;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use PDO;

class AuditService
{
    private const GENESIS_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    private PDO $mysql;
    private LoggerInterface $logger;
    private string $hmacKey;

    public function __construct(MySQLConnection $mysql, ?LoggerInterface $logger = null, ?string $hmacKey = null)
    {
        $this->mysql = $mysql->getConnection();
        $this->logger = $logger ?? new NullLogger();
        if ($hmacKey === null || $hmacKey === '') {
            $appEnv = getenv('APP_ENV') ?: ($_ENV['APP_ENV'] ?? 'development');
            if ($appEnv === 'production') {
                throw new \RuntimeException('AUDIT_HMAC_KEY must be configured in production');
            }
            $this->hmacKey = 'formlogic-audit-dev-key';
        } else {
            $this->hmacKey = $hmacKey;
        }
    }

    /**
     * Log an audit event with hash chaining for immutable audit trail.
     * Wrapped in try/catch so audit failures never break main operations.
     */
    public function log(
        string $action,
        string $resourceType,
        ?string $resourceId,
        ?string $userId,
        ?string $ipAddress,
        array $details = []
    ): void {
        try {
            $this->write($action, $resourceType, $resourceId, $userId, $ipAddress, $details);
        } catch (\Exception $e) {
            // Never let audit failures break the main operation
            $this->logger->warning('Audit log failed', [
                'action' => $action,
                'exception' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The same chain row as log(), but the caller owns the failure: it rethrows instead of
     * warning. For security-relevant trust changes (code-trust verification, the engine policy)
     * the record is part of the change — committing the change without it is not acceptable.
     * Called inside the caller's transaction, it neither commits nor rolls back: the exception
     * reaches the caller, whose rollback takes the change with it.
     *
     * @throws \Throwable whatever stopped the row being written
     */
    public function logStrict(
        string $action,
        string $resourceType,
        ?string $resourceId,
        ?string $userId,
        ?string $ipAddress,
        array $details = []
    ): void {
        $this->write($action, $resourceType, $resourceId, $userId, $ipAddress, $details);
    }

    /**
     * The log, newest first, for the administrators who answer for it. `who` is part of an account's
     * email address, or any id: rows that account wrote, and rows about it.
     *
     * @return array{events: list<array<string, mixed>>, next: int|null}
     */
    public function recent(string $area = '', string $who = '', ?int $before = null, int $limit = 50): array
    {
        $limit = max(1, min(100, $limit));
        $where = ['a.sequence_number IS NOT NULL'];
        $params = [];
        if ($area !== '') {
            $where[] = 'a.action LIKE ?';
            $params[] = addcslashes($area, '%_\\') . '.%';
        }
        if ($who !== '') {
            $find = $this->mysql->prepare('SELECT id FROM users WHERE email LIKE ? OR id = ? LIMIT 50');
            $find->execute(['%' . addcslashes($who, '%_\\') . '%', $who]);
            $ids = array_values(array_unique([...array_map('strval', $find->fetchAll(PDO::FETCH_COLUMN)), substr($who, 0, 36)]));
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $where[] = "(a.user_id IN ({$marks}) OR a.resource_id IN ({$marks}))";
            array_push($params, ...$ids, ...$ids);
        }
        if ($before !== null) {
            $where[] = 'a.sequence_number < ?';
            $params[] = $before;
        }
        $stmt = $this->mysql->prepare(
            'SELECT a.sequence_number, a.action, a.resource_type, a.resource_id, a.details, a.ip_address, UNIX_TIMESTAMP(a.created_at) AS at,
                    a.user_id, actor.email AS actor_email, subject.email AS subject_email
             FROM audit_log a
             LEFT JOIN users actor ON actor.id = a.user_id
             LEFT JOIN users subject ON subject.id = a.resource_id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY a.sequence_number DESC LIMIT ' . ($limit + 1)
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        return [
            'events' => array_map(static fn (array $r): array => [
                'id' => (int) $r['sequence_number'],
                'at' => gmdate('c', (int) $r['at']),
                'action' => $r['action'],
                'actor' => $r['user_id'] === null ? null : ['id' => $r['user_id'], 'email' => $r['actor_email']],
                'resourceType' => $r['resource_type'],
                'resourceId' => $r['resource_id'],
                'subjectEmail' => $r['subject_email'],
                'ip' => $r['ip_address'],
                'details' => $r['details'] === null ? null : json_decode((string) $r['details'], true),
            ], $rows),
            'next' => $more ? (int) end($rows)['sequence_number'] : null,
        ];
    }

    /** `details` is a TEXT column: 65,535 bytes, past which strict SQL refuses the whole row. */
    private const MAX_DETAILS_BYTES = 60000;

    /**
     * The details as stored. Some of them repeat what a request carried, so they are never allowed to
     * cost the row: one that would not fit, or is not text, is recorded as such instead of being lost.
     *
     * @param array<string, mixed> $details
     */
    private static function detailsJson(array $details): string
    {
        if ($details === []) {
            return '';
        }
        $json = json_encode($details, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (is_string($json) && strlen($json) <= self::MAX_DETAILS_BYTES) {
            return $json;
        }
        $kept = [];
        foreach ($details as $key => $value) {
            if (count($kept) < 40 && (is_int($value) || is_bool($value) || (is_string($value) && strlen($value) <= 500))) {
                $kept[mb_strcut(mb_scrub((string) $key), 0, 100)] = $value;
            }
        }
        return (string) json_encode(
            $kept + ['detailsTooLong' => is_string($json) ? strlen($json) : true],
            JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR
        );
    }

    private function write(
        string $action,
        string $resourceType,
        ?string $resourceId,
        ?string $userId,
        ?string $ipAddress,
        array $details = []
    ): void {
        // The column holds a uuid. An OAuth client's id is longer, and a client-metadata URL longer
        // still: strict SQL then refused the row, so the grant went unrecorded, and any other mode
        // cut it, which the chain reads as tampering. The whole id goes in the details.
        if ($resourceId !== null && strlen($resourceId) > 36) {
            $details += ['resourceId' => $resourceId];
            $resourceId = substr(hash('sha256', $resourceId), 0, 36);
        }
        $gotLock = false;
        $alreadyInTransaction = $this->mysql->inTransaction();
        try {
            if (!$alreadyInTransaction) {
                $this->mysql->beginTransaction();
            }

            // Serialize chain extension across connections so concurrent writers
            // (especially on an empty/genesis table, where there's no prior row for
            // FOR UPDATE to lock) can't both chain from genesis and fork the chain.
            try {
                $gotLock = ((int) $this->mysql->query("SELECT GET_LOCK('formlogic_audit_chain', 5)")->fetchColumn()) === 1;
            } catch (\Exception $lockErr) {
                $gotLock = false; // best-effort; never block auditing on lock errors
            }

            // Get next sequence number via auto-increment table
            $this->mysql->exec("INSERT INTO audit_sequence VALUES ()");
            $sequenceNumber = (int) $this->mysql->lastInsertId();

            // Clean up the sequence row to prevent unbounded growth
            $cleanupStmt = $this->mysql->prepare("DELETE FROM audit_sequence WHERE id < :seq");
            $cleanupStmt->execute(['seq' => $sequenceNumber]);

            // Fetch the most recent entry's integrity hash with lock to prevent chain races
            $stmt = $this->mysql->query("
                SELECT integrity_hash FROM audit_log
                WHERE integrity_hash IS NOT NULL
                ORDER BY sequence_number DESC LIMIT 1
                FOR UPDATE
            ");
            $prevRow = $stmt->fetch(PDO::FETCH_ASSOC);
            $previousHash = ($prevRow && $prevRow['integrity_hash'] !== null)
                ? $prevRow['integrity_hash']
                : self::GENESIS_HASH;

            // Use the same detailsJson for both hashing and storage
            $detailsJson = self::detailsJson($details);
            $detailsForStorage = $detailsJson !== '' ? $detailsJson : null;
            $ipForHash = $ipAddress ?? '';
            $timestamp = date('Y-m-d H:i:s');

            // Compute integrity hash: chain previous hash with all stored fields
            $hashInput = $previousHash . '|' . $action . '|' . $resourceType . '|'
                . ($resourceId ?? '') . '|' . ($userId ?? '') . '|'
                . $detailsJson . '|' . $ipForHash . '|' . $timestamp;
            $integrityHash = hash_hmac('sha256', $hashInput, $this->hmacKey);

            $stmt = $this->mysql->prepare("
                INSERT INTO audit_log (id, user_id, action, resource_type, resource_id, details, ip_address, integrity_hash, sequence_number, created_at)
                VALUES (:id, :user_id, :action, :resource_type, :resource_id, :details, :ip_address, :integrity_hash, :sequence_number, :created_at)
            ");
            $stmt->execute([
                'id' => $this->generateUuid(),
                'user_id' => $userId,
                'action' => $action,
                'resource_type' => $resourceType,
                'resource_id' => $resourceId,
                'details' => $detailsForStorage,
                'ip_address' => $ipAddress,
                'integrity_hash' => $integrityHash,
                'sequence_number' => $sequenceNumber,
                'created_at' => $timestamp,
            ]);

            if (!$alreadyInTransaction) {
                $this->mysql->commit();
            }

            if ($gotLock) {
                $this->mysql->query("SELECT RELEASE_LOCK('formlogic_audit_chain')");
                $gotLock = false;
            }
        } catch (\Throwable $e) {
            if (!$alreadyInTransaction && $this->mysql->inTransaction()) {
                $this->mysql->rollBack();
            }
            if ($gotLock) {
                try {
                    $this->mysql->query("SELECT RELEASE_LOCK('formlogic_audit_chain')");
                } catch (\Exception $relErr) {
                    // ignore — the lock auto-releases when the connection closes
                }
            }
            throw $e;
        }
    }

    /**
     * Verify the integrity of the audit chain.
     * Recomputes each hash and compares to the stored value.
     * Skips pre-migration entries (hash=NULL).
     * Iterates in bounded keyset-paginated batches so memory stays flat even for
     * a very large append-only log (the previous query buffered the entire table).
     *
     * @return array{intact: bool, verified: int, total: int, brokenAt: array|null}
     */
    public function verifyChain(): array
    {
        // Count verifiable (post-migration) entries up front (before opening the
        // paginated cursor, so no result set is left open on the shared connection).
        $countStmt = $this->mysql->query("SELECT COUNT(*) FROM audit_log WHERE integrity_hash IS NOT NULL");
        $total = (int) $countStmt->fetchColumn();

        $verified = 0;
        $previousHash = self::GENESIS_HASH;
        $lastSeq = -1;            // sequence_number is monotonic; paginate by it
        $batchSize = 1000;

        $stmt = $this->mysql->prepare("
            SELECT id, user_id, action, resource_type, resource_id, details, ip_address, integrity_hash, sequence_number, created_at
            FROM audit_log
            WHERE integrity_hash IS NOT NULL AND sequence_number > :last
            ORDER BY sequence_number ASC
            LIMIT :batch
        ");

        do {
            $stmt->bindValue(':last', $lastSeq, PDO::PARAM_INT);
            $stmt->bindValue(':batch', $batchSize, PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($rows as $entry) {
                $detailsJson = $entry['details'] ?? '';
                $ipForHash = $entry['ip_address'] ?? '';
                $hashInput = $previousHash . '|' . $entry['action'] . '|' . $entry['resource_type'] . '|'
                    . ($entry['resource_id'] ?? '') . '|' . ($entry['user_id'] ?? '') . '|'
                    . $detailsJson . '|' . $ipForHash . '|' . $entry['created_at'];
                $expectedHash = hash_hmac('sha256', $hashInput, $this->hmacKey);

                if ($expectedHash !== $entry['integrity_hash']) {
                    return [
                        'intact' => false,
                        'verified' => $verified,
                        'total' => $total,
                        'brokenAt' => [
                            'id' => $entry['id'],
                            'sequenceNumber' => (int) $entry['sequence_number'],
                            'action' => $entry['action'],
                            'createdAt' => $entry['created_at'],
                        ],
                    ];
                }

                $previousHash = $entry['integrity_hash'];
                $lastSeq = (int) $entry['sequence_number'];
                $verified++;
            }
        } while (count($rows) === $batchSize);

        return [
            'intact' => true,
            'verified' => $verified,
            'total' => $total,
            'brokenAt' => null,
        ];
    }

    private function generateUuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
