# Home previews

Captured 16 December 2026. Each image shows the running FormLogic Home page in
Alex Morgan’s fictional studio. The desktop and phone layouts are rendered at
their own viewport widths in both themes.

| Files | CSS viewport | JPEG at 2× |
| --- | --- | --- |
| `desktop-light.jpg`, `desktop-dark.jpg` | 1440 × 1000 | 2880 × 2000 |
| `mobile-light.jpg`, `mobile-dark.jpg` | 390 × 1000 | 780 × 2000 |

Start the UI dev server or serve a local build. With Playwright Chromium installed,
run this from `formlogic/ui`, substituting your server’s origin. The default is
`http://127.0.0.1:5173`.

```sh
PREVIEW_ORIGIN=http://127.0.0.1:5192 npm run capture:dashboard-preview
```

The [capture script](../../../scripts/capture-dashboard-preview.mjs) uses a fresh
browser context for each view, intercepts API requests and blocks other origins
and writes. It needs no account, backend, AI provider or desktop connection.
The [studio fixture](../../../scripts/capture-fixtures/studio.mjs) supplies three
apps, three forms and their responses. The clock stays at 15 December 2026,
16:30 UTC so Home and Analytics agree on the date range.

The same run copies both dark images into [`docs/images/`](../../../../../docs/images/README.md)
and creates a 1440 × 1000 `public/screenshots/dashboard.png`. It also refreshes the
[website images](../docs/README.md) for Connect AI, the Marketplace catalogue,
the form builder, the public form, responses, analytics and automations.
