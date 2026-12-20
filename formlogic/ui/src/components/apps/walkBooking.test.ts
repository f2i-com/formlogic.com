import { beforeEach, describe, expect, it, vi } from 'vitest';
import { appointment, confirmWalk, findWalk, saveWalk, walkNotes, walkSuggestion, type SavedWalk } from './walkBooking';
import { supportsSourceLookup } from './receptionistForms';

const api = vi.hoisted(() => ({
  getAppResponseById: vi.fn(), runNativeContainerRequest: vi.fn(), updateAppResponse: vi.fn(),
}));
vi.mock('../../lib/api', () => ({ api }));
vi.mock('../../lib/nativeHosting', () => ({ bytesToBase64: (b: Uint8Array) => btoa(String.fromCharCode(...b)) }));

const raw = { id: 'request-7', answers: {
  status: 'requested', service: 'Dog walking', date: '2026-12-21', time: '09:30', caller_name: 'Joe', call_id: 'call-2',
} };
const row = appointment(raw)!;
const booked: SavedWalk = {
  source_id: row.id, id: 5, version: 2, walk_date: '2026-12-22', start_time: '10:15', minutes: 45,
  dog_name: 'Pepper', suburb: 'Newtown', client_name: 'Joe', phone: '0491570006', notes: '', status: 'confirmed',
};
const wire = (body: object, status = 200) => ({ data: { result: { status, bodyBase64: btoa(JSON.stringify(body)) } } });
const reconcile = () => confirmWalk('walks', 'appt', row, booked, true);
beforeEach(() => {
  vi.resetAllMocks();
  api.getAppResponseById.mockResolvedValue({ data: { response: raw } });
  api.runNativeContainerRequest.mockResolvedValue(wire({ walk: booked }));
  api.updateAppResponse.mockResolvedValue({ data: { response: { id: row.id } } });
});

describe('walk details from the call', () => {
  const caller = (text: string) => ({ speaker: 'Caller', text });
  const dog = caller('I would like to book a walk for my dog Charlie in Newtown.');
  const time = caller("I'd like a 30-minute walk tomorrow at 11 in the morning.");
  const bot = { speaker: 'Aokie', text: 'My dog Otis in Melbourne. Is this a 60 minute walk?' };

  it('uses explicit caller details across split sentences, omitting handling information', () => {
    expect(walkSuggestion([dog, bot, time, caller('Please keep him on the lead.')]))
      .toEqual({ dog: 'Charlie', suburb: 'Newtown', minutes: 30 });
    expect(walkSuggestion([caller('My dog Molly in North Sydney.'), caller('Forty five minutes please.')]))
      .toEqual({ dog: 'Molly', suburb: 'North Sydney', minutes: 45 });
  });
  it('leaves ambiguous details, corrections and unrelated statements for staff', () => {
    for (const turns of [
      [bot], [dog], [time], [dog, time, caller('45 minutes.')], [dog, time, caller('Actually, it is Paddington.')],
      [dog, time, caller('My dog Clover in Glebe.')], [dog, time, caller('Cancel it please.')],
      [caller('My dog Charlie in Newtown and the door code is 9999.'), time],
    ]) expect(walkSuggestion(turns)).toBeNull();
  });
  it('only replaces the stock internal reference for this specific call', () => {
    const stock = 'Booking request recorded during call call_1 from caller agreement turn 9. Caller: Joe. This is a request only; the team must confirm it.';
    expect(walkNotes(stock, 'call_1')).toContain('Awaiting confirmation');
    expect(walkNotes(stock, 'call_2')).toBe(stock);
    expect(walkNotes(stock + ' Staff note.', 'call_1')).toBe(stock + ' Staff note.');
    expect(walkNotes('Bring a lead.', 'call_1')).toBe('Bring a lead.');
  });
});

describe('walk appointment review', () => {
  it('keeps the original booking path on older versions and ignores unrelated manifests', () => {
    expect(supportsSourceLookup('{"id":"dog-walking","version":"1.0.9"}', 'dog-walking')).toBe(false);
    expect(supportsSourceLookup('{"id":"dog-walking","version":"1.1.0"}', 'dog-walking')).toBe(true);
    expect(supportsSourceLookup('{"id":"food-orders","version":"1.2.1"}', 'dog-walking')).toBe(false);
    expect(supportsSourceLookup('invalid', 'dog-walking')).toBe(false);
    expect(appointment({ ...raw, id: '../another' })).toBeNull();
    expect(appointment({ ...raw, answers: { status: 'confirmed' } })).toBeNull();
  });

  it('uses the appointment response as the source, including when one call requests multiple walks', async () => {
    api.runNativeContainerRequest.mockResolvedValueOnce(wire({ walk: null }))
      .mockResolvedValueOnce(wire({ ok: true, id: 5 }, 201));
    expect(await findWalk('walks', row.id)).toBeNull();
    const form = new FormData();
    form.set('minutes', '45');
    form.set('walk_date', booked.walk_date);
    form.set('start_time', booked.start_time);
    const result = await saveWalk('walks', 'appt', row, form);
    const request = api.runNativeContainerRequest.mock.calls[1][1];
    expect(request.method).toBe('POST');
    expect(JSON.parse(atob(request.bodyBase64))).toMatchObject({ source_id: row.id, minutes: 45 });
    await confirmWalk('walks', 'appt', row, result, false);
    expect(api.runNativeContainerRequest).toHaveBeenCalledTimes(2);
  });

  it('updates Aokie with the scheduled time after an interrupted update without rebooking', async () => {
    api.updateAppResponse.mockResolvedValueOnce({ error: 'network' });
    await expect(reconcile()).rejects.toThrow('Aokie');
    await reconcile();
    expect(api.updateAppResponse).toHaveBeenLastCalledWith('walks', 'appt', row.id, {
      answers: { status: 'confirmed', date: booked.walk_date, time: booked.start_time },
    });
    for (const [, request] of api.runNativeContainerRequest.mock.calls) {
      expect(request).toMatchObject({ method: 'GET', path: '/api/walks/source/request-7' });
    }
  });

  it.each([
    null, { ...booked, status: 'cancelled' }, { ...booked, status: 'completed' },
    { ...booked, version: 3 }, { ...booked, start_time: '10:30' }, { ...booked, id: 8 },
    { ...booked, source_id: 'other' }, { ...booked, walk_date: 'invalid' }, { ...booked, minutes: 99 },
  ])('refuses a changed, missing or invalid saved walk %#', async walk => {
    api.runNativeContainerRequest.mockResolvedValue(wire({ walk }));
    await expect(reconcile()).rejects.toThrow();
    expect(api.updateAppResponse).not.toHaveBeenCalled();
  });

  it('stops before writing to either app if the receptionist edited the original request', async () => {
    api.getAppResponseById.mockResolvedValue({ data: { response: { ...raw, answers: { ...raw.answers, notes: 'Cancel request' } } } });
    await expect(saveWalk('walks', 'appt', row, new FormData())).rejects.toThrow('Refresh');
    await expect(reconcile()).rejects.toThrow('Aokie');
    expect(api.runNativeContainerRequest).not.toHaveBeenCalled();
    expect(api.updateAppResponse).not.toHaveBeenCalled();
  });
});
