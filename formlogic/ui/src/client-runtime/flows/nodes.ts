// FormLogic Flows v0 node set (docs/FORMLOGIC_FLOWS.md §4).
//
// Each node is interpreted by the executor against a WorkflowGraph. Node handlers only see
// (a) JSON node data, (b) the run scope (inputs/event/app + prior node outputs), and
// (c) the injected FlowExecutorDeps — the SAME capability boundary as app-logic effects:
// expressions run in the ZIPP sandbox (never eval), formlogic.* writes go through the
// viewer's authenticated session, connector requests through the standard permission-gated
// connector client, and HTTP is allow-listed to OAIY + the FormLogic API only.
// Unsupported node types fail the run with `invalid_flow` naming the node — flows authored
// in the full F2I editor degrade loudly, never silently.
import { getDesktopBaseUrl } from '../desktop/desktopTypes';
import type { FlowRunErrorCode, WorkflowGraphNode } from '../../types/flows';
import type { LogicLanguage } from '../../lib/formlogic/zipp-host';
import { extractByPath, renderRequestTemplate, type AiCapability, type ResolvedAiProvider } from './aiProviders';
import type { DefaultLlmOutcome } from './aiDefault';
import {
  interpolateTemplate,
  resolveDeep,
  resolveSelector,
  scopeToContext,
  type SelectorScope,
} from './selectors';

/** Hard cap on nodes executed per run (docs §4: total-node budget). */
export const FLOW_NODE_BUDGET = 50;

/**
 * The `node.type` values `executeNode()` implements (docs §4 + §9). This is the executor's
 * declared contract — it MUST stay in lock-step with the `switch (node.type)` in executeNode
 * below (adding a case here without a case there, or vice-versa, is caught by the
 * nodeCatalog↔executor parity test). The editor's node catalog marks exactly these types
 * `executable`; every other palette node is display-only ("Requires OAIY").
 */
export const EXECUTABLE_NODE_TYPES = [
  'input',
  'output',
  'condition',
  'template',
  'logic_block',
  'llm_chat',
  // Generic ServiceDefinition action (extensible-flows plan §7). Executable contract-wise,
  // but v1 executes only on OAIY — the browser case is a typed, actionable
  // refusal until the browser→Desktop invoke route lands.
  'service_action',
  // Awaited flow-to-flow composition (plan §8, browser v1) — the child invoker lives in
  // deps.invokeChildFlow (dispatcher-wired); contexts without it refuse typed.
  'flow_call',
  'http_request',
  'formlogic_list_responses',
  'formlogic_submit_response',
  'formlogic_update_response',
  'native_app_request',
  'native_record_action',
  'connector_request',
  'storage_get',
  'storage_set',
  'aokie_speak',
  // Desktop-service-backed nodes (docs §4). Real + executable: they drive a local
  // OAIY service over its loopback HTTP API. Unreachable → an ACTIONABLE
  // node_failed ("install & start the service in OAIY → Services").
  'browser_action',
  'image_gen',
  'stt_transcribe',
  'tts_speak',
  // Read-only listing of the Desktop's managed services (id/status/port/url) —
  // lets a logic block resolve `service:<id>` source picks to live loopback
  // URLs at configure time. Desktop absent → { services: [] }, never an error.
  'desktop_services',
] as const;

export type ExecutableNodeType = (typeof EXECUTABLE_NODE_TYPES)[number];

/** Default wall-clock budget for one logic_block evaluation (docs §4). */
export const LOGIC_BLOCK_DEFAULT_TIMEOUT_MS = 2000;
/** Bounds for a node-declared `data.timeoutMs` override, shared by logic_block AND condition (docs §4). */
const NODE_TIMEOUT_MIN_MS = 100;
const NODE_TIMEOUT_MAX_MS = 30000;

/** Capability a flow must declare (nodeCapabilities) before storage_set / formlogic.store may write. */
export const KV_WRITE_CAPABILITY = 'formlogic.kv.write';

// ── Logic languages (formlogic-python/1) ──────────────────────────────────────────────────
// condition and logic_block nodes run author code; `data.language` picks its language.
// FlowService::sanitizeFlowJson (FlowLogicLanguages.php) accepts exactly the same values,
// so a flow that saves also runs.

/** The languages a code node may declare. */
export const LOGIC_LANGUAGES: readonly LogicLanguage[] = ['javascript', 'python'];

/** Node types whose code runs in the sandbox in the language `data.language` names. */
export const CODE_NODE_TYPES: readonly string[] = ['condition', 'logic_block'];

function isLogicLanguage(value: string): value is LogicLanguage {
  return (LOGIC_LANGUAGES as readonly string[]).includes(value);
}

/**
 * The language a code node declares. Absent, null or '' is JavaScript: every graph saved
 * before Python has no language. Anything else is returned as written (a non-string as its
 * JSON text), so the caller decides how to refuse it.
 */
export function declaredLogicLanguage(data: Record<string, unknown>): string {
  const raw = data.language;
  if (raw === undefined || raw === null || raw === '') return 'javascript';
  return typeof raw === 'string' ? raw : JSON.stringify(raw) ?? String(raw);
}

// ── Desktop capability vocabulary (docs/FORMLOGIC_DESKTOP.md §8) ─────────────────────────────
// The tokens a Desktop heartbeat upserts to desktop-connections. The browser's deferral gate
// (flowDispatcher desktopTakesLanguages), the relay-target picker (capabilitiesRunLanguages) and
// the server's relay, reserve, claim and listing gates (FlowLogicLanguages::desktopRuns) all read
// them by one rule. One place for the vocabulary.

/**
 * Prefix of the token naming a logic language the Desktop runs ('logic-language:python'). Any
 * token with this prefix marks a ZIPP-era Desktop (OAIY on ZIPP emits 'logic-language:javascript'
 * at minimum); a Desktop that sends none is a legacy build, which runs JavaScript only.
 */
export const LOGIC_LANGUAGE_CAPABILITY_PREFIX = 'logic-language:';

/**
 * The token a ZIPP-era Desktop sends only while its ZIPP script host is healthy. Without it a
 * ZIPP-era Desktop cannot run any logic, so the browser keeps the work. A legacy Desktop never
 * sends it, and it is not itself a ZIPP-era marker.
 */
export const DESKTOP_ENGINE_CAPABILITY = 'logic-engine:zipp';

/**
 * The capability token a Desktop heartbeat carries for each logic language it runs
 * ('logic-language:python'; FlowLogicLanguages::fromCapabilities). A Desktop that names none is
 * one built before Python, which runs Python as JavaScript.
 */
export function logicLanguageCapability(language: string): string {
  return `${LOGIC_LANGUAGE_CAPABILITY_PREFIX}${language}`;
}

/**
 * Whether a Desktop advertising `capabilities` is a ZIPP-era build whose engine is not reporting
 * healthy: it names a language but not DESKTOP_ENGINE_CAPABILITY, so right now it runs nothing.
 * A legacy Desktop (no language token) is never "down" — it has no engine to report.
 */
export function capabilitiesEngineDown(capabilities: readonly string[]): boolean {
  return (
    capabilities.some((token) => token.startsWith(LOGIC_LANGUAGE_CAPABILITY_PREFIX))
    && !capabilities.includes(DESKTOP_ENGINE_CAPABILITY)
  );
}

/**
 * Whether the SERVER would queue a relay run of code in `languages` for a Desktop advertising
 * `capabilities` (DesktopFlowRelayController::enqueue via FlowLogicLanguages::desktopRuns) — the
 * rule the browser-side deferral gate, desktopTakesLanguages, applies per row: a ZIPP-era Desktop
 * whose engine is not reporting healthy runs nothing, JavaScript included (409
 * engine_unavailable); otherwise JavaScript needs no token and any other language needs its
 * 'logic-language:<id>' (409 language_unsupported). `languages` may be empty: a flow without
 * code still needs a Desktop whose engine is up.
 */
export function capabilitiesRunLanguages(capabilities: readonly string[], languages: readonly string[]): boolean {
  if (capabilitiesEngineDown(capabilities)) return false;
  return languages.every((language) => language === 'javascript' || capabilities.includes(logicLanguageCapability(language)));
}

/** Every language a graph's code nodes declare, sorted and distinct (invalid ones as written). */
export function flowLogicLanguages(graph: { nodes?: unknown } | null | undefined): string[] {
  const nodes = graph && Array.isArray(graph.nodes) ? (graph.nodes as unknown[]) : [];
  const languages = new Set<string>();
  for (const node of nodes) {
    if (!node || typeof node !== 'object') continue;
    const { type, data } = node as { type?: unknown; data?: unknown };
    if (typeof type !== 'string' || !CODE_NODE_TYPES.includes(type)) continue;
    languages.add(declaredLogicLanguage(data && typeof data === 'object' ? (data as Record<string, unknown>) : {}));
  }
  return [...languages].sort();
}

// ── formlogic_list_responses contract (docs/FORMLOGIC_FLOWS.md §4) ─────────────────────────
// FROZEN CONTRACT — the desktop Rust runner mirrors this exactly. The node fetches up to
// `limit` rows, normalizes each to a FlowResponseRow, applies the ANDed `filters` client-side,
// and returns a STRUCTURED object so downstream nodes reference $nodes.<id>.first.answers.<field>,
// .count, .found or .responses. See docs §4 for the worked caller-lookup example.

/** Default number of rows formlogic_list_responses scans before filtering. */
export const LIST_RESPONSES_DEFAULT_LIMIT = 200;
/** Hard cap on rows formlogic_list_responses will scan (client-side filtering is per-page). */
export const LIST_RESPONSES_MAX_LIMIT = 500;

/** A comparison operator for a formlogic_list_responses filter row. */
export type FlowFilterOp = 'eq' | 'neq' | 'contains' | 'gt' | 'lt' | 'gte' | 'lte' | 'in' | 'phone_eq';

/** One AND-ed filter over a form field: `answers[field] <op> value`. */
export interface FlowResponseFilter {
  field: string;
  op: FlowFilterOp;
  /** Literal or a `$` selector resolved against the run scope before matching. */
  value: unknown;
}

/** A response normalized to the shape downstream nodes see. */
export interface FlowResponseRow {
  id: string;
  answers: Record<string, unknown>;
  submittedAt?: string;
  status?: string;
}

/** The structured output of a formlogic_list_responses node. */
export interface FlowListResponsesResult {
  responses: FlowResponseRow[];
  count: number;
  first: FlowResponseRow | null;
  found: boolean;
}

const FILTER_OPS = new Set<FlowFilterOp>(['eq', 'neq', 'contains', 'gt', 'lt', 'gte', 'lte', 'in', 'phone_eq']);

/** Typed executor failure carrying the flow-run-result error code + offending node. */
export class FlowExecError extends Error {
  readonly code: FlowRunErrorCode;
  readonly nodeId?: string;

  constructor(code: FlowRunErrorCode, message: string, nodeId?: string) {
    super(message);
    this.name = 'FlowExecError';
    this.code = code;
    this.nodeId = nodeId;
  }
}

/**
 * Thrown by `invokeDesktopAiChat` when the request went out and no answer came back in time.
 * The provider may be answering still, so llm_chat does not send it a second time: a provider
 * that bills by the request would bill for both.
 */
export class DesktopAiUnansweredError extends Error {
  constructor(message: string) {
    super(message);
    this.name = 'DesktopAiUnansweredError';
  }
}

/**
 * Capabilities injected into a run. The browser wiring (flowDispatcher) binds these to the
 * ZIPP sandbox engine, the app runtime store and the connector client; tests inject fakes.
 */
