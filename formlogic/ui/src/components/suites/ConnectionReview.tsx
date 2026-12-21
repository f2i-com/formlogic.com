import { useEffect, useRef, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { ArrowUpRight, RefreshCw } from 'lucide-react';
import { api } from '../../lib/api';
import { softnWorkspacePath } from '../../lib/hostedAppPaths';
import { human, planError, type PlannedRoute, type SuiteDecision, type SuiteHome } from '../../lib/suites';
import { emptyDecision, ownerDecision } from '../apps/ownerDecisions';
import { ReviewerAddress } from '../apps/ReviewAssignment';
import { Wizard } from '../apps/WorkspaceConnections';
import type { Overview } from '../apps/workspaceModel';
import { Load, Note, Scope, Title } from './Shared';
import { homeSetup } from './setup/entry';

function SetupLink({ route, kind }: { route: string; kind: 'authority' | 'lookup' | 'review' | 'withdraw' }) {
  const [params] = useSearchParams();
  const link = useRef<HTMLAnchorElement>(null);
  const focused = params.get('focus') === route;
  useEffect(() => {
    if (!focused) return;
    const details = link.current?.closest('details');
    if (details) details.open = true;
    link.current?.focus();
  }, [focused]);
  return <div className="su-stack">
    {kind === 'authority' && <p>Record the original evidence before selecting a new mapping below.</p>}
    <div><Link ref={link} className="su-btn" data-testid={'suite-setup-' + route} to={'?setup=' + route}>
      {kind === 'withdraw' ? 'Manage previous approvals' : kind === 'authority' ? 'Manage supporting evidence'
        : kind === 'lookup' ? 'Set up private lookup' : 'Set up private handoff'}
    </Link></div>
  </div>;
}

interface Staged {
  decision: SuiteDecision;
  mapping: string;
  purpose: string;
}

function PickupSetup({ home, refresh }: { home: SuiteHome; refresh: () => void }) {
  const [confirmed, setConfirmed] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  async function record() {
    if (!confirmed || busy) return;
    setBusy(true);
    const result = await api.suiteReview(home.installationId, [{
      routeId: 'X002', operation: 'setupPickup', revision: home.revision, confirmedSite: true, site: home.siteId,
    }]);
    const item = result.data?.results[0];
    if (item?.success) { refresh(); return; }
    const reason = item?.code || result.code;
    setBusy(false);
    setConfirmed(false);
    setError(reason === 'setup_required' ? 'Set up the pickup app (FL-244) at this site first.'
      : reason === 'cross_site' ? 'The pickup app belongs to another site. Check the installation before continuing.'
      : planError(result.status, reason));
  }
  return <div className="su-panel su-stack">
    <strong>Record ready times in Food Orders</strong>
    <p>Only future orders marked ready will be recorded at this site. Sending a pickup ticket still needs a separate review and approval. Collection stays unconfirmed.</p>
    <label className="su-check"><input type="checkbox" checked={confirmed} disabled={busy} onChange={e => setConfirmed(e.target.checked)}/>
      Use {home.siteId} for future ready orders.
    </label>
    {error && <p role="alert">{error}</p>}
    <button type="button" className="su-btn" disabled={!confirmed || busy} onClick={() => void record()}>Record ready times</button>
  </div>;
}

function Review({ home, route, refresh, stage }: {
  home: SuiteHome; route: PlannedRoute; refresh: () => void; stage: (item: Staged) => void;
}) {
  const [opened, setOpened] = useState(false);
  const [candidate, setCandidate] = useState('');
  const [confirmed, setConfirmed] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const independent = ['confirmedFinance','confirmedRoster','confirmedMedia','confirmedSourcing','confirmedRelease'].includes(route.requires ?? '');
  const individual = independent || route.requires === 'confirmedAsset' || ownerDecision(route.id, emptyDecision).active;
  const match = individual ? undefined : route.candidates?.find(item => item.id === candidate);
  const { sourceId, destinationId, recipe, linkId } = route;
  if (route.ready === false || route.state === 'blocked' || home.state !== 'active' ||
      home.deliveryEnabled === false || home.rolloutAllowed === false) {
    if (sourceId && linkId && home.apps.some(app => app.appId === sourceId)) {
      return <Link className="su-link" to={softnWorkspacePath(sourceId) + '?connection=' + encodeURIComponent(linkId)}>
        Manage existing permissions in the source app <ArrowUpRight size={16}/>
      </Link>;
    }
    return null;
  }
  if (route.id === 'X002' && route.requires === 'setupPickup') {
    return home.state === 'active' && route.ready && route.reason === 'pickup_setup_required'
      ? <PickupSetup home={home} refresh={refresh}/> : null;
  }
  if (!sourceId || !destinationId || !recipe) return null;
  const inbox = route.workflow === 'review' && route.id !== 'X002';
  const projectOnly = route.requires === 'projectOnly';
  if (linkId) return <div className="su-stack">
    {independent && <>
      <p>Enable requests in the source app, send the proposal and share the review link with the selected member.</p>
      <ReviewerAddress destination={destinationId} link={linkId} action="su-btn"/>
    </>}
    {inbox && !independent && <p>Enable review requests separately in the source app. A recipient can acknowledge or decline each request.</p>}
    <Link className="su-link" to={softnWorkspacePath(sourceId) + '?connection=' + encodeURIComponent(linkId)}>
      {inbox ? 'Manage review requests in the source app' : 'Manage permissions and delivery in the source app'} <ArrowUpRight size={16} aria-hidden="true"/>
    </Link>
    {!independent && <Link className="su-link" to={softnWorkspacePath(destinationId) + '?connection=' + encodeURIComponent(linkId)}>
      {inbox ? 'Open the receiving inbox' : 'Open the receiving connection'} <ArrowUpRight size={16} aria-hidden="true"/>
    </Link>}
  </div>;
  if (inbox && !route.reviewOnly) return <Note>Inbox review is unavailable on this host.</Note>;
  if (home.state !== 'active' || route.state !== 'draft') return null;
  const stock = recipe === 'stockpile';
  if (stock && !['C161', 'C162'].every(id => home.connections.some(item => item.id === id))) {
    return <Note>Stock transfers require both movement and reversal reviews.</Note>;
  }
  async function attach() {
    if (!match || !confirmed || busy) return;
    setBusy(true);
    const result = await api.suiteReview(home.installationId, [{
      operation: 'attach', routeId: route.id, revision: home.revision, link: match.id, linkRevision: match.revision,
      confirm: match.digest, enrol: true, ...(stock && { stockPair: true }),
      ...(inbox && { reviewOnly: true }), ...(projectOnly && { projectOnly: true }),
    }]);
    const item = result.data?.results[0];
    if (item?.success) { refresh(); return; }
    setBusy(false);
    setError(planError(result.status, item?.code || result.code));
  }
  return <>
    {!individual && !!route.candidates?.length && <div className="su-panel su-stack">
      <label>Compatible existing mappings
        <select className="su-field" value={candidate} disabled={busy} onChange={e => {
          setCandidate(e.target.value); setConfirmed(false); setOpened(false); setError('');
        }}>
          <option value="">Select a mapping to inspect</option>
          {route.candidates.map(item => <option key={item.id} value={item.id}>{item.mapping} · {item.site} · {item.status}</option>)}
        </select>
      </label>
      {match && <>
        <p>Shared fields · {match.fields.map(human).join(', ')}</p>
        <p>Receiving fields · {match.targetFields.map(human).join(', ')}</p>
        <p>Expires · {new Date(match.expiresAt * 1000).toLocaleString()}</p>
        <label className="su-check"><input type="checkbox" checked={confirmed} disabled={busy} onChange={e => setConfirmed(e.target.checked)}/>
          I approve using this existing mapping{stock && ' for both outbound movement (C161) and reversal (C162)'} at this site.
          {inbox && ' I consent to inbox review only. No underlying operation is authorised.'}
          {projectOnly && ' I consent to a project drawing revision only. FL-022 has no room key.'}
        </label>
        <button type="button" className="su-btn" disabled={!confirmed || busy} onClick={() => void attach()}>Use this mapping</button>
        {error && <p role="alert">{error}</p>}
      </>}
    </div>}
    {!match && <button type="button" className="su-btn" aria-expanded={opened} onClick={() => setOpened(!opened)}>
      {opened ? 'Cancel mapping' : 'Review a new mapping'}
    </button>}
    {opened && <Load label="matching records" fetch={() => api.workspace<Overview>(sourceId)}>
      {overview => overview.enabled ? <Wizard app={sourceId} overview={overview} onDone={refresh} binding={{
        businessId: home.businessId, installationId: home.installationId, revision: home.revision, destinationId, recipe,
        routeId: route.id, requires: route.requires, reviewOnly: inbox && route.reviewOnly,
        stage: !individual && !inbox && !projectOnly && !route.partial && route.mode === 'Lookup' && route.policies.length === 1 && route.policies[0] === 'read-only'
          ? (decision, mapping) => stage({ decision, mapping, purpose: route.purpose }) : undefined,
      }}/> : <Note>Access required. Connections are unavailable here.</Note>}
    </Load>}
  </>;
}

function ReviewGroup({ items, remove, home, refresh }: {
  items: Staged[]; remove: (id: string) => void; home: SuiteHome; refresh: () => void;
}) {
  const [approved, setApproved] = useState(false);
  const [pending, setPending] = useState(false);
  const [error, setError] = useState('');
  const [outcomes, setOutcomes] = useState<string[]>([]);
  const expiry = Number(items[0].decision.expiresAt);
  async function confirm() {
    if (!approved || pending) return;
    setPending(true);
    const response = await api.suiteReview(home.installationId, items.map(item => item.decision));
    setPending(false);
    if (!response.data) { setError(planError(response.status, response.code)); return; }
    setOutcomes(response.data.results.map(result => result.id + ' · ' +
      (result.success ? 'Read access approved' : human(result.code || 'unavailable'))));
  }
  return <section className="su-panel su-stack">
    <h2>Reviewed read-only mappings</h2>
    <p>{home.siteId} · Expires {new Date(expiry * 1000).toLocaleString()}</p>
    {!!outcomes.length || error ? <>
      {error && <p role="alert">{error}</p>}
      <div role="status">{outcomes.map(text => <p key={text}>{text}</p>)}</div>
      <button className="su-btn" onClick={refresh}>Check current permissions</button>
    </> : <>
      <div className="su-list">{items.map(({ decision, mapping, purpose }) => <div className="su-item" key={decision.routeId}>
        <div>{purpose}<span className="su-sub">{mapping}</span></div>
        <button type="button" className="su-link" disabled={pending} onClick={() => remove(decision.routeId)}>Remove</button>
      </div>)}</div>
      <label className="su-check"><input type="checkbox" checked={approved} disabled={pending}
        onChange={e => setApproved(e.target.checked)}/>I approve the exact fields and records reviewed in this group.</label>
      <button className="su-btn" disabled={!approved || pending} onClick={() => void confirm()}>Approve read access</button>
    </>}
  </section>;
}

export function ConnectionReview({ home, refresh }: { home: SuiteHome; refresh: () => void }) {
  const [batch, setBatch] = useState<Staged[]>([]);
  const expiries = [...new Set(batch.map(item => item.decision.expiresAt))];
  const available = home.connections.filter(row => row.state !== 'blocked');
  return <>
    <Title eyebrow={home.businessName + ' · ' + home.siteId} text={home.name}>Review connections</Title>
    <div className="su-row su-spread">
      <Link to={'/suite-installations/' + encodeURIComponent(home.installationId)} className="su-link">Back to suite home</Link>
      <button className="su-btn" onClick={refresh}><RefreshCw size={16} aria-hidden="true"/>Refresh reviews</button>
    </div>
    <Note>Inspect each direction before granting access. Choose exact records, fields and an end time. Approval of a mapping never approves a business transaction.</Note>
    {expiries.map(expiry => {
      const items = batch.filter(item => item.decision.expiresAt === expiry);
      return <ReviewGroup key={items.map(item => item.decision.confirm).join(':')} home={home} items={items}
        remove={id => setBatch(old => old.filter(item => item.decision.routeId !== id))} refresh={refresh}/>;
    })}
    {[available, home.connections.filter(row => row.state === 'blocked')].map((rows, index) => !!rows.length &&
      <section data-bot-showcase="suite-permissions" key={index} className="su-panel su-stack">
        <h2>{index ? 'Setup dependencies' : 'Permissions and mappings'} · {rows.length}</h2>
        <div className="su-list">{rows.map(route => <Scope key={route.id} route={route} apps={home.apps}>
          {homeSetup(home, route) && <SetupLink route={route.id} kind={homeSetup(home, route)!}/>}
          {batch.some(item => item.decision.routeId === route.id)
            ? <p role="status">Added to the review group above. No new access yet.</p>
            : <Review home={home} route={route} refresh={refresh} stage={item => setBatch(old => [...old, item])}/>}
        </Scope>)}</div>
      </section>)}
    {!home.connections.length && <Note>No connections in this selection.</Note>}
  </>;
}
