// @vitest-environment jsdom
// What a visit shows while the session check is still out: the landing page to a visitor, and
// nothing at all to a browser that may have an account.
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const session = vi.hoisted(() => ({ answer: (() => {}) as (result: unknown) => void, loaded: [] as string[] }));
vi.mock('./lib/api', () => ({
  api: new Proxy({}, {
    get: (_, name: string) => {
      if (name === 'getMe') return () => new Promise((resolve) => { session.answer = resolve; });
      if (name.startsWith('is')) return () => false;
      return async () => ({ data: { forms: [], apps: [] } });
    },
  }),
}));
const page = (name: string) => { session.loaded.push(name); return () => <p>{name} page</p>; };
vi.mock('./pages/Landing', () => ({ Landing: page('Landing') }));
vi.mock('./pages/Dashboard', () => ({ Dashboard: page('Dashboard') }));
vi.mock('./pages/Login', () => ({ Login: page('Login') }));
vi.mock('./components/layout/AppShell', async () => {
  const { Outlet } = await import('react-router-dom');
  session.loaded.push('AppShell');
  return { AppShell: () => <Outlet /> };
});

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;

const account = (more = {}) => ({ id: 'u1', email: 'owner@example.test', ...more });
const keep = (user: unknown) => localStorage.setItem('formlogic-auth', JSON.stringify({ state: { user }, version: 0 }));
const CSRF = 'formlogic_csrf';

let root: Root;
let host: HTMLElement;

/** Open the site afresh, the module's own first requests included. */
async function open(path: string) {
  window.history.replaceState(null, '', path);
  vi.resetModules();
  const { default: App } = await import('./App');
  root = createRoot(host);
  await act(async () => root.render(<App />));
  await settle();
}
const settle = async () => { for (let i = 0; i < 3; i++) await act(async () => { await vi.dynamicImportSettled(); }); };
const answer = async (result: unknown) => { await act(async () => session.answer(result)); await settle(); };

beforeEach(() => {
  localStorage.clear();
  session.loaded.length = 0;
  host = document.createElement('div');
  document.body.appendChild(host);
});
afterEach(async () => {
  await act(async () => root.unmount());
  host.remove();
  document.cookie = `${CSRF}=; max-age=0`;
});

describe('before the session check answers', () => {
  it('shows a visitor the landing page, and loads nothing of the workspace', async () => {
    await open('/');
    expect(host.textContent).toBe('Landing page');
    expect(session.loaded).toEqual(['Landing']);
    await answer({ error: 'Not signed in', status: 401 });
    expect(host.textContent).toBe('Landing page');
  });

  it('shows no page to a browser that keeps an account, and has Home loaded by the answer', async () => {
    keep(account());
    await open('/');
    expect(host.textContent).toBe('');
    expect(host.querySelector('[role="status"]')).not.toBeNull();
    expect([...session.loaded].sort()).toEqual(['AppShell', 'Dashboard']);
    await answer({ data: { user: account() } });
    expect(host.textContent).toBe('Dashboard page');
  });

  it('waits where only the session cookie’s companion is left', async () => {
    document.cookie = `${CSRF}=abc`;
    await open('/');
    expect(host.textContent).toBe('');
    await answer({ error: 'Not signed in', status: 401 });
    expect(host.textContent).toBe('Landing page');
  });

  it('shows the landing page to the demo account, whose "/" it is', async () => {
    keep(account({ isDemo: true }));
    await open('/');
    expect(host.textContent).toBe('Landing page');
  });

  it('waits on every other page, so nobody signs in while the answer is out', async () => {
    await open('/login');
    expect(host.textContent).toBe('');
    await answer({ error: 'Not signed in', status: 401 });
    expect(host.textContent).toBe('Login page');
  });

  it('gives way to Home if the visitor turns out to be signed in', async () => {
    await open('/');
    expect(host.textContent).toBe('Landing page');
    await answer({ data: { user: account() } });
    expect(host.textContent).toBe('Dashboard page');
  });
});
