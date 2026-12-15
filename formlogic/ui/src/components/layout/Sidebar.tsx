import { useEffect, useMemo, useState } from 'react';
import { NavLink, matchPath, useLocation, useNavigate } from 'react-router-dom';
import {
  LayoutDashboard,
  FileText,
  Plus,
  Workflow,
  ChevronLeft,
  ChevronRight,
  ChevronDown,
  Blocks,
  Boxes,
  Cloud,
  HardDrive,
  Search,
  X,
  Settings,
  ShieldCheck,
  Store,
  Star,
} from 'lucide-react';
import { cn } from '../../lib/utils';
import { useUIStore } from '../../stores/uiStore';
import { useFormStore } from '../../stores/formStore';
import { useAuthStore } from '../../stores/authStore';
import { useAppStore } from '../../stores/appStore';
import { Button } from '../ui/Button';
import { Logo } from '../ui/Logo';
import { AppTile } from '../apps/AppTile';
import { DesktopConnectionPopover } from '../desktop/DesktopConnectionPopover';
import { workspaceTools } from './workspaceTools';
import { useStarredApps, starredFirst } from '../../hooks/useStarredApps';
import { useWorkspaceSearch } from './workspaceSearchAction';
import { ScopedAppSidebar } from './ScopedAppSidebar';
import { useScopedAppNavigation } from './useAppSectionSidebar';
import { appClickPath } from '../../lib/appNavigation';
import { listedStatus } from '../../lib/appStatus';
import type { AppListItem } from '../../types/app';

const TOOLS_OPEN_KEY = 'formlogic.sidebar.toolsOpen';
const APPS_OPEN_KEY = 'formlogic.sidebar.appsOpen';
/** How many apps the navigation lists before "Show N more": the rest are a press, or a search, away. */
const SIDEBAR_APPS = 6;

/**
 * App-first sidebar (App Studio redesign): the user's apps — published and draft —
 * are the primary navigation; forms/flows/diagrams remain reachable under
 * "Advanced tools" as the shared building blocks behind apps.
 */
