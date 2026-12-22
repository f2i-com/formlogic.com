# FormLogic API

Access your forms programmatically — list forms, **submit responses that run your full backend
logic** (validation, calculated fields, and the `onSubmit` script), read/manage responses, pull
analytics, and manage webhooks.

A submission made through the API goes through the **exact same pipeline as a real form fill**:
field sanitization, server-side validation, calculated/hidden fields, and your `onSubmit(ctx)`
script (a returned `reject`, `ctx.db.setField`, `ctx.db.setStatus`, `ctx.db.addTag`). Anything you can do by filling out
the form in a browser, you can do over the API.

---

## Base URL

```
https://<your-api-host>/api/v1
```

`<your-api-host>` is the host your app's API runs on (the API subdomain on the hosted service; on a
self-host it's wherever the PHP backend is served). All endpoints below are relative to `/api/v1`.

## Authentication

1. In the app, go to **Settings → API keys → Create key**.
2. Give it a name, choose its **scopes** (least privilege — see below), optionally restrict it to
   specific forms and/or set an expiry.
3. Copy the key (`flk_…`). **It's shown only once** and stored hashed — keep it secret.

Send it as a Bearer token on every request:

```
Authorization: Bearer flk_xxxxxxxxxxxxxxxxxxxx
```

- A key only ever reaches **its owner's own forms**. Restricting a key to specific form IDs narrows
  it further.
- A key restricted to specific forms reaches only the `/forms` routes. Every other route acts on the
  whole account, so since v0.1.18 `/flows`, `/flow-runs`, `/flow-kv`, `/app-logic` and the rest answer
  `403` with `This API key is limited to specific forms.`, whatever the key's scopes. Use a key with no
  form restriction for those.
- Missing/invalid key → `401`. Valid key without the required scope → `403`.
- Requests are rate-limited per key (120 a minute) and per address (120 a minute); exceeding
  either returns `429` with `Retry-After` (seconds). A linked desktop's lanes (its long polls,
  claims and heartbeat) count against budgets of their own instead: see
  `docs/FORMLOGIC_DESKTOP.md` §8, *Rate budgets*.
- Use HTTPS in production — the key is a credential.

## Scopes

| Scope | Grants |
|---|---|
| `forms:read` | List forms, read a form + its fields |
| `responses:write` | Submit responses (single + batch) — **runs the onSubmit script** |
| `responses:read` | List/read responses, read analytics |
| `responses:manage` | Update / delete responses |
| `webhooks:read` | List webhooks |
| `webhooks:write` | Create / update / delete webhooks |
| `apps:invoke` | List invokable hosted apps and call hosted SoftN or container (PHP/Rust/JS/Python) app backend routes |
| `flows:run` | Programmatically run or enqueue an owned flow (by flow ID or by app + flow slug) |
| `flows:read` | List flows + flow bindings, read run history, poll claimable queued runs, read flow KV |
| `flows:write` | Claim queued flow runs, complete runs, write/delete flow KV |
| `connector:relay` | Act as a desktop runtime: long-poll for pending connector commands, claim + complete them |
| `ai:relay`, `flows:relay`, `aokie:realtime` | OAIY / desktop-link scopes for sealed AI relay, sealed flow relay, and Aokie realtime media admission |

