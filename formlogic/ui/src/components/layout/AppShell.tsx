import { useCallback, useEffect, useRef, useState, Suspense } from 'react';
import { Outlet, useLocation } from 'react-router-dom';
import { pathClaimsBottomEdge } from '../../lib/bottomEdgeClaim';
import { Wrench, WifiOff } from 'lucide-react';
import { DesktopNavigation } from './DesktopNavigation';
import { AccountInDock } from './navigationDock';
import { AppNavigationProvider } from './AppNavigationContext';
import { MobileNav } from './MobileNav';
import { DemoBanner } from './DemoBanner';
import { DesktopConnectionPopover } from '../desktop/DesktopConnectionPopover';
import { InlineChatMount } from '../chat/inlineChat';
import { useChatDockOffset } from '../chat/useChatDockOffset';
import { useUIStore } from '../../stores/uiStore';
import { useAuthStore } from '../../stores/authStore';
import { useOnlineStatus } from '../../hooks/useOnlineStatus';
import { useBroadcastNotices } from '../../hooks/useBroadcastNotices';
import { usePageTopOnNavigation } from '../../hooks/usePageTopOnNavigation';
import { cn } from '../../lib/utils';
import { lazyWithRetry } from '../../lib/lazyWithRetry';
import { WorkspaceSearchAction } from './workspaceSearchAction';
import { appSectionAt } from './appSectionNavigation';

const WorkspaceSearch = lazyWithRetry(() => import('./WorkspaceSearch'));
// The chat and its engine were half of what this shell brought, and the page under it needs neither.
const SiteChatWidget = lazyWithRetry(() => import('../chat/SiteChatWidget').then(m => ({ default: m.SiteChatWidget })));

