import { useEffect, useState } from 'react';
import { ArrowUpRight, CalendarDays, ChevronRight, Plus, RefreshCw } from 'lucide-react';
import { api } from '../../lib/api';
import { Modal } from '../ui/Modal';
import { formId } from './receptionistForms';
import { receptionistProfile } from './receptionistProfile';

type Props = { id: string; slug: string; name: string; manifest?: string };
type Visit = { id: string; date: string; time: string; minutes?: number; service: string; caller: string; notes: string; confirmed: boolean };
type Agenda = { form: string; visits: Visit[]; failed?: boolean };
const zone = Intl.DateTimeFormat().resolvedOptions().timeZone;
const clock = new Intl.DateTimeFormat('sv-SE', {
  timeZone: zone, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit',
});
const day = new Intl.DateTimeFormat('en-AU', { timeZone: 'UTC', weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });
const dateLabel = (date: string) => day.format(new Date(date));
const text = (s: unknown) => typeof s === 'string' ? s.trim() : '';

function visit(raw: unknown, now: string): Visit | undefined {
  const row = raw as { id?: unknown; answers?: Record<string, unknown> } | null;
  const a = row?.answers;
  if (!a || !text(row?.id) || (a.status !== 'confirmed' && a.status !== 'requested')) return;
  const date = text(a.date), time = text(a.time).slice(0, 5);
  if (!/^\d{4}-\d\d-\d\d$/.test(date) || !Number.isFinite(Date.parse(date)) || new Date(date).toISOString().slice(0, 10) !== date ||
      (time && !/^([01]\d|2[0-3]):[0-5]\d$/.test(time)) || date + ' ' + (time || '23:59') < now) return;
  const length = Number(a.duration_minutes);
  return { id: text(row?.id), date, time, minutes: Number.isInteger(length) && length > 0 && length <= 1440 ? length : undefined,
    service: text(a.service) || 'Appointment', caller: text(a.caller_name), notes: text(a.notes), confirmed: a.status === 'confirmed' };
}

// Match the original catalogue profile, including older manifests without an ID.
// The generic fallback for an unrelated native project must not start polling.
export function AppointmentCalendar(props: Props) {
  if (!receptionistProfile(props.name, props.manifest).acceptsAppointments) return null;
  return <OwnerAgenda key={props.id + ':' + props.slug} {...props} />;
}

