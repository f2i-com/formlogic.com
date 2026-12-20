// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { api } from '../../lib/api';
import type { AppExample } from './StarterExamples';
import { LiveDemoSection } from './LiveDemoSection';

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;

let root: Root | null = null;
let host: HTMLElement | null = null;

async function renderSection(apps: { slug: string; name: string; description: string; logoUrl: null; softnAppSlug?: string }[] = [{ slug: 'crm', name: 'CRM', description: '', logoUrl: null }], examples?: AppExample[]) {
  vi.spyOn(api, 'getDemoApps').mockResolvedValue({ data: { apps } });
  host = document.createElement('div');
  document.body.appendChild(host);
  await act(async () => {
    root = createRoot(host!);
    root.render(<MemoryRouter><LiveDemoSection examples={examples} /></MemoryRouter>);
  });
}

beforeEach(() => {
  window.matchMedia = vi.fn().mockReturnValue({ matches: true });
});

afterEach(() => {
  if (root) act(() => root?.unmount());
  host?.remove();
  root = null;
  host = null;
  vi.restoreAllMocks();
});

describe('LiveDemoSection launch', () => {
  it('offers public starter previews when this installation has no demo apps', async () => {
    const example = { itemType: 'softn_app', slug: 'meeting-room', name: 'Meeting Room', description: null, icon: null, screenshot: null, screenshots: [] };
    await renderSection([], [example, { ...example, slug: 'form-only', itemType: 'application_package' }, { ...example, slug: 'food-orders' }]);
    expect(Array.from(host!.querySelectorAll('a'), link => link.getAttribute('href'))).toEqual([
      '/packs', '/packs/meeting-room', '/packs/food-orders',
    ]);
  });

  it('links directly to the workspace or either side of a paired demo without opening a session in this tab', async () => {
    const start = vi.spyOn(api, 'startDemo');
    await renderSection([{ name: 'CRM', slug: 'crm', description: 'Track leads', logoUrl: null, softnAppSlug: 'crm-softn' }]);
    const links = Array.from(host!.querySelectorAll('a[target="_blank"]'));
    expect(links.map(link => link.getAttribute('href'))).toEqual(['/demo', '/demo?app=crm-softn', '/demo?app=crm']);
    expect(links.every(link => link.getAttribute('rel') === 'noopener')).toBe(true);
    expect(start).not.toHaveBeenCalled();
  });

  it('offers just the forms link for an app without a SoftN companion', async () => {
    await renderSection();
    expect(host!.querySelectorAll('article a')).toHaveLength(1);
    expect(host!.querySelector('article a')?.getAttribute('href')).toBe('/demo?app=crm');
  });
});
