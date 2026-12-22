import { useState, useEffect, useCallback, useMemo, useRef, memo, type CSSProperties } from 'react';
import { Link, useLocation, useNavigate } from 'react-router-dom';
import { logger } from '../lib/logger';
import { useDocumentTitle } from '../hooks/useDocumentTitle';
import { useCreateFormFlow } from '../hooks/useCreateFormFlow';
import { useFreshForms } from '../hooks/useFreshForms';
import {
  Plus,
  Search,
  X,
  ChevronDown,
  MoreVertical,
  Pencil,
  Eye,
  BarChart3,
  Copy,
  Trash2,
  Table,
  Share2,
  Inbox,
  Globe,
  Archive,
  ArchiveRestore,
  EyeOff,
  Package,
  FileText,
  Boxes,
  ChevronRight,
  Clock,
  Loader2,
  ExternalLink,
  Settings,
  LayoutGrid,
  List,
} from 'lucide-react';
import { createPortal } from 'react-dom';
import { Header } from '../components/layout/Header';
import { Card, CardContent } from '../components/ui/Card';
import { Button } from '../components/ui/Button';
import { Input } from '../components/ui/Input';
import { Badge } from '../components/ui/Badge';
import { Tabs, TabsList, TabsTrigger, TabsContent } from '../components/ui/Tabs';
import { EmptyState } from '../components/ui/EmptyState';
import { LoadFailure } from '../components/ui/LoadFailure';
import { Skeleton } from '../components/ui/Skeleton';
import { ShowMore } from '../components/ui/ShowMore';
import { DynamicIcon } from '../components/ui/DynamicIcon';
import { useFormStore, flushFormSaves, hasItsFields } from '../stores/formStore';
import { useAppStore } from '../stores/appStore';
import { useAuthStore } from '../stores/authStore';
import { useResponseStore } from '../stores/responseStore';
import { toast } from '../stores/toastStore';
import { cn, formatRelativeTime, parseServerDate } from '../lib/utils';
import { EmbedModal } from '../components/builder/EmbedModal';
import { PackImportModal } from '../components/builder/PackImportModal';
import { useFormPreview } from '../components/builder/useFormPreview';
import { Modal } from '../components/ui/Modal';
import { ConfirmDialog } from '../components/ui/ConfirmDialog';
import { api } from '../lib/api';
import { loadUiCache, saveUiCache } from '../lib/uiCache';
import { loadAppGroupsCache, fetchAppGroups, type AppGroup } from '../lib/appGroups';
import { actionsMenuPosition, isMenuScroll, moveMenuFocus } from '../lib/actionsMenu';
import type { PackInstallation } from '../lib/api';
import type { Form } from '../types/form';
// E2EE private forms: lock badge next to the form name (list payload `isPrivate`) —
// shared with the Dashboard "My Forms" cards.
import { PrivateLockBadge } from '../components/forms/PrivateLockBadge';

// Incremental pagination page sizes for the card grids.
const FORMS_PAGE = 12;
const APP_PREVIEW_COUNT = 4;
const FORM_GRID = 'grid grid-cols-1 gap-4 @2xl/forms:grid-cols-2 @4xl/forms:grid-cols-3 @7xl/forms:grid-cols-4';
const APP_GRID = 'grid grid-cols-2 gap-2 @xl/forms:gap-3 @5xl/forms:grid-cols-4';

// App accents are user/pack-authored hex values; validate strictly before injecting into an
// inline CSS custom property (same rule as the landing page's DemoAppCard).
const isHexColor = (v: string | null | undefined): v is string => !!v && /^#[0-9a-fA-F]{3,8}$/.test(v);

// App identity tile: logo image → DynamicIcon(settings.icon) tinted with the app's own
// theme.primaryColor (CSS var + color-mix keeps the tint dark-mode safe) → Boxes on primary tint.
function AppIdentityTile({ logoUrl, icon, accent, className, iconClassName }: {
  logoUrl?: string | null;
  icon?: string | null;
  accent?: string | null;
  /** Sizing + rounding for the tile, e.g. "h-9 w-9 rounded-lg". */
  className: string;
  /** Sizing for the glyph, e.g. "h-5 w-5". */
  iconClassName: string;
}) {
  const [imgFailed, setImgFailed] = useState(false);
  const showLogo = Boolean(logoUrl) && !imgFailed;
  const accented = !showLogo && isHexColor(accent);
  return (
    <div
      style={accented ? ({ '--fl-a': accent } as CSSProperties) : undefined}
      className={`flex flex-none items-center justify-center overflow-hidden ${className} ${
        showLogo
          ? 'bg-gray-50 dark:bg-slate-800/60'
          : accented
            ? 'bg-[color-mix(in_srgb,var(--fl-a)_11%,transparent)] text-[color:var(--fl-a)] ring-1 ring-inset ring-[color-mix(in_srgb,var(--fl-a)_25%,transparent)] dark:bg-[color-mix(in_srgb,var(--fl-a)_16%,transparent)] dark:text-[color:color-mix(in_srgb,var(--fl-a)_62%,white)]'
            : 'bg-primary-50 dark:bg-primary-500/10 text-primary-600 dark:text-primary-400 group-hover:bg-primary-100 dark:group-hover:bg-primary-500/20 transition-colors'
      }`}
    >
      {showLogo ? (
        <img
          src={logoUrl ?? undefined}
          alt=""
          loading="lazy"
          onError={() => setImgFailed(true)}
          className="h-full w-full object-cover"
        />
      ) : (
        <DynamicIcon name={icon} className={iconClassName} fallback={<Boxes className={iconClassName} />} />
      )}
    </div>
  );
}

// Lifecycle status → quiet tinted pill with a colored dot. Same token families as Badge
// (emerald/amber/neutral) but with a dot indicator so status reads at a glance without shouting.
const STATUS_PILLS: Record<Form['status'], { pill: string; dot: string }> = {
  published: {
    pill: 'bg-emerald-50 text-emerald-700 ring-emerald-200/60 dark:bg-emerald-500/10 dark:text-emerald-400 dark:ring-emerald-500/20',
    dot: 'bg-emerald-500 dark:bg-emerald-400',
  },
  draft: {
    pill: 'bg-amber-50 text-amber-700 ring-amber-200/60 dark:bg-amber-500/10 dark:text-amber-400 dark:ring-amber-500/20',
    dot: 'bg-amber-500 dark:bg-amber-400',
  },
  archived: {
    pill: 'bg-gray-100 text-gray-600 ring-gray-200/60 dark:bg-slate-800 dark:text-slate-400 dark:ring-slate-700/50',
    dot: 'bg-gray-400 dark:bg-slate-500',
  },
};

function StatusPill({ status }: { status: Form['status'] }) {
  const s = STATUS_PILLS[status] ?? STATUS_PILLS.draft;
  return (
    <span className={`inline-flex flex-none items-center gap-1.5 rounded-full px-2 py-0.5 text-[11px] font-medium capitalize ring-1 ring-inset ${s.pill}`}>
      <span aria-hidden="true" className={`h-1.5 w-1.5 rounded-full ${s.dot}`} />
      {status}
    </span>
  );
}

// Loading placeholder mirroring the form card's anatomy (icon tile + two-line header,
// divided status/meta row, action pair) so the grid doesn't reflow when data lands.
function FormCardSkeleton() {
  return (
    <div className="rounded-xl border border-gray-200/80 dark:border-white/[0.06] bg-white dark:bg-slate-900/50 p-4 sm:p-5">
      <div className="flex items-start gap-3">
        <Skeleton className="h-10 w-10 flex-none rounded-lg" />
        <div className="min-w-0 flex-1 space-y-2 pt-0.5">
          <Skeleton className="h-4 w-2/3" />
          <Skeleton className="h-3 w-1/3" />
        </div>
        <Skeleton className="h-8 w-8 flex-none rounded-lg" />
      </div>
      <div className="mt-4 flex items-center justify-between border-t border-gray-100 dark:border-white/5 pt-3">
        <Skeleton className="h-[22px] w-20 rounded-full" />
        <Skeleton className="h-3 w-24" />
      </div>
      <div className="mt-3 flex gap-2">
        <Skeleton className="h-8 flex-1 rounded-lg" />
        <Skeleton className="h-8 flex-1 rounded-lg" />
      </div>
    </div>
  );
}

// Dashed shell around empty tabs so they read as a friendly placeholder, not a void.
const EMPTY_SHELL_CLASS =
  'rounded-2xl border border-dashed border-gray-300/80 dark:border-slate-700/60 bg-gray-50/50 dark:bg-slate-900/30';

// Soft numeric chip for tab labels — quieter than "(3)" and the numerals stay aligned.
function TabCount({ n }: { n: number }) {
  return (
    <span className="rounded-full bg-gray-100 px-1.5 py-0.5 text-[11px] font-semibold leading-none tabular-nums text-gray-600 dark:bg-slate-700/60 dark:text-slate-300">
      {n}
    </span>
  );
}

// Extracted outside FormsList so React maintains a stable component identity across renders
function FormAppName({ name }: { name: string }) {
  return (
    <span className="inline-flex min-w-0 max-w-full items-center gap-1 text-xs text-gray-600 dark:text-slate-300" title={name}>
      <Boxes aria-hidden="true" className="size-3.5 shrink-0" />
      <span className="sr-only">App </span>
      <span className="truncate">{name}</span>
    </span>
  );
}

