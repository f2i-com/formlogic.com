// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { ConnectorAssignment, ConnectorAssignments } from '../../lib/api';
import type { App } from '../../types/app';
import { AokieRouting } from './AokieRouting';

const api = vi.hoisted(() => ({
  getConnectorAssignments: vi.fn(), getDesktopConnections: vi.fn(), putConnectorAssignment: vi.fn(),
}));
vi.mock('../../lib/api', () => ({ api }));

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;
let root: Root;
const container = document.createElement('div');
const setBusy = vi.fn();
const source = { id: 'desk', name: 'Cafe phone', slug: 'cafe-phone' } as App;
const receptionist = { appId: source.id, appName: source.name };
const business = { appId: 'business', appName: 'Pizza Place' };
const assigned: ConnectorAssignment = {
  ...receptionist, connectorId: 'aokie', appSlug: source.slug, desktopConnectionId: null,
  desktopDeviceName: null, desktopInstanceId: null, desktopLastSeenAt: null,
};
const desktop = (name: string, lastSeenAt: string | null = '2026-12-20 14:59:59') =>
  ({ id: name, deviceName: name, desktopInstanceId: name, lastSeenAt });
const pin = { ...assigned, desktopConnectionId: 'Kitchen' };
const button = () => container.querySelector('button')!;
const status = () => container.querySelector('[role=status]')?.textContent ?? '';
const action = (label: string) => [...container.querySelectorAll('button')].find(b => b.textContent === label);
const click = async (label: string) => { await act(async () => action(label)!.click()); };

async function mount(busy = false) {
  await act(async () => root.render(<MemoryRouter>
    <AokieRouting source={source} busy={busy} setBusy={setBusy} />
  </MemoryRouter>));
}
async function check(overrides: Partial<ConnectorAssignments> = {}, aiOnly: string[] = []) {
  const data = { assignments: [assigned], candidates: { aokie: [receptionist] }, desktops: [desktop('Kitchen')], ...overrides };
  api.getConnectorAssignments.mockResolvedValue({ data });
  api.getDesktopConnections.mockResolvedValue({
    data: { connections: data.desktops.map(d => ({ ...d, aiOnly: aiOnly.includes(d.id) })) },
  });
  await mount();
  await act(async () => button().click());
}

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(new Date('2026-12-20T15:00:00Z'));
  document.body.append(container);
  root = createRoot(container);
});
afterEach(async () => {
  await act(async () => root.unmount());
  container.remove();
  vi.useRealTimers();
  vi.resetAllMocks();
});

describe('Aokie routing check', () => {
  it('reads only on demand, cooperates with the setup dialog and links to the desktop settings', async () => {
    await mount(true);
    expect(button().disabled).toBe(true);
    expect(button().textContent).toBe('Check OAIY routing');
    expect(container.querySelector('a')?.getAttribute('href')).toBe('/settings#linked-desktops');
    expect(api.getConnectorAssignments).not.toHaveBeenCalled();
    await check();
    expect(setBusy.mock.calls).toEqual([[true], [false]]);
    expect(status()).toContain('assigned to Cafe phone');
    expect(status()).toContain('automatically to Kitchen');
    expect(status()).toContain('Live audio needs a separate test');
    expect(action('Review assignment')).toBeUndefined();
    expect(api.putConnectorAssignment).not.toHaveBeenCalled();
  });

  it('checks the receptionist source even if the business app has the assignment', async () => {
    await check({ assignments: [{ ...assigned, connectorId: 'another' }, { ...assigned, ...business, appSlug: 'pizza' }],
      candidates: { aokie: [receptionist] } });
    expect(status()).toContain('different app, Pizza Place (/pizza)');
    expect(status()).toContain('Cafe phone (/cafe-phone)');
  });

  it.each<{ candidates: ConnectorAssignments['candidates']; message: string }>([
    { candidates: {}, message: 'no eligible app' },
    { candidates: { aokie: [receptionist] }, message: 'Cafe phone is the only eligible app' },
    { candidates: { aokie: [business] }, message: 'Only Pizza Place is eligible' },
    { candidates: { aokie: [business, receptionist] }, message: 'ambiguous with 2 eligible apps' },
  ])('distinguishes unassigned routing with $message', async ({ candidates, message }) => {
    await check({ assignments: [], candidates, desktops: [] });
    expect(status()).toContain('unassigned');
    expect(status()).toContain(message);
    expect(status()).toContain('No linked desktops');
    if (!candidates.aokie?.some(app => app.appId === source.id)) expect(status()).toContain('connector permissions');
    expect(api.getDesktopConnections).not.toHaveBeenCalled();
    expect(!!action('Review assignment')).toBe(!!candidates.aokie?.some(app => app.appId === source.id));
    expect(api.putConnectorAssignment).not.toHaveBeenCalled();
  });

  it('honours a desktop pin over another online machine, with the 90-second heartbeat threshold', async () => {
    await check({ assignments: [pin], desktops: [desktop('Office'), desktop('Kitchen', '2026-12-20 14:58:30')] });
    expect(status()).toContain('pinned desktop Kitchen is offline');
    await check({ assignments: [pin], desktops: [desktop('Office'), desktop('Kitchen', '2026-12-20 14:58:31')] });
    expect(status()).toContain('pinned to Kitchen');
    expect(status()).toContain('heartbeat is recent');
  });

  it('retires a stale heartbeat and obtains a fresh one only on demand', async () => {
    vi.useFakeTimers({ toFake: ['Date', 'setTimeout', 'clearTimeout'] });
    vi.setSystemTime(new Date('2026-12-20T15:00:00Z'));
    await check({ desktops: [desktop('Kitchen', '2026-12-20 14:58:31')] });
    expect(status()).toContain('automatically to Kitchen');
    await act(async () => { vi.advanceTimersByTime(1000); });
    expect(status()).toContain('heartbeat check has expired');
    expect(status()).not.toContain('automatically to Kitchen');
    expect(api.getConnectorAssignments).toHaveBeenCalledTimes(1);
    await check();
    expect(status()).toContain('automatically to Kitchen');
    expect(status()).not.toContain('check has expired');
  });

  it('warns about missing pins, offline machines and ambiguous commands, excluding AI-only links', async () => {
    await check({ assignments: [pin], desktops: [desktop('Office')] });
    expect(status()).toContain('pinned desktop is missing');
    await check({ desktops: [desktop('Kitchen', null), desktop('Server')] }, ['Server']);
    expect(status()).toContain('No desktop is online for commands');
    await check({ desktops: [desktop('Kitchen'), desktop('Server')] }, ['Server']);
    expect(status()).toContain('automatically to Kitchen');
    await check({ desktops: [desktop('Kitchen'), desktop('Office')] });
    expect(status()).toContain('Command routing is ambiguous');
  });

  it('keeps connection failures visible and discards stale results on retry', async () => {
    api.getDesktopConnections.mockRejectedValueOnce(new Error('offline'));
    await check();
    expect(status()).toContain('Could not verify');
    api.getConnectorAssignments.mockResolvedValueOnce({ error: 'failure' });
    await act(async () => button().click());
    expect(status()).toBe('');
    expect(container.querySelector('[role=alert]')?.textContent).toContain('Could not check routing');
    expect(setBusy).toHaveBeenLastCalledWith(false);
  });
});

