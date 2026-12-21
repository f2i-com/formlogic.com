# One-click business suites

**FormLogic.com build 2026-12-22.16** serves application commit 1526518d with the existing combined catalogue and SoftN v0.0.62. See the [site receipt](site-16.json). Discovery remains on. Customer installation, owner setup and delivery remain paused.

Start with the [current operational status](OPERATIONAL-STATUS.md), [connection matrix](operational-matrix.json), [implementation log](IMPLEMENTATION-CHANGELOG.md) and [release prerequisites](PRODUCTION-READINESS.md). The following deployment notes describe an earlier build.

**FormLogic.com build `2026-12-21.14`, 21 December 2026.** The [deployment receipt](site-14.json) covers the application at `c0d1c5de` with the verified release overlay, both additive migrations and the 37 published package upgrades. Suite discovery is on. Customer installation, owner setup and delivery remain paused. No existing customer project was replaced and the deployment issued no grants.

The [original qualification report](release-37.md) describes the scope of each workflow. The combined inventory was tested on a Linux staging copy with isolated MySQL databases, no access to the live database and synthetic records. All 96 tests and 5,016 assertions passed. Browser tests used the production frontend build in an isolated local session. On the live site, all 37 public version and presentation checks passed. Two demo logins and six full-screen sessions verified three representative apps at both desktop and mobile widths.

The generated ledger keeps stock compatibility separate from deployment. For a connection such as C165, run `python -B scripts/suites/progress.py --check --resume C165`. The `candidate` entry describes the original offline trial. The `site` entry records the published build and its activation settings. Before replacing a deployed release, compare its site manifest and combined pins. A stock checkout still carries the earlier pins.

[Progress by ID](progress.json) · [Remaining dependencies](remaining.md) · [Run results by preset](verification.json) · [Package proof](imports.md) · [Connection checks](route-verification.md) · [Browser results and screenshots](ui.md) · [Industry scenarios](industries.md)

## Latest checkpoint

All 450 C designs have at least one tested, limited workflow. Of these, 413 match the original stock packages and 37 use the upgrades in the site release. The [candidate ledger](release-37.json) records those 37 separately. The 12 earlier workflows use the suite wizard. Five require evidence from the source owner before review. Nineteen allow independent review with an in-app receipt. C442 is a read-only role requirement lookup. These local checks grant no live access and do not certify wider business operations.

## What the checks establish

| Scope | Evidence | Remaining work |
| --- | --- | --- |
| 25 industries, 25 core starts, 91 extensions and 84 alternatives | All 200 selections installed through the planner, queue, importer and home on disposable MySQL and SQLite. Four shards passed 6,161 assertions, including the actual app IDs, directional endpoints, selection provenance and lack of automatic grants. All 19,900 distinct pairs have deterministic union checks. | A working home does not certify the business process across every app. |
| 281 packages | All 250 numbered packs and 31 additional listings installed and replayed under the same operation token. All currently use first-party, zero-price, open SoftN v1 packages. | Future paid, protected or V2 dependencies need their own approval paths. Apps currently have no folder column. The installer supports the root only. |
| 450 C designs and 479 preset uses | 45 approved subsets include 33 that match released versions and 12 tested on separate private builds. [Additional limited tests](inbox.md) cover 247 owner reviews, 112 [independent reviews](independent-reviews.md) and 21 lookups on matching versions. Five [private authority trials](authority-trials.md) upgrade one guest, and [20 paired trials](paired-handoffs.md) upgrade both. | All 37 upgraded workflows passed staging. The 25 authority cases still refuse the original stock versions. Each customer activation needs an explicit grant. No authority to post a financial or workforce transaction is implied. |
| 31 optional X designs | All 31 have inspected tables and synthetic review, denial and replay coverage. X001 exercises a private site diary review. X002 hands an owner-reviewed order to the pickup inbox. | 29 remain proposals only. X001 needs a supported SitePulse binding. X002 needs the Food Orders candidate. No X design is released. |
| Rehearsal | Upgrade, rollback, and reapply passed against populated baselines `27888658` and `1607b9ea`. Existing customisations, permissions, responses and the new paused release survived. The v1 test also checked membership and retained import receipts. | Hosted and self-hosted settings were tested on disposable servers. Independent deployment on a separate host remains outstanding. |

The first release matrix was tested in a local working tree based on `1607b9ea9d6b583fe2e90850b0209bc0083303fc`. The design references come from the supplied kit. The checkout's connection inventory, ledger, installed recipes and pack pins determine compatibility. The G gap ideas are excluded. No arbitrary blueprint, SQL, mapping or grant can be uploaded. See [the compiler](../../scripts/suites/compile.py) and [the adapter compiler](../../scripts/suites/adapters.php).

## Resume a session

From the repository root, verify the reviewed release before changing anything.

