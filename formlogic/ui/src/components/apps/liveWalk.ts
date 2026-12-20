import { api } from '../../lib/api';
import { isValidDesktopEvent } from '../../client-runtime/desktop/desktopEvents';
import { oaiyConnectorRequest } from '../../client-runtime/oaiy/oaiyRuntime';
import { subscribeWalkQueries } from '../../client-runtime/oaiy/oaiyEvents';
import { readSettings } from './receptionistSettings';
import { formId } from './receptionistForms';
import { walkDestination, walkEndpoint } from './autoWalkBrief';
import { appointment, confirmWalk, findWalk } from './walkBooking';

type Desk = { id: string; slug: string };
type Slot = { date: string; time: string; minutes: number };
type Check = Slot & { deskId: string; operation: 'check' | 'book'; queryId: string; callId: string; from: string; at: string };
type Booking = Check & { operation: 'book'; requestId: string; dogName: string; callerName: string; suburb: string; notes: string; agreementTurn: number };
type Status = 'available' | 'booked' | 'unavailable' | 'disabled' | 'invalid' | 'unknown';
type Verify = (payload: Booking & { verifyOnly: true; status: 'booked' }) => Promise<boolean>;
type Row = { id: string; answers: Record<string, string> };
type Checked = Slot & { target: string; version: number; until: number; phone: string };

const queryKey = /^walk_[a-f0-9]{32}$/;
const fresh = (at: string) => Date.now() - Date.parse(at) < 8500 && Date.parse(at) <= Date.now() + 1000;

function readQuery(event: unknown, desk: Desk): Check | Booking | undefined {
  if (!isValidDesktopEvent(event) || event.source !== 'aokie' || event.name !== 'aokie.dogWalk.request' ||
      event.pluginId !== 'aokie' || event.connectorId !== 'aokie' || !fresh(event.occurredAt)) return;
  const q = event.data as Check;
  if (!q || q.deskId !== desk.id || typeof q.callId !== 'string' || !/^[\w-]{1,128}$/.test(q.callId) ||
      q.callId !== event.correlationId || typeof q.queryId !== 'string' || !queryKey.test(q.queryId) ||
      event.idempotencyKey !== 'aokie:' + q.callId + ':dogWalk.request.' + q.queryId + ':v1' ||
      typeof q.at !== 'string' || !fresh(q.at) || typeof q.from !== 'string' || !/^\+?\d[\d ()-]{4,24}$/.test(q.from) ||
      typeof q.date !== 'string' || !/^\d{4}-\d\d-\d\d$/.test(q.date) ||
      typeof q.time !== 'string' || !/^(?:[01]\d|2[0-3]):[0-5]\d$/.test(q.time) ||
      ![30, 45, 60].includes(q.minutes) || !['check', 'book'].includes(q.operation)) return;
  return q;
}

function validDetails(q: Check): q is Booking {
  const b = q as Booking;
  return b.operation === 'book' && typeof b.requestId === 'string' && queryKey.test(b.requestId) &&
    Number.isSafeInteger(b.agreementTurn) && b.agreementTurn > 0 &&
    [b.callerName, b.dogName, b.suburb].every(s => typeof s === 'string' && s.length <= 80 && s.trim() === s && !!s) &&
    typeof b.notes === 'string' && b.notes.length <= 500 &&
    !/[\p{Cc}]|\b(?:access code|gate code|door code|pin code|key safe|lockbox|password)\b/iu.test(
      [b.callerName, b.dogName, b.suburb, b.notes].join(' '));
}

async function oneForCall(slug: string, form: string, call: string): Promise<Row | undefined> {
  const { data, error } = await api.getAppResponses(slug, form, { answersEq: { call_id: call }, limit: 2 });
  if (error || data?.scope !== 'all' || data.responses.length > 1) throw new Error('Cannot verify call');
  const row = data.responses[0] as Row | undefined;
  if (row && (!row.id || row.answers?.call_id !== call)) throw new Error('Wrong call');
  return row;
}

async function destination(desk: Desk, q: Check) {
  const [forms, usage] = await Promise.all([api.getAppForms(desk.id), api.getAppsFormUsage()]);
  if (!forms.data || forms.error || usage.error || !usage.data) return;
  const calls = formId(forms.data.forms, 'calls');
  const appointments = formId(forms.data.forms, 'appointments');
  const settings = formId(forms.data.forms, 'receptionist-settings');
  if (!settings || !calls || !appointments) return;
  const [saved, call] = await Promise.all([readSettings(desk.slug, settings, ''), oneForCall(desk.slug, calls, q.callId)]);
  if (!saved?.active || saved.route !== 'oaiy' || !call || call.answers.ended_at ||
      !['incoming', 'answered'].includes(call.answers.status) || call.answers.caller_phone !== q.from) return;
  const target = walkDestination(saved.instructions, desk.id);
  const linked = usage.data.apps.filter(a => a.canManage && [calls, appointments].every(id => a.forms.some(f => f.formId === id)));
  const app = linked.find(a => a.appId === target);
  if (!app || !linked.some(a => a.appId === desk.id && a.slug === desk.slug)) return;
  const { data, error } = await api.getNativeRuntime(app.slug);
  if (error || !data?.isOwner || data.project.storageScope?.appId !== target) return;
  const manifest = JSON.parse(data.project.client['manifest.json'] ?? '{}');
  const [major, minor] = String(manifest.version).split('.').map(Number);
  if (manifest.id !== 'dog-walking' || !(major > 1 || (major === 1 && minor >= 2))) return;
  return { slug: app.slug, target: app.appId, appointments };
}

