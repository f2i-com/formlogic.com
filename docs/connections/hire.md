# Party hire and courier pilot

The host exposes two opt-in links through the Connections wizard. They start with read access and require a second owner decision before sending a proposal. No connection is created during installation. All verification used disposable SoftN installations and synthetic records. The C004 equipment build remains a staging candidate. Neither route has been deployed by this work.

## Set up a link

1. Use the same owner account for both independently installed applications. Complete setup in each one. FL-002 exposes a business name and no distinct depot. Its configured name must exactly match the receiving depot, and the owner must explicitly confirm a single shared site. Use separate installations for different sites.
2. Open **Manage connections** in Party Hire. Choose the business, workflow, receiving app, linked records, required fields, site time zone and an access end time. Review and enrol both installations. The proposal stays disabled until the owner enables commands.
3. In Party Hire, send a request for the selected record. Review it from the receiving app. The owner can decline with a reason. An internal reservation requires approval followed by separate confirmation in Equipment Hire. The courier can acknowledge or decline only.

The owner grants cover a single business, pair, site, mapping revision and exact field list. Member delegation is disabled. The service rechecks current membership, app permissions, expiry, host switches, primary database identity, installed backend hashes and native record revisions. A pause or disconnect holds open requests and removes action grants. A new preview is required to reconnect. Pending work needs fresh approval. A prior real receipt is reconciled separately.

## C004 · Internal stock

FL-002 v1.0.0 records inclusive dates. Choose one unambiguous confirmed reservation component from one live kit and a free internal FL-001 bulk asset measured in individual units. Quantity must still equal kit quantity times the current component requirement. Extra, damaged, returned, sample or ambiguously sourced items are excluded. The card shows the first and last included day in the approved IANA time zone. The wire interval ends at midnight after the final hold day, including turnaround across daylight saving.

The equipment app owns availability. The existing 1.1.0 build remains eligible for its original asset lookup. It cannot safely reserve through C004 because its ordinary booking and generic idempotency entry commit separately. The [candidate builder](../../scripts/connections/stage-hire.py) copies the reviewed source into private staging, preserves its schema and reports, and adds one [host-only endpoint](../../scripts/connections/hire/KitReservations.php) in 1.1.1. The endpoint acquires the SQLite writer lock and calls the native booking action. A reserved booking at the configured depot, a zero rate, a zero deposit and its receipt commit in one transaction. The party customer's name, contact and price stay in Party Hire.

Approval is durably recorded before applying. Application revalidates the exact digest under a source writer reservation. Manual retries are bounded to five attempts with a delay after failures. If the host misses the acknowledgement, it verifies the guest receipt, original command hash, booking reference, mapped asset, dates and quantity. The recovery action records that existing receipt without issuing another booking. Stale versions, a receipt without the original approval, changed commands or an unreceipted manual booking block automatic recovery. Reconcile these cases in the original apps before continuing. Never redirect a booking to a different equipment installation.

## C005 · Courier review

Choose a ready delivery load containing one reservation with all items packed. The receiver must already own a unique assigned consignment with its external reference set to the exact load code. It needs a pending delivery stop on a planned run for the load date and a structured ETA including an offset valid in the confirmed zone. The picker only queries courier matches for the chosen load. Selecting another load clears the previous match.

The handoff grant permits only an opaque load reference scoped to the pair, stop and consignment. The stop and ETA stay local to Courier. No piece counts, names, addresses, driver details, prices or documents are transferred. Approving records a host acknowledgement. It cannot book transport, authorise collection, release goods or alter an assignment.

## Local verification

Use a new private output folder and the verified standalone release archives. The runner checks the isolated database, imports real packs and uses the guest APIs for setup. The recorded candidate archive SHA-256 is `9f8f431e76cd0ff5e128de90af161e3309eadc9b709ffef6b28216ddb3a5f3d3`.

```powershell
python scripts/connections/stage-hire.py --projects E:/turnkey_apps/apps --staged .git/workspace/staged --out .git/workspace/private-hire
python scripts/test-workspace.py --projects .git/workspace/private-hire/staged tests/Integration/HireConnectionsTest.php
php scripts/connections/workspace-manifests.php --check
```

The [installed checks](../../formlogic/backend/tests/Integration/HireHostChecks.php) exercise the live host service, the native booking action and both guest stores. Four tests passed with 307 assertions. They cover competing reservations, a partial return, lost host acknowledgement, rejection, pause and reconnect, expiry, changed source revision, a damaged receipt, handoff isolation and revoked grants.

The signed-in app overview and full-screen linked panel use the same generated visibility list. Run `php scripts/connections/workspace-manifests.php` after reviewing a host identity or recipe change. This is a client visibility hint only. The host independently authorizes each operation. Guest frames have no access to the workspace session.

Run the rendered UI checks from `formlogic/ui`.

```powershell
node node_modules/vitest/vitest.mjs run src/components/apps/workspaceCandidate.test.ts src/components/apps/HireReview.test.tsx src/components/apps/WorkspaceConnections.test.tsx src/components/studio/NativeAppView --maxWorkers=3
```

The React tests use simulated host responses. They exercise load selection, activation inputs, field limits, recipient controls, reservation confirmation and recovery, eligibility and standalone behavior. They do not perform a signed-in browser deployment.
