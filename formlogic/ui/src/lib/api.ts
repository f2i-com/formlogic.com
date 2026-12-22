/**
 * API Client for FormLogic Backend
 */

import { siteFrameValue } from './siteFrame';
import { ADMIN_CONFIRMATION_DECLINED, ADMIN_CONFIRMATION_REQUIRED, adminConfirmationHeaders, askForAdminConfirmation, canAskForAdminConfirmation } from './adminConfirmation';
import type { Form } from '../types/form';
import type { SoftnDirectorySettings, SoftnDraft } from '../types/app';
import type { AccessReceipt, App, AppForm, AppFormUsageApp, AppListItem, AppSettings, AppSummary, AppVersion, AvailablePlugin, CameraCheckState, FormAppContext, InstalledPlugin, PassKind, PassRequirement, RequirementsStatus, UploadedPlugin } from '../types/app';
import { APP_LEVEL_PERMISSIONS, FORM_LEVEL_PERMISSIONS } from '../types/app';
import { APP_LOGIC_LANGUAGES } from '../types/customAppLogic';
import type { ClientEngineId } from './clientEngines';
import type { AppAiAdminView, AppAiLimits, AppAiMode, AppAiOwnChoice, AppAiSiteSettings, AppAiTestResult, AppAiView } from './appAi';
import type { AppPaymentsAdminView, AppPaymentsSiteSettings, AppPaymentsView, WalletSheetData } from './appPayments';

export type { ClientEngineId };

export type NativeAppUploadAccess = 'disabled' | 'owner' | 'members' | 'anyone';
export type NativeAppUploadCategory = 'images' | 'documents' | 'audio' | 'video' | 'archives';

export interface NativeAppUploadPolicy {
  access: NativeAppUploadAccess;
  maxFileSizeMb: number;
  maxTotalStorageMb: number;
  allowedCategories: NativeAppUploadCategory[];
  requireQuarantineReview: boolean;
}

export interface NativeAppUploadRecord {
  id: string;
  appId: string;
  originalFilename: string;
  folder: string;
  mimeType: string;
  category: string;
  sizeBytes: number;
  sha256: string;
  status: 'approved' | 'quarantined';
  uploadedBy: string | null;
  uploaderLabel: string | null;
  notes: string | null;
  url: string;
  createdAt: string;
}

export interface NativeAppUploadStats {
  totalFiles: number;
  approvedFiles: number;
  quarantinedFiles: number;
  totalBytes: number;
  quotaBytes: number;
}

export interface NativeAppSeoSettings {
  allowIndexing: boolean;
  defaultDescription: string;
  extraRoutes: string[];
}

export interface NativeAppSeoPage {
  path: string;
  title: string;
  description: string;
  canonicalUrl: string;
  source: string;
}

export interface NativeAppSeoOverview {
  indexable: boolean;
  indexabilityReason: string;
  published: boolean;
  access: 'application' | 'members';
  settings: NativeAppSeoSettings;
  pages: NativeAppSeoPage[];
  sitemapUrl: string;
  robotsUrl: string;
  customDomain: string | null;
}
import type {
  ClaimResult,
  ConnectorCommand,
  ConnectorCommandStatus,
  FlowBinding,
  FlowDefinition,
  FlowKvEntry,
  FlowRunError,
  FlowRunLog,
  FlowRunStatus,
  FlowRuntimeKind,
  PackFlowBinding,
  PackFlowDefinition,
  RuntimeFlows,
  WorkflowGraph,
} from '../types/flows';
import { logger } from './logger';
import { noteServerRelease, RELEASE_HEADER } from './newRelease';
import { currentSessionGeneration, isSessionGenerationCurrent } from './sessionGeneration';
import {
  addDemoRecord, getDemoRecords, getDemoRecord, updateDemoRecord, deleteDemoRecord, isDemoLocalId, clearDemoRecords,
  listDemoBlueprints, getDemoBlueprint, createDemoBlueprint, renameDemoBlueprint, deleteDemoBlueprint, commitDemoBlueprintOperations,
  demoApplyFlowOverlay, demoCreateFlow, demoUpdateFlow, demoDeleteFlow,
} from './demoLocal';
import {
  addDemoAppForm,
  clearDemoApps,
  createDemoApp,
  createDemoAppBinding,
  createDemoAppRole,
  deleteDemoApp,
  deleteDemoAppBinding,
  deleteDemoAppRole,
  getDemoApp,
  getDemoAppBySlug,
  getDemoAppRolePermissions,
  listDemoAppBindings,
  listDemoAppRoles,
  listDemoApps,
  listDemoAppsFormUsage,
  listDemoAppVersions,
  listDemoBindingsForFlow,
  listDemoFormAppContexts,
  publishDemoApp,
  removeDemoAppForm,
  reorderDemoAppForms,
  setDemoAppRolePermissions,
  updateDemoApp,
  updateDemoAppBinding,
  updateDemoAppForm,
  updateDemoAppRole,
} from './demoLocalApps';
import { API_BASE_URL } from './apiBase';
import { readCsrfToken } from './csrf';
import { noteAiPreferencesSaved } from './websiteAiRouting';
import { copyHostedActor, HOSTED_ACTOR_ERROR, type HostedActor } from './hostedActor';
import type { ResponseEnvelope } from './crypto/envelope';
import type {
  EnableEncryptionPayload,
  FormEncryptionStateWire,
  PublishSchemaPayload,
  VaultWire,
} from '../types/e2ee';

import type { HandoffRequest, HandoffReceipt } from './suiteHandoffs';
import type { DecisionResult, PlanInput, SuiteContext, SuiteDecision, SuiteDetail, SuiteDirectory, SuiteHome, SuiteJob, SuitePlan } from './suites';

interface ApiResponse<T> {
  data?: T;
  error?: string;
  /** HTTP status of an error response (FL-SYNC-001): lets callers tell a definitive
   *  404 apart from a transport/server failure. Undefined on network errors and on
   *  success — never branch on it without also checking `error`. */
  status?: number;
  /** The typed `code` from an error envelope ({error:true, code, message}), when the server sent
   *  one: a status alone cannot tell engine_changed apart from any other 409. */
  code?: string;
  /** With a 429: how many seconds the server says to wait (its `retryAfter`, or its Retry-After header). */
  retryAfter?: number;
  /** Trusted hosted-action error identity, outside script-owned result data. */
  actor?: unknown;
  /** A form's script acted and nothing was stored. The server keeps the answer under this idempotency key, so sending it again takes a new one. */
  scriptRan?: true;
  /** No HTTP response was received; callers may offer a same-admission retry. */
  transportFailure?: true;
  /** Set when a 2xx arrived whose body is not JSON: not an answer from FormLogic (a captive
   *  portal's sign-in page, a proxy page). Like a network error it has no `status`, but the
   *  request DID get an answer, so the service worker queued nothing to replay. */
  unreadable?: true;
}

/** A submit's 2xx counts only when its body is the JSON object FormLogic answers with. */
function isFormLogicReply(body: unknown): boolean {
  return !!body && typeof body === 'object' && !Array.isArray(body);
}
/**
 * A request that threw. One its caller stopped (an AbortController's signal: a hosted app's frame
 * torn down by a reload or a navigation) is not a failure, so it is no error in the console.
 */
function logRequestFailure(error: unknown): void {
  if ((error as { name?: unknown } | null)?.name === 'AbortError') logger.log('API request aborted');
  else logger.error('API request failed:', error);
}
const AUTH_SESSION_CHANGED = 'Session changed. Please try again.';
/** The server's 503 while a migration runs past the 15 s a request waits for it (StartupFailure). */
const MIGRATION_IN_PROGRESS = 'migration_in_progress';
/** At about 20 s each that's ten minutes. A migration that ends frees the lock, so this ends too. */
const MIGRATION_WAITS = 30;

/**
 * How long a 429 says to wait, in whole seconds: the body's `retryAfter` (FormLogic's limiters send
 * it), else the Retry-After header. Undefined when neither is a number of seconds.
 */
function retryAfterSeconds(body: unknown, header: string | null | undefined): number | undefined {
  const seconds = typeof body === 'number' ? body : header != null && /^\d{1,6}$/.test(header.trim()) ? Number(header.trim()) : NaN;
  return Number.isFinite(seconds) && seconds >= 0 ? Math.ceil(seconds) : undefined;
}

/** How often a computer's listing is read while the computer has not answered it (followListing). */
export const LISTING_POLL_MS = 750;
/** How long a listing is read for before the page stops: a little past the server's own 20 seconds. */
export const LISTING_WAIT_MS = 22_000;

/** Wait $ms, or less when $signal is aborted meanwhile. */
function pause(ms: number, signal?: AbortSignal): Promise<void> {
  return new Promise((resolve) => {
    const done = () => {
      clearTimeout(timer);
      signal?.removeEventListener('abort', done);
      resolve();
    };
    const timer = setTimeout(done, ms);
    signal?.addEventListener('abort', done, { once: true });
  });
}
const NOT_FORMLOGIC_REPLY ='Your answers were not sent: something on the network answered instead of FormLogic (a Wi-Fi sign-in page, for example). Your answers are still here. Check your connection and send them again.';

/**
 * `<id>;<revision>` of the engine decision a hosted frame was mounted with, if it has one.
 *
 * The header grants nothing: the server re-decides for itself and answers 409 engine_changed when
 * its answer has moved on, so a page opened before a revocation is told to remount instead of
 * finishing its session on the engine it was given. Sending none is exactly what every page did
 * before, and is not a mismatch.
 */
function clientEngineHeader(clientEngine?: string): { headers?: Record<string, string> } {
  return clientEngine ? { headers: { 'X-FormLogic-Client-Engine': clientEngine } } : {};
}

/** Result of running an onSubmit script via the test endpoint (mirrors ScriptResult). */
/** A setting the plugin that sends an app's sign-in codes asks its owner for (its `appSettings`). */
export interface AppSettingField {
  key: string;
  label: string;
  help: string;
  /** A `secret` is never sent back: only whether one is kept. */
  type: 'text' | 'secret' | 'integer' | 'choice' | 'boolean';
  optional?: boolean;
  maxLength?: number;
  placeholder?: string;
  min?: number;
  max?: number;
  options?: Array<{ value: string; label: string }>;
  default?: number | string | boolean;
  /** A secret's: the only hosts the site sends it to. */
  sendTo?: string[];
}

/**
 * An app's phone sign-in codes, as its owner's panel shows them (NativePhoneVerification): the
 * provider its manifest names, the plugin on this site that sends them (or none), and the settings
 * that plugin asks the owner for. Never a secret's value.
 */
export interface AppSignInCodes {
  provider: string | null;
  /** Whether the installed app names a provider for its sign-in codes. */
  asked: boolean;
  plugin: { id: string; name: string; label: string; enabled: boolean } | null;
  fields: AppSettingField[];
  values: Record<string, string | number | boolean>;
  /** Which secrets are kept. */
  kept: Record<string, boolean>;
  /** Where an earlier SoftN host's private/config.json keeps a setting the plugin can take from it (dotted paths). */
  imports: Record<string, string>;
  /** Everything the plugin needs from the owner is there. */
  configured: boolean;
  /** No plugin here sends the app's codes, and details are kept all the same: the owner may forget them. */
  keptWithoutPlugin?: boolean;
}

/** What bringing an app's data did: the version it is now, and what the key file held. */
export interface NativeDataImport {
  project: import('./nativeHosting').NativeProject;
  keyImported: boolean;
  /** The key file held what the plugin sending the app's sign-in codes takes from one. */
  verificationFound: boolean;
  verification: AppSignInCodes | null;
  /** Its sign-in code details were found but not used, and why: the data came all the same. */
  verificationProblem?: string | null;
}

// ── An app's history of versions (NativeAppVersions, NativeAppVersionsController) ──

/** How a version came to be; null where it was not recorded (an app from before its history was kept). */
export type NativeVersionHow = 'page' | 'upload' | 'mcp' | 'chat' | 'rollback' | 'import' | 'pack' | 'plugin';
/** What a version changed from the one before it. `paths` comes with one version, not with the list. */
export interface NativeVersionChanges {
  added: number; removed: number; changed: number;
  /** The backend's routes moved; a database change was added; who may enter changed; where the app opens changed. */
  routes: boolean; database: boolean; access: boolean; home: boolean;
  /**
   * What the app's manifest lets it do changed: the other sites its pages may reach (`outside`),
   * and what it asks this server for (`asks`: what its backend may use, FormLogic's AI and
   * payments, sign-in codes by phone).
   */
  outside: boolean; asks: boolean;
  /** It replaced nothing: the app's first version. */
  first: boolean;
  /** The paths themselves, the first few hundred of each; the counts above are exact. */
  paths?: { added: string[]; removed: string[]; changed: string[] };
}
export interface NativeVersion {
  version: number;
  /** The app as it is now. */
  current: boolean;
  madeAt: string | null;
  /** Who made it: their id, whether that is the person asking, and their name where the site knows one. */
  by: string | null; byYou: boolean; byName: string | null;
  how: NativeVersionHow | null;
  /** For a going back: the version gone back to. */
  restored: number | null;
  summary: string | null;
  pinned: boolean;
  /** Unpinned and past the newest kept: it goes at the next publish. */
  expires: boolean;
  /** One of its files is missing from the history, so it cannot be gone back to. Its owner can remove it. */
  damaged: boolean;
  /** The versions just before this one that were replaced without being kept: the history could not be written then. */
  gap: { from: number; to: number } | null;
  /** The history starts again at this version: what was kept before it could not be read. */
  startedAgain: boolean;
  changes: NativeVersionChanges | null;
  files: number; assets: number | null; bytes: number | null;
  access: 'members' | 'application' | null; home: boolean | null;
}
export interface NativeVersionList {
  current: number;
  /** Newest first: the current version, then every earlier one that is kept. */
  versions: NativeVersion[];
  /** What the kept versions take on disk, and what is kept: how many, within how much, how many pinned. */
  bytes: number;
  limits: { versions: number; bytes: number; pinned: number };
  /** The history is there and could not be read, so only the current version is listed. The next publish starts it again. */
  unreadable: boolean;
}
/** One path that differs, and whether it is a text file that can be shown. */
export interface NativeVersionPath { path: string; text: boolean }
export interface NativeVersionDetail {
  current: number;
  version: NativeVersion;
  /** Between this version and the app now, oldest to newest: `added` is in the app now and not in this version. */
  differs: { added: NativeVersionPath[]; removed: NativeVersionPath[]; changed: NativeVersionPath[]; routes: boolean; database: boolean; outside: boolean; asks: boolean; access: boolean; home: boolean };
  /** Database changes the app has applied that this version does not list: they stay applied when it comes back. */
  databaseAhead: string[];
  /** The other sites this version's pages may reach, and the ones the app's may now. Going back brings the version's own back. */
  outside: { version: string[]; now: string[] };
}
export interface NativeVersionFile { current: number; version: number; path: string; text: string }
export interface NativeVersionRestore { version: number; restored: number; databaseAhead: string[] }

export interface DeepHealthCheck {
  ok: boolean;
  critical: boolean;
  detail: string;
  warning?: string;
}

export interface DeepHealth {
  status: string; // 'ok' | 'degraded'
  checks: Record<string, DeepHealthCheck>;
  info?: Record<string, unknown>;
  timestamp: string;
}

export interface ScriptTestResult {
  success: boolean;
  error: string | null;
  rejected: boolean;
  rejectionMessage: string | null;
  status: string | null;
  fields: Record<string, unknown>;
  tags: string[];
  computed: unknown;
  instructionCount: number;
  executionTimeMs: number;
}

export interface PlanUsage {
  enforced: boolean;
  plan: string;
  forms: { used: number; limit: number | null };
  storage: { usedBytes: number; limitBytes: number | null };
}

/** The camera check's setup: which computer, provider and model read the pictures, and the administrator's computers that could. */
export interface AdminCameraCheckState {
  current: null | { connectionId: string; deviceName: string; fingerprint: string; providerId: string; model: string | null; online: boolean; yours: boolean };
  candidates: Array<{ connectionId: string; instanceId: string; deviceName: string; fingerprint: string; online: boolean; lastSeenAt: string | null }>;
  engineProvider: string;
}

/** The site's AI on the administrator's own OAIY (SiteDesktopAi on the server). */
/** A one-time code for linking an OAIY server (DesktopLinkCodeService), shown this once. */
export interface DesktopLinkCode { id: string; code: string; expiresAt: string; scope: 'ai' | 'all'; baseUrl: string; command: string }
/** How a link code is getting on. */
export interface DesktopLinkStatus { id: string; scope: 'ai' | 'all'; expiresAt: string; status: 'waiting' | 'linked' | 'unlinked' | 'expired' | 'failed'; connectionId?: string; deviceName?: string | null; message?: string }

export interface SiteAiDesktopState {
  current: { connectionId: string; deviceName: string; fingerprint: string; chosenAt: string | null; providerId?: string; model?: string | null; yours: boolean } | null;
  /** The computer chosen that no longer stands (unlinked, given a new key, or its administrator's rights gone): nothing is sent to it. */
  gone?: { deviceName: string; fingerprint: string } | null;
  candidates: { connectionId: string; instanceId: string; deviceName: string; fingerprint: string; online: boolean; lastSeenAt: string | null }[];
  /** OAIY's own engine's provider id: it answers with the model chosen in OAIY. */
  engineProvider?: string;
}

export interface PlatformPlans {
  paymentsEnabled: boolean;
  freeName: string;
  freeDescription: string;
  paidName: string;
  paidDescription: string;
  pricePerMonthCents: number;
  currency: 'USD';
  siteAiEnabled: boolean;
}
export const DEFAULT_PLATFORM_PLANS: PlatformPlans = {
  paymentsEnabled: false, freeName: 'Free', freeDescription: 'Build forms and apps with your own AI. No card required.',
  paidName: 'Supporter', paidDescription: 'Help support FormLogic development. The free workspace stays available to everyone.',
  pricePerMonthCents: 500, currency: 'USD', siteAiEnabled: false,
};

export interface BillingStatus {
  plans?: PlatformPlans;
  cloudUntil: string | null;
  active: boolean;
  pricePerMonthCents: number;
  currency: string;
  maxMonths: number;
  /** Public beta: Cloud is free and payments are turned off. */
  betaMode?: boolean;
  paypalEnabled: boolean;
  paypalClientId: string | null;
  usage: PlanUsage | null;
}

/** Public, credential-free view of the app-specific Aokie Companion discovery document. */
export interface AokieCompanionDiscovery {
  schemaVersion: number;
  issuer: string | null;
  deploymentId: string | null;
  appId: string | null;
  appSlug: string | null;
  available: boolean;
  gatewayUrl: string | null;
  features: string[];
  scopesSupported: string[];
  trustStatus: 'signed' | 'unverified' | 'unknown';
  signatureVerified: boolean;
  signatureAlgorithm: string | null;
  signingKeyId: string | null;
  iceServerCount: number;
  hasTurnRelay: boolean;
  relayOnly: boolean;
  /** Earliest short-lived TURN expiry, as a Unix timestamp. Credentials and URLs are never exposed. */
  turnCredentialExpiresAt: number | null;
  remoteConsent: AokieCompanionRemoteConsent;
  media: {
    transport: string | null;
    gatewayRelaysMedia: boolean;
    companionUsesBluetoothDongle: boolean;
    relayOnly: boolean;
  };
}

/** Explicit application-level remote access policy. Missing/malformed policy fails closed. */
export interface AokieCompanionRemoteConsent {
  configured: boolean;
  remoteMonitoring: boolean;
  remoteConsult: boolean;
  remoteTakeover: boolean;
  remoteCaptions: boolean;
  remoteAssistance: boolean;
}

export type AokieCompanionRemoteConsentInput = Omit<AokieCompanionRemoteConsent, 'configured'>;

/** One owner-managed Desktop/plugin or Companion enrollment. */
export interface AokieCompanionDevice {
  id: string;
  userId: string;
  appId: string;
  subjectId: string;
  role: 'mobile' | 'plugin' | string;
  displayName: string;
  grants: string[];
  approvedAt: string;
  lastSeenAt: string;
  revokedAt: string | null;
}

export interface AokieCompanionActivity {
  id: string;
  eventId: string;
  appId: string;
  sessionRecordId: string | null;
  callId: string | null;
  deviceId: string | null;
  actorUserId: string | null;
  subjectId: string;
  eventType: string;
  mode: string | null;
  reason: string | null;
  ownerEpoch: number | null;
  occurredAt: string;
}

export interface AokieCompanionSession {
  id: string;
  sessionId: string;
  callId: string;
  deviceId: string | null;
  subjectId: string;
  mode: string;
  state: string;
  joinedAt: string | null;
  endedAt: string | null;
  endReason: string | null;
  lastEventId: string;
  lastEventAt: string;
}

export type AokieCompanionRoutingPolicy = 'all' | 'priority' | 'round_robin';
export type AokieCompanionAvailability = 'available' | 'busy' | 'offline' | 'do_not_disturb';

export interface AokieCompanionRoutingMember {
  deviceId: string;
  userId: string;
  subjectId: string;
  displayName: string;
  priority: number;
  enabled: boolean;
  availability: AokieCompanionAvailability;
  availabilityUpdatedAt: string;
}

export interface AokieCompanionRoutingGroup {
  id: string;
  appId: string;
  name: string;
  policy: AokieCompanionRoutingPolicy;
  enabled: boolean;
  members: AokieCompanionRoutingMember[];
  createdAt: string;
  updatedAt: string;
}

export interface AokieCompanionRoutingGroupInput {
  appId: string;
  name: string;
  policy: AokieCompanionRoutingPolicy;
  enabled: boolean;
  members: Array<{ deviceId: string; priority: number; enabled: boolean }>;
}

function recordValue(value: unknown): Record<string, unknown> | null {
  return value !== null && typeof value === 'object' && !Array.isArray(value)
    ? value as Record<string, unknown>
    : null;
}

function stringList(value: unknown): string[] {
  return Array.isArray(value) ? value.filter((item): item is string => typeof item === 'string') : [];
}

function companionRemoteConsent(value: unknown): AokieCompanionRemoteConsent {
  const row = recordValue(value);
  return {
    configured: row?.configured === true,
    remoteMonitoring: row?.remoteMonitoring === true,
    remoteConsult: row?.remoteConsult === true,
    remoteTakeover: row?.remoteTakeover === true,
    remoteCaptions: row?.remoteCaptions === true,
    remoteAssistance: row?.remoteAssistance === true,
  };
}

function ownedArrayBuffer(bytes: Uint8Array): ArrayBuffer {
  const buffer = new ArrayBuffer(bytes.byteLength);
  new Uint8Array(buffer).set(bytes);
  return buffer;
}

function decodeBase64(value: string): ArrayBuffer {
  const normalized = value.replace(/-/g, '+').replace(/_/g, '/');
  const padded = normalized + '='.repeat((4 - (normalized.length % 4)) % 4);
  const binary = atob(padded);
  return ownedArrayBuffer(Uint8Array.from(binary, (char) => char.charCodeAt(0)));
}

/** Strip credentials, query strings and fragments before a gateway URL reaches rendered UI. */
function displayEndpoint(value: unknown): string | null {
  if (typeof value !== 'string' || value === '') return null;
  try {
    const parsed = new URL(value);
    if (parsed.username || parsed.password || !['ws:', 'wss:'].includes(parsed.protocol)) return null;
    return `${parsed.protocol}//${parsed.host}${parsed.pathname}`;
  } catch {
    return null;
  }
}

/**
 * Verify the normative signed envelope against the advertised same-issuer Ed25519 key.
 * Discovery stays useful for diagnostics when WebCrypto/key retrieval is unavailable, but
 * callers get signatureVerified=false and must not present the deployment as trusted.
 */
async function verifyAokieCompanionDiscovery(raw: Record<string, unknown>): Promise<boolean> {
  const envelope = recordValue(raw.signatureEnvelope);
  const payload = recordValue(envelope?.payload);
  const keyUrl = typeof raw.signingKeyUrl === 'string' ? raw.signingKeyUrl : '';
  const issuer = typeof raw.issuer === 'string' ? raw.issuer : '';
  const signature = typeof envelope?.signature === 'string' ? envelope.signature : '';
  const algorithm = typeof envelope?.alg === 'string' ? envelope.alg : '';
  const keyId = typeof envelope?.keyId === 'string' ? envelope.keyId : '';
  if (!envelope || !payload || raw.trustStatus !== 'signed' || algorithm !== 'Ed25519' || !signature || !keyId) {
    return false;
  }
  if (raw.signature !== signature || raw.signatureAlgorithm !== algorithm || raw.signingKeyId !== keyId) {
    return false;
  }
  // The additive top-level document must agree exactly with every signed payload member.
  for (const [name, value] of Object.entries(payload)) {
    if (JSON.stringify(raw[name]) !== JSON.stringify(value)) return false;
  }
  try {
    const key = new URL(keyUrl);
    const issuerUrl = new URL(issuer);
    if (key.origin !== issuerUrl.origin || key.pathname !== '/api/public/signing-key') return false;
    if (!globalThis.crypto?.subtle) return false;
    const response = await fetch(key.toString(), {
      method: 'GET',
      headers: { Accept: 'application/json' },
      credentials: 'omit',
      cache: 'no-store',
    });
    if (!response.ok) return false;
    const keyDocument = recordValue(await response.json());
    if (!keyDocument
      || keyDocument.alg !== 'Ed25519'
      || keyDocument.keyId !== keyId
      || typeof keyDocument.publicKey !== 'string') {
      return false;
    }
    const publicKey = await globalThis.crypto.subtle.importKey(
      'raw',
      decodeBase64(keyDocument.publicKey),
      { name: 'Ed25519' },
      false,
      ['verify'],
    );
    return globalThis.crypto.subtle.verify(
      { name: 'Ed25519' },
      publicKey,
      decodeBase64(signature),
      ownedArrayBuffer(new TextEncoder().encode(JSON.stringify(payload))),
    );
  } catch {
    return false;
  }
}

function companionDiscoveryView(raw: Record<string, unknown>, signatureVerified: boolean): AokieCompanionDiscovery {
  const envelope = recordValue(raw.signatureEnvelope);
  // Prefer the signed payload even when local verification is unavailable; the trust flag remains
  // false, so the UI can show diagnostics without silently treating unsigned top-level edits as ready.
  const payload = recordValue(envelope?.payload) ?? raw;
  const media = recordValue(payload.media);
  const iceServers = Array.isArray(payload.iceServers) ? payload.iceServers : [];
  const hasTurnRelay = iceServers.some((candidate) => {
    const server = recordValue(candidate);
    const urls = stringList(server?.urls);
    return urls.some((url) => /^turns?:/i.test(url));
  });
  const rawTrust = typeof raw.trustStatus === 'string' ? raw.trustStatus : '';
  return {
    schemaVersion: typeof payload.schemaVersion === 'number' ? payload.schemaVersion : 0,
    issuer: typeof payload.issuer === 'string' ? payload.issuer : null,
    deploymentId: typeof payload.deploymentId === 'string' ? payload.deploymentId : null,
    appId: typeof payload.appId === 'string' ? payload.appId : null,
    appSlug: typeof payload.appSlug === 'string' ? payload.appSlug : null,
    available: payload.available === true,
    gatewayUrl: displayEndpoint(payload.gatewayUrl),
    features: stringList(payload.features),
    scopesSupported: stringList(payload.scopesSupported),
    trustStatus: rawTrust === 'signed' || rawTrust === 'unverified' ? rawTrust : 'unknown',
    signatureVerified,
    signatureAlgorithm: typeof raw.signatureAlgorithm === 'string' ? raw.signatureAlgorithm : null,
    signingKeyId: typeof raw.signingKeyId === 'string' ? raw.signingKeyId : null,
    iceServerCount: iceServers.length,
    hasTurnRelay,
    relayOnly: payload.relayOnly === true,
    turnCredentialExpiresAt: typeof payload.turnCredentialExpiresAt === 'number'
      && Number.isSafeInteger(payload.turnCredentialExpiresAt)
      ? payload.turnCredentialExpiresAt
      : null,
    remoteConsent: companionRemoteConsent(payload.remoteConsent),
    media: {
      transport: typeof media?.transport === 'string' ? media.transport : null,
      gatewayRelaysMedia: media?.gatewayRelaysMedia === true,
      companionUsesBluetoothDongle: media?.companionUsesBluetoothDongle === true,
      relayOnly: media?.relayOnly === true,
    },
  };
}

function companionDevice(value: unknown): AokieCompanionDevice | null {
  const row = recordValue(value);
  if (!row
    || typeof row.id !== 'string'
    || typeof row.userId !== 'string'
    || typeof row.appId !== 'string'
    || typeof row.subjectId !== 'string'
    || typeof row.role !== 'string'
    || typeof row.displayName !== 'string'
    || typeof row.approvedAt !== 'string'
    || typeof row.lastSeenAt !== 'string') {
    return null;
  }
  return {
    id: row.id,
    userId: row.userId,
    appId: row.appId,
    subjectId: row.subjectId,
    role: row.role,
    displayName: row.displayName,
    grants: stringList(row.grants),
    approvedAt: row.approvedAt,
    lastSeenAt: row.lastSeenAt,
    revokedAt: typeof row.revokedAt === 'string' ? row.revokedAt : null,
  };
}

function companionActivity(value: unknown): AokieCompanionActivity | null {
  const row = recordValue(value);
  if (!row
    || typeof row.id !== 'string'
    || typeof row.eventId !== 'string'
    || typeof row.appId !== 'string'
    || typeof row.subjectId !== 'string'
    || typeof row.eventType !== 'string'
    || typeof row.occurredAt !== 'string') return null;
  return {
    id: row.id,
    eventId: row.eventId,
    appId: row.appId,
    sessionRecordId: typeof row.sessionRecordId === 'string' ? row.sessionRecordId : null,
    callId: typeof row.callId === 'string' ? row.callId : null,
    deviceId: typeof row.deviceId === 'string' ? row.deviceId : null,
    actorUserId: typeof row.actorUserId === 'string' ? row.actorUserId : null,
    subjectId: row.subjectId,
    eventType: row.eventType,
    mode: typeof row.mode === 'string' ? row.mode : null,
    reason: typeof row.reason === 'string' ? row.reason : null,
    ownerEpoch: typeof row.ownerEpoch === 'number' && Number.isSafeInteger(row.ownerEpoch) ? row.ownerEpoch : null,
    occurredAt: row.occurredAt,
  };
}

function companionSession(value: unknown): AokieCompanionSession | null {
  const row = recordValue(value);
  if (!row
    || typeof row.id !== 'string'
    || typeof row.sessionId !== 'string'
    || typeof row.callId !== 'string'
    || typeof row.subjectId !== 'string'
    || typeof row.mode !== 'string'
    || typeof row.state !== 'string'
    || typeof row.lastEventId !== 'string'
    || typeof row.lastEventAt !== 'string') return null;
  return {
    id: row.id,
    sessionId: row.sessionId,
    callId: row.callId,
    deviceId: typeof row.deviceId === 'string' ? row.deviceId : null,
    subjectId: row.subjectId,
    mode: row.mode,
    state: row.state,
    joinedAt: typeof row.joinedAt === 'string' ? row.joinedAt : null,
    endedAt: typeof row.endedAt === 'string' ? row.endedAt : null,
    endReason: typeof row.endReason === 'string' ? row.endReason : null,
    lastEventId: row.lastEventId,
    lastEventAt: row.lastEventAt,
  };
}

function companionRoutingGroup(value: unknown): AokieCompanionRoutingGroup | null {
  const row = recordValue(value);
  const policy = row?.policy;
  if (!row
    || typeof row.id !== 'string'
    || typeof row.appId !== 'string'
    || typeof row.name !== 'string'
    || !['all', 'priority', 'round_robin'].includes(String(policy))
    || typeof row.enabled !== 'boolean'
    || !Array.isArray(row.members)
    || typeof row.createdAt !== 'string'
    || typeof row.updatedAt !== 'string') return null;
  const members = row.members.flatMap((value): AokieCompanionRoutingMember[] => {
    const member = recordValue(value);
    const availability = member?.availability;
    if (!member
      || typeof member.deviceId !== 'string'
      || typeof member.userId !== 'string'
      || typeof member.subjectId !== 'string'
      || typeof member.displayName !== 'string'
      || typeof member.priority !== 'number'
      || !Number.isSafeInteger(member.priority)
      || typeof member.enabled !== 'boolean'
      || !['available', 'busy', 'offline', 'do_not_disturb'].includes(String(availability))
      || typeof member.availabilityUpdatedAt !== 'string') return [];
    return [{
      deviceId: member.deviceId,
      userId: member.userId,
      subjectId: member.subjectId,
      displayName: member.displayName,
      priority: member.priority,
      enabled: member.enabled,
      availability: availability as AokieCompanionAvailability,
      availabilityUpdatedAt: member.availabilityUpdatedAt,
    }];
  });
  return {
    id: row.id,
    appId: row.appId,
    name: row.name,
    policy: policy as AokieCompanionRoutingPolicy,
    enabled: row.enabled,
    members,
    createdAt: row.createdAt,
    updatedAt: row.updatedAt,
  };
}

/** A collision-resistant idempotency key for a submission (crypto UUID when available). */
export function newIdempotencyKey(): string {
  try {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') return crypto.randomUUID();
  } catch { /* ignore */ }
  return `idem-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
}

/** `?limit=&logicLanguages=` for the queued-run listings (GET: the languages ride the query). */
function queuedRunsQuery(limit?: number, logicLanguages?: readonly string[]): string {
  const params = new URLSearchParams();
  if (limit) params.set('limit', String(limit));
  if (logicLanguages) params.set('logicLanguages', logicLanguages.join(','));
  const query = params.toString();
  return query ? `?${query}` : '';
}

/**
 * Rich result of an app-runtime submission that PRESERVES the server's 409 conflict signalling so the
 * offline queue can tell a terminal conflict (key reused with a different payload) apart from a
 * retryable "already being processed" race. Unlike the generic ApiResponse (which flattens the body to
 * a single `error` string), this exposes the {conflict}/{processing} flags from the 409 body.
 */
export interface AppSubmitResult {
  /** The server answered 2xx. That alone is not a stored submission: see isAcceptedSubmission (offlineQueue.ts). */
  ok: boolean;
  /** The 2xx body's `response`: the stored record (with its id) when the submit endpoint answered. */
  response?: unknown;
  error?: string;
  /** 409: this idempotency key was already used with a DIFFERENT submission — terminal conflict. */
  conflict?: boolean;
  /** 409: an identical submission is already in flight server-side — retryable. */
  processing?: boolean;
  /** 200: an idempotent replay of an already-completed submission. */
  idempotent?: boolean;
  /** The form's script acted and nothing was stored: nothing may send this again by itself. */
  scriptRan?: boolean;
  status?: number;
}

export interface AppDomain {
  id: string;
  appId: string;
  domain: string;
  normalizedDomain: string;
  mode: string;
  status: 'pending' | 'verifying' | 'active' | 'failed' | 'disabled' | string;
  verificationMethod: string;
  verificationToken: string;
  dns: { type: string; name: string; value: string };
  /** Where this server takes the domain's traffic. Absent values: its operator hasn't said. */
  routing?: { cname: string | null; a: string | null };
  verifiedAt: string | null;
  tlsStatus: string;
  landingConfig: Record<string, unknown>;
  nativeConfig?: Record<string, unknown>;
  pwaConfig?: Record<string, unknown>;
  securityConfig?: Record<string, unknown>;
  lastError: string | null;
  createdAt: string;
  updatedAt: string;
}

/** OPTIONAL app archetype stored at app.settings.appKind (absent = untyped, treat as 'custom' in UI).
 *  The server drops invalid values when settings are saved (createApp/updateApp/companion). */
export type AppKind = 'admin' | 'client' | 'staff' | 'public' | 'internal' | 'custom';

/** OPTIONAL createApp preset that tunes ONLY the new app's default system-role permissions
 *  (owner role untouched; invalid values are ignored server-side). */
export type AppRolePreset = 'admin-console' | 'client-portal' | 'staff-field-app' | 'public-intake';

/** RFC 6749-style error from the OAuth consent support endpoints ({ error, error_description }
 *  on the wire) — kept typed (not flattened to one string) so the consent page can follow the
 *  spec, e.g. NEVER redirect back to the client on invalid_request. */
export interface OAuthErrorInfo {
  /** OAuth error code, e.g. 'invalid_request' | 'invalid_client' | 'access_denied'. */
  error: string;
  errorDescription?: string;
}

/** What the /oauth/authorize consent page renders — GET /api/oauth/authorize-info. */
export interface OAuthAuthorizeInfo {
  clientName?: string | null;
  clientUri?: string | null;
  /** Host of the validated redirect_uri — displayed prominently (anti-phishing). */
  redirectHost: string;
  scopes: string[];
  /** Human-readable labels for `scopes`, keyed by scope id. */
  scopeLabels?: Record<string, string>;
  /** True when this consent is for linking a FormLogic Desktop install (client_id=formlogic-desktop). */
  isDesktopLink?: boolean;
  /** True when this consent is for linking the FormLogic Backups plugin. */
  isBackupLink?: boolean;
  /** True when this consent is for linking the Aokie Companion app. */
  isAokieCompanionLink?: boolean;
  /** True when the server requires selecting a specific app to bind this grant to. */
  appBindingRequired?: boolean;
  /** Hostname the desktop sent, when `isDesktopLink` is true (may be null). */
  device?: string | null;
}

export interface OAuthAuthorizeResult {
  data?: OAuthAuthorizeInfo;
  oauthError?: OAuthErrorInfo;
  networkError?: string;
}

export interface OAuthApproveResult {
  data?: { redirectTo: string };
  oauthError?: OAuthErrorInfo;
  networkError?: string;
}

/** One row of the app runtime's cross-form activity feed (GET /api/app/{slug}/activity).
 *  Server-side permission filtered: only forms the CALLER can view, newest-first. */
export interface AppActivityItem {
  formId: string;
  formName: string;
  recordId: string;
  title: string;
  submittedAt: string;
}

/** One linked_record relation endpoint (GET /api/apps/{id}/forms/relations). In `outgoingLinks`
 *  the target* fields name the form the field points AT; in `incomingLinks` they name the OTHER
 *  form (the one whose field links here). */
export interface AppFormRelationLink {
  fieldId: string;
  fieldLabel: string;
  targetFormId: string;
  targetFormName: string;
  allowMultiple: boolean;
}

/** A form's linked_record relations within an app (owner-scoped) — powers the Manage-forms
 *  relation badges + remove-form dependency warning without fetching every full form. */
export interface AppFormRelations {
  formId: string;
  displayName: string;
  outgoingLinks: AppFormRelationLink[];
  incomingLinks: AppFormRelationLink[];
}

/** Owner-self surfaces that must NOT be rewritten while acting (they act on the ADMIN's
 *  own session/account or are already admin-scoped). */
const ACTING_PASSTHROUGH = [
  '/admin', '/auth', '/notices', '/ai', '/packs', '/billing', '/api-keys',
  '/desktop-connections', '/oauth', '/health', '/mcp', '/sample-apps',
  '/application-packages', '/demo', '/runtime-extensions',
];

/** Record-data surfaces: refused while acting (the backend mirror has no variants). */
const ACTING_BLOCKED: RegExp[] = [
  /^\/dashboard\/activity(\/|\?|$)/,
  /^\/forms\/[^/]+\/(responses|analytics|lookup|reports|script|export|start|upload)(\/|\?|$)/,
  /^\/app\//,                          // the entire app runtime shows record data
  /^\/apps\/[^/]+\/export(\/|\?|$)/,   // app exports can embed seeded records
  /^\/files\//,
  /^\/flow-runs\/queued(\/|\?|$)/,     // queue/claim hand answer snapshots to executors
  /\/claim(\/|\?|$)/,
  /^\/flow-kv(\/|\?|$)/,
];

/**
 * Platform-admin acting-mode endpoint router (pure — unit-tested directly):
 * pass through admin-self surfaces, refuse record-data surfaces, rewrite
 * everything owner-scoped onto the server's /admin/users/{ownerId} mirror, and
 * DEFAULT-DENY anything unmapped (a loud 403, never a silent owner-surface call).
 */
export function actingRoute(endpoint: string, ownerId: string): { endpoint: string; blocked: boolean } {
  for (const prefix of ACTING_PASSTHROUGH) {
    if (endpoint === prefix || endpoint.startsWith(prefix + '/') || endpoint.startsWith(prefix + '?')) {
      return { endpoint, blocked: false };
    }
  }
  for (const re of ACTING_BLOCKED) {
    if (re.test(endpoint)) return { endpoint, blocked: true };
  }
  if (/^\/(forms|apps|flows|flow-runs|trash)(\/|\?|$)/.test(endpoint)) {
    return { endpoint: `/admin/users/${encodeURIComponent(ownerId)}${endpoint}`, blocked: false };
  }
  return { endpoint, blocked: true };
}

/**
 * A value inside an API path: one segment, whatever it holds. Ids here come from code that isn't
 * ours (a flow, a custom screen, app logic, a form id or slug someone stored), and these calls
 * carry the viewer's session. Left as they were, `../../forms/x` walked out of the app's routes
 * and a `?` cut the rest of the path off. The server can't see it: the browser collapses `..`
 * before the request leaves. A bare `.` or `..` survives encoding, so it is refused here.
 */
function seg(value: string | number): string {
  const text = String(value);
  if (text === '.' || text === '..') throw new Error('Invalid id in an API path');
  return encodeURIComponent(text);
}

/** A wallet request's headers: FormLogic's visitor marker for an app open to anyone (AppVisitors). */
function walletHeaders(visitor: boolean): Record<string, string> {
  return visitor ? { 'X-FormLogic-Visitor': '1' } : {};
}

/**
 * Which rows of a table a request is about, as the records route reads them: `sort` and `dir`,
 * `q`, and `filter` as a JSON array. Nothing is sent for what was not asked. A filter that takes
 * no value (`empty`, `notEmpty`) is sent without one.
 */
function nativeRowsQuery(params: URLSearchParams, query: Pick<import('./nativeHosting').NativeBrowseQuery, 'sort' | 'q' | 'filters'>): void {
  if (query.sort) { params.set('sort', query.sort.column); params.set('dir', query.sort.dir); }
  if (query.q) params.set('q', query.q);
  if (query.filters?.length) {
    params.set('filter', JSON.stringify(query.filters.map(({ column, op, value }) => op === 'empty' || op === 'notEmpty' ? { column, op } : { column, op, value: value ?? '' })));
  }
}

/** An answer of the form `{data: …}` as its `data`; an error as it came. */
function unwrapData<T>(result: ApiResponse<{ data: T }>): ApiResponse<T> {
  if (result.data === undefined) return { ...result, data: undefined };
  if (result.data === null || typeof result.data !== 'object' || !('data' in result.data)) return { error: 'Invalid response from server', unreadable: true };
  return { data: result.data.data };
}

class ApiClient {
  private baseUrl: string;
  // Track authentication state without storing the token (it's in HttpOnly cookie)
  private _isAuthenticated: boolean = false;
  // Callbacks invoked when a 401 response invalidates the session (Set prevents duplicates)
  private _onSessionExpiredCallbacks: Set<() => void> = new Set();
  // When true (the shared public Demo account), app-runtime writes stay in this browser's IndexedDB
  // instead of hitting the server, EXCEPT when a Demo Form App is linked to a companion SoftN App
  // via an HMAC-verified ephemeral sandbox SQLite copy (`_demoSandboxTokens`).
  private _demoMode: boolean = false;
  private _demoSandboxTokens = new Map<string, string>();
  // Platform-admin ACTING mode: while an admin manages ANOTHER user's account under the
  // /admin/... routes (AdminActingBoundary sets this), owner-scoped endpoints are rewritten
  // onto the server's acting-as mirror (/admin/users/{ownerId}/...), and record-data
  // endpoints are refused before any network call. The authoritative boundary is the
  // backend allowlist (AdminActingAsRoutes) — this is defense in depth + honest UX.
  private _adminActing: { ownerId: string } | null = null;

  constructor(baseUrl: string) {
    this.baseUrl = baseUrl;
  }

  /** Toggle the demo local-overlay (set from the auth store when the Demo account is active). */
  setDemoMode(on: boolean): void {
    this._demoMode = on;
  }

  /** Whether the shared Demo account is active (writes should stay in the browser unless linked to a live sandbox). */
  isDemoMode(): boolean {
    return this._demoMode;
  }

  /** Bind a verified per-visitor Demo sandbox SQLite token for an app slug so the real Form App reads/writes live SQLite. */
  setDemoSandboxToken(appSlug: string, token: string | null): void {
    if (!appSlug) return;
    if (token) this._demoSandboxTokens.set(appSlug, token);
    else this._demoSandboxTokens.delete(appSlug);
  }

  hasDemoSandboxToken(appSlug: string | null | undefined): boolean {
    return !!appSlug && this._demoSandboxTokens.has(appSlug);
  }

  private demoSandboxHeaderFor(endpoint: string): Record<string, string> {
    if (this._demoSandboxTokens.size === 0) return {};
    const m = endpoint.match(/^\/app\/([^/?#]+)(?:\/|\?|$)/);
    if (!m) return {};
    const slug = decodeURIComponent(m[1]);
    const token = this._demoSandboxTokens.get(slug);
    return token ? { 'X-Demo-Sandbox-Token': token } : {};
  }

  /** Enter/leave platform-admin acting mode (AdminActingBoundary mounts/unmounts). */
  setAdminActing(ctx: { ownerId: string } | null): void {
    this._adminActing = ctx;
  }

  /** Whether requests are currently acting on another user's account as a platform admin. */
  isAdminActing(): boolean {
    return this._adminActing !== null;
  }

  static readonly ACTING_BLOCKED_MESSAGE = 'Record data is not visible to platform administrators.';

  /** Route an endpoint for acting mode (see the exported actingRoute — pure and unit-tested). */
  private routeForAdminActing(endpoint: string): { endpoint: string; blocked: boolean } {
    const acting = this._adminActing;
    if (!acting) return { endpoint, blocked: false };
    const routed = actingRoute(endpoint, acting.ownerId);
    if (routed.blocked) {
      logger.warn('Admin acting mode refused an endpoint:', endpoint);
    }
    return routed;
  }

  /**
   * Register a callback to be invoked when a 401 response is received,
   * allowing stores to clear user state. Uses a Set to prevent duplicate registrations.
   */
  onSessionExpired(callback: () => void): void {
    this._onSessionExpiredCallbacks.add(callback);
  }

  removeSessionExpiredCallback(callback: () => void): void {
    this._onSessionExpiredCallbacks.delete(callback);
  }

  /**
   * Handle a 401 response — clear local auth state and notify listeners.
   * Only triggers callbacks if we were previously authenticated,
   * to avoid spurious notifications during login/initialization.
   */
  private handleUnauthorized(generation: number): void {
    // A late denial from a previous account must not expire the current session.
    if (!isSessionGenerationCurrent(generation)) return;
    const wasAuthenticated = this._isAuthenticated;
    this._isAuthenticated = false;
    if (wasAuthenticated && this._onSessionExpiredCallbacks.size > 0) {
      for (const cb of this._onSessionExpiredCallbacks) {
        cb();
      }
    }
  }

  /**
   * Read the CSRF token from the non-HttpOnly cookie set by the server.
   */
  getCsrfToken(): string | null {
    return readCsrfToken();
  }

  /**
   * Mark the client as authenticated (called after successful login/register)
   */
  setAuthenticated(authenticated: boolean): void {
    this._isAuthenticated = authenticated;
  }

  /**
   * Check if user appears to be authenticated
   * Note: This is a client-side hint only. The actual auth check happens server-side via the HttpOnly cookie.
   */
  isAuthenticated(): boolean {
    return this._isAuthenticated;
  }

  async pilotEvent(event: import('./pilotMetrics').PilotEvent) {
    return this.request('/pilot/count', { method: 'POST', body: JSON.stringify({ event }) });
  }

  async workspace<T>(appId: string, data?: Record<string, unknown>) {
    return this.request<T>('/apps/' + encodeURIComponent(appId) + '/workspace', data
      ? { method: 'POST', body: JSON.stringify(data) } : {});
  }

  private async request<T>(
    endpoint: string,
    options: RequestInit = {},
    confirmedAgain = false,
    migrationWaits = 0
  ): Promise<ApiResponse<T>> {
    const generation = currentSessionGeneration();
    const routed = this.routeForAdminActing(endpoint);
    if (routed.blocked) {
      return { error: ApiClient.ACTING_BLOCKED_MESSAGE, status: 403 };
    }
    const url = `${this.baseUrl}${routed.endpoint}`;

    const headers: Record<string, string> = {
      'Content-Type': 'application/json',
      ...(routed.endpoint.startsWith('/admin/') ? adminConfirmationHeaders() : {}),
      ...this.demoSandboxHeaderFor(routed.endpoint),
      ...(options.headers as Record<string, string>),
    };

    // Include CSRF token on state-changing credentialed requests
    const method = (options.method || 'GET').toUpperCase();
    const requestCredentials = options.credentials ?? 'include';
    // Private previews still need the viewer's cookies. A rejected guest token or companion
    // request belongs to the sandbox and cannot expire the host account.
    const sandboxRequest = !!headers['X-Demo-Sandbox-Token'] || /^\/packs\/catalog\/[^/?#]+\/demo\//.test(endpoint);
    const ownsSession = requestCredentials !== 'omit' && !sandboxRequest;
    if (requestCredentials !== 'omit' && ['POST', 'PUT', 'PATCH', 'DELETE'].includes(method)) {
      const csrfToken = this.getCsrfToken();
      if (csrfToken) {
        headers['X-CSRF-Token'] = csrfToken;
      }
    }

    try {
      const response = await fetch(url, {
        ...options,
        headers,
        // Include cookies by default for HttpOnly cookie authentication; honor explicit 'omit'.
        credentials: requestCredentials,
      });
      noteServerRelease(response.headers?.get?.(RELEASE_HEADER));

      let data: T;
      try {
        data = await response.json();
      } catch {
        if (!response.ok) {
          if (response.status === 401 && ownsSession) {
            this.handleUnauthorized(generation);
          }
          return { error: `Server error (${response.status})`, status: response.status };
        }
        return { error: 'Invalid response from server', unreadable: true };
      }

      if (!response.ok) {
        if (response.status === 401 && ownsSession) {
          this.handleUnauthorized(generation);
        }
        const d = data as Record<string, unknown>;
        if (d?.code === ADMIN_CONFIRMATION_REQUIRED && !confirmedAgain && await askForAdminConfirmation()) {
          return this.request<T>(endpoint, options, true);
        }
        // Reading can wait with the server. A page that gave up here showed a signed-in person a
        // 404, and stayed on it after the update had finished. A write is left to the person.
        if (!sandboxRequest && d?.code === MIGRATION_IN_PROGRESS && method === 'GET' && migrationWaits < MIGRATION_WAITS) {
          const seconds = Number(response.headers?.get?.('Retry-After')) || 5;
          await new Promise((done) => setTimeout(done, seconds * 1000));
          return this.request<T>(endpoint, options, confirmedAgain, migrationWaits + 1);
        }
        let message = d?.code === ADMIN_CONFIRMATION_REQUIRED && canAskForAdminConfirmation() ? ADMIN_CONFIRMATION_DECLINED : (d?.message as string) || 'An error occurred';
        // Surface per-field validation errors so failures are actionable rather
        // than a generic "Validation failed".
        if (d?.errors && typeof d.errors === 'object') {
          const fieldMsgs = Object.values(d.errors as Record<string, unknown>).filter((v): v is string => typeof v === 'string');
          if (fieldMsgs.length > 0) message = `${message}: ${fieldMsgs.join('; ')}`;
        }
        const wait = response.status === 429 ? retryAfterSeconds(d?.retryAfter, response.headers?.get?.('Retry-After')) : undefined;
        return { error: message, status: response.status, ...(typeof d?.code === 'string' ? { code: d.code } : {}), ...(wait !== undefined ? { retryAfter: wait } : {}), ...(d && Object.hasOwn(d, 'actor') ? { actor: d.actor } : {}), ...(d?.scriptRan === true ? { scriptRan: true as const } : {}) };
      }

      return { data };
    } catch (error) {
      // Network errors can contain the full request URL, including an ephemeral guest token.
      if (sandboxRequest) return { error: 'Sandbox network error', transportFailure: true };
      logRequestFailure(error);
      return { error: error instanceof Error ? error.message : 'Network error', transportFailure: true };
    }
  }

  /**
   * Like request(), but returns the raw HTTP status + parsed body instead of flattening a non-2xx
   * response to a single `error` string. Used where the caller needs structured fields from an error
   * body (e.g. the 409 {conflict}/{processing} flags on an app submission). Additive: existing
   * endpoints keep using request().
   */
  private async requestWithMeta(
    endpoint: string,
    options: RequestInit = {},
    confirmedAgain = false
  ): Promise<{ ok: boolean; status: number; body: Record<string, unknown> | null; networkError?: string }> {
    const generation = currentSessionGeneration();
    const routed = this.routeForAdminActing(endpoint);
    if (routed.blocked) {
      return { ok: false, status: 403, body: { error: true, message: ApiClient.ACTING_BLOCKED_MESSAGE } };
    }
    const url = `${this.baseUrl}${routed.endpoint}`;
    const headers: Record<string, string> = {
      'Content-Type': 'application/json',
      ...(routed.endpoint.startsWith('/admin/') ? adminConfirmationHeaders() : {}),
      ...this.demoSandboxHeaderFor(routed.endpoint),
      ...(options.headers as Record<string, string>),
    };
    const method = (options.method || 'GET').toUpperCase();
    if (['POST', 'PUT', 'PATCH', 'DELETE'].includes(method)) {
      const csrfToken = this.getCsrfToken();
      if (csrfToken) headers['X-CSRF-Token'] = csrfToken;
    }
    try {
      const response = await fetch(url, { ...options, headers, credentials: 'include' });
      noteServerRelease(response.headers?.get?.(RELEASE_HEADER));
      let body: Record<string, unknown> | null = null;
      try {
        body = (await response.json()) as Record<string, unknown>;
      } catch {
        body = null;
      }
      if (response.status === 401) this.handleUnauthorized(generation);
      if (body?.code === ADMIN_CONFIRMATION_REQUIRED) {
        if (!confirmedAgain && await askForAdminConfirmation()) return this.requestWithMeta(endpoint, options, true);
        if (canAskForAdminConfirmation()) body = { ...body, message: ADMIN_CONFIRMATION_DECLINED };
      }
      return { ok: response.ok, status: response.status, body };
    } catch (error) {
      logRequestFailure(error);
      return { ok: false, status: 0, body: null, networkError: error instanceof Error ? error.message : 'Network error' };
    }
  }

  /**
   * Desktop-AI relay variant of request(): preserves the typed `code` from the standard
   * {error:true, code, message} failure envelope (plan §5.8 taxonomy) so the tunnel client
   * can branch on queue_full_user / ambiguous_desktop / e2e_key_unknown / … honestly.
   */
  private async desktopAiRequest<T>(endpoint: string, options: RequestInit = {}): Promise<DesktopAiApiResponse<T>> {
    const res = await this.requestWithMeta(endpoint, options);
    if (res.ok) return { data: (res.body ?? {}) as T, status: res.status };
    const code = typeof res.body?.code === 'string' ? res.body.code : undefined;
    const message = typeof res.body?.message === 'string' ? res.body.message : res.networkError;
    return {
      error: message ?? `Server error (${res.status})`,
      status: res.status || undefined,
      ...(code ? { code } : {}),
    };
  }

  // Auth endpoints
  async register(email: string, password: string, name?: string, timezone?: string): Promise<ApiResponse<{ user: User }>> {
    const generation = currentSessionGeneration();
    const result = await this.request<{ user: User }>('/auth/register', {
      method: 'POST',
      body: JSON.stringify({ email, password, name, timezone }),
    });
    if (!isSessionGenerationCurrent(generation)) return result.error ? result : { error: AUTH_SESSION_CHANGED };

    if (result.data?.user) {
      this.setAuthenticated(true);
    }

    return result;
  }

  async login(email: string, password: string): Promise<ApiResponse<{ user?: User; mfaRequired?: boolean; mfaToken?: string }>> {
    const generation = currentSessionGeneration();
    // With MFA enabled on an unknown browser, the server answers
    // { mfaRequired, mfaToken } instead of { user } — no session yet.
    const result = await this.request<{ user?: User; mfaRequired?: boolean; mfaToken?: string }>('/auth/login', {
      method: 'POST',
      body: JSON.stringify({ email, password }),
    });
    if (!isSessionGenerationCurrent(generation)) return result.error ? result : { error: AUTH_SESSION_CHANGED };

    if (result.data?.user) {
      this.setAuthenticated(true);
    }

    return result;
  }

  /** Finish a two-step login: the pending token from login() + an authenticator (or recovery) code. */
  async verifyMfa(mfaToken: string, code: string, rememberBrowser: boolean): Promise<ApiResponse<{ user: User }>> {
    const generation = currentSessionGeneration();
    const result = await this.request<{ user: User }>('/auth/mfa/verify', {
      method: 'POST',
      body: JSON.stringify({ mfaToken, code, rememberBrowser }),
    });
    if (!isSessionGenerationCurrent(generation)) return result.error ? result : { error: AUTH_SESSION_CHANGED };
    if (result.data?.user) {
      this.setAuthenticated(true);
    }
    return result;
  }

  // ── MFA management (Settings → Security) ─────────────────────────────────

  async getMfaStatus(): Promise<ApiResponse<{
    enabled: boolean;
    pendingSetup: boolean;
    recoveryCodesRemaining: number;
    trustedBrowsers: Array<{ id: string; label: string; createdAt: string; lastUsedAt: string; expiresAt: string; current: boolean }>;
  }>> {
    return this.request('/auth/mfa');
  }

  /** Start enrollment: a fresh secret + otpauth:// URI to render as a QR. */
  async startMfaSetup(password: string): Promise<ApiResponse<{ secret: string; uri: string }>> {
    return this.request('/auth/mfa/setup', { method: 'POST', body: JSON.stringify({ password }) });
  }

  /** Prove the authenticator works and switch MFA on. Returns the one-time recovery codes. */
  async enableMfa(code: string): Promise<ApiResponse<{ enabled: boolean; recoveryCodes: string[] }>> {
    return this.request('/auth/mfa/enable', { method: 'POST', body: JSON.stringify({ code }) });
  }

  async disableMfa(password: string, code: string): Promise<ApiResponse<{ enabled: boolean }>> {
    return this.request('/auth/mfa/disable', { method: 'POST', body: JSON.stringify({ password, code }) });
  }

  async regenerateMfaRecoveryCodes(code: string): Promise<ApiResponse<{ recoveryCodes: string[] }>> {
    return this.request('/auth/mfa/recovery-codes', { method: 'POST', body: JSON.stringify({ code }) });
  }

  async revokeMfaTrustedBrowser(id: string): Promise<ApiResponse<{ revoked: boolean }>> {
    return this.request(`/auth/mfa/trusted-browsers/${encodeURIComponent(id)}`, { method: 'DELETE' });
  }

  /** Start (or resume) the public no-signup demo — mints a session for the shared "Demo" account. */
  async startDemo(): Promise<ApiResponse<{ user: User }>> {
    const generation = currentSessionGeneration();
    const result = await this.request<{ user: User; seedEpoch?: string | null }>('/demo/start', { method: 'POST' });
    if (!isSessionGenerationCurrent(generation)) return result.error ? result : { error: AUTH_SESSION_CHANGED };
    if (result.data?.user) {
      this.setAuthenticated(true);
      // The seed epoch bumps whenever the shared demo data is regenerated. Purge this browser's
      // local overlay on mismatch — records referencing the replaced dataset would dangle forever
      // ("Record not found" on every linked field).
      await this.syncDemoSeedEpoch(result.data.seedEpoch, generation);
    }
    if (!isSessionGenerationCurrent(generation)) return { error: AUTH_SESSION_CHANGED };
    return result;
  }

  /** Public list of demoable apps (published apps owned by the Demo account). */
  async getDemoApps(): Promise<ApiResponse<{ apps: Array<{ slug: string; name: string; description: string; logoUrl: string | null; icon?: string | null; accent?: string | null; packName?: string; catalogSlug?: string; tags?: string[]; softnAppId?: string | null; softnAppSlug?: string | null; softnAppName?: string | null; companionSoftnPackSlug?: string | null }> }>> {
    return this.request('/demo/apps');
  }

  /** Public list of standalone example forms (published, Demo-owned, not in any app) for the landing showcase. */
  async getDemoForms(): Promise<ApiResponse<{ forms: Array<{ id: string; title: string; description: string; icon?: string | null; hasLogic: boolean }> }>> {
    return this.request('/demo/forms');
  }

  async requestPasswordReset(email: string): Promise<ApiResponse<{ message: string }>> {
    // The reset-link host is resolved server-side from trusted config — we do
    // NOT send it from the client (that would be a reset-poisoning vector).
    return this.request('/auth/forgot-password', {
      method: 'POST',
      body: JSON.stringify({ email }),
    });
  }

  async resetPassword(token: string, password: string): Promise<ApiResponse<{ message: string }>> {
    return this.request('/auth/reset-password', {
      method: 'POST',
      body: JSON.stringify({ token, password }),
    });
  }

  async deleteAccount(password: string): Promise<ApiResponse<{ message: string }>> {
    const generation = currentSessionGeneration();
    const result = await this.request<{ message: string }>('/auth/me', {
      method: 'DELETE',
      body: JSON.stringify({ password }),
    });
    if (!isSessionGenerationCurrent(generation)) return result.error ? result : { error: AUTH_SESSION_CHANGED };
    if (!result.error) this.setAuthenticated(false);
    return result;
  }

  // Download the user's account data (GDPR portability) as a JSON file.
  async downloadMyData(): Promise<void> {
    const generation = currentSessionGeneration();
    const response = await fetch(`${this.baseUrl}/auth/me/export`, { credentials: 'include' });
    if (!response.ok) {
      if (response.status === 401) this.handleUnauthorized(generation);
      throw new Error('Failed to export your data');
    }
    const blob = await response.blob();
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = 'formlogic-my-data.json';
    a.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  }

  /** Download an app form's responses as CSV (server-gated on the export_responses permission). */
  async exportAppResponses(appSlug: string, formId: string, fileLabel: string): Promise<void> {
    const generation = currentSessionGeneration();
    // Raw fetch bypasses request() — enforce the acting-mode boundary explicitly.
    if (this.isAdminActing()) throw new Error(ApiClient.ACTING_BLOCKED_MESSAGE);
    const exportEndpoint = `/app/${encodeURIComponent(appSlug)}/forms/${encodeURIComponent(formId)}/export`;
    const response = await fetch(`${this.baseUrl}${exportEndpoint}`, {
      credentials: 'include',
      headers: this.demoSandboxHeaderFor(exportEndpoint),
    });
    if (!response.ok) {
      if (response.status === 401) this.handleUnauthorized(generation);
      throw new Error(response.status === 403 ? 'You do not have permission to export responses.' : 'Failed to export responses');
    }
    const blob = await response.blob();
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    const safe = (fileLabel || 'form').replace(/[^A-Za-z0-9_-]+/g, '-').replace(/^-+|-+$/g, '') || 'form';
    a.download = `${safe}-responses.csv`;
    a.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  }

  async logout(): Promise<ApiResponse<{ message: string }>> {
    const generation = currentSessionGeneration();
    const result = await this.request<{ message: string }>('/auth/logout', {
      method: 'POST',
    });
    if (!isSessionGenerationCurrent(generation)) return result.error ? result : { error: AUTH_SESSION_CHANGED };
    this.setAuthenticated(false);
    return result;
  }

  /** Compare the server's demo seed epoch to the one this browser last saw; on mismatch, purge
   *  the local demo overlay (its records reference a dataset that no longer exists). */
  private async syncDemoSeedEpoch(epoch: string | null | undefined, generation: number): Promise<void> {
    if (!epoch || !isSessionGenerationCurrent(generation)) return;
    const KEY = 'formlogic-demo-seed-epoch';
    try {
      const prev = localStorage.getItem(KEY);
      if (prev !== null && prev !== epoch) {
        await Promise.all([clearDemoRecords(), clearDemoApps()]);
      }
      if (!isSessionGenerationCurrent(generation)) return;
      localStorage.setItem(KEY, epoch);
    } catch { /* storage unavailable — skip */ }
  }

  async getMe(): Promise<ApiResponse<{ user: User }>> {
    const generation = currentSessionGeneration();
    const result = await this.request<{ user: User; seedEpoch?: string | null }>('/auth/me');
    if (!isSessionGenerationCurrent(generation)) return result.error ? result : { error: AUTH_SESSION_CHANGED };
    // Update auth state based on response
    this.setAuthenticated(!!result.data?.user);
    // Returning demo sessions restore here without ever hitting /demo/start — sync the seed
    // epoch so a reopened tab also drops overlay records from a replaced dataset.
    if (result.data?.user?.isDemo) {
      await this.syncDemoSeedEpoch(result.data.seedEpoch, generation);
    }
    if (!isSessionGenerationCurrent(generation)) return { error: AUTH_SESSION_CHANGED };
    return result;
  }

  async updateProfile(data: Partial<User>): Promise<ApiResponse<{ user: User }>> {
    return this.request('/auth/me', {
      method: 'PUT',
      body: JSON.stringify(data),
    });
  }

  // ── Account backup (Settings → Backup & restore) ──────────────────────────
  // The export zip CONTAINS record data (per-form SQLite + uploads), so acting
  // mode must refuse both directions: /account/* is default-denied by
  // actingRoute, and these raw-fetch methods carry their own explicit guards.

  /**
   * Download the full account backup zip (apps/forms/flows + records + files), sealed when given a
   * passphrase. Returns the upload limit in bytes when this backup is over it, else null.
   */
  async exportAccountBackup(passphrase?: string): Promise<number | null> {
    const generation = currentSessionGeneration();
    if (this.isAdminActing()) throw new Error(ApiClient.ACTING_BLOCKED_MESSAGE);
    const sealing: RequestInit = passphrase
      ? {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', ...(this.getCsrfToken() ? { 'X-CSRF-Token': this.getCsrfToken() as string } : {}) },
          body: JSON.stringify({ passphrase }),
        }
      : {};
    const response = await fetch(`${this.baseUrl}/account/backup/export`, { ...sealing, credentials: 'include' });
    if (!response.ok) {
      if (response.status === 401) this.handleUnauthorized(generation);
      let message = 'Failed to export the backup';
      try { const error = await response.json(); message = error.message || message; } catch { /* non-JSON response */ }
      throw new Error(message);
    }
    const blob = await response.blob();
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `formlogic-backup-${new Date().toISOString().slice(0, 10)}.zip${passphrase ? '.flbk' : ''}`;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
    return Number(response.headers.get('X-Backup-Restore-Limit')) || null;
  }

  /** Restore a backup zip — creates COPIES of everything (never overwrites). */
  async importAccountBackup(file: File, passphrase?: string): Promise<ApiResponse<AccountBackupImportResult>> {
    const generation = currentSessionGeneration();
    if (this.isAdminActing()) return { error: ApiClient.ACTING_BLOCKED_MESSAGE, status: 403 };
    const formData = new FormData();
    formData.append('file', file);
    if (passphrase) formData.append('passphrase', passphrase);
    try {
      const fetchHeaders: Record<string, string> = {};
      const csrfToken = this.getCsrfToken();
      if (csrfToken) fetchHeaders['X-CSRF-Token'] = csrfToken;
      const response = await fetch(`${this.baseUrl}/account/backup/import`, {
        method: 'POST',
        body: formData,
        headers: fetchHeaders,
        credentials: 'include',
      });
      const data = await response.json();
      if (!response.ok) {
        if (response.status === 401) this.handleUnauthorized(generation);
        return { error: data?.message || 'Backup import failed', status: response.status };
      }
      return { data };
    } catch (error) {
      logger.error('Backup import failed:', error);
      return { error: error instanceof Error ? error.message : 'Network error' };
    }
  }

  /** Admin: the structure-only backup manifest for a user (paths + schema, never data). */
  async adminGetBackupManifest(userId: string): Promise<ApiResponse<{ manifest: Record<string, unknown> }>> {
    return this.request(`/admin/users/${encodeURIComponent(userId)}/backup-manifest`);
  }

  /** Admin: the retained scheduled-backup days + the cron heartbeat. */
  async adminListScheduledBackups(): Promise<ApiResponse<{ runs: ScheduledBackupRun[]; lastRun: string | null; lastStatus: ScheduledBackupStatus | null }>> {
    return this.request('/admin/backups');
  }

  /** Admin: run a scheduled-backup pass now (same as the nightly cron). */
  async adminRunScheduledBackup(): Promise<ApiResponse<{ summary: ScheduledBackupStatus & { prunedDays?: string[] } }>> {
    return this.request('/admin/backups/run', { method: 'POST' });
  }

  /** Admin: restore ONE account from a backup day into that user's account (new copies). */
  async adminRestoreScheduledBackup(userId: string, date: string): Promise<ApiResponse<AccountBackupImportResult>> {
    return this.request('/admin/backups/restore', {
      method: 'POST',
      body: JSON.stringify({ userId, date }),
    });
  }

  // ── Recycle bin ────────────────────────────────────────────────────────────
  // Owner-scoped, so acting mode rewrites these onto the admin mirror
  // (names/kinds/counts only — snapshot contents are never downloadable).

  async listTrash(): Promise<ApiResponse<{ items: TrashItem[] }>> {
    return this.request('/trash');
  }

  /** Restore an item (consumes it). Original ids are kept when still free. */
  async restoreTrashItem(id: string): Promise<ApiResponse<{ success: boolean; item: TrashItem; restored: AccountBackupImportResult }>> {
    return this.request(`/trash/${encodeURIComponent(id)}/restore`, { method: 'POST' });
  }

  /** Delete forever. */
  /** `recordsKept`: the item is gone, but its records are in a table something else uses; `message` says so. */
  async purgeTrashItem(id: string): Promise<ApiResponse<{ success: boolean; message?: string; recordsKept?: boolean }>> {
    return this.request(`/trash/${encodeURIComponent(id)}`, { method: 'DELETE' });
  }

  // Form endpoints
  async getForms(options?: { status?: string; limit?: number; offset?: number }): Promise<ApiResponse<{ forms: Form[]; count: number }>> {
    const params = new URLSearchParams();
    if (options?.status) params.set('status', options.status);
    if (options?.limit) params.set('limit', String(options.limit));
    if (options?.offset) params.set('offset', String(options.offset));

    const query = params.toString();
    const server = await this.request<{ forms: Form[]; count: number }>(`/forms${query ? `?${query}` : ''}`);
    if (!this._demoMode || !this._demoLocalForms) return server;
    const local = Array.from(
      new Map(
        this._demoLocalForms.list()
          .filter((form) => !options?.status || form.status === options.status)
          .map((form) => [form.id, form]),
      ).values(),
    );
    // Local demo forms are a prefix of the combined catalogue, so expose them
    // only on the first page. Repeating the overlay on every server page made a
    // single browser-created form appear once per page on larger demo accounts.
    const localForPage = (options?.offset ?? 0) === 0 ? local : [];
    return {
      ...server,
      // A browser-created demo form is a complete, usable local result. Do not
      // surface the shared API's transient error as a failed load when that
      // fallback succeeded—the caller would otherwise show a scary error toast
      // while rendering the local form correctly.
      error: localForPage.length > 0 ? undefined : server.error,
      data: {
        forms: [...localForPage, ...(server.data?.forms ?? [])],
        count: local.length + (server.data?.count ?? server.data?.forms.length ?? 0),
      },
    };
  }

  // Demo-local FORM access, registered by formStore at module init (a direct import
  // here would be circular: formStore imports api). Demo-created forms live ONLY in
  // the store's per-browser state — this bridge lets every page that reads through
  // the api (custom-screen Studio /forms/:id/screen/edit, Play /forms/:id/screen, …)
  // view AND edit them in the demo instead of 404ing against a server that has
  // never heard of the form.
  private _demoLocalForms: {
    list: () => Form[];
    get: (id: string) => Form | undefined;
    update: (id: string, updates: Partial<Form>) => Promise<Form | undefined>;
  } | null = null;

  registerDemoLocalForms(resolver: {
    list: () => Form[];
    get: (id: string) => Form | undefined;
    update: (id: string, updates: Partial<Form>) => Promise<Form | undefined>;
  }): void {
    this._demoLocalForms = resolver;
  }

  async getForm(id: string): Promise<ApiResponse<{ form: Form }>> {
    if (this._demoMode && isDemoLocalId(id) && this._demoLocalForms) {
      const form = this._demoLocalForms.get(id);
      return form
        ? { data: { form } }
        : { error: 'This demo form was not found in this browser (demo forms are never saved to the server).', status: 404 };
    }
    return this.request(`/forms/${seg(id)}`);
  }

  async createForm(data: Partial<Form>): Promise<ApiResponse<{ form: Form }>> {
    if (this._demoMode && isDemoLocalId(data.id) && this._demoLocalForms) {
      const form = this._demoLocalForms.get(data.id as string);
      return form
        ? { data: { form } }
        : { error: 'This demo form was not found in this browser.', status: 404 };
    }
    return this.request('/forms', {
      method: 'POST',
      body: JSON.stringify(data),
    });
  }

  async updateForm(id: string, data: Partial<Form>): Promise<ApiResponse<{ form: Form }>> {
    // Demo-local form: the write lands in the store (persisted per browser), so the
    // Studio's save works in the demo — the server stays untouched and read-only.
    if (this._demoMode && isDemoLocalId(id) && this._demoLocalForms) {
      const form = await this._demoLocalForms.update(id, data);
      return form
        ? { data: { form } }
        : { error: 'This demo form was not found in this browser (demo forms are never saved to the server).', status: 404 };
    }
    return this.request(`/forms/${seg(id)}`, {
      method: 'PUT',
      body: JSON.stringify(data),
    });
  }

  /** PUT /api/forms/{id} with the raw status/body preserved — used where typed
   *  error codes (409 encryption_enabling / manifest_required) must survive to the
   *  caller, and where the optional E2EE `encryptionSchema` rides along so fields,
   *  status and the signed schema land in ONE transaction (atomic private publish). */
  async updateFormWithMeta(
    id: string,
    data: Partial<Form> & { encryptionSchema?: PublishSchemaPayload },
  ): Promise<{ ok: boolean; status: number; body: Record<string, unknown> | null }> {
    return this.requestWithMeta(`/forms/${seg(id)}`, {
      method: 'PUT',
      body: JSON.stringify(data),
    });
  }

  /** `withoutCopy`: only after the recycle bin refused one (`bin_unavailable`) and the person chose to go on. */
  async deleteForm(id: string, opts: { withoutCopy?: boolean } = {}): Promise<ApiResponse<{ success: boolean; trashed?: boolean }>> {
    return this.request(`/forms/${seg(id)}${opts.withoutCopy ? '?withoutCopy=1' : ''}`, {
      method: 'DELETE',
    });
  }

  async duplicateForm(id: string): Promise<ApiResponse<{ form: Form }>> {
    return this.request(`/forms/${seg(id)}/duplicate`, {
      method: 'POST',
    });
  }

  // Public form endpoint (for form submission)
  async getPublicForm(id: string): Promise<ApiResponse<{ form: Form }>> {
    return this.request(`/public/forms/${seg(id)}`);
  }

  /** Public, opt-in records for a custom screen's leaderboard (answers only). */
  async getScreenRecords(id: string, opts?: { limit?: number }): Promise<ApiResponse<{ records: Array<{ id: string; answers: Record<string, unknown>; submittedAt: string }> }>> {
    return this.request(`/public/forms/${seg(id)}/screen-records${opts?.limit ? `?limit=${opts.limit}` : ''}`);
  }

  // Response endpoints
  async getResponses(
    formId: string,
    options?: { status?: string; from?: string; to?: string; limit?: number; offset?: number; answersEq?: Record<string, string>; answersPhoneEq?: Record<string, string>; answersGte?: Record<string, string>; answersLte?: Record<string, string> }
  ): Promise<ApiResponse<{ responses: FormResponse[]; count: number }>> {
    const params = new URLSearchParams();
    if (options?.status) params.set('status', options.status);
    if (options?.from) params.set('from', options.from);
    if (options?.to) params.set('to', options.to);
    if (options?.limit) params.set('limit', String(options.limit));
    if (options?.offset) params.set('offset', String(options.offset));
    // Server-side equality lookups (audit AOK-FLOW-001).
    for (const [field, value] of Object.entries(options?.answersEq ?? {})) {
      params.set(`answers.${field}`, value);
    }
    // Phone-normalized lookups (flow filter op phone_eq): digits-suffix match in the DB.
    for (const [field, value] of Object.entries(options?.answersPhoneEq ?? {})) {
      params.set(`answersPhone.${field}`, value);
    }
    // Range bounds (flow filter ops gte/lte): filtered server-side BEFORE the limit.
    for (const [field, value] of Object.entries(options?.answersGte ?? {})) {
      params.set(`answersGte.${field}`, value);
    }
    for (const [field, value] of Object.entries(options?.answersLte ?? {})) {
      params.set(`answersLte.${field}`, value);
    }

    // Demo-local form (created in-browser by the demo account, id prefixed demolocal_):
    // the server has never heard of it, so its records live in the demo overlay only.
    // This is what lets a demo visitor's custom screen call records() and see real data.
    if (this._demoMode && isDemoLocalId(formId)) {
      const local = await getDemoRecords(formId);
      const rows = local.slice(0, Math.max(1, options?.limit ?? local.length)) as unknown as FormResponse[];
      return { data: { responses: rows, count: local.length } };
    }

    const query = params.toString();
    return this.request(`/forms/${seg(formId)}/responses${query ? `?${query}` : ''}`);
  }

  async getResponse(formId: string, responseId: string): Promise<ApiResponse<{ response: FormResponse }>> {
    if (this._demoMode && isDemoLocalId(formId)) {
      const response = await getDemoRecord(formId, responseId);
      return response
        ? { data: { response: response as unknown as FormResponse } }
        : { error: 'Record not found', status: 404 };
    }
    return this.request(`/forms/${seg(formId)}/responses/${seg(responseId)}`);
  }

  async submitResponse(formId: string, data: { answers: Record<string, unknown>; completionTime?: number; idempotencyKey?: string; flowRunId?: string }): Promise<ApiResponse<{ response: FormResponse }>> {
    // Demo-local form: store the submission in the demo overlay (never the server) —
    // the mirror of the getResponses branch above, so demo custom screens can submit.
    if (this._demoMode && isDemoLocalId(formId)) {
      const rec = await addDemoRecord(formId, data.answers);
      return { data: { response: rec as unknown as FormResponse } };
    }
    // Stamp a stable idempotency key so a replayed submission (Workbox background-sync replaying a
    // request up to 24h later, or a manual retry after a dropped ack) returns the SAME response
    // instead of creating a duplicate row — same one-line pattern as createAppResponse/
    // createAppResponseResult above. The key rides in the same JSON body Workbox captures + replays,
    // so a replay of this exact request is byte-identical and hits the server's dedup by design.
    const body = data.idempotencyKey == null ? { ...data, idempotencyKey: newIdempotencyKey() } : data;
    return this.request(`/forms/${seg(formId)}/responses`, {
      method: 'POST',
      body: JSON.stringify(body),
    });
  }

  /** Record a form "start" (first interaction) for the analytics funnel. Fire-and-forget. */
  async recordFormStart(formId: string): Promise<void> {
    if (this.isAdminActing()) return; // never pollute an owner's analytics funnel
    try {
      const csrfToken = this.getCsrfToken();
      await fetch(`${this.baseUrl}/forms/${seg(formId)}/start`, {
        method: 'POST',
        credentials: 'include',
        ...(csrfToken ? { headers: { 'X-CSRF-Token': csrfToken } } : {}),
      });
    } catch { /* best-effort: never block the fill on an analytics ping */ }
  }

  // --- Billing (pay-as-you-go cloud months via PayPal) ---
  async getBillingStatus(): Promise<ApiResponse<BillingStatus>> {
    return this.request('/billing');
  }
  async createPaypalOrder(months: number): Promise<ApiResponse<{ orderId: string }>> {
    return this.request('/billing/orders', { method: 'POST', body: JSON.stringify({ months }) });
  }
  async capturePaypalOrder(orderId: string): Promise<ApiResponse<{ cloudUntil: string | null; active: boolean; monthsAdded?: number; alreadyProcessed?: boolean; processing?: boolean; message?: string }>> {
    return this.request(`/billing/orders/${encodeURIComponent(orderId)}/capture`, { method: 'POST' });
  }

  async updateResponse(formId: string, responseId: string, data: Partial<FormResponse>): Promise<ApiResponse<{ response: FormResponse }>> {
    if (this._demoMode && isDemoLocalId(formId)) {
      const existing = await getDemoRecord(formId, responseId);
      if (!existing) return { error: 'Record not found', status: 404 };
      const response = await updateDemoRecord(
        formId,
        responseId,
        data.answers ?? existing.answers,
        data.status,
      );
      return response
        ? { data: { response: response as unknown as FormResponse } }
        : { error: 'Record not found', status: 404 };
    }
    return this.request(`/forms/${seg(formId)}/responses/${seg(responseId)}`, {
      method: 'PUT',
      body: JSON.stringify(data),
    });
  }

  async deleteResponse(formId: string, responseId: string): Promise<ApiResponse<{ success: boolean }>> {
    if (this._demoMode && isDemoLocalId(formId)) {
      const response = await getDemoRecord(formId, responseId);
      if (!response) return { error: 'Record not found', status: 404 };
      await deleteDemoRecord(formId, responseId);
      return { data: { success: true } };
    }
    return this.request(`/forms/${seg(formId)}/responses/${seg(responseId)}`, {
      method: 'DELETE',
    });
  }

  // --- E2EE private forms (docs/E2EE_PRIVATE_FORMS_PLAN.md) ---
  // All of these are owner-only surfaces: refused outright in admin acting-as mode and
  // unavailable in the demo account (D9 / §9.2). They use requestWithMeta so typed
  // error codes (vault_version_conflict 409, private_enable_blocked, revision_conflict)
  // survive to the caller. Success bodies are wrapped in {data: …} and error bodies
  // are {error:true, message, code, details?} — the backend's canonical envelope.

  private privateFormsBlocked(): string | null {
    if (this.isAdminActing()) return ApiClient.ACTING_BLOCKED_MESSAGE;
    if (this._demoMode) return 'Private forms are not available in the demo.';
    return null;
  }

  /** GET /api/vault — the caller's wrapped vault, or null when none exists yet. */
  async getVault(): Promise<ApiResponse<{ vault: VaultWire | null }>> {
    const blocked = this.privateFormsBlocked();
    if (blocked) return { error: blocked, status: 403 };
    const res = await this.requestWithMeta('/vault');
    // Retain compatibility with older servers, but do not mask a missing route.
    if (res.status === 404 && res.body?.code === 'vault_not_found') return { data: { vault: null } };
    if (!res.ok) {
      return { error: (res.body?.message as string) ?? `Server error (${res.status})`, status: res.status };
    }
    const vault = (res.body?.data as { vault?: VaultWire } | undefined)?.vault ?? null;
    return { data: { vault } };
  }

  /** PUT /api/vault — create-only (409 vault_exists). Body = the vault fields at root. */
  async createVault(vault: VaultWire): Promise<{ ok: boolean; status: number; body: Record<string, unknown> | null }> {
    const blocked = this.privateFormsBlocked();
    if (blocked) return { ok: false, status: 403, body: { error: true, message: blocked } };
    return this.requestWithMeta('/vault', { method: 'PUT', body: JSON.stringify(vault) });
  }

  /** POST /api/vault/change-passphrase — rewrap-only, version-checked (409 on stale).
   *  Also the recovery-rewrap path: the rewrap payload is identical either way. */
  async changeVaultPassphrase(
    expectedVersion: number,
    rewrap: Pick<VaultWire, 'kdf' | 'kdfSalt' | 'kdfMemlimit' | 'kdfOpslimit' | 'wrappedUmk'>,
  ): Promise<{ ok: boolean; status: number; body: Record<string, unknown> | null }> {
    const blocked = this.privateFormsBlocked();
    if (blocked) return { ok: false, status: 403, body: { error: true, message: blocked } };
    return this.requestWithMeta('/vault/change-passphrase', {
      method: 'POST',
      body: JSON.stringify({ expectedVersion, ...rewrap }),
    });
  }

  /** POST /api/forms/{id}/encryption — atomic §9.1 enable with the client-computed key set. */
  async enableFormEncryption(formId: string, payload: EnableEncryptionPayload): Promise<{ ok: boolean; status: number; body: Record<string, unknown> | null }> {
    const blocked = this.privateFormsBlocked();
    if (blocked) return { ok: false, status: 403, body: { error: true, message: blocked } };
    return this.requestWithMeta(`/forms/${seg(formId)}/encryption`, { method: 'POST', body: JSON.stringify(payload) });
  }

  /** GET /api/forms/{id}/encryption — owner state: grant + ingestion keys + manifest rows. */
  async getFormEncryptionState(formId: string): Promise<ApiResponse<FormEncryptionStateWire>> {
    const blocked = this.privateFormsBlocked();
    if (blocked) return { error: blocked, status: 403 };
    const res = await this.requestWithMeta(`/forms/${seg(formId)}/encryption`);
    if (!res.ok) {
      return { error: (res.body?.message as string) ?? `Server error (${res.status})`, status: res.status };
    }
    return { data: (res.body?.data ?? {}) as FormEncryptionStateWire };
  }

  /** POST /api/forms/{id}/encryption/schema — cut a new schema version + signed manifest on field publish. */
  async publishFormSchemaVersion(formId: string, payload: PublishSchemaPayload): Promise<{ ok: boolean; status: number; body: Record<string, unknown> | null }> {
    const blocked = this.privateFormsBlocked();
    if (blocked) return { ok: false, status: 403, body: { error: true, message: blocked } };
    return this.requestWithMeta(`/forms/${seg(formId)}/encryption/schema`, { method: 'POST', body: JSON.stringify(payload) });
  }

  // --- Encrypted data nodes (docs/FORMLOGIC_DATA_NODES.md §11) ---

  /** GET /api/data-nodes — this owner's enrolled desktop data nodes. */
  async getDataNodes(): Promise<ApiResponse<{ nodes: import('../types/dataPlacement').DataNodeWire[] }>> {
    const res = await this.requestWithMeta('/data-nodes');
    if (!res.ok) {
      return { error: (res.body?.message as string) ?? `Server error (${res.status})`, status: res.status };
    }
    return { data: (res.body?.data ?? { nodes: [] }) as { nodes: import('../types/dataPlacement').DataNodeWire[] } };
  }

  /** POST /api/data-nodes/{id}/approve — store the owner-signed flnodecert:1. */
  async approveDataNode(nodeId: string, certificate: Record<string, unknown>): Promise<{ ok: boolean; status: number; body: Record<string, unknown> | null }> {
    return this.requestWithMeta(`/data-nodes/${seg(nodeId)}/approve`, {
      method: 'POST',
      body: JSON.stringify({ certificate }),
    });
  }

  /** DELETE /api/data-nodes/{id} — revoke node authority (credentials/data are separate actions). */
  async revokeDataNode(nodeId: string): Promise<{ ok: boolean; status: number; body: Record<string, unknown> | null }> {
    return this.requestWithMeta(`/data-nodes/${seg(nodeId)}`, { method: 'DELETE' });
  }

  /** POST /api/data-nodes/backup-link — send a linked computer's backup plugin a one-time code. */
  async startBackupLink(connectionId: string): Promise<{ ok: boolean; status: number; body: Record<string, unknown> | null }> {
    return this.requestWithMeta('/data-nodes/backup-link', { method: 'POST', body: JSON.stringify({ connectionId }) });
  }

  /** POST /api/desktop-links/codes: a one-time code to link an OAIY server, AI only unless asked. */
  async createDesktopLinkCode(input: { scope: 'ai' | 'all'; deviceName?: string }): Promise<ApiResponse<DesktopLinkCode>> {
    const res = await this.requestWithMeta('/desktop-links/codes', { method: 'POST', body: JSON.stringify(input) });
    if (!res.ok) return { error: (res.body?.message as string) ?? `Server error (${res.status})`, status: res.status, code: res.body?.code as string | undefined };
    return { data: res.body?.data as DesktopLinkCode };
  }

  /** GET /api/desktop-links/codes/{id}: how a link code is getting on. */
  async getDesktopLinkCode(id: string): Promise<ApiResponse<DesktopLinkStatus>> {
    const res = await this.requestWithMeta(`/desktop-links/codes/${seg(id)}`);
    if (!res.ok) return { error: (res.body?.message as string) ?? `Server error (${res.status})`, status: res.status };
    return { data: res.body?.data as DesktopLinkStatus };
  }

  /** DELETE /api/desktop-links/codes/{id}: withdraw a code no server has used yet (409 `desktop_link_used` once one has). */
  async withdrawDesktopLinkCode(id: string): Promise<ApiResponse<{ status: 'withdrawn' }>> {
    const res = await this.requestWithMeta(`/desktop-links/codes/${seg(id)}`, { method: 'DELETE' });
    if (!res.ok) return { error: (res.body?.message as string) ?? `Server error (${res.status})`, status: res.status, code: res.body?.code as string | undefined };
    return { data: res.body?.data as { status: 'withdrawn' } };
  }

  /** GET /api/data-nodes/backup-link/{id} — how that code is getting on. */
  async getBackupLink(id: string): Promise<ApiResponse<import('../types/dataPlacement').BackupLinkStatus>> {
    const res = await this.requestWithMeta(`/data-nodes/backup-link/${seg(id)}`);
    if (!res.ok) {
      return { error: (res.body?.message as string) ?? `Server error (${res.status})`, status: res.status };
    }
    return { data: res.body?.data as import('../types/dataPlacement').BackupLinkStatus };
  }

  /** DELETE /api/data-nodes/{id}/record — remove a REVOKED node's record.
   *  Separate from revoking: the server refuses a node that still holds
   *  authority, so this can only ever tidy up one that is already dead. */
  async forgetDataNode(nodeId: string): Promise<{ ok: boolean; status: number; body: Record<string, unknown> | null }> {
    return this.requestWithMeta(`/data-nodes/${seg(nodeId)}/record`, { method: 'DELETE' });
  }

  /** GET /api/forms/{id}/data-placement — signed placement state for a Private form. */
  async getDataPlacement(formId: string): Promise<ApiResponse<import('../types/dataPlacement').DataPlacementState>> {
    const res = await this.requestWithMeta(`/forms/${seg(formId)}/data-placement`);
    if (!res.ok) {
      return { error: (res.body?.message as string) ?? `Server error (${res.status})`, status: res.status };
    }
    return { data: (res.body?.data ?? {}) as import('../types/dataPlacement').DataPlacementState };
  }

  /** PUT /api/forms/{id}/data-placement — the owner-signed epoch-1 baseline (CAS). */
  async putDataPlacement(formId: string, manifest: Record<string, unknown>): Promise<{ ok: boolean; status: number; body: Record<string, unknown> | null }> {
    return this.requestWithMeta(`/forms/${seg(formId)}/data-placement`, {
      method: 'PUT',
      body: JSON.stringify({ manifest }),
    });
  }

  /** POST /api/forms/{id}/responses with {envelope} — the only private-mode create shape (§6). */
  async submitEncryptedResponse(formId: string, envelope: ResponseEnvelope, idempotencyKey?: string): Promise<{ ok: boolean; status: number; body: Record<string, unknown> | null }> {
    const res = await this.requestWithMeta(`/forms/${seg(formId)}/responses`, {
      method: 'POST',
      body: JSON.stringify({ envelope, idempotencyKey: idempotencyKey ?? newIdempotencyKey() }),
    });
    // A 2xx that is not FormLogic's JSON stored nothing and was answered, so nothing was queued
    // either: not accepted, and the person keeps their answers to send again.
    if (res.ok && !isFormLogicReply(res.body)) return { ok: false, status: res.status, body: { message: NOT_FORMLOGIC_REPLY } };
    return res;
  }

  /** PUT /api/forms/{id}/responses/{id} with {envelope, expectedRev} — atomic rev CAS (§6). */
  async updateEncryptedResponse(formId: string, responseId: string, envelope: ResponseEnvelope, expectedRev: number, idempotencyKey?: string): Promise<{ ok: boolean; status: number; body: Record<string, unknown> | null }> {
    const blocked = this.privateFormsBlocked();
    if (blocked) return { ok: false, status: 403, body: { error: true, message: blocked } };
    return this.requestWithMeta(`/forms/${seg(formId)}/responses/${seg(responseId)}`, {
      method: 'PUT',
      body: JSON.stringify({ envelope, expectedRev, idempotencyKey: idempotencyKey ?? newIdempotencyKey() }),
    });
  }

  // Re-run the form's logic script against a stored response
  async recomputeResponse(formId: string, responseId: string): Promise<ApiResponse<{ success: boolean; computed?: Record<string, unknown>; status?: string; tags?: string[]; error?: string }>> {
    return this.request(`/forms/${seg(formId)}/responses/${seg(responseId)}/recompute`, {
      method: 'POST',
    });
  }

  // Analytics
  async getDashboardActivity(formIds: string[], tzOffsetMinutes: number, signal?: AbortSignal): Promise<ApiResponse<{
    activity: Record<string, Pick<FormAnalytics, 'totalResponses' | 'lastResponseAt' | 'responsesByDate'>>;
  }>> {
    const query = new URLSearchParams({ tzOffsetMinutes: String(tzOffsetMinutes) });
    for (const id of formIds) query.append('ids[]', id);
    return this.request(`/dashboard/activity?${query}`, { signal });
  }

  // tzOffsetMinutes: the viewer's local timezone expressed as minutes AHEAD of UTC (e.g.
  // AEST/UTC+10 = +600, US Eastern EST/UTC-5 = -300), so the server can bucket
  // "Responses over time" by the viewer's local calendar day instead of UTC. Optional —
  // omitting it (or passing undefined) preserves the exact pre-existing UTC-bucketed behavior.
  async getFormAnalytics(formId: string, tzOffsetMinutes?: number): Promise<ApiResponse<{ analytics: FormAnalytics }>> {
    const query = tzOffsetMinutes === undefined ? '' : `?tzOffsetMinutes=${encodeURIComponent(tzOffsetMinutes)}`;
    return this.request(`/forms/${seg(formId)}/analytics${query}`);
  }

  // Export. A Blob of the bytes as sent: `response.text()` would drop the BOM the server writes,
  // and without it Excel reads the file in the local code page and garbles every accent.
  async exportResponses(formId: string): Promise<Blob> {
    const generation = currentSessionGeneration();
    // Raw fetch bypasses request() — enforce the acting-mode boundary explicitly.
    if (this.isAdminActing()) throw new Error(ApiClient.ACTING_BLOCKED_MESSAGE);
    const url = `${this.baseUrl}/forms/${seg(formId)}/responses/export`;
    const response = await fetch(url, { credentials: 'include' });

    if (!response.ok) {
      if (response.status === 401) this.handleUnauthorized(generation);
      const errorText = await response.text();
      throw new Error(errorText || 'Failed to export responses');
    }

    return response.blob();
  }

  // Download SQLite database file
  async downloadSqlite(formId: string, filename: string): Promise<void> {
    const generation = currentSessionGeneration();
    // Raw fetch bypasses request() — enforce the acting-mode boundary explicitly.
    if (this.isAdminActing()) throw new Error(ApiClient.ACTING_BLOCKED_MESSAGE);
    const url = `${this.baseUrl}/forms/${seg(formId)}/export/sqlite`;
    const response = await fetch(url, { credentials: 'include' });

    if (!response.ok) {
      if (response.status === 401) this.handleUnauthorized(generation);
      let message = 'Failed to download SQLite database';
      try { const error = await response.json(); message = error.message || message; } catch { /* non-JSON response */ }
      throw new Error(message);
    }

    const blob = await response.blob();
    const downloadUrl = window.URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = downloadUrl;
    link.download = `${filename}.sqlite`;
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    setTimeout(() => window.URL.revokeObjectURL(downloadUrl), 1000);
  }

  // Download JSON export
  async downloadJson(formId: string, filename: string): Promise<void> {
    const generation = currentSessionGeneration();
    // Raw fetch bypasses request() — enforce the acting-mode boundary explicitly.
    if (this.isAdminActing()) throw new Error(ApiClient.ACTING_BLOCKED_MESSAGE);
    const url = `${this.baseUrl}/forms/${seg(formId)}/export/json`;
    const response = await fetch(url, { credentials: 'include' });

    if (!response.ok) {
      if (response.status === 401) this.handleUnauthorized(generation);
      let message = 'Failed to download JSON export';
      try { const error = await response.json(); message = error.message || message; } catch { /* non-JSON response */ }
      throw new Error(message);
    }

    const blob = await response.blob();
    const downloadUrl = window.URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = downloadUrl;
    link.download = `${filename}-export.json`;
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    setTimeout(() => window.URL.revokeObjectURL(downloadUrl), 1000);
  }

  // Health check
  async healthCheck(): Promise<ApiResponse<{ status: string; timestamp: string; plans?: PlatformPlans; betaMode?: boolean; demoEnabled?: boolean; /** E2EE Private Forms beta flag (plan D9); absent on servers that predate it. */ privateForms?: boolean; emailConfigured?: boolean; supportEmail?: string; maintenanceMode?: boolean; maintenanceMessage?: string | null }>> {
    return this.request('/health');
  }

  /** Public rotating hero headlines for the landing page (backend/resources/landing-hero.json). */
  async getLandingHero(): Promise<ApiResponse<{ intervalMs?: number; slides?: Array<{ pre?: string; em?: string; post?: string }> }>> {
    return this.request('/landing/hero');
  }

  /**
   * Authenticated deep health ("Doctor"). Returns the body even on 503 (degraded) so the UI can
   * render the failing checks. Null on auth failure / network error.
   */
  async getDeepHealth(): Promise<DeepHealth | null> {
    const generation = currentSessionGeneration();
    try {
      const res = await fetch(`${this.baseUrl}/health/deep`, { credentials: 'include' });
      if (res.status === 401) { this.handleUnauthorized(generation); return null; }
      // A degraded health report intentionally returns 503. Other error bodies
      // (e.g. a 403 message) are not reports and must not crash the diagnostics UI.
      if (!res.ok && res.status !== 503) return null;
      const report = await res.json();
      if (!report || !['ok', 'degraded'].includes(report.status)
        || !report.checks || typeof report.checks !== 'object' || Array.isArray(report.checks)
        || !Object.values(report.checks).every(check => check && typeof check === 'object'
          && 'ok' in check && typeof check.ok === 'boolean'
          && 'detail' in check && typeof check.detail === 'string')) return null;
      return report;
    } catch {
      return null;
    }
  }

  // AI endpoints
  async getAIStatus(): Promise<ApiResponse<AIStatus>> {
    return this.request('/ai/status');
  }

  async generateFormFromPrompt(
    prompt: string,
    existingFields?: Array<{ id: string; label: string; type: string; required?: boolean }>,
    existingScript?: string,
  ): Promise<ApiResponse<AIFormGenerationResult>> {
    // existingFields/existingScript make this an EDIT of the current form (the AI modifies it,
    // preserving field ids) rather than a from-scratch generation.
    return this.request('/ai/generate-form', {
      method: 'POST',
      body: JSON.stringify({ prompt, existingFields, existingScript }),
    });
  }

  /** AI App Builder: turn a prompt (+ optional reference image data URL) into a multi-form app plan. */
  async generateAppPlan(prompt: string, maxForms = 6, image?: string): Promise<ApiResponse<{ data: import('./ai-app-builder/types').AppPlan }>> {
    return this.request('/ai/generate-app-plan', {
      method: 'POST',
      body: JSON.stringify({ prompt, maxForms, image }),
    });
  }

  /** Generate a custom screen — preferred result is a multi-file TSX project (`files`); legacy
   *  models may return the html/css/js triple. Pass appForms for an APP HOME (multi-form SDK). */
  async generateScreen(
    prompt: string,
    fields?: Array<{ id: string; label: string; type: string }>,
    existing?: string,
    appForms?: Array<{ formId: string; title: string; fields: unknown[] }>,
    screenType?: 'section' | 'record',
  ): Promise<ApiResponse<{ data: { html: string; css: string; js: string; files?: Array<{ path: string; content: string }> } }>> {
    return this.request('/ai/generate-screen', {
      method: 'POST',
      body: JSON.stringify({ prompt, fields, existing, appForms, screenType }),
    });
  }

  async generateFormFromFile(file: File, prompt?: string): Promise<ApiResponse<AIFormGenerationResult>> {
    const generation = currentSessionGeneration();
    const url = `${this.baseUrl}/ai/generate-form-from-file`;
    const formData = new FormData();
    formData.append('file', file);
    if (prompt) {
      formData.append('prompt', prompt);
    }

    try {
      const fetchHeaders: Record<string, string> = {};
      const csrfToken = this.getCsrfToken();
      if (csrfToken) {
        fetchHeaders['X-CSRF-Token'] = csrfToken;
      }

      const response = await fetch(url, {
        method: 'POST',
        body: formData,
        headers: fetchHeaders,
        // Include cookies for HttpOnly cookie authentication
        credentials: 'include',
      });

      const data = await response.json();

      if (!response.ok) {
        if (response.status === 401) {
          this.handleUnauthorized(generation);
        }
        // The backend's `error` field is a boolean flag (true), never the message;
        // `data.error ||` short-circuited to `true`, surfacing a useless boolean to
        // the user. Read the human-readable message like the other multipart calls.
        return { error: data.message || 'An error occurred' };
      }

      return { data };
    } catch (error) {
      logRequestFailure(error);
      return { error: error instanceof Error ? error.message : 'Network error' };
    }
  }

  async generateScript(prompt: string, fields: FormField[], example?: string): Promise<ApiResponse<AIScriptGenerationResult>> {
    return this.request('/ai/generate-script', {
      method: 'POST',
      // `example` is a field-grounded starter script the AI uses as a reference for
      // the correct API shape + this form's real field IDs.
      body: JSON.stringify({ prompt, fields, example }),
    });
  }

  async improveScript(script: string, prompt: string, fields: FormField[]): Promise<ApiResponse<AIScriptGenerationResult>> {
    return this.request('/ai/improve-script', {
      method: 'POST',
      body: JSON.stringify({ script, prompt, fields }),
    });
  }

  /**
   * Run an onSubmit script against sample answers WITHOUT persisting (auth +
   * form ownership required). Powers the ScriptEditor "Test" button.
   */
  async testScript(
    formId: string,
    script: string,
    answers: Record<string, unknown>
  ): Promise<ApiResponse<{ result: ScriptTestResult }>> {
    return this.request(`/forms/${seg(formId)}/script/test`, {
      method: 'POST',
      body: JSON.stringify({ script, answers }),
    });
  }

  /** How many responses hold a value for a field — powers the builder's delete-field warning. */
  async getFieldUsage(formId: string, fieldId: string): Promise<ApiResponse<{ fieldId: string; responsesWithValue: number }>> {
    return this.request(`/forms/${seg(formId)}/fields/${encodeURIComponent(fieldId)}/usage`);
  }

  /** Permanently remove a DELETED field's data from every response (post-structure-save step). */
  async purgeFieldData(formId: string, fieldId: string): Promise<ApiResponse<{ purged: number }>> {
    return this.request(`/forms/${seg(formId)}/fields/${encodeURIComponent(fieldId)}/purge-data`, { method: 'POST' });
  }

  // App Admin endpoints
  async composeApps(appId: string, input: { sourceAppId: string; formIds?: string[]; moveAutomation?: boolean; approvedConnectorGrants?: string[] }): Promise<ApiResponse<{ appId: string; addedFormIds: string[]; sharedFormIds: string[]; movedFlows: number; automationMoved: boolean }>> {
    return this.request(`/apps/${encodeURIComponent(appId)}/compose`, { method: 'POST', body: JSON.stringify(input) });
  }

  /**
   * What the apps list shows beside each of the caller's own apps: its installed version, who can
   * use it, its database's size and its connected domain. Cheap by contract (no row counts), and
   * absent on a server from before it: the list then shows what the apps themselves say.
   */
  async getAppsSummary(signal?: AbortSignal): Promise<ApiResponse<{ apps: Record<string, AppSummary> }>> {
    if (this._demoMode) return { data: { apps: {} } };
    return this.request('/apps/summary', { signal });
  }

  async getApps(): Promise<ApiResponse<{ apps: AppListItem[]; count: number }>> {
    const server = await this.request<{ apps: AppListItem[]; count: number }>('/apps');
    if (!this._demoMode) return server;
    const local = (await listDemoApps()).map((stored) => stored.app as AppListItem);
    return {
      ...server,
      data: {
        apps: [...local, ...(server.data?.apps ?? [])],
        count: local.length + (server.data?.count ?? server.data?.apps.length ?? 0),
      },
    };
  }

  /**
   * All of the caller's apps (owner + member, same visibility as getApps) WITH their attached
   * forms in ONE round trip — the batched replacement for the per-app getAppForms fan-out that
   * powers "in <app>" share badges and the companion picker's form lists.
   */
  async getAppsFormUsage(): Promise<ApiResponse<{ apps: AppFormUsageApp[] }>> {
    const server = await this.request<{ apps: AppFormUsageApp[] }>('/apps/form-usage');
    if (!this._demoMode) return server;
    const local = await listDemoAppsFormUsage();
    return { ...server, data: { apps: [...local, ...(server.data?.apps ?? [])] } };
  }

  /**
   * The caller-owned apps that contain this form (404 when the form isn't the caller's) —
   * drives context-aware Preview routing: 1 published context opens /app/{slug}/form/{formId}.
   */
  async getFormAppContexts(formId: string): Promise<ApiResponse<{ contexts: FormAppContext[] }>> {
    // Demo-local forms never exist server-side — asking would just 404 in the console.
    if (this._demoMode && isDemoLocalId(formId)) {
      return { data: { contexts: await listDemoFormAppContexts(formId) } };
    }
    return this.request(`/forms/${seg(formId)}/app-contexts`);
  }

  /**
   * Create an app. Optional `formIds` (each form must be owned by the caller) attach forms
   * ATOMICALLY inside one server transaction — any invalid form rolls the whole create back
   * (400, no app row, no attachments), replacing the old create-then-attach loop.
   *
   * Optional `settings.appKind` tags the app's archetype (server drops invalid values);
   * optional `rolePreset` tunes ONLY the new app's default system-role permissions
   * (owner role untouched; invalid presets ignored server-side).
   */
  async createApp(
    data: Partial<Omit<App, 'settings'>> & {
      settings?: Partial<AppSettings> & { appKind?: AppKind };
      formIds?: string[];
      rolePreset?: AppRolePreset;
    }
  ): Promise<ApiResponse<{ app: App }>> {
    if (this._demoMode) {
      const stored = await createDemoApp(data as Partial<App> & { formIds?: string[] });
      return { data: { app: stored.app } };
    }
    return this.request('/apps', {
      method: 'POST',
      body: JSON.stringify(data),
    });
  }

  async downloadHostedDatabase(id: string): Promise<void> {
    const routed = this.routeForAdminActing(`/apps/${encodeURIComponent(id)}/hosting/database`);
    if (routed.blocked) throw new Error(ApiClient.ACTING_BLOCKED_MESSAGE);
    const response = await fetch(`${this.baseUrl}${routed.endpoint}`, { credentials: 'include' });
    if (!response.ok) throw new Error('Database download failed. Please try again.');
    const url = URL.createObjectURL(await response.blob());
    const link = document.createElement('a'); link.href = url; link.download = 'app-database.sqlite'; link.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  }

  async getNativeEntry(slug: string): Promise<ApiResponse<{ home: boolean; access: 'application' | 'members'; native?: boolean; demoSandboxSlug?: string | null; appId?: string | null; appName?: string | null; linkedFormAppSlug?: string | null; linkedFormAppName?: string | null }>> {
    return this.request(`/app/${encodeURIComponent(slug)}/entry`);
  }
  /**
   * `readOnly`: the shared demo, which browses the project and records but cannot import, publish or edit them.
   * `media: 'refs'`: each media file named and sized (NativeKeptMedia), not sent: what the app's page asks
   * for, where a game's media came in base64 on every visit. A server from before it sends the bytes.
   */
  async getNativeProject(id: string, options?: { media?: 'refs' }): Promise<ApiResponse<{ available: boolean; ready?: boolean; preflight?: NativeRuntimePreflight | null; project: import('./nativeHosting').NativeProject | null; readOnly?: boolean; engine?: AppEngine; enginePolicy?: OwnerEnginePolicy }>> {
    return this.request(`/apps/${encodeURIComponent(id)}/native${options?.media === 'refs' ? '?media=refs' : ''}`);
  }
  /**
   * `made`: what the app's history says of this version. `how: 'upload'` for a version that came
   * from a file (the server takes a publish from the page otherwise), and a line saying what it is for.
   * A media file may be sent named as the page was given it (NativeKeptMedia): the server keeps its own
   * copy. The answer names every media file the same way rather than sending them back.
   */
  async saveNativeProject(id: string, project: import('./nativeHosting').NativeProject, expectedVersion: number, made?: { how?: 'upload'; summary?: string }): Promise<ApiResponse<{ project: import('./nativeHosting').NativeProject; engine?: AppEngine; enginePolicy?: OwnerEnginePolicy }>> {
    return this.request(`/apps/${encodeURIComponent(id)}/native?media=refs`, { method: 'PUT', body: JSON.stringify({ project, expectedVersion, ...made }) });
  }
  /**
   * Every media file of the installed app in one pack (readOwnerMediaPack), for a download of it or
   * an editor: its owner's page holds their names alone. The browser keeps a copy and asks whether it
   * is still the app's each time. Throws, in the owner's words, when it cannot be had.
   */
  async getNativeMediaPack(id: string): Promise<ArrayBuffer> {
    const routed = this.routeForAdminActing(`/apps/${encodeURIComponent(id)}/native/media`);
    if (routed.blocked) throw new Error(ApiClient.ACTING_BLOCKED_MESSAGE);
    const generation = currentSessionGeneration();
    let response: Response;
    try { response = await fetch(`${this.baseUrl}${routed.endpoint}`, { credentials: 'include' }); }
    catch { throw new Error('The app’s media could not be downloaded. Check your connection and try again.'); }
    if (response.status === 401) this.handleUnauthorized(generation);
    if (!response.ok) {
      let message = '';
      try { message = String(((await response.json()) as { message?: unknown }).message ?? ''); } catch { /* not JSON */ }
      throw new Error(message || 'The app’s media could not be read. Try again in a moment.');
    }
    return response.arrayBuffer();
  }
  /**
   * One media file's bytes, the ones `kept` names, wherever the app has them (nativeMediaFileUrl):
   * for a draft that names a file the installed version no longer has. Null where the server has
   * them nowhere (404); throws, in the owner's words, when they cannot be had for another reason.
   */
  async getNativeMediaFile(id: string, path: string, kept: string): Promise<ArrayBuffer | null> {
    const url = this.nativeMediaFileUrl(id, path, kept);
    if (url === null) throw new Error(ApiClient.ACTING_BLOCKED_MESSAGE);
    const generation = currentSessionGeneration();
    let response: Response;
    try { response = await fetch(url, { credentials: 'include' }); }
    catch { throw new Error('The app’s media could not be downloaded. Check your connection and try again.'); }
    if (response.status === 401) this.handleUnauthorized(generation);
    if (response.status === 404) return null;
    if (!response.ok) {
      let message = '';
      try { message = String(((await response.json()) as { message?: unknown }).message ?? ''); } catch { /* not JSON */ }
      throw new Error(message || 'The app’s media could not be read. Try again in a moment.');
    }
    return response.arrayBuffer();
  }
  /**
   * Where the page reads one media file of the app, for a picture it shows: the bytes the page was
   * given the name of (`kept`), wherever the app has them (a file renamed in a draft, an earlier
   * version's); `path` gives it its type. Null while acting for another account: the admin mirror
   * has no such route.
   */
  nativeMediaFileUrl(id: string, path: string, kept: string): string | null {
    if (this._adminActing) return null;
    return `${this.baseUrl}/apps/${encodeURIComponent(id)}/native/media?path=${encodeURIComponent(path)}&kept=${encodeURIComponent(kept)}`;
  }
  /** The app's versions, newest first: the current one, then every earlier one that is kept. Owner only. */
  async getNativeVersions(id: string): Promise<ApiResponse<NativeVersionList>> {
    return this.request(`/apps/${encodeURIComponent(id)}/native/versions`);
  }
  /** One version, what differs between it and the app now, and the database changes made since it. */
  async getNativeVersionDetail(id: string, version: number): Promise<ApiResponse<NativeVersionDetail>> {
    return this.request(`/apps/${encodeURIComponent(id)}/native/versions/${seg(version)}`);
  }
  /** One source file of a version, as text. A media or built file is refused (422). */
  async getNativeVersionFile(id: string, version: number, path: string): Promise<ApiResponse<NativeVersionFile>> {
    return this.request(`/apps/${encodeURIComponent(id)}/native/versions/${seg(version)}/file?path=${encodeURIComponent(path)}`);
  }
  /** Go back to a version: a new version with that one's content. `expectedVersion` is the version the page is looking at. */
  async restoreNativeVersion(id: string, version: number, expectedVersion: number): Promise<ApiResponse<NativeVersionRestore>> {
    return this.request(`/apps/${encodeURIComponent(id)}/native/versions/${seg(version)}/restore`, { method: 'POST', body: JSON.stringify({ expectedVersion }) });
  }
  /** Pin a version, so it is kept past the newest thirty, or unpin it. */
  async pinNativeVersion(id: string, version: number, pinned: boolean): Promise<ApiResponse<{ version: number; pinned: boolean }>> {
    return this.request(`/apps/${encodeURIComponent(id)}/native/versions/${seg(version)}`, { method: 'PUT', body: JSON.stringify({ pinned }) });
  }
  /** Take an earlier version out of the history, for good. Refused for the current version, and for a pinned one until it is unpinned. */
  async removeNativeVersion(id: string, version: number): Promise<ApiResponse<{ version: number; removed: boolean }>> {
    return this.request(`/apps/${encodeURIComponent(id)}/native/versions/${seg(version)}`, { method: 'DELETE' });
  }
  /** The app's latest calls to its backend, newest first (NativeAppCallsController): at most `limit`, of what is kept. Owner only. */
  async getNativeCalls(id: string, limit = 50): Promise<ApiResponse<import('./appApi').NativeCallList>> {
    return this.request(`/apps/${encodeURIComponent(id)}/native/calls?limit=${encodeURIComponent(String(limit))}`);
  }
  /** A new SoftN app's first version: the server's working starter, named after the app. Refused once anything is installed. */
  async installNativeStarter(id: string, template: import('./softnApps').WebStarterTemplate = 'javascript'): Promise<ApiResponse<{ project: import('./nativeHosting').NativeProject; engine?: AppEngine; enginePolicy?: OwnerEnginePolicy }>> {
    return this.request(`/apps/${encodeURIComponent(id)}/native/starter`, { method: 'POST', body: JSON.stringify({ template }) });
  }
  /** Shared database link info: canonical DB owner, eligible apps to link to, connected sibling apps, and linked FormLogic forms. */
  async getNativeDatabaseLink(id: string): Promise<ApiResponse<{
    appId: string;
    sharedDatabaseAppId: string | null;
    databaseAppId: string;
    databaseOwner: { id: string; name: string; slug: string } | null;
    eligibleTargets: { id: string; name: string; slug: string; tables: number | null; formDatabase?: boolean; softnApp?: boolean }[];
    connectedApps: { id: string; name: string; slug: string; softnApp: boolean }[];
    linkedForms: { id: string; title: string; table: string; status: string }[];
  }>> {
    return this.request(`/apps/${encodeURIComponent(id)}/native/database-link`);
  }
  /** Link or unlink this app to share another app's SQLite database (`targetAppId: null` restores its own DB). */
  async setNativeDatabaseLink(id: string, targetAppId: string | null): Promise<ApiResponse<{
    appId: string;
    sharedDatabaseAppId: string | null;
    databaseAppId: string;
    databaseOwner: { id: string; name: string; slug: string } | null;
    eligibleTargets: { id: string; name: string; slug: string; tables: number | null; formDatabase?: boolean; softnApp?: boolean }[];
    connectedApps: { id: string; name: string; slug: string; softnApp: boolean }[];
    linkedForms: { id: string; title: string; table: string; status: string }[];
  }>> {
    return this.request(`/apps/${encodeURIComponent(id)}/native/database-link`, {
      method: 'PUT',
      body: JSON.stringify({ targetAppId }),
    });
  }
  /** Unified SQLite Database state for ANY app (Form App OR SoftN App). */
  async getAppDatabase(id: string): Promise<ApiResponse<AppDatabaseState>> {
    return this.request(`/apps/${encodeURIComponent(id)}/database`);
  }
  /** Enable a real Unified SQLite Database on a Form App, turning every form into a live SQLite table. */
  async enableAppSqliteDatabase(id: string): Promise<ApiResponse<AppDatabaseState>> {
    return this.request(`/apps/${encodeURIComponent(id)}/database/enable`, { method: 'POST' });
  }
  /** Sync all forms & fields in a SQLite-backed Form App into SQLite tables (`CREATE TABLE` / `ALTER TABLE ADD COLUMN`). */
  async syncAppSqliteDatabase(id: string): Promise<ApiResponse<AppDatabaseState>> {
    return this.request(`/apps/${encodeURIComponent(id)}/database/sync`, { method: 'POST' });
  }
  /** Link or unlink any app (Form App or SoftN App) to share another app's SQLite database. */
  async setAppSharedDatabase(id: string, targetAppId: string | null): Promise<ApiResponse<AppDatabaseState>> {
    return this.request(`/apps/${encodeURIComponent(id)}/database/link`, {
      method: 'PUT',
      body: JSON.stringify({ targetAppId }),
    });
  }
  /** Link an existing FormLogic Form directly to a SQLite table inside this app's database. */
  async linkFormToAppTable(id: string, payload: { formId: string; table: string; columnMap?: Record<string, string> }): Promise<ApiResponse<{
    formId: string;
    databaseAppId: string;
    table: string;
    columns: Record<string, string>;
  }>> {
    return this.request(`/apps/${encodeURIComponent(id)}/database/link-form`, {
      method: 'POST',
      body: JSON.stringify(payload),
    });
  }
  /** Attach auto-generated FormLogic Forms & Charts to this Form App from another app's SQLite database. */
  async attachFormsFromSharedDatabase(id: string, payload: { sourceAppId: string; tables?: string[]; includeCharts?: boolean }): Promise<ApiResponse<{
    appId: string;
    databaseAppId: string;
    formsCreated: { id: string; title: string; table: string }[];
    reportsCreated: number;
    database: AppDatabaseState;
  }>> {
    return this.request(`/apps/${encodeURIComponent(id)}/database/attach-forms`, {
      method: 'POST',
      body: JSON.stringify(payload),
    });
  }
  /** One-click create an interactive SoftN App (or shared API backend) directly on a Form App's SQLite database. */
  async createSoftnAppFromFormDatabase(id: string, payload?: { name?: string; mode?: 'app' | 'api' }): Promise<ApiResponse<{
    app: import('../types/app').App;
    databaseAppId: string;
    tables: string[];
  }>> {
    return this.request(`/apps/${encodeURIComponent(id)}/database/create-softn-app`, {
      method: 'POST',
      body: JSON.stringify(payload ?? {}),
    });
  }
  /** One-click create a secondary SoftN API Backend app connected to this app's shared SQLite database. */
  async createSharedApiBackend(id: string, options?: { name?: string }): Promise<ApiResponse<{
    app: import('../types/app').App;
    project: import('./nativeHosting').NativeProject;
    databaseAppId: string;
  }>> {
    return this.request(`/apps/${encodeURIComponent(id)}/native/create-api-backend`, {
      method: 'POST',
      body: JSON.stringify(options ?? {}),
    });
  }
  /** One-click create live FormLogic Management Form(s) + starter KPIs/Charts over this SoftN app's SQLite table(s). */
  async createManagementFormFromTable(id: string, options: {
    table?: string;
    tables?: string[];
    targetAppId?: string;
    appName?: string;
    includeCharts?: boolean;
  }): Promise<ApiResponse<{
    forms: { id: string; title: string }[];
    form: { id: string; title: string } | null;
    managementApp: import('../types/app').App | null;
    reportsCreated: number;
    databaseAppId: string;
  }>> {
    return this.request(`/apps/${encodeURIComponent(id)}/native/create-management-form`, {
      method: 'POST',
      body: JSON.stringify(options),
    });
  }
  /** Session-authenticated owner proxy for browser flow runs calling another app's backend (`native_app_request`). */
  async runFlowNativeAppRequest(payload: {
    appId: string;
    method: string;
    path: string;
    query?: Record<string, unknown> | string;
    body?: unknown;
    headers?: Record<string, string>;
    flowRunId?: string;
  }): Promise<ApiResponse<{ status: number; ok: boolean; body: unknown; headers?: [string, string][] }>> {
    return this.request('/flows/internal/native-app-request', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
  }
  /** Session-authenticated owner proxy for browser flow runs querying/mutating another app's SQLite DB (`native_record_action`). */
  async runFlowNativeRecordAction(payload: {
    appId: string;
    table: string;
    operation: string;
    key?: Record<string, unknown>;
    values?: Record<string, unknown>;
    q?: string;
    filter?: unknown;
    limit?: number;
    offset?: number;
    revision?: string;
    flowRunId?: string;
  }): Promise<ApiResponse<Record<string, unknown>>> {
    return this.request('/flows/internal/native-record-action', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
  }
  /** The app's phone sign-in codes: which plugin sends them, and the owner's settings for it (never a secret). */
  async getAppSignInCodes(id: string): Promise<ApiResponse<AppSignInCodes>> {
    return this.request(`/apps/${encodeURIComponent(id)}/native/verification`);
  }
  /** Settings by key; a setting left out keeps its value, and an empty secret keeps the one kept. */
  async saveAppSignInCodes(id: string, values: Record<string, string | number | boolean>): Promise<ApiResponse<AppSignInCodes>> {
    return this.request(`/apps/${encodeURIComponent(id)}/native/verification`, { method: 'PUT', body: JSON.stringify({ values }) });
  }
  async clearAppSignInCodes(id: string): Promise<ApiResponse<AppSignInCodes>> {
    return this.request(`/apps/${encodeURIComponent(id)}/native/verification`, { method: 'DELETE' });
  }
  /**
   * The app's data from where it ran before: its database, and optionally the earlier host's
   * private configuration for the key it was kept under (and, when `useVerification`, what it kept
   * for the app's sign-in codes, for the plugin that sends them). Installed as the next version; the
   * app's earlier data is put back if it fails.
   */
  async importNativeData(id: string, database: File, config: File | null, useVerification: boolean): Promise<ApiResponse<NativeDataImport>> {
    const generation = currentSessionGeneration();
    if (this.isAdminActing()) return { error: ApiClient.ACTING_BLOCKED_MESSAGE, status: 403 };
    const formData = new FormData();
    formData.append('database', database);
    if (config) formData.append('config', config);
    formData.append('useVerification', useVerification ? '1' : '0');
    try {
      const headers: Record<string, string> = {};
      const csrfToken = this.getCsrfToken();
      if (csrfToken) headers['X-CSRF-Token'] = csrfToken;
      // `media=refs`: the project in the answer names its media rather than carrying them (the page reads none of it).
      const response = await fetch(`${this.baseUrl}/apps/${encodeURIComponent(id)}/native/import?media=refs`, { method: 'POST', body: formData, headers, credentials: 'include' });
      noteServerRelease(response.headers?.get?.(RELEASE_HEADER));
      const data = await response.json().catch(() => null);
      if (!response.ok) {
        if (response.status === 401) this.handleUnauthorized(generation);
        if (response.status === 413) return { error: 'That database is larger than this server takes in one upload.', status: 413 };
        return { error: data?.message || data?.error || 'The data could not be brought in.', status: response.status };
      }
      return { data };
    } catch (error) {
      logger.error('Native data import failed:', error);
      return { error: error instanceof Error ? error.message : 'Network error' };
    }
  }
  /** `key` in a create's answer: the row made, where the server knows it (the key given, or the number the database gave it). */
  async manageNativeRecord(id: string, input: { table: string; action: 'read' | 'create' | 'update' | 'delete'; key?: Record<string, string>; revision?: string; values?: Record<string, string | null> }): Promise<ApiResponse<{ saved?: boolean; key?: Record<string, string>; record?: import('./nativeHosting').NativeRecordDetail }>> {

    return this.request(`/apps/${encodeURIComponent(id)}/native/records`, { method: 'POST', body: JSON.stringify(input) });
  }
  async getFormTemplates(signal?: AbortSignal): Promise<ApiResponse<import('../data/formTemplates').FormTemplateCatalog>> {
    return this.request('/form-templates', { cache: 'no-store', signal });
  }
  /** The app's tables with their row counts, and its database's size: the data manager's table list and the overview's data card. */
  async getNativeDataSummary(id: string, signal?: AbortSignal): Promise<ApiResponse<import('./nativeHosting').NativeDataSummary>> {
    return this.request(`/apps/${encodeURIComponent(id)}/native/records?summary=1`, { signal });
  }
  async getNativeRecords(id: string, table?: string, offset = 0): Promise<ApiResponse<import('./nativeHosting').NativeRecords>> {
    const params = new URLSearchParams({ offset: String(offset) });
    if (table) params.set('table', table);
    return this.request(`/apps/${encodeURIComponent(id)}/native/records?${params}`);
  }
  /** One page of a table for the data manager: the server sorts, searches and filters it, and counts what matches. */
  async browseNativeRecords(id: string, table: string, query: import('./nativeHosting').NativeBrowseQuery = {}, signal?: AbortSignal): Promise<ApiResponse<import('./nativeHosting').NativeBrowse>> {
    const params = new URLSearchParams({ table, offset: String(query.offset ?? 0) });
    if (query.limit) params.set('limit', String(query.limit));
    nativeRowsQuery(params, query);
    return this.request(`/apps/${encodeURIComponent(id)}/native/records?${params}`, { signal });
  }
  /** A table's shape: its columns (the hidden ones named, never shown), indexes, and the tables it points at and is pointed at by. */
  async getNativeStructure(id: string, table: string, signal?: AbortSignal): Promise<ApiResponse<import('./nativeHosting').NativeStructure>> {
    return this.request(`/apps/${encodeURIComponent(id)}/native/records?${new URLSearchParams({ table, view: 'structure' })}`, { signal });
  }
  /** Delete up to 250 rows together, all or none. Each goes with the stamp its page gave: a row changed since then refuses them all (409). */
  async deleteNativeRecords(id: string, table: string, rows: { key: Record<string, string>; stamp: string }[]): Promise<ApiResponse<{ saved?: boolean; deleted?: number }>> {
    return this.request(`/apps/${encodeURIComponent(id)}/native/records`, { method: 'POST', body: JSON.stringify({ table, action: 'deleteMany', rows }) });
  }
  /**
   * Where an export downloads from: one table (`*` for every table, JSON only) as a file, with the
   * rows the search and filters leave when a query is given. A plain link, so the browser saves
   * the file with the session's cookies. Empty where record data is not shown (an admin acting
   * for another account).
   */
  nativeExportUrl(id: string, table: string, format: 'csv' | 'json', query: Pick<import('./nativeHosting').NativeBrowseQuery, 'sort' | 'q' | 'filters'> = {}): string {
    const params = new URLSearchParams({ table, export: format });
    nativeRowsQuery(params, query);
    const routed = this.routeForAdminActing(`/apps/${encodeURIComponent(id)}/native/records?${params}`);
    return routed.blocked ? '' : `${this.baseUrl}${routed.endpoint}`;
  }
  /**
   * `onLook` is told, once the project has come and before its media have, the app's look and its
   * name, so the page shows them while the media download.
   */
  /**
   * `have.media`: the digest of the media pack the caller already holds (a page asking for a newer
   * version of the app it has open). A project whose pack is that one comes back without its media
   * (`assets` empty, `media.sha256` the same): they are not downloaded again.
   * `updates: 'live'` in the answer: this person is shown a newer version as it is published
   * (NativeAppView asks `getNativeVersion` while the app is open).
   */
  async getNativeRuntime(slug: string, onLook?: (look: import('./appLook').NativeLook | null, early?: { name?: string }) => void, have?: { media?: string }): Promise<ApiResponse<{ name: string; project: import('./nativeHosting').NativeRuntimeProject; engine?: { id: ClientEngineId; revision: string }; look?: unknown; isOwner?: boolean; updates?: 'live'; updatesEvery?: number }>> {
    // The project without its media, and its media as one pack beside it (from FormLogic v0.1.24):
    // a game's pictures and sound came inside this JSON in base64, tens of megabytes on every
    // opening. The pack's address names its content, so the browser keeps it while the app is
    // unchanged. A server before the pack ignores the query and sends `assets` as it always did.
    const result = await this.request<{ name: string; project: import('./nativeHosting').NativeRuntimeProject; engine?: { id: ClientEngineId; revision: string }; look?: unknown; isOwner?: boolean; updates?: 'live'; updatesEvery?: number }>(`/app/${encodeURIComponent(slug)}/native?media=pack&frame=${siteFrameValue(slug)}`);
    // `frame`: for a JavaScript app, the value its address is made this browser's own with
    // (lib/siteFrame). A SoftN app's answer has no such address, and the server reads nothing of it.
    // The app's look (AppLookService) before its media: the page shows the app's own loading colours
    // while they download.
    if (onLook && result.data) onLook((await import('./appLook')).readLook(result.data.look), { name: typeof result.data.name === 'string' ? result.data.name : undefined });
    const media = result.data?.project?.media;
    if (!result.data || !media || typeof media.url !== 'string' || !media.url.startsWith('/app/')) return result;
    if (have?.media && media.sha256 === have.media) return result;
    const generation = currentSessionGeneration();
    const routed = this.routeForAdminActing(media.url);
    if (routed.blocked) return { error: ApiClient.ACTING_BLOCKED_MESSAGE, status: 403 };
    try {
      const response = await fetch(`${this.baseUrl}${routed.endpoint}`, { credentials: 'include' });
      if (!response.ok) {
        if (response.status === 401) this.handleUnauthorized(generation);
        return { error: 'The app’s pictures and sounds could not be loaded. Try again in a moment.', status: response.status };
      }
      // Each file's bytes, as views into the pack: a frame that takes bytes is handed them as they are
      // (HostedAppFrame), where tens of megabytes were turned into base64 here and back in the frame.
      const { readMediaPackBytes } = await import('./nativeHosting');
      const assets = readMediaPackBytes(await response.arrayBuffer());
      return { ...result, data: { ...result.data, project: { ...result.data.project, assets } } };
    } catch {
      // The browser's own words ("Failed to fetch", "Load failed") say nothing to a player.
      return { error: 'The app’s pictures and sounds could not be downloaded. Check your connection and try again.', transportFailure: true };
    }
  }
  /**
   * The version of a native app as the server has it now, admitted as its opening is and nothing
   * else of it: what a page that has the app open asks, to learn of a newer one.
   */
  async getNativeVersion(slug: string): Promise<ApiResponse<{ version: number }>> {
    return this.request(`/app/${encodeURIComponent(slug)}/native?only=version`);
  }
  /**
   * One request to a native app's backend. `visitor`: the app asks for FormLogic's visitors, so the
   * request is marked as this page's (X-FormLogic-Visitor) and the browser's visitor cookie counts.
   */
  async runNativeRequest(slug: string, input: Record<string, unknown>, signal?: AbortSignal, clientEngine?: string, visitor = false): Promise<ApiResponse<{ result: { status: number; body: unknown } }>> {
    const engine = clientEngineHeader(clientEngine).headers ?? {};
    const headers: Record<string, string> = visitor ? { ...engine, 'X-FormLogic-Visitor': '1' } : engine;
    return this.request(`/app/${encodeURIComponent(slug)}/native/request`, { method: 'POST', body: JSON.stringify(input), signal, ...(Object.keys(headers).length ? { headers } : {}) });
  }
  /** One HTTP request routed from a SoftN v2 Web Container to its FormLogic-hosted sandboxed backend. */
  async runNativeContainerRequest(slug: string, input: Record<string, unknown>, signal?: AbortSignal, clientEngine?: string, visitor = false): Promise<ApiResponse<{ result: { status: number; headers: [string, string][]; bodyBase64: string } }>> {
    const engine = clientEngineHeader(clientEngine).headers ?? {};
    const headers: Record<string, string> = visitor ? { ...engine, 'X-FormLogic-Visitor': '1' } : engine;
    return this.request(`/app/${encodeURIComponent(slug)}/native/request`, { method: 'POST', body: JSON.stringify(input), signal, ...(Object.keys(headers).length ? { headers } : {}) });
  }
  /**
   * What a person said to a native app whose owner lets people speak to it (the app's
   * `formlogicDictate` bridge), as words: the recording, a 16 kHz mono 16-bit WAV in base64 with
   * no `data:` prefix, goes to the site's speech server and only its words come back for the app.
   * The page records it, never the app's frame. `visitor` as `runNativeRequest`'s. A refusal
   * carries the server's code (`listen_off`, `invalid_audio`, `too_long`, `listen_failed`), and too
   * many in a row its 429.
   */
  async listenNative(slug: string, audioBase64: string, signal?: AbortSignal, visitor = false): Promise<ApiResponse<{ text: string; seconds: number }>> {
    return unwrapData(await this.request<{ data: { text: string; seconds: number } }>(`/app/${encodeURIComponent(slug)}/native/listen`, { method: 'POST', body: JSON.stringify({ audio: audioBase64 }), signal, ...(visitor ? { headers: { 'X-FormLogic-Visitor': '1' } } : {}) }));
  }

  /** Upload a file from inside a running SoftN or built JS app into its sandboxed per-app storage. */
  async uploadAppRuntimeFile(
    slug: string,
    payload: { filename: string; contentBase64: string; mimeType?: string; folder?: string },
    signal?: AbortSignal,
    visitor = false,
    anonymous = false,
  ): Promise<ApiResponse<{ upload: NativeAppUploadRecord; url: string; quarantined?: boolean }>> {
    return this.request(`/app/${encodeURIComponent(slug)}/native/uploads`, {
      method: 'POST',
      body: JSON.stringify(payload),
      signal,
      ...(anonymous ? { credentials: 'omit' as RequestCredentials } : {}),
      ...(visitor ? { headers: { 'X-FormLogic-Visitor': '1' } } : {}),
    });
  }

  /** List sandboxed uploads visible inside a running SoftN or built JS app. */
  async listAppRuntimeUploads(
    slug: string,
    folder?: string,
    signal?: AbortSignal,
    visitor = false,
    anonymous = false,
  ): Promise<ApiResponse<{ uploads: NativeAppUploadRecord[]; policy: Pick<NativeAppUploadPolicy, 'access' | 'maxFileSizeMb' | 'allowedCategories' | 'requireQuarantineReview'> }>> {
    const query = folder ? `?folder=${encodeURIComponent(folder)}` : '';
    return this.request(`/app/${encodeURIComponent(slug)}/native/uploads${query}`, {
      signal,
      ...(anonymous ? { credentials: 'omit' as RequestCredentials } : {}),
      ...(visitor ? { headers: { 'X-FormLogic-Visitor': '1' } } : {}),
    });
  }

  /** Delete an upload from inside a running SoftN or built JS app (owner or original uploader only). */
  async deleteAppRuntimeUpload(
    slug: string,
    uploadId: string,
    signal?: AbortSignal,
    visitor = false,
    anonymous = false,
  ): Promise<ApiResponse<{ deleted: boolean }>> {
    return this.request(`/app/${encodeURIComponent(slug)}/native/uploads/${encodeURIComponent(uploadId)}`, {
      method: 'DELETE',
      signal,
      ...(anonymous ? { credentials: 'omit' as RequestCredentials } : {}),
      ...(visitor ? { headers: { 'X-FormLogic-Visitor': '1' } } : {}),
    });
  }

  /** Owner management: list sandboxed uploads, usage stats, and policy for a SoftN app. */
  async listNativeAppUploads(
    appId: string,
    params?: { status?: 'all' | 'approved' | 'quarantined'; category?: string; search?: string; limit?: number; offset?: number },
  ): Promise<ApiResponse<{
    uploads: NativeAppUploadRecord[];
    total: number;
    stats: NativeAppUploadStats;
    policy: NativeAppUploadPolicy;
  }>> {
    const query = new URLSearchParams();
    if (params?.status && params.status !== 'all') query.set('status', params.status);
    if (params?.category && params.category !== 'all') query.set('category', params.category);
    if (params?.search) query.set('search', params.search);
    if (params?.limit) query.set('limit', String(params.limit));
    if (params?.offset) query.set('offset', String(params.offset));
    const qs = query.toString();
    return this.request(`/apps/${encodeURIComponent(appId)}/native/uploads${qs ? `?${qs}` : ''}`);
  }

  /** Owner management: upload a file directly into the app's sandboxed storage. */
  async uploadNativeAppFile(appId: string, file: File, folder = ''): Promise<ApiResponse<{ upload: NativeAppUploadRecord; url: string }>> {
    const generation = currentSessionGeneration();
    if (this.isAdminActing()) return { error: ApiClient.ACTING_BLOCKED_MESSAGE, status: 403 };
    const formData = new FormData();
    formData.append('file', file);
    if (folder.trim()) formData.append('folder', folder.trim());
    try {
      const headers: Record<string, string> = {};
      const csrfToken = this.getCsrfToken();
      if (csrfToken) headers['X-CSRF-Token'] = csrfToken;
      const response = await fetch(`${this.baseUrl}/apps/${encodeURIComponent(appId)}/native/uploads`, {
        method: 'POST',
        body: formData,
        headers,
        credentials: 'include',
      });
      noteServerRelease(response.headers?.get?.(RELEASE_HEADER));
      const data = await response.json().catch(() => null);
      if (!response.ok) {
        if (response.status === 401) this.handleUnauthorized(generation);
        return { error: data?.message || data?.error || 'Upload failed.', status: response.status, code: data?.code };
      }
      return { data };
    } catch (error) {
      logger.error('Native app file upload failed:', error);
      return { error: error instanceof Error ? error.message : 'Network error' };
    }
  }

  /** Owner management: update sandboxed upload policy for a SoftN app. */
  async updateNativeAppUploadPolicy(appId: string, policy: Partial<NativeAppUploadPolicy>): Promise<ApiResponse<{ policy: NativeAppUploadPolicy }>> {
    return this.request(`/apps/${encodeURIComponent(appId)}/native/uploads/policy`, {
      method: 'PUT',
      body: JSON.stringify(policy),
    });
  }

  /** Owner management: approve, quarantine, rename, or annotate an uploaded file. */
  async updateNativeAppUpload(
    appId: string,
    uploadId: string,
    patch: { status?: 'approved' | 'quarantined'; folder?: string; notes?: string },
  ): Promise<ApiResponse<{ upload: NativeAppUploadRecord }>> {
    return this.request(`/apps/${encodeURIComponent(appId)}/native/uploads/${encodeURIComponent(uploadId)}`, {
      method: 'PATCH',
      body: JSON.stringify(patch),
    });
  }

  /** Owner management: permanently delete one sandboxed upload. */
  async deleteNativeAppUpload(appId: string, uploadId: string): Promise<ApiResponse<{ deleted: boolean }>> {
    return this.request(`/apps/${encodeURIComponent(appId)}/native/uploads/${encodeURIComponent(uploadId)}`, {
      method: 'DELETE',
    });
  }

  /** Owner management: permanently delete multiple sandboxed uploads. */
  async bulkDeleteNativeAppUploads(appId: string, ids: string[]): Promise<ApiResponse<{ deleted: number }>> {
    return this.request(`/apps/${encodeURIComponent(appId)}/native/uploads/bulk-delete`, {
      method: 'POST',
      body: JSON.stringify({ ids }),
    });
  }

  /** Owner management: get download/preview URL for an uploaded file. */
  getNativeAppUploadDownloadUrl(appId: string, uploadId: string, download = false): string {
    return `${this.baseUrl}/apps/${encodeURIComponent(appId)}/native/uploads/${encodeURIComponent(uploadId)}/download${download ? '?download=1' : ''}`;
  }

  /** Owner management: inspect SEO settings, discovered crawlable pages, sitemap & robots URLs. */
  async getNativeAppSeo(appId: string): Promise<ApiResponse<NativeAppSeoOverview>> {
    return this.request(`/apps/${encodeURIComponent(appId)}/native/seo`);
  }

  /** Owner management: update SEO indexing & metadata settings for a SoftN app. */
  async updateNativeAppSeo(appId: string, settings: Partial<NativeAppSeoSettings>): Promise<ApiResponse<NativeAppSeoOverview>> {
    return this.request(`/apps/${encodeURIComponent(appId)}/native/seo`, {
      method: 'PUT',
      body: JSON.stringify(settings),
    });
  }

  async getAppHosting(id: string): Promise<ApiResponse<{ deployment: import('./hosting').HostedDeployment | null; engine?: AppEngine; enginePolicy?: OwnerEnginePolicy; actor?: unknown }>> {
    return this.request(`/apps/${encodeURIComponent(id)}/hosting`);
  }

  /**
   * The owner's client-engine choice for one app (null = the site default). Its own endpoint and
   * its own column: it is deliberately not part of the app settings object, which is replaced
   * wholesale by updateApp and replayed by packs, the MCP merge and the admin acting-as mirror.
   * 422 means the choice would never take effect; the server's answer names what actually runs.
   */
  async putAppEngine(id: string, engine: ClientEngineId | null): Promise<ApiResponse<{ engine: AppEngine; policy: OwnerEnginePolicy }>> {
    return this.request(`/apps/${encodeURIComponent(id)}/engine`, { method: 'PUT', body: JSON.stringify({ engine }) });
  }
  async publishAppHosting(id: string, pkg: import('./hosting').HostedPackage, expectedVersion: number): Promise<ApiResponse<{ deployment: import('./hosting').HostedDeployment; engine?: AppEngine; enginePolicy?: OwnerEnginePolicy; actor?: unknown }>> {
    return this.request(`/apps/${encodeURIComponent(id)}/hosting`, { method: 'PUT', body: JSON.stringify({ package: pkg, expectedVersion }) });
  }
  async getHostedRuntime(slug: string): Promise<ApiResponse<{ deployment: import('./hosting').HostedDeployment; name: string; engine?: { id: ClientEngineId; revision: string }; actor?: unknown }>> {
    return this.request(`/app/${encodeURIComponent(slug)}/hosting`);
  }
  async runHostedAction(slug: string, action: string, input: Record<string, unknown>, signal?: AbortSignal, clientEngine?: string, actor?: HostedActor): Promise<ApiResponse<{ result: unknown; actor?: unknown }>> {
    const initiating = copyHostedActor(actor);
    if (!initiating) return { error: HOSTED_ACTOR_ERROR, status: 409, code: 'actor_context_required' };
    return this.request(`/app/${encodeURIComponent(slug)}/actions/${encodeURIComponent(action)}`, { method: 'POST', body: JSON.stringify(input), signal,
      headers: { ...clientEngineHeader(clientEngine).headers, 'X-FormLogic-Hosted-Actor': JSON.stringify(initiating) } });
  }

  async getApp(id: string): Promise<ApiResponse<{ app: unknown }>> {
    if (this._demoMode && isDemoLocalId(id)) {
      const stored = await getDemoApp(id);
      return stored
        ? { data: { app: stored.app } }
        : { error: 'This browser-only demo app was not found.', status: 404 };
    }
    return this.request(`/apps/${seg(id)}`);
  }

  async updateApp(id: string, data: Record<string, unknown>): Promise<ApiResponse<{ app: unknown }>> {
    if (this._demoMode && isDemoLocalId(id)) {
      const stored = await updateDemoApp(id, data as Partial<App>);
      return stored
        ? { data: { app: stored.app } }
        : { error: 'This browser-only demo app was not found.', status: 404 };
    }
    return this.request(`/apps/${seg(id)}`, {
      method: 'PUT',
      body: JSON.stringify(data),
    });
  }

  async deleteApp(id: string): Promise<ApiResponse<{ success: boolean; trashed?: boolean }>> {
    if (this._demoMode && isDemoLocalId(id)) {
      await deleteDemoApp(id);
      return { data: { success: true } };
    }
    return this.request(`/apps/${seg(id)}`, {
      method: 'DELETE',
    });
  }

  /**
   * App Studio publish: status → published, published_version bumped, history row
   * recorded server-side (owner-only). `label` is an optional release note (≤160 chars).
   */
  async publishApp(id: string, label?: string): Promise<ApiResponse<{ app: App; version: number }>> {
    if (this._demoMode && isDemoLocalId(id)) {
      const published = await publishDemoApp(id, label);
      return published
        ? { data: { app: published.app, version: published.version.version } }
        : { error: 'This browser-only demo app was not found.', status: 404 };
    }
    return this.request(`/apps/${seg(id)}/publish`, {
      method: 'POST',
      body: JSON.stringify(label ? { label } : {}),
    });
  }

  /** Publish history for an app, newest first (owner or member). */
  async listAppVersions(id: string): Promise<ApiResponse<{ versions: AppVersion[] }>> {
    if (this._demoMode && isDemoLocalId(id)) {
      return { data: { versions: await listDemoAppVersions(id) } };
    }
    return this.request(`/apps/${seg(id)}/versions`);
  }

  /**
   * One-click companion (e.g. admin console) app over the same forms + data. Omitting name
   * defaults to "<App> Admin". Optional copy toggles: copyDashboard brings the source's
   * widget dashboard (customScreen, only when kind === 'dashboard' — the shared forms keep
   * every widget valid), copyReports its saved reports, copyLogic its app-LEVEL custom
   * logic. Theme + nav always copy; members, roles, domains, slug and status never do.
   * Flags are sent only when explicitly set, so the server's defaults govern otherwise.
   *
   * Optional `appKind` overrides the companion's default settings.appKind ('admin' when
   * absent); optional `rolePreset` tunes the new app's default system-role permissions.
   * Both are sent only when set, so companion behavior is unchanged otherwise.
   */
  async createCompanionApp(
    appId: string,
    opts?: {
      name?: string;
      copyDashboard?: boolean;
      copyReports?: boolean;
      copyLogic?: boolean;
      appKind?: AppKind;
      rolePreset?: AppRolePreset;
    }
  ): Promise<ApiResponse<{ app: App }>> {
    const body: Record<string, unknown> = {};
    if (opts?.name) body.name = opts.name;
    if (typeof opts?.copyDashboard === 'boolean') body.copyDashboard = opts.copyDashboard;
    if (typeof opts?.copyReports === 'boolean') body.copyReports = opts.copyReports;
    if (typeof opts?.copyLogic === 'boolean') body.copyLogic = opts.copyLogic;
    if (opts?.appKind) body.appKind = opts.appKind;
    if (opts?.rolePreset) body.rolePreset = opts.rolePreset;
    return this.request(`/apps/${seg(appId)}/companion`, {
      method: 'POST',
      body: JSON.stringify(body),
    });
  }

  /** An administrator's password and code, for a short-lived confirmation (adminConfirmation). */
  async adminConfirm(password: string, code: string): Promise<ApiResponse<{ confirmation: string; expiresInSeconds: number }>> {
    return this.request('/admin/confirm', { method: 'POST', body: JSON.stringify({ password, code }) });
  }

  /** Whether support may edit code in this account, and what administrators have done in it. */
  async getSupportAccess(): Promise<ApiResponse<{ until: string | null; activity: { at: string; what: string }[] }>> {
    return this.request('/auth/support-access');
  }

  async setSupportAccess(allow: boolean): Promise<ApiResponse<{ until: string | null }>> {
    return this.request('/auth/support-access', { method: 'PUT', body: JSON.stringify({ allow }) });
  }

  /** A one-time code for an app's own domain, for the member signed in here (see domainSignIn). */
  async createAppDomainCode(origin: string): Promise<ApiResponse<{ code: string }>> {
    return this.request('/auth/app-domain/code', { method: 'POST', body: JSON.stringify({ origin }) });
  }

  /** The domain's half: spends the code for a session limited to this app, set as a cookie. */
  async exchangeAppDomainCode(code: string): Promise<ApiResponse<{ user: { id: string } }>> {
    return this.request('/auth/app-domain/exchange', { method: 'POST', body: JSON.stringify({ code }) });
  }

  // Custom domains (owner-gated)
  async getAppDomains(appId: string): Promise<ApiResponse<{ domains: AppDomain[] }>> {
    if (this._demoMode && isDemoLocalId(appId)) return { data: { domains: [] } };
    return this.request(`/apps/${seg(appId)}/domains`);
  }
  async createAppDomain(appId: string, data: { domain: string; mode?: string }): Promise<ApiResponse<{ domain: AppDomain }>> {
    return this.request(`/apps/${seg(appId)}/domains`, { method: 'POST', body: JSON.stringify(data) });
  }
  async updateAppDomain(appId: string, domainId: string, data: Record<string, unknown>): Promise<ApiResponse<{ domain: AppDomain }>> {
    return this.request(`/apps/${seg(appId)}/domains/${seg(domainId)}`, { method: 'PUT', body: JSON.stringify(data) });
  }
  /** The app's signed client manifest ({payload, signature, alg, keyId}). Public for a published app. */
  async getClientManifest(slug: string): Promise<ApiResponse<{ payload: Record<string, unknown>; signature: string; alg: string; keyId: string }>> {
    return this.request(`/app/${seg(slug)}/client-manifest`, { method: 'GET' });
  }
  /**
   * The same signed client manifest, discovered at the CURRENT origin's root:
   * GET /.well-known/formlogic-app.json (custom-domain discovery; 404 when this host
   * isn't a connected custom domain of a published app).
   *
   * Deliberately NOT routed through request(): that helper prepends baseUrl — the /api
   * prefix, or a different origin entirely when VITE_API_URL is absolute — while this
   * endpoint lives at the DOMAIN ROOT of whatever host the page was loaded from (the
   * deploy's .htaccess maps it to the backend front controller). A raw same-origin
   * root-path fetch is the only correct routing. Any failure (404 off-domain, SPA
   * index.html fallback, non-manifest JSON, network error) flattens to { error } so
   * callers can fall back to the slug route.
   */
  async getWellKnownManifest(): Promise<ApiResponse<{ payload: Record<string, unknown>; signature: string; alg: string; keyId: string }>> {
    try {
      const response = await fetch('/.well-known/formlogic-app.json', {
        headers: { Accept: 'application/json' },
        credentials: 'include',
      });
      let data: unknown = null;
      try {
        data = await response.json();
      } catch {
        // Non-JSON body (e.g. the SPA fallback served index.html) → treated as unavailable below.
        data = null;
      }
      const d = (data && typeof data === 'object') ? data as Record<string, unknown> : null;
      // Require the minimal signed-envelope shape; a 200 that isn't a manifest must
      // surface as an error so useAppManifest falls back to the slug route.
      if (!response.ok || !d || typeof d.payload !== 'object' || d.payload === null || typeof d.signature !== 'string') {
        const message = typeof d?.message === 'string' ? d.message : `Manifest not available (${response.status})`;
        return { error: message };
      }
      return { data: d as { payload: Record<string, unknown>; signature: string; alg: string; keyId: string } };
    } catch (error) {
      return { error: error instanceof Error ? error.message : 'Network error' };
    }
  }
  async verifyAppDomain(appId: string, domainId: string): Promise<ApiResponse<{ ok: boolean; status: string; message: string; domain: AppDomain | null }>> {
    return this.request(`/apps/${seg(appId)}/domains/${seg(domainId)}/verify`, { method: 'POST' });
  }
  async deleteAppDomain(appId: string, domainId: string): Promise<ApiResponse<{ success: boolean }>> {
    return this.request(`/apps/${seg(appId)}/domains/${seg(domainId)}`, { method: 'DELETE' });
  }

  /**
   * Record a successful FormLogic Desktop pairing in the server-side registry
   * (desktop_connections, owned by the Flows backend). Best-effort: callers must degrade
   * gracefully when the endpoint isn't deployed yet (404 flattens to { error }).
   */
  async registerDesktopConnection(data: {
    deviceName?: string;
    desktopInstanceId?: string;
    capabilities?: Record<string, unknown>;
    trustedOrigins?: string[];
  }): Promise<ApiResponse<{ connection?: Record<string, unknown> }>> {
    return this.request('/desktop-connections', { method: 'POST', body: JSON.stringify(data) });
  }

  /** Export the app as a signed .formlogic package (payload + Ed25519 signature + capabilities). */
  async exportAppSignedPackage(appId: string): Promise<ApiResponse<Record<string, unknown>>> {
    return this.request(`/apps/${seg(appId)}/export/signed`);
  }

  // App Form management
  async getAppStudioBundle(appId: string): Promise<ApiResponse<{
    app: App;
    forms: (AppForm & { form?: Form })[];
    flows: FlowDefinition[];
    bindings: FlowBinding[];
    roles: import('../types/app').AppRole[];
    blueprint: import('../types/blueprints').Blueprint | null;
    versions: import('../types/app').AppVersion[];
    domains: AppDomain[];
    memberCount: number;
  }>> {
    if (this._demoMode && isDemoLocalId(appId)) {
      return { error: 'Local demo app', status: 404 };
    }
    return this.request(`/apps/${seg(appId)}/studio-bundle`);
  }

  async getAppForms(appId: string, options?: { includeForms?: boolean }): Promise<ApiResponse<{ forms: (AppForm & { form?: Form })[] }>> {
    if (this._demoMode && isDemoLocalId(appId)) {
      const stored = await getDemoApp(appId);
      return stored
        ? { data: { forms: stored.forms } }
        : { error: 'This browser-only demo app was not found.', status: 404 };
    }
    const qs = options?.includeForms ? '?includeForms=1' : '';
    return this.request(`/apps/${seg(appId)}/forms${qs}`);
  }

  /**
   * All linked_record relations between an app's forms in ONE round trip (owner-scoped) —
   * replaces the per-form getForm fan-out that Manage-forms used for relation badges and
   * the remove-form dependency warning.
   */
  async getAppFormRelations(appId: string): Promise<ApiResponse<{ forms: AppFormRelations[] }>> {
    return this.request(`/apps/${seg(appId)}/forms/relations`);
  }

  // MCP: ephemeral tokens that let an external AI drive the API via the MCP server.
  // `extraScopes` (e.g. ['responses:read']) opts into scopes beyond the default builder set.
  // The backend REPLACES its default scopes with whatever `scopes` array is sent (no merge), so
  // whenever we opt into anything extra we resend the base builder scopes too — otherwise a
  // manually-generated token would lose apps/forms/screens access. When nothing extra is
  // requested we omit `scopes` entirely, so the request (and the resulting token) is unchanged
  // from before extraScopes existed.
  async createMcpToken(appId?: string, creator = false, connectorAccess = false, extraScopes: string[] = []): Promise<ApiResponse<{ id: string; token: string; expiresAt: string; idleTimeout: number; mcpUrl: string }>> {
    const BASE_SCOPES = ['apps:read', 'apps:write', 'forms:read', 'forms:write', 'screens:write'];
    const scopes = (connectorAccess || extraScopes.length > 0)
      ? Array.from(new Set([...BASE_SCOPES, ...(connectorAccess ? ['connector:command'] : []), ...extraScopes]))
      : undefined;
    return this.request('/mcp/tokens', { method: 'POST', body: JSON.stringify({ appId, creator, connectorAccess, ...(scopes ? { scopes } : {}) }) });
  }
  async listMcpTokens(appId?: string): Promise<ApiResponse<{ sessions: Array<{ id: string; appId: string | null; creator?: boolean; scopes?: string[]; expiresAt: string; idleTimeout: number; lastUsedAt: string | null; createdAt: string }> }>> {
    return this.request(`/mcp/tokens${appId ? `?appId=${appId}` : ''}`);
  }
  async revokeMcpToken(id: string): Promise<ApiResponse<{ success: boolean }>> {
    return this.request(`/mcp/tokens/${seg(id)}`, { method: 'DELETE' });
  }

  /**
   * OAuth 2.1 consent support (external AI connectors: Claude / ChatGPT). Validates the raw
   * OAuth query params server-side; `params` are passed through VERBATIM under their OAuth
   * wire names (client_id, redirect_uri, scope, state, code_challenge, …). Non-2xx bodies are
   * RFC 6749-style { error, error_description }, surfaced as a typed oauthError.
   */
  async getOAuthAuthorizeInfo(params: Record<string, string>): Promise<OAuthAuthorizeResult> {
    const r = await this.requestWithMeta(`/oauth/authorize-info?${new URLSearchParams(params).toString()}`);
    if (r.networkError) return { networkError: r.networkError };
    if (r.ok && r.body) return { data: r.body as unknown as OAuthAuthorizeInfo };
    const b = (r.body || {}) as Record<string, unknown>;
    return {
      oauthError: {
        error: typeof b.error === 'string' ? b.error : 'server_error',
        errorDescription: typeof b.error_description === 'string'
          ? b.error_description
          : (typeof b.message === 'string' ? b.message : undefined),
      },
    };
  }

  /**
   * Approve the OAuth consent as the signed-in user (session cookie + CSRF, like other authed
   * POSTs). `params` are the same verbatim OAuth params the consent page received; optional
   * `appId` narrows the grant to one app. On success the server mints a one-time code and
   * returns { redirectTo } — the CALLER performs the redirect.
   */
  async approveOAuth(params: Record<string, string>, appId?: string): Promise<OAuthApproveResult> {
    const r = await this.requestWithMeta('/oauth/approve', {
      method: 'POST',
      body: JSON.stringify(appId ? { ...params, appId } : { ...params }),
    });
    if (r.networkError) return { networkError: r.networkError };
    const redirectTo = r.body && typeof r.body.redirectTo === 'string' ? r.body.redirectTo : null;
    if (r.ok && redirectTo) return { data: { redirectTo } };
    const b = (r.body || {}) as Record<string, unknown>;
    return {
      oauthError: {
        error: typeof b.error === 'string' ? b.error : 'server_error',
        errorDescription: typeof b.error_description === 'string'
          ? b.error_description
          : (typeof b.message === 'string' ? b.message : undefined),
      },
    };
  }

  /** Fetch a saved public-form draft by its unguessable token (e.g. from AI/MCP resume link). */
  async getPublicFormDraft(formId: string, token: string): Promise<ApiResponse<{
    draft: {
      formId: string;
      label: string | null;
      currentSectionIndex: number;
      answers: Record<string, unknown>;
      source: string;
      expiresAt: string;
      updatedAt: string;
    };
  }>> {
    return this.request(`/public/forms/${seg(formId)}/drafts/${seg(token)}`, { method: 'GET' });
  }

  /** Inspect an RFC 8628 / in-MCP device sign-in request by user code (XXXX-XXXX). */
  async getOAuthDeviceInfo(code: string): Promise<ApiResponse<{
    userCode: string;
    clientName: string;
    scopes: string[];
    scopeLabels: Record<string, string>;
    appId: string | null;
    expiresAt: string;
    status: string;
  }>> {
    return this.request(`/oauth/device/info?${new URLSearchParams({ code }).toString()}`, { method: 'GET' });
  }

  /** Approve or deny an in-MCP device sign-in request from the authenticated browser session. */
  async approveOAuthDevice(payload: {
    code: string;
    scopes?: string[];
    appId?: string | null;
    deny?: boolean;
  }): Promise<ApiResponse<{ success: boolean; status: string }>> {
    return this.request('/oauth/device/approve', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
  }

  async addAppForm(appId: string, formId: string, displayName?: string): Promise<ApiResponse<{ forms: unknown[] }>> {
    if (this._demoMode && isDemoLocalId(appId)) {
      const forms = await addDemoAppForm(appId, formId, displayName);
      return forms
        ? { data: { forms } }
        : { error: 'This browser-only demo app was not found.', status: 404 };
    }
    return this.request(`/apps/${seg(appId)}/forms`, {
      method: 'POST',
      body: JSON.stringify({ formId, displayName }),
    });
  }

  async updateAppForm(appId: string, formId: string, data: Record<string, unknown>): Promise<ApiResponse<{ forms: unknown[] }>> {
    if (this._demoMode && isDemoLocalId(appId)) {
      const forms = await updateDemoAppForm(appId, formId, data as Partial<AppForm>);
      return forms
        ? { data: { forms } }
        : { error: 'This form is not attached to the browser-only demo app.', status: 404 };
    }
    return this.request(`/apps/${seg(appId)}/forms/${seg(formId)}`, {
      method: 'PUT',
      body: JSON.stringify(data),
    });
  }

  async removeAppForm(appId: string, formId: string): Promise<ApiResponse<{ success: boolean }>> {
    if (this._demoMode && isDemoLocalId(appId)) {
      return await removeDemoAppForm(appId, formId)
        ? { data: { success: true } }
        : { error: 'This browser-only demo app was not found.', status: 404 };
    }
    return this.request(`/apps/${seg(appId)}/forms/${seg(formId)}`, {
      method: 'DELETE',
    });
  }

  async reorderAppForms(appId: string, formIds: string[]): Promise<ApiResponse<{ forms: unknown[] }>> {
    if (this._demoMode && isDemoLocalId(appId)) {
      const forms = await reorderDemoAppForms(appId, formIds);
      return forms
        ? { data: { forms } }
        : { error: 'This browser-only demo app was not found.', status: 404 };
    }
    return this.request(`/apps/${seg(appId)}/forms/reorder`, {
      method: 'PUT',
      body: JSON.stringify({ formIds }),
    });
  }

  // App Role management
  async getAppRoles(appId: string): Promise<ApiResponse<{ roles: unknown[] }>> {
    if (this._demoMode && isDemoLocalId(appId)) {
      return { data: { roles: await listDemoAppRoles(appId) } };
    }
    return this.request(`/apps/${seg(appId)}/roles`);
  }

  async createAppRole(appId: string, data: { name: string; description?: string }): Promise<ApiResponse<{ role: unknown }>> {
    if (this._demoMode && isDemoLocalId(appId)) {
      const role = await createDemoAppRole(appId, data.name, data.description);
      return role
        ? { data: { role } }
        : { error: 'This browser-only demo app was not found.', status: 404 };
    }
    return this.request(`/apps/${seg(appId)}/roles`, {
      method: 'POST',
      body: JSON.stringify(data),
    });
  }

  async updateAppRole(appId: string, roleId: string, data: Record<string, unknown>): Promise<ApiResponse<{ roles: unknown[] }>> {
    if (this._demoMode && isDemoLocalId(appId)) {
      const roles = await updateDemoAppRole(appId, roleId, data as Partial<import('../types/app').AppRole>);
      return roles
        ? { data: { roles } }
        : { error: 'This browser-only demo app was not found.', status: 404 };
    }
    return this.request(`/apps/${seg(appId)}/roles/${seg(roleId)}`, {
      method: 'PUT',
      body: JSON.stringify(data),
    });
  }

  async deleteAppRole(appId: string, roleId: string): Promise<ApiResponse<{ success: boolean }>> {
    if (this._demoMode && isDemoLocalId(appId)) {
      return await deleteDemoAppRole(appId, roleId)
        ? { data: { success: true } }
        : { error: 'System roles cannot be deleted from a demo app.' };
    }
    return this.request(`/apps/${seg(appId)}/roles/${seg(roleId)}`, {
      method: 'DELETE',
    });
  }

  // App Role Permissions
  async getAppRolePermissions(appId: string, roleId: string): Promise<ApiResponse<{ permissions: unknown[] }>> {
    if (this._demoMode && isDemoLocalId(appId)) {
      return { data: { permissions: await getDemoAppRolePermissions(appId, roleId) } };
    }
    return this.request(`/apps/${seg(appId)}/roles/${seg(roleId)}/permissions`);
  }

  async setAppRolePermissions(appId: string, roleId: string, permissions: unknown[]): Promise<ApiResponse<{ permissions: unknown[] }>> {
    if (this._demoMode && isDemoLocalId(appId)) {
      const saved = await setDemoAppRolePermissions(
        appId,
        roleId,
        permissions as Array<{ formId?: string | null; permission?: unknown }>,
      );
      return saved
        ? { data: { permissions: saved } }
        : { error: 'This browser-only demo role was not found.', status: 404 };
    }
    return this.request(`/apps/${seg(appId)}/roles/${seg(roleId)}/permissions`, {
      method: 'PUT',
      body: JSON.stringify({ permissions }),
    });
  }

  // App User management
  async getAppUsers(appId: string): Promise<ApiResponse<{ users: unknown[]; count: number }>> {
    if (this._demoMode && isDemoLocalId(appId)) {
      const stored = await getDemoApp(appId);
      return stored
        ? { data: { users: stored.users, count: stored.users.length } }
        : { error: 'This browser-only demo app was not found.', status: 404 };
    }
    return this.request(`/apps/${seg(appId)}/users`);
  }

  async updateAppUser(appId: string, appUserId: string, data: Record<string, unknown>): Promise<ApiResponse<{ users: unknown[] }>> {
    return this.request(`/apps/${seg(appId)}/users/${seg(appUserId)}`, {
      method: 'PUT',
      body: JSON.stringify(data),
    });
  }

  async removeAppUser(appId: string, appUserId: string): Promise<ApiResponse<{ success: boolean }>> {
    return this.request(`/apps/${seg(appId)}/users/${seg(appUserId)}`, {
      method: 'DELETE',
    });
  }

  // App Invitations
  async getAppInvitations(appId: string): Promise<ApiResponse<{ invitations: unknown[] }>> {
    if (this._demoMode && isDemoLocalId(appId)) return { data: { invitations: [] } };
    return this.request(`/apps/${seg(appId)}/invitations`);
  }

  async createAppInvitation(appId: string, email: string, roleId: string): Promise<ApiResponse<{ invitation: unknown }>> {
    if (this._demoMode && isDemoLocalId(appId)) {
      return { error: 'Browser-only demo apps cannot send email invitations. Sign up free to invite real people.' };
    }
    return this.request(`/apps/${seg(appId)}/invitations`, {
      method: 'POST',
      body: JSON.stringify({ email, roleId }),
    });
  }

  async revokeAppInvitation(appId: string, invitationId: string): Promise<ApiResponse<{ success: boolean }>> {
    if (this._demoMode && isDemoLocalId(appId)) return { data: { success: true } };
    return this.request(`/apps/${seg(appId)}/invitations/${seg(invitationId)}`, {
      method: 'DELETE',
    });
  }

  async acceptAppInvitation(token: string): Promise<ApiResponse<{ success: boolean; membership: unknown }>> {
    return this.request('/apps/invitations/accept', {
      method: 'POST',
      body: JSON.stringify({ token }),
    });
  }

  // App Groups
  async getAppGroups(appId: string): Promise<ApiResponse<{ groups: unknown[] }>> {
    return this.request(`/apps/${seg(appId)}/groups`);
  }

  async createAppGroup(appId: string, data: { name: string; description?: string }): Promise<ApiResponse<{ group: unknown }>> {
    return this.request(`/apps/${seg(appId)}/groups`, {
      method: 'POST',
      body: JSON.stringify(data),
    });
  }

  async updateAppGroup(appId: string, groupId: string, data: Record<string, unknown>): Promise<ApiResponse<{ success: boolean }>> {
    return this.request(`/apps/${seg(appId)}/groups/${seg(groupId)}`, {
      method: 'PUT',
      body: JSON.stringify(data),
    });
  }

  async deleteAppGroup(appId: string, groupId: string): Promise<ApiResponse<{ success: boolean }>> {
    return this.request(`/apps/${seg(appId)}/groups/${seg(groupId)}`, {
      method: 'DELETE',
    });
  }

  async getAppGroupMembers(appId: string, groupId: string): Promise<ApiResponse<{ members: Array<{ appUserId: string; name: string; email: string }> }>> {
    return this.request(`/apps/${seg(appId)}/groups/${seg(groupId)}/members`);
  }

  async addAppGroupMember(appId: string, groupId: string, appUserId: string): Promise<ApiResponse<{ success: boolean }>> {
    return this.request(`/apps/${seg(appId)}/groups/${seg(groupId)}/members/${seg(appUserId)}`, {
      method: 'POST',
    });
  }

  async removeAppGroupMember(appId: string, groupId: string, appUserId: string): Promise<ApiResponse<{ success: boolean }>> {
    return this.request(`/apps/${seg(appId)}/groups/${seg(groupId)}/members/${seg(appUserId)}`, {
      method: 'DELETE',
    });
  }

  // App Runtime endpoints (end-user facing)
  async getAppRuntime(slug: string): Promise<ApiResponse<{ app: unknown; forms: unknown[]; user: unknown; permissions: unknown }>> {
    if (this._demoMode) {
      const stored = await getDemoAppBySlug(slug);
      if (stored) {
        const forms = (await Promise.all(stored.forms.map(async (attachment) => {
          const result = await this.getForm(attachment.formId);
          const form = result.data?.form;
          if (!form) return null;
          return {
            formId: form.id,
            displayName: attachment.displayName || form.title,
            hidden: attachment.settings?.hidden === true,
            menuHidden: attachment.settings?.menuHidden === true,
            icon: form.icon,
            description: form.description ?? null,
            fields: form.fields ?? [],
            settings: { ...(form.settings ?? {}), ...(attachment.settings ?? {}) },
            customScreen: form.customScreen ?? null,
            customLogic: form.customLogic ?? null,
          };
        }))).filter((form): form is NonNullable<typeof form> => form !== null);
        const formLevel = Object.fromEntries(
          stored.forms.map((attachment) => [attachment.formId, [...FORM_LEVEL_PERMISSIONS]])
        );
        const permissions = { appLevel: [...APP_LEVEL_PERMISSIONS], formLevel };
        return {
          data: {
            app: stored.app,
            forms,
            user: { id: 'demo', name: 'Demo visitor', roleName: 'Owner', timezone: null },
            permissions,
          },
        };
      }
    }
    // formlogic-python/1: the app-logic languages this client runs (APP_LOGIC_LANGUAGES). A
    // client that names none gets JavaScript scripts only.
    return this.request(`/app/${seg(slug)}?languages=${APP_LOGIC_LANGUAGES.join(',')}`);
  }

  async getAppMyPermissions(slug: string): Promise<ApiResponse<{ permissions: unknown }>> {
    if (this._demoMode && await getDemoAppBySlug(slug)) {
      return { data: { permissions: { appLevel: [...APP_LEVEL_PERMISSIONS], formLevel: {} } } };
    }
    return this.request(`/app/${seg(slug)}/my-permissions`);
  }

  /**
   * App-bound Aokie Companion discovery plus an in-browser Ed25519 trust check.
   * The returned view is deliberately credential-free: TURN usernames/credentials,
   * gateway admissions, SDP and ICE candidates never escape this method.
   */
  async getAokieCompanionDiscovery(slug: string): Promise<ApiResponse<AokieCompanionDiscovery>> {
    const result = await this.request<Record<string, unknown>>(
      `/app/${encodeURIComponent(slug)}/aokie-discovery`,
    );
    if (result.error || !result.data) return { error: result.error ?? 'Companion discovery is unavailable', status: result.status };
    const verified = await verifyAokieCompanionDiscovery(result.data);
    return { data: companionDiscoveryView(result.data, verified) };
  }

  /** Owner-only enrollment registry, optionally narrowed to one app. */
  async getAokieCompanionDevices(appId?: string): Promise<ApiResponse<{ devices: AokieCompanionDevice[] }>> {
    const query = appId ? `?appId=${encodeURIComponent(appId)}` : '';
    const result = await this.request<{ devices?: unknown[] }>(`/aokie-companion/devices${query}`);
    if (result.error || !result.data) return { error: result.error ?? 'Companion endpoints are unavailable', status: result.status };
    return {
      data: {
        devices: (Array.isArray(result.data.devices) ? result.data.devices : [])
          .map(companionDevice)
          .filter((device): device is AokieCompanionDevice => device !== null),
      },
    };
  }

  /** Immediately revoke an endpoint and all of that native endpoint's access/refresh sessions. */
  async revokeAokieCompanionDevice(id: string): Promise<ApiResponse<{ success: boolean }>> {
    return this.request(`/aokie-companion/devices/${encodeURIComponent(id)}`, { method: 'DELETE' });
  }

  /** Re-open a revoked registry row; the endpoint must still complete native authorization again. */
  async approveAokieCompanionDevice(id: string): Promise<ApiResponse<{ success: boolean; reauthorizationRequired: boolean }>> {
    return this.request(`/aokie-companion/devices/${encodeURIComponent(id)}/approve`, { method: 'POST' });
  }

  /** Read the fail-closed app policy. Every published app member may inspect it. */
  async getAokieCompanionPolicy(appId: string): Promise<ApiResponse<{ appId: string; remoteConsent: AokieCompanionRemoteConsent }>> {
    const result = await this.request<{ appId?: unknown; remoteConsent?: unknown }>(
      `/aokie-companion/policy?appId=${encodeURIComponent(appId)}`,
    );
    if (result.error || !result.data) return { error: result.error ?? 'Companion policy is unavailable', status: result.status };
    return {
      data: {
        appId: typeof result.data.appId === 'string' ? result.data.appId : appId,
        remoteConsent: companionRemoteConsent(result.data.remoteConsent),
      },
    };
  }

  /** Management-permission update; all four booleans are sent explicitly. */
  async updateAokieCompanionPolicy(
    appId: string,
    remoteConsent: AokieCompanionRemoteConsentInput,
  ): Promise<ApiResponse<{ appId: string; remoteConsent: AokieCompanionRemoteConsent }>> {
    const result = await this.request<{ appId?: unknown; remoteConsent?: unknown }>('/aokie-companion/policy', {
      method: 'PUT',
      body: JSON.stringify({ appId, remoteConsent }),
    });
    if (result.error || !result.data) return { error: result.error ?? 'Companion policy could not be saved', status: result.status };
    return {
      data: {
        appId: typeof result.data.appId === 'string' ? result.data.appId : appId,
        remoteConsent: { ...companionRemoteConsent(result.data.remoteConsent), configured: true },
      },
    };
  }

  async getAokieCompanionHistory(
    appId: string,
    limit = 100,
    before?: number,
  ): Promise<ApiResponse<{ activity: AokieCompanionActivity[]; sessions: AokieCompanionSession[] }>> {
    const query = new URLSearchParams({ appId, limit: String(limit) });
    if (before !== undefined) query.set('before', String(before));
    const result = await this.request<{ activity?: unknown[]; sessions?: unknown[] }>(
      `/aokie-companion/history?${query.toString()}`,
    );
    if (result.error || !result.data) return { error: result.error ?? 'Companion history is unavailable', status: result.status };
    return {
      data: {
        activity: (Array.isArray(result.data.activity) ? result.data.activity : [])
          .map(companionActivity).filter((row): row is AokieCompanionActivity => row !== null),
        sessions: (Array.isArray(result.data.sessions) ? result.data.sessions : [])
          .map(companionSession).filter((row): row is AokieCompanionSession => row !== null),
      },
    };
  }

  async getAokieCompanionRoutingGroups(appId: string): Promise<ApiResponse<{ groups: AokieCompanionRoutingGroup[] }>> {
    const result = await this.request<{ groups?: unknown[] }>(
      `/aokie-companion/routing-groups?appId=${encodeURIComponent(appId)}`,
    );
    if (result.error || !result.data) return { error: result.error ?? 'Companion routing is unavailable', status: result.status };
    return {
      data: {
        groups: (Array.isArray(result.data.groups) ? result.data.groups : [])
          .map(companionRoutingGroup).filter((row): row is AokieCompanionRoutingGroup => row !== null),
      },
    };
  }

  async createAokieCompanionRoutingGroup(
    input: AokieCompanionRoutingGroupInput,
  ): Promise<ApiResponse<{ group: AokieCompanionRoutingGroup }>> {
    return this.request('/aokie-companion/routing-groups', { method: 'POST', body: JSON.stringify(input) });
  }

  async updateAokieCompanionRoutingGroup(
    id: string,
    input: AokieCompanionRoutingGroupInput,
  ): Promise<ApiResponse<{ group: AokieCompanionRoutingGroup }>> {
    return this.request(`/aokie-companion/routing-groups/${encodeURIComponent(id)}`, {
      method: 'PUT',
      body: JSON.stringify(input),
    });
  }

  async deleteAokieCompanionRoutingGroup(id: string, appId: string): Promise<ApiResponse<{ success: boolean }>> {
    return this.request(
      `/aokie-companion/routing-groups/${encodeURIComponent(id)}?appId=${encodeURIComponent(appId)}`,
      { method: 'DELETE' },
    );
  }

  async setAokieCompanionAvailability(
    appId: string,
    deviceId: string,
    availability: AokieCompanionAvailability,
  ): Promise<ApiResponse<{ success: boolean; availability: AokieCompanionAvailability }>> {
    return this.request('/aokie-companion/availability', {
      method: 'PUT',
      body: JSON.stringify({ appId, deviceId, availability }),
    });
  }

  /**
   * Cross-form recent-activity feed for the app runtime's Activity widget: newest records
   * across ALL forms the caller can view (permission filtering is server-side), in one call.
   * `limit` is clamped 1..25 server-side (default 8).
   */
  async getAppActivity(slug: string, limit?: number): Promise<ApiResponse<{ activity: AppActivityItem[] }>> {
    if (this._demoMode && await getDemoAppBySlug(slug)) return { data: { activity: [] } };
    return this.request(`/app/${seg(slug)}/activity${limit ? `?limit=${limit}` : ''}`);
  }

  /** What a plugin's page is for: the app's requirement it meets, the plugin's app to run, the ways to meet it, and where to go back to. */
  async getPluginContext(plugin: string, slug: string, kind: string, returnTo?: string): Promise<ApiResponse<{ plugin: { id: string; name: string; slug: string | null }; app: { name: string; slug: string }; requirement: PassRequirement; camera?: boolean; settings?: Record<string, unknown>; returnTo: string }>> {
    const query = new URLSearchParams({ app: slug, kind });
    if (returnTo) query.set('return', returnTo);
    return this.request(`/plugins/${seg(plugin)}/context?${query}`);
  }

  /** The passes an app owner can require: those the enabled plugins on this site issue. */
  async getPassKinds(): Promise<ApiResponse<{ passes: PassKind[] }>> {
    return this.request('/plugins/passes');
  }

  /** The camera check a plugin uses (CameraCheckService): start one for an app's requirement, send its pictures, ask where it stands. */
  async startCameraCheck(plugin: string, app: string, kind: string): Promise<ApiResponse<CameraCheckState>> {
    return this.request('/camera-checks', { method: 'POST', body: JSON.stringify({ plugin, app, kind }) });
  }
  async sendCameraCheckPictures(id: string, frames: string[]): Promise<ApiResponse<CameraCheckState>> {
    return this.request(`/camera-checks/${seg(id)}/pictures`, { method: 'POST', body: JSON.stringify({ frames }) });
  }
  async getCameraCheck(id: string): Promise<ApiResponse<CameraCheckState>> {
    return this.request(`/camera-checks/${seg(id)}`);
  }
  async cancelCameraCheck(id: string): Promise<ApiResponse<{ cancelled: boolean }>> {
    return this.request(`/camera-checks/${seg(id)}`, { method: 'DELETE' });
  }
  /** Admin: which OAIY computer, provider and model read camera checks' pictures, and trying them. */
  async adminGetCameraCheck(): Promise<ApiResponse<AdminCameraCheckState>> {
    return this.request('/admin/camera-check');
  }
  /** What one of the administrator's OAIY computers offers, asked of it now (followListing): its providers, and one provider's models. */
  async adminOaiyProviders(connectionId: string, signal?: AbortSignal): Promise<ApiResponse<{ providers: Array<{ id: string; label: string; model: string | null }>; engineProvider: string }>> {
    return this.followListing('/admin/oaiy/providers', { connectionId }, signal);
  }
  /** Each model with its `type` where OAIY gives one: `image` for a picture model; a language model has none. */
  async adminOaiyModels(connectionId: string, providerId: string, signal?: AbortSignal): Promise<ApiResponse<{ models: Array<{ id: string; name: string; type?: string }> }>> {
    return this.followListing('/admin/oaiy/models', { connectionId, providerId }, signal);
  }
  /**
   * A computer's listing (OaiyComputerController), asked and then read: the first request asks the
   * computer and is answered 202 `{listing}`; that handle is read back every LISTING_POLL_MS until
   * the list comes (200), the server says why not, LISTING_WAIT_MS pass, or $signal is aborted. No
   * request waits on the computer, so none holds the server's PHP worker while it answers. A server
   * from before answers 200 at once, as it always did.
   */
  private async followListing<T>(path: string, query: Record<string, string>, signal?: AbortSignal): Promise<ApiResponse<T>> {
    const deadline = Date.now() + LISTING_WAIT_MS;
    let handle: string | null = null;
    // Stopped before the list came: the server lets the listing go at once, so the computer is not left
    // answering nobody and the places it holds are free (keepalive: also as the page closes).
    const letGo = () => {
      if (handle === null) return;
      void this.requestWithMeta(`${path}?${new URLSearchParams({ ...query, listing: handle, letGo: '1' })}`, { keepalive: true }).catch(() => undefined);
    };
    for (;;) {
      if (signal?.aborted) {
        letGo();
        return { error: 'The list was not asked for any more.' };
      }
      const res = await this.requestWithMeta(`${path}?${new URLSearchParams(handle === null ? query : { ...query, listing: handle })}`);
      if (!res.ok) {
        const code = typeof res.body?.code === 'string' ? res.body.code : undefined;
        return { error: (res.body?.message as string | undefined) ?? res.networkError ?? `Server error (${res.status})`, ...(res.status ? { status: res.status } : {}), ...(code ? { code } : {}) };
      }
      if (res.status !== 202) return { data: (res.body ?? {}) as T };
      const listing = res.body?.listing;
      if (typeof listing !== 'string' || listing === '') return { error: 'The server did not say how to read the list.' };
      handle = listing;
      if (Date.now() + LISTING_POLL_MS > deadline) {
        letGo();
        return { error: 'The computer did not send the list in time. Try again.' };
      }
      await pause(LISTING_POLL_MS, signal);
    }
  }
  /** App AI (docs/HOSTED_APPS.md): the owner's "AI for this app". */
  async getAppAi(appId: string): Promise<ApiResponse<AppAiView>> {
    return unwrapData(await this.request<{ data: AppAiView }>(`/apps/${seg(appId)}/ai`));
  }
  async putAppAi(appId: string, settings: { mode: AppAiMode; own?: AppAiOwnChoice | null } & Partial<AppAiLimits>): Promise<ApiResponse<AppAiView>> {
    return unwrapData(await this.request<{ data: AppAiView }>(`/apps/${seg(appId)}/ai`, { method: 'PUT', body: JSON.stringify(settings) }));
  }
  /** "Use my OAIY": what one of the owner's own computers offers, asked of it now (followListing). */
  async getAppAiProviders(appId: string, connectionId: string, signal?: AbortSignal): Promise<ApiResponse<{ providers: Array<{ id: string; label: string; model: string | null }>; engineProvider: string }>> {
    return this.followListing(`/apps/${seg(appId)}/ai/providers`, { connectionId }, signal);
  }
  /** That provider's models, each with its `type` where OAIY gives one (`image` for a picture model). */
  async getAppAiModels(appId: string, connectionId: string, providerId: string, signal?: AbortSignal): Promise<ApiResponse<{ models: Array<{ id: string; name: string; type?: string }> }>> {
    return this.followListing(`/apps/${seg(appId)}/ai/models`, { connectionId, providerId }, signal);
  }
  /** A real small job, sent where the app's AI goes, kept for the owner and never delivered to the app. */
  async testAppAi(appId: string, kind: 'picture' | 'chat'): Promise<ApiResponse<{ jobId: string }>> {
    return unwrapData(await this.request<{ data: { jobId: string } }>(`/apps/${seg(appId)}/ai/test`, { method: 'POST', body: JSON.stringify({ kind }) }));
  }
  async getAppAiTest(appId: string, jobId: string): Promise<ApiResponse<AppAiTestResult>> {
    return unwrapData(await this.request<{ data: AppAiTestResult }>(`/apps/${seg(appId)}/ai/test/${seg(jobId)}`));
  }
  /** Admin: "AI for apps": whether apps may use the site's AI, its models and limits, and every app's use. */
  async adminGetAppAi(): Promise<ApiResponse<AppAiAdminView>> {
    return unwrapData(await this.request<{ data: AppAiAdminView }>('/admin/app-ai'));
  }
  async adminPutAppAi(settings: AppAiSiteSettings): Promise<ApiResponse<AppAiAdminView>> {
    return unwrapData(await this.request<{ data: AppAiAdminView }>('/admin/app-ai', { method: 'PUT', body: JSON.stringify(settings) }));
  }
  async adminBlockAppAi(appId: string, blocked: boolean, reason?: string): Promise<ApiResponse<AppAiAdminView>> {
    return unwrapData(await this.request<{ data: AppAiAdminView }>(`/admin/app-ai/apps/${seg(appId)}`, { method: 'PUT', body: JSON.stringify({ blocked, ...(reason ? { reason } : {}) }) }));
  }
  /** Admin: a test of the site's AI itself (the setup checklist): a real small job, no app's. */
  async adminTestAppAi(kind: 'picture' | 'chat'): Promise<ApiResponse<{ jobId: string }>> {
    return unwrapData(await this.request<{ data: { jobId: string } }>('/admin/app-ai/test', { method: 'POST', body: JSON.stringify({ kind }) }));
  }
  async adminGetAppAiTest(jobId: string): Promise<ApiResponse<AppAiTestResult>> {
    return unwrapData(await this.request<{ data: AppAiTestResult }>(`/admin/app-ai/test/${seg(jobId)}`));
  }
  /**
   * App payments (docs/HOSTED_APPS.md): the person's wallet with an app, from FormLogic's own sheet.
   * `visitor`: an app open to anyone, whose visitors are known by their browser's cookie, so the
   * request carries FormLogic's marker as the app's own requests do.
   */
  async getAppWallet(slug: string, visitor: boolean): Promise<ApiResponse<WalletSheetData>> {
    return unwrapData(await this.request<{ data: WalletSheetData }>(`/app/${seg(slug)}/wallet`, { headers: walletHeaders(visitor) }));
  }
  async createAppWalletOrder(slug: string, cents: number, visitor: boolean): Promise<ApiResponse<{ orderId: string }>> {
    return unwrapData(await this.request<{ data: { orderId: string } }>(`/app/${seg(slug)}/wallet/orders`, { method: 'POST', headers: walletHeaders(visitor), body: JSON.stringify({ cents }) }));
  }
  async captureAppWalletOrder(slug: string, orderId: string, visitor: boolean): Promise<ApiResponse<{ status: 'completed' | 'processing'; balanceCents: number; alreadyProcessed?: boolean }>> {
    return unwrapData(await this.request<{ data: { status: 'completed' | 'processing'; balanceCents: number; alreadyProcessed?: boolean } }>(`/app/${seg(slug)}/wallet/orders/${seg(orderId)}`, { method: 'POST', headers: walletHeaders(visitor), body: '{}' }));
  }
  /** Development only: approve a top-up's order at the stand-in for PayPal, as a buyer does in PayPal's window. 404 where PayPal is PayPal. */
  async approveAppWalletStandIn(slug: string, orderId: string, visitor: boolean): Promise<ApiResponse<{ approved: true }>> {
    return unwrapData(await this.request<{ data: { approved: true } }>(`/app/${seg(slug)}/wallet/stand-in/${seg(orderId)}`, { method: 'POST', headers: walletHeaders(visitor), body: '{}' }));
  }
  async sendAppWalletCode(slug: string, purpose: 'save' | 'restore', email: string, visitor: boolean): Promise<ApiResponse<{ sent: true }>> {
    return unwrapData(await this.request<{ data: { sent: true } }>(`/app/${seg(slug)}/wallet/email`, { method: 'POST', headers: walletHeaders(visitor), body: JSON.stringify({ purpose, email }) }));
  }
  async confirmAppWalletCode(slug: string, purpose: 'save' | 'restore', email: string, code: string, visitor: boolean): Promise<ApiResponse<{ balanceCents: number }>> {
    return unwrapData(await this.request<{ data: { balanceCents: number } }>(`/app/${seg(slug)}/wallet/confirm`, { method: 'POST', headers: walletHeaders(visitor), body: JSON.stringify({ purpose, email, code }) }));
  }
  /** The owner's "Payments" for an app. */
  async getAppPayments(appId: string): Promise<ApiResponse<AppPaymentsView>> {
    return unwrapData(await this.request<{ data: AppPaymentsView }>(`/apps/${seg(appId)}/payments`));
  }
  async putAppPayments(appId: string, settings: { enabled: boolean; prices: Record<string, number> }): Promise<ApiResponse<AppPaymentsView>> {
    return unwrapData(await this.request<{ data: AppPaymentsView }>(`/apps/${seg(appId)}/payments`, { method: 'PUT', body: JSON.stringify(settings) }));
  }
  /** Admin: "App payments". */
  async adminGetAppPayments(): Promise<ApiResponse<AppPaymentsAdminView>> {
    return unwrapData(await this.request<{ data: AppPaymentsAdminView }>('/admin/app-payments'));
  }
  async adminPutAppPayments(settings: AppPaymentsSiteSettings): Promise<ApiResponse<AppPaymentsAdminView>> {
    return unwrapData(await this.request<{ data: AppPaymentsAdminView }>('/admin/app-payments', { method: 'PUT', body: JSON.stringify(settings) }));
  }
  async adminAdjustAppWallet(walletId: string, cents: number, note: string): Promise<ApiResponse<{ walletId: string; balanceCents: number }>> {
    return unwrapData(await this.request<{ data: { walletId: string; balanceCents: number } }>(`/admin/app-payments/wallets/${seg(walletId)}/adjust`, { method: 'POST', body: JSON.stringify({ cents, note }) }));
  }
  async adminPutCameraCheck(choice: { connectionId: string; providerId: string; model: string | null }): Promise<ApiResponse<{ saved: boolean }>> {
    return this.request('/admin/camera-check', { method: 'PUT', body: JSON.stringify(choice) });
  }
  async adminDeleteCameraCheck(): Promise<ApiResponse<{ saved: boolean }>> {
    return this.request('/admin/camera-check', { method: 'DELETE' });
  }

  /** The SoftN directory this site publishes to (null: off), and whether edit keys are kept encrypted. */
  async adminGetSoftnDirectory(): Promise<ApiResponse<SoftnDirectorySettings>> {
    return this.request('/admin/softn-directory');
  }
  async adminPutSoftnDirectory(url: string | null): Promise<ApiResponse<SoftnDirectorySettings>> {
    return this.request('/admin/softn-directory', { method: 'PUT', body: JSON.stringify({ url }) });
  }
  /** A draft an agent asked to publish to the SoftN directory, for its owner's approval page. */
  async getSoftnDraft(draftId: string): Promise<ApiResponse<SoftnDraft>> {
    return this.request(`/softn-directory/drafts/${seg(draftId)}`);
  }
  /** The owner approves: published once. `anyway`: after a try whose outcome was unclear. */
  async approveSoftnDraft(draftId: string, anyway = false): Promise<ApiResponse<SoftnDraft>> {
    return this.request(`/softn-directory/drafts/${seg(draftId)}/approve`, { method: 'POST', body: JSON.stringify({ anyway }) });
  }
  async adminProbeCameraCheck(plugin: string): Promise<ApiResponse<CameraCheckState>> {
    return this.request('/admin/camera-check/probe', { method: 'POST', body: JSON.stringify({ plugin }) });
  }
  async adminTrialCameraCheck(plugin: string, min?: number): Promise<ApiResponse<CameraCheckState>> {
    return this.request('/admin/camera-check/trial', { method: 'POST', body: JSON.stringify({ plugin, ...(min === undefined ? {} : { min }) }) });
  }
  /** Admin: an uploaded plugin, read first, then installed (or updated). */
  async adminInspectPlugin(project: unknown): Promise<ApiResponse<{ plugin: UploadedPlugin }>> {
    return this.request('/admin/plugin-uploads/inspect', { method: 'POST', body: JSON.stringify({ project }) });
  }
  async adminUploadPlugin(project: unknown): Promise<ApiResponse<{ plugin: InstalledPlugin }>> {
    return this.request('/admin/plugin-uploads', { method: 'POST', body: JSON.stringify({ project }) });
  }
  async adminSetPluginSettings(id: string, settings: Record<string, number | string | boolean>): Promise<ApiResponse<{ plugin: InstalledPlugin }>> {
    return this.request(`/admin/plugins/${seg(id)}/settings`, { method: 'PUT', body: JSON.stringify({ settings }) });
  }

  /** Admin → Plugins: what is installed, and what ships with FormLogic to install. */
  async adminGetPlugins(): Promise<ApiResponse<{ installed: InstalledPlugin[]; available: AvailablePlugin[]; sandbox: Record<string, string> }>> {
    return this.request('/admin/plugins');
  }
  async adminInstallPlugin(id: string): Promise<ApiResponse<{ plugin: InstalledPlugin }>> {
    return this.request(`/admin/plugins/${seg(id)}/install`, { method: 'POST', body: '{}' });
  }
  async adminUpdatePlugin(id: string): Promise<ApiResponse<{ plugin: InstalledPlugin }>> {
    return this.request(`/admin/plugins/${seg(id)}/update`, { method: 'POST', body: '{}' });
  }
  async adminSetPluginEnabled(id: string, enabled: boolean): Promise<ApiResponse<{ plugin: InstalledPlugin }>> {
    return this.request(`/admin/plugins/${seg(id)}`, { method: 'PUT', body: JSON.stringify({ enabled }) });
  }
  async adminRemovePlugin(id: string): Promise<ApiResponse<{ removed: boolean }>> {
    return this.request(`/admin/plugins/${seg(id)}`, { method: 'DELETE' });
  }

  async getAccessReceipts(): Promise<ApiResponse<{ receipts: AccessReceipt[] }>> {
    return this.request('/verification/receipts');
  }

  async revokeAccessReceipt(id: string): Promise<ApiResponse<{ revoked: boolean }>> {
    return this.request(`/verification/receipts/${seg(id)}`, { method: 'DELETE' });
  }

  async getAppMembership(slug: string): Promise<ApiResponse<{ appName: string; status: string; isMember: boolean; canSelfRegister: boolean; requirements?: RequirementsStatus | null }>> {
    if (this._demoMode) {
      const stored = await getDemoAppBySlug(slug);
      if (stored) {
        return {
          data: {
            appName: stored.app.name,
            status: 'active',
            isMember: true,
            canSelfRegister: stored.app.settings.allowSelfRegistration === true,
          },
        };
      }
    }
    return this.request(`/app/${seg(slug)}/membership`);
  }

  /** What the sign-in and sign-up pages show of an app (public; not found for an app that isn't published). */
  async getAppWelcome(slug: string): Promise<ApiResponse<unknown>> {
    return this.request(`/app/${seg(slug)}/welcome`);
  }

  async joinApp(slug: string): Promise<ApiResponse<{ success: boolean; status: string }>> {
    return this.request(`/app/${seg(slug)}/join`, { method: 'POST' });
  }

  async getAppForm(slug: string, formId: string): Promise<ApiResponse<{ form: unknown }>> {
    if (this._demoMode && await getDemoAppBySlug(slug)) return this.getForm(formId);
    // The form-level scripts the runtime runs come from here: named languages, as getAppRuntime.
    return this.request(`/app/${seg(slug)}/forms/${seg(formId)}?languages=${APP_LOGIC_LANGUAGES.join(',')}`);
  }

  async getAppAnalytics(slug: string, formId: string): Promise<ApiResponse<{ analytics: FormAnalytics }>> {
    return this.request(`/app/${seg(slug)}/forms/${seg(formId)}/analytics`);
  }

  /** Merge server-seeded rows with this browser's local demo records (local shown first, newest). */
  private async _mergeDemoResponses(
    server: ApiResponse<{ responses: unknown[]; count: number; scope: string }>,
    formId: string
  ): Promise<ApiResponse<{ responses: unknown[]; count: number; scope: string }>> {
    const local = await getDemoRecords(formId);
    const serverRows = server.data?.responses ?? [];
    return {
      ...server,
      data: {
        responses: [...local, ...serverRows],
        count: (server.data?.count ?? serverRows.length) + local.length,
        scope: server.data?.scope ?? 'all',
      },
    };
  }

  async phoneAppointment(slug: string, payload: Record<string, unknown>): Promise<ApiResponse<{ status: string; revision?: string }>> {
    return this.request(`/app/${seg(slug)}/phone-appointment`, { method: 'POST', body: JSON.stringify(payload) });
  }

  async createAppResponse(slug: string, formId: string, data: Record<string, unknown>): Promise<ApiResponse<{ response: unknown }>> {
    if (this._demoMode && !this._demoSandboxTokens.has(slug)) {
      // Keep demo submissions in this browser only — never touch the shared demo on the server.
      const answers = (data.answers as Record<string, unknown>) ?? {};
      const response = await addDemoRecord(formId, answers);
      return { data: { response } };
    }
    // Stamp a stable idempotency key so a replayed submission (offline background-sync
    // or a manual retry after a dropped ack) returns the SAME response instead of
    // creating a duplicate. The key is part of the body Workbox captures + replays.
    const body = data.idempotencyKey == null ? { ...data, idempotencyKey: newIdempotencyKey() } : data;
    return this.request(`/app/${seg(slug)}/forms/${seg(formId)}/responses`, {
      method: 'POST',
      body: JSON.stringify(body),
    });
  }

  /**
   * Submit one app response, preserving the server's 409 conflict/processing signalling (unlike
   * createAppResponse, which flattens it). Used by the offline queue's deliver() so it can distinguish
   * a terminal conflict from a retryable in-flight race. Same demo-mode + idempotency-key behaviour.
   */
  async createAppResponseResult(slug: string, formId: string, data: Record<string, unknown>): Promise<AppSubmitResult> {
    if (this._demoMode && !this._demoSandboxTokens.has(slug)) {
      const answers = (data.answers as Record<string, unknown>) ?? {};
      const response = await addDemoRecord(formId, answers);
      return { ok: true, response, status: 200 };
    }
    const body = data.idempotencyKey == null ? { ...data, idempotencyKey: newIdempotencyKey() } : data;
    const res = await this.requestWithMeta(`/app/${seg(slug)}/forms/${seg(formId)}/responses`, {
      method: 'POST',
      body: JSON.stringify(body),
    });
    const b = res.body ?? {};
    // A 2xx is passed on as it came, its real status and whatever `response` its body carried
    // (none when the body is not JSON). Whether it is an accepted submission is the offline
    // queue's to decide (classifyDeliveryResult): a captive portal, an SPA fallback serving
    // index.html for /api, or a proxy answer 2xx too. Reported as no answer at all (status 0), a
    // page that never changes kept the submission waiting for ever.
    if (res.ok) {
      return { ok: true, response: (b as { response?: unknown }).response, idempotent: b.idempotent === true, status: res.status };
    }
    const message = typeof b.message === 'string' ? b.message : (res.networkError ?? 'An error occurred');
    return {
      ok: false,
      error: message,
      conflict: b.conflict === true,
      processing: b.processing === true,
      scriptRan: b.scriptRan === true,
      status: res.status,
    };
  }

  /**
   * Offline sync: submit a batch of queued responses in one request (the same idempotent pipeline as a
   * single submit). Returns per-item results keyed by idempotencyKey. Used by flushNativeQueue().
   */
  async syncBatch(
    slug: string,
    items: Array<{ idempotencyKey: string; formId: string; answers: Record<string, unknown> }>
  ): Promise<ApiResponse<{ results: Array<{
    idempotencyKey: string | null;
    success: boolean;
    responseId: string | null;
    error: string | null;
    /** HTTP-ish status of the per-item submission (200 idempotent replay, 201 created, 409 conflict/processing, …). Optional: older servers omit it. */
    status?: number;
    /** Reused idempotency key with a DIFFERENT body — a permanent failure that never succeeds on retry (terminal-fail). */
    conflict?: boolean;
    /** An in-flight duplicate is being handled server-side — keep the item queued and retry on a later flush (do NOT fail). */
    processing?: boolean;
    /** Idempotent replay: the server already holds this exact submission — ack it (do NOT re-queue). */
    idempotent?: boolean;
    /** The form's script acted and nothing was stored — stop here: only the person sends it again. */
    scriptRan?: boolean;
  }> }>> {
    return this.request(`/app/${seg(slug)}/sync/batch`, {
      method: 'POST',
      body: JSON.stringify({ items }),
    });
  }

  /** Bulk clear of one app form's records (Device Setup 'start fresh'). */
  async clearAppFormResponses(slug: string, formId: string): Promise<ApiResponse<{ success: boolean; deleted: number }>> {
    if (this._demoMode && await getDemoAppBySlug(slug)) {
      const records = await getDemoRecords(formId);
      await Promise.all(records.map((record) => deleteDemoRecord(formId, record.id)));
      return { data: { success: true, deleted: records.length } };
    }
    return this.request(`/app/${seg(slug)}/forms/${seg(formId)}/responses`, { method: 'DELETE' });
  }

  async getAppResponses(slug: string, formId: string, options?: { limit?: number; offset?: number; answersEq?: Record<string, string>; answersPhoneEq?: Record<string, string>; answersGte?: Record<string, string>; answersLte?: Record<string, string> }): Promise<ApiResponse<{ responses: unknown[]; count: number; scope: string }>> {
    const params = new URLSearchParams();
    if (options?.limit) params.set('limit', String(options.limit));
    if (options?.offset) params.set('offset', String(options.offset));
    // Server-side equality lookups (audit AOK-FLOW-001).
    for (const [field, value] of Object.entries(options?.answersEq ?? {})) {
      params.set(`answers.${field}`, value);
    }
    // Phone-normalized lookups (flow filter op phone_eq): digits-suffix match in the DB.
    for (const [field, value] of Object.entries(options?.answersPhoneEq ?? {})) {
      params.set(`answersPhone.${field}`, value);
    }
    // Range bounds (flow filter ops gte/lte): filtered server-side BEFORE the limit.
    for (const [field, value] of Object.entries(options?.answersGte ?? {})) {
      params.set(`answersGte.${field}`, value);
    }
    for (const [field, value] of Object.entries(options?.answersLte ?? {})) {
      params.set(`answersLte.${field}`, value);
    }
    if (this._demoMode && await getDemoAppBySlug(slug)) {
      let records = await getDemoRecords(formId);
      for (const [field, value] of Object.entries(options?.answersEq ?? {})) {
        records = records.filter((record) => String(record.answers[field] ?? '') === value);
      }
      for (const [field, value] of Object.entries(options?.answersPhoneEq ?? {})) {
        const wanted = value.replace(/\D/g, '');
        records = records.filter((record) => String(record.answers[field] ?? '').replace(/\D/g, '').endsWith(wanted));
      }
      for (const [field, value] of Object.entries(options?.answersGte ?? {})) {
        records = records.filter((record) => String(record.answers[field] ?? '') >= value);
      }
      for (const [field, value] of Object.entries(options?.answersLte ?? {})) {
        records = records.filter((record) => String(record.answers[field] ?? '') <= value);
      }
      const count = records.length;
      const offset = options?.offset ?? 0;
      const page = records.slice(offset, options?.limit ? offset + options.limit : undefined);
      return { data: { responses: page, count, scope: 'all' } };
    }
    const query = params.toString();
    const res = await this.request<{ responses: unknown[]; count: number; scope: string }>(`/app/${seg(slug)}/forms/${seg(formId)}/responses${query ? `?${query}` : ''}`);
    return this._demoMode && !this._demoSandboxTokens.has(slug) ? this._mergeDemoResponses(res, formId) : res;
  }

  /**
   * Server-paginated + searchable page of an app form's responses (returns the total matching count).
   * Used by the records grid for fast, large-dataset browsing. Non-demo only (no browser overlay).
   */
  async getAppResponsesPage(slug: string, formId: string, options: { limit: number; offset: number; search?: string; resolve?: boolean; sort?: string; sortDir?: 'asc' | 'desc' }): Promise<ApiResponse<{ responses: unknown[]; count: number; total: number; scope: string }>> {
    if (this._demoMode && await getDemoAppBySlug(slug)) {
      let records = await getDemoRecords(formId);
      const search = options.search?.trim().toLowerCase();
      if (search) {
        records = records.filter((record) =>
          Object.values(record.answers).some((value) => String(value ?? '').toLowerCase().includes(search))
        );
      }
      if (options.sort) {
        const direction = options.sortDir === 'asc' ? 1 : -1;
        records.sort((a, b) =>
          String(a.answers[options.sort!] ?? '').localeCompare(String(b.answers[options.sort!] ?? '')) * direction
        );
      }
      const total = records.length;
      const responses = records.slice(options.offset, options.offset + options.limit);
      return { data: { responses, count: responses.length, total, scope: 'all' } };
    }
    const params = new URLSearchParams();
    params.set('limit', String(options.limit));
    params.set('offset', String(options.offset));
    if (options.search) params.set('search', options.search);
    if (options.resolve) params.set('resolve', 'linked');
    // Server-side column sort — the database orders across ALL rows so it
    // composes with pagination (never a client-side sort of one page).
    if (options.sort) {
      params.set('sort', options.sort);
      params.set('dir', options.sortDir ?? 'desc');
    }
    return this.request(`/app/${seg(slug)}/forms/${seg(formId)}/responses?${params.toString()}`);
  }

  async getAppResponseById(slug: string, formId: string, responseId: string): Promise<ApiResponse<{ response: unknown }>> {
    if (this._demoMode && isDemoLocalId(responseId)) {
      const response = await getDemoRecord(formId, responseId);
      return response ? { data: { response } } : { error: 'Record not found' };
    }
    return this.request(`/app/${seg(slug)}/forms/${seg(formId)}/responses/${seg(responseId)}`);
  }

  async updateAppResponse(slug: string, formId: string, responseId: string, data: Record<string, unknown>): Promise<ApiResponse<{ response: unknown }>> {
    if (this._demoMode && !this._demoSandboxTokens.has(slug)) {
      if (isDemoLocalId(responseId)) {
        const response = await updateDemoRecord(formId, responseId, (data.answers as Record<string, unknown>) ?? {});
        return response ? { data: { response } } : { error: 'Record not found' };
      }
      return { error: 'This is a shared live demo — the seeded data is read-only. Your own entries can be edited.' };
    }
    return this.request(`/app/${seg(slug)}/forms/${seg(formId)}/responses/${seg(responseId)}`, {
      method: 'PUT',
      body: JSON.stringify(data),
    });
  }

  async deleteAppResponse(slug: string, formId: string, responseId: string): Promise<ApiResponse<{ success: boolean }>> {
    if (this._demoMode && !this._demoSandboxTokens.has(slug)) {
      if (isDemoLocalId(responseId)) {
        await deleteDemoRecord(formId, responseId);
        return { data: { success: true } };
      }
      return { error: 'This is a shared live demo — the seeded data is read-only.' };
    }
    return this.request(`/app/${seg(slug)}/forms/${seg(formId)}/responses/${seg(responseId)}`, {
      method: 'DELETE',
    });
  }

  // Linked record lookup
  async lookupLinkedRecords(
    slug: string,
    formId: string,
    options: { targetFormId: string; displayFieldIds?: string[]; searchFieldIds?: string[]; q?: string; limit?: number; offset?: number; ids?: string[] }
  ): Promise<ApiResponse<{ records: LinkedRecord[]; count: number }>> {
    const params = new URLSearchParams();
    params.set('targetFormId', options.targetFormId);
    if (options.displayFieldIds?.length) params.set('displayFieldIds', options.displayFieldIds.join(','));
    if (options.searchFieldIds?.length) params.set('searchFieldIds', options.searchFieldIds.join(','));
    if (options.q) params.set('q', options.q);
    if (options.limit) params.set('limit', String(options.limit));
    if (options.offset) params.set('offset', String(options.offset));
    if (options.ids?.length) params.set('ids', options.ids.join(','));
    const localApp = this._demoMode ? await getDemoAppBySlug(slug) : null;
    const serverResult = localApp
      ? { data: { records: [] as LinkedRecord[], count: 0 } }
      : await this.request<{ records: LinkedRecord[]; count: number }>(`/app/${seg(slug)}/forms/${seg(formId)}/lookup?${params.toString()}`);
    // Demo: records created in this browser live only in the IndexedDB overlay — merge them into
    // the picker so a locally-added client is selectable on a new appointment (local first).
    if (this._demoMode && !this._demoSandboxTokens.has(slug)) {
      try {
        const local = await getDemoRecords(options.targetFormId);
        const q = (options.q || '').toLowerCase();
        const wanted = options.ids ? new Set(options.ids) : null;
        const toDisplay = (answers: Record<string, unknown>): string => {
          if (options.displayFieldIds?.length) {
            const parts = options.displayFieldIds
              .map((id) => answers[id])
              .filter((v) => v != null && v !== '')
              .map((v) => (Array.isArray(v) ? v.join(', ') : String(v)));
            if (parts.length) return parts.join(' - ');
          }
          const first = Object.values(answers).find((v) => typeof v === 'string' && v.trim());
          return typeof first === 'string' ? first : 'New record';
        };
        const localRecords: LinkedRecord[] = local
          .map((r) => ({ id: r.id, display: toDisplay(r.answers || {}), fields: r.answers || {}, submittedAt: r.submittedAt }))
          .filter((r) => (wanted ? wanted.has(r.id) : true))
          .filter((r) => (q ? r.display.toLowerCase().includes(q) : true));
        if (localRecords.length) {
          const server = serverResult.data?.records ?? [];
          return { data: { records: [...localRecords, ...server], count: localRecords.length + (serverResult.data?.count ?? server.length) } };
        }
      } catch { /* overlay unavailable — server results only */ }
    }
    return serverResult;
  }

  /**
   * Owner-scoped linked-record lookup (no app context) — powers linked_record fields on standalone /
   * pack forms. Returns only the caller's own records.
   */
  /** Run a no-code report spec against one of an app's forms (read-only, permission-scoped). */
  async runReport(slug: string, spec: Record<string, unknown>): Promise<ApiResponse<import('../types/app').AppReportResult>> {
    return this.request(`/app/${encodeURIComponent(slug)}/reports/run`, {
      method: 'POST',
      body: JSON.stringify({ spec }),
    });
  }

  /** Run several report specs in one round (a widget dashboard fetches all charts at once). */
  async runReportBatch(slug: string, specs: Record<string, unknown>[]): Promise<ApiResponse<{ results: Array<import('../types/app').AppReportResult & { error?: boolean }> }>> {
    return this.request(`/app/${encodeURIComponent(slug)}/reports/run-batch`, {
      method: 'POST',
      body: JSON.stringify({ specs }),
    });
  }

  /** Owner-scoped report for a form section-screen dashboard (builder preview / play / standalone form). */
  async runFormReport(formId: string, spec: Record<string, unknown>): Promise<ApiResponse<import('../types/app').AppReportResult>> {
    return this.request(`/forms/${encodeURIComponent(formId)}/reports/run`, { method: 'POST', body: JSON.stringify({ spec }) });
  }
  async runFormReportBatch(formId: string, specs: Record<string, unknown>[]): Promise<ApiResponse<{ results: Array<import('../types/app').AppReportResult & { error?: boolean }> }>> {
    return this.request(`/forms/${encodeURIComponent(formId)}/reports/run-batch`, { method: 'POST', body: JSON.stringify({ specs }) });
  }

  /** Anonymous public-link report for a section-screen dashboard (whitelisted fields only, no joins). */
  async runPublicFormReport(formId: string, spec: Record<string, unknown>): Promise<ApiResponse<import('../types/app').AppReportResult>> {
    return this.request(`/public/forms/${encodeURIComponent(formId)}/reports/run`, { method: 'POST', body: JSON.stringify({ spec }) });
  }
  async runPublicFormReportBatch(formId: string, specs: Record<string, unknown>[]): Promise<ApiResponse<{ results: Array<import('../types/app').AppReportResult & { error?: boolean }> }>> {
    return this.request(`/public/forms/${encodeURIComponent(formId)}/reports/run-batch`, { method: 'POST', body: JSON.stringify({ specs }) });
  }

  // ── FormLogic Flows (docs/FORMLOGIC_FLOWS.md §3) ──────────────────────────────────────────
  // Owner CRUD under /apps/{id}; runtime (browser runner) under /app/{slug}.

  async listFlows(appId: string): Promise<ApiResponse<{ flows: FlowDefinition[] }>> {
    if (this._demoMode && isDemoLocalId(appId)) {
      return { data: { flows: await demoApplyFlowOverlay(appId, []) } };
    }
    return this.request(`/apps/${seg(appId)}/flows`);
  }

  async createFlow(
    appId: string,
    data: { name: string; slug?: string; description?: string; flowJson?: WorkflowGraph; enabled?: boolean; nodeCapabilities?: string[] }
  ): Promise<ApiResponse<{ flow: FlowDefinition }>> {
    if (this._demoMode && isDemoLocalId(appId)) {
      const existing = await demoApplyFlowOverlay(appId, []);
      const base = (data.slug || data.name || 'new-automation')
        .toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '') || 'new-automation';
      const taken = new Set(existing.map((flow) => flow.slug));
      let slug = base;
      let suffix = 2;
      while (taken.has(slug)) {
        slug = `${base}-${suffix}`;
        suffix += 1;
      }
      const flow = await demoCreateFlow({
        appId,
        name: data.name,
        slug,
        description: data.description ?? null,
        flowJson: data.flowJson ?? { nodes: [], edges: [] },
        enabled: data.enabled,
        nodeCapabilities: data.nodeCapabilities ?? null,
      });
      return { data: { flow } };
    }
    return this.request(`/apps/${seg(appId)}/flows`, { method: 'POST', body: JSON.stringify(data) });
  }

  async updateFlow(
    appId: string,
    flowId: string,
    data: Partial<{ name: string; slug: string; description: string | null; flowJson: WorkflowGraph; enabled: boolean; nodeCapabilities: string[] | null }>
  ): Promise<ApiResponse<{ flow: FlowDefinition }>> {
    if (this._demoMode && isDemoLocalId(appId)) {
      const flow = (await demoApplyFlowOverlay(appId, [])).find((candidate) => candidate.id === flowId);
      if (!flow) return { error: 'This browser-only automation was not found.', status: 404 };
      return { data: { flow: await demoUpdateFlow(flow, data) } };
    }
    return this.request(`/apps/${seg(appId)}/flows/${seg(flowId)}`, { method: 'PUT', body: JSON.stringify(data) });
  }

  async deleteFlow(appId: string, flowId: string): Promise<ApiResponse<{ success: boolean; trashed?: boolean }>> {
    if (this._demoMode && isDemoLocalId(appId)) {
      const flow = (await demoApplyFlowOverlay(appId, [])).find((candidate) => candidate.id === flowId);
      if (!flow) return { error: 'This browser-only automation was not found.', status: 404 };
      await demoDeleteFlow(flow);
      return { data: { success: true } };
    }
    return this.request(`/apps/${seg(appId)}/flows/${seg(flowId)}`, { method: 'DELETE' });
  }

  async listFlowBindings(appId: string): Promise<ApiResponse<{ bindings: FlowBinding[] }>> {
    if (this._demoMode && isDemoLocalId(appId)) {
      return { data: { bindings: await listDemoAppBindings(appId) } };
    }
    return this.request(`/apps/${seg(appId)}/flow-bindings`);
  }

  async createFlowBinding(appId: string, data: Record<string, unknown>): Promise<ApiResponse<{ binding: FlowBinding }>> {
    if (this._demoMode && isDemoLocalId(appId)) {
      const binding = await createDemoAppBinding(appId, data);
      return binding
        ? { data: { binding } }
        : { error: 'This browser-only demo app was not found.', status: 404 };
    }
    return this.request(`/apps/${seg(appId)}/flow-bindings`, { method: 'POST', body: JSON.stringify(data) });
  }

  async updateFlowBinding(appId: string, bindingId: string, data: Record<string, unknown>): Promise<ApiResponse<{ binding: FlowBinding }>> {
    if (this._demoMode && isDemoLocalId(appId)) {
      const binding = await updateDemoAppBinding(appId, bindingId, data);
      return binding
        ? { data: { binding } }
        : { error: 'This browser-only trigger was not found.', status: 404 };
    }
    return this.request(`/apps/${seg(appId)}/flow-bindings/${seg(bindingId)}`, { method: 'PUT', body: JSON.stringify(data) });
  }

  async deleteFlowBinding(appId: string, bindingId: string): Promise<ApiResponse<{ success: boolean }>> {
    if (this._demoMode && isDemoLocalId(appId)) {
      return await deleteDemoAppBinding(appId, bindingId)
        ? { data: { success: true } }
        : { error: 'This browser-only demo app was not found.', status: 404 };
    }
    return this.request(`/apps/${seg(appId)}/flow-bindings/${seg(bindingId)}`, { method: 'DELETE' });
  }

  /** Paginated run history, newest first (owner-scoped; filter by flowId / bindingId / status). */
  async listFlowRuns(
    appId: string,
    options?: { flowId?: string; bindingId?: string; status?: string; page?: number; limit?: number }
  ): Promise<ApiResponse<{ runs: FlowRunLog[]; page: number; limit: number; total: number }>> {
    if (this._demoMode && isDemoLocalId(appId)) {
      return { data: { runs: [], page: options?.page ?? 1, limit: options?.limit ?? 25, total: 0 } };
    }
    const params = new URLSearchParams();
    if (options?.flowId) params.set('flowId', options.flowId);
    if (options?.bindingId) params.set('bindingId', options.bindingId);
    if (options?.status) params.set('status', options.status);
    if (options?.page) params.set('page', String(options.page));
    if (options?.limit) params.set('limit', String(options.limit));
    const query = params.toString();
    return this.request(`/apps/${seg(appId)}/flow-runs${query ? `?${query}` : ''}`);
  }

  /** Enabled flow definitions + bindings for the app runtime's browser runner (member-gated). */
  async getAppFlows(slug: string): Promise<ApiResponse<RuntimeFlows>> {
    if (this._demoMode) {
      const stored = await getDemoAppBySlug(slug);
      if (stored) {
        const flows = (await demoApplyFlowOverlay(stored.app.id, []))
          .filter((flow) => flow.enabled)
          .map((flow) => ({
            id: flow.id,
            slug: flow.slug,
            name: flow.name,
            engine: flow.engine,
            flowJson: flow.flowJson,
            inputSchema: flow.inputSchema,
            outputSchema: flow.outputSchema,
            nodeCapabilities: flow.nodeCapabilities,
            version: flow.version,
          }));
        const bindings = stored.bindings
          .filter((binding) => binding.enabled)
          .map(({ id, flow, formId, connectorId, event, mode, condition, inputMap, outputActions, timeoutMs, retryPolicy, fallbackPolicy, sortOrder }) => ({
            id, flow, formId, connectorId, event, mode, condition, inputMap, outputActions, timeoutMs, retryPolicy, fallbackPolicy, sortOrder,
          }));
        return { data: { flows, bindings } };
      }
    }
    return this.request(`/app/${encodeURIComponent(slug)}/flows`);
  }

  /**
   * Reserve a run BEFORE executing it — the UNIQUE idempotency key is the cross-tab dedupe gate:
   * 201 {runId} when this caller won the reservation, 200 {runId, idempotent:true} on a replay.
   */
  async reserveFlowRun(
    slug: string,
    payload: {
      flowSlug: string;
      bindingId?: string;
      triggerEvent: string;
      correlationId: string;
      idempotencyKey: string;
      inputSnapshot?: Record<string, unknown>;
      formId?: string;
      responseId?: string;
      /** true = reserve as 'queued' (no execution yet); a runtime claims it later. */
      queued?: boolean;
      /**
       * Run lineage (extensible-flows plan §8.7): the reserving run's parent run and the
       * flow_call node that spawned it. Root/depth are SERVER-derived from the parent row.
       */
      parentRunId?: string;
      callNodeId?: string;
      /**
       * The logic languages this runtime runs (formlogic-python/1). Absent means JavaScript
       * only: a flow with Python code is then refused with 409 language_unsupported.
       */
      logicLanguages?: readonly string[];
    }
  ): Promise<ApiResponse<{ runId: string; idempotent?: boolean; run: FlowRunLog }>> {
    return this.request(`/app/${encodeURIComponent(slug)}/flow-runs`, {
      method: 'POST',
      body: JSON.stringify(payload),
    });
  }

  /** Complete a run: transition running/queued → a terminal status per flow-run-result.schema.json. */
  async completeFlowRun(
    slug: string,
    runId: string,
    payload: { status: FlowRunStatus; result?: Record<string, unknown> | null; error?: FlowRunError | null; instanceId?: string }
  ): Promise<ApiResponse<{ run: FlowRunLog }>> {
    return this.request(`/app/${encodeURIComponent(slug)}/flow-runs/${encodeURIComponent(runId)}`, {
      method: 'PATCH',
      body: JSON.stringify(payload),
    });
  }

  /**
   * Claimable 'queued' runs for this app (member-gated), oldest first — only those whose code
   * is in `logicLanguages` (absent: JavaScript only).
   */
  async listQueuedAppFlowRuns(
    slug: string,
    limit?: number,
    logicLanguages?: readonly string[]
  ): Promise<ApiResponse<{ runs: FlowRunLog[] }>> {
    return this.request(`/app/${encodeURIComponent(slug)}/flow-runs/queued${queuedRunsQuery(limit, logicLanguages)}`);
  }

  /**
   * Claim a queued run for this app (queued→running exactly once): 200 {run, claimed:true},
   * 409 when another runtime — a browser tab or FormLogic Desktop — got there first.
   */
  async claimAppFlowRun(
    slug: string,
    runId: string,
    payload: { runtime: FlowRuntimeKind; instanceId?: string; logicLanguages?: readonly string[] }
  ): Promise<ApiResponse<ClaimResult>> {
    return this.request(`/app/${encodeURIComponent(slug)}/flow-runs/${encodeURIComponent(runId)}/claim`, {
      method: 'POST',
      body: JSON.stringify(payload),
    });
  }

  // ── Remote command relay (docs/API.md §connector:relay) ──────────────────────────────────
  // A web member enqueues a connector command for the owner's paired FormLogic Desktop runtime
  // (member + connector.<connectorId>.<command> grant gated) and reads the outcome back. The
  // desktop agent (Rust, not this client) claims/completes over /api/v1/connector-commands.

  /**
   * Enqueue a connector command for the app owner's desktop runtime. 201 {commandId, status} on a
   * fresh command; 200 {commandId, status, idempotent:true} when idempotencyKey replays an existing
   * one. 403 when the caller lacks the connector.<connectorId>.<command> grant.
   */
  async enqueueConnectorCommand(
    slug: string,
    payload: { connectorId: string; command: string; payload?: Record<string, unknown>; idempotencyKey?: string }
  ): Promise<ApiResponse<{ commandId: string; status: ConnectorCommandStatus; idempotent?: boolean }>> {
    return this.request(`/app/${encodeURIComponent(slug)}/connector-commands`, {
      method: 'POST',
      body: JSON.stringify(payload),
    });
  }

  /** Read a connector command's current status/result/error (member-gated). */
  async getConnectorCommand(slug: string, commandId: string): Promise<ApiResponse<{ command: ConnectorCommand }>> {
    return this.request(`/app/${encodeURIComponent(slug)}/connector-commands/${encodeURIComponent(commandId)}`);
  }

  /**
   * Typed service.invoke for pack-owned sandboxed screens (plan §8.3, APP-503).
   * Only operations the SERVER registry names exist (404 otherwise); each is
   * permission-gated + connector-bound server-side and returns a projection.
   */
  async invokeAppService(
    slug: string,
    operationId: string,
    input?: Record<string, unknown>
  ): Promise<ApiResponse<{ operationId: string; result: unknown }>> {
    return this.request(`/app/${encodeURIComponent(slug)}/service-invoke/${encodeURIComponent(operationId)}`, {
      method: 'POST',
      body: JSON.stringify({ input: input ?? {} }),
    });
  }

  // ── FormLogic Flows — workspace scope (docs/FORMLOGIC_FLOWS.md §8) ────────────────────────
  // App-independent flows owned by the signed-in user (/api/flows, /api/flow-runs); slug is
  // unique per owner across the workspace scope (enforced server-side).

  async listWorkspaceFlows(
    options?: { scope?: 'workspace' | 'all' },
  ): Promise<ApiResponse<{ flows: FlowDefinition[]; bindings?: FlowBinding[]; scope?: 'workspace' | 'all' }>> {
    const query = options?.scope === 'all' ? '?scope=all' : '';
    return this.request(`/flows${query}`);
  }

  async listFlowBindingsForFlow(flowId: string): Promise<ApiResponse<{ bindings: FlowBinding[] }>> {
    if (this._demoMode && isDemoLocalId(flowId)) {
      return { data: { bindings: await listDemoBindingsForFlow(flowId) } };
    }
    return this.request(`/flows/${encodeURIComponent(flowId)}/bindings`);
  }

  async createWorkspaceFlow(
    data: { name: string; slug?: string; description?: string; flowJson?: WorkflowGraph; enabled?: boolean; nodeCapabilities?: string[] }
  ): Promise<ApiResponse<{ flow: FlowDefinition }>> {
    return this.request('/flows', { method: 'POST', body: JSON.stringify(data) });
  }

  async getWorkspaceFlow(flowId: string): Promise<ApiResponse<{ flow: FlowDefinition }>> {
    return this.request(`/flows/${encodeURIComponent(flowId)}`);
  }

  async updateWorkspaceFlow(
    flowId: string,
    data: Partial<{ name: string; slug: string; description: string | null; flowJson: WorkflowGraph; enabled: boolean; nodeCapabilities: string[] | null }>
  ): Promise<ApiResponse<{ flow: FlowDefinition }>> {
    return this.request(`/flows/${encodeURIComponent(flowId)}`, { method: 'PUT', body: JSON.stringify(data) });
  }

  async deleteWorkspaceFlow(flowId: string): Promise<ApiResponse<{ success: boolean; trashed?: boolean }>> {
    return this.request(`/flows/${encodeURIComponent(flowId)}`, { method: 'DELETE' });
  }

  /**
   * Paginated run history across EVERY flow the user owns (workspace + app), newest first.
   * appId filter: an app id, or 'workspace' for workspace-only runs.
   */
  async listMyFlowRuns(
    options?: { flowId?: string; status?: FlowRunStatus; appId?: string; page?: number; offset?: number; limit?: number }
  ): Promise<ApiResponse<{ runs: FlowRunLog[]; page: number; offset: number; limit: number; total: number }>> {
    const params = new URLSearchParams();
    if (options?.flowId) params.set('flowId', options.flowId);
    if (options?.status) params.set('status', options.status);
    if (options?.appId) params.set('appId', options.appId);
    if (options?.page) params.set('page', String(options.page));
    if (options?.offset !== undefined) params.set('offset', String(options.offset));
    if (options?.limit) params.set('limit', String(options.limit));
    const query = params.toString();
    return this.request(`/flow-runs${query ? `?${query}` : ''}`);
  }

  /**
   * Direct children of one run (extensible-flows plan §14.4) — runs a flow_call spawned
   * from it, oldest first. 404 when the run isn't visible to the caller.
   */
  async listFlowRunChildren(
    runId: string,
    options?: { limit?: number; offset?: number }
  ): Promise<ApiResponse<{ runs: FlowRunLog[]; total: number; limit: number; offset: number }>> {
    const params = new URLSearchParams();
    if (options?.limit) params.set('limit', String(options.limit));
    if (options?.offset !== undefined) params.set('offset', String(options.offset));
    const query = params.toString();
    return this.request(`/flow-runs/${encodeURIComponent(runId)}/children${query ? `?${query}` : ''}`);
  }

  /** Claimable 'queued' runs across every flow the user owns, oldest first, filtered as listQueuedAppFlowRuns. */
  async listMyQueuedFlowRuns(limit?: number, logicLanguages?: readonly string[]): Promise<ApiResponse<{ runs: FlowRunLog[] }>> {
    return this.request(`/flow-runs/queued${queuedRunsQuery(limit, logicLanguages)}`);
  }

  // ── Blueprints (extensible-flows plan §11/§14) ──────────────────────────────────────

  // Demo overlay: the demo account SKETCHES locally — demolocal_ blueprints live in the
  // browser (lib/demoLocal.ts mini gateway) because the server is read-only for demo.
  // Undo/proposals/materialise stay server-only and refuse honestly below.

  async listBlueprints(): Promise<ApiResponse<{ blueprints: import('../types/blueprints').Blueprint[] }>> {
    if (this._demoMode) {
      const [server, local] = await Promise.all([
        this.request<{ blueprints: import('../types/blueprints').Blueprint[] }>('/blueprints'),
        listDemoBlueprints(),
      ]);
      return { data: { blueprints: [...local.map((s) => s.row), ...(server.data?.blueprints ?? [])] } };
    }
    return this.request('/blueprints');
  }

  async createBlueprint(payload: { name: string; appId?: string }): Promise<ApiResponse<{ blueprint: import('../types/blueprints').Blueprint }>> {
    if (this._demoMode) {
      const stored = await createDemoBlueprint(payload.name, payload.appId ?? null);
      return { data: { blueprint: stored.row } };
    }
    return this.request('/blueprints', { method: 'POST', body: JSON.stringify(payload) });
  }

  async getBlueprint(blueprintId: string): Promise<ApiResponse<{ blueprint: import('../types/blueprints').Blueprint }>> {
    if (this._demoMode && isDemoLocalId(blueprintId)) {
      const stored = await getDemoBlueprint(blueprintId);
      if (!stored) return { error: 'Diagram not found in this browser', status: 404 };
      return { data: { blueprint: { ...stored.row, elements: stored.elements } } };
    }
    return this.request(`/blueprints/${encodeURIComponent(blueprintId)}`);
  }

  async renameBlueprint(blueprintId: string, name: string): Promise<ApiResponse<{ blueprint: import('../types/blueprints').Blueprint }>> {
    if (this._demoMode && isDemoLocalId(blueprintId)) {
      const stored = await renameDemoBlueprint(blueprintId, name);
      if (!stored) return { error: 'Diagram not found in this browser', status: 404 };
      return { data: { blueprint: stored.row } };
    }
    return this.request(`/blueprints/${encodeURIComponent(blueprintId)}`, { method: 'PATCH', body: JSON.stringify({ name }) });
  }

  async deleteBlueprint(blueprintId: string): Promise<ApiResponse<{ deleted: boolean }>> {
    if (this._demoMode && isDemoLocalId(blueprintId)) {
      await deleteDemoBlueprint(blueprintId);
      return { data: { deleted: true } };
    }
    return this.request(`/blueprints/${encodeURIComponent(blueprintId)}`, { method: 'DELETE' });
  }

  /** §11B O3 Build Timeline: the audited operation log grouped by change set, newest first. */
  async listBlueprintHistory(blueprintId: string, limit = 30): Promise<ApiResponse<{
    history: Array<{
      changeSetId: string; origin: string; actorUserId: string | null; createdAt: string;
      semanticRevision: number | null; operations: Array<{ type: string; targetId: string | null }>;
    }>;
  }>> {
    // Demo-local diagrams keep no operation log (no undo either) — an empty timeline.
    if (this._demoMode && isDemoLocalId(blueprintId)) {
      return { data: { history: [] } };
    }
    return this.request(`/blueprints/${encodeURIComponent(blueprintId)}/history?limit=${limit}`);
  }

  /** §14 undo: apply the newest change set's stored inverses as a new audited batch. */
  async undoBlueprint(blueprintId: string): Promise<ApiResponse<import('../types/blueprints').BlueprintCommitResult & { undid: string }>> {
    if (this._demoMode && isDemoLocalId(blueprintId)) {
      return { error: 'Undo is not available for demo diagrams — they live only in this browser.' };
    }
    return this.request(`/blueprints/${encodeURIComponent(blueprintId)}/undo`, { method: 'POST' });
  }

  // §12 Copilot change sets: proposals parked for approval (the canvas ghost layer).
  async listBlueprintChangeSets(blueprintId: string): Promise<ApiResponse<{
    changeSets: Array<{ id: string; origin: string; summary: string | null; baseSemanticRevision: number; operations: import('../types/blueprints').BlueprintOperation[]; createdAt: string }>;
  }>> {
    // Demo-local diagrams never carry parked proposals (no AI writes them in the demo).
    if (this._demoMode && isDemoLocalId(blueprintId)) {
      return { data: { changeSets: [] } };
    }
    return this.request(`/blueprints/${encodeURIComponent(blueprintId)}/change-sets`);
  }

  async approveBlueprintChangeSet(blueprintId: string, changeSetId: string): Promise<ApiResponse<import('../types/blueprints').BlueprintCommitResult>> {
    return this.request(`/blueprints/${encodeURIComponent(blueprintId)}/change-sets/${encodeURIComponent(changeSetId)}/approve`, { method: 'POST' });
  }

  async discardBlueprintChangeSet(blueprintId: string, changeSetId: string): Promise<ApiResponse<{ discarded: boolean }>> {
    return this.request(`/blueprints/${encodeURIComponent(blueprintId)}/change-sets/${encodeURIComponent(changeSetId)}/discard`, { method: 'POST' });
  }

  /** §11A D3: create the app from the diagram (concept forms → real forms, relations →
   *  linked_record fields, all attached to a NEW app; the blueprint links to it). */
  async materializeBlueprint(blueprintId: string): Promise<ApiResponse<{
    mode: 'created' | 'delta'; appId: string; appSlug: string | null;
    createdFormIds: string[]; reusedFormIds: string[]; relations: number;
    createdFlowIds: string[]; bindings: number; roles: number;
  }>> {
    if (this._demoMode && isDemoLocalId(blueprintId)) {
      return { error: 'Demo diagrams stay in this browser — creating a real app from a diagram needs a free account.' };
    }
    return this.request(`/blueprints/${encodeURIComponent(blueprintId)}/materialize`, { method: 'POST' });
  }

  /**
   * Commit one §14.3 operation batch. Semantic batches carry baseSemanticRevision —
   * a stale value returns 409 {code:'revision_conflict', currentSemanticRevision};
   * layout-only batches omit it (a drag never conflicts with a semantic edit).
   */
  async commitBlueprintOperations(
    blueprintId: string,
    batch: {
      baseSemanticRevision?: number;
      origin?: 'manual' | 'copilot' | 'launcher';
      operations: import('../types/blueprints').BlueprintOperation[];
    }
  ): Promise<ApiResponse<import('../types/blueprints').BlueprintCommitResult>> {
    // Demo-local diagram: the batch runs through the browser mini gateway. The 409
    // conflict shape mirrors the server ({code:'revision_conflict'}) so the canvas's
    // conflict handling behaves identically.
    if (this._demoMode && isDemoLocalId(blueprintId)) {
      const out = await commitDemoBlueprintOperations(blueprintId, batch);
      if (out.ok) return { data: out.result };
      if (out.code === 'revision_conflict') {
        return {
          error: { code: 'revision_conflict', currentSemanticRevision: out.currentSemanticRevision } as unknown as string,
          status: 409,
        };
      }
      return { error: out.code === 'not_found' ? 'Diagram not found in this browser' : (out.message ?? 'Invalid operation batch') };
    }
    return this.request(`/blueprints/${encodeURIComponent(blueprintId)}/operations/commit`, {
      method: 'POST',
      body: JSON.stringify(batch),
    });
  }

  /** Claim a queued run (owner scope — workspace runs + any run of a flow the user owns). */
  /**
   * Owner-scoped run reserve (POST /api/flow-runs) — workspace flow_call children ride
   * this (lineage via parentRunId/callNodeId, plan §8.7). 201 {run, created:true} |
   * 200 {run, created:false, idempotent:true} on an idempotency replay.
   */
  async reserveMyFlowRun(payload: {
    flowSlug: string;
    triggerEvent: string;
    correlationId: string;
    idempotencyKey: string;
    inputSnapshot?: Record<string, unknown>;
    parentRunId?: string;
    callNodeId?: string;
    /** As reserveFlowRun. */
    logicLanguages?: readonly string[];
  }): Promise<ApiResponse<{ run: FlowRunLog; created: boolean; idempotent?: boolean }>> {
    return this.request('/flow-runs', { method: 'POST', body: JSON.stringify(payload) });
  }

  async claimMyFlowRun(
    runId: string,
    payload: { runtime: FlowRuntimeKind; instanceId?: string; logicLanguages?: readonly string[] }
  ): Promise<ApiResponse<ClaimResult>> {
    return this.request(`/flow-runs/${encodeURIComponent(runId)}/claim`, {
      method: 'POST',
      body: JSON.stringify(payload),
    });
  }

  /** Complete a run (owner scope) — running/queued → terminal, per flow-run-result.schema.json. */
  async completeMyFlowRun(
    runId: string,
    payload: { status: FlowRunStatus; result?: Record<string, unknown> | null; error?: FlowRunError | null; instanceId?: string }
  ): Promise<ApiResponse<{ run: FlowRunLog }>> {
    return this.request(`/flow-runs/${encodeURIComponent(runId)}`, {
      method: 'PATCH',
      body: JSON.stringify(payload),
    });
  }

  // ── Flow KV storage (docs/FORMLOGIC_FLOWS.md §9) ─────────────────────────────────────────
  // Owner surface: appId omitted = the user's workspace store; appId set = an app the user
  // OWNS. Caps: value ≤ 64 KiB, ≤ 500 keys per scope. Scopes are labels like 'flow:<slug>'.

  /** List a scope's entries (or every scope when scope is omitted). */
  async listFlowKv(options?: { appId?: string; scope?: string }): Promise<ApiResponse<{ entries: FlowKvEntry[] }>> {
    const params = new URLSearchParams();
    if (options?.appId) params.set('appId', options.appId);
    if (options?.scope) params.set('scope', options.scope);
    const query = params.toString();
    return this.request(`/flow-kv${query ? `?${query}` : ''}`);
  }

  /** Read one key (404 → success:false when absent). */
  async getFlowKv(scope: string, k: string, appId?: string): Promise<ApiResponse<{ entry: FlowKvEntry }>> {
    const params = new URLSearchParams({ scope, k });
    if (appId) params.set('appId', appId);
    return this.request(`/flow-kv?${params.toString()}`);
  }

  /** Upsert one key. */
  async putFlowKv(
    payload: { scope: string; k: string; v: unknown; appId?: string }
  ): Promise<ApiResponse<{ entry: FlowKvEntry }>> {
    return this.request('/flow-kv', { method: 'PUT', body: JSON.stringify(payload) });
  }

  /** Delete one key. */
  async deleteFlowKv(scope: string, k: string, appId?: string): Promise<ApiResponse<{ success: boolean }>> {
    const params = new URLSearchParams({ scope, k });
    if (appId) params.set('appId', appId);
    return this.request(`/flow-kv?${params.toString()}`, { method: 'DELETE' });
  }

  /** Runtime KV read (member-gated; the store is shared app-wide, keyed by the app owner). */
  async getAppFlowKv(
    slug: string,
    options?: { scope?: string; k?: string }
  ): Promise<ApiResponse<{ entry?: FlowKvEntry; entries?: FlowKvEntry[] }>> {
    const params = new URLSearchParams();
    if (options?.scope) params.set('scope', options.scope);
    if (options?.k) params.set('k', options.k);
    const query = params.toString();
    return this.request(`/app/${encodeURIComponent(slug)}/flow-kv${query ? `?${query}` : ''}`);
  }

  /** Runtime KV upsert (member-gated, rate-limited like flow-runs). */
  async putAppFlowKv(
    slug: string,
    payload: { scope: string; k: string; v: unknown }
  ): Promise<ApiResponse<{ entry: FlowKvEntry }>> {
    return this.request(`/app/${encodeURIComponent(slug)}/flow-kv`, {
      method: 'PUT',
      body: JSON.stringify(payload),
    });
  }

  // ── Form flow-bindings (workspace scope on standalone forms — /api/forms/{id}) ────────────
  // Bind the owner's WORKSPACE flows to a form's events (e.g. 'form.submitted'); the server
  // enqueues a 'queued' run per enabled binding after each successful submission (max 5).

  async listFormFlowBindings(formId: string): Promise<ApiResponse<{ bindings: FlowBinding[] }>> {
    // Demo-local forms never exist server-side — return empty rows (the demo overlay's
    // own locally-created bindings still merge in at the call sites) instead of a 404.
    if (this._demoMode && isDemoLocalId(formId)) {
      return { data: { bindings: [] } };
    }
    return this.request(`/forms/${encodeURIComponent(formId)}/flow-bindings`);
  }

  async createFormFlowBinding(formId: string, data: Record<string, unknown>): Promise<ApiResponse<{ binding: FlowBinding }>> {
    return this.request(`/forms/${encodeURIComponent(formId)}/flow-bindings`, { method: 'POST', body: JSON.stringify(data) });
  }

  async updateFormFlowBinding(formId: string, bindingId: string, data: Record<string, unknown>): Promise<ApiResponse<{ binding: FlowBinding }>> {
    return this.request(`/forms/${encodeURIComponent(formId)}/flow-bindings/${encodeURIComponent(bindingId)}`, {
      method: 'PUT',
      body: JSON.stringify(data),
    });
  }

  async deleteFormFlowBinding(formId: string, bindingId: string): Promise<ApiResponse<{ success: boolean }>> {
    return this.request(`/forms/${encodeURIComponent(formId)}/flow-bindings/${encodeURIComponent(bindingId)}`, { method: 'DELETE' });
  }

  async lookupOwnedRecords(
    formId: string,
    options: { targetFormId: string; displayFieldIds?: string[]; searchFieldIds?: string[]; q?: string; limit?: number; offset?: number; ids?: string[] }
  ): Promise<ApiResponse<{ records: LinkedRecord[]; count: number }>> {
    const params = new URLSearchParams();
    params.set('targetFormId', options.targetFormId);
    if (options.displayFieldIds?.length) params.set('displayFieldIds', options.displayFieldIds.join(','));
    if (options.searchFieldIds?.length) params.set('searchFieldIds', options.searchFieldIds.join(','));
    if (options.q) params.set('q', options.q);
    if (options.limit) params.set('limit', String(options.limit));
    if (options.offset) params.set('offset', String(options.offset));
    if (options.ids?.length) params.set('ids', options.ids.join(','));
    return this.request(`/forms/${seg(formId)}/lookup?${params.toString()}`);
  }

  // Related records (inverse relations)
  async getRelatedRecords(slug: string, formId: string, responseId: string, options?: { limit?: number; offset?: number }): Promise<ApiResponse<{ related: Record<string, RelatedRecordGroup> }>> {
    // Demo-local records exist only in this browser — the server 404s on their ids, and nothing
    // server-side can reference them. Empty related-groups → the panel's quiet empty state.
    if (this._demoMode && isDemoLocalId(responseId)) {
      return { data: { related: {} } };
    }
    const params = new URLSearchParams();
    if (options?.limit) params.set('limit', String(options.limit));
    if (options?.offset) params.set('offset', String(options.offset));
    const qs = params.toString();
    return this.request(`/app/${seg(slug)}/forms/${seg(formId)}/responses/${seg(responseId)}/related${qs ? `?${qs}` : ''}`);
  }

  /** Owner-scoped inverse related records (the builder responses page). Same shape as
   *  getRelatedRecords, but authorized by form ownership rather than an app membership. */
  async getOwnerRelatedRecords(formId: string, responseId: string, options?: { limit?: number; offset?: number }): Promise<ApiResponse<{ related: Record<string, RelatedRecordGroup> }>> {
    const params = new URLSearchParams();
    if (options?.limit) params.set('limit', String(options.limit));
    if (options?.offset) params.set('offset', String(options.offset));
    const qs = params.toString();
    return this.request(`/forms/${seg(formId)}/responses/${seg(responseId)}/related${qs ? `?${qs}` : ''}`);
  }

  // Get app responses with resolve option
  async getAppResponsesResolved(slug: string, formId: string, options?: { limit?: number; offset?: number }): Promise<ApiResponse<{ responses: unknown[]; count: number; scope: string }>> {
    if (this._demoMode && await getDemoAppBySlug(slug)) {
      return this.getAppResponses(slug, formId, options);
    }
    const params = new URLSearchParams();
    params.set('resolve', 'linked');
    if (options?.limit) params.set('limit', String(options.limit));
    if (options?.offset) params.set('offset', String(options.offset));
    const res = await this.request<{ responses: unknown[]; count: number; scope: string }>(`/app/${seg(slug)}/forms/${seg(formId)}/responses?${params.toString()}`);
    return this._demoMode && !this._demoSandboxTokens.has(slug) ? this._mergeDemoResponses(res, formId) : res;
  }

  // Get single app response with resolve
  async getAppResponseByIdResolved(slug: string, formId: string, responseId: string): Promise<ApiResponse<{ response: unknown }>> {
    if (this._demoMode && isDemoLocalId(responseId)) {
      const response = await getDemoRecord(formId, responseId);
      return response ? { data: { response } } : { error: 'Record not found' };
    }
    return this.request(`/app/${seg(slug)}/forms/${seg(formId)}/responses/${seg(responseId)}?resolve=linked`);
  }

  // Webhook endpoints
  async getWebhooks(formId: string): Promise<ApiResponse<{ webhooks: Webhook[] }>> {
    return this.request(`/forms/${seg(formId)}/webhooks`);
  }

  async createWebhook(formId: string, data: { url: string; events: string[]; description?: string }): Promise<ApiResponse<{ webhook: Webhook & { secret: string } }>> {
    return this.request(`/forms/${seg(formId)}/webhooks`, {
      method: 'POST',
      body: JSON.stringify(data),
    });
  }

  async updateWebhook(formId: string, webhookId: string, data: Partial<{ url: string; events: string[]; is_active: boolean; description: string }>): Promise<ApiResponse<{ webhook: Webhook }>> {
    return this.request(`/forms/${seg(formId)}/webhooks/${seg(webhookId)}`, {
      method: 'PUT',
      body: JSON.stringify(data),
    });
  }

  async deleteWebhook(formId: string, webhookId: string): Promise<ApiResponse<{ success: boolean }>> {
    return this.request(`/forms/${seg(formId)}/webhooks/${seg(webhookId)}`, {
      method: 'DELETE',
    });
  }

  async getWebhookDeliveries(formId: string, webhookId: string): Promise<ApiResponse<{ deliveries: WebhookDelivery[] }>> {
    return this.request(`/forms/${seg(formId)}/webhooks/${seg(webhookId)}/deliveries`);
  }

  // Pack management. catalogId/versionId (from downloadPack) link the install to
  // its marketplace entry so "Installed" state and update checks work.
  // SAFE-001: approvedConnectorGrants is REQUIRED — the server fails closed (400
  // grant_review_required) without it. Send the reviewed set; [] approves none.
  async importPack(
    pack: PackData,
    opts: { catalogId?: string | null; versionId?: string | null; approvedConnectorGrants: string[] },
  ): Promise<ApiResponse<PackImportResult>> {
    return this.request('/packs/import', {
      method: 'POST',
      body: JSON.stringify({
        pack,
        catalogId: opts.catalogId,
        versionId: opts.versionId,
        approvedConnectorGrants: opts.approvedConnectorGrants,
      }),
    });
  }

  /** Preview a pack's capabilities + server-computed trust BEFORE installing (capability review). */
  async describePack(body: { pack?: unknown; package?: unknown; signature?: string; alg?: string }): Promise<ApiResponse<PackDescribeResult>> {
    return this.request('/packs/describe', { method: 'POST', body: JSON.stringify(body) });
  }

  /**
   * SAFE-001: preview a binary .formlogic ARCHIVE's capabilities + trust BEFORE installing — the server
   * parses + signature-verifies it without importing, so an archive gets the same review as JSON sources.
   */
  async describePackArchive(file: File): Promise<ApiResponse<PackDescribeResult>> {
    const generation = currentSessionGeneration();
    const formData = new FormData();
    formData.append('file', file);
    try {
      const fetchHeaders: Record<string, string> = {};
      const csrfToken = this.getCsrfToken();
      if (csrfToken) fetchHeaders['X-CSRF-Token'] = csrfToken;
      const response = await fetch(`${this.baseUrl}/packs/describe`, {
        method: 'POST',
        body: formData,
        headers: fetchHeaders,
        credentials: 'include',
      });
      const data = await response.json();
      if (!response.ok) {
        if (response.status === 401) this.handleUnauthorized(generation);
        return { error: data.message || 'Failed to review the application package' };
      }
      return { data };
    } catch (error) {
      return { error: error instanceof Error ? error.message : 'Network error' };
    }
  }

  /** Download a whole app as a full .formlogic ARCHIVE (ZIP: manifest + pack + quickjs + signature). */
  async exportAppPackageArchive(appId: string, filename = 'application'): Promise<void> {
    const generation = currentSessionGeneration();
    // Raw fetch bypasses request() — app exports can embed seeded records, so acting mode refuses.
    if (this.isAdminActing()) throw new Error(ApiClient.ACTING_BLOCKED_MESSAGE);
    const response = await fetch(`${this.baseUrl}/apps/${seg(appId)}/export/package`, { credentials: 'include' });
    if (!response.ok) {
      if (response.status === 401) this.handleUnauthorized(generation);
      let message = 'Failed to export application package';
      try { const error = await response.json(); message = error.message || message; } catch { /* non-JSON response */ }
      throw new Error(message);
    }
    const blob = await response.blob();
    const downloadUrl = window.URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = downloadUrl;
    link.download = `${filename}.formlogic`;
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    setTimeout(() => window.URL.revokeObjectURL(downloadUrl), 1000);
  }

  /**
   * Owner data export for an app: 'sqlite' = zip of per-form SQLite snapshots +
   * schema.json + uploads; 'mysql' / 'mssql' = a relational .sql dump (forms as
   * tables, records as rows). Triggers a browser download.
   */
  async exportAppData(appId: string, format: 'sqlite' | 'mysql' | 'mssql', filename = 'app'): Promise<void> {
    const generation = currentSessionGeneration();
    // Raw fetch bypasses request() — record data is never exposed to acting admins.
    if (this.isAdminActing()) throw new Error(ApiClient.ACTING_BLOCKED_MESSAGE);
    const response = await fetch(`${this.baseUrl}/apps/${seg(appId)}/export/data?format=${format}`, { credentials: 'include' });
    if (!response.ok) {
      if (response.status === 401) this.handleUnauthorized(generation);
      let message = 'Failed to export app data';
      try { const error = await response.json(); message = error.message || message; } catch { /* non-JSON response */ }
      throw new Error(message);
    }
    const blob = await response.blob();
    const downloadUrl = window.URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = downloadUrl;
    link.download = format === 'sqlite' ? `${filename}-data.zip` : `${filename}-${format}.sql`;
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    setTimeout(() => window.URL.revokeObjectURL(downloadUrl), 1000);
  }

  /** Import a .formlogic ARCHIVE (ZIP) — the server verifies + extracts it and stamps trust.
   *  SAFE-001: the reviewed connector-grant array is required (rides as a JSON multipart field). */
  async importApplicationPackage(file: File, approvedConnectorGrants: string[]): Promise<ApiResponse<ApplicationPackageImportResult>> {
    const generation = currentSessionGeneration();
    const formData = new FormData();
    formData.append('file', file);
    formData.append('approvedConnectorGrants', JSON.stringify(approvedConnectorGrants));
    try {
      const fetchHeaders: Record<string, string> = {};
      const csrfToken = this.getCsrfToken();
      if (csrfToken) fetchHeaders['X-CSRF-Token'] = csrfToken;
      const response = await fetch(`${this.baseUrl}/application-packages/import`, {
        method: 'POST',
        body: formData,
        headers: fetchHeaders,
        credentials: 'include',
      });
      const data = await response.json();
      if (!response.ok) {
        if (response.status === 401) this.handleUnauthorized(generation);
        return { error: data.message || 'Failed to import application package' };
      }
      return { data };
    } catch (error) {
      return { error: error instanceof Error ? error.message : 'Network error' };
    }
  }

  /**
   * Import a signed Application Package ENVELOPE (JSON). The whole envelope is sent so the SERVER verifies
   * the signature and stamps trust — a client-side trust claim is never trusted.
   * SAFE-001: the reviewed connector-grant array is required (the server fails closed without it).
   */
  async importSignedPackage(envelope: Record<string, unknown>, approvedConnectorGrants: string[]): Promise<ApiResponse<ApplicationPackageImportResult>> {
    return this.request('/application-packages/import', {
      method: 'POST',
      body: JSON.stringify({ ...envelope, approvedConnectorGrants }),
    });
  }

  /**
   * ADR-010 / FLOW-204: the owner's installed contributed flow-node definitions — the flow
   * editor's installed-package provider source. Presentation only until compilation lands.
   */
  async listFlowNodeDefinitions(): Promise<ApiResponse<{ definitions: InstalledFlowNodeDefinition[] }>> {
    return this.request('/flow-node-definitions');
  }

  /**
   * RUN-301: server-authoritative flow compilation — diagnostics, canonical IR, and definition
   * locks for an OWNED flow. The browser executes the returned IR for flows with contributed
   * nodes (the compiler is the ONLY lowering authority; there is no client-side compile path).
   */
  async compileFlow(flowId: string): Promise<ApiResponse<FlowCompileResult>> {
    return this.request(`/flows/${seg(flowId)}/compile`, { method: 'POST' });
  }

  /**
   * PKG-106: propose an install plan for an Application Package v2 aggregate — the server
   * stores the EXACT reviewed bytes and returns the review (trust, capabilities, dependency
   * resolution) plus a digest the confirm must echo. Review-only: nothing installs.
   */
  async proposePackageInstallPlan(envelope: Record<string, unknown>): Promise<ApiResponse<PackageInstallPlan>> {
    return this.request('/packages/install-plans', { method: 'POST', body: JSON.stringify(envelope) });
  }

  /** PKG-106: confirm (commit) a proposed plan — digest-bound, single-use, grants required. */
  async confirmPackageInstallPlan(planId: string, opts: { planDigest: string; approvedConnectorGrants: string[] }): Promise<ApiResponse<ApplicationPackageImportResult>> {
    return this.request(`/packages/install-plans/${seg(planId)}/confirm`, { method: 'POST', body: JSON.stringify(opts) });
  }

  /** PKG-106: discard a proposed plan (fire-and-forget from review UIs). */
  async cancelPackageInstallPlan(planId: string): Promise<ApiResponse<{ success: boolean }>> {
    return this.request(`/packages/install-plans/${seg(planId)}/cancel`, { method: 'POST' });
  }

  /**
   * ADR-010 §13.1: one v2 installation's immutable receipt, contributed nodes, and both
   * dependency directions. Management surface — readable even while the v2 kill switch is off.
   */
  async getPackageInstallation(installationId: string): Promise<ApiResponse<{ installation: PackageInstallationDetail }>> {
    return this.request(`/package-installations/${seg(installationId)}`);
  }

  /**
   * SRV-405: the service slots an installed package DECLARES, each with its current binding.
   * A contributed service-action node stays refused at compile until its slot is bound.
   */
  async getPackageServiceBindings(installationId: string): Promise<ApiResponse<{ slots: PackageServiceSlot[] }>> {
    return this.request(`/package-installations/${seg(installationId)}/service-bindings`);
  }

  /** SRV-405: fill a declared slot with a service definition on a connection. */
  async bindPackageServiceSlot(
    installationId: string,
    slot: string,
    binding: { definitionId: string; connection: string },
  ): Promise<ApiResponse<{ success: boolean }>> {
    return this.request(`/package-installations/${seg(installationId)}/service-bindings/${encodeURIComponent(slot)}`, {
      method: 'PUT',
      body: JSON.stringify(binding),
    });
  }

  /** DESK-502/MKT-604: the owner's device install jobs (progress, outcome, cancel). */
  async listPackageJobs(): Promise<ApiResponse<{ jobs: PackageInstallJob[] }>> {
    return this.request('/package-jobs');
  }

  async getPackageJob(jobId: string): Promise<ApiResponse<{ job: PackageInstallJob }>> {
    return this.request(`/package-jobs/${seg(jobId)}`);
  }

  async cancelPackageJob(jobId: string): Promise<ApiResponse<{ success: boolean }>> {
    return this.request(`/package-jobs/${seg(jobId)}/cancel`, { method: 'POST' });
  }

  /** SRV-405: clear a slot's binding (its nodes go back to refusing at compile). */
  async unbindPackageServiceSlot(installationId: string, slot: string): Promise<ApiResponse<{ success: boolean }>> {
    return this.request(`/package-installations/${seg(installationId)}/service-bindings/${encodeURIComponent(slot)}`, { method: 'DELETE' });
  }

  /** Export a whole app (forms + screens + scripts + roles) as a self-contained pack. */
  async exportApp(appId: string): Promise<ApiResponse<{ pack: PackData }>> {
    return this.request(`/apps/${seg(appId)}/export`);
  }

  /** Bundled sample apps for the "Try a sample app" gallery. */
  async getSampleApps(): Promise<ApiResponse<{ samples: Array<{ id: string; name: string; description: string; formCount: number }> }>> {
    return this.request('/sample-apps');
  }
  /** Install a bundled sample app into the current account (a fresh copy). */
  async installSampleApp(id: string): Promise<ApiResponse<{ success: boolean; apps: Array<{ id: string; name: string }>; forms: Array<{ id: string; title: string }> }>> {
    return this.request(`/sample-apps/${seg(id)}/install`, { method: 'POST' });
  }

  async getInstalledPacks(): Promise<ApiResponse<{ installations: PackInstallation[] }>> {
    return this.request('/packs/installed');
  }

  /** `withoutCopy`: only after the recycle bin refused one (`bin_unavailable`) and the person chose to go on. What can be copied still is. */
  async uninstallPack(installationId: string, opts: { withoutCopy?: boolean } = {}): Promise<ApiResponse<PackUninstallResult>> {
    return this.request(`/packs/${seg(installationId)}${opts.withoutCopy ? '?withoutCopy=1' : ''}`, { method: 'DELETE' });
  }

  // Pack Marketplace
  async browsePacks(params?: { search?: string; industry?: string; category?: string; tag?: string; itemType?: string; pricing?: string; compatibleWith?: string; sort?: string; page?: number; limit?: number }): Promise<ApiResponse<PackCatalogBrowseResult>> {
    const qs = new URLSearchParams();
    if (params?.search) qs.set('search', params.search);
    if (params?.category) qs.set('category', params.category);
    if (params?.industry) qs.set('industry', params.industry);
    if (params?.tag) qs.set('tag', params.tag);
    if (params?.itemType) qs.set('itemType', params.itemType);
    if (params?.pricing) qs.set('pricing', params.pricing);
    if (params?.compatibleWith) qs.set('compatibleWith', params.compatibleWith);
    if (params?.sort) qs.set('sort', params.sort);
    if (params?.page) qs.set('page', String(params.page));
    if (params?.limit) qs.set('limit', String(params.limit));
    const q = qs.toString();
    return this.request(`/packs/catalog${q ? `?${q}` : ''}`);
  }

  suiteDirectory() {
    return this.request<SuiteDirectory>('/suites');
  }

  suiteDetail(slug: string) {
    return this.request<SuiteDetail>('/suites/' + seg(slug));
  }

  suiteContext() {
    return this.request<SuiteContext>('/suite-context');
  }

  suitePlan(input: PlanInput, installationId?: string) {
    return this.request<SuitePlan>(installationId
      ? '/suite-installations/' + seg(installationId) + '/change-plan'
      : '/suite-plans', { method: 'POST', body: JSON.stringify(input) });
  }

  installSuite(plan: SuitePlan) {
    return this.request<{ jobId: string }>('/suite-plans/' + seg(plan.planId) + '/install', {
      method: 'POST',
      headers: { 'Idempotency-Key': 'suite-' + plan.planId },
      body: JSON.stringify({ digest: plan.digest }),
    });
  }

  suiteJob(jobId: string, action?: 'retry' | 'cancel') {
    return this.request<SuiteJob>('/suite-jobs/' + seg(jobId) + (action ? '/' + action : ''),
      action ? { method: 'POST', body: '{}' } : {});
  }

  suiteHome(id: string) {
    return this.request<SuiteHome>('/suite-installations/' + seg(id));
  }

  suiteSetup<T>(suite: string, body: object) {
    return this.request<T>('/suite-installations/' + seg(suite) + '/setup', {
      method: 'POST', body: JSON.stringify(body), cache: 'no-store', referrerPolicy: 'no-referrer',
    });
  }

  suiteHandoff(input: HandoffRequest) {
    return this.request<HandoffReceipt>('/suite-handoffs', {
      method: 'POST', body: JSON.stringify(input), cache: 'no-store', referrerPolicy: 'no-referrer',
    });
  }

  suiteReview(id: string, decisions: SuiteDecision[]) {
    return this.request<{ results: DecisionResult[] }>('/suite-installations/' + seg(id) + '/review',
      { method: 'POST', body: JSON.stringify({ decisions }) });
  }

  async industries(slug?: string): Promise<ApiResponse<IndustryDirectory>> {
    return this.request(slug ? '/industries/' + encodeURIComponent(slug) : '/industries');
  }

  async getPackFacets(itemType?: string): Promise<ApiResponse<PackFacets>> {
    return this.request('/packs/catalog/facets' + (itemType ? '?itemType=' + encodeURIComponent(itemType) : ''));
  }

  async getPackDetail(slug: string): Promise<ApiResponse<{ pack: CatalogPack & { versions: PackVersionInfo[]; formTitles?: string[]; appNames?: string[]; compatiblePlugins?: CatalogPack[] } }>> {
    return this.request(`/packs/catalog/${seg(slug)}`);
  }

  async publishPack(data: { pack: PackData; name: string; description?: string; tags?: string[]; icon?: string; category?: string; visibility?: string; version?: string; changelog?: string; slug?: string }): Promise<ApiResponse<{ success: boolean; catalogId: string; versionId: string; slug: string }>> {
    return this.request('/packs/catalog', {
      method: 'POST',
      body: JSON.stringify(data),
    });
  }

  async publishPackVersion(slug: string, data: { pack: PackData; version: string; changelog?: string }): Promise<ApiResponse<{ success: boolean; versionId: string; version: string }>> {
    return this.request(`/packs/catalog/${seg(slug)}/versions`, {
      method: 'POST',
      body: JSON.stringify(data),
    });
  }

  async updatePackMeta(slug: string, meta: Partial<{ name: string; description: string; icon: string; tags: string[]; category: string; visibility: string }>): Promise<ApiResponse<{ success: boolean }>> {
    return this.request(`/packs/catalog/${seg(slug)}`, {
      method: 'PUT',
      body: JSON.stringify(meta),
    });
  }

  async archivePack(slug: string): Promise<ApiResponse<{ success: boolean }>> {
    return this.request(`/packs/catalog/${seg(slug)}`, { method: 'DELETE' });
  }

  async getMyPacks(): Promise<ApiResponse<{ packs: CatalogPack[] }>> {
    return this.request('/packs/catalog/mine');
  }

  async downloadPack(slug: string, versionId?: string): Promise<ApiResponse<{ pack: PackData; version: string; catalogId: string | null; versionId: string | null }>> {
    const qs = versionId ? `?version=${encodeURIComponent(versionId)}` : '';
    return this.request(`/packs/catalog/${seg(slug)}/download${qs}`);
  }

  async uploadPackZip(file: File): Promise<ApiResponse<{ success: boolean; pack: PackData; formCount: number; appCount: number }>> {
    const generation = currentSessionGeneration();
    const url = `${this.baseUrl}/packs/catalog/upload`;
    const formData = new FormData();
    formData.append('file', file);

    try {
      const fetchHeaders: Record<string, string> = {};
      const csrfToken = this.getCsrfToken();
      if (csrfToken) {
        fetchHeaders['X-CSRF-Token'] = csrfToken;
      }

      const response = await fetch(url, {
        method: 'POST',
        body: formData,
        headers: fetchHeaders,
        credentials: 'include',
      });

      const data = await response.json();
      if (!response.ok) {
        if (response.status === 401) this.handleUnauthorized(generation);
        return { error: data.message || 'Failed to upload pack' };
      }
      return { data };
    } catch (error) {
      return { error: error instanceof Error ? error.message : 'Network error' };
    }
  }

  /**
   * MKT-602: ask the server to bootstrap an EMPTY marketplace catalog from its own official
   * packs. Takes no payload by design — the client does not get to say what "official" is.
   */
  async seedOfficialPacks(): Promise<ApiResponse<{ success: boolean; seeded: number }>> {
    return this.request('/packs/catalog/seed', { method: 'POST' });
  }

  // Pack Ratings
  async ratePack(slug: string, rating: number, review?: string): Promise<ApiResponse<{ success: boolean; rating: { id: string; rating: number; review: string | null } }>> {
    return this.request(`/packs/catalog/${seg(slug)}/ratings`, {
      method: 'POST',
      body: JSON.stringify({ rating, review }),
    });
  }

  async getPackRatings(slug: string, page?: number): Promise<ApiResponse<PackRatingsResult>> {
    const qs = page ? `?page=${page}` : '';
    return this.request(`/packs/catalog/${seg(slug)}/ratings${qs}`);
  }

  async deletePackRating(slug: string): Promise<ApiResponse<{ success: boolean }>> {
    return this.request(`/packs/catalog/${seg(slug)}/ratings`, { method: 'DELETE' });
  }

  // Marketplace SoftN Publishing, Private Sandboxed Demos, Commerce & Modular Plugins
  async publishSoftnToMarketplace(input: {
    file?: File;
    sourceAppId?: string;
    name: string;
    description?: string;
    itemType: 'softn_app' | 'plugin';
    sourceVisibility: 'private' | 'open';
    billingModel: 'free' | 'one_time' | 'subscription';
    priceCents?: number;
    currency?: string;
    demoEnabled?: boolean;
    compatibleWith?: string;
    category?: string;
    tags?: string[];
    version?: string;
    changelog?: string;
    icon?: string;
    visibility?: 'public' | 'unlisted' | 'private';
  }): Promise<ApiResponse<{
    success: boolean;
    catalogId: string;
    versionId: string;
    slug: string;
    itemType: string;
    sourceVisibility: 'private' | 'open';
    renderMode: 'dom_ssr' | 'sandbox_web';
    hasBackend: boolean;
    backendRuntime: string | null;
    demoEnabled: boolean;
  }>> {
    if (input.file) {
      const generation = currentSessionGeneration();
      const url = `${this.baseUrl}/packs/catalog/publish-softn`;
      const formData = new FormData();
      formData.append('file', input.file);
      formData.append('name', input.name);
      if (input.description) formData.append('description', input.description);
      formData.append('itemType', input.itemType);
      formData.append('sourceVisibility', input.sourceVisibility);
      formData.append('billingModel', input.billingModel);
      formData.append('priceCents', String(input.priceCents ?? 0));
      formData.append('currency', input.currency ?? 'USD');
      formData.append('demoEnabled', input.demoEnabled !== false ? 'true' : 'false');
      if (input.compatibleWith) formData.append('compatibleWith', input.compatibleWith);
      if (input.category) formData.append('category', input.category);
      if (input.tags?.length) formData.append('tags', JSON.stringify(input.tags));
      if (input.version) formData.append('version', input.version);
      if (input.changelog) formData.append('changelog', input.changelog);
      if (input.icon) formData.append('icon', input.icon);
      if (input.visibility) formData.append('visibility', input.visibility);

      try {
        const fetchHeaders: Record<string, string> = {};
        const csrfToken = this.getCsrfToken();
        if (csrfToken) fetchHeaders['X-CSRF-Token'] = csrfToken;
        const response = await fetch(url, {
          method: 'POST',
          body: formData,
          headers: fetchHeaders,
          credentials: 'include',
        });
        const data = await response.json();
        if (!response.ok) {
          if (response.status === 401) this.handleUnauthorized(generation);
          return { error: data.message || 'Failed to publish to marketplace', status: response.status };
        }
        return { data };
      } catch (error) {
        return { error: error instanceof Error ? error.message : 'Network error' };
      }
    }

    return this.request('/packs/catalog/publish-softn', {
      method: 'POST',
      body: JSON.stringify(input),
    });
  }

  private async previewRequest<T>(endpoint: string, timeoutMs: number, options: RequestInit = {}): Promise<ApiResponse<T>> {
    if (typeof AbortSignal.timeout === 'function') {
      return this.request<T>(endpoint, { ...options, signal: AbortSignal.timeout(timeoutMs) });
    }
    // Older browsers and embedded webviews may support abortable fetch without timeout().
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), timeoutMs);
    try {
      return await this.request<T>(endpoint, { ...options, signal: controller.signal });
    } finally {
      clearTimeout(timer);
    }
  }

  async startMarketplaceDemo(slug: string): Promise<ApiResponse<MarketplaceDemoSession>> {
    return this.previewRequest(`/packs/catalog/${seg(slug)}/demo/session`, 60_000, { method: 'POST' });
  }

  async resetMarketplaceDemo(slug: string, token: string): Promise<ApiResponse<{ reset: boolean; expiresAt: string }>> {
    return this.previewRequest(`/packs/catalog/${seg(slug)}/demo/reset`, 25_000, {
      method: 'POST',
      body: JSON.stringify({ token }),
    });
  }

  async getMarketplaceDemoTables(slug: string, token: string): Promise<ApiResponse<MarketplaceDemoTablesResult>> {
    return this.previewRequest(`/packs/catalog/${seg(slug)}/demo/tables?token=${encodeURIComponent(token)}`, 15_000);
  }

  async createMarketplaceDemoRecord(
    slug: string,
    token: string,
    table: string,
    values: Record<string, unknown>,
  ): Promise<ApiResponse<{ record: Record<string, unknown> }>> {
    return this.request(`/packs/catalog/${seg(slug)}/demo/records`, {
      method: 'POST',
      body: JSON.stringify({ token, table, values }),
    });
  }

  async updateMarketplaceDemoRecord(
    slug: string,
    token: string,
    table: string,
    id: string | number,
    values: Record<string, unknown>,
  ): Promise<ApiResponse<{ record: Record<string, unknown> }>> {
    return this.request(`/packs/catalog/${seg(slug)}/demo/records`, {
      method: 'PUT',
      body: JSON.stringify({ token, table, id, values }),
    });
  }

  async deleteMarketplaceDemoRecord(
    slug: string,
    token: string,
    table: string,
    id: string | number,
  ): Promise<ApiResponse<{ deleted: boolean }>> {
    return this.request(`/packs/catalog/${seg(slug)}/demo/records`, {
      method: 'DELETE',
      body: JSON.stringify({ token, table, id }),
    });
  }

  async purchaseMarketplaceItem(slug: string, options?: { provider?: string; paymentRef?: string }): Promise<ApiResponse<{ success: boolean; license: MarketplaceLicense }>> {
    return this.request(`/packs/catalog/${seg(slug)}/purchase`, {
      method: 'POST',
      body: JSON.stringify(options ?? {}),
    });
  }

  async getSoftnInstallOptions(slug: string): Promise<ApiResponse<{
    revision: string;
    hasInstallation: boolean;
    instances: Array<{ id: string; name: string; version: string; kind: 'softn' | 'reports' }>;
    targets: Array<{ id: string; name: string; reason: string | null }>;
  }>> {
    return this.request(`/packs/catalog/${seg(slug)}/install-options`);
  }

  async installMarketplaceItem(slug: string, options?: {
    appName?: string;
    name?: string;
    mode?: 'bundle' | 'softn_only' | 'link_forms';
    revision?: string;
    copyId?: string;
    targetAppId?: string;
    attachToAppId?: string;
    shareDatabase?: boolean;
  }): Promise<ApiResponse<{
    success: boolean;
    kind?: 'softn_app' | 'plugin';
    itemType?: string;
    mode?: string;
    installationId?: string;
    app?: { id: string; name: string; slug: string; status: string } | null;
    softnApp?: { id: string; name: string; slug: string; status: string } | null;
    managementApp?: { id: string; name: string; slug: string; status: string } | null;
    apps?: Array<{ id: string; name: string }>;
    forms?: Array<{ id: string; title: string }>;
    plugin?: MemberPlugin;
    attachment?: AppPluginAttachment | null;
    license?: MarketplaceLicense;
    sourceProtected: boolean;
  }>> {
    return this.request(`/packs/catalog/${seg(slug)}/install`, {
      method: 'POST',
      body: JSON.stringify(options ?? {}),
    });
  }

  async getMarketplaceLicenses(): Promise<ApiResponse<{ licenses: MarketplaceLicense[] }>> {
    return this.request('/marketplace/licenses');
  }

  async getMarketplaceSellerSales(): Promise<ApiResponse<MarketplaceSellerStats>> {
    return this.request('/marketplace/sales');
  }

  async listMemberPlugins(): Promise<ApiResponse<{ plugins: MemberPlugin[] }>> {
    return this.request('/member-plugins');
  }

  async updateMemberPlugin(pluginId: string, data: { enabled?: boolean; settings?: Record<string, unknown> }): Promise<ApiResponse<{ plugin: MemberPlugin }>> {
    return this.request(`/member-plugins/${seg(pluginId)}`, {
      method: 'PUT',
      body: JSON.stringify(data),
    });
  }

  async uninstallMemberPlugin(pluginId: string): Promise<ApiResponse<{ success: boolean }>> {
    return this.request(`/member-plugins/${seg(pluginId)}`, { method: 'DELETE' });
  }

  async invokeMemberPlugin(pluginId: string, payload: { method?: string; path: string; query?: Record<string, string>; body?: unknown; appId?: string }): Promise<ApiResponse<unknown>> {
    return this.request(`/member-plugins/${seg(pluginId)}/request`, {
      method: 'POST',
      body: JSON.stringify(payload),
    });
  }

  async listAppPlugins(appId: string): Promise<ApiResponse<{ plugins: AppPluginAttachment[]; installedPlugins: MemberPlugin[] }>> {
    return this.request(`/apps/${seg(appId)}/plugins`);
  }

  async attachAppPlugin(appId: string, data: { memberPluginId: string; enabled?: boolean; shareDatabase?: boolean; mountPoint?: string; config?: Record<string, unknown> }): Promise<ApiResponse<{ plugin: AppPluginAttachment }>> {
    return this.request(`/apps/${seg(appId)}/plugins`, {
      method: 'POST',
      body: JSON.stringify(data),
    });
  }

  async updateAppPlugin(appId: string, memberPluginId: string, data: { enabled?: boolean; shareDatabase?: boolean; mountPoint?: string; config?: Record<string, unknown> }): Promise<ApiResponse<{ plugin: AppPluginAttachment }>> {
    return this.request(`/apps/${seg(appId)}/plugins/${seg(memberPluginId)}`, {
      method: 'PUT',
      body: JSON.stringify(data),
    });
  }

  async detachAppPlugin(appId: string, memberPluginId: string): Promise<ApiResponse<{ success: boolean }>> {
    return this.request(`/apps/${seg(appId)}/plugins/${seg(memberPluginId)}`, { method: 'DELETE' });
  }

  // File upload for form responses
  async uploadFile(formId: string, file: File, fieldId?: string): Promise<ApiResponse<UploadedFileMetadata>> {
    const generation = currentSessionGeneration();
    // Raw fetch bypasses request() — enforce the acting-mode boundary explicitly.
    if (this.isAdminActing()) return { error: ApiClient.ACTING_BLOCKED_MESSAGE, status: 403 };
    const url = `${this.baseUrl}/forms/${seg(formId)}/upload`;
    const formData = new FormData();
    formData.append('file', file);
    if (fieldId) formData.append('fieldId', fieldId);

    try {
      const fetchHeaders: Record<string, string> = {};
      const csrfToken = this.getCsrfToken();
      if (csrfToken) {
        fetchHeaders['X-CSRF-Token'] = csrfToken;
      }

      const response = await fetch(url, {
        method: 'POST',
        body: formData,
        headers: fetchHeaders,
        credentials: 'include',
      });

      const data = await response.json();
      if (!response.ok) {
        if (response.status === 401) this.handleUnauthorized(generation);
        return { error: data.message || 'Failed to upload file' };
      }
      return { data };
    } catch (error) {
      return { error: error instanceof Error ? error.message : 'Network error' };
    }
  }

  async uploadAppFile(slug: string, formId: string, file: File, fieldId?: string): Promise<ApiResponse<UploadedFileMetadata>> {
    const generation = currentSessionGeneration();
    // Raw fetch bypasses request() — enforce the acting-mode boundary explicitly.
    if (this.isAdminActing()) return { error: ApiClient.ACTING_BLOCKED_MESSAGE, status: 403 };
    const url = `${this.baseUrl}/app/${seg(slug)}/forms/${seg(formId)}/upload`;
    const formData = new FormData();
    formData.append('file', file);
    if (fieldId) formData.append('fieldId', fieldId);

    try {
      const fetchHeaders: Record<string, string> = {};
      const csrfToken = this.getCsrfToken();
      if (csrfToken) {
        fetchHeaders['X-CSRF-Token'] = csrfToken;
      }

      const response = await fetch(url, {
        method: 'POST',
        body: formData,
        headers: fetchHeaders,
        credentials: 'include',
      });

      const data = await response.json();
      if (!response.ok) {
        if (response.status === 401) this.handleUnauthorized(generation);
        return { error: data.message || 'Failed to upload file' };
      }
      return { data };
    } catch (error) {
      return { error: error instanceof Error ? error.message : 'Network error' };
    }
  }

  // CSV import
  async parseImportCsv(formId: string, file: File): Promise<ApiResponse<CsvParseResult>> {
    const generation = currentSessionGeneration();
    // Raw fetch bypasses request() — enforce the acting-mode boundary explicitly.
    if (this.isAdminActing()) return { error: ApiClient.ACTING_BLOCKED_MESSAGE, status: 403 };
    const url = `${this.baseUrl}/forms/${seg(formId)}/responses/import`;
    const formData = new FormData();
    formData.append('file', file);

    try {
      const fetchHeaders: Record<string, string> = {};
      const csrfToken = this.getCsrfToken();
      if (csrfToken) {
        fetchHeaders['X-CSRF-Token'] = csrfToken;
      }

      const response = await fetch(url, {
        method: 'POST',
        body: formData,
        headers: fetchHeaders,
        credentials: 'include',
      });

      const data = await response.json();
      if (!response.ok) {
        if (response.status === 401) this.handleUnauthorized(generation);
        return { error: data.message || 'Failed to parse CSV' };
      }
      return { data: previewCellsOf(data) };
    } catch (error) {
      return { error: error instanceof Error ? error.message : 'Network error' };
    }
  }

  /**
   * `columns` holds a field id, or 'skip', for each column of the file in order. A server from
   * before v0.1.21 knows only `columnMapping`, by heading, and would read `columns` alone as a
   * request for another preview, so it goes beside them. A newer server ignores it.
   */
  async importCsv(formId: string, file: File, columns: string[], headers: string[] = []): Promise<ApiResponse<CsvImportResult>> {
    const generation = currentSessionGeneration();
    // Raw fetch bypasses request() — enforce the acting-mode boundary explicitly.
    if (this.isAdminActing()) return { error: ApiClient.ACTING_BLOCKED_MESSAGE, status: 403 };
    const url = `${this.baseUrl}/forms/${seg(formId)}/responses/import`;
    const formData = new FormData();
    formData.append('file', file);
    formData.append('columns', JSON.stringify(columns));
    formData.append('columnMapping', JSON.stringify(Object.fromEntries(
      headers.flatMap((heading, column) => (columns[column] && columns[column] !== 'skip' ? [[heading, columns[column]]] : []))
    )));

    try {
      const fetchHeaders: Record<string, string> = {};
      const csrfToken = this.getCsrfToken();
      if (csrfToken) {
        fetchHeaders['X-CSRF-Token'] = csrfToken;
      }

      const response = await fetch(url, {
        method: 'POST',
        body: formData,
        headers: fetchHeaders,
        credentials: 'include',
      });

      const data = await response.json();
      if (!response.ok) {
        if (response.status === 401) this.handleUnauthorized(generation);
        return { error: data.message || 'Failed to import CSV' };
      }
      return { data };
    } catch (error) {
      return { error: error instanceof Error ? error.message : 'Network error' };
    }
  }

  /**
   * Batch-import structured JSON rows into an owned form (up to 500 rows/request),
   * returning created responseIds keyed by index / clientKey and syncing linked_record links.
   */
  async batchImportResponses(
    formId: string,
    rows: BatchImportRowInput[],
    options?: { deferLinkFields?: string[] },
  ): Promise<ApiResponse<BatchImportResult>> {
    return this.request<BatchImportResult>(`/forms/${seg(formId)}/responses/batch-import`, {
      method: 'POST',
      body: JSON.stringify({
        rows,
        ...(options?.deferLinkFields?.length ? { deferLinkFields: options.deferLinkFields } : {}),
      }),
    });
  }

  /** Pass-2 batch patch for cyclic / self-referencing linked_record fields after migration import. */
  async batchPatchResponseLinks(
    formId: string,
    updates: Array<{ responseId: string; links: Record<string, string | string[] | null> }>,
  ): Promise<ApiResponse<BatchPatchLinksResult>> {
    return this.request<BatchPatchLinksResult>(`/forms/${seg(formId)}/responses/batch-links`, {
      method: 'PATCH',
      body: JSON.stringify({ updates }),
    });
  }

  // Audit verification
  async verifyAuditIntegrity(): Promise<ApiResponse<AuditVerifyResult>> {
    return this.request('/admin/audit/verify');
  }

  // Form version endpoints
  async getFormVersions(formId: string, page?: { limit: number; offset: number }): Promise<ApiResponse<{ versions: FormVersion[] }>> {
    return this.request(`/forms/${seg(formId)}/versions${page ? `?limit=${page.limit}&offset=${page.offset}` : ''}`);
  }

  async getFormVersion(formId: string, version: number): Promise<ApiResponse<{ version: FormVersion }>> {
    return this.request(`/forms/${seg(formId)}/versions/${seg(version)}`);
  }

  async restoreFormVersion(formId: string, version: number, force = false): Promise<ApiResponse<{ form: Form }>> {
    return this.request(`/forms/${seg(formId)}/versions/${seg(version)}/restore`, {
      method: 'POST',
      body: JSON.stringify({ force }),
    });
  }

  // API Key management
  async getApiKeys(): Promise<ApiResponse<{ keys: ApiKey[] }>> {
    return this.request('/api-keys');
  }

  async createApiKey(data: { name: string; scopes: string[]; formIds?: string[]; expiresAt?: string }): Promise<ApiResponse<{ key: ApiKeyCreated }>> {
    return this.request('/api-keys', {
      method: 'POST',
      body: JSON.stringify(data),
    });
  }

  async revokeApiKey(id: string): Promise<ApiResponse<{ success: boolean }>> {
    return this.request(`/api-keys/${seg(id)}`, {
      method: 'DELETE',
    });
  }

  // Linked FormLogic Desktop installs
  async getDesktopConnections(): Promise<ApiResponse<{ connections: DesktopConnection[] }>> {
    return this.request('/desktop-connections');
  }

  async revokeDesktopConnection(id: string): Promise<ApiResponse<{ success: boolean }>> {
    return this.request(`/desktop-connections/${seg(id)}`, { method: 'DELETE' });
  }

  // ── Desktop AI E2E tunnel relay (docs/SITE_AI_CHAT_DESKTOP_TUNNEL_PLAN.md §5, Phase 1) ──
  // The browser tunnel client (client-runtime/desktop/desktopTunnel.ts) seals every
  // sensitive body end-to-end to the desktop's X25519 identity key; these routes carry
  // only routing metadata + sealed envelopes. Typed relay errors (plan §5.8) ride the
  // standard {error:true, code, message} envelope and surface via DesktopAiApiResponse.code.

  /** GET /api/desktop/ai/pubkey — the target desktop's long-term X25519 public key (TOFU-pinned by the tunnel client). */
  async getDesktopAiPubkey(instanceId?: string, lane?: 'flow'): Promise<DesktopAiApiResponse<DesktopAiPubkeyResponse>> {
    const params = new URLSearchParams();
    if (instanceId) params.set('instanceId', instanceId);
    if (lane) params.set('lane', lane);
    const query = params.size ? `?${params}` : '';
    return this.desktopAiRequest(`/desktop/ai/pubkey${query}`);
  }

  /** POST /api/desktop/ai/requests — enqueue a sealed AI request onto the desktop's FIFO lane. */
  async enqueueDesktopAiRequest(body: DesktopAiEnqueueBody): Promise<DesktopAiApiResponse<DesktopAiEnqueueResponse>> {
    return this.desktopAiRequest('/desktop/ai/requests', { method: 'POST', body: JSON.stringify(body) });
  }

  /** GET /api/desktop/ai/requests/{id} — status + read-time queue position (requesting user only). */
  async getDesktopAiRequest(requestId: string): Promise<DesktopAiApiResponse<DesktopAiRequestStatusResponse>> {
    return this.desktopAiRequest(`/desktop/ai/requests/${encodeURIComponent(requestId)}`);
  }

  /** POST /api/desktop/ai/requests/{id}/input — a sealed inbound frame (e.g. a tool-approval answer). */
  async postDesktopAiInput(requestId: string, envelope: string): Promise<DesktopAiApiResponse<{ accepted: boolean }>> {
    return this.desktopAiRequest(`/desktop/ai/requests/${encodeURIComponent(requestId)}/input`, {
      method: 'POST',
      body: JSON.stringify({ envelope }),
    });
  }

  /** POST /api/desktop/ai/requests/{id}/cancel — the browser stopped: the computer is told to stop the turn too (requesting user only). */
  async cancelDesktopAiRequest(requestId: string): Promise<DesktopAiApiResponse<{ cancelled: boolean }>> {
    // keepalive: sent also as the page closes, which is when it matters most (a plain request is dropped then).
    return this.desktopAiRequest(`/desktop/ai/requests/${encodeURIComponent(requestId)}/cancel`, { method: 'POST', keepalive: true });
  }

  // ── Site AI preferences + plan allowances (plan Phase 2, §5.5/§6) ────────────
  // Typed §5.8 codes (e.g. ai_allowance_exceeded) ride through via .code; the
  // {data: …} response envelope is unwrapped (a pre-Phase-2 backend that returns
  // the fields top-level still parses).

  /** GET /api/ai/preferences — the signed-in user's AI source + chat tool mode (+ usage when metered). */
  async getAiPreferences(): Promise<DesktopAiApiResponse<AiPreferencesState>> {
    const res = await this.desktopAiRequest<unknown>('/ai/preferences');
    if (res.error) return desktopAiErrorOnly(res);
    return { data: normalizeAiPreferences(res.data), status: res.status };
  }

  /** PUT /api/ai/preferences — save the AI source + chat tool mode. Returns the saved state. */
  async putAiPreferences(input: AiPreferencesInput): Promise<DesktopAiApiResponse<AiPreferencesState>> {
    const res = await this.desktopAiRequest<unknown>('/ai/preferences', { method: 'PUT', body: JSON.stringify(input) });
    noteAiPreferencesSaved(); // even on a failure: a lost answer can follow a write that landed
    if (res.error) return desktopAiErrorOnly(res);
    return { data: normalizeAiPreferences(res.data), status: res.status };
  }

  /** Admin: GET /api/admin/allowances — per-plan monthly AI/credit allowances (plan_allowances). */
  /** Which of this administrator's linked OAIY computers serves the site's AI, and those that could. */
  async adminGetSiteAiDesktop(): Promise<ApiResponse<SiteAiDesktopState>> {
    return this.request('/admin/site-ai-desktop');
  }
  async adminPutSiteAiDesktop(connectionId: string, providerId?: string, model?: string | null): Promise<ApiResponse<SiteAiDesktopState>> {
    return this.request('/admin/site-ai-desktop', { method: 'PUT', body: JSON.stringify({ connectionId, ...(providerId ? { providerId, model: model ?? null } : {}) }) });
  }
  async adminDeleteSiteAiDesktop(): Promise<ApiResponse<SiteAiDesktopState>> {
    return this.request('/admin/site-ai-desktop', { method: 'DELETE' });
  }

  async adminGetPlans(): Promise<ApiResponse<{ plans: PlatformPlans }>> {
    return this.request('/admin/plans');
  }
  async adminPutPlans(plans: PlatformPlans): Promise<ApiResponse<{ plans: PlatformPlans }>> {
    return this.request('/admin/plans', { method: 'PUT', body: JSON.stringify(plans) });
  }
  async adminListAllowances(): Promise<DesktopAiApiResponse<{ allowances: PlanAllowance[] }>> {
    const res = await this.desktopAiRequest<unknown>('/admin/allowances');
    if (res.error) return desktopAiErrorOnly(res);
    return { data: { allowances: normalizePlanAllowances(res.data) }, status: res.status };
  }

  /** Admin: PUT /api/admin/allowances — update ONE plan+metric allowance (audited server-side). */
  async adminPutAllowance(input: PlanAllowanceInput): Promise<DesktopAiApiResponse<{ allowance: PlanAllowance }>> {
    const res = await this.desktopAiRequest<unknown>('/admin/allowances', { method: 'PUT', body: JSON.stringify(input) });
    if (res.error) return desktopAiErrorOnly(res);
    const body = recordValue(res.data);
    const updated = normalizePlanAllowance(recordValue(body?.data) ?? body?.allowance ?? body);
    return { data: { allowance: updated ?? { ...input } }, status: res.status };
  }

  // ── Chat tool grants + catalog (plan Phase 6, §5.4) ────────────────────────
  // The browser mints ONE 10-minute grant per chat turn and sends it inside the sealed
  // tunnel envelope; the desktop presents it to /api/ai/chat-tools/execute, which
  // verifies the mint/introspect pair + the grant's bound desktop instance.

  /** POST /api/ai/chat-tool-grant — mint a chat-tool grant bound to this user (+ desktop instance). */
  async mintChatToolGrant(instanceId?: string): Promise<DesktopAiApiResponse<ChatToolGrant>> {
    const res = await this.desktopAiRequest<unknown>('/ai/chat-tool-grant', {
      method: 'POST',
      body: JSON.stringify(instanceId ? { instanceId } : {}),
    });
    if (res.error) return desktopAiErrorOnly(res);
    const grant = normalizeChatToolGrant(res.data);
    if (!grant) return { error: 'The grant response was not understood.', status: res.status };
    return { data: grant, status: res.status };
  }

  /** GET /api/ai/chat-tools/catalog — the v1 chat tool subset (additive/read + guarded writes). */
  async getChatToolsCatalog(): Promise<DesktopAiApiResponse<{ tools: ChatToolDescriptor[] }>> {
    const res = await this.desktopAiRequest<unknown>('/ai/chat-tools/catalog');
    if (res.error) return desktopAiErrorOnly(res);
    return { data: { tools: normalizeChatToolCatalog(res.data) }, status: res.status };
  }

  // ── Flow execution location: cloud runs + the desktop flow relay lane ────────────────
  // (docs/SITE_AI_CHAT_DESKTOP_TUNNEL_PLAN.md §5.7, Phase 5.)
  // POST /api/flows/{id}/run executes synchronously on FormLogic Cloud (credit-metered).
  // /api/desktop/flows/* is the E2E flow relay lane mirroring the Desktop-AI one above:
  // the browser seals the run inputs to the desktop's X25519 identity (see
  // client-runtime/desktop/desktopFlowRun.ts); the backend stores/relays only routing
  // metadata + sealed blobs. Typed failures (plan §5.8) surface via .code like the AI lane.

  /**
   * POST /api/flows/{id}/run — a synchronous FormLogic Cloud run. Typed failures:
   * `flow_credits_exceeded`, `cloud_unsupported_node` (offenders in details.nodes),
   * `use_browser_runner` (409 — the flow's executionLocation is still 'auto').
   */
  async runFlowCloud(flowId: string, inputs?: Record<string, unknown>): Promise<CloudFlowRunApiResponse> {
    const res = await this.requestWithMeta(`/flows/${encodeURIComponent(flowId)}/run`, {
      method: 'POST',
      body: JSON.stringify({ inputs: inputs ?? {} }),
    });
    if (res.ok) {
      const inner = recordValue(res.body?.data) ?? recordValue(res.body?.run) ?? res.body ?? {};
      return { data: normalizeCloudFlowRunResult(inner), status: res.status };
    }
    const code = typeof res.body?.code === 'string' ? res.body.code : undefined;
    const message = typeof res.body?.message === 'string' ? res.body.message : res.networkError;
    const details = recordValue(res.body?.details);
    const rawNodes = Array.isArray(details?.nodes) ? details.nodes : Array.isArray(res.body?.nodes) ? res.body.nodes : null;
    const nodes = rawNodes?.filter((n): n is string => typeof n === 'string');
    return {
      error: message ?? `Server error (${res.status})`,
      status: res.status || undefined,
      ...(code ? { code } : {}),
      ...(nodes && nodes.length > 0 ? { details: { nodes } } : {}),
    };
  }

  /** POST /api/desktop/flows/run — enqueue a sealed flow run onto the desktop's flow lane. */
  async enqueueDesktopFlowRun(body: DesktopFlowRunEnqueueBody): Promise<DesktopAiApiResponse<DesktopFlowRunEnqueueResponse>> {
    const res = await this.desktopAiRequest<unknown>('/desktop/flows/run', { method: 'POST', body: JSON.stringify(body) });
    if (res.error) return desktopAiErrorOnly(res);
    const body2 = recordValue(res.data);
    const inner = recordValue(body2?.data) ?? body2 ?? {};
    return { data: normalizeDesktopFlowRunEnqueue(inner), status: res.status };
  }

  /** GET /api/desktop/flows/runs/{id} — status + read-time queue position + sealed result (requesting user only). */
  async getDesktopFlowRun(requestId: string): Promise<DesktopAiApiResponse<DesktopFlowRunStatus>> {
    const res = await this.desktopAiRequest<unknown>(`/desktop/flows/runs/${encodeURIComponent(requestId)}`);
    if (res.error) return desktopAiErrorOnly(res);
    const body = recordValue(res.data);
    // The server answers { request: {...} }. Read as anything else, a finished run has no status,
    // which reads as pending: the page then follows it for good and the result is never shown.
    const inner = recordValue(body?.request) ?? recordValue(body?.data) ?? recordValue(body?.run) ?? body ?? {};
    return { data: normalizeDesktopFlowRunStatus(inner), status: res.status };
  }

  /** Explicit receipt ACK. Call only after the caller has durably accepted the result. */
  async acknowledgeDesktopFlowResult(requestId: string, resultReceipt: string): Promise<DesktopAiApiResponse<unknown>> {
    return this.desktopAiRequest(`/desktop/flows/runs/${encodeURIComponent(requestId)}/ack`, {
      method: 'POST', body: JSON.stringify({ resultReceipt }),
    });
  }

  // Connector routing (ROUTE-001): connector→app(+desktop) assignments — which ONE
  // machine services a connector's relay commands when several desktops are linked.
  async getConnectorAssignments(): Promise<ApiResponse<ConnectorAssignments>> {
    return this.request('/connector-assignments');
  }

  async putConnectorAssignment(payload: {
    connectorId: string;
    appId: string | null;
    desktopConnectionId?: string | null;
  }): Promise<ApiResponse<ConnectorAssignments>> {
    return this.request('/connector-assignments', {
      method: 'PUT',
      body: JSON.stringify(payload),
    });
  }

  // ── Broadcast notices (signed-in dashboards poll this) ──────────────────────

  async getNotices(): Promise<ApiResponse<{ notices: AdminNotice[]; maintenance?: boolean; message?: string }>> {
    return this.request('/notices');
  }

  // ── Admin panel (platform administrators only) ──────────────────────────────

  async adminOverview(): Promise<ApiResponse<AdminOverview>> {
    return this.request('/admin/overview');
  }

  async adminListUsers(search = '', page = 1, limit = 25, filter = '', sort = ''): Promise<ApiResponse<{ users: AdminUser[]; total: number; page: number; pages: number }>> {
    // Keep `limit` in lockstep with the caller's table pageSize — the server
    // slices pages by THIS value, the table computes page math from ITS value,
    // and a mismatch renders oversized first pages + wrong page counts.
    const params = new URLSearchParams({ page: String(page), limit: String(limit) });
    if (search) params.set('search', search);
    if (filter) params.set('filter', filter);
    if (sort) params.set('sort', sort);
    return this.request(`/admin/users?${params.toString()}`);
  }

  /** The audit log, newest first. `next` goes back in as `before` for the page after. */
  async adminAuditLog({ area = '', who = '', before }: { area?: string; who?: string; before?: number } = {}): Promise<ApiResponse<{ events: AdminAuditEvent[]; next: number | null }>> {
    const params = new URLSearchParams();
    if (area) params.set('area', area);
    if (who) params.set('who', who);
    if (before !== undefined) params.set('before', String(before));
    const query = params.toString();
    return this.request(`/admin/audit${query ? `?${query}` : ''}`);
  }

  /** End every browser session of one account. Its password and API keys stay as they are. */
  async adminSignOutUser(id: string): Promise<ApiResponse<{ success: boolean }>> {
    return this.request(`/admin/users/${encodeURIComponent(id)}/sign-out`, { method: 'POST', body: '{}' });
  }

  async adminGetUser(id: string): Promise<ApiResponse<{ user: AdminUserDetail }>> {
    return this.request(`/admin/users/${encodeURIComponent(id)}`);
  }

  async adminSetAdmin(id: string, isAdmin: boolean): Promise<ApiResponse<{ success: boolean; isAdmin: boolean }>> {
    return this.request(`/admin/users/${encodeURIComponent(id)}/admin`, { method: 'POST', body: JSON.stringify({ isAdmin }) });
  }

  /** Lockout recovery: switch a user's two-factor auth OFF (they re-enroll themselves).
   *  Step-up: the acting admin confirms with their OWN password. */
  async adminResetMfa(id: string, password: string): Promise<ApiResponse<{ success: boolean; mfaEnabled: boolean }>> {
    return this.request(`/admin/users/${encodeURIComponent(id)}/mfa/reset`, { method: 'POST', body: JSON.stringify({ password }) });
  }

  /** Verify (or revoke) an account for the host-JavaScript engine. Step-up: the admin's OWN password.
   *  The account needs two-factor auth on; switching that off revokes it again. Revoking also clears
   *  the account's stored host-JavaScript app choices, which come back in `affectedApps`. */
  async adminSetCodeTrust(id: string, verified: boolean, password: string): Promise<ApiResponse<{ success: boolean; codeTrust: { verified: boolean; verifiedAt: string | null; verifiedBy: string | null; affectedApps: string[]; self: boolean } }>> {
    return this.request(`/admin/users/${encodeURIComponent(id)}/code-trust`, { method: 'POST', body: JSON.stringify({ verified, password }) });
  }

  /** The site client-engine policy, the engines the installed runtime advertises, and every known id. */
  async adminGetEnginePolicy(): Promise<ApiResponse<{ policy: EnginePolicy; installed: ClientEngineId[]; engines: ClientEngineId[] }>> {
    return this.request('/admin/engine-policy');
  }

  async adminPutEnginePolicy(policy: { default: ClientEngineId; allowed: ClientEngineId[]; hostJsRequireWorker: boolean; torch: boolean }): Promise<ApiResponse<{ policy: EnginePolicy; installed: ClientEngineId[]; engines: ClientEngineId[] }>> {
    return this.request('/admin/engine-policy', { method: 'PUT', body: JSON.stringify(policy) });
  }

  /** Commercial ZIPP Runtime Extension licensing overview (keys, active/revoked licences, acceptances). */
  async adminGetRuntimeLicenses(): Promise<ApiResponse<RuntimeLicenseOverview>> {
    return this.request('/admin/runtime-licenses');
  }

  /** Installed ZIPP Runtime Extensions status, licence acceptance state, and optional GitHub update check. */
  async adminGetRuntimeExtensions(checkRemote = false): Promise<ApiResponse<RuntimeExtensionsStatus>> {
    return this.request(`/admin/runtime-extensions${checkRemote ? '?check=1' : ''}`);
  }

  /** Download, Ed25519-verify, and install/update selected ZIPP Runtime Extension packs from f2i-com/zipp-extensions. */
  async adminInstallRuntimeExtensions(input: InstallRuntimeExtensionsInput): Promise<ApiResponse<{ installed: Array<{ runtimeId: ZippExtensionRuntimeId; version: string; tag: string }>; status: RuntimeExtensionsStatus }>> {
    return this.request('/admin/runtime-extensions/install', { method: 'POST', body: JSON.stringify(input) });
  }

  /** Remove one or all installed ZIPP Runtime Extension packs (empty/omitted restores core-only Apache-2.0 state). */
  async adminRemoveRuntimeExtensions(runtimes?: ZippExtensionRuntimeId[]): Promise<ApiResponse<{ removed: string[]; status: RuntimeExtensionsStatus }>> {
    return this.request('/admin/runtime-extensions/remove', {
      method: 'POST',
      body: JSON.stringify(runtimes && runtimes.length > 0 ? { runtimes } : {}),
    });
  }

  /** Update site runtime extension settings (auto-update on upgrade, experimental zipp-ios, or site entitlement token). */
  async adminUpdateRuntimeExtensionsSettings(input: UpdateRuntimeExtensionSettingsInput): Promise<ApiResponse<RuntimeExtensionsStatus>> {
    return this.request('/admin/runtime-extensions/settings', { method: 'PUT', body: JSON.stringify(input) });
  }

  /** Public runtime-safe ZIPP Runtime Extension configuration for sandboxed SoftN container frames. */
  async getRuntimeExtensionsConfig(): Promise<ApiResponse<RuntimeExtensionsPublicConfig>> {
    return this.request('/runtime-extensions/config');
  }

  /** Issue and Ed25519-sign a new commercial ZIPP Runtime Extension entitlement token. */
  async adminIssueRuntimeLicense(input: IssueRuntimeLicenseInput): Promise<ApiResponse<{ license: RuntimeLicenseRecord }>> {
    return this.request('/admin/runtime-licenses', { method: 'POST', body: JSON.stringify(input) });
  }

  /** Suspend or revoke a previously issued ZIPP Runtime Extension licence (§9.1 / §9.2). */
  async adminRevokeRuntimeLicense(licenseId: string, reason: string): Promise<ApiResponse<{ license: RuntimeLicenseRecord }>> {
    return this.request(`/admin/runtime-licenses/${encodeURIComponent(licenseId)}/revoke`, {
      method: 'POST',
      body: JSON.stringify({ reason }),
    });
  }

  /** Lift suspension / reinstate a ZIPP Runtime Extension licence (§9.2). */
  async adminReinstateRuntimeLicense(licenseId: string): Promise<ApiResponse<{ license: RuntimeLicenseRecord }>> {
    return this.request(`/admin/runtime-licenses/${encodeURIComponent(licenseId)}/reinstate`, { method: 'POST' });
  }

  /** Verify a pasted Ed25519 commercial entitlement token against the active public key & revocation list. */
  async adminVerifyRuntimeLicense(input: {
    token: string;
    runtimeId?: string;
    audience?: string;
    hostname?: string;
    offline?: boolean;
  }): Promise<ApiResponse<RuntimeLicenseVerifyResult>> {
    return this.request('/admin/runtime-licenses/verify', { method: 'POST', body: JSON.stringify(input) });
  }

  /** Record a server-side commercial licence acceptance entry (§16). */
  async adminRecordRuntimeLicenseAcceptance(input: {
    customerId: string;
    runtimeId: ZippExtensionRuntimeId;
    licenseId?: string;
    runtimeVersion?: string;
    hostKind?: RuntimeLicenseAudience;
    authorityConfirmed: boolean;
  }): Promise<ApiResponse<{ acceptance: RuntimeLicenseAcceptanceRecord }>> {
    return this.request('/admin/runtime-licenses/acceptances', { method: 'POST', body: JSON.stringify(input) });
  }

  /** Set (or generate) a user's password; their sessions are revoked. The temp password is shown ONCE. */
  async adminResetPassword(id: string): Promise<ApiResponse<{ success: boolean; emailed?: boolean; tempPassword?: string }>> {
    return this.request(`/admin/users/${encodeURIComponent(id)}/password`, {
      method: 'POST',
      body: '{}',
    });
  }

  /** Change a user's email address (sessions revoked). */
  async adminUpdateEmail(id: string, email: string): Promise<ApiResponse<{ success: boolean; email: string }>> {
    return this.request(`/admin/users/${encodeURIComponent(id)}/email`, {
      method: 'PUT',
      body: JSON.stringify({ email }),
    });
  }

  /** The user's payment ledger + plan/complimentary state. */
  async adminListPayments(id: string): Promise<ApiResponse<{
    payments: Array<{ id: string; provider: string; orderId: string; captureId: string | null; amountCents: number; currency: string; months: number; status: string; createdAt: string }>;
    plan: string;
    cloudUntil: string | null;
    complimentary: boolean;
  }>> {
    return this.request(`/admin/users/${encodeURIComponent(id)}/payments`);
  }

  /** Complimentary access: the account stays active with no payments required. */
  async adminSetComplimentary(id: string, enabled: boolean): Promise<ApiResponse<{ success: boolean; complimentary: boolean }>> {
    return this.request(`/admin/users/${encodeURIComponent(id)}/complimentary`, {
      method: 'POST',
      body: JSON.stringify({ enabled }),
    });
  }

  /** Permanently erase an account + ALL its data. confirmEmail must match the target exactly. */
  async adminDeleteUser(id: string, confirmEmail: string): Promise<ApiResponse<{ status: string; message?: string }>> {
    return this.request(`/admin/users/${encodeURIComponent(id)}/delete`, {
      method: 'POST',
      body: JSON.stringify({ confirmEmail }),
    });
  }

  async adminGetForm(id: string): Promise<ApiResponse<{ form: Record<string, unknown> & { responseCount?: number | null }; ownerId?: string }>> {
    return this.request(`/admin/forms/${encodeURIComponent(id)}`);
  }

  async adminUpdateForm(id: string, input: Record<string, unknown>): Promise<ApiResponse<{ form: Record<string, unknown> }>> {
    return this.request(`/admin/forms/${encodeURIComponent(id)}`, { method: 'PUT', body: JSON.stringify(input) });
  }

  async adminGetApp(id: string): Promise<ApiResponse<{ app: Record<string, unknown>; ownerId?: string; forms: Array<{ formId: string; displayName?: string; formStatus?: string; responseCount?: number | null }>; flows: Array<Record<string, unknown>>; bindings: Array<Record<string, unknown>> }>> {
    return this.request(`/admin/apps/${encodeURIComponent(id)}`);
  }

  async adminUpdateApp(id: string, input: Record<string, unknown>): Promise<ApiResponse<{ app: Record<string, unknown> }>> {
    return this.request(`/admin/apps/${encodeURIComponent(id)}`, { method: 'PUT', body: JSON.stringify(input) });
  }

  async adminGetFlow(id: string): Promise<ApiResponse<{ flow: Record<string, unknown>; ownerId?: string }>> {
    return this.request(`/admin/flows/${encodeURIComponent(id)}`);
  }

  async adminUpdateFlow(id: string, input: Record<string, unknown>): Promise<ApiResponse<{ flow: Record<string, unknown> }>> {
    return this.request(`/admin/flows/${encodeURIComponent(id)}`, { method: 'PUT', body: JSON.stringify(input) });
  }

  async adminGetMaintenance(): Promise<ApiResponse<{ maintenance: MaintenanceStatus; onlineUsers: number }>> {
    return this.request('/admin/maintenance');
  }

  async adminSetMaintenance(enabled: boolean, message?: string): Promise<ApiResponse<{ maintenance: MaintenanceStatus }>> {
    return this.request('/admin/maintenance', { method: 'PUT', body: JSON.stringify({ enabled, message }) });
  }

  async adminBootSessions(): Promise<ApiResponse<{ success: boolean; epoch: number }>> {
    return this.request('/admin/boot-sessions', { method: 'POST', body: JSON.stringify({}) });
  }

  async adminListNotices(): Promise<ApiResponse<{ notices: AdminNotice[] }>> {
    return this.request('/admin/notices');
  }

  async adminCreateNotice(message: string, level: string, audience: string, expiresMinutes?: number): Promise<ApiResponse<{ notice: AdminNotice }>> {
    return this.request('/admin/notices', { method: 'POST', body: JSON.stringify({ message, level, audience, expiresMinutes }) });
  }

  async adminRevokeNotice(id: string): Promise<ApiResponse<{ success: boolean }>> {
    return this.request(`/admin/notices/${encodeURIComponent(id)}`, { method: 'DELETE' });
  }

  async adminUpgradeStatus(): Promise<ApiResponse<AdminUpgradeStatus>> {
    return this.request('/admin/upgrade/status');
  }

  async adminUpgradeLatest(): Promise<ApiResponse<{ release: AdminOfficialRelease | null }>> {
    return this.request('/admin/upgrade/latest');
  }

  async adminUpgradeDownload(release: Pick<AdminOfficialRelease, 'releaseId' | 'assetId' | 'digest'>): Promise<ApiResponse<{ staged: AdminStagedPackage }>> {
    return this.request('/admin/upgrade/download', { method: 'POST', body: JSON.stringify({ releaseId: release.releaseId, assetId: release.assetId, digest: release.digest }) });
  }

  /** Upload a release zip for the upgrade wizard (multipart — raw fetch like the other uploads). */
  async adminUpgradeUpload(file: File, confirmedAgain = false): Promise<ApiResponse<{ staged: AdminStagedPackage }>> {
    const generation = currentSessionGeneration();
    try {
      const formData = new FormData();
      formData.append('package', file);
      const headers: Record<string, string> = adminConfirmationHeaders();
      const csrf = this.getCsrfToken();
      if (csrf) headers['X-CSRF-Token'] = csrf;
      const res = await fetch(`${this.baseUrl}/admin/upgrade/upload`, {
        method: 'POST',
        credentials: 'include',
        headers,
        body: formData,
      });
      if (res.status === 401) { this.handleUnauthorized(generation); return { error: 'Session expired', status: 401 }; }
      const body = await res.json().catch(() => null);
      if (body?.code === ADMIN_CONFIRMATION_REQUIRED && !confirmedAgain && await askForAdminConfirmation()) {
        return this.adminUpgradeUpload(file, true);
      }
      if (body?.code === ADMIN_CONFIRMATION_REQUIRED && canAskForAdminConfirmation()) return { error: ADMIN_CONFIRMATION_DECLINED, status: res.status };
      if (!res.ok) return { error: body?.message || `Upload failed (HTTP ${res.status})`, status: res.status };
      return { data: body };
    } catch (e) {
      return { error: e instanceof Error ? e.message : 'Upload failed' };
    }
  }

  /** Apply is bound to the EXACT reviewed package (review FL-008): id + digest ride along. */
  async adminUpgradeApply(
    packageId: string,
    digest: string,
    keepMaintenanceOn = false,
    allowDowngrade = false,
    extensionOptions?: { syncExtensions?: boolean; acceptExtensionLicense?: boolean; extensionRuntimes?: ZippExtensionRuntimeId[] }
  ): Promise<ApiResponse<{ ok: boolean; fromVersion: string; toVersion: string; backupId: string; journal: string[] }>> {
    return this.request('/admin/upgrade/apply', {
      method: 'POST',
      body: JSON.stringify({
        confirm: true,
        keepMaintenanceOn,
        packageId,
        digest,
        allowDowngrade,
        ...(extensionOptions ?? {}),
      }),
    });
  }

  async adminUpgradeRollback(backupId: string, allowDowngrade = false): Promise<ApiResponse<{ ok: boolean; restoredVersion: string; journal: string[] }>> {
    return this.request('/admin/upgrade/rollback', { method: 'POST', body: JSON.stringify({ backupId, confirm: true, allowDowngrade }) });
  }

  async adminUpgradeRestoreDb(backupId: string): Promise<ApiResponse<{ ok: boolean; statements: number }>> {
    return this.request('/admin/upgrade/restore-db', { method: 'POST', body: JSON.stringify({ backupId, confirm: 'RESTORE-DATABASE' }) });
  }

  async adminUpgradeExportDb(): Promise<ApiResponse<{ ok: boolean; backupId: string }>> {
    return this.request('/admin/upgrade/export-db', { method: 'POST', body: JSON.stringify({}) });
  }

  async adminUpgradeDiscard(): Promise<ApiResponse<{ success: boolean }>> {
    return this.request('/admin/upgrade/package', { method: 'DELETE' });
  }
}

// Types
interface User {
  id: string;
  email: string;
  name?: string;
  createdAt?: string;
  updatedAt?: string;
  /** IANA timezone the user prefers record times shown in ('' / undefined = unset). */
  timezone?: string;
  /** True when this is the shared public "Demo" account (drives the demo banner). */
  isDemo?: boolean;
  /** Platform administrator (unlocks the /admin panel). */
  isAdmin?: boolean;
  /** Two-factor authentication switched on (drives the Settings card + signup nudge). */
  mfaEnabled?: boolean;
}

// ── Admin panel types ─────────────────────────────────────────────────────────

export interface MaintenanceStatus {
  enabled: boolean;
  message: string;
  updatedAt?: string | null;
  updatedBy?: string | null;
}

export interface AdminNotice {
  id: string;
  message: string;
  level: 'info' | 'success' | 'warning';
  audience: 'online' | 'all';
  createdBy?: string | null;
  createdAt: string;
  expiresAt?: string | null;
  revokedAt?: string | null;
  active: boolean;
}

export interface AdminOverview {
  stats: {
    users: number;
    admins: number;
    onlineUsers: number;
    apps: number;
    forms: number;
    flows: number;
    responses: number;
    signups7d: number;
  };
  maintenance: MaintenanceStatus;
  version: string;
  sessionEpoch: number;
}

/** The site client-engine policy (GET/PUT /api/admin/engine-policy). */
export interface EnginePolicy {
  /** Server-owned and monotonic: it is part of every app's engine revision. */
  revision: number;
  default: ClientEngineId;
  allowed: ClientEngineId[];
  hostJsRequireWorker: boolean;
  /** Whether apps may use Python's torch package (in the visitor's browser). Absent = allowed. */
  torch?: boolean;
}

/** What one app runs on, as the server decides it. `stored` is the owner's choice (null = default). */
export interface AppEngine {
  id: ClientEngineId;
  requested: ClientEngineId;
  stored: ClientEngineId | null;
  reason?: 'policy' | 'unverified' | 'not-installed' | 'python-required';
  /** Changes whenever the policy, the owner's verification, the choice or the install does. */
  revision: string;
}

/** What an owner may choose between, without exposing the whole admin policy row. */
export interface OwnerEnginePolicy {
  default: ClientEngineId;
  allowed: ClientEngineId[];
  installed: ClientEngineId[];
  /** false: this site does not allow torch in any app. */
  torch?: boolean;
}

/** One entry of the audit log (GET /api/admin/audit). */
export interface AdminAuditEvent {
  id: number;
  at: string;
  action: string;
  /** Null when nobody was signed in; the email is null once the account is gone. */
  actor: { id: string; email: string | null } | null;
  resourceType: string;
  resourceId: string | null;
  /** The address of the account the entry is about, when it is about one that still exists. */
  subjectEmail: string | null;
  ip: string | null;
  details: Record<string, unknown> | null;
}

export interface AdminUser {
  id: string;
  email: string;
  name?: string | null;
  plan: string;
  cloudUntil?: string | null;
  isAdmin: boolean;
  isDemo: boolean;
  createdAt?: string | null;
  lastSeenAt?: string | null;
  online: boolean;
  appsCount?: number;
  formsCount?: number;
  flowsCount?: number;
  responsesCount?: number;
  /** Verified for the host-JavaScript client engine. Advisory: the server re-reads it per request. */
  codeTrustVerified?: boolean;
  codeTrustVerifiedAt?: string | null;
}

export interface AdminUserDetail extends AdminUser {
  /** Two-factor auth switched on — shows the lockout-recovery "Reset 2FA" control. */
  mfaEnabled?: boolean;
  /** The admin who verified this account for code trust. */
  codeTrustVerifiedBy?: string | null;
  apps: Array<{ id: string; name: string; slug?: string | null; status?: string | null; createdAt?: string; formCount: number; flowCount: number; bindingCount: number; memberCount: number; engine?: AppEngine }>;
  forms: Array<{ id: string; title: string; status?: string | null; createdAt?: string; updatedAt?: string; responseCount: number | null; apps?: string | null }>;
  flows: Array<{ id: string; appId?: string | null; appName?: string | null; name: string; slug: string; enabled: boolean; version: number; updatedAt?: string }>;
}

export interface AdminOfficialRelease {
  releaseId: number;
  assetId: number;
  version: string;
  tag: string;
  name: string;
  sizeBytes: number;
  digest: string;
  publishedAt: string;
  url: string;
  isNewer: boolean;
}

export interface AdminStagedPackage {
  packageId: string;
  digest: string;
  version: string;
  integrity: 'github-release' | 'signed' | 'unsigned-dev-override' | 'verified' | 'unverified';
  verifiedFiles: number;
  currentVersion: string;
  isDowngrade: boolean;
  stagedAt: string;
  state?: 'verified' | 'applying' | 'failed';
  error?: string;
}

export interface AdminUpgradeStatus {
  currentVersion: string;
  layout: {
    apiRoot: string;
    webRoot: string | null;
    mode: string;
    supported: boolean;
    /** Older servers omit this flag, including when using a custom web root. */
    split?: boolean;
    error?: string | null;
  };
  staged: AdminStagedPackage | null;
  /** rollbackWarning: what going back to this snapshot would break, to be confirmed. Absent from a server before it. */
  backups: Array<{ id: string; at?: string | null; version?: string | null; manual: boolean; hasCode: boolean; hasDatabase: boolean; sizeBytes: number; rollbackWarning?: string | null }>;
  history: Array<{ action: string; at: string; by?: string; fromVersion?: string; toVersion?: string; backupId?: string }>;
  maintenance: MaintenanceStatus;
  extensions?: {
    supported: boolean;
    installedCount: number;
    installedRuntimes: ZippExtensionRuntimeId[];
    licenseAccepted: boolean;
    autoUpdateOnUpgrade: boolean;
    license: {
      identifier: string;
      version: string;
      sha256: string;
      url: string;
      licensor: string;
      abn: string;
    };
  };
}

interface FormResponse {
  id: string;
  answers: Record<string, unknown>;
  status: 'draft' | 'submitted' | 'reviewed' | 'approved' | 'rejected' | 'archived';
  submittedAt: string;
  updatedAt?: string;
  metadata?: {
    userAgent?: string;
    referrer?: string;
    completionTime?: number;
    ipAddress?: string;
    /** Accept-Language of the submitting browser (e.g. "en-AU,en;q=0.9"). */
    language?: string;
    /** Account id of a signed-in submitter (server-derived, never client-supplied). */
    submittedByUserId?: string;
  };
}

interface FormAnalytics {
  totalResponses: number;
  totalViews?: number;
  totalStarts?: number;
  completionRate: number;
  averageCompletionTime: number;
  responsesByDate: Array<{ date: string; count: number }>;
  /** Most recent submission (offsetless UTC MySQL datetime); null with no responses. */
  lastResponseAt?: string | null;
}

interface AIStatus {
  available: boolean;
  message: string;
}

interface AIGeneratedField {
  id: string;
  type: string;
  label: string;
  description?: string;
  placeholder?: string;
  required: boolean;
  properties?: Record<string, unknown>;
}

interface AIFormGenerationResult {
  success: boolean;
  data: {
    title: string;
    description?: string;
    fields: AIGeneratedField[];
    needsScript?: boolean;
    suggestedScript?: string;
  };
  pagesProcessed?: number;
}

interface AIScriptGenerationResult {
  success: boolean;
  data: {
    script: string;
    explanation: string;
  };
}

interface FormField {
  id: string;
  type: string;
  label: string;
  description?: string;
  placeholder?: string;
  required?: boolean;
  properties?: Record<string, unknown>;
}

interface LinkedRecord {
  id: string;
  display: string;
  fields: Record<string, unknown>;
  submittedAt?: string;
}

interface RelatedRecordGroup {
  /** Stable identity for the RELATIONSHIP (source form + field) — two links from one
   *  form via different linked_record fields are distinct groups. */
  key?: string;
  formId: string;
  displayName: string;
  fieldLabel: string;
  /** The source form's linked_record field that points back at the parent — used
   *  to pre-link a newly added related record. */
  fieldId?: string;
  /** Whether that link field accepts multiple targets (array-valued answer). */
  allowMultiple?: boolean;
  /** Per-relationship sub-grid CRUD toggles (default true) — combined with the
   *  viewer's form permissions to decide whether Add / Delete show. */
  allowAdd?: boolean;
  allowDelete?: boolean;
  /** Rows shown per group before the "Show all" expander (relatedPageSize, default 8). */
  pageSize?: number;
  /** Columns to render in the related grid (the link's displayFieldIds, or a
   *  fallback of simple fields). Choice columns carry their option map so the grid
   *  renders labels, not raw option values. */
  columns?: Array<{ id: string; label: string; type: string; options?: Array<{ value: string; label: string }> }>;
  records: Array<{ id: string; display: string; submittedAt: string; fields?: Record<string, unknown> }>;
  count: number;
}

interface Webhook {
  id: string;
  formId: string;
  userId: string;
  url: string;
  events: string[];
  isActive: boolean;
  description: string | null;
  createdAt: string;
  updatedAt: string;
}

interface WebhookDelivery {
  id: string;
  webhookId: string;
  event: string;
  responseStatus: number | null;
  durationMs: number | null;
  success: boolean;
  errorMessage: string | null;
  createdAt: string;
}

interface FormVersion {
  id: string;
  formId: string;
  version: number;
  changelog: string | null;
  createdAt: string;
  createdBy: string | null;
  data?: Record<string, unknown>;
}

interface PackData {
  formatVersion: number;
  packMeta: { id?: string; name: string; description: string; version: string; author?: string; tags?: string[] };
  forms: Array<Record<string, unknown>>;
  apps?: Array<Record<string, unknown>>;
  /** FormLogic Flows (docs/FORMLOGIC_FLOWS.md §6): flow definitions shipped with the pack. */
  flows?: PackFlowDefinition[];
  /** Event bindings for the pack's flows ('@pack:<formId>' form refs remapped on import). */
  flowBindings?: PackFlowBinding[];
}

interface PackImportResult {
  success: boolean;
  message: string;
  installationId: string;
  forms: Array<{ id: string; title: string }>;
  apps: Array<{ id: string; name: string }>;
  /** APP-502: connector grants the pack requested that the importer did not
   *  approve (empty when no review ran / everything was approved). */
  withheldGrants?: string[];
}

/** An App Feature bundled with a pack's app (the `apps[].services` toggle — NOT a Desktop service). */
export interface PackAppFeatureSummary {
  id: string;
  title: string;
  description: string;
  defaultEnabled: boolean;
}

/** Server-derived capability summary for a pack / application package (capability review, spec §30.1). */
interface PackCapabilitySummary {
  forms: number;
  apps: number;
  hasScreens: boolean;
  hasCustomLogic: boolean;
  logicScripts: number;
  /** SAFE-002: packaged flows / bindings — the server always sent these; the type dropped them. */
  flows?: number;
  flowBindings?: number;
  connectors: string[];
  permissions: string[];
  /** APP-502: the connector grants the install review may approve/deny — the
   *  subset importPack can actually strip (app customLogic + role carriers;
   *  flow-declared connector access is structural and not listed here).
   *  Absent from older servers. */
  connectorGrants?: string[];
  /** SAFE-002: App Features shipped with the pack's apps (owner-toggleable post-install;
   *  informational at review time). These are NOT Desktop services. */
  services?: PackAppFeatureSummary[];
  /** ADR-010: present when describing an Application Package v2 aggregate (the Pack v1
   *  fields above are zeros/empty for those). */
  packageV2?: PackageV2Summary;
}

/** RUN-301: one compile diagnostic (error severity blocks execution). */
export interface FlowCompileDiagnostic {
  severity: string;
  code: string;
  nodeId: string | null;
  message: string;
}

/** RUN-301: POST /api/flows/{id}/compile — the server-authoritative lowering result. */
export interface FlowCompileResult {
  ok: boolean;
  irVersion: number;
  irDigest: string | null;
  /** Canonical IR (contributed nodes lowered to core types); null when compilation blocked. */
  ir: { irVersion: number; compiler: string; nodes: unknown[]; edges: unknown[] } | null;
  locks: Array<Record<string, unknown>>;
  diagnostics: FlowCompileDiagnostic[];
  /**
   * RUN-304: host-derived from what each node lowers to — which surfaces can run this flow,
   * and per unsupported surface, the node ids that stop it. A package's own availability
   * declaration never appears here; only what the host has handlers for.
   */
  availability?: {
    surfaces: Array<'cloud' | 'browser' | 'desktop'>;
    unsupported: Record<string, string[]>;
  };
}

/** PKG-106: a proposed package install plan — the owner-bound, expiring, digest-bound review. */
export interface PackageInstallPlan {
  planId: string;
  planDigest: string;
  expiresInSeconds: number;
  trust: string;
  formatVersion?: number;
  /** PKG-108: 'update' when the same package id is already installed at another version. */
  action?: 'install' | 'update';
  installedVersion?: string | null;
  /**
   * RUN-306: what this update would do to flows already using the package — derived from the
   * definition locks pinned into each flow revision. Null for a fresh install.
   */
  migration?: {
    removedTypes: string[];
    addedTypes: string[];
    affectedFlows: Array<{ flowId: string; name: string; types: string[] }>;
    breakingFlows: string[];
  } | null;
  capabilities: PackCapabilitySummary;
  resolution: {
    ok: boolean;
    resolved: Array<Record<string, unknown>>;
    missingOptional: Array<Record<string, unknown>>;
    problems: Array<{ code: string; id: string; message: string }>;
  };
  /**
   * What ELSE this install brings, in the order it will be installed — declared dependencies
   * that are not installed yet and were found in the catalog. Empty when the package stands
   * alone. Shown before confirming: an install that quietly adds three packages is not
   * something anyone should discover afterwards.
   */
  plannedInstalls?: Array<{ packageId: string; version: string; displayName: string; nodeCount: number }>;
}

/** ADR-010 §13.1: the full detail view of one installed Application Package v2. */
export interface PackageInstallationDetail {
  id: string;
  packageId: string;
  publisherId: string;
  kind: string;
  version: string;
  displayName: string;
  state: string;
  source: string;
  installedAt: string;
  /** The immutable install receipt (package meta, contribution digests, reviewed grants…). */
  receipt: Record<string, unknown> | null;
  nodes: Array<{ type: string; version: string; digest: string; enabled: boolean }>;
  /** What this package requires (outbound edges, with the version each range locked to). */
  dependencies: Array<{ packageId: string; range: string; resolvedVersion: string; required: boolean }>;
  /** What requires this package (inbound edges) — required ones block uninstall. */
  dependents: Array<{ packageId: string; displayName: string; version: string; range: string; required: boolean }>;
  /**
   * PKG-107: is this installation live? False means it committed but has not activated — its
   * nodes are deliberately not offered until every required component is healthy.
   */
  active?: boolean;
  /** PKG-107: what the install committed, and where each part stands. */
  components?: Array<{
    key: string;
    kind: string;
    target: 'cloud' | 'device';
    required: boolean;
    state: 'provisional' | 'pending' | 'active' | 'failed';
    deviceId: string | null;
    detail: string | null;
  }>;
}

/**
 * DESK-502: one device install job. The device's claim token is deliberately absent — it is
 * the device's proof of ownership and never reaches a browser.
 */
export interface PackageInstallJob {
  id: string;
  kind: string;
  state: 'queued' | 'running' | 'succeeded' | 'failed' | 'cancelled';
  progress: number;
  step: string | null;
  planId: string | null;
  installationId: string | null;
  distributionId: string | null;
  deviceId: string | null;
  errorCode: string | null;
  error: string | null;
  createdAt: string;
  updatedAt: string;
  expiresAt: string;
}

/** SRV-405: one service slot an installed package declares, plus the owner's binding. */
export interface PackageServiceSlot {
  slot: string;
  required: boolean;
  requiredActions: string[];
  binding: { definitionId: string; connection: string; boundAt: string } | null;
}

/** ADR-010: one installed contributed flow-node definition, with its provenance. */
export interface InstalledFlowNodeDefinition {
  type: string;
  version: string;
  digest: string;
  enabled: boolean;
  installationId: string;
  packageId: string;
  packageName: string;
  /** The stored Flow Node Definition v1 (validated at install; adapt defensively anyway). */
  definition: unknown;
}

/** ADR-010: server-derived review summary for an Application Package v2 aggregate. */
export interface PackageV2Summary {
  id: string;
  kind: string;
  version: string;
  publisherId: string;
  displayName: string;
  description: string;
  nodes: Array<{ type: string; label?: string; version?: string; handlerKind?: string; sideEffects?: string; inline: boolean }>;
  requirementSlots: string[];
  dependencyCount: number;
  distributionCount: number;
}

/** APP-502: the embedded vendor-signing verdict, for the install review. */
export interface PackVendorSigning {
  signed: boolean;
  keyId?: string;
  publisher?: string;
  /** Component keys ('form:<id>' / 'app:<id>') whose bytes match the vendor signature. */
  verified?: string[];
  /** Component keys present but NOT matching (edited after signing). */
  modified?: string[];
}

interface PackDescribeResult {
  /** official | verified | local-only | community | unverified — computed server-side, never trusted from a client. */
  trust: string;
  /** ADR-010: 2 when the described payload is an Application Package v2 aggregate. */
  formatVersion?: number;
  capabilities: PackCapabilitySummary;
  /** APP-502: embedded vendor-signing verdict (absent from older servers). */
  vendorSigning?: PackVendorSigning;
}

/** Result of importing a full Application Package (archive or signed envelope) — importPack + a trust stamp. */
interface ApplicationPackageImportResult {
  success: boolean;
  trust: string;
  installationId: string;
  forms: Array<{ id: string; title: string }>;
  apps: Array<{ id: string; name: string }>;
  /** SAFE-001: connector grants the package requested that the review did not approve
   *  (pack carriers AND envelope customLogic). */
  withheldGrants?: string[];
  /** ADR-010: present on Application Package v2 installs (node-only extensions). */
  formatVersion?: number;
  packageId?: string;
  kind?: string;
  nodeTypes?: string[];
  /** PKG-108: present when the confirm applied an UPDATE (same package, new version). */
  previousVersion?: string;
}

export interface AccountBackupImportResult {
  apps: Array<{ id: string; name: string }>;
  forms: Array<{ id: string; title: string }>;
  flows: number;
  bindings: number;
  responses: number;
  files: number;
  /** Hosted native apps re-installed from the backup (format 2+). */
  nativeApps?: Array<{ appId: string; name: string; version: number; database: 'restored' | 'none'; cryptoMaterial: 'restored' | 'reissued' }>;
  warnings?: string[];
}

/**
 * NativeAppService::preflight() — can the native runtime actually run on this server? `ok` is the
 * verdict; a check with `warning` is not met but does not stop the runtime (it does not count
 * against `ok`), and `warnings` repeats the messages of those checks.
 */
export interface NativeRuntimePreflight {
  ok: boolean;
  cached: boolean;
  checkedAt: string;
  checks: Array<{ id: string; ok: boolean; warning?: boolean; message: string }>;
  warnings?: string[];
  runtime: { nativeProtocol?: number; recordEvents?: number; node?: string; zipp?: { version?: string | null; sha256?: string | null } };
}

export interface TrashItem {
  id: string;
  kind: 'form' | 'app' | 'flow';
  originalId: string;
  name: string;
  sizeBytes: number;
  meta: {
    slug?: string | null;
    appId?: string | null;
    counts?: { forms?: number; apps?: number; flows?: number; bindings?: number; responses?: number; files?: number };
  };
  status: 'trashed' | 'restoring';
  deletedAt: string;
  expiresAt: string;
  daysRemaining: number;
}

export interface ScheduledBackupRun {
  date: string;
  users: number;
  failed: number;
  totalBytes: number;
  finishedAt: string | null;
  includeFiles: boolean;
  accounts: Array<{ id: string | null; email: string | null; sizeBytes: number; error?: string | null }>;
}

export interface ScheduledBackupStatus {
  date: string;
  users: number;
  ok: number;
  failed: number;
  totalBytes: number;
}

interface PackInstallation {
  id: string;
  packId: string;
  catalogId: string | null;
  versionId: string | null;
  packName: string;
  packVersion: string;
  packDescription: string | null;
  formCount: number;
  appCount: number;
  existingFormCount: number;
  existingAppCount: number;
  formIds: string[];
  appIds: string[];
  installedAt: string;
  updateAvailable?: { version: string; changelog: string | null } | null;
  /** ADR-010: present on Application Package v2 installations (node-only extensions). */
  formatVersion?: number;
  packageKind?: string;
  publisherId?: string;
  state?: string;
  nodesInstalled?: number;
}

interface AppDatabaseState {
  appId: string;
  appName: string;
  softnApp: boolean;
  unifiedSqlite: boolean;
  hasDatabase: boolean;
  sharedDatabaseAppId: string | null;
  databaseAppId: string;
  /** The app whose database this one shares has been deleted. */
  databaseOwnerMissing?: boolean;
  databaseOwner: { id: string; name: string; slug: string; softnApp: boolean; formDatabase: boolean } | null;
  linkedSoftnApp: { id: string; name: string; slug: string } | null;
  tables: Array<{
    name: string;
    rows: number;
    primaryKey: string[];
    columns: Array<{ name: string; type: string; required: boolean; primary: boolean }>;
  }>;
  appForms: Array<{
    formId: string;
    title: string;
    boundTable: string | null;
    boundAppId: string | null;
    fieldCount: number;
    isPrivate: boolean;
  }>;
  linkedForms: Array<{ id: string; title: string; table: string; status: string; managedByForm: boolean }>;
  connectedApps: Array<{ id: string; name: string; slug: string; softnApp: boolean; unifiedSqlite: boolean }>;
  eligibleTargets: Array<{ id: string; name: string; slug: string; tables: number | null; formDatabase: boolean; softnApp: boolean }>;
  synced?: Array<{ formId: string; title: string; table: string; columnsAdded: number; rowsMigrated: number }>;
}

export interface IndustryOverview {
  slug: string;
  name: string;
  headline: string;
  count: number;
}
export interface IndustryDirectory {
  groups: IndustryOverview[];
  selected: (Omit<IndustryOverview, 'count'> & { workflows: string[]; apps: CatalogPack[] }) | null;
}

interface CatalogPack {
  industry?: {slug: string; name: string};
  task?: {summary: string; outputs: string[]; setup: string; roles: string};
  origin?: 'bundled' | 'published' | 'development';
  readiness?: 'bundled' | 'legacy' | 'ready' | 'unverified';
  receptionistMode?: 'booking' | 'order' | 'enquiry' | 'support' | null;
  folderSource?: boolean;
  bundledSoftnPack?: boolean;
  installation?: { runtime: string; modes: ('bundle' | 'softn_only' | 'link_forms')[]; revision: string } | null;
  companionPackSlug?: string | null;
  companionSoftnSlug?: string | null;
  tables?: string[];
  id: string;
  slug: string;
  name: string;
  description: string | null;
  icon: string | null;
  screenshot: string | null;
  screenshots: PackScreenshot[];
  tags: string[];
  category: string | null;
  /** Marketplace artifact type (spec §30). Includes 'softn_app', 'plugin', 'application_package', etc. */
  itemType?: string;
  /** Server-derived trust level: official | verified | community | private. Never from client input. */
  trustLevel?: string;
  visibility: string;
  sourceVisibility?: 'open' | 'private';
  priceCents?: number;
  currency?: string;
  billingModel?: 'free' | 'one_time' | 'subscription';
  demoEnabled?: boolean;
  compatibleWith?: string | null;
  pluginMeta?: {
    manifestId?: string | null;
    renderMode?: 'dom_ssr' | 'sandbox_web';
    hasBackend?: boolean;
    backendRuntime?: string | null;
    capabilities?: string[];
    routes?: Array<{ method: string; path: string }>;
    supportsSharedDatabase?: boolean;
    formlogicPlugin?: Record<string, unknown> | null;
  } | null;
  status: string;
  downloadCount: number;
  avgRating: number;
  ratingCount: number;
  featured: boolean;
  /** Published by the real official/platform account — server-computed, not from the display name. */
  official?: boolean;
  publisherId: string;
  publisherName: string | null;
  latestVersion: string | null;
  /**
   * MKT: which lane installs this — 1 = Pack v1 (forms/apps), 2 = Application Package v2
   * (contributed flow nodes, installed through propose/confirm). Absent on older servers,
   * which only ever served v1.
   */
  formatVersion?: number;
  formCount: number;
  appCount: number;
  /** Contributed flow nodes. Meaningful for formatVersion 2; 0 for a v1 pack. */
  nodeCount?: number;
  createdAt: string;
  updatedAt: string;
}

interface PackScreenshot {
  label: string;
  url: string;
}

interface PackVersionInfo {
  id: string;
  version: string;
  changelog: string | null;
  form_count: number;
  app_count: number;
  node_count?: number;
  created_at: string;
}

interface PackCatalogBrowseResult {
  order?: string;
  softnOnly?: boolean;
  packs: CatalogPack[];
  total: number;
  page: number;
  limit: number;
  totalPages: number;
}

interface PackFacet {
  name: string;
  count: number;
}

interface PackFacets {
  industries?: Array<PackFacet & { slug: string }>;
  categories: PackFacet[];
  tags: PackFacet[];
}

interface PackRatingEntry {
  id: string;
  userId: string;
  userName: string;
  rating: number;
  review: string | null;
  createdAt: string;
  updatedAt: string;
}

interface PackRatingsResult {
  ratings: PackRatingEntry[];
  total: number;
  page: number;
  totalPages: number;
  userRating: { rating: number; review: string | null } | null;
}

interface PackUninstallResult {
  success: boolean;
  message: string;
  formsDeleted: number;
  /** Forms left in place because another app uses them. */
  formsKept?: number;
  appsDeleted: number;
}

interface CsvParseResult {
  headers: string[];
  rowCount: number;
  /** The first rows, each a list of cells in column order. */
  previewCells: string[][];
  fields: Array<{ id: string; label: string; type: string }>;
  /** What the file was read as. A server from before v0.1.21 doesn't say. */
  encoding?: string;
  /** The file stopped part-way through a character, which was dropped. */
  endCut?: boolean;
}

/** A server from before v0.1.21 sends each preview row by heading, as `previewRows`, and no cells. */
function previewCellsOf(reply: Omit<CsvParseResult, 'previewCells'> & { previewCells?: string[][]; previewRows?: Array<Record<string, string>> }): CsvParseResult {
  return {
    ...reply,
    previewCells: reply.previewCells ?? (reply.previewRows ?? []).map((row) => reply.headers.map((heading) => row[heading] ?? '')),
  };
}

interface CsvImportResult {
  created: number;
  skipped: number;
  total: number;
  errors: Array<{ row: number; errors: string[] }>;
}

export interface BatchImportRowInput {
  clientKey?: string;
  answers: Record<string, unknown>;
  status?: 'submitted' | 'reviewed' | 'archived';
  submittedAt?: string;
}

export interface BatchImportRowResult {
  index: number;
  clientKey?: string | null;
  responseId?: string;
  error?: string;
}

export interface BatchImportResult {
  created: number;
  failed: number;
  total: number;
  results: BatchImportRowResult[];
}

export interface BatchPatchLinksResult {
  updated: number;
  failed: number;
  total: number;
  errors: Array<{ responseId: string; error: string }>;
}

interface AuditVerifyResult {
  intact: boolean;
  verified: number;
  total: number;
  brokenAt: { id: string; sequenceNumber: number; action: string; createdAt: string } | null;
}

interface ApiKey {
  id: string;
  name: string;
  keyPrefix: string;
  scopes: string[];
  formIds: string[] | null;
  lastUsedAt: string | null;
  lastUsedIp?: string | null;
  expiresAt: string | null;
  createdAt: string;
}

interface ApiKeyCreated extends ApiKey {
  key: string;
}

interface DesktopConnection {
  id: string;
  deviceName: string;
  desktopInstanceId: string;
  apiKeyId: string | null;
  capabilities: string[];
  trustedOrigins: string[];
  lastSeenAt: string | null;
  createdAt: string;
  updatedAt: string;
  /** Linked for AI only (an OAIY server's one-time code): no commands, flows or backups. */
  aiOnly?: boolean;
  /** It takes AI requests (it published its sealing key). */
  aiKey?: boolean;
  /** When it last asked its AI lane for work: what App AI calls online (its heartbeat, lastSeenAt, is the link's). */
  aiPolledAt?: string | null;
}

/** Connector routing (ROUTE-001): assignments + candidates + the machines to pick from. */
export interface ConnectorAssignment {
  connectorId: string;
  appId: string;
  appName: string;
  appSlug: string;
  desktopConnectionId: string | null;
  desktopDeviceName: string | null;
  desktopInstanceId: string | null;
  desktopLastSeenAt: string | null;
}

export interface ConnectorAssignments {
  assignments: ConnectorAssignment[];
  candidates: Record<string, Array<{ appId: string; appName: string }>>;
  desktops: Array<{
    id: string;
    deviceName: string;
    desktopInstanceId: string;
    lastSeenAt: string | null;
  }>;
}

// ── Desktop AI E2E tunnel relay wire shapes (docs/SITE_AI_CHAT_DESKTOP_TUNNEL_PLAN.md §5) ──

/**
 * The plan §5.1 frame blob: {nonce (24B b64), ct}. On the wire it travels inside the
 * backend's `envelope` string field — base64 of this JSON object (see
 * client-runtime/desktop/desktopTunnel.ts encodeTunnelEnvelope/decodeTunnelEnvelope).
 * The backend stores/relays the decoded bytes verbatim and never opens them.
 */
export interface DesktopAiSealedEnvelope {
  nonce: string;
  ct: string;
}

/** GET /api/desktop/ai/pubkey response — the desktop's published long-term X25519 identity. */
export interface DesktopAiPubkeyResponse {
  instanceId: string;
  /** Long-term X25519 public key, base64 (32 bytes). */
  publicKey: string;
  deviceName?: string;
}

export type DesktopAiRequestKind = 'chat' | 'models' | 'providers';

/** POST /api/desktop/ai/requests body — routing plaintext + sealed envelope (plan §5.1). */
export interface DesktopAiEnqueueBody {
  targetInstanceId?: string;
  kind: DesktopAiRequestKind;
  providerId: string;
  /** Browser per-thread ephemeral X25519 public key (base64, 32 bytes) — never persisted. */
  ephPub: string;
  /** Base64 of the sealed frame blob (JSON {nonce, ct}) — the backend relays it verbatim. */
  envelope: string;
  idempotencyKey: string;
}

export interface DesktopAiEnqueueResponse {
  requestId: string;
  status: string;
  queuePos?: number;
  targetInstanceId?: string;
}

/** GET /api/desktop/ai/requests/{id} — the queue position is computed at read time (plan §5.2). */
export interface DesktopAiRequestStatus {
  requestId: string;
  status: 'pending' | 'claimed' | 'streaming' | 'done' | 'failed' | 'expired';
  queuePos?: number;
  /** Typed failure code (plan §5.8) when status is failed/expired. */
  code?: string;
  message?: string;
}

export interface DesktopAiRequestStatusResponse {
  request: DesktopAiRequestStatus;
}

/** ApiResponse + the relay's typed failure code (plan §5.8), when the server provided one. */
export interface DesktopAiApiResponse<T> {
  data?: T;
  error?: string;
  status?: number;
  code?: string;
}

/**
 * Re-type an errored `desktopAiRequest<unknown>` response for a narrower T: on the
 * error path `data` is meaningless, so dropping it makes the result assignable to any
 * DesktopAiApiResponse<T> without a cast.
 */
function desktopAiErrorOnly(res: DesktopAiApiResponse<unknown>): DesktopAiApiResponse<never> {
  return {
    ...(res.error !== undefined ? { error: res.error } : {}),
    ...(res.status !== undefined ? { status: res.status } : {}),
    ...(res.code !== undefined ? { code: res.code } : {}),
  };
}

// ── Site AI preferences + plan allowances (plan Phase 2, §5.5/§6) ─────────────

export type AiSourceSetting = 'site' | 'desktop' | 'custom';
export type AiChatToolMode = 'auto' | 'confirm';

/** Monthly Site AI usage — present only on backends that meter (Phase 2 usage_meter). */
export interface AiUsageInfo {
  used: number;
  /** null = unlimited/unmetered limit (the row exists, the plan has no cap). */
  limit: number | null;
}

/** The signed-in user's AI settings (GET/PUT /api/ai/preferences), normalized client-side. */
export interface AiPreferencesState {
  customToolConnection?: string;
  aiSource: AiSourceSetting;
  desktopProviderId: string | null;
  desktopModel: string | null;
  customProviderId: string | null;
  chatToolMode: AiChatToolMode;
  /** Default reasoning effort for the Codex/ChatGPT desktop connector (null = provider default). */
  desktopReasoning: string | null;
  /** Present only when the backend meters Site AI; absent = "not tracked". */
  usage?: AiUsageInfo | null;
  /** False when the Site AI cannot take actions in FormLogic (served from the administrator's OAIY). */
  siteAiActions?: boolean;
}

/** PUT /api/ai/preferences body — usage is server-owned and never sent. */
export interface AiPreferencesInput {
  customToolConnection?: string | null;
  aiSource: AiSourceSetting;
  desktopProviderId: string | null;
  desktopModel: string | null;
  customProviderId: string | null;
  chatToolMode: AiChatToolMode;
  desktopReasoning?: string | null;
}

export type AiAllowanceMetric = 'ai_messages' | 'cloud_flow_runs';

/** One plan_allowances row (GET/PUT /api/admin/allowances). */
export interface PlanAllowance {
  plan: string;
  metric: AiAllowanceMetric | string;
  monthlyValue: number;
  enabled: boolean;
}

export type PlanAllowanceInput = PlanAllowance;

function nullableTrimmedString(value: unknown): string | null {
  return typeof value === 'string' && value.trim() !== '' ? value.trim() : null;
}

function normalizeAiPreferences(raw: unknown): AiPreferencesState {
  const body = recordValue(raw) ?? {};
  const inner = recordValue(body.data) ?? body;
  const usage = recordValue(inner.usage);
  return {
    aiSource: inner.aiSource === 'desktop' || inner.aiSource === 'custom' ? inner.aiSource : 'site',
    desktopProviderId: nullableTrimmedString(inner.desktopProviderId),
    desktopModel: nullableTrimmedString(inner.desktopModel),
    customProviderId: nullableTrimmedString(inner.customProviderId),
    ...(typeof inner.customToolConnection === 'string' ? { customToolConnection: inner.customToolConnection } : {}),
    chatToolMode: inner.chatToolMode === 'confirm' ? 'confirm' : 'auto',
    desktopReasoning: nullableTrimmedString(inner.desktopReasoning),
    ...(inner.siteAiActions === false ? { siteAiActions: false } : {}),
    ...(usage
      ? {
          usage: {
            used: typeof usage.used === 'number' && Number.isFinite(usage.used) ? usage.used : 0,
            limit: typeof usage.limit === 'number' && Number.isFinite(usage.limit) ? usage.limit : null,
          },
        }
      : {}),
  };
}

function normalizePlanAllowance(value: unknown): PlanAllowance | null {
  const row = recordValue(value);
  if (!row || typeof row.plan !== 'string' || row.plan === '') return null;
  if (typeof row.metric !== 'string' || row.metric === '') return null;
  return {
    plan: row.plan,
    metric: row.metric,
    monthlyValue: typeof row.monthlyValue === 'number' && Number.isFinite(row.monthlyValue) ? row.monthlyValue : 0,
    enabled: row.enabled !== false,
  };
}

function normalizePlanAllowances(raw: unknown): PlanAllowance[] {
  const body = recordValue(raw);
  const list = Array.isArray(raw) ? raw : Array.isArray(body?.data) ? body.data : Array.isArray(body?.allowances) ? body.allowances : [];
  return list.map(normalizePlanAllowance).filter((row): row is PlanAllowance => row !== null);
}

// ── Chat tool grants + catalog wire shapes (plan §5.4, Phase 6) ──────────────

/** POST /api/ai/chat-tool-grant response — one 10-minute grant per chat turn. */
export interface ChatToolGrant {
  grantToken: string;
  /** ISO-8601 expiry (server-side truth; the token itself is what the desktop presents). */
  expiresAt: string;
}

/** One entry of GET /api/ai/chat-tools/catalog (the v1 additive/read + guarded-write subset). */
export interface ChatToolDescriptor {
  name: string;
  description?: string;
  /** JSON-Schema-ish input description, passed through verbatim for display/future use. */
  inputSchema?: unknown;
}

function normalizeChatToolGrant(raw: unknown): ChatToolGrant | null {
  const body = recordValue(raw);
  const inner = recordValue(body?.data) ?? body;
  const grantToken = inner?.grantToken;
  const expiresAt = inner?.expiresAt;
  if (typeof grantToken !== 'string' || grantToken === '') return null;
  return { grantToken, expiresAt: typeof expiresAt === 'string' ? expiresAt : '' };
}

function normalizeChatToolCatalog(raw: unknown): ChatToolDescriptor[] {
  const body = recordValue(raw);
  const list = Array.isArray(raw) ? raw : Array.isArray(body?.tools) ? body.tools : Array.isArray(body?.data) ? body.data : [];
  const out: ChatToolDescriptor[] = [];
  for (const item of list) {
    const row = recordValue(item);
    if (!row || typeof row.name !== 'string' || row.name === '') continue;
    out.push({
      name: row.name,
      ...(typeof row.description === 'string' ? { description: row.description } : {}),
      ...(row.inputSchema !== undefined ? { inputSchema: row.inputSchema } : {}),
    });
  }
  return out;
}

// ── Flow execution location + desktop/cloud flow-run wire shapes (plan §5.7, Phase 5) ──

/** Where a flow is CONFIGURED to run (flow_definitions.execution_location). */
export type FlowExecutionLocation = 'auto' | 'desktop' | 'cloud';
/** Where a run actually EXECUTED (flow_run_logs.execution_location). */
export type FlowRunExecutedLocation = 'browser' | 'desktop' | 'cloud';

/** POST /api/desktop/flows/run body — routing plaintext + sealed envelope (plan §5.7/§5.1). */
export interface DesktopFlowRunEnqueueBody {
  targetInstanceId?: string;
  flowId: string;
  /** Browser per-run ephemeral X25519 public key (base64, 32 bytes) — never persisted. */
  ephPub: string;
  /** Base64 of the sealed frame blob (nonce || ct) — the backend relays it verbatim. */
  envelope: string;
  idempotencyKey?: string;
}

export interface DesktopFlowRunEnqueueResponse {
  requestId: string;
  status?: string;
  queuePos?: number;
  targetInstanceId?: string;
}

/** GET /api/desktop/flows/runs/{id} — queue position is computed at read time (plan §5.2). */
export interface DesktopFlowRunStatus {
  requestId: string;
  status: 'pending' | 'claimed' | 'running' | 'streaming' | 'done' | 'failed' | 'expired' | string;
  queuePos?: number;
  /** Sealed result frame (base64 nonce || ct), present once status is 'done'. */
  resultEnvelope?: string;
  /** SHA-256 of ciphertext; ordinary reads never acknowledge it automatically. */
  resultReceipt?: string;
  /** Typed failure code (plan §5.8) when status is failed/expired. */
  code?: string;
  message?: string;
}

/** POST /api/flows/{id}/run — the synchronous cloud run outcome. */
export interface CloudFlowRunResult {
  runId?: string;
  status: 'done' | 'error' | 'timeout' | 'cancelled' | string;
  result?: unknown;
  error?: { code?: string; message?: string; nodeId?: string } | null;
  /** As-executed location — always 'cloud' from this endpoint, echoed for the run UI. */
  executionLocation?: string;
  nodesExecuted?: number;
}

/** runFlowCloud failure extras: cloud_unsupported_node names the offending nodes here. */
export interface CloudFlowRunFailureDetails {
  nodes?: string[];
}

export type CloudFlowRunApiResponse = DesktopAiApiResponse<CloudFlowRunResult> & {
  details?: CloudFlowRunFailureDetails;
};

function firstStringField(...values: unknown[]): string | undefined {
  for (const value of values) {
    if (typeof value === 'string' && value !== '') return value;
  }
  return undefined;
}

function normalizeDesktopFlowRunEnqueue(inner: Record<string, unknown>): DesktopFlowRunEnqueueResponse {
  return {
    requestId: firstStringField(inner.requestId, inner.id) ?? '',
    ...(typeof inner.status === 'string' ? { status: inner.status } : {}),
    ...(typeof inner.queuePos === 'number' ? { queuePos: inner.queuePos } : {}),
    ...(typeof inner.targetInstanceId === 'string' ? { targetInstanceId: inner.targetInstanceId } : {}),
  };
}

function normalizeDesktopFlowRunStatus(inner: Record<string, unknown>): DesktopFlowRunStatus {
  return {
    requestId: firstStringField(inner.requestId, inner.id) ?? '',
    status: typeof inner.status === 'string' ? inner.status : 'pending',
    ...(typeof inner.queuePos === 'number' ? { queuePos: inner.queuePos } : {}),
    ...(typeof inner.resultEnvelope === 'string' ? { resultEnvelope: inner.resultEnvelope } : {}),
    ...(typeof inner.resultReceipt === 'string' ? { resultReceipt: inner.resultReceipt } : {}),
    ...(typeof inner.code === 'string' ? { code: inner.code } : {}),
    ...(typeof inner.message === 'string' ? { message: inner.message } : {}),
  };
}

function normalizeCloudFlowRunResult(inner: Record<string, unknown>): CloudFlowRunResult {
  const error = recordValue(inner.error);
  return {
    ...(firstStringField(inner.runId, inner.id) ? { runId: firstStringField(inner.runId, inner.id) } : {}),
    // A 2xx response without an explicit status word is a completed run.
    status: typeof inner.status === 'string' ? inner.status : 'done',
    ...('result' in inner ? { result: inner.result } : {}),
    ...(error
      ? {
          error: {
            ...(typeof error.code === 'string' ? { code: error.code } : {}),
            ...(typeof error.message === 'string' ? { message: error.message } : {}),
            ...(typeof error.nodeId === 'string' ? { nodeId: error.nodeId } : {}),
          },
        }
      : {}),
    ...(typeof inner.executionLocation === 'string' ? { executionLocation: inner.executionLocation } : {}),
    ...(typeof inner.nodesExecuted === 'number' ? { nodesExecuted: inner.nodesExecuted } : {}),
  };
}

interface UploadedFileMetadata {
  id: string;
  originalFilename: string;
  storedFilename: string;
  size: number;
  mimeType: string;
  url: string;
  /**
   * One-time upload claim (FILE-PRIV-001): kept inside the answer item so submission
   * proves this browser performed the upload. The server verifies and STRIPS it before
   * persisting — it never appears in stored answers.
   */
  claimToken?: string;
}

// Export singleton instance
export const api = new ApiClient(API_BASE_URL);

/**
 * Resolve a server-stored file URL (always root-relative `/api/files/...`) against the
 * configured API base, so uploaded-file downloads work under split-origin deployments
 * (including the dev default where VITE_API_URL points at another port).
 */
export function resolveFileUrl(url?: string | null): string {
  if (!url) return '';
  if (/^https?:\/\//i.test(url)) return url;
  if (url.startsWith('/api/')) return API_BASE_URL.replace(/\/$/, '') + url.slice(4);
  // Anything else — `javascript:`, `data:`, a bare scheme — is not a file we
  // issued and must never become a clickable href. React 19 does not block
  // javascript: URLs on its own.
  return '';
}

interface MarketplaceDemoSession {
  token: string;
  frameSignal?: 1;
  catalogueDesign?: import('./nativeHosting').CatalogueDesign | null;
  seedStatus?: 'ready' | 'unsupported' | 'empty' | 'failed' | 'partial' | 'unknown';
  expiresAt: string;
  renderMode: 'dom_ssr' | 'sandbox_web';
  hasBackend: boolean;
  backendRuntime: string | null;
  sourceProtected: boolean;
  framePath: string;
  slug: string;
}

interface MarketplaceDemoFieldOption {
  label: string;
  value: string;
}

interface MarketplaceDemoField {
  column: string;
  label: string;
  type: string;
  required: boolean;
  options: MarketplaceDemoFieldOption[];
}

interface MarketplaceDemoColumn {
  name: string;
  type: string;
  notnull: boolean;
  dflt_value: unknown;
  pk: boolean;
}

interface MarketplaceDemoTable {
  name: string;
  title: string;
  icon: string;
  description: string;
  primaryKey: string | null;
  statusColumn: string | null;
  columns: MarketplaceDemoColumn[];
  fields: MarketplaceDemoField[];
  rowCount: number;
  rows: Record<string, unknown>[];
  isFormTable: boolean;
}

interface MarketplaceDemoTablesResult {
  slug: string;
  tables: MarketplaceDemoTable[];
}

interface MarketplaceLicense {
  id: string;
  /** Null once the listing is gone: the licence outlives it. */
  catalogId: string | null;
  catalogSlug?: string | null;
  catalogName?: string | null;
  catalogIcon?: string | null;
  itemType?: string | null;
  sourceVisibility?: 'open' | 'private';
  billingModel?: string;
  buyerUserId: string;
  /** Null once the seller's account is gone. */
  sellerUserId: string | null;
  sellerName?: string | null;
  licenseKey: string;
  status: string;
  priceCents: number;
  currency: string;
  paymentProvider: string;
  createdAt?: string | null;
}

interface MarketplaceSellerStats {
  totalLicenses: number;
  paidSales: number;
  grossRevenueCents: number;
  currency: string;
  listings: Array<{
    id: string;
    slug: string;
    name: string;
    itemType: string;
    sourceVisibility: 'open' | 'private';
    priceCents: number;
    currency: string;
    billingModel: string;
    downloadCount: number;
    licenseCount: number;
    revenueCents: number;
  }>;
  recentSales: Array<{
    id: string;
    catalogSlug: string;
    catalogName: string;
    itemType: string;
    buyerName: string;
    priceCents: number;
    currency: string;
    paymentProvider: string;
    createdAt: string | null;
  }>;
}

interface MemberPlugin {
  id: string;
  userId: string;
  catalogId: string | null;
  catalogSlug: string;
  catalogIcon: string | null;
  licenseId: string | null;
  pluginSlug: string;
  name: string;
  description: string;
  version: string;
  hasRuntime: boolean;
  sourceProtected: boolean;
  compatibleWith: string | null;
  manifest: {
    name?: string;
    version?: string;
    renderMode?: 'dom_ssr' | 'sandbox_web';
    hasBackend?: boolean;
    backendRuntime?: string | null;
    routes?: Array<{ method: string; path: string }>;
  };
  capabilities: string[];
  settings: Record<string, unknown>;
  enabled: boolean;
  attachedAppCount: number;
  installedAt: string | null;
  updatedAt: string | null;
}

interface AppPluginAttachment {
  id: string;
  appId: string;
  memberPluginId: string;
  pluginSlug: string;
  catalogSlug: string;
  catalogIcon: string | null;
  name: string;
  description: string;
  version: string;
  hasRuntime: boolean;
  sourceProtected: boolean;
  compatibleWith: string | null;
  manifest: MemberPlugin['manifest'];
  capabilities: string[];
  enabled: boolean;
  attachmentEnabled: boolean;
  pluginGlobalEnabled: boolean;
  shareDatabase: boolean;
  mountPoint: string;
  config: Record<string, unknown>;
  createdAt: string | null;
  updatedAt: string | null;
}

// Export types
export type { User, FormResponse, FormAnalytics, ApiResponse, AIStatus, AIGeneratedField, AIFormGenerationResult, AIScriptGenerationResult, FormField, LinkedRecord, RelatedRecordGroup, Webhook, WebhookDelivery, FormVersion, PackData, PackImportResult, PackInstallation, PackUninstallResult, PackDescribeResult, PackCapabilitySummary, ApplicationPackageImportResult, CsvParseResult, CsvImportResult, AuditVerifyResult, ApiKey, ApiKeyCreated, DesktopConnection, AppDatabaseState, CatalogPack, PackScreenshot, PackVersionInfo, PackCatalogBrowseResult, PackFacet, PackFacets, PackRatingEntry, PackRatingsResult, UploadedFileMetadata, MarketplaceDemoSession, MarketplaceDemoField, MarketplaceDemoFieldOption, MarketplaceDemoColumn, MarketplaceDemoTable, MarketplaceDemoTablesResult, MarketplaceLicense, MarketplaceSellerStats, MemberPlugin, AppPluginAttachment };

export type ZippExtensionRuntimeId =
  | 'zipp-dotnet'
  | 'zipp-flash'
  | 'zipp-android'
  | 'zipp-ios'
  | 'zipp-bi'
  | 'zipp-office';
export type ZippExtensionModuleId = 'vb6' | 'zbc' | 'access' | 'excel';
export type RuntimeLicenseAudience = 'formlogic' | 'self-hosted' | 'softn' | 'oaiy' | 'oem';
export type RuntimeLicenseUsageClass =
  | 'formlogic-hosted'
  | 'commercial-self-hosted'
  | 'commercial-dev'
  | 'enterprise'
  | 'oem';

export interface RuntimeLicenseKeyStatus {
  configured: boolean;
  source: 'env' | 'file' | 'override' | 'unconfigured';
  algorithm: 'Ed25519';
  keyId: string;
  issuer: string;
  publicKeyBase64Url: string;
  sodiumAvailable: boolean;
  error: string | null;
  licenseIdentifier: string;
  licenseVersion: string;
  licenseSha256: string;
  licenseUrl: string;
  licensor: string;
  abn: string;
  acn: string;
}

export interface RuntimeEntitlementTokenEnvelope {
  tokenVersion: 1;
  algorithm: 'Ed25519';
  keyId: string;
  payloadBase64Url: string;
  signature: string;
}

export interface RuntimeLicenseRecord {
  licenseId: string;
  customerId: string;
  licenseeName: string | null;
  audience: RuntimeLicenseAudience;
  usageClass: RuntimeLicenseUsageClass;
  allowedRuntimes: ZippExtensionRuntimeId[];
  allowedModules: ZippExtensionModuleId[];
  allowedDomains: string[];
  offlineGraceSeconds: number;
  licenseIdentifier: string;
  licenseVersion: string;
  licenseSha256: string;
  keyId: string;
  issuedAt: string;
  expiresAt: string;
  iat: number;
  exp: number;
  issuedBy: string;
  notes: string | null;
  revokedAt: string | null;
  revokedBy: string | null;
  revocationReason: string | null;
  reinstatedAt: string | null;
  reinstatedBy: string | null;
  status: 'active' | 'revoked' | 'expired';
  token: RuntimeEntitlementTokenEnvelope;
}

export interface RuntimeLicenseAcceptanceRecord {
  id: string;
  schemaVersion: 1;
  licenseId: string | null;
  customerId: string;
  runtimeId: ZippExtensionRuntimeId;
  runtimeVersion: string | null;
  hostKind: RuntimeLicenseAudience;
  usageMode: string;
  license: string;
  licenseVersion: string;
  licenseSha256: string;
  acceptedAt: string;
  acceptedBy: string;
  authorityConfirmed: boolean;
}

export interface RuntimeLicenseOverview {
  key: RuntimeLicenseKeyStatus;
  counts: { total: number; active: number; revoked: number; expired: number };
  licenses: RuntimeLicenseRecord[];
  acceptances: RuntimeLicenseAcceptanceRecord[];
  options: {
    runtimes: ZippExtensionRuntimeId[];
    modules: ZippExtensionModuleId[];
    audiences: RuntimeLicenseAudience[];
    usageClasses: RuntimeLicenseUsageClass[];
    maxOfflineGraceSeconds: number;
  };
}

export interface IssueRuntimeLicenseInput {
  customerId: string;
  licenseeName?: string;
  audience: RuntimeLicenseAudience;
  usageClass: RuntimeLicenseUsageClass;
  allowedRuntimes: ZippExtensionRuntimeId[];
  allowedModules?: ZippExtensionModuleId[];
  allowedDomains?: string[];
  validDays: number;
  offlineGraceSeconds: number;
  notes?: string;
  recordLicenseAcceptance?: boolean;
}

export interface RuntimeLicenseVerifyResult {
  valid: boolean;
  revoked?: boolean;
  inOfflineGrace?: boolean;
  reason: string;
  claims?: Record<string, unknown>;
}

export interface RuntimeExtensionPackInfo {
  runtimeId: ZippExtensionRuntimeId;
  displayName: string;
  description: string;
  formats: string[];
  optionalModules: string[];
  experimental: boolean;
  installed: boolean;
  installedVersion: string | null;
  installedTag: string | null;
  installedAt: string | null;
  latestVersion: string | null;
  latestTag: string | null;
  latestArchiveBytes: number | null;
  updateAvailable: boolean;
}

export type RuntimeExtensionAuthorizationMode =
  | 'commercial-token'
  | 'server-key-auto'
  | 'license-accepted'
  | 'unlicensed';

export interface RuntimeExtensionTrustedKey {
  keyId: string;
  algorithm: 'Ed25519';
  publicKeyBase64Url: string;
  status: 'active';
}

export interface RuntimeExtensionsStatus {
  supported: boolean;
  webRootResolved: boolean;
  sodiumAvailable: boolean;
  curlAvailable: boolean;
  zipAvailable: boolean;
  installedCount: number;
  installedRuntimes: ZippExtensionRuntimeId[];
  catalogueReady: boolean;
  catalogueUrl: string;
  active?: boolean;
  authorizationMode?: RuntimeExtensionAuthorizationMode;
  updatesAvailable: number;
  checkedRemote: boolean;
  remoteRegistrySequence: number | null;
  remoteError: string | null;
  license: {
    identifier: string;
    version: string;
    sha256: string;
    url: string;
    repository: string;
    licensor: string;
    abn: string;
    acn: string;
    summaryPoints: string[];
  };
  licenseAcceptance: {
    schemaVersion: 1;
    license: string;
    licenseVersion: string;
    licenseSha256: string;
    acceptedAt: string;
    acceptedBy: string;
    authorityConfirmed: boolean;
    source: string;
  } | null;
  licenseAccepted: boolean;
  settings: {
    autoUpdateOnUpgrade: boolean;
    allowExperimental: boolean;
    entitlementConfigured: boolean;
    entitlementSource: 'env' | 'admin' | 'none';
    entitlementValid: boolean;
    entitlementReason: string | null;
    entitlementClaims: Record<string, unknown> | null;
  };
  packs: RuntimeExtensionPackInfo[];
}

export interface InstallRuntimeExtensionsInput {
  runtimes?: ZippExtensionRuntimeId[];
  acceptLicense: boolean;
  authorityConfirmed: boolean;
  autoUpdateOnUpgrade?: boolean;
  allowExperimental?: boolean;
  entitlementToken?: string | RuntimeEntitlementTokenEnvelope;
  replaceAll?: boolean;
}

export interface UpdateRuntimeExtensionSettingsInput {
  autoUpdateOnUpgrade?: boolean;
  allowExperimental?: boolean;
  entitlementToken?: string | RuntimeEntitlementTokenEnvelope;
  clearEntitlementToken?: boolean;
}

export interface RuntimeExtensionsPublicConfig {
  installed: boolean;
  active?: boolean;
  authorizationMode?: RuntimeExtensionAuthorizationMode;
  catalogueUrl: string;
  installedRuntimes: ZippExtensionRuntimeId[];
  allowExperimental: boolean;
  preAcceptedLicense: boolean;
  entitlementToken: RuntimeEntitlementTokenEnvelope | null;
  trustedEntitlementKeys?: RuntimeExtensionTrustedKey[] | null;
}
