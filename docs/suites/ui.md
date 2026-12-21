# Business suites in FormLogic

## Using a suite

Open **Marketplace → Suites** or **Dashboard → Add apps → Suites**. The directory at `/suites` searches industry names, tasks, app slugs and workflow names. An industry or pack page links to its recommended start. Hosts with discovery turned off hide these entry points. Hosts that allow browsing while installation is paused display the workflow without an install action.

1. Start at `/suites/mining` or choose another industry. Explore the included apps and inspect the purpose, direction, permitted fields and limits of each proposed connection. **Start here** replaces the selection. **Keep both** combines workflows. Extensions and alternative starts can be selected individually. Removing an app lists affected connections and requires acknowledgment. The practice review uses in-memory example state and sends no request.
2. Sign in to review installation. Only validated preset IDs survive the sign-in redirect. Re-select any exclusions. An owner using server storage can confirm the business, site and workspace root. Pick exact installations when matches are ambiguous. A different instance key allows a separate installation. Planning shows versions, charges, usage limits, blocked routes and outstanding choices. The install action requires a current, eligible zero-charge plan.
3. **Install suite** submits the reviewed digest with an idempotency key. Check progress at `/suite-jobs/:jobId` or return from **Business suites**. The local worker must consume queued steps. A retry uses the existing job. A stale plan must be refreshed and reviewed again.
4. The home at `/suite-installations/:installationId` shows the first task, scoped tiles, permitted app shortcuts and connection health. **Apps installed · setup remaining** means further setup or approvals are needed. **Fully connected** depends on the server's checks for every selected route. **Change workflows**, **Repair suite**, **Pause suite**, **Detach suite** and **Resume suite** each require a fresh plan. Detaching keeps applications and records.
5. Open **Review connections** to inspect existing mappings or select specific records and fields. Compatible read-only decisions can be grouped after separate previews with matching expiry and explicit approval. Individual results are shown. The review exposes approved fields separately from the maximum scope and flags partial access. Sensitive and write scopes have separate decisions. Follow the source-app link to manage permissions and delivery. Any review of an actual business transaction remains separate.
6. **Check receptionist readiness** reads account routing and eligible desktop connections. A uniquely matched suite app can check its own approved mobile companions. A paired phone alone does not establish call service. The suite never assigns a device, places a call or enables automation.

**Inbox review only** means the recipient can consider a proposal but cannot use that connection to carry out the underlying operation. The host must explicitly qualify each route. Review-only decisions require their own checkbox, confirmed record pair, expiring access and separate final approval. They never enter a read group. Attaching an existing mapping requires its own review-only acknowledgment. Open the source connection to enable requests separately, then open the receiving inbox to respond. A courier acknowledgment leaves collection and dispatch unchanged. A damaged return can be paired with a machine of the same serial number for assessment after confirming an open maintenance period. A volunteer request pairs a specific event with a proposed duty and times. Acceptance leaves work orders and volunteer assignments untouched.

The connection panel uses generated manifest hints to identify possible participants. These hints include opt-in packages. The authenticated server determines availability. If an owner has turned off the relevant trial, the app hides the empty connection panel while retaining access to existing links.

Limited lookups also receive separate approval. A drawing lookup through FL-022 covers project revisions only because the drawing register lacks a room key. Supplemental manufacturing and stock lookups require explicit matching and, where applicable, an open reporting period and site time zone. No stock movement or release follows from a lookup.

### Approvals for a single pair

A connection can ask the owner for information the individual apps cannot supply. Select the two records first. The decision applies only to that pair. Editing the decision invalidates its preview. These routes require a fresh decision and cannot reuse an older mapping or be approved as a group. Enter a local reference code without names or notes. Use the site time zone for proposed services and schedules. The separate **Access ends** field uses the clock on your device.

