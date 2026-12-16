# FormLogic Native Runtime

A generic **Tauri v2** desktop/mobile shell that loads a FormLogic app into a native window and
exposes a small, approved set of native capabilities over `window.FormLogicNative` — a **connector
registry** (the phone's own abilities + device/vehicle data) and an **offline sync queue**. The web
runtime feature-detects the bridge, so the same app gains native powers with no code change.

> Design: `../../docs/NATIVE_RUNTIME_TAURI.md`. Connectors: `../../docs/CUSTOM_APP_PLATFORM.md#connectors`.
> This runtime is generic (`com.formlogic.runtime`), not app-specific.

## How it works

The runtime holds **no app of its own**. It opens a hosted FormLogic app into its window and gets
out of the way — the app takes over the whole screen and inherits the bridge.

- **Empty shell.** With no app loaded it shows a minimal, branded placeholder ("No app loaded" +
  "open from a link or domain"). There is **no URL entry** and no demo panels — apps arrive only via
  links (below).
- **Open via a link.** Tapping a FormLogic app link opens it straight in the runtime — see
  **Deep links** below. No typing.
- **Reopen the last app.** The runtime remembers the last-opened app (`localStorage['fl.lastApp']`)
  and **auto-reopens it** on launch, so it behaves like a dedicated app. Only an app on a server the
  runtime knows is remembered or reopened: an origin on the capability allow-list of this build, or
  one whose signing key the person has trusted (the shell asks Rust, `app_may_be_remembered`). A
  remembered address on any other server (as an older runtime remembered whatever a link named) is
  forgotten at the next launch instead of reopened. Escape a broken remembered app with a
  `formlogic://home` link or a rapid double-launch (both return to the placeholder).
- **Loading experience.** Opening/reopening an app shows a **branded FL spinner** and nothing else —
  never the shell, never a white flash. The Android system splash + window background are the runtime
  navy; the shell boots straight into the loader; and the bridge injects a matching spinner into the
  app page until it actually paints (so the hosted app's own loading screen is covered too).

## Capabilities (the bridge)

`window.FormLogicNative` is injected into **every page** in the window — the shell *and* any FormLogic
app it navigates to — so app-logic / SDK screens call the same API in-browser and native:

- **Connectors** — the app asks for abstract commands and doesn't care about the transport:
  - **`device`** — the **phone's own abilities** (GPS, battery, network, device info, screen,
    orientation/motion, clipboard, wake-lock, vibrate). Implemented with the WebView's **Web APIs**,
    **feature-detected at runtime** (no native plugin), so it works identically in a browser, the
    PWA, and the native runtime. See `docs/CUSTOM_APP_PLATFORM.md#connectors`.
  - **`vehicle`** — a Rust mock returning realistic telemetry (same shape as the browser mock), so
    app-logic `onConnectorEvent` mapping is identical everywhere.
- **Offline sync queue** — **persisted to disk** (`sync-queue.json` in the app data dir) so queued
  submissions survive a restart. The native side does **not** POST: `sync.flush()` returns the
  pending items grouped by `appSlug` to the WebView (which holds the session cookie); the WebView
  POSTs them to the idempotent `POST /api/app/{slug}/sync/batch`, then calls `sync.ack(ids)` for the
  ones the server accepted (removed) and `sync.fail(ids, error)` for the rest (kept, with
  incremented `attempts` + `lastError`; "failed" after 8 attempts, as in the browser queue). Nothing
  is silently dropped.

  **Owner.** The queue is kept per app, not per account, and the runtime cannot see who is signed
  in (the WebView holds the session). So the page stamps the account on each item it queues
  (`ownerUserId`: an account id, or null when signed out; `enqueueNativeSubmission` in the UI's
  `nativeOfflineQueue.ts`), the runtime stores it as given, and the page sends, counts, retries and
  discards only the signed-in account's items. An item queued before a session expired waits for its
  own account instead of being sent under whoever signs in next. An item without the field (queued
  before items carried it, or by a page that does not stamp it) is anyone's, as before.

  **NATIVE-SEC-001 hardening:** the queue is **partitioned by verified app identity**
  (`origin | accountId | appId`, all lifted from the SIGNED manifest — caller-supplied fields are
  ignored), so an app can only ever see/flush/ack/fail **its own** items, even against another app
  on the same origin. The file is **sealed at rest** (XChaCha20-Poly1305, per-install
  `sync-queue.key` in the app-data sandbox); every mutation is **fail-closed** (fsync'd tmp+rename
  BEFORE success is reported; on failure the change is rolled back and the caller gets a typed
  `queue_persist_failed` error — the web layer then uses its browser IndexedDB queue). Per-app
  quotas (500 items / 10 MB) reject with `queue_full`; a corrupt queue file is **quarantined** to
  `.corrupt-<ts>` (surfaced via `flush().corruptionRecovered`), never silently discarded. Legacy
  (pre-partitioning) rows are adopted only by a VERIFIED app whose slug matches.

## Deep links — "open in app" without typing a URL

The runtime registers as a handler for FormLogic app links (spec §26):

- **Custom scheme** `formlogic://open?url=<url-encoded app url>` — works with **no** domain
  verification (self-hosted / local / QR codes).
- **https App Links** `https://formlogic.com/open/...` — verified against
  `/.well-known/assetlinks.json` on the host; the OS opens the app straight from a normal web link.

Both are generated by `tauri-plugin-deep-link` from `tauri.conf.json > plugins.deep-link`. Only
`http`/`https` targets are ever navigated to — `javascript:`/`file:`/etc. are rejected. On **cold
start** the launch target is stashed and opened once the shell loads; **warm** links navigate the
open window immediately (Android `singleTask` `onNewIntent`). A link to a server the runtime does
not know (not on this build's allow-list, no trusted signing key) is opened only after the person
says so in a native dialog, and is never remembered as the app to reopen: such a page has no native
access anyway, and the window has no address bar. Test on an emulator:

```bash
adb shell am start -a android.intent.action.VIEW \
  -d "formlogic://open?url=http%3A%2F%2Flocalhost%3A8090%2Fapp%2F<slug>"
```

## Layout

```
src/                     shell frontend: branded loader + "no app loaded" placeholder (main.ts, index.html, styles.css)
src-tauri/
  src/lib.rs             Rust commands (runtime_info, connector_* [typed errors], sync_* [partitioned queue:
                         enqueue/get_queue/flush/ack/fail], pending_deep_link) + mock vehicle connector +
                         signed client-manifest Ed25519 verification (canonical-JSON reproduction, per-APP
                         capability gating) + bridge init-script (window.FormLogicNative + loading overlay)
                         + deep-link handling (open/warm/cold, scheme validation)
  src/sync_queue.rs      NATIVE-SEC-001 offline queue: partitioned by verified app identity, sealed at rest
                         (XChaCha20-Poly1305), fail-closed persistence, per-app quotas, corruption quarantine
  src/trust.rs           NATIVE-SEC-001 TOFU signing-key pin store + consent prompts (first-use / rotation)
  tauri.conf.json        withGlobalTauri; window built in setup() to carry the init script; deep-link plugin config
  capabilities/          IPC grants incl. remote.urls for approved FormLogic origins (https only) +
                         deep-link:default; shell.json grants the bundled shell page alone the pending
                         deep link and the "may this app be remembered" check. tauri-build compiles every
                         file here (searched recursively) into every build, release included
  capabilities-debug/    the local development servers (http://formlogic.local, http://api.formlogic.local),
                         added by run() in a debug build only (`tauri dev`, `tauri build --debug`)
  permissions/bridge.toml  the runtime's own commands as permissions (`allow-bridge`, `allow-pending-deep-link`).
                         Tauri refuses an app-defined command from a remote origin unless a permission names it
                         and a capability grants it, so without this file no hosted app reaches the bridge
  tests/bridge_ipc.rs    the commands called through Tauri's IPC allowlist on its mock runtime, as pages on an
                         approved origin, an unlisted origin, a cleartext one and the shell, and an app reached
                         without loading a page
  gen/android/           Tauri-generated Android Gradle project (themes = fl_navy splash; build outputs gitignored)
```

## Prerequisites

- **Rust 1.94.0** or newer. Run commands from this directory so `rustup` selects the project's pinned toolchain.
- Desktop: a system WebView — WebView2 (Windows 11), WebKitGTK (Linux), WKWebView (macOS)
- Android builds need `ANDROID_HOME`, an NDK (r26/r27), a JDK 17–21 (the Android Studio JBR works),
  [OpenSSL for each target ABI](../../docs/NATIVE_RUNTIME_TAURI.md#android) and the Rust Android targets.
  `rustup target add aarch64-linux-android x86_64-linux-android armv7-linux-androideabi i686-linux-android`

## Develop

```bash
npm install
npm run tauri dev          # launches the desktop window against the Vite dev server
cd src-tauri && cargo test --locked # headless unit tests + IPC tests on Tauri's mock runtime
```

A debug build (`tauri dev`) lets the local development servers `http://formlogic.local` and
`http://api.formlogic.local` call the bridge (`capabilities-debug/local-dev.json`). A release build
does not: they are cleartext, and a `.local` name is answered by whichever device on the network
claims it. To try an app from a local server in a release build, serve it over https on an origin
the allow-list names.

## Build — desktop

```bash
npm run tauri build        # installers under src-tauri/target/release/bundle/ (MSI + NSIS on Windows)
```

## Build — Android

```bash
npm run tauri android init
npm run tauri android build --apk --debug -t x86_64   # emulator; use -t aarch64 for devices
```

**Windows gotcha:** `tauri android build` symlinks the compiled `.so` into
`gen/android/app/src/main/jniLibs/<abi>/`, which needs Developer Mode/admin ("Creation symbolic link
is not allowed"). Either enable Windows Developer Mode, or after the Rust compile finishes strip the
lib (it also shrinks a debug lib from ~120 MB to ~19 MB so it fits the emulator) and package via
Gradle directly:

```powershell
llvm-strip --strip-all src-tauri\target\<abi>-linux-android\<profile>\libnative_runtime_lib.so
copy   …\libnative_runtime_lib.so   src-tauri\gen\android\app\src\main\jniLibs\<abi>\
cd src-tauri\gen\android
.\gradlew.bat assemble<Abi><Debug|Release> -x rustBuild<Abi><Debug|Release> --rerun-tasks
adb install -r app\build\outputs\apk\<abi>\<profile>\app-<abi>-<profile>.apk
adb shell am start -n com.formlogic.runtime/.MainActivity
```

The frontend is embedded in the `.so` (via `generate_context!`), so the APK is self-contained.

### Release signing (Android)

`app/build.gradle.kts` reads `gen/android/keystore.properties` (gitignored) and signs `release`
builds. Generate a keystore once with `keytool -genkeypair -keystore formlogic-release.jks -alias
formlogic -keyalg RSA -keysize 2048 -validity 10000`, point `keystore.properties` at it, build a
release `.so` + package `assemble<Abi>Release`, then verify with
`apksigner verify --print-certs <apk>`.

> **Secrets:** the keystore (`*.jks`) and `keystore.properties` are gitignored and must never be
> committed. Use a securely-stored keystore + CI secrets for production releases.

## Verified

- **Windows desktop**: MSI + NSIS installers; app runs, bridge connects, connector round-trips.
- **Android** (x86_64 emulator), debug **and** signed release: APK installs, bridge connects
  (`platform: android`), vehicle telemetry round-trips.
- **Deep links** (cold + warm): a `formlogic://` link opens the runtime straight into an app; a
  malicious `javascript:` target is rejected.
- **Device connector**: returns real phone data in the runtime (device info, network, battery, …)
  via the `/device-check` page.
- **Loading**: navy FL splash → FL spinner → app, no white flash and no shell flash.
- `cargo test --locked` covers external link permissions on Tauri's mock runtime, connector telemetry shape + command routing
  + **typed connector errors**; **partitioned sync queue** (cross-app isolation incl.
  steal-ack/steal-fail, encryption at rest, fail-closed persistence rollback, item/byte quotas,
  corruption quarantine, legacy adoption, restart survival, poison-item cap, the account an item was
  queued under); **TOFU key pinning** (first-use consent, rotation hard-stop, per-origin
  independence, unpersistable-pin refusal, a damaged or unreadable pin file, a decline remembered
  for the session, one prompt at a time); **canonical-JSON reproduction** + **Ed25519 verify** —
  including a cross-language vector using a signature produced by the real PHP libsodium server
  crypto over `SigningService::canonical`; deep-link target parsing/validation and which links are
  asked about; which origins reach the bridge in a release and a debug build.

> **Not re-verified on-device in this pass:** the full page-load manifest-verification flow (Rust HTTP
> GET of `/client-manifest` + `/public/signing-key` against a running server, then live connector
> gating in the WebView) is covered by unit tests for its crypto/canonical/gating pieces but has not
> been re-run end-to-end in a built desktop app here. The signature/canonical interop is proven against
> actual PHP 8.4 libsodium output (above), so the remaining on-device check is the HTTP wiring + timing.

## Security

- Only signed FormLogic apps on approved origins get bridge access. Three layers (NATIVE-SEC-001):
  1. the remote-IPC allowlist in `capabilities/` (coarse origin gate for `window.__TAURI__`): https
     origins only in a release build. A page outside it has no manifest fetched and its server is
     never asked about (it could use nothing even if trusted); its bridge is display-only;
  2. on each top-level navigation the runtime fetches the app's signed
     [client manifest](../../docs/CUSTOM_APP_PLATFORM.md#client-manifest) + the server's Ed25519
     public key and verifies the detached signature over the manifest's canonical JSON (reproduced
     byte-for-byte from `SigningService::canonical`), then pins the manifest's `appSlug`/`domain`
     to the navigated slug + origin host;
  3. **TOFU signing-key pinning** — because the manifest AND the key come from the same navigated
     origin, signature verification alone would let any origin self-assert trust. The FIRST time an
     origin presents a signing key, a **native consent dialog** shows its SHA-256 fingerprint and
     the user must explicitly choose "Trust this server" (else the app stays display-only); the key
     is then pinned (`pinned-keys.json`) and every later verification requires the SAME key. A
     **changed key is a hard stop** with a stern rotation warning until explicitly re-trusted. Pin
     writes are fail-closed: if the pin can't be persisted, trust is not granted. A decline ("Keep
     display-only") holds for the rest of the session for every app on that server, so a reload
     does not ask again; one prompt is shown at a time. A `pinned-keys.json` that does not parse
     is kept aside as `pinned-keys.json.corrupt-<unix seconds>`, never read as "no pins": while
     such a file is there, a server with no pin is asked about with the same stern warning as a
     changed key (its earlier pin is unknown). Delete the kept-aside file once that no longer
     matters. A pin file that exists but cannot be opened (another program holding it) is not
     written over, so no new trust is recorded that session.
- Verification state is keyed **per app** (`origin | slug`), never per origin — two apps on the
  platform host verify independently, so navigating app A → app B never carries A's capabilities
  (or queued answers — see the partitioned queue above) across. Each command reads the app from the
  page the window shows when it is called. A move to app B inside the platform's single-page app
  loads no page, so the page-load verifier does not see it; B's first command (the web runtime
  calls `ready()` before its first read of each app) starts the check of B's manifest, and B is
  answered with B's grants once it passes. Until then, and if it fails, B is refused as unverified. `connector_request`/
  `connector_status`/`sync_*` reject an unverified page with a typed `origin_denied` error (and an
  ungranted command with `capability_denied`), and the JS shim flips
  `window.FormLogicNative.available=false` so a failed page is display-only. Arbitrary PWAs can
  render but cannot touch connectors.
- **Custom domains are display-only in this runtime today.** The capability allowlist is the
  authoritative IPC boundary and names only FormLogic origins; an app on a custom domain renders
  fine but its bridge reports `ipc_unavailable` and the web runtime falls back to browser
  connectors + the browser queue. Signed custom-domain manifests (`/.well-known/formlogic-app.json`)
  stay verifiable so a build whose allowlist includes a custom origin gets the full TOFU + partition
  treatment with no code change — but no runtime-time origin grants exist, by design.
- Deep links open **http/https targets only** — `javascript:`/`file:`/`data:` are rejected, so a
  crafted link can't execute in the privileged shell origin. A link to a server the runtime does not
  know opens only once the person agrees, and is not remembered (see Deep links).
- The queue key `sync-queue.key` is created readable by its owner only (mode 0600 on unix, from
  the moment the file exists; on Windows it takes the app data folder's permissions). The `device` connector's phone-ability
  access is gated per-command by app-logic permissions (`connector.device.<cmd>`), and device I/O
  runs in the trusted web layer, never inside the app-logic (ZIPP) sandbox.
```
