// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { api, type CatalogPack } from '../../lib/api';
import { DemoCatalogue } from './DemoCatalogue';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

const pack = (slug: string, extras: Partial<CatalogPack> = {}) => ({
  id: slug, slug, name: slug, itemType: 'softn_app', demoEnabled: true, tags: [], ...extras,
}) as CatalogPack;
const result = (packs: CatalogPack[]) => ({ data: { packs, page: 1, total: packs.length, totalPages: 1, limit: 12 } });
let root: Root;
let host: HTMLDivElement;

beforeEach(() => {
  host = document.createElement('div');
  document.body.append(host);
  root = createRoot(host);
  vi.spyOn(api, 'getPackFacets').mockResolvedValue({ data: { tags: [], categories: [] } });
});
afterEach(async () => {
  await act(async () => root.unmount());
  host.remove();
  vi.restoreAllMocks();
});

async function mount(path = '/dashboard') {
  await act(async () => root.render(<MemoryRouter initialEntries={[path]}><DemoCatalogue /></MemoryRouter>));
}

describe('demo catalogue', () => {
  it('does not start sessions while browsing, including on an address pointing to a preview', async () => {
    const session = vi.spyOn(api, 'startMarketplaceDemo');
    vi.spyOn(api, 'browsePacks').mockResolvedValue(result([
      pack('yes'), pack('disabled', { demoEnabled: false }), pack('unknown', { demoEnabled: undefined }),
      pack('plugin', { itemType: 'plugin' }),
    ]));
    await mount('/dashboard?preview=yes');
    expect(api.getPackFacets).toHaveBeenCalledWith('softn_app');
    expect(host.querySelectorAll('[aria-haspopup="dialog"]')).toHaveLength(1);
    expect(host.querySelector('[aria-label="Try yes"]')).not.toBeNull();
    expect(session).not.toHaveBeenCalled();
  });

  it('opens one named preview, keeps the frame keyboard reachable and returns to the filtered card', async () => {
    const session = vi.spyOn(api, 'startMarketplaceDemo').mockResolvedValue({ data: {
      slug: 'salon', token: 'copy', expiresAt: new Date(Date.now() + 1_800_000).toISOString(),
      hasBackend: false, backendRuntime: null, renderMode: 'sandbox_web', sourceProtected: false,
      framePath: '/api/packs/catalog/salon/demo/frame/copy/',
    } });
    const browse = vi.spyOn(api, 'browsePacks').mockResolvedValue(result([pack('salon', { name: 'Salon Studio' })]));
    await mount('/dashboard?tag=hairdressing');
    const opener = host.querySelector<HTMLButtonElement>('[aria-label="Try Salon Studio"]')!;
    opener.focus();
    await act(async () => opener.click());
    const dialog = document.querySelector<HTMLElement>('[role="dialog"][aria-label="Salon Studio"]')!;
    const frame = dialog.querySelector('iframe[title="Salon Studio live sandbox"]')!;
    const details = dialog.querySelector<HTMLAnchorElement>('a[aria-label="App details"]')!;
    expect(details.getAttribute('href')).toBe('/packs/salon');
    expect(frame.compareDocumentPosition(details) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(session).toHaveBeenCalledExactlyOnceWith('salon');
    await act(async () => dialog.querySelector<HTMLButtonElement>('[aria-label="Close modal"]')!.click());
    expect(document.activeElement).toBe(opener);
    expect(host.querySelector<HTMLSelectElement>('select[aria-label="Tag"]')?.value).toBe('hairdressing');
    expect(browse).toHaveBeenCalledTimes(1);
  });

  it('keeps the filters and retries an outage without reporting an empty catalogue', async () => {
    const browse = vi.spyOn(api, 'browsePacks').mockResolvedValueOnce({ error: 'Network' }).mockResolvedValue(result([pack('barber')]));
    await mount('/dashboard?industry=personal-care&tag=barbershop&category=Beauty');
    expect(host.querySelector('[role="alert"]')?.textContent).toContain('Couldn’t load apps');
    expect(host.textContent).not.toContain('No apps found');
    await act(async () => host.querySelector<HTMLButtonElement>('[role="alert"] button')!.click());
    expect(browse).toHaveBeenLastCalledWith(expect.objectContaining({
      industry: 'personal-care', category: 'Beauty', tag: 'barbershop', itemType: 'softn_app',
    }));
    expect(host.querySelector('[aria-label="Try barber"]')).not.toBeNull();
  });

  it('shows an empty state and a way back to the unfiltered catalogue', async () => {
    vi.spyOn(api, 'browsePacks').mockResolvedValueOnce(result([])).mockResolvedValue(result([pack('barber')]));
    await mount('/dashboard?tag=unknown');
    expect(host.textContent).toContain('No apps found');
    await act(async () => host.querySelector<HTMLButtonElement>('button')!.click());
    expect(host.querySelector('[aria-label="Try barber"]')).not.toBeNull();
  });
});
