import { useEffect, useRef, useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { ArrowUpRight, Check, ChevronRight, CircleAlert, RefreshCw } from 'lucide-react';
import { api } from '../../lib/api';
import { softnWorkspacePath } from '../../lib/hostedAppPaths';
import { human, planError, type Change, type SuiteHome as Installation, type SuiteJob } from '../../lib/suites';
import { useAppStore } from '../../stores/appStore';
import { Load, Note, Tag, Title } from './Shared';
import { setupKind } from './setup/entry';
import SuiteSetup from '../../pages/apps/SuiteSetup';
import { SuiteBuilder } from './SuiteBuilder';
import { ReceptionistReadiness } from './ReceptionistReadiness';
import { ConnectionReview } from './ConnectionReview';

const ongoing = ['queued', 'running', 'retry_wait'];
const successful = ['succeeded', 'setup_required'];

export function SuiteProgress({ id }: { id: string }) {
  const [job, setJob] = useState<SuiteJob>();
  const [poll, setPoll] = useState(0);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const navigate = useNavigate();
  const sequence = useRef(0);
  useEffect(() => {
    let timer: number;
    let wait = 800;
    let currentPage = true;
    const run = ++sequence.current;
    async function update() {
      const result = await api.suiteJob(id);
      if (!currentPage || run !== sequence.current) return;
      if (!result.data) { setError(planError(result.status, result.code)); return; }
      const current = result.data;
      setJob(current);
      if (successful.includes(current.state) && current.installationId) {
        void useAppStore.getState().fetchApps();
        navigate('/suite-installations/' + encodeURIComponent(current.installationId), { replace: true });
      } else if (ongoing.includes(current.state)) {
        timer = window.setTimeout(update, wait);
        wait = Math.min(8000, Math.round(wait * 1.6));
      }
    }
    if (!busy) void update();
    return () => { currentPage = false; window.clearTimeout(timer); };
  }, [id, navigate, poll, busy]);
  async function manage(action: 'retry' | 'cancel') {
    sequence.current++;
    setBusy(true);
    setError('');
    const result = await api.suiteJob(id, action);
    if (result.error) setError(planError(result.status, result.code));
    setBusy(false);
  }
  return <>
    <Title eyebrow="Suite installation" text="You can leave this page and return from Business suites. Completed work is kept.">
      {job?.name || 'Installation progress'}
    </Title>
    <section className="su-panel su-stack">
      <div role="status" aria-live="polite" className="su-row su-spread">
        {job && <><Tag value={job.state}/><strong>{job.completed} of {job.total} steps</strong></>}
        {!job && !error && 'Loading progress…'}
      </div>
      {error && <p role="alert">{error}</p>}
      {job && <>
        <progress aria-label="Installation steps" value={job.completed} max={Math.max(1, job.total)}/>
        {job.reason && <Note>{human(job.reason)}</Note>}
        <ol className="su-list">{job.steps?.map(step => <li className="su-item" key={step.key}>
          <span>{human(step.key)}
            {step.appId && <span className="su-sub">{step.created ? 'Installed' : 'Reused'} · {step.version}</span>}
            {step.reason && <span className="su-sub">{human(step.reason)}</span>}</span>
          <Tag value={step.state}/>
        </li>)}</ol>
      </>}
      <div className="su-row">
        <button className="su-btn" disabled={busy} onClick={() => { setError(''); setPoll(value => value + 1); }}>Check progress</button>
        {job && ['failed', 'needs_attention', 'retry_wait'].includes(job.state) &&
          <button className="su-btn" disabled={busy} onClick={() => void manage('retry')}>Retry incomplete steps</button>}
        {job && [...ongoing, 'needs_attention'].includes(job.state) &&
          <button className="su-btn" disabled={busy} onClick={() => void manage('cancel')}>Stop after current step</button>}
      </div>
    </section>
  </>;
}

function Home({ home, refresh }: { home: Installation; refresh: () => void }) {
  const [params, setParams] = useSearchParams();
  const action = params.get('change');
  const detached = home.state === 'detached';
  const paused = home.state === 'paused';
  const installing = home.state === 'installing';
  const showReview = params.get('view') === 'review' && !detached && !installing;
  const available: Change[] = !home.installEnabled || installing ? [] : detached ? ['resume'] : paused ? ['resume', 'detach'] : ['update', 'repair', 'pause', 'detach'];
  const canChange = available.find(item => item === action);
  if (canChange) return <Load fetch={() => api.suiteDetail(home.slug)}>
    {detail => <SuiteBuilder detail={detail} signedIn member home={home} action={canChange}/>}
  </Load>;
  const setupId = params.get('setup');
  if (setupId !== null) {
    const review = '/suite-installations/' + encodeURIComponent(home.installationId) + '?view=review';
    const route = home.connections.find(item => item.id === setupId);
    const kind = route && setupKind(home.state, route);
    if (!kind) return <Note>
      This setup is unavailable. <Link className="su-link" to={review}>Back to suite</Link>
    </Note>;
    return <SuiteSetup suite={home.installationId} route={setupId} back={review + '&focus=' + setupId} withdrawOnly={kind === 'withdraw'}/>;
  }
  if (showReview) return <ConnectionReview home={home} refresh={refresh} />;
  const status = installing ? 'Installation in progress' : detached ? 'Suite detached' : paused ? 'Suite paused'
    : home.fullyConnected ? 'Fully connected' : 'Apps installed · setup remaining';
  return <>
    <Title eyebrow={home.businessName + ' · ' + home.siteId} text={status}>{home.name}</Title>
    <div className="su-row su-spread">
      <button className="su-btn" onClick={refresh}><RefreshCw size={16} aria-hidden="true"/>Refresh</button>
      {installing && <Link className="su-link" to="/suites">View installation jobs</Link>}
      {!detached && !installing && <button className="su-btn su-primary" onClick={() => setParams({ view: 'review' })}>
        Review connections <ChevronRight size={16} aria-hidden="true"/>
      </button>}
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
        <section className="su-stack">
          <div className="su-panel su-stack">
            <div className="su-eyebrow">First task</div>
            <h2>{home.firstTask}</h2>
            {!installing && (!home.apps.length || home.connections.some(r => r.reason === 'access_required')) &&
              <Note>Access required for one or more apps. Check your role and site with the business owner.</Note>}
            <div className="su-list">
              {[...home.apps].sort((a, b) => Number(b.id === home.home) - Number(a.id === home.home)).map(app => <div className="su-item" key={app.id}>
                {app.appId ? <Link to={softnWorkspacePath(app.appId)} className="su-link">
                  {app.name} <ArrowUpRight size={16} aria-hidden="true"/>
                </Link> : <span>{app.name} · Access required</span>}
                <span className="su-sub">{app.action === 'reuse' ? 'Reused' : 'Installed'} · {app.version}</span>
              </div>)}
            </div>
          </div>
          <section className="su-panel su-stack">
            <h2>{home.fullyConnected ? <Check size={18}/> : <CircleAlert size={18}/>} Connection health</h2>
            <div className="su-row">
              <span>Pending reviews · {home.pendingReviews ?? 'Unavailable'}</span>
              <span>Failed deliveries · {home.failedDeliveries ?? 'Unavailable'}</span>
            </div>
            {!!home.recent?.length && <details><summary>Recent activity</summary>
              {home.recent.map(item => <p className="su-sub" key={item.id}>
                {home.connections.find(route => route.id === item.id)?.purpose ?? item.id} · {new Date(item.time * 1000).toLocaleString()}
              </p>)}
            </details>}
            <div className="su-list">{home.connections.map(route => <div key={route.id} className="su-item">
              <span>{route.purpose}
                {(route.workflow === 'review' || route.id === 'X002') && <span className="su-sub">Inbox review only</span>}
                {route.partial && route.workflow !== 'review' && route.id !== 'X002' && <span className="su-sub">{route.id === 'C041' ? 'Project revision only' : 'Limited lookup'}</span>}
                {route.reason && <span className="su-sub">{human(route.reason)}</span>}</span>
              <Tag value={route.state}/>
            </div>)}</div>
          </section>
        </section>
        <aside className="su-stack">
          <section className="su-panel su-stack">
            <h2>Manage suite</h2>
            {installing ? <p>Wait for the current job to finish before changing this suite.</p> : available.length ? <p>Preview the effect on installed apps and permissions before you confirm a change.</p>
              : <p>Installation changes are paused on this server.</p>}
            <div className="su-list">{available.map(option => <Link className="su-item" key={option} to={'?change=' + option}>
              {option === 'update' ? 'Change workflows' : human(option) + ' suite'} <ChevronRight size={16} aria-hidden="true"/>
            </Link>)}</div>
          </section>
          <section className="su-panel su-stack">
            <h2>Aokie <Tag value="Optional"/></h2>
            <ReceptionistReadiness apps={home.apps}/>
            <p>No calls or messages are enabled by this suite. Each receptionist requires a supported app and separate approval.</p>
            <Link className="su-link" to="/aokie">Receptionist setup guide <ArrowUpRight size={16} aria-hidden="true"/></Link>
          </section>
        </aside>
      </div>
    </>}
  </>;
}

export function SuiteHome({ id }: { id: string }) {
  return <Load label="suite home" fetch={() => api.suiteHome(id)}>
    {(home, refresh) => <Home home={home} refresh={refresh}/>}
  </Load>;
}
