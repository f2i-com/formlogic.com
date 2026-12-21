// An installed native app, running: its runtime fetched for the signed-in member and mounted in
// the hosted app frame. The app's own page (/app/:slug/native) is this, full screen; the SoftN
// workspace and App Studio show the same thing in place as their preview. They used to frame that
// page instead, and a FormLogic page may not be framed (the web root sends frame-ancestors 'none'
// for every page of the app shell), so on a real server the preview was refused by the browser.
import { lazyWithRetry } from '../../lib/lazyWithRetry';
import { Suspense, useCallback, useContext, useEffect, useMemo, useRef, useState, useSyncExternalStore } from 'react';
import { DomainSignInContext, isAnotherAddress } from '../../lib/domainSignIn';
import { Link } from 'react-router-dom';
import { useAuthStore } from '../../stores/authStore';
import { api } from '../../lib/api';
import type { NativeRuntimeProject } from '../../lib/nativeHosting';
import { isNativeStorageScope } from '../../lib/nativeAppStorage';
import { currentSessionGeneration, currentSessionOwner, isSessionGenerationCurrent, subscribeSessionGeneration } from '../../lib/sessionGeneration';
import { HostedAppFrame } from './HostedAppFrame';
import { SiteAppFrame, type SiteProblem, type SoftnConsoleEntry } from './SiteAppFrame';
import { buildAppAddress, isDomainReservedPath, placeWithoutQuery, readAppPlace, resolveAppBasePrefix } from '../../lib/nativeRouteAddress';
import { AppSplash } from './AppSplash';
import { WalletSheet } from '../apps/WalletSheet';
import { workspaceCandidate } from '../apps/workspaceCandidate';
import { AddAppSheet } from '../apps/AddAppSheet';
import { ListenQuestion, ListeningBar } from './NativeListening';
import { useNativeDictation } from './useNativeDictation';
import { useNarratorSpeech } from './useNarratorSpeech';
import { useAppOffer } from './useAppOffer';
import { canRecord } from '../../lib/dictationRecorder';
import type { NativeHost } from '../../lib/nativeHost';
import { applyAppHead, rememberedLook, rememberLook, type NativeLook } from '../../lib/appLook';
import { passAction, unmetRequirement } from '../../lib/passes';

/** The codes an app refuses with when it requires a pass the member does not hold (AccessGateService). */
const PASS_REFUSALS = ['pass_required', 'plugin_unavailable'];

const PhoneRequests = lazyWithRetry(() => import('../apps/PhoneRequests').then(m => ({ default: m.PhoneRequests })));
const WorkspaceConnections = lazyWithRetry(() => import('../apps/WorkspaceConnections'));
const AppointmentCalendar = lazyWithRetry(() => import('../apps/AppointmentCalendar').then(m => ({ default: m.AppointmentCalendar })));

function phoneInbox(manifest?: string): 'food-orders' | 'dog-walking' | undefined {
  if (!manifest || (!manifest.includes('food-orders') && !manifest.includes('dog-walking'))) return;
  try {
    const id = JSON.parse(manifest)?.id;
    if (id === 'food-orders' || id === 'dog-walking') return id;
  } catch { /* Unrelated or invalid manifest. */ }
}

/**
 * A person's answer to an app that asks to use files on this device (its owner's choice is 'ask'):
 * Allow is kept on this device; Not now for this browser session only, so they are asked again
 * another day rather than never. Keyed by the app's id, which a renamed app keeps, and for a members'
 * app by the member too: another account on this browser is asked for itself.
 */
const filesKey = (appId: string) => `formlogic:native-files:v1:${appId}`;
function filesAnswer(appId: string): 'allow' | 'deny' | null {
  try { if (localStorage.getItem(filesKey(appId)) === 'allow') return 'allow'; } catch { /* Asked again. */ }
  try { if (sessionStorage.getItem(filesKey(appId)) === 'deny') return 'deny'; } catch { /* Asked again. */ }
  return null;
}
function rememberFilesAnswer(appId: string, answer: 'allow' | 'deny'): void {
  try { if (answer === 'allow') localStorage.setItem(filesKey(appId), 'allow'); else sessionStorage.setItem(filesKey(appId), 'deny'); } catch { /* This visit only. */ }
}

/**
 * `fullScreen`: the app is the whole page, and names the tab, wears its icon and installs as itself.
 * `onDomain`: that page is the app's own domain, whose manifest the domain's router already set.
 * `onLook`: told the app's look (its loading background) for the page around it. `signInTo`: where a
 * refused visitor goes. `plugin`: this is a plugin's own page, given its two bridge actions
 * (HostedAppFrame). `onSiteProblem`: told what the browser refused a JavaScript app, and errors in
 * it, for its owner to be shown (SiteAppFrame).
 */
