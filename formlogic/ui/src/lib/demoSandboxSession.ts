import { api, type MarketplaceDemoSession } from './api';
import { currentSessionGeneration, currentSessionOwner, subscribeSessionGeneration } from './sessionGeneration';

const PREFIX = 'fl-demo-sbx:v2:';
const VERIFY_AFTER = 5 * 60_000;

type StoredSession = MarketplaceDemoSession & { verifiedAt?: number };
type Operation = 'start' | 'reset' | 'replace';
type ErrorResponse = { status?: number; code?: string; retryAfter?: number; transportFailure?: boolean };
export type SandboxIssue = {
  kind: 'disabled' | 'unavailable' | 'capacity' | 'rate' | 'offline' | 'setup' | 'partial' | 'configuration';
  message: string;
  retryAfter?: number;
};
type Result = { session: StoredSession; issue?: never } | { issue: SandboxIssue; session?: never };
const launches = new Map<string, Promise<Result>>();
const memory = new Map<string, StoredSession>();
const storageKey = (slug: string) => PREFIX + encodeURIComponent(currentSessionOwner() ?? '') + ':' + slug;

// A token belongs to one tab and auth context. Never reuse it across logout or an account switch.
subscribeSessionGeneration(() => {
  launches.clear();
  memory.clear();
  try {
    for (let i = window.sessionStorage.length - 1; i >= 0; --i) {
      const key = window.sessionStorage.key(i);
      if (key?.startsWith(PREFIX)) window.sessionStorage.removeItem(key);
    }
  } catch { /* Private browsing may block storage entirely. */ }
});

function validSession(slug: string, session: StoredSession | null): session is StoredSession {
  return !!session && session.slug === slug && typeof session.token === 'string'
    && /^[a-zA-Z0-9_-]+$/.test(session.token)
    && session.framePath === `/api/packs/catalog/${encodeURIComponent(slug)}/demo/frame/${session.token}/`
    && Date.parse(session.expiresAt) > Date.now();
}

export function readStoredSandboxSession(slug: string): StoredSession | null {
  let session = memory.get(slug) ?? null;
  if (!session) {
    try {
      const value = window.sessionStorage.getItem(storageKey(slug));
      if (value) session = JSON.parse(value) as StoredSession;
    } catch { /* The in-memory session still works without storage. */ }
  }
  if (validSession(slug, session)) return session;
  if (session) writeStoredSandboxSession(slug, null);
  return null;
}

/**
 * Where the preview's frame opens, with the day and the time zone here: the sample in it is about
 * today, and the server's clock (UTC) is on another day for part of each one. One session keeps what it
 * opened with, so a page that is drawn again after midnight doesn't load the frame, and its work, anew.
 */
const openedOn = new Map<string, string>();
export function sandboxFramePath(session: MarketplaceDemoSession): string {
  let here = openedOn.get(session.token);
  if (!here) {
    const now = new Date();
    here = new URLSearchParams({
      day: [now.getFullYear(), now.getMonth() + 1, now.getDate()].map(part => String(part).padStart(2, '0')).join('-'),
      zone: Intl.DateTimeFormat().resolvedOptions().timeZone || '',
    }).toString();
    openedOn.set(session.token, here);
  }
  return `${session.framePath}?${here}`;
}

export function writeStoredSandboxSession(slug: string, session: StoredSession | null): void {
  const stored = validSession(slug, session) ? { ...session, verifiedAt: session.verifiedAt ?? Date.now() } : null;
  if (stored) memory.set(slug, stored);
  else memory.delete(slug);
  try {
    if (stored) window.sessionStorage.setItem(storageKey(slug), JSON.stringify(stored));
    else window.sessionStorage.removeItem(storageKey(slug));
  } catch { /* Fall back to tab memory. */ }
}

