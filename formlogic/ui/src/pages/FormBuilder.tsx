import { useEffect, useLayoutEffect, useState, useMemo, useCallback, useRef, type KeyboardEvent as ReactKeyboardEvent, type ReactNode } from 'react';
import { useParams, useNavigate, useSearchParams } from 'react-router-dom';
import {
  ArrowLeft,
  ChevronDown,
  Eye,
  EyeOff,
  FileQuestion,
  Settings,
  Plus,
  Code2,
  Share2,
  Package,
  Sparkles,
  Palette,
  Keyboard,
  History,
  MoreVertical,
  AlertTriangle,
  Check,
  Loader2,
  Save,
  Rocket,
  X,
  SlidersHorizontal,
  Undo2,
  Redo2,
  MonitorPlay,
  LayoutDashboard,
  Workflow,
  Lock,
  Mail,
  Type,
  CircleDot,
  Database,
  type LucideIcon,
} from 'lucide-react';
import {
  DndContext,
  closestCenter,
  KeyboardSensor,
  PointerSensor,
  useSensor,
  useSensors,
  type DragEndEvent,
} from '@dnd-kit/core';
import {
  arrayMove,
  SortableContext,
  sortableKeyboardCoordinates,
  verticalListSortingStrategy,
} from '@dnd-kit/sortable';
import { cn } from '../lib/utils';
import { Button } from '../components/ui/Button';
import { LoadFailure } from '../components/ui/LoadFailure';
import { EmptyState } from '../components/ui/EmptyState';
import { ConfirmDialog } from '../components/ui/ConfirmDialog';
import { DeleteFieldDialog } from '../components/builder/DeleteFieldDialog';
import { IconPicker } from '../components/ui/IconPicker';
import { ThemeToggle } from '../components/ui/ThemeToggle';
import { BotGuideToggle } from '../components/guide/BotGuideToggle';
import { BottomSheet } from '../components/ui/BottomSheet';
import { ScriptEditor, FieldPalette, SortableFieldCard, FieldSettingsPanel, FormFlowsPanel, useFormPreview } from '../components/builder';
import { EmbedModal } from '../components/builder/EmbedModal';
import { useAdminActing, useResourcePaths } from '../components/admin/AdminActingContext';
import { useReturnTo } from '../hooks/useReturnTo';
import { ScreenModal } from '../components/custom-screen/ScreenModal';
import { ThemeEditor } from '../components/builder/ThemeEditor';
import { PublishPackDialog } from '../components/builder/PublishPackDialog';
import { api, type PackData } from '../lib/api';
import { useAuthStore } from '../stores/authStore';
import { SoftnExportPanel } from '../components/studio/SoftnExportPanel';
import { FormSettingsModal } from '../components/builder/FormSettingsPanel';
import { FormVersionHistory } from '../components/builder/FormVersionHistory';
import { KeyboardShortcutsHelp } from '../components/builder/KeyboardShortcutsHelp';
import { resolveBuilderChrome, type BuilderChromeTier } from '../components/builder/builderChrome';
import { BUILDER_FLOWS_W, BUILDER_SETTINGS_W, resolveBuilderLayout, sameResolvedBuilderLayout, type ResolvedBuilderLayout } from '../components/builder/builderLayout';
import { FORM_SUBMITTED_EVENT } from '../components/builder/formFlowBindingsSerialize';
import { demoApplyFormBindingOverlay, isDemoLocalId } from '../lib/demoLocal';
import { flushDebouncedSave, flushFormSaves, discardPendingFormSaves, hasItsFields, markFormSaved, useFormStore } from '../stores/formStore';
import { useVaultStore } from '../stores/vaultStore';
import { VaultUnlockDialog } from '../components/vault/VaultUnlockDialog';
import { useKeyboardShortcuts, type KeyboardShortcut } from '../hooks/useKeyboardShortcuts';
import { usePersistentBoolean } from '../hooks/usePersistentBoolean';
import { toast } from '../stores/toastStore';
import { useDocumentTitle } from '../hooks/useDocumentTitle';
import { useUIStore } from '../stores/uiStore';
import { SiteChatWidget } from '../components/chat/SiteChatWidget';
import { useChatDockOffset } from '../components/chat/useChatDockOffset';
import { FIELD_TYPE_INFO, type FormField, type FieldType, type CustomScreen } from '../types/form';
import { publicUnfillableFieldLabels } from '../lib/publicForm';

type ModalType = 'script' | 'embed' | 'ai' | 'theme' | 'settings' | 'shortcuts' | 'versions' | 'publishPack' | 'screen' | 'softn' | null;

const firstQuestions = [
  { type: 'short_text', icon: Type, label: 'Short text' },
  { type: 'email', icon: Mail, label: 'Email address' },
  { type: 'multiple_choice', icon: CircleDot, label: 'Multiple choice' },
] as const;

/**
 * Serialize the current form into a single-form PackData so it can be published to the
 * marketplace via PublishPackDialog — resolving the "no way to author a pack from your own
 * forms" gap. Per-form notification recipients are stripped so they aren't shared.
 *
 * Parity with the app exporter (PackService::exportApp): carries the form's customScreen, and strips
 * a linked_record's targetFormId — a single-form pack has no in-pack target, so keeping the real id
 * would leak a form UUID and create a dangling import.
 */
function buildFormPack(
  form: { title?: string; description?: string; icon?: string; settings?: unknown; theme?: unknown; logicScript?: string; customScreen?: CustomScreen; fields?: FormField[] },
  author: string,
): PackData {
  const slug = (form.title || 'form').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '') || 'form';
  const settings: Record<string, unknown> = { ...((form.settings as Record<string, unknown>) || {}) };
  delete settings.notifications;
  return {
    formatVersion: 1,
    packMeta: {
      name: form.title || 'Untitled Form',
      description: form.description || '',
      version: '1.0.0',
      author: author || 'Unknown',
      tags: [],
    },
    forms: [{
      packFormId: slug,
      title: form.title || 'Untitled Form',
      description: form.description || '',
      icon: form.icon,
      settings,
      theme: { ...((form.theme as Record<string, unknown>) || {}) },
      logicScript: form.logicScript || undefined,
      customScreen: form.customScreen?.enabled ? form.customScreen : undefined,
      fields: (form.fields || []).map((f) => {
        let properties = (f.properties || {}) as Record<string, unknown>;
        if (f.type === 'linked_record' && 'targetFormId' in properties) {
          properties = { ...properties };
          delete properties.targetFormId;
        }
        return {
          id: f.id,
          type: f.type,
          label: f.label,
          description: f.description,
          placeholder: f.placeholder,
          required: !!f.required,
          properties,
          conditionalLogic: f.conditionalLogic,
          validation: f.validation,
        };
      }),
    }],
    apps: [],
  };
}

interface BuilderHeaderAction {
  id: string;
  label: string;
  title?: string;
  icon: LucideIcon;
  onSelect: () => void;
  badgeDot?: boolean;
  countBadge?: number;
  disabled?: boolean;
  domId?: string;
  /** A control that opens and closes a panel says which state it is in. */
  pressed?: boolean;
}

// The bar's labels give way one group at a time as the bar narrows: first how the form looks,
// then how it behaves, then what happens to it, and Publish last. The widths are the bar's own
// (`@container/bar`), not the window's: a docked chat takes 384 px of the window, and a window
// query would show the labels exactly when the bar has least room. Leave space for the
// editable title and the guided tour even on a small laptop.
const BAR_LABEL = {
  look: 'hidden @[91rem]/bar:inline',
  behave: 'hidden @[80rem]/bar:inline',
  act: 'hidden @[70rem]/bar:inline',
  publish: 'hidden @[61rem]/bar:inline',
} as const;

function FieldNavigator({ fields, onJump }: { fields: FormField[]; onJump: (id: string) => void }) {
  const count = fields.length + (fields.length === 1 ? ' field' : ' fields');
  if (fields.length < 2) return <span className="whitespace-nowrap text-xs text-gray-500 dark:text-slate-400">{count}</span>;
  return (
    <label title="Jump to field" className="relative flex h-11 min-w-0 items-center justify-center gap-1 rounded-lg px-1.5 text-xs font-medium whitespace-nowrap text-slate-700 hover:bg-slate-100 focus-within:ring-2 focus-within:ring-primary-500 md:h-8 dark:text-slate-200 dark:hover:bg-slate-800">
      <span aria-hidden="true">{count}</span>
      <ChevronDown aria-hidden="true" className="size-3.5 shrink-0" />
      <select
        aria-label="Jump to field"
        value=""
        className="absolute inset-0 h-full w-full cursor-pointer text-base opacity-0 dark:bg-slate-900"
        onChange={e => onJump(e.target.value)}
      >
        <option value="" disabled>Jump to field</option>
        {fields.map((field, i) => (
          <option key={field.id} value={field.id}>{i + 1}. {field.label || FIELD_TYPE_INFO[field.type]?.label || 'Untitled field'}</option>
        ))}
      </select>
    </label>
  );
}

/** Controls that belong together, drawn as one piece of the bar. */
function BuilderToolbarGroup({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div
      role="group"
      aria-label={label}
      className="flex flex-none items-center gap-0.5 whitespace-nowrap rounded-xl border border-gray-200 bg-white p-0.5 dark:border-slate-700/80 dark:bg-slate-900/60 max-sm:border-0 max-sm:bg-transparent max-sm:p-0 dark:max-sm:bg-transparent"
    >
      {children}
    </div>
  );
}

/** The head of a side panel: one line, the same height as the canvas's own bar beside it. */
function BuilderDockHeader({ title, note, closeLabel, onClose }: { title: string; note?: string; closeLabel: string; onClose: () => void }) {
  return (
    <div className="flex h-11 flex-none items-center justify-between gap-2 border-b border-gray-200 pl-4 pr-1.5 dark:border-slate-800">
      <h2 className="min-w-0 truncate text-sm font-semibold text-gray-900 dark:text-white">
        {title}
        {note && <span className="ml-2 font-normal text-gray-500 dark:text-slate-400">{note}</span>}
      </h2>
      <button
        type="button"
        onClick={onClose}
        className="hidden h-8 w-8 flex-none cursor-pointer items-center justify-center rounded-lg text-gray-400 transition-colors hover:bg-gray-100 hover:text-gray-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 dark:hover:bg-slate-800 dark:hover:text-slate-300 md:inline-flex"
        aria-label={closeLabel}
        title="Collapse"
      >
        <X className="h-4 w-4" />
      </button>
    </div>
  );
}

function BuilderSaveIndicator({
  isSaving,
  hasSaveError,
  onRetry,
  storageMode,
  browserLocal,
  compact = false,
}: {
  isSaving: boolean;
  hasSaveError: boolean;
  onRetry: () => void;
  storageMode: string;
  browserLocal?: boolean;
  compact?: boolean;
}) {
  const savedToCloud = storageMode === 'api' && !browserLocal;
  // Failure outranks everything (FL-SAVE-001): after a failed sync the indicator must NOT
  // drift back to 'Saved to cloud' — it stays 'Not saved' (clickable retry) until a save of
  // the failed slice actually succeeds.
  const label = hasSaveError && !isSaving
    ? 'Not saved — click to retry'
    : isSaving
      ? browserLocal ? 'Saving in browser' : 'Saving'
      : browserLocal
        ? 'Saved in browser'
        : savedToCloud
          ? 'Saved to cloud'
          : 'Saved locally';
  // The floppy disk IS the save glyph (user request) — the title still says where it went.
  const icon = hasSaveError && !isSaving
    ? <AlertTriangle className="h-3 w-3" />
    : isSaving
      ? <Loader2 className="h-3 w-3 animate-spin" />
      : (
        <>
          <Save className="h-3 w-3" />
          <Check className="h-3 w-3" />
        </>
      );

  if (hasSaveError && !isSaving) {
    return (
      <button
        type="button"
        onClick={onRetry}
        aria-label={label}
        title={label}
        className={
          compact
            ? 'flex h-8 w-8 flex-none cursor-pointer items-center justify-center text-red-500 hover:text-red-600 dark:text-red-400 dark:hover:text-red-300'
            : 'flex flex-none cursor-pointer items-center gap-1 text-xs font-medium text-red-500 hover:text-red-600 dark:text-red-400 dark:hover:text-red-300 max-sm:min-h-11'
        }
      >
        {icon}
        {!compact && <span>Not saved — retry</span>}
      </button>
    );
  }

  if (compact) {
    return (
      <span
        role="status"
        aria-live="polite"
        aria-label={label}
        title={label}
        className="flex h-8 w-8 flex-none items-center justify-center gap-0.5 text-gray-400 dark:text-slate-500"
      >
        {icon}
      </span>
    );
  }

  return (
    <span role="status" aria-live="polite" aria-label={label} title={label} className="flex flex-none items-center gap-1 text-xs text-gray-500 dark:text-slate-400">
      {icon}
      {isSaving && <span>Saving</span>}
    </span>
  );
}

