# FL-045 van route authority for C075

This private candidate adds the missing owner-approved dispatch route for a warehouse picking proposal. It stages FL-045 1.0.1 on the reviewed 1.0.0 guest. Schema v3 adds one receipt table and two views. No existing table, app configuration or reservation is rewritten by the migration. There is no default approval, external lookup, stock transfer, dispatch command or live exchange in this extension.

## Owner workflow

The guest requires a signed-in owner of a specific FormLogic installation through SoftN's trusted host context. Standalone, anonymous, delegated and sandbox sessions cannot use these endpoints. The extension uses the app's existing PHP factory and SQLite transaction. The public guest remains unchanged.

1. Read `GET /api/van-loads/{id}/route`. A new eligible load returns `version: 0`, `state: "unassigned"`, its `source` snapshot and a null `route`.
2. Review the reservation and dispatch instruction. Supply a route reference explicitly from that instruction. Never infer it from a van, zone, warehouse order or aisle. Check the full reserved quantity in panes.
3. Send `POST /api/van-loads/{id}/route/assign` with JSON and a fresh `Idempotency-Key`. Echo the exact latest GET snapshot and decision version. The following example uses illustrative IDs.

```json
{
  "version": 0,
  "confirmed": true,
  "route_ref": "RUN-075-B",
  "unit": "pane",
  "source": {
    "load_id": "vld-01",
    "load_version": 1,
    "job_id": "job-01",
    "job_version": 2,
    "part_id": "prt-01",
    "part_version": 1,
    "van_id": "van-se-01",
    "van_version": 1,
    "vehicle_version": 1,
    "service_date": "2027-01-14",
    "quantity": 2,
    "sku": "C075-PANE-01"
  }
}
```

Use a 1–64 character route code beginning with an ASCII letter or digit and containing only ASCII letters, digits, underscores or hyphens. Keys are 8–96 characters, start with a letter or digit and additionally allow dots and colons. Quantity is an integer from 1 to 10, exactly matching FL-045's reservation. Partial approvals and unit conversion are unsupported.

4. Read again to check the current assignment. To cancel, send `POST /api/van-loads/{id}/route/withdraw` with a new key and `{"version":1,"confirmed":true}`, replacing 1 with the current decision version. An owner can withdraw stale evidence. Withdraw before reassigning, then review the latest source again.

Both writes return a receipt with integer `id`, decision `version`, `action` and UTC `recorded_at`, plus `idempotent_replay`. An exact retry by the same owner returns the original acknowledgement even if later withdrawn. The current GET or active view determines validity. Different payloads, actors, actions or load IDs cannot reuse a key. Invalid input returns 422, stale decisions and conflicting retries return 409, unauthorized reads or writes return 401 or 403, and an unknown or ineligible load without history returns 404.

## Evidence boundary

`van_route_receipts` records each decision and its source snapshot. The audit entry and receipt commit together. `suite_reserved_loads` requires a single live pre-pick reservation for the same job, part, van, owner and service date. The vehicle, van and SKU must be active. All active reservations must still fit stock and that day's van capacity. `suite_active_authorities` exposes only the latest unwithdrawn assignment while every linked version, quantity, SKU and date still agrees. Vehicle version is included because changing vehicle ownership can update child rows without incrementing their versions. A native pick, release or cancellation invalidates the assignment.

A receiving adapter must bind `app_id` and `actor_id` to the authorized source installation and reviewer, recheck the current receipt at decision time, and match the FL-098 order, exact route, SKU, due date, unit and outstanding quantity. The guest verifies local reservation state. It cannot independently validate an external dispatch schedule, a receiving warehouse or its accounting period. No public connection, production pin or end-user approval screen is enabled here.

## Reproduce locally

From the FormLogic checkout, choose a fresh directory beneath `.git/workspace`.

```powershell
python -B scripts/suites/authorities/stage.py --catalogue .git/workspace/live7/catalogue --out .git/workspace/staged045-01 --only 045 --guest-only
```

The staged SoftN guest passed 142 local PHP checks against in-memory SQLite, including fresh and v2 upgrade paths, real API reservation, access denials, stale decisions, exact replay, assignment, withdrawal, reassignment, stock preservation and invalidation after a native pick. These checks cover the source guest. Installed cross-app approval is a separate host test.

For a private host test, `php acceptance.php <staged-source> --fixture <appId> <db>` requires `APP_ENV=testing` and `FORMLOGIC_AUTHORITY_TEST_ROOT` naming a disposable subdirectory beneath the system temporary directory or the checkout's `.git/workspace`. The database must be a fresh installed v3 guest with no jobs, vehicles, loads, audit entries or receipts. It may be unconfigured or configured as `Site A`. Pass the test owner's ID in `FORMLOGIC_USER_ID`. The fixture commits one synthetic active assignment using guest APIs, prints JSON identifying the load and matching SKU, route, service day, quantity and revisions, and refuses to reseed that database. The trial harness owns disposal.
