# Native app upgrade and recovery rehearsal

This check exercises the same native service used by an owner uploading a new version of an open SoftN app. The public and candidate archives must be unchanged. It does not grant permissions, bulk-upgrade installed suites, change production, or run against customer databases.

## Local results on 21 December 2026

All 37 changed packages in candidate inventory `36206798c08a661f4bc64b52864570b67ea5be55abc47bdaa86c3827e29e7794` completed upgrade, reopen, recovery to separate storage, version rollback and reapplication. The runner verified 33 new SQL migration receipts and checked the original data. The full local report is in `.git/workspace/native-upgrade-all/results.json`.

| Schema change | Apps | Result |
|---|---:|---|
| 2 to 4 | 1 | FL-125 preserved its sampling site and applied migrations 3 and 4 |
| 2 to 3 | 31 | Includes FL-117 with its standby asset and migration 3 |
| Unchanged | 5 | FL-001, FL-111, FL-112, FL-115 and FL-116 |

After correcting version history warnings, a separate run repeated the native upgrade cycle with explicit checks before and after going back. FL-125 reported both new migration files, FL-117 reported its single new file and FL-001 reported no new file. The second report is in `.git/workspace/native-upgrade-warnings/results.json`. The other 34 apps were checked before the display change.

## Repeated on 29 December 2026 with SoftN 0.0.66

All 37 packages completed the same cycle again on SoftN 0.0.66 (ZIPP 0.0.56) with the same 33 receipts. The report is in `.git/workspace/native-upgrade-softn-0.0.66/results.json`.

From SoftN 0.0.63 the host applies the migrations a package declares in `databases[0].migrations` before its PHP starts, and records them in `_softn_migrations`. The app's own `app_migrations` table keeps its earlier receipts. The runner accepts a new receipt in either table, compares the filename and checksum with the candidate's source, and refuses a migration recorded in both.

## Run locally

Use the packages of an earlier release, in the same folders as `catalogue/apps`, and a guarded release builder output in `.git/workspace/rc37`. From the repository root, choose a fresh output directory for each run. `--all` takes every reviewed app, without it only the 37 of the first suite release run.

```powershell
python -B scripts/suites/release/native-upgrade.py --from .git/workspace/older --out .git/workspace/native-upgrade-merged --only FL-125 FL-117
python -B scripts/suites/release/native-upgrade.py --from .git/workspace/older --out .git/workspace/native-upgrade-all --jobs 3
```

The default processes one app at a time. Up to three apps can run in parallel, each with fresh disposable storage and its own SQLite database. The runner needs the repository's working PHP, Composer dependencies, Node and SoftN runtime. It checks the pins of the new release and the archives of both. Each isolated package copy must match the input files byte for byte. The normal catalogue and suite inspector recheck listing eligibility, the declared revision, the project digest and the manifest. No customer credentials are required.

The runner updates `results.json` after every completed app. Check that the selected list covers the intended codes, every selected app has a result, and every result reached `complete`. A failed stage or interrupted run is incomplete. Rerun failed app codes using `--only` and a new report directory. Snapshots and host keys remain in temporary storage and are excluded from the report.

## What the checks establish

1. Install each original open package through `NativeAppService::install` and call its real `/api/bootstrap` route. The version number is assigned by FormLogic. FL-117 creates a standby asset and FL-125 creates a sampling site through their setup and record APIs. The other apps use an explicit synthetic name in the existing settings row.
2. Capture the full starting project, database and host configuration with `captureForBackup`. Upload the exact candidate to the same installation. Verify the new project digest, bootstrap response, database integrity, foreign keys and the original rows across all original columns. Existing migration receipts must remain intact. New receipts must match the migration filenames and SQL checksums declared by the candidate.
3. Repeat the upload with a stale generation. The service must refuse it with a conflict and keep the new project.
4. Recover the stock snapshot to empty, separate storage using `NativeAppService::restore`. Verify the original project, schema, data and host key restoration status, then reopen the guest. This models recovery from a backup. It does not overwrite an existing installation.
5. Compare the version history warning to the new migration files. Restore the prior source through `NativeAppVersions::restore` on the updated app and check its warning again. Bootstrap the prior guest and check that the updated schema, migrations and original data remain intact. Reapply the candidate using the new current generation and verify it again.

## Rollback limits

Version history rolls back app code. The SQLite schema stays at its upgraded version. The host's `databaseAhead` warning now includes existing PHP migration files declared in SoftN's primary `databases[0].migrations` above the archived schema version. The warning uses the manifests. This rehearsal also reads `PRAGMA user_version` and the migration receipts directly. PHP migrations are never copied into an archived project by this warning.

Use a verified pre-upgrade backup when an original schema is required. A backup contains the data captured at that point. Later changes require separate reconciliation. These checks do not qualify an unattended upgrade, a customer-modified project, protected app uploads, cross-app grant migration, writes made after an upgrade, or a live cutover.
