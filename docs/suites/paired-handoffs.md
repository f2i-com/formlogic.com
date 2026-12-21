# Paired SoftN handoffs

These private candidates address the [20 gaps in the published app versions](authority-gaps.md). They use 27 SoftN packs at version **1.0.2**, an additive SQLite v3 migration, a separate MySQL grant table and a matching FormLogic host. Existing installations keep their versions and permissions. The public catalogue, canonical design inventory and default workspace policy remain unchanged.

A reviewed proposal leaves a durable receipt in the receiving app. It does not post wages, record an expense, transfer an animal, confer a qualification or change a physical custody record. The owner certifies any information that only an external person or system can know. The checks compare that evidence against the local records and the approved receiver. They cannot authenticate an external signature, invoice, roster or measurement.

## Route contracts

| Routes | Owner evidence and receiver checks |
|---|---|
| C026, C356, C388, C389, C402 | [Dated approved time](../../scripts/suites/handoffs/Time.md) for one worker, job and empty work day on a draft timesheet. A proposed duration must be actual approved time. |
| C036, C127, C168, C440 | [Financial evidence](../../scripts/suites/handoffs/Finance.md) for labour, an approved option list, standby or an invoice line. Only the independent reviewer can unlock financial fields by confirming the checks. |
| C088, C285, C434, C444 | [Key, uniform, accessory and starter obligations](../../scripts/suites/handoffs/Custody.md) reconciled against the exact receipt or outstanding item. |
| C145, C165 | [Individual horse and sealed sample transfers](../../scripts/suites/handoffs/Transfers.md) with a precise identity or compatible container and original seal. |
| C218, C220 | [Learning evidence](../../scripts/suites/handoffs/Learning.md) against existing current competency decisions. Attendance alone cannot establish competence. |
| C282, C442, C447 | [Induction, role requirements and capacity](../../scripts/suites/handoffs/Staffing.md). C442 is a read-only lookup. A role title never establishes a skill. |

## How a local review works

1. The [builder](../../scripts/suites/handoffs/matrix.py) checks the original SoftN archive, backend and schema digests. It stages the exact PHP sources and additive migration into private copies. It regenerates the package pins and registers the new permissions only in a separate host tree. No package, service or grant in an existing installation is changed.
2. The planner binds two distinct installations of the reviewed versions to a single business and site. The worker must finish the suite installation. A draft permission cannot be used as a workspace recipe. The [host service](../../formlogic/backend/src/Services/Handoffs/SuiteHandoff.php) requires exact versions, project hashes, membership on both sides, unexpired permission, an active suite and unchanged app mappings.
3. In the source app, the authenticated owner submits `POST /api/suite/releases` with a random 32-character lowercase hexadecimal `id`, `route`, receiving app ID `receiver`, native source row `key`, typed `input`, short `evidence` reference, Unix `expires` within 24 hours and boolean `certify`. The [guest](../../scripts/suites/handoffs/Guest.php) verifies the actor and original record. A retry with an identical ID returns the same release. A second claim against that evidence is refused. Withdrawal uses `POST /api/suite/releases/{id}/withdraw` with `confirmWithdrawal` set to true.
4. For `POST /api/suite-handoffs`, the owner requests `preview`, then `grant` with the preview token as `confirm` and `manual` set to true. Both operations take the same `scope`. This binds the suite, route, release ID, target record, named reviewer, permission code and exact field list. The owner must confirm site and evidence. Finance also requires a valid period, duplicate check and open-period confirmation. See [the request examples](../../scripts/suites/handoffs/SuiteHandoffTest.php). Raw relationship identifiers are replaced with opaque references scoped to this pair and release.
5. For a review the owner calls `send` with the unchanged scope and the grant's `sendToken` as `confirm`. The recipient app records one pending receipt. The assigned member can open `/suite-handoffs/{id}` after signing in. A link alone grants nothing. The [review page](../../formlogic/ui/src/pages/apps/SuiteHandoff.tsx) shows the permitted fields or, for financial items, a reference, period and digest until approval. Decisions require a current token and an explicit manual action. Repeating a decision is safe. A contradictory decision is refused.
6. The owner can read the destination's receipt history at `GET /api/suite/inbox`. Append-only decisions retain no projected values. An owner can revoke the host grant using `revoke`, `id` and `manual` or withdraw the source release. The history remains, but the protected projection can no longer be read.
7. C442 uses only the grant and the authenticated lookup. It works with workspace writes and events off. It has no send, inbox row, decision or update to a requirement.

