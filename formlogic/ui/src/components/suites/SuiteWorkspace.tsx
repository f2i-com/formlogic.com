import { useEffect, useRef, useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { api } from '../../lib/api';
import { stepName, forgetConfirmation, complete } from './installation';
import { Dashboard } from './Dashboard';
import { History } from './History';
import { human, planError, type Change, type SuiteHome as Installation, type SuiteJob } from '../../lib/suites';
import { useAppStore } from '../../stores/appStore';
import { Load, Note, Tag, Title } from './Shared';
import { homeSetup } from './setup/entry';
import SuiteSetup from '../../pages/apps/SuiteSetup';
import { SuiteBuilder } from './SuiteBuilder';
import { ConnectionReview } from './ConnectionReview';

const ongoing = ['queued', 'running', 'retry_wait'];

export function SuiteProgress({ id }: { id: string }) {
  const [params] = useSearchParams();
  const history = params.get('history') === '1';
  const [job, setJob] = useState<SuiteJob>();
  const [poll, setPoll] = useState(0);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const navigate = useNavigate();
  const sequence = useRef(0);
  useEffect(() => {
    let timer: number;
    let wait = 800;
    let retries = 0;
    let currentPage = true;
    const run = ++sequence.current;
    async function update() {
      const result = await api.suiteJob(id);
      if (!currentPage || run !== sequence.current) return;
      if (!result.data) {
        const transient = !result.status || result.status >= 500 || result.status === 429 || result.status === 408;
        if (transient && ++retries <= 5) {
          setError('Unable to check progress. Reconnecting automatically…');
          timer = window.setTimeout(update, Math.min(12000, 800 * 2 ** retries));
        } else setError(planError(result.status, result.code));
        return;
      }
      if (retries) setError('');
      retries = 0;
      const current = result.data;
      setJob(current);
      if (current.planId) forgetConfirmation(current.planId);
      if (!history && complete(current) && current.installationId) {
        void useAppStore.getState().fetchApps();
        navigate('/suite-installations/' + encodeURIComponent(current.installationId), { replace: true });
      } else if (ongoing.includes(current.state)) {
        timer = window.setTimeout(update, wait);
        wait = Math.min(8000, Math.round(wait * 1.6));
      }
    }
    if (!busy) void update();
    return () => { currentPage = false; window.clearTimeout(timer); };
  }, [history, id, navigate, poll, busy]);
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
    <section data-bot-showcase="suite-progress" className="su-panel su-stack">
      <div role="status" aria-live="polite" className="su-row su-spread">
        {job && <><Tag value={job.state}/><strong>{job.completed} of {job.total} steps</strong></>}
        {!job && !error && 'Loading progress…'}
      </div>
      {job?.installationId && (complete(job) || job.state === 'cancelled') &&
        <Link to={'/suite-installations/' + encodeURIComponent(job.installationId)} className="su-link">Open suite home</Link>}
      {job?.state === 'cancelled' && <Note>Installation stopped. Any apps already created and their records have been kept.
        <div><Link className="su-link" to={'/suites/' + job.slug}>Review a fresh plan</Link></div>
      </Note>}
      {job?.cancelRequested && job.state !== 'cancelled' && <Note>Stopping after the current step. Existing records will be kept.</Note>}
      {error && <p role="alert">{error}</p>}
      {job && <>
        <progress aria-label="Installation steps" value={job.completed} max={Math.max(1, job.total)}/>
        {job.reason && <Note>{human(job.reason)}</Note>}
        <ol className="su-list">{job.steps?.map(step => <li className="su-item" key={step.key}>
          <span>{stepName(step.key, step.name)}
            {step.appId && <span className="su-sub">{step.created ? 'Installed' : 'Reused'} · {step.version}</span>}
            {step.reason && <span className="su-sub">{human(step.reason)}</span>}</span>
          <Tag value={step.state}/>
        </li>)}</ol>
      </>}
      <div className="su-row">
        <button className="su-btn" disabled={busy} onClick={() => { setError(''); setPoll(value => value + 1); }}>Check progress</button>
        {job && !job.cancelRequested && ['failed', 'needs_attention', 'retry_wait'].includes(job.state) &&
          <button className="su-btn" disabled={busy} onClick={() => void manage('retry')}>Retry incomplete steps</button>}
        {job && !job.cancelRequested && [...ongoing, 'needs_attention', 'failed'].includes(job.state) &&
          <button className="su-btn" disabled={busy} onClick={() => void manage('cancel')}>Stop after current step</button>}
      </div>
    </section>
  </>;
}

function Home({ home, refresh }: { home: Installation; refresh: () => void }) {
  const [params] = useSearchParams();
  const action = params.get('change');
  const detached = home.state === 'detached';
  const paused = home.state === 'paused';
  const installing = home.state === 'installing';
  const showReview = params.get('view') === 'review' && !detached && !installing;
  if (params.has('history') || params.has('restore')) return <History home={home} restore={params.get('restore') ?? undefined}/>;
  const available: Change[] = !home.installEnabled || installing ? [] : detached ? ['resume'] : paused ? ['resume', 'detach']
    : home.rolloutAllowed === false ? ['pause', 'detach'] : ['update', 'upgrade', 'repair', 'pause', 'detach'];
  const canChange = available.find(item => item === action);
  if (canChange) return <Load key={canChange + ':' + params.get('add')} fetch={() => api.suiteDetail(home.slug)}>
    {detail => <SuiteBuilder detail={detail} signedIn member home={home} action={canChange}/>}
  </Load>;
  const setupId = params.get('setup');
  if (setupId !== null) {
    const review = '/suite-installations/' + encodeURIComponent(home.installationId) + '?view=review';
    const route = home.connections.find(item => item.id === setupId);
    const kind = route && homeSetup(home, route);
    if (!kind) return <Note>
      This setup is unavailable. <Link className="su-link" to={review}>Back to suite</Link>
    </Note>;
    const pair = [route?.sourceId, route?.destinationId];
    const memberships = pair.every((id): id is string => !!id && home.apps.some(app => app.appId === id)) ? pair : [];
    return <SuiteSetup suite={home.installationId} route={setupId} back={review + '&focus=' + setupId}
      withdrawOnly={kind === 'withdraw'} historyOnly={kind === 'withdraw' && route?.withdrawEnabled}
      memberships={memberships}/>;
  }
  if (showReview) return <ConnectionReview home={home} refresh={refresh} />;
  return <Dashboard home={home} available={available} refresh={refresh}/>;
}

export function SuiteHome({ id }: { id: string }) {
  return <Load label="suite home" fetch={() => api.suiteHome(id)}>
    {(home, refresh) => <Home home={home} refresh={refresh}/>}
  </Load>;
}
