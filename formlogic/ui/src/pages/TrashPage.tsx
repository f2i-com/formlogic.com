import { useCallback, useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Header } from '../components/layout/Header';
import { PageBody } from '../components/layout/PageBody';
import { Button } from '../components/ui/Button';
import { Spinner } from '../components/ui/Spinner';
import { ConfirmDialog } from '../components/ui/ConfirmDialog';
import { LoadFailure } from '../components/ui/LoadFailure';
import { toast } from '../stores/toastStore';
import { useAppStore } from '../stores/appStore';
import { useAuthStore } from '../stores/authStore';
import { useFormStore } from '../stores/formStore';
import { useAdminActing, useResourcePaths } from '../components/admin/AdminActingContext';
import { useDocumentTitle } from '../hooks/useDocumentTitle';
import { api } from '../lib/api';
import { appClickPath } from '../lib/appNavigation';
import { deferEffect } from '../lib/deferredEffect';
import { mapConcurrent } from '../lib/mapConcurrent';
import type { AccountBackupImportResult, TrashItem } from '../lib/api';
import { useAccountTimezone, formatDateTimeInZone } from '../lib/timezone';
import { cn, parseServerDate } from '../lib/utils';
import { LIST_BODY, LIST_BOX, LIST_CELL, LIST_HEAD, LIST_LABEL, LIST_ROW, LIST_TABLE, LIST_TH } from '../components/ui/listLook';
import { ChevronRight, FileText, LayoutGrid, Workflow, RotateCcw, Trash2, Recycle, Search } from 'lucide-react';

const KIND_META: Record<TrashItem['kind'], { label: string; icon: typeof FileText; iconColor: string }> = {
  form: { label: 'Form', icon: FileText, iconColor: 'text-primary-600 dark:text-primary-400' },
  app: { label: 'App', icon: LayoutGrid, iconColor: 'text-emerald-600 dark:text-emerald-400' },
  flow: { label: 'Flow', icon: Workflow, iconColor: 'text-amber-600 dark:text-amber-400' },
};
// When it was deleted joins the table once the name's column has room beside it; a card shows it.
const WHEN_WIDER = '@xl/list:hidden @2xl/list:table-cell';

/** What the item is: a form, an app or a flow, as its icon and the word. */
function Kind({ kind, className }: { kind: TrashItem['kind']; className?: string }) {
  const meta = KIND_META[kind] ?? KIND_META.form;
  const Icon = meta.icon;
  return (
    <span className={cn('inline-flex items-center gap-1.5 whitespace-nowrap text-xs font-medium text-gray-700 dark:text-slate-300', className)}>
      <Icon className={cn('h-3.5 w-3.5 flex-none', meta.iconColor)} aria-hidden="true" />{meta.label}
    </span>
  );
}

/** "Nov 12, 8:51 AM": the day and the minute, for a column. Nothing here is older than 30 days,
    so the year is left to the full time, which the cell gives on hover. */