```powershell
git status --short
python -B scripts/suites/compile.py --check
php scripts/suites/adapters.php --check
python -B scripts/suites/verify-inbox.test.py
python -B scripts/suites/verify-inbox.py --check
python -B scripts/suites/authorities/stage.py --check
python -B scripts/suites/handoffs/matrix.py --check
python -B scripts/suites/handoff_evidence.py --check
python -B scripts/suites/progress.py --check --resume
python -B scripts/connections/ledger.py --check --resume
php formlogic/backend/bin/suite-report.php --inventory
php formlogic/backend/bin/suite-worker.php --dry-run
```

To see a single route, run `python -B scripts/suites/progress.py --check --resume C303`. Use `pendingByMode` for unresolved lookup, proposal, finance and restricted routes. The `localTrial` record shows the tested version pair, supported fields and owner consent separately from the baseline eligibility. Each ordinary trial includes its verification group, decision type, required gates, trial fields and fields outside the scope. The five private guest trials have their own versioned evidence in `privateTrial`. `installedDenialEvidence` identifies checks on the unchanged packages. Where available, `installedBrowserEvidence` links a separate test against the actual guest APIs. The [remaining work by ID](remaining.md) is generated from the same ledger.

1. Start with the named scenario and affected preset IDs in [industries.md](industries.md). Use `routeLists` for separate eligible, installed but gated, missing, public-version and optional lists. `fullyVerified` is deliberately empty. A partial field set, owner approval, review ticket or local test cannot certify a broader operation.
2. Read the restriction, evidence and test names in `progress.json`. For C designs open the matching [canonical record](../connections/ledger.json). Review the exact read path, transforms, predicate, local resolver, grants and denial evidence there. For X designs inspect the [source, destination, negative case and missing condition](../../formlogic/backend/resources/workspace/suite-extensions.v1.json).
3. Validate changes to owned guest APIs on a fresh, isolated stage. Keep existing permissions at their previous ceiling. Require a reviewed recipe, real installed positive and denial cases, receipt replay and rollback proof before changing eligibility. Follow [the connection workflow](../connections/README.md). Never add generic table writes.
4. Check all resource digests. A changed input invalidates the matrix. Rebuild the affected artefacts deliberately and repeat the tests below. `progress.py --check` never updates evidence. Keep registrations and delivery paused when evidence is incomplete.

## Implementation map

| Area | Main files |
| --- | --- |
| Release, selection and evidence | [Compiler and verification tools](../../scripts/suites), [release resources](../../formlogic/backend/resources/suites), [progress generator](../../scripts/suites/progress.py) |
| Authentication, queue and upgrade | [HTTP routes](../../formlogic/backend/public/index.php), [controllers](../../formlogic/backend/src/Controllers/SuiteController.php), [schema](../../formlogic/backend/src/Database/SuiteSchema.php), [services](../../formlogic/backend/src/Services/Suites) |
| Guest packages and approved operations | [Importer](../../formlogic/backend/src/Services/Suites/SuiteImporter.php), [pack service](../../formlogic/backend/src/Services/PackService.php), [existing workspace](../../formlogic/backend/src/Services/Workspace/WorkspaceService.php), [review](../../formlogic/backend/src/Services/Suites/SuiteRoutes.php) |
| Interface and coverage | [Pages](../../formlogic/ui/src/pages/Suites.tsx), [components](../../formlogic/ui/src/components/suites), [typed client](../../formlogic/ui/src/lib/suites.ts), [browser cases](../../formlogic/ui/e2e/suites.spec.ts), [backend integration tests](../../formlogic/backend/tests/Integration) |

## Installation and recovery

The public catalogue reads reviewed metadata. Login retains a validated selection and the signed-in owner must re-plan. Authenticated actions use the existing session, rate and cloud checks. A plan records explicit site, business, app choices, exclusions, scope, quota, versions and prices for 15 minutes. Planning writes release and plan metadata only. App provisioning starts after confirmation. Choosing an unattached app requires an explicit binding. An app already in a different business or site is excluded.

`POST /api/suite-plans` returns a plan ID and digest. Confirm via `POST /api/suite-plans/{id}/install` with that digest and an `Idempotency-Key`. A repeated confirmation returns the original job. Poll `GET /api/suite-jobs/{id}`. Opening `/suite-installations` restores the owner's list. Changes use `POST /api/suite-installations/{id}/change-plan` with the current revision and the same confirmation step. An owner can add, remove, repair, pause, detach or resume. Installation never buys a listing or grants a connection.

