import { useState, useEffect, useMemo, useRef, useDeferredValue } from 'react';
import { useAuthStore } from '../../stores/authStore';
import { useRecordListReturn } from '../apps/useRecordListReturn';
import { RecordTableTools } from './RecordTableTools';
import { useParams, useNavigate, useLocation, useSearchParams } from 'react-router-dom';
import { Pencil, Trash2, Inbox, Lock, Plus, X } from 'lucide-react';
import { useAppRuntimeStore } from '../../stores/appRuntimeStore';
import { DataTable, type Column } from '../ui/DataTable';
import { PageHeader } from '../ui/PageHeader';
import { EmptyState } from '../ui/EmptyState';
import { ConfirmDialog } from '../ui/ConfirmDialog';
import { cn } from '../../lib/utils';
import { useDisplayTimezone, formatAnswerDateTime, formatDateTimeInZone, formatDateInZone, formatDateOnly, isIsoDateTime } from '../../lib/timezone';
import { api } from '../../lib/api';
import { guessRecordLabel, resolveLinkedDisplays } from '../../lib/recordLabel';
import { toast } from '../../stores/toastStore';

// Exclude non-data field types from columns
const EXCLUDED_FIELD_TYPES = new Set(['welcome_screen', 'thank_you', 'statement', 'section', 'signature', 'file_upload']);
// Rows per page in server mode: a screen of the compact rows. (It was 10, of rows 53px tall;
// 25 is still a small, fast query.)
const SERVER_PAGE = 25;

/** Drill-down filter carried in the URL by dashboard chart clicks (see WidgetDashboard):
 *  ?form={formId}&drill={groupByFieldId}&value={label}&bucket={day|month|year}. */
interface DrillFilter { field: string; value: string; bucket?: 'day' | 'month' | 'year' }

function parseDrill(params: URLSearchParams): DrillFilter | null {
  const field = params.get('drill');
  const value = params.get('value');
  if (!field || !value) return null;
  const b = params.get('bucket');
  return { field, value, bucket: b === 'day' || b === 'month' || b === 'year' ? b : undefined };
}

/** Flatten answers + resolved linked-record display onto each row so columns can render/sort by key. */
function flattenResponses(data: Record<string, unknown>[], linkedIds: Set<string>): Record<string, unknown>[] {
  return data.map((r) => {
    const flat: Record<string, unknown> = { ...r };
    const answers = r.answers as Record<string, unknown> | undefined;
    if (answers) {
      for (const [key, value] of Object.entries(answers)) {
        // A hidden target mustn't expose its raw id in a row label, sort, or local search.
        flat[`answer_${key}`] = linkedIds.has(key) && value ? 'Linked record' : value;
      }
    }
    const resolved = r._resolved as Record<string, unknown> | undefined;
    if (resolved) {
      for (const [fieldId, rv] of Object.entries(resolved)) {
        flat[`answer_${fieldId}`] = Array.isArray(rv)
          ? (rv as Array<{ display?: string }>).map((v) => v.display || '').join(', ')
          : ((rv as { display?: string })?.display || '');
      }
    }
    return flat;
  });
}

interface RecordView {
  search: string;
  page: number;
  sortKey: string | null;
  sortDir: 'asc' | 'desc';
  visibleColumns: Set<string>;
  selectedId?: string;
}

export function AppDataTable() {
  const { appSlug, formId } = useParams();
  const userId = useAuthStore(s => s.user?.id);
  // Reset once on a real form switch. Resetting in a mount effect also erased incoming chart filters.
  return <FormRecords key={`${userId}:${appSlug}:${formId}`} />;
}

