import { useRef, useState } from 'react';
import { useRecordListReturn } from './useRecordListReturn';

const defaults = { query: '', sort: 'app', filter: 'all' };

export function useRecordForms<T extends { name: string; title?: string; count: number | null }>(forms: T[]) {
  const { saved, remember } = useRecordListReturn<typeof defaults>();
  const [filters, setFilters] = useState(saved ?? defaults);
  const search = useRef<HTMLInputElement>(null);
  const { query, sort, filter } = filters;
  const q = query.trim().toLowerCase();
  const rows = forms.filter((r) => {
    if (filter === 'empty' && r.count !== 0) return false;
    if (filter === 'filled' && (r.count === null || r.count === 0)) return false;
    return !q || r.name.toLowerCase().includes(q) || r.title?.toLowerCase().includes(q);
  });
  if (sort === 'name') rows.sort((a, b) => a.name.localeCompare(b.name, undefined, { numeric: true, sensitivity: 'base' }));
  if (sort === 'count') rows.sort((a, b) => (b.count ?? -1) - (a.count ?? -1));

  const clear = () => {
    setFilters({ ...filters, query: '', filter: 'all' });
    search.current?.focus();
  };
  return {
    rows, filtered: !!q || filter !== 'all', clear,
    remember: () => remember(filters),
    controls: { search, filters, setFilters },
  };
}