export function sandboxIssue(error: ErrorResponse = {}): SandboxIssue {
  // Only display local copy for known classes. Never echo a worker message, response or token.
  if (error.transportFailure || !error.status) return { kind: 'offline', message: 'Could not reach the demo server. Check your connection and try again.' };
  if (error.code === 'demo_disabled') return { kind: 'disabled', message: 'The publisher has turned off this demo.' };
  if (error.code === 'demo_configuration') return { kind: 'configuration', message: 'The publisher needs to check the sample setup before this demo can run.' };
  if (error.code === 'demo_partial') return { kind: 'partial', message: 'The sample data was incomplete. Try preparing a fresh copy.' };
  if (error.code === 'demo_setup_failed') return { kind: 'setup', message: 'The sample workspace could not be prepared. Try again.' };
  if (error.status === 429) {
    const capacity = error.code === 'demo_capacity';
    return {
      kind: capacity ? 'capacity' : 'rate',
      message: capacity ? 'All demo slots are busy. Try again shortly.' : 'Too many demo requests. Wait a moment before trying again.',
      retryAfter: Number.isFinite(error.retryAfter) ? Math.min(3600, Math.max(1, error.retryAfter!)) : 15,
    };
  }
  return { kind: 'unavailable', message: 'This preview is unavailable. Check the listing or try again later.' };
}

async function requestSession(slug: string, operation: Operation): Promise<Result> {
  const cached = operation === 'replace' ? null : readStoredSandboxSession(slug);
  if (cached && operation === 'reset') {
    const response = await api.resetMarketplaceDemo(slug, cached.token);
    if (!response.error && response.data?.reset) {
      const next = { ...cached, expiresAt: response.data.expiresAt, verifiedAt: Date.now() };
      if (validSession(slug, next)) return { session: next };
    }
    if (response.transportFailure || [401, 403, 404, 429].includes(response.status ?? 0)) {
      return { issue: sandboxIssue(response) };
    }
    // This is the sole owner of reset recovery. An expired or failed reset gets at most one replacement.
  } else if (cached) {
    if (!cached.hasBackend || (cached.verifiedAt && Date.now() - cached.verifiedAt < VERIFY_AFTER)) return { session: cached };
    const probe = await api.getMarketplaceDemoTables(slug, cached.token);
    if (!probe.error && probe.data && validSession(slug, cached)) return { session: { ...cached, verifiedAt: Date.now() } };
    if (probe.error && ![403, 404, 410].includes(probe.status ?? 0)) return { issue: sandboxIssue(probe) };
  }
  const response = await api.startMarketplaceDemo(slug);
  if (response.error) return { issue: sandboxIssue(response) };
  if (!response.data || !validSession(slug, response.data)) return { issue: sandboxIssue({ status: 500 }) };
  return { session: response.data };
}

/** The iframe and its companion form share one in-flight operation and isolated database. */
export function sandboxSession(slug: string, operation: Operation = 'start'): Promise<Result> {
  if (!slug) return Promise.resolve({ issue: sandboxIssue({ status: 404 }) });
  const pending = launches.get(slug);
  if (pending) return pending;
  const generation = currentSessionGeneration();
  const launch = requestSession(slug, operation)
    .catch((): Result => ({ issue: sandboxIssue() }))
    .then((result): Result => {
      if (currentSessionGeneration() !== generation || launches.get(slug) !== launch) {
        return { issue: sandboxIssue({ status: 403 }) };
      }
      if (result.session) writeStoredSandboxSession(slug, result.session);
      else if (operation !== 'start') writeStoredSandboxSession(slug, null);
      return result;
    })
    .finally(() => {
      if (launches.get(slug) === launch) launches.delete(slug);
    });
  launches.set(slug, launch);
  return launch;
}

// Form-runtime compatibility. Frame callers use the discriminated result above.
export async function ensureSandboxSession(slug: string, forceNew = false): Promise<MarketplaceDemoSession | null> {
  return (await sandboxSession(slug, forceNew ? 'replace' : 'start')).session ?? null;
}
export async function resetSandboxSession(slug: string): Promise<MarketplaceDemoSession | null> {
  return (await sandboxSession(slug, 'reset')).session ?? null;
}
