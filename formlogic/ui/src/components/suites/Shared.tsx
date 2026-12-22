import { useEffect, useRef, useState, type ReactNode } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { ChevronRight, CircleCheck, Link2 } from 'lucide-react';
import { useAuthStore } from '../../stores/authStore';
import { nextStep } from './health';
import { human, planError, type PlannedRoute, type SuiteApp, type SuiteRoute } from '../../lib/suites';

type Response<T> = { data?: T; error?: string; status?: number; code?: string };

export function Load<T>({ fetch, children, label = 'suite' }: {
  fetch: () => Promise<Response<T>>; children: (data: T, refresh: () => void) => ReactNode; label?: string;
}) {
  const [result, setResult] = useState<Response<T>>();
  const [version, setVersion] = useState(0);
  const request = useRef(fetch);
  useEffect(() => {
    let current = true;
    void request.current().then(res => { if (current) setResult(res); })
      .catch(() => { if (current) setResult({ error: 'Unavailable' }); });
    return () => { current = false; };
  }, [version]);
  const refresh = () => { setResult(undefined); setVersion(value => value + 1); };
  if (!result) return <p className="su-note" role="status">Loading {label}…</p>;
  if (!result.data) return <div className="su-panel su-stack">
    <p role="alert">{planError(result.status, result.code)}</p>
    <div className="su-row"><button type="button" className="su-btn" onClick={refresh}>Try again</button>
      <Link className="su-link" to="/packs">Browse individual apps</Link></div>
  </div>;
  return children(result.data, refresh);
}

export function Title({ children, eyebrow, text }: { children: ReactNode; eyebrow: ReactNode; text?: string }) {
  // Signed in, the workspace header above holds the page's h1.
  const Heading = useAuthStore((state) => !!state.user) ? 'h2' : 'h1';
  const ref = useRef<HTMLHeadingElement>(null);
  useEffect(() => {
    ref.current?.focus({ preventScroll: true });
  }, []);
  useEffect(() => {
    const previous = document.title;
    document.title = (ref.current?.textContent || 'Business suites') + ' | FormLogic';
    return () => { document.title = previous; };
  }, [children]);
  return <header className="su-title">
    <div className="su-eyebrow">{eyebrow}</div>
    <Heading ref={ref} tabIndex={-1}>{children}</Heading>
    {text && <p>{text}</p>}
  </header>;
}

export function Tag({ value }: { value: string }) {
  const good = ['Operational', 'Installed', 'succeeded', 'active', 'connected', 'reuse', 'healthy', 'completed'].includes(value);
  const warn = ['Requires repair', 'Sharing paused', 'Paused', 'Setup required', 'blocked', 'unavailable', 'failed', 'setup_required', 'needs_attention', 'revoked', 'paused'].includes(value);
  return <span className={'su-tag' + (good ? ' su-good' : warn ? ' su-warn' : '')}>
    {good && <CircleCheck size={14} aria-hidden="true" />}
    {value === 'setup_required' ? 'Setup remaining' : value === 'read' ? 'Read only' : human(value)}
  </span>;
}

export function Note({ children }: { children: ReactNode }) {
  return <div className="su-note">{children}</div>;
}

