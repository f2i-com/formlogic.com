// @vitest-environment jsdom
// The audit log as an administrator reads it: in words, filtered by the address, older entries on
// asking, and a check that its chain still holds.
import React, { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({ log: vi.fn(), verify: vi.fn() }));
vi.mock('../../lib/api', () => ({ api: { adminAuditLog: mocks.log, verifyAuditIntegrity: mocks.verify } }));
vi.mock('../../lib/timezone', () => ({ useAdminTimezone: () => 'UTC', formatDateTimeInZone: (date: string) => date }));
vi.mock('../../stores/toastStore', () => ({ toast: { error: vi.fn(), success: vi.fn() } }));
import { AdminActivity } from './AdminActivity';
import { activityDetails, activityWords } from './adminActivityText';

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;
let root: Root;
let container: HTMLDivElement;
const event = (over: Record<string, unknown> = {}) => ({
  id: 9, at: '2026-12-01T10:00:00Z', action: 'admin.email_change', actor: { id: 'a-1', email: 'admin@example.test' },
  resourceType: 'user', resourceId: 'u-1', subjectEmail: 'owner@example.test', ip: '203.0.113.4', details: { from: 'old@example.test', confirmed: true, empty: '' }, ...over,
});
beforeEach(() => {
  vi.resetAllMocks();
  mocks.log.mockResolvedValue({ data: { events: [event()], next: null } });
  container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);
});
afterEach(async () => { await act(async () => root.unmount()); container.remove(); });
const mount = (at = '/admin/activity') => act(async () => root.render(<MemoryRouter initialEntries={[at]}><AdminActivity /></MemoryRouter>));
const button = (label: string) => [...container.querySelectorAll('button')].find((b) => b.textContent === label)!;
const rows = () => [...container.querySelectorAll('tbody tr')];

it('says who did what to which account, with a link to each', async () => {
  await mount();
  expect(rows()).toHaveLength(1);
  expect(rows()[0].textContent).toContain('Changed an account’s email');
  expect(rows()[0].textContent).toContain('from: old@example.test · confirmed: yes');
  expect(rows()[0].textContent).not.toContain('empty');
  expect([...rows()[0].querySelectorAll('a')].map((a) => a.getAttribute('href'))).toEqual(['/admin/users/a-1', '/admin/users/u-1']);
});

it('names an account that is gone by its id, and an action it does not know by the action', async () => {
  mocks.log.mockResolvedValue({ data: { events: [event({ actor: { id: 'gone-1', email: null }, action: 'plugin.settings_saved', subjectEmail: null, resourceType: 'plugin', resourceId: 'p-1', details: null })], next: null } });
  await mount();
  expect(rows()[0].textContent).toContain('Plugin settings saved');
  expect(rows()[0].textContent).toContain('gone-1');
  expect(rows()[0].textContent).toContain('plugin p-1');
  expect(rows()[0].querySelector('a')).toBeNull();
});

it('asks for what the address says, and adds older entries under the newer', async () => {
  mocks.log.mockResolvedValueOnce({ data: { events: [event()], next: 9 } }).mockResolvedValue({ data: { events: [event({ id: 4, action: 'auth.login' })], next: null } });
  await mount('/admin/activity?area=admin&who=u-1');
  expect(mocks.log).toHaveBeenLastCalledWith({ area: 'admin', who: 'u-1', before: undefined });
  await act(async () => button('Show older').click());
  expect(mocks.log).toHaveBeenLastCalledWith({ area: 'admin', who: 'u-1', before: 9 });
  expect(rows()).toHaveLength(2);
  expect(rows()[1].textContent).toContain('Signed in');
  expect(button('Show older')).toBeUndefined();
});

it('says whether the log still holds together', async () => {
  mocks.verify.mockResolvedValueOnce({ data: { intact: true, verified: 1200, total: 1200 } }).mockResolvedValue({ data: { intact: false, verified: 40, total: 1200 } });
  await mount();
  await act(async () => button('Check the log').click());
  expect(container.querySelector('[role="status"]')!.textContent).toContain('all 1,200 entries check out');
  await act(async () => button('Check the log').click());
  expect(container.querySelector('[role="status"]')!.textContent).toContain('does not match the one before it');
});

it('offers another try when the log cannot be read', async () => {
  mocks.log.mockResolvedValueOnce({ error: 'The server is busy.' });
  await mount();
  expect(container.querySelector('[role="alert"]')!.textContent).toBe('The server is busy.');
  await act(async () => button('Try again').click());
  expect(rows()).toHaveLength(1);
});

it('puts details in short words', () => {
  expect(activityWords('plugin.data_export')).toBe('Plugin data export');
  expect(activityDetails({ dryRun: false, tables: ['a', 'b'], user_id: 3, nested: { a: 1 } })).toEqual(['dry run: no', 'tables: a, b', 'user id: 3', 'nested: {"a":1}']);
});
