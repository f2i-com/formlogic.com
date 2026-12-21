# C253 · Photography print releases

This private FL-202 candidate adds an owner-recorded print release for one approved extra image selection. Staging builds version 1.0.1 with schema 3 from the pinned 1.0.0 guest. The additive migration preserves studio records and creates no releases for existing selections.

## Before issuing a release

The studio owner must have the relevant permission and reference the evidence held locally. The guest records that confirmation. It cannot verify licensing terms. The client must already have approved the extra selection. The selection and linked preview must be active in the same locked or delivered gallery, with a lock timestamp, no pending extras and an editing or delivered session. Setup must be complete and all records must be outside demo data.

The API requires an authenticated, non-demo FormLogic owner with a trusted app and user ID. The guest rejects standalone, unauthenticated, staff and client calls. Each write requires a new `Idempotency-Key` header, reused only when retrying that operation with the same body. The owner, app and operation scope the retry. The receipt reflects the current state even on replay.

## API

Send `POST /api/suite/print-releases` with `Content-Type: application/json` and the exact current guest identifiers and integer versions. Replace the example identifiers and expiry with real values.

```json
{
  "selection_id": "selection-id",
  "selection_version": 2,
  "gallery_id": "gallery-id",
  "gallery_version": 3,
  "preview_id": "preview-id",
  "preview_version": 1,
  "session_id": "session-id",
  "session_version": 3,
  "print_size": "A4",
  "quantity": 3,
  "unit": "prints",
  "evidence_ref": "OWNER-RELEASE-001",
  "expires_at": "2090-01-01T00:00:00Z",
  "confirm_authority": true
}
```

The size choices are `A5` (148 × 210 mm), `A4` (210 × 297 mm), `A3` (297 × 420 mm), `100x150mm` and `200x300mm`. Quantity must be an integer from 1 through 10,000 and the unit must be `prints`. Use a future UTC expiry with seconds. Both evidence and revocation references accept 1–64 characters matching `^[A-Za-z0-9][A-Za-z0-9_./-]{0,63}$`. Keep personal details and documents out of these references.

A successful issue returns HTTP 201 with `release` and `replayed`. The receipt includes a 64-character ID, app ID, release code, selection code, exact parent IDs and versions, print dimensions, quantity, unit, expiry, version and status. Evidence references stay in the source. Use `GET /api/suite/print-releases/{id}` to recheck the status. Possible values are `active`, `expired`, `stale` and `revoked`.

To revoke, send `POST /api/suite/print-releases/{id}/revoke` with a fresh key and `{"version":1,"revocation_ref":"WITHDRAWN-01"}`. HTTP 200 returns the revoked receipt at version 2. Only one open release per app and selection is permitted. Explicitly revoke an expired or stale release before issuing a replacement with a new key. Invalid fields return HTTP 422. Changed versions, ineligible selections and conflicting retries return HTTP 409.

## Host checks and limits

Recheck `suite_active_authorities` for the trusted `app_id`, exact `id` and `version` before using the receipt. The view rechecks all four parent revisions, statuses and expiry. Keep the local evidence, contact data and image files out of destination payloads. The release records the requested scope only. Print job creation, payment, quantity consumption and fulfilment remain separate.

## Local verification

Run from the repository root with a fresh output directory.

```powershell
python -B scripts/suites/authorities/stage.py --catalogue .git/workspace/live7/catalogue --out .git/workspace/verify202 --guest-only --only 202
```

The PHP acceptance test migrates an in-memory v2 studio, exercises the regular guest handlers and checks access, exact revisions, retries, replacement, expiry, revocation and preservation of studio data.

For isolated host tests, the harness may call `php scripts/suites/authorities/FL-202/acceptance.php <staged-guest-root> --fixture <appId> <database>` with `APP_ENV=testing`, `FL_SUITE_FIXTURE_OWNER` and `WORKSPACE_TEST_ROOT` set. This mode requires a fresh, installed v3 test database inside that disposable root. It preserves completed setup, uses the owner and client APIs to create a locked gallery and writes one JSON receipt for three A4 prints. Never point the fixture at a customer database.
