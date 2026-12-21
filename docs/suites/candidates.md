# Local suite trials

Use a disposable development machine and the reviewed application sources. These tests neither dial a phone nor contact an external service. All guest records are synthetic. Never publish a generated checkout.

## Combined catalogue

[The builder](../../scripts/suites/stage-candidates.py) requires the full [reviewed public stage](../../scripts/demo-workflows/README.md), development dependencies and a new output directory below `.git/workspace`. It verifies the current 281 public packages before copying any application. It checks all 281 again after inserting the eight trial releases. The expected digest for the combined file is fixed in the script. A different release, archive, manifest, schema, application source, install document or price stops verification.

| Package | Public version | Trial version | Purpose |
| --- | --- | --- | --- |
| FL-001 | 1.1.0 | 1.1.1 | Owner-approved kit reservation and receipt |
| FL-111, FL-112, FL-115, FL-116, FL-117 | 1.0.0 | 1.0.1 | Mining, haul road, quarry and standby workflows |
| FL-113 | 1.0.0 | 1.0.2 | Component assessment, rebuild and return review |
| Food Orders | 1.2.1 | 1.2.2 | Explicit kitchen pickup review |

The [private checkout](../../scripts/suites/candidate-guard.php) accepts test or development mode on a disposable loopback host. Web requests require the PHP development server and a local, non-forwarded origin. Database settings must identify an isolated test name and non-default port. The script checks that the worker, report and HTTP entry points reject production mode. It never copies developer dotenv files, uploads, guest storage or credentials. The only changed release data are the pin file and matching digest in this isolated copy. A public installation continues to use its own reviewed packages. Existing customer installations are never converted by this builder.

Run the following in PowerShell from the repository root. The commands use the same project and compiler layout as [the mining](../workspace/mining.md), [rebuild](../connections/installed.md), [hire](../connections/hire.md) and [pickup](route-verification.md) instructions. Use a separate fresh directory for each run. Check each command succeeded before continuing.

```powershell
$apps = 'E:/turnkey_apps/apps'
$public = (Resolve-Path .git/workspace/live7/catalogue).Path
$build = Join-Path .git/workspace ('suite-review-' + [guid]::NewGuid())
$env:MYSQL_HOME = 'C:/wamp64/bin/mysql/mysql8.4.7'
python -B scripts/stage-mining.py --projects $apps --out "$build/pilot"
python -B scripts/connections/stage-rebuild.py --projects $apps --staged "$build/pilot/staged" --out "$build/rebuild"
python -B scripts/connections/stage-hire.py --projects $apps --staged $public --out "$build/hire"
python -B scripts/suites/stage-pickup.py --projects $apps --out "$build/pickup"
python -B scripts/suites/stage-candidates.py --projects $public --pilot "$build/pilot/staged" --rebuild "$build/rebuild/staged" --hire "$build/hire/staged" --pickup "$build/pickup/staged" --out "$build/host" --verify
```

The stage uses `host/catalogue` and `host/formlogic/backend` together. The browser harness must use the same backend for both HTTP and the CLI worker. Rebuild from the current tree after service changes. The file `host/candidate-build.json` records the two package inventory digests and changed versions. It confirms the build only. The optional `--verify` step uses the [isolated database launcher](../../scripts/test-workspace.py) and fails if a selected test is skipped. The [combined setup](../../formlogic/backend/tests/Suites/CombinedSuiteBuild.php) instantiates the production `SuiteImporter` and `SoftnPackCatalog` directly with no override of package pins.

### Local results on 21 December 2026

- Rebuilding the source projects reproduced all eight trial archives byte for byte. The public pin digest began with `e24cf887`, the private digest with `bc5be4ed`.
- The installed combined selection passed nine tests and 860 assertions. The standard catalogue with separate per-test fixtures also passed seven tests and 339 assertions. Tests kept the extra lookup and review inbox switches off.
- The [installed operator report](../../formlogic/backend/tests/Integration/SuiteCombinedTest.php) found 281 verified packages. With ordinary workspace and suite delivery enabled, 45 C routes were available for owner review. Turning on the private X002 trial raised this to 46. There were zero approved or active routes at this point. Availability alone grants nothing.
- A saved Equipment Hire 1.1.0 inventory remained unchanged. Reusing it for a 1.1.1 plan was refused. Explicitly requesting a separate copy created one new empty app and preserved the old name and records on replay.
- [Suite route tests](../../formlogic/backend/tests/Integration/SuiteRoutesTest.php) exercised C001 on 1.1.0 and the reviewed 1.1.1 release, plus C004 on 1.1.1. The 1.1.0 release remains ineligible for C004. FL-195 1.0.1 differs from 1.0.0 in its frontend and manifest. The unchanged conference backend, migrations and schema supported a C415 room closure lookup. Lifting the closure invalidated that lookup. Only a published session became eligible for C246. After AV owner approval the receipt replay left one event. The test also exercised mining recovery and the separately approved [quarry movement and compensation](../../formlogic/backend/tests/Integration/SuiteQuarryTest.php).
- [Kitchen pickup](../../formlogic/backend/tests/Integration/SuitePickupReviewTest.php) used the authenticated order endpoint with a simulated Aokie source reference. The guest returned the same AUD 39.00 ticket on replay and identified the phone origin. An owner had to confirm the site, review the fields and approve the link. A ready order reached the review inbox. Collection remained a separate action. No payment, voice gateway or live call was tested.

