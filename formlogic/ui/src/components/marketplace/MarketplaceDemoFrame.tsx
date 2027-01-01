import { useCallback, useEffect, useId, useLayoutEffect, useRef, useState, useSyncExternalStore, type ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { PreviewViewport } from './PreviewViewport';
import { ArrowUpRight, ArrowLeftRight, Minimize2, Maximize2, Ellipsis, PanelRightClose, PanelRightOpen, X, ChevronDown, Palette, Lock, Monitor, Play, RefreshCw, ShieldCheck, Smartphone, Sparkles, Database } from 'lucide-react';
import { Button } from '../ui/Button';
import { resolveFileUrl, type MarketplaceDemoSession } from '../../lib/api';
import { sandboxFramePath, sandboxSession, type SandboxIssue } from '../../lib/demoSandboxSession';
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
  /** The dashboard owns the launch button and removes the preview on close. */
  onClosePreview?: () => void;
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
function SandboxViewer({ session, name, busy, reload, replace, fullScreen, exit, closeOnExit, tools, phone }: {
  fullScreen: boolean;
  exit: () => void;
  closeOnExit: boolean;
  tools: ReactNode;
  phone: boolean;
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
  const menuId = useId();
  const menuButton = useRef<HTMLButtonElement>(null);
  const closeMenuButton = useRef<HTMLButtonElement>(null);
  const revealButton = useRef<HTMLButtonElement>(null);
  const [rail, setRail] = useState<'visible' | 'options' | 'hidden'>('visible');
  const [left, setLeft] = useState(false);
  const optionsOpen = fullScreen && rail === 'options';
  const dismissMenu = () => setRail('visible');
  const lastRail = useRef(rail);
  useLayoutEffect(() => {
    if (rail === lastRail.current) return;
    lastRail.current = rail;
    const target = rail === 'options' ? closeMenuButton : rail === 'hidden' ? revealButton : menuButton;
    target.current?.focus({ preventScroll: true });
  }, [rail]);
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
  const toolClass = 'relative grid size-11 shrink-0 cursor-pointer place-items-center rounded-full hover:bg-white/15 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-white';
  const colours = preview && (
    <span className={cn('flex -space-x-1', fullScreen && !expanded ? 'absolute bottom-1' : 'ml-auto')} aria-hidden="true">
      <span className={cn('rounded-full border', fullScreen && !expanded ? 'size-2.5 border-white' : 'size-4 border-black/10')} style={{ backgroundColor: current?.primary ?? preview.design.primary }} />
      <span className={cn('rounded-full border', fullScreen && !expanded ? 'size-2.5 border-white' : 'size-4 border-black/10')} style={{ backgroundColor: current?.secondary ?? preview.design.secondary }} />
    </span>
  );
  const hideTools = fullScreen && rail === 'hidden' && !expanded;
  return (
    <div className="relative flex h-full min-h-0 flex-col" onKeyDown={event => {
      if (event.key !== 'Escape' || !(expanded || optionsOpen)) return;
      event.preventDefault();
      event.stopPropagation();
      if (expanded) collapse();
      else dismissMenu();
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
      {/* Keep controls outside the app's layout, including on small landscape screens.
          The visitor can tuck them away or move them off a control in the app. */}
      <div className={cn(
        fullScreen && !expanded && 'absolute top-1/2 z-20 flex max-h-full -translate-y-1/2 flex-col overflow-y-auto rounded-full bg-slate-950/90 text-white shadow-lg ring-1 ring-white/20 backdrop-blur',
        fullScreen && !expanded && (left ? 'left-1.5' : 'right-1.5'),
        fullScreen && expanded && 'absolute inset-x-0 top-0 z-20',
        optionsOpen && 'invisible'
      )}>
        {hideTools && (
          <button ref={revealButton} type="button" title="Show preview controls" aria-label="Show preview controls"
            className="grid h-12 w-7 cursor-pointer place-items-center rounded-full focus-visible:outline-2 focus-visible:-outline-offset-2"
            onClick={dismissMenu}>
            <PanelRightOpen aria-hidden="true" className={cn('size-4', left && 'rotate-180')} />
          </button>
        )}
        {fullScreen && !hideTools && !expanded && (
          <button type="button" aria-label={closeOnExit ? 'Close modal' : 'Exit full screen'}
            title={closeOnExit ? 'Close preview' : 'Exit full screen'} className={toolClass} onClick={exit}>
            {closeOnExit ? <X className="size-5" aria-hidden="true" /> : <Minimize2 className="size-5" aria-hidden="true" />}
          </button>
        )}
        {preview && !problem && (
          <button ref={toggle} type="button" aria-expanded={expanded} aria-controls={expanded ? panelId : undefined}
            disabled={busy} onClick={() => setEditor(expanded ? null : preview)}
            title={expanded ? 'Back to preview' : 'Try colours and logo'}
            className={cn(fullScreen && !expanded ? toolClass :
              'flex min-h-11 w-full shrink-0 cursor-pointer items-center gap-2 border-b border-slate-200 bg-white px-3 text-sm font-semibold text-primary-700 hover:bg-primary-50 focus-visible:outline-2 focus-visible:-outline-offset-2 dark:border-slate-700 dark:bg-slate-900 dark:text-primary-300 dark:hover:bg-slate-800',
              hideTools && 'hidden')}>
            <Palette className={fullScreen && !expanded ? 'mb-2 size-5' : 'size-4 shrink-0'} aria-hidden="true" />
            <span className={fullScreen && !expanded ? 'sr-only' : undefined}>Try colours and logo</span>
            {colours}
            {(!fullScreen || expanded) && <ChevronDown className={cn('size-4 shrink-0', expanded && 'rotate-180')} aria-hidden="true" />}
          </button>
        )}
        {fullScreen && !expanded && !hideTools && (
          <button ref={menuButton} type="button" className={toolClass} title="Preview options" aria-label="Preview options"
            aria-expanded={optionsOpen} aria-controls={menuId} onClick={() => setRail('options')}>
            <Ellipsis className="size-5" aria-hidden="true" />
          </button>
        )}
      </div>
      <div className="relative flex min-h-0 flex-1 justify-center">
        <iframe
          ref={frame}
          title={name + ' live sandbox'}
          src={resolveFileUrl(sandboxFramePath(session))}
          onLoad={session.frameSignal === 1 ? undefined : () => measurePilot('sandbox_ready', session.slug)}
          sandbox="allow-scripts allow-forms"
          referrerPolicy="no-referrer"
          inert={expanded || optionsOpen}
          className={cn('h-full min-h-0 w-full border-0 bg-white', phone && 'sm:max-w-[390px]')}
        />
        {expanded && (
          <div id={panelId} className={cn('absolute inset-0 overflow-y-auto overscroll-contain scroll-pb-20 bg-white px-3 pt-3 dark:bg-slate-900', fullScreen && 'top-11')}>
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
      {fullScreen && (
        <div id={menuId} hidden={!optionsOpen} className="absolute inset-0 z-30 bg-slate-950/20"
          onClick={event => { if (event.target === event.currentTarget) dismissMenu(); }}>
          <div role="group" aria-label="Preview options" className={cn('absolute top-1/2 max-h-[calc(100%-1rem)] w-[calc(100%-1rem)] max-w-sm -translate-y-1/2 overflow-y-auto overscroll-contain rounded-2xl bg-white text-sm text-slate-800 shadow-2xl dark:bg-slate-900 dark:text-slate-100', left ? 'left-2' : 'right-2')}>
            <div className="flex items-center gap-2 py-2 pl-4 pr-1">
              <div className="min-w-0 flex-1">
                <h2 className="font-semibold break-words">{name}</h2>
                <p className="mt-0.5 text-xs text-slate-600 dark:text-slate-300">Temporary copy · Use sample data</p>
              </div>
              <button type="button" className="grid size-11 shrink-0 place-items-center rounded-full hover:bg-slate-100 dark:hover:bg-slate-800"
                ref={closeMenuButton} aria-label="Close preview options" onClick={dismissMenu}>
                <X className="size-5" aria-hidden="true" />
              </button>
            </div>
            {tools}
            <div className="flex flex-col p-1.5 font-medium [&>*]:flex [&>*]:min-h-11 [&>*]:items-center [&>*]:gap-2 [&>*]:rounded-xl [&>*]:px-3 [&>*:hover]:bg-slate-100 dark:[&>*:hover]:bg-slate-800">
              {closeOnExit && <Link aria-label="App details" to={'/packs/' + encodeURIComponent(session.slug)}>
                <ArrowUpRight className="size-4" aria-hidden="true" />App details
              </Link>}
              <button type="button" onClick={() => { setLeft(!left); dismissMenu(); }}>
                <ArrowLeftRight className="size-4" aria-hidden="true" />Move controls to the {left ? 'right' : 'left'}
              </button>
              <button type="button" onClick={() => setRail('hidden')}>
                <PanelRightClose className="size-4" aria-hidden="true" />Hide preview controls
              </button>
            </div>
          </div>
        </div>
      )}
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
  onClosePreview,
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
  // Explicit launches open at the browser's actual size. An editor that
  // embeds a live copy alongside its own settings gets an opt-in expand button.
  const [enlarged, setEnlarged] = useState(autoLaunch && !compact);
  const fullScreen = !!onClosePreview || enlarged;
  const changeSize = (next: boolean) => {
    setDevice('desktop');
    setEnlarged(next);
  };
  const exit = onClosePreview ?? (() => changeSize(false));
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

  const tools = session && (
    <>
      <div className="flex flex-wrap items-center justify-between gap-2 border-y border-slate-200 bg-slate-50 px-3 py-2 dark:border-slate-800 dark:bg-slate-950">
        <div className="hidden items-center rounded-xl border border-slate-200 bg-white p-0.5 dark:border-slate-700 dark:bg-slate-800 sm:inline-flex">
          {(['desktop', 'mobile'] as const).map(mode => {
            const Icon = mode === 'desktop' ? Monitor : Smartphone;
            const label = mode === 'desktop' ? 'Desktop preview width' : 'Mobile preview width';
            return (
              <button key={mode} type="button" onClick={() => setDevice(mode)}
                aria-label={label} title={label} aria-pressed={device === mode}
                className={cn('grid size-10 cursor-pointer place-items-center rounded-lg',
                  device === mode ? 'bg-primary-50 text-primary-700 dark:bg-primary-500/20 dark:text-primary-300'
                    : 'text-slate-500 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-700')}>
                <Icon className="size-5" aria-hidden="true" />
              </button>
            );
          })}
        </div>
        <Button variant="outline" size="sm" ref={resetButton} onClick={() => void request('reset')}
          disabled={throttled} isLoading={resetting} leftIcon={<RefreshCw className="size-4" />}>
          Reset sandbox
        </Button>
        {!fullScreen && <Button size="sm" onClick={() => changeSize(true)} leftIcon={<Maximize2 className="size-4" />}>Full screen</Button>}
      </div>
      {!compact && !['failed', 'partial', 'empty'].includes(session.seedStatus ?? '') &&
        <SandboxTask slug={slug} onDismiss={() => resetButton.current?.focus()} onInstall={exit} />}
    </>
  );

  return (
    <PreviewViewport active={fullScreen} name={name} onExit={exit} className={fullHeight ? 'h-full' : undefined}>
      <section
        aria-label="Interactive live sandbox"
        className={cn(
          'relative overflow-hidden bg-white dark:bg-slate-900',
          fullScreen || fullHeight
            ? 'flex h-full flex-col'
            : 'rounded-2xl border border-primary-200/80 shadow-sm dark:border-primary-500/30'
        )}
      >
        {!compact && !fullScreen && !session && <div className="border-b border-slate-200 bg-gradient-to-r from-primary-50/80 via-white to-indigo-50/60 px-4 py-3 dark:border-slate-800 dark:from-primary-500/10 dark:via-slate-900 dark:to-indigo-500/10">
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
        </div>}
        {!fullScreen && !compact && tools}
        {fullScreen && !session && (
          <button type="button" className="absolute top-1 right-1 z-10 grid size-11 place-items-center rounded-full bg-slate-950/90 text-white"
            aria-label={onClosePreview ? 'Close modal' : 'Exit full screen'} onClick={exit}>
            <X className="size-5" aria-hidden="true" />
          </button>
        )}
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

        {!session ? (
          <div className={cn('min-h-0 overflow-y-auto px-6 py-12 text-center', (fullHeight || fullScreen) && 'flex-1')}>
            <div className="flex min-h-full flex-col items-center justify-center gap-4">
              <div className="flex h-14 w-14 items-center justify-center rounded-2xl bg-primary-100 text-primary-700 dark:bg-primary-500/15 dark:text-primary-300">
                <Play className="h-7 w-7" />
              </div>
              <div className="max-w-lg space-y-1.5">
                <h2 className="text-lg font-semibold text-slate-900 dark:text-white">
                  {loading ? `Starting ${name} live sandbox…` : expired ? 'This temporary demo has expired.' : `Try ${name} live in a private sandbox`}
                </h2>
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
                onClick={() => { if (!fullHeight) changeSize(true); void request(expired ? 'replace' : 'start'); }}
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
          </div>
        ) : (
          <div className={cn(
            'relative flex min-h-0 flex-col bg-slate-100 dark:bg-slate-950',
            fullScreen || fullHeight ? 'flex-1' : 'h-[78dvh]'
          )}>
            {!fullScreen && compact && <button type="button" onClick={() => changeSize(true)}
              className="absolute top-1/2 right-1.5 z-10 grid size-11 -translate-y-1/2 place-items-center rounded-full bg-slate-950/90 text-white shadow-lg"
              aria-label="Full screen" title="Full screen">
              <Maximize2 className="size-5" aria-hidden="true" />
            </button>}
            <SandboxViewer
              key={`${session.token}:${frameKey}:${refreshSignal}`}
              session={session}
              name={name}
              busy={loading || resetting || throttled}
              fullScreen={fullScreen}
              exit={exit}
              closeOnExit={!!onClosePreview}
              tools={tools}
              phone={device === 'mobile'}
              reload={() => setFrameKey(key => key + 1)}
              replace={() => void request('replace')}
            />
          </div>
        )}
      </section>
    </PreviewViewport>
  );
}
