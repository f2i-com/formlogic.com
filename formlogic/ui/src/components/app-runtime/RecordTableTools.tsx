import { useEffect, useRef, useState, type Ref } from 'react';
import { createPortal } from 'react-dom';
import { ArrowDown, ArrowUp, ArrowUpDown, Columns3, Download, Search, X } from 'lucide-react';
import { useFloatingPopover } from '../../hooks/useFloatingPopover';
import { Input } from '../ui/Input';

interface RecordTableToolsProps {
  inputRef: Ref<HTMLInputElement>;
  search: string;
  onSearch: (value: string) => void;
  columns: { id: string; key: string; label: string }[];
  visible: Set<string>;
  onColumns: (value: Set<string>) => void;
  defaults: Set<string>;
  sortKey: string | null;
  sortDir: 'asc' | 'desc';
  onSort: (key: string | null, dir: 'asc' | 'desc') => void;
  onExport?: () => void;
  exportDisabled: boolean;
  exporting: boolean;
}

const control = 'inline-flex h-11 shrink-0 cursor-pointer items-center justify-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 text-sm font-medium text-slate-700 transition-colors hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 app-ring-primary disabled:cursor-default disabled:opacity-50 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200 dark:hover:bg-slate-800';

export function RecordTableTools({
  inputRef, search, onSearch, columns, visible, onColumns, defaults,
  sortKey, sortDir, onSort, onExport, exportDisabled, exporting,
}: RecordTableToolsProps) {
  const [open, setOpen] = useState(false);
  const toggle = useRef<HTMLButtonElement>(null);
  const panel = useRef<HTMLDivElement>(null);
  const popover = useFloatingPopover(open, toggle, { width: 252, estimatedHeight: 300, maxHeight: 340, align: 'right' });
  const close = () => { setOpen(false); toggle.current?.focus(); };
  const positioned = open && !!popover;
  useEffect(() => {
    if (!positioned) return;
    panel.current?.querySelector<HTMLInputElement>('input:not(:disabled)')?.focus({ preventScroll: true });
    function outside(e: Event) {
      const node = e.target as Node;
      if (!panel.current?.contains(node) && !toggle.current?.contains(node)) setOpen(false);
    }
    function escape(e: KeyboardEvent) {
      if (e.key === 'Escape') { e.preventDefault(); close(); }
    }
    document.addEventListener('pointerdown', outside);
    document.addEventListener('focusin', outside);
    document.addEventListener('keydown', escape);
    return () => {
      document.removeEventListener('pointerdown', outside);
      document.removeEventListener('focusin', outside);
      document.removeEventListener('keydown', escape);
    };
  }, [positioned]);

  return (
    <div className="@container/tools mb-3">
      <div className="grid items-center gap-2 @min-[36rem]/tools:grid-cols-[minmax(0,1fr)_auto]">
        <Input type="search" ref={inputRef} autoComplete="off" placeholder="Search records…" aria-label="Search records"
          value={search} onChange={e => onSearch(e.target.value)} leftIcon={<Search className="size-4" aria-hidden="true" />}
          className="min-h-11 py-2 text-sm max-sm:text-base" />
        <div className="flex min-w-0 items-center gap-2">
          <label className="relative min-w-0 flex-1 @min-[36rem]/tools:w-44">
            <ArrowUpDown className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-slate-500 dark:text-slate-400" aria-hidden="true" />
            <select className={`${control} w-full pl-9 pr-1`} aria-label="Sort records" value={sortKey ?? ''}
              onChange={e => onSort(e.target.value || null, e.target.value === 'submittedAt' ? 'desc' : 'asc')}>
              <option value="">Sort records</option>
              {columns.map(col => <option key={col.key} value={col.key}>{col.label}</option>)}
            </select>
          </label>
          {sortKey && (
            <button type="button" className={control} aria-label={sortDir === 'asc' ? 'Sort descending' : 'Sort ascending'}
              title={sortDir === 'asc' ? 'Sort descending' : 'Sort ascending'}
              onClick={() => onSort(sortKey, sortDir === 'asc' ? 'desc' : 'asc')}>
              {sortDir === 'asc' ? <ArrowUp className="size-4" /> : <ArrowDown className="size-4" />}
            </button>
          )}
          <button ref={toggle} type="button" className={control} aria-label="Toggle columns" title="Choose columns"
            onClick={() => setOpen(!open)} aria-controls={open ? 'col-vis-panel' : undefined} aria-expanded={open}>
            <Columns3 className="size-4" /><span className="hidden @min-[42rem]/tools:inline">Columns</span>
          </button>
          {onExport && (
            <button type="button" className={control} onClick={onExport} disabled={exportDisabled || exporting}
              aria-label="Download records as a spreadsheet" title="Export all records">
              <Download className="size-4" /><span className="hidden @min-[42rem]/tools:inline">{exporting ? 'Exporting…' : 'Export'}</span>
            </button>
          )}
        </div>
      </div>
      {open && popover && createPortal(
        <div ref={panel} id="col-vis-panel" role="group" aria-label="Toggle columns" style={popover.style}
          className="z-[200] overflow-y-auto rounded-xl border border-slate-200 bg-white pb-1 text-sm text-slate-700 shadow-2xl dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200">
          <div className="sticky top-0 flex items-center gap-2 border-b border-slate-200 bg-white pl-3 pr-1 dark:border-slate-700 dark:bg-slate-900">
            <span className="flex-1 font-semibold">Columns ({visible.size})</span>
            <button type="button" className="min-h-10 cursor-pointer text-xs font-medium text-primary-700 dark:text-primary-300" onClick={() => onColumns(defaults)}>Reset</button>
            <button type="button" aria-label="Close columns" className="cursor-pointer p-2" onClick={close}><X className="size-4" /></button>
          </div>
          {columns.map(({ id, label }) => (
            <label key={id} className="flex min-h-10 cursor-pointer items-center gap-2 px-3 py-1.5 hover:bg-slate-50 dark:hover:bg-slate-800">
              <input type="checkbox" checked={visible.has(id)} disabled={visible.has(id) && visible.size === 1}
                className="size-4 shrink-0 rounded accent-primary-600"
                onChange={e => {
                  const next = new Set(visible);
                  if (e.target.checked) next.add(id);
                  else next.delete(id);
                  onColumns(next);
                }} />
              <span className="[overflow-wrap:anywhere]">{label}</span>
            </label>
          ))}
        </div>, document.body,
      )}
    </div>
  );
}
