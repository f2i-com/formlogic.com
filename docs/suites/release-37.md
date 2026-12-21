# FormLogic suite connections · release candidate 1

21 December 2026 · Based on `ad3b8f7e926eb3072e1aa20979ea29cc6fe9c74d` · **Local qualification complete for the operations below. Staging and approval pending.**

The public checkpoint has 413 connections that match the published app versions. The remaining 37 each have a working, limited path in the combined candidate. Every connection starts disabled. Updating the public site to the checkpoint created no customer grants. These tests used disposable businesses, synthetic records and installed SoftN apps. No live customer suite has been upgraded or enabled.

The [per-connection report](release-37.json) lists source, destination, operation, required versions, assertions and, where applicable, browser outcomes. It also records the exact archives, migration and recovery results, input fingerprints and files in the release. In the offline archive, open `release-37.json` next to this document.

## How an owner uses the controls

Open an active suite, choose **Connection review**, check the site and find the connection. Setup appears only for an eligible owner and a verified pair. A signed-in reviewer must already have the relevant app permissions. The URL alone grants no access.

| Connections | What the owner does | What the recipient can do |
| --- | --- | --- |
| C004, C153–C162, C371 | Use the existing wizard for equipment, mining and quarry records. Check the direction, record mapping, permissions and preview before approving the workflow. | Follow the original connection-specific rules. [Installed scenarios](release-legacy.md) |
| C075, C176, C253, C260, C281 | Choose **Manage supporting evidence**. Select the source record, verify the original document and provide the required details. Return to the wizard to select the receiving record, check the fields and choose a separate reviewer. | Acknowledge or decline a proposal. Recording the source decision alone does not send it. [Evidence required for each route](release-authorities.md) |
| C026, C036, C088, C127, C145, C165, C168, C218, C220, C282, C285, C356, C388, C389, C402, C434, C440, C444, C447 | Choose **Set up private handoff**. Select eligible records and the member. Confirm the supporting reference, period and expiry as applicable. Review the exact fields, approve access and then send. Share the review link with the named member. | Review the permitted fields and record a decision. The result is a receipt. No automatic invoicing, payroll, stock movement or personnel change follows. |
| C442 | Choose **Set up private lookup**. Check the selected role and authorise the named member for a limited period. | Read only the approved requirements. There is no approval or write operation. |

To check or withdraw a decision, reopen the same setup and use its saved history. An old link must be refused after withdrawal. Keep the audit history. Withdrawal does not erase decisions already made. A changed record or permission may require a fresh preview. Demo and sandbox sessions cannot create owner grants.

The private record and member pickers show up to 500 choices. Source evidence forms show up to 100 eligible records and history shows the latest 100 entries for the pair. Large installations may require paginated searches. Supporting references and confirmations still need human verification against the original records.

## What passed locally

| Check | Result |
| --- | --- |
| Combined inventory | All 450 numbered connection declarations match the exact app versions with their required switches available. Wrong versions and disabled delivery are denied. All 108 affected wizard recipes recognise the actual upgraded app manifests. These are compatibility checks. They do not constitute 450 new end-to-end tests. |
| Installed workflows and regressions | 96 tests with 5,016 assertions in four reports. The earlier workflows and their related checks account for 57 tests, the owner paths for 25, other affected workflows for eight and named app adapters for six. |
| Owner and recipient browsers | All 25 new owner paths reopened saved history. At 390 and 1440 pixels the 90 screenshot checks covered 25 owner pages and 20 recipient pages. Nineteen independent reviews and one lookup completed. For the five evidence forms, browser coverage ends at wizard return. The server tests continued through mapping, review and withdrawal. The 12 existing wizard paths had installed tests only in this run. |
| Further regression checks | The five evidence workflows passed both reviewer outcomes in 10 tests with 788 assertions. The merged builds also passed approval and refusal on C165 and C168 and the read-only C442 check. UI tests passed 84 cases, with type checks, scoped lint and a production build. Native version and tool tests passed 79 cases with 1,000 assertions. |
| Upgrade and recovery | 51 populated guest stores passed schema and integrity checks. All 37 changed packages passed native installation, upgrade, stale-write refusal, backup recovery, version rollback and reapplication. The rehearsal verified 33 migration receipts. [Recovery procedure and limitations](release-upgrades.md) |

FL-117 combines the standby and financial review changes at 1.0.3, schema 3. FL-125 combines custody and sampling evidence at 1.0.3, schema 4. Replacing either with a separate trial build would drop a workflow. Exact backend checks also cover cleaning, stable boarding and furniture procurement. Optional X designs remain outside this release.

## Staging checklist