function shortWhen(value: string, tz: string): string {
  const date = parseServerDate(value);
  if (isNaN(date.getTime())) return value;
  const options: Intl.DateTimeFormatOptions = { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' };
  try {
    return new Intl.DateTimeFormat(undefined, { ...options, timeZone: tz }).format(date);
  } catch {
    return new Intl.DateTimeFormat(undefined, { ...options, timeZone: 'UTC' }).format(date);
  }
}

function formatSize(bytes: number): string {
  if (bytes >= 1024 * 1024) return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
  if (bytes >= 1024) return `${(bytes / 1024).toFixed(0)} KB`;
  return `${bytes} B`;
}

/** What the snapshot holds, from the zip manifest counts captured at delete time. */
function contentsLine(item: TrashItem): string {
  const c = item.meta?.counts;
  const parts: string[] = [];
  if (item.kind === 'form') {
    parts.push(`${(c?.responses ?? 0).toLocaleString()} record${c?.responses === 1 ? '' : 's'}`);
    if (c?.files) parts.push(`${c.files} file${c.files === 1 ? '' : 's'}`);
  } else if (item.kind === 'app') {
    if (item.meta?.slug) parts.push(`/${item.meta.slug}`);
    if (c?.flows) parts.push(`${c.flows} flow${c.flows === 1 ? '' : 's'}`);
    if (c?.bindings) parts.push(`${c.bindings} binding${c.bindings === 1 ? '' : 's'}`);
  } else {
    parts.push(item.meta?.appId ? 'app flow' : 'workspace flow');
    if (c?.bindings) parts.push(`${c.bindings} binding${c.bindings === 1 ? '' : 's'}`);
  }
  parts.push(formatSize(item.sizeBytes));
  return parts.join(' · ');
}

/**
 * The recycle bin (routed page): deleted forms/apps/flows stay restorable for
 * 30 days. Restore keeps the ORIGINAL ids when still free (a true undelete —
 * links from surviving forms reconnect) and consumes the item. Also reachable
 * for platform admins under /admin/users/:userId/trash via the acting-as
 * mirror — the api layer rewrites the calls automatically.
 */
export function TrashPage() {
  useDocumentTitle('Recycle bin');
  const tz = useAccountTimezone();
  const navigate = useNavigate();
  const acting = useAdminActing();
  const paths = useResourcePaths();
  const [items, setItems] = useState<TrashItem[] | null>(null);
  const [query, setQuery] = useState('');
  const [kind, setKind] = useState('all');
  const [sort, setSort] = useState('recent');
  const matches = (items ?? []).filter(item =>
    (kind === 'all' || item.kind === kind) &&
    [item.name, item.meta?.slug].some(text => text?.toLowerCase().includes(query.trim().toLowerCase()))
  );
  if (sort === 'expiring') matches.sort((a, b) => a.daysRemaining - b.daysRemaining);
  const [error, setError] = useState<string | null>(null);
  const [busyId, setBusyId] = useState<string | null>(null);
  const [purgeTarget, setPurgeTarget] = useState<TrashItem | null>(null);
  const [isPurging, setIsPurging] = useState(false);
  const [confirmEmpty, setConfirmEmpty] = useState(false);
  // How far emptying the bin has got; null when it is not being emptied.
  const [emptied, setEmptied] = useState<{ done: number; of: number } | null>(null);
  // One that is being restored right now is not in the way, and its snapshot is in use.
  const purgeable = (items ?? []).filter((item) => item.status !== 'restoring');

  const load = useCallback(async () => {
    setError(null);
    const res = await api.listTrash();
    if (res.error || !res.data) {
      setError(res.error || 'Could not load the recycle bin');
      return;
    }
    setError(null);
    setItems(res.data.items);
  }, []);

  useEffect(() => deferEffect(() => { void load(); }), [load]);

  /** Opens what was just restored. A flow is not named in the answer, so there is no link for one. */
  const openRestored = (item: TrashItem, restored: AccountBackupImportResult) => {
    const form = item.kind === 'form' ? restored.forms[0] : undefined;
    const app = item.kind === 'app' ? restored.apps[0] : undefined;
    if (form) return { label: 'Open form', onClick: () => { navigate(paths.builder(form.id)); } };
    if (!app) return undefined;
    return {
      label: 'Open app',
      onClick: () => {
        const held = useAppStore.getState().apps.find((a) => a.id === app.id);
        navigate(acting ? paths.appSub(app.id, 'settings') : held ? appClickPath(held, useAuthStore.getState().user?.id) : `/apps/${app.id}/studio`);
      },
    };
  };

  const handleRestore = async (item: TrashItem) => {
    setBusyId(item.id);
    try {
      const res = await api.restoreTrashItem(item.id);
      if (res.error || !res.data) {
        toast.error('Restore failed', res.error || 'Please try again');
        return;
      }
      const r = res.data.restored;
      const bits: string[] = [];
      if (r.apps.length) bits.push(`${r.apps.length} app${r.apps.length === 1 ? '' : 's'}`);
      if (r.forms.length) bits.push(`${r.forms.length} form${r.forms.length === 1 ? '' : 's'}`);
      if (r.flows) bits.push(`${r.flows} flow${r.flows === 1 ? '' : 's'}`);
      if (r.responses) bits.push(`${r.responses.toLocaleString()} record${r.responses === 1 ? '' : 's'}`);
      toast.success(`Restored “${item.name}”`, bits.length ? `Back in place: ${bits.join(', ')}.` : undefined, { action: openRestored(item, r) });
      for (const w of r.warnings ?? []) toast.warning('Restore note', w);
      await Promise.all([
        load(),
        // Forms, Home and the sidebar show what these hold, which was read before the restore. An
        // administrator's own lists are not the ones that changed.
        ...(acting ? [] : [useFormStore.getState().refreshForms(), useAppStore.getState().fetchApps(true)]),
      ]);
    } finally {
      setBusyId(null);
    }
  };

  const handlePurge = async () => {
    if (!purgeTarget) return;
    setIsPurging(true);
    try {
      const res = await api.purgeTrashItem(purgeTarget.id);
      if (res.error) {
        toast.error('Could not delete', res.error);
        return;
      }
      if (res.data?.recordsKept) toast.info(`“${purgeTarget.name}” deleted, its records were kept`, res.data.message);
      else toast.success(`“${purgeTarget.name}” deleted forever`);
      setPurgeTarget(null);
      await load();
    } finally {
      setIsPurging(false);
    }
  };

  const handleEmpty = async () => {
    const all = purgeable;
    setEmptied({ done: 0, of: all.length });
    try {
      const results = await mapConcurrent(all, async (item) => {
        const res = await api.purgeTrashItem(item.id);
        setEmptied((now) => now && { ...now, done: now.done + 1 });
        // Not there any more (another tab, or its 30 days were up): gone is what was asked for.
        return { item, error: res.status === 404 ? undefined : res.error, recordsKept: res.data?.recordsKept === true };
      });
      const failed = results.filter((result) => result.error);
      const gone = all.length - failed.length;
      if (failed.length === 0) {
        const kept = results.filter((result) => result.recordsKept).length;
        toast.success('Recycle bin emptied', `${gone} item${gone === 1 ? '' : 's'} deleted forever.`
          + (kept > 0 ? ` The records of ${kept} form${kept === 1 ? '' : 's'} were kept in a table something else uses.` : ''));
      } else {
        const names = failed.slice(0, 3).map(({ item }) => `“${item.name}”`).join(', ') + (failed.length > 3 ? ` and ${failed.length - 3} more` : '');
        toast.error(
          gone === 0 ? 'Nothing was deleted' : `${gone} of ${all.length} items deleted`,
          `Still in the bin: ${names}. ${failed[0].error}`,
        );
      }
      await load();
    } finally {
      setEmptied(null);
      setConfirmEmpty(false);
    }
  };

  return (
    <div className="min-h-screen">
      <Header title="Recycle bin" />

      <PageBody>
        <div className="@container/list space-y-3">
          {/* "exactly where they were … whenever possible" promised more than the snapshot
              captures, and buried the exception in a hedge. The zip manifest's own
              `excluded` list (AccountBackupService::exportScoped) is the authority; name the
              entries an owner would otherwise have to rediscover by hand. They are a press
              away, so the list itself starts under one line. */}
          <div className="space-y-1 text-sm leading-6 text-slate-600 dark:text-slate-300">
            <p>
              Deleted forms, apps and flows stay here for 30 days. Restoring brings back their records, files,
              screens and automations.
            </p>
            <details className="group">
              <summary className="inline-flex cursor-pointer list-none items-center gap-1 text-sm font-medium text-primary-700 underline-offset-2 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 dark:text-primary-300 max-sm:min-h-11 [&::-webkit-details-marker]:hidden">
                <ChevronRight className="h-3.5 w-3.5 transition-transform group-open:rotate-90" aria-hidden="true" />What is not kept
              </summary>
              <p className="max-w-3xl pb-1 text-xs leading-5">
                After restoring, invite people again and reconfigure custom domains, API keys and webhook secrets.
              </p>
            </details>
          </div>

          {items === null && !error && (
            <div className="flex items-center gap-2.5 py-2 text-sm text-gray-500 dark:text-slate-400">
              <Spinner size="sm" /><span aria-hidden="true">Loading the recycle bin…</span>
            </div>
          )}

          {error && (
            <LoadFailure compact title="Couldn’t load the recycle bin" message={error} onRetry={() => void load()} />
          )}

          {/* Nothing deleted: one line where the list would be. */}
          {items !== null && items.length === 0 && !error && (
            <p className={cn(LIST_BOX, 'flex items-center gap-2 px-3 py-2.5 text-sm text-gray-500 dark:text-slate-400')}>
              <Recycle className="h-4 w-4 flex-none" aria-hidden="true" />The recycle bin is empty.
            </p>
          )}

          {items && items.length > 0 && (
            <div className="flex flex-wrap items-center gap-2">
              <div className="relative min-w-0 basis-full @2xl/list:max-w-sm @2xl/list:flex-1">
                <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-slate-500 dark:text-slate-400" aria-hidden="true" />
                <input type="search" aria-label="Search deleted items" placeholder="Search deleted items" value={query}
                  onChange={event => setQuery(event.target.value)}
                  className="h-11 w-full rounded-lg border border-slate-300 bg-white pr-3 pl-9 text-base text-slate-900 outline-none focus:ring-2 focus:ring-primary-500 sm:h-10 sm:text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-white" />
              </div>
              <select aria-label="Deleted item type" value={kind} onChange={event => setKind(event.target.value)}
                className="h-11 min-w-0 flex-1 rounded-lg border border-slate-300 bg-white px-2 text-sm text-slate-800 sm:h-10 @2xl/list:max-w-36 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200">
                <option value="all">All types</option>
                {Object.entries(KIND_META).map(([id, meta]) => <option key={id} value={id}>{meta.label}s</option>)}
              </select>
              <select aria-label="Sort deleted items" value={sort} onChange={event => setSort(event.target.value)}
                className="h-11 min-w-0 flex-1 rounded-lg border border-slate-300 bg-white px-2 text-sm text-slate-800 sm:h-10 @2xl/list:max-w-40 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200">
                <option value="recent">Newest first</option>
                <option value="expiring">Expiring first</option>
              </select>
              <Button
                size="sm"
                variant="ghost"
                className="ml-auto text-red-700 hover:bg-red-50 max-sm:min-h-11 dark:text-red-400 dark:hover:bg-red-500/10"
                onClick={() => setConfirmEmpty(true)}
                disabled={busyId !== null || purgeable.length === 0}
                leftIcon={<Trash2 className="h-4 w-4" />}
              >
                Empty bin
              </Button>
            </div>
          )}
          {items && items.length > 0 && !matches.length && (
            <div className={cn(LIST_BOX, 'flex flex-wrap items-center gap-3 p-4 text-sm text-slate-600 dark:text-slate-300')}>
              <p role="status">No deleted items match these filters.</p>
              <Button variant="secondary" size="sm" onClick={() => { setQuery(''); setKind('all'); }}>Clear filters</Button>
            </div>
          )}

          {/* Wide: a row per item, with what to do about it at the right. Narrow: the same rows
              as cards, the name on top and the buttons a finger tall underneath. */}
          {items !== null && matches.length > 0 && (
            <div className={LIST_BOX}>
              <table className={LIST_TABLE}>
                <caption className="sr-only">Deleted items</caption>
                <thead className={LIST_HEAD}>
                  <tr>
                    <th scope="col" className={cn(LIST_TH, 'w-20 pl-3')}>Type</th>
                    <th scope="col" className={LIST_TH}>Name</th>
                    <th scope="col" className={cn(LIST_TH, 'w-36', WHEN_WIDER)}>Deleted</th>
                    <th scope="col" className={cn(LIST_TH, 'w-28')}>Time left</th>
                    <th scope="col" className={cn(LIST_TH, 'w-[140px] pr-3 @3xl/list:w-[244px]')}><span className="sr-only">Actions</span></th>
                  </tr>
                </thead>
                <tbody className={LIST_BODY}>
                  {matches.map((item) => {
                    const expiresSoon = item.daysRemaining <= 5;
                    return (
                      <tr key={item.id} className={cn(LIST_ROW, 'grid grid-cols-2 gap-x-3 gap-y-1.5')}>
                        <td className={cn(LIST_CELL, 'hidden @xl/list:pl-3')}><Kind kind={item.kind} /></td>
                        <th scope="row" className={cn(LIST_CELL, 'col-span-2 font-normal @xl/list:py-2.5')}>
                          <span className="flex flex-wrap items-center gap-x-2">
                            <span className="font-semibold text-gray-900 [overflow-wrap:anywhere] dark:text-white max-sm:text-[15px]">{item.name}</span>
                            {/* A card has no "What" column: the kind stands beside the name. */}
                            <Kind kind={item.kind} className="@xl/list:hidden" />
                          </span>
                          <span className="block text-xs leading-4 text-gray-500 [overflow-wrap:anywhere] dark:text-slate-400">{contentsLine(item)}</span>
                        </th>
                        <td className={cn(LIST_CELL, 'whitespace-nowrap tabular-nums text-gray-600 dark:text-slate-300', WHEN_WIDER)} title={formatDateTimeInZone(item.deletedAt, tz)}>
                          <span className={LIST_LABEL}>Deleted</span>{shortWhen(item.deletedAt, tz)}
                        </td>
                        <td className={cn(LIST_CELL, 'whitespace-nowrap tabular-nums', expiresSoon ? 'font-semibold text-amber-800 dark:text-amber-300' : 'text-gray-600 dark:text-slate-300')}>
                          <span className={LIST_LABEL}>Time left</span>
                          {item.daysRemaining === 0 ? 'Expires today' : `${item.daysRemaining} day${item.daysRemaining === 1 ? '' : 's'}`}
                        </td>
                        <td className={cn(LIST_CELL, 'col-span-2 @xl/list:py-0.5 @xl/list:pr-2 @xl/list:text-right')}>
                          <span className="flex items-center gap-2 @xl/list:inline-flex">
                            {/* Quiet buttons: a row of solid ones down a long list shouts. */}
                            <Button
                              size="sm"
                              variant="secondary"
                              onClick={() => void handleRestore(item)}
                              isLoading={busyId === item.id}
                              disabled={busyId !== null || item.status === 'restoring'}
                              leftIcon={<RotateCcw className="h-4 w-4 text-primary-600 dark:text-primary-400" />}
                            >
                              Restore
                            </Button>
                            {/* Its words give way to the name's column in a narrow table; the bin says what it does. */}
                            <Button
                              size="sm"
                              variant="ghost"
                              className="hover:bg-red-50 hover:text-red-600 dark:hover:bg-red-500/10 dark:hover:text-red-400"
                              title="Delete forever"
                              onClick={() => setPurgeTarget(item)}
                              disabled={busyId !== null || item.status === 'restoring'}
                              leftIcon={<Trash2 className="h-4 w-4" />}
                            >
                              <span className="@xl/list:sr-only @3xl/list:not-sr-only">Delete forever</span>
                            </Button>
                          </span>
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
              <p role="status" className="border-t border-gray-200 px-3 py-2 text-xs text-slate-600 dark:border-slate-700 dark:text-slate-400">
                {matches.length < items.length && matches.length.toLocaleString() + ' of '}{items.length.toLocaleString()} item{items.length === 1 ? '' : 's'}
              </p>
            </div>
          )}
        </div>
      </PageBody>

      <ConfirmDialog
        isOpen={purgeTarget !== null}
        onClose={() => { if (!isPurging) setPurgeTarget(null); }}
        onConfirm={() => void handlePurge()}
        title="Delete forever?"
        message={purgeTarget ? `“${purgeTarget.name}” and its snapshot will be permanently deleted. This can't be undone.` : ''}
        confirmLabel="Delete forever"
        variant="danger"
        isLoading={isPurging}
      />

      {/* The whole bin, whatever the search or the type filter shows of it, so the number says so. */}
      <ConfirmDialog
        isOpen={confirmEmpty}
        onClose={() => { if (!emptied) setConfirmEmpty(false); }}
        onConfirm={() => void handleEmpty()}
        title="Empty the recycle bin?"
        message={`${purgeable.length === 1 ? 'The one item in the bin' : `All ${purgeable.length} items in the bin`} will be permanently deleted, with the records and files kept in ${purgeable.length === 1 ? 'it' : 'them'}${matches.length < (items?.length ?? 0) ? ', including the ones your filters hide' : ''}. This can't be undone.`}
        confirmLabel="Delete everything"
        variant="danger"
        isLoading={emptied !== null}
      >
        {emptied && <p role="status" className="text-sm tabular-nums text-gray-500 dark:text-slate-400">Deleted {emptied.done} of {emptied.of}…</p>}
      </ConfirmDialog>
    </div>
  );
}