export interface FlowExecutorDeps {
  /**
   * The app whose runtime is executing this flow (absent for workspace flows).
   * `http_request` uses it to decide whether the viewer's session may travel
   * with a same-origin API call: only the app's OWN runtime namespace.
   */
  appSlug?: string;
  /**
   * Sandboxed boolean expression over a JSON context (ZIPP — never eval).
   * `budgetMs`, when given, is the node's own clamped `data.timeoutMs`
   * (100ms–30s). It sizes the engine's wall-clock watchdog, which terminates
   * the evaluation Worker, instead of that watchdog always using its default.
   * Inside the VM the limits count work (instructions, heap), not time.
   * `language` is the node's `data.language`, resolved: executeNode always passes it.
   */
  evaluateBoolean(expr: string, ctx: Record<string, unknown>, budgetMs?: number, language?: LogicLanguage): Promise<boolean>;
  /**
   * Sandboxed value expression over a JSON context (ZIPP — never eval).
   * `budgetMs` is logic_block's clamped `data.timeoutMs` (or the 2s default) —
   * see `evaluateBoolean`, as is `language`.
   */
  evaluateExpression(expr: string, ctx: Record<string, unknown>, budgetMs?: number, language?: LogicLanguage): Promise<unknown>;
  /** Read a form's responses with the viewer's session/permissions. */
  listResponses(formId: string, query?: Record<string, unknown>): Promise<unknown[]>;
  /**
   * Submit through the normal authenticated pipeline (validation + onSubmit + idempotency).
   * `flowRunId` names the run writing the record: the runs the record starts become its
   * children on the server, so a flow writing into the form it is bound to stops at the
   * lineage depth ceiling instead of starting itself again for ever.
   */
  submitResponse(formId: string, answers: Record<string, unknown>, options?: { flowRunId?: string }): Promise<unknown>;
  updateResponse(formId: string, responseId: string, answers: Record<string, unknown>): Promise<unknown>;
  /** Standard connector gateway (connector.<id>.<command> permission gating applies). */
  connectorRequest(connectorId: string, command: string, payload?: unknown): Promise<unknown>;
  /** Fetch override for llm_chat / http_request (defaults to global fetch). */
  fetchFn?: typeof fetch;
  /** Flow KV read (docs §9) — the app store inside an app runtime, else the owner's workspace store. */
  kvGet?(scope: string, key: string): Promise<unknown>;
  /** Flow KV upsert (docs §9). Callers are gated by the KV_WRITE_CAPABILITY check in storage_set. */
  kvSet?(scope: string, key: string, value: unknown): Promise<unknown>;
  /** One KV scope's entries as a plain {key: value} object (logic_block's read-only `kv` snapshot). */
  kvList?(scope: string): Promise<Record<string, unknown>>;
  /**
   * Resolve a running OAIY local AI service exposing an OpenAI-compatible
   * chat endpoint (GET /api/services on the paired Desktop). Null when Desktop is absent,
   * unpaired, or runs no suitable service.
   */
  resolveDesktopLlmEndpoint?(): Promise<{ endpoint: string; service: string } | null>;
  /**
   * Browser-local AI provider registry lookup. Used as a compatibility fallback
   * when a selected provider is not available through paired Desktop.
   */
  resolveAiProvider?(capability: AiCapability, providerId: string): Promise<ResolvedAiProvider | null>;
  /**
   * Invoke a named chat provider through paired OAIY. Desktop
   * attaches the credential; the browser sends only the provider id and request
   * body. `null` means no matching paired provider, so legacy browser/local
   * resolution may continue. A thrown error means a matched provider failed and
   * must not silently fall through to a different model. It is asked once more,
   * unless the error is a DesktopAiUnansweredError.
   */
  invokeDesktopAiChat?(
    providerId: string,
    body: Record<string, unknown>,
    signal?: AbortSignal
  ): Promise<Record<string, unknown> | null>;
  /**
   * Plan §5.6 "Default (from Settings)" alias runner (browser: aiDefault.resolveDefaultLlm,
   * wired by flowDispatcher). Consulted by llm_chat ONLY when the node has no explicit
   * provider ('' / 'default') and no endpoint override; its typed failures propagate —
   * the node never falls through to a different source. Runtimes without the settings
   * surface simply omit this dep and keep the legacy endpoint/provider chain.
   */
  runDefaultAiChat?(
    messages: Array<{ role: string; content: string }>,
    signal?: AbortSignal
  ): Promise<DefaultLlmOutcome>;
  /** Configured app-level OpenAI-compatible AI base URL, when the app provides one. */
  getAppAiBase?(): string | null;
  /**
   * Resolve a running OAIY local SERVICE's loopback base URL by its id
   * (e.g. 'playwright-browser') via the paired Desktop's GET /api/services.
   * Backs the desktop-service nodes (browser_action, and image_gen when it names a service
   * of the person's own). Null when Desktop is absent, unpaired, or the service isn't
   * running — the node then fails with an actionable "install & start the service in OAIY"
   * message.
   */
  resolveDesktopServiceBase?(serviceId: string): Promise<string | null>;
  /**
   * A picture from the paired OAIY's own engine: the picture model switched on there, or the
   * one `body.model` names (an OpenAI-compatible images answer). image_gen's source when the
   * node names neither an endpoint nor a service. Null when no OAIY is paired here.
   * `unanswered`: OAIY took the request and no answer came in time (it may be drawing still).
   */
  generateDesktopImage?(
    body: Record<string, unknown>,
    signal?: AbortSignal
  ): Promise<{ ok: true; data: Record<string, unknown> } | { ok: false; message: string; unanswered?: true } | null>;
  /**
   * List the paired Desktop's managed services (id/name/category/status/port +
   * loopback url when running) for the `desktop_services` node. Absent desktop
   * / unpaired → [] — the node result is then { services: [] } and flows fall
   * back to their legacy custom-endpoint fields.
   */
  listDesktopServices?(): Promise<
    Array<{ id: string; name: string; category: string; status: string; port: number; url: string }>
  >;
  /**
   * Invoke a child flow for the `flow_call` node (extensible-flows plan §8, the browser
   * FlowInvoker — wired by flowDispatcher). The implementation owns resolution (stable
   * flow id → this app's runtime flows), recursion/depth guards over `callStack`, run
   * reservation, execution and completion. It throws Error whose message starts with a
   * §6.7 code (`dependency_missing:` / `recursion_detected:` / `root_budget_exceeded:`)
   * on refusal; contexts without an app runtime omit the dep entirely.
   */
  invokeChildFlow?(req: {
    targetFlowId: string;
    inputs: Record<string, unknown>;
    callNodeId: string;
    /** Awaited ancestry INCLUDING the calling flow (stable ids, root first). */
    callStack: readonly string[];
    /** The calling run's log id — recorded as the child's parent (lineage, plan §8.7). */
    parentRunId?: string;
    timeoutMs?: number;
    signal?: AbortSignal;
  }): Promise<{
    status: 'done' | 'error' | 'timeout' | 'cancelled';
    result?: unknown;
    error?: { code: string; message: string; nodeId?: string };
    runId?: string;
  }>;
  /**
   * Run one `service_action` node through the paired same-machine Desktop's
   * ServiceActionHost (plan §7.6 — wired by flowDispatcher over the token-gated
   * loopback gateway with an exact owner-minted action capability). Absent dep =
   * no Desktop leg in this context → the node keeps its typed Desktop-only
   * refusal. `desktopUnreachable` marks not-paired/not-running failures so the
   * node can fall back to that SAME refusal (remote browsers behave exactly as
   * before this route existed).
   */
  invokeServiceAction?(req: ServiceActionInvokeRequest): Promise<ServiceActionInvokeResult>;
  /**
   * Invoke another hosted SoftN / container app backend owned by the same account
   * (POST /api/flows/internal/native-app-request).
   */
  nativeAppRequest?(req: {
    appId: string;
    method: string;
    path: string;
    query?: Record<string, unknown>;
    body?: unknown;
    /** The run making the call: runs its writes start descend from it (see submitResponse). */
    flowRunId?: string;
  }): Promise<{ status: number; ok: boolean; body: unknown }>;
  /**
   * Read or write a record in a hosted app's SQLite database owned by the same account
   * (POST /api/flows/internal/native-record-action).
   */
  nativeRecordAction?(req: {
    appId: string;
    table: string;
    operation: 'list' | 'read' | 'create' | 'update' | 'delete';
    key?: Record<string, unknown>;
    values?: Record<string, unknown>;
    q?: string;
    filter?: unknown;
    limit?: number;
    /** The run writing the record: runs the write starts descend from it (see submitResponse). */
    flowRunId?: string;
  }): Promise<unknown>;
  /**
   * Before a node calls a URL its flow names on the viewer's computer: throws unless the
   * viewer allowed this app (client-runtime/appLocalAccess.ts). Absent in a workspace run.
   */
  confirmLocalAccess?(): Promise<void>;
}

/** One §7.6 browser→Desktop service-action invocation (deps.invokeServiceAction). */
export interface ServiceActionInvokeRequest {
  definitionId: string;
  actionId: string;
  /** Opaque AI provider profile id — the Desktop composes the gateway URL. */
  connection: string;
  input: unknown;
  timeoutMs?: number;
  signal?: AbortSignal;
}

export type ServiceActionInvokeResult =
  | { ok: true; output: unknown }
  /** `code` is the §6.7 code (or a transport code); the node surfaces `code: message`. */
  | { ok: false; code: string; message: string; desktopUnreachable?: boolean };

/** Everything one node execution can see. */
export interface FlowNodeContext {
  node: WorkflowGraphNode;
  /** Selector scope for the run: $inputs / $event / $app / $nodes / $upstream. */
  scope: SelectorScope;
  signal: AbortSignal;
  deps: FlowExecutorDeps;
  /** The running flow's declared nodeCapabilities (null/absent = none declared). */
  capabilities?: string[] | null;
  /** The running flow's slug — the default KV scope is 'flow:<slug>' (docs §9). */
  flowSlug?: string;
  /** Awaited-call ancestry incl. this flow (flow_call guards — plan §8.8). */
  callStack?: readonly string[];
  /** This run's reserved run-log id (flow_call lineage — plan §8.7). */
  runId?: string;
}

/**
 * HTTP allow-list (docs §4): OAIY's loopback base URL and the same-origin
 * FormLogic API only. Anything else is a capability_denied — flows can never exfiltrate
 * to arbitrary hosts from the viewer's browser.
 */
export function isAllowedFlowUrl(url: string): boolean {
  const desktop = getDesktopBaseUrl();
  if (url === desktop || url.startsWith(desktop + '/')) return true;
  const path = sameOriginPath(url);
  return path !== null && (path === '/api' || path.startsWith('/api/'));
}

/**
 * The path a same-origin URL really reaches, or null for any other URL. Judge this
 * and never the string a flow wrote: fetch resolves `..`, `%2e%2e` and backslashes
 * before it sends, so `/api/app/mine/../../auth/me/export` is not under
 * `/api/app/mine/`. Only an absolute path or this origin counts: a relative URL
 * resolves against the page, and that is not something a flow should depend on.
 */
function sameOriginPath(url: string): string | null {
  const origin = typeof window !== 'undefined' && window.location?.origin ? window.location.origin : null;
  if (!url.startsWith('/') && !(origin && (url === origin || url.startsWith(`${origin}/`)))) return null;
  const base = origin ?? 'http://same-origin.invalid';
  try {
    const resolved = new URL(url, base);
    return resolved.origin === base ? resolved.pathname : null;
  } catch {
    return null;
  }
}

/**
 * True for loopback-only http(s) URLs (127.0.0.1 / localhost / ::1). Desktop-managed AI
 * services run on their own loopback ports (Ollama on 11434, llama.cpp on 8080, …), so an
 * endpoint RESOLVED FROM the paired Desktop's /api/services list is allowed when — and only
 * when — it stays on the local machine. An author-supplied URL that passes this is on the
 * viewer's computer, and goes through confirmLocalEndpoint.
 */
export function isLoopbackUrl(url: string): boolean {
  try {
    const u = new URL(url);
    if (u.protocol !== 'http:' && u.protocol !== 'https:') return false;
    return u.hostname === '127.0.0.1' || u.hostname === 'localhost' || u.hostname === '[::1]' || u.hostname === '::1';
  } catch {
    return false;
  }
}

/** The control ports of FormLogic Desktop and OAIY (DESKTOP_BASE_CANDIDATES). */
const RUNTIME_CONTROL_PORTS = new Set(['17872', '17972']);

/**
 * A URL a flow names, about to be called, may be on the viewer's computer. An app's flow
 * is its author's code in the viewer's browser, and OAIY trusts the site it is linked to
 * with no token at all, so naming a loopback URL must not step around what the viewer
 * allowed: a node's fixed path is no help, a `?` in the endpoint swallows it. The runtimes'
 * control ports are never for an app's flow, whose way in is connectors, and anything else
 * local is the viewer's to allow (deps.confirmLocalAccess). A workspace run is the person's
 * own flow, and has neither rule.
 */
async function confirmLocalEndpoint(ctx: FlowNodeContext, url: string): Promise<void> {
  if (!isLoopbackUrl(url)) return;
  const { node, deps } = ctx;
  if (deps.appSlug && RUNTIME_CONTROL_PORTS.has(new URL(url).port)) {
    throw new FlowExecError('capability_denied', `Node '${node.id}' may not call the desktop runtime directly: an app reaches it through connectors`, node.id);
  }
  try {
    await deps.confirmLocalAccess?.();
  } catch (err) {
    throw new FlowExecError('capability_denied', `Node '${node.id}': ${err instanceof Error ? err.message : String(err)}`, node.id);
  }
}

function nodeData(node: WorkflowGraphNode): Record<string, unknown> {
  return node.data && typeof node.data === 'object' ? node.data : {};
}

function requireString(node: WorkflowGraphNode, data: Record<string, unknown>, keys: string[]): string {
  for (const key of keys) {
    const v = data[key];
    if (typeof v === 'string' && v.trim() !== '') return v;
  }
  throw new FlowExecError(
    'invalid_flow',
    `Node '${node.id}' (${node.type}) is missing '${keys[0]}'`,
    node.id
  );
}

