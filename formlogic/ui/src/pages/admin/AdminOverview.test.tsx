// @vitest-environment jsdom
// The first admin page names what is wrong with the installation, the failures first.
import React, { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({ overview: vi.fn(), health: vi.fn() }));
vi.mock('../../lib/api', () => ({ api: { adminOverview: mocks.overview, getDeepHealth: mocks.health } }));
vi.mock('../../lib/timezone', () => ({ useAdminTimezone: () => 'UTC', formatDateTimeInZone: (date: string) => date }));
vi.mock('../../stores/authStore', () => ({ useAuthStore: (select: (s: { user: { id: string } }) => unknown) => select({ user: { id: 'admin-1' } }) }));
import { AdminOverview } from './AdminOverview';

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;
let root: Root;
let container: HTMLDivElement;
beforeEach(() => {
  vi.resetAllMocks();
  mocks.overview.mockResolvedValue({ data: {
    stats: { users: 3, admins: 1, onlineUsers: 1, signups7d: 1, apps: 2, forms: 4, flows: 0, responses: 1 },
    maintenance: { enabled: false, message: '' }, version: '1.0.0', sessionEpoch: 0,
  } });
  container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);
});
afterEach(async () => { await act(async () => root.unmount()); container.remove(); });
const mount = () => act(async () => root.render(<MemoryRouter><AdminOverview /></MemoryRouter>));
const ok = { ok: true, critical: true, detail: 'Fine' };

it('lists the failures before the warnings and links to System health', async () => {
  mocks.health.mockResolvedValue({ status: 'degraded', timestamp: '', checks: { ai: { ...ok, critical: false, warning: 'No AI is set up.' }, paypal: ok, database: { ok: false, critical: true, detail: 'Cannot connect' } } });
  await mount();
  const items = [...container.querySelectorAll('li')].map((li) => li.textContent).filter((text) => /AI service|Database/.test(text ?? ''));
  expect(items).toEqual(['Database (failing)Cannot connect', 'AI serviceNo AI is set up.']);
  expect(container.textContent).toContain('1 failing, 1 warning');
  expect(container.querySelector('a[href="/admin/doctor"]')).not.toBeNull();
  // One of each is not "1 new users", "1 records".
  expect(container.textContent).toContain('1 new user this week');
  expect(container.textContent).toContain('1 administrator');
});

it('says so when nothing is wrong, and when it could not ask', async () => {
  mocks.health.mockResolvedValue({ status: 'ok', timestamp: '', checks: { database: ok } });
  await mount();
  expect(container.textContent).toContain('Every check passes');
  mocks.health.mockResolvedValue(null);
  await act(async () => [...container.querySelectorAll('button')].find((b) => b.textContent?.includes('Refresh'))!.click());
  expect(container.textContent).toContain('The checks could not be run');
});
