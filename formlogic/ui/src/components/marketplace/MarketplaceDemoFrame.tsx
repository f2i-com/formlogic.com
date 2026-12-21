import { useCallback, useEffect, useId, useLayoutEffect, useRef, useState, useSyncExternalStore } from 'react';
import { ChevronDown, Palette, Lock, Monitor, Play, RefreshCw, ShieldCheck, Smartphone, Sparkles, Database } from 'lucide-react';
import { Button } from '../ui/Button';
import { resolveFileUrl, type MarketplaceDemoSession } from '../../lib/api';
import { sandboxSession, type SandboxIssue } from '../../lib/demoSandboxSession';
import { currentSessionGeneration, subscribeSessionGeneration } from '../../lib/sessionGeneration';
import { measurePilot } from '../../lib/pilotMetrics';
import { subscribeDemoDesign, type DemoDesignPreview } from '../../lib/demoDesign';
import type { SoftnBrand } from '../../types/app';
import { CatalogueBrandPanel } from '../apps/CatalogueBrandPanel';
import { SandboxTask } from './SandboxTask';
import { cn } from '../../lib/utils';

interface MarketplaceDemoFrameProps {
  slug: string;
  name: string;
  sourceProtected?: boolean;
  hasBackend?: boolean;
  backendRuntime?: string | null;
  renderMode?: 'dom_ssr' | 'sandbox_web';
  autoLaunch?: boolean;
  fullHeight?: boolean;
  compact?: boolean;
  refreshSignal?: number;
  resetSignal?: number;
  onSessionReady?: (session: MarketplaceDemoSession | null) => void;
  onSessionReset?: () => void;
}

export function MarketplaceDemoFrame(props: MarketplaceDemoFrameProps) {
  const generation = useSyncExternalStore(subscribeSessionGeneration, currentSessionGeneration, currentSessionGeneration);
  return <SandboxFrame key={`${generation}:${props.slug}`} {...props} />;
}

