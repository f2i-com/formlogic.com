# Installed business homes

Run these checks from `formlogic/ui`. Use a production UI build with the matching hosted runtime and Zipp assets. The browser runner starts its own MySQL server, creates a synthetic account and copies the backend into a disposable directory. It rejects external servers and disables suite delivery. App records, sharing approvals and production credentials are unnecessary.

## Combined release

Use the candidate assembled by `scripts/suites/release/build.py` at the repository root. Supply its own `catalogue` and the MySQL installation root containing the server and client binaries. On PowerShell, for example, with `$candidate`, `$mysql` and `$evidence` set to local paths, run the two pilots first.

```powershell
python -B scripts/suite-browser.py --business-homes --combined --staged "$candidate/catalogue" --dist dist --mysql $mysql --industries S16,S12 --lifecycle --screenshots "$evidence/pilots"
python -B scripts/suite-browser.py --business-homes --combined --staged "$candidate/catalogue" --dist dist --mysql $mysql --screenshots "$evidence/all"
```

To exercise lifecycle changes on every suite, provide an explicit selection. This example runs the pilots again on the same build and splits the rest across the two test accounts. The workers use different schemas, API hosts, secrets, storage, owners and screenshot folders. Only files in the temporary backend copy use hard links.

```powershell
$ids = (@("S16", "S12") + (1..25 | Where-Object { $_ -notin 12,16 } | ForEach-Object { "S{0:D2}" -f $_ })) -join ","
python -B scripts/suite-browser.py --business-homes --combined --staged "$candidate/catalogue" --dist dist --mysql $mysql --lifecycle --two-workers --industries $ids --screenshots "$evidence/changes"
```

The default order starts with Salon and chair scheduling, then Mine operations, then the remaining cores. Use `--industries` to repeat one or more starts in an independent database. Each worker uses one business and one site. The first install creates the target. Later installs exercise the existing target and eligible shared copies. The `--combined` check verifies the recorded package pins and the presence of the test guard. Run the release verification scripts separately for the complete build. Omit `--combined` only when deliberately testing the stock backend with its own matching input.

For each installed core the test requires a zero-price reviewed plan and one confirmation. It reloads the queue page and runs the real CLI worker. It compares the home with the expected app and connection IDs, checks that no access was granted, and verifies that the UI shows the server's KPI values and every connection at both widths. It opens each installed app through its authorised address, checks the visible interactive guest on desktop and mobile, and repairs the suite. Repair must preserve all app IDs.

The optional `--lifecycle` switch also checks a queued upgrade cancellation with the CLI cancellation worker, a fresh upgrade, exclusion of one app and the links depending on it, a restore from revision 1, pause, resume, detach and resume. These changes use the reviewed plan UI, including explicit acknowledgement where required. The test checks the app list after exclusion and detachment, and requires the original installed IDs after the restore and each resume. This checks selection recovery and a compatible catalogue refresh. Schema migration and data restoration need separate tests.

Installed apps use a closed shadow tree. The runner reads the sandboxed guest’s accessibility tree through Chromium and looks for a named button and meaningful rendered text. It never changes the sandbox. Screenshots include the lead app and the dashboard at both widths. A temporary diagnostic records counts and loading state without storing the guest text. Use the completed receipt for results.

Keep each run in a new output folder. The runner checkpoints `homes.json` and local screenshots. An interrupted run can contain partial data. A completed check requires exit code zero, the requested number of cases, every expected app with its version, both widths, and `repaired` true for each case. A lifecycle pass must additionally include all eight entries under `lifecycle` for each suite. Navigation and confirmation times include the browser, network and queue polling. Compare service-only performance separately.

After the standard and lifecycle runs exit successfully, verify their generated receipts. The report checks package versions against the combined catalogue, every expected suite and app, widths, repair and change completion, screenshot presence and basic timing consistency. It records only catalogue identifiers, timings, file digests and coverage. It cannot replace the original test runs or validate the contents of a screenshot.

```powershell
python -B scripts/suite-homes-report.py --host $candidate --homes "$evidence/all" --lifecycle "$evidence/changes/worker-1" "$evidence/changes/worker-2" --out "$evidence/report.json"
```

Passing this test proves installed access, display and repair for the tested selection. Business transactions, changes to app data, policy denial, independent review, backups and migration require their own integration tests. For frontend regression tests, point `E2E_BASE_URL` at the isolated preview and run `npx playwright test e2e/suites.spec.ts e2e/suite-recovery.spec.ts`. Those tests isolate browser behaviour with HTTP fixtures.
