# Factory and supply readers

`FactoryReader` performs a read-only projection or produces a review card. The output contains no executable command. It cannot post inventory, issue goods, accept a price or create a delivery. These readers are not registered as live wizard actions. [Route evidence](factory.json) records the exact mappings, predicates, grants, excluded data and remaining business decisions.

## Verification

The isolated runner requires the same staged projects used for the schema snapshots. From the repository root in PowerShell, run

```powershell
$env:FORMLOGIC_SPECIALIST_PROJECTS='1'
python scripts/test-workspace.py --projects .git/workspace/staged tests/Integration/FactoryRoutesTest.php
```

The local run passed 16 cases and 525 assertions. Each case installs two real SoftN packages into a disposable FormLogic host, verifies archive hashes and versions, calls the guest bootstrap API and seeds synthetic records. Fixtures provide test-only examples of verified host decisions. The reader pins the reviewed backend and actual installation, uses independent SQLite primaries with query-only transactions, validates the selected fields, and rechecks the destination-local choices. Tests hash **all destination rows** before and after a repeated read, reject a wrong site, business, installation, permission or record version and deny the apply operation.

For a live proposal, a trusted host must supply current grants, approved site and crosswalk data, authoritative decision records and their revisions. Never accept the context directly from HTTP. Recompute the digest before approval. A future action will need the destination's native validation, duplicate detection and atomic receipt. A stock reversal will need a separate compensating record.

## Cases with missing authority

* C356 stays unavailable. FL-091 records `work_logs.operator_name` and `minutes_spent`. Neither establishes a published schedule or the approved identity needed by FL-234. A scoped availability lookup cannot certify actual hours or allocate labour cost. Require authorised entry and separate timesheet approval.
* For C139, a stock issue is already a deduction. An owner-approved outstanding demand is required. For C140, deduct open supply exactly once and stop on an ambiguous pending purchase.
* C003 and C302 use synthetic finance approvals in the tests. A customer charge cannot stand in for internal cost. A future aggregate requires enough completed reviews and a whole-cent mean. Neither route alters a historical quote.
* C360 omits parcel count. A completed pick does not establish the count, contact details, collection authority or delivery completion.
