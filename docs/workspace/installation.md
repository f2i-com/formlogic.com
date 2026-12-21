# Installer and optional receptionist ledger

Checked locally on 21 December 2026. Baseline, source roots, toolchain and disabled rollout are in [the main ledger](implementation.md). No device pairing, calls, changes to original app sources or deployment.

## 1–3 · choosing a database and recovering an installation

The previous owner and managed-file check could accept a different business app with a valid SQLite database. The browser could also send an unexpected mode and receive a bundle. A failure after a file write could roll back the MySQL row while leaving storage behind. A new random suffix made a repeated linked or standalone request look like a different install.

- **1** The authenticated `GET /api/packs/catalog/{slug}/install-options` route returns the owner's eligible apps, incompatibility reasons and actual installed app IDs. `MarketplaceController`, `SoftnPackCatalog`, `SoftnInstallContract` and `PackService` verify the package, manifest identity and version, runtime, primary target, schema version, report tables, column affinities and ordered primary keys. Only the owner can install here. Recheck under the owner row lock and native storage lock immediately before commit. Added owner columns survive. For the eight legacy projects that omit a manifest ID, compare the complete parsed source manifest. The runtime copy receives a generated ID. Remove only the exact host-generated ID for the current installation when comparing and also verify the unmodified stored project under the lock. An explicitly authored lookalike ID fails. A restore that retains another installation’s generated identity fails closed until independently validated. Unknown SQL layouts cannot opt into linking. The restricted parser reads declarations from the seed and additive migrations and never executes archive SQL in the host to infer compatibility.
- **2** Omission means bundle. Invalid JSON bodies, explicit null, unknown modes and unsupported choices fail before import. Bundled source downloads use the same mode validation. Direct JSON cannot manufacture the in-memory reporting contract.
- **3** The importer holds the account/pack advisory lock. Standalone and report IDs use stable revision and target keys. The browser generates a separate key for each intentional extra copy. `PackInstallJournal` writes and syncs a private intent before new form, hosted and native storage writes. `FormService`, `HostedAppService` and `NativeAppService` reject pre-existing paths. After rollback or the next retry with the same key, cleanup checks surviving MySQL and trash rows. An existing linked primary is never enrolled. Retain a failed journal and retry with the same private storage mounted. Do not clear the journal or delete storage manually. Recovery covers process termination and lost acknowledgement. A failed filesystem needs independent backup recovery. Workers must share the same storage.

### Ownership

```text
owner / installation in MySQL
  bundle       -> primary app -> one native SQLite file
               -> companion -> sharedDatabaseAppId -> direct primary
                            -> linkedSoftnAppId + nativeTableBinding -> same records
  softn_only   -> new independent primary app
  link_forms   -> new reporting app and forms -> verified existing primary

optional Aokie desk -> shared FormLogic form IDs -> authorised member access
                     -> follow-up task in the original Aokie desk
```

A shared form uses its original records. It does not transfer the desktop connector, an automation or a business-to-business grant. A direct reporting link is distinct from a workspace connection. Existing MySQL and native app backups remain necessary. Quiesce installing workers and complete pending retries before rolling back the installer code.

### 3 · concurrent grants on independent installations

Several parallel workers initially reported MySQL error 1213 during bundle imports, including FL-023, FL-105, FL-141, FL-150 and FL-159. The errors were intermittent. All five passed on a six-worker ten-pack replay even before the fix. The original runs did not retain their engine lock reports.

A separate two-session reproduction on the same InnoDB table definition captured the collision. Both role IDs were new and fell in the same gap on `app_role_permissions.unique_role_perm`. The two role replacements first deleted empty grant sets. Both transactions held an exclusive gap lock and waited on insert intentions for their own first grants. InnoDB chose one transaction as the deadlock victim. The per-owner install lock correctly allows these unrelated imports to proceed concurrently.

`PackService` now calls `AppUserService::initializePackRole` for uncommitted roles. It verifies the owner and role, validates grants through the existing built-in and connector paths, and skips the range deletes when the role is empty. Presets, repeated overrides, normal user edits, immutable owner roles and connector approvals retain their existing checks. No transaction isolation or concurrency setting was relaxed. `PackImportGuardsTest` puts two new role IDs in the same index interval and requires the second grant to succeed before the first commit. This regression plus `PackGrantReviewTest` passed six tests with 28 assertions on a fresh MySQL instance. The original shard reproduced by `python scripts/qualify-softn.py --projects E:/turnkey_apps/apps --imports --shard 3 --out .git/workspace/dlcheck` passed all ten packages using the serial default. Repeating with `--workers 3 --out .git/workspace/dlcheck3` also passed all ten packages, covering each install mode, bootstrap, bindings and three uninstalls for FL-023 through FL-032.

## 4–6 · choosing an instance and downloading a project

