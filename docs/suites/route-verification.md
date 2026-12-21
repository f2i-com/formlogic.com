# Suite connection verification

Checked on 21 December 2026 with isolated databases, private build directories and synthetic records. No customer grant, production release or deployment is implied by any test.

## Reading the inventory

[The adapter catalogue](../../formlogic/backend/resources/workspace/suite-adapters.v1.json) covers all 481 IDs. It preserves the source, destination, versions, design fields, reviewed subset, consent, recipe digest and evidence of each record. [The connection ledger](../connections/ledger.json) carries detailed C field paths, test references, approval limits and next actions. [The extension inventory](../../formlogic/backend/resources/workspace/suite-extensions.v1.json) records the inspected source and receiving tables, schema and archive digests, negative case and exact dependency for each X proposal.

| Count | What was verified | What is available |
|---:|---|---|
| 450 | All C designs match the host inventory and field ceiling | Every design starts disabled |
| 45 | Existing approved subsets, including 30 lookups, 14 native operations and one reviewed return | Eligible for explicit review only with compatible versions and current permissions |
| 55 | Previously gated host paths | Optional owner decisions on 54 inbox routes and a project-only C041 lookup |
| 18 | New matched pairs using released app versions | Nine owner reviews and [nine read-only projections](supplemental.md) |
| 34 | Supply, trace and production requests | [Matching and duplicate checks](supply.md) with separate acknowledgement and decline |
| 24 | Visitor, collection and courier requests | [Handoff reviews](handoffs.md) with local authority checks |
| 13 | Released capacity on an eligible calendar | [Short-lived waitlist review](vacancies.md) |
| 22 | Seven schedule, five membership and ten support requests | [Approved evidence and local choices](private-and-scheduled.md) |
| 11 | Five [decision-based comparisons](supplemental.md) and six [private lookups](private-and-scheduled.md) | Destination-only facts with explicit expiry |
| 66 | Asset, service, transport and schedule decisions | [Owner controls](asset-and-service-reviews.md) |
| 25 | Additional instructions and privately released group totals | [Owner instructions](finance-and-instructions.md) |
| 112 | Independently decided proposals | [64 finance, 20 roster, eight media, six sourcing and 14 other releases](independent-reviews.md) |
| 5 | Private source app migrations with a CLI host | [Local authority trials](authority-trials.md). The released apps still deny these paths. |
| 20 | Separate permissions on 27 private guest versions | [19 independently decided handoffs and a read-only role requirement](paired-handoffs.md). Released versions stay blocked. |
| 31 | Original X source and receiver schema checks plus synthetic typed policy and journal tests | No released X recipe |
| 2 | X001 in an isolated CLI workflow and X002 in a separate kitchen build | [Private trials](candidates.md) with individual owner review |

See [the opt-in verification report](inbox.md) for the exact scopes, version checks and combined test command. These rows describe overlapping scopes. All 100 existing recipes stay under their original workspace policies. A qualifying route requires both installed packs, matching owner, site and business, current application permissions, exact instance and mapping revisions, field selection, expiry and the owner's confirmation of a fresh preview. Eligible status does not promise every field in the design. Inspect `grantedFields` after approval to see the actual field names. For example, omitting location on C153 leaves three fields. C159 excludes priority and requires local severity. C271 excludes the incident number.

## Operational boundaries

