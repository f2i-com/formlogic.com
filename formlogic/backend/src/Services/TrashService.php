<?php

declare(strict_types=1);

namespace FormLogic\Services;

use FormLogic\Database\MySQLConnection;
use FormLogic\Support\BackupEnvelope;
use FormLogic\Support\DataEncryption;
use FormLogic\Database\SQLiteConnection;
use PDO;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Recycle bin: delete = snapshot first, then the SAME hard delete as before.
 *
 * User-facing deletes of forms/apps/flows capture a restorable snapshot zip
 * (AccountBackupService::exportScoped — the account-backup format) into
 * storage/trash/<userId>/<trashId>.zip plus a trash_items row, then run the
 * existing delete unchanged. Nothing on any read path changes: ids and slugs
 * free immediately, and no query anywhere needs a deleted_at filter.
 *
 * Restore re-imports the snapshot in restore mode (preserve ids, re-attach
 * surviving forms/apps, rebuild inbound links) — a TRUE undelete when the
 * original ids are still free, a copy otherwise. A restore CONSUMES the item
 * (claimed atomically via status='restoring', so concurrent restores can't
 * double-create). Items expire after trash.retentionDays (default 30); the
 * nightly maintenance run (bin/backup-accounts.php) purges expired snapshots,
 * with an hour-throttled opportunistic purge on bin reads as backup.
 *
 * NEVER routed through here: account erasure (purgeUser wipes the bin instead
 * — erasure must not stash data), pack-install rollbacks, import compensation,
 * and empty drafts (0 fields + 0 responses hard-delete without a snapshot).
 *
 * An app's storage on disk (AppStorageEraser) stays while the app is in the bin,
 * and goes with the item: every purge below erases it first, so a failure keeps
 * the item, and the record of what is left, for a retry.
 */
final class TrashService
{
    private const PURGE_STAMP_KEY = 'trash_purge_last_run';

    /**
     * An item nobody has, or whose claim has lapsed: a worker killed in a restore or a purge never
     * lets go, and the item would be stuck until it expires. A restore gets ten minutes
     * (importAccount); this is well past it.
     */
    private const USABLE = "(status = 'trashed' OR claimed_at IS NULL OR claimed_at < NOW() - INTERVAL 30 MINUTE)";

    private PDO $pdo;
    private string $trashDir;
    private int $retentionDays;
    private LoggerInterface $logger;
    private AppStorageEraser $appStorage;

    public function __construct(
        MySQLConnection $mysql,
        private SQLiteConnection $sqlite,
        private AccountBackupService $backup,
        private FormService $formService,
        private AppService $appService,
        private FlowService $flowService,
        array $trashConfig = [],
        ?LoggerInterface $logger = null,
        private ?FormEncryptionService $formEncryption = null,
        ?AppStorageEraser $appStorage = null,
    ) {
        $this->appStorage = $appStorage ?? new AppStorageEraser();
        $this->pdo = $mysql->getConnection();
        $this->retentionDays = max(1, (int) ($trashConfig['retentionDays'] ?? 30));
        // 'dir' is a test override; production derives from the backend root.
        $this->trashDir = rtrim((string) ($trashConfig['dir'] ?? dirname(__DIR__, 2) . '/storage/trash'), '/\\');
        $this->logger = $logger ?? new NullLogger();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Trash (snapshot + delete)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Snapshot + delete a form. The empty-draft guard (0 fields AND 0
     * responses) skips the snapshot — purgeEmptyForms noise and abandoned
     * drafts don't belong in the bin (trashed=false tells the UI not to
     * promise a restore).
     *
     * A FormDeletionIncompleteException still COMMITS the snapshot before
     * rethrowing: the metadata row is gone and the deletion is durably in
     * progress — the data must stay recoverable.
     *
     * A copy that can't be made refuses, with nothing deleted. Whoever asked can then say to go
     * ahead without one ($keepCopy false): a form whose file is ruined has no other way out.
     *
     * @return array{deleted: bool, trashed: bool}
     * @throws TrashSnapshotException
     */
    public function trashForm(string $formId, string $userId, bool $keepCopy = true): array
    {
        try {
            $pending = $keepCopy ? $this->capturePendingForm($formId, $userId) : null;
        } catch (\FormLogic\Support\DataEncryptionException $e) {
            throw $e; // The site's key, not this form: nobody is offered to go on past it.
        } catch (\Throwable $e) {
            throw $this->copyRefused('Nothing was deleted', $this->formTitle($formId), $e);
        }
        if ($pending === null) {
            $table = $this->backup->tableRecords()->tableOf($formId);
            try {
                $deleted = $this->formService->deleteForm($formId);
            } catch (FormDeletionIncompleteException $e) {
                // Its row has gone, and a retry finds nothing to purge these for.
                $this->formEncryptionLifecycle('purge', $formId);
                throw $e;
            }
            if ($deleted) {
                // Hard delete with NO bin entry (empty draft): a private form's
                // encryption rows have nothing to be restored for — purge them.
                $this->formEncryptionLifecycle('purge', $formId);
                try {
                    $this->purgeTable($formId, $userId, $table);
                } catch (\Throwable $e) {
                    $this->logger->error('Trash: the table of a deleted form was not removed', ['formId' => $formId, 'error' => $e->getMessage()]);
                }
            }
            return ['deleted' => $deleted, 'trashed' => false];
        }
        try {
            $deleted = $this->formService->deleteForm($formId);
        } catch (FormDeletionIncompleteException $e) {
            $this->commitPending($pending);
            $this->formEncryptionLifecycle('trash', $formId);
            throw $e;
        } catch (\Throwable $e) {
            $this->discardPending($pending);
            throw $e;
        }
        if (!$deleted) {
            $this->discardPending($pending);
            return ['deleted' => false, 'trashed' => false];
        }
        $this->commitPending($pending);
        // E2EE (plan §7): key/grant rows are PARKED, never deleted, while the form
        // sits in the bin — restore flips them back; purge removes them.
        $this->formEncryptionLifecycle('trash', $formId);
        return ['deleted' => true, 'trashed' => true];
    }

