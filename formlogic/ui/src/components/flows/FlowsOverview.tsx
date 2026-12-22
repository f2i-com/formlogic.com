// FormLogic Flows workspace — the "Existing flows" section of /flows (no flow open).
//
// The flows as one table (cards on a phone): where each lives, what starts it, how its last run
// went and whether it is on, with its actions at the row's right. Under it, the latest runs and
// the two connections flows can use (OAIY Desktop, AI services).
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Copy, History, Laptop, Loader2, Pencil, Plus, RefreshCw, Search, Sparkles, Trash2, Workflow, X } from 'lucide-react';
import { listProviders } from '../../client-runtime/flows/aiProviders';
import { getOaiyStatus, subscribeOaiyStatus } from '../../client-runtime/oaiy/oaiyDetection';
import { isOaiyPaired, subscribeOaiyPaired } from '../../client-runtime/oaiy/oaiyRuntime';
import { api } from '../../lib/api';
import { cn } from '../../lib/utils';
import { useAuthStore } from '../../stores/authStore';
import { Button } from '../ui/Button';
import { Panel } from '../ui/Panel';
import { Switch } from '../ui/Switch';
import { HELP, LIST_BODY, LIST_BOX, LIST_CELL, LIST_HEAD, LIST_LABEL, LIST_ROW, LIST_TABLE, LIST_TH, ROW_BOX } from '../ui/listLook';
import { DEFAULT_FLOW_VIEW, FLOWS_PER_PAGE, flowSearch, indexFlowRuns, pageOf, triggerSummary, type FlowListView } from './flowListFacts';
import { flowEventLabel } from './flowEventCatalog';
import { formatAbsoluteTimeTitle, formatRelativeTime } from './relativeTime';
import { statusChipStyle } from './runHistoryChip';
import { type FlowStarterTemplate } from './starterTemplates';
import {
  describeFlowsLastSeen,
  type FlowsDesktopPresence,
} from './useFlowsDesktopPresence';
import type { AppListItem } from '../../types/app';
import type { FlowBinding, FlowDefinition, FlowRunLog } from '../../types/flows';

/** A library group: the workspace (app null) or a specific app, plus its flows. */
export interface FlowGroup {
  app: AppListItem | null;
  flows: FlowDefinition[];
}

interface FlowsOverviewProps {
  groups: FlowGroup[];
  view: FlowListView;
  onViewChange: (view: FlowListView) => void;
  desktopPresence: FlowsDesktopPresence;
  availableConnectorIds?: readonly string[];
  onNewFlow: (template?: FlowStarterTemplate) => void;
  /** Open a flow in the full-page editor. */
  onOpenFlow: (flowId: string) => void;
  /** Open a flow with its run history panel showing (a row's last run, the recent runs). */
  onOpenRunFlow: (flowId: string) => void;
  onOpenAiServices: () => void;
  onDuplicate: (flow: FlowDefinition) => void;
  onRename: (flow: FlowDefinition, name: string) => void;
  /** Opens the enable/disable confirm for this flow (the actual toggle happens on confirm). */
  onRequestToggleEnabled: (flow: FlowDefinition) => void;
  onDelete: (flow: FlowDefinition) => void;
  /** The triggers of the flows read so far, by flow id; a flow not in it has not been read yet. */
  triggersByFlowId?: Readonly<Record<string, FlowBinding[] | undefined>>;
  /** Why a flow's triggers could not be read, by flow id. */
  triggerErrorsByFlowId?: Readonly<Record<string, string | null | undefined>>;
  /** The rows on screen: the page reads the triggers of those it has not read yet. */
  onNeedTriggers?: (flows: FlowDefinition[]) => void;
  /** The owner's forms, to name the form a trigger listens to. */
  forms?: readonly { id: string; title: string }[];
}

/** How many of the newest runs are read to say when each flow last ran; the panel shows the first few. */
const RUNS_READ = 50;
const RECENT_RUNS_SHOWN = 6;

function RunStatusChip({ run }: { run: FlowRunLog }) {
  const { cls, label } = statusChipStyle(run);
  return <span className={`inline-block flex-none rounded-full border px-2 py-0.5 text-[11px] font-medium leading-4 ${cls}`}>{label}</span>;
}

