# Scheduling and training qualification

Use a guarded test host inside `.git/workspace`, built by `scripts/suites/release/build.py`. The commands below never publish packages or connect to live services.

## Engine

The PHP engine of SoftN 0.0.62 gave separate requests the same random numbers, so two new records could get one ID. The engine in the checkout takes them from the host's Web Crypto. `engine-check.mjs` makes five independent requests on a host and fails if an ID repeats.

```powershell
node scripts/suites/operations/schedules/engine-check.mjs .git/workspace/rc37
```

## Course case (C220)

FL-169 completes a course and then certifies the enrolled participants whose attendance meets the threshold. Their registration stays `enrolled`. The hand-over rule inside the app (`backend/src/handoff/rules/Learning.php`) accepts such a registration since FL-169 1.1.0. Before that it wanted one marked `completed`, and the preview refused an issued certificate. In December 2026 the course case had only passed with a separate FL-169 1.0.3 ([receipt](../../../../docs/suites/business-scenarios-2026-12-22.json)).

## Business scenario checks

The test runner provisions a disposable loopback MySQL 8.4 database and private SQLite workspaces. It requires a guarded combined test host, an isolated MySQL installation under `MYSQL_HOME` and the PHP and Node prerequisites of the release checks. Each case verifies the test database directory, applies additive migrations, creates a synthetic account, installs the suite through planning, confirmation and worker processing, then starts with setup still required.

The helper creates synthetic reviewer roles in the isolated host for routes requiring independent approval. Application data is written through the guest container APIs. The tests inspect application tables read-only and use FormLogic's workspace, setup, recipient and dashboard services. Each route is authorised, checked and revoked in its scope. Lookups and reviews have separate assertions from the corresponding operator actions. The cases do not test browsers or establish that existing customer copies have compatible configuration.

```powershell
$host37 = (Resolve-Path .git/workspace/rc37).Path
$case = (Resolve-Path scripts/suites/operations/schedules/ScheduleOutcomesTest.php).Path
$env:FORMLOGIC_SPECIALIST_PROJECTS = '1'
Push-Location $host37
python -B scripts/test-workspace.py --projects catalogue $case -- --filter 'S02|S13|S14|S15|S17|S18|S24' --fail-on-skipped --fail-on-warning --log-junit suite-scenarios.xml
Pop-Location
python -B scripts/suites/operations/schedules/evidence.py --host $host37 --report "$host37/suite-scenarios.xml"
```

The summariser verifies the exact test names, positive assertion counts, app archive hashes, pins and the engine. It rejects a substituted report. The mapping of routes to scenario assertions is maintained in `evidence.py`.

### Results on 2 January 2027

[The receipt](business-scenarios.json) records one run of all nine cases on the pinned packages and the engine of SoftN 0.0.72: 9 tests with 1,046 assertions in 293 seconds on Windows, beside other trials. The course case passed in the same run with 104 assertions, so C220 no longer needs a package of its own.

### Results on 22 December 2026

[The two receipts](../../../../docs/suites/business-scenarios-2026-12-22.json) record Linux PHP 8.3.6 and PHPUnit 10.5.63 runs. The remapped PHP guest engine with the original site-14 package pins passed 8 tests with 942 assertions in 143.692 seconds. This covers 28 route usages across 7 core installations, including the two apprentice routes in S17. The separate FL-169 candidate passed 1 course test with 104 assertions in 20.472 seconds, covering three more S17 route usages. The two runs together exercise 31 core usages of 29 designs. They do not establish that all 31 work on the same release. No extension or alternative is counted here.

| Suite | Exercised business outcome | Customer steps and boundaries |
| --- | --- | --- |
| S02 | Accepted window cleaning quote generates three weekly visits on replay. C030 checks the matched visit and published roster. C029 reviews the price and C294 verifies the accepted package and tax against the job. C283 and C286 cover scheduled and approved time. | Operator records the reviewed quote and acceptance, publishes the shift and enters two approved hours at AUD 40 once. One rejected hour is excluded. No automatic booking, payroll or invoice. |
| S13 | An unqualified reviewer and a failed appliance test both block release. C381 reviews the fault and C139 the parts demand. After a passing repair and qualified approval, duplicate allocation yields one placement. C181 reviews that placement. C238 checks the ready manifest for a future run. | Operator creates the work order, records repair, reviews and hands over the appliance, grades the lot and prepares the courier run. A review neither issues parts nor collects the item. |
| S14 | C188 covers final handover. C182 checks grooming during boarding. An overlapping request returns HTTP 409. C183 and C297 review the released appointment and waitlist claim. The replacement slot is filled once on replay. C382 checks the published cleaning shift after checkout. | Operator creates the stay, appointments and turnover assignment. The enclosure remains awaiting turnover. |
| S15 | C386 looks up the device by opaque reference. C193 reviews home delivery. Operator installs the mandatory wheelchair and cushion, records delivery and obtains signoff. C199 requires independent approval. | The loan remains active and the device stays on loan. No return is recorded. |
| S17 | C218 and C402 verify one signed apprentice entry against a reviewed workplace observation and draft week. C401 looks up a matching requirement. Upload alone leaves the trainee blocked. Explicit assessment permits the C215 and C220 reviews. | An assessor records competence. The reviewer cannot grant it by uploading a file. C215 requires the FL-231 role's certification field to contain the literal text `1`. Other free-text labels do not match that pinned rule. No timesheet line or shift is created by review. |
| S18 | C232 checks a paid membership. C222 becomes stale after a fixture date change and rejects reuse. One jersey issue survives replay. C231 checks the same-day return against an open stocktake. | Operator records the issue and return. The review does not reserve equipment or count stock. |
| S24 | C447 checks one future vacancy against a published mandatory minimum. C442 returns opaque skill and role references only. C292 reviews a published absence without the leave reason. C284 reviews an accepted placement. C283 and C286 check the resulting roster and approved labour. | The operator supplies verified publication details and matches the worker locally. A separate reviewer accepts the time. The operator posts AUD 80 once. |
