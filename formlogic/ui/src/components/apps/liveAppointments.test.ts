import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { listenForAppointments } from './liveAppointments';

const mocks = vi.hoisted(() => ({
  subscribe: vi.fn(), off: vi.fn(), connector: vi.fn(), backend: vi.fn(),
}));
vi.mock('../../lib/api', () => ({ api: { phoneAppointment: mocks.backend } }));
vi.mock('../../client-runtime/oaiy/oaiyEvents', async importOriginal => ({
  ...await importOriginal<typeof import('../../client-runtime/oaiy/oaiyEvents')>(),
  subscribeSlotQueries: mocks.subscribe,
}));
vi.mock('../../client-runtime/oaiy/oaiyRuntime', async importOriginal => ({
  ...await importOriginal<typeof import('../../client-runtime/oaiy/oaiyRuntime')>(),
  oaiyConnectorRequest: mocks.connector,
}));

const desk = { id: '0d13e5ef-7202-4db4-97e5-96182f004dd5', slug: 'phone' };
const slot = { date: '2030-03-05', time: '13:00', minutes: 75, service: 'Cut & Colour' };
const open = { data: { status: 'available', revision: 'schedule-7' } };
const booked = { data: { status: 'booked' } };
const verified = { ok: true, data: { accepted: true, verifyOnly: true } };
const now = () => new Date().toISOString();
let sequence = 0;
function event(operation: 'check' | 'book', changes: Record<string, unknown> = {}) {
  const queryId = 'slot_' + (++sequence).toString(16).padStart(32, '0');
  const data = {
    ...slot, at: now(), operation, queryId, deskId: desk.id, callId: 'call_1', from: '+61491570006',
    ...(operation === 'book' ? { requestId: 'slot_' + 'd'.repeat(32), agreementTurn: 4, callerName: 'Sam', notes: 'Short trim' } : {}),
    ...changes,
  };
  return {
    schemaVersion: 1, name: 'aokie.slot.request', source: 'aokie', pluginId: 'aokie', connectorId: 'aokie',
    occurredAt: now(), correlationId: data.callId,
    idempotencyKey: 'aokie:' + data.callId + ':slot.request.' + data.queryId + ':v1', data,
  };
}

let emit: (envelope: unknown) => void;
let stop: () => void;
const settled = () => new Promise<void>(resolve => setTimeout(resolve, 0));
async function run(query: ReturnType<typeof event>, status: string) {
  emit(query);
  await settled();
  const { queryId, callId, date, time, service, minutes } = query.data;
  // A final reply never contains caller details, the revision or a verification flag.
  expect(mocks.connector).toHaveBeenLastCalledWith('aokie', 'call.slotResult',
    { queryId, callId, date, time, service, minutes, status }, { idempotencyKey: 'slot-reply-' + queryId });
}

beforeEach(() => {
  vi.resetAllMocks();
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime('2030-03-02T03:00:00Z');
  mocks.subscribe.mockImplementation(listener => { emit = listener; return mocks.off; });
  mocks.backend.mockImplementation(async (_slug, q) => q.operation === 'check' ? open : booked);
  mocks.connector.mockImplementation(async (_plugin, _command, payload) => payload.verifyOnly ? verified : { ok: true });
  stop = listenForAppointments(desk);
});
afterEach(() => { stop(); vi.useRealTimers(); });

