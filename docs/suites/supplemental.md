# Supplemental read-only suite trials

These comparisons are separate from the released connection inventory. A successful installed test never promotes a connection or enables a production grant. The [review ledger](../connections/ledger.json) keeps its original scope. The [trial definitions](../../formlogic/backend/src/Services/Workspace/SupplementalLookups.php) bind package versions and backend fingerprints to real setup fields, source selectors and destination selectors.

## Review and use

Enable `SUITES_EXTRA_LOOKUPS=1`, `SUITES_DELIVERY=1` and workspace read access only in a local test host. Use the suite installer with the selected module and compatible app pair. Finish setup in both apps and use the same business and site. In the suite, select a single connection, pick both records, confirm the mapping and site, review the fields, set an expiry and explicitly approve the fresh preview. The receiving app can then inspect the reference. The source shows a destination-only notice.

Turning off the extra lookup flag or delivery stops suite reads. Direct workspace approval and bulk approval cannot activate these trials. Each requires an exact installation pair, current owner permissions, approval revision and unexpired mapping. A change in the linked records can invalidate the reference and require another preview. Clocks use the owner's time zone where relevant. For routes marked with † the owner confirms the reporting period is open for comparison. FormLogic cannot verify the opening of an external accounting period. These grants provide no command, event or stock posting.

| Suite selection | Trial | Scope of the comparison |
|---|---|---|
| S10 | C138 † | The approved label, revision, product and effective date for a scheduled label release and a run with the same product variant code. The test uses a single configured approval stage in FL-096 1.0.1. |
| S10 | C142 † | The gauge reference and active hold status for a selected operation. FL-100 records a calendar date, so the trial omits `effective_at`. No gauge clearance. |
| S10 | C358 † | Remaining quantity of one directly received lot, to three decimals in the same unit. The SKU belongs to the destination and stays local. |
| S08-M08 | C121 | An active return kiosk at the same festival, venue and zone as a local pitch during the event window. Location stays local. The source has no opening clock, so this omits `open_at`. |
| S18-M02 | C229 | A scheduled, undisputed bowling fixture for the same date, start time, home or away side and team code. Only scoped team and fixture references and the start time cross the boundary. The venue belongs to the local fixture. |
| S08-M01 | C345 † | Remaining packed grams for the chosen roast and bag line. The test uses 24 bags of 250 g and rejects packing beyond the recorded roast yield. |
| S11-M01 | C363 † | Saleable nursery stock in individual plants. The test advances 88 plants after recording 12 losses from a batch of 100. |
| S13-M05 | C180 | Original planting count and date against a scheduled maturity forecast with matching species and variety codes. Replacement plantings are excluded. |
| S03-M01 | C315 | Current drawing revision issued for tender and a separately approved, unexpired attachment with a matching checksum. Files, checksum and contacts remain private. |

## Verification

Run from the repository root using a reviewed local catalogue. Each command creates a disposable database. No customer details are necessary.

```powershell
$env:FORMLOGIC_SPECIALIST_PROJECTS = '1'
python -B scripts/test-workspace.py --projects .git/workspace/live7/catalogue tests/Integration/SuiteLookupTest.php -- --fail-on-skipped
```

[SuiteLookupTest](../../formlogic/backend/tests/Integration/SuiteLookupTest.php) exercises suite planning, explicit exclusions, queued installation, home bindings, setup through the installed apps, source and destination choices, consent failures, preview, approval, destination read, absence of events, disabled trial access and stale or invalid records. Adverse states after the read are injected into disposable databases to check defensive behaviour. The standard runtime test for C229 starts with an existing away team inserted into the disposable database. The home team, both fixtures and all decisions are created through the apps or host services.

## Outstanding decisions

The following five remain blocked. Their released versions matched the installed pairs in the ledger. The audit compared the packaged SQLite schema and migrations with [FactoryReader](../../formlogic/backend/src/Services/Workspace/FactoryReader.php), [ScopedLookupReader](../../formlogic/backend/src/Services/Workspace/ScopedLookupReader.php) and the original route reports. Changing a version check would leave each dependency unresolved.

| Route | Source → destination | Missing authority or data |
|---|---|---|
| C134 | FL-092 1.0.0 → FL-091 1.0.0 | Material revisions have `released_at`. The company must explicitly establish whether a bill of materials becomes effective on release. The reader requires `effective_on_release` and rejects ambiguous latest revisions. |
| C167 | FL-116 1.0.0 → FL-117 1.0.0 | Roadwork orders supply a planned date and estimated hours. Without an approved start and end, the receiving downtime event cannot establish how much of the work overlaps. |
| C305 | FL-002 1.0.0 → FL-188 1.1.0 | The schema-3 hall pack already matches the reviewed reader. A reservation's delivery date, a van dispatch timestamp and a booked hall session do not establish the delivery window. |
| C413 | FL-184 1.0.0 → FL-185 1.0.0 | Grant rounds have `close_date` only. A meeting date cannot establish a closing time. |
| C435 | FL-216 1.0.0 → FL-217 2.0.0 | The scenario has an editable criteria reference, the release decision concerns a build and the destination sign-off concerns an import. Add a versioned approval linking the exact scenario, schema and revision. A future reader also needs an explicit FL-217 2.0.0 schema-2 version check because the generic check expects 1.0.0. |

For C167, C305 and C413, retain the recorded calendar decision, owner approval and expiry against the exact route, business, site, both installations, chosen records and their versions, mapping revision, time zone and relevant dates. Keep rejecting ambiguous times and stale decisions.

Private lookups remain subject to the separate consent, purpose, alias and role requirements recorded for each connection in the ledger.

## Repeated writes in the guest runtime

On the isolated host with the distributed engine, FL-096 1.0.1 returned HTTP 500 on the second stage of a label review. FL-178 1.0.0 failed on the second team creation. These requests can reuse an ID across guest invocations. Setting `FORMLOGIC_TEST_REPEAT_WRITES=1` exercises both paths using guest APIs. Use the [isolated runtime runner](../../scripts/suites/test-native-php.py) to test the same public application archives with a digest-checked private PHP engine in a temporary backend. This leaves the original runtime, applications, databases and suite pins unchanged.

```powershell
$env:FORMLOGIC_SPECIALIST_PROJECTS = '1'
$env:FORMLOGIC_TEST_REPEAT_WRITES = '1'
python -B scripts/suites/test-native-php.py --php-engine .git/workspace/zipp-id/crates/zipp-wasm/run-php --projects .git/workspace/live7/catalogue tests/Integration/SuiteLookupTest.php -- --filter="testCurrentLabel|testScheduledFixture" --fail-on-skipped
Remove-Item Env:FORMLOGIC_TEST_REPEAT_WRITES
```

The label workflow checks that the first decision leaves the revision under review, that the second approves it with two distinct review records, and that the release can then be queued. The bowling workflow requires two distinct teams before either app records a fixture. Both used the same suite approval path as the standard tests. The [combined run with X001](candidates.md) passed three tests with 135 assertions. The distributed PHP runtime still requires a reviewed upstream fix before these repeated writes are supported there.