    /** Snapshot + delete an app (its flows/bindings/roles cascade-die; member forms survive). */
    public function trashApp(string $appId, string $userId): bool
    {
        $app = $this->appService->getApp($appId);
        if (!$app) {
            return false;
        }
        // Before the copy is made, which can take a while, for a delete that is refused anyway.
        $this->appService->assertDatabaseNotShared($appId);
        $pending = $this->capture('app', $appId, $userId, (string) ($app['name'] ?? 'App'), [
            'slug' => $app['slug'] ?? null,
        ]);
        try {
            $deleted = $this->appService->deleteApp($appId);
        } catch (\Throwable $e) {
            $this->discardPending($pending);
            throw $e;
        }
        if (!$deleted) {
            $this->discardPending($pending);
            return false;
        }
        $this->commitPending($pending);
        return true;
    }

    /** Snapshot + delete an app flow (bindings cascade with it and are in the snapshot). */
    public function trashFlow(string $appId, string $flowId, string $userId): bool
    {
        $flow = $this->flowService->getFlow($appId, $flowId);
        if (!$flow) {
            return false;
        }
        $pending = $this->capture('flow', $flowId, $userId, (string) ($flow['name'] ?? 'Flow'), [
            'appId' => $appId,
            'slug' => $flow['slug'] ?? null,
        ]);
        try {
            $deleted = $this->flowService->deleteFlow($appId, $flowId);
        } catch (\Throwable $e) {
            $this->discardPending($pending);
            throw $e;
        }
        if (!$deleted) {
            $this->discardPending($pending);
            return false;
        }
        $this->commitPending($pending);
        return true;
    }

