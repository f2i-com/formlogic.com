# Time handoffs for FL-234

These private rules propose a time entry for independent review. They create no timesheet line, payroll approval, charge or export. The target key is the existing weekly `timesheets.id`. A reviewer needs a draft proposal on a blank work day. Requiring an existing entry would duplicate work and could conflict with the employee's submitted time.

## Required owner evidence

Use the actual source row ID and supply the following typed fields in the handoff supplement. The host separately scopes the source and receiving apps, owner, reviewer, evidence reference, revision and expiry.

| Fields | Meaning |
|---|---|
| `timeApprovalRef`, `approverRef` | References to a separate signed time approval and the person who authorised it |
| `staffId`, `staffCode` | Exact FL-234 staff record and code for the person who did the work |
| `jobId`, `jobCode`, `costCodeId`, `costCode` | Exact active job and labour cost allocation in FL-234 |
| `workDate`, `approvedAt`, `approvedMinutes` | Actual work day (YYYY-MM-DD), UTC approval instant with seconds and whole approved minutes |
| `confirmSignedWork`, `confirmWorkerMapping` | Both must be the boolean `true` after checking the approval and the identity mapping |

Use the native source person ID as `workerId` on C388, C389 and C402. On all five routes the receiver checks the mapped staff ID and code and compares the exact source and destination names through a local digest. The owner must verify the identity independently. A name match alone cannot establish identity. Owners remain responsible for the validity of external time approvals, their link to these records and withdrawal when an external approval changes.

| Design | Native record and additional fields | Refusal conditions |
|---|---|---|
| C026 | FL-013 `visits`. Supply `licenceNumber`, `startedAt`, `finishedAt` and signed `utcOffsetMinutes` from the approved interval. | Incomplete visit, mismatched electrician or licence, invalid frozen circuit test digest, duration mismatch or a different local work day. The lock time never supplies the duration. |
| C356 | FL-091 `work_logs`. Supply exact `orderId` and `operationId`. | Wrong order, batch, operation, operator or work centre. Unreconciled batch minutes, changed approval date order and differences from the log date or minutes fail. |
| C388 | FL-145 `time_entries`. Supply `workerId` and `utcOffsetMinutes`. | Cancelled care visit, open exception, adjustment, another live log, void, clock discrepancy or different visit date. |
| C389 | FL-146 `times`. Supply `workerId`. | Incomplete booking, unfulfilled request, absent approval, another nonvoid time or inconsistent session date. The exact start and finish must reproduce actual minutes. Billing minutes never supply the duration. |
| C402 | FL-167 `entries`. Supply `workerId`. | Missing, edited or superseded signed revision, missing supporting evidence, wrong apprentice, date or minutes. Uses the signed-entry checks described in [Learning](Learning.md). |

UTC instants use YYYY-MM-DDTHH:MM:SSZ. Offsets are explicit integers from −720 through +840. Intervals must stay within a single work day at that offset. Use the exact day even where the connection design omits it. The host checks it locally without extending the published field list.

## Receiver

The receiving weekly timesheet must be draft, unpaid, unsubmitted, unexported and free of a finance batch. The selected work date must fall in its exact seven-day period, starting on the configured weekday. An overlapping week or any existing time entry on the day for that person, including rejected entries, requires manual reconciliation. FL-234 stores integer hundredths of hours, so durations must convert exactly and fall between one and 1,440 minutes. The rule never rounds minutes.

## Local proof

Run `php scripts/suites/handoffs/check.php C026 C356 C388 C389 C402` on the pinned catalogue. The synthetic fixtures use disposable in-memory schemas and exercise 70 explicit invalid inputs plus unknown fields and source and target changes. This verifies rule behavior in PHP. An installed guest and host run is a separate check.