/**
 * Capability gate shared by connector_request and aokie_speak (its inlined sugar form) —
 * a flow must declare EITHER the exact 'connector.<id>.<command>' capability OR the
 * connector-wide wildcard 'connector.<id>.*' in nodeCapabilities before it may dispatch to
 * the connector gateway. Same declare-then-grant model as KV_WRITE_CAPABILITY above; keep
 * both call sites routed through this one function so they can't drift out of sync.
 */
function requireConnectorCapability(ctx: FlowNodeContext, connectorId: string, command: string, nodeId: string): void {
  const exact = `connector.${connectorId}.${command}`;
  const wildcard = `connector.${connectorId}.*`;
  const granted = ctx.capabilities ?? [];
  if (!granted.includes(exact) && !granted.includes(wildcard)) {
    throw new FlowExecError(
      'capability_denied',
      `Node '${nodeId}' requires the '${exact}' capability — add \`${exact}\` or \`${wildcard}\` to the flow's nodeCapabilities`,
      nodeId
    );
  }
}

/** JSON expression context shared by condition/logic_block (keys become sandbox globals). */
function exprContext(ctx: FlowNodeContext): Record<string, unknown> {
  return {
    inputs: ctx.scope.inputs ?? {},
    event: ctx.scope.event ?? null,
    app: ctx.scope.app ?? null,
    nodes: ctx.scope.nodes ?? {},
    upstream: ctx.scope.upstream ?? null,
    ...(ctx.scope.data !== undefined ? { data: ctx.scope.data } : {}),
  };
}

/** A code node's language; one no runtime implements fails the run as invalid_flow. */
function requireLogicLanguage(node: WorkflowGraphNode, data: Record<string, unknown>): LogicLanguage {
  const language = declaredLogicLanguage(data);
  if (isLogicLanguage(language)) return language;
  throw new FlowExecError(
    'invalid_flow',
    `Node '${node.id}' (${node.type}) has an unknown language ${JSON.stringify(language)}: use 'javascript' or 'python'`,
    node.id
  );
}

/** Default KV scope for a node: node data.scope, else 'flow:<slug>', else 'app' (docs §9). */
function kvScopeFor(data: Record<string, unknown>, ctx: FlowNodeContext): string {
  if (typeof data.scope === 'string' && data.scope.trim() !== '') return data.scope;
  return ctx.flowSlug ? `flow:${ctx.flowSlug}` : 'app';
}

/** Resolve a storage node's key: literal string or a `$` selector into the run scope. */
function resolveKvKey(node: WorkflowGraphNode, data: Record<string, unknown>, ctx: FlowNodeContext): string {
  const raw = requireString(node, data, ['key', 'k']);
  const resolved = resolveSelector(raw, ctx.scope);
  if (typeof resolved !== 'string' || resolved === '') {
    throw new FlowExecError('node_failed', `Node '${node.id}' key did not resolve to a string`, node.id);
  }
  return resolved;
}

/**
 * Clamp a node's declared `data.timeoutMs` into [100, 30000] (docs §4), or
 * `undefined` when absent/not a finite number — callers then fall back to
 * their own default budget, preserving today's behavior for nodes that don't
 * declare an override.
 */
function clampDeclaredTimeoutMs(data: Record<string, unknown>): number | undefined {
  return typeof data.timeoutMs === 'number' && Number.isFinite(data.timeoutMs)
    ? Math.min(Math.max(data.timeoutMs, NODE_TIMEOUT_MIN_MS), NODE_TIMEOUT_MAX_MS)
    : undefined;
}

/** Race a node-scoped promise against a wall-clock deadline (logic_block's 2s default). */
async function withNodeTimeout<T>(promise: Promise<T>, timeoutMs: number, node: WorkflowGraphNode): Promise<T> {
  // Suppress unhandled rejection if the timeout wins and `promise` later rejects.
  void promise.catch(() => {});
  let timer: ReturnType<typeof setTimeout> | undefined;
  try {
    return await Promise.race([
      promise,
      new Promise<never>((_resolve, reject) => {
        timer = setTimeout(
          () => reject(new FlowExecError('timeout', `Node '${node.id}' (${node.type}) exceeded ${timeoutMs}ms`, node.id)),
          timeoutMs
        );
      }),
    ]);
  } finally {
    clearTimeout(timer);
  }
}

/** Resolve a node-data form reference (formId or selector). */
function resolveFormRef(node: WorkflowGraphNode, data: Record<string, unknown>, ctx: FlowNodeContext): string {
  const raw = requireString(node, data, ['form', 'formId']);
  const resolved = resolveSelector(raw, ctx.scope);
  if (typeof resolved !== 'string' || resolved === '') {
    throw new FlowExecError('node_failed', `Node '${node.id}' form reference did not resolve to a form id`, node.id);
  }
  return resolved;
}

/** Clamp a node's `limit` into [1, LIST_RESPONSES_MAX_LIMIT], defaulting when unset/invalid. */
function clampListLimit(raw: unknown): number {
  const n = typeof raw === 'number' && Number.isFinite(raw) ? Math.floor(raw) : LIST_RESPONSES_DEFAULT_LIMIT;
  return Math.min(Math.max(n, 1), LIST_RESPONSES_MAX_LIMIT);
}

/** First defined non-empty string among the candidates (for tolerant field aliasing). */
function firstString(...candidates: unknown[]): string | undefined {
  for (const c of candidates) {
    if (typeof c === 'string' && c !== '') return c;
  }
  return undefined;
}

/** Normalize a raw response record (snake/camel tolerant) to a FlowResponseRow, or null. */
function normalizeResponseRow(raw: unknown): FlowResponseRow | null {
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return null;
  const r = raw as Record<string, unknown>;
  const id = typeof r.id === 'string' ? r.id : typeof r.id === 'number' ? String(r.id) : '';
  const answers =
    r.answers && typeof r.answers === 'object' && !Array.isArray(r.answers)
      ? (r.answers as Record<string, unknown>)
      : {};
  const row: FlowResponseRow = { id, answers };
  const submittedAt = firstString(r.submittedAt, r.submitted_at, r.createdAt, r.created_at);
  if (submittedAt !== undefined) row.submittedAt = submittedAt;
  const status = firstString(r.status);
  if (status !== undefined) row.status = status;
  return row;
}

/** Parse a node's `data.filters` into typed rows (unknown ops → 'eq'; empty fields dropped). */
function parseResponseFilters(raw: unknown): FlowResponseFilter[] {
  if (!Array.isArray(raw)) return [];
  const out: FlowResponseFilter[] = [];
  for (const item of raw) {
    if (!item || typeof item !== 'object') continue;
    const r = item as Record<string, unknown>;
    const field = typeof r.field === 'string' ? r.field.trim() : '';
    if (field === '') continue;
    const op = typeof r.op === 'string' && FILTER_OPS.has(r.op as FlowFilterOp) ? (r.op as FlowFilterOp) : 'eq';
    out.push({ field, op, value: r.value });
  }
  return out;
}

/** Loose equality consistent with stored field values: identity, else String() compare. */
function looseEquals(a: unknown, b: unknown): boolean {
  if (a === b) return true;
  if (a == null || b == null) return false;
  return String(a) === String(b);
}

/** Numeric compare with a locale string fallback when either side is non-numeric. */
function numericCompare(a: unknown, b: unknown): number {
  const na = Number(a);
  const nb = Number(b);
  if (!Number.isNaN(na) && !Number.isNaN(nb)) return na - nb;
  return String(a ?? '').localeCompare(String(b ?? ''));
}

/** `one of` membership: the filter value is an array or a comma list; loose-equals membership. */
function inList(fieldValue: unknown, filterValue: unknown): boolean {
  const list = Array.isArray(filterValue)
    ? filterValue
    : String(filterValue ?? '')
        .split(',')
        .map((s) => s.trim())
        .filter((s) => s !== '');
  return list.some((item) => looseEquals(fieldValue, item));
}

/** Evaluate one filter op against a field value (see docs §4 for op semantics). */
/**
 * Phone-normalized equality (`phone_eq`): both sides reduced to digits and
 * compared on the last-9-digit suffix — the rule the Aokie caller lookups
 * have always used, so '+61 491 570 156' matches '0491570156'. Fewer than
 * 6 digits on either side never matches (a short fragment would match
 * everything). Mirrored by the Rust runner and by the server's
 * `answersPhoneEq` pushdown (ResponseService::phoneDigitsMatch).
 */
export function phoneDigitsMatch(stored: unknown, wanted: unknown): boolean {
  const a = String(stored ?? '').replace(/\D+/g, '');
  const b = String(wanted ?? '').replace(/\D+/g, '');
  if (a.length < 6 || b.length < 6) return false;
  return a.slice(-9) === b.slice(-9);
}

function matchesFilterOp(fieldValue: unknown, op: FlowFilterOp, filterValue: unknown): boolean {
  switch (op) {
    case 'eq':
      return looseEquals(fieldValue, filterValue);
    case 'neq':
      return !looseEquals(fieldValue, filterValue);
    case 'contains':
      return String(fieldValue ?? '').toLowerCase().includes(String(filterValue ?? '').toLowerCase());
    case 'gt':
      return numericCompare(fieldValue, filterValue) > 0;
    case 'lt':
      return numericCompare(fieldValue, filterValue) < 0;
    // Inclusive bounds — the date-window ops (numericCompare already falls
    // back to string comparison, which is chronological for ISO dates).
    case 'gte':
      return numericCompare(fieldValue, filterValue) >= 0;
    case 'lte':
      return numericCompare(fieldValue, filterValue) <= 0;
    case 'in':
      return inList(fieldValue, filterValue);
    case 'phone_eq':
      return phoneDigitsMatch(fieldValue, filterValue);
    default:
      return false;
  }
}

/**
 * llm_chat endpoint resolution (docs §4), in order:
 *   1. the node's own data.endpoint  — allow-listed exactly as before (Desktop base / FormLogic API);
 *   2. a running OAIY local AI service (paired Desktop's GET /api/services —
 *      OpenAI-compatible, loopback-only endpoints);
 *   3. the app's configured AI base URL (appContext.aiBaseUrl), '<base>/chat/completions'.
 * No candidate → node_failed with a message naming all three options.
 */
async function resolveLlmChatEndpoint(ctx: FlowNodeContext): Promise<string> {
  const { node, deps } = ctx;
  const data = nodeData(node);

  if (typeof data.endpoint === 'string' && data.endpoint.trim() !== '') {
    if (!isAllowedFlowUrl(data.endpoint)) {
      throw new FlowExecError(
        'capability_denied',
        `Node '${node.id}' llm_chat endpoint is not allow-listed (Desktop base URL or the FormLogic API only)`,
        node.id
      );
    }
    await confirmLocalEndpoint(ctx, data.endpoint);
    return data.endpoint;
  }

  if (deps.resolveDesktopLlmEndpoint) {
    let resolved: { endpoint: string; service: string } | null;
    try {
      resolved = await deps.resolveDesktopLlmEndpoint();
    } catch {
      resolved = null; // Desktop probe failures fall through to the next option.
    }
    // Desktop-resolved endpoints are trusted ONLY on the local machine.
    if (resolved && isLoopbackUrl(resolved.endpoint)) return resolved.endpoint;
  }

  const aiBase = deps.getAppAiBase?.() ?? null;
  if (typeof aiBase === 'string' && aiBase.trim() !== '') {
    const endpoint = `${aiBase.replace(/\/+$/, '')}/chat/completions`;
    if (isAllowedFlowUrl(endpoint) || isLoopbackUrl(endpoint)) {
      await confirmLocalEndpoint(ctx, endpoint);
      return endpoint;
    }
  }

  throw new FlowExecError(
    'node_failed',
    `Node '${node.id}' llm_chat has no AI endpoint — set the node's 'endpoint', ` +
      `start a local AI service in OAIY (paired), or configure the app's AI base URL`,
    node.id
  );
}

/** Best-effort: the first model id the OpenAI-compatible service advertises at
 *  `…/v1/models`. Returns null on any failure (a single-model server that
 *  doesn't need the field is unaffected; Ollama, which requires it, gets one). */
async function discoverDefaultModel(
  chatEndpoint: string,
  doFetch: typeof fetch,
  signal?: AbortSignal,
  headers?: HeadersInit
): Promise<string | null> {
  try {
    const init: RequestInit = { credentials: 'omit', signal };
    if (headers) init.headers = headers;
    const res = await doFetch(chatEndpoint.replace('/chat/completions', '/models'), init);
    if (!res.ok) return null;
    const payload = (await res.json()) as { data?: Array<{ id?: unknown }> };
    const id = payload?.data?.find((m) => typeof m?.id === 'string')?.id;
    return typeof id === 'string' ? id : null;
  } catch {
    return null;
  }
}

