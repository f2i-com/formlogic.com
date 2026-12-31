import { create } from 'zustand';
import { persist } from 'zustand/middleware';
import { v4 as uuidv4 } from 'uuid';
import type { Form, FormField, FormSettings, FormTheme } from '../types/form';
import { api } from '../lib/api';
import { besideDeviceForms, frozenWhileActing } from '../lib/adminFrozenStorage';
import { currentSessionGeneration, currentSessionOwner, isSessionGenerationCurrent } from '../lib/sessionGeneration';
import { logger } from '../lib/logger';
import { isReservedExpressionName } from '../lib/utils';
import { toast } from './toastStore';

/**
 * Load ALL of the user's forms, paging past the API's per-request cap. My Forms groups the full
 * form set by app, so a single capped page would silently drop forms (and make whole apps read as
 * "No forms yet") once a user has more forms than one page holds.
 */
// Forms the shared Demo account creates live ONLY in this browser (like its record writes): a stable
// prefix marks them so they persist locally and merge alongside the server's seeded forms, and are
// never pushed to the shared server.
const DEMO_LOCAL_FORM_PREFIX = 'demolocal_';
const isDemoLocalFormId = (id: string): boolean => id.startsWith(DEMO_LOCAL_FORM_PREFIX);

function dedupeFormsById(forms: Form[]): Form[] {
  const seen = new Set<string>();
  return forms.filter((form) => {
    if (seen.has(form.id)) return false;
    seen.add(form.id);
    return true;
  });
}

/**
 * Whether the store holds this form's fields. GET /forms leaves them out, so a row from the list
 * has too few for its `fieldCount`; a form made on this device has no count at all. A form that
 * is complete says so before its first edit (pushHistory): `fieldCount` goes stale with a deleted
 * field, and only the mark then tells that form from a row.
 */
export function hasItsFields(form: Form): boolean {
  return (form as Form & { _fieldsLoaded?: boolean })._fieldsLoaded === true || form.fields.length >= (form.fieldCount ?? 0);
}

/**
 * The list the server sent, with what only this browser knows kept. A row has no questions, and it
 * was read a moment ago, so three kinds of form are not replaced by theirs: one with an edit that
 * is not on the server (still on its way, or refused, with Retry still to send it: the row would
 * drop that edit, and Retry would then send the row's empty list over the real questions), the one
 * open in the builder, and one that changed while the list was being read. For the same reason a
 * form made during the read stays, and one deleted during it does not come back.
 */
function mergeFormList(
  rows: Form[],
  before: Pick<FormState, 'forms' | 'savingFormIds' | 'saveErrors'>,
  { forms: current, activeFormId, savingFormIds, saveErrors }: Pick<FormState, 'forms' | 'activeFormId' | 'savingFormIds' | 'saveErrors'>,
): Form[] {
  const earlier = new Map(before.forms.map(form => [form.id, form]));
  const held = new Map(current.map(form => [form.id, form]));
  const listed = new Set(rows.map(row => row.id));
  const merged = rows
    .filter(row => held.has(row.id) || !earlier.has(row.id))
    .map(row => {
      const mine = held.get(row.id);
      if (!mine) return row;
      // A save in progress when the read began may already have succeeded, leaving
      // no error or pending flag, while the older list was on its way back.
      const unsaved = !!savingFormIds[row.id] || !!saveErrors[row.id]?.length
        || !!before.savingFormIds[row.id] || !!before.saveErrors[row.id]?.length;
      if (mine === earlier.get(row.id) && !unsaved && !(row.id === activeFormId && hasItsFields(mine))) return row;
      // Nobody edits the count here, so the list's is the newer one.
      return row.responseCount === undefined || row.responseCount === mine.responseCount ? mine : { ...mine, responseCount: row.responseCount };
    });
  const onlyHere = current.filter(form => !listed.has(form.id) && (isDemoLocalFormId(form.id) || !earlier.has(form.id)));
  return dedupeFormsById([...merged, ...onlyHere]);
}

/**
 * A form as a PUT may carry it over the server's copy. The server replaces the fields with whatever
 * a PUT holds, an empty list included, so a copy that lacks them leaves the key out: the rest of its
 * changes still arrive, and the fields stay as they are.
 */
export function forServer(form: Form): Partial<Form> {
  if (hasItsFields(form)) return form;
  const withoutFields: Partial<Form> = { ...form };
  delete withoutFields.fields;
  return withoutFields;
}

/** What the session's first load put in the store, and when. */
let firstLoad: { forms: Form[]; at: number } | null = null;

/** Whether the list is still that first load's, made a moment ago: the page it opened onto has it new. */
export function formsJustLoaded(): boolean {
  return firstLoad !== null && firstLoad.forms === useFormStore.getState().forms && Date.now() - firstLoad.at < 5000;
}

async function fetchAllForms(): Promise<Form[] | null> {
  const PAGE = 200;
  const all: Form[] = [];
  for (let offset = 0; offset < 100000; offset += PAGE) {
    const res = await api.getForms({ limit: PAGE, offset });
    if (res.error || !res.data) {
      // An incomplete list would look like the remaining forms were deleted.
      // Leave the existing list and any edits intact until a complete read succeeds.
      return null;
    }
    const batch = res.data.forms as Form[];
    all.push(...batch);
    if (batch.length < PAGE) break;
  }
  return dedupeFormsById(all);
}

// Field-id slugs must not collide with the FormLogic expression prelude's global
// names: a field id like "count"/"sum"/"format" would shadow that builtin in the
// generated expression context (let count = <value>) and break every conditional/
// calculated expression on the form; the server refuses to save a form holding one, and
// a field labelled Print or Console got exactly such an id. Nor may an id be a word the
// expression language keeps for itself: a field labelled Class, Case, New or Default got
// an id no show-if rule or calculation can read. Such collisions get a numeric suffix
// instead (isReservedExpressionName has both lists). Only a NEW field is named here; a
// stored id never changes.

// Generate a human-friendly field ID from a label. Everything that adds a field names it here:
// a save is refused for an id the server would not accept, and an id out of a random generator
// holds hyphens, which it does not.
export function generateFieldId(label: string, existingIds: string[]): string {
  // Convert label to slug: lowercase, replace spaces/special chars with underscores
  let baseId = label
    .toLowerCase()
    .trim()
    .replace(/[^a-z0-9]+/g, '_')  // Replace non-alphanumeric with underscore
    .replace(/^_+|_+$/g, '')       // Remove leading/trailing underscores
    .substring(0, 32);             // Limit length

  // If empty after sanitization, use a default
  if (!baseId) {
    baseId = 'field';
  }

  // The id is used as a JS identifier in logic/calculated expressions AND as a
  // sandbox context key (both require a non-digit first char), so a label like
  // "401k" must not yield an id like "401k". Mirror labelToVariableName's guard.
  if (/^\d/.test(baseId)) {
    baseId = `_${baseId}`;
  }

  // Check if ID already exists, if so append a number
  let finalId = baseId;
  let counter = 1;
  while (existingIds.includes(finalId) || isReservedExpressionName(finalId)) {
    finalId = `${baseId}_${counter}`;
    counter++;
  }

  return finalId;
}

// Storage mode: 'local' for localStorage, 'api' for backend
type StorageMode = 'local' | 'api';

/** Where this browser was last told to keep the forms; null when nobody has said. */
function savedStorageMode(): string | null {
  try { return localStorage.getItem('formlogic_storage_mode'); } catch { return null; }
}

// The independently-debounced slices of a form's server save (debounce key `${formId}-${part}`).
export type SavePart = 'fields' | 'settings' | 'theme' | 'meta';

// What the 'meta' part can hold: everything updateForm may be given except the fields.
const META_KEYS = ['title', 'description', 'status', 'icon', 'theme', 'settings', 'logicScript', 'logicPrompt'] as const;
type MetaKey = typeof META_KEYS[number];
// Emptied here they are undefined, which JSON leaves out: the server only clears them for a null.
const CLEARED_BY_NULL: ReadonlySet<MetaKey> = new Set(['icon', 'logicScript', 'logicPrompt']);
// Per form, which of those were changed here and are not on the server yet. Only these are sent:
// the rest of this copy may be hours old, and sending it all took a form published in another tab
// offline again, and its script and settings with it, for a new name typed in this one.
const unsavedMeta = new Map<string, Set<MetaKey>>();

function noteUnsavedMeta(formId: string, keys: Iterable<MetaKey>): void {
  const noted = unsavedMeta.get(formId) ?? new Set<MetaKey>();
  for (const key of keys) noted.add(key);
  if (noted.size > 0) unsavedMeta.set(formId, noted);
}

// A form changed BOTH offline and in the cloud (since it was last in sync) — the user must pick
// which version to keep when reconnecting.
export interface SyncConflict {
  id: string;
  title: string;
  localUpdatedAt: string;
  serverUpdatedAt: string;
}

