import { useMemo, useSyncExternalStore } from 'react';

// Stars are a per-account preference on this device. Store IDs only and always
// intersect them with the current app list before rendering a shortcut.
const memory = new Map<string, string>();
const changed = 'formlogic:app-stars';

function read(key: string) {
  if (memory.has(key)) return memory.get(key)!;
  try { return localStorage.getItem(key) ?? '[]'; } catch { return '[]'; }
}

function ids(raw: string) {
  try {
    const entries: unknown = JSON.parse(raw);
    if (Array.isArray(entries)) return new Set(entries.filter((id): id is string => typeof id === 'string'));
  } catch { /* Ignore a damaged preference. */ }
  return new Set<string>();
}

function subscribe(notify: () => void) {
  window.addEventListener('storage', notify);
  window.addEventListener(changed, notify);
  return () => {
    window.removeEventListener('storage', notify);
    window.removeEventListener(changed, notify);
  };
}

export function useStarredApps(userId?: string) {
  const key = 'formlogic:starred-apps:' + (userId ?? 'local');
  const raw = useSyncExternalStore(subscribe, () => read(key), () => '[]');
  return useMemo(() => {
    const starred = ids(raw);
    return {
      starred,
      toggle(id: string) {
        const next = ids(read(key));
        if (!next.delete(id)) next.add(id);
        const value = JSON.stringify([...next]);
        try {
          localStorage.setItem(key, value);
          memory.delete(key);
        } catch { memory.set(key, value); }
        window.dispatchEvent(new Event(changed));
      },
    };
  }, [key, raw]);
}

export type AppStars = ReturnType<typeof useStarredApps>;

/** Most recently starred first, then preserve the caller's order. */
export function starredFirst<T extends { id: string }>(apps: T[], starred: Set<string>): T[] {
  if (!starred.size) return apps;
  const byId = new Map(apps.map(app => [app.id, app]));
  const first = [...starred].reverse().flatMap(id => byId.get(id) ?? []);
  return first.concat(apps.filter(app => !starred.has(app.id)));
}