interface NodeProviderSelection {
  id: string;
  /** `provider:<id>` is an explicit Desktop-owned reference. Bare ids retain
   * the legacy browser-provider compatibility path. */
  desktopOnly: boolean;
  /** `local:<id>` is an explicit browser-registry reference (plan §5.6): it resolves
   * ONLY in this browser's AI-services list, never via a paired Desktop. */
  localOnly: boolean;
  /** absent/'default' = the acting user's Settings "Default" AI alias (plan §5.6). */
  isDefault: boolean;
}

function nodeProviderSelection(ctx: FlowNodeContext): NodeProviderSelection {
  const raw = nodeData(ctx.node).provider;
  if (typeof raw !== 'string' || raw.trim() === '') {
    return { id: '', desktopOnly: false, localOnly: false, isDefault: true };
  }
  const resolved = interpolateTemplate(raw, scopeToContext(ctx.scope)).trim();
  if (resolved === '' || resolved === 'default') {
    return { id: '', desktopOnly: false, localOnly: false, isDefault: true };
  }
  const desktopOnly = resolved.indexOf('provider:') === 0;
  if (desktopOnly) return { id: resolved.slice(9), desktopOnly: true, localOnly: false, isDefault: false };
  const localOnly = resolved.indexOf('local:') === 0;
  if (localOnly) return { id: resolved.slice(6), desktopOnly: false, localOnly: true, isDefault: false };
  return { id: resolved, desktopOnly: false, localOnly: false, isDefault: false };
}

function nodeProviderId(ctx: FlowNodeContext): string {
  return nodeProviderSelection(ctx).id;
}

async function resolveNodeAiProvider(
  ctx: FlowNodeContext,
  capability: AiCapability,
  providerId = nodeProviderId(ctx)
): Promise<ResolvedAiProvider | null> {
  if (providerId === '' || !ctx.deps.resolveAiProvider) return null;
  const provider = await ctx.deps.resolveAiProvider(capability, providerId);
  if (!provider) {
    throw new FlowExecError(
      'node_failed',
      `Node '${ctx.node.id}' AI service '${providerId}' is not configured in this browser for ${capability} -- open Flows -> AI services and add or enable it (and check its capabilities).`,
      ctx.node.id
    );
  }
  return provider;
}

function providerKeyBlockedHint(provider: ResolvedAiProvider | null): string {
  return provider?.keyBlocked
    ? ' The saved API key was not sent because the provider uses unencrypted HTTP on a non-loopback host.'
    : '';
}

function appendProviderKeyBlockedHint(message: string, provider: ResolvedAiProvider | null): string {
  const hint = providerKeyBlockedHint(provider);
  return hint ? `${message}.${hint}` : message;
}

async function runLlmChat(ctx: FlowNodeContext): Promise<unknown> {
  const { node, deps } = ctx;
  const data = nodeData(node);
  const templateCtx = scopeToContext(ctx.scope);
  const providerSelection = nodeProviderSelection(ctx);
  const providerId = providerSelection.id;
  const messages: Array<{ role: string; content: string }> = [];
  let systemText = '';
  if (typeof data.system === 'string' && data.system !== '') {
    systemText = interpolateTemplate(data.system, templateCtx);
    messages.push({ role: 'system', content: systemText });
  }
  if (Array.isArray(data.messages)) {
    for (const m of data.messages) {
      if (m && typeof m === 'object' && typeof (m as { role?: unknown }).role === 'string' && typeof (m as { content?: unknown }).content === 'string') {
        const msg = m as { role: string; content: string };
        messages.push({ role: msg.role, content: interpolateTemplate(msg.content, templateCtx) });
      }
    }
  }
  let promptText = '';
  if (typeof data.prompt === 'string' && data.prompt !== '') {
    promptText = interpolateTemplate(data.prompt, templateCtx);
    messages.push({ role: 'user', content: promptText });
  }
  if (messages.length === 0) {
    throw new FlowExecError('invalid_flow', `Node '${node.id}' llm_chat has no prompt/messages`, node.id);
  }
  const body: Record<string, unknown> = { messages };
  // Model may be templated ({{...}}) so a config record / upstream node can drive it.
  const modelStr = typeof data.model === 'string' ? interpolateTemplate(data.model, templateCtx).trim() : '';
  if (modelStr) body.model = modelStr;
  if (typeof data.temperature === 'number') body.temperature = data.temperature;
  // Match the Rust runner's as_u64: only a non-negative integer is forwarded;
  // a float/negative is dropped (server default) rather than silently diverging.
  if (typeof data.maxTokens === 'number' && Number.isInteger(data.maxTokens) && data.maxTokens >= 0) {
    body.max_tokens = data.maxTokens;
  }
  // Pass-through extra request params (e.g. Qwen3's
  // chat_template_kwargs:{enable_thinking:false} to skip the reasoning block).
  if (data.extraBody && typeof data.extraBody === 'object') {
    Object.assign(body, data.extraBody as Record<string, unknown>);
  }

  // Plan §5.6 "Default (from Settings)" alias: an absent/'default' provider resolves
  // through the acting user's AI settings (Site AI / Desktop tunnel / browser-local
  // custom service) via the injected runner. An explicit endpoint override keeps the
  // legacy path (explicit config wins), and a runtime without the settings surface (no
  // dep) keeps the legacy chain. Typed failures propagate — NEVER a silent source hop.
  const hasEndpointOverride = typeof data.endpoint === 'string' && data.endpoint.trim() !== '';
  if (providerSelection.isDefault && !hasEndpointOverride && deps.runDefaultAiChat) {
    let outcome: DefaultLlmOutcome;
    try {
      outcome = await deps.runDefaultAiChat(messages, ctx.signal);
    } catch (err) {
      if (ctx.signal?.aborted) throw err;
      throw new FlowExecError(
        'node_failed',
        `Node '${node.id}' llm_chat default AI failed: ${err instanceof Error ? err.message : String(err)}`,
        node.id
      );
    }
    if (!outcome.ok) {
      throw new FlowExecError(
        'node_failed',
        `Node '${node.id}' llm_chat default AI failed (${outcome.error.code}): ${outcome.error.message}`,
        node.id
      );
    }
    return {
      content: outcome.data.content,
      raw: {
        source: outcome.data.source,
        ...(outcome.data.usage !== undefined ? { usage: outcome.data.usage } : {}),
        ...(outcome.data.threadId ? { threadId: outcome.data.threadId } : {}),
      },
    };
  }

  // A named provider first routes through paired Desktop. This is the safe
  // website -> Desktop -> provider path: the browser never receives or
  // forwards the provider credential. `null` means Desktop has no such
  // provider. Bare provider ids preserve the existing browser-provider/local
  // compatibility path; an explicit `provider:<id>` reference fails closed so
  // a saved Desktop choice can never silently switch models or expose a key.
  // `local:<id>` skips this Desktop leg entirely (browser-registry only, §5.6).
  if (providerId && !providerSelection.localOnly && deps.invokeDesktopAiChat) {
    let matchedDesktop = false;
    let desktopFailure: FlowExecError | null = null;
    for (let attempt = 0; attempt < 2; attempt++) {
      if (attempt > 0) await new Promise((r) => setTimeout(r, 750));
      let payload: Record<string, unknown> | null;
      try {
        payload = await deps.invokeDesktopAiChat(providerId, body, ctx.signal);
      } catch (err) {
        if (ctx.signal?.aborted) throw err;
        matchedDesktop = true;
        desktopFailure = new FlowExecError(
          'node_failed',
          `Node '${node.id}' Desktop AI provider '${providerId}' failed: ${err instanceof Error ? err.message : String(err)}`,
          node.id
        );
        // Sent and not answered in time: the first request may be answered yet, so there is no second.
        if (err instanceof DesktopAiUnansweredError) break;
        continue;
      }
      if (payload === null) {
        if (!matchedDesktop) break;
        desktopFailure = new FlowExecError('node_failed', `Node '${node.id}' Desktop AI provider '${providerId}' became unavailable`, node.id);
        continue;
      }
      matchedDesktop = true;
      const content = extractByPath(payload, 'choices.0.message.content');
      const text = typeof content === 'string' ? content : null;
      if (attempt === 0 && (text === null || text.trim() === '')) continue;
      return { content: text, raw: payload };
    }
    if (matchedDesktop) {
      throw desktopFailure ?? new FlowExecError('node_failed', `Node '${node.id}' Desktop AI provider '${providerId}' failed`, node.id);
    }
  }

  if (providerSelection.desktopOnly) {
    throw new FlowExecError(
      'node_failed',
      `Node '${node.id}' Desktop AI provider '${providerId}' is not available on the paired Desktop`,
      node.id
    );
  }

  const provider = await resolveNodeAiProvider(ctx, 'chat', providerId);
  const endpoint = provider?.url ?? await resolveLlmChatEndpoint(ctx);
  const doFetch = deps.fetchFn ?? fetch;
  if (!modelStr) {
    if (provider?.model) {
      body.model = provider.model;
    } else {
      // Ollama (and other strict OpenAI-compatible servers) reject a model-less
      // request. If the flow didn't pin a model, use the first the service
      // advertises so model-less flows work out of the box.
      const fallback = await discoverDefaultModel(endpoint, doFetch, ctx.signal, provider?.headers);
      if (fallback) body.model = fallback;
    }
  }

  const requestBody = provider?.requestTemplate
    ? renderRequestTemplate(provider.requestTemplate, {
        model: body.model,
        prompt: promptText,
        system: systemText,
        messages,
        temperature: data.temperature,
        maxTokens: data.maxTokens,
        input: promptText,
        apiKey: provider.apiKey,
      })
    : body;

  // One bounded retry (seen live on the desktop runner: a concurrent LLM
  // request got an EMPTY completion). Transport errors, non-2xx and empty
  // replies each get exactly one more attempt; a still-empty SECOND
  // completion returns normally so flow-level fallback text applies.
  // Mirrors the Rust runner (flows/runner.rs run_llm_chat).
  //
  // The second attempt can be a second billed chat, and that is not narrowed here because it
  // cannot be. A browser's fetch rejects with the same bare TypeError whether the connection was
  // refused or was lost with the provider already answering (the Fetch standard hides which), so
  // "never sent" cannot be told from "sent and lost". And the retry this exists for, an empty
  // completion, is of a chat that did run. The Desktop leg above can tell (DesktopAiUnansweredError).
  let failure: FlowExecError | null = null;
  for (let attempt = 0; attempt < 2; attempt++) {
    if (attempt > 0) await new Promise((r) => setTimeout(r, 750));
    let res: Response;
    try {
      res = await doFetch(endpoint, {
        method: 'POST',
        headers: provider?.headers ?? { 'Content-Type': 'application/json' },
        body: JSON.stringify(requestBody),
        // An endpoint a flow names may be on this origin: it gets no session (see http_request).
        credentials: 'omit',
        signal: ctx.signal,
      });
    } catch (err) {
      if (ctx.signal?.aborted) throw err; // deliberate cancel — never retry
      failure = new FlowExecError(
        'node_failed',
        `Node '${node.id}' llm_chat endpoint unreachable: ${err instanceof Error ? err.message : String(err)}`,
        node.id
      );
      continue;
    }
    if (!res.ok) {
      failure = new FlowExecError('node_failed', appendProviderKeyBlockedHint(`Node '${node.id}' llm_chat responded ${res.status}`, provider), node.id);
      continue;
    }
    let payload: unknown;
    try {
      payload = await res.json();
    } catch {
      failure = new FlowExecError('node_failed', `Node '${node.id}' llm_chat returned a non-JSON body`, node.id);
      continue;
    }
    const content = extractByPath(payload, provider?.responsePath ?? 'choices.0.message.content');
    const text = typeof content === 'string' ? content : null;
    if (attempt === 0 && (text === null || text.trim() === '')) {
      continue; // empty completion — retry once
    }
    return { content: text, raw: payload };
  }
  throw failure ?? new FlowExecError('node_failed', `Node '${node.id}' llm_chat failed`, node.id);
}

