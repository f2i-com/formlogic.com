CREATE TABLE IF NOT EXISTS pickup_setup (
    id INTEGER PRIMARY KEY CHECK (id=1),
    site TEXT NOT NULL,
    version INTEGER NOT NULL DEFAULT 1,
    setup_completed INTEGER NOT NULL CHECK (setup_completed IN (0,1))
);
CREATE TABLE IF NOT EXISTS pickup_ready (
    order_id INTEGER PRIMARY KEY REFERENCES orders(id),
    version INTEGER NOT NULL,
    ready_at TEXT NOT NULL,
    site TEXT NOT NULL
);
