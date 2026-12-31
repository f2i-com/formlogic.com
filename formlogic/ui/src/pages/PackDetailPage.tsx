import { SuiteLink } from '../components/suites/SuiteLink';
import { downloadPackProjects } from '../lib/packProjectDownload';
import { measurePilot } from '../lib/pilotMetrics';
import { API_BASE_URL } from '../lib/apiBase';
import { starterCatalog } from '../lib/starterCatalog';
import '../components/landing-v2/styles';
import { MarketplaceLayout } from '../components/layout/MarketplaceLayout';
import { PageBody } from '../components/layout/PageBody';
import { useState, useEffect, useCallback, useRef, type ReactNode } from 'react';
import { parseServerDate, cn } from '../lib/utils';
import { useParams, useNavigate, useLocation, Link } from 'react-router-dom';
import {
  ArrowLeft,
  ArrowRight,
  Download,
  Star,
  Package,
  FileText,
  LayoutGrid,
  Calendar,
  User,
  ChevronDown,
  ChevronRight,
  Loader2,
  CheckCircle,
  ExternalLink,
  ShieldAlert,
  ShieldCheck,
  Box,
  Puzzle,
  CreditCard,
  Database,
  KeyRound,
  Workflow,
} from 'lucide-react';
import { Button } from '../components/ui/Button';
import { LoadFailure } from '../components/ui/LoadFailure';
import { Badge } from '../components/ui/Badge';
import { PackIcon } from '../components/ui/PackIcon';
import { Panel, PANEL_ANCHOR } from '../components/ui/Panel';
import { MarketplaceDemoFrame } from '../components/marketplace/MarketplaceDemoFrame';
import { MarketplaceTags } from '../components/marketplace/MarketplaceTags';
import { api, type CatalogPack, type MarketplaceLicense, type PackVersionInfo, type PackRatingEntry, type PackData, type PackDescribeResult } from '../lib/api';
import { PackScreenshots } from '../components/builder/PackScreenshots';
import { TrustBadge, CapabilityReview } from '../components/builder/TrustBadge';
import { reviewableConnectorGrants } from '../lib/packTrust';
import { packHasCodeScreen, packHasLogicScript } from '../lib/packTrust';
import { toast } from '../stores/toastStore';
import { useFormStore } from '../stores/formStore';
import { useAppStore } from '../stores/appStore';
import { useAuthStore } from '../stores/authStore';
import { useInstalledNodeStore } from '../stores/installedNodeStore';
import { deferEffect } from '../lib/deferredEffect';
import { profileForPack, requestTypes } from '../components/apps/receptionistProfile';

type PackDetail = CatalogPack & {
  versions: PackVersionInfo[];
  formTitles?: string[];
  appNames?: string[];
  compatiblePlugins?: CatalogPack[];
};

function formatPriceLabel(cents?: number, billing?: string, currency = 'USD'): string {
  if (!cents || cents <= 0 || billing === 'free') return 'Free';
  const amt = (cents / 100).toFixed(cents % 100 === 0 ? 0 : 2);
  const sym = currency === 'USD' ? '$' : `${currency} `;
  return billing === 'subscription' ? `${sym}${amt}/mo` : `${sym}${amt}`;
}

const newCopyId = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('');

const plural = (n: number, word: string) => `${n} ${word}${n === 1 ? '' : 's'}`;

export default function PackDetailPage() {
  const { slug } = useParams<{ slug: string }>();
  const account = useAuthStore((s) => s.user?.id);
  return <PackDetailContent key={JSON.stringify([slug, account])} />;
}

