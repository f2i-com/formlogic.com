// @vitest-environment jsdom
// One record on its own page: a read that failed is not a deleted record, and an edit is not
// dropped by the way out.
import { act, useEffect } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { Link, MemoryRouter, Route, Routes, useLocation } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const server = vi.hoisted(() => ({ answer: null as null | object }));
vi.mock('../lib/api', () => {
  const known: Record<string, unknown> = {
    isAdminActing: () => false,
    isDemoMode: () => false,
    isAuthenticated: () => true,
    getForm: vi.fn(async () => ({ data: { form: {
      id: 'f1', title: 'Intake', status: 'published', settings: {}, theme: {},
      fields: [{ id: 'name', type: 'short_text', label: 'Your name', required: false, properties: {}, order: 0 }],
    } } })),
    getResponse: vi.fn(async () => server.answer ?? { data: { response: { id: 'r1', formId: 'f1', submittedAt: '2026-12-01 00:00:00', answers: { name: 'Ada' }, status: 'submitted' } } }),
  };
  return { api: new Proxy(known, { get: (target, name: string) => (name in target ? target[name] : async () => ({ data: {} })) }) };
});
vi.mock('../lib/crypto/formCrypto', () => ({
  getFormPrivacyState: async () => 'plain', getFormPrivacy: async () => false,
  cacheCommittedResponse: vi.fn(), sealResponseForUpdate: vi.fn(), openResponsesForForm: vi.fn(),
}));
vi.mock('../components/app-runtime/RelatedRecordsPanel', () => ({ RelatedRecordsPanel: () => null }));

import ResponseWorkspace from '../components/responses/ResponseWorkspace';
import { useFormStore } from '../stores/formStore';
import FormResponseView from './FormResponseView';

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;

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
  server.answer = null;
  window.matchMedia = vi.fn().mockReturnValue({ matches: false, addListener: vi.fn(), removeListener: vi.fn(), addEventListener: vi.fn(), removeEventListener: vi.fn() });
  useFormStore.setState({ forms: [], storageMode: 'api', isInitialized: true });
  host = document.createElement('div');
  document.body.appendChild(host);
  root = createRoot(host);
});
afterEach(async () => { await act(async () => root.unmount()); host.remove(); });

const settle = () => act(async () => { await new Promise((resolve) => setTimeout(resolve, 20)); });
async function open() {
  await act(async () => root.render(
    <MemoryRouter initialEntries={['/responses/f1/r1']}><Where /><Link to="/dashboard">Sidebar home</Link>
      <Routes><Route element={<ResponseWorkspace />}><Route path="/responses/:formId" element={null} /><Route path="/responses/:formId/:responseId" element={<FormResponseView />} /></Route></Routes>
    </MemoryRouter>,
  ));
  await settle();
}
const named = (label: string) => [...document.querySelectorAll<HTMLElement>('button, a')].find((b) => (b.getAttribute('aria-label') ?? b.textContent?.trim()) === label);
const click = (label: string) => act(async () => named(label)!.click());
const input = () => host.querySelector<HTMLInputElement>('dd input');
const type = (text: string) => act(async () => {
  Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!.call(input(), text);
  input()!.dispatchEvent(new Event('input', { bubbles: true }));
});
const unloadIsHeldUp = () => {
  const event = new Event('beforeunload', { cancelable: true });
  window.dispatchEvent(event);
  return event.defaultPrevented;
};

describe('a record that did not load', () => {
  it('offers another try when the server failed, and shows the record when that works', async () => {
    server.answer = { error: 'Service unavailable', status: 503 };
    await open();
    expect(host.textContent).toContain("We couldn't load this record");
    expect(host.textContent).not.toContain('Record not found');
    server.answer = null;
    await click('Try again');
    await settle();
    expect(host.textContent).toContain('Ada');
  });

  it('is called missing only when the server says it is', async () => {
    server.answer = { error: 'Response not found', status: 404 };
    await open();
    expect(host.textContent).toContain('Record not found');
    expect(named('Try again')).toBeUndefined();
  });
});

describe('leaving an edit', () => {
  it.each([['Cancel', '/responses/f1/r1'], ['Back', '/responses/f1'], ['Intake', '/responses/f1'], ['Sidebar home', '/dashboard']])('asks before %s drops a change', async (way, to) => {
    await open();
    await click('Edit record');
    await type('Grace');
    expect(unloadIsHeldUp()).toBe(true);
    await click(way);
    expect(at).toBe('/responses/f1/r1');
    await click('Keep editing');
    expect(input()!.value).toBe('Grace');
    await click(way);
    await click('Discard changes');
    await settle();
    expect(at).toBe(to);
    expect(input()).toBeNull();
    expect(unloadIsHeldUp()).toBe(false);
  });

  it('does not ask when nothing was changed', async () => {
    await open();
    await click('Edit record');
    expect(unloadIsHeldUp()).toBe(false);
    await click('Cancel');
    expect(named('Keep editing')).toBeUndefined();
    expect(input()).toBeNull();
  });

  it('names the input by the answer’s label', async () => {
    await open();
    await click('Edit record');
    expect(document.getElementById(input()!.getAttribute('aria-labelledby')!)?.textContent).toBe('Your name');
  });
});
