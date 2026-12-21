-- FL-208 v3. Explicit authorisation for one edition and one proposed proof run.
CREATE TABLE IF NOT EXISTS suite_authorities (
    id TEXT PRIMARY KEY NOT NULL,
    app_id TEXT NOT NULL CHECK (length(app_id) BETWEEN 1 AND 128),
    created_by TEXT NOT NULL CHECK (length(created_by) BETWEEN 1 AND 128),
    book_id TEXT NOT NULL REFERENCES books(id),
    book_version INTEGER NOT NULL CHECK (book_version >= 1),
    manifest_sha256 TEXT NOT NULL CHECK (length(manifest_sha256) = 64),
    edition_ref TEXT NOT NULL COLLATE NOCASE CHECK (length(edition_ref) BETWEEN 1 AND 64),
    proof_ref TEXT NOT NULL COLLATE NOCASE CHECK (length(proof_ref) BETWEEN 1 AND 64),
    evidence_ref TEXT NOT NULL COLLATE NOCASE CHECK (length(evidence_ref) BETWEEN 1 AND 64),
    quantity INTEGER NOT NULL CHECK (typeof(quantity) = 'integer' AND quantity BETWEEN 1 AND 1000000),
    unit TEXT NOT NULL CHECK (unit = 'copies'),
    approved_at TEXT NOT NULL,
    expires_at TEXT NOT NULL,
    created_at TEXT NOT NULL,
    version INTEGER NOT NULL DEFAULT 1,
    status TEXT NOT NULL DEFAULT 'active',
    revoked_at TEXT,
    revoked_by TEXT,
    CHECK (edition_ref <> proof_ref AND evidence_ref <> proof_ref AND evidence_ref <> edition_ref),
    CHECK (approved_at <= created_at AND created_at < expires_at),
    CHECK ((status = 'active' AND version = 1 AND revoked_at IS NULL AND revoked_by IS NULL)
        OR (status = 'revoked' AND version = 2 AND revoked_at IS NOT NULL AND revoked_by IS NOT NULL AND length(revoked_by) > 0)),
    UNIQUE (app_id, proof_ref),
    UNIQUE (app_id, evidence_ref)
);
CREATE UNIQUE INDEX IF NOT EXISTS suite_current_edition
    ON suite_authorities(app_id,book_id,edition_ref) WHERE status = 'active';

-- Retain exact pointers and checksums locally. No manuscript text or author details are copied.
CREATE TABLE IF NOT EXISTS suite_authority_files (
    authority_id TEXT NOT NULL REFERENCES suite_authorities(id),
    chapter_id TEXT NOT NULL REFERENCES chapters(id),
    chapter_version INTEGER NOT NULL,
    delivery_id TEXT NOT NULL REFERENCES deliveries(id),
    delivery_version INTEGER NOT NULL,
    file_sha256 TEXT NOT NULL CHECK (length(file_sha256) = 64),
    proofread_id TEXT NOT NULL REFERENCES passes(id),
    proofread_version INTEGER NOT NULL,
    PRIMARY KEY (authority_id,chapter_id)
);

-- Bind app_id and created_by to the current installation and owner before using this view.
CREATE VIEW IF NOT EXISTS suite_active_authorities AS
SELECT a.id, a.version, a.status, a.app_id, a.created_by, a.created_at,
       a.book_id, a.book_version, b.book_code, a.manifest_sha256, a.edition_ref, a.proof_ref,
       a.evidence_ref, a.quantity, a.unit, a.approved_at, a.expires_at
FROM suite_authorities a JOIN books b ON b.id = a.book_id AND b.version = a.book_version
WHERE a.status = 'active' AND a.revoked_at IS NULL AND a.version = 1
  AND EXISTS (SELECT 1 FROM settings WHERE id = 1 AND setup_completed = 1)
  AND b.is_demo = 0 AND b.status = 'delivered' AND b.final_manifest_sha256 = a.manifest_sha256
  AND b.delivered_at = strftime('%Y-%m-%dT%H:%M:%SZ',b.delivered_at,'+0 seconds')
  AND b.delivered_at <= a.approved_at AND a.created_at <= strftime('%Y-%m-%dT%H:%M:%SZ','now')
  AND a.expires_at > strftime('%Y-%m-%dT%H:%M:%SZ','now')
  AND NOT EXISTS (SELECT 1 FROM queries q WHERE q.book_id=b.id AND q.status IN ('open','answered'))
  AND NOT EXISTS (SELECT 1 FROM passes p JOIN chapters c ON c.id=p.chapter_id
                  WHERE p.book_id=b.id AND c.status<>'archived' AND p.status NOT IN ('approved','archived'))
  AND EXISTS (SELECT 1 FROM suite_authority_files f WHERE f.authority_id=a.id)
  AND (SELECT COUNT(*) FROM chapters c WHERE c.book_id=b.id AND c.status<>'archived')
      = (SELECT COUNT(*) FROM suite_authority_files f WHERE f.authority_id=a.id)
  AND NOT EXISTS (
      SELECT 1 FROM suite_authority_files f WHERE f.authority_id = a.id AND NOT EXISTS (
          SELECT 1 FROM chapters c
          JOIN deliveries d ON d.id=c.current_delivery_id AND d.chapter_id=c.id AND d.book_id=c.book_id
          JOIN passes p ON p.id=f.proofread_id AND p.chapter_id=c.id AND p.book_id=c.book_id
          WHERE c.id=f.chapter_id AND c.version=f.chapter_version AND c.book_id=b.id
            AND c.is_demo=0 AND c.status='locked' AND c.current_version_no=d.version_no
            AND d.id=f.delivery_id AND d.version=f.delivery_version AND d.status='current' AND d.is_demo=0
            AND d.file_sha256=f.file_sha256 AND d.word_count=c.word_count
            AND NOT EXISTS (SELECT 1 FROM deliveries other WHERE other.chapter_id=c.id AND other.id<>d.id
                            AND (other.status='current' OR other.version_no>d.version_no))
            AND p.version=f.proofread_version AND p.is_demo=0 AND p.pass_type='proofread' AND p.status='approved'
            AND p.reviewed_delivery_id=d.id AND p.reviewed_version_no=d.version_no
            AND p.approved_at=strftime('%Y-%m-%dT%H:%M:%SZ',p.approved_at,'+0 seconds')
            AND p.approved_at<=b.delivered_at
      )
  )
  -- Reconstruct the guest's ordered, immutable final manifest from the current chapter files.
  AND b.final_manifest_json = (
      SELECT json_group_array(json_object(
          'chapter_number', chapter_number, 'chapter_code', chapter_code, 'title', title,
          'version_no', current_version_no, 'file_name', file_name, 'file_sha256', file_sha256,
          'word_count', word_count, 'supplied_date', supplied_date))
      FROM (
          SELECT c.chapter_number, c.chapter_code, c.title, c.current_version_no,
                 d.file_name, d.file_sha256, c.word_count, d.supplied_date
          FROM chapters c JOIN deliveries d ON d.id=c.current_delivery_id
          WHERE c.book_id=b.id AND c.status<>'archived'
          ORDER BY c.chapter_number
      )
  );
