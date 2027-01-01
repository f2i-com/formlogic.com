<h1 align="center">FormLogic</h1>

<p align="center"><strong>Build forms, dashboards and business apps in one workspace.</strong></p>

<p align="center">
  Collect requests, review answers with your team and automate the next step. Start from a template or import your own app. You can connect a database, add your preferred AI and run FormLogic on your own server.
</p>

<p align="center">
  <img src="https://img.shields.io/badge/status-public_beta-7657F6?style=for-the-badge&labelColor=090F1D" alt="Public beta" />
  <img src="https://img.shields.io/badge/marketplace-SoftN_apps-4CC7D8?style=for-the-badge&labelColor=090F1D" alt="SoftN marketplace apps" />
  <img src="https://img.shields.io/badge/form_builder-24_field_types-C9FB68?style=for-the-badge&labelColor=090F1D" alt="24 form field types" />
  <img src="https://img.shields.io/badge/deploy-cloud_%7C_self--hosted-8268FF?style=for-the-badge&labelColor=090F1D" alt="Cloud or self-hosted" />
</p>

<p align="center">
  <a href="https://formlogic.com/#product"><strong>Tour the workspace</strong></a>
  ·
  <a href="https://formlogic.com/#live-demo"><strong>Try the live demo</strong></a>
  ·
  <a href="https://formlogic.com/signup"><strong>Build your first app</strong></a>
  ·
  <a href="https://formlogic.com/aokie"><strong>Meet Aokie</strong></a>
  ·
  <a href="#self-host-formlogic"><strong>Self-host FormLogic</strong></a>
</p>

<p align="center">
  <img src="docs/images/dashboard-desktop.jpg" alt="Actual FormLogic dashboard with fictional studio apps, form activity and recent responses" width="100%" />
</p>
<p align="center"><sub>FormLogic in December 2026 with fictional studio data. See <a href="docs/images/README.md">screenshot details</a>.</sub></p>

---

## From a form to a connected app

