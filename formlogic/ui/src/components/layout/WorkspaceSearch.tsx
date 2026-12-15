import { useId, useMemo, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import {
  ArrowUpRight, Boxes, Check, Cloud, FileText, LayoutDashboard, Search, Settings,
  Store, Workflow, X, type LucideIcon,
} from 'lucide-react';
import { useAuthStore } from '../../stores/authStore';
import { useAppStore } from '../../stores/appStore';
import { useFormStore } from '../../stores/formStore';
import { useStarredApps, starredFirst } from '../../hooks/useStarredApps';
import { loadAppGroupsCache } from '../../lib/appGroups';
import { appClickPath } from '../../lib/appNavigation';
import { AppTile } from '../apps/AppTile';
import type { AppListItem } from '../../types/app';
import { Modal } from '../ui/Modal';
import { workspaceTools } from './workspaceTools';

const filters = ['All', 'Apps', 'Forms', 'Pages'] as const;
type Filter = typeof filters[number];

interface Destination {
  label: string;
  path: string;
  category: Exclude<Filter, 'All'>;
  detail: string;
  icon: LucideIcon;
  app?: AppListItem;
}

function score(item: Destination, query: string) {
  const label = item.label.toLowerCase();
  if (label === query) return 0;
  if (label.startsWith(query)) return 1;
  if (label.includes(query)) return 2;
  const terms = label + ' ' + item.detail.toLowerCase();
  return query.split(/\s+/).every(word => terms.includes(word)) ? 3 : Infinity;
}

/** Search only names, addresses and workspace links already available to this user. */
export default function WorkspaceSearch({ onClose }: { onClose: () => void }) {
  const navigate = useNavigate();
  const user = useAuthStore(s => s.user);
  const apps = useAppStore(s => s.apps);
  const forms = useFormStore(s => s.forms);
  const cloud = useFormStore(s => s.storageMode === 'api');
  const { starred } = useStarredApps(user?.id);
  const [text, setText] = useState('');
  const [filter, setFilter] = useState<Filter>('All');
  const [cursor, setCursor] = useState(0);
  const input = useRef<HTMLInputElement>(null);
  const listId = useId();
  const query = text.trim().toLowerCase();
  const index = useMemo(() => {
    const pages = [
      { path: user?.isDemo ? '/dashboard' : '/', label: 'Home', icon: LayoutDashboard, hint: 'Dashboard' },
      { path: '/apps', label: 'Apps', icon: Boxes, hint: 'App library' },
      { path: '/forms', label: 'Forms', icon: FileText, hint: 'Form library' },
      { path: '/flows?view=existing', label: 'Automations', icon: Workflow, hint: 'Existing flows' },
      { path: '/packs?tab=browse', label: 'Marketplace', icon: Store, hint: 'Templates and plugins' },
      { path: '/settings', label: 'Settings', icon: Settings, hint: 'Account and preferences' },
      { path: '/billing', label: 'Cloud & billing', icon: Cloud, hint: 'Plan and usage' },
      ...workspaceTools(!!user?.isDemo).filter(item => item.path !== '/packs'),
    ];
    const entries: Destination[] = pages.map(({ label, path, icon, hint }) =>
      ({ label, path, icon, detail: hint, category: 'Pages' }));
    const appNames = new Map<string, string>();
    if (cloud) {
      const available = new Map(apps.filter(app => app.status !== 'archived').map(app => [app.id, app.name]));
      for (const group of loadAppGroupsCache(user?.id) ?? []) {
        const name = available.get(group.id);
        if (name) for (const id of group.formIds) {
          const existing = appNames.get(id);
          appNames.set(id, existing ? existing + ', ' + name : name);
        }
      }
    }
    for (const app of starredFirst(apps, starred)) {
      if (app.status === 'archived') continue;
      entries.push({ app, label: app.name, path: appClickPath(app, user?.id), category: 'Apps', detail: '/app/' + app.slug, icon: Boxes });
    }
    const names = new Set<string>();
    const repeated = new Set<string>();
    for (const { title, status } of forms) {
      if (status === 'archived') continue;
      if (names.has(title)) repeated.add(title);
      names.add(title);
    }
    for (const form of forms) {
      if (form.status === 'archived') continue;
      const status = form.status === 'published' ? 'Published form' : 'Draft form';
      // Installed templates can create several forms with exactly the same title.
      const count = form.responseCount ?? 0;
      const appName = appNames.get(form.id);
      const detail = appName ? status + ' · ' + appName : repeated.has(form.title)
        ? `${status} · ${count} ${count === 1 ? 'response' : 'responses'} · #${form.id.slice(0, 6)}` : status;
      entries.push({ label: form.title || 'Untitled form', path: '/builder/' + form.id, category: 'Forms', detail, icon: FileText });
    }
    return entries;
  }, [apps, forms, user, cloud, starred]);

  const matches = useMemo(() => {
    const pool = filter === 'All' ? index : index.filter(item => item.category === filter);
    if (!query) return pool;
    return pool.map(item => ({ item, rank: score(item, query) }))
      .filter(result => Number.isFinite(result.rank))
      .sort((a, b) => a.rank - b.rank)
      .map(result => result.item);
  }, [index, filter, query]);
  const visible = matches.slice(0, 40);
  const current = Math.min(cursor, visible.length - 1);
  const open = (item: Destination) => { onClose(); navigate(item.path); };
  const reset = (value: string) => {
    setText(value);
    setCursor(0);
    document.getElementById(listId)?.scrollTo?.(0, 0);
  };

  return (
    <Modal isOpen onClose={onClose} ariaLabel="Search workspace" size="lg" showCloseButton={false}>
      <div className="flex max-h-[75dvh] flex-col text-slate-900 dark:text-white">
        <div className="flex shrink-0 items-center gap-3 px-4 pt-2">
          <Search className="size-5 shrink-0 text-primary-600 dark:text-primary-400" aria-hidden="true" />
          <input
            ref={input}
            aria-label="Search workspace"
            role="combobox"
            aria-autocomplete="list"
            aria-controls={listId}
            aria-expanded="true"
            aria-activedescendant={current >= 0 ? listId + '-' + current : undefined}
            className="h-12 min-w-0 flex-1 bg-transparent text-base outline-none placeholder:text-slate-500 dark:placeholder:text-slate-400"
            placeholder="Find apps, forms or pages"
            value={text}
            onChange={e => reset(e.target.value)}
            onKeyDown={event => {
              if (event.nativeEvent.isComposing || !visible.length) return;
              if (event.key === 'Enter') {
                event.preventDefault();
                open(visible[current]);
              }
              if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                const next = (current + (event.key === 'ArrowDown' ? 1 : -1) + visible.length) % visible.length;
                setCursor(next);
                document.getElementById(listId + '-' + next)?.scrollIntoView({ block: 'nearest' });
              }
            }}
          />
          {text && <button type="button" onClick={() => { reset(''); input.current?.focus(); }}
            className="min-h-11 cursor-pointer text-sm font-medium text-primary-700 hover:underline dark:text-primary-300">Clear</button>}
          <button type="button" onClick={onClose} aria-label="Close search" className="grid size-11 cursor-pointer place-items-center rounded-lg text-slate-500 hover:bg-slate-100 dark:text-slate-400 dark:hover:bg-white/10">
            <X aria-hidden="true" className="size-5" />
          </button>
        </div>
        <div role="group" aria-label="Search in" className="flex shrink-0 gap-1 border-b border-slate-200 px-3 pb-2 dark:border-white/10">
          {filters.map(tab => (
            <button key={tab} type="button" aria-pressed={tab === filter}
              className="flex min-h-11 flex-1 cursor-pointer items-center justify-center gap-1.5 rounded-lg px-1 text-sm font-medium text-slate-600 hover:bg-slate-100 aria-pressed:bg-primary-50 aria-pressed:text-primary-700 sm:min-h-9 sm:flex-none sm:px-3 dark:text-slate-300 dark:hover:bg-white/10 dark:aria-pressed:bg-primary-400/15 dark:aria-pressed:text-primary-300"
              onClick={() => { setFilter(tab); reset(text); input.current?.focus(); }}>
              {filter === tab && <Check aria-hidden="true" className="hidden size-3.5 sm:block" />}{tab}
            </button>
          ))}
        </div>
        <div id={listId} role="listbox" aria-label="Workspace results" className="min-h-0 max-h-[26rem] overflow-y-auto overscroll-contain p-2">
          {visible.map((item, i) => (
            <div key={item.path} role="option" id={listId + '-' + i} aria-selected={i === current}
              className="flex min-h-14 cursor-pointer items-center gap-3 rounded-lg px-3 py-2 hover:bg-slate-100 aria-selected:bg-primary-50 dark:hover:bg-slate-800 dark:aria-selected:bg-primary-400/10"
              onMouseDown={e => e.preventDefault()} onClick={() => open(item)}>
              {item.app ? <AppTile app={item.app} size="sm" className="size-8 shrink-0 rounded-lg" /> : (
                <span className="grid size-8 shrink-0 place-items-center rounded-lg border border-slate-200 bg-white text-slate-600 dark:border-white/10 dark:bg-slate-800 dark:text-primary-300">
                  <item.icon className="size-4" aria-hidden="true" />
                </span>
              )}
              <div className="min-w-0 flex-1">
                <div className="truncate text-sm font-semibold" title={item.label}>{item.label}</div>
                <div className="truncate text-xs text-slate-600 dark:text-slate-400">{item.detail}</div>
              </div>
              {i === current && <ArrowUpRight className="size-4 text-primary-600 dark:text-primary-400" aria-hidden="true" />}
            </div>
          ))}
        </div>
        <div role="status" className="flex shrink-0 justify-between gap-3 border-t border-slate-200 bg-slate-50 px-5 py-3 text-xs text-slate-600 dark:border-white/10 dark:bg-black/10 dark:text-slate-300">
          {matches.length === 0 ? 'No results. Try another name or location.' : matches.length > visible.length
            ? `Showing ${visible.length} of ${matches.length}. Type to narrow results.`
            : `${matches.length} ${matches.length === 1 ? 'result' : 'results'}`}
          <span aria-hidden="true" className="hidden sm:block">↑ ↓ Move &nbsp; Enter Open &nbsp; Esc Close</span>
        </div>
      </div>
    </Modal>
  );
}
