-- Private C176. A receipt date never creates a plot link or a timestamp.
CREATE TABLE IF NOT EXISTS suite_plot_receipts (
    id TEXT PRIMARY KEY NOT NULL,
    app_id TEXT NOT NULL CHECK (length(trim(app_id))>0),
    code TEXT NOT NULL UNIQUE,
    site_id TEXT NOT NULL REFERENCES sites(id),
    site_version INTEGER NOT NULL CHECK (site_version>0),
    trip_id TEXT NOT NULL REFERENCES trips(id),
    trip_version INTEGER NOT NULL CHECK (trip_version>0),
    sample_id TEXT NOT NULL REFERENCES samples(id),
    sample_version INTEGER NOT NULL CHECK (sample_version>0),
    receipt_id TEXT NOT NULL REFERENCES receipts(id),
    receipt_version INTEGER NOT NULL CHECK (receipt_version>0),
    manifest_json TEXT NOT NULL CHECK (json_valid(manifest_json) AND json_array_length(manifest_json)>0),
    plot_code TEXT NOT NULL CHECK (length(plot_code) BETWEEN 1 AND 32 AND plot_code GLOB '[A-Z0-9]*' AND plot_code NOT GLOB '*[^A-Z0-9_-]*'),
    received_at TEXT NOT NULL CHECK (length(received_at)=20 AND julianday(received_at) IS NOT NULL),
    utc_offset_minutes INTEGER NOT NULL CHECK (typeof(utc_offset_minutes)='integer' AND utc_offset_minutes BETWEEN -720 AND 840),
    evidence_ref TEXT NOT NULL CHECK (length(trim(evidence_ref)) BETWEEN 1 AND 64),
    expires_at TEXT NOT NULL CHECK (length(expires_at)=20 AND julianday(expires_at) IS NOT NULL),
    version INTEGER NOT NULL DEFAULT 1,
    status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active','revoked')),
    created_by TEXT NOT NULL CHECK (length(trim(created_by))>0),
    created_at TEXT NOT NULL CHECK (julianday(created_at) IS NOT NULL),
    revoked_by TEXT NOT NULL DEFAULT '',
    revoked_at TEXT NOT NULL DEFAULT '',
    revocation_ref TEXT NOT NULL DEFAULT '',
    CHECK (received_at<=created_at AND created_at<expires_at),
    CHECK ((version=1 AND status='active' AND revoked_at='' AND revoked_by='' AND revocation_ref='')
        OR (version=2 AND status='revoked' AND revoked_at<>'' AND revoked_by<>'' AND revocation_ref<>''))
);

-- Explicit revocation is required before replacing any prior open evidence.
CREATE UNIQUE INDEX IF NOT EXISTS uq_suite_plot_receipt
    ON suite_plot_receipts(app_id,sample_id) WHERE status='active';

-- Only a complete, exact trip manifest linked to one recorded receipt qualifies.
-- Invalid, duplicate, unrecognised or absent receipt codes fail closed.
CREATE VIEW IF NOT EXISTS suite_eligible_receipts AS
    WITH verified AS (
        SELECT r.id receipt_id,r.version receipt_version,r.received_date,r.received_count,r.site_id,r.trip_id,
               CASE WHEN json_valid(r.received_codes_json) THEN r.received_codes_json ELSE '[]' END codes
        FROM receipts r
        WHERE r.status='recorded' AND r.is_demo=0 AND r.received_count>0
            AND r.missing_count=0 AND r.mismatched_count=0
            AND r.missing_codes_json='[]' AND r.unexpected_codes_json='[]'
            AND NOT EXISTS (SELECT 1 FROM receipts r2 WHERE r2.trip_id=r.trip_id
                AND r2.status='recorded' AND r2.id<>r.id)
    ),
    matched AS (
        SELECT v.receipt_id,c.id container_id,c.container_code,c.version container_version,
               s.id sample_id,s.version sample_version
        FROM verified v JOIN json_each(v.codes) j
            JOIN containers c ON c.trip_id=v.trip_id AND c.site_id=v.site_id AND c.received_receipt_id=v.receipt_id
                AND c.container_code COLLATE BINARY=j.value AND j.type='text'
            JOIN samples s ON s.id=c.sample_id AND s.trip_id=v.trip_id AND s.site_id=v.site_id
        WHERE c.status='active' AND c.custody_status='received' AND c.missing_flag=0 AND c.is_demo=0
            AND s.status='collected' AND s.is_demo=0 AND s.collected_date<=v.received_date
    ),
    manifests AS (
        SELECT receipt_id,count(DISTINCT container_id) num,
            json_group_array(json_object('container_id',container_id,'container_code',container_code,
                'container_version',container_version,'sample_id',sample_id,'sample_version',sample_version)) manifest_json
        FROM (SELECT * FROM matched ORDER BY receipt_id,container_code COLLATE BINARY)
        GROUP BY receipt_id
    )
    SELECT a.id site_id,a.site_code,a.name site_name,a.version site_version,
        t.id trip_id,t.version trip_version,s.id sample_id,s.sample_code,s.version sample_version,
        v.receipt_id,v.receipt_version,v.received_date,m.manifest_json
    FROM verified v
        JOIN sites a ON a.id=v.site_id
        JOIN trips t ON t.id=v.trip_id AND t.site_id=a.id
        JOIN manifests m ON m.receipt_id=v.receipt_id
        JOIN samples s ON s.trip_id=t.id AND s.site_id=a.id
    WHERE a.status='active' AND a.is_demo=0 AND t.status IN ('received','closed') AND t.is_demo=0
        AND v.received_date>=t.planned_date AND json_type(v.codes)='array'
        AND json_array_length(v.codes)=v.received_count AND v.received_count=m.num
        AND v.received_count=(SELECT count(*) FROM containers c WHERE c.trip_id=t.id OR c.received_receipt_id=v.receipt_id)
        AND EXISTS (SELECT 1 FROM matched x WHERE x.receipt_id=v.receipt_id AND x.sample_id=s.id)
        AND EXISTS (SELECT 1 FROM settings WHERE id=1 AND setup_completed=1);

-- Host consumers recheck trusted app_id, evidence id, revision and the exact destination plot.
CREATE VIEW IF NOT EXISTS suite_active_authorities AS
    SELECT r.id,r.app_id,r.code,x.site_id,x.site_code,x.site_name,x.site_version,
        x.trip_id,x.trip_version,x.sample_id,x.sample_code,x.sample_version,
        x.receipt_id,x.receipt_version,x.received_date,x.manifest_json,
        r.plot_code,r.received_at,r.utc_offset_minutes,r.evidence_ref,r.expires_at,
        r.version,r.status,r.created_by,r.created_at
    FROM suite_plot_receipts r JOIN suite_eligible_receipts x
        ON x.site_id=r.site_id AND x.site_version=r.site_version
        AND x.trip_id=r.trip_id AND x.trip_version=r.trip_version
        AND x.sample_id=r.sample_id AND x.sample_version=r.sample_version
        AND x.receipt_id=r.receipt_id AND x.receipt_version=r.receipt_version
        AND x.manifest_json=r.manifest_json
    WHERE r.status='active' AND r.version=1 AND r.revoked_at='' AND trim(r.evidence_ref)<>''
        AND julianday(r.received_at)<=julianday('now') AND julianday(r.expires_at)>julianday('now')
        AND date(r.received_at,r.utc_offset_minutes||' minutes')=x.received_date;
