import { SuiteLink } from '../components/suites/SuiteLink';
import { Suspense, useState, useEffect, useMemo, useRef, useCallback } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { createPortal } from 'react-dom';

import { logger } from '../lib/logger';
import { readDashboardActivity } from '../lib/dashboardActivity';
import { returnToState } from '../hooks/useReturnTo';
import { useDocumentTitle } from '../hooks/useDocumentTitle';
import { useCurrentTime } from '../hooks/useCurrentTime';
import { useFreshForms } from '../hooks/useFreshForms';
import { deferEffect } from '../lib/deferredEffect';
import {
  FileText,
  Eye,
  Plus,
  Pencil,
  BarChart3,
  Trash2,
  Download,
  MoreVertical,
  Database,
  FileJson,
  Table,
  Share2,
  Clock,
  ArrowRight,
  TrendingDown,
  TrendingUp,
  Inbox,
  Package,
  Boxes,
  Search,
  ShieldCheck,
  AlertTriangle,
  X,
  Workflow,
  KeyRound,
  ChevronDown,
} from 'lucide-react';
import { Popover } from '../components/ui/Popover';
import { Header } from '../components/layout/Header';
import { PageBody } from '../components/layout/PageBody';
import { useStarredApps, starredFirst } from '../hooks/useStarredApps';
import { AppsTable } from '../components/apps/AppsTable';
import { Card, CardContent } from '../components/ui/Card';
import { ListRowSkeleton, Skeleton } from '../components/ui/Skeleton';
import { EmptyState } from '../components/ui/EmptyState';
import { ShowMore } from '../components/ui/ShowMore';
import { Button } from '../components/ui/Button';
import { Badge } from '../components/ui/Badge';
import { useFormStore } from '../stores/formStore';
import { toast } from '../stores/toastStore';
import { useResponseStore } from '../stores/responseStore';
import { useAuthStore } from '../stores/authStore';
import { openAppList, useAppStore } from '../stores/appStore';
import { api } from '../lib/api';
import { loadUiCache, saveUiCache } from '../lib/uiCache';
import { loadAppGroupsCache, fetchAppGroups, type AppGroup } from '../lib/appGroups';
import { actionsMenuPosition, isMenuScroll, moveMenuFocus } from '../lib/actionsMenu';
import { isDemoLocalId } from '../lib/demoLocal';
import { cn, formatBytes, formatRelativeTime, sanitizeFilename, parseServerDate } from '../lib/utils';
import { lazyWithRetry } from '../lib/lazyWithRetry';
import { useFormPreview } from '../components/builder/useFormPreview';
import { WelcomeModal } from '../components/onboarding/WelcomeModal';
import { ConfirmDialog } from '../components/ui/ConfirmDialog';
import { PrivateLockBadge } from '../components/forms/PrivateLockBadge';
import { useCreateFormFlow } from '../hooks/useCreateFormFlow';
import type { AppSummary } from '../types/app';
import type { Form } from '../types/form';

// Each is opened from a menu. Through the builder's index they brought the whole form editor to Home.
const EmbedModal = lazyWithRetry(() => import('../components/builder/EmbedModal').then(m => ({ default: m.EmbedModal })));
const PackImportModal = lazyWithRetry(() => import('../components/builder/PackImportModal').then(m => ({ default: m.PackImportModal })));
// Below the page's own content, and drawn once it knows whether an AI can answer: it brings the
// AI providers and the computer's encrypted tunnel, which nothing else on Home uses.
const CreateBand = lazyWithRetry(() => import('../components/chat/CreateBand').then(m => ({ default: m.CreateBand })));
// The demo account's alone.
const DemoCatalogue = lazyWithRetry(() => import('../components/demo/DemoCatalogue').then(m => ({ default: m.DemoCatalogue })));
const DemoNavigation = lazyWithRetry(() => import('../components/demo/DemoCatalogue').then(m => ({ default: m.DemoNavigation })));

interface DashboardStats {
  totalResponses: number;
}

// The dashboard can show the last visit's per-user aggregates during refresh.
interface DashboardStatsCache {
  totalResponses: number;
  responseCounts: Record<string, number>;
  pulses: Record<string, PulseDay[]>;
  recent: RecentSubmission[];
  /** formId → epoch-ms of the most recent submission (drives the Last response sort). */
  lastActivity?: Record<string, number>;
}

interface BrowserResponseStats {
  totalResponses: number;
  responseCounts: Record<string, number>;
  pulses: Record<string, PulseDay[]>;
  recent: RecentSubmission[];
  lastActivity: Record<string, number>;
}

interface RecentSubmission {
  id: string;
  formId: string;
  formTitle: string;
  submittedAt: string;
}

// One link per active form, including when an older cache contains several
// submissions to the same form. Never copy answers into the Home cache.
function latestByForm(rows: RecentSubmission[]): RecentSubmission[] {
  const latest = new Map<string, RecentSubmission>();
  for (const row of rows) {
    const previous = latest.get(row.formId);
    if (!previous || parseServerDate(row.submittedAt) > parseServerDate(previous.submittedAt)) latest.set(row.formId, row);
  }
  return Array.from(latest.values())
    .sort((a, b) => parseServerDate(b.submittedAt).getTime() - parseServerDate(a.submittedAt).getTime())
    .slice(0, 5);
}

type DashFormsSort = 'activity' | 'edited' | 'created' | 'responses';
const DASH_FORMS_SORT_KEY = 'dashboard.formsSort';
const DASH_FORMS_PAGE = 10;
const DASH_FORMS_INITIAL = 5;
/** How many apps Home lists, most recently changed first; the Apps page has all of them. */
const HOME_APPS = 4;

// Within this window a remount reuses the cache without refetching at all —
// avoid refreshing every activity batch when returning from Forms.
const STATS_FRESH_MS = 60_000;

/** Home's apps list names no templates: one empty map, the same one on every render. */
const NO_PACK_NAMES: Record<string, string> = {};

// ---------------------------------------------------------------------------
// The 14-day pulse strip — the dashboard's signature element. One row per form:
// a bar per local calendar day (oldest → today), fill opacity graded by that
// day's response count so the shape registers even on a quiet form, with
// today's bar always at full opacity to mark the live edge of the ledger.
// ---------------------------------------------------------------------------

const PULSE_DAYS = 14;
const HOME_ORIGIN = returnToState('/dashboard', 'Home');

interface PulseDay {
  /** Local calendar date, 'YYYY-MM-DD'. */
  key: string;
  count: number;
  isToday: boolean;
}

function localDateKey(d: Date): string {
  const y = d.getFullYear();
  const m = String(d.getMonth() + 1).padStart(2, '0');
  const day = String(d.getDate()).padStart(2, '0');
  return `${y}-${m}-${day}`;
}

// The last `n` local calendar dates, oldest first, ending with today.
function lastNDayKeys(n: number): string[] {
  const now = new Date();
  const keys: string[] = [];
  for (let i = n - 1; i >= 0; i--) {
    keys.push(localDateKey(new Date(now.getFullYear(), now.getMonth(), now.getDate() - i)));
  }
  return keys;
}

const shortDate = new Intl.DateTimeFormat(undefined, { day: 'numeric', month: 'short' });
const shortWeekday = new Intl.DateTimeFormat(undefined, { weekday: 'short' });

function dayLabel(key: string, format = shortDate): string {
  const [y, m, d] = key.split('-').map(Number);
  return format.format(new Date(y, m - 1, d));
}

// API mode: the backend already buckets into local-calendar-day counts (when we pass
// tzOffsetMinutes), but only returns days that had ≥1 response, over a 30-day window.
// Zero-fill onto the last PULSE_DAYS days so quiet days still render a bar.
function buildPulseFromSparse(sparse: Array<{ date: string; count: number }> | undefined): PulseDay[] {
  const keys = lastNDayKeys(PULSE_DAYS);
  const todayKey = keys[keys.length - 1];
  const counts = new Map((sparse ?? []).map((d) => [d.date, d.count] as const));
  return keys.map((key) => ({ key, count: counts.get(key) ?? 0, isToday: key === todayKey }));
}

// Local storage mode: bucket raw response timestamps into local calendar days ourselves.
function buildPulseFromTimestamps(timestamps: string[]): PulseDay[] {
  const keys = lastNDayKeys(PULSE_DAYS);
  const todayKey = keys[keys.length - 1];
  const counts = new Map<string, number>();
  for (const ts of timestamps) {
    const key = localDateKey(parseServerDate(ts));
    counts.set(key, (counts.get(key) ?? 0) + 1);
  }
  return keys.map((key) => ({ key, count: counts.get(key) ?? 0, isToday: key === todayKey }));
}

const EMPTY_PULSE_BAR_H = 2; // px — the sliver a zero-response day still shows

function PulseStrip({ days, className, loading = false }: { days: PulseDay[]; className?: string; loading?: boolean }) {
  const [hoverIndex, setHoverIndex] = useState<number | null>(null);
  // `realMax` is the true busiest-day count (0 for a quiet form); `scaleMax` floors that
  // to 1 purely so the height/opacity math below never divides by zero. Keep these
  // separate — the floor is a rendering detail, not a fact to report in the aria-label.
  const realMax = Math.max(...days.map((d) => d.count));
  const scaleMax = Math.max(1, realMax);
  const barCount = days.length || PULSE_DAYS;
  const viewWidth = 168;
  const height = 42;
  const barWidth = barCount === 7 ? 14 : 7;
  const gap = barCount > 1 ? (viewWidth - barCount * barWidth) / (barCount - 1) : 0;
  const chartBottom = height - 3;
  const chartHeight = 32;

  if (loading) {
    return (
      <div className={cn('flex h-[42px] w-full min-w-[7rem] items-end gap-1', className)} aria-hidden="true">
        {Array.from({ length: barCount }).map((_, i) => (
          <span
            key={i}
            className="min-w-0 flex-1 animate-pulse rounded-t-[3px] bg-primary-200/70 dark:bg-primary-500/20"
            style={{ height: `${8 + ((i * 7) % 28)}px`, opacity: i === barCount - 1 ? 0.7 : 0.4 }}
          />
        ))}
      </div>
    );
  }

  return (
    <div className={cn('relative h-[42px] w-full min-w-[7rem]', className)}>
      <svg
        width="100%"
        height={height}
        viewBox={`0 0 ${viewWidth} ${height}`}
        preserveAspectRatio="none"
        role="img"
        aria-description={days.map(day => `${dayLabel(day.key)} ${day.count}`).join(', ')}
        aria-label={`Responses over the last ${days.length} days: ${days.reduce((s, d) => s + d.count, 0)} total, busiest day ${realMax}`}
      >
        {[chartBottom - chartHeight, chartBottom - chartHeight / 2, chartBottom].map((y) => (
          <line
            key={y}
            x1={0}
            x2={viewWidth}
            y1={y}
            y2={y}
            stroke="currentColor"
            className="text-gray-200/80 dark:text-white/[0.07]"
            strokeWidth={1}
            vectorEffect="non-scaling-stroke"
          />
        ))}
        {days.map((d, i) => {
          const barHeight = Math.max(EMPTY_PULSE_BAR_H + 1, Math.round((d.count / scaleMax) * chartHeight));
          const x = i * (barWidth + gap);
          const y = chartBottom - barHeight;
          // Quiet days remain visible against the guides; today is slightly stronger so
          // the live edge is obvious without pretending a zero-response day has activity.
          const opacity = d.count === 0 ? (d.isToday ? 0.32 : 0.12) : 0.45 + (d.count / scaleMax) * 0.55;
          return (
            <g key={d.key}>
              {/* Full-height, gap-inclusive hit area — the visible bar can be as
                  short as 2px, too small a target to hover reliably on its own. */}
              <rect
                x={Math.max(0, x - gap / 2)}
                y={0}
                width={barWidth + gap}
                height={height}
                fill="transparent"
                onMouseEnter={() => setHoverIndex(i)}
                onMouseLeave={() => setHoverIndex((cur) => (cur === i ? null : cur))}
              >
                <title>{`${dayLabel(d.key)} · ${d.count} response${d.count === 1 ? '' : 's'}`}</title>
              </rect>
              <rect
                x={x}
                y={y}
                width={barWidth}
                height={barHeight}
                rx={2}
                fill="rgb(var(--primary-600))"
                style={{ opacity }}
                pointerEvents="none"
              />
            </g>
          );
        })}
      </svg>
      {hoverIndex !== null && days[hoverIndex] && (
        <div
          className={cn(
            'pointer-events-none absolute -top-7 z-10 whitespace-nowrap rounded-md border border-gray-200 bg-white px-1.5 py-0.5 font-mono text-[10px] text-gray-700 shadow-md motion-safe:transition-opacity dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200',
            hoverIndex > 2 && hoverIndex < days.length - 3 && '-translate-x-1/2'
          )}
          style={
            hoverIndex <= 2
              ? { left: 0 }
              : hoverIndex >= days.length - 3
                ? { right: 0 }
                : { left: `${((hoverIndex + 0.5) / days.length) * 100}%` }
          }
        >
          {dayLabel(days[hoverIndex].key)} · {days[hoverIndex].count} response{days[hoverIndex].count === 1 ? '' : 's'}
        </div>
      )}
    </div>
  );
}