export function FlowsOverview({
  groups, view, onViewChange, desktopPresence, onNewFlow, onOpenFlow, onOpenRunFlow, onOpenAiServices,
  onDuplicate, onRename, onRequestToggleEnabled, onDelete,
  triggersByFlowId, triggerErrorsByFlowId, onNeedTriggers, forms,
}: FlowsOverviewProps) {
  const flows = useMemo(() => groups.flatMap((group) => group.flows), [groups]);
  const [runs, setRuns] = useState<FlowRunLog[] | null>(null);
  // Every run there is was read: a flow without one among them has never run.
  const [runsComplete, setRunsComplete] = useState(false);
  const [runsError, setRunsError] = useState<string | null>(null);
  const [loadingRuns, setLoadingRuns] = useState(false);
  const userId = useAuthStore((state) => state.user?.id);
  const [providerCount, setProviderCount] = useState(() => listProviders(userId).length);
  const { lastByFlow, flowByRun } = useMemo(() => indexFlowRuns(runs ?? [], flows), [runs, flows]);

  const loadRuns = useCallback(async () => {
    setLoadingRuns(true);
    setRunsError(null);
    const res = await api.listMyFlowRuns({ limit: RUNS_READ });
    setLoadingRuns(false);
    if (res.error || !res.data) {
      setRunsError(typeof res.error === 'string' ? res.error : 'Could not load recent runs');
      setRuns([]);
      setRunsComplete(false);
      return;
    }
    setRuns(res.data.runs);
    setRunsComplete(typeof res.data.total === 'number' ? res.data.total <= res.data.runs.length : res.data.runs.length < RUNS_READ);
  }, []);

  useEffect(() => {
    // Leading await: the load (and its setStates) runs after the effect body returns
    // (react-hooks/set-state-in-effect convention).
    let cancelled = false;
    void (async () => {
      await Promise.resolve();
      if (!cancelled) await loadRuns();
    })();
    return () => { cancelled = true; };
  }, [loadRuns]);

  // A tab left open (e.g. overnight test calls) showed a stale list until the manual
  // Refresh — refetch whenever the tab becomes visible again.
  useEffect(() => {
    const onVisible = () => {
      if (document.visibilityState === 'visible') void loadRuns();
    };
    document.addEventListener('visibilitychange', onVisible);
    return () => document.removeEventListener('visibilitychange', onVisible);
  }, [loadRuns]);

  useEffect(() => {
    const refresh = () => setProviderCount(listProviders(userId).length);
    refresh();
    window.addEventListener('formlogic:ai-services-changed', refresh);
    window.addEventListener('storage', refresh);
    return () => {
      window.removeEventListener('formlogic:ai-services-changed', refresh);
      window.removeEventListener('storage', refresh);
    };
  }, [userId]);

  const recent = (runs ?? []).slice(0, RECENT_RUNS_SHOWN);

  return (
    // @container/list: the table follows the room the list really has (the sidebar and a docked
    // chat take their share of the window), not the screen's width.
    <div className="@container/list min-w-0 w-full">
      {flows.length === 0 ? (
        <div className={cn(LIST_BOX, 'flex flex-wrap items-center gap-x-3 gap-y-2 px-3 py-2.5 text-sm text-gray-500 dark:text-slate-400')}>
          <Workflow className="h-4 w-4 flex-none" aria-hidden="true" />
          <p className="min-w-0 flex-1">No flows yet. Create one from a blank canvas or from a starting point.</p>
          <Button size="sm" onClick={() => onNewFlow()} leftIcon={<Plus className="h-4 w-4" />}>
            New flow
          </Button>
        </div>
      ) : (
        <FlowList
          groups={groups}
          view={view}
          onViewChange={onViewChange}
          runs={runs}
          runsError={runsError}
          runsComplete={runsComplete}
          lastRuns={lastByFlow}
          triggersByFlowId={triggersByFlowId}
          triggerErrorsByFlowId={triggerErrorsByFlowId}
          onNeedTriggers={onNeedTriggers}
          forms={forms}
          onOpenFlow={onOpenFlow}
          onOpenRunFlow={onOpenRunFlow}
          onDuplicate={onDuplicate}
          onRename={onRename}
          onRequestToggleEnabled={onRequestToggleEnabled}
          onDelete={onDelete}
        />
      )}

      {/* What happened lately and what flows can reach, as panels beside each other; the last
          one stays clear of the chat button fixed at the window's corner. */}
      <div className="mt-4 grid items-start gap-4 pb-12 lg:grid-cols-2 2xl:grid-cols-3">
        <Panel
          title="Recent runs"
          icon={<History className="h-4 w-4" />}
          description="The latest runs of every flow, newest first."
          actions={(
            <Button variant="ghost" size="sm" onClick={loadRuns} isLoading={loadingRuns} disabled={loadingRuns} aria-label="Refresh recent runs" title="Refresh">
              <RefreshCw className="h-3.5 w-3.5" />
            </Button>
          )}
        >
          {runs === null || loadingRuns ? (
            <p className={cn(HELP, 'flex items-center gap-2')}>
              <Loader2 className="h-3.5 w-3.5 animate-spin" />
              Loading recent runs...
            </p>
          ) : runsError ? (
            <p className="text-xs leading-5 text-red-600 dark:text-red-400">{runsError}</p>
          ) : recent.length === 0 ? (
            <p className={HELP}>No flow runs yet. Test runs and event-triggered runs will appear here.</p>
          ) : (
            <div className={ROW_BOX}>
              {recent.map((run) => {
                const flow = flowByRun.get(run.runId);
                const where = flow?.appId ? groups.find(({ app }) => app?.id === flow.appId)?.app?.name : 'Workspace';
                const when = run.startedAt ?? run.createdAt;
                return (
                  <button
                    key={run.runId}
                    type="button"
                    disabled={!flow}
                    onClick={() => { if (flow) onOpenRunFlow(flow.id); }}
                    className={cn(
                      'flex w-full flex-col gap-0.5 px-3 py-1.5 text-left focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary-500/50 max-sm:py-2.5',
                      flow ? 'cursor-pointer hover:bg-gray-50 dark:hover:bg-white/[0.03]' : 'cursor-default',
                    )}
                  >
                    <span className="flex min-w-0 items-center justify-between gap-2">
                      <span className="min-w-0 truncate text-[13px] font-medium text-gray-800 dark:text-slate-200">
                        {flow?.name ?? run.flow ?? run.flowDefinitionId ?? 'Unknown flow'}
                      </span>
                      <RunStatusChip run={run} />
                    </span>
                    <span className="flex min-w-0 items-center justify-between gap-2">
                      <span className="min-w-0 truncate text-xs text-gray-500 dark:text-slate-400">
                        {flow ? where : 'Flow unavailable'}{run.triggerEvent && ` · ${flowEventLabel(run.triggerEvent)}`}
                      </span>
                      <span className="flex-none text-[11px] tabular-nums text-gray-500 dark:text-slate-400" title={formatAbsoluteTimeTitle(when)}>
                        {formatRelativeTime(when)}
                      </span>
                    </span>
                  </button>
                );
              })}
            </div>
          )}
        </Panel>
        <DesktopStatusPanel presence={desktopPresence} />
        <AiServicesStatusPanel providerCount={providerCount} presence={desktopPresence} onOpen={onOpenAiServices} />
      </div>
    </div>
  );
}