function FormRecords() {
  const { appSlug, formId } = useParams();
  const navigate = useNavigate();
  const location = useLocation();
  const { config, hasLiveDemoSandbox, fetchResponses, fetchResponsePage, deleteResponse, canSubmit, canEdit, canDelete, canViewOwn, canViewAll, canExport } = useAppRuntimeStore();
  const tz = useDisplayTimezone();
  // Demo keeps a browser-local overlay of records unless live-linked to a visitor SQLite sandbox.
  // Real apps and live-linked demo sandboxes use fast server-side pagination + search.
  const serverMode = !api.isDemoMode() || hasLiveDemoSandbox;
  // Drill-down from a dashboard chart click. The responses endpoint has no field-scoped filter, so
  // server mode seeds the existing SERVER-side search with the clicked value (choice labels resolve
  // to stored option values server-side; date-bucket labels substring-match their dates). Demo mode
  // — where every row is already in the browser — applies an exact client-side field match instead.
  const [searchParams, setSearchParams] = useSearchParams();
  const drill = useMemo(() => parseDrill(searchParams), [searchParams]);
  const [exporting, setExporting] = useState(false);
  const [responses, setResponses] = useState<Record<string, unknown>[]>([]);
  const [total, setTotal] = useState(0);
  const { saved, remember } = useRecordListReturn<RecordView>();
  const [page, setPage] = useState(saved?.page ?? 0);
  const [searchInput, setSearchInput] = useState(saved?.search ?? (serverMode && drill ? drill.value : ''));
  const [debouncedSearch, setDebouncedSearch] = useState(searchInput.trim());
  const localSearch = useDeferredValue(serverMode ? '' : searchInput.trim().toLowerCase());
  const searchRef = useRef<HTMLInputElement>(null);
  const restoreId = useRef(saved?.selectedId);
  const selectedCell = useRef<HTMLSpanElement>(null);
  const [loading, setLoading] = useState(true);
  const [loadedOnce, setLoadedOnce] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [reloadKey, setReloadKey] = useState(0);
  const [deleteId, setDeleteId] = useState<string | null>(null);
  const [deleting, setDeleting] = useState(false);
  // Server-side sort: the DataTable column key ('answer_<fieldId>',
  // 'submittedAt' or 'status'); the fetch maps it to the API's sort param so
  // ordering spans ALL rows and composes with pagination.
  const [sortKey, setSortKey] = useState<string | null>(saved?.sortKey ?? null);
  const [sortDir, setSortDir] = useState<'asc' | 'desc'>(saved?.sortDir ?? 'desc');

  // Debounce the search box so we fetch a few times/sec, not per keystroke (server mode).
  useEffect(() => {
    if (!serverMode || searchInput.trim() === debouncedSearch) return;
    const t = setTimeout(() => { setPage(0); setDebouncedSearch(searchInput.trim()); }, 300);
    return () => clearTimeout(t);
  }, [searchInput, serverMode, debouncedSearch]);

  const runtimeForm = config?.forms.find((f) => f.formId === formId);
  const fields = useMemo(() =>
    ((runtimeForm?.fields ?? []) as Array<{ id: string; label: string; type: string; properties?: { options?: Array<{ value: string; label?: string }>; targetFormId?: string; displayFieldIds?: string[] } }>)
      .filter((f) => !EXCLUDED_FIELD_TYPES.has(f.type)),
    [runtimeForm?.fields]
  );

  // Default visible columns: keep the table scannable by showing concise fields + status/stage/priority
  // pills first and leaving verbose long_text paragraphs unchecked by default (still toggleable via Columns).
  const defaultVisibleColumns = useMemo(() => {
    const initial = new Set<string>(['__submittedAt']);
    if (!fields.some(f => f.id === 'status')) initial.add('__responseStatus');
    const concise = fields.filter((f) => f.type !== 'long_text');
    const chosen = concise.length > 0 ? concise : fields;
    chosen.slice(0, 5).forEach((f) => initial.add(f.id));
    for (const f of fields) {
      if (/(status|state|stage|priority)/i.test(f.id)) initial.add(f.id);
    }
    return initial;
  }, [fields]);

  const [visibleColumns, setVisibleColumns] = useState(() => {
    if (!saved) return defaultVisibleColumns;
    const available = new Set(['__submittedAt', '__responseStatus', ...fields.map(f => f.id)]);
    const restored = new Set([...saved.visibleColumns].filter(key => available.has(key)));
    return restored.size ? restored : defaultVisibleColumns;
  });

  // Re-seed when the drill in the URL changes AFTER mount (back/forward, or a new chart click while
  // this route is already rendered). The initial drill is applied by the state initializers above.
  const drillKey = drill ? `${drill.field}|${drill.value}|${drill.bucket ?? ''}` : null;
  const appliedDrillRef = useRef(drillKey);
  useEffect(() => {
    if (drillKey === appliedDrillRef.current) return;
    appliedDrillRef.current = drillKey;
    if (drill && serverMode) {
      // eslint-disable-next-line react-hooks/set-state-in-effect -- URL→state sync: a new drill arrived via navigation
      setSearchInput(drill.value);
      setDebouncedSearch(drill.value);
      setPage(0);
    }
  }, [drillKey, drill, serverMode]);

  const clearDrillParams = () => {
    setSearchParams((prev) => {
      const next = new URLSearchParams(prev);
      ['form', 'drill', 'value', 'bucket'].forEach((k) => next.delete(k));
      return next;
    }, { replace: true });
  };

  const dismissDrill = () => {
    clearDrillParams();
    setPage(0);
    if (serverMode) { setSearchInput(''); setDebouncedSearch(''); }
  };

  // Check if form has any linked_record fields
  const hasLinkedFields = fields.some((f) => f.type === 'linked_record');

  // The browser-local demo already has all rows. Changing its view must not refetch them.
  const remotePage = serverMode ? page : 0;
  const remoteSort = serverMode ? sortKey : null;
  const remoteDirection = serverMode ? sortDir : 'desc';
  const hasViewPermission = formId ? (canViewOwn(formId) || canViewAll(formId)) : false;

  useEffect(() => {
    if (!formId || !config || !hasViewPermission) return;
    // eslint-disable-next-line react-hooks/set-state-in-effect -- fetch effect: loading/error reset must be synchronous when deps change
    setLoading(true);
    setError(null);
    let cancelled = false;

    const run = async () => {
      if (serverMode) {
        // One limited page from the server, with server-side search + sort
        // across all rows. The DataTable column key maps to the API's sort
        // key: 'answer_<fieldId>' → the field's machine key; submittedAt and
        // status pass through as built-ins.
        const sort = remoteSort?.replace(/^answer_/, '');
        const { rows, total: t } = await fetchResponsePage(formId, {
          limit: SERVER_PAGE,
          offset: remotePage * SERVER_PAGE,
          search: debouncedSearch || undefined,
          resolve: hasLinkedFields,
          sort,
          sortDir: sort ? remoteDirection : undefined,
        });
        return { data: rows as Record<string, unknown>[], total: t };
      }
      // Demo: fetch every page (browser overlay is merged in), search/paginate client-side.
      const PAGE = 1000;
      const MAX_PAGES = 100; // 100k safety cap
      const all: Record<string, unknown>[] = [];
      for (let p = 0; p < MAX_PAGES; p++) {
        const batch = (await fetchResponses(formId, { resolve: hasLinkedFields, limit: PAGE, offset: p * PAGE })) as Record<string, unknown>[];
        all.push(...batch);
        if (batch.length < PAGE) break;
      }
      return { data: all, total: all.length };
    };

    // Rows the server didn't resolve (demo-local submissions live only in this browser; the server
    // never sees them) get their linked-record displays resolved client-side from the target form's
    // records. No-permission targets stay unresolved — the renderer shows "Linked record", never a
    // raw id.
    const resolveMissingLinks = async (rows: Record<string, unknown>[]) => {
      const linked = fields.filter((f) => f.type === 'linked_record' && f.properties?.targetFormId);
      if (!linked.length || !appSlug || !config) return rows;
      const needed = new Map<string, Set<string>>();
      for (const r of rows) {
        const resolved = (r._resolved as Record<string, unknown> | undefined) || {};
        const answers = (r.answers as Record<string, unknown> | undefined) || {};
        for (const f of linked) {
          if (resolved[f.id]) continue;
          const v = answers[f.id];
          if (v == null || v === '') continue;
          const t = f.properties!.targetFormId!;
          let set = needed.get(t);
          if (!set) { set = new Set(); needed.set(t, set); }
          (Array.isArray(v) ? v : [v]).forEach((id) => { if (typeof id === 'string') set!.add(id); });
        }
      }
      if (!needed.size) return rows;
      const labelByTarget = new Map<string, Map<string, string>>();
      await Promise.all([...needed.keys()].map(async (t) => {
        try {
          const res = await api.getAppResponses(appSlug, t, { limit: 500 });
          const targetRows = ((res.data?.responses || []) as Array<{ id: string; answers?: Record<string, unknown> }>);
          const tFields = ((config.forms.find((x) => x.formId === t)?.fields || []) as Array<{ id: string; label?: string; type: string }>);
          const displayIds = linked.find((f) => f.properties?.targetFormId === t)?.properties?.displayFieldIds;
          const map = new Map<string, string>();
          for (const tr of targetRows) map.set(tr.id, guessRecordLabel(tFields, tr.answers || {}, displayIds));
          labelByTarget.set(t, map);
        } catch { /* target not viewable — leave unresolved */ }
      }));
      return resolveLinkedDisplays(rows, linked, labelByTarget);
    };

    run().then(async ({ data, total: t }) => {
      const withLinks = hasLinkedFields ? await resolveMissingLinks(data) : data;
      return { data: withLinks, total: t };
    }).then(({ data, total: t }) => {
      if (cancelled) return;
      // A deletion or edit may have removed the last match on the restored page.
      if (remotePage > 0 && remotePage * SERVER_PAGE >= t) {
        setPage(Math.max(0, Math.ceil(t / SERVER_PAGE) - 1));
        return;
      }
      setResponses(flattenResponses(data, new Set(fields.filter(f => f.type === 'linked_record').map(f => f.id))));
      setTotal(t);
      setLoading(false);
      setLoadedOnce(true);
    }).catch((err) => {
      if (cancelled) return;
      setError(err instanceof Error ? err.message : 'Failed to load responses');
      setLoading(false);
    });
    return () => { cancelled = true; };
  }, [formId, config, hasLinkedFields, hasViewPermission, fetchResponses, fetchResponsePage, reloadKey, serverMode, remotePage, debouncedSearch, appSlug, fields, remoteSort, remoteDirection]);

  // Demo mode: exact client-side drill match over the fully-loaded rows. Charts show option LABELS
  // for choice fields, so map the clicked label back to its stored option value(s) before comparing;
  // date-bucket drills prefix-match (e.g. '2026-06' matches '2026-06-15').
  const drillMatcher = useMemo(() => {
    if (!drill || serverMode) return null;
    const d = drill;
    const opts = fields.find((f) => f.id === d.field)?.properties?.options ?? [];
    const candidates = new Set<string>([d.value, ...opts.filter((o) => (o.label ?? o.value) === d.value).map((o) => o.value)]);
    return (r: Record<string, unknown>) => {
      if (d.field === '__status') return String(r.status ?? 'submitted') === d.value;
      if (d.field === '__submitted_at') return String(r.submittedAt ?? '').startsWith(d.value);
      const raw = (r.answers as Record<string, unknown> | undefined)?.[d.field];
      if (raw == null || raw === '') return false;
      if (Array.isArray(raw)) return raw.some((v) => candidates.has(String(v)));
      const s = String(raw);
      return candidates.has(s) || (!!d.bucket && s.startsWith(d.value));
    };
  }, [drill, serverMode, fields]);
  // Feed a controlled page to the grid in both modes. That gives phone cards and
  // desktop headers the same sort, and makes a trip into a record reversible.
  const matches = useMemo(() => {
    if (serverMode) return responses;
    let rows = drillMatcher ? responses.filter(drillMatcher) : responses;
    if (localSearch) {
      const contains = (value: unknown) => String(value ?? '').toLowerCase().includes(localSearch);
      rows = rows.filter(row => contains(row.status) || contains(row.submittedAt) || fields.some(f => {
        const value = row[`answer_${f.id}`];
        if (contains(value)) return true;
        return f.properties?.options?.some(o => contains(o.label) && (Array.isArray(value) ? value.includes(o.value) : value === o.value));
      }));
    }
    if (!sortKey) return rows;
    const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });
    return [...rows].sort((a, b) => {
      const x = a[sortKey] ?? '';
      const y = b[sortKey] ?? '';
      const comparison = x !== '' && y !== '' && Number.isFinite(Number(x)) && Number.isFinite(Number(y))
        ? Number(x) - Number(y) : collator.compare(String(x), String(y));
      return sortDir === 'asc' ? comparison : -comparison;
    });
  }, [serverMode, responses, drillMatcher, fields, localSearch, sortKey, sortDir]);
  const visibleTotal = serverMode ? total : matches.length;
  const currentPage = Math.min(page, Math.max(0, Math.ceil(visibleTotal / SERVER_PAGE) - 1));
  const visibleResponses = serverMode ? matches : matches.slice(currentPage * SERVER_PAGE, (currentPage + 1) * SERVER_PAGE);
  const pendingSearch = serverMode && debouncedSearch !== searchInput.trim();

  useEffect(() => {
    if (loading || !restoreId.current) return;
    restoreId.current = undefined;
    const target = selectedCell.current?.closest<HTMLElement>('[tabindex]') ?? searchRef.current;
    target?.focus({ preventScroll: true });
    target?.scrollIntoView?.({ block: 'nearest' });
  }, [loading]);

  const openRecord = (id: string, edit = false) => {
    remember({ search: searchInput, page: currentPage, sortKey, sortDir, visibleColumns, selectedId: id });
    navigate(`/app/${appSlug}/form/${formId}/responses/${id}${edit ? '?edit=1' : ''}`, { state: { fromRecords: true } });
  };
  const changeSort = (key: string | null, dir: 'asc' | 'desc') => {
    setSortKey(key);
    setSortDir(dir);
    setPage(0);
  };
  const changeSearch = (value: string) => {
    setSearchInput(value);
    if (!serverMode || value.trim() === debouncedSearch) setPage(0);
    if (serverMode && drill && value.trim() !== drill.value) clearDrillParams();
  };

  const drillFieldLabel = drill
    ? (drill.field === '__submitted_at' ? 'Submitted'
      : drill.field === '__status' ? 'Status'
        : (fields.find((f) => f.id === drill.field)?.label || 'Filter'))
    : '';

  const handleDelete = async () => {
    if (!formId || !deleteId) return;
    setDeleting(true);
    const success = await deleteResponse(formId, deleteId);
    if (success) {
      setResponses((prev) => prev.filter((r) => r.id !== deleteId));
      setTotal((t) => Math.max(0, t - 1));
      // Server mode: refetch so the page backfills from the next page and the count stays exact.
      if (serverMode) setReloadKey((k) => k + 1);
    }
    setDeleting(false);
    setDeleteId(null);
  };

  // Build ALL columns from form fields (no slice)
  const allFieldColumns: Column<Record<string, unknown>>[] = fields.map((field) => ({
    key: `answer_${field.id}`,
    label: field.label,
    sortable: true,
    render: (r: Record<string, unknown>) => {
      // For linked_record fields, use resolved display values \u2014 and NEVER fall back to the raw
      // response id (a UUID in a data table reads as a bug and leaks nothing useful).
      if (field.type === 'linked_record') {
        const resolved = r._resolved as Record<string, unknown> | undefined;
        if (resolved?.[field.id]) {
          const resolvedVal = resolved[field.id] as { display?: string } | Array<{ display?: string }>;
          if (Array.isArray(resolvedVal)) {
            const joined = resolvedVal.map((rv) => rv.display || 'Linked record').join(', ');
            return joined.length > 50 ? joined.substring(0, 50) + '\u2026' : joined;
          }
          return (resolvedVal as { display?: string }).display || 'Linked record';
        }
        const answers = r.answers as Record<string, unknown> | undefined;
        const raw = answers?.[field.id];
        if (raw == null || raw === '') return '-';
        return <span className="text-gray-400 dark:text-slate-500 italic">Linked record</span>;
      }
      const answers = r.answers as Record<string, unknown> | undefined;
      const val = answers?.[field.id];
      if (val == null) return '-';
      // Date/time locale formatting (datetimes in the viewer's timezone)
      if (typeof val === 'string' && val) {
        if (field.type === 'date') {
          return formatDateOnly(val);
        } else if (field.type === 'time') {
          try { const [h, m] = val.split(':').map(Number); return new Date(2000, 0, 1, h, m).toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' }); } catch { /* fall through */ }
        } else if (field.type === 'datetime' || isIsoDateTime(val)) {
          // 'datetime' fields AND plain text holding an ISO-8601 instant
          // (e.g. the Aokie Calls started_at/ended_at short_text fields).
          return formatAnswerDateTime(val, tz);
        }
      }
      if (field.type === 'file_upload' && Array.isArray(val)) {
        const names = val.map((f: unknown) => (f && typeof f === 'object' && 'originalFilename' in f) ? (f as Record<string, unknown>).originalFilename : 'File').join(', ');
        return names.length > 50 ? names.substring(0, 50) + '\u2026' : names;
      }
      if (field.type === 'location' && val && typeof val === 'object' && 'latitude' in val) {
        const loc = val as Record<string, number>;
        return `${loc.latitude?.toFixed(4)}, ${loc.longitude?.toFixed(4)}`;
      }
      if (['dropdown', 'multiple_choice', 'checkboxes'].includes(field.type)) {
        const opts = (field.properties?.options ?? []) as Array<{ value: string; label?: string }>;
        const labelFor = (v: unknown) => opts.find((o) => o.value === v)?.label ?? String(v);
        const out = Array.isArray(val) ? val.map(labelFor).join(', ') : labelFor(val);
        const trimmed = out.length > 50 ? out.substring(0, 50) + '\u2026' : out;
        if (!Array.isArray(val) && /(status|state|stage|priority|severity|condition|result)/i.test(`${field.id} ${field.label}`)) {
          const low = String(val).toLowerCase();
          const tone = /(complete|done|paid|active|approved|operational|ready|pass|ok|closed|resolved|healthy|confirmed)/.test(low)
            ? 'bg-emerald-50 text-emerald-700 ring-1 ring-inset ring-emerald-600/15 dark:bg-emerald-500/15 dark:text-emerald-300 dark:ring-emerald-400/20'
            : /(overdue|cancel|fail|reject|urgent|critical|high|out_of_service|blocked|issue|fault)/.test(low)
              ? 'bg-rose-50 text-rose-700 ring-1 ring-inset ring-rose-600/15 dark:bg-rose-500/15 dark:text-rose-300 dark:ring-rose-400/20'
              : /(pending|schedule|progress|open|medium|draft|waiting|maintenance|review|due|low)/.test(low)
                ? 'bg-amber-50 text-amber-800 ring-1 ring-inset ring-amber-600/15 dark:bg-amber-500/15 dark:text-amber-300 dark:ring-amber-400/20'
                : 'bg-slate-100 text-slate-700 ring-1 ring-inset ring-slate-500/15 dark:bg-slate-800 dark:text-slate-300 dark:ring-slate-600/30';
          return (
            <span className={cn('inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium whitespace-nowrap', tone)}>
              {trimmed}
            </span>
          );
        }
        return trimmed;
      }
      if (Array.isArray(val)) {
        const joined = val.map((v: unknown) => typeof v === 'object' && v !== null ? JSON.stringify(v) : String(v)).join(', ');
        return joined.length > 50 ? joined.substring(0, 50) + '\u2026' : joined;
      }
      if (typeof val === 'object' && val !== null) {
        return JSON.stringify(val).substring(0, 50);
      }
      const str = String(val);
      return str.length > 50 ? str.substring(0, 50) + '\u2026' : str;
    },
  }));

  const submittedAtCol: Column<Record<string, unknown>> = {
    // Wide enough for the whole time: as one of six equal columns it read "Nov 12, 2026, 8:51:1…".
    key: 'submittedAt', label: 'Submitted', sortable: true, className: 'w-60', render: (r) => {
      const date = r.submittedAt as string;
      if (!date) return '-';
      const full = formatDateTimeInZone(date, tz);
      return (
        <span title={full}>
          <span className="hidden @min-[35rem]/grid:inline">{full}</span>
          <span className="@min-[35rem]/grid:hidden">{formatDateInZone(date, tz)}</span>
        </span>
      );
    },
  };

  const statusCol: Column<Record<string, unknown>> = {
    key: 'status', label: 'Submission status', sortable: true, render: (r) => {
      const s = String(r.status ?? 'submitted');
      return (
        <span className={cn(
          'px-2 py-0.5 rounded-full text-xs font-medium',
          s === 'submitted' ? 'bg-green-50 dark:bg-green-500/10 text-green-700 dark:text-green-400' : 'bg-gray-100 dark:bg-slate-800 text-gray-600 dark:text-slate-400'
        )}>
          {s.charAt(0).toUpperCase() + s.slice(1)}
        </span>
      );
    },
  };

  const choices = [
    { id: '__submittedAt', ...submittedAtCol },
    ...allFieldColumns.map((col, i) => ({ id: fields[i].id, ...col })),
    { id: '__responseStatus', ...statusCol },
  ];
  const columns = choices.filter(col => visibleColumns.has(col.id));
  // Lead with a field that identifies the record, especially on a phone.
  const primary = fields.find(f => visibleColumns.has(f.id) && ['short_text', 'email', 'phone'].includes(f.type)
    && /name|title|subject/i.test(f.id + ' ' + f.label))
    ?? fields.find(f => visibleColumns.has(f.id) && ['short_text', 'email', 'phone'].includes(f.type))
    ?? fields.find(f => visibleColumns.has(f.id));
  const first = columns.findIndex(col => col.id === primary?.id);
  if (first > 0) columns.unshift(...columns.splice(first, 1));
  if (columns.length) {
    const lead = columns[0];
    columns[0] = {
      ...lead,
      render: row => <span ref={row.id === saved?.selectedId ? selectedCell : undefined} className="font-semibold [overflow-wrap:anywhere]">
        {lead.render?.(row)}
      </span>,
    };
  }

  const handleExport = async () => {
    if (!appSlug || !formId || exporting) return;
    setExporting(true);
    try {
      await api.exportAppResponses(appSlug, formId, runtimeForm?.displayName || 'form');
    } catch (e) {
      toast.error('Export failed', e instanceof Error ? e.message : 'Could not export responses.');
    }
    setExporting(false);
  };

  // History-aware back: return to wherever the user came from (records hub, dashboard, …);
  // fall back to the records hub on a fresh deep link with no in-app history.
  const goBack = () => {
    if (location.key !== 'default') navigate(-1);
    else navigate(`/app/${appSlug}/records`);
  };

  const canSubmitThis = formId ? canSubmit(formId) : false;
  // Offer "New record" only when the member can submit AND the form isn't explicitly closed to new
  // records (allowNewResponses !== false — so forms without a section screen still allow adding).
  // Mirrors the section-screen dashboards' New button. Singleton forms (settings.singleRecord)
  // stop offering "New record" once their one record exists — it's edited in place instead.
  const isSingleRecordFull = runtimeForm?.settings?.singleRecord === true &&
    (!loadedOnce || !!error || total >= 1 || !!debouncedSearch || !!drill);
  const canAddRecord = canSubmitThis && (runtimeForm?.customScreen?.allowNewResponses !== false) && !isSingleRecordFull;
  const newRecordButton = canAddRecord && formId ? (
    <button
      type="button"
      aria-label="New record"
      // ?new=1 deep-links straight into the form entry, past any section screen (see AppFormView).
      onClick={() => {
        remember({ search: searchInput, page: currentPage, sortKey, sortDir, visibleColumns });
        navigate(`/app/${appSlug}/form/${formId}?new=1`);
      }}
      className="app-btn-primary inline-flex min-h-11 items-center gap-1.5 rounded-xl px-3.5 py-2 text-sm font-medium cursor-pointer"
    >
      <Plus className="h-4 w-4" />
      <span className="hidden sm:inline">New record</span>
    </button>
  ) : null;

  // No records at all (not a filtered-out search or drill) — show a real empty state with a CTA
  // instead of an empty table. `!loading` avoids a flash while a refetch is in flight.
  const showEmpty = loadedOnce && !loading && !error && total === 0 && !searchInput && !debouncedSearch && !drill;

  if (formId && !canViewOwn(formId) && !canViewAll(formId)) {
    return (
      <div>
        <PageHeader
          title={runtimeForm?.displayName || 'Responses'}
          subtitle="Submitted records"
          onBack={goBack}
          backLabel="Back to records"
        />
        <div className="rounded-2xl border border-gray-200/80 dark:border-slate-700/60 bg-white dark:bg-slate-900/50">
          <EmptyState
            icon={Lock}
            title="No access to these records"
            description="You don't have permission to view responses for this form. Ask the app owner to grant you view access."
          />
        </div>
      </div>
    );
  }

  return (
    <div>
      <PageHeader
        className="mb-4 [&_h1]:whitespace-normal [&_h1]:[overflow-wrap:anywhere] [&>button]:size-11"
        title={runtimeForm?.displayName || 'Responses'}
        subtitle={loadedOnce && !error
          ? <span role="status" className="tabular-nums">{visibleTotal.toLocaleString()} {searchInput.trim() || drill ? 'matching ' : ''}{visibleTotal === 1 ? 'record' : 'records'}</span>
          : 'Submitted records'}
        onBack={goBack}
        backLabel="Back to records"
        actions={newRecordButton}
      />

      {/* Drill-down chip: the active dashboard-chart filter, dismissible back to the full list. */}
      {drill && (
        <div className="mb-3">
          <span className="inline-flex max-w-full items-center gap-1.5 rounded-full app-bg-primary-light px-3 py-1.5 text-xs font-medium app-text-primary">
            <span className="truncate">{drillFieldLabel}: {drill.value}</span>
            <button
              type="button"
              onClick={dismissDrill}
              aria-label={`Clear filter ${drillFieldLabel}: ${drill.value}`}
              className="shrink-0 rounded-full p-0.5 transition-colors hover:bg-black/10 dark:hover:bg-white/10 cursor-pointer focus-visible:outline-none focus-visible:ring-2 app-ring-primary"
            >
              <X className="h-3 w-3" />
            </button>
          </span>
        </div>
      )}

      {error ? (
        <div className="text-center py-12" role="alert">
          <p className="text-red-600 dark:text-red-400">{error}</p>
          <button
            type="button"
            onClick={() => { setError(null); setLoading(true); setReloadKey((k) => k + 1); }}
            className="mt-3 inline-flex items-center gap-1.5 text-sm font-medium app-text-primary hover:opacity-80 cursor-pointer"
          >
            Try again
          </button>
        </div>
      ) : showEmpty ? (
        <div className="rounded-2xl border border-gray-200/80 dark:border-slate-700/60 bg-white dark:bg-slate-900/50">
          <EmptyState
            icon={Inbox}
            title="No records yet"
            description={canAddRecord
              ? 'Submit the first record and it will show up here.'
              : 'Records submitted to this form will appear here.'}
            action={canAddRecord ? (
              <button
                type="button"
                onClick={() => navigate(`/app/${appSlug}/form/${formId}?new=1`)}
                className="app-btn-primary inline-flex items-center gap-1.5 rounded-lg px-3.5 py-2 text-sm font-medium cursor-pointer"
              >
                <Plus className="h-4 w-4" /> Submit the first record
              </button>
            ) : undefined}
          />
        </div>
      ) : (
        <>
          <RecordTableTools
            inputRef={searchRef}
            search={searchInput}
            onSearch={changeSearch}
            columns={choices}
            visible={visibleColumns}
            onColumns={setVisibleColumns}
            defaults={defaultVisibleColumns}
            sortKey={sortKey}
            sortDir={sortDir}
            onSort={changeSort}
            onExport={formId && canExport(formId) ? handleExport : undefined}
            exportDisabled={!responses.length}
            exporting={exporting}
          />
          {!loading && !pendingSearch && !visibleTotal && (
            <button type="button" className="app-text-primary mb-3 cursor-pointer text-sm font-medium hover:underline"
              onClick={() => { if (drill) dismissDrill(); changeSearch(''); searchRef.current?.focus(); }}>
              Clear {drill ? 'filters' : 'search'}
            </button>
          )}
          <DataTable
            data={visibleResponses}
            columns={columns}
            className="@container/grid max-sm:[&_dl>div:first-child]:pr-20 [&_div[role=button]]:bg-white dark:[&_div[role=button]]:bg-slate-900/60 [&_dd]:[overflow-wrap:anywhere] [&_td]:bg-white/40 dark:[&_td]:bg-slate-900/30"
            pageSize={SERVER_PAGE}
            totalCount={visibleTotal}
            isLoading={loading || pendingSearch}
            emptyMessage={drill ? 'No records match this filter' : 'No records match your search'}
            serverMode
            page={currentPage}
            onPageChange={next => {
              setPage(next);
              searchRef.current?.scrollIntoView?.({ block: 'start' });
              searchRef.current?.focus({ preventScroll: true });
            }}
            sortKey={sortKey}
            sortDir={sortDir}
            onSortChange={changeSort}
            onRowClick={r => openRecord(String(r.id))}
            actions={formId && (canEdit(formId) || canDelete(formId)) ? (r) => (
              <div className="inline-flex items-center gap-0.5">
                {canEdit(formId) && (
                  <button
                    type="button"
                    onClick={(e) => { e.stopPropagation(); openRecord(String(r.id), true); }}
                    aria-label="Edit response"
                    className="p-1.5 text-gray-400 hover:text-primary-600 dark:hover:text-primary-400 rounded-lg max-sm:p-2.5 hover:bg-primary-50 dark:hover:bg-primary-500/10 transition-colors cursor-pointer"
                  >
                    <Pencil className="h-4 w-4" />
                  </button>
                )}
                {canDelete(formId) && (
                  <button
                    type="button"
                    onClick={(e) => { e.stopPropagation(); setDeleteId(String(r.id)); }}
                    aria-label="Delete response"
                    className="p-1.5 text-gray-400 hover:text-red-600 dark:hover:text-red-400 rounded-lg max-sm:p-2.5 hover:bg-red-50 dark:hover:bg-red-500/10 transition-colors cursor-pointer"
                  >
                    <Trash2 className="h-4 w-4" />
                  </button>
                )}
              </div>
            ) : undefined}
          />
        </>
      )}

      <ConfirmDialog
        isOpen={deleteId !== null}
        onClose={() => setDeleteId(null)}
        onConfirm={handleDelete}
        title="Delete record"
        message="This permanently removes this record. It cannot be undone."
        confirmLabel="Delete"
        variant="danger"
        isLoading={deleting}
      />
    </div>
  );
}
