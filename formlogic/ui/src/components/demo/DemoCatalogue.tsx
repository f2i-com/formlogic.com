import { useEffect, useRef, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import {
  ArrowUpRight, Boxes, ChevronLeft, ChevronRight, Compass, LockKeyhole, Play, Search, X,
} from 'lucide-react';
import { usePackBrowse } from '../../hooks/usePackBrowse';
import { api, type CatalogPack, type PackFacet, type PackFacets } from '../../lib/api';
import { useAppStore } from '../../stores/appStore';
import { cn } from '../../lib/utils';
import { MarketplaceDemoFrame } from '../marketplace/MarketplaceDemoFrame';
import { Modal } from '../ui/Modal';
import { PackIcon } from '../ui/PackIcon';

const pageSize = 12;
const sortOptions = { popular: 'Popular', name: 'A–Z', newest: 'Newest', curated: 'Featured' };
const control = 'min-h-11 min-w-0 rounded-xl border border-slate-200 bg-white text-sm text-slate-800 focus-visible:outline-2 focus-visible:outline-primary-500 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100';
const secondary = 'text-slate-600 dark:text-slate-300';

export function DemoNavigation({ installed }: { installed: boolean }) {
  const count = useAppStore((s) => s.apps.length);
  const [params] = useSearchParams();
  const to = (examples: boolean) => {
    const next = new URLSearchParams(params);
    if (examples) next.set('tab', 'installed');
    else next.delete('tab');
    return { search: next.toString() };
  };
  const tab = (active: boolean) => cn(
    'inline-flex min-h-11 items-center justify-center gap-1.5 border-b-2 px-1 text-sm font-medium transition-colors',
    active ? 'border-primary-600 text-primary-700 dark:border-primary-400 dark:text-primary-300'
      : 'border-transparent text-slate-600 hover:text-primary-700 dark:text-slate-300 dark:hover:text-primary-300',
  );
  return (
    <nav aria-label="Demo workspace" className="@container mb-5 flex gap-3 border-b border-slate-200 dark:border-slate-800">
      <Link to={to(false)} aria-current={!installed ? 'page' : undefined} className={tab(!installed)}>
        <Compass className="hidden size-4 @sm:block" aria-hidden="true" /> App catalogue
      </Link>
      <Link to={to(true)} aria-current={installed ? 'page' : undefined} className={tab(installed)}>
        <Boxes className="hidden size-4 @sm:block" aria-hidden="true" /> Installed examples
        {count > 0 && <span className="rounded-md bg-slate-100 px-1.5 py-0.5 text-xs tabular-nums dark:bg-slate-800">{count}</span>}
      </Link>
    </nav>
  );
}

function Filter({ name, value, options, onChange }: {
  name: string;
  value: string;
  options: (PackFacet & { slug?: string })[];
  onChange: (next: string) => void;
}) {
  const values = options.map(({ name, count, slug }) => ({ value: slug ?? name, name, count }));
  return (
    <select className={cn(control, 'w-full cursor-pointer truncate px-2.5')} aria-label={name} value={value} onChange={event => onChange(event.target.value)}>
      <option value="">{name}</option>
      {value && !values.some(option => option.value === value) && <option value={value}>{value}</option>}
      {values.map(option => <option key={option.value} value={option.value}>{option.name} ({option.count})</option>)}
    </select>
  );
}

const tones = [
  'bg-indigo-50 text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-300',
  'bg-teal-50 text-teal-700 dark:bg-teal-500/15 dark:text-teal-300',
  'bg-amber-50 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300',
  'bg-sky-50 text-sky-700 dark:bg-sky-500/15 dark:text-sky-300',
  'bg-rose-50 text-rose-700 dark:bg-rose-500/15 dark:text-rose-300',
];

function AppPreviewCard({ pack, onOpen, onTag, tag }: {
  pack: CatalogPack;
  onOpen: () => void;
  onTag: (value: string) => void;
  tag: string;
}) {
  const accent = [...(pack.icon || pack.slug)].reduce((n, char) => (n * 33 + char.charCodeAt(0)) % tones.length, 0);
  const tags = [...new Set(pack.tags ?? [])].filter(t => t && t !== 'turnkey').slice(0, 2);
  return (
    <article className="flex min-w-0 flex-col rounded-2xl border border-slate-200 bg-white p-4 shadow-sm shadow-slate-950/[0.03] transition-colors hover:border-primary-300 dark:border-slate-800 dark:bg-slate-900 dark:hover:border-primary-600">
      <header className="flex items-start gap-3">
        <div className={cn('flex size-11 shrink-0 items-center justify-center overflow-hidden rounded-xl', tones[accent])}>
          <PackIcon icon={pack.icon} className="size-[22px]" emojiClassName="truncate text-lg" />
        </div>
        <div className="min-w-0">
          <p className={cn('truncate text-xs', secondary)}>{pack.industry?.name || pack.category || 'SoftN app'}</p>
          <h3 className="mt-0.5 text-base font-semibold leading-snug tracking-tight break-words text-slate-950 dark:text-white">{pack.name}</h3>
        </div>
      </header>
      <p className={cn('mt-3 mb-2 line-clamp-3 text-sm leading-5 break-words', secondary)}>{pack.task?.summary || pack.description}</p>
      <div className="mt-auto flex min-w-0 items-center gap-1.5">
        {tags.map(t => <button key={t} type="button" aria-pressed={tag === t} onClick={() => onTag(tag === t ? '' : t)}
          className="my-0.5 min-h-8 min-w-0 cursor-pointer truncate rounded-lg bg-slate-50 px-2 text-xs font-medium text-slate-600 hover:bg-slate-100 aria-pressed:bg-primary-100 aria-pressed:text-primary-800 dark:bg-slate-800 dark:text-slate-300 dark:hover:bg-slate-700 dark:aria-pressed:bg-primary-900 dark:aria-pressed:text-primary-200">{t}</button>)}
      </div>
      <div className="mt-2 flex flex-wrap items-center justify-between gap-x-2 border-t border-slate-100 pt-3 dark:border-slate-800">
        {pack.demoEnabled === true && pack.itemType === 'softn_app' ? (
          <button type="button" aria-label={'Try ' + pack.name} aria-haspopup="dialog" onClick={onOpen}
            className="inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-xl bg-primary-600 px-4 text-sm font-semibold text-primary-foreground transition-colors hover:bg-primary-700">
            <Play className="size-3.5" aria-hidden="true" /> Try app
          </button>
        ) : <span className={cn('text-xs', secondary)}>Preview unavailable</span>}
        <Link to={'/packs/' + encodeURIComponent(pack.slug)} aria-label={'Details for ' + pack.name}
          className={cn('inline-flex min-h-11 items-center gap-1 text-sm font-medium hover:underline', secondary)}>
          Details <ArrowUpRight className="size-4" aria-hidden="true" />
        </Link>
      </div>
    </article>
  );
}

export function DemoCatalogue() {
  const [params, setParams] = useSearchParams();
  const [facets, setFacets] = useState<PackFacets>();
  const [facetError, setFacetError] = useState(false);
  const [retry, setRetry] = useState(0);
  const [preview, setPreview] = useState<CatalogPack>();
  const heading = useRef<HTMLHeadingElement>(null);
  const search = params.get('q') ?? '';
  const tag = params.get('tag') ?? '';
  const category = params.get('category') ?? '';
  const industry = params.get('industry') ?? '';
  const requested = params.get('sort') ?? '';
  const sort = Object.hasOwn(sortOptions, requested) ? requested : 'popular';
  const page = Math.min(10000, Math.max(1, Math.floor(Number(params.get('page'))) || 1));
  const filtered = !!(search || tag || category || industry);
  const { packs, total, totalPages, loading, error, retry: reload } = usePackBrowse({
    itemType: 'softn_app', search: search.trim(), category, industry, tag, sort, page, limit: pageSize, debounceMs: search ? 220 : 0,
  });

  useEffect(() => {
    let active = true;
    void api.getPackFacets('softn_app').then(result => {
      if (!active) return;
      if (result.error || !result.data) setFacetError(true);
      else setFacets(result.data);
    }).catch(() => { if (active) setFacetError(true); });
    return () => { active = false; };
  }, [retry]);

  function change(key: string, value: string, move = false) {
    const next = new URLSearchParams(params);
    next.delete('page');
    if (key === 'reset') {
      for (const field of ['q', 'industry', 'tag', 'category']) next.delete(field);
    } else if (value) next.set(key, value);
    else next.delete(key);
    setParams(next, { replace: key === 'q' });
    if (move) {
      heading.current?.focus({ preventScroll: true });
      heading.current?.scrollIntoView({ block: 'start', behavior: 'instant' });
    }
  }

  return (
    <section aria-labelledby="demo-catalogue" className="@container/catalogue mx-auto w-full max-w-[100rem]">
      <div className="mb-4 flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
        <h2 id="demo-catalogue" ref={heading} tabIndex={-1}
          className="scroll-mt-[calc(var(--fl-nav-top,0px)+var(--fl-demo-banner-h,0px)+5rem)] text-2xl font-semibold tracking-tight text-slate-950 outline-none dark:text-white">
          Explore apps
        </h2>
        <p className={cn('flex items-center gap-1.5 text-sm', secondary)}>
          <LockKeyhole className="size-4 shrink-0 text-teal-700 dark:text-teal-300" aria-hidden="true" />
          Try a private copy with temporary data.
        </p>
      </div>
      <div role="search" aria-label="Find a demo app" className="grid min-w-0 grid-cols-2 gap-2 @min-[650px]/catalogue:grid-cols-4 @min-[1020px]/catalogue:grid-cols-[minmax(18rem,2fr)_repeat(4,minmax(0,1fr))]">
        <label className="relative col-span-full min-w-0 @min-[1020px]/catalogue:col-span-1">
          <Search className="pointer-events-none absolute top-3 left-3.5 size-5 text-slate-500" aria-hidden="true" />
          <input type="search" aria-label="Search apps" value={search} maxLength={150} placeholder="Search apps, e.g. hairdressing"
            onChange={event => change('q', event.target.value)} className={cn(control, 'w-full pr-3 pl-10 text-base placeholder:text-slate-500 sm:text-sm dark:placeholder:text-slate-400')} />
        </label>
        {!!(facets?.industries?.length || industry) && <Filter name="Industry" options={facets?.industries ?? []} value={industry} onChange={value => change('industry', value)} />}
        <Filter name="Category" options={facets?.categories ?? []} value={category} onChange={value => change('category', value)} />
        <Filter name="Tag" options={facets?.tags ?? []} value={tag} onChange={value => change('tag', value)} />
        <select aria-label="Sort apps" value={sort} onChange={event => change('sort', event.target.value)} className={cn(control, 'w-full cursor-pointer px-2.5')}>
          {Object.entries(sortOptions).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
        </select>
      </div>
      {facetError && <p role="status" className={cn('mt-3 text-sm', secondary)}>
        Filters didn’t load. <button type="button" className="cursor-pointer font-medium underline" onClick={() => { setFacetError(false); setRetry(n => n + 1); }}>Retry filters</button>
      </p>}
      <div className="my-2 flex min-h-11 flex-wrap items-center justify-between gap-x-2">
        <p role="status" className={cn('text-sm tabular-nums', secondary)}>
          {loading ? 'Finding apps…' : !error && total !== null && (total > 0 && packs.length
            ? <>{(page - 1) * pageSize + 1}–{(page - 1) * pageSize + packs.length} of <strong>{total} {total === 1 ? 'app' : 'apps'}</strong></>
            : 'No matching apps')}
        </p>
        {filtered && <button type="button" className="inline-flex min-h-11 cursor-pointer items-center gap-1 text-sm font-medium text-primary-700 dark:text-primary-300" onClick={() => change('reset', '')}>
          <X className="size-4" aria-hidden="true" /> Clear filters
        </button>}
      </div>
      <div className="grid grid-cols-1 gap-4 @min-[590px]/catalogue:grid-cols-2 @min-[900px]/catalogue:grid-cols-3 @min-[1260px]/catalogue:grid-cols-4">
        {loading ? Array.from({ length: 4 }, (_, n) => <div key={n} aria-hidden="true" className="h-56 rounded-2xl bg-slate-200/60 motion-safe:animate-pulse dark:bg-slate-800" />)
          : packs.map(pack => <AppPreviewCard key={pack.slug} pack={pack} tag={tag} onTag={t => change('tag', t, true)} onOpen={() => setPreview(pack)} />)}
      </div>
      {!loading && (error || !packs.length) && (
        <div role={error ? 'alert' : undefined} className="rounded-2xl border border-dashed border-slate-300 px-5 py-10 text-center dark:border-slate-700">
          <h3 className="text-lg font-semibold text-slate-950 dark:text-white">{error ? 'Couldn’t load apps' : page > 1 ? 'This page is empty' : filtered ? 'No apps found' : 'No apps published yet'}</h3>
          <p className={cn('mt-1 text-sm', secondary)}>{error ? 'Check your connection and try again.' : filtered ? 'Try a different search or remove a filter.' : 'Visit Installed examples to explore the workspace.'}</p>
          {(error || page > 1) && <button type="button" onClick={error ? reload : () => change('page', '', true)}
            className="mt-2 min-h-11 cursor-pointer text-sm font-semibold text-primary-700 dark:text-primary-300">{error ? 'Try again' : 'First page'}</button>}
        </div>
      )}
      {totalPages > 1 && packs.length > 0 && <nav aria-label="Catalogue pages" className="mt-6 flex items-center justify-center gap-2 text-sm">
        <button type="button" className={cn(control, 'inline-flex cursor-pointer items-center gap-1 px-2.5 disabled:cursor-default disabled:opacity-50')}
          disabled={page <= 1} onClick={() => change('page', String(page - 1), true)}>
          <ChevronLeft className="size-4" aria-hidden="true" /> Previous
        </button>
        <select aria-label="Jump to page" value={page} className={cn(control, 'cursor-pointer px-1 tabular-nums')}
          onChange={event => change('page', event.target.value, true)}>
          {Array.from({ length: Math.min(totalPages, 10000) }, (_, n) => <option key={n} value={n + 1}>{n + 1} of {totalPages}</option>)}
        </select>
        <button type="button" className={cn(control, 'inline-flex cursor-pointer items-center gap-1 px-2.5 disabled:cursor-default disabled:opacity-50')}
          disabled={page >= totalPages} onClick={() => change('page', String(page + 1), true)}>
          Next <ChevronRight className="size-4" aria-hidden="true" />
        </button>
      </nav>}
      <Modal isOpen={!!preview} ariaLabel={preview?.name ?? 'App preview'} onClose={() => setPreview(undefined)} size="preview" showCloseButton={false}>
        {preview && <div className="grid h-full grid-cols-[auto_minmax(0,1fr)_auto] grid-rows-[auto_minmax(0,1fr)] items-center gap-x-1">
          <button type="button" aria-label="Close modal" onClick={() => setPreview(undefined)}
            className="ml-1 inline-flex size-11 cursor-pointer items-center justify-center rounded-xl text-slate-600 hover:bg-slate-100 focus-visible:outline-2 dark:text-slate-300 dark:hover:bg-slate-800">
            <X className="size-5" aria-hidden="true" />
          </button>
          <div className="py-2">
            <h2 className="line-clamp-2 text-sm leading-tight font-semibold break-words text-slate-900 sm:text-base dark:text-white">{preview.name}</h2>
            <p className={cn('mt-0.5 text-xs [@media(max-height:31rem)]:hidden', secondary)}>Temporary copy · Use sample data</p>
          </div>
          <div className="col-span-full row-start-2 h-full min-h-0 border-t border-slate-200 dark:border-slate-800">
            <MarketplaceDemoFrame slug={preview.slug} name={preview.name} sourceProtected={preview.sourceVisibility === 'private'}
              hasBackend={preview.pluginMeta?.hasBackend} backendRuntime={preview.pluginMeta?.backendRuntime}
              renderMode={preview.pluginMeta?.renderMode} compact fullHeight autoLaunch />
          </div>
          {/* Keep a focusable control after the sandbox so Tab reaches the frame before the dialog wraps. */}
          <Link aria-label="App details" to={'/packs/' + encodeURIComponent(preview.slug)}
            className="col-start-3 row-start-1 mr-1 inline-flex min-h-11 items-center gap-1 rounded-lg px-2 text-xs font-medium text-primary-700 hover:underline focus-visible:outline-2 sm:mr-2 sm:text-sm dark:text-primary-300">
            <span className="hidden sm:inline">App details</span><span className="sm:hidden">Details</span>
            <ArrowUpRight className="size-4" aria-hidden="true" />
          </Link>
        </div>}
      </Modal>
    </section>
  );
}
