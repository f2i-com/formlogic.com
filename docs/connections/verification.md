# Local verification · 21 December 2026

The submitted [inventory](design/connections.json) has SHA-256 `3ac7588b25b2da95cb1a54c47ffe323d91bd6876dd2e4e123f46c6a39e92b1f7`. It matches the standalone JSON attachment byte for byte. The design files were supplied individually. The [offline review](explorer.html) was generated locally. No accounts, customer records or service connections are needed to use it.

## Installed workflow checkpoint

The [installed workflow report](installed.md) records 45 locally eligible subsets, 292 routes with narrower installed pack evidence and 113 schema limitations. Of the 100 workflows available to exercise on disposable installations, 31 are lookups, 54 stop at review, 14 can perform a specific native action and one returns verified completion. C041 and the 54 reviews still have outstanding design requirements. All 450 start disabled.

All standard-policy proposals with installed pack evidence in waves 1–3 now have a wizard workflow. The 12 media reviews ran as part of 23 installed media tests with 1,142 assertions. The three further service and supply checks passed with 196 assertions. Six UI tests exercise the additional time and product confirmations and verify that changing the mapping clears them. Every review checks the installed versions against the pinned schema and backend inventory. Review-only connections do not execute the requested work.

The full staged recheck completed 471 tests with 17,016 assertions across five suites. That run used the prior route snapshot. The focused service, supply and media suites above cover the later additions. The test total includes all 450 design pairs and policy or denial checks. It is not a count of enabled connections.

## First review of every route

| Wave | Eligible subset | Further installed previews or pilot paths | Schema limitation | Total |
| --- | ---: | ---: | ---: | ---: |
| Mining | 6 | 10 | 2 | 18 |
| Common capabilities | 1 | 28 | 3 | 32 |
| Further routes | 20 | 118 | 50 | 188 |
| Specialist | 0 | 154 | 58 | 212 |
| **Total** | **27** | **310** | **113** | **450** |

The [live coverage file](coverage.json) is regenerated with the ledger. These historical figures are from the first completed review. The 27 eligible subsets are read-only. A tested review request can have a local pilot path while still awaiting approval for the full design. The 113 schema-limited routes have confirmed gaps or a deliberate denial. Do not count a passing refusal as a working integration.

The [schema inventory](schemas/index.json) identifies 2,868 tables and 12,618 registered operations across 250 numbered apps. Six original hints do not exist. C221 uses kit_components. The other five discrepancies concern FL-181 membership coverage. See the per-route verified alternatives in [the ledger](ledger.json). [Original application checks](regression.json) passed for all 250 apps. These results concern the tested pack versions and do not confer grants.

## Checks preceding the installed workflow checkpoint

- **Backend.** The isolated Composer run on NTFS finished with 6,159 tests, 86,739 assertions, 356 skips and no failures. It used a disposable snapshot from before the last specialist batches and review refinements. The later files were exercised in the separate installed-pair and journal suites. PHPStan passed. The default Composer suite skips opt-in guest fixtures, which require the pack trees described in the guide.
- **Contracts and journal.** 900 per-route tests passed with 43,943 assertions. The policy projection accepted 438 synthetic cases and refused 12 incompatible workforce field sets. The journal suite uses a synthetic inbox for replay after a lost acknowledgement. See [the field rules](policy.md).
- **Independent installations.** All 450 rows have a pair version, test evidence and a suite selection. The original staged packs, rebuilt mining packs and private equipment candidate use different suites. Selected domain fixtures use synthetic records in installed guest databases. Only the reviewed guest paths use native writes. See [the hire race](hire.md) and [mining walkthrough](../workspace/walkthrough.md).
- **Review decisions.** 127 cases in the field service, request, roster and session suites passed with 4,051 assertions. Positive previews exercised the MySQL journal. They verified repeat submission, current permissions, approved digests, duplicate decisions, redacted export and refusal of native execution. The remaining cases checked explicit refusals.
- **Browser.** The signed-in pilot checked proposal, approval, stock posting, reopening and revocation. It verified the open shift action and wrong-site exclusion. A separate C154 session checked a live equipment reference with no commands and revocation. Keyboard, print and layout checks passed at 360, 390, 768 and 1,440 pixels. The explorer passed offline at 360 and 1,440 pixels.
- **UI regression.** Vitest passed 6,497 tests with 227 skips. The UI Playwright project passed 92. The broader Playwright project passed 194 with 14 environment skips before the last export changes. The focused export checks, signed-in browser tests, lint, type checks and production build were repeated. Each suite is reported separately to avoid counting overlapping checks as unique tests.
- **Migration.** The populated baseline, upgrade, rollback and reapplication all passed on disposable databases. See [the runbook](../workspace/mining.md) for schema stamps and preservation checks.

