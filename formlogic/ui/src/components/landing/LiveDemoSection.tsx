import { useEffect, useRef, useState, type CSSProperties } from 'react';
import { Link } from 'react-router-dom';
import { ArrowRight, ArrowUpRight, ChevronLeft, ChevronRight, Search, Play, X } from 'lucide-react';
import { api } from '../../lib/api';
import { StarterExamples, type AppExample } from './StarterExamples';
import { DynamicIcon } from '../ui/DynamicIcon';

const PAGE_SIZE = 6;

type DemoApp = {
  slug: string;
  name: string;
  description: string;
  logoUrl: string | null;
  icon?: string | null;
  accent?: string | null;
  packName?: string;
  tags?: string[];
  softnAppSlug?: string | null;
  softnAppName?: string | null;
};

// Pack-authored accents arrive as hex; anything else is ignored (the value lands in an
// inline CSS custom property, so keep the format strict).
const isHexColor = (v: string | null | undefined): v is string => !!v && /^#[0-9a-fA-F]{3,8}$/.test(v);

// Deterministic accent for apps without a logo: hash the name into a small
// palette so the grid reads as a varied catalog, not 19 identical tiles.
// Each entry pairs a light tint with a dark-mode tint.
const ACCENTS = [
  'bg-primary-50 text-primary-700 dark:bg-primary-500/10 dark:text-primary-300',
  'bg-sky-50 text-sky-700 dark:bg-sky-500/10 dark:text-sky-300',
  'bg-violet-50 text-violet-700 dark:bg-violet-500/10 dark:text-violet-300',
  'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-300',
  'bg-amber-50 text-amber-700 dark:bg-amber-500/10 dark:text-amber-300',
  'bg-rose-50 text-rose-700 dark:bg-rose-500/10 dark:text-rose-300',
  'bg-cyan-50 text-cyan-700 dark:bg-cyan-500/10 dark:text-cyan-300',
];

function accentFor(name: string): string {
  let h = 0;
  for (let i = 0; i < name.length; i++) h = (h * 31 + name.charCodeAt(i)) >>> 0;
  return ACCENTS[h % ACCENTS.length];
}

function initialsFor(name: string): string {
  const words = name.trim().split(/\s+/).filter(Boolean);
  return ((words[0]?.[0] ?? '?') + (words[1]?.[0] ?? '')).toUpperCase();
}

function DemoAppCard({ app }: { app: DemoApp }) {
  const [imgFailed, setImgFailed] = useState(false);
  const showLogo = Boolean(app.logoUrl) && !imgFailed;
  const showIcon = !showLogo && Boolean(app.icon);
  const accented = showIcon && isHexColor(app.accent);
  const subtitle = app.packName?.replace(/^.+? [—–] /, '');
  return (
    <article className="fl-demo-example">
      <header>
        <div
          aria-hidden="true"
          style={accented ? ({ '--fl-a': app.accent } as CSSProperties) : undefined}
          className={`flex h-10 w-10 flex-none items-center justify-center overflow-hidden rounded-lg ${
            showLogo
              ? 'bg-gray-50 text-primary-600 dark:bg-slate-800/60 dark:text-primary-400'
              : accented
                ? 'bg-[color-mix(in_srgb,var(--fl-a)_11%,transparent)] text-[color:var(--fl-a)] ring-1 ring-inset ring-[color-mix(in_srgb,var(--fl-a)_25%,transparent)] dark:bg-[color-mix(in_srgb,var(--fl-a)_16%,transparent)] dark:text-[color:color-mix(in_srgb,var(--fl-a)_62%,white)]'
                : accentFor(app.name)
          }`}
        >
          {showLogo ? (
            <img
              src={app.logoUrl ?? undefined}
              alt=""
              loading="lazy"
              onError={() => setImgFailed(true)}
              className="h-full w-full object-cover"
            />
          ) : showIcon ? (
            <DynamicIcon
              name={app.icon}
              className="h-[18px] w-[18px]"
              fallback={<span className="fl-mono text-xs font-semibold">{initialsFor(app.name)}</span>}
            />
          ) : (
            <span className="fl-mono text-xs font-semibold">{initialsFor(app.name)}</span>
          )}
        </div>
        <div>
          <h3>{app.name}</h3>
          {subtitle && subtitle !== app.name && <small>{subtitle}</small>}
        </div>
      </header>
      <p>{app.description}</p>
      <div>
        {app.softnAppSlug && (
          <a href={'/demo?app=' + encodeURIComponent(app.softnAppSlug)} target="_blank" rel="noopener"
            aria-label={`SoftN app for ${app.name} (new tab)`}>
            SoftN app <ArrowUpRight size={15} aria-hidden="true" />
          </a>
        )}
        <a href={'/demo?app=' + encodeURIComponent(app.slug)} target="_blank" rel="noopener"
          aria-label={`Forms and charts for ${app.name} (new tab)`}>
          Forms and charts <ArrowUpRight size={15} aria-hidden="true" />
        </a>
      </div>
    </article>
  );
}

