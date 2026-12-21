# Owner and recipient browser checks

The [browser receipt](owner-journeys.json) records 37 successful upgraded routes and 156 verified screenshot hashes at 390 and 1440 pixels. The 25 setup journeys passed 840 fixture assertions. The 12 earlier workflows passed 61 fixture assertions. Five additional guard tests checked the evidence collector. The browser and [installed scenarios](installed-scenarios.json) share the same native runtime, reviewed pins and suite catalogue.

These checks exercise FormLogic's production UI build against the guarded combined PHP host, a temporary loopback MySQL instance and installed SoftN guests backed by SQLite. Every run creates fresh identities, passwords, application files and test records. Outgoing browser traffic is restricted to the loopback origin. Only the report and its aggregate hashes belong in source control. Leave logs, screenshots and synthetic grant identifiers in the private scratch directory.

## Repeat the checks

Use the [combined release inputs](release-37.md). Set the paths below to a new guarded host and a production UI build. The release guard refuses an ordinary backend, developer dotenv, non-loopback endpoint or customer database. The private stage contains the original, checksum-pinned guest fixtures. The owner fixture requires the stage for the five evidence forms.

~~~powershell
$r = 'scripts/suites/release'
$w = '.git/workspace'
$hostPath = "$w/ops22/rc"
$dist = "$w/ui22-release/formlogic/ui/dist-ops"
$owners = "$w/ops22/browser-owners-combined"
$legacy = "$w/ops22/browser-legacy-combined"
python -B "$r/browser-evidence.test.py"
if ($LASTEXITCODE) { throw 'Browser evidence guards failed' }
python -B "$r/browser_native.py" --host $hostPath --dist $dist --stage "$w/authoritiesFinal13" --out $owners
if ($LASTEXITCODE) { throw 'Owner browser checks failed' }
python -B "$r/browser_native.py" --host $hostPath --dist $dist --legacy all --out $legacy
if ($LASTEXITCODE) { throw 'Installed wizard checks failed' }
python -B "$r/browser-evidence.py" --host $hostPath --dist $dist --require-engine --out "$w/ops22/browser-combined-proof.json" $owners $legacy
if ($LASTEXITCODE) { throw 'Combined evidence failed' }
~~~

Use fresh output directories. To isolate a case, use one or more --only C075 arguments, or --legacy mining, --legacy quarry or --legacy hire. The aggregator requires all 37 distinct journeys. The native runner checks the installed PHP guest engine against its provenance before and after execution. Requiring the engine receipt prevents reuse of older packaging results. It accepts separate successful batches if they share the same applicable driver files, backend, catalogue, reviewed pins and compiled JavaScript and CSS. It verifies the exact application archive checksums and both screenshot widths. A missing operation, changed lookup projection, missing reviewer decision, duplicate journey or return to the wizard alone fails qualification. The --decline and --revoke branches exercise alternative outcomes separately and cannot be supplied as successful positive evidence.

The host's 30-per-minute write budget is shared by connection setup, suite review and workspace commands for each signed-in member. The browser runner waits for previous requests to leave that window and leaves the workspace page while waiting so that background status refreshes do not consume the next batch. A rate-limit response fails the test. The application limit remains in effect.

## What each journey proves

