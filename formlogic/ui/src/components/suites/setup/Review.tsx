import { Fragment, useState } from 'react';
import { ChevronLeft, ShieldCheck } from 'lucide-react';
import { human } from '../../../lib/suites';
import { Check } from './Fields';
import { useExpired } from './useExpired';
import { Summary } from './EvidenceForm';
import { formatTime } from './model';
import type { Description, Evidence, Field, FormInfo, Preview } from './client';

export interface Reviewed { preview: Preview; request: Evidence }

interface Props {
  info: Description;
  form: FormInfo;
  reviewed: Reviewed;
  busy: boolean;
  approve: () => void;
  edit: () => void;
}

function label(key: string) {
  if (key === 'amount_minor') return 'Amount in minor units';
  if (key === 'duration_min') return 'Duration in minutes';
  return human(key.replace(/_ref$/, '_reference'));
}

function displayAnswer(field: Field, value: unknown) {
  if (field.type === 'select') return field.options?.find(item => item.id === value)?.label;
  if (field.type === 'list') {
    if (!Array.isArray(value) || !value.length) return 'None';
    if (!field.options) return value.length + ' entries';
    return field.options.filter(item => value.includes(item.id)).map(item => item.label).join(', ');
  }
  if (typeof value !== 'string' && typeof value !== 'number') return;
  if (field.key === 'microchip') return 'Ending in ' + String(value).slice(-4);
  return value;
}

export function Review({ info, form, reviewed: { request, preview }, busy, approve, edit }: Props) {
  const [agreed, setAgreed] = useState(false);
  const expired = useExpired(request.expires);
  const reviewer = info.reviewers.find(item => item.id === request.reviewer)?.label;
  const authority = info.kind === 'authority';
  const from = info.sources.find(item => item.id === request.source)?.label;
  const to = info.targets.find(item => item.id === request.target)?.label;
  const expiry = new Date(request.expires * 1000).toISOString().slice(0, 16).replace('T', ' ') + ' UTC';
  const repeated = new Set([from, 'From ' + from, 'To ' + to, 'Reviewer · ' + reviewer,
    'Evidence · ' + request.evidence, 'Open period ending ' + request.period, 'Expires ' + expiry]);
  const manual = form.fields.filter(field => field.type !== 'check');
  return <div className="su-stack">
    <Summary lines={preview.summary.filter(line => !repeated.has(line))}/>
    <dl className="su-facts">
      <dt>Evidence reference</dt><dd>{request.evidence}</dd>
      {request.period && <><dt>Period ending</dt><dd>{request.period}</dd></>}
      <dt>Expires</dt><dd>{formatTime(request.expires)} local time<span className="su-sub">{expiry}</span></dd>
    </dl>
    {!!manual.length && <details open={authority}>
      <summary>Evidence entered</summary>
      <dl className="su-facts">
        {manual.map(field => <Fragment key={field.key}>
          <dt>{field.label}</dt><dd>{displayAnswer(field, request.answers[field.key])}</dd>
        </Fragment>)}
      </dl>
    </details>}
    {!!Object.keys(preview.fields).length && <>
      <h3 className="font-semibold">{authority ? 'Evidence details' : 'Fields for this member'}</h3>
      {info.finance && <p className="su-sub">The reviewer first sees the evidence reference, accounting period and record
        digest. These fields become visible after independent review.</p>}
      <dl className="su-facts">
        {Object.entries(preview.fields).map(([name, value]) => <Fragment key={name}>
          <dt>{label(name)}</dt><dd className={name.endsWith('_ref') ? 'font-mono text-xs' : ''}>{value}</dd>
        </Fragment>)}
      </dl>
    </>}
    <p className="su-note">{authority
      ? 'This records evidence in the source app. You must still review the connection separately before granting access.'
      : info.kind === 'lookup'
        ? 'This is a read-only lookup. It cannot assign a role or certify a skill.'
        : 'Approving access does not send the request. You choose when to send it. The reviewer can record a decision without changing business records.'}</p>
    {expired ? <p role="alert">This preview expired. Edit the evidence and request a fresh preview.</p>
      : <fieldset disabled={busy}>
        <Check name="setup-approve" value={agreed} onChange={setAgreed}>
          {authority ? 'I authorise recording this evidence for the exact record shown.'
            : 'I approve access for ' + reviewer + ' to the details shown, for this purpose and time limit only.'}
        </Check>
      </fieldset>}
    <div className="su-row su-spread">
      <button type="button" className="su-link" disabled={busy} onClick={edit}>
        <ChevronLeft size={16} aria-hidden="true"/>Edit evidence
      </button>
      <button type="button" className="su-btn su-primary" data-testid="setup-grant" disabled={busy || !agreed || expired}
        onClick={() => { if (agreed && request.expires * 1000 > Date.now()) approve(); }}>
        <ShieldCheck size={16} aria-hidden="true"/>{busy ? 'Recording…' : authority ? 'Record evidence' : 'Approve access'}
      </button>
    </div>
  </div>;
}
