-- Additive trial schema. Existing actions never acquire a grant during the upgrade.
CREATE TABLE IF NOT EXISTS critical_reviews (
    id TEXT PRIMARY KEY,
    app_id TEXT NOT NULL,
    action_id TEXT NOT NULL REFERENCES actions(id) ON DELETE RESTRICT,
    revision INTEGER NOT NULL,
    owner_id TEXT NOT NULL,
    reviewer_id TEXT NOT NULL,
    membership_id TEXT NOT NULL,
    role_id TEXT NOT NULL,
    evidence_ref TEXT NOT NULL,
    granted_at INTEGER NOT NULL,
    expires_at INTEGER NOT NULL,
    state TEXT NOT NULL CHECK(state IN ('granted','revoked','resolved')),
    decision_hash TEXT NOT NULL DEFAULT '',
    CHECK(owner_id <> reviewer_id)
);
CREATE UNIQUE INDEX IF NOT EXISTS critical_nomination ON critical_reviews(action_id,evidence_ref);
CREATE UNIQUE INDEX IF NOT EXISTS unique_critical_grant ON critical_reviews(action_id) WHERE state='granted';
CREATE TABLE IF NOT EXISTS critical_origins (
    action_id TEXT PRIMARY KEY REFERENCES actions(id) ON DELETE RESTRICT
);
CREATE TABLE IF NOT EXISTS critical_owners (
    action_id TEXT NOT NULL REFERENCES actions(id) ON DELETE RESTRICT,
    owner_id TEXT NOT NULL,
    PRIMARY KEY(action_id, owner_id)
);
INSERT OR IGNORE INTO critical_owners(action_id,owner_id)
    SELECT id,owner_user_id FROM actions WHERE is_demo=0 AND COALESCE(owner_user_id,'')<>'';
