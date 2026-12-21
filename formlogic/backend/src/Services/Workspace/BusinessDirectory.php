<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use PDO;

/** Only the owning account may operate the business-wide control. No guest rows. */
trait BusinessDirectory
{
    private function directory(string $app, string $actor, array $in, bool $pause): array
    {
        $this->app($app, $actor);
        $business = self::input($in, 'business');
        $company = $this->one('SELECT id,label FROM workspace_businesses WHERE id=? AND owner_id=? FOR UPDATE',
            [$business,$actor]);
        PolicyFailure::check($company && $company['id'] === $business);
        // Enrolment and global pause take the same business lock. Bind the pause to
        // the complete active set, even when the owner is on a later page.
        $active = $this->sql("SELECT id,revision,status FROM workspace_links
            WHERE business_id=? AND approved_by=? AND status IN ('read','commands') ORDER BY id FOR UPDATE",
            [$business,$actor])->fetchAll(PDO::FETCH_ASSOC);
        $digest = hash_hmac('sha256', MiningContract::canonical([$business,$actor,$active]), MiningContract::epoch());
        if ($pause) {
            PolicyFailure::check($active && hash_equals($digest, self::input($in, 'confirm')), 'stale_preview', 409);
            foreach ($active as $link) $this->stopLink($link, $actor,'paused');
            return ['paused'=>count($active)];
        }
        $scope = "business/$business/$actor";
        $after = self::decodeCursor($scope, $in['cursor'] ?? '');
        $rows = $this->sql("SELECT l.id,l.recipe,l.status,l.revision,l.source_id AS source,l.destination_id AS destination,
                l.synced_at AS syncedAt,l.approved_at AS approvedAt,s.name AS sourceName,d.name AS destinationName,
                i.site,JSON_EXTRACT(l.policy_json,'$.expiresAt') AS expiresAt
            FROM workspace_links l JOIN apps s ON s.id=l.source_id JOIN apps d ON d.id=l.destination_id
            JOIN workspace_instances i ON i.app_id=s.id AND i.business_id=l.business_id
            JOIN workspace_instances j ON j.app_id=d.id AND j.business_id=l.business_id AND j.site=i.site
            WHERE l.business_id=? AND l.approved_by=? AND s.owner_id=? AND d.owner_id=? AND l.id>?
            ORDER BY l.id LIMIT 51", [$business,$actor,$actor,$actor,$after])->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['revision'] = (int)$row['revision'];
            $row['expiresAt'] = is_numeric($row['expiresAt']) ? (int)$row['expiresAt'] : null;
            if (in_array($row['status'],['read','commands'],true)) {
                try {
                    $link = $this->one('SELECT * FROM workspace_links WHERE id=?',[$row['id']]);
                    $this->authorise($link,$actor,'read');
                } catch (\Throwable) {
                    $row['status'] = $row['expiresAt'] && $row['expiresAt']<=time() ? 'expired' : 'incompatible';
                }
            }
        }
        unset($row);
        return self::page($scope,$rows) + ['active'=>count($active),'digest'=>$digest,'label'=>$company['label']];
    }

    private function stopLink(array $link, string $actor, string $state): void
    {
        $id = $link['id'];
        $this->sql('UPDATE workspace_links SET status=?,revision=revision+1 WHERE id=?',[$state,$id]);
        $this->sql("UPDATE workspace_events SET status='held',failure_code=? WHERE link_id=? AND status IN ('queued','failed','review','pending','accepted')",[$state,$id]);
        $this->sql("DELETE FROM workspace_grants WHERE link_id=? AND NOT (actor=? AND operation='read')",[$id,$actor]);
        $this->audit($link,$actor,$state);
    }
}
