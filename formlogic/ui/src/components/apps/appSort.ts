import { listedStatus } from '../../lib/appStatus';
import { parseServerDate } from '../../lib/utils';
import type { App, AppSummary } from '../../types/app';

// Both the table headings and compact selector use the same ordering, even
// when a view change or filter temporarily unmounts the table.
export const appSortOptions = [
  ['', 'Last changed'],
  ['changed-desc', 'Newest change first'],
  ['changed-asc', 'Oldest change first'],
  ['name', 'Name, A to Z'],
  ['name-desc', 'Name, Z to A'],
  ['status', 'Status, A to Z'],
  ['status-desc', 'Status, Z to A'],
] as const;

export type AppSort = (typeof appSortOptions)[number][0];
export type SortColumn = 'name' | 'status' | 'changed';
const compareText = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });

export function nextAppSort(column: SortColumn, current: AppSort): AppSort {
  const first = column === 'changed' ? 'changed-desc' : column;
  const second = column === 'changed' ? 'changed-asc' : column === 'name' ? 'name-desc' : 'status-desc';
  return current === first ? second : current === second ? '' : first;
}

export function sortedApps(apps: App[], summaries: Record<string, AppSummary>, sort: AppSort) {
  if (!sort) return apps;
  const direction = sort.endsWith('-desc') ? -1 : 1;
  const text = (app: App) => sort.startsWith('name') ? app.name : listedStatus(app, summaries[app.id]);
  return [...apps].sort((a, b) => direction * (sort.startsWith('changed')
    ? parseServerDate(a.updatedAt).getTime() - parseServerDate(b.updatedAt).getTime()
    : compareText.compare(text(a), text(b))));
}
