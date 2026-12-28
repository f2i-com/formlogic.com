// @vitest-environment jsdom
// Home in cloud mode: its list is read again on each visit, and the figures that hang on it are
// asked for once, after the list is in.
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { Form } from '../types/form';
import type { Activity } from '../lib/dashboardActivity';

const server = vi.hoisted(() => ({ forms: [] as unknown[] }));
const readDashboardActivity = vi.hoisted(() => vi.fn(async (ids: string[]): Promise<Activity[]> => ids.map(() => ({ totalResponses: 4, lastResponseAt: null, responsesByDate: [] }))));
vi.mock('../lib/dashboardActivity', () => ({ readDashboardActivity }));
vi.mock('../lib/api', () => {
  const known: Record<string, unknown> = {
    isAdminActing: () => false,
    isDemoMode: () => false,
    isAuthenticated: () => true,
    getResponses: vi.fn(async () => ({ data: { responses: [] } })),
    // A read takes longer than putting the figures kept from the last visit on the page.
    getForms: vi.fn(async () => {
      await new Promise((resolve) => setTimeout(resolve, 5));
      return { data: { forms: server.forms } };
    }),
    getInstalledPacks: vi.fn(async () => ({ data: { installations: [] } })),
    getApps: vi.fn(async () => ({ data: { apps: [], count: 0 } })),
  };
  return { api: new Proxy(known, { get: (target, name: string) => (name in target ? target[name] : async () => ({ data: {} })) }) };
});

import { api } from '../lib/api';
import { useAuthStore } from '../stores/authStore';
import { useFormStore } from '../stores/formStore';
import { Dashboard } from './Dashboard';

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;

const row = (id: string, title: string, responseCount: number) => ({
  id, title, status: 'published', fields: [], fieldCount: 2, settings: {}, theme: {}, responseCount,
  createdAt: '2026-12-01 00:00:00', updatedAt: '2026-12-01 00:00:00',
}) as unknown as Form;

let root: Root;
let host: HTMLElement;
beforeEach(() => {
  vi.clearAllMocks();
  localStorage.clear();
  server.forms = [row('f1', 'Intake', 4)];
  useAuthStore.setState({ user: { id: 'u1', email: 'owner@example.test' } });
  useFormStore.setState({ forms: [row('f1', 'Intake', 4)], storageMode: 'api', isInitialized: true, isLoading: false, error: null, savingFormIds: {}, saveErrors: {} });
  host = document.createElement('div');
  document.body.appendChild(host);
});
afterEach(async () => {
  await act(async () => root.unmount());
  host.remove();
  useFormStore.setState({ forms: [] });
  useAuthStore.setState({ user: null });
});
async function visit() {
  root = createRoot(host);
  await act(async () => root.render(<MemoryRouter><Dashboard /></MemoryRouter>));
  await act(async () => { await new Promise((resolve) => setTimeout(resolve, 30)); });
}
const leave = () => act(async () => root.unmount());

it('shows a form made elsewhere, and asks for the figures once', async () => {
  server.forms = [row('f1', 'Intake', 4), row('f2', 'Made elsewhere', 0)];
  await visit();
  expect(api.getForms).toHaveBeenCalledTimes(1);
  expect(host.textContent).toContain('Made elsewhere');
  expect(readDashboardActivity).toHaveBeenCalledTimes(1);
  expect(readDashboardActivity.mock.calls[0][0]).toEqual(['f1', 'f2']);
});

it('keeps the figures of a moment ago while the counts agree, and asks again when they do not', async () => {
  await visit();
  await leave();
  await visit();
  expect(readDashboardActivity).toHaveBeenCalledTimes(1);
  await leave();
  server.forms = [row('f1', 'Intake', 5)];
  await visit();
  expect(readDashboardActivity).toHaveBeenCalledTimes(2);
});

it('links the newest response from the figures, and reads a list only where they do not name it', async () => {
  server.forms = [row('f1', 'Intake', 4), row('f2', 'Kept in a table', 2)];
  readDashboardActivity.mockResolvedValueOnce([
    { totalResponses: 4, lastResponseAt: '2026-12-02 09:00:00', lastResponseId: 'r-newest', responsesByDate: [] },
    { totalResponses: 2, lastResponseAt: '2026-12-01 09:00:00', lastResponseId: null, responsesByDate: [] },
  ]);
  vi.mocked(api.getResponses).mockResolvedValueOnce({ data: { responses: [{ id: 'r-listed', submittedAt: '2026-12-01 09:00:00' }] } } as never);
  await visit();
  expect(vi.mocked(api.getResponses).mock.calls).toEqual([['f2', { limit: 1 }]]);
  const kept = Object.entries(localStorage).map(([, value]) => String(value)).find((value) => value.includes('r-newest'));
  expect(kept).toContain('r-listed');
});

it('takes the keyboard into a form’s menu, round it, and back to its button', async () => {
  await visit();
  const trigger = host.querySelector<HTMLButtonElement>('button[aria-label="Actions for Intake"]')!;
  const items = () => [...document.querySelectorAll<HTMLElement>('[role="menu"] [role="menuitem"]')];
  const press = (key: string) => act(async () => { document.activeElement!.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true })); });
  await act(async () => trigger.click());
  expect(document.activeElement).toBe(items()[0]);
  await press('ArrowUp');
  expect(document.activeElement).toBe(items().at(-1));
  await press('Tab');
  expect(items()).toEqual([]);
  expect(document.activeElement).toBe(trigger);
});
