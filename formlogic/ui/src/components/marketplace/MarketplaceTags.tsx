import { useState } from 'react';
import { Link } from 'react-router-dom';
import { Tag } from 'lucide-react';
import { cn } from '../../lib/utils';

/** The current search stays visible on cards even when a pack has many synonyms. */
export function MarketplaceTags({ tags, search, preview = false }: { tags: string[]; search: string; preview?: boolean }) {
  const [expanded, setExpanded] = useState(false);
  const params = new URLSearchParams(search);
  const query = (params.get('tag') || params.get('q') || '').trim().toLowerCase();
  const matched = (tag: string) => query.length > 0 && query.includes(tag.toLowerCase());
  const rank = (tag: string) => matched(tag) ? 0 : ['softn', 'sqlite', 'shared-database', 'turnkey'].includes(tag) ? 2 : 1;
  const ordered = Array.from(new Set(tags)).filter(Boolean).sort((a, b) => rank(a) - rank(b));
  if (!ordered.length) return null;
  const limit = preview ? 2 : 6;

  return <div className="mt-3 flex flex-wrap items-center gap-1.5" role="group" aria-label="Search by tag">
    {!preview && <Tag className="mr-1 size-4 text-slate-500 dark:text-slate-400" aria-hidden="true" />}
    {ordered.slice(0, expanded ? undefined : limit).map(tag => {
      const target = new URLSearchParams({ tag });
      for (const key of ['type', 'sort', 'view']) {
        const value = params.get(key);
        if (value) target.set(key, value);
      }
      return <Link key={tag} to={{ pathname: '/packs', search: target.toString() }}
        aria-label={'Browse listings tagged ' + tag}
        className={cn('relative z-20 inline-flex max-w-full items-center rounded-md px-2.5 text-xs font-medium hover:underline focus-visible:outline-offset-2',
          preview ? 'min-h-7' : 'min-h-9',
          matched(tag) ? 'bg-primary-100 text-primary-800 dark:bg-primary-500/20 dark:text-primary-200' :
            'bg-slate-100 text-slate-700 hover:text-primary-700 dark:bg-slate-800 dark:text-slate-300 dark:hover:text-primary-300')}>
        <span className="wrap-anywhere">{tag}</span>
      </Link>;
    })}
    {!preview && ordered.length > limit && <button type="button" aria-expanded={expanded}
      className="min-h-9 cursor-pointer px-2 text-xs font-semibold text-primary-700 hover:underline dark:text-primary-300"
      onClick={() => setExpanded(show => !show)}>{expanded ? 'Show fewer tags' : 'Show all ' + ordered.length + ' tags'}</button>}
  </div>;
}