/** Select a day with a tap or the arrow keys. A mouse hover previews it. */
function ResponseChart({ days }: { days: PulseDay[] }) {
  const [selected, setSelected] = useState(days.length - 1);
  const [hovered, setHovered] = useState<number | null>(null);
  const active = hovered ?? selected;
  const current = days[active];
  const max = Math.max(...days.map(day => day.count));
  const total = days.reduce((sum, day) => sum + day.count, 0);
  return (
    <fieldset className="mt-4 min-w-0" aria-label={`Responses over the last ${days.length} days: ${total} total, busiest day ${max}`}>
      <div
        className="relative flex h-24 border-b border-slate-200 dark:border-slate-700"
        onPointerLeave={() => setHovered(null)}
        onKeyDown={() => setHovered(null)}
      >
        {[0, 33, 66].map(top => (
          <span key={top} aria-hidden="true" className="pointer-events-none absolute inset-x-0 border-t border-dashed border-slate-200 dark:border-slate-700/70" style={{ top: `${top}%` }} />
        ))}
        {days.map((day, index) => (
          <label
            key={day.key}
            className="relative flex min-w-0 flex-1 cursor-pointer items-end justify-center rounded-md has-focus-visible:outline-2 has-focus-visible:outline-primary-500"
            onPointerEnter={e => { if (e.pointerType === 'mouse') setHovered(index); }}
          >
            <input
              type="radio"
              name="activity-day"
              className="sr-only"
              aria-label={`${dayLabel(day.key)}, ${day.count} ${day.count === 1 ? 'response' : 'responses'}`}
              checked={selected === index}
              onChange={() => setSelected(index)}
            />
            <span
              aria-hidden="true"
              className={cn(
                'w-3/5 max-w-9 rounded-t-[4px] motion-safe:transition-colors',
                index === active ? 'bg-primary-600 dark:bg-primary-400' : 'bg-primary-300 dark:bg-primary-500/50',
              )}
              style={{ height: day.count ? `max(3px, ${day.count / max * 100}%)` : '2px' }}
            />
          </label>
        ))}
      </div>
      <div className="mt-1.5 flex justify-between text-[11px] font-medium text-slate-600 dark:text-slate-400" aria-hidden="true">
        {days.length === 7
          ? days.map(day => <span className="flex-1 text-center" key={day.key}>{dayLabel(day.key, shortWeekday)}</span>)
          : <><span>{dayLabel(days[0].key)}</span><span>Today</span></>}
      </div>
      <p className="mt-4 flex items-center justify-between gap-2 text-xs font-medium text-slate-600 dark:text-slate-300">
        <span className="inline-flex items-center gap-2">
          <span className="size-2 rounded-sm bg-primary-600 dark:bg-primary-400" />
          {current.isToday ? 'Today' : dayLabel(current.key)}
        </span>
        <span className="tabular-nums">{current.count.toLocaleString()} {current.count === 1 ? 'response' : 'responses'}</span>
      </p>
    </fieldset>
  );
}

// Summarize the displayed form charts. Match by date because cached and
// freshly fetched rows can straddle midnight.
function ActivitySummary({ forms, pulses, totalResponses }: {
  forms: Form[];
  pulses: Record<string, PulseDay[]>;
  totalResponses: number;
}) {
  const [period, setPeriod] = useState(7);
  const summary = useMemo(() => {
    const windowKeys = lastNDayKeys(PULSE_DAYS);
    const keys = windowKeys.slice(-period);
    const counts = new Map(keys.map(key => [key, 0]));
    let active = 0;
    let total = 0;
    let previous = 0;
    let comparable = period === 7;
    for (const form of forms) {
      const days = pulses[form.id];
      if (!days) return null;
      // Both sources zero-fill the last fortnight, oldest first. Skip the
      // comparison if a midnight rollover left a form with stale dates.
      if (days.length !== windowKeys.length || days.some((d, i) => d.key !== windowKeys[i])) comparable = false;
      let sum = 0;
      for (const { key, count } of days) {
        const current = counts.get(key);
        if (current === undefined) {
          previous += count;
          continue;
        }
        counts.set(key, current + count);
        sum += count;
      }
      if (sum > 0) active++;
      total += sum;
    }
    const days = keys.map((key, i) => ({ key, count: counts.get(key) ?? 0, isToday: i === period - 1 }));
    return { active, total, days, change: comparable && (total || previous) ? total - previous : null };
  }, [period, forms, pulses]);

  if (!summary) return null;

  return (
    <div className="border-b border-slate-200 bg-linear-to-br from-primary-50/70 to-transparent p-5 dark:border-slate-700 dark:from-primary-500/10">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="text-sm font-medium text-slate-600 dark:text-slate-300">Responses</p>
        <div className="inline-flex rounded-lg bg-slate-100 p-0.5 dark:bg-white/[0.06]" role="group" aria-label="Response period">
          {[7, PULSE_DAYS].map(n => (
            <button
              type="button"
              key={n}
              aria-label={`Last ${n} days`}
              aria-pressed={period === n}
              onClick={() => setPeriod(n)}
              className="min-h-8 cursor-pointer rounded-md px-2 text-xs font-semibold text-slate-600 outline-offset-2 hover:text-slate-900 focus-visible:outline-2 focus-visible:outline-primary-500 aria-pressed:bg-white aria-pressed:text-primary-700 aria-pressed:shadow-sm max-sm:min-h-11 dark:text-slate-400 dark:hover:text-white dark:aria-pressed:bg-slate-700 dark:aria-pressed:text-white"
            >
              {n} days
            </button>
          ))}
        </div>
      </div>
      <p className="mt-1 flex flex-wrap items-baseline gap-x-2 text-xs text-slate-600 dark:text-slate-400" aria-live="polite">
        <strong className="text-3xl font-semibold tracking-tight text-slate-900 tabular-nums dark:text-white">{summary.total.toLocaleString()}</strong>
        <span className="sr-only">{summary.total === 1 ? 'response' : 'responses'} in the last {period} days</span>
        {summary.active > 0
          ? <span>across {summary.active} form{summary.active === 1 ? '' : 's'}</span>
          : <span>{totalResponses.toLocaleString()} all time</span>}
        {summary.change !== null && (
          <span className="mt-1 flex w-full items-center gap-1.5">
            {summary.change > 0 && <TrendingUp className="size-4 text-teal-700 dark:text-teal-300" aria-hidden="true" />}
            {summary.change < 0 && <TrendingDown className="size-4" aria-hidden="true" />}
            {summary.change === 0 ? 'Same as' : `${Math.abs(summary.change).toLocaleString()} ${summary.change > 0 ? 'more' : 'fewer'} than`} the previous 7 days
          </span>
        )}
      </p>
      <ResponseChart key={period} days={summary.days} />
    </div>
  );
}

// Per-form accent dots in the activity rail — real categorical identity (same color =
// same form) replacing the old uniform green "Zap" chip, which carried no information.
// Assigned by a stable hash of the form id (not by position in a recency-sorted list),
// so a form's dot color survives reordering as `updatedAt` changes across renders.
const ACTIVITY_ACCENT_DOTS = ['bg-blue-500', 'bg-violet-500', 'bg-teal-500', 'bg-amber-500', 'bg-rose-500', 'bg-cyan-500'];

function hashToIndex(id: string, mod: number): number {
  let hash = 0;
  for (let i = 0; i < id.length; i++) {
    hash = (hash * 31 + id.charCodeAt(i)) | 0;
  }
  return Math.abs(hash) % mod;
}

function accentDotForForm(formId: string): string {
  return ACTIVITY_ACCENT_DOTS[hashToIndex(formId, ACTIVITY_ACCENT_DOTS.length)];
}

