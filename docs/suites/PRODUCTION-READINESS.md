# Suite release qualification

**Hold for independent sign-off.** This is an offline release candidate. No deployment, account changes, environment changes on a public host or customer access are part of this work. An installation success grants no access to another app. Production starts with discovery, installation, delivery and experiments off. See [current results](OPERATIONAL-STATUS.md) before scheduling a pilot.

## Build the release

> **Since January 2027 there is one reviewed release of each app, in `catalogue/apps` and `formlogic/backend/resources/softn-packs`.** The pins, adapters and trials are moved with [MOVING-PINS.md](MOVING-PINS.md). The suite release is built from this checkout alone:

```powershell
$rc = '.git/workspace/rc37'
python -B scripts/suites/release/build.py --out $rc
python -B scripts/suites/operations/matrix.py --host $rc
python -B scripts/suites/operations/matrix.py --check
python -B scripts/suites/operations/test_operations.py
python -B scripts/suites/release/package.py --host $rc --out .git/workspace/suite-release.zip
```

The private inputs, the overlay archive and the separate PHP engine of December 2026 are no longer needed: the packages in the checkout contain those changes and SoftN ships the corrected engine. The scripts that rebuilt and rehearsed that first archive (`bundle.py`, `rehearse.py`, `guest_php.py`, `course_candidate.py`) only accepted its package pins. They are in the history of this repository up to release 0.1.63.

## How the first release was reconstructed, December 2026

The tracked stock catalogue has package pins `e24cf8874341676c1dc93b02d849ac977e973f4a1cda96c0d80c53ca19d01212`. Shipping it by itself would lose the upgrades in the [site receipt](site-14.json). The 37 affected packages combine legacy wizard, authority and paired guest changes, including overlapping changes to FL-117 and FL-125. Use the combined pins `36206798c08a661f4bc64b52864570b67ea5be55abc47bdaa86c3827e29e7794` and catalogue index `656121ab4efc3f649e2aa04a892463e3388fbaa7ac4e4179e9a3aae8c59d9603`. [Archived qualification](site-14-qualification.json) belongs to the original deployment. New local test totals are kept separately.

Start with a clean checkout at the recorded source commit. Use the lock files and the repository's existing authenticated SoftN, ZIPP, runtime, bot and build dependencies. Provision PHP with PDO MySQL, PDO SQLite, SQLite3, zip, mbstring, XML, intl and bcmath, Composer, Python 3.11+, native Node 24 and isolated MySQL. For a test checkout run `composer install` under `formlogic/backend` with dev packages. Use the tracked frontend lock under `formlogic/ui` with `npm ci` and `npm run build`, including the prebuild runtime and asset steps. Never copy a developer .env, storage, vendor, database or test browser profile into a release.

Use authorised copies of the original 252 project folders, the seven legacy candidates and the unmodified site-14 overlay. The private input archive created during this run is `.git/workspace/ops22/suite-inputs.zip`, SHA-256 `55dad1f42b88eabc78f27777d114a48fd3be561995cced63130c685c8f5b5b11`. Preserve it in authorised build storage outside Git. A new checkout needs these inputs and the pinned private runtime sources. Do not substitute marketplace downloads or the most recent app checkout. The 29 other packages come from the backend release resources.

```powershell
$work = '.git/workspace'
$inputs = "$work/inputs"
$base = "$work/combined"
$rc = "$work/qualification"
$overlay = "$inputs/site14/overlay.zip"
$ops = 'scripts/suites/operations'
# Verify the private archive digest before extracting to the new inputs directory.
Get-FileHash "$work/ops22/suite-inputs.zip"
Expand-Archive -LiteralPath "$work/ops22/suite-inputs.zip" -DestinationPath $inputs
python -B scripts/suites/release/build.py --catalogue "$inputs/stock" --legacy "$inputs/legacy" --out $base
python -B "$ops/bundle.py" verify --host $base --overlay $overlay
python -B "$ops/schedules/guest_php.py" --host $base --out $rc --zipp E:/repos/zipp.org --offline
python -B "$ops/bundle.py" verify --host $rc --overlay $overlay
python -B scripts/suites/worker-rehearsal.py --host $rc
python -B "$ops/matrix.py" --check
python -B "$ops/test_operations.py"
```