// Keep this separate from the session. Retrying a failed frame must not clear
// the visitor's temporary records or mint a second guest session.
function SandboxViewer({ session, name, busy, reload, replace }: {
  session: MarketplaceDemoSession;
  name: string;
  busy: boolean;
  reload: () => void;
  replace: () => void;
}) {
  const frame = useRef<HTMLIFrameElement>(null);
  const [problem, setProblem] = useState<'slow' | 'failed'>();
  const toggle = useRef<HTMLButtonElement>(null);
  const panelId = useId();
  const [preview, setPreview] = useState<DemoDesignPreview | null>(null);
  const [editor, setEditor] = useState<DemoDesignPreview | null>(null);
  const [applied, setApplied] = useState<{ target: DemoDesignPreview; brand: SoftnBrand }>();
  const expanded = !!preview && preview === editor && !problem;
  const current = applied?.target === preview ? applied.brand : undefined;
  // Keep the temporary design scoped to this frame's preview connection.
  useLayoutEffect(() => subscribeDemoDesign(frame, session, setPreview), [session]);
  const collapse = () => {
    setEditor(null);
    toggle.current?.focus({ preventScroll: true });
  };
  useLayoutEffect(() => {
    if (session.frameSignal !== 1) return;
    let settled = false;
    const timer = window.setTimeout(() => setProblem('slow'), 15_000);
    const receive = (event: MessageEvent) => {
      // No permissions or data flow through this channel. An opaque sandbox
      // has origin "null", so also bind notices to this specific window.
      if (settled || !event.source || event.source !== frame.current?.contentWindow || event.origin !== 'null') return;
      if (event.data !== 'fl-demo:ready' && event.data !== 'fl-demo:failed') return;
      settled = true;
      window.clearTimeout(timer);
      if (event.data === 'fl-demo:ready') {
        setProblem(undefined);
        measurePilot('sandbox_ready', session.slug);
      } else setProblem('failed');
    };
    window.addEventListener('message', receive);
    return () => {
      window.clearTimeout(timer);
      window.removeEventListener('message', receive);
    };
  }, [session]);
  return (
    <div className="@container flex h-full flex-col" onKeyDown={event => {
      if (expanded && event.key === 'Escape') {
        event.preventDefault();
        event.stopPropagation();
        collapse();
      }
    }}>
      {problem && (
        <div role="alert" className="space-y-2 border-b border-amber-200 bg-amber-50 p-3 text-sm text-amber-950 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100">
          <p>{problem === 'failed' ? 'The app encountered a problem while loading.' : 'Still waiting for the app to load.'} Reload the viewer to keep your temporary records, or start over with a new copy.</p>
          <div className="flex flex-wrap gap-2">
            <Button size="sm" variant="outline" disabled={busy} onClick={reload}>Reload viewer</Button>
            <Button size="sm" variant="outline" disabled={busy} onClick={replace}>Start fresh copy</Button>
          </div>
        </div>
      )}
      {preview && !problem && (
        <button ref={toggle} type="button" aria-expanded={expanded} aria-controls={expanded ? panelId : undefined}
          disabled={busy} onClick={() => setEditor(expanded ? null : preview)}
          className="flex min-h-11 w-full shrink-0 cursor-pointer items-center gap-2 border-b border-slate-200 bg-white px-3 text-sm font-semibold text-primary-700 hover:bg-primary-50 focus-visible:outline-2 focus-visible:-outline-offset-2 dark:border-slate-700 dark:bg-slate-900 dark:text-primary-300 dark:hover:bg-slate-800">
          <Palette className="size-4 shrink-0" aria-hidden="true" />
          Try colours and logo
          <span className="ml-auto hidden -space-x-1 @min-[17rem]:flex" aria-hidden="true">
            <span className="size-4 rounded-full border border-black/10" style={{ backgroundColor: current?.primary ?? preview.design.primary }} />
            <span className="size-4 rounded-full border border-black/10" style={{ backgroundColor: current?.secondary ?? preview.design.secondary }} />
          </span>
          <ChevronDown className={cn('size-4 shrink-0', expanded && 'rotate-180')} aria-hidden="true" />
        </button>
      )}
      <div className="relative flex min-h-0 flex-1">
        <iframe
          ref={frame}
          title={name + ' live sandbox'}
          src={resolveFileUrl(session.framePath)}
          onLoad={session.frameSignal === 1 ? undefined : () => measurePilot('sandbox_ready', session.slug)}
          sandbox="allow-scripts allow-forms"
          referrerPolicy="no-referrer"
          inert={expanded}
          className="min-h-0 w-full flex-1 border-0 bg-white"
        />
        {expanded && (
          <div id={panelId} className="absolute inset-0 overflow-y-auto overscroll-contain scroll-pb-20 bg-white px-3 pt-3 dark:bg-slate-900">
            <div className="mx-auto max-w-2xl">
              <CatalogueBrandPanel preview name={name} design={preview.design} disabled={busy} saved={current}
                onSave={async brand => {
                  if (!await preview.apply(brand)) return false;
                  setApplied({ target: preview, brand });
                  collapse();
                  return true;
                }} />
            </div>
          </div>
        )}
      </div>
    </div>
  );
}