| Workflow | Evidence and boundary |
| --- | --- |
| C075, C176, C253, C260, C281 | An owner certifies source evidence and reopens the saved receipt. The browser continues to the mapping wizard, matches a single source and destination, selects the permitted fields, expiry and reviewer, then previews and confirms. Before the explicit proposal the other signed-in account sees no evidence fields. After sending, the sender is refused access as reviewer. The reviewer compares the exact approved projection, records a decision, and sees it again after reloading. Acceptance permits follow-up only. |
| Nineteen other paired reviews | An owner selects the exact records and independent member, verifies the evidence and separately sends the request. The member signs in independently, reviews the scoped proposal and records a decision. Finance reviewers see the evidence reference and period before approval. Decisions do not post accounting or workforce transactions. |
| C442 | A named member can read the approved role requirements. The browser must have no decision button. |
| C153, C154, C155, C158, C160, C371 | The receiving app displays limited asset, downtime, road inspection or fitment references. The two overlapping delays total 40 minutes. No source notes or write commands are available through these lookups. |
| C159 | An owner chooses the inspection, defect, local severity and chainage, queues it and delivers one open road request. The test reads the assigned chainage through the destination API. No work order is authorised. |
| C156, C157 | The night shift accepts the original steering fault. The owner reviews a removed component and posts one rebuild assessment. The guest completes the actual job. The completion references the original request. Review alone cannot close a safety action. |
| C161, C162 | One consent explicitly covers a movement and its reversal. Separate proposals and approvals transfer 10,000 kg and compensate the original transfer. The destination movement ledger must net to zero. |
| C004 | The owner approves and reserves three bulk units. The native hire app records two good returns and one damaged return in maintenance. Available inventory must remain two. |

Only the mine core is a complete suite in the legacy fixture. Quarry and hire use the selected pair with explicit exclusions. The owner fixtures also use scoped pairs. These tests measure connection behaviour after installation, independently of the all-selections installer checks.

## Mine closure boundary

The completion proposal cannot call a cross-app resolve command. The browser checks the rejected command, denies an unrelated account and then records a separate decision as the source owner. The installed S12 test also checks that a member whose assigned role is named Supervisor receives HTTP 403 from the guest and the fault stays unchanged. A separate operation in the shift app is required. The included FL-111 release 1.0.1 does not enforce supervisor-only closure for a critical action. Its HandoverController and HandoverRepository accept the broader staff role set at POST /api/actions/{id}/resolve, and the resolution note is optional. The host sends the member's role identifier, normally a generated UUID, while the guest's TrustedContext compares a role string. Naming a custom role “Supervisor” cannot establish that authority.

Treat mine closure as a manual safety review dependency. Before advertising an enforced supervisor decision, agree the exact role binding and policy for existing customers, add a versioned guest operation with a verified reviewer identity, check all mutation paths, and test authorised, denied and replayed closure against the upgraded archive. Never use a display label or browser-supplied identity to grant this permission.

## Installed business scenarios

The [combined receipt](installed-scenarios.json) covers 11 full core installations, 50 distinct guest archives and 905 passing assertions. These timings include provisioning, data creation and assertions. They are unsuitable for measuring installation latency alone.

The separate [scenario runner](../../scripts/suites/scenarios/run.py) provisions a complete core installation for each test. It verifies the guarded host, isolates the test database and guest app storage, opens real SoftN endpoints through FormLogic and sends review or lookup decisions through the suite and workspace services. Domain records are created by the installed guest APIs. Direct SQL reads check outcomes. The account fixture sets up synthetic owners and reviewers in disposable MySQL only.

The receipt was built from these isolated runs.

~~~powershell
$w = '.git/workspace/ops22'
$test = 'scripts/suites/scenarios'
python -B "$test/run.py" --host "$w/rc" --out "$w/industry-rc.json" --only S03 --only S08 --only S09 --only S10 --only S12 --only S19 --only S25
if ($LASTEXITCODE) { throw 'Industry verification failed' }
python -B "$test/run.py" --host "$w/rc" --out "$w/service3.json" --only S22
if ($LASTEXITCODE) { throw 'IT verification failed' }
python -B "$test/run.py" --host "$w/rc" --out "$w/delivery3.json" --only S20 --only S21 --only S23
if ($LASTEXITCODE) { throw 'Delivery verification failed' }
python -B "$test/combine.py" --host "$w/rc" --out "$w/installed-scenarios.json" "$w/industry-rc.json" "$w/service3.json" "$w/delivery3.json"
if ($LASTEXITCODE) { throw 'Incomplete installed scenario evidence' }
~~~

