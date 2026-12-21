import { SuiteLink } from '../components/suites/SuiteLink';
import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { Link, Navigate, useNavigate, useNavigationType, useSearchParams } from 'react-router-dom';
import {
  ArrowRight,
  ArrowUpDown,
  Box,
  ChevronDown,
  ChevronLeft,
  ChevronRight,
  DollarSign,
  Download,
  KeyRound,
  LibraryBig,
  LayoutGrid,
  List,
  Workflow,
  Package,
  Play,
  Plus,
  Puzzle,
  Search,
  ShieldCheck,
  Sparkles,
  Star,
  Store,
  Trash2,
  TrendingUp,
  X,
} from 'lucide-react';
import '../styles/landing-v2.css';
import '../styles/landing-refresh.css';
import './PackGalleryPage.css';
import { MarketplaceLayout } from '../components/layout/MarketplaceLayout';
import { PageBody } from '../components/layout/PageBody';
import { Button } from '../components/ui/Button';
import { ConfirmDialog } from '../components/ui/ConfirmDialog';
import { PackIcon } from '../components/ui/PackIcon';
import { Skeleton } from '../components/ui/Skeleton';
import { Switch } from '../components/ui/Switch';
import { PublishSoftnModal } from '../components/marketplace/PublishSoftnModal';
import { MarketplaceTags } from '../components/marketplace/MarketplaceTags';
import { useAuthStore } from '../stores/authStore';
import { useAppStore } from '../stores/appStore';
import { toast } from '../stores/toastStore';
import { usePackBrowse } from '../hooks/usePackBrowse';
import {
  api,
  resolveFileUrl,
  type CatalogPack,
  type MarketplaceLicense,
  type MarketplaceSellerStats,
  type MemberPlugin,
  type PackFacet,
  type PackFacets,
} from '../lib/api';
import { browseStarters, starterCatalog } from '../lib/starterCatalog';
import { deferEffect } from '../lib/deferredEffect';
import { cn } from '../lib/utils';

const PAGE_SIZE = 12;
const sortOptions = { curated: 'Featured first', popular: 'Popular', top_rated: 'Top rated', newest: 'Newest', name: 'Name' };
const plural = (n: number, word: string) => `${n.toLocaleString()} ${word}${n === 1 ? '' : 's'}`;
const grid = 'grid grid-cols-[repeat(auto-fill,minmax(min(100%,18rem),1fr))] gap-5';
const bundledFeatured = starterCatalog.filter(pack => pack.featured).slice(0, 3);

function formatPrice(cents?: number, billing?: string, currency = 'USD'): string {
  if (!cents || cents <= 0 || billing === 'free') return 'Free';
  const amount = (cents / 100).toFixed(cents % 100 === 0 ? 0 : 2);
  const symbol = currency === 'USD' ? '$' : `${currency} `;
  return billing === 'subscription' ? `${symbol}${amount}/mo` : `${symbol}${amount}`;
}

function getStarterFacets(values: string[]): PackFacet[] {
  const counts = new Map<string, number>();
  values.forEach(value => counts.set(value, (counts.get(value) ?? 0) + 1));
  return Array.from(counts, ([name, count]) => ({ name, count })).sort((a, b) => b.count - a.count || a.name.localeCompare(b.name));
}

function queryWith(params: URLSearchParams, changes: Record<string, string>) {
  const next = new URLSearchParams(params);
  for (const [key, value] of Object.entries(changes)) {
    if (value) next.set(key, value); else next.delete(key);
  }
  return next;
}

