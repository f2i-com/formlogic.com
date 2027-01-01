# Catalogue workflow checks

These checks launch the actual marketplace sandbox and run one core scenario in each of the 281 apps. They operate on fresh local sample records. They never dial a phone or exercise a real payment, Mail, SMS or calendar provider.

The scenarios press the buttons of the app versions from before the redesign of January 2027. They do not fit the 252 redesigned apps (the ones listed in `formlogic/backend/resources/catalogue-designs.json`). Run them against the older versions, or against the 29 apps that come with FormLogic.

## Preparation

Install the normal backend and UI dependencies and the Chromium browser for the UI's Playwright version. Use the release UI built with `VITE_API_URL=/api`, the prepared native runtime and a local installation of MySQL 8.4. Use the exact matching trusted application sources. The runner executes their `tests/browser-flow.mjs` code in Node.

The three fixes to the external SoftN apps are staged as new versions. FL-052 waits for the selected request's detail and shortlist before opening a committee decision or action. FL-096 waits until both revisions belong to the selected label before comparing them. FL-195 opens its sample schedule when the guest viewer supplies its preview marker. Installed apps still open on their live schedule. The script checks the published source archive against the reviewed schema inventory. It preserves the original packs, their databases, and all unrelated files.

From the repository root in PowerShell, set `$env:MYSQL_HOME` to the local MySQL installation directory. Use a fresh output directory for each build.

```powershell
$apps = "E:/turnkey_apps/apps"
$baseline = (Resolve-Path .git/workspace/staged).Path
$build = Join-Path ".git/workspace" ("demo-" + [guid]::NewGuid())
python scripts/demo-workflows/stage-fixes.py --projects $apps --staged $baseline --out $build
if ($LASTEXITCODE) { throw "Staging failed" }
$catalogue = Join-Path $build "catalogue"
Copy-Item -LiteralPath $baseline -Destination $catalogue -Recurse
foreach ($app in 'FL-052','FL-096','FL-195') {
    Copy-Item -Path "$build/staged/$app/pack/*" -Destination "$catalogue/$app/pack" -Force
}
node scripts/catalogue-appearance.mjs $catalogue --check
node scripts/catalogue-palettes.mjs --check
python scripts/qualify-softn.py --staged $catalogue --out "$build/validation"
```

### PHP WebAssembly runtime

Repeated inserts on new requests require the ZIPP PHP runtime fix for fresh host-provided randomness. Until the normal SoftN release contains the fix, use a private build of `crates/zipp-wasm` with feature `php` and the matching wasm-bindgen CLI. The verified development build used the patched ZIPP v0.0.50 source and wasm-bindgen 0.2.126. From that crate directory run the following commands.

```powershell
$env:RUSTFLAGS = "-C link-arg=--max-memory=1073741824 -C link-arg=-zstack-size=16777216"
cargo build --locked --release --target wasm32-unknown-unknown --features php
wasm-bindgen --target web --out-dir run-php --remove-name-section --remove-producers-section target/wasm32-unknown-unknown/release/zipp_wasm.wasm
node tests/node/check-wasm-memory.cjs run-php/zipp_wasm_bg.wasm
node tests/node/php-record-ids.mjs run-php
$engine = (Resolve-Path run-php).Path
```

The host sets `MARKETPLACE_DEMO_RUNTIME_DIR` to a separate private copy in the temporary test directory. This optional server setting accepts an absolute path to an administrator-managed SoftN runtime outside the web root. Only the marketplace sandbox uses that runtime. Leave it unset to use the packaged runtime everywhere. Use the normal signed release process for any distributable runtime.

## Running the tests

Return to the FormLogic repository root. Set `--dist` if the release build is outside `formlogic/ui/dist`. Omit `--php-engine $engine` when checking the runtime already packaged in the checkout.

```powershell
python scripts/demo-workflows/host.py --projects $apps --staged $catalogue --php-engine $engine --workers 3 all
```

Replace `all` with `1-150`, `151-250`, `bundled`, `local`, a comma-separated set of application numbers, or a list of slugs for targeted checks. The script creates its own data directory, credentials, databases and PHP workers bound only to loopback. It closes the workers and database before removing the temporary files. Use a local filesystem that supports hard links.

Reports go to `.git/workspace/workflows/<label>` or `FLOW_REPORTS`. The default label is unique. Reusing `--label` resumes an interrupted run by skipping passed cases. Always use a fresh label after changing code, assets or test inputs. Failed cases include an error, the stage, a short screen excerpt and a screenshot where available. Raw reports are for local use.

## Guest dashboard

Use `--dashboard` to follow **Try live demo**, search for each app in **Explore apps** and launch its private copy from the dashboard. This also checks the modal width, return to the catalogue and the absence of page overflow. The worker reuses only its local demo cookies. Each case has a fresh browser context and guest copy.

```powershell
python scripts/demo-workflows/host.py --projects $apps --staged $catalogue --php-engine $engine --dashboard --screenshots --workers 3 local
```

With either entry point, `--screenshots` saves three JPEGs per screen size alongside the local results. They show the initial view, a custom palette and logo, and the outcome of the workflow after restoring the design. Use a new label when switching entry points to keep both sets of results.

## What the checks cover

* Open the public listing in Chromium at 1440 × 960 and 390 × 844 with mobile touch emulation. The app and its frame must both match the browser viewport in the listing and dashboard.
* Choose a preset, set both custom colours and apply a Store icon or SVG upload. Verify the PNG reaches the app, appears in a rendered element and stays out of network submissions.
* Execute the included scenarios for the bundled apps, Dog Walking and Food Orders. Adapt the numbered apps' shipped browser tests to the demo's completed setup and sample records. The tests retain their business assertions. They include reads, saves, reports and intentional validation errors.
* Restore the original design without reloading the frame. Check the returned session, page errors, unexpected HTTP errors, horizontal overflow and rendered font families. Record potential clipping for review. Only explicit negative steps in `rules.cjs` permit a matching error response.

Screenshots of additional responsive widths, preset reviews and the owner settings flow are separate checks. The guest preview is session-only.
