import { beforeEach, expect, it, vi } from 'vitest';
import { binding, blankSelection, resourceDesk, resourceList, savedSelection, selectionName } from './appointmentResources';

const request = vi.hoisted(() => vi.fn());
vi.mock('../../lib/api', () => ({ api: { runNativeContainerRequest: request } }));
const app = 'fbed356f-d11c-4b9e-84df-14fceba1c9ab';
const spec = (id: string) => resourceDesk(JSON.stringify({id}))!;
const practice = spec('fl-149-practice-room-bookings');
const meeting = spec('fl-219-meeting-room-av-checks');
const hire = spec('fl-001-equipment-hire');
const selection = { resource: 'room-a', account: 'person', extra: 'projector' };
const room = { id: 'room-a', name: 'Blue Room' };
const list = { timezone: 'Australia/Sydney', resources: [room], accounts: [{ id: 'person', name: 'Sam' }],
  extras: [{id: 'projector', name: 'Projector', room_id: 'room-a'}] };
const brief = (value: string) => 'desk\napp\nname\nhours\n[Appointment resource: ' + value + ']';
beforeEach(() => request.mockReset());

it('selects only supported manifests including the original meeting room app', () => {
  expect(resourceDesk('broken')).toBeUndefined();
  expect(spec('fl-151-barber-walk-in-queue')).toBeUndefined();
  expect(spec('fl-210-recording-studio-mixes').account).toBe('Studio project');
  expect(spec('fl-188-community-hall-bookings').account).toBe('Booking group');
  const old = { slug: 'fl-219-meeting-room-av-checks', name: 'Meeting Room AV Support & Equipment Checks' };
  expect(resourceDesk(JSON.stringify(old))).toBe(meeting);
  expect(resourceDesk(JSON.stringify({ ...old, id: 'other' }))).toBeUndefined();
});
it('requires a matching active resource, practitioner and compatible equipment', () => {
  expect(selectionName(practice, list, selection)).toBe('Blue Room with Projector');
  expect(selectionName(practice, { ...list, accounts: [] }, selection)).toBe('');
  expect(selectionName(practice, { ...list, resources: [] }, selection)).toBe('');
  expect(selectionName(practice, { ...list, extras: [{ ...list.extras[0], room_id: 'elsewhere' }] }, selection)).toBe('');
  expect(selectionName(practice, list, { ...selection, extra: '' })).toBe('Blue Room');
});
it('round trips the fixed choice and refuses duplicate, malformed or foreign markers', () => {
  const value = binding(practice, app, selection);
  expect(savedSelection(brief(value), app, practice)).toEqual(selection);
  expect(savedSelection('normal staff booking', app, meeting)).toBeUndefined();
  expect(() => savedSelection(brief(value), app, hire)).toThrow();
  expect(() => savedSelection(brief(value), app, meeting)).toThrow();
  expect(() => savedSelection(brief(value), 'another', practice)).toThrow();
  expect(() => savedSelection(brief(value) + brief(value), app, practice)).toThrow();
  expect(() => savedSelection(brief(value.slice(0,-1) + '|'), app, practice)).toThrow();
  expect(() => binding(hire, app, selection)).toThrow();
  expect(() => binding(practice, app, blankSelection)).toThrow();
  expect(binding(hire, app, { ...blankSelection, resource: 'asset_1' })).toBe('hire | ' + app + ' | asset_1 | - | -');
});
it('loads choices from the selected app and refuses ambiguous responses', async () => {
  const reply = (body: unknown) => ({ data: { result: { status: 200, bodyBase64: btoa(JSON.stringify(body)) } } });
  request.mockResolvedValueOnce(reply(list)).mockResolvedValueOnce(reply({ ...list, resources: [room, room] }))
    .mockResolvedValueOnce({ data: { result: { status: 403 } } });
  await expect(resourceList('suites')).resolves.toEqual(list);
  expect(request).toHaveBeenCalledWith('suites', expect.objectContaining({ method: 'GET', path: '/api/aokie/resources' }));
  await expect(resourceList('suites')).rejects.toThrow();
  await expect(resourceList('suites')).rejects.toThrow();
});
