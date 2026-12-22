<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\AccountErasureService;
use FormLogic\Services\ApiKeyService;
use FormLogic\Services\AuthService;
use FormLogic\Services\DataNodeService;

/**
 * Erasure purge (security review, blocker 6): account deletion must explicitly
 * purge the E2EE tables — user_vaults, form_key_grants, form_manifests,
 * form_ingestion_keys, form_schema_versions, form_encryption — which
 * deliberately lack cascading foreign keys. The purge is transactional and
 * verified zero before the users row may drop.
 */
class E2eeErasureTest extends E2eeTestCase
{
    private function erasure(): AccountErasureService
    {
        return new AccountErasureService(
            new AuthService(self::$mysql, ['secret' => 'e2ee-erasure-test-secret-0123456789', 'algorithm' => 'HS256']),
            self::$forms,
            self::$apps,
            null,
            null,
            self::$pdo
        );
    }

    public function testErasurePurgesEveryEncryptionTable(): void
    {
        // Seed a FULL E2EE posture: vault + private form with key/schema/manifest/grant.
        $form = $this->makeDraftForm();
        $formId = (string) $form['id'];
        $this->enablePrivateForm($formId);
        self::$forms->updateForm($formId, ['status' => 'published']);
        self::$responses->createEncryptedResponse($formId, $this->makeEnvelope($formId), null, '203.0.113.7');

        foreach (['user_vaults', 'form_encryption', 'form_ingestion_keys', 'form_key_grants', 'form_manifests', 'form_schema_versions'] as $t) {
            $where = $t === 'user_vaults' ? 'user_id' : 'form_id';
            $key = $t === 'user_vaults' ? $this->userId : $formId;
            $this->assertNotNull($this->row("SELECT 1 AS x FROM {$t} WHERE {$where} = ?", [$key]), "seed: {$t} must have rows");
        }

        $result = $this->erasure()->erase($this->userId);
        $this->assertTrue($result['completed'], 'erasure must complete: ' . json_encode($result));
        $this->assertSame(0, $result['pendingEncryption']);

        // All six E2EE tables are EMPTY for this account/form…
        $this->assertNull($this->row('SELECT 1 AS x FROM user_vaults WHERE user_id = ?', [$this->userId]));
        foreach (['form_encryption', 'form_ingestion_keys', 'form_key_grants', 'form_manifests', 'form_schema_versions'] as $t) {
            $this->assertNull($this->row("SELECT 1 AS x FROM {$t} WHERE form_id = ?", [$formId]), "{$t} rows must be purged");
        }
        // …response_metadata went with the form (§12 rows are never left behind)…
        $this->assertNull($this->row('SELECT 1 AS x FROM response_metadata WHERE form_id = ?', [$formId]));
        // …and the users row itself dropped only AFTER everything verified clean.
        $this->assertNull($this->row('SELECT 1 AS x FROM users WHERE id = ?', [$this->userId]));

        // Prevent tearDown from re-deleting the already-erased user's rows.
        $this->userId = '';
    }

