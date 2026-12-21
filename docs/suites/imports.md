# Suite pack installation

One suite app means one primary SoftN app. The 281 current listings are all first-party SoftN projects with an open archive, zero price and free billing. The installer uses `softn_only`. There are no new companion forms, connector approvals, service bindings or phone settings. A separately installed app with linked reports keeps them. The application table has no folder column so a suite can target the root only.

See [the local suite trials](candidates.md) for reproducible candidate catalogues, guest compatibility checks and the isolated PHP runtime build.

## What is checked

- [The reviewed pins](../../formlogic/backend/resources/suites/pack-pins.json) cover the 29 built-in projects and the 252 staged projects. The [pin reader](../../formlogic/backend/src/Services/Suites/SuitePackage.php) checks the reviewed file digest, slug, price, visibility, manifest version and install revision. The revision binds the archive hash and parsed install document. The project digest also covers the decorated source and media. Only CRLF in the decorated HTML entry is normalised for cross-platform checkouts.
- Folder packages take their usual precedence. An absent archive, ambiguous alias, private listing, changed revision, incompatible runtime, paid replacement or extra feature blocks that dependency. No database marketplace item is selected as a fallback. V2 and signed packages still go through their existing separate trust and approval flow. A future suite using those formats needs explicit support.
- [The importer](../../formlogic/backend/src/Services/Suites/SuiteImporter.php) resolves direct ownership, active access, exact install identity and site. A previous suite receipt also scopes a committed app before its membership step. A single compatible member of that business and site can be reused. A manual installation outside any business requires an explicit choice. Existing apps from a different business or site are excluded. Use the explicit new-copy choice for a different project. Preserve the edited installation and custom branding.
- Planning does not start a project or read its guest database. The displayed project size is the source and decoded asset byte estimate. The account usage comes from `PlanService`. Its meter counts file uploads, so this check is an estimate and does not reserve disk space. The preview checks the aggregate estimate against the remaining storage allowance. The estimate excludes runtime growth such as later records, uploads and database indexes.
- The worker rereads the listing and verifies the reviewed project before the import. The application is installed with `PackService::importPack`, using its named lock, existing filesystem journal, runtime health checks and transaction. The service gets an empty connector grant list. A trusted callback inserts the operation receipt in the same InnoDB transaction as `pack_installations`.

## Interruptions and recovery

A process interrupted before commit leaves no committed pack or receipt. Retry the **existing** job with its original step token so the pack journal recovers that operation. After commit the worker checks the durable receipt before planning another import. The token hash is bound to the actor, business, site, logical app, release revision, target and cost. A changed operation is a conflict. A removed, transferred, edited or otherwise incompatible result needs operator reconciliation. Keep all receipts when pausing or rolling back code. A missing app after a committed import must never trigger a silent second install.

| Reason | Action |
| --- | --- |
| `choose_instance` | Select an owned, compatible instance or explicitly request a new copy. |
| `binding_unavailable`, `incompatible_instance` | Review access, location, default database, install UUID and project source. Choose again. |
| `package_revision_changed`, `package_unverified` | Verify the signed-off archive and corresponding install file. Re-plan on the reviewed host. |
| `paid_dependency`, `listing_shadowed`, `listing_unavailable` | Check the effective listing and folder aliases. No purchase was made. |
| `storage_limit`, `cloud_access_required` | Review account usage and entitlement. |
| `import_plan_changed` | Resolve the refreshed plan and confirm any changes. |
| `import_receipt_conflict`, `import_requires_reconciliation` | Inspect the specific suite, step and installation under the owner account. Preserve the ledger and all databases. |

## Reproduce the checks

Run from the repository root with PHP 8.4, PHPUnit, MySQL 8.4, the matching prepared native runtime, and [the reviewed release stage](../../scripts/demo-workflows/README.md). Use a fast disposable directory for both MySQL and native files. Never use the directory containing live databases. The runner initializes its own local-only database and refuses an ordinary server.

```powershell
$catalogue = (Resolve-Path .git/workspace/live7/catalogue).Path
$env:MYSQL_HOME = 'C:/wamp64/bin/mysql/mysql8.4.7'
$tempRoot = New-Item -ItemType Directory -Path (Join-Path .git/workspace ('suite-tmp-' + [guid]::NewGuid()))
$env:TEMP = $env:TMP = $tempRoot.FullName
php scripts/suites/pin-packs.php --projects=$catalogue
python -B scripts/suites/verify-imports.py --projects $catalogue --out .git/workspace/suites-import-proofs --jobs 2 --report docs/suites/imports.json
```

Use `--resume` with the same output location to retain completed shards. The verifier checks the reviewed public pins first, compares source and fixture hashes and records only successful imports with a matching token replay. A completed [import report](imports.json) establishes installation and recovery only. It gives no approval for a connection, customer transaction or deployment. The private fixture overlays are excluded.

For an intentional release update run the pin command with `--write` against a new reviewed catalogue. Inspect the exact revision, project, policy, schema and version differences. Update `SuitePackage::DIGEST` only after approval and rerun the checks. The command never changes a host installation.

### Private integration fixtures

The [test fixture](../../formlogic/backend/tests/Suites/SuitePackFixture.php) is CLI-only and verifies the temporary MySQL data directory. Prepare the isolated [mining and hire builds](../connections/installed.md). Then use the actual output directories for the three reviewed stages.

