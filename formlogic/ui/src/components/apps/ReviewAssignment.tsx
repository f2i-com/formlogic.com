import { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { api } from '../../lib/api';
import { softnWorkspacePath } from '../../lib/hostedAppPaths';

export type Reviewer = { id: string; displayName: string; roleName: string };

export function ReviewerPicker({ app, business, recipe, destination, control, action, value, onChange }: {
  app: string; business: string; recipe: string; destination: string; control: string; action: string;
  value?: Reviewer; onChange: (reviewer?: Reviewer) => void;
}) {
  const [attempt, setAttempt] = useState(0);
  const [options, setOptions] = useState<Reviewer[] | null>();
  useEffect(() => {
    let current = true;
    void api.workspace<{ reviewers: Reviewer[] }>(app, { operation:'reviewers', business, recipe, destination })
      .then(result => {
        if (current) setOptions(result.data?.reviewers ?? null);
      }, () => { if (current) setOptions(null); });
    return () => { current = false; };
  }, [app, business, destination, recipe, attempt]);
  return <div className="min-w-0 space-y-2 sm:col-span-2">
    <label>Independent reviewer
      <select required aria-label="Independent reviewer" className={control} value={value?.id ?? ''} disabled={!options?.length}
        onChange={event => onChange(options?.find(person => person.id === event.target.value))}>
        <option value="">Choose a different member</option>
        {options?.map(person => <option key={person.id} value={person.id}>
          {person.displayName} · {person.roleName}
          {options.some(other => other.id !== person.id && other.displayName === person.displayName &&
            other.roleName === person.roleName) ? ' · ' + person.id.slice(-6) : ''}
        </option>)}
      </select>
    </label>
    <p className="text-sm leading-6">Choose an active member of both apps with permission to view and edit responses. You cannot approve your own request.</p>
    {options === undefined ? <p role="status">Checking membership…</p> : <>
      {options === null ? <p role="alert">Unable to check eligible reviewers.</p> : !options.length &&
        <p role="status">No eligible reviewers. Check active membership and permissions in the{' '}
          <Link to={softnWorkspacePath(app, 'members')} className="underline">source app</Link> and{' '}
          <Link to={softnWorkspacePath(destination, 'members')} className="underline">receiving app</Link>.
          {' '}Use a dedicated role on each app. App-wide response permissions cover every response and every member of that role.{' '}
          <Link to={'/apps/' + encodeURIComponent(app) + '/roles'} target="_blank" rel="noopener" className="underline">Source roles</Link>{' · '}
          <Link to={'/apps/' + encodeURIComponent(destination) + '/roles'} target="_blank" rel="noopener" className="underline">Receiving roles</Link>{' '}(open in new tabs)
        </p>}
      <button className={action} type="button" onClick={() => {
        setOptions(undefined);
        onChange(undefined);
        setAttempt(n => n + 1);
      }}>Refresh reviewers</button>
    </>}
  </div>;
}

export function ReviewerAddress({ destination, link, action }: { destination:string; link:string; action:string }) {
  const address = window.location.origin + '/apps/' + encodeURIComponent(destination) + '/review/' + encodeURIComponent(link);
  const field = useRef<HTMLInputElement>(null);
  const [feedback, setFeedback] = useState('');
  const copy = async () => {
    try {
      await navigator.clipboard.writeText(address);
      setFeedback('Review link copied');
    } catch {
      field.current?.select();
      setFeedback('Select and copy this link manually.');
    }
  };
  return <div className="min-w-0 space-y-2">
    <p>Share this link privately with the assigned reviewer. They need to sign in. Copying the link grants no access.</p>
    <div className="flex flex-wrap gap-2">
      <input ref={field} aria-label="Reviewer link" className="min-h-10 w-full min-w-0 flex-1 basis-56 rounded-lg border border-slate-300 bg-transparent px-2 text-sm"
        readOnly value={address} onFocus={event => event.currentTarget.select()}/>
      <button className={action} type="button" onClick={() => void copy()}>Copy review link</button>
    </div>
    <p role="status" className="text-sm">{feedback}</p>
  </div>;
}