- **Release, calendar and schema lookups** require an exact rule or time. Confirm whether a bill of materials takes effect upon release, check proposed dates and times, or enter the version number displayed alongside the approved import mapping. A previous build approval does not approve the lookup.
- **Private lookups** require a separate privacy confirmation. A vacancy lookup also needs a free window and access ending within five minutes. For a vehicle route, include travel time, required litres and when the route must finish.
- **Vacancy reviews** request an exact service date, local time, duration, verified release and privacy approval. Only swimming groups and the corresponding multi-place release allow more than one place. The recipient reviews a request. No contact, offer or booking is created.
- **Supply, traceability and production reviews** require an open period, matched records and checks for duplicates. Confirm any route-specific quantity, unit conversion or replacement shipment. A tailoring review uses the approved cut length in tenths of a metre and proposes only a whole-metre shortage. A maintenance review needs the exact part SKU and approved piece count.
- **Private support requests** expire within 24 hours. Confirm contact details locally when the receiving team handles a follow-up. For room preparation select the combined room and equipment entry. For a translation, enter the reviewed language code, such as `fr` or `fr-CA`. Helpdesk categories, device types and device identifiers stay local.
- **Membership checks** allow the owner to share an active flag, a member reference scoped to the approved pair and a season reference where required. They expire within 24 hours. Access does not change membership or eligibility.
- **Private handoffs** require a matching contact, duplicate check and verified privacy scope. Visitor requests require an active host. Check the collector’s authority for auction pickups. For an item collection, match the local recipient and confirmed time. For a courier handoff, confirm local parcel handling. The owner also checks same-day chilled handling for C112 and C347, and fragile handling for C124 and C427. Acceptance cannot sign someone in, release the item or dispatch a courier.
- **Schedule reviews** require owner confirmation of an approved interval, or a single time for boat lift and return clearance. Towing requires a separate check of vehicle, depot and towing suitability. The proposed time does not reserve the resource.

The X002 pickup trial appears only for an explicitly qualified hospitality catalogue. Choose the trial alongside an S08 workflow, set up the receiving store at the same site, then confirm the site to record future ready times in Food Orders. A separate decision is required before any pickup ticket can be sent for review. Collection stays unconfirmed.

## Reproducing the checks

Run from `formlogic/ui` with dependencies installed. The Playwright configuration serves a local preview. These commands require Chromium for Playwright and a prepared FormLogic build environment.

```sh
npx tsc -b
npx vite build
php ../../scripts/connections/workspace-manifests.php --check
npx vitest run src/lib/suites.test.ts src/components/apps/WorkspaceConnections.test.tsx src/components/apps/workspaceCandidate.test.ts src/components/apps/ownerDecisions.test.ts src/pages/PackDetailPage.test.tsx src/components/demo/DemoCatalogue.test.tsx src/components/apps/AokieRouting.test.tsx
npm run test:ui -- suites.spec.ts
```

For local PHP, MySQL and real worker coverage, install backend Composer dependencies and provide the MySQL installation root and the staged published catalogue containing `<project>/pack/pack.json`. Use a writable temporary directory with enough space for an isolated database and a temporary backend copy. On Windows, use the installed MySQL root containing `bin/mysqld.exe`. The script does not accept an existing database or remote host.

```sh
python -B scripts/suite-browser.py --mysql /path/to/mysql --staged /path/to/staged/catalogue --dist dist --screenshots /path/to/temporary/evidence
```

Append `--public-only` for the read-only scan with installation switched off. It compares the live local directory, every detail response and both viewport layouts against the compiled catalogue using the production SPA and PHP routes. It writes `public-browser.json`, skips account creation and never imports an app.

Add one of the following switches to test a mapping from installation to the receiving app in Chromium. Each run uses synthetic records. The phone layout drives the mapping wizard, then the desktop layout checks the receiving app. No receptionist, notification provider or real courier is involved.