```powershell
$env:FORMLOGIC_SUITE_PILOT = (Resolve-Path .git/workspace/mining3/staged).Path
$env:FORMLOGIC_SUITE_REBUILD = (Resolve-Path .git/workspace/rebuild5/staged).Path
$env:FORMLOGIC_SUITE_HIRE = (Resolve-Path .git/workspace/hire-candidate-2/staged).Path
$fixture = Join-Path .git/workspace ('suite-review-' + [guid]::NewGuid())
php scripts/suites/pin-packs.php --test-output=$fixture
python -B scripts/test-workspace.py --projects $catalogue tests/Integration/SuiteImporterTest.php -- --fail-on-skipped
```

Use a fresh shell for the separate private pickup fixture. Set `FORMLOGIC_PICKUP_PROJECTS` to the directory containing the candidate `FoodOrders/pack` from [stage-pickup.py](../../scripts/suites/stage-pickup.py) and run the private pin check with a fresh output location. The candidate overlays have separate files under `tests/fixtures/suites`. Only the test importer can select them.

## Dashboard and existing installation checks

Use the same reviewed stage and a fresh local dashboard build. The [guest harness](../../scripts/demo-workflows/README.md) uses a private PHP WebAssembly runtime and copies of the sample databases. Keep the same build, engine, stage and application sources until verification finishes.

```powershell
$label = 'suites-guest-' + [guid]::NewGuid()
$engine = (Resolve-Path .git/workspace/zipp-id/crates/zipp-wasm/run-php).Path
$dist = (Resolve-Path .git/workspace/sui-dist).Path
python scripts/demo-workflows/host.py --mysql $env:MYSQL_HOME --dist $dist --staged $catalogue --projects E:/turnkey_apps/apps --php-engine $engine --workers 3 --dashboard --label $label all
python -B scripts/suites/verify-guest.py --projects $catalogue --dist $dist --php-engine $engine --results ".git/workspace/workflows/$label" --report docs/suites/guest.json
```

Repeat the host command with the same label to retry pending cases only. The host checks its own loopback API before launching Chromium and retries a slow first schema initialisation for up to 90 seconds. The verifier requires all 281 slugs at both 1440 × 960 and 390 × 844, a fresh sample session, one business scenario, custom colours, rendered logo, design reset and return to the dashboard. It refuses a missing or failed case. The [summary](guest.json) counts successful non-GET requests separately because some scenarios are read-only and some POST requests are queries. It includes checksums of the private runtime and build entry point. These checks used sample data and local guest endpoints only.

The existing [download contract test](../../formlogic/backend/tests/Unit/SoftnInstallContractTest.php) still requires the downloaded file to match the original archive's SHA-256. It now compares the new installation with the extracted project after the normal `CataloguePresentation` screen decoration. This reflects the existing distinction between signed-off download bytes and the host's display styles. [Suite package tests](../../formlogic/backend/tests/Unit/SuitePackageTest.php) verify all 29 built-in projects against the pins, deterministic copy keys, listing precedence, line endings and changed assets.

## Local evidence on 21 December 2026

- All 281 reviewed packages passed on eight disposable MySQL instances, with 947 assertions including repeat operations. Repeating with `--resume` reused all eight completed shards and produced the same report bytes.
- The standalone importer regression run passed five tests and 107 assertions. Cases include mining, changed listings, insufficient storage, disabled cloud access, manual reuse, interrupted commits, candidate isolation and site scope.
- The suite package unit tests passed three tests and 125 assertions. Rechecking all 281 pins with isolated LF and CRLF copies of the presentation files produced the same digest.
- The guest dashboard passed all 562 scenarios with no potential label clipping flagged. RepairBench reached the sample screen on mobile but exceeded the 12.5-second skeleton wait during the 14-worker run. That case passed unchanged on a single worker. At each width 262 scenarios received a successful non-GET response and 19 did not require one.
- The 48-file pack, marketplace, catalogue, plan enforcement, backup and trash regression selection passed 488 tests and 44,628 assertions with no skips. This included the native backup cases, both mining compatibility projects and the shared package v2 corpus. The run used an isolated working copy with the installer changes and no developer environment file.

Reproduce the selected regression groups from the root of a disposable checkout prepared with the same runtime, UI assets, Composer dependencies and shared fixtures. The selection now includes the three extra suite package tests above, so a fresh run should find at least 49 files.

```powershell
$env:FORMLOGIC_CATALOGUE_PROJECTS = $env:FORMLOGIC_TEST_PILOT_PACKS = $catalogue
$env:FORMLOGIC_NODE_BIN = (Get-Command node).Source
$files = foreach ($group in 'Integration', 'Unit') {
    $pattern = if ($group -eq 'Integration') { '(Pack|Plan|Trash|Backup|MarketplaceTest)' } else { '(Pack|Catalog|Marketplace|Plan|SoftnInstallContract)' }
    Get-ChildItem "formlogic/backend/tests/$group/*Test.php" | Where-Object { $_.Name -match $pattern } | ForEach-Object { "tests/$group/$($_.Name)" }
}
python -B scripts/test-workspace.py --projects $catalogue @files -- --display-errors --display-warnings --fail-on-skipped
```
