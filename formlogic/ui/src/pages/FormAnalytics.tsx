import { useState, useEffect, useMemo } from 'react';
import { scaleRange } from '../lib/scaleRange';
import { createPortal } from 'react-dom';
import { useParams, useNavigate, useLocation } from 'react-router-dom';
import { ArrowRight, Download, Users, Clock, CheckCircle, TrendingUp, Loader2, ChevronDown, Database, FileJson, Table, Share2, Star, BarChart3, Inbox, Eye, MousePointerClick, Lock } from 'lucide-react';
import { ResponsiveContainer, BarChart, Bar, XAxis, YAxis, CartesianGrid, Tooltip, LabelList } from 'recharts';
import { useUIStore } from '../stores/uiStore';
import { ListRowSkeleton } from '../components/ui/Skeleton';
import { EmptyState } from '../components/ui/EmptyState';
import { LoadFailure } from '../components/ui/LoadFailure';
import { Header } from '../components/layout/Header';
import { Button } from '../components/ui/Button';
import { allResponses, chartRanges, useResponseWorkspace, type Period } from '../components/responses/useResponseWorkspace';
import { ResponseHeading, ResponseMetrics } from '../components/responses/ResponseOverview';
import { averageDuration, formatDuration, previewOrder, responseDays } from '../components/responses/responseStats';
import { Panel } from '../components/ui/Panel';
import { useFormStore } from '../stores/formStore';
import { toast } from '../stores/toastStore';
import { logger } from '../lib/logger';
import { useResponseStore } from '../stores/responseStore';
import { useAuthStore } from '../stores/authStore';
import { api, type FormAnalytics as FormAnalyticsType } from '../lib/api';
import { cn, formatDate, sanitizeFilename, parseServerDate } from '../lib/utils';
import { isEncryptedEnvelope } from '../lib/crypto/envelope';
import { getFormPrivacyState, type FormPrivacy } from '../lib/crypto/formCrypto';
import { useFittedColumns } from '../hooks/useFittedColumns';
import { useResponseExportMenu } from '../components/responses/useResponseExportMenu';
import { EmbedModal } from '../components/builder/EmbedModal';
import { publicUnfillableFieldLabels } from '../lib/publicForm';
import { csvEscapeCell } from '../lib/csv';
import { deferEffect } from '../lib/deferredEffect';
import { useCurrentTime } from '../hooks/useCurrentTime';
import type { LocalFormResponse } from '../types/form';

// Range options for the Responses Over Time chart — the server ships up to 30
// days of per-day counts, so all three ranges render from already-fetched data.

