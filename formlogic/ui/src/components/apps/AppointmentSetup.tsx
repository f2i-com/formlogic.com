import { useState } from 'react';
import { CalendarClock, ChevronDown } from 'lucide-react';
import { api } from '../../lib/api';
import type { App } from '../../types/app';
import { Button } from '../ui/Button';
import { reviewMarker, suggestedBrief, type ReceptionistProfile } from './receptionistProfile';
import { readSettings, type Saved } from './receptionistSettings';
import { appointmentBrief, appointmentDefaults, barberSettings, hoursValid, savedHours, type BarberSettings } from './appointmentSettings';
import { binding, blankSelection, resourceList, savedSelection, selectionName, type Selection, type ResourceList, type ResourceDesk } from './appointmentResources';

const field = 'mt-1 block min-h-10 w-full min-w-0 rounded-lg border border-slate-300 bg-white px-2 text-base text-slate-900 dark:border-slate-600 dark:bg-slate-900 dark:text-white sm:text-sm';
type Props = {
  desk: App; app: App; profile: ReceptionistProfile; settings: string; appointments: string; barber: boolean;
  recheck: () => Promise<boolean>; busy: boolean; setBusy: (v: boolean) => void; resource?: ResourceDesk;
};
export function AppointmentSetup({ recheck, desk, app, profile, settings, appointments, barber, busy, setBusy, resource }: Props) {
  const [saved, setSaved] = useState<Saved | null>();
  const [draftHours, setHours] = useState(() => appointmentDefaults(profile));
  const [list, setList] = useState<ResourceList>();
  const [choice, setChoice] = useState<Selection>();
  const [shop, setShop] = useState<BarberSettings>();
  const [station, setStation] = useState('');
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const direct = choice && resource;
  const hours = direct && choice ? { ...draftHours, service: selectionName(direct, list, choice) } : draftHours;
  const valid = hoursValid(hours) && (!direct || (hours.minutes >= (direct.extras ? 15 : 10) && hours.timezone === list?.timezone));
  const draft = valid ? appointmentBrief(desk.id, app.id, hours, profile, barber,
    direct && choice ? binding(direct, app.id, choice) : undefined) : '';
  const current = savedHours(saved?.instructions ?? '', desk.id, app.id);
  const savedChoice = savedSelection(saved?.instructions ?? '', app.id, resource);
  const reviewResource = !!(savedChoice && resource && (!list || current?.timezone !== list.timezone ||
    current?.service !== selectionName(resource, list, savedChoice)));
  const ready = !barber || (!!shop?.allow_timed_appointments && !!station && shop.services.some(s => s.service === hours.service));
  async function chooseResource(on: boolean) {
    if (busy || !resource) return;
    setNotice(''); setError('');
    setBusy(true);
    try {
      if (!on) {
        setChoice(undefined);
        setHours(appointmentDefaults(profile));
        return;
      }
      const catalog = await resourceList(app.slug);
      setList(catalog);
      setChoice(blankSelection);
      setHours({ ...draftHours, timezone: catalog.timezone, minutes: resource.kind === 'hire' ? 30 : 60 });
    } catch (e) { setError(e instanceof Error ? e.message : 'Could not check bookable resources.'); }
    finally { setBusy(false); }
  }
  const reviewOnly = profile.mode === 'support' || profile.mode === 'enquiry';
  async function run(action: 'load' | 'save' | 'disable') {
    if (busy) return;
    setBusy(true);
    setError('');
    setNotice('');
    try {
      const before = await readSettings(desk.slug, settings, app.id);
      if (before && before.route !== 'oaiy' && action !== 'disable') throw new Error('Choose OAIY in Receptionist Settings first.');
      if (before && !before.active && action !== 'disable') throw new Error('Activate this receptionist in Receptionist Settings first.');
      const existing = savedHours(before?.instructions ?? '', desk.id, app.id);
      if (before?.instructions.includes('[FormLogic ') && !before.instructions.startsWith(reviewMarker) && !existing) throw new Error('Check the automatic booking lines in Receptionist Settings. Use a dedicated receptionist for this business.');
      if (action === 'load') {
        const form = (await api.getAppForm(desk.slug, appointments)).data?.form as { fields?: { id: string }[] };
        if (!form?.fields?.some(f => f.id === 'duration_minutes')) throw new Error('Upgrade the Aokie Receptionist starter to 1.4 or later.');
        if (barber) {
          const info = await barberSettings(app.slug);
          setShop(info);
          const choice = info.services.find(s => s.service === info.service) ?? info.services[0];
          setStation(info.stations.find(s => s.chair_id === info.chair_id)?.chair_id ?? '');
          setHours({ service: choice?.service ?? '', minutes: choice?.minutes ?? 30, days: info.days,
            start_time: info.start_time, end_time: info.end_time, timezone: info.timezone });
        } else {
          const selected = savedSelection(before?.instructions ?? '', app.id, resource);
          setChoice(selected);
          setHours(existing ?? appointmentDefaults(profile));
          setSaved(before);
          if (selected) {
            setList(undefined);
            setList(await resourceList(app.slug));
          }
        }
        setSaved(before);
        return;
      }
      if (saved === undefined || JSON.stringify(saved) !== JSON.stringify(before)) {
        setSaved(undefined);
        throw new Error('The saved brief changed. Load it again before saving.');
      }
      const enable = action === 'save';
      if (enable && reviewOnly) throw new Error('This brief only captures messages for review.');
      if (enable && (!valid || !ready)) throw new Error('Review the service and hours before saving.');
      if (enable && direct && choice) {
        const latest = await resourceList(app.slug);
        if (latest.timezone !== hours.timezone || selectionName(direct, latest, choice) !== hours.service ||
            latest.accounts.find(a => a.id === choice.account)?.name !== list?.accounts.find(a => a.id === choice.account)?.name) {
          setList(latest);
          throw new Error('The resource list changed. Check your choices before saving.');
        }
      }
      if (!await recheck()) return;
      if (barber && shop) {
        const selected = shop.stations.find(s => s.chair_id === station);
        const config = await barberSettings(app.slug, { ...hours, enabled: enable, version: shop.version,
          barber_id: selected?.barber_id ?? shop.barber_id, chair_id: selected?.chair_id ?? shop.chair_id });
        setShop(config);
        if (config.enabled !== enable) throw new Error('Check the barber schedule before continuing.');
      }
      const instructions = enable ? draft : suggestedBrief(profile);
      const result = before ? await api.updateAppResponse(desk.slug, settings, before.id, { answers: enable ? { instructions, active: 'yes' } : { instructions } }) :
        await api.createAppResponse(desk.slug, settings, { answers: { instructions, call_route: 'oaiy', reply_mode: 'agent',
          greeting: 'Thanks for calling. How can I help you today?', active: 'yes', sms_enabled: 'no' },
          idempotencyKey: 'receptionist-initial-' + settings });
      const after = await readSettings(desk.slug, settings, app.id);
      if (result.error || !result.data || after?.instructions !== instructions) {
        throw new Error('Could not verify the brief. Review the saved settings before taking calls.');
      }
      setSaved(after);
      setNotice((enable ? 'Automatic bookings enabled. ' : 'Automatic bookings off. ') +
        'Choose Save & apply now in Receptionist Settings. Keep the owner’s front desk open and paired with OAIY.');
    } catch (e) { setError(e instanceof Error ? e.message : 'Could not load appointment settings.'); }
    finally { setBusy(false); }
  }
  // Keep previously configured diaries visible and reversible when an
  // owner switches to the current message-only profile.
  if (reviewOnly) return <details>
    <summary className="cursor-pointer py-2 font-medium">Existing staff appointment settings</summary>
    {error && <p role="alert">{error}</p>}
    {notice && <p role="status">{notice}</p>}
    {saved === undefined ? <Button size="sm" disabled={busy} onClick={() => void run('load')}>Check existing diary</Button>
      : current ? <Button size="sm" disabled={busy} onClick={() => void run('disable')}>Turn off automatic bookings</Button>
      : <p>Staff appointments are off.</p>}
  </details>;
  return <details className="group/slots rounded-xl border border-slate-200 dark:border-slate-700">
    <summary className="flex min-h-12 cursor-pointer list-none items-center gap-2 px-3 py-3 font-semibold text-slate-900 dark:text-white [&::-webkit-details-marker]:hidden">
      <CalendarClock className="size-4 text-primary-600" aria-hidden />
      <span className="flex-1">Automatic appointments</span>
      <ChevronDown className="size-4 group-open/slots:rotate-180" aria-hidden />
    </summary>
    <div className="space-y-3 px-3 pb-4 sm:px-4">
      <p>{resource ? 'Choose a staff appointment or reserve a resource directly in this app. Each receptionist can offer one selection at a time.' :
        barber ? 'Check a barber and chair in the shop schedule before confirming a timed appointment.' :
        'Book time with one staff member. Record appointments and time off in the shared Appointments calendar. Some apps also check their own schedules for conflicts. Confirm resources, jobs and class places separately.'}</p>
      <p className="text-xs text-slate-600 dark:text-slate-400">Requires Aokie Receptionist {resource ? '1.4.1' : '1.4'} or later and a paired local Aokie and OAIY installation with appointment tools. Use the OAIY computer’s time zone.</p>
      {saved === undefined ? <Button size="sm" disabled={busy} onClick={() => void run('load')}>Review appointment settings</Button> : <>
        <p className="rounded-lg bg-slate-50 px-3 py-2 font-medium dark:bg-slate-800">{reviewResource ?
          'Review saved resource · The name, availability or time zone changed. Check the selection and apply the settings again.' :
          current && (!barber || shop?.enabled) ?
          'On · ' + current.service + ' · ' + current.minutes + (saved?.instructions.includes('[Appointment resource: hire') ? ' min pickup' : ' min') : 'Off · Staff handle requests'}</p>
        <fieldset disabled={busy} className="min-w-0 space-y-3" onChange={() => { setNotice(''); setError(''); }}>
          {resource && <label className="block">Booking type
            <select className={field} value={direct ? 'resource' : 'staff'} onChange={e => void chooseResource(e.target.value === 'resource')}>
              <option value="staff">Staff appointment</option>
              <option value="resource">{resource.kind === 'hire' ? 'Reserve equipment for one day' : 'Reserve a room directly'}</option>
            </select>
          </label>}
          {direct && choice && <div className="min-w-0 space-y-3 rounded-lg bg-slate-50 p-3 dark:bg-slate-800">
            <p className="text-sm">{direct.help}</p>
            <p className="text-sm">Callers should say the full name below. Manage cancellations in this app and update the shared Appointments calendar.</p>
            {list && (!list.resources.length || (direct.account && !list.accounts.length)) &&
              <p role="status">Set up {list.resources.length ? 'a ' + direct.account?.toLowerCase() : 'an active resource'} in the app first. Then reopen these settings.</p>}
            <label className="block">{direct.label}
              <select className={field} value={choice.resource} onChange={e => setChoice({ ...choice, resource: e.target.value, extra: '' })}>
                <option value="">{list?.resources.length ? 'Choose a resource' : 'No active resources'}</option>
                {list?.resources.map(r => <option key={r.id} value={r.id}>{r.name}</option>)}
              </select>
            </label>
            {direct.account && <label className="block">{direct.account}
              <select className={field} value={choice.account} onChange={e => setChoice({ ...choice, account: e.target.value })}>
                <option value="">{list?.accounts.length ? 'Choose an entry' : 'No eligible entries'}</option>
                {list?.accounts.map(a => <option key={a.id} value={a.id}>{a.name}</option>)}
              </select>
            </label>}
            {direct.extras && <label className="block">Include equipment
              <select className={field} value={choice.extra} onChange={e => setChoice({ ...choice, extra: e.target.value })}>
                <option value="">Room only</option>
                {list?.extras.filter(e => !e.room_id || e.room_id === choice.resource).map(e =>
                  <option key={e.id} value={e.id}>{e.name}</option>)}
              </select>
            </label>}
            {!hours.service ? <p role="status">Choose active, non-demo entries from this app. Staff-managed accounts must have no customer login.</p> :
              <p className="break-words font-medium">Callers can reserve {hours.service}.</p>}
          </div>}
          {barber && shop ? <>
            {!shop.allow_timed_appointments && <p>Enable timed appointments in the barber app first.</p>}
            {!shop.stations.length && <p>Assign an active barber to an available chair in the barber app first.</p>}
            <label className="block">Barber and chair
              <select className={field} value={station} onChange={e => setStation(e.target.value)}>
                <option value="">Choose a station</option>
                {shop.stations.map(s => <option key={s.chair_id} value={s.chair_id}>{s.barber_name} · {s.chair_name}</option>)}
              </select>
            </label>
            <label className="block">Bookable service
              <select className={field} value={hours.service} onChange={e => {
                const service = shop.services.find(s => s.service === e.target.value);
                if (service) setHours({ ...hours, ...service });
              }}>{shop.services.map(s => <option key={s.service} value={s.service}>{s.service} · {s.minutes} min</option>)}</select>
            </label>
          </> : <div className="grid gap-3 sm:grid-cols-[1fr_7rem]">
            <label className="min-w-0">{direct ? 'Name callers hear' : 'Appointment name'}<input className={field} maxLength={64} value={hours.service} readOnly={!!direct}
              onChange={e => setHours({ ...hours, service: e.target.value })} /></label>
            <label>{direct?.kind === 'hire' ? 'Pickup minutes' : 'Minutes'}<input type="number" min={direct?.extras ? 15 : 10} max={240} className={field} value={hours.minutes || ''}
              onChange={e => setHours({ ...hours, minutes: Number(e.target.value) })} /></label>
          </div>}
          <div role="group" aria-label="Working days" className="grid grid-cols-7 gap-1">
            {['Mon','Tue','Wed','Thu','Fri','Sat','Sun'].map((day, i) => {
              const selected = hours.days.includes(i + 1);
              return <button key={day} type="button" aria-pressed={selected} className={'min-h-11 rounded-md border text-xs font-semibold ' +
                (selected ? 'border-primary-700 bg-primary-700 text-white' : 'border-slate-300 dark:border-slate-600')}
                onClick={() => { setNotice(''); setHours({ ...hours, days: selected ? hours.days.filter(d => d !== i + 1) : [...hours.days, i + 1] }); }}>{day}</button>;
            })}
          </div>
          <div className="grid grid-cols-2 gap-3">
            <label>Earliest start<input className={field} type="time" value={hours.start_time} onChange={e => setHours({ ...hours, start_time: e.target.value })} /></label>
            <label>Latest finish<input className={field} type="time" value={hours.end_time} onChange={e => setHours({ ...hours, end_time: e.target.value })} /></label>
          </div>
          <label className="block">Time zone<input className={field} readOnly={!!direct || barber} value={hours.timezone} maxLength={64} onChange={e => setHours({ ...hours, timezone: e.target.value })} /></label>
          {!valid && (!direct || hours.service) && <p>Check the service name (2–64 characters), {direct?.extras ? 15 : 10}–240 minutes, working days, hours and time zone.</p>}
        </fieldset>
        <details className="break-words rounded-lg bg-slate-50 px-3 dark:bg-slate-800">
          <summary className="cursor-pointer py-2 font-medium">Compare current and automatic briefs</summary>
          <p className="font-medium">Current</p><p className="mb-3 whitespace-pre-wrap">{saved?.instructions || 'Default'}</p>
          <p className="font-medium">Automatic</p><p className="whitespace-pre-wrap pb-3">{draft}</p>
        </details>
        <p className="text-xs">Saving replaces the instructions on /{desk.slug}. Your greeting and business information stay the same. Turning off restores the suggested manual brief.</p>
        <div className="flex flex-wrap gap-2">
          <Button size="sm" disabled={busy || !valid || !ready} onClick={() => void run('save')}>{current ? 'Save appointment settings' : 'Enable automatic bookings'}</Button>
          {current && <Button variant="secondary" size="sm" disabled={busy} onClick={() => void run('disable')}>Turn off automatic bookings</Button>}
        </div>
      </>}
      {notice && <p role="status" className="text-emerald-800 dark:text-emerald-300">{notice}</p>}
      {error && <p role="alert" className="text-red-700 dark:text-red-300">{error}</p>}
    </div>
  </details>;
}
