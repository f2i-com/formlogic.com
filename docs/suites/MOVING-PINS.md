# Moving the pins to new app versions

FormLogic's suites install 281 reviewed apps and nothing else: 252 in `catalogue/apps` and 29 in `formlogic/backend/resources/softn-packs`. `catalogue/apps` also holds apps that no suite uses. They are not pinned. A changed package is refused until the pins name it, and a connection between two apps is refused until its trials ran on exactly these versions. So new versions need the steps below, in this order. All of it runs on a development computer with disposable databases. Nothing here touches a host installation or approves a connection.

There is one reviewed release of each app. Before January 2027 the checkout pinned the first versions and the suite release build patched 37 apps on its own. Those changes are part of the published apps now, and the build only verifies them.

## What depends on a package

| Layer | Files | Moved by |
| --- | --- | --- |
| Pins | `resources/suites/pack-pins.json`, `SuitePackage::DIGEST` | `scripts/suites/move-pins.py` |
| Adapters: version, schema and PHP source digest of each app | `Services/Workspace/ReviewedApps.php`, `resources/workspace/suite-*.json` and the older manifests beside them | `scripts/suites/reviewed-apps.py`, called by `move-pins.py` |
| App tests and installations | `docs/workspace/qualification/{source,staged}`, `docs/workspace/bundled.json` | `scripts/qualify-softn.py`, `tests/Qualification/BundledWorkspaceTest.php` |
| Connection ledger | `docs/connections` (schemas, reports, reviews, `ledger.json`), then `suites/catalogue.v1.json` with `SuiteCatalogue::DIGEST`, `suite-adapters.v1.json` with `SuiteRoutes::PIN`, `workspaceManifests.generated.ts` | `scripts/connections/*`, `scripts/suites/compile.py`, `adapters.php` |
| Suite trials | `docs/suites/*.json` that name the pins or a file that changed | the trial that wrote them |
| What a site really received | `site-14.json`, `site-14-qualification.json`, `site-16.json`, `qualification-rc2.json`, `business-scenarios-2026-12-22.json` and the dated sections of the guides | **nothing** |

An adapter reads an app's tables through fixed SQL, so a new version is safe for it if the tables, columns and rules it uses are still there. `move-pins.py` cannot know that. It only writes the facts down, and the trials of the connection ledger have to show it. If a trial fails, find out whether the app or the adapter is right. Do not change an app to please an adapter.

## Before you start

- Put the packages in place, and every code change that will ship with them. The records contain digests of host files such as `public/index.php`, `src/Services/NativeAppService.php`, `ui/src/App.tsx` and `ui/src/lib/api.ts`. A later edit of one of them makes a record stale and CI refuses it.
- A redesigned app needs its entry in `resources/catalogue-designs.json`. The sandbox trial takes the colours and the way of working from it.
- `.git/workspace/projects` is the tree the scripts read: `<code>/pack`, `<code>/source` (the unpacked archive) and `<code>/tests` (the app's own tests) for each of the 252, and `_shared`. The tests of the 29 go to `<slug>/tests`.
- Set `MYSQL_HOME` to a MySQL 8 folder and `FORMLOGIC_NODE_BIN` to Node. Unset `PUBLISHED_SOFTN_PACKS_DIR`.

## The steps

```powershell
$p = '.git/workspace/projects'; $w = '.git/workspace'; $dist = 'formlogic/ui/dist'

# 1. Pins and adapters
python -B scripts/suites/move-pins.py

# 2. Each app on its own
python scripts/qualify-softn.py --projects $p --out $w/q-source --domain --workers 5
python scripts/qualify-softn.py --staged $p --out $w/q-staged
0..25 | % { python scripts/qualify-softn.py --projects $p --out $w/q-imports/$_ --imports --shard $_ --workers 3 }
0..2 | % { $env:BUNDLED_SHARD = $_; python scripts/test-workspace.py --projects formlogic/backend/resources/softn-packs tests/Qualification/BundledWorkspaceTest.php }
#    Merge the 26 import matrices with --evidence, copy both results to docs/workspace/qualification.

# 3. Connections
python scripts/connections/probe-schemas.py --projects $p --staged $p --briefs <catalogue.json of the briefs>
python scripts/connections/acceptance.py --projects $p
python scripts/connections/recheck.py --all --run --moved --projects $p --logs $w/connections --jobs 5
python scripts/connections/refresh-reports.py --logs $w/connections
#    reports.py, request-report.py, session-report.py, ledger.py, checkpoint.py <each report>, ledger.py again
python scripts/suites/compile.py           # then SuiteCatalogue::DIGEST
php scripts/suites/adapters.php            # then SuiteRoutes::PIN
php scripts/connections/workspace-manifests.php

# 4. The UI of these manifests
npm --prefix formlogic/ui run build

# 5. Suites
#    SuiteInstallationTest in four shards, then progress.py --record <the four logs>
python -B scripts/suites/verify-imports.py --projects $p --out $w/imports --jobs 3 --report docs/suites/imports.json
python -B scripts/suites/authorities/stage.py --out $w/authorities --record
python -B scripts/suites/handoffs/matrix.py --out $w/handoffs --record
python -B scripts/suites/handoff-browser.py --out $w/paired --dist $dist --route all
python -B scripts/suites/verify-inbox.py --record --jobs 5 --logs $w/inbox
#    SuiteUnavailableTest, then progress.py --record-denials <its log>
#    the public suite pages and the sandbox of all 281 apps: see imports.md

# 6. The release build and its trials: release-37.md. It needs the records of step 5.
# 7. The operational record: PRODUCTION-READINESS.md. It needs the host of step 6.

# 8. What CI checks. Commit the code first: verification.json and progress.json name the commit that was tested.
#    Repeat progress.py --record and --record-denials with the logs of step 5 on that commit.
python -B scripts/suites/progress.py
python -B scripts/suites/operations/matrix.py --host $w/rc37
python -B scripts/suites/progress.py --check
python -B scripts/suites/operations/matrix.py --check
```

Steps 2 and 3 can run side by side, and so can the trials within steps 5, 6 and 7. Each of them starts its own MySQL with a folder of its own. Keep six at most on one computer: a browser trial that waits for a busy processor fails for that reason alone.

## Receipts

A receipt says what a site had on a certain day. It stays as it was when the pins move. `progress.py` checks it against the qualification archived with it and then compares that qualification with the present release, which may not cover fewer routes, apps or checks. Until the present packages have been deployed, the reports say so in words: "The present packages have not been deployed yet", and `packagesPublished` is false for each route. After a deployment write a receipt of its own, as `site-16.json` was written beside `site-14.json`, and point `site_receipt()` at it.

## What an installation notices

- The pins digest is part of the rollout rules in `SUITES_ROLLOUT`. A host with such rules needs rules with the new digest. Without them suites stay paused.
- A connection accepts the pinned version only. An app that was installed in an earlier version keeps working, and its workspace link is refused as `unreviewed_backend` until the app is updated. Look for active rows in `workspace_links` before the release.
- New installations may start from another `schema.sql` than upgraded ones. `release/upgrade.py` and `release/native-upgrade.py` open populated databases of the earlier versions with the new ones. Name every version that customers may still run.
- A host that keeps its own copies of suite files through the updater needs new copies, see [the release package](release-37.md).
