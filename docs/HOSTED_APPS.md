# Hosted apps and private backend actions

[Documentation home](../README.md) · [Connected dashboards and Aokie](CONNECTED_APPS.md) ·
[AI setup](FREE_PLANS_AND_AI_SETUP.md) · [MCP tools](MCP.md)

App Studio → Screens → **App hosting** hosts a text app bundle with private `.logic` actions and a separate SQLite database. The starter is a working team notes app. Edit the interface and actions, publish the project, then open Preview or `/app/<slug>/project`. Publishing a project does not change the parent app's publication status: members need an active membership and a published app. Owners can preview drafts.

<a id="softn-apps"></a>
## Web apps

A web app can have its own pages, private backend and SQLite database. Choose
**Apps → Create app → Web starter** to edit a Vanilla JS, React or Vue starter, or
describe the app in AI Studio. To bring a JavaScript, React or Vue app, choose
**Apps → Import an app** and upload a ZIP with the browser-ready files. An editable
project ZIP can also include the original source and a private backend. New apps
start with members-only access. An external AI can also create and edit a project
using the [web app tools over MCP](MCP.md#web-apps-over-mcp).

### Host a web app and add a custom API

1. Open **Apps → Import**, choose the app’s project ZIP and select **Create from this file**. The **Edit** tab opens the app as its owner. If you have a second complete bundle of the same app containing its backend, attach that bundle during import. An existing SQLite database and its original key file can be selected separately when bringing data from another host.
2. For a browser-only app, open **Data → Write a custom API**. FormLogic opens the handler for `GET /api/status` in the source editor. It returns `{"status":"ok"}`. Choose **Save changes** on a draft app to install it. For an app that already has a backend, open **Edit → Edit the source code** to change its handlers.
3. Open **API**, select the installed route and use **Try it** to call it as the owner. To store shared records, add a SQL file under `server/migrations/`, list it in `server.database.migrations` in `manifest.json`, and use `softn.sql` inside the handler. Give each new migration a filename that sorts after the existing ones. The **Data** tab shows the installed tables and rows.
4. In **Settings**, choose who can open the app. Select **Publish**, then open the app’s address in another browser session to check the visitor experience. For subsequent edits to a live app, **Publish changes** installs the new routes and handlers. The **API** tab tests the installed version. A refused update keeps the previous version running.

Vanilla JS, React and Vue apps can call the route from an app module using `softn:api`.

```js
import { api } from 'softn:api';

export async function getStatus() {
  const response = await api.fetch('/api/status');
  if (!response.ok) throw new Error('Status request failed (' + response.status + ')');
  return response.json();
}
```

The handler runs on FormLogic. A visitor receives the app’s response and client files. The private handler, SQL migrations and database stay on the server.

### Supported bundles

An editable app ZIP can be uploaded, with a backend of its own or none:

- **No backend** (no `server` block in `manifest.json`): it runs in the
  member's browser alone. Nothing starts a runner for it and it has no database here, so what it
  saves stays in each visitor's browser and the **Data** tab says so. Its media are served to its
  page. Its seed data (the `.xdb` files `manifest.files.xdb` names) is kept with it, downloaded
  with it, and added to each visitor's copy before the app first draws (SoftN v0.0.28 on): once
  per record, never over a record the visitor has, and a seed record they removed stays removed.
  What a member saves stays through a session ending, in every tab and across renames of the app;
  signing out or deleting the account is what erases it, so a shared computer needs a sign-out.
  Another account never reads it. Changing who can use the app starts everyone from empty.
  Browser storage is the browser's IndexedDB (FormLogic v0.1.24 on, SoftN v0.0.33's frame): up to
  4 MB per collection, 32 MB and 1,000 keys per app, so a game's saves fit. Where a browser has no
  IndexedDB it is localStorage, at about 30,000 characters per collection (256 KB and 200 keys per
  app). A larger seed is skipped with a console warning naming it, and the app opens with the rest. It
  needs no runtime on the server: a server without the native runtime installs, publishes and
  restores it. A later version may add a backend; once a backend's migrations have run, a version
  without its `server` block is refused.
- **A backend of its own**: a `server` block with `"requires": {"apiVersion": 1, "capabilities":
  [...]}`, an `entry` under `server/` ending in `.logic`, and `"database": {"kind":
  "private-sqlite"}`. A backend written for another SoftN host (routes and an entry, nothing
  more) is refused as the file is chosen, before any app is made, with what it needs.
- **No `id`** in the manifest (SoftN makes it optional): the app runs under one named after it,
  `formlogic.app.<app id>`, as the starter does. The runner's copy of the manifest carries it; the
  project as stored and downloaded is exactly what was uploaded, so uploading the same file again
  is an update of the same app.

