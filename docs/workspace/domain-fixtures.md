# External fixtures and storage checks

The [fixture index](domain-fixtures.csv) is a source audit. The [SQLite and CSV results](evidence/domain-storage.json) record a separate execution. Join rows by project ID and verify the source SHA-256. The baseline is the local external project tree, including FL-001 through FL-250, DogWalking and FoodOrders. A staged pilot build needs its own qualification.

## Verified local outcomes

All 252 private fixture runs produced an inserted row, a later change to the same key, independent read-back and a matching native CSV row. Across those rows, **6,146 visible cells** matched. The observed edit followed 231 POST commands, 18 PATCH requests and three PUT requests. No test values are in the storage report.

The first pass completed 249 clean cases. FL-149, FL-151 and FL-188 failed because the runner had omitted the adjacent `phone.test.php` required by their acceptance tests. The corrected runner staged each missing dependency unchanged. All three reruns completed successfully. The report retains the original `probeSha256` for the first 249 cases. Each rerun overrides it with the supplemental runner digest and records the additional fixture hash. Independent verification matched all 252 project revisions to the source trees, fixture files, install definitions and respective probe versions. The scratch directories were removed.

### Examples of what is being checked

| Project | Business assertion in the existing fixture | Independent storage observation |
| --- | --- | --- |
| FL-112 | A 22,400 kg gross load less 12,400 kg tare leaves 40,000 kg on a 50,000 kg order. A truck out of service must be refused. | Create the truck at L246, mark it out of service at L254 and match 15 exported fields. |
| FL-115 | Moving 50 t between two piles conserves the total. A transfer to the same pile must be refused. | Record a feed movement at L304, void it at L315 and match 20 exported fields. |
| DogWalking | A 45-minute walk at 08:00 blocks an 08:44 start and permits 08:45. | Create the walk at L39, move it at L56 and match 13 exported fields. |
| FoodOrders | Two pizzas and a drink total 4,350 cents. Replay must leave a single ticket. | Create a menu item at L38, edit its price at L64 and match six exported fields. The storage observation is for the menu item. |

These are synthetic test cases. The special fixtures simulate guest requests and never initiate a phone call.

## Read the source audit

All 252 rows include an actual acceptance fixture path, SHA-256, app slug, task, selected request inputs, expected business result and counterexample. Twelve cases were read and annotated individually, including the six mining pilots and the two special apps. Their handwritten summaries are disabled when the source digest changes. The other 240 are static matches in the PHP syntax tree. No execution status is inferred from this file.

| Source evidence | Count | Interpretation |
| --- | ---: | --- |
| Positive write with a field or count check, plus a negative case | 252 | A rejection can address another operation in the same app. Check its own verb and route. |
| Update or state change | 252 | 249 successful PATCH statuses, FL-018’s approved-job transition and two PUT edits in the special apps. For 160 rows this scan only matched a success status. |
| Explicit app restart followed by an asserted read | 38 | A fresh app call followed by a GET and scalar or count check. This is source evidence, not a process restart. |
| Fresh SQLite connection per request | 32 | Distinct from the 38 above. The helper and factory evidence is described below. |
| Export route with status or body assertion | 250 | 204 selected exports check contents and 46 have only an identified HTTP success check. No such assertion was identified for either special app. |

`L` identifies one-based source lines in the row's PHP fixture. Short routes omit the shared `/api/` prefix. `{id}` stands for a dynamic segment. Inputs list up to four selected fields. A bare key means the value was omitted. A dollar sign refers to a PHP variable. Square brackets after a field denote array length. Captions following a bullet come from fixture assertions. The matching rules do not evaluate branches, helpers, fallback expressions or computed values. The resulting examples are a starting point for a reviewer, not an exhaustive specification. `manual_review` identifies missing checks and cases where a status alone does not prove the result. Blanks in evidence columns mean unknown.

The reader uses FormLogic's locked PHP parser. It only reads project files, and does not include or execute external code. It pairs an assigned or inline response with a nearby equality assertion in the same function scope, favours requests with concrete measurements and state checks, then looks for a 4xx result. A separate source-line check verified the fixture digests, slugs, line ranges, verbs, route stems and status literals for every automated match. All project paths are relative to the supplied root. The static index does not count supplementary PHP or browser files as separate tasks. The dynamic probe stages the three `phone.test.php` fixtures explicitly required by primary tests.

