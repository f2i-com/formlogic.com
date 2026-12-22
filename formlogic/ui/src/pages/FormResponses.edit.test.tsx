// @vitest-environment jsdom
// The responses table around its own edit dialog and Refresh button: an edit is not dropped by a
// stray Escape, and a refresh that failed does not pass for one that found nothing new.
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const server = vi.hoisted(() => ({ down: false, hold: null as null | Promise<void> }));
vi.mock('../lib/api', () => {
  const form = {
    id: 'f1', title: 'Intake', status: 'published', settings: {}, theme: {}, responseCount: 1,
    fields: [{ id: 'name', type: 'short_text', label: 'Your name', required: false, properties: {}, order: 0 }],
  };
  const known: Record<string, unknown> = {
    isAdminActing: () => false,
    isDemoMode: () => false,
    isAuthenticated: () => true,
    getForm: vi.fn(async () => ({ data: { form } })),
    getResponses: vi.fn(async () => {
      if (server.hold) await server.hold;
      return server.down ? { error: 'Service unavailable', status: 503 }
        : { data: { responses: [{ id: 'r1', formId: 'f1', submittedAt: '2026-12-01 00:00:00', answers: { name: 'Ada' }, status: 'submitted' }] } };
    }),
    updateResponse: vi.fn(async () => ({ data: { success: true } })),
  };
  return { api: new Proxy(known, { get: (target, name: string) => (name in target ? target[name] : async () => ({ data: {} })) }) };
});
vi.mock('../lib/crypto/formCrypto', () => ({
  getFormPrivacyState: async () => 'plain', getFormPrivacy: async () => false,
  cacheCommittedResponse: vi.fn(), sealResponseForUpdate: vi.fn(), openResponsesForForm: vi.fn(),
}));
vi.mock('../components/builder', () => ({ CsvImportWizard: () => null }));
vi.mock('../components/builder/EmbedModal', () => ({ EmbedModal: () => null }));

import { api } from '../lib/api';
import ResponseWorkspace from '../components/responses/ResponseWorkspace';
import { useFormStore } from '../stores/formStore';
import { useToastStore } from '../stores/toastStore';
import FormResponses from './FormResponses';

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;

let root: Root;
let host: HTMLElement;
beforeEach(async () => {
  vi.clearAllMocks();
  Object.assign(server, { down: false, hold: null });
  localStorage.clear();
  vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} });
  window.matchMedia = vi.fn().mockReturnValue({ matches: false, addListener: vi.fn(), removeListener: vi.fn(), addEventListener: vi.fn(), removeEventListener: vi.fn() });
  useFormStore.setState({ forms: [], storageMode: 'api', isInitialized: true });
  useToastStore.setState({ toasts: [] });
  host = document.createElement('div');
  document.body.appendChild(host);
  root = createRoot(host);
  await act(async () => root.render(
    <MemoryRouter initialEntries={['/responses/f1']}><Routes><Route element={<ResponseWorkspace />}><Route path="/responses/:formId" element={<FormResponses />} /></Route></Routes></MemoryRouter>,
  ));
  await settle();
});
afterEach(async () => {
  await act(async () => root.unmount());
  host.remove();
  vi.unstubAllGlobals();
});

const settle = () => act(async () => { await new Promise((resolve) => setTimeout(resolve, 20)); });
const named = (label: string) => [...document.querySelectorAll('button')].find((b) =>
  [b.textContent?.trim(), b.getAttribute('aria-label'), b.title].some((name) => name?.startsWith(label)))!;
const click = (label: string) => act(async () => named(label).click());
const input = () => document.querySelector<HTMLInputElement>('[role="dialog"] input')!;
const type = (text: string) => act(async () => {
  Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!.call(input(), text);
  input().dispatchEvent(new Event('input', { bubbles: true }));
});
const escape = () => act(async () => { document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true })); });
/** The dialogs still open; one that is fading out stays in the page for a moment. */
const asks = () => !!named('Keep editing');
const unloadIsHeldUp = () => {
  const event = new Event('beforeunload', { cancelable: true });
  window.dispatchEvent(event);
  return event.defaultPrevented;
};

describe('leaving the edit dialog', () => {
  it('closes at once when nothing was changed', async () => {
    await click('Edit');
    expect(input().value).toBe('Ada');
    expect(unloadIsHeldUp()).toBe(false);
    await escape();
    expect(asks()).toBe(false);
  });

  it.each([['Escape', escape], ['Cancel', () => click('Cancel')], ['the close button', () => click('Close modal')]])('asks before %s drops a change', async (_name, leave) => {
    await click('Edit');
    await type('Grace');
    expect(unloadIsHeldUp()).toBe(true);
    await leave();
    expect(asks()).toBe(true);
    await click('Keep editing');
    expect(input().value).toBe('Grace');
    await leave();
    await click('Discard changes');
    expect(unloadIsHeldUp()).toBe(false);
    expect(api.updateResponse).not.toHaveBeenCalled();
    // The next edit starts from the record, not from what was dropped.
    await settle();
    await click('Edit');
    expect(input().value).toBe('Ada');
  });

  it('does not ask after a save', async () => {
    await click('Edit');
    await type('Grace');
    await click('Save Changes');
    await settle();
    expect(api.updateResponse).toHaveBeenCalledWith('f1', 'r1', { answers: { name: 'Grace' } });
    expect(asks()).toBe(false);
    expect(unloadIsHeldUp()).toBe(false);
  });

  it('names each input by its label', async () => {
    await click('Edit');
    const label = document.querySelector('[role="dialog"] label')!;
    expect(label.textContent).toBe('Your name');
    expect(input().getAttribute('aria-labelledby')).toBe(label.id);
    expect(label.getAttribute('for')).toBe(input().id);
  });
});

describe('Refresh', () => {
  it('says so when it failed, and keeps the rows', async () => {
    server.down = true;
    await click('Refresh responses');
    await settle();
    expect(useToastStore.getState().toasts).toMatchObject([{ type: 'error', title: 'Could not refresh the responses', message: 'The list is as it was before. Service unavailable' }]);
    expect(host.textContent).toContain('Ada');
  });

  it('stays quiet when the page reread itself on coming back to the tab', async () => {
    server.down = true;
    await act(async () => { window.dispatchEvent(new Event('focus')); });
    await settle();
    expect(useToastStore.getState().toasts).toEqual([]);
  });

  it('reads once when coming back fires both events', async () => {
    vi.mocked(api.getResponses).mockClear();
    let release!: () => void;
    server.hold = new Promise((resolve) => { release = resolve; });
    await act(async () => { window.dispatchEvent(new Event('focus')); document.dispatchEvent(new Event('visibilitychange')); });
    await settle();
    expect(api.getResponses).toHaveBeenCalledTimes(1);
    release();
    await settle();
    await act(async () => { window.dispatchEvent(new Event('focus')); });
    expect(api.getResponses).toHaveBeenCalledTimes(2);
  });
});
