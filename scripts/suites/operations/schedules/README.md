# Scheduling and training qualification

Use cloned, guarded test hosts inside `.git/workspace`. Keep the approved site-14 sources, application archives and customer installations unchanged. The commands below create a separate candidate for a fresh review. They never publish packages or connect to live services.

## Runtime correction

The stock native PHP engine generated the same record ID in five independent requests. A second distinct FL-234 time entry and a second FL-240 team member failed with HTTP 500. An isolated diagnostic copy confirmed a duplicate member primary key. Replaying idempotency keys or adjusting the visit date did not fix separate requests.

`guest_php.py` builds only the PHP engine from ZIPP v0.0.50 at the source revision recorded in FormLogic's native runtime. The patch routes WebAssembly PHP `random_bytes` to the host Web Crypto provider through the locked Rust `getrandom` dependency. A missing provider raises an error. The build keeps the safe sandbox, 16 MiB stack and 256 MiB linear memory ceiling. It updates both PHP engine files and records their old and new digests in the isolated native provenance. The official release binaries and core JS engine are unchanged.

Build on a machine with the ZIPP repository, Rust 1.92.0 including the wasm32-unknown-unknown target, wasm-bindgen CLI 0.2.126, Node 24.19.0, Python 3.11, PHP 8.4 and the original combined test host. The optional `--offline` switch requires a populated Cargo cache. The second command builds a separate FL-169 candidate on top of this runtime.

```powershell
$tests = 'scripts/suites/operations/schedules'
python -B "$tests/guest_php.py" --host .git/workspace/ops22/final --out .git/workspace/php-fixed --zipp E:/repos/zipp.org --offline
python -B "$tests/course_candidate.py" --host .git/workspace/php-fixed --out .git/workspace/course-fixed
node "$tests/engine-check.mjs" .git/workspace/course-fixed
```

## Course candidate

The site-14 FL-169 guest completes its sessions and course, then certifies enrolled participants whose actual attendance meets the threshold. Its public registration flow retains the enrolled state. The C220 adapter accepted only a registration marked completed. With real API-created records, the owner could select an issued certificate but preview failed.

`course_candidate.py` builds FL-169 1.0.3 and the matching host rule. Both accept enrolled or completed registrations only if certified. All existing checks for completed sessions, completed course, threshold, registration, live certificate, dates, withdrawal, reviewed requirement and separate reviewer remain in force. This keeps existing 1.0.2 records eligible without rewriting them. No schema changes are needed. The change includes the FL-169 guest manifest, install metadata, compatibility hashes, package pins, C220 handoff version, C401 lookup compatibility, a matching generated UI version hint and recompiled route manifest.

| Input or result | SHA-256 |
| --- | --- |
| Approved starting package pins | `36206798c08a661f4bc64b52864570b67ea5be55abc47bdaa86c3827e29e7794` |
| Separate course candidate pins | `3149ab46aec71c4ffb2f6104011c28aa394482702436cc7206d9e8d66b45285a` |
| FL-169 1.0.3 archive | `2625e32c753ad1e14013b47cd4ea20e1667e3e91e312b1cfb6813827aa9765dc` |
| FL-169 guest backend | `8cda6ea65f1d788bdfd71dc9fe3a7964045dd6e620179a8392b2dcc5db29da20` |
| PHP engine on Windows | `736dc83d641226fbeb329ba29e634a02e777d108fd491fd16a744f8fda4cc787` |
| PHP glue on Windows | `7fef00fbea2e95e4359832ec7fd2c940080e2084c2305e1f056aef72ca8d42b3` |

The approved release overlay and guard still require the site-14 pins. Treat the separate candidate as a pending release dependency. Requalify the candidate on the supported deployment platforms, review the updated SoftN/ZIPP provenance and release the engine through the authorised dependency channel. Build the frontend with the generated hint from the candidate, rerun browser and package checks and review the resulting release before adoption. Existing installed copies need an explicit compatible app upgrade with customer records backed up and validated, followed by fresh reviewed connection consent. Reverting the candidate means restoring the previous binary pair, provenance, application archive and corresponding versioned backend and UI together. Keep customer writes and the existing installation intact.

## Business scenario checks

The test runner provisions a disposable loopback MySQL 8.4 database and private SQLite workspaces. It requires a guarded combined test host, an isolated MySQL installation under `MYSQL_HOME` and the PHP and Node prerequisites of the release checks. Each case verifies the test database directory, applies additive migrations, creates a synthetic account, installs the suite through planning, confirmation and worker processing, then starts with setup still required.

The helper creates synthetic reviewer roles in the isolated host for routes requiring independent approval. Application data is written through the guest container APIs. The tests inspect application tables read-only and use FormLogic's workspace, setup, recipient and dashboard services. Each route is authorised, checked and revoked in its scope. Lookups and reviews have separate assertions from the corresponding operator actions. The cases do not test browsers or establish that existing customer copies have compatible configuration.