// ---------------------------------------------------------------------------
// The table of flows (search + location filter + per-flow actions)
// ---------------------------------------------------------------------------

// Where a flow lives has a column of its own once the table has room; before that the name's
// cell says it. Keep the last run visible even on a small tablet.
const WHERE_COLUMN = '@xl/list:hidden @5xl/list:table-cell';
const ROW_ACTION = 'inline-flex h-8 w-8 flex-none cursor-pointer items-center justify-center rounded-md text-gray-500 hover:bg-gray-100 hover:text-primary-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 dark:text-slate-400 dark:hover:bg-white/5 dark:hover:text-primary-300 @max-xl/list:h-11 @max-xl/list:w-11';

function FlowList({
  groups, view, onViewChange, runs, runsError, runsComplete, lastRuns, triggersByFlowId, triggerErrorsByFlowId, onNeedTriggers, forms,
  onOpenFlow, onOpenRunFlow, onDuplicate, onRename, onRequestToggleEnabled, onDelete,
}: {
  groups: FlowGroup[];
  view: FlowListView;
  onViewChange: (view: FlowListView) => void;
  runs: FlowRunLog[] | null;
  runsError: string | null;
  runsComplete: boolean;
  lastRuns: Map<string, FlowRunLog>;
  triggersByFlowId?: Readonly<Record<string, FlowBinding[] | undefined>>;
  triggerErrorsByFlowId?: Readonly<Record<string, string | null | undefined>>;
  onNeedTriggers?: (flows: FlowDefinition[]) => void;
  forms?: readonly { id: string; title: string }[];
  onOpenFlow: (flowId: string) => void;
  onOpenRunFlow: (flowId: string) => void;
  onDuplicate: (flow: FlowDefinition) => void;
  onRename: (flow: FlowDefinition, name: string) => void;
  onRequestToggleEnabled: (flow: FlowDefinition) => void;
  onDelete: (flow: FlowDefinition) => void;
}) {
  const { query, scope, status, page } = view;
  const hasFilters = query !== '' || scope !== 'all' || status !== 'all';
  const searchInput = useRef<HTMLInputElement>(null);
  const change = (patch: Partial<FlowListView>) => onViewChange({ ...view, page: 1, focusId: undefined, ...patch });
  const clear = () => {
    onViewChange(DEFAULT_FLOW_VIEW);
    searchInput.current?.focus();
  };
  const listTop = useRef<HTMLDivElement>(null);
  const changePage = (page: number) => {
    change({ page, focusId: matching[(page - 1) * FLOWS_PER_PAGE]?.flow.id });
    // On a phone the pagination is several screens down. Start the new page at its first row.
    listTop.current?.scrollIntoView({ block: 'start' });
  };
  // One flat list in the order the groups came (the workspace's flows, then each app's): the
  // "Lives in" column says where a flow is, so no group headings stand between the rows.
  const rows = useMemo(() => groups
    .filter((group) => scope === 'all' || (scope === 'workspace' ? group.app === null : group.app?.id === scope))
    .flatMap((group) => group.flows.map((flow) => ({ flow, where: group.app ? group.app.name : 'Workspace' }))), [groups, scope]);
  const results = useMemo(() => query.trim() ? rows.filter(flowSearch(query)) : rows, [rows, query]);
  const enabled = results.filter(({ flow }) => flow.enabled).length;
  const matching = status === 'all' ? results : results.filter(({ flow }) => flow.enabled === (status === 'enabled'));
  const statuses = [
    { value: 'all', label: 'All', count: results.length },
    { value: 'enabled', label: 'Enabled', count: enabled },
    { value: 'disabled', label: 'Disabled', count: results.length - enabled },
  ] as const;
  const shown = pageOf(matching, page, FLOWS_PER_PAGE);
  const formTitles = useMemo(() => new Map((forms ?? []).map((form) => [form.id, form.title])), [forms]);

  // The rows on screen ask for their triggers; the page reads each flow's once and keeps them.
  const shownIds = shown.rows.map(({ flow }) => flow.id).join(' ');
  const needTriggers = useRef(onNeedTriggers);
  useEffect(() => { needTriggers.current = onNeedTriggers; });
  const shownFlows = useRef<FlowDefinition[]>([]);
  useEffect(() => { shownFlows.current = shown.rows.map(({ flow }) => flow); });
  useEffect(() => {
    if (shownIds !== '') needTriggers.current?.(shownFlows.current);
  }, [shownIds]);

  return (
    <div className="space-y-3 scroll-mt-3" ref={listTop}>
      <div className="flex flex-wrap items-center gap-2">
        <div className="relative min-w-0 basis-full @lg/list:flex-1 @4xl/list:max-w-md">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" aria-hidden="true" />
          <input
            ref={searchInput}
            value={query}
            onChange={(e) => change({ query: e.target.value })}
            onKeyDown={(event) => {
              if (event.nativeEvent.isComposing) return;
              if (event.key === 'Escape' && query) change({ query: '' });
              if (event.key === 'Enter' && matching.length === 1) onOpenFlow(matching[0].flow.id);
            }}
            placeholder="Search flows or apps"
            aria-label="Search flows"
            className="h-10 w-full rounded-lg border border-gray-300 bg-white pl-9 pr-10 text-sm text-gray-900 focus:outline-none focus:ring-2 focus:ring-primary-500 max-sm:h-11 dark:border-slate-600 dark:bg-slate-800 dark:text-white"
          />
          {query && (
            <button type="button" aria-label="Clear search" onClick={() => { change({ query: '' }); searchInput.current?.focus(); }}
              className="absolute inset-y-0 right-0 grid w-10 cursor-pointer place-items-center rounded-lg text-gray-500 hover:text-gray-900 focus-visible:ring-2 focus-visible:ring-primary-500 dark:text-slate-400 dark:hover:text-white">
              <X className="h-4 w-4" aria-hidden="true" />
            </button>
          )}
        </div>
        {groups.length > 1 && (
          <select
            value={scope}
            onChange={(e) => change({ scope: e.target.value })}
            aria-label="Show flows from"
            className="h-10 min-w-0 max-w-full flex-1 cursor-pointer @lg/list:max-w-48 rounded-lg border border-gray-300 bg-white px-2.5 text-sm text-gray-700 focus:outline-none focus:ring-2 focus:ring-primary-500 max-sm:h-11 dark:border-slate-600 dark:bg-slate-800 dark:text-slate-300"
          >
            <option value="all">All locations</option>
            {groups.map((g) => (
              <option key={g.app?.id ?? 'workspace'} value={g.app?.id ?? 'workspace'}>
                {g.app ? g.app.name : 'Workspace'} · {g.flows.length}
              </option>
            ))}
          </select>
        )}
        <div role="group" aria-label="Flow status" className="order-last flex min-w-0 basis-full gap-1 rounded-xl border border-gray-200 bg-gray-100 p-1 @4xl/list:order-none @4xl/list:basis-auto dark:border-slate-700 dark:bg-slate-900">
          {statuses.map(({ value, label, count }) => (
            <button key={value} type="button" aria-pressed={status === value} onClick={() => change({ status: value })}
              className={cn('inline-flex min-h-7 min-w-0 flex-auto cursor-pointer items-center justify-center gap-1 rounded-lg px-1 text-xs font-semibold focus-visible:outline-2 focus-visible:outline-primary-500 max-sm:min-h-10 @sm/list:gap-2 @sm/list:px-3',
                status === value
                  ? 'bg-white text-primary-700 shadow-sm dark:bg-primary-500/20 dark:text-primary-200'
                  : 'text-gray-600 hover:bg-white/70 hover:text-gray-900 dark:text-slate-300 dark:hover:bg-white/5 dark:hover:text-white')}>
              {label}<span className={cn('rounded-md px-1 text-[11px] tabular-nums', status === value ? 'bg-primary-50 dark:bg-primary-500/20' : 'text-gray-600 dark:text-slate-400')}>{count}</span>
            </button>
          ))}
        </div>
        {hasFilters && (
          <Button variant="ghost" size="sm" onClick={clear}>Clear filters</Button>
        )}
      </div>

      <div className={LIST_BOX}>
        {matching.length === 0 ? (
          <div className="flex flex-col items-center gap-1.5 px-4 py-8 text-center text-sm text-slate-600 dark:text-slate-400">
            <Search className="mb-1 h-5 w-5" aria-hidden="true" />
            <p className="max-w-full font-semibold text-gray-900 [overflow-wrap:anywhere] dark:text-white">{rows.length === 0 ? 'No flows here yet.' : results.length === 0 ? `No flows match "${query.trim()}".` : 'No flows match this status.'}</p>
            <p>{results.length ? 'Choose All to see both enabled and disabled flows.' : 'Try a different name or clear the filters.'}</p>
          </div>
        ) : (
          <table className={LIST_TABLE}>
            <caption className="sr-only">Your flows</caption>
            <thead className={LIST_HEAD}>
              <tr>
                <th scope="col" className={cn(LIST_TH, 'pl-3')}>Flow</th>
                <th scope="col" className={cn(LIST_TH, 'w-40', WHERE_COLUMN)}>Lives in</th>
                <th scope="col" className={cn(LIST_TH, 'w-28 @2xl/list:w-32 @4xl/list:w-40 @5xl/list:w-48')}>Starts on</th>
                <th scope="col" className={cn(LIST_TH, 'w-28 @3xl/list:w-36')}>Last run</th>
                <th scope="col" className={cn(LIST_TH, 'w-[72px] @3xl/list:w-28')}>Status</th>
                <th scope="col" className={cn(LIST_TH, 'w-[152px] pr-3')}><span className="sr-only">Actions</span></th>
              </tr>
            </thead>
            <tbody className={LIST_BODY}>
              {shown.rows.map(({ flow, where }) => (
                <FlowRow
                  key={flow.id}
                  autoFocus={view.focusId === flow.id}
                  flow={flow}
                  where={where}
                  triggers={triggersByFlowId?.[flow.id]}
                  triggerError={triggerErrorsByFlowId?.[flow.id] ?? null}
                  formTitle={(id) => formTitles.get(id)}
                  lastRun={lastRuns.get(flow.id) ?? null}
                  runsRead={runs !== null}
                  runsError={runsError}
                  runsComplete={runsComplete}
                  onOpen={() => onOpenFlow(flow.id)}
                  onOpenRuns={() => onOpenRunFlow(flow.id)}
                  onDuplicate={() => onDuplicate(flow)}
                  onRename={(name) => onRename(flow, name)}
                  onRequestToggleEnabled={() => onRequestToggleEnabled(flow)}
                  onDelete={() => onDelete(flow)}
                />
              ))}
            </tbody>
          </table>
        )}
        <nav aria-label="Flow pages" className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1.5 border-t border-gray-200 px-3 py-1.5 md:pr-16 dark:border-slate-700">
          <p aria-live="polite" className="text-xs tabular-nums text-gray-500 dark:text-slate-400">
            {matching.length <= 1 ? (matching.length === 1 ? '1 flow' : '0 flows') : `${shown.from}–${shown.to} of ${matching.length} flows`}{shown.pages > 1 && ` · Page ${shown.page} of ${shown.pages}`}
          </p>
          {shown.pages > 1 && (
            <div className="flex gap-2">
              <Button size="sm" variant="outline" disabled={shown.page === 1} onClick={() => changePage(shown.page - 1)}>Previous</Button>
              <Button size="sm" variant="outline" disabled={shown.page === shown.pages} onClick={() => changePage(shown.page + 1)}>Next</Button>
            </div>
          )}
        </nav>
      </div>
    </div>
  );
}