export default function FormAnalytics() {
  const { formId } = useParams<{ formId: string }>();
  const navigate = useNavigate();
  const location = useLocation();
  const { getForm, loadFullForm, storageMode } = useFormStore();
  const allLocalResponses = useResponseStore((state) => state.responses);
  const now = useCurrentTime();
  const user = useAuthStore((state) => state.user);
  // True while the form store is still hydrating — so a deep-link/refresh shows a
  // loading state instead of flashing "Form not found" before the form arrives.
  const formsLoading = useFormStore((s) => !s.isInitialized || s.isLoading);

  const [analytics, setAnalytics] = useState<FormAnalyticsType | null>(null);
  // Real response rows for API/cloud mode (the local store is empty there).
  const [apiResponses, setApiResponses] = useState<LocalFormResponse[]>([]);
  const [isLoading, setIsLoading] = useState(storageMode === 'api' && !!user && !!formId);
  const [previewError, setPreviewError] = useState(false);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [reloadToken, setReloadToken] = useState(0);
  const nextAnalyticsKey = `${formId ?? ''}/${storageMode}/${user?.id ?? ''}/${reloadToken}`;
  const [analyticsKey, setAnalyticsKey] = useState(nextAnalyticsKey);
  if (analyticsKey !== nextAnalyticsKey) {
    setAnalyticsKey(nextAnalyticsKey);
    setAnalytics(null);
    setApiResponses([]);
    setPreviewError(false);
    setLoadError(null);
    setIsLoading(storageMode === 'api' && !!user && !!formId);
  }

  // Load full form data (with fields) from API
  useEffect(() => {
    if (formId) loadFullForm(formId);
  }, [formId, loadFullForm]);

  const form = formId ? getForm(formId) : undefined;
  const localResponses = useMemo(
    () => allLocalResponses.filter((response) => response.formId === formId),
    [allLocalResponses, formId],
  );
  // Use server-fetched responses in API mode (local store is empty in cloud mode),
  // so the field breakdown and Recent Responses table reflect real data.
  const responses = storageMode === 'api' ? apiResponses : localResponses;

  // E2EE (§9.2): drive private-form handling from authoritative encryption metadata
  // (form.encryption / GET /forms/{id}/encryption) rather than waiting for an encrypted row.
  const [privacyState, setPrivacyState] = useState<{ formId: string; privacy: FormPrivacy } | null>(null);
  useEffect(() => {
    if (storageMode !== 'api' || !user || !formId) return;
    let cancelled = false;
    void getFormPrivacyState(formId).then((privacy) => {
      if (!cancelled) setPrivacyState({ formId, privacy });
    });
    return () => { cancelled = true; };
  }, [storageMode, user, formId]);

  const isPrivateForm = useMemo(
    () => form?.encryption?.mode === 'private'
      || (privacyState !== null && privacyState.formId === formId && privacyState.privacy === 'private')
      || responses.some((r) => isEncryptedEnvelope((r as { answers?: unknown }).answers)),
    [form?.encryption?.mode, privacyState, formId, responses],
  );

  const localAverage = useMemo(() => averageDuration(localResponses), [localResponses]);

  // Fetch analytics from API
  useEffect(() => deferEffect(() => {
    let cancelled = false;

    async function fetchAnalytics() {
      if (storageMode === 'api' && user && formId) {
        setIsLoading(true);
        try {
          // getTimezoneOffset() returns minutes BEHIND UTC (JS convention); the API wants
          // minutes AHEAD of UTC, so negate it — this makes the server bucket
          // "Responses over time" by this viewer's local calendar day, matching the
          // local-day keys the chart below is already built from.
          const tzOffsetMinutes = -new Date().getTimezoneOffset();
          const result = await api.getFormAnalytics(formId, tzOffsetMinutes);
          if (cancelled) return;
          if (result.data?.analytics) {
            setAnalytics(result.data.analytics);
            setLoadError(null);
          } else {
            // api.request never throws, so without this a 500 left every metric at 0 and
            // the page reported a busy form as having no responses at all.
            setLoadError(typeof result.error === 'string' ? result.error : 'Please try again.');
          }
          // Also pull real response rows so the field breakdown + Recent Responses
          // table aren't empty in cloud mode.
          const respResult = await api.getResponses(formId, { limit: 200 });
          if (cancelled) return;
          setPreviewError(!respResult.data?.responses);
          if (respResult.data?.responses) {
            // Normalize completionTime: the server nests it under
            // metadata.completionTime, but the UI reads it at the top level
            // (otherwise the Recent Responses table renders "NaNs").
            const norm = (respResult.data.responses as Array<{ completionTime?: number; metadata?: { completionTime?: number } }>).map((r) => ({
              ...r,
              completionTime: r.completionTime ?? r.metadata?.completionTime ?? 0,
            }));
            setApiResponses(norm as LocalFormResponse[]);
          }
        } catch (error) {
          if (cancelled) return;
          logger.error('Failed to fetch analytics:', error);
          setLoadError(error instanceof Error ? error.message : 'Please try again.');
        } finally {
          if (!cancelled) setIsLoading(false);
        }
      }
    }

    fetchAnalytics();
    return () => { cancelled = true; };
  }), [formId, storageMode, user, reloadToken]);

  const { exportRef, exportMenuRef, exportMenuOpen, setExportMenuOpen, exportPopover } = useResponseExportMenu();
  const [isExporting, setIsExporting] = useState(false);
  const [showEmbedModal, setShowEmbedModal] = useState(false);

  const formFields = useMemo(() => form?.fields ?? [], [form]);

  // Calculate field breakdown statistics
  const fieldBreakdown = useMemo(() => {
    const breakdown: Record<string, { type: string; label: string; total: number; avg?: number; data: { label: string; count: number; percentage: number }[] }> = {};

    formFields.forEach((field) => {
      // Only analyze rating, scale, dropdown, multiple_choice, and checkboxes fields
      if (!['rating', 'scale', 'dropdown', 'multiple_choice', 'checkboxes'].includes(field.type)) {
        return;
      }

      const counts: Record<string, number> = {};
      let totalAnswers = 0;

      responses.forEach((response) => {
        const answer = response.answers[field.id];
        if (answer === undefined || answer === null || answer === '') return;
        // Skip empty checkbox arrays (no selections made)
        if (Array.isArray(answer) && answer.length === 0) return;

        totalAnswers++;

        if (field.type === 'rating') {
          const rating = String(answer);
          counts[rating] = (counts[rating] || 0) + 1;
        } else if (field.type === 'scale') {
          const value = String(answer);
          counts[value] = (counts[value] || 0) + 1;
        } else if (field.type === 'checkboxes' && Array.isArray(answer)) {
          answer.forEach((val) => {
            counts[String(val)] = (counts[String(val)] || 0) + 1;
          });
        } else {
          counts[String(answer)] = (counts[String(answer)] || 0) + 1;
        }
      });

      if (totalAnswers === 0) return;

      let data: { label: string; count: number; percentage: number }[] = [];

      if (field.type === 'rating') {
        const maxStars = field.properties.maxStars || 5;
        for (let i = 1; i <= maxStars; i++) {
          const count = counts[String(i)] || 0;
          data.push({
            label: `${'★'.repeat(i)}${'☆'.repeat(maxStars - i)}`,
            count,
            percentage: Math.round((count / totalAnswers) * 100),
          });
        }
      } else if (field.type === 'scale') {
        const { start, end } = scaleRange(field.properties);
        for (let i = start; i <= end; i++) {
          const count = counts[String(i)] || 0;
          data.push({
            label: String(i),
            count,
            percentage: Math.round((count / totalAnswers) * 100),
          });
        }
      } else if (field.properties.options) {
        // For choice fields, use the options
        data = field.properties.options.map((option) => {
          const count = counts[option.value] || counts[option.label] || 0;
          return {
            label: option.label,
            count,
            percentage: Math.round((count / totalAnswers) * 100),
          };
        });
      }

      if (data.length > 0) {
        // Mean for numeric distributions (rating/scale) — shown beside the field label.
        let avg: number | undefined;
        if (field.type === 'rating' || field.type === 'scale') {
          let weighted = 0;
          let n = 0;
          for (const [k, c] of Object.entries(counts)) {
            const v = Number(k);
            if (Number.isFinite(v)) { weighted += v * c; n += c; }
          }
          if (n > 0) avg = Math.round((weighted / n) * 10) / 10;
        }
        breakdown[field.id] = {
          type: field.type,
          label: field.label,
          total: totalAnswers,
          avg,
          data,
        };
      }
    });

    return breakdown;
  }, [formFields, responses]);

  const { view: { rangeDays, tableView }, change } = useResponseWorkspace();
  const openPeriod = (period: Period) => {
    change({ ...allResponses, period, page: 1 });
    navigate(`/responses/${formId}`);
  };
  const weeklyTrend = useMemo(
    () => responseDays(now, responses, analytics?.responsesByDate),
    [now, responses, analytics],
  );
  const dailySeries = weeklyTrend.series.slice(-rangeDays);
  const rangeTotal = dailySeries.reduce((sum, day) => sum + day.count, 0);
  const peak = dailySeries.reduce((best, day) => day.count >= best.count ? day : best);

  // Chart inks follow the mode (subscribed, so a theme toggle re-renders the chart);
  // the accent reads the live --primary-* CSS variables, so it tracks the curated
  // per-mode palette and user theme-color overrides.
  const isDark = useUIStore((s) => s.theme === 'dark');
  const chartInk = useMemo(() => ({
    accent: 'rgb(var(--primary-500))',
    axis: isDark ? '#94a3b8' : '#64748b',
    grid: isDark ? '#1e293b' : '#e2e8f0',
    cursor: isDark ? 'rgba(148,163,184,0.08)' : 'rgba(0,0,0,0.04)',
    tooltip: {
      background: isDark ? '#0f172a' : '#ffffff',
      border: `1px solid ${isDark ? '#1e293b' : '#e2e8f0'}`,
      borderRadius: 10,
      fontSize: 12,
      color: isDark ? '#e2e8f0' : '#0f172a',
      boxShadow: '0 4px 16px rgba(0,0,0,0.12)',
      padding: '8px 12px',
    } as const,
    tooltipLabel: { color: isDark ? '#94a3b8' : '#64748b', fontWeight: 600, fontSize: 11 } as const,
  }), [isDark]);

  // Preview only INPUT fields (skip welcome/statement/thank-you layout fields, which have no
  // answer). Computed defensively and the column-fit hook is called BEFORE the early return below,
  // so the hook order stays stable when `form` transitions loading → loaded (else React throws
  // "rendered more hooks than during the previous render").
  const previewFields = useMemo(() => {
    const fields = formFields.filter(f => !['welcome_screen', 'thank_you', 'statement', 'section'].includes(f.type));
    return (isPrivateForm ? fields : previewOrder(fields, responses)).slice(0, 8);
  }, [formFields, responses, isPrivateForm]);
  const hasDuration = responses.slice(0, 10).some(row => row.completionTime > 0);
  const { ref: previewRef, count: previewCount, cards: previewCards } = useFittedColumns<HTMLDivElement>({
    itemCount: previewFields.length,
    itemMinPx: 150,
    reservedPx: hasDuration ? 392 : 296,
    cardBelowPx: 560,
  });
  const visiblePreview = previewFields.slice(0, previewCount);

  if (!form) {
    // Still hydrating the store (e.g. a direct link / refresh) — don't flash not-found.
    if (formsLoading) {
      return (
        <div className="min-h-screen flex items-center justify-center transition-colors">
          <div className="animate-spin rounded-full h-8 w-8 border-b-2 border-primary-600 dark:border-primary-400" role="status" aria-label="Loading" />
        </div>
      );
    }
    return (
      <div className="min-h-screen transition-colors">
        <Header title="Analytics" />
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

  const totalResponses = analytics?.totalResponses ?? responses.length;
  const totalViews = analytics?.totalViews ?? 0;
  const totalStarts = analytics?.totalStarts;
  const hasServerAnalytics = analytics !== null;
  const hasActivity = totalResponses > 0 || totalViews > 0 || !!totalStarts;
  const breakdownCount = isPrivateForm ? 0 : Object.keys(fieldBreakdown).length;

  // History-aware back: return to wherever the user came from; fall back to the
  // form builder on a fresh deep link with no in-app history.
  const goBack = () => {
    if (location.key !== 'default') navigate(-1);
    else navigate(`/builder/${form.id}`);
  };

  // Keep Back on Analytics and allow stepping through these ten records.
  const openResponse = (responseId: string) =>
    navigate(`/responses/${form.id}/${responseId}`, { state: { responseIds: responses.slice(0, 10).map(row => row.id) } });

  // Shared value formatter for the recent-responses preview (table + card modes).
  // Server-resolved label(s) for a linked_record field on a response, or null if unresolved.
  const resolvedLinkLabel = (response: unknown, fieldId: string): string | null => {
    const v = (response as { _resolved?: Record<string, unknown> })._resolved?.[fieldId] as { display?: string } | Array<{ display?: string }> | undefined;
    if (!v) return null;
    const list = Array.isArray(v) ? v : [v];
    const s = list.map((x) => x?.display).filter(Boolean).join(', ');
    return s || null;
  };

  const formatPreviewValue = (field: { id: string; type: string; properties?: { options?: Array<{ value: string; label?: string }> } }, val: unknown): string => {
    if (val === null || val === undefined || val === '') return '-';
    if (field.type === 'location' && typeof val === 'object' && 'latitude' in (val as Record<string, unknown>)) {
      const loc = val as Record<string, number>;
      return `${loc.latitude?.toFixed(4)}, ${loc.longitude?.toFixed(4)}`;
    }
    if (field.type === 'file_upload' && Array.isArray(val)) {
      return val.map((f: unknown) => (f && typeof f === 'object' && 'originalFilename' in f) ? String((f as Record<string, unknown>).originalFilename) : 'File').join(', ');
    }
    // Linked record: never show raw UUIDs (call sites prefer the resolved label; this is the fallback).
    if (field.type === 'linked_record') {
      const n = Array.isArray(val) ? val.length : (val ? 1 : 0);
      return n === 0 ? '-' : n === 1 ? '[linked record]' : `[${n} linked records]`;
    }
    if (['dropdown', 'multiple_choice', 'checkboxes'].includes(field.type)) {
      const opts = (field.properties?.options ?? []) as Array<{ value: string; label?: string }>;
      const labelFor = (v: unknown) => opts.find((o) => o.value === v)?.label ?? String(v);
      return Array.isArray(val) ? val.map(labelFor).join(', ') : labelFor(val);
    }
    if (Array.isArray(val)) return val.join(', ');
    if (typeof val === 'object') return JSON.stringify(val);
    return String(val);
  };

  const handleExportCSV = async () => {
    setIsExporting(true);
    setExportMenuOpen(false);
    try {
      // Try to export from API first if in API mode
      if (storageMode === 'api' && user) {
        try {
          const blob = await api.exportResponses(form.id);
          const url = URL.createObjectURL(blob);
          const a = document.createElement('a');
          a.href = url;
          a.download = `${sanitizeFilename(form.title)}-responses.csv`;
          a.click();
          URL.revokeObjectURL(url);
          toast.success('Export ready', 'Your CSV download has started.');
          return;
        } catch (error) {
          // In cloud mode there's no local data to fall back to, so surface the real
          // failure instead of letting it fall through to a misleading "No Data".
          logger.error('Failed to export from API:', error);
          toast.error('Export Failed', error instanceof Error ? error.message : 'Could not export responses.');
          return;
        }
      }

      // Fall back to local responses
      if (localResponses.length === 0) {
        toast.warning('No Data', 'No responses to export');
        return;
      }

      const inputFields = form.fields.filter((f) => !['welcome_screen', 'thank_you', 'statement', 'section'].includes(f.type));
      const headers = ['Response ID', 'Submitted At', 'Completion Time (s)', ...inputFields.map((f) => f.label)];
      const rows = localResponses.map((r) => [
        r.id,
        parseServerDate(r.submittedAt).toLocaleString(),
        Math.round(r.completionTime / 1000),
        ...inputFields.map((f) => {
          const v = r.answers[f.id];
          if (f.type === 'file_upload' && Array.isArray(v)) {
            return v.map((x: unknown) => (x && typeof x === 'object' && 'originalFilename' in x) ? (x as Record<string, unknown>).originalFilename : 'File').join(', ');
          }
          if (f.type === 'location' && v && typeof v === 'object' && 'latitude' in (v as object)) {
            const loc = v as Record<string, number>;
            return loc.latitude != null && loc.longitude != null ? `${loc.latitude}, ${loc.longitude}` : '';
          }
          if (['dropdown', 'multiple_choice', 'checkboxes'].includes(f.type)) {
            const opts = (f.properties?.options ?? []) as Array<{ value: string; label?: string }>;
            const labelFor = (x: unknown) => opts.find((o) => o.value === x)?.label ?? String(x);
            return Array.isArray(v) ? v.map(labelFor).join(', ') : (v != null ? labelFor(v) : '');
          }
          return Array.isArray(v) ? v.map(item => typeof item === 'object' && item !== null ? JSON.stringify(item) : String(item)).join(', ') : (v ?? '');
        }),
      ]);

      // Formula-injection safe, numbers left as numbers (lib/csv.ts).
      const csv = [headers.map(csvEscapeCell).join(','), ...rows.map((r) => r.map(csvEscapeCell).join(','))].join('\n');
      // The BOM tells Excel the file is UTF-8, as the server's export does.
      const blob = new Blob(['﻿' + csv], { type: 'text/csv;charset=utf-8' });
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = `${sanitizeFilename(form.title)}-responses.csv`;
      a.click();
      URL.revokeObjectURL(url);
      toast.success('Export ready', 'Your CSV download has started.');
    } catch (error) {
      logger.error('Failed to export CSV:', error);
      toast.error('Export Failed', error instanceof Error ? error.message : 'Failed to export CSV');
    } finally {
      setIsExporting(false);
    }
  };

  const handleExportSqlite = async () => {
    if (!form) return;
    setIsExporting(true);
    setExportMenuOpen(false);
    try {
      await api.downloadSqlite(form.id, form.title);
      toast.success('Export ready', 'Your SQLite download has started.');
    } catch (error) {
      logger.error('Failed to export SQLite:', error);
      toast.error('Export Failed', error instanceof Error ? error.message : 'Failed to export SQLite database');
    } finally {
      setIsExporting(false);
    }
  };

  const handleExportJson = async () => {
    if (!form) return;
    setIsExporting(true);
    setExportMenuOpen(false);
    try {
      await api.downloadJson(form.id, form.title);
      toast.success('Export ready', 'Your JSON download has started.');
    } catch (error) {
      logger.error('Failed to export JSON:', error);
      toast.error('Export Failed', error instanceof Error ? error.message : 'Failed to export JSON');
    } finally {
      setIsExporting(false);
    }
  };

  return (
    <div className="min-h-screen transition-colors">
      <Header
        title="Analytics"
        actions={
          // Gated on the header's own width — see the note in FormResponses.
          <div className="flex gap-1 sm:gap-2">
            <Button variant="outline" size="sm" onClick={() => setShowEmbedModal(true)} title="Share & Embed">
              <Share2 className="h-4 w-4" />
              <span className="ml-2 hidden @4xl/header:inline">Share</span>
            </Button>
            <div className="relative" ref={exportRef}>
              <Button
                size="sm"
                aria-label="Export responses"
                onClick={() => setExportMenuOpen(!exportMenuOpen)}
                disabled={isExporting || totalResponses === 0}
                title={totalResponses === 0 ? 'No responses to export' : undefined}
                aria-haspopup="menu"
                aria-expanded={exportMenuOpen}
              >
                {isExporting ? (
                  <Loader2 className="h-4 w-4 animate-spin" />
                ) : (
                  <Download className="h-4 w-4" />
                )}
                <span className="ml-2 hidden @2xl/header:inline">Export</span>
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
                  {isPrivateForm ? (
                    <p className="px-3 py-2 text-xs text-gray-500 dark:text-slate-400">
                      This form is private, so answers can only be exported where they can be decrypted —
                      open <span className="font-medium">Responses</span> and use the decrypted spreadsheet
                      export there.
                    </p>
                  ) : (
                    <>
                      <button
                        role="menuitem"
                        tabIndex={-1}
                        type="button"
                        onClick={handleExportCSV}
                        className="w-full px-3 py-2 text-sm text-left hover:bg-gray-50 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary-500 max-sm:min-h-11 dark:hover:bg-slate-800 flex items-center gap-2 text-gray-700 dark:text-slate-300 transition-colors cursor-pointer"
                      >
                        <Download className="h-4 w-4 text-purple-500 dark:text-purple-400" />
                        Spreadsheet (.csv)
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
                  <button
                    role="menuitem"
                    tabIndex={-1}
                    type="button"
                    onClick={handleExportSqlite}
                    className="w-full px-3 py-2 text-sm text-left hover:bg-gray-50 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary-500 max-sm:min-h-11 dark:hover:bg-slate-800 flex items-center gap-2 text-gray-700 dark:text-slate-300 transition-colors cursor-pointer"
                  >
                    <Database className="h-4 w-4 text-blue-500 dark:text-blue-400" />
                    Download SQLite
                  </button>
                </div>,
                document.body,
              )}
            </div>
          </div>
        }
      />

      <div className="@container flex-1 w-full px-4 pb-24 pt-4 sm:px-6">
        <ResponseHeading active="analytics" title={form.title} id={form.id} onBack={goBack} />

        {loadError && (
          <div className="mb-3">
            <LoadFailure
              title="We couldn't load this form's analytics"
              message={loadError}
              onRetry={() => { setLoadError(null); setReloadToken((n) => n + 1); }}
            />
          </div>
        )}

        {isLoading && !hasActivity && !loadError && (
          <div role="status" aria-label="Loading analytics" className="space-y-3">
            <ListRowSkeleton /><ListRowSkeleton />
          </div>
        )}
        {!loadError && !isLoading && !hasActivity && !previewError && (
          <Panel title="Responses over time" icon={<BarChart3 className="size-4" />}>
            <EmptyState
              icon={Inbox}
              title="No responses yet"
              description="Share your form to see daily submissions and completion times here."
              action={<Button leftIcon={<Share2 className="size-4" />} onClick={() => setShowEmbedModal(true)}>Share form</Button>}
            />
          </Panel>
        )}
        {previewError && !isLoading && (
          <LoadFailure title="Couldn't load recent responses" message="Try again to see recent answers and field breakdowns." onRetry={() => setReloadToken(n => n + 1)} />
        )}
        {!loadError && hasActivity && (
          <>
            <ResponseMetrics metrics={[
              { icon: Users, label: 'Responses', value: totalResponses, help: 'Completed submissions you received.' },
              { icon: TrendingUp, label: 'Last 7 days', value: weeklyTrend.thisWeek, change: weeklyTrend.pct },
              { icon: Eye, label: 'Views', value: hasServerAnalytics ? totalViews : '—', subtext: hasServerAnalytics ? undefined : 'Cloud only' },
              ...(typeof totalStarts === 'number' ? [{ icon: MousePointerClick, label: 'Starts', value: totalStarts, help: 'Times someone began answering.' }] : []),
              { icon: CheckCircle, label: 'Completion', value: analytics && totalStarts !== 0 ? `${Math.round(analytics.completionRate)}%` : '—', subtext: hasServerAnalytics ? undefined : 'Cloud only', help: 'Percentage of started forms that were submitted.' },
              { icon: Clock, label: 'Average time', value: formatDuration(analytics?.averageCompletionTime ?? localAverage) },
            ]} />

            {storageMode === 'api' && totalResponses > responses.length && breakdownCount > 0 && (
              <p className="mb-3 text-xs leading-5 tabular-nums text-gray-500 dark:text-slate-400">
                The breakdown of each field is based on the latest {responses.length} of {totalResponses} responses.
              </p>
            )}

            <div className={cn('mb-4 grid min-w-0 items-start gap-4', ((breakdownCount > 0 && breakdownCount <= 2) || isPrivateForm) && '@4xl:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)]')}>
              <Panel
                title="Responses over time"
                className="[&>div:first-child]:flex-wrap"
                description={<span role="status" className="tabular-nums">{rangeTotal.toLocaleString()} {rangeTotal === 1 ? 'response' : 'responses'} in {rangeDays} days</span>}
                actions={
                  /* Range switch — the server already ships up to 30 days of per-day counts */
                  <div data-bot-showcase="analytics-range" className="grid grid-cols-3 items-center gap-0.5 rounded-lg border border-gray-200 dark:border-slate-800 bg-gray-50 dark:bg-slate-900/60 p-0.5" role="group" aria-label="Chart range">
                    {chartRanges.map((d) => (
                      <button
                        key={d}
                        type="button"
                        onClick={() => change({ rangeDays: d })}
                        aria-label={`Last ${d} days`}
                        aria-pressed={rangeDays === d}
                        className={cn(
                          'min-h-8 px-2.5 py-1 rounded-md text-xs font-medium transition-colors cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 max-sm:min-h-11',
                          rangeDays === d
                            ? 'bg-white dark:bg-slate-800 text-gray-900 dark:text-white shadow-sm'
                            : 'text-gray-600 dark:text-slate-400 hover:text-gray-900 dark:hover:text-slate-200'
                        )}
                      >
                        {d} days
                      </button>
                    ))}
                  </div>
                }
              >
                  {tableView ? (
                    <div className="max-h-56 overflow-y-auto rounded-lg border border-slate-200 focus-visible:outline-2 focus-visible:outline-primary-500 dark:border-slate-700"
                      tabIndex={0} role="region" aria-label="Daily counts">
                      <table className="w-full text-left text-sm text-slate-700 tabular-nums dark:text-slate-200">
                        <caption className="sr-only">Daily responses in the last {rangeDays} days</caption>
                        <thead className="sticky top-0 bg-slate-100 text-xs dark:bg-slate-800">
                          <tr><th scope="col" className="px-3 py-2">Date</th><th scope="col" className="px-3 py-2 text-right">Responses</th></tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                          {[...dailySeries].reverse().map(day => (
                            <tr key={day.date}>
                              <th scope="row" className="px-3 py-1.5 font-normal"><time dateTime={day.date}>{day.day}</time></th>
                              <td className="px-3 text-right font-medium">
                                {day.count ? (
                                  <button type="button" aria-label={`View ${day.count} ${day.count === 1 ? 'response' : 'responses'} on ${day.day}`}
                                    className="inline-flex min-h-9 min-w-11 cursor-pointer items-center justify-end gap-1 rounded text-primary-700 hover:underline focus-visible:outline-2 focus-visible:outline-primary-500 max-sm:min-h-11 dark:text-primary-300"
                                    onClick={() => openPeriod(day.date as Period)}>
                                    {day.count.toLocaleString()} <ArrowRight className="size-3.5" aria-hidden="true" />
                                  </button>
                                ) : 0}
                              </td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  ) : rangeTotal === 0 ? (
                    <div className="flex h-44 flex-col items-center justify-center text-center text-gray-500 dark:text-slate-400 sm:h-52">
                      <BarChart3 className="mb-2 h-6 w-6 opacity-60" aria-hidden="true" />
                      <p className="text-sm">No responses in the last {rangeDays} days</p>
                    </div>
                  ) : (
                    /* One labelled figure for AT — recharts' inner SVG isn't self-describing. */
                    <div
                      className="h-44 @xl:h-52"
                      role="img"
                      aria-label={`Responses over the last ${dailySeries.length} days. ${dailySeries.map((d) => `${d.day} ${d.count}`).join(', ')}.`}
                    >
                      <ResponsiveContainer width="100%" height="100%">
                        <BarChart data={dailySeries} margin={{ top: rangeDays === 7 ? 20 : 8, right: 4, left: 0, bottom: 0 }}>
                          <CartesianGrid strokeDasharray="3 3" stroke={chartInk.grid} vertical={false} />
                          <XAxis
                            dataKey="day"
                            tick={{ fontSize: 11, fill: chartInk.axis }}
                            tickLine={false}
                            axisLine={{ stroke: chartInk.grid }}
                            interval="preserveStartEnd"
                            minTickGap={rangeDays === 7 ? 8 : 24}
                          />
                          <YAxis
                            tick={{ fontSize: 11, fill: chartInk.axis }}
                            tickLine={false}
                            axisLine={false}
                            allowDecimals={false}
                            width={32}
                          />
                          <Tooltip
                            contentStyle={chartInk.tooltip}
                            labelStyle={chartInk.tooltipLabel}
                            formatter={(v) => [`${v} ${v === 1 ? 'response' : 'responses'}`, null]}
                            cursor={{ fill: chartInk.cursor }}
                          />
                          <Bar dataKey="count" name="Responses" fill={chartInk.accent} radius={[6, 6, 0, 0]} maxBarSize={42}>
                            {/* Direct labels only on the roomy 7-day view; longer ranges rely on the tooltip. */}
                            {rangeDays === 7 && (
                              <LabelList
                                dataKey="count"
                                position="top"
                                formatter={(v: unknown) => (Number(v) > 0 ? String(v) : '')}
                                style={{ fontSize: 11, fill: chartInk.axis }}
                              />
                            )}
                          </Bar>
                        </BarChart>
                      </ResponsiveContainer>
                    </div>
                  )}
                <div className="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 pt-2 text-xs text-slate-600 dark:border-slate-800 dark:text-slate-300">
                  <span>{peak.count > 0 && <>Peak day <strong className="font-semibold text-slate-900 dark:text-white">{peak.day} · {peak.count.toLocaleString()}</strong></>}</span>
                  {rangeTotal > 0 && (
                    <Button variant="outline" size="sm" className="max-sm:min-h-11"
                      onClick={() => openPeriod(`${rangeDays}`)} rightIcon={<ArrowRight className="size-4" />}>
                      View {rangeTotal.toLocaleString()} {rangeTotal === 1 ? 'response' : 'responses'}
                    </Button>
                  )}
                  <Button variant="ghost" size="sm" className="max-sm:min-h-11" onClick={() => change({ tableView: !tableView })}
                    leftIcon={tableView ? <BarChart3 className="size-4" /> : <Table className="size-4" />}>
                    {tableView ? 'Show chart' : 'Show data table'}
                  </Button>
                </div>
              </Panel>

              {breakdownCount > 0 && <div className={cn("min-w-0 space-y-4", breakdownCount > 2 && "@4xl:columns-2 @7xl:columns-3 [&>*]:break-inside-avoid")}>
                {/* Field breakdown: a panel for each field — hidden for private forms (answers are
                    ciphertext). An option's name is never cut short: it wraps beside its bar. */}
                {Object.entries(fieldBreakdown).map(([fieldId, breakdown]) => (
                  <Panel
                    key={fieldId}
                    title={<span className="[overflow-wrap:anywhere]">{breakdown.label}</span>}
                    icon={breakdown.type === 'rating' ? <Star className="h-4 w-4 text-yellow-500" /> : <BarChart3 className="h-4 w-4" />}
                    actions={
                      <span className="text-xs tabular-nums text-gray-500 dark:text-slate-400">
                        {breakdown.avg !== undefined && (
                          <span className="font-medium">{breakdown.avg} avg · </span>
                        )}
                        {breakdown.total} {breakdown.total === 1 ? 'answer' : 'answers'}
                      </span>
                    }
                  >
                    <div className="grid grid-cols-[minmax(0,2fr)_minmax(0,3fr)_auto] items-center gap-x-3 gap-y-1.5">
                      {breakdown.data.map((item, index) => (
                        <div key={index} className="contents">
                          <div className="text-[13px] leading-5 text-gray-600 [overflow-wrap:anywhere] dark:text-slate-300">
                            {item.label}
                          </div>
                          <div className="h-2 overflow-hidden rounded-full bg-gray-100 dark:bg-slate-800">
                            {/* Width is the TRUE share of answers (a 4% option renders at 4%),
                                not normalized to the largest option. A non-zero count keeps a
                                visible 2% sliver even when it rounds to 0%. */}
                            <div
                              className="h-full bg-primary-500 rounded-full transition-all"
                              style={{ width: `${Math.max(item.percentage, item.count > 0 ? 2 : 0)}%` }}
                            />
                          </div>
                          <div className="text-right text-[13px] leading-5 tabular-nums">
                            <span className="font-medium text-gray-900 dark:text-white">{item.percentage}%</span>
                            <span className="ml-1 text-xs text-gray-500 dark:text-slate-400">({item.count})</span>
                          </div>
                        </div>
                      ))}
                    </div>
                  </Panel>
                ))}
              </div>}

              {/* E2EE (§9.2): private-form placeholder for answer-derived analytics. */}
              {isPrivateForm && (
                <Panel title="Private form — open records to view" icon={<Lock className="h-4 w-4 text-green-600 dark:text-green-400" />}>
                  <p className="text-sm text-gray-500 dark:text-slate-400">
                    Answers are end-to-end encrypted, so field breakdowns and answer previews aren't available here.
                    Response counts and submission times above are unaffected.
                  </p>
                </Panel>
              )}
            </div>

            {/* Recent responses: the latest ten as a dense table (the look of the responses list),
                and as cards where there is no room for columns. */}
            {!previewError && <section className="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm dark:border-slate-700 dark:bg-slate-900/60">
              <div className="flex items-center justify-between gap-3 border-b border-gray-200 px-3 py-2 dark:border-slate-700">
                <h2 className="text-sm font-semibold text-gray-900 dark:text-white">Recent responses</h2>
                <Button variant="outline" size="sm" onClick={() => openPeriod('all')}>
                  View all
                </Button>
              </div>
                {isLoading ? (
                  <div className="space-y-3 p-3" aria-busy="true" aria-label="Loading responses">
                    {Array.from({ length: 4 }).map((_, i) => <ListRowSkeleton key={i} />)}
                  </div>
                ) : responses.length === 0 ? (
                  <EmptyState
                    icon={Inbox}
                    title="No responses yet"
                    description="Share your form to start collecting responses."
                    action={<Button onClick={() => setShowEmbedModal(true)}>Share form</Button>}
                    className="py-8"
                  />
                ) : (
                  <div ref={previewRef}>
                    {previewCards ? (
                      <ul className="divide-y divide-gray-100 dark:divide-slate-800">
                        {responses.slice(0, 10).map((response) => (
                          <li key={response.id}>
                            <button
                              type="button"
                              onClick={() => openResponse(response.id)}
                              title="Open this response"
                              className="w-full cursor-pointer p-3 text-left transition-colors hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary-500 dark:hover:bg-white/[0.03]"
                            >
                              <p className="text-sm font-medium text-gray-900 dark:text-white">{formatDate(response.submittedAt)}</p>
                              {/* Each answer's name over its value, two to a line, as on the responses list. */}
                              <dl className="mt-1.5 grid grid-cols-2 gap-x-4 gap-y-1.5">
                                {previewFields.map((field) => (
                                  <div key={field.id} className="min-w-0">
                                    <dt className="truncate text-[11px] text-gray-500 dark:text-slate-400">{field.label}</dt>
                                    <dd className="truncate text-sm text-gray-700 dark:text-slate-200">
                                      {isPrivateForm
                                        ? '🔒'
                                        : field.type === 'linked_record'
                                          ? (resolvedLinkLabel(response, field.id) ?? formatPreviewValue(field, response.answers?.[field.id]))
                                          : formatPreviewValue(field, response.answers?.[field.id])}
                                    </dd>
                                  </div>
                                ))}
                              </dl>
                            </button>
                          </li>
                        ))}
                      </ul>
                    ) : (
                    <table className="w-full table-fixed">
                      <caption className="sr-only">Recent responses to {form.title}</caption>
                      <thead className="border-b border-gray-200 bg-slate-100 dark:border-slate-700 dark:bg-slate-800">
                        <tr>
                          <th className="w-28 px-3 py-2 text-left text-xs font-semibold text-slate-600 dark:text-slate-300">ID</th>
                          <th className="w-44 px-3 py-2 text-left text-xs font-semibold text-slate-600 dark:text-slate-300">Submitted</th>
                          {hasDuration && <th className="w-24 px-3 py-2 text-right text-xs font-semibold text-slate-600 dark:text-slate-300">Duration</th>}
                          {visiblePreview.map((field) => (
                            <th key={field.id} className="px-3 py-2 text-left text-xs font-semibold text-slate-600 dark:text-slate-300" title={field.label}>
                              <span className="block truncate">{field.label}</span>
                            </th>
                          ))}
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-gray-100 dark:divide-slate-800">
                        {responses.slice(0, 10).map((response) => (
                          <tr
                            key={response.id}
                            onClick={() => openResponse(response.id)}
                            className="cursor-pointer transition-colors hover:bg-gray-50 dark:hover:bg-white/[0.03]"
                          >
                            <td className="truncate px-3 py-1.5 text-[13px]">
                              {/* Real button inside the row so keyboard users can open it too. */}
                              <button
                                type="button"
                                onClick={(e) => { e.stopPropagation(); openResponse(response.id); }}
                                title="Open this response"
                                aria-label={`Open response ${response.id.slice(0, 8)}`}
                                className="font-mono text-xs text-primary-700 dark:text-primary-300 hover:text-primary-600 dark:hover:text-primary-400 rounded cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
                              >
                                #{response.id.slice(0, 8)}
                              </button>
                            </td>
                            <td className="truncate px-3 py-1.5 text-[13px] tabular-nums text-gray-600 dark:text-slate-300">
                              {formatDate(response.submittedAt)}
                            </td>
                            {hasDuration && <td className="px-3 py-1.5 text-right text-[13px] tabular-nums text-gray-600 dark:text-slate-300">
                              {formatDuration(response.completionTime)}
                            </td>}
                            {visiblePreview.map((field) => {
                              const text = isPrivateForm
                                ? '🔒'
                                : field.type === 'linked_record'
                                  ? (resolvedLinkLabel(response, field.id) ?? formatPreviewValue(field, response.answers?.[field.id]))
                                  : formatPreviewValue(field, response.answers?.[field.id]);
                              return (
                                <td key={field.id} className="truncate px-3 py-1.5 text-[13px] text-gray-600 dark:text-slate-300" title={text}>
                                  {text}
                                </td>
                              );
                            })}
                          </tr>
                        ))}
                      </tbody>
                    </table>
                    )}
                  </div>
                )}
            </section>}
          </>
        )}
      </div>

      {/* Embed Modal */}
      <EmbedModal
        isOpen={showEmbedModal}
        onClose={() => setShowEmbedModal(false)}
        formId={form.id}
        formTitle={form.title}
        formStatus={form.status}
        publicUnfillableFields={publicUnfillableFieldLabels(form.fields)}
      />
    </div>
  );
}
