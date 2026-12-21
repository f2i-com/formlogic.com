-- Private host migration. Existing workspace grants cannot permit a handoff.
CREATE TABLE IF NOT EXISTS suite_handoff_grants (
    id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    suite_id VARCHAR(36) NOT NULL,
    route_id CHAR(4) NOT NULL,
    owner_id VARCHAR(36) NOT NULL,
    reviewer_id VARCHAR(36) NOT NULL,
    permission_code VARCHAR(64) NOT NULL,
    scope_json JSON NOT NULL,
    evidence_digest CHAR(64) NOT NULL,
    consent_digest CHAR(64) NOT NULL,
    granted_at BIGINT NOT NULL,
    expires_at BIGINT NOT NULL,
    revoked_at BIGINT NULL,
    CHECK (owner_id <> reviewer_id),
    CHECK (expires_at > granted_at),
    INDEX by_reviewer(suite_id,reviewer_id,route_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