async function runHttpRequest(ctx: FlowNodeContext): Promise<unknown> {
  const { node, deps } = ctx;
  const data = nodeData(node);
  const rawUrl = requireString(node, data, ['url']);
  const interpolatedUrl = interpolateTemplate(rawUrl, scopeToContext(ctx.scope));
  // `data.service`, if set, is a STATIC, author-chosen service id — read directly off the
  // node's data, NEVER templated/selector-resolved. It pins WHICH desktop service is hit; the
  // (templatable) `url` becomes a PATH appended to that service's resolved loopback base
  // instead of being used as an absolute URL. This is what keeps the feature safe when
  // trigger/event data flows into `url`: an attacker who controls the trigger can influence
  // the PATH but never the host, because `service` is fixed at flow-authoring time. The
  // allow-list check below is skipped entirely in this branch — the service resolution IS the
  // trust boundary now, not the URL allow-list.
  let url: string;
  if (typeof data.service === 'string' && data.service.trim() !== '') {
    let base: string | null = null;
    if (deps.resolveDesktopServiceBase) {
      try {
        base = await deps.resolveDesktopServiceBase(data.service);
      } catch {
        base = null;
      }
    }
    if (!base || !isLoopbackUrl(base)) {
      // bundled=true: unlike stt_transcribe/tts_speak, http_request has no 'endpoint' property
      // to fall back to — the only fix is to start the named service (or fix `service`).
      throw desktopServiceUnavailable(node, data.service, true);
    }
    url = `${base.replace(/\/+$/, '')}/${interpolatedUrl.replace(/^\/+/, '')}`;
  } else {
    url = interpolatedUrl;
    if (!isAllowedFlowUrl(url)) {
      throw new FlowExecError(
        'capability_denied',
        `Node '${node.id}' http_request URL is not allow-listed (Desktop base URL or the FormLogic API only)`,
        node.id
      );
    }
    await confirmLocalEndpoint(ctx, url);
  }
  const method = typeof data.method === 'string' && data.method !== '' ? data.method.toUpperCase() : 'GET';
  const headers: Record<string, string> = { 'Content-Type': 'application/json' };
  if (data.headers && typeof data.headers === 'object' && !Array.isArray(data.headers)) {
    for (const [k, v] of Object.entries(data.headers as Record<string, unknown>)) {
      if (typeof v === 'string') headers[k] = v;
    }
  }
  const resolvedBody = data.body !== undefined ? resolveDeep(data.body, ctx.scope) : undefined;
  const doFetch = deps.fetchFn ?? fetch;
  // Send the session cookie to the same-origin FormLogic API whether the author
  // wrote the RELATIVE form (/api/...) or the ABSOLUTE same-origin form
  // (https://host/api/...) — both are allow-listed, but only the relative form
  // starts with '/', so the absolute form previously ran unauthenticated (401).
  // The desktop loopback base URL is a different origin and keeps 'omit'.
  //
  // CREDENTIALS POLICY. This flow was written by the app's owner but runs in the
  // MEMBER's browser, with the member's cookies. Sending those cookies to any
  // same-origin API path let an owner exfiltrate a member's own account — one
  // `http_request GET /api/auth/me/export` fed into a record write — so the
  // session travels only into the executing app's own runtime namespace
  // (/api/app/<this app>/…), which is data and actions the member already has in
  // that app. Everything else on this origin is called anonymously; workspace
  // flows (no app) never send credentials. The path judged is the one fetch will
  // request (sameOriginPath), and an encoded slash, which a server may decode into
  // a path of its own, is not this app's runtime.
  const apiPath = sameOriginPath(url) ?? '';
  const appRuntime = deps.appSlug ? `/api/app/${encodeURIComponent(deps.appSlug)}` : null;
  const ownRuntime =
    appRuntime !== null &&
    !/%2f|%5c/i.test(apiPath) &&
    (apiPath === appRuntime || apiPath.startsWith(`${appRuntime}/`));
  let res: Response;
  try {
    res = await doFetch(url, {
      method,
      headers,
      body: resolvedBody !== undefined && method !== 'GET' && method !== 'HEAD' ? JSON.stringify(resolvedBody) : undefined,
      credentials: ownRuntime ? 'include' : 'omit',
      redirect: ownRuntime ? 'error' : 'follow',
      signal: ctx.signal,
    });
  } catch (err) {
    throw new FlowExecError(
      'node_failed',
      `Node '${node.id}' http_request failed: ${err instanceof Error ? err.message : String(err)}`,
      node.id
    );
  }
  let parsed: unknown;
  const text = await res.text().catch(() => '');
  try {
    parsed = text === '' ? null : JSON.parse(text);
  } catch {
    parsed = text;
  }
  return { status: res.status, ok: res.ok, body: parsed };
}

// ── Desktop-service-backed nodes (docs §4) ─────────────────────────────────────────────────
// browser_action / image_gen drive LOCAL OAIY services over loopback HTTP. Speech
// nodes use configured OpenAI-compatible endpoints; their optional Desktop service id only
// resolves a base URL. The browser path is best-effort: resolve the service base (node
// data.endpoint override, else the paired Desktop's GET /api/services), then a short loopback
// fetch. On ANY transport failure (Desktop absent / unpaired / service not running / CORS /
// connection refused) the node fails with an ACTIONABLE message — never "coming soon". The
// desktop Rust runner (flows/runner.rs) mirrors these semantics exactly.

/** The actionable failure raised when a desktop service can't be reached (never "coming soon"). */
function desktopServiceUnavailable(node: WorkflowGraphNode, service: string, bundled: boolean): FlowExecError {
  const msg = bundled
    ? `This step runs on OAIY. Install and start the ${service} service in OAIY → Services, then run the flow there.`
    : `This step needs a ${service} service. Set the step's 'endpoint' to a running ${service} endpoint (or start one in OAIY → Services), then run the flow there.`;
  return new FlowExecError('node_failed', `Node '${node.id}': ${msg}`, node.id);
}

/**
 * Resolve a desktop service's loopback BASE url for browser_action / image_gen:
 *   1. the node's own data.endpoint (allow-listed to Desktop base / FormLogic API / loopback);
 *   2. the paired OAIY's running service by id (deps.resolveDesktopServiceBase).
 * No candidate → the actionable node_failed above (bundled service).
 */
async function resolveServiceBase(
  ctx: FlowNodeContext,
  serviceId: string,
  humanName: string
): Promise<string> {
  const { node, deps } = ctx;
  const data = nodeData(node);
  if (typeof data.endpoint === 'string' && data.endpoint.trim() !== '') {
    const base = data.endpoint.replace(/\/+$/, '');
    if (!isAllowedFlowUrl(base) && !isLoopbackUrl(base)) {
      throw new FlowExecError(
        'capability_denied',
        `Node '${node.id}' endpoint is not allow-listed (a local loopback service, the Desktop base URL or the FormLogic API only)`,
        node.id
      );
    }
    await confirmLocalEndpoint(ctx, base);
    return base;
  }
  if (deps.resolveDesktopServiceBase) {
    let base: string | null;
    try {
      base = await deps.resolveDesktopServiceBase(serviceId);
    } catch {
      base = null;
    }
    if (base && isLoopbackUrl(base)) return base.replace(/\/+$/, '');
  }
  throw desktopServiceUnavailable(node, humanName, true);
}

/** POST/GET a desktop service and parse JSON. Transport failure → the actionable message. */
async function serviceFetchJson(
  ctx: FlowNodeContext,
  url: string,
  init: RequestInit,
  humanName: string,
  bundled: boolean
): Promise<Record<string, unknown>> {
  const { node, deps } = ctx;
  const doFetch = deps.fetchFn ?? fetch;
  let res: Response;
  try {
    // An endpoint a flow names may be on this origin: it gets no session (see http_request).
    res = await doFetch(url, { ...init, credentials: 'omit', signal: ctx.signal });
  } catch {
    // Unreachable / CORS / connection refused — the service isn't running here.
    throw desktopServiceUnavailable(node, humanName, bundled);
  }
  if (!res.ok) {
    throw new FlowExecError('node_failed', `Node '${node.id}': ${humanName} service responded ${res.status}`, node.id);
  }
  try {
    const body = (await res.json()) as unknown;
    return body && typeof body === 'object' ? (body as Record<string, unknown>) : {};
  } catch {
    throw new FlowExecError('node_failed', `Node '${node.id}': ${humanName} service returned a non-JSON body`, node.id);
  }
}

async function providerFetchJson(
  ctx: FlowNodeContext,
  provider: ResolvedAiProvider,
  init: RequestInit,
  humanName: string
): Promise<Record<string, unknown>> {
  const doFetch = ctx.deps.fetchFn ?? fetch;
  let res: Response;
  try {
    res = await doFetch(provider.url, { ...init, credentials: 'omit', signal: ctx.signal });
  } catch (err) {
    throw new FlowExecError(
      'node_failed',
      `Node '${ctx.node.id}': ${humanName} provider '${provider.name}' unreachable: ${err instanceof Error ? err.message : String(err)}`,
      ctx.node.id
    );
  }
  if (!res.ok) {
    throw new FlowExecError(
      'node_failed',
      appendProviderKeyBlockedHint(`Node '${ctx.node.id}': ${humanName} provider '${provider.name}' responded ${res.status}`, provider),
      ctx.node.id
    );
  }
  try {
    const body = (await res.json()) as unknown;
    return body && typeof body === 'object' ? (body as Record<string, unknown>) : {};
  } catch {
    throw new FlowExecError('node_failed', `Node '${ctx.node.id}': ${humanName} provider '${provider.name}' returned a non-JSON body`, ctx.node.id);
  }
}

const JSON_HEADERS = { 'Content-Type': 'application/json' } as const;

/** Encode raw audio bytes to a base64 string (chunked so a large buffer can't blow the stack). */
function arrayBufferToBase64(buffer: ArrayBuffer): string {
  const bytes = new Uint8Array(buffer);
  let binary = '';
  const chunk = 0x8000;
  for (let i = 0; i < bytes.length; i += chunk) {
    binary += String.fromCharCode(...bytes.subarray(i, i + chunk));
  }
  return typeof btoa === 'function'
    ? btoa(binary)
    : // Node/test fallback.
      (globalThis as { Buffer?: { from(s: string, e: string): { toString(e: string): string } } }).Buffer!.from(
        binary,
        'binary'
      ).toString('base64');
}

/** The playwright-browser service id + human name (docs §4). */
const BROWSER_SERVICE = { id: 'playwright-browser', name: 'Playwright Browser' } as const;

/**
 * browser_action — drive the local Playwright Browser service (default port 17880). One node
 * runs a full step: (re)use a session, optionally navigate + wait, then perform the action.
 * Output: { sessionId, status?, url?, title?, text?, html?, dataUrl?, result? }.
 */
async function runBrowserAction(ctx: FlowNodeContext): Promise<unknown> {
  const { node, scope } = ctx;
  const data = nodeData(node);
  const base = await resolveServiceBase(ctx, BROWSER_SERVICE.id, BROWSER_SERVICE.name);
  const action = typeof data.action === 'string' && data.action !== '' ? data.action : 'goto';
  const templateCtx = scopeToContext(scope);

  // 1. Session — reuse a threaded sessionId, else create one.
  const sessionRef = resolveSelector(data.sessionId, scope);
  let sessionId = typeof sessionRef === 'string' && sessionRef !== '' ? sessionRef : '';
  let createdSession = false;
  if (sessionId === '') {
    const config = data.config && typeof data.config === 'object' && !Array.isArray(data.config) ? data.config : {};
    const created = await serviceFetchJson(
      ctx,
      `${base}/session`,
      { method: 'POST', headers: JSON_HEADERS, body: JSON.stringify({ config }) },
      BROWSER_SERVICE.name,
      true
    );
    sessionId = typeof created.sessionId === 'string' ? created.sessionId : '';
    if (sessionId === '') throw new FlowExecError('node_failed', `Node '${node.id}': browser session was not created`, node.id);
    createdSession = true;
  }
  const out: Record<string, unknown> = { sessionId };
  const sPath = `${base}/session/${encodeURIComponent(sessionId)}`;

  // 2. Navigate (when a url is provided).
  const url = typeof data.url === 'string' && data.url !== '' ? interpolateTemplate(data.url, templateCtx) : '';
  if (url !== '') {
    const nav: Record<string, unknown> = { url };
    if (typeof data.waitUntil === 'string' && data.waitUntil !== '') nav.waitUntil = data.waitUntil;
    const r = await serviceFetchJson(ctx, `${sPath}/goto`, { method: 'POST', headers: JSON_HEADERS, body: JSON.stringify(nav) }, BROWSER_SERVICE.name, true);
    out.url = r.url;
    out.title = r.title;
    out.status = r.status;
  }

  // 3. Wait for a selector (when provided).
  if (typeof data.waitFor === 'string' && data.waitFor !== '') {
    const wait: Record<string, unknown> = { selector: data.waitFor };
    if (typeof data.waitTimeoutMs === 'number') wait.timeoutMs = data.waitTimeoutMs;
    await serviceFetchJson(ctx, `${sPath}/wait`, { method: 'POST', headers: JSON_HEADERS, body: JSON.stringify(wait) }, BROWSER_SERVICE.name, true);
  }

  // 4. Perform the action.
  const selector = typeof data.selector === 'string' && data.selector !== '' ? data.selector : '';
  switch (action) {
    case 'goto':
      if (url === '') throw new FlowExecError('invalid_flow', `Node '${node.id}' browser_action 'goto' needs a url`, node.id);
      break;
    case 'click': {
      if (selector === '') throw new FlowExecError('invalid_flow', `Node '${node.id}' browser_action 'click' needs a selector`, node.id);
      await serviceFetchJson(ctx, `${sPath}/action`, { method: 'POST', headers: JSON_HEADERS, body: JSON.stringify({ action: 'click', selector }) }, BROWSER_SERVICE.name, true);
      break;
    }
    case 'type': {
      if (selector === '') throw new FlowExecError('invalid_flow', `Node '${node.id}' browser_action 'type' needs a selector`, node.id);
      const text = typeof data.text === 'string' ? interpolateTemplate(data.text, templateCtx) : '';
      await serviceFetchJson(ctx, `${sPath}/action`, { method: 'POST', headers: JSON_HEADERS, body: JSON.stringify({ action: 'type', selector, text }) }, BROWSER_SERVICE.name, true);
      break;
    }
    case 'extract_text': {
      const script = selector !== ''
        ? `(document.querySelector(${JSON.stringify(selector)})||{}).innerText||''`
        : `document.body?document.body.innerText:''`;
      const r = await serviceFetchJson(ctx, `${sPath}/evaluate`, { method: 'POST', headers: JSON_HEADERS, body: JSON.stringify({ script }) }, BROWSER_SERVICE.name, true);
      out.text = r.result;
      break;
    }
    case 'extract_html': {
      const r = await serviceFetchJson(ctx, `${sPath}/html`, { method: 'GET' }, BROWSER_SERVICE.name, true);
      out.html = r.html;
      break;
    }
    case 'screenshot': {
      const r = await serviceFetchJson(ctx, `${sPath}/screenshot`, { method: 'POST', headers: JSON_HEADERS, body: JSON.stringify({ fullPage: !!data.fullPage }) }, BROWSER_SERVICE.name, true);
      out.dataUrl = r.dataUrl;
      break;
    }
    case 'evaluate': {
      const script = requireString(node, data, ['script']);
      const r = await serviceFetchJson(ctx, `${sPath}/evaluate`, { method: 'POST', headers: JSON_HEADERS, body: JSON.stringify({ script }) }, BROWSER_SERVICE.name, true);
      out.result = r.result;
      break;
    }
    default:
      throw new FlowExecError('invalid_flow', `Node '${node.id}' browser_action has an unknown action '${action}'`, node.id);
  }

  // 5. Close the session only when we created it AND the author asked (else keep it for
  //    threading via $nodes.<id>.sessionId into a later browser_action).
  if (createdSession && data.closeSession) {
    const doFetch = ctx.deps.fetchFn ?? fetch;
    await doFetch(`${sPath}`, { method: 'DELETE', credentials: 'omit', signal: ctx.signal }).catch(() => undefined);
  }
  return out;
}

