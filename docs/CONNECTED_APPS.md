# Connected app workspaces

[Documentation home](../README.md) · [Host a custom app](HOSTED_APPS.md) ·
[Connect your AI](FREE_PLANS_AND_AI_SETUP.md) · [MCP reference](MCP.md)

For numbered SoftN apps, see the [connection wizard, qualification ledger and adapter guide](connections/README.md).

For independent mining apps, see the [opt-in pilot](workspace/mining.md) and
[five-minute walkthrough](workspace/walkthrough.md). These connections start
disabled and require an owner to approve each mapping. Existing shared forms
and standalone apps need no changes.

Use a connected workspace when you want an editable app interface over forms
and records that already live in FormLogic. The client is an editable app project; FormLogic
supplies the authenticated host, navigation and data permissions. OAIY adds local
models, device plugins and flow execution when your app needs them.

## Create a connected dashboard

In the app studio, open **Screens** and choose **Create connected dashboard**.
This publishes an editable client project that lists current forms and tools, shows
permitted recent records, and opens existing form screens. Choose **Use as app home**
to use it as the landing screen. The original home is retained and can be restored.
This starter does not automatically convert existing dashboard chart widgets.

**Download starter** exports a project ZIP without account tokens, provider keys
or private backend actions. Its host bridge uses `workspaceInfo`,
`workspaceRecords {formId}` and `workspaceOpen {formId}`. Every operation resolves the
current app, confines forms to that app and retains server-side record permissions.
Live records require a compatible authenticated FormLogic host.

Canonical source is in the sibling repository at
`softn.com/examples/formlogic-workspace`. Run `node scripts/sync-workspace-project.mjs`
from `formlogic/ui` after editing to update the UI and PHP resource copies together.
Private actions stay in `package.actions`, using `onRequest(ctx)` and the existing
per-app SQLite API. Publishing requires `expectedVersion` to protect newer edits.

## Bring Aokie into an existing app

### Hosted SoftN apps

Open the app as its owner and choose **Overview → Aokie receptionist → Set up Aokie**.
The setup is optional and works with an uploaded `.softn` file or the main app
from a business pack. A standalone container does not include FormLogic's owner tools.

1. Choose a receptionist you own. If you need one, open **Aokie starter**, review
   the permissions, install it and **Refresh list**. Use a separate receptionist
   for each business to keep their records separate.
2. Read the suggested questions for your business. You can edit and copy the
   brief without sharing any records. To work from the business app, check
   member permissions first. App-wide permissions can expose past and future
   calls and appointments, including contact details. Order apps also share
   Orders. Choose **Share** only after checking the full list. Automation and
   device permissions stay in the Aokie source app.
3. Open **Configure greeting and brief → Review Aokie settings**. Check the
   selected receptionist and any existing wording before saving. A new record
   uses OAIY with outbound SMS off. On order desks the reviewed settings include
   a receiving app and, for Food Orders, business information. An active brief
   can apply on the next call for everyone using that receptionist.
4. In **Receptionist Settings**, add the business name, hours and verified service
   details. Use **Device Setup** and the guide below to connect OAIY and a paired
   phone. Choose **Save & apply now** in Receptionist Settings when ready.
5. **Open front desk** shows the shared records. For an agreed booking time,
   the booking brief asks Aokie to record an appointment request. Support and
   enquiry briefs collect messages for staff. Order desks have **Open orders**.
   Staff check availability and complete the transaction in the original app.

**Dog Walking** also offers **Review walk requests** in the owner’s Overview.
Choose a pending appointment and use **Read transcript** if it came from a
call. Verify the date, time and customer details and enter the dogs, suburb
and duration. Check the displayed finish time and allow for travel.
**Confirm walk** checks one walker’s schedule,
writes the walk and then marks the appointment confirmed. A repeated request
cannot create another walk. If the second step fails, check both records before
contacting the caller. Later edits and cancellations need updating in both places.
Keep keys and access codes out of notes.

### Phone orders and food pickup

