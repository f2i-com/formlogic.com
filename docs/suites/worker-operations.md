# Installing suites and supervising the worker

Run all commands in this guide from the intended release's `formlogic/backend` directory unless noted. These are operator controls. Owners use the suite pages and ordinary permission previews. No switch or installation receipt approves a connection.

## Before a rollout

Keep `SUITES_INSTALL=0`, `SUITES_DELIVERY=0` and `SUITES_ROLLOUT=paused` while preparing the host. Disable the scheduler. Run HTTP and CLI as the backend account with the same application root, PHP extensions, clock, environment, MySQL database, writable storage and published catalogue. Keep all sandbox storage overrides off. Compare the deployed manifest with the tested release. The reviewed combined pins start with `36206798`. Stock pins beginning `e24cf887` cannot replace that build.

1. Stop writers, preserve the scheduled-job configuration and take a consistent backup of MySQL, native projects, guest databases, activity journals, server-side keys and configuration. Restore and verify the backup on a separate staging instance. Retain previous code and the corresponding catalogue together.
2. Check the release and inspect the target with the commands below. `--dry-run` reads switches and digests without starting a worker. `--check` takes a MySQL advisory lock and inspects the database without bootstrapping or modifying tables.

```sh
php bin/suite-worker.php --dry-run
php bin/suite-migrate.php --check
```

The migration command returns 0 when both steps are verified and recorded, 2 on missing tables or receipts, and 1 for an incompatible schema, modified digest or database error. On a backed-up, authorised target with a pending result run the following.

```sh
php bin/suite-migrate.php --apply
php bin/suite-migrate.php --check
php bin/suite-report.php --inventory
php bin/suite-report.php --status
```

`--apply` verifies existing workspace and suite table columns, adds missing orchestration tables and applies the two reviewed consent migrations in order. The migration files under `resources/suites/migrations` must match the release receipt, using LF for hashing. The command verifies types, required nullability, indexes and checks before recording each step in `suite_migration_receipts`. A pre-ledger deployment with both tables already present can be adopted after verification. A crash after a MySQL DDL commit and before its receipt follows the same path. A previously recorded table that is now missing is an error. Investigate any mismatch against the backup before further writes. The command does not run the general application installer. `--status`, `--health`, `--once` and `--cancel-only` enter normal server bootstrap and may apply pending host schema changes.

## Pilot policy

A host with no `SUITES_ROLLOUT` variable retains its existing host-wide gates. Explicitly set the variable in **both** web and worker environments on a restricted host. An invalid value or an empty list denies new installs, resume, repair, changes, setup and suite-bound delivery. `paused` applies the same restriction deliberately. Keep the setting in private server configuration.

Use the following shape for one rule, replacing the placeholders with the exact authorised values and the two 64-character digests from the approved build. A second selection needs a separate rule. Additional choices and exclusions are not implied by a core selection.

```dotenv
SUITES_DISCOVERY=1
SUITES_INSTALL=1
SUITES_DELIVERY=0
SUITES_ROLLOUT='[{"ownerId":"OWNER","businessId":"BUSINESS","siteId":"SITE","release":"CATALOGUE_SHA256","pins":"PACK_PINS_SHA256","selections":["S16"]}]'
```

Use an existing business with an exact site name. The pilot cannot create a business by supplying a matching label. A rule is an exact selection set with optional `exclude` (default `[]`). Two separate rules for S16 and S12 do not allow a combined S12 + S16 install. The gate is additional to host switches, ownership, subscription, current membership, quota, explicit copy choices, expiry, digest and route permissions. A changed policy can invalidate a pending plan. Review a new plan if a job reports `replan_required`. Replaying an accepted plan with the same digest and idempotency key returns its existing job, including during a pause.

Start with S16 and S12 in a test workspace. Verify the home, actual app versions, job history and absence of newly issued grants. Activate delivery only for separately qualified routes. During a rollout pause, leave the installer gate enabled only when the host must still process reviewed pause and detach operations. `SUITES_INSTALL=0` stops the normal worker entirely. Status and explicit withdrawals remain available. Revoking a link and cancelling an installation are separate actions.

## Scheduler and checks

Example Linux crontab for a single backend account, using a release root at `/srv/formlogic`. Replace paths with the deployed paths. Create a private, rotated log first. Verify a successful manual pass and the effective CLI switches before scheduling.

```cron
* * * * * cd /srv/formlogic/backend && /usr/bin/flock -n storage/suite-worker.lock /usr/bin/php bin/suite-worker.php --once >> storage/suite-worker.log 2>&1
```

