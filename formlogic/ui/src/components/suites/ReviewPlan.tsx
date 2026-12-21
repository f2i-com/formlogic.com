import { useEffect, useRef, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { RefreshCw, ShieldCheck } from 'lucide-react';
import { api } from '../../lib/api';
import { currentSessionGeneration, isSessionGenerationCurrent } from '../../lib/sessionGeneration';
import { human, planError, type Change, type PlanInput, type SuiteHome, type SuitePlan } from '../../lib/suites';
import { forgetConfirmation, rememberConfirmation } from './installation';
import { Note, Scope, Tag } from './Shared';

const actions: Record<Change, string> = {
  rollback: 'Restore selection', upgrade: 'Upgrade suite',
  pause: 'Pause suite', resume: 'Resume suite', repair: 'Repair suite', update: 'Apply changes', detach: 'Detach suite',
};

function appDiff(previous: SuiteHome | SuitePlan, plan: SuitePlan) {
  const changes: string[] = [];
  for (const app of plan.apps) {
    const old = previous.apps.find(row => row.id === app.id);
    if (!old) changes.push('Add ' + app.name);
    else if (old.version !== app.version) changes.push(app.name + ' · ' + old.version + ' → ' + app.version);
    else if (old.appId !== app.appId) changes.push('Change installation · ' + app.name);
  }
  for (const app of previous.apps) {
    if (!plan.apps.some(row => row.id === app.id)) changes.push('Detach ' + app.name + ' · keep its records');
  }
  for (const route of previous.connections) {
    const next = plan.connections.find(row => row.id === route.id);
    if (!next) changes.push('Remove connection · ' + route.purpose);
    else if (next.state !== route.state || JSON.stringify(next.fields) !== JSON.stringify(route.fields)) {
      changes.push(route.purpose + ' · ' + human(route.state) + ' → ' + human(next.state) + ' · check fields');
    }
  }
  for (const route of plan.connections) {
    if (!previous.connections.some(row => row.id === route.id)) changes.push('Prepare ' + route.purpose);
  }
  if ('charges' in previous && previous.charges !== plan.charges) changes.push('Price changed. Review the new total.');
  return changes;
}

export function ReviewPlan({ input, home, action, bind }: {
  input: PlanInput; home?: SuiteHome; action?: Change; bind?: (id: string, value: string) => void;
}) {
  const [plan, setPlan] = useState<SuitePlan>();
  const [error, setError] = useState('');
  const [pending, setPending] = useState(false);
  const [uncertain, setUncertain] = useState(false);
  const [refresh, setRefresh] = useState(0);
  const [expired, setExpired] = useState(false);
  const [previous, setPrevious] = useState<SuitePlan>();
  const [confirmed, setConfirmed] = useState(false);
  const navigate = useNavigate();
  const held = useRef(false);
  const mounted = useRef(false);
  useEffect(() => {
    mounted.current = true;
    return () => { mounted.current = false; };
  }, []);
  const request = JSON.stringify(input);
  const installationId = home?.installationId;
  useEffect(() => {
    let active = true;
    // Planner requests are immutable and short-lived. Coalesce rapid selection changes.
    const timeout = window.setTimeout(async () => {
      const payload = JSON.parse(request) as PlanInput;
      const result = await api.suitePlan(payload, installationId);
      if (!active) return;
      if (!result.data) setError(planError(result.status, result.code));
      else setPlan(result.data);
    }, 230);
    return () => { active = false; window.clearTimeout(timeout); };
  }, [request, installationId, refresh]);
  useEffect(() => {
    if (!plan) return;
    const timer = window.setTimeout(() => setExpired(true), Math.max(0, plan.expiresAt * 1000 - Date.now()));
    return () => window.clearTimeout(timer);
  }, [plan]);
  function recheck() {
    if (plan) setPrevious(plan);
    setPlan(undefined);
    setUncertain(false);
    setError('');
    setConfirmed(false);
    setExpired(false);
    setRefresh(value => value + 1);
  }
  async function submit(reviewed: SuitePlan) {
    if (held.current) return;
    if (Date.now() >= reviewed.expiresAt * 1000) { setExpired(true); return; }
    held.current = true;
    setPending(true);
    setError('');
    const generation = currentSessionGeneration();
    rememberConfirmation(reviewed.planId);
    const result = await api.installSuite(reviewed);
    if (!mounted.current || !isSessionGenerationCurrent(generation)) return;
    const unknown = !result.data?.jobId && (!result.status || result.status >= 500 || result.status === 408);
    // Errors after submission may hide a successful response. Look up the
    // server's receipt first. Retrying the same plan reuses its original key.
    const context = unknown ? await api.suiteContext() : undefined;
    if (!mounted.current || !isSessionGenerationCurrent(generation)) return;
    const jobId = result.data?.jobId || context?.data?.jobs.find(job => job.planId === reviewed.planId)?.jobId;
    if (!unknown || jobId) forgetConfirmation(reviewed.planId);
    if (jobId) {
      navigate('/suite-jobs/' + encodeURIComponent(jobId));
      return;
    }
    held.current = false;
    setPending(false);
    if (result.status === 409 || result.status === 410) setExpired(true);
    setUncertain(unknown);
    setError(unknown ? 'We couldn’t confirm the result. Check installation history or retry this same confirmation.' :
      planError(result.status, result.code));
  }
  const retry = <button type="button" className="su-link" onClick={recheck} disabled={pending}>
    <RefreshCw aria-hidden="true" size={15}/>Refresh plan
  </button>;
  if (!plan) return error ? <Note><p role="alert">{error}</p>{retry}</Note> : <p role="status">Checking compatibility and costs…</p>;
  const blocked = plan.connections.filter(route => route.state === 'blocked').length;
  const reviews = plan.connections.filter(route => route.reviewOnly && route.state !== 'blocked');
  const changed = previous ?? home;
  const changes = changed && appDiff(changed, plan);
  const confirm = action === 'detach' || action === 'pause' || action === 'resume' || action === 'rollback';
  const eligible = plan.canInstallApps && plan.charges === 0 && !plan.blockers.length && !expired &&
    !plan.apps.some(app => ['choose', 'blocked'].includes(app.action)) && (!confirm || confirmed);
  return <>
    <section className="su-panel su-stack">
      <h2><ShieldCheck size={18} aria-hidden="true"/>Review plan</h2>
      <div role="status">
        <div className="su-row su-spread"><strong>{plan.apps.length} apps</strong>
          <Tag value={plan.charges === 0 && !plan.blockers.includes('paid_dependency') ? 'Free' : 'Checkout required'}/>
        </div>
        <strong>{plan.apps.filter(app => app.action === 'create').length} new · {plan.apps.filter(app => app.action === 'reuse').length} reused</strong>
        <p className="su-sub">{plan.connections.length} connections · {blocked} blocked</p>
      </div>
      {action === 'upgrade' && <Note>Review the versions and permissions below. A new copy starts empty. Existing records stay in the original app.</Note>}
      {!!reviews.length && <details className="su-note"><summary>Inbox review only · {reviews.length}</summary>
        <p>Each request requires a separate decision. Installing this suite cannot perform the underlying actions.</p>
        <ul className="su-bullets">{reviews.map(route => <li key={route.id}>{route.purpose}</li>)}</ul>
      </details>}
      {previous && !changes?.length && <Note>The current plan has the same apps, connection states and cost. Check access and limits again.</Note>}
      {!!changes?.length && <Note><strong>What changes</strong><ul className="su-bullets">{changes.map((text, i) => <li key={i}>{text}</li>)}</ul></Note>}
      <div className="su-list">{plan.apps.map(app => <div className="su-line" key={app.id}>
        <div className="su-row su-spread"><strong>{app.name}</strong><Tag value={app.action}/></div>
        <span className="su-sub">{app.version ? 'Version ' + app.version : 'Version unavailable'}{app.reason && ' · ' + human(app.reason)}</span>
        {!!app.matches?.length && bind && <label>Choose the {app.name} installation
          <span className="su-sub">Reusing a copy links it to this business and site. A separate copy starts empty and leaves existing records untouched.</span>
          <select className="su-field" value={input.bindings?.[app.id] ?? app.appId ?? ''} onChange={e => bind(app.id, e.target.value)} disabled={pending}>
            <option value="" disabled>Choose an exact match</option>
            {app.matches.map(item => <option key={item.appId} value={item.appId} disabled={!item.compatible}>
              {item.name} · {item.version} · {item.appId}{item.compatible ? '' : ' · incompatible'}
            </option>)}
            <option value="new">Install a separate copy</option>
          </select>
        </label>}
      </div>)}</div>
      <details>
        <summary>Connection availability</summary>
        {plan.connections.map(route => <Scope key={route.id} route={route} apps={plan.apps}/>)}
      </details>
      {!!Object.keys(plan.limits ?? {}).length && <details><summary>Workspace limits</summary>
        <dl className="su-facts">
        {Object.entries(plan.limits ?? {}).map(([key, value]) => <div key={key} className="su-pair">
          <dt>{human(key)}</dt><dd>{value == null ? 'Unavailable' : typeof value === 'boolean' ? value ? 'Yes' : 'No' : String(value)}</dd>
        </div>)}
        </dl>
      </details>}
      {plan.firstTask && !confirm && <p><strong>First task</strong> · {plan.firstTask}</p>}
      {!!plan.blockers.length && <div role="alert" className="su-note">
        {action === 'rollback' && <p>Check app compatibility and permissions before attempting a restore.</p>}
        <strong>Resolve before continuing</strong>
        {plan.blockers.map((message, i) => <p key={i}>{human(message)}</p>)}
      </div>}
      {!!plan.warnings.length && <Note>{plan.warnings.map((warning, i) => <p key={i}>{human(warning)}</p>)}</Note>}
      {confirm ? <label className="su-check"><input type="checkbox" checked={confirmed} onChange={e => setConfirmed(e.target.checked)}/>
        {action === 'rollback' ? 'Restore this earlier selection. Keep existing app records and review affected permissions again.'
          : action === 'detach' ? 'Detach this suite and keep all apps and records. Shared connections may still be in use.'
          : action === 'pause' ? 'Pause this suite. Other consumers may still use shared connections.'
          : 'Resume suite setup. Revoked permissions need new approval.'}
      </label> : <p className="su-sub">Apps keep their own data. Nothing is shared until approved.
        {plan.requiresSetup && ' Setup will remain after installation.'}</p>}
      {error && <div><p role="alert">{error}</p><Link className="su-link" to="/suite-installations">Check installation history</Link></div>}
      <div className="su-row su-spread">
        <span className="su-sub">{expired ? 'Plan needs review' : 'Valid until ' + new Date(plan.expiresAt * 1000).toLocaleTimeString()}</span>
        {retry}
      </div>
    </section>
    <div className="su-action">
      <button className="su-btn su-primary" disabled={pending || !eligible} aria-busy={pending} onClick={() => void submit(plan)}>
        {pending ? 'Submitting…' : uncertain ? 'Retry same confirmation' : action ? actions[action] : 'Install suite'}
      </button>
    </div>
  </>;
}
