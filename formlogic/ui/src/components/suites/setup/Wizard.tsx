import { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { softnWorkspacePath } from '../../../lib/hostedAppPaths';
import { ArrowRight, ChevronDown, RefreshCw } from 'lucide-react';
import { currentSessionGeneration } from '../../../lib/sessionGeneration';
import { human } from '../../../lib/suites';
import { Note, Title } from '../Shared';
import { Access, type Owner } from './Access';
import { setup, type Evidence, type FormInfo, type History } from './client';
import { EvidenceForm } from './EvidenceForm';
import { Picker } from './Fields';
import { guideFor } from './guidance';
import { validForm, validHistory, validPreview } from './model';
import { Review, type Reviewed } from './Review';

export function Wizard({ owner }: { owner: Owner }) {
  const { suite, session, info, refresh } = owner;
  const { route, kind } = info;
  const guide = guideFor(route)!;
  const authority = kind === 'authority';
  const lookup = kind === 'lookup';
  const [source, setSource] = useState('');
  const [target, setTarget] = useState('');
  const [reviewer, setReviewer] = useState('');
  const [form, setForm] = useState<FormInfo>();
  const [reviewed, setReviewed] = useState<Reviewed>();
  const [result, setResult] = useState<History>();
  const [pending, setPending] = useState(false);
  const [error, setError] = useState('');
  const [uncertain, setUncertain] = useState(false);
  const lock = useRef(false);
  const heading = useRef<HTMLHeadingElement>(null);
  const selection = info.sources.find(option => option.id === source);
  const recipient = info.reviewers.find(option => option.id === reviewer);
  const destination = info.targets.find(option => option.id === target);
  const ready = !!selection && (authority || (!!recipient && !!destination));
  const pair = authority ? { source } : { source, target };
  const steps = ['Records', 'Evidence', 'Review', authority ? 'Continue' : 'Share'];
  const step = result ? 3 : reviewed ? 2 : form ? 1 : 0;

  useEffect(() => {
    heading.current?.focus();
  }, [step, error]);

  function start() {
    if (lock.current || session !== currentSessionGeneration()) return false;
    lock.current = true;
    setPending(true);
    setError('');
    return true;
  }
  function finish() {
    if (session !== currentSessionGeneration()) return false;
    lock.current = false;
    setPending(false);
    return true;
  }
  async function getForm() {
    if (!ready || !start()) return;
    const response = await setup(suite, { route, operation: 'form', ...pair });
    if (!finish()) return;
    if (response.data && validForm(response.data)) setForm(response.data);
    else setError(response.error ?? 'Could not check these records. Refresh and select them again.');
  }
  async function preview(request: Evidence) {
    if (!start()) return;
    const response = await setup(suite, { route, operation: 'preview', ...request });
    if (!finish()) return;
    if (response.data && validPreview(response.data, info)) setReviewed({ request, preview: response.data });
    else setError(response.error ?? 'The returned fields do not match this connection. Refresh to check the current setup.');
  }
  async function grant() {
    if (!reviewed || reviewed.request.expires * 1000 <= Date.now() || !start()) return;
    const response = await setup(suite, {
      route, operation: 'grant', ...reviewed.request, confirm: reviewed.preview.confirm, manual: true,
    });
    if (!finish()) return;
    // A lost response can follow a successful write. Never replay a grant on the owner's behalf.
    setReviewed(undefined);
    setForm(undefined);
    if (response.data && validHistory(response.data)) setResult(response.data);
    else {
      setUncertain(true);
      setError(response.error ?? 'We could not confirm the result.');
    }
  }

  const blocked = !info.sources.length || (!authority && (!info.targets.length || !info.reviewers.length));
  if (owner.withdrawOnly) {
    return <>
      <Title eyebrow={info.site + ' · Evidence recovery'}>{info.purpose}</Title>
      <Note>The previous mapping is no longer valid. You can withdraw existing evidence here.
        Refresh connection review before making a new mapping.</Note>
      {!info.history.length && <p>No evidence has been recorded.</p>}
      {info.history.map(item => <section className="su-panel" key={item.id}>
        <Access owner={owner} initial={item}/>
      </section>)}
    </>;
  }

  return <>
    <Title eyebrow={info.site + ' · ' + (authority ? 'Supporting evidence' : lookup ? 'Private lookup' : 'Private handoff')}
      text={info.sourceApp + ' → ' + info.destinationApp}>{info.purpose}</Title>
    {!uncertain && <ol className="su-setup-progress" aria-label="Setup progress">
      {steps.map((label, index) => <li key={label} aria-current={index === step ? 'step' : undefined}
        data-complete={index < step}>{label}</li>)}
    </ol>}
    <section className="su-panel su-stack" aria-busy={pending} data-bot-showcase="suite-setup-step">
      <h2 ref={heading} tabIndex={-1}>
        {uncertain ? 'Check the latest status' : result ? (authority ? 'Evidence recorded' : 'Access approved')
          : reviewed ? 'Review before approval' : form ? 'Check the original evidence'
          : authority ? 'Choose a source record' : 'Choose records and a member'}
      </h2>
      {error && <div className="su-stack">
        <p role="alert">{error}</p>
        {uncertain && <p>Check the history for this connection before trying again.</p>}
        <button type="button" className="su-link" disabled={pending} onClick={refresh}>
          <RefreshCw aria-hidden="true" size={16}/>Refresh setup
        </button>
      </div>}
      {result ? <>
        {recipient && <p>{lookup ? 'Assigned member' : 'Independent reviewer'} · <strong>{recipient.label}</strong></p>}
        <Access owner={owner} initial={result}/>
        <button className="su-link" type="button" onClick={refresh}>View all records for this connection</button>
      </> : !uncertain && <>
        {!form ? <>
          <p>{guide.advice}</p>
          {blocked && <Note>
            {!info.sources.length && <p>No eligible records in {info.sourceApp}. Check setup and the required approval there.</p>}
            {!authority && !info.targets.length && <p>No receiving records in {info.destinationApp}. Check setup and the current record status.</p>}
            {!authority && !info.reviewers.length && <p>No eligible members. Check active membership and permissions in both apps.
              The owner cannot review their own handoff. App-wide permissions affect all responses in that app.
              Use Members to invite a trusted colleague to both apps and check the scope of their role.</p>}
            {!authority && !info.reviewers.length && !!owner.memberships?.length && <div className="su-row">
              {owner.memberships.map((id, i) => <Link key={id} className="su-link"
                to={softnWorkspacePath(id, 'members')}>Members · {i === 0 ? info.sourceApp : info.destinationApp}</Link>)}
            </div>}
            <button type="button" className="su-link" onClick={refresh}>Refresh available records</button>
          </Note>}
          <fieldset className="su-stack min-w-0" disabled={pending}>
            <div className={authority ? '' : 'su-setup-grid'}>
              <Picker name="setup-source" label={guide.source} hint={info.sourceApp} choices={info.sources}
                selected={source} onChange={setSource}/>
              {!authority && <Picker name="setup-target" label={guide.target!} hint={info.destinationApp}
                choices={info.targets} selected={target} onChange={setTarget}/>}
            </div>
            {!authority && <Picker name="setup-reviewer" label={lookup ? 'Member with read access' : 'Independent reviewer'}
              choices={info.reviewers} selected={reviewer} onChange={setReviewer}
              hint={lookup ? 'Only this member can read the selected references.' : 'Choose another member of both apps to check the evidence.'}/>}
            <p className="su-sub">{authority
              ? 'Recording evidence leaves connection approval separate.'
              : 'Only these fields can be shared · ' + info.fields.map(human).join(', ')}</p>
            <div><button type="button" data-testid="setup-form" className="su-btn su-primary" disabled={!ready || blocked}
              onClick={() => void getForm()}>{pending ? 'Checking…' : 'Continue to evidence'}<ArrowRight size={16} aria-hidden="true"/></button></div>
          </fieldset>
        </> : <>
          <dl className="su-facts">
            <dt>{guide.source}</dt><dd>{selection?.label}</dd>
            {!authority && <><dt>{guide.target}</dt><dd>{destination?.label}</dd>
              <dt>{lookup ? 'Member' : 'Reviewer'}</dt><dd>{recipient?.label}</dd></>}
          </dl>
          <div hidden={!!reviewed}>
            <EvidenceForm info={info} form={{ ...form, summary: form.summary.filter(line =>
              line !== 'From ' + selection?.label && line !== 'To ' + destination?.label && line !== selection?.label) }} pair={pair} reviewer={reviewer} pending={pending || !!reviewed}
              back={() => { setForm(undefined); setError(''); }} review={preview}/>
          </div>
          {reviewed && <Review info={info} form={form} reviewed={reviewed} busy={pending} approve={grant} edit={() => setReviewed(undefined)}/>}
        </>}
      </>}
    </section>
    {!form && !result && !uncertain && info.history.length > 0 && <details className="su-panel su-setup-history" open={blocked}>
      <summary className="su-row su-spread">Previous {authority ? 'evidence' : 'access'} · {info.history.length}
        <ChevronDown size={17} aria-hidden="true"/>
      </summary>
      <div className="su-list">{info.history.map(item => <div className="py-4" key={item.id}>
        <Access owner={owner} initial={item}/>
      </div>)}</div>
    </details>}
  </>;
}
