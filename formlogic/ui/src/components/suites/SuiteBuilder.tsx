import { useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { ArrowRight, Boxes, CircleMinus, CirclePlus, Landmark, Link2, LockKeyhole, Plus } from 'lucide-react';
import type { Change, PlanInput, Preset, SuiteContext, SuiteDetail, SuiteHome } from '../../lib/suites';
import { exclusions, project, proposalIds, selection, starts, suiteUrl } from '../../lib/suites';
import { api } from '../../lib/api';
import { Load, Note, Scope, Title } from './Shared';
import { pendingConfirmation } from './installation';
import { ReviewPlan } from './ReviewPlan';

function PresetOptions({ items, ids, change }: { items: Preset[]; ids: string[]; change: (ids: string[]) => void }) {
  const options = items.filter(item => item.kind !== 'core');
  return <div className="su-stack">
    {(['extension', 'alternative'] as const).map(kind => {
      const choices = options.filter(item => item.kind === kind);
      if (!choices.length) return null;
      return <details key={kind} className="su-panel">
        <summary className="su-summary">{kind === 'extension' ? 'Add to this suite' : 'Start a different workflow'} · {choices.length}</summary>
        <p className="su-sub">{kind === 'extension' ? 'Include more tasks in your installation, or start with just one.'
          : 'Start here replaces your selection. Choose Keep both to install this alongside it.'}</p>
        <div className="su-list">
          {choices.map(item => {
            const included = ids.includes(item.id);
            return <div key={item.id} className="su-item">
              <div><strong>{item.name}</strong>
                <span className="su-sub">{item.apps.length} apps · {item.routes.length} connections</span>
              </div>
              <div className="su-row">
                {!included && <button type="button" className="su-link" aria-label={'Start with ' + item.name}
                  onClick={() => change([item.id])}>Start here</button>}
                <button type="button" className="su-btn" aria-pressed={included}
                  aria-label={(included ? 'Remove ' : 'Include ') + item.name}
                  onClick={() => change(included ? ids.filter(id => id !== item.id) : [...ids, item.id])}>
                  {included ? <CircleMinus size={16}/> : <CirclePlus size={16}/>}
                  {included ? 'Remove' : kind === 'extension' ? 'Add' : 'Keep both'}
                </button>
              </div>
            </div>;
          })}
        </div>
      </details>;
    })}
  </div>;
}

type Target = Pick<PlanInput, 'businessId' | 'siteId' | 'businessName' | 'siteName' | 'folderId' | 'instanceKey'>;

function Configure({ context, input, home, action, ready }: {
  context: SuiteContext; input: PlanInput; home?: SuiteHome; action?: Change; ready: boolean;
}) {
  const onlyBusiness = context.businesses.length === 1 ? context.businesses[0] : undefined;
  const [target, setTarget] = useState<Target | undefined>(() => home
    ? { businessId: home.businessId, siteId: home.siteId, folderId: home.folderId }
    : onlyBusiness?.sites.length === 1 ? { businessId: onlyBusiness.id, siteId: onlyBusiness.sites[0] } : undefined);
  const [org, setOrg] = useState(onlyBusiness?.id || (!context.businesses.length ? 'new' : ''));
  const [code, setCode] = useState(onlyBusiness?.sites.length === 1 ? '=' + onlyBusiness.sites[0] : '');
  const [customSite, setCustomSite] = useState('');
  const [name, setName] = useState('');
  const [instance, setInstance] = useState('');
  const business = context.businesses.find(item => item.id === org);
  const site = code === '*' || !business?.sites.length ? customSite.trim() : code.slice(1);
  const [bound, setBound] = useState<{ key: string; items: Record<string, string> }>();
  const selectionKey = JSON.stringify([input.selections, input.exclude]);
  const bindings = bound?.key === selectionKey ? bound.items : {};
  const pendingId = pendingConfirmation();
  const received = pendingId && context.jobs.find(job => job.planId === pendingId);
  const pending = context.jobs.filter(job => ['running', 'queued', 'retry_wait', 'needs_attention'].includes(job.state));
  if (!context.installEnabled) return <Note>Installations are paused on this server.</Note>;
  const plan: PlanInput | undefined = target && {
    ...input,
    ...(!home ? target : { action, revision: home.revision }),
    ...(Object.keys(bindings).length ? { bindings } : {}),
  };
  return <>
    {received && <Note>We received your last confirmation.
      <Link className="su-link" to={'/suite-jobs/' + encodeURIComponent(received.jobId)}>Open {received.name}</Link>
    </Note>}
    {!!pending.length && <div className="su-note">
      <strong>Installation in progress</strong>
      {pending.map(job => <div key={job.jobId}><Link className="su-link" to={'/suite-jobs/' + encodeURIComponent(job.jobId)}>Continue {job.name} <ArrowRight size={15}/></Link></div>)}
    </div>}
    <section className="su-panel su-stack" aria-label="Installation target">
      <h2><Landmark size={18} aria-hidden="true"/>Business and site</h2>
      {target ? <div className="su-row su-spread">
        <div><strong>{home?.businessName || target.businessName || business?.name}</strong>
          <span className="su-sub">Site · {target.siteName || target.siteId}</span>
          {target.folderId && <span className="su-sub">Folder · {context.folders.find(f => f.id === target.folderId)?.name || 'Existing folder'}</span>}
          {target.instanceKey && <span className="su-sub">Instance · {target.instanceKey}</span>}
        </div>
        {!home && <button className="su-link" onClick={() => { setTarget(undefined); setBound(undefined); }}>Change target</button>}
      </div> : <form className="su-stack" onSubmit={e => {
        e.preventDefault();
        if (!site || !org || (org === 'new' && !name.trim())) return;
        setTarget({
          ...(org === 'new' ? { businessName: name.trim(), siteName: site } : { businessId: org, siteId: site }),
          ...(instance.trim() && { instanceKey: instance.trim() }),
        });
      }}>
        <label>Business<select className="su-field" required value={org} onChange={e => { const sites = context.businesses.find(b => b.id === e.target.value)?.sites;
          setOrg(e.target.value); setCode(sites?.length === 1 ? '=' + sites[0] : ''); setCustomSite(''); }}>
          <option value="">Choose a business</option>
          {context.businesses.map(item => <option key={item.id} value={item.id}>{item.name}</option>)}
          <option value="new">Create a business with this suite</option>
        </select></label>
        {org === 'new' && <label>Business name<input className="su-field" required maxLength={100} value={name}
          onChange={e => setName(e.target.value)} autoComplete="organization"/></label>}
        {!!business?.sites.length && <label>Site<select className="su-field" required value={code} onChange={e => setCode(e.target.value)}>
          <option value="">Choose a site</option>
          {business.sites.map(item => <option key={item} value={'=' + item}>{item}</option>)}
          <option value="*">Another site</option>
        </select></label>}
        {org && (!business?.sites.length || code === '*') && <label>Site name or code<input className="su-field" required maxLength={100}
          value={customSite} onChange={e => setCustomSite(e.target.value)}/>
          <span className="su-sub">{org === 'new' ? 'For example, Main office or South branch.' : 'Use the site name in your existing apps, or enter a new site.'}</span></label>}
        <details><summary>Customise · install a separate copy</summary>
          <label>Copy name (optional)<input className="su-field" value={instance} maxLength={64} pattern="[a-zA-Z0-9._\-]+"
            placeholder="e.g. west-workshop" onChange={e => setInstance(e.target.value)}/></label>
          <p className="su-sub">Give a separate installation a unique name. Existing compatible apps may still be shared.</p>
        </details>
        <button className="su-btn" disabled={!org || !site || (org === 'new' && !name.trim())}>Check workspace</button>
        <p className="su-sub">We’ll check availability and show costs before anything is created.</p>
      </form>}
    </section>
    {plan && ready && <ReviewPlan key={JSON.stringify(plan)} input={plan} home={home} action={action}
      bind={(id, appId) => setBound({ key: selectionKey, items: { ...bindings, [id]: appId } })}/>}
  </>;
}

function Sample({ detail, ids, exclude }: { detail: SuiteDetail; ids: string[]; exclude: string[] }) {
  const [step, setStep] = useState<'choose' | 'pending' | 'accepted' | 'declined'>('choose');
  const first = project(detail, ids, exclude)?.routes[0];
  if (!first) return null;
  const name = (id: string) => detail.apps.find(app => app.id === id)?.name;
  return <section className="su-panel su-sample su-stack" aria-label="Example handoff">
    <div className="su-eyebrow">Practice with sample data</div>
    <h2>{first.purpose}</h2>
    <p>{name(first.source)} → {name(first.destination)}</p>
    {ids.includes(detail.suite.id) && !exclude.length && <p>{detail.suite.acceptance}</p>}
    <p>{first.limit}</p>
    <div className="su-row">
      {step === 'choose' ? <button className="su-btn" onClick={() => setStep('pending')}>Try a sample access review</button>
        : step === 'pending' ? <>
          <p className="su-sub">Sample record 01 · Allow the receiving app to see this reference?</p>
          <button className="su-btn" onClick={() => setStep('accepted')}>Allow in example</button>
          <button className="su-btn" onClick={() => setStep('declined')}>Decline</button>
        </> : <>
          <p role="status">{step === 'declined' ? 'Sample declined. Nothing shared.' : 'Sample accepted. The reference would be visible after approval.'}</p>
          <button className="su-link" onClick={() => setStep('choose')}>Reset example</button>
        </>}
    </div>
    <p className="su-sub">Illustration only. No permission or transaction is created. Actual availability depends on the host and app versions.</p>
  </section>;
}

export function SuiteBuilder({ detail, signedIn, member, home, action, demo }: {
  detail: SuiteDetail; signedIn: boolean; member: boolean; demo?: boolean; home?: SuiteHome; action?: Change;
}) {
  const { suite } = detail;
  const [params] = useSearchParams();
  const [ids, setIds] = useState(() => {
    if (!home) return selection(suite, params.get('presets'));
    const extension = action === 'update' && suite.options.find(p => p.kind === 'extension' && p.id === params.get('add'));
    return extension ? [...new Set([...home.selections, extension.id])].sort() : home.selections;
  });
  const [exclude, setExclude] = useState<string[]>(() => home ? home.exclude ?? [] : exclusions(detail, ids, params.get('exclude')));
  const [custom, setCustom] = useState(!!demo || action === 'update' || !!exclude.length || ids.join() !== suite.id);
  const [acknowledged, acknowledge] = useState(false);
  const items = starts(suite);
  const projection = project(detail, ids, exclude);
  const fixed = !!action && action !== 'update';
  function change(next: string[]) {
    setIds(next.some(id => items.some(item => item.id === id)) ? [...new Set(next)].sort() : [suite.id]);
    setExclude([]);
    acknowledge(false);
  }
  if (!projection) return <p role="alert">This suite’s catalogue has changed. Please refresh the page.</p>;
  const { apps, routes, lost, presets } = projection;
  const core = ids.includes(suite.id);
  const extras = detail.routes.filter(row => row.id.startsWith('X'));
  const requested = { selections: ids, exclude, ...(exclude.length && { acknowledgeCustom: acknowledged || fixed }) };
  const redirect = encodeURIComponent(suiteUrl(suite, ids, exclude));
  const ready = apps.length > exclude.length && (!exclude.length || acknowledged || fixed);
  return <>
    <Title eyebrow={<Link className="su-link" to={'/industries/' + suite.slug}>{suite.public.name}</Link>}
      text={suite.public.headline}>
      {action ? ({ update: 'Change', repair: 'Repair', detach: 'Detach', resume: 'Resume', pause: 'Pause', upgrade: 'Upgrade', rollback: 'Restore' })[action] + ' ' : ''}
      {core ? suite.name : presets[0].name}
    </Title>
    <a className="su-link su-jump" href={detail.installEnabled ? '#suite-target' : '#suite-apps'}>
      {detail.installEnabled ? 'Review installation' : 'View included apps'} · {apps.length - exclude.length} apps <ArrowRight size={16}/></a>
    {action && <Link className="su-link" to={'/suite-installations/' + encodeURIComponent(home!.installationId)}>Back to suite home</Link>}
    <div className="su-columns su-builder">
      <div className="su-stack">
        {!fixed && <>
          <section data-bot-showcase="suite-workflow" className="su-panel su-stack">
            <div className="su-row su-spread">
              <h2>Selected workflow</h2>
              <button type="button" className="su-btn" aria-expanded={custom}
                onClick={() => setCustom(value => !value)}>{custom ? 'Done customising' : 'Customise'}</button>
            </div>
            <div className="su-row">
              {(ids.length > 1 || !core || !!exclude.length) &&
                <button className="su-link" onClick={() => change([suite.id])}>Reset to {suite.name}</button>}
            </div>
            <div className="su-row">{presets.map(item =>
              <span className="su-tag su-good" key={item.id}>{item.name}</span>)}</div>
            {core && <ul className="su-bullets">{suite.public.workflows.map(task => <li key={task}>{task}</li>)}</ul>}
            {!core && <button type="button" className="su-btn" onClick={() => change([...ids, suite.id])}>
              <Plus size={16}/>Include {suite.name}
            </button>}
          </section>
          {custom && <PresetOptions items={items} ids={ids} change={change}/>}
          {extras.filter(row => proposalIds(suite).includes(row.id)).map(row => {
            const dependencies = detail.apps.filter(app => [row.source, row.destination].includes(app.id));
            return <section key={row.id} className="su-panel su-stack">
              <h2>Optional review</h2>
              <label className="su-check"><input type="checkbox" checked={ids.includes(row.id)}
                onChange={e => change(e.target.checked ? [...ids, row.id] : ids.filter(id => id !== row.id))}/>
                {row.purpose}
              </label>
              <p>Requires {dependencies.map(item => item.name).join(' and ')}. Each request stops at review.</p>
              <p className="su-sub">{row.limit}</p>
            </section>;
          })}
        </>}
        <section className="su-panel su-stack" id="suite-apps">
          <h2><Boxes size={20} aria-hidden="true"/>Apps in this suite · {apps.length - exclude.length}</h2>
          <div className="su-list">{apps.map(app => <div key={app.id} className="su-item">
            <Link className="su-link" to={'/packs/' + app.slug}>{app.name}</Link>
            {fixed ? null : <label className="su-check" hidden={!custom}>
              <input type="checkbox" aria-label={'Include ' + app.name} checked={!exclude.includes(app.id)}
                onChange={event => {
                  acknowledge(false);
                  setExclude(event.target.checked ? exclude.filter(id => id !== app.id) : [...exclude, app.id]);
                }}/>
              {exclude.includes(app.id) ? 'Excluded' : 'Included'}
            </label>}
          </div>)}</div>
          {!!exclude.length && <Note>
            <strong>{lost.length} connections removed</strong>
            <p>Excluded apps · {apps.filter(app => exclude.includes(app.id)).map(app => app.name).join(', ')}</p>
            {!ready && apps.length === exclude.length && <p>Customise the suite and include at least one app.</p>}
            <ul className="su-bullets">{lost.map(row => <li key={row.id}>{row.purpose}</li>)}</ul>
            {!fixed && <label className="su-check"><input type="checkbox" checked={acknowledged}
              onChange={e => acknowledge(e.target.checked)}/>I’ve checked the missing apps and connections.</label>}
            {!signedIn && <p>Review these exclusions again after signing in.</p>}
          </Note>}
        </section>
        {!home && !member && <Sample key={ids.join() + exclude.join()} detail={detail} ids={ids} exclude={exclude}/>}
        <section data-bot-showcase="suite-connections" className="su-panel su-stack">
          <h2><Link2 size={18} aria-hidden="true"/>Connections · {routes.length}</h2>
          <p>Review each direction separately. Installing apps grants no access to records.</p>
          <div className="su-list">{routes.map(route => <Scope key={route.id} route={route} apps={apps}/>)}</div>
        </section>
        {extras.some(row => !proposalIds(suite).includes(row.id)) && <details className="su-panel">
          <summary>Optional proposals · {extras.filter(row => !proposalIds(suite).includes(row.id)).length}</summary>
          <p className="su-sub">These proposed reviews are outside the installation. They cannot run or grant access.</p>
          {extras.filter(row => !proposalIds(suite).includes(row.id)).map(row => <Scope key={row.id} route={row} apps={detail.apps}/>)}
        </details>}
      </div>
      <aside data-eligible={member && detail.installEnabled} id="suite-target" tabIndex={-1} className="su-stack" aria-label="Installation details">
        {(!member || !detail.installEnabled) && <section className="su-panel su-stack">
          <div className="su-eyebrow"><LockKeyhole size={14} aria-hidden="true"/>Setup overview</div>
          <h2>{apps.length - exclude.length} apps · {routes.length} connections</h2>
          <p>Confirm the business and site, match records and approve each connection. Some workflows may need a newer app or host support.</p>
          {core && <p className="su-sub">Suggested lead · {suite.lead}</p>}
          <p className="su-sub">Aokie is optional. No call, message or device pairing starts here.</p>
        </section>}
        {!detail.installEnabled ? <Note>Suite installation is paused on this server. You can still explore each app.</Note>
          : !signedIn ? <div className="su-action"><Link className="su-btn su-primary"
            to={'/login?redirect=' + redirect}>Sign in to review installation <ArrowRight size={16}/></Link>
            <Link className="su-link" to={'/signup?redirect=' + redirect}>Create an account</Link>
          </div>
          : member && <Load label="workspace" fetch={() => api.suiteContext()}>
            {context => <Configure context={context} home={home} input={requested} action={action} ready={ready} />}
          </Load>}
      </aside>
    </div>
  </>;
}
