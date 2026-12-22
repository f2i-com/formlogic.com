import { SuiteLink } from '../components/suites/SuiteLink';
import { useEffect, useState } from 'react';
import { Link, useLocation, useParams } from 'react-router-dom';
import { ArrowRight, ChevronRight, Layers, Play, X } from 'lucide-react';
import { api, resolveFileUrl, type CatalogPack, type IndustryDirectory, type IndustryOverview } from '../lib/api';
import { useAuthStore } from '../stores/authStore';
import { LandingNav } from '../components/landing-v2/LandingNav';
import { LandingFooter } from '../components/landing-v2/LandingFooter';
import { useLandingFonts } from '../components/landing-v2/hooks';
import { MarketplaceDemoFrame } from '../components/marketplace/MarketplaceDemoFrame';
import { measurePilot } from '../lib/pilotMetrics';
import { MiningExample } from '../components/apps/MiningExample';
import { useBetaMode } from '../hooks/useBetaMode';
import '../styles/industries.css';

function IndustryLinks({ groups, search }: { groups: IndustryOverview[]; search: string }) {
  return <ul data-bot-showcase="industry-list" className="industry-links">{groups.map(group => <li key={group.slug}>
    <Link to={{ pathname: '/industries/' + group.slug, search }}>
      <span>{group.name} <ArrowRight size={17} aria-hidden="true" /></span>
      <p>{group.headline}</p>
      <small>{group.count} {group.count === 1 ? 'app' : 'apps'}</small>
    </Link>
  </li>)}</ul>;
}

function Screenshot({ pack, eager = false }: { pack: CatalogPack; eager?: boolean }) {
  const [failed, setFailed] = useState(false);
  const shot = pack.screenshots?.[0]?.url || pack.screenshot;
  const name = titleOf(pack);
  return <div className="industry-shot">{shot && !failed
    ? <img src={resolveFileUrl(shot)} alt={name + ' workspace preview'} loading={eager ? 'eager' : 'lazy'} decoding="async" onError={() => setFailed(true)} />
    : <p>Screenshot unavailable. Try {name} in the sandbox.</p>}
  </div>;
}

function titleOf(pack: CatalogPack) {
  return pack.name.replace(/ — SoftN App & Linked Forms$/, '').replace(/^FL-\d{3}\s*·\s*/, '');
}