// DemoEntry starts the session in the new tab. Opening the link directly keeps
// the user's click intact even on browsers that block popups after a fetch.
export function LiveDemoSection({ examples }: { examples?: AppExample[] }) {
  const [apps, setApps] = useState<DemoApp[]>([]);
  const [loaded, setLoaded] = useState(false);
  const search = useRef<HTMLInputElement>(null);
  const results = useRef<HTMLDivElement>(null);
  const [query, setQuery] = useState('');
  const [page, setPage] = useState(1);

  useEffect(() => {
    let cancelled = false;
    api.getDemoApps().then(result => {
      if (!cancelled) setApps(result.data?.apps ?? []);
    }).catch(() => { /* Starter examples remain available. */ }).finally(() => {
      if (!cancelled) setLoaded(true);
    });
    return () => { cancelled = true; };
  }, []);

  if (!loaded) return <div id="demo" role="status" className="lv2-examples lv2-container text-sm text-slate-600 dark:text-slate-300">Loading examples…</div>;
  if (!apps.length) return <StarterExamples examples={examples} />;

  const terms = query.trim().toLowerCase().split(/\s+/).filter(Boolean);
  const filtered = terms.length ? apps.filter(app => {
    const text = [app.name, app.description, app.packName, ...(app.tags ?? [])].join(' ').toLowerCase();
    return terms.every(term => text.includes(term));
  }) : apps;
  const pageCount = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
  const current = Math.min(page, pageCount);
  const start = (current - 1) * PAGE_SIZE;
  const paged = filtered.slice(start, start + PAGE_SIZE);
  function changePage(next: number) {
    setPage(next);
    results.current?.focus({ preventScroll: true });
    results.current?.scrollIntoView({ block: 'start' });
  }
  function clear() {
    setQuery('');
    setPage(1);
    search.current?.focus();
  }

  return (
    <section id="demo" className="lv2-examples" aria-labelledby="demo-title">
      <div className="lv2-container">
        <div className="lv2-guide-head">
          <div>
            <h2 className="lv2-guide-title" id="demo-title">Explore a live app.</h2>
            <p>Choose an example to open in a new tab. Try the app with sample data before you sign up.</p>
          </div>
          <a href="/demo" target="_blank" rel="noopener" className="lv2-btn lv2-btn--primary">
            <Play size={16} aria-hidden="true" /> Launch the live demo
          </a>
        </div>
        <div className="fl-demo-results" ref={results} tabIndex={-1} role="region" aria-label="Demo apps">
          <div className="fl-demo-toolbar">
            <div>
              <Search size={17} aria-hidden="true" />
              <input ref={search} type="search" autoComplete="off" value={query} aria-label="Search demo apps"
                placeholder="Search apps, tasks or industries"
                onChange={event => { setQuery(event.target.value); setPage(1); }}
                onKeyDown={event => {
                  if (event.key === 'Escape' && query && !event.nativeEvent.isComposing) clear();
                }} />
              {query && <button type="button" aria-label="Clear search" onClick={clear}><X size={17} aria-hidden="true" /></button>}
            </div>
            <span role="status">
              {paged.length ? `${start + 1}–${start + paged.length} of ${filtered.length} ${filtered.length === 1 ? 'app' : 'apps'}` : 'No matching apps'}
            </span>
          </div>
          {paged.length ? (
            <div className="fl-demo-catalog">
              {paged.map(app => <DemoAppCard key={app.slug} app={app} />)}
            </div>
          ) : (
            <div className="fl-demo-empty">
              <p>Try a different term or start with one of these examples.</p>
              {apps.slice(0, 3).map(app => <button type="button" key={app.slug} onClick={() => setQuery(app.name)}>{app.name}</button>)}
            </div>
          )}
          <div className="fl-demo-footer">
            <Link to="/packs" className="lv2-guide-link">Browse the marketplace <ArrowRight size={16} aria-hidden="true" /></Link>
            {pageCount > 1 && (
              <nav aria-label="Demo pages">
                <button type="button" onClick={() => changePage(current - 1)} disabled={current === 1} aria-label="Previous page">
                  <ChevronLeft size={17} aria-hidden="true" />
                </button>
                <span>Page {current} of {pageCount}</span>
                <button type="button" onClick={() => changePage(current + 1)} disabled={current === pageCount} aria-label="Next page">
                  <ChevronRight size={17} aria-hidden="true" />
                </button>
              </nav>
            )}
          </div>
        </div>
      </div>
    </section>
  );
}
