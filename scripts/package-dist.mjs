#!/usr/bin/env node
/**
 * FormLogic — distributable zip packager.
 *
 * Build one release ZIP for both private-backend and legacy flat sites.
 *
 *   <zip root>/            the BUILT ui (contents of formlogic/ui/dist: index.html, assets/, .htaccess, ...)
 *   <zip root>/api/        the backend (front controller api/public/index.php), production-filtered
 *   <zip root>/api/bin/install-public.php prepares sibling public/ and api/ trees
 *   <zip root>/install.php the optional browser install/upgrade wizard (delete after installing)
 *   <zip root>/INSTALL.txt fresh-install steps (wizard first, manual fallback)
 *   <zip root>/UPGRADE.txt existing-install steps (wizard upgrade mode / api/bin/upgrade.php + docs/UPGRADING.md)
 *   <zip root>/VERSION     version string (also copied to <zip root>/api/VERSION)
 *
 * Version resolution: git tag vX.Y.Z at HEAD (stripped "v") when building a tag, else "<short-sha>-<yyyymmdd>".
 *
 * Used by BOTH CI (.github/workflows/package.yml) and local devs (Windows Git Bash + Linux).
 * Node builtins only — no npm deps at the repo root. External tools it shells out to:
 * npm (UI build), Composer, PHP (layout check), git (version), zip OR PowerShell (archive).
 *
 * Usage:
 *   node scripts/package-dist.mjs [--release] [--require-signature] [--skip-ui-build] [--no-install] [--out <dir>] [--keep-staging] [--version <v>]
 *
 *   --release        ship only a server sandbox one CI run built (bin/runtime/SOURCE.json build.by 'ci');
 *                    package.yml passes it, a local package takes launchers built here too
 *   --require-signature  require an Ed25519 signature for offline/custom distribution
 *   --allow-unsigned  compatibility flag; GitHub-verified releases need no signing key
 *   --skip-ui-build  reuse the existing formlogic/ui/dist (must exist and contain .htaccess)
 *   --no-install     skip `npm ci` before the UI build (reuse existing node_modules)
 *   --out <dir>      output directory (default: <repo>/dist-package)
 *   --keep-staging   keep the staging directory next to the zip for inspection
 *   --version <v>    override the resolved version string
 *
 * The working tree is never mutated: the backend is COPIED into staging and
 * `composer install --no-dev` runs against that copy, so the dev vendor/ is untouched.
 * (The UI build itself writes ui/dist and syncs the prelude via its normal prebuild step.)
 */

import { cpSync, copyFileSync, existsSync, mkdirSync, readdirSync, readFileSync, rmSync, statSync, writeFileSync } from 'node:fs';
import { spawnSync } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadReleaseSigner, signReleaseManifest } from './release-signing.mjs';
import { checkReleaseRuntime, checkAppEditors, checkNativeRuntime, checkDistEngines, zippLicensesText, engineIdentity } from './release-runtime.mjs';
import { checkSiteZipp, withSiteZipp } from './site-zipp.mjs';
import { prepareBotRelease } from './fetch-bot-release.mjs';

import { checkSandbox } from './runtime-provenance.mjs';
import { runtimeIdentity, checkZippTree, checkZippVariantTree, checkTorchCopies, verifiedContainerEngines } from '../formlogic/ui/scripts/hosted-runtime-artifact.mjs';

const isWindows = process.platform === 'win32';
const repoRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const uiDir = path.join(repoRoot, 'formlogic', 'ui');
const distDir = path.join(uiDir, 'dist');
const backendDir = path.join(repoRoot, 'formlogic', 'backend');

// ---------------------------------------------------------------------------
// Backend production filter (the pinned packaging contract).
//
// COPY (allowlist) — everything the app needs at runtime:
//   bin/        maintenance CLIs (upgrade.php, idempotency-cleanup.php, webhook-worker.php,
//               reconcile.php) + the sandbox launchers (bin/runtime/) the script runtime
//               shells out to, with the SOURCE.json that says which ZIPP release and CI run
//               built them (generated: CI or scripts/build-runtime.sh, never git).
//   config/     settings.php
//   database/   schema.sql + migrate.php (schema files only — no runtime SQLite lives here;
//               per-form SQLite DBs live under storage/forms which ships EMPTY)
//   public/     the front controller (api/public/index.php) + .htaccess
//   resources/  formlogic prelude JS, cacert.pem, marketplace packs, sample apps
//   src/        the application
//   composer.json + composer.lock (vendor/ is installed FRESH with --no-dev in staging)
//   .env.example (shipped; the real .env is created by the installer, never shipped)
//
// EXCLUDE (never ships):
//   tests/ phpunit.xml .phpunit.cache  — dev/test only
//   .env                               — secrets
//   logs/* storage/*                   — runtime data (the empty skeleton IS recreated below)
//   scripts/                           — dev-only tooling (build-expression-corpus.php);
//                                        provision-demo.php lives in bin/ so it SHIPS
//   vendor/                            — dev vendor may contain dev deps; replaced by a fresh
//                                        `composer install --no-dev --optimize-autoloader`
//   README.md                          — developer doc, not needed at runtime
//
// SKELETON (created empty, with a .gitkeep placeholder so every zip backend —
// PowerShell Compress-Archive in particular — preserves the empty directories):
// these are exactly the dirs the code expects (settings.php sqlite storage_path
// = storage/forms, packs storagePath = storage/packs, FileStorageService =
// storage/uploads, pack screenshots = storage/pack-screenshots, Monolog = logs/;
// mirrors the e2e.yml "storage dirs" step).
// ---------------------------------------------------------------------------
const BACKEND_COPY_DIRS = ['bin', 'config', 'database', 'public', 'resources', 'src'];
// .htaccess: FilesMatch-scoped secrets deny (defense in depth inside api/ — the web-root
// .htaccess is the primary guard; this one keeps .env/SQLite safe even without it).
const BACKEND_COPY_FILES = ['composer.json', 'composer.lock', '.env.example', '.htaccess'];
const BACKEND_SKELETON_DIRS = [
  'logs',
  'storage/forms',
  'storage/locks',
  'storage/form-templates',
  'storage/pack-projects',
  'storage/hosted-apps',
  'storage/native-apps',
  'storage/native-app-uploads',
  'storage/packs',
  'storage/uploads',
  'storage/pack-screenshots',
];