function FlowRow({
  flow, where, autoFocus, triggers, triggerError, formTitle, lastRun, runsRead, runsError, runsComplete,
  onOpen, onOpenRuns, onDuplicate, onRename, onRequestToggleEnabled, onDelete,
}: {
  flow: FlowDefinition;
  autoFocus: boolean;
  /** "Workspace", or the name of the app the flow belongs to. */
  where: string;
  triggers: FlowBinding[] | undefined;
  triggerError: string | null;
  formTitle: (formId: string) => string | undefined;
  lastRun: FlowRunLog | null;
  runsRead: boolean;
  runsError: string | null;
  runsComplete: boolean;
  onOpen: () => void;
  onOpenRuns: () => void;
  onDuplicate: () => void;
  onRename: (name: string) => void;
  /** Opens the enable/disable confirm (the flow's current state decides the direction). */
  onRequestToggleEnabled: () => void;
  onDelete: () => void;
}) {
  const [renaming, setRenaming] = useState(false);
  const [name, setName] = useState(flow.name);

  // Commit exactly ONCE per rename (audit FL-27): Enter commits and unmounts the
  // input, whose trailing blur used to fire commitRename a second time.
  const renameCommittedRef = useRef(false);
  const commitRename = () => {
    if (renameCommittedRef.current) return;
    renameCommittedRef.current = true;
    setRenaming(false);
    onRename(name);
  };
  const cancelRename = () => {
    renameCommittedRef.current = true; // suppress the trailing blur commit too
    setRenaming(false);
    setName(flow.name);
  };

  const starts = triggers && !triggerError ? triggerSummary(triggers, formTitle) : null;
  const when = lastRun ? lastRun.startedAt ?? lastRun.createdAt : null;
  const label = `${flow.name} in ${where}`;

  return (
    // A card (no room for columns) is three short lines: the name and its switch, where it lives
    // and what starts it, its last run and the actions. The table ignores the card's placing.
    <tr className={cn(LIST_ROW, 'grid grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] items-start gap-x-3 gap-y-2')}>
      <th scope="row" className={cn(LIST_CELL, 'col-span-2 self-center font-normal @xl/list:py-2 @xl/list:pl-3')}>
        {renaming ? (
          <input
            autoFocus
            value={name}
            onChange={(e) => setName(e.target.value)}
            onBlur={commitRename}
            onKeyDown={(e) => { if (e.key === 'Enter') commitRename(); if (e.key === 'Escape') cancelRename(); }}
            aria-label="Flow name"
            className="h-8 w-full min-w-0 rounded-md border border-gray-300 bg-white px-2 text-sm text-gray-900 focus:outline-none focus:ring-2 focus:ring-primary-500 max-sm:h-11 dark:border-slate-600 dark:bg-slate-800 dark:text-white"
          />
        ) : (
          <button
            type="button"
            autoFocus={autoFocus}
            onClick={onOpen}
            aria-label={label}
            title={`${label}\n${flow.slug} · v${flow.version}${flow.description ? `\n${flow.description}` : ''}`}
            className="block min-h-11 w-full min-w-0 cursor-pointer rounded text-left font-semibold text-gray-900 hover:text-primary-700 focus-visible:outline-2 focus-visible:outline-primary-500 @xl/list:min-h-0 dark:text-white dark:hover:text-primary-300"
          >
            <span className="block text-sm [overflow-wrap:anywhere] @xl/list:truncate">{flow.name}</span>
            <span className="flex items-center gap-2 text-xs font-normal text-gray-500 dark:text-slate-400">
              <span className="truncate font-mono text-[11px] @xl/list:hidden @5xl/list:block">{flow.slug}</span>
              <span className="hidden truncate @xl/list:block @5xl/list:hidden">{where}</span>
              <span className="shrink-0 text-[11px]">v{flow.version}</span>
            </span>
          </button>
        )}
      </th>
      <td className={cn(LIST_CELL, 'truncate text-gray-700 dark:text-slate-300', WHERE_COLUMN)} title={where}>
        <span className={LIST_LABEL}>Lives in</span>{where}
      </td>
      {/* A read that failed is never shown as "No trigger": that would say nothing starts a flow
          that may well be running. */}
      <td className={cn(LIST_CELL, 'col-span-2 text-gray-700 [overflow-wrap:anywhere] dark:text-slate-300 @xl/list:truncate')} title={triggerError || starts?.detail || undefined}>
        <span className={LIST_LABEL}>Starts on</span>
        {triggerError
          ? <span className="text-gray-500 dark:text-slate-400">Could not load</span>
          : starts
            ? <span className={cn((starts.detail === '' || starts.allOff) && 'text-gray-500 dark:text-slate-400')}>{starts.text}</span>
            : <span className="text-gray-500 dark:text-slate-400" aria-label="Loading">…</span>}
      </td>
      <td className={cn(LIST_CELL, lastRun && '@max-xs/list:col-span-3')}>
        <span className={LIST_LABEL}>Last run</span>
        {lastRun ? (
          <button
            type="button"
            onClick={onOpenRuns}
            title={`${formatAbsoluteTimeTitle(when) ?? ''} · open the run history`}
            className="inline-flex max-w-full cursor-pointer flex-col items-start rounded text-left focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 max-sm:min-h-11 @max-xs/list:flex-row @max-xs/list:items-center @max-xs/list:gap-2"
          >
            <RunStatusChip run={lastRun} />
            <span className="max-w-full truncate text-xs tabular-nums text-gray-600 dark:text-slate-300">{formatRelativeTime(when)}</span>
          </button>
        ) : !runsRead ? (
          <span className="text-gray-500 dark:text-slate-400" aria-label="Loading">…</span>
        ) : runsError ? (
          <span className="text-gray-500 dark:text-slate-400" title={runsError}>Could not load</span>
        ) : runsComplete ? (
          <span className="text-gray-500 dark:text-slate-400">Never</span>
        ) : (
          <span className="text-gray-500 dark:text-slate-400" title={`Not among the latest ${RUNS_READ} runs. The run history has every run.`}>No recent run</span>
        )}
      </td>
      {/* One glance says whether the flow runs; pressing asks first (disabling stops real work).
          On a card the switch stands at the name's right and needs no heading. */}
      <td className={cn(LIST_CELL, 'col-start-3 row-start-1 self-center')}>
        <div className="flex flex-col items-center gap-1 @3xl/list:flex-row @3xl/list:gap-2" title={flow.enabled ? 'Enabled. Press to disable.' : 'Disabled. Press to enable.'}>
          <Switch size="sm" checked={flow.enabled} onChange={onRequestToggleEnabled} ariaLabel={`Enable ${label}`} />
          <span className={cn('text-xs font-medium', flow.enabled ? 'text-primary-700 dark:text-primary-300' : 'text-gray-500 dark:text-slate-400')}>
            {flow.enabled ? 'Enabled' : 'Disabled'}
          </span>
        </div>
      </td>
      <td className={cn(LIST_CELL, 'col-span-2 self-end justify-self-end @xl/list:py-0.5 @xl/list:pr-2 @xl/list:text-right', lastRun && '@max-xs/list:col-span-3')}>
        <span className="flex items-center gap-0.5 @xl/list:inline-flex">
          <button type="button" onClick={onOpenRuns} aria-label={`Run history of ${label}`} title="Run history" className={ROW_ACTION}><History className="h-4 w-4" aria-hidden="true" /></button>
          <button type="button" onClick={() => { setName(flow.name); renameCommittedRef.current = false; setRenaming(true); }} aria-label={`Rename ${label}`} title="Rename" className={ROW_ACTION}><Pencil className="h-4 w-4" aria-hidden="true" /></button>
          <button type="button" onClick={onDuplicate} aria-label={`Duplicate ${label}`} title="Duplicate" className={ROW_ACTION}><Copy className="h-4 w-4" aria-hidden="true" /></button>
          <button type="button" onClick={onDelete} aria-label={`Delete ${label}`} title="Delete" className={cn(ROW_ACTION, 'hover:bg-red-50 hover:text-red-600 dark:hover:bg-red-500/10 dark:hover:text-red-400')}><Trash2 className="h-4 w-4" aria-hidden="true" /></button>
        </span>
      </td>
    </tr>
  );
}

