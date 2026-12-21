import { Fragment, useEffect, useRef, useState, useSyncExternalStore } from 'react';
import { Link, useParams } from 'react-router-dom';
import { Note, Title } from '../../components/suites/Shared';
import { api } from '../../lib/api';
import { currentSessionGeneration, subscribeSessionGeneration } from '../../lib/sessionGeneration';
import { human } from '../../lib/suites';
import { validReceipt, type HandoffReceipt, type Outcome } from '../../lib/suiteHandoffs';
import { useAuthStore } from '../../stores/authStore';
import { useFormStore } from '../../stores/formStore';
import '../../styles/suites.css';

const labels: Record<HandoffReceipt['status'], string> = {
  lookup: 'Read only', pending: 'Awaiting your review', reviewed: 'Review recorded', rejected: 'Declined',
};

function fieldName(key: string) {
  if (key === 'amount_minor') return 'Amount in minor units';
  if (key === 'duration_min') return 'Duration in minutes';
  return human(key.replace(/_ref$/, '_reference'));
}

function Receipt({ id, session, retry }: { id: string; session: number; retry: () => void }) {
  const [receipt, setReceipt] = useState<HandoffReceipt | null>();
  const [checked, setChecked] = useState(false);
  const [declining, setDeclining] = useState(false);
  const [sending, setSending] = useState(false);
  const submitted = useRef(false);

  useEffect(() => {
    let active = true;
    void api.suiteHandoff({ operation: 'inspect', id }).then(({ data }) => {
      if (active && session === currentSessionGeneration()) setReceipt(validReceipt(data) ? data : null);
    }).catch(() => { if (active) setReceipt(null); });
    return () => { active = false; };
  }, [id, session]);

  if (receipt === undefined) return <p role="status" className="su-note">Checking access…</p>;
  if (!receipt) return <section className="su-panel su-stack">
    <p role="alert">This handoff is unavailable. The link may have expired, the records may have changed or you may need to sign in with the assigned account.</p>
    <p>Check the current status before making another decision.</p>
    <div><button type="button" className="su-btn" onClick={retry}>Check again</button></div>
  </section>;

  async function decide(operation: Outcome) {
    if (!receipt?.confirm || receipt.status !== 'pending' || submitted.current ||
        session !== currentSessionGeneration() || (operation === 'reviewed' ? !checked || declining : !declining)) return;
    submitted.current = true;
    setSending(true);
    try {
      const { data } = await api.suiteHandoff({ operation, id, confirm: receipt.confirm, manual: true });
      if (session !== currentSessionGeneration()) return;
      setReceipt(validReceipt(data) && data.status === operation && data.route === receipt.route &&
        data.digest === receipt.digest ? data : null);
    } catch {
      setReceipt(null);
    } finally {
      setSending(false);
    }
  }

  const pending = receipt.status === 'pending';
  const financial = pending && !!receipt.evidence;
  const entries = Object.entries(receipt.fields);
  return <section className="su-panel su-stack [overflow-wrap:anywhere]" data-bot-showcase="suite-handoff" aria-busy={sending}>
    <div className="su-row">
      <span className="su-tag" role="status">{sending ? 'Saving your decision…' : labels[receipt.status]}</span>
      <span className="su-sub">{receipt.route}</span>
    </div>
    <h2>{receipt.purpose}</h2>
    {financial && <Note>Check the original evidence and accounting period independently. Financial details are visible only after you record your review.</Note>}
    {entries.length > 0 && <p className="su-sub">References identify records for this handoff only. Compare them with the corresponding references supplied for your review.</p>}
    <dl className="su-facts">
      {financial && <><dt>Evidence reference</dt><dd>{receipt.evidence}</dd>
        <dt>Accounting period</dt><dd>{receipt.period}</dd></>}
      {entries.map(([name, value]) => <Fragment key={name}>
        <dt>{fieldName(name)}</dt><dd className={name.endsWith('_ref') ? 'font-mono text-xs' : ''}>{value}</dd>
      </Fragment>)}
      {receipt.digest && <><dt>Record digest</dt><dd className="font-mono text-xs">{receipt.digest}</dd></>}
    </dl>
    {receipt.status === 'lookup' ? <Note>This lookup grants no qualifications or assignments.</Note> :
      <Note>Recording a decision here leaves the original business records unchanged.</Note>}
    {pending && (declining ? <>
      <p>Decline this handoff? Your decision is final.</p>
      <div className="su-row">
        <button type="button" className="su-btn" disabled={sending} onClick={() => setDeclining(false)}>Cancel</button>
        <button type="button" className="su-btn" disabled={sending} onClick={() => void decide('rejected')}>Confirm decline</button>
      </div>
    </> : <>
      <label className="su-check">
        <input type="checkbox" checked={checked} disabled={sending} onChange={event => setChecked(event.target.checked)} />
        {financial
          ? 'I independently checked the original evidence, the open period and the record digest, and ruled out duplicate entries.'
          : 'I independently checked the supporting records and verified this handoff.'}
      </label>
      <div className="su-row">
        <button type="button" className="su-btn su-primary" disabled={sending || !checked}
          onClick={() => void decide('reviewed')}>Record review</button>
        <button type="button" className="su-btn" disabled={sending}
          onClick={() => { setChecked(false); setDeclining(true); }}>Decline</button>
      </div>
    </>)}
  </section>;
}

export default function SuiteHandoff() {
  const { id } = useParams();
  const user = useAuthStore(state => state.user);
  const storage = useFormStore(state => state.storageMode);
  const session = useSyncExternalStore(subscribeSessionGeneration, currentSessionGeneration, currentSessionGeneration);
  const [attempt, setAttempt] = useState(0);
  return <main className="min-w-0 overflow-y-auto px-4 pt-4 pb-28 sm:px-8 sm:py-6">
    <div className="su mx-auto max-w-3xl">
      <Link className="su-link" to="/apps">My apps</Link>
      <Title eyebrow="Assigned to you">Private handoff</Title>
      {!user || user.isDemo || storage !== 'api'
        ? <Note>Use your assigned account and server storage to open this handoff.</Note>
        : !id || !/^[0-9a-f]{32}$/.test(id)
          ? <Note>This link is invalid. Ask the owner for a current handoff link.</Note>
          : <Receipt key={JSON.stringify([id, user.id, session, attempt])} id={id} session={session}
              retry={() => setAttempt(value => value + 1)}/>}
    </div>
  </main>;
}