| Switch | Local flow |
| --- | --- |
| `--lookup-only` | C001, Hire depot register lookup |
| `--schema-only` | C435, a signed-off import column and acceptance scenario |
| `--window-only` | C208, a cancelled spa appointment and matching local service |
| `--member-only` | C410, active club membership and a registered angler |
| `--visit-only` | C094, a confirmed visitor parking reservation and an active host |
| `--supply-only` | C398, a fabric shortage after an approved cut |
| `--inbox-only` | C005, Party packages handoff for courier review |
| `--issued-only` | C303, issued equipment and a planned stop |
| `--repair-only` | C002, damaged return and a maintenance machine |
| `--duty-only` | C230, fishing event and proposed volunteer duty |

Guest HTTP endpoints create the records, with one documented exception. The distributed PHP runtime returns a fatal error on the FL-097 machine creation endpoint. The default repair test therefore seeds two destination machines through a guarded fixture in the temporary database. To test both machine creations through the guest API, repeat the command with `--repair-only --private-php /path/to/run-php`. The latter option checks both artifacts against the hashes in [the guest report](guest.json) and copies them only into the disposable backend. Use a separate output directory for each run. The volunteer test also needs `--private-php /path/to/run-php` for successful shift creation on this build. Omit it to reproduce the failure with the distributed engine.

The default harness creates a loopback-only database, account and HTTP server. It blocks external browser requests, reloads progress before each CLI worker run and checks retained app counts. A successful run writes `suite-browser.json` and screenshots when the output option is supplied. The temporary host is removed on exit.

## Verified locally

