import { useEffect, useState, type FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { ArrowUpRight, ChevronLeft, Clock3, PawPrint } from 'lucide-react';
import { api } from '../../lib/api';
import { appointment, confirmWalk, findWalk, saveWalk, walkNotes, walkSuggestion, type Appointment, type SavedWalk } from './walkBooking';
import { supportsSourceLookup } from './receptionistForms';
import type { App } from '../../types/app';
import { Button } from '../ui/Button';
import { Input } from '../ui/Input';
import { Modal } from '../ui/Modal';
import { Textarea } from '../ui/Textarea';
import { CallNotes, RequestList, RequestRow, ReviewMessage } from './RequestReview';
import { requestTime, useReviewExit } from './useReviewExit';

const pageSize = 20;
type Props = {
  app: Pick<App, 'id' | 'slug' | 'name'>;
  appointments: string;
  manifest?: string;
  onClose: () => void;
  inSchedule?: boolean;
  pendingKey?: string;
  onConfirmed?: () => void;
};

export function WalkRequests({ app, appointments, manifest, onClose, inSchedule, pendingKey, onConfirmed }: Props) {
  const canRecover = supportsSourceLookup(manifest, 'dog-walking');
  const [walk, setWalk] = useState<SavedWalk | null>();
  const [rows, setRows] = useState<Appointment[]>([]);
  const [selected, setSelected] = useState<Appointment>();
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [offset, setOffset] = useState(0);
  const [reload, setReload] = useState(0);
  const [notice, setNotice] = useState('');
  const [error, setError] = useState('');
  const [more, setMore] = useState(false);
  const exit = useReviewExit(onClose, () => refresh(offset), busy);
  const [start, setStart] = useState('');
  const [minutes, setMinutes] = useState(0);
  const [dog, setDog] = useState('');
  const [suburb, setSuburb] = useState('');
  const base = '/app/' + encodeURIComponent(app.slug);

  const inspecting = !!selected;
  useEffect(() => {
    if (inspecting) return;
    let active = true;
    void api.getAppResponses(app.slug, appointments, { answersEq: { status: 'requested' }, limit: pageSize + 1, offset })
      .then(({ data, error }) => {
        if (!active) return;
        if (!data || error) throw new Error(error || 'Could not load appointments.');
        setRows(data.responses.slice(0, pageSize).map(appointment).filter((row): row is Appointment => row !== null));
        setMore(data.responses.length > pageSize);
      })
      .catch(err => { if (active) setError(err.message || 'Could not load appointments.'); })
      .finally(() => { if (active) setLoading(false); });
    return () => { active = false; };
  }, [app.slug, appointments, offset, reload, pendingKey, inspecting]);

  function refresh(next: number) {
    setSelected(undefined);
    setWalk(undefined);
    setRows([]);
    setMore(false);
    setError('');
    setLoading(true);
    setOffset(next);
    setReload(n => n + 1);
  }

  async function review(row: Appointment) {
    if (busy) return;
    setSelected(row);
    setWalk(undefined);
    setStart(row.answers.time.slice(0, 5));
    setMinutes(0);
    setDog('');
    setSuburb('');
    setNotice('');
    setError('');
    setBusy(true);
    try {
      setWalk(canRecover ? await findWalk(app.slug, row.id) : null);
    } catch {
      setError('Could not check for an existing walk. Check the schedule or try again.');
    } finally { setBusy(false); }
  }

  async function confirm(values?: FormData) {
    if (!selected || busy || exit.prompt || walk === undefined || (walk && walk.status !== 'confirmed')) return;
    if (!walk && !values) return;
    setBusy(true);
    setError('');
    setNotice('');
    let stored = false;
    try {
      const booking = walk ?? await saveWalk(app.slug, appointments, selected, values!);
      stored = true;
      await confirmWalk(app.slug, appointments, selected, booking, canRecover);
      exit.reset();
      setNotice('Walk booked and the appointment marked confirmed. Let the caller know. No message was sent here.');
      refresh(0);
      onConfirmed?.();
    } catch (err) {
      const message = err instanceof Error && !(err instanceof SyntaxError) ? err.message : 'Check the schedule before retrying.';
      if (stored) {
        exit.reset();
        refresh(0);
        setError('The walk is on the schedule. ' + message + (canRecover
          ? ' Review it again to update Aokie only.' : ' Check the appointment in the front desk.'));
      } else setError(message);
    } finally { setBusy(false); }
  }

  function book(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    void confirm(new FormData(event.currentTarget));
  }

  const a = selected?.answers;
  const [hour, minute] = start.split(':').map(Number);
  const end = hour * 60 + minute + minutes;
  const endsAt = String(Math.floor(end / 60)).padStart(2, '0') + ':' + String(end % 60).padStart(2, '0');
  const input = 'min-h-11 min-w-0 max-sm:text-base';
  const heading = 'mb-3 flex items-center gap-2 text-base font-semibold tracking-tight text-slate-900 dark:text-white';
  return <Modal isOpen title={walk ? 'Check saved walk' : a ? 'Book a dog walk' : 'Review walk requests'} description={app.name} onClose={exit.close} showCloseButton={!busy} size={a && walk === null ? 'full' : 'xl'}
    footer={exit.prompt || <div className="flex flex-wrap items-center justify-between gap-2">
      {a && error && <div className="max-h-[20dvh] w-full overflow-auto [overflow-wrap:anywhere]"><ReviewMessage error>{error}</ReviewMessage></div>}
      {!a && !inSchedule && <Link className="inline-flex min-h-10 items-center gap-1 text-sm font-medium text-primary-700 hover:underline dark:text-primary-300"
        to={base} target="_blank" rel="noopener noreferrer">Open schedule <ArrowUpRight className="size-4" aria-hidden /></Link>}
      <Button variant="outline" disabled={busy} leftIcon={a ? <ChevronLeft className="size-4" /> : undefined} onClick={a ? exit.back : exit.close}>{a ? 'Back' : 'Close'}</Button>
      {walk?.status === 'confirmed' && <Button isLoading={busy} onClick={() => void confirm()}>Update Aokie only</Button>}
      {a && walk === null && <Button form="book-walk" type="submit" disabled={end > 1440} isLoading={busy} leftIcon={<PawPrint className="size-4" aria-hidden />}>Confirm walk</Button>}
    </div>}>
    <div className="space-y-4 p-4 text-sm leading-5 text-slate-700 [overflow-wrap:anywhere] dark:text-slate-300 sm:p-6">
      {notice && <ReviewMessage>{notice}</ReviewMessage>}
      {loading ? <p role="status">Checking appointment requests…</p> : a && selected ? walk === undefined ?
        busy ? <p role="status">Checking the schedule for an existing walk…</p> :
          <Button variant="outline" onClick={() => void review(selected)}>Retry check</Button>
        : walk ? <>
          <section className="space-y-2 rounded-xl border border-slate-200 p-4 dark:border-slate-700">
            <h3 className={heading}><PawPrint aria-hidden className="size-4" />{walk.dog_name} · {walk.suburb}</h3>
            <p className="font-semibold tabular-nums">{requestTime(walk.walk_date, walk.start_time)} · {walk.minutes} minutes</p>
            <p>{walk.client_name} · {walk.phone}</p>
            {walk.notes && <p className="whitespace-pre-wrap">{walk.notes}</p>}
          </section>
          {walk.status === 'confirmed' ?
            <p>This walk is already booked. Check the details against the request. Updating Aokie uses the saved date and time and leaves the schedule unchanged.</p> :
            <ReviewMessage error>This walk was {walk.status}. Check the appointment in Aokie before contacting the caller.</ReviewMessage>}
          <p><strong>Requested</strong> · {a.caller_name || a.phone} · {requestTime(a.date, a.time)}</p>
          <CallNotes form={appointments} base={base} notes={walkNotes(a.notes, a.call_id)} callId={a.call_id} />
          <Link className="inline-flex min-h-10 items-center gap-1 font-medium text-primary-700 hover:underline dark:text-primary-300"
            to={base} target="_blank" rel="noopener noreferrer">Open schedule <ArrowUpRight className="size-4" aria-hidden /></Link>
        </> :
        <form id="book-walk" className="grid min-w-0 gap-5 md:grid-cols-2 md:gap-7" onSubmit={book} onChange={() => { exit.edit(); setError(''); }}>
          <div className="min-w-0 space-y-4">
            <CallNotes form={appointments} base={base} notes={walkNotes(a.notes, a.call_id)} callId={a.call_id}
              reviewDetails={turns => {
                if (dog || suburb || minutes) return null;
                const details = walkSuggestion(turns);
                if (!details) return null;
                return <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-white p-3 dark:bg-slate-900">
                  <p className="font-medium">{details.dog} · {details.suburb} · {details.minutes} minutes</p>
                  <Button size="sm" type="button" disabled={busy} onClick={() => {
                    setDog(details.dog);
                    setSuburb(details.suburb);
                    setMinutes(details.minutes);
                    setError('');
                    exit.edit();
                  }}>Use walk details</Button>
                </div>;
              }} />
            <fieldset disabled={busy} className="grid min-w-0 gap-3">
              <legend className={heading}><PawPrint className="size-4 text-primary-600 dark:text-primary-300" aria-hidden />Dogs and pickup</legend>
              <Input required className={input} name="dog_name" value={dog} onChange={e => setDog(e.target.value)} label="Dog names" maxLength={100} />
              <Input required className={input} name="suburb" value={suburb} onChange={e => setSuburb(e.target.value)} label="Suburb" maxLength={100} />
              <Textarea className="max-sm:text-base" label="Handling notes" name="notes" rows={2} maxLength={600} hint="Leave out keys and access codes." />
            </fieldset>
          </div>
          <fieldset disabled={busy} className="min-w-0 space-y-3">
            <legend className={heading}><Clock3 className="size-4 text-primary-600 dark:text-primary-300" aria-hidden />Time and contact</legend>
            <p>{a.service || 'Check the requested service'} · {requestTime(a.date, a.time)}</p>
            <div className="grid gap-3 min-[420px]:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)]">
              <Input required className={input} name="walk_date" type="date" label="Walk date" defaultValue={a.date} />
              <Input required className={input} name="start_time" type="time" label="Start time" value={start} onChange={e => setStart(e.target.value)} />
            </div>
            <label className="block font-medium">Duration
              <select required name="minutes" value={minutes || ''} onChange={e => setMinutes(Number(e.target.value))}
                className="mt-1.5 block min-h-11 w-full rounded-lg border border-slate-300 bg-white px-2 text-base dark:border-slate-700 dark:bg-slate-900 sm:text-sm">
                <option value="">Choose length</option>
                {[30, 45, 60].map(n => <option key={n} value={n}>{n} minutes</option>)}
              </select>
            </label>
            {minutes > 0 && start && (end > 1440 ? <ReviewMessage error>Choose a walk that finishes by midnight.</ReviewMessage> :
              <p role="status" className="font-medium tabular-nums text-primary-700 dark:text-primary-300">Walk ends at {endsAt}. Allow time for travel.</p>)}
            <Input required className={input} name="client_name" label="Client name" defaultValue={a.caller_name} maxLength={100} />
            <Input required className={input} name="phone" type="tel" label="Callback number" defaultValue={a.phone} maxLength={32} />
            <p className="text-slate-600 dark:text-slate-400">Confirming checks the schedule and updates Aokie. Contact the caller yourself. Keep later changes in sync in both apps.</p>
          </fieldset>
        </form> :
        <RequestList heading="Pending appointments" empty={!rows.length && !error ? 'No pending appointments here.' : ''}
          more={more} offset={offset} pageSize={pageSize} refresh={refresh}>
          {rows.map(row => <RequestRow key={row.id} name={row.answers.caller_name || row.answers.phone}
            summary={row.answers.service || 'Check requested service'} schedule={requestTime(row.answers.date, row.answers.time)}>
            <Button variant="secondary" onClick={() => void review(row)}>Review</Button>
          </RequestRow>)}
        </RequestList>}
      {!a && error && <ReviewMessage error>{error}</ReviewMessage>}
    </div>
  </Modal>;
}
