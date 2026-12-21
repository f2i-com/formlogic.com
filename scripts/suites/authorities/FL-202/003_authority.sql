-- Explicit owner-recorded print permissions. No existing selection acquires a release.
CREATE TABLE IF NOT EXISTS suite_print_releases (
    id TEXT PRIMARY KEY NOT NULL,
    app_id TEXT NOT NULL CHECK (length(trim(app_id))>0),
    code TEXT NOT NULL UNIQUE,
    selection_id TEXT NOT NULL REFERENCES selections(id),
    selection_version INTEGER NOT NULL CHECK (selection_version>0),
    gallery_id TEXT NOT NULL REFERENCES galleries(id),
    gallery_version INTEGER NOT NULL CHECK (gallery_version>0),
    preview_id TEXT NOT NULL REFERENCES previews(id),
    preview_version INTEGER NOT NULL CHECK (preview_version>0),
    session_id TEXT NOT NULL REFERENCES sessions(id),
    session_version INTEGER NOT NULL CHECK (session_version>0),
    print_size TEXT NOT NULL,
    width_mm INTEGER NOT NULL,
    height_mm INTEGER NOT NULL,
    quantity INTEGER NOT NULL CHECK (typeof(quantity)='integer' AND quantity BETWEEN 1 AND 10000),
    unit TEXT NOT NULL CHECK (unit='prints'),
    evidence_ref TEXT NOT NULL CHECK (length(trim(evidence_ref)) BETWEEN 1 AND 64),
    expires_at TEXT NOT NULL CHECK (length(expires_at)=20 AND julianday(expires_at) IS NOT NULL),
    version INTEGER NOT NULL DEFAULT 1,
    status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active','revoked')),
    created_by TEXT NOT NULL CHECK (length(trim(created_by))>0),
    created_at TEXT NOT NULL CHECK (julianday(created_at) IS NOT NULL),
    revoked_by TEXT NOT NULL DEFAULT '',
    revoked_at TEXT NOT NULL DEFAULT '',
    revocation_ref TEXT NOT NULL DEFAULT '',
    CHECK (expires_at>created_at),
    CHECK ((print_size='A5' AND width_mm=148 AND height_mm=210)
        OR (print_size='A4' AND width_mm=210 AND height_mm=297)
        OR (print_size='A3' AND width_mm=297 AND height_mm=420)
        OR (print_size='100x150mm' AND width_mm=100 AND height_mm=150)
        OR (print_size='200x300mm' AND width_mm=200 AND height_mm=300)),
    CHECK ((version=1 AND status='active' AND revoked_at='' AND revoked_by='' AND revocation_ref='')
        OR (version=2 AND status='revoked' AND revoked_at<>'' AND revoked_by<>'' AND revocation_ref<>''))
);

-- Expired or superseded evidence must be explicitly revoked before replacement.
CREATE UNIQUE INDEX IF NOT EXISTS uq_suite_print_release
    ON suite_print_releases(app_id,selection_id) WHERE status='active';

CREATE VIEW IF NOT EXISTS suite_eligible_selections AS
    SELECT s.id selection_id,s.version selection_version,s.selection_code,
           g.id gallery_id,g.version gallery_version,
           p.id preview_id,p.version preview_version,
           a.id session_id,a.version session_version
    FROM selections s JOIN galleries g ON g.id=s.gallery_id
        JOIN previews p ON p.id=s.preview_id AND p.gallery_id=g.id
        JOIN sessions a ON a.id=g.session_id
    WHERE s.status='active' AND s.selection_tier='extra' AND s.approval_status='approved'
        AND s.approved_at<>'' AND g.status IN ('locked','delivered') AND g.locked_at<>''
        AND g.extra_pending_count=0 AND p.status='active' AND a.status IN ('editing','delivered')
        AND s.is_demo=0 AND g.is_demo=0 AND p.is_demo=0 AND a.is_demo=0
        AND EXISTS (SELECT 1 FROM settings WHERE id=1 AND setup_completed=1);

-- Consumers must still scope by the trusted host app_id and exact release id/version.
CREATE VIEW IF NOT EXISTS suite_active_authorities AS
    SELECT r.id,r.app_id,r.code,r.selection_id,x.selection_code,r.selection_version,r.gallery_id,r.gallery_version,
        r.preview_id,r.preview_version,r.session_id,r.session_version,r.print_size,r.width_mm,r.height_mm,
        r.quantity,r.unit,r.evidence_ref,r.expires_at,r.version,r.status,r.created_by,r.created_at
    FROM suite_print_releases r JOIN suite_eligible_selections x
        ON x.selection_id=r.selection_id AND x.selection_version=r.selection_version
        AND x.gallery_id=r.gallery_id AND x.gallery_version=r.gallery_version
        AND x.preview_id=r.preview_id AND x.preview_version=r.preview_version
        AND x.session_id=r.session_id AND x.session_version=r.session_version
    WHERE r.status='active' AND r.version=1 AND r.revoked_at='' AND trim(r.evidence_ref)<>''
        AND julianday(r.expires_at)>julianday('now');