export function AppShell() {
  const { sidebarCollapsed, sidebarFloating, sidebarEdge, isMobile, setIsMobile } = useUIStore();
  // §11B O5: the docked chat narrows the workspace (see the main className below).
  // The EFFECTIVE state, not the stored preference: docking is refused on windows
  // too narrow to hold both, so this inset can never strand the workspace at 128px.
  const [inlineChatTarget, setInlineChatTarget] = useState<HTMLDivElement | null>(null);
  const chatDockedVisible = useChatDockOffset() && !inlineChatTarget;
  const isOnline = useOnlineStatus();
  const location = useLocation();
  const mainRef = useRef<HTMLElement>(null);
  const isAdmin = useAuthStore((s) => !!s.user?.isAdmin);
  const isDemo = useAuthStore((s) => !!s.user?.isDemo);
  const signedIn = useAuthStore((s) => !!s.user);
  const chatInNav = isMobile && signedIn && !inlineChatTarget && !pathClaimsBottomEdge(location.pathname);
  // Admin broadcast toasts + live maintenance detection (the poll's 503 path).
  const maintenance = useBroadcastNotices(true);
  const [searchLocation, setSearchLocation] = useState<string | null>(null);
  if (searchLocation !== null && searchLocation !== location.key) setSearchLocation(null);
  const canSearch = !appSectionAt(location.pathname) && !location.pathname.startsWith('/admin');
  const openSearch = useCallback(() => setSearchLocation(location.key), [location.key]);
  useEffect(() => {
    if (!canSearch) return;
    const handle = (event: KeyboardEvent) => {
      if (event.defaultPrevented || event.isComposing || event.shiftKey || event.altKey ||
        !(event.metaKey || event.ctrlKey) || event.key.toLowerCase() !== 'k') return;
      if (document.querySelector('[aria-modal="true"]') ||
        (event.target instanceof HTMLElement && event.target.closest('input,textarea,select,[contenteditable="true"],[role="textbox"]'))) return;
      event.preventDefault();
      openSearch();
    };
    window.addEventListener('keydown', handle);
    return () => window.removeEventListener('keydown', handle);
  }, [canSearch, openSearch]);

  useEffect(() => {
    const checkMobile = () => {
      setIsMobile(window.innerWidth < 768);
    };

    checkMobile();
    window.addEventListener('resize', checkMobile);
    return () => window.removeEventListener('resize', checkMobile);
  }, [setIsMobile]);

  // (Removed a resize effect that auto-collapsed the sidebar in the 768–1024px
  // band: it read a stale `sidebarCollapsed` closure and overwrote the user's
  // persisted preference on every resize. The sidebar now respects the user's
  // explicit choice at all desktop widths.)

  // A page the person goes to opens at its top: the "+" on a phone's bar opened Create app as far
  // down as the page it was pressed on (usePageTopOnNavigation has which moves are left where they are).
  usePageTopOnNavigation();

  // Move focus to the main region on navigation so keyboard / screen-reader
  // users land on the page content instead of re-traversing the chrome.
  useEffect(() => {
    mainRef.current?.focus({ preventScroll: true });
  }, [location.pathname]);

  // The site is closed for maintenance: non-admins get the admin's message
  // instead of an app whose every request would fail with 503 anyway. Admins
  // keep working normally (the server lets them through) and see a banner.
  if (maintenance.active && !isAdmin) {
    return (
      <div className="min-h-[100dvh] flex items-center justify-center px-6 bg-gray-50 dark:bg-slate-950">
        <div className="max-w-md text-center">
          <div className="mx-auto flex h-14 w-14 items-center justify-center rounded-2xl bg-amber-100 text-amber-600 dark:bg-amber-500/15 dark:text-amber-400">
            <Wrench className="h-7 w-7" />
          </div>
          <h1 className="mt-5 text-2xl font-bold text-gray-900 dark:text-white">Down for maintenance</h1>
          <p className="mt-3 text-sm leading-relaxed text-gray-600 dark:text-slate-300">{maintenance.message}</p>
          <button
            type="button"
            onClick={() => window.location.reload()}
            className="mt-6 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-primary-foreground hover:bg-primary-700"
          >
            Try again
          </button>
        </div>
      </div>
    );
  }

  return (
    // accent-*: a plain radio button, tick box or slider in the workspace takes the product's
    // accent in place of the browser's own blue.
    <AppNavigationProvider>
    <WorkspaceSearchAction.Provider value={canSearch ? openSearch : null}>
    <div className="fl-workspace min-h-screen bg-gray-50 accent-primary-600 dark:bg-slate-950 dark:accent-primary-500"
      data-dock={sidebarFloating ? 'floating' : sidebarEdge} data-rail-collapsed={sidebarCollapsed} data-chat-rail={chatDockedVisible}
      data-system-banner={!isOnline || (maintenance.active && isAdmin)}>
      {/* Skip to content (visible on keyboard focus) */}
      <a
        href="#main-content"
        className="sr-only focus:not-sr-only focus:fixed focus:top-3 focus:left-3 focus:z-[60] focus:px-4 focus:py-2 focus:rounded-lg focus:bg-primary-600 focus:text-primary-foreground focus:shadow-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus-visible:ring-offset-2"
      >
        Skip to content
      </a>

      {/* Maintenance banner for ADMINS (everyone else gets the full-screen panel above) */}
      {maintenance.active && isAdmin && (
        <div
          role="status"
          className="fixed top-0 inset-x-0 z-50 h-8 bg-amber-500 text-amber-950 text-center text-sm font-medium flex items-center justify-center gap-2"
        >
          <Wrench className="h-4 w-4" />
          Maintenance mode is ON — only administrators can use the site right now
        </div>
      )}

      {/* Offline Banner */}
      {!isOnline && (
        <div
          role="status"
          className="fixed top-0 inset-x-0 z-50 h-8 bg-amber-500 text-amber-950 text-center text-sm font-medium flex items-center justify-center gap-2"
        >
          <WifiOff className="h-4 w-4" />
          You're offline — changes will sync when you reconnect
        </div>
      )}

      {/* Desktop Sidebar */}
      {!isMobile && <DesktopNavigation />}

      {/* Main Content */}
      <main
        id="main-content"
        ref={mainRef}
        tabIndex={-1}
        className={cn(
          // overflow-x-clip is a safety net so the page can NEVER scroll horizontally
          // (wide widgets like tables use their own contained overflow-x-auto). clip,
          // not hidden, so it doesn't create a scroll container — the sticky header
          // and dropdowns keep working.
          'min-h-screen focus:outline-none overflow-x-clip',
          // Clear the fixed bottom nav plus the home-indicator inset. Routes that
          // claim the bottom edge (the studio) carry no floating furniture, so they
          // reserve the nav only — the extra 4rem was padding for controls that are
          // no longer there, and it left ~14rem of dead scroll under every section.
          isMobile && (pathClaimsBottomEdge(location.pathname)
            ? 'pb-[var(--fl-mobile-nav-h)]'
            : 'pb-[var(--fl-mobile-reserve)]'),
          (!isOnline || (maintenance.active && isAdmin)) && 'pt-8'
        )}
      >
        {/* Live-demo banner (only for the shared Demo account) */}
        <DemoBanner connection={isMobile && <DesktopConnectionPopover placement="banner" />} />

        {/* Content-area Suspense so lazy pages load WITHOUT blanking the sidebar/
            nav (the app-level boundary would unmount the whole shell). */}
        <Suspense
          fallback={
            <div className="flex items-center justify-center py-32" role="status" aria-label="Loading">
              <div className="animate-spin rounded-full h-8 w-8 border-b-2 border-primary-600" />
            </div>
          }
        >
          <AccountInDock.Provider value={!isMobile && !sidebarFloating && (sidebarEdge === 'top' || sidebarEdge === 'bottom')}>
            <InlineChatMount.Provider value={setInlineChatTarget}><Outlet /></InlineChatMount.Provider>
          </AccountInDock.Provider>
        </Suspense>
      </main>

      {/* Mobile Bottom Nav */}
      {isMobile && <MobileNav showChat={chatInNav} />}

      {/* Desktop has a sidebar trigger. The demo has room in its banner on phones. */}
      {isMobile && !isDemo && <DesktopConnectionPopover />}

      {/* Floating Site Chat (plan Phase 6): launcher bottom-right, draggable panel /
          mobile bottom sheet. Also fixed z-40, under the z-50 banners; renders nothing
          when signed out. */}
      <Suspense fallback={null}><SiteChatWidget inlineTarget={inlineChatTarget} launcherInNav={chatInNav} /></Suspense>
      {canSearch && searchLocation === location.key && (
        <Suspense fallback={null}>
          <WorkspaceSearch onClose={() => setSearchLocation(null)} />
        </Suspense>
      )}
    </div>
    </WorkspaceSearchAction.Provider>
    </AppNavigationProvider>
  );
}
