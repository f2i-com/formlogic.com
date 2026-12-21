# C176 · Plot-specific receipt evidence

This private candidate stages FL-125 version 1.0.1 at schema 3. It adds one owner-recorded link between a sample on a complete receipt and a restoration plot. Existing custody records are preserved. A receipt date alone creates no link. This extension never derives an instant from the recorded date or the database write time.

## Source checks

Use an authenticated FormLogic owner in the exact source app, outside sandbox and demo mode. Standalone and staff access is denied. Require completed setup, an active site, a received or closed trip, a collected sample and a recorded receipt for the same site and trip. A sample must have at least one received container. All trip containers must be active, received on that one receipt and free of discrepancies. Every recorded code must match a current container exactly once. Voids, missing codes, unexpected entries, escalation, partial intake and mixed receipts are ineligible.

The owner must check the physical receipt or equivalent evidence and supply the plot code, actual instant in UTC and signed local offset in minutes at that instant. The local calendar day must match the source receipt. The software checks consistency and records the owner's confirmation. It cannot establish the accuracy of the measurement or the existence of a separate destination plot. The host must verify the exact active FL-129 plot before presenting the handoff.

## Owner API

Use `Content-Type: application/json` and a fresh `Idempotency-Key` header for each write. Retry an operation with the same key and body. Only the authenticated host supplies the app and owner identities.

Send `POST /api/suite/plot-receipts` using exact current IDs and integer versions. Include all receipt containers in ascending, case-sensitive container code order. The following example illustrates a single-container receipt. Replace every identifier, version, measurement and reference with the source values.

```json
{
  "site_id": "site-id",
  "site_version": 1,
  "trip_id": "trip-id",
  "trip_version": 3,
  "sample_id": "sample-id",
  "sample_version": 1,
  "receipt_id": "receipt-id",
  "receipt_version": 1,
  "manifest": [
    {
      "container_id": "container-id",
      "container_code": "CNT-001",
      "container_version": 2,
      "sample_id": "sample-id",
      "sample_version": 1
    }
  ],
  "plot_code": "PLOT-001",
  "received_at": "2026-01-01T14:00:00Z",
  "utc_offset_minutes": 0,
  "evidence_ref": "OWNER-RECEIPT-001",
  "confirm_measurement": true,
  "expires_at": "2090-01-01T00:00:00Z"
}
```

Use the exact uppercase restoration code matching `^[A-Z0-9][A-Z0-9_-]{0,31}$`. Times use UTC with seconds. The measured instant must be in the past or present, with an explicit integer offset from −720 through +840 minutes. The evidence expires in the future. Each local evidence or withdrawal reference must match `^[A-Za-z0-9][A-Za-z0-9_./-]{0,63}$`. Keep laboratory details and private documents out of the reference.

HTTP 201 returns `release` and `replayed`. `GET /api/suite/plot-receipts/{id}` returns the current `release` with status `active`, `stale`, `expired` or `revoked`. Replaying an earlier request returns the same ID and its current status. A sample may have only one open release per app. Releases for different samples on one receipt must agree on the instant and offset.

Send `POST /api/suite/plot-receipts/{id}/revoke` with `{"version":1,"revocation_ref":"WITHDRAWN-01"}`. HTTP 200 returns the revoked evidence at version 2. Explicitly revoke expired or stale evidence before issuing a replacement. Invalid request fields return HTTP 422. Stale versions, mismatched dates, incomplete manifests and conflicting retries return HTTP 409.

## Host integration

Recheck `suite_active_authorities` against the trusted source `app_id`, evidence `id` and `version`. The view compares exact site, trip, sample, receipt and container revisions and rechecks custody, expiry and local date. The host must separately verify site, current permissions and destination plot. Limit handoff to plot, sample and receipt references and `received_at`. Keep the manifest, evidence, personal data, measurements of sample properties, lab results and reports at source. The guest creates no observations or destination approvals.

## Local verification

Use a fresh directory and SQLite with JSON support.

```powershell
python -B scripts/suites/authorities/stage.py --catalogue .git/workspace/live7/catalogue --out .git/workspace/verify125 --guest-only --only 125
```

This runs the owner API against an in-memory guest upgraded from v2. It exercises a two-sample receipt, malformed manifests, changed revisions, role and app checks, date rollover, expiry, withdrawal, replay and a native receipt void.

An isolated host test may run `php scripts/suites/authorities/FL-125/acceptance.php <staged-guest-root> --fixture <appId> <database>` with `APP_ENV=testing`, `FL_SUITE_FIXTURE_OWNER` and `WORKSPACE_TEST_ROOT` set. Use a fresh, installed v3 guest database inside that disposable root. The fixture preserves completed setup, calls the normal custody handlers and writes one active JSON receipt for `PLOT-001` and `SAMPLE-001`. Keep fixtures out of customer databases.
