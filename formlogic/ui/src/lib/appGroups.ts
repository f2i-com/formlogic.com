// Dashboard and My Forms share app badges and can show the previous visit's
// groups while refreshing form membership.
import { api } from './api';
import { loadUiCache, saveUiCache } from './uiCache';

export interface AppGroup {
  id: string;
  name: string;
  slug: string | null;
  description: string | null;
  logoUrl: string | null;
  icon: string | null;
  accent: string | null;
  formIds: string[];
}

const CACHE_KEY = 'app-groups';

export function loadAppGroupsCache(userId: string | null | undefined): AppGroup[] | null {
  return loadUiCache<AppGroup[]>(CACHE_KEY, userId)?.data ?? null;
}

/** Fetch every app's identity + member form ids, refreshing the per-user cache. */
export async function fetchAppGroups(userId: string | null | undefined): Promise<AppGroup[]> {
  const res = await api.getApps();
  if (res.error) throw new Error(res.error);
  const apps = (res.data?.apps || []) as Array<{
    id: string;
    name: string;
    slug?: string | null;
    description?: string | null;
    logoUrl?: string | null;
    settings?: { icon?: string | null; softnApp?: boolean } | null;
    theme?: { primaryColor?: string | null } | null;
    /** How many forms the app holds, from the list itself; absent from an older server. */
    formCount?: number;
  }>;
  // Hosted SoftN apps only appear here if forms were attached in App Studio.
  const holders = apps.filter((a) => a.settings?.softnApp !== true || (a.formCount ?? 0) > 0);
  const populated = holders.filter(app => app.formCount !== 0);
  const usage = populated.length > 1 ? await api.getAppsFormUsage() : null;
  if (usage?.error && usage.status !== 404 && usage.status !== 405) throw new Error(usage.error);
  // Keep the list's order, branding and permissions. A missing entry in a
  // successful bulk read should not trigger another lookup for that app.
  const byApp = !usage?.error && usage?.data?.apps
    ? new Map(usage.data.apps.map(app => [app.appId, app.forms.map(form => form.formId)]))
    : null;
  const groups: AppGroup[] = await Promise.all(holders.map(async (a) => {
    let formIds: string[] = [];
    if (a.formCount !== 0) {
      if (byApp) formIds = byApp.get(a.id) ?? [];
      else formIds = (await api.getAppForms(a.id)).data?.forms.map(form => form.formId) ?? [];
    }
    return {
      id: a.id,
      name: a.name,
      slug: a.slug ?? null,
      description: a.description ?? null,
      logoUrl: a.logoUrl ?? null,
      icon: a.settings?.icon ?? null,
      accent: a.theme?.primaryColor ?? null,
      formIds,
    };
  }));
  saveUiCache(CACHE_KEY, userId, groups);
  return groups;
}
