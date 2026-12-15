import { ArrowLeft, ChartColumn, Table2, type LucideIcon } from 'lucide-react';
import { Link } from 'react-router-dom';
import { cn } from '../../lib/utils';

export function ResponseHeading({ title, id, active, onBack }: {
  title: string; id: string; active: 'responses' | 'analytics'; onBack: () => void;
}) {
  return (
    <div className="mb-4 flex flex-col gap-2 @2xl:flex-row @2xl:items-center @2xl:justify-between">
      <div className="flex min-w-0 items-center gap-3">
        <button type="button" aria-label="Back" onClick={onBack}
          className="grid size-9 shrink-0 cursor-pointer place-items-center rounded-lg border border-slate-200 bg-white text-slate-600 hover:text-primary-700 focus-visible:outline-2 focus-visible:outline-primary-500 max-sm:size-11 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-300 dark:hover:text-primary-300">
          <ArrowLeft className="size-4" aria-hidden="true" />
        </button>
        <h2 className="text-xl font-semibold tracking-tight text-slate-900 [overflow-wrap:anywhere] dark:text-white">{title || 'Untitled form'}</h2>
      </div>
      <nav aria-label="Form data" className="flex shrink-0 rounded-lg border border-slate-200 bg-slate-100 p-0.5 dark:border-slate-700 dark:bg-slate-900">
        {([['responses', 'Responses', Table2], ['analytics', 'Analytics', ChartColumn]] as const).map(([slug, label, Icon]) => (
          <Link key={slug} to={`/${slug}/${id}`} aria-current={active === slug ? 'page' : undefined}
            onClick={event => { if (slug === active && !event.ctrlKey && !event.metaKey && !event.shiftKey) event.preventDefault(); }}
            className="inline-flex min-h-9 flex-1 items-center justify-center gap-2 rounded-md px-3 text-sm font-medium text-slate-600 hover:text-slate-900 focus-visible:outline-2 focus-visible:outline-primary-500 aria-[current=page]:bg-white aria-[current=page]:text-primary-700 aria-[current=page]:shadow-sm max-sm:min-h-11 dark:text-slate-400 dark:hover:text-white dark:aria-[current=page]:bg-slate-700 dark:aria-[current=page]:text-primary-200">
            <Icon className="size-4 shrink-0" aria-hidden="true" />{label}
          </Link>
        ))}
      </nav>
    </div>
  );
}

type Metric = {
  icon: LucideIcon;
  label: string;
  value: string | number;
  help?: string;
  change?: number | null;
  subtext?: string;
};

export function ResponseMetrics({ metrics }: { metrics: Metric[] }) {
  return (
    <dl className={cn('mb-4 grid grid-cols-2 gap-px overflow-hidden rounded-xl border border-slate-200 bg-slate-200 dark:border-slate-700 dark:bg-slate-700',
      metrics.length === 4 ? '@2xl:grid-cols-4' : '@xl:grid-cols-3 @5xl:grid-cols-6')}>
      {metrics.map(({ label, icon: Icon, value, change, help, subtext }, i) => (
        <div key={label} title={help} className={cn('min-w-0 bg-white px-3 py-2.5 dark:bg-slate-900 @4xl:px-4 @4xl:py-3',
          metrics.length === 5 && i === 4 && 'col-span-2')}>
          <dt className="flex items-center gap-1.5 text-xs font-medium text-slate-600 dark:text-slate-300">
            <Icon className="size-3.5 shrink-0 text-primary-600 dark:text-primary-300" aria-hidden="true" />{label}
          </dt>
          <dd className="mt-1 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-lg font-semibold leading-6 text-slate-950 tabular-nums dark:text-white @4xl:text-xl">
            {typeof value === 'number' ? value.toLocaleString() : value}
            {change !== undefined && (
              <span title="Compared with the previous 7 days" className={cn('rounded px-1.5 py-0.5 text-[11px] font-semibold leading-4',
                change === null || change === 0 ? 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300'
                  : change > 0 ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-400/10 dark:text-emerald-300'
                    : 'bg-amber-50 text-amber-800 dark:bg-amber-400/10 dark:text-amber-300')}>
                {change === null ? 'New' : `${change > 0 ? '+' : ''}${change}%`}
                <span className="sr-only"> compared with the previous 7 days</span>
              </span>
            )}
            {subtext && <span className="text-xs font-normal text-slate-500 dark:text-slate-400">{subtext}</span>}
          </dd>
        </div>
      ))}
    </dl>
  );
}