const FormCard = memo(function FormCard({
  form,
  builderState,
  responseCount,
  packName,
  appName,
  activeMenuId,
  activeMenuRect,
  onMenuToggle,
  onMenuClose,
  onNavigate,
  onPreview,
  onRename,
  onDuplicate,
  onEmbed,
  onDelete,
  onStatusChange,
  onConfirmStatus,
}: {
  form: Form;
  builderState: ReturnType<typeof useLibraryView>['state'];
  responseCount: number;
  packName: string | null;
  appName?: string;
  activeMenuId: string | null;
  activeMenuRect: DOMRect | null;
  onMenuToggle: (id: string, rect: DOMRect) => void;
  onMenuClose: () => void;
  onNavigate: (path: string) => void;
  /** In-app forms open the real app runtime at this form (new tab); standalone forms use /preview. */
  onPreview: (id: string) => void;
  onRename: (form: Form) => void;
  onDuplicate: (id: string) => void;
  onEmbed: (id: string, title: string, status: Form['status']) => void;
  onDelete: (id: string, title: string) => void;
  onStatusChange: (id: string, status: 'draft' | 'published' | 'archived') => void;
  /** Availability-reducing changes (unpublish / archive) go through a confirm. */
  onConfirmStatus: (id: string, title: string, status: 'draft' | 'archived') => void;
}) {
  const isMenuOpen = activeMenuId === form.id;
  const menuRef = useRef<HTMLDivElement>(null);
  const triggerRef = useRef<HTMLButtonElement>(null);
  const wasMenuOpen = useRef(false);

  // Menu focus management: focus the first item when it opens, return focus to the
  // kebab trigger when it closes (Escape, outside click, or action).
  useEffect(() => {
    if (isMenuOpen) {
      wasMenuOpen.current = true;
      // Focus never scrolls the page, which closes the menu (the scroll listener in FormsList):
      // at phone width, focus scrolling a menu opened below the fold closed it under the click
      // (the forms-list e2e). actionsMenuPosition fits the menu to the viewport, so its first
      // item is already visible.
      menuRef.current?.querySelector<HTMLButtonElement>('[role="menuitem"]')?.focus({ preventScroll: true });
    } else if (wasMenuOpen.current) {
      wasMenuOpen.current = false;
      triggerRef.current?.focus();
    }
  }, [isMenuOpen]);

  return (
    <Card
      // Mouse convenience only — see Dashboard: a role="button" wrapper around the
      // card's own buttons is a nested-interactive violation. The title link is
      // the accessible action.
      onClick={() => onNavigate(`/builder/${form.id}`)}
      className="group cursor-pointer transition-colors duration-200 hover:bg-gray-50/70 dark:hover:bg-slate-800/40 hover:border-gray-300 dark:hover:border-slate-600 focus-within:ring-2 focus-within:ring-primary-500 focus-within:ring-offset-2 dark:focus-within:ring-offset-slate-950"
    >
      <CardContent className="flex h-full flex-col p-4 sm:p-5">
        <div className="flex items-start gap-3">
          <div className="flex h-10 w-10 flex-none items-center justify-center rounded-lg bg-primary-50 dark:bg-primary-500/10 group-hover:bg-primary-100 dark:group-hover:bg-primary-500/20 transition-colors">
            <DynamicIcon name={form.icon} className="h-5 w-5 text-primary-600 dark:text-primary-400" />
          </div>
          <div className="min-w-0 flex-1">
            <div className="flex items-center gap-1.5 min-w-0">
              <h3 className="line-clamp-2 text-[15px] font-semibold leading-snug text-gray-900 dark:text-slate-100 [overflow-wrap:anywhere]" title={form.title || 'Untitled Form'}>
                <Link state={builderState} to={`/builder/${form.id}`} aria-label={`Open ${form.title || 'Untitled Form'} in the builder`} onClick={(e) => e.stopPropagation()} className="focus-visible:outline-none">
                  {form.title || 'Untitled Form'}
                </Link>
              </h3>
              {form.isPrivate && <PrivateLockBadge />}
            </div>
            <p className="mt-0.5 text-xs text-gray-500 dark:text-slate-400">
              {(() => { const n = form.fieldCount ?? form.fields?.length ?? 0; return `${n} field${n === 1 ? '' : 's'}`; })()}
            </p>
            {appName && <div className="mt-1 flex"><FormAppName name={appName} /></div>}
            {packName && (
              <div className="mt-1.5">
                <Badge variant="info" size="sm" className="max-w-full whitespace-nowrap">
                  <Package className="h-3 w-3 mr-1 inline shrink-0" />
                  <span className="truncate" title={packName}>{packName}</span>
                </Badge>
              </div>
            )}
          </div>
          <div className="relative flex-none">
            <Button
              ref={triggerRef}
              variant="ghost"
              size="sm"
              className="h-8 w-8 max-sm:size-11 p-0 -mr-1 -mt-0.5 text-gray-500 dark:text-slate-400"
              aria-label={`Actions for ${form.title || 'Untitled Form'}`}
              aria-haspopup="menu"
              aria-expanded={isMenuOpen}
              onClick={(e) => {
                e.stopPropagation();
                if (isMenuOpen) {
                  onMenuClose();
                } else {
                  onMenuToggle(form.id, e.currentTarget.getBoundingClientRect());
                }
              }}
            >
              <MoreVertical className="h-4 w-4" />
            </Button>

            {isMenuOpen && activeMenuRect && createPortal(
              <div
                className="fixed inset-0 z-[60]"
                style={{ zIndex: 60 }}
                // Portal events bubble through the React tree to the clickable Card —
                // stop them here so menu interactions never navigate to the builder.
                onClick={(e) => e.stopPropagation()}
              >
                <div
                  className="absolute inset-0 bg-transparent"
                  onClick={onMenuClose}
                />
                <div
                  ref={menuRef}
                  role="menu"
                  aria-label={`Actions for ${form.title || 'Untitled Form'}`}
                  onKeyDown={(e) => moveMenuFocus(e, onMenuClose)}
                  className="absolute w-48 bg-white dark:bg-slate-900 rounded-xl shadow-xl shadow-gray-900/10 dark:shadow-black/30 border border-gray-200/80 dark:border-slate-800 py-1 ring-1 ring-black/5 dark:ring-white/[0.06] overflow-hidden overflow-y-auto overscroll-contain"
                  style={actionsMenuPosition(activeMenuRect)}
                >
                  <button
                    onClick={() => { onNavigate(`/builder/${form.id}`); onMenuClose(); }}
                    role="menuitem"
                    className="flex items-center gap-2 w-full px-4 py-2 text-sm text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 cursor-pointer"
                  >
                    <Pencil className="h-4 w-4" /> Edit
                  </button>
                  <button
                    onClick={() => { onMenuClose(); onRename(form); }}
                    role="menuitem"
                    className="flex min-h-11 items-center gap-2 w-full px-4 py-2 text-sm text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 cursor-pointer"
                  >
                    <Pencil className="h-4 w-4" /> Rename
                  </button>
                  <button
                    onClick={() => { onPreview(form.id); onMenuClose(); }}
                    role="menuitem"
                    className="flex items-center gap-2 w-full px-4 py-2 text-sm text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 cursor-pointer"
                  >
                    <Eye className="h-4 w-4" /> Preview
                  </button>
                  <button
                    onClick={() => { onNavigate(`/analytics/${form.id}`); onMenuClose(); }}
                    role="menuitem"
                    className="flex items-center gap-2 w-full px-4 py-2 text-sm text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 cursor-pointer"
                  >
                    <BarChart3 className="h-4 w-4" /> Analytics
                  </button>
                  <button
                    onClick={() => { onNavigate(`/responses/${form.id}`); onMenuClose(); }}
                    role="menuitem"
                    className="flex items-center gap-2 w-full px-4 py-2 text-sm text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 cursor-pointer"
                  >
                    <Table className="h-4 w-4" /> View Data
                  </button>
                  <button
                    onClick={() => onDuplicate(form.id)}
                    role="menuitem"
                    className="flex items-center gap-2 w-full px-4 py-2 text-sm text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 cursor-pointer"
                  >
                    <Copy className="h-4 w-4" /> Duplicate
                  </button>
                  <button
                    onClick={() => { onEmbed(form.id, form.title, form.status); onMenuClose(); }}
                    role="menuitem"
                    className="flex items-center gap-2 w-full px-4 py-2 text-sm text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 cursor-pointer"
                  >
                    <Share2 className="h-4 w-4" /> Share & Embed
                  </button>
                  <hr className="my-1 border-gray-100 dark:border-slate-800" />
                  {form.status !== 'published' && form.status !== 'archived' && (
                    <button
                      onClick={() => { onStatusChange(form.id, 'published'); onMenuClose(); }}
                      role="menuitem"
                      className="flex items-center gap-2 w-full px-4 py-2 text-sm text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 cursor-pointer"
                    >
                      <Globe className="h-4 w-4" /> Publish
                    </button>
                  )}
                  {form.status === 'published' && (
                    <button
                      onClick={() => { onConfirmStatus(form.id, form.title || 'Untitled Form', 'draft'); onMenuClose(); }}
                      role="menuitem"
                      className="flex items-center gap-2 w-full px-4 py-2 text-sm text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 cursor-pointer"
                    >
                      <EyeOff className="h-4 w-4" /> Unpublish
                    </button>
                  )}
                  {form.status === 'archived' ? (
                    <button
                      onClick={() => { onStatusChange(form.id, 'draft'); onMenuClose(); }}
                      role="menuitem"
                      className="flex items-center gap-2 w-full px-4 py-2 text-sm text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 cursor-pointer"
                    >
                      <ArchiveRestore className="h-4 w-4" /> Restore to draft
                    </button>
                  ) : (
                    <button
                      onClick={() => { onConfirmStatus(form.id, form.title || 'Untitled Form', 'archived'); onMenuClose(); }}
                      role="menuitem"
                      className="flex items-center gap-2 w-full px-4 py-2 text-sm text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 cursor-pointer"
                    >
                      <Archive className="h-4 w-4" /> Archive
                    </button>
                  )}
                  <hr className="my-1 border-gray-100 dark:border-slate-800" />
                  <button
                    onClick={() => { onDelete(form.id, form.title); onMenuClose(); }}
                    role="menuitem"
                    className="flex items-center gap-2 w-full px-4 py-2 text-sm text-red-600 dark:text-red-500 hover:bg-red-50 dark:hover:bg-red-500/10 cursor-pointer"
                  >
                    <Trash2 className="h-4 w-4" /> Delete
                  </button>
                </div>
              </div>,
              document.body
            )}
          </div>
        </div>

        {/* Status + metadata columns: pill on the left, responses/updated aligned right so the
            numbers line up card-to-card. Color signals lifecycle only via the pill. */}
        <div className="mt-auto flex items-center justify-between gap-2 pt-4">
          <StatusPill status={form.status} />
          <div className="flex min-w-0 items-center gap-3 text-xs text-gray-500 dark:text-slate-400">
            <Link
              to={`/responses/${form.id}`}
              onClick={(event) => event.stopPropagation()}
              aria-label={`View ${responseCount} response${responseCount === 1 ? '' : 's'} for ${form.title || 'Untitled Form'}`}
              className="-my-1 inline-flex min-h-8 flex-none items-center gap-1 rounded text-primary-700 hover:underline dark:text-primary-300"
              title={`${responseCount} response${responseCount === 1 ? '' : 's'}`}
            >
              <Inbox className="h-3.5 w-3.5" aria-hidden="true" />
              <span className="tabular-nums">{responseCount}</span>
            </Link>
            <span
              className="inline-flex min-w-0 items-center gap-1"
              title={`Updated ${formatRelativeTime(form.updatedAt)}`}
            >
              <Clock className="h-3.5 w-3.5 flex-none text-gray-400 dark:text-slate-500" aria-hidden="true" />
              <span className="truncate">{formatRelativeTime(form.updatedAt)}</span>
            </span>
          </div>
        </div>

        <div className="mt-3 flex gap-2 border-t border-slate-100 pt-3 dark:border-slate-800">
          <Button
            variant="outline"
            size="sm"
            className="flex-1"
            leftIcon={<Pencil className="size-3.5" aria-hidden="true" />}
            onClick={(e) => { e.stopPropagation(); onNavigate(`/builder/${form.id}`); }}
          >
            Edit
          </Button>
          <Button
            variant="ghost"
            size="sm"
            className="flex-1 border border-primary-200/60 bg-primary-50 text-primary-700 hover:bg-primary-100 dark:border-primary-400/15 dark:bg-primary-400/10 dark:text-primary-300 dark:hover:bg-primary-400/20"
            leftIcon={<Eye className="size-4" aria-hidden="true" />}
            onClick={(e) => { e.stopPropagation(); onPreview(form.id); }}
          >
            Preview
          </Button>
        </div>
      </CardContent>
    </Card>
  );
});

