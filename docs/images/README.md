# Product screenshots

Refreshed 16 December 2026. Playwright captures the running FormLogic UI with fictional
records. The source of those records varies by script. Only the last two scripts below
require a review account.

Run the commands from `formlogic/ui` with the UI dependencies and Playwright Chromium
installed. The examples use a local site on port 5192. Change the origin to match your
server. Output paths beginning with `public/` are relative to `formlogic/ui`.

## Home, forms, automation and the catalogue

Start the UI dev server or serve a local build. This capture works without the API.

```sh
PREVIEW_ORIGIN=http://127.0.0.1:5192 npm run capture:dashboard-preview
```

[`capture-dashboard-preview.mjs`](../../formlogic/ui/scripts/capture-dashboard-preview.mjs)
intercepts API calls in isolated browser contexts, blocks other origins and rejects
writes. The [studio fixture](../../formlogic/ui/scripts/capture-fixtures/studio.mjs)
sets the clock to 15 December 2026 at 16:30 UTC so relative dates and charts stay
consistent. Alex Morgan’s fictional studio has three apps and three forms.

| Files in this directory | What the screenshots show |
| --- | --- |
| `dashboard-desktop.jpg`, `dashboard-mobile.jpg` | Home in dark mode. [Dashboard previews](../../formlogic/ui/public/images/dashboard-demo/README.md) include both themes. |
| `connect-ai-desktop.jpg` | The first step of Connect your AI with no provider connected. |
| `builder.png`, `public-form.png` | Editing **Customer enquiries** and answering its first question as a signed-out visitor. |
| `responses.jpg`, `analytics.jpg`, `flows.jpg` | The same 48 enquiries, including 26 in the last seven days, and the five-step **Route new enquiries** flow. |
| `marketplace-catalog.jpg` | The public `/packs` catalogue using the bundled starter listings. |

These files are 2× captures. Desktop Home and Connect AI use a 1440 × 1000 CSS
viewport, mobile Home uses 390 × 1000, and the rest use 1440 × 900. The
[website copies](../../formlogic/ui/public/images/docs/README.md) of the five form
and automation views use 1× resolution. The script also writes seven 1× PNGs to
`public/screenshots/`, including `form-fill.png` for the public form.

## Site pages and demo apps

Serve a local build with its API and app runtime. Make sure the build includes the
latest tour images before capturing the landing page. For `--examples` and
`capture-product-examples.mjs`, use a **seeded local demo**. If it needs provisioning,
run `php bin/provision-demo.php` from `formlogic/backend` against a disposable local
database. This creates the demo accounts, publishes sample apps and seeds responses.

```sh
PREVIEW_ORIGIN=http://127.0.0.1:5192 node scripts/capture-site-pages.mjs --landing --docs --doctor --examples
E2E_BASE_URL=http://127.0.0.1:5192 node scripts/capture-product-examples.mjs
```

[`capture-site-pages.mjs`](../../formlogic/ui/scripts/capture-site-pages.mjs)
accepts each flag independently. Omitting the flags captures all four groups at 1×.

- `--landing` writes `landing.png` from the public homepage.
- `--docs` writes `docs-desktop.png` and `docs-mobile.png` from the public documentation.
- `--doctor` writes `doctor.png` using fictional administrator and health responses
  so that the host’s configuration stays private.
- `--examples` opens `/demo`, captures the **Site photo report** script editor and
  saves eight sample dashboards in [`packs/`](packs/). It also writes
  `public/screenshots/script-editor.png` and the Plumbing dashboard as
  `public/screenshots/app-dashboard.png`.

[`capture-product-examples.mjs`](../../formlogic/ui/scripts/capture-product-examples.mjs)
saves 2× images. It uses browser fixtures for the **Studio CRM** database panel
(`unified-sqlite-db.jpg`) and the seven-table **Property Maintenance** admin builder
(`admin-crud-builder.jpg`). It opens the running Property Maintenance Marketplace
sandbox (`marketplace-sandbox.jpg`), the embedded pottery demo (`pottery-live-home.jpg`)
and the **GrillStack** demo dashboard (`app-runtime.png`). It copies the four JPEGs to
`public/images/docs/`.

## Native and hosted app captures

**These scripts write to the local API.** Use an isolated review account that holds
only disposable projects. Set `FORMLOGIC_REVIEW_PASSWORD` in the environment and
`FORMLOGIC_REVIEW_EMAIL` for the account you created. The email defaults to
`admin@formlogic.local`. Both scripts require localhost or 127.0.0.1.

```sh
E2E_BASE_URL=http://127.0.0.1:5192 node scripts/capture-native-docs.mjs
E2E_BASE_URL=http://127.0.0.1:5192 node scripts/capture-hosted-apps.mjs
```

- [Native capture](../../formlogic/ui/scripts/capture-native-docs.mjs) needs the
  native runtime. It creates or updates the draft `documentation-service-desk`
  (override with `FORMLOGIC_REVIEW_SLUG`) and adds three fictional requests to its
  SQLite database. The five `native-*.jpg` dialog crops show backend code, a page,
  records and the desktop and mobile row editors. The website gets identical copies
  plus `app-studio-steps.jpg`, the six links in **App contents**.
- [Hosted capture](../../formlogic/ui/scripts/capture-hosted-apps.mjs) needs the
  built site because the dev server cannot serve the hosted app frame. It deletes
  and recreates the hosted apps named **Pottery classes** and **Studio jobs** using
  [sample projects](../../formlogic/ui/scripts/capture-fixtures/). It publishes
  Pottery classes for anyone with the link on that local server. It writes the
  JavaScript upload, visitor, SoftN workspace and source editor images to
  `public/images/docs/` and both themes at desktop and phone sizes to
  `public/images/hosted-app/`.
