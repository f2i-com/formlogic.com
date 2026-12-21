# Connecting independently installed FormLogic apps

[Installed workflows](installed.md) · [Offline explorer](explorer.html) · [Verification results](verification.md) · [Implementation ledger](ledger.md) · [Machine-readable checkpoint](ledger.json) · [Coverage](coverage.json) · [Design brief](design/FormLogic-250-Connections.md) · [Five-minute mining walkthrough](../workspace/walkthrough.md)

All 450 proposals start **off**. The [design JSON](design/connections.json) fixes the IDs, direction, maximum field list and policy combinations. It cannot authorise access. Neither a profile nor a registered HTTP path proves that a business operation is safe. The [assessment](assessment.json) records schema and handler evidence separately from eligibility. Numbered applications only are in scope.

Open **explorer.html** directly in a browser. Search by connection, industry, app or field. Filter by stage, policy, wave and mode. Use an address fragment such as [C161](explorer.html#C161) to revisit a specific entry. The file embeds its own data and makes no network requests. It cannot change a customer's settings. It is generated from the local evidence and supplied design.

## What an owner can try locally

- For a suite installation, see [suite connection verification](../suites/route-verification.md) for the permission gates, checked subsets, private test fixtures and release suspension behavior. Suite selection grants no access.
- Start with two separately installed, supported primaries. Complete setup in each. Keep customer installations and operator directories out of the test. Follow the [pilot setup and gates](../workspace/mining.md).
- Open the source app's **Overview → Manage connections**. Choose the business, workflow, exact installation and site. Check versions, selected records and the source and local sides of each mapping. Preview fields, access duration and consequences of disconnecting. Confirm only the displayed revision. A changed preview requires another review.
- For a lookup, read from the receiving app. The [equipment and reference guide](authority.md), [calendar guide](calendar.md) and [card guide](cards.md) describe the supported subsets. A live result confers no authority to book or post. The [business directory](business-directory.png) supports reviewing and pausing links. Compare the [narrow](asset-reference-360.png) and [desktop](asset-reference-1440.png) views.
- For the mining pilot, approve commands independently. A handover can propose an assessment without closing the original action. An authorised stock reviewer can approve a matched dispatch or a compensating reversal. Check product, quantity, original receipt and transfer status. Use the [reconciliation report](reconciliation.md) for review, retry and export.
- The [installed workflow guide](installed.md) distinguishes owner reviews in the wizard from test-only readers and separately authorised actions. The [hire candidate](hire.md) requires a private pack rebuild. Sensitive transfers, specialist approvals and unsupported writes stay unavailable. The [factory](factory.md), [operations](operations.md) and [purchasing](sourcing.md) guides document further examples.

## What the checks mean

| Stage | Evidence required |
| --- | --- |
| brief-only | The design is recorded. See the outstanding verification step even when both tables exist. |
| schema-verified | An actual schema and a specific limitation or mapping were checked. A denial test can establish a limitation. |
| fixture-tested | A projection has passed isolated checks with synthetic facts. |
| pack-tested | The recorded subset has evidence from separately installed packages. Read its limitations before interpreting the result. |
| eligible | An explicitly reviewed subset is available for local consent. No owner has granted access by virtue of this status. |

The coverage report counts a route as passed only at eligibility. A passing refusal, an available review card or a tested private candidate can leave a route blocked. The version breakdown uses inventoried archives. The per-route installed pair records private candidate versions separately. The [regression report](regression.json) covers original app fixtures. [Policy evidence](policy-evidence.json) covers synthetic contracts. Neither substitutes for a route-specific installed-pair test.

## Resume an implementation session

From the repository root with Python 3.10 or later, run the following commands. The first command validates the supplied kit, verifies current evidence and prints the next mapping task. Once every mapping has been examined, it prioritises outstanding work on tested subsets in wave order. Use an ID to inspect a specific route.

```powershell
python -B scripts/connections/ledger.py --check --resume
python -B scripts/connections/ledger.py --check --resume C161
python -B scripts/connections/ledger.test.py
python -B scripts/connections/probe-schemas.test.py
```

Check the latest working tree before editing. Evidence hashes cover source revisions, pack archives, adapter code and referenced tests. A changed dependency invalidates the corresponding review. Review the diff and rerun affected tests before checkpointing again. Never promote a route because a table name matched. Keep the supplied files under `design/` unchanged.

### Refresh private test evidence

Use only authorised, disposable pack copies. Run the [source qualification](../workspace/installation.md) and [mining staging](../workspace/mining.md) procedures first. The commands below show local example paths. The original 250 staged packs and the six candidate mining builds are separate trees of `FL-nnn/pack/` directories. The staging and qualification steps require the existing pack toolchain. Preserve prior evidence on a branch or in a private copy before regenerating it.

```powershell
python -B scripts/connections/probe-schemas.py --projects E:/turnkey_apps/apps --briefs E:/turnkey_apps/FormLogic-250/briefs/catalogue.json --staged .git/workspace/staged --pilot .git/workspace/new-pilot/staged
python -B scripts/connections/acceptance.py --projects E:/turnkey_apps/apps --resume
```

The [schema probe](../../scripts/connections/probe-schemas.php) boots staged PHP against a temporary database. The [original-rule runner](../../scripts/connections/acceptance.py) retries changed or incomplete fixtures. Review the actual migration, setup and handler conditions under [schemas](schemas/) before writing an adapter.

### Run the fixtures

Run the following examples in separate disposable PowerShell sessions. Install the repository dependencies first. Use MySQL 8.4 with `MYSQL_HOME` configured, PHP with pdo_sqlite and pdo_mysql, and a temporary directory that supports filesystem links. The runner creates a loopback database and limits cleanup to its process. Never point tests at customer databases.

```powershell
Push-Location formlogic/backend
$env:FORMLOGIC_ROUTE_EVIDENCE='1'
php vendor/bin/phpunit tests/Unit/RouteInventoryTest.php tests/Unit/ReviewJournalTest.php
Remove-Item Env:FORMLOGIC_ROUTE_EVIDENCE
Pop-Location
$env:FORMLOGIC_SPECIALIST_PROJECTS='1'
python scripts/test-workspace.py --projects .git/workspace/staged tests/Integration/AuthorityLookupTest.php tests/Integration/RouteCardsTest.php tests/Integration/FieldServiceEvidenceTest.php
Remove-Item Env:FORMLOGIC_SPECIALIST_PROJECTS
```

To repeat a specific review, run the following from the root. The first command lists the installed suites. The second runs them with disposable databases. The third lists the suites for every route and checks that each one can be traced to an installed test. Supply `--pilot` with the rebuilt mining tree for mining and road tests, `--hire` for the private hire tree and `--rebuild` for the private assessment candidate. The script selects suites by pinned test path and runs the complete family. This includes related denial cases.

```powershell
python -B scripts/connections/recheck.py C197 C435
python -B scripts/connections/recheck.py C197 C435 --projects .git/workspace/staged --run
python -B scripts/connections/recheck.py --all
```

Run `node scripts/workspace-ui/explorer.mjs` in `formlogic/ui` for the no-network desktop and mobile browser tests.

[RouteInventoryTest](../../formlogic/backend/tests/Unit/RouteInventoryTest.php) generates per-route field and permission cases. [ReviewJournalTest](../../formlogic/backend/tests/Unit/ReviewJournalTest.php) exercises the journal with a simulated receiving inbox. [SpecialistFixture](../../formlogic/backend/tests/Integration/SpecialistFixture.php) verifies the disposable host and installs the real pair. [SyntheticGuestRows](../../formlogic/backend/tests/Integration/SyntheticGuestRows.php) generates isolated foreign-key fixtures. Production code must use the supported guest action for writes.

For release checks use a clean disposable checkout without a backend .env, with all reviewed runtime assets present. Run `composer analyse` in the backend and `python scripts/test-workspace.py --projects .git/workspace/new-pilot/staged --composer-test` from the root. The latter runs `composer test` in isolation. Run the normal UI test, typecheck:test, lint, build, test:ui and test:e2e scripts in `formlogic/ui`. For the signed-in demo, build the UI first and follow the walkthrough. The browser fixture uses synthetic accounts and a temporary host.

### Durable decisions

[EvidenceReview](../../formlogic/backend/src/Services/Workspace/EvidenceReview.php) connects the session, request, field service and roster readers to the host journal. Each proposal requires deliberate release. The resolver runs inside a transaction and must obtain the authenticated membership and link from the host. Reviewing, accepting, rejecting and exporting each require their own grant and a fresh read. The sender cannot supply decision fields to the recipient. Revocation, changed evidence and replay are covered by the [installed review cases](../../formlogic/backend/tests/Integration/ReviewDecisions.php).

An accepted decision records the outcome of a review. It cannot book a room, assign staff, change a guest record or post a cost. There is no public API for submitting a resolver. Customer access to these review families still requires a registered host workflow and the approvals described for each route.

## Authoring an adapter

1. Read both original rules, check versioned app logic and verify ownership of the fact. Record precise predicates, selected paths, units, conversions and missing fields. C221 uses the verified kit component table. Membership checks must follow the actual coverage records. Do not edit the original hints.
2. Follow the [policy contract](policy.md). Resolve actor, role, scope, mappings, approved revision, business and sites inside the host on every read and apply. Bind only reviewed fields. Keep local references at the receiver. Reject unknown inputs and stale versions. A guest must never supply the trusted context, an arbitrary URL or query.
3. Use a scoped lookup or an explicit source release. [ReviewJournal](../../formlogic/backend/src/Services/Workspace/ReviewJournal.php) provides review and replay machinery for trusted integrations. It does not register a public endpoint. Supply a receiver that commits a domain-unique receipt in the same transaction as the supported action. Otherwise stop at a preview. The [pilot](../workspace/mining.md) documents the actual stock path.
4. Test the approved case and negative cases with disposable independent installations. Include stale approval, changed source, duplicate and crash replay, revocation, cross-business and wrong-site denial, export leakage, standalone behaviour and disconnect as applicable. Test a supported smaller replacement when the original is unsafe. Describe limitations even for a passing test.
5. Add a reviewed report under this directory. See [field.json](field.json) and the [report generator](../../scripts/connections/reports.py). Pin only the reviewed batch with `python -B scripts/connections/checkpoint.py field`, regenerate with `python -B scripts/connections/ledger.py`, then run the resume checks. A checkpoint is development evidence. Deployment, specialist decisions and customer consent are separate.

## Migration and rollback

Use [the migration and recovery runbook](../workspace/mining.md#delivery-backup-and-rollback) and [installation checks](../workspace/installation.md). Back up host metadata and all independent guest databases together. Rehearse a populated upgrade, rollback and re-upgrade with `python scripts/test-workspace.py --projects .git/workspace/new-pilot/staged --migration`. Compare roles, customisations, submitted records and receipts. For rollback stop delivery, disable events and writes, pause links and turn reads off before restoring previous code. Retain audit history and receipts. Recover a missing acknowledgement before considering a compensating entry. Preserve the original transaction and never silently recreate a connection.