Try the [Field Ops notebook](https://formlogic.com/#sample) in your browser or [open a demo app](https://formlogic.com/#live-demo). In paired examples, **SoftN app** opens the working app and **Forms and charts** opens the team's view of the same data.

<table>
  <tr>
    <td width="50%" valign="top">
      <a href="docs/images/builder.png"><img src="docs/images/builder.png" alt="Form editor with field types, the form canvas and field settings" width="100%" /></a>
      <p><a href="https://formlogic.com/docs#builder"><strong>Build a form</strong></a><br />Choose questions, arrange fields and set validation rules.</p>
    </td>
    <td width="50%" valign="top">
      <a href="docs/images/responses.jpg"><img src="docs/images/responses.jpg" alt="Response table with review statuses and filters" width="100%" /></a>
      <p><a href="https://formlogic.com/docs#responses"><strong>Review submissions</strong></a><br />Search the inbox, filter by status and open an individual response.</p>
    </td>
  </tr>
  <tr>
    <td width="50%" valign="top">
      <a href="docs/images/analytics.jpg"><img src="docs/images/analytics.jpg" alt="Form analytics showing trends and answer counts" width="100%" /></a>
      <p><a href="https://formlogic.com/docs#analytics"><strong>Explore results</strong></a><br />Track submissions over time and inspect the answers behind a chart.</p>
    </td>
    <td width="50%" valign="top">
      <a href="docs/images/flows.jpg"><img src="docs/images/flows.jpg" alt="Flow editor showing two possible replies to a new enquiry" width="100%" /></a>
      <p><a href="https://formlogic.com/docs#flows"><strong>Automate follow-up</strong></a><br />Connect a submission to an action, then check the run history.</p>
    </td>
  </tr>
</table>

### Connect a database or an existing app

Turn a Form App into SQLite tables, or start with an existing SoftN app and generate forms and charts from its tables. Multiple apps can [share a database](docs/ONE_BACKEND_MANY_PORTALS.md) and expose selected actions through [scoped API keys](docs/API.md).

Try a [marketplace app](https://formlogic.com/packs) in a private sandbox before installing it. The [pack guide](docs/PACK_PROJECTS.md) covers project folders, editable packs and publishing.

<table>
  <tr>
    <td width="50%" valign="top">
      <img src="docs/images/unified-sqlite-db.jpg" alt="Unified SQLite Database panel turning FormLogic forms into live SQLite tables shared with SoftN apps" width="100%" />
      <p><strong>Forms → Unified SQLite → SoftN App.</strong> Every form becomes a real SQLite table that SoftN apps and Form Apps read and write live.</p>
    </td>
    <td width="50%" valign="top">
      <img src="docs/images/admin-crud-builder.jpg" alt="1-Click Admin Panel CRUD Builder selecting SQLite tables to generate CRUD forms and charts" width="100%" />
      <p><strong>SoftN App → 1-Click Admin Panel CRUD.</strong> Select SQLite tables and generate CRUD forms, KPIs, and charts in one click.</p>
    </td>
  </tr>
  <tr>
    <td width="50%" valign="top">
      <img src="docs/images/marketplace-sandbox.jpg" alt="FormLogic Marketplace live private sandbox running a SoftN business app with isolated SQLite backend" width="100%" />
      <p><strong>Private Source-Hidden Sandboxes.</strong> Demo and sell SoftN apps and modular plugins with real temporary SQLite backends while keeping source code private.</p>
    </td>
    <td width="50%" valign="top">
      <img src="docs/images/pottery-live-home.jpg" alt="Live embedded Kiln & Wheel Pottery Studio SoftN app on the FormLogic homepage backed by SQLite" width="100%" />
      <p><strong>Live Embedded SoftN Apps.</strong> Host interactive full-stack apps (PHP, Rust, JS, Python, SoftN) backed by SQLite with zero server setup.</p>
    </td>
  </tr>
</table>

<table>
  <tr>
    <td width="34%" align="center">
      <img src="docs/images/dashboard-mobile.jpg" alt="Actual FormLogic dashboard at phone width with fictional studio data" width="300" />
    </td>
    <td width="66%" valign="top">
      <h3>A workspace that fits the screen</h3>
      <p>Forms, apps and automations stay within reach on desktop and mobile. See recent activity, open the relevant tool and move between your apps from the same dashboard.</p>
      <p>On phones, use <strong>Chat</strong> in the bottom bar for your assistant. On desktop, use the chat bubble. The optional <a href="https://formlogic.com/docs#interactive-guide">bot.computer guide</a> offers its own walkthroughs under <strong>Settings → Workspace → Interactive guide</strong>.</p>
      <p>See the <a href="https://formlogic.com/docs#shortcuts">keyboard shortcuts</a> or <a href="docs/MCP.md">connect an AI client through MCP</a>.</p>
      <p><a href="https://formlogic.com/#live-demo">Explore a populated demo</a> · <a href="docs/CONNECTED_APPS.md">How connected workspaces work</a></p>
    </td>
  </tr>
</table>

## Your app, from interface to database

Bring an existing app ZIP or start in FormLogic. For a site built elsewhere, upload the browser-ready files, including `index.html`. Keep its interface, backend source, records and automations together, and download the editable project when you want to take it elsewhere.

| Work on… | In FormLogic |
|---|---|
| **Layout and components** | Open Visual Builder from App Studio’s hosting tools. |
| **Source and AI changes** | Open AI Studio with your configured AI, review its changes, then publish the draft. |
| **Screens and private backend** | Edit highlighted `.ui` and `.logic` source with line numbers, search, wrapping and light/dark themes. Installed SQL migrations stay read-only. |
| **SQLite records** | Create records, view full values, edit fields and confirm deletions. Desktop tables become record cards on mobile. |
| **Record automations** | Connect a created, updated or deleted database event to a flow, including account-registration events. |
| **Visitor access** | Keep an app’s own sign-in or require FormLogic membership. Owner administration stays separate. |

<p align="center">
  <img src="docs/images/native-backend.jpg" alt="FormLogic native hosting with syntax-highlighted private backend code and publication controls" width="850" />
</p>
<p align="center"><sub>Current Backend editor. The fictional Service desk app uses private ZIPP logic and its own SQLite database.</sub></p>

<table>
  <tr>
    <td width="68%" valign="top">
      <img src="docs/images/native-records.jpg" alt="SQLite records in FormLogic: the app's tables beside the rows of one, with search, filters, Add row and pagination" width="100%" />
      <p><strong>Manage the data where you build the app.</strong> List previews stay compact; editing loads full text. Database defaults, NULL values and constraints are respected, and stale changes are rejected.</p>
    </td>
    <td width="32%" valign="top">
      <img src="docs/images/native-record-editor-mobile.jpg" alt="Phone-width record editor showing a service request with save and delete controls" width="100%" />
      <p><strong>Ready for a small screen.</strong> Open a record, change its fields and save from the same mobile workspace.</p>
    </td>
  </tr>
</table>

Owner record controls write directly to SQLite and queue connected automations. They enforce database constraints, but do not call the app’s backend validation functions. Use the app itself when those business rules are required. Existing records need a complete visible primary key for editing/deletion; secrets, generated fields and binary values are protected from ordinary field editing.

Editor changes return to a draft. Publishing preserves existing records; editor previews do not execute the hosted backend. A downloaded project includes source and media, without database records or server credentials. Custom domains also require DNS, web-server and HTTPS configuration.

[Build and host an app](docs/HOSTED_APPS.md) · [Manage database records](docs/HOSTED_APPS.md#owner-record-api) · [Screenshot notes](docs/images/README.md)

## One connected platform

| Layer | What it owns | What it unlocks |
|---|---|---|
| **FormLogic** | Forms, records, apps, access control, flows, hosting and APIs | A shared backend and operational workspace |
| **App sandbox** | Portable projects, Visual Builder, AI Studio and runtime | Host JavaScript, React or Vue apps and download a project ZIP |
| **OAIY** (paired desktop, separate repository) | Local models, services, supervised plugins, hardware connectors and headless flow execution | Local capability with cloud visibility—even when the browser is closed |
| **Aokie** | Bluetooth phone control, live call audio, speech and durable call/SMS events | A phone receptionist whose conversations become structured business work |

You can use the visual builders without connecting AI. Pair OAIY when you need local models, services, devices or background execution. FormLogic owns the app records and permissions; the connected runtime owns its local capabilities.

---

## Add Aokie to your front desk

**Calls, appointments, messages, transcripts, follow-ups and device logs in one app.** The Aokie starter includes a portable front-desk interface, and the same forms can be shared with an existing FormLogic app. That app keeps its original home and gains a **Front desk** view.

Aokie runs as an OAIY plugin and connects to a compatible phone over Bluetooth. FormLogic stores the resulting records and runs the business workflows. Use **Open call controls**, **Manage appointments** and **Manage messages** to move from the overview to the relevant tools.

### What happens on a call

1. A call rings on the paired mobile phone.
2. Aokie receives call control and audio over Bluetooth HFP/SCO.
3. Local speech recognition turns the caller's voice into text.
4. A local—or explicitly configured remote—language model chooses a reply and text-to-speech plays it back.
5. Durable events become FormLogic call records, transcript turns, caller details, summaries, appointment requests and follow-up work.
6. Flows can notify staff, look up a returning caller, update records, draft a response or route the next action.

### Built for an actual front desk

- **Custom receptionist** with your business name, greeting, voice, model and instructions.
- **Incoming and outgoing calls** with answer, reject, hang up, outbound dialing and operator speech.
- **Conversation history** with caller and assistant turns, overlap labels and interrupted replies.
- **Messages and follow-ups** with incoming SMS, reviewed drafts and configured callback workflows.
- **Waiting-call visibility** with a read-only summary of waiting and held callers in OAIY.
- **Natural interruption** with optional barge-in and echo cancellation.
- **Local-first voice loop** using local speech recognition, a local LLM and local text-to-speech by default.
- **Remote visibility** through the FormLogic app while OAIY handles the local phone connection.
- **Crash-safe delivery** through a write-before-emit event outbox with acknowledgements, replay and idempotency.
- **Privacy-aware operation** with DPAPI-protected transcript/SMS outbox payloads and conversation content excluded from logs by default.
- **Safer defaults**: auto-answer is opt-in and defaults off.

> [!IMPORTANT]
> Aokie is a **hardware beta** for Windows 10/11 x64 and requires a supported USB Bluetooth dongle. It captures appointment requests for staff or a configured flow to confirm; it should not be treated as silently confirming bookings on its own. Local processing is the default path, but any remote AI or speech endpoint you configure receives the audio or text it needs.

[Explore Aokie](https://formlogic.com/aokie) · [Read the hardware guide](https://github.com/f2i-com/aokie.com/blob/main/docs/HARDWARE.md) · [Open the Aokie repository](https://github.com/f2i-com/aokie.com)

---

## One backend, many portals

Forms are shared data models—not copies trapped inside separate apps. Attach the same forms to several experiences and give each one its own audience, branding and permissions.

<p align="center">
  <img src="docs/readme-assets/one-backend-many-portals.svg" alt="Client portal, staff app and admin console sharing the same FormLogic forms and records" width="100%" />
</p>

A customer can submit and track their own request. A field worker can see the queue and update the job. An administrator can access every record, dashboard and report. All three views work over the same data.

- Each app keeps its own slug, branding, members, roles, navigation and dashboards.
- The form keeps its schema, validation, linked records, scripts, webhooks and responses.
- Server-side filtering removes forms, navigation, reports and widgets a member cannot see.
- **Create companion app** builds a second portal over the existing forms without cloning the records.

The complete model is documented in [One backend, many portals](docs/ONE_BACKEND_MANY_PORTALS.md).

## Build it your way

### Forms that grow into software

Build focused public forms or complete data models with short and long text, email, phone, number, date/time, choices, ratings, signatures, file uploads, camera capture, locations, calculated values, hidden values and linked records. Add validation, conditional logic, version history, webhooks and a server-side `onSubmit` script.

Form starters load from JSON folders at runtime. Add a custom file or override a bundled template without rebuilding the frontend; categories follow the available files. [Extend the template library](docs/FORM_TEMPLATES.md).

### Dashboards without dashboard code

Compose KPI, bar, line, area, pie, donut, table, record-list and activity widgets in a drag-and-drop grid. Give the app home screen and each form section its own operational view, then turn the same data into printable PDF reports.

### Client apps and private backend logic

- **Classic project clients** combine `.ui` interfaces and `.logic` behavior in an editable app project.
- **Native app hosting** runs private `.logic` route handlers in ZIPP with declared SQLite migrations.
- **JavaScript apps** host a web app you have already built: upload the zip of a React, Vue, Svelte, Angular or plain HTML and JavaScript build, and it runs as an app of its own with the same private backend and SQLite database. [How they are hosted, and their limits](docs/JAVASCRIPT_APPS.md).
- **Hosted backend actions** provide an alternative named-action format with permission-checked, transactional SQLite record operations.
- **Sandboxed app logic** runs lifecycle hooks and returns permission-checked effects.
- **Custom screens** run as sandboxed HTML/CSS/JavaScript behind an iframe and postMessage SDK.
- **FormLogic SDK** provides permission-aware React hooks and components for first-party screens.
- **Server scripts** run in a budgeted ZIPP sandbox with guarded access to record and HTTP helpers.

### Visual flows that do real work

React to form submissions, native database record changes, connector events and manual runs. Branch, transform and format data, call an OpenAI-compatible model, operate connectors, drive approved local services and read or write FormLogic records. Runs are tracked with correlation IDs, idempotency and history.

### Bring your own AI

Open **Connect your AI** and follow **Choose → Connect → Use in FormLogic**.

- **OAIY Desktop:** connect Codex, a provider API or local models. Choose **Through my FormLogic account** and link this site in **OAIY → Connections → Linked account** to use it from another computer or phone. Direct browser pairing is also available on the same computer.
- **Your own API provider:** use the browser's provider editor, test the connection and choose a default. The provider must allow browser requests.
- **External AI clients:** use scoped OAuth/MCP access to create and edit apps, forms, screens, roles, flows and hosted projects.

<p align="center">
  <img src="docs/images/connect-ai-desktop.jpg" alt="Actual FormLogic AI setup wizard offering OAIY Desktop or your own API provider" width="100%" />
</p>
<p align="center"><sub>Actual setup screen with a fictional account. No AI provider is connected in this demo.</sub></p>

FormLogic defaults to free access and bring-your-own AI. Your provider may charge separately. Operator-funded Site AI is off by default; some specialised generation routes still require it. See [AI setup and optional plans](docs/FREE_PLANS_AND_AI_SETUP.md) for the current scope.

### Portable by design

- Export forms and responses as familiar files.
- Download an editable client ZIP, or export a signed `.formlogic` package or JSON pack.
- Host custom apps with private backend actions and a separate app database.
- Downloaded clients contain interface code, not account credentials or an offline copy of the backend.
- Review capabilities and trust level before importing a package.
- Run in the hosted service, on your own infrastructure, as a PWA or through the native runtime.

## Start from a working business app

See the [one-click business suites release report](docs/suites/README.md) for local installation, compatibility and remaining connection requirements.

<!-- catalogue:start -->
The repository includes **29 SoftN app packs** and **29 form pack projects**. The form projects define **32 apps** across their portals. Some of these describe the same business workflow as a SoftN app. These counts exclude site-published projects, database listings and demo sessions.
<!-- catalogue:end -->

From release 0.1.61 the hosted catalogue lists 500 SoftN apps, including 471 tagged turnkey. Self-hosted sites choose which additional projects to publish. All 500 are in this repository, with their source: see the [app catalogue](catalogue/README.md). [Browse the current catalogue](https://formlogic.com/packs?type=softn_app) or [explore industries](https://formlogic.com/industries).

| Trades & field service | Hospitality & food | Health, beauty & fitness |
|---|---|---|
| Plumbing, workshop, handyman, cleaning and pet-care operations | Café, burger, restaurant, catering and short-stay operations | Salon, training/coaching and clinic front-desk operations |

| Retail & operations | Compliance & field ops | Business, finance & voice |
|---|---|---|
| Inventory, retail-store and fleet operations | OHS/quality, construction and agriculture | Billing, repairs, HR, service, events, finance and Aokie |

<details>
<summary><strong>Browse the bundled business pack families</strong></summary>

| App | Category | What it runs |
|---|---|---|
| Plumbing & Trades Field Service | Trades & Field Service | Customers → jobs → site visits → invoices → parts |
| Mechanic Workshop Manager | Trades & Field Service | Customers → vehicles → job cards → parts → invoices |
| Property Maintenance & Handyman | Trades & Field Service | Properties → tenants → requests → work orders → inspections |
| CleanShift — Cleaning Scheduler | Trades & Field Service | Clients → teams → jobs → quality checks → supplies → issues |
| PawRoute — Dog Walking & Pet Care | Trades & Field Service | Clients → pets → bookings → visits → incidents → care notes |
| BrewDesk — Cafe & Barista Ops | Hospitality & Food | Orders → barista queue → menu → stock → roster → daily close |
| GrillStack — Burger Command Center | Hospitality & Food | Orders → kitchen pass → prep → stock → shifts → close |
| PassMaster — Restaurant Service | Hospitality & Food | Reservations → tables → orders → kitchen tickets → shift close |
| CaterCraft — Catering & Events | Hospitality & Food | Clients → packages → events → production → deliveries |
| StayReady — Short-Stay Turnover | Hospitality & Food | Properties → bookings → turnovers → inspections → supplies |
| Hair Salon & Beauty Studio | Beauty, Health & Fitness | Clients → services → stylists → appointments → product sales |
| FitStudio — Training & Coaching | Beauty, Health & Fitness | Clients → trainers → sessions → assessments → payments |
| Clinic Appointment & Intake | Beauty, Health & Fitness | Patients → providers → requests → intake → follow-ups |
| Inventory & Purchase Orders | Retail & Operations | Products → suppliers → purchase orders → stock movements |
| CounterFlow — Retail Store Ops | Retail & Operations | Products → suppliers → stock → tasks → returns |
| FleetFlow — Fleet & Driver Log | Retail & Operations | Vehicles → drivers → trips → fuel → maintenance → incidents |
| OHS & Quality Management | Field Ops & Compliance | Incidents → hazards → audits → corrective actions → NCRs |
| SitePulse — Construction Site Diary | Field Ops & Compliance | Projects → diaries → deliveries → defects → variations |
| AgriLog — Farm Jobs & Harvest | Field Ops & Compliance | Paddocks → jobs → harvests → chemicals → machinery |
| VenueOps — Venue Hire & Bookings | Bookings & Education | Spaces → hirers → bookings → setups → payments → incidents |
| TutorTrack — Tutoring & Lessons | Bookings & Education | Students → tutors → lessons → progress → invoices |
| Event Management | Bookings & Education | Registration → speakers → vendors → volunteers → feedback |
| Job & Invoice Management | Billing & Business | Clients → jobs → quotes → invoices → payments |
| RepairBench — Device Repair Shop | Billing & Business | Customers → devices → repairs → parts → sign-off → pickup |
| HR & People Management | Billing & Business | Recruitment → onboarding → leave → reviews → training → exits |
| Customer Service | Billing & Business | Tickets → bugs → requests → refunds → escalations → knowledge |
| Finance OS (US) | Finance | RIA/broker-dealer onboarding, compliance and advisory |
| Finance OS (AU) | Finance | AFSL advice, Best Interest Duty, super and AUSTRAC workflows |
| Aokie Receptionist | AI & Voice | Calls → transcript turns → callers → requests → follow-ups |

</details>

---

## Start in the way that suits you

| Path | Best for | Start here |
|---|---|---|
| **Explore** | Seeing complete apps before creating an account | [Open the populated live demo](https://formlogic.com/#live-demo) |
| **Hosted** | Getting started without managing infrastructure | [Create an account](https://formlogic.com/signup)—free access with bring-your-own AI |
| **Self-hosted** | Keeping the full deployment on infrastructure you control | Use the assisted installer below |
| **Desktop + Aokie** | Local AI, devices, headless flows and phone calls | [Follow the Aokie setup guide](https://formlogic.com/aokie) |

FormLogic defaults to **free access**. Payments are **off by default**. Administrators can enable an optional Supporter plan and edit its name, description and price; the default is **$5 USD per 30 days**, prepaid with no automatic renewal. Free access continues independently of support payments. [Plan configuration](docs/FREE_PLANS_AND_AI_SETUP.md)

## Self-host FormLogic

### Install a packaged release

For a production site, follow the [public folder installation guide](docs/PUBLIC_FOLDER.md).
Verify the built release ZIP and extract it outside the web root. From the extracted directory,
prepare a new site with the optional browser installer.

```sh
php api/bin/install-public.php /srv/formlogic --wizard
```

Serve only `/srv/formlogic/public` and keep `/srv/formlogic/api` private. The guide covers the
generated Apache configuration, PHP access and removal of the wizard. Existing flat sites can
keep their layout. Both layouts use the same ZIP in [Admin → Updates](docs/UPGRADING.md).

### Requirements

| Requirement | Version / notes |
|---|---|
| PHP | 8.2+ with `pdo_mysql`, `pdo_sqlite`, `sqlite3`, `mbstring`, `json`, `openssl` and `fileinfo` |
| MySQL | 8.0+ |
| Node.js | 24.19.0 LTS recommended (pinned in `.node-version`); supported: 22.22.2+ (22.x), 24.15.0+ (24.x), or 26+ |
| Composer | Any recent release |

Node.js builds the web client. Native app hosting runs on `softn-runner`, which a Softn release from v0.0.26 carries for Linux and Windows x86-64: the app's logic in the ZIPP VM under wasmtime, its SQLite migrations and requests, with no Node on the server. With an older release, on another platform, or with `FORMLOGIC_NATIVE_RUNNER=node`, Softn's trusted Node host runs them instead, and the server needs Node. Standard form scripts and named hosted actions use their packaged sandbox launcher. Native hosting also needs PDO SQLite, prepared backend modules and the generated Softn browser runtime and editor assets. Updating an installed native app also needs the `sqlite3` PHP extension: a failed update restores the app's database through SQLite's backup API, and an update is refused, with nothing changed, on a host without it. A first install, serving an app and restoring an account backup do not need it. The native preflight reports a missing `sqlite3` as a warning, shown in the app's native panel, and does not block publishing.

The frontend test suite uses jsdom 31. Node 20 and older Node 22/24 releases cannot run it. Check `node --version` before `npm ci`; use the version in `.node-version` for the same environment as the manual build and release checks. The release installer separately reports the server Node minimum from `api/resources/softn-native/host-protocol.json` and prepares `api/storage/native-apps`. Native hosting remains optional for forms-only installations; before publishing a native app, run its native panel preflight to verify the actual worker, SQLite and storage capabilities.

### Assisted CLI install from source

```bash
git clone git@github.com:f2i-com/formlogic.com.git

cd formlogic.com/formlogic
bash install.sh
```

The installer creates environment files, generates security keys, prepares the database and builds the web client. It runs `npm ci` and fetches the app runtime and guide assets. To use the SoftN release recorded in this checkout, run `SOFTN_RELEASE=v0.0.72 bash install.sh`.

### Browser installer for a local checkout

On a local development server, open the wizard at the checkout path.

```text
http://localhost/<your-folder>/formlogic/install.php
```

A first install opens at the server's own `localhost` address, as above. To install over the network (a remote server, or one behind a proxy or tunnel), set `INSTALL_TOKEN` to a long random secret in the server environment (`SetEnv INSTALL_TOKEN <secret>` in the web-root `.htaccess`) and open `install.php?token=<secret>`: whoever finishes the wizard owns the site.

> [!WARNING]
> Delete `install.php` after setup. For a production release, serve only the site's `public/` folder over HTTPS and route API requests to `api/public/index.php`.

For manual development setup, production web-server examples, environment variables, tests and troubleshooting, see [formlogic/README.md](formlogic/README.md) and [DEPLOYMENT.md](DEPLOYMENT.md).

### Install the portable app host

For a manual build, run these commands from `formlogic/ui` after installing the [required tools](#requirements).

```sh
npm ci
node ../../scripts/fetch-softn-release.mjs
npm run build
```

The fetch script defaults to the latest SoftN release. It checks the archive, manifest, ZIPP engine, protocols and adapter before installing the browser runtime, editors and native backend modules. These generated files stay out of Git. Include them in the deployment.

- Use `SOFTN_RELEASE=v0.0.72` to select the version in the [compatibility manifest](docs/ecosystem/compatibility-manifest.json).
- Run `node ../../scripts/fetch-softn-release.mjs --check` to verify an installation offline.
- See [SoftN releases](docs/ecosystem/SOFTN_RELEASE.md) for frozen CI installs, adapter updates and local builds. The [hosted apps guide](docs/HOSTED_APPS.md) covers actions, SQLite storage, headers and backups.

The optional [bot.computer guide](DEPLOYMENT.md#optional-interactive-guide) runs in the browser. The build verifies the bot.computer v1.7.0 SDK and fetches the pinned TTS v1.8.0 engine and neural voice model. Visitors only load the guide when they open it. Deploy `dist/bot/` with the UI.

For local development, Vite keeps requests on `/api` and proxies to `http://127.0.0.1:8080`. Set `VITE_API_PROXY_TARGET` to change that target.

## Under the hood

| Layer | Technology |
|---|---|
| Web client | React 19, TypeScript, Vite 8, Tailwind CSS 4, Zustand, React Router and Recharts |
| Builder & flows | dnd-kit, XYFlow, Monaco, ZIPP WASM and Web Workers |
| API | PHP 8.2+, Slim 4, PHP-DI and Monolog |
| Data | MySQL for platform metadata, SQLite response databases per form and a separate SQLite database per hosted app |
| Portable apps | Web interfaces and client logic, a sandboxed host frame and private backend actions |
| Sandboxed scripting | ZIPP in a browser worker and a bounded server sandbox, including hosted `.logic` actions |
| Desktop | Tauri v2 and Rust; Windows UI plus a headless runtime |
| Aokie | Rust, WinUSB, Bluetooth HFP/SCO/MAP, ONNX speech and a versioned JSON-RPC plugin contract |
| Authentication | HttpOnly signed sessions, scoped API keys, OAuth/MCP tokens and optional TOTP MFA |

```text
formlogic.com/
├── formlogic/
│   ├── backend/          PHP/Slim API, workers, migrations and storage
│   ├── ui/               React builder, app runtime, dashboards and flows
│   └── native-runtime/   Signed-manifest native application shell
├── docs/                 Architecture, API, MCP, pack and operations docs
└── DEPLOYMENT.md         Production deployment and recovery guide

oaiy.com/                 Desktop services, providers, plugin host and flow runner
softn.com/                Shared app engine, builder and FormLogic host

aokie.com/
├── crates/aokie-plugin/      OAIY plugin and durable event bridge
├── crates/aokie-bluetooth/   HFP/SCO/MAP/PBAP radio runtime
├── crates/aokie-dongle/      Dongle discovery and guarded driver management
├── crates/aokie-ai/          Local ONNX speech runtimes
└── docs/                     Architecture, hardware and frozen contracts
```

## Quality and security gates

Automatic push, pull request and scheduled checks are paused. Run checks locally or start a manual workflow in GitHub Actions. Packaging still runs release verification. After [developer setup](formlogic/README.md), start in the repository root.

```bash
# Backend
cd formlogic/backend
composer test
composer analyse

# Frontend
cd ../ui
npm test
npm run lint
npm run typecheck:test
npm run build
npx playwright install chromium
npm run test:ui
```

The [full end-to-end suite](formlogic/README.md#end-to-end-playwright) also needs the API, a disposable database and seeded demo data.

OAIY and Aokie maintain separate Rust and Windows checks. From the Aokie repository, run the following commands.

```bash
cargo test --workspace
cargo check -p aokie-plugin --features voice
cargo clippy --workspace --all-targets
```

Security controls include server-enforced RBAC, HttpOnly session cookies, CSRF protection, endpoint-specific rate limits, optional TOTP MFA, optional encryption at rest (`DATA_ENCRYPTION_KEY`) and sealed nightly backups (`BACKUP_PUBLIC_KEY`), sandboxed user code, SSRF-guarded outbound requests, custom-screen no-egress CSP, signed packages/manifests and a hash-chained audit log. The authenticated **Doctor** view checks critical production dependencies, workers, encryption, backup status and dual-store consistency after a deploy or restore.

<details>
<summary><strong>Current beta boundaries</strong></summary>

- The hosted service is in public beta.
- The paired desktop (OAIY) runs on Windows, Linux and Macs with Apple silicon; the web app works across modern browsers.
- Aokie is a Windows hardware beta and only catalogued Bluetooth dongles are supported.
- Aokie auto-answer defaults off and must be explicitly enabled.
- Local models are the default Aokie path; configured remote providers receive the data required for their request.
- Aokie records appointment requests for confirmation unless you deliberately build a flow that performs the final booking.
- Desktop/Aokie Windows release artifacts may trigger SmartScreen until production code signing is completed.
- The Aokie plugin emits SMS records and can send messages; it should not yet be presented as a full mirrored phone inbox.

</details>

## Documentation

| Guide | What it covers |
|---|---|
| [Workspace guide](https://formlogic.com/docs#workspace) | Navigation, keyboard shortcuts, forms, responses and automations |
| [Screenshot guide](docs/images/README.md) | Reproduce the product previews with fictional records |
| [Documentation index](docs/README.md) | Current guides, task-based entry points and historical design references |
| [Developer setup](formlogic/README.md) | Local development, environment variables, tests and web-server configuration |
| [Deployment](DEPLOYMENT.md) | Production checklist, backups, workers, health checks and recovery |
| [External API](docs/API.md) | Scoped API keys and the REST endpoint reference |
| [MCP](docs/MCP.md) | Connecting your own AI with scoped access |
| [FormLogic Flows](docs/FORMLOGIC_FLOWS.md) | Graph contract, bindings, execution and run history |
| [Desktop pairing (historical)](docs/FORMLOGIC_DESKTOP.md) | How the paired-desktop contract was designed; the app itself is now OAIY |
| [Custom app platform](docs/CUSTOM_APP_PLATFORM.md) | App logic, custom screens, SDK, connectors and domains |
| [Connected apps](docs/CONNECTED_APPS.md) | Portable dashboards, sharing forms, Aokie integration and MCP setup |
| [Hosted apps](docs/HOSTED_APPS.md) | Editable web apps, private `.logic` actions, SQLite storage and deployment |
| [AI setup and plans](docs/FREE_PLANS_AND_AI_SETUP.md) | Bring-your-own AI, optional support and administrator controls |
| [Package format](docs/PACK_FORMAT.md) | Signed `.formlogic` packages, manifests and trust |
| [Native runtime](docs/NATIVE_RUNTIME_TAURI.md) | Deep links, signed manifests, connectors and offline queue |
| [Aokie operations](docs/AOKIE_OPERATIONS.md) | Desktop stack, deployment, diagnostics and event recovery |
| [Aokie troubleshooting](docs/AOKIE_TROUBLESHOOTING.md) | Concrete call, audio, flow and hardware failure modes |

## License

FormLogic is **proprietary, source-available software**—it is not open source. Subject to the full [LICENSE](LICENSE), you may self-host it, use it for free and modify it for your own use, including to run your own for-profit business. You may not resell FormLogic, offer it as a competing paid/hosted service or charge others to run it without a commercial licence.

Aokie is also proprietary and versioned separately in the [Aokie repository](https://github.com/f2i-com/aokie.com).

---

<p align="center">
  <strong>Your forms, apps, data and automations, connected.</strong>
</p>

<p align="center">
  <a href="https://formlogic.com/">FormLogic.com</a>
  ·
  <a href="https://formlogic.com/docs">Documentation</a>
  ·
  <a href="mailto:hello@formlogic.com">hello@formlogic.com</a>
</p>
