import { useEffect, useState } from 'react';
import { ChevronRight, PhoneIncoming, RefreshCw } from 'lucide-react';
import { api } from '../../lib/api';
import { foodRequest, suggestedLines } from './foodTicket';
import { FoodOrderRequests } from './FoodOrderRequests';
import { WalkRequests } from './WalkRequests';
import { appointment } from './walkBooking';
import { formId } from './receptionistForms';
import { requestTime } from './useReviewExit';

type Props = { id: string; slug: string; name: string; manifest: string; kind: 'food-orders' | 'dog-walking' };
type Inbox = { form: string; count: number; summary: string; schedule: string; key: string };

// Keep calls in FormLogic. Only send the approved fields to the native app.
export function PhoneRequests({ id, slug, name, manifest, kind }: Props) {
  const kitchen = kind === 'food-orders';
  const [failed, setFailed] = useState(false);
  const [checking, setChecking] = useState(false);
  const [inbox, setInbox] = useState<Inbox>();
  // Pin an open review to the form it started on, even if a different desk is linked.
  const [reviewForm, setReviewForm] = useState('');
  const [revision, setRevision] = useState(0);
  const refresh = () => setRevision(value => value + 1);

  useEffect(() => {
    let active = true;
    let busy = false;
    let form = '';
    let lastDiscovery = 0;
    let timer: ReturnType<typeof setTimeout>;
    async function check(discover: boolean) {
      if (!active || busy || document.visibilityState === 'hidden') return;
      clearTimeout(timer);
      busy = true;
      let retry = false;
      if (discover) setChecking(true);
      try {
        if (discover || !form || Date.now() - lastDiscovery >= 60000) {
          const { data, error } = await api.getAppForms(id);
          if (!active) return;
          if (error || !data) throw new Error();
          lastDiscovery = Date.now();
          form = (kitchen ? formId(data.forms, 'orders') :
            formId(data.forms, 'calls') && formId(data.forms, 'appointments')) || '';
          if (!form) {
            setInbox(undefined);
            setFailed(false);
            return;
          }
        }
        const answersEq: Record<string, string> = kitchen ?
          { status: 'new', source: 'call', order_app_id: id } : { status: 'requested' };
        const { data, error } = await api.getAppResponses(slug, form, { answersEq, limit: 21 });
        if (!active) return;
        if (error || !data) throw new Error();
        const rows = data.responses.map(row => kitchen ? foodRequest(row, id) : appointment(row))
          .filter(row => row !== null);
        const first: Record<string, string> | undefined = rows[0]?.answers;
        const items = kitchen && first && suggestedLines(first.order_items, []).filter(line => line.requested)
          .map(line => (line.quantity || '?') + ' × ' + line.requested).join(' · ');
        // Same-ID corrections should also refresh an open list. Editors retain their draft.
        const key = JSON.stringify(rows);
        const summary = kitchen ? items || 'Check requested items' : 'Walk request';
        const schedule = !first ? '' : kitchen ? requestTime(first.pickup_date, first.pickup_time, true)
          : requestTime(first.date, first.time, true);
        setInbox(old => old?.form === form && old.key === key ? old : { form, count: rows.length, summary, schedule, key });
        setFailed(false);
      } catch {
        if (active) {
          retry = true;
          form = '';
          setInbox(undefined);
          setFailed(true);
        }
      } finally {
        busy = false;
        if (active) {
          setChecking(false);
          if (form || retry) timer = setTimeout(() => void check(false), retry ? 15000 : 5000);
        }
      }
    }
    const discover = () => void check(true);
    discover();
    window.addEventListener('focus', discover);
    window.addEventListener('online', discover);
    document.addEventListener('visibilitychange', discover);
    return () => {
      active = false;
      clearTimeout(timer);
      window.removeEventListener('focus', discover);
      window.removeEventListener('online', discover);
      document.removeEventListener('visibilitychange', discover);
    };
  }, [id, slug, kitchen, revision]);

  const count = inbox?.count ?? 0;
  const waiting = count > 0;
  const title = kitchen ? 'Phone orders' : 'Walk requests';
  const review = {
    app: { id, name, slug }, manifest, pendingKey: inbox?.form === reviewForm ? inbox?.key : undefined,
    onConfirmed: refresh, onClose: () => { setReviewForm(''); refresh(); },
  };
  return <>
    {(inbox || failed) && <aside aria-label={kitchen ? 'Aokie phone orders' : 'Aokie walk requests'}
      className={'flex shrink-0 items-center gap-2 border-b px-3 py-2 text-sm sm:gap-3 sm:px-6 ' +
        (failed ? 'border-amber-300 bg-amber-50 text-amber-950' : waiting ? 'border-[#123f34] bg-[#174e41] text-white' : 'border-[#dcded5] bg-[#fffefa] text-[#173e36]')}>
      <PhoneIncoming aria-hidden className="hidden size-5 shrink-0 min-[400px]:block" />
      <div className="min-w-0 flex-1" role="status" aria-live="polite" aria-atomic="true">
        <div className="flex flex-wrap items-baseline gap-x-2 gap-y-0.5">
          <strong>{title}</strong>
          <span className={'text-xs font-medium ' + (waiting ? 'rounded-full bg-white/15 px-2 py-0.5' : '')}>
            {failed ? 'Could not check Aokie' : waiting ? (count > 20 ? '20+' : count) + ' awaiting review' :
              checking ? 'Checking Aokie…' : 'No requests waiting'}
          </span>
        </div>
        {waiting && inbox && <div className="mt-0.5 flex flex-wrap gap-x-2 text-xs text-emerald-50 sm:text-sm">
          <span className="tabular-nums">{inbox.schedule}</span>
          {kitchen && <span className="truncate font-medium">{inbox.summary}</span>}
        </div>}
      </div>
      <button type="button" disabled={checking && !waiting} onClick={waiting && inbox ? () => setReviewForm(inbox.form) : refresh}
        className={'inline-flex min-h-11 shrink-0 items-center gap-1 rounded-lg px-3 text-sm font-semibold focus-visible:outline focus-visible:outline-offset-2 ' +
          (waiting ? 'bg-white text-[#174e41] hover:bg-emerald-50' : 'hover:bg-black/5')}>
        {waiting ? <>Review <ChevronRight aria-hidden className="size-4" /></> :
          <>{failed ? 'Retry' : 'Check now'} <RefreshCw aria-hidden className={'size-4 ' + (checking ? 'motion-safe:animate-spin' : '')} /></>}
      </button>
    </aside>}
    {reviewForm && (kitchen ? <FoodOrderRequests {...review} inKitchen orders={reviewForm} /> :
      <WalkRequests {...review} inSchedule appointments={reviewForm} />)}
  </>;
}