function PackCard({ pack, search, compact }: { pack: CatalogPack; search: string; compact: boolean }) {
  const shot = pack.screenshots?.[0]?.url || pack.screenshot;
  const [failedShot, setFailedShot] = useState<string>();
  const isSoftn = pack.itemType === 'softn_app';
  const isPlugin = pack.itemType === 'plugin';
  const isPrivateSource = pack.sourceVisibility === 'private';
  const priceLabel = formatPrice(pack.priceCents, pack.billingModel, pack.currency);
  const extension = pack.formatVersion === 2 || (pack.nodeCount ?? 0) > 0;
  const kind = isSoftn ? (pack.bundledSoftnPack && pack.formCount > 0 ? 'SoftN + Forms' : 'SoftN app') : isPlugin ? 'Plugin' : extension ? 'Flow extension' : 'Form pack';
  const field = pack.industry?.name ?? pack.category;
  const title = pack.bundledSoftnPack ? pack.name.replace(/ — SoftN App & Linked Forms$/, '') : pack.name;
  // Companion apps and form packs share the same icon and preview colour.
  const accent = [...(pack.icon || pack.slug)].reduce((sum, char) => (sum * 33 + char.charCodeAt(0)) % 5, 0);

  const parts = [
    pack.formCount > 0 && plural(pack.formCount, 'form'),
    !isSoftn && !isPlugin && pack.appCount > 0 && plural(pack.appCount, 'app'),
    (pack.nodeCount ?? 0) > 0 && plural(pack.nodeCount!, 'flow node'),
    (isSoftn || isPlugin) && pack.pluginMeta?.hasBackend && `${pack.pluginMeta.backendRuntime || 'SoftN'} backend`,
  ].filter(Boolean);

  const preview = !compact && shot && failedShot !== shot;
  const icon = extension && !pack.icon ? <Workflow className="size-5" /> : <PackIcon icon={pack.icon} className="size-5" emojiClassName="text-xl" />;
  return (
    <article className={cn('market-card group', compact && 'market-compact')} data-accent={accent}>
      {!compact && <div className="market-art" aria-hidden="true">
        {preview && shot ? (
          <img src={resolveFileUrl(shot)} alt="" loading="lazy" decoding="async" onError={() => setFailedShot(shot)} />
        ) : (
          <div className="market-artwork">
            <svg viewBox="0 0 360 160" fill="none" stroke="currentColor" strokeWidth="1.5" aria-hidden="true">
              <path d="M-8 34H80Q92 34 92 46V68Q92 80 104 80H256Q268 80 268 92V114Q268 126 280 126H368M-8 118H40Q52 118 52 106V92Q52 80 64 80H80M280 80H296Q308 80 308 68V54Q308 42 320 42H368M126 80V4M234 80V156" />
              {[ [49,34], [92,80], [126,26], [234,134], [268,80], [311,126] ].map(([x,y]) =>
                <circle key={x} cx={x} cy={y} r="4" fill="var(--market-surface)" />)}
            </svg>
            <span className="market-symbol">{icon}</span>
          </div>
        )}
      </div>}
      <div className="market-body flex min-w-0 flex-1 flex-col p-4 @xl/packs:p-5">
        <div className="flex items-start gap-3">
          <span className={cn('market-symbol shrink-0', !compact && !preview && 'market-duplicate')} aria-hidden="true">{icon}</span>
          <div className="min-w-0">
            <h3 className="wrap-anywhere text-[17px] font-semibold leading-snug tracking-tight group-hover:text-primary-700 dark:group-hover:text-primary-300">
              <Link to={{ pathname: `/packs/${pack.slug}`, search }} aria-label={pack.name} className="after:absolute after:inset-0 after:z-10">{title}</Link>
            </h3>
            <p className="mt-0.5 wrap-anywhere text-xs text-slate-600 dark:text-slate-400">
              {kind}{field && !(extension && field === 'Extensions') && <span className="market-category"> · {field}</span>}
            </p>
          </div>
          <span className={cn('ml-auto shrink-0 pt-0.5 text-sm font-semibold tabular-nums', priceLabel === 'Free' && 'text-emerald-700 dark:text-emerald-300')}>{priceLabel}</span>
        </div>
        {(pack.task || pack.description) && <p className="market-description mt-3 line-clamp-2 wrap-anywhere text-sm leading-[1.55] text-slate-600 dark:text-slate-300">{pack.task?.summary ?? pack.description}</p>}
        {pack.task && <span className="sr-only">{pack.task.outputs.join('. ')}</span>}
        {isSoftn && !compact && <MarketplaceTags tags={pack.tags} search={search} preview />}
        {pack.receptionistMode && <p className="market-reception mt-2 text-xs text-slate-600 dark:text-slate-300">Optional Aokie · {({ booking: 'Booking requests', enquiry: 'Enquiries', order: 'Order requests', support: 'Support calls' })[pack.receptionistMode]}</p>}
        {!compact && !preview && <span className="mt-2 text-xs text-slate-600 dark:text-slate-300">Screenshot unavailable</span>}
        <div className="market-footer mt-auto pt-4">
          <div className="market-meta flex min-h-7 flex-wrap items-center gap-x-3 gap-y-2 border-t border-slate-200/80 pt-3 text-xs font-medium text-slate-600 dark:border-white/10 dark:text-slate-300">
            {parts.length > 0 && <span>{parts.join(' · ')}</span>}
            {pack.demoEnabled && <span className="inline-flex items-center gap-1 text-primary-700 dark:text-primary-300">
              <Play className="size-3 fill-current" aria-hidden="true" />Live sandbox
            </span>}
            {isPrivateSource && <span title="Private hosted · Source hidden" className="inline-flex items-center gap-1">
              <ShieldCheck className="size-3.5" aria-hidden="true" />Protected
            </span>}
            {pack.ratingCount > 0 && <span className="inline-flex items-center gap-1" aria-label={`Rated ${pack.avgRating.toFixed(1)} out of 5 by ${pack.ratingCount}`}>
              <Star className="size-3.5 text-amber-600 dark:text-amber-400" aria-hidden="true" />{pack.avgRating.toFixed(1)} ({pack.ratingCount})
            </span>}
            {pack.downloadCount > 0 && <span className="inline-flex items-center gap-1" aria-label={`${pack.downloadCount} installs`}>
              <Download className="size-3.5" aria-hidden="true" />{pack.downloadCount}
            </span>}
            {pack.featured && <span className="inline-flex items-center gap-1 text-amber-800 dark:text-amber-300"><Sparkles className="size-3.5" aria-hidden="true" />Featured</span>}
            <ArrowRight className="ml-auto size-4 shrink-0 text-slate-500 group-hover:text-primary-600 dark:text-slate-400" aria-hidden="true" />
          </div>
        </div>
      </div>
    </article>
  );
}

