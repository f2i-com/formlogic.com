// @vitest-environment jsdom
import { describe, expect, it, vi } from 'vitest';
import type { MarketplaceDemoSession } from './api';
import { subscribeDemoDesign, type DemoDesignPreview } from './demoDesign';

const slug = 'test-studio';
const session: MarketplaceDemoSession = {
  slug, renderMode: 'sandbox_web', sourceProtected: false, token: 'example',
  framePath: '/demo/example', hasBackend: false, backendRuntime: null, expiresAt: '',
  catalogueDesign: { slug, primary: '#884433', secondary: '#eecc00', choices: [] },
};

function viewer(info = session) {
  const current = document.createElement('iframe');
  document.body.append(current);
  const set = vi.fn<(preview: DemoDesignPreview | null) => void>();
  const unsubscribe = subscribeDemoDesign({ current }, info, set);
  const port = { postMessage: vi.fn(), close: vi.fn(), onmessage: null as null | ((e: { data: number }) => void) };
  function offer(origin = 'null', source: Window | null = current.contentWindow) {
    const message = new MessageEvent('message', { data: 'fl-demo:design', source, origin });
    Object.defineProperty(message, 'ports', { value: [port] });
    window.dispatchEvent(message);
  }
  return { offer, set, port, close() { unsubscribe?.(); current.remove(); } };
}

describe('sandbox design preview', () => {
  it('requires matching server design metadata and a message from its own opaque frame', () => {
    for (const info of [{ ...session, catalogueDesign: null }, { ...session, slug: 'different' }]) {
      const v = viewer(info);
      v.offer();
      expect(v.set).not.toHaveBeenCalled();
      v.close();
    }
    const v = viewer();
    v.offer('https://example.com');
    v.offer('null', window);
    expect(v.set).not.toHaveBeenCalled();
    v.offer();
    v.offer();
    expect(v.set).toHaveBeenCalledTimes(1);
    expect(v.port.postMessage).not.toHaveBeenCalled();
    v.close();
  });

  it('only applies acknowledged, explicit design changes and releases the port on dismissal', async () => {
    const v = viewer();
    v.offer();
    const { apply } = v.set.mock.calls[0][0]!;
    expect(await apply({ logo: 'https://example.org/mark' })).toBe(false);
    expect(await apply({ primary: '#ffffff' })).toBe(false);
    expect(v.port.postMessage).not.toHaveBeenCalled();
    const result = apply({ primary: '#ffffff', secondary: '#000000' });
    expect(v.port.postMessage).toHaveBeenCalledWith({
      id: 1, logo: undefined, colours: { primary: '#ffffff', secondary: '#000000', on: '#000000',
        'on-secondary': '#ffffff', ink: '#4d4d4d', soft: '#ffffff', paper: '#eeeeee' },
    });
    v.port.onmessage!({ data: 0 });
    expect(await apply({})).toBe(false);
    v.port.onmessage!({ data: 1 });
    await expect(result).resolves.toBe(true);
    const restore = apply({});
    expect(v.port.postMessage).toHaveBeenLastCalledWith({ id: 2, colours: null, logo: undefined });
    v.close();
    await expect(restore).resolves.toBe(false);
    expect(await apply({})).toBe(false);
    expect(v.port.close).toHaveBeenCalledTimes(1);
  });
});