- Eligible manual links can be attached after an explicit review. New matched requests and supplemental lookups require a fresh suite approval and refuse attachment. Pausing or detaching a suite preserves them. For links owned by a suite the last active consumer controls when to stop delivery. An old installation cannot stop a later link revision.
- Review accepts at most 25 distinct, identically scoped read-only choices per batch. Command grants, stock movement and reversals, restricted links, attachments and recording a kitchen site require individual decisions. Each approved link has its own scope and digest.
- Partner lookups and commands reuse the workspace adapters and audit records. The delivery guard verifies the reviewed release, active suite, both exact installations, current link and adapter versions before each access, including retries. The `SUITES_DELIVERY` switch stops suite-owned grants independently of manual workspace links. Setup never approves a command. Operators still enable eligible commands and approve individual actions where required.
- The mining core uses C153 through C160 and C371. The test exercises asset mappings, downtime union, road inspection, handover continuity, exact component selection, rebuild delivery and duplicate recovery, then an independent completion review. A return never closes the original action. The paired quarry C161 and C162 routes keep their existing scoped stock authority and review. A stock movement requires the paired consent. The private rebuild version also supports C154 and C371 against the tested tables.
- X001 through X031 require the reviewed field types, scoped aliases, current versions, expiry, site, actor and route-specific facts. The journal rejects writes to target apps, even when a caller supplies a callback. Verified synthetic proofs do not constitute customer approval, production-ready native readers or evidence of a qualified domain mutation.

## Private pickup trial

The public Food Orders 1.2.1 kitchen has a planned pickup time and no authoritative ready timestamp. The [trial builder](../../scripts/suites/stage-pickup.py) checks that archive before producing an isolated 1.2.2 candidate with an additive migration. The original archive and released suite pack pins stay unchanged. The test importer supplies separate pins. Setting a flag alone cannot replace a published application.

In a private test environment, the owner explicitly selects S08 and X002. The test also sets `SUITES_INSTALL`, `SUITES_DELIVERY`, `SUITES_X002_TRIAL`, `WORKSPACE_READ`, `WORKSPACE_WRITE` and `WORKSPACE_EVENTS` to 1 with a fresh private connection epoch. Set up FL-244 with the same store location as the suite. Confirm this location for Food Orders with the suite setup action. This enables local ready timestamps for future real orders and creates no link. A kitchen cannot be silently reassigned to another site. Historical ready orders, demos, unready orders, cancellations and collected orders stay outside the queue.

The owner selects an eligible order, reviews the scoped order and branch aliases and actual UTC ready instant, confirms a time-limited link and separately sends the request. A replay returns the same inbox ticket. FL-244 records a decision in its connection inbox. Names, phone numbers, menu items, notes and payment details remain in the source. No FL-244 order is created and no guest app marks a collection. Each trial mapping covers one selected order. Pause the existing link before mapping another. A production release still requires separate review of this migration and guest build.

## Repeatable checks

From the repository root with the local application sources and the [isolated pack prerequisites](imports.md), run the following in PowerShell.

```powershell
python -B scripts/connections/ledger.py --check --resume
python -B scripts/suites/extensions.py --projects E:/turnkey_apps/apps --check
php scripts/suites/adapters.php --check
python -B scripts/suites/verify-pickup.py --projects E:/turnkey_apps/apps
Push-Location formlogic/backend
php vendor/bin/phpunit --no-progress tests/Unit/SuiteAdapterTest.php tests/Unit/SuiteExtensionTest.php tests/Unit/ReviewJournalTest.php tests/Unit/RouteInventoryTest.php tests/Unit/SuiteCatalogueTest.php
Pop-Location
```

The unit and catalogue checks passed 1,386 tests with 69,494 assertions. Each of the 45 eligible subsets is checked with event delivery paused. Only lookups stay available. The C160 and C371 projection tests return 50 matching records without truncation, then flag a partial list when the 51st arrives. The candidate passed the original 73 standalone Food Orders requests. Applying the migration twice preserved the existing ready ticket, without inventing a setup record or ready event.

### Installed mining and pickup suites

Use a fresh shell. The runner creates its own disposable MySQL host and each application has a separate SQLite primary. The tests initialise and restore their own feature flags. No customer database is used.

