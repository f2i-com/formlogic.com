-- Original business tables stay untouched. A scoped release is single use per claim.
CREATE TABLE suite_handoff_releases (
    id TEXT PRIMARY KEY NOT NULL,
    route TEXT NOT NULL,
    owner TEXT NOT NULL,
    app TEXT NOT NULL,
    receiver TEXT NOT NULL,
    source_key TEXT NOT NULL,
    claim TEXT NOT NULL,
    evidence TEXT NOT NULL,
    supplement TEXT NOT NULL,
    snapshot TEXT NOT NULL,
    created INTEGER NOT NULL,
    expires INTEGER NOT NULL CHECK (expires > created),
    UNIQUE(route,claim),
    UNIQUE(route,evidence),
    CHECK (app <> receiver)
);
CREATE TABLE suite_handoff_withdrawals (
    release_id TEXT PRIMARY KEY NOT NULL REFERENCES suite_handoff_releases(id),
    actor TEXT NOT NULL,
    withdrawn INTEGER NOT NULL
);
-- The recipient stores only an opaque reference and a verifiable review receipt.
-- Values and scope must always be resolved again at the FormLogic host.
CREATE TABLE suite_handoff_inbox (
    id TEXT PRIMARY KEY NOT NULL,
    route TEXT NOT NULL,
    app TEXT NOT NULL,
    reviewer TEXT NOT NULL,
    owner TEXT NOT NULL,
    target_key TEXT NOT NULL,
    purpose TEXT NOT NULL,
    created INTEGER NOT NULL,
    expires INTEGER NOT NULL,
    proof TEXT NOT NULL,
    CHECK (reviewer <> owner AND expires > created)
);
CREATE TABLE suite_handoff_decisions (
    receipt TEXT PRIMARY KEY NOT NULL REFERENCES suite_handoff_inbox(id),
    actor TEXT NOT NULL,
    outcome TEXT NOT NULL CHECK (outcome IN ('reviewed','rejected')),
    decided INTEGER NOT NULL,
    proof TEXT NOT NULL
);