The [worker](../../formlogic/backend/src/Services/Suites/SuiteWorker.php) takes a MySQL advisory lock for each owner, with a new 180-second fenced lease for each bounded step. Locks span importer transactions. A takeover reuses the durable operation token. A receipt and the pack installation commit together. The selected references and home publish together. Retryable lock or import failures back off with jitter, with a maximum of five attempts per retry cycle. Use retry after correcting a transient problem. If permissions, packages, scope or the release changed, cancel at a boundary, inspect retained apps and create a new plan. Never delete an uncertain installation to retry it.

Setup remaining means apps were installed but access or a capability is still missing. Review selects fields and existing mappings separately. Grouped decisions are limited to compatible reads. Execution-time approvals, separate returns and financial checks remain mandatory. Only manual owner selection can attach an existing link. Pause or detach stops suite-owned delivery after checking other consumers. It preserves independent links, app records, branding, audit and receipts. Physical deletion is outside the suite workflow. Use the existing backup and trash flow for a separate deliberate removal.

## Local operator runbook

- Use the existing backend schema bootstrap on a disposable host. The schema stamp invokes `WorkspaceSchema::ensure` and `SuiteSchema::ensure`, adding eight indexed InnoDB tables. It does not migrate guest business data. Ensure web and CLI processes use the same catalogue stage, native storage and database. Do not point a sandbox override at an operational workspace.
- Keep switches unset for the default closed state. In an isolated trial, `SUITES_DISCOVERY=1` exposes the public pages and `SUITES_INSTALL=1` permits authorised planning, installation and worker execution. Run `php bin/suite-worker.php --once` from `formlogic/backend` periodically under the backend account. Each invocation drains up to 20 steps. A queued job needs this worker even if the browser closes.
- `SUITES_DELIVERY=1` permits owner review within existing workspace gates. It does not grant access. `WORKSPACE_READ`, `WORKSPACE_WRITE`, `WORKSPACE_EVENTS` and a stable private `WORKSPACE_CONNECTION_EPOCH` remain required as appropriate. Never set `SUITES_X002_TRIAL` on an ordinary installation. Read [route verification](route-verification.md) for the isolated pickup build.
- In local testing, SUITES_REVIEW_INBOX=1 allows 104 owner reviews. SUITES_EXTRA_LOOKUPS=1 allows 15 lookups. Adding SUITES_PRIVATE_LOOKUPS=1 with both gates permits another 52 reviews and six lookups. Separate opt-in gates add 91 owner decisions and 112 reviews that need a second member. All require delivery and current workspace access. See [scopes, denials and rerun instructions](inbox.md) and [private package and runtime checks](candidates.md).
- `php bin/suite-report.php --status` uses the configured backend and checks actual package revisions and current route health. Run as a local operator on the intended test host. Normal backend bootstrap may apply pending schema changes. The report contains public design IDs, diagnostics and counts, with no customer names, tokens or installation IDs. `--inventory` does not bootstrap a database. Mapping counts denote compiled field descriptions only. Available means release, package and host capability checks passed. Reviewed and active require current link health. Separate installations can put one design in multiple columns. A paused route can coexist with an active one elsewhere.
- For emergency rollback, turn off delivery and installation, stop scheduling the worker and hide discovery. Leave work, journal and receipts intact. Disable the underlying workspace event, write and read gates before reverting to code that lacks suite enforcement. Keep those gates off until the current code and checks are back in place. Verify grants, versions, epoch, remaining jobs and uncertain receipts before resuming. Do not drop tables or automatically re-enable revoked links.

## Reproduce the backend tests

Use the isolated public catalogue and three private test stages described in [imports.md](imports.md). Do not run the integration suite against an ordinary database. Use a fresh shell without the separate pickup overlay.

```powershell
$catalogue = (Resolve-Path .git/workspace/live7/catalogue).Path
$env:FORMLOGIC_SUITE_PILOT = (Resolve-Path .git/workspace/mining3/staged).Path
$env:FORMLOGIC_SUITE_REBUILD = (Resolve-Path .git/workspace/rebuild5/staged).Path
$env:FORMLOGIC_SUITE_HIRE = (Resolve-Path .git/workspace/hire-candidate-2/staged).Path
python -B scripts/test-workspace.py --projects $catalogue --suite-migration
python -B scripts/test-workspace.py --projects $catalogue --migration
Push-Location formlogic/backend
php vendor/bin/phpunit tests/Unit/SuiteCatalogueTest.php tests/Unit/SuiteAdapterTest.php tests/Unit/SuiteExtensionTest.php tests/Unit/SuiteMetricsTest.php tests/Unit/SuitePackageTest.php tests/Unit/SchemaStampTest.php tests/Unit/ReviewJournalTest.php tests/Unit/RouteInventoryTest.php
php vendor/bin/phpstan analyse --no-progress --memory-limit=1G src/Database/SuiteSchema.php src/Controllers/SuiteController.php src/Controllers/SuiteDiscoveryController.php src/Services/Suites bin/suite-worker.php bin/suite-report.php
Pop-Location
$env:FORMLOGIC_SPECIALIST_PROJECTS = '1'
$env:SUITE_PROFILE = '1'
python -B scripts/test-workspace.py --projects $catalogue -- tests/Integration/SuiteInstallationTest.php tests/Integration/SuiteRoutesTest.php tests/Integration/SuiteQuarryTest.php tests/Integration/SuiteFactoryTest.php --filter '/^(?!.*ReleasedCores)/' --fail-on-skipped
```