    public function testErasureTakesTheAccountsDataNodesAndBackupLinks(): void
    {
        $apiKeys = new ApiKeyService(self::$mysql);
        $link = $apiKeys->createBackupClient($this->userId, 'Office PC');
        (new DataNodeService(self::$mysql))->register($this->userId, $link['apiKeyId'], [
            'signingPublicKey' => base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair())),
        ]);
        $this->assertNotNull($this->row('SELECT 1 AS x FROM data_nodes WHERE owner_user_id = ?', [$this->userId]));

        $this->assertTrue($this->erasure()->erase($this->userId)['completed']);

        $this->assertNull($this->row('SELECT 1 AS x FROM data_nodes WHERE owner_user_id = ?', [$this->userId]));
        $this->assertNull($this->row('SELECT 1 AS x FROM backup_clients WHERE owner_user_id = ?', [$this->userId]));
        $this->assertNull($apiKeys->validateKey($link['key']));
        $this->userId = '';
    }

    /** @param array<string, mixed> $row */
    private function insert(string $table, array $row): void
    {
        $columns = implode(',', array_keys($row));
        self::$pdo->prepare("INSERT INTO $table ($columns) VALUES (" . implode(',', array_fill(0, count($row), '?')) . ')')
            ->execute(array_values($row));
    }

    /**
     * A business with one connection, what was done in it, and an installed suite.
     *
     * @return array<string, string> the ids
     */
    private function business(string $owner, string $actor): array
    {
        $id = fn (): string => bin2hex(random_bytes(16));
        $ids = ['business' => $id(), 'link' => $id(), 'event' => hash('sha256', $id()), 'suite' => $id(), 'plan' => $id(), 'job' => $id()];
        $hash = str_repeat('a', 64);
        self::$pdo->prepare("INSERT IGNORE INTO suite_releases VALUES (?, '1', ?, '[]', 'reviewed', 1)")->execute([$hash, $hash]);
        $this->insert('workspace_businesses', ['id' => $ids['business'], 'owner_id' => $owner, 'label' => 'Harbour Works', 'created_at' => 1]);
        $this->insert('workspace_instances', ['app_id' => $id(), 'business_id' => $ids['business'], 'installation_id' => $id(), 'site' => 'North', 'enrolled_by' => $owner, 'enrolled_at' => 1]);
        $this->insert('workspace_links', ['id' => $ids['link'], 'business_id' => $ids['business'], 'source_id' => $id(), 'destination_id' => $id(), 'recipe' => 'rebuild',
            'binding_key' => $hash, 'contract_version' => 1, 'revision' => 1, 'status' => 'read', 'approved_by' => $owner, 'approved_at' => 1, 'digest' => $hash, 'policy_json' => '{}']);
        $this->insert('workspace_mappings', ['link_id' => $ids['link'], 'resource' => 'asset', 'source_ref' => 'a', 'destination_ref' => 'b', 'external_key' => 'c', 'revision' => 1]);
        foreach (array_unique([$owner, $actor]) as $who) {
            $this->insert('workspace_grants', ['link_id' => $ids['link'], 'actor' => $who, 'operation' => 'read', 'fields_json' => '[]', 'site' => 'North', 'revision' => 1]);
            $this->insert('workspace_audit', ['id' => $id(), 'link_id' => $ids['link'], 'revision' => 1, 'actor' => $who, 'action' => 'read', 'trace_id' => $id(), 'occurred_at' => 1]);
        }
        $this->insert('workspace_events', ['id' => $ids['event'], 'business_id' => $ids['business'], 'link_id' => $ids['link'], 'origin_id' => $id(), 'destination_id' => $id(),
            'resource_id' => 'a', 'kind' => 'rebuild', 'resource_version' => 1, 'contract_version' => 1, 'mapping_revision' => 1, 'actor' => $actor, 'approver' => $owner,
            'occurred_at' => 1, 'correlation_id' => $hash, 'payload_json' => '{}', 'status' => 'delivered']);
        $this->insert('suite_installations', ['id' => $ids['suite'], 'business_id' => $ids['business'], 'owner_id' => $owner, 'site' => 'North', 'instance_key' => 'S01',
            'release_id' => $hash, 'slug' => 's01', 'name' => 'Harbour', 'selection_json' => '{}', 'home_id' => 'x', 'revision' => 1, 'state' => 'active', 'updated_at' => 1]);
        $this->insert('suite_plans', ['id' => $ids['plan'], 'owner_id' => $owner, 'release_id' => $hash, 'target' => $hash, 'digest' => $hash, 'request_json' => '{}',
            'plan_json' => '{"businessName":"Harbour Works"}', 'created_at' => 1, 'expires_at' => 2, 'state' => 'succeeded']);
        $this->insert('suite_jobs', ['id' => $ids['job'], 'owner_id' => $owner, 'target' => $hash, 'request_key' => hash('sha256', $id()), 'digest' => $hash, 'plan_id' => $ids['plan'],
            'suite_id' => $ids['suite'], 'name' => 'Harbour', 'state' => 'succeeded', 'created_at' => 1, 'updated_at' => 1]);
        $this->insert('suite_steps', ['job_id' => $ids['job'], 'step_key' => 'home', 'position' => 0, 'token' => hash('sha256', $id()), 'state' => 'done']);
        $this->insert('suite_import_receipts', ['token_hash' => hash('sha256', $id()), 'digest' => $hash, 'actor' => $owner, 'business_id' => $ids['business'], 'site' => 'North',
            'installation_id' => $id(), 'app_id' => $id(), 'created_at' => 1]);
        $this->insert('suite_app_refs', ['suite_id' => $ids['suite'], 'logical_id' => 'FL-1', 'app_id' => $id(), 'installation_id' => $id(), 'version' => '1', 'created_here' => 1, 'selected_by' => '[]']);
        $this->insert('suite_route_refs', ['suite_id' => $ids['suite'], 'route_id' => 'C001', 'source_id' => $id(), 'destination_id' => $id(), 'site' => 'North',
            'adapter_revision' => '1', 'mapping_digest' => $hash, 'selected_by' => '[]', 'state' => 'draft']);
        // What the suite itself writes: under the plan until there is an installation, then under that.
        foreach (['plan', 'suite'] as $about) {
            $this->insert('workspace_audit', ['id' => $id(), 'link_id' => $ids[$about], 'revision' => 1, 'actor' => $owner, 'action' => 'suite:queued', 'trace_id' => $ids['job'], 'occurred_at' => 1]);
        }
        return $ids;
    }

    /** @param array<string, string> $ids  @return array<string, int> how many rows each table has of it */
    private function rowsOf(array $ids): array
    {
        $by = [
            'workspace_businesses' => ['id', 'business'], 'workspace_instances' => ['business_id', 'business'], 'workspace_links' => ['id', 'link'],
            'workspace_mappings' => ['link_id', 'link'], 'workspace_grants' => ['link_id', 'link'], 'workspace_events' => ['business_id', 'business'],
            'suite_installations' => ['id', 'suite'], 'suite_plans' => ['id', 'plan'], 'suite_jobs' => ['id', 'job'], 'suite_steps' => ['job_id', 'job'],
            'suite_import_receipts' => ['business_id', 'business'], 'suite_app_refs' => ['suite_id', 'suite'], 'suite_route_refs' => ['suite_id', 'suite'],
        ];
        $rows = array_map(fn (array $key, string $table): int => (int) $this->row("SELECT COUNT(*) AS n FROM $table WHERE $key[0] = ?", [$ids[$key[1]]])['n'], $by, array_keys($by));
        $audit = $this->row('SELECT COUNT(*) AS n FROM workspace_audit WHERE link_id IN (?, ?, ?)', [$ids['link'], $ids['suite'], $ids['plan']]);
        return array_combine(array_keys($by), $rows) + ['workspace_audit' => (int) $audit['n']];
    }

    public function testErasureTakesTheAccountsBusinessesAndLeavesOthersTheirHistory(): void
    {
        $other = $this->makeUser();
        $mine = $this->business($this->userId, $this->userId);
        $theirs = $this->business($other, $this->userId);
        $before = $this->rowsOf($theirs);
        $this->assertNotContains(0, $before);
        $this->assertNotContains(0, $this->rowsOf($mine));

        $result = $this->erasure()->erase($this->userId);

        $this->assertTrue($result['completed'], json_encode($result));
        $this->assertSame([0], array_values(array_unique($this->rowsOf($mine))), json_encode($this->rowsOf($mine)));
        // The other business keeps what happened in it, but neither the grant nor who it was.
        $this->assertSame(['workspace_grants' => $before['workspace_grants'] - 1] + $before, ['workspace_grants' => $this->rowsOf($theirs)['workspace_grants']] + $this->rowsOf($theirs));
        $event = $this->row('SELECT actor, approver FROM workspace_events WHERE id = ?', [$theirs['event']]);
        $this->assertSame(['actor' => '@erased', 'approver' => $other], $event);
        $this->assertNull($this->row('SELECT 1 AS x FROM workspace_audit WHERE actor = ?', [$this->userId]));
        $this->assertNotNull($this->row("SELECT 1 AS x FROM workspace_audit WHERE link_id = ? AND actor = '@erased'", [$theirs['link']]));

        $this->userId = $other;
        $this->assertTrue($this->erasure()->erase($other)['completed']);
        $this->assertSame([0], array_values(array_unique($this->rowsOf($theirs))));
        $this->userId = '';
    }

    public function testErasureWaitsForASuiteThatIsBeingInstalled(): void
    {
        $mine = $this->business($this->userId, $this->userId);
        $worker = new \PDO('mysql:host=' . ($_ENV['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($_ENV['DB_PORT'] ?? '3306'),
            $_ENV['DB_USERNAME'] ?? 'root', $_ENV['DB_PASSWORD'] ?? '');
        $lock = 'fl-suite-' . substr(hash('sha256', $this->userId), 0, 48);
        $worker->query('SELECT GET_LOCK(' . $worker->quote($lock) . ', 0)')->fetchAll();

        $result = $this->erasure()->erase($this->userId);
        $this->assertFalse($result['completed']);
        $this->assertSame(1, $result['pendingWorkspaces']);
        $this->assertNotNull($this->row('SELECT 1 AS x FROM users WHERE id = ?', [$this->userId]));
        $this->assertNotContains(0, $this->rowsOf($mine));

        $worker->query('SELECT RELEASE_LOCK(' . $worker->quote($lock) . ')')->fetchAll();
        $this->assertTrue($this->erasure()->erase($this->userId)['completed']);
        $this->userId = '';
    }

    public function testErasureWithoutEncryptionRowsStillCompletes(): void
    {
        // Plaintext-only account: the encryption purge is a no-op, never a blocker.
        $form = $this->makeDraftForm();
        $result = $this->erasure()->erase($this->userId);
        $this->assertTrue($result['completed']);
        $this->assertSame(0, $result['pendingEncryption']);
        $this->assertNull($this->row('SELECT 1 AS x FROM users WHERE id = ?', [$this->userId]));
        $this->userId = '';
    }
}
