# Suite implementation changelog

## Requalified on SoftN 0.0.66

29 December 2026. Local work only, on disposable workspaces with synthetic data. No deployment, activation or grant.

SoftN 0.0.66 (ZIPP 0.0.56) installs every SQLite trigger an app declares. The earlier engine left some out: FL-202 received 2 of its 11. It also applies declared migrations before the app starts and records them in `_softn_migrations`. Two test fixtures broke an FL-202 rule that is now enforced, because they added a selection to a gallery that was already locked. They now add it while the gallery is published and lock the gallery afterwards, as the app does. The native upgrade rehearsal reads both migration tables. No app, adapter or permission changed.

| Record | Repeated on the new runtime |
| --- | --- |
| [Media reviews](../connections/reviews/media.json) | 23 tests, 1,142 assertions |
| [Limited connections](inbox.json) | 380 routes, 555 tests, 548 checks, 37,381 assertions |
| [Refused routes](unavailable.json) | 25 tests, 1,481 assertions |
| [Release 37](release-37.json) | 96 tests, 5,019 assertions, 51 populated stores, 37 native upgrade cycles and 25 owner browser paths at 390 and 1440 pixels |
| [Handoff browsers](paired-browser.json) | 20 paths, repeated because the page loading in `App.tsx` changed |

The [operational reviews](operational-reviews.json) describe a separate release build with its own copies of these files, so they were not repeated.

## Website update after qualification

On 22 December 2026 the owner authorised a push to GitHub and a website update. [Build 2026-12-22.16](site-16.json) preserves the existing access settings, all 37 upgraded apps and SoftN 0.0.62. The qualification history below predates that update.

## 22 December 2026

Local work since 4f6a40f8 on main. All data written during testing was synthetic. No live activation, production migration, publication or push. The [Google acceptance document](https://docs.google.com/document/d/1LUqg0ws4A1a8__ND-jM_Bedt_pNTcHZqcxUJKlplEmU/edit) and the individual industry cases are the release criteria.

| Local changes | Implementation | Evidence and boundary |
| --- | --- | --- |
| eece9cfd | Refreshed hire evidence after checking the changed visibility list. | Four real hire tests, 307 assertions and 138 UI tests. No permission change. |
| 7db3f02c | SuiteBlueprint keeps the reviewed operation, allowed fields and adapter revision when delivery is disabled. | A customer can install first, then enable an eligible path without reinstalling the suite. No new grant during installation. |
| 8a62575f and 88aa3816 | Services/Suites, worker commands, migration checks and pilot scheduling. Recheck the selected owner, business, site and exact configuration. Repair bindings, change configuration, restore a previous selection, resume and detach without erasing apps. | Isolated worker, migration and restore checks in [worker operations](worker-operations.md). A selection restore preserves business writes. |
| 0546fdb2, e3a32095 and 83d56a9a | Suite picker, plan, installation, dashboard, setup, history and recovery pages. Reuse the target and reviewed defaults. Keep explicit evidence, consent, owner and independent member actions. | [UI tests](ui.md) distinguish mocked responses from real signed-in browser exercises. |
| f1fd7c27 | SuiteHome, SuiteReadiness, SuiteSchedule, SuiteReport, SuiteStore and controller access checks. Resolve actual installed versions and launch targets, scoped appointments, site membership, revocation, setup reasons and recovery. | S16 rental reopened after cancellation, access and health assertions. Metrics depend on guest support. |
| 88d4918d, e553142f, ca5f41bf and da2b1e56 | Browser and scenario drivers under scripts/suites/release and scripts/suites/scenarios. Continue past the five evidence forms, separate proposal and review, check recipient visibility, replay and destination records. | [Browser receipts](owner-journeys.json) and [11 business examples](installed-scenarios.json). |
| 9458673c and 0ad4d977 | Combined package compiler, reviewed blueprint comparison, install timing, historical receipt separation, CLI request guard, handoff builds and current trial receipts. | Release 37 tests use the current assertion totals. [Original qualification](site-14-qualification.json) remains tied to the older deployment. |
| d15c3fd9 and 75d52beb | Reproducible PHP guest randomness correction and seven scheduling, equipment and workforce cases. Separate course patch for certified attendance. | [Scheduling evidence](../../scripts/suites/operations/schedules/business-scenarios.json). Never substitute course pins into the original release. |
| scripts/suites/operations | OperationsTest, pairs, reviews, workload harness, receipt checks, configuration templates, matrix generator, protected package builder and restore rehearsal. CI compares the evidence with the catalogue and rejects missing, incompatible and promoted records. | [Status](OPERATIONAL-STATUS.md), [operational matrix](operational-matrix.json) and [private release procedure](PRODUCTION-READINESS.md). |
| scripts/suites/operations/supervisor | Separate FL-111 supervisor approval experiment with a guest migration, current membership checks and an independent decision. | [Authority limitations](../../scripts/suites/operations/supervisor/README.md). Excluded from qualification pins. |

Run `git diff --name-status 4f6a40f8..HEAD` for the complete file inventory. Resume from the operational report and re-run evidence checks before modifying a pin. Existing standalone app projects and user attachment files are outside the commit set.
