import { useCallback, useEffect, useId, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowUpRight, Check, ChevronRight, Headset, PhoneCall, RefreshCw, Settings2, ShieldCheck } from 'lucide-react';
import { api } from '../../lib/api';
import { softnWorkspacePath } from '../../lib/softnApps';
import { useAppStore } from '../../stores/appStore';
import type { App, AppForm } from '../../types/app';
import { Button } from '../ui/Button';
import { Modal } from '../ui/Modal';
import { formId } from './receptionistForms';
import { resourceDesk, type ResourceDesk } from './appointmentResources';
import { AppointmentSetup } from './AppointmentSetup';
import { AokieBrief } from './AokieBrief';
import { AokieRouting } from './AokieRouting';
import { readSettings } from './receptionistSettings';
import { FoodOrderRequests } from './FoodOrderRequests';
import { WalkRequests } from './WalkRequests';
import { receptionistProfile, requestTypes, type ReceptionistProfile } from './receptionistProfile';

const link = 'inline-flex items-center gap-1 min-h-9 max-sm:min-h-11 rounded text-sm font-medium text-primary-700 dark:text-primary-300 underline-offset-2 hover:underline focus-visible:outline-primary-500';
const muted = 'text-slate-600 dark:text-slate-400';

type Props = { app: App; formCount?: number; manifest?: string };

export function AokieReceptionist({ app, formCount, manifest }: Props) {
  return <Receptionist key={app.id + ':' + manifest} app={app} formCount={formCount} manifest={manifest} />;
}

function Receptionist({ app, formCount, manifest }: Props) {
  const { profile, walkSchedule, foodOrders, acceptsAppointments, mapped, reviewOnly } = receptionistProfile(app.name, manifest);
  let barber = false;
  try { barber = JSON.parse(manifest ?? '{}').id === 'fl-151-barber-walk-in-queue'; } catch { /* Incomplete app draft. */ }
  const [open, setOpen] = useState(false);
  const [walks, setWalks] = useState(false);
  const [reviewOrders, setReviewOrders] = useState(false);
  const [attached, setAttached] = useState<AppForm[]>([]);
  // A late overview fetch must not undo the forms the owner just shared or refreshed.
  const listVersion = useRef(0);
  const updateForms = useCallback((forms: AppForm[]) => {
    listVersion.current++;
    setAttached(forms);
  }, []);
  const appointments = formId(attached, 'calls') && formId(attached, 'appointments');
  const orders = profile.mode === 'order' ? formId(attached, 'orders') : undefined;
  const connected = !!appointments && (profile.mode !== 'order' || !!orders);
  const desk = `/app/${encodeURIComponent(app.slug)}/aokie`;
  const hasForms = (formCount ?? 0) >= 2;
  useEffect(() => {
    let active = true;
    const version = listVersion.current;
    async function readForms() {
      const forms = hasForms ? (await api.getAppForms(app.id)).data?.forms : [];
      if (active && version === listVersion.current) setAttached(forms ?? []);
    }
    void readForms().catch(() => {
      if (active && version === listVersion.current) setAttached([]);
    });
    return () => { active = false; };
  }, [app.id, hasForms, formCount]);

  return <>
    <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
      <p className="font-medium">{requestTypes[profile.mode]} · {profile.service}</p>
      {connected && <span className="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-800 dark:bg-emerald-400/10 dark:text-emerald-300">
        <Check className="size-3.5" aria-hidden="true" /> Forms shared
      </span>}
    </div>
    {(!mapped || reviewOnly) && <p className={'mt-1 ' + muted}>
      {!mapped && 'No matching receptionist profile. '}
      The suggested brief takes a message for staff review. It cannot approve, post or void records.
    </p>}
    <p className={'mt-1 ' + muted}>{connected
      ? walkSchedule ? 'Set phone booking hours in Dog Walking, then choose automatic bookings in the Aokie brief.' : 'Manage your brief and check phone routing in Aokie.'
      : appointments && profile.mode === 'order'
        ? 'Calls and appointments are shared. Finish setup to receive order requests.'
        : 'Add a phone receptionist and customise the questions callers hear.'}</p>
    <div className="mt-3 flex flex-wrap gap-2">
      {walkSchedule && appointments && <Button size="sm" onClick={() => setWalks(true)}>Review walk requests</Button>}
      {connected && foodOrders && <Button size="sm" onClick={() => setReviewOrders(true)}>Review food orders</Button>}
      <Button variant="secondary" size="sm" leftIcon={connected ? <Settings2 className="size-4" aria-hidden="true" /> : <Headset className="size-4" aria-hidden="true" />}
        onClick={() => setOpen(true)}>{connected ? 'Manage Aokie' : 'Set up Aokie'}</Button>
    </div>
    {appointments && <div className="mt-1 flex flex-wrap gap-x-3">
      <Link className={link} to={desk}>Review shared calls<ChevronRight className="size-3.5" aria-hidden="true" /></Link>
      {orders && <Link className={link} to={'/app/' + encodeURIComponent(app.slug) + '/form/' + encodeURIComponent(orders)}>Open orders<ChevronRight className="size-3.5" aria-hidden="true" /></Link>}
    </div>}
    {walkSchedule && appointments && walks && <WalkRequests app={app} manifest={manifest} appointments={appointments} onClose={() => setWalks(false)} />}
    {connected && foodOrders && orders && reviewOrders &&
      <FoodOrderRequests app={app} manifest={manifest} orders={orders} onClose={() => setReviewOrders(false)} />}
    {open && <Setup resource={resourceDesk(manifest)} barber={barber} acceptsAppointments={acceptsAppointments} walkSchedule={walkSchedule} app={app} profile={profile} foodOrders={foodOrders} onClose={() => setOpen(false)} onStatus={updateForms} />}
  </>;
}

