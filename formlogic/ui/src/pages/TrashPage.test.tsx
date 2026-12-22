// @vitest-environment jsdom
// The recycle bin beside the rest of the workspace: what a restore brings back has to show on the
// Forms and Apps pages without a reload, and emptying the bin has to say what it did not delete.
import { act, useEffect } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter, useLocation } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { AccountBackupImportResult, TrashItem } from '../lib/api';

const server = vi.hoisted(() => ({
  bin: [] as unknown[],
  restored: {} as object,
  refused: {} as Record<string, { error: string; status: number }>,
  open: 0,
  mostOpen: 0,
  /** Items whose records are in a table something else uses. */
  kept: [] as string[],
}));
vi.mock('../lib/api', () => ({
  api: {
    isAdminActing: () => false,
    isDemoMode: () => false,
    listTrash: vi.fn(async () => ({ data: { items: [...server.bin] } })),
    restoreTrashItem: vi.fn(async (id: string) => {
      server.bin = server.bin.filter((item) => (item as TrashItem).id !== id);
      return { data: { success: true, restored: server.restored } };
    }),
    purgeTrashItem: vi.fn(async (id: string) => {
      server.open += 1;
      server.mostOpen = Math.max(server.mostOpen, server.open);
      await new Promise((resolve) => setTimeout(resolve, 1));
      server.open -= 1;
      if (server.refused[id]) return server.refused[id];
      server.bin = server.bin.filter((item) => (item as TrashItem).id !== id);
      return { data: server.kept.includes(id) ? { success: true, recordsKept: true, message: 'Its records stay in the table “loads”.' } : { success: true } };
    }),
  },
}));
vi.mock('../components/layout/Header', () => ({ Header: ({ title }: { title: string }) => <h1>{title}</h1> }));

import { api } from '../lib/api';
import { AdminActingContext } from '../components/admin/AdminActingContext';
import { useAppStore } from '../stores/appStore';
import { useAuthStore } from '../stores/authStore';
import { useFormStore } from '../stores/formStore';
import { useToastStore } from '../stores/toastStore';
import { TrashPage } from './TrashPage';

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;

const deleted = (id: string, kind: TrashItem['kind'], name: string, more: Partial<TrashItem> = {}): TrashItem => ({
  id, kind, name, originalId: `old-${id}`, sizeBytes: 2048, meta: { counts: {} }, status: 'trashed',
  deletedAt: '2026-12-01 00:00:00', expiresAt: '2026-12-31 00:00:00', daysRemaining: 9, ...more,
});
const restored = (more: Partial<AccountBackupImportResult>): AccountBackupImportResult => ({ apps: [], forms: [], flows: 0, bindings: 0, responses: 0, files: 0, ...more });

const forms = { refreshForms: useFormStore.getState().refreshForms };
const apps = { fetchApps: useAppStore.getState().fetchApps };
const refreshForms = vi.fn(async () => {});
const fetchApps = vi.fn(async () => {});

let root: Root;
let host: HTMLElement;
let at = '';
const Where = () => {
  const { pathname } = useLocation();
  useEffect(() => { at = pathname; });
  return null;
};

beforeEach(() => {
  vi.clearAllMocks();
  Object.assign(server, { bin: [], restored: restored({}), refused: {}, open: 0, mostOpen: 0, kept: [] });
  useFormStore.setState({ refreshForms });
  useAppStore.setState({ fetchApps, apps: [] });
  useAuthStore.setState({ user: { id: 'u1', email: 'owner@example.test' } });
  useToastStore.setState({ toasts: [] });
  host = document.createElement('div');
  document.body.appendChild(host);
  root = createRoot(host);
});
afterEach(async () => {
  await act(async () => root.unmount());
  host.remove();
  useFormStore.setState(forms);
  useAppStore.setState({ ...apps, apps: [] });
  useAuthStore.setState({ user: null });
});

const settle = (ms = 20) => act(async () => { await new Promise((resolve) => setTimeout(resolve, ms)); });
async function open(acting = false) {
  const page = <MemoryRouter initialEntries={['/trash']}><Where /><TrashPage /></MemoryRouter>;
  await act(async () => root.render(acting
    ? <AdminActingContext.Provider value={{ ownerId: 'u-owner', ownerEmail: 'other@example.test' }}>{page}</AdminActingContext.Provider> : page));
  await settle();
}
const button = (label: string, within: ParentNode = host) =>
  [...within.querySelectorAll('button')].find((b) => b.textContent?.trim() === label || b.getAttribute('aria-label') === label);
async function click(target: HTMLElement | undefined) {
  expect(target).toBeDefined();
  await act(async () => target!.click());
  await settle();
}
const dialog = () => document.querySelector('[role="dialog"]')!;
const toasts = () => useToastStore.getState().toasts;
const restoreButton = () => [...host.querySelectorAll('button')].find((b) => /^Restore/.test(b.getAttribute('aria-label') ?? b.textContent ?? ''));

