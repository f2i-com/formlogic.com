CREATE TABLE IF NOT EXISTS workspace_fault_codes (
    code TEXT PRIMARY KEY,
    active INTEGER NOT NULL CHECK (active IN (0,1)),
    version INTEGER NOT NULL CHECK (version > 0)
);

CREATE TABLE IF NOT EXISTS workspace_assessments (
    event_id TEXT PRIMARY KEY,
    command_hash TEXT NOT NULL,
    machine_id TEXT NOT NULL REFERENCES machines(id),
    component_id TEXT NOT NULL REFERENCES components(id),
    fitment_id TEXT NOT NULL UNIQUE REFERENCES fitments(id),
    fault_code TEXT REFERENCES workspace_fault_codes(code),
    rebuild_id TEXT NOT NULL UNIQUE REFERENCES rebuilds(id),
    recorded_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS workspace_rebuild_completions (
    rebuild_id TEXT PRIMARY KEY REFERENCES workspace_assessments(rebuild_id),
    completed_day TEXT NOT NULL,
    recorded_at TEXT NOT NULL,
    version INTEGER NOT NULL
);