- **4** `PackDetailPage` and its API client reset account and listing state, including licences, consent, targets and selected IDs. A revision mismatch requires a refresh. Requests have a lifetime and older replies cannot replace new state. Multiple installations list the owner-visible names, versions and IDs. Archived IDs are excluded, with deliberate replacement allowed.
- **5** `PackCatalogService` exposes the verified runtime and supported modes. The detail page explains independent apps, a bundled companion and an existing primary. Missing metadata disables install. Tests include PHP and a JavaScript standalone fixture.
- **6** `PackCatalogController` serves the actual editable `.softn` project as a ZIP container. The bundled listing describes that file separately from a folder project's source ZIP. Private source actions stay hidden. Tests compare filename, media type and bytes and re-import the download through native archive extraction and project validation.

## 21 · optional Aokie

`receptionistProfile.ts`, `AokieReceptionist`, `AokieBrief`, `AppointmentSetup` and `PhoneAppointmentService` keep profile identity separate from workspace names. An unknown profile defaults to a message. Existing explicit staff diaries can be inspected and turned off. Sharing requires review. Both sharing and saving recheck the selected source, form IDs and management access. A disconnected desktop leaves the business app usable.

Support and enquiry briefs include `[FormLogic Review only v1]`. In `ui/src/data/packs/aokie-receptionist/pack.ts` and the two corresponding backend pack JSONs, the request flow refuses a live appointment on this desk. The after-call plan checks the active brief and caller turns independently of the extractor's proposed intent. A docket void creates an open human task referencing the original call in Aokie, with no order, appointment, customer mutation, SMS, ledger command or native action. The dispatcher reserves a unique key per binding and event. A stable call-derived request ID and exact-call lookup suppress replays, including closed tasks. A deactivated review brief blocks delayed actions. The call must exist and the original flow's normal settled-conversation and runtime checks still apply. This does not cover overlapping independent writers with the same call ID, a missing transcript or a desktop that never delivers the call. Operator rollout requires reviewing the Aokie starter upgrade and applying the brief. Existing installations were left untouched.

## Reproduction

Use disposable credentials and fresh storage. Set `DB_HOST`, `DB_PORT`, `DB_TEST_DATABASE`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` and `FORMLOGIC_TEST_PILOT_PACKS=E:/turnkey_apps/apps` in that isolated process. Do not point the suite at an existing business database.

- From `formlogic/backend`, `php vendor/bin/phpunit tests/Unit/PhoneAppointmentServiceTest.php tests/Unit/SoftnInstallContractTest.php tests/Unit/SharedDatabaseAndCrossAppTest.php tests/Unit/FormSqliteAndSoftnPacksTest.php` passed 83 tests with 1,389 assertions.
- `php -d variables_order=EGPCS vendor/bin/phpunit tests/Integration/PackImportGuardsTest.php` passed seven tests with 122 assertions on disposable MySQL 8.4.7. This includes real FL-111 and FL-112 local sources, a stale SQLite version, an archived target, wrong owner, valid custom column, contention on another connection, injected failures across writes and child-process exits immediately before and after commit. The first Windows run exposed a retained SQLite handle in an exception trace. Returning validation failures outside the callback fixed it.
- From `formlogic/ui`, `node node_modules/vitest/vitest.mjs run src/components/apps/AokieReceptionist.test.tsx src/components/apps/AokieRouting.test.tsx src/components/apps/receptionistProfile.test.ts src/components/apps/appointmentSettings.test.ts src/data/packs/aokie-receptionist/pack.test.ts src/data/packs/aokie-receptionist/flows.test.ts src/pages/PackDetailPage.test.tsx src/pages/apps/SoftnAppWorkspace.test.tsx` passed 637 tests. These are local component and flow fixtures, including a simulated docket request and replay. jsdom reports its unsupported full-document navigation in an existing workspace test.
- `php -d variables_order=EGPCS vendor/bin/phpunit tests/Integration/PackVendorSigningTest.php tests/Integration/AokieReceptionistUpgradeTest.php` passed 20 tests with 1,123 assertions on a second disposable MySQL. The updated flow expressions match both emitted pack files. No vendor keys, package versions or screen signatures were changed. The last adjustment to the inactive-desk condition was verified against both emitted flow definitions and in the UI test run. For a staged owner-approved upgrade, inspect `php bin/upgrade-aokie-receptionist.php --app=<uuid> --dry-run` on a disposable restored copy before considering any installation.
- The first parallel runs for FL-191 and FL-207 exposed the generated-ID mismatch after standalone installation. After the fix, `php vendor/bin/phpunit tests/Unit/SoftnInstallContractTest.php` passed four tests with 62 assertions. Four installations through the native service exercised an ID-less fixture, unrelated manifest with matching schema, explicitly supplied lookalike ID and foreign ID. Only the first reached commit. External archive results belong to the catalogue matrix.
- Next repeat on each release candidate with the staged archives and disposable users. Reconcile any remaining journals with the same install key before retiring the release.