function BuilderHeaderButton({
  action,
  labelClass,
}: {
  action: BuilderHeaderAction;
  /** When the label shows: one of BAR_LABEL. The icon, the dot and the count always show. */
  labelClass: string;
}) {
  const Icon = action.icon;
  return (
    <Button
      id={action.domId}
      variant="ghost"
      size="sm"
      onClick={action.onSelect}
      disabled={action.disabled}
      title={action.title ?? action.label}
      // The descriptive title IS the accessible name (pre-redesign behavior — e2e and SR
      // users rely on names like "Backend Logic Script", not the short visual label).
      aria-label={action.title ?? action.label}
      aria-pressed={action.pressed}
      className={cn(
        'whitespace-nowrap px-2.5 focus-visible:ring-offset-0',
        action.pressed && 'bg-primary-50 text-primary-700 hover:bg-primary-100 hover:text-primary-800 dark:bg-primary-500/15 dark:text-primary-300 dark:hover:bg-primary-500/20 dark:hover:text-primary-200',
      )}
    >
      <Icon className="h-4 w-4" />
      <span className={labelClass}>{action.label}</span>
      {action.badgeDot && <span className="h-2 w-2 rounded-full bg-green-500" aria-label="Configured" />}
      {typeof action.countBadge === 'number' && (
        <span className="min-w-[1.1rem] rounded-full bg-primary-100 px-1.5 py-0.5 text-center text-[10px] font-semibold tabular-nums text-primary-700 dark:bg-primary-500/20 dark:text-primary-200">
          {action.countBadge}
        </span>
      )}
    </Button>
  );
}

const BUILDER_BELOW_MD_QUERY = '(max-width: 767.98px)';

function mediaMatches(query: string, fallback: boolean): boolean {
  if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') return fallback;
  return window.matchMedia(query).matches;
}

async function countFlowBindingsForForm(formId: string): Promise<number> {
  const demoMode = api.isDemoMode();
  const [workspaceRes, contextsRes] = await Promise.all([
    api.listFormFlowBindings(formId),
    api.getFormAppContexts(formId),
  ]);
  const serverWorkspaceBindings = workspaceRes.data?.bindings.filter((binding) => binding.event === FORM_SUBMITTED_EVENT) ?? [];
  const workspaceBindings = demoMode
    ? await demoApplyFormBindingOverlay(formId, serverWorkspaceBindings)
    : serverWorkspaceBindings;
  const workspaceCount = workspaceBindings.length;
  const contexts = contextsRes.data?.contexts ?? [];
  const appCounts = await Promise.all(contexts.map(async (context) => {
    const res = await api.listFlowBindings(context.appId);
    return res.data?.bindings.filter((binding) => (
      binding.event === FORM_SUBMITTED_EVENT && binding.formId === formId
    )).length ?? 0;
  }));
  return workspaceCount + appCounts.reduce((sum, count) => sum + count, 0);
}

