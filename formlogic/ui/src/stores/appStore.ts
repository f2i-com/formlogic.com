import { create } from 'zustand';
import { persist } from 'zustand/middleware';
import { api } from '../lib/api';
import { frozenWhileActing } from '../lib/adminFrozenStorage';
import { currentSessionGeneration, isSessionGenerationCurrent } from '../lib/sessionGeneration';
import { forServer, useFormStore } from './formStore';
import { toast } from './toastStore';
import type { App, AppForm, AppListItem, AppRole, AppSettings } from '../types/app';

type CreateAppInput = Omit<Partial<App>, 'settings'> & {
  settings?: Partial<AppSettings>;
  formIds?: string[];
};

interface AppState {
  apps: AppListItem[];
  activeAppId: string | null;
  isLoading: boolean;
  _loadingCount: number;
  error: string | null;

  // App CRUD
  fetchApps: (force?: boolean) => Promise<void>;
  /** Optional `formIds` attach forms ATOMICALLY with the create (one request, one server
   *  transaction) — an invalid form fails the whole create; no partially-built app. */
  createApp: (data: CreateAppInput) => Promise<App | null>;
  updateApp: (id: string, data: Partial<App>) => Promise<boolean>;
  deleteApp: (id: string) => Promise<void>;
  getApp: (id: string) => App | undefined;
  setActiveApp: (id: string | null) => void;

  // Form management
  /** Null when they could not be read, which is not the same as none: the page has to say so. */
  fetchAppForms: (appId: string) => Promise<AppForm[] | null>;
  /** formId → names of OTHER apps (excluding excludeAppId) that include it. Attaching one of
   *  these forms SHARES it — both apps read and write the same responses. ONE batched request
   *  (GET /apps/form-usage); best-effort: any failure returns {} (the info is decorative). */
  fetchFormAppUsage: (excludeAppId?: string) => Promise<Record<string, string[]>>;
  addFormToApp: (appId: string, formId: string, displayName?: string) => Promise<boolean>;
  removeFormFromApp: (appId: string, formId: string) => Promise<void>;
  updateAppForm: (appId: string, formId: string, data: Partial<AppForm>) => Promise<void>;
  reorderAppForms: (appId: string, formIds: string[]) => Promise<boolean>;

  // Role management
  /** Null when they could not be read, which is not the same as none: the page has to say so. */
  fetchRoles: (appId: string) => Promise<AppRole[] | null>;
  createRole: (appId: string, data: { name: string; description?: string }) => Promise<AppRole | null>;
  updateRole: (appId: string, roleId: string, data: Partial<AppRole>) => Promise<boolean>;
  deleteRole: (appId: string, roleId: string) => Promise<boolean>;
}

/** The list as the server last gave it, and when. */
let lastRead: { apps: AppListItem[]; gen: number; at: number } | null = null;

/**
 * For a page as it opens. The app's start, the sidebar and Home each ask for the list within a
 * moment of each other: one that is still as the server gave it that lately is not read again.
 */
export function openAppList(): Promise<void> {
  const { apps, error, fetchApps } = useAppStore.getState();
  const justRead = lastRead !== null && lastRead.apps === apps && !error
    && isSessionGenerationCurrent(lastRead.gen) && Date.now() - lastRead.at < 5000;
  return justRead ? Promise.resolve() : fetchApps();
}

/** The same list for a reader that keeps what it makes of it: it fails when the list was not read. */
export async function readAppList(): Promise<AppListItem[]> {
  const session = currentSessionGeneration();
  await openAppList();
  const { apps, error } = useAppStore.getState();
  if (!isSessionGenerationCurrent(session)) throw new Error('The session changed while the apps were read.');
  if (error) throw new Error(error);
  return apps;
}

