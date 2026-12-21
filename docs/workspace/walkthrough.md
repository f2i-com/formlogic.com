# A five-minute mining walkthrough

Use the prepared disposable build from [the pilot setup](mining.md). Keep production switched off. The public **Mining example** on `/industries/mining` takes less than a minute and runs in memory. The steps below use the real 1.0.1 guests. Setup time is separate.

For an automated demonstration on this checkout, run these from the root.

```sh
python scripts/test-workspace.py --projects .git/workspace/new-pilot/staged --browser
python scripts/test-workspace.py --projects .git/workspace/new-pilot/staged tests/Integration/MiningWorkspaceTest.php
```

The first command signs a temporary owner into the local UI. The second command exercises native guest operations and the host service, including both handovers, a real workshop job, the void and a receipt recovery. Both use separate, short-lived databases. The source of the fictional records is [MiningWorkspaceTest.php](../../formlogic/backend/tests/Integration/MiningWorkspaceTest.php). The browser check is [connected.mjs](../../formlogic/ui/scripts/workspace-ui/connected.mjs).

## Prepare the records for manual practice

Use only a disposable installation with the three pilot gates configured for local testing. Install standalone copies of FL-111, 112, 113, 115, 116 and 117 and complete setup at **Site A**. Skip guest demo data. The separate **Site B** copy of FL-113 deliberately uses the same plant code. There is no automatic linking on install.

- In handover, set up area PIT-N. Open shift TEST-D and create the action “Inspect drive bearing” on CAT-793F-04 for Supervisor A. Create this machine in both rebuild registers. At Site A add the machine as a standby asset and create two delays from 08:00 to 08:30 and 08:10 to 08:40 in the same day shift. Use an actual shift with clock offsets. Log one issue against haul-road section SEC-N1.
- At the quarry use product **000012**, an order for 60.000 t and a truck with tare 12.000 t and sufficient GVM. Start a November 2026 period in FL-115 with two active stockpiles of the same material. Enter 100.000 t in ROM-1 and zero in OUT. Use a gross reading of 30.000 t and tare 12.000 t to issue an 18.000 t docket within the period.

## First two minutes · shift handover

1. Open FL-111 → Overview → Manage connections. Create Mining A, choose Component rebuilds and the Site A installation. Confirm that the same code at Site B is unavailable. Choose the action and its exact plant match. Preview the mapped fields and approve read-only.
2. Open the link. Choose Review commands → Enable commands → Propose rebuild. Open the source action. It remains open. Carry it through TEST-N and TEST-D2, assigning Fitter C on the acknowledgement. Confirm the original owner, original shift and raised time, two carries and one proposal.
3. Set up the standby link at the same site and check **Include permitted rebuild and standby records**. Verify 40 minutes of downtime, plus any matching workshop record. Follow its source link. Map PIT-N to SEC-N1 separately and propose a road inspection. Marking the review complete never closes an action or releases plant.

## Next two minutes · weighbridge dispatch and void

1. From FL-112 Overview, choose the same business and Outbound stock transfer. Choose product 000012, source ROM-1 and outbound holding pile OUT. Preview units, confirm read-only and check the actual balance.
2. Enable commands separately. Propose the 18.000 t transfer. Actual stock is still **100.000 t** and projected stock is **82.000 t**. Confirm deduction and post the approved movement. Reload. Inspect the docket ID, movement ID, date and net dispatched in the reconciliation report.
3. In FL-112 use the authorised Void action with a reason and a reversal date inside the open period. Refresh, propose the return and approve it independently. Actual stock is **100.000 t**, two posted movements remain and the report nets to zero. A retry must return the same receipt. The integration test replays the dispatch three times and the return once.

## Final minute · access and recovery

Download CSV and open Print report. Compare the same signed rows and totals. Revoke the link and confirm the projections disappear. Original dockets and ledger movements remain in their own apps. Reconnecting starts with a fresh read-only preview. Inspect a pre-existing manual movement and a docket outside the open period in the integration test. Neither should produce an extra posting.

[Signed-in shift](evidence/connected-shift.png) · [Signed-in owner and real ledger](evidence/connected-owner.png) · [Interactive example](evidence/example-shift-390.png) · [Print fixture](evidence/connections-print-768.png)
