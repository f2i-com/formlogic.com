// @vitest-environment jsdom
// A restored backup makes new forms and apps. The lists read before it went on showing the account
// as it was, so the Forms page looked as if nothing had been restored.
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';

import { api } from '../lib/api';
import { useAppStore } from '../stores/appStore';
import { useAuthStore } from '../stores/authStore';
import { useFormStore } from '../stores/formStore';
import { useToastStore } from '../stores/toastStore';
import { Settings } from './Settings';

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;

const before = { refreshForms: useFormStore.getState().refreshForms, fetchApps: useAppStore.getState().fetchApps };
const refreshForms = vi.fn(async () => {});
const fetchApps = vi.fn(async () => {});
let root: Root;
let host: HTMLElement;

beforeEach(async () => {
  vi.clearAllMocks();
  vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ error: true, message: 'Not in this test' }), { status: 500, headers: { 'Content-Type': 'application/json' } })));
  window.matchMedia = vi.fn().mockReturnValue({ matches: false, addListener: vi.fn(), removeListener: vi.fn(), addEventListener: vi.fn(), removeEventListener: vi.fn() });
  window.scrollTo = vi.fn() as unknown as typeof window.scrollTo;
  Element.prototype.scrollIntoView = vi.fn();
  useFormStore.setState({ refreshForms });
  useAppStore.setState({ fetchApps });
  useAuthStore.setState({ user: { id: 'u1', email: 'a@example.test' } });
  host = document.createElement('div');
  document.body.appendChild(host);
  root = createRoot(host);
  await act(async () => root.render(<MemoryRouter initialEntries={['/settings#your-data']}><Settings /></MemoryRouter>));
  refreshForms.mockClear();
  fetchApps.mockClear();
  useToastStore.setState({ toasts: [] });
});
afterEach(async () => {
  await act(async () => root.unmount());
  host.remove();
  useAuthStore.setState({ user: null });
  useFormStore.setState({ refreshForms: before.refreshForms });
  useAppStore.setState({ fetchApps: before.fetchApps });
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

async function restore() {
  const input = [...host.querySelectorAll<HTMLInputElement>('input[type="file"]')].find((el) => /zip|flbk/.test(el.accept))!;
  Object.defineProperty(input, 'files', { configurable: true, value: [new File(['x'], 'backup.zip')] });
  await act(async () => { input.dispatchEvent(new Event('change', { bubbles: true })); });
  const confirm = [...document.querySelectorAll<HTMLButtonElement>('[role="dialog"] button')].find((b) => /restore/i.test(b.textContent ?? ''))!;
  await act(async () => confirm.click());
  await act(async () => { await new Promise((resolve) => setTimeout(resolve, 0)); });
}
const restoredToast = () => useToastStore.getState().toasts.find((t) => t.title === 'Backup restored');

it('has the Forms and Apps lists read again', async () => {
  vi.spyOn(api, 'importAccountBackup').mockResolvedValue({ data: { apps: [], forms: [{ id: 'f1', title: 'Intake' }], flows: 0, bindings: 0, responses: 1, files: 0 } } as never);
  await restore();
  expect(restoredToast()?.message).toBe('Created 0 apps, 1 form, 1 record and 0 files.');
  expect(refreshForms).toHaveBeenCalledTimes(1);
  expect(fetchApps).toHaveBeenCalledWith(true);
});

it('leaves them alone when nothing was restored', async () => {
  vi.spyOn(api, 'importAccountBackup').mockResolvedValue({ error: 'Not a backup' } as never);
  await restore();
  expect(restoredToast()).toBeUndefined();
  expect(refreshForms).not.toHaveBeenCalled();
});
