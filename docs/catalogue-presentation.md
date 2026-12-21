# Demo catalogue and app presentation

The public demo opens the app catalogue. The Installed examples tab retains the existing demo workspace. The catalogue reads the SoftN listings and opens a temporary sandbox on demand. No bulk installation or provisioning is required. Customers continue to see their own workspace.

## Maintaining the directory

* Add the app slug to the appropriate industry in `formlogic/backend/resources/catalogue-industries.json`. There are 25 industries. The legacy Business apps category link still finds the 29 original bundles.
* Add phrases people use for the task to `catalogue-search.json`. Each entry contributes to the pack's existing tags. Search considers the name, slug, description, category, industry and tags. Try “hairdressing” to find Salon Studio.
* The dashboard and public gallery use the same search, industry, category and tag filters. The gallery API returns a separate summary for each result. Check `demoEnabled` on the summary when qualifying a pack.
* The demo session limit is 15 starts per minute. Frame requests for JavaScript and CSS use a separate allowance of 450 per minute. Pages and backend actions keep their existing limit of 180 per minute.

## Updating a reviewed template

`CataloguePresentation` recognises the slug and a fingerprint of the original HTML and base stylesheet. It adds screen styles to anonymous HTML frames and new catalogue installs. Existing saved apps, source archives, manifests, records, scripts, schemas and form links are unchanged. The helper leaves unrecognised templates alone. Each theme keeps the existing print rules. The numbered apps use a standard or specialist layout selected by the actual shell. Food Orders and Dog Walking share a smaller stylesheet. The original 29 apps use their bundled kit styles with separate responsive rules.

Run the following checks from the repository root with UI and backend dependencies installed. The staged directory contains the 250 numbered project folders plus DogWalking and FoodOrders. Each has a pack directory with the reviewed archive. Without the environment variable the PHP tests exercise the 29 bundled apps.

```powershell
$env:FORMLOGIC_CATALOGUE_PROJECTS = (Resolve-Path .git/workspace/staged).Path
node scripts/catalogue-appearance.mjs $env:FORMLOGIC_CATALOGUE_PROJECTS --check
php formlogic/backend/vendor/bin/phpunit -c formlogic/backend/phpunit.xml formlogic/backend/tests/Unit/CataloguePresentationTest.php formlogic/backend/tests/Unit/CatalogueCoverageTest.php
```

When a reviewed archive changes, check its controls, layout, icon and print view before regenerating the fingerprints with the same Node command without `--check`. Review the changes to `catalogue-appearance.json`. Unreviewed changes should continue using the original app styles. Test both the anonymous viewer and a new install on a disposable host. Check that app IDs, form bindings and settings are preserved. Keep customer workspaces and sample data separate.

## 21 December 2026 checks

The disposable guest host opened all 281 apps. For the 252 external apps, the layout checks replayed the rendered opening screen with the new styles at 320, 360, 768 and 1280 CSS pixels. No page overflow or clipped controls remained in the measured screens. The 29 bundled apps were also checked at six sizes in both colour schemes. The catalogue search and launch tests cover mobile and desktop login, preview isolation, closing a preview and returning to the same filters. These checks cover the opening screens and selected interactions. They do not exercise every workflow inside each app.
