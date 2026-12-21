# Marketplace sandbox verification

All evidence below uses temporary local storage, fixture identities and synthetic data. No publication, live customer calls, billing changes or edits to app archives are part of these checks.

## 7–8 · Regional defaults and seeding

Previously setup always sent USD and UTC and ignored some setup or sample failures. The real NSW quarry reconciliation now shows AUD. Both screenshots show the real React frame and SoftN guest using a fixture listing, [desktop](evidence/quarry-1440.png) and [mobile](evidence/quarry-390.png).

- `MarketplaceDemoPlan`, `MarketplaceDemoFailure`, `MarketplaceSandboxService` and `SoftnPackCatalog` in `formlogic/backend/src/Services` validate a preview plan. The following optional object belongs in an approved pack's `pack.json`. Billing `currency` stays separate.

```json
{
  "demo": {
    "defaults": {
      "currency": "AUD",
      "locale": "en-AU",
      "timezone": "Australia/Sydney",
      "units": "t",
      "dateFormat": "DD/MM/YYYY"
    },
    "seed": "required",
    "expectedRows": { "dockets": 5 }
  }
}
```

Each setting comes from explicit pack demo defaults, then the reviewed quarry preset for FL-112, then the deployment's optional `MARKETPLACE_DEMO_DEFAULTS` JSON object with the same five keys. Legacy fallback sends USD and UTC, leaving other settings to the app. A changed plan gets a new private template key. No installed app, historical amount or previous template is rewritten.

- `required` checks a supported setup and sample response, then reads minimum row counts from real tables in a read-only SQLite snapshot and again in the visitor copy. Reviewed minima cover FL-111, FL-112, FL-113, FL-115, FL-116 and FL-117. `empty` skips setup intentionally. Undeclared custom apps remain `optional`. A missing optional route can be unsupported. Fallback to another sample route requires an absent 404 or 405 response. Failures are recorded as a category and hashed template identifier only.
- Template creation uses a lock. Failed required seeding cannot become a session. Retry discards the incomplete disposable template before rebuilding. Reopening a ready template never loads samples twice. A bad plan invalidates old preview URLs and blocks provisioning.
- `tests/Unit/MarketplaceDemoPlanTest.php` covers malformed metadata and responses, missing routes, partial seeds, retry, redaction and 23/24/25 hour days in Sydney, Brisbane and New York. These day-boundary tests verify the host's configured time zone. The reviewed quarry guest stores a date and supports currency, weight unit and date format. It does not persist every host locale or timezone option.
- `tests/Qualification/QuarryDemoTest.php` exercised all six real native archives. For FL-112, four active dockets totalled 100 t and AUD 4,857.60 including GST, with a separate 10 t void. Product, truck and customer breakdowns matched. CSV amounts had two decimal places and summed to the issued total. A 1,001 kg ticket produced 4,805 cents plus 481 cents GST. Clearing one visitor's samples left another visitor unchanged. Reset restored the first visitor.
- Browser confirmation uses `tests/Qualification/quarryBrowser.php` and `formlogic/ui/scripts/qualify-quarry-browser.mjs` on loopback with a trusted compiled archive. It checks screen and print-media DOM totals in the guest at 390 and 1440 px. The guest renders grouped tables. No system print dialog or printer was opened. The iframe intentionally lacks modal permission.

## 9–12 · Recovery, expiry and tasks

- `MarketplaceController` and UI `src/lib/api.ts` return safe disabled, unavailable, capacity, setup, partial, configuration and rate-limit outcomes. The UI shows a retry delay or offline message without logging a token. `src/lib/demoSandboxSession.ts` owns recovery. A failed reset can perform one replacement. A rejected replacement clears the busy state and old frame. Bounded requests apply 60 seconds for launch, 25 for reset and 15 for a probe. A timeout leaves a retry control. Preview network failures omit the raw URL from console logging, and a migration response cannot start the host account’s long retry loop.
- A single in-flight request and tab-scoped session serve the preview and form companion. Auth generation changes discard cached and late results. Blocked storage falls back to memory. JSON and plain-text preview denials leave the authenticated host session intact. The deadline comes from `expiresAt`. The frame checks focus, visibility and page restoration, warns in the last two minutes, then requires explicit restart. A reset cannot extend a deadline locally. The sandbox has no access to a connected workspace.
- `src/components/marketplace/MarketplaceDemoFrame.tsx` and `SandboxTask.tsx` keep launch explicit and lazy. Each pilot offers a dismissible task, sample result, reset guidance and a link to installation. `MarketplaceDemoFrame.test.tsx` covers concurrent consumers, failed replacement, navigation, stale probes, auth changes and expiry. `e2e/marketplace-sandbox.spec.ts` uses delayed mock responses, keyboard control, 200% text sizing and four viewport widths. It tests UI state separately from the real-archive fixture.