describe('live appointment desk', () => {
  it('checks the owner desk, verifies spoken agreement before writing, and consumes the checked revision once', async () => {
    const check = event('check');
    await run(check, 'available');
    expect(mocks.backend).toHaveBeenCalledWith(desk.slug, check.data);
    const write = event('book');
    await run(write, 'booked');
    expect(mocks.connector).toHaveBeenNthCalledWith(2, 'aokie', 'call.slotResult',
      { ...write.data, status: 'booked', verifyOnly: true });
    expect(mocks.backend).toHaveBeenLastCalledWith(desk.slug, { ...write.data, revision: 'schedule-7' });
    expect(mocks.connector.mock.invocationCallOrder[1]).toBeLessThan(mocks.backend.mock.invocationCallOrder[1]);
    await run(event('book'), 'invalid');
    expect(mocks.backend).toHaveBeenCalledTimes(2);
  });

  it('never reuses availability for a different resource, even with an identical spoken label', async () => {
    const resource = 'room | ' + desk.id + ' | room_a | client | -';
    await run(event('check', { resource }), 'available');
    await run(event('book', { resource: resource.replace('room_a', 'room_b') }), 'invalid');
    expect(mocks.backend).toHaveBeenCalledTimes(1);
    await run(event('check', { resource }), 'available');
    await run(event('book', { resource }), 'booked');
    expect(mocks.backend).toHaveBeenLastCalledWith(desk.slug, expect.objectContaining({ resource, revision: 'schedule-7' }));
  });

  it('ignores other plugins, desks, stale envelopes and malformed or sensitive requests', async () => {
    const stale = new Date(Date.now() - 12000).toISOString();
    for (const overrides of [
      { source: 'simulated' }, { pluginId: 'other' }, { connectorId: 'other' }, { name: 'aokie.dogWalk.request' },
      { schemaVersion: 2 }, { occurredAt: stale }, { correlationId: 'other' }, { idempotencyKey: 'other' },
    ]) emit({ ...event('check'), ...overrides });
    for (const changes of [
      { deskId: 'other' }, { callId: 'untrusted/path' }, { at: stale }, { at: new Date(Date.now() + 2000).toISOString() },
      { queryId: 'walk_' + 'a'.repeat(32) }, { date: 'today' }, { time: '24:00' }, { minutes: 9 }, { minutes: 241 },
      { minutes: 20.5 }, { service: null }, { from: 'withheld' }, { operation: 'delete' },
    ]) emit(event('check', changes));
    for (const changes of [
      { callerName: ' ' }, { requestId: 'bad' }, { agreementTurn: 0 }, { agreementTurn: 1.5 },
      { notes: 'Access code 1234' }, { notes: 'x'.repeat(501) }, { callerName: 'Sam\nJones' },
    ]) emit(event('book', changes));
    await settled();
    expect(mocks.connector).not.toHaveBeenCalled();
    expect(mocks.backend).not.toHaveBeenCalled();
  });

  it('binds the check to a call, caller, service, date, start and duration and expires it', async () => {
    await run(event('book'), 'invalid');
    await run(event('check'), 'available');
    for (const changes of [
      { callId: 'call_2' }, { from: '+61491570007' }, { service: 'Consultation' },
      { date: '2030-03-06' }, { time: '13:30' }, { minutes: 30 },
    ]) await run(event('book', changes), 'invalid');
    vi.setSystemTime(Date.now() + 300001);
    await run(event('book'), 'invalid');
    expect(mocks.backend).toHaveBeenCalledTimes(1);
    expect(mocks.connector.mock.calls.some(([, , request]) => request.verifyOnly)).toBe(false);
  });

  it('requires a revision and an explicit available response even after an earlier success', async () => {
    await run(event('check'), 'available');
    for (const status of ['available', 'booked', 'invalid', 'disabled', 'unavailable', 'unexpected']) {
      mocks.backend.mockResolvedValueOnce({ data: { status } });
      await run(event('check'), ['invalid', 'disabled', 'unavailable'].includes(status) ? status : 'unknown');
      await run(event('book'), 'invalid');
    }
    expect(mocks.backend.mock.calls.every(([, q]) => q.operation === 'check')).toBe(true);
  });

  it('fails closed on incomplete or rejected plugin verification', async () => {
    for (const ack of [{ ok: false }, { ok: true, data: { accepted: true } }, { ok: true, data: { verifyOnly: true } }]) {
      await run(event('check'), 'available');
      mocks.connector.mockResolvedValueOnce(ack);
      await run(event('book'), 'unknown');
    }
    expect(mocks.backend.mock.calls.every(([, q]) => q.operation === 'check')).toBe(true);
  });

  it('never lets a slower earlier check replace the current result', async () => {
    let release!: (reply: typeof open) => void;
    mocks.backend.mockImplementationOnce(() => new Promise(resolve => { release = resolve; }));
    const first = event('check');
    emit(first);
    await run(event('book'), 'invalid');
    await run(event('check', { time: '14:30' }), 'available');
    release({ data: { status: 'available', revision: 'stale' } });
    await settled();
    expect(mocks.connector.mock.calls.at(-1)?.[2]).toMatchObject({ queryId: first.data.queryId, status: 'unknown' });
    await run(event('book'), 'invalid');
    await run(event('book', { time: '14:30' }), 'booked');
    expect(mocks.backend.mock.calls.at(-1)?.[1]).toMatchObject({ time: '14:30', revision: 'schedule-7' });
  });

  it.each(['expired', 'superseded', 'closed'])('avoids the write when verification is %s', async reason => {
    await run(event('check'), 'available');
    let release!: (ack: typeof verified) => void;
    mocks.connector.mockImplementationOnce(() => new Promise(resolve => { release = resolve; }));
    const booking = event('book');
    emit(booking);
    if (reason === 'expired') vi.setSystemTime(Date.now() + 12000);
    if (reason === 'superseded') await run(event('check'), 'available');
    if (reason === 'closed') { stop(); expect(mocks.off).toHaveBeenCalledOnce(); }
    release(verified);
    await settled();
    expect(mocks.backend.mock.calls.every(([, q]) => q.operation === 'check')).toBe(true);
    if (reason === 'closed') expect(mocks.connector).toHaveBeenCalledTimes(2);
    else expect(mocks.connector.mock.calls.at(-1)?.[2]).toMatchObject({ queryId: booking.data.queryId, status: 'unknown' });
  });

  it('reports competition, ambiguous replies and lost writes without retrying', async () => {
    for (const status of ['unavailable', 'available', 'unexpected', 'lost']) {
      await run(event('check'), 'available');
      if (status === 'lost') mocks.backend.mockRejectedValueOnce(new Error('lost reply'));
      else mocks.backend.mockResolvedValueOnce({ data: { status } });
      await run(event('book'), status === 'unavailable' ? status : 'unknown');
      await run(event('book'), 'invalid');
    }
    expect(mocks.backend.mock.calls.filter(([, q]) => q.operation === 'book')).toHaveLength(4);
  });
});
