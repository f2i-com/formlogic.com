import { Link, useSearchParams } from 'react-router-dom';
import {
  ArrowUpRight, Boxes, CalendarDays, ChevronRight, Clock3, Link2, Plus, RefreshCw, Settings2,
} from 'lucide-react';
import { api } from '../../lib/api';
import { softnWorkspacePath } from '../../lib/hostedAppPaths';
import { human, type Change, type SuiteHome } from '../../lib/suites';
import { IndustrySymbol } from './IndustrySymbol';
import { ReceptionistReadiness } from './ReceptionistReadiness';
import { Load, Note, Tag, Title } from './Shared';
import { health, isLive, nextStep } from './health';

function Extensions({ home }: { home: SuiteHome }) {
  return <Load label="extensions" fetch={() => api.suiteDetail(home.slug)}>
    {detail => {
      const options = detail.suite.options.filter(p => p.kind === 'extension' && !home.selections.includes(p.id));
      if (!options.length || !detail.installEnabled) return null;
      return <section className="su-panel su-stack">
        <h2><Plus size={18}/>Suggested extensions</h2>
        <div className="su-list">{options.map(option => {
          const added = option.apps.filter(id => !home.apps.some(app => app.id === id)).length;
          return <Link key={option.id} className="su-item" to={'?change=update&add=' + encodeURIComponent(option.id)}>
            <span><strong>{option.name}</strong><span className="su-sub">
              Preview · {added ? added + (added === 1 ? ' additional app' : ' additional apps') : 'Uses existing apps'}
            </span></span><ChevronRight size={16}/>
          </Link>;
        })}</div>
      </section>;
    }}
  </Load>;
}

function Connections({ home }: { home: SuiteHome }) {
  const live = home.connections.filter(isLive).length;
  const count = home.connections.length;
  const routes = [...home.connections].sort((a, b) =>
    Number(!!b.failed) - Number(!!a.failed) || Number(!!b.pending) - Number(!!a.pending));
  return <section className="su-panel su-stack">
    <div className="su-row su-spread">
      <h2><Link2 size={18}/>Connection health</h2>
      <span className="su-sub">{live} of {count} active</span>
    </div>
    {!!count && <progress aria-label="Active connections" value={live} max={count}/>}
    <div className="su-row">
      <span>Pending reviews · {home.pendingReviews ?? 'Unavailable'}</span>
      <span>Failed deliveries · {home.failedDeliveries ?? 'Unavailable'}</span>
    </div>
    <div className="su-list">{routes.map(route => {
      const from = home.apps.find(app => app.id === route.source)?.name;
      const to = home.apps.find(app => app.id === route.destination)?.name;
      const request = route.reviewOnly || route.workflow === 'review' || route.id === 'X002';
      return <Link key={route.id} className="su-item" to={'?view=review&focus=' + encodeURIComponent(route.id)}>
        <span><strong>{route.purpose}</strong>
          {from && to && <span className="su-sub">{from} → {to}</span>}
          {request && <span className="su-sub">Inbox review only</span>}
          {route.partial && !request && <span className="su-sub">{route.id === 'C041' ? 'Project revision only' : 'Limited scope'}</span>}
          {nextStep(route) && <span className="su-sub">{nextStep(route)}</span>}
        </span>
        <Tag value={route.failed ? 'failed' : route.pending ? 'Awaiting review' : route.state}/>
        <ChevronRight size={16} aria-hidden="true"/>
      </Link>;
    })}</div>
  </section>;
}