describe('explicit Aokie assignment', () => {
  const old = { ...pin, ...business, appSlug: 'pizza' };
  const before = { assignments: [old], candidates: { aokie: [business, receptionist] }, desktops: [desktop('Kitchen')] };
  const after = { ...before, assignments: [pin] };

  it('shows both apps and account-wide impact, allows cancelling, then assigns only the source and verifies the pin', async () => {
    await check(before);
    await click('Review assignment');
    expect([...container.querySelectorAll('dd')].map(d => d.textContent)).toEqual(['Pizza Place (/pizza)', 'Cafe phone (/cafe-phone)']);
    expect(container.textContent).toContain('every app on this account');
    await click('Cancel');
    expect(action('Confirm assignment')).toBeUndefined();
    expect(api.putConnectorAssignment).not.toHaveBeenCalled();
    await click('Review assignment');
    api.getConnectorAssignments.mockResolvedValueOnce({ data: before }).mockResolvedValueOnce({ data: after });
    api.putConnectorAssignment.mockResolvedValue({ data: after });
    await click('Confirm assignment');
    expect(api.putConnectorAssignment.mock.calls).toEqual([[{ connectorId: 'aokie', appId: source.id }]]);
    expect(api.getConnectorAssignments).toHaveBeenCalledTimes(3);
    expect(status()).toContain('Assignment verified');
    expect(status()).toContain('pinned to Kitchen');
    expect(action('Review assignment')).toBeUndefined();
  });

  it('can assign a previously unassigned source without a desktop pin', async () => {
    const initial = { ...before, assignments: [] };
    const final = { ...before, assignments: [assigned] };
    await check(initial);
    await click('Review assignment');
    expect(container.querySelector('dd')?.textContent).toBe('Unassigned');
    api.getConnectorAssignments.mockResolvedValueOnce({ data: initial }).mockResolvedValueOnce({ data: final });
    api.putConnectorAssignment.mockResolvedValue({ data: final });
    await click('Confirm assignment');
    expect(status()).toContain('Assignment verified');
    expect(status()).toContain('automatically to Kitchen');
  });

  it.each([
    { what: 'assigned app', updated: after },
    { what: 'desktop pin', updated: { ...before, assignments: [{ ...old, desktopConnectionId: null }] } },
    { what: 'eligibility', updated: { ...before, candidates: { aokie: [business] } } },
  ])('stops if the $what changes before confirmation', async ({ updated }) => {
    await check(before);
    await click('Review assignment');
    api.getConnectorAssignments.mockResolvedValueOnce({ data: updated });
    await click('Confirm assignment');
    expect(api.putConnectorAssignment).not.toHaveBeenCalled();
    expect(container.querySelector('[role=alert]')?.textContent).toContain('Routing changed');
    expect(action('Confirm assignment')).toBeUndefined();
    expect(setBusy).toHaveBeenLastCalledWith(false);
  });

  it.each([
    { what: 'app differs', updated: before },
    { what: 'pin was removed', updated: { ...after, assignments: [assigned] } },
  ])('does not report success when a fresh read shows the $what', async ({ updated }) => {
    await check(before);
    await click('Review assignment');
    api.getConnectorAssignments.mockResolvedValueOnce({ data: before }).mockResolvedValueOnce({ data: updated });
    api.putConnectorAssignment.mockResolvedValue({ data: after });
    await click('Confirm assignment');
    expect(api.putConnectorAssignment).toHaveBeenCalledTimes(1);
    expect(container.querySelector('[role=alert]')?.textContent).toContain('Could not verify');
    expect(status()).toBe('');
    expect(setBusy).toHaveBeenLastCalledWith(false);
  });
});