function SandboxFrame({
  slug,
  name,
  sourceProtected = true,
  hasBackend = false,
  backendRuntime,
  renderMode,
  autoLaunch = false,
  fullHeight = false,
  compact = false,
  refreshSignal = 0,
  resetSignal = 0,
  onSessionReady,
  onSessionReset,
}: MarketplaceDemoFrameProps) {
  const [session, setSession] = useState<MarketplaceDemoSession | null>(null);
  const [loading, setLoading] = useState(false);
  const [resetting, setResetting] = useState(false);
  const [issue, setIssue] = useState<SandboxIssue | null>(null);
  const [warning, setWarning] = useState(false);
  const [expired, setExpired] = useState(false);
  const restartButton = useRef<HTMLButtonElement>(null);
  const resetButton = useRef<HTMLButtonElement>(null);
  const [throttled, setThrottled] = useState(false);
  const [device, setDevice] = useState<'desktop' | 'mobile'>('desktop');
  const [frameKey, setFrameKey] = useState(0);
  const activeRequest = useRef(0);
  const busy = useRef(false);
  const restoreFocus = useRef(false);
  const lastResetSignalRef = useRef<number>(resetSignal);
  const onSessionReadyRef = useRef(onSessionReady);
  const onSessionResetRef = useRef(onSessionReset);

  useEffect(() => {
    onSessionReadyRef.current = onSessionReady;
    onSessionResetRef.current = onSessionReset;
  }, [onSessionReady, onSessionReset]);


  useEffect(() => () => {
    ++activeRequest.current;
    busy.current = false;
  }, []);

  const request = useCallback(async (operation: 'start' | 'reset' | 'replace') => {
    if (busy.current || throttled) return;
    restoreFocus.current = document.activeElement === resetButton.current || document.activeElement === restartButton.current;
    busy.current = true;
    const seq = ++activeRequest.current;
    setLoading(operation !== 'reset');
    setResetting(operation === 'reset');
    setIssue(null);
    try {
      const result = await sandboxSession(slug, operation);
      if (seq !== activeRequest.current) return;
      if (result.issue) {
        if (operation === 'reset' || operation === 'replace') {
          // The reset may already have discarded this database. Never keep displaying a stale frame.
          setSession(null);
          onSessionReadyRef.current?.(null);
        }
        setIssue(result.issue);
        setThrottled(!!result.issue.retryAfter);
        return;
      }
      setSession(result.session);
      setWarning(false);
      setExpired(false);
      setFrameKey(k => k + 1);
      onSessionReadyRef.current?.(result.session);
      if (operation === 'reset') onSessionResetRef.current?.();
    } finally {
      if (seq === activeRequest.current) {
        busy.current = false;
        setResetting(false);
        setLoading(false);
      }
    }
  }, [slug, throttled]);

  useEffect(() => {
    if (!issue?.retryAfter) return;
    const wait = window.setTimeout(() => setThrottled(false), issue.retryAfter * 1000);
    return () => window.clearTimeout(wait);
  }, [issue]);

  const autoStarted = useRef(false);
  useEffect(() => {
    if (!autoLaunch || autoStarted.current) return;
    let cancelled = false;
    queueMicrotask(() => {
      if (cancelled) return;
      autoStarted.current = true;
      void request('start');
    });
    return () => { cancelled = true; };
  }, [autoLaunch, request]);

  useEffect(() => {
    if (resetSignal === lastResetSignalRef.current) return;
    lastResetSignalRef.current = resetSignal;
    void Promise.resolve().then(() => request(session ? 'reset' : 'replace'));
  }, [resetSignal, session, request]);

  useEffect(() => {
    if (!session) return;
    let timer: number;
    let disposed = false;
    const sync = () => {
      if (disposed) return;
      window.clearTimeout(timer);
      const remaining = Date.parse(session.expiresAt) - Date.now();
      if (remaining <= 0) {
        disposed = true;
        setSession(null);
        setWarning(false);
        setExpired(true);
        onSessionReadyRef.current?.(null);
        return;
      }
      const warn = remaining <= 120_000;
      setWarning(warn);
      timer = window.setTimeout(sync, warn ? remaining : remaining - 120_000);
    };
    document.addEventListener('visibilitychange', sync);
    window.addEventListener('pageshow', sync);
    window.addEventListener('focus', sync);
    queueMicrotask(sync);
    return () => {
      disposed = true;
      window.clearTimeout(timer);
      document.removeEventListener('visibilitychange', sync);
      window.removeEventListener('pageshow', sync);
      window.removeEventListener('focus', sync);
    };
  }, [session]);

  useEffect(() => {
    if (loading || resetting || throttled || !restoreFocus.current) return;
    restoreFocus.current = false;
    if (document.activeElement === document.body) {
      (session ? resetButton : restartButton).current?.focus({ preventScroll: true });
    }
  }, [loading, resetting, throttled, session]);
  const activeMode = session?.renderMode ?? renderMode;
  const activeBackend = session?.hasBackend ?? hasBackend;
  const activeRuntime = session?.backendRuntime ?? backendRuntime;

  return (
    <section
      aria-label="Interactive live sandbox"
      className={cn(
        'overflow-hidden bg-white dark:bg-slate-900',
        fullHeight
          ? 'flex h-full flex-col overflow-y-auto'
          : 'rounded-2xl border border-primary-200/80 shadow-sm dark:border-primary-500/30'
      )}
    >
      {!compact && <div className="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 bg-gradient-to-r from-primary-50/80 via-white to-indigo-50/60 px-4 py-3 dark:border-slate-800 dark:from-primary-500/10 dark:via-slate-900 dark:to-indigo-500/10">
        <div className="flex min-w-0 flex-wrap items-center gap-2">
          <span className="inline-flex items-center gap-1.5 rounded-full bg-primary-600 px-2.5 py-1 text-xs font-semibold text-primary-foreground">
            <Sparkles className="h-3.5 w-3.5" aria-hidden="true" />
            Live Sandbox
          </span>
          {sourceProtected && (
            <span className="inline-flex items-center gap-1 rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-1 text-xs font-medium text-emerald-800 dark:border-emerald-500/30 dark:bg-emerald-500/15 dark:text-emerald-300">
              <ShieldCheck className="h-3.5 w-3.5" aria-hidden="true" />
              {activeMode === 'dom_ssr' ? 'Server-Rendered DOM · Source Hidden' : 'Private Sandbox · Source Hidden'}
            </span>
          )}
          {activeBackend && (
            <span className="inline-flex items-center gap-1 rounded-full border border-slate-200 bg-white px-2.5 py-1 text-xs font-medium text-slate-700 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200">
              <Database className="h-3.5 w-3.5 text-indigo-500" aria-hidden="true" />
              Isolated Backend{activeRuntime ? ` (${activeRuntime})` : ''}
            </span>
          )}
        </div>

        <div className="flex flex-wrap items-center gap-2">
          {session && (
            <>
              <div className="hidden items-center rounded-lg border border-slate-200 bg-white p-0.5 dark:border-slate-700 dark:bg-slate-800 sm:inline-flex">
                <button
                  type="button"
                  onClick={() => setDevice('desktop')}
                  aria-label="Desktop preview width"
                  aria-pressed={device === 'desktop'}
                  className={cn(
                    'inline-flex h-8 w-8 cursor-pointer items-center justify-center rounded-md transition',
                    device === 'desktop'
                      ? 'bg-primary-50 text-primary-700 dark:bg-primary-500/20 dark:text-primary-300'
                      : 'text-slate-500 hover:text-slate-900 dark:text-slate-400 dark:hover:text-white'
                  )}
                >
                  <Monitor className="h-4 w-4" />
                </button>
                <button
                  type="button"
                  onClick={() => setDevice('mobile')}
                  aria-label="Mobile preview width"
                  aria-pressed={device === 'mobile'}
                  className={cn(
                    'inline-flex h-8 w-8 cursor-pointer items-center justify-center rounded-md transition',
                    device === 'mobile'
                      ? 'bg-primary-50 text-primary-700 dark:bg-primary-500/20 dark:text-primary-300'
                      : 'text-slate-500 hover:text-slate-900 dark:text-slate-400 dark:hover:text-white'
                  )}
                >
                  <Smartphone className="h-4 w-4" />
                </button>
              </div>
              <Button
                variant="outline"
                size="sm"
                ref={resetButton}
                onClick={() => void request('reset')}
                disabled={throttled}
                isLoading={resetting}
                leftIcon={<RefreshCw className="h-4 w-4" />}
              >
                Reset sandbox
              </Button>
            </>
          )}
        </div>
      </div>}

      {issue && (
        <div role="alert" className="border-b border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700 dark:border-red-500/30 dark:bg-red-950/30 dark:text-red-300">
          {issue.message}
        </div>
      )}

      {session && warning && (
        <p role="status" className="bg-amber-50 px-4 py-2 text-sm text-amber-950 dark:bg-amber-950 dark:text-amber-100">
          Your temporary copy expires at <time dateTime={session.expiresAt}>{new Date(session.expiresAt).toLocaleTimeString()}</time>. Its changes will be discarded.
        </p>
      )}
      {session && (session.seedStatus === 'partial' || session.seedStatus === 'failed' || session.seedStatus === 'empty' || session.seedStatus === 'unsupported') && (
        <p role="status" className="px-4 py-2 text-sm text-slate-700 dark:text-slate-200">
          {session.seedStatus === 'empty' ? 'This example starts empty by design.' :
            session.seedStatus === 'unsupported' ? 'This app manages its own example data.' :
              'The sample could not be fully loaded. You may need to finish setup in the app.'}
        </p>
      )}
      {session && !compact && session.seedStatus !== 'failed' && session.seedStatus !== 'partial' && session.seedStatus !== 'empty' && <SandboxTask slug={slug} onDismiss={() => resetButton.current?.focus()} />}

      {!session ? (
        <div className={cn('flex flex-col items-center justify-center gap-4 px-6 py-12 text-center', fullHeight && 'flex-1')}>
          <div className="flex h-14 w-14 items-center justify-center rounded-2xl bg-primary-100 text-primary-700 dark:bg-primary-500/15 dark:text-primary-300">
            <Play className="h-7 w-7" />
          </div>
          <div className="max-w-lg space-y-1.5">
            <h3 className="text-lg font-semibold text-slate-900 dark:text-white">
              {loading ? `Starting ${name} live sandbox…` : expired ? 'This temporary demo has expired.' : `Try ${name} live in a private sandbox`}
            </h3>
            <p className="text-sm leading-6 text-slate-600 dark:text-slate-300">
              Interact with the real app{activeBackend ? ' and its isolated temporary database' : ''} right here.
              {sourceProtected
                ? ' Hosted privately so only the live page DOM is shown while the creator’s source code and backend stay protected.'
                : ' Runs in an isolated sandbox without affecting your account.'}
            </p>
          </div>
          <Button
            variant="primary"
            size="lg"
            ref={restartButton}
            onClick={() => void request(expired ? 'replace' : 'start')}
            disabled={throttled}
            isLoading={loading}
            leftIcon={<Play className="h-5 w-5" />}
          >
            {loading ? 'Starting Sandbox…' : expired ? 'Restart sandbox' : issue ? 'Retry sandbox' : 'Launch Live Sandbox'}
          </Button>
          <p className="inline-flex items-center gap-1.5 text-xs text-slate-500 dark:text-slate-400">
            <Lock className="h-3.5 w-3.5" aria-hidden="true" />
            Temporary changes are discarded on expiry · Your login stays untouched
          </p>
        </div>
      ) : (
        <div className={cn(
          'flex flex-col items-center bg-slate-100/90 dark:bg-slate-950',
          fullHeight ? 'min-h-[min(15rem,50dvh)] flex-1' : 'sm:p-3'
        )}>
          <div
            className={cn(
              'overflow-hidden bg-white transition-all',
              fullHeight
                ? 'h-full w-full'
                : 'h-[clamp(19rem,78dvh,56rem)] sm:rounded-xl sm:border sm:border-slate-200 sm:shadow-inner dark:sm:border-slate-800',
              !fullHeight && (device === 'mobile' ? 'w-[390px] max-w-full' : 'w-full')
            )}
          >
            <SandboxViewer
              key={`${session.token}:${frameKey}:${refreshSignal}`}
              session={session}
              name={name}
              busy={loading || resetting || throttled}
              reload={() => setFrameKey(key => key + 1)}
              replace={() => void request('replace')}
            />
          </div>
          {!fullHeight && !compact && (
            <p className="mt-2.5 flex flex-wrap items-center justify-center gap-x-4 gap-y-1 px-3 pb-2.5 text-center text-xs text-slate-600 sm:p-0 dark:text-slate-400">
              <span>Your copy is private and temporary. Reset to start over.</span>
              {sourceProtected && <span>Source code stays on the server.</span>}
            </p>
          )}
        </div>
      )}
    </section>
  );
}