/**
 * image_gen — a picture from a prompt. Where it comes from, in order:
 *   1. the node's own `endpoint`: the full POST address of a loopback service (its own
 *      /generate → {imageUrl}, or OpenAI-compatible /v1/images/generations);
 *   2. the node's own `service`: a picture service the person added to OAIY, by its id
 *      (POST <base>/generate);
 *   3. otherwise OAIY's own engine: the picture model switched on in OAIY (Engines), or the
 *      one `model` names. No model and no service is named here: OAIY says what it has.
 * Output: { imageUrl | dataUrl }.
 */
async function runImageGen(ctx: FlowNodeContext): Promise<unknown> {
  const { node, scope, deps } = ctx;
  const data = nodeData(node);
  const ownEndpoint = typeof data.endpoint === 'string' && data.endpoint.trim() !== '' ? data.endpoint : null;
  const ownService = typeof data.service === 'string' && data.service !== '' ? data.service : null;

  const prompt = interpolateTemplate(requireString(node, data, ['prompt']), scopeToContext(scope));
  // Match the Rust runner's as_i64: a non-integer (e.g. 512.5) is not sent through as a
  // fractional dimension.
  const givenWidth = typeof data.width === 'number' && Number.isInteger(data.width) ? data.width : null;
  const givenHeight = typeof data.height === 'number' && Number.isInteger(data.height) ? data.height : null;
  const model = typeof data.model === 'string' && data.model !== '' ? data.model : null;

  let r: Record<string, unknown>;
  if (ownEndpoint !== null || ownService !== null) {
    let endpoint: string;
    if (ownEndpoint !== null) {
      endpoint = ownEndpoint;
      if (!isAllowedFlowUrl(endpoint) && !isLoopbackUrl(endpoint)) {
        throw new FlowExecError('capability_denied', `Node '${node.id}' image_gen endpoint is not allow-listed (a local loopback service or the FormLogic API only)`, node.id);
      }
      await confirmLocalEndpoint(ctx, endpoint);
    } else {
      endpoint = `${await resolveServiceBase(ctx, ownService as string, ownService as string)}/generate`;
    }
    // A superset body drives both shapes (each ignores the other's fields).
    const width = givenWidth ?? 1024;
    const height = givenHeight ?? 1024;
    const body: Record<string, unknown> = { prompt, width, height, size: `${width}x${height}` };
    if (typeof data.steps === 'number') body.steps = data.steps;
    if (model !== null) body.model = model;
    r = await serviceFetchJson(ctx, endpoint, { method: 'POST', headers: JSON_HEADERS, body: JSON.stringify(body) }, ownService ?? 'picture', ownService !== null);
  } else {
    // OAIY's engine: only what its images route takes. A size is sent when the step gives
    // one; without it the picture model's own size applies.
    const body: Record<string, unknown> = { prompt, n: 1, response_format: 'b64_json' };
    if (givenWidth !== null || givenHeight !== null) body.size = `${givenWidth ?? 1024}x${givenHeight ?? 1024}`;
    if (model !== null) body.model = model;
    let made: Awaited<ReturnType<NonNullable<FlowExecutorDeps['generateDesktopImage']>>> = null;
    if (deps.generateDesktopImage) {
      try {
        made = await deps.generateDesktopImage(body, ctx.signal);
      } catch {
        made = null;
      }
    }
    if (made === null) {
      throw new FlowExecError(
        'node_failed',
        `Node '${node.id}': this step needs a picture model. Connect OAIY and switch a picture model on there (Engines), ` +
          `or set the step's endpoint to an OpenAI-compatible images address.`,
        node.id
      );
    }
    if (!made.ok) {
      throw new FlowExecError(
        'node_failed',
        // Not answered in time is not a refusal: nothing in OAIY needs switching on for it.
        made.unanswered
          ? `Node '${node.id}': OAIY took the request and had no picture in time. It may be making it still: a picture can take minutes on a modest computer.`
          : `Node '${node.id}': OAIY could not make the picture: ${made.message} (Is a picture model switched on in OAIY, under Engines?)`,
        node.id
      );
    }
    r = made.data;
  }
  // A service's own shape.
  if (typeof r.imageUrl === 'string' && r.imageUrl !== '') return { imageUrl: r.imageUrl };
  // OpenAI-compatible images shape.
  const first = Array.isArray(r.data) ? (r.data[0] as Record<string, unknown> | undefined) : undefined;
  if (first && typeof first.url === 'string' && first.url !== '') return { imageUrl: first.url };
  if (first && typeof first.b64_json === 'string' && first.b64_json !== '') return { dataUrl: `data:image/png;base64,${first.b64_json}` };
  if (typeof r.url === 'string' && r.url !== '') return { imageUrl: r.url };
  throw new FlowExecError('node_failed', `Node '${node.id}': image_gen response had no image (expected imageUrl or data[].url / data[].b64_json)`, node.id);
}

/** The bundled Desktop speech service (Parakeet STT + pocket-tts TTS) — stt/tts's fallback default. */
const SPEECH_SERVICE = 'aokie-voice';
/** The dedicated split STT service — preferred over aokie-voice when RUNNING. */
const SPEECH_STT_SERVICE = 'aokie-stt';
/** The dedicated split TTS service — preferred over aokie-voice when RUNNING. */
const SPEECH_TTS_SERVICE = 'aokie-tts';

/**
 * Resolve an OpenAI-compatible endpoint for stt/tts: the node's own data.endpoint
 * (allow-listed), a data.service resolved on the paired Desktop + defaultPath, else the
 * default speech service — the RUNNING dedicated split service (preferredService:
 * aokie-stt / aokie-tts; resolveDesktopServiceBase only resolves RUNNING services, so a
 * stopped split service never shadows the combined one) ahead of the bundled 'aokie-voice'
 * — the same default-service pattern as browser_action/image_gen, mirrored in the desktop
 * runner (flows/runner.rs). An explicitly named service that fails to resolve still errors
 * (no silent substitution). No candidate → the actionable node_failed (unbundled service).
 */
async function resolveConfiguredEndpoint(ctx: FlowNodeContext, defaultPath: string, humanName: string, preferredService: string): Promise<string> {
  const { node, deps } = ctx;
  const data = nodeData(node);
  if (typeof data.endpoint === 'string' && data.endpoint.trim() !== '') {
    const endpoint = data.endpoint;
    if (!isAllowedFlowUrl(endpoint) && !isLoopbackUrl(endpoint)) {
      throw new FlowExecError('capability_denied', `Node '${node.id}' endpoint is not allow-listed (a local loopback service or the FormLogic API only)`, node.id);
    }
    await confirmLocalEndpoint(ctx, endpoint);
    return endpoint;
  }
  const explicitService = typeof data.service === 'string' && data.service !== '' ? data.service : null;
  if (deps.resolveDesktopServiceBase) {
    const candidates = explicitService ? [explicitService] : [preferredService, SPEECH_SERVICE];
    for (const serviceId of candidates) {
      let base: string | null;
      try {
        base = await deps.resolveDesktopServiceBase(serviceId);
      } catch {
        base = null;
      }
      if (base && isLoopbackUrl(base)) return `${base.replace(/\/+$/, '')}${defaultPath}`;
    }
  }
  throw desktopServiceUnavailable(node, humanName, false);
}

/**
 * stt_transcribe — speech → text via a configured OpenAI-compatible transcription endpoint
 * (POST /v1/audio/transcriptions). `audio` is a selector to a data URL / URL / base64 string,
 * sent as JSON { model?, audio, file }. Output: { text }.
 */
async function runSttTranscribe(ctx: FlowNodeContext): Promise<unknown> {
  const { node, scope } = ctx;
  const data = nodeData(node);
  const provider = await resolveNodeAiProvider(ctx, 'transcription');
  const endpoint = provider?.url ?? await resolveConfiguredEndpoint(ctx, '/v1/audio/transcriptions', 'speech-to-text', SPEECH_STT_SERVICE);
  const audioRef = resolveSelector(data.audio, scope);
  const audio = typeof audioRef === 'string' ? audioRef : '';
  if (audio === '') throw new FlowExecError('invalid_flow', `Node '${node.id}' stt_transcribe needs 'audio' (a data URL / URL / base64)`, node.id);
  const body: Record<string, unknown> = { audio, file: audio };
  if (typeof data.model === 'string' && data.model !== '') body.model = data.model;
  else if (provider?.model) body.model = provider.model;
  const r = provider
    ? await providerFetchJson(ctx, provider, { method: 'POST', headers: provider.headers, body: JSON.stringify(body) }, 'speech-to-text')
    : await serviceFetchJson(ctx, endpoint, { method: 'POST', headers: JSON_HEADERS, body: JSON.stringify(body) }, 'speech-to-text', false);
  const text = typeof r.text === 'string' ? r.text : typeof r.result === 'string' ? r.result : '';
  return { text };
}

/**
 * tts_speak — text → speech via a configured OpenAI-compatible endpoint (POST /v1/audio/speech,
 * body { model, voice, input }). Audio bytes → a data URL; a JSON {audioUrl|b64_json} response is
 * also accepted. Output: { audioUrl | dataUrl }.
 */
async function runTtsSpeak(ctx: FlowNodeContext): Promise<unknown> {
  const { node, scope } = ctx;
  const data = nodeData(node);
  const provider = await resolveNodeAiProvider(ctx, 'speech');
  const endpoint = provider?.url ?? await resolveConfiguredEndpoint(ctx, '/v1/audio/speech', 'text-to-speech', SPEECH_TTS_SERVICE);
  const input = interpolateTemplate(requireString(node, data, ['text', 'input']), scopeToContext(scope));
  const body: Record<string, unknown> = { input };
  if (typeof data.model === 'string' && data.model !== '') body.model = data.model;
  else if (provider?.model) body.model = provider.model;
  if (typeof data.voice === 'string' && data.voice !== '') body.voice = data.voice;

  const doFetch = ctx.deps.fetchFn ?? fetch;
  let res: Response;
  try {
    res = await doFetch(endpoint, { method: 'POST', headers: provider?.headers ?? JSON_HEADERS, body: JSON.stringify(body), credentials: 'omit', signal: ctx.signal });
  } catch {
    if (provider) throw new FlowExecError('node_failed', `Node '${node.id}': text-to-speech provider '${provider.name}' unreachable`, node.id);
    throw desktopServiceUnavailable(node, 'text-to-speech', false);
  }
  if (!res.ok) {
    const target = provider ? `provider '${provider.name}'` : 'service';
    throw new FlowExecError('node_failed', appendProviderKeyBlockedHint(`Node '${node.id}': text-to-speech ${target} responded ${res.status}`, provider), node.id);
  }

  const contentType = res.headers.get('content-type') ?? '';
  if (contentType.includes('application/json')) {
    const j = (await res.json().catch(() => ({}))) as Record<string, unknown>;
    const url = typeof j.audioUrl === 'string' ? j.audioUrl : typeof j.url === 'string' ? j.url : typeof j.dataUrl === 'string' ? j.dataUrl : '';
    if (url !== '') return url.startsWith('data:') ? { audioUrl: url, dataUrl: url } : { audioUrl: url };
    const b64 = typeof j.b64_json === 'string' ? j.b64_json : typeof j.audio === 'string' ? j.audio : '';
    if (b64 !== '') {
      const dataUrl = `data:audio/mpeg;base64,${b64}`;
      return { audioUrl: dataUrl, dataUrl };
    }
    throw new FlowExecError('node_failed', `Node '${node.id}': text-to-speech response had no audio (expected audio bytes, audioUrl or b64_json)`, node.id);
  }
  const buffer = await res.arrayBuffer();
  const dataUrl = `data:${contentType || 'audio/mpeg'};base64,${arrayBufferToBase64(buffer)}`;
  return { audioUrl: dataUrl, dataUrl };
}