// ---------------------------------------------------------------------------
// What flows can reach: the desktop connection and the AI services
// ---------------------------------------------------------------------------

function AiServicesStatusPanel({
  providerCount,
  presence,
  onOpen,
}: {
  providerCount: number;
  presence: FlowsDesktopPresence;
  onOpen: () => void;
}) {
  const speechLabel =
    presence.kind === 'local'
      ? 'Local speech routing'
      : presence.kind === 'remote'
        ? 'Linked desktop routing'
        : 'Choose AI for your steps';
  const speechCopy =
    presence.kind === 'local'
      ? 'Speech steps use the Desktop aokie-voice service by default when no API service or endpoint is selected.'
      : presence.kind === 'remote'
        ? 'The linked Desktop is online; browser service enumeration is only available for local pairing.'
        : 'Select a configured service on each AI step. OAIY plugins and local models are managed through your desktop connection.';

  return (
    <Panel
      title="AI services"
      icon={<Sparkles className="h-4 w-4" />}
      actions={<Button variant="outline" size="sm" onClick={onOpen}>Open</Button>}
    >
      <p className="text-[13px] font-medium text-gray-800 dark:text-slate-200">
        {providerCount} API {providerCount === 1 ? 'service' : 'services'} · {speechLabel}
      </p>
      <p className={cn(HELP, 'mt-1')}>{speechCopy}</p>
    </Panel>
  );
}

