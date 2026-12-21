import { useState, useSyncExternalStore } from 'react';
import { Link, useMatch, useNavigate, useParams } from 'react-router-dom';
import { ArrowRight, Layers3, Search } from 'lucide-react';
import { IndustrySymbol } from '../components/suites/IndustrySymbol';
import { api } from '../lib/api';
import { currentSessionGeneration, subscribeSessionGeneration } from '../lib/sessionGeneration';
import { human, type SuiteContext, type SuiteDirectory } from '../lib/suites';
import { complete, pendingConfirmation } from '../components/suites/installation';
import { useAuthStore } from '../stores/authStore';
import { useFormStore } from '../stores/formStore';
import { MarketplaceLayout } from '../components/layout/MarketplaceLayout';
import { useLandingFonts } from '../components/landing-v2/hooks';
import { Load, Note, Tag, Title } from '../components/suites/Shared';
import { SuiteBuilder } from '../components/suites/SuiteBuilder';
import { SuiteHome, SuiteProgress } from '../components/suites/SuiteWorkspace';
import '../styles/suites.css';

function MySuites({ context, history = false }: { context: SuiteContext; history?: boolean }) {
  const recent = context.jobs.filter(job => !complete(job) && job.state !== 'cancelled');
  const lastPlan = pendingConfirmation();
  if (!context.jobs.length && !context.installations.length) return history
    ? <Note>No installations yet. <Link to="/suites" className="su-link">Choose a business suite</Link></Note> : null;
  return <section data-bot-showcase="suite-list" className="su-panel su-stack">
    <div className="su-row su-spread">
      <h2>In your workspace</h2>
      {!history && <Link className="su-link" to="/suite-installations">Installation history <ArrowRight size={16}/></Link>}
    </div>
    <div className="su-list">
      {!history && recent.map(job => <Link key={job.jobId} to={'/suite-jobs/' + encodeURIComponent(job.jobId)} className="su-item">
        <strong>Installation · {job.name}</strong><Tag value={job.state} />
      </Link>)}
      {context.installations.map(item => <Link key={item.installationId} to={'/suite-installations/' + encodeURIComponent(item.installationId)} className="su-item">
        <span><strong>{item.name}</strong>
          <span className="su-sub">{[item.businessName, item.siteId, item.instanceKey].filter(Boolean).join(' · ')}</span>
        </span><Tag value={item.state === 'active' ? 'Installed' : item.state} />
      </Link>)}
    </div>
    {history && !!context.jobs.length && <>
      <h2>Latest installation activity</h2>
      <div className="su-list">{context.jobs.map(job => <Link className="su-item" key={job.jobId}
        to={'/suite-jobs/' + encodeURIComponent(job.jobId) + '?history=1'}>
        <span><strong>{human(job.action ?? 'install')} · {job.name}</strong>
          <span className="su-sub">{job.updatedAt && new Date(job.updatedAt * 1000).toLocaleString() + ' · '}
            {job.completed} of {job.total} steps</span>
          {lastPlan && job.planId === lastPlan && <span>Confirmation received</span>}
        </span>
        <Tag value={job.state}/>
      </Link>)}</div>
    </>}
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
        <label data-bot-showcase="suite-search" className="su-search"><Search aria-hidden="true" size={18}/>
          <input type="search" aria-label="Search suites" placeholder="Find an industry, task or app" value={query} onChange={e => setQuery(e.target.value)}/>
        </label>
        <span role="status" className="su-sub">{matches.length} {matches.length === 1 ? 'suite' : 'suites'}</span>
      </div>
      {!matches.length && <Note>No matching suites. <button className="su-link" onClick={() => setQuery('')}>Clear search</button></Note>}
      <div data-bot-showcase="suite-options" className="su-cards">{matches.map(item =>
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
  const history = !!useMatch('/suite-installations');
  const target = slug || jobId || installationId || history;
  return <MarketplaceLayout title="Business suites" back={{ onClick: () => navigate(target ? '/suites' : '/packs'), label: target ? 'All suites' : 'Marketplace' }}>
    <div className="su" key={[slug, jobId, installationId, history, generation, member].join(':')}>
      {target && <nav data-bot-showcase="suite-nav" className="su-row" aria-label="Suite navigation">
        <Link className="su-link" to="/packs">Marketplace</Link>
        <Link className="su-link" to="/suites">All suites</Link>
        {member && !history && <Link className="su-link" to="/suite-installations">Installation history</Link>}
      </nav>}
      {signedIn && !member && <Note>Switch to server storage to install or manage suites. Your local workspace stays separate.</Note>}
      {history ? member && <>
        <Title eyebrow="Business suites" text="Reopen an installation, check progress or review previous changes.">Installation history</Title>
        <Load label="your workspace" fetch={() => api.suiteContext()}>
          {context => <MySuites context={context} history/>}
        </Load>
      </> : jobId ? member && <SuiteProgress id={jobId} />
        : installationId ? member && <SuiteHome id={installationId} />
        : slug ? <Load fetch={() => api.suiteDetail(slug)}>{detail =>
          <SuiteBuilder detail={detail} member={member} signedIn={signedIn} demo={!!user?.isDemo}/>}
        </Load> : <Load label="suites" fetch={() => api.suiteDirectory()}>{directory =>
          <Directory directory={directory} member={member} />}
        </Load>}
    </div>
  </MarketplaceLayout>;
}
