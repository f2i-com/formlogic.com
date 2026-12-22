import { useState, useEffect, useMemo, useRef } from 'react';
import { useNavigate, useParams, useLocation } from 'react-router-dom';
import { ArrowLeft, Box, ClipboardList, Home, Layers, RefreshCw, User, Menu, X, ChevronLeft, MoreHorizontal, WifiOff, Database, Eye, FileBarChart, Link2, PencilRuler, Rocket } from 'lucide-react';
import { DynamicIcon } from '../ui/DynamicIcon';
import { interleaveMenu, menuForms, menuLinks } from './appMenu';
import { ThemeToggle } from '../ui/ThemeToggle';
import { QueuedSubmissionsNotice } from './QueuedSubmissionsNotice';
import { useAppRuntimeStore } from '../../stores/appRuntimeStore';
import { toast } from '../../stores/toastStore';
import { ErrorBoundary } from '../ErrorBoundary';
import { useOnlineStatus } from '../../hooks/useOnlineStatus';
import { useFocusTrap } from '../../hooks/useFocusTrap';
import { cn } from '../../lib/utils';
import type { AppSettings } from '../../types/app';

interface AppRuntimeShellProps {
  children: React.ReactNode;
}

type NavKind = 'dashboard' | 'form' | 'records' | 'reports' | 'link';

interface NavItem {
  id: string;
  label: string;
  iconName: string | null;
  kind: NavKind;
  path: string;
  /** kind 'link' with an http(s) target: opened in a new tab, never routed. */
  external?: boolean;
}