    /** Snapshot + delete a workspace flow (its form bindings are in the snapshot). */
    public function trashWorkspaceFlow(string $flowId, string $userId): bool
    {
        $flow = $this->flowService->getWorkspaceFlow($userId, $flowId);
        if (!$flow) {
            return false;
        }
        $pending = $this->capture('flow', $flowId, $userId, (string) ($flow['name'] ?? 'Flow'), [
            'appId' => null,
            'slug' => $flow['slug'] ?? null,
        ]);
        try {
            $deleted = $this->flowService->deleteWorkspaceFlow($userId, $flowId);
        } catch (\Throwable $e) {
            $this->discardPending($pending);
            throw $e;
        }
        if (!$deleted) {
            $this->discardPending($pending);
            return false;
        }
        $this->commitPending($pending);
        return true;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Pack uninstall pre-capture (uninstallPack hard-deletes record-bearing forms)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Put copies of an installation's RECORD-BEARING forms in the bin before
     * uninstallPack deletes them (recordless forms aren't worth a bin entry).
     * Call commitCapturedForms() with the result AFTER the uninstall: each copy
     * stays only if its form is actually gone. One that can't be saved takes
     * back the others and stops the uninstall here, while everything still is,
     * unless the person has read that and said to go on ($stopAtARefusal false):
     * then it goes without a copy, and the others keep theirs.
     *
     * @return array[] saved capture handles
     * @throws TrashSnapshotException
     */
    public function captureRecordBearingForms(string $installationId, string $userId, bool $stopAtARefusal = true): array
    {
        $stmt = $this->pdo->prepare('SELECT form_ids FROM pack_installations WHERE id = :id AND user_id = :u');
        $stmt->execute(['id' => $installationId, 'u' => $userId]);
        $raw = $stmt->fetchColumn();
        if (!is_string($raw)) {
            return [];
        }
        $formIds = json_decode($raw, true);
        $saved = [];
        foreach (is_array($formIds) ? $formIds : [] as $formId) {
            $title = (string) $formId;
            $pending = null;
            try {
                $owned = $this->pdo->prepare('SELECT title FROM forms WHERE id = :id AND user_id = :u');
                $owned->execute(['id' => (string) $formId, 'u' => $userId]);
                $title = $owned->fetchColumn();
                if ($title === false || !$this->formHasResponses((string) $formId)) {
                    continue;
                }
                $pending = $this->capturePendingForm((string) $formId, $userId);
                if ($pending !== null) {
                    $this->storePending($pending);
                    $saved[] = $pending;
                }
            } catch (\Throwable $e) {
                if (!$stopAtARefusal && !($e instanceof \FormLogic\Support\DataEncryptionException)) {
                    if ($pending !== null) {
                        $this->takeBack($pending);
                    }
                    $this->logger->error('Trash: could not save a copy, and was told to go on', ['name' => (string) $title, 'error' => $e->getMessage()]);
                    continue;
                }
                foreach ($pending === null ? $saved : [...$saved, $pending] as $copy) {
                    $this->takeBack($copy);
                }
                throw $this->copyRefused('Nothing was uninstalled', (string) $title, $e);
            }
        }
        return $saved;
    }

    /**
     * An app's copy, in the bin before uninstallPack deletes the app. The ordinary delete saves
     * its copy afterwards and goes through whatever happens to it, because that was asked for
     * outright. An uninstall deletes what the person may not have thought about, so it stops.
     *
     * @return array{zipTmp:string, row:array} for takeBack(), if the app stays after all
     * @throws TrashSnapshotException
     */
    public function keepApp(string $appId, string $userId): array
    {
        $name = $appId;
        $pending = null;
        try {
            $app = $this->appService->getApp($appId);
            $name = (string) ($app['name'] ?? $appId);
            $pending = $this->capture('app', $appId, $userId, $name, ['slug' => $app['slug'] ?? null]);
            $this->storePending($pending);
            return $pending;
        } catch (\Throwable $e) {
            if ($pending !== null) {
                $this->takeBack($pending);
            }
            throw $this->copyRefused('Nothing was uninstalled', $name, $e);
        }
    }

    /** Removes a copy saved ahead of a delete that didn't happen: it isn't a deleted thing. */
    public function takeBack(array $pending): void
    {
        $this->pdo->prepare('DELETE FROM trash_items WHERE id = :id')->execute(['id' => $pending['row']['id']]);
        $this->discardPending($pending);
        @unlink($this->trashDir . '/' . $this->zipPath($pending['row']));
    }

    /** What a database said stays in the log: the guard would answer for it, and lose the refusal's code. */
    private function copyRefused(string $outcome, string $name, \Throwable $e): TrashSnapshotException
    {
        $this->logger->error('Trash: could not save a copy, so the delete stopped', ['name' => $name, 'error' => $e->getMessage()]);
        $why = $e instanceof \PDOException || str_contains($e->getMessage(), 'SQLSTATE[') ? 'The database refused it.' : $e->getMessage();
        return new TrashSnapshotException("{$outcome}: a copy of \"{$name}\" could not be saved to the recycle bin. {$why}", 0, $e);
    }

    /** From the row: a copy that couldn't be made may be of a form whose file can't be read. */
    private function formTitle(string $formId): string
    {
        $stmt = $this->pdo->prepare('SELECT title FROM forms WHERE id = :id');
        $stmt->execute(['id' => $formId]);
        $title = $stmt->fetchColumn();
        return is_string($title) ? $title : $formId;
    }

    /** Keys of a form that went with no copy in the bin: nothing can come back for them. */
    public function forgetFormKeys(string $formId, string $userId): void
    {
        $held = $this->pdo->prepare("SELECT 1 FROM trash_items WHERE kind = 'form' AND original_id = :id AND user_id = :u LIMIT 1");
        $held->execute(['id' => $formId, 'u' => $userId]);
        if ($held->fetchColumn() === false) {
            $this->formEncryptionLifecycle('purge', $formId);
        }
    }

    /** Whether this deleted app is in the user's bin, which keeps its storage for an undelete. */
    public function holdsApp(string $appId, string $userId): bool
    {
        $stmt = $this->pdo->prepare("SELECT 1 FROM trash_items WHERE kind = 'app' AND original_id = :id AND user_id = :u LIMIT 1");
        $stmt->execute(['id' => $appId, 'u' => $userId]);
        return $stmt->fetchColumn() !== false;
    }

    /** @param array[] $saved from captureRecordBearingForms() */
    public function commitCapturedForms(array $saved): void
    {
        foreach ($saved as $pending) {
            $exists = $this->pdo->prepare('SELECT 1 FROM forms WHERE id = :id');
            $exists->execute(['id' => $pending['row']['original_id']]);
            if ($exists->fetchColumn() === false) {
                $this->formEncryptionLifecycle('trash', (string) $pending['row']['original_id']); // uninstall really deleted it
            } else {
                $this->takeBack($pending); // skipped/failed — form still live
            }
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // List / restore / purge
    // ─────────────────────────────────────────────────────────────────────────

    /** @return array[] the user's bin, newest first (opportunistic purge piggybacks) */
    public function listTrash(string $userId): array
    {
        $this->purgeExpiredThrottled();
        $stmt = $this->pdo->prepare('SELECT *, ' . self::USABLE . ' AS usable FROM trash_items WHERE user_id = :u ORDER BY deleted_at DESC');
        $stmt->execute(['u' => $userId]);
        return array_map([$this, 'formatItem'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function countTrash(string $userId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM trash_items WHERE user_id = :u');
        $stmt->execute(['u' => $userId]);
        return (int) $stmt->fetchColumn();
    }

    public function getItem(string $trashId, string $userId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT *, ' . self::USABLE . ' AS usable FROM trash_items WHERE id = :id AND user_id = :u');
        $stmt->execute(['id' => $trashId, 'u' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $this->formatItem($row);
    }

    /**
     * Restore an item: atomic claim → restore-mode import (original ids when
     * free) → the item is CONSUMED (row + zip deleted). On failure the claim
     * is released and the item stays restorable.
     *
     * @throws \RuntimeException      not found / snapshot missing / import failure
     * @throws TrashConflictException already claimed by a concurrent restore
     * @return array{item: array, restored: array}
     */
    public function restore(string $trashId, string $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM trash_items WHERE id = :id AND user_id = :u');
        $stmt->execute(['id' => $trashId, 'u' => $userId]);
        $item = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($item === false) {
            throw new \RuntimeException('Recycle bin item not found');
        }

        $claim = $this->pdo->prepare("UPDATE trash_items SET status = 'restoring', claimed_at = NOW() WHERE id = :id AND user_id = :u AND " . self::USABLE);
        $claim->execute(['id' => $trashId, 'u' => $userId]);
        if ($claim->rowCount() !== 1) {
            throw new TrashConflictException('This item is already being restored');
        }

        $zipAbs = $this->trashDir . '/' . $item['zip_path'];
        $opened = null;
        try {
            if (!is_file($zipAbs)) {
                throw new \RuntimeException('The snapshot file for this item is missing from the server');
            }
            if (BackupEnvelope::isSealed($zipAbs)) {
                $opened = $this->backup->scratchFile('.zip');
                BackupEnvelope::open($zipAbs, $opened, ['server' => DataEncryption::fromEnvironment()]);
            }
            $summary = $this->backup->importAccount($opened ?? $zipAbs, $userId, [
                'serverHeld' => true,
                'preserveIds' => true,
                'attachExistingForms' => true,
                'attachExistingApps' => true,
                'lenientFormBindings' => true,
                'rebuildInboundLinks' => true,
            ]);
        } catch (\Throwable $e) {
            $release = $this->pdo->prepare("UPDATE trash_items SET status = 'trashed' WHERE id = :id");
            $release->execute(['id' => $trashId]);
            throw $e;
        } finally {
            if ($opened !== null) {
                @unlink($opened);
            }
        }

        // Consumed ONLY after the crypto lifecycle succeeded (security review):
        // the parked key/grant flips and the trash_items delete commit in ONE
        // transaction, so a lifecycle failure rolls the WHOLE restore back —
        // imported resources removed, claim released, snapshot kept — instead of
        // consuming the recovery zip first and stranding the restored form
        // without its encryption rows.
        try {
            $this->pdo->beginTransaction();
            if (($item['kind'] ?? '') === 'form') {
                // E2EE: a restored private form gets its parked key/grant rows back
                // ('trashed' → 'active'); manifests never moved.
                $this->formEncryptionLifecycle('restore', (string) $item['original_id'], true);
            }
            $this->pdo->prepare('DELETE FROM trash_items WHERE id = :id')->execute(['id' => $trashId]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            // Roll the import back too (hard delete — the retained bin item IS the
            // recovery copy), so a retry starts from the exact pre-restore state
            // instead of dead-ending on the now-occupied original id.
            foreach (($summary['forms'] ?? []) as $restoredForm) {
                try {
                    $this->formService->deleteForm((string) ($restoredForm['id'] ?? ''));
                } catch (\Throwable $cleanupError) {
                    $this->logger->error('Trash: restore rollback could not remove the restored form', [
                        'formId' => $restoredForm['id'] ?? '', 'error' => $cleanupError->getMessage(),
                    ]);
                }
            }
            $release = $this->pdo->prepare("UPDATE trash_items SET status = 'trashed' WHERE id = :id");
            $release->execute(['id' => $trashId]);
            throw $e;
        }
        // A second restore of the same snapshot would only make copies.
        @unlink($zipAbs);

        return ['item' => $this->formatItem($item), 'restored' => $summary];
    }

    /**
     * "Delete forever". False when the item doesn't exist or is mid-restore.
     *
     * @param string|null $stays what is not deleted with it and why, for the person who asked
     */
    public function purgeItem(string $trashId, string $userId, ?string &$stays = null): bool
    {
        $stmt = $this->pdo->prepare('SELECT user_id, zip_path, kind, original_id, meta FROM trash_items WHERE id = :id AND user_id = :u AND ' . self::USABLE);
        $stmt->execute(['id' => $trashId, 'u' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !is_string($row['zip_path'])) {
            return false;
        }
        // Claimed first, as a restore claims it: erasing the app's storage while a restore has
        // the item would leave the restored app with no data. Whoever wins the row goes on.
        $claim = $this->pdo->prepare("UPDATE trash_items SET status = 'restoring', claimed_at = NOW() WHERE id = :id AND user_id = :u AND " . self::USABLE);
        $claim->execute(['id' => $trashId, 'u' => $userId]);
        if ($claim->rowCount() !== 1) {
            return false;
        }
        // E2EE (security review): "delete forever" removes the form's parked
        // key/grant/manifest rows in the SAME transaction as the item delete,
        // BEFORE the recovery zip is touched — a crypto-lifecycle failure rolls
        // both back (row + zip intact) instead of consuming the snapshot first.
        try {
            $this->eraseAppStorage($row);
            $stays = $this->purgeFormTable($row);
            $this->pdo->beginTransaction();
            $this->purgeFormKeys($row);
            $this->pdo->prepare('DELETE FROM trash_items WHERE id = :id')->execute(['id' => $trashId]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->releaseClaim($trashId);
            $this->logger->error('Trash: purge failed — item and snapshot left intact', [
                'trashId' => $trashId, 'error' => $e->getMessage(),
            ]);
            return false;
        }
        @unlink($this->trashDir . '/' . $row['zip_path']);
        return true;
    }

    /** Hands an item back after a purge that didn't finish, so that a later one can try. */
    private function releaseClaim(string $trashId): void
    {
        try {
            $this->pdo->prepare("UPDATE trash_items SET status = 'trashed' WHERE id = :id")->execute(['id' => $trashId]);
        } catch (\Throwable $e) {
            // Its claim lapses by itself, and the next run takes the item then.
            $this->logger->error('Trash: could not release a purge claim', ['trashId' => $trashId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Cron purge: expired rows + their zips, plus an orphan-zip sweep (files
     * with no row, past retention — leftovers from failed commits/unlinks).
     *
     * @return array{items:int, orphans:int}
     */
    public function purgeExpired(): array
    {
        $items = 0;
        // Not an item a restore has, unless the worker holding that claim died.
        $stmt = $this->pdo->query('SELECT id, user_id, zip_path, kind, original_id, meta FROM trash_items WHERE expires_at < NOW() AND ' . self::USABLE);
        $claim = $this->pdo->prepare("UPDATE trash_items SET status = 'restoring', claimed_at = NOW() WHERE id = :id AND " . self::USABLE);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            // Claimed as purgeItem claims it: a restore may have taken the item since the SELECT.
            $claim->execute(['id' => $row['id']]);
            if ($claim->rowCount() !== 1) {
                continue;
            }
            // The crypto purge commits in the SAME transaction as the row delete,
            // BEFORE the zip is unlinked — a failure keeps the item (row + zip)
            // so the next cron run retries instead of losing the recovery data.
            try {
                $this->eraseAppStorage($row);
                $this->purgeFormTable($row);
                $this->pdo->beginTransaction();
                $this->purgeFormKeys($row);
                $this->pdo->prepare('DELETE FROM trash_items WHERE id = :id')->execute(['id' => $row['id']]);
                $this->pdo->commit();
            } catch (\Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                $this->releaseClaim((string) $row['id']);
                $this->logger->error('Trash: expired-item purge failed — item kept for retry', [
                    'trashId' => $row['id'], 'error' => $e->getMessage(),
                ]);
                continue;
            }
            @unlink($this->trashDir . '/' . $row['zip_path']);
            $items++;
        }

        $orphans = 0;
        $cutoff = time() - ($this->retentionDays + 1) * 86400;
        foreach (glob($this->trashDir . '/*/*.zip') ?: [] as $abs) {
            if ((int) @filemtime($abs) >= $cutoff) {
                continue;
            }
            $check = $this->pdo->prepare('SELECT 1 FROM trash_items WHERE id = :id');
            $check->execute(['id' => basename($abs, '.zip')]);
            if ($check->fetchColumn() === false && @unlink($abs)) {
                $orphans++;
            }
        }
        return ['items' => $items, 'orphans' => $orphans];
    }

    /**
     * Account erasure: wipe the user's bin (rows + zips + dir). Returns the
     * number of traces REMAINING (0 = clean) — fail-CLOSED, so the erasure
     * guard keeps the account alive while snapshot PII may still sit on disk.
     */
    public function purgeUser(string $userId): int
    {
        try {
            $stmt = $this->pdo->prepare('SELECT id, zip_path, kind, original_id FROM trash_items WHERE user_id = :u');
            $stmt->execute(['u' => $userId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                // Crypto purge FIRST, strictly: a lifecycle failure keeps the row +
                // zip so the fail-closed count below retains the account.
                if (($row['kind'] ?? '') === 'form') {
                    $this->formEncryptionLifecycle('purge', (string) $row['original_id'], true);
                }
                $this->eraseAppStorage($row);
                $this->pdo->prepare('DELETE FROM trash_items WHERE id = :id')->execute(['id' => $row['id']]);
                @unlink($this->trashDir . '/' . $row['zip_path']);
            }
            $userDir = $this->trashDir . '/' . $this->safeSegment($userId);
            if (is_dir($userDir)) {
                foreach (glob($userDir . '/*') ?: [] as $leftover) {
                    @unlink($leftover);
                }
                @rmdir($userDir);
            }

            $count = $this->pdo->prepare('SELECT COUNT(*) FROM trash_items WHERE user_id = :u');
            $count->execute(['u' => $userId]);
            $remaining = (int) $count->fetchColumn();
            clearstatcache();
            if (is_dir($userDir)) {
                $remaining += count(glob($userDir . '/*.zip') ?: []);
            }
            return $remaining;
        } catch (\Throwable $e) {
            $this->logger->error('Trash: erasure purge failed', ['userId' => $userId, 'error' => $e->getMessage()]);
            return 1; // fail closed
        }
    }

    /**
     * An app is leaving the bin for good: take what it left on disk. Never for an id
     * with a live app, whose storage this is.
     *
     * @param array{kind?:string, original_id?:string} $row
     */
    private function eraseAppStorage(array $row): void
    {
        if (($row['kind'] ?? '') !== 'app') {
            return;
        }
        $appId = (string) ($row['original_id'] ?? '');
        $live = $this->pdo->prepare('SELECT 1 FROM apps WHERE id = :id');
        $live->execute(['id' => $appId]);
        if ($live->fetchColumn() === false) {
            $this->appStorage->erase($appId);
            // No foreign key reaches an app here, and with the app gone nothing can reach these.
            $this->pdo->prepare('DELETE FROM flow_kv WHERE app_id = :id')->execute(['id' => $appId]);
        }
    }

    /**
     * A form is leaving the bin for good, and so do its records where an app's database kept
     * them. Never for an id with a live form, whose records those are.
     *
     * @param array{kind?:string, original_id?:string, user_id?:string, meta?:string|null} $row
     * @return string|null what stays, and why
     */
    private function purgeFormTable(array $row): ?string
    {
        if (($row['kind'] ?? '') !== 'form') {
            return null;
        }
        $formId = (string) ($row['original_id'] ?? '');
        $live = $this->pdo->prepare('SELECT 1 FROM forms WHERE id = :id');
        $live->execute(['id' => $formId]);
        if ($live->fetchColumn() !== false) {
            return null;
        }
        $meta = json_decode((string) ($row['meta'] ?? ''), true);
        return $this->purgeTable($formId, (string) ($row['user_id'] ?? ''), is_array($meta) && is_array($meta['table'] ?? null) ? $meta['table'] : null);
    }

    /** @param array<string, mixed>|null $table NativeTableRecords::tableOf() of the form while it was there */
    private function purgeTable(string $formId, string $userId, ?array $table): ?string
    {
        return $table === null ? null : $this->backup->tableRecords()->dropTable($formId, $userId, $table);
    }

    /**
     * A bin item's form keys, as it goes. A worker that dies during an uninstall leaves an item for
     * a form that was never deleted: its keys are that live form's, and without them its records
     * can never be read again.
     *
     * @param array{kind?:string, original_id?:string} $row
     */
    private function purgeFormKeys(array $row): void
    {
        if (($row['kind'] ?? '') !== 'form') {
            return;
        }
        $formId = (string) ($row['original_id'] ?? '');
        $live = $this->pdo->prepare('SELECT 1 FROM forms WHERE id = :id');
        $live->execute(['id' => $formId]);
        if ($live->fetchColumn() === false) {
            $this->formEncryptionLifecycle('purge', $formId, true);
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Capture internals
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Snapshot a form into a pending handle (commit/discard later). Null when
     * the form doesn't exist or is an empty draft (guard is SERVER-side — the
     * UI's purgeEmptyForms calls the same DELETE route).
     *
     * @return array{zipTmp:string, row:array}|null
     */
    public function capturePendingForm(string $formId, string $userId): ?array
    {
        $form = $this->formService->getForm($formId);
        if (!$form) {
            return null;
        }
        if (empty($form['fields']) && !$this->formHasResponses($formId)) {
            return null; // empty draft — hard-delete without a bin entry
        }
        $table = $this->backup->tableRecords()->tableOf($formId);
        return $this->capture('form', $formId, $userId, (string) ($form['title'] ?? 'Form'), $table === null ? [] : ['table' => $table]);
    }

    /** @return array{zipTmp:string, row:array} */
    private function capture(string $kind, string $id, string $userId, string $name, array $extraMeta): array
    {
        // Refused here, while nothing has been deleted: past this point a snapshot has to be kept.
        if (!DataEncryption::fromEnvironment()->usable()) {
            throw new \FormLogic\Support\DataEncryptionException('DATA_ENCRYPTION_KEY is not a valid key');
        }
        $zipTmp = $this->backup->exportScoped($userId, $kind, $id);

        // The zip's own manifest already counted everything worth showing.
        $meta = $extraMeta;
        try {
            $zip = new \ZipArchive();
            if ($zip->open($zipTmp) === true) {
                $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
                if (is_array($manifest['counts'] ?? null)) {
                    $meta['counts'] = $manifest['counts'];
                }
                $zip->close();
            }
        } catch (\Throwable $e) {
            // counts are informational only
        }

        return [
            'zipTmp' => $zipTmp,
            'row' => [
                'id' => $this->generateUuid(),
                'user_id' => $userId,
                'kind' => $kind,
                'original_id' => $id,
                'name' => mb_substr($name, 0, 255),
                'size_bytes' => (int) (is_file($zipTmp) ? filesize($zipTmp) : 0),
                'meta' => $meta,
            ],
        ];
    }

    /**
     * Records a snapshot taken for a delete. Called AFTER the delete succeeded,
     * so a failure here must not fail the request (the resource IS deleted) —
     * it logs loudly and leaves the zip for the orphan sweep.
     */
    private function commitPending(array $pending): void
    {
        $row = $pending['row'];
        try {
            $this->storePending($pending);
        } catch (\Throwable $e) {
            $this->logger->error('Trash: could not record the snapshot — the delete succeeded but the item will NOT appear in the recycle bin', [
                'kind' => $row['kind'], 'originalId' => $row['original_id'], 'error' => $e->getMessage(),
            ]);
        }
    }

    private function zipPath(array $row): string
    {
        return $this->safeSegment((string) $row['user_id']) . '/' . $row['id'] . '.zip';
    }

    /** Move the snapshot into the bin + insert the row. */
    private function storePending(array $pending): void
    {
        $row = $pending['row'];
        $userDir = $this->trashDir . '/' . $this->safeSegment((string) $row['user_id']);
        if (!is_dir($userDir) && !@mkdir($userDir, 0700, true) && !is_dir($userDir)) {
            throw new \RuntimeException('Could not create the trash directory');
        }
        $rel = $this->zipPath($row);
        $dest = $this->trashDir . '/' . $rel;
        // A snapshot holds an app's records plain, so it stays encrypted for as long as it waits here.
        $crypto = DataEncryption::fromEnvironment();
        if ($crypto->enabled()) {
            BackupEnvelope::seal($pending['zipTmp'], $dest, ['server' => $crypto]);
            @unlink($pending['zipTmp']);
        } elseif (!@rename($pending['zipTmp'], $dest)) {
            // Cross-device or locked-handle fallback.
            if (!copy($pending['zipTmp'], $dest)) {
                throw new \RuntimeException('Could not move the snapshot into the trash directory');
            }
            @unlink($pending['zipTmp']);
        }

        $stmt = $this->pdo->prepare('
            INSERT INTO trash_items (id, user_id, kind, original_id, name, zip_path, size_bytes, meta, status, expires_at)
            VALUES (:id, :u, :kind, :oid, :name, :zip, :size, :meta, \'trashed\', DATE_ADD(NOW(), INTERVAL ' . $this->retentionDays . ' DAY))
        ');
        $stmt->execute([
            'id' => $row['id'],
            'u' => $row['user_id'],
            'kind' => $row['kind'],
            'oid' => $row['original_id'],
            'name' => $row['name'],
            'zip' => $rel,
            'size' => $row['size_bytes'],
            'meta' => json_encode($row['meta'], JSON_UNESCAPED_SLASHES),
        ]);
    }

    private function discardPending(array $pending): void
    {
        @unlink($pending['zipTmp']);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * E2EE key-row lifecycle beside the bin (docs/E2EE_PRIVATE_FORMS_PLAN.md §7):
     * trash parks form_encryption / form_ingestion_keys / form_key_grants rows as
     * 'trashed' (manifests are append-only and stay put); restore flips them back
     * to 'active'; purge hard-deletes every encryption row for the form.
     *
     * Two modes: the trash-time calls are best-effort AFTER the authoritative
     * delete succeeded (a failure logs loudly but never fails the user's
     * request); restore/purge callers pass $strict so the lifecycle runs INSIDE
     * their transaction and any failure rolls the whole operation back — the
     * recovery zip is only consumed after the crypto rows really moved
     * (security review: never consume-then-best-effort).
     */
    private function formEncryptionLifecycle(string $op, string $formId, bool $strict = false): void
    {
        if ($formId === '') {
            return;
        }
        try {
            $enc = $this->formEncryption ?? new FormEncryptionService($this->pdo, $this->sqlite);
            match ($op) {
                'trash' => $enc->markFormTrashed($formId),
                'restore' => $enc->markFormRestored($formId),
                'purge' => $enc->purgeFormRows($formId),
                default => null,
            };
        } catch (\Throwable $e) {
            $this->logger->error('Trash: form-encryption lifecycle step failed', [
                'op' => $op, 'formId' => $formId, 'error' => $e->getMessage(),
            ]);
            if ($strict) {
                throw $e;
            }
        }
    }

    private function formHasResponses(string $formId): bool
    {
        $inTable = $this->backup->tableRecords()->count($formId);
        if ($inTable !== false) {
            return $inTable !== 0; // null is a table that could not be read: snapshot, as below
        }
        if (!$this->sqlite->formDatabaseExists($formId)) {
            return false;
        }
        try {
            return (int) $this->sqlite->getFormDatabase($formId)->query('SELECT COUNT(*) FROM responses')->fetchColumn() > 0;
        } catch (\Throwable $e) {
            return true; // can't verify → snapshot anyway (never guard away real data)
        }
    }

    private function purgeExpiredThrottled(): void
    {
        try {
            $stmt = $this->pdo->prepare('SELECT meta_value FROM system_meta WHERE meta_key = :k');
            $stmt->execute(['k' => self::PURGE_STAMP_KEY]);
            $last = $stmt->fetchColumn();
            if (is_string($last) && strtotime($last) !== false && strtotime($last) > time() - 3600) {
                return;
            }
            $now = date('Y-m-d H:i:s');
            $up = $this->pdo->prepare('INSERT INTO system_meta (meta_key, meta_value) VALUES (:k, :v) ON DUPLICATE KEY UPDATE meta_value = :v2');
            $up->execute(['k' => self::PURGE_STAMP_KEY, 'v' => $now, 'v2' => $now]);
            $this->purgeExpired();
        } catch (\Throwable $e) {
            $this->logger->debug('Trash: opportunistic purge skipped', ['error' => $e->getMessage()]);
        }
    }

    private function formatItem(array $row): array
    {
        $meta = json_decode((string) ($row['meta'] ?? 'null'), true);
        $expiresTs = strtotime((string) $row['expires_at']) ?: time();
        return [
            'id' => $row['id'],
            'kind' => $row['kind'],
            'originalId' => $row['original_id'],
            'name' => $row['name'],
            'sizeBytes' => (int) $row['size_bytes'],
            'meta' => is_array($meta) ? $meta : [],
            // A claim that has lapsed holds nothing: the page greys out what it hears is taken.
            'status' => ($row['usable'] ?? null) ? 'trashed' : $row['status'],
            'deletedAt' => $row['deleted_at'],
            'expiresAt' => $row['expires_at'],
            'daysRemaining' => max(0, (int) ceil(($expiresTs - time()) / 86400)),
        ];
    }

    private function safeSegment(string $id): string
    {
        return (string) preg_replace('/[^a-zA-Z0-9\-]/', '', $id);
    }

    private function generateUuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
