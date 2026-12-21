-- Private C075 source extension only. A decision never changes the native reservation.
-- Keep immutable snapshots even when an underlying job or load is later removed.
CREATE TABLE IF NOT EXISTS van_route_receipts (
    id INTEGER PRIMARY KEY,
    app_id TEXT NOT NULL CHECK (app_id <> ''),
    actor_id TEXT NOT NULL CHECK (actor_id <> ''),
    request_key TEXT NOT NULL CHECK (length(request_key) BETWEEN 8 AND 96),
    request_hash TEXT NOT NULL CHECK (length(request_hash) = 64),
    action TEXT NOT NULL CHECK (action IN ('assign', 'withdraw')),
    version INTEGER NOT NULL CHECK (version >= 1),
    load_id TEXT NOT NULL,
    load_version INTEGER NOT NULL CHECK (load_version >= 1),
    job_id TEXT NOT NULL,
    job_version INTEGER NOT NULL CHECK (job_version >= 1),
    part_id TEXT NOT NULL,
    part_version INTEGER NOT NULL CHECK (part_version >= 1),
    van_id TEXT NOT NULL,
    van_version INTEGER NOT NULL CHECK (van_version >= 1),
    vehicle_version INTEGER NOT NULL CHECK (vehicle_version >= 1),
    service_date TEXT NOT NULL,
    quantity INTEGER NOT NULL CHECK (quantity BETWEEN 1 AND 10),
    sku TEXT NOT NULL CHECK (sku <> ''),
    route_ref TEXT NOT NULL CHECK (length(route_ref) BETWEEN 1 AND 64),
    unit TEXT NOT NULL CHECK (unit = 'pane'),
    recorded_at TEXT NOT NULL,
    UNIQUE (app_id, request_key),
    UNIQUE (load_id, version)
);

-- Match FL-045's active reservation and per-day capacity rules. Only a single
-- pre-pick, live reservation for this job is eligible for a warehouse proposal.
CREATE VIEW IF NOT EXISTS suite_reserved_loads AS
SELECT l.id AS load_id, l.version AS load_version, j.id AS job_id, j.version AS job_version,
       p.id AS part_id, p.version AS part_version, v.id AS van_id, v.version AS van_version,
       c.version AS vehicle_version, l.service_date, l.qty_reserved AS quantity, p.part_sku AS sku
FROM van_loads l
JOIN jobs j ON j.id = l.job_id AND j.van_id = l.van_id AND j.part_id = l.part_id
    AND j.scheduled_date = l.service_date AND j.owner_user_id = l.owner_user_id
JOIN vehicles c ON c.id = j.vehicle_id AND c.owner_user_id = j.owner_user_id
JOIN parts p ON p.id = l.part_id
JOIN vans v ON v.id = l.van_id
WHERE l.status = 'reserved' AND j.status = 'reserved' AND l.picked_at = '' AND l.released_at = ''
  AND l.fitted_at = '' AND p.status = 'active' AND v.status = 'active' AND c.status = 'active'
  AND l.is_demo = 0 AND j.is_demo = 0 AND p.is_demo = 0 AND v.is_demo = 0 AND c.is_demo = 0
  AND l.version >= 1 AND j.version >= 1 AND p.version >= 1 AND v.version >= 1 AND c.version >= 1
  AND p.part_sku <> '' AND typeof(l.qty_reserved) = 'integer' AND l.qty_reserved BETWEEN 1 AND 10
  AND NOT EXISTS (SELECT 1 FROM van_loads x WHERE x.job_id = j.id AND x.id <> l.id
                  AND x.status IN ('reserved', 'picked_on_van'))
  AND p.qty_on_hand >= (SELECT SUM(x.qty_reserved) FROM van_loads x
                        WHERE x.part_id = p.id AND x.status IN ('reserved', 'picked_on_van'))
  AND v.rack_capacity_panes >= (SELECT SUM(x.qty_reserved) FROM van_loads x
                                WHERE x.van_id = v.id AND x.service_date = l.service_date
                                  AND x.status IN ('reserved', 'picked_on_van'));

-- Re-evaluate the latest decision and source versions on every read. Never
-- fall back to an older approval after withdrawal, reassignment or drift.
CREATE VIEW IF NOT EXISTS suite_active_authorities AS
SELECT r.id, r.version, r.app_id, r.actor_id, r.action, r.recorded_at, r.route_ref, r.unit, s.*
FROM van_route_receipts r
JOIN suite_reserved_loads s ON s.load_id = r.load_id AND s.load_version = r.load_version
    AND s.job_id = r.job_id AND s.job_version = r.job_version
    AND s.part_id = r.part_id AND s.part_version = r.part_version
    AND s.van_id = r.van_id AND s.van_version = r.van_version
    AND s.vehicle_version = r.vehicle_version AND s.sku = r.sku
    AND s.quantity = r.quantity AND s.service_date = r.service_date
WHERE r.action = 'assign' AND NOT EXISTS (
    SELECT 1 FROM van_route_receipts n WHERE n.load_id = r.load_id AND n.version > r.version
);