function Metadata({ directory }: { directory: IndustryDirectory }) {
  const { pathname, search } = useLocation();
  useEffect(() => {
    const group = directory.selected;
    measurePilot('industry', group?.slug ?? 'directory');
    const title = (group?.name ?? 'Industry') + ' apps | FormLogic';
    const description = group ? group.workflows.join('. ') + '.' : 'Explore industry workflows and try apps in a temporary sandbox.';
    const image = group?.apps[0]?.screenshot;
    const previous = document.title;
    const restore: Array<() => void> = [];
    function tag(name: string, value: string) {
      const link = name === 'canonical';
      const attribute = link ? 'rel' : name.startsWith('og:') ? 'property' : 'name';
      const content = link ? 'href' : 'content';
      const existing = document.head.querySelector('[' + attribute + '="' + name + '"]');
      const element = existing ?? document.createElement(link ? 'link' : 'meta');
      const old = element.getAttribute(content);
      if (!existing) {
        element.setAttribute(attribute, name);
        document.head.append(element);
      }
      element.setAttribute(content, value);
      restore.push(() => {
        if (!existing) element.remove();
        else if (old !== null) element.setAttribute(content, old);
        else element.removeAttribute(content);
      });
    }
    document.title = title;
    tag('canonical', location.origin + pathname);
    tag('robots', search || !directory.groups.length ? 'noindex, nofollow' : 'index, follow');
    tag('description', description);
    for (const prefix of ['og:', 'twitter:']) {
      tag(prefix + 'title', title);
      tag(prefix + 'description', description);
      tag(prefix + 'image', location.origin + (image && /^\/(?:screenshots|api\/packs\/catalog)\//.test(image) ? image : '/og-image.png'));
    }
    return () => { document.title = previous; restore.forEach(reset => reset()); };
  }, [directory, pathname, search]);
  return null;
}

function Directory({ directory, search }: { directory: IndustryDirectory; search: string }) {
  const beta = useBetaMode();
  const [preview, setPreview] = useState(false);
  const group = directory.selected;
  const lead = group?.apps[0];
  const context = new URLSearchParams(search);
  if (group) context.set('fromIndustry', group.slug);
  const appLink = (app: CatalogPack) => ({ pathname: '/packs/' + app.slug, search: context.toString() });
  return <>
    <Metadata directory={directory} />
    <nav className="industry-crumbs" aria-label="Breadcrumb">
      <Link to={{ pathname: '/packs', search }}>Marketplace</Link><ChevronRight size={14} aria-hidden="true" />
      {group ? <><Link to={{ pathname: '/industries', search }}>Industries</Link><ChevronRight size={14} aria-hidden="true" /><span aria-current="page">{group.name}</span></> : <span aria-current="page">Industries</span>}
    </nav>
    {group && lead ? <>
      <section data-bot-showcase="industry-workflow" className="industry-hero">
        <div>
          <p className="industry-label"><Layers aria-hidden="true" size={17} />Workflow guide</p>
          <h1>{group.headline}</h1>
          <ul>{group.workflows.map(workflow => <li key={workflow}>{workflow}</li>)}</ul>
          <div className="industry-actions">
            <button type="button" className="industry-button" aria-expanded={preview} aria-controls="industry-demo" onClick={() => setPreview(!preview)}>
              {preview ? <><X size={16} aria-hidden="true" />Close preview</> : <><Play size={16} aria-hidden="true" />Try {titleOf(lead)}</>}
            </button>
            <Link to={appLink(lead)}>Install options <ArrowRight size={16} aria-hidden="true" /></Link>
            <SuiteLink industry={group.slug} label="Recommended suite" />
          </div>
        </div>
        <Screenshot pack={lead} eager />
      </section>
      <div id="industry-demo" hidden={!preview}>
        {preview && <MarketplaceDemoFrame slug={lead.slug} name={titleOf(lead)} sourceProtected={false} autoLaunch />}
      </div>
      <h2>Choose your first app</h2>
      <p>Start separately and keep your existing records. Opening a preview creates temporary data only.</p>
      <div data-bot-showcase="industry-apps" className="industry-listings">{group.apps.map(app => <article key={app.slug}>
        <Screenshot pack={app} />
        <div>
          <h3><Link to={appLink(app)}>{titleOf(app)} <ArrowRight size={17} aria-hidden="true" /></Link></h3>
          <p>{app.task?.summary ?? app.description?.split('. ')[0]}</p>
          {app.task && <ul>{app.task.outputs.map(output => <li key={output}>{output}</li>)}</ul>}
          <small>{app.priceCents === 0 ? 'Free app' : 'See pricing'} · Live preview</small>
        </div>
      </article>)}</div>
      {group.slug === 'mining' && <MiningExample />}
      <h2>Before you install</h2>
      <div data-bot-showcase="industry-faq" className="industry-faq">
        <details open><summary>What do I need?</summary>
          <p>Choose an app and sign in to a FormLogic workspace where you can install it. Check the available installation modes and review permissions. {beta ? 'This server is currently in public beta.' : 'Check the plan and installation terms on your server.'}</p>
        </details>
        <details><summary>Do these apps share my records?</summary>
          <p>These apps run side by side. Installing them grants no cross-app access. A compatible companion report can share its own app’s records after you choose that option. Any other supported connection needs separate approval.</p>
        </details>
        <details><summary>Can I use them without phone reception?</summary>
          <p>Yes. Aokie is optional. For listings with a supported profile, review the call brief, set up OAIY and pair a phone. A request still needs whatever approval the receiving workflow requires.</p>
        </details>
      </div>
      {directory.groups.length > 1 && <><h2>Explore other industries</h2><IndustryLinks groups={directory.groups.filter(item => item.slug !== group.slug).slice(0, 3)} search={search} /></>}
    </> : <>
      <h1>Find business apps <em>by industry</em></h1>
      <SuiteLink label="Explore business suites" />
      <p>Pick a task and try it with sample data before you install anything.</p>
      {directory.groups.length ? <IndustryLinks groups={directory.groups} search={search} /> : <p>No industry guides are published on this server yet.</p>}
      <Link data-bot-showcase="industry-browse" className="industry-button" to="/packs?type=softn_app">Browse all apps <ArrowRight size={16} aria-hidden="true" /></Link>
    </>}
  </>;
}

function IndustryRequest({ slug }: { slug?: string }) {
  const { search } = useLocation();
  const [result, setResult] = useState<IndustryDirectory | 'missing' | 'failed'>();
  const [attempt, setAttempt] = useState(0);
  useEffect(() => {
    let ignore = false;
    void api.industries(slug).then(response => {
      if (!ignore) setResult(response.data ?? (response.status === 404 ? 'missing' : 'failed'));
    }).catch(() => { if (!ignore) setResult('failed'); });
    return () => { ignore = true; };
  }, [slug, attempt]);
  if (!result) return <p role="status">Loading industry guides…</p>;
  if (result === 'missing') return <><h1>Industry guide unavailable</h1><Link to={{ pathname: '/industries', search }}>Browse industries</Link></>;
  if (result === 'failed') return <><p role="alert">Industry guides could not load.</p><button type="button" className="industry-button" onClick={() => { setResult(undefined); setAttempt(n => n + 1); }}>Try again</button></>;
  return <Directory directory={result} search={search} />;
}

export default function Industries() {
  const { industry } = useParams();
  const signedIn = useAuthStore(state => !!state.user);
  useLandingFonts();
  // Signed in, the workspace around this page already has the page's <main>.
  const Main = signedIn ? 'div' : 'main';
  return <div className="lv2 industry-shell">
    {!signedIn && <LandingNav />}
    <Main className="industry-directory"><IndustryRequest key={industry ?? ''} slug={industry} /></Main>
    {!signedIn && <LandingFooter />}
  </div>;
}