// Dropdown Menu component for form actions — uses createPortal to escape stacking context
function FormActionsDropdown({
  formId,
  formTitle,
  onDelete,
  onEdit,
  onPreview,
  onAnalytics,
  onViewData,
  onShare,
}: {
  formId: string;
  formTitle: string;
  onDelete: () => void;
  onEdit: () => void;
  onPreview: () => void;
  onAnalytics: () => void;
  onViewData: () => void;
  onShare: () => void;
}) {
  const [isOpen, setIsOpen] = useState(false);
  const [isExporting, setIsExporting] = useState(false);
  const [menuRect, setMenuRect] = useState<DOMRect | null>(null);
  const buttonRef = useRef<HTMLButtonElement>(null);
  const menuRef = useRef<HTMLDivElement>(null);
  const wasOpen = useRef(false);

  // Into the menu when it opens and back to its button when it closes, as on the forms list.
  // Neither scrolls the page: that would close the menu, or undo the scroll that closed it.
  useEffect(() => {
    if (isOpen) {
      wasOpen.current = true;
      menuRef.current?.querySelector<HTMLButtonElement>('[role="menuitem"]')?.focus({ preventScroll: true });
    } else if (wasOpen.current) {
      wasOpen.current = false;
      buttonRef.current?.focus({ preventScroll: true });
    }
  }, [isOpen]);

  // Close on scroll/resize to prevent stale positioning — but not on the menu scrolling itself
  // (isMenuScroll): the phone-width variant outgrows a short viewport, and scrolling it to reach
  // Export or Delete closed it, as it did the forms list's menu.
  useEffect(() => {
    if (!isOpen) return;
    const close = () => setIsOpen(false);
    const onScroll = (e: Event) => { if (!isMenuScroll(e)) close(); };
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') setIsOpen(false); };
    window.addEventListener('scroll', onScroll, true);
    window.addEventListener('resize', close);
    document.addEventListener('keydown', onKey);
    return () => {
      window.removeEventListener('scroll', onScroll, true);
      window.removeEventListener('resize', close);
      document.removeEventListener('keydown', onKey);
    };
  }, [isOpen]);

  const toggleMenu = useCallback(() => {
    if (isOpen) {
      setIsOpen(false);
    } else {
      setMenuRect(buttonRef.current?.getBoundingClientRect() ?? null);
      setIsOpen(true);
    }
  }, [isOpen]);

  const handleExportSqlite = async () => {
    setIsExporting(true);
    try {
      await api.downloadSqlite(formId, formTitle);
    } catch (error) {
      logger.error('Failed to export SQLite:', error);
      toast.error('Export failed', error instanceof Error ? error.message : 'Failed to export SQLite database');
    } finally {
      setIsExporting(false);
      setIsOpen(false);
    }
  };

  const handleExportJson = async () => {
    setIsExporting(true);
    try {
      await api.downloadJson(formId, formTitle);
    } catch (error) {
      logger.error('Failed to export JSON:', error);
      toast.error('Export failed', error instanceof Error ? error.message : 'Failed to export JSON');
    } finally {
      setIsExporting(false);
      setIsOpen(false);
    }
  };

  const handleExportCsv = async () => {
    setIsExporting(true);
    try {
      const blob = await api.exportResponses(formId);
      const url = window.URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = `${sanitizeFilename(formTitle)}-responses.csv`;
      document.body.appendChild(link);
      link.click();
      document.body.removeChild(link);
      window.URL.revokeObjectURL(url);
    } catch (error) {
      logger.error('Failed to export CSV:', error);
      toast.error('Export failed', 'Failed to export CSV');
    } finally {
      setIsExporting(false);
      setIsOpen(false);
    }
  };

  return (
    <div className="relative">
      <Button
        ref={buttonRef}
        variant="ghost"
        size="sm"
        className="px-2 max-sm:min-w-11"
        onClick={toggleMenu}
        disabled={isExporting}
        title="More actions"
        aria-label={`Actions for ${formTitle}`}
        aria-haspopup="menu"
        aria-expanded={isOpen}
      >
        {isExporting ? (
          <div className="h-4 w-4 animate-spin rounded-full border-2 border-gray-300 dark:border-slate-600 border-t-gray-600 dark:border-t-slate-300" />
        ) : (
          <MoreVertical className="h-4 w-4" />
        )}
      </Button>
      {isOpen && menuRect && createPortal(
        <div className="fixed inset-0" style={{ zIndex: 60 }}>
          <div className="absolute inset-0 bg-transparent" onClick={() => setIsOpen(false)} />
          <div
            ref={menuRef}
            role="menu"
            aria-label={`Actions for ${formTitle}`}
            onKeyDown={(e) => moveMenuFocus(e, () => setIsOpen(false))}
            // Fitted to the room on the chosen side (actionsMenuPosition): flipping above a
            // trigger near the top of a short viewport used to run the menu off its top edge.
            className="absolute w-48 bg-white dark:bg-slate-900 rounded-xl shadow-xl shadow-gray-900/10 dark:shadow-black/30 border border-gray-200/80 dark:border-slate-800 py-1 ring-1 ring-black/5 dark:ring-white/[0.06] overflow-hidden overflow-y-auto overscroll-contain"
            style={actionsMenuPosition(menuRect)}
          >
            {/* Quick actions (always available in menu so Share & embed is reachable on desktop
                and Preview/Analytics/View data remain reachable at mid container widths) */}
            <div>
              <button
                onClick={() => { onEdit(); setIsOpen(false); }}
                role="menuitem"
                className="w-full px-3 py-2 text-sm text-left hover:bg-gray-50 dark:hover:bg-slate-800 text-gray-700 dark:text-slate-300 flex items-center gap-2 cursor-pointer"
              >
                <Pencil className="h-4 w-4 text-gray-500 dark:text-slate-400" />
                Edit
              </button>
              <button
                onClick={() => { onPreview(); setIsOpen(false); }}
                role="menuitem"
                className="w-full px-3 py-2 text-sm text-left hover:bg-gray-50 dark:hover:bg-slate-800 text-gray-700 dark:text-slate-300 flex items-center gap-2 cursor-pointer"
              >
                <Eye className="h-4 w-4 text-gray-500 dark:text-slate-400" />
                Preview
              </button>
              <button
                onClick={() => { onAnalytics(); setIsOpen(false); }}
                role="menuitem"
                className="w-full px-3 py-2 text-sm text-left hover:bg-gray-50 dark:hover:bg-slate-800 text-gray-700 dark:text-slate-300 flex items-center gap-2 cursor-pointer"
              >
                <BarChart3 className="h-4 w-4 text-gray-500 dark:text-slate-400" />
                Analytics
              </button>
              <button
                onClick={() => { onViewData(); setIsOpen(false); }}
                role="menuitem"
                className="w-full px-3 py-2 text-sm text-left hover:bg-gray-50 dark:hover:bg-slate-800 text-gray-700 dark:text-slate-300 flex items-center gap-2 cursor-pointer"
              >
                <Table className="h-4 w-4 text-gray-500 dark:text-slate-400" />
                View data
              </button>
              <button
                onClick={() => { onShare(); setIsOpen(false); }}
                role="menuitem"
                className="w-full px-3 py-2 text-sm text-left hover:bg-gray-50 dark:hover:bg-slate-800 text-gray-700 dark:text-slate-300 flex items-center gap-2 cursor-pointer"
              >
                <Share2 className="h-4 w-4 text-gray-500 dark:text-slate-400" />
                Share & embed
              </button>
              <div className="border-t border-gray-100 dark:border-slate-800 my-1" />
            </div>
            <div className="px-3 py-1.5 text-xs font-semibold text-gray-500 dark:text-slate-400 uppercase tracking-wider">
              Export
            </div>
            <button
              onClick={handleExportSqlite}
              role="menuitem"
              className="w-full px-3 py-2 text-sm text-left hover:bg-gray-50 dark:hover:bg-slate-800 text-gray-700 dark:text-slate-300 flex items-center gap-2 cursor-pointer"
            >
              <Database className="h-4 w-4 text-blue-500" />
              Download SQLite
            </button>
            <button
              onClick={handleExportJson}
              role="menuitem"
              className="w-full px-3 py-2 text-sm text-left hover:bg-gray-50 dark:hover:bg-slate-800 text-gray-700 dark:text-slate-300 flex items-center gap-2 cursor-pointer"
            >
              <FileJson className="h-4 w-4 text-green-500" />
              Export JSON
            </button>
            <button
              onClick={handleExportCsv}
              role="menuitem"
              className="w-full px-3 py-2 text-sm text-left hover:bg-gray-50 dark:hover:bg-slate-800 text-gray-700 dark:text-slate-300 flex items-center gap-2 cursor-pointer"
            >
              <Download className="h-4 w-4 text-purple-500" />
              Export CSV
            </button>
            <div className="border-t border-gray-100 dark:border-slate-800 my-1" />
            <button
              onClick={() => { onDelete(); setIsOpen(false); }}
              role="menuitem"
              className="w-full px-3 py-2 text-sm text-left hover:bg-red-500/10 text-red-600 dark:text-red-400 flex items-center gap-2 cursor-pointer"
            >
              <Trash2 className="h-4 w-4" />
              Delete form
            </button>
          </div>
        </div>,
        document.body
      )}
    </div>
  );
}

// Quick find: type-ahead over every form — jump straight to a form's records,
// builder, or analytics without scrolling the lists. "/" focuses it from
// anywhere on the page; ↑/↓ + Enter opens the highlighted form's records.
function QuickFind({
  forms,
  countOf,
  appOfForm,
}: {
  forms: Form[];
  countOf: (form: Form) => number;
  appOfForm: Record<string, string>;
}) {
  const navigate = useNavigate();
  const [q, setQ] = useState('');
  const [statusFilter, setStatusFilter] = useState<'all' | 'published' | 'draft' | 'archived'>('all');
  const [open, setOpen] = useState(false);
  const [highlight, setHighlight] = useState(0);
  const inputRef = useRef<HTMLInputElement>(null);
  const wrapRef = useRef<HTMLDivElement>(null);

  // "/" focuses the quick find unless the user is already typing somewhere.
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      const t = e.target as HTMLElement | null;
      if (e.key === '/' && t && !['INPUT', 'TEXTAREA', 'SELECT'].includes(t.tagName) && !t.isContentEditable) {
        e.preventDefault();
        inputRef.current?.focus();
        inputRef.current?.scrollIntoView?.({ block: 'nearest' });
        setOpen(true);
      }
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, []);

  // Clicking outside closes the results panel.
  useEffect(() => {
    const onDown = (e: MouseEvent) => {
      if (wrapRef.current && !wrapRef.current.contains(e.target as Node)) setOpen(false);
    };
    document.addEventListener('mousedown', onDown);
    return () => document.removeEventListener('mousedown', onDown);
  }, []);

  const results = useMemo(() => {
    const t = q.trim().toLowerCase();
    return forms
      .filter((f) => statusFilter === 'all' || f.status === statusFilter)
      .filter((f) => !t || f.title.toLowerCase().includes(t) || (appOfForm[f.id] ?? '').toLowerCase().includes(t))
      .sort((a, b) => parseServerDate(b.updatedAt).getTime() - parseServerDate(a.updatedAt).getTime())
      .slice(0, 8);
  }, [forms, q, statusFilter, appOfForm]);
  // Keep the highlighted row in view when the results panel scrolls.
  const hi = Math.min(highlight, Math.max(0, results.length - 1));
  const moveHighlight = (offset: number) => {
    if (!results.length) return;
    const next = Math.min(Math.max(hi + offset, 0), results.length - 1);
    setHighlight(next);
    document.getElementById(`dashboard-match-${next}`)?.scrollIntoView?.({ block: 'nearest' });
  };

  const openRecords = (form: Form) => { setOpen(false); navigate(`/responses/${form.id}`); };
  const shortcut = 'grid size-8 place-items-center rounded-lg text-gray-600 hover:bg-primary-50 hover:text-primary-700 max-sm:size-11 dark:text-slate-400 dark:hover:bg-primary-500/10 dark:hover:text-primary-300';

  return (
    <div
      ref={wrapRef}
      data-bot-showcase="dashboard-quick-search"
      className="relative min-w-0 flex-1 @3xl/dash:max-w-md"
      onBlur={e => {
        if (e.relatedTarget && !e.currentTarget.contains(e.relatedTarget)) setOpen(false);
      }}
      onKeyDown={e => {
        if (e.key === 'Escape' && open) {
          inputRef.current?.focus();
          setOpen(false);
        }
      }}
    >
      <div className="relative">
        <Search className="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 h-4 w-4 text-gray-500 dark:text-slate-400" />
        <input
          ref={inputRef}
          type="text"
          role="combobox"
          aria-expanded={open}
          aria-haspopup="grid"
          aria-controls={open ? 'dashboard-quick-find-list' : undefined}
          aria-activedescendant={open && results.length > 0 ? `dashboard-match-${hi}` : undefined}
          aria-label="Quick find a form"
          placeholder="Search your forms"
          value={q}
          onChange={(e) => { setQ(e.target.value); setHighlight(0); setOpen(true); }}
          onClick={() => setOpen(true)}
          onFocus={() => setOpen(true)}
          onKeyDown={(e) => {
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
              e.preventDefault();
              if (open) moveHighlight(e.key === 'ArrowDown' ? 1 : -1);
              else setOpen(true);
            } else if (e.key === 'Enter' && open && results[hi]) {
              e.preventDefault();
              openRecords(results[hi]);
            }
          }}
          className="h-11 w-full scroll-mt-28 pl-10 pr-12 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-900/60 text-base sm:h-10 sm:text-sm text-gray-900 dark:text-white placeholder:text-gray-500 dark:placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-primary-500/30 focus:border-primary-500 transition-colors shadow-sm"
        />
        <kbd className="pointer-events-none absolute right-3.5 top-1/2 -translate-y-1/2 hidden sm:inline-flex items-center rounded border border-gray-200 dark:border-slate-700 bg-gray-50 dark:bg-slate-800 px-1.5 py-0.5 text-[11px] font-medium text-gray-500 dark:text-slate-400">/</kbd>
      </div>

      {open && (
        <div className="absolute z-20 mt-2 max-h-[min(30rem,55dvh)] w-full overflow-y-auto overscroll-contain rounded-xl border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-900 shadow-xl shadow-gray-900/10 dark:shadow-black/40 @3xl/dash:w-lg">
          {/* Status filter chips */}
          <div className="flex flex-wrap items-center gap-1.5 px-2 py-2 border-b border-gray-100 dark:border-slate-800">
            {(['all', 'published', 'draft', 'archived'] as const).map((sf) => (
              <button
                key={sf}
                type="button"
                aria-pressed={statusFilter === sf}
                onClick={() => { setStatusFilter(sf); setHighlight(0); inputRef.current?.focus(); }}
                className={`px-2 py-1 max-sm:min-h-11 rounded-lg text-xs font-medium capitalize transition-colors cursor-pointer ${statusFilter === sf
                  ? 'bg-primary-100 text-primary-700 dark:bg-primary-500/20 dark:text-primary-300'
                  : 'text-gray-500 dark:text-slate-400 hover:bg-gray-100 dark:hover:bg-slate-800'}`}
              >
                {sf === 'all' ? 'All' : sf}
              </button>
            ))}
          </div>
          {results.length === 0 ? (
            <p id="dashboard-quick-find-list" role="status" className="px-4 py-6 text-center text-sm text-gray-500 dark:text-slate-400">No forms match.</p>
          ) : (
            <div id="dashboard-quick-find-list" role="grid" aria-label="Matching forms" className="divide-y divide-gray-100 dark:divide-slate-800/60">
              {results.map((form, i) => {
                const count = countOf(form);
                const appName = appOfForm[form.id];
                return (
                    <div
                      key={form.id}
                      id={`dashboard-match-${i}`}
                      role="row"
                      aria-selected={i === hi}
                      onMouseMove={() => setHighlight(i)}
                      onClick={() => openRecords(form)}
                      className={`flex items-center gap-1 py-1 pl-3 pr-1 sm:gap-3 sm:px-4 sm:py-2.5 cursor-pointer ${i === hi ? 'bg-primary-50 dark:bg-primary-500/10' : ''}`}
                    >
                      <div role="gridcell" className="min-w-0 flex-1">
                        <div className="flex items-center gap-2 min-w-0">
                          <span className="text-sm font-medium text-gray-900 dark:text-white truncate">{form.title}</span>
                          {appName && (
                            <span className="hidden max-w-32 truncate @3xl/dash:block flex-none rounded-full bg-gray-100 dark:bg-slate-800 px-2 py-0.5 text-[11px] font-medium text-gray-600 dark:text-slate-400">
                              {appName}
                            </span>
                          )}
                        </div>
                        <span className="block text-xs text-gray-600 dark:text-slate-400 capitalize">
                          {form.status} · {count} record{count === 1 ? '' : 's'}
                        </span>
                      </div>
                      <div role="gridcell" className="flex items-center gap-0.5 flex-none" onClick={(e) => e.stopPropagation()}>
                        <button
                          type="button"
                          onClick={() => openRecords(form)}
                          title="View records"
                          aria-label={`View records for ${form.title}`}
                          className={shortcut}
                        >
                          <Table className="h-4 w-4" />
                        </button>
                        <button
                          type="button"
                          onClick={() => { setOpen(false); navigate(`/builder/${form.id}`, { state: HOME_ORIGIN }); }}
                          title="Edit form"
                          aria-label={`Edit ${form.title}`}
                          className={shortcut}
                        >
                          <Pencil className="h-4 w-4" />
                        </button>
                        <button
                          type="button"
                          onClick={() => { setOpen(false); navigate(`/analytics/${form.id}`); }}
                          title="Analytics"
                          aria-label={`Analytics for ${form.title}`}
                          className={shortcut}
                        >
                          <BarChart3 className="h-4 w-4" />
                        </button>
                      </div>
                    </div>
                );
              })}
            </div>
          )}
          <p className="hidden border-t border-gray-100 px-4 py-2 text-xs text-gray-600 dark:border-slate-800 dark:text-slate-400 sm:block">
            Use ↑ and ↓ to select a form. Press Enter to open its records.
          </p>
        </div>
      )}
    </div>
  );
}