// Compact list-mode row (the data-browsing view): clicking the row opens the form's
// RECORDS, with explicit quick actions plus the full actions menu so list-view users can
// publish, share, duplicate, archive, or delete without switching back to Cards.
const FormListRow = memo(function FormListRow({
  form,
  responseCount,
  packName,
  appName,
  activeMenuId,
  activeMenuRect,
  onMenuToggle,
  onMenuClose,
  onNavigate,
  onPreview,
  onRename,
  onDuplicate,
  onEmbed,
  onDelete,
  onStatusChange,
  onConfirmStatus,
}: {
  form: Form;
  responseCount: number;
  packName: string | null;
  appName?: string;
  activeMenuId: string | null;
  activeMenuRect: DOMRect | null;
  onMenuToggle: (id: string, rect: DOMRect) => void;
  onMenuClose: () => void;
  onNavigate: (path: string) => void;
  onPreview: (formId: string) => void;
  onRename: (form: Form) => void;
  onDuplicate: (id: string) => void;
  onEmbed: (id: string, title: string, status: Form['status']) => void;
  onDelete: (id: string, title: string) => void;
  onStatusChange: (id: string, status: 'draft' | 'published' | 'archived') => void;
  onConfirmStatus: (id: string, title: string, status: 'draft' | 'archived') => void;
}) {
  const isMenuOpen = activeMenuId === form.id;
  const triggerRef = useRef<HTMLButtonElement>(null);
  const menuRef = useRef<HTMLDivElement>(null);
  const wasOpen = useRef(false);
  useEffect(() => {
    if (isMenuOpen) {
      menuRef.current?.querySelector<HTMLButtonElement>('[role="menuitem"]')?.focus({ preventScroll: true });
    } else if (wasOpen.current && document.activeElement === document.body) {
      triggerRef.current?.focus({ preventScroll: true });
    }
    wasOpen.current = isMenuOpen;
  }, [isMenuOpen]);
  const title = form.title || 'Untitled Form';

  return (
    <div
      onClick={() => onNavigate(`/responses/${form.id}`)}
      title="View records"
      className="group flex items-center gap-2 px-3 py-3 transition-colors hover:bg-gray-50 dark:hover:bg-slate-800/50 cursor-pointer @xl/forms:gap-3 @xl/forms:px-4"
    >
      <div className="min-w-0 flex-1">
        <div className="flex items-center gap-2 min-w-0">
          <Link
            to={`/responses/${form.id}`}
            onClick={(e) => e.stopPropagation()}
            className="text-sm font-semibold text-gray-900 dark:text-white line-clamp-2 [overflow-wrap:anywhere] hover:text-primary-600 dark:hover:text-primary-400 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 rounded"
          >
            {title}
          </Link>
          {form.isPrivate && <PrivateLockBadge />}
          {packName && (
            <span className="hidden @4xl/forms:inline-flex max-w-[42%] items-center gap-1 rounded-full bg-gray-100 dark:bg-slate-800 px-2 py-0.5 text-[11px] font-medium text-gray-600 dark:text-slate-400 flex-none">
              <Package className="h-3 w-3 shrink-0" /> <span className="truncate" title={packName}>{packName}</span>
            </span>
          )}
        </div>
        <div className="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-gray-500 dark:text-slate-400">
          {appName && <FormAppName name={appName} />}
          <span className="@xl/forms:hidden"><StatusPill status={form.status} /></span>
          <span className="inline-flex items-center gap-1" title={`${responseCount} response${responseCount === 1 ? '' : 's'}`}>
            <Inbox className="h-3.5 w-3.5 text-gray-500 dark:text-slate-400" aria-hidden="true" />
            <span className="tabular-nums">{responseCount}</span>
            <span className="sr-only">{` response${responseCount === 1 ? '' : 's'}`}</span>
          </span>
          <span className="hidden @xl/forms:inline-flex items-center gap-1 min-w-0" title={`Updated ${formatRelativeTime(form.updatedAt)}`}>
            <Clock className="h-3.5 w-3.5 flex-none text-gray-500 dark:text-slate-400" aria-hidden="true" />
            <span className="truncate">{formatRelativeTime(form.updatedAt)}</span>
          </span>
        </div>
      </div>
      <span className="hidden @xl/forms:inline-flex"><StatusPill status={form.status} /></span>
      <div className="flex flex-none items-center gap-0.5 sm:gap-1" onClick={(e) => e.stopPropagation()}>
        <button type="button" onClick={() => onRename(form)} title="Rename form" aria-label={`Rename ${title}`} className="hidden @2xl/forms:inline-flex min-h-10 items-center rounded-lg px-2 text-xs font-medium text-primary-600 hover:bg-primary-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 cursor-pointer dark:text-primary-400 dark:hover:bg-primary-500/10">Rename</button>
        <button
          type="button"
          onClick={() => onNavigate(`/responses/${form.id}`)}
          title="View records"
          aria-label={`View records for ${title}`}
          className="hidden @xl/forms:flex min-h-10 min-w-10 items-center justify-center rounded-lg text-gray-500 dark:text-slate-400 transition-colors hover:bg-primary-50 hover:text-primary-600 cursor-pointer dark:hover:bg-primary-500/10 dark:hover:text-primary-400"
        >
          <Table className="h-4 w-4" />
        </button>
        <button
          type="button"
          onClick={() => onNavigate(`/analytics/${form.id}`)}
          title="Analytics"
          aria-label={`Analytics for ${title}`}
          className="hidden @3xl/forms:flex min-h-10 min-w-10 items-center justify-center rounded-lg text-gray-500 dark:text-slate-400 transition-colors hover:bg-primary-50 hover:text-primary-600 cursor-pointer dark:hover:bg-primary-500/10 dark:hover:text-primary-400"
        >
          <BarChart3 className="h-4 w-4" />
        </button>
        <button
          type="button"
          onClick={() => onNavigate(`/builder/${form.id}`)}
          title="Edit form"
          aria-label={`Edit ${title}`}
          className="flex min-h-10 min-w-10 max-sm:min-h-11 max-sm:min-w-11 items-center justify-center rounded-lg text-gray-500 dark:text-slate-400 transition-colors hover:bg-primary-50 hover:text-primary-600 cursor-pointer dark:hover:bg-primary-500/10 dark:hover:text-primary-400"
        >
          <Pencil className="h-4 w-4" />
        </button>
        <button
          type="button"
          onClick={() => onPreview(form.id)}
          title="Preview"
          aria-label={`Preview ${title}`}
          className="hidden @3xl/forms:flex min-h-10 min-w-10 items-center justify-center rounded-lg text-gray-500 dark:text-slate-400 transition-colors hover:bg-primary-50 hover:text-primary-600 cursor-pointer dark:hover:bg-primary-500/10 dark:hover:text-primary-400"
        >
          <Eye className="h-4 w-4" />
        </button>
        <Button
          ref={triggerRef}
          variant="ghost"
          size="sm"
          aria-label={`Actions for ${title}`}
          aria-haspopup="menu"
          aria-expanded={isMenuOpen}
          className="h-10 w-10 max-sm:h-11 max-sm:w-11 p-0"
          onClick={(e) => {
            if (isMenuOpen) onMenuClose();
            else onMenuToggle(form.id, e.currentTarget.getBoundingClientRect());
          }}
        >
          <MoreVertical className="h-4 w-4" />
        </Button>
        {isMenuOpen && activeMenuRect && createPortal(
          <div className="fixed inset-0 z-[60]" style={{ zIndex: 60 }} onClick={(e) => e.stopPropagation()}>
            <div className="absolute inset-0 bg-transparent" onClick={onMenuClose} />
            <div
              ref={menuRef}
              role="menu"
              aria-label={`Actions for ${title}`}
              onKeyDown={(e) => moveMenuFocus(e, onMenuClose)}
              className="absolute w-48 bg-white dark:bg-slate-900 rounded-xl shadow-xl shadow-gray-900/10 dark:shadow-black/30 border border-gray-200/80 dark:border-slate-800 py-1 ring-1 ring-black/5 dark:ring-white/[0.06] overflow-hidden overflow-y-auto overscroll-contain"
              style={actionsMenuPosition(activeMenuRect)}
            >
              <button onClick={() => { onNavigate(`/builder/${form.id}`); onMenuClose(); }} role="menuitem" className="flex items-center gap-2 w-full px-4 py-2 text-sm text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 cursor-pointer"><Pencil className="h-4 w-4" /> Edit</button>
              <button onClick={() => { onMenuClose(); onRename(form); }} role="menuitem" className="flex items-center gap-2 w-full px-4 py-2 text-sm text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 cursor-pointer"><Pencil className="h-4 w-4" /> Rename</button>
              <button onClick={() => { onPreview(form.id); onMenuClose(); }} role="menuitem" className="flex items-center gap-2 w-full px-4 py-2 text-sm text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 cursor-pointer"><Eye className="h-4 w-4" /> Preview</button>
              <button onClick={() => { onNavigate(`/analytics/${form.id}`); onMenuClose(); }} role="menuitem" className="flex items-center gap-2 w-full px-4 py-2 text-sm text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 cursor-pointer"><BarChart3 className="h-4 w-4" /> Analytics</button>
              <button onClick={() => { onNavigate(`/responses/${form.id}`); onMenuClose(); }} role="menuitem" className="flex items-center gap-2 w-full px-4 py-2 text-sm text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 cursor-pointer"><Table className="h-4 w-4" /> View Data</button>
              <button onClick={() => onDuplicate(form.id)} role="menuitem" className="flex items-center gap-2 w-full px-4 py-2 text-sm text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 cursor-pointer"><Copy className="h-4 w-4" /> Duplicate</button>
              <button onClick={() => { onEmbed(form.id, form.title, form.status); onMenuClose(); }} role="menuitem" className="flex items-center gap-2 w-full px-4 py-2 text-sm text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 cursor-pointer"><Share2 className="h-4 w-4" /> Share &amp; Embed</button>
              <hr className="my-1 border-gray-100 dark:border-slate-800" />
              {form.status !== 'published' && form.status !== 'archived' && (
                <button onClick={() => { onStatusChange(form.id, 'published'); onMenuClose(); }} role="menuitem" className="flex items-center gap-2 w-full px-4 py-2 text-sm text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 cursor-pointer"><Globe className="h-4 w-4" /> Publish</button>
              )}
              {form.status === 'published' && (
                <button onClick={() => { onConfirmStatus(form.id, title, 'draft'); onMenuClose(); }} role="menuitem" className="flex items-center gap-2 w-full px-4 py-2 text-sm text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 cursor-pointer"><EyeOff className="h-4 w-4" /> Unpublish</button>
              )}
              {form.status === 'archived' ? (
                <button onClick={() => { onStatusChange(form.id, 'draft'); onMenuClose(); }} role="menuitem" className="flex items-center gap-2 w-full px-4 py-2 text-sm text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 cursor-pointer"><ArchiveRestore className="h-4 w-4" /> Restore to draft</button>
              ) : (
                <button onClick={() => { onConfirmStatus(form.id, title, 'archived'); onMenuClose(); }} role="menuitem" className="flex items-center gap-2 w-full px-4 py-2 text-sm text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 cursor-pointer"><Archive className="h-4 w-4" /> Archive</button>
              )}
              <hr className="my-1 border-gray-100 dark:border-slate-800" />
              <button onClick={() => { onDelete(form.id, form.title); onMenuClose(); }} role="menuitem" className="flex items-center gap-2 w-full px-4 py-2 text-sm text-red-600 dark:text-red-400 hover:bg-red-50 dark:hover:bg-red-500/10 cursor-pointer"><Trash2 className="h-4 w-4" /> Delete</button>
            </div>
          </div>,
          document.body,
        )}
      </div>
    </div>
  );
});