export const useAppStore = create<AppState>()(
  persist(
    (set, get) => {
      const startLoading = () => set((s) => ({ _loadingCount: s._loadingCount + 1, isLoading: true }));
      const stopLoading = () => set((s) => {
        const next = Math.max(0, s._loadingCount - 1);
        return { _loadingCount: next, isLoading: next > 0 };
      });
      let inFlightApps: { gen: number; promise: Promise<void> } | null = null;

      return ({
      apps: [],
      activeAppId: null,
      isLoading: false,
      _loadingCount: 0,
      error: null,

      fetchApps: async (force = false) => {
        // Session-generation guard (audit FL-11): a response authorized for the user
        // who STARTED this request must never repopulate state (and, via persist,
        // localStorage) after a logout/account switch resolved it stale.
        const gen = currentSessionGeneration();
        if (!force && inFlightApps && inFlightApps.gen === gen) {
          return inFlightApps.promise;
        }
        const showSpinner = get().apps.length === 0;
        let promise: Promise<void> | null = null;
        promise = (async () => {
          if (showSpinner) startLoading();
          set({ error: null });
          try {
            const result = await api.getApps();
            if (!isSessionGenerationCurrent(gen)) return;
            if (result.error) {
              set({ error: result.error });
            } else {
              set({ apps: result.data?.apps ?? [] });
              lastRead = { apps: get().apps, gen, at: Date.now() };
            }
          } catch (e) {
            if (!isSessionGenerationCurrent(gen)) return;
            set({ error: e instanceof Error ? e.message : 'Failed to fetch apps' });
          } finally {
            if (inFlightApps?.promise === promise) inFlightApps = null;
            if (showSpinner && isSessionGenerationCurrent(gen)) stopLoading();
          }
        })();
        inFlightApps = { gen, promise };
        return promise;
      },

      createApp: async (data) => {
        const gen = currentSessionGeneration();
        startLoading(); set({ error: null });
        try {
          const result = await api.createApp(data);
          if (!isSessionGenerationCurrent(gen)) return null;
          if (result.error) {
            set({ error: result.error });
            return null;
          }
          const app = result.data?.app;
          if (!app) {
            set({ error: 'Create failed: no app returned' });
            return null;
          }
          set((s) => ({ apps: [...s.apps, app] }));
          return app;
        } catch (e) {
          if (!isSessionGenerationCurrent(gen)) return null;
          set({ error: e instanceof Error ? e.message : 'Failed to create app' });
          return null;
        } finally {
          if (isSessionGenerationCurrent(gen)) stopLoading();
        }
      },

      updateApp: async (id, data) => {
        const gen = currentSessionGeneration();
        startLoading(); set({ error: null });
        try {
          const result = await api.updateApp(id, data);
          if (!isSessionGenerationCurrent(gen)) return false;
          if (result.error) {
            toast.error('Update failed', result.error);
            return false;
          }
          if (result.data) {
            // MERGE, never replace. The update response comes from AppService::getApp,
            // which does not carry the list-only fields AppController::index bolts on
            // (formCount, canManage, canCreateCompanion). Replacing the row dropped
            // canManage, so the sidebar then sent the app's own OWNER to the read-only
            // member runtime, and cards fell back to the "0 forms" count.
            set((s) => ({
              apps: s.apps.map((a) => (a.id === id ? { ...a, ...(result.data!.app as App) } : a)),
            }));
          }
          return true;
        } catch {
          if (!isSessionGenerationCurrent(gen)) return false;
          toast.error('Update failed', 'Could not update the app. Please try again.');
          return false;
        } finally {
          if (isSessionGenerationCurrent(gen)) stopLoading();
        }
      },

      deleteApp: async (id) => {
        const gen = currentSessionGeneration();
        startLoading(); set({ error: null });
        try {
          const result = await api.deleteApp(id);
          if (!isSessionGenerationCurrent(gen)) return;
          if (result.error) {
            toast.error('Delete failed', result.error);
            return;
          }
          set((s) => ({
            apps: s.apps.filter((a) => a.id !== id),
            activeAppId: s.activeAppId === id ? null : s.activeAppId,
          }));
          if (result.data?.trashed) {
            toast.success('Moved to the recycle bin', 'You can restore the app from Settings → Recycle bin for 30 days. Its forms stay in your workspace.');
          }
        } catch {
          if (!isSessionGenerationCurrent(gen)) return;
          toast.error('Delete failed', 'Could not delete the app. Please try again.');
        } finally {
          if (isSessionGenerationCurrent(gen)) stopLoading();
        }
      },

      getApp: (id) => get().apps.find((a) => a.id === id),

      setActiveApp: (id) => set({ activeAppId: id }),

      fetchAppForms: async (appId) => {
        const result = await api.getAppForms(appId);
        if (result.error) return null;
        return result.data?.forms ?? [];
      },

      fetchFormAppUsage: async (excludeAppId) => {
        try {
          // ONE batched request — the server returns every visible app WITH its forms
          // (always fresh; the persisted `apps` slice can be stale), replacing the old
          // getApps + per-app getAppForms fan-out.
          const res = await api.getAppsFormUsage();
          if (res.error || !res.data) return {};
          const usage: Record<string, string[]> = {};
          for (const app of res.data.apps) {
            if (app.appId === excludeAppId) continue;
            for (const f of app.forms) {
              if (!usage[f.formId]) usage[f.formId] = [];
              if (!usage[f.formId].includes(app.appName)) usage[f.formId].push(app.appName);
            }
          }
          return usage;
        } catch {
          // Decorative info — never block the picker on it.
          return {};
        }
      },

      addFormToApp: async (appId, formId, displayName) => {
        const session = currentSessionGeneration();
        try {
          // A form kept on this device has to reach the server before an app can hold it. In the
          // cloud it is there already, and the store may only have its row of the forms list: that
          // has no questions, the server takes a form it knows as an update, and every question
          // went when the form was added to an app.
          const { forms, storageMode } = useFormStore.getState();
          const form = storageMode === 'api' || api.isAdminActing() ? undefined : forms.find((f) => f.id === formId);
          if (form) {
            const syncResult = await api.createForm(forServer(form));
            // Ignore "already exists" errors — the form is already on the server
            if (syncResult.error && !syncResult.error.toLowerCase().includes('already exists')) {
              toast.error('Sync failed', syncResult.error);
              return false;
            }
          }
          const result = await api.addAppForm(appId, formId, displayName);
          if (result.error) {
            toast.error('Failed to add form', result.error);
            return false;
          }
          const formCount = result.data?.forms?.length;
          if (formCount !== undefined && isSessionGenerationCurrent(session)) {
            set(s => ({ apps: s.apps.map(app => app.id === appId ? { ...app, formCount } : app) }));
          }
          return true;
        } catch {
          toast.error('Failed to add form', 'An unexpected error occurred.');
          return false;
        }
      },

      removeFormFromApp: async (appId, formId) => {
        const session = currentSessionGeneration();
        try {
          const result = await api.removeAppForm(appId, formId);
          if (result.error) toast.error('Remove failed', result.error);
          else if (isSessionGenerationCurrent(session)) await get().fetchApps();
        } catch {
          toast.error('Remove failed', 'Could not remove the form. Please try again.');
        }
      },

      updateAppForm: async (appId, formId, data) => {
        try {
          const result = await api.updateAppForm(appId, formId, data);
          if (result.error) toast.error('Update failed', result.error);
        } catch {
          toast.error('Update failed', 'Could not update the form. Please try again.');
        }
      },

      reorderAppForms: async (appId, formIds) => {
        try {
          const result = await api.reorderAppForms(appId, formIds);
          if (result.error) { toast.error('Reorder failed', result.error); return false; }
          return true;
        } catch {
          toast.error('Reorder failed', 'Could not reorder forms. Please try again.');
          return false;
        }
      },

      fetchRoles: async (appId) => {
        const result = await api.getAppRoles(appId);
        if (result.error) return null;
        return (result.data?.roles ?? []) as AppRole[];
      },

      createRole: async (appId, data) => {
        const result = await api.createAppRole(appId, data);
        if (result.error) {
          toast.error('Create failed', result.error);
          return null;
        }
        return (result.data?.role as AppRole) ?? null;
      },

      updateRole: async (appId, roleId, data) => {
        const result = await api.updateAppRole(appId, roleId, data);
        if (result.error) {
          toast.error('Update failed', result.error);
          return false;
        }
        return true;
      },

      deleteRole: async (appId, roleId) => {
        const result = await api.deleteAppRole(appId, roleId);
        if (result.error) {
          toast.error('Delete failed', result.error);
          return false;
        }
        return true;
      },
    })},
    {
      name: 'formlogic-apps',
      // Writes are frozen while a platform admin is acting on another user's
      // account — the owner's apps fill the in-memory slice via the acting-as
      // mirror and must never land in the admin's own localStorage snapshot.
      // AdminActingBoundary rehydrates + refetches on exit.
      storage: frozenWhileActing(),
      partialize: (state) => ({
        apps: state.apps,
        activeAppId: state.activeAppId,
      }),
    }
  )
);