function FacetPicker({ label, value, facets, onChange }: {
  label: 'Category' | 'Tag' | 'Industry'; value: string; facets: (PackFacet & { slug?: string })[]; onChange: (value: string) => void;
}) {
  if (!facets.length && !value) return null;
  const selected = facets.find(facet => (facet.slug ?? facet.name) === value);
  return <label className="market-select" data-selected={Boolean(value)}>
    <select aria-label={label} title={selected?.name ?? label} value={value} onChange={event => onChange(event.target.value)}>
      <option value="">{{ Tag: 'All tags', Industry: 'All industries', Category: 'All categories' }[label]}</option>
      {value && !selected && <option value={value}>{value}</option>}
      {facets.map(facet => <option key={facet.slug ?? facet.name} value={facet.slug ?? facet.name}>
        {label === 'Tag' && facet.name === 'turnkey' ? 'Turnkey apps' : facet.name} ({facet.count})
      </option>)}
    </select>
    <ChevronDown aria-hidden="true" />
  </label>;
}

export default function PackGalleryPage() {
  const navigate = useNavigate();
  const user = useAuthStore(state => state.user);
  const signedIn = !!user;
  const isDemo = !!user?.isDemo;
  const fetchApps = useAppStore(state => state.fetchApps);
  const [params, setParams] = useSearchParams();
  const navigationType = useNavigationType();
  const activeParams = useRef(params);
  const searchField = useRef<HTMLInputElement>(null);
  const pendingSearch = useRef<string | null>(null);
  const resultsHeading = useRef<HTMLHeadingElement>(null);

  const activeTabParam = params.get('tab') ?? 'browse';
  const activeTab: 'browse' | 'plugins' | 'seller' =
    signedIn && !isDemo && (activeTabParam === 'plugins' || activeTabParam === 'seller')
      ? activeTabParam
      : 'browse';

  const searchQuery = params.get('q') ?? '';
  const category = params.get('category') ?? '';
  const industry = params.get('industry') ?? '';
  const tag = params.get('tag') ?? '';
  const itemType = params.get('type') ?? '';
  const pricing = params.get('pricing') ?? '';
  const requestedSort = params.get('sort') ?? '';
  const sort = Object.hasOwn(sortOptions, requestedSort) ? requestedSort : 'popular';
  const requestedPage = Number(params.get('page'));
  const page = Number.isSafeInteger(requestedPage) && requestedPage > 0 ? requestedPage : 1;
  const filtering = Boolean(searchQuery || category || industry || tag || itemType || pricing);
  const compact = params.get('view') === 'list';

  const [featured, setFeatured] = useState<CatalogPack[]>(bundledFeatured);
  const [facets, setFacets] = useState<PackFacets>({ categories: [], tags: [] });
  const [publishOpen, setPublishOpen] = useState(false);

  // Member Plugins & Licenses tab state
  const [memberPlugins, setMemberPlugins] = useState<MemberPlugin[]>([]);
  const [licenses, setLicenses] = useState<MarketplaceLicense[]>([]);
  const [loadingPlugins, setLoadingPlugins] = useState(false);
  const [removeTarget, setRemoveTarget] = useState<MemberPlugin | null>(null);
  const [removing, setRemoving] = useState(false);

  // Seller Listings & Sales tab state
  const [sellerStats, setSellerStats] = useState<MarketplaceSellerStats | null>(null);
  const [loadingSeller, setLoadingSeller] = useState(false);

  const browse = usePackBrowse({
    search: searchQuery,
    category,
    industry,
    tag,
    itemType,
    pricing,
    sort,
    page,
    limit: PAGE_SIZE,
    enabled: activeTab === 'browse',
  });
  const offlineUnavailable = Boolean(browse.error && (browse.softnOnly || industry || pricing === 'paid' || tag === 'turnkey' || (itemType && itemType !== 'application_package')));
  const bundled = useMemo(() => {
    if (!browse.error) return null;
    // The offline catalogue contains only free form packs.
    if (offlineUnavailable) return { packs: [], total: null, totalPages: 1 };
    return browseStarters(searchQuery, category, tag, sort, page, PAGE_SIZE);
  }, [browse.error, searchQuery, category, tag, sort, page, offlineUnavailable]);
  const bundledFacets = useMemo(() => !browse.error ? null : {
    categories: getStarterFacets(starterCatalog.flatMap(pack => pack.category ? [pack.category] : [])),
    tags: getStarterFacets(starterCatalog.flatMap(pack => pack.tags)),
  }, [browse.error]);
  const { categories, tags } = offlineUnavailable ? { categories: [], tags: [] } : bundledFacets ?? facets;
  const industries = browse.error ? [] : facets.industries ?? [];
  const turnkey = tags.find(t => t.name === 'turnkey');
  const { packs, totalPages, total } = bundled ?? browse;

  useLayoutEffect(() => {
    // A deferred URL replacement for an earlier keystroke must never overwrite
    // subsequent input. Browser history and explicit navigation still win.
    if (navigationType === 'REPLACE' && pendingSearch.current !== null && pendingSearch.current !== searchQuery) return;
    pendingSearch.current = null;
    activeParams.current = params;
    if (searchField.current && searchField.current.value !== searchQuery) searchField.current.value = searchQuery;
  }, [params, searchQuery, navigationType]);

  useEffect(() => {
    document.title = signedIn ? 'Marketplace — FormLogic' : 'Marketplace — FormLogic';
  }, [signedIn]);

  useEffect(() => {
    let current = true;
    if (!signedIn) void api.browsePacks({ sort: 'popular', limit: 6 }).then(result => {
      if (current && result.data) setFeatured(result.data.packs.filter(pack => pack.featured).slice(0, 3));
    }).catch(() => {});
    return () => { current = false; };
  }, [signedIn]);

  useEffect(() => {
    let current = true;
    void api.getPackFacets(itemType || undefined).then(({ data }) => {
      if (current) setFacets({
        industries: data?.industries ?? [],
        categories: data?.categories ?? [],
        tags: [...(data?.tags ?? [])].sort((a, b) => a.name.localeCompare(b.name)),
      });
    }).catch(() => { if (current) setFacets({ categories: [], tags: [] }); });
    return () => { current = false; };
  }, [itemType]);

  const loadMemberPluginsAndLicenses = useCallback(async () => {
    if (!signedIn || isDemo) return;
    setLoadingPlugins(true);
    try {
      const [pRes, lRes] = await Promise.all([api.listMemberPlugins(), api.getMarketplaceLicenses()]);
      if (pRes.data?.plugins) setMemberPlugins(pRes.data.plugins);
      if (lRes.data?.licenses) setLicenses(lRes.data.licenses);
    } finally {
      setLoadingPlugins(false);
    }
  }, [signedIn, isDemo]);

  const loadSellerDashboard = useCallback(async () => {
    if (!signedIn || isDemo) return;
    setLoadingSeller(true);
    try {
      const res = await api.getMarketplaceSellerSales();
      if (res.data) setSellerStats(res.data);
    } finally {
      setLoadingSeller(false);
    }
  }, [signedIn, isDemo]);

  useEffect(() => deferEffect(() => {
    if (activeTab === 'plugins') void loadMemberPluginsAndLicenses();
    if (activeTab === 'seller') void loadSellerDashboard();
  }), [activeTab, loadMemberPluginsAndLicenses, loadSellerDashboard]);

  function filter(changes: Record<string, string>, replace = false) {
    const next = queryWith(activeParams.current, { ...changes, page: '' });
    activeParams.current = next;
    setParams(next, { replace, preventScrollReset: true });
  }

  function changePage(next: number) {
    const query = queryWith(activeParams.current, { page: next > 1 ? String(next) : '' });
    activeParams.current = query;
    setParams(query, { preventScrollReset: true });
    resultsHeading.current?.focus({ preventScroll: true });
    resultsHeading.current?.scrollIntoView({ block: 'start', behavior: 'instant' });
  }

  function showCompact(value: boolean) {
    // Keep the current page and filters when switching between previews and the list.
    const next = queryWith(activeParams.current, { view: value ? 'list' : '' });
    activeParams.current = next;
    setParams(next, { replace: true, preventScrollReset: true });
  }

  function clearFilters() {
    filter({ q: '', category: '', industry: '', tag: '', type: '', pricing: '' });
    searchField.current?.focus();
  }

  if (activeTab === 'browse' && !browse.error && !browse.loading && page > Math.max(1, totalPages)) {
    const lastPage = Math.max(1, totalPages);
    return <Navigate replace to={{ pathname: '/packs', search: queryWith(params, { page: lastPage === 1 ? '' : String(lastPage) }).toString() }} />;
  }

  const context = params.toString();
  // The popular grid already starts with the featured listings. Keep shortcuts
  // to them when sorting brings a different set to the top.
  const selection = (browse.error ? bundledFeatured : featured)
    .filter(item => !packs.slice(0, 3).some(pack => pack.slug === item.slug));

  const togglePluginEnabled = async (plugin: MemberPlugin, enabled: boolean) => {
    const res = await api.updateMemberPlugin(plugin.id, { enabled });
    if (res.error) { toast.error('Update failed', res.error); return; }
    toast.success(enabled ? 'Plugin enabled' : 'Plugin paused');
    await loadMemberPluginsAndLicenses();
  };

  const uninstallPlugin = async () => {
    if (!removeTarget || removing) return;
    setRemoving(true);
    try {
      const res = await api.uninstallMemberPlugin(removeTarget.id);
      if (res.error) { toast.error('Uninstall failed', res.error); return; }
      setRemoveTarget(null);
      toast.success('Plugin uninstalled');
      await loadMemberPluginsAndLicenses();
    } finally {
      setRemoving(false);
    }
  };

  const openPublishModal = () => {
    void fetchApps();
    setPublishOpen(true);
  };

  const library = <>
    {!signedIn && <header className="market-intro">
      <div className="flex items-center justify-between gap-3">
        <span className="inline-flex items-center gap-2 text-sm font-semibold text-primary-700 dark:text-primary-300">
          <Store className="size-4" aria-hidden="true" />Marketplace
        </span>
        <Link to="/login?redirect=/packs" className="market-publish">
          <Plus className="size-4" aria-hidden="true" />Sell or publish
        </Link>
      </div>
      <h1 className="text-[clamp(1.875rem,4vw,2.875rem)] font-semibold leading-[1.1] tracking-[-0.045em]">
        {browse.softnOnly ? <>Ready-to-use <span className="text-primary-700 dark:text-primary-300">SoftN apps</span></> :
          <>SoftN Apps, Plugins <span className="whitespace-nowrap text-primary-700 dark:text-primary-300">&amp; Templates</span></>}
      </h1>
      <p className="mt-2 text-[15px] leading-relaxed text-slate-600 dark:text-slate-300">
        {browse.softnOnly ? 'Search by trade or task. Try a live preview, then install the app in your own workspace.' :
          <>Find tools for your workspace. Try listings marked “Live sandbox” in a private preview.</>}
      </p>
    </header>}

    {signedIn && !isDemo && (
      <div className="market-toolbar flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 pb-4 dark:border-white/10">
        <div data-bot-showcase="marketplace-sections" className="market-sections flex items-center gap-1" role="tablist" aria-label="Marketplace sections"
          onKeyDown={event => {
            if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
            event.preventDefault();
            const tabs = Array.from(event.currentTarget.querySelectorAll('button'));
            const index = tabs.findIndex(tab => tab === event.target);
            const next = event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1
              : (index + (event.key === 'ArrowLeft' ? -1 : 1) + tabs.length) % tabs.length;
            tabs[next]?.focus();
            tabs[next]?.click();
          }}>
          {([
            ['browse', 'Browse', 'Browse Marketplace', Store],
            ['plugins', 'My plugins', 'My Plugins & Licenses', Puzzle],
            ['seller', 'Sales', 'My Listings & Sales', TrendingUp],
          ] as const).map(([key, shortLabel, label, Icon]) => (
            <button
              key={key}
              type="button"
              role="tab"
              tabIndex={activeTab === key ? 0 : -1}
              aria-label={label}
              aria-selected={activeTab === key}
              onClick={() => filter({ tab: key === 'browse' ? '' : key })}
              className={cn(
                'inline-flex min-h-10 cursor-pointer items-center gap-2 rounded-lg px-3 text-sm font-semibold transition',
                activeTab === key
                  ? 'bg-primary-100 text-primary-800 dark:bg-primary-500/15 dark:text-primary-200'
                  : 'text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-white/5'
              )}
            >
              <Icon className="hidden h-4 w-4 @2xl/packs:block" aria-hidden="true" />
              <span className="@2xl/packs:hidden">{shortLabel}</span>
              <span className="hidden @2xl/packs:inline">{label}</span>
            </button>
          ))}
        </div>

        <Button
          variant="primary"
          size="md"
          aria-label="Publish App or Plugin"
          title="Publish App or Plugin"
          className="market-new"
          onClick={openPublishModal}
          leftIcon={<Plus className="h-4 w-4" />}
        >
          <span className="hidden @2xl/packs:inline">Publish App or Plugin</span>
          <span className="hidden @sm/packs:inline @2xl/packs:hidden">Publish</span>
        </Button>
      </div>
    )}

    {activeTab === 'browse' && <div>
      {browse.error && <p role="status" className="mb-4 rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-700 dark:border-slate-700 dark:text-slate-300">
        {offlineUnavailable ? 'The live catalogue is unavailable. Your filters are saved.' : 'Browsing the bundled starter catalogue. Live marketplace details and installation need a connection.'}{' '}
        <button type="button" onClick={browse.retry} className="min-h-9 text-primary-700 underline dark:text-primary-300">Retry live catalogue</button>
      </p>}

      <div className="mb-2 flex flex-wrap items-center justify-between gap-2 text-sm">
        <SuiteLink />
        <Link to={{ pathname: '/industries', search: context }} className="inline-flex min-h-10 items-center gap-2 font-medium text-primary-700 hover:underline dark:text-primary-300">Explore industries <ArrowRight className="size-4" aria-hidden="true" /></Link>
        {!offlineUnavailable && (categories.length > 0 || tags.length > 0) && <span className="text-xs text-slate-600 dark:text-slate-300">Filter counts cover the {browse.error ? 'bundled starters' : itemType ? 'selected product type' : 'whole catalogue'}.</span>}
      </div>
      {turnkey && <div className="mb-3 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm">
        <button type="button" aria-pressed={tag === 'turnkey'}
          onClick={() => filter({ tag: tag === 'turnkey' ? '' : 'turnkey', category: '', industry: '', type: '', pricing: '' })}
          className="inline-flex min-h-10 items-center gap-2 rounded-full border border-primary-300 px-4 font-medium text-primary-800 aria-pressed:bg-primary-100 dark:text-primary-200 dark:aria-pressed:bg-primary-950">
          <Box className="size-4" aria-hidden="true" />Turnkey apps ({turnkey.count})
          {tag === 'turnkey' && <X className="size-4" aria-hidden="true" />}
        </button>
        {tag === 'turnkey' && <span className="text-slate-600 dark:text-slate-300">Listings with optional Aokie support show the request type.</span>}
      </div>}

      <search data-bot-showcase="marketplace-catalog" aria-label="Marketplace catalogue" className="market-controls">
        <label className="market-search">
          <Search className="size-[18px] shrink-0" aria-hidden="true" />
          <input ref={searchField} type="search" aria-label="Search marketplace"
            placeholder="Search by trade, task or tag" defaultValue={searchQuery}
            onChange={event => {
              pendingSearch.current = event.target.value;
              filter({ q: event.target.value }, true);
            }} />
        </label>
        <FacetPicker label="Industry" value={industry} facets={industries} onChange={value => filter({ industry: value, category: '' })} />
        <FacetPicker label="Category" value={category} facets={categories} onChange={value => filter({ category: value, industry: '', tag: tag === 'turnkey' ? tag : '' })} />
        <FacetPicker label="Tag" value={tag} facets={tags} onChange={value => filter({ tag: value, category: '' })} />
        <label className="market-select market-sort">
          <ArrowUpDown aria-hidden="true" />
          <select value={sort} aria-label="Sort by" onChange={event => filter({ sort: event.target.value === 'popular' ? '' : event.target.value })}>
            {Object.entries(sortOptions).map(([key, name]) => <option key={key} value={key}>{name}</option>)}
          </select>
          <ChevronDown aria-hidden="true" />
        </label>
      </search>

      <div className="market-filters">
        {!browse.softnOnly && <div className="market-types" role="group" aria-label="Filter by product type">
          {([
            ['', 'All', Store],
            ['softn_app', 'SoftN apps', Box],
            ['plugin', 'Plugins', Puzzle],
            ['application_package', 'Form packs', Package],
          ] as const).map(([val, label, Icon]) => (
            <button key={val || 'all'} type="button" aria-pressed={itemType === val} onClick={() => filter({ type: val, industry: val && val !== 'softn_app' ? '' : industry })}>
              <Icon className="size-4" aria-hidden="true" />{label}
            </button>
          ))}
        </div>}
        <div className="market-pricing" role="group" aria-label="Filter by pricing">
          {[['', 'All prices'], ['free', 'Free'], ['paid', 'Paid']].map(([val, label]) => (
            <button key={val || 'any'} type="button" aria-pressed={pricing === val} onClick={() => filter({ pricing: val })}>
              {label}
            </button>
          ))}
        </div>
      </div>

      {requestedSort && browse.order === 'curated' && sort !== 'curated' && Boolean(total) && <p className="mt-3 text-sm text-slate-600 dark:text-slate-300">
        No {sort === 'newest' ? 'publication dates' : sort === 'top_rated' ? 'ratings' : 'download counts'} yet. Featured apps appear first, then listings by name.
      </p>}
      {!offlineUnavailable && !signedIn && !filtering && !browse.loading && page === 1 && selection.length > 0 &&
        <section className="flex flex-wrap items-center gap-x-4 gap-y-1 py-2">
          <h2 className="flex items-center gap-2 text-sm font-semibold"><Sparkles className="size-4" aria-hidden="true" />Featured</h2>
          {selection.map(pack => <Link key={pack.id} to={{ pathname: `/packs/${pack.slug}`, search: context }} className="inline-flex min-h-9 min-w-0 max-w-full items-center gap-1.5 rounded text-sm font-medium text-primary-700 hover:underline dark:text-primary-300"><span className="min-w-0 wrap-anywhere">{pack.name}</span><ArrowRight className="size-3.5 shrink-0" aria-hidden="true" /></Link>)}
        </section>}

      <section aria-labelledby="templates-results" className="min-w-0">
        <div className="market-results">
          <h2 id="templates-results" tabIndex={-1} ref={resultsHeading} aria-live="polite" className="scroll-mt-24 text-sm font-medium text-slate-600 dark:text-slate-300">
            {browse.loading ? 'Searching…' : typeof total === 'number' ? plural(total, 'listing') : 'Marketplace listings'}
          </h2>
          {filtering && <button type="button" onClick={clearFilters}
            className="inline-flex min-h-10 cursor-pointer items-center gap-1 rounded-md text-sm font-medium text-primary-700 hover:underline dark:text-primary-300">
            <X className="size-3.5" aria-hidden="true" />Clear filters
          </button>}
          <div data-bot-showcase="marketplace-layout" className="market-view" role="group" aria-label="Listing layout">
            <button type="button" aria-label="Grid view" title="Grid view" aria-pressed={!compact} onClick={() => showCompact(false)}>
              <LayoutGrid className="size-4" aria-hidden="true" />
            </button>
            <button type="button" aria-label="List view" title="List view" aria-pressed={compact} onClick={() => showCompact(true)}>
              <List className="size-[18px]" aria-hidden="true" />
            </button>
          </div>
        </div>
        {browse.loading ? <div className={compact ? 'grid gap-3' : grid} role="status" aria-busy="true" aria-label="Loading marketplace">
          {Array.from({ length: 6 }, (_, i) => <Skeleton key={i} className={compact ? 'h-28 rounded-xl' : 'aspect-[1.04] rounded-2xl'} />)}
        </div> : offlineUnavailable ? null : packs.length === 0 ? <div role="status" className="rounded-xl border border-dashed border-slate-300 px-4 py-12 text-center dark:border-slate-700">
          <Package className="mx-auto mb-3 size-8 text-slate-400" aria-hidden="true" />
          <p className="font-semibold text-slate-900 dark:text-white">{filtering ? 'No matching listings' : 'No listings available yet'}</p>
          <p className="mt-1 text-sm text-slate-600 dark:text-slate-400">
            {filtering ? 'Try a shorter search or remove a filter to see more listings.' : 'Be the first to publish a SoftN app or modular plugin.'}
          </p>
          {filtering ? (
            <Button variant="outline" className="mt-4" onClick={clearFilters}>Browse all listings</Button>
          ) : signedIn && !isDemo && (
            <Button variant="primary" size="sm" className="mt-4" onClick={openPublishModal} leftIcon={<Plus className="h-4 w-4" />}>
              Publish App or Plugin
            </Button>
          )}
        </div> : <div className={compact ? 'grid gap-3' : grid}>{packs.map(pack => <PackCard key={pack.id} pack={pack} search={context} compact={compact} />)}</div>}
        {!browse.loading && totalPages > 1 && <nav aria-label="Marketplace result pages" className="mt-5 flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 pt-4 dark:border-slate-800">
          <p className="text-sm tabular-nums text-slate-600 dark:text-slate-300">Page {page} of {totalPages}</p>
          <div className="flex gap-2">
            <Button variant="outline" size="sm" disabled={page <= 1} onClick={() => changePage(page - 1)} leftIcon={<ChevronLeft className="size-4" />}>Previous</Button>
            <Button variant="outline" size="sm" disabled={page >= totalPages} onClick={() => changePage(page + 1)} rightIcon={<ChevronRight className="size-4" />}>Next</Button>
          </div>
        </nav>}
      </section>
    </div>}

    {/* My Plugins & Licenses Tab */}
    {activeTab === 'plugins' && (
      <div className="space-y-6">
        <section className="space-y-3">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <div>
              <h2 className="text-lg font-semibold text-slate-900 dark:text-white">Installed Modular Plugins</h2>
              <p className="text-sm text-slate-500 dark:text-slate-400">Attach these SoftN plugins to any of your apps from the app&rsquo;s Settings → Modular Plugins panel.</p>
            </div>
            <Button variant="outline" size="sm" onClick={() => filter({ tab: '', type: 'plugin' })} leftIcon={<Puzzle className="h-4 w-4" />}>
              Find more plugins
            </Button>
          </div>
          {loadingPlugins ? (
            <Skeleton className="h-32 rounded-xl" />
          ) : memberPlugins.length === 0 ? (
            <div className="rounded-2xl border border-dashed border-slate-300 bg-white px-6 py-10 text-center dark:border-slate-700 dark:bg-slate-900">
              <Puzzle className="mx-auto mb-3 h-8 w-8 text-slate-400" />
              <p className="font-semibold text-slate-900 dark:text-white">No plugins installed yet</p>
              <p className="mt-1 text-sm text-slate-500 dark:text-slate-400">Browse Modular Plugins to install SoftN extensions for your workspace and apps.</p>
              <Button variant="primary" size="sm" className="mt-4" onClick={() => filter({ tab: '', type: 'plugin' })}>
                Browse Plugins
              </Button>
            </div>
          ) : (
            <div className="grid grid-cols-[repeat(auto-fill,minmax(min(100%,24rem),1fr))] gap-3">
              {memberPlugins.map(plugin => (
                <div key={plugin.id} className="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm dark:border-slate-700 dark:bg-slate-900">
                  <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0 flex-1 basis-56 wrap-anywhere">
                      <div className="flex flex-wrap items-center gap-2">
                        <Link to={{ pathname: `/packs/${plugin.catalogSlug}`, search: context }} className="font-semibold text-slate-900 hover:text-primary-600 dark:text-white dark:hover:text-primary-300">
                          {plugin.name}
                        </Link>
                        <span className="rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-600 dark:bg-slate-800 dark:text-slate-300">v{plugin.version}</span>
                        {plugin.sourceProtected && (
                          <span className="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300">
                            <ShieldCheck className="h-3 w-3" />Protected
                          </span>
                        )}
                      </div>
                      {plugin.description && <p className="mt-1 text-sm text-slate-600 dark:text-slate-400">{plugin.description}</p>}
                      <p className="mt-2 text-xs text-slate-500 dark:text-slate-400">
                        Attached to {plural(plugin.attachedAppCount, 'app')}
                        {plugin.manifest?.hasBackend ? ` · ${plugin.manifest.backendRuntime || 'SoftN'} backend` : ''}
                      </p>
                    </div>
                    <div className="flex items-center gap-2 @lg/packs:flex-col @lg/packs:items-end">
                      <Switch
                        label="Active"
                        checked={plugin.enabled}
                        onChange={(checked) => void togglePluginEnabled(plugin, checked)}
                      />
                      <Button variant="ghost" size="sm" aria-label={`Remove ${plugin.name}`} onClick={() => setRemoveTarget(plugin)} leftIcon={<Trash2 className="h-3.5 w-3.5 text-red-500" />}>
                        Remove
                      </Button>
                    </div>
                  </div>
                </div>
              ))}
            </div>
          )}
        </section>

        <section className="space-y-3">
          <h2 className="text-lg font-semibold text-slate-900 dark:text-white">My Marketplace Licenses</h2>
          {licenses.length === 0 ? (
            <p className="text-sm text-slate-500 dark:text-slate-400">Purchased and claimed Marketplace licenses appear here.</p>
          ) : (
            <div className="overflow-hidden rounded-2xl border border-slate-200 bg-white dark:border-slate-700 dark:bg-slate-900">
              <div className="divide-y divide-slate-200 dark:divide-slate-800">
                {licenses.map(lic => (
                  <div key={lic.id} className="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                    <div className="min-w-0">
                      <Link to={{ pathname: `/packs/${lic.catalogSlug ?? ''}`, search: context }} className="wrap-anywhere font-semibold text-slate-900 hover:text-primary-600 dark:text-white dark:hover:text-primary-300">
                        {lic.catalogName || lic.catalogSlug}
                      </Link>
                      <p className="mt-0.5 flex flex-wrap items-center gap-2 text-xs text-slate-500 dark:text-slate-400">
                        <span className="inline-flex min-w-0 items-center gap-1 font-mono wrap-anywhere"><KeyRound className="h-3 w-3 shrink-0" />{lic.licenseKey}</span>
                        <span>·</span>
                        <span>{formatPrice(lic.priceCents, lic.billingModel, lic.currency)}</span>
                      </p>
                    </div>
                    <Button variant="outline" size="sm" onClick={() => navigate({ pathname: `/packs/${lic.catalogSlug ?? ''}`, search: context })}>
                      Open listing
                    </Button>
                  </div>
                ))}
              </div>
            </div>
          )}
        </section>
      </div>
    )}

    {/* My Listings & Sales Tab */}
    {activeTab === 'seller' && (
      <div className="space-y-5">
        {loadingSeller ? (
          <Skeleton className="h-40 rounded-2xl" />
        ) : (
          <>
            <div className="grid gap-3 sm:grid-cols-3">
              <div className="rounded-2xl border border-slate-200 bg-white p-4 dark:border-slate-700 dark:bg-slate-900">
                <p className="text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">Gross Revenue</p>
                <p className="mt-1 flex items-center gap-1 text-2xl font-bold text-slate-900 dark:text-white">
                  <DollarSign className="h-5 w-5 text-emerald-600" />
                  {((sellerStats?.grossRevenueCents ?? 0) / 100).toFixed(2)}
                </p>
              </div>
              <div className="rounded-2xl border border-slate-200 bg-white p-4 dark:border-slate-700 dark:bg-slate-900">
                <p className="text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">Active Licenses</p>
                <p className="mt-1 text-2xl font-bold text-slate-900 dark:text-white">{sellerStats?.totalLicenses ?? 0}</p>
              </div>
              <div className="rounded-2xl border border-slate-200 bg-white p-4 dark:border-slate-700 dark:bg-slate-900">
                <p className="text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">Published Listings</p>
                <p className="mt-1 text-2xl font-bold text-slate-900 dark:text-white">{sellerStats?.listings.length ?? 0}</p>
              </div>
            </div>

            {(sellerStats?.listings.length ?? 0) === 0 ? (
              <div className="rounded-2xl border border-dashed border-slate-300 bg-white px-6 py-12 text-center dark:border-slate-700 dark:bg-slate-900">
                <Store className="mx-auto mb-3 h-9 w-9 text-primary-500" />
                <h3 className="text-base font-semibold text-slate-900 dark:text-white">Start selling on the FormLogic Marketplace</h3>
                <p className="mx-auto mt-1 max-w-md text-sm text-slate-500 dark:text-slate-400">
                  Upload any .softn app or plugin — FormLogic hosts it privately, provides a live sandbox demo (with backend) to buyers, and keeps your source code hidden.
                </p>
                <Button variant="primary" className="mt-4" onClick={openPublishModal} leftIcon={<Plus className="h-4 w-4" />}>
                  Publish Your First App or Plugin
                </Button>
              </div>
            ) : (
              <div className="overflow-hidden rounded-2xl border border-slate-200 bg-white dark:border-slate-700 dark:bg-slate-900">
                <div className="divide-y divide-slate-200 dark:divide-slate-800">
                  {sellerStats?.listings.map(item => (
                    <div key={item.id} className="flex flex-wrap items-center justify-between gap-3 px-4 py-3.5">
                      <div className="min-w-0">
                        <div className="flex flex-wrap items-center gap-2">
                          <Link to={{ pathname: `/packs/${item.slug}`, search: context }} className="wrap-anywhere font-semibold text-slate-900 hover:text-primary-600 dark:text-white dark:hover:text-primary-300">
                            {item.name}
                          </Link>
                          <span className="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700 dark:bg-slate-800 dark:text-slate-300">
                            {item.itemType === 'plugin' ? 'Plugin' : item.itemType === 'softn_app' ? 'SoftN App' : 'Pack'}
                          </span>
                          {item.sourceVisibility === 'private' && (
                            <span className="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300">
                              <ShieldCheck className="h-3 w-3" />Source Hidden
                            </span>
                          )}
                        </div>
                        <p className="mt-0.5 text-xs text-slate-500 dark:text-slate-400">
                          {formatPrice(item.priceCents, item.billingModel, item.currency)} · {plural(item.downloadCount, 'install')} · {plural(item.licenseCount, 'license')} · ${(item.revenueCents / 100).toFixed(2)} revenue
                        </p>
                      </div>
                      <Button variant="outline" size="sm" onClick={() => navigate({ pathname: `/packs/${item.slug}`, search: context })}>
                        View listing
                      </Button>
                    </div>
                  ))}
                </div>
              </div>
            )}
          </>
        )}
      </div>
    )}

    {removeTarget && <ConfirmDialog
      isOpen
      title="Remove plugin?"
      message={`Remove ${removeTarget.name} from your workspace? It is attached to ${plural(removeTarget.attachedAppCount, 'app')}. To pause it instead, turn off Active.`}
      variant="danger"
      confirmLabel="Remove plugin"
      isLoading={removing}
      onClose={() => { if (!removing) setRemoveTarget(null); }}
      onConfirm={uninstallPlugin}
    />}
    <PublishSoftnModal
      isOpen={publishOpen}
      onClose={() => setPublishOpen(false)}
      onPublished={(newSlug) => {
        browse.retry();
        navigate(`/packs/${newSlug}`);
      }}
    />
  </>;

  return <MarketplaceLayout title="Marketplace" actions={signedIn && <Button variant="outline" size="sm" onClick={() => navigate('/apps')} leftIcon={<LibraryBig className="size-4" />}>My apps</Button>}>
    {signedIn ? <PageBody className="market-gallery space-y-5">{library}</PageBody>
      : <div className="market-gallery lv2-container pb-16">{library}</div>}
  </MarketplaceLayout>;
}
