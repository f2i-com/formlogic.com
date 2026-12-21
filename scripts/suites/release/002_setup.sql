-- Apply after handoffs/001_grants.sql. The immutable consent stays in suite_handoff_grants.
CREATE TABLE IF NOT EXISTS suite_setup_requests (
    id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    suite_id VARCHAR(36) NOT NULL,
    route_id CHAR(4) NOT NULL,
    owner_id VARCHAR(36) NOT NULL,
    source_id VARCHAR(36) NOT NULL,
    destination_id VARCHAR(36) NOT NULL,
    source_key VARCHAR(128) NOT NULL,
    release_key VARCHAR(128) NULL,
    release_version BIGINT NULL,
    evidence_ref VARCHAR(64) NOT NULL,
    consent CHAR(64) NOT NULL,
    kind VARCHAR(12) NOT NULL,
    state VARCHAR(16) NOT NULL,
    created_at BIGINT NOT NULL,
    expires_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    UNIQUE KEY owner_consent(owner_id,consent),
    INDEX recent(suite_id,route_id,owner_id,created_at),
    INDEX by_release(source_id,route_id,release_key),
    CHECK (expires_at > created_at),
    CHECK (state IN ('preparing','released','granted','sent','withdrawing','revoked','failed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