const initialView = {
  searchQuery: '', sortBy: 'modified', packFilter: 'all', activeTab: 'all', searchTab: 'all',
  selectedAppId: null as string | null, includeApps: false, appsExpanded: false, formLimit: FORMS_PAGE,
};

// Scope the view to this visit. Back from a record or the builder reopens it,
// while following the Forms link starts fresh. Keep search terms out of URLs.
function useLibraryView(userId: string | undefined) {
  const location = useLocation();
  const navigate = useNavigate();
  const saved = location.state?.library;
  // Navigation is a transition. Keep controlled inputs synchronous even
  // when typing faster than the router renders the previous change.
  const [local, setLocal] = useState<{ userId?: string; view: typeof initialView }>(() =>
    saved?.userId === userId && saved?.view ? saved : { userId, view: initialView });
  const view = local.userId === userId ? local.view : initialView;
  const state = useMemo(() => ({
    returnTo: location.pathname + location.search,
    returnToLabel: 'Forms',
    returnToParent: { library: { userId, view } },
  }), [location.pathname, location.search, userId, view]);
  function change(updates: Partial<typeof initialView>) {
    const library = { userId, view: { ...view, formLimit: FORMS_PAGE, ...updates } };
    setLocal(library);
    navigate({ pathname: location.pathname, search: location.search, hash: location.hash }, {
      state: { ...location.state, library },
      replace: true,
      preventScrollReset: true,
    });
  }
  return { view, change, state };
}

