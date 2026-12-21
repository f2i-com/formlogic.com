# Reviewing and exporting the pilot queue

In an active mining connection, open **Reconciliation report** beneath the event queue. Each page shows up to 100 events. Use **Older events**, **Newer events** or **Latest events** to move through history. Source records have separate controls. Changing the event page leaves the source record page in place.

The report lists the entries shown, including failures that need attention. The net dispatched subtotal counts delivered movements with verified receipts on that page. A reversal reduces that subtotal. The projected stock balance is unavailable for a partial queue or an uncertain receipt. Check the ledger for the current balance.

## Access and approval

The stockpile, rebuild, road and C157 pilot workflows disclose owner export access at preview. Approval records the setting in the approved policy digest and issues a dedicated export grant to the approving owner. Delegated readers can review their permitted queue. Only the owner gets the export controls. Earlier links without that grant keep their existing read permissions. To enable export, pause and review the same mapping again before consenting to a new revision. This also holds pending work, so review the queue first.

Both **Download CSV** and **Print report** request a fresh release from the host. A changed page, expired grant, changed mapping or inactive connection cancels the request. The wizard clears the rejected inspection and any open confirmation. Use **Test and refresh** to load current data and review it before trying again. Revocation cannot recall files that someone has already saved.

## Host contract

- `inspect` returns `eventNext` for older events and `partial` whenever the page excludes history in either direction. The host orders by descending event time and then ascending event ID. Each signed `eventCursor` belongs to one actor, business, connection, revision and approved mapping. It cannot serve as a source record cursor. New work can arrive while reviewing older pages.
- `reportToken` binds the page contents to the current scope and position. It is available only for an eligible owner with a matching export grant and a nonempty queue. It carries no independent authority.
- `export` takes the link, revision, event cursor, format (`csv` or `print`) and the token as `confirm`. The host checks read and export grants, both app permissions, expiry, version and mapping, then reloads the events and rechecks receipts. Caller-supplied rows are ignored. A mismatched token returns `report_changed`.
- The response includes only the event ID, source record ID, event kind, document code, date, quantity, receipt, status and failure code, plus page metadata. The UI prints or serialises these newly released rows. CSV cell handling escapes quotes and neutralises formula prefixes.
- Successful release records `reconciliation_csv` or `reconciliation_print` under the owner, link, revision and time. The trace is a hash of the page token. This audit records a release to the browser. It cannot confirm that a printer ran or a download finished.

## Reproduce locally

Run from the repository root with the reviewed 1.0.1 pilot staged privately. The integration fixture verifies the installed pack inputs against [the pilot inventory](schemas/pilot.json), then uses isolated installations and a disposable database. It seeds 105 synthetic events at the same timestamp and checks ordering, scope, changed rows, grant withdrawal, pause, both formats, redaction and audit. This test does not post stock movements.

```powershell
$env:FORMLOGIC_SPECIALIST_PROJECTS = '1'
python scripts/test-workspace.py --projects .git/workspace/mining3/staged tests/Integration/WorkspaceExportTest.php
Push-Location formlogic/ui
node node_modules/vitest/vitest.mjs run src/components/apps/WorkspaceConnections.test.tsx
Pop-Location
```