## Issues found during verification

The original backend run exposed a workspace suspension test that counted only the links it created. It now checks all active links before and after suspension. A saved request time limit from a streaming test also affected later CLI tests on Windows. The PHPUnit subscriber restores the runner limit at the end of the test. A test run using the drive root for temporary files triggered fixture path guards. A subsequent exFAT run could not create the junction required by the installer tests. Use a dedicated temporary directory on NTFS for the full Windows suite.

A browser fixture initially waited for a download without implementing the fresh export check. The fixture now verifies the new authorization request. The accepted export uses a current permission and receipt check. A material collection fixture also initially violated a native order transition. It now packs the order before pickup and was retested in isolation.

## Remaining decisions

- For C156, retain the open safety action and require an authorised removed core. Only the private FL-113 1.0.2 candidate offers the native assessment and optional local fault code.
- Exact time, room and capacity checks must be revalidated in the owning calendar at reservation time. A point-in-time preview cannot reserve capacity.
- An accepted finance review cannot post, settle or pay. A routing alias cannot prove identity, collection authority, eligibility or access. Keep every specialist route disabled pending its required review.
- Treat the compiled design as a maximum allowed field inventory. The customer-facing host workflow, permissions, native domain action and receipt must be implemented and reviewed separately wherever the ledger calls for them.

## Site update on 21 December

Site build `2026-12-21.3` uses the original 0.1.57 release and SoftN 0.0.62 with a locally verified overlay. The site retains the existing schema bootstrap, the original SoftN catalogue, all customer storage and its existing database schema. No connection was activated. The public overlay includes the disabled 100-workflow checkpoint. The 56 configured request pickers plus two service reminders account for 58 of these workflows. Private candidate packs were exercised only in disposable installations. Use the [resume instructions](README.md) for the next checkpoint.

The isolated backend regression snapshot ran 6,378 tests with 87,942 assertions and 574 skips. Changes after that snapshot used targeted suites. The production UI build passed type checks, lint and 6,539 tests with 227 skips. All 28 focused Playwright tests passed. An additional disabled-schema test and an archive suspension test passed with 116 assertions. The server's read-only schema checks and pre- and post-switch account, form, app and membership counts matched. Reconciliation reported no discrepancies.

Public checks verified demo sign-in from the landing and login pages, a reload with 61 apps and a disabled workspace response. Food Orders, Dog Walking, Quarry Weighbridge, Practice Room Bookings, Equipment Hire, Community Garden and Branch Opening Checklists rendered across desktop and phone sizes. A mobile browser with the timeout helper disabled and the first guest script deliberately blocked recovered with a single Food Orders session. These tests do not establish which condition affected a particular visitor.

The [per-app preview report](preview-checks.json) covers 252 external packs on isolated hosts. The viewer reported ready for all 252 and the 350 initial data requests succeeded. Twenty-one apps had optional setup failures. FL-248 loaded data but still showed the first-run screen. Fresh templates for ten apps with local name fields, eleven requiring the first settings revision and one with a different setup endpoint all opened populated dashboards. The 22 browser rechecks made 24 successful initial data requests. The focused PHP suite passed 68 tests with 449 assertions. Repeat the seed checks with the original staged projects.

```powershell
$env:FORMLOGIC_SPECIALIST_PROJECTS='1'
python -B scripts/test-workspace.py --projects .git/workspace/staged tests/Integration/MarketplaceSeedTest.php tests/Unit/MarketplaceDemoPlanTest.php tests/Unit/MarketplaceSandboxAndPluginsTest.php -- --fail-on-skipped
```
