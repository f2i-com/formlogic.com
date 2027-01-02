# Suite qualification · 22 December 2026

> **2 January 2027.** The suites were qualified again on the redesigned apps and SoftN 0.0.72. The records that this page links to ([installations](operational-installations.json), [replay](operational-imports.json), [reviews](operational-reviews.json), [pairs](operational-pairs.json), [guest tests](operational-guests.json), [industry scenarios](installed-scenarios.json), [browser journeys](owner-journeys.json), [suite homes](rc-homes.json) and the [matrix](operational-matrix.json)) hold the new results. The text below describes 22 December and keeps the numbers of that day.
>
> * **C220 works on the released apps.** FL-169 accepts an issued certificate since 1.1.0. All nine [business scenarios](../../scripts/suites/operations/schedules/business-scenarios.json) passed in one run with 1,046 assertions, 104 of them for the certified course. The remark on S17 and step 3 of the list at the end are settled. C215 still requires the literal certification flag 1.
> * 45 connections match the published versions instead of 33. The other 12 had waited for versions that are published now.
> * 200 selections passed with 18,606 assertions, 281 packages were replayed with 947, and 135 pair tests passed with 5,200. The reviews have 548 checks.
> * The [sandbox preview](guest.json) passed all 562 cases. It marks 19 apps at 1440 pixels and 22 at 390 for possibly clipped labels. Pictures of these apps showed none: the marks come from labels for screen readers and from drawings that are larger than their button.
> * Nothing was deployed, and sharing stays paused. The release still needs the steps in [MOVING-PINS.md](MOVING-PINS.md#what-an-installation-notices).

**Customer activation on hold.** The subsequent authorised [site update](site-16.json) published application commit 1526518d to FormLogic.com after pushing main and dev. It preserved discovery, the combined catalogue, hosted runtime, editors and separate marketplace demo. The site retained SoftN 0.0.62 and received the verified PHP guest engine correction. No suite access was enabled and no customer grants were issued. The original offline RC2 evidence below describes a different build. The public site used a selective update, with a fresh installation, recovery and pair test run against the newer runtime.

The read-only migration check found both existing consent tables with matching definitions. Their migration receipts are unrecorded. Follow the [migration runbook](worker-operations.md) under separate authority before activating a pilot. The public checks covered the catalogue, paused suite pages, Aokie audio, demo dashboard, six temporary app previews and a returning browser after its service worker updated. Installations are verified locally. The acceptance criteria require proof of each advertised business outcome on a single release. The operator and guest changes below do not meet every one of those criteria.

## Resume

Read [the implementation log](IMPLEMENTATION-CHANGELOG.md), [release procedure](PRODUCTION-READINESS.md), [worker runbook](worker-operations.md) and the [Google specification](https://docs.google.com/document/d/1LUqg0ws4A1a8__ND-jM_Bedt_pNTcHZqcxUJKlplEmU/edit). From the repository root run the following.

~~~sh
python -B scripts/suites/progress.py --check --resume
python -B scripts/suites/operations/matrix.py --check --resume S12
python -B scripts/suites/operations/matrix.py --check --resume C220
python -B scripts/suites/operations/test_operations.py
~~~

The [operational matrix](operational-matrix.json) covers every proposed use. Join usages to connections by connectionId and to the exact configuration by selectionId. Look up a suite, option, C design or X proposal with --resume. Inspect additionalCoreJourneys and cautions before starting the next batch. The older [progress file](progress.json) separately tracks stock capability and deployment history.

| Measure | Result | What was exercised |
| --- | ---: | --- |
| Suites installable in isolation | 25/25 | Standard confirmation, clean and populated tests, exact reuse, no implied grants. |
| Full industry operational approval | 0/25 | All 25 have additional business evidence. Full reversal, customer and release proof is incomplete. |
| Installation configurations | 200/200 | 25 cores, 91 extensions, 84 alternatives. 25 additional populated repeats. |
| Packages installed and replayed | 281/281 | 252 indexed projects and 29 backend packages. The actual guest API workloads cover the 250 numbered apps. |
| Distinct C designs at their stated scope | 450/450 | 380 limited consent paths, 33 other installed-pair paths, 37 upgraded owner browser paths. |
| Preconfigured connection usages | 479/479 | Installed endpoints, versions, fields, activation prerequisites and paused rollout, including 126 core uses. |
| Experimental designs | 31 off | 29 proposals and two private trials. Excluded from the 479 and all release claims. |

The compiled adapters have 52 read-only lookups, 383 reviews, 14 native operations and one completion return. A review does not post or pay an invoice, allocate stock, confirm a shift or grant permission to close a fault. A permission preview cannot send a request.

## Installed business evidence

The [scenario fixtures](../../scripts/suites/operations/scenarios.json) name the responsible actor and manual fallback for every industry. Evidence is spread across [installed pairs](operational-pairs.json), [11 industry tests](installed-scenarios.json), [seven scheduling and equipment cases](../../scripts/suites/operations/schedules/README.md) and [37 browser cases](owner-journeys.md). Only the explicitly tested steps below passed. Unless a named scoped operation writes the destination, staff act through the local app after review.

| Suite | Tested behaviour | Boundary or follow-up |
| --- | --- | --- |
| S01 Hire | The C004 extension reserved a kit. Two of three drills became available and the damaged unit stayed out of circulation. C001 matched a register item. | Check the repair referral in the core selection independently of the extension. |
| S02 Field service | Quote, crew, visits and approved labour reached the job-cost workflow once. | Retain human approval and reconcile the posted amount before releasing payroll. |
| S03 Building | The original cabinet selection survived a drawing change and a new review. | The workshop must hold cutting for the new decision. |
| S04 Freight | Manifest, bay arrival and one pallet exchange docket despite a repeated receipt. | Reconcile the local custody decision and the remaining directed pairs. |
| S05 Vehicles | The same VIN reached one detailing slot. Overlapping duplicate bookings were refused. | Operators decide the second request. Test changed dates for the same lot. |
| S06 Strata | A safety defect reached review. The operator raised one common-property request on replay. | Verify referral identity when a second operator uses a new request key. |
| S07 Tours | Travel documents remained blocked until the operator accepted the seats. | Confirm sailing changes and cancellation propagation. |
| S08 Bakery | One cake, one batch and a staged pickup. | A separately enabled courier still needs an exclusion check. |
| S09 Retail | The collection was reviewed as handover history. No warranty claim was created. | Staff match the sale and decide warranty separately. |
| S10 Warehouse | Approved BOM and label references, blocked gauge loan, eight good kilograms and two rejected. | Test reversing the accepted quantity across all receiving options. |
| S11 Orchard | One bin, one 400 kg graded lot, repeated receipt refused or replayed, lot lookup, picked order and one booked consignment. | Staff weigh, transfer, reconcile stock and book the courier. The approved pick review does not imply delivery. |
| S12 Mine | One linked rebuild across two shifts, original owner retained, no automatic resolution. A role label alone failed. | Site-14 allows a manual source-owner close. Independent supervisor enforcement requires the separate guest trial. |
| S13 Recovery | Failed inspection and unqualified review blocked release. Qualified approval permitted allocation once. | Check recall after release. |
| S14 Boarding | Grooming within the stay, conflicting station rejected, released appointment filled once. | Reconcile a changed stay after acceptance. |
| S15 Community support | Equipment and accessories delivered and signed. A review did not close the loan. | Record physical return separately. |
| S16 Salon | A cancelled appointment did not override an independent chair rental. Release and reopening changed availability. | Check the remaining options and downstream cancellations. |
| S17 Training | A signed entry reached review. Certificate-only evidence was insufficient. The full certified-course check passed on separate pins. | C220 cannot yet be released on the combined candidate. C215 requires the literal certification flag 1. |
| S18 Club | Revised fixture invalidated stale evidence. A single jersey issue and return survived replay. | Keep stock count and reservation decisions separate. |
| S19 Programmes | Approved minutes led to a pending volunteer request without assignment. | Check withdrawal and reassignment. |
| S20 Events | A revised show call reached independent review. The published shift stayed unchanged. | Staff resolve and republish the roster. |
| S21 Creative | A pickup matched the exact revised line. An earlier approval survived. | Operators record and approve the replacement take. |
| S22 Managed IT | Duplicate submission, approved hour, cost entry, hosting and retainer reviews. Two scoped triage operations survived replay and revocation. | Verify renewal notifications separately. |
| S23 Consulting | Bid submission alone granted nothing. Signed award and portal sign-off reached review with the milestone unpaid. | Verify external signature evidence and authorise settlement separately. |
| S24 Workforce | Vacancy checks, named lookup, leave privacy, placement, roster and labour review. | Confirm worker identity and post authorised time locally. |
| S25 Office | Accepted estimate stayed immutable. Three job reviews informed the draft comparison. | Check remaining delivery and reversal paths. |

## Verification record

The [RC2 receipt](qualification-rc2.json) identifies local source c26b91f4. The private archive at .git/workspace/ops22/formlogic-suites-rc2.zip has 3,389 entries, 174,686,241 bytes and SHA-256 `b20bcbb8c97a8d15f18f08c6fa6044dcfd376a6790306f7e42ac202353a8ff12`. A second build from the same authorised inputs matched byte for byte. The matrix and guard tests also passed from a clean Git export of their dependencies. This does not establish reproducibility without the private inputs or on an unrelated toolchain.

* [Installer results](operational-installations.json) have 18,626 assertions. [Package replay](operational-imports.json) has 947. The compiler checked 19,900 configuration pairs. Clean workspaces and populated reuse are covered for every core. The other selections were exercised in industry workspaces, including reuse. There was no destructive compensation.
* [Installed reviews](operational-reviews.json) have 555 tests, 548 check markers and 37,381 assertions. [Pair trials](operational-pairs.json) have 135 tests and 5,193 assertions, including the six business probes with 340 assertions and six suite service tests with 274. The [release-37 results](release-37.json) have 96 tests and 5,019 assertions across four groups. The earlier site receipt records 5,016 assertions. Retain both histories.
* [Owner browsers](owner-journeys.json) passed all 37 operations with 156 screenshot records at 390 and 1440 pixels. These include 12 earlier wizards, five source-evidence forms, 19 other paired reviews and a named lookup. Of the 479 installation usages, 71 core uses participated in a named installed business scenario. Another view of the evidence is the 37 browser uses. Fourteen overlap, giving 94 distinct selection and connection combinations across those two kinds of evidence. The other 385 have configuration and contract checks without that level of selection-specific proof. The matrix does not promote any of these to full business sign-off.
* [Guest probes](operational-guests.json) cover 287 app instances across every numbered application, comprising 126 core instances and 161 other apps installed separately. The API sections made 14,782 requests, 13,270 guest assertions and 7,680 successful writes. The first consolidated run reported three driver failures. FL-151 had a filesystem import outside the API section. FL-020 and FL-030 provided their own assertion functions. The corrected driver omitted the unused import and counted the existing throwing assertions. The three affected groups passed on rerun. The receipt retains batch identities and retries. A standalone probe does not verify every use of an extension in a suite.
* [Dashboard browsers](rc-homes.json) exercised all cores with real sign-in, target selection, a single confirmation, queued refresh, worker completion, actual KPI comparisons, opens and repair. Each width covered 126 app launches across 89 distinct packages, with all 126 core connections ungranted. [Earlier lifecycle coverage](../../formlogic/ui/scripts/suite-homes-evidence.json) exercised 200 recovery and selection actions on the original engine. Repeat all eight actions per suite on the final runtime before relying on those results for promotion. Vitest passed 217 cases and the UI suite passed 98 Playwright cases. Mocked API cases only establish UI behaviour.
* The full stock PHP unit suite discovered 4,106 tests with 122,798 assertions and zero failures. Two skipped cases passed in separate runs including a Windows-only lock check. The selected before and after unit set passed 1,396 tests with 89,314 assertions. Installer lifecycle integration passed 17 tests with 700 assertions. Migration, rollback and reapply passed for suite and workspace schemas. The upgrade checks covered 51 populated stores and 37 native package cycles.
* The numbered connection run exceeded the process timeout on Windows. The remaining 33 project test files ran in four isolated Linux shards plus the hire group. With the pilot, rebuild and road groups this passed 472 tests and 17,449 assertions on their intended fixtures. An exploratory cross-version run also exposed two stock expectations that fail on the combined implementation. C168 rejects an unreviewed backend before the older event-approval error. C157 rejects a manually opened local rebuild without its workspace completion receipt. Two opt-in fixtures were skipped in that exploratory run. The combined C001 register case subsequently passed 112 assertions and the separate browser tests passed. Keep the stock regression expectations, run the matching combined tests, and do not count the exploratory run as green.
* The final [package rehearsal](qualification-rc2.json) used isolated Linux PHP, CLI and MySQL plus SQLite guest files. It checked clean migration, reapply, existing tables with a withdrawn grant, changed digest rejection, both HTTP pilot plans and worker completion. Sixteen steps drained the two jobs in 1,872 ms, 2,124 ms including reopen, with no grants or queue backlog. A separate restore recovered both dashboards, all ten guest databases, a machine record and migration receipts. This verifies local recovery with synthetic fixtures. It does not exercise the production service account, a live scheduler, a complete customer restore or a public cutover.

## Timing

Milliseconds measured on the local isolated Linux test host. Total includes the first dashboard read and idempotent request replay. The browser run used concurrent Windows sessions, real navigation, polling, CLI and reload. Do not use these as a production latency guarantee.

| Step | 200 starts median | 200 starts p95 | 25 populated median | 25 populated p95 |
| --- | ---: | ---: | ---: | ---: |
| Plan | 132 | 191 | 202 | 252 |
| Acknowledge | 140 | 182 | 199 | 263 |
| Identical replay | 2 | 5 | 3 | 4 |
| Provision | 910 | 1,833 | 676 | 886 |
| Dashboard read | 39 | 86 | 80 | 105 |
| Total | 1,246 | 2,233 | 1,158 | 1,470 |

The remapped browser run measured 1,168 ms median and 4,750 ms p95 from navigation to plan. Confirmation to home measured 7,426 ms median and 14,628 ms p95. Investigate cold planning above two seconds and scheduler delay under load before rollout. Capture target-host queue age, first acknowledgement, lease and per-package performance again.

## Commands and release gates

Use the full commands and private prerequisites in [production readiness](PRODUCTION-READINESS.md), [worker operations](worker-operations.md), [browser journeys](owner-journeys.md) and [UI](ui.md). The following checks run from the repository root. The PHP unit invocation requires test dependencies, launcher, runtime and a test-only checkout.

~~~sh
python -B scripts/connections/ledger.py --check --resume
python -B scripts/suites/compile.py --check
php scripts/suites/adapters.php --check
python -B scripts/suites/verify-inbox.test.py
python -B scripts/suites/verify-inbox.py --check
python -B scripts/suites/authorities/stage.py --check
python -B scripts/suites/handoffs/matrix.py --check
python -B scripts/suites/handoff_evidence.py --check
python -B scripts/suites/release/evidence.py --check
python -B scripts/suites/progress.py --check --resume C165
php formlogic/backend/bin/suite-report.php --inventory
php formlogic/backend/bin/suite-worker.php --dry-run
cd formlogic/backend
php vendor/bin/phpunit --no-progress --display-skipped --testsuite unit
~~~

1. Keep installation, sharing, reviewer controls, experimental paths and all pilot access paused pending authorisation. Keep Aokie and OAIY optional. No phone hardware or external AI integration was exercised during this qualification.
2. Start the next engineering batch with [S12](../../scripts/suites/operations/supervisor/README.md). The separate FL-111 1.0.2 trial passed 122 assertions on hosted controller requests, supervisor approval, denial, replay and populated upgrade. Historical free-text owners do not establish verified identity. Resolve assignment history, supervisor eligibility, concurrent membership change and reactivation, expiry, rollback and the authenticated approval UI before incorporating this guest. The current generic C157 return label must be interpreted as review of completion evidence. Replace it with explicit owner-facing wording and requalify the affected output.
3. Qualify [FL-169 1.0.3](../../scripts/suites/operations/schedules/README.md) and C220 against the other upgrades. This separate set passed [200 selections](course-installations.json), [281 replays](course-imports.json) and 104 assertions in the certified course scenario. The earlier version can leave a certified enrolment in a state that cannot be previewed. Keep the two candidate fixes outside RC2 pending a common catalogue, compatible clients, reviewed permissions and a combined upgrade rehearsal.
4. Recheck the remaining selection-specific cases. Count destination state, denial, replay, withdrawal, independent review, manual completion and reversal separately. Start with S01 core repair and S08 courier exclusion, then proceed through the additionalCoreJourneys arrays and the 175 custom choices. Check final mobile and desktop navigation, business data and withdrawal after each change. Repeat the full checks on any replacement package.
5. Obtain explicit approval before any production activity. Follow the staged backup, comparison, installation, rollback and smoke-test sequence in the runbook. The site update did not authorise a customer rollout.
