-- Additive FL-229 schema v3. An award decision never updates the tender or its submission.
CREATE TABLE IF NOT EXISTS suite_authorities (
    id TEXT PRIMARY KEY NOT NULL,
    app_id TEXT NOT NULL CHECK (length(app_id) BETWEEN 1 AND 128),
    created_by TEXT NOT NULL CHECK (length(created_by) BETWEEN 1 AND 128),
    tender_id TEXT NOT NULL REFERENCES tenders(id),
    tender_version INTEGER NOT NULL CHECK (tender_version > 0),
    pack_id TEXT NOT NULL REFERENCES submission_packs(id),
    pack_version INTEGER NOT NULL CHECK (pack_version > 0),
    requirement_id TEXT NOT NULL REFERENCES requirements(id),
    requirement_version INTEGER NOT NULL CHECK (requirement_version > 0),
    award_ref TEXT NOT NULL COLLATE NOCASE CHECK (length(award_ref) BETWEEN 1 AND 64),
    evidence_ref TEXT NOT NULL COLLATE NOCASE CHECK (length(evidence_ref) BETWEEN 1 AND 64 AND evidence_ref <> award_ref),
    awarded_at TEXT NOT NULL,
    signed_at TEXT NOT NULL,
    delivery_date TEXT NOT NULL,
    created_at TEXT NOT NULL,
    version INTEGER NOT NULL DEFAULT 1,
    status TEXT NOT NULL DEFAULT 'active',
    revoked_at TEXT,
    revoked_by TEXT,
    CHECK (awarded_at <= signed_at AND signed_at <= created_at AND delivery_date > substr(created_at,1,10)),
    CHECK ((status = 'active' AND version = 1 AND revoked_at IS NULL AND revoked_by IS NULL)
        OR (status = 'revoked' AND version = 2 AND revoked_at IS NOT NULL AND length(revoked_by) > 0 AND revoked_by IS NOT NULL)),
    UNIQUE (app_id, requirement_id, evidence_ref)
);
CREATE UNIQUE INDEX IF NOT EXISTS suite_current_requirement
    ON suite_authorities(app_id, requirement_id) WHERE status = 'active';

-- Consumers must additionally bind app_id and created_by to the current installation and host owner.
CREATE VIEW IF NOT EXISTS suite_active_authorities AS
SELECT a.id, a.version, a.status, a.app_id, a.created_by, a.created_at,
       t.id AS tender_id, t.version AS tender_version, t.tender_code,
       p.id AS pack_id, p.version AS pack_version, p.pack_code,
       r.id AS requirement_id, r.version AS requirement_version, r.requirement_code,
       a.award_ref, a.evidence_ref, a.awarded_at, a.signed_at, a.delivery_date
FROM suite_authorities a
JOIN tenders t ON t.id = a.tender_id AND t.version = a.tender_version
JOIN submission_packs p ON p.id = a.pack_id AND p.tender_id = t.id AND p.version = a.pack_version
JOIN requirements r ON r.id = a.requirement_id AND r.tender_id = t.id AND r.version = a.requirement_version
LEFT JOIN attachments f ON f.id = r.approved_attachment_id AND f.requirement_id = r.id AND f.tender_id = t.id
WHERE a.status = 'active' AND a.version = 1 AND a.revoked_at IS NULL
  AND EXISTS (SELECT 1 FROM settings WHERE id = 'default' AND setup_completed = 1)
  AND t.is_demo = 0 AND t.status = 'submitted' AND length(trim(t.submitted_by)) > 0
  AND p.is_demo = 0 AND p.status = 'submitted' AND p.superseded_at IS NULL
  AND NOT EXISTS (SELECT 1 FROM submission_packs q WHERE q.tender_id = t.id AND q.id <> p.id
                    AND (q.pack_revision >= p.pack_revision OR q.status = 'submitted'))
  AND r.is_demo = 0 AND r.is_internal = 0 AND r.status = 'approved' AND length(trim(r.approved_by)) > 0
  AND EXISTS (SELECT 1 FROM reviews v WHERE v.requirement_id = r.id AND v.tender_id = t.id
              AND v.decision = 'approved' AND v.is_demo = 0 AND v.is_internal = 0
              AND v.reviewer_name = r.approved_by AND v.reviewed_at = r.approved_at
              AND v.attachment_id IS r.approved_attachment_id)
  AND ((r.requires_attachment = 0 AND r.approved_attachment_id IS NULL)
       OR (f.approval_status = 'approved' AND f.is_internal = 0 AND f.is_demo = 0
           AND f.approved_at = r.approved_at AND f.superseded_at IS NULL
           AND (f.expiry_date IS NULL OR f.expiry_date >= date('now'))))
  AND r.approved_at <= p.issued_at AND p.issued_at <= t.submitted_at AND t.submitted_at <= a.awarded_at
  AND r.approved_at = strftime('%Y-%m-%dT%H:%M:%SZ', r.approved_at, '+0 seconds')
  AND p.issued_at = strftime('%Y-%m-%dT%H:%M:%SZ', p.issued_at, '+0 seconds')
  AND t.submitted_at = strftime('%Y-%m-%dT%H:%M:%SZ', t.submitted_at, '+0 seconds')
  AND a.awarded_at = strftime('%Y-%m-%dT%H:%M:%SZ', a.awarded_at, '+0 seconds')
  AND a.signed_at = strftime('%Y-%m-%dT%H:%M:%SZ', a.signed_at, '+0 seconds')
  AND a.created_at <= strftime('%Y-%m-%dT%H:%M:%SZ','now')
  AND a.delivery_date = date(a.delivery_date, '+0 days') AND a.delivery_date > date('now')
  AND p.document_count = json_array_length(CASE WHEN json_valid(p.manifest_json) THEN p.manifest_json ELSE '[]' END)
  AND (SELECT count(*) FROM json_each(CASE WHEN json_valid(p.manifest_json) THEN p.manifest_json ELSE '[]' END) m
       WHERE json_extract(CASE WHEN m.type = 'object' THEN m.value ELSE '{}' END,'$.requirement_id') = r.id) = 1
  AND EXISTS (SELECT 1 FROM json_each(CASE WHEN json_valid(p.manifest_json) THEN p.manifest_json ELSE '[]' END) m
       WHERE CASE WHEN m.type = 'object' THEN
           json_extract(m.value,'$.requirement_id') = r.id
           AND json_extract(m.value,'$.requirement_code') = r.requirement_code
           AND json_extract(m.value,'$.clause_number') = r.clause_number
           AND json_extract(m.value,'$.submission_order') = r.submission_order
           AND json_extract(m.value,'$.schedule_code') = r.schedule_code
           AND json_extract(m.value,'$.section_name') = r.section_name
           AND json_extract(m.value,'$.title') = r.title
           AND json_extract(m.value,'$.approved_at') = r.approved_at
           AND json_extract(m.value,'$.approved_by') = r.approved_by
           AND json_extract(m.value,'$.attachment_id') IS r.approved_attachment_id
           AND json_extract(m.value,'$.revision_no') IS f.revision_no
           AND json_extract(m.value,'$.attachment_code') IS f.attachment_code
           ELSE 0 END);