export function NativeAppView({ slug, fullScreen = false, onDomain = false, onLook, signInTo, plugin, onSiteProblem, onConsole, showExtensionLicenseNotice = false }: { slug: string; fullScreen?: boolean; onDomain?: boolean; onLook?: (look: NativeLook | null) => void; signInTo?: string; plugin?: { context: Record<string, unknown>; onDone: () => void; onCamera?: () => void }; onSiteProblem?: (problem: SiteProblem) => void; onConsole?: (entry: SoftnConsoleEntry) => void; showExtensionLicenseNotice?: boolean }) {
  const userId = useAuthStore(state => state.user?.id);
  const generation = useSyncExternalStore(subscribeSessionGeneration, currentSessionGeneration);
  // `engine`: the server's engine decision for this mount (absent from a server before E0).
  const platform = useContext(DomainSignInContext);
  // A domain of its own, at an address that is neither FormLogic's nor a local test one, whose
  // storage may hold other SoftN pages' keys. Only there does the app take the site's earlier saves.
  const ownDomain = onDomain && isAnotherAddress(platform);
  // `pass`: refused for a pass the app requires, met on the main site at `verifyPath` (none when
  // the plugin that issues it is off or gone).
  // The loading colours: the server's, else what this browser saw last time, else the site's own.
  const [seen, setLook] = useState<{ slug: string; look: NativeLook | null } | null>(null);
  // Read once for each app (a plugin's page looks like the site's own).
  const remembered = useMemo(() => plugin ? null : rememberedLook(slug), [plugin, slug]);
  const look = seen?.slug === slug ? seen.look : remembered;
  // The app's name as soon as the project has come, for the tab while its media download.
  const [early, setEarly] = useState<{ slug: string; name?: string } | null>(null);
  // Bumped by Try again, and by the connection coming back after a failed opening: asks again.
  const [attempt, setAttempt] = useState(0);
  // `updates`: the server shows this person a newer version as it is published (the app's owner).
  const [result, setResult] = useState<{ slug: string; userId?: string; generation: number; name?: string; project?: NativeRuntimeProject; engine?: { id: string; revision: string }; isOwner?: boolean; updates?: boolean; updatesEvery?: number; error?: string; retry?: boolean; pass?: { verifyPath: string | null; action: string } } | null>(null);
  useEffect(() => {
    let cancelled = false;
    const stillCurrent = () => !cancelled && isSessionGenerationCurrent(generation);
    // The app's look and name as soon as the server says them, before its media have downloaded (a
    // plugin's page looks like the site's own, and the server sends none for it).
    const seeLook = (next: NativeLook | null, known?: { name?: string }) => {
      if (!stillCurrent()) return;
      setLook({ slug, look: next }); rememberLook(slug, next);
      setEarly({ slug, name: known?.name });
    };
    void api.getNativeRuntime(slug, seeLook).then(async response => {
      if (!stillCurrent()) return;
      const project = response.data?.project;
      const scope = project?.storageScope;
      const admitted = project && isNativeStorageScope(scope) && scope.access === project.access &&
        (scope.access === 'application' || (scope.userId === userId && scope.userId === currentSessionOwner()));
      // No answer at all is said plainly: the browser's own words ("Failed to fetch") say nothing to a player.
      const error = response.transportFailure ? 'This app could not be opened. Check your connection and try again.'
        : response.error || (!admitted ? 'This app could not verify its browser storage access. Please reload or sign in again.' : undefined);
      let pass: { verifyPath: string | null; action: string } | undefined;
      if (response.error && PASS_REFUSALS.includes(response.code ?? '')) {
        // Which requirement, and where it is met: from the app's membership, which stays open.
        const membership = await api.getAppMembership(slug).catch(() => null);
        if (!stillCurrent()) return;
        const unmet = unmetRequirement(membership?.data?.requirements);
        pass = { verifyPath: unmet && unmet.available ? unmet.verifyPath : null, action: unmet ? passAction(unmet) : 'Continue' };
      }
      // What asking again may cure: no answer, the app updated while it opened, a busy server.
      const status = response.status ?? 0;
      const retry = !!response.error && (!!response.transportFailure || status === 408 || status === 409 || status === 429 || status >= 500);
      setResult({ slug, userId, generation, name: response.data?.name, project: error ? undefined : project, engine: response.data?.engine, isOwner: response.data?.isOwner === true, updates: response.data?.updates === 'live', updatesEvery: response.data?.updatesEvery, error, retry, pass });
    }).catch(() => {
      if (stillCurrent()) setResult({ slug, userId, generation, error: 'This app could not be opened. Check your connection and try again.', retry: true });
    });
    return () => { cancelled = true; };
  }, [slug, userId, generation, attempt]);
  const current = result?.slug === slug && result.userId === userId && result.generation === generation ? result : null;
  const project = current?.project;
  const error = current?.error;
  // Whether the app may use files on this device: the owner's choice from the admitted runtime GET,
  // and where the owner chose to ask, this person's answer, given before the app opens (a grant
  // changed under a running app restarts it). Asked in this page, which the app cannot draw over.
  const filesAppId = project?.files !== 'ask' ? null : project.storageScope.access === 'members'
    ? `${project.storageScope.appId}:${project.storageScope.userId}` : project.storageScope.appId;
  const [answered, setAnswered] = useState<{ appId: string; answer: 'allow' | 'deny' } | null>(null);
  const answer = filesAppId ? (answered?.appId === filesAppId ? answered.answer : filesAnswer(filesAppId)) : null;
  const filesGranted = project?.files === 'allow' || (project?.files === 'ask' && answer === 'allow');
  const isOwner = current?.isOwner === true;
  // Storage identity comes only from the admitted runtime GET, never app files or iframe input.
  const native = useMemo(() => project ? { assets: project.assets, media: project.media?.sha256, origins: project.origins, access: project.access, allowCredentialedUploads: Boolean(userId && (project.access === 'members' || isOwner)), storageScope: project.storageScope, files: filesGranted, look: plugin ? undefined : (look ?? null), visitor: !plugin && !!project.formlogic?.visitors, wallet: !plugin && !!project.formlogic?.payments, containerBackend: plugin ? undefined : project.containerBackend } : undefined, [project, userId, isOwner, filesGranted, look, plugin]);
  const answerFiles = (choice: 'allow' | 'deny') => {
    if (!filesAppId) return;
    rememberFilesAnswer(filesAppId, choice);
    setAnswered({ appId: filesAppId, answer: choice });
  };
  // A newer version of the app while it is open, for whoever the server shows one live (`updates`:
  // everyone it admits to the app). The page asks for the version now and then while it is looked
  // at, as far apart as the server says (`updatesEvery`: the owner's page sooner than everyone
  // else's). A newer one is fetched as an opening is, held to the same admission, and handed to
  // the running frame where nothing but its files differs (HostedAppFrame's `update`): the app
  // goes on from where it stood. Anything else about it differing, or a frame that cannot take it,
  // opens it the way a newer version always was opened, with new props in a new frame.
  // A JavaScript app (`site`) is never handed files: its newer version is at a new address, which
  // the answer fetched here names, and its frame loads that afresh (SiteAppFrame).
  const live = !!project && !!current?.updates && !plugin;
  // Never more often than every ten seconds nor less than every ten minutes, whatever is sent.
  const sent = current?.updatesEvery;
  const every = typeof sent === 'number' && Number.isFinite(sent) ? Math.min(600, Math.max(10, Math.round(sent))) : 20;
  const [newer, setNewer] = useState<{ of: NativeRuntimeProject; version: number; client: Record<string, string>; assets: NativeRuntimeProject['assets']; media?: string; engine?: { id: string; revision: string } } | null>(null);
  // The newest version this page holds of the app it opened (`of`): the opening's, then each newer
  // one as it is fetched, whole, with the media that are its own. (What a frame runs, and which
  // media it holds, is the frame's to know: HostedAppFrame.)
  const held = useRef<{ of: NativeRuntimeProject; version: number; project: NativeRuntimeProject; engine?: { id: string; revision: string } } | null>(null);
  // A version the server named that could not be fetched, and when: it is not asked for every time.
  const unfetched = useRef<{ version: number; at: number } | null>(null);
  const reopenWith = useCallback((of: NativeRuntimeProject, next: NativeRuntimeProject, engine?: { id: string; revision: string }) => {
    setNewer(null);
    setResult(was => was && was.project === of ? { ...was, project: next, engine } : was);
  }, []);
  useEffect(() => {
    if (!live || !project) return;
    let cancelled = false;
    let asking = false;
    let asked = 0;
    const stillCurrent = () => !cancelled && isSessionGenerationCurrent(generation);
    if (held.current?.of !== project) {
      held.current = { of: project, version: project.version, project };
      unfetched.current = null;
    }
    const check = async () => {
      const now = held.current;
      if (asking || !now || document.visibilityState !== 'visible' || Date.now() - asked < 3000) return;
      asking = true;
      asked = Date.now();
      try {
        const probe = await api.getNativeVersion(slug);
        const version = probe.data?.version;
        if (!stillCurrent() || held.current !== now || typeof version !== 'number' || version === now.version) return;
        // The server names a version by its number alone: one it then would not serve (its engine
        // not installed here, say), or that did not arrive, is asked for again in two minutes, not
        // every twenty seconds.
        if (unfetched.current?.version === version && Date.now() - unfetched.current.at < 120_000) return;
        const have = now.project.media?.sha256;
        const response = await api.getNativeRuntime(slug, undefined, { media: have });
        if (!stillCurrent() || held.current !== now) return;
        const next = response.data?.project;
        const scope = next?.storageScope;
        // Held to what an opening is held to. One that is refused, or does not check, leaves the app
        // on screen as it is.
        if (response.error || !next || !isNativeStorageScope(scope) || scope.access !== next.access ||
          (scope.access !== 'application' && (scope.userId !== userId || scope.userId !== currentSessionOwner()))) {
          unfetched.current = { version, at: Date.now() };
          return;
        }
        unfetched.current = null;
        if (next.version === now.version) return;
        // The media this page already holds were not downloaded again: they are this version's too.
        const whole: NativeRuntimeProject = !!next.media && next.media.sha256 === have ? { ...next, assets: now.project.assets } : next;
        const engine = response.data?.engine;
        held.current = { of: project, version: whole.version, project: whole, engine };
        // In place only where nothing but the files differs: its storage, access, the origins it may
        // call and what it may ask of the device and of FormLogic are settled as a frame opens.
        // (Its engine too: the frame, which knows the one it runs on, holds the version to that.)
        // Never a JavaScript app, before or after: the frame it runs in loads its own files.
        const was = project.storageScope;
        const inPlace = !project.site && !next.site && next.access === project.access && scope.appId === was.appId && scope.access === was.access &&
          (scope.access !== 'members' || (was.access === 'members' && scope.userId === was.userId)) &&
          next.files === project.files && !!next.listen === !!project.listen && !!next.listenOnDevice === !!project.listenOnDevice && !!next.offers === !!project.offers &&
          (next.containerBackend ?? null) === (project.containerBackend ?? null) &&
          JSON.stringify(next.origins ?? []) === JSON.stringify(project.origins ?? []) &&
          JSON.stringify(next.formlogic ?? null) === JSON.stringify(project.formlogic ?? null);
        if (!inPlace) { reopenWith(project, whole, engine); return; }
        // It stays the frame's to take for as long as it is the newest: a frame opened again for
        // these same props (the person's answer about files changed, another tab saved) is handed it too.
        setNewer({ of: project, version: whole.version, client: whole.client, assets: whole.assets, media: whole.media?.sha256, engine });
      } catch { /* Asked again later. */ } finally { asking = false; }
    };
    const again = () => { void check(); };
    const timer = window.setInterval(again, every * 1000);
    document.addEventListener('visibilitychange', again);
    window.addEventListener('focus', again);
    return () => {
      cancelled = true;
      window.clearInterval(timer);
      document.removeEventListener('visibilitychange', again);
      window.removeEventListener('focus', again);
    };
  }, [live, every, project, slug, generation, userId, reopenWith]);
  // A frame that cannot take the newest version (an older runtime, another engine, its own answer)
  // has it opened the way a newer version always was. One that took it needs nothing more.
  const onUpdate = useCallback((version: number, outcome: 'taken' | 'reopen') => {
    const newest = held.current;
    if (outcome !== 'reopen' || !newest || newest.version !== version || newest.project === newest.of) return;
    reopenWith(newest.of, newest.project, newest.engine);
  }, [reopenWith]);
  const update = useMemo(() => newer && newer.of === project ? { version: newer.version, client: newer.client, assets: newer.assets, media: newer.media, engine: newer.engine } : undefined, [newer, project]);
  useEffect(() => { onLook?.(look); }, [look, onLook]);
  // The tab's icon, the theme colour and description, and (off a domain, once published) the
  // manifest that installs it.
  useEffect(() => {
    if (!fullScreen || !look || plugin) return;
    return applyAppHead(slug, look, { manifest: !onDomain && look.installable });
  }, [fullScreen, look, onDomain, plugin, slug]);
  const name = current?.name ?? (early?.slug === slug ? early.name : undefined);
  const title = fullScreen ? name : undefined;
  useEffect(() => {
    if (!title) return;
    const previous = document.title;
    document.title = title;
    // And the name an iPhone gives it on a home screen, which Safari takes from this before the manifest.
    const apple = document.head.querySelector<HTMLMetaElement>('meta[name="apple-mobile-web-app-title"]');
    const before = apple?.getAttribute('content');
    apple?.setAttribute('content', title);
    return () => {
      document.title = previous;
      if (apple && before !== null && before !== undefined) apple.setAttribute('content', before);
    };
  }, [title]);
  // Asks again, on the splash rather than under the old error. A failed opening that asking again
  // may cure is asked again by itself when the connection comes back.
  const askAgain = () => { setResult(null); setAttempt(value => value + 1); };
  // A JavaScript app's frame lost the app and its address did not bring it back (SiteAppFrame):
  // the address is asked for again, once. Asked again and again it would open and lose the app in
  // a loop, so a second loss soon after is left as the frame shows it.
  // Expose SoftN and JS site pages cleanly in the browser address bar (`/about.html` on a custom
  // domain, `/app/<slug>/about.html` or `/app/<slug>/native/about.html` on the platform host) while
  // still reading legacy `#/about.html` bookmarks. For SoftN container apps, navigating to a new
  // page pushes a browser history entry so Back/Forward works seamlessly via `popstate`. For built
  // JavaScript sites (iframe navigation already pushes browser history), the address bar is updated
  // in place via `replaceState` so Back/Forward takes one click.
  const readCurrentPlace = useCallback((): string | null => readAppPlace({
    pathname: window.location.pathname,
    search: window.location.search,
    hash: window.location.hash,
    slug,
    onDomain,
  }), [slug, onDomain]);
  const [startAt] = useState(() => fullScreen ? readCurrentPlace() : null);
  // A place as this app's frame keeps it. SoftN's frame keeps no query (HostedAppFrame hands it
  // none, and it says none back), so to it `/pricing.html?utm_source=x` is the place
  // `/pricing.html`. A JavaScript site's router reads its query, and there it is part of the place.
  const isSite = !!project?.site;
  const framePlace = useCallback((place: string): string => isSite ? place : placeWithoutQuery(place), [isSite]);
  const lastPlaceRef = useRef<string>(startAt ?? '/');
  const fromPopstateRef = useRef<string | null>(null);
  const initialPlaceSyncedRef = useRef<boolean>(false);
  const navSeqRef = useRef<number>(0);
  // After Back or Forward the frame is sent to the entry's place. An app whose logic starts on a
  // named page then tells that place and, right after, a named page of it (`/`, then `/#home`).
  // That second step is still the entry Back or Forward showed: it is written over the entry, as
  // pushing it would drop every entry ahead of it (Forward then went nowhere).
  const settlingRef = useRef<{ page: string; until: number } | null>(null);
  const [navigateTo, setNavigateTo] = useState<{ place: string; seq: number } | null>(null);
  const initialCanonicalRef = useRef<string | null>(null);
  useEffect(() => {
    const canonical = document.head.querySelector<HTMLLinkElement>('link[rel="canonical"]');
    initialCanonicalRef.current = canonical?.getAttribute('href') ?? null;
    return () => {
      const currentCanonical = document.head.querySelector<HTMLLinkElement>('link[rel="canonical"]');
      if (currentCanonical && initialCanonicalRef.current !== null) {
        currentCanonical.setAttribute('href', initialCanonicalRef.current);
      }
    };
  }, [slug, onDomain]);

  // An app that changes its place many times a second (a slider that writes it) is followed a few
  // times a second, to the last place it said: browsers refuse an address rewritten without end.
  const routing = useRef<{ timer: number; path: string | null }>({ timer: 0, path: null });
  useEffect(() => () => window.clearTimeout(routing.current.timer), []);
  const writeRoute = useCallback((path: string) => {
    const nextUrl = buildAppAddress(path, {
      pathname: window.location.pathname,
      search: window.location.search,
      slug,
      onDomain,
    });
    if (!nextUrl) return;
    const currentUrl = `${window.location.pathname}${window.location.search}${window.location.hash}`;
    const wasPopstate = fromPopstateRef.current === path;
    if (wasPopstate) fromPopstateRef.current = null;
    let settling = settlingRef.current;
    if (settling && Date.now() >= settling.until) {
      settling = null;
      settlingRef.current = null;
    }
    const settles = !wasPopstate && settling !== null && path !== settling.page && path.split('#')[0] === settling.page;
    if (settles) {
      settlingRef.current = null;
      fromPopstateRef.current = null;
    }
    const isInitialSync = !initialPlaceSyncedRef.current;
    initialPlaceSyncedRef.current = true;
    lastPlaceRef.current = path;
    if (nextUrl === currentUrl) return;
    // The address already names this place, with a query the frame does not keep (a link that
    // arrived with `?utm_source=…` on it, or Back to one): it is left as the visitor has it rather
    // than rewritten without the query.
    const here = readCurrentPlace();
    if (here !== null && here !== path && framePlace(here) === path) return;
    const shouldPush = !isSite && !wasPopstate && !isInitialSync && !settles;
    try {
      // Defense-in-depth containment: assert resolved target stays inside the app prefix (or non-reserved domain route).
      const resolved = new URL(nextUrl, window.location.origin);
      if (resolved.origin !== window.location.origin) return;
      if (onDomain) {
        if (isDomainReservedPath(resolved.pathname)) return;
      } else {
        const base = resolveAppBasePrefix(window.location.pathname, slug, false);
        if (base !== null) {
          const lowerRes = resolved.pathname.toLowerCase();
          const lowerBase = base.toLowerCase();
          if (lowerRes !== lowerBase && !lowerRes.startsWith(`${lowerBase}/`)) return;
        }
      }
      if (shouldPush) window.history.pushState(window.history.state, '', nextUrl);
      else window.history.replaceState(window.history.state, '', nextUrl);
      // Keep canonical link aligned with the currently displayed clean page URL.
      const canonical = document.head.querySelector<HTMLLinkElement>('link[rel="canonical"]');
      if (canonical) canonical.href = `${window.location.origin}${resolved.pathname}${resolved.search}`;
    } catch { /* The address stays as it was. */ }
  }, [slug, onDomain, isSite, readCurrentPlace, framePlace]);
  const followRoute = useCallback((path: string) => {
    routing.current.path = path;
    if (routing.current.timer) return;
    writeRoute(path);
    routing.current.timer = window.setTimeout(() => {
      routing.current.timer = 0;
      if (routing.current.path !== null && routing.current.path !== path) writeRoute(routing.current.path);
    }, 200);
  }, [writeRoute]);
  useEffect(() => {
    if (!fullScreen || plugin) return;
    const onPopState = () => {
      // Compared as the frame keeps places, so Back to an address that differs from where the app
      // is only by its query sends the frame nowhere.
      const target = framePlace(readCurrentPlace() ?? '/');
      if (target === framePlace(lastPlaceRef.current)) return;
      fromPopstateRef.current = target;
      lastPlaceRef.current = target;
      settlingRef.current = { page: target.split('#')[0], until: Date.now() + 2000 };
      setNavigateTo({ place: target, seq: ++navSeqRef.current });
    };
    window.addEventListener('popstate', onPopState);
    return () => window.removeEventListener('popstate', onPopState);
  }, [fullScreen, plugin, readCurrentPlace, framePlace]);
  const lostAt = useRef(0);
  const siteLost = () => {
    const now = Date.now();
    if (now - lostAt.current < 120_000) return;
    lostAt.current = now;
    askAgain();
  };
  const retryable = !!current?.error && !!current.retry;
  useEffect(() => {
    if (!retryable) return;
    const again = () => { setResult(null); setAttempt(value => value + 1); };
    window.addEventListener('online', again);
    return () => window.removeEventListener('online', again);
  }, [retryable]);
  // FormLogic's wallet over the app (an app that takes payments asks for it: HostedAppFrame's
  // `formlogicWallet`), answered when the person closes it. One at a time: a second ask while it is
  // open is answered when that one closes.
  const [walletOpen, setWalletOpen] = useState(false);
  const walletWaiting = useRef<Array<(closed: { closed: true; balanceCents: number }) => void>>([]);
  const onWallet = useCallback(() => new Promise<{ closed: true; balanceCents: number }>((resolve) => {
    walletWaiting.current.push(resolve);
    setWalletOpen(true);
  }), []);
  const closeWallet = useCallback((balanceCents: number) => {
    setWalletOpen(false);
    const waiting = walletWaiting.current;
    walletWaiting.current = [];
    for (const resolve of waiting) resolve({ closed: true, balanceCents });
  }, []);
  useEffect(() => {
    return () => {
      setWalletOpen(false);
      const waiting = walletWaiting.current;
      walletWaiting.current = [];
      for (const resolve of waiting) resolve({ closed: true, balanceCents: 0 });
    };
  }, [slug, userId, generation]);
  // What else this page does for the app when it asks (HostedAppFrame's `host`), each only where
  // its owner chose it (the admitted runtime GET's `listen` and `offers`) and never for a plugin's
  // page: listening for it, where this page opens the microphone, shows that it has and gives the
  // app only the words; and offering the person an app it made, in FormLogic's own sheet. The app's
  // frame is told nothing of either choice: it asks, and is answered.
  const listens = !plugin && !!project?.listen;
  const offers = !plugin && !!project?.offers;
  // A person's yes to listening is kept as their answer about files is: by the app, and for a
  // members' app by the member too.
  const scope = project?.storageScope;
  const listenAppId = !scope ? null : scope.access === 'members' ? `${scope.appId}:${scope.userId}` : scope.appId;
  const deviceEnabled = !plugin && !!project?.listenOnDevice;
  const dictation = useNativeDictation({ slug, appId: listenAppId, enabled: listens, deviceEnabled, visitor: !plugin && !!project?.formlogic?.visitors });
  const { say, stop: stopSpeaking, status: speechStatus, readAvatarSpeech, needsActivation, activate } = useNarratorSpeech();
  const offering = useAppOffer({ slug, appId: scope?.appId ?? '', hostName: name || 'This app', enabled: offers, who: `${userId ?? ''}/${generation}` });
  const { call: dictate, release: stopListening } = dictation;
  const { call: offerApp } = offering;
  const host = useMemo<NativeHost>(() => ({
    abilities: () => ({ dictate: listens && canRecord(), addApp: offers }),
    dictate,
    readAvatarSpeech,
    addApp: offerApp,
    narrator: async (action, input) => {
      switch (action) {
        case 'narratorCapabilities':
          return { studio: true, speech: !!(window.AudioContext || 'webkitAudioContext' in window), dictation: deviceEnabled && canRecord() && typeof Worker === 'function', dictationStatus: true, speechStatus: true };
        case 'narratorSpeak': return say(input.text, input.companion, input.settings);
        case 'narratorSpeechStatus': return speechStatus(input.id);
        case 'narratorSmallTalk': {
          const modulePath = '/narrator-speech/small-talk.js';
          const { findSmallTalk } = await import(/* @vite-ignore */ modulePath);
          return findSmallTalk(input);
        }
        case 'narratorQuiet': stopSpeaking(); return { speaking: false };
        case 'narratorListen': stopSpeaking(); return dictate({ op: 'start' }, true);
        case 'narratorListenStatus': return dictate({ op: 'status' }, true);
        case 'narratorFinish': {
          const result = await dictate({ op: 'stop' }, true);
          if ('reason' in result && result.reason === 'failed') throw new Error('Browser speech recognition failed.');
          return { text: 'text' in result ? result.text : '' };
        }
        default: throw new Error('Unknown Narrator action.');
      }
    },
    gone: () => { stopListening(); stopSpeaking(); },
  }), [listens, deviceEnabled, offers, dictate, offerApp, stopListening, say, speechStatus, readAvatarSpeech, stopSpeaking]);
  const verify = current?.pass?.verifyPath ? `${current.pass.verifyPath}&return=` : null;
  const linkClass = 'mt-4 inline-flex min-h-11 items-center text-primary-600 dark:text-primary-300';
  if (project && filesAppId && answer === null) {
    const appName = current?.name || 'This app';
    return <div className="flex h-full items-center justify-center p-6">
      <section role="dialog" aria-modal="false" aria-labelledby="native-files-title" className="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-6 shadow-sm dark:border-slate-700 dark:bg-slate-900">
        <h2 id="native-files-title" className="text-lg font-semibold text-slate-900 dark:text-white">{appName} would like to use files on this device</h2>
        <p className="mt-2 text-sm leading-6 text-slate-600 dark:text-slate-300">It can open the files you choose for it and save files you ask it to, such as a saved game. It cannot look at anything else on this device.</p>
        <div className="mt-5 flex flex-wrap gap-2">
          <button type="button" className="min-h-11 rounded-lg bg-primary-600 px-4 text-sm font-semibold text-primary-foreground hover:bg-primary-700" onClick={() => answerFiles('allow')}>Allow</button>
          <button type="button" className="min-h-11 rounded-lg border border-slate-300 px-4 text-sm font-medium text-slate-800 dark:border-slate-600 dark:text-slate-200" onClick={() => answerFiles('deny')}>Not now</button>
        </div>
        <p className="mt-4 text-xs leading-5 text-slate-500 dark:text-slate-400">Not now opens the app without them; you will be asked again on another visit.</p>
      </section>
    </div>;
  }
  const frame = project && !project.site ? <HostedAppFrame initialPlace={startAt} navigateTo={fullScreen && !plugin ? navigateTo : undefined} onPlace={fullScreen && !plugin ? followRoute : undefined} onProblem={onSiteProblem} onConsole={onConsole} slug={slug} client={project.client} version={project.version} native={native} engine={current?.engine} bare={fullScreen} domain={ownDomain} plugin={plugin} onWallet={native?.wallet ? onWallet : undefined} host={plugin ? undefined : host} update={update} onUpdate={live ? onUpdate : undefined} showExtensionLicenseNotice={showExtensionLicenseNotice} /> : null;
  // Only the signed-in owner in the full app can review calls. The app ID
  // comes from the runtime response, never from the manifest or the sandbox.
  const inbox = project && !project.site && !plugin && fullScreen && isOwner && !onDomain && project.storageScope?.appId &&
    (phoneInbox(project.client['manifest.json']) ?? 'appointments');
  // Keep connection review in the host. A guest frame never sees
  // the session, another app's records or the ability to choose its host identity.
  const connected = project && !project.site && !plugin && fullScreen && !onDomain && userId &&
    (isOwner || project.access === 'members') && workspaceCandidate(project.client['manifest.json'],project.storageScope?.appId) &&
    project.storageScope?.appId;
  // (`relative`: the sign that the page is listening sits over the top of the app.)
  return project ? <div className="relative h-full">{project.site
    // A JavaScript app: the server's own pages in a frame, admitted by everything above as any app
    // is. Who is using it is said only to an app its members open; anyone's app is told nobody, and
    // what it keeps in the browser is kept for the app alone, as `storageScope` has it.
    ? <SiteAppFrame slug={slug} appId={project.storageScope?.appId ?? slug} name={name ?? ''} version={project.version} site={project.site} backendOrigins={project.origins} userId={project.access === 'members' ? userId ?? null : null} allowCredentialedUploads={Boolean(userId && (project.access === 'members' || current?.isOwner))} look={look} onProblem={onSiteProblem} onConsole={onConsole} onLost={siteLost} initialRoute={startAt} navigateTo={fullScreen ? navigateTo : undefined} onRoute={fullScreen ? followRoute : undefined} className={fullScreen ? undefined : 'min-h-[420px] rounded-2xl border border-slate-200 dark:border-slate-700'} />
    : (inbox || connected) ? <div className="flex h-full flex-col">
      {connected && <div className="max-h-[65dvh] overflow-y-auto overscroll-contain">
        <Suspense fallback={null}><WorkspaceConnections key={userId+':'+connected} app={connected} linkedOnly /></Suspense>
      </div>}
      {inbox && <Suspense fallback={null}>
        {inbox === 'appointments'
          ? <AppointmentCalendar id={project.storageScope.appId} slug={slug} name={name || slug} manifest={project.client['manifest.json']} />
          : <PhoneRequests kind={inbox} key={project.storageScope.appId} id={project.storageScope.appId} slug={slug}
              name={name || (inbox === 'food-orders' ? 'Food Orders' : 'Dog Walking')} manifest={project.client['manifest.json']} />}
      </Suspense>}
      <div className="relative min-h-0 flex-1">{frame}</div>
    </div> : frame}
    {walletOpen && <WalletSheet slug={slug} appName={name || 'this app'} visitor={!!native?.visitor} onClose={closeWallet} />}
    {/* Listening: FormLogic's own question the first time, then its own sign for as long as the microphone is asked for or open. */}
    {dictation.view === 'question' && <ListenQuestion appName={name || 'this app'} onAnswer={dictation.answer} />}
    {needsActivation && <button type="button" onClick={activate} className="absolute inset-x-0 top-2 z-30 mx-auto min-h-11 w-fit rounded-full bg-slate-900 px-5 text-sm font-semibold text-white shadow-lg focus-visible:ring-2 focus-visible:ring-primary-500">Enable Narrator audio</button>}
    {(dictation.view === 'opening' || dictation.view === 'listening') && <ListeningBar appName={name || 'This app'} listening={dictation.view === 'listening'} onStop={dictation.halt} />}
    {offering.offer?.open && <AddAppSheet offer={offering.offer} hostName={name || 'This app'} onAdd={() => void offering.add()} onUpdate={() => void offering.update()} onClose={offering.close} />}</div> : !error ? <AppSplash look={look} label={name ? `Opening ${name}` : 'Opening the app'} /> : <div className="p-6">
    {/* On a card of its own: the page around it may wear the app's loading colours, dark or light. */}
    <div className="mx-auto max-w-md rounded-2xl bg-white/95 p-5 shadow-sm dark:bg-slate-900/95">
      <p role="alert" className="text-sm text-slate-800 dark:text-slate-200">{error}</p>
      {current?.pass
        // On an app's own domain the pass is met on FormLogic, never on the domain.
        ? (verify === null ? null : platform
          ? <a className={linkClass} href={`${platform}${verify}${encodeURIComponent(window.location.href)}`}>{current.pass.action}</a>
          : <Link className={linkClass} to={`${verify}${encodeURIComponent(window.location.pathname + window.location.search)}`}>{current.pass.action}</Link>)
        // Signing in is no cure for no answer, and on an app's own domain this page is where it
        // would lead: there, and for anything asking again may cure, the way on is to ask again.
        : <div className="flex flex-wrap items-center gap-x-5">
          <button type="button" className={linkClass} onClick={askAgain}>Try again</button>
          {plugin || onDomain || current?.retry ? null : <Link className={linkClass} to={signInTo ?? `/app/${encodeURIComponent(slug)}`}>Sign in or join this app</Link>}
        </div>}
    </div>
  </div>;
}
