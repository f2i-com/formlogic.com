# Upgrading an existing FormLogic install

How to move a deployed FormLogic instance (an existing client install) to a new release **without
losing data**. For first-time setup see the [public folder installer](PUBLIC_FOLDER.md). For the
production checklist, full backup/restore detail, and health checks see
[DEPLOYMENT.md](../DEPLOYMENT.md).

**Already serving `public/` with a manually separated backend?** If the running updater
predates public folder support (including 0.1.53), use the [manual upgrade](PUBLIC_FOLDER.md#manual-upgrade-or-move-from-a-flat-site)
once to avoid copying the installer or inventory into the document root. Existing flat
installations can continue updating in place.

## The easiest path: the admin panel

A platform administrator can update from **Admin → Updates → Check for updates**.
FormLogic checks the latest published stable release in `f2i-com/formlogic.com` and shows its
version, size and release-notes link. Choose **Download and verify**, review the staged version,
then choose **Install** and confirm. Before installing, verify the displayed web and backend
paths. If both `index.html` and `public/index.html` exist, set `FORMLOGIC_WEB_ROOT` in
`api/.env` to the active absolute document root. Remove any accidental `public/api` copy
or link after confirming which backend holds your data. Downloading alone leaves the site unchanged.

No GitHub token or release-signing key is required for this official online update path. The wizard:

1. downloads the built release ZIP over HTTPS from the fixed official repository, verifies its
   size and SHA-256 against GitHub's release metadata, and checks its complete file manifest.
   Before applying, it re-fetches metadata for the **exact release and asset you reviewed**, hashes
   the retained ZIP again, and checks the extracted manifest against that original archive.
   A changed, unavailable or unverifiable release stops before maintenance or live-file changes;
2. closes the site for maintenance (a file flag, so it holds even mid-migration),
3. **exports the MySQL database and snapshots the current code automatically** into
   `api/storage/backups/<id>/`,
4. applies the new backend + UI files — `api/.env`, `api/storage/**` (per-form SQLite databases,
   uploads, packs), `api/logs/` and `.well-known/` are **never written**, by construction —
   and removes the files the installed release shipped that the new one doesn't (obsolete endpoints
   don't stay deployed; rollback does the same the other way). Only those: a `.user.ini`, a
   `robots.txt` or another folder you added stays. Operator-installed `extensions/` are preserved.
   On split sites routing files are only installed if missing or still identical to the
   previous release. On flat sites, preserve your edits to shipped `.htaccess` files separately.
   [Review server-managed route changes](PUBLIC_FOLDER.md#refresh-server-managed-routes) after an update. Applying is
   bound to the exact reviewed package (id + content digest) under a cross-process lock, and
   the immutable staged tree is fully re-verified immediately before any file is copied,
5. stamps the version and reopens; schema migrations run automatically on the next request.

With `opcache.validate_timestamps=0`, PHP never notices the new files: restart PHP after an update
or a rollback, or the old code goes on answering. Migrations run once the new code does.

If anything looks wrong afterwards, the same tab offers **one-click code rollback** from the
backup (the database is deliberately NOT auto-restored — records created since the upgrade are
kept; a separate, heavily-confirmed "Restore DB" exists for genuine corruption). The newest three
code snapshots are kept. An upgrade checks for free disk space before it closes the site, and an
older package installs only after you confirm the downgrade.

If the server kills an upgrade part way, the site stays in maintenance mode and the admin panel may
not load. From a shell, as the web server's user, `php api/bin/upgrade.php --rollback=<id>` puts the
code back, where `<id>` is the newest folder in `api/storage/backups` that has a `backup-info.json`.
A folder without one was never finished, and the upgrade hadn't touched the site's files yet, so only
maintenance mode needs turning off. For manual recovery, restore the backend snapshot
to `api/` and the web files to the actual document root. On split sites, keep older
snapshots' wizard, release metadata and backend files out of `public/`.

### Rolling back below v0.1.18

**With `DATA_ENCRYPTION_KEY` set, a rollback to a release before v0.1.18 breaks things, and the
snapshot won't go back until you confirm it.** Those releases can't read what the key encrypted. The
dialog in Admin → Updates says what breaks and asks. From a shell, the same refusal says so, and
`php api/bin/upgrade.php --rollback=<id> --allow-downgrade` goes ahead. A snapshot that doesn't
record a version is asked about too. A site with no key rolls back as it always did.

Until the site is back on v0.1.18 or newer:

- authenticator codes fail at sign-in. Recovery codes still work.
- webhook receivers reject every delivery, because the signature is made with the wrong key. The site
  reports nothing wrong.
- hosted apps read their encrypted records as empty, and an app that saves a record replaces what was
  there.
- encrypted items in the recycle bin can't be restored.

Installing an older package does the same. It asks you to confirm the downgrade, but that dialog
doesn't list these. See [DATA_ENCRYPTION.md](DATA_ENCRYPTION.md#rolling-back-below-v0118).

**Records kept in the browser go out of sight, with or without a key.** An app with no backend keeps
its records in the visitor's browser, which may be the only copy. v0.1.18 moved them to a new place,
named after the app's id, and an older release doesn't look there, so after a rollback such an app
opens empty, or with only its seeds, and nothing says why. The records aren't lost: they come back
when the site returns to v0.1.18 or newer. What someone adds in the meantime goes to the old place,
and a newer release doesn't read that, so it stays hidden after the site returns. The same happens to
a tab from before v0.1.18 left open beside a newer one.

### Rolling back below v0.1.23

**An app that requires a pass, such as the Age gate's, lets every member in under an older release.**
Releases before v0.1.23 have no access gate. The app's settings keep the requirement, so the gate
holds again once the site is back on v0.1.23 or newer, but until then nothing says the app is open.
Admin → Updates asks before such a rollback and says how many apps it opens. From a shell, the same
refusal says so, and `php api/bin/upgrade.php --rollback=<id> --allow-downgrade` goes ahead. A site
where no app requires a pass rolls back as it always did.

On any site with a plugin installed, whether or not an app requires its pass, an older release also
lists the plugins' own account (`plugins@formlogic.invalid`) in Admin like any other, with nothing to
stop it being acted as or given a password. Leave it alone until the site is back on v0.1.23 or newer:
a password set for it then would still sign in afterwards.

Installing an older package does the same. It asks you to confirm the downgrade, but that dialog
doesn't say this.

### Rolling back below v0.1.24

**What visitors saved in a SoftN app's browser storage is not seen by an older release.** From
v0.1.24 an app's saves are kept in the browser's IndexedDB, and each browser moves what it held in
localStorage there the first time it opens the app. An older release reads localStorage only, so its
apps open in that browser as if new. Nothing is erased: back on v0.1.24 or newer, the saves are there
again. What a visitor saves while the site runs the older release stays in localStorage, and is not
brought forward over the newer copy afterwards.

**An app bigger than an older release keeps may not open there and cannot be updated there.**
Releases before v0.1.24 keep up to 100 media files and 16 MB per app, send every picture and sound
inside the project, and do not raise PHP's memory for it. An app over those limits (a game with
hundreds of pictures, say) stays installed, but its page may fail to load on the older release.

**An app granted files loses them.** The setting stays, so the grant holds again once the site is
back on v0.1.24 or newer.
### Tabs left open across an update

A tab left open goes on running the old code against the new server. API replies name the running
release in an `X-FormLogic-Release` header. A page that sees another release shows **A new version is
ready** with a Reload button. It never reloads by itself, because someone may be typing. Only pages
newer than v0.1.20 do this, and only builds made by `scripts/package-dist.mjs` know their release.
A server on v0.1.20 or older sends no such header, nor does a proxy that strips it, so after a
rollback to one, or behind such a proxy, other open tabs are not told: they reload at their next route
once the files they need have gone. An older page gets the server's refusals instead, which
tell it to reload.

A SoftN app left open from before v0.1.24 goes on saving to localStorage. Reload it: once another tab
has opened the app on v0.1.24, that tab reads IndexedDB, and what the old tab saves after that is not
seen there.

### Keeping your own version of a backend file

An update replaces every file the release ships, so an edited one goes back to the release's version.
A site that needs its own version of some backend files can list them, and the updater puts them back
as part of the update. Keep them in a folder outside the site that the web server can read and cannot
write to, laid out as in the release, beside a `site-files.json`:

```json
{
  "files": {
    "api/src/Services/Example.php": { "sha256": "<your file>", "replaces": "<the release's file>" },
    "api/src/Services/Extra.php": { "sha256": "<your file>", "replaces": null }
  },
  "expects": { "api/src/Services/Other.php": "<the release's file>" }
}
```

Every value is a SHA-256. `replaces` is the release file yours was made from, as listed in that
release's `manifest.json`, or `null` for a file the release does not have. `expects` is optional and
names release files yours depend on. Only files under `api/src/` and `api/resources/` can be listed.
Then set both of these in `api/.env`:

```
UPGRADE_SITE_FILES_DIR=/var/lib/formlogic/site-files
UPGRADE_SITE_FILES_REVISION=<SHA-256 of site-files.json>
```

**Download and verify** compares the list with the new release, and **Install** does so again. If the
release changes a file you replace or depend on, or the folder does not match its list, the update is
refused with the names of the files and nothing is changed. Bring your version up to date with that
release, change the list and the revision, and try again.

This covers updates from the admin panel. After replacing files by hand, copy yours back too.

If a release changes `.htaccess`, the update's log says so. A server that keeps its own copy of those
rules (nginx, or an Apache site file) needs the same change made there.

The manual paths below remain fully supported and are what the wizard automates.

## Official release requirements

The updater uses published stable `vX.Y.Z`/`X.Y.Z` releases and their built
`formlogic-X.Y.Z.zip` (or `formlogic-vX.Y.Z.zip`) asset. Source archives, drafts and prereleases
are not offered. A release needs exactly one matching ZIP, at most 512 MiB, with a GitHub
`sha256:` asset digest. Older assets without a digest must be uploaded again by the publisher.
Expanded packages are limited to 2 GiB and 50,000 entries.

The server needs outbound HTTPS and PHP curl and zip extensions. Public GitHub API rate limits
apply; an unavailable API leaves the installation untouched and can be retried later. GitHub
repository access and HTTPS are the release-authenticity trust source for this path. Keep control
of the official repository and its release publishing permissions.

An older installation without this GitHub update screen needs a one-time manual upgrade using
the steps below, or a signed ZIP accepted by its existing updater. After that, use the online flow.

## Building and publishing releases

The Package workflow remains manual and **needs no signing secrets**. It checks PHP 8.2 compatibility
as well as the main PHP 8.3 suite, and installs the hosted runtime from the frozen Softn release archive in
[prepare-hosted-runtime](../.github/actions/prepare-hosted-runtime/action.yml). The packager verifies
its complete inventory, JavaScript and matching ZIPP binary, including with `--skip-ui-build`.
Development source maps are excluded.

Run `node scripts/package-dist.mjs` locally, or dispatch Package for a release tag. The workflow
uploads the ZIP, compares GitHub's reported asset digest and size against the local ZIP, and then
publishes a new draft release. Branch runs produce a workflow artifact only, which is not yet
trusted by the online updater. Compatible Softn and ZIPP versions stay pinned inside each release.

## Optional signed uploads and offline upgrades

**Upload a signed package instead** remains available for offline/custom distributions. This path
requires an Ed25519 `manifest.sig.json` verified against `UPGRADE_RELEASE_PUBKEY` in the server's
`api/.env`, as well as the complete file inventory. Arbitrary unsigned uploads are refused in
production. The development-only `UPGRADE_ALLOW_UNSIGNED=true` override remains ignored in production.

For signed builds, set `FORMLOGIC_RELEASE_SIGNING_KEY` to a private PEM **file path** locally, or
`FORMLOGIC_RELEASE_SIGNING_KEY_PEM` to its PEM contents; do not set both. Use
`node scripts/package-dist.mjs --require-signature` when an offline package must be signed.
Invalid supplied keys fail the build; the packager never silently drops a configured signature.

Optional GitHub Actions configuration:

- Secret `FORMLOGIC_RELEASE_SIGNING_KEY`: private Ed25519 PEM contents.
- Variable `FORMLOGIC_RELEASE_PUBLIC_KEY`: matching base64 raw public key, to check the intended pin.

The private PEM is loaded in memory and removed from the packager environment before npm/Composer
run. It is not written into the release or logs. Signatures are self-verified before ZIP creation.
Use an existing trusted key for installed servers. For a new trust setup,
`node scripts/generate-release-key.mjs` generates a keypair; keep its private key outside Git.

## Verification commands

`node --test scripts/release-signing.test.mjs` checks optional signing, explicit offline signing,
runtime inventory and installer behavior, including interoperability with the real PHP verifier.
PHP with Sodium must be on PATH. Backend `GitHubReleaseServiceTest` and `AdminPanelTest` exercise
official release selection, reviewed asset binding, checksum checks, backup and rollback using local
fixtures; no test installs a remote release over the development checkout.

## The deployed layout

One release ZIP serves both layouts. Keep the original ZIP intact for the updater.
All shell commands below run from the **site directory**, which contains `api/`.

| Installation | Web root | Private configuration | Release inventory |
|---|---|---|---|
| Public folder | `<site>/public/` | `<site>/api/.env` | `<site>/api/manifest.json` |
| Legacy flat | `<site>/` | `<site>/api/.env` | `<site>/manifest.json` |

The public folder installer and the updater map browser files to `public/` and backend
files to the sibling `api/`. Code rollback follows the same boundary. The wizard is
only copied on a new install with `--wizard`. Apache routes `/api/` to the private
front controller. Never extract the ZIP into `public/`.

The **archive** still follows the older flat structure.

```
<archive>/
  index.html, assets/, .htaccess, ...   <- the built UI
  api/                                  <- the PHP backend (front controller: api/public/index.php)
    .env                                <- YOUR configuration + secrets  (never replaced on upgrade)
    storage/                            <- YOUR data: per-form SQLite, uploads, packs (never replaced)
    bin/upgrade.php                     <- the upgrade CLI described below
    VERSION                             <- version string of the shipped release
  VERSION                               <- same version string, at the zip root
  install.php                           <- browser install/upgrade wizard (delete after use)
  INSTALL.txt / UPGRADE.txt             <- condensed fresh-install / upgrade steps
```

## How schema upgrades work

There is **no separate migrations folder to run**. The app carries its whole schema lifecycle in
code (`MySQLConnection::initializeSchema()` + `runMigrations()`), and every step is guarded and
idempotent (`CREATE TABLE IF NOT EXISTS`, `SHOW COLUMNS`/`SHOW INDEX` before each `ALTER`). Three
ways to apply it:

1. **Automatic** — the web app runs the same schema bootstrap on startup, so the *first request*
   after the new files land migrates the database by itself. Fine for small installs.
2. **The CLI (`api/bin/upgrade.php`) — preferred**, especially for larger installs: it runs the
   migrations *deliberately, before traffic hits the new code*, with step logging and an exit code —
   instead of paying the migration cost inside a live web request (PHP-FPM time limits, no
   visibility, a slow first request on big tables). It also verifies the core tables afterwards and
   stamps a `schema_meta` table (`app_version`, `last_upgrade_at`, `upgrade_source`) so the install
   records what it was upgraded to, and `schema_stamp` so the first request doesn't migrate
   again. It is idempotent — running it twice is safe.
3. **The wizard (`install.php` at the web root, shipped in every release zip)** — for operators
   without shell access: it detects the existing install (configured `api/.env` + core tables in
   the database) and offers **"Upgrade existing installation"**, which runs the exact same
   `initializeSchema()` + `runMigrations()` path, verifies the core tables, and stamps
   `schema_meta` with `upgrade_source=installer` (version from the shipped `api/VERSION`). It
   also re-checks file permissions and the execute bit on the Linux sandbox launcher. Once installed the wizard
   locks itself. A flat site can temporarily use `SetEnv INSTALL_ENABLE 1` in the web-root `.htaccess`.
   On a split site prefer the CLI. A deliberate browser upgrade requires placing the wizard in
   `public/`, temporarily enabling its scoped PHP handler and setting the variable in the
   virtual host. Restrict access during the upgrade. Remove the setting, handler and
   `install.php` afterwards, test the Apache configuration and reload it.

## Upgrade steps

### 1. Back up first

Non-negotiable. A FormLogic backup is the **database plus the on-disk data** (see
[DEPLOYMENT.md §2](../DEPLOYMENT.md#2-backup--restore) for the full detail):

```bash
umask 077
backup=/srv/backups/formlogic/$(date +%F-%H%M%S)  # outside all document roots
mkdir -p "$backup"
mysqldump -u USER -p formlogic | gzip > "$backup/db.sql.gz"
tar czf "$backup/storage.tar.gz" -C api storage
cp api/.env "$backup/env"
```

Stop the site for this `tar`, as [DEPLOYMENT.md §2](../DEPLOYMENT.md#2-backup--restore) says: a copy
of a SQLite database and its `-wal` file made while the site runs can miss records or be damaged. If
the site has to stay up, run `php api/bin/backup-accounts.php` instead, which takes a
consistent snapshot of each database into `api/storage/backups/scheduled/`.

### 2. Replace the files — except `api/.env` and `api/storage/`

For a **public folder site**, follow the [manual cutover instructions](PUBLIC_FOLDER.md#manual-upgrade-or-move-from-a-flat-site).
Prepare the release at a separate path, preserve private data and local web files, and
switch to the new tree during the maintenance window.

For a **legacy flat site only**, replace release files at the document root, preserving:

- `api/.env` — your configuration and secrets (the release ships `api/.env.example` for reference;
  compare it against your `.env` for any new settings)
- `api/storage/` — your data: per-form SQLite response databases, uploads, pack archives
- `api/logs/`, `extensions/`, `.well-known/` and other operator-managed files

Replace the application code and built UI as a complete set. Keep the previous version
outside served directories until verification succeeds. Remove `install.php` if using the CLI.

### 3. Run the upgrade CLI

```bash
php api/bin/upgrade.php
```

Without `--app-version` it falls back to the shipped `api/VERSION` file (else stamps `unknown` —
though `unknown` never overwrites a previously stamped real version). Expected output ends with:

```
[...] Schema ensured (base tables present).
[...] Migrations applied (every step is guarded — already-applied steps are no-ops).
[...] Core tables verified: 8/8 present (users, forms, apps, app_forms, app_users, app_submission_idempotency, app_domains, rate_limits).
[...] schema_meta stamped: app_version=<v> (...), last_upgrade_at=<utc> UTC, upgrade_source=cli.
[...] Upgrade complete. Running this command again is safe (idempotent).
```

If you skip this step, the app still migrates itself on the first request — the CLI is just the
observable, pre-traffic way to do the same thing.

### 4. Verify

```bash
php api/bin/upgrade.php --check     # read-only drift report, exit 0 = good
curl -fsS https://your-domain/api/health       # public heartbeat: {"status":"ok",...}
```

`--check` compares `schema_stamp` with this code: it matches once all of this code's migrations
have run, so a database that missed an upgrade fails here. It then lists every core table, a set of
recently-migrated columns/indexes and the `schema_meta` version stamp. For a deeper post-upgrade
diagnosis, `GET /api/health/deep` (authenticated) runs the full Doctor checks — see
[DEPLOYMENT.md §5](../DEPLOYMENT.md#5-health--diagnostics).

### 5. Rollback (if needed)

Restore the backup from step 1: the old files, the MySQL dump, `api/.env`, and `api/storage/`
together (MySQL rows point at SQLite files on disk — restore both sides or you get orphaned
responses). Migrations are additive/guarded, so a database that was migrated forward generally
still works with the previous release's code, but restoring the DB dump alongside the old files is
the clean, supported rollback. Going below v0.1.18 this way breaks the same things:
see [Rolling back below v0.1.18](#rolling-back-below-v0118).

## CLI reference — `api/bin/upgrade.php`

| Invocation | What it does |
|---|---|
| `php api/bin/upgrade.php --app-version=<v>` | Ensure schema + run all migrations, verify core tables, stamp `schema_meta` with `<v>` and with `schema_stamp`, so the first web request doesn't run them again |
| `php api/bin/upgrade.php` | Same, version taken from the `api/VERSION` file (else `unknown`, which never overwrites a real stamp) |
| `php api/bin/upgrade.php --check` | **Read-only**: report whether this code's migrations have run (`schema_stamp`) and which core tables / recently-migrated columns/indexes exist. Writes nothing |
| `php api/bin/upgrade.php --rollback=<id>` | Put back the code snapshot in `api/storage/backups/<id>`. The database is left as it is |
| `php api/bin/upgrade.php --rollback=<id> --allow-downgrade` | The same, for a snapshot that can't read this site's encrypted data. Without the flag it says what would break, and exits 1 |
| `php api/bin/upgrade.php --help` | Usage |

Exit codes: `0` success / check passed · `1` drift found or post-migration verification failed ·
`2` bad arguments, config error, or database unreachable (the error message names the host/database
it tried and points at `api/.env`).

The CLI reads the same `.env` + `config/settings.php` the app uses, so no extra configuration is
needed — if the app can reach the database, so can the CLI.

## Notes

- **Source checkout instead of a release zip?** The backend lives at `formlogic/backend`, so the
  same command is `php formlogic/backend/bin/upgrade.php --check`. After pulling new code, also
  run `composer install` in `formlogic/backend` and rebuild the UI (`cd formlogic/ui && npm
  ci && node ../../scripts/fetch-softn-release.mjs && npm run build`) — the release zip ships both pre-built.
- **Idempotent by design**: every schema step is guarded, so re-running the CLI (or letting the web
  app re-run the same migrations) never double-applies anything.
- `app_version`, `last_upgrade_at` and `upgrade_source` in `schema_meta` are only stamped by
  deliberate upgrades — `upgrade_source=cli` (this CLI) or `upgrade_source=installer` (the wizard's
  upgrade mode); an install that has only ever auto-migrated via the web app won't have them —
  `--check` reports that informationally, not as drift. `schema_stamp` is different: the web
  app writes it too, and `--check` fails without it. A fresh install has it after its first request.
- **API keys limited to specific forms** reach only the `/forms` routes since v0.1.18. An integration
  that used one for `/flows`, `/flow-runs`, `/flow-kv` or `/app-logic` now gets `403`, and needs a key
  with no form restriction. See [API.md](API.md#authentication).