// --- tiny CLI ---------------------------------------------------------------
const cli = { release: false, requireSignature: false, allowUnsigned: false, skipUiBuild: false, noInstall: false, keepStaging: false, out: null, version: null };
{
  const args = process.argv.slice(2);
  for (let i = 0; i < args.length; i++) {
    const a = args[i];
    if (a === '--release') cli.release = true;
    else if (a === '--skip-ui-build') cli.skipUiBuild = true;
    else if (a === '--require-signature') cli.requireSignature = true;
    else if (a === '--allow-unsigned') cli.allowUnsigned = true;
    else if (a === '--no-install') cli.noInstall = true;
    else if (a === '--keep-staging') cli.keepStaging = true;
    else if (a === '--out') cli.out = args[++i];
    else if (a.startsWith('--out=')) cli.out = a.slice('--out='.length);
    else if (a === '--version') cli.version = args[++i];
    else if (a.startsWith('--version=')) cli.version = a.slice('--version='.length);
    else if (a === '--help' || a === '-h') {
      console.log('Usage: node scripts/package-dist.mjs [--release] [--require-signature] [--skip-ui-build] [--no-install] [--out <dir>] [--keep-staging] [--version <v>]');
      process.exit(0);
    } else {
      fail(`Unknown argument: ${a} (see --help)`);
    }
  }
  if (cli.out === undefined || cli.out === '') fail('--out requires a directory argument');
  if (cli.version === undefined || cli.version === '') fail('--version requires a value');
}

let stepNo = 0;
function step(msg) {
  stepNo += 1;
  console.log(`\n==> [${stepNo}] ${msg}`);
}
function info(msg) {
  console.log(`    ${msg}`);
}
function fail(msg) {
  console.error(`\nERROR: ${msg}`);
  process.exit(1);
}

