# Catalogue workflow checks

These checks launch the actual marketplace sandbox and run one core scenario in each of the 281 apps. They operate on fresh local sample records. They never dial a phone or exercise a real payment, Mail, SMS or calendar provider.

A redesigned app (listed in `formlogic/backend/resources/catalogue-designs.json`, which are all 281 now) is used the way its own browser test uses it. `redesigned.cjs` leaves out the steps of the first page that the sandbox has already done and runs the rest unchanged. An app whose test starts with its own records gets an empty workspace first, with the app's own button for removing the sample. The other scenarios here (`early`, `late`, `local`, `bundled`) belong to the versions from before January 2027 and do not fit the redesigned apps.

## Preparation

Install the normal backend and UI dependencies and the Chromium browser for the UI's Playwright version. Use the release UI built with `VITE_API_URL=/api`, the prepared native runtime and a local installation of MySQL 8.4. Use the exact matching trusted application sources. The runner executes their `tests/browser-flow.mjs` code in Node.

`$apps` is the tree of the app sources with their own tests and packages, see [moving the pins](../../docs/suites/MOVING-PINS.md).

```powershell
$apps = $catalogue = (Resolve-Path .git/workspace/projects).Path
$env:MYSQL_HOME = 'C:/wamp64/bin/mysql/mysql8.4.7'
```

The server setting `MARKETPLACE_DEMO_RUNTIME_DIR` accepts an absolute path to a SoftN runtime outside the web root. Only the marketplace sandbox uses it. `--php-engine` tries a local build of the PHP engine that way. Leave it out to use the runtime packaged in the checkout.

## Running the tests

Return to the FormLogic repository root. Set `--dist` if the release build is outside `formlogic/ui/dist`.

```powershell
python scripts/demo-workflows/host.py --projects $apps --staged $catalogue --workers 3 all
```

Replace `all` with `1-150`, `151-250`, `bundled`, `local`, a comma-separated set of application numbers, or a list of slugs for targeted checks. The script creates its own data directory, credentials, databases and PHP workers bound only to loopback. It closes the workers and database before removing the temporary files. Use a local filesystem that supports hard links.

Reports go to `.git/workspace/workflows/<label>` or `FLOW_REPORTS`. The default label is unique. Reusing `--label` resumes an interrupted run by skipping passed cases. Always use a fresh label after changing code, assets or test inputs. Failed cases include an error, the stage, a short screen excerpt and a screenshot where available. Raw reports are for local use.

## Guest dashboard

Use `--dashboard` to follow **Try live demo**, search for each app in **Explore apps** and launch its private copy from the dashboard. This also checks the modal width, return to the catalogue and the absence of page overflow. The worker reuses only its local demo cookies. Each case has a fresh browser context and guest copy.

```powershell
python scripts/demo-workflows/host.py --projects $apps --staged $catalogue --dashboard --screenshots --workers 3 local
```

With either entry point, `--screenshots` saves three JPEGs per screen size alongside the local results. They show the initial view, a custom palette and logo, and the outcome of the workflow after restoring the design. Use a new label when switching entry points to keep both sets of results.

## What the checks cover

* Open the public listing in Chromium at 1440 × 960 and 390 × 844 with mobile touch emulation. The app and its frame must both match the browser viewport in the listing and dashboard.
* Choose a preset, set both custom colours and apply a Store icon or SVG upload. Verify the PNG reaches the app, appears in a rendered element and stays out of network submissions.
* Execute each redesigned app's own browser test on the demo's completed setup and sample records, and the included scenarios for the other bundled apps. The tests retain their business assertions. They include reads, saves, reports and intentional validation errors.
* Restore the original design without reloading the frame. Check the returned session, page errors, unexpected HTTP errors, horizontal overflow and rendered font families. Record potential clipping for review. Only explicit negative steps in `rules.cjs` permit a matching error response.

Screenshots of additional responsive widths, preset reviews and the owner settings flow are separate checks. The guest preview is session-only.