Use Aokie Receptionist **1.3.1** and Food Orders **1.1.0** or later for
ticket recovery and improved call handling. Existing receptionist installations need the
[reviewed upgrade](AOKIE_OPERATIONS.md#the-oaiy-route). Review any skipped
changes, especially the Orders and Receptionist Settings forms, the
`after-call-actions` flow and the appointment request flow.

1. Share the records, then save the reviewed order brief. Saving the receiving
   app ID switches this receptionist to order requests and stops new phone
   appointment capture. Sharing alone does not change the receptionist.
2. Choose **Check OAIY routing**. The connector should point at the Aokie
   receptionist that owns the flows. If needed, review the current account-wide
   assignment before confirming a change. Only one receptionist per connector
   receives events on an account at a time. Check the desktop, phone and
   background model using [Aokie operations](AOKIE_OPERATIONS.md#check-each-connection).
3. For **Food Orders**, add dishes and prices to your live menu. In **Configure
   greeting and brief** select **Review Aokie settings → Use current menu**.
   Check the business information before saving. This copies a snapshot of
   available dishes, excluding samples. Refresh and reapply it when prices or
   availability change. If the 4,000-character limit is exceeded, enter a
   shorter selection manually. Aokie should defer other questions to staff.
4. After a completed incoming call, check **Open orders** and the receptionist's
   follow-up tasks. **Read transcript** uses the owner's existing access to
   the linked receptionist and shows only turns for this call. It shares no
   extra forms. The transcript and model may be incomplete. Check the actual
   request, callback number, dietary details, price and pickup time with the
   customer and kitchen. For changes or cancellations, find the original ticket
   and follow up directly.
5. In **Food Orders → Overview → Review food orders**, match each line to the
   live menu. **Refresh menu** keeps your customer details and notes. Review
   changed prices and match any renamed dishes again. Editing the ticket clears
   approval. Enter verified kitchen instructions separately. **Send to kitchen**
   saves one ticket per source call and marks the shared request confirmed.
   The kitchen verifies item names, prices and availability and calculates the
   total. If updating Aokie fails, reopen the request and compare it with
   the existing kitchen ticket. **Update Aokie only** checks the ticket
   again and updates the request without placing another order. Cancelled
   tickets cannot be confirmed this way. Manage preparation, collection
   and later changes in Food Orders. No payment or notification is sent by this
   action. Other order apps use the shared Orders form for manual fulfilment.

To disconnect, review the brief and select **Turn off order routing on save** if
applicable. Revise any order instructions and remove old menu details. Under
**Manage Aokie → Manage attached forms**, detach Calls, Appointments and any
shared Orders form from the destination. Records and phone service remain in
Aokie. Manage answering separately in OAIY.

### Forms apps

1. Install the Aokie starter from the marketplace or MCP starter tools.
2. In the destination app's Screens section, choose **Add from another app**.
3. Select the Aokie source app and the forms to share. Sharing keeps automation
   in its current app.
4. If the destination should own the automation too, choose **Move automation
   here too** and review the connector capabilities. This includes all source forms.
5. Review **People & roles**, connect OAIY, and configure the destination in
   **Device Setup**. Check both apps after moving.

Sharing retains the same form IDs and records in both apps. Moving also moves flows
and bindings, copies connector scripts/services, and pauses source scripts.
Destination branding, dashboard and roles remain. Active source flow runs,
incompatible connector settings and conflicting machine keys are rejected atomically.
Reload open source tabs after moving: they may have cached event handlers. The action
does not erase the source app or grant access to destination members.

### Connect the desktop and verify the result

The two connections have different jobs:

| Connection | Purpose | Where to check it |
|---|---|---|
| Browser pairing | Approves this browser's access to OAIY's local API and AI providers | FormLogic **Connect your AI**, then OAIY **Connections** |
| Linked FormLogic account | Gives OAIY scoped access for account-backed events, records and remote flow commands | OAIY **Connections → Linked account** |

Install and start the native Aokie plugin in OAIY separately from installing its
FormLogic starter. Follow Aokie's phone setup, then confirm it reports ready.
Installing a pack does not install native software or pair a phone.

By default, OAIY answers the calls: under **Receptionist Settings → Where calls
go**, **OAIY (this computer)** is the first and recommended route. OAIY Voice hears
and speaks, and the Front desk agent in OAIY's Agent app talks, using the model in
OAIY's Engines. FormLogic sends the greeting and the receptionist brief, screens
callers, answers bookings and lookups through the pack's flows, and keeps the
records. Missed-call callbacks are switched on in **OAIY → Agent → Phone**. The
settings page shows whether OAIY is reachable and where Aokie sends calls. It has
a **Use OAIY** action for a receptionist still on another route. See
[Aokie operations](AOKIE_OPERATIONS.md#the-oaiy-route) for what lives where.

After sharing or moving, open the destination app's **Front desk** and confirm it
shows the intended forms. Perform an authorised test interaction and inspect
the resulting call, transcript, appointment or follow-up record. An appointment
request is not a confirmed booking until its booking flow succeeds. Check OAIY's
plugin logs and FormLogic's flow run history if an expected record does not appear.

## Build through an external AI

`/ai-setup` provides public onboarding; `/llms.txt` describes the tool workflow.
OAuth consent, account verification and hardware pairing still apply.

1. Use `get_started`, `list_apps` and `get_app` to inspect the target app and forms.
2. Use `get_workspace_template` (`template: "workspace"` or `"aokie"`) and read
   `get_app_project` before editing or publishing the package.
3. Publish with `publish_app_project` and the current `expectedVersion` (`0` only
   for a new deployment). `update_app {appId, hostedDashboard: true}` selects it
   as home after publication.
4. To reuse Aokie, inspect `get_aokie_starter`, install with an explicitly reviewed
   `approvedConnectorGrants` list, then use `compose_apps` to share or move it.
5. Read `list_app_roles` before creating roles or replacing permissions with
   `set_app_role_permissions` / `set_app_role_connector_grants`.

The tools share app services, owner checks, token confinement, plan limits and audit
events. Publishing also requires `screens:write`; starter installation requires
`forms:write` and `screens:write`. Connector grants require `connector:command`.
Composition requires `apps:write` plus `forms:read`, and both source and destination
must be within the token's scope. A token restricted to one app cannot import a
second app; use an appropriately scoped account connection for that task.
Installation requires an explicit reviewed grant list, including an empty list, and
honors verified-package-only policy. Role edits preserve the other permission class
and cannot modify the system Owner role. These tools do not send invitations.
Signup/verification and native installation are not MCP tools.

See [MCP projects and Aokie](MCP.md#portable-projects-and-aokie-via-mcp) for the
tool sequence and required scopes, and [Hosted apps](HOSTED_APPS.md) for the
package/action format and backups.

## Aokie portable front desk

The Aokie starter opens an editable app client, authored in
`softn.com/examples/aokie-workspace/ui/main.ui` and `logic/main.logic`.
It reads Calls, Appointments, Transcript Turns, Hardware Events and Follow-ups through
the host-session bridge. Stable pack aliases survive form renaming. Records keep their
server permissions; the client does not receive account credentials. Refresh, pagination,
page search and expandable full record details are available. Appointment requests are
explicitly distinguished from confirmed bookings.

Use **Download editable app** to export its client ZIP. In App Studio's connected
dashboard panel, choose **Use the Aokie front desk interface**, create the project, then
use it as app home. Existing hosted projects are never overwritten by this starter action.

To add Aokie to an existing app, choose **Add from another app** in the destination's
App Studio and share Aokie's forms. Sharing Calls and Appointments adds a **Front desk**
route (`/app/:slug/aokie`) alongside the destination's existing home, including a hosted
app home. Share the other receptionist forms for transcripts, logs and follow-ups.
The records are shared, not copied. Automation remains in the source unless the explicit
**Move automation here too** option is selected and its connector capabilities approved.
Review destination member roles before granting access.

AI/MCP clients can call `get_workspace_template` with `template: "aokie"`, then
`get_app_project` and `publish_app_project` with the expected version. `compose_apps`
shares existing forms or moves integration ownership; the source and destination must
both belong to the caller. Downloaded projects need a compatible FormLogic host bridge
to read live records; the archive is not an offline copy of the database.

The public `/packs` gallery and details use the shared landing navigation/footer. The live catalogue reads editable pack folders; see [Pack projects](PACK_PROJECTS.md). A
credential-free fallback catalogue is generated by `scripts/emit-marketplace.mjs`.
When the live API fails, the gallery clearly labels the bundled preview and keeps search,
pagination and Aokie's detail page available. Installation still requires the live API.

## Maintain the shared clients

Edit the canonical examples in the sibling `softn.com` checkout, then run these
commands from `formlogic.com/formlogic/ui`:

```powershell
node scripts/sync-workspace-project.mjs
node ../../scripts/fetch-softn-release.mjs
npm run build
```

The sync script updates the generic and Aokie client resource copies used by both
the UI and PHP tools. The runtime comes from the latest Softn release (or `SOFTN_REPO`
with `npm run build:hosted-runtime` for a source checkout).
Generated runtime assets must be included in deployment; a project ZIP download
contains the client, not its live records or an authenticated account session.