/**
 * flow_call — awaited flow-to-flow composition (extensible-flows plan §8, browser v1).
 * data: `flowId` (the target flow's STABLE id, §8.1 — never a slug), `input?` (object;
 * `$` selectors resolve), `timeoutMs?`, `failureMode?` ('fail-parent' default | 'route').
 * Output: { status: 'succeeded'|'failed', result?, error?, runId? } — downstream refs
 * $nodes.<id>.result / .error / .runId, and the executor routes 'success'/'failure'
 * handles by `status` (edgeIsActive). fail-parent throws child_flow_failed instead of
 * routing, so an unwired failure is loud (§8.3). Resolution, recursion/depth guards and
 * child run reservation live in deps.invokeChildFlow (the dispatcher's FlowInvoker).
 */
/** The pre-§7.6 typed refusal — still every non-Desktop-paired context's answer. */
function serviceActionRefusal(nodeId: string): FlowExecError {
  return new FlowExecError(
    'node_failed',
    `Node '${nodeId}': service_action requires a paired desktop runtime with Service Platform support. This action is not available through the OAIY bridge yet`,
    nodeId,
  );
}

/**
 * `service_action` in the browser (plan §7.6, paired same-machine leg). Node data
 * mirrors the desktop runner exactly (definitionId/definition, actionId/action,
 * connection/provider, resolve-deep'd input, bounded timeoutMs); the invocation —
 * catalog resolution, §6.5 validation, gateway transport — happens host-side, and
 * failures surface as the SAME `code: detail` messages the desktop runner emits.
 */
async function runServiceAction(ctx: FlowNodeContext): Promise<unknown> {
  const { node, deps } = ctx;
  const data = (node.data ?? {}) as Record<string, unknown>;
  const first = (...keys: string[]): string => {
    for (const key of keys) {
      const value = data[key];
      if (typeof value === 'string' && value.trim() !== '') return value.trim();
    }
    return '';
  };
  const definitionId = first('definitionId', 'definition');
  const actionId = first('actionId', 'action');
  const connection = first('connection', 'provider');
  if (definitionId === '' || actionId === '' || connection === '') {
    throw new FlowExecError(
      'invalid_flow',
      `Node '${node.id}': service_action requires definitionId, actionId and connection`,
      node.id,
    );
  }
  if (!deps.invokeServiceAction) {
    throw serviceActionRefusal(node.id);
  }
  const input = data.input !== undefined ? resolveDeep(data.input, ctx.scope) : {};
  const timeoutMs =
    typeof data.timeoutMs === 'number' && Number.isFinite(data.timeoutMs) ? data.timeoutMs : undefined;

  const result = await deps.invokeServiceAction({
    definitionId,
    actionId,
    connection,
    input,
    timeoutMs,
    signal: ctx.signal,
  });
  if (!result.ok) {
    // No reachable paired Desktop = exactly the pre-route behavior, so remote
    // browsers keep their actionable "run this on Desktop" diagnostic.
    if (result.desktopUnreachable) throw serviceActionRefusal(node.id);
    throw new FlowExecError('node_failed', `Node '${node.id}': ${result.code}: ${result.message}`, node.id);
  }
  return result.output;
}

async function runFlowCall(ctx: FlowNodeContext): Promise<unknown> {
  const { node, deps } = ctx;
  const data = (node.data ?? {}) as Record<string, unknown>;
  const targetFlowId = typeof data.flowId === 'string' ? data.flowId.trim() : '';
  if (targetFlowId === '') {
    throw new FlowExecError(
      'invalid_flow',
      `Node '${node.id}': flow_call requires flowId — the target flow's stable id`,
      node.id,
    );
  }
  if (!deps.invokeChildFlow || !ctx.callStack || ctx.callStack.length === 0) {
    throw new FlowExecError(
      'node_failed',
      `Node '${node.id}': flow_call is not available in this context (no app flow invoker)`,
      node.id,
    );
  }
  const failureMode = data.failureMode === 'route' ? 'route' : 'fail-parent';
  const rawInput = data.input !== undefined ? resolveDeep(data.input, ctx.scope) : {};
  const inputs =
    rawInput !== null && typeof rawInput === 'object' && !Array.isArray(rawInput)
      ? (rawInput as Record<string, unknown>)
      : {};
  const timeoutMs =
    typeof data.timeoutMs === 'number' && Number.isFinite(data.timeoutMs) ? data.timeoutMs : undefined;

  let outcome: Awaited<ReturnType<NonNullable<FlowExecutorDeps['invokeChildFlow']>>>;
  try {
    outcome = await deps.invokeChildFlow({
      targetFlowId,
      inputs,
      callNodeId: node.id,
      callStack: ctx.callStack,
      parentRunId: ctx.runId,
      timeoutMs,
      signal: ctx.signal,
    });
  } catch (err) {
    // Invoker refusals (dependency_missing / recursion_detected / root_budget_exceeded)
    // carry their §6.7 code as the message prefix.
    throw new FlowExecError(
      'node_failed',
      `Node '${node.id}': ${err instanceof Error ? err.message : String(err)}`,
      node.id,
    );
  }
  if (outcome.status === 'done') {
    return { status: 'succeeded', result: outcome.result ?? null, runId: outcome.runId };
  }
  const childError = outcome.error ?? {
    code: outcome.status === 'timeout' ? 'timeout' : outcome.status === 'cancelled' ? 'cancelled' : 'node_failed',
    message: `Child flow ${outcome.status}`,
  };
  if (failureMode === 'route') {
    return { status: 'failed', error: childError, runId: outcome.runId };
  }
  throw new FlowExecError(
    'node_failed',
    `Node '${node.id}': child_flow_failed: flow '${targetFlowId}' ${childError.code}: ${childError.message}`,
    node.id,
  );
}

/**
 * Execute one node and return its output value. Throws FlowExecError (typed) or a plain
 * Error (wrapped by the executor into node_failed).
 */