```powershell
python -B scripts/suites/stage-pickup.py --projects E:/turnkey_apps/apps --out .git/workspace/suite-pickup
$env:FORMLOGIC_SPECIALIST_PROJECTS = '1'
$env:FORMLOGIC_PICKUP_PROJECTS = (Resolve-Path .git/workspace/suite-pickup/staged).Path
$env:FORMLOGIC_SUITE_PILOT = (Resolve-Path .git/workspace/mining3/staged).Path
$env:FORMLOGIC_SUITE_REBUILD = (Resolve-Path .git/workspace/rebuild5/staged).Path
$env:FORMLOGIC_SUITE_HIRE = (Resolve-Path .git/workspace/hire-candidate-2/staged).Path
python -B scripts/test-workspace.py --projects .git/workspace/live7/catalogue tests/Integration/SuiteRoutesTest.php tests/Integration/SuitePickupReviewTest.php -- --filter="testOwnerReviewCurrentMappingsAndRecovery|testReadyQueueIsOptInAndReviewOnly" --fail-on-skipped
python -B scripts/test-workspace.py --projects .git/workspace/live7/catalogue tests/Integration/SuiteQuarryTest.php -- --fail-on-skipped
```

The mining and private pickup scenarios passed together with 169 assertions. A suspended release rejected both reads and new decisions. The separate S12-M01 installation passed 36 assertions. It required explicit paired consent, posted a ten-tonne movement and kept it in place until the compensating movement was separately reviewed. Replays returned the original receipts and the final balance matched the initial quantity.

### Manufacturing with released packs

Use a clean shell and the reviewed release catalogue without any candidate overlays.

```powershell
$env:FORMLOGIC_SPECIALIST_PROJECTS = '1'
python -B scripts/test-workspace.py --projects .git/workspace/live7/catalogue tests/Integration/SuiteFactoryTest.php -- --fail-on-skipped
```

The S10 test passed 64 assertions. It installed eight apps, denied preview on six unqualified routes and kept command and event delivery off. Guest APIs created a supplier, specification, sample, finding and local component. Before approval the source picker was empty. After approval C137 exposed the current specification reference, revision reference and approval time. The receiving component stayed unchanged. Creating revision B left it unreviewed and blocked access to the stale revision. This checks one lookup. Production release against a bill of materials, gauge clearance, label approval and traceable batch posting still need qualified actions.

### Existing numbered connection regressions

Run in a fresh shell against the reviewed archives in [the numbered connection instructions](../connections/README.md). The five independent hosts cover reference projects, mining, road, rebuild and hire. The pilot excludes its separate browser data seed. Every selected test runs with skipped tests treated as failures.

```powershell
python -B scripts/connections/recheck.py --all --run --projects .git/workspace/staged --pilot .git/workspace/mining3/staged --rebuild .git/workspace/rebuild5/staged --hire .git/workspace/hire-candidate-2/staged
python -B scripts/connections/ledger.test.py
python -B scripts/connections/probe-schemas.test.py
```

The initial 472 selected installed tests passed with 17,449 assertions. The five reference shards covered 455 tests in 33 suites. The separate pilot covered nine tests, rebuild and road two each, and hire four. The ledger and schema-probe checks passed 11 and four tests respectively. The reference set ran with local trials disabled. The follow-up regression selected the 25 test suites referenced by the 101 affected evidence records. All 327 installed tests passed with 12,496 assertions. Only tested file hashes changed in the numbered ledger. The [combined verification](inbox.md) checks the additional suite scopes separately. This includes rechecking cup-return membership when the festival kiosk lookup is on.

```powershell
$env:FORMLOGIC_SPECIALIST_PROJECTS = '1'
python -B scripts/test-workspace.py --projects .git/workspace/staged tests/Integration/TicketDeliveryTest.php tests/Integration/ServiceReminderTest.php tests/Integration/GateArrivalTest.php -- --fail-on-skipped
```

If a file hash or version changes, inspect its source and re-run the affected tests before updating the corresponding evidence. Rebuild the adapter descriptors only after verifying that the permission and field changes are intentional. Never generate an approval from a passing test.
