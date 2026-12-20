import { api } from '../../lib/api';
import type { Dish } from './foodMenu';

const fields = ['call_id', 'caller_name', 'phone', 'pickup_date', 'pickup_time', 'order_items', 'notes'] as const;
export type FoodRequest = { id: string; answers: Record<typeof fields[number], string> };
export type Line = { item: number; requested: string; quantity: string };
export const blank = { item: 0, requested: '', quantity: '1' };

export const validQty = (q: string) => /^([1-9]|[1-4]\d|50)$/.test(q);

export function priceLines(lines: Line[], menu: Dish[]) {
  const ids = lines.map(line => line.item).filter(Boolean);
  const duplicate = new Set(ids).size < ids.length;
  const matched = lines.map(line => menu.find(d => d.id === line.item));
  const valid = !duplicate && lines.length > 0 && lines.every((line, i) => matched[i] && validQty(line.quantity));
  const total = valid ? lines.reduce((sum, line, i) => sum + matched[i]!.price_cents * Number(line.quantity), 0) : 0;
  return { duplicate, matched, valid, total };
}

export type SavedTicket = {
  id: number; source_id: string; status: 'accepted' | 'preparing' | 'ready' | 'collected' | 'cancelled';
  version: number; pickup_date: string; pickup_time: string; total_cents: number; phone: string;
  client_name: string; notes: string; lines: { item_name: string; quantity: number; price_cents: number }[];
};

export function foodRequest(value: unknown, target: string): FoodRequest | null {
  const row = value as { id?: string; answers?: Record<string, unknown> };
  if (typeof row?.id !== 'string' || !row.id || row.answers?.source !== 'call' || row.answers.order_app_id !== target ||
      row.answers.status !== 'new' || typeof row.answers.call_id !== 'string' || !/^[\w-]{1,128}$/.test(row.answers.call_id)) return null;
  const answers = {} as FoodRequest['answers'];
  for (const key of fields) {
    const answer = row.answers[key];
    answers[key] = typeof answer === 'string' ? answer : '';
  }
  return { id: row.id, answers };
}

export async function unchangedOrder(app: { slug: string; id: string }, orders: string, row: FoodRequest) {
  const current = await api.getAppResponseById(app.slug, orders, row.id);
  const latest = foodRequest(current.data?.response, app.id);
  return !current.error && latest?.id === row.id && fields.every(k => row.answers[k] === latest.answers[k]);
}

export function suggestedLines(raw: string, menu: Dish[]): Line[] {
  try {
    const items = JSON.parse(raw);
    if (!Array.isArray(items) || !items.length || items.length > 30) return [blank];
    return items.map(dish => {
      const requested = typeof dish?.name === 'string' ? dish.name.trim() : '';
      const matches = menu.filter(d => d.name.toLowerCase() === requested.toLowerCase());
      return { requested, item: matches.length === 1 ? matches[0].id : 0,
        quantity: Number.isInteger(dish?.quantity) && dish.quantity >= 1 && dish.quantity <= 50 ? String(dish.quantity) : '' };
    });
  } catch { return [blank]; }
}

// A second call can repeat a previously confirmed order. Compare numbers on
// the client so no callback number is put into the request URL. A match is
// advisory only, never a reason to combine different calls automatically.
export async function relatedTicket(app: { id: string; slug: string }, orders: string, callId: string,
  phone: string, day: string, time: string): Promise<SavedTicket | null> {
  const digits = phone.replace(/\D/g, '').slice(-9);
  if (digits.length < 6 || !day || !time) return null;
  const { data, error } = await api.getAppResponses(app.slug, orders, {
    answersEq: { order_app_id: app.id, status: 'confirmed', pickup_date: day, pickup_time: time }, limit: 100,
  });
  if (!data || error) throw new Error('Could not compare earlier pickups.');
  for (const row of data.responses) {
    const a = (row as { answers?: Record<string, unknown> })?.answers;
    if (a?.order_app_id !== app.id || a.status !== 'confirmed' || a.source !== 'call' ||
        a.pickup_date !== day || a.pickup_time !== time || typeof a.call_id !== 'string' ||
        !/^[\w-]{1,128}$/.test(a.call_id) || a.call_id === callId ||
        typeof a.phone !== 'string' || a.phone.replace(/\D/g, '').slice(-9) !== digits) continue;
    const ticket = await findTicket(app.slug, a.call_id);
    if (ticket && ticket.pickup_date === day && ticket.pickup_time === time &&
        ticket.phone.replace(/\D/g, '').slice(-9) === digits &&
        ['accepted', 'preparing', 'ready'].includes(ticket.status)) return ticket;
  }
  return null;
}

export async function findTicket(slug: string, source: string): Promise<SavedTicket | null> {
  const { data, error } = await api.runNativeContainerRequest(slug, {
    method: 'GET', path: '/api/orders/source/' + encodeURIComponent(source), query: '', headers: {}, bodyBase64: '',
  });
  const failure = 'Could not verify existing tickets. Check the kitchen or try again.';
  if (error || data?.result?.status !== 200) throw new Error(failure);
  let ticket: SavedTicket | null;
  try {
    ticket = JSON.parse(new TextDecoder().decode(Uint8Array.from(atob(data.result.bodyBase64), c => c.charCodeAt(0)))).ticket;
  } catch { throw new Error(failure); }
  if (ticket === null) return null;
  if (!ticket || ticket.source_id !== source || !Number.isSafeInteger(ticket.id) || !Number.isSafeInteger(ticket.version) ||
      !['accepted', 'preparing', 'ready', 'collected', 'cancelled'].includes(ticket.status) ||
      !/^\d{4}-\d{2}-\d{2}$/.test(ticket.pickup_date) || !/^(?:[01]\d|2[0-3]):[0-5]\d$/.test(ticket.pickup_time) ||
      ![ticket.client_name, ticket.phone, ticket.notes ?? ''].every(s => typeof s === 'string') ||
      !Array.isArray(ticket.lines) || !ticket.lines.length || ticket.lines.length > 30 ||
      !ticket.lines.every(l => typeof l?.item_name === 'string' && Number.isInteger(l.quantity) && l.quantity > 0 &&
        l.quantity <= 50 && Number.isSafeInteger(l.price_cents) && l.price_cents > 0) ||
      !Number.isSafeInteger(ticket.total_cents) ||
      ticket.total_cents !== ticket.lines.reduce((sum, l) => sum + l.price_cents * l.quantity, 0)) throw new Error(failure);
  return ticket;
}
