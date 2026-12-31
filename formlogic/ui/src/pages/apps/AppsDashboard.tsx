import { useEffect, useState, useMemo, useRef } from 'react';
import { Link, useLocation, useNavigate, useSearchParams } from 'react-router-dom';
import { Plus, Globe, Trash2, ExternalLink, Search, Package, Plug, Upload, LayoutGrid, List, Settings, RotateCcw, MoreHorizontal, SlidersHorizontal, Database, X, FileText, Layers, Star, ArrowDownUp } from 'lucide-react';
import { useStarredApps, type AppStars } from '../../hooks/useStarredApps';
import { StarApp } from '../../components/apps/StarApp';
import { AppTile } from '../../components/apps/AppTile';
import { AppsTable } from '../../components/apps/AppsTable';
import { appSortOptions, sortedApps, type AppSort } from '../../components/apps/appSort';
import { appTools, holds, who } from '../../lib/appFacts';
import { EmptyState } from '../../components/ui/EmptyState';
import { openAppList, useAppStore } from '../../stores/appStore';
import { useAuthStore } from '../../stores/authStore';
import { appClickPath, appDataLink, appSettingsPath } from '../../lib/appNavigation';
import { Header } from '../../components/layout/Header';
import { PageBody } from '../../components/layout/PageBody';
import { Popover } from '../../components/ui/Popover';
import { Button } from '../../components/ui/Button';
import { Input } from '../../components/ui/Input';
import { Badge } from '../../components/ui/Badge';
import { ConfirmDialog } from '../../components/ui/ConfirmDialog';
import { ConnectAiModal } from '../../components/mcp/ConnectAiModal';
import { PackImportModal } from '../../components/builder/PackImportModal';
import { ShowMore } from '../../components/ui/ShowMore';
import { FormCardSkeleton } from '../../components/ui/Skeleton';
import { api } from '../../lib/api';
import { isDemoLocalId } from '../../lib/demoLocal';
import type { PackInstallation } from '../../lib/api';
import { cn, formatRelativeTime } from '../../lib/utils';
import { KIND_LABELS, viewerOwnsApp } from '../../types/app';
import { listedStatus, statusTone } from '../../lib/appStatus';
import type { App, AppSummary } from '../../types/app';
import { isSoftnApp } from '../../lib/softnApps';

/** The card view shows this many, then more on request. The table shows every app. */
const APPS_PAGE = 9;
const menuItem = 'flex min-h-11 w-full items-center gap-3 rounded-lg px-3 text-left text-sm font-medium text-slate-700 hover:bg-slate-100 focus-visible:outline-2 focus-visible:outline-primary-500 dark:text-slate-200 dark:hover:bg-slate-800';
type RoleFilter = 'any' | 'manage' | 'use';
const ROLES: readonly (readonly [RoleFilter, string])[] = [['any', 'All roles'], ['manage', 'Can manage'], ['use', 'Use only']];
type KindFilter = 'all' | 'web' | 'forms';
type StatusFilter = 'any' | 'live' | 'draft' | 'archived';
const KINDS: readonly (readonly [KindFilter, string])[] = [['all', 'All kinds'], ['web', 'Web apps'], ['forms', 'Forms']];
const STATUSES: readonly (readonly [StatusFilter, string])[] = [['any', 'Any status'], ['live', 'Live'], ['draft', 'Draft'], ['archived', 'Archived']];

