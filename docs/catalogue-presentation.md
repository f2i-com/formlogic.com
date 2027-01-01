# Demo catalogue and app presentation

The public demo opens the app catalogue. The Installed examples tab retains the existing demo workspace. The catalogue reads the SoftN listings and opens a temporary sandbox on demand. No bulk installation or provisioning is required. Customers continue to see their own workspace.

## Customising an installed app

Open the SoftN app as its owner. Go to **Settings → App colours and logo**. Choose one of the three suggested schemes or set the main and accent colours with the pickers or six-digit hex codes. The small preview shows the chosen combination. Text colours adapt for readability. Some status and warning colours are fixed so that they remain recognisable.

Choose an icon from the grid, upload a logo, or leave the app’s own mark in place. The browser fits an upload into a 128 × 128 PNG without stretching it. An icon selected in the current editing session follows the main colour. Uploaded artwork keeps its original colours. Browser-decodable raster images may be up to 8 MB, 25 megapixels and 8,192 pixels per side. Simple, self-contained SVGs with supported shapes, text and local gradients may be up to 512 KB. Export a PNG for artwork that uses external fonts, linked resources, complex SVG features or an unsupported raster format.

**Save app design** applies the choices to the current installation. Reopen the app to see the new screen. The logo also appears on workspace tiles. **Original** removes only the colour overrides. **Remove** returns to the built-in logo. **Restore original design** clears both, and **Discard** cancels unsaved changes. Browser and sharing icons remain under **Look and sharing**.

Visitors can see the chosen design when they open the app. Only owners can save changes. The public demo starts with the catalogue defaults. In a running sandbox, choose **Try colours and logo**, then **Apply preview**. Closing or reloading the viewer clears the preview. The colours and resized logo travel only to the current frame through a temporary browser channel. The demo never writes to shared app settings. The server recognises original archive pages, previous FormLogic installs and current designs by comparing the HTML and base CSS against the reviewed fingerprints. A customised or unknown template keeps its own design.

## Maintaining the directory

* Add a new app to its industry in `formlogic/backend/resources/catalogue-additions.json`, with the phrases people use for the task. There are 25 industries, described in `catalogue-industries.json`. That file and `catalogue-search.json` hold the 281 apps the suites were reviewed against, and the suite release is built from them, so leave their listings as they are. The legacy Business apps category link still finds the 29 original bundles.
* Each search phrase is added to the pack's existing tags. Search considers the name, slug, description, category, industry and tags. Try “hairdressing” to find Salon Studio.
* The dashboard and public gallery use the same search, industry, category and tag filters. The gallery API returns a separate summary for each result. Check `demoEnabled` on the summary when qualifying a pack.
* The demo session limit is 15 starts per minute. Frame requests for JavaScript and CSS use a separate allowance of 450 per minute. Pages and backend actions keep their existing limit of 180 per minute.

## Updating a reviewed template

`CataloguePresentation` recognises the slug and a fingerprint of the original HTML and base stylesheet. It adds screen styles to anonymous HTML frames and new catalogue installs. Existing saved apps, source archives, manifests, records, scripts, schemas and form links are unchanged. The helper leaves unrecognised templates alone. Each theme keeps the existing print rules. The numbered apps use a standard or specialist layout selected by the actual shell. Food Orders and Dog Walking share a smaller stylesheet. The original 29 apps use their bundled kit styles with separate responsive rules.

Each app also has a dedicated screen stylesheet in `formlogic/backend/resources/catalogue-styles/<slug>.css`. It is included only for that slug. Shared styles cover common controls. `CatalogueBrand` validates `settings.softnBrand`, derives contrast colours and applies the app's overrides to the admitted runtime response. No source or archive is rewritten when an owner changes their colours. No original upload or SVG markup is stored. Rebuild the palette inventory with `node scripts/catalogue-palettes.mjs` after changing a design’s base colours or palette recipes.

Run the following checks from the repository root with UI and backend dependencies installed. The staged directory contains the 469 numbered project folders plus DogWalking and FoodOrders. Each has a pack directory with the reviewed archive. Without the environment variable the PHP tests exercise the 29 bundled apps. FL-251 to FL-469 bring their own design: they have no reviewed styles or palettes, so they are shown and installed as published, and **App colours and logo** is not offered for them.

```powershell
$env:FORMLOGIC_CATALOGUE_PROJECTS = (Resolve-Path .git/workspace/staged).Path
node scripts/catalogue-appearance.mjs $env:FORMLOGIC_CATALOGUE_PROJECTS --check
node scripts/catalogue-palettes.mjs --check
php formlogic/backend/vendor/bin/phpunit -c formlogic/backend/phpunit.xml formlogic/backend/tests/Unit/CataloguePresentationTest.php formlogic/backend/tests/Unit/CatalogueCoverageTest.php formlogic/backend/tests/Unit/CatalogueBrandTest.php
```

