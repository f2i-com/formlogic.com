# Aokie operations

[Documentation index](README.md) · [Connected apps](CONNECTED_APPS.md) · [Troubleshooting](AOKIE_TROUBLESHOOTING.md)

Aokie is the phone bridge, and OAIY runs it. On the **OAIY route**, the default for a new receptionist, OAIY also answers the calls: its voice gateway hears and speaks, and the Front desk agent in OAIY's Agent app does the talking. FormLogic hosts the editable front desk, sends the greeting and the brief, screens callers, answers bookings and lookups through its flows, and stores the records. This guide covers the current OAIY integration. The retired `formlogic-desktop.exe` host is not the current setup; port `17872` now belongs to OAIY's voice gateway.

## Check each connection

| Component | Where to check | What success establishes |
|---|---|---|
| OAIY desktop | Overview; default `http://127.0.0.1:17972/api/health` | The host is reachable and identifies itself as OAIY. This alone does not prove flow or phone readiness. |
| Flow runtime | OAIY Overview and Runs | The CLI/Node runtime is available; queued and failed runs are visible. |
| Aokie plugin | Plugins → Aokie → AI Receptionist → Overview | Plugin health, build, phone, AI and event-delivery status. |
| Phone | Phone setup and Overview | Pairing has progressed to a phone connection; audio still needs a test. |
| Call route | FormLogic Receptionist Settings → OAIY card | **Calls go to: OAIY**. The OAIY card also shows whether OAIY is reachable, the model and voice it reports, and who calls back missed calls. |
| AI and speech | OAIY Engines and OAIY Voice (OAIY route); OAIY Services/providers, then Aokie Settings (Aokie's own speech) | On the OAIY route, OAIY Voice is running and Engines has a model loaded. On Aokie's own route, the selected LLM, STT and TTS endpoints are available. Model loading and GPU execution are separate from process startup. |
| Browser pairing | FormLogic Connect your AI (or **Connect OAIY** in Device Setup); OAIY Connections | This browser may use the approved local host. Device Setup and Live Call then show OAIY on this computer, and phone commands go straight to it rather than through the relay. |
| Linked account | OAIY Connections → Linked account | OAIY has scoped FormLogic access for records and background work. |
| App routing | FormLogic App Studio, receptionist settings and flow bindings | Events target the intended app/forms. Sharing Aokie forms into another app does not rewrite every automation. |

The GUI process is `oaiy-desktop.exe`; the headless alternative is `oaiy-server.exe`. Aokie runs as `aokie-plugin.exe` over supervised stdio. Model and speech processes depend on the selected services: do not assume a fixed LLM port or speech-server binary. FormLogic's development PHP API may already use port `8080`.

OAIY serves two local ports. Its API (default `17972`) serves the UI, pairing and the chat-completions provider gateway. Its voice gateway (`127.0.0.1:17872`) serves one route: the realtime call stream Aokie opens on the OAIY route, `ws://127.0.0.1:17872/api/ai/providers/oaiy/v1/realtime/stream`. Aokie attaches its gateway token only to `17872`. Aokie's own speech route (the older path) uses separate LLM, STT and TTS endpoints instead. See [AI setup](FREE_PLANS_AND_AI_SETUP.md), [OAIY's call design](https://github.com/f2i-com/oaiy.com/blob/main/docs/CALLS.md) and the [OAIY README](https://github.com/f2i-com/oaiy.com#readme).

### Verify an order desk

In the business app, choose **Overview → Manage Aokie → Check OAIY routing**.
The event destination must be the source Aokie app with the active flow
bindings. The optional assignment action changes the account-wide destination
after confirmation and preserves the desktop pin. A recent heartbeat does
not establish that the plugin is running, the phone is paired or speech works.
Check these separately in OAIY. Keep an active FormLogic flow runner and a
working background AI source for the after-call extraction.

Use [Phone orders and food pickup](CONNECTED_APPS.md#phone-orders-and-food-pickup)
to configure the receiving app. With a test caller, try a new order, a quantity
correction and a pickup time. Check that the final transcript settles, that
`after-call-actions` finishes and that one new order appears for review. The
appointment list should be unchanged and no booking confirmation text should
start. For a missing order, check the call length, outcome, transcript, active
settings, receiving app ID and model result. Calls lasting five seconds or less,
outbound calls, manager calls and unsuccessful calls are skipped. A new order
is never sent directly to a kitchen. Requests to amend an existing order
require human follow-up.

## The OAIY route

The OAIY route is the recommended way to run the receptionist. It is the first choice under **Receptionist Settings → Where calls go**, and a new receptionist starts on it.

### What OAIY does

- **Hears and speaks.** Aokie streams each call's audio to OAIY's voice gateway. OAIY Voice transcribes the caller with Parakeet and speaks with Qwen3-TTS, in the voice chosen in OAIY.
- **Talks.** The Front desk agent in OAIY's Agent app writes every reply, using the model chosen in OAIY's **Engines**. It follows its own brief (`/brief.md`), its knowledge files, what it remembers about each caller and the call instructions in **Agent → Phone**.
- **Takes turns.** It talks on over an "mm-hmm" and stops for a real interruption. It greets a known caller by name, and it keeps the conversation going while a business lookup runs.
- **Calls back missed calls**, when that is switched on in **OAIY → Agent → Phone → Missed calls**.

### What FormLogic still does

- **Sends the greeting and the brief.** Receptionist Settings sends the greeting and the persona text to Aokie, which passes the persona to OAIY as *the receptionist brief*. The Front desk's own brief and call instructions take precedence over it. When the brief is blank, FormLogic sends the default persona: short business context (bookings made on a call are requests the team confirms, and what the team needs for a call back), written to be read as a brief. For a caller whose number is known, Personalize Caller sends a call-scoped brief with their bookings and the calendar's taken times.
- **Answers the call tools.** Aokie still offers the `request_appointment`, `lookup_business_data` and `finish_call` tools. The pack's flows answer them: an appointment request becomes a *requested* Appointment and a confirmation task, and a lookup reads the business's records.
- **Screens callers** (below), keeps every call, transcript, message and follow-up record, and runs the after-call and SMS flows. Those flows use the separate **Background AI** provider.

On this route, FormLogic stops sending what OAIY owns or Aokie ignores: the LLM, speech-to-text and text-to-speech lanes, the model, the voice and the transcript-correction lane. Turn detection, pause and interruption tuning and speculative generation are OAIY's too; FormLogic never set those.

### Where each setting lives

| Setting | Where |
|---|---|
| Where calls go, greeting, receptionist brief, business info | FormLogic Receptionist Settings |
| Call screening, manager line, call waiting, phone auto-connect | FormLogic Receptionist Settings (Aokie's own settings) |
| Background AI for after-call summaries, bookings and SMS drafts | FormLogic Receptionist Settings |
| Replies: the Front desk's brief, knowledge files and caller notes | OAIY → Agent → Front desk |
| Call and text instructions; whether the agent answers calls | OAIY → Agent → Phone |
| Missed-call callbacks | OAIY → Agent → Phone → Missed calls |
| Model | OAIY → Engines |
| Hearing, voice and turn-taking | OAIY Voice (the voice is chosen in OAIY) |
| Auto-answer, consent, restarting the receptionist | OAIY → Plugins → Aokie |

### How the route is saved

The route is saved on the Receptionist Settings record as `call_route`:

- `oaiy`: OAIY answers. The Configure Receptionist flow (on every incoming call) and **Save & apply now** send `aiReceptionist: true`, `realtimeVoiceMode: desktop_realtime`, `realtimeVoiceEndpoint: ws://127.0.0.1:17872/api/ai/providers/oaiy/v1/realtime/stream` and `realtimeVoiceDestination: https://oaiy.localhost`, with the greeting and the brief.
- `aokie`: Aokie's own speech lanes, chosen on the same page. This route also sends `realtimeVoiceMode: legacy`, which takes calls back from any realtime route.
- blank: the route set in Aokie's own settings is left alone. Every record saved before the field existed has a blank route.

Aokie applies a route change when the receptionist next starts, so restart it in **OAIY → Plugins → Aokie** between calls. OAIY on this computer (`https://oaiy.localhost`) must be a destination in Aokie's consent grant. If it is not, Aokie pauses the receptionist and the settings page says to accept it in **OAIY → Plugins → Aokie → Consent**.

### Existing installs

The server copy of the pack carries the route, and everything else a newer release changed. An existing installation gets it through the in-place upgrade, run from `formlogic/backend`. Check the dry run first:

```powershell
php bin/upgrade-aokie-receptionist.php --app=<app-uuid> --dry-run
php bin/upgrade-aokie-receptionist.php --app=<app-uuid> --apply
```

The 1.3.1 upgrade keeps the app, form and flow IDs and existing records. It adds optional order fields, including the receiving app ID and source call ID. Existing installations stay in their current mode until an owner configures an order desk.

- **Forms**: missing pack fields are added (the blank `call_route` among them), changed ones take the pack's definition, and the pack's fields are laid out in the pack's order. A field you added stays after the field it followed, and a choice you added to a pack dropdown is kept. Missing form settings are added; ones you set are left alone. Each changed form's previous definition is kept as a form version.
- **Screens**: the Receptionist Settings, Device Setup, Live Call and call transcript screens and the dashboards are replaced when they are the pack's own, and stamped with the trust their signature gives them. A screen you wrote yourself is left as it is.
- **App**: the app logic (including the note on a call OAIY stopped answering), its grants and the Aokie connector manifest; missing settings and included services; the home screen.
- **Roles**: missing grants are added, such as `connector.aokie.dongle.reset` for Device Admin. A grant you added is kept.
- **Flows and bindings**: every pack flow and binding is updated in place or created when missing, each keeping whether it is switched on. This includes the SMS Acknowledgement Sweep.
- The installation records the new version.

Anything the upgrade cannot safely touch is left as it is and listed under `skipped` with the reason: a screen or a flow you wrote under the pack's slug, a form that is no longer in the app, a field whose type you changed. Running it again changes nothing. It refuses only when it cannot tell what to change: the app is not exactly one Aokie installation, or two forms claim the same pack form.

An install whose 1.0.x screens were put in place by hand shows them at owner trust with no provenance, so the upgrade skips them. If they are exactly as that release shipped them, accept them with `--accept-known-legacy-screen-sha256=a41e8600774bf22277d42299a604da5e5e08ccfa6c1dec5ada732eacc4898af7`: the Receptionist Settings, Live Call and Device Setup screens are each replaced only when they match their own pinned 1.0.x digest.

A saved route never moves by itself:

- If Aokie already sends calls to OAIY, Receptionist Settings shows the route as OAIY, marked as an unsaved change. Press **Save** to record it. The follow-ups read the saved route, so they keep calling back missed calls themselves until it is saved.
- Any other route stays as it is. The OAIY card offers **Use OAIY**, which saves the route and applies it at once.

### Missed-call callbacks

OAIY calls back a missed call once the receptionist is free: after a minute and a half, then once more twenty minutes later if there is no answer. It skips a caller who rings again or sends a text. Aokie's own limits still apply: outbound calling must be switched on, and quiet hours and the daily cap hold.

So that a missed call is never rung twice, the pack's follow-ups skip their own callback when the saved route is OAIY:

- **Missed Call Follow-up** still raises the follow-up task, but never dials. The task says that OAIY calls back missed calls when that is on in OAIY → Agent → Phone.
- **Callback Drain** never dials on the OAIY route. A callback FormLogic queued before the switch stays queued for a person to handle.
- The SMS apologies are unchanged: the text to a caller lost on hold, and the text after an unanswered FormLogic callback.

On the other routes, the follow-ups call back as before. Switch callbacks on in one place only.

### Screening

Call screening is Aokie's own setting. The Screening card in Receptionist Settings and **OAIY → Agent → Phone → Who is answered** edit the same blocked numbers, accept filter and private-number setting, so whichever was saved last is what Aokie uses. Record-driven screening (blocked customers and whitelist mode) runs in the Personalize Caller flow on every route.

On the OAIY route, a screened caller never reaches OAIY. The screen and blocked messages are spoken only in Aokie's own voice, which is normally not installed there; without it, a screened call is refused silently. The same holds for the automatic hold queue's lines: without Aokie's own voice, a second caller keeps hearing call waiting, and one who gives up is an ordinary missed call. The PIN-gated manager line is not offered on the OAIY route: manager numbers are answered by OAIY like any caller. The settings page says so on the cards that set these. See section 9 of the [plugin contract](AOKIE_PLUGIN_CONTRACT.md).

### When OAIY fails during a call

If OAIY's voice fails during a call, Aokie says one line ("I'm sorry, I'm having technical trouble…") in its own voice when it has one, then hangs up. It emits `aokie.hardware.error` with `code: realtime_failed`. The pack records that as a readable hardware event, and adds a note to that call's transcript saying that OAIY stopped answering and whether the caller heard an apology. The Calls transcript and the Live Call console show the note across the conversation. A call OAIY dials whose session cannot start is ended before the other person answers.

### Resetting the dongle

**Device Setup → Bluetooth dongle → Reset the dongle** resets the Bluetooth dongle in software through Aokie's `dongle.reset` command, with no unplugging. The phone then reconnects by itself, and the card says whether it has. Aokie refuses a reset during a call; the card tells you to reset after the call ends. An older Aokie plugin does not know the command; the card then tells you to update Aokie in OAIY → Plugins, and to unplug the dongle and plug it back in until then. The button needs the `connector.aokie.dongle.reset` grant, which the Device Admin role has.

### When OAIY is offline

The pack does not assume OAIY is reachable. When it is not, Receptionist Settings, Device Setup and the Live Call console say so, with the name of the linked computer and when it was last seen. They show that information without repeating errors.

- While it is away, OAIY keeps answering calls, lookups and appointment requests from its own calendar. It syncs the Appointments form when it reconnects, so the desktop's own records are the source for that gap.
- A saved setting that the Configure Receptionist flow applies (the route, greeting, brief and Aokie's own lanes) waits: the flow applies it on the first call after OAIY is back. The page says it was saved but not applied yet.
- A setting that exists only in Aokie is not queued. This covers screening, call waiting, audio and the speech engine. The page says it was not applied, and that nothing changed on the phone.

### Events that arrive late

OAIY keeps Aokie's events in a durable outbox while FormLogic cannot be reached and delivers them when it can, possibly hours later. The pack's flows judge each event by its own time (the envelope's `occurredAt`), not by when it arrives, so nothing texts or rings a caller with something that is no longer true:

- An apology (a caller lost on hold, a callback that did not reach them), a missed-call callback, and an automatic reply in the SMS follow-up loop go out only within an hour of the event. Later, the follow-up task says what happened and that nothing was sent, for a person to decide. A STOP is still recorded.
- A booking confirmation text only names bookings that have not started. If none is left, no text goes out and the task says to call them. A follow-up text for a call that agreed no day goes out only within the hour.
- "Tomorrow" on a call or in a text means the day after it was said.

Texts a person approved in Messages are sent whatever the age of the event that wakes the sweep.

### Texts the phone never confirms

Every text the pack sends is saved in Messages as **Queued** before it goes to Aokie, and moves to **Sent** or **Failed** when the phone acknowledges it (`aokie.sms.sent` or `aokie.sms.failed`; Aokie also sends a failure when it refuses a text outright, for example an invalid number or no radio). When no acknowledgement comes, because Aokie was not running, the desktop could not reach it, or its command journal refused the request, the SMS Acknowledgement Sweep marks the text **Not confirmed by the phone** 15 minutes after it went out, with the delivery note "The phone never confirmed this text: check it was sent." A missed-call apology task waiting on it moves to *Apology text not confirmed by the phone*, and a notice says how many texts to check.

The sweep has no timer: it runs when a call rings or ends, or a text arrives. A late acknowledgement still wins: **Sent** replaces Queued, Not confirmed and Failed; **Failed** replaces Queued and Not confirmed. A repeated failure for the same text changes nothing and raises no second notice. The reason for a failure is in the message's delivery note.

## Set up and verify the app

1. Install the **Aokie Receptionist** starter, or compose its shared forms into the intended app. Check Calls, Appointments, Messages, Transcripts, Follow-ups and Device logs in the front desk.
2. Start Aokie in OAIY. Complete the adapter setup and the phone pairing with matching codes, and review Consent. Read the [hardware guide](https://github.com/f2i-com/aokie.com/blob/main/docs/HARDWARE.md) before changing an adapter driver. On the OAIY route, load a model in OAIY's Engines and start OAIY Voice. On Aokie's own route, select its AI and speech providers.
3. In FormLogic, open **Receptionist Settings**. Keep **OAIY (this computer)** under **Where calls go**, write the greeting and the receptionist brief, and press **Save & apply now**. Then restart the receptionist in OAIY → Plugins → Aokie.
4. Pair the FormLogic browser and link the FormLogic account in OAIY. Check the account, destination app and enabled event bindings.
5. Make a test call from a phone you control. Verify live state, caller/assistant transcript and the completed FormLogic call record. Test incoming and outbound behavior separately; outbound Aokie waits for the recipient to speak before introducing itself.
6. Submit a fictional appointment request in conversation. Check the flow result and Appointments record. A requested appointment remains a request until staff or an intentionally configured backend confirms it.
7. If using messaging, send a test SMS to a number you control and reply. Verify the phone operation, incoming event and app record separately. **Sent** means phone acceptance, not a carrier delivery receipt.
8. Review and test each automation before enabling it. Auto-answer is off by default. Call waiting/hold and callbacks need separate live checks on the actual handset/carrier. On the OAIY route, switch missed-call callbacks on in OAIY → Agent → Phone.

On the OAIY route, the model is the one in OAIY's Engines, and OAIY Voice uses Parakeet and Qwen3-TTS. Aokie's own route was tested with Qwen3.5-9B Q4, NVIDIA Parakeet and Pocket TTS for incoming and outbound conversations, interruptions and SMS. These are tested choices, not required dependencies. Carrier-specific waiting/hold and automatic missed-call callbacks still need additional live validation.

## Enable live appointment booking

Automatic booking is optional. Use the Aokie Receptionist 1.4 starter, a FormLogic server and browser with the phone appointment endpoint, and local OAIY and Aokie builds with the appointment tools. A phone line uses one active desk. Use a dedicated receptionist for each business and check routing before switching businesses.

1. As the owner of both apps, choose **Set up Aokie** on the business app overview. Choose the dedicated receptionist, review member access and share Calls and Appointments. The records remain on the desk and are visible in both apps. Keep the connector and event bindings on the receptionist.
2. Select **Manage Aokie → Automatic appointments → Review appointment settings**. Choose one service, its duration, working days, start and finish times and the local time zone of the OAIY computer. Use a service name that accurately describes what staff can promise. For Barber Walk-In Queue 1.1, enable timed appointments in the shop and select an active barber, chair and service.
3. Compare the briefs before enabling. Save a copy of any custom instructions you need to reuse. **Enable automatic bookings** replaces the instructions while retaining the greeting and business details. **Turn off automatic bookings** restores the suggested manual brief.
4. Check the dedicated desk's phone routing and connector permissions, including permission to apply Aokie settings. Select **OAIY** and **Save & apply now** in **Receptionist Settings**. Keep one paired owner front desk open for that line. A linked desktop alone cannot answer these live availability queries.
5. In the business app choose **View calendar → Add or block time** to add staff commitments and time off. Use the local date, start time, duration in minutes and **Confirmed**. Missing start time blocks the day. Missing duration blocks from the start through closing. Check requested appointments too. Only cancellations and no-shows release their time in this shared calendar.

The caller needs a visible incoming number. Aokie checks the requested time and reads back the service, date, time and length. Availability is provisional. A separate affirmative response authorises a second check and one booking for the call. If another booking intervenes, ask for another time. If a save is uncertain, check the call and both calendars before trying again.

**Staff appointment** reserves one staff member's time in the shared diary. Some apps also check their operational schedules for conflicts. Only the direct booking options below reserve inventory or rooms. Barber appointments write directly to the shop schedule. Dog Walking and order desks keep their dedicated workflows.

### Reserve equipment or a room in the business app

Use Aokie Receptionist **1.4.2** and the updated OAIY, Aokie and FormLogic components together. Upgrade the business app to **1.1.0**. Set up a real active resource in that app first. Each dedicated desk offers one selection at a time. Choose a short, distinct name that callers can say.

In **Manage Aokie → Automatic appointments → Review appointment settings**, change **Booking type** from **Staff appointment** to **Reserve equipment for one day** or **Reserve a room directly**. Choose the resource from the app and any required person, project or group. Check **Name callers hear**, minutes and opening hours. Keep the business and OAIY computer in the same time zone. Save the appointment settings, then use **Receptionist Settings → Save & apply now**. Repeat after a rename or a change of assignment. Inactive or missing choices require review.

| Business app | What the caller can reserve | What the owner sets up |
| --- | --- | --- |
| FL-001 Equipment Hire | One unit or a particular serial for one calendar day | Select inventory and pickup minutes. A later pickup does not release stock for another hire that day. Staff handle handover, bond, payment and returns. |
| FL-149 Practice Room & Shared Equipment | A timed room booking with an optional piece of equipment | Select a room, a staff-managed practitioner and optionally one compatible item. A conflict on any of them blocks the slot. |
| FL-188 Community Hall | One session in the selected space | Choose a staff-managed group. Whole-hall closures also apply. Use Sydney time. Staff arrange recurring series and charges. |
| FL-210 Recording Studio | A timed session in one room | Use a project for phone bookings. Arrange engineering and additional gear separately. |
| FL-219 Meeting Room AV | One meeting for one attendee | Choose a room. The app checks preparation time as well as meeting time. Staff arrange extra attendees and AV services. |

Ask for the full resource name, a date, a time and the caller's name. For example, “I'd like to book the Blue Room with a projector tomorrow at 11 am.” When the time is unavailable, the caller can suggest another. Aokie reads back the selection and waits for agreement. The business app rechecks availability before saving. The desk checks the saved record and a shared diary entry before confirming. This does not collect fees or authorise handover.

Refresh the business schedule to see a new reservation. For changes, check the original reservation in that app and update the shared diary as well. Cancelling only the diary entry leaves the native booking in place. A matching native cancellation releases its phone hold during availability checks, but the diary still needs updating. If the connection drops during a save, check both records by caller and time before making a replacement. The same request can recover a missing diary entry. A new call has a separate request ID.

## Diagnose without changing state

Start with readiness cards, current errors and run history. A failed health read is unknown state; the current console shows **Needs attention** rather than retaining a stale green reading.

These read-only OAIY endpoints use the connected host's base URL:

| Endpoint | Use |
|---|---|
| `GET /api/health` | Public host discovery/identity. |
| `GET /api/bridge/status` | Authenticated runtime readiness, CLI/Node details, run counts and plugin availability. |
| `GET /api/plugins` | Authenticated plugin state, reason, manifest version and `lastHealth`, `lastHealthAt` or `lastHealthError`. |
| `GET /api/plugins/aokie/logs?tail=100` | Authenticated bounded plugin stdout/stderr logs. |

Use the existing approved browser or desktop session for protected requests. The old `/api/desktop/support-bundle` recipe is not a current OAIY endpoint. Reconnect or relink through the UI instead of extracting credentials from local config files.

A public discovery check in PowerShell:

```powershell
Invoke-RestMethod 'http://127.0.0.1:17972/api/health'
```

Record timestamps, build versions, error codes and relevant run/record IDs. Plugin logs can contain phone numbers, messages and transcripts; review and redact them before sharing. A raw log is not a privacy-filtered support bundle.

## Restart or update safely

End the test call and check waiting/held callers before restarting. Use OAIY's plugin/service stop and start controls for a clean shutdown. Confirm Aokie has stopped before replacing a Windows executable, then install the intended package, start required services and recheck readiness.

For source builds, follow the [Aokie build guide](https://github.com/f2i-com/aokie.com#build-from-source), including its voice feature and driver-helper integrity requirements. Find the active OAIY data directory through its configuration UI; the retired `com.formlogic.desktop` install path is not appropriate.

If OAIY cannot bind its API after restarting, inspect the listener and its process command line before stopping anything:

```powershell
Get-NetTCPConnection -State Listen -LocalPort 17972 |
    Select-Object LocalAddress, LocalPort, OwningProcess
```

Use the actual configured port for a headless/custom host. Avoid terminating every model or speech process by name; another project may own one. Verify pairing, account linking, providers and a resulting app record after recovery.

## Delivery, retention and time

If Calls says there is no desktop but Device Setup reports **unverified custom screen**, check the pack's screen provenance. This is a screen-verification failure, not evidence that OAIY is offline. Use **Records → Calls** or **Records → Transcript Turns** to check server data independently. Unsigned folder-pack imports cannot use privileged screen SDK actions, even when their background app logic is receiving events.

Maintainers can refresh the bundled Aokie screens and sign the exact folder payload from `formlogic/ui` with `node scripts/emit-marketplace.mjs --folder-screens aokie-receptionist`. This requires the existing trusted vendor key and updates the matching legacy catalogue entry too. It preserves forms, flows and hosted project source. Deploying a new catalogue does not replace screens in an existing installation: update those screens through a reviewed in-place upgrade, preserving IDs and records. Do not disable SDK trust checks or reinstall over customer data to work around this.

For after-call summaries and appointment extraction, configure the **Default model** in **OAIY → Providers → Edit** or specify a model in Receptionist Settings. The phone responder can work while these background flows fail with “no model specified,” because they use OAIY's AI gateway independently. After correcting the model, test a new call or inspect the failed run's business effects before retrying it.

Aokie's durable outbox tracks pending, failed and dead events. **All events delivered** describes delivery to the host; a successful FormLogic flow and stored record establish end-to-end success. Fix the link, permission or flow error before redriving. `outbox.redrive` can target one idempotency key or an explicit dead set; inspect business side effects before retrying. Preserve original event identity so deduplication can work.

Check the installed forms' `retentionDays` and purge behavior rather than assuming every deployment uses the starter's policy. Customers, appointments and follow-ups have different retention needs from call/transcript/message/device records. Set the app timezone for dashboard day boundaries and confirm booking dates/times in that timezone.

Preserve FormLogic records and Aokie plugin data during updates. Hosted custom backend databases need separate backups as described in [hosted apps](HOSTED_APPS.md#export-and-back-up). A downloaded editable client contains source, not live records or credentials.
