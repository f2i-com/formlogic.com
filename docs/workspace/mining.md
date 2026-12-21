# Mining connections pilot

This guide covers the local, opt-in host extension. Existing apps keep their own forms, workflows, roles, databases and exports. See [installation](installation.md) for the same-record and reporting modes and [the two walkthroughs](walkthrough.md) for example records.

## Who owns a record

```text
FormLogic account
  └─ explicitly created business (workspace_businesses)
      └─ one membership per app UUID (workspace_instances)
          ├─ FL-111 installation → primary SQLite, handovers and actions
          │    ├── exact plant code → FL-113 machines, fitments, rebuild jobs
          │    ├── exact plant code → FL-117 assets, delays and shift calendar
          │    └── selected area → FL-116 road section and issues
          └─ FL-112 installation → primary SQLite, issued and voided dockets
               └── selected product → FL-115 material, dispatch pile and holding pile

MySQL records each directional pair, version, selected keys, scoped grants,
review status, audit and pending deliveries. The guest owns its receipt.
```

An account can own several businesses. No existing owner, folder, matching name or common app slug establishes the same business. An owner must create or select a business and explicitly attest to the two installations and site, then approve the exact mapping. One enrolment per app prevents silent reassignment. The host checks both UUIDs, pack installation rows, project generations, reviewed backend fingerprints, non-demo setup and site. FL-113 supplies workshop status. FL-117 supplies operating intervals. Neither can declare equipment safe. This pilot has no central FL-243 master, currency conversion, automatic name matching or personnel sync.

`compose_apps` and shared forms keep their existing IDs. Companion views use `linkedSoftnAppId`, `nativeTableBinding` and `sharedDatabaseAppId` with the existing primary-only rule. The new adapter will not follow those database links. It never accepts SQL or a URL from a caller. The dashboard bridge, existing worker subscriptions and Aokie do not gain a route into another app. A telephone docket-void request is a separate **review task**, with no authority to void, approve or post anything. See [the reviewed upgrade path](installation.md).

## Prerequisites and isolated verification

Use the locked PHP and UI dependencies and the repository's prepared native and server sandbox runtimes. The six approved external project directories need their editable sources, `pack/`, acceptance tests and the shared build-pack and release-057 compiler tools. Use a new private output directory outside any published tree. Set `MYSQL_HOME` to the local MySQL 8.4 installation if it differs from the Windows test default. The launcher creates and shuts down its own loopback server with a random root password, data directory, schema and port.

```sh
python scripts/stage-mining.py --projects E:/turnkey_apps/apps --out .git/workspace/new-pilot
python scripts/test-workspace.py --projects .git/workspace/new-pilot/staged tests/Integration/MiningWorkspaceTest.php tests/Unit/MiningContractTest.php tests/Integration/AppStorageBackupTest.php tests/Integration/ScheduledBackupTest.php
python scripts/test-workspace.py --projects .git/workspace/new-pilot/staged --browser
python scripts/test-workspace.py --projects .git/workspace/new-pilot/staged --migration
php formlogic/backend/bin/workspace-delivery.php --dry-run
```

The browser command expects a current production UI build. It creates a private copy of the PHP stack and a temporary owner on loopback. It never uses a server supplied on the command line. A regular PHPUnit run skips the project-dependent tests without the fixture environment. A full `--composer-test` uses an isolated checkout with no developer .env. Keep this verification separate from the production data path.

The migration rehearsal requires the original Git object `2788865859e00fa47a1209d89b79676bcd1b23f6`. It loads the original MySQL and SQLite classes from that revision in fresh PHP processes. Four stages passed on MySQL 8.4.7. The prior schema stamp `74e77ae8add32f38f590c54297f8877d` advanced to `610235de49918b7982bc1cb1a72d5e71`, rolled back to the original code and advanced again. The custom screen, logic, role, installation metadata, user field and response were identical across the four stages. The original code wrote another response during rollback. That response and new audit history were present after reapplying the upgrade. All eight new tables survived rollback. This rehearsal covers storage compatibility. It does not execute the original UI or custom code.

The staging script applies a specific source change to **record** primary keys. FL-115 produced the same movement ID on two consecutive hosted requests. In 1.0.1 the six repositories use SQLite to allocate new business IDs of the same prefix and length. Primary key constraints stay in place. No credentials, receipts or existing rows change. The script invokes the existing packager, keeps reviewed companion bindings, compiles the UI and verifies the embedded backends byte for byte. It fails closed on a source shape or reviewed fingerprint mismatch. Keep the 1.0.0 standalone apps in place until a separate staged upgrade has been reviewed. Never update a trust file by blindly accepting build output.

## Contract and access

The example extension and schema are [mining.v1.json](../../formlogic/backend/resources/workspace/mining.v1.json) and [contract.schema.json](../../formlogic/backend/resources/workspace/contract.schema.json). The server owns this registry. An optional embedded `workspace` value must equal the approved contract, including all fields and events. An unsigned manifest claiming a slug is insufficient. Only reviewed PHP backends at app version 1.0.1 and schema version 2 qualify. A host edit to the selected project or change to a mapped resource invalidates the consent where its pinned identity or version changes.

The authenticated endpoint is `/api/apps/{id}/workspace`. GET discovers eligible owned installations and permitted links. POST accepts only the host operations below and uses the existing write middleware. Private responses opt out of caching. All choices use server-side allowlists. Browsing and linked reports require the corresponding explicit read scope and active app-wide permission on **both** apps. Only the approving owner can enrol, enable commands, accept, post, disconnect or remap. One optional member can read, or propose if also authorised to edit both apps. No invitation or implied membership is created. Removing the member's rights prevents subsequent operations, including queued delivery. Existing browser text is removed on hide, failed refresh or revocation detection. An already downloaded permitted report cannot be recalled.