function DesktopStatusPanel({ presence }: { presence: FlowsDesktopPresence }) {
  const navigate = useNavigate();
  const [oaiy, setOaiy] = useState(getOaiyStatus);
  const [paired, setPaired] = useState(isOaiyPaired);
  useEffect(() => subscribeOaiyStatus(setOaiy), []);
  useEffect(() => subscribeOaiyPaired(setPaired), []);
  const oaiyConnected = oaiy.available && paired;
  const label = oaiyConnected ? 'OAIY Desktop connected' : oaiy.available ? 'OAIY Desktop detected' :
    presence.kind === 'local'
      ? 'Legacy desktop connected'
      : presence.kind === 'remote'
        ? `Desktop online - ${presence.label}`
        : 'OAIY Desktop is not connected';
  const lastSeen = presence.kind === 'remote' ? describeFlowsLastSeen(presence.lastSeenMs) : null;
  const online = oaiyConnected || presence.kind !== 'none';

  return (
    <Panel
      title="Desktop connection"
      icon={<Laptop className="h-4 w-4" />}
      actions={<Button variant="outline" size="sm" onClick={() => navigate('/settings#local-runtime')}>{online ? 'Manage connection' : 'Set up OAIY'}</Button>}
    >
      <p className="flex items-center gap-2 text-[13px] font-medium text-gray-800 dark:text-slate-200">
        <span aria-hidden="true" className={cn('h-2 w-2 flex-none rounded-full', online ? 'bg-emerald-500' : 'bg-gray-400 dark:bg-slate-500')} />
        {label}
      </p>
      {oaiy.available && <p className={cn(HELP, 'mt-1')}>{paired ? 'Connected for this browser session. Available actions depend on your installed plugins and services.' : 'Connect this browser to use its plugins and local services.'}</p>}
      {!oaiy.available && presence.kind === 'local' && (
        <p className={cn(HELP, 'mt-1')}>This browser is paired to the legacy desktop companion on this machine.</p>
      )}
      {!oaiy.available && presence.kind === 'remote' && (
        <p className={cn(HELP, 'mt-1')}>A linked Desktop is online{lastSeen ? ` - last seen ${lastSeen}` : ''}.</p>
      )}
      {!oaiy.available && presence.kind === 'none' && (
        <p className={cn(HELP, 'mt-1')}>OAIY adds local AI, browser tools and Aokie phone actions. You can build and test other steps without connecting a desktop.</p>
      )}
    </Panel>
  );
}