See [engine build prerequisites](../../scripts/suites/operations/schedules/README.md). The corrected PHP guest runtime uses the existing host's Web Crypto provider. Validate the original SHA, allowed imports, memory cap, ID uniqueness and failure without entropy. Check `node -p process.platform` on the actual server account. A Windows launcher in a Linux path fails guest startup. Keep the separate short-course package trial out of this release until it has its own approved pins, catalogue, visibility hints, populated upgrades and tests.

To reproduce the private inputs from authorised source folders use `bundle.py inputs --base STOCK --legacy LEGACY --overlay ORIGINAL_ZIP --out .git/workspace/suite-inputs.zip`. Use a fresh build of the UI inside the private workspace. Preserve the output including index.html and the service worker. The packaging command verifies both browser manifests against the supplied UI, host and drivers, verifies the evidence matrix and requires no tracked source changes in the release paths. Repeat those browser tests and commit their reviewed evidence locally when rebuilding on another platform.

Re-run the checks in [the release ledger](README.md), [the test record](OPERATIONAL-STATUS.md) and the staging-only release scripts before packaging. Do not carry over test results after changing the app, UI, permissions, selector or runtime.

```powershell
$archive = "$work/qualification.zip"
python -B "$ops/bundle.py" build --overlay $overlay --host $rc --dist "$work/ui-release/formlogic/ui/dist" --out $archive
python -B "$ops/bundle.py" inspect --out $archive
```

On an isolated Linux staging copy use the exact same catalogue, authorised vendor dependencies and guarded build. Run the following with a fresh private archive and matching .sha256 sidecar inside .git/workspace. The test extracts and hashes the bundle, injects isolation checks in exactly five entry points and rejects any other change to those entry points. It provisions disposable databases, checks legacy and clean migrations, exercises the two pilot jobs, restores to a second database and compares reopened guest state. The public UI is tested separately against this build.

~~~sh
python3 -B scripts/suites/operations/rehearse.py --archive .git/workspace/qualification.zip --host .git/workspace/qualification
~~~

The archive is marked `promote=false`. This is a private qualification artifact. Never promote that archive directly. It carries the UI, API, reviewed connection recipes, 252 indexed projects plus backend packs, additive migrations, runtime provenance, release identities, a SHA-256 file manifest and the operational matrix. Store the companion digest independently. Install PHP dependencies in the private release root with `composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader` against the packaged lock. Provision the normal platform-specific FormLogic launcher from its authorised build separately. Never expose the catalogue, API source, operator files, test artifacts, logs or backups under the web root. Use the existing public entry point routing and permissions. Restore the Linux runner's execute bit after unpacking if necessary.

## Configuration and staging

Start from [suites.env.example](suites.env.example). CLI and web must load the same catalogue, site policy, private configuration, version, host clock and storage. The following commands print a template without secrets. They make no changes to the environment.

```sh
python -B scripts/suites/operations/profile.py development S16
python -B scripts/suites/operations/profile.py test S16 C209
python -B scripts/suites/operations/profile.py staging S12 C156 C157
python -B scripts/suites/operations/profile.py production S12
```

- On development and test, use disposable owners, synthetic sites and random per-environment secrets. On staging use the exact S16 and S12 pilot rules in [worker operations](worker-operations.md), an independent reviewer and a separate denied tenant. Use the same stable private workspace connection epoch for each web and worker process. Supply an independent handoff key of at least 32 bytes when required. Never put actual values in receipts. Additional shared workspace flags may affect standalone features, so reconcile existing policy before changing a host.
- A generated selection template shows the union of runtime gates for requested routes. A shared gate can expose other previews. It never replaces site restrictions, reviewer eligibility, mapping validation, grant scope or a signed-in owner's confirmation. Never enable every review family, the X002 trial, or a write gate for a read-only pilot. AI, voice, OAIY and Aokie remain separate opt-ins.
- Compare installed IDs, project digests, grants, versions, seat and storage quotas and migration stamps against the release. If a customer has a newer version or local customisation stop that upgrade. Back up its complete native project and database, version history and references. Obtain explicit choices for incompatible, ambiguous, unattached or differently scoped apps. Reuse only a compatible exact match. Never reinstall over an unknown project.