function Setup({ resource, barber, acceptsAppointments, walkSchedule, app, profile, foodOrders, onClose, onStatus }: {
  resource?: ResourceDesk; barber: boolean; acceptsAppointments: boolean; walkSchedule: boolean; app: App; profile: ReceptionistProfile; foodOrders: boolean; onClose: () => void; onStatus: (forms: AppForm[]) => void;
}) {
  const pickerId = useId();
  const orderDesk = profile.mode === 'order';
  const deskKeys = orderDesk ? ['calls', 'appointments', 'orders'] : ['calls', 'appointments'];
  const sharing = orderDesk ? 'calls, appointments and orders' : 'calls and appointments';
  const [sources, setSources] = useState<App[]>([]);
  const [sourceId, setSourceId] = useState('');
  const [target, setTarget] = useState<AppForm[]>([]);
  const [forms, setForms] = useState<AppForm[]>([]);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [revision, setRevision] = useState(0);
  const [reviewed, setReviewed] = useState(false);
  const source = sources.find(item => item.id === sourceId);
  const manage = `/apps/${encodeURIComponent(app.id)}/studio/data`;

  useEffect(() => {
    let active = true;
    async function load() {
      const [apps, current] = await Promise.all([api.getApps(), api.getAppForms(app.id)]);
      if (!active) return;
      if (!apps.data || !current.data) throw new Error(apps.error || current.error || 'Could not load apps.');
      const choices = apps.data.apps.filter(item => item.canManage && item.id !== app.id
        && item.status !== 'archived' && item.settings?.aokieWorkspace === true);
      setSources(choices);
      const attached = current.data.forms;
      setTarget(attached);
      onStatus(attached);
      if (choices.length === 1) setSourceId(choices[0].id);
      else setLoading(false);
    }
    void load().catch(err => {
      if (active) { setError(err.message || 'Could not load apps.'); setLoading(false); }
    });
    return () => { active = false; };
  }, [app.id, onStatus, revision]);

  useEffect(() => {
    if (!sourceId) return;
    let active = true;
    void api.getAppForms(sourceId).then(({ data, error }) => {
      if (!active) return;
      if (data) setForms(data.forms);
      else setError(error || 'Could not read the Aokie forms.');
      setLoading(false);
    }).catch(() => {
      if (active) { setError('Could not read the Aokie forms.'); setLoading(false); }
    });
    return () => { active = false; };
  }, [sourceId]);

  const calls = formId(forms, 'calls');
  const appointments = formId(forms, 'appointments');
  const settings = formId(forms, 'receptionist-settings');
  const device = formId(forms, 'hardware-events');
  const orders = orderDesk ? formId(forms, 'orders') : undefined;
  const ready = !loading && source && calls && appointments && settings && device && (!orderDesk || orders)
    ? { formIds: [calls, appointments, ...(orders ? [orders] : [])], settings, device, source }
    : null;
  const conflicts = (attached: AppForm[]) => deskKeys.some(key =>
    attached.some(form => form.settings?.packFormId === key) && formId(attached, key) !== formId(forms, key));
  const conflict = conflicts(target);
  const connected = ready && !conflict && deskKeys.every(key => formId(target, key) === formId(forms, key));
  const base = `/app/${encodeURIComponent(source?.slug ?? '')}/form/`;
  const canShare = ready && !connected && !conflict && !error;

  // Access may change while the owner reviews the desk in a different tab.
  async function recheck(requireShared = true) {
    const [latest, currentSource, apps] = await Promise.all([
      api.getAppForms(app.id), api.getAppForms(sourceId), api.getApps(),
    ]);
    const authorised = apps.data?.apps.some(item => item.id === sourceId && item.slug === source?.slug &&
      item.canManage && item.status !== 'archived' && item.settings?.aokieWorkspace === true);
    const attached = latest.data?.forms;
    const available = currentSource.data?.forms;
    if (!authorised || apps.error || !available || currentSource.error || !attached || latest.error ||
        [...deskKeys, 'receptionist-settings', 'hardware-events'].some(key =>
          formId(available, key) !== formId(forms, key)) ||
        (requireShared && !deskKeys.every(key => formId(attached, key) === formId(forms, key)))) {
      setReviewed(false);
      setTarget([]); onStatus([]);
      setError('Aokie access or forms changed. Refresh the list and review access again.');
      return false;
    }
    if (conflicts(attached)) {
      setTarget(attached);
      onStatus(attached);
      setReviewed(false);
      return false;
    }
    return true;
  }

  async function connect() {
    if (busy || !reviewed || !ready || connected || conflict) return;
    setBusy(true);
    try {
      if (!await recheck(false)) return;
      if (orders || formId(forms, 'orders')) {
        // Avoid sharing calls from another business's order desk, including into a booking app.
        try { await readSettings(ready.source.slug, ready.settings, app.id, orders); }
        catch (err) { setError(err instanceof Error ? err.message : 'Cannot check the order desk.'); return; }
      }
      const result = await api.composeApps(app.id, {
        sourceAppId: sourceId, formIds: ready.formIds, moveAutomation: false, approvedConnectorGrants: [],
      });
      if (!result.data || result.error) { setError(result.error || 'Could not share the forms.'); return; }
      if (!ready.formIds.every(id => result.data?.sharedFormIds.includes(id))) {
        setError('Could not verify all shared forms. Refresh to check the connection.');
        return;
      }
      const shared = forms.filter(form => ready.formIds.includes(form.formId));
      setTarget(shared);
      onStatus(shared);
      void useAppStore.getState().fetchApps(true);
    } catch {
      setError('Could not confirm the connection. Refresh to check before trying again.');
    } finally { setBusy(false); }
  }

  function select(id: string) {
    setReviewed(false); setError(''); setForms([]); setLoading(!!id); setSourceId(id);
  }

  return <Modal isOpen title="Aokie receptionist" description={app.name} size="xl" onClose={busy ? () => {} : onClose}
    footer={<div className="flex flex-wrap items-center justify-between gap-2">
      <Button variant="outline" className={canShare ? 'max-sm:hidden' : ''} onClick={onClose} disabled={busy}>Close</Button>
      {canShare && <Button className="max-sm:w-full" disabled={!reviewed} isLoading={busy} onClick={() => void connect()}>Share {sharing}</Button>}
      {connected && ready && <Link className={link} to={`/app/${encodeURIComponent(ready.source.slug)}/aokie`} target="_blank" rel="noopener noreferrer">Open front desk<ArrowUpRight className="size-4" aria-hidden="true" /></Link>}
    </div>}>
    <div className="space-y-4 break-words p-4 text-sm leading-5 text-slate-700 dark:text-slate-300 sm:px-6 sm:py-5">
      <div className="flex items-center gap-3">
        <div className="grid size-10 shrink-0 place-items-center rounded-xl bg-primary-50 text-primary-700 dark:bg-primary-400/10 dark:text-primary-300">
          <Headset className="size-5" aria-hidden="true" />
        </div>
        <div className="min-w-0">
          <p className="font-semibold text-slate-900 dark:text-white">{profile.service}</p>
          <p className={muted}>{requestTypes[profile.mode]}</p>
        </div>
      </div>

      <div>
        <div className="mb-1 flex flex-wrap items-center justify-between gap-x-2">
          {sources.length ? <label htmlFor={pickerId} className="font-semibold text-slate-900 dark:text-white">Aokie app</label>
            : <h3 className="font-semibold text-slate-900 dark:text-white">Choose a receptionist</h3>}
          <Button size="sm" variant="ghost" disabled={busy || loading} leftIcon={<RefreshCw className="size-3.5" aria-hidden="true" />} onClick={() => {
            select(''); setLoading(true); setSources([]); setRevision(n => n + 1);
          }}>Refresh list</Button>
        </div>
        {sources.length > 0 && <select id={pickerId}
          className="block min-h-11 w-full min-w-0 rounded-lg border border-slate-300 bg-white px-3 text-base font-medium text-slate-900 focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500/25 dark:border-slate-700 dark:bg-slate-900 dark:text-white sm:text-sm"
          value={sourceId} disabled={busy} onChange={event => select(event.target.value)}>
          <option value="">Choose your receptionist</option>
          {sources.map(item => <option value={item.id} key={item.id}>{item.name} (/{item.slug})</option>)}
        </select>}
        {loading && <p role="status" className="mt-2">Checking apps and forms…</p>}
        {!loading && !error && !sources.length && <p className={muted}>Install the Aokie starter in a new tab, then refresh this list.</p>}
        {!loading && !error && sources.length > 0 && !connected && <p className={'mt-2 ' + muted}>Use a separate receptionist for each business.</p>}
        {error && <p role="alert" className="mt-2 text-red-700 dark:text-red-300">{error}</p>}
        {!loading && !error && source && !ready && <p role="alert" className="mt-2">This app is missing a required Aokie form or has duplicate form keys. Check the starter before sharing.</p>}
        {ready && conflict && <p role="alert" className="mt-2">This app already uses forms from another source. <Link className={link} to={manage}>Review attached forms</Link></p>}
      </div>

      {canShare && <div className="space-y-2">
        <h3 className="flex items-center gap-2 font-semibold text-slate-900 dark:text-white">
          <ShieldCheck className="size-4" aria-hidden="true" /> Front desk access
        </h3>
        <p>Members with app-wide permissions may see or edit past and future {sharing} from <strong>{ready.source.name}</strong>. Sharing won’t start phone answering.</p>
        <Link className={link} to={softnWorkspacePath(app.id, 'members')} target="_blank" rel="noopener noreferrer">
          Review members and access <ArrowUpRight className="size-4" aria-hidden="true" />
        </Link>
        <label className="flex min-h-11 cursor-pointer items-center gap-3 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2.5 has-[:checked]:border-primary-400 has-[:checked]:bg-primary-50 dark:border-slate-700 dark:bg-slate-800 dark:has-[:checked]:bg-primary-400/10">
          <input type="checkbox" className="size-4 shrink-0 accent-primary-600" checked={reviewed} disabled={busy} onChange={event => setReviewed(event.target.checked)} />
          I’ve reviewed who can access these records.
        </label>
      </div>}

      {connected && <p role="status" className="flex items-start gap-2 rounded-lg bg-emerald-50 px-3 py-2.5 text-emerald-900 dark:bg-emerald-400/10 dark:text-emerald-200">
        <Check className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
        <span>Shared {sharing}. Check the brief and phone setup before taking calls.</span>
      </p>}

      {connected && ready && (profile.mode === 'support' || profile.mode === 'enquiry') && !conflict && !error &&
        <p>Use the current Aokie starter and apply the review brief. Follow-up tasks stay in Aokie.
          Pairing with OAIY is optional. Without a connected desktop, use this app directly.</p>}

      {connected && ready && appointments && acceptsAppointments && !conflict && !error &&
        <AppointmentSetup recheck={recheck} resource={resource} key={'appointments-' + sourceId} app={app} profile={profile} desk={ready.source} barber={barber}
          settings={ready.settings} appointments={appointments} busy={busy} setBusy={setBusy} />}

      {!loading && !error && (!source || (ready && !conflict)) &&
        <AokieBrief recheck={recheck} walkDeskId={walkSchedule && connected ? ready?.source.id : undefined} key={sourceId} profile={profile} slug={ready?.source.slug ?? ''} settings={ready?.settings ?? ''}
          app={app} orders={orders} foodOrders={foodOrders} connected={!!connected} busy={busy} setBusy={setBusy} />}

      {ready && !conflict && !error && <div className="space-y-2 border-t border-slate-200 pt-4 dark:border-slate-700">
        <h3 className="flex items-center gap-2 font-semibold text-slate-900 dark:text-white">
          <PhoneCall className="size-4" aria-hidden="true" /> Phone setup
        </h3>
        <p className={muted}>Connect OAIY and pair your phone. {orderDesk && 'Choose a background AI source in Receptionist Settings to capture orders after calls.'}</p>
        {connected && <AokieRouting key={sourceId} source={ready.source} busy={busy} setBusy={setBusy} />}
        <div className="flex flex-wrap gap-x-4">
          <Link className={link} to={base + encodeURIComponent(ready.settings)} target="_blank" rel="noopener noreferrer">Receptionist Settings <ArrowUpRight className="size-4" aria-hidden="true" /></Link>
          <Link className={link} to={base + encodeURIComponent(ready.device)} target="_blank" rel="noopener noreferrer">Device Setup <ArrowUpRight className="size-4" aria-hidden="true" /></Link>
        </div>
      </div>}

      {connected && <details className="border-t border-slate-200 pt-2 dark:border-slate-700">
        <summary className="cursor-pointer py-2 font-medium">Disconnect this front desk</summary>
        <p>To disconnect, {orderDesk && 'turn off order routing in the brief first, then '}remove the shared forms from this app. Phone answering is managed separately in Aokie.</p>
        <Link className={link} to={manage}>Manage attached forms</Link>
      </details>}

      <div className="flex flex-wrap items-center gap-x-4 border-t border-slate-200 pt-2 dark:border-slate-700">
        <Link className={link} to="/packs/aokie-receptionist" target="_blank" rel="noopener noreferrer">Aokie starter <ArrowUpRight className="size-4" aria-hidden="true" /></Link>
        <Link className={link} to="/aokie" target="_blank" rel="noopener noreferrer">Setup guide <ArrowUpRight className="size-4" aria-hidden="true" /></Link>
      </div>
    </div>
  </Modal>;
}