## Reproduce without customer data

Use the reviewed [SoftN catalogue stage](../demo-workflows/README.md), the local project PHP and Composer dependencies, MySQL, Node and Python. Use a new output directory under `.git/workspace` for every run. Do not install the generated host, expose test credentials or publish the candidate catalogue.

```powershell
$catalogue = '.git/workspace/live7/catalogue'
php scripts/suites/handoffs/check.php
php scripts/suites/handoffs/upgrade.php --catalogue $catalogue
$run = Join-Path .git/workspace ('handoff-' + [guid]::NewGuid())
python -B scripts/suites/handoffs/matrix.py --catalogue $catalogue --out $run --record
python -B scripts/suites/handoffs/matrix.py --check
python -B scripts/suites/progress.py --check --resume C442
```

Use `--only C168` instead of `--record` for one pair. Only the complete matrix can refresh [recorded evidence](handoffs.json). For a real local login use a current `npm run build` from `formlogic/ui` and run the following from the repository root.

```powershell
$run = Join-Path .git/workspace ('handoff-web-' + [guid]::NewGuid())
python -B scripts/suites/handoff-browser.py --catalogue $catalogue --out $run --route C168
```

For the complete browser pass the harness creates a single test reviewer with separate memberships in every pair. The owner operations run through the installed guest handlers and the FormLogic controller. Chromium follows a private link, signs in, records each review or opens the lookup, and checks the result after a reload. The evidence writer checks the twenty successful case markers and both screenshot sizes for each route.

```powershell
$run = Join-Path .git/workspace ('handoff-all-' + [guid]::NewGuid())
$log = "$run.log"
python -B scripts/suites/handoff-browser.py --catalogue $catalogue --out $run --route all *> $log
if ($LASTEXITCODE -ne 0) { throw "Browser check failed. See $log" }
python -B scripts/suites/handoff_evidence.py --record $run --log $log
python -B scripts/suites/handoff_evidence.py --check
```

The disposable host needs `SUITES_HANDOFF_REVIEW`, an independent random `SUITES_HANDOFF_KEY` of at least 32 bytes, a workspace epoch and the per-route gates in the ledger. The tests supply them. All credentials are local and temporary. The [migration check](../../scripts/suites/handoffs/upgrade.php) tests the original archived migration library, populated v2 databases and reopening v3.

## Results on 21 December 2026

| Check | Result |
|---|---|
| Rule fixtures | All 20 pairs passed 250 invalid input or mismatched receiver checks, an extra unknown field per route and changed revisions at both endpoints. |
| Upgrade | 27 pinned packages, 40 populated databases upgraded and reopened, 195 synthetic business rows preserved. |
| Installed host and guest tests | 39 cases with 3,364 assertions. Approve and decline on 19 separate pairs plus one lookup. The tests call the SoftN handlers, planner, worker, host service and request controller. They check the native receipt history, replay, field scope, separate reviewer, permission changes and withdrawal. |
| Authenticated Chromium on loopback | [All 20 routes](paired-browser.json) passed with one assigned member. After sign-in, 19 reviews were recorded at 390 pixels and persisted on a 1,440-pixel reload, including the [C168 standby decision](screenshots/handoff-standby-1440.png). C442 [showed a read-only role requirement](screenshots/handoff-skills-390.png). A separate run verified that a C026 decline also persisted. |

For the additional browser cases, choose a fresh output path and use `--route C026 --decline` or `--route C442`. The 1.0.2 candidates are built from the public 1.0.0 packs. FL-125 also has a separate 1.0.1 source-only trial for C176. These are independent test builds. A future merged release must preserve the earlier receipt migration.

## Release dependencies

The new host and both guest versions need qualification together. Owner setup and evidence entry currently use the APIs. A customer-facing owner editor, external evidence checks, end-user upgrade and rollback rehearsal, and formal review of the new scopes and release pins remain outstanding. A withdrawn claim cannot automatically be reused. No automatic posting or recovery of a business transaction was tested.
