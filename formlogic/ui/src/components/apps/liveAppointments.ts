import { api } from '../../lib/api';
import { isValidDesktopEvent } from '../../client-runtime/desktop/desktopEvents';
import { subscribeSlotQueries } from '../../client-runtime/oaiy/oaiyEvents';
import { oaiyConnectorRequest } from '../../client-runtime/oaiy/oaiyRuntime';

type Desk = { id: string; slug: string };
type Query = {
  callId: string; deskId: string; queryId: string; operation: 'check' | 'book'; at: string;
  date: string; time: string; minutes: number; service: string; from: string;
  callerName?: string; notes?: string; agreementTurn?: number; requestId?: string; resource?: string;
};
const allowed = new Set(['booked', 'available', 'unavailable', 'invalid', 'disabled', 'unknown']);
const fresh = (at: string) => Date.now() - Date.parse(at) < 11500 && Date.parse(at) <= Date.now() + 1000;
const key = /^slot_[a-f0-9]{32}$/;
function parse(raw: unknown, desk: Desk): Query | undefined {
  if (!isValidDesktopEvent(raw) || raw.name !== 'aokie.slot.request' || raw.source !== 'aokie' ||
      raw.pluginId !== 'aokie' || raw.connectorId !== 'aokie' || !fresh(raw.occurredAt)) return;
  const q = raw.data as Query;
  if (!q || q.deskId !== desk.id || q.callId !== raw.correlationId || !/^[\w-]{1,128}$/.test(q.callId) ||
      typeof q.queryId !== 'string' || !key.test(q.queryId) ||
      raw.idempotencyKey !== 'aokie:' + q.callId + ':slot.request.' + q.queryId + ':v1' ||
      typeof q.at !== 'string' || !fresh(q.at) || typeof q.service !== 'string' || q.service.length > 128 ||
      typeof q.date !== 'string' || !/^\d{4}-\d\d-\d\d$/.test(q.date) ||
      typeof q.time !== 'string' || !/^(?:[01]\d|2[0-3]):[0-5]\d$/.test(q.time) ||
      !Number.isInteger(q.minutes) || q.minutes < 10 || q.minutes > 240 ||
      typeof q.from !== 'string' || !/^\+?\d[\d ()-]{4,24}$/.test(q.from)) return;
  if (q.resource !== undefined && (typeof q.resource !== 'string' ||
      !/^(?:hire|room) \| [a-f0-9-]{36}(?: \| [\w.:-]{1,96}){3}$/.test(q.resource))) return;
  if (q.operation === 'check') return q;
  if (q.operation === 'book' && typeof q.requestId === 'string' && key.test(q.requestId) &&
      typeof q.callerName === 'string' && q.callerName.trim() && q.callerName.length <= 100 &&
      Number.isSafeInteger(q.agreementTurn) && Number(q.agreementTurn) > 0 &&
      (q.notes == null || (typeof q.notes === 'string' && q.notes.length <= 500)) &&
      !/[\p{Cc}]|\b(?:gate code|door code|access code|pin code|password|lockbox)\b/iu.test(q.callerName + ' ' + (q.notes ?? ''))) return q;
}

// A browser restart or a different phone line cannot inherit a checked time.
// Only the authenticated Aokie command can attest a later spoken agreement.
export function listenForAppointments(desk: Desk) {
  const checks = new Map<string, { slot: string; revision: string; until: number }>();
  let active = true;
  async function process(q: Query): Promise<string> {
    const slot = JSON.stringify([q.from, q.date, q.time, q.minutes, q.service, q.resource]);
    for (const [id, c] of checks) if (c.until < Date.now()) checks.delete(id);
    if (q.operation === 'check') {
      const pendingCheck = { slot, revision: '', until: Date.now() + 15000 };
      checks.set(q.callId, pendingCheck);
      const { data, error } = await api.phoneAppointment(desk.slug, q);
      if (error || !data || !fresh(q.at) || checks.get(q.callId) !== pendingCheck) return 'unknown';
      if (data.status === 'available' && data.revision) {
        checks.set(q.callId, { slot, revision: data.revision, until: Date.now() + 300000 });
        return 'available';
      }
      return data.status === 'available' || data.status === 'booked' ? 'unknown' : data.status;
    }
    const checked = checks.get(q.callId);
    if (!checked?.revision || checked.slot !== slot) return 'invalid';
    const pending = await oaiyConnectorRequest('aokie', 'call.slotResult', { ...q, status: 'booked', verifyOnly: true });
    const ack = pending.ok && pending.data as { accepted?: boolean; verifyOnly?: boolean };
    if (!active || !ack || ack.accepted !== true || ack.verifyOnly !== true || !fresh(q.at) ||
        checks.get(q.callId) !== checked || checked.until < Date.now()) return 'unknown';
    checks.delete(q.callId);
    const { data, error } = await api.phoneAppointment(desk.slug, { ...q, revision: checked.revision });
    if (error || !data || data.status === 'available') return 'unknown';
    return data.status;
  }
  const unsubscribe = subscribeSlotQueries(raw => {
    const q = parse(raw, desk);
    if (!q) return;
    void process(q).catch(() => 'unknown').then(status => {
      if (!active) return;
      const { callId, queryId, date, time, service, minutes } = q;
      return oaiyConnectorRequest('aokie', 'call.slotResult',
        { callId, queryId, date, time, service, minutes, status: allowed.has(status) ? status : 'unknown' },
        { idempotencyKey: 'slot-reply-' + queryId });
    }).catch(() => { /* The live plugin times out safely if the reply is lost. */ });
  });
  return () => { active = false; checks.clear(); unsubscribe(); };
}