export function AppsDashboard() {
  const navigate = useNavigate();
  const userId = useAuthStore(s => s.user?.id);
  const { apps, isLoading, fetchApps, deleteApp } = useAppStore();
  const loadError = useAppStore((s) => s.error);
  const [deleteTarget, setDeleteTarget] = useState<App | null>(null);
  const [deleting, setDeleting] = useState(false);
  const [params] = useSearchParams();
  const { pathname, hash } = useLocation();
  // The address updates in a transition. Echo each keystroke immediately,
  // then let the URL drive the input again when the navigation catches up.
  const urlQuery = params.get('q') ?? '';
  const [typing, setTyping] = useState<string | null>(null);
  if (typing === urlQuery) setTyping(null);
  const searchQuery = typing ?? urlQuery;
  const requestedKind = params.get('kind');
  const kind = requestedKind === 'softn' ? 'web' : KINDS.find(([value]) => value === requestedKind)?.[0] ?? 'all';
  const status = STATUSES.find(([value]) => value === params.get('status'))?.[0] ?? 'any';
  const role = ROLES.find(([value]) => value === params.get('role'))?.[0] ?? 'any';
  const stars = useStarredApps(userId);
  const starredOnly = params.get('starred') === '1';
  const activeFilters = Number(starredOnly) + Number(status !== 'any') + Number(role !== 'any');
  const searchRef = useRef<HTMLInputElement>(null);
  const [sort, setSort] = useState<AppSort>('');
  const [showFilters, setShowFilters] = useState(activeFilters > 0);
  const [showActions, setShowActions] = useState(false);
  const actionsRef = useRef<HTMLButtonElement>(null);
  const [appLimit, setAppLimit] = useState(APPS_PAGE);
  const [installedPacks, setInstalledPacks] = useState<PackInstallation[]>([]);
  const [showImport, setShowImport] = useState(false);
  const [showHandToAi, setShowHandToAi] = useState(false);
  // The table (every app on one screen) or the cards — remembered across visits. The table is the
  // default, and what an earlier visit saved as the "list" opens as the table.
  const [viewMode, setViewMode] = useState<'grid' | 'table'>(() => {
    try { return localStorage.getItem('appsDashboard.viewMode') === 'grid' ? 'grid' : 'table'; } catch { return 'table'; }
  });
  const changeViewMode = (mode: 'grid' | 'table') => {
    setViewMode(mode);
    try { localStorage.setItem('appsDashboard.viewMode', mode); } catch { /* ignore */ }
  };
  const updateFilters = (values: { q?: string; kind?: KindFilter; status?: StatusFilter; role?: RoleFilter; starred?: '1' | '' }) => {
    const next = new URLSearchParams(params);
    if (values.q !== undefined) setTyping(values.q);
    for (const [key, value] of Object.entries({ q: searchQuery, ...values })) {
      if (!value || (key === 'kind' && value === 'all') || ((key === 'status' || key === 'role') && value === 'any')) next.delete(key);
      else next.set(key, value);
    }
    setAppLimit(APPS_PAGE);
    navigate({ pathname, search: next.toString(), hash }, { replace: true, preventScrollReset: true });
  };
  // What the table shows beside each app. A server from before the summary answers 404: the
  // table then shows what the apps themselves say.
  const [summaries, setSummaries] = useState<Record<string, AppSummary>>({});
  useEffect(() => {
    const stop = new AbortController();
    void api.getAppsSummary(stop.signal).then((result) => {
      if (!stop.signal.aborted && !result.error && result.data?.apps) setSummaries(result.data.apps);
    });
    return () => stop.abort();
  }, [apps.length]);

  useEffect(() => { void openAppList(); }, []);

  // Fetch installed packs on mount
  useEffect(() => {
    api.getInstalledPacks().then((result) => {
      if (!result.error && result.data) {
        setInstalledPacks(result.data.installations);
      }
    });
  }, []);

  // Build appId → packName map
  const appPackMap = useMemo(() => {
    const map: Record<string, string> = {};
    for (const pack of installedPacks) {
      for (const appId of pack.appIds ?? []) {
        map[appId] = pack.packName;
      }
    }
    return map;
  }, [installedPacks]);

  // Type counts follow the other filters. Mixed apps belong in both views.
  const { filteredApps, counts } = useMemo(() => {
    const q = searchQuery.trim().toLowerCase().replace(/\/$/, '');
    const counts = { all: 0, web: 0, forms: 0 };
    const filteredApps = apps.filter(app => {
      if (starredOnly && !stars.starred.has(app.id)) return false;
      if (role !== 'any' && viewerOwnsApp(app, userId) !== (role === 'manage')) return false;
      if (status !== 'any' && app.status !== (status === 'live' ? 'published' : status)) return false;
      const summary = summaries[app.id];
      if (q && ![
        app.name, window.location.origin + '/app/' + app.slug,
        summary?.domain && 'https://' + summary.domain, appPackMap[app.id],
      ].some(value => value?.toLowerCase().includes(q))) return false;

      const tools = appTools(app, summary);
      counts.all++;
      if (tools.web) counts.web++;
      if (tools.forms) counts.forms++;
      return kind === 'all' || tools[kind];
    });
    return { filteredApps, counts };
  }, [apps, searchQuery, appPackMap, kind, status, role, summaries, userId, starredOnly, stars]);
  const cards = useMemo(() => viewMode === 'grid'
    ? sortedApps(filteredApps, summaries, sort).slice(0, appLimit)
    : [], [viewMode, filteredApps, summaries, sort, appLimit]);
  const filtering = !!searchQuery.trim() || kind !== 'all' || activeFilters > 0;
  const clearFilters = () => updateFilters({ q: '', kind: 'all', status: 'any', role: 'any', starred: '' });

  useEffect(() => {
    const focusSearch = (e: KeyboardEvent) => {
      if (e.key !== '/' || e.defaultPrevented || e.altKey || e.ctrlKey || e.metaKey ||
        !searchRef.current || document.querySelector('[role="dialog"]')) return;
      if (e.target instanceof HTMLElement && (e.target.isContentEditable || e.target.closest('input, textarea, select'))) return;
      e.preventDefault();
      searchRef.current.focus();
      searchRef.current.select();
      searchRef.current.scrollIntoView?.({ block: 'center' });
    };
    window.addEventListener('keydown', focusSearch);
    return () => window.removeEventListener('keydown', focusSearch);
  }, []);

  const sortControl = (visibility: string) => filteredApps.length > 1 && (
    <label className={cn('min-w-0 items-center gap-2 text-xs text-slate-600 dark:text-slate-400', visibility)}>
      <ArrowDownUp className="size-3.5 shrink-0" aria-hidden="true" />
      <span className="sr-only @sm/apps:not-sr-only">Sort by</span>
      <select value={sort} onChange={e => setSort(e.target.value as AppSort)}
        className="min-h-9 min-w-0 cursor-pointer rounded-lg border border-slate-300 bg-white px-2 text-sm text-slate-900 focus-visible:outline-2 focus-visible:outline-primary-500 max-sm:min-h-11 dark:border-slate-700 dark:bg-slate-900 dark:text-white">
        {appSortOptions.map(([id, label]) => <option key={id} value={id}>{label}</option>)}
      </select>
    </label>
  );

  function openAction(action: 'import' | 'connect') {
    // The menu item disappears. The dialog should return focus to its persistent launcher.
    actionsRef.current?.focus();
    setShowActions(false);
    if (action === 'import') setShowImport(true);
    else setShowHandToAi(true);
  }
  const liveCount = apps.filter(app => app.status === 'published').length;

  return (
    <div className="min-h-screen">
      <Header
        title="Apps"
        actions={
          <div className="flex items-center gap-1">
            <Button size="sm" onClick={() => navigate('/apps/new')} leftIcon={<Plus className="size-4" aria-hidden="true" />}>Create app</Button>
            <Button ref={actionsRef} variant="ghost" size="iconOnly" onClick={event => { event.currentTarget.focus(); setShowActions(open => !open); }}
              aria-label="More app actions" aria-haspopup="dialog" aria-expanded={showActions} title="More app actions">
              <MoreHorizontal className="size-5" aria-hidden="true" />
            </Button>
            <Popover isOpen={showActions} onClose={() => setShowActions(false)} anchorRef={actionsRef} placement="bottom-end" ariaLabel="More app actions" className="w-56 p-1.5">
              <button type="button" className={menuItem} onClick={() => { setShowActions(false); navigate('/import'); }}>
                <Database className="size-4" aria-hidden="true" />Import from database
              </button>
              <button type="button" className={menuItem} onClick={() => openAction('import')}>
                <Upload className="size-4" aria-hidden="true" />Import an app
              </button>
              <button type="button" className={menuItem} onClick={() => openAction('connect')}>
                <Plug className="size-4" aria-hidden="true" />Connect an AI
              </button>
            </Popover>
          </div>
        }
      />

      <PageBody className="@container/apps flex-1">
        {apps.length > 0 && (
          <div data-bot-showcase="apps-toolbar" className="mb-4 space-y-3">
            <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
              <div className="flex w-full min-w-0 items-center gap-2 @2xl/apps:w-auto @2xl/apps:max-w-xl @2xl/apps:flex-1">
                <div className="min-w-0 flex-1">
                  <Input
                    ref={searchRef}
                    type="search"
                    placeholder="Find an app…"
                    aria-label="Search apps by name, address or template"
                    aria-keyshortcuts="/"
                    value={searchQuery}
                    className="h-11 placeholder:text-slate-500 dark:placeholder:text-slate-400 sm:h-10 sm:text-sm"
                    onChange={e => updateFilters({ q: e.target.value })}
                    onKeyDown={e => {
                      if (e.key === 'Escape' && searchQuery) {
                        e.preventDefault();
                        updateFilters({ q: '' });
                      }
                    }}
                    leftIcon={<Search className="size-4 text-slate-500 dark:text-slate-400" aria-hidden="true" />}
                    rightElement={searchQuery && (
                      <button type="button" aria-label="Clear app search" onClick={() => { updateFilters({ q: '' }); searchRef.current?.focus(); }}
                        className="-mr-2 grid size-10 cursor-pointer place-items-center rounded-lg text-slate-600 hover:text-primary-700 dark:text-slate-400 dark:hover:text-primary-300">
                        <X className="size-4" aria-hidden="true" />
                      </button>
                    )}
                    rightIcon={!searchQuery && <kbd aria-hidden="true" className="hidden rounded border border-slate-200 px-1.5 py-0.5 text-xs text-slate-500 dark:border-slate-700 dark:text-slate-400 sm:inline">/</kbd>}
                  />
                </div>
                <Button type="button" variant={activeFilters || showFilters ? 'secondary' : 'outline'} size="sm" aria-expanded={showFilters}
                  className="h-10 shrink-0 text-sm" aria-controls="app-filters" onClick={() => setShowFilters(open => !open)}
                  leftIcon={<SlidersHorizontal className="size-4" aria-hidden="true" />}>
                  Filters{activeFilters > 0 && <span className="rounded bg-primary-100 px-1.5 text-xs tabular-nums text-primary-700 dark:bg-primary-500/15 dark:text-primary-300">{activeFilters}</span>}
                </Button>
              </div>
              <div className="flex w-full items-center justify-between gap-2 @2xl/apps:ml-auto @2xl/apps:w-auto @2xl/apps:gap-4">
                {sortControl('flex @xl/apps:hidden')}
                <span role="status" className={cn('text-sm tabular-nums text-slate-600 dark:text-slate-300', filteredApps.length > 1 && 'sr-only @xl/apps:not-sr-only')}>{filtering ? `${filteredApps.length} of ${apps.length} ${apps.length === 1 ? 'app' : 'apps'}` : `${apps.length} ${apps.length === 1 ? 'app' : 'apps'} · ${liveCount} live`}</span>
                <div role="group" aria-label="View mode" className="flex shrink-0 rounded-lg border border-slate-200 bg-slate-100 p-0.5 dark:border-slate-700 dark:bg-slate-900">
                  {([['table', 'Table', List], ['grid', 'Cards', LayoutGrid]] as const).map(([mode, label, Icon]) => (
                    <button key={mode} type="button" aria-label={label} title={label} aria-pressed={viewMode === mode}
                      onClick={() => changeViewMode(mode)} className={cn('inline-flex min-h-8 min-w-9 cursor-pointer items-center justify-center gap-1.5 rounded-md px-2.5 text-xs font-medium max-sm:min-h-11 max-sm:min-w-11 focus-visible:outline-2 focus-visible:outline-primary-500',
                        viewMode === mode ? 'bg-white text-primary-700 shadow-sm dark:bg-slate-700 dark:text-primary-200' : 'text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-white')}>
                      <Icon className="size-4" aria-hidden="true" /><span className="hidden @4xl/apps:inline">{label}</span>
                    </button>
                  ))}
                </div>
              </div>
            </div>
            <div id="app-filters" hidden={!showFilters} className="rounded-xl border border-slate-200 bg-white px-3 py-3 dark:border-slate-700 dark:bg-slate-900">
              <div className="flex flex-wrap items-end gap-x-6 gap-y-3">
                <Segmented label="Status" options={STATUSES.filter(([value]) => value !== 'archived' || status === 'archived' || apps.some(app => app.status === 'archived'))}
                  value={status} onChange={status => updateFilters({ status })} />
                <Segmented label="Your access" options={ROLES} value={role} onChange={role => updateFilters({ role })} />
                <button type="button" aria-pressed={starredOnly} onClick={() => updateFilters({ starred: starredOnly ? '' : '1' })}
                  className="flex min-h-10 cursor-pointer items-center gap-2 rounded-lg border border-slate-200 px-3 text-sm font-medium text-slate-700 hover:bg-slate-50 aria-pressed:border-amber-400 aria-pressed:bg-amber-50 aria-pressed:text-amber-800 dark:border-slate-700 dark:text-slate-200 dark:hover:bg-slate-800 dark:aria-pressed:bg-amber-400/10 dark:aria-pressed:text-amber-300">
                  <Star aria-hidden="true" className={cn('size-4', starredOnly && 'fill-current')} /> Starred only
                </button>
                {filtering && <Button variant="ghost" size="sm" onClick={clearFilters}>Clear filters</Button>}
              </div>
            </div>
            {!showFilters && activeFilters > 0 && (
              <div className="flex flex-wrap gap-2">
                {starredOnly && <Button size="sm" variant="secondary" onClick={() => updateFilters({ starred: '' })} rightIcon={<X className="size-3.5" />}>Remove starred filter</Button>}
                {status !== 'any' && <Button size="sm" variant="secondary" onClick={() => updateFilters({ status: 'any' })} rightIcon={<X className="size-3.5" />}>Remove {STATUSES.find(([key]) => key === status)?.[1]}</Button>}
                {role !== 'any' && <Button size="sm" variant="secondary" onClick={() => updateFilters({ role: 'any' })} rightIcon={<X className="size-3.5" />}>Remove {ROLES.find(([key]) => key === role)?.[1]}</Button>}
              </div>
            )}
            <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-2">
              <div role="group" aria-label="App type" className="flex w-full flex-wrap items-center justify-between gap-x-3 @sm/apps:w-auto border-b border-slate-200 dark:border-slate-700 @sm/apps:gap-x-6">
                {KINDS.map(([value, label]) => {
                  const Icon = value === 'all' ? Layers : value === 'web' ? Globe : FileText;
                  return (
                    <button key={value} type="button" aria-pressed={kind === value} onClick={() => updateFilters({ kind: value })}
                      className="inline-flex min-h-11 cursor-pointer items-center gap-1.5 border-b-2 border-transparent text-xs font-semibold text-slate-600 hover:text-slate-900 focus-visible:outline-2 focus-visible:outline-primary-500 aria-pressed:border-primary-600 aria-pressed:text-primary-700 dark:text-slate-400 dark:hover:text-white dark:aria-pressed:border-primary-400 dark:aria-pressed:text-primary-300 @sm/apps:text-sm">
                      <Icon className="hidden size-4 @sm/apps:block" aria-hidden="true" />
                      {label}
                      <span aria-hidden="true" data-count={counts[value]} className="rounded-md bg-slate-100 px-1.5 py-0.5 text-[11px] tabular-nums after:content-[attr(data-count)] dark:bg-white/[0.07]" />
                    </button>
                  );
                })}
              </div>
              {viewMode === 'grid' && sortControl('hidden @xl/apps:flex')}
            </div>
          </div>
        )}

        {loadError && apps.length > 0 && <div role="status" className="mb-3 flex flex-wrap items-center gap-2 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:bg-amber-950/40 dark:text-amber-200">
          Couldn't refresh your apps. Showing the last list.
          <Button size="sm" variant="ghost" onClick={() => void fetchApps()}>Try again</Button>
        </div>}
        {isLoading && apps.length === 0 ? (
          <div className="grid grid-cols-1 gap-4 @2xl/apps:grid-cols-2 @2xl/apps:gap-6 @5xl/apps:grid-cols-3" role="status" aria-busy="true" aria-label="Loading apps">
            {Array.from({ length: 6 }).map((_, i) => <FormCardSkeleton key={i} />)}
          </div>
        ) : loadError && apps.length === 0 ? (
          /* A failed fetch is not "you have no apps" — that reading has users create a
             duplicate of an app they already own. */
          <EmptyState
            icon={Globe}
            title="Couldn't load your apps"
            description={loadError}
            action={<Button onClick={() => void fetchApps()} leftIcon={<RotateCcw className="h-4 w-4" />}>Try again</Button>}
          />
        ) : filteredApps.length === 0 && apps.length === 0 ? (
          <EmptyState
            icon={Globe}
            title="No apps yet"
            description="Create an app, upload a JavaScript, React, or Vue app as a ZIP, or start with a marketplace template."
            action={
              <div className="flex flex-col sm:flex-row items-center gap-3">
                <Button onClick={() => navigate('/apps/new')} leftIcon={<Plus className="h-4 w-4" />}>
                  Create an app
                </Button>
                <Button variant="outline" onClick={() => setShowImport(true)} leftIcon={<Upload className="h-4 w-4" />}>
                  Import an app
                </Button>
                <Button variant="outline" onClick={() => navigate('/packs')} leftIcon={<Package className="h-4 w-4" />}>
                  Browse the marketplace
                </Button>
              </div>
            }
          />
        ) : filteredApps.length === 0 ? (
          <EmptyState
            icon={Search}
            title="No apps match"
            description="Nothing fits the search and filters above."
            action={
              <Button variant="outline" onClick={clearFilters}>
                Show every app
              </Button>
            }
          />
        ) : (
          <>
            {viewMode === 'grid' ? (
              <div className="grid grid-cols-1 gap-4 @2xl/apps:grid-cols-2 @2xl/apps:gap-6 @5xl/apps:grid-cols-3">
                {cards.map((app) => (
                  <AppCard
                    key={app.id}
                    app={app}
                    stars={stars}
                    summary={summaries[app.id]}
                    packName={appPackMap[app.id] ?? null}
                    canManage={viewerOwnsApp(app, userId)}
                    to={appClickPath(app, userId)}
                    onDelete={() => setDeleteTarget(app)}
                  />
                ))}
              </div>
            ) : (
              <AppsTable stars={stars} sort={sort} onSort={setSort} apps={filteredApps} summaries={summaries} packNames={appPackMap} userId={userId} onDelete={setDeleteTarget} footer={null} />
            )}
            {viewMode === 'grid' && <ShowMore shown={Math.min(appLimit, filteredApps.length)} total={filteredApps.length} onShowMore={() => setAppLimit((n) => n + APPS_PAGE)} noun="apps" />}
          </>
        )}
      </PageBody>

      <ConfirmDialog
        isOpen={deleteTarget !== null}
        onClose={() => setDeleteTarget(null)}
        onConfirm={async () => {
          if (!deleteTarget) return;
          setDeleting(true);
          try { await deleteApp(deleteTarget.id); setDeleteTarget(null); }
          finally { setDeleting(false); }
        }}
        title="Delete app"
        message={deleteTarget && isDemoLocalId(deleteTarget.id)
          ? `Delete "${deleteTarget.name}"? This browser-only app is removed from this device immediately and cannot be restored.`
          // A SoftN app's source and database stay on disk while it is in the bin (AppStorageEraser),
          // and it has no forms of its own to speak of.
          : deleteTarget && isSoftnApp(deleteTarget)
            ? `Delete "${deleteTarget.name}"? The app moves to the recycle bin with its database and members, restorable for 30 days. After that it is erased for good.`
            : `Delete "${deleteTarget?.name}"? The app (with its flows, roles and members) moves to the recycle bin, restorable for 30 days. Its forms and their records stay in your workspace.`}
        confirmLabel="Delete app"
        variant="danger"
        isLoading={deleting}
      />

      {showImport && <PackImportModal isOpen onClose={() => { setShowImport(false); fetchApps(); }} initialTab="upload" forApps />}
      <ConnectAiModal isOpen={showHandToAi} onClose={() => { setShowHandToAi(false); fetchApps(); }} creator />
    </div>
  );
}