export function Dashboard({ home, available, refresh }: {
  home: SuiteHome; available: Change[]; refresh: () => void;
}) {
  const [, setParams] = useSearchParams();
  const installing = home.state === 'installing';
  const detached = home.state === 'detached';
  const status = installing ? 'Installation in progress' : detached ? 'Suite detached' : home.state === 'paused' ? 'Suite paused'
    : home.fullyConnected || !home.connections.length ? 'Apps installed' : 'Apps installed · setup remaining';
  const state = health(home);
  const lead = home.apps.find(app => app.id === home.home);
  const openApp = (app: SuiteHome['apps'][number]) => app.launchSlug
    ? '/app/' + encodeURIComponent(app.launchSlug) + '/native' : softnWorkspacePath(app.appId!);
  const upcoming = home.upcoming?.filter(row => home.apps.some(app => app.appId === row.appId)) ?? [];
  return <>
    <div data-bot-showcase="suite-business" className="su-panel su-business">
      <Title eyebrow={<><IndustrySymbol slug={home.slug}/>{home.businessName} · {home.siteId}</>} text={status}>{home.name}</Title>
      <div className="su-row">
        <button className="su-btn" onClick={refresh}><RefreshCw size={16} aria-hidden="true"/>Refresh</button>
        {installing && <Link className="su-link" to="/suite-installations">View installation jobs</Link>}
        {!detached && !installing && <button className="su-btn su-primary" onClick={() => setParams({ view: 'review' })}>
          Review connections <ChevronRight size={16} aria-hidden="true"/>
        </button>}
      </div>
      <div className="su-row su-health" role="status">
        <Tag value={state.label}/><span>{state.action}</span>
      </div>
    </div>
    {detached ? <Note>The suite has been detached. Your apps and records are retained.
      {available.includes('resume') && <div><Link className="su-link" to="?change=resume">Resume suite</Link></div>}
    </Note> : <>
      <section aria-label="Business overview" className="su-tiles">
        {home.tiles.map(tile => <div className="su-panel" key={tile.label}>
          <div className="su-sub">{tile.label}</div><h2>{tile.value ?? 'Unavailable'}</h2>
          {tile.scope && <p className="su-sub">{tile.scope}</p>}
        </div>)}
      </section>
      <div className="su-columns">
        <div className="su-stack">
          <section data-bot-showcase="suite-installed-apps" className="su-panel su-stack">
            <div className="su-row su-spread">
              <h2><Boxes size={18}/>Your apps</h2>
              <span className="su-sub">{home.apps.length} available</span>
            </div>
            {!installing && lead?.appId && home.firstTask && <div className="su-note su-task">
              <span className="su-eyebrow">First task</span>
              <strong>{home.firstTask}</strong>
            </div>}
            {!installing && (!home.apps.length || home.connections.some(r => r.reason === 'access_required')) &&
              <Note>Access required for one or more apps. Check your role and site with the business owner.</Note>}
            <div className="su-list su-shortcuts">
              {[...home.apps].sort((a, b) => Number(b.id === home.home) - Number(a.id === home.home)).map(app => app.appId
                ? <div className="su-item" key={app.id}>
                  <div>
                    <Link to={openApp(app)} className="su-link" data-suite-app={app.id}>
                      {app.name} <ArrowUpRight size={17} aria-hidden="true"/>
                    </Link>
                    <span className="su-sub">{app.action === 'reuse' ? 'Reused' : 'Installed'} · {app.version}</span>
                  </div>
                  {app.launchSlug && <Link className="su-link" to={softnWorkspacePath(app.appId)}
                    title={'Manage ' + app.name}>Manage</Link>}
                </div> : <div className="su-item" key={app.id}>{app.name} · Access required</div>)}
            </div>
          </section>
          {!!upcoming.length && <section className="su-panel su-stack">
            <h2><CalendarDays size={18}/>Coming up</h2>
            <div className="su-list">{upcoming.map((item, i) => {
              const app = home.apps.find(a => a.appId === item.appId)!;
              return <Link key={i} to={openApp(app)} className="su-item">
                <span><strong>{item.label}</strong><span className="su-sub">{app.name}</span></span>
                <time dateTime={item.date}>{item.date}</time>
              </Link>;
            })}</div>
          </section>}
          {!installing && <Connections home={home}/>}
        </div>
        <aside className="su-stack">
          <section data-bot-showcase="suite-manage" className="su-panel su-stack">
            <h2><Settings2 size={18}/>Manage suite</h2>
            {installing ? <p>Wait for the current job to finish before changing this suite.</p> : available.length
              ? <p className="su-sub">Preview changes to apps and permissions before confirming.</p>
              : <p>Installation changes are paused on this server.</p>}
            <div className="su-list">
              {available.map(option => <Link className="su-item" key={option} to={'?change=' + option}>
                {option === 'update' ? 'Change workflows' : human(option) + ' suite'} <ChevronRight size={16} aria-hidden="true"/>
              </Link>)}
              <Link className="su-item" to="?history=1">Previous changes <Clock3 size={16}/></Link>
            </div>
          </section>
          {!!home.recent?.length && <section className="su-panel su-stack">
            <h2><Clock3 size={18}/>Recent activity</h2>
            <ul className="su-list">{home.recent.map(item => <li className="su-line" key={item.id}>
              {home.connections.find(route => route.id === item.id)?.purpose ?? 'Connection activity'}
              <span className="su-sub">{new Date(item.time * 1000).toLocaleString()}</span>
            </li>)}</ul>
          </section>}
          {available.includes('update') && <Extensions home={home}/>}
          <section data-bot-showcase="suite-aokie" className="su-panel su-stack">
            <h2>Aokie <Tag value="Optional"/></h2>
            <ReceptionistReadiness apps={home.apps}/>
            <p className="su-sub">Each receptionist needs a supported app and separate approval. Your suite works without phone hardware or AI.</p>
            <Link className="su-link" to="/aokie">Receptionist setup guide <ArrowUpRight size={16} aria-hidden="true"/></Link>
          </section>
        </aside>
      </div>
    </>}
  </>;
}
