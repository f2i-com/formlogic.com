// @vitest-environment jsdom
// The forms list in cloud mode, where a row holds the number of its questions and not the
// questions themselves.
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Form } from '../types/form';

const server = vi.hoisted(() => ({ forms: [] as unknown[] }));
vi.mock('../lib/api', () => {
  const known: Record<string, unknown> = {
    isAdminActing: () => false,
    isDemoMode: () => false,
    isAuthenticated: () => true,
    getInstalledPacks: vi.fn(async () => ({ data: { installations: [] } })),
    getForms: vi.fn(async () => ({ data: { forms: server.forms } })),
    updateForm: vi.fn(async (_id: string, body: object) => ({ data: { form: body } })),
  };
  return { api: new Proxy(known, { get: (target, name: string) => (name in target ? target[name] : async () => ({ data: {} })) }) };
});
vi.mock('../lib/appGroups', () => ({ fetchAppGroups: vi.fn(async () => []), loadAppGroupsCache: () => null }));

import { api } from '../lib/api';
import { useFormStore } from '../stores/formStore';
import { useToastStore } from '../stores/toastStore';
import { FormsList } from './FormsList';

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;

const row = (id: string, title: string, more: Partial<Form> = {}) => ({
  id, title, status: 'draft', fields: [], fieldCount: 2, settings: {}, theme: {}, responseCount: 0,
  createdAt: '2026-12-01 00:00:00', updatedAt: '2026-12-01 00:00:00', ...more,
}) as unknown as Form;

const duplicateForm = useFormStore.getState().duplicateForm;
let root: Root;
let host: HTMLElement;
beforeEach(() => {
  vi.clearAllMocks();
  localStorage.clear();
  useToastStore.setState({ toasts: [] });
  host = document.createElement('div');
  document.body.appendChild(host);
  root = createRoot(host);
});
afterEach(async () => {
  await act(async () => root.unmount());
  host.remove();
  useFormStore.setState({ forms: [], duplicateForm });
});

const settle = () => act(async () => { await new Promise((resolve) => setTimeout(resolve, 20)); });
async function open(...forms: Form[]) {
  server.forms = forms;
  useFormStore.setState({ forms, storageMode: 'api', isInitialized: true, isLoading: false, error: null, savingFormIds: {}, saveErrors: {} });
  await act(async () => root.render(<MemoryRouter><FormsList /></MemoryRouter>));
  await settle();
}
const button = (label: string) => [...document.querySelectorAll('button')].find((b) => (b.getAttribute('aria-label') ?? b.textContent?.trim()) === label);
const tab = (label: string) => [...host.querySelectorAll<HTMLButtonElement>('[role="tab"]')].find((node) => node.textContent?.startsWith(label))!;
const click = (target: HTMLElement | undefined) => act(async () => target!.click());
const toasts = () => useToastStore.getState().toasts.map((toast) => `${toast.type}: ${toast.title}`);
const status = (id: string) => useFormStore.getState().forms.find((form) => form.id === id)?.status;

it('reads the list again when the page is opened', async () => {
  const held = row('f1', 'Intake');
  useFormStore.setState({ forms: [held], storageMode: 'api', isInitialized: true, isLoading: false, error: null });
  server.forms = [{ ...held, responseCount: 7 }, row('f2', 'Made elsewhere')];
  await act(async () => root.render(<MemoryRouter><FormsList /></MemoryRouter>));
  await settle();
  expect(host.textContent).toContain('Made elsewhere');
  expect(useFormStore.getState().forms.find((form) => form.id === 'f1')?.responseCount).toBe(7);
});

describe('publishing from the list', () => {
  it('is refused for a form with nothing in it, as in the builder', async () => {
    await open(row('f1', 'Empty', { fieldCount: 0 }));
    await click(button('Actions for Empty'));
    await click(button('Publish'));
    await settle();
    expect(toasts()).toEqual(['warning: Add a field first']);
    expect(status('f1')).toBe('draft');
    expect(api.updateForm).not.toHaveBeenCalled();
  });

  it('goes by the row’s count of questions, which the row itself does not hold', async () => {
    await open(row('f1', 'Intake'));
    await click(button('Actions for Intake'));
    await click(button('Publish'));
    await settle();
    expect(status('f1')).toBe('published');
    expect(api.updateForm).toHaveBeenCalledWith('f1', { status: 'published' });
  });
});

it('makes one copy however often Duplicate is pressed', async () => {
  let done!: () => void;
  const copy = vi.fn(() => new Promise<null>((resolve) => { done = () => resolve(null); }));
  await open(row('f1', 'Intake'));
  useFormStore.setState({ duplicateForm: copy as never });
  await settle();
  await click(button('Actions for Intake'));
  const item = button('Duplicate')!;
  await act(async () => { item.click(); item.click(); });
  expect(copy).toHaveBeenCalledTimes(1);
  expect(document.querySelector('[role="menu"]')).toBeNull();
  await act(async () => done());
});

describe('archived forms', () => {
  it('stand in their own tab, and are not counted under All', async () => {
    await open(row('f1', 'Intake'), row('f2', 'Old survey', { status: 'archived' }));
    expect(tab('All').textContent).toContain('1');
    expect(host.textContent).not.toContain('Old survey');
    await click(tab('Archived'));
    expect(host.textContent).toContain('Old survey');
  });

  it('are pointed to when they are all there is', async () => {
    await open(row('f2', 'Old survey', { status: 'archived' }));
    expect(host.textContent).toContain('Every form here is archived');
    await click(button('Show archived forms'));
    expect(host.textContent).toContain('Old survey');
  });
});
