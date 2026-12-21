# Supplemental read-only suite trials

These comparisons are separate from the released connection inventory. A successful installed test never promotes a connection or enables a production grant. The [review ledger](../connections/ledger.json) keeps its original scope. The [trial definitions](../../formlogic/backend/src/Services/Workspace/SupplementalLookups.php) bind package versions and backend fingerprints to real setup fields, source selectors and destination selectors.

## Review and use

Enable `SUITES_EXTRA_LOOKUPS=1`, `SUITES_DELIVERY=1` and workspace read access only in a local test host. Use the suite installer with the selected module and compatible app pair. Finish setup in both apps and use the same business and site. In the suite, select a single connection, pick both records, confirm the mapping and site, review the fields, set an expiry and explicitly approve the fresh preview. The receiving app can then inspect the reference. The source shows a destination-only notice.

Turning off the extra lookup flag or delivery stops suite reads. Direct workspace approval and bulk approval cannot activate these trials. Each requires an exact installation pair, current owner permissions, approval revision and unexpired mapping. A change in the linked records can invalidate the reference and require another preview. Clocks use the owner's time zone where relevant. For routes marked with `(period)` the owner confirms the reporting period is open for comparison. FormLogic cannot verify the opening of an external accounting period. These grants provide no command, event or stock posting.

| Suite selection | Trial | Scope of the comparison |
|---|---|---|
| S10 | C138 (period) | The approved label, revision, product and effective date for a scheduled label release and a run with the same product variant code. The test uses a single configured approval stage in FL-096 1.0.1. |
| S10 | C142 (period) | The gauge reference and active hold status for a selected operation. FL-100 records a calendar date, so the trial omits `effective_at`. No gauge clearance. |
| S10 | C358 (period) | Remaining quantity of one directly received lot, to three decimals in the same unit. The SKU belongs to the destination and stays local. |
| S08-M08 | C121 | An active return kiosk at the same festival, venue and zone as a local pitch during the event window. Location stays local. The source has no opening clock, so this omits `open_at`. |
| S18-M02 | C229 | A scheduled, undisputed bowling fixture for the same date, start time, home or away side and team code. Only scoped team and fixture references and the start time cross the boundary. The venue belongs to the local fixture. |
| S08-M01 | C345 (period) | Remaining packed grams for the chosen roast and bag line. The test uses 24 bags of 250 g and rejects packing beyond the recorded roast yield. |
| S11-M01 | C363 (period) | Saleable nursery stock in individual plants. The test advances 88 plants after recording 12 losses from a batch of 100. |
| S13-M05 | C180 | Original planting count and date against a scheduled maturity forecast with matching species and variety codes. Replacement plantings are excluded. |
| S03-M01 | C315 | Current drawing revision issued for tender and a separately approved, unexpired attachment with a matching checksum. Files, checksum and contacts remain private. |

## Verification

The combined installed trial run passed 14 tests with 541 assertions. Run from the repository root using a reviewed local catalogue. Each command creates a disposable database. No customer details are necessary.

```powershell
$env:FORMLOGIC_SPECIALIST_PROJECTS = '1'
python -B scripts/test-workspace.py --projects .git/workspace/live7/catalogue tests/Integration/SuiteLookupTest.php tests/Integration/SuiteDecisionLookupTest.php -- --fail-on-skipped --fail-on-warning
```

[SuiteLookupTest](../../formlogic/backend/tests/Integration/SuiteLookupTest.php) exercises suite planning, explicit exclusions, queued installation, home bindings, setup through the installed apps, source and destination choices, consent failures, preview, approval, destination read, absence of events, disabled trial access and stale or invalid records. Adverse states after the read are injected into disposable databases to check defensive behaviour. The standard runtime test for C229 starts with an existing away team inserted into the disposable database. The home team, both fixtures and all decisions are created through the apps or host services.

## Owner decisions

Five additional trials use [DecisionLookups](../../formlogic/backend/src/Services/Workspace/DecisionLookups.php). Supply a local decision reference as a short code without personal information. The owner must inspect and approve the actual record pair, decision, time zone where applicable, selected fields and expiry. Changing the decision reference invalidates the preview. The approval is a business owner's attestation. FormLogic does not consult an external policy register or calendar.

| Selection | Trial | Evidence and limits |
|---|---|---|
| S10 | C134 (period) | FL-092 and FL-091 1.0.0. The company must explicitly make a bill of materials effective on its release date. Require one unambiguous latest released revision and a planned order with matching product code and unit. The current apps share only kg as an exact unit. |
| S12-M06 | C167 | FL-116 and FL-117 1.0.0. Enter the roadwork date and approved start and end times within one local day. The work order code must match. Only the overlap with the standby event is shown. No reasons, costs or claim decisions cross the boundary. Separate mining candidate versions require their own review. |
| S01-M01 | C305 | FL-002 1.0.0 and FL-188 1.1.0. The reservation must be confirmed or packed for delivery on the event date. Enter the approved interval wholly inside an existing, unclosed hall session. The space reference stays local. |
| S19-M02 | C413 | FL-184 and FL-185 1.0.0. Enter the round's exact closing date and local time. The round must be open and the selected agenda item scheduled in a draft meeting by the closing date. No applicant data or scores are shared. |
| S22-M02 | C435 | FL-216 1.0.0 and FL-217 2.0.0. Select one passed scenario on an approved build and one mapped validation column on a signed-off import. Type the displayed column version and explicitly approve that validation rule for this scenario. |

The host binds the calendar decision to both installations, the business, site, records and versions, mapping revision and expiry. It rejects ambiguous local clock times, impossible dates and stale decisions. [SuiteDecisionLookupTest](../../formlogic/backend/tests/Integration/SuiteDecisionLookupTest.php) exercises these workflows through installed app endpoints and checks changed evidence, invalid windows, withheld approvals and stale records.

### Schema approval for C435

[ValidationApproval](../../formlogic/backend/src/Services/Workspace/ValidationApproval.php) uses the existing reviewed testing and import package identities. The build decision and import sign-off are prerequisites. Neither one grants approval of a validation schema. The owner's explicit approval of the selected column is recorded in the revision of the host workspace link, with the evidence reference, version, selected records and a digest of the rule, transform and acceptance evidence. The lookup only returns three scoped references. It cannot approve other columns, validate rows, send files or write to the source apps.

An archived or ignored mapping, missing validation rule, superseded build decision, unresolved exceptions, changed import or changed rule blocks the comparison. The installed test changes the rule without changing the version and verifies refusal. This scope covers a single validation column. A complete file schema remains outside this trial.

## Other scopes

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