export function Scope({ route, apps, children }: {
  route: SuiteRoute | PlannedRoute; apps: SuiteApp[]; children?: ReactNode;
}) {
  const [params] = useSearchParams();
  const root = useRef<HTMLDetailsElement>(null);
  const focused = params.get('view') === 'review' && params.get('focus') === route.id;
  useEffect(() => {
    if (focused && root.current) {
      root.current.open = true;
      if (!root.current.contains(document.activeElement)) root.current.querySelector('summary')?.focus();
    }
  }, [focused]);
  const name = (id: string) => apps.find(item => item.id === id || item.slug === id)?.name || id;
  const from = name(route.source);
  const to = name(route.destination);
  const active = 'state' in route ? route.state : undefined;
  const inbox = route.workflow === 'review' || route.id === 'X002';
  const partial = 'partial' in route && route.partial;
  return <details ref={root} className="su-scope">
    <summary>
      <span className="su-scope-row">
        <span><strong>{route.purpose}</strong>
          <span className="su-sub">{from} → {to}</span>
          {inbox && <span className="su-sub">Inbox review only</span>}
          {partial && !inbox && <span className="su-sub">{route.id === 'C041' ? 'Project revision only' : 'Limited lookup'}</span>}
        </span>
        <Tag value={active || (route.stage === 'eligible' ? 'Check setup' : 'Unavailable')} />
        <ChevronRight aria-hidden="true" size={17}/>
      </span>
    </summary>
    <div className="su-stack su-inset">
      {inbox && <Note>{route.id === 'C005'
        ? 'Courier handoff only. Match a packed delivery to an existing courier stop. Acknowledgment cannot dispatch a load or change a run.'
        : 'Only the selected references can be proposed for review. The recipient decides separately. This link cannot perform the underlying operation.'}</Note>}
      <p>{route.limit || 'The host must check compatibility before this connection can be reviewed.'}</p>
      {'state' in route && (route.reason || nextStep(route)) && <Note>
        {route.reason && <strong>{human(route.reason)}</strong>}
        {nextStep(route) && <p>{nextStep(route)}</p>}
      </Note>}
      <dl className="su-facts">
        {'operation' in route && route.operation && <><dt>Operation</dt><dd>{route.operation}</dd></>}
        {'reviewer' in route && route.reviewer && <><dt>Reviewer</dt><dd>{route.reviewer}</dd></>}
        {'grantStatus' in route && route.grantStatus && <><dt>Permission</dt><dd>{human(route.grantStatus)}</dd></>}
        {'installedVersions' in route && route.installedVersions && <>
          <dt>Installed versions</dt><dd>{from} {route.installedVersions.source ?? 'Unavailable'} → {to} {route.installedVersions.destination ?? 'Unavailable'}</dd>
          {route.releaseMatch !== undefined && <><dt>Compatibility</dt><dd>{route.releaseMatch ? 'Matches release' : 'Check versions before sharing'}</dd></>}
        </>}
        <dt>Record owner</dt><dd>{from}</dd>
        <dt>When</dt><dd>{route.trigger || 'The owner must review the mapping before use.'}</dd>
        <dt>At {to}</dt><dd>{inbox ? 'Review a request in the inbox' : route.purpose + ' · ' + (route.workflow ? human(route.workflow) : 'No installed operation')}</dd>
        <dt>Access</dt><dd>{[route.mode, ...(route.policies ?? [])].filter(Boolean).join(' · ')}</dd>
        <dt>Maximum fields</dt><dd>{route.fields?.map(human).join(', ') || 'No fields authorised'}</dd>
        {'supportedFields' in route && !!route.supportedFields?.length &&
          <><dt>Supported subset</dt><dd>{route.supportedFields.map(human).join(', ')}</dd></>}
        {(active === 'read' || active === 'active') && 'grantedFields' in route && route.grantedFields &&
          <><dt>Approved fields</dt><dd>{route.grantedFields.map(human).join(', ') || 'No fields authorised'}
            {route.fields.some(field => !route.grantedFields?.includes(field)) && <span className="su-sub">Partial access</span>}
          </dd></>}
        {'expiresAt' in route && !!route.expiresAt &&
          <><dt>Access ends</dt><dd>{new Date(route.expiresAt * 1000).toLocaleString()}</dd></>}
        {'pending' in route && <><dt>Pending reviews</dt><dd>{route.pending ?? 'Unavailable'}</dd></>}
        {'failed' in route && <><dt>Failed deliveries</dt><dd>{route.failed ?? 'Unavailable'}</dd></>}
      </dl>
      <details>
        <summary className="su-link"><Link2 aria-hidden="true" size={15}/>Technical details</summary>
        <p className="su-sub">{route.id} · {route.source} → {route.destination} · {route.stage}</p>
        {'requiredVersions' in route && route.requiredVersions &&
          <p className="su-sub">Required versions · {from} {route.requiredVersions.source} → {to} {route.requiredVersions.destination}</p>}
        {'adapterRevision' in route && route.adapterRevision && <p className="su-sub">Adapter · {route.adapterRevision}</p>}
        <p className="su-sub">{route.fields?.join(', ')}</p>
        {!!route.requested_by?.length && <p className="su-sub">Requested by {route.requested_by.join(', ')}</p>}
      </details>
      {children}
    </div>
  </details>;
}