export function AppRuntimeShell({ children }: AppRuntimeShellProps) {
  const { appSlug } = useParams();
  const navigate = useNavigate();
  const location = useLocation();
  const {
    config,
    activeFormId,
    setActiveForm,
    sidebarCollapsed,
    toggleSidebar,
    isOwner,
    hasLiveDemoSandbox,
    resetDemoSandbox,
    sandboxRevision,
  } = useAppRuntimeStore();
  const [mobileMenuOpen, setMobileMenuOpen] = useState(false);
  const [resettingSandbox, setResettingSandbox] = useState(false);
  // Where the runtime was ENTERED from (e.g. the studio's "Use app" passes its
  // step in router state). Remembered per-slug in sessionStorage because this
  // shell (and its stores) can be torn down by internal navigation — the entry
  // origin must outlive both. Internal paths only.
  useEffect(() => {
    const state = location.state as { returnTo?: string; returnToLabel?: string } | null;
    const returnTo = state?.returnTo;
    const valid = typeof returnTo === 'string' && returnTo.startsWith('/') && !returnTo.startsWith('//');
    if (valid && appSlug) {
      try {
        sessionStorage.setItem(
          `formlogic.appEntryFrom.${appSlug}`,
          JSON.stringify({ path: returnTo, label: state?.returnToLabel ?? 'Back' })
        );
      } catch { /* storage unavailable — the Back button just won't show */ }
    }
  }, [location.state, appSlug]);
  const entryBack = useMemo<{ path: string; label: string } | null>(() => {
    const state = location.state as { returnTo?: string; returnToLabel?: string } | null;
    const returnTo = state?.returnTo;
    if (typeof returnTo === 'string' && returnTo.startsWith('/') && !returnTo.startsWith('//')) {
      return { path: returnTo, label: state?.returnToLabel ?? 'Back' };
    }
    try {
      const raw = appSlug ? sessionStorage.getItem(`formlogic.appEntryFrom.${appSlug}`) : null;
      if (raw) {
        const parsed = JSON.parse(raw) as { path?: unknown; label?: unknown };
        if (typeof parsed.path === 'string' && parsed.path.startsWith('/') && !parsed.path.startsWith('//')) {
          return { path: parsed.path, label: typeof parsed.label === 'string' ? parsed.label : 'Back' };
        }
      }
    } catch { /* ignore unreadable storage */ }
    return null;
  }, [location.state, appSlug]);
  const isOnline = useOnlineStatus();
  const mainRef = useRef<HTMLElement>(null);

  // Move focus to the main region on navigation so keyboard / screen-reader users
  // land on the new content instead of staying on the nav.
  useEffect(() => { mainRef.current?.focus(); }, [location.pathname]);

  // Sync activeFormId from URL on location change (deep links, browser back/forward)
  useEffect(() => {
    if (!config) return;
    const formMatch = location.pathname.match(/\/form\/([^/]+)/);
    const urlFormId = formMatch ? formMatch[1] : null;
    // Only sync from URL to store; activeFormId not in deps to avoid extra renders
    if (urlFormId !== useAppRuntimeStore.getState().activeFormId) {
      setActiveForm(urlFormId);
    }
  }, [location.pathname, config, setActiveForm]);

  // Focus trap + Escape + focus restore for the mobile drawer. The drawer is
  // aria-modal, but previously only handled Escape — keyboard/SR users could Tab
  // out onto the page behind it. (Replaces the manual Escape-only handler.)
  const drawerRef = useRef<HTMLDivElement>(null);
  useFocusTrap(drawerRef, mobileMenuOpen, () => setMobileMenuOpen(false));

  // Prevent body scroll when drawer is open
  useEffect(() => {
    if (mobileMenuOpen) {
      document.body.style.overflow = 'hidden';
    } else {
      document.body.style.overflow = '';
    }
    return () => { document.body.style.overflow = ''; };
  }, [mobileMenuOpen]);

  if (!config) return null;

  // Chromeless mode: a self-contained app (e.g. a custom-home dashboard) can hide the sidebar/header/nav.
  // We still give it a single, unobtrusive way into the submitted records — otherwise a custom
  // dashboard is a dead end for browsing data. Hidden on the records screens themselves.
  const hideNav = (config.app?.settings as { hideNav?: boolean } | undefined)?.hideNav === true;
  const linkedSoftnSlug = config.app?.settings?.linkedSoftnAppSlug;
  const linkedSoftnId = config.app?.settings?.linkedSoftnAppId;
  const handleResetSandbox = async () => {
    if (resettingSandbox || !hasLiveDemoSandbox) return;
    setResettingSandbox(true);
    try {
      const ok = await resetDemoSandbox();
      if (ok) {
        toast.success('Sandbox reset', 'Sample data restored across both this Form App and the SoftN App.');
      } else {
        toast.error('Reset failed', 'Could not reset the demo sandbox. Please try again.');
      }
    } finally {
      setResettingSandbox(false);
    }
  };
  // A labelled region, not a second <header>: on a phone the app's own header follows it.
  const unifiedCompanionBar = linkedSoftnSlug ? (
    <section aria-label="Linked app" className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 bg-white px-3 py-2 shadow-xs dark:border-slate-800 dark:bg-slate-900 sm:px-4">
      <div className="flex min-w-0 items-center gap-2.5">
        {isOwner() && (
          <button
            type="button"
            onClick={() => navigate('/apps')}
            className="inline-flex h-9 cursor-pointer items-center gap-1.5 rounded-lg border border-slate-200 px-2.5 text-xs font-semibold text-slate-700 hover:bg-slate-50 dark:border-slate-700 dark:text-slate-200 dark:hover:bg-slate-800"
          >
            <ArrowLeft className="h-3.5 w-3.5" aria-hidden="true" />
            Apps
          </button>
        )}
        <span className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-700 dark:bg-primary-500/15 dark:text-primary-300">
          <ClipboardList className="h-4 w-4" aria-hidden="true" />
        </span>
        <div className="min-w-0">
          <div className="flex items-center gap-2">
            <p className="truncate text-sm font-semibold text-slate-900 dark:text-white">{config.app.name}</p>
            {hasLiveDemoSandbox && (
              <span className="hidden items-center gap-1 rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300 sm:inline-flex">
                <Database className="h-3 w-3" aria-hidden="true" />
                Live Shared SQLite
              </span>
            )}
          </div>
          <p className="truncate text-[11px] text-slate-500 dark:text-slate-400">
            {hasLiveDemoSandbox
              ? 'Live Demo · Changes sync instantly with the SoftN App'
              : 'Management · Forms, Records & Charts'}
          </p>
        </div>
      </div>

      <nav aria-label="App mode switcher" className="inline-flex items-center rounded-xl border border-slate-200 bg-slate-100/90 p-0.5 dark:border-slate-700 dark:bg-slate-800/80">
        <button
          type="button"
          onClick={() => navigate(`/app/${encodeURIComponent(linkedSoftnSlug)}`)}
          className="inline-flex h-8 cursor-pointer items-center gap-1.5 rounded-lg px-3 text-xs font-semibold text-slate-700 transition hover:bg-white hover:text-slate-950 dark:text-slate-200 dark:hover:bg-slate-700 dark:hover:text-white"
        >
          <Box className="h-3.5 w-3.5" aria-hidden="true" />
          SoftN App
        </button>
        <span
          aria-current="page"
          className="inline-flex h-8 items-center gap-1.5 rounded-lg bg-primary-600 px-3 text-xs font-semibold text-primary-foreground shadow-xs"
        >
          <ClipboardList className="h-3.5 w-3.5" aria-hidden="true" />
          Management (Forms &amp; Charts)
        </span>
      </nav>

      <div className="flex flex-wrap items-center gap-2">
        {hasLiveDemoSandbox && (
          <button
            type="button"
            onClick={() => void handleResetSandbox()}
            disabled={resettingSandbox}
            className="inline-flex h-9 cursor-pointer items-center gap-1.5 rounded-lg border border-slate-200 px-3 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-50 dark:border-slate-700 dark:text-slate-200 dark:hover:bg-slate-800"
          >
            <RefreshCw className={cn('h-3.5 w-3.5', resettingSandbox && 'animate-spin')} aria-hidden="true" />
            {resettingSandbox ? 'Resetting…' : 'Reset sandbox'}
          </button>
        )}
        {isOwner() && (
          <button
            type="button"
            onClick={() => navigate(linkedSoftnId ? `/apps/${encodeURIComponent(linkedSoftnId)}/web` : `/apps/${encodeURIComponent(config.app.id)}/studio`)}
            className="inline-flex h-9 cursor-pointer items-center gap-1.5 rounded-lg border border-slate-200 px-3 text-xs font-semibold text-slate-700 hover:bg-slate-50 dark:border-slate-700 dark:text-slate-200 dark:hover:bg-slate-800"
          >
            <Layers className="h-3.5 w-3.5" aria-hidden="true" />
            Inspect Workspace
          </button>
        )}
      </div>
    </section>
  ) : null;
  if (hideNav) {
    const path = location.pathname;
    const onRecordsView = path.includes('/records') || /\/form\/[^/]+\/responses/.test(path);
    const onReportsView = path.includes('/reports');
    const hasReports = (config.app?.reports?.length ?? 0) > 0 || isOwner();
    return (
      <div className="flex h-dvh flex-col bg-gray-50 dark:bg-slate-950">
        {unifiedCompanionBar}
        <main id="app-main-content" ref={mainRef} tabIndex={-1} className="min-h-0 flex-1 overflow-y-auto bg-gray-50 dark:bg-slate-950 outline-none">
        {/* No offline banner here, so the notice also names what waits while offline. */}
        <QueuedSubmissionsNotice offlineBannerShown={false} />
        <ErrorBoundary key={`${location.pathname}:${sandboxRevision}`}>
          <div className="contents">{children}</div>
        </ErrorBoundary>
        {/* Chromeless draft preview: same owner-only publish reminder as the full shell,
            as a floating pill cluster so it never rearranges the custom screen. */}
        {config.app.status === 'draft' && isOwner() && (
          <div className="fixed top-3 right-3 z-40 flex items-center gap-1.5">
            {entryBack && (
              <button
                onClick={() => navigate(entryBack.path)}
                className="inline-flex h-8 items-center gap-1.5 rounded-full border border-gray-200 dark:border-slate-700 bg-white/90 dark:bg-slate-900/90 px-3 text-xs font-semibold text-gray-700 dark:text-slate-200 shadow-md backdrop-blur hover:bg-white dark:hover:bg-slate-800 transition-colors cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
              >
                <ArrowLeft className="h-3.5 w-3.5" /> {entryBack.label}
              </button>
            )}
            <button
              onClick={() => navigate(`/apps/${config.app.id}/studio/publish`)}
              className="inline-flex h-8 items-center gap-1.5 rounded-full bg-primary-600 px-3 text-xs font-semibold text-primary-foreground shadow-md hover:bg-primary-700 transition-colors cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
            >
              <Eye className="h-3.5 w-3.5" /> Draft preview — publish
            </button>
          </div>
        )}
        {/* Chromeless apps still get unobtrusive access to SoftN App + Records + Reports: a single compact
            cluster that rests at 60% opacity so it never fights the dashboard for attention. */}
        {(!onRecordsView || !onReportsView || !!linkedSoftnSlug) && (
          <div
            className="group fixed bottom-4 right-4 z-40 flex items-center gap-1.5"
            style={{ paddingBottom: 'env(safe-area-inset-bottom)' }}
          >
            {linkedSoftnSlug && (
              <button
                onClick={() => navigate(`/app/${encodeURIComponent(linkedSoftnSlug)}`)}
                aria-label="Open companion SoftN app"
                className="inline-flex h-9 items-center gap-1.5 rounded-full px-3.5 text-xs font-semibold bg-white/90 dark:bg-slate-800/90 backdrop-blur-md text-primary-700 dark:text-primary-300 border border-primary-300/80 dark:border-primary-500/40 shadow-md shadow-black/10 opacity-85 group-hover:opacity-100 group-focus-within:opacity-100 hover:bg-white dark:hover:bg-slate-800 transition duration-200 cursor-pointer focus-visible:outline-none focus-visible:ring-2 app-ring-primary"
              >
                <Box className="h-3.5 w-3.5" />
                SoftN App
              </button>
            )}
            {hasReports && !onReportsView && (
              <button
                onClick={() => navigate(`/app/${appSlug}/reports`)}
                aria-label="View reports"
                className="inline-flex h-9 items-center gap-1.5 rounded-full px-3.5 text-xs font-medium bg-white/80 dark:bg-slate-800/80 backdrop-blur-md text-gray-700 dark:text-slate-200 border border-gray-200/80 dark:border-slate-700/80 shadow-md shadow-black/10 opacity-60 group-hover:opacity-100 group-focus-within:opacity-100 hover:bg-white dark:hover:bg-slate-800 transition duration-200 cursor-pointer focus-visible:outline-none focus-visible:ring-2 app-ring-primary"
              >
                <FileBarChart className="h-3.5 w-3.5" />
                Reports
              </button>
            )}
            {!onRecordsView && (
              <button
                onClick={() => navigate(`/app/${appSlug}/records`)}
                aria-label="View records"
                className="app-btn-primary inline-flex h-9 items-center gap-1.5 rounded-full px-3.5 text-xs font-medium backdrop-blur-md shadow-md shadow-black/10 opacity-60 group-hover:opacity-100 group-focus-within:opacity-100 transition duration-200 cursor-pointer focus-visible:outline-none focus-visible:ring-2 app-ring-primary"
              >
                <Database className="h-3.5 w-3.5" />
                Records
              </button>
            )}
          </div>
        )}
        </main>
      </div>
    );
  }

  const forms = config.forms || [];
  const basePath = `/app/${appSlug}`;

  const onRecords = location.pathname.includes('/records');
  const onReports = location.pathname.includes('/reports');
  // Reports are optional: the section shows if any exist, or to the owner (who can create them).
  const showReports = (config.app?.reports?.length ?? 0) > 0 || isOwner();

  const onAokie = location.pathname === `${basePath}/aokie`;
  const hasAokie = forms.some(form => form.packFormId === 'calls') && forms.some(form => form.packFormId === 'appointments');
  const aokieHome = config.app.settings?.aokieWorkspace === true && config.app.settings?.hostedDashboard !== true;
  const separateFrontDesk = hasAokie && !aokieHome;
  const aokieItem: NavItem = { id: 'aokie', label: 'Front desk', iconName: 'PhoneCall', kind: 'link', path: `${basePath}/aokie` };
  const dashboardItem: NavItem = { id: 'dashboard', label: aokieHome ? 'Front desk' : 'Dashboard', iconName: aokieHome ? 'PhoneCall' : null, kind: aokieHome ? 'link' : 'dashboard', path: basePath };
  // Menu entries: data-only (`hidden`) and unlisted (`menuHidden`) forms render
  // no entry; hidden forms are also excluded from custom-link nav targets.
  const formItems: NavItem[] = menuForms(forms).map((f) => ({
    id: f.formId,
    label: f.displayName,
    iconName: f.icon ?? null,
    kind: 'form',
    path: `${basePath}/form/${f.formId}`,
  }));
  // Owner-authored custom menu links (navConfig kind 'link'), interleaved into
  // the Forms group at their authored positions.
  const navigableIds = new Set(forms.filter((f) => f.hidden !== true).map((f) => f.formId));
  const linkItems = menuLinks(config.app.navConfig, navigableIds).map((l) => ({
    item: {
      id: `link:${l.key}`,
      label: l.label,
      iconName: l.icon,
      kind: 'link',
      path: l.externalUrl ?? `${basePath}/${l.appTarget}`,
      external: !!l.externalUrl,
    } as NavItem,
    position: l.position,
  }));
  const formsGroupItems: NavItem[] = interleaveMenu(formItems, linkItems).map((e) =>
    'item' in (e as { item?: NavItem }) ? (e as { item: NavItem }).item : (e as NavItem)
  );
  const recordsItem: NavItem = { id: 'records', label: 'Records', iconName: null, kind: 'records', path: `${basePath}/records` };
  const reportsItem: NavItem = { id: 'reports', label: 'Reports', iconName: null, kind: 'reports', path: `${basePath}/reports` };

  // Sidebar/drawer nav, grouped: Overview / Forms / Data.
  const navGroups: Array<{ label: string; items: NavItem[] }> = [
    { label: 'Overview', items: [dashboardItem, ...(separateFrontDesk ? [aokieItem] : [])] },
    ...(formsGroupItems.length > 0 ? [{ label: 'Forms', items: formsGroupItems }] : []),
    { label: 'Data', items: showReports ? [recordsItem, reportsItem] : [recordsItem] },
  ];

  const handleNav = (item: NavItem) => {
    if (item.external) {
      window.open(item.path, '_blank', 'noopener,noreferrer');
      setMobileMenuOpen(false);
      return;
    }
    setActiveForm(item.kind === 'form' ? item.id : null);
    navigate(item.path);
    setMobileMenuOpen(false);
  };

  const navIcon = (item: NavItem, className: string) => {
    if (item.kind === 'dashboard') return <Home className={className} />;
    if (item.kind === 'records') return <Database className={className} />;
    if (item.kind === 'reports') return <FileBarChart className={className} />;
    if (item.kind === 'link' && !item.iconName) return <Link2 className={className} />;
    return <DynamicIcon name={item.iconName} className={className} />;
  };

  const urlFormId = location.pathname.match(/\/form\/([^/]+)/)?.[1] ?? null;
  const currentFormId = urlFormId ?? activeFormId;

  const isActive = (id: string) => {
    if (location.pathname.includes('/profile')) return false;
    if (id === 'aokie') return onAokie;
    if (onAokie) return aokieHome && id === 'dashboard';
    if (id === 'reports') return onReports;
    if (id === 'records') return onRecords && !onReports;
    if (onRecords || onReports) return false; // on records/reports, no form/dashboard item is active
    return id === currentFormId || (id === 'dashboard' && !currentFormId);
  };

  // Mobile bottom bar: Dashboard / Records / Reports own the fixed slots — forms live
  // under "More" (they're also reachable from Dashboard and Records), so Records and
  // Reports never fall into the overflow just because an app has many forms.
  const bottomNavItems: NavItem[] = [dashboardItem, ...(separateFrontDesk ? [aokieItem] : []), recordsItem, ...(showReports ? [reportsItem] : [])];
  const hasMoreItems = formsGroupItems.length > 0;
  // Highlight "More" when the current section (a form) lives in the overflow menu.
  const activeInOverflow = hasMoreItems && formsGroupItems.some((i) => isActive(i.id));

  // Brand mark: logo image if the app has one, else its lucide icon, else its initial —
  // always on the app-accent tint tile so every app gets a mark without configuration.
  const appIconName = (config.app.settings as AppSettings & { icon?: string }).icon ?? null;
  const appInitial = (config.app.name || '').trim().charAt(0).toUpperCase() || '?';
  const brandMark = (size: 'md' | 'sm') => (
    <span
      aria-hidden="true"
      className={cn(
        'app-bg-primary-light app-text-primary inline-flex items-center justify-center overflow-hidden flex-shrink-0',
        size === 'md' ? 'h-9 w-9 rounded-xl' : 'h-8 w-8 rounded-lg'
      )}
    >
      {config.app.logoUrl ? (
        <img src={config.app.logoUrl} alt="" className="h-full w-full object-cover" />
      ) : (
        <DynamicIcon
          name={appIconName}
          className={size === 'md' ? 'h-[18px] w-[18px]' : 'h-4 w-4'}
          fallback={
            <span className={cn('font-semibold leading-none', size === 'md' ? 'text-sm' : 'text-xs')}>
              {appInitial}
            </span>
          }
        />
      )}
    </span>
  );

  return (
    <div className="h-dvh flex flex-col bg-gray-50 dark:bg-slate-950">
      {unifiedCompanionBar}
      <div className="min-h-0 flex-1 flex">
      <a
        href="#app-main-content"
        className="sr-only focus:not-sr-only focus:absolute focus:top-2 focus:left-2 focus:z-[60] focus:rounded-lg focus:bg-white dark:focus:bg-slate-900 focus:px-3 focus:py-2 focus:text-sm focus:font-medium focus:shadow-lg focus:ring-2 app-ring-primary"
      >
        Skip to content
      </a>
      {/* Desktop Sidebar */}
      <aside className={cn(
        'hidden md:flex flex-col border-r border-gray-200/80 dark:border-slate-800/80 bg-white dark:bg-slate-900/80 transition-all duration-300 flex-shrink-0',
        sidebarCollapsed ? 'w-16' : 'w-64'
      )}>
        <div className="h-14 flex items-center gap-2.5 px-3 border-b border-gray-100 dark:border-slate-800/80">
          {!sidebarCollapsed && (
            <>
              {brandMark('md')}
              <h2 className="font-semibold truncate min-w-0 text-gray-900 dark:text-slate-100 text-[15px] tracking-tight">{config.app.name}</h2>
            </>
          )}
          <button
            onClick={toggleSidebar}
            aria-label={sidebarCollapsed ? 'Expand sidebar' : 'Collapse sidebar'}
            className="ml-auto p-1.5 rounded-lg hover:bg-gray-100 dark:hover:bg-slate-800 text-gray-400 dark:text-slate-500 transition-colors duration-150 cursor-pointer focus-visible:outline-none focus-visible:ring-2 app-ring-primary"
          >
            <ChevronLeft className={cn('h-4 w-4 motion-safe:transition-transform motion-safe:duration-200', sidebarCollapsed && 'rotate-180')} />
          </button>
        </div>
        <nav className="scrollbar-thin flex-1 p-2 overflow-y-auto">
          {navGroups.map((group, gi) => (
            <div
              key={group.label}
              role="group"
              aria-label={group.label}
              className={cn(gi > 0 && (sidebarCollapsed ? 'mt-2 pt-2 border-t border-gray-100 dark:border-slate-800/80' : 'mt-4'))}
            >
              {!sidebarCollapsed && (
                <p className="px-3 pb-1 text-[11px] font-semibold uppercase tracking-wider text-gray-500 dark:text-slate-400 select-none">
                  {group.label}
                </p>
              )}
              <div className="space-y-0.5">
                {group.items.map((item) => (
                  <button
                    key={item.id}
                    onClick={() => handleNav(item)}
                    aria-current={isActive(item.id) ? 'page' : undefined}
                    className={cn(
                      'relative flex items-center gap-3 w-full px-3 py-2 rounded-lg text-sm transition-colors duration-150 text-left cursor-pointer',
                      'focus-visible:outline-none focus-visible:ring-2 app-ring-primary',
                      isActive(item.id)
                        ? 'app-bg-primary-light app-text-primary font-medium shadow-sm'
                        : 'text-gray-600 dark:text-slate-400 hover:bg-gray-50 dark:hover:bg-slate-800/80 hover:text-gray-900 dark:hover:text-slate-200',
                      sidebarCollapsed && 'justify-center px-0'
                    )}
                    title={sidebarCollapsed ? item.label : undefined}
                  >
                    {/* Accent bar doubles the active cue so it doesn't rely on the tint alone. */}
                    {isActive(item.id) && (
                      <span aria-hidden="true" className="app-bg-primary absolute left-0 top-1/2 -translate-y-1/2 h-4 w-0.5 rounded-full" />
                    )}
                    {navIcon(item, 'h-4 w-4 flex-shrink-0')}
                    {!sidebarCollapsed && <span className="truncate">{item.label}</span>}
                  </button>
                ))}
              </div>
            </div>
          ))}
        </nav>
        <div className="p-2 border-t border-gray-100 dark:border-slate-800/80">
          {linkedSoftnSlug && (
            <button
              onClick={() => navigate(`/app/${encodeURIComponent(linkedSoftnSlug)}`)}
              className={cn(
                'flex items-center gap-3 w-full px-3 py-2 mb-1 rounded-lg text-sm font-medium text-primary-700 dark:text-primary-300 bg-primary-50/70 dark:bg-primary-500/10 hover:bg-primary-100 dark:hover:bg-primary-500/20 transition-colors duration-150 cursor-pointer',
                'focus-visible:outline-none focus-visible:ring-2 app-ring-primary',
                sidebarCollapsed && 'justify-center px-0'
              )}
              title={sidebarCollapsed ? 'Open SoftN App' : undefined}
            >
              <Box className="h-4 w-4 shrink-0" />
              {!sidebarCollapsed && <span className="truncate">Open SoftN App</span>}
            </button>
          )}
          {/* Owner bridge back to the App Studio (Use app ↔ Edit app). */}
          {isOwner() && (
            <button
              onClick={() => navigate(`/apps/${config.app.id}/studio`)}
              className={cn(
                'flex items-center gap-3 w-full px-3 py-2 mb-1 rounded-lg text-sm text-gray-600 dark:text-slate-400 hover:bg-gray-50 dark:hover:bg-slate-800/80 hover:text-gray-900 dark:hover:text-slate-200 transition-colors duration-150 cursor-pointer',
                'focus-visible:outline-none focus-visible:ring-2 app-ring-primary',
                sidebarCollapsed && 'justify-center px-0'
              )}
              title={sidebarCollapsed ? 'Edit app' : undefined}
            >
              <PencilRuler className="h-4 w-4" />
              {!sidebarCollapsed && <span>Edit app</span>}
            </button>
          )}
          <div className={cn('flex gap-1', sidebarCollapsed ? 'flex-col items-center' : 'items-center')}>
            <button
              onClick={() => navigate(`${basePath}/profile`)}
              className={cn(
                'flex items-center gap-3 px-3 py-2 rounded-lg text-sm text-gray-600 dark:text-slate-400 hover:bg-gray-50 dark:hover:bg-slate-800/80 transition-colors duration-150 cursor-pointer',
                'focus-visible:outline-none focus-visible:ring-2 app-ring-primary',
                sidebarCollapsed ? 'justify-center px-0' : 'flex-1'
              )}
              title={sidebarCollapsed ? 'Profile' : undefined}
            >
              <User className="h-4 w-4" />
              {!sidebarCollapsed && <span>Profile</span>}
            </button>
            <ThemeToggle />
          </div>
        </div>
      </aside>

      {/* Main content — min-w-0 so a wide data table / long string can't widen the flex row and scroll
          the whole page; min-h-0 so <main> scrolls internally (keeps the sidebar footer on-screen). */}
      <div className="flex-1 flex flex-col min-h-0 min-w-0">
        {/* Mobile header */}
        <header className="md:hidden h-14 flex items-center px-4 border-b border-gray-200/80 dark:border-slate-800/80 bg-white dark:bg-slate-900/80 sticky top-0 z-30 backdrop-blur-xl">
          <button
            onClick={() => setMobileMenuOpen(true)}
            aria-label="Open navigation menu"
            className="min-h-11 min-w-11 inline-flex items-center justify-center -ml-1.5 rounded-lg hover:bg-gray-100 dark:hover:bg-slate-800 text-gray-600 dark:text-slate-400 transition-colors duration-150 cursor-pointer"
          >
            <Menu className="h-5 w-5" />
          </button>
          <div className="ml-2 flex items-center gap-2.5 min-w-0">
            {brandMark('sm')}
            <h2 className="font-semibold truncate min-w-0 text-gray-900 dark:text-slate-100 text-[15px] tracking-tight">{config.app.name}</h2>
          </div>
          <div className="ml-auto -mr-1.5 flex items-center flex-shrink-0">
            <ThemeToggle />
            <button
              onClick={() => navigate(`${basePath}/profile`)}
              aria-label="Profile"
              className="min-h-11 min-w-11 inline-flex items-center justify-center rounded-lg hover:bg-gray-100 dark:hover:bg-slate-800 text-gray-400 dark:text-slate-500 transition-colors duration-150 cursor-pointer"
            >
              <User className="h-5 w-5" />
            </button>
          </div>
        </header>

        {/* Offline banner */}
        {!isOnline && (
          <div role="status" className="bg-amber-50 dark:bg-amber-900/20 border-b border-amber-200/80 dark:border-amber-800/50 px-4 py-2 flex items-center gap-2">
            <WifiOff className="h-4 w-4 text-amber-600 dark:text-amber-400 flex-shrink-0" />
            <p className="text-sm text-amber-700 dark:text-amber-300">
              You're offline. You can keep filling out the form — submissions are queued and sent automatically when you reconnect.
            </p>
          </div>
        )}

        {/* Submissions waiting on this device or not sent, with the queue panel behind "Review". */}
        <QueuedSubmissionsNotice offlineBannerShown={!isOnline} />

        {/* Draft preview banner — the server only serves a draft runtime to its
            owner, so this doubles as the "publish before sharing" reminder. */}
        {config.app.status === 'draft' && isOwner() && (
          <div role="status" className="bg-primary-50 dark:bg-primary-500/10 border-b border-primary-200/70 dark:border-primary-500/20 px-4 py-2 flex flex-wrap items-center gap-x-3 gap-y-1.5">
            {entryBack && (
              <button
                onClick={() => navigate(entryBack.path)}
                className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-primary-200 dark:border-primary-500/25 bg-white/70 dark:bg-white/[0.04] px-2.5 text-xs font-semibold text-primary-700 dark:text-primary-300 hover:bg-white dark:hover:bg-white/[0.08] transition-colors cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
              >
                <ArrowLeft className="h-3.5 w-3.5" /> {entryBack.label}
              </button>
            )}
            <span className="inline-flex items-center gap-1.5 text-xs font-bold uppercase tracking-wider text-primary-700 dark:text-primary-300">
              <Eye className="h-3.5 w-3.5" /> Draft preview
            </span>
            <p className="text-xs sm:text-sm text-primary-800 dark:text-primary-200 min-w-0 flex-1">
              <span className="sm:hidden">Only you can see this app until you publish.</span>
              <span className="hidden sm:inline">Only you can see this app right now. Publish it when you're ready to share.</span>
            </p>
            <button
              onClick={() => navigate(`/apps/${config.app.id}/studio/publish`)}
              className="inline-flex h-8 items-center gap-1.5 rounded-lg bg-primary-600 px-3 text-xs font-semibold text-primary-foreground hover:bg-primary-700 transition-colors cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
            >
              <Rocket className="h-3.5 w-3.5" /> Publish
            </button>
          </div>
        )}

        {/* Page content */}
        <main id="app-main-content" ref={mainRef} tabIndex={-1} className="flex-1 p-4 md:p-6 overflow-y-auto overflow-x-clip bg-gray-50 dark:bg-slate-950 outline-none">
          <ErrorBoundary key={`${location.pathname}:${sandboxRevision}`}>
            <div className="contents">{children}</div>
          </ErrorBoundary>
        </main>

        {/* Mobile bottom nav */}
        <nav className="md:hidden flex border-t border-gray-200/80 dark:border-slate-800/80 bg-white dark:bg-slate-900/80 pb-safe backdrop-blur-xl">
          {bottomNavItems.map((item) => (
            <button
              key={item.id}
              onClick={() => handleNav(item)}
              aria-current={isActive(item.id) ? 'page' : undefined}
              className={cn(
                'flex-1 flex flex-col items-center py-3 text-[11px] transition-colors duration-150 cursor-pointer',
                isActive(item.id)
                  ? 'app-text-primary font-semibold'
                  : 'text-gray-500 dark:text-slate-400'
              )}
            >
              {navIcon(item, cn('h-5 w-5 mb-0.5 motion-safe:transition-transform motion-safe:duration-200', isActive(item.id) && 'scale-110'))}
              <span className="truncate max-w-[64px]">{item.label}</span>
            </button>
          ))}
          {hasMoreItems && (
            <button
              onClick={() => setMobileMenuOpen(true)}
              aria-current={activeInOverflow ? 'page' : undefined}
              className={cn(
                'flex-1 flex flex-col items-center py-3 text-[11px] transition-colors duration-150 cursor-pointer',
                activeInOverflow ? 'app-text-primary font-semibold' : 'text-gray-500 dark:text-slate-400'
              )}
            >
              <MoreHorizontal className="h-5 w-5 mb-0.5" />
              <span>More</span>
            </button>
          )}
        </nav>
      </div>

      {/* Mobile drawer */}
      {mobileMenuOpen && (
        <div className="fixed inset-0 z-50 md:hidden" role="dialog" aria-modal="true" aria-label="Navigation menu">
          <div className="absolute inset-0 bg-black/40 backdrop-blur-sm" onClick={() => setMobileMenuOpen(false)} aria-hidden="true" />
          <div ref={drawerRef} tabIndex={-1} className="absolute left-0 top-0 bottom-0 w-64 sm:w-72 bg-white dark:bg-slate-900 shadow-2xl shadow-black/20 flex flex-col">
            <div className="h-14 flex items-center gap-2.5 px-3 border-b border-gray-100 dark:border-slate-800/80 flex-shrink-0">
              {brandMark('sm')}
              <h2 className="font-semibold truncate min-w-0 text-gray-900 dark:text-slate-100 text-[15px] tracking-tight">{config.app.name}</h2>
              <button
                onClick={() => setMobileMenuOpen(false)}
                aria-label="Close navigation menu"
                className="ml-auto p-1.5 rounded-lg hover:bg-gray-100 dark:hover:bg-slate-800 text-gray-400 dark:text-slate-500 transition-colors duration-150 cursor-pointer flex-shrink-0"
              >
                <X className="h-5 w-5" />
              </button>
            </div>
            <nav className="scrollbar-thin flex-1 p-2 overflow-y-auto">
              {navGroups.map((group, gi) => (
                <div key={group.label} role="group" aria-label={group.label} className={cn(gi > 0 && 'mt-4')}>
                  <p className="px-3 pb-1 text-[11px] font-semibold uppercase tracking-wider text-gray-500 dark:text-slate-400 select-none">
                    {group.label}
                  </p>
                  <div className="space-y-0.5">
                    {group.items.map((item) => (
                      <button
                        key={item.id}
                        onClick={() => handleNav(item)}
                        aria-current={isActive(item.id) ? 'page' : undefined}
                        className={cn(
                          'relative flex items-center gap-3 w-full px-3 py-2.5 rounded-lg text-sm transition-colors duration-150 text-left cursor-pointer',
                          'focus-visible:outline-none focus-visible:ring-2 app-ring-primary',
                          isActive(item.id)
                            ? 'app-bg-primary-light app-text-primary font-medium shadow-sm'
                            : 'text-gray-600 dark:text-slate-400 hover:bg-gray-50 dark:hover:bg-slate-800/80 hover:text-gray-900 dark:hover:text-slate-200'
                        )}
                      >
                        {isActive(item.id) && (
                          <span aria-hidden="true" className="app-bg-primary absolute left-0 top-1/2 -translate-y-1/2 h-4 w-0.5 rounded-full" />
                        )}
                        {navIcon(item, 'h-4 w-4 flex-shrink-0')}
                        <span className="truncate">{item.label}</span>
                      </button>
                    ))}
                  </div>
                </div>
              ))}
            </nav>
            <div className="p-2 border-t border-gray-100 dark:border-slate-800/80">
              {linkedSoftnSlug && (
                <button
                  onClick={() => { navigate(`/app/${encodeURIComponent(linkedSoftnSlug)}`); setMobileMenuOpen(false); }}
                  className="flex items-center gap-3 w-full px-3 py-2.5 mb-1 rounded-lg text-sm font-medium text-primary-700 dark:text-primary-300 bg-primary-50/70 dark:bg-primary-500/10 hover:bg-primary-100 dark:hover:bg-primary-500/20 transition-colors duration-150 cursor-pointer focus-visible:outline-none focus-visible:ring-2 app-ring-primary"
                >
                  <Box className="h-4 w-4" />
                  <span>Open SoftN App</span>
                </button>
              )}
              {isOwner() && (
                <button
                  onClick={() => { navigate(`/apps/${config.app.id}/studio`); setMobileMenuOpen(false); }}
                  className="flex items-center gap-3 w-full px-3 py-2.5 rounded-lg text-sm text-gray-600 dark:text-slate-400 hover:bg-gray-50 dark:hover:bg-slate-800/80 transition-colors duration-150 cursor-pointer focus-visible:outline-none focus-visible:ring-2 app-ring-primary"
                >
                  <PencilRuler className="h-4 w-4" />
                  <span>Edit app</span>
                </button>
              )}
              <button
                onClick={() => { navigate(`${basePath}/profile`); setMobileMenuOpen(false); }}
                className="flex items-center gap-3 w-full px-3 py-2.5 rounded-lg text-sm text-gray-600 dark:text-slate-400 hover:bg-gray-50 dark:hover:bg-slate-800/80 transition-colors duration-150 cursor-pointer focus-visible:outline-none focus-visible:ring-2 app-ring-primary"
              >
                <User className="h-4 w-4" />
                <span>Profile</span>
              </button>
            </div>
          </div>
        </div>
      )}
      </div>
    </div>
  );
}
