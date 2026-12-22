// @vitest-environment jsdom
// The server stores an app's settings as one map, whole. This page has two of them (the install
// name and colour), so it sends the rest back with them, and they have to be the ones the server
// holds now: the copy read when the page opened may have been changed since in another tab.
import { act, type ReactNode } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';

const server = vi.hoisted(() => ({ settings: {} as Record<string, unknown>, down: false }));
vi.mock('../../lib/api', () => ({
  api: {
    isAdminActing: () => false,
    isDemoMode: () => false,
    getApps: vi.fn(async () => (server.down
      ? { error: 'Service unavailable', status: 503 }
      : { data: { apps: [{ id: 'a1', name: 'Shop', slug: 'shop', status: 'draft', theme: {}, settings: { ...server.settings } }] } })),
    updateApp: vi.fn(async (_id: string, body: { settings: Record<string, unknown> }) => {
      server.settings = body.settings;
      return { data: { app: { id: 'a1', name: 'Shop', slug: 'shop', status: 'draft', theme: {}, settings: body.settings } } };
    }),
  },
}));
vi.mock('../../components/layout/Header', () => ({ Header: ({ title, actions }: { title: string; actions?: ReactNode }) => <header><h1>{title}</h1>{actions}</header> }));
vi.mock('../../components/apps/CustomDomainsPanel', () => ({ CustomDomainsPanel: () => null }));
vi.mock('../../components/apps/AppLogicPanel', () => ({ AppLogicPanel: () => null }));
vi.mock('../../components/apps/FlowsPanel', () => ({ FlowsPanel: () => null }));
vi.mock('../../components/desktop/LocalRuntimePanel', () => ({ LocalRuntimePanel: () => null }));
vi.mock('../../components/ui/ShareQrCode', () => ({ ShareQrCode: () => null }));

import { api } from '../../lib/api';
import { useAppStore } from '../../stores/appStore';
import { useToastStore } from '../../stores/toastStore';
import { AppDeploySettings } from './AppDeploySettings';

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;

let root: Root;
let host: HTMLElement;
beforeEach(async () => {
  vi.clearAllMocks();
  Object.assign(server, { settings: { landingPage: 'home', pwaShortName: 'Shop' }, down: false });
  useAppStore.setState({ apps: [], error: null });
  useToastStore.setState({ toasts: [] });
  host = document.createElement('div');
  document.body.appendChild(host);
  root = createRoot(host);
  await act(async () => root.render(
    <MemoryRouter initialEntries={['/apps/a1/deploy']}><Routes><Route path="/apps/:appId/deploy" element={<AppDeploySettings />} /></Routes></MemoryRouter>,
  ));
  await act(async () => { await new Promise((resolve) => setTimeout(resolve, 0)); });
});
afterEach(async () => {
  await act(async () => root.unmount());
  host.remove();
  useAppStore.setState({ apps: [], error: null });
});

async function saveName(name: string) {
  const input = [...host.querySelectorAll<HTMLInputElement>('input')].find((el) => el.value === 'Shop')!;
  await act(async () => {
    Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!.call(input, name);
    input.dispatchEvent(new Event('input', { bubbles: true }));
  });
  await act(async () => [...host.querySelectorAll('button')].find((b) => b.textContent === 'Save PWA settings')!.click());
  await act(async () => { await new Promise((resolve) => setTimeout(resolve, 0)); });
}

it('keeps what another tab saved since this page was opened', async () => {
  server.settings = { landingPage: 'orders', signup: 'closed', pwaShortName: 'Shop' };
  await saveName('Corner shop');
  expect(server.settings).toMatchObject({ landingPage: 'orders', signup: 'closed', pwaShortName: 'Corner shop' });
});

it('changes nothing when the current settings cannot be read, and says so', async () => {
  server.down = true;
  await saveName('Corner shop');
  expect(api.updateApp).not.toHaveBeenCalled();
  expect(useToastStore.getState().toasts).toMatchObject([{ type: 'error', title: 'Not saved' }]);
});
