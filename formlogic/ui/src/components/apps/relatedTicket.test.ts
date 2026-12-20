import { beforeEach, describe, expect, it, vi } from 'vitest';
import { relatedTicket } from './foodTicket';

const api = vi.hoisted(() => ({ getAppResponses: vi.fn(), runNativeContainerRequest: vi.fn() }));
vi.mock('../../lib/api', () => ({ api }));
const app = { id: 'kitchen-a', slug: 'cafe' };
const first = {
  order_app_id: app.id, source: 'call', call_id: 'prior-call', status: 'confirmed',
  phone: '0491 570 006', pickup_date: '2026-12-21', pickup_time: '18:30',
};
const ticket = {
  id: 1, source_id: first.call_id, status: 'accepted', pickup_date: first.pickup_date, pickup_time: first.pickup_time,
  phone: first.phone, version: 1, client_name: 'Joe', notes: '', total_cents: 1500,
  lines: [{ item_name: 'Garlic bread', quantity: 2, price_cents: 750 }],
};
const check = () => relatedTicket(app, 'orders', 'new-call', '+61 491 570 006', first.pickup_date, first.pickup_time);
const existing = (data: object | null) => ({
  data: { result: { status: 200, bodyBase64: btoa(JSON.stringify({ ticket: data })) } },
});
beforeEach(() => {
  vi.resetAllMocks();
  api.getAppResponses.mockResolvedValue({ data: { responses: [{ answers: first }] } });
  api.runNativeContainerRequest.mockResolvedValue(existing(ticket));
});

describe('possible repeat phone orders', () => {
  it('looks up a matching pickup even across local and international number formats', async () => {
    expect(await check()).toEqual(ticket);
    expect(api.getAppResponses).toHaveBeenCalledWith('cafe', 'orders', {
      answersEq: { order_app_id: app.id, status: 'confirmed', pickup_date: first.pickup_date, pickup_time: first.pickup_time },
      limit: 100,
    });
    expect(api.runNativeContainerRequest).toHaveBeenCalledWith('cafe', expect.objectContaining({
      method: 'GET', path: '/api/orders/source/prior-call',
    }));
  });

  it.each([
    { order_app_id: 'kitchen-b' }, { status: 'new' }, { source: 'web' }, { pickup_time: '19:15' },
    { pickup_date: '2026-12-22' }, { phone: '0491570007' }, { call_id: 'new-call' }, { call_id: '../wrong' },
  ])('skips unrelated orders %#', async changes => {
    api.getAppResponses.mockResolvedValue({ data: { responses: [{ answers: { ...first, ...changes } }] } });
    expect(await check()).toBeNull();
    expect(api.runNativeContainerRequest).not.toHaveBeenCalled();
  });

  it.each([null, { ...ticket, status: 'cancelled' }, { ...ticket, status: 'collected' },
    { ...ticket, phone: '0491570007' }, { ...ticket, pickup_time: '20:00' }])(
    'checks current kitchen details before warning %#', async value => {
      api.runNativeContainerRequest.mockResolvedValue(existing(value));
      expect(await check()).toBeNull();
    });
});
