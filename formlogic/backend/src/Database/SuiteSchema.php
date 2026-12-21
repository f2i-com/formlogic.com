<?php
declare(strict_types=1);
namespace FormLogic\Database;

use PDO;

/** Additive. App UUIDs and receipts deliberately survive trash and detach. */
final class SuiteSchema
{
    public static function tables(): array
    {
        return [
            'suite_releases' => "id CHAR(64) PRIMARY KEY, revision VARCHAR(32) NOT NULL,
                catalogue_revision CHAR(64) NOT NULL, contracts_json TEXT NOT NULL,
                state VARCHAR(20) NOT NULL, created_at BIGINT NOT NULL",
            'suite_installations' => "id VARCHAR(36) PRIMARY KEY, business_id VARCHAR(36) NOT NULL,
                owner_id VARCHAR(36) NOT NULL, site VARCHAR(100) NOT NULL, instance_key VARCHAR(64) NOT NULL,
                release_id CHAR(64) NOT NULL, slug VARCHAR(80) NOT NULL, name VARCHAR(180) NOT NULL,
                selection_json TEXT NOT NULL, home_id VARCHAR(64) NOT NULL, folder_id VARCHAR(36),
                revision INT NOT NULL, state VARCHAR(24) NOT NULL, updated_at BIGINT NOT NULL,
                UNIQUE(business_id, site, instance_key), FOREIGN KEY(business_id) REFERENCES workspace_businesses(id),
                FOREIGN KEY(release_id) REFERENCES suite_releases(id)",
            'suite_plans' => "id VARCHAR(36) PRIMARY KEY, owner_id VARCHAR(36) NOT NULL,
                release_id CHAR(64) NOT NULL, target CHAR(64) NOT NULL, digest CHAR(64) NOT NULL,
                request_json TEXT NOT NULL, plan_json MEDIUMTEXT NOT NULL, created_at BIGINT NOT NULL,
                expires_at BIGINT NOT NULL, state VARCHAR(20) NOT NULL,
                FOREIGN KEY(release_id) REFERENCES suite_releases(id)",
            'suite_jobs' => "id VARCHAR(36) PRIMARY KEY, owner_id VARCHAR(36) NOT NULL,
                target CHAR(64) NOT NULL, active_target CHAR(64) UNIQUE, request_key CHAR(64) NOT NULL,
                digest CHAR(64) NOT NULL, plan_id VARCHAR(36) NOT NULL UNIQUE, suite_id VARCHAR(36),
                name VARCHAR(180) NOT NULL, state VARCHAR(24) NOT NULL, reason VARCHAR(96),
                epoch INT NOT NULL DEFAULT 0, lease_until BIGINT NOT NULL DEFAULT 0,
                retry_at BIGINT NOT NULL DEFAULT 0, cancel_requested INT NOT NULL DEFAULT 0,
                created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL,
                UNIQUE(owner_id,target,request_key), FOREIGN KEY(plan_id) REFERENCES suite_plans(id),
                FOREIGN KEY(suite_id) REFERENCES suite_installations(id)",
            'suite_steps' => "job_id VARCHAR(36) NOT NULL, step_key VARCHAR(80) NOT NULL, position INT NOT NULL,
                token CHAR(64) NOT NULL UNIQUE, state VARCHAR(24) NOT NULL, attempts INT NOT NULL DEFAULT 0,
                result_json TEXT, reason VARCHAR(96), started_at BIGINT, finished_at BIGINT, duration_ms INT,
                PRIMARY KEY(job_id,step_key), UNIQUE(job_id,position), FOREIGN KEY(job_id) REFERENCES suite_jobs(id)",
            'suite_import_receipts' => "token_hash CHAR(64) PRIMARY KEY, digest CHAR(64) NOT NULL,
                actor VARCHAR(36) NOT NULL, business_id VARCHAR(36) NOT NULL, site VARCHAR(100) NOT NULL,
                installation_id VARCHAR(64) NOT NULL UNIQUE, app_id VARCHAR(36) NOT NULL, created_at BIGINT NOT NULL,
                FOREIGN KEY(business_id) REFERENCES workspace_businesses(id)",
            'suite_app_refs' => "suite_id VARCHAR(36) NOT NULL, logical_id VARCHAR(100) NOT NULL,
                app_id VARCHAR(36) NOT NULL, installation_id VARCHAR(64) NOT NULL, version VARCHAR(64) NOT NULL,
                created_here INT NOT NULL, selected_by TEXT NOT NULL, PRIMARY KEY(suite_id,logical_id),
                UNIQUE(suite_id,app_id), FOREIGN KEY(suite_id) REFERENCES suite_installations(id)",
            'suite_route_refs' => "suite_id VARCHAR(36) NOT NULL, route_id VARCHAR(16) NOT NULL,
                source_id VARCHAR(36) NOT NULL, destination_id VARCHAR(36) NOT NULL, site VARCHAR(100) NOT NULL,
                adapter_revision VARCHAR(64) NOT NULL, mapping_digest CHAR(64) NOT NULL, selected_by TEXT NOT NULL,
                state VARCHAR(24) NOT NULL, reason VARCHAR(160), link_id VARCHAR(36), link_revision INT,
                owns_link INT NOT NULL DEFAULT 0, PRIMARY KEY(suite_id,route_id),
                FOREIGN KEY(suite_id) REFERENCES suite_installations(id)",
        ];
    }

    public static function ensure(PDO $db): void
    {
        $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
        $indexes = [
            'suite_jobs' => ['due'=>'state,retry_at,lease_until', 'owner'=>'owner_id,updated_at'],
            'suite_installations' => ['owner'=>'owner_id,state'],
            'suite_plans' => ['expiry'=>'owner_id,state,expires_at'],
            'suite_app_refs' => ['instance'=>'app_id,installation_id'],
            'suite_route_refs' => ['link'=>'link_id,state', 'endpoints'=>'source_id,destination_id,site'],
        ];
        foreach (self::tables() as $name => $body) {
            if ($mysql) {
                foreach ($indexes[$name] ?? [] as $key=>$columns) $body .= ", INDEX idx_$key ($columns)";
            }
            $db->exec("CREATE TABLE IF NOT EXISTS $name ($body)$suffix");
            if (!$mysql) {
                foreach ($indexes[$name] ?? [] as $key=>$columns) {
                    $db->exec("CREATE INDEX IF NOT EXISTS idx_{$name}_$key ON $name ($columns)");
                }
            }
        }
    }
}