When a reviewed archive changes, check its controls, layout, icon and print view before regenerating the fingerprints with the same Node command without `--check`. Review the changes to `catalogue-appearance.json`. Unreviewed changes should continue using the original app styles. Test both the anonymous viewer and a new install on a disposable host. Check that app IDs, form bindings and settings are preserved. Keep customer workspaces and sample data separate.

## Apps with their own design

From version 1.1.0 the numbered apps bring their own finished design. FormLogic shows and installs them exactly as published: none of the shared or per-app styles above are added. `catalogue-appearance.json` and `catalogue-styles/` still hold the entry for the earlier version of each app, so copies installed before the change keep the look they had, including their colours and logo.

`formlogic/backend/resources/catalogue-designs.json` lists these apps with the fingerprint of the published page, the app's own two colours and three suggestions. **App colours and logo** works for an app on this list if it does two things:

* Its `styles.css` sets `--brand-primary`, `--brand-secondary`, `--brand-ink`, `--brand-on`, `--brand-on-secondary`, `--brand-soft` and `--brand-paper` on `:root` as six hex digits, and uses them for the header, the main button, links and selections. Colours with a meaning, such as a late date, stay the app's own.
* Its header has one element with the class `app-mark`. A chosen logo takes the place of the drawing inside it (`catalogue-brand-own.css`).

After publishing a new version of such an app, rebuild the list and run the tests:

```powershell
node scripts/catalogue-designs.mjs catalogue/apps
php formlogic/backend/vendor/bin/phpunit -c formlogic/backend/phpunit.xml formlogic/backend/tests/Unit/CatalogueBrandTest.php
```

## 21 December 2026 checks

The disposable guest host opened all 281 apps. For the 252 external apps, the layout checks replayed the rendered opening screen with the new styles at 320, 360, 768 and 1280 CSS pixels. No page overflow or clipped controls remained in the measured screens. The 29 bundled apps were also checked at six sizes in both colour schemes. The catalogue search and launch tests cover mobile and desktop login, preview isolation, closing a preview and returning to the same filters. These checks cover the opening screens and selected interactions. They do not exercise every workflow inside each app.

The branding checks covered all three suggested schemes with a sample logo on mobile and desktop for each of the 281 apps. On a disposable installation of Interior Design (FL-228), the owner selected Olive and Brass and the Armchair icon, saved the design, reopened Settings and viewed the result in the SoftN runtime. Restoring and saving the original design removed both overrides. The same rooms and suppliers were still present. The browser checks also exercised all 18 icons, PNG, JPEG, WebP and a self-contained gradient SVG, plus rejection of unsupported or unsafe files.

## Catalogue workflow and layout review

The follow-up pass used Salon Studio as a reference for grouping the header, navigation, summary and primary actions. The catalogue uses sans-serif display and interface text, with distinct layouts for booking, service, retail and operational work. The guest page and eligible installed apps share presentation rules.

The [local workflow runner](../scripts/demo-workflows/README.md) exercised one core scenario in every app at both browser sizes. All 562 checks passed in the final isolated runs, including the two patched SoftN packs and the local PHP WebAssembly build described in the runner guide. The tests changed both colours, verified a painted logo, ran the scenario, restored the defaults and checked for page overflow and serif type. Desktop used the Store icon and mobile used an SVG upload. There were 90 expected rejections, such as a double booking, with no unexpected request errors recorded. The tests use touch emulation and sample records. Coverage is limited to the selected scenarios and palettes.

The review used 1,124 opening screen images across all 281 apps, with desktop and phone views for the default and one customised design. These were rendered from local fixtures with the catalogue CSS. Workflow checks ran against the actual embedded guest with its own responsive width.

### Local release dependencies

The template changes apply on new demo sessions. Changing app appearance never reseeds a customer installation. The guest transport passes edit versions and duplicate-submit keys to the app, and booking controls wait for bundled reference lists to finish loading. FL-052 and FL-096 have private version 1.0.1 builds. The [ZIPP PHP runtime fix](https://github.com/f2i-com/zipp.org/commit/6c6736d8f3e59dcda474c45c907029d2cae39622) can be staged separately for demos via the optional server setting `MARKETPLACE_DEMO_RUNTIME_DIR`. Point it only at a trusted private runtime outside the web root. Leave it unset to use the packaged runtime, and remove any override when upgrading to a SoftN release with the fix. Installed apps continue to use the packaged runtime. These test results describe the isolated test combination.
