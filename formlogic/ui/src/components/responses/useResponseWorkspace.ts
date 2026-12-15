import { useReducer } from 'react';
import { useOutletContext } from 'react-router-dom';

export const chartRanges = [7, 14, 30] as const;
type Range = typeof chartRanges[number];
type ListFilter = {
  searchQuery: string;
  statusFilter: string;
  period: 'all' | 'today' | `${Range}` | `${number}-${number}-${number}`;
};
export const allResponses: ListFilter = { searchQuery: '', statusFilter: 'all', period: 'all' };

const initial = {
  ...allResponses,
  sortField: 'submittedAt' as 'submittedAt' | 'completionTime',
  sortDirection: 'desc' as 'asc' | 'desc',
  fieldIds: [] as string[],
  page: 1,
  recordId: null as string | null,
  rangeDays: 7 as Range,
  tableView: false,
  hideEmpty: false,
};

type View = typeof initial;
export type Period = View['period'];

export function useResponseViewState() {
  const [view, change] = useReducer((state: View, patch: Partial<View>) => ({ ...state, ...patch }), initial);
  return { view, change };
}

export function useResponseWorkspace() {
  return useOutletContext<ReturnType<typeof useResponseViewState>>();
}
