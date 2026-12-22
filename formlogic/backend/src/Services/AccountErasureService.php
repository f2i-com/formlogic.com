<?php

declare(strict_types=1);

namespace FormLogic\Services;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Truthful, resumable account erasure (audit FL-005/FL-01) — the ONE engine
 * behind both the self-service DELETE /auth/me and the admin panel's
 * delete-user. Deletes every owned resource (apps, forms incl. per-form
 * SQLite databases + uploads, stalled cross-store cleanups, recycle-bin
 * snapshots) and drops the users row ONLY after the owned-resource inventory
 * verifies EMPTY. Any failure keeps the account intact and reports a
 * retryable partial result — every per-resource delete is idempotent, so a
 * failed erasure simply resumes on the next attempt.
 */
class AccountErasureService
{
    private LoggerInterface $logger;
    private AppStorageEraser $appStorage;

    public function __construct(
        private AuthService $authService,
        private ?FormService $formService = null,
        private ?AppService $appService = null,
        private ?TrashService $trashService = null,
        ?LoggerInterface $logger = null,
        private ?\PDO $pdo = null,
        ?AppStorageEraser $appStorage = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
        $this->appStorage = $appStorage ?? new AppStorageEraser();
    }

    /**
     * @return array{completed: bool, failedApps: int, failedForms: int, pendingCleanup: int, pendingTrash: int, pendingEncryption: int, pendingWorkspaces: int}
     */
    public function erase(string $userId): array
    {
        $failedApps = 0;
        $failedForms = 0;
        // E2EE (security review, blocker 6): the encryption tables deliberately
        // have NO cascading foreign keys — capture the owned form ids BEFORE the
        // delete loop so their vault/key/grant/manifest/schema rows can be purged
        // explicitly below (and verified empty before the account may drop).
        $encryptionFormIds = [];

        // Before the apps: a suite being installed would otherwise go on adding them.
        $pendingWorkspaces = $this->purgeWorkspaces($userId) ? 0 : 1;

        // Drafts for the SoftN directory: their rows go with the user, and the rows are all that names their files.
        if ($this->pdo) {
            SoftnDirectoryService::eraseStaged($this->pdo, $userId);
        }

        // Delete apps the user owns (membership of other people's apps is
        // removed via the user FK cascade on the users delete).
        if ($this->appService) {
            foreach ($this->appService->getAllApps($userId) as $app) {
                $owner = $app['ownerId'] ?? $app['owner_id'] ?? null;
                if ($owner === $userId && !empty($app['id'])) {
                    try {
                        // Erasure keeps no bin entry, so this is the app's last moment: what it
                        // holds on disk goes now, or the erasure did not complete. First, because
                        // the row is all that lists the app, and a retry finds what is left by it.
                        $this->appStorage->erase((string) $app['id']);
                        $this->appService->deleteApp((string) $app['id']);
                    } catch (\Throwable $e) {
                        $failedApps++;
                        $this->logger->error('Account erasure: failed to delete app', ['appId' => $app['id'], 'userId' => $userId, 'error' => $e->getMessage()]);
                    }
                }
            }
        }

        // Delete ALL the user's forms (incl. their per-form response DB +
        // uploaded files). getAllForms defaults to 50, so loop until empty —
        // re-querying offset 0 each pass since rows are being removed. Without
        // this, forms beyond 50 leave orphaned SQLite DBs + PII files on disk
        // after a GDPR-erasure request. A pass that makes NO progress stops the
        // loop (a persistently-failing form must not spin the guard to 1000).
        if ($this->formService) {
            $guard = 0;
            do {
                $batch = $this->formService->getAllForms($userId, ['limit' => 50, 'offset' => 0]);
                $deletedThisPass = 0;
                $failedForms = 0; // per-pass: only the FINAL pass's failures matter
                foreach ($batch as $form) {
                    if (!empty($form['id'])) {
                        $encryptionFormIds[] = (string) $form['id'];
                        try {
                            $this->formService->deleteForm((string) $form['id']);
                            $deletedThisPass++;
                        } catch (\Throwable $e) {
                            $failedForms++;
                            $this->logger->error('Account erasure: failed to delete form', ['formId' => $form['id'], 'userId' => $userId, 'error' => $e->getMessage()]);
                        }
                    }
                }
            } while (count($batch) > 0 && $deletedThisPass > 0 && ++$guard < 1000);
        }

        // Cross-session stragglers (audit FL-DATA-001): a prior delete may have
        // removed a form's metadata row while its on-disk cleanup failed — those
        // forms no longer appear in getAllForms, but their durable form_delete ops
        // do. Resume them from the ledger, then require it EMPTY below: the users
        // row must never drop while deleted-form PII may still sit on disk.
        $pendingCleanup = 0;
        if ($this->formService) {
            try {
                $this->formService->retryPendingCleanup($userId);
                $pendingCleanup = $this->formService->pendingCleanupCount($userId);
            } catch (\Throwable $e) {
                $pendingCleanup = 1; // fail closed — keep the account until verified
                $this->logger->error('Account erasure: pending-cleanup retry failed', ['userId' => $userId, 'error' => $e->getMessage()]);
            }
        }

        // Recycle bin: the erasure loops above delete via the SERVICES (never
        // TrashService — erasure must not stash data), but the user's existing
        // bin snapshots contain record PII and must go too. purgeUser returns
        // the number of traces REMAINING (fail-closed), joining the guard below.
        $trashRemaining = 0;
        if ($this->trashService !== null) {
            $trashRemaining = $this->trashService->purgeUser($userId);
        }

        // E2EE (blocker 6): explicit, transactional purge of the encryption tables
        // (user_vaults, form_key_grants, form_manifests, form_ingestion_keys,
        // form_schema_versions, form_encryption) — they lack FK cascades by design,
        // so without this an erased account leaves its vault + every grant/manifest
        // behind. response_metadata needs no extra handling: private-form rows are
        // cascade-deleted with the form, and §12 already minimizes what they hold.
        $pendingEncryption = $this->purgeEncryptionArtifacts($userId, $encryptionFormIds);

        // Truthful completion: NEVER drop the user row while owned resources
        // remain — every per-resource delete is idempotent, so a failed erasure
        // is RESUMABLE: the account stays intact and the caller simply retries.
        $remainingForms = $this->formService
            ? count($this->formService->getAllForms($userId, ['limit' => 1, 'offset' => 0]))
            : 0;
        if ($failedApps > 0 || $failedForms > 0 || $remainingForms > 0 || $pendingCleanup > 0 || $trashRemaining > 0 || $pendingEncryption > 0 || $pendingWorkspaces > 0) {
            return [
                'completed' => false,
                'failedApps' => $failedApps,
                'failedForms' => $failedForms,
                'pendingCleanup' => $pendingCleanup,
                'pendingTrash' => $trashRemaining,
                'pendingEncryption' => $pendingEncryption,
                'pendingWorkspaces' => $pendingWorkspaces,
            ];
        }

        // No FK to users: a node's history outlives an unlink, but not the account.
        $this->pdo?->prepare('DELETE FROM data_nodes WHERE owner_user_id = :u')->execute(['u' => $userId]);
        $this->authService->deleteAccount($userId);
        return ['completed' => true, 'failedApps' => 0, 'failedForms' => 0, 'pendingCleanup' => 0, 'pendingTrash' => 0, 'pendingEncryption' => 0, 'pendingWorkspaces' => 0];
    }

