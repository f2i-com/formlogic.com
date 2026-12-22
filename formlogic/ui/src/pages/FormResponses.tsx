import { useState, useEffect, useLayoutEffect, useMemo, useCallback, useRef } from 'react';
import { createPortal } from 'react-dom';
import { useCurrentTime } from '../hooks/useCurrentTime';
import { useResponseExportMenu } from '../components/responses/useResponseExportMenu';
import { useParams, useNavigate, useLocation, useSearchParams } from 'react-router-dom';
import { LinkedRecordChips } from '../components/responses/recordDisplay';
import { answersChanged } from '../components/responses/answerChanges';
import { renderEditField } from '../components/responses/renderEditField';
import {
  asResolvedList, formatValue, linkedText,
  STATUS_OPTIONS, type ResolvedLink,
} from '../components/responses/recordFormat';
import { useAccountTimezone, formatDateTimeInZone } from '../lib/timezone';
import { useVaultStore } from '../stores/vaultStore';
import {
  Search,
  X,
  Trash2,
  Eye,
  Edit2,
  Download,
  ChevronDown,
  ChevronLeft,
  ChevronRight,
  Check,
  AlertTriangle,
  ArrowDown,
  ArrowUp,
  ArrowUpDown,
  Calendar,
  Database,
  FileJson,
  Filter,
  Inbox,
  Loader2,
  Share2,
  Users,
  CalendarDays,
  Timer,
  Upload,
  RefreshCw,
} from 'lucide-react';
import { Lock } from 'lucide-react';
import { Header } from '../components/layout/Header';
import { Button } from '../components/ui/Button';
import { Card, CardContent } from '../components/ui/Card';
import { ResponseHeading, ResponseMetrics } from '../components/responses/ResponseOverview';
import { ResponseFields } from '../components/responses/ResponseFields';
import { useKeyboardShortcuts } from '../hooks/useKeyboardShortcuts';
import { allResponses, chartRanges, useResponseWorkspace, type Period } from '../components/responses/useResponseWorkspace';
import { averageDuration, dayKey, formatDuration, previewOrder, responseDays } from '../components/responses/responseStats';
import { ConfirmDialog } from '../components/ui/ConfirmDialog';
import { Modal } from '../components/ui/Modal';
import { Skeleton, ListRowSkeleton } from '../components/ui/Skeleton';
import { EmptyState } from '../components/ui/EmptyState';
import { LoadFailure } from '../components/ui/LoadFailure';
import { VaultUnlockDialog } from '../components/vault/VaultUnlockDialog';
import { useFormStore } from '../stores/formStore';
import { useResponseStore } from '../stores/responseStore';
import { api } from '../lib/api';
import { isEncryptedEnvelope } from '../lib/crypto/envelope';
import { useDecryptedResponses, useResetOnVaultGenerationChange, CORRUPT_ROW_CODE } from '../lib/crypto/useDecryptedResponses';
import { cacheCommittedResponse, sealResponseForUpdate, openResponsesForForm, getFormPrivacyState } from '../lib/crypto/formCrypto';
import { exportPrivateFormCsv } from '../lib/crypto/privateExport';
import { useFittedColumns } from '../hooks/useFittedColumns';
import { toast } from '../stores/toastStore';
import { cn, sanitizeFilename, statusBadgeVariant, formatStatusLabel, parseServerDate } from '../lib/utils';
import { Badge } from '../components/ui/Badge';
import { EmbedModal } from '../components/builder/EmbedModal';
import { CsvImportWizard } from '../components/builder';
import type { Form, LocalFormResponse } from '../types/form';
import { publicUnfillableFieldLabels } from '../lib/publicForm';
import { csvEscapeCell } from '../lib/csv';

/** Rows are about 40px tall, so a page of 25 is one screen of them (10 left most of it empty). */
const ITEMS_PER_PAGE = 25;

interface ResponseWithStatus extends LocalFormResponse {
  status?: string;
  tags?: string[];
  computed?: Record<string, unknown>;
  // Server-injected labels for linked_record fields, keyed by field id.
  _resolved?: Record<string, ResolvedLink | ResolvedLink[]>;
}

// Private forms decrypt in the browser (E2EE plan SS10): the list view fetches +
// decrypts at most this many rows, with a visible banner - never a silent
// partial. The decrypted CSV export has NO cap (full paged fetch).
const PRIVATE_LIST_CAP = 5000;

// Fetch EVERY response for a form. The API caps each page (default 100, max
// 1000), so a single request silently truncates large forms — corrupting stats,
// search, sort, and CSV export. Loop until exhausted so the page reflects the
// full set. Also normalizes completionTime, which the server nests under
// metadata.completionTime but the UI reads at the top level.
// Privacy is the SERVER-AUTHORITATIVE tri-state (never row-shape inference,
// review 2026-07-22): 'private' applies the PRIVATE_LIST_CAP; 'unknown' falls
// back to first-page envelope detection. ANY failed page aborts loudly — a
// mid-loop failure must never look like a clean final page (silent partial).
async function fetchAllApiResponses(
  formId: string,
  privacy: 'unknown' | 'plain' | 'private' = 'unknown'
): Promise<{ responses: ResponseWithStatus[]; truncated: boolean; privateCap: { shown: number } | null }> {
  const PAGE = 1000;
  const MAX_PAGES = 100; // 100k safety cap, mirrors the server-side export cap
  const all: ResponseWithStatus[] = [];
  // Newest first by offset, so a record that arrives between two pages pushes one already read onto the next.
  const seen = new Set<string>();
  let truncated = false;
  let isPrivate = privacy === 'private';
  for (let page = 0; page < MAX_PAGES; page++) {
    const result = await api.getResponses(formId, { limit: PAGE, offset: page * PAGE });
    const batch = result.data?.responses;
    if (!batch || !Array.isArray(batch)) {
      throw new Error(result.error || `Failed to load responses (page ${page + 1})`);
    }
    for (const r of batch) {
      if (seen.has(r.id)) continue;
      seen.add(r.id);
      const rr = r as unknown as ResponseWithStatus & { metadata?: { completionTime?: number } };
      all.push({ ...rr, completionTime: rr.completionTime ?? rr.metadata?.completionTime ?? 0 });
    }
    if (page === 0 && privacy === 'unknown') {
      // Transient fallback only: the authoritative state was unavailable.
      isPrivate = batch.some((r) => isEncryptedEnvelope((r as { answers?: unknown }).answers));
    }
    if (isPrivate && all.length >= PRIVATE_LIST_CAP) {
      // Whether the form holds more than was read is asked: one record past the cap. The
      // list's `count` is the page's own length, never the form's total, so compared with the
      // cap it was never over it, and a form with more than the cap was cut short with no word.
      let more = all.length > PRIVATE_LIST_CAP;
      if (!more) {
        const probe = await api.getResponses(formId, { limit: 1, offset: PRIVATE_LIST_CAP });
        more = Array.isArray(probe.data?.responses) && probe.data.responses.length > 0;
      }
      return {
        responses: all.slice(0, PRIVATE_LIST_CAP),
        truncated: false,
        privateCap: more ? { shown: PRIVATE_LIST_CAP } : null,
      };
    }
    if (batch.length < PAGE) break;
    if (page === MAX_PAGES - 1) {
      // Reached the cap on a full page — probe one more page to avoid a false
      // "truncated" when the total is an exact multiple of MAX_PAGES*PAGE.
      const probe = await api.getResponses(formId, { limit: 1, offset: MAX_PAGES * PAGE });
      truncated = !!probe.data?.responses && probe.data.responses.length > 0;
    }
  }
  return { responses: all, truncated, privateCap: null };
}


// Status pills render via the shared <Badge> (statusBadgeVariant in lib/utils),
// so the responses table, response detail, and members list stay in one palette.

/** Row-level text for a record that failed to decrypt or is corrupt (E2EE). */
function rowErrorText(code: string | undefined): string {
  return code === CORRUPT_ROW_CODE
    ? '⚠ Corrupt record: stored without encryption'
    : '⚠ Could not decrypt this record';
}

// Stats card component for consistency
// The page's four counts are one strip of facts over the rows (see "The four counts" below).