From the repository root, after building both guarded hosts above, run the first eight tests against the remapped runtime with the original site-14 pins. Run the course case against the separate course candidate. Replace the two host paths with authorised local equivalents as necessary.

```powershell
$case = (Resolve-Path scripts/suites/operations/schedules/ScheduleOutcomesTest.php).Path
$env:FORMLOGIC_SPECIALIST_PROJECTS = '1'
foreach ($run in @(
    @{ host = '.git/workspace/php-fixed'; tests = 'S02|S13|S14|S15|S17Signed|S18|S24' },
    @{ host = '.git/workspace/course-fixed'; tests = 'S17Training' }
)) {
    Push-Location $run.host
    try {
        python -B scripts/test-workspace.py --projects catalogue $case -- --filter $run.tests --fail-on-skipped --fail-on-warning --log-junit suite-scenarios.xml
        if ($LASTEXITCODE) { throw 'Business scenario failed' }
    } finally {
        Pop-Location
    }
}
```

### Results on 22 December 2026

[The two receipts](business-scenarios.json) record Linux PHP 8.3.6 and PHPUnit 10.5.63 runs. The remapped PHP guest engine with the original site-14 package pins passed 8 tests with 942 assertions in 143.692 seconds. This covers 28 route usages across 7 core installations, including the two apprentice routes in S17. The separate FL-169 candidate passed 1 course test with 104 assertions in 20.472 seconds, covering three more S17 route usages. The two runs together exercise 31 core usages of 29 designs. They do not establish that all 31 work on the same release. No extension or alternative is counted here.

To reproduce the receipt, keep the original test copies and XML reports in place. The summariser verifies the exact test names, positive assertion counts, app archive hashes, pins and matching runtime. It rejects a substituted report. The mapping of routes to scenario assertions is maintained in `evidence.py`. The receipt includes every installed core package for each batch, including applications only used by another case.

```powershell
python -B "$tests/evidence.py" --base .git/workspace/php-fixed --course .git/workspace/course-fixed --base-report .git/workspace/php-fixed/suite-scenarios.xml --course-report .git/workspace/course-fixed/suite-scenarios.xml
```

| Suite | Exercised business outcome | Customer steps and boundaries |
| --- | --- | --- |
| S02 | Accepted window cleaning quote generates three weekly visits on replay. C030 checks the matched visit and published roster. C029 reviews the price and C294 verifies the accepted package and tax against the job. C283 and C286 cover scheduled and approved time. | Operator records the reviewed quote and acceptance, publishes the shift and enters two approved hours at AUD 40 once. One rejected hour is excluded. No automatic booking, payroll or invoice. |
| S13 | An unqualified reviewer and a failed appliance test both block release. C381 reviews the fault and C139 the parts demand. After a passing repair and qualified approval, duplicate allocation yields one placement. C181 reviews that placement. C238 checks the ready manifest for a future run. | Operator creates the work order, records repair, reviews and hands over the appliance, grades the lot and prepares the courier run. A review neither issues parts nor collects the item. |
| S14 | C188 covers final handover. C182 checks grooming during boarding. An overlapping request returns HTTP 409. C183 and C297 review the released appointment and waitlist claim. The replacement slot is filled once on replay. C382 checks the published cleaning shift after checkout. | Operator creates the stay, appointments and turnover assignment. The enclosure remains awaiting turnover. |
| S15 | C386 looks up the device by opaque reference. C193 reviews home delivery. Operator installs the mandatory wheelchair and cushion, records delivery and obtains signoff. C199 requires independent approval. | The loan remains active and the device stays on loan. No return is recorded. |
| S17 | C218 and C402 verify one signed apprentice entry against a reviewed workplace observation and draft week. In the course candidate, C401 looks up a matching requirement. Upload alone leaves the trainee blocked. Explicit assessment permits the C215 and C220 reviews. | An assessor records competence. The reviewer cannot grant it by uploading a file. C215 requires the FL-231 role's certification field to contain the literal text `1`. Other free-text labels do not match that pinned rule. No timesheet line or shift is created by review. |
| S18 | C232 checks a paid membership. C222 becomes stale after a fixture date change and rejects reuse. One jersey issue survives replay. C231 checks the same-day return against an open stocktake. | Operator records the issue and return. The review does not reserve equipment or count stock. |
| S24 | C447 checks one future vacancy against a published mandatory minimum. C442 returns opaque skill and role references only. C292 reviews a published absence without the leave reason. C284 reviews an accepted placement. C283 and C286 check the resulting roster and approved labour. | The operator supplies verified publication details and matches the worker locally. A separate reviewer accepts the time. The operator posts AUD 80 once. |
