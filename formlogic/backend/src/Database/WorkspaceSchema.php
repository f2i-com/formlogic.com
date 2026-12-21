<?php

declare(strict_types=1);

namespace FormLogic\Database;

use PDO;

/**
 * Additive v2 (workspace plus suite orchestration). No cascading deletes. A restored project or missing app cannot
 * reactivate grants. Evidence survives revocation and app archival.
 */
final class WorkspaceSchema
{
    public const VERSION = 2;

    public static function tables(): array
    {
        return [
            'workspace_businesses' => "id VARCHAR(36) PRIMARY KEY, owner_id VARCHAR(36) NOT NULL,
                label VARCHAR(120) NOT NULL, created_at BIGINT NOT NULL, UNIQUE(owner_id,label)",
            'workspace_instances' => "app_id VARCHAR(36) PRIMARY KEY, business_id VARCHAR(36) NOT NULL,
                installation_id VARCHAR(64) NOT NULL, site VARCHAR(100) NOT NULL, enrolled_by VARCHAR(36) NOT NULL,
                enrolled_at BIGINT NOT NULL, UNIQUE(business_id,installation_id,app_id)",
            'workspace_links' => "id VARCHAR(36) PRIMARY KEY, business_id VARCHAR(36) NOT NULL,
                source_id VARCHAR(36) NOT NULL, destination_id VARCHAR(36) NOT NULL,
                recipe VARCHAR(32) NOT NULL, binding_key CHAR(64) NOT NULL, contract_version INT NOT NULL, revision INT NOT NULL,
                status VARCHAR(20) NOT NULL, approved_by VARCHAR(36) NOT NULL, approved_at BIGINT NOT NULL,
                digest CHAR(64) NOT NULL, policy_json TEXT NOT NULL, synced_at BIGINT NULL,
                UNIQUE(business_id,source_id,recipe,binding_key)",
            'workspace_mappings' => "link_id VARCHAR(36) NOT NULL, resource VARCHAR(32) NOT NULL,
                source_ref VARCHAR(100) NOT NULL, destination_ref VARCHAR(100) NOT NULL,
                external_key VARCHAR(120) NOT NULL, revision INT NOT NULL, PRIMARY KEY(link_id,resource,source_ref),
                UNIQUE(link_id,resource,external_key)",
            'workspace_grants' => "link_id VARCHAR(36) NOT NULL, actor VARCHAR(64) NOT NULL,
                operation VARCHAR(32) NOT NULL, fields_json TEXT NOT NULL, site VARCHAR(100) NOT NULL,
                revision INT NOT NULL, PRIMARY KEY(link_id,actor,operation)",
            'workspace_events' => "id CHAR(64) PRIMARY KEY, business_id VARCHAR(36) NOT NULL,
                link_id VARCHAR(36) NOT NULL, origin_id VARCHAR(36) NOT NULL, destination_id VARCHAR(36) NOT NULL,
                resource_id VARCHAR(100) NOT NULL, kind VARCHAR(40) NOT NULL, resource_version INT NOT NULL,
                contract_version INT NOT NULL, mapping_revision INT NOT NULL,
                actor VARCHAR(36) NOT NULL, approver VARCHAR(36) NULL,
                occurred_at BIGINT NOT NULL, correlation_id CHAR(64) NOT NULL, causation_id CHAR(64) NULL,
                payload_json TEXT NOT NULL, status VARCHAR(20) NOT NULL, receipt VARCHAR(100) NULL,
                failure_code VARCHAR(50) NULL, attempts INT NOT NULL DEFAULT 0, retry_at BIGINT NULL,
                UNIQUE(business_id,origin_id,destination_id,resource_id,kind)",
            'workspace_audit' => "id VARCHAR(36) PRIMARY KEY, link_id VARCHAR(36) NOT NULL,
                revision INT NOT NULL, actor VARCHAR(64) NOT NULL, action VARCHAR(50) NOT NULL,
                trace_id VARCHAR(64) NOT NULL, occurred_at BIGINT NOT NULL",
            'pilot_daily_counts' => "day_utc CHAR(10) NOT NULL, event_name VARCHAR(32) NOT NULL,
                hits BIGINT NOT NULL, PRIMARY KEY(day_utc,event_name)",
        ];
    }

    public static function ensure(PDO $db): void
    {
        $suffix = $db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
            ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
        foreach (self::tables() as $name => $body) {
            $db->exec("CREATE TABLE IF NOT EXISTS $name ($body)$suffix");
        }
        SuiteSchema::ensure($db);
    }
}