## X001 site diary and handover

[The private resolver](../../scripts/suites/diary/SiteDiaryTrial.php) runs only from a test CLI on the temporary database created by the workspace launcher. The [test](../../formlogic/backend/tests/Integration/SuiteSiteDiaryTest.php) installs S03 through the normal planner and worker. It imports SitePulse separately with a second receipt because SitePulse is outside the public S03 selection. The trial validates both original archives, the installed projects, backend source, manifests and schema hashes. No release archive is rewritten.

SitePulse lacks a verified observation time. The owner must specify that time in UTC, select a current open defect, its active project and the property in handover, then approve the field preview. This decision expires within a day. The trial shares only scoped references for the site and defect plus the observed time. It checks site, business, installation, reviewer, permissions, current status and the approved digest on each decision. The journal records acceptance or rejection. It cannot modify the property's defects, issue a report or complete a handover.

The following exercises one property with the shipped runtime. The test checks duplicate submissions, mismatched projects, site and business isolation, a different owner, expired and changed permissions, changed observation time before and after approval, a paused workspace and a defect verified before acceptance. The delivery worker, HTTP layer and public catalogue do not expose the X001 resolver. A supported observation field or owner attestation flow and separate approval of this integration are still required.

```powershell
$env:FORMLOGIC_SPECIALIST_PROJECTS = '1'
$env:FORMLOGIC_DIARY_TRIAL = '1'
$env:FORMLOGIC_DIARY_SOURCES = 'E:/turnkey_apps/apps'
$env:FORMLOGIC_DIARY_MULTI_PROPERTY = '0'
$public = (Resolve-Path .git/workspace/live7/catalogue).Path
python -B scripts/test-workspace.py --projects $public tests/Integration/SuiteSiteDiaryTest.php -- --fail-on-skipped --fail-on-warning --display-warnings
```

## Repeated writes on the private PHP engine

The released ZIPP PHP guest can generate the same record identifier in separate requests. FL-028 reported a duplicate property code on a distinct second property. FL-096 failed during a second approval and FL-178 during creation of a second team. The [source patch](../../scripts/suites/zipp-php-random.patch) uses the standard `getrandom` Web Crypto backend for PHP `random_bytes` in WebAssembly. An unavailable provider fails the operation. No guest package, identifier or existing row is rewritten.

[The offline builder](../../scripts/suites/private_php.py) reads ZIPP v0.0.50 at `b23bfba9d31c5bf7e9259a56fd26bde795ad6e9c` with Git archive. It verifies the patch and every changed source file. It builds the locked PHP feature in a fresh directory under `.git/workspace`, checks the host import allowlist and memory ceiling, then records local byte hashes in `trial.json`. Rust embeds build paths, so a different directory can produce a different binary digest. [The test launcher](../../scripts/suites/test-native-php.py) accepts the freshly built files in that invocation or the specific previously audited pair recorded in [guest.json](guest.json). It replaces files only in a temporary backend copy and runs the two named test files against a fresh loopback database. It never installs the runtime in FormLogic.

Continue from the PowerShell setup above. The local build used Windows x64, Python 3.11.6 with tar extraction filters, Git, Node 24.19.0 with Web Crypto, Rust and Cargo 1.92.0, the `wasm32-unknown-unknown` target, cached locked crates and wasm-bindgen CLI 0.2.126. It needs no network access.

```powershell
$env:FORMLOGIC_DIARY_MULTI_PROPERTY = '1'
$env:FORMLOGIC_TEST_REPEAT_WRITES = '1'
$build = Join-Path .git/workspace ('php-trial-' + [guid]::NewGuid())
python -B scripts/suites/test-native-php.py --zipp-source E:/repos/zipp.org --out $build --projects $public tests/Integration/SuiteSiteDiaryTest.php tests/Integration/SuiteLookupTest.php -- --filter="testOnlyExplicitDiary|testCurrentLabel|testScheduledFixture" --fail-on-skipped --fail-on-warning --display-warnings
```

To repeat with the exact earlier reviewed pair, substitute `--php-engine .git/workspace/zipp-id/crates/zipp-wasm/run-php` for `--zipp-source E:/repos/zipp.org --out $build`. This path is local to the original test machine. A fresh checkout should use the source build.

### Local results on 21 December 2026

- The one-property X001 trial on the published engine passed one test and 54 assertions. The second-property option reproduced the duplicate error with that engine.
- The repeated-write run passed three tests and 135 assertions using both the previously reviewed pair and a fresh source build. This covered FL-028 with a second property and the [FL-096 and FL-178 lookups](../../formlogic/backend/tests/Integration/SuiteLookupTest.php) with the second write enabled. The two lookups also passed separately with 78 assertions. The two runtime runs exercise the same cases.
- The fresh build verified 52 allowed host imports and one private memory with a 1 GiB maximum. Its WebAssembly SHA-256 began with `3af14584` and glue SHA-256 with `7fef00fb`. The loader rejected an unlisted prebuilt pair, unapproved test files, a custom bootstrap and contradictory source options. The builder rejected an existing directory and a target under the installed runtime.
- PHPStan reported no errors across the eight PHP files used for these private trials.

No macOS, Linux, other CPU architecture or production hosted runtime was tested. An upstream ZIPP release, runtime review and separate distribution checks remain necessary before customers can use the fix.