function PackDetailContent() {
  const { slug } = useParams<{ slug: string }>();
  const navigate = useNavigate();
  const user = useAuthStore((s) => s.user);
  const { search } = useLocation();
  const context = new URLSearchParams(search);
  const fromIndustry = context.get('fromIndustry') ?? '';
  const backToIndustry = /^[a-z][a-z0-9-]{0,39}$/.test(fromIndustry);
  context.delete('fromIndustry');
  const filters = context.size ? '?' + context.toString() : '';
  const galleryUrl = (backToIndustry ? '/industries/' + fromIndustry : '/packs') + filters;
  // Send anonymous visitors to sign in (preserving where they were) instead of
  // letting install/rate dead-end on an auth error.
  const goSignIn = useCallback(
    () => navigate(`/login?redirect=${encodeURIComponent(window.location.pathname + window.location.search)}`),
    [navigate]
  );

  const [pack, setPack] = useState<PackDetail | null>(null);
  const [bundledPreview, setBundledPreview] = useState(false);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [installing, setInstalling] = useState(false);
  const [installed, setInstalled] = useState(false);
  const [downloadingSources, setDownloadingSources] = useState(false);
  const [versionsExpanded, setVersionsExpanded] = useState(false);
  // Pre-install capability review (spec §30.1): the downloaded pack + server-computed trust/capabilities.
  const [consent, setConsent] = useState<{ dl: PackData; catalogId: string | null; versionId: string | null; review: PackDescribeResult | null; planId?: string; planDigest?: string } | null>(null);
  // APP-502: the connector grants the user has ticked to approve in the review.
  const [approvedGrants, setApprovedGrants] = useState<Set<string>>(new Set());
  const reviewPanel = useRef<HTMLElement>(null);
  const reviewTrigger = useRef<HTMLButtonElement>(null);
  const showReview = useCallback(() => {
    reviewPanel.current?.focus({ preventScroll: true });
    reviewPanel.current?.scrollIntoView?.({ block: 'start' });
  }, []);
  // Installation can be started above or below the review, including from an older version.
  useEffect(() => {
    if (installing) return;
    if (consent) {
      showReview();
    } else if (reviewTrigger.current) {
      reviewTrigger.current.focus();
      reviewTrigger.current = null;
    }
  }, [consent, installing, showReview]);

  // The shared Demo account has every pack pre-installed — treat it as "view the demo", never
  // "Installed"/"Install" (installs are blocked on the demo anyway).
  const isDemo = !!user?.isDemo;
  // Demo app(s) for this pack (by catalog slug) so any visitor can view it live.
  const [demoApps, setDemoApps] = useState<Array<{ slug: string; name: string }>>([]);
  const [launchingDemo, setLaunchingDemo] = useState(false);

  // Marketplace commerce & SoftN/Plugin protected install state
  const [activeLicense, setActiveLicense] = useState<MarketplaceLicense | null>(null);
  const [purchasing, setPurchasing] = useState(false);
  const [installedAppId, setInstalledAppId] = useState<string | null>(null);
  const [installedMgmtAppId, setInstalledMgmtAppId] = useState<string | null>(null);
  const [installedPluginSuccess, setInstalledPluginSuccess] = useState(false);
  const [attachAppId, setAttachAppId] = useState<string>('');
  const [bundleMode, setBundleMode] = useState<'bundle' | 'softn_only' | 'link_forms'>('bundle');
  const [linkTargetSoftnAppId, setLinkTargetSoftnAppId] = useState<string>('');
  const myApps = useAppStore((s) => s.apps);
  type Options = NonNullable<Awaited<ReturnType<typeof api.getSoftnInstallOptions>>['data']>;
  const [options, setOptions] = useState<Options | null>(null);
  const [optionsError, setOptionsError] = useState(false);
  const [instanceId, setInstanceId] = useState('');
  const [copyId, setCopyId] = useState('');
  const [installRefresh, setInstallRefresh] = useState(0);
  const requestEpoch = useRef(0);
  useEffect(() => () => { requestEpoch.current++; }, []);

  // Ratings
  const [ratings, setRatings] = useState<PackRatingEntry[]>([]);
  const [userRating, setUserRating] = useState<{ rating: number; review: string | null } | null>(null);
  const [hoverRating, setHoverRating] = useState(0);
  const [ratingInput, setRatingInput] = useState(0);
  const [reviewInput, setReviewInput] = useState('');
  const [submittingRating, setSubmittingRating] = useState(false);
  // With no reviews the ratings block collapses to one quiet line; this expands
  // the rating form for whoever wants to be first.
  const [showRatingForm, setShowRatingForm] = useState(false);

  const refreshForms = useFormStore((s) => s.refreshForms);
  const fetchApps = useAppStore((s) => s.fetchApps);

  useEffect(() => {
    if (pack?.slug && pack.visibility === 'public') measurePilot('listing', pack.slug);
    document.title = pack ? `${pack.name} — FormLogic marketplace` : 'Marketplace — FormLogic';
  }, [pack]);

  const launchDemo = useCallback(async (appSlug: string) => {
    if (launchingDemo) return;
    setLaunchingDemo(true);
    try {
      const res = await api.startDemo();
      if (res.error) { toast.error('Could not start the demo'); return; }
      window.open(`/app/${appSlug}`, '_blank', 'noopener'); // shares the demo cookie; keeps this tab
    } finally {
      setLaunchingDemo(false);
    }
  }, [launchingDemo]);

  const loadPackDetail = useCallback(async (shouldApply: () => boolean = () => true) => {
    if (!slug) return;
    const epoch = ++requestEpoch.current;
    setLoading(true); setPack(null); setBundledPreview(false);
    setInstalled(false); setInstalledAppId(null); setInstalledMgmtAppId(null); setInstalledPluginSuccess(false);
    setActiveLicense(null); setConsent(null); setApprovedGrants(new Set());
    setOptions(null); setOptionsError(false); setInstanceId(''); setCopyId('');
    setLinkTargetSoftnAppId(''); setAttachAppId(''); setBundleMode('bundle');
    try {
      const result = await api.getPackDetail(slug);
      if (shouldApply() && epoch === requestEpoch.current) {
        if (result.data?.pack) {
          setPack(result.data.pack);
          setBundleMode(result.data.pack.installation?.modes[0] ?? 'bundle');
          setLoadError(null);
        } else if (starterCatalog.some(pack => pack.slug === slug)) {
          setPack(starterCatalog.find(pack => pack.slug === slug)!); setBundledPreview(true); setLoadError(null);
        } else if (result.status === 404) {
          // A genuine 404 is the only case that means "this template doesn't exist".
          setLoadError(null);
        } else {
          setLoadError(typeof result.error === 'string' ? result.error : 'Please try again.');
        }
      }
    } catch (e) {
      // Silently failing rendered "Pack not found" — asserting the template does not
      // exist when in fact we could not reach the server.
      if (shouldApply() && epoch === requestEpoch.current) setLoadError(e instanceof Error ? e.message : 'Please try again.');
    } finally {
      if (shouldApply() && epoch === requestEpoch.current) setLoading(false);
    }
  }, [slug]);

  const loadRatings = useCallback(async (shouldApply: () => boolean = () => true) => {
    if (!slug) return;
    try {
      const result = await api.getPackRatings(slug);
      if (shouldApply() && result.data) {
        setRatings(result.data.ratings);
        if (result.data.userRating) {
          setUserRating(result.data.userRating);
          setRatingInput(result.data.userRating.rating);
          setReviewInput(result.data.userRating.review || '');
        }
      }
    } catch {
      // silently fail
    }
  }, [slug]);

  const ratingsSlug = pack && !pack.folderSource ? pack.slug : null;
  useEffect(() => deferEffect(() => {
    if (!ratingsSlug) return;
    let cancelled = false;
    void loadRatings(() => !cancelled);
    return () => { cancelled = true; };
  }), [ratingsSlug, loadRatings]);


  useEffect(() => deferEffect(() => {
    if (!slug) return;
    let cancelled = false;
    const shouldApply = () => !cancelled;
    void loadPackDetail(shouldApply);
    api.getDemoApps().then((r) => {
      if (cancelled) return;
      setDemoApps((r.data?.apps ?? [])
        .filter((a) => a.catalogSlug === slug && a.slug)
        .map((a) => ({ slug: a.slug, name: a.name })));
    }).catch(() => { /* demo may be disabled */ });
    return () => { cancelled = true; };
  }), [slug, loadPackDetail, loadRatings]);

  useEffect(() => {
    if (!pack || !user || isDemo) return;
    return deferEffect(() => {
      let stale = false;
      const epoch = requestEpoch.current;
      const current = () => !stale && epoch === requestEpoch.current;
      if (pack.bundledSoftnPack) {
        if (!pack.installation || pack.sourceVisibility === 'private') return;
        void api.getSoftnInstallOptions(pack.slug).then(({ data }) => {
          if (!current()) return;
          if (!data || data.revision !== pack.installation?.revision) {
            setOptions(null); setOptionsError(true);
            return;
          }
          setOptions(data); setOptionsError(false);
          if (data.hasInstallation && !data.instances.length) {
            const archivedReplacement = newCopyId();
            setCopyId(id => id || archivedReplacement);
          }
          setLinkTargetSoftnAppId((id) => data.targets.some(t => t.id === id && !t.reason) ? id : '');
        }).catch(() => { if (current()) { setOptions(null); setOptionsError(true); } });
      } else {
        void api.getInstalledPacks().then(({ data }) => {
          if (!current()) return;
          const installs = data?.installations ?? [];
          setInstalled(installs.some((i) => i.catalogId === pack.id || (pack.folderSource === true && i.packId === pack.slug)));
        }).catch(() => {});
        if (pack.itemType === 'softn_app') {
          void api.getApps().then(({ data }) => {
            if (!current()) return;
            const instances = (data?.apps ?? []).filter(a => a.ownerId === user.id && a.status !== 'archived' && a.settings?.marketplaceCatalogId === pack.id)
              .map(a => ({ id: a.id, name: a.name, version: '', kind: 'softn' as const }));
            setOptions({ instances, targets: [], revision: '', hasInstallation: !!instances.length });
          }).catch(() => {});
        }
      }
      return () => { stale = true; };
    });
  }, [pack, user, isDemo, installRefresh]);

  // Check if signed-in member already owns an active license for this Marketplace SoftN app / plugin
  useEffect(() => {
    if (!pack || !user || isDemo) return;
    if (pack.itemType !== 'softn_app' && pack.itemType !== 'plugin') return;
    if (typeof api.getMarketplaceLicenses !== 'function') return;
    let cancelled = false;
    return deferEffect(() => {
      void api.getMarketplaceLicenses().then((res) => {
        if (cancelled || !res.data?.licenses) return;
        const found = res.data.licenses.find((l) => l.catalogId === pack.id) ?? null;
        setActiveLicense(found);
      }).catch(() => {});
      if (pack.itemType === 'plugin' && myApps.length === 0) {
        void fetchApps();
      }
      return () => { cancelled = true; };
    });
  }, [pack, user, isDemo, myApps.length, fetchApps]);

  const handlePurchaseLicense = useCallback(async () => {
    if (!user) { goSignIn(); return; }
    if (!slug || !pack || purchasing) return;
    setPurchasing(true);
    try {
      const res = await api.purchaseMarketplaceItem(slug, { provider: 'sandbox_checkout' });
      if (res.error || !res.data?.license) {
        toast.error('Checkout failed', res.error || 'Could not complete license purchase.');
        return;
      }
      setActiveLicense(res.data.license);
      toast.success('License activated!', `Key: ${res.data.license.licenseKey}`);
    } catch (err) {
      toast.error('Checkout failed', err instanceof Error ? err.message : 'Unknown error');
    } finally {
      setPurchasing(false);
    }
  }, [user, goSignIn, slug, pack, purchasing]);

  const handleInstallSoftnOrPlugin = useCallback(async (overrideMode?: 'bundle' | 'softn_only' | 'link_forms') => {
    if (!user) { goSignIn(); return; }
    if (!slug || !pack || installing) return;
    const effectiveMode = overrideMode ?? (pack.bundledSoftnPack ? bundleMode : undefined);
    if (effectiveMode === 'link_forms' && !linkTargetSoftnAppId) {
      toast.info('Choose a SoftN app first', 'Pick one of your installed SoftN apps to link these schema-matched forms to.');
      return;
    }
    if (pack.bundledSoftnPack && (!options || options.revision !== pack.installation?.revision ||
        !effectiveMode || !pack.installation.modes.includes(effectiveMode))) return;
    const epoch = requestEpoch.current;
    setInstalling(true);
    measurePilot('install_started', slug);
    try {
      const res = await api.installMarketplaceItem(slug, {
        mode: effectiveMode,
        revision: pack.installation?.revision,
        copyId: effectiveMode !== 'link_forms' ? copyId || undefined : undefined,
        targetAppId: effectiveMode === 'link_forms' ? linkTargetSoftnAppId : undefined,
        attachToAppId: pack.itemType === 'plugin' && attachAppId ? attachAppId : undefined,
        shareDatabase: false,
      });
      if (epoch !== requestEpoch.current) return;
      if (res.error || !res.data?.success) {
        if (pack.bundledSoftnPack) setInstallRefresh(n => n + 1);
        toast.error('Install failed', res.error || 'Could not install package.');
        return;
      }
      setInstalled(true);
      measurePilot('install_completed', slug);
      setInstanceId(res.data.softnApp?.id ?? res.data.managementApp?.id ?? res.data.app?.id ?? '');
      setCopyId(''); setLinkTargetSoftnAppId(''); setInstallRefresh(n => n + 1);
      if (res.data.license) setActiveLicense(res.data.license);
      if (pack.bundledSoftnPack) {
        if (res.data.softnApp?.id) setInstalledAppId(res.data.softnApp.id);
        if (res.data.managementApp?.id) setInstalledMgmtAppId(res.data.managementApp.id);
        else if (!res.data.softnApp && res.data.app?.id) setInstalledMgmtAppId(res.data.app.id);
        const formCount = res.data.forms?.length ?? 0;
        const appCount = res.data.apps?.length ?? 0;
        toast.success(
          effectiveMode === 'link_forms'
            ? 'Forms linked to your SoftN app!'
            : effectiveMode === 'softn_only'
              ? 'SoftN App installed!'
              : 'Free Pack installed (SoftN App + Linked Forms)!',
          effectiveMode === 'link_forms'
            ? `Created ${formCount} live SQLite-backed form(s) connected directly to your SoftN app.`
            : `Installed ${appCount} app(s)${formCount > 0 ? ` and ${formCount} schema-matched SQLite form(s)` : ''}.`
        );
        await Promise.all([fetchApps(), refreshForms()]);
      } else if (res.data.kind === 'softn_app' && res.data.app) {
        setInstalledAppId(res.data.app.id);
        toast.success(
          'SoftN App installed!',
          res.data.sourceProtected
            ? 'Installed privately into your workspace (source protected).'
            : 'Installed into your workspace.'
        );
        await fetchApps();
      } else if (res.data.kind === 'plugin') {
        setInstalledPluginSuccess(true);
        toast.success(
          'Modular Plugin installed!',
          res.data.attachment
            ? 'Installed and attached to your selected app.'
            : 'Installed into My Plugins. Attach it to any app from Settings → Modular Plugins.'
        );
      }
    } catch (err) {
      toast.error('Install failed', err instanceof Error ? err.message : 'Unknown error');
    } finally {
      setInstalling(false);
    }
  }, [user, goSignIn, slug, pack, installing, bundleMode, linkTargetSoftnAppId, attachAppId, fetchApps, refreshForms, options, copyId]);

  // Import an already-downloaded pack (shared by the direct + consent-confirmed paths).
  // SAFE-001: `approvedConnectorGrants` is ALWAYS explicit — the reviewed set from the consent
  // panel, or [] when the server review showed nothing to approve. The server fails closed without it.
  const doImport = useCallback(async (dl: PackData, catalogId: string | null, versionId: string | null, approvedConnectorGrants: string[], planId?: string, planDigest?: string) => {
    setInstalling(true);
    try {
      // MKT-601: an Application Package v2 aggregate installs through the install-plan lane,
      // exactly as it does in the Packs modal. This page used to call importPack for
      // everything, which a v2 aggregate refuses outright — the two surfaces had drifted, and
      // whichever one you happened to use decided whether a package could be installed.
      const epoch = requestEpoch.current;
      if (slug) measurePilot('install_started', slug);
      const importResult = planId && planDigest
        ? await api.confirmPackageInstallPlan(planId, { planDigest, approvedConnectorGrants })
        : await api.importPack(dl, { catalogId, versionId, approvedConnectorGrants });
      if (epoch !== requestEpoch.current) return;
      if (importResult.data) {
        if (slug) measurePilot('install_completed', slug);
        setInstalled(true);
        setConsent(null);
        const withheld = importResult.data.withheldGrants ?? [];
        const withheldNote = withheld.length > 0 ? ` ${withheld.length} connector grant(s) were not approved.` : '';
        if (planId) {
          toast.success('Extension installed', `Its nodes are available in the flow editor.${withheldNote}`);
          // The flow editor loads the store once a session, so a new node would stay out of
          // the palette until a reload.
          void useInstalledNodeStore.getState().refresh();
        } else {
          toast.success('Pack installed', `Imported ${importResult.data.forms.length} form(s) and ${importResult.data.apps.length} app(s).${withheldNote}`);
        }
        await Promise.all([refreshForms(), fetchApps()]);
      } else {
        toast.error('Install failed', importResult.error || 'Unknown error');
        // A plan is single-use, so Install on this panel could only fail from here on.
        if (planId) setConsent(null);
      }
    } catch (err) {
      toast.error('Install failed', err instanceof Error ? err.message : 'Unknown error');
      if (planId) setConsent(null);
    } finally {
      setInstalling(false);
    }
  }, [refreshForms, fetchApps, slug]);

  const handleInstall = useCallback(async (versionId?: string) => {
    if (!user) { goSignIn(); return; }
    if (!slug || installing) return;
    setInstalling(true);
    try {
      const dlResult = await api.downloadPack(slug, versionId);
      if (!dlResult.data?.pack) {
        toast.error('Failed to download pack');
        setInstalling(false);
        return;
      }
      const dl = dlResult.data.pack;

      // MKT-601: a v2 aggregate's review IS a proposed install plan (the server stores the
      // exact reviewed bytes and the confirm is digest-bound), so the review and the install
      // cannot diverge. Same lane the Packs modal uses.
      if ((dl as unknown as { formatVersion?: number }).formatVersion === 2) {
        const proposal = await api.proposePackageInstallPlan({ package: dl as unknown as Record<string, unknown> });
        if (!proposal.data) {
          toast.error(
            'Install blocked',
            typeof proposal.error === 'string' && proposal.error ? proposal.error : 'The install review failed — try again.'
          );
          setInstalling(false);
          return;
        }
        setApprovedGrants(new Set(reviewableConnectorGrants(proposal.data.capabilities)));
        setConsent({
          dl,
          catalogId: dlResult.data.catalogId,
          versionId: dlResult.data.versionId,
          review: { trust: proposal.data.trust, capabilities: proposal.data.capabilities } as PackDescribeResult,
          planId: proposal.data.planId,
          planDigest: proposal.data.planDigest,
        });
        setInstalling(false);
        return;
      }

      // Capability review before installing: ask the server what this pack can do + its trust level.
      // SAFE-001: the review is MANDATORY — a failed describe blocks the install (previously it fell
      // through and installed with every requested grant active).
      const reviewResult = await api.describePack({ pack: dl });
      const review = reviewResult.data ?? null;
      if (!review) {
        toast.error(
          'Install blocked',
          `The capability review failed${typeof reviewResult.error === 'string' && reviewResult.error ? ` (${reviewResult.error})` : ''} — try again.`
        );
        setInstalling(false);
        return;
      }
      const caps = review.capabilities;
      const needsReview = packHasCodeScreen(dl) || packHasLogicScript(dl)
        || caps.connectors.length > 0 || caps.permissions.length > 0 || caps.hasCustomLogic;
      if (needsReview) {
        // Default: every REVIEWABLE connector grant pre-approved (the user
        // unticks to reduce) — the same set import can actually strip.
        setApprovedGrants(new Set(reviewableConnectorGrants(caps)));
        setConsent({ dl, catalogId: dlResult.data.catalogId, versionId: dlResult.data.versionId, review });
        setInstalling(false);
        return;
      }
      // Nothing reviewable → an explicit empty approval (the server still requires the array).
      await doImport(dl, dlResult.data.catalogId, dlResult.data.versionId, []);
    } catch (err) {
      toast.error('Install failed', err instanceof Error ? err.message : 'Unknown error');
      setInstalling(false);
    }
  }, [slug, installing, user, goSignIn, doImport]);

  const handleSubmitRating = useCallback(async () => {
    if (!user) { goSignIn(); return; }
    if (!slug || !ratingInput || submittingRating) return;
    setSubmittingRating(true);
    try {
      const result = await api.ratePack(slug, ratingInput, reviewInput || undefined);
      if (result.error || !result.data?.success) {
        // api.request resolves (not throws) on non-2xx, so handle result.error here
        // or the user gets zero feedback that the rating failed to persist.
        toast.error('Failed to submit rating', typeof result.error === 'string' ? result.error : undefined);
        return;
      }
      toast.success('Rating submitted');
      setUserRating({ rating: ratingInput, review: reviewInput || null });
      await Promise.all([loadPackDetail(), loadRatings()]);
    } catch {
      toast.error('Failed to submit rating');
    } finally {
      setSubmittingRating(false);
    }
  }, [slug, ratingInput, reviewInput, submittingRating, loadPackDetail, loadRatings, user, goSignIn]);

  const handleRemoveRating = useCallback(async () => {
    if (!slug || submittingRating || !userRating) return;
    setSubmittingRating(true);
    try {
      const result = await api.deletePackRating(slug);
      if (result.error) {
        toast.error('Failed to remove rating', typeof result.error === 'string' ? result.error : undefined);
        return;
      }
      toast.success('Rating removed');
      setUserRating(null);
      setRatingInput(0);
      setReviewInput('');
      await Promise.all([loadPackDetail(), loadRatings()]);
    } catch {
      toast.error('Failed to remove rating');
    } finally {
      setSubmittingRating(false);
    }
  }, [slug, submittingRating, userRating, loadPackDetail, loadRatings]);

  const renderStars = (rating: number, size = 'h-4 w-4') => (
    <div className="flex items-center gap-0.5">
      {[1, 2, 3, 4, 5].map((s) => (
        <Star
          key={s}
          className={`${size} ${s <= rating ? 'fill-amber-400 text-amber-400' : 'text-gray-300 dark:text-slate-600'}`}
        />
      ))}
    </div>
  );

  // Signed in (the demo account too) the page stands inside the workspace shell and follows the
  // workspace's rules (docs/WORKSPACE_PAGES.md); nobody signed in sees the public marketplace
  // page. The two differ in layout alone: every control below is the same one in both.
  const workspace = !!user;
  // The workspace Header's way back to the catalogue (the public page has its own breadcrumb).
  const backToTemplates = { onClick: () => navigate(galleryUrl), label: backToIndustry ? 'Back to industry' : 'Back to templates' };

  if (loading) {
    return (
      <MarketplaceLayout back={backToTemplates}><div className="flex min-h-[50vh] items-center justify-center">
        <Loader2 className="h-8 w-8 animate-spin text-gray-400" role="status" aria-label="Loading template" />
      </div></MarketplaceLayout>
    );
  }

  if (!pack) {
    return (
      <MarketplaceLayout back={backToTemplates}><div className="flex min-h-[50vh] items-center justify-center px-4">
        {loadError ? (
          <div className="w-full max-w-md">
            <LoadFailure
              title="We couldn't load this template"
              message={loadError}
              onRetry={() => { setLoadError(null); void loadPackDetail(); }}
            />
            <div className="mt-4 text-center">
              <Button variant="outline" onClick={() => navigate(galleryUrl)}>Back to templates</Button>
            </div>
          </div>
        ) : (
          <div className="text-center">
            <Package className="mx-auto mb-3 h-12 w-12 text-gray-400 opacity-50" />
            <h1 className="text-xl font-semibold text-gray-900 dark:text-slate-100">Template not found</h1>
            <Button variant="outline" className="mt-4" onClick={() => navigate(galleryUrl)}>
              Back to templates
            </Button>
          </div>
        )}
      </div></MarketplaceLayout>
    );
  }

  const publishedDate = parseServerDate(pack.createdAt);
  const hasPublishedDate = Number.isFinite(publishedDate.getTime());
  const formTitles = pack.formTitles ?? [];
  const appNames = pack.appNames ?? [];
  const shots = pack.screenshots?.length ? pack.screenshots : (pack.screenshot ? [{ label: pack.name, url: pack.screenshot }] : []);
  // Server-computed trust level (spec §30.1) — never derived on the client.
  const trust = pack.trustLevel || (pack.official ? 'official' : 'community');
  // The public page sets its small print in the marketing mono face; the workspace keeps its own.
  const mono = workspace ? 'tabular-nums' : 'font-mono';
  // A finger's height for the workspace's buttons on a phone.
  const touch = 'max-sm:min-h-11';

  // ── The page's controls, the same in both layouts ──────────────────────────────────────────

  const isSoftnMarketplaceItem = pack.itemType === 'softn_app' || pack.itemType === 'plugin';
  const extension = pack.formatVersion === 2 || (pack.nodeCount ?? 0) > 0;
  const contains = [
    pack.formCount > 0 && plural(pack.formCount, 'form'),
    pack.appCount > 0 && plural(pack.appCount, 'app'),
    (pack.nodeCount ?? 0) > 0 && plural(pack.nodeCount!, 'flow node'),
  ].filter(Boolean).join(' · ');
  const isPrivateSource = pack.sourceVisibility === 'private';
  const isPaid = (pack.priceCents ?? 0) > 0 && pack.billingModel !== 'free';
  const isPublisher = !!user && pack.publisherId === user.id;
  const needsPurchase = isSoftnMarketplaceItem && isPaid && !isPublisher && !activeLicense;
  const priceText = formatPriceLabel(pack.priceCents, pack.billingModel, pack.currency);
  const compatiblePlugins = pack.compatiblePlugins ?? [];
  const reception = pack.bundledSoftnPack ? profileForPack(pack.name, pack.slug) : null;
  const receptionPanel = reception?.mapped && pack.receptionistMode === reception.profile.mode && <aside className="mt-3 rounded-xl bg-slate-50 p-4 text-sm leading-6 text-slate-700 dark:bg-slate-800 dark:text-slate-200">
    <h3 className="font-semibold">Optional Aokie receptionist · {requestTypes[reception.profile.mode]}</h3>
    <p className="my-1">{reception.profile.intake}</p>
    {reception.reviewOnly && <p>Phone messages create a follow-up task in Aokie. A staff member checks the original records and decides what to do.</p>}
    {reception.profile.mode === 'booking' && !reception.walkSchedule && <p>Collect preferred times for staff review. Automatic reservations require separate setup and a supported schedule.</p>}
    {reception.walkSchedule && <p>Review requests and confirm a walk against your schedule in FormLogic.</p>}
    {reception.foodOrders && <p>Give Aokie your menu, check pickup requests against current prices and send approved orders to the kitchen.</p>}
    <p>After installation, open the main app’s Overview and choose <strong>Set up Aokie</strong>. Phone answering requires OAIY and a paired phone.</p>
    <Link className="inline-flex min-h-10 items-center gap-1 font-medium text-primary-700 hover:underline dark:text-primary-300" to="/aokie">
      Setup guide <ArrowRight className="size-4" aria-hidden="true" />
    </Link>
  </aside>;

  // Only offer the legacy shared-demo link to signed-out / demo visitors — starting that swaps the
  // auth cookie. SoftN Marketplace listings use the inline <MarketplaceDemoFrame> instead (works for everyone!).
  const demoButtons = !pack.demoEnabled && (!user || isDemo) && demoApps.map((d) => (
    <Button key={d.slug} variant="outline" className={touch} onClick={() => launchDemo(d.slug)} isLoading={launchingDemo}>
      {!launchingDemo && <ExternalLink className="mr-1.5 h-4 w-4" />}
      {demoApps.length > 1 ? `View ${d.name} demo` : 'View demo'}
    </Button>
  ));
  const verified = pack.installation;
  const sourceCopy = pack.bundledSoftnPack
    ? 'The .softn file contains this app’s editable project. It opens independently in SoftN. Companion reports are installed separately in FormLogic.'
    : 'Download the complete installation ZIP with its editable projects. Existing customer records are excluded.';
  const sourcesButton = pack.folderSource && !isPrivateSource && (
    pack.bundledSoftnPack ? verified && (
      <a
        href={`${API_BASE_URL}/packs/catalog/${encodeURIComponent(pack.slug)}/download?format=softn`}
        className={cn(
          'inline-flex h-10 items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3.5 text-sm font-medium text-slate-700 hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200 dark:hover:bg-slate-800',
          touch
        )}
      >
        <Download className="h-4 w-4" />
        Download .softn
      </a>
    ) : (
      <Button variant="outline" className={touch} isLoading={downloadingSources} onClick={async () => {
        if (downloadingSources) return;
        setDownloadingSources(true);
        try { await downloadPackProjects(pack.slug); }
        catch (error) { toast.error('Download failed', error instanceof Error ? error.message : 'Please try again.'); }
        finally { setDownloadingSources(false); }
      }}>Download app sources</Button>
    )
  );
  // The demo account has everything pre-installed — offer only the live view, not install.
  const instances = options?.instances ?? [];
  const selected = instances.find(item => item.id === instanceId) ?? instances[0];
  const hasOpenApp = !!(installedAppId || installedMgmtAppId || selected);
  const canAttach = options?.targets.some(t => t.id === linkTargetSoftnAppId && !t.reason);
  const rawInstallButton = !isDemo && (isSoftnMarketplaceItem ? (
    pack.bundledSoftnPack && (!verified || isPrivateSource) ? (
      <p role="status">Installation unavailable. This project has no verified public installation options.</p>
    ) : pack.bundledSoftnPack && optionsError ? (
      <Button variant="outline" onClick={() => void loadPackDetail()}>Retry checking installations</Button>
    ) : selected && !copyId ? (
      <div className="grid w-full min-w-0 gap-2">
        <label className="grid min-w-0 gap-1 text-sm font-medium">Installed app
          <select value={selected.id} onChange={e => setInstanceId(e.target.value)}
            className="h-11 w-full min-w-0 rounded-lg border border-slate-300 bg-white px-2 dark:border-slate-700 dark:bg-slate-900">
            {instances.map(item => <option key={item.id} value={item.id}>
              {item.name}{item.version && ` · v${item.version}`} · {item.id.slice(0, 8)}
            </option>)}
          </select>
        </label>
        <div className="flex flex-wrap gap-2">
          <Button variant="primary" className={touch}
            onClick={() => navigate(`/apps/${selected.id}/${selected.kind === 'softn' ? 'web' : 'studio'}`)}>
            {selected.kind === 'softn' ? 'Open SoftN App' : 'Open Forms & Charts'}
          </Button>
          {pack.bundledSoftnPack && <Button variant="outline" className={touch} onClick={() => {
            setCopyId(newCopyId());
            setInstalledAppId(null); setInstalledMgmtAppId(null);
          }}>Another copy or reports</Button>}
        </div>
      </div>
    ) : (installedAppId || installedMgmtAppId) && !copyId ? (
      <div className="flex flex-wrap items-center gap-2">
        {installedAppId && (
          <Button variant="primary" className={touch} onClick={() => navigate(`/apps/${installedAppId}/web`)} rightIcon={<ArrowRight className="h-4 w-4" />}>
            Open SoftN App
          </Button>
        )}
        {installedMgmtAppId && (
          <Button variant="outline" className={touch} onClick={() => navigate(`/apps/${installedMgmtAppId}/studio`)} rightIcon={<ArrowRight className="h-4 w-4" />}>
            Open Forms &amp; Charts
          </Button>
        )}
      </div>
    ) : installedPluginSuccess ? (
      <Button variant="primary" className={touch} onClick={() => navigate('/packs?tab=plugins')} rightIcon={<ArrowRight className="h-4 w-4" />}>
        Manage Installed Plugin
      </Button>
    ) : needsPurchase ? (
      <Button variant="primary" className={touch} onClick={() => void handlePurchaseLicense()} isLoading={purchasing}>
        {!purchasing && <CreditCard className="mr-1.5 h-4 w-4" />}
        {user ? `Buy License — ${priceText}` : `Sign in to buy (${priceText})`}
      </Button>
    ) : (
      <Button variant="primary" className={touch} disabled={!!user && !!pack.bundledSoftnPack && (!options || !verified?.modes.includes(bundleMode) || (bundleMode === 'link_forms' && !canAttach))}
        onClick={() => void handleInstallSoftnOrPlugin()} isLoading={installing}>
        {!installing && (pack.itemType === 'plugin' ? <Puzzle className="mr-1.5 h-4 w-4" /> : <Box className="mr-1.5 h-4 w-4" />)}
        {installing
          ? 'Installing…'
          : !user
            ? 'Sign in to install'
            : pack.bundledSoftnPack
              ? (bundleMode === 'softn_only'
                ? 'Install SoftN App Only'
                : bundleMode === 'link_forms'
                  ? 'Link Forms to SoftN App'
                  : 'Install Free Pack (SoftN + Forms)')
              : pack.itemType === 'plugin'
                ? 'Install Plugin'
                : 'Install SoftN App'}
      </Button>
    )
  ) : installed ? (
    <Button variant="outline" className={touch} disabled>
      <CheckCircle className="mr-1.5 h-4 w-4 text-green-500" />
      Installed
    </Button>
  ) : consent ? (
    <Button variant="outline" className={touch} onClick={showReview} aria-controls="pack-install-review">
      Review installation
    </Button>
  ) : (
    <Button variant="primary" className={touch} onClick={event => {
      reviewTrigger.current = event.currentTarget;
      void handleInstall();
    }} isLoading={installing}>
      {!installing && <Package className="mr-1.5 h-4 w-4" />}
      {installing ? 'Installing…' : (user ? 'Install pack' : 'Sign in to install')}
    </Button>
  ));

  const installButton = rawInstallButton && <div id="install-app" tabIndex={-1} className="min-w-0 max-w-full">{rawInstallButton}</div>;
  const ownedSoftnApps = options?.targets ?? [];
  const runtime = verified?.runtime.toUpperCase();
  const bundledInstallOptions = !isDemo && !!user && pack.bundledSoftnPack && verified && !isPrivateSource && (!hasOpenApp || !!copyId) && (
    <div className="@container/bundle my-3 space-y-2.5 rounded-xl border border-primary-200/80 bg-primary-50/50 p-3.5 dark:border-primary-500/30 dark:bg-primary-500/10">
      <p className="text-xs font-semibold text-primary-950 dark:text-primary-100">
        {copyId ? 'Create another independent copy or link reports' : 'Choose how to install this pack'}
        {copyId && selected && <button type="button" className="ml-2 underline" disabled={installing} onClick={() => {
          setCopyId(''); setLinkTargetSoftnAppId(''); setBundleMode(verified.modes[0]);
        }}>Cancel</button>}
      </p>
      <div className="grid gap-2 @xl/bundle:grid-cols-3" role="group" aria-label="Installation options">
        {([
          ['bundle', 'SoftN App + Forms', `One ${runtime} app and a reports app with ${plural(pack.formCount, 'form')} sharing its new SQLite database.`],
          ['softn_only', 'SoftN App Only', `One independent ${runtime} app. No linked reports or forms.`],
          ['link_forms', 'Link Forms Only', `Add a reports app with ${plural(pack.formCount, 'form')} using the selected app’s existing records.`],
        ] as const).filter(([mode]) => verified.modes.includes(mode)).map(([modeKey, label, hint]) => (
          <button
            key={modeKey}
            type="button"
            aria-pressed={bundleMode === modeKey}
            disabled={installing || purchasing}
            onClick={() => setBundleMode(modeKey)}
            className={cn(
              'cursor-pointer rounded-xl border px-3 py-2 text-left transition',
              bundleMode === modeKey
                ? 'border-primary-500 bg-white text-primary-950 shadow-sm dark:bg-slate-900 dark:text-white'
                : 'border-slate-200/80 bg-white/60 text-slate-700 hover:border-primary-300 dark:border-slate-700 dark:bg-slate-900/50 dark:text-slate-300'
            )}
          >
            <span className="flex items-center justify-between gap-1 text-sm font-semibold">
              {label}
              {bundleMode === modeKey && <CheckCircle className="size-4 shrink-0 text-primary-700 dark:text-primary-300" aria-hidden="true" />}
            </span>
            <span className="mt-0.5 block text-xs leading-5 text-slate-600 dark:text-slate-400">{hint}</span>
          </button>
        ))}
      </div>
      {bundleMode === 'link_forms' && (
        <div>
          <label className="block text-xs font-medium text-slate-700 dark:text-slate-300">
            Target SoftN app in your workspace
            <select
              value={linkTargetSoftnAppId}
              onChange={(e) => setLinkTargetSoftnAppId(e.target.value)}
              disabled={ownedSoftnApps.length === 0 || installing}
              className="mt-1 h-11 w-full rounded-lg border border-slate-300 bg-white px-2.5 text-sm text-slate-900 disabled:opacity-60 dark:border-slate-700 dark:bg-slate-900 dark:text-white"
            >
              <option value="">
                {ownedSoftnApps.length === 0
                  ? 'No SoftN apps yet'
                  : 'Choose one of your installed SoftN apps…'}
              </option>
              {ownedSoftnApps.map((a) => (
                <option key={a.id} value={a.id} disabled={!!a.reason}>{a.name} · {a.id.slice(0, 8)}{a.reason && ' — unavailable'}</option>
              ))}
            </select>
          </label>
          {ownedSoftnApps.some(a => a.reason) && (
            <details className="mt-2 text-xs leading-5">
              <summary>Why some apps are unavailable</summary>
              <ul>{ownedSoftnApps.filter(a => a.reason).map(a =>
                <li key={a.id}>{a.name} · {a.id.slice(0, 8)} — {a.reason}</li>)}</ul>
            </details>
          )}
          {ownedSoftnApps.length === 0 && (
            <p className="mt-1 text-xs leading-5 text-slate-600 dark:text-slate-400">
              Install a SoftN app first, or choose “SoftN App + Forms” to install both together.
            </p>
          )}
        </div>
      )}
    </div>
  );

  const companionBanner = (pack.companionSoftnSlug || pack.companionPackSlug) && (
    <div className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-indigo-200/80 bg-indigo-50/60 px-4 py-3 text-sm dark:border-indigo-500/30 dark:bg-indigo-500/10">
      <div className="flex items-center gap-2.5 text-indigo-950 dark:text-indigo-100">
        <Database className="h-4 w-4 shrink-0 text-indigo-600 dark:text-indigo-400" />
        <span>
          {pack.companionSoftnSlug
            ? 'Also available as a Free Full-Stack SoftN App + Schema-Matched Forms Pack with a live interactive SQLite sandbox.'
            : 'Also available as a standalone FormLogic Forms-only pack.'}
        </span>
      </div>
      <Link
        to={{ pathname: `/packs/${pack.companionSoftnSlug || pack.companionPackSlug}`, search }}
        className="inline-flex shrink-0 items-center gap-1 rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700"
      >
        {pack.companionSoftnSlug ? 'Open SoftN + Forms Pack' : 'View Forms-only Pack'}
        <ArrowRight className="h-3.5 w-3.5" />
      </Link>
    </div>
  );

  const pluginQuickAttach = !isDemo && user && pack.itemType === 'plugin' && !needsPurchase && !installedPluginSuccess && myApps.filter(a => a.status !== 'archived').length > 0 && (
    <div className="my-3 rounded-xl border border-indigo-200/80 bg-indigo-50/50 p-3 dark:border-indigo-500/30 dark:bg-indigo-500/10">
      <label className="block text-xs font-semibold text-indigo-900 dark:text-indigo-200">
        Attach to an app during installation (optional)
        <select
          value={attachAppId}
          disabled={installing}
          onChange={(e) => setAttachAppId(e.target.value)}
          className="mt-1.5 h-11 w-full rounded-lg border border-indigo-200 bg-white px-2.5 text-sm font-normal text-slate-900 dark:border-indigo-500/40 dark:bg-slate-900 dark:text-white"
        >
          <option value="">Install to My Plugins only</option>
          {myApps.filter(a => a.status !== 'archived').map((a) => (
            <option key={a.id} value={a.id}>{a.name}</option>
          ))}
        </select>
      </label>
    </div>
  );

  const marketplaceStatusBadges = isSoftnMarketplaceItem && (
    <div className="mb-3 flex flex-wrap items-center gap-2">
      <span className={cn(
        'inline-flex items-center gap-1 rounded-full px-2.5 py-1 text-xs font-bold',
        isPaid ? 'bg-slate-900 text-white dark:bg-white dark:text-slate-900' : 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/20 dark:text-emerald-300'
      )}>
        {priceText}
      </span>
      <span className={cn(
        'inline-flex items-center gap-1 rounded-full px-2.5 py-1 text-xs font-semibold',
        pack.itemType === 'plugin'
          ? 'bg-indigo-50 text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-300'
          : 'bg-primary-50 text-primary-700 dark:bg-primary-500/15 dark:text-primary-300'
      )}>
        {pack.itemType === 'plugin' ? <Puzzle className="h-3.5 w-3.5" /> : <Box className="h-3.5 w-3.5" />}
        {pack.itemType === 'plugin' ? 'Modular SoftN Plugin' : 'SoftN Application'}
      </span>
      {isPrivateSource && (
        <span className="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-medium text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300">
          <ShieldCheck className="h-3.5 w-3.5" />
          Source Protected
        </span>
      )}
      {pack.pluginMeta?.hasBackend && (
        <span className="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-700 dark:bg-slate-800 dark:text-slate-300">
          <Database className="h-3.5 w-3.5 text-indigo-500" />
          {pack.pluginMeta.backendRuntime || 'SoftN'} backend
        </span>
      )}
      {activeLicense && (
      <span className="inline-flex min-w-0 items-center gap-1 rounded-full bg-amber-50 px-2.5 py-1 font-mono text-xs font-medium text-amber-800 wrap-anywhere dark:bg-amber-500/15 dark:text-amber-300">
          <KeyRound className="h-3.5 w-3.5" />
          Licensed ({activeLicense.licenseKey})
        </span>
      )}
    </div>
  );

  const taskDetails = <>
    {pack.industry && <div className="flex flex-wrap items-center gap-x-5">
      <SuiteLink industry={pack.industry.slug} />
      <Link to={'/industries/' + pack.industry.slug + filters} className="inline-flex min-h-10 items-center gap-1 font-medium text-sm text-primary-700 hover:underline dark:text-primary-300">{pack.industry.name} apps <ArrowRight className="size-4" aria-hidden="true" /></Link>
    </div>}
    {pack.task ? <div className="space-y-3 text-sm leading-relaxed text-slate-700 dark:text-slate-300">
      <p className="text-base font-medium">{pack.task.summary}</p>
      <ul className="ml-5 list-disc">{pack.task.outputs.map(item => <li key={item}>{item}</li>)}</ul>
      <p>{pack.task.setup} {pack.task.roles}</p>
      <p>Apps start independently. {pack.receptionistMode && 'Aokie can take optional phone requests for review. It cannot approve a void or release equipment.'}</p>
      {pack.description && <details><summary className="cursor-pointer font-medium">Full application details</summary><p className="mt-2 whitespace-pre-line wrap-anywhere">{pack.description}</p></details>}
      {!pack.screenshot && !pack.screenshots?.length && <p>Screenshot unavailable. Try the private sandbox.</p>}
    </div> : pack.description && <p className="mt-3 max-w-[75ch] whitespace-pre-line wrap-anywhere leading-relaxed text-slate-700 dark:text-slate-300">{pack.description}</p>}
  </>;

  const liveSandboxPanel = pack.demoEnabled && (
    <MarketplaceDemoFrame
      slug={pack.slug}
      name={pack.name}
      sourceProtected={isPrivateSource}
      hasBackend={!!pack.pluginMeta?.hasBackend}
      backendRuntime={pack.pluginMeta?.backendRuntime}
      renderMode={pack.pluginMeta?.renderMode}
    />
  );

  const compatiblePluginsPanel = compatiblePlugins.length > 0 && (
    <div className="rounded-2xl border border-slate-200 bg-white p-4 dark:border-slate-700 dark:bg-slate-900 sm:p-5">
      <div className="mb-3 flex items-center justify-between gap-2">
        <h2 className="flex items-center gap-2 text-sm font-semibold text-slate-900 dark:text-white">
          <Puzzle className="h-4 w-4 text-indigo-600 dark:text-indigo-400" />
          Compatible Modular Plugins ({compatiblePlugins.length})
        </h2>
        <Link to="/packs?type=plugin" className="text-xs font-medium text-primary-600 hover:underline dark:text-primary-400">
          Browse all plugins
        </Link>
      </div>
      <div className="grid gap-3 sm:grid-cols-2">
        {compatiblePlugins.map((plg) => (
          <Link
            key={plg.id}
            to={`/packs/${plg.slug}`}
            className="flex items-start justify-between gap-3 rounded-xl border border-slate-200 p-3 transition hover:border-indigo-400 dark:border-slate-700 dark:hover:border-indigo-400"
          >
            <div className="min-w-0">
              <p className="truncate text-sm font-semibold text-slate-900 dark:text-white">{plg.name}</p>
              {plg.description && <p className="mt-0.5 line-clamp-2 text-xs text-slate-500 dark:text-slate-400">{plg.description}</p>}
            </div>
            <span className="shrink-0 rounded-full bg-slate-100 px-2 py-0.5 text-xs font-semibold text-slate-700 dark:bg-slate-800 dark:text-slate-300">
              {formatPriceLabel(plg.priceCents, plg.billingModel, plg.currency)}
            </span>
          </Link>
        ))}
      </div>
    </div>
  );

  // Pre-install capability review + server-computed trust (spec §30.1)
  const consentPanel = consent && (
    <section id="pack-install-review" aria-labelledby="pack-install-heading" tabIndex={-1} ref={reviewPanel}
      className={cn(PANEL_ANCHOR, 'min-w-0 space-y-3 rounded-2xl border border-amber-200 bg-amber-50/60 p-4 focus:outline-2 focus:outline-offset-2 focus:outline-primary-500 sm:p-5 dark:border-amber-500/30 dark:bg-amber-500/5')}>
      <h2 id="pack-install-heading" className="wrap-anywhere text-base font-semibold text-slate-950 dark:text-white">Review installation · {pack.name}</h2>
      <div className="flex items-start gap-2 text-sm text-amber-800 dark:text-amber-200">
        <ShieldAlert className="mt-0.5 h-4 w-4 flex-shrink-0" aria-hidden="true" />
        <span>Review what this package can do before installing.{(packHasCodeScreen(consent.dl) || packHasLogicScript(consent.dl)) && ' It includes code (custom screens and/or backend scripts) that runs with access to data you are permitted to see.'}</span>
      </div>
      {consent.review && (() => {
        const connectorGrants = reviewableConnectorGrants(consent.review.capabilities);
        return (
          <CapabilityReview
            caps={consent.review.capabilities}
            trust={consent.review.trust}
            vendorSigning={consent.review.vendorSigning}
            selectedGrants={connectorGrants.length > 0 ? approvedGrants : undefined}
            onToggleGrant={connectorGrants.length > 0 ? (grant, next) => {
              setApprovedGrants((prev) => {
                const nextSet = new Set(prev);
                if (next) nextSet.add(grant); else nextSet.delete(grant);
                return nextSet;
              });
            } : undefined}
          />
        );
      })()}
      <div className="flex flex-wrap items-center gap-2">
        <Button
          variant="primary"
          size="sm"
          onClick={() => {
            // SAFE-001: always an explicit array — the ticked set when grants were reviewable,
            // [] otherwise. The server rejects an install without it.
            const connectorGrants = consent.review
              ? reviewableConnectorGrants(consent.review.capabilities)
              : [];
            doImport(
              consent.dl,
              consent.catalogId,
              consent.versionId,
              connectorGrants.length > 0 ? [...approvedGrants] : [],
              consent.planId,
              consent.planDigest,
            );
          }}
          isLoading={installing}
        >
          {!installing && <Package className="mr-1.5 h-4 w-4" />}
          {installing ? 'Installing…' : 'Install'}
        </Button>
        <Button variant="outline" size="sm" onClick={() => {
          if (consent.planId) void api.cancelPackageInstallPlan(consent.planId).catch(() => undefined);
          setConsent(null);
        }} disabled={installing}>Cancel</Button>
      </div>
    </section>
  );

  // What's inside — the actual forms and apps this pack installs
  const insideHeading = workspace
    ? 'mb-2 text-[11px] font-semibold uppercase tracking-wider text-gray-600 dark:text-slate-400'
    : 'font-mono mb-2.5 text-[11px] uppercase tracking-[0.2em] text-gray-600 dark:text-slate-400';
  const insideLists = (
    <>
      {appNames.length > 0 && (
        <div>
          <p className={insideHeading}>
            {plural(appNames.length, 'app')}
          </p>
          <ul className="space-y-2">
            {appNames.map((name, i) => (
              <li key={`${name}-${i}`} className="flex items-start gap-2.5 text-sm text-gray-700 dark:text-slate-300">
                <LayoutGrid className="mt-0.5 h-4 w-4 shrink-0 text-primary-600 dark:text-primary-400" aria-hidden="true" />
                <span className="min-w-0 break-words">{name}</span>
              </li>
            ))}
          </ul>
        </div>
      )}
      {formTitles.length > 0 && (
        <div>
          <p className={insideHeading}>
            {plural(formTitles.length, 'form')}
          </p>
          <ul className="space-y-2">
            {formTitles.map((title, i) => (
              <li key={`${title}-${i}`} className="flex items-start gap-2.5 text-sm text-gray-700 dark:text-slate-300">
                <FileText className="mt-0.5 h-4 w-4 shrink-0 text-primary-600 dark:text-primary-400" aria-hidden="true" />
                <span className="min-w-0 break-words">{title}</span>
              </li>
            ))}
          </ul>
        </div>
      )}
    </>
  );

  // Version history
  const hasVersions = !!pack.versions && pack.versions.length > 0;
  const versionsToggle = hasVersions && (
    <button
      type="button"
      onClick={() => setVersionsExpanded((v) => !v)}
      aria-expanded={versionsExpanded}
      className={cn(
        'flex w-full cursor-pointer items-center gap-2 rounded text-left font-semibold text-gray-900 dark:text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500',
        workspace && 'text-sm',
      )}
    >
      {versionsExpanded ? <ChevronDown className="h-4 w-4" /> : <ChevronRight className="h-4 w-4" />}
      Version history ({pack.versions.length})
    </button>
  );
  const versionRows = hasVersions && versionsExpanded && (
    <div className={cn('space-y-3', !workspace && 'mt-3')}>
      {pack.versions.map((v, i) => (
        <div key={v.id} className="flex flex-wrap items-start gap-3 border-l-2 border-gray-200 dark:border-slate-700 pl-3 text-sm">
          <Badge variant={i === 0 ? 'success' : 'default'} size="sm">v{v.version}</Badge>
          <div className="min-w-0 flex-1 basis-36 wrap-anywhere">
            <span className={cn(mono, 'text-xs text-gray-500 dark:text-slate-400')}>
              {parseServerDate(v.created_at).toLocaleDateString()} &middot; {v.node_count
                ? plural(v.node_count, 'flow node')
                : `${plural(v.form_count, 'form')}, ${plural(v.app_count, 'app')}`}{i === 0 ? ' · latest' : ''}
            </span>
            {v.changelog && (
              <p className="mt-0.5 text-xs text-gray-600 dark:text-slate-400">{v.changelog}</p>
            )}
          </div>
          {!installed && !isDemo && !isSoftnMarketplaceItem && (
            <button
              type="button"
              onClick={event => {
                reviewTrigger.current = event.currentTarget;
                void handleInstall(v.id);
              }}
              disabled={installing || !!consent}
              className={cn(
                'flex-shrink-0 cursor-pointer rounded text-xs font-medium text-primary-600 dark:text-primary-400 hover:underline disabled:opacity-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500',
                workspace && 'max-sm:-my-3 max-sm:min-h-11 max-sm:px-1',
              )}
            >
              Install this version
            </button>
          )}
        </div>
      ))}
    </div>
  );

  // Ratings & reviews. With no reviews this collapses to a single quiet
  // line so an empty pack page isn't dominated by an empty ratings block.
  const quiet = 'text-gray-600 dark:text-slate-400';
  const showRatings = !pack.folderSource;
  const ratingsOpen = ratings.length > 0 || !!userRating || showRatingForm;
  const ratingForm = isDemo ? null : !user ? (
    <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 dark:border-slate-700 bg-gray-50 dark:bg-slate-800/50 p-3">
      <p className="text-sm text-gray-600 dark:text-slate-300">Sign in to rate or review this pack.</p>
      <Button size="sm" variant="secondary" onClick={goSignIn}>Sign in</Button>
    </div>
  ) : !installed && !activeLicense && !userRating ? (
    <p className="rounded-xl border border-gray-200 bg-gray-50 p-3 text-sm text-gray-600 dark:border-slate-700 dark:bg-slate-800/50 dark:text-slate-300">Install this pack to rate or review it.</p>
  ) : (
    <div className="rounded-xl border border-gray-200 dark:border-slate-700 bg-gray-50 dark:bg-slate-800/50 p-3">
      <p className="mb-2 text-sm font-medium text-gray-700 dark:text-slate-300">
        {userRating ? 'Update your rating' : 'Rate this pack'}
      </p>
      <div className={cn('mb-2 flex items-center', workspace ? 'gap-1 max-sm:gap-0' : 'gap-1')}>
        {[1, 2, 3, 4, 5].map((s) => (
          <button
            key={s}
            type="button"
            onClick={() => setRatingInput(s)}
            onMouseEnter={() => setHoverRating(s)}
            onMouseLeave={() => setHoverRating(0)}
            aria-label={`Rate ${s} star${s === 1 ? '' : 's'}`}
            aria-pressed={s === ratingInput}
            className={cn('cursor-pointer rounded focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500', workspace && 'max-sm:p-2.5')}
          >
            <Star
              aria-hidden="true"
              className={`h-6 w-6 transition-colors ${
                s <= (hoverRating || ratingInput)
                  ? 'fill-amber-400 text-amber-400'
                  : 'text-gray-300 dark:text-slate-600'
              }`}
            />
          </button>
        ))}
      </div>
      <textarea
        value={reviewInput}
        onChange={(e) => setReviewInput(e.target.value)}
        placeholder="Write a review (optional)…"
        rows={3}
        className="w-full resize-none rounded-md border border-gray-300 dark:border-slate-700 bg-white dark:bg-slate-900 p-2 text-sm text-gray-900 dark:text-white focus:ring-1 focus:ring-primary-500"
      />
      <div className="mt-2 flex justify-end gap-2">
        {userRating && (
          <Button
            size="sm"
            variant="ghost"
            onClick={handleRemoveRating}
            disabled={submittingRating}
          >
            Remove
          </Button>
        )}
        <Button
          size="sm"
          variant="primary"
          onClick={handleSubmitRating}
          disabled={!ratingInput}
          isLoading={submittingRating}
        >
          {userRating ? 'Update rating' : 'Submit rating'}
        </Button>
      </div>
    </div>
  );
  const reviewList = ratings.length > 0 ? (
    <div className="space-y-3">
      {ratings.map((r) => (
        <div key={r.id} className="border-b border-gray-100 dark:border-slate-800 pb-3 last:border-0">
          <div className="flex items-center gap-2">
            <span className="text-sm font-medium text-gray-700 dark:text-slate-300">{r.userName}</span>
            {renderStars(r.rating)}
            <span className={cn(mono, 'text-xs', quiet)}>
              {parseServerDate(r.createdAt).toLocaleDateString()}
            </span>
          </div>
          {r.review && (
            <p className="mt-1 text-sm text-gray-600 dark:text-slate-400">{r.review}</p>
          )}
        </div>
      ))}
    </div>
  ) : (
    <p className={cn('text-sm', quiet)}>No reviews yet.</p>
  );
  const firstReviewLine = (
    <p className={cn('px-1 text-sm', quiet)}>
      No reviews yet.{' '}
      <button
        type="button"
        onClick={() => (user ? setShowRatingForm(true) : goSignIn())}
        className={cn('cursor-pointer rounded text-primary-600 dark:text-primary-400 hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500', touch)}
      >
        Be the first to review this pack
      </button>
    </p>
  );

  // ── Inside the workspace ───────────────────────────────────────────────────────────────────
  // The Header names the template and leads back to the catalogue. Under it the template's
  // facts and its Install button come first, in view without scrolling; the picture, what the
  // template holds and its reviews stand beside them where there is room and under them where
  // there is not.
  if (workspace) {
    const facts: Array<[label: string, value: ReactNode]> = [];
    if (pack.category) facts.push(['Category', pack.category]);
    facts.push(['Publisher', pack.publisherName || 'Unknown']);
    if (pack.latestVersion) facts.push(['Version', `v${pack.latestVersion}`]);
    if (hasPublishedDate) facts.push(['Published', publishedDate.toLocaleDateString()]);
    // An extension holds flow nodes, not forms or apps: "0 forms · 0 apps" says nothing of it.
    if (contains) facts.push(['Contains', contains]);
    // Zero-value social proof stays hidden: no installs or stars until there are some.
    if (pack.downloadCount > 0) facts.push(['Installs', pack.downloadCount.toLocaleString()]);
    if (pack.ratingCount > 0) {
      facts.push(['Rating', (
        <span className="flex flex-wrap items-center gap-x-2">
          {renderStars(Math.round(pack.avgRating))}
          <span>{pack.avgRating.toFixed(1)} <span className="text-gray-500 dark:text-slate-400">({plural(pack.ratingCount, 'rating')})</span></span>
        </span>
      )]);
    }
    return (
      <MarketplaceLayout
        title={pack.name}
        back={backToTemplates}
        actions={
          // The way to what an install made. The bottom navigation has "Apps" on a phone, where
          // the header keeps its room for the template's name.
          <Button variant="outline" size="sm" className="hidden @xl/header:inline-flex" onClick={() => navigate('/apps')} rightIcon={<ArrowRight className="h-4 w-4" />}>
            My apps
          </Button>
        }
      >
        <PageBody>
          {bundledPreview && <p role="status" className="mb-3 text-sm text-gray-600 dark:text-slate-300">Bundled starter preview. Connect to the live marketplace to install this app.</p>}
          <div className="grid gap-4 @3xl/packs:grid-cols-[minmax(0,5fr)_minmax(0,6fr)] @3xl/packs:items-start @5xl/packs:grid-cols-[minmax(0,26rem)_minmax(0,1fr)]">
            {/* What it is and the button that installs it. */}
            <div className="grid min-w-0 gap-4">
              <Panel
                title={extension ? 'Flow extension' : 'About'}
                className="[&_h2]:text-base"
                icon={extension ? <Workflow className="size-5" /> : <PackIcon icon={pack.icon} className="size-5" emojiClassName="text-xl leading-none" />}
                actions={<TrustBadge trust={trust} />}
              >
                {marketplaceStatusBadges}
                <p className="mb-3 wrap-anywhere text-xl font-semibold tracking-tight text-slate-950 dark:text-white @3xl/packs:hidden">{pack.name}</p>
                {pluginQuickAttach}
                {bundledInstallOptions}
                <div className="flex flex-wrap items-center gap-2 max-sm:[&>button]:flex-auto">
                  {installButton}
                  {sourcesButton}
                  {demoButtons}
                </div>
                {extension && installed && !isDemo && <Link to="/flows" className="mt-2 inline-flex min-h-11 items-center gap-2 text-sm font-medium text-primary-700 hover:underline dark:text-primary-300">
                  Open Automations <ArrowRight className="size-4" aria-hidden="true" />
                </Link>}
                {isPrivateSource && (
                  <p className="mt-3 rounded-xl border border-emerald-200/80 bg-emerald-50/70 p-3 text-xs leading-5 text-emerald-900 dark:border-emerald-500/30 dark:bg-emerald-500/10 dark:text-emerald-200">
                    Hosted privately on FormLogic. You can try the live sandbox{pack.pluginMeta?.hasBackend ? ' (including its isolated backend)' : ''} right on this page and install it directly into your workspace without exposing the creator&rsquo;s source code.
                  </p>
                )}
                {taskDetails}
                {receptionPanel}
                <MarketplaceTags tags={pack.tags} search={search} />
                <dl className="mt-3 grid grid-cols-2 gap-x-4 gap-y-2.5 border-t border-gray-100 pt-3 dark:border-slate-800">
                  {facts.map(([label, value]) => (
                    <div key={label} className="min-w-0">
                      <dt className="text-[11px] font-semibold uppercase tracking-wider text-gray-500 dark:text-slate-400">{label}</dt>
                      <dd className="break-words text-sm tabular-nums text-gray-900 dark:text-white">{value}</dd>
                    </div>
                  ))}
                </dl>
                {sourcesButton && (
                  <p className="mt-3 text-xs leading-5 text-gray-500 dark:text-slate-400">
                    {sourceCopy}
                  </p>
                )}
              </Panel>
              {consentPanel}
            </div>
            {/* What it looks like, live sandbox, what it holds and what others made of it. */}
            <div className="grid min-w-0 gap-4">
              {companionBanner}
              {liveSandboxPanel}
              {/* Dashboard preview(s) — one per app, aspect-true, click to enlarge */}
              <PackScreenshots shots={shots} maxHeight="max-h-[36rem]" />
              {compatiblePluginsPanel}
              {(appNames.length > 0 || formTitles.length > 0) && (
                <Panel title="What’s inside">
                  <div className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,13rem),1fr))] gap-4">{insideLists}</div>
                </Panel>
              )}
              {hasVersions && (
                // Folded, the panel gives back the space it keeps under a title for its contents.
                <Panel className={cn(!versionsExpanded && 'pb-1')} title={versionsToggle}>
                  {versionRows}
                </Panel>
              )}
              {showRatings && (ratingsOpen ? (
                <Panel title="Ratings and reviews">
                  <div className="space-y-3">
                    {ratingForm}
                    {reviewList}
                  </div>
                </Panel>
              ) : firstReviewLine)}
            </div>
          </div>
        </PageBody>
      </MarketplaceLayout>
    );
  }

  // With no number to show, the box round the numbers and the buttons was half empty.
  const hasStats = pack.ratingCount > 0 || pack.downloadCount > 0 || !!pack.nodeCount
    || (!isSoftnMarketplaceItem && (pack.formCount > 0 || pack.appCount > 0));

  // ── The public marketplace page ────────────────────────────────────────────────────────────
  return (
    <MarketplaceLayout>
      {bundledPreview && <p role="status" className="mx-auto max-w-4xl px-6 pt-5 text-sm text-slate-600 dark:text-slate-300">Bundled starter preview. Connect to the live marketplace to install this app.</p>}
      <nav aria-label="Breadcrumb" className="mx-auto flex max-w-4xl items-center gap-2 px-4 pt-5 text-sm text-slate-600 dark:text-slate-400 sm:px-6">
        <Link to={galleryUrl} className="inline-flex min-h-10 shrink-0 items-center gap-1.5 rounded font-medium text-primary-700 hover:underline dark:text-primary-300">
          <ArrowLeft className="size-4" aria-hidden="true" /> {backToIndustry ? 'Back to industry' : 'Marketplace'}
        </Link>
        <ChevronRight className="size-3.5 shrink-0" aria-hidden="true" />
        <span className="truncate" aria-current="page">{pack.name}</span>
      </nav>
      <header>
        <div data-bot-showcase="pack-overview" className="mx-auto max-w-4xl px-4 pb-5 pt-3 sm:px-6 sm:pt-5">
          <div className="flex items-start gap-3 sm:gap-4">
            <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-primary-50 text-primary-700 dark:bg-primary-500/10 dark:text-primary-300 sm:size-14" aria-hidden="true">
              <PackIcon icon={pack.icon} className="size-5 sm:size-7" emojiClassName="text-2xl" />
            </span>
            <div className="min-w-0 flex-1">
              {pack.category && (
                <Link className="mb-1 inline-flex min-h-7 max-w-full items-center wrap-anywhere text-sm font-medium text-primary-700 hover:underline dark:text-primary-300"
                  to={{ pathname: '/packs', search: new URLSearchParams({ category: pack.category }).toString() }}>
                  {pack.category}
                </Link>
              )}
              <h1 className="wrap-anywhere text-3xl font-semibold leading-tight tracking-[-0.04em] text-slate-950 dark:text-white sm:text-4xl">{pack.name}</h1>
              <div className="font-mono mt-3 flex flex-wrap items-center gap-x-4 gap-y-1.5 text-xs text-gray-500 dark:text-slate-400">
                <span className="inline-flex items-center gap-1.5">
                  <User className="h-3.5 w-3.5" aria-hidden="true" />
                  {pack.publisherName || 'Unknown'}
                </span>
                {hasPublishedDate && <span className="inline-flex items-center gap-1.5">
                  <Calendar className="h-3.5 w-3.5" aria-hidden="true" />
                  Published {publishedDate.toLocaleDateString()}
                </span>}
                {pack.latestVersion && (
                  <span className="rounded-full border border-gray-200 dark:border-slate-700 px-2 py-0.5">
                    v{pack.latestVersion}
                  </span>
                )}
                <TrustBadge trust={trust} />
              </div>
            </div>
          </div>
        </div>
      </header>

      <div className="mx-auto max-w-4xl space-y-5 px-4 pb-12 sm:px-6">
        {marketplaceStatusBadges}
        {taskDetails}
        {/* Stats + install. Zero-value social proof stays hidden: no star row or
            download count until the pack has actually been rated/installed. */}
        <div className={cn('flex flex-wrap items-center gap-x-6 gap-y-3', hasStats && 'rounded-2xl border border-gray-200/80 bg-white p-4 dark:border-slate-800 dark:bg-slate-900/60 sm:p-5')}>
          {pack.ratingCount > 0 && (
            <div className="flex items-center gap-2">
              {renderStars(Math.round(pack.avgRating))}
              <span className="font-mono text-sm font-medium text-gray-700 dark:text-slate-300">
                {pack.avgRating.toFixed(1)}
              </span>
              <span className="font-mono text-xs text-gray-600 dark:text-slate-400">
                ({plural(pack.ratingCount, 'rating')})
              </span>
            </div>
          )}
          {pack.downloadCount > 0 && (
            <div className="font-mono flex items-center gap-1.5 text-xs text-gray-500 dark:text-slate-400">
              <Download className="h-4 w-4" aria-hidden="true" />
              <span>{plural(pack.downloadCount, 'install')}</span>
            </div>
          )}
          {!isSoftnMarketplaceItem && pack.formCount > 0 && (
            <div className="font-mono flex items-center gap-1.5 text-xs text-gray-600 dark:text-slate-400">
              <FileText className="size-4" aria-hidden="true" />
              <span>{plural(pack.formCount, 'form')}</span>
            </div>
          )}
          {!isSoftnMarketplaceItem && pack.appCount > 0 && (
            <div className="font-mono flex items-center gap-1.5 text-xs text-gray-600 dark:text-slate-400">
              <LayoutGrid className="size-4" aria-hidden="true" />
              <span>{plural(pack.appCount, 'app')}</span>
            </div>
          )}
          {!!pack.nodeCount && (
            <div className="font-mono flex items-center gap-1.5 text-xs text-gray-600 dark:text-slate-400">
              <Workflow className="size-4" aria-hidden="true" />
              <span>{plural(pack.nodeCount, 'flow node')}</span>
            </div>
          )}
          {hasStats && <div className="hidden flex-1 sm:block" />}
          <div className="flex flex-wrap items-center gap-2 max-sm:w-full max-sm:[&>*]:flex-auto max-sm:[&_button]:w-full">
            {installButton}
            {sourcesButton}
            {demoButtons}
          </div>
        </div>

        {companionBanner}
        {bundledInstallOptions}
        {receptionPanel}
        {liveSandboxPanel}
        {sourcesButton && <p className="rounded-xl border border-primary-200 bg-primary-50 p-4 text-sm leading-6 text-primary-950 dark:border-primary-800 dark:bg-primary-950/40 dark:text-primary-100">{sourceCopy}</p>}
        {consentPanel}

        <PackScreenshots shots={shots} maxHeight="max-h-[420px]" />
        {compatiblePluginsPanel}
        <MarketplaceTags tags={pack.tags} search={search} />

        {(appNames.length > 0 || formTitles.length > 0) && (
          <div className="rounded-2xl border border-gray-200/80 dark:border-slate-800 bg-white dark:bg-slate-900/60 p-4 sm:p-5">
            <h2 className="font-semibold text-gray-900 dark:text-white">What’s inside</h2>
            <div className="mt-4 grid gap-6 sm:grid-cols-2">{insideLists}</div>
          </div>
        )}

        {hasVersions && (
          <div className="rounded-2xl border border-gray-200/80 dark:border-slate-800 bg-white dark:bg-slate-900/60 p-4 sm:p-5">
            {versionsToggle}
            {versionRows}
          </div>
        )}

        {showRatings && (ratingsOpen ? (
          <div className="space-y-4 rounded-2xl border border-gray-200/80 dark:border-slate-800 bg-white dark:bg-slate-900/60 p-4 sm:p-5">
            <h2 className="font-semibold text-gray-900 dark:text-white">Ratings and reviews</h2>
            {ratingForm}
            {reviewList}
          </div>
        ) : firstReviewLine)}
      </div>
    </MarketplaceLayout>
  );
}