## Procedure after explicit release authorisation

1. Freeze writers and scheduler at a safe boundary. Retain the prior release, runtime and catalogue together. Back up MySQL, native app files and consistent SQLite stores including journals, immutable release config, permissions and key material using the site's approved private backup procedure. Restore a copy to a different staging target and check business records, identities, receipts, revoked grants and counts before proceeding.
2. Compare the actual target to the archived receipt. Stop for any newer overlay, migration or package. Rehearse the complete API, frontend, runtime and indexed catalogue in a new private directory. Confirm the host is configured to serve only the correct public assets. Keep rollout paused. Compare CLI inventory and HTTP results, validate both additive migrations and reapply them idempotently as documented in [worker operations](worker-operations.md).
3. On a disposable clean instance and restored populated copy, check desktop and mobile sign-in, target selection, one confirmation, session closure, replay, queue recovery, zero automatic grants, app launch and a saved record after reload. Rehearse cancellation, withdrawal, selection restore, upgrade, repair, detach and reattach. Repeat denial using another business and require a distinct recipient where applicable. Verify the actual business state in the destination. Escalate failed case, duplicate effect, cross-site access, missed heartbeat or stuck lease.
4. Only if authorised after sign-off, atomically switch compatible code and catalogue together. Run the worker under the backend service account with the documented schedule, locking, heartbeat and alert checks. Enable approved exact pilot selections first. Compare job status, installed version, app link direction and route health with the staging receipt. Share no data until the owner reviews the specific fields and reviewer. Broaden access only after separate approval.
5. On failure pause admission and delivery, stop new scheduler claims, retain receipts and logs and reconcile any in-flight operations. Withdraw invalid grants. Restore the prior compatible code, runtime and index. Restore data from the proven recovery point only when required and explicitly authorised, accounting for any newer writes and revocations. Never replay a business side effect just because an acknowledgement was lost. Recheck restored identity and application state, apply smoke tests and require a positive recovery decision before resuming.


## Refresh qualification evidence

Use a disposable checkout and an unused log directory for each command. The apps are read from the host. `$apps` is the tree of the app sources with their own tests, see [MOVING-PINS.md](MOVING-PINS.md). Run the existing 37-path release scripts, [browser and industry runs](owner-journeys.md), [dashboard tests](ui.md) and [scheduling tests](../../scripts/suites/operations/schedules/README.md) as well. Compare generated receipts to their previous versions before updating any evidence.

~~~powershell
$apps = "$work/projects"
$proof = "$work/new-proof"
python -B "$ops/qualify.py" --host $rc --out "$proof/installs" --jobs 3
python -B "$rc/scripts/suites/verify-imports.py" --projects "$rc/catalogue" --out "$proof/imports" --jobs 8
python -B "$ops/reviews.py" --host $rc --logs "$proof/reviews" --jobs 4
python -B "$ops/pairs.py" --host $rc --logs "$proof/pairs" --jobs 5
python -B "$ops/workloads.py" --host $rc --apps $apps --logs "$proof/apps" --jobs 4
python -B "$ops/collect.py" --host $rc --apps $apps "$proof/apps/result.json"
~~~

Stop on any unsuccessful exit. A failed workload must run again on the same build. Use --resume only for an unchanged job, or supply distinct successful retry groups alongside the original result to collect.py. A changed guest, assertion, fixture, API, runtime or catalogue requires a fresh qualification. The workload driver executes the contiguous guest API section of each trusted local container-suite.mjs. It verifies the archived package and pinned schema. It first adds the records that some tests work with, `tests/starting-records.sql`, as an install starts without them. It excludes later browser, persistence and migration sections, which require their own testing.

The installer writes operational-installations.json directly. Compare imports/imports.json, reviews/combined.json and pairs/result.json with operational-imports.json, operational-reviews.json and operational-pairs.json before replacing their respective copies in docs/suites. Verify all affected archives, source stamps, case IDs and decision types. Run matrix.py --host with the guarded release, matrix.py --check and test_operations.py. Cold and warm service timings vary and belong to the machine that ran the test. Never carry over a passing release decision when an input changes.