Each pass claims up to 20 steps, including cancellations. A MySQL owner lock spans app imports and each step takes a new fenced 180-second lease. A later worker resumes the same import token after a lost acknowledgement. Retryable import and MySQL lock failures back off, then require attention after five attempts. Releasing one short-lived worker between passes picks up the current configuration.

```sh
php bin/suite-worker.php --health
```

Run the health probe from independent monitoring at least every minute. It exits 1 for alerts. A successful pass including an idle pass atomically replaces the private `storage/suite-worker.json` heartbeat. The probe reports its age, release digests, effective gate states and queue counts. A missing heartbeat, an age over five minutes, future timestamp or configuration mismatch warrants checking scheduler logs, release paths, disk space, account permissions and shared settings. An expired lease should clear after an eligible pass. A growing queue or oldest wait over five minutes warrants checking elapsed step times, lock contention, remaining leases and worker capacity. Inspect the owner's installation history for retry reasons, failed publications or jobs needing attention. Check app version, access and membership again. Keep stale work suspended until it is reconciled. A healthy heartbeat by itself says nothing about business workflow completion.

## Recovery

* For a temporary lock or interrupted import, let the next pass reconcile the durable receipt. A failed or blocked job retains its active target to prevent duplicates. Owners may retry after resolving the cause or cancel and review a new plan.
* To stop all provisioning, first pause rollout and delivery, disable installs and stop scheduling. Let any in-flight step reach its safe boundary. An authorised owner may request cancellation. Run `php bin/suite-worker.php --cancel-only` to settle explicit withdrawals with the normal installer off. This pass cannot create an installation or refresh the normal heartbeat.
* A worker never drops business data on cancellation. A partial installation is paused, with imported apps and receipts retained. Resume rechecks app identity, scope and approval. Pause, detach and connection withdrawal cannot silently reissue permissions.
* A reviewed upgrade plan keeps the current selection and checks all copies against the new catalogue. Incompatible, edited or older copies require an explicit compatible binding or a separate new copy. Existing records remain with the original app. The change plan does not migrate customer records between copies. Complete and verify any required app-specific in-place migration separately before reusing a copy.
* Restore an earlier selection through a reviewed rollback change plan naming a previous successful job from the same owner and installation. The planner uses its exact per-app receipts and current compatibility checks. Missing, archived, moved or incompatible copies block confirmation. A rollback restores references only. It cannot downgrade packages, rewind guest records, restore prior grants or reinstate a removed permission.
* For a host rollback, stop writes and the scheduler, disable delivery, workspace access and installation, preserve receipts and take a second recovery snapshot. Restore the matched code, configuration, catalogues and storage from the verified recovery point as required. Reconcile writes since that point before restarts. Preserve additive tables and existing revocations. Repeat staging checks with synthetic records before reopening access.

## Rehearsal and scheduler files

[Service](../../scripts/suites/worker/formlogic-suite-worker.service) and [timer](../../scripts/suites/worker/formlogic-suite-worker.timer) templates are available for systemd hosts. Use one scheduling method per host. Change the account and release root before installing these files. The timer waits 15 seconds after a pass. A running unit cannot overlap itself. The service relies on the same protected backend `.env` used by the web process. If the web host injects settings instead, inject matching private settings into the service. Verify the effective CLI configuration on every host after changes.

Run the following from the repository root with an isolated combined host built under `.git/workspace`. Supply PHP, its MySQL and SQLite extensions, Python, and MySQL 8.4 tools under `MYSQL_HOME/bin`. The script uses only synthetic owners and temporary secrets and creates a private loopback server. It requires a candidate with no `.env`, the loopback guard and the approved combined pins. The code copy uses hard links for immutable Composer dependencies so keep the stage on a filesystem supporting hard links inside the workspace.

```sh
python -B scripts/suites/worker-rehearsal.py --host .git/workspace/ops22/final
```

Add `--schema-only` for the narrower migration exercise. The full run signs in over HTTP, verifies a disallowed combination, enqueues S16 and S12, repeats confirmation and discards the session. It starts the actual CLI, checks a second login and validates both homes, zero new grants, the empty queue and `suite-report --status`. It then stops the web process, writes a synthetic machine through the guest API, backs up and restores MySQL and ten guest stores into a separate database and storage tree, and compares identity, records, migration receipts and queue replay. This is a same-version recovery check. It uses an independent local copy on the same machine and MySQL process. A different host, changed PHP runtime, external scheduler and live credentials still require their own validation.