describe('records that stay', () => {
  it('says so, in place of “deleted forever”, for one form and for the whole bin', async () => {
    server.bin = [deleted('t1', 'form', 'Loads'), deleted('t2', 'form', 'Intake')];
    server.kept = ['t1'];
    await open();
    await click(button('Delete forever'));
    await click(button('Delete forever', dialog()));
    expect(toasts()[0]).toMatchObject({ type: 'info', title: '“Loads” deleted, its records were kept', message: 'Its records stay in the table “loads”.' });

    server.bin = [deleted('t1', 'form', 'Loads'), deleted('t2', 'form', 'Intake')];
    useToastStore.setState({ toasts: [] });
    await act(async () => root.unmount());
    root = createRoot(host);
    await open();
    await click([...host.querySelectorAll('button')].find((b) => /^Empty/.test(b.textContent?.trim() ?? '')));
    await click(button('Delete everything', dialog()));
    expect(toasts()[0]).toMatchObject({ title: 'Recycle bin emptied', message: '2 items deleted forever. The records of 1 form were kept in a table something else uses.' });
  });
});

describe('restoring', () => {
  it('has the Forms and Apps lists read again, and opens the form that came back', async () => {
    server.bin = [deleted('t1', 'form', 'Intake')];
    // The id was taken meanwhile, so the form came back under another: the answer knows which.
    server.restored = restored({ forms: [{ id: 'new-1', title: 'Intake' }], responses: 1 });
    await open();
    await click(restoreButton());
    expect(refreshForms).toHaveBeenCalledTimes(1);
    expect(fetchApps).toHaveBeenCalledWith(true);
    expect(toasts()[0]).toMatchObject({ type: 'success', message: 'Back in place: 1 form, 1 record.', action: { label: 'Open form' } });
    await act(async () => toasts()[0].action!.onClick());
    expect(at).toBe('/builder/new-1');
  });

  it('opens an app, not one of the forms that came back with it', async () => {
    server.bin = [deleted('t1', 'app', 'Bookings')];
    server.restored = restored({ apps: [{ id: 'app-1', name: 'Bookings' }], forms: [{ id: 'f1', title: 'Booking' }] });
    await open();
    await click(restoreButton());
    expect(toasts()[0].action?.label).toBe('Open app');
    await act(async () => toasts()[0].action!.onClick());
    expect(at).toBe('/apps/app-1/studio');
  });

  it('offers nothing to open for a flow, which the answer does not name', async () => {
    server.bin = [deleted('t1', 'flow', 'Nightly')];
    server.restored = restored({ flows: 1 });
    await open();
    await click(restoreButton());
    expect(toasts()[0].title).toContain('Nightly');
    expect(toasts()[0].action).toBeUndefined();
  });

  it('leaves an administrator’s own lists alone, and opens the form in the account it belongs to', async () => {
    server.bin = [deleted('t1', 'form', 'Intake')];
    server.restored = restored({ forms: [{ id: 'f1', title: 'Intake' }] });
    await open(true);
    await click(restoreButton());
    expect(refreshForms).not.toHaveBeenCalled();
    expect(fetchApps).not.toHaveBeenCalled();
    await act(async () => toasts()[0].action!.onClick());
    expect(at).toBe('/admin/builder/f1');
  });
});

describe('emptying the bin', () => {
  it('asks first, then deletes every item, a few at a time', async () => {
    server.bin = Array.from({ length: 11 }, (_, i) => deleted(`t${i}`, 'form', `Form ${i}`));
    await open();
    await click(button('Empty bin'));
    expect(api.purgeTrashItem).not.toHaveBeenCalled();
    expect(dialog().textContent).toContain('All 11 items in the bin will be permanently deleted');
    await act(async () => button('Delete everything', dialog())!.click());
    await settle(100);
    expect(api.purgeTrashItem).toHaveBeenCalledTimes(11);
    expect(server.mostOpen).toBeLessThanOrEqual(4);
    expect(toasts()).toMatchObject([{ type: 'success', title: 'Recycle bin emptied', message: '11 items deleted forever.' }]);
    expect(host.textContent).toContain('The recycle bin is empty.');
  });

  it('says how many are left, which, and why, when some could not be deleted', async () => {
    server.bin = [deleted('t1', 'form', 'Intake'), deleted('t2', 'app', 'Bookings'), deleted('t3', 'flow', 'Nightly')];
    // t3 has gone from the bin already, which is what was asked for.
    server.refused = { t2: { error: 'The file is in use.', status: 500 }, t3: { error: 'Not found', status: 404 } };
    await open();
    await click(button('Empty bin'));
    await click(button('Delete everything', dialog()));
    expect(toasts()).toMatchObject([{ type: 'error', title: '2 of 3 items deleted', message: 'Still in the bin: “Bookings”. The file is in use.' }]);
    expect(host.textContent).toContain('Bookings');
    expect(host.textContent).not.toContain('Intake');
  });

  it('counts what a filter hides, and leaves an item that is being restored', async () => {
    server.bin = [deleted('t1', 'form', 'Intake'), deleted('t2', 'app', 'Bookings'), deleted('t3', 'form', 'Survey', { status: 'restoring' })];
    await open();
    const type = host.querySelector<HTMLSelectElement>('select[aria-label="Deleted item type"]')!;
    await act(async () => { type.value = 'app'; type.dispatchEvent(new Event('change', { bubbles: true })); });
    await click(button('Empty bin'));
    expect(dialog().textContent).toContain('All 2 items in the bin will be permanently deleted');
    expect(dialog().textContent).toContain('including the ones your filters hide');
    await click(button('Delete everything', dialog()));
    expect(vi.mocked(api.purgeTrashItem).mock.calls.map(([id]) => id)).toEqual(['t1', 't2']);
  });
});
