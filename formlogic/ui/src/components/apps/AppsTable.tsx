// The apps list as one compact table: every app on one screen, with what an owner looks for first
// (its address, whether it is live and at which version, who can use it, how much data it holds).
// On a phone the same facts are a short card per app, with finger-sized actions, and a "Sort by"
// choice where the table has headings to press. What the apps themselves do not carry comes from
// GET /api/apps/summary, and a server from before that endpoint leaves those places empty.
import { useMemo, useState, type ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { ArrowDown, ArrowUp, ChevronsUpDown, Database, ExternalLink, FileText, Globe, Package, Settings, Trash2 } from 'lucide-react';
import { StarApp } from './StarApp';
import type { AppStars } from '../../hooks/useStarredApps';
import { AppTile } from './AppTile';
import { listedStatus } from '../../lib/appStatus';
import { isDemoLocalId } from '../../lib/demoLocal';
import { appClickPath, appDataLink, appSettingsPath } from '../../lib/appNavigation';
import { cn, formatRelativeTime, parseServerDate } from '../../lib/utils';
import { appTools, holds, who } from '../../lib/appFacts';
import { viewerOwnsApp, type App, type AppSummary } from '../../types/app';

import { nextAppSort, sortedApps, type AppSort, type SortColumn } from './appSort';

export interface AppsTableProps {
  apps: App[];
  /** By app id; an app without an entry shows what it says itself. */
  summaries: Record<string, AppSummary>;
  packNames: Record<string, string>;
  userId: string | undefined;
  /** Left out where apps are only looked at (Home's short list): no app can be removed from there. */
  onDelete?: (app: App) => void;
  layout?: 'table' | 'shortcuts';
  stars?: AppStars;
  sort?: AppSort;
  onSort?: (sort: AppSort) => void;
  /** What stands under the rows in place of the counts (Home's link to every app); null for nothing. */
  footer?: ReactNode;
}

export function AppsTable({ apps, summaries, packNames, userId, onDelete, layout, stars, sort, onSort, footer }: AppsTableProps) {
  const [localSort, setLocalSort] = useState<AppSort>('');
  const order = sort ?? localSort;
  const rows = useMemo(() => sortedApps(apps, summaries, order), [apps, order, summaries]);
  const heading = (key: SortColumn, label: string, className?: string) => {
    const active = order.startsWith(key);
    const descending = order.endsWith('-desc');
    const Icon = !active ? ChevronsUpDown : descending ? ArrowDown : ArrowUp;
    return (
      <th scope="col" aria-sort={active ? descending ? 'descending' : 'ascending' : undefined} className={cn('px-2 py-0 font-semibold', className)}>
        <button type="button" onClick={() => (onSort ?? setLocalSort)(nextAppSort(key, order))}
            className={cn('inline-flex h-10 cursor-pointer items-center gap-1 rounded hover:text-slate-950 focus-visible:outline-2 focus-visible:outline-primary-500 dark:hover:text-white',
              active && 'text-primary-700 dark:text-primary-300')}>
            {label}<Icon className="size-3.5" aria-hidden="true" />
        </button>
      </th>
    );
  };
  const live = apps.filter(app => app.status === 'published').length;

  /** What one app's row, or its card, says and leads to. */
  const facts = (app: App) => {
    const summary = summaries[app.id];
    const manage = viewerOwnsApp(app, userId);
    const isLive = app.status === 'published';
    return {
      manage, isLive,
      status: listedStatus(app, summary),
      tone: isLive ? 'bg-emerald-50 text-emerald-800 dark:bg-emerald-400/10 dark:text-emerald-300' : app.status === 'archived' ? 'bg-slate-100 text-slate-700 dark:bg-slate-700 dark:text-slate-300' : 'bg-amber-50 text-amber-800 dark:bg-amber-400/10 dark:text-amber-300',
      dot: isLive ? 'bg-emerald-500' : app.status === 'archived' ? 'bg-slate-400' : 'bg-amber-500',
      address: summary?.domain || `/app/${app.slug}`,
      openAt: summary?.domain ? `https://${summary.domain}` : `/app/${app.slug}`,
      web: appTools(app, summary).web,
      kind: isDemoLocalId(app.id) ? 'Browser only' : appTools(app, summary).label,
      who: who(app, summary), holds: holds(app, summary),
      to: appClickPath(app, userId),
      data: manage ? appDataLink(app, summary) : undefined,
      settings: appSettingsPath(app),
    };
  };
  const statusBadge = (f: ReturnType<typeof facts>) => (
    <span className={cn('inline-flex shrink-0 items-center gap-1.5 rounded-md px-2 py-1 text-xs font-medium tabular-nums', f.tone)}>
      <span aria-hidden="true" className={cn('size-1.5 rounded-full', f.dot)} />{f.status}
    </span>
  );
  /**
   * The four things to do with an app, always in the same order; `button` is the look for where
   * they are drawn. In the table each has a place of its own (`places`): a row without one of them
   * leaves that place empty, so the same icon stands under the same icon all the way down the list.
   */
  const actions = (app: App, f: ReturnType<typeof facts>, button: string, places?: readonly boolean[]): ReactNode => {
    const empty = (place: number) => places?.[place] ? <span aria-hidden="true" data-empty-action className="inline-block h-8 w-8 flex-none" /> : null;
    return <>
    {f.isLive ? <a href={f.openAt} target="_blank" rel="noopener noreferrer" aria-label={`Open ${app.name}`} title="Open the app" className={button}><ExternalLink className="h-4 w-4" aria-hidden="true" /></a> : empty(0)}
    {f.data ? <Link to={f.data.to} aria-label={`Data of ${app.name}`} title={f.data.label} className={button}><Database className="h-4 w-4" aria-hidden="true" /></Link> : empty(1)}
    {f.manage ? <Link to={f.settings} aria-label={`Settings of ${app.name}`} title="Settings" className={button}><Settings className="h-4 w-4" aria-hidden="true" /></Link> : empty(2)}
    {f.manage && onDelete ? <button type="button" onClick={() => onDelete(app)} aria-label={`Remove ${app.name}`} title="Remove the app" className={cn(button, 'hover:bg-red-50 hover:text-red-600 dark:hover:bg-red-500/10 dark:hover:text-red-400')}><Trash2 className="h-4 w-4" aria-hidden="true" /></button> : empty(3)}
    </>;
  };
  // Each app with what is shown of it, worked out once for the cards and the table.
  const listed = rows.map(app => [app, facts(app)] as const);
  if (layout === 'shortcuts') {
    // Home keeps the whole card clickable and exposes its shortcuts as siblings.
    return (
      <div className="@container/shortcuts">
        <ul className="grid gap-3 @min-[37rem]/shortcuts:grid-cols-2 @min-[76rem]/shortcuts:grid-cols-4">
          {listed.map(([app, f]) => (
            <li key={app.id} className="group relative flex min-w-0 flex-col justify-between gap-2 rounded-2xl border border-slate-200 bg-white px-4 pt-4 pb-2 shadow-sm transition-colors focus-within:border-primary-500 hover:border-primary-300 dark:border-slate-700 dark:bg-slate-900/80 dark:hover:border-primary-400/70">
              <div className="flex items-start gap-3">
                <AppTile app={app} className="size-11" />
                <div className="min-w-0 flex-1">
                  <Link to={f.to} title={app.name} className="line-clamp-2 text-[15px] font-semibold leading-5 tracking-tight text-slate-950 after:absolute after:inset-0 after:rounded-2xl hover:text-primary-700 focus-visible:outline-none focus-visible:after:ring-2 focus-visible:after:ring-primary-500 [overflow-wrap:anywhere] dark:text-white dark:hover:text-primary-300">{app.name}</Link>
                  <p className="mt-1 flex flex-wrap gap-x-1.5 text-xs leading-5 text-slate-600 dark:text-slate-400">
                    <span>{f.kind}</span>
                    {f.holds && <span>· {f.holds}</span>}
                  </p>
                </div>
                {stars && <StarApp app={app} stars={stars} className="-mt-1.5 -mr-1.5" />}
              </div>
              <div className="flex flex-wrap items-center justify-between gap-1 border-t border-slate-100 pt-1.5 dark:border-slate-800">
                {statusBadge(f)}
                <div className="relative -mr-1 flex items-center gap-1">
                  {actions(app, f, cn(small, 'max-sm:size-11'))}
                </div>
              </div>
            </li>
          ))}
        </ul>
      </div>
    );
  }
  // The places the table keeps: one for each action that any app in the list has.
  const places = [listed.some(([, f]) => f.isLive), listed.some(([, f]) => f.data), listed.some(([, f]) => f.manage), !!onDelete && listed.some(([, f]) => f.manage)];
  const kept = places.filter(Boolean).length;
  const totals = `${apps.length.toLocaleString()} app${apps.length === 1 ? '' : 's'} · ${live.toLocaleString()} live · ${(apps.length - live).toLocaleString()} not live`;
  // Under the rows: the counts, what the page gave in their place, or (null) nothing at all.
  const foot = footer === undefined ? totals : footer;

  // The columns follow the room the list really has (the sidebar takes its share), not the screen.
  return <div className="@container/list">
    {/* A phone: a card per app. Nothing scrolls sideways, and every action is a finger wide. */}
    <div className="@xl/list:hidden">
      <ul className="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm dark:border-slate-700 dark:bg-slate-900/60">
        {listed.map(([app, f]) => {
          return <li key={app.id} className="border-b border-slate-100 px-3 py-2 last:border-b-0 dark:border-slate-800">
            <div className="flex min-w-0 items-start gap-2.5">
              <AppTile app={app} size="sm" className="mt-1 size-9 flex-none rounded-lg" />
              <Link to={f.to} className="min-w-0 flex-1 rounded py-1 text-[15px] font-semibold leading-5 text-slate-900 focus-visible:outline-2 focus-visible:outline-primary-500 dark:text-white">
                <span className="block [overflow-wrap:anywhere]">{app.name}</span>
                <span title={f.address} className="mt-0.5 block font-mono text-[11px] font-normal leading-4 text-slate-600 [overflow-wrap:anywhere] dark:text-slate-400">{f.address}</span>
              </Link>
              {statusBadge(f)}
            </div>
            <p className="mt-2 flex flex-wrap gap-x-3 gap-y-1 text-xs leading-5 text-slate-600 dark:text-slate-300">
              {[f.kind, f.who, f.holds].filter(Boolean).map(fact => <span key={fact} className="not-first:border-l not-first:border-slate-200 not-first:pl-3 dark:not-first:border-slate-700">{fact}</span>)}
            </p>
            <div className="mt-1 flex flex-wrap items-center justify-between gap-x-1">
              <span className="text-xs text-slate-500 dark:text-slate-400">Updated {formatRelativeTime(app.updatedAt)}</span>
              <span className="ml-auto flex flex-none items-center">
                {stars && <StarApp app={app} stars={stars} />}
                {actions(app, f, touch)}
              </span>
            </div>
          </li>;
        })}
      </ul>
      {foot !== null && <div className="px-1 pt-2 text-xs text-slate-500 dark:text-slate-400">{foot}</div>}
    </div>

    {/* With room for it: the table. Columns join as the list widens, so it never scrolls sideways. */}
    <div className="hidden rounded-xl border border-slate-200 bg-white shadow-xs dark:border-slate-700 dark:bg-slate-900/60 @xl/list:block">
      <table className="w-full table-fixed border-collapse text-left text-[13px] leading-5">
        <caption className="sr-only">Your apps</caption>
        <thead className={cn(
          '[&_th:first-child]:rounded-tl-xl [&_th:last-child]:rounded-tr-xl bg-slate-100 text-xs text-slate-600 shadow-[0_1px_0_var(--color-slate-200)] dark:bg-slate-800 dark:text-slate-300 dark:shadow-[0_1px_0_var(--color-slate-700)]',
          'sticky top-[calc(var(--fl-workspace-header-h,4rem)+var(--fl-nav-top,0px)+var(--fl-system-top,0px)+var(--fl-demo-banner-h,0px))] z-10',
        )}>
          <tr>
            {heading('name', 'App', 'pl-4')}
            <th scope="col" className="hidden w-[128px] px-2 font-semibold @4xl/list:table-cell">App type</th>
            {heading('status', 'Status', 'w-[100px]')}
            <th scope="col" className="hidden w-32 px-2 font-semibold @5xl/list:table-cell">Access</th>
            <th scope="col" className="hidden w-[148px] px-2 font-semibold @3xl/list:table-cell">Data</th>
            {heading('changed', 'Changed', 'w-[96px]')}
            {/* As wide as its places: each is 32px, 2px apart, in a cell with 8px either side. */}
            <th scope="col" style={{ width: Math.max(1, kept) * 34 + 14 }} className="px-2 pr-4 text-right font-semibold">Actions</th>
          </tr>
        </thead>
        <tbody>
          {listed.map(([app, f]) => {
            return <tr key={app.id} className="border-b border-slate-100 last:border-b-0 focus-within:bg-primary-50/60 hover:bg-slate-50 dark:border-slate-800 dark:focus-within:bg-primary-400/5 dark:hover:bg-white/[0.035]">
              <th scope="row" className="pl-3 pr-2 py-3 font-normal">
                <div className="flex min-w-0 items-center gap-2.5">
                  {stars && <StarApp app={app} stars={stars} className="-mx-1" />}
                  <AppTile app={app} size="sm" />
                  <div className="min-w-0 flex-1">
                    <Link to={f.to} title={packNames[app.id] ? `${app.name} · ${packNames[app.id]}` : app.name} aria-description={packNames[app.id]} className="block rounded text-sm [overflow-wrap:anywhere] font-semibold text-slate-900 hover:text-primary-700 focus-visible:outline-2 focus-visible:outline-primary-500 dark:text-white dark:hover:text-primary-300">{app.name}</Link>
                    <div className="flex items-center gap-2 text-[11px] leading-4 text-slate-600 dark:text-slate-400">
                      <span className="truncate font-mono" title={f.address}>{f.address}</span>
                      {packNames[app.id] && <span className="hidden min-w-0 flex-1 items-center gap-1 @6xl/list:flex" title={packNames[app.id]}>
                        <Package className="size-3 shrink-0" aria-hidden="true" />
                        <span className="truncate">{packNames[app.id]}</span>
                      </span>}
                    </div>
                  </div>
                </div>
              </th>
              <td className="hidden px-2 text-slate-600 dark:text-slate-300 @4xl/list:table-cell">
                <span className="flex items-center gap-1.5">
                  {f.web ? <Globe className="size-3.5 shrink-0 text-primary-600 dark:text-primary-300" aria-hidden="true" /> : <FileText className="size-3.5 shrink-0 text-sky-700 dark:text-sky-300" aria-hidden="true" />}
                  {f.kind}
                </span>
              </td>
              <td className="px-2">{statusBadge(f)}</td>
              <td className="hidden px-2 text-slate-700 dark:text-slate-300 @5xl/list:table-cell">{f.who || '—'}</td>
              <td className="hidden break-words px-2 text-slate-700 dark:text-slate-300 @3xl/list:table-cell">{f.holds || <span aria-label="Data unavailable">—</span>}</td>
              <td className="px-2 text-slate-600 tabular-nums dark:text-slate-400" title={parseServerDate(app.updatedAt).toLocaleString()}>{formatRelativeTime(app.updatedAt)}</td>
              <td className="py-0.5 pl-2 pr-2 text-right"><span className="inline-flex items-center justify-end gap-0.5">{actions(app, f, small, places)}</span></td>
            </tr>;
          })}
        </tbody>
      </table>
      {foot !== null && <div className="border-t border-slate-200 px-3 py-1.5 text-xs text-slate-500 dark:border-slate-700 dark:text-slate-400">{foot}</div>}
    </div>
  </div>;
}

const small = 'inline-flex h-8 w-8 items-center justify-center rounded-md text-slate-500 focus-visible:outline-2 focus-visible:outline-primary-500 hover:bg-slate-100 hover:text-primary-700 dark:text-slate-400 dark:hover:bg-white/5 dark:hover:text-primary-300';
const touch = 'inline-flex h-11 w-11 items-center justify-center rounded-lg text-slate-500 hover:bg-slate-100 hover:text-primary-700 dark:text-slate-400 dark:hover:bg-white/5 dark:hover:text-primary-300';
