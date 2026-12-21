# Owner and recipient browser checks

These checks exercise FormLogic's production UI build against the guarded combined PHP host, a temporary loopback MySQL instance and installed SoftN guests backed by SQLite. Every run creates fresh identities, passwords, application files and test records. Outgoing browser traffic is restricted to the loopback origin. Only the report and its aggregate hashes belong in source control. Leave logs, screenshots and synthetic grant identifiers in the private scratch directory.

## Repeat the checks

Use the [combined release inputs](release-37.md). Set the paths below to a new guarded host and a production UI build. The release guard refuses an ordinary backend, developer dotenv, non-loopback endpoint or customer database. The private stage contains the original, checksum-pinned guest fixtures. The owner fixture requires the stage for the five evidence forms.

~~~powershell
$r = 'scripts/suites/release'
$w = '.git/workspace'
$hostPath = "$w/ops22/final"
$dist = "$w/ui22-build/formlogic/ui/dist"
$owners = "$w/ops22/browser-final"
$legacy = "$w/ops22/browser-legacy"
python -B "$r/browser-evidence.test.py"
if ($LASTEXITCODE) { throw 'Browser evidence guards failed' }
python -B "$r/browser.py" --host $hostPath --dist $dist --stage "$w/authoritiesFinal13" --out $owners
if ($LASTEXITCODE) { throw 'Owner browser checks failed' }
python -B "$r/browser.py" --host $hostPath --dist $dist --legacy all --out $legacy
if ($LASTEXITCODE) { throw 'Installed wizard checks failed' }
python -B "$r/browser-evidence.py" --host $hostPath --dist $dist --out "$w/ops22/browser-proof.json" $owners $legacy
if ($LASTEXITCODE) { throw 'Combined evidence failed' }
~~~

Use fresh output directories. To isolate a case, use one or more --only C075 arguments, or --legacy mining, --legacy quarry or --legacy hire. The aggregator requires all 37 distinct journeys. It accepts separate successful batches if they share the same applicable driver files, backend, catalogue, reviewed pins and compiled JavaScript and CSS. It verifies the exact application archive checksums and both screenshot widths. A missing operation, changed lookup projection, missing reviewer decision, duplicate journey or return to the wizard alone fails qualification. The --decline and --revoke branches exercise alternative outcomes separately and cannot be supplied as successful positive evidence.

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

The completion proposal cannot call a cross-app resolve command. A separate operation in the shift app is required. The included FL-111 release 1.0.1 does not enforce supervisor-only closure for a critical action. Its HandoverController and HandoverRepository accept the broader staff role set at POST /api/actions/{id}/resolve, and the resolution note is optional. The host sends the member's role identifier, normally a generated UUID, while the guest's TrustedContext compares a role string. Naming a custom role “Supervisor” cannot establish that authority.

Treat mine closure as a manual safety review dependency. Before advertising an enforced supervisor decision, agree the exact role binding and policy for existing customers, add a versioned guest operation with a verified reviewer identity, check all mutation paths, and test authorised, denied and replayed closure against the upgraded archive. Never use a display label or browser-supplied identity to grant this permission.