1. Verify the offline archive checksum and every file in `manifest.json` before using it. This is a source delta against the commit above. Keep the existing 281-app inventory as a baseline. Its pin digest is `e24cf8874341676c1dc93b02d849ac977e973f4a1cda96c0d80c53ca19d01212`. Create a separate reviewed catalogue revision and overlay the 37 changed pack folders. The candidate pin digest is `36206798c08a661f4bc64b52864570b67ea5be55abc47bdaa86c3827e29e7794`.
2. Overlay the included FormLogic source on a clean copy of the base. Install the locked dependencies and build the UI. The archive omits credentials, database content, generated assets, vendor files and test servers. The repository's public package pins remain unchanged. Never deploy the generated test checkout.
3. Take a verified backup of the host configuration, host database, projects and guest databases. After the normal suite and workspace schema, apply the additive MySQL migrations `migrations/001_grants.sql` then `migrations/002_setup.sql`. Sources are `scripts/suites/handoffs/001_grants.sql` and `scripts/suites/release/002_setup.sql`. Confirm the reviewed release, exact package bytes and app registrations before enabling any flags.
4. Keep installation, delivery and owner controls off by default. On isolated staging only, configure a fresh random `SUITES_HANDOFF_KEY` of at least 32 bytes and a private `WORKSPACE_CONNECTION_EPOCH` of at least 16 characters. Keep these stable while consents are valid. Require the workspace read, write and events gates and the appropriate suite gates. Test accounts need actual site membership and app permissions.
5. In staging, exercise the customer path with the published UI build, independently signed-in members and an agreed upgrade cohort. Recheck stale grants, data recovery and paused delivery. Verify existing owners can still run the standalone apps. Review app versions, responsibilities and each scope before opting in. Existing customer projects, customised copies and grants have no unattended upgrade path in this candidate.
6. If the release needs to be paused, stop new deliveries and grants, retain the keys and audit history and withdraw outstanding authorisations. **Version history restores code and leaves the newer schema in place.** Recover the full pre-upgrade snapshot when the earlier schema is required. Reconcile any writes since the snapshot before switching back.

The owner switches are `SUITES_OWNER_SETUP` and, for the 20 paired workflows, `SUITES_HANDOFF_REVIEW`. Installed staging tests used `SUITES_DISCOVERY`, `SUITES_INSTALL`, `SUITES_DELIVERY`, `SUITES_REVIEW_INBOX`, `SUITES_EXTRA_LOOKUPS`, `SUITES_PRIVATE_LOOKUPS` and the relevant review gate such as `SUITES_RELEASE_REVIEW` or `SUITES_FINANCE_REVIEW`. The workspace switches are `WORKSPACE_READ`, `WORKSPACE_WRITE` and `WORKSPACE_EVENTS`. Each enabled switch has value `1`. Enabling a switch alone never grants a member access. The signed-in owner endpoint is `POST /api/suite-installations/{id}/setup`. Use the wizard to obtain a fresh preview, approve it and separately send a review when appropriate.

## Reproduce or resume from the repository

From the working tree containing the release scripts, start with `python -B scripts/suites/release/evidence.py --check` and `python -B scripts/suites/progress.py --check --resume C165`. Substitute any connection ID. The stock counts remain separate from the candidate. A removed or changed file invalidates the recorded inputs. Repeat the affected tests before recording new evidence.

Use PHP with Composer dependencies, SQLite and a disposable MySQL instance, plus the repository's Node, SoftN and Playwright tooling. Use fresh scratch paths inside `.git/workspace`. The examples assume the original pinned 281-app catalogue in `live7/catalogue`, the previously built hire, rebuild and mining packages in `suite-combined-local/catalogue`, and the five source fixtures prepared by `scripts/suites/authorities/stage.py` in `authoritiesFinal13`. The native runner uses the exact `live7` and `rc37` directory names. Preserve previous evidence when repeating in another checkout. Stop on a failed command.

```powershell
$w = '.git/workspace'
$r = 'scripts/suites/release'
python -B "$r/build.py" --catalogue "$w/live7/catalogue" --legacy "$w/suite-combined-local/catalogue" --out "$w/rc37"
php "$r/catalogue.php" "$w/rc37"
php "$r/selectors.php" "$w/rc37/catalogue"
python -B "$r/upgrade.py" --catalogue "$w/live7/catalogue" --host "$w/rc37" --stage "$w/authoritiesFinal13" > "$w/guest-upgrades.log"
python -B "$r/native-upgrade.py" --out "$w/native-upgrade-all" --jobs 2
python -B "$r/legacy.py" --host "$w/rc37" --out "$w/legacy-report"
python -B "$r/retained.py" --host "$w/rc37" --out "$w/retained.xml"
python -B "$r/families.py" --host "$w/rc37" --out "$w/families.xml"
python -B "$r/authority-wizard.py" --candidate "$w/rc37" --stage "$w/authoritiesFinal13"
python -B "$r/qualify.py" --host "$w/rc37" --stage "$w/authoritiesFinal13" --out "$w/setup-report"
npm --prefix formlogic/ui run build
python -B "$r/browser.py" --host "$w/rc37" --stage "$w/authoritiesFinal13" --out "$w/setup-browser"
python -B "$r/evidence.py" --host "$w/rc37" --legacy "$w/legacy-report" --setup "$w/setup-report" --browser "$w/setup-browser" --upgrades "$w/guest-upgrades.log" --retained "$w/retained.xml" --native "$w/native-upgrade-all" --families "$w/families.xml"
python -B "$r/evidence.py" --check
python -B scripts/suites/progress.py
python -B scripts/suites/progress.py --check --resume
python -B "$r/package.py" --host "$w/rc37" --out "$w/formlogic-37-rc1.zip"
```

The archive builder verifies the recorded runtime files, lints PHP, rejects missing compiled services and reopens the ZIP to compare every file. The archive is for a separate staging review. The release process still needs a reviewed staging build, release approval and explicit opt-in before any customer activation.