function sameSlot(a: Slot, b: Slot) {
  return a.date === b.date && a.time === b.time && a.minutes === b.minutes;
}

function refusal(reason: unknown): Status {
  if (reason === 'disabled') return 'disabled';
  if (reason === 'past' || reason === 'outside_hours' || reason === 'overlap') return 'unavailable';
  return 'unknown';
}

// One instance per signed-in desk. A reload drops tentative checks. It never
// reconstructs permission to book from appointment history or a transcript.
export function createWalkHandler(desk: Desk, verify: Verify) {
  const checked = new Map<string, Checked>();
  async function process(q: Check): Promise<Status> {
    for (const [id, item] of checked) if (item.until < Date.now()) checked.delete(id);
    if (q.operation === 'check') checked.delete(q.callId);
    const app = await destination(desk, q);
    if (!app) return 'disabled';
    const { slug, target, appointments } = app;
    const slot = { walk_date: q.date, start_time: q.time, minutes: q.minutes };
    const previous = checked.get(q.callId);
    if (q.operation === 'book' && (!validDetails(q) || !previous || !sameSlot(previous, q) ||
        previous.target !== target || previous.phone !== q.from)) return 'invalid';
    const existing = q.operation === 'book' ? await oneForCall(desk.slug, appointments, q.callId) : undefined;
    if (!existing) {
      const { status, result } = await walkEndpoint(slug, 'availability', slot);
      if (status !== 200 || !fresh(q.at)) return 'unknown';
      if (result.available !== true) return refusal(result.reason);
      const version = result.settings_version;
      if (result.reason !== 'available' || typeof version !== 'number' || !Number.isSafeInteger(version)) return 'unknown';
      if (q.operation === 'check') {
        checked.set(q.callId, { target, version, date: q.date, time: q.time, minutes: q.minutes,
          phone: q.from, until: Date.now() + 5 * 60_000 });
        return 'available';
      }
      if (version !== previous?.version) return 'unknown';
    }
    if (!previous || !validDetails(q)) return 'invalid';
    // Verify against the plugin's live, consented query. The polling event
    // alone cannot authorise a write. A stale/cancelled request fails closed.
    if (!fresh(q.at) || !await verify({ ...q, verifyOnly: true, status: 'booked' }) || !fresh(q.at)) return 'unknown';
    const answers = {
      caller_name: q.callerName, phone: q.from, call_id: q.callId, request_id: q.requestId,
      date: q.date, time: q.time, service: 'Dog walking', source: 'call',
      notes: [q.dogName, q.minutes + ' minutes', q.suburb, q.notes].filter(Boolean).join(' · '),
    };
    if (!existing) {
      const create = await api.createAppResponse(desk.slug, appointments, {
        answers: { ...answers, status: 'requested' }, idempotencyKey: 'walk-auto-' + q.callId,
      });
      if (create.error || !create.data) return 'unknown';
    }
    const row = existing ?? await oneForCall(desk.slug, appointments, q.callId);
    if (!row || !/^[\w-]{1,128}$/.test(row.id) || !['confirmed', 'requested'].includes(row.answers.status) ||
        Object.entries(answers).some(([key, value]) => row.answers[key] !== value)) return 'unknown';
    const fields = { ...slot, dog_name: q.dogName, client_name: q.callerName, phone: q.from, suburb: q.suburb, notes: q.notes };
    let walk = existing ? await findWalk(slug, row.id) : null;
    if (!walk && row.answers.status === 'requested' && fresh(q.at)) {
      try {
        const result = await walkEndpoint(slug, 'book', { ...fields, source_id: row.id, settings_version: previous.version });
        if (result.status === 409) return refusal(result.result.code);
        if (result.status !== 201 && result.status < 500) return 'unknown';
      } catch { /* A lost acknowledgement may still have committed. Verify below. */ }
      walk = await findWalk(slug, row.id);
    }
    if (!walk || walk.status !== 'confirmed' ||
        Object.entries(fields).some(([key, value]) => (walk[key as keyof typeof fields] ?? '') !== value)) return 'unknown';
    const pending = appointment(row);
    if (pending) {
      try { await confirmWalk(desk.slug, appointments, pending, walk, false); }
      catch { /* The schedule is authoritative. Staff can retry the Aokie-only update. */ }
    }
    return 'booked';
  }
  return async (event: unknown) => {
    const q = readQuery(event, desk);
    if (!q) return;
    const { callId, queryId, date, time, minutes } = q;
    const status = await process(q).catch(() => 'unknown' as const);
    return { callId, queryId, date, time, minutes, status };
  };
}

export function listenForWalks(desk: Desk) {
  let active = true;
  const handle = createWalkHandler(desk, async payload => {
    if (!active) return false;
    const result = await oaiyConnectorRequest('aokie', 'call.dogWalkResult', payload);
    const reply = result.ok && result.data as { accepted?: boolean; verifyOnly?: boolean };
    return !!reply && reply.accepted === true && reply.verifyOnly === true && active;
  });
  const unsubscribe = subscribeWalkQueries(event => {
    void handle(event).then(reply => {
      if (reply && active) return oaiyConnectorRequest('aokie', 'call.dogWalkResult', reply,
        { idempotencyKey: 'walk-reply-' + reply.queryId });
    });
  });
  return () => { active = false; unsubscribe(); };
}
