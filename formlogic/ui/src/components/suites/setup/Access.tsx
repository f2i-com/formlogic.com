import { useRef, useState } from 'react';
import { useExpired } from './useExpired';
import { Link } from 'react-router-dom';
import { Copy, Send } from 'lucide-react';
import { currentSessionGeneration } from '../../../lib/sessionGeneration';
import { human } from '../../../lib/suites';
import { setup, type Description, type History } from './client';
import { formatTime, validHistory } from './model';

export interface Owner {
  suite: string;
  session: number;
  back: string;
  info: Description;
  refresh: () => void;
  withdrawOnly?: boolean;
  memberships?: string[];
}

function ShareLink({ address }: { address: string }) {
  const field = useRef<HTMLInputElement>(null);
  const [feedback, setFeedback] = useState('');
  return <div className="su-stack">
    <label>Private link for the assigned member
      <input className="su-field" data-testid="setup-link" ref={field} value={address} readOnly
        onFocus={event => event.currentTarget.select()}/>
    </label>
    <div className="su-row">
      <button type="button" className="su-btn" onClick={async () => {
        try {
          await navigator.clipboard.writeText(address);
          setFeedback('Private link copied.');
        } catch {
          field.current?.select();
          setFeedback('Select the link and copy it manually.');
        }
      }}><Copy size={16} aria-hidden="true"/>Copy link</button>
      <span role="status" className="su-sub">{feedback}</span>
    </div>
    <p className="su-sub">Share this privately. Only the assigned member can open the link after signing in.</p>
  </div>;
}

type AccessOwner = Pick<Owner, 'suite' | 'session' | 'refresh' | 'withdrawOnly' | 'back'> & {
  info: Pick<Description, 'kind' | 'route'>;
};

export function Access({ owner, initial }: { owner: AccessOwner; initial: History }) {
  const [item, setItem] = useState(initial);
  const [revoking, setRevoking] = useState(false);
  const [pending, setPending] = useState(false);
  const [error, setError] = useState('');
  const lock = useRef(false);
  const { suite, session, info, refresh } = owner;
  const authority = info.kind === 'authority';
  const expired = useExpired(item.expires);
  const closed = ['withdrawn', 'revoked', 'rejected', 'expired', 'stale'].includes(item.status);
  const canSend = !owner.withdrawOnly && info.kind === 'review' && item.canSend && !expired && !closed;
  const canOpen = !owner.withdrawOnly && !closed && !expired && !item.canSend && !!item.link;
  const reviewPath = '/suite-handoffs/' + item.id;
  const suitePath = '/suite-installations/' + encodeURIComponent(suite);
  async function act(operation: 'send' | 'revoke') {
    if (lock.current || currentSessionGeneration() !== session ||
        (operation === 'revoke' ? !revoking || !item.canRevoke : !canSend || item.expires * 1000 <= Date.now())) return;
    lock.current = true;
    setPending(true);
    const result = await setup(suite, { operation, route: info.route, id: item.id, manual: true });
    if (session !== currentSessionGeneration()) return;
    if (!result.data || !validHistory(result.data) || result.data.id !== item.id) {
      setError(result.error ?? 'Check the current status before trying again.');
    } else {
      setItem(result.data);
      setRevoking(false);
      lock.current = false;
    }
    setPending(false);
  }
  if (error) return <div className="su-stack">
    <p role="alert">{error}</p>
    <button className="su-link" type="button" onClick={refresh}>Refresh status</button>
  </div>;
  return <div className="su-stack" aria-busy={pending}>
    <div className="su-row su-spread">
      <strong>{item.label}</strong>
      <span role="status" className="su-tag">{human(expired && !closed ? 'expired' : item.status)}</span>
    </div>
    {item.expires > 0 && <p className="su-sub">{expired ? 'Expired' : 'Expires'} {formatTime(item.expires)} local time</p>}
    {revoking ? <>
      <p>{authority
        ? 'Withdraw this evidence? Any connection that needs it will require a fresh release.'
        : 'Revoke access? The assigned member will no longer be able to open this handoff.'} This cannot be undone.</p>
      <div className="su-row">
        <button type="button" className="su-btn" disabled={pending} onClick={() => setRevoking(false)}>Cancel</button>
        <button type="button" className="su-btn" data-testid="setup-confirm-revoke" disabled={pending}
          onClick={() => void act('revoke')}>{authority ? 'Confirm withdrawal' : 'Confirm revocation'}</button>
      </div>
    </> : <>
      {canSend && <>
        <p>Make this request available to the assigned member. Copy the private link and share it with them directly.</p>
        <div><button type="button" className="su-btn su-primary" data-testid="setup-send" disabled={pending}
          onClick={() => void act('send')}><Send size={16} aria-hidden="true"/>{pending ? 'Sending…' : 'Send for review'}</button></div>
      </>}
      {canOpen && !authority && /^[0-9a-f]{32}$/.test(item.id) && item.link === reviewPath &&
        <ShareLink address={window.location.origin + reviewPath}/>}
      {canOpen && authority && item.link === suitePath && <>
        <p>The evidence is recorded. Continue to the connection wizard to choose the matching record and permissions.</p>
        <Link className="su-link" data-testid="setup-link" to={owner.back}>Continue to connection review</Link>
      </>}
      {item.canRevoke && <button className="su-link" type="button" disabled={pending}
        data-testid="setup-revoke" onClick={() => setRevoking(true)}>{authority ? 'Withdraw evidence' : 'Revoke access'}</button>}
    </>}
  </div>;
}
