import { ArrowDownWideNarrow, ListFilter, Search } from 'lucide-react';
import { Input } from '../ui/Input';
import type { useRecordForms } from './useRecordForms';

const select = 'min-h-11 w-full cursor-pointer rounded-lg border border-slate-300 bg-white pl-2 pr-1 text-sm font-medium text-slate-700 focus-visible:outline-2 focus-visible:outline-primary-500 @min-[21rem]/filters:pl-9 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200';
const icon = 'pointer-events-none absolute left-3 top-1/2 hidden size-4 -translate-y-1/2 text-slate-500 @min-[21rem]/filters:block dark:text-slate-400';

export function RecordFormFilters({ search, filters, setFilters }: ReturnType<typeof useRecordForms>['controls']) {
  return (
    <div className="@container/filters mb-3">
      <div className="grid grid-cols-2 items-center gap-2 @min-[33rem]/filters:grid-cols-[minmax(0,1fr)_10rem_10rem]">
        <div className="col-span-2 min-w-0 @min-[33rem]/filters:col-span-1">
          <Input type="search" ref={search} placeholder="Search forms" aria-label="Search forms"
            value={filters.query} onChange={e => setFilters({ ...filters, query: e.target.value })}
            leftIcon={<Search className="size-4" aria-hidden="true" />}
            className="min-h-11 py-2 text-sm max-sm:text-base" />
        </div>
        <label className="relative min-w-0">
          <ListFilter className={icon} aria-hidden="true" />
          <select aria-label="Filter forms by records" className={select} value={filters.filter}
            onChange={e => setFilters({ ...filters, filter: e.target.value })}>
            <option value="all">All forms</option>
            <option value="filled">With records</option>
            <option value="empty">Empty forms</option>
          </select>
        </label>
        <label className="relative min-w-0">
          <ArrowDownWideNarrow className={icon} aria-hidden="true" />
          <select aria-label="Sort forms" className={select} value={filters.sort}
            onChange={e => setFilters({ ...filters, sort: e.target.value })}>
            <option value="app">App order</option>
            <option value="name">Name (A–Z)</option>
            <option value="count">Most records</option>
          </select>
        </label>
      </div>
    </div>
  );
}