| Operation | Preconditions and effect |
| --- | --- |
| business, choices | Owner only. Read at most 50 eligible references per page. Cursors are bound to the source. |
| preview, activate | One explicit mapping. Verify exact plant code including case and zeros, or manually select the area, product and piles. A mismatch stops the operation. Approve the server digest and enrolment to activate read-only. |
| inspect | Recheck policy before fetching projections, record versions and audit. Extra shift status requires a second direct grant at the same site. The public example is separate fictional data. |
| enable, propose | Require the separate write gate. Only the mapped record ID and its version are accepted. Monetary values, free text and customer details are excluded. |
| acknowledge, dismiss | Resolve a host review. This cannot start a rebuild, complete an inspection, close a safety action or sign off a machine. |
| approve, deliver, retry | Additional event gate. Confirm the event ID. The worker repeats actor, grant, policy, mapping, source and receipt checks. |
| pause, revoke | Increase the revision, hold outstanding work and remove access. Reconnect through a fresh preview, starting read-only. No destructive undo. |

Disambiguation is deliberate. Duplicate codes stop activation until a person corrects the authority. A single-reference preview is not a bulk migration. Unknown readings remain unavailable. Downtime is the union of intervals clipped to FL-117's actual timestamped, nonoverlapping shifts. More than 500 intervals or 100 shifts, an invalid clock or missing calendar yields unavailable. Status lists display up to 50 recent items. The report covers the latest 100 entries, warns when truncated and uses the same data for screen, signed CSV and print. Audit history shows the last 50 actions. Whole kilograms are authoritative. An outbound holding stockpile is required because the native guest supports transfers. Total mass across both piles is conserved. This integration does not create a sale, charge, shipment to a plant or inventory write-off.

## Delivery, backup and rollback

The source cursor is an explicit selection of one committed document ID and version. The packs cannot commit a MySQL outbox event inside their SQLite transaction. If the user stops after issuing a docket, nothing moves. Reopen the mapped dockets and propose that specific record. There is no historical sweep, schedule, public webhook or broker. Each event is keyed by business, installation pair, source resource and operation. The owner and originating actor remain distinct. The proposal stores the minimal document snapshot, mapping revision, timestamp, correlation and causation. The actor must check any intervening changes before approval.

The owner can deliver from the UI. In an approved isolated pilot, `php bin/workspace-delivery.php --once` from the backend drains up to ten approved events through the same checks. Do not add it to a production schedule. MySQL row locks serialise approval and delivery. The restricted stock command sends a fixed request to FL-115 as `workspace-stock` using the guest's existing staff role. It cannot choose another endpoint or change a docket. The movement and native idempotency record commit together. A redelivery first reads that record and compares the real posted movement, both piles, date, kilograms and ID. A missing, altered or manual movement with the same reference requires investigation. A void requires the original delivered event and uses a separately approved movement in the opposite direction. It never deletes history.

An unreachable destination during delivery has a five-attempt limit and delayed retries. Failures before authorisation hold the work for revalidation. Ambiguous or rejected domain actions, closed periods, unsupported units, changed versions and missing originals require review. Inspect source, approval, destination and trace before taking any manual action. Do not remove idempotency keys, change a balance directly or infer that a timeout means no effect. The source can change after its final read. The operator must reconcile a later void explicitly. This is a recoverable multi-store workflow with no global transaction.

1. Leave all four backend switches in [.env.example](../../formlogic/backend/.env.example) off. Run the dry run above, which reports the v1 table names and control states without connecting to the database. Normal schema setup and migration add eight tables, including aggregate counts. Existing data and table bindings stay in place.
2. For a consistent backup take the site out of write service, stop external consumers, wait for in-flight requests to settle and pause links with `php bin/workspace-delivery.php --pause-all`. Run the existing scheduled backup process under maintenance, keeping the MySQL snapshot, account archives, app files, uploads, configuration and applicable keys together. The standard online backup alone cannot freeze separate SQLite and MySQL writers. Verify the backup and its receipt counts in isolation.
3. For a new local pilot use an independent random epoch of at least 16 characters. Set only `WORKSPACE_READ=1` first. Review mappings and permissions. `WORKSPACE_WRITE=1` separately permits owner-enabled proposals. `WORKSPACE_EVENTS=1` additionally permits approval and stock delivery. An epoch change invalidates previous approvals. No frontend flag can grant access.
4. For rollback stop the consumer and turn events and writes off first. Pause active links, turn reads off, and restart the application processes with the saved standalone code if needed. Keep all tables, review history and receiving receipts. Do not revert a committed movement with a database restore. Disconnecting revokes access and holds pending events. Reconnect by validating the same business, installation pair and reference again. A prior receipt remains visible only with the exact same permitted mapping.
5. Restore with traffic closed and a fresh epoch. The MySQL dump appends suspension statements after the snapshot. Restoring missing native storage separately also pauses the relevant links. Importing an account as new apps does not import live grants. Use the existing RESTORE.txt and restore-app-storage.php instructions. Compare every active installation ID, business attestation, site, pack hash, last received event and period. Re-preview and enable commands only after reconciliation. Raw filesystem changes outside supported restore entry points require these manual steps too.

## Next adapter

Start with one owner-approved pair. For example, a construction plant register could provide read-only equipment references for an inspection app. Inspect actual stable primary keys, types, existing permissions and the native operation first. Version the provider and consumer, add tests and the schema, pin a reviewed backend, implement a bounded adapter with explicit field selection, then add a typed host view. Test two businesses with overlapping identifiers, role removal and a restored clone. Require a destination receipt committed with any later write. Keep the recipe unavailable until those gates pass. A shared industry label alone does not authorise a connection.