## Reproduce locally

Use approved local projects, the prepared SoftN runtime, PHP, UI dependencies and local Chromium. From the checkout root, create a **new** scratch directory through the staging helper. The source projects need their local shared builder and compiler. The browser check requires the compiled guest. Run the following blocks in the same PowerShell session.

```powershell
$work = Join-Path (Get-Location) ('.git/workspace/sandbox-' + [guid]::NewGuid().ToString('N'))
python scripts/stage-mining.py --projects E:/turnkey_apps/apps --out $work
$env:FORMLOGIC_QUARRY_FIXTURE = Join-Path $work 'staged'
```

The PHP fixture also runs directly against the original approved project root for a baseline.

```powershell
Push-Location formlogic/backend
php vendor/bin/phpunit --no-progress tests/Unit/MarketplaceDemoPlanTest.php tests/Unit/MarketplaceSandboxAndPluginsTest.php
php vendor/bin/phpunit --no-progress tests/Qualification/QuarryDemoTest.php
Pop-Location
```

Run the following UI checks after a production build for the preview server.

```powershell
Push-Location formlogic/ui
node node_modules/vitest/vitest.mjs run src/components/marketplace/MarketplaceDemoFrame.test.tsx src/lib/api.sessionBoundary.test.ts
node node_modules/@playwright/test/cli.js test --config playwright.ui.config.ts marketplace-sandbox.spec.ts
node scripts/qualify-quarry-browser.mjs (Join-Path $env:FORMLOGIC_QUARRY_FIXTURE 'FL-112/pack/fl-112-quarry-weighbridge-dockets.softn')
Pop-Location
```

Local results were 36 plan tests with 128 assertions, 6 pilot tests with 74 assertions, 16 frame tests, 61 companion auth-boundary tests and 4 Chromium layout cases. The pilot fixture passed against both original 1.0.0 projects and staged 1.0.1 projects. Browser evidence above uses the locally staged 1.0.1 quarry archive with SHA-256 `03eb91968a81be46813c52bc331173b276f3daf18dd2fb094f5c11a7cb763cd9`. Validate other guest-specific locale, date grouping and physical print behaviour separately before advertising support for each pack.

## 23 · Bundled pack qualification

The repeatable test `formlogic/backend/tests/Qualification/BundledWorkspaceTest.php` uses the repository's 29 built-in projects. It checks the temporary MySQL data directory before any DDL, assigns a new synthetic owner to each pack, uses dedicated SQLite storage and exercises the real native guest. No developer .env, customer credentials, hosted trial or external service is needed.

1. Import a bundle. Bootstrap its guest session, run setup and load sample data. Verify each linked form's owner-resolved binding, target app, primary key and columns against the live native schema.
2. Read an actual sample record, update a descriptive field through the linked form bridge and reject a stale second edit. Open a fresh native service and guest session, locate the same row and verify the edit in a CSV export. The report names the table and field. The test is a persisted-record workflow. It does not exercise every industry's domain rules.
3. Install a separate native app, open it, verify its independent managed database and attach forms to that specific instance. Recheck its bindings. Uninstall all three installations in reverse order and check the removed form and app counts.

From the repository root with a local MySQL 8.4 distribution, PHP, PHP dependencies and the prepared SoftN runtime available, run the following command. Point `MYSQL_HOME` at the distribution if needed. On Windows debug tracing of the deliberate stale-write exception retained SQLite handles during cleanup in early runs. The isolated launcher below disables Xdebug for its child process and restores the caller's setting.

```powershell
$oldDebug = $env:XDEBUG_MODE
try {
    $env:XDEBUG_MODE = 'off'
    python scripts/test-workspace.py --projects formlogic/backend/resources/softn-packs tests/Qualification/BundledWorkspaceTest.php
} finally {
    $env:XDEBUG_MODE = $oldDebug
}
```

The three final batches passed on MySQL 8.4.7 with 812, 818 and 664 assertions respectively. All 29 bundled apps passed. The fixture verified 184 linked forms in each of the two modes that include forms, read back an edited record and checked the CSV in each bundle, then removed 87 installations. A final digest check matched all 29 archives, install definitions and fixture revisions to the checkout.

To rerun a batch, set `BUNDLED_SHARD` in the process to `0`, `1` or `2`. Batches follow stable folder order in groups of ten. Each row in [bundled.json](bundled.json) records the fixture digest, source digests, version, modes completed, outcome, MySQL version, schema stamp, time and duration. Shards update only their own rows. Check all hashes again before reusing a partial report.