- TypeScript build, Vite production compilation and lint of the changed TypeScript files passed. The selected Vitest run passed 93 tests across seven files, including standalone connection and routing regressions. Projection tests loaded all 200 starts and validated coverage of 450 unique C routes across 25 industries. The manifest check covered 191 package versions across 189 families. Tests also checked visibility for both ends of supported and opt-in routes and disabled-trial behavior.
- Thirty-nine Playwright tests passed against a production bundle with mocked API responses. Chromium exercised every public core at 360 and 1440 pixels, dark and light themes, reduced motion, keyboard selection, demo practice, stale plan recovery, job retry, grouped approvals, guarded pickup setup and read-only device checks.
- Mocked browser cases checked all 54 baseline inbox labels, guarded attachment and explicit consent for C005, C002 and C303. They covered C041 project-only consent, nine supplemental lookups including reporting-period checks, seven volunteer requests with source-filtered shift selection and an explicit duty confirmation, and compatibility from the register to the newer hire depot without allowing kit bookings into the earlier version. A separate test checked that disabled installation hides actions, paused discovery still exposes the owner's existing job, and an unready route cannot open a wizard.
- Additional mocked cases exercised the preview and activation payloads for 104 owner decisions at both 360 and 1440 pixels. They covered five release, schema and calendar lookups, six private lookups, 13 supply reviews, 12 traceability reviews, nine production reviews, 13 vacancy reviews, seven schedule reviews, 24 handoffs, five membership checks and ten private support reviews. The tests checked individual confirmation, expiry, field filtering, selected units, multi-place limits, wrong or missing reference codes and fresh approval after a revision changes. C252 remains unavailable on this path because separate release and review actors are needed.
- The [membership browser report](member-browser.json) covers S18-M08 and C410. Guest APIs renewed a fee-free individual membership and registered an angler. The owner approved a private review for at most 24 hours. The receiving owner acknowledged the scoped status without changing the member, renewal or angler records.
- The [visitor browser report](visit-browser.json) covers S06-M06 and C094. Guest APIs created a household, a reservation for a visitor bay and a host. The owner supplied a local decision, checked the contact and confirmed the privacy scope. After explicit permission and command approval the recipient acknowledged the proposal. The parking reservation and visitor list remained unchanged.
- The [schema browser report](schema-browser.json) covers a local S22-M02 installation and C435. Guest APIs recorded a passing acceptance test, approved build and signed-off import. The owner approved one column revision. The receiving connection displayed the approved references without row content, private rule text or command access.
- The [window browser report](window-browser.json) covers S16-M05 and C208. Guest APIs booked and cancelled a spa appointment. The owner matched an available service, confirmed private access and the free window, then approved the short-lived read. The receiving app showed the start and duration against its own service code. No voucher details or commands appeared.
- The [supply browser report](supply-browser.json) covers S16-M06 and C398. The guests froze a cutting sheet with one metre on hand. Entering an approved cut of 40 tenths proposed a three-metre shortage for review. A separate grant, request and acknowledgment left the cutting sheet, fabric, item and basket records unchanged. Creating two reorder items in succession failed with HTTP 500 in FL-249 on the distributed PHP runtime. Its successful test used one matching item. The [private runtime repeat](supply-private-browser.json) created a second item in an incompatible unit and verified that only the compatible item appeared.
- The [fleet lookup browser report](lookup-browser.json) covers a local S01 installation and C001. A real register asset and matching single-item hire SKU were created through the native applications. The owner reviewed the mapping and expiry. Only C001 became active. The receiving app displayed a live reference without the serial number, purchase price or private notes. The suite continued to show setup remaining.
- The [damaged return browser report](repair-browser.json) covers C002 on the distributed runtime with the two machine fixtures. The [private runtime repeat](repair-private-browser.json) created both machines through the installed guest API. Only the serial-matched machine was offered. The browser confirmed individual assessment consent, separate command enablement and owner acknowledgment. The booking and work orders were unchanged. The distributed runtime still needs a fix for machine creation.
- The [volunteer duty browser report](duty-private-browser.json) covers S18-M08 and C230 in the private runtime. The installed guests created a fishing event and two volunteer shifts. Only the shift within the event dates appeared in the wizard. The owner confirmed the duty and times, enabled requests separately and accepted the proposal for follow-up. Event, shift and request data stayed unchanged. With the distributed runtime, FL-182 returned HTTP 500 during `POST /api/shifts` before the review could begin.
- The [issued hire browser report](issued-browser.json) records C303. The installed equipment app issued one hire line. From two candidate consignments, the wizard exposed only the matching stop. Approval required the owner to confirm the courier appointment, recipient and address separately. The receiving owner accepted the request for follow-up. Re-reading both guest records confirmed the hire booking and courier run stayed unchanged.
- The [courier browser report](inbox-browser.json) records a real local S01-M01 installation and C005 handoff. Native guest APIs created a packed load and two courier consignments. The browser showed only the matching stop, required inbox consent and read-only approval, then required separate command enablement. The sender submitted the request and the receiver acknowledged it. The returned native loads and courier run were unchanged.
- The [public browser report](public-browser.json) covers the production bundle and actual local PHP endpoints. The installed catalogue matched all 25 core pages at 1440 and 360 pixels, including app names and links, route purposes, source and destination labels, and 481 unique API designs (450 C and 31 X). Installation was disabled. The run observed no browser exceptions or suite write requests.
- The isolated real-server mining test signed in through the browser and returned to the validated S12-M01 preset without the supplied site parameter. It reset to the core, installed five applications, refreshed in-flight jobs, repaired by reusing all five, added Quarry and claims with four additional apps and then removed it. Pause, resume, detach and another resume left all nine applications installed.
- In the published catalogue tested, the nine mining routes reported `adapter_version_unavailable`. These screenshots and lifecycle tests do not establish live route execution. Compatible package releases, grants and endpoint data remain prerequisites. Device checks used fixtures. No live call, paired hardware or external notification was exercised. Browser testing used Chromium viewport emulation.

## Public previews

These are guest pages captured from the local production bundle with catalogue fixtures. They contain no account, workspace or customer data.

| Page | Desktop, light | Phone, dark |
| --- | --- | --- |
| Directory | [1440 px](screenshots/directory-1440.png) | [360 px](screenshots/directory-360.png) |
| Mining start | [1440 px](screenshots/mining-1440.png) | [360 px](screenshots/mining-360.png) |
