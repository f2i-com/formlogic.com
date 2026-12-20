import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createWalkHandler } from './liveWalk';
import { automaticWalkBrief, validateWalkBrief, walkDestination } from './autoWalkBrief';

const api = vi.hoisted(() => ({
  getAppForms: vi.fn(), getAppsFormUsage: vi.fn(), getAppResponses: vi.fn(), getNativeRuntime: vi.fn(),
  createAppResponse: vi.fn(), updateAppResponse: vi.fn(), getAppResponseById: vi.fn(), runNativeContainerRequest: vi.fn(),
}));
vi.mock('../../lib/api', () => ({ api }));
vi.mock('../../lib/nativeHosting', () => ({ bytesToBase64: (b: Uint8Array) => btoa(String.fromCharCode(...b)) }));

const desk = { id: '0d13e5ef-7202-4db4-97e5-96182f004dd5', slug: 'phone' };
const target = 'd350279b-1b61-4769-8424-c6e01b0dd4cb';
const instructions = automaticWalkBrief(desk.id, target);
const forms = ['calls', 'appointments', 'receptionist-settings'].map(formId => ({ formId, settings: { packFormId: formId } }));
const links = { data: { apps: [{ appId: desk.id, slug: desk.slug, canManage: true, forms },
  { appId: target, slug: 'walks', canManage: true, forms: forms.slice(0, 2) }] } };
const from = '0491570006';
const callId = 'call_local_1';
function event(operation: 'check' | 'book', changes = {}) {
  const at = new Date().toISOString();
  const queryId = 'walk_' + (operation === 'check' ? 'a' : 'b').repeat(32);
  return {
    schemaVersion: 1, name: 'aokie.dogWalk.request', source: 'aokie', pluginId: 'aokie', connectorId: 'aokie',
    occurredAt: at, correlationId: callId, idempotencyKey: 'aokie:' + callId + ':dogWalk.request.' + queryId + ':v1',
    data: { at, callId, deskId: desk.id, operation, queryId, date: '2030-03-05', time: '13:00', minutes: 45, from,
      ...(operation === 'book' ? { agreementTurn: 4, requestId: 'walk_' + 'c'.repeat(32), callerName: 'Joe',
        dogName: 'Buddy', suburb: 'Newtown', notes: 'Stay on lead' } : {}), ...changes },
  };
}

const verify = vi.fn();
let handle: ReturnType<typeof createWalkHandler>;
const result = (data: unknown, status = 200) => ({ data: { result: { status, bodyBase64: btoa(JSON.stringify(data)) } } });
const open = { available: true, reason: 'available', settings_version: 1 };
let settings: Record<string, string>;
let call: Record<string, string>;
let rows: { id: string; answers: Record<string, string> }[];
let walk: Record<string, unknown> | null;
const books = () => api.runNativeContainerRequest.mock.calls.filter(([, request]) => request.path === '/api/aokie/book');
beforeEach(() => {
  vi.resetAllMocks();
  verify.mockResolvedValue(true);
  handle = createWalkHandler(desk, verify);
  call = { call_id: callId, status: 'answered', caller_phone: from };
  settings = { active: 'yes', call_route: 'oaiy', instructions };
  rows = [];
  walk = null;
  api.getAppForms.mockResolvedValue({ data: { forms } });
  api.getAppsFormUsage.mockResolvedValue(links);
  api.getNativeRuntime.mockResolvedValue({ data: { isOwner: true, project: { storageScope: { appId: target },
    client: { 'manifest.json': JSON.stringify({ id: 'dog-walking', version: '1.2.0' }) } } } });
  api.getAppResponses.mockImplementation(async (_slug, id) => ({ data: { scope: 'all', responses:
    id === 'appointments' ? rows : [{ id, answers: id === 'calls' ? call : settings }] } }));
  api.getAppResponseById.mockImplementation(async () => ({ data: { response: rows[0] } }));
  api.createAppResponse.mockImplementation(async (_slug, _form, { answers }) => {
    rows.push({ id: 'row-1', answers });
    return { data: { response: rows[0] } };
  });
  api.updateAppResponse.mockImplementation(async (_slug, _form, _id, { answers }) => {
    Object.assign(rows[0].answers, answers);
    return { data: { response: rows[0] } };
  });
  api.runNativeContainerRequest.mockImplementation(async (_slug, request) => {
    if (request.path === '/api/aokie/availability') return result(open);
    if (request.path === '/api/walks/source/row-1') return result({ walk });
    if (request.path === '/api/aokie/book') {
      walk = { ...JSON.parse(atob(request.bodyBase64)), id: 12, version: 1, status: 'confirmed' };
      return result({ ok: true, ...walk }, 201);
    }
    throw Error('Unexpected request');
  });
});