    /**
     * Delete the account's businesses, the connections between their apps and the suites installed
     * in them. None of those tables has a foreign key to users: their history is meant to outlive
     * an archived app and a revoked grant (WorkspaceSchema), but not the account it belongs to.
     * What the account did in somebody else's business is that business's history: it stays, and no
     * longer says who.
     *
     * @return bool whether it is all gone
     */
    private function purgeWorkspaces(string $userId): bool
    {
        if ($this->pdo === null) {
            return true; // no DB handle (narrow test doubles) — nothing to purge through
        }
        // The lock a suite is planned and installed under (SuiteStore::exclusive).
        $lock = 'fl-suite-' . substr(hash('sha256', $userId), 0, 48);
        $locked = false;
        try {
            // The handoff tables are only there once their own migration was run.
            $tables = $this->pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
                AND (TABLE_NAME LIKE 'workspace\\_%' OR TABLE_NAME LIKE 'suite\\_%')")->fetchAll(\PDO::FETCH_COLUMN);
            if ($tables === []) {
                return true;
            }
            $take = $this->pdo->prepare('SELECT GET_LOCK(?, 10)');
            $take->execute([$lock]);
            $locked = (int) $take->fetchColumn() === 1;
            $take->closeCursor();
            if (!$locked) {
                $this->logger->warning('Account erasure: a suite is being installed', ['userId' => $userId]);
                return false;
            }

            $businesses = 'SELECT id FROM workspace_businesses WHERE owner_id = ?';
            $links = "SELECT id FROM workspace_links WHERE business_id IN ($businesses)";
            $suites = "SELECT id FROM suite_installations WHERE business_id IN ($businesses)";
            // Each before what it refers to.
            $rows = [
                'suite_steps' => 'job_id IN (SELECT id FROM suite_jobs WHERE owner_id = ?)',
                'workspace_audit' => "link_id IN ($links) OR link_id IN ($suites) OR link_id IN (SELECT id FROM suite_plans WHERE owner_id = ?)",
                'suite_jobs' => 'owner_id = ?',
                'suite_plans' => 'owner_id = ?',
                'suite_handoff_grants' => 'owner_id = ?',
                'suite_setup_requests' => 'owner_id = ?',
                'suite_app_refs' => "suite_id IN ($suites)",
                'suite_route_refs' => "suite_id IN ($suites)",
                'suite_installations' => "business_id IN ($businesses)",
                'suite_import_receipts' => "business_id IN ($businesses)",
                'workspace_mappings' => "link_id IN ($links)",
                'workspace_grants' => "actor = ? OR link_id IN ($links)",
                'workspace_events' => "business_id IN ($businesses)",
                'workspace_links' => "business_id IN ($businesses)",
                'workspace_instances' => "business_id IN ($businesses)",
                'workspace_businesses' => 'owner_id = ?',
            ];
            $statements = [];
            foreach ($rows as $table => $where) {
                $statements[] = [$table, "DELETE FROM $table WHERE $where"];
            }
            array_push($statements,
                ['workspace_audit', "UPDATE workspace_audit SET actor = '@erased' WHERE actor = ?"],
                ['workspace_events', "UPDATE workspace_events SET approver = IF(approver = ?, '@erased', approver),
                    actor = IF(actor = ?, '@erased', actor) WHERE actor = ? OR approver = ?"],
                ['suite_handoff_grants', "UPDATE suite_handoff_grants SET scope_json = REPLACE(scope_json, ?, '@erased'),
                    reviewer_id = '@erased', revoked_at = COALESCE(revoked_at, UNIX_TIMESTAMP()) WHERE reviewer_id = ?"],
            );
            $this->pdo->beginTransaction();
            foreach ($statements as [$table, $sql]) {
                if (in_array($table, $tables, true)) {
                    $this->pdo->prepare($sql)->execute(array_fill(0, substr_count($sql, '?'), $userId));
                }
            }
            $this->pdo->commit();
            return true;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->logger->error('Account erasure: workspace purge failed', ['userId' => $userId, 'error' => $e->getMessage()]);
            return false; // fail closed — keep the account until it is clean
        } finally {
            if ($locked) {
                $this->pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
            }
        }
    }

    /**
     * Delete the account's E2EE artifacts: the user_vaults row, every grant the
     * user holds (including grants on OTHER owners' forms — the grantee material
     * is the erased user's), and the full per-form rows for each of the user's
     * forms. One transaction with a zero-row verification INSIDE it — any
     * remainder rolls the purge back and reports non-zero (fail-closed, so the
     * erasure guard keeps the account and the next attempt resumes).
     *
     * @param list<string> $formIds form ids captured BEFORE the delete loop
     * @return int encryption rows REMAINING (0 = clean)
     */
    private function purgeEncryptionArtifacts(string $userId, array $formIds): int
    {
        if ($this->pdo === null) {
            return 0; // no DB handle (narrow test doubles) — nothing to purge through
        }
        try {
            // Also cover forms already hard-deleted before this run (trashed/parked
            // rows the delete loop never saw): enabled_by survives the forms row.
            $stmt = $this->pdo->prepare('SELECT form_id FROM form_encryption WHERE enabled_by = :u');
            $stmt->execute(['u' => $userId]);
            $formIds = array_values(array_unique(array_merge($formIds, array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN)))));

            $this->pdo->beginTransaction();
            $this->pdo->prepare('DELETE FROM form_key_grants WHERE user_id = :u')->execute(['u' => $userId]);
            $this->pdo->prepare('DELETE FROM user_vaults WHERE user_id = :u')->execute(['u' => $userId]);
            foreach ($formIds as $formId) {
                // Dependency order: grants/manifests/keys/schemas reference the
                // form's encryption row, which goes last.
                foreach (['form_key_grants', 'form_manifests', 'form_ingestion_keys', 'form_schema_versions', 'form_encryption'] as $table) {
                    $this->pdo->prepare("DELETE FROM {$table} WHERE form_id = :f")->execute(['f' => $formId]);
                }
            }

            $remaining = 0;
            $v = $this->pdo->prepare('SELECT COUNT(*) FROM user_vaults WHERE user_id = :u');
            $v->execute(['u' => $userId]);
            $remaining += (int) $v->fetchColumn();
            $g = $this->pdo->prepare('SELECT COUNT(*) FROM form_key_grants WHERE user_id = :u');
            $g->execute(['u' => $userId]);
            $remaining += (int) $g->fetchColumn();
            foreach ($formIds as $formId) {
                foreach (['form_key_grants', 'form_manifests', 'form_ingestion_keys', 'form_schema_versions', 'form_encryption'] as $table) {
                    $c = $this->pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE form_id = :f");
                    $c->execute(['f' => $formId]);
                    $remaining += (int) $c->fetchColumn();
                }
            }

            if ($remaining > 0) {
                $this->pdo->rollBack();
                $this->logger->error('Account erasure: encryption purge verification failed', ['userId' => $userId, 'remaining' => $remaining]);
                return $remaining;
            }
            $this->pdo->commit();
            return 0;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->logger->error('Account erasure: encryption purge failed', ['userId' => $userId, 'error' => $e->getMessage()]);
            return 1; // fail closed — keep the account until verified clean
        }
    }
}