Grant only what each integration needs (e.g. a kiosk that only submits needs just
`responses:write`, and a service that only calls one app's backend needs just `apps:invoke`).

---

## Endpoints

### Forms
| Method | Path | Scope |
|---|---|---|
| `GET` | `/forms` | `forms:read` |
| `GET` | `/forms/{formId}` | `forms:read` |
| `GET` | `/forms/{formId}/fields` | `forms:read` |

### Responses
| Method | Path | Scope |
|---|---|---|
| `POST` | `/forms/{formId}/responses` | `responses:write` |
| `POST` | `/forms/{formId}/responses/batch` | `responses:write` |
| `GET` | `/forms/{formId}/responses` | `responses:read` |
| `GET` | `/forms/{formId}/responses/{id}` | `responses:read` |
| `PUT` | `/forms/{formId}/responses/{id}` | `responses:manage` |
| `DELETE` | `/forms/{formId}/responses/{id}` | `responses:manage` |
| `GET` | `/forms/{formId}/analytics` | `responses:read` |

### Webhooks
| Method | Path | Scope |
|---|---|---|
| `GET` | `/forms/{formId}/webhooks` | `webhooks:read` |
| `POST` | `/forms/{formId}/webhooks` | `webhooks:write` |
| `PUT` | `/forms/{formId}/webhooks/{webhookId}` | `webhooks:write` |
| `DELETE` | `/forms/{formId}/webhooks/{webhookId}` | `webhooks:write` |

### Hosted app backends & programmatic flows (`apps:invoke`, `flows:run`)

Call hosted SoftN (`.logic`) or container (PHP, Rust, JS, Python) app backend routes and trigger
automations externally from your own servers, scripts, or third-party apps. `{appId}` accepts
either the app's UUID or its slug.

| Method | Path | Scope |
|---|---|---|
| `GET` | `/apps` | `apps:invoke` — list owned apps with an enabled hosted backend, declared routes, and external API policy |
| `POST` | `/apps/{appId}/invoke` | `apps:invoke` — envelope call: `{ "method": "GET", "path": "/api/items", "query"?: {}, "body"?: …, "headers"?: {} }` |
| `ANY` | `/apps/{appId}/routes/{path}` | `apps:invoke` — direct HTTP passthrough (`GET`, `POST`, `PUT`, `PATCH`, `DELETE`, `HEAD`) to the app's backend |
| `POST` | `/flows/{flowId}/run` | `flows:run` — run or enqueue an enabled owned flow: `{ "inputs"?: {}, "async"?: false, "idempotencyKey"?: "…" }` |
| `POST` | `/apps/{appId}/flows/{slug}/run` | `flows:run` — run or enqueue an enabled app flow by app ID/slug and flow slug |

- **Per-app external API policy** (configured in **App Settings → External API**): each app controls
  `enabled`, `authMode` (`api_key`, `both`, or `public`), `allowedMethods`, `allowedPaths`,
  `blockedPaths`, `defaultPrefix`, `corsOrigins`, `rateLimitPerMinute`, and `customHeaders`.
- **Public REST routes (optional):** when an app is published and its `authMode` is `public` or
  `both`, visitors can call `ANY /api/public/apps/{appId}/routes/{path}` directly (without an
  `flk_` key) subject to that app's method/path allowlists, CORS policy, and rate limit.
- **Forwarding app-level auth:** on `/routes/{path}` passthrough calls, FormLogic strips its own
  `Authorization` header so `flk_` keys are never exposed to app code. Pass an app-specific token
  in `X-App-Authorization` and FormLogic forwards it to the backend as `Authorization`.
- **Other request headers:** the backend (a `.logic` handler or a container backend) is also given
  the request's other headers (on `/invoke`, the envelope's `headers`), by the rule an app's own
  page is held to ([Hosted apps](HOSTED_APPS.md)): a `.logic` handler's `req.headers` always has
  `authorization` and `idempotency-key`, and with them `content-type`, `accept-language` or the
  caller's own `x-…` names, up to 64 of 8 KB each (a longer one is left out, not cut). What the
  caller says to FormLogic alone never reaches app code: `Cookie`, `X-CSRF-Token`,
  `X-Admin-Confirmation`, `X-Demo-Sandbox-Token`, `Mcp-Session-Id` and any `X-FormLogic-*`; nor
  do the names the host speaks for (`host`, `origin`, `referer`, `forwarded`, `x-forwarded-*`,
  `x-real-ip`, `x-http-method-override`, `x-method-override`, `proxy-*`, `sec-*`, and the
  connection's own, such as `connection`, `content-length` and `transfer-encoding`). A container
  backend is also given a `cookie` listed in an `/invoke` envelope's `headers`.
- **Sync vs. async flow runs:** cloud-eligible flows run synchronously and return `200` with
  `{ "runId", "status", "result", "error", "executionLocation": "cloud" }`. Setting `"async": true`
  (or calling a desktop/browser flow) enqueues the run and returns `202` with
  `{ "runId", "status": "queued", "executionLocation", "queued": true }`.

```bash
# Direct REST call into a hosted SoftN/PHP/Rust/JS/Python app backend
curl -X POST https://<your-api-host>/api/v1/apps/pottery-studio/routes/api/bookings \
  -H "Authorization: Bearer flk_xxx" \
  -H "Content-Type: application/json" \
  -d '{ "student": "Ada Lovelace", "classId": "wheel-101" }'

# Trigger an owned automation flow programmatically
curl -X POST https://<your-api-host>/api/v1/apps/pottery-studio/flows/confirm-booking/run \
  -H "Authorization: Bearer flk_xxx" \
  -H "Content-Type: application/json" \
  -d '{ "inputs": { "bookingId": "bk_42" } }'
```

### FormLogic Flows (headless runtime — used by FormLogic Desktop)

See `docs/FORMLOGIC_FLOWS.md` for the full flow model (queued→claim lifecycle, KV, workspace scope).
All paths are owner-scoped: a key only ever sees flows/bindings/runs of flows its owner owns.

| Method | Path | Scope |
|---|---|---|
| `GET` | `/flows` (`?appId=` / `?workspace=1` / `?logicLanguages=javascript,python`) — the graphs a Desktop runs; absent `logicLanguages` = JavaScript only, so flows whose code (including what a package preset lowers to) needs another language are left out; each flow carries the `logicLanguages` it needs; a malformed value is `400`. The E2E flow relay applies the same rule: `POST /api/desktop/flows/run` is `409 language_unsupported` unless the target Desktop's heartbeat advertises `logic-language:<id>`, and `POST /api/v1/desktop-flows/{id}/claim` is `409` unless its body declares `logicLanguages` (see FORMLOGIC_DESKTOP.md §8) | `flows:read` |
| `GET` | `/flow-bindings` (`?formId=`) | `flows:read` |
| `GET` | `/flow-runs` (`?flowId=&status=&appId=&page=&limit=`) | `flows:read` |
| `GET` | `/flow-runs/queued` (`?logicLanguages=javascript,python`; absent = JavaScript only, so runs of flows with Python code are left out) | `flows:read` |
| `POST` | `/flow-runs` — reserve: `{flowSlug, appId?, bindingId?, triggerEvent, correlationId, idempotencyKey, inputSnapshot?, queued?, logicLanguages?}`; `409 language_unsupported` when the flow has code in a language `logicLanguages` lacks (absent = JavaScript only); a `queued: true` reserve is not gated (it runs nothing; the claim is) | `flows:write` |
| `POST` | `/flow-runs/{runId}/claim` — `{runtime:'browser'\|'desktop', instanceId?, logicLanguages?}`; `409` if already claimed, or `language_unsupported` as for reserve | `flows:write` |
| `PATCH` | `/flow-runs/{runId}` — complete: `{status, result?, error?}`; `409` if already finalized | `flows:write` |
| `GET` | `/flow-kv` (`?scope=&k=&appId=`) | `flows:read` |
| `PUT` | `/flow-kv` — `{scope, k, v, appId?}` (value ≤ 64 KiB, ≤ 500 keys/scope) | `flows:write` |
| `DELETE` | `/flow-kv` (`?scope=&k=&appId=`) | `flows:write` |
| `GET` | `/app-logic` (`?app=<id\|slug>&languages=javascript,python`) — the owner's app-logic bundles, for running `onConnectorEvent` scripts headless; only scripts in `languages` are listed (absent = JavaScript only, so Python scripts are left out); a malformed `languages` is `400` | `flows:read` |
| `GET` | `/script-profile` — the **leaf-script profile**: what FormLogic's logic *means*, as data (see below). `ETag` + `Cache-Control: private, max-age=300`; `If-None-Match` with the current tag → `304` | `flows:read` |
| `DELETE` | `/desktop-connections/self` — self-unlink: removes the calling install's own connection row and revokes the calling key. No id (the key identifies the install); a hand-entered key with no connection is left untouched | any (the key of an AI-only link holds `connector:relay` alone) |

#### `GET /api/v1/script-profile` — the leaf-script profile

A Desktop that claims a flow condition, a logic block or an app-logic script has to mean the same
thing by it that the browser does. The alternative to serving the semantics is shipping a copy of
them in the Desktop, and a copy drifts silently — the day a prelude helper changes, an automation
keeps passing on one machine and starts failing on the other with nothing raising. So FormLogic
serves the bytes and the Desktop runs exactly them.

The body is OAIY's `ScriptProfile` (`oaiy.com protocol/v1/script-profile.schema.json`) **exactly**,
with nothing wrapped around it — that schema refuses every unknown key, at the top level and inside
`python`, so an envelope here is a refusal of the whole document:

```jsonc
{ "v": 1,
  "preamble": "…",                  // formlogic/ui/src/lib/formlogic/prelude.js, LF-normalised
  "preambleSha256": "…",            // lower-case hex; the consumer verifies it before anything runs
  "instructionSteps": 200000000,    // zipp-host.ts INSTRUCTION_BUDGET_STEPS
  "python": { "contract": "formlogic-python/1",
              "files": { "formlogic.py": "…" },   // carried by every evaluation, whatever the mode
              "entry": "main", "call": "__formlogic_run__",
              "modes": [                          // one per wrapping; see below
                { "name": "flowExpression", "files": { "main.py": "…" }, "block": "logic_block.py",
                  "before": "from formlogic import *\ndef __formlogic_value__():\n    return (\n",
                  "after": "\n    )\n", "lineOffset": 3 },
                // flowModule, condition, applogic, and syntax (which names its own
                // "call": "__formlogic_compiled__", because its entry defines that and not the shared one)
              ] } }
```

**`python.modes` is what makes the document usable by anyone but FormLogic.** A flow logic block, a
condition and an app-logic script are not run as written: each is wrapped into `logic_block.py`
behind a `from formlogic import *` header, under an entry module that calls it. A mode is one such
wrapping — the entry module it adds (`files`), the file the author's source is written to
(`block`), the text that goes `before` and `after` it, how many generated lines precede the
author's first (`lineOffset`), and, where this wrapping's entry defines a different function, the
`call` to make. A job names the modes to try, in order, and carries the author's text unwrapped:

```jsonc
{ "id": "node-7", "language": "python", "mode": "python-project",
  "modes": ["flowExpression", "flowModule"],   // the second only if the first fails to COMPILE
  "source": "inputs[\"n\"] > 5", "args": [ /* the context */ ] }
```

A job that names `modes` carries no `files`, `entry`, `call` or `fallbackOnSourceError` — two ways
to build one project is an ambiguity, and OAIY refuses the whole request rather than resolving it.
The runner merges, wraps, runs, and **subtracts `lineOffset` from any line the engine blames**, so
what comes back is already the author's own numbering (`KeyError: 'missing' (line 1)`), with
locations inside the wrapper left as the engine wrote them. Dropping the driver's own frames and
renaming `logic_block.py:2` to `line 2` is the requester's pass, not the runner's; FormLogic's is
`authorMessage` in `python/pythonContract.ts`, and `src/lib/oaiy/scriptJob.ts` builds the job
above.

The document's own identity lives outside it: **the id is this path** (one provider, one document)
and **the revision is the `ETag`**, a sha256 of the served bytes. The hash covers the whole document
rather than `preambleSha256` alone, because a change to `python.files` moves no preamble and would
otherwise leave every Desktop on a stale copy until the prelude next changed. Budgets are not in the
body at all — a timeout belongs to the machine running the work, and the Desktop reads it from its
connector descriptor.

It is **authenticated** on the same `flows:read` gate as `/app-logic`, not public. The body is
FormLogic-authored code rather than the user's data, but it is the executable definition of how that
user's flows are interpreted; every caller that wants it already holds an owner token, so opening it
would only stand up a second, ungated distribution channel for code that clients execute.

Only guest-side data crosses. The driver — engine construction, the instruction-budget call, the
choice of which modes to try, the reply channel and the author-message rewrite — is host code and
stays in FormLogic. What a mode carries is guest code (an entry module, a wrapper's text), which is
why `__formlogic_value__` and `__formlogic_condition__` appear in the document and no host name
does. The document is generated by `formlogic/ui/scripts/build-script-profile.mjs` from the
same `?raw` sources the browser host imports; `npm run test:script-profile` fails CI on any drift.
A deployment with no generated artifact answers `503 script_profile_unavailable`, which a Desktop
treats as "no profile" and handles.

### Remote command relay (`connector:relay`) — desktop runtime side

A web member enqueues a connector command (e.g. an Aokie call action) for the app owner's paired
FormLogic Desktop runtime running on another machine; the desktop long-polls for pending commands,
claims one (`pending → claimed`, exactly-once) and completes it (`claimed → done|failed`). The web
member reads the result via the app-runtime endpoint below. Pending commands **expire 60 s** after
they are created (swept to `expired` on the next poll). All paths are owner-scoped: a key only ever
sees commands for the apps its owner owns.

| Method | Path | Scope |
|---|---|---|
| `GET` | `/connector-commands/pending` (`?since=<commandId>&wait=<ms ≤ 25000>&limit=`) — long-poll; returns as soon as any pending exist, else after `wait` | `connector:relay` |
| `POST` | `/connector-commands/{id}/claim` — `{instanceId?}`; `409` if already claimed or expired | `connector:relay` |
| `POST` | `/connector-commands/{id}/complete` — `{status:'done'\|'failed', result?, error?}`; `409` if not in the claimed state | `connector:relay` |

The **enqueue** + **read** side is a session-authed app-runtime surface (not `/api/v1`), used by the
web UI:

| Method | Path | Auth |
|---|---|---|
| `POST` | `/api/app/{slug}/connector-commands` — `{connectorId, command, payload?, idempotencyKey?}` → `{commandId, status}` | session; app **member** AND `connector.<connectorId>.<command>` role grant (rate-limited `connector_relay`, 30/min) |
| `GET` | `/api/app/{slug}/connector-commands/{id}` → `{command}` (status/result/error) | session; app member |

Reserve-first on `idempotencyKey`: a duplicate enqueue returns the existing command (`200` with
`idempotent:true`). The `connector.<connectorId>.<command>` gate is the SAME permission the in-app
connector client checks — a per-connector wildcard `connector.<connectorId>.*` or the bare
`connector.<connectorId>` grant also satisfies it, and the app owner always passes. A grant for one
command is matched without regard to case, and the command is queued **as the grant spells it**:
a member granted `connector.aokie.call.hangup` who sends `call.HANGUP` queues `call.hangup`. The
desktop matches a command's name exactly, so the other spelling is a command nobody granted them.
The owner and a wildcard or bare grant queue the command as written. A member who did not queue a
command reads its outcome only with a grant for that command as it was queued.

**Cleanup cron note:** pending commands are expired opportunistically as each poll starts and, while a
poll is held, every few seconds (`SWEEP_INTERVAL_SECONDS`, not on every 500 ms round; a row past its
TTL is never handed out either way); a periodic sweep should also call
`DesktopCommandService::expireStale()` (no argument = global) to reap commands from owners whose
desktop never polls.

The sealed AI and flow-run relay lanes sweep the same way, but a poll there expires only its own
owner's overdue rows. What reaches an owner who never polls again is
`DesktopAiRelayService::expireStale()` and `DesktopFlowRelayService::expireStale()` (no argument =
global), and expiring a row is what purges its sealed envelope. `bin/desktop-commands-cleanup.php`
calls all three, so how long an idle owner's overdue sealed request stays in the database is how often
that job runs: nightly by default, or hourly to bound it to the hour (the job is idempotent and
lock-guarded).

### Chat tools (site chat, Phase 6)

The floating site chat's tool surface (`docs/SITE_AI_CHAT_DESKTOP_TUNNEL_PLAN.md` §5.4). The
handlers are the MCP tool implementations extracted to `ChatToolsService`; the chat surface exposes
the v1 subset only: `list_apps, list_forms, get_form, create_app, create_app_form, create_form,
update_form, add_form_to_app, create_flow, list_responses` (`update_form` is non-destructive —
`status:'archived'` is refused).

| Method | Path | Auth |
|---|---|---|
| `POST` | `/api/ai/chat-tool-grant` — `{instanceId?}` → `{data:{grantToken, expiresAt}}` | session (demo → `403 demo_readonly`; rate-limited `chat_tools`, 60/min) |
| `GET` | `/api/ai/chat-tools/catalog` → **top-level** `{tools:[{name, description, inputSchema}]}` | session OR flk_ key with `ai:relay` (`connector:relay` grandfathered) |
| `POST` | `/api/ai/chat-tools/execute` — `{grantToken, tool, input}` → `{data:<result>}` | flk_ key ONLY, same either-scope rule |

**Grant lifecycle:** the browser mints ONE grant per chat turn, bound to the minting user + ONE
desktop instance + the `ai:chat-tools` scope, TTL **10 minutes**; only the sha256 hash is stored
(`chat_tool_grants`), and expired rows are reaped opportunistically during verification (no cron).
When `instanceId` is omitted the target desktop resolves exactly like the AI relay enqueue
(connector-assignment pin → implicit single fresh desktop → `409 ambiguous_desktop`; none →
`503 desktop_offline`). The grant travels INSIDE the sealed tunnel envelope; the desktop presents
it to `execute`, which verifies the grant (`401 grant_invalid` / `401 grant_expired`), checks the
bound instance belongs to the presenting key's owner (`403 grant_instance_mismatch`), and runs the
tool **as the granting user** — every execution is audit-logged (`chat.tool_execute` + the
per-write `chat.<tool>` rows). Other typed errors: `400 unknown_tool` (outside the subset),
`403 tool_denied` (ownership/policy denials incl. the archive refusal), `400/500 tool_failed`.

**Hosted loop:** `POST /api/ai/chat` with `tools:true` (session users only; flk_ callers get
`400 tools_unsupported`, demo gets `403 demo_readonly`) runs the same subset server-side as the
session user — a bounded loop of at most 6 model rounds, one `ai_messages` allowance unit per user
message regardless of rounds. Streaming interleaves data-only SSE events
`{"type":"tool_call",…,"status":"running"}` / `{"type":"tool_result",…,"status":"done"|"failed"}`
between content deltas.

**Caller's tools (hosted Softn Studio):** `POST /api/ai/chat` with `aiTools: 1` runs ONE model
round with tools the caller supplies and returns the model's tool calls unexecuted — the embedded
Studio editor runs its own tools. Body: `{aiTools: 1, messages, tools: [{name, description,
inputSchema}], maxOutputTokens?, stream?: false}`; messages are `{role: 'system'|'user', content}`,
`{role: 'assistant', content, toolCalls?: [{id, name, arguments: {…}}]}` and `{role: 'tool',
toolCallId, name, content, isError?}`. Answer: `{data: {content, toolCalls: [{id, name,
arguments}], stopReason, usage}}`, `arguments` being the upstream's raw JSON string and
`stopReason` its `finish_reason`. Same auth, allowance unit and metering as plain chat; never
streamed. An editor's agent writes whole files in a reply and works in dozens of rounds, so
this mode has bounds of its own: the output cap is `AI_EDITOR_MAX_OUTPUT_TOKENS` (1,024 to
32,768, default 8,192; a larger `maxOutputTokens` is clamped, never raised), and a
conversation may hold 240 messages, 96,000 characters a message and 480,000 in total. A round
may take up to 600 seconds upstream (a long reply from a local model runs for minutes), and
PHP is allowed to outlive it. An editor's plain request marked `editor: 1` (its agent's text
protocol, for a provider that cannot take tools) has the same bounds and time. Malformed
shapes are `400` before anything is charged (`AIService::validateClientToolChat`: ≤ 64 tools
with unique names and object schemas ≤ 16 KiB, ≤ 32 calls per message, a tool result must answer
a call of the assistant message it follows). Unrelated to `tools: true`, which runs FormLogic's
own tools server-side.

**Agent runs (hosted Softn Studio):** a Studio that announces `agentRuns: 1` in
`formlogic-editor-ready` is connected with `agentRuns: 1`, may be opened with
`brief: {prompt, kind: 'build'|'edit'}` beside the app, and reports its agent with
`{kind: 'agent-status', state, step?, summary?, reason?}` messages; FormLogic shows them and holds
the editor's "review" while the agent writes. A Studio from before `agentRuns` is never sent a
brief; the request is shown for the owner to paste.

---

## Submitting a response (with full scripting)

`POST /forms/{formId}/responses` — body is `{ "answers": { fieldId: value, … } }`, keyed by **field
ID** (find IDs via `GET /forms/{formId}/fields`).

```bash
curl -X POST https://<your-api-host>/api/v1/forms/FORM_ID/responses \
  -H "Authorization: Bearer flk_xxx" \
  -H "Content-Type: application/json" \
  -d '{ "answers": { "full_name": "Ada Lovelace", "score": 80 } }'
```

What happens server-side, in order — identical to a browser submission:

1. **Sanitize** — non-input and unknown fields are dropped; client-supplied `status` is ignored.
   An answer nested more than 16 levels deep, or holding more than 10,000 values, is then refused
   at once → `422` with `code` `answer_too_deep` or `answer_too_many_values` and `errors` naming the
   field (in a batch, that item fails the same way; on `PUT`, only the answers sent are checked).
   So is a submission whose answers hold more than 50,000 values between them
   (`answers_too_many_values`, naming the answers from the one that passes the limit).
2. **Calculated / hidden fields** are computed on the server (you can't set them from the client).
3. **Validation** — required fields, types, and your validation rules run. Failures → `400`.
4. **`onSubmit(ctx)` script** runs — BEFORE anything is stored. It can refuse the submission by
   returning `{ reject: true, message }`, write through `ctx.db.setField`, `ctx.db.setStatus`,
   `ctx.db.addTag`, call `ctx.http`, etc. It can also take over storage
   entirely by returning `{ store: false }`: the submission is accepted (`201`, with
   `"stored": false` on the response object) but FormLogic persists nothing — no response row,
   webhooks, flows, links or notifications — leaving the script in charge of the data
   (typically forwarded via `ctx.http`). A script that does not run to a verdict (it throws, or
   the engine stops it) refuses the submission → `503` with `code: "script_unavailable"`, and
   nothing is stored; your key is the form owner's, so the body also carries `detail`, the
   script's error. A script that made an `ctx.http` request first is different: what it did can't
   be taken back. The answer then carries `scriptRan: true` (`409` when it stopped or the record
   couldn't be stored, `422` when it refused), so don't retry it by itself. The same
   `idempotencyKey` gets the same answer and doesn't run the script again; to send it again after
   checking, use a new key.

**Success** → `201`:

```json
{
  "response": {
    "id": "…",
    "status": "approved",                 // e.g. set by the script
    "answers": { "full_name": "Ada Lovelace", "score": 80, "grade": 160 },  // incl. calculated
    "tags": ["high-score"],               // added by the script
    "submittedAt": "…"
  }
}
```

**Rejected by the script** → `422`:

```json
{ "error": true, "rejected": true, "message": "Score cannot be negative" }
```

**Validation failed** → `400`:

```json
{ "error": true, "message": "Validation failed", "errors": { "score": "This field is required" } }
```

### A record a flow run writes

A submit made by a flow run (a desktop that claimed or reserved the run) sends that run's id as
`flowRunId`, in the body of a single submit or in each batch item. The runs the record starts are
then that run's children, and the depth ceiling (16) stops a flow that writes into the form it is
bound to, which otherwise starts itself again without end. The run must be one of the key owner's,
running or finished; any other id is refused with `400 unknown_flow_run` (in a batch, that item
fails) and nothing is stored. A submit with no `flowRunId` is a person's own and starts its runs
afresh.

### Batch submit

`POST /forms/{formId}/responses/batch` with `{ "responses": [ { "answers": {…} }, … ] }` (max 100).
Each item runs the full pipeline independently; the response reports per-item success/failure:

```json
{ "total": 2, "succeeded": 1, "failed": 1,
  "results": [ { "index": 0, "success": true, "responseId": "…" },
               { "index": 1, "success": false, "errors": { "email": "Invalid email address" } } ] }
```

---

## Errors

| Status | Meaning |
|---|---|
| `400` | Validation failed (see `errors`) or malformed request |
| `401` | Missing / invalid API key |
| `403` | Key lacks the required scope (or the form isn't accepting responses) |
| `404` | Form / response not found, or not accessible to this key |
| `409` | `scriptRan: true`: the `onSubmit` script made an HTTP request, then stopped or the record couldn't be stored. Nothing was stored, and sending it again would run the script again |
| `413` | Submission too large |
| `422` | Submission rejected by the `onSubmit` script (`rejected: true`), or an answer nested too deeply / holding too many values (`code: "answer_too_deep"` / `"answer_too_many_values"` / `"answers_too_many_values"`, `errors` names the field) |
| `429` | Rate limit exceeded |
| `503` | The `onSubmit` script did not run to a verdict (`code: "script_unavailable"`; `detail` says why); nothing was stored |

Error bodies use a consistent shape: `{ "error": true, "message": "…", "errors"?: {…} }`.

---

## Notes

- The `onSubmit` script runs in the same sandbox as in the app (instruction/time/memory limits, no
  filesystem; `ctx.http`/`ctx.db` are synchronous). See the in-app **Docs → Backend scripts**.
- `PUT /forms/{formId}/responses/{id}` returns the updated record only if the key also holds
  `responses:read`; a `responses:manage`-only key gets `{ "success": true, "id": "…" }`.
- A successful API submission triggers the form's "new response" email notification and is recorded
  in the audit log, just like a browser submission.
- `from` and `to` (a list, an app's records, analytics) are UTC: a day (`2026-06-30`), all of which
  is meant, so `to` reaches its end, or a time (`2026-06-30 09:00:00`, or ISO 8601 with a zone, its
  `+` sent as `%2B`). Anything else is `400`. Analytics asked for between two are of those days
  alone, their totals and views included.
- `answersGte.<field>` and `answersLte.<field>` are looked for in the whole form, before `limit`.
- An `idempotencyKey` on `POST /flows/{flowId}/run` runs the flow once. Sent again with the same
  `inputs`, it is answered with the run there was, however it ended (`"idempotent": true` for one
  that ran in the cloud); with other inputs, `409` and `"conflict": true`; while it still runs,
  `409` and `"processing": true`. A request that ran nothing (no credits left) leaves the key free.
  Both `409`s are for a run in the cloud: one queued for a computer or a browser is answered with the
  run there was, whatever the inputs.
- A form whose records are kept in an app's own table (a form made from a hosted app's SQLite table)
  lists them by that table's columns: `status`, `from`/`to`, `answers.<field>`, `answersGte.<field>`,
  `answersLte.<field>`, `answersPhone.<field>`, `updatedSince`, `limit` and `offset` all apply. What
  the table cannot answer is refused with `400` and `code: "response_list_unsupported"`, never
  answered with other rows: `from`/`to` when no column says when a row was made, `updatedSince` when
  the table has no `updated_at` column, and `afterId` (page with `offset`). Such a table is read by
  `offset` no further than 100,000 rows in; past that the answer is `400` with
  `code: "response_list_offset_limit"`. With `updatedSince`, its `deleted` lists only the records
  deleted through the form, never the rows the app deletes itself, so `deletedComplete` is always
  `false` (see `docs/FORMLOGIC_DESKTOP.md` §9). `If-Match` on a `PUT` is checked against the row as
  for any form: `412` with `code: "version_conflict"` when it has changed.
- Such a form's answers are the table's values whole, in a list, one record and an export alike:
  a text however long, a number as a number, a binary value as `"[binary]"`, and bytes that are not
  UTF-8 replaced. A list or object a field holds (ticked boxes, a location, files) is given as one,
  and a linked record's id is always text (`"5"`), though the table keeps it as a number; a number
  is taken for one too. A record's `status` is its status column's value as text (`"2"` in a column of
  numbers), or `"submitted"` where the row has none; `status=` lists exactly the records given that
  status, and `status=submitted` the ones with none. A status given with a new record (an
  `onSubmit` script's, a batch import row's `status`) is written to that column only where it can
  be read back: never `"submitted"` (the column keeps its default), never a word into a column of
  numbers, and never over an answer given for the same column. A CSV import writes no status.
- A form's `retentionDays` deletes its records once they are that old, by when they were made. For
  a form kept in a table that was made for it (a Form App's Unified SQLite database) that is the
  table's created-at column, and each record goes as one delete does (its tombstone, its links);
  a table with no such column is not purged. A form bound to a table of an app's own is never
  purged: those rows are the app's data. `GET /forms/{formId}` says which, for a form with a
  period: `retention: { "days": 90, "applies": true }`, or `"applies": false` with a `reason`.