export function Sidebar({ floating = false, placementControl }: { floating?: boolean; placementControl?: React.ReactNode }) {
  const sidebarCollapsed = useUIStore(state => state.sidebarCollapsed && !floating);
  const toggleSidebar = useUIStore(state => state.toggleSidebar);
  const storageMode = useFormStore(state => state.storageMode);
  const openSearch = useWorkspaceSearch();
  const isDemo = useAuthStore((s) => !!s.user?.isDemo);
  const userId = useAuthStore(s => s.user?.id);
  const isAdmin = useAuthStore((s) => !!s.user?.isAdmin);
  const apps = useAppStore((s) => s.apps);
  const fetchApps = useAppStore((s) => s.fetchApps);
  const navigate = useNavigate();
  const location = useLocation();
  const [query, setQuery] = useState('');
  const [appsOpen, setAppsOpen] = useState<boolean>(() => {
    try {
      const stored = localStorage.getItem(APPS_OPEN_KEY);
      if (stored !== null) return stored === '1';
    } catch { /* private browsing */ }
    return true;
  });
  // Keep the filter inside its own collapsible list. A hidden query must not
  // prevent the section from closing.
  const appsExpanded = appsOpen;
  const toggleApps = () => {
    const next = !appsOpen;
    setAppsOpen(next);
    try { localStorage.setItem(APPS_OPEN_KEY, next ? '1' : '0'); } catch { /* ignore */ }
  };

  // Advanced tools start expanded when you're ON one of them (deep links stay
  // oriented); the explicit toggle persists across sessions.
  const onToolRoute = ['/import', '/diagrams', '/trash'].some(
    (p) => location.pathname === p || location.pathname.startsWith(p + '/')
  );
  const [toolsOpen, setToolsOpen] = useState<boolean>(() => {
    try {
      const stored = localStorage.getItem(TOOLS_OPEN_KEY);
      if (stored !== null) return stored === '1';
    } catch { /* private browsing */ }
    // No stored preference yet: open the section if the user arrived on one of its
    // routes, so it is not collapsed over the page they are looking at.
    return onToolRoute;
  });
  // The stored flag is the single source of truth. Deriving `toolsExpanded` from
  // `|| onToolRoute` made the control DEAD while on a tools route: the toggle wrote
  // '0' but the section stayed open, so nothing happened until you navigated away.
  const toolsExpanded = toolsOpen;
  const toggleTools = () => {
    const next = !toolsOpen;
    setToolsOpen(next);
    try { localStorage.setItem(TOOLS_OPEN_KEY, next ? '1' : '0'); } catch { /* ignore */ }
  };

  // Refresh the apps list once per mount so new/renamed apps appear without a reload.
  useEffect(() => { void fetchApps(); }, [fetchApps]);

  // The app whose workspace/studio the user is currently inside (if any).
  const activeAppId =
    matchPath('/apps/:appId/*', location.pathname)?.params.appId ?? null;
  const scoped = useScopedAppNavigation(location.pathname);

  const { starred } = useStarredApps(userId);
  const visibleApps = useMemo(() => {
    const trimmed = query.trim().toLowerCase();
    const list = trimmed
      ? apps.filter((a) => a.name.toLowerCase().includes(trimmed) || a.slug.toLowerCase().includes(trimmed))
      : apps;
    // Archived apps live in Settings/recycle surfaces, not the primary nav.
    return starredFirst(list.filter((a) => a.status !== 'archived'), starred);
  }, [apps, query, starred]);
  // Keep the open app in the short list unless searching.
  const [allAppsShown, setAllAppsShown] = useState(false);
  const listedApps = useMemo(() => {
    if (allAppsShown || query.trim() || visibleApps.length <= SIDEBAR_APPS + 1) return visibleApps;
    const first = visibleApps.slice(0, SIDEBAR_APPS);
    const open = visibleApps.find((a) => a.id === activeAppId);
    return open && !first.includes(open) ? [...first.slice(0, SIDEBAR_APPS - 1), open] : first;
  }, [visibleApps, allAppsShown, query, activeAppId]);
  const moreApps = visibleApps.length - listedApps.length;

  const openApp = (app: AppListItem) => {
    // Owners land in the App Studio; members go straight to the live app.
    navigate(appClickPath(app, userId));
  };

  // The demo account's Dashboard lives at /dashboard ("/" is the marketing landing for it).
  const homePath = isDemo ? '/dashboard' : '/';

  // One name per concept, and a plain-language hint for each. The App Studio step and
  // the chat both call /flows "automations"; only the nav used to say "Flows", so an
  // owner following either had no way to tell they were the same thing. "Flow" survives
  // inside the editor, where it names the thing being edited.
  // The sidebar already links to Marketplace in its primary navigation.
  const toolLinks = workspaceTools(isDemo).filter(item => item.path !== '/packs');

  return (
    <aside
      className="flex h-full min-h-0 w-full flex-col bg-slate-50 dark:bg-slate-900"
    >
      {/* Logo */}
      <div className={cn('flex shrink-0 items-center justify-center border-b border-gray-200 px-4 dark:border-white/10', floating ? 'h-12' : 'h-10 pb-3')}>
        <NavLink to={homePath} aria-label="FormLogic home" className="focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 rounded-lg">
          <Logo size="md" showText={!sidebarCollapsed} />
        </NavLink>
      </div>

      {scoped ? <ScopedAppSidebar navigation={scoped.navigation} section={scoped.section} collapsed={sidebarCollapsed} /> : <>
      {/* Create app + search */}
      <div className={cn('p-3 pb-2 space-y-2', sidebarCollapsed && 'space-y-1')}>
        <div data-bot-showcase="create-app">
          <Button
            onClick={() => navigate('/apps/new')}
            className={cn('w-full', sidebarCollapsed && 'px-0')}
            leftIcon={<Plus className="h-4 w-4" />}
            aria-label={sidebarCollapsed ? 'Create app' : undefined}
          >
            {!sidebarCollapsed && 'Create app'}
          </Button>
        </div>
        {openSearch && (
          <button type="button" onClick={openSearch} aria-label={sidebarCollapsed ? 'Search workspace' : undefined} aria-keyshortcuts="Control+k Meta+k"
            title="Search workspace (Ctrl or ⌘ + K)"
            className={cn('flex h-10 w-full cursor-pointer items-center gap-2 rounded-lg border border-gray-200 bg-white px-3 text-sm text-slate-600 hover:border-primary-400 focus-visible:outline-2 focus-visible:outline-primary-500 dark:border-white/10 dark:bg-white/5 dark:text-slate-300 dark:hover:border-primary-400', sidebarCollapsed && 'justify-center px-0')}>
            <Search className="size-4 shrink-0" aria-hidden="true" />
            {!sidebarCollapsed && <>
              Search workspace
              <kbd className="ml-auto rounded border border-slate-200 px-1.5 py-0.5 font-sans text-[11px] text-slate-500 dark:border-slate-600 dark:text-slate-400">
                {/Mac/.test(navigator.platform) ? '⌘ K' : 'Ctrl K'}
              </kbd>
            </>}
          </button>
        )}
      </div>

      {/* Navigation */}
      <nav data-bot-showcase="sidebar-nav" className="scrollbar-thin flex-1 overflow-y-auto px-3 py-1 space-y-1" aria-label="Workspace">
        <SidebarNavLink
          to={homePath}
          end
          icon={LayoutDashboard}
          label="Home"
          collapsed={sidebarCollapsed}
        />

        <SidebarNavLink to="/apps" icon={Boxes} label="Apps" collapsed={sidebarCollapsed} />
        <SidebarNavLink to="/forms" icon={FileText} label="Forms" collapsed={sidebarCollapsed} />
        <SidebarNavLink to="/flows" icon={Workflow} label="Automations" collapsed={sidebarCollapsed} />
        <SidebarNavLink to="/packs?tab=browse" icon={Store} label="Marketplace" collapsed={sidebarCollapsed} />

        {/* Advanced tools: the shared building blocks behind apps */}
        {sidebarCollapsed ? (
          toolLinks.map((item) => (
            <SidebarNavLink key={item.path} to={item.path} icon={item.icon} label={item.label} collapsed />
          ))
        ) : (
          <>
            <button
              type="button"
              onClick={toggleTools}
              aria-expanded={toolsExpanded}
              className="flex w-full cursor-pointer items-center gap-3 rounded-lg px-3 py-2.5 text-sm text-gray-600 dark:text-slate-400 hover:bg-gray-100 dark:hover:bg-slate-800 hover:text-gray-900 dark:hover:text-slate-100 transition-all duration-200"
            >
              <div className="shrink-0">
                <Blocks className="h-5 w-5" aria-hidden="true" />
              </div>
              <span className="flex-1 text-left text-sm font-medium">More tools</span>
              <ChevronDown className={cn('h-4 w-4 transition-transform', toolsExpanded && 'rotate-180')} />
            </button>
            {toolsExpanded && (
              <div className="ml-5 space-y-0.5 border-l border-gray-200 pl-2 dark:border-white/10">
                {toolLinks.map((item) => (
                  <NavLink
                    key={item.path}
                    to={item.path}
                    title={item.hint}
                    className={({ isActive }) =>
                      cn(
                        'flex items-start gap-2.5 rounded-lg px-2.5 py-2 text-sm transition-colors',
                        isActive
                          ? 'bg-primary-50 dark:bg-primary-500/10 text-primary-600 dark:text-primary-400 font-medium'
                          : 'text-gray-600 dark:text-slate-400 hover:bg-gray-100 dark:hover:bg-slate-800 hover:text-gray-900 dark:hover:text-slate-100'
                      )
                    }
                  >
                    <item.icon className="mt-0.5 h-4 w-4 flex-none" />
                    <span className="min-w-0">
                      <span className="block truncate">{item.label}</span>
                      <span className="mt-0.5 block text-[11px] leading-snug text-gray-500 dark:text-slate-400">
                        {item.hint}
                      </span>
                    </span>
                  </NavLink>
                ))}
              </div>
            )}
          </>
        )}

        {isAdmin && (
          <SidebarNavLink to="/admin" icon={ShieldCheck} label="Admin" collapsed={sidebarCollapsed} />
        )}
        <div className="my-2 h-px bg-gray-200 dark:bg-white/10" />
        {/* Your apps — published and draft */}
        {!sidebarCollapsed && (
          <div className="flex items-center gap-1 px-1">
            <button
              type="button"
              onClick={toggleApps}
              aria-expanded={appsExpanded}
              className="flex min-h-9 min-w-0 flex-1 cursor-pointer items-center gap-2 rounded-lg px-2 text-sm font-semibold text-gray-700 transition hover:bg-gray-100 hover:text-gray-950 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 dark:text-slate-200 dark:hover:bg-slate-800 dark:hover:text-white"
            >
              <span className="truncate">Your apps</span>
              <span className="ml-0.5 rounded-full bg-gray-100 px-1.5 py-0.5 text-[11px] font-semibold text-gray-600 dark:bg-white/[0.06] dark:text-slate-400">
                {visibleApps.length}
              </span>
              <ChevronDown className={cn('ml-auto h-4 w-4 shrink-0 text-gray-400 transition-transform', appsExpanded && 'rotate-180')} />
            </button>
          </div>
        )}
        {!sidebarCollapsed && appsExpanded && apps.length > 0 && (
          <div className="relative">
            <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-500 dark:text-slate-400" />
            <input
              value={query}
              onKeyDown={event => {
                if (event.key === 'Escape' && query) {
                  event.stopPropagation();
                  setQuery('');
                }
                if (event.key === 'Enter' && !event.nativeEvent.isComposing && query.trim() && listedApps.length === 1) {
                  openApp(listedApps[0]);
                  setQuery('');
                }
              }}
              onChange={(e) => setQuery(e.target.value)}
              aria-label="Search apps"
              placeholder="Filter your apps"
              className="h-9 w-full rounded-lg border border-gray-200 bg-white px-9 text-[13px] text-gray-900 outline-none transition focus:border-primary-400 focus:bg-white focus:ring-2 focus:ring-primary-500/15 dark:border-white/10 dark:bg-white/5 dark:text-white dark:placeholder:text-slate-400"
            />
            {query && (
              <button
                type="button"
                aria-label="Clear app search"
                onClick={e => {
                  e.currentTarget.parentElement?.querySelector('input')?.focus();
                  setQuery('');
                }}
                className="absolute inset-y-0 right-0 grid w-9 cursor-pointer place-items-center rounded-lg text-slate-600 hover:text-slate-950 dark:text-slate-400 dark:hover:text-white"
              >
                <X className="size-4" aria-hidden="true" />
              </button>
            )}
          </div>
        )}
        {appsExpanded && visibleApps.length === 0 && !sidebarCollapsed && (
          <p className="px-3 py-1.5 text-xs text-gray-500 dark:text-slate-400">
            {query.trim() ? 'No apps match your search.' : 'No apps yet — create one to get started.'}
          </p>
        )}
        {appsExpanded && listedApps.map((app) => {
          const active = app.id === activeAppId;
          return (
            <button
              key={app.id}
              type="button"
              onClick={() => openApp(app)}
              title={app.name}
              aria-current={active ? 'page' : undefined}
              className={cn(
                'group flex w-full cursor-pointer items-center gap-3 rounded-lg px-2 py-1.5 text-left transition-all duration-200',
                active
                  ? 'bg-primary-50 dark:bg-primary-500/10 ring-1 ring-inset ring-primary-200/70 dark:ring-primary-500/20'
                  : 'hover:bg-gray-100 dark:hover:bg-slate-800',
                sidebarCollapsed && 'justify-center px-0'
              )}
            >
              {/* One line an app: its name, and its state at the right. Two lines each took the
                  navigation's height with six apps, and the tools under them went out of view. */}
              <AppTile app={app} size="sm" className={cn(!sidebarCollapsed && 'h-7 w-7 rounded-md')} />
              {!sidebarCollapsed && (
                <>
                  <span title={app.name} className={cn(
                    'min-w-0 flex-1 truncate text-sm font-medium',
                    active ? 'text-primary-700 dark:text-primary-300' : 'text-gray-700 dark:text-slate-300'
                  )}>
                    {app.name}
                  </span>
                  {starred.has(app.id) && <Star className="size-3.5 shrink-0 fill-current text-amber-700 dark:text-amber-300" aria-label="Starred" />}
                  <span className="flex flex-none items-center gap-1.5 text-[11px] text-gray-500 dark:text-slate-400">
                    <span
                      className={cn(
                        'h-1.5 w-1.5 rounded-full',
                        app.status === 'published' ? 'bg-emerald-500' : 'bg-amber-500'
                      )}
                      aria-hidden="true"
                    />
                    {listedStatus(app)}
                  </span>
                </>
              )}
            </button>
          );
        })}
        {appsExpanded && !sidebarCollapsed && (moreApps > 0 || (allAppsShown && !query.trim() && visibleApps.length > SIDEBAR_APPS + 1)) && (
          <button
            type="button"
            onClick={() => setAllAppsShown((shown) => !shown)}
            aria-expanded={allAppsShown}
            className="flex min-h-9 w-full cursor-pointer items-center gap-2 rounded-lg px-3 text-left text-xs font-medium text-gray-500 transition hover:bg-gray-100 hover:text-gray-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 dark:text-slate-400 dark:hover:bg-slate-800 dark:hover:text-white"
          >
            <ChevronDown className={cn('h-3.5 w-3.5 shrink-0 transition-transform', allAppsShown && 'rotate-180')} aria-hidden="true" />
            {allAppsShown ? 'Show fewer apps' : `Show ${moreApps} more app${moreApps === 1 ? '' : 's'}`}
          </button>
        )}

      </nav>

      {/* Settings */}
      <div className="border-t border-gray-200 px-3 py-1 dark:border-white/10">
        <SidebarNavLink to="/settings" icon={Settings} label="Settings" collapsed={sidebarCollapsed} />
      </div>
      </>}

      {/* What the workspace is connected to, on one line: the desktop (a button: its services,
          plugins and AI source open from it) and where its data is kept. Here, and not floating
          over the page's corner, so it never lies over a page's own content; one line, so the
          menu above keeps the room it had. */}
      <div className={cn('flex items-center gap-1 py-0.5', sidebarCollapsed ? 'px-3' : 'px-2')}>
        <div className="min-w-0 flex-1">
          <DesktopConnectionPopover placement="sidebar" />
        </div>
        {!sidebarCollapsed && (
          <div className="flex flex-none items-center gap-1.5 px-2 py-1.5 text-xs text-gray-500 dark:text-slate-400">
            {storageMode === 'api' ? (
              <><Cloud className="h-3.5 w-3.5" /><span>Cloud Storage</span></>
            ) : (
              <><HardDrive className="h-3.5 w-3.5" /><span>Local Storage</span></>
            )}
          </div>
        )}
      </div>

      {/* Collapse Button */}
      <div className={cn('flex shrink-0 gap-1 border-t border-gray-200 p-2 dark:border-white/10', sidebarCollapsed && 'flex-col')}>
        {placementControl}
        {!floating && <button
          onClick={toggleSidebar}
          aria-label={sidebarCollapsed ? 'Expand sidebar' : 'Collapse sidebar'}
          title={sidebarCollapsed ? 'Expand sidebar' : 'Collapse sidebar'}
          className={cn(
            'flex min-h-10 items-center justify-center px-2 rounded-lg',
            !placementControl && 'w-full',
            'text-gray-500 dark:text-slate-400 hover:bg-gray-100 dark:hover:bg-slate-800 hover:text-gray-700 dark:hover:text-slate-300 transition-all duration-200 cursor-pointer',
            sidebarCollapsed && 'justify-center px-0'
          )}
        >
          {sidebarCollapsed ? (
            <ChevronRight className="h-5 w-5" />
          ) : (
            <>
              <ChevronLeft className="h-5 w-5" />
              {!placementControl && <span className="text-sm font-medium">Collapse</span>}
            </>
          )}
        </button>}
      </div>
    </aside>
  );
}

function SidebarNavLink({
  to,
  icon: Icon,
  label,
  collapsed,
  end,
}: {
  to: string;
  icon: typeof Settings;
  label: string;
  collapsed: boolean;
  end?: boolean;
}) {
  return (
    <NavLink
      to={to}
      end={end}
      aria-label={label}
      title={collapsed ? label : undefined}
      className={({ isActive }) =>
        cn(
          'flex min-h-10 items-center gap-3 rounded-lg px-3 py-2 font-medium transition-colors',
          'text-gray-600 dark:text-slate-400 hover:bg-gray-100 dark:hover:bg-slate-800 hover:text-gray-900 dark:hover:text-slate-100',
          isActive && [
            'bg-primary-50 dark:bg-primary-500/10 text-primary-600 dark:text-primary-400 font-medium',
            'ring-1 ring-inset ring-primary-200/60 dark:ring-primary-400/15',
            'hover:bg-primary-100 dark:hover:bg-primary-500/20'
          ],
          collapsed && 'justify-center px-0',
        )
      }
    >
      <Icon className="size-5 shrink-0" aria-hidden="true" />
      {!collapsed && <span className="text-sm">{label}</span>}
    </NavLink>
  );
}