/** Quote an argument for cmd.exe (only needed for .cmd/.bat shims like npm/composer on Windows). */
function winQuote(arg) {
  const escaped = String(arg).replace(/%/g, '%%').replace(/"/g, '\\"');
  return /[\s"^&|<>%]/.test(arg) ? `"${escaped}"` : escaped;
}

const WINDOWS_CMD_SHIMS = new Set(['npm', 'npx', 'composer', 'pnpm', 'yarn']);

/** Run a command, streaming output; hard-fails the build on a non-zero exit. */
function run(cmd, args, opts = {}) {
  info(`$ ${cmd} ${args.join(' ')}${opts.cwd ? `   (in ${path.relative(repoRoot, opts.cwd) || '.'})` : ''}`);
  const spawnOpts = {
    stdio: 'inherit',
    cwd: opts.cwd || repoRoot,
    env: { ...process.env, ...(opts.env || {}) },
  };
  // Only .cmd/.bat shims (npm/composer) require shell:true on Windows (CVE-2024-27980);
  // run native binaries directly without a shell so metacharacters are never interpreted.
  const needsWindowsShell = isWindows && (
    WINDOWS_CMD_SHIMS.has(cmd.toLowerCase()) || /\.(?:cmd|bat)$/i.test(cmd)
  );
  const res = needsWindowsShell
    ? spawnSync([cmd, ...args.map(winQuote)].join(' '), { ...spawnOpts, shell: true })
    : spawnSync(cmd, args, { ...spawnOpts, shell: false });
  if (res.error) fail(`failed to run ${cmd}: ${res.error.message}`);
  if (res.status !== 0) fail(`${cmd} ${args[0] ?? ''} exited with code ${res.status}`);
}

/** Run a command and capture stdout (empty string on any failure). */
function capture(cmd, args, opts = {}) {
  const res = spawnSync(cmd, args, { cwd: opts.cwd || repoRoot, encoding: 'utf8', shell: false });
  if (res.error || res.status !== 0) return '';
  return (res.stdout || '').trim();
}

function commandExists(cmd, probeArgs) {
  const res = spawnSync(cmd, probeArgs, { stdio: 'ignore', shell: false });
  return !res.error && res.status === 0;
}

// --- version ----------------------------------------------------------------
function resolveVersion() {
  if (cli.version) return cli.version;
  // CI tag build: GITHUB_REF_NAME is the tag (workflow triggers on v*).
  if (process.env.GITHUB_REF_TYPE === 'tag' && /^v\d/.test(process.env.GITHUB_REF_NAME || '')) {
    return process.env.GITHUB_REF_NAME.slice(1);
  }
  // Local build of a tagged commit.
  const tagAtHead = capture('git', ['tag', '--points-at', 'HEAD', '--list', 'v*'])
    .split('\n')
    .map((t) => t.trim())
    .find((t) => /^v\d/.test(t));
  if (tagAtHead) return tagAtHead.slice(1);
  // Untagged: short SHA + date.
  const sha = capture('git', ['rev-parse', '--short', 'HEAD']) || 'unknown';
  const now = new Date();
  const date = `${now.getUTCFullYear()}${String(now.getUTCMonth() + 1).padStart(2, '0')}${String(now.getUTCDate()).padStart(2, '0')}`;
  return `${sha}-${date}`;
}

// --- zip note templates -------------------------------------------------------
function installTxt(version) {
  return `FormLogic ${version} — fresh install
====================================

This ZIP supports two layouts on a single domain. Extract it outside the
live site and verify the release digest before running any scripts.
The archive contains:

  /            the built web app (index.html, assets/, .htaccess, ...)
  /api         the PHP backend (front controller: api/public/index.php)
  /install.php the browser install/upgrade wizard (DELETE after installing)
  VERSION      this release's version (also at api/VERSION)

Requirements
------------
- Apache 2.4 with rewrite, headers, alias, env, setenvif, mime and dir enabled.
  The public layout uses a server-managed include with AllowOverride None.
  Only the legacy flat layout needs AllowOverride All for .htaccess.
- PHP 8.2+ (8.3 recommended) with pdo_mysql, pdo_sqlite, sodium, mbstring, curl, gd, zip.
- Native apps run on softn-runner (api/resources/softn-native/bin/) when this
  zip carries it for the server (Softn v0.0.26 on, Linux or Windows x86-64):
  no Node needed. Otherwise they need Node.js on the server (the minimum is
  recorded in api/resources/softn-native/host-protocol.json); set
  FORMLOGIC_NODE_BIN if Node is not in the web server's PATH. Either way, run
  the app's native preflight before publishing. Native app updates
  additionally need PHP sqlite3.
  Forms and named hosted actions use the bundled sandbox without Node.
- MySQL 8.
- HTTPS in production: auth uses Secure cookies, so login FAILS over plain HTTP.

Recommended layout with a private backend
-----------------------------------------
From the extracted release, choose a NEW site directory under an existing
parent. The command refuses an existing destination. For example:

  php api/bin/install-public.php /srv/formlogic --wizard

Omit --wizard for manual setup. Serve only /srv/formlogic/public, keeping
/srv/formlogic/api private. Review /srv/formlogic/apache-formlogic.conf,
copy it into a root-owned location and Include that copy in the HTTPS vhost.
It expects mod_php by default. For PHP-FPM, configure the handler as described
in api/resources/PUBLIC_FOLDER.md. Set permissions, run apachectl configtest
and reload Apache. Keep the web root and backend separate on every update.

All paths below are relative to the site directory (/srv/formlogic).
The optional wizard is public/install.php. The public layout ignores
.htaccess, so set INSTALL_TOKEN temporarily in the vhost and reload Apache.
For the older flat layout only, the site directory is the document root.

Browser install
---------------
1. For the public layout, run the preparation command above with --wizard.
   For the legacy flat layout only, copy the original ZIP contents, including
   .htaccess, to the document root.
2. Open the wizard in a browser and follow it. Whoever finishes it owns the
   site, so a first install is open in one of two ways only:
   - On the server itself, at the machine's own address:
     http://localhost/install.php (or 127.0.0.1). A request that asks for
     the site's own name, or reaches it through a proxy or tunnel on the
     same machine (nginx, cloudflared, ngrok), counts as remote.
   - Over the network (a remote server, or one behind such a proxy): add
     this line to the vhost (flat layout can use .htaccess), with a long random
     secret of your own in place of the last word,
       SetEnv INSTALL_TOKEN replace-this-with-a-long-random-secret
     and open https://your-domain/install.php?token=<that secret>. Remove
     the line again when you are done.
   If the database step fails (a mistyped password, say) nothing is written:
   correct it on the same page and run it again.
3. The wizard automates the whole setup: it checks the PHP version and
   extensions, checks + fixes file permissions where it can (api/storage/*,
   api/logs — printing the exact chown/chmod commands for anything it
   can't), verifies the sandbox binary is executable on Linux
   (restoring the execute bit that zip extraction drops), tests your MySQL
   connection, writes api/.env with generated secrets, creates the database
   + schema, verifies api/.env is not web-readable, and finishes with
   copy-paste cron lines for the maintenance jobs.
4. DELETE install.php from the web root and remove the SetEnv line and
   temporary wizard handler. Test and reload the vhost after editing it.

Manual install (no wizard)
--------------------------
1. Prepare the public layout without --wizard. On legacy flat sites only,
   copy the ZIP contents to the document root and remove install.php.
2. Create the backend config: copy api/.env.example to api/.env, then set
     APP_ENV=production and APP_DEBUG=false          — the example is for development: it shows
                                                       errors to visitors and trusts any domain claim
     APP_URL                                         — this site's public address, such as
                                                       https://forms.example.com. Reset links and
                                                       connected domains' sign-ins go there
     DB_HOST, DB_DATABASE, DB_USERNAME, DB_PASSWORD  — your MySQL details
     JWT_SECRET                                      — a long random string
     DATA_ENCRYPTION_KEY                             — encrypts stored secrets and app records
   Generate a strong value for the last two with:
     php -r "echo bin2hex(random_bytes(32));"
   Keep a copy of DATA_ENCRYPTION_KEY away from this server. Without it, what it
   encrypted can never be read.
   The .env.example file documents every other (optional) setting.
3. Create the MySQL database named in api/.env (an empty database is fine —
   the schema is created automatically on first run).
4. Make api/storage/ and api/logs/ writable by the web server user
   (e.g. on Linux: chown -R www-data:www-data api/storage api/logs).
5. On Linux, make sure the sandbox binary is executable (zip
   extraction often drops the execute bit):
     chmod +x api/bin/runtime/formlogic-runtime-linux-x86_64
6. Visit the site in a browser — the backend creates/updates its schema on the
   first request. (Or, from a shell on the server: php api/bin/upgrade.php)
7. Verify: https://your-domain/api/health reports status + storage checks.
8. Create your account: the sign-up page registers the first user. You can
   start from a blank workspace or install a ready-made app from the
   marketplace (Apps -> Create app / Import).
9. Marketplace + demo (optional, recommended): the wizard publishes the
   installable marketplace catalogue with a bounded setup request. Bulk
   demo accounts and sample records run separately to avoid hosting and
   proxy timeouts. From a shell, complete the optional demo setup with:
     cd api && php bin/provision-demo.php
   For the catalogue only, add --catalog-only. Both modes are safe to re-run;
   packs belonging to another publisher are preserved. If setup stops,
   use the error reference shown in the wizard to check the hosting PHP
   error log or api/logs/installer.log. Preserve .env and storage on retry.
10. Free sign-ups: the wizard's "Free public beta" option writes
   BETA_MODE=true (sign-ups open, 90 days of Cloud per account, billing
   off). To change it later, edit BETA_MODE in api/.env.

Scheduled tasks (optional but recommended)
------------------------------------------
Replace <site> with the full site directory, such as /srv/formlogic.
The wizard prints these ready-to-paste; the crontab lines are (use the full
path to your PHP 8.2+ CLI binary if plain "php" isn't on cron's PATH). Add them
to the crontab of the web server user: a job whose log it can't open never starts.
  # webhook retry delivery (lock-guarded; or run --loop as a service that restarts it)
  * * * * *  php <site>/api/bin/webhook-worker.php >> <site>/api/logs/formlogic-webhooks.log 2>&1
  # retry record events after an interrupted delivery
  * * * * *  php <site>/api/bin/native-record-dispatch.php >> <site>/api/logs/formlogic-native-records.log 2>&1
  # apps' AI requests: sends them and delivers the results (each run works for about a minute)
  * * * * *  php <site>/api/bin/app-ai-worker.php >> <site>/api/logs/formlogic-app-ai.log 2>&1
  # every 5 min: revert flow runs stuck 'running' >10min (crashed claimant) to 'error'
  0-59/5 * * * * php <site>/api/bin/flow-runs-reclaim.php >> <site>/api/logs/formlogic-flow-runs-reclaim.log 2>&1
  # every 5 min: finish flow outcome events a crash left pending
  0-59/5 * * * * php <site>/api/bin/flow-outcome-dispatch.php >> <site>/api/logs/formlogic-flow-outcomes.log 2>&1
  # hourly: remove expired flow artifacts
  11 * * * * php <site>/api/bin/artifact-sweep.php >> <site>/api/logs/formlogic-artifacts.log 2>&1
  # nightly: account and site backups, recycle-bin purge, upload cleanup, record retention, webhook log prune
  15 2 * * * php <site>/api/bin/backup-accounts.php >> <site>/api/logs/formlogic-backup.log 2>&1
  # nightly offline-sync ledger prune (rows older than 30 days)
  17 3 * * * php <site>/api/bin/idempotency-cleanup.php >> <site>/api/logs/formlogic-idempotency.log 2>&1
  # nightly desktop-command relay prune (rows older than 7 days; also expires crashed/claimed rows)
  23 3 * * * php <site>/api/bin/desktop-commands-cleanup.php >> <site>/api/logs/formlogic-desktop-commands.log 2>&1
  # nightly: clear respondent addresses on private forms after 30 days
  41 3 * * * php <site>/api/bin/privacy-sweep.php >> <site>/api/logs/formlogic-privacy-sweep.log 2>&1
  # weekly read-only MySQL<->SQLite drift report (--fix applies safe repairs)
  0 4 * * 1  php <site>/api/bin/reconcile.php >> <site>/api/logs/formlogic-reconcile.log 2>&1

Troubleshooting
---------------
- API routing fails. Check mod_rewrite, the PHP handler and the Apache
  error log. For public/ verify the vhost Include and exact AliasMatch.
  Only the flat layout needs AllowOverride All and the shipped .htaccess.
- "Database connection failed": check the DB_* values in api/.env, that the
  MySQL server is reachable from the web server, and that the database in
  DB_DATABASE actually exists.
- Login does nothing / you are logged straight out: you are on plain HTTP.
  Auth cookies are Secure-only — serve the site over HTTPS.
- Uploads or app installs fail: api/storage/ is not writable by the web
  server user (see manual step 4 — the wizard reports the exact commands).
- Form logic / scripts do nothing on Linux: the sandbox binary lost its execute
  bit (see manual step 5 — the wizard fixes this automatically).
- Blank white page: the zip contents were uploaded into a subfolder. The
  app expects to live at the domain root (index.html next to .htaccess).
- The wizard refuses the database host: write a host name or an IP address,
  optionally followed by :port (an IPv6 address goes in brackets when a port
  follows, e.g. [2001:db8::5]:3306). A port written there is the one used.
- An invitation is refused with "as many invitation emails as it can": the
  inviting account (50 an hour, 200 a day) or the address (5 a day) has had
  its share. New-response notifications have limits of their own (200 an
  hour and 1000 a day per form owner, 100 a day to one address other than
  the owner's). Each mail not sent is logged in api/logs.

Notes
-----
- Never expose api/.env, api/storage/ or api/logs/ over HTTP. The shipped
  .htaccess already denies them on Apache; on any other web server replicate
  those rules (see the comments inside .htaccess). The wizard self-tests
  api/.env exposure after installing where it can: it asks this web server
  itself (the address and port it reports), never the host a request names.
- Always delete install.php when you are done (it also disables itself once
  installed, and a first install only ever runs on the server's own
  localhost address or with the INSTALL_TOKEN you set).
- Upgrading later? See UPGRADE.txt in the release zip.
`;
}

function upgradeTxt(version) {
  return `FormLogic ${version} — upgrading an existing install
==================================================

Full guide: docs/UPGRADING.md in the source repository.

If the document root is public/, NEVER extract the ZIP there. Admin Updates
uses the same original ZIP for both layouts. The private backend stays in
api/ beside public/. Run CLI commands from their parent. For a first upgrade
from an older updater, a manual deployment or a move from a flat web root,
follow api/resources/PUBLIC_FOLDER.md. Keep the existing vhost routing and
review any rule changes before updating the root-owned include.

EASIEST — the ADMIN PANEL (no shell access needed): sign in as a platform
administrator, open Admin → Updates, choose Check for updates, then Download
and verify, then Install. It checks the release against GitHub and its
manifest.json, closes the site for maintenance, exports the database and
snapshots the current code automatically, applies the new files (never
touching api/.env or api/storage/), and reopens — with one-click code rollback
from the backup if anything looks wrong. Uploading this zip there instead works
only if the zip is signed for your server; see docs/UPGRADING.md.

If an upgrade is killed part way and the admin panel can't run, put the code
back from a shell, as the web server's user, with:
  php api/bin/upgrade.php --rollback=<id>
where <id> is the newest folder in api/storage/backups that has a
backup-info.json. One without it was never finished, and the site's files
hadn't been touched yet.

Manual path for legacy flat sites only:

1. Back up your database AND your api/.env file.
2. Replace ALL files in the web root with the contents of this zip,
   EXCEPT:
     - api/.env       (your configuration/secrets)
     - api/storage/   (your response databases, uploads, and packs)
   Keeping the existing api/logs/ contents is optional but harmless.
3. Migrate the database — pick ONE:

   EASIEST — the wizard: open https://your-domain/install.php and choose
   "Upgrade existing installation". It runs the same guarded, idempotent
   schema migrations the CLI runs, verifies the core tables, stamps the
   version, re-checks file permissions + the sandbox execute bit, and reminds
   you of the cron lines. Once installed the wizard locks itself — allow
   this one run by adding this line at the TOP of the web-root .htaccess:
     SetEnv INSTALL_ENABLE 1
   (remove it again — and delete install.php — right after). While that
   line is there, a visitor can inspect and upgrade and nothing else:
   settings are changed by editing api/.env, or by running the wizard on
   the server itself (http://localhost/install.php) with an INSTALL_TOKEN
   set and given as ?token=. A wizard run that replaces
   api/.env keeps the old file beside it as api/.env.backup-<time>.

   CLI (recommended for big installs, runs before traffic hits the code):
     php api/bin/upgrade.php --app-version=${version}
   (Without the flag, upgrade.php reads the version to stamp from the
   api/VERSION file shipped in this zip.)

   Or do nothing — pending schema migrations run automatically on the
   first request that hits the new code.

4. Verify: https://your-domain/api/health reports ok and the app loads.
   (From a shell: php api/bin/upgrade.php --check is a read-only report.)
5. Delete install.php from the web root (this zip ships a fresh copy) and
   remove any SetEnv INSTALL_ENABLE line you added.

If anything fails, restore the step-1 backup and retry.
`;
}

// --- steps --------------------------------------------------------------------
let releaseSigner;
try { releaseSigner = loadReleaseSigner(process.env, cli); }
catch (error) { fail(error.message); }
// Keep signing credentials out of npm/composer and other child processes.
delete process.env.FORMLOGIC_RELEASE_SIGNING_KEY;
delete process.env.FORMLOGIC_RELEASE_SIGNING_KEY_PEM;
// The browser engine is generated (the installed Softn release's zipp/ tree),
// not reviewed in git, so its identity is re-derived and cross-checked here.
const zippDir = path.join(uiDir, 'vendor/zipp-wasm');
const installedRelease = path.join(repoRoot, '.runtime-source/softn-release/current.json');
if (!existsSync(path.join(zippDir, 'SOURCE.json'))) fail('formlogic/ui/vendor/zipp-wasm is not installed (it is generated): run node scripts/fetch-softn-release.mjs first');
const zippSource = JSON.parse(readFileSync(path.join(zippDir, 'SOURCE.json'), 'utf8'));
const softnRelease = existsSync(installedRelease) ? JSON.parse(readFileSync(installedRelease, 'utf8')) : null;
try { await checkZippTree(zippDir, softnRelease ? softnRelease.zipp : zippSource); }
catch (error) { fail(`formlogic/ui/vendor/zipp-wasm is not the ZIPP release ${softnRelease ? `Softn ${softnRelease.tag} installed` : 'its SOURCE.json records'}: ${error.message} Run node scripts/fetch-softn-release.mjs.`); }
const expectedRuntime = runtimeIdentity(zippSource);
// The web variant (the release's zipp-web/ tree, served as zipp-web), when the installed release
// ships one: generated too, held to the same record, and then required in the build — exactly
// once, as the second hashed app asset — by checkDistEngines below. Without one, no tree may be
// there: the build globs it, and would embed an engine the release never described.
const zippWebDir = path.join(uiDir, 'vendor/zipp-wasm-web');
const webVariant = zippSource.variants?.web ?? null;
if (webVariant) {
  try { await checkZippVariantTree(zippWebDir, webVariant, softnRelease ? softnRelease.zipp : zippSource, { releaseSums: readFileSync(path.join(zippDir, 'RELEASE-SHA256SUMS')) }); }
  catch (error) { fail(`formlogic/ui/vendor/zipp-wasm-web is not the ZIPP web variant ${softnRelease ? `Softn ${softnRelease.tag} installed` : 'SOURCE.json records'}: ${error.message} Run node scripts/fetch-softn-release.mjs.`); }
} else if (existsSync(zippWebDir)) {
  fail('formlogic/ui/vendor/zipp-wasm-web is present but the installed release records no web variant; the UI build would embed a stale engine. Run node scripts/fetch-softn-release.mjs.');
}
// The site's ZIPP (site-zipp.mjs): what the page and its form-logic worker run, the /zipp/ folder
// publishes, the server sandbox is built from and the zip's engine notices describe. The Softn
// release's, unless zipp-release.json pins another, which the Softn runtime and editors then run.
let siteZipp;
try { siteZipp = await checkSiteZipp({ root: repoRoot }); }
catch (error) { fail(error.message); }
const siteSource = siteZipp.site;
const siteDir = path.join(uiDir, 'vendor/zipp');
if (siteZipp.differs) info(`the site runs ZIPP ${siteSource.release} (${siteSource.sha256.slice(0, 12)}), its own; Softn ${softnRelease?.tag ?? ''} ships ZIPP ${zippSource.release}`);
// The server sandbox is generated too: both launchers must be the ones its
// SOURCE.json records, embedding one guest built from the ZIPP release the
// installed Softn release names; a release takes only what one CI run built.
let sandbox;
try { sandbox = await checkSandbox(repoRoot, { require: ['linux', 'windows'], ci: cli.release }); }
catch (error) { fail(`${error.message}\nBuild it with scripts/build-runtime.sh all (Windows builds both launchers), or install a CI run's sandbox artifacts.`); }
const version = resolveVersion();
const outDir = path.resolve(repoRoot, cli.out || 'dist-package');
const staging = path.join(outDir, 'staging');
const zipPath = path.join(outDir, `formlogic-${version}.zip`);

console.log(`FormLogic distributable packager`);
console.log(`  version : ${version}`);
console.log(`  output  : ${zipPath}`);

// [1] Build the UI ------------------------------------------------------------
if (cli.skipUiBuild) {
  step('UI build skipped (--skip-ui-build) — reusing formlogic/ui/dist');
  if (!existsSync(path.join(distDir, 'index.html'))) {
    fail('formlogic/ui/dist/index.html not found — run without --skip-ui-build first');
  }
} else {
  step('Building the UI (formlogic/ui)');
  if (!cli.noInstall) {
    run('npm', ['ci'], { cwd: uiDir });
  } else {
    info('npm ci skipped (--no-install) — reusing existing node_modules');
  }
  // VITE_API_URL=/api pins the single-domain same-origin API base even if a local
  // ui/.env says otherwise (real process env beats .env files in Vite).
  // VITE_FORMLOGIC_VERSION is what a page compares with the release the server says it runs
  // (ui/src/lib/newRelease.ts), so it is the very value written to VERSION below.
  run('npm', ['run', 'build'], { cwd: uiDir, env: { VITE_API_URL: '/api', VITE_FORMLOGIC_VERSION: version } });
}
// The root .htaccess ships from ui/public/ via the Vite build — it IS the
// single-domain routing + hardening, so its absence is a hard error.
for (const f of ['index.html', '.htaccess', 'assets', 'bot/LICENSE', 'bot/NOTICE', 'bot/THIRD-PARTY-NOTICES.md']) {
  if (!existsSync(path.join(distDir, f))) fail(`UI build incomplete: formlogic/ui/dist/${f} is missing`);
}
await prepareBotRelease(path.join(distDir, 'bot'), { check: true });

// Verify the site's own engines and the separately versioned hosted container
// modules against their respective releases, including their locations in dist.
try {
  const hostedFiles = softnRelease
    ? softnRelease.generation?.inventory?.['hosted-runtime'] ?? {}
    : JSON.parse(readFileSync(path.join(uiDir, 'public/hosted-runtime/runtime-manifest.json'), 'utf8')).files;
  const containerEngines = verifiedContainerEngines(hostedFiles, zippSource, readFileSync(path.join(zippDir, 'RELEASE-SHA256SUMS')), 'hosted-runtime/');
  const engines = await checkDistEngines(distDir, siteSource, { web: siteSource.variants?.web ?? null, containerEngines });
  info(`Verified ${engines.length} ZIPP engine assets in formlogic/ui/dist, including ${containerEngines.size} hosted container modules.`);
} catch (error) { fail(error.message); }

// The site's ZIPP folder (publish-zipp.mjs): a runtime or an editor built with another ZIPP than
// this one loads its glue and torch package there. A build from before it has none.
{
  const folder = path.join(distDir, 'zipp', String(siteSource.sha256).slice(0, 12));
  for (const file of ['zipp_wasm.js', 'SOURCE.json', ...(siteSource.packages?.torch ? ['zipp_torch.wasm'] : [])]) {
    if (!existsSync(path.join(folder, file))) fail(`UI build incomplete: formlogic/ui/dist/zipp/${path.basename(folder)}/${file} is missing; rebuild the UI (npm run build publishes it)`);
  }
  if ((await import('node:crypto')).createHash('sha256').update(readFileSync(path.join(folder, 'zipp_wasm.js'))).digest('hex') !== siteSource.glueSha256) fail(`formlogic/ui/dist/zipp/${path.basename(folder)}/zipp_wasm.js is not the glue the site's ZIPP records; rebuild the UI`);
}
// Even --skip-ui-build must supply a complete, matching hosted runtime.
await checkReleaseRuntime(path.join(distDir, 'hosted-runtime'), expectedRuntime);
await checkAppEditors(path.join(distDir, 'app-editors'), expectedRuntime);
await checkNativeRuntime(path.join(backendDir, 'resources/softn-native'), expectedRuntime);
// The torch package (ZIPP v0.0.21+, zipp.packages.torch), when the installed release records one:
// every torch module the build carries is the recorded one, and the hosted runtime and both
// editors each have theirs beside the core chunk they fetch it from. Without a record, none.
try {
  const torch = zippSource.packages?.torch ?? null;
  const torchCopies = [
    ...await checkTorchCopies(path.join(distDir, 'hosted-runtime'), torch, ['assets/core-runtime/zipp_torch.wasm']),
    ...await checkTorchCopies(path.join(distDir, 'app-editors'), torch, ['builder/assets/core-runtime/zipp_torch.wasm', 'studio/assets/core-runtime/zipp_torch.wasm']),
  ];
  if (torchCopies.length) info(`${torchCopies.length} ZIPP torch package copies in formlogic/ui/dist, all ${zippSource.packages.torch.sha256.slice(0, 12)}`);
} catch (error) { fail(`formlogic/ui/dist: ${error.message}`); }

// [2] Stage the UI at the zip root ---------------------------------------------
step('Staging the built UI at the zip root');
rmSync(staging, { recursive: true, force: true });
mkdirSync(staging, { recursive: true });
const distApi = path.join(distDir, 'api');
const distExtensions = path.join(distDir, 'extensions');
cpSync(distDir, staging, {
  recursive: true,
  // NEVER descend into dist/api (dev junction) or dist/extensions (proprietary runtime
  // packs installed locally — public FormLogic zips stay 100% Apache-2.0 core-only).
  filter: (src) => {
    const abs = path.resolve(src);
    return abs !== path.resolve(distApi) && abs !== path.resolve(distExtensions);
  },
});
info(`copied ui/dist -> staging/ (excluding dist/api and dist/extensions)`);

// [3] Stage the production-filtered backend under api/ --------------------------
step('Staging the backend under api/ (production filter)');
const apiDst = path.join(staging, 'api');
mkdirSync(apiDst, { recursive: true });
for (const dir of BACKEND_COPY_DIRS) {
  const src = path.join(backendDir, dir);
  if (!existsSync(src)) fail(`backend directory missing: formlogic/backend/${dir}`);
  cpSync(src, path.join(apiDst, dir), {
    recursive: true,
    // Defence in depth inside allowlisted dirs: never ship a stray .env/.env.* (except
    // .env.example) or *.log file no matter where it sits.
    filter: (s) => {
      const base = path.basename(s);
      if (base === '.env' || (base.startsWith('.env.') && base !== '.env.example')) return false;
      if (base.endsWith('.log')) return false;
      return true;
    },
  });
  info(`copied backend/${dir}`);
}
for (const file of BACKEND_COPY_FILES) {
  const src = path.join(backendDir, file);
  if (!existsSync(src)) fail(`backend file missing: formlogic/backend/${file}`);
  copyFileSync(src, path.join(apiDst, file));
  info(`copied backend/${file}`);
}
for (const dir of BACKEND_SKELETON_DIRS) {
  const abs = path.join(apiDst, dir);
  mkdirSync(abs, { recursive: true });
  // Placeholder so every zip backend (Compress-Archive drops empty dirs) preserves the
  // skeleton; harmless at runtime and unreachable over HTTP (the /api funnel 404s it).
  writeFileSync(path.join(abs, '.gitkeep'), '');
  info(`created empty ${path.join('api', dir)}/`);
}
// storage/.htaccess, logs/.htaccess, and upload-directory .htaccess files deny direct HTTP access
// and disable PHP execution: the defense-in-depth layer that holds if the web-root .htaccess is altered.
for (const rel of [
  'storage/.htaccess',
  'logs/.htaccess',
  'storage/uploads/.htaccess',
  'storage/native-app-uploads/.htaccess',
]) {
  const src = path.join(backendDir, rel);
  if (!existsSync(src)) fail(`required backend hardening file missing: formlogic/backend/${rel}`);
  copyFileSync(src, path.join(apiDst, rel));
  info(`copied backend/${rel}`);
}

// [4] Fresh production vendor/ -------------------------------------------------
step('Installing production composer dependencies into staging (never touches the dev vendor/)');
run('composer', ['install', '--no-dev', '--optimize-autoloader', '--no-interaction', '--no-progress'], {
  cwd: apiDst,
});
if (!existsSync(path.join(apiDst, 'vendor', 'autoload.php'))) {
  fail('composer install did not produce api/vendor/autoload.php');
}
if (existsSync(path.join(apiDst, 'vendor', 'phpunit'))) {
  fail('dev dependencies leaked into the staged vendor/ (vendor/phpunit exists) — expected --no-dev');
}

// [5] Install/upgrade wizard at the zip root -------------------------------------
step('Staging the install wizard (install.php) at the zip root');
const installerSrc = path.join(repoRoot, 'formlogic', 'install.php');
if (!existsSync(installerSrc)) fail('formlogic/install.php not found');
copyFileSync(installerSrc, path.join(staging, 'install.php'));
copyFileSync(path.join(repoRoot, 'docs/PUBLIC_FOLDER.md'), path.join(apiDst, 'resources/PUBLIC_FOLDER.md'));
info('staged browser wizard and public folder deployment guide');

// [6] VERSION + INSTALL.txt + UPGRADE.txt ---------------------------------------
step('Writing VERSION, INSTALL.txt, UPGRADE.txt, zipp-licenses.txt, engine-identity.json');
writeFileSync(path.join(staging, 'VERSION'), `${version}\n`);
// api/VERSION is what api/bin/upgrade.php falls back to for --app-version stamping.
writeFileSync(path.join(apiDst, 'VERSION'), `${version}\n`);
writeFileSync(path.join(staging, 'INSTALL.txt'), installTxt(version));
writeFileSync(path.join(staging, 'UPGRADE.txt'), upgradeTxt(version));
// The bundled engine's notices (Softn's curated third-party notices — Unicode
// since ZIPP v0.0.21, which has no RustPython code — then ZIPP's own licence),
// from the installed release rather than a committed copy.
// The browser engine is the site's ZIPP; an app backend's is the Softn release's own, whose notices
// the native runtime carries (ZIPP-THIRD-PARTY-LICENSES.txt).
try { writeFileSync(path.join(staging, 'zipp-licenses.txt'), await zippLicensesText(siteDir, siteSource)); }
catch (error) { fail(error.message); }
// Which engine this zip carries (the site's ZIPP), and which Softn release it came from, with that
// release's own ZIPP where the site runs another.
writeFileSync(path.join(staging, 'engine-identity.json'), JSON.stringify({ ...engineIdentity(siteSource, withSiteZipp(softnRelease, repoRoot), sandbox), ...(siteZipp.differs ? { softnZipp: { release: zippSource.release, sha256: zippSource.sha256 } } : {}) }, null, 2) + '\n');

// [7] Sanity checks on the staged tree ------------------------------------------
step('Verifying the staged tree');
const mustExist = [
  'api/bin/install-public.php',
  'api/src/Support/DeploymentLayout.php',
  'api/resources/apache-public.conf',
  'api/resources/PUBLIC_FOLDER.md',
  'app-editors/builder/index.html',
  'app-editors/studio/index.html',
  'app-editors/manifest.json',
  'hosted-runtime/index.html',
  'hosted-runtime/runtime-manifest.json',
  'index.html',
  '.htaccess',
  'install.php',
  'api/public/index.php',
  'api/public/.htaccess',
  'api/vendor/autoload.php',
  'api/bin/provision-demo.php',
  'api/.env.example',
  'api/config/settings.php',
  'api/database/schema.sql',
  'api/bin/runtime/formlogic-runtime-linux-x86_64',
  'api/bin/runtime/formlogic-runtime-windows-x86_64.exe',
  'api/bin/runtime/SOURCE.json',
  'api/resources/softn-native/runner.mjs',
  'api/resources/softn-native/host-protocol.json',
  'api/resources/softn-native/record-events.mjs',
  'api/resources/softn-native/wasm/zipp_wasm_bg.wasm',
  'api/resources/formlogic-prelude.js',
  // The script every page of a hosted JavaScript app starts with (SiteAppController): without it no such app opens.
  'api/resources/site-boot.js',
  // What runs an app shipped as TypeScript in the marketplace preview; written by the UI build above.
  'api/resources/source-app-preview.js',
  // What the MCP and chat tools tell an AI about SoftN apps (SoftnKnowledge): FormLogic's own page, SoftN's
  // guide, and the installed Softn release's reference (written by fetch-softn-release.mjs).
  'api/resources/softn-on-formlogic.md',
  'api/resources/softn-guide.json',
  'api/resources/softn-knowledge.json',
  'VERSION',
  'api/VERSION',
  'INSTALL.txt',
  'UPGRADE.txt',
  'zipp-licenses.txt',
  'engine-identity.json',
  ...BACKEND_SKELETON_DIRS.map((d) => path.join('api', d)),
  'api/storage/.htaccess',
  'api/logs/.htaccess',
  'api/storage/uploads/.htaccess',
  'api/storage/native-app-uploads/.htaccess',
];
const mustNotExist = ['extensions', 'api/.env', 'api/tests', 'api/scripts', 'api/phpunit.xml', 'api/.phpunit.cache'];
for (const p of mustExist) {
  if (!existsSync(path.join(staging, p))) fail(`staged tree is missing: ${p}`);
}
for (const p of mustNotExist) {
  if (existsSync(path.join(staging, p))) fail(`staged tree must NOT contain: ${p}`);
}
info(`all ${mustExist.length} required paths present; ${mustNotExist.length} excluded paths confirmed absent`);

await checkReleaseRuntime(path.join(staging, 'hosted-runtime'), expectedRuntime);
await checkAppEditors(path.join(staging, 'app-editors'), expectedRuntime);
await checkNativeRuntime(path.join(staging, 'api/resources/softn-native'), expectedRuntime);

// [7.5] Integrity manifest --------------------------------------------------------
// manifest.json makes the zip importable through the ADMIN PANEL's upgrade wizard:
// it verifies every file's sha256 after staging and shows the version before apply.
// protectedPaths documents what an in-place upgrade must never overwrite.
step('Writing manifest.json (admin-panel upgrade import)');
{
  const { createHash } = await import('node:crypto');
  const files = {};
  const walk = (dir, rel = '') => {
    for (const entry of readdirSync(dir, { withFileTypes: true })) {
      const abs = path.join(dir, entry.name);
      const r = rel ? `${rel}/${entry.name}` : entry.name;
      if (entry.isDirectory()) walk(abs, r);
      else files[r] = createHash('sha256').update(readFileSync(abs)).digest('hex');
    }
  };
  walk(staging);
  const manifest = {
    name: 'formlogic',
    version,
    layout: 'single-domain-v1',
    builtAt: new Date().toISOString(),
    fileCount: Object.keys(files).length,
    protectedPaths: ['api/.env', 'api/storage/', 'api/logs/', 'extensions/'],
    files,
  };
  writeFileSync(path.join(staging, 'manifest.json'), JSON.stringify(manifest, null, 2));
  info(`manifest.json covers ${manifest.fileCount} files`);
}
// Prevent a new category of build output from being silently omitted on split sites.
run('php', ['api/bin/install-public.php', '--check'], { cwd: staging });

// [7.6] Release signature (review FL-006) -----------------------------------------
// manifest.sig.json = Ed25519 over the EXACT manifest.json bytes. Servers pin the
// release public key (UPGRADE_RELEASE_PUBKEY) for offline uploads. Official online
// updates verify the GitHub release asset digest instead. Optional key: FORMLOGIC_RELEASE_SIGNING_KEY = path to a PKCS8 PEM
// Ed25519 private key (generate one with scripts/generate-release-key.mjs).
step('Signing manifest.json (release envelope)');
if (releaseSigner) {
  const bytes = readFileSync(path.join(staging, 'manifest.json'));
  const envelope = signReleaseManifest(bytes, releaseSigner);
  writeFileSync(path.join(staging, 'manifest.sig.json'), JSON.stringify(envelope, null, 2));
  info(`manifest signed and verified (keyId ${envelope.keyId})`);
} else {
  info('No optional signature: publish this ZIP as an official GitHub release for verified online updates. Offline uploads require a signature.');
}

// [8] Zip ------------------------------------------------------------------------
step('Creating the zip');
rmSync(zipPath, { force: true });
if (commandExists('zip', ['-v'])) {
  // Preferred: Info-ZIP (Linux/macOS/CI; preserves the empty-dir skeleton natively too).
  run('zip', ['-r', '-q', zipPath, '.'], { cwd: staging });
} else if (isWindows) {
  info('system "zip" not found — falling back to .NET System.IO.Compression.ZipFile (POSIX / paths, dotfiles & literal paths)');
  // PowerShell 5.1 (.NET Framework 4.x) defaults ZipFileUseBackslash to true, which writes
  // backslash ZIP entry names (`api\public\index.php`) that break Linux unzip and UpgradeService::locateName().
  const psCmd = `$ErrorActionPreference='Stop'; Add-Type -AssemblyName System.IO.Compression.FileSystem; [System.AppContext]::SetSwitch('Switch.System.IO.Compression.ZipFile.UseBackslash', $false); [System.IO.Compression.ZipFile]::CreateFromDirectory($env:FL_STAGING, $env:FL_ZIP_PATH, [System.IO.Compression.CompressionLevel]::Optimal, $false)`;
  const res = spawnSync('powershell.exe', ['-NoProfile', '-NonInteractive', '-Command', psCmd], {
    stdio: 'inherit',
    env: { ...process.env, FL_STAGING: staging, FL_ZIP_PATH: zipPath },
  });
  if (res.error || res.status !== 0) fail('ZipFile::CreateFromDirectory failed');
} else {
  fail('no zip tool available: install Info-ZIP ("zip") — e.g. apt-get install zip / apk add zip');
}
if (!existsSync(zipPath)) fail(`zip was not created at ${zipPath}`);
const sizeMb = (statSync(zipPath).size / (1024 * 1024)).toFixed(1);

// [9] Report + cleanup --------------------------------------------------------------
step('Package contents (top 2 levels of the zip root)');
function listTree(dir, depth, prefix = '  ') {
  for (const entry of readdirSync(dir, { withFileTypes: true }).sort((a, b) => a.name.localeCompare(b.name))) {
    console.log(`${prefix}${entry.name}${entry.isDirectory() ? '/' : ''}`);
    if (entry.isDirectory() && depth > 1) listTree(path.join(dir, entry.name), depth - 1, prefix + '  ');
  }
}
listTree(staging, 2);

if (cli.keepStaging) {
  info(`staging kept at ${staging} (--keep-staging)`);
} else {
  rmSync(staging, { recursive: true, force: true });
}

console.log(`\nDone: ${zipPath} (${sizeMb} MB, version ${version})`);