function OwnerAgenda({ id, slug, name }: Props) {
  const [agenda, setAgenda] = useState<Agenda>();
  const [open, setOpen] = useState(false);
  const [refreshing, setRefreshing] = useState(false);
  const [version, setVersion] = useState(0);
  const refresh = () => setVersion(v => v + 1);

  useEffect(() => {
    let active = true, busy = false, form = '', discovered = 0;
    let timer: ReturnType<typeof setTimeout>;
    async function load(discover: boolean) {
      if (!active || busy || document.visibilityState === 'hidden') return;
      busy = true;
      clearTimeout(timer);
      if (discover) setRefreshing(true);
      try {
        if (discover || Date.now() - discovered >= 60000) {
          const { data, error } = await api.getAppForms(id);
          if (!active) return;
          if (!data || error) throw new Error();
          discovered = Date.now();
          form = (formId(data.forms, 'calls') && formId(data.forms, 'appointments')) || '';
          if (!form) {
            setOpen(false);
            setAgenda(undefined);
            return;
          }
        }
        const now = clock.format(new Date());
        const visits: Visit[] = [];
        for (let offset = 0; ; ) {
          const { data, error } = await api.getAppResponses(slug, form, { limit: 100, offset, answersGte: { date: now.slice(0, 10) } });
          if (!active) return;
          if (!data || error || data.scope !== 'all') throw new Error();
          for (const row of data.responses) {
            const appointment = visit(row, now);
            if (appointment) visits.push(appointment);
          }
          offset += data.responses.length;
          if (!data.responses.length || offset >= data.count || !data.count) break;
        }
        visits.sort((a, b) => (a.date + (a.time || '24:00')).localeCompare(b.date + (b.time || '24:00')));
        setAgenda({ form, visits });
      } catch {
        if (active) setAgenda(old => old && { form: old.form, visits: [], failed: true });
      } finally {
        busy = false;
        if (active) {
          setRefreshing(false);
          timer = setTimeout(() => void load(!form), form ? 5000 : 60000);
        }
      }
    }
    const discover = () => void load(true);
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
  }, [id, slug, version]);

  if (!agenda) return null;
  const { form, visits, failed } = agenda;
  const next = visits[0];
  const base = '/app/' + encodeURIComponent(slug) + '/form/' + encodeURIComponent(form);
  const action = 'inline-flex min-h-11 shrink-0 items-center justify-center gap-1.5 rounded-lg px-3 text-sm font-semibold focus-visible:outline focus-visible:outline-offset-2';
  return <>
    <aside aria-label="Aokie appointments" className="flex shrink-0 items-center gap-2 border-b border-emerald-900/15 bg-[#f3f8f5] px-3 py-2 text-[#174e41] sm:gap-3 sm:px-6">
      <CalendarDays aria-hidden className="hidden size-5 shrink-0 sm:block" />
      <div className="min-w-0 flex-1" role="status" aria-live="polite" aria-atomic="true">
        <strong className="text-sm">Appointments</strong>
        <p className="truncate text-xs sm:text-sm">{failed ? 'Calendar unavailable' : next ?
          (next.confirmed ? 'Next' : 'Requested') + ' · ' + dateLabel(next.date) + ' · ' + (next.time || 'Time to agree') + ' · ' + next.service :
          'No upcoming appointments'}</p>
      </div>
      <button type="button" aria-haspopup="dialog" className={action + ' bg-[#174e41] text-white hover:bg-[#103c32]'} onClick={() => { setOpen(true); refresh(); }}>
        View calendar <ChevronRight aria-hidden className="size-4" />
      </button>
    </aside>
    {open && <Modal isOpen title="Appointments" description={name + ' · ' + zone.replaceAll('_', ' ')} onClose={() => setOpen(false)} size="xl"
      footer={<div className="flex flex-wrap items-center justify-between gap-2">
        <button type="button" className={action + ' text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-slate-800'} disabled={refreshing} onClick={refresh}>
          <RefreshCw aria-hidden className={'size-4 ' + (refreshing ? 'motion-safe:animate-spin' : '')} /> Refresh
        </button>
        <a href={base + '?new=1'} target="_blank" rel="noopener noreferrer" className={action + ' bg-[#174e41] text-white hover:bg-[#103c32]'}>
          <Plus aria-hidden className="size-4" /> Add or block time <ArrowUpRight aria-hidden className="size-4" />
        </a>
      </div>}>
      <div className="px-4 py-4 sm:px-6">
      <p className="text-sm leading-5 text-gray-600 dark:text-gray-300">To block time, enter a start time and duration and choose Confirmed. A date without a start time blocks the whole day.</p>
      {failed ? <p role="alert" className="mt-5 text-sm text-amber-700 dark:text-amber-300">Couldn’t load appointments. Refresh to try again.</p> :
        !visits.length ? <p className="py-10 text-center text-sm text-gray-500">No upcoming appointments</p> :
        <ol aria-label="Upcoming appointments" className="mt-4 divide-y divide-slate-200/60 dark:divide-slate-700/60">
          {visits.map((item, i) => <li key={item.id}>
            {item.date !== visits[i - 1]?.date && <h3 className="mt-4 rounded-lg bg-gray-100 px-3 py-2 text-sm font-semibold text-gray-700 dark:bg-slate-800 dark:text-gray-200">{dateLabel(item.date)}</h3>}
            <a href={base + '/responses/' + encodeURIComponent(item.id)} target="_blank" rel="noopener noreferrer"
              className="flex gap-3 rounded-lg px-2 py-4 text-sm hover:bg-emerald-50/60 focus-visible:outline dark:hover:bg-slate-800 sm:px-3">
              <div className="w-14 shrink-0 tabular-nums">
                <strong>{item.time || 'TBC'}</strong>
                {item.minutes && <div className="mt-1 text-xs text-gray-500 dark:text-gray-400">{item.minutes} min</div>}
              </div>
              <div className="min-w-0 flex-1 border-l-2 border-emerald-700/25 pl-3 [overflow-wrap:anywhere]">
                <div className="flex flex-wrap items-center gap-2">
                  <strong>{item.service}</strong>
                  <span className={'rounded-full px-2 py-0.5 text-xs font-medium ' + (item.confirmed ? 'bg-emerald-100 text-emerald-900' : 'bg-amber-100 text-amber-900')}>{item.confirmed ? 'Confirmed' : 'Requested'}</span>
                </div>
                {item.caller && <div className="mt-1">{item.caller}</div>}
                {item.notes && <p className="mt-1 whitespace-pre-wrap text-xs leading-5 text-gray-600 dark:text-gray-300">{item.notes}</p>}
              </div>
              <span className="flex shrink-0 items-center gap-1 self-start text-xs font-semibold text-emerald-800 dark:text-emerald-300">
                <span className="sr-only sm:not-sr-only">Review</span><ArrowUpRight aria-hidden className="size-4" />
              </span>
            </a>
          </li>)}
        </ol>}
      </div>
    </Modal>}
  </>;
}
