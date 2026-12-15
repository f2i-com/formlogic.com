# Website documentation screenshots

The 16 December 2026 refresh uses Playwright and fictional data. The
[repository capture guide](../../../../../docs/images/README.md) has the commands,
local server requirements and details of the projects each script changes.
Dimensions below are image pixels.

| Files | Contents and source |
| --- | --- |
| `builder.png`, `responses.jpg`, `analytics.jpg`, `flows.jpg` | The landing page tour follows **Customer enquiries** from the editor to a five-step automation. These 1440 × 900 images and `public-form.png` are the 1× website versions of the 2× repository captures. |
| `public-form.png` | A signed-out visitor opening the same form in focused mode. |
| `connect-ai.jpg`, `starter-apps.jpg` | The AI connection wizard (2880 × 2000) and signed-out Marketplace catalogue (2880 × 1800) use browser fixtures and the bundled starter listings. |
| `unified-sqlite-db.jpg`, `admin-crud-builder.jpg` | The Studio CRM database and Property Maintenance admin builder use browser-only sample tables. |
| `marketplace-sandbox.jpg`, `pottery-live-home.jpg` | The local Property Maintenance sandbox and the live pottery app embedded on the homepage. |
| `native-*.jpg`, `app-studio-steps.jpg` | The Service desk project’s source files, SQLite records, desktop and mobile editors, and six links in **App contents**. These are cropped to the dialog or panel. |
| `javascript-app-create.jpg`, `javascript-app-visitor.jpg` | Uploading Pottery classes as a ZIP and opening the published app on a phone. |
| `softn-app-page.jpg`, `softn-source-editor.jpg` | The Studio jobs SoftN workspace and source editor. |

From `formlogic/ui`, run `PREVIEW_ORIGIN=http://127.0.0.1:5192 npm run capture:dashboard-preview`
to refresh the [Home previews](../dashboard-demo/README.md), tour, public form,
AI wizard and catalogue. The database, admin builder, sandbox and pottery demo
images come from `scripts/capture-product-examples.mjs` and keep the repository’s
2× resolution. Use `scripts/capture-native-docs.mjs` for Service desk and
`scripts/capture-hosted-apps.mjs` for Pottery classes and Studio jobs. Both
scripts change projects in a dedicated local review account.

The [hosted app previews](../hosted-app/) show the Pottery classes workspace in both
themes. They use a 1.5× desktop crop and a 2× phone capture. When replacing figures,
check `SCREENSHOT_SIZES` in [`src/pages/Docs.tsx`](../../../src/pages/Docs.tsx).
Update the date in [`productScreenshots.ts`](../../../src/lib/productScreenshots.ts)
so the documentation and homepage tour both load the latest files.

The September 2026 `aokie-front-desk.png` comes from
`docs/readme-assets/front-desk-demo-desktop.png` in the Aokie repository. It shows
the hosted interface with fictional call records supplied in the browser.