interface FormState {
  forms: Form[];
  activeFormId: string | null;
  selectedFieldId: string | null;
  isLoading: boolean;
  error: string | null;
  storageMode: StorageMode;
  // Forms deleted while offline — deleted from the server on the next sync so they don't reappear.
  pendingDeletions: string[];
  // The account a session ended under by itself, leaving its device-only forms here for it to come
  // back to (authStore). Null when nothing is waiting.
  deviceFormsOwner: string | null;
  isInitialized: boolean;
  // Per-form count of in-flight saves (field/settings/theme/meta can overlap)
  savingFormIds: Record<string, number>;
  // Per-form parts whose last server save FAILED (audit FL-SAVE-001) — sticky until a
  // later save of that part succeeds, so the builder shows a truthful 'Not saved' state
  // instead of flipping back to 'Saved to cloud' after an error toast scrolls away.
  saveErrors: Record<string, SavePart[]>;
  // Per-form undo/redo stacks of prior field-array states (ephemeral)
  fieldHistory: Record<string, { past: FormField[][]; future: FormField[][] }>;

  // Initialization
  initialize: () => Promise<void>;
  setStorageMode: (mode: StorageMode) => void;

  // Form actions
  createForm: (title: string, description?: string) => Promise<Form | null>;
  updateForm: (id: string, updates: Partial<Form>) => Promise<void>;
  deleteForm: (id: string) => Promise<void>;
  duplicateForm: (id: string) => Promise<Form | null>;
  getForm: (id: string) => Form | undefined;
  // `force` reads the server's copy whatever is held. `onlyIf` decides, with the answer in hand,
  // whether to apply it. `fieldsOnly` takes the fields from it and leaves the rest of the copy.
  loadFullForm: (id: string, opts?: { force?: boolean; onlyIf?: () => boolean; fieldsOnly?: boolean }) => Promise<Form | undefined>;
  // Load the fields of every form in the store. False when any could not be loaded.
  loadAllFullForms: () => Promise<boolean>;
  setActiveForm: (id: string | null) => void;
  refreshForms: () => Promise<void>;

  // Field actions
  addField: (formId: string, field: Omit<FormField, 'id' | 'order'>) => FormField;
  // Append several fields as ONE undo step (e.g. AI generation / template apply)
  addFields: (formId: string, fields: Omit<FormField, 'id' | 'order'>[]) => FormField[];
  // Replace the entire field set as ONE undo step, preserving caller-supplied ids (AI edit mode)
  setFields: (formId: string, fields: FormField[]) => void;
  updateField: (formId: string, fieldId: string, updates: Partial<FormField>) => void;
  deleteField: (formId: string, fieldId: string) => void;
  duplicateField: (formId: string, fieldId: string) => FormField | null;
  reorderFields: (formId: string, fieldIds: string[]) => void;
  setSelectedField: (fieldId: string | null) => void;
  // In-builder undo/redo of field-array mutations (per form; not persisted)
  undoFields: (formId: string) => void;
  redoFields: (formId: string) => void;

  // Settings & Theme
  updateFormSettings: (formId: string, settings: Partial<FormSettings>) => void;
  updateFormTheme: (formId: string, theme: Partial<FormTheme>) => void;

  // Immediately re-save every part whose last sync failed. True when nothing failed
  // (or everything now saved); false when at least one part is still unsaved.
  retryFormSaves: (formId: string) => Promise<boolean>;
  // Drop every _adminForeign form (another owner's forms loaded during a platform-admin
  // acting session) plus its history/save state. Called by AdminActingBoundary on exit.
  purgeAdminForeign: () => void;
  // LOCAL-ONLY mutation — no server sync is scheduled. For truthful rollback (e.g.
  // reverting an optimistic publish the server never acknowledged), never for edits.
  setFormLocal: (id: string, updates: Partial<Form>) => void;

  // Sync
  syncToApi: () => Promise<{ success: boolean; synced: number; unchanged: number; deleted: number; conflicts: SyncConflict[]; errors: string[] }>;
  saveFormToApi: (formId: string) => Promise<boolean>;
  // Reconnect conflict resolution (set when syncToApi finds forms changed both offline + in cloud)
  syncConflicts: SyncConflict[] | null;
  syncSwitchAfter: boolean;
  setSyncConflicts: (conflicts: SyncConflict[] | null, switchAfter?: boolean) => void;
  resolveSyncConflicts: (decisions: Record<string, 'mine' | 'cloud'>) => Promise<void>;
}

const defaultSettings: FormSettings = {
  presentationMode: 'both',
  defaultPresentationMode: 'focused',
  showProgressBar: true,
  allowBackNavigation: true,
  submitButtonText: 'Submit',
  notifications: { emailNotifications: false },
  isClosed: false,
};

const defaultTheme: FormTheme = {
  primaryColor: '#4f46e5',
  backgroundColor: '#ffffff',
  textColor: '#1f2937',
  fontFamily: 'DM Sans',
  borderRadius: 'medium',
  surfaceStyle: 'clean',
  inputStyle: 'outlined',
  headerStyle: 'minimal',
  density: 'comfortable',
  backgroundPattern: 'none',
};

// Debounce helper for auto-save. The pending saveFn is kept alongside the timer so
// flushDebouncedSave can run it EARLY (preview must see the just-edited copy).
const debounceTimers: Record<string, { timer: ReturnType<typeof setTimeout>; saveFn: () => unknown }> = {};

// One queue per form and part. A debounce stops being pending when its timer
// fires, but its request can still be running when Preview or Publish asks to flush.
const saveTurns = new Map<string, Promise<boolean>>();

function debouncedSave(formId: string, saveFn: () => void, delay = 1000) {
  if (debounceTimers[formId]) {
    clearTimeout(debounceTimers[formId].timer);
  }
  const timer = setTimeout(() => {
    // Drop the handle before running so `debounceTimers[key]` reflects reality: a
    // subsequent edit then correctly registers a fresh in-flight save instead of
    // assuming one is already pending.
    delete debounceTimers[formId];
    saveFn();
  }, delay);
  debounceTimers[formId] = { timer, saveFn };
}

function clearDebounceTimer(formId: string) {
  if (debounceTimers[formId]) {
    clearTimeout(debounceTimers[formId].timer);
    delete debounceTimers[formId];
  }
}

export function clearAllDebounceTimers() {
  unsavedMeta.clear();
  saveTurns.clear();
  for (const formId of Object.keys(debounceTimers)) {
    clearTimeout(debounceTimers[formId].timer);
    delete debounceTimers[formId];
  }
}

/**
 * Run any pending debounced saves for a form NOW and wait for them to reach the server.
 * No-op when nothing is pending. Used by the preview flow: builder edits sync via a 1s
 * debounce, so Ctrl+P right after an edit would otherwise preview the pre-edit server
 * copy. The saveFns handle (and toast) their own failures, so this never rejects.
 */
export async function flushDebouncedSave(formId: string): Promise<void> {
  const pending: Promise<unknown>[] = [];
  // Same explicit key set deleteForm clears — the debounce keys are `${formId}-${part}`.
  for (const part of ['fields', 'settings', 'theme', 'meta']) {
    const key = `${formId}-${part}`;
    const entry = debounceTimers[key];
    if (entry) {
      clearTimeout(entry.timer);
      delete debounceTimers[key];
      // The callback registers the write synchronously, so a simultaneous flush
      // can wait for the same request without sending it twice.
      pending.push(Promise.resolve(entry.saveFn()).catch(() => {}));
    } else {
      const active = saveTurns.get(key);
      if (active) pending.push(active);
    }
  }
  if (pending.length > 0) {
    await Promise.all(pending);
  }
}

/**
 * Drop a form's pending debounced saves WITHOUT running them, balancing the
 * 'Saving…' counter each pending debounce took. Used by the atomic private-form
 * publish: its single PUT carries fields+status+encryptionSchema, so a stale
 * debounced slice must not fire afterwards (it would lack the signed schema and
 * be refused with 409 manifest_required).
 */
export function discardPendingFormSaves(formId: string): void {
  for (const part of ['fields', 'settings', 'theme', 'meta']) {
    const key = `${formId}-${part}`;
    const entry = debounceTimers[key];
    if (!entry) continue;
    clearTimeout(entry.timer);
    delete debounceTimers[key];
    useFormStore.setState((s) => {
      const current = s.savingFormIds[formId] ?? 0;
      if (current <= 1) {
        const rest = { ...s.savingFormIds };
        delete rest[formId];
        return { savingFormIds: rest };
      }
      return { savingFormIds: { ...s.savingFormIds, [formId]: current - 1 } };
    });
  }
}