The name is optional: an uploaded app keeps its own (the manifest's `name`, else the file's).
The file is read as soon as it is chosen, or dropped anywhere on the form, so what it is (and any
reason it cannot be hosted, file by file) shows before anything is created. Media go under
`assets/` and can be pictures (PNG, JPEG, GIF, WebP, AVIF, ICO, BMP, SVG, HDR, EXR), sound (MP3,
WAV, Ogg, Opus, AAC, FLAC, M4A), video (MP4, WebM), fonts (WOFF, WOFF2, TTF, OTF), 3D models (glTF,
GLB and its `.bin`, OBJ, STL, FBX), and WGSL shaders, text and Markdown: what SoftN's frame serves
an app's page (v0.0.28 on), which can also `fetch` them. Scene3D draws a model from them from
SoftN v0.0.30 (before it, it refused the frame's `data:` URLs as "Unsafe model URL"). WebAssembly
modules (`.wasm`) are media too from SoftN v0.0.41, which runs each in a worker of its own that
reaches nothing of the page or the network (`softn.wasm.*` from the app's logic, `<WasmApp>` for a
program that draws).

**Apps an app nests.** A web app's page (`engine: 2`, an HTML page as its `main`) can run another
SoftN app it carries, in a box of the page: `<softn-app src="/assets/widgets/clock.softn">`. Here
the archive is a media file like the others: a `.softn` under `assets/`, kept byte for byte, held to
32 MB a file and to the app's 64 MB in all and 1,000 media files, sent to the page in its media pack,
downloaded with the app and brought back as it was. It is never a source file and the server never
unpacks or runs it; nor is one kept anywhere but `assets/` (one beside the page, `widgets/clock.softn`,
is refused with where to move it; one in `server/`, `backend/` or `private/` is refused). The frame
puts every media file in the archive SoftN's container opens, under its own path, so the page names
it by that path (from the root, `/assets/…`, or relative to the page). SoftN runs the nested app in
a Worker and engine of its own and decides what it may do: no more than the app around it was
allowed, nothing kept between visits (what it stores lasts as long as the page), three deep, eight
to a page and sixteen in all. A file it saves (in an app allowed **Files on this device**) is asked
about in the app's own bar, and it has no
`softn.backend.call` of its own, so FormLogic's wallet, listening and offers are the outer app's.
Frames of other sites (`<iframe>`) stay off in an app hosted here. This FormLogic pins SoftN
v0.0.52, whose frame is handed such an archive with the app's media but runs none: nesting needs
the SoftN release after it. An archive named `.zip` is not kept as an app.

Source files include `.html` and classic `.ui` pages, `.js`, `.mjs`, `.jsx`, `.vue`, `.ts`, `.logic`, `.py`, CSS, JSON and `.xdb` seed data. Studio and Builder keep original JSX and Vue components alongside their generated JavaScript. Save component edits in either editor to update both files. A custom backend uses `server/*.logic` handlers and `server/migrations/*.sql`. Source file extensions are lowercase, filenames cannot contain two consecutive dots, and `apiVersion` must be the integer `1`.

The owner manages it at `/apps/<id>/web`, a page of six sections, each at its own address so a
link or the back button lands where it was. The page itself is the **Overview**: whether the app
is live and at which version, its addresses, how much data it holds and who can use it. It starts
nothing, so looking over many apps runs none of them. **Data** (`…/web/data/<table>/<view>`) is
the data manager described below; **Members** (`…/web/members`, the owner alone) lists the
people who can use the app, invites others, approves or removes them, and sets how people join
(self-registration, approval, the role a new member gets): the same panels App Studio's Users &
roles step has, here on the app's own page, where the Overview's "Members" and the Settings'
"Who can use it" lead (roles themselves are still edited in App Studio);
**Edit** (`…/web/edit`) previews the app at desktop or phone
width and changes it with AI Studio, the Visual Builder, a new project ZIP or the source editor;
**Domains** (`…/web/domains`) holds whether it opens at the app's address, and its own domains;
**Settings** (`…/web/settings`, with `#settings-…` for each panel) chooses who can use it and what
it may do. The apps list (`/apps`) is one table of every app with the same facts beside each
(`GET /api/apps/summary`: the installed version, who can use it, the database's size, the connected
domain), with filters for kind and status. While the app is unpublished, a change returned from an editor is
installed at once; once it is published, changes wait as a draft (kept in this browser) until
**Publish changes**. App Studio's checklist counts a form-less app's database tables as its data, so it does not ask for a form first.

**The data manager** (the Data section, `components/data`) is the owner's view of the app's SQLite
database, in the manner of phpMyAdmin and more compact. The tables are listed on the left with
their row counts; a table opens in one of four views. *Browse* sorts by a column, searches every
shown column, filters (`is`, `contains`, `starts with`, greater and less, empty), pages 25 to 250
rows at a time and says how many rows match; a cell is edited in place (the row is read first for
its whole value and its revision, and the save is refused if the row changed meanwhile), rows are
ticked and deleted together, and a foreign-key value leads to the row it points at. A row opens
from its key, beside the grid, with the whole of every value, the rows it links to and the tables
that use it. What Browse shows (the search, the filters, the order, the page and the open row) is
held in the address's query, so a reload, Back and a copied link return to it. On a wide screen the
manager fills the page's height and its table list and rows scroll inside it, with the pager always
in view; columns keep the width of what they hold and sit together at the left. On a phone each
row is a card (a summary, which opens out to every column with an Edit beside each value) and a row
opens as a sheet over the page. The app's page is one place to the router (`lib/pagePlace`): it
stays mounted from section to section and from table to table, so an unsaved draft and the table
list keep their state, and only what changed is asked of the server. *Structure*
lists columns, indexes and the tables that point here; it is read-only, because a table's shape
comes from the app's own migrations. *Export* downloads a table, or the rows that match, as CSV or
JSON, and every table as one JSON file. *Import* brings the data from where the app ran before.
Columns that look like credentials (`NativeRecordStore::hidden()`) are never shown, searched,
sorted, filtered or exported; Structure names them and says their values are never shown. The
requests are `GET /api/apps/{id}/native/records` with `summary`, `table`, `limit`, `sort`, `dir`,
`q`, `filter`, `view=structure` and `export`, and `POST` with `deleteMany` beside the four record
actions; a caller that sends none of the new parameters gets the answers it got before.

**Files on this device** (Settings, the owner alone) decides whether the app may open the files a
person picks for it and save files they ask for, such as a saved game (SoftN's `files`
permission). **Off**, the default, grants nothing, as before. **Ask each person** shows a FormLogic
prompt before the app opens: **Allow** is remembered on that device (for a members' app, for that
member); **Not now** opens the app
without files and asks again on another visit. **Allowed without asking** is for an app the owner
knows: nobody is asked. The app's own `permission.json` asking for files is not enough: the owner's
choice is the grant (`settings.softnFiles`, `ask` or `allow`). Only a granted app's frame may
download (`sandbox="allow-scripts allow-downloads"`); it still never sees anything on the device but
what the person picks. SoftN v0.0.33's frame reads the grant; an older one grants nothing.

**Listening** and **Apps it makes** (Settings, the owner alone) are two more such choices, each off
until the owner turns it on: whether FormLogic's page may listen to a person for the app and give it
their words (`settings.softnListen`), and whether the app may offer the person an app it made, to
add to their own (`settings.softnApps`). Both are described under
[Listening, and offering an app](#listening-and-offering-an-app).

**Look and sharing** (Settings, the owner alone) is how the app looks before it opens and wherever it
is shared (`settings.softnLook`, AppLookService):

- **Icon**: in the tab, on a home screen and once installed. One of the app's own images; the
  default is its manifest's `icon`. A PNG, JPEG, GIF or WebP is drawn at 32, 180, 192 and 512 pixels
  (and a 512 maskable one on the loading background), so a square PNG of 512 or more suits it best.
  An SVG is used as it is, in tabs and installed apps: not by Apple's home screen or link previews,
  and served with a CSP sandbox so nothing in it runs at this site's address.
- **Share image** and **description**: what a link to the app shows. The image is fitted into
  1200 × 630 on the loading background; the description defaults to the manifest's.
- **Loading background** and **wheel**: the loading screen, a wheel and no words, from the moment
  the page opens until the app's first page is drawn (the frame says so from SoftN v0.0.34; an older
  frame is uncovered as soon as it starts). A browser that has opened the app before starts on them
  at once. An installed app's splash uses the background too.
- **Browser bar colour**: `settings.pwaThemeColor`, as for other apps.

The workspace shows the same icon wherever it lists the app (the apps table and cards, Home, the
sidebar, the app's own page header): `GET /api/apps` and `GET /api/apps/{id}` name it on a SoftN
app as `lookIcon` (`{ kind: 'raster' | 'svg', version }`, AppLookService::listIcon), for its owner
and for a member alike, and the page asks for `icon-192.png` or `icon.svg` at that version. An app
with no icon of its own carries no `lookIcon` and shows its initial. What a list is told is kept
beside the media pack for the project as installed and the owner's choices as they are, so listing
many apps reads one small file for each, not each app's source; an icon later found to be one the
server cannot draw stops being named, as the look stops naming it.

The images are served at `/api/app/{slug}/look/{name}` (`icon-32.png`, `icon-180.png`,
`icon-192.png`, `icon-512.png`, `icon-512-maskable.png`, `share.png`, `icon.svg`) to everyone the
app's manifest is for, a draft's to its owner alone; each is drawn once, without GD sent as the
original, and kept beside the media pack until the app changes. The app installs as itself from
`/app/<slug>` and from its own domain: the page names the app's manifest, which lists its own icons
and none of FormLogic's when the icon is raster. A link to `/app/<slug>` or to the domain's root,
fetched by a link-preview service (Facebook and Messenger, X, Slack, Discord, LinkedIn, WhatsApp,
Telegram, Skype, Reddit, Pinterest, Mastodon, Bluesky, Embedly, iframely), gets a page with the app's
name, description and image (AppLookController::sharePage), for a published app only and never
cached; people, and search engines, which run the page, get the app as always. The web server sends
those services there: `ui/public/.htaccess` on Apache, `ci/router.php` for PHP's own server, and on
nginx the same rule in the example in `formlogic/README.md`.

On the app's own domain the page carries the app's name from the first moment, never FormLogic's:
in the tab, as an iPhone names a home-screen icon, in the description and the titles a search engine
reads, with the domain's manifest. Three things put it there (`ui/src/lib/domainHead.ts`):

- **The backend writes it into the root page** (AppLookController::sitePage), for a first visit and
  a search engine, where the domain opens a published SoftN app at its root. The bundled
  `.htaccess` and `ci/router.php` send the root there for everyone (GET and HEAD, once `api/.env`
  exists); the rest of the site stays a file. Anywhere else the page is the file as it is, under
  the same headers, and maintenance mode lets it through. On nginx the root stays a file: a first
  visit is named a moment later, once the page has asked who the domain is.
- **`public/domain-head.js`**, before anything else on the page runs, names it from what this
  browser last heard of the domain: a reload, a page the service worker answers from its copy, an
  installed app opening.
- **The page** names it once the domain's answer comes, on a first visit to any other path.

Each keeps the site's own value beside what it gives (`data-fl-original`, `data-fl-applied`), and a
page of the domain that isn't the app's (the legal pages, a form) gets FormLogic's back.

**Adding an API backend.** An app with none (all its pages run in the visitor's browser) gets one
from its Data section (AddBackendPanel, lib/softnBackend), installed as its next version, or kept in the
draft for the owner to publish once the app is live:

- **Design its database**: the database designer (components/design, lib/databaseDesign), full
  screen at `…/web/data?design=diagram` (or `=mermaid`; the older `=steps` opens the diagram).
  It is an entity-relationship diagram maker that starts empty: nothing is predetermined and no
  example is offered. On the diagram (React Flow, laid out by Dagre: a crow's foot at the table
  with many rows, a bar at the one each belongs to, a ring for one that is optional; top to bottom
  on a phone, and a list view at any width) the owner adds tables (a new one opens with its name
  ready to type over), the details of each (in the table's panel, a sheet on a phone, or straight
  on a selected card: a column each, text, long text, whole number, number, yes or no, date, date
  and time, email address, web address, one of a list; required, no two the same, a default), how
  they are connected (drawn from one card to another, or said in the panel: each order belongs to
  one customer; or two tables with many of each other, which adds a table that joins them, each
  pair once), and what the app's page may do with each (read, add, change, remove).
  - **Paste SQL** (lib/sqlSchema) reads a schema made elsewhere, pasted or from a `.sql` file: the
    CREATE TABLE statements of MySQL and MariaDB (mysqldump, with its `/*!…*/` lines), SQL Server
    (Management Studio's scripts: `[brackets]`, `dbo.`, `IDENTITY`, `GO`, defaults and keys added
    by `ALTER TABLE … ADD CONSTRAINT`) and SQLite, with the `CREATE UNIQUE INDEX` that follow them.
    A table's whole-number key becomes its id, each single-column foreign key a connection (its ON
    DELETE kept), each column a detail of the kind its type is (`TINYINT(1)`, `BIT` and a SQLite
    `CHECK (x IN (0, 1))` are yes or no; `ENUM` and `CHECK (x IN ('a', 'b'))` one of a list; a
    created-at column with a clock default is the table's `created_at`). What a design cannot hold
    is said, never dropped without a word: binary columns, computed columns, defaults the database
    works out, keys or connections of several columns, and every statement passed over. It is
    added to the design (a name taken is renamed) or takes its place.
  - **Mermaid** (lib/mermaidErd) shows the same design as Mermaid's `erDiagram`, to copy, and reads
    one written there or pasted (from Mermaid's own editor, or an AI) as the design, at each edit;
    one that cannot be read is said by line and changes nothing. Types are the designer's kinds or
    SQL's; `PK` is the id, `UK` no two the same, `FK` a connection's column, and a comment says
    what Mermaid cannot (`"required; default: new; one of: new, paid"`). A relationship with many
    at one end is a connection from that end; many at both adds a table that joins them. What
    removing a row does, and each pair kept once, are kept from the design it was written from.
  - **Review and create** lists what is left to fix (each opening its table), what the page may do
    with each table, the routes and what is written, then makes it. The design is kept in the
    browser (`formlogic:database-design:<appId>`) until the backend is installed: one that only
    went into a live app's draft stays, so discarding the draft loses nothing. What is made:
  `server/migrations/001.sql` (CREATE TABLE and CREATE INDEX only; checks for yes/no, lists, email,
  web addresses and dates that call only `like` and `glob`; `created_at` with
  `DEFAULT (datetime('now'))`; each connection a REFERENCES with ON DELETE CASCADE, SET NULL or
  RESTRICT as the owner chose, and an index), `server/main.logic` (per table, `GET /api/<table>` —
  newest first, `?limit=`/`?offset=` with a page no longer than one answer of the runner can carry
  (2 MiB, so fewer rows for a table of long texts), `?id=` for one, `?<connection>=` for those of
  one row — and POST, PUT and DELETE at the same path, each checking what it is sent (numbers
  within what SQLite keeps exactly), every row a write names, every value that must be unique, and
  anything a removal would break, there or down the connections it removes with it, before it
  writes, since a statement that fails answers 500), and the routes in the manifest, called at
  `https://app.example` (added to `config.server.allowedOrigins`, which this host routes to the
  app's own backend). A new table's API is everything in an app only invited members open, reading
  and adding in one anyone may. Later changes are the source editor's or AI Studio's: the designer
  makes a backend once, and does not read one back.
- **Add its backend from a file**: for an app built in two halves, as Coffee.Dating's hosting was (a
  public app ZIP with the page alone, and a private bundle with its `server/` folder): the
  other file's server block, its `server/` folder (never the old host's `private/`, which may hold
  its key), the origins its page calls them at and the settings its backend reads (`config.app`,
  which the page can read too) are added; the page, its media and its own settings stay. The app
  keeps the page's `id`, or takes the file's where the page names none; a file of another app is
  refused. The same is offered when adding an app from a file that has no backend ("Add its
  backend"), and the merged app is checked against this host's limits before anything is created.


**Photos.** An app with the `photos` capability may give a route `upload: "photo"` (Coffee.Dating's
profile photos). The page sends the photo as a `data_url`; the server redraws it as SoftN's own hosts
do (Support/PhotoSanitizer, after apps/softn-host-php/runtime/photos.php): a still JPEG, PNG or WebP
of at most 4 MB and 16 megapixels, 32 to 8,192 pixels a side, read from its bytes, turned as its EXIF
says, transparency painted white, written again as a 960-pixel JPEG and a 240-pixel thumbnail with
none of the original's metadata. The backend gets `req.upload = {sanitized: true, image, thumbnail}`
and an empty body; a photo that is not taken reaches it as refused, and it answers `photo_rejected`.
`softn.config.photos` (and `/api/meta`) say whether this server can: PHP's GD with JPEG, PNG and WebP.
A photo route takes the body it and the app declare, up to 5,600,100 bytes; every other route the
2 MB it always had (NativeAppService::visitorRequest), and the page passes a request up to 6 MB to
its backend (HostedAppFrame), where every other call keeps its 32 KB; a plugin's page is held to its
2 MB as before. A photo is decoded only once its request holds a worker slot, so no more are decoded
at once than requests run. The app opens the picture through `softn.files`, so **Files on this
device** must be Allowed (or Ask) for its picker to work.


**Phone sign-in codes** (Settings, the owner alone, for an app whose manifest names a provider for
its codes; no other app shows the panel or its link). An app that signs people in with a code by
text names a provider in its manifest, `config.app.verificationProvider`; Coffee.Dating names
`"twilio-verify"`. SoftN leaves sending to the host's operator, and FormLogic is that operator here
through a plugin: the enabled plugin that provides that name sends the app's codes and checks them
(docs/PLUGINS.md, "Sign-in codes"; NativePhoneVerification, after Coffee.Dating's
operator/verify.mjs). For `twilio-verify` FormLogic ships **Sign-in codes by text (Twilio Verify)**
(`formlogic.twilio-verify`), which an administrator installs under Admin → Platform → Plugins. The
panel says which plugin sends the app's codes, or that no plugin on this site does and to ask the
administrator, and shows the settings that plugin asks the owner for: for Twilio, their own account
SID, Verify service SID and auth token. They are kept in the app's private folder, a secret sealed
with the site's data key where one is set, never shown again, and never given to the app's code, the
plugin's code, a page, a log or an answer: the site fills the token into the requests it makes for
the plugin, and only those to verify.twilio.com, the one host the token may be sent to (said beside
its field). Then:

- `POST /api/auth/send-code` runs the backend first with `req.context.verificationProvider` set, so
  its own limits (per number, per address, overall) stand before the owner's SMS bill; only a 202
  with a `challenge_id` (stored in `otp_challenges` as `queued` with `code_hash` `verify:pending`) is
  sent, and the challenge becomes `ready` with the provider's id for the code. A plugin or provider
  that cannot send fails the challenge (429 when it is busy, 503 otherwise); one replaced meanwhile
  is answered 409 `challenge_replaced`.
- `POST /api/auth/verify` counts the attempt on the challenge first (five at most), asks the
  plugin, and tells the backend its yes in `req.context.verification` (`challengeId`, `phone`,
  `sid`, `attempt`), which the backend checks against the challenge it stored. Only the plugin's
  word `approved` is a yes. An attempt on which no code was checked (the plugin, Twilio or the
  network failed, or every worker was busy: 503) is given back.
- Until a plugin that is on sends the app's codes and the owner has set it up, the request is
  refused before the backend is asked: "Sign-in messaging is not configured yet." A host
  configuration in development (never FormLogic's own) passes everything through, and the app
  shows its own codes.
- Where no plugin sends the app's codes any more (the plugin removed, or the app naming another
  provider) but details are still kept, the panel offers **Forget the kept details**, which removes
  every plugin's settings the app keeps. Turning the codes off removes the plugin's settings for the
  app; removing a plugin removes them from every app.
- An app whose owner set Twilio up before codes were a plugin's (FormLogic sent them itself then,
  from `private/verify.json`) keeps sending them: the first sign-in or visit to its settings, before
  any save of the owner's, moves the details into the Twilio plugin's settings, the token sealed
  again, and installs the plugin for the site if it is not installed (once: an administrator who
  removes it afterwards is not overruled, and a failed install is tried again an hour later at the
  soonest). A token that does not open where this runs (its data key missing or mistyped) is not
  moved and its file is kept, for a later request; settings the owner saved since win. A key file
  brought with the app's data (below) gives the plugin what it names from such a file, when the
  owner says to use it.

**Bringing data** (Import in the Data section, or "Bring its data too" when adding an app from an app ZIP).
An app moved from SoftN's own hosting brings its database (`private/data/application.sqlite`) and,
optionally, that host's `private/config.json`, for the key the data was kept under: of that file
only `keyHex`, `cryptoDomains` and the app id are taken (the id must be this app's), and, when the
owner says to use them, the settings the plugin that sends the app's sign-in codes takes from such a
file (its app settings' `importFrom`; both forms ask the server which plugin that is once the app
exists). The database is checked before anything changes:
SQLite's own file and check, no trigger, view or virtual table, no host table but the runner's
(`_migrations`, `_request_limits`, `_formlogic_record_events`, whose queued events are dropped), and
a migration ledger this version of the app lists, file for file. It is then installed as the app's
next version through the install journal (NativeAppService::importData): the app's database and
configuration are snapshotted first and put back if the app does not start on what came. Without the
key file the app keeps its own key: what the old host sealed or keyed (codes being sent at the move,
an outbox) will not read; Coffee.Dating's accounts, profiles and messages are not sealed. Stop the old
site before copying its database, so nothing is left in its write-ahead log.

Building with AI uses the person's default AI (Settings → AI). Where it cannot answer yet, the

page says why and offers **Use FormLogic Site AI** in one click when the operator offers Site AI,
beside connecting their own; the Visual Builder and uploads never need AI. The editor's own save
button takes FormLogic's name for it (**Save changes**, or **Keep changes** once the app is live),
so the two buttons agree.

## App AI, visitors and payments

A SoftN app's server can ask FormLogic's AI for pictures, picture edits and chat replies, and charge
its visitors small amounts from a prepaid balance. Visitors need no account. Nothing changes for an
app that does not ask: no cookie, no header, and `req.context` exactly as before.

### What an app declares

Two FormLogic-only sections of `manifest.json`, like a plugin's `formlogicPlugin`. FormLogic shows
them before the app is installed, holds them to these rules at install (AppFormlogicManifest), and
takes them out of the page's copy of the manifest.

```json
"formlogicAi": {
  "uses": ["pictures", "picture-edits", "chat"],
  "purpose": "Draws logos from a short brief, and talks them through.",
  "jobs": { "table": "ai_jobs", "deliver": "/api/site/ai/deliver" }
},
"formlogicPayments": {
  "purpose": "Pay 5¢ to download a logo.",
  "items": [ { "id": "download", "label": "Download a logo", "priceCents": 5 } ],
  "routes": [ "/api/download" ]
}
```

- `uses`: any of `pictures`, `picture-edits`, `chat` and `speech` (a line said aloud:
  [A line to say](#app-ai-asking-for-a-job)). `purpose`: one sentence (up to 200 characters) that
  the owner and the app's visitors are shown.
- `jobs.table`: the table the app's server writes its AI jobs into. `jobs.deliver`: the route
  FormLogic posts results to. It must be under `/api/site/` and declared as a POST route of the server.
- `jobs.parts` (optional): a second route, under the same rules and not the deliver route, for an
  answer passed on while it is still being made: a chat's reply as it is written, a line's sound as
  it is spoken ([Answers in parts](#app-ai-where-it-runs-and-what-the-app-is-delivered)). An app that
  names none is delivered whole answers alone.
- `items`: up to 20 things the app charges for, each with an id (lower-case letters, digits, `-` and
  `_`), a label and a price of 1 to 500 cents. `routes`: the POST routes that may ask for a charge.
- Both need the app's own backend (a `server` block).

**`/api/site/` is FormLogic's.** A page never calls a route under `/api/site/`, for any app: the
runtime answers 404 before the app's backend is asked. FormLogic itself calls them (App AI's
deliveries, a plugin's camera check).

### Visitors

An app that declares either section is given FormLogic's **visitors**: people with no account, known
by their browser.

- **The cookie.** The browser holds a secret in an HttpOnly cookie the server sets
  (`formlogic_visitor`: `HttpOnly; SameSite=Lax; Path=/api/`, 400 days, `Secure` where the site's
  cookies are, host-only). Script cannot read it, and Safari's seven-day sweep of script-written
  storage does not touch it. The runtime GET sets it, or renews its age, once a page load.
- **The marker.** It counts only on a request FormLogic's own page marked with
  `X-FormLogic-Visitor: 1`, from the site's origin or the app's own domain. A custom header needs
  CORS's preflight, so no other site can send it. FormLogic's CSRF check covers only requests with the
  sign-in cookie; this is the check for visitors.
- **The id.** Each app sees its own id for a browser (32 hex characters): the same browser cannot be
  followed from one app to another. The key that signs the cookie is the site's, kept in the database
  (`system_meta`), and is not derived from `JWT_SECRET`.
- **One browser, one origin.** The app at `/app/<slug>` and on its own domain are two visitors.
  Clearing cookies starts a new one.

What the app's backend sees (`req.context.formlogic`):

| Field | When |
|---|---|
| `appId` | always, for an app that declares either section |
| `userId`, `roleId` | a members-only app, as before |
| `visitor: {id}` | an application-access app, on a request FormLogic's page marked |
| `owner: true` | an application-access app, on a request from the app's owner while they are signed in to FormLogic; absent otherwise, never `false` |
| `addressKey` | every request from the app's page, for an app that declares either section: a member's, a visitor's, and one nobody marked; absent when the address is not known |
| `ai: {enabled, source, label, uses, perDay, usedToday, ipPerDay, ipUsedToday, chatInput, chatOutput, jobs, requester?, reason?}` | an app that declares `formlogicAi` |
| `ai: {delivery: true, requester}` | FormLogic delivering a result to the app's deliver route |
| `wallet: {available, balanceCents, currency, items, reason?}` | an app that declares `formlogicPayments` |
| `payment: {chargeId, item, amountCents, status, code?, balanceCents, alreadyPaid}` | a charge's second run (see [App payments](#app-payments-a-prepaid-balance-and-a-charge-in-two-runs)) |

**`ai.requester` is who is asking**, as App AI counts them: `u-<member id>` or `v-<visitor id>`, an
opaque id, the same for one person in one app on their own requests and on the delivery of their
jobs. It is absent when nobody is known (a request no FormLogic page marked). An app can keep it on
a job's row to know whose job a delivery is.

**`owner: true` is the app's owner, on an app anyone may open.** A public app has no members, so
without it the owner could not reach the app's own settings once the app is public. FormLogic says
it from the sign-in alone: the request carries the owner's FormLogic session, and, as every
signed-in request must, that session's CSRF token (a request with the sign-in cookie and no token is
refused before the app is asked anything). Nothing the page sends makes an owner: no header, no body
field. Nothing else of the owner is said: there is no `userId`, and who asks for AI and whose wallet
it is stay the browser's visitor, so an owner trying their own app is counted and charged as any
visitor is. A members' app does not get the field: there the owner is `roleId: "owner"`, as always.
An app that declares neither section gets no `formlogic` at all, for its owner as for anyone. An
owner who is signed out, or in another browser, is a visitor like any other: show them nothing an
owner sees, and let them sign in to FormLogic and come back.

**`addressKey` is the address a request came from, as the app may count it.** A visitor is a cookie:
clearing it, a private window, or a script that never keeps it makes a new visitor on every request,
so a limit counted per visitor alone bounds one honest browser and nothing else. For its own limits
(free rounds a day, stored designs, uploads) an app counts by `addressKey` as well, as FormLogic's AI
limits count by address.

- **What it is.** An opaque string of 32 hex characters: the same for every request from one address
  to this app, and different in every other app, as a visitor's id is, so an address cannot be
  followed from app to app. An IPv6 address counts by its /64, since one subscriber is handed a whole
  /64; an IPv4 address reported as IPv6 (`::ffff:…`) is that IPv4 address. It is a keyed hash, made
  with the site's key that signs visitors' cookies: the address itself is never given, and cannot be
  worked back from it.
- **When it is there.** On every request from the app's page: a member's, a visitor's, and one
  nobody marked, so the app can count or refuse those too. It is absent when FormLogic knows no
  address for the request, so an app can tell "no address" from an address: count such a request per
  visitor, or refuse it. FormLogic's own calls to `/api/site/` (a delivery) come from no visitor and
  carry none.
- **How long it lasts.** Nothing goes into it but the site's key, the app's id and the address, so it
  is the same tomorrow and next year. Only replacing the site's key (`system_meta`,
  `app_visitor_key`) changes it, and then every count kept by it starts again.
- **Nothing the page sends sets it**: no header, no body field. It is the connection's address as
  FormLogic reads it, so it is only as good as the site's `TRUSTED_PROXIES` setting: behind a proxy
  without it, every visitor has the proxy's key (see [Before going live](#before-going-live)).

**Decide "FormLogic member" by `userId`, not by `formlogic`.** An app that declares these sections
gets `req.context.formlogic` without a `userId` for its visitors. Coffee.Dating, which declares
neither, reads any `formlogic` it is given as a member, and so it is given none: its context stays
`{}`.

### App AI: asking for a job

The app's server inserts a row into its jobs table. FormLogic gives that one request a record-event
subscription for the table, so the insert is captured in the write's own transaction: a write that
rolls back (an exception, or an answer with `rollback: true`) asks for nothing. An answer of 400 or
500 **without** `rollback: true` still commits, and its job is taken.

| Column | Meaning |
|---|---|
| `id` | TEXT PRIMARY KEY, up to 100 characters: the job's id in deliveries |
| `kind` | `picture`, `edit`, `chat` or `speech`; it must be one of the app's `uses` |
| `prompt` | a picture or edit's prompt, up to 4,000 characters; a speech job's words to say, up to 300 |
| `size` | `512x512`, `768x768`, `1024x1024` (the default), `1024x768` or `768x1024` |
| `seed` | optional, 0 to 9007199254740991 (2^53 − 1); without one, the AI picks one and the delivery reports it |
| `reference` | an edit's picture: a PNG, JPEG or WebP data URL of at most 2 MB |
| `messages` | a chat job's JSON list of 1 to 24 `{role: system/user/assistant, content}`, up to as many characters as the site gives a chat job room for (16,000 to start with; below) |
| `max_output` | optional, a chat job's longest answer in tokens: a whole number, 1 or more (below) |
| `status` | optional and the app's own, but setting it to `cancelled` cancels the job (below) |

Other columns are the app's own. The model is never the app's choice: the owner or the
administrator pins it. FormLogic reads the whole row after the commit, once per event, checks it,
counts it and queues it.

**How much a chat job may hold.** All the messages of a chat job together may hold as many
characters as the administrator gives one room for (Admin → Platform → AI for apps → Limits and
safety, **Most a chat request may hold**: 16,000 characters to start with, 2,000 to 64,000). A job
that holds more is `bad_request`, with the number in its message. The app is told the room it
has on every request, as `ai.chatInput` (characters), beside `ai.chatOutput` (the longest
answer, in tokens, as below), so an app that shows the model what it is working on (a page it is
writing, a long conversation) can fill the room it is given instead of finding its edge by being
refused. Both are read as the job is taken, so a change applies at once. The room is the site's
to give and the model's to have: a request a model has no context for fails as the AI's own
error, and one for a linked computer must also fit its sealed request.

**How long a chat's answer may be.** A chat job's answer has a length in tokens: its row's
`max_output`, held to the administrator's ceiling (Admin → Platform → AI for apps → Limits and
safety, **Longest chat answer**: 2,000 tokens to start with, 16 to 8,000), which is also the length
when the row gives none. More than the ceiling is not an error: the job is taken and held to it.
Anything but a whole number of 1 or more is `bad_request`.

- The length goes to the AI as the answer's limit: `max_tokens` to the `.env` upstream, `maxTokens`
  in the sealed chat request to an OAIY computer.
- FormLogic also stops reading: it keeps at most eight characters for each token (a token is about
  four, so an answer within its tokens is never cut), and never more than 32,000. On an OAIY
  computer, where the answer arrives as it is written, one that runs past that is ended there: the
  job is delivered `done` with what was read, and the computer is told to stop
  ([Cancel reaches the computer](#app-ai-where-it-runs-and-what-the-app-is-delivered)). So an AI
  that does not know the limit, or ignores it, cannot run on. The `.env` upstream is asked for its
  answer whole, so there the answer is cut to that length when it comes, and one that never ends is
  given up on after two minutes (`timeout`).
- An app that reads only the start of an answer (one JSON object, say) should ask for no more
  tokens than that takes: the rest is the computer's time, and the next job waits for it.

**A line to say.** A `speech` job's `prompt` is the words: 1 to 300 characters, about twenty
seconds aloud, so that its sound fits one delivery. A longer piece is the app's to say in lines. The
voice is never the app's choice, as the model of a picture is not: it is the one the site's speech
server is set to. The words are held to the site's refused words as a prompt is, and a line is a use
like any other job. Speech is offered where the site's AI is the server's own provider **and** names a
server that speaks (`AI_SPEECH_BASE_URL`, below); anywhere else an app that also chats goes on
chatting, `ai.uses` on its requests leaves `speech` out, and a line asked for all the same is
answered at once, `failed`, `ai_unavailable`: "This app's AI does not speak…". An app should
have another way to say a line (the browser's own voice, or the words on the page) for exactly then.

**Always an answer.** Every request of an app that declares AI carries the subscription, whatever its
AI can do at that moment, so no row waits forever. A job FormLogic cannot take is still taken,
refused, and answered at once with a `failed` delivery carrying its code: `ai_off`, `ai_paused` (the
site's pause, or the app's AI resting after five failures), `ai_unavailable` (no AI set up for it,
its computer gone, or a request no FormLogic page marked, so nobody is known to have asked),
`limit_reached`, `busy` (too many waiting), `prompt_refused` (a word the site does not allow) or
`bad_request` (a malformed row). A refused job is not counted.

**Cancelling a job.** The app cancels a job by setting its row's `status` to `cancelled`, or by
deleting the row, in a request from its page: FormLogic captures the jobs table's
`app.record.updated` and `app.record.deleted` events through the same subscription. A job still
waiting is dropped; one already sent is cancelled on its computer (a request the computer has not
taken is withdrawn; one being drawn or written frees its place at once, and the computer is told to
stop on its next frame: [Cancel reaches the computer](#app-ai-where-it-runs-and-what-the-app-is-delivered));
one whose result is back but not yet delivered is not delivered. Each gives its use back. A row set
to `cancelled` is told so once, `{jobId, status: "cancelled"}`; a deleted row hears nothing. A job
already answered stands. Any other change to a row is not a cancel.

Every dispatcher (the runtime request, the owner's records API, `bin/native-record-dispatch.php`)
hands an event to NativeRecordEventRouter, which gives App AI its `fl-ai-…` bindings and the flows
the rest; RecordEventRouterWiringTest holds them to it. When another process holds an app's events
lock, the request leaves its event for the next dispatch.

**Limits**, counted when a job is taken and given back when it fails without a result:

| Limit | Default |
|---|---|
| Per requester (a visitor or member) per day | 10 |
| Per address per day (an IPv6 address by its /64): the "free rounds" | 20 |
| Per address per hour | 10 |
| Per app per day | 500 |
| All apps on the site's AI per day | 2,000 |
| Waiting per app; waiting or running per requester | 20; 2 |

Addresses are kept only as a keyed hash. They are only as good as the site's
`TRUSTED_PROXIES` setting (see [Before going live](#before-going-live)).

### App AI: where it runs, and what the app is delivered

**The owner chooses.** An app that declares `formlogicAi` has **AI for this app** in its Settings section:
off (the start), **this site's AI** (where the administrator offers it, Admin → Platform → AI for
apps), or **their own OAIY** (below). The owner sets the limits above, within the administrator's
ceiling for apps on the site's AI, and a **Test** button runs a real small job (a 512 px picture, or a
five-word chat), counted in the app's day, kept for the owner for an hour and never delivered to the
app; its picture is shown there with the time it took, or the reason it failed and what to try. An
administrator acting as the owner may look but not change it.

- **How it is doing** is said at the top, and again beside **Save**: ready, busy ("1 being made, 3
  waiting"), offline since when, paused, stopped, or off. `GET /api/apps/{id}/ai` gives it as `status`
  (`state`, `running`, `waiting`, and `offlineSince` while the computer has not been heard from).
  A computer is online for AI (App AI, the site's AI, camera checks) while it is at work on its AI
  lane: it asked the lane for work, took a turn or wrote an answer in the last 90 seconds
  (`desktop_connections.ai_polled_at`, noted at most every 20 seconds). Its heartbeat alone says only
  that it is linked: one whose OAIY is closed, or too old for the lane, is offline here, and the
  linked computers in Settings say "AI not answering" beside "Online now" for it.
- A job the app cancels once it was sent is spent, unless no computer had taken its turn yet (it
  waited on the lane): the AI was asked nothing, and its use is given back.
- **Why "Use this site's AI" is not there** is said in plain words: the site does not let apps use its
  AI yet, has no AI set up, lost the computer it ran on, has paused AI for apps, or has no picture
  model chosen (chat only, for now). The same answer has it as `site`: `{offered, working, reason,
  kinds, missing}`, `reason` one of `site_ai_closed`, `site_ai_unavailable`, `site_ai_gone`,
  `ai_paused`, or `model_unset` or `no_pictures` when pictures are all the app asks for, or
  `speech_unset` when speech is; `missing`
  (`{kinds, reason}`) is what the app asks for that a working site's AI cannot do yet. An
  administrator gets a link, **Set up the site's AI**, to the card that fixes it; anyone else is told
  to ask one.
- **"This app can use AI. Set it up."** While the app declares `formlogicAi` and its AI is off, its
  owner sees this one line at the top of the app's own page in FormLogic (the workspace), leading to
  the panel. It can be dismissed, for that app in that browser, and is never shown to a manager, a
  member or a visitor.

**The administrator sets the site's AI up** with the checklist at the top of Admin → Platform → AI for
apps ([AI for apps](FREE_PLANS_AND_AI_SETUP.md#ai-for-apps)): a computer, the site's AI on it, apps
allowed, a picture model from the computer's own list, and a test picture. `GET /api/admin/app-ai`
carries what it shows as `setup`: `source` (`computer`, `env`, `gone` or `none`), the `computer` (with
`online` and `lastSeenAt`), `provider` (`named` in the server's settings, and `on`: the Site AI
switch), `kinds` the site's AI takes now, `worker`, `ready` (apps can make pictures: everything is
set and a worker runs to send their requests), and `lastTest`. `POST /api/admin/app-ai/test` `{kind:
"picture" | "chat"}` queues the administrator's own test (202, `{data: {jobId}}`; 20 an hour, one at a
time, with the confirmation every administrator's change needs), and `GET /api/admin/app-ai/test/{job}`
follows it: `queued` (with `waiting: "computer"` while the computer is offline), `running`, `done`
with the picture or the reply, or `failed`. The test is a job like an app's, sent by the same worker
to the same place, but it is no app's (`app_ai_jobs.app_id` is null): it is never delivered, counts
against no allowance, and runs whether or not apps are allowed or paused.

- **The worker, on the card.** `setup.worker` is `{state, idleSeconds, mode, message}`. `missing`: no
  worker has made a pass for two minutes ("The AI worker isn't running. Start it: …"). `stale`: one
  runs, but its heartbeat says it loaded other code than is on the server now ("The AI worker was
  started before the last update. Restart it."). The card says it above the steps, `ready` is false,
  and the test is not queued: `POST …/test` answers 409 `worker_missing` or `worker_stale` with the
  same sentence. A test already waiting when the worker stops reads `waiting: "worker"` with
  `workerMessage`.
- **A failed test is told in the administrator's own words**, never an app's: `code`, `message` and
  `advice`. What can change while a test waits has a code and a sentence of its own:
  `site_ai_unavailable` (the site's AI was switched off or changed), `site_ai_gone` (the computer was
  unlinked or re-keyed), `model_unset` (the picture model was cleared), `no_pictures`, `expired`.
  `worker_outdated` is a test taken by a worker running older code, which ended it as an app's job
  with no app: restart the worker. What the AI itself refused (`model_disabled`, `model_unknown`,
  `engine_failed`, `timeout`, `busy`) is told as it said it, with what to try in `advice`.

**The worker** (`bin/app-ai-worker.php`, AppAiWorker) sends the jobs and delivers the results. Run it
every minute from cron (each run works for about 55 seconds and finishes what it started), or under a
supervisor with `--watch`:

```
* * * * * cd /path/to/formlogic/backend && php bin/app-ai-worker.php >> logs/app-ai-worker.log 2>&1
```

- **It does not wait out the second.** With nothing to do the worker passes about once a second.
  A job written while it rests wakes it (the request that wrote the job adds a byte to
  `storage/app-ai/results/.wake`, which the resting worker watches), so a person's request is sent
  as it is made. A pass that did something is followed at once by another, since a result delivered
  often asks for a follow-up, and while a request is in flight on the `.env` upstream the worker
  passes about five times a second, so an answer is collected, and delivered, as it comes.
- **It never outlives an update.** A worker keeps the code it started with, and one left running
  through an update fails what the new code asks of it. So before a pass, about once a second, it
  reads the code's fingerprint on disk again (CodeFingerprint: the size and time of every PHP file under `src/`,
  `config/` and `bin/`, and Composer's list; it differs after any update of the server's code, with
  or without a schema change). When it differs the worker takes nothing new, finishes what it has in
  hand, logs `FormLogic was updated; stopping so a fresh worker starts` and exits with status 75. A
  cron run is fresh every minute. `--watch` belongs under a supervisor that starts it again whenever
  it exits (systemd `Restart=always`, supervisord `autorestart=true`); see [DEPLOYMENT.md, "Every
  scheduled job"](../DEPLOYMENT.md#every-scheduled-job). Its heartbeat
  (`storage/app-ai/results/.alive`) holds the fingerprint it loaded and whether it is `watch` or
  `cron`, which is how the administrator's card tells a stale worker from a missing one.

- **Where a job goes.** The app's choice when the job is sent: the site's OAIY computer (Admin →
  Platform → Plans & AI → Serve it from your OAIY), the owner's own (**Use my OAIY**), or the `.env` upstream
  (`AI_BASE_URL`, in Studio's gateway form: `POST /images/generations`, an edit's picture as
  `images: ["data:…"]`, `incognito: true` and `X-OAIY-Incognito: 1`).
- **Where a line is said.** Speech has a server of its own, named in the server's settings:
  `AI_SPEECH_BASE_URL` (with `AI_SPEECH_API_KEY`, `AI_SPEECH_VOICE` and `AI_SPEECH_MODEL`, each
  optional). It is asked `POST {base}/audio/speech` `{input, response_format: "wav", voice?,
  model?}`, the form OAIY Voice takes (`oaiy-voice`, `http://127.0.0.1:8783/v1` beside an OAIY on
  the same machine) and any OpenAI-style speech server does, and answers the sound itself. A line is
  never sent to `AI_BASE_URL`: a chat provider need not speak, and an app's words would go where
  nobody chose to send them. The Site AI switch that turns the provider off turns its voice off with
  it. **A computer is not asked to speak yet**: its AI lane carries chat and pictures, so an app whose
  AI is an OAIY computer (the site's, or its owner's own) has no speech, and says so
  (`speech_unset`).
- **A computer that is gone is not chosen.** The site's computer, once it is unlinked, gets a new key
  (OAIY reinstalled) or its administrator loses the role, reads as unmade: members' Site AI and apps
  are not sent to it, and **nothing is sent to the `.env` upstream in its place** (members are told
  `site_ai_gone`; apps' `ai.reason` is `site_ai_gone`), the administrator's card says which computer it
  was, and jobs waiting for it are answered `ai_unavailable` with their uses given back. The `.env`
  upstream serves only when no computer is chosen: an administrator who wants it presses **Forget it**
  (or Stop). An owner's own computer is the same (`own_changed`).
- **One picture at a time on a computer, and a chat beside it.** The desktop AI lane gives pictures
  (`kind: "image"`) a claim of their own, so a computer holds one picture and one request of any other
  kind; a picture never takes one of the members' three chat places. App AI's own requests are queued
  as the app's owner but never take the owner's own two places (`desktop_ai_requests.source =
  'app-ai'`). The `.env` upstream takes one picture and two chats at once, and its speech server
  two lines.
- **Fair turns.** On each computer the app served least recently goes first, then within it the
  requester served least recently, then the oldest job. A job waiting 30 minutes runs out
  (`expired`).
- **Cancel reaches the computer.** When a request a computer is working on is no longer wanted (its
  app cancelled the job, the job ran out of time after 15 minutes, a chat's answer ran past its
  length, or the lane let it go as silent or too old), its place on the lane is free at once, and
  FormLogic answers the computer's next frame for it (`POST /api/v1/desktop-ai/{id}/frames`:
  progress, partial or final alike) and its outcome (`…/complete`) with

  ```
  HTTP 409
  {"error": true, "message": "This request was cancelled. Stop the work and send nothing more for it.", "code": "cancelled"}
  ```

  A computer that reads `code: "cancelled"` stops the work (OAIY cancels the picture at its engine,
  or the chat's generation), sends nothing more for the request and frees its own slot. Only the
  computer that held the request is told so; any other, and a request already finished, is answered
  `not_claimed` as before. Before this, a cancelled picture was drawn to its end and the next one
  waited behind it.
- **A picture being drawn is kept alive** by OAIY's progress frames, about every 5 seconds (which is
  also how soon a cancel is heard); one silent
  for 5 minutes is let go. A job that never reached the AI, or whose answer was lost (a restarted
  worker carries on from the job's row: the turn's key is kept there, sealed with
  `DATA_ENCRYPTION_KEY` where one is set; while one is set but cannot be used, no job is sent to a
  computer, and they wait, the log says why), is sent once more. OAIY's `busy` (Studio's own queue full)
  is tried again up to four times, 30 seconds apart. Five failures of the AI in a row rest the app's AI
  for 10 minutes (`ai.reason: "ai_resting"`).

**Use my OAIY.** The owner picks one of their own linked computers that has published its chat key
(their only one is picked for them; with none, an always-on `oaiy-server` links with **Connect an OAIY
server**, right there, and a desktop from Settings → AI & devices), and the picture model its engines
draw with, listed by asking the computer as soon as it is picked (`GET /api/apps/{id}/ai/models?connectionId=&providerId=oaiy-engine`,
and `…/ai/providers?connectionId=`), with `flux-3-image-klein` suggested where it has it. While the
computer is offline the model's name is typed. The computer is pinned to the key it published: if it is
unlinked or gets a new key, the app's AI is off (`ai.reason: "own_changed"`) until the owner chooses it
again. Its jobs are queued as the owner, so their own computer serves them whether or not they are an
administrator, with the same lanes, fair turns, limits and log as the site's AI; the owner's apps share
the computer fairly. Its chat answers with the model chosen in OAIY. It spends none of the site's day
(**Requests a day, every app together**), and the app's limits are the owner's to set, with no
ceiling from the site's AI; the administrator's pause, a stop for one app and the words a prompt may
not use still apply.

**The delivery.** FormLogic posts each result, as the site, to the app's `jobs.deliver` route, with
`req.context.formlogic.ai.delivery === true` and `ai.requester` naming who asked for the job
([Visitors](#visitors)). Every try of one delivery carries the same `idempotency-key: fl-ai-<FormLogic's
job id>` header, so the app can tell a retry from a second result.

```json
{ "jobId": "<the row's id>", "status": "done",
  "picture": "data:image/jpeg;base64,…", "mimeType": "image/jpeg", "width": 1024, "height": 1024,
  "seed": 1873465, "model": "flux-3-image-klein" }
{ "jobId": "<the row's id>", "status": "done", "text": "…", "model": "…" }
{ "jobId": "<the row's id>", "status": "done",
  "audio": "data:audio/wav;base64,…", "mimeType": "audio/wav", "seconds": 4.2, "voice": "…", "model": "…" }
{ "jobId": "<the row's id>", "status": "failed", "code": "model_disabled", "message": "…" }
{ "jobId": "<the row's id>", "status": "cancelled" }
```

- **The picture** is redrawn by FormLogic (GD) and is at most 1,500,000 bytes as a data URL, so the app
  can keep it in one SQL call and send it to its page in one answer. A JPEG comes back a *baseline*
  JPEG of at most 1024 px; a PNG stays a PNG while it fits (1024, 896, then 768 px) and is otherwise a
  baseline JPEG at 1024 px. Never WebP, never progressive.
- **Answers in parts.** An app that names `jobs.parts` is passed a chat's reply and a line's
  sound while they are still being made, so its page can show the words as they are written and
  play the voice as it speaks. On the server's own provider (`AI_BASE_URL`, `AI_SPEECH_BASE_URL`)
  such an app's chat is asked for with `stream: true` and its line as `response_format: "pcm"`
  (raw 16-bit mono sound, which OAIY Voice streams from its first frame); a server that answers
  whole all the same is read as it always was, and a linked computer's answers come whole. Each
  part is a POST to the parts route, as the site itself, like a delivery (`ai.delivery` and
  `ai.part` are both true, `ai.requester` is who asked):

  ```json
  { "jobId": "<the row's id>", "part": 0, "text": "Hello! What wou" }
  { "jobId": "<the row's id>", "part": 0, "audio": "data:audio/wav;base64,…", "mimeType": "audio/wav", "seconds": 1.04 }
  ```

  `part` counts from 0. A chat's part carries the whole reply so far, about four times a second
  while it grows. A line's part carries the next piece of its sound, a WAV of its own: pieces are
  cut in the line's pauses (a tenth of a second or more of near silence, once there is half a
  second to play; after five seconds without one, at the quietest moment), so played one after
  another they are the line, and the last piece carries `"last": true`. Parts are best effort and
  never tried again: an app that does not take one (anything but a 2xx) is sent no more of that
  answer's. They ask for nothing: a row a parts route writes in the jobs table is no follow-up.
  The whole answer is still delivered to `jobs.deliver` as it always was, with `"parts": n`, how
  many the app took, so an app should act on the delivery alone and treat parts as a preview.
- **The sound** of a line is the WAV the speech server made, untouched, as a data URL of at most
  about 1,470,000 characters (1,100,000 bytes of sound: some 23 seconds at 24 kHz, 16-bit, one
  channel), so the app can keep it in one SQL call and hand it to its page in one answer. `seconds`
  is how long it plays, read from its header (null where the header does not say); `voice` and
  `model` are the site's settings for it, empty when the server's own are used. A line whose sound is
  longer than that is `failed`, `too_large`, and its use given back: say it in shorter lines.
  FormLogic keeps how a line was said (`result_meta`), never its sound.
- **`code`** on a failure: `model_disabled` (switched off, or its files are missing: the
  administrator is warned), `model_unknown`, `busy`, `bad_request`, `too_large`, `engine_failed`,
  `timeout`, `expired`, `ai_off`, `ai_paused`, `ai_unavailable`, and for a job refused when it was asked
  for, `limit_reached`, `busy`, `bad_request` or `prompt_refused` ([Always an answer](#app-ai-asking-for-a-job)).
  A job that fails without a result gives its use back. `status: "cancelled"` answers the app's own
  cancel, once.
- **Retries.** An answer of 2xx takes the delivery. A busy app (409, 429, 503, or no answer) is asked
  again after 5 s, 15 s, 1, 5, 10 and 15 minutes; any other answer is tried three times. A result
  never taken is dropped (`undelivered`).
- **A follow-up job.** While it handles a delivery, the deliver route may write **one** new row in
  the jobs table, and FormLogic takes it as a job for the delivered job's requester: a chat's answer
  that is a plan can ask for the picture at once, whether or not the person's page is still open.
  - It is theirs in every count: their day's allowance, their two open jobs, their address (the one
    the delivered job was asked from) and the app's day, as if their page had asked. A limit reached
    answers it `failed` with the usual code (`limit_reached`, `busy`, and the rest of
    [Always an answer](#app-ai-asking-for-a-job)).
  - One for a delivered job, whatever became of it. A second row written by the same delivery (or by
    another try of it) is answered `failed`, `limit_reached`: "One follow-up job may be asked for
    while a job's result is delivered…".
  - None from the delivery of a follow-up: a row written there is answered `failed`,
    `limit_reached`, "A follow-up job's delivery cannot ask for another job." Rows written while
    those refusals are delivered are not jobs at all (nothing answers them), so a chain ends by
    itself however the route is written.
  - Only a new row counts. A delivery that updates or deletes a jobs row cancels nothing (a cancel
    comes from the person's own page), and no flow hears of what a delivery writes.
  - The app charges its own credits as it does now, and can tell whose job it is by
    `ai.requester`, which is the same on the delivery as it was on the request that asked.
- **Queue positions** are not delivered: every request of the app sees its requester's open jobs in
  `req.context.formlogic.ai.jobs`, by the row's id: `{status: "queued", lane, position, waiting}` or
  `{status: "running", lane}`. `lane` is `picture` (pictures and edits), `chat` or `speech`; `position` counts
  the jobs ahead of it in that lane on the same computer (or the `.env` upstream); `waiting` is
  `queue` (its turn has not come) or `computer_offline` (the computer it waits for has not been heard
  from in 90 seconds). Members see this for their own jobs, as visitors do.

**What is kept.** A job's prompt (and an edit's picture) 30 days, the job 90, the day's counts three
days, a result until it is delivered (a test's an hour): `bin/privacy-sweep.php` and the worker clear
them.

### App payments: a prepaid balance, and a charge in two runs

An app that declares `formlogicPayments` can charge its visitors (or members) a few cents from a
balance they top up through **this site's PayPal**. The money is the site's, so in this version only an
**administrator's app** takes payments, and only while the administrator's **App payments** switch,
the Plans payments switch and PayPal are all on and `BETA_MODE` is off. PayPal counts as on with its
credentials and `PAYPAL_WEBHOOK_ID` (without the webhook, refunds and disputes would never reach a
wallet), and never with `PAYPAL_BASE_URL` set outside `APP_ENV=development` (a stand-in's address
there makes payments unavailable). The owner confirms (or lowers) each item's price and turns
payments on in the app's **Payments** settings; the price charged is the owner's, never a number the
app sends. An item an app update adds is not sold until the owner saves its price.

**What the app sees** on every request (`req.context.formlogic.wallet`):
`{available, balanceCents, currency: "USD", items: {<item>: <cents>}, reason?}`. `reason` says why
payments are off (`beta`, `payments_disabled`, `app_payments_off`, `paypal_unconfigured`,
`owner_not_admin`, `app_off`, `visitor_required`, `wallet_blocked`, `wallet_disputed`).

**A charge** happens on one of the POST routes the manifest lists under `routes`, in two runs of
that route within one request:

1. **The ask.** The route answers `402` with `{formlogicCharge: {id, item}}` and `rollback: true`,
   writing nothing. `id` names what is bought (`download:<designId>`), 1 to 100 of
   `A-Z a-z 0-9 _ . : -`; `item` is one of the manifest's items. A route that needs no charge (the
   visitor bought it already, by the app's own records) just answers, and that answer goes back.
2. **FormLogic decides**: the payer is whoever made this request, the price the owner's for the item.
   It debits the balance atomically, once per charge id. The charge is **pending**, then **running**
   once the second run starts, until that run answers: the same id from another request meanwhile is
   declined `in_progress` (ask again in a moment); once settled, the same id is `alreadyPaid`, for its
   own item only (another item under it is declined `charge_conflict`).
3. **The second run** carries `req.context.formlogic.payment`
   `{chargeId, item, amountCents, status: "paid" | "declined", code?, balanceCents, alreadyPaid}`.
   Its answer is the one the page gets. `code` on a decline: `insufficient_funds`, `limit_reached` (the
   wallet's day), `wallet_blocked`, `payments_off`, `unknown_item`, `price_unconfirmed`, `bad_charge`,
   `price_too_high`, `visitor_required`, `in_progress`, `charge_conflict`. Both runs hold one worker
   slot from the first to the last, so a second run is never turned away busy after a debit.

**Rules for the app's author:**
- Make the charge id the thing being bought, so a retry completes the purchase (`alreadyPaid`) and
  never pays twice.
- In the second run, answer **2xx when you have delivered what was bought**. A paid charge is
  **given back** only when that run committed nothing: it threw and the runtime rolled it back (the
  runtime says so on its own error channel; an answer that only looks like its `host_error` keeps the
  charge, since the app writes its answer), it never started (the app updated meanwhile, no worker
  free, the runtime unable to start), it asked to charge again, or it said so itself with
  `formlogicRefund: true` in its body **and** `rollback: true` (out of stock, say). Any other answer
  keeps the charge, whatever its status, and so does a run that timed out or whose answer was lost: it
  may have written the sale, and a retry with the same charge id is `alreadyPaid`, and delivers. A
  charge whose request died is settled after 15 minutes if its second run had started (the runner
  outlives a PHP worker, so the sale may be written) and given back if it had not.
- Ask once per request: a second ask in the second run is never charged, and the page is told the
  request failed.
- On a decline the page opens FormLogic's wallet: `softn.backend.call("formlogicWallet", {op: "open"})`.
  It opens over the app (a frame can have no PayPal of its own) and answers when the person closes it:
  `{closed: true, balanceCents}`. The app never sees the wallet itself. A web app (`engine: 2`, run in
  SoftN's web container) opens it the same way from the SoftN release after v0.0.52, whose web frame
  passes the call on; v0.0.52's frame answers it "Use an app-relative API route under /api/." as it
  answered every call but an upload and a request to one of the app's own routes.

**The wallet sheet** shows the balance and its latest lines, the top-ups the administrator offers
($2 at least), PayPal's buttons, and, where the site can send email, **Save my balance with an email**
and **Restore a saved balance**: a six-digit code sent to the address joins this browser to the
balance saved under it. Only a keyed hash of the email is kept. A code is good for five guesses and one
use, counted atomically; a restore asked for an address no balance is saved under is answered, and
mailed, the same way. A held balance (disputed, or below zero) is not moved until that is settled.
Its routes, for FormLogic's own page:
`GET /api/app/{slug}/wallet`, `POST …/wallet/orders {cents}`, `POST …/wallet/orders/{orderId}` (capture),
`POST …/wallet/email {purpose: save|restore, email}`, `POST …/wallet/confirm {purpose, email, code}`;
a visitor's carry `X-FormLogic-Visitor: 1`, as the app's own requests do.

**Paying on a development site.** PayPal's own buttons cannot work against a stand-in for PayPal
(`PAYPAL_BASE_URL`, taken only when `APP_ENV` is exactly `development`): PayPal's script knows
neither the stand-in's client id nor its orders. So there the sheet's answer carries
`paypalStandIn: true`, and the sheet shows one button of its own, **Pay with the stand-in PayPal**,
under a line saying that no money moves, and never loads PayPal's script. The button does what
PayPal's do, with the approval a buyer gives in PayPal's window made at the stand-in:
`POST …/wallet/orders {cents}`, `POST …/wallet/stand-in/{orderId}` (FormLogic approves the person's
own pending order at the stand-in), then `POST …/wallet/orders/{orderId}` to capture it. On any site
whose PayPal is PayPal, `paypalStandIn` is false and `…/wallet/stand-in/…` answers 404.

To set a development site up for it: `APP_ENV=development`, any `PAYPAL_CLIENT_ID`, `PAYPAL_SECRET`
and `PAYPAL_WEBHOOK_ID`, `PAYPAL_BASE_URL=http://127.0.0.1:8306`, and the stand-in started beside it
(`php -S 127.0.0.1:8306 formlogic/backend/tests/Support/stub-paypal-server.php`); then the switches
of [App payments](#app-payments-a-prepaid-balance-and-a-charge-in-two-runs) as on any site. The
stand-in sends no webhooks: to see a refund or a dispute reach a wallet, post the event to
`/api/billing/webhook/paypal` with `PayPal-Transmission-Sig: stub-valid`, which is the one signature
the stand-in vouches for. A test suite's visitors all come from one address, so there, and only
there, `APP_WALLET_TOPUPS_PER_HOUR` may raise the five top-ups an hour a wallet and an address get.

**The ledger.** Every top-up, charge, refund, transfer and correction is a ledger line written with
the balance, in one transaction. A top-up is credited once (the capture call and PayPal's webhook,
whichever comes first), to the wallet its holder has when it is credited. Each refund or reversal in
PayPal takes back its own amount once, by its id, below zero if it was spent, and the wallet is then
held until a top-up settles it; a dispute holds it until every dispute on its top-ups is resolved.
Five top-ups an hour per visitor and per address; five email codes an hour per address and
a day per email. Money records never cascade: they outlive the app and its visitors' accounts.

### Connecting an OAIY server

An always-on OAIY server (`oaiy-server`) has no browser to approve the usual link, which redirects to
`127.0.0.1` on the machine itself. It links with a one-time code instead (DesktopLinkCodeService),
from **Connect an OAIY server**: in Settings → AI & devices → Linked desktops, in the administrator's
Site AI card, and in an app's AI settings under **Use my OAIY**.

1. Choose what the server may do: **AI only** (the default) or **Everything a linked desktop can do**.
   Optionally name it. FormLogic shows a code (twelve characters, `K7QM-2WXR-9DFT`) once, good for ten
   minutes and one use, and the command to run.
2. On the server: `oaiy-server link --code <code> --base-url <this site> [--name <device>]`.
3. The page shows it linked. Start (or restart) `oaiy-server`, and it is an ordinary linked computer:
   it checks in, publishes its chat key and takes the AI lane's requests.

| Request | Who | What |
|---|---|---|
| `POST /api/desktop-links/codes` `{scope: "ai"\|"all", deviceName?}` | signed in | `201 {data: {id, code, expiresAt, scope, baseUrl, command}}`; at most 3 waiting codes an account (`409 desktop_link_too_many`) |
| `GET /api/desktop-links/codes/{id}` | signed in, its maker | `{data: {status: waiting\|linked\|unlinked\|expired\|failed, connectionId?, deviceName?, message?}}`; `unlinked`: the computer it linked has been unlinked since |
| `POST /api/oauth/oaiy-link` `code`, `device_name?` (a form or JSON) | public, 10 a minute an address | exactly the browser link's token answer: `{access_token, token_type, scope, formlogic_api_key, api_key_id, desktop_connection_id, device_name}`, `Cache-Control: no-store` |

An unknown, expired or spent code answers alike: `400 {error: "invalid_grant", error_description}`.
Only the code's keyed hash is kept. Both links mint through one issuer (DesktopLinkIssuer), so they
answer alike byte for byte, and both are revocable as any linked computer is.

**AI only.** Such a link's key holds `connector:relay` and is marked AI-only (`api_keys.ai_only`). It
answers the AI lane (`/api/v1/desktop-ai/*`) and checks in, and nothing else:

- connector and plugin commands are never routed to it: it is no candidate for a connector, a pin or a
  Backups link, so an AI server beside your desktop never makes routing ambiguous; its command poll
  is refused at once (`403 insufficient_scope`, never a held long poll), and so are its claims
  (`403 ai_only_link`);
- it runs no sealed desktop flows (`/api/v1/desktop-flows/*` answers `403 insufficient_scope`);
- it cannot enrol as a storage node (`/api/v1/data-node/*` answers `403 insufficient_scope`).

Every link made before this keeps exactly what it had: only a key marked AI-only is held to this, and
the older keys that hold `connector:relay` alone keep their grandfathered access.

### Before going live

Five things for the site's owner, before the public uses an app's AI or pays through it:

1. **The picture model's licence.** A model's terms decide whether its pictures may be sold. FLUX 3
   Image Klein, for one, is under the FLUX Kommunity License: non-commercial, with commercial use of
   its outputs for qualifying users. Check that the site qualifies before downloads are charged for.
2. **The address behind a proxy.** Per-address limits (an app's free rounds) are only as good as the
   address FormLogic reads. Behind Cloudflare, or any proxy, set `TRUSTED_PROXIES` to the proxy's
   ranges ([Cloudflare's](https://www.cloudflare.com/ips/), plus any proxy of your own in front of
   PHP) and `TRUSTED_PROXY_HEADER` to `X-Forwarded-For`: Cloudflare adds the visitor's address to it,
   and FormLogic reads the last address that is not a trusted proxy. Without them every visitor reads
   as a handful of proxy addresses, and their free rounds become one shared allowance. Admin →
   Platform → AI for apps warns when the administrator's own request arrives from Cloudflare's ranges
   (or with Cloudflare's `CF-Connecting-IP` header) while `TRUSTED_PROXIES` is unset.
   An app's own limits go the same way: what it counts by `req.context.formlogic.addressKey` (its
   free rounds a day, say) is counted against those same few proxy addresses, so behind a proxy
   without `TRUSTED_PROXIES` each of an app's per-address limits is one allowance shared by everyone.
3. **One real PayPal sandbox run.** The tests use a stub PayPal. Before payments are switched on, top
   up with a PayPal sandbox account once (`PAYPAL_ENV=sandbox`), pay for something, refund it in the
   sandbox dashboard and see the wallet follow (the webhook needs `PAYPAL_WEBHOOK_ID`).
4. **The webhook's events.** Subscribe the site's PayPal webhook to `PAYMENT.CAPTURE.COMPLETED`,
   `PAYMENT.CAPTURE.REFUNDED`, `PAYMENT.CAPTURE.REVERSED`, `PAYMENT.CAPTURE.DECLINED`,
   `PAYMENT.CAPTURE.DENIED`, `CUSTOMER.DISPUTE.CREATED`, `CUSTOMER.DISPUTE.UPDATED` and
   `CUSTOMER.DISPUTE.RESOLVED`. Without them a refund, reversal or dispute in PayPal never reaches the
   wallet, and a top-up whose capture answer was lost is never credited.
5. **The worker.** App AI's jobs wait until `bin/app-ai-worker.php` runs: from cron every minute, or
   with `--watch` under a supervisor that restarts it whenever it exits: it stops by itself when
   FormLogic is updated ([the worker](#app-ai-where-it-runs-and-what-the-app-is-delivered)). Admin →
   Platform → AI for apps says when no worker runs, or when the one running was started before the
   last update.

**A known limit, and the SoftN change that would lift it.** Whether a paid charge's second run was
rolled back by the runtime is read from the runner's error channel: its own `softn: handler <name>:`
line, which the app's code cannot write (`NativeAppService::lastRunRolledBack`). Both bundled runners
(SoftN v0.0.38, softn-runner and `runner.mjs`) roll back a run whose handler throws or catches a
failed host call and writes on, and print that line; the app's own answer, which can imitate the
runtime's `host_error`, is never trusted. A `softn: startup stage <stage>:` line counts too, for the
stages that end before the handler runs (`NativeAppService::STAGES_BEFORE_HANDLER`), and never for
`request_integration`: under Node that stage lasts through the handler and what follows its commit,
so a run that fails there keeps its charge. A log line is not a protocol, though: if a later SoftN
changes it, such runs keep their charge (the safe side) until FormLogic reads the new one. What would
make it a protocol: the runner's output carrying, outside the handler's answer and set by the host
after the handler returns (any handler-supplied value replaced), `"softn": {"transaction":
"committed" | "rolled_back" | "none"}`, for FormLogic to read instead of the log.

## Listening, and offering an app

Two things a hosted SoftN app may ask of the page it is shown in, which is FormLogic's own page and
not the app's frame: to listen to the person and give the app their words, and to add an app it has
made to the signed-in person's own apps. Each is off until the app's owner allows it, as **Files on
this device** is. Each is done by FormLogic's page, where the person sees it and can stop it, and the
app hears only how it went. A plugin's page is never given either.

### What the owner allows

Two choices in the app's Settings, the owner's alone, kept in the app's `settings` beside
`softnFiles`:

| Setting | Panel | What it allows |
|---|---|---|
| `softnListen: "allow"` | **Listening**: "Let people speak to this app" | FormLogic's page may listen for the app when it asks, and give it the words |
| `softnApps: "allow"` | **Apps it makes**: "Let this app offer the apps it makes" | The app may offer the signed-in person an app it made, for FormLogic to ask them about |

Anything but `"allow"` is dropped when the settings are saved (AppService), so each is on or absent.
An AI tool reads them from `get_softn_app` as `listening` and `offers`, each `allow` or `off`.

**Listening also needs the site to be able to.** It is on for an app only while all of these hold:

- the owner allowed it;
- the site names a speech server, `AI_SPEECH_BASE_URL` (the server an app's `speech` lines are said
  by: [Where a line is said](#app-ai-where-it-runs-and-what-the-app-is-delivered)), and the site's AI
  is on;
- **AI for this app** is set to **this site's AI**, with every switch that would stop one of its
  lines being said: apps allowed to use the site's AI and not paused, the app's AI not stopped by
  the administrator or resting, the owner's plan active, and the site's AI the server's own provider
  rather than a computer. FormLogic asks App AI the one question it asks for a `speech` job
  (AppAiService::siteSpeaksFor), so the two never disagree.

The app's manifest need not declare the `speech` use: listening is the page's doing, not a job of the
app's. It does need a `formlogicAi` section, with any use, since that is what gives its owner **AI for
this app** to turn on. An app on its owner's own OAIY is not listened for, as it is not spoken for.
The speech server must transcribe as well as speak: OAIY Voice started with `--mode both` (in `tts`
mode it answers a recording 404, and every attempt fails as `listen_failed`, below).

The page is told both when it opens the app: `GET /api/app/{slug}/native` carries `project.listen`
and `project.offers`, each `true` or `false`, beside `project.files`.

### How an app asks

Through `softn.backend.call(action, input, callback)`, as it opens the wallet. FormLogic's page
answers these three actions itself; nothing of them reaches the app's backend. An older FormLogic
does not know them and fails the call (`response.error`), which is how an app knows to offer neither.
No call waits on the person: each answers at once, and the app asks again (`status`) to learn what
they chose.

A web app (`engine: 2`) asks the same way, from the SoftN release after v0.0.52: its web frame
passes these three and `formlogicWallet` to the page, which holds each to the same rules as for any
other app. The frame passes nothing else by name, so an app cannot send the frame's own calls (its
storage, its backend's HTTP). v0.0.52's web frame refuses all four ("Use an app-relative API route
under /api/."), which an app reads as the older FormLogic above: no microphone button, no offer. An
app nested in a web app's page ([apps an app nests](#supported-bundles)) can call none of them.

```javascript
softn.backend.call("formlogicHost", {op: "abilities"}, function (response) {
  if (response.error) return;                    // an older FormLogic: no microphone button, no offer
  canDictate = response.result.dictate === true;
  canOffer = response.result.addApp === true;
});
```

`formlogicHost` `{op: "abilities"}` answers `{dictate: boolean, addApp: boolean}`: whether the page
would listen for this app now (the owner's choice, the site, and a browser that can record), and
whether it would take an offer.

### Listening: `formlogicDictate`

| Call | Answer |
|---|---|
| `{op: "start"}` | `{state: "asking" \| "listening"}`, or `{state: "refused", reason: "off" \| "denied" \| "no_microphone" \| "busy"}` |
| `{op: "status"}` | `{state: "asking" \| "listening" \| "ended" \| "idle", level?: 0..1, reason?}` |
| `{op: "stop"}` | `{text, seconds}`, or `{text: "", reason: "nothing" \| "limit" \| "failed"}` |
| `{op: "cancel"}` | `{cancelled: true}` |

- **`start`.** FormLogic asks the person once per app per browser before it listens for that app
  ("asking": its own question, or the browser's about the microphone), and remembers a yes on that
  device; a no is not kept, and the next press asks again. `refused` says why not: `off` (listening
  is not on for this app), `denied` (the person or the browser said no), `no_microphone`, or `busy`
  (it is asking or listening already).
- **`status`.** `level` is how loud the person is while it listens, 0 to 1, for a meter. `ended`: it
  stopped without the app, at the limit or because the person stopped it in FormLogic's page, and
  holds what was said for `stop`. `idle` with a `reason` (`denied`, `no_microphone`, `failed`) says
  why the last try heard nothing.
- **`stop`.** The words, and how many seconds were heard. With no words: `nothing` (silence, or too
  short to be speech), `limit` (too many recordings in a minute, or an AI allowance spent for the day: try again later)
  or `failed`.
- **`cancel`** lets the microphone go and sends nothing.

While it listens FormLogic shows its own indicator, with its own Stop, over the app. It stops by
itself after 60 seconds. The microphone is opened by FormLogic's page and never by the frame: the app
is given the words and never the sound.

```javascript
function listen() {
  softn.backend.call("formlogicDictate", {op: "start"}, function (response) {
    if (response.error || response.result.state === "refused") { hint = "Type it instead."; return; }
    listening = true;                            // "asking" or "listening": ask `status` to follow it
  });
}
function done() {
  softn.backend.call("formlogicDictate", {op: "stop"}, function (response) {
    listening = false;
    if (!response.error && response.result.text) draft = draft + " " + response.result.text;
  });
}
```

**The recording's route**, for FormLogic's own page: `POST /api/app/{slug}/native/listen`
`{"audio": "<a RIFF/WAVE file in base64>"}` (with or without `data:audio/wav;base64,` before it),
admitted as the app's own requests are: whoever may open the app, a members' app's member or anyone
at one open to all. The page records at 16 kHz, 16 bits, one channel, so a minute is 1.92 MB.

| Answer | When |
|---|---|
| `200 {"data": {"text", "seconds"}}` | The words, trimmed, and the recording's length. Silence is `text: ""` |
| `403`, code `listen_off` | Listening is not on for this app now (the conditions above) |
| `400`, code `invalid_audio` | Not base64, not a WAV of PCM sound (one or two channels, 8 to 96 kHz, 8 to 32 bits), or empty |
| `413`, code `too_long` | Longer than 60 seconds (a recorder's last buffer, up to a second, is not held against it), or more than 2.2 MB decoded |
| `429`, code `limit_reached` | An AI allowance is spent: the person's, their network's, the app's or the site's for the day (below), in App AI's words |
| `502`, code `listen_failed` | The speech server was not reached, did not answer in 30 seconds, or answered without words |
| `429`, with `retryAfter` | More than 20 in a minute from one person (a member by account, a visitor by address), in each app apart |
| `413`, no code | The request itself is over 3 MB |

Errors are FormLogic's usual `{"error": true, "message", "code"}`; the message is a plain sentence,
and what the speech server said goes to the server's log, never to the page. The recording is read
before anything is sent, and what is sent is its sound under a header written here, so nothing else
a file carried goes with it: `POST {AI_SPEECH_BASE_URL}/audio/transcriptions` `{"audio": "<base64
WAV>", "response_format": "json"}`, with `Authorization: Bearer` when `AI_SPEECH_API_KEY` is set,
answered `{"text": "…"}`, the form OAIY Voice takes. **Nothing is kept**: not the recording, not the
words. Only that it happened and how long it was is counted, in the app's day beside App AI's other
counts (`app_ai_counters`, `listen` and `listen-secs`, removed after three days).

**A recording costs one AI request**, as a spoken line does, from the same allowances: the person's
day (a members' app's member, or the visitor the browser is where the page marks the request as the
app's own requests are marked), their network's day and hour, the app's day and the site's day, as
the owner and the administrator set them for the app's AI. It is taken once the recording has been
read, under the app's lock as a job is, and given back when the speech server did not put it into
words.

**The microphone is the site's page's.** FormLogic's pages are sent `Permissions-Policy: …
microphone=(self) …`, as they are `camera=(self)`: by the API (SecurityHeadersMiddleware), the bundled
`.htaccess` and the nginx examples in `formlogic/README.md`. Where the runtime documents are sent the
same header (the bundled `.htaccess` sends it with every page that is not the API's), they gain
nothing by it. An app's frame has no origin, so it is not `self` to the page that frames it, and a
feature reaches such a frame only where the frame element passes it on (`allow="microphone"`), which
FormLogic's never does; a header on the frame's own document can only take a feature away.
`getUserMedia` in the frame fails as it always has.

### Offering an app: `formlogicAddApp`

For an app that makes apps, as Narrator does: it may offer the person the one it just made, to keep
as their own.

| Call | Answer |
|---|---|
| `{op: "offer", from: "/api/…", name}` | `{state: "asking"}`, or `{state: "refused", reason: "off" \| "signed_out" \| "busy" \| "invalid"}` |
| `{op: "status"}` | `{state: "asking" \| "adding" \| "added" \| "declined" \| "failed" \| "idle", name?, reason?}` |

- **`from`** is a GET route of the offering app's own backend, a path under `/api/` and never under
  `/api/site/`, which FormLogic calls as the person once they have said yes. It answers JSON holding
  `files`, an object of path to text (the SoftN app's files: `manifest.json`, its pages, its logic),
  and optionally `name`, at the top level or under `data`. The page takes up to 200 files and 4 MB of
  text in all: an app made in a page, not one with media. A web app with a backend of its own (a
  `backend` block, run here in SoftN's container runner) is asked as its page asks it, and its
  answer's body is read as that JSON; FormLogic read only a `server` block's answers before, so such
  an app's offer failed once the person said yes.
- **`name`** is what FormLogic shows the person while it asks. It is display text only.
- **`refused`**: `off` (the owner has not allowed it), `signed_out` (an app is added to an account:
  a visitor has none, and a session on an app's own domain opens that app alone), `busy` (an offer is
  already open) or `invalid` (`from` is not such a route).
- **`status`**: `added` carries the app's `name`, and `updated: true` where the person chose to
  update the app they had added before (below); `declined`, the person said no; `failed` carries a
  `reason`, `invalid` (what the route handed over is not an app FormLogic can add), `limit` (the
  person's plan has lapsed) or `failed`.

FormLogic asks the member in its own words, in its own sheet over the app; nothing is fetched until
they agree. The files then pass through the same importer as an uploaded project ZIP and its
rules, so nothing an upload would be refused for is let in this way, and the new app is made in the
person's own account, as an upload's is. The offering app is told how it went and nothing about the
app that was made but its name.

**Offered again.** FormLogic keeps with the app it adds which app offered it and the `from` it came
from (the app's `settings.softnMadeBy`). When the same app offers from the same `from` again, and the
person still owns that app, FormLogic's sheet asks whether to **Update it**: its files become that
app's next version, as the owner's own upload of a new version does, so it keeps its address, who
may open it and what has been entered in it, and its History keeps the version before. **Add a copy**
is still there. Only the person's own list of apps is read for this, and the offering app learns
only whether it was updated. Give each thing your app makes one `from` that stays the same (Narrator
uses its project's id), and publishing again updates it.

```javascript
softn.backend.call("formlogicAddApp", {op: "offer", from: "/api/projects/" + id + "/export", name: title}, function (response) {
  if (response.error || response.result.state !== "asking") return;   // not offered: say why, or keep its own download
  // ask {op: "status"} now and then: "added", "declined" or "failed"
});
```

## Choose the right starting point

| You want to… | Start here |
|---|---|
| Show an app's existing forms and records in an editable dashboard | **Screens → Create connected dashboard**; see [Connected apps](CONNECTED_APPS.md). |
| Add Aokie's calls, appointments and logs to an existing app | Share its forms through **Add from another app**, then use the Front desk route or Aokie dashboard template. |
| Host a website or web app with its own pages, backend and database | Choose **Create app → Web starter** or upload a ZIP from **Apps → Import an app**. See [web apps](#web-apps). |
| Build a custom interface with its own backend actions and database | **Screens → App hosting**; edit the starter or import a project. |
| Let an AI author the project | Use `get_app_project` and `publish_app_project` through [MCP](MCP.md#portable-projects-and-aokie-via-mcp). |

## Forms as portable app projects

**New form** accepts an optional name. A blank form starts as **Untitled Form** and
remains in your workspace until you delete it. Click its title in the form builder
to rename it, or use **Rename** from the Forms card menu or list view.

In the form builder, choose **More options → Download app project**. The ZIP
archive includes a manifest, a main screen, and separate `.ui` and `.logic` files
for each form. Blank forms export as empty editable screens without sample fields.
To combine multiple forms, attach them to the same app and use App Studio's
**Create app project** panel to select the forms for one download with navigation.

The archive's `formlogic.modules.json` lists each reusable screen, logic file and
collection alias. Its README explains how to copy a customised module into another
app. Stable identities keep the generated module files consistent between a
single-form export and a combined app; re-exporting does not merge external edits.

FormLogic's form builder still saves its schema internally. The generated app is
an independent editable copy with local XDB records, not automatic synchronisation
with FormLogic responses. Unsupported fields and rules are called out before
download; encrypted forms, credentials and existing responses are excluded.
For authenticated backend actions and shared SQLite storage, use App hosting below.

### Publish your first project

1. Create or open the parent app, then open **App Studio → Screens → App hosting**.
2. On **Interface**, edit the `.ui`, `.logic`, `.py` and `.json` client files, or use
   **Import project** for a compatible project ZIP or `hosting-project.json`.
   Python client logic uses lower-case `.py` files and runs on the ZIPP Python
   engine (below). Uploads and the Visual Builder/AI Studio return path preserve
   those files, including native projects with a private JavaScript backend.
   Python files in `server/`, `backend/` or `private/` remain unsupported; backend
   actions and native handlers stay JavaScript `.logic` files.
3. On **Backend**, define the action names called by the client. Give each action
   the required `owner`/`member` access and `read`/`write` database mode.
4. Choose **Publish app project**, then open **Preview**. The preview uses your
   authenticated session and the published database, so writes are real.
5. Publish the parent app and configure its member roles when it is ready for
   others. To make this project the home screen, use **Use as app home** in the
   connected dashboard panel. **Restore original home** switches back without
   deleting the hosted project.

Publishing again preserves records. If another editor has published a newer
version, refresh and merge their changes before retrying; do not discard the
version conflict by blindly replacing `expectedVersion`.

## Runtime and data boundaries

The hosted interface runs in a sandboxed iframe without same-origin access. The trusted FormLogic parent handles authentication and CSRF. Client code receives neither cookies nor tokens. The app's manifest cannot choose another app's database. Backend actions run in the existing ZIPP sandbox, with bounded record operations handled by PHP.

An app's id is the server's to give, and its storage is kept under that id. What an app saves in a visitor's browser is kept by app id too, so a slug that changes hands carries none of it. When an app is deleted its storage stays while it sits in the recycle bin, because a restore needs it, and goes when the app is gone for good: Delete forever, the end of the bin's retention, or account erasure.

A native app's own records stay with its owner: a flow triggered by one runs only in the owner's session or on their desktop, never in a member's browser. Someone who does not own an app is asked once before it can use their AI or OAIY on their computer, and can take that back in Settings → AI & devices.

### App engine

Which engine an embedded app's client code runs on is the server's decision, taken on every runtime request from three things it re-reads each time: the site policy (`system_meta.client_engine_policy`), the owner's code-trust verification (`users.code_trust_verified_at`) and what the installed hosted runtime advertises (`hostedRuntime.engines` in the native runtime's generated `provenance.json`). It is never taken from the client, the package or native manifest, `permission.json` or `apps.settings`.

One thing about the app itself is read, and it is not a preference: the languages its logic is written in. A client file whose name ends `.py` is Python; the NAME is the whole declaration, in any case, and nothing inside a file or a manifest is consulted. An app with one is clamped onto `zipp-web-python` — the only engine that runs Python — with the reason `python-required`, whatever the policy, the verification or the owner's choice said, and whatever fallback an earlier rule had already chosen. Softn's shell derives the same list from the same client file names and refuses an engine that cannot run them, so the engine the server decides and the engine the frame will accept are the same answer reached the same way.

The ids are `zipp-web-python` (this install's ZIPP engine, and the universal fallback), `zipp-web` (a JavaScript-only ZIPP build) and `host-js` ("None (host JavaScript, verified accounts)" — the author's code runs as ordinary JavaScript in the sandboxed frame, with no VM around it). Everything fails closed to `zipp-web-python`: a missing or corrupt policy row, an engine the installed runtime does not advertise, an owner who is not verified, and an app whose logic needs Python.

Administrators set the policy in **Admin → Platform → App engine**: the site default (which may only be a ZIPP engine, so a fallback always exists) and which engines owners may choose from (`zipp-web-python` can never be removed). Host JavaScript additionally needs the app OWNER's account to be verified, one account at a time in **Admin → Users**: that action needs the account's own two-factor auth to be on and the acting administrator's password, it is audited (including a self-verification), and switching that account's two-factor auth off revokes it again. Revoking clears the account's stored host-JavaScript app choices, so re-verifying later never switches it back on by itself.

Owners pick the engine per app in App hosting and Native app hosting, within that policy. An administrator acting as the owner cannot: the endpoint is owner-only, and the choice lives in its own `apps.client_engine` column rather than in `apps.settings`, so packs, backups, the MCP merge and the acting-as mirror can neither replay nor import it. A stored choice the installed runtime cannot serve yet is kept and clamped at read time; the settings screen shows what actually runs and why.

#### torch

A Python app can use torch by declaring it in its manifest (`"config": { "python": { "packages": ["torch"] } }`). torch runs in each visitor's browser, on their device's CPU (ZIPP's torch, fetched once per page for an app that declares it); it never runs on this server, and a hosted app's backend is JavaScript only. **Admin → Platform → App engine → Allow torch in apps** turns it off for every app on the site (`torch: false` in the engine policy; a policy stored before the flag allows it), and an owner can turn it off for one app in its engine settings (`apps.settings.torch: false`). Where it is off, a version that declares torch is refused when it is saved or published, with the reason, and an app already installed with it is not served (`403`) until it is allowed again or the declaration is removed.

#### Two runtime documents

The hosted runtime ships **two** entry documents, and the frame mounts one of them by name:

| Engine | Document | Engine bytes |
|---|---|---|
| `zipp-web-python` (and any fallback) | `/hosted-runtime/index.html` | the ZIPP WASM engine, fetched once per page and cloned into the frame |
| `host-js` | `/hosted-runtime/host.html` | none — no WASM is fetched at all |

There are two because of one token. Host JavaScript needs `'unsafe-eval'` in the shell's own `script-src`, and a `<meta>` Content-Security-Policy can be tightened after it is written but never relaxed. So the weaker policy gets its own document; `index.html` keeps, byte for byte, the policy every hosted app has always run under. `host.html` is `index.html` plus `data-softn-logic-engine="host-js"`, and that single attribute drives all three of the things that must agree: the policy the shell writes, the engine it will accept in `formlogic:init`, and the engines it announces in `formlogic:ready`. A ZIPP `init` sent to `host.html` is refused by name, and a `host-js` `init` sent to `index.html` is refused by name.

FormLogic will only mount `host.html` for a runtime that says it has one. The Softn release records that as `protocols.hostedEngines`, alongside the native and editor-bridge protocol numbers, and `scripts/fetch-softn-release.mjs` refuses an archive whose value is not the one this tree speaks — in both directions. A Softn from before `host.html` is refused rather than installed and half-used; the same rule on `--check` refuses an install that predates it. Both documents must also carry the same framing headers (below): the document with the weaker script policy must never be the one anybody may frame.

`protocols.logicLanguages` is the same kind of pairing for Python: it says the runtime reads a `.py` client file's name as a language declaration and refuses an engine that cannot run it. A runtime that does not speak it would inline that file as JavaScript, so it is never installed here; a Softn from before the rule is refused by the same loop, and `--check` refuses an install that predates it. Such an archive must also advertise `python-logic/1` in `hosted-runtime/runtime-manifest.json`, because that feature — stamped into the native runtime's `provenance.json` as `hostedRuntime.features` — is what the server reads at read time before serving anyone an app with Python logic. An archive declaring one without the other is refused rather than installed and then found wanting. If a runtime installed by an older FormLogic is still on disk, every app with Python logic is refused (`503`) until the runtime is updated; JavaScript apps are unaffected.

If the shell that answers on `host.html` does not announce `host-js`, the frame shows "This app runtime is out of date" rather than quietly falling back to ZIPP. It cannot fall back: that document does not serve ZIPP, and its ordinary `zipp` announcement would otherwise be read as permission to try.

#### What host JavaScript gives up

Choosing host JavaScript is an explicit transfer of trust, which is why it takes an administrator's verification of the owner's account. It is worth being plain about what it costs, because none of it is theoretical — the list below was measured in Chromium, Firefox and WebKit.

**What does not change.** The frame is still `sandbox="allow-scripts"` (with `allow-downloads` only where the owner lets the app save files) and no `allow-same-origin`, so it still has an opaque origin: no FormLogic cookies, no storage, no access to the surrounding page, no pop-ups, no top-level navigation, no forms, no downloads but those, and no microphone. The shell's policy still pins every kind of loading to the runtime directory, so third-party fetches, WebSockets, images and beacons are still blocked, and no credentialed request to `/api` can be made from inside the frame. The parent bridge is still the only data path, every action is still authorised server-side under the *viewer's* session, and the server still runs every backend action on ZIPP. The editors always run on ZIPP. **The data an app can reach does not change at all** — the same actions, the same workspace records, the same browser storage it could already reach on ZIPP.

**What is lost.** What ZIPP provides, and host JavaScript does not, is a *bound on the author's code*:

- **Runaway code can freeze the viewer's tab.** ZIPP gives every entry a step budget and a memory ceiling. Host JavaScript has neither. A three-second loop froze the whole page for three seconds in Firefox, WebKit and headless Chromium; only full Chromium's site isolation contained it. The in-frame loop guard catches accidents, not intent, and code built with `Function` bypasses it.
- **The frame can carry data out by navigating itself.** A sandboxed frame may replace its own document, and nothing in the parent can prevent it; FormLogic notices afterwards and takes the frame away. An installed-runtime invariant forbids any redirect or rewrite under `/hosted-runtime/` or `/app-editors/`, because a redirect defeats the policy's path pinning.
- **WebRTC can reach a STUN server in Chromium.** CSP does not govern it. Firefox and WebKit did not.
- **The frame's contents are arbitrary.** An app can draw anything, including something that looks like a FormLogic sign-in. Form submission is blocked, but keystrokes can still leave by the two routes above.
- **`'unsafe-eval'` widens the blast radius of an app bug.** An app that evaluates a string a member typed turns that into script in every viewer's frame.
- **Softn's own resource limits are gone**, along with `accel` and `softn.sandbox.run`.

**What holds it in.** Only accounts an administrator verified, with an allow-list and a site default that should stay ZIPP-only; a per-app choice kept out of settings, packs, backups and the MCP merge; re-reading the decision on every load, so revocation applies at the next reload; the engine id and revision in the frame's key, so a stale frame can never keep the weaker document; `X-FormLogic-Client-Engine` on every action, answered with `409 engine_changed` so an open page remounts promptly; and a load-count tripwire that removes a frame that navigated itself. Verify an account only when you would be comfortable running that owner's code on your own machine.

Runtime responses carry `engine: {id, revision}`, where the revision changes whenever any input does. The parent may echo it back on an action as `X-FormLogic-Client-Engine: <id>;<revision>`; a mismatch answers `409 engine_changed`, so a page loaded before a revocation is told to remount. The header is optional and grants nothing.

## Client `.logic`

Reference the entry logic from the interface: `<logic src="../logic/main.logic" />`. The app host supplies this callback API:

```javascript
let notes = [];
let message = "";
function _init() {
  softn.backend.call("listNotes", {}, function(response) {
    if (response.error) { message = response.error; return; }
    notes = response.result;
  });
}
```

Use `_init()` for initial asynchronous calls; event handlers use the same API. The name `softn` is the language namespace, not workspace product branding. An app opened in a host without a backend bridge receives an explicit error. A downloaded client does not contain credentials or a portable authenticated session.

## Private `.logic`

Each named action contains standalone source defining `onRequest(ctx)`, access (`owner` or `member`) and database mode (`read` or `write`). The source remains private. `member` grants every active member this action; scripts must enforce any finer record ownership rules using `ctx.user.id`. The starter deliberately shares its notes across members.

```javascript
function onRequest(ctx) {
  const text = String(ctx.input.text || "").trim();
  if (!text || text.length > 2000) {
    return {reject:true, message:"Write a note of 1–2,000 characters."};
  }
  return ctx.db.put("notes", ctx.requestId, {
    text:text,
    author:ctx.user.id
  });
}
```

`ctx.input` is the JSON request; `ctx.user` contains server-resolved `id` and `isOwner`. `ctx.requestId` is a new random ID for the invocation. It is not an idempotency key: use an application-supplied stable record ID for idempotent writes.

| Method | Result |
| --- | --- |
| `ctx.db.get(collection, id)` | Record data or `null` |
| `ctx.db.list(collection, limit, offset)` | `{id, data, updatedAt}[]`, newest updates first |
| `ctx.db.put(collection, id, data)` | Upsert and return `{id}` |
| `ctx.db.remove(collection, id)` | `{removed: boolean}` |

These are parameterized operations over a real SQLite `records` table. This named-action format does not expose arbitrary SQL, migrations, filesystem access, HTTP calls, or the separate native private-server manifest dialect. Native server projects use the separate import path below. Collections are app-wide. Existing form response databases are separate; importing a local form bundle does not migrate its records or automatically connect its submissions. Local XDB inside the isolated preview is temporary; connect persistent forms to backend actions.

Every action runs in a transaction. Script errors, rejection, read-only violations, host-operation errors (even if caught by the script), and oversized results roll back writes. Publish validates action declarations in a pure sandbox before changing the deployment. An optimistic version check rejects overwriting a newer deployment with HTTP 409. Republish preserves the database.

## HTTP API

The routes use existing FormLogic session/JWT authentication. Cookie-authenticated writes require the existing CSRF header. The authenticated user's identity and membership are checked on every request. A public manifest or an app ID alone grants no access.

| Route | Access / body |
| --- | --- |
| `GET /api/apps/{id}/hosting` | Owner; private source, version, record count |
| `PUT /api/apps/{id}/hosting` | Owner; `{expectedVersion, package}` |
| `GET /api/apps/{id}/hosting/database` | Owner; consistent SQLite snapshot, including private actions |
| `GET /api/app/{slug}/hosting` | Owner / active member; client files only, plus `engine {id, revision}` |
| `PUT /api/apps/{id}/engine` | Owner only; `{engine: "zipp-web-python"\|"zipp-web"\|"host-js"\|null}` (null = the site default); 422 when the choice would never take effect |
| `POST /api/app/{slug}/actions/{action}` | Action's access rule; JSON object input; returns `{result}`. An optional `X-FormLogic-Client-Engine: <id>;<revision>` that no longer matches answers `409 engine_changed` |

The package is `{version:1, client:{"manifest.json":"…","ui/main.ui":"…"}, actions:{name:{source,access,mode}}}`. The editor imports client ZIP bundles or full `hosting-project.json` files. Client-only imports retain existing private actions for review. Public manifest metadata and permissions are rebuilt server-side; private directories and executable HTML/JavaScript files are rejected.

For a first publication, send `expectedVersion: 0`; subsequent publications use
the current deployment version returned by the owner GET. A deployment version
is separate from the package format's fixed `version: 1`.

The MCP equivalent is `get_app_project {appId}` followed by
`publish_app_project {appId, expectedVersion, package}`. Reading requires
`apps:read` and includes private backend source; publishing requires both
`apps:write` and `screens:write`. Token app confinement and owner checks apply.
`update_app {appId, hostedDashboard: true}` makes an already published project
the app home; `status: "published"` controls the parent app separately.

Limits: 2 MB package, 100 text client files (200 KB each), 30 actions (50 KB source each), 32 KB action input, 50 host calls, 256 KB result, 100 records / 200 KB per page, 16 KB per record, 10,000 records per app. The SQLite file has a 32,768-page cap (normally 128 MiB); busy waits stop after two seconds. The guest has the existing sandbox instruction and CPU limits. Hosting requests are rate limited and deployment/action writes use the existing cloud write gate. The shared demo cannot use hosting.

## Build and operate

Install the FormLogic UI dependencies, then:

```powershell
# From formlogic.com/formlogic/ui
node ../../scripts/fetch-softn-release.mjs
npm run test:zipp-sharing
npm run build
```

The first command takes Softn's latest GitHub release (`softn-formlogic-runtime-<tag>.zip`), checks the archive against its `.sha256` and its own manifest, checks that every copy of the ZIPP engine in it is the one ZIPP release it records and that it speaks the same protocol versions, then replaces `vendor/zipp-wasm` (the browser engine), `public/hosted-runtime`, `public/app-editors` and `backend/resources/softn-native` with the verified contents. A complete asset manifest detects missing, modified or obsolete files. These generated files are ignored by Git; preserve the entire artifact, including `runtime-manifest.json`, if frontend deployment runs elsewhere. A normal UI build rejects a missing or mismatched runtime. Deploy the parent UI and hosted runtime together. The runtime is excluded from the main PWA precache and SPA fallback. To build from a Softn source checkout instead (Softn development), run `npm run fetch:zipp` in the checkout, then set `SOFTN_REPO` and run `node scripts/sync-zipp-from-softn.mjs` from the repository root before `npm run build:hosted-runtime` and `npm run build:app-editors` (the builders refuse a missing engine tree); see [Updating the shared engine locally](#updating-the-shared-engine-locally) and [ecosystem/SOFTN_RELEASE.md](ecosystem/SOFTN_RELEASE.md).

Both browser integrations use the same ZIPP engine: the JavaScript/Python (`web-python`) artifact of the ZIPP release the installed Softn release was built with, which Softn verified against that ZIPP release's `SHA256SUMS`. FormLogic names no ZIPP version itself; the installed release, its commit and checksums are recorded in the generated `formlogic/ui/vendor/zipp-wasm/SOURCE.json`. FormLogic downloads and verifies the binary lazily once per page, then passes cloned bytes to its expression worker and each hosted Softn app. Each context keeps its own WASM instance, memory and permissions. Failed downloads can retry; worker restarts, additional apps and source replacements reuse the cached bytes. The shell announces its version and hash before initialization, so a stale shell displays an update error rather than running mismatched glue. The browser check covers both loading orders, concurrent startup, separate app state, backend actions, source replacement and download recovery using only local fixture data.

Hosted apps use main-thread script execution. The iframe's existing opaque origin and `worker-src blob:` policy do not permit Softn's additional URL-based sandbox workers; sharing engine bytes does not change those capabilities.

Serve `/hosted-runtime/` static assets with `Access-Control-Allow-Origin: *` and `X-Content-Type-Options: nosniff`; the opaque iframe needs anonymous CORS access to its trusted JS/WASM. An Apache `.htaccess` is included; equivalent headers must be configured for Nginx or another host. **Both** runtime entry documents (`/hosted-runtime/index.html` and `/hosted-runtime/host.html`) must also send `Content-Security-Policy: sandbox allow-scripts allow-downloads; frame-ancestors 'self'; base-uri 'self'; object-src 'none'` (`allow-downloads` because a document's sandbox and its frame's both apply: the frame element decides which app may save a file, the one its owner lets use files), and the embedded editor entry documents (`/app-editors/builder/index.html` and `/app-editors/studio/index.html`) `Content-Security-Policy: frame-ancestors 'self'; base-uri 'self'; object-src 'none'`, all four with `X-Frame-Options: SAMEORIGIN`. The `sandbox` keeps the runtime opaque however it is reached, so it cannot run at this origin even where a proxy loses the framing rule; the editors are same-origin and must not carry it. The two runtime documents also send `Cache-Control: no-cache, no-transform`: a CDN that rewrites pages leaves them as sent (Cloudflare's Web Analytics otherwise adds its script to the app's frame, where it runs beside the app). Do not omit `host.html`: it is the document whose shell policy carries `'unsafe-eval'`, so it is the last one that may be framed by anybody. Never add a redirect or rewrite under `/hosted-runtime/` or `/app-editors/` — CSP path matching stops at a redirect, which is how a frame could reach `/api` with the viewer's cookies; `formlogic/ui/scripts/check-security-invariants.mjs` fails the build if one appears, and `scripts/fetch-softn-release.mjs` refuses a Softn release whose own `hosted-runtime/` or `app-editors/` `.htaccess` carries a `Redirect` or `RewriteRule`, before anything installs. The web-root `.htaccess` scopes these exceptions to the embedded documents; keep the dashboard's default framing denial. If a proxy or CDN injects another `frame-ancestors 'none'` or `X-Frame-Options: DENY` on these paths, remove that conflicting override for the embedded documents. Do not add permissive CORS to authenticated API routes. Vite development has a middleware limited to the static runtime directory.

PHP needs the existing sandbox binaries, PDO SQLite, and writable `backend/storage/hosted-apps` outside the public document root. No new MySQL migration or Node process is needed on the API server. Deploy the new PHP classes and route wiring with the frontend assets.

## Export and back up

| Action | Includes | Purpose |
|---|---|---|
| **Download client** | Public interface files | Edit or reuse the editable client; live backend access still requires a compatible authenticated host. |
| **Save project copy** | Client and private action source | Restore or continue editing the project; no stored records are included. |
| **Download database** | SQLite deployment and records, including private actions | Owner backup of the hosted project and its data. |

The hosting database file is `storage/hosted-apps/<sha256(appId)>.sqlite`. It contains both the deployment and records. **Download database** produces a transaction-consistent snapshot; **Save project copy** includes private backend code but no records; **Download client** includes only public interface files. Account backups carry it under `hosted/<appId>/application.sqlite`, as one consistent snapshot, and an import puts it back under the app's new id. After a site disaster, restore the MySQL dump and then run `php backend/bin/restore-app-storage.php <scheduled backup folder>`, which puts native and hosted apps back under their original ids, so the restored rows, links, members and visitors' saved data find them; the backup's `RESTORE.txt` has the steps. An archive this server wrote and kept (a recycle-bin snapshot, a scheduled backup) restores whatever its size. An uploaded one is held to the upload limits, `BACKUP_MAX_ZIP_SIZE` and `BACKUP_MAX_ENTRY_BYTES`. A native app that needs operator recovery is left out of its owner's account backup, which says so in `warnings` in its manifest, in the scheduled run's `usersDetail`, and on restore; a recycle-bin delete of that app is refused instead.

## Troubleshooting

| Symptom | Check |
|---|---|
| Preview is missing or returns 404 | Publish the project first; verify the generated `/hosted-runtime/` assets are deployed and served with the documented static CORS headers. |
| Owner can open it but a member cannot | Publish the parent app and verify the member is active. Check each action's owner/member access rule. |
| Imported form data is missing | Client imports contain source, not records. Existing FormLogic responses use the workspace bridge; custom hosted collections use `ctx.db`. |
| Publishing returns 409 | Another publication changed the deployment version. Read the latest project and merge before publishing. |
| A write appears to fail silently | Check the client callback's `error`; validation, rejected actions and host errors roll back the whole transaction. |

This hosting format accepts text clients and the action API documented here.
Locally generated forms need an explicit backend connection. Native private-server packages use **Native app hosting** below. Neither import migrates existing databases or credentials.

### Clean release builds

The CI, E2E and Package workflows use the shared
[prepare-hosted-runtime action](../.github/actions/prepare-hosted-runtime/action.yml), which
runs `scripts/fetch-softn-release.mjs`: the latest Softn release's runtime archive, verified and
installed, with no Softn checkout or build. To reproduce a run locally, run the same script
(`SOFTN_RELEASE=<tag>` for the release a run used; the tag is in the run log and in
`.runtime-source/softn-release/current.json`). A Softn release built with a new ZIPP release
installs with no FormLogic change: its `zipp/` tree becomes `formlogic/ui/vendor/zipp-wasm`.
A release with another protocol version, an engine copy that is not the recorded ZIPP release,
or no `zipp/` tree at all (Softn before v0.0.15) is refused by the fetch with a message naming both sides.

The release ZIP includes `api/storage/hosted-apps/`. The installer creates and checks this private
SQLite directory alongside other storage, and authenticated deep health reports missing or
unwritable hosted-app storage. Back up its contents and preserve them during upgrades.

### Follow-up performance and retry work

An app's database uses SQLite's WAL mode, as form databases do. A read action takes no lock: it
reads one snapshot, waits for no writer and holds none up, and a write from it is still refused. A
write action holds the write lock for its whole transaction, so an app's writes run one at a time.
One that can't get the lock in two seconds answers `503` with `Retry-After` and `code: app_busy`.
It has written nothing, so a client can send it again. Latency at 1, 5, 10 and 25 callers has not
been measured yet. Record percentiles, busy errors and rollbacks.

`ctx.requestId` identifies an invocation; it is not stable across retries. Before adding automatic
write retries, design explicit client operation IDs and duplicate-result handling for bookings
and other record creation. Do not treat request IDs as idempotency keys.

## Native app hosting (local preview)

Use **App Studio → Screens → Hosting & app tools → Native app hosting** for an existing
editable project ZIP, with a `server` manifest, private `.logic` handlers and numbered SQLite
migrations or with no backend at all (see [web apps](#web-apps)). This is separate from the
named-action editor described above.

1. Import the project ZIP containing one app. Review its route count
   and files before installing. The imported project is an unsaved draft.
2. Choose **Use the app’s own sign-in** to keep an existing account system, such as
   Coffee.Dating's phone-code sign-in. Choose **Require FormLogic membership** for apps
   that should use FormLogic registration/invitations. Configure these in **Users & roles**.
3. Optionally enable **Use this app as the website home**. The regular `/app/<slug>`
   address then opens this interface. A verified custom domain in **Open the app directly**
   mode opens it too, full screen, whether or not this is on; a member signing in there
   gets a session for this app alone. DNS, the web server hostname and HTTPS still need
   operator configuration (docs/CUSTOM_APP_PLATFORM.md, "What the server's operator sets
   up"); local development does not provision a public domain.
4. **Install app project** validates the backend in ZIPP and applies its declared migrations.
   **Source** lists every file of the project in one list beside the editor, grouped by what it is
   for: pages, logic, styles, the backend, database changes, and the project's own files (the
   manifest among them, which is edited there too). The editor has syntax colours, line numbers,
   search, wrapping, and light/dark themes; JSON and CSS are checked as they are typed.
   **New file** adds a file by name, **Remove** takes the open one out, and both stay in the draft
   until it is published. A migration that has run remains read-only. **New database change** adds
   the next numbered migration and lists it in the manifest, to evolve the schema.
   A web app's own page opens the same editor by itself, as **Source code** (its Edit section),
   since everything else this dialog holds is on that page.
5. **Records** lets the owner browse, create, edit, and delete records in the app's SQLite tables.
   It is the data manager described above (the one the app's own page has, over the same API):
   the dialog widens for it, and holds the open table, its view and what is being looked at in
   it, where the page keeps them in its address.
   The list previews 400 characters per text cell. **Open a row → Edit**
   loads full values (up to 100 KB per field); primary keys, generated fields, and binary values
   stay read-only. Common authentication secrets (columns named for passwords, tokens, secrets,
   sign-in code digests, key digests such as `key_hash`, API, access or private keys, and any
   column with the word `hash`, `salt`, `otp`, `pin`, `passcode`, `passphrase` or `credential` in
   its name, in snake_case or camelCase: `NativeRecordStore::hidden()`) and host
   metadata remain hidden. Tables need
   a visible primary key for editing/deletion; creation requiring private or binary fields goes
   through the app. Defaults and NULL are separate from empty text. Stale edits are rejected.
   These owner controls apply database constraints and connected record automations, but do
   **not** call the app's backend functions. Use the app itself when its business validation is required.
   Deletion requires confirmation and honours database relationships, including cascades.
6. **Download editable project** includes the current draft's source, media and migrations.
   It does not contain database records or operator credentials.
7. **Open Visual Builder** edits layout and components directly in FormLogic. **Open AI Studio**
   opens the source/AI editor, including its mobile layout. Studio uses the AI source selected
   in FormLogic Settings → AI (OAIY, your own API, or site AI when enabled); no provider key is
   copied into the editor. Use **Review changes** to return the draft, inspect its files, then
   **Publish changes** to update the hosted app. The version check protects newer edits and
   existing database records are preserved. Editor previews show the interface; publish and
   open the app in FormLogic to test its hosted backend. Builder is designed for larger screens;
   use Studio on a phone. Both editors retain private backend files in the owner draft.

Installing a native project does not publish the parent FormLogic app. Owners can preview
its draft at `/app/<slug>/native`; other visitors require the parent to be published.
FormLogic project administration is owner-scoped and separate from the app's own accounts.
In membership mode, active members pass the FormLogic gate and handlers receive trusted
`req.context.formlogic` with `appId`, `userId` and `roleId` (`owner` for the project owner).
Use `userId` in parameterized SQL when rows belong to individual members. In application
mode, this context is absent and the app implements its own sessions and authorization.

### Native runtime and request bridge

Private code runs in the safe-sandbox ZIPP WASM VM, using `softn.sql`, `softn.crypto` and
`softn.time`: under wasmtime in `softn-runner` where the installed Softn release carries it for
the server (v0.0.26 on, Linux or Windows x86-64), otherwise through SoftN's trusted Node host. Top-level source declares functions and data;
perform host operations inside request handlers so declaration validation can run before
migrations. The operator supplies the runtime; uploaded
projects cannot supply Node modules, provider hooks or a different VM. The parent routes
`softn.net.fetch` calls for the current origin and `manifest.config.server.allowedOrigins`
to the installed app's `/api/...` handlers. It preserves the application's bearer header
inside this bridge; it never forwards the FormLogic account credential as an app token.
These origins are routing aliases, not permission to make arbitrary external requests.
A handler's `req.headers` always has `authorization` and `idempotency-key` (empty when not
sent), as on SoftN's PHP host, so an app that retries a write with the same key can tell the
retry from a second write. The other headers the app's own request carries are there too, by
name in lower case (up to 64, 8 KB each), except the ones the host speaks for: `cookie`, `host`,
`origin`, `referer`, `forwarded`, `x-real-ip`, `content-length`, the connection's own, the
method and address overrides (`x-http-method-override`, `x-method-override`, `x-original-url`,
`x-rewrite-url`), and any `proxy-*`, `sec-*`, `x-forwarded-*` or `x-formlogic*`; a value longer
than 8 KB is left out, never cut. A container backend is given the same headers, and its page's
`cookie` too (its sessions are its own), whether its page or the app's API called it. A caller
can put anything in the rest, so none of them says who or where the caller is. The method is
sent upper-cased, and bodies keep `{}` and `[]` apart
both ways. The frame waits 35 seconds for an answer, longer than the server's 25-second
deadline, so a write that was made is never reported to the app as failed.

**A container backend is declared as SoftN declares one.** `backend.runtime` names what it is
written in and `backend.entry` the file it starts from. FormLogic once also took `engine` and
`entrypoint` for them, which SoftN's runner never read: an install that used either is refused
with the name to write (`Rename "engine" to "runtime"`), so an app that is taken here runs on
SoftN's other hosts too.

**Which files of a container backend stay on the server.** An app with a `backend` block (PHP,
JavaScript, TypeScript, Rust or Python, run in the sandbox) keeps its backend where its manifest
says, and no page is ever sent those files: the `backend.entry` file, everything under
`backend.root`, each database's `file`, `seedSql` and `seedJson`, the `server/`, `backend/`,
`private/`, `db/`, `database/` and `migrations/` folders, any `seed.json` or `database.seed.json`,
and any `.php`, `.phtml`, `.rs`, `.sql` or `Cargo.toml`. With no `backend.root` declared, the folder the entry is kept in is the backend's
root, as on SoftN's own host: `api/lib/keys.js` beside an entry of `api/handler.js` stays on the
server with it. The entry alone is private when its folder cannot be the backend's: an entry at the
top of the project, one in the manifest's `frontendRoot`, or one in a folder called `public`,
`assets`, `static`, `js` or `css`. An app that keeps page files in the same folder as its entry
declares `backend.root` (the folder its backend really lives in), and those page files are sent
again.

**A container backend's `.htaccess` files.** An app with a `backend` block keeps the `.htaccess`
files it is imported with, beside the manifest or in any folder (64 KB each at most, which is all
SoftN's runner reads of one). They are its author's rules for who may ask for its files, and
FormLogic holds to the part of them that denies, as SoftN's own hosts do:

- No page is sent an `.htaccess`, nor a file one denies: `Require all denied` or `Deny from all`
  written for a folder withholds everything under it, and written inside `<Files name>`,
  `<Files ~ regex>` or `<FilesMatch regex>` it withholds the files so named, there and below.
- A PHP backend runs a `.php` file by its address, so a request for a script those rules deny is
  answered `403` (`{"error":"Forbidden.","code":"forbidden"}`) and the script is not run: by its
  name (`/install.php`), by its name without the ending (`/install`), and anywhere under a folder
  denied whole (`/includes/config.php`).
- A deny is never lifted by a later `Require all granted`; `<Limit>`, `<LimitExcept>` and `<If>`
  sections are skipped (a deny for some requests is not a deny for all); rewrites, redirects and
  passwords are not applied.

An app with no `backend` block has nothing that would apply one: the `.htaccess` beside a static
package's manifest (written for the web server it was made for) is left out at import, as before.

Native browser storage is scoped to the selected app (32 MB and 1,000 keys in IndexedDB; 256 KB and 200 keys where only localStorage is), including
session persistence across reloads. A failed persistence acknowledgement is shown in the
app. The opaque iframe still has no direct access to FormLogic's cookies or browser storage.
On an app's own domain, a copy of what a SoftN page that served the app there before kept in
that domain's storage goes into the app's map the first time it opens in a browser
([CUSTOM_APP_PLATFORM.md](CUSTOM_APP_PLATFORM.md), "A domain that served the app on its own first").
The parent supplies the same verified ZIPP bytes used by the hosted client; the server's
separate VM process does not cause another browser WASM download.

Owner APIs are `GET/PUT /api/apps/{id}/native`, `GET /api/apps/{id}/native/media` (the app's media, below)
and `GET /api/apps/{id}/native/records?table=...&offset=...`. PUT includes `project` and
`expectedVersion`. Runtime APIs are `GET /api/app/{slug}/entry`,
`GET /api/app/{slug}/native`, and `POST /api/app/{slug}/native/request`.
The last accepts `{method,path,query,headers,body}` and returns `{result:{status,body}}`.
The service limits decoded project content to 64 MB; source files to 1,500,000 bytes each and 200 of
them (a migration to 1,000,000, which is what SoftN's runner applies; a larger one is refused when
the app is installed, with "Split it into two migrations");
media files to 32 MB each and 1,000 of them (one file may be half an app: a scene made in Blender is one `.glb` of tens of megabytes). A larger server file costs every request: the runner
compiles it for each one (about 260 ms of set-up at 1.5 MB against 160 ms at 0.8 MB on softn-runner,
measured), so keep what only the page uses out of it. A page asks for the project without its media
(`?media=pack`), then fetches the media as one pack (`GET /api/app/{slug}/native/media?h=<sha256>`),
admitted exactly as the project is. The browser keeps it privately (never a shared cache) until the
app changes; a members-only app's is checked with the server each time it is used (answered 304 while
unchanged), so only someone still admitted reads the browser's copy. The server makes the pack and a
copy of the project without its media from `project.json` the first time the app is opened after an
install (`runtime-cache/` beside it), and reads them from then on; app requests read that copy too.
A page from before v0.1.24 gets the media inside the project, as it did. The page keeps each file of
the pack as its bytes and hands them to the app's frame as they are where the frame takes bytes
(SoftN v0.0.41's frame on: its `ready` says `mediaBytes: 1`), which serves each as a `blob:` address;
a frame before it is handed base64, as it always was, and served each as a `data:` address. A
`data:` address carries the file as text: First Drive's 24 MB model was a 32 MB string, put
wherever the app named it and decoded again each time it was read.

**The app's media on its owner's page.** The app's page (and App Studio's hosting dialog) asks for the
project with each media file named rather than sent (`GET /api/apps/{id}/native?media=refs`): in
`assets`, each path is `{kept, size}`, the SHA-256 of the file's bytes and how many there are. A game's
media came to that page in base64 on every visit, tens of megabytes for a list of names (First Drive's
24 MB model alone was a 32 MB string). Its bytes are read only for what needs them, a download of the
app or an editor: `GET /api/apps/{id}/native/media` is every media file of the installed version in one
pack, laid out as the runtime's, each file's entry naming its SHA-256 (`kept`), with a built site's files
too. It is made once for each version (`owner-<key>.pack` beside the runtime cache, gone with it) and
read from then on, so a request costs a file opened, not the app's media copied again; a HEAD says its
size without making it. `?path=…&kept=…` is one file, for a picture the page shows: the bytes `kept`
names, wherever the app has them (the file of that name, another with those bytes where it was renamed
in a draft, or an earlier version's, kept in the app's history); `path` gives it its type and name.
Both are the owner's alone, checked with the server each time they are used (`private, no-cache`,
answered 304 before anything is read while the server still has those bytes), sent under the sandbox
policy and as a download, so an SVG opened at its address runs nothing. Every file is checked against
its SHA-256 as it is read; a copy the runtime cache keeps that is not those bytes (a damaged pack, or a
built site's two files whose names differ only in case, one file on a disk that does not tell case
apart) is read past, from `project.json` itself. A pack that cannot be read whole is answered `503
media_unreadable`, in its own words. A save names each media file the server already has (`{kept}` in
place of its base64; the page compares the bytes of any file the size of one it was given names for),
and the server takes those files' bytes as the single file finds them: from the version at
`expectedVersion` by name or by bytes, or from the app's history, so a draft made before the app was
changed elsewhere can still be published over it. The cheap checks come first (how many files, their
names, what the project would hold, since a few names can stand for one large file many times over).
One the server has nowhere is refused by name ("… is no longer on the server as this page had it. Add
the file again, or reload the page."), and nothing is installed. So a change to one page uploads that
page, not every picture and model again. `PUT …?media=refs` answers with the media named the same way,
and so does a data import (`POST …/native/import?media=refs`). Anything that asks without
`media=refs` is sent and may send every file in base64, as before. The names are kept with the
runtime cache (`kept` in its summary); one written before them is made again the first time it is read.

PHP holds a project several
times over while it is installed or first opened, so FormLogic raises `memory_limit` to 96 MB plus
four times the project's size (at most 1.5 GB) where the host allows it, and refuses an upload it
cannot make room for with `413` (`memory_limit`) before reading it. A host that forbids raising it
needs `memory_limit` of at least 352M for the largest app (`php_value memory_limit 384M` in
Apache, or php.ini). The largest app is sent as about 86 MB of JSON, and FormLogic takes a body of up
to 96 MB there: a proxy in front of PHP must allow as much (nginx: `client_max_body_size 96m;`;
Apache's own default allows it). The browser action bridge currently limits an individual message to 32 KB.
At most four native workers run concurrently across apps in one storage root (`NATIVE_WORKERS`, up
to 64), with a 25-second worker deadline; a request waits up to three seconds for one before it is
answered busy (`429`). One app holds at most two of them at a time (`NATIVE_WORKERS_PER_APP`), and
all the apps of one account hold at most every worker but one between them
(`NATIVE_WORKERS_PER_OWNER`: three of the default four), so one account's busy apps always leave a
worker for another account's. A request over either share waits the same three seconds for one of
its own to finish, and is then answered busy. `NATIVE_WORKERS_PER_OWNER=0` turns the account's
share off, for a site that hosts one account's apps; a site with a single worker has none to
leave and keeps no such share. Every request that asks for a worker names the app's owner to the
host first: through the app's page, its API, a flow, a member's plugin, and App AI's deliveries
and parts. The marketplace's live demos are all one account's apps (`marketplace-sandbox-owner`),
whatever listing they are, so visitors trying them hold at most that one share between them, and
a classic demo drawn on the server holds one of those workers while it is drawn (busy is a `429`,
as for any request). A site's own plugin belongs to no account. A site that hosts apps for many
accounts still raises `NATIVE_WORKERS` to what its server can run at once.
This is an initial capacity limit, not a production concurrency benchmark. Saves to the app's
browser storage are not counted against the frame's four calls at a time.

**A newer version, in the page where the app is open.** Whoever has the app open sees a version its
owner publishes (from the workspace's editors, `git push`, or an AI's tools) in the page where the
app is already running, without reloading it: the app goes on from where it stood, with its
variables and open page, where only its markup or styles changed; it starts again where its logic
changed (what the person had typed and not saved goes with that, as on a reload); and a version
that does not parse or will not start is kept back, with the last one that worked still on screen
and the problem said over it. The runtime GET tells the page so
(`updates: "live"`, to everyone it admits; never for a plugin's pages) and how far apart to ask
(`updatesEvery`, in seconds: 20 for the owner, who is the one publishing, 60 for everyone else);
the page then asks for the version alone while it is looked at (`GET /api/app/{slug}/native?only=version`,
admitted exactly as the project is and answering `{version}` and nothing else: on coming back to
the tab, and at that interval), fetches a newer one as an opening is fetched (its media only
if they changed) and hands its files to the running frame (SoftN v0.0.39's `formlogic:update`).
The asking is counted apart from the app's own calls (a budget of its own for each person or
address in each app), so a room of people behind one address asking cannot slow the app itself; a
check that is refused is simply asked again at the next turn.
Only the files travel that way. A version that differs in anything a frame is opened with (its
access or storage, the engine the server runs it on, the origins it may call, the files
permission, what it asks of FormLogic), a runtime from before v0.0.39, or a frame that answers
`reopen`, is opened in a new frame, as every newer version was before.

**An app of more than one page file.** A link from one page file of a web app to another
(`<a href="about.html">`, or `location.href = "about.html"` in its code) opens that page in place,
from SoftN v0.0.40's frame on (it says `places: 1` when it is ready); before it, the frame was taken
to an address of this site, and the app was stopped. Another page file is a fresh run of the app on
the same stored data. The frame says where the app is, one string a host keeps as it came
(`/about.html`, `/docs/guide.html`, `/#settings` for a named page inside the main page), and
`NativeAppView` puts it after the `#` of the page's address when the app has the page to itself
(`/app/notes#/about.html`), written in place of the address shown and never as a step back. Opened
with such an address, the app starts there (`init.place`, held to the shape of a place first, and
by the frame to the app's own pages: anything else is its main page). A preview inside the
workspace follows the links too and keeps the workspace's own address.
`ui/e2e/softn-app-page-links.spec.ts` runs all of it in a browser.

A link is read from the page that shows it (one written in an imported part, from the page that
imports it), and it opens a page file of the app or a place on the same page (`#top`).

**Links out of the app.** The frame's sandbox is `allow-scripts` (and `allow-downloads` where files are allowed): it may open no window, and
an address it goes to in place of the app is a page of this site, which refuses to be framed. A
frame that keeps its links (the runtime's `features` name `links/1`, and `ready` says `links: 1`;
from SoftN v0.0.41) never leaves the app for a link the person clicks. A link to another site, a
mail address or a phone number comes to this page as `{ type: 'link', href }` on the app's port:
`HostedAppFrame` reads it again (`lib/outsideLink.ts`: http, https, mailto and tel only, at most
2,000 characters, printable, no name or password before a host) and shows it over the app
(`OutsideLinkBar`): "This app links to example.com", the whole address under it, and Open link,
which opens it in a tab of its own (`noopener noreferrer`), or Stay here. Nothing opens until the
person presses Open: the app is anyone's code, and the bar names the host as the browser reads it,
so an address dressed as another site's is seen for what it is. Open is a button, not a link (a link
is followed by a middle click, a drag or its menu too), and does nothing until the address has been
on screen 600 ms, timed from before it is painted and again for each newer address; a press begun
sooner starts that over, so a run of taps meant for the app never reaches it. The bar is shown only
right after a press of the person's (a press in the frame is this page's user activation too): an
app whose code runs in the frame's own scripts could post a link with no click. A mail address or a
number opens in a tab of its own too, so a web mail handler never takes this page. Any other link (a page file that is not there, `about`, `/`, a
folder, a stylesheet, one of the app's pictures, a `data:` address) does nothing and is said in the
frame's console. A frame before that left every such link to the browser, which took the frame off
the app, and the app was stopped ("This app tried to navigate away and was stopped"); the notice now
has "Open the app again", which opens it in a new frame. Each case was followed in a browser with
each frame. From SoftN v0.0.42 the frame holds each click that may follow a link, from before any
of the app's code runs, and decides it once the click is over, on the link as it is then: v0.0.41's
frame decided it earlier, and an app that changed a link's address while it was being clicked
(after `@click.stop`, in a microtask, from a window listener of its own) took the frame where it
then pointed. An address on this site, by its host, is never handed over as a link from v0.0.42;
this page refuses one from an older frame too. What this page is told is the same. An install through the AI tools warns of the links it can read that go nowhere, in the
words of the frame installed (`SoftnAppTools::warnings`, `RuntimeEngineService::LINKS_FEATURE`), and
the guide served to AIs says how a link is written.

**3D scenes.** `Scene3D` runs in the frame with what SoftN v0.0.40 added: a scene made in Blender
played from one `.glb` through the file's own cameras, light from a panorama (an `.hdr` one was
run; an `.exr` is kept as media too and read by a piece of its own), depth of field and occlusion,
each from a piece of the runtime the frame fetches only when a scene asks for it. A media file
may be 32 MB for that (one `.glb` of a one-minute film was 23.7 MB).
The pictures inside a `.glb` are drawn from SoftN v0.0.41's frame on, whose own content policy
names `blob:` in `connect-src` (three.js reads them from `blob:` addresses the frame made; no
network), and a page reads a `.json` among its files with `fetch()` (`fetch("data/levels.json")`),
as it does in SoftN Web. With v0.0.40's frame a model was drawn in its materials' plain colours and
such a fetch answered 404 (a `.txt` or `.md` under `assets/` was read). `ui/scripts/check-zipp-sharing.mjs`
takes `blob:` beside `data:` in the frame's policy, and nothing else. A whole film made in Blender,
its data in `.json` and its model textured, was played through on the local site with that frame.

**A throttled call, as the app's page sees it.** FormLogic refuses a call before the app's backend
runs in three cases, and the page's `softn.net.fetch` is answered the same way for each:

```
status 429
body   {"error": "Too many requests.", "code": "rate_limited", "retryAfter": 2}
```

`retryAfter` is how long to wait before trying again, in whole seconds. A page can wait exactly that
long and tell the person, instead of guessing.

| What refused it | `retryAfter` |
|---|---|
| One account (or, for a visitor, one address) made more calls in an app than its allowance | until the next call is allowed: 1 or 2 |
| Every native worker was busy for three seconds | 2 |
| A fifth call from one frame while four are in flight | 1 |

- **The allowance is a token bucket**: 120 calls at once, refilled at two a second (120 a minute, as
  before). A burst spends what is saved up and is then slowed to two a second; it is never locked
  out for the rest of a minute, as it was while the minute was counted whole. The app's page loads
  count in the same allowance.
- The HTTP answer underneath (`POST /api/app/{slug}/native/request`) is `429` with
  `{error, message, retryAfter}` and a `Retry-After` header; the frame hands the page the body above.
- The app's own host limit (SoftN's `config.server.requestsPerMinute`, counted by address in the
  app's runner) answers `429 rate_limited` too, with no `retryAfter`: wait a few seconds.
- A call refused this way never reached the app's backend, so nothing was written: it is safe to
  send again, with the same idempotency key where the app uses one.

### Source and records walkthrough

The following screenshots show the current local interface with a fictional Service desk project.

![Private backend source with syntax highlighting, file selection and publishing](images/native-backend.jpg)

Use **Screens** for `.ui` interfaces and their client logic. Use **Backend** for private `.logic`
handlers. Both editors have line numbers, word wrapping, search (`Ctrl/Cmd+F`) and light/dark
colours. Edits stay in a draft until publication. Existing SQL migrations are read-only; add
new numbered migrations when changing the schema.

![App database with a table selector, filtering, creation and pagination](images/native-records.jpg)

Choose a table, then **Add record** or **View → Edit record**. Automatic IDs and database
defaults can be left unset. NULL and empty text are separate choices. Saving uses the full
record, not its shortened list preview. Close and refresh a record if a conflict is reported.
Deletion requires confirmation and honours foreign-key rules, including cascades.

<img src="images/native-record-editor-mobile.jpg" alt="Mobile editor with a full request title, read-only primary key and save/delete controls" width="360" />

### Owner record API

These session-authenticated endpoints are for the FormLogic project owner, separate from
visitor accounts inside the hosted application. POST requests require the session's CSRF
header. The shared demo can browse a native project and its records read-only: its reads skip
the runtime preflight and answer `readOnly: true`, its writes (install, record actions) are
refused with `403` `demo_readonly`, a table export is refused with `403`, and its installed app
does not run. Record requests have
their own limit of 180 per minute per account (the data manager sorts, searches and edits cell by
cell, so it asks more often than the earlier browser did), separate from app publication requests; the demo
account's reads are counted per account and client IP, since every demo visitor shares it.

| Request | Result |
|---|---|
| `GET /api/apps/{id}/native/records` | Available application tables. |
| `GET /api/apps/{id}/native/records?table=items&offset=0` | Up to 50 previews, the effective `offset`, `limit`, `offsetLimit`, `end` (`more`/`limit`/`end`) and `hasMore`, schema/field metadata, and `keys` aligned to the returned rows. |
| `POST /api/apps/{id}/native/records` | Read a full record, create, update or delete using the action body below. |

```json
{"action":"read","table":"items","key":{"id":"1"}}
```

Read returns `record.values`, `record.fields` and `record.revision`. Keep the revision for
the next update or delete. Use the `keys` from the list response rather than deriving IDs
from shortened previews. Key values and editable numeric values are returned as strings
so large SQLite integers are preserved.

```json
{"action":"create","table":"items","values":{"title":"Arrange a site visit"}}
```

Omit a field to use its database default. Supply JSON `null` explicitly for NULL.

```json
{"action":"update","table":"items","key":{"id":"1"},"revision":"<revision from read>","values":{"title":"Confirm the site visit"}}
```

Only send changed, editable fields. Primary keys remain unchanged. Generated and binary
fields are read-only; secret columns and internal host tables are excluded. Text over
100 KB is not returned as editable content. A complete visible primary key is required to
edit/delete, and tables needing required private/binary values must be populated through
the app. Database constraints are enforced inside the write transaction. Stale or missing
records return 409; database constraint failures return 422. Successful mutations return
`{"saved":true}` and queue enabled record automations with the committed write.

```json
{"action":"delete","table":"items","key":{"id":"1"},"revision":"<revision from read>"}
```

The API does not present a confirmation dialog: integrations must obtain the intended
user action before requesting deletion. As in the UI, owner writes bypass the app's backend
functions. They are maintenance operations, not a replacement for application validation.

### Record changes and signup flows

Open **App Studio → Automations → Connect database event**. Choose a SQLite table,
whether a record is created, updated or deleted, and an existing flow. Enable the flow
when ready. For an app that inserts accounts into `users` after verifying its own sign-in,
select **users → Record created**. If the app creates provisional users earlier, use its
actual registration table/change and a trigger condition that reflects completed signup.

In a hosted web app, open **Overview → Add a form** to create a form or attach an existing one.
**Forms** and **Form records** then appear beside the web editor and the app's **Data** section.
In an app created from forms, open **Forms → App database** for an imported project's SQLite
tables and backend code. Select a table to browse its records. You can also reach the project
from **Records → App backend & database** or **Screens → Hosting & app tools**. Backend edits publish a new source
version while preserving records. The database viewer has desktop tables, mobile record cards, expandable details, refresh,
50-row pagination and a filter limited to the current page. **Add record** creates an entry;
**View → Edit record** loads its full editable values and provides save/delete controls.
Owner maintenance applies database constraints and connected automations. It does not call
the app’s `.logic` validation functions; use the app itself when those rules are required.

The trigger picker creates an ordinary app flow binding. API/MCP clients can configure it
with `POST /api/apps/{id}/flow-bindings`:

```json
{
  "event": "app.record.created.users",
  "flow": "welcome-user",
  "mode": "async",
  "enabled": true,
  "inputMap": {
    "record": "$event.data.record",
    "table": "$event.data.table",
    "operation": "$event.data.operation"
  }
}
```

Use `app.record.updated.TABLE` or `app.record.deleted.TABLE` for other changes. Table names
must be simple identifiers, at most 63 characters. Events contain `appId`, `eventId`,
`table`, `operation`, `record`, and `recordPreview:true`. Created/updated events contain the
new row; deleted events contain the old row. Previews include up to 40 non-secret columns,
with text shortened to 400 characters and binary values omitted. Oversized encoded flow
snapshots use an empty record and `recordTruncated:true`. Do not treat a preview as a full
database export. Add conditions and change input mapping in the flow's Triggers panel.

The trusted host captures changes inside the same SQLite transaction as the application
write. Rolled-back writes do not emit events. Migrations and existing records do not replay
as signups. Only enabled bindings on enabled flows capture changes; manual bindings do not.
Pending events retain the binding IDs present at write time. Disabled/deleted targets are
skipped on delivery. A durable private outbox retries failed queue delivery; idempotency
keys prevent duplicate queue entries. This does not guarantee exactly-once external side
effects inside a flow. At 10,000 pending events, new subscribed writes stop until delivery
recovers instead of silently discarding events.

Events normally enqueue inline after commit. Run the dispatcher every minute, or
under a process supervisor with `--watch`:

```sh
cd formlogic/backend
php bin/native-record-dispatch.php
```

It delivers what an interrupted request left behind, and runs the flows the cloud can run,
including the ones started by records that other flows wrote; a pass starts no flow after 50
seconds. A flow runs in the cloud when its execution location is `cloud` or `auto`, every node
is one the cloud runner has, and its binding asks for nothing only a client can do. The server
applies the binding as a browser does: a condition that is false or fails cancels the run (it
uses no flow credit), the input map builds the inputs from `$event`, and `timeoutMs` ends the
run, within the cloud's own 60 seconds. With no input map the flow is given the whole event as
its inputs. The `formlogic.submitResponse`, `formlogic.updateResponse` and `formlogic.store`
output actions are applied; a binding with any other output action waits for a client.

A flow that writes the table it follows starts itself again. Each such run is a child of the one
before it, and the chain ends after 16 levels with the reason in Run history. Give the binding a
condition that is false for the flow's own writes.

For every other flow, keep a connected OAIY executor online for unattended execution, or open
the authenticated FormLogic member runtime. An app using its own sign-in does not grant that
visitor FormLogic flow execution permissions. Use Run history to distinguish queued work from completed work. Native event
support requires the prepared host's `recordEvents:1` protocol capability.

### Preparing the optional native runtime

The local preview requires PHP 8.2+, PDO SQLite and `proc_open`, and, unless the installed
Softn release carries `softn-runner` for this machine (v0.0.26 on, Linux or Windows x86-64),
Node 24.19+ with `node:sqlite` and its authorizer API. Updating an installed app also needs the
`sqlite3` PHP extension (it restores the database if the update fails). For Node, set
`FORMLOGIC_NODE_BIN` to the absolute Node
executable in the backend operator environment. From the FormLogic repository root, run:

```sh
node scripts/fetch-softn-release.mjs
cd formlogic/ui
npm run build
```

The fetch script installs the native runtime together with the browser runtime and editors
from the latest Softn release, and refuses a release whose native host protocol is not the 1
this FormLogic speaks or whose ZIPP artifact differs from FormLogic's vendored identity.
Generated server assets go in `backend/resources/softn-native/`; the browser runtime goes
in `ui/public/hosted-runtime/`. An older browser runtime is rejected with an update message.
The shared release preparation action installs all three the same way. The package script
checks these artifacts before staging a release. Source installations must install them
explicitly (from a Softn source checkout: `SOFTN_REPO=... node scripts/prepare-native-runtime.mjs`). A host without compatible
Node or native modules reports native hosting unavailable; the frontend also checks editor assets.

Persistent app data is under `backend/storage/native-apps/<sha256(appId)>/private/`, outside
the public document root. Back up this whole installation with SQLite-consistent snapshots,
including `config.json`: its private encryption key is required for the app's existing data.
Account/form export jobs do not yet include this directory. Installed source and project
metadata sit alongside it.

#### How an update is applied, and what happens when it is interrupted

An update holds the exclusive management lock and works through fixed phases, each recorded
in `private/install.json` (the install journal) before the phase's work begins:

| Phase | What has changed on disk |
| --- | --- |
| `staged` | The new source and media are staged beside the installation; nothing active has changed. The journal already names every file the update may create. A first install creates `private/config.json` in this phase. |
| `config-changed` | `private/config.json` carries the new capability list; the previous file is kept as `config.previous-<op>.json` and the previous `project.json` as `project.previous-<op>.json`. The pre-install snapshot is taken and checked in this phase. |
| `activating` | A verified pre-install snapshot (`pre-install-<op>.sqlite`) exists when there was a database; the source swap is about to happen. |
| `source-activated` | The new source is in `app/`; the previous source is in `previous-<version>-<op>/`. |
| `migrated` | The runtime validated the manifest and applied migrations against the real database; `project.json` is being replaced. |
| `metadata-promoted` | `project.json` names the new version: the new generation is complete. |

The journal is removed when the update is complete. If the PHP process is terminated at any
point, the journal stays behind, and the next operation to touch the installation (a request,
the records browser, a backup, event delivery, or another update) settles it under the lock
before doing anything else: a journal at `metadata-promoted` is rolled forward (snapshots,
backups and the older source retired); any earlier phase is rolled back, restoring the previous
source, the database from its verified snapshot, the previous configuration and the previous
`project.json`, then deleting every snapshot and backup the journal names. A first install that
did not finish is rolled back to nothing (its fresh database, configuration and `project.json`
are removed) and can simply be retried. Every rollback step is checked. If one cannot complete,
the journal is kept in phase `recovery`, `private/recovery-required` names what is unfinished,
and every input the operator needs (the staged source, the previous source, the snapshot, the
configuration and project backups) is retained. A journal that reads but cannot be decoded is
treated the same way (one that momentarily cannot be read at all only answers busy). While the
journal is in `recovery`, runtime, records, backups, event delivery, updates and restores refuse
as needing operator recovery rather than as an update in progress, and nothing the journal names
is overwritten or cleaned up. On the owner's routes (project, install, records) that refusal is
a `503` with code `recovery_required` and the recovery text, server locations replaced by
labels relative to the installation; visitors of the app runtime and the shared demo get the
generic `503` "native app host is unavailable". The full text also goes to the PHP error log
and `private/recovery-required`. A request that races another reader for the lock may still get
a busy `409`, and the app runtime answers `409` while an update holds the lock, since it reads
the project under the lock rather than serving a `project.json` an unfinished update left.

The recovery is finished only when the operator has put the installation back together by hand
(using the inputs listed in `private/install.json`) and removed **both** `private/install.json`
and `private/recovery-required`. Removing only the marker does not unblock the app: the next
operation finds the journal still in `recovery` and writes the marker again.

For an update of an existing database, snapshot rollback uses SQLite's online backup API (the
`sqlite3` PHP extension) to restore into the existing file in one SQLite write transaction. It
never overwrites the file or deletes its WAL/SHM sidecars outside SQLite. An idle retained
connection remains usable; a WAL reader can finish its previous read snapshot and sees the
restored generation on its next transaction. A competing writer or rollback-journal reader is
waited out (up to 1.5 s per attempt, retried within about 2.5 s in all); a lock that lasts
longer fails the database step, keeps the recovery journal and its inputs and leaves the live
database as it was. Updating an installed app is refused, with nothing changed, on a host
without `sqlite3`; serving, first installs and account-backup restore do not need it. See
[Native database rollback safety](NATIVE_ROLLBACK_SAFETY.md) for the details, the known limits
and the commands for the manual restore.

Every file the host publishes (`project.json`, `config.json`, staged source and media, the
journal, the marker) is written completely or not at all: to a private temporary file beside
the destination, with the byte count checked against the bytes intended, flushed, then renamed
into place. A short write (a full disk, a quota) fails the update and leaves the previous file.

Every entry point takes the management lock before deciding anything: whether the installation
exists, whether an update was left unfinished, whether recovery is required, and — for app
requests — that the generation the access decision was made against is still the one
installed (otherwise `409`, and the client reloads).

Owner-authorized project updates refresh the host's supported capability list while retaining its
identity, encryption key and crypto domains. One previous source version is retained after a
successful update; staging directories are discarded.

#### Records browsing window

The Records view reads pages of 50 rows in primary-key order (the data manager asks for 25, 50,
100 or 250, in the order of any shown column), and a page may start no further
than offset 100,000 (a bounded browser, not a full-table scan). Every response says which
offset it actually used (`offset`), the page size (`limit`), the window (`offsetLimit`) and
why it stops: `end` is `more` (a next page exists inside the window), `limit` (rows exist
beyond the window) or `end` (the last page). A requested offset past the window is clamped
and reported, never silently repeated under a new page number; `hasMore` is true only for
`more`.

### Coffee.Dating validation and remaining integrations

The local review imports Coffee.Dating Cafe 0.5.0, preserves its 37 routes and 3 migrations,
and exposes its 28 real tables in Records. Its café interface renders on desktop and mobile,
and app-scoped browser storage survives reloads. A separate native notes app tests an actual
browser → FormLogic → ZIPP → SQLite write and trusted membership identity.

Coffee.Dating's original source/archive and production records remain untouched. Its own
phone-code login is preserved, but real sign-in still needs an operator SMS delivery adapter
and credentials. Development codes are disabled. Photo upload processing is not connected;
`/api/meta` reports `photos:false`. No live SMS, photos, dating accounts or public domain were
created by these checks. Native database export/restore UI and production load testing remain follow-up work.


### AI creation and embedded editor installation

Chat and MCP share native app tools. Call `create_app`, then `get_native_app_template`;
customize its `project` and call `publish_native_app_project` with `expectedVersion: 0`.
Read `get_native_app_project` before updates (use `file` for one source file), then use
`update_native_app_files` with the current version. `list_native_app_records` lists tables
or a paginated table. Owner/app scope and apps/screens write permissions still apply.
Over MCP, `list_native_app_versions` and `get_native_app_version` read the app's history of
versions (what one differs by from the app now, or one of its files), and
`restore_native_app_version` goes back to one as the next version, as the History section
does: who may enter, where it opens and the database stay as they are. FormLogic's chat does
not have these three; the person goes back on the History section.
Installing a project does not publish the parent app to visitors; use the publish step.

The editor assets come with the Softn release `node scripts/fetch-softn-release.mjs`
installs (`public/app-editors/{builder,studio}` with the editor bridge protocol in its
`manifest.json`); deploy that directory with the UI. To build them from a Softn source
checkout instead, set `SOFTN_REPO` in `formlogic/ui`, install the Softn workspace
dependencies, build its shared packages, then run `npm run build:app-editors` before
`npm run build`. Generated editor assets are ignored by Git and excluded from the FormLogic
PWA precache. The shared release preparation action installs all three artifacts (hosted
runtime, embedded editors and native backend runtime) from the release. The UI prebuild checks
editor manifests and asset hashes; packaging repeats those checks and validates native runtime
modules. Missing assets or a mixed ZIPP version stop the build. Local development uses the
checked-out sources; both repositories' matching commits must be pushed before running the
remote package workflow. No workflow is started by this local preparation.


### Studio's AI requests

Studio asks FormLogic, not a provider, for each model round, through the user's default AI
source (Settings → AI). A Studio that announces the bridge's `aiTools` capability is offered
it back and may send its tools with a request; FormLogic passes them to the source as native
tool calls and returns the model's calls for Studio to run. Site AI and a browser AI service
that speaks OpenAI `/chat/completions` (OpenAI, Ollama, LM Studio, or Custom HTTP without a
request template) take tools. FormLogic Desktop and a templated Custom HTTP service answer
`tools-unsupported`, and Studio continues with tool calls written as text on the same source.
An older Studio announces nothing and gets exactly the text exchange it always had.

### Editing checks and draft safety

Studio cannot return a draft while an AI turn is generating. Wait for completion, or use
Stop generating before Review changes. Cancelling a request releases the FormLogic bridge
for the next turn and late replies do not change the draft. Closing an unpublished hosting
draft asks before discarding it. Existing version checks still apply when publishing.

The local integration suite (`ui/e2e/app-editors.spec.ts`) covers canvas property edits,
AI cancellation/retry with a deterministic provider response, mobile chat, publishing and
a subsequent real SQLite write. It also checks private named actions and a separate copy
of Coffee.Dating with media, backend source, routes and application-managed sign-in preserved.
Real provider/model quality and production load testing are separate checks.

Embedded Builder’s Data tab directs hosted database changes to FormLogic. Its standalone
XDB designer remains available when Builder is run independently; local XDB collections
are not a substitute for the native app’s SQL migrations or existing hosted records.

### Updating the shared engine locally

Normally nothing is updated by hand: a Softn release carries its ZIPP release, and `node scripts/fetch-softn-release.mjs` installs it. To run against a Softn source checkout instead, run `npm run fetch:zipp` in that checkout (Softn installs the ZIPP release its Cargo tag names, verified against ZIPP's `SHA256SUMS`). Then, from the FormLogic repository root, run `SOFTN_REPO=<checkout> node scripts/sync-zipp-from-softn.mjs` and `node scripts/prepare-native-runtime.mjs`. From `formlogic/ui`, rebuild with `npm run build:hosted-runtime`, `npm run build:app-editors`, and `npm run build`. The sync script runs Softn's own `fetch-zipp-release.mjs --check` first, then copies the whole installed release (glue, declarations, WASM, licences, `BUILD-INFO.txt`, both `SHA256SUMS`, `SOURCE.json`) and checks it is one consistent ZIPP release; when that release records a web variant, it copies the checkout's `wasm-zipp-web/` to `vendor/zipp-wasm-web` under the same variant check the release install applies, and when it records none, it retires a web tree left there (a `zipp-web` tree the engine's `SOURCE.json` does not describe, or a described one with no tree, is refused by the prebuild checks).

The combined engine runs Python as well as JavaScript. An embedded app's CLIENT logic may be written in Python: a client file whose name ends `.py` is Python, and the app is then served only on `zipp-web-python` (above). Backend actions, native backend handlers and FormLogic's own expressions stay JavaScript, so a `.py` file under `server/`, `backend/` or `private/` is refused at publish rather than installed where nothing can run it. No CPython environment, pip packages or GPU host adapter is installed by this update.

### Cloudflare analytics and local OAIY

The app shell permits Cloudflare's optional Web Analytics beacon and collection endpoint when the site owner enables automatic injection. FormLogic does not inject analytics itself. Keep Cloudflare Web Analytics injection disabled for `/hosted-runtime/*`, `/app-editors/*`, `/screen-host.html`, and `/install.php`; these embedded/setup documents are not analytics entry points. See [Cloudflare Web Analytics rules](https://developers.cloudflare.com/web-analytics/configuration-options/rules/). Do not add third-party scripts to custom-screen sandbox policies.

Opening a hosted app does not discover local OAIY unless this browser is already paired. Use the connection panel to discover and pair OAIY explicitly. A paired runtime can still report connection refused while OAIY is closed; disconnect it to stop reconnecting, or start OAIY on the computer viewing the app.
