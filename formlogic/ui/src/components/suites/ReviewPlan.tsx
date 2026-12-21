import { useEffect, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { RefreshCw, ShieldCheck } from 'lucide-react';
import { api } from '../../lib/api';
import { currentSessionGeneration, isSessionGenerationCurrent } from '../../lib/sessionGeneration';
import { human, planError, type Change, type PlanInput, type SuiteHome, type SuitePlan } from '../../lib/suites';
import { Note, Scope, Tag } from './Shared';

const actions: Record<Change, string> = {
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
  input: PlanInput; home?: SuiteHome; action?: Change; bind: (id: string, value: string) => void;
}) {
  const [plan, setPlan] = useState<SuitePlan>();
  const [error, setError] = useState('');
  const [pending, setPending] = useState(false);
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
      const result = await api.suitePlan(JSON.parse(request), installationId);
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
    const result = await api.installSuite(reviewed);
    if (!mounted.current || !isSessionGenerationCurrent(generation)) return;
    if (result.data?.jobId) {
      navigate('/suite-jobs/' + encodeURIComponent(result.data.jobId));
      return;
    }
    held.current = false;
    setPending(false);
    if (result.status === 409 || result.status === 410) setExpired(true);
    setError(planError(result.status, result.code));
  }
  const retry = <button type="button" className="su-link" onClick={recheck} disabled={pending}>
    <RefreshCw aria-hidden="true" size={15}/>Refresh plan
  </button>;
  if (!plan) return error ? <Note><p role="alert">{error}</p>{retry}</Note> : <p role="status">Checking compatibility and costs…</p>;
  const blocked = plan.connections.filter(route => route.state === 'blocked').length;
  const reviews = plan.connections.filter(route => route.reviewOnly && route.state !== 'blocked');
  const changed = previous ?? home;
  const changes = changed && appDiff(changed, plan);
  const confirm = action === 'detach' || action === 'pause' || action === 'resume';
  const eligible = plan.canInstallApps && plan.charges === 0 && !plan.blockers.length && !expired &&
    !plan.apps.some(app => ['choose', 'blocked'].includes(app.action)) && (!confirm || confirmed);
  return <>
    <section className="su-panel su-stack">
      <h2><ShieldCheck size={18} aria-hidden="true"/>Review plan</h2>
      <div role="status">
        <strong>{plan.apps.filter(app => app.action === 'create').length} new · {plan.apps.filter(app => app.action === 'reuse').length} reused</strong>
        <p className="su-sub">{plan.connections.length} connections · {blocked} blocked</p>
      </div>
      {!!reviews.length && <Note><strong>Inbox review only · {reviews.length}</strong>
        <p>Each request requires a separate decision. Installing this suite cannot perform the underlying actions.</p>
        <ul className="su-bullets">{reviews.map(route => <li key={route.id}>{route.purpose}</li>)}</ul>
      </Note>}
      {previous && !changes?.length && <Note>The current plan has the same apps, connection states and cost. Check access and limits again.</Note>}
      {!!changes?.length && <Note><strong>What changes</strong><ul className="su-bullets">{changes.map((text, i) => <li key={i}>{text}</li>)}</ul></Note>}
      <div className="su-list">{plan.apps.map(app => <div className="su-line" key={app.id}>
        <div className="su-row su-spread"><strong>{app.name}</strong><Tag value={app.action}/></div>
        <span className="su-sub">{app.version ? 'Version ' + app.version : 'Version unavailable'}{app.reason && ' · ' + human(app.reason)}</span>
        {!!app.matches?.length && <label>Choose the {app.name} installation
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
      <dl className="su-facts">
        <dt>Total cost</dt><dd>{plan.charges === 0 && !plan.blockers.includes('paid_dependency') ? 'Free' : 'Separate checkout required'}</dd>
        {Object.entries(plan.limits ?? {}).map(([key, value]) => <div key={key} className="su-pair">
          <dt>{human(key)}</dt><dd>{value == null ? 'Unavailable' : typeof value === 'boolean' ? value ? 'Yes' : 'No' : String(value)}</dd>
        </div>)}
      </dl>
      {plan.firstTask && !confirm && <p><strong>First task</strong> · {plan.firstTask}</p>}
      {!!plan.blockers.length && <div role="alert" className="su-note">
        <strong>Resolve before continuing</strong>
        {plan.blockers.map((message, i) => <p key={i}>{human(message)}</p>)}
      </div>}
      {!!plan.warnings.length && <Note>{plan.warnings.map((warning, i) => <p key={i}>{human(warning)}</p>)}</Note>}
      {confirm ? <label className="su-check"><input type="checkbox" checked={confirmed} onChange={e => setConfirmed(e.target.checked)}/>
        {action === 'detach' ? 'Detach this suite and keep all apps and records. Shared connections may still be in use.'
          : action === 'pause' ? 'Pause this suite. Other consumers may still use shared connections.'
          : 'Resume suite setup. Revoked permissions need new approval.'}
      </label> : <p className="su-sub">Apps keep their own data. Nothing is shared until approved.
        {plan.requiresSetup && ' Setup will remain after installation.'}</p>}
      {error && <p role="alert">{error}</p>}
      <div className="su-row su-spread">
        <span className="su-sub">{expired ? 'Plan needs review' : 'Valid until ' + new Date(plan.expiresAt * 1000).toLocaleTimeString()}</span>
        {retry}
      </div>
    </section>
    <div className="su-action">
      <button className="su-btn su-primary" disabled={pending || !eligible} aria-busy={pending} onClick={() => void submit(plan)}>
        {pending ? 'Submitting…' : action ? actions[action] : 'Install suite'}
      </button>
    </div>
  </>;
}