The four-shard replay below writes local logs. Record a new matrix only after all four logs pass and the resource revisions have been reviewed. Use the separate [import](imports.md), [route](route-verification.md) and [UI](ui.md) commands to reproduce the other proofs.

```powershell
$env:SUITE_ALL_STARTS = '1'
$logs = foreach ($i in 0..3) {
  $env:SUITE_TEST_SHARD = "$i/4"
  $log = ".git/workspace/suite-shard-$i.log"
  python -B scripts/test-workspace.py --projects $catalogue -- tests/Integration/SuiteInstallationTest.php --filter testReleasedCores *> $log
  if ($LASTEXITCODE -ne 0) { throw "Suite shard $i failed" }
  $log
}
Remove-Item Env:SUITE_TEST_SHARD, Env:SUITE_ALL_STARTS
python -B scripts/suites/progress.py --record $logs
python -B scripts/suites/progress.py --check --resume
```

## Verification boundaries

The backend unit selection above passed 1,396 tests and 89,314 assertions. PHPStan passed for the entire backend and separately for the CLI tools. The four integration files passed 16 lifecycle, business and host-policy tests with 676 assertions. The 380 opt-in routes passed 555 installed tests and 37,381 assertions, including related denials. On stock packages, all 25 unsupported pairs rejected access in 25 tests with 1,481 assertions. The first five private guest pairs passed 10 tests and 838 assertions. The paired handoffs passed 39 installed tests with 3,364 assertions. All 40 populated guest migrations preserved their 195 synthetic business rows after reopening. In hosted mode a subscription expiring between steps blocked further writes. Cancelling retained one import and resuming after renewal reused it. In self-hosted mode installation worked without a subscription and with workspace delivery disabled. Both modes used local test infrastructure. The isolated X002 rerun passed 59 assertions. The workflow checks the catalogue, adapter and progress files on CI without needing the private candidate builds.

A two-session worker test contends for the same owner's advisory lock and simulates process loss at each claim. It also drops every mining import acknowledgement after commit, reclaims expired leases and verifies one business, one installation and five receipts. These interruptions are injected in a disposable host. They do not measure operating-system crash resilience. Separate checks cover simultaneous starts with a shared route, changed tokens, a stale digest, revoked package access, expiration, cancellation between validation and home publication, and a new selection after resuming.

The [public browser run](public-browser.json) checked all 25 cores against the real local PHP API at 360 and 1440 px, with zero plans created. All 12 fixture journeys and 84 UI unit tests passed. The [guest dashboard check](guest.json) passed 562 cases across 281 apps at 390 and 1440 px. RepairBench mobile exceeded its loading timer under parallel load, then passed unchanged in isolation. See [import and regression notes](imports.md) for 488 further pack, catalogue, quota, backup and trash tests. The 472 existing installed-connection cases are reported in [connection checks](route-verification.md). These runs overlap in coverage and should not be counted as unique operations.

The extended tests cover selected workflows in mining, quarry, hire, manufacturing, hospitality, site handover, volunteer coordination and small business. Only the cases named in [the scenario register](industries.md) have that additional suite-level evidence. Elsewhere the per-app guest tests, individual connection tests and preset installation checks are independent. A live provider account, human approval or unavailable package cannot be simulated into eligibility.

## Timing evidence

Measured on Windows, Ryzen 9 9950X3D, PHP 8.4.15, MySQL 8.4 and local disk staging during concurrent guest and integration tests. These are backend wall times, excluding network and browser polling. In a fresh S10 test process the first eight-app plan took 230 ms and acknowledgement took 396 ms. The next 20 samples used a new plan each time and cancelled before provisioning to keep the same empty target. Nearest-rank p95 was 276 ms and 691 ms, within the 2 s and 1 s targets. The last confirmation continued through installation and opening the home in 51,274 ms. The first sample is process-cold, with no guarantee of a cold filesystem cache.

The latest 200-start run measured p95 of 327 ms for planning, 339 ms for confirmation including replay, and 15,904 ms for the worker and first home. The previous independent run measured 256 ms, 230 ms and 4,389 ms respectively. The latest run shared the machine with other database, guest and build tests. Both runs mixed new and reused packages. [Raw per-start measurements](verification.json) exclude customer information. Single-route service timings and real network latency require separate profiling.
