// @vitest-environment jsdom
import { act, StrictMode } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { api, type MarketplaceDemoSession } from '../../lib/api';
import { ensureSandboxSession, readStoredSandboxSession, sandboxSession } from '../../lib/demoSandboxSession';
import { bumpSessionGeneration, currentSessionGeneration } from '../../lib/sessionGeneration';
import { measurePilot } from '../../lib/pilotMetrics';
import * as demoDesign from '../../lib/demoDesign';
import { MarketplaceDemoFrame } from './MarketplaceDemoFrame';

vi.mock('../../lib/pilotMetrics', () => ({ measurePilot: vi.fn() }));
(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;

let host: HTMLDivElement;
let root: Root;
const slug = 'fl-112-quarry-weighbridge-dockets';
const onReady = vi.fn();
const onReset = vi.fn();

function session(name = slug, token = 'first', ttl = 1_800_000): MarketplaceDemoSession {
  return {
    slug: name, token, expiresAt: new Date(Date.now() + ttl).toISOString(),
    hasBackend: true, backendRuntime: 'php', renderMode: 'sandbox_web', sourceProtected: false,
    framePath: `/api/packs/catalog/${name}/demo/frame/${token}/`,
  };
}
function button(text: string) {
  const match = [...host.querySelectorAll('button')].find(b => b.textContent?.includes(text));
  if (!match) throw new Error('Missing button ' + text + ' in ' + host.textContent);
  return match;
}
async function click(text: string) {
  await act(async () => { button(text).click(); });
}
function mount(name = slug, autoLaunch = false) {
  return act(async () => {
    root.render(<StrictMode><MarketplaceDemoFrame slug={name} name={name} autoLaunch={autoLaunch}
      onSessionReady={onReady} onSessionReset={onReset} /></StrictMode>);
  });
}
beforeEach(() => {
  vi.clearAllMocks();
  bumpSessionGeneration();
  host = document.createElement('div');
  document.body.appendChild(host);
  root = createRoot(host);
});
afterEach(() => {
  act(() => root.unmount());
  host.remove();
  vi.useRealTimers();
  vi.restoreAllMocks();
});

describe('MarketplaceDemoFrame lifecycle', () => {
  it('opens the frame with the day it is here, and keeps it when the page is drawn again after midnight', async () => {
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date(2027, 0, 2, 23, 59));
    vi.spyOn(api, 'startMarketplaceDemo').mockResolvedValue({ data: session() });
    await mount(slug, true);
    const opened = `/api/packs/catalog/${slug}/demo/frame/first/?day=2027-01-02&zone=`;
    expect(host.querySelector('iframe')?.getAttribute('src')).toContain(opened);
    vi.setSystemTime(new Date(2027, 0, 3, 0, 1));
    await mount(slug, true);
    expect(host.querySelector('iframe')?.getAttribute('src')).toContain(opened);
  });

  it('keeps preview colours in the current viewer without replacing the frame or writing to session storage', async () => {
    const start = vi.spyOn(api, 'startMarketplaceDemo').mockResolvedValue({ data: session() });
    const apply = vi.fn().mockResolvedValue(true);
    const cleanup = vi.fn();
    const design = {
      slug, primary: '#16503d', secondary: '#fffefa',
      choices: [{ name: 'Coastal', primary: '#076582', secondary: '#8cdeec' }],
    };
    vi.spyOn(demoDesign, 'subscribeDemoDesign').mockImplementation((ref, target, publish) => {
      expect(ref.current).toBe(host.querySelector('iframe'));
      expect(target.slug).toBe(slug);
      publish({ design, apply });
      return cleanup;
    });
    async function openViewer(refreshSignal = 0) {
      await act(async () => {
        root.render(<MarketplaceDemoFrame slug={slug} name="Quarry" autoLaunch compact fullHeight refreshSignal={refreshSignal} />);
      });
    }
    await openViewer();
    const frame = host.querySelector('iframe')!;
    const toggle = button('Try colours and logo');
    expect(toggle.getAttribute('aria-expanded')).toBe('false');
    await click('Try colours and logo');
    expect(frame.hasAttribute('inert')).toBe(true);
    expect(host.textContent).not.toContain('Save app design');
    await click('Coastal');
    expect(apply).not.toHaveBeenCalled();
    await click('Apply preview');
    expect(apply).toHaveBeenCalledExactlyOnceWith({ primary: '#076582', secondary: '#8cdeec' });
    expect(JSON.stringify(sessionStorage)).not.toContain('#076582');
    expect(frame.hasAttribute('inert')).toBe(false);
    expect(host.querySelector('iframe')).toBe(frame);
    expect(start).toHaveBeenCalledTimes(1);
    expect(document.activeElement).toBe(toggle);
    await click('Try colours and logo');
    expect(button('Coastal').getAttribute('aria-pressed')).toBe('true');
    await click('Restore original design');
    await click('Apply preview');
    expect(apply).toHaveBeenLastCalledWith({});
    expect(host.querySelector('iframe')).toBe(frame);
    await click('Try colours and logo');
    await click('Coastal');
    await click('Apply preview');
    await openViewer(1);
    expect(cleanup).toHaveBeenCalledTimes(1);
    expect(host.querySelector('iframe')).not.toBe(frame);
    await click('Try colours and logo');
    expect(button('Original').getAttribute('aria-pressed')).toBe('true');
    await click('Coastal');
    await act(async () => {
      button('Coastal').dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    });
    expect(apply).toHaveBeenCalledTimes(3);
    expect(document.activeElement).toBe(button('Try colours and logo'));
    expect(host.querySelector('fieldset')).toBeNull();
  });

  it('launches on browsers without AbortSignal.timeout and still bounds stalled requests', async () => {
    vi.useFakeTimers({ toFake:['Date','setTimeout','clearTimeout'] });
    const native = Object.getOwnPropertyDescriptor(AbortSignal, 'timeout');
    Object.defineProperty(AbortSignal, 'timeout', { configurable:true, value:undefined });
    try {
      const network = vi.spyOn(globalThis, 'fetch')
        .mockResolvedValueOnce(new Response(JSON.stringify(session()), { status:201 }))
        .mockImplementationOnce((_url, options) => new Promise<Response>((_resolve, reject) => {
          options?.signal?.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError')));
        }));
      await mount(slug, true);
      expect(host.querySelector('iframe')).not.toBeNull();
      await click('Reset sandbox');
      await act(async () => vi.advanceTimersByTimeAsync(25_001));
      expect(button('Retry sandbox').disabled).toBe(false);
      expect(network).toHaveBeenCalledTimes(2);
    } finally {
      if (native) Object.defineProperty(AbortSignal, 'timeout', native);
      else Reflect.deleteProperty(AbortSignal, 'timeout');
    }
  });

  it('does not mark a blocked document ready and can reload the same copy in a compact workspace', async () => {
    vi.useFakeTimers({ toFake:['Date','setTimeout','clearTimeout'] });
    const start = vi.spyOn(api, 'startMarketplaceDemo').mockResolvedValue({ data: { ...session(), frameSignal: 1 } });
    const reset = vi.spyOn(api, 'resetMarketplaceDemo');
    await act(async () => {
      root.render(<StrictMode><MarketplaceDemoFrame slug={slug} name="Quarry" autoLaunch compact fullHeight /></StrictMode>);
    });
    expect(host.textContent).not.toContain('Try colours and logo');
    const old = host.querySelector('iframe')!;
    expect(old.getAttribute('sandbox')).toBe('allow-scripts allow-forms');
    const signal = (source: Window, origin = 'null') => {
      window.dispatchEvent(new MessageEvent('message', { data:'fl-demo:ready', source, origin }));
    };
    await act(async () => {
      // Even a denied iframe can fire load. Neither that nor unrelated messages prove a guest started.
      old.dispatchEvent(new Event('load'));
      signal(window);
      signal(old.contentWindow!, 'https://other.invalid');
      await vi.advanceTimersByTimeAsync(15_001);
    });
    expect(host.querySelector('[role=alert]')?.textContent).toContain('Still waiting');
    expect(measurePilot).not.toHaveBeenCalledWith('sandbox_ready', slug);
    const stale = old.contentWindow!;
    await click('Reload viewer');
    const fresh = host.querySelector('iframe')!;
    expect(fresh).not.toBe(old);
    expect(fresh.src).toBe(old.src);
    expect(start).toHaveBeenCalledTimes(1);
    expect(reset).not.toHaveBeenCalled();
    await act(async () => signal(stale));
    expect(measurePilot).not.toHaveBeenCalledWith('sandbox_ready', slug);
    await act(async () => {
      signal(fresh.contentWindow!);
      signal(fresh.contentWindow!);
      await vi.advanceTimersByTimeAsync(16_000);
    });
    expect(measurePilot).toHaveBeenCalledExactlyOnceWith('sandbox_ready', slug);
    expect(host.querySelector('[role=alert]')).toBeNull();
  });

  it('starts a fresh copy only on request after a guest reports a script failure', async () => {
    const start = vi.spyOn(api, 'startMarketplaceDemo')
      .mockResolvedValueOnce({data:{...session(), frameSignal:1}})
      .mockResolvedValueOnce({data:{...session(slug, 'new'), frameSignal:1}});
    await mount(slug, true);
    const frame = host.querySelector('iframe')!;
    await act(async () => {
      window.dispatchEvent(new MessageEvent('message', { data:'fl-demo:failed', source:frame.contentWindow, origin:'null' }));
    });
    expect(host.querySelector('[role=alert]')?.textContent).toContain('problem while loading');
    expect(start).toHaveBeenCalledTimes(1);
    expect(measurePilot).not.toHaveBeenCalledWith('sandbox_ready', slug);
    await click('Start fresh copy');
    expect(start).toHaveBeenCalledTimes(2);
    expect(host.querySelector('iframe')?.src).toContain('/new/');
    expect(host.querySelector('[role=alert]')).toBeNull();
  });

  it('stays lazy, retries a failed reset once and completes a successful replacement exactly once', async () => {
    const start = vi.spyOn(api, 'startMarketplaceDemo').mockResolvedValueOnce({ data: session() })
      .mockResolvedValueOnce({ data: session(slug, 'replacement') });
    const reset = vi.spyOn(api, 'resetMarketplaceDemo').mockResolvedValue({ error: 'private details', status: 410 });
    const generation = currentSessionGeneration();
    await mount();
    expect(host.querySelector('iframe')).toBeNull();
    expect(start).not.toHaveBeenCalled();
    await click('Launch Live Sandbox');
    await click('Reset sandbox');
    expect(reset).toHaveBeenCalledExactlyOnceWith(slug, 'first');
    expect(start).toHaveBeenCalledTimes(2);
    expect(button('Reset sandbox').disabled).toBe(false);
    expect(onReset).toHaveBeenCalledTimes(1);
    expect(onReady).toHaveBeenCalledTimes(2);
    expect(host.querySelector('iframe')?.src).toContain('/replacement/');
    expect(currentSessionGeneration()).toBe(generation);
  });

  it('releases busy state when both the reset and replacement fail and allows a manual retry', async () => {
    const start = vi.spyOn(api, 'startMarketplaceDemo').mockResolvedValueOnce({ data: session() })
      .mockResolvedValueOnce({ error: 'secret-token', status: 503, code: 'demo_partial' })
      .mockResolvedValueOnce({ data: session(slug, 'recovered') });
    vi.spyOn(api, 'resetMarketplaceDemo').mockResolvedValue({ status: 500, error: 'private' });
    await mount(slug, true);
    await click('Reset sandbox');
    expect(start).toHaveBeenCalledTimes(2);
    expect(onReset).not.toHaveBeenCalled();
    expect(host.textContent).not.toContain('secret-token');
    expect(host.querySelector('[role="alert"]')?.textContent).toContain('incomplete');
    expect(host.querySelector('iframe')).toBeNull();
    expect(button('Retry sandbox').disabled).toBe(false);
    await click('Retry sandbox');
    expect(start).toHaveBeenCalledTimes(3);
    expect(onReset).not.toHaveBeenCalled();
    expect(host.querySelector('iframe')?.src).toContain('/recovered/');
  });

  it('drops the prior frame and ignores a reset that completes after navigation', async () => {
    vi.spyOn(api, 'startMarketplaceDemo').mockResolvedValue({ data: session() });
    let finish!: () => void;
    vi.spyOn(api, 'resetMarketplaceDemo').mockImplementation(() => new Promise(resolve => {
      finish = () => resolve({ data: { reset: true, expiresAt: session().expiresAt } });
    }));
    await mount(slug, true);
    await click('Reset sandbox');
    expect(button('Reset sandbox').disabled).toBe(true);
    await mount('new-app');
    expect(host.querySelector('iframe')).toBeNull();
    await act(async () => finish());
    expect(onReset).not.toHaveBeenCalled();
    expect(host.querySelector('iframe')).toBeNull();
    expect(button('Launch Live Sandbox').disabled).toBe(false);
  });

  it('shares a single companion session with blocked storage and drops late responses after a session boundary', async () => {
    vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => { throw new Error('denied'); });
    vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => { throw new Error('denied'); });
    const start = vi.spyOn(api, 'startMarketplaceDemo').mockResolvedValue({ data: session() });
    const [first, other] = await Promise.all([ensureSandboxSession(slug), ensureSandboxSession(slug)]);
    expect(first?.token).toBe('first');
    expect(other?.token).toBe(first?.token);
    await mount(slug, true);
    expect(start).toHaveBeenCalledTimes(1);
    await mount('new-app');
    let complete!: () => void;
    start.mockImplementation(() => new Promise(resolve => {
      complete = () => resolve({ data: session('new-app', 'late') });
    }));
    await click('Launch Live Sandbox');
    await act(async () => { bumpSessionGeneration(); complete(); });
    expect(readStoredSandboxSession('new-app')).toBeNull();
    expect(readStoredSandboxSession(slug)).toBeNull();
    expect(host.querySelector('iframe')).toBeNull();
  });

  it('clears the busy state on timeout and hides network URLs containing tokens', async () => {
    const abort = new AbortController();
    const deadline = vi.spyOn(AbortSignal, 'timeout').mockReturnValue(abort.signal);
    const network = vi.spyOn(globalThis, 'fetch').mockImplementationOnce((_url, options) => new Promise<Response>((_resolve, reject) => {
      options?.signal?.addEventListener('abort', () => reject(new DOMException('URL with private-token', 'TimeoutError')));
    })).mockRejectedValueOnce(new Error('URL with private-token'));
    await mount(slug, true);
    expect(deadline).toHaveBeenCalledWith(60_000);
    await act(async () => abort.abort());
    expect(button('Retry sandbox').disabled).toBe(false);
    expect(host.textContent).not.toContain('private-token');
    const result = await api.getMarketplaceDemoTables(slug, 'private-token');
    expect(result.transportFailure).toBe(true);
    expect(result.error).not.toContain('private-token');
    expect(deadline).toHaveBeenCalledWith(15_000);
    expect(network).toHaveBeenCalledTimes(2);
  });

  it('keeps the host login intact on both JSON and non-JSON sandbox denials', async () => {
    const auth = api.isAuthenticated();
    const expired = vi.fn();
    api.onSessionExpired(expired);
    api.setAuthenticated(true);
    const deny = vi.spyOn(globalThis, 'fetch')
      .mockResolvedValueOnce(new Response('{"message":"denied"}', { status: 401 }))
      .mockResolvedValueOnce(new Response('denied', { status: 401 }));
    try {
      expect((await api.resetMarketplaceDemo(slug, 'guest')).status).toBe(401);
      expect((await api.getMarketplaceDemoTables(slug, 'guest')).status).toBe(401);
      expect(deny.mock.calls[0][1]?.credentials).toBe('include');
      expect(api.isAuthenticated()).toBe(true);
      expect(expired).not.toHaveBeenCalled();
    } finally {
      api.removeSessionExpiredCallback(expired);
      api.setAuthenticated(auth);
    }
  });

  it('does not renew verification just because a companion reads the session', async () => {
    vi.useFakeTimers({ toFake: ['Date'] });
    const start = vi.spyOn(api, 'startMarketplaceDemo')
      .mockResolvedValueOnce({ data: session() })
      .mockImplementation(async () => ({ data: session(slug, 'new') }));
    const probe = vi.spyOn(api, 'getMarketplaceDemoTables').mockResolvedValue({ error: 'expired', status: 410 });
    await ensureSandboxSession(slug);
    vi.advanceTimersByTime(240_000);
    expect((await ensureSandboxSession(slug))?.token).toBe('first');
    expect(probe).not.toHaveBeenCalled();
    vi.advanceTimersByTime(61_000);
    expect((await ensureSandboxSession(slug))?.token).toBe('new');
    expect(probe).toHaveBeenCalledTimes(1);
    expect(start).toHaveBeenCalledTimes(2);
  });

  it('warns from the server deadline, catches up after sleep and restarts only on request', async () => {
    vi.useFakeTimers({ toFake: ['Date', 'setTimeout', 'clearTimeout'] });
    const start = vi.spyOn(api, 'startMarketplaceDemo')
      .mockResolvedValueOnce({ data: session(slug, 'short', 135_000) })
      .mockImplementation(async () => ({ data: session(slug, 'new') }));
    await mount(slug, true);
    expect(host.querySelector('time')).toBeNull();
    await act(async () => vi.advanceTimersByTimeAsync(15_001));
    expect(host.querySelector('time')?.dateTime).toBe(onReady.mock.calls[0][0].expiresAt);
    await act(async () => {
      vi.setSystemTime(Date.now() + 500_000);
      document.dispatchEvent(new Event('visibilitychange'));
    });
    expect(host.querySelector('iframe')).toBeNull();
    expect(readStoredSandboxSession(slug)).toBeNull();
    expect(start).toHaveBeenCalledTimes(1);
    await click('Restart sandbox');
    expect(host.querySelector('iframe')?.src).toContain('/new/');
    expect(host.querySelector('time')).toBeNull();
  });

  it('offers a dismissible pilot task with a temporary data notice and install path', async () => {
    vi.spyOn(api, 'startMarketplaceDemo').mockResolvedValue({ data: session() });
    await mount(slug, true);
    await click('Try a task');
    expect(host.textContent).toContain('100 t active');
    expect(host.textContent).toContain('Reset Demo Data');
    expect(host.querySelector('a')?.href).toContain('/packs/' + slug + '#install-app');
    expect(measurePilot).toHaveBeenCalledWith('sample', slug);
    await click('Dismiss task');
    expect(host.querySelector('aside')).toBeNull();
  });

  it.each([
    [404, 'demo_disabled', 'disabled'], [404, 'missing', 'unavailable'], [429, 'demo_capacity', 'capacity'],
    [429, '', 'rate'], [503, 'demo_setup_failed', 'setup'], [undefined, '', 'offline'],
  ] as const)('surfaces a safe issue for %s %s', async (status, code, expected) => {
    vi.spyOn(api, 'startMarketplaceDemo').mockResolvedValue({ status, code, error: 'sensitive-token' });
    const { issue } = await sandboxSession(slug);
    expect(issue?.kind).toBe(expected);
    expect(issue?.message).not.toContain('sensitive-token');
  });

  it('honors a rate-limit wait and does not auto-retry after it', async () => {
    vi.useFakeTimers({ toFake: ['Date', 'setTimeout', 'clearTimeout'] });
    const start = vi.spyOn(api, 'startMarketplaceDemo')
      .mockResolvedValueOnce({ status: 429, error: 'wait', retryAfter: 5 })
      .mockImplementation(async () => ({ data: session() }));
    await mount(slug, true);
    expect(button('Retry sandbox').disabled).toBe(true);
    await act(async () => vi.advanceTimersByTimeAsync(5001));
    expect(button('Retry sandbox').disabled).toBe(false);
    expect(start).toHaveBeenCalledTimes(1);
    await click('Retry sandbox');
    expect(host.querySelector('iframe')).not.toBeNull();
  });
});