// Main Form Builder Component
export default function FormBuilder() {
  const { formId } = useParams<{ formId: string }>();
  const browserLocalForm = isDemoLocalId(formId);
  const navigate = useNavigate();
  // Platform-admin acting mode (editing another user's form): links stay under
  // /admin/..., and owner-identity surfaces (publish-as-pack) are hidden.
  const acting = useAdminActing();
  const paths = useResourcePaths();
  // Origin-relative Back: opened from the App Studio (or another surface that
  // passed returnTo) the header's back arrow returns there, not to /forms.
  const backTo = useReturnTo(paths.formsHome());
  const [searchParams, setSearchParams] = useSearchParams();
  const [activeModal, setActiveModal] = useState<ModalType>(null);
  // Snapshot of the form serialized to a pack, captured when "Publish as pack" opens (so
  // it stays stable while the publish dialog is open rather than rebuilding on each edit).
  const [packToPublish, setPackToPublish] = useState<PackData | null>(null);
  const authorName = useAuthStore((s) => s.user?.name) || 'Unknown';
  const [showOverflowMenu, setShowOverflowMenu] = useState(false);
  const [pendingDeleteId, setPendingDeleteId] = useState<string | null>(null);
  // Response-data count for the field pending deletion (null while loading):
  // >0 swaps the plain confirm for the keep-data / delete-data choice.
  const [deleteUsage, setDeleteUsage] = useState<{ key: string; count: number } | null>(null);
  const [purgingField, setPurgingField] = useState(false);
  const [confirmUnpublish, setConfirmUnpublish] = useState(false);
  const [unpublishing, setUnpublishing] = useState(false);
  const headerRef = useRef<HTMLElement | null>(null);
  const headerWidthRef = useRef<number | null>(null);
  const [builderChrome, setBuilderChrome] = useState<BuilderChromeTier>(() => resolveBuilderChrome(null));
  const builderChromeRef = useRef(builderChrome);
  const overflowMenuRef = useRef<HTMLDivElement>(null);
  const overflowButtonRef = useRef<HTMLButtonElement>(null);
  // Toolbar dock toggles — focus returns here when a panel is collapsed via its X,
  // so keyboard/SR users land on the control that reopens it.
  const addFieldToggleRef = useRef<HTMLButtonElement>(null);
  const settingsToggleRef = useRef<HTMLButtonElement>(null);
  // User dock preferences are persisted, then layered under measured-width forced
  // states by resolveBuilderLayout. Collapsing a dock changes preference; resize
  // pressure only changes the derived layout tier.
  const [paletteOpenPref, setPaletteOpenPref] = usePersistentBoolean('builder.paletteOpen', true);
  const [settingsCollapsed, setSettingsCollapsed] = usePersistentBoolean('builder.settingsCollapsed', false);
  const [paletteSheetOpen, setPaletteSheetOpen] = useState(false);
  const [flowsOpen, setFlowsOpen] = useState(false);
  const [flowBindingCount, setFlowBindingCount] = useState(0);
  const builderBodyRef = useRef<HTMLDivElement | null>(null);
  const builderWidthRef = useRef<number | null>(null);
  const builderLayoutObserverRef = useRef<ResizeObserver | null>(null);
  const [belowMd, setBelowMd] = useState(() => mediaMatches(BUILDER_BELOW_MD_QUERY, false));
  const [builderLayout, setBuilderLayout] = useState<ResolvedBuilderLayout>(() => resolveBuilderLayout({
    builderWidth: null,
    belowMd: mediaMatches(BUILDER_BELOW_MD_QUERY, false),
    paletteOpenPref,
    settingsWanted: false,
  }));
  const builderLayoutRef = useRef(builderLayout);

  const {
    getForm,
    loadFullForm,
    updateForm,
    addField,
    updateField,
    deleteField,
    reorderFields,
    selectedFieldId,
    setSelectedField,
    setActiveForm,
    duplicateField,
    undoFields,
    redoFields,
  } = useFormStore();
  const isSaving = useFormStore((s) => formId ? !!s.savingFormIds[formId] : false);
  const hasSaveError = useFormStore((s) => (formId ? (s.saveErrors[formId]?.length ?? 0) > 0 : false));
  const storageMode = useFormStore((s) => s.storageMode);
  const retrySaves = useCallback(() => {
    if (!formId) return;
    void flushFormSaves(formId).then(({ ok }) => {
      if (ok) {
        toast.success('Saved', browserLocalForm || storageMode === 'local' ? 'All changes are saved in this browser.' : 'All changes are on the server now.');
      } else {
        toast.error('Still not saved', 'Check your connection and try again.');
      }
    });
  }, [browserLocalForm, formId, storageMode]);
  // FL-SAVE-001: edits sync on a debounce, so closing/reloading the tab inside that window
  // (or with a failed save outstanding) silently discards them - warn before unload.
  useEffect(() => {
    if (!isSaving && !hasSaveError) return;
    const warn = (e: BeforeUnloadEvent) => {
      e.preventDefault();
      e.returnValue = '';
    };
    window.addEventListener('beforeunload', warn);
    return () => window.removeEventListener('beforeunload', warn);
  }, [isSaving, hasSaveError]);
  // Subscribe to this form's history so the undo/redo buttons re-render as it changes.
  const fieldHistory = useFormStore((s) => (formId ? s.fieldHistory[formId] : undefined));
  const canUndo = (fieldHistory?.past.length ?? 0) > 0;
  const canRedo = (fieldHistory?.future.length ?? 0) > 0;

  const { setIsMobile } = useUIStore();
  const isMobile = belowMd;

  // Keep isMobile in sync with the same below-md media query the measured layout uses.
  useEffect(() => {
    if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') return undefined;
    const query = window.matchMedia(BUILDER_BELOW_MD_QUERY);
    const apply = () => {
      const next = query.matches;
      setBelowMd((current) => (current === next ? current : next));
      setIsMobile(next);
    };
    void (async () => {
      await Promise.resolve();
      apply();
    })();
    query.addEventListener('change', apply);
    return () => query.removeEventListener('change', apply);
  }, [setIsMobile]);

  const applyBuilderChrome = useCallback((width: number | null = headerWidthRef.current) => {
    const next = resolveBuilderChrome(width);
    if (builderChromeRef.current === next) return;
    builderChromeRef.current = next;
    setBuilderChrome(next);
  }, []);

  // Attach the observer via a CALLBACK ref, not a mount effect: the `if (!form)` loader renders
  // before the header exists, so a mount-time effect sees a null ref and never observes — the
  // chrome tier would freeze at its initial window-width guess (user-reported).
  const chromeObserverRef = useRef<ResizeObserver | null>(null);
  const observeHeader = useCallback((el: HTMLElement | null) => {
    chromeObserverRef.current?.disconnect();
    chromeObserverRef.current = null;
    headerRef.current = el;
    if (!el) return;
    headerWidthRef.current = el.getBoundingClientRect().width;
    applyBuilderChrome(headerWidthRef.current);
    if (typeof ResizeObserver === 'undefined') return;
    const observer = new ResizeObserver((entries) => {
      const width = entries[0]?.contentRect.width;
      if (typeof width !== 'number') return;
      headerWidthRef.current = width;
      applyBuilderChrome(width);
    });
    observer.observe(el);
    chromeObserverRef.current = observer;
  }, [applyBuilderChrome]);

  // Which form is open here: a refresh of the forms list leaves its questions alone, and nothing
  // selected in the last form stays selected in this one, where Delete would aim at it.
  useEffect(() => {
    setActiveForm(formId ?? null);
    return () => setActiveForm(null);
  }, [formId, setActiveForm]);

  // Load full form data (with fields) from API when entering the builder.
  // Track completion so a fresh/direct navigation (empty store) shows a loader
  // and only redirects on a genuine miss — not during the in-flight fetch.
  // Track WHICH formId finished loading, not a bare boolean: a boolean stays true
  // across a formId change and is wrongly read as "finished" for the new id,
  // bouncing a valid still-loading form to /forms. Gating on the id makes
  // loadFinished false for any id whose load hasn't resolved yet.
  const [loadedFor, setLoadedFor] = useState<string>();
  const [loadAttempt, setLoadAttempt] = useState(0);
  const cachedForm = formId ? getForm(formId) : undefined;
  const needsQuestions = !!cachedForm && !hasItsFields(cachedForm);
  useEffect(() => {
    if (!formId) return;
    let cancelled = false;
    loadFullForm(formId, { force: needsQuestions }).finally(() => {
      if (!cancelled) setLoadedFor(formId);
    });
    return () => { cancelled = true; };
  }, [formId, needsQuestions, loadFullForm, loadAttempt]);
  const loadFinished = loadedFor === formId;

  // First-run onboarding routes "AI" here as ?ai=1 — the chat is the AI surface now
  // (owner direction: the generator popup is retired), so open the chat once loaded
  // and strip the param so it doesn't re-open on refresh/navigation.
  const aiAutoOpened = useRef(false);
  useEffect(() => {
    if (loadFinished && !aiAutoOpened.current && searchParams.get('ai') !== null) {
      aiAutoOpened.current = true;
      useUIStore.getState().setChatOpen(true);
      useUIStore.getState().setChatMinimized(false);
      setSearchParams((p) => { p.delete('ai'); return p; }, { replace: true });
    }
  }, [loadFinished, searchParams, setSearchParams]);

  // On a wide screen, open the builder with both docks: select the first editable
  // field once the form loads so the settings dock appears alongside the (default-open)
  // palette. Runs once per form; the user can still collapse/deselect freely.
  const autoSelectedFor = useRef<string | undefined>(undefined);
  useEffect(() => {
    if (!loadFinished || !formId || isMobile) return;
    if (autoSelectedFor.current === formId) return;
    if (builderWidthRef.current === null) return;
    const spacious = resolveBuilderLayout({
      builderWidth: builderWidthRef.current,
      belowMd,
      paletteOpenPref,
      settingsWanted: true,
    });
    if (spacious.palette !== 'inline' || spacious.settings !== 'inline') return;
    autoSelectedFor.current = formId;
    const f = getForm(formId);
    if (!f || f.fields.length === 0) return;
    if (useFormStore.getState().selectedFieldId) return; // respect an existing selection
    const first = f.fields.find((ff) => !['welcome_screen', 'thank_you', 'statement', 'section'].includes(ff.type)) || f.fields[0];
    setSelectedField(first.id);
  }, [belowMd, builderLayout, loadFinished, formId, isMobile, getForm, paletteOpenPref, setSelectedField]);

  // The list may already hold a summary. Editing it before the detail request
  // finishes lets that response overwrite the first question the owner adds.
  const form = loadFinished ? cachedForm : undefined;
  const editable = !!form && !needsQuestions;
  useDocumentTitle(form ? `${form.title} — Builder` : 'Form Builder');

  // Local title state to avoid calling updateForm on every keystroke
  const [localTitle, setLocalTitle] = useState(form?.title ?? '');
  const [titleSyncedFromForm, setTitleSyncedFromForm] = useState(form?.title);
  // Sync local title when form title changes externally (e.g., AI generation, undo)
  if (form && form.title !== titleSyncedFromForm) {
    setTitleSyncedFromForm(form.title);
    setLocalTitle(form.title);
  }

  const flushTitle = useCallback(() => {
    if (!form) return;
    const trimmed = localTitle.trim();
    const finalTitle = trimmed || 'Untitled Form';
    if (finalTitle !== form.title) {
      updateForm(form.id, { title: finalTitle });
    }
    if (!trimmed) setLocalTitle(finalTitle);
  }, [form, localTitle, updateForm]);

  // Flush title to store on unmount
  const flushRef = useRef(flushTitle);
  useLayoutEffect(() => { flushRef.current = flushTitle; }, [flushTitle]);
  useEffect(() => () => { flushRef.current(); }, []);

  // A typed title reaches the store on blur or unmount, and closing the tab is neither: with the
  // cursor still in the box it would go without a word. Both sides read as flushTitle would write
  // them, or a stored title that is empty or has outer spaces would look edited from the start.
  const titleAsSaved = (title: string) => title.trim() || 'Untitled Form';
  const titleUnsaved = !!form && titleAsSaved(localTitle) !== titleAsSaved(form.title);
  useEffect(() => {
    if (!titleUnsaved) return;
    const warn = (e: BeforeUnloadEvent) => {
      e.preventDefault();
      e.returnValue = '';
    };
    window.addEventListener('beforeunload', warn);
    return () => window.removeEventListener('beforeunload', warn);
  }, [titleUnsaved]);

  // Track latest form for cleanup ref (avoids stale closure in unmount effect)
  const formRef = useRef(form);
  useEffect(() => { formRef.current = form; }, [form]);

  // Note: empty forms are intentionally kept as drafts rather than deleted on
  // unmount — deleting caused data loss when users briefly navigated away.

  const sensors = useSensors(
    useSensor(PointerSensor),
    useSensor(KeyboardSensor, {
      coordinateGetter: sortableKeyboardCoordinates,
    })
  );

  const selectedField = form?.fields.find((f) => f.id === selectedFieldId);
  const selectedFieldIndex = form?.fields.findIndex((f) => f.id === selectedFieldId) ?? -1;
  const formFields = useMemo(() => form?.fields ?? [], [form]);
  const currentFormId = form?.id;

  // E2EE: is this an end-to-end-encrypted (private) form? Drives the badge, the
  // field-palette blocks (no file/camera/linked_record - plan SS9.1), and the
  // schema-publish path on Publish. Looked up once per form (owner-only endpoint).
  const [privacy, setPrivacy] = useState<{ formId: string; private: boolean } | null>(null);
  // What the form itself says: the forms list's flag, and the encryption manifest the form's own
  // GET serves with a private form. An admin acting on another account reads the same form, while
  // the lookup above is the owner's alone (it hands over their key grant) and is never made for
  // them: without this the builder took every private form of another account for a plain one,
  // and offered its Script editor, whose save the server refused.
  const servedPrivate = form?.isPrivate === true || form?.encryption?.mode === 'private';
  const isPrivateForm = (storageMode === 'api' || !!acting)
    && (servedPrivate || (!acting && privacy?.formId === currentFormId && privacy?.private === true));
  // E2EE: publishing a private form with a locked vault is BLOCKED — this opens
  // the unlock dialog, after which the publish retries (blocker 2).
  const [showPublishUnlock, setShowPublishUnlock] = useState(false);
  // A private form that still holds a script (see removeKeptScript): asking first, then the wait.
  const [confirmRemoveScript, setConfirmRemoveScript] = useState(false);
  const [removingScript, setRemovingScript] = useState(false);
  useEffect(() => {
    let cancelled = false;
    if (!currentFormId || storageMode !== 'api' || acting) return;
    void import('../lib/crypto/formCrypto').then(async ({ getFormPrivacy }) => {
      const priv = await getFormPrivacy(currentFormId).catch(() => false);
      if (!cancelled) setPrivacy({ formId: currentFormId, private: priv });
    }).catch(() => { if (!cancelled) setPrivacy({ formId: currentFormId, private: false }); });
    return () => { cancelled = true; };
  }, [currentFormId, storageMode, acting]);
  // Flows work for ANY saved cloud form — draft or published (the binding routes gate on
  // ownership only). The disabled title must name the REAL blocker: a generic "save first"
  // message on a local-mode draft read as "flows need a published form" (user-reported).
  const formFlowsDisabledReason = !form
    ? 'Save the form first to add flows'
    : isPrivateForm
        ? 'Flows are not available on end-to-end encrypted forms'
        : storageMode !== 'api' && !acting
            ? 'Switch to Cloud storage to use flows (drafts work too)'
            : null;
  const canUseFormFlows = formFlowsDisabledReason === null;
  const fieldSettingsWanted = !!selectedField && !settingsCollapsed && !flowsOpen;
  const rightDockWanted = flowsOpen || fieldSettingsWanted;

  const applyBuilderLayout = useCallback((width: number | null = builderWidthRef.current) => {
    const next = resolveBuilderLayout({
      builderWidth: width,
      belowMd,
      paletteOpenPref,
      settingsWanted: rightDockWanted,
      rightDockWidth: flowsOpen ? BUILDER_FLOWS_W : BUILDER_SETTINGS_W,
    });
    if (sameResolvedBuilderLayout(builderLayoutRef.current, next)) return;
    builderLayoutRef.current = next;
    setBuilderLayout(next);
  }, [belowMd, paletteOpenPref, rightDockWanted, flowsOpen]);

  const observeBuilderBody = useCallback((el: HTMLDivElement | null) => {
    builderLayoutObserverRef.current?.disconnect();
    builderLayoutObserverRef.current = null;
    builderBodyRef.current = el;
    if (!el) return;
    builderWidthRef.current = el.getBoundingClientRect().width;
    applyBuilderLayout(builderWidthRef.current);
    if (typeof ResizeObserver === 'undefined') return;
    const observer = new ResizeObserver((entries) => {
      const width = entries[0]?.contentRect.width;
      if (typeof width !== 'number') return;
      builderWidthRef.current = width;
      applyBuilderLayout(width);
    });
    observer.observe(el);
    builderLayoutObserverRef.current = observer;
  }, [applyBuilderLayout]);

  useEffect(() => {
    applyBuilderLayout();
  }, [applyBuilderLayout]);

  useEffect(() => {
    if (builderLayout.palette !== 'inline' || !paletteSheetOpen) return;
    void (async () => {
      await Promise.resolve();
      setPaletteSheetOpen(false);
    })();
  }, [builderLayout.palette, paletteSheetOpen]);

  useEffect(() => {
    if (!currentFormId || !canUseFormFlows) return;
    let cancelled = false;
    void (async () => {
      await Promise.resolve();
      const count = await countFlowBindingsForForm(currentFormId);
      if (!cancelled) setFlowBindingCount(count);
    })();
    return () => { cancelled = true; };
  }, [canUseFormFlows, currentFormId]);

  // Selecting a field opens its settings through the measured layout resolver.
  const handleSelectField = useCallback((fieldId: string) => {
    setSelectedField(fieldId);
    setFlowsOpen(false);
    setPaletteSheetOpen(false);
    setSettingsCollapsed(false);
  }, [setSelectedField, setSettingsCollapsed]);

  const jumpToField = (id: string) => {
    handleSelectField(id);
    requestAnimationFrame(() => {
      document.getElementById('field-select-' + id)?.scrollIntoView({ block: 'center', behavior: 'instant' });
    });
  };

  const paletteSearch = useRef<HTMLInputElement>(null);
  const openPalette = useCallback(() => {
    // A narrow desktop can hide a palette whose saved preference is still open.
    // The Add field button always opens it, including when settings are docked.
    const placement = resolveBuilderLayout({
      builderWidth: builderWidthRef.current,
      belowMd,
      paletteOpenPref: true,
      settingsWanted: rightDockWanted,
      rightDockWidth: flowsOpen ? BUILDER_FLOWS_W : BUILDER_SETTINGS_W,
    });
    setPaletteOpenPref(true);
    setPaletteSheetOpen(placement.palette === 'hidden');
    if (!belowMd) requestAnimationFrame(() => paletteSearch.current?.focus());
  }, [belowMd, flowsOpen, rightDockWanted, setPaletteOpenPref]);

  // Adding from the palette may replace it with settings or open a sheet.
  // Wait for the resulting layout before selecting the new label for editing.
  const pendingLabel = useRef<string | null>(null);
  useEffect(() => {
    const id = pendingLabel.current;
    if (!id || id !== selectedFieldId || !fieldSettingsWanted || builderLayout.settings === 'hidden') return;
    const frame = requestAnimationFrame(() => {
      pendingLabel.current = null;
      document.getElementById('field-select-' + id)?.scrollIntoView?.({ block: 'center' });
      const label = document.getElementById('field-label-' + id) as HTMLTextAreaElement | null;
      label?.focus();
      label?.select();
    });
    return () => cancelAnimationFrame(frame);
  }, [selectedFieldId, fieldSettingsWanted, builderLayout.settings]);

  // Add field handler (defined first for use in shortcuts). `preset` is a
  // palette variant of a base type (e.g. 'camera' = file_upload preconfigured
  // for in-form photo capture).
  const handleAddField = useCallback((type: FieldType, preset?: string) => {
    if (!form) return;

    // E2EE: private forms cannot host file/camera/linked_record fields yet (plan
    // SS9.1). The palette disables them; this is the defensive backstop.
    if (isPrivateForm && (type === 'file_upload' || type === 'linked_record' || preset === 'camera')) {
      toast.warning('Not supported on private forms', 'File uploads, camera and linked records are not yet available on end-to-end encrypted forms.');
      return;
    }

    const defaultLabels: Partial<Record<FieldType, string>> = {
      short_text: 'Your answer',
      long_text: 'Your thoughts',
      email: 'Email address',
      phone: 'Phone number',
      number: 'Number',
      url: 'Website URL',
      date: 'Select a date',
      time: 'Select a time',
      datetime: 'Select date and time',
      dropdown: 'Select an option',
      multiple_choice: 'Choose one',
      checkboxes: 'Select all that apply',
      rating: 'Rate your experience',
      scale: 'Rate on a scale',
      file_upload: 'Upload a file',
      signature: 'Your signature',
      section: 'New section',
      statement: 'Information',
      welcome_screen: 'Welcome',
      thank_you: 'Thank you!',
      calculated: 'Calculated value',
      linked_record: 'Linked record',
      location: 'Your location',
      hidden: 'Hidden value',
    };

    const genId = () => typeof crypto.randomUUID === 'function' ? crypto.randomUUID() : Math.random().toString(36).substring(2, 15);

    const defaultOptions = ['dropdown', 'multiple_choice', 'checkboxes'].includes(type)
      ? [
        { id: genId(), label: 'Option 1', value: 'option_1' },
        { id: genId(), label: 'Option 2', value: 'option_2' },
        { id: genId(), label: 'Option 3', value: 'option_3' },
      ]
      : undefined;

    const field = addField(form.id, {
      type,
      label: preset === 'camera' ? 'Take a photo' : (defaultLabels[type] || 'New Field'),
      required: false,
      properties: {
        options: defaultOptions,
        maxStars: type === 'rating' ? 5 : undefined,
        scaleStart: type === 'scale' ? 1 : undefined,
        scaleEnd: type === 'scale' ? 10 : undefined,
        // File upload defaults (maxFileSize is in BYTES; acceptedFileTypes is the
        // key the runtime reads — 'allowedTypes' was a dead key and `10` was 10 bytes)
        ...(type === 'file_upload' ? { maxFileSize: 10 * 1024 * 1024, acceptedFileTypes: [], allowMultiple: false } : {}),
        // Camera preset: same pipeline as file uploads, image-only + capture UI.
        ...(preset === 'camera' ? { captureMode: 'camera' as const, acceptedFileTypes: ['image/*'] } : {}),
        // Linked record defaults
        ...(type === 'linked_record' ? { targetFormId: '', displayFieldIds: [], searchFieldIds: [], allowMultiple: false } : {}),
      },
    });

    pendingLabel.current = field.id;
    handleSelectField(field.id);
  }, [form, addField, handleSelectField, isPrivateForm]);

  // Keyboard shortcuts
  const handleSave = useCallback(() => {
    if (!form) return;
    flushTitle();
    retrySaves();
  }, [form, flushTitle, retrySaves]);

  // Open Preview in a NEW TAB, in context: a fresh app-context lookup on each click (shared
  // mechanism) — one published app opens the app runtime at this form, several ask which,
  // otherwise (or on any fetch failure) the standalone fillable form.
  const { openPreview, previewChooser } = useFormPreview();
  const handlePreview = useCallback(() => {
    if (!form) return;
    openPreview(form.id);
  }, [form, openPreview]);

  // Deletion also strips conditional logic / calculations on other fields that reference this
  // one, which is easy to miss, so confirm first. Undo brings all of it back.
  const handleDeleteSelected = useCallback(() => {
    if (!form || !selectedFieldId) return;
    setPendingDeleteId(selectedFieldId);
  }, [form, selectedFieldId]);

  const [fieldAnnouncement, setFieldAnnouncement] = useState('');
  const handleDuplicateFieldById = useCallback((id: string) => {
    if (!form || !duplicateField) return;
    const copy = duplicateField(form.id, id);
    if (!copy) return;
    pendingLabel.current = copy.id;
    handleSelectField(copy.id);
    setFieldAnnouncement('Duplicated ' + copy.label + ' at position ' + (copy.order + 1));
  }, [form, duplicateField, handleSelectField]);

  const handleDuplicateSelected = useCallback(() => {
    if (selectedFieldId) handleDuplicateFieldById(selectedFieldId);
  }, [selectedFieldId, handleDuplicateFieldById]);

  // After undo/redo the focused field card may unmount — move focus to the (possibly
  // new) selected card so keyboard focus isn't stranded on document.body.
  const refocusSelection = useCallback(() => {
    requestAnimationFrame(() => {
      const sel = useFormStore.getState().selectedFieldId;
      if (sel) document.getElementById(`field-select-${sel}`)?.focus();
    });
  }, []);
  const handleUndo = useCallback(() => { if (form) { undoFields(form.id); refocusSelection(); } }, [form, undoFields, refocusSelection]);
  const handleRedo = useCallback(() => { if (form) { redoFields(form.id); refocusSelection(); } }, [form, redoFields, refocusSelection]);

  const handleNavigateFields = useCallback((direction: 'up' | 'down') => {
    if (formFields.length === 0) return;

    // Route through handleSelectField so keyboard navigation also opens the settings
    // dock (raw setSelectedField left it collapsed).
    const targetId = !selectedFieldId
      ? formFields[0].id
      : formFields[direction === 'up'
          ? Math.max(0, selectedFieldIndex - 1)
          : Math.min(formFields.length - 1, selectedFieldIndex + 1)].id;

    handleSelectField(targetId);
    // Move DOM focus with the selection so the focus ring tracks the highlight and
    // screen readers announce the newly-selected field.
    requestAnimationFrame(() => document.getElementById(`field-select-${targetId}`)?.focus());
  }, [formFields, selectedFieldId, selectedFieldIndex, handleSelectField]);

  const [draggingField, setDraggingField] = useState(false);
  const moveField = useCallback((index: number, destination: number) => {
    const field = formFields[index];
    if (!form || !field || !formFields[destination] || index === destination) return;
    reorderFields(form.id, arrayMove(formFields.map(item => item.id), index, destination));
    setFieldAnnouncement((field.label || 'Field') + ' moved to position ' + (destination + 1) + ' of ' + formFields.length);
    requestAnimationFrame(() => document.getElementById('field-select-' + field.id)?.scrollIntoView?.({ block: 'nearest' }));
  }, [form, formFields, reorderFields]);

  const moveSelectedField = useCallback((destination: number) => {
    moveField(selectedFieldIndex, destination);
  }, [moveField, selectedFieldIndex]);

  const shortcuts: KeyboardShortcut[] = useMemo(() => [
    { key: 's', ctrl: true, description: 'Save form', action: handleSave },
    { key: 'p', ctrl: true, description: 'Preview form', action: handlePreview },
    { key: '/', ctrl: true, description: 'Show keyboard shortcuts', action: () => setActiveModal('shortcuts') },
    { key: '?', ctrl: true, shift: true, description: 'Show keyboard shortcuts', action: () => setActiveModal('shortcuts') },
    { key: 'Escape', description: 'Deselect field', action: () => setSelectedField(null) },
    { key: 'd', ctrl: true, description: 'Duplicate selected field', action: handleDuplicateSelected },
    { key: 'z', ctrl: true, description: 'Undo', action: handleUndo, suppressInInput: true },
    { key: 'z', ctrl: true, shift: true, description: 'Redo', action: handleRedo, suppressInInput: true },
    { key: 'y', ctrl: true, description: 'Redo', action: handleRedo, suppressInInput: true },
    { key: 'Delete', description: 'Delete selected field', action: handleDeleteSelected },
    { key: 'Backspace', description: 'Delete selected field', action: handleDeleteSelected },
    { key: 'ArrowUp', description: 'Select previous field', action: () => handleNavigateFields('up') },
    { key: 'ArrowDown', description: 'Select next field', action: () => handleNavigateFields('down') },
    { key: 'ArrowUp', ctrl: true, description: 'Move field up', action: () => moveSelectedField(selectedFieldIndex - 1), suppressInInput: true },
    { key: 'ArrowDown', ctrl: true, description: 'Move field down', action: () => moveSelectedField(selectedFieldIndex + 1), suppressInInput: true },
    { key: 't', description: 'Add text field', action: () => handleAddField('short_text') },
    { key: 'e', description: 'Add email field', action: () => handleAddField('email') },
    { key: 'n', description: 'Add number field', action: () => handleAddField('number') },
    { key: 'r', description: 'Add rating field', action: () => handleAddField('rating') },
  ], [handleSave, handlePreview, handleDuplicateSelected, handleDeleteSelected, handleUndo, handleRedo, handleNavigateFields, moveSelectedField, selectedFieldIndex, handleAddField, setSelectedField]);

  // While a handle is picked up the drag sensor owns arrows and Escape.
  useKeyboardShortcuts({ shortcuts, enabled: editable && !draggingField });

  const closeOverflowMenu = useCallback((restoreFocus = true) => {
    setShowOverflowMenu(false);
    if (restoreFocus) requestAnimationFrame(() => overflowButtonRef.current?.focus());
  }, []);

  const overflowMenuItems = useCallback(() => (
    Array.from(overflowMenuRef.current?.querySelectorAll<HTMLButtonElement>('[role="menuitem"]:not(:disabled)') ?? [])
  ), []);

  const focusOverflowItem = useCallback((index: number) => {
    const items = overflowMenuItems();
    if (items.length === 0) return;
    const next = ((index % items.length) + items.length) % items.length;
    items[next]?.focus();
  }, [overflowMenuItems]);

  const handleOverflowMenuKeyDown = useCallback((e: ReactKeyboardEvent<HTMLDivElement>) => {
    const items = overflowMenuItems();
    const current = items.findIndex((item) => item === document.activeElement);
    if (e.key === 'ArrowDown') {
      e.preventDefault();
      focusOverflowItem(current < 0 ? 0 : current + 1);
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      focusOverflowItem(current < 0 ? items.length - 1 : current - 1);
    } else if (e.key === 'Home') {
      e.preventDefault();
      focusOverflowItem(0);
    } else if (e.key === 'End') {
      e.preventDefault();
      focusOverflowItem(items.length - 1);
    } else if (e.key === 'Escape') {
      e.preventDefault();
      closeOverflowMenu();
    }
  }, [closeOverflowMenu, focusOverflowItem, overflowMenuItems]);

  // Close the all-width overflow menu on outside click or Escape.
  useEffect(() => {
    if (!showOverflowMenu) return;
    requestAnimationFrame(() => focusOverflowItem(0));
    const handleClickOutside = (e: MouseEvent) => {
      if (overflowMenuRef.current && !overflowMenuRef.current.contains(e.target as Node)) {
        closeOverflowMenu(false);
      }
    };
    const handleEscape = (e: KeyboardEvent) => { if (e.key === 'Escape') closeOverflowMenu(); };
    document.addEventListener('mousedown', handleClickOutside);
    document.addEventListener('keydown', handleEscape);
    return () => {
      document.removeEventListener('mousedown', handleClickOutside);
      document.removeEventListener('keydown', handleEscape);
    };
  }, [closeOverflowMenu, focusOverflowItem, showOverflowMenu]);

  // These must stay above the early return below so hook order is stable when
  // `form` transitions null -> loaded (or back, e.g. on delete). (Rules of Hooks)
  const handleUpdateField = useCallback((updates: Partial<FormField>) => {
    if (!form || !selectedFieldId) return;
    updateField(form.id, selectedFieldId, updates);
  }, [form, selectedFieldId, updateField]);

  const handleDeleteFieldById = useCallback((fieldId: string) => {
    if (!form) return;
    setPendingDeleteId(fieldId);
  }, [form]);

  const confirmDeleteField = useCallback(() => {
    if (!form || !pendingDeleteId) return;
    deleteField(form.id, pendingDeleteId);
    setPendingDeleteId(null);
    toast.success('Deleted', 'Field deleted');
  }, [form, pendingDeleteId, deleteField]);

  // How many responses hold a value in the doomed field — decides which delete
  // dialog shows. A failed lookup (offline, admin acting mode) falls back to 0,
  // i.e. the plain confirm and today's delete behavior.
  const formIdForUsage = form?.id;
  const deleteUsageKey = `${formIdForUsage ?? ''}/${pendingDeleteId ?? ''}`;
  const [usageRequestKey, setUsageRequestKey] = useState(deleteUsageKey);
  if (usageRequestKey !== deleteUsageKey) {
    setUsageRequestKey(deleteUsageKey);
    setDeleteUsage(null);
  }
  const pendingDeleteUsage = deleteUsage?.key === deleteUsageKey ? deleteUsage.count : null;
  useEffect(() => {
    if (!pendingDeleteId || !formIdForUsage) return;
    let cancelled = false;
    api.getFieldUsage(formIdForUsage, pendingDeleteId)
      .then((res) => { if (!cancelled) setDeleteUsage({ key: deleteUsageKey, count: res.data?.responsesWithValue ?? 0 }); })
      .catch(() => { if (!cancelled) setDeleteUsage({ key: deleteUsageKey, count: 0 }); });
    return () => { cancelled = true; };
  }, [pendingDeleteId, formIdForUsage, deleteUsageKey]);

  // "Keep the data": the field leaves the form but survives as a HIDDEN field —
  // same id, so every stored answer stays visible in records and exports.
  const keepDataHideField = useCallback(() => {
    if (!form || !pendingDeleteId) return;
    const target = form.fields.find((f) => f.id === pendingDeleteId);
    if (!target) { setPendingDeleteId(null); return; }
    const props = { ...(target.properties ?? {}) };
    // A default/calculation would seed NEW values into an archived field.
    delete (props as Record<string, unknown>).defaultValue;
    delete (props as Record<string, unknown>).calculationExpression;
    updateField(form.id, pendingDeleteId, { type: 'hidden', required: false, properties: props });
    setPendingDeleteId(null);
    toast.success('Field hidden', 'It no longer appears on the form; existing data stays in your records and exports.');
  }, [form, pendingDeleteId, updateField]);

  // "Delete field & data": remove the definition, make sure that save actually
  // landed, THEN purge the stored values server-side (order matters — purging
  // first and failing the save would leave a live field with wiped data).
  const confirmDeleteFieldAndData = useCallback(async () => {
    if (!form || !pendingDeleteId) return;
    const fieldId = pendingDeleteId;
    setPurgingField(true);
    deleteField(form.id, fieldId);
    const { ok } = await flushFormSaves(form.id);
    if (!ok) {
      setPurgingField(false);
      setPendingDeleteId(null);
      toast.error('Delete not saved', 'The structure change could not be saved, so no data was deleted. Resolve the save error and try again.');
      return;
    }
    const res = await api.purgeFieldData(form.id, fieldId);
    setPurgingField(false);
    setPendingDeleteId(null);
    if (res.error) {
      toast.error('Data not fully removed', 'The field was deleted, but purging its stored data failed. The data is no longer visible; contact support if it must be erased.');
    } else {
      const n = res.data?.purged ?? 0;
      toast.success('Deleted', `Field and its data removed from ${n} record${n === 1 ? '' : 's'}.`);
    }
  }, [form, pendingDeleteId, deleteField]);

  const handlePublishPack = useCallback(() => {
    if (!form) return;
    if ((form.fields?.length ?? 0) === 0) {
      toast.warning('Add a field first', 'Build your form before publishing it as a pack.');
      return;
    }
    setPackToPublish(buildFormPack(form, authorName));
    setActiveModal('publishPack');
  }, [authorName, form]);

  const handleFlowsSelect = useCallback(() => {
    if (!canUseFormFlows) return;
    setPaletteSheetOpen(false);
    setFlowsOpen((open) => {
      const next = !open;
      return next;
    });
  }, [canUseFormFlows]);

  const chatDockOffset = useChatDockOffset();

  if (!form) {
    return (
      <div className="min-h-screen flex items-center justify-center">
        {loadFinished ? (
          // Said here, where the link led. Moving on to Forms without a word left people looking
          // there for a form that was gone, or for one that was only not answering.
          <div>
            <h1 className="sr-only">Form not opened</h1>
            <EmptyState
              icon={FileQuestion}
              title="This form could not be opened"
              heading="h2"
              description="It may have been deleted, or your account may not have access to it. If your connection dropped, try again."
              action={(
                <div className="flex flex-wrap justify-center gap-2">
                  <Button variant="outline" onClick={() => { setLoadedFor(undefined); setLoadAttempt((attempt) => attempt + 1); }}>Try again</Button>
                  <Button onClick={() => navigate(paths.formsHome())}>{acting ? 'Back to the account' : 'Go to Forms'}</Button>
                </div>
              )}
            />
          </div>
        ) : (
          <div className="animate-spin rounded-full h-8 w-8 border-b-2 border-gray-400" aria-label="Loading form" />
        )}
      </div>
    );
  }
  if (!editable) {
    return <div className="mx-auto max-w-xl p-6"><LoadFailure title="Couldn’t load the form questions" onRetry={() => {
      setLoadedFor(undefined);
      setLoadAttempt(attempt => attempt + 1);
    }} /></div>;
  }

  const handleDragEnd = (event: DragEndEvent) => {
    setDraggingField(false);
    const { active, over } = event;

    if (over && active.id !== over.id) {
      const oldIndex = form.fields.findIndex((f) => f.id === active.id);
      const newIndex = form.fields.findIndex((f) => f.id === over.id);
      moveField(oldIndex, newIndex);
    }
  };

  const closeModal = () => setActiveModal(null);

  // A form made private while it had a script still holds it: enabling did not look for one then.
  // The script never runs on a private form and the editor is closed to private forms, so nothing
  // here could take it out. The server takes an empty script from a private form (anything else
  // but the one it holds is refused: FormService::givesAScript), so the empty one is what goes,
  // by itself and not with the debounced save: the answer says whether the script is gone.
  const hasKeptScript = isPrivateForm && !!form.logicScript?.trim();
  const removeKeptScript = async () => {
    setRemovingScript(true);
    try {
      // A save still waiting carries the script the form has here. Left to land after this one,
      // it would be refused as a new script.
      await flushDebouncedSave(form.id);
      const res = await api.updateFormWithMeta(form.id, { logicScript: '' });
      const stored = (res.body?.form as { logicScript?: unknown } | undefined)?.logicScript;
      if (!res.ok || (typeof stored === 'string' && stored.trim() !== '')) {
        const message = typeof res.body?.message === 'string' ? res.body.message : null;
        toast.error('Script not removed', message ?? (res.status ? `Server error (${res.status})` : 'The server could not be reached. Try again.'));
        return;
      }
      useFormStore.getState().setFormLocal(form.id, { logicScript: '' });
      toast.success('Script removed', 'This form no longer stores a logic script.');
    } finally {
      setRemovingScript(false);
      setConfirmRemoveScript(false);
    }
  };

  // Change the title, script, theme… and send it now, so whoever asked can be told whether it
  // arrived. Only this save decides that: a fields save that failed earlier has nothing to do
  // with it. The save itself says why when it did not.
  const saveNow = async (updates: Partial<typeof form>): Promise<boolean> => {
    await updateForm(form.id, updates);
    await flushDebouncedSave(form.id);
    return !useFormStore.getState().saveErrors[form.id]?.includes('meta');
  };

  // The Forms list could take a form offline and the builder could not, so the page that says
  // "Published" had no way back.
  const unpublish = async () => {
    setUnpublishing(true);
    try {
      if (await saveNow({ status: 'draft' })) {
        toast.success('Form unpublished', 'Its link no longer opens the form. Publish it again at any time.');
      } else {
        useFormStore.getState().setFormLocal(form.id, { status: 'published' });
        toast.error('Still published', 'The form could not be taken offline, so its link still works. Please try again.');
      }
    } finally {
      setUnpublishing(false);
      setConfirmUnpublish(false);
    }
  };

  // Publish — make it a real activation moment: confirm + surface the live link so
  // first-time users know it worked and where it lives. PRIVATE forms sign the
  // field schema FIRST and publish fields + status + signed schema in ONE atomic
  // update (blocker 2): a locked vault blocks the publish (offering unlock) —
  // there is no "published but not re-signed" state.
  const handlePublish = async () => {
    if ((form.fields?.length ?? 0) === 0) {
      toast.warning('Add a field first', 'Your form needs at least one field before publishing.');
      return;
    }
    const alreadyLive = form.status === 'published';
    const previousStatus = form.status;

    // The schema is signed by the owner's vault, so an admin acting for them publishes as before:
    // the server takes it while the fields are the ones signed, and says why not otherwise.
    if (storageMode === 'api' && isPrivateForm && !acting && !api.isDemoMode()) {
      const fc = await import('../lib/crypto/formCrypto');
      await fc.ensureVaultLoaded().catch(() => undefined);
      if (useVaultStore.getState().status !== 'unlocked') {
        toast.warning('Unlock your vault to publish', 'A private form can only go live with its encryption schema signed by your vault. Nothing was published.');
        setShowPublishUnlock(true);
        return;
      }
      let signed: Awaited<ReturnType<typeof fc.signPrivateFormSchema>>;
      try {
        signed = await fc.signPrivateFormSchema(form.id, JSON.stringify(form.fields ?? []));
      } catch (e) {
        toast.error('Not published', e instanceof Error ? e.message : 'The encryption schema could not be signed — nothing was published.');
        return;
      }
      // One atomic PUT (fields + status + encryptionSchema): pending debounced
      // slice saves must not fire after this — they would lack the signed schema.
      discardPendingFormSaves(form.id);
      const res = await api.updateFormWithMeta(form.id, {
        title: form.title,
        description: form.description,
        status: 'published',
        icon: form.icon,
        theme: form.theme,
        settings: form.settings,
        logicScript: form.logicScript,
        logicPrompt: form.logicPrompt,
        fields: form.fields,
        ...(signed ? { encryptionSchema: signed.encryptionSchema } : {}),
      });
      if (!res.ok) {
        const body = (res.body ?? {}) as { code?: string; message?: string };
        if (body.code === 'encryption_enabling') {
          toast.warning('Encryption setup is still running', 'Try again in a moment — nothing was published.');
        } else if (body.code === 'manifest_required') {
          toast.error('Unlock your vault and republish', body.message ?? 'The encrypted schema must be signed by your vault before publishing.');
        } else {
          toast.error('Not published', body.message ?? `Server error (${res.status})`);
        }
        return;
      }
      // A new schema version may have landed — refetch the encryption state next use.
      fc.forgetFormKeys(form.id);
      const fieldsRevision = (res.body?.form as { fieldsRevision?: string } | undefined)?.fieldsRevision;
      useFormStore.getState().setFormLocal(form.id, { status: 'published', fieldsRevision });
      markFormSaved(form.id);
      void loadFullForm(form.id, { force: true });
    } else {
      await updateForm(form.id, { status: 'published' });
      // FL-SAVE-001: updateForm only SCHEDULES the server write - flush it and
      // require acknowledgement before announcing anything. On failure, roll the
      // optimistic status back so the header does not claim 'Published' for a
      // version the server never accepted.
      if (storageMode === 'api' && !api.isDemoMode()) {
        const { ok } = await flushFormSaves(form.id);
        if (!ok) {
          if (!alreadyLive) {
            useFormStore.getState().setFormLocal(form.id, { status: previousStatus });
          }
          toast.error(
            alreadyLive ? 'Changes not published' : 'Not published',
            'Your changes could not be saved to the server, so nothing went live. Retry from the save indicator.'
          );
          return;
        }
      }
    }
    // Only cloud-stored forms have a public link / embed; a local form
    // isn't on the server, so don't claim a shareable link for it.
    if (browserLocalForm) {
      toast.success(
        alreadyLive ? 'Changes published in this browser' : 'Form published in this browser',
        'This version stays private to this browser. Open the app from App Studio to test it.'
      );
    } else if (storageMode === 'api') {
      toast.success(
        alreadyLive ? 'Changes published' : 'Your form is live',
        'Share the link or embed it anywhere.'
      );
      // Heads-up on first publish if it collects files: standalone public-form uploads
      // are link-accessible to anyone (see the file-upload field settings note).
      if (!alreadyLive && (form.fields ?? []).some((f) => f.type === 'file_upload')) {
        toast.info(
          'Public file access',
          'Files uploaded to this public form can be opened by anyone with the link — use an app form for member-only access.'
        );
      }
      setActiveModal('embed');
    } else {
      toast.success(
        alreadyLive ? 'Changes published' : 'Form published',
        'Switch to Cloud storage (top-right menu) to share it with a public link.'
      );
    }
  };

  // The bar has too little room for the first two groups (a phone, or a narrow window with the
  // chat docked): they are listed in the menu instead, under their groups' names.
  const foldMiddleClusters = builderChrome === 'menu';
  const designActions: BuilderHeaderAction[] = [
    { id: 'theme', label: 'Theme', icon: Palette, onSelect: () => setActiveModal('theme') },
    {
      id: 'screen',
      label: 'Screen',
      title: isPrivateForm ? 'Custom screens are not available on end-to-end encrypted forms' : 'Custom screen (Beta)',
      icon: MonitorPlay,
      onSelect: () => { if (!isPrivateForm) navigate(paths.screenEdit(form.id)); },
      disabled: isPrivateForm,
    },
    ...(form.customScreen?.enabled && !isPrivateForm ? [{ id: 'dashboard', label: 'Dashboard', title: 'View dashboard', icon: LayoutDashboard, onSelect: () => setActiveModal('screen') }] : []),
  ];
  const dataActions: BuilderHeaderAction[] = [
    { id: 'settings', label: 'Settings', title: 'Form settings', icon: Settings, onSelect: () => setActiveModal('settings') },
    {
      id: 'script',
      label: hasKeptScript ? 'Remove script' : 'Script',
      title: hasKeptScript
        ? 'Remove the stored logic script (it does not run on an end-to-end encrypted form)'
        : isPrivateForm ? 'Logic scripts are not available on end-to-end encrypted forms' : 'Backend Logic Script',
      icon: Code2,
      onSelect: () => {
        if (hasKeptScript) setConfirmRemoveScript(true);
        else if (!isPrivateForm) setActiveModal('script');
      },
      badgeDot: !isPrivateForm && !!form.logicScript,
      disabled: isPrivateForm && !hasKeptScript,
    },
    {
      id: 'flows',
      label: 'Flows',
      title: canUseFormFlows ? 'Flows for this form' : (formFlowsDisabledReason ?? 'Save the form first to add flows'),
      icon: Workflow,
      onSelect: handleFlowsSelect,
      // A count of none is not shown: the bare name already says there is nothing attached.
      countBadge: canUseFormFlows && flowBindingCount > 0 ? flowBindingCount : undefined,
      disabled: !canUseFormFlows,
      domId: 'builder-flows-button',
      pressed: canUseFormFlows ? flowsOpen : undefined,
    },
  ];
  const previewActions: BuilderHeaderAction[] = [
    { id: 'preview', label: 'Preview', title: 'Preview (opens in a new tab)', icon: Eye, onSelect: handlePreview },
    { id: 'share', label: 'Share', title: 'Share and embed', icon: Share2, onSelect: () => setActiveModal('embed') },
  ];
  const moreActions: BuilderHeaderAction[] = [
    { id: 'softn', label: 'Download app project', title: 'Create an editable app project', icon: Code2, onSelect: () => setActiveModal('softn') },
    { id: 'versions', label: 'Version history', icon: History, onSelect: () => setActiveModal('versions') },
    { id: 'shortcuts', label: 'Keyboard shortcuts', title: 'Keyboard shortcuts (Ctrl+/)', icon: Keyboard, onSelect: () => setActiveModal('shortcuts') },
    // Publishing a pack happens under the CALLER's marketplace identity — an admin
    // acting on someone else's form must not publish it as their own.
    ...(acting ? [] : [{ id: 'publish-pack', label: 'Publish as pack', icon: Package, onSelect: handlePublishPack }]),
    ...(form.status === 'published' ? [{ id: 'unpublish', label: 'Unpublish', title: 'Take this form offline', icon: EyeOff, onSelect: () => setConfirmUnpublish(true) }] : []),
  ];
  const overflowSections: Array<{ id: string; label?: string; actions: BuilderHeaderAction[] }> = foldMiddleClusters
    ? [
      { id: 'look', label: 'Look', actions: designActions },
      { id: 'behave', label: 'Behavior', actions: dataActions },
      { id: 'more', label: 'More', actions: moreActions },
    ]
    : [{ id: 'more', actions: moreActions }];
  const chooseOverflowAction = (action: BuilderHeaderAction) => {
    setShowOverflowMenu(false);
    action.onSelect();
  };

  return (
    // Height subtracts the acting/demo banner (var is 0px outside those contexts)
    // so the builder's internal panels fit the viewport instead of overflowing
    // under the fold by the banner's height. A height, not a least height: with a least
    // height the palette (taller than a laptop's screen) and a long form stretched the whole
    // builder, so the window scrolled, the bar went out of sight with it and no panel
    // scrolled on its own. dvh: what a phone shows with its toolbars out.
    <div className={`h-[calc(100dvh-var(--fl-demo-banner-h,0px))] flex flex-col overflow-hidden transition-[margin] duration-200 ${chatDockOffset ? 'mr-96' : ''}`}>
      <h1 className="sr-only">Edit {localTitle || 'form'}</h1>
      {/* Header */}
      <header ref={observeHeader} className="@container/bar relative z-30 flex h-14 flex-shrink-0 items-center gap-2 border-b border-gray-200/80 bg-white/95 px-2 backdrop-blur-xl dark:border-slate-800 dark:bg-slate-900/80 sm:px-3">
        <div data-bot-showcase="builder-header" className="flex min-w-0 flex-1 items-center gap-1 sm:gap-2">
          <Button variant="ghost" size="sm" className="flex-none px-2.5" onClick={() => navigate(backTo.path, { state: backTo.state })} title={backTo.label ? `Back to ${backTo.label}` : 'Back to Forms'} aria-label={backTo.label ? `Back to ${backTo.label}` : 'Back to Forms'}>
            <ArrowLeft className="h-4 w-4" />
          </Button>
          {/* Hidden on phones so the title input keeps usable width (the header is
              a single tight row on mobile). OUTSIDE the clipped block: its popover is
              absolute-positioned and an overflow-hidden ancestor would clip the whole
              icon grid invisible (user-reported). */}
          <div className="hidden sm:block flex-shrink-0">
            <IconPicker
              value={form.icon}
              onChange={(icon) => updateForm(form.id, { icon: icon ?? undefined })}
            />
          </div>
          {/* Only the title + save indicator are clipped — they're what can collide with
              the right-side clusters when the header is squeezed. The padding leaves the
              title's focus ring inside the clip. */}
          <div className="-my-1 flex min-w-0 flex-1 items-center gap-1.5 overflow-hidden p-1 sm:gap-2">
            {/* The title takes the room the bar has (to a line's sensible length) and shows that
                it is cut when it is, instead of a box of one fixed width whatever the room. */}
            <input
              value={localTitle}
              onChange={(e) => setLocalTitle(e.target.value)}
              onBlur={flushTitle}
              onKeyDown={(e) => { if (e.key === 'Enter') (e.target as HTMLInputElement).blur(); }}
              aria-label="Form title"
              title={localTitle || 'Rename form'}
              placeholder="Untitled Form"
              maxLength={120}
              onFocus={(e) => { if (localTitle === 'Untitled Form') e.target.select(); }}
              className="h-10 min-w-0 max-w-md flex-1 text-ellipsis rounded-lg border border-transparent bg-transparent px-2 text-base font-semibold text-gray-900 transition-colors placeholder:text-gray-400 hover:border-gray-300 focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500/30 dark:text-white dark:placeholder:text-slate-500 dark:hover:border-slate-600 max-sm:h-11"
            />
            {/* Save indicator — reflects the real storage mode (cloud vs local) and
                is announced to screen readers. In words where the bar has room for them, a
                glyph where it has not, and clipped with the title so it can never overlap
                the right group. On a phone it stands in the row under the bar, where there
                is room for it, and the title gets its place here. */}
            {!isMobile && (
              <>
                <div className="hidden flex-none @[60rem]/bar:flex">
                  <BuilderSaveIndicator isSaving={isSaving} hasSaveError={hasSaveError} onRetry={retrySaves} storageMode={storageMode} browserLocal={browserLocalForm} />
                </div>
                <div className="flex flex-none @[60rem]/bar:hidden">
                  <BuilderSaveIndicator isSaving={isSaving} hasSaveError={hasSaveError} onRetry={retrySaves} storageMode={storageMode} browserLocal={browserLocalForm} compact />
                </div>
              </>
            )}
            {isPrivateForm && (
              <span
                className="hidden sm:inline-flex flex-none items-center gap-1 rounded-full border border-green-300 dark:border-green-500/40 bg-green-50 dark:bg-green-500/10 px-2 py-0.5 text-[11px] font-medium text-green-700 dark:text-green-300"
                title="End-to-end encrypted — responses are sealed in the submitter's browser; the server cannot read them"
                aria-label="End-to-end encrypted — responses are sealed in the submitter's browser; the server cannot read them"
              >
                <Lock className="h-3 w-3" aria-hidden="true" />
                Private
              </span>
            )}
            {(() => {
              const nativeTable = (form.settings as { nativeTableBinding?: { appId?: string; table?: string } } | undefined)?.nativeTableBinding;
              if (!nativeTable?.table) return null;
              return (
                <button
                  type="button"
                  onClick={() => {
                    if (nativeTable.appId) navigate(`/apps/${nativeTable.appId}/web/data/${encodeURIComponent(nativeTable.table!)}`);
                  }}
                  className="hidden md:inline-flex flex-none cursor-pointer items-center gap-1 rounded-full border border-indigo-200 bg-indigo-50 px-2.5 py-0.5 text-[11px] font-medium text-indigo-700 transition hover:bg-indigo-100 dark:border-indigo-500/40 dark:bg-indigo-500/15 dark:text-indigo-300 dark:hover:bg-indigo-500/25"
                  title={`Live-bound to SQLite table "${nativeTable.table}" — submissions read & write directly to the shared SQLite database`}
                >
                  <Database className="h-3 w-3" aria-hidden="true" />
                  <span>SQLite · <span className="font-mono">{nativeTable.table}</span></span>
                </button>
              );
            })()}
          </div>
        </div>

        {/* How it looks, how it behaves, what happens to it: three groups, then the rest. */}
        <div data-bot-showcase="builder-toolbar" className="flex flex-none items-center gap-1 sm:gap-1.5">
          {!foldMiddleClusters && (
            <>
              <BuilderToolbarGroup label="Look">
                {designActions.map((action) => <BuilderHeaderButton key={action.id} action={action} labelClass={BAR_LABEL.look} />)}
              </BuilderToolbarGroup>
              <BuilderToolbarGroup label="Behavior">
                {dataActions.map((action) => <BuilderHeaderButton key={action.id} action={action} labelClass={BAR_LABEL.behave} />)}
              </BuilderToolbarGroup>
            </>
          )}

          <BuilderToolbarGroup label="Preview and share">
            {previewActions.map((action) => <BuilderHeaderButton key={action.id} action={action} labelClass={BAR_LABEL.act} />)}
          </BuilderToolbarGroup>

          {/* Publish — make it a real activation moment: confirm + surface the
              live link so first-time users know it worked and where it lives. */}
          <Button
            size="sm"
            title={form.status === 'published' ? 'Published' : 'Publish'}
            aria-label={form.status === 'published' ? 'Published' : 'Publish'}
            leftIcon={<Rocket className="h-4 w-4" />}
            onClick={() => void handlePublish()}
            className="h-9 flex-none whitespace-nowrap max-sm:h-11"
          >
            <span className={BAR_LABEL.publish}>{form.status === 'published' ? 'Published' : 'Publish'}</span>
          </Button>

          <div className="hidden @2xl/bar:flex items-center gap-1 flex-none">
            <BotGuideToggle variant="header" />
            <ThemeToggle />
          </div>

          <div className="relative flex-none" ref={overflowMenuRef}>
            <Button
              ref={overflowButtonRef}
              variant="ghost"
              size="sm"
              className="h-9 px-2.5 max-sm:h-11"
              onClick={() => setShowOverflowMenu((open) => !open)}
              aria-label="More options"
              aria-haspopup="menu"
              aria-expanded={showOverflowMenu}
              title="More options"
            >
              <MoreVertical className="h-4 w-4" />
            </Button>
            {showOverflowMenu && (
              <div
                role="menu"
                aria-label="More builder actions"
                onKeyDown={handleOverflowMenuKeyDown}
                className="absolute right-0 top-full z-50 mt-1.5 max-h-[calc(100dvh-4.5rem)] w-60 origin-top-right animate-scale-in overflow-y-auto rounded-xl border border-gray-200/80 bg-white py-1 shadow-xl shadow-gray-900/10 dark:border-slate-700/60 dark:bg-slate-900 dark:shadow-black/30"
              >
                {overflowSections.map((section, index) => (
                  <div key={section.id} role="group" aria-label={section.label} className={cn(index > 0 && 'mt-1 border-t border-gray-100 pt-1 dark:border-slate-800')}>
                    {section.label && (
                      <p aria-hidden="true" className="px-4 pb-1 pt-1.5 text-[11px] font-semibold uppercase tracking-wider text-gray-500 dark:text-slate-400">
                        {section.label}
                      </p>
                    )}
                    {section.actions.map((action) => {
                      const Icon = action.icon;
                      return (
                        <button
                          key={action.id}
                          type="button"
                          role="menuitem"
                          disabled={action.disabled}
                          title={action.title}
                          onClick={() => chooseOverflowAction(action)}
                          className="flex min-h-10 w-full cursor-pointer items-center gap-3 px-4 py-2 text-left text-sm text-gray-700 transition-colors hover:bg-gray-50 focus:bg-gray-50 focus:outline-none disabled:cursor-not-allowed disabled:opacity-50 dark:text-slate-300 dark:hover:bg-slate-800 dark:focus:bg-slate-800 max-sm:min-h-11"
                        >
                          <Icon className="h-4 w-4 flex-none text-gray-400 dark:text-slate-500" />
                          <span className="min-w-0 flex-1">{action.label}</span>
                          {action.badgeDot && <span className="h-2 w-2 rounded-full bg-green-500" aria-label="Configured" />}
                          {typeof action.countBadge === 'number' && (
                            <span className="rounded-full bg-primary-100 px-1.5 py-0.5 text-[10px] font-semibold tabular-nums text-primary-700 dark:bg-primary-500/20 dark:text-primary-200">
                              {action.countBadge}
                            </span>
                          )}
                        </button>
                      );
                    })}
                  </div>
                ))}
              </div>
            )}
          </div>
        </div>
      </header>

      {/* Mobile controls */}
      {isMobile && (
        <div className="bg-white dark:bg-slate-900 border-b border-gray-200 dark:border-slate-800 px-3 py-1 flex-shrink-0 flex items-center gap-2">
          <Button size="sm" variant="outline" onClick={openPalette} leftIcon={<Plus className="h-4 w-4" />} className="flex-shrink-0">
            Add field
          </Button>
          {/* A save that failed takes the count's place, in words: it matters more. */}
          <span className="flex min-w-0 flex-1 items-center justify-center gap-1 text-xs tabular-nums text-gray-500 dark:text-slate-400">
            {!(hasSaveError && !isSaving) && <FieldNavigator fields={formFields} onJump={jumpToField} />}
            <BuilderSaveIndicator isSaving={isSaving} hasSaveError={hasSaveError} onRetry={retrySaves} storageMode={storageMode} browserLocal={browserLocalForm} compact={!(hasSaveError && !isSaving)} />
          </span>
          <div className="flex items-center gap-0.5 flex-shrink-0">
            <button type="button" onClick={handleUndo} disabled={!canUndo} aria-label="Undo" className="inline-flex items-center justify-center min-h-11 min-w-11 rounded-lg text-gray-500 dark:text-slate-400 hover:bg-gray-100 dark:hover:bg-slate-800 transition-colors cursor-pointer disabled:opacity-30 disabled:cursor-not-allowed">
              <Undo2 className="h-4 w-4" />
            </button>
            <button type="button" onClick={handleRedo} disabled={!canRedo} aria-label="Redo" className="inline-flex items-center justify-center min-h-11 min-w-11 rounded-lg text-gray-500 dark:text-slate-400 hover:bg-gray-100 dark:hover:bg-slate-800 transition-colors cursor-pointer disabled:opacity-30 disabled:cursor-not-allowed">
              <Redo2 className="h-4 w-4" />
            </button>
          </div>
        </div>
      )}

      {/* Main Content */}
      <div ref={observeBuilderBody} className="flex min-h-0 flex-1 overflow-hidden">
        {/* Field Palette — inline when there is room, otherwise opened as a sheet. */}
        {builderLayout.palette === 'inline' && (
          <aside data-bot-showcase="builder-palette" aria-label="Field palette" className="w-full md:w-72 bg-white dark:bg-slate-900 border-r border-gray-200 dark:border-slate-800 flex flex-col flex-shrink-0 md:animate-scale-in md:origin-left motion-safe:transition-[width] motion-safe:duration-200">
            <BuilderDockHeader
              title="Add a field"
              closeLabel="Collapse fields panel"
              onClose={() => {
                setPaletteOpenPref(false);
                // The Add field toggle only renders once the palette is closed — focus it on
                // the next frame, after React has put it back in the toolbar.
                requestAnimationFrame(() => addFieldToggleRef.current?.focus());
              }}
            />
            {/* Own scroll, independent of the canvas */}
            <div className="min-h-0 flex-1">
              <FieldPalette onAddField={handleAddField} isPrivate={isPrivateForm} inputRef={paletteSearch} />
            </div>
          </aside>
        )}

        <span role="status" className="sr-only">{fieldAnnouncement}</span>

        {/* Canvas */}
        <div data-bot-showcase="builder-canvas" className="flex-1 flex flex-col overflow-hidden">
            {/* Desktop builder toolbar: dock toggles + field count (always reachable) */}
            <div className="@container/canvas hidden h-11 md:flex items-center justify-between gap-2 px-3 border-b border-gray-200/80 dark:border-slate-800 bg-white/70 dark:bg-slate-900/50 backdrop-blur flex-shrink-0">
              <div className="flex items-center gap-2">
                {/* Redundant while the palette sidebar is showing (it has its own X) — the
                    button reappears the moment the palette closes. Mobile keeps its own
                    always-visible Add field button since the sidebar can't show there. */}
                {builderLayout.palette !== 'inline' && (
                  <Button
                    ref={addFieldToggleRef}
                    size="sm"
                    variant="outline"
                    onClick={openPalette}
                    leftIcon={<Plus className="h-4 w-4" />}
                    className="whitespace-nowrap"
                  >
                    Add field
                  </Button>
                )}
                <div className={cn('flex items-center gap-0.5', builderLayout.palette !== 'inline' && 'border-l border-gray-200 dark:border-slate-700 pl-2')}>
                  <Button size="sm" variant="ghost" onClick={handleUndo} disabled={!canUndo} aria-label="Undo" title="Undo (Ctrl+Z)">
                    <Undo2 className="h-4 w-4" />
                  </Button>
                  <Button size="sm" variant="ghost" onClick={handleRedo} disabled={!canRedo} aria-label="Redo" title="Redo (Ctrl+Shift+Z)">
                    <Redo2 className="h-4 w-4" />
                  </Button>
                </div>
              </div>
              <FieldNavigator fields={formFields} onJump={jumpToField} />
              <Button
                ref={settingsToggleRef}
                size="sm"
                className="whitespace-nowrap"
                variant={fieldSettingsWanted && builderLayout.settings === 'inline' ? 'secondary' : 'ghost'}
                onClick={() => {
                  if (!selectedField) return;
                  setSettingsCollapsed(!flowsOpen && !settingsCollapsed);
                  setFlowsOpen(false);
                  setPaletteSheetOpen(false);
                }}
                disabled={!selectedField}
                aria-pressed={fieldSettingsWanted && builderLayout.settings === 'inline'}
                aria-label="Toggle field settings"
                title={selectedField ? 'Toggle field settings' : 'Select a field to edit its settings'}
              >
                <SlidersHorizontal className="h-4 w-4" />
                {/* Named for what it opens: "Settings" alone is the form's, in the bar above. */}
                <span className="hidden @[31rem]/canvas:inline">Field settings</span>
              </Button>
            </div>

            {/* Own scroll, independent of the side panels. The fields are a list: it starts at the
                left and takes the width the canvas has, and its last row scrolls clear of the
                chat button in the corner. */}
            <div className="flex-1 overflow-y-auto p-3 pb-32 md:p-4 md:pb-24">
              <div>
                {form.fields.length === 0 ? (
                  <section aria-labelledby="first-question-title" className="mx-auto max-w-3xl rounded-2xl border border-slate-200 bg-white px-4 py-6 shadow-sm sm:p-7 dark:border-slate-700 dark:bg-slate-900">
                    <h3 id="first-question-title" className="text-xl font-semibold tracking-tight text-gray-900 dark:text-white">
                      Add your first question
                    </h3>
                    <p className="mt-1 text-sm text-gray-600 dark:text-slate-400">
                      Choose how people should answer, then write your question.
                    </p>
                    <div className="mt-5 flex flex-wrap gap-2">
                      {firstQuestions.map(({ type, icon: Icon, label }) => (
                        <button key={type} type="button" onClick={() => handleAddField(type)} aria-label={`Add ${label.toLowerCase()} field`}
                          className="flex min-h-12 grow items-center gap-2.5 rounded-xl border border-slate-200 bg-slate-50 px-3 text-left text-sm font-medium text-slate-800 hover:border-primary-400 hover:bg-primary-50 focus-visible:outline-2 focus-visible:outline-primary-500 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100 dark:hover:bg-primary-500/10">
                          <Icon aria-hidden="true" className="size-4 shrink-0 text-primary-600 dark:text-primary-300" />{label}
                        </button>
                      ))}
                    </div>
                    <div className="mt-4 flex flex-wrap items-center gap-2 border-t border-slate-200 pt-3 dark:border-slate-700">
                      <Button onClick={openPalette} variant="ghost" size="sm" leftIcon={<Plus className="h-4 w-4" />}>
                        Browse all fields
                      </Button>
                      <Button variant="ghost" size="sm" onClick={() => { useUIStore.getState().setChatOpen(true); useUIStore.getState().setChatMinimized(false); }} leftIcon={<Sparkles className="h-4 w-4" />}>
                        Chat with AI
                      </Button>
                    </div>
                  </section>
                ) : (
                  <>
                    {/* Section Outline Jump Bar for multi-section / large forms */}
                    {(() => {
                      const sectionFields = form.fields.filter((f) => f.type === 'section');
                      if (sectionFields.length === 0) return null;
                      return (
                        <nav aria-label="Form sections" className="mb-3 flex flex-wrap items-center gap-1.5 rounded-xl border border-primary-200/70 bg-primary-50/40 px-3 py-2 dark:border-primary-500/20 dark:bg-primary-500/[0.06]">
                          <span className="mr-1 text-[11px] font-semibold uppercase tracking-wider text-primary-700 dark:text-primary-300">
                            Sections ({sectionFields.length})
                          </span>
                          {sectionFields.map((sec, idx) => (
                            <button
                              key={sec.id}
                              type="button"
                              onClick={() => {
                                handleSelectField(sec.id);
                                document.querySelector(`[data-builder-field-id="${CSS.escape(sec.id)}"]`)?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                              }}
                              className={cn(
                                'min-h-8 max-w-full cursor-pointer truncate rounded-lg border px-2 py-1 text-xs font-medium transition-colors max-md:min-h-11',
                                selectedFieldId === sec.id
                                  ? 'border-primary-500 bg-primary-600 text-primary-foreground'
                                  : 'border-gray-200 bg-white text-gray-700 hover:border-primary-300 hover:text-primary-700 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-300 dark:hover:border-primary-500/50',
                              )}
                            >
                              {idx + 1}. {sec.label || `Section ${idx + 1}`}
                            </button>
                          ))}
                        </nav>
                      );
                    })()}
                    <DndContext
                      sensors={sensors}
                      collisionDetection={closestCenter}
                      onDragStart={() => setDraggingField(true)}
                      onDragCancel={() => setDraggingField(false)}
                      onDragEnd={handleDragEnd}
                      accessibility={{
                        announcements: {
                          onDragStart: ({ active }) => 'Picked up ' + (form.fields.find(field => field.id === active.id)?.label || 'field'),
                          onDragOver: ({ over }) => {
                            const index = form.fields.findIndex(field => field.id === over?.id);
                            return index >= 0 ? 'Position ' + (index + 1) + ' of ' + form.fields.length : undefined;
                          },
                          // moveField announces the new position for keyboard, pointer and menu moves.
                          onDragEnd: ({ active, over }) => !over || active.id === over.id ? 'Position unchanged' : undefined,
                          onDragCancel: () => 'Move canceled',
                        },
                      }}
                    >
                      <SortableContext
                        items={form.fields.map((f) => f.id)}
                        strategy={verticalListSortingStrategy}
                      >
                        <div className="space-y-1.5">
                          {(() => {
                            let secCounter = 0;
                            return form.fields.map((field, index) => {
                              const secNum = field.type === 'section' ? ++secCounter : undefined;
                              return (
                                <SortableFieldCard
                                  key={field.id}
                                  field={field}
                                  position={index + 1}
                                  sectionNumber={secNum}
                                  isSelected={field.id === selectedFieldId}
                                  onSelect={handleSelectField}
                                  onDelete={handleDeleteFieldById}
                                  onDuplicate={handleDuplicateFieldById}
                                />
                              );
                            });
                          })()}
                        </div>
                      </SortableContext>
                    </DndContext>
                  </>
                )}

                {form.fields.length > 0 && (
                  <div className="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-2">
                    <button
                      type="button"
                      onClick={openPalette}
                      className="flex min-h-11 w-full cursor-pointer items-center justify-center gap-2 rounded-xl border border-dashed border-gray-300 text-sm font-medium text-gray-600 transition-colors hover:border-primary-400 hover:text-primary-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 dark:border-slate-700 dark:text-slate-300 dark:hover:border-primary-500/60 dark:hover:text-primary-400"
                    >
                      <Plus className="h-4 w-4" />
                      Add field
                    </button>
                    <button
                      type="button"
                      onClick={() => handleAddField('section')}
                      className="flex min-h-11 w-full cursor-pointer items-center justify-center gap-2 rounded-xl border border-dashed border-primary-300/80 bg-primary-50/30 text-sm font-medium text-primary-700 transition-colors hover:border-primary-500 hover:bg-primary-50/70 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 dark:border-primary-500/35 dark:bg-primary-500/[0.05] dark:text-primary-300 dark:hover:border-primary-400 dark:hover:bg-primary-500/10"
                    >
                      <Plus className="h-4 w-4" />
                      Add section divider
                    </button>
                  </div>
                )}
              </div>
            </div>
        </div>

        {/* Settings Panel — inline when there is room, otherwise opened as a sheet. */}
        {fieldSettingsWanted && builderLayout.settings === 'inline' && (
          <aside data-bot-showcase="builder-properties" aria-label="Field settings" className="w-full md:w-80 bg-white dark:bg-slate-900 border-l border-gray-200 dark:border-slate-800 flex flex-col flex-shrink-0 md:animate-scale-in md:origin-right motion-safe:transition-[width] motion-safe:duration-200">
            <BuilderDockHeader
              title="Field settings"
              note={selectedField?.type === 'file_upload' && selectedField.properties?.captureMode === 'camera'
                ? 'Camera'
                : selectedField && FIELD_TYPE_INFO[selectedField.type]?.label}
              closeLabel="Collapse settings panel"
              onClose={() => { setSettingsCollapsed(true); settingsToggleRef.current?.focus(); }}
            />
            {/* Own scroll, independent of the canvas */}
            <div className="flex-1 overflow-y-auto">
              {selectedField ? (
                <FieldSettingsPanel
                  key={selectedField.id}
                  field={selectedField}
                  allFields={form.fields}
                  onUpdate={handleUpdateField}
                  onMove={moveSelectedField}
                />
              ) : (
                <div className="p-6 text-center text-gray-500">
                  <Settings className="h-8 w-8 mx-auto mb-2 text-gray-300 dark:text-slate-600" />
                  <p>Select a field to edit its settings</p>
                </div>
              )}
            </div>
          </aside>
        )}

        {canUseFormFlows && flowsOpen && builderLayout.settings === 'inline' && (
          <FormFlowsPanel
            formId={form.id}
            formTitle={form.title}
            fields={form.fields}
            onCountChange={setFlowBindingCount}
            onClose={() => {
              setFlowsOpen(false);
              document.getElementById('builder-flows-button')?.focus();
            }}
          />
        )}
      </div>

      <BottomSheet title="Add a field" expanded open={paletteSheetOpen} onClose={() => setPaletteSheetOpen(false)}>
        <div className="flex min-h-0 flex-col">
          <FieldPalette onAddField={handleAddField} isPrivate={isPrivateForm} inputRef={paletteSearch} />
        </div>
      </BottomSheet>

      {selectedField && (
        <BottomSheet
          title="Field settings"
          open={fieldSettingsWanted && builderLayout.settings === 'sheet' && !paletteSheetOpen}
          onClose={() => {
            setSettingsCollapsed(true);
            requestAnimationFrame(() => document.getElementById('field-select-' + selectedField.id)?.focus());
          }}
        >
          <div className="h-full min-h-0 overflow-y-auto pb-[calc(1rem+env(safe-area-inset-bottom))] [&_[role=tabpanel]]:pb-[calc(1rem+env(safe-area-inset-bottom))]">
            <FieldSettingsPanel
              key={selectedField.id}
              field={selectedField}
              allFields={form.fields}
              onUpdate={handleUpdateField}
              onMove={moveSelectedField}
            />
          </div>
        </BottomSheet>
      )}

      {canUseFormFlows && (
        <BottomSheet
          title="Flows"
          open={flowsOpen && builderLayout.settings === 'sheet' && !paletteSheetOpen}
          onClose={() => {
            setFlowsOpen(false);
            document.getElementById('builder-flows-button')?.focus();
          }}
        >
          <FormFlowsPanel
            formId={form.id}
            formTitle={form.title}
            fields={form.fields}
            onCountChange={setFlowBindingCount}
            onClose={() => setFlowsOpen(false)}
            variant="sheet"
          />
        </BottomSheet>
      )}

      {/* Script Editor Modal */}
      <ScriptEditor
        isOpen={activeModal === 'script' && !isPrivateForm}
        onClose={closeModal}
        script={form.logicScript || ''}
        onSave={(script) => {
          if (isPrivateForm) {
            toast.error('Not supported on private forms', 'Logic scripts cannot run on end-to-end encrypted forms.');
            return;
          }
          void saveNow({ logicScript: script }).then((saved) => {
            if (saved) toast.success('Script saved', 'Your backend logic script has been saved');
          });
        }}
        formFields={form.fields.map((f) => ({ id: f.id, label: f.label, type: f.type }))}
        formId={form.id}
      />

      {/* A private form that kept a script from before it was encrypted: the one thing left to do with it. */}
      <ConfirmDialog
        isOpen={confirmRemoveScript && hasKeptScript}
        onClose={() => setConfirmRemoveScript(false)}
        onConfirm={() => void removeKeptScript()}
        title="Remove the stored script?"
        message="This form had a backend logic script when it was encrypted, and still stores it. Logic scripts cannot run on end-to-end encrypted forms, so it does nothing. A private form cannot take a script again, so this can't be undone."
        confirmLabel="Remove script"
        variant="danger"
        isLoading={removingScript}
      />

      {/* Embed Modal */}
      <EmbedModal
        isOpen={activeModal === 'embed'}
        onClose={closeModal}
        formId={form.id}
        formTitle={form.title}
        formStatus={form.status}
        publicUnfillableFields={publicUnfillableFieldLabels(form.fields)}
      />

      {activeModal === 'screen' && form.customScreen?.enabled && (
        <ScreenModal
          isOpen
          onClose={closeModal}
          screen={form.customScreen}
          formId={form.id}
          formTitle={form.title}
          fields={(form.fields || []).map((f) => ({ id: f.id, label: f.label, type: f.type }))}
          accent={form.theme?.primaryColor}
        />
      )}

      {/* Theme Editor Modal */}
      <ThemeEditor
        isOpen={activeModal === 'theme'}
        onClose={closeModal}
        theme={form.theme}
        formTitle={form.title}
        sectionTitles={(form.fields || []).filter((f) => f.type === 'section').map((f) => f.label).filter(Boolean)}
        onSave={(theme) => saveNow({ theme })}
      />

      {/* §11B O5a (owner direction): the SAME floating chat lives here too — the builder
          is a full-screen route outside AppShell, so it mounts its own widget. The chat
          sees this form via page context and edits it with the ordinary tools. */}
      <SiteChatWidget />

      {/* Publish-as-pack: serialize this form into a pack and publish it to the marketplace */}
      <PublishPackDialog
        isOpen={activeModal === 'publishPack'}
        onClose={closeModal}
        initialPack={packToPublish}
        onPublished={closeModal}
      />

      {activeModal === 'softn' && <SoftnExportPanel
        app={{ id: form.id, name: form.title, description: form.description }}
        forms={[{ ...form, isPrivate: form.isPrivate || isPrivateForm }]}
        sourceKind="form"
        isOpen
        onClose={closeModal}
      />}

      {/* Form Settings Modal */}
      <FormSettingsModal
        isOpen={activeModal === 'settings'}
        onClose={closeModal}
        settings={form.settings}
        formId={form.id}
        onSave={(settings) => saveNow({ settings })}
        isPrivate={storageMode === 'api' && !acting ? isPrivateForm : undefined}
        onEncryptionEnabled={() => {
          setPrivacy({ formId: form.id, private: true });
          setFlowsOpen(false);
          void loadFullForm(form.id, { force: true });
        }}
      />

      {/* Version History */}
      <FormVersionHistory
        isOpen={activeModal === 'versions'}
        onClose={closeModal}
        formId={form.id}
        onRestored={() => loadFullForm(form.id, { force: true })}
      />

      {/* Keyboard Shortcuts Help */}
      <KeyboardShortcutsHelp
        isOpen={activeModal === 'shortcuts'}
        onClose={closeModal}
      />

      <ConfirmDialog
        // Gated on the usage lookup having SETTLED (not `?? 0`): while it was in flight
        // this simple dialog rendered first and was then swapped for the has-answers
        // dialog, moving an irreversible confirm button under a cursor already heading
        // for it. Nothing renders until we know which dialog is the right one.
        isOpen={pendingDeleteId !== null && pendingDeleteUsage === 0}
        onClose={() => setPendingDeleteId(null)}
        onConfirm={confirmDeleteField}
        title="Delete this field?"
        message={`Delete "${form.fields.find((f) => f.id === pendingDeleteId)?.label || 'this field'}"? Any conditional logic or calculations on other fields that reference it are removed too. Undo brings everything back.`}
        confirmLabel="Delete field"
        variant="danger"
      />

      {/* The doomed field has response data — offer keep-as-hidden vs purge. */}
      <DeleteFieldDialog
        isOpen={pendingDeleteId !== null && pendingDeleteUsage !== null && pendingDeleteUsage > 0}
        onClose={() => setPendingDeleteId(null)}
        fieldLabel={form.fields.find((f) => f.id === pendingDeleteId)?.label || 'this field'}
        usageCount={pendingDeleteUsage ?? 0}
        onKeepData={keepDataHideField}
        onDeleteData={() => { void confirmDeleteFieldAndData(); }}
        isDeleting={purgingField}
      />

      <ConfirmDialog
        isOpen={confirmUnpublish}
        onClose={() => { if (!unpublishing) setConfirmUnpublish(false); }}
        onConfirm={() => void unpublish()}
        title="Take this form offline?"
        message={`Anyone opening the link or embed for "${form.title || 'this form'}" will see that it isn't available until you publish it again. Responses already collected are kept.`}
        confirmLabel="Unpublish"
        isLoading={unpublishing}
      />

      {/* Preview chooser — shown when this form is published in 2+ apps */}
      {previewChooser}

      {/* E2EE: publishing a private form needs the vault unlocked (signing). */}
      <VaultUnlockDialog
        isOpen={showPublishUnlock}
        onClose={() => setShowPublishUnlock(false)}
        onUnlocked={() => void handlePublish()}
        title="Unlock to publish"
      />
    </div>
  );
}