Omit all `--only` arguments to run the eleven tests together. The combiner rechecks every batch and rejects duplicates, gaps and any changed runtime or test input. Use a fresh output path on each run. The runner requires every requested JUnit case, refuses skipped tests and records the backend, native engine, test driver, catalogue and package hashes alongside test timings. Check the engine digest when moving results between release candidates.

| Suite | Outcome under test | Manual boundary |
| --- | --- | --- |
| S03 Building projects | C041 suppresses a superseded sheet until its replacement is issued. The frozen selection reviewed through C039 remains intact while the builder requests another decision. Declining the variation restores the existing allowance. No cut batch is created. | The builder selects the new product and requests review. The lookup carries project-level drawing references. It cannot enforce a room match or a workshop cutting lock. |
| S08 Bakery and fulfilment | One approved forty-portion cake passes C108 and is baked in one single-unit batch. C109 exposes a limited order reference and a matching pickup window. The counter stages one box and C107 remains off. | The baker books production and signs the bench card. The counter resolves the customer locally. No shared automatic exclusion prevents a separately authorised courier booking. |
| S09 Specialist retail | One received title is allocated to one reader hold. C353 matches a collection slot. Staff stage a bag and verify the collection reference. C296 presents the handover for review against a fulfilled sale. The returns desk creates no claim or warranty decision. | Staff resolve the customer, record the sale and verify collection independently. |
| S10 Factory and warehouse | C134 reads a released bill of materials. C138 confirms a label release. C142 reports an active hold and the tool app refuses the loan. C133 exposes the eight accepted kilograms from a ten-kilogram production log and the trace ledger excludes two rejected kilograms. | The tool app controls loans. A production operator completes the batch without issuing the held gauge and a trace operator enters the approved quantity. |
| S12 Mine operations | The installed critical action remains open after the denied custom-role attempt. The source owner manually resolves it and the original accountable person is preserved. The separate browser test above covers C156 and C157. | A separately enforced supervisor sign-off still requires an upgraded role contract and guest. |
| S19 Community programmes | Approved minutes with one action permit a C236 review against a single published shift. The coordinator then requests a volunteer. The request stays pending with no assignment. | Assignment requires a separate decision. |
| S20 Live events | The show app revises an acknowledged crew call by thirty minutes. C245 presents the new interval to a separate roster reviewer. The published shift and its employee remain unchanged. | The reviewer decides separately whether to change the local roster. A published assigned shift is covered. A distinct acceptance action on that shift is outside the test. |
| S21 Creative studio | C254 pairs the edit task and matching audio marker with the selected local line. The approved take on the untouched line survives. The replacement belongs to line revision two, and C259 binds its references to a recording take. | A voice operator requests a pickup and approves the replacement. The recording operator logs the take. The lookup does not edit media. |
| S22 Managed IT services | C272 carries a scoped inbox review. Duplicate submissions produce one support ticket, one approved hour and one cost entry. C263 protects the financial review. C431, C432 and C264 distinguish the retainer, hosting and provider renewal dates. C270 and C271 produce separate internal triage tickets only after approval, survive replay and deny access after revocation. | C272 requires an operator to confirm the ticket. C263 requires local time entry. Authorised staff record provider evidence separately. No renewal notice is sent. |
| S23 Consulting and delivery | A submitted bid alone yields no authority. The owner records award and signature evidence. C281 matches the contractual delivery date against a planned milestone for independent review. A portal member then signs off a shared deliverable. C293 supports internal review while the submission remains undecided and the milestone unpaid. | The delivery lead enters the milestone. The owner verifies the external contract. The receipt does not authenticate an external signature or release payment. |
| S25 Small business desk | An independent member reviews an accepted estimate through C294. Three completed job reviews inform the C302 aggregate against a new draft option. The signed version, draft price and cost history remain intact. | Operators create jobs and post actual costs in the destination. Financial decisions release evidence to the reviewer only. |

These are installed service and guest API checks. Browser input, cross-device usability and independent review outside these cases require separate proof.
