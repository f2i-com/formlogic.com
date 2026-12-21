# Garden, bakery and cup review requests

The owner can select a record in the source app, choose the receiving app and its local target, confirm the site and time zone, then check the exact preview and expiry. Enabling proposals is a separate step. The receiver can acknowledge or decline the request in FormLogic. Either decision records a receipt in the host. The owner completes any work separately in the receiving app.

| Route | What the owner selects | What the receiver reviews |
| --- | --- | --- |
| C023 • Lawn mowing → Online quotes | A crew-verified extra on a completed stop at an active property and the receiving review inbox | A scoped property alias, service code, whole quantity and unit for a possible future option |
| C117 • Restaurant preorders → Bakery wholesale | A single frozen dish and an active standing order for rolls on the matching weekday | The dish portion count and sitting time, with the order and product bound locally |
| C120 • Reusable cups → Market stall | A good returned cup and a returnable local product measured in individual units | A scoped station alias, one physical unit and the UTC return time, with the product bound locally |

## Limits

- C023 requires the stop and extra to identify the same property. The active service must agree on the unit. Supported measures are 1–10,000 whole units of `each`, `visit` or `hour`. The request omits the address, customer, crew, notes and prices. It cannot create a quote, change an accepted amount or bill the extra again.
- C117 requires the latest freeze to be current and fully resolved. Choose the dish by its code. Confirm one roll per portion and the sitting time as the due time. A past sitting, an ambiguous or nonexistent local time, or an active exception for that product, account and date prevents the proposal. No guest choices, dietary information or surcharges are sent. The weekly order and date exceptions remain unchanged.
- C120 requires the return to match the latest issue of the same numbered cup, its current return station and the recorded time. A future return, washing the cup or issuing it again makes the record unavailable. Confirm the type matches the selected product. The request excludes the cup number, refund, bank details and staff. It cannot repeat a refund, post stock or classify wastage.

## Verification

`OperationsReview` reads the installed packages in query-only snapshots and verifies the selected rows against their signed preview. C117 and C120 also recheck the domain rules through `OperationsReader`. C023 uses the standard request policy and has no financial action.

The isolated runner installs staged packages and seeds disposable guest databases. From the repository root, run

```powershell
$env:FORMLOGIC_SPECIALIST_PROJECTS='1'
python scripts/test-workspace.py --projects .git/workspace/staged -- --filter 'Bakery|Cup|C023' tests/Integration/OperationsReaderTest.php tests/Integration/FinanceEvidenceTest.php
```

These tests use the host service directly. They cover owner mapping, preview, activation, explicit enablement, duplicate delivery, receiver decisions, paused links, redaction and unchanged destination tables.
