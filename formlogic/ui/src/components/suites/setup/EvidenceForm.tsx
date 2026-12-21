import { useState, type FormEvent } from 'react';
import { ArrowRight, ChevronLeft } from 'lucide-react';
import type { Description, Evidence, FormInfo, Pair } from './client';
import { Check, Fields } from './Fields';
import { answers, day, validReference, type Draft } from './model';

const durations = [
  [5,'5 minutes'], [15,'15 minutes'], [30,'30 minutes'], [60,'1 hour'], [120,'2 hours'],
  [240,'4 hours'], [480,'8 hours'], [720,'12 hours'], [1440,'24 hours'],
  [2880,'2 days'], [4320,'3 days'], [10080,'7 days'],
] as const;

export function Summary({ lines }: { lines: string[] }) {
  return !!lines.length && <ul className="su-note su-stack">
    {lines.map((line, index) => <li key={index}>{line}</li>)}
  </ul>;
}

interface Props {
  info: Description;
  form: FormInfo;
  pair: Pair;
  reviewer: string;
  pending: boolean;
  back: () => void;
  review: (payload: Evidence) => void;
}

export function EvidenceForm({ info, form, pair, reviewer, pending, back, review }: Props) {
  const authority = info.kind === 'authority';
  const print = info.route === 'C253' || info.route === 'C260';
  const [duration, setDuration] = useState(print ? 2880 : 60);
  const [evidence, setEvidence] = useState('');
  const [period, setPeriod] = useState('');
  const [draft, setDraft] = useState<Draft>({});
  const [confirmSite, setSite] = useState(false);
  const [confirmEvidence, setChecked] = useState(false);
  const [confirmOpenPeriod, setOpen] = useState(false);
  const [confirmNoDuplicate, setUnique] = useState(false);
  const [error, setError] = useState('');
  const complete = confirmSite && confirmEvidence && (!info.finance || (confirmOpenPeriod && confirmNoDuplicate));
  function submit(event: FormEvent) {
    event.preventDefault();
    if (pending || !complete) return;
    if (!validReference(evidence.trim(), authority)) {
      setError('Use a short evidence code starting with a letter or number. Check the allowed characters under the field.');
      return;
    }
    if (info.finance && !day(period)) {
      setError('Choose the accounting period end date from the open ledger.');
      return;
    }
    let values: Evidence['answers'];
    try {
      values = answers(form.fields, draft);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : 'Check all the evidence fields.');
      return;
    }
    setError('');
    // Editing a preview requires fresh owner checks. Keep original entered details in memory only.
    setSite(false);
    setChecked(false);
    setOpen(false);
    setUnique(false);
    review({
      ...pair, ...(!authority && { reviewer }), answers: values, revision: form.revision,
      evidence: evidence.trim(), expires: Math.floor(Date.now() / 1000) + duration * 60,
      confirmSite: true, confirmEvidence: true,
      ...(info.finance && { period, confirmOpenPeriod: true as const, confirmNoDuplicate: true as const }),
    });
  }

  return <form autoComplete="off" onSubmit={submit}>
    <fieldset className="su-stack min-w-0" disabled={pending}>
      <Summary lines={form.summary}/>
      <Fields fields={form.fields} draft={draft} onChange={setDraft}/>
      <div className="su-setup-grid">
        <label>
          <span className="font-semibold">Evidence reference</span>
          <input className="su-field" data-testid="setup-evidence" required maxLength={64} spellCheck={false}
            autoComplete="off" value={evidence} onChange={event => setEvidence(event.target.value)}/>
          <span className="su-sub">Use a local document code without names or personal details. Letters, numbers, dots,
            underscores{authority ? ', slashes' : ''} and hyphens are allowed.</span>
        </label>
        <label>
          <span className="font-semibold">{authority ? 'Evidence review window' : 'Access duration'}</span>
          <select className="su-field" value={duration} data-testid="setup-expiry"
            onChange={event => setDuration(Number(event.target.value))}>
            {durations.filter(([minutes]) => authority || minutes <= 1440)
              .map(([minutes, label]) => <option key={minutes} value={minutes}>{label}</option>)}
          </select>
          <span className="su-sub">{print ? 'The approval must cover the full delivery day.' : 'The time limit starts when you request a preview.'}</span>
        </label>
        {info.finance && <label><span className="font-semibold">Accounting period end</span>
          <input className="su-field" type="date" data-testid="setup-period" required value={period}
            onChange={event => setPeriod(event.target.value)}/>
        </label>}
      </div>
      <div className="grid">
        <Check name="setup-site" value={confirmSite} onChange={setSite}>I verified the records belong to {info.site}.</Check>
        <Check name="setup-confirm-evidence" value={confirmEvidence} onChange={setChecked}>
          I checked the original evidence and have permission to use it for this purpose.
        </Check>
        {info.finance && <>
          <Check name="setup-open-period" value={confirmOpenPeriod} onChange={setOpen}>
            I verified this accounting period is open.
          </Check>
          <Check name="setup-no-duplicate" value={confirmNoDuplicate} onChange={setUnique}>
            I checked for duplicate entries, including those in other systems.
          </Check>
        </>}
      </div>
      {error && <p role="alert">{error}</p>}
      <div className="su-row su-spread">
        <button className="su-link" type="button" onClick={back}><ChevronLeft size={16} aria-hidden="true"/>Change records</button>
        <button className="su-btn su-primary" data-testid="setup-preview" type="submit" disabled={!complete}>
          {pending ? 'Checking…' : 'Preview details'}<ArrowRight size={16} aria-hidden="true"/>
        </button>
      </div>
    </fieldset>
  </form>;
}
