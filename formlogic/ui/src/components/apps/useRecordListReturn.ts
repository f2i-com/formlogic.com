import { useEffect, useState } from 'react';
import { useLocation } from 'react-router-dom';
import { useAuthStore } from '../../stores/authStore';

// A search may contain private answers. Keep only list controls in memory, never in
// URLs or persistent storage. Back consumes the snapshot for this exact history entry.
const visits = new Map<string, unknown>();

export function useRecordListReturn<T>() {
  const { key, pathname } = useLocation();
  const user = useAuthStore((s) => s.user?.id);
  const entry = JSON.stringify([user, pathname, key]);
  const [saved] = useState(() => visits.get(entry) as T | undefined);
  useEffect(() => { visits.delete(entry); }, [entry]);

  const remember = (view: T) => {
    visits.set(entry, view);
    if (visits.size > 10) visits.delete(visits.keys().next().value!);
  };
  return { saved, remember };
}