### When a dispatcher opens a new database connection

The `request_database` column traces the handler in the fixture to `source/backend/src/AppFactory.php` in the same project. “Factory” line references are in that file. The checked version of `source/backend/vendor/softn-kit/Db.php` constructs a PDO at L35, creates a new singleton at L47–50 when needed and clears it at L55–57. The audit guards that interpretation with the file digest.

- 13 helpers pass a file path or SQLite DSN to a factory creating a new Db object. Seven more reset the singleton before building the app and 12 use a factory that resets it before reacquiring it.
- For FL-115, the request helper at L91–95 passes the temporary database to a factory that clears and reacquires the connection at L20 and L24. After the transfer at L238, L252–256 call the GET helper at L128–131 twice and check a 50,000 kg change in opposite directions. FL-149 books a device at L316 and rejects a competing reservation at L341–342.
- A same-table write and later GET do not themselves establish the same row identity. The dynamic check below uses primary keys. FL-039, FL-048, FL-056 and FL-064 rebuild an app object but do not show a fresh connection in that path. Both special fixtures use SQLite in memory in their unmodified tests.

## Reproduce locally

From the checkout root with local PHP 8.4, installed backend Composer dependencies, PDO SQLite and Python 3.11, use only approved test projects. On Windows use a fresh session with a private scratch directory on a local disk. The test run used E: after the first 50 cases to reduce contention on the system disk.

```powershell
php scripts/audit-domain-fixtures.php E:/turnkey_apps/apps
$scratch = [System.IO.Directory]::CreateDirectory((Join-Path (Get-Location).Path '.git/workspace/domain-tmp')).FullName
$env:TEMP = $scratch
$env:TMP = $scratch
$env:TMPDIR = $scratch
python scripts/probe-domain-storage.py --projects E:/turnkey_apps/apps --jobs 4 --resume
```

The commands update only the local evidence files and use temporary fixture copies. Run one probe command at a time. A full audit regenerates `domain-fixtures.csv`. The separate probe writes `evidence/domain-storage.json` after each batch of ten. `--shard 0` selects the six mining pilots, the two special apps and FL-001–002. Subsequent batches follow project order through shard 25. Use `--resume` to retain passing rows only when the source, install definition, fixture, native exporter and probe digests match. Omit it for a full fresh execution. Because the command now includes supplemental fixture handling, the first run against the checked-in report rechecks older runner revisions.

### What the probe verifies

1. `scripts/probe-domain-storage.py` creates a private temporary directory for each project and copies the acceptance fixture, required local phone test and backend there. PHP has a fresh temporary database directory and its file access is limited to that project copy. No developer database, live users, network calls or external services are needed. The copy of the guest request handler calls `scripts/domain-storage-witness.php` around the original function. Each original assertion still runs. DogWalking and FoodOrders require a specific adaptation in their copies, replacing only their in-memory SQLite DSN with a private file.
2. The witness reads only tables and primary keys declared by the install definition. It takes independent read-only SQLite snapshots on either side of a guest write. It requires a newly inserted non-demo row, then a successful later request that changes a value on that same primary key. Timestamps, version counters and standard author columns alone cannot satisfy this check. The source lines identify the observed requests or the local helper call that issued them. A changed row may be a side effect of the operation. It can differ from the example selected by the static audit.
3. A further read-only connection runs FormLogic's native record exporter into an in-memory CSV stream. The witness requires an untruncated CSV, exported primary key and at least one changed field. It parses the CSV and compares every visible cell of the target record, including numeric formatting and spreadsheet escaping. It does not store any row values, personal identifiers, raw guest output or CSV data in the report.
4. A pass requires a successful fixture exit, no detected PHP warnings and the insert, edit, read-back and export observations. A failed fixture or absent evidence is reported separately. The test observes committed SQLite records inside a PHP fixture. It does not restart the full FormLogic server, exercise its marketplace installer, verify the guest's export permissions or restore from a backup. Those are separate checks.
