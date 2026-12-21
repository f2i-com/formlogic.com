# FL-208 proof-run authority for C260

This private guest candidate adds schema version 3 to Book Editing and Manuscript Delivery. It lets a verified FormLogic owner record approval for one print edition of one delivered book. A delivery or editorial approval by itself grants no print authority.

## Eligibility

The guest checks the delivered book version and the SHA-256 digest of the original final manifest. It reconstructs the manifest in chapter order from the locked chapters, their current deliveries and file checksums. Every chapter needs a current approved proofread pass tied to that exact delivery and file version. Unresolved queries, unfinished passes, a changed manuscript or an expired authority prevent release.

FL-208 can generate a placeholder hash from file metadata when a checksum is absent. The owner must check the original chapters and obtain actual checksums before final delivery. The existing **Replace file** endpoint accepts an explicit `file_sha256`. The authority handler rejects the guest’s two known metadata-only hash patterns. It does not receive or independently inspect file bytes. The owner verifies those and the edition, approval and print rights against the external signed evidence. A book already frozen with substitute hashes remains ineligible. The candidate cannot unlock or rewrite that book.

## Owner API

Use `POST /api/suite-authorities/C260` with the current book ID, version and digest, explicit print edition and proof references, the local signed authorisation reference, exact quantity and unit, UTC approval and expiry, and separate confirmations. The example is illustrative. Replace all identifiers, dates and the digest with verified values.

```json
{
  "book_id": "bk_0000000000000001",
  "book_version": 2,
  "manifest_sha256": "2ea6b8dc6f3e9073c99e7280a942441eaac821aeac582ecc3df5b16149b42348",
  "edition_ref": "ED-260",
  "proof_ref": "PROOF-260",
  "evidence_ref": "APPROVAL-260",
  "quantity": 5,
  "unit": "copies",
  "approved_at": "2026-12-18T09:00:00Z",
  "expires_at": "2027-01-18T09:00:00Z",
  "confirmed_manifest": true,
  "confirmed_edition": true,
  "confirmed_proof": true,
  "confirmed_quantity": true,
  "confirmed_private": true,
  "idempotency_key": "proof-260-1"
}
```

- The three references must be distinct local codes up to 64 characters. Start with a letter or digit and use only letters, digits, dots, slashes, hyphens and underscores. Do not include names, titles or document contents.
- Enter a whole number of copies between 1 and 1,000,000, matching FL-201's quantity range. Page counts, word counts and generic units cannot stand in for copies. No quantity is derived.
- Approval must be at or after delivery and no later than the SQLite UTC clock. Expiry must be future. Both are whole-second UTC timestamps. The private confirmation authorises only the scoped proposal.
- Both mutations need a unique `Idempotency-Key` header or `idempotency_key` body field. Use a 1–128 character code starting with a letter or digit and containing only letters, digits, dots, hyphens and underscores. Retrying a successful operation repeats no audit entry and checks current eligibility.
- A successful registration returns HTTP 201 with `authority` and `replayed`. `GET /api/suite-authorities/C260/{id}` returns the active decision, HTTP 409 for stale or expired evidence, or a minimal revoked status. The creating owner in the original installation is required. Shared demos, standalone identity and delegated staff cannot issue or use this authority.
- `POST /api/suite-authorities/C260/{id}/revoke` accepts `{"version":1,"idempotency_key":"revoke-260-1"}`. Revocation advances version 1 to 2 and closes that proof permanently. The owner can revoke a stale or expired authority. To replace it, revoke first and supply new proof and evidence references.

## FormLogic boundary

At every preview and decision, read `suite_active_authorities` scoped by `app_id`, `created_by`, `id` and `version`. Compare against the authenticated installation and owner every time. The SQLite runtime must support JSON functions. `suite_authority_files` holds local identity, version and checksum pointers. The view checks the original book, deliveries and proofread approvals and excludes expired and revoked decisions.

Only scoped references for `book_ref`, `edition_ref` and `proof_ref`, plus `quantity` and `unit`, can enter a C260 proposal. Files, author data, chapter titles, evidence codes, identity, manifest and commercial terms remain local. FormLogic must separately establish the target draft, authority, membership and independent review. This code cannot print, transfer a manuscript, create a job or change either application's operational records. External verification and prompt manual revocation remain the owner’s responsibility.

## Local tests

Run from the repository root with a staged public catalogue and a fresh disposable output path.

```sh
python -B scripts/suites/authorities/stage.py --catalogue .git/workspace/live7/catalogue --out .git/workspace/staged208-example --guest-only --only 208
```

The standard PHP test migrates a v2 in-memory database, verifies preservation, and exercises the normal book, chapter, delivery, pass and final-delivery handlers. It checks two chapters, rejection of metadata-only checksums, malformed or absent inputs, account and installation isolation, stale versions, current references, audit, retries and revocation. Rollback-only probes verify that changes to the manifest, file, proofread approval or setup close the view. It checks operational tables before and after authority decisions.

For the isolated host harness, use `acceptance.php <staged guest root> --fixture <appId> <db path>` with `APP_ENV=testing`. Both `WORKSPACE_TEST_ROOT` and `FL_SUITE_FIXTURE_ROOT` must identify the same disposable `fl-workspace-*` directory containing the fresh FL-208 database. Set `FL_SUITE_FIXTURE_OWNER` to the synthetic host owner. `FL_SUITE_FIXTURE_SITE` defaults to `Site A`. This mode seeds one chapter and leaves one active authority for five copies, expiring in 30 days. It prints JSON containing the test IDs, references, quantity, unit and expiry. An occupied installation is refused.