export async function executeNode(ctx: FlowNodeContext): Promise<unknown> {
  const { node, deps } = ctx;
  const data = nodeData(node);

  switch (node.type) {
    case 'input':
      // The flow's resolved inputs enter the graph here.
      return { ...(ctx.scope.inputs as Record<string, unknown> | undefined ?? {}) };

    case 'output':
      // data.value (selector/literal) wins; otherwise pass the upstream value through.
      return data.value !== undefined ? resolveDeep(data.value, ctx.scope) : ctx.scope.upstream;

    case 'condition': {
      // A declared data.timeoutMs (100ms..30s, docs §4) sizes the sandbox's wall-clock
      // watchdog; when absent, evaluateBoolean's own default budget applies, exactly as
      // before. condition keeps its existing throw-on-error/timeout behavior — only the
      // ACTUAL budget used is now configurable.
      const expr = requireString(node, data, ['expr', 'expression', 'condition']);
      const language = requireLogicLanguage(node, data);
      const budgetMs = clampDeclaredTimeoutMs(data);
      return await deps.evaluateBoolean(expr, exprContext(ctx), budgetMs, language);
    }

    case 'template': {
      const template = requireString(node, data, ['template', 'text']);
      return interpolateTemplate(template, scopeToContext(ctx.scope));
    }

    case 'logic_block': {
      // User code ALWAYS runs in the ZIPP sandbox (docs §4). The sandbox receives a JSON
      // copy of {inputs, event, kv, app} (+ nodes/upstream for graph plumbing), each as a
      // global variable. `kv` is a read snapshot of the node's KV scope — writes only
      // happen via storage_set, which is capability-gated. Wall clock is capped at 2s by
      // default (data.timeoutMs overrides within 100ms..30s) so a wedged evaluation can't
      // stall the run budget.
      const expr = requireString(node, data, ['expr', 'code', 'expression']);
      // Before the KV read: an unknown language fails the run with nothing fetched.
      const language = requireLogicLanguage(node, data);
      let kv: Record<string, unknown> = {};
      if (deps.kvList) {
        try {
          kv = await deps.kvList(kvScopeFor(data, ctx));
        } catch {
          kv = {}; // a KV read failure degrades to an empty snapshot, never fails the node
        }
      }
      const frozenCtx = Object.freeze({ ...exprContext(ctx), kv });
      const timeoutMs = clampDeclaredTimeoutMs(data) ?? LOGIC_BLOCK_DEFAULT_TIMEOUT_MS;
      // Thread the SAME timeoutMs into the sandbox, where it sizes the Worker watchdog
      // (previously the sandbox always used its own fixed 1s default regardless of
      // this value, so a script could be silently cut off well before — or run well
      // past — the node's declared deadline). evaluateExpression is now also
      // non-swallowing for the flow path: a timeout/error propagates as a rejection
      // instead of resolving to `null`, so withNodeTimeout's race and a sandbox
      // rejection both surface as a real flow failure, matching condition's behavior.
      return await withNodeTimeout(deps.evaluateExpression(expr, frozenCtx, timeoutMs, language), timeoutMs, node);
    }

    case 'llm_chat':
      return await runLlmChat(ctx);

    // Generic ServiceDefinition action (extensible-flows plan §7). The ServiceActionHost
    // lives on OAIY; a browser context with a paired SAME-MACHINE Desktop
    // invokes it through the dispatcher-wired §7.6 route (deps.invokeServiceAction).
    // Everything else keeps the typed, actionable refusal (§15.5).
    case 'service_action':
      return await runServiceAction(ctx);

    case 'flow_call':
      return await runFlowCall(ctx);

    case 'http_request':
      return await runHttpRequest(ctx);

    case 'formlogic_list_responses': {
      // FROZEN CONTRACT (docs §4): fetch up to `limit` rows, normalize, apply ANDed filters
      // client-side, and return { responses, count, first, found }. Fails loudly on a missing form.
      const formId = resolveFormRef(node, data, ctx);
      const limit = clampListLimit(data.limit);
      // Server-side pushdown (audit AOK-FLOW-001): eq filters with scalar
      // resolved values become answers.<field> query params, so an exact
      // lookup is answered by the database — a match beyond the fetch limit
      // is never silently missed. Every filter still applies client-side
      // below (frozen contract unchanged); pushdown only changes WHICH rows
      // come back. Mirrors pushdown_eq_filters in the Rust runner.
      // Only STRING values push down (review sweep): the client-side filter
      // below uses loose (stringified) equality, but the server's json_extract
      // eq is stricter for non-string stored values, so pushing a number/bool
      // could fetch a narrower set the client filter can't rescue. Every eq
      // lookup in practice (call_id, phone) is a string; number/bool eq stays
      // fully client-side, identically to the Rust runner.
      const answersEq: Record<string, string> = {};
      const answersPhoneEq: Record<string, string> = {};
      const answersGte: Record<string, string> = {};
      const answersLte: Record<string, string> = {};
      for (const f of parseResponseFilters(data.filters)) {
        if (!/^[A-Za-z0-9_]{1,64}$/.test(f.field)) continue;
        const resolved = resolveSelector(f.value, ctx.scope);
        if (typeof resolved !== 'string') continue;
        if (f.op === 'eq') answersEq[f.field] = resolved;
        // phone_eq pushes down too: the server runs the SAME digits-suffix
        // rule (coarse LIKE + exact check), so a customer match beyond the
        // fetch limit is found by the database, not scanned for client-side.
        else if (f.op === 'phone_eq') answersPhoneEq[f.field] = resolved;
        // gte/lte push down as range bounds — the server filters BEFORE the
        // limit, so a date window over a large table can't silently drop
        // in-window rows to the fetch cap (aokie business-lookup).
        else if (f.op === 'gte') answersGte[f.field] = resolved;
        else if (f.op === 'lte') answersLte[f.field] = resolved;
      }
      const query: Record<string, unknown> = { limit };
      if (Object.keys(answersEq).length > 0) query.answersEq = answersEq;
      if (Object.keys(answersPhoneEq).length > 0) query.answersPhoneEq = answersPhoneEq;
      if (Object.keys(answersGte).length > 0) query.answersGte = answersGte;
      if (Object.keys(answersLte).length > 0) query.answersLte = answersLte;
      const raw = await deps.listResponses(formId, query);
      const rows: FlowResponseRow[] = [];
      for (const item of Array.isArray(raw) ? raw : []) {
        const row = normalizeResponseRow(item);
        if (row) rows.push(row);
      }
      const filters = parseResponseFilters(data.filters);
      const matched =
        filters.length === 0
          ? rows
          : rows.filter((row) =>
              filters.every((f) => matchesFilterOp(row.answers[f.field], f.op, resolveSelector(f.value, ctx.scope)))
            );
      const result: FlowListResponsesResult = {
        responses: matched,
        count: matched.length,
        first: matched.length > 0 ? matched[0] : null,
        found: matched.length > 0,
      };
      return result;
    }

    case 'formlogic_submit_response': {
      const formId = resolveFormRef(node, data, ctx);
      const answers = resolveDeep(data.answers, ctx.scope);
      if (!answers || typeof answers !== 'object' || Array.isArray(answers)) {
        throw new FlowExecError('node_failed', `Node '${node.id}' answers did not resolve to an object`, node.id);
      }
      // The record carries this run (absent when the execution has no run log, e.g. a Test Run).
      return ctx.runId
        ? await deps.submitResponse(formId, answers as Record<string, unknown>, { flowRunId: ctx.runId })
        : await deps.submitResponse(formId, answers as Record<string, unknown>);
    }

    case 'formlogic_update_response': {
      const formId = resolveFormRef(node, data, ctx);
      const responseId = resolveSelector(data.responseId, ctx.scope);
      if (typeof responseId !== 'string' || responseId === '') {
        throw new FlowExecError('node_failed', `Node '${node.id}' responseId did not resolve`, node.id);
      }
      const answers = resolveDeep(data.answers, ctx.scope);
      if (!answers || typeof answers !== 'object' || Array.isArray(answers)) {
        throw new FlowExecError('node_failed', `Node '${node.id}' answers did not resolve to an object`, node.id);
      }
      return await deps.updateResponse(formId, responseId, answers as Record<string, unknown>);
    }

    case 'native_app_request': {
      if (!deps.nativeAppRequest) {
        throw new FlowExecError(
          'runner_unavailable',
          `Node '${node.id}' native_app_request is not available in this runtime`,
          node.id
        );
      }
      const scopeAppId =
        ctx.scope.app && typeof ctx.scope.app === 'object' && 'id' in ctx.scope.app && typeof (ctx.scope.app as { id?: unknown }).id === 'string'
          ? (ctx.scope.app as { id: string }).id
          : '';
      const rawAppId =
        typeof data.appId === 'string' && data.appId.trim() !== ''
          ? interpolateTemplate(data.appId, scopeToContext(ctx.scope)).trim()
          : scopeAppId;
      if (!rawAppId) {
        throw new FlowExecError('node_failed', `Node '${node.id}' requires an app to call`, node.id);
      }
      if (scopeAppId && rawAppId !== scopeAppId) {
        throw new FlowExecError('capability_denied', `Node '${node.id}' cannot call a different app from an app-scoped flow`, node.id);
      }
      const rawPath = requireString(node, data, ['path']);
      const path = interpolateTemplate(rawPath, scopeToContext(ctx.scope)).trim();
      const method = typeof data.method === 'string' && data.method.trim() !== '' ? data.method.trim().toUpperCase() : 'GET';
      const resolvedQuery = data.query !== undefined ? resolveDeep(data.query, ctx.scope) : undefined;
      const query =
        resolvedQuery && typeof resolvedQuery === 'object' && !Array.isArray(resolvedQuery)
          ? (resolvedQuery as Record<string, unknown>)
          : undefined;
      const body = data.body !== undefined ? resolveDeep(data.body, ctx.scope) : undefined;
      return await deps.nativeAppRequest({
        appId: rawAppId,
        method,
        path: path.startsWith('/') ? path : `/${path}`,
        query,
        body,
        ...(ctx.runId ? { flowRunId: ctx.runId } : {}),
      });
    }

    case 'native_record_action': {
      if (!deps.nativeRecordAction) {
        throw new FlowExecError(
          'runner_unavailable',
          `Node '${node.id}' native_record_action is not available in this runtime`,
          node.id
        );
      }
      const scopeAppId =
        ctx.scope.app && typeof ctx.scope.app === 'object' && 'id' in ctx.scope.app && typeof (ctx.scope.app as { id?: unknown }).id === 'string'
          ? (ctx.scope.app as { id: string }).id
          : '';
      const rawAppId =
        typeof data.appId === 'string' && data.appId.trim() !== ''
          ? interpolateTemplate(data.appId, scopeToContext(ctx.scope)).trim()
          : scopeAppId;
      if (!rawAppId) {
        throw new FlowExecError('node_failed', `Node '${node.id}' requires a target app`, node.id);
      }
      if (scopeAppId && rawAppId !== scopeAppId) {
        throw new FlowExecError('capability_denied', `Node '${node.id}' cannot access a different app database from an app-scoped flow`, node.id);
      }
      const table = interpolateTemplate(requireString(node, data, ['table']), scopeToContext(ctx.scope)).trim();
      const opRaw = typeof data.operation === 'string' ? data.operation.trim().toLowerCase() : 'list';
      const operation = (['list', 'read', 'create', 'update', 'delete'].includes(opRaw) ? opRaw : 'list') as
        | 'list'
        | 'read'
        | 'create'
        | 'update'
        | 'delete';
      const keyVal = data.key !== undefined && data.key !== '' ? resolveDeep(data.key, ctx.scope) : undefined;
      const key =
        keyVal && typeof keyVal === 'object' && !Array.isArray(keyVal)
          ? (keyVal as Record<string, unknown>)
          : keyVal !== undefined && keyVal !== null && String(keyVal).trim() !== ''
            ? { id: keyVal }
            : undefined;
      const valuesVal = data.values !== undefined ? resolveDeep(data.values, ctx.scope) : undefined;
      const values =
        valuesVal && typeof valuesVal === 'object' && !Array.isArray(valuesVal)
          ? (valuesVal as Record<string, unknown>)
          : undefined;
      const q =
        typeof data.q === 'string' && data.q.trim() !== ''
          ? interpolateTemplate(data.q, scopeToContext(ctx.scope)).trim()
          : undefined;
      const filter = data.filter !== undefined ? resolveDeep(data.filter, ctx.scope) : undefined;
      const limit = typeof data.limit === 'number' && Number.isFinite(data.limit) ? data.limit : undefined;
      return await deps.nativeRecordAction({
        appId: rawAppId,
        table,
        operation,
        key,
        values,
        q,
        filter,
        limit,
        ...(ctx.runId ? { flowRunId: ctx.runId } : {}),
      });
    }

    case 'connector_request': {
      const connectorId = requireString(node, data, ['connectorId', 'connector']);
      const command = requireString(node, data, ['command']);
      requireConnectorCapability(ctx, connectorId, command, node.id);
      const payload = data.payload !== undefined ? resolveDeep(data.payload, ctx.scope) : undefined;
      return await deps.connectorRequest(connectorId, command, payload);
    }

    case 'storage_get': {
      // Flow KV read (docs §9): {scope?, key} → the stored value (undefined when absent).
      if (!deps.kvGet) {
        throw new FlowExecError('runner_unavailable', `Node '${node.id}' storage_get: this runtime has no KV access`, node.id);
      }
      const key = resolveKvKey(node, data, ctx);
      return await deps.kvGet(kvScopeFor(data, ctx), key);
    }

    case 'storage_set': {
      // Flow KV write (docs §9): {scope?, key, value|valueFrom}. Writes are capability-
      // gated: the flow must declare 'formlogic.kv.write' in nodeCapabilities — the same
      // declare-then-grant model as connector/responses capabilities.
      if (!(ctx.capabilities ?? []).includes(KV_WRITE_CAPABILITY)) {
        throw new FlowExecError(
          'capability_denied',
          `Node '${node.id}' storage_set requires the '${KV_WRITE_CAPABILITY}' capability — add it to the flow's nodeCapabilities`,
          node.id
        );
      }
      if (!deps.kvSet) {
        throw new FlowExecError('runner_unavailable', `Node '${node.id}' storage_set: this runtime has no KV access`, node.id);
      }
      const key = resolveKvKey(node, data, ctx);
      const value = typeof data.valueFrom === 'string'
        ? resolveSelector(data.valueFrom, ctx.scope)
        : resolveDeep(data.value, ctx.scope);
      const scope = kvScopeFor(data, ctx);
      await deps.kvSet(scope, key, value ?? null);
      return { stored: true, scope, key };
    }

    case 'aokie_speak': {
      // Sugar for connector_request aokie call.operatorSpeak: {text|textFrom}. Routed
      // through the same requireConnectorCapability gate as connector_request — this is
      // still a connector dispatch under the hood, not a separate capability surface.
      requireConnectorCapability(ctx, 'aokie', 'call.operatorSpeak', node.id);
      let text: unknown;
      if (typeof data.textFrom === 'string') {
        text = resolveSelector(data.textFrom, ctx.scope);
      } else {
        text = interpolateTemplate(requireString(node, data, ['text', 'message']), scopeToContext(ctx.scope));
      }
      if (typeof text !== 'string' || text === '') {
        throw new FlowExecError('node_failed', `Node '${node.id}' aokie_speak text did not resolve to a string`, node.id);
      }
      // Phase 0 (cross-call safety): carry the call identity — the node's
      // explicit callIdFrom/callId, else the flow's own `callId` input — so
      // the plugin can refuse speech aimed at a call that already ended
      // (typed stale_call) instead of speaking it into the NEXT call.
      let callId: unknown;
      if (typeof data.callIdFrom === 'string') {
        callId = resolveSelector(data.callIdFrom, ctx.scope);
      } else if (typeof data.callId === 'string' && data.callId !== '') {
        callId = interpolateTemplate(data.callId, scopeToContext(ctx.scope));
      } else {
        callId = resolveSelector('$inputs.callId', ctx.scope);
      }
      // §9.2 within-call staleness: carry the caller turn NUMBER this reply
      // answers — explicit inResponseToFrom/inResponseTo, else the flow's own
      // `turn` input (live-reply's binding seeds it from the turn event).
      let inResponseTo: unknown;
      if (typeof data.inResponseToFrom === 'string') {
        inResponseTo = resolveSelector(data.inResponseToFrom, ctx.scope);
      } else if (typeof data.inResponseTo === 'number') {
        inResponseTo = data.inResponseTo;
      } else {
        inResponseTo = resolveSelector('$inputs.turn', ctx.scope);
      }
      const payload: Record<string, unknown> = { text };
      if (typeof callId === 'string' && callId !== '') payload.callId = callId;
      const turnNo =
        typeof inResponseTo === 'string' && /^\d+$/.test(inResponseTo)
          ? Number(inResponseTo)
          : inResponseTo;
      if (typeof turnNo === 'number' && Number.isFinite(turnNo) && turnNo >= 0) {
        payload.inResponseTo = turnNo;
      }
      try {
        return await deps.connectorRequest('aokie', 'call.operatorSpeak', payload);
      } catch (e) {
        // A typed stale refusal is SUCCESS-shaped (§9.1/§9.2): the
        // conversation moved on (newer call or newer caller turn) and the
        // right outcome is SILENCE. Erroring here would trip the binding's
        // fallback reply — which would speak ANOTHER stale answer.
        const code = (e as { code?: unknown }).code;
        const msg = e instanceof Error ? e.message : String(e);
        if (code === 'stale_call' || code === 'stale_turn' || /\bstale_(?:call|turn)\b/.test(msg)) {
          return { skipped: true, reason: typeof code === 'string' ? code : 'stale' };
        }
        throw e;
      }
    }

    // ── Desktop-service-backed nodes (docs §4) ──────────────────────────────────────────────
    case 'browser_action':
      return await runBrowserAction(ctx);

    case 'image_gen':
      return await runImageGen(ctx);

    case 'stt_transcribe':
      return await runSttTranscribe(ctx);

    case 'tts_speak':
      return await runTtsSpeak(ctx);

    case 'desktop_services': {
      // Read-only service listing for source resolution (loopback metadata
      // only — no capability gate, matching the implicit service resolution
      // the other desktop-service nodes already perform). Never throws: an
      // absent/unpaired Desktop reads as an empty list so consumers fall
      // back to their legacy custom-endpoint fields.
      if (!deps.listDesktopServices) return { services: [] };
      try {
        return { services: await deps.listDesktopServices() };
      } catch {
        return { services: [] };
      }
    }

    default:
      // Docs §4: unsupported node types fail the run loudly, never silently.
      throw new FlowExecError(
        'invalid_flow',
        `Unsupported node type '${node.type}' (node '${node.id}')`,
        node.id
      );
  }
}
