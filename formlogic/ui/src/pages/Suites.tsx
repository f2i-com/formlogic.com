import { useState, useSyncExternalStore } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import {
  ArrowRight, BriefcaseBusiness, CalendarDays, Camera, CarFront, Dumbbell, Factory, GraduationCap,
  Hammer, HandHeart, HardHat, HeartPulse, House, Layers3, Leaf, type LucideIcon, Monitor,
  Package, PawPrint, Pickaxe, Plane, Scissors, Search, ShoppingBag, Sprout, Store, Truck, Users, Utensils,
} from 'lucide-react';
import { api } from '../lib/api';
import { currentSessionGeneration, subscribeSessionGeneration } from '../lib/sessionGeneration';
import type { SuiteContext, SuiteDirectory } from '../lib/suites';
import { useAuthStore } from '../stores/authStore';
import { useFormStore } from '../stores/formStore';
import { MarketplaceLayout } from '../components/layout/MarketplaceLayout';
import { useLandingFonts } from '../components/landing-v2/hooks';
import { Load, Note, Tag, Title } from '../components/suites/Shared';
import { SuiteBuilder } from '../components/suites/SuiteBuilder';
import { SuiteHome, SuiteProgress } from '../components/suites/SuiteWorkspace';
import '../styles/suites.css';

const symbols: Record<string, LucideIcon> = {
  'equipment-hire': Package, trades: Hammer, construction: HardHat, freight: Truck, automotive: CarFront,
  property: House, travel: Plane, hospitality: Utensils, retail: ShoppingBag, manufacturing: Factory,
  agriculture: Sprout, mining: Pickaxe, environment: Leaf, 'animal-care': PawPrint, health: HeartPulse,
  'personal-care': Scissors, education: GraduationCap, sport: Dumbbell, community: HandHeart, events: CalendarDays,
  creative: Camera, technology: Monitor, 'professional-services': BriefcaseBusiness, staffing: Users, 'small-business': Store,
};

function IndustrySymbol({ slug }: { slug: string }) {
  const Symbol = symbols[slug] ?? Layers3;
  return <span className="su-icon"><Symbol size={19} aria-hidden="true"/></span>;
}

function MySuites({ context }: { context: SuiteContext }) {
  const recent = context.jobs.filter(job => !['setup_required', 'succeeded', 'cancelled'].includes(job.state));
  if (!recent.length && !context.installations.length) return null;
  return <section className="su-panel su-stack">
    <h2>In your workspace</h2>
    <div className="su-list">
      {recent.map(job => <Link key={job.jobId} to={'/suite-jobs/' + encodeURIComponent(job.jobId)} className="su-item">
        <strong>Installation · {job.name}</strong><Tag value={job.state} />
      </Link>)}
      {context.installations.map(item => <Link key={item.installationId} to={'/suite-installations/' + encodeURIComponent(item.installationId)} className="su-item">
        <span><strong>{item.name}</strong>
          <span className="su-sub">{[item.businessName, item.siteId, item.instanceKey].filter(Boolean).join(' · ')}</span>
        </span><Tag value={item.state === 'active' ? 'Installed' : item.state} />
      </Link>)}
    </div>
  </section>;
}

function Directory({ directory, member }: { directory: SuiteDirectory; member: boolean }) {
  const [query, setQuery] = useState('');
  const matches = directory.suites.filter(suite => [
    suite.name, suite.public.name, suite.public.headline, ...suite.public.workflows,
    ...(suite.options ?? []).map(option => option.name), ...(suite.public.listings ?? []).map(id => id.replaceAll('-', ' ')),
  ].some(text => text.toLowerCase().includes(query.toLowerCase().trim())));
  return <>
    <Title eyebrow={<Link className="su-link" to="/packs"><Layers3 size={16} aria-hidden="true"/>Marketplace</Link>}
      text={directory.installEnabled
        ? 'Choose a workflow, check the apps it needs and install them together. You decide which records can be shared.'
        : 'Explore each industry’s apps and see which records they could share. Select a workflow to preview the apps and connections it needs.'}>
      Business suites
    </Title>
    {member && <Load label="your workspace" fetch={() => api.suiteContext()}>
      {context => <MySuites context={context}/>}
    </Load>}
    {directory.suites.length ? <>
      {!directory.installEnabled && <Note>Preview the suites below. Installation is paused on this server.</Note>}
      <div className="su-row su-spread">
        <label className="su-search"><Search aria-hidden="true" size={18}/>
          <input type="search" aria-label="Search suites" placeholder="Find an industry, task or app" value={query} onChange={e => setQuery(e.target.value)}/>
        </label>
        <span role="status" className="su-sub">{matches.length} {matches.length === 1 ? 'suite' : 'suites'}</span>
      </div>
      {!matches.length && <Note>No matching suites. <button className="su-link" onClick={() => setQuery('')}>Clear search</button></Note>}
      <div className="su-cards">{matches.map(item =>
        <Link className="su-card" key={item.id} to={'/suites/' + item.slug}>
          <span className="su-eyebrow"><IndustrySymbol slug={item.slug}/>{item.public.name}</span>
          <h2>{item.name}</h2>
          <p>{item.public.headline}</p>
          <span className="su-row su-spread">{item.core.apps.length} apps · {item.core.routes.length} connections
            <ArrowRight size={18} aria-hidden="true"/>
          </span>
        </Link>)}</div>
    </> : <Note>Suite discovery is unavailable on this server. <Link className="su-link" to="/packs">Browse individual apps</Link></Note>}
  </>;
}

export default function Suites() {
  const { slug, installationId, jobId } = useParams();
  const user = useAuthStore(state => state.user);
  const storage = useFormStore(state => state.storageMode);
  const generation = useSyncExternalStore(subscribeSessionGeneration, currentSessionGeneration, currentSessionGeneration);
  const signedIn = !!user && !user.isDemo;
  const member = signedIn && storage === 'api';
  const navigate = useNavigate();
  useLandingFonts();
  const target = slug || jobId || installationId;
  return <MarketplaceLayout title="Business suites" back={{ onClick: () => navigate(target ? '/suites' : '/packs'), label: target ? 'All suites' : 'Marketplace' }}>
    <div className="su" key={[slug, jobId, installationId, generation, member].join(':')}>
      {target && <nav className="su-row" aria-label="Suite navigation">
        <Link className="su-link" to="/packs">Marketplace</Link>
        <Link className="su-link" to="/suites">All suites</Link>
      </nav>}
      {signedIn && !member && <Note>Switch to server storage to install or manage suites. Your local workspace stays separate.</Note>}
      {jobId ? member && <SuiteProgress id={jobId} />
        : installationId ? member && <SuiteHome id={installationId} />
        : slug ? <Load fetch={() => api.suiteDetail(slug)}>{detail =>
          <SuiteBuilder detail={detail} member={member} signedIn={signedIn}/>}
        </Load> : <Load label="suites" fetch={() => api.suiteDirectory()}>{directory =>
          <Directory directory={directory} member={member} />}
        </Load>}
    </div>
  </MarketplaceLayout>;
}