export function Dashboard() {
  useDocumentTitle('Home');
  const demo = useAuthStore((state) => !!state.user?.isDemo);
  return demo ? <DemoHome /> : <WorkspaceHome />;
}

type HomePanel = 'apps' | 'forms' | 'activity';

function DemoHome() {
  const [params] = useSearchParams();
  const tab = params.get('tab');
  if (tab && tab !== 'catalogue') {
    const panel = tab === 'apps' || tab === 'forms' || tab === 'activity' ? tab : null;
    return <WorkspaceHome key={tab} initialPanel={panel} />;
  }

  // Don't fetch reports or response histories just to browse public app previews.
  return (
    <div className="min-h-screen">
      <Header title="Home" />
      <PageBody>
        <DemoNavigation installed={false} />
        <SuiteLink label="Explore business suites" />
        <DemoCatalogue />
      </PageBody>
    </div>
  );
}

function WorkspaceHome({ initialPanel = null }: { initialPanel?: HomePanel | null }) {
  const now = useCurrentTime();
  const navigate = useNavigate();
  const { forms, createForm, setActiveForm, deleteForm, storageMode } = useFormStore();
  useFreshForms();
  // The list is on its way: for the first time, with nothing to show, or again over what is shown.
  const formsRefreshing = useFormStore((s) => s.isLoading || !s.isInitialized);
  const formsLoading = formsRefreshing && forms.length === 0;
  const { getResponsesByFormId, responses } = useResponseStore();
  const user = useAuthStore((state) => state.user);
  const [stats, setStats] = useState<DashboardStats>({ totalResponses: 0 });
  // A pending analytics request must never look like a quiet week.
  const [statsReady, setStatsReady] = useState(false);
  const [statsFetching, setStatsFetching] = useState(false);
  // api.request never throws — a 500 from every /analytics call returns {error} and used
  // to leave totalResponses at 0, which the page reported as "No responses yet" and
  // the cache then persisted. Track the failure so the page can say so instead of lying.
  const [statsFailed, setStatsFailed] = useState(false);
  const [statsReloadToken, setStatsReloadToken] = useState(0);
  // Cloud (API) mode keeps responses on the server, not in the local store, so
  // per-form counts + Recent Activity must come from the API (else the cards show
  // 0 / "No submissions yet" while the Total Responses stat shows the real number).
  const [responseCounts, setResponseCounts] = useState<Record<string, number>>({});
  // formId → most recent submission (epoch ms). API mode: derived from the analytics fetch
  // below; local mode: computed from the stored responses. Powers the Last response sort.
  const [apiLastActivity, setApiLastActivity] = useState<Record<string, number>>({});
  const [formsSort, setFormsSort] = useState<DashFormsSort>(() => {
    try {
      const v = localStorage.getItem(DASH_FORMS_SORT_KEY);
      return v === 'edited' || v === 'created' || v === 'responses' ? v : 'activity';
    } catch {
      return 'activity';
    }
  });
  const changeFormsSort = (v: DashFormsSort) => {
    setFormsSort(v);
    try { localStorage.setItem(DASH_FORMS_SORT_KEY, v); } catch { /* persistence is optional */ }
  };
  const [panel, setPanel] = useState<HomePanel | null>(initialPanel);
  const [formsShown, setFormsShown] = useState(DASH_FORMS_INITIAL);
  // Per-form 14-day activity, for the pulse strip (api mode; local mode derives its own below).
  const [apiPulses, setApiPulses] = useState<Record<string, PulseDay[]>>({});
  const [apiRecent, setApiRecent] = useState<RecentSubmission[]>([]);
  const [browserStats, setBrowserStats] = useState<BrowserResponseStats>({
    totalResponses: 0,
    responseCounts: {},
    pulses: {},
    recent: [],
    lastActivity: {},
  });
  const [browserStatsReady, setBrowserStatsReady] = useState(true);
  // formId -> the app it belongs to (cloud mode), so Recent Forms can tag which app a form is
  // part of (badge only — preview routing does its own fresh per-click context lookup).
  const [appOfForm, setAppOfForm] = useState<Record<string, string>>({});
  const [embedModalForm, setEmbedModalForm] = useState<{ id: string; title: string; status: Form['status'] } | null>(null);
  const { openNewForm: handleCreateForm, newFormPicker } = useCreateFormFlow();
  const [deleteTarget, setDeleteTarget] = useState<{ id: string; title: string } | null>(null);
  const [showPackImport, setShowPackImport] = useState(false);
  const [showShortcuts, setShowShortcuts] = useState(false);
  const shortcutsButton = useRef<HTMLButtonElement>(null);

  // Apps panel (cloud mode only — apps live on the server). Reuses the app store, which
  // persists across visits, so the section renders instantly on revisit.
  const { apps, fetchApps } = useAppStore();
  const appsFailed = useAppStore((s) => !!s.error) && storageMode === 'api';
  // Whether this visit has asked the server for the apps and been answered. An account is new
  // only once both its forms and its apps are known to be none: someone who hosts apps and has
  // no forms is not a newcomer, and used to be welcomed as one on every visit.
  const [appsAsked, setAppsAsked] = useState(false);
  useEffect(() => {
    if (storageMode !== 'api') return;
    let current = true;
    void openAppList().finally(() => { if (current) setAppsAsked(true); });
    return () => { current = false; };
  }, [storageMode]);
  const hasApps = storageMode === 'api' && apps.length > 0;
  const appsKnown = storageMode !== 'api' || appsAsked || hasApps;
  const stars = useStarredApps(user?.id);
  const recentApps = useMemo(
    () => storageMode === 'api'
      ? starredFirst([...apps].sort((a, b) => parseServerDate(b.updatedAt).getTime() - parseServerDate(a.updatedAt).getTime()), stars.starred).slice(0, HOME_APPS)
      : [],
    [apps, storageMode, stars]
  );
  // What the apps list shows beside each app (its data, who can use it), as the Apps page has it.
  // A server from before the summary answers 404: the rows then show what the apps say themselves.
  const [appSummaries, setAppSummaries] = useState<Record<string, AppSummary>>({});
  const appIdsKey = useMemo(() => apps.map((a) => a.id).sort().join(','), [apps]);
  useEffect(() => {
    if (storageMode !== 'api' || !appIdsKey) return;
    const stop = new AbortController();
    void api.getAppsSummary(stop.signal).then((result) => {
      if (!stop.signal.aborted && !result.error && result.data?.apps) setAppSummaries(result.data.apps);
    });
    return () => stop.abort();
  }, [storageMode, appIdsKey, user?.id]);

  // First-run onboarding: a welcome that routes a brand-new user into creating their first form.
  // Dismissal persists PER USER (namespaced by id) so a fresh account on a shared browser still sees
  // it and returning users aren't nagged. Derived during render (no effect) so it reacts once `user`
  // hydrates; a bump forces the re-render after dismissal — avoids a setState-in-effect.
  const onboardingKey = user?.id ? `formlogic_onboarding_dismissed:${user.id}` : null;
  const [, bumpOnboarding] = useState(0);
  const welcomeDismissed = !onboardingKey || (() => {
    try { return localStorage.getItem(onboardingKey) === '1'; } catch { return false; }
  })();
  const dismissWelcome = useCallback(() => {
    if (onboardingKey) { try { localStorage.setItem(onboardingKey, '1'); } catch { /* ignore */ } }
    bumpOnboarding((n) => n + 1);
  }, [onboardingKey]);
  const onWelcomeBlank = () => { dismissWelcome(); handleCreateForm(); };
  const onWelcomeTemplate = () => { dismissWelcome(); setShowPackImport(true); };

  // Gentle post-signup security nudge: suggest two-factor auth to NEW accounts
  // (first 14 days) that haven't enabled it. Optional by design — dismissal
  // persists per user, and the banner disappears for good once MFA is on.
  const mfaNudgeKey = user?.id ? `formlogic_mfa_nudge_dismissed:${user.id}` : null;
  const [, bumpMfaNudge] = useState(0);
  const mfaNudgeDismissed = !mfaNudgeKey || (() => {
    try { return localStorage.getItem(mfaNudgeKey) === '1'; } catch { return false; }
  })();
  const accountAgeDays = user?.createdAt
    ? (now - parseServerDate(user.createdAt).getTime()) / 86400000
    : Infinity;
  const showMfaNudge = !!user && !user.isDemo && !user.mfaEnabled && !mfaNudgeDismissed && accountAgeDays < 14;
  const dismissMfaNudge = useCallback(() => {
    if (mfaNudgeKey) { try { localStorage.setItem(mfaNudgeKey, '1'); } catch { /* ignore */ } }
    bumpMfaNudge((n) => n + 1);
  }, [mfaNudgeKey]);
  const onWelcomeAI = async () => {
    dismissWelcome();
    const form = await createForm('Untitled Form');
    if (!form) return;
    setActiveForm(form.id);
    navigate(`/builder/${form.id}?ai=1`, { state: HOME_ORIGIN });
  };

  // Calculate stats from local responses
  const localStats = useMemo(() => {
    const totalResponses = forms.reduce(
      (sum, form) => sum + getResponsesByFormId(form.id).length,
      0
    );
    return { totalResponses };
    // eslint-disable-next-line react-hooks/exhaustive-deps -- getResponsesByFormId is a stable store method reading get().responses; 'responses' must stay so the memo recomputes when stored responses change
  }, [forms, responses, getResponsesByFormId]);

  // Per-form 14-day pulse (local storage mode) — bucketed client-side from raw timestamps.
  const localPulses = useMemo(() => {
    const map: Record<string, PulseDay[]> = {};
    for (const form of forms) {
      map[form.id] = buildPulseFromTimestamps(getResponsesByFormId(form.id).map((r) => r.submittedAt));
    }
    return map;
    // eslint-disable-next-line react-hooks/exhaustive-deps -- getResponsesByFormId is a stable store method reading get().responses; 'responses' must stay so the memo recomputes when stored responses change
  }, [forms, responses, getResponsesByFormId]);

  const pulseByForm = useMemo(
    () => storageMode === 'api' ? { ...apiPulses, ...browserStats.pulses } : localPulses,
    [apiPulses, browserStats.pulses, localPulses, storageMode],
  );

  // Browser-created demo forms keep their records in IndexedDB, even while the
  // shared demo workspace otherwise uses cloud/API mode. Read that small local
  // overlay separately so the workspace dashboard agrees with the published app.
  useEffect(() => deferEffect(() => {
    let cancelled = false;
    const browserForms = storageMode === 'api'
      ? forms.filter((form) => isDemoLocalId(form.id))
      : [];
    if (browserForms.length === 0) {
      setBrowserStats({
        totalResponses: 0,
        responseCounts: {},
        pulses: {},
        recent: [],
        lastActivity: {},
      });
      setBrowserStatsReady(true);
      return () => { cancelled = true; };
    }

    setBrowserStatsReady(false);
    void Promise.all(
      browserForms.map(async (form) => {
        const result = await api.getResponses(form.id, { limit: 1000 });
        return { form, responses: result.data?.responses ?? [] };
      }),
    ).then((results) => {
      if (cancelled) return;
      const responseCounts: Record<string, number> = {};
      const pulses: Record<string, PulseDay[]> = {};
      const lastActivity: Record<string, number> = {};
      const recent: BrowserResponseStats['recent'] = [];
      let totalResponses = 0;

      for (const { form, responses: formResponses } of results) {
        responseCounts[form.id] = formResponses.length;
        totalResponses += formResponses.length;
        pulses[form.id] = buildPulseFromTimestamps(formResponses.map((response) => response.submittedAt));
        for (const response of formResponses) {
          const submitted = parseServerDate(response.submittedAt).getTime();
          if (Number.isFinite(submitted) && submitted > (lastActivity[form.id] ?? 0)) {
            lastActivity[form.id] = submitted;
          }
          recent.push({
            id: response.id,
            formId: form.id,
            formTitle: form.title,
            submittedAt: response.submittedAt,
          });
        }
      }

      setBrowserStats({
        totalResponses,
        responseCounts,
        pulses,
        recent: latestByForm(recent),
        lastActivity,
      });
      setBrowserStatsReady(true);
    }).catch((error) => {
      if (cancelled) return;
      logger.warn('Failed to read browser-local dashboard responses:', error);
      setBrowserStatsReady(true);
    });

    return () => { cancelled = true; };
  }), [forms, storageMode]);

  // Which user's data is currently on screen (cache hydration or a landed fetch).
  // Lets the fetch effect refresh silently instead of dropping back to skeletons.
  const statsShownFor = useRef<string | null>(null);

  // Hydrate the last visit's aggregates instantly (stale-while-revalidate).
  useEffect(() => deferEffect(() => {
    if (storageMode !== 'api' || !user?.id) return;
    if (statsShownFor.current === user.id) return;
    const cached = loadUiCache<DashboardStatsCache>('dashboard-stats', user.id);
    if (!cached) return;
    statsShownFor.current = user.id;
    setStats({ totalResponses: cached.data.totalResponses });
    setResponseCounts(cached.data.responseCounts);
    setApiLastActivity(cached.data.lastActivity ?? {});
    setApiPulses(cached.data.pulses);
    setApiRecent(cached.data.recent);
    setStatsReady(true);
  }), [storageMode, user?.id]);

  // Fetch stats from API when in API mode
  useEffect(() => {
    let cancelled = false;
    const controller = new AbortController();
    void (async () => {
      await Promise.resolve();
      if (cancelled) return;
      // Only drop to the loading state when nothing is on screen yet — a cache
      // hydration (or an earlier fetch) keeps rendering while we revalidate.
      if (storageMode === 'api' && statsShownFor.current !== user?.id) setStatsReady(false);
      // The list brings its own counts, which say whether the figures kept are still right. Asking
      // before it is in would ask for every form twice.
      if (storageMode === 'api' && formsRefreshing) return;
      if (storageMode === 'api' && user && forms.length > 0) {
        // Fresh-enough cache + data already shown → skip the refresh.
        const cached = loadUiCache<DashboardStatsCache>('dashboard-stats', user.id);
        const serverForms = forms.filter((form) => !isDemoLocalId(form.id));
        const cacheMatchesForms = cached && serverForms.length === Object.keys(cached.data.responseCounts).length &&
          serverForms.every((form) => {
            const known = cached.data.responseCounts[form.id];
            return known !== undefined && (form.responseCount ?? known) === known;
          });
        if (statsReloadToken === 0 && cached && cacheMatchesForms && cached.ageMs < STATS_FRESH_MS && statsShownFor.current === user.id) {
          setStatsReady(true);
          setStatsFetching(false);
          return;
        }
        setStatsFetching(true);
        try {
          let totalResponses = 0;
          // getTimezoneOffset() returns minutes BEHIND UTC (JS convention); the API wants
          // minutes AHEAD — negate it (see api.getFormAnalytics doc) so responsesByDate (and
          // therefore the pulse strip) buckets by the viewer's local calendar day.
          const tzOffsetMinutes = -new Date().getTimezoneOffset();
          const analyticsResults = await readDashboardActivity(serverForms.map(form => form.id), tzOffsetMinutes, controller.signal);
          if (cancelled) return;
          let analyticsFailures = 0;
          for (const [index, result] of analyticsResults.entries()) {
            if (result) {
              totalResponses += result.totalResponses;
            } else {
              analyticsFailures += 1;
              totalResponses += cached?.data.responseCounts[serverForms[index].id] ?? 0;
            }
          }
          // A partial read is not a complete total. Keep known figures and flag it.
          setStatsFailed(analyticsFailures > 0);

          setStats({ totalResponses });

          // Per-form counts + 14-day pulse for the ledger rows (reuse the analytics we just fetched).
          const counts: Record<string, number> = {};
          const pulses: Record<string, PulseDay[]> = {};
          // Last submission time per form, derived from the analytics we already have,
          // so Recent Activity ranks by submission recency. Submissions no longer bump
          // forms.updatedAt, so updatedAt alone would miss the newest activity.
          const lastActivity: Record<string, number> = {};
          analyticsResults.forEach((result, i) => {
            const formId = serverForms[i].id;
            if (!result && cached) {
              if (cached.data.responseCounts[formId] !== undefined) counts[formId] = cached.data.responseCounts[formId];
              if (cached.data.pulses[formId]) pulses[formId] = cached.data.pulses[formId];
              if (cached.data.lastActivity?.[formId]) lastActivity[formId] = cached.data.lastActivity[formId];
            }
            if (result) {
              counts[formId] = result.totalResponses;
              pulses[formId] = buildPulseFromSparse(result.responsesByDate);
              // Prefer the exact last-submission timestamp: responsesByDate is DAY-granular
              // (a 22:28 call ranked as midnight and lost to any same-day form EDIT, which
              // carries full precision). Fall back to the by-date max on older payloads.
              const lastAt = result.lastResponseAt;
              if (lastAt) {
                const t = parseServerDate(lastAt).getTime();
                if (Number.isFinite(t)) lastActivity[serverForms[i].id] = t;
              } else {
                const dated = (result.responsesByDate || []).filter((d) => d.count > 0);
                if (dated.length) {
                  lastActivity[serverForms[i].id] = Math.max(...dated.map((d) => parseServerDate(d.date).getTime()));
                }
              }
            }
          });
          if (cancelled) return;
          setResponseCounts(counts);
          setApiLastActivity(lastActivity);
          setApiPulses(pulses);

          // Only the latest submission for each of the five most recently active forms.
          const formsWithResponses = serverForms
            .filter((f) => (counts[f.id] ?? 0) > 0)
            .sort((a, b) => {
              // Rank by most-recent submission; fall back to updatedAt when a form has
              // no dated activity in the analytics window.
              const la = lastActivity[a.id] ?? parseServerDate(a.updatedAt).getTime();
              const lb = lastActivity[b.id] ?? parseServerDate(b.updatedAt).getTime();
              return lb - la;
            })
            .slice(0, 5);
          const activityOfForm = new Map(serverForms.map((form, i) => [form.id, analyticsResults[i]]));
          const recentResults = await Promise.all(
            formsWithResponses.map(async (f): Promise<RecentSubmission[] | null> => {
              const row = (id: string, submittedAt: string) => ({ id, formId: f.id, formTitle: f.title, submittedAt });
              // The activity names the newest response. A server from before it did, and a form kept
              // in an app's own table, are asked for that form's list.
              const known = activityOfForm.get(f.id);
              if (known?.lastResponseId && known.lastResponseAt) return [row(known.lastResponseId, known.lastResponseAt)];
              const res = await api.getResponses(f.id, { limit: 1 }).catch(() => null);
              return res?.data?.responses?.map((resp) => row(resp.id, resp.submittedAt)) ?? null;
            })
          );
          if (cancelled) return;
          const merged = recentResults.flatMap((rows, index) =>
            rows ?? (cached?.data.recent ?? []).filter((row) => row.formId === formsWithResponses[index].id)
          );
          if (recentResults.some((rows) => !rows)) setStatsFailed(true);
          const recent = latestByForm(merged);
          setApiRecent(recent);
          setStatsReady(true);
          if (analyticsFailures === 0 && recentResults.every((rows) => rows)) {
            statsShownFor.current = user.id;
            saveUiCache<DashboardStatsCache>('dashboard-stats', user.id, {
              totalResponses,
              responseCounts: counts,
              pulses,
              recent,
              lastActivity,
            });
          }
        } catch (error) {
          if (cancelled) return;
          logger.error('Failed to fetch dashboard stats:', error);
          setStatsFailed(true);
          if (statsShownFor.current !== user?.id) {
            setStatsFailed(true);
            setStats(localStats);
          }
          setStatsReady(true);
        } finally {
          if (!cancelled) setStatsFetching(false);
        }
      } else if (storageMode !== 'api') {
        setStats(localStats);
        setStatsReady(true);
      } else {
        // Cloud mode with a genuinely empty account (the forms list finished
        // loading and none exist). While forms are still loading this branch
        // must NOT run: marking stats "ready" with zero counts here made a hard
        // refresh flash "No responses yet" the moment the forms list landed,
        // before activity requests had produced the real totals.
        setStats({ totalResponses: 0 });
        setStatsReady(true);
      }
    })();
    return () => { cancelled = true; controller.abort(); };
  }, [forms, storageMode, user, localStats, formsRefreshing, statsReloadToken]);

  const totalResponses = stats.totalResponses + (storageMode === 'api' ? browserStats.totalResponses : 0);
  const displayedResponseCounts = useMemo(
    () => storageMode === 'api' ? { ...responseCounts, ...browserStats.responseCounts } : responseCounts,
    [browserStats.responseCounts, responseCounts, storageMode],
  );

  // Load which app each form belongs to (cloud mode) so Recent Forms can tag it (badge only).
  // Apply the cached map while the bulk membership lookup runs.
  useEffect(() => deferEffect(() => {
    let cancelled = false;
    if (storageMode !== 'api') { setAppOfForm({}); return; }
    const toMap = (groups: AppGroup[]) => {
      const map: Record<string, string> = {};
      for (const g of groups) for (const fid of g.formIds) map[fid] = g.name;
      return map;
    };
    const cached = loadAppGroupsCache(user?.id);
    if (cached) setAppOfForm(toMap(cached));
    fetchAppGroups(user?.id)
      .then((groups) => { if (!cancelled) setAppOfForm(toMap(groups)); })
      .catch(() => { /* badge-only data — keep whatever is shown */ });
    return () => { cancelled = true; };
  }), [storageMode, user?.id]);

  // Preview a form in a NEW TAB and IN CONTEXT: fresh app-context lookup on click (shared
  // mechanism) — one published app opens the app runtime at that form, several ask which,
  // otherwise (or on fetch failure) the standalone fillable form (?form=1 shows the form even
  // with a custom screen).
  const { openPreview: previewForm, previewChooser } = useFormPreview();

  // Local mode: most recent submission per form, straight from the stored responses.
  const localLastActivity = useMemo(() => {
    if (storageMode === 'api') return {} as Record<string, number>;
    const map: Record<string, number> = {};
    for (const form of forms) {
      for (const r of getResponsesByFormId(form.id)) {
        const t = parseServerDate(r.submittedAt).getTime();
        if (Number.isFinite(t) && t > (map[form.id] ?? 0)) map[form.id] = t;
      }
    }
    return map;
    // eslint-disable-next-line react-hooks/exhaustive-deps -- getResponsesByFormId is a stable store method reading get().responses; 'responses' must stay so the memo recomputes when stored responses change
  }, [forms, responses, getResponsesByFormId, storageMode]);
  const activityOf = useMemo(
    () => storageMode === 'api' ? { ...apiLastActivity, ...browserStats.lastActivity } : localLastActivity,
    [apiLastActivity, browserStats.lastActivity, localLastActivity, storageMode],
  );

  // Last response puts active forms first. Order untouched forms by edit time.
  const sortedForms = useMemo(() => {
    const editedMs = (f: Form) => parseServerDate(f.updatedAt).getTime();
    const byActivity = (a: Form, b: Form) => (activityOf[b.id] ?? 0) - (activityOf[a.id] ?? 0) || editedMs(b) - editedMs(a);
    const countOf = (f: Form) =>
      storageMode === 'api' ? (displayedResponseCounts[f.id] ?? f.responseCount ?? 0) : getResponsesByFormId(f.id).length;
    return [...forms].sort((a, b) => {
      switch (formsSort) {
        case 'edited':
          return editedMs(b) - editedMs(a);
        case 'created':
          return parseServerDate(b.createdAt).getTime() - parseServerDate(a.createdAt).getTime();
        case 'responses':
          return countOf(b) - countOf(a) || byActivity(a, b);
        case 'activity':
        default:
          return byActivity(a, b);
      }
    });
  }, [forms, formsSort, activityOf, displayedResponseCounts, storageMode, getResponsesByFormId]);
  const recentForms = sortedForms.slice(0, formsShown);

  // Get recent responses across all forms (local store — cloud mode uses apiRecent)
  const localRecentResponses = useMemo(() => {
    if (storageMode === 'api') return [];
    const allResponses = forms.flatMap(form => {
      const formResponses = getResponsesByFormId(form.id);
      return formResponses.map(r => ({
        id: r.id,
        submittedAt: r.submittedAt,
        formId: form.id,
        formTitle: form.title,
      }));
    });
    return latestByForm(allResponses);
    // eslint-disable-next-line react-hooks/exhaustive-deps -- getResponsesByFormId is a stable store method reading get().responses; 'responses' must stay so the memo recomputes when stored responses change
  }, [forms, responses, getResponsesByFormId, storageMode]);
  const recentResponses = useMemo(
    () => storageMode === 'api'
      ? latestByForm([...apiRecent, ...browserStats.recent])
      : localRecentResponses,
    [apiRecent, browserStats.recent, localRecentResponses, storageMode],
  );
  const statsLoading = storageMode === 'api' && (!statsReady || !browserStatsReady);

  // Show getting started only for genuinely-new users — not during the initial
  // cloud-data load (which would briefly flash the onboarding hero + zeroed stats),
  // and NOT when the forms read failed: in cloud mode a failed read also leaves
  // forms: [], so without this an owner whose data failed to load was shown the
  // brand-new-account hero and told to create their first form.
  const formsFailed = useFormStore((s) => !!s.error) && storageMode === 'api';
  // …and not for an owner who hosts apps: with no forms they are no newcomer, and a failed or
  // unanswered read of the apps is not "no apps" either.
  const noForms = forms.length === 0 && !formsLoading && !formsFailed;
  const showGettingStarted = noForms && appsKnown && !hasApps && !appsFailed;
  const showWelcome = showGettingStarted && !welcomeDismissed;
  // An owner of apps with no forms: the forms part of the page is one line, not two empty boxes.
  const appsOnly = hasApps && noForms;
  const showFormPanels = !noForms && !(formsFailed && forms.length === 0);
  const activePanel = !showFormPanels ? 'apps' : !panel || (panel === 'apps' && !hasApps)
    ? (hasApps ? 'apps' : 'forms')
    : panel;

  const num = (n: number | string) => (
    <span className="font-medium tabular-nums text-gray-800 dark:text-slate-200">{n}</span>
  );

  // Report how many apps are live and what they hold.
  // The figures come from the list and its summary; nothing is asked of any app.
  let appsLine: React.ReactNode = null;
  if (hasApps) {
    const count = apps.length;
    const live = apps.filter((app) => app.status === 'published').length;
    const held = apps.map((app) => appSummaries[app.id]).filter((summary) => typeof summary?.tables === 'number');
    const tables = held.reduce((sum, summary) => sum + (summary.tables ?? 0), 0);
    const bytes = held.reduce((sum, summary) => sum + (summary.bytes ?? 0), 0);
    appsLine = (
      <>
        {live === count
          ? (count === 1 ? <>Your app is live</> : <>All {num(count)} apps are live</>)
          : live === 0
            ? <>{num(count)} app{count === 1 ? '' : 's'}, not live yet</>
            : <>{num(live)} of {num(count)} apps {live === 1 ? 'is' : 'are'} live</>}.
        {tables > 0 && <span> {num(tables.toLocaleString())} table{tables === 1 ? '' : 's'} across your apps{bytes > 0 && <> ({formatBytes(bytes)})</>}.</span>}
      </>
    );
  }

  return (
    <div className="min-h-screen">
      {/* "Home", as the navigation calls it: the page a person is on has one name. */}
      <Header title="Home" />

      {/* @container/dash: Home sits inside AppShell's sidebar inset (64/256px) and can
          lose another 384px to a docked chat, so viewport breakpoints fired the 3-column
          layout exactly when the content box was 704px — 219px tracks, with app names and
          "12 forms · published" both truncated to nothing. Size against the real box. */}
      <PageBody className="@container/dash flex-1">
        {user?.isDemo && <Suspense fallback={null}><DemoNavigation installed /></Suspense>}
        {!user?.isDemo && storageMode === 'api' && <SuiteLink dashboard />}

        {(formsFailed || statsFailed) && (
          <div
            role="status"
            className="mb-6 flex flex-col gap-3 rounded-xl border border-amber-200 bg-amber-50/80 p-4 dark:border-amber-500/30 dark:bg-amber-500/10 @2xl/dash:flex-row @2xl/dash:items-center"
          >
            <AlertTriangle className="h-5 w-5 flex-none text-amber-600 dark:text-amber-400" />
            <div className="min-w-0 flex-1">
              <p className="text-sm font-medium text-gray-900 dark:text-white">
                {formsFailed ? "We couldn't load your forms" : "Some response figures couldn't be refreshed"}
              </p>
              <p className="mt-0.5 text-xs text-gray-600 dark:text-slate-300">
                {formsFailed ? 'Try again to reconnect to your workspace.' : 'Figures may be incomplete or out of date. Refresh to get the latest activity.'}
              </p>
            </div>
            <Button
              size="sm"
              variant="outline"
              className="flex-none"
              onClick={() => {
                if (formsFailed) void useFormStore.getState().refreshForms();
                setStatsReloadToken((n) => n + 1);
              }}
            >
              Try again
            </Button>
          </div>
        )}

        {appsFailed && !hasApps && (
          <div role="status" className="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-slate-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-slate-200">
            We couldn’t load your apps.
            <Button size="sm" variant="outline" onClick={() => void fetchApps()}>Retry apps</Button>
          </div>
        )}

        {!showGettingStarted && (
          <div className="mb-5 flex flex-col gap-2 @3xl/dash:flex-row @3xl/dash:items-center @3xl/dash:justify-between @3xl/dash:gap-4">
            {forms.length > 0 && (
              <QuickFind
                forms={forms}
                countOf={(f) => (storageMode === 'api' ? (displayedResponseCounts[f.id] ?? f.responseCount ?? 0) : getResponsesByFormId(f.id).length)}
                appOfForm={appOfForm}
              />
            )}
            <div className="flex flex-wrap items-center gap-1.5 @3xl/dash:ml-auto @3xl/dash:gap-2">
              <Button ref={shortcutsButton} variant="ghost" className="min-h-10 gap-1 px-2" aria-expanded={showShortcuts}
                aria-haspopup="dialog" onClick={() => setShowShortcuts(value => !value)}>
                <span className="hidden @md/dash:inline">Shortcuts</span><span className="@md/dash:hidden">More</span>
                <ChevronDown className="size-4" aria-hidden="true" />
              </Button>
              <Popover isOpen={showShortcuts} onClose={() => setShowShortcuts(false)} anchorRef={shortcutsButton}
                placement="bottom-start" ariaLabel="Home shortcuts" className="w-60 p-1.5">
                {([
                  [Package, 'Start from a template', () => setShowPackImport(true)],
                  [Workflow, 'Automations', () => navigate('/flows')],
                  [KeyRound, 'API keys', () => navigate('/settings#api-keys')],
                ] as const).map(([Icon, label, run]) => (
                  <button key={label} type="button" onClick={() => { setShowShortcuts(false); run(); }}
                    className="flex min-h-11 w-full cursor-pointer items-center gap-3 rounded-xl px-3 text-sm font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-200 dark:hover:bg-slate-800">
                    <Icon className="size-4 text-slate-500 dark:text-slate-400" aria-hidden="true" />{label}
                  </button>
                ))}
              </Popover>
              <Button variant={appsOnly ? 'primary' : 'secondary'} className="ml-auto min-h-10 gap-1.5 px-1.5 @xs/dash:px-2.5 @md/dash:px-4" onClick={() => navigate('/apps/new')} aria-label="Create an app" leftIcon={<Plus className="size-4" />}>
                <span className="hidden @md/dash:inline">Create an app</span><span className="@md/dash:hidden">App</span>
              </Button>
              {!appsOnly && (
                <Button className="min-h-10 gap-1.5 px-1.5 @xs/dash:px-2.5 @md/dash:px-4" onClick={handleCreateForm} aria-label="Create a form" leftIcon={<Plus className="size-4" />}>
                  <span className="hidden @md/dash:inline">Create a form</span><span className="@md/dash:hidden">Form</span>
                </Button>
              )}
            </div>
          </div>
        )}

        {/* A new account, with neither a form nor an app: the three ways to begin, side by side.
            FormLogic hosts apps as well as forms, so the first choice is not a form alone. */}
        {showGettingStarted && (
          <section aria-labelledby="home-start" className="mb-6">
            <h2 id="home-start" className="mb-4 text-2xl font-semibold tracking-tight text-gray-900 dark:text-white">Start here</h2>
            <div className="grid gap-4 @3xl/dash:grid-cols-3">
              {([
                [FileText, 'Create your first form', 'Choose the questions, share a link and collect responses.', handleCreateForm, 'bg-primary-50 text-primary-700 dark:bg-primary-500/10 dark:text-primary-300'],
                [Boxes, 'Create an app', 'Connect forms to a database or upload an existing app.', () => navigate('/apps/new'), 'bg-teal-50 text-teal-700 dark:bg-teal-500/10 dark:text-teal-300'],
                [Package, 'Start from a template', 'Adapt a working project for bookings, support tickets or jobs.', () => setShowPackImport(true), 'bg-violet-50 text-violet-700 dark:bg-violet-500/10 dark:text-violet-300'],
              ] as const).map(([Icon, title, text, onClick, color]) => (
                <button
                  key={title}
                  type="button"
                  onClick={onClick}
                  className="group flex min-h-11 cursor-pointer items-start gap-3 rounded-xl border border-slate-200 bg-white p-4 text-left shadow-xs motion-safe:transition-colors hover:border-primary-400 focus-visible:outline-2 focus-visible:outline-primary-500 dark:border-slate-700 dark:bg-slate-900 dark:hover:border-primary-400 @3xl/dash:flex-col @3xl/dash:gap-5 @3xl/dash:p-5"
                >
                  <span className={cn('grid size-10 flex-none place-items-center rounded-lg', color)}>
                    <Icon className="size-5" aria-hidden="true" />
                  </span>
                  <span className="w-full min-w-0">
                    <span className="flex items-center justify-between gap-1 font-semibold text-gray-900 dark:text-white">{title}<ArrowRight className="size-4 flex-none text-slate-500 motion-safe:transition-transform group-hover:translate-x-0.5 dark:text-slate-400" aria-hidden="true" /></span>
                    <span className="mt-1 block text-sm leading-6 text-slate-600 dark:text-slate-400">{text}</span>
                  </span>
                </button>
              ))}
            </div>
          </section>
        )}

        {/* An owner who hosts apps and has no forms: forms are one line here, not two empty boxes
            under their apps. The line's buttons are the ones a first form starts from. */}
        {appsOnly && (
          <div className="flex flex-col gap-2 rounded-2xl border border-dashed border-gray-300 px-4 py-3 text-sm text-gray-600 dark:border-slate-700 dark:text-slate-400 @2xl/dash:flex-row @2xl/dash:items-center @2xl/dash:justify-between">
            <p className="min-w-0"><span className="font-medium text-gray-900 dark:text-white">No forms yet.</span> Create one to collect responses here.</p>
            <Button variant="outline" size="sm" className="flex-none" onClick={handleCreateForm} leftIcon={<Plus className="h-4 w-4" />}>Create form</Button>
          </div>
        )}

        {showFormPanels && (
          <div role="group" aria-label="Home sections" className="mb-4 flex gap-1 rounded-xl bg-slate-100 p-1 dark:bg-slate-900 @min-[900px]/dash:hidden">
            {([
              ['apps', 'Apps', Boxes],
              ['forms', 'Forms', FileText],
              ['activity', 'Activity', BarChart3],
            ] as const).map(([id, label, Icon]) => (id !== 'apps' || hasApps) && (
              <button
                type="button"
                key={id}
                onClick={() => setPanel(id)}
                aria-pressed={activePanel === id}
                className="flex min-h-11 flex-1 cursor-pointer items-center justify-center gap-1.5 rounded-lg text-sm font-medium text-slate-600 hover:text-slate-950 aria-pressed:bg-white aria-pressed:text-primary-700 aria-pressed:shadow-sm dark:text-slate-400 dark:hover:text-white dark:aria-pressed:bg-slate-700 dark:aria-pressed:text-white"
              >
                <Icon className="hidden size-4 @xs/dash:block" aria-hidden="true" />
                {label}
              </button>
            ))}
          </div>
        )}

        <div className={cn('grid items-start gap-6', showFormPanels && '@min-[900px]/dash:grid-cols-[minmax(0,1fr)_minmax(19rem,30%)]')}>
          <div className={cn('min-w-0', activePanel === 'activity' && 'hidden @min-[900px]/dash:block')}>
            {/* Starred apps lead the shortcuts, then the most recently changed apps. */}
            {recentApps.length > 0 && (
              <section aria-labelledby="home-apps" className={cn('mb-6', activePanel !== 'apps' && 'hidden @min-[900px]/dash:block')}>
                <div className="mb-2 min-h-9 grid grid-cols-[1fr_auto] items-center gap-x-3 gap-y-1 @3xl/dash:flex">
                  <h2 id="home-apps" className="text-lg font-semibold tracking-tight text-gray-900 dark:text-white">Your apps</h2>
                  <p aria-live="polite" className="col-span-2 row-start-2 mr-auto text-xs leading-5 text-slate-600 dark:text-slate-400 @3xl/dash:border-l @3xl/dash:border-slate-200 @3xl/dash:pl-3 dark:@3xl/dash:border-slate-700">
                    {appsLine}
                  </p>
                  <Button
                    variant="ghost"
                    size="sm"
                    onClick={() => navigate('/apps')}
                    className="text-primary-600 dark:text-primary-400 hover:text-primary-700 dark:hover:text-primary-300"
                  >
                    View all apps
                    <ArrowRight className="h-4 w-4 ml-1" />
                  </Button>
                </div>
                <AppsTable
                  apps={recentApps}
                  summaries={appSummaries}
                  packNames={NO_PACK_NAMES}
                  userId={user?.id}
                  layout="shortcuts"
                  stars={stars}
                  footer={null}
                />
              </section>
            )}
            {showFormPanels && (
              <section aria-label="My forms" className={cn(activePanel !== 'forms' && 'hidden @min-[900px]/dash:block')}>
                <div className="mb-2 flex flex-col gap-2 @3xl/dash:flex-row @3xl/dash:items-center @3xl/dash:justify-between">
                  <div className="min-w-0">
                    <div className="flex items-center gap-2">
                      <h2 className="text-lg font-semibold tracking-tight text-gray-900 dark:text-white">My forms</h2>
                      {forms.length > 0 && (
                        <span className="rounded-full bg-gray-100 px-2 py-0.5 text-xs font-semibold tabular-nums text-slate-600 dark:bg-white/[0.06] dark:text-slate-400">
                          {forms.length} total
                        </span>
                      )}
                    </div>
                  </div>
                  {forms.length > 0 && (
                    <div className="grid w-full grid-cols-[minmax(0,1fr)_auto] items-center gap-2 @3xl/dash:flex @3xl/dash:w-auto">
                      <select
                        value={formsSort}
                        onChange={(e) => changeFormsSort(e.target.value as DashFormsSort)}
                        aria-label="Sort my forms by"
                        className="h-11 w-full min-w-0 cursor-pointer rounded-lg border border-gray-200 bg-white px-3 text-xs font-medium text-gray-600 shadow-sm shadow-gray-900/[0.02] transition-colors hover:border-gray-300 focus:outline-none focus:ring-2 focus:ring-primary-500/30 dark:border-slate-700 dark:bg-slate-900/60 dark:text-slate-300 dark:hover:border-slate-600 sm:h-9 sm:w-auto"
                      >
                        <option value="activity">Last response</option>
                        <option value="edited">Last edited</option>
                        <option value="created">Created</option>
                        <option value="responses">Most responses</option>
                      </select>
                      <Button
                        variant="ghost"
                        size="sm"
                        onClick={() => navigate('/forms')}
                        className="text-primary-600 dark:text-primary-400 hover:text-primary-700 dark:hover:text-primary-300"
                      >
                        View all <span className="hidden sm:inline">forms</span>
                        <ArrowRight className="h-4 w-4 ml-1" />
                      </Button>
                    </div>
                  )}
                </div>

                {formsLoading && recentForms.length === 0 ? (
                  <div className="space-y-3" role="status" aria-busy="true" aria-label="Loading recent forms">
                    {Array.from({ length: 4 }).map((_, i) => <ListRowSkeleton key={i} />)}
                  </div>
                ) : recentForms.length === 0 ? (
                  <Card>
                    <CardContent className="p-0">
                      <EmptyState
                        icon={FileText}
                        title="No forms yet"
                        description="Create your first form to start collecting responses and insights."
                        action={
                          <Button onClick={handleCreateForm} leftIcon={<Plus className="h-4 w-4" />}>
                            Create form
                          </Button>
                        }
                      />
                    </CardContent>
                  </Card>
                ) : (
                  <div className="space-y-3">
                    {recentForms.map((form) => {
                      const formResponses = getResponsesByFormId(form.id);
                      const fieldCount = form.fieldCount ?? form.fields?.length ?? 0;
                      const fetchedCount = displayedResponseCounts[form.id];
                      const statsPending = statsLoading || (storageMode === 'api' && ((!statsReady && !statsFailed) || (statsFetching && fetchedCount === undefined)));
                      const n = storageMode === 'api' ? (fetchedCount ?? form.responseCount) : formResponses.length;
                      const pulsePending = statsPending || (storageMode === 'api' && statsFetching && !pulseByForm[form.id]);
                      const pulseUnavailable = storageMode === 'api' && !pulseByForm[form.id] && !pulsePending;
                      const days = pulseByForm[form.id] ?? buildPulseFromTimestamps([]);
                      const periodResponses = days.reduce((sum, day) => sum + day.count, 0);
                      return (
                        <Card
                          key={form.id}
                          // The whole card stays clickable for the mouse, but it is NOT a
                          // control: a role="button" wrapper around the card's own buttons
                          // (menu, actions) is a nested-interactive violation, and a screen
                          // reader announced one giant button whose inner controls were
                          // unreachable. The title link below is the accessible action.
                          onClick={() => navigate(`/builder/${form.id}`, { state: HOME_ORIGIN })}
                          className="@container/formcard group cursor-pointer overflow-hidden border-slate-200 dark:border-slate-700 dark:bg-slate-900/60 motion-safe:transition-all duration-300 hover:border-primary-300/80 hover:shadow-md hover:shadow-gray-900/[0.05] focus-within:ring-2 focus-within:ring-primary-500 focus-within:ring-offset-2 dark:hover:border-primary-500/30 dark:hover:shadow-black/20 dark:focus-within:ring-offset-slate-950"
                        >
                          <CardContent className="p-0 sm:p-0">
                            {/* With room, the form's name and facts stand beside its fortnight, not
                                over it: a card is about as tall as the chart, and twice as many forms
                                fit a screen. Narrow, the chart goes under them. */}
                            <div className="grid min-w-0 gap-3 p-4 @lg/formcard:grid-cols-[minmax(0,1fr)_minmax(10rem,28%)] @lg/formcard:items-center">
                              <div className="min-w-0">
                              <div className="flex items-start gap-3">
                                <span className="flex h-10 w-10 flex-none items-center justify-center rounded-xl bg-primary-50 text-primary-600 ring-1 ring-inset ring-primary-100/80 transition-colors group-hover:bg-primary-100 dark:bg-primary-500/10 dark:text-primary-400 dark:ring-primary-500/15 dark:group-hover:bg-primary-500/15">
                                  <FileText className="h-4.5 w-4.5" aria-hidden="true" />
                                </span>

                                <div className="min-w-0 flex-1">
                                  <div className="flex min-w-0 flex-wrap items-center gap-2">
                                    <h3 className="min-w-0 max-w-full break-words font-semibold text-gray-900 motion-safe:transition-colors group-hover:text-primary-600 dark:text-white dark:group-hover:text-primary-400" title={form.title || 'Untitled Form'}>
                                      <Link
                                        to={`/builder/${form.id}`}
                                        state={HOME_ORIGIN}
                                        aria-label={`Open ${form.title || 'Untitled Form'} in the builder`}
                                        onClick={(e) => e.stopPropagation()}
                                        className="focus-visible:outline-none"
                                      >
                                        {form.title || 'Untitled Form'}
                                      </Link>
                                    </h3>
                                    <Badge
                                      variant={form.status === 'published' ? 'success' : 'default'}
                                      size="sm"
                                      className="capitalize"
                                    >
                                      {form.status}
                                    </Badge>
                                    {form.isPrivate && <PrivateLockBadge />}
                                  </div>
                                  {appOfForm[form.id] && (
                                    <Badge variant="info" size="sm" className="mt-1.5 inline-flex max-w-full items-center gap-1" title={`In the ${appOfForm[form.id]} app`}>
                                      <Boxes className="h-3 w-3 flex-shrink-0" />
                                      <span className="truncate">{appOfForm[form.id]}</span>
                                    </Badge>
                                  )}
                                </div>

                                {/* The card itself is the Edit action. Keep only useful secondary
                                    shortcuts at wide widths; compact/tablet layouts get the full
                                    action set from the overflow menu instead of a cramped icon rail. */}
                                <div className="flex flex-shrink-0 items-center gap-0.5" onClick={(e) => e.stopPropagation()}>
                                  <Button
                                    variant="ghost"
                                    size="sm"
                                    onClick={() => previewForm(form.id)}
                                    title="Preview form"
                                    aria-label="Preview form"
                                    className="hidden px-2 text-slate-500 hover:text-gray-700 dark:text-slate-400 dark:hover:text-white @2xl/formcard:flex"
                                  >
                                    <Eye className="h-4 w-4" />
                                  </Button>
                                  <Button
                                    variant="ghost"
                                    size="sm"
                                    onClick={() => navigate(`/analytics/${form.id}`)}
                                    title="View analytics"
                                    aria-label="View analytics"
                                    className="hidden px-2 text-slate-500 hover:text-gray-700 dark:text-slate-400 dark:hover:text-white @2xl/formcard:flex"
                                  >
                                    <BarChart3 className="h-4 w-4" />
                                  </Button>
                                  <Button
                                    variant="ghost"
                                    size="sm"
                                    onClick={() => navigate(`/responses/${form.id}`)}
                                    title="View data"
                                    aria-label="View data"
                                    className="hidden px-2 text-slate-500 hover:text-gray-700 dark:text-slate-400 dark:hover:text-white @2xl/formcard:flex"
                                  >
                                    <Table className="h-4 w-4" />
                                  </Button>
                                  <FormActionsDropdown
                                    formId={form.id}
                                    formTitle={form.title}
                                    onDelete={() => setDeleteTarget({ id: form.id, title: form.title })}
                                    onEdit={() => navigate(`/builder/${form.id}`, { state: HOME_ORIGIN })}
                                    onPreview={() => previewForm(form.id)}
                                    onAnalytics={() => navigate(`/analytics/${form.id}`)}
                                    onViewData={() => navigate(`/responses/${form.id}`)}
                                    onShare={() => setEmbedModalForm({ id: form.id, title: form.title, status: form.status })}
                                  />
                                </div>
                              </div>

                                {/* Under the name, in line with it (past the 40px icon and its gap). */}
                                <div className="mt-2.5 flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1.5 text-xs text-gray-500 dark:text-slate-400 sm:pl-[52px]">
                                  <span className="flex items-center gap-1.5 tabular-nums">
                                    <Clock className="h-3.5 w-3.5 flex-none" />
                                    <span className="tabular-nums">
                                      {formsSort === 'created'
                                        ? `created ${formatRelativeTime(form.createdAt)}`
                                        : formsSort === 'edited'
                                          ? `edited ${formatRelativeTime(form.updatedAt)}`
                                          : activityOf[form.id]
                                            ? `active ${formatRelativeTime(new Date(activityOf[form.id]))}`
                                            : `edited ${formatRelativeTime(form.updatedAt)}`}
                                    </span>
                                  </span>
                                  <span className="flex items-center gap-1.5 tabular-nums">
                                    <FileText className="h-3.5 w-3.5 flex-none" />
                                    {fieldCount} field{fieldCount === 1 ? '' : 's'}
                                  </span>
                                  {statsPending ? (
                                    <Skeleton className="h-3 w-20" />
                                  ) : (
                                    <Link to={`/responses/${form.id}`} onClick={e => e.stopPropagation()}
                                      className="inline-flex min-h-7 items-center gap-1.5 rounded-md px-1 font-medium text-primary-700 tabular-nums hover:bg-primary-50 hover:underline focus-visible:outline-2 focus-visible:outline-primary-500 dark:text-primary-300 dark:hover:bg-primary-400/10">
                                      <Inbox className="size-3.5 flex-none" aria-hidden="true" />
                                      {n === undefined ? 'View responses' : `${n.toLocaleString()} total response${n === 1 ? '' : 's'}`}
                                    </Link>
                                  )}
                                </div>
                              </div>

                                <div className="min-w-0 border-t border-slate-100 pt-3 dark:border-slate-800 @lg/formcard:border-t-0 @lg/formcard:border-l @lg/formcard:pt-0 @lg/formcard:pl-4">
                                  <div className="mb-1.5 flex items-center justify-between gap-2">
                                    <span className="text-xs font-medium text-slate-600 dark:text-slate-400">
                                      Last 14 days
                                    </span>
                                    {pulsePending ? (
                                      <Skeleton className="h-3 w-10" />
                                    ) : (
                                      <span className="flex-none text-xs font-semibold tabular-nums text-gray-600 dark:text-slate-400">
                                        {pulseUnavailable ? 'Unavailable' : `${periodResponses} new`}
                                      </span>
                                    )}
                                  </div>
                                  {pulseUnavailable ? <p className="py-3 text-xs text-gray-500 dark:text-slate-400">Activity couldn’t be loaded.</p> : <PulseStrip days={days} loading={pulsePending} />}
                                </div>
                            </div>
                          </CardContent>
                        </Card>
                      );
                    })}
                    <ShowMore
                      shown={recentForms.length}
                      total={forms.length}
                      onShowMore={() => setFormsShown((n) => n + DASH_FORMS_PAGE)}
                      noun="forms"
                      className="mt-1"
                    />
                  </div>
                )}
              </section>
            )}
          </div>

          {showFormPanels && (
            <section aria-label="Recent activity" className={cn('min-w-0', activePanel !== 'activity' && 'hidden @min-[900px]/dash:block')}>
              <div className="mb-2 flex min-h-9 items-center">
                <h2 className="text-lg font-semibold tracking-tight text-gray-900 dark:text-white">Recent activity</h2>
              </div>

              <Card className="overflow-hidden border-slate-200 dark:border-slate-700 dark:bg-slate-900/60">
                <CardContent className="p-0 sm:p-0">
                  {!formsLoading && !formsFailed && !statsLoading && !statsFailed && totalResponses > 0 && (
                    <ActivitySummary forms={forms} pulses={pulseByForm} totalResponses={totalResponses} />
                  )}
                  {formsLoading || statsLoading ? (
                    <div className="space-y-3 p-4" role="status" aria-busy="true" aria-label="Loading recent activity">
                      {Array.from({ length: 4 }).map((_, i) => <ListRowSkeleton key={i} />)}
                    </div>
                  ) : recentResponses.length === 0 && (statsFailed || formsFailed || totalResponses > 0) ? (
                    <p className="p-4 text-sm text-slate-600 dark:text-slate-400">Recent submissions are unavailable.</p>
                  ) : recentResponses.length === 0 ? (
                    <EmptyState
                      icon={Inbox}
                      title="No responses yet"
                      description="Share a published form to start collecting responses."
                      action={
                        forms.length > 0 ? (
                          <Button variant="outline" size="sm" onClick={() => navigate('/forms')}>
                            View all forms
                          </Button>
                        ) : undefined
                      }
                    />
                  ) : (
                    <div className="divide-y divide-gray-100 dark:divide-slate-800">
                      <h3 className="px-4 py-2.5 text-xs font-semibold text-slate-600 dark:text-slate-300">Latest submission by form</h3>
                      {recentResponses.map(response => (
                        <button
                          key={response.formId}
                          onClick={() => navigate(response.id ? `/responses/${response.formId}?open=${encodeURIComponent(response.id)}` : `/responses/${response.formId}`)}
                          title={`Open latest submission in ${response.formTitle}`}
                          className="w-full px-4 py-3.5 text-left hover:bg-gray-50 dark:hover:bg-slate-800/50 motion-safe:transition-colors cursor-pointer group focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary-500"
                        >
                          <div className="flex items-start gap-3">
                            {/* Per-form accent dot — same color = same form, real identity in
                                place of the old uniform green "Zap" chip. */}
                            <span
                              className={cn('mt-1.5 h-2.5 w-2.5 flex-shrink-0 rounded-full', accentDotForForm(response.formId))}
                              aria-hidden="true"
                            />
                            <div className="min-w-0 flex-1">
                              <p className="text-sm font-medium text-gray-900 dark:text-white truncate">
                                {response.formTitle}
                              </p>
                              <p className="text-xs text-gray-500 dark:text-slate-400 mt-0.5">
                                {appOfForm[response.formId] ?? 'New submission'} · <span className="tabular-nums">{formatRelativeTime(response.submittedAt)}</span>
                              </p>
                            </div>
                            <ArrowRight className="h-4 w-4 flex-shrink-0 self-center text-gray-300 dark:text-slate-600 opacity-0 group-hover:opacity-100 group-focus-visible:opacity-100 motion-safe:transition-opacity" aria-hidden="true" />
                          </div>
                        </button>
                      ))}
                    </div>
                  )}
                </CardContent>
              </Card>

              {forms.length > 0 && forms.length <= 3 && (
                <Link to="/flows" className="group mt-3 flex min-h-11 items-center gap-2 rounded-lg px-2 text-sm font-medium text-slate-600 hover:bg-slate-100 focus-visible:outline-2 focus-visible:outline-primary-500 dark:text-slate-300 dark:hover:bg-slate-800">
                  <Workflow className="size-4 text-primary-600 dark:text-primary-400" aria-hidden="true" />
                  Automate form submissions
                  <ArrowRight className="ml-auto size-4 motion-safe:transition-transform group-hover:translate-x-0.5" aria-hidden="true" />
                </Link>
              )}
            </section>
          )}
        </div>
        {/* Keep recent work together. The optional composer follows it so a late
            AI readiness check never shifts a row out from under the cursor. */}
        {storageMode === 'api' && !showGettingStarted && <Suspense fallback={null}><CreateBand /></Suspense>}
        {showMfaNudge && (
          <aside aria-label="Account security" className="mt-6 grid grid-cols-[1.25rem_minmax(0,1fr)_auto] items-start gap-x-3 gap-y-2 border-t border-slate-200 pt-4 dark:border-slate-800 @2xl/dash:flex @2xl/dash:items-center">
            <ShieldCheck className="mt-0.5 size-5 shrink-0 text-slate-500 dark:text-slate-400" aria-hidden="true" />
            <div className="min-w-0 flex-1">
              <p className="text-sm font-semibold text-gray-900 dark:text-white">Two-factor authentication</p>
              <p className="mt-0.5 text-xs leading-5 text-slate-600 dark:text-slate-400">Add a sign-in code for browsers you haven’t used before.</p>
            </div>
            <Button size="sm" variant="outline" className="col-start-2 row-start-2 justify-self-start" aria-label="Set up two-factor authentication" onClick={() => { dismissMfaNudge(); navigate('/settings#security'); }}>Set up</Button>
            <button type="button" onClick={dismissMfaNudge} aria-label="Dismiss two-factor suggestion" className="col-start-3 row-start-1 grid size-11 place-items-center rounded-lg text-slate-500 hover:bg-slate-100 focus-visible:outline-2 focus-visible:outline-primary-500 dark:hover:bg-slate-800">
              <X className="size-4" aria-hidden="true" />
            </button>
          </aside>
        )}
      </PageBody>

      {/* Embed Modal */}
      {embedModalForm && (
        <Suspense fallback={null}>
          <EmbedModal
            isOpen={true}
            onClose={() => setEmbedModalForm(null)}
            formId={embedModalForm.id}
            formTitle={embedModalForm.title}
            formStatus={embedModalForm.status}
          />
        </Suspense>
      )}

      {/* First-run welcome */}
      <WelcomeModal
        isOpen={showWelcome}
        onClose={dismissWelcome}
        onBlank={onWelcomeBlank}
        onTemplate={onWelcomeTemplate}
        onAI={onWelcomeAI}
        onMarketplace={() => { dismissWelcome(); navigate('/packs'); }}
        onApp={() => { dismissWelcome(); navigate('/apps/new'); }}
      />

      {/* Template Selector */}
      {newFormPicker}

      {/* Pack Import Modal */}
      {showPackImport && (
        <Suspense fallback={null}>
          <PackImportModal isOpen onClose={() => setShowPackImport(false)} />
        </Suspense>
      )}

      {/* Delete Confirmation */}
      <ConfirmDialog
        isOpen={!!deleteTarget}
        onClose={() => setDeleteTarget(null)}
        onConfirm={() => {
          if (deleteTarget) {
            deleteForm(deleteTarget.id);
            setDeleteTarget(null);
          }
        }}
        title="Delete form"
        message={storageMode === 'api' && !api.isDemoMode()
          ? `Delete "${deleteTarget?.title || 'this form'}"? It will move to the recycle bin, where you can restore it (responses included) for 30 days.`
          : `Are you sure you want to delete "${deleteTarget?.title || 'this form'}"? This action cannot be undone and all responses will be lost.`}
        confirmLabel="Delete"
        variant="danger"
      />

      {/* Preview chooser — shown when a form is published in 2+ apps */}
      {previewChooser}
    </div>
  );
}
