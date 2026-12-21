# FL-229 signed award evidence for C281

This private guest candidate adds schema version 3 to Tender Response and Submission Coordination. It records a FormLogic owner's attestation of an external signed award for one approved requirement in one submitted pack. A submitted bid alone gives no authority. The decision cannot submit, approve or alter a tender, requirement, attachment or pack. It cannot create an obligation or change FL-224.

## Owner API

Only an authenticated owner in the trusted FormLogic installation context may use these routes. A local standalone identity, a sandbox identity and ordinary staff cannot do so. The guest takes the actor and app ID from the host. It rejects caller-supplied ownership or unrelated fields. Each mutation requires a unique `Idempotency-Key` header or `idempotency_key` JSON field. Use 1–128 characters, starting with a letter or digit, followed by letters, digits, dots, hyphens or underscores.

Use `POST /api/suite-authorities/C281` after checking the signed award against the submitted pack and the contractual date. The following example uses illustrative IDs and dates. Obtain the post-submission versions from the guest before registering a decision.

```json
{
  "tender_id": "tnd-0000000000000001",
  "tender_version": 3,
  "pack_id": "pck-0000000000000002",
  "pack_version": 2,
  "requirement_id": "req-0000000000000003",
  "requirement_version": 3,
  "award_ref": "AWARD-281",
  "awarded_at": "2026-12-18T09:00:00Z",
  "evidence_ref": "SIGN-281",
  "signed_at": "2026-12-18T11:00:00Z",
  "delivery_date": "2027-01-20",
  "confirmed_award": true,
  "confirmed_signed": true,
  "confirmed_delivery": true,
  "idempotency_key": "award-281-1"
}
```

The owner checks the original issuing authority's decision, the signature and current validity of the signed agreement, and the binding contractual date for this exact requirement. Use two distinct local document references. Each accepts up to 64 characters using the key alphabet plus slash. Avoid names, notes and document contents. A tender code, receipt, requirement code or pack code cannot be substituted for either reference. Timestamps are UTC at whole-second precision. The award may occur only after or at submission, signature must follow or coincide with the award, and neither can be in the future. The contract date is an explicit calendar date and must be after the current UTC date. The guest never derives it from a bid deadline.

- Successful registration returns HTTP 201 with `authority` and `replayed`. The active authority starts at version 1. The installation and creating owner are bound to its identifier. Retrying the same key rechecks current eligibility. A changed payload returns a conflict.
- `GET /api/suite-authorities/C281/{id}` reads the decision. A current decision contains identifiers, versions, codes, evidence references and dates. A revoked decision returns only its ID, status and version. A stale submission returns HTTP 409. A different installation or owner cannot read the record.
- `POST /api/suite-authorities/C281/{id}/revoke` takes `{"version":1,"idempotency_key":"revoke-281-1"}`. The creating owner may revoke even if the underlying submission is stale. Revocation advances to version 2 and is final. Reusing a revoked evidence reference for the same requirement or replaying an earlier creation cannot restore it. A replacement requires fresh evidence and a separate decision.
- Malformed fields return HTTP 422. Changed versions, duplicate active grants and stale source evidence return HTTP 409. Neither successful retries nor denials add operational records.

## Host boundary and limitations

Read `suite_active_authorities` filtered by `app_id`, `created_by`, exact `id` and `version` at every preview and decision. Bind identity to the current installation and owner in FormLogic. Do not read authority directly from the history table. The view requires a configured installation, a submitted live tender, its sole latest submitted pack, an external approved requirement and a matching approval. It compares the selected requirement with the pack manifest, checks approval and attachment currency, verifies versions and excludes expired or revoked authority. No award is backfilled. The SQLite runtime must support JSON functions.

C281 may propose only the two scoped record references and `due_date` from `delivery_date`. Award codes, the signing reference, owner identities, prices, filenames, titles and the submitted manifest remain local. Host mapping, receipt, independent review and application permission checks remain separate. The external documents and signatures are verified by the owner. This extension has no signing provider or external revocation feed. If an external authorisation changes, the owner must revoke it. A transfer to a different owner blocks the prior owner's authority.

## Local tests

From the repository root, select a new disposable output path and a staged catalogue of the published packages.

```sh
python -B scripts/suites/authorities/stage.py --catalogue .git/workspace/live7/catalogue --out .git/workspace/staged229-example --guest-only --only 229
```

The standard test migrates an in-memory v2 database, preserves a pre-existing row and creates an approved submission through normal guest handlers. It tests denials, signed references, installation and user isolation, retry, revocation, a fresh replacement and rollback-only stale-data probes. Snapshots verify that recording and revoking evidence leave the existing guest business tables unchanged.

For a combined host check, `acceptance.php <staged guest root> --fixture <appId> <db path>` only accepts an existing, empty FL-229 installation inside a disposable `fl-workspace-*` test directory. Set `APP_ENV=testing`, both `WORKSPACE_TEST_ROOT` and `FL_SUITE_FIXTURE_ROOT` to that same directory, and `FL_SUITE_FIXTURE_OWNER` to the synthetic host owner. The site defaults to `Site A` and can be selected through `FL_SUITE_FIXTURE_SITE`. The fixture leaves one active decision and outputs its ID, version, installation, owner, source IDs and test references as JSON. It refuses an occupied database. No test requires a customer database or production service.
