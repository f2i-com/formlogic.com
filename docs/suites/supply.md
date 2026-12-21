# Supply, traceability and production reviews

These 34 connections use the [suite review inbox](inbox.md). They are disabled by default. On an isolated host enable `SUITES_REVIEW_INBOX` alongside the normal suite installation, delivery, workspace read, write and event gates. The owner selects existing records at the same business and site, confirms the open period and any outside commitments, and checks the projected fields before granting access. The source owner enables and sends the request. The receiving owner can acknowledge or decline it. Both apps can then see the decision.

A decision records a receipt in FormLogic. Staff still perform any purchasing, stock movement, production, maintenance or accounting action in the appropriate app. The connection neither posts to a ledger nor grants permission to change the selected guest records. A changed record or grant requires another check.

| Routes | What to match |
| --- | --- |
| C171, C375 | Select either warehouse review or supplier review for one shutdown shortage. The kit must have one unvoided shortage log for the full outstanding quantity and no competing pick or substitution. An active or already reviewed request blocks the alternate route. |
| C021, C037, C049, C074, C126, C129, C190, C295, C328, C349, C398 | Select a matching reorder item and unit. Check the outstanding demand and any orders outside the apps. C295 requires a still-missing asset and C328 requires approval to replace the component. For C398, enter the total approved cut in tenths of a metre. Only an exact positive whole-metre shortfall can be sent. |
| C110, C115, C144, C147, C149, C150, C173, C369, C378 | Match an existing traceability lot, output or draft shipment line. Check product identity and quantity. Stored thousandths must agree exactly. C149 matches one pack per carton with the approved grade and pack size. |
| C114, C324, C364 | Match one pending transfer between different active bins. Quantity and unit must agree before anything moves. A second source cannot claim the same receiving record while the trace review is active or after acknowledgement. |
| C133, C135, C139, C140, C141, C291, C359 | Match the actual batch, component, stock, allocated cartons, meter or job. For C139 the maintenance order has no requisition table. Confirm a positive whole number of parts against one active part with the same SKU and unit as the selected warehouse item. |
| C299, C343 | C299 reviews internal restocking after a completed return and delivered replacement. C343 compares a locked baked batch with an existing receiving lot by batch reference and exact pack count. |

## Local verification

Run from the repository root with an unpacked copy of the pinned catalogue. Replace the path if the catalogue is elsewhere.

```powershell
python -B scripts/suites/verify-inbox.py --group supply --catalogue .git/workspace/live7/catalogue
```

The group covers acknowledgement and decline for each route, including retries, stale evidence and changed approvals. The tests install the actual packs and seed synthetic records in temporary databases. They verify the host review path once matching records exist. They do not verify every guest data-entry screen. The [progress report](progress.json) tracks the remaining dependencies separately.