function FormResponses() {
  const { formId } = useParams<{ formId: string }>();
  const navigate = useNavigate();
  const location = useLocation();
  const [searchParams] = useSearchParams();
  // Platform-chrome page: the owner's account timezone, else their browser's.
  const displayTz = useAccountTimezone();
  const storageMode = useFormStore((state) => state.storageMode);
  const getForm = useFormStore((state) => state.getForm);
  const refreshForms = useFormStore((state) => state.refreshForms);
  const localResponses = useResponseStore((state) => state.getResponsesByFormId);
  const deleteLocalResponse = useResponseStore((state) => state.deleteResponse);
  const updateLocalResponse = useResponseStore((state) => state.updateResponse);

  const [form, setForm] = useState<Form | null>(null);
  const [responses, setResponses] = useState<ResponseWithStatus[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  // Distinguish "no responses" from "couldn't read them" — see LoadFailure.
  const [loadError, setLoadError] = useState<string | null>(null);
  const { view, change } = useResponseWorkspace();
  const { searchQuery, statusFilter, period, sortField, sortDirection, fieldIds } = view;
  const [selectedResponse, setSelectedResponse] = useState<ResponseWithStatus | null>(null);
  const [isEditModalOpen, setIsEditModalOpen] = useState(false);
  const [isDeleteModalOpen, setIsDeleteModalOpen] = useState(false);
  const [editedAnswers, setEditedAnswers] = useState<Record<string, unknown>>({});
  const [isSaving, setIsSaving] = useState(false);
  const [confirmDiscard, setConfirmDiscard] = useState(false);
  const [isDeleting, setIsDeleting] = useState(false);
  const [showEmbedModal, setShowEmbedModal] = useState(false);
  const [showCsvImport, setShowCsvImport] = useState(false);
  const { exportRef, exportMenuRef, exportMenuOpen, setExportMenuOpen, exportPopover } = useResponseExportMenu();
  const [isExporting, setIsExporting] = useState(false);
  // E2EE private-form state: 5000-row list cap info, unlock dialog, decrypted export progress.
  const [privateCapInfo, setPrivateCapInfo] = useState<{ shown: number } | null>(null);
  const [showUnlockDialog, setShowUnlockDialog] = useState(false);
  const [privateExportProgress, setPrivateExportProgress] = useState<{ fetched: number; decrypted: number; total: number | null; confirmCancel: boolean } | null>(null);
  const privateExportCancelRef = useRef(false);
  const privateExportLifecycleAbortedRef = useRef(false);
  const privateExportRunIdRef = useRef(0);

  // Abort any in-flight private CSV export if the user leaves this page or switches forms,
  // so background decryption cannot drop an unexpected plaintext CSV download onto disk later.
  useEffect(() => () => {
    privateExportLifecycleAbortedRef.current = true;
    privateExportCancelRef.current = true;
    privateExportRunIdRef.current += 1;
  }, [formId]);

  // Load form and responses
  useEffect(() => {
    if (!formId) return;
    // Guard against out-of-order responses when formId/storageMode changes mid-load.
    let cancelled = false;

    const loadData = async () => {
      setIsLoading(true);

      // Load form — prefer API to get full form with fields
      if (storageMode === 'api') {
        const result = await api.getForm(formId);
        if (cancelled) return;
        if (result.data?.form) {
          setForm(result.data.form);
        } else {
          const localForm = getForm(formId);
          if (localForm) setForm(localForm);
        }
      } else {
        const localForm = getForm(formId);
        if (localForm) setForm(localForm);
      }

      // Load responses. Privacy comes from the server-authoritative state first
      // (cached), so a private form's list cap never depends on row shapes.
      if (storageMode === 'api') {
        try {
          const privacy = await getFormPrivacyState(formId).catch(() => 'unknown' as const);
          const { responses: all, truncated, privateCap } = await fetchAllApiResponses(formId, privacy);
          if (cancelled) return;
          setResponses(all);
          setPrivateCapInfo(privateCap);
          setLoadError(null);
          if (truncated) {
            toast.error('Showing first 100,000 responses', 'This form has more responses than can be displayed at once.');
          }
        } catch (e) {
          if (cancelled) return;
          // A toast that scrolls away is not a state. Without this the table below fell
          // through to "No responses yet — share your form", telling an owner with 300
          // records that nobody had replied.
          setLoadError(e instanceof Error ? e.message : 'Unknown error');
          toast.error('Failed to load responses', e instanceof Error ? e.message : 'Unknown error');
        }
      } else {
        const localResps = localResponses(formId);
        setResponses(localResps as ResponseWithStatus[]);
      }

      if (cancelled) return;
      setIsLoading(false);
    };

    loadData();
    return () => { cancelled = true; };
  }, [formId, storageMode, getForm, localResponses]);

  // Keep the list fresh: silently refetch responses when the tab regains focus or
  // becomes visible, so a response submitted while this page was open (or in another
  // tab) appears without a manual reload. API mode only; no loading skeleton.
  const [isRefreshing, setIsRefreshing] = useState(false);
  // Track the form currently shown so a slow refetch started for a previous form
  // can't clobber the new form's data when it resolves late — /responses/:formId
  // has no route key, so this component instance is reused across formId changes.
  const formIdRef = useRef(formId);
  useLayoutEffect(() => {
    formIdRef.current = formId;
    return () => { formIdRef.current = undefined; };
  }, [formId]);
  // Mirrored so reloadResponses can tell "retry of a failed first load" (nothing on
  // screen — surface the failure) from "background refresh" (keep what we have).
  const responsesRef = useRef(responses);
  useLayoutEffect(() => { responsesRef.current = responses; }, [responses]);
  // The form being reread. Coming back to the tab fires both focus and visibilitychange.
  const reloadingRef = useRef<string | null>(null);
  const reloadResponses = useCallback(async (asked = false) => {
    if (!formId || storageMode !== 'api' || reloadingRef.current === formId) return;
    const fid = formId;
    reloadingRef.current = fid;
    setIsRefreshing(true);
    try {
      const privacy = await getFormPrivacyState(fid).catch(() => 'unknown' as const);
      const { responses: all, privateCap } = await fetchAllApiResponses(fid, privacy);
      if (formIdRef.current === fid) {
        setResponses(all); // drop stale result if navigated away
        setPrivateCapInfo(privateCap);
        setLoadError(null);
      }
    } catch (e) {
      // A background refresh keeps the current data and stays quiet. But this is also
      // the explicit Retry behind the load-failure panel, so record the failure —
      // otherwise a failed retry cleared the panel and fell through to "No responses
      // yet", which is the lie the panel exists to prevent.
      if (formIdRef.current === fid && responsesRef.current.length === 0) {
        setLoadError(e instanceof Error ? e.message : 'Unknown error');
      } else if (formIdRef.current === fid && asked) {
        // The Refresh button was pressed: rows that did not change must not look like fresh ones.
        toast.error('Could not refresh the responses', `The list is as it was before. ${e instanceof Error ? e.message : ''}`.trim());
      }
    } finally {
      if (reloadingRef.current === fid) {
        reloadingRef.current = null;
        setIsRefreshing(false);
      }
    }
  }, [formId, storageMode]);

  useEffect(() => {
    if (storageMode !== 'api') return;
    const onFocus = () => reloadResponses();
    const onVisible = () => { if (document.visibilityState === 'visible') reloadResponses(); };
    window.addEventListener('focus', onFocus);
    document.addEventListener('visibilitychange', onVisible);
    return () => {
      window.removeEventListener('focus', onFocus);
      document.removeEventListener('visibilitychange', onVisible);
    };
  }, [storageMode, reloadResponses]);

  // E2EE: for a private form the loaded rows carry ciphertext envelopes. Decrypt
  // them in the browser (vault must be unlocked) and drive every derived view off
  // the DECRYPTED rows. Plain forms pass straight through (isPrivate=false).
  const decrypted = useDecryptedResponses(formId, responses);
  const viewResponses = decrypted.rows as ResponseWithStatus[];
  const isPrivateForm = decrypted.isPrivate;
  const vaultLocked = decrypted.locked;
  const corruptRowCount = useMemo(
    () => Object.values(decrypted.errors).filter((c) => c === CORRUPT_ROW_CODE).length,
    [decrypted.errors],
  );

  // Plaintext boundary (review 2026-07-22): the edit modal holds DECRYPTED answers
  // in local state, so a vault generation change (lock / re-unlock) must close it
  // and wipe the draft IMMEDIATELY — never let decrypted state outlive the vault.
  useResetOnVaultGenerationChange(useCallback(() => {
    setIsEditModalOpen(false);
    setConfirmDiscard(false);
    setSelectedResponse(null);
    setEditedAnswers({});
  }, []));

  // Deep-link support: /responses/:formId?open=<responseId> (e.g. from Analytics'
  // Recent Responses rows) — redirect to the record's own page (replace, so
  // back returns to wherever the caller came from, not this transient URL).
  const openParamHandled = useRef(false);
  useEffect(() => {
    if (openParamHandled.current || !formId) return;
    const openId = searchParams.get('open');
    if (!openId) return;
    openParamHandled.current = true;
    navigate(`/responses/${formId}/${openId}`, { replace: true });
  }, [formId, searchParams, navigate]);

  // Measure the whole results area so filtering down to zero rows keeps the
  // same controls. Selecting fields affects only the preview, never exports.
  const displayFields = useMemo(() => (form?.fields ?? [])
    .filter(f => !['welcome_screen', 'thank_you', 'statement', 'section'].includes(f.type)), [form]);
  const now = useCurrentTime();
  const stats = useMemo(() => ({
    ...responseDays(now, viewResponses),
    total: viewResponses.length,
    avgTime: averageDuration(viewResponses),
  }), [viewResponses, now]);
  const timed = stats.avgTime > 0;
  const { ref: tableRef, count: visibleFieldCount, cards: cardMode } = useFittedColumns<HTMLDivElement>({
    itemCount: displayFields.length,
    itemMinPx: 150,
    reservedPx: timed ? 500 : 400,
    cardBelowPx: 640,
  });
  const capacity = cardMode ? 4 : visibleFieldCount;
  const chosen = fieldIds.flatMap(id => displayFields.filter(field => field.id === id));
  const defaults = useMemo(
    () => isPrivateForm ? displayFields : previewOrder(displayFields, viewResponses),
    [displayFields, viewResponses, isPrivateForm],
  );
  const visibleFields = (chosen.length ? chosen : defaults).slice(0, capacity);
  const searchInput = useRef<HTMLInputElement>(null);
  useKeyboardShortcuts({
    enabled: !isLoading && !vaultLocked && !loadError && stats.total > 0,
    shortcuts: [{
      key: '/', description: 'Search responses', action: () => {
        searchInput.current?.focus();
        searchInput.current?.select();
        searchInput.current?.scrollIntoView({ block: 'center' });
      },
    }],
  });
  const resultsPanel = useRef<HTMLDivElement>(null);
  const changePage = (page: number) => {
    change({ page });
    resultsPanel.current?.focus({ preventScroll: true });
    resultsPanel.current?.scrollIntoView({ block: 'start' });
  };
  const resetFilters = () => {
    change({ ...allResponses, page: 1 });
    searchInput.current?.focus();
  };

  // Precompute a lowercased search haystack per response ONCE (keyed on the
  // DECRYPTED rows for private forms), so typing in the search box is a cheap
  // substring scan instead of re-serializing every response's answers on every keystroke.
  const searchIndex = useMemo(
    () => viewResponses.map((r) => {
      // Also index the resolved linked-record labels so a search for "Ada Lovelace" matches a
      // Deal that links to her — the raw answers only hold the target UUID.
      const linkText = r._resolved
        ? Object.values(r._resolved).flatMap((v) => asResolvedList(v).map((x) => x.display)).join(' ')
        : '';
      // Index what the table SHOWS, not only what is stored. Choice fields store
      // `option_2` while displaying "Needs a callback", and dates store an ISO string
      // while displaying "28 Jul 2026" — so searching for the words on screen found
      // nothing. Every field is indexed, not just the columns that happen to fit.
      const safeAnswers = r.answers && typeof r.answers === 'object' && !Array.isArray(r.answers) ? r.answers : {};
      const displayText = (form?.fields ?? [])
        .map((f) => formatValue(safeAnswers[f.id], f.type, f.properties?.options, displayTz))
        .join(' ');
      // The raw JSON stays appended so pasting a stored value still matches.
      return {
        r,
        hay: (displayText + ' ' + JSON.stringify(safeAnswers) + ' ' + r.id + ' ' + linkText + ' ' + (r.tags ?? []).join(' ')).toLowerCase(),
      };
    }),
    [viewResponses, form, displayTz]
  );

  // Filter and sort responses
  const filteredResponses = useMemo(() => {
    let filtered = viewResponses;

    // Search filter
    if (searchQuery.trim()) {
      const query = searchQuery.trim().toLowerCase();
      filtered = searchIndex.filter((x) => x.hay.includes(query)).map((x) => x.r);
    }

    // Match the chart's local calendar days, including across DST changes.
    if (period !== 'all') {
      const days = period.includes('-') ? [period] : stats.series.slice(period === 'today' ? -1 : -Number(period)).map(day => day.date);
      const dates = new Set(days);
      filtered = filtered.filter(row => dates.has(dayKey(parseServerDate(row.submittedAt))));
    }

    // Status filter (review queue)
    if (statusFilter !== 'all') {
      filtered = filtered.filter((r) => (r.status || 'submitted') === statusFilter);
    }

    // Sort
    filtered = [...filtered].sort((a, b) => {
      let aVal: number;
      let bVal: number;

      if (sortField === 'submittedAt') {
        // Use parseServerDate (not raw new Date): the backend's offset-less
        // 'YYYY-MM-DD HH:MM:SS' is Invalid Date in Safari/iOS, which would collapse
        // every row to 0 and make the Date sort a no-op there.
        aVal = parseServerDate(a.submittedAt).getTime() || 0;
        bVal = parseServerDate(b.submittedAt).getTime() || 0;
      } else {
        aVal = a.completionTime || 0;
        bVal = b.completionTime || 0;
      }

      return sortDirection === 'asc' ? aVal - bVal : bVal - aVal;
    });

    return filtered;
  }, [viewResponses, searchIndex, searchQuery, period, stats.series, statusFilter, sortField, sortDirection]);

  // Pagination
  const totalPages = Math.ceil(filteredResponses.length / ITEMS_PER_PAGE);
  // Do not discard a saved page while the list is still loading on return.
  const returnIndex = view.recordId ? filteredResponses.findIndex(row => row.id === view.recordId) : -1;
  const currentPage = returnIndex < 0 ? Math.min(view.page, Math.max(1, totalPages)) : Math.floor(returnIndex / ITEMS_PER_PAGE) + 1;
  const returnButton = useRef<HTMLButtonElement>(null);
  useEffect(() => {
    if (!view.recordId || isLoading || loadError || decrypted.decrypting) return;
    // Wait for the card/table layout to settle and the shell to focus main.
    const frame = requestAnimationFrame(() => {
      const button = returnButton.current;
      if (button) {
        button.focus({ preventScroll: true });
        const rect = button.getBoundingClientRect();
        if (rect.top < 140 || rect.bottom > window.innerHeight - 100) {
          button.scrollIntoView({ block: 'center', behavior: 'instant' });
        }
      }
      change({ recordId: null, page: currentPage });
    });
    return () => cancelAnimationFrame(frame);
  }, [view.recordId, isLoading, loadError, decrypted.decrypting, currentPage, cardMode, change]);
  const paginatedResponses = useMemo(() => {
    const start = (currentPage - 1) * ITEMS_PER_PAGE;
    return filteredResponses.slice(start, start + ITEMS_PER_PAGE);
  }, [filteredResponses, currentPage]);

  // Open the record's own page (the view modal is retired — records are full pages now).
  // The record's page is handed the list as it stands (searched, filtered, in this order), so it
  // can step to the one before and the one after without coming back here. Ids only, and no more
  // than a few hundred around the one opened: router state is kept in the browser's history.
  const handleView = (response: ResponseWithStatus) => {
    const at = filteredResponses.findIndex((each) => each.id === response.id);
    const from = Math.max(0, at - 250);
    const responseIds = at < 0 ? [] : filteredResponses.slice(from, at + 251).map((each) => each.id);
    navigate(`/responses/${formId}/${response.id}`, { state: { responseIds, fromList: true } });
  };

  const canEditRow = (response: ResponseWithStatus): boolean => {
    const r = response as { _encrypted?: boolean; _decryptError?: string };
    if (r._decryptError) return false;
    if (isPrivateForm && (vaultLocked || decrypted.decrypting || !r._encrypted)) return false;
    return true;
  };

  // Handle edit response
  const handleEdit = (response: ResponseWithStatus) => {
    // Never open the editor on a private record that is locked, still decrypting,
    // not decrypted yet, or failed to decrypt — its answers are placeholders/ciphertext.
    if (!canEditRow(response)) return;
    setSelectedResponse(response);
    setEditedAnswers(response.answers && typeof response.answers === 'object' && !Array.isArray(response.answers) ? { ...response.answers } : {});
    setIsEditModalOpen(true);
  };

  const editDirty = isEditModalOpen && !!selectedResponse && answersChanged(selectedResponse.answers, editedAnswers);
  const closeEdit = () => {
    if (isSaving) return;
    if (editDirty) setConfirmDiscard(true); else setIsEditModalOpen(false);
  };
  useEffect(() => {
    if (!editDirty) return;
    const warn = (e: BeforeUnloadEvent) => { e.preventDefault(); e.returnValue = ''; };
    window.addEventListener('beforeunload', warn);
    return () => window.removeEventListener('beforeunload', warn);
  }, [editDirty]);

  // Handle save edit
  const handleSaveEdit = async () => {
    if (!selectedResponse || !formId) return;

    setIsSaving(true);
    try {
      // PRIVATE form: re-seal the COMPLETE record (rev+1) and CAS on expectedRev.
      // Fail closed — never fall through to the plaintext update endpoint.
      const enc = selectedResponse as unknown as { _encrypted?: boolean; _rev?: number; _encMeta?: { completionTime?: number; language?: string; clientAt?: string } };
      if (isPrivateForm) {
        if (!enc._encrypted || vaultLocked || decrypted.decrypting) {
          toast.error('Cannot update encrypted response', 'Unlock your vault and wait for decryption to finish before saving.');
          return;
        }
        const expectedRev = enc._rev ?? 1;
        const inner = {
          v: 1 as const,
          answers: editedAnswers,
          ...(enc._encMeta ? { meta: enc._encMeta } : {}),
        };
        const { envelope, generation } = await sealResponseForUpdate(formId, selectedResponse.id, expectedRev, inner);
        const res = await api.updateEncryptedResponse(formId, selectedResponse.id, envelope, expectedRev);
        if (!res.ok) {
          const body = (res.body ?? {}) as { code?: string; message?: string };
          toast.error(
            body.code === 'revision_conflict' ? 'This record changed elsewhere' : 'Failed to update response',
            body.code === 'revision_conflict' ? 'Reload the page and re-apply your edit.' : (body.message ?? 'Please try again.'),
          );
          return;
        }
        await cacheCommittedResponse(formId, envelope, inner, generation);
        // Swap the stored envelope so the row re-decrypts at the new rev.
        setResponses((prev) => prev.map((r) => (r.id === selectedResponse.id ? { ...r, answers: envelope as unknown as Record<string, unknown> } : r)));
        toast.success('Response updated', 'Changes saved successfully');
        setIsEditModalOpen(false);
        return;
      }
      if (storageMode === 'api') {
        const result = await api.updateResponse(formId, selectedResponse.id, {
          answers: editedAnswers,
        });
        if (result.error) {
          toast.error('Failed to update response', result.error);
          return;
        }
        setResponses((prev) =>
          prev.map((r) =>
            r.id === selectedResponse.id ? { ...r, answers: editedAnswers } : r
          )
        );
      } else {
        updateLocalResponse(selectedResponse.id, editedAnswers);
        setResponses((prev) =>
          prev.map((r) =>
            r.id === selectedResponse.id ? { ...r, answers: editedAnswers } : r
          )
        );
      }
      toast.success('Response updated', 'Changes saved successfully');
      setIsEditModalOpen(false);
    } catch {
      toast.error('Failed to save', 'An error occurred while saving');
    } finally {
      setIsSaving(false);
    }
  };

  // Handle delete confirmation
  const handleDeleteConfirm = (response: ResponseWithStatus) => {
    setSelectedResponse(response);
    setIsDeleteModalOpen(true);
  };

  // Handle delete
  const handleDelete = async () => {
    if (!selectedResponse || !formId || isDeleting) return;
    setIsDeleting(true);
    try {
      if (storageMode === 'api') {
        const result = await api.deleteResponse(formId, selectedResponse.id);
        if (result.error) {
          toast.error('Failed to delete', result.error);
          return;
        }
      } else {
        deleteLocalResponse(selectedResponse.id);
      }

      setResponses((prev) => prev.filter((r) => r.id !== selectedResponse.id));
      toast.success('Response deleted', 'The response has been removed');
      setIsDeleteModalOpen(false);
    } catch {
      toast.error('Failed to delete', 'An error occurred');
    } finally {
      setIsDeleting(false);
    }
  };

  // Client-side export of exactly what's shown (search, date and status filters).
  const handleExportFilteredCsv = () => {
    setExportMenuOpen(false);
    if (!form || filteredResponses.length === 0) return;

    // The preview field selection does not restrict CSV columns.
    const allExportFields = form.fields.filter(
      (f) => !['welcome_screen', 'thank_you', 'statement', 'section'].includes(f.type)
    );
    const headers = ['ID', 'Submitted At', 'Status', ...allExportFields.map((f) => f.label)];
    const rows = filteredResponses.map((r) => [
      r.id,
      formatDateTimeInZone(r.submittedAt, displayTz),
      r.status ?? 'submitted',
      ...allExportFields.map((f) =>
        f.type === 'linked_record'
          ? linkedText(linksFor(r, f.id))
          : formatValue(r.answers[f.id], f.type, f.properties?.options, displayTz)
      ),
    ]);

    // Formula-injection safe, numbers left as numbers (lib/csv.ts).
    const csv = [headers.map(csvEscapeCell).join(','), ...rows.map((row) => row.map(csvEscapeCell).join(','))].join('\n');

    // Prepend a UTF-8 BOM so Excel reads non-ASCII correctly (matches backend export).
    const blob = new Blob(['\uFEFF' + csv], { type: 'text/csv;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `${sanitizeFilename(form.title)}-responses.csv`;
    a.click();
    URL.revokeObjectURL(url);
    toast.success('Export ready', 'Your CSV download has started.');
  };

  // PRIVATE forms: the server only holds ciphertext, so a full CSV export is a
  // full paged fetch + browser decrypt (plan SS10) - no search cap, cancel names
  // the file '-partial'.
  const handleExportPrivateCsv = async () => {
    if (!form) return;
    setExportMenuOpen(false);
    const runId = ++privateExportRunIdRef.current;
    const vaultGenAtStart = useVaultStore.getState().generation;
    privateExportCancelRef.current = false;
    privateExportLifecycleAbortedRef.current = false;
    const isAbortedByLifecycle = () =>
      privateExportLifecycleAbortedRef.current
      || privateExportRunIdRef.current !== runId
      || useVaultStore.getState().generation !== vaultGenAtStart
      || useVaultStore.getState().status !== 'unlocked';
    setPrivateExportProgress({ fetched: 0, decrypted: 0, total: null, confirmCancel: false });
    try {
      const result = await exportPrivateFormCsv(
        {
          fetchPage: async (offset, limit) => {
            const r = await api.getResponses(form.id, { limit, offset });
            // Failure integrity (review 2026-07-22): a failed or misshapen page
            // ABORTS the export — it must never pass for an empty final page.
            if (r.error || !Array.isArray(r.data?.responses)) {
              throw new Error(`Could not fetch a page of responses (${r.error ?? `server error ${r.status ?? ''}`}). The export was aborted — no file was produced.`);
            }
            const rows = (r.data?.responses ?? []).map((x) => {
              const row = x as unknown as { id: string; answers: Record<string, unknown>; submittedAt: string; status?: string };
              return { id: row.id, answers: row.answers, submittedAt: row.submittedAt, status: row.status };
            });
            return { rows, count: r.data?.count ?? null };
          },
          decryptRows: (rows) => openResponsesForForm(form.id, rows),
          formatDate: (iso) => formatDateTimeInZone(iso, displayTz),
        },
        {
          fields: form.fields,
          displayTz,
          onProgress: (p) => {
            if (!isAbortedByLifecycle()) {
              setPrivateExportProgress((prev) => ({ ...p, confirmCancel: prev?.confirmCancel ?? false }));
            }
          },
          shouldCancel: () => privateExportCancelRef.current || isAbortedByLifecycle(),
        },
      );
      if (isAbortedByLifecycle()) return;
      const suffix = result.partial ? '-partial' : '';
      const blob = new Blob(['\ufeff' + result.csv], { type: 'text/csv;charset=utf-8' });
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = `${sanitizeFilename(form.title)}-responses${suffix}.csv`;
      a.click();
      URL.revokeObjectURL(url);
      toast.success(result.partial ? 'Partial export ready' : 'Export ready', `${result.rowCount} record${result.rowCount === 1 ? '' : 's'} decrypted.`);
    } catch (e) {
      if (!isAbortedByLifecycle()) {
        toast.error('Export failed', e instanceof Error ? e.message : 'Could not export responses.');
      }
    } finally {
      if (privateExportRunIdRef.current === runId) {
        setPrivateExportProgress(null);
      }
    }
  };

  // Server-side exports of the FULL dataset \u2014 the same endpoints Analytics uses.
  const handleExportServerCsv = async () => {
    if (!form) return;
    setExportMenuOpen(false);
    setIsExporting(true);
    try {
      const blob = await api.exportResponses(form.id);
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = `${sanitizeFilename(form.title)}-responses.csv`;
      a.click();
      URL.revokeObjectURL(url);
      toast.success('Export ready', 'Your CSV download has started.');
    } catch (error) {
      toast.error('Export failed', error instanceof Error ? error.message : 'Could not export responses.');
    } finally {
      setIsExporting(false);
    }
  };

  const handleExportJson = async () => {
    if (!form) return;
    setExportMenuOpen(false);
    setIsExporting(true);
    try {
      await api.downloadJson(form.id, form.title);
      toast.success('Export ready', 'Your JSON download has started.');
    } catch (error) {
      toast.error('Export failed', error instanceof Error ? error.message : 'Could not export JSON.');
    } finally {
      setIsExporting(false);
    }
  };

  const handleExportSqlite = async () => {
    if (!form) return;
    setExportMenuOpen(false);
    setIsExporting(true);
    try {
      await api.downloadSqlite(form.id, form.title);
      toast.success('Export ready', 'Your SQLite download has started.');
    } catch (error) {
      toast.error('Export failed', error instanceof Error ? error.message : 'Could not export SQLite database.');
    } finally {
      setIsExporting(false);
    }
  };

  // History-aware back: return to wherever the user came from; fall back to this
  // form's analytics page on a fresh deep link with no in-app history.
  const goBack = () => {
    if (location.key !== 'default') navigate(-1);
    else navigate(`/analytics/${formId}`);
  };

  // Resolved linked-record labels for a field on a given response (empty if none/unresolved).
  const linksFor = (response: ResponseWithStatus, fieldId: string): ResolvedLink[] =>
    asResolvedList(response._resolved?.[fieldId]);  // Format date (server timestamps are UTC) in the viewer's display timezone.
  const formatDate = (dateStr: string) => {
    const date = parseServerDate(dateStr);
    return date.toLocaleDateString(undefined, {
      month: 'short',
      day: 'numeric',
      year: 'numeric',
      hour: '2-digit',
      minute: '2-digit',
      timeZone: displayTz,
    });
  };

  // Toggle sort
  const toggleSort = (field: 'submittedAt' | 'completionTime') => {
    change({ sortField: field, sortDirection: sortField === field && sortDirection === 'desc' ? 'asc' : 'desc', page: 1 });
  };

  if (isLoading) {
    return (
      <div className="min-h-screen transition-colors">
        <Header title="Responses" />
        <div className="flex-1 w-full px-4 pb-24 pt-4 sm:px-6" aria-busy="true" aria-label="Loading responses">
          <div className="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
            {Array.from({ length: 4 }).map((_, i) => (
              <div key={i} className="rounded-xl border border-gray-200/80 dark:border-white/[0.06] bg-white dark:bg-slate-900/50 p-4 flex items-center gap-3">
                <Skeleton className="h-10 w-10 rounded-lg flex-shrink-0" />
                <div className="space-y-2 flex-1"><Skeleton className="h-5 w-12" /><Skeleton className="h-3 w-20" /></div>
              </div>
            ))}
          </div>
          <Skeleton className="h-11 w-full rounded-lg mb-6" />
          <div className="space-y-3">
            {Array.from({ length: 5 }).map((_, i) => <ListRowSkeleton key={i} />)}
          </div>
        </div>
      </div>
    );
  }

  if (!form) {
    return (
      <div className="min-h-screen transition-colors">
        <Header title="Responses" />
        <EmptyState
          icon={Inbox}
          title="Form not found"
          heading="h2"
          description="The form you're looking for doesn't exist or has been deleted."
          action={<Button onClick={() => navigate('/')}>Go to Home</Button>}
        />
      </div>
    );
  }

  return (
    <div className="min-h-screen transition-colors">
      <Header
        title="Responses"
        actions={
          // Labels and the secondary actions are gated on the HEADER's own width
          // (@…/header), never the viewport: `main` is inset by the sidebar and the
          // docked chat, so `lg:` revealed the labels at exactly the widths where the
          // header had least room and the account menu was silently clipped away.
          // Share and Import both need a desktop (an embed target, a file to pick), so
          // a phone-width header drops them rather than crowding the primary actions.
          <div className="flex gap-1.5 sm:gap-2">
            {storageMode === 'api' && (
              <Button variant="outline" size="sm" onClick={() => { void reloadResponses(true); }} disabled={isRefreshing} title="Refresh responses">
                <RefreshCw className={`h-4 w-4${isRefreshing ? ' animate-spin' : ''}`} />
                <span className="ml-2 hidden @4xl/header:inline">Refresh</span>
              </Button>
            )}
            <Button variant="outline" size="sm" onClick={() => setShowEmbedModal(true)} title="Share & Embed" className="hidden @lg/header:flex">
              <Share2 className="h-4 w-4" />
              <span className="ml-2 hidden @4xl/header:inline">Share</span>
            </Button>
            {!isPrivateForm && (
              <Button variant="outline" size="sm" onClick={() => setShowCsvImport(true)} title="Import CSV" className="hidden @lg/header:flex">
                <Upload className="h-4 w-4" />
                <span className="ml-2 hidden @4xl/header:inline">Import</span>
              </Button>
            )}
            <div className="relative" ref={exportRef}>
              <Button
                aria-label="Export responses"
                size="sm"
                onClick={() => setExportMenuOpen((open) => !open)}
                disabled={isExporting || responses.length === 0}
                title={responses.length === 0 ? 'No responses to export' : 'Export responses'}
                aria-haspopup="menu"
                aria-expanded={exportMenuOpen}
              >
                {isExporting ? (
                  <Loader2 className="h-4 w-4 animate-spin" />
                ) : (
                  <Download className="h-4 w-4" />
                )}
                <span className="ml-2 hidden @4xl/header:inline">Export</span>
                <ChevronDown className="h-4 w-4 ml-1" />
              </Button>
              {exportMenuOpen && exportPopover && createPortal(
                <div
                  ref={exportMenuRef}
                  role="menu"
                  aria-label="Export options"
                  style={exportPopover.style}
                  className="bg-white dark:bg-slate-900 rounded-xl shadow-2xl shadow-gray-900/15 dark:shadow-black/50 border border-gray-200/80 dark:border-slate-700 py-1 z-[200] overflow-y-auto"
                >
                  {/* Private forms: server exports are ciphertext (§9.2 refuses the
                      answer-bearing ones). Offer a full-decrypt CSV instead; SQLite
                      (ciphertext bundle) stays available. */}
                  {storageMode === 'api' && isPrivateForm && (
                    <button
                      role="menuitem"
                      tabIndex={-1}
                      type="button"
                      onClick={handleExportPrivateCsv}
                      disabled={vaultLocked}
                      title={vaultLocked ? 'Unlock your vault to export' : 'Fetch and decrypt every record, then export CSV'}
                      className="w-full px-3 py-2 text-sm text-left hover:bg-gray-50 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary-500 max-sm:min-h-11 dark:hover:bg-slate-800 flex items-center gap-2 text-gray-700 dark:text-slate-300 transition-colors cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed disabled:hover:bg-transparent"
                    >
                      <Download className="h-4 w-4 text-purple-500 dark:text-purple-400" />
                      Spreadsheet (.csv) — every record, decrypted
                    </button>
                  )}
                  {storageMode === 'api' && !isPrivateForm && (
                    <>
                      <button
                        role="menuitem"
                        tabIndex={-1}
                        type="button"
                        onClick={handleExportServerCsv}
                        className="w-full px-3 py-2 text-sm text-left hover:bg-gray-50 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary-500 max-sm:min-h-11 dark:hover:bg-slate-800 flex items-center gap-2 text-gray-700 dark:text-slate-300 transition-colors cursor-pointer"
                      >
                        <Download className="h-4 w-4 text-purple-500 dark:text-purple-400" />
                        Spreadsheet (.csv) — opens in Excel or Sheets
                      </button>
                      <button
                        role="menuitem"
                        tabIndex={-1}
                        type="button"
                        onClick={handleExportJson}
                        className="w-full px-3 py-2 text-sm text-left hover:bg-gray-50 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary-500 max-sm:min-h-11 dark:hover:bg-slate-800 flex items-center gap-2 text-gray-700 dark:text-slate-300 transition-colors cursor-pointer"
                      >
                        <FileJson className="h-4 w-4 text-green-500 dark:text-green-400" />
                        Data file (.json) — for developers
                      </button>
                    </>
                  )}
                  {storageMode === 'api' && (
                    <button
                      role="menuitem"
                      tabIndex={-1}
                      type="button"
                      onClick={handleExportSqlite}
                      className="w-full px-3 py-2 text-sm text-left hover:bg-gray-50 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary-500 max-sm:min-h-11 dark:hover:bg-slate-800 flex items-center gap-2 text-gray-700 dark:text-slate-300 transition-colors cursor-pointer"
                    >
                      <Database className="h-4 w-4 text-blue-500 dark:text-blue-400" />
                      Database file (.sqlite){isPrivateForm ? ' — still encrypted' : ''}
                    </button>
                  )}
                  <button
                    role="menuitem"
                    tabIndex={-1}
                    type="button"
                    onClick={handleExportFilteredCsv}
                    disabled={filteredResponses.length === 0 || vaultLocked || (isPrivateForm && decrypted.decrypting)}
                    title={vaultLocked ? 'Unlock your vault to export' : isPrivateForm && decrypted.decrypting ? 'Wait for responses to finish decrypting' : filteredResponses.length === 0 ? 'No responses match the current filters' : 'Export only the rows matching the current filters'}
                    className="w-full px-3 py-2 text-sm text-left hover:bg-gray-50 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary-500 max-sm:min-h-11 dark:hover:bg-slate-800 flex items-center gap-2 text-gray-700 dark:text-slate-300 transition-colors cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed disabled:hover:bg-transparent"
                  >
                    <Filter className="h-4 w-4 text-amber-500 dark:text-amber-400" />
                    Filtered CSV ({filteredResponses.length.toLocaleString()} {filteredResponses.length === 1 ? 'record' : 'records'})
                  </button>
                  {/* Only the last option respects the search/status filters. That was
                      never stated, so an owner who had filtered to 12 rows could get all
                      300 and not notice. */}
                  <p role="note" className="border-t border-gray-100 px-3 py-2 text-[11px] text-gray-500 dark:border-slate-800 dark:text-slate-400">
                    Only the filtered CSV respects your filters. Other exports include all records.
                  </p>
                </div>,
                document.body,
              )}
            </div>
          </div>
        }
      />

      <div className="@container flex-1 w-full px-4 pb-24 pt-4 sm:px-6">
        <ResponseHeading active="responses" title={form.title} id={form.id} onBack={goBack} />

        {/* E2EE: locked vault - private data is hidden until unlocked. */}
        {isPrivateForm && vaultLocked && (
          <div className="mb-6 flex flex-col sm:flex-row sm:items-center gap-3 rounded-xl border border-amber-300 dark:border-amber-500/40 bg-amber-50 dark:bg-amber-500/10 p-4">
            <Lock className="h-5 w-5 text-amber-600 dark:text-amber-400 flex-shrink-0" />
            <p className="flex-1 text-sm text-amber-800 dark:text-amber-200">
              🔒 This form is end-to-end encrypted. Unlock your vault to view and search its responses.
            </p>
            <Button size="sm" onClick={() => setShowUnlockDialog(true)}>Unlock vault</Button>
          </div>
        )}

        {/* E2EE: progressive-fetch cap banner (plan SS10) - never a silent partial. */}
        {isPrivateForm && !vaultLocked && privateCapInfo && (
          <div className="mb-6 rounded-xl border border-blue-200 dark:border-blue-500/30 bg-blue-50 dark:bg-blue-500/10 p-3 text-sm text-blue-800 dark:text-blue-200">
            Showing and searching the first {privateCapInfo.shown.toLocaleString()} records; this form has more. Use the decrypted spreadsheet export for the complete set.
          </div>
        )}

        {/* E2EE corruption banner: a private form must hold ONLY envelopes — any
            plaintext-shaped row is server-side corruption/tampering, surfaced loudly
            (never rendered as plaintext, never silently skipped). */}
        {isPrivateForm && !vaultLocked && corruptRowCount > 0 && (
          <div className="mb-6 rounded-xl border border-red-300 dark:border-red-500/40 bg-red-50 dark:bg-red-500/10 p-3 text-sm text-red-800 dark:text-red-200" role="alert">
            {corruptRowCount} record{corruptRowCount === 1 ? '' : 's'} in this encrypted form {corruptRowCount === 1 ? 'is' : 'are'} stored WITHOUT encryption — this should be impossible and indicates corruption or tampering. {corruptRowCount === 1 ? 'It was' : 'They were'} not displayed.
          </div>
        )}

        {!loadError && stats.total > 0 && (
          <div ref={tableRef}>
            <ResponseMetrics metrics={[
              { icon: Users, label: 'Total responses', value: stats.total },
              { icon: Calendar, label: 'Today', value: stats.today },
              { icon: CalendarDays, label: 'Last 7 days', value: stats.thisWeek, change: stats.pct },
              { icon: Timer, label: 'Average time', value: formatDuration(stats.avgTime), help: 'Includes only records with a measured duration.' },
            ]} />
            <div className="mb-2 flex flex-wrap items-center gap-2">
              <div className="relative min-w-0 flex-1">
                <Search className="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-slate-500 dark:text-slate-400" aria-hidden="true" />
                <input data-bot-showcase="responses-search" ref={searchInput} placeholder="Search answers" aria-label="Search responses" aria-keyshortcuts="/"
                  value={searchQuery}
                  disabled={isPrivateForm && vaultLocked}
                  title={isPrivateForm && vaultLocked ? 'Unlock your vault to search' : 'Search answers, tags and response IDs'}
                  onChange={e => change({ searchQuery: e.target.value, page: 1 })}
                  onKeyDown={e => {
                    if (e.key === 'Escape' && !e.nativeEvent.isComposing) { change({ searchQuery: '', page: 1 }); }
                  }}
                  className="h-11 w-full rounded-lg border border-slate-300 bg-white pl-10 pr-3 text-slate-900 placeholder:text-slate-500 focus:outline-2 focus:outline-primary-500 disabled:opacity-50 [&:not(:placeholder-shown)]:pr-11 sm:text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-white dark:placeholder:text-slate-400"
                />
                {!searchQuery && !vaultLocked && <kbd aria-hidden="true" className="pointer-events-none absolute right-3 top-1/2 hidden -translate-y-1/2 rounded border border-slate-200 px-1.5 py-0.5 text-xs text-slate-500 @3xl:block dark:border-slate-700 dark:text-slate-400">/</kbd>}
                {searchQuery && (
                  <button type="button" aria-label="Clear search" onClick={() => { change({ searchQuery: '', page: 1 }); searchInput.current?.focus(); }}
                    className="absolute inset-y-0 right-0 grid size-11 cursor-pointer place-items-center rounded-lg text-slate-500 hover:text-primary-700 focus-visible:outline-2 focus-visible:outline-primary-500 dark:text-slate-400 dark:hover:text-primary-300">
                    <X className="size-4" aria-hidden="true" />
                  </button>
                )}
              </div>
              {displayFields.length > 1 && (
                <ResponseFields fields={displayFields} visible={visibleFields} capacity={capacity} onChange={ids => change({ fieldIds: ids })} />
              )}
              <div className="flex w-full flex-wrap gap-2 @2xl:w-auto">
                <select data-bot-showcase="responses-dates" aria-label="Filter by submission date" value={period} title="Submission dates use your device’s time zone, as in Analytics."
                  onChange={event => change({ period: event.target.value as Period, page: 1 })}
                  className={cn('h-11 min-w-0 flex-1 basis-[8.5rem] cursor-pointer rounded-lg border px-2 text-sm font-medium focus:outline-2 focus:outline-primary-500 @2xl:flex-auto',
                    period === 'all' ? 'border-slate-300 bg-white text-slate-700 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200' :
                    'border-primary-500 bg-primary-50 text-primary-800 dark:bg-slate-900 dark:text-primary-300')}>
                  <option value="all">All dates</option>
                  <option value="today">Today</option>
                  {chartRanges.map(days => <option key={days} value={days}>Last {days} days</option>)}
                  {period.includes('-') && <option value={period}>{stats.series.find(d => d.date === period)?.day ?? period}</option>}
                </select>
                <select
                  value={statusFilter}
                  onChange={e => change({ statusFilter: e.target.value, page: 1 })}
                  aria-label="Filter by status"
                  className="h-11 min-w-0 flex-1 basis-[8.5rem] cursor-pointer rounded-lg border border-slate-300 bg-white px-2 text-sm font-medium @2xl:flex-auto text-slate-700 focus:outline-2 focus:outline-primary-500 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200"
                >
                  <option value="all">All statuses</option>
                  {STATUS_OPTIONS.map((s) => (
                    <option key={s} value={s}>{s.charAt(0).toUpperCase() + s.slice(1)}</option>
                  ))}
                </select>
                {/* Desktop sorts from the Date/Time table headers; the card view has no
                    headers, so keep a compact sort control here for that mode only. */}
                {cardMode && (
                  <select
                    value={`${sortField}-${sortDirection}`}
                    onChange={(e) => {
                      const [field, direction] = e.target.value.split('-') as ['submittedAt' | 'completionTime', 'asc' | 'desc'];
                      change({ sortField: field, sortDirection: direction, page: 1 });
                    }}
                    aria-label="Sort responses"
                    className="h-11 min-w-0 flex-1 basis-[8.5rem] cursor-pointer rounded-lg border border-slate-300 bg-white px-2 text-sm font-medium @2xl:flex-auto text-slate-700 focus:outline-2 focus:outline-primary-500 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200"
                  >
                    <option value="submittedAt-desc">Newest first</option>
                    <option value="submittedAt-asc">Oldest first</option>
                    {timed && <option value="completionTime-desc">Longest time</option>}
                    {timed && <option value="completionTime-asc">Shortest time</option>}
                  </select>
                )}
              </div>
            </div>
            {(searchQuery.trim() || period !== 'all' || statusFilter !== 'all') && (
              <div className="mb-2 flex items-center justify-between text-sm text-slate-600 dark:text-slate-300">
                <span role="status">{filteredResponses.length.toLocaleString()} of {stats.total.toLocaleString()} responses</span>
                {filteredResponses.length > 0 && <Button variant="ghost" size="sm" onClick={resetFilters}>Clear filters</Button>}
              </div>
            )}
          </div>
        )}

        {loadError ? (
          <LoadFailure
            title="We couldn't load this form's responses"
            message={loadError}
            onRetry={() => { setLoadError(null); reloadResponses(); }}
          />
        ) : responses.length === 0 ? (
          <Card>
            <CardContent className="p-0">
              <EmptyState
                icon={Inbox}
                title="No responses yet"
                description={isPrivateForm ? 'Share this form to start collecting encrypted responses.' : 'Share this form or import existing records from a CSV file.'}
                action={
                  <div className="flex flex-wrap justify-center gap-2">
                    <Button leftIcon={<Share2 className="size-4" />} onClick={() => setShowEmbedModal(true)}>Share form</Button>
                    {!isPrivateForm && <Button variant="outline" leftIcon={<Upload className="size-4" />} onClick={() => setShowCsvImport(true)}>Import CSV</Button>}
                  </div>
                }
              />
            </CardContent>
          </Card>
        ) : filteredResponses.length === 0 ? (
          <Card>
            <CardContent className="p-0">
              <EmptyState
                icon={Search}
                title="No responses match your filters"
                description="Try a different search, date or status."
                action={<Button variant="outline" onClick={resetFilters}>Clear filters</Button>}
              />
            </CardContent>
          </Card>
        ) : (
          <Card ref={resultsPanel} role="region" aria-label={`Responses, page ${currentPage} of ${totalPages}`} tabIndex={-1}
            className="scroll-mt-[calc(var(--fl-workspace-header-h,4rem)+var(--fl-nav-top,0px)+var(--fl-system-top,0px)+var(--fl-demo-banner-h,0px)+.5rem)] overflow-clip border-slate-200 bg-white focus-visible:outline-2 focus-visible:outline-primary-500 dark:border-slate-700 dark:bg-slate-900/50">
            {/* Stacked cards once the table is too narrow for even one field column. */}
            {cardMode ? (
            <ul className="divide-y divide-gray-200 dark:divide-slate-800">
              {paginatedResponses.map((response) => (
                // The whole card opens the record. Keep edit and delete separate.
                <li key={response.id} className="relative p-3">
                  <div>
                    <div className="flex min-h-11 flex-wrap items-center gap-x-2 gap-y-1 pr-[5.5rem]">
                      <button type="button" onClick={() => handleView(response)}
                        ref={view.recordId === response.id ? returnButton : undefined}
                        aria-label={`View response details, ${formatDate(response.submittedAt)}`}
                        className="inline-flex cursor-pointer items-center gap-1.5 rounded text-left text-sm font-semibold text-slate-900 after:absolute after:inset-0 focus-visible:outline-2 focus-visible:outline-primary-500 dark:text-white">
                        <Eye className="size-3.5 shrink-0 text-primary-600 dark:text-primary-300" aria-hidden="true" />
                        {formatDate(response.submittedAt)}
                      </button>
                      <Badge variant={statusBadgeVariant(response.status || 'submitted')} className="rounded-full">
                        {formatStatusLabel(response.status || 'submitted')}
                      </Badge>
                    </div>
                    {response.tags && response.tags.length > 0 && (
                      <div className="mt-1 flex flex-wrap gap-1">
                        {response.tags.map((tag) => (
                          <Badge key={tag} className="max-w-full"><span className="truncate">{tag}</span></Badge>
                        ))}
                      </div>
                    )}
                    {/* Each answer's name over its value, two to a line, as the rows of an app's table are on a phone. */}
                    <dl className={cn('mt-2 grid gap-x-4 gap-y-1.5', visibleFields.length > 1 && 'grid-cols-2')}>
                      {visibleFields.map((field, fieldIndex) => (
                        <div key={field.id} className="min-w-0">
                          <dt className="truncate text-xs text-slate-500 dark:text-slate-400">{field.label}</dt>
                          <dd className="line-clamp-2 text-sm text-gray-900 [overflow-wrap:anywhere] dark:text-slate-100">
                            {/* Locked vault: rows render the lock text, never decrypted bytes. */}
                            {isPrivateForm && vaultLocked
                              ? (fieldIndex === 0 ? '🔒 Encrypted — unlock to view' : '—')
                              : (response as { _decryptError?: string })._decryptError
                                ? (fieldIndex === 0
                                  ? <span className="text-red-600 dark:text-red-400">{rowErrorText((response as { _decryptError?: string })._decryptError)}</span>
                                  : '—')
                                : field.type === 'linked_record'
                                  ? linkedText(linksFor(response, field.id))
                                  : formatValue(response.answers[field.id], field.type, field.properties?.options, displayTz)}
                          </dd>
                        </div>
                      ))}
                    </dl>
                    {timed && <p className="mt-2 text-xs text-gray-500 dark:text-slate-400">Duration {formatDuration(response.completionTime)}</p>}
                    <div className="absolute right-1.5 top-1.5 flex flex-shrink-0">
                      <button
                        onClick={() => handleEdit(response)}
                        disabled={!canEditRow(response)}
                        className="flex min-h-11 min-w-11 items-center justify-center rounded-lg text-gray-500 transition-colors hover:bg-blue-50 hover:text-blue-600 cursor-pointer disabled:opacity-40 disabled:cursor-not-allowed disabled:hover:bg-transparent disabled:hover:text-gray-500 dark:hover:bg-blue-500/10"
                        aria-label="Edit response"
                        title={isPrivateForm && vaultLocked ? 'Unlock your vault to edit' : isPrivateForm && decrypted.decrypting ? 'Decrypting responses…' : (response as { _decryptError?: string })._decryptError ? 'This record could not be decrypted' : 'Edit response'}
                      >
                        <Edit2 className="h-4 w-4" />
                      </button>
                      <button onClick={() => handleDeleteConfirm(response)} className="flex min-h-11 min-w-11 items-center justify-center rounded-lg text-gray-500 transition-colors hover:bg-red-50 hover:text-red-600 cursor-pointer dark:hover:bg-red-500/10" aria-label="Delete response">
                        <Trash2 className="h-4 w-4" />
                      </button>
                    </div>
                  </div>
                </li>
              ))}
            </ul>
            ) : (
            <div>
              <table className="w-full table-fixed">
                <caption className="sr-only">Responses to {form.title}</caption>
                <thead className="sticky top-[calc(var(--fl-workspace-header-h,4rem)+var(--fl-nav-top,0px)+var(--fl-system-top,0px)+var(--fl-demo-banner-h,0px))] z-10 border-b border-slate-200 bg-slate-100 dark:border-slate-700 dark:bg-slate-800">
                  <tr>
                    <th
                      aria-sort={sortField === 'submittedAt' ? (sortDirection === 'asc' ? 'ascending' : 'descending') : undefined}
                      className="px-3 py-2 text-left w-44"
                    >
                      <button
                        type="button"
                        onClick={() => toggleSort('submittedAt')}
                        className="group inline-flex items-center gap-1 rounded text-xs font-semibold text-slate-600 dark:text-slate-300 hover:text-gray-700 dark:hover:text-slate-300 transition-colors cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
                      >
                        Submitted
                        {sortField === 'submittedAt' ? (
                          sortDirection === 'asc' ? <ArrowUp className="h-3.5 w-3.5" aria-hidden="true" /> : <ArrowDown className="h-3.5 w-3.5" aria-hidden="true" />
                        ) : (
                          <ArrowUpDown className="h-3.5 w-3.5 opacity-40 group-hover:opacity-70 transition-opacity" aria-hidden="true" />
                        )}
                      </button>
                    </th>
                    {visibleFields.map((field) => (
                      <th
                        key={field.id}
                        className="px-3 py-2 text-left text-xs font-semibold text-slate-600 dark:text-slate-300"
                        title={field.label}
                      >
                        <span className="truncate block">{field.label}</span>
                      </th>
                    ))}
                    {timed && <th
                      aria-sort={sortField === 'completionTime' ? (sortDirection === 'asc' ? 'ascending' : 'descending') : undefined}
                      className="px-3 py-2 text-left w-24"
                    >
                      <button
                        type="button"
                        onClick={() => toggleSort('completionTime')}
                        className="group inline-flex items-center gap-1 rounded text-xs font-semibold text-slate-600 dark:text-slate-300 hover:text-gray-700 dark:hover:text-slate-300 transition-colors cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
                      >
                        Duration
                        {sortField === 'completionTime' ? (
                          sortDirection === 'asc' ? <ArrowUp className="h-3.5 w-3.5" aria-hidden="true" /> : <ArrowDown className="h-3.5 w-3.5" aria-hidden="true" />
                        ) : (
                          <ArrowUpDown className="h-3.5 w-3.5 opacity-40 group-hover:opacity-70 transition-opacity" aria-hidden="true" />
                        )}
                      </button>
                    </th>}
                    <th className="px-3 py-2 text-left text-xs font-semibold text-slate-600 dark:text-slate-300 w-28">
                      Status
                    </th>
                    {/* Three 32px buttons and their gaps: narrower, they ran over the status beside them. */}
                    <th className="px-3 py-2 text-right text-xs font-semibold text-slate-600 dark:text-slate-300 w-32">
                      Actions
                    </th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-gray-200 dark:divide-slate-800 bg-white dark:bg-slate-900/20">
                  {paginatedResponses.map((response) => (
                    <tr
                      key={response.id}
                      onClick={() => handleView(response)}
                      title="Open this response"
                      className="cursor-pointer transition-colors focus-within:bg-primary-50 hover:bg-slate-50 dark:focus-within:bg-primary-400/10 dark:hover:bg-white/[0.04]"
                    >
                      {/* A row is about 40px tall: twice as many responses to a screen as the 77px rows gave. */}
                      <td className="px-3 py-1.5 text-[13px] text-gray-900 dark:text-white">
                        <span className="block text-slate-600 tabular-nums dark:text-slate-300">{formatDate(response.submittedAt)}</span>
                        {response.tags && response.tags.length > 0 && (
                          <span className="mt-1 flex flex-wrap gap-1">
                            {response.tags.map((tag) => (
                              <Badge key={tag} className="max-w-full"><span className="truncate">{tag}</span></Badge>
                            ))}
                          </span>
                        )}
                      </td>
                      {visibleFields.map((field, fieldIndex) => {
                        const isLinked = field.type === 'linked_record';
                        const decryptError = (response as { _decryptError?: string })._decryptError;
                        // Locked vault: the first answer column carries the lock text
                        // (never decrypted bytes, never a spinner pretending to load).
                        const locked = isPrivateForm && vaultLocked;
                        const plain = locked
                          ? (fieldIndex === 0 ? '🔒 Encrypted — unlock to view' : '-')
                          : decryptError
                            ? (fieldIndex === 0 ? rowErrorText(decryptError) : '-')
                            : isLinked
                              ? linkedText(linksFor(response, field.id))
                              : formatValue(response.answers[field.id], field.type, field.properties?.options, displayTz);
                        const isEmpty = plain === '-';
                        return (
                          <td
                            key={field.id}
                            className={cn(
                              'px-3 py-1.5 text-[13px]',
                              // The first answer column is the row's de-facto title — give it primary ink.
                              fieldIndex === 0 && !isEmpty ? 'font-medium text-gray-900 dark:text-white' : 'text-gray-600 dark:text-slate-300',
                              isLinked ? 'align-middle overflow-hidden' : 'truncate'
                            )}
                            title={plain}
                          >
                            {isLinked
                              ? <LinkedRecordChips
                                  items={linksFor(response, field.id)}
                                  onOpen={(it) => it.targetFormId && navigate(`/responses/${it.targetFormId}/${it.id}`)}
                                />
                              : isEmpty
                                ? <span className="text-gray-300 dark:text-slate-600">—</span>
                                : plain}
                          </td>
                        );
                      })}
                      {timed && <td className="px-3 py-1.5 whitespace-nowrap text-[13px] tabular-nums text-gray-600 dark:text-slate-300">
                        {formatDuration(response.completionTime)}
                      </td>}
                      <td className="px-3 py-1.5 whitespace-nowrap">
                        <Badge variant={statusBadgeVariant(response.status || 'submitted')} className="rounded-full">
                          {formatStatusLabel(response.status || 'submitted')}
                        </Badge>
                      </td>
                      <td className="px-3 py-1 whitespace-nowrap text-right">
                        {/* The row itself opens the record — the buttons stop propagation so
                            edit/delete never ALSO trigger the row's view handler. */}
                        <div className="flex justify-end gap-1">
                          <button
                            onClick={(e) => { e.stopPropagation(); handleView(response); }}
                            ref={view.recordId === response.id ? returnButton : undefined}
                            className="flex h-8 w-8 items-center justify-center rounded-lg text-gray-500 transition-colors hover:bg-primary-50 hover:text-primary-600 cursor-pointer dark:hover:bg-primary-500/10"
                            title="View details"
                            aria-label={`View response details, ${formatDate(response.submittedAt)}`}
                          >
                            <Eye className="h-4 w-4" />
                          </button>
                          <button
                            onClick={(e) => { e.stopPropagation(); handleEdit(response); }}
                            disabled={!canEditRow(response)}
                            className="flex h-8 w-8 items-center justify-center rounded-lg text-gray-500 transition-colors hover:bg-blue-50 hover:text-blue-600 cursor-pointer disabled:opacity-40 disabled:cursor-not-allowed disabled:hover:bg-transparent disabled:hover:text-gray-500 dark:hover:bg-blue-500/10"
                            title={isPrivateForm && vaultLocked ? 'Unlock your vault to edit' : isPrivateForm && decrypted.decrypting ? 'Decrypting responses…' : (response as { _decryptError?: string })._decryptError ? 'This record could not be decrypted' : 'Edit response'}
                            aria-label="Edit response"
                          >
                            <Edit2 className="h-4 w-4" />
                          </button>
                          <button
                            onClick={(e) => { e.stopPropagation(); handleDeleteConfirm(response); }}
                            className="flex h-8 w-8 items-center justify-center rounded-lg text-gray-500 transition-colors hover:bg-red-50 hover:text-red-600 cursor-pointer dark:hover:bg-red-500/10"
                            title="Delete response"
                            aria-label="Delete response"
                          >
                            <Trash2 className="h-4 w-4" />
                          </button>
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            )}

            {/* Pagination */}
            {totalPages > 1 && (
              <div className="flex flex-wrap items-center justify-between gap-2 border-t border-gray-200 bg-white px-4 py-3 dark:border-slate-800 dark:bg-slate-900">
                <p className="text-sm text-gray-500 dark:text-slate-400">
                  Showing <span className="font-medium text-gray-900 dark:text-white">{(currentPage - 1) * ITEMS_PER_PAGE + 1}</span> to{' '}
                  <span className="font-medium text-gray-900 dark:text-white">{Math.min(currentPage * ITEMS_PER_PAGE, filteredResponses.length)}</span> of{' '}
                  <span className="font-medium text-gray-900 dark:text-white">{filteredResponses.length}</span> responses
                </p>
                <div className="flex gap-2">
                  <Button
                    variant="outline"
                    size="sm"
                    onClick={() => changePage(currentPage - 1)}
                    disabled={currentPage === 1}
                    aria-label="Previous page"
                  >
                    <ChevronLeft className="h-4 w-4" />
                  </Button>
                  <span role="status" className="px-3 py-1.5 text-sm text-gray-600 dark:text-slate-300 font-medium bg-gray-100 dark:bg-slate-800 border border-gray-200 dark:border-slate-700 rounded-lg">
                    {currentPage} / {totalPages}
                  </span>
                  <Button
                    variant="outline"
                    size="sm"
                    onClick={() => changePage(currentPage + 1)}
                    disabled={currentPage === totalPages}
                    aria-label="Next page"
                  >
                    <ChevronRight className="h-4 w-4" />
                  </Button>
                </div>
              </div>
            )}
          </Card>
        )}
      </div>

      {/* Before the edit dialog, so that closing both hands the focus back in order. */}
      <ConfirmDialog
        isOpen={confirmDiscard}
        onClose={() => setConfirmDiscard(false)}
        onConfirm={() => { setConfirmDiscard(false); setIsEditModalOpen(false); }}
        title="Discard your changes?"
        message="The changes you made to this response have not been saved."
        confirmLabel="Discard changes"
        cancelLabel="Keep editing"
        variant="danger"
      />

      {/* Edit Modal */}
      <Modal
        isOpen={isEditModalOpen}
        onClose={closeEdit}
        title="Edit Response"
        description="Modify the response data"
        size="lg"
      >
        {selectedResponse && (
          <>
            <div className="p-6 space-y-4">
              {form.fields
                .filter((f) => !['welcome_screen', 'thank_you', 'statement', 'section'].includes(f.type))
                .map((field) => (
                  <div key={field.id}>
                    <label id={`edit-${field.id}-label`} htmlFor={`edit-${field.id}`} className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1.5">
                      {field.label}
                    </label>
                    {renderEditField(
                      field,
                      editedAnswers[field.id],
                      (value) =>
                        setEditedAnswers((prev) => ({ ...prev, [field.id]: value })),
                      { formId: form.id, inputId: `edit-${field.id}` },
                    )}
                  </div>
                ))}
            </div>
            <div className="px-6 py-4 border-t border-gray-200 dark:border-slate-800 bg-gray-50 dark:bg-slate-900/50 flex justify-end gap-2">
              <Button variant="outline" onClick={closeEdit} disabled={isSaving}>
                Cancel
              </Button>
              <Button onClick={handleSaveEdit} isLoading={isSaving}>
                <Check className="h-4 w-4 mr-2" />
                Save Changes
              </Button>
            </div>
          </>
        )}
      </Modal>

      {/* Delete Confirmation Modal — named for assistive tech (audit FL-27): the
          dialog renders its own heading, so the accessible name rides ariaLabel. */}
      <Modal
        isOpen={isDeleteModalOpen}
        onClose={() => setIsDeleteModalOpen(false)}
        size="sm"
        showCloseButton={false}
        ariaLabel="Delete response"
      >
        <div className="p-6">
          <div className="flex items-center gap-4 mb-4">
            <div className="p-3 bg-red-100 dark:bg-red-500/10 rounded-full">
              <AlertTriangle className="h-6 w-6 text-red-600 dark:text-red-400" />
            </div>
            <div>
              <h2 className="text-lg font-semibold text-gray-900 dark:text-white tracking-tight">Delete Response</h2>
              <p className="text-sm text-gray-500 dark:text-slate-400">This action cannot be undone</p>
            </div>
          </div>
          <p className="text-gray-600 dark:text-slate-400 mb-6">
            Are you sure you want to delete this response? All data associated with this
            submission will be permanently removed.
          </p>
          <div className="flex justify-end gap-2">
            <Button variant="outline" onClick={() => setIsDeleteModalOpen(false)} disabled={isDeleting}>
              Cancel
            </Button>
            <Button variant="danger" onClick={handleDelete} isLoading={isDeleting} leftIcon={<Trash2 className="h-4 w-4" />}>
              Delete
            </Button>
          </div>
        </div>
      </Modal>

      {/* Embed Modal */}
      <EmbedModal
        isOpen={showEmbedModal}
        onClose={() => setShowEmbedModal(false)}
        formId={form.id}
        formTitle={form.title}
        formStatus={form.status}
        publicUnfillableFields={publicUnfillableFieldLabels(form.fields)}
      />

      {/* CSV Import Wizard (disabled on E2EE private forms — server refuses plaintext bulk import) */}
      {!isPrivateForm && (
        <CsvImportWizard
          isOpen={showCsvImport}
          onClose={() => setShowCsvImport(false)}
          formId={form.id}
          fields={form.fields.map((f) => ({ id: f.id, label: f.label, type: f.type }))}
          onImportComplete={async () => {
            // Reload responses and refresh form list counts after import
            if (storageMode === 'api' && formId) {
              try {
                const { responses: all, privateCap } = await fetchAllApiResponses(formId);
                setResponses(all);
                setPrivateCapInfo(privateCap);
              } catch {
                // Responses will refresh on next page load
              }
              // Refresh forms list so response counts are updated
              refreshForms();
            }
          }}
        />
      )}

      {/* E2EE: unlock dialog for the locked-state banner. */}
      <VaultUnlockDialog isOpen={showUnlockDialog} onClose={() => setShowUnlockDialog(false)} />

      {/* E2EE: full-decrypt CSV export progress (plan SS10). */}
      <Modal
        isOpen={privateExportProgress !== null}
        onClose={() => {
          if (privateExportProgress && !privateExportProgress.confirmCancel) {
            setPrivateExportProgress({ ...privateExportProgress, confirmCancel: true });
          }
        }}
        title="Decrypting and exporting"
        size="sm"
      >
        <div className="p-6 space-y-4">
          <p className="text-sm text-gray-600 dark:text-slate-400">
            Fetched {privateExportProgress?.fetched ?? 0}
            {privateExportProgress?.total != null ? ` of ${privateExportProgress.total}` : ''} records; decrypted {privateExportProgress?.decrypted ?? 0}.
          </p>
          {privateExportProgress?.confirmCancel ? (
            <div className="space-y-3">
              <p className="text-sm text-amber-700 dark:text-amber-300">
                Cancel now? The file will be saved with a <span className="font-mono">-partial</span> suffix.
              </p>
              <div className="flex justify-end gap-2">
                <Button size="sm" variant="ghost" onClick={() => privateExportProgress && setPrivateExportProgress({ ...privateExportProgress, confirmCancel: false })}>
                  Keep exporting
                </Button>
                <Button size="sm" variant="danger" onClick={() => { privateExportCancelRef.current = true; }}>
                  Cancel export
                </Button>
              </div>
            </div>
          ) : (
            <div className="flex justify-end">
              <Button size="sm" variant="outline" onClick={() => privateExportProgress && setPrivateExportProgress({ ...privateExportProgress, confirmCancel: true })}>
                Cancel
              </Button>
            </div>
          )}
        </div>
      </Modal>
    </div>
  );
}

export default FormResponses;