export function FormsList() {
  useDocumentTitle('Forms');
  useFreshForms();
  const navigate = useNavigate();
  const { forms, setActiveForm, deleteForm, duplicateForm, updateForm } = useFormStore();
  const addFormToApp = useAppStore((s) => s.addFormToApp);
  // "New Form" / "Create Form" open the New Form picker (template or blank).
  const { openNewForm, newFormPicker } = useCreateFormFlow();
  const formsLoading = useFormStore((s) => s.isLoading || !s.isInitialized);
  const storageMode = useFormStore((s) => s.storageMode);
  // "Loaded and empty" vs "failed to read" — see LoadFailure.
  const formsFailed = useFormStore((s) => !!s.error) && storageMode === 'api';
  const { getResponsesByFormId } = useResponseStore();
  // Cloud mode keeps responses on the server, so the local store is empty — use the
  // server-provided per-form count there (falls back to the local store offline/local).
  const responseCountOf = (form: Form) =>
    storageMode === 'api' ? (form.responseCount ?? 0) : getResponsesByFormId(form.id).length;
  const user = useAuthStore((s) => s.user);
  const { view, change, state: builderState } = useLibraryView(user?.id);
  const { searchQuery, sortBy, packFilter, activeTab, searchTab, includeApps, appsExpanded, formLimit } = view;
  const searchInput = useRef<HTMLInputElement>(null);
  useEffect(() => {
    const shortcut = (event: KeyboardEvent) => {
      if (event.key !== '/' || event.ctrlKey || event.metaKey || event.altKey || event.isComposing || event.defaultPrevented ||
        document.querySelector('[aria-modal="true"],[role="menu"]') ||
        (event.target instanceof HTMLElement && (event.target.isContentEditable || event.target.closest('input:not([type="checkbox"]):not([type="radio"]), textarea, [role="textbox"]')))) return;
      event.preventDefault();
      searchInput.current?.focus();
      searchInput.current?.select();
      searchInput.current?.scrollIntoView?.({ block: 'center' });
    };
    window.addEventListener('keydown', shortcut);
    return () => window.removeEventListener('keydown', shortcut);
  }, []);
  // Grid (cards) vs list (compact data-browsing rows) — remembered across visits.
  const [viewMode, setViewMode] = useState<'grid' | 'list'>(() => {
    try { return localStorage.getItem('formsList.viewMode') === 'list' ? 'list' : 'grid'; } catch { return 'grid'; }
  });
  const changeViewMode = (mode: 'grid' | 'list') => {
    setViewMode(mode);
    try { localStorage.setItem('formsList.viewMode', mode); } catch { /* ignore */ }
  };
  const [activeMenu, setActiveMenu] = useState<{ id: string; rect: DOMRect } | null>(null);
  const [renameTarget, setRenameTarget] = useState<Form | null>(null);
  const [renameTitle, setRenameTitle] = useState('');
  const [renaming, setRenaming] = useState(false);
  const [renameError, setRenameError] = useState('');
  const renameLock = useRef(false);
  const openRename = useCallback((form: Form) => {
    setRenameTarget(form); setRenameTitle(form.title); setRenameError('');
  }, []);
  const saveRename = async () => {
    if (!renameTarget || renameLock.current) return;
    renameLock.current = true;
    setRenaming(true); setRenameError('');
    try {
      updateForm(renameTarget.id, { title: renameTitle.trim() || 'Untitled Form' });
      const { ok } = await flushFormSaves(renameTarget.id);
      if (!ok) throw new Error('The name could not be saved. Please try again.');
      setRenameTarget(null);
      toast.success('Form renamed');
    } catch (error) {
      setRenameError(error instanceof Error ? error.message : 'Could not rename the form. Please try again.');
    } finally { renameLock.current = false; setRenaming(false); }
  };
  const [embedModalForm, setEmbedModalForm] = useState<{ id: string; title: string; status: Form['status'] } | null>(null);
  const [deleteTarget, setDeleteTarget] = useState<{ id: string; title: string } | null>(null);
  // Unpublish and Archive take a live public link offline. They fired straight from a
  // hover menu, one click, no confirmation and no statement of the consequence.
  const [pendingStatus, setPendingStatus] = useState<{ id: string; title: string; status: 'draft' | 'archived' } | null>(null);
  const [showPackImport, setShowPackImport] = useState(false);
  const [installedPacks, setInstalledPacks] = useState<PackInstallation[]>(
    // Last visit's packs paint the badges/filter immediately; the fetch below refreshes them.
    () => loadUiCache<PackInstallation[]>('installed-packs', useAuthStore.getState().user?.id)?.data ?? []
  );
  // App grouping: which forms belong to which app, and the current drill-in.
  // Hydrate the apps rail from the shared per-user cache (see lib/appGroups) so it
  // renders instantly on revisit; the background fetch below revalidates it.
  const [appGroups, setAppGroups] = useState<AppGroup[]>(() =>
    useFormStore.getState().storageMode === 'api'
      ? loadAppGroupsCache(useAuthStore.getState().user?.id) ?? []
      : []
  );
  // Apps load async — reserve skeleton space only when there's nothing cached to show.
  const [appsLoading, setAppsLoading] = useState(() =>
    useFormStore.getState().storageMode === 'api' &&
    !loadAppGroupsCache(useAuthStore.getState().user?.id)
  );
  // Hints cached from the previous apps fetch, namespaced by user id so switching
  // accounts or exiting demo mode never leaks another user's app-form membership.
  const hintUserKey = user?.id ?? 'anon';
  const hadAppsHint = useMemo<boolean>(() => {
    try { return localStorage.getItem(`fl-had-apps:${hintUserKey}`) === '1'; } catch { return false; }
  }, [hintUserKey]);
  const cachedAppFormIds = useMemo<Set<string>>(() => {
    try {
      const raw = JSON.parse(localStorage.getItem(`fl-app-form-ids:${hintUserKey}`) || '[]') as unknown;
      return new Set(Array.isArray(raw) ? raw.filter((v): v is string => typeof v === 'string') : []);
    } catch { return new Set<string>(); }
  }, [hintUserKey]);
  // An app can disappear or become unavailable while the builder is open.
  const selectedAppId = storageMode === 'api' && appGroups.some(app => app.id === view.selectedAppId)
    ? view.selectedAppId : null;

  // Build formId → packName map from installed packs
  const formPackMap = useMemo(() => {
    const map: Record<string, string> = {};
    for (const pack of installedPacks) {
      for (const formId of pack.formIds ?? []) {
        map[formId] = pack.packName;
      }
    }
    return map;
  }, [installedPacks]);

  // Build formId → packId map for filtering
  const formPackIdMap = useMemo(() => {
    const map: Record<string, string> = {};
    for (const pack of installedPacks) {
      for (const formId of pack.formIds ?? []) {
        map[formId] = pack.packId;
      }
    }
    return map;
  }, [installedPacks]);

  // Build appId → packName map so each app card can show which pack it came from
  const appPackMap = useMemo(() => {
    const map: Record<string, string> = {};
    for (const pack of installedPacks) {
      for (const appId of pack.appIds ?? []) {
        map[appId] = pack.packName;
      }
    }
    return map;
  }, [installedPacks]);

  // Fetch installed packs on mount (cached copy already painted; this revalidates it).
  useEffect(() => {
    api.getInstalledPacks().then((result) => {
      if (!result.error && result.data) {
        setInstalledPacks(result.data.installations);
        saveUiCache('installed-packs', useAuthStore.getState().user?.id, result.data.installations);
      }
    });
  }, []);

  // Load apps + their form memberships so My Forms can group forms by app (cloud mode
  // only). Shared cached fetch (lib/appGroups): a cached rail renders immediately and
  // this refresh lands silently; only a cache miss shows the skeleton.
  useEffect(() => {
    let cancelled = false;
    (async () => {
      if (storageMode !== 'api') { if (!cancelled) { setAppGroups([]); setAppsLoading(false); } return; }
      const cached = loadAppGroupsCache(user?.id);
      if (!cancelled) {
        if (cached) { setAppGroups(cached); setAppsLoading(false); }
        else setAppsLoading(true);
      }
      try {
        const groups = await fetchAppGroups(user?.id);
        if (!cancelled) setAppGroups(groups);
        // Refresh the layout hints for the next visit (skip on fetch errors so a
        // transient failure doesn't wrongly clear them).
        try {
          localStorage.setItem(`fl-had-apps:${hintUserKey}`, groups.length > 0 ? '1' : '0');
          localStorage.setItem(`fl-app-form-ids:${hintUserKey}`, JSON.stringify(groups.flatMap((g) => g.formIds)));
        } catch { /* storage unavailable — hints are optional */ }
      } catch {
        // Keep whatever is on screen (cached or empty) on a transient failure.
      } finally {
        if (!cancelled) setAppsLoading(false);
      }
    })();
    return () => { cancelled = true; };
  }, [storageMode, user?.id, hintUserKey]);

  // formId → its app, for GROUPING standalone vs in-app forms only. Preview routing does NOT
  // use this map — a form can be in several apps (companion apps), so preview does a fresh
  // per-click context lookup via the shared useFormPreview mechanism below.
  const formToApp = useMemo(() => {
    const map: Record<string, { id: string; name: string; slug: string | null }> = {};
    for (const g of appGroups) for (const fid of g.formIds) map[fid] = { id: g.id, name: g.name, slug: g.slug };
    return map;
  }, [appGroups]);

  // Preview IN CONTEXT, always in a NEW TAB: fresh app-context lookup on click — one published
  // app opens the real app runtime AT that form, several published apps ask which, otherwise
  // (or on fetch failure) the standalone fillable form (?form=1 shows the form even when it has
  // a custom screen — the screen keeps its own preview in the Studio).
  const { openPreview: handlePreview, previewChooser } = useFormPreview();

  // The forms to show in the current view: a drilled-in app's forms, or top-level standalone forms.
  // While apps are still loading at the top level, filter with the membership cached from the last
  // visit so form cards render immediately instead of waiting on the apps fetch (and without
  // briefly listing in-app forms and then filtering them out, which caused a visible jump).
  const viewForms = useMemo(() => {
    if (selectedAppId) {
      const ids = new Set(appGroups.find((g) => g.id === selectedAppId)?.formIds ?? []);
      return forms.filter((f) => ids.has(f.id));
    }
    if (includeApps) return forms;
    if (storageMode === 'api' && appsLoading) return forms.filter((f) => !cachedAppFormIds.has(f.id));
    return forms.filter((f) => !formToApp[f.id]);
  }, [forms, selectedAppId, appGroups, formToApp, storageMode, appsLoading, cachedAppFormIds, includeApps]);

  const selectedApp = selectedAppId ? appGroups.find((g) => g.id === selectedAppId) : null;
  // The grid only waits on the forms themselves — the apps rail loads independently.
  // Once forms have loaded (even if every form belongs to an app, leaving 0 standalone forms),
  // don't keep flashing skeleton placeholders over the standalone section.
  const gridLoading = formsLoading && forms.length === 0;

  // Close dropdown menu on scroll, resize, or Escape to prevent stale positioning. Only a scroll
  // that can move the trigger (the page or an ancestor) makes the position stale; the menu's own
  // overflow scrolling, keyboard focus included, must not close it under the item being chosen.
  useEffect(() => {
    if (!activeMenu) return;
    const close = () => setActiveMenu(null);
    const onScroll = (e: Event) => { if (!isMenuScroll(e)) close(); };
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') setActiveMenu(null); };
    window.addEventListener('scroll', onScroll, true);
    window.addEventListener('resize', close);
    document.addEventListener('keydown', onKey);
    return () => {
      window.removeEventListener('scroll', onScroll, true);
      window.removeEventListener('resize', close);
      document.removeEventListener('keydown', onKey);
    };
  }, [activeMenu]);

  const handleNavigate = useCallback((path: string) => {
    navigate(path, { state: path.startsWith('/builder/') ? builderState : undefined });
  }, [navigate, builderState]);

  const duplicating = useRef(false);
  const handleDuplicate = useCallback(async (id: string) => {
    // The menu used to stay open until the copy was made, and a second click made a second one.
    if (duplicating.current) return;
    duplicating.current = true;
    setActiveMenu(null);
    try {
      const newForm = await duplicateForm(id);
      if (newForm) {
        // duplicateForm() only clones the form row — app membership (app_forms) is a
        // separate relation the backend never copies. Re-attach the copy to the same
        // app it was duplicated from so it doesn't silently fall out into "standalone".
        // Only applies when duplicating from inside a drilled-in app view.
        if (selectedAppId) {
          await addFormToApp(selectedAppId, newForm.id, newForm.title);
        }
        setActiveForm(newForm.id);
        navigate(`/builder/${newForm.id}`);
      }
    } catch (error) {
      logger.error('Failed to duplicate form:', error);
      toast.error('Failed to duplicate form', 'Please try again');
    } finally {
      duplicating.current = false;
    }
  }, [duplicateForm, setActiveForm, navigate, selectedAppId, addFormToApp]);

  const handleMenuToggle = useCallback((id: string, rect: DOMRect) => {
    setActiveMenu({ id, rect });
  }, []);

  const handleMenuClose = useCallback(() => {
    setActiveMenu(null);
  }, []);

  const handleEmbed = useCallback((id: string, title: string, status: Form['status']) => {
    setEmbedModalForm({ id, title, status });
  }, []);

  const handleDelete = useCallback((id: string, title: string) => {
    setDeleteTarget({ id, title });
  }, []);

  // `updateForm` only SCHEDULES a debounced save, so this used to report "Form
  // published." before the server had seen it — a failed save then left the owner
  // believing a link was live when it 404s. Wait for the flush and roll the local status
  // back if the server refused (the builder already does this; the list did not).
  const handleStatusChange = useCallback(async (id: string, status: 'draft' | 'published' | 'archived') => {
    const form = useFormStore.getState().forms.find((f) => f.id === id);
    const previous = form?.status;
    // As in the builder: a link to a form with nothing in it helps nobody.
    if (status === 'published' && form && (hasItsFields(form) ? form.fields.length : form.fieldCount ?? 0) === 0) {
      toast.warning('Add a field first', 'Your form needs at least one field before publishing.');
      return;
    }
    try {
      await updateForm(id, { status });
      const cloud = useFormStore.getState().storageMode === 'api' && !api.isDemoMode();
      if (cloud) {
        const { ok } = await flushFormSaves(id);
        if (!ok) {
          if (previous) useFormStore.getState().setFormLocal(id, { status: previous });
          toast.error('Update failed', 'Could not change the form status — nothing has changed.');
          return;
        }
      }
      const label = status === 'published' ? 'published' : status === 'archived' ? 'archived' : 'moved to draft';
      toast.success('Form updated', `Form ${label}.`);
    } catch (error) {
      logger.error('Failed to update form status:', error);
      if (previous) useFormStore.getState().setFormLocal(id, { status: previous });
      toast.error('Update failed', 'Could not change the form status.');
    }
  }, [updateForm]);

  // Unique installed packs for the pack filter (a pack can be installed more than once).
  const packOptions = useMemo(() => {
    const seen = new Map<string, string>();
    for (const p of installedPacks) if (!seen.has(p.packId)) seen.set(p.packId, p.packName);
    return Array.from(seen, ([id, name]) => ({ id, name }));
  }, [installedPacks]);

  // formId -> title, so an app's member forms can be matched by name even though they're
  // not in `viewForms` at the top level (viewForms only holds standalone forms there).
  const formTitleById = useMemo(() => {
    const map = new Map<string, string>();
    for (const f of forms) map.set(f.id, f.title);
    return map;
  }, [forms]);

  // Per-app titles of its member forms that match the current search query. Lets the Apps
  // rail search reach forms tucked inside an app, not just the app's own name/description —
  // otherwise a form becomes unfindable the moment it's organized into an app. Apps whose own
  // name/description already match are skipped here — showing "found via a form inside" on
  // top of an obvious match would just be noise, and it lets the render loop below reuse this
  // map directly instead of re-deriving the same own-match check per row.
  const appMemberMatches = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    if (!q) return {} as Record<string, string[]>;
    const map: Record<string, string[]> = {};
    for (const g of appGroups) {
      const ownMatch = g.name.toLowerCase().includes(q) || (g.description ?? '').toLowerCase().includes(q);
      if (ownMatch) continue;
      const titles = g.formIds
        .map((id) => formTitleById.get(id))
        .filter((t): t is string => !!t && t.toLowerCase().includes(q));
      if (titles.length > 0) map[g.id] = titles;
    }
    return map;
  }, [appGroups, searchQuery, formTitleById]);

  const appPackIdMap = useMemo(() => {
    const map: Record<string, string> = {};
    for (const pack of installedPacks) {
      for (const appId of pack.appIds ?? []) {
        map[appId] = pack.packId;
      }
    }
    return map;
  }, [installedPacks]);

  // The same search box and pack filter also filter the apps rail.
  const filteredApps = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    return appGroups.filter((g) => {
      if (packFilter === 'none' && appPackIdMap[g.id]) return false;
      if (packFilter !== 'all' && packFilter !== 'none' && appPackIdMap[g.id] !== packFilter) return false;
      if (!q) return true;
      return g.name.toLowerCase().includes(q) || (g.description ?? '').toLowerCase().includes(q) || !!appMemberMatches[g.id];
    });
  }, [appGroups, searchQuery, appMemberMatches, packFilter, appPackIdMap]);

  const compareForms = useCallback((a: Form, b: Form): number => {
    switch (sortBy) {
      case 'name':
        return a.title.localeCompare(b.title);
      case 'responses': {
        const ca = storageMode === 'api' ? (a.responseCount ?? 0) : getResponsesByFormId(a.id).length;
        const cb = storageMode === 'api' ? (b.responseCount ?? 0) : getResponsesByFormId(b.id).length;
        return cb - ca;
      }
      case 'modified':
      default:
        return parseServerDate(b.updatedAt).getTime() - parseServerDate(a.updatedAt).getTime();
    }
  }, [sortBy, storageMode, getResponsesByFormId]);

  const matchesPackFilter = useCallback((form: Form): boolean => {
    if (packFilter === 'all') return true;
    if (packFilter === 'none') return !formPackIdMap[form.id];
    return formPackIdMap[form.id] === packFilter;
  }, [packFilter, formPackIdMap]);

  // A search reaches inside every app, even from a different app's folder.
  // Track the search status separately so clearing it restores the previous tab.
  const query = searchQuery.trim().toLowerCase();
  const currentTab = query ? searchTab : activeTab;
  const filteredForms = useMemo(() => {
    const candidates = query ? forms : viewForms;
    return candidates.filter((form) => matchesPackFilter(form) && (!query
      || (form.title || 'Untitled Form').toLowerCase().includes(query)
      || form.description?.toLowerCase().includes(query))).sort(compareForms);
  }, [forms, viewForms, query, matchesPackFilter, compareForms]);

  const tabs = useMemo(() => [
    // Archiving takes a form out of the way: it has its own tab.
    { value: 'all', label: 'All', forms: filteredForms.filter((f) => f.status !== 'archived') },
    { value: 'published', label: 'Published', forms: filteredForms.filter((f) => f.status === 'published') },
    { value: 'draft', label: 'Drafts', forms: filteredForms.filter((f) => f.status === 'draft') },
    { value: 'archived', label: 'Archived', forms: filteredForms.filter((f) => f.status === 'archived') },
  ], [filteredForms]);
  const results = (tabs.find((tab) => tab.value === currentTab) ?? tabs[0]).forms;

  // Page across groups, so even a one-letter search only mounts one page of
  // cards. Keep standalone results first and every form in a single group.
  const visibleGroups = useMemo(() => {
    if (!query) return [{ app: null, forms: results.slice(0, formLimit) }];
    const groups = new Map<string, { app: { id: string; name: string } | null; forms: Form[] }>();
    groups.set('', { app: null, forms: [] });
    for (const form of results) {
      const app = formToApp[form.id] ?? null;
      const key = app?.id ?? '';
      const group = groups.get(key) ?? { app, forms: [] };
      group.forms.push(form);
      groups.set(key, group);
    }
    let remaining = formLimit;
    const visible = [];
    for (const group of groups.values()) {
      if (!remaining) break;
      if (!group.forms.length) continue;
      const page = group.forms.slice(0, remaining);
      visible.push({ app: group.app, forms: page });
      remaining -= page.length;
    }
    return visible;
  }, [query, results, formLimit, formToApp]);

  function changeQuery(next: string) {
    change({ searchQuery: next, searchTab: next.trim() ? searchTab : 'all', appsExpanded: false });
  }

  function clearQuery() {
    changeQuery('');
    searchInput.current?.focus();
  }

  function selectAppScope(appId: string | null) {
    change({ selectedAppId: appId, activeTab: 'all', searchQuery: '', searchTab: 'all', appsExpanded: false });
  }

  function changeTab(value: string) {
    change(query ? { searchTab: value } : { activeTab: value });
  }

  const showApps = storageMode === 'api' && (!!query || !selectedAppId)
    && ((appsLoading && hadAppsHint) || filteredApps.length > 0);

  const renderAppTile = (g: AppGroup) => {
    const memberMatches = appMemberMatches[g.id];
    const detail = memberMatches?.length
      ? memberMatches[0] + (memberMatches.length > 1 ? ` +${memberMatches.length - 1} more` : '')
      : appPackMap[g.id];
    return (
      <button
        key={g.id}
        type="button"
        title={detail ? `${g.name} · ${detail}` : g.name}
        onClick={() => selectAppScope(g.id)}
        className="group flex min-w-0 cursor-pointer items-center gap-2 rounded-xl border border-gray-200 bg-white p-2.5 text-left transition-colors hover:border-primary-400 focus-visible:ring-2 focus-visible:ring-primary-500 @xl/forms:gap-3 @xl/forms:p-3 dark:border-slate-700/70 dark:bg-slate-900/70 dark:hover:border-primary-400/60"
      >
        <AppIdentityTile
          logoUrl={g.logoUrl}
          icon={g.icon}
          accent={g.accent}
          className="size-8 rounded-lg @xl/forms:size-9"
          iconClassName="size-[18px]"
        />
        <span className="min-w-0 flex-1">
          <span className="line-clamp-2 text-sm font-semibold text-gray-900 [overflow-wrap:anywhere] dark:text-slate-100">{g.name}</span>
          <span className="mt-0.5 flex items-center gap-1.5 text-xs text-gray-600 dark:text-slate-400">
            <span className="shrink-0">{g.formIds.length} form{g.formIds.length === 1 ? '' : 's'}</span>
            {detail && (
              <span className="hidden truncate @xl/forms:block">
                {memberMatches ? <Search className="mr-1 inline size-3" /> : <Package className="mr-1 inline size-3" />}
                {detail}
              </span>
            )}
          </span>
        </span>
        <ChevronRight className="hidden size-4 shrink-0 text-gray-400 group-hover:text-primary-500 @xl/forms:block dark:text-slate-500" />
      </button>
    );
  };

  const renderFormCard = (form: Form) => (
    <FormCard
      key={form.id}
      form={form}
      builderState={builderState}
      responseCount={responseCountOf(form)}
      packName={formPackMap[form.id] ?? null}
      appName={includeApps && !selectedAppId && !query ? formToApp[form.id]?.name : undefined}
      activeMenuId={activeMenu?.id ?? null}
      activeMenuRect={activeMenu?.id === form.id ? activeMenu.rect : null}
      onMenuToggle={handleMenuToggle}
      onMenuClose={handleMenuClose}
      onNavigate={handleNavigate}
      onPreview={handlePreview}
      onRename={openRename}
      onDuplicate={handleDuplicate}
      onEmbed={handleEmbed}
      onDelete={handleDelete}
      onStatusChange={handleStatusChange}
      onConfirmStatus={(id, title, status) => setPendingStatus({ id, title, status })}
    />
  );

  // Render a set of forms in the active view mode. Cards fill the surrounding grid;
  // the list renders as one full-width block inside it (col-span-full), so the tabs'
  // skeleton/empty-state plumbing works unchanged for both modes.
  const renderFormsView = (list: Form[]) =>
    viewMode === 'grid' ? (
      list.map(renderFormCard)
    ) : (
      <div className="col-span-full overflow-hidden rounded-xl border border-gray-200/80 dark:border-slate-700/60 bg-white dark:bg-slate-900/40 divide-y divide-gray-100 dark:divide-slate-800">
        {list.map((form) => (
          <FormListRow
            key={form.id}
            form={form}
            responseCount={responseCountOf(form)}
            packName={formPackMap[form.id] ?? null}
            appName={includeApps && !selectedAppId && !query ? formToApp[form.id]?.name : undefined}
            activeMenuId={activeMenu?.id ?? null}
            activeMenuRect={activeMenu?.id === form.id ? activeMenu.rect : null}
            onMenuToggle={handleMenuToggle}
            onMenuClose={handleMenuClose}
            onNavigate={handleNavigate}
            onPreview={handlePreview}
            onRename={openRename}
            onDuplicate={handleDuplicate}
            onEmbed={handleEmbed}
            onDelete={handleDelete}
            onStatusChange={handleStatusChange}
            onConfirmStatus={(id, title, status) => setPendingStatus({ id, title, status })}
          />
        ))}
      </div>
    );

  const renderLoadingSkeletons = () =>
    viewMode === 'list' ? (
      <div className="col-span-full overflow-hidden rounded-xl border border-gray-200/80 dark:border-slate-700/60 bg-white dark:bg-slate-900/40 divide-y divide-gray-100 dark:divide-slate-800" aria-busy="true">
        {Array.from({ length: 6 }).map((_, i) => (
          <div key={i} className="flex items-center gap-3 px-4 py-3.5 motion-safe:animate-pulse">
            <div className="min-w-0 flex-1 space-y-2">
              <div className="h-4 w-48 rounded bg-gray-200 dark:bg-slate-700" />
              <div className="h-3 w-28 rounded bg-gray-200/80 dark:bg-slate-800" />
            </div>
            <div className="h-5 w-16 rounded-full bg-gray-200 dark:bg-slate-700" />
            <div className="h-8 w-20 rounded-lg bg-gray-200/80 dark:bg-slate-800" />
          </div>
        ))}
      </div>
    ) : (
      Array.from({ length: 6 }).map((_, i) => <FormCardSkeleton key={i} />)
    );

  const formsLoadFailure = (
    <LoadFailure
      title="We couldn't load your forms"
      onRetry={() => { void useFormStore.getState().refreshForms(); }}
    />
  );

  return (
    <div className="min-h-screen">
      <Header
        title="Forms"
        actions={
          // Gated on the header's own width — see the note in FormResponses.
          <div className="flex gap-2">
            <Button variant="outline" size="sm" onClick={() => setShowPackImport(true)} leftIcon={<Package className="h-4 w-4" />} aria-label="Templates" title="Install or manage templates">
              <span className="hidden @2xl/header:inline">Templates</span>
            </Button>
            <Button onClick={selectedAppId ? () => navigate(`/apps/${selectedAppId}/studio/data`) : openNewForm} size="sm" leftIcon={<Plus className="h-4 w-4" />} aria-label={selectedAppId ? 'Add a form in App Studio' : 'New form'} title={selectedAppId ? 'Add a form in App Studio' : 'New form'}>
              <span className="hidden @lg/header:inline">{selectedAppId ? 'Add app form' : 'New form'}</span>
            </Button>
          </div>
        }
      />

      {/* @container/forms: this page is inset by the sidebar (64/256px) and can lose a
          further 384px to the docked chat, so grids and the filter row must respond to
          the space they actually have. Viewport breakpoints expanded them exactly when
          there was no room, and `main` is overflow-x-clip — the controls that fell off
          the right edge simply vanished, with no scrollbar to find them. */}
      {/* The page frame every workspace page has (components/layout/PageBody): the header's gutter. */}
      <div className="@container/forms flex-1 w-full px-4 pb-24 pt-4 sm:px-6">
        {/* Breadcrumb + app actions when drilled into an app */}
        {selectedAppId && (
          <div className="mb-4 flex flex-wrap items-center gap-x-3 gap-y-2">
            <nav className="flex items-center gap-1.5 text-sm min-w-0" aria-label="Breadcrumb">
              <button type="button" onClick={() => selectAppScope(null)} className="text-gray-500 dark:text-slate-400 hover:text-primary-600 dark:hover:text-primary-400 cursor-pointer">Forms</button>
              <ChevronRight className="h-4 w-4 text-gray-300 dark:text-slate-600 shrink-0" />
              <span className="font-medium text-gray-900 dark:text-slate-100 inline-flex items-center gap-1.5 min-w-0">
                <AppIdentityTile
                  logoUrl={selectedApp?.logoUrl}
                  icon={selectedApp?.icon}
                  accent={selectedApp?.accent}
                  className="h-5 w-5 rounded"
                  iconClassName="h-3.5 w-3.5"
                />
                <span className="truncate">{selectedApp?.name ?? 'App'}</span>
              </span>
            </nav>
            <div className="flex items-center gap-2 sm:ml-auto">
              {selectedApp?.slug && (
                <Button
                  variant="outline"
                  size="sm"
                  onClick={() => window.open(`/app/${selectedApp.slug}`, '_blank', 'noopener')}
                  leftIcon={<ExternalLink className="h-4 w-4" />}
                >
                  Open app
                </Button>
              )}
              {selectedAppId && (
                <Button
                  variant="outline"
                  size="sm"
                  onClick={() => navigate(`/apps/${selectedAppId}/settings`)}
                  leftIcon={<Settings className="h-4 w-4" />}
                >
                  Manage
                </Button>
              )}
            </div>
          </div>
        )}

        <div data-bot-showcase="forms-search" className="grid grid-cols-[minmax(0,1fr)_auto] gap-2.5 @4xl/forms:flex @4xl/forms:items-center">
          <div className="min-w-0 @4xl/forms:flex-1">
            <Input
              ref={searchInput}
              placeholder="Forms or apps"
              aria-label="Search forms and apps"
              aria-keyshortcuts="/"
              value={searchQuery}
              onChange={(e) => changeQuery(e.target.value)}
              onKeyDown={(e) => {
                if (e.key === 'Escape' && searchQuery && !e.nativeEvent.isComposing) clearQuery();
              }}
              leftIcon={<Search className="size-4" />}
              rightElement={searchQuery ? (
                <button type="button" aria-label="Clear search" onClick={clearQuery} className="-mr-2 grid size-11 cursor-pointer place-items-center rounded-lg text-gray-600 hover:text-primary-700 dark:text-slate-400 dark:hover:text-primary-300">
                  <X className="size-4" />
                </button>
              ) : <kbd aria-hidden="true" className="hidden rounded border border-slate-200 px-1.5 py-0.5 text-xs text-slate-500 sm:inline dark:border-slate-700 dark:text-slate-400">/</kbd>}
              className={cn('h-11 min-w-0 text-base placeholder:text-gray-500 @xl/forms:text-sm dark:placeholder:text-slate-400', !searchQuery && 'max-sm:pr-2')}
            />
          </div>
          <div role="group" aria-label="View mode" className="flex h-11 shrink-0 rounded-lg border border-gray-300 bg-white p-0.5 @4xl/forms:order-last dark:border-slate-700 dark:bg-slate-900/60">
            {(['grid', 'list'] as const).map((mode) => {
              const Icon = mode === 'grid' ? LayoutGrid : List;
              const label = mode === 'grid' ? 'Card view' : 'List view';
              return (
                <button
                  key={mode}
                  type="button"
                  onClick={() => changeViewMode(mode)}
                  aria-pressed={viewMode === mode}
                  aria-label={label}
                  title={label}
                  className="grid w-10 cursor-pointer place-items-center rounded-md text-gray-500 hover:text-gray-900 aria-pressed:bg-primary-50 aria-pressed:text-primary-700 dark:text-slate-400 dark:hover:text-white dark:aria-pressed:bg-primary-400/15 dark:aria-pressed:text-primary-300"
                >
                  <Icon className="size-4" aria-hidden="true" />
                </button>
              );
            })}
          </div>
          <div className="col-span-full flex min-w-0 gap-2.5 @4xl/forms:max-w-[50%]">
            <select
              value={sortBy}
              onChange={(e) => change({ sortBy: e.target.value })}
              aria-label="Sort forms by"
              className="h-11 min-w-0 flex-1 cursor-pointer rounded-lg border border-gray-300 bg-white px-2 text-sm text-gray-700 hover:border-gray-400 @xl/forms:px-3 @4xl/forms:flex-none dark:border-slate-700 dark:bg-slate-900/60 dark:text-slate-300"
            >
              <option value="modified">Last modified</option>
              <option value="name">Name A–Z</option>
              <option value="responses">Most responses</option>
            </select>
            {packOptions.length > 0 && (
              <select
                value={packFilter}
                onChange={(e) => change({ packFilter: e.target.value, appsExpanded: false })}
                aria-label="Filter forms by template"
                className="h-11 min-w-0 flex-1 cursor-pointer rounded-lg border border-gray-300 bg-white px-2 text-sm text-gray-700 hover:border-gray-400 @xl/forms:px-3 @4xl/forms:w-56 @4xl/forms:flex-initial dark:border-slate-700 dark:bg-slate-900/60 dark:text-slate-300"
              >
                <option value="all">All templates</option>
                {packOptions.map((p) => (
                  <option key={p.id} value={p.id}>{p.name}</option>
                ))}
                <option value="none">Not from a template</option>
              </select>
            )}
          </div>
        </div>

        {showApps && (
          <section aria-labelledby="forms-apps-heading" className="mt-4">
            <div className="mb-1.5 flex min-h-10 items-center justify-between gap-2">
              <h2 id="forms-apps-heading" className="flex items-center gap-2 text-base font-semibold text-gray-900 dark:text-white">
                {query ? 'Matching apps' : 'Apps'}
                {appsLoading ? <Loader2 className="size-4 animate-spin" /> : <TabCount n={filteredApps.length} />}
              </h2>
              {filteredApps.length > APP_PREVIEW_COUNT && (
                <button
                  type="button"
                  onClick={() => change({ appsExpanded: !appsExpanded, formLimit })}
                  aria-expanded={appsExpanded}
                  aria-controls="forms-apps-grid"
                  className="flex min-h-10 cursor-pointer items-center gap-1 rounded-lg text-sm font-medium text-primary-700 hover:underline dark:text-primary-400"
                >
                  {appsExpanded ? 'Show fewer apps' : `Show all ${filteredApps.length} apps`}
                  <ChevronDown aria-hidden="true" className={`size-4 ${appsExpanded ? 'rotate-180' : ''}`} />
                </button>
              )}
            </div>
            <div id="forms-apps-grid" className={APP_GRID} aria-busy={appsLoading}>
              {appsLoading
                ? Array.from({ length: APP_PREVIEW_COUNT }, (_, i) => <Skeleton key={i} className="h-16 rounded-xl" />)
                : (appsExpanded ? filteredApps : filteredApps.slice(0, APP_PREVIEW_COUNT)).map(renderAppTile)}
            </div>
          </section>
        )}

        <div className="mt-4 mb-1 flex min-h-10 flex-wrap items-center justify-between gap-x-3 gap-y-1" data-bot-showcase="forms-filter">
          <h2 className="mr-auto flex items-center gap-2 text-base font-semibold text-gray-900 dark:text-white" aria-live="polite">
            {query ? 'Matching forms' : selectedAppId ? 'App forms' : appGroups.length ? includeApps ? 'All forms' : 'Standalone forms' : 'Your forms'}
            <TabCount n={tabs[0].forms.length} />
          </h2>
          {!query && !selectedAppId && appGroups.length > 0 && (
            <label className="inline-flex min-h-10 cursor-pointer items-center gap-2 text-sm font-medium text-slate-700 dark:text-slate-300">
              <input type="checkbox" className="size-4 accent-primary-600" checked={includeApps}
                onChange={event => change({ includeApps: event.target.checked, appsExpanded: false })} />
              Include app forms
            </label>
          )}
          {(query || packFilter !== 'all' || currentTab !== 'all') && (
            <button
              type="button"
              onClick={() => { change({ activeTab: 'all', searchTab: 'all', searchQuery: '', packFilter: 'all', appsExpanded: false }); searchInput.current?.focus(); }}
              className="inline-flex min-h-10 shrink-0 cursor-pointer items-center gap-1 rounded-md text-sm font-medium text-primary-700 hover:underline dark:text-primary-400"
            >
              <X className="size-3.5" aria-hidden="true" /> Reset filters
            </button>
          )}
        </div>
        <Tabs value={currentTab} onValueChange={changeTab}>
          <TabsList aria-label="Filter forms by status" variant="underline" className="mb-4">
            {tabs.map((tab) => (
              <TabsTrigger
                key={tab.value}
                value={tab.value}
                variant="underline"
                className="inline-flex min-h-11 flex-1 flex-col items-center justify-center gap-1 px-1 py-2 text-xs focus-visible:ring-inset @md/forms:flex-none @md/forms:flex-row @md/forms:gap-2 @md/forms:px-4 @md/forms:text-sm dark:text-slate-400 dark:aria-selected:text-primary-400"
              >
                {tab.label} <TabCount n={tab.forms.length} />
              </TabsTrigger>
            ))}
          </TabsList>

          <TabsContent value={currentTab}>
            {results.length === 0 ? (
              gridLoading || (query && appsLoading) ? (
                <div className={FORM_GRID} aria-busy="true">{renderLoadingSkeletons()}</div>
              ) : formsFailed ? formsLoadFailure : currentTab !== 'all' && filteredForms.length ? (
                <EmptyState
                  icon={currentTab === 'draft' ? FileText : currentTab === 'archived' ? Archive : Globe}
                  title={currentTab === 'draft' ? 'No drafts' : `No ${currentTab} forms`}
                  description="Choose another status to see the other forms in this view."
                  action={<Button variant="outline" onClick={() => changeTab('all')}>Show all statuses</Button>}
                  className={EMPTY_SHELL_CLASS}
                />
              ) : currentTab === 'all' && filteredForms.length ? (
                <EmptyState
                  icon={Archive}
                  title={query ? 'Only archived forms match' : 'Every form here is archived'}
                  description="Archived forms are kept in their own tab, with their responses."
                  action={<Button variant="outline" onClick={() => changeTab('archived')}>Show archived forms</Button>}
                  className={EMPTY_SHELL_CLASS}
                />
              ) : query || packFilter !== 'all' ? (
                <EmptyState
                  icon={Search}
                  title={query ? `No forms match “${searchQuery.trim()}”` : 'No forms match your filters'}
                  description={packFilter !== 'all'
                    ? 'Try searching across all templates.'
                    : showApps ? 'Open a matching app above to browse its forms, or try a different search.'
                    : 'Search by form name or description across your workspace.'}
                  className={`${EMPTY_SHELL_CLASS} [overflow-wrap:anywhere]`}
                  action={packFilter !== 'all'
                    ? <Button variant="outline" onClick={() => change({ packFilter: 'all' })}>Search all templates</Button>
                    : <Button variant="outline" onClick={clearQuery}>Back to forms</Button>}
                />
              ) : selectedApp ? (
                <EmptyState
                  icon={Inbox}
                  title="This app has no forms yet"
                  description={`Choose which forms belong to ${selectedApp.name}.`}
                  className={EMPTY_SHELL_CLASS}
                  action={<Button onClick={() => navigate(`/apps/${selectedApp.id}/forms`)}>Manage app forms</Button>}
                />
              ) : (
                <EmptyState
                  icon={Inbox}
                  title={forms.length ? 'No standalone forms' : 'No forms yet'}
                  description={forms.length ? 'Open an app above to see its forms, or create a standalone form here.' : 'Create your first form from scratch, or start with a template.'}
                  className={EMPTY_SHELL_CLASS}
                  action={
                    <div className="flex flex-wrap items-center justify-center gap-2">
                      <Button onClick={openNewForm} leftIcon={<Plus className="h-4 w-4" />}>
                        Create Form
                      </Button>
                      <Button variant="outline" onClick={() => setShowPackImport(true)} leftIcon={<Package className="h-4 w-4" />}>
                        Browse templates
                      </Button>
                    </div>
                  }
                />
              )
            ) : (
              visibleGroups.map((group) => (
                <div key={group.app?.id ?? 'standalone'} className="mb-5">
                  {query && appGroups.length > 0 && (
                    <h3 className="mb-2 flex items-center gap-2 text-sm font-semibold text-gray-600 dark:text-slate-300">
                      {group.app ? <><Boxes className="size-4" />{group.app.name}</> : 'Standalone forms'}
                    </h3>
                  )}
                  <div className={FORM_GRID}>
                    {renderFormsView(group.forms)}
                  </div>
                </div>
              ))
            )}
            <ShowMore shown={Math.min(formLimit, results.length)} total={results.length} onShowMore={() => change({ formLimit: formLimit + FORMS_PAGE })} noun="forms" />
          </TabsContent>
        </Tabs>
      </div>

      {/* Embed Modal */}
      <Modal isOpen={!!renameTarget} onClose={() => { if (!renameLock.current) setRenameTarget(null); }} title="Rename form" description="This updates the form name wherever it is used. App-specific display labels stay the same." size="sm" footer={
        <div className="flex justify-end gap-3">
          <Button variant="outline" disabled={renaming} onClick={() => setRenameTarget(null)}>Cancel</Button>
          <Button isLoading={renaming} disabled={renaming} onClick={() => void saveRename()}>Save name</Button>
        </div>
      }>
        <form className="space-y-3 p-4 sm:p-6" onSubmit={(event) => { event.preventDefault(); void saveRename(); }}>
          <Input label="Form name" value={renameTitle} onChange={event => setRenameTitle(event.target.value)} onFocus={event => event.target.select()} maxLength={120} placeholder="Untitled Form" disabled={renaming} />
          <p className="text-sm text-gray-500 dark:text-slate-400">An empty name will be saved as Untitled Form.</p>
          {renameError && <p role="alert" className="text-sm text-red-600 dark:text-red-400">{renameError}</p>}
        </form>
      </Modal>
      {embedModalForm && (
        <EmbedModal
          isOpen={true}
          onClose={() => setEmbedModalForm(null)}
          formId={embedModalForm.id}
          formTitle={embedModalForm.title}
          formStatus={embedModalForm.status}
        />
      )}

      {/* Pack Import Modal */}
      <PackImportModal
        isOpen={showPackImport}
        onClose={() => setShowPackImport(false)}
      />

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
        title="Delete Form"
        message={storageMode === 'api' && !api.isDemoMode()
          ? `Delete "${deleteTarget?.title || 'this form'}"? It will move to the recycle bin, where you can restore it (responses included) for 30 days.`
          : `Are you sure you want to delete "${deleteTarget?.title || 'this form'}"? This action cannot be undone and all responses will be lost.`}
        confirmLabel="Delete"
        variant="danger"
      />

      {/* Taking a form offline — consequence first, in the owner's terms. */}
      <ConfirmDialog
        isOpen={!!pendingStatus}
        onClose={() => setPendingStatus(null)}
        onConfirm={() => {
          if (pendingStatus) {
            void handleStatusChange(pendingStatus.id, pendingStatus.status);
            setPendingStatus(null);
          }
        }}
        title={pendingStatus?.status === 'archived' ? 'Archive this form?' : 'Take this form offline?'}
        message={
          pendingStatus?.status === 'archived'
            ? `Anyone opening the link or embed for "${pendingStatus?.title}" will see that it isn't available, and it moves out of your main list. Responses already collected are kept, and you can restore it at any time.`
            : `Anyone opening the link or embed for "${pendingStatus?.title}" will see that it isn't available until you publish it again. Responses already collected are kept.`
        }
        confirmLabel={pendingStatus?.status === 'archived' ? 'Archive' : 'Unpublish'}
      />

      {/* Preview chooser — shown when a form is published in 2+ apps */}
      {previewChooser}

      {newFormPicker}
    </div>
  );
}