/**
 * Everything this copy of the form holds has just reached the server in one write that did not go
 * through the saves here (the private publish): nothing is left to send, or to report as not
 * saved. An edit made while that write was on its way has its own save waiting, and keeps it.
 */
export function markFormSaved(formId: string): void {
  if (['fields', 'settings', 'theme', 'meta'].some((part) => debounceTimers[`${formId}-${part}`])) return;
  unsavedMeta.delete(formId);
  useFormStore.setState((s) => {
    const saveErrors = { ...s.saveErrors };
    delete saveErrors[formId];
    return { saveErrors };
  });
}

/**
 * Flush a form's pending saves AND report the truth (audit FL-SAVE-001): run any pending
 * debounced saves now, then immediately retry any part whose save failed (this call or an
 * earlier one). `ok: false` means at least one slice of this form is NOT on the server —
 * callers that are about to announce success (publish, preview, navigation) must not.
 */
export async function flushFormSaves(formId: string): Promise<{ ok: boolean }> {
  await flushDebouncedSave(formId);
  const ok = await useFormStore.getState().retryFormSaves(formId);
  return { ok };
}

export const useFormStore = create<FormState>()(
  persist(
    (set, get) => {
    // Helper to sync a form field to the API with debouncing
    const markSaving = (formId: string, saving: boolean) => {
      set((s) => {
        const current = s.savingFormIds[formId] ?? 0;
        if (saving) {
          return { savingFormIds: { ...s.savingFormIds, [formId]: current + 1 } };
        }
        const next = current - 1;
        if (next > 0) {
          return { savingFormIds: { ...s.savingFormIds, [formId]: next } };
        }
        const rest = { ...s.savingFormIds };
        delete rest[formId];
        return { savingFormIds: rest };
      });
    };

    // Track the outcome of the last save of each part (FL-SAVE-001): a failure is STICKY in
    // saveErrors until a later save of the same part succeeds, so the UI can stay truthful.
    const recordSaveResult = (formId: string, part: SavePart, ok: boolean) => {
      set((s) => {
        const current = s.saveErrors[formId] ?? [];
        const next = ok ? current.filter((p) => p !== part) : current.includes(part) ? current : [...current, part];
        if (next.length === current.length && next.every((p, i) => p === current[i])) {
          return {};
        }
        const saveErrors = { ...s.saveErrors };
        if (next.length === 0) {
          delete saveErrors[formId];
        } else {
          saveErrors[formId] = next;
        }
        return { saveErrors };
      });
    };

    const keepFieldsRevision = (formId: string, saved?: Form) => {
      const fieldsRevision = saved?.fieldsRevision;
      if (fieldsRevision) {
        set((s) => ({ forms: s.forms.map((f) => (f.id === formId ? { ...f, fieldsRevision } : f)) }));
      }
    };

    // THE one server write for a form slice — every debounced sync and every retry/flush
    // funnels through here so success/failure is recorded exactly once per attempt.
    // api.updateForm returns { error } as a VALUE on HTTP/network/quota failure (it doesn't
    // throw), so failures are checked explicitly — otherwise they were silent and the
    // indicator falsely flipped to "saved" while the optimistic edit (not persisted in API
    // mode; dropped on reload) was lost.
    const writeFormPart = async (formId: string, part: SavePart): Promise<boolean> => {
      const form = get().forms.find((f) => f.id === formId);
      if (!form) {
        return true; // deleted meanwhile — nothing left to save
      }
      // The fields replace whatever the server has, so a copy that lacks them has nothing to send:
      // an empty list from here is not an edit, it is every question of the form gone.
      if (part === 'fields' && !hasItsFields(form)) {
        logger.error(`Refused to save the fields of form ${formId}: this copy does not hold them.`);
        toast.error('Questions not saved', 'This page no longer had the form’s questions, so nothing was sent. Open the form and check your last change.');
        recordSaveResult(formId, part, false);
        // With the server's fields back in the copy, Retry has something true to send.
        await get().loadFullForm(formId, { force: true, fieldsOnly: true });
        return false;
      }
      // A full form read can finish during the write. Keep the edited keys marked
      // until acknowledged so the read cannot replace the values needed by Retry.
      const dirty = part === 'meta' ? unsavedMeta.get(formId) : undefined;
      const metaKeys = [...(dirty ?? [])];
      if (part === 'meta' && metaKeys.length === 0) {
        recordSaveResult(formId, part, true);
        return true;
      }
      try {
        // E2EE (review 2026-07-22, blocker 2): field changes on a PUBLISHED private
        // form must carry a freshly SIGNED schema in the same update — the server
        // refuses an unsigned fields change with 409 manifest_required. Sign first;
        // a locked vault fails the save loudly instead of persisting unsigned data.
        let encryptionSchema: unknown;
        if (part === 'fields' && form.status === 'published' && cloudSync() && !api.isDemoMode()) {
          try {
            const fc = await import('../lib/crypto/formCrypto');
            if (await fc.getFormPrivacy(formId)) {
              encryptionSchema = (await fc.signPrivateFormSchema(formId, JSON.stringify(form.fields)))?.encryptionSchema;
            }
          } catch (e) {
            logger.error(`Failed to sign the private form schema for ${formId}:`, e);
            toast.error('Private form not saved', e instanceof Error ? e.message : 'Unlock your vault and republish to save these changes.');
            recordSaveResult(formId, part, false);
            return false;
          }
        }
        let result;
        if (part === 'meta') {
          // Only what was changed here (see unsavedMeta). The Theme/Settings/Script/AI editors all
          // route through updateForm, so every key any of them sets is in META_KEYS: one left out
          // is dropped server-side with a "saved" toast. `fields` are synced separately via the
          // `-fields` debounce, so they are intentionally excluded.
          const changes = Object.fromEntries(metaKeys.map((key) => [key, form[key] ?? (CLEARED_BY_NULL.has(key) ? null : undefined)]));
          result = await api.updateForm(formId, changes as Partial<Form>);
        } else {
          result = await api.updateForm(formId, {
            [part]: form[part],
            // What the fields were when this copy got them: a save from a copy another tab or
            // device has since moved on from is refused, not left to overwrite what they did.
            ...(part === 'fields' && form.fieldsRevision ? { expectedFieldsRevision: form.fieldsRevision } : {}),
            ...(encryptionSchema ? { encryptionSchema } : {}),
          } as Partial<Form>);
        }
        if (result.error) {
          if (result.code === 'manifest_invalid' && encryptionSchema) {
            import('../lib/crypto/formCrypto').then((fc) => fc.forgetFormKeys(formId)).catch(() => {});
          }
          logger.error(`Failed to save form ${part} to server:`, result.error);
          toast.error('Failed to save changes', typeof result.error === 'string' ? result.error : 'Your changes may not be saved. Please try again.');
          recordSaveResult(formId, part, false);
          // No answer came back, so this may have landed, and the retry would be refused as
          // someone else's change. The retry doesn't say what it started from.
          if (part === 'fields' && result.status === undefined) {
            set((s) => ({ forms: s.forms.map((f) => (f.id === formId ? { ...f, fieldsRevision: undefined } : f)) }));
          }
          return false;
        }
        // A newly signed manifest was committed server-side — drop cached manifest history so
        // subsequent edits increment from the new version and new submissions decrypt cleanly.
        if (encryptionSchema) {
          const fc = await import('../lib/crypto/formCrypto');
          fc.forgetFormKeys(formId);
        }
        if (dirty && dirty === unsavedMeta.get(formId)) {
          // A later edit made while this request was pending has its own save.
          const current = get().forms.find((f) => f.id === formId);
          for (const key of metaKeys) {
            if (current && current[key] === form[key]) dirty.delete(key);
          }
          if (!dirty.size) unsavedMeta.delete(formId);
        }
        if (part === 'fields') keepFieldsRevision(formId, result.data?.form);
        recordSaveResult(formId, part, true);
        return true;
      } catch (error) {
        logger.error(`Failed to save form ${part} to server:`, error);
        toast.error('Failed to save changes', 'Your changes may not be saved. Please try again.');
        recordSaveResult(formId, part, false);
        return false;
      }
    };

    // One save of a form's fields at a time, in order: each names the state it started from, so
    // one sent before the last came back would be refused as if another tab had made it. The same
    // for the meta part: each sends only its own changes, so one that lands must not clear the
    // error of an earlier one that then fails.
    const saveFormPart = (formId: string, part: SavePart): Promise<boolean> => {
      const key = `${formId}-${part}`;
      const turn = (saveTurns.get(key) ?? Promise.resolve(true))
        .then(() => writeFormPart(formId, part))
        .finally(() => {
          if (saveTurns.get(key) === turn) saveTurns.delete(key);
        });
      saveTurns.set(key, turn);
      return turn;
    };

    // Whether edits sync to the server: cloud mode, OR a platform admin acting on
    // another user's account (acting always syncs through the acting-as mirror,
    // even when the admin's OWN storage mode is 'local' — the owner's data lives
    // server-side regardless). Demo never overlaps (demo accounts can't be admins).
    const cloudSync = () => get().storageMode === 'api' || api.isAdminActing();

    const syncFormField = (formId: string, field: 'fields' | 'settings' | 'theme') => {
      // Demo overlay writes nothing to the server; the optimistic edit lives in the (persisted) store.
      if (cloudSync() && !api.isDemoMode()) {
        const key = `${formId}-${field}`;
        // Only count a NEW in-flight save. Rapid edits collapse into a single
        // debounced flush (the pending timer is replaced, its callback never
        // runs), so incrementing per keystroke while the flush decrements once
        // left the per-form 'Saving…' counter stuck above zero forever.
        if (!debounceTimers[key]) {
          markSaving(formId, true);
        }
        debouncedSave(key, async () => {
          try {
            await saveFormPart(formId, field);
          } finally {
            markSaving(formId, false);
          }
        });
      }
    };

    // Empty, untitled forms are deliberate drafts. Only an explicit delete
    // action may remove them; loading the workspace must preserve them.

    // ---- In-builder undo/redo (per form; ephemeral — never persisted) ----
    const HISTORY_CAP = 50;
    // Consecutive edits to the SAME field coalesce into one undo entry so typing a
    // label isn't one history step per keystroke. Structural ops + selection reset it.
    let historyCoalesceKey: string | null = null;
    const cloneFields = (fields: FormField[]): FormField[] => JSON.parse(JSON.stringify(fields));
    // Snapshot the current field array before a mutation so it can be undone. Every field mutation
    // comes through here first (undo and redo only after one that did), so it is also where a
    // complete form records that it is, before the edit can leave it short of its `fieldCount`.
    const pushHistory = (formId: string) => {
      const form = get().forms.find((f) => f.id === formId);
      if (!form) return;
      const complete = hasItsFields(form);
      set((state) => {
        const h = state.fieldHistory[formId] ?? { past: [], future: [] };
        const past = [...h.past, cloneFields(form.fields)];
        if (past.length > HISTORY_CAP) past.shift();
        return {
          fieldHistory: { ...state.fieldHistory, [formId]: { past, future: [] } },
          ...(complete ? { forms: state.forms.map((f) => (f.id === formId ? ({ ...f, _fieldsLoaded: true } as Form) : f)) } : {}),
        };
      });
    };

    return ({
      forms: [],
      activeFormId: null,
      selectedFieldId: null,
      fieldHistory: {},
      isLoading: false,
      error: null,
      storageMode: 'local' as StorageMode,
      pendingDeletions: [],
      deviceFormsOwner: null,
      isInitialized: false,
      savingFormIds: {} as Record<string, number>,
      saveErrors: {} as Record<string, SavePart[]>,

      initialize: async () => {
        if (get().isInitialized || get().isLoading) return;
        // This tab read where the forms are kept as it was loaded. Another tab of the account may
        // have moved them to the cloud since, which is where a signed-in account starts: this one
        // would go on with the device's list, empty, and its forms would seem gone.
        if (get().storageMode === 'local' && currentSessionOwner() !== null && savedStorageMode() === 'api') {
          set({ storageMode: 'api', saveErrors: {} });
        }
        const state = get();

        // Local forms have already been restored by the persist middleware.
        // An anonymous health check here could outlive sign-in, leaving the
        // new session's cloud initialization blocked by the old loading flag.
        if (state.storageMode === 'local') {
          set({ isInitialized: true, error: null });
          return;
        }

        // Session-generation guard (audit FL-11): forms fetched under the user who
        // STARTED this initialize must never land in (persisted) state after a
        // logout/account switch happened mid-flight.
        const gen = currentSessionGeneration();
        // With no forms here (after a sign-in) a save that failed has no edit left to send again.
        set({ isLoading: true, error: null, ...(state.forms.length === 0 ? { saveErrors: {} } : {}) });

        try {
          // Load ALL forms from API (paged) so My Forms' per-app grouping sees every form. The read
          // says by itself whether the server is there: asking /health first only put it off.
          const forms = await fetchAllForms();
          if (!isSessionGenerationCurrent(gen)) return;
          if (forms !== null) {
            // Keep any demo-created (browser-only) forms alongside the server's seeded forms.
            set({
              forms: mergeFormList(forms, state, get()),
              isLoading: false,
              isInitialized: true,
              error: null,
            });
            firstLoad = { forms: get().forms, at: Date.now() };
            return;
          }
          // fetchAllForms() returned null: the READ FAILED. In cloud mode the persist
          // layer holds no forms, so falling through silently leaves forms: [] with no
          // error — indistinguishable from a brand-new account, and the Dashboard duly
          // showed a first-time-user hero to an owner whose 47 forms had just failed to
          // load. Record the failure so consumers can tell "empty" from "broken".
          set({ error: 'Failed to load forms', isLoading: false, isInitialized: true });
        } catch (error) {
          if (!isSessionGenerationCurrent(gen)) return;
          logger.error('Failed to initialize form store:', error);
          toast.error('Loading Error', 'Failed to load forms. Using local storage.');
          set({
            error: 'Failed to load forms',
            isLoading: false,
            isInitialized: true,
          });
        }
      },

      setStorageMode: (mode: StorageMode) => {
        clearAllDebounceTimers();
        set({ storageMode: mode, isInitialized: false, saveErrors: {} });
        try { localStorage.setItem('formlogic_storage_mode', mode); } catch { /* private browsing */ }
        get().initialize();
      },

      refreshForms: async () => {
        const state = get();
        const acting = api.isAdminActing();
        // Acting mode always refreshes (the OWNER's forms via the acting-as
        // mirror), regardless of the admin's own storage mode.
        if (state.storageMode !== 'api' && !acting) return;

        const gen = currentSessionGeneration();
        set({ isLoading: true });
        try {
          const forms = await fetchAllForms();
          if (!isSessionGenerationCurrent(gen)) return;
          // The forms moved to this device meanwhile, with their fields: rows would take those out.
          if (get().storageMode !== 'api' && !api.isAdminActing()) {
            set({ isLoading: false });
            return;
          }
          if (forms !== null) {
            const fetched = acting
              ? forms.map((f) => ({ ...f, _adminForeign: true } as Form))
              : forms;
            // Clear `error` on success: it is what the Dashboard and Forms list read to
            // decide between "you have no forms" and "we couldn't load them", so a
            // successful retry has to retract the failure.
            set({ forms: mergeFormList(fetched, state, get()), isLoading: false, error: null });
          } else {
            set({ error: 'Failed to load forms', isLoading: false });
          }
        } catch (error) {
          if (!isSessionGenerationCurrent(gen)) return;
          logger.error('Failed to refresh forms:', error);
          toast.error('Refresh Failed', 'Could not refresh forms from server.');
          set({ error: 'Failed to load forms', isLoading: false });
        }
      },

      createForm: async (title, description) => {
        // Apply the user's "Default Form Settings" preferences (Settings page) to
        // new forms so those controls actually take effect.
        const prefOverrides: Partial<Form['settings']> = {};
        try {
          const stored = localStorage.getItem('formlogic_user_preferences');
          if (stored) {
            const p = JSON.parse(stored) as Record<string, unknown>;
            if (typeof p.showProgressBar === 'boolean') prefOverrides.showProgressBar = p.showProgressBar;
            if (typeof p.allowBackNavigation === 'boolean') prefOverrides.allowBackNavigation = p.allowBackNavigation;
          }
        } catch { /* ignore malformed prefs */ }

        // Demo account: create the form in-browser only (prefixed id → persisted locally + never
        // synced to the shared server), so "create a form" works without hitting the read-only API.
        const demo = api.isDemoMode();
        const form: Form = {
          id: demo ? DEMO_LOCAL_FORM_PREFIX + uuidv4() : uuidv4(),
          title,
          description,
          fields: [],
          settings: { ...defaultSettings, ...prefOverrides },
          theme: { ...defaultTheme },
          createdAt: new Date().toISOString(),
          updatedAt: new Date().toISOString(),
          status: 'draft',
          responseCount: 0,
        };

        // Optimistic update
        set((s) => ({ forms: [...s.forms, form] }));

        // If syncing to a server (cloud mode or admin acting on an owner's account,
        // never the demo overlay), also create there.
        if (cloudSync() && !demo) {
          const gen = currentSessionGeneration();
          try {
            const result = await api.createForm(form);
            if (!isSessionGenerationCurrent(gen)) return null;
            if (result.error) {
              // Rollback optimistic update
              set((s) => ({ forms: s.forms.filter((f) => f.id !== form.id) }));
              logger.error('Failed to create form on server:', result.error);
              toast.error('Failed to create form', typeof result.error === 'string' ? result.error : 'Please try again');
              return null;
            } else if (result.data) {
              // Update with server response (may have different ID)
              const created = api.isAdminActing()
                ? ({ ...(result.data.form as Form), _adminForeign: true } as Form)
                : (result.data.form as Form);
              set((s) => ({
                forms: s.forms.map((f) =>
                  f.id === form.id ? created : f
                ),
              }));
              return created;
            }
          } catch (error) {
            if (!isSessionGenerationCurrent(gen)) return null;
            // Rollback optimistic update
            set((s) => ({ forms: s.forms.filter((f) => f.id !== form.id) }));
            logger.error('Failed to create form on server:', error);
            toast.error('Failed to create form', 'Please check your connection and try again');
            return null;
          }
        }

        return form;
      },

      updateForm: async (id, updates) => {
        const state = get();

        // Optimistic update
        set((s) => ({
          forms: s.forms.map((form) =>
            form.id === id
              ? { ...form, ...updates, updatedAt: new Date().toISOString() }
              : form
          ),
        }));

        // If syncing to a server (cloud mode or admin acting; not the demo overlay),
        // sync current form state (debounced).
        // Demo edits stay in-browser (persisted for demo-local forms; in-session for seeded ones).
        // Uses a separate debounce key to avoid conflicts with field/settings/theme syncs
        // Reads fresh state inside the callback to avoid stale closures dropping earlier updates
        if ((state.storageMode === 'api' || api.isAdminActing()) && !api.isDemoMode()) {
          const key = `${id}-meta`;
          noteUnsavedMeta(id, META_KEYS.filter((k) => k in updates));
          // Count only a new in-flight save (see syncFormField) so the spinner
          // clears once the debounced flush completes.
          if (!debounceTimers[key]) {
            markSaving(id, true);
          }
          debouncedSave(key, async () => {
            try {
              await saveFormPart(id, 'meta');
            } finally {
              markSaving(id, false);
            }
          });
        }
      },

      retryFormSaves: async (id) => {
        const failed = get().saveErrors[id] ?? [];
        if (failed.length === 0) {
          return true;
        }
        if (!cloudSync() || api.isDemoMode()) {
          return true; // nothing syncs to a server in these modes
        }
        markSaving(id, true);
        try {
          const results = await Promise.all(failed.map((part) => saveFormPart(id, part)));
          return results.every(Boolean);
        } finally {
          markSaving(id, false);
        }
      },

      purgeAdminForeign: () => {
        const foreign = get().forms.filter((f) => (f as Form & { _adminForeign?: boolean })._adminForeign);
        if (foreign.length === 0) return;
        const ids = new Set(foreign.map((f) => f.id));
        for (const id of ids) {
          clearDebounceTimer(`${id}-fields`);
          clearDebounceTimer(`${id}-settings`);
          clearDebounceTimer(`${id}-theme`);
          clearDebounceTimer(`${id}-meta`);
        }
        set((s) => {
          const fieldHistory = { ...s.fieldHistory };
          const saveErrors = { ...s.saveErrors };
          const savingFormIds = { ...s.savingFormIds };
          for (const id of ids) {
            unsavedMeta.delete(id);
            delete fieldHistory[id];
            delete saveErrors[id];
            delete savingFormIds[id];
          }
          return {
            forms: s.forms.filter((f) => !ids.has(f.id)),
            fieldHistory,
            saveErrors,
            savingFormIds,
            activeFormId: s.activeFormId && ids.has(s.activeFormId) ? null : s.activeFormId,
          };
        });
      },

      setFormLocal: (id, updates) => {
        set((s) => ({
          forms: s.forms.map((form) => (form.id === id ? { ...form, ...updates } : form)),
        }));
      },

      deleteForm: async (id) => {
        const state = get();
        const formToDelete = state.forms.find((f) => f.id === id);

        // Clear any pending debounce timers for this form
        clearDebounceTimer(`${id}-fields`);
        clearDebounceTimer(`${id}-settings`);
        clearDebounceTimer(`${id}-theme`);
        clearDebounceTimer(`${id}-meta`);

        // Optimistic update (also drop any in-session undo history + sticky save errors)
        unsavedMeta.delete(id);
        set((s) => {
          const fieldHistory = { ...s.fieldHistory };
          delete fieldHistory[id];
          const saveErrors = { ...s.saveErrors };
          delete saveErrors[id];
          return {
            forms: s.forms.filter((form) => form.id !== id),
            activeFormId: s.activeFormId === id ? null : s.activeFormId,
            saveErrors,
            fieldHistory,
          };
        });

        // Demo overlay: the optimistic local removal is all we do — nothing is synced to the shared
        // server (demo-local forms disappear for good; seeded forms return on the next reload).
        if (api.isDemoMode()) {
          return;
        }

        // If syncing to a server (cloud mode or admin acting), also delete there
        if (state.storageMode === 'api' || api.isAdminActing()) {
          const gen = currentSessionGeneration();
          try {
            const result = await api.deleteForm(id);
            if (!isSessionGenerationCurrent(gen)) return;
            if (result.error && formToDelete) {
              // Rollback: restore the form
              set((s) => ({ forms: [...s.forms, formToDelete] }));
              const refused = typeof result.error === 'string' ? result.error : 'Please try again';
              // A form whose file is ruined can never be copied, and this is its only way out.
              toast.error('Failed to delete form', refused, result.code !== 'bin_unavailable' ? undefined : {
                action: {
                  label: 'Delete without a copy',
                  onClick: () => {
                    if (!isSessionGenerationCurrent(gen)) return;
                    if (!window.confirm(`Delete "${formToDelete.title}" without a copy? Its responses will be gone for good, with nothing in the Recycle bin.`)) return;
                    void api.deleteForm(id, { withoutCopy: true }).then((again) => {
                      if (!isSessionGenerationCurrent(gen)) return;
                      if (again.error) toast.error('Failed to delete form', typeof again.error === 'string' ? again.error : 'Please try again');
                      else set((s) => ({ forms: s.forms.filter((f) => f.id !== id) }));
                    }, () => toast.error('Failed to delete form', 'Please try again'));
                  },
                },
              });
            } else if (result.data?.trashed) {
              // trashed=false means an empty draft was purged — no restore to promise.
              toast.success('Moved to the recycle bin', 'You can restore it from Settings → Recycle bin for 30 days.');
            }
          } catch (error) {
            if (!isSessionGenerationCurrent(gen)) return;
            // Rollback: restore the form
            if (formToDelete) {
              set((s) => ({ forms: [...s.forms, formToDelete] }));
            }
            logger.error('Failed to delete form on server:', error);
            toast.error('Failed to delete form', 'Please try again');
          }
        } else {
          // Offline: queue the deletion so the next sync removes it from the server too — otherwise
          // the reload after reconnecting would bring the deleted form back.
          set((s) => ({
            pendingDeletions: s.pendingDeletions.includes(id) ? s.pendingDeletions : [...s.pendingDeletions, id],
          }));
        }
      },

      duplicateForm: async (id) => {
        const state = get();
        const form = state.forms.find((f) => f.id === id);
        if (!form) return null;

        // Keep the same field IDs since they're human-readable and unique per form
        const demo = api.isDemoMode();
        const newForm: Form = {
          ...form,
          id: demo ? DEMO_LOCAL_FORM_PREFIX + uuidv4() : uuidv4(),
          title: `${form.title} (Copy)`,
          settings: { ...form.settings, notifications: { ...form.settings.notifications } },
          theme: { ...form.theme },
          fields: form.fields.map((field) => ({
            ...field,
            properties: {
              ...field.properties,
              ...(field.properties.options
                ? { options: field.properties.options.map((o) => ({ ...o })) }
                : {}),
              ...(field.properties.displayFieldIds
                ? { displayFieldIds: [...field.properties.displayFieldIds] }
                : {}),
              ...(field.properties.searchFieldIds
                ? { searchFieldIds: [...field.properties.searchFieldIds] }
                : {}),
            },
            validation: field.validation?.map((v) => ({ ...v })),
            conditionalLogic: field.conditionalLogic ? { ...field.conditionalLogic } : undefined,
          })),
          createdAt: new Date().toISOString(),
          updatedAt: new Date().toISOString(),
          status: 'draft',
          responseCount: 0,
        };

        // Optimistic update
        set((s) => ({ forms: [...s.forms, newForm] }));

        // If syncing to a server (cloud mode or admin acting, not the demo overlay), duplicate there
        if (cloudSync() && !demo) {
          const gen = currentSessionGeneration();
          try {
            const result = await api.duplicateForm(id);
            if (!isSessionGenerationCurrent(gen)) return null;
            if (result.error) {
              set((s) => ({ forms: s.forms.filter((f) => f.id !== newForm.id) }));
              toast.error('Failed to duplicate form', typeof result.error === 'string' ? result.error : 'Please try again');
              return null;
            }
            if (result.data) {
              const duplicated = api.isAdminActing()
                ? ({ ...(result.data.form as Form), _adminForeign: true } as Form)
                : (result.data.form as Form);
              set((s) => ({
                forms: s.forms.map((f) =>
                  f.id === newForm.id ? duplicated : f
                ),
              }));
              return duplicated;
            }
          } catch (error) {
            if (!isSessionGenerationCurrent(gen)) return null;
            set((s) => ({ forms: s.forms.filter((f) => f.id !== newForm.id) }));
            logger.error('Failed to duplicate form on server:', error);
            toast.error('Failed to duplicate form', 'Please try again');
            return null;
          }
        }

        return newForm;
      },

      getForm: (id) => get().forms.find((f) => f.id === id),

      loadFullForm: async (id, opts) => {
        const state = get();
        const acting = api.isAdminActing();
        // Acting mode ALWAYS fetches (the owner's form via the acting-as mirror) —
        // the admin's own local-mode/demo shortcuts don't apply to foreign forms.
        if (!acting) {
          const held = state.forms.find((f) => f.id === id);
          // Demo-local forms exist only in the browser — never fetch them from the server (404).
          if (isDemoLocalFormId(id)) return held;
          // In local mode, the form is already fully loaded, unless it is a row of the forms list
          // from a switch to this device that did not load the fields first: shown as it is, it
          // reads as an empty form, and what the owner builds on that replaces the real one.
          if (state.storageMode !== 'api' && (!held || hasItsFields(held) || !api.isAuthenticated())) return held;
        }

        // Check if the form already has fields loaded (use _fieldsLoaded flag
        // since a form with 0 fields is valid and shouldn't trigger a refetch).
        // `force` bypasses the cache so callers (e.g. after a version restore)
        // can pull the server's current state.
        const existing = state.forms.find((f) => f.id === id);
        const keepsLocalEdits = !acting && state.storageMode !== 'api';
        if (!opts?.force) {
          if (existing && (existing as Form & { _fieldsLoaded?: boolean })._fieldsLoaded) return existing;
          if (existing && existing.fields.length > 0 && !keepsLocalEdits) return existing;
        }

        // Capture keys still pending when the read began. Their writes can land
        // before a stale response does. Also keep any changes made during the read.
        const pendingAtRead = new Set(unsavedMeta.get(id));
        const gen = currentSessionGeneration();
        try {
          const result = await api.getForm(id);
          if (!isSessionGenerationCurrent(gen)) return undefined;
          if (!result.error && result.data?.form) {
            if (opts?.onlyIf && !opts.onlyIf()) return get().forms.find((f) => f.id === id);
            const fullForm = {
              ...(result.data.form as Form),
              _fieldsLoaded: true,
              ...(acting ? { _adminForeign: true } : {}),
            } as Form;
            // Fields are wholesale-replaced from the server (incl. version restore), so
            // any in-session undo history is now incoherent — drop it (else Ctrl+Z would
            // restore pre-load fields and sync that stale state back to the server). If they
            // came back as they were, it still fits them.
            set((s) => {
              const fieldHistory = { ...s.fieldHistory };
              const heldRevision = s.forms.find((f) => f.id === id)?.fieldsRevision;
              if (!heldRevision || heldRevision !== fullForm.fieldsRevision) delete fieldHistory[id];
              // Upsert: a foreign form (or a deep-linked one) isn't in the list yet —
              // .map() alone would silently drop it and the builder would 404.
              const exists = s.forms.some((f) => f.id === id);
              const merged = (f: Form) => {
                // On this device the fields are all a row lacks: what the owner changed here stays.
                if (keepsLocalEdits) return { ...f, fields: fullForm.fields, _fieldsLoaded: true } as Form;
                if (opts?.fieldsOnly) return { ...f, fields: fullForm.fields, fieldsRevision: fullForm.fieldsRevision, _fieldsLoaded: true } as Form;
                // A name typed in the list and refused is only here, and Retry still has to send it.
                const unsaved = Object.fromEntries(META_KEYS
                  .filter(key => pendingAtRead.has(key) || unsavedMeta.get(id)?.has(key)
                    || (existing && existing[key] !== f[key]))
                  .map(key => [key, f[key]]));
                return { ...f, ...fullForm, ...unsaved };
              };
              return {
                forms: exists
                  ? s.forms.map((f) => (f.id === id ? merged(f) : f))
                  : [...s.forms, fullForm],
                fieldHistory,
              };
            });
            historyCoalesceKey = null;
            return fullForm;
          }
        } catch (error) {
          logger.error('Failed to load full form:', error);
        }
        return existing;
      },

      loadAllFullForms: async () => {
        if (api.isDemoMode()) return true;
        // While the list is loading, or after it failed, `forms` is not the account's forms.
        const listIsIn = () => { const { isInitialized, isLoading, error } = get(); return isInitialized && !isLoading && !error; };
        if (!listIsIn()) return false;
        const loaded = new Set<string>();
        for (const { id } of get().forms) {
          const form = await get().loadFullForm(id);
          if (!form || !hasItsFields(form)) return false;
          loaded.add(id);
        }
        // This takes one request per form, and a refresh in that time (a pack installed, a Retry)
        // puts rows without fields back. So what counts is the store now, not what the loop saw.
        if (!listIsIn() || get().forms.some((f) => !hasItsFields(f))) return false;
        // Marked, so a field deleted later doesn't read as a copy with too few.
        set((s) => ({ forms: s.forms.map((f) => (loaded.has(f.id) ? ({ ...f, _fieldsLoaded: true } as Form) : f)) }));
        return true;
      },

      setActiveForm: (id) => { historyCoalesceKey = null; set({ activeFormId: id, selectedFieldId: null }); },

      addField: (formId, fieldData) => {
        const form = get().forms.find((f) => f.id === formId);
        if (!form) throw new Error('Form not found');

        pushHistory(formId);
        historyCoalesceKey = null;

        // Generate human-friendly ID from label
        const existingIds = form.fields.map((f) => f.id);
        const fieldId = generateFieldId(fieldData.label, existingIds);

        const field: FormField = {
          ...fieldData,
          id: fieldId,
          order: form.fields.length,
        };

        set((state) => ({
          forms: state.forms.map((f) =>
            f.id === formId
              ? {
                  ...f,
                  fields: [...f.fields, field],
                  updatedAt: new Date().toISOString(),
                }
              : f
          ),
        }));

        syncFormField(formId, 'fields');

        return field;
      },

      addFields: (formId, fieldsData) => {
        const form = get().forms.find((f) => f.id === formId);
        if (!form) throw new Error('Form not found');
        if (fieldsData.length === 0) return [];

        // One history snapshot for the whole batch so it undoes as a single step.
        pushHistory(formId);
        historyCoalesceKey = null;

        const existingIds = form.fields.map((f) => f.id);
        let order = form.fields.length;
        const newFields: FormField[] = fieldsData.map((fd) => {
          const fieldId = generateFieldId(fd.label, existingIds);
          existingIds.push(fieldId); // keep subsequent ids unique within the batch
          return { ...fd, id: fieldId, order: order++ };
        });

        set((state) => ({
          forms: state.forms.map((f) =>
            f.id === formId
              ? { ...f, fields: [...f.fields, ...newFields], updatedAt: new Date().toISOString() }
              : f
          ),
        }));

        syncFormField(formId, 'fields');

        return newFields;
      },

      setFields: (formId, fields) => {
        const form = get().forms.find((f) => f.id === formId);
        if (!form) throw new Error('Form not found');

        // One undo step; replaces the whole field set. Used by AI edit mode — the AI returns the
        // full modified list, preserving ids for fields it kept so responses/logic stay valid.
        pushHistory(formId);
        historyCoalesceKey = null;

        const normalized = fields.map((f, i) => ({ ...f, order: i }));
        set((state) => ({
          forms: state.forms.map((f) =>
            f.id === formId ? { ...f, fields: normalized, updatedAt: new Date().toISOString() } : f
          ),
        }));

        syncFormField(formId, 'fields');
      },

      updateField: (formId, fieldId, updates) => {
        // Coalesce consecutive edits to the same field into a single undo entry.
        const key = `${formId}:${fieldId}`;
        if (historyCoalesceKey !== key) {
          pushHistory(formId);
          historyCoalesceKey = key;
        }
        set((state) => ({
          forms: state.forms.map((form) =>
            form.id === formId
              ? {
                  ...form,
                  fields: form.fields.map((field) =>
                    field.id === fieldId ? { ...field, ...updates } : field
                  ),
                  updatedAt: new Date().toISOString(),
                }
              : form
          ),
        }));

        syncFormField(formId, 'fields');
      },

      deleteField: (formId, fieldId) => {
        pushHistory(formId);
        historyCoalesceKey = null;
        // Match the deleted field as a whole token so deleting "email" doesn't also
        // wipe conditional/calc logic that references a sibling like "email_address"
        // (a plain substring `.includes` did exactly that). Quoted text is not read as a
        // field: `contact_method == "email"` compares against an option's value, and removing
        // that rule with the Email field left its field showing for every answer.
        const escaped = fieldId.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        const withoutQuoted = (expr: string) => expr.replace(/"(?:[^"\\]|\\.)*"|'(?:[^'\\]|\\.)*'/g, '""');
        const refsDeletedField = (expr: string) => new RegExp(`\\b${escaped}\\b`).test(withoutQuoted(expr));
        set((state) => ({
          forms: state.forms.map((form) => {
            if (form.id !== formId) return form;
            return {
              ...form,
              fields: form.fields
                .filter((field) => field.id !== fieldId)
                .map((field, index) => {
                  let updated = { ...field, order: index };
                  // Clear conditional logic that references the deleted field
                  if (updated.conditionalLogic?.expression &&
                      refsDeletedField(updated.conditionalLogic.expression)) {
                    updated = { ...updated, conditionalLogic: undefined };
                  }
                  // Clear calculation expressions that reference the deleted field
                  if (updated.properties?.calculationExpression &&
                      refsDeletedField(updated.properties.calculationExpression)) {
                    updated = { ...updated, properties: { ...updated.properties, calculationExpression: undefined } };
                  }
                  return updated;
                }),
              updatedAt: new Date().toISOString(),
            };
          }),
          selectedFieldId:
            state.selectedFieldId === fieldId ? null : state.selectedFieldId,
        }));

        syncFormField(formId, 'fields');
      },

      duplicateField: (formId, fieldId) => {
        const form = get().forms.find((f) => f.id === formId);
        if (!form) return null;

        const field = form.fields.find((f) => f.id === fieldId);
        if (!field) return null;

        pushHistory(formId);
        historyCoalesceKey = null;

        // Generate new ID for duplicated field
        const existingIds = form.fields.map((f) => f.id);
        const newFieldId = generateFieldId(`${field.label} copy`, existingIds);
        const fieldIndex = form.fields.findIndex((f) => f.id === fieldId);

        const newField: FormField = {
          ...field,
          id: newFieldId,
          label: `${field.label} (Copy)`,
          order: fieldIndex + 1,
          // Deep copy properties to avoid shared references with the original
          properties: {
            ...field.properties,
            ...(field.properties.options
              ? { options: field.properties.options.map((o) => ({ ...o })) }
              : {}),
            ...(field.properties.displayFieldIds
              ? { displayFieldIds: [...field.properties.displayFieldIds] }
              : {}),
            ...(field.properties.searchFieldIds
              ? { searchFieldIds: [...field.properties.searchFieldIds] }
              : {}),
          },
          // Deep copy validation rules to avoid shared mutable references
          validation: field.validation?.map((v) => ({ ...v })),
          // Deep copy conditional logic
          conditionalLogic: field.conditionalLogic ? { ...field.conditionalLogic } : undefined,
        };

        // Insert the new field right after the original
        const newFields = [...form.fields];
        newFields.splice(fieldIndex + 1, 0, newField);

        // Update order for all fields after the insertion
        const reorderedFields = newFields.map((f, index) => ({ ...f, order: index }));

        set((state) => ({
          forms: state.forms.map((f) =>
            f.id === formId
              ? {
                  ...f,
                  fields: reorderedFields,
                  updatedAt: new Date().toISOString(),
                }
              : f
          ),
          selectedFieldId: newFieldId,
        }));

        syncFormField(formId, 'fields');

        return newField;
      },

      reorderFields: (formId, fieldIds) => {
        pushHistory(formId);
        historyCoalesceKey = null;
        set((state) => ({
          forms: state.forms.map((form) => {
            if (form.id !== formId) return form;

            const fieldMap = new Map(form.fields.map((f) => [f.id, f]));
            const reorderedFields = fieldIds
              .map((id, index) => {
                const field = fieldMap.get(id);
                return field ? { ...field, order: index } : null;
              })
              .filter((f): f is FormField => f !== null);

            // Append any fields missing from fieldIds to prevent silent data loss
            const reorderedSet = new Set(fieldIds);
            for (const field of form.fields) {
              if (!reorderedSet.has(field.id)) {
                reorderedFields.push({ ...field, order: reorderedFields.length });
              }
            }

            return {
              ...form,
              fields: reorderedFields,
              updatedAt: new Date().toISOString(),
            };
          }),
        }));

        syncFormField(formId, 'fields');
      },

      setSelectedField: (fieldId) => { historyCoalesceKey = null; set({ selectedFieldId: fieldId }); },

      undoFields: (formId) => {
        const h = get().fieldHistory[formId];
        if (!h || h.past.length === 0) return;
        const form = get().forms.find((f) => f.id === formId);
        if (!form) return;
        historyCoalesceKey = null;
        const current = cloneFields(form.fields);
        const prev = h.past[h.past.length - 1];
        set((state) => ({
          forms: state.forms.map((f) =>
            f.id === formId ? { ...f, fields: cloneFields(prev), updatedAt: new Date().toISOString() } : f
          ),
          fieldHistory: { ...state.fieldHistory, [formId]: { past: h.past.slice(0, -1), future: [...h.future, current] } },
          // Keep the selection only if the restored state still contains it.
          selectedFieldId: prev.some((fl) => fl.id === state.selectedFieldId) ? state.selectedFieldId : null,
        }));
        syncFormField(formId, 'fields');
      },

      redoFields: (formId) => {
        const h = get().fieldHistory[formId];
        if (!h || h.future.length === 0) return;
        const form = get().forms.find((f) => f.id === formId);
        if (!form) return;
        historyCoalesceKey = null;
        const current = cloneFields(form.fields);
        const next = h.future[h.future.length - 1];
        set((state) => ({
          forms: state.forms.map((f) =>
            f.id === formId ? { ...f, fields: cloneFields(next), updatedAt: new Date().toISOString() } : f
          ),
          fieldHistory: { ...state.fieldHistory, [formId]: { past: [...h.past, current], future: h.future.slice(0, -1) } },
          selectedFieldId: next.some((fl) => fl.id === state.selectedFieldId) ? state.selectedFieldId : null,
        }));
        syncFormField(formId, 'fields');
      },

      updateFormSettings: (formId, settings) => {
        set((state) => ({
          forms: state.forms.map((form) =>
            form.id === formId
              ? {
                  ...form,
                  settings: { ...form.settings, ...settings },
                  updatedAt: new Date().toISOString(),
                }
              : form
          ),
        }));

        syncFormField(formId, 'settings');
      },

      updateFormTheme: (formId, theme) => {
        set((state) => ({
          forms: state.forms.map((form) =>
            form.id === formId
              ? {
                  ...form,
                  theme: { ...form.theme, ...theme },
                  updatedAt: new Date().toISOString(),
                }
              : form
          ),
        }));

        syncFormField(formId, 'theme');
      },

      // Sync all local forms to API
      syncToApi: async () => {
        const state = get();
        const errors: string[] = [];
        const conflicts: SyncConflict[] = [];
        let synced = 0;
        let unchanged = 0;

        // The shared Demo account never syncs to the server — its forms stay in the browser.
        if (api.isDemoMode()) {
          return { success: true, synced: 0, unchanged: state.forms.length, deleted: 0, conflicts: [], errors: [] };
        }

        // The server returns MySQL datetimes ("Y-m-d H:i:s", UTC); offline edits re-stamp updatedAt
        // to an ISO string (toISOString, has 'T'+'Z'). Normalize both to a UTC ISO for comparison,
        // and use the 'T' marker to tell a real offline edit apart from an untouched loaded value.
        const toUtc = (s: string) => (s.includes('T') ? s : s.replace(' ', 'T') + 'Z');
        const wasEditedOffline = (s: string) => s.includes('T');

        for (const form of state.forms) {
          try {
            const existingResult = await api.getForm(form.id);
            const serverForm = existingResult.data?.form;

            // FL-SYNC-001: only a DEFINITIVE 404 means "new form made offline". A 401/5xx/
            // network failure is unknowable — creating here could duplicate or overwrite a
            // form that exists; leave it untouched and let the next sync retry.
            if (existingResult.error && existingResult.status !== 404) {
              errors.push(`Could not check "${form.title}" on the server (${existingResult.error}) — left untouched for the next sync`);
              continue;
            }

            if (!serverForm) {
              // New form made offline → create it on the server.
              const createResult = await api.createForm(form);
              if (createResult.error) {
                errors.push(`Failed to sync "${form.title}": ${createResult.error}`);
              } else {
                synced++;
              }
              continue;
            }

            const localStr = form.updatedAt || '';
            const serverStr = serverForm.updatedAt || '';

            // Identical timestamp string → untouched on both sides → nothing to do.
            if (localStr === serverStr) {
              unchanged++;
              continue;
            }

            const localT = Date.parse(toUtc(localStr));
            const serverT = Date.parse(toUtc(serverStr));
            // Only treat local as newer when BOTH timestamps parse and local is
            // genuinely later. An unparseable timestamp is ambiguous — falling
            // through to the conflict / keep-cloud branches below is safe, whereas
            // the old "NaN ⇒ local wins" default silently clobbered a newer cloud
            // copy with stale local data.
            const bothParsed = !Number.isNaN(localT) && !Number.isNaN(serverT);
            const localIsNewer = bothParsed && localT > serverT;

            if (localIsNewer) {
              // Local holds the most recent edit → push it.
              const updateResult = await api.updateForm(form.id, forServer(form));
              if (updateResult.error) {
                errors.push(`Failed to update "${form.title}": ${updateResult.error}`);
              } else {
                keepFieldsRevision(form.id, updateResult.data?.form);
                synced++;
              }
            } else if (wasEditedOffline(localStr)) {
              // The cloud copy is newer than this form's offline edit → BOTH changed since they were
              // last in sync. Don't silently clobber either side; defer to the user.
              conflicts.push({
                id: form.id,
                title: form.title,
                localUpdatedAt: localStr,
                serverUpdatedAt: serverStr,
              });
            } else {
              // Local was never edited offline (still the old loaded value) and the cloud moved on →
              // keep the cloud version (the reload after switching pulls it). Nothing to push.
              unchanged++;
            }
          } catch (error) {
            errors.push(`Error syncing "${form.title}": ${error}`);
          }
        }

        // Propagate offline deletions: remove from the server the forms deleted while offline, so
        // they don't reappear on reload. FL-SYNC-001: only success or a definitive 404 (already
        // gone) clears the entry — a 401/5xx/network failure used to be silently DROPPED from
        // the outbox, so the form resurrected on the next reload; now it stays queued and is
        // retried on the next sync.
        let deleted = 0;
        const stillPending: string[] = [];
        for (const delId of get().pendingDeletions) {
          try {
            const res = await api.deleteForm(delId);
            if (!res.error) {
              deleted++;
            } else if (res.status !== 404) {
              stillPending.push(delId);
              errors.push(`Could not remove a deleted form from the server (${res.error}) — will retry on the next sync`);
            }
          } catch (e) {
            stillPending.push(delId);
            errors.push(`Error removing a deleted form: ${e}`);
          }
        }
        set({ pendingDeletions: stillPending });

        return { success: errors.length === 0, synced, unchanged, deleted, conflicts, errors };
      },

      syncConflicts: null,
      syncSwitchAfter: false,

      setSyncConflicts: (conflicts, switchAfter = false) => {
        set({ syncConflicts: conflicts, syncSwitchAfter: switchAfter });
      },

      resolveSyncConflicts: async (decisions) => {
        // FL-SYNC-001: a conflict only counts as RESOLVED when its chosen operation was
        // acknowledged. Failures keep the conflict (and both copies) intact for a retry,
        // and a reconnect only switches to cloud once every conflict actually resolved —
        // a failed 'keep mine' must never be followed by a server reload that clobbers it.
        const { syncConflicts: conflicts, syncSwitchAfter: switchAfter } = get();
        const unresolved: SyncConflict[] = [];
        const failures: string[] = [];
        for (const c of conflicts ?? []) {
          const choice = decisions[c.id] ?? 'mine';
          try {
            if (choice === 'mine') {
              // Keep the offline version → push it over the cloud copy.
              const form = get().forms.find((f) => f.id === c.id);
              if (form) {
                const result = await api.updateForm(form.id, forServer(form));
                if (result.error) {
                  unresolved.push(c);
                  failures.push(`"${c.title}": ${result.error}`);
                  continue;
                }
                keepFieldsRevision(form.id, result.data?.form);
              }
            } else {
              // Keep the cloud version → pull it into the local store so it reflects the choice.
              const res = await api.getForm(c.id);
              if (res.error || !res.data?.form) {
                unresolved.push(c);
                failures.push(`"${c.title}": ${res.error ?? 'cloud copy unavailable'}`);
                continue;
              }
              set((s) => ({ forms: s.forms.map((f) => (f.id === c.id ? ({ ...res.data!.form, _fieldsLoaded: true } as Form) : f)) }));
            }
          } catch (e) {
            logger.error(`Failed to resolve conflict for "${c.title}":`, e);
            unresolved.push(c);
            failures.push(`"${c.title}": ${e instanceof Error ? e.message : 'network error'}`);
          }
        }
        if (unresolved.length > 0) {
          set({ syncConflicts: unresolved });
          toast.error(
            'Some conflicts could not be applied',
            `${unresolved.length} form${unresolved.length === 1 ? '' : 's'} failed — both copies are untouched. Retry, or dismiss to keep working offline. (${failures[0]})`
          );
          return;
        }
        set({ syncConflicts: null, syncSwitchAfter: false });
        // For a reconnect, finish switching to cloud (reloads everything from the server).
        if (switchAfter) {
          get().setStorageMode('api');
        }
      },

      // Save a specific form to API
      saveFormToApi: async (formId: string) => {
        const form = get().forms.find((f) => f.id === formId);
        if (!form) return false;

        try {
          const existingResult = await api.getForm(formId);

          if (existingResult.error || !existingResult.data) {
            const createResult = await api.createForm(form);
            return !createResult.error;
          } else {
            const updateResult = await api.updateForm(formId, forServer(form));
            keepFieldsRevision(formId, updateResult.data?.form);
            return !updateResult.error;
          }
        } catch {
          return false;
        }
      },
    });
    },
    {
      name: 'formlogic-forms',
      // Writes are frozen while a platform admin is acting on another user's
      // account — the owner's forms must never land in the admin's snapshot.
      storage: frozenWhileActing((): boolean => besideDeviceForms(useFormStore.getState().storageMode)),
      partialize: (state) => ({
        // The shared demo catalogue is server-backed even when the wider session
        // uses local mode. Persist only forms this browser actually created there;
        // caching every seeded demo form can exceed localStorage's small quota.
        // Outside the demo, local mode persists everything and API mode keeps only
        // demo-created forms so they survive reload alongside server data.
        // _adminForeign forms (another owner's, loaded while acting) never persist in either mode.
        forms: (
          api.isDemoMode() || state.storageMode !== 'local'
            ? state.forms.filter((f) => isDemoLocalFormId(f.id))
            : state.forms
        )
          .filter((f) => !(f as Form & { _adminForeign?: boolean })._adminForeign),
        storageMode: state.storageMode,
        // Persist offline deletions so they survive a refresh until the next sync propagates them.
        pendingDeletions: state.pendingDeletions,
        deviceFormsOwner: state.deviceFormsOwner,
      }),
      onRehydrateStorage: () => {
        return (state) => {
          // Restore storage mode from localStorage without triggering initialize()
          // (initialization is handled by AppInitializer after auth is ready)
          const savedMode = savedStorageMode();
          if (state) {
            useFormStore.setState({
              forms: dedupeFormsById(state.forms ?? []),
              ...(savedMode === 'api' || savedMode === 'local' ? { storageMode: savedMode } : {}),
            });
          }
        };
      },
    }
  )
);

// Demo overlay bridge: demo-created (demolocal_) forms live ONLY in this store, but the
// custom-screen Studio/Play pages read + save through api.getForm/updateForm — this
// resolver lets those api calls serve the store's copy in demo mode. Registered here
// (not imported by api.ts) because formStore already imports api — the reverse import
// would be circular. updateForm's demo branch persists locally and never hits the server.
// The typeof guard keeps test suites that vi.mock('../lib/api') with a partial fake
// importable — the bridge is production wiring, not something every mock must model.
if (typeof api.registerDemoLocalForms === 'function') {
  api.registerDemoLocalForms({
    list: () => dedupeFormsById(
      useFormStore.getState().forms.filter((form) => isDemoLocalFormId(form.id)),
    ),
    get: (id) => useFormStore.getState().forms.find((f) => f.id === id),
    update: async (id, updates) => {
      const store = useFormStore.getState();
      if (!store.forms.some((f) => f.id === id)) return undefined;
      await store.updateForm(id, updates);
      return useFormStore.getState().forms.find((f) => f.id === id);
    },
  });
}
