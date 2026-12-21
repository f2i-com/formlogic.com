<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/** Sticky suspension. Unarchiving or starting a worker never revives old grants. */
final class WorkspaceLifecycle
{
    public static function suspend(PDO $db, ?string $app = null): int
    {
        // Rolling upgrades can deliver disabled code before the workspace schema.
        // A disabled installation with links must still suspend them on archive.
        if (!MiningContract::flags()['read'] && $db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
            && !$db->query("SELECT 1 FROM information_schema.tables
                WHERE table_schema=DATABASE() AND table_name='workspace_links'")->fetchColumn()) {
            return 0;
        }
        $own = !$db->inTransaction();
        if ($own) $db->beginTransaction();
        try {
            $where = $app === null ? '' : ' AND (source_id = ? OR destination_id = ?)';
            $links = $db->prepare("SELECT id, revision, approved_by FROM workspace_links
                WHERE status IN ('commands','read')$where ORDER BY id FOR UPDATE");
            $links->execute($app === null ? [] : [$app, $app]);
            $active = $links->fetchAll(PDO::FETCH_ASSOC);
            foreach ($active as $link) {
                $id = $link['id'];
                $db->prepare("UPDATE workspace_links SET status='paused',revision=revision+1 WHERE id=?")->execute([$id]);
                $db->prepare("UPDATE workspace_events SET status='held',failure_code='revalidation_required'
                    WHERE link_id=? AND status IN ('queued','failed','review','pending','accepted')")->execute([$id]);
                $db->prepare("DELETE FROM workspace_grants WHERE link_id=? AND NOT (actor=? AND operation='read')")
                    ->execute([$id,$link['approved_by']]);
                $db->prepare("INSERT INTO workspace_audit(id,link_id,revision,actor,action,trace_id,occurred_at)
                        VALUES(?,?,?,'@lifecycle',?,?,?)")
                    ->execute([bin2hex(random_bytes(16)),$id,$link['revision'],
                        $app === null ? 'operator_pause' : 'archive_pause',bin2hex(random_bytes(16)),time()]);
            }
            if ($own) $db->commit();
            return count($active);
        } catch (\Throwable $e) {
            if ($own && $db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }
}