/** A filter with a few choices, one of them on: a row of buttons that reads as one control. */
function Segmented<T extends string>({ label, options, value, onChange }: { label: string; options: readonly (readonly [T, string])[]; value: T; onChange: (next: T) => void }) {
  return (
    <fieldset className="min-w-0">
      <legend className="mb-1 text-xs font-medium text-slate-600 dark:text-slate-400">{label}</legend>
      <div className="flex flex-wrap gap-1">
      {options.map(([option, text]) => (
        <button
          key={option}
          type="button"
          aria-pressed={value === option}
          onClick={() => onChange(option)}
          className={cn(
            'min-h-9 rounded-md px-2.5 py-1 text-sm font-medium transition-colors cursor-pointer max-sm:min-h-11 focus-visible:outline-2 focus-visible:outline-primary-500',
            value === option ? 'bg-primary-50 text-primary-700 dark:bg-primary-500/15 dark:text-primary-300' : 'text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800',
          )}
        >
          {text}
        </button>
      ))}
      </div>
    </fieldset>
  );
}

function AppCard({ app, stars, summary, packName, canManage, to, onDelete }: {
  stars: AppStars; app: App; summary?: AppSummary; packName: string | null; canManage: boolean; to: string; onDelete: () => void;
}) {
  const tools = appTools(app, summary);
  const kind = tools.web ? tools.label : (app.settings?.appKind && KIND_LABELS[app.settings.appKind]) || tools.label;
  const address = summary?.domain || `/app/${app.slug}`;
  const facts = isSoftnApp(app)
    ? (canManage ? [holds(app, summary), who(app, summary)].filter(Boolean) : [])
    : [holds(app, summary)];
  const settingsPath = appSettingsPath(app);
  const data = canManage ? appDataLink(app, summary) : undefined;
  const actionStyle = 'relative z-10 inline-flex size-10 items-center justify-center rounded-lg text-slate-500 hover:bg-slate-100 hover:text-primary-700 focus-visible:outline-2 focus-visible:outline-primary-500 dark:text-slate-400 dark:hover:bg-slate-800 dark:hover:text-primary-300 max-sm:size-11';

  return <article className="group relative flex min-w-0 flex-col rounded-xl border border-slate-200 bg-white p-4 transition-colors hover:border-slate-400 focus-within:border-primary-500 dark:border-slate-700 dark:bg-slate-900 dark:hover:border-slate-500">
    <div className="flex items-start justify-between gap-3">
      <AppTile app={app} />
      <div className="-mt-1.5 -mr-1.5 flex items-center gap-2">
        <Badge variant={statusTone(app)} size="sm">{listedStatus(app, summary)}</Badge>
        <StarApp app={app} stars={stars} className="z-10" />
      </div>
    </div>
    <h2 className="mt-3 [overflow-wrap:anywhere] text-lg font-semibold leading-tight tracking-tight text-slate-950 dark:text-white">
      <Link to={to} className="after:absolute after:inset-0 after:rounded-xl hover:text-primary-700 focus-visible:outline-2 focus-visible:outline-primary-500 dark:hover:text-primary-300">{app.name}</Link>
    </h2>
    <span title={address} className="mt-1 block truncate font-mono text-xs text-slate-600 dark:text-slate-400">{address}</span>
    <p className="mt-3 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-slate-600 dark:text-slate-300">
      <span>{kind}</span>
      {isDemoLocalId(app.id) && <span>· Browser only</span>}
      {packName && <span className="inline-flex min-w-0 items-center gap-1"><Package className="size-3 shrink-0" aria-hidden="true" /><span className="break-words">{packName}</span></span>}
    </p>
    {app.description && <p className="mt-2 line-clamp-2 text-sm text-slate-600 dark:text-slate-300">{app.description}</p>}
    {facts.length > 0 && <p className="mt-2 flex flex-wrap gap-x-3 gap-y-1 text-xs text-slate-700 dark:text-slate-300">{facts.map(fact => <span key={fact}>{fact}</span>)}</p>}
    <div className="mt-auto pt-4">
      <div className="flex flex-wrap items-center justify-between gap-1 border-t border-slate-200 pt-1 dark:border-slate-700">
        <span className="text-xs text-slate-600 dark:text-slate-400">Updated {formatRelativeTime(app.updatedAt)}</span>
        <div className="ml-auto flex shrink-0">
          {app.status === 'published' && <a href={summary?.domain ? `https://${summary.domain}` : address} target="_blank" rel="noopener noreferrer" className={actionStyle}
            title="Open live app" aria-label={`Open live app ${app.name}`}><ExternalLink className="size-4" aria-hidden="true" /></a>}
          {canManage && <>
            {data && <Link to={data.to} aria-label={`Data of ${app.name}`} title={data.label} className={actionStyle}><Database className="size-4" aria-hidden="true" /></Link>}
            <Link to={settingsPath} aria-label={`Manage ${app.name}`} title="App settings" className={actionStyle}><Settings className="size-4" aria-hidden="true" /></Link>
            <button type="button" onClick={onDelete} aria-label={`Delete ${app.name}`} title="Delete app" className={cn(actionStyle, 'hover:text-red-700 dark:hover:text-red-300')}><Trash2 className="size-4" aria-hidden="true" /></button>
          </>}
        </div>
      </div>
    </div>
  </article>;
}