describe('live Dog Walking desk', () => {
  it('binds to the reviewed owner app and requires the separate schedule opt-in', async () => {
    expect(walkDestination(instructions, desk.id)).toBe(target);
    expect(walkDestination(instructions + instructions, desk.id)).toBeUndefined();
    expect(walkDestination(instructions, target)).toBeUndefined();
    api.runNativeContainerRequest.mockResolvedValueOnce(result({ enabled: false }));
    await expect(validateWalkBrief(instructions, desk.id, target, 'walks', 'oaiy')).rejects.toThrow('walking hours');
    await expect(validateWalkBrief(instructions, desk.id, target, 'walks', 'local')).rejects.toThrow('Select OAIY');
    await validateWalkBrief('Take requests', desk.id, target, 'walks');
  });
  it('ignores other plugins, wrong desks, stale events and mismatched correlations', async () => {
    for (const input of [{ ...event('check'), pluginId: 'fake' }, event('book', { deskId: target }),
      event('book', { at: '2026-01-01T00:00:00Z' }), { ...event('book'), correlationId: 'wrong' }]) {
      expect(await handle(input)).toBeUndefined();
    }
    expect(api.getAppForms).not.toHaveBeenCalled();
  });
  it('refuses inactive, mismatched or disconnected destinations and ended calls', async () => {
    settings.active = 'no';
    expect((await handle(event('check')))?.status).toBe('disabled');
    settings.active = 'yes';
    call.ended_at = new Date().toISOString();
    expect((await handle(event('check')))?.status).toBe('disabled');
    delete call.ended_at;
    call.caller_phone = '0491570007';
    expect((await handle(event('check')))?.status).toBe('disabled');
    call.caller_phone = from;
    api.getAppsFormUsage.mockResolvedValueOnce({ data: { apps: links.data.apps.slice(0, 1) } });
    expect((await handle(event('check')))?.status).toBe('disabled');
    expect(api.runNativeContainerRequest).not.toHaveBeenCalled();
  });
  it('requires a previous matching check, a live plugin verification and non-sensitive details', async () => {
    expect((await handle(event('book')))?.status).toBe('invalid');
    await handle(event('check'));
    for (const input of [{ time: '15:00' }, { minutes: 30 }, { agreementTurn: 0 }, { notes: 'gate code 123' }]) {
      expect((await handle(event('book', input)))?.status).toBe('invalid');
    }
    verify.mockResolvedValue(false);
    expect((await handle(event('book')))?.status).toBe('unknown');
    expect(api.createAppResponse).not.toHaveBeenCalled();
  });
  it('invalidates old checks on a new failed check or changed hours', async () => {
    await handle(event('check'));
    api.runNativeContainerRequest.mockResolvedValueOnce(result({ ...open, settings_version: 2 }));
    expect((await handle(event('book')))?.status).toBe('unknown');
    api.runNativeContainerRequest.mockResolvedValueOnce(result({ available: false, reason: 'overlap' }));
    expect((await handle(event('check', { time: '15:00' })))?.status).toBe('unavailable');
    expect((await handle(event('book')))?.status).toBe('invalid');
    expect(rows).toHaveLength(0);
  });
  it('rejects a concurrent save without claiming confirmation', async () => {
    await handle(event('check'));
    api.runNativeContainerRequest.mockResolvedValueOnce(result(open)).mockResolvedValueOnce(result({ code: 'overlap' }, 409));
    expect((await handle(event('book')))?.status).toBe('unavailable');
    expect(api.updateAppResponse).not.toHaveBeenCalled();
  });
  it('checks with no writes, saves once, replays safely, and does not re-confirm a cancellation', async () => {
    expect((await handle(event('check')))?.status).toBe('available');
    expect(rows).toHaveLength(0);
    const reply = await handle(event('book'));
    expect(reply).toMatchObject({ status: 'booked', date: '2030-03-05', time: '13:00', minutes: 45 });
    expect(reply).not.toHaveProperty('from');
    expect(rows[0].answers.status).toBe('confirmed');
    expect(walk).toMatchObject({ dog_name: 'Buddy', source_id: 'row-1', settings_version: 1 });
    expect(await handle(event('book'))).toEqual(reply);
    walk!.status = 'cancelled';
    expect((await handle(event('book')))?.status).toBe('unknown');
    expect(books()).toHaveLength(1);
    expect(rows).toHaveLength(1);
  });
  it('never confirms from an acknowledgement alone', async () => {
    await handle(event('check'));
    api.runNativeContainerRequest.mockResolvedValueOnce(result(open)).mockResolvedValueOnce(result({ ok: true }, 201));
    expect((await handle(event('book')))?.status).toBe('unknown');
    expect(api.updateAppResponse).not.toHaveBeenCalled();
  });
});
