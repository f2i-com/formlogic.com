import { Star } from 'lucide-react';
import type { AppStars } from '../../hooks/useStarredApps';
import { cn } from '../../lib/utils';
import type { App } from '../../types/app';

export function StarApp({ app, stars, className }: { app: App; stars: AppStars; className?: string }) {
  const active = stars.starred.has(app.id);
  return (
    <button type="button" aria-pressed={active} aria-label={`Star ${app.name}`}
      title={active ? 'Remove from starred apps' : 'Star to show first on Home and in the sidebar'}
      onClick={() => stars.toggle(app.id)}
      className={cn('relative inline-flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-lg text-slate-500 hover:bg-amber-50 hover:text-amber-700 focus-visible:outline-2 focus-visible:outline-primary-500 aria-pressed:text-amber-700 sm:size-8 dark:text-slate-400 dark:hover:bg-amber-400/10 dark:hover:text-amber-300 dark:aria-pressed:text-amber-300', className)}>
      <Star aria-hidden="true" className={cn('size-4', active && 'fill-current')} />
    </button>
  );
}
