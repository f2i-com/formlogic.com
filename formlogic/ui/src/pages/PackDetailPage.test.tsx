// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { createMemoryRouter, MemoryRouter, Route, RouterProvider, Routes } from 'react-router-dom';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { api } from '../lib/api';
import { useAuthStore } from '../stores/authStore';
import { useAppStore } from '../stores/appStore';
import { useFormStore } from '../stores/formStore';
import { useInstalledNodeStore } from '../stores/installedNodeStore';
import { useToastStore } from '../stores/toastStore';
import PackDetailPage from './PackDetailPage';

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;

let root: Root | null = null;
let host: HTMLElement | null = null;
const realRefresh = useInstalledNodeStore.getState().refresh;

afterEach(() => {
  if (root) act(() => root?.unmount());
  host?.remove();
  root = null;
  host = null;
  useInstalledNodeStore.setState({ refresh: realRefresh });
  useAuthStore.setState({ user: null });
  useToastStore.getState().clearToasts();
  vi.restoreAllMocks();
});

type PackDetail = NonNullable<Awaited<ReturnType<typeof api.getPackDetail>>['data']>['pack'];
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

describe('SoftN installation continuity', () => {
  const button = (prefix: string) => Array.from(host!.querySelectorAll('button')).find(b => b.textContent?.trim().startsWith(prefix));
  const turn = async () => { await act(settle); await act(settle); await act(settle); };
  type Reply = Awaited<ReturnType<typeof api.getSoftnInstallOptions>>;
  const instance = (id: string) => ({ id, name: 'Plant ' + id, version: '1', kind: 'softn' as const });
  function reply(slug: string, ...ids: string[]): Reply {
    return { data: {
      revision: slug, hasInstallation: ids.length > 0, instances: ids.map(instance),
      targets: [{ id: 'primary', name: 'Primary', reason: null }, { id: 'other', name: 'Shift', reason: 'Different app' }],
    } } as Reply;
  }

  async function mount(options: (s: string) => Promise<Reply>) {
    vi.spyOn(api, 'getPackDetail').mockImplementation(async slug => ({data:{pack:{
      id: slug, slug, name: slug, itemType: 'softn_app', category: 'Mining', status: 'published',
      folderSource:true, bundledSoftnPack:true, sourceVisibility: slug === 'private' ? 'private' : 'open',
      installation: slug === 'missing' ? null : { runtime: slug === 'script' ? 'javascript' : 'php',
        modes: slug === 'script' ? ['softn_only'] : ['bundle','softn_only','link_forms'], revision:slug },
      formCount:2, appCount:2, priceCents:0, versions:[], tags:[], screenshots:[], latestVersion:'1',
      publisherId:'author', billingModel:'free', downloadCount:0, avgRating:0, ratingCount:0,
    }}} as never));
    vi.spyOn(api, 'getMarketplaceLicenses').mockResolvedValue({data:{licenses:[]}} as never);
    vi.spyOn(api, 'getSoftnInstallOptions').mockImplementation(options);
    vi.spyOn(api, 'getPackRatings').mockResolvedValue({ data: { ratings: [], userRating: null } } as never);
    vi.spyOn(api, 'getDemoApps').mockResolvedValue({ data: { apps: [] } } as never);
    window.matchMedia = vi.fn().mockReturnValue({ matches:false, addListener:vi.fn(), removeListener:vi.fn(), addEventListener:vi.fn(), removeEventListener:vi.fn() });
    useAuthStore.setState({user:{id:'owner',email:'owner@example.test'} as never});
    host = document.createElement('div');
    document.body.appendChild(host);
    const router = createMemoryRouter([
      {path:'/packs/:slug',element:<PackDetailPage />},
      {path:'/apps/:id/web',element:<div>Opened</div>},
    ], {initialEntries:['/packs/plant']});
    await act(async () => {
      root = createRoot(host!);
      root.render(<RouterProvider router={router} />);
    });
    await turn();
    return router;
  }

  it('discards an old reply, restores current instances on Back and opens only the chosen one', async () => {
    let release!: (value: Reply) => void;
    const first = new Promise<Reply>(resolve => { release = resolve; });
    let n = 0;
    const router = await mount(slug => ++n === 1 ? first : Promise.resolve(slug === 'plant' ? reply(slug,'001','002') : reply(slug)));
    await act(async () => { await router.navigate('/packs/script'); });
    await turn();
    await act(async () => release(reply('plant','stale')));
    expect(host!.textContent).not.toContain('stale');
    expect(host!.textContent).toContain('JAVASCRIPT');
    expect(button('Link Forms Only')).toBeUndefined();
    expect(button('Install SoftN App Only')?.disabled).toBe(false);
    await act(async () => { await router.navigate(-1); });
    await turn();
    const choice = host!.querySelector<HTMLSelectElement>('#install-app select')!;
    expect([...choice.options].map(o => o.value)).toEqual(['001','002']);
    await act(async () => { choice.value = '002'; choice.dispatchEvent(new Event('change', {bubbles:true})); });
    await act(async () => button('Open SoftN App')!.click());
    expect(router.state.location.pathname).toBe('/apps/002/web');
  });

  it('installs, revisits the right app after Back and replaces an archived instance with an explicit new copy', async () => {
    vi.spyOn(useAppStore.getState(), 'fetchApps').mockResolvedValue(undefined);
    vi.spyOn(useFormStore.getState(), 'refreshForms').mockResolvedValue(undefined);
    const ids: string[] = [];
    const install = vi.spyOn(api, 'installMarketplaceItem').mockImplementation(async () => {
      const id = 'instance-' + (ids.length + 1);
      ids.push(id);
      return { data: { success: true, softnApp: { id }, apps: [{ id }] } } as never;
    });
    let archived = false;
    const router = await mount(async slug => {
      const result = reply(slug, ...(slug === 'plant' ? ids.filter(id => !archived || id !== 'instance-1') : []));
      if (archived && slug === 'plant') result.data!.hasInstallation = true;
      return result;
    });
    const click = async (name: string) => {
      await act(async () => button(name)!.click());
      await turn();
    };
    const switched = async () => {
      await act(async () => { await router.navigate('/packs/script'); });
      await turn();
      expect(button('Open SoftN App')).toBeUndefined();
      await act(async () => { await router.navigate(-1); });
      await turn();
    };
    await click('Install Free Pack');
    expect(install).toHaveBeenCalledWith('plant', expect.objectContaining({ mode: 'bundle', revision: 'plant', copyId: undefined }));
    await switched();
    expect(host!.textContent).toContain('Plant instance-1');
    archived = true;
    await switched();
    expect(host!.textContent).not.toContain('Plant instance-1');
    await click('Install Free Pack');
    await click('Another copy');
    await click('Install Free Pack');
    const requests = install.mock.calls.slice(1).map(([, options]) => options?.copyId);
    expect(requests).toEqual([expect.stringMatching(/^[a-f0-9]{32}$/), expect.stringMatching(/^[a-f0-9]{32}$/)]);
    expect(new Set(requests).size).toBe(2);
    await switched();
    expect(host!.textContent).toContain('Plant instance-2');
    expect(host!.textContent).toContain('Plant instance-3');
  });

  it('uses owner-only compatibility reasons and discards selected targets on an account change', async () => {
    await mount(slug => Promise.resolve(reply(slug)));
    expect(host!.querySelector('a[href*="format=softn"]')).toBeTruthy();
    expect(host!.textContent).not.toContain('project ZIP');
    await act(async () => button('Link Forms Only')!.click());
    const target = host!.querySelector<HTMLSelectElement>('select')!;
    expect(target.querySelector<HTMLOptionElement>('option[value=other]')!.disabled).toBe(true);
    expect(host!.textContent).toContain('Different app');
    expect(button('Link Forms to SoftN App')!.disabled).toBe(true);
    await act(async () => { target.value = 'primary'; target.dispatchEvent(new Event('change', {bubbles:true})); });
    expect(button('Link Forms to SoftN App')!.disabled).toBe(false);
    await act(async () => useAuthStore.setState({user:{id:'second',email:'second@example.test'} as never}));
    await turn();
    expect(button('Link Forms to SoftN App')).toBeUndefined();
    await act(async () => button('Link Forms Only')!.click());
    expect(host!.querySelector<HTMLSelectElement>('select')!.value).toBe('');
    expect(button('Link Forms to SoftN App')!.disabled).toBe(true);
  });

  it('blocks unverified modes and source promises for missing or private metadata', async () => {
    const router = await mount(slug => Promise.resolve(reply(slug)));
    for (const slug of ['private','missing']) {
      await act(async () => { await router.navigate('/packs/' + slug); });
      await turn();
      expect(host!.textContent).toContain('Installation unavailable');
      expect(host!.querySelector('a[href*="format=softn"]')).toBeNull();
      expect(button('Install Free Pack')).toBeUndefined();
    }
  });
});

describe('PackDetailPage v2 extension install', () => {
  const buttonNamed = (name: string) => Array.from(host!.querySelectorAll('button')).find((b) => b.textContent?.trim() === name);

  async function openReview() {
    vi.spyOn(api, 'getPackDetail').mockResolvedValue({
      data: {
        pack: {
          id: 'cat-1', slug: 'ext', name: 'Ext', description: null, icon: null, screenshot: null, screenshots: [],
          tags: [], category: null, visibility: 'public', status: 'published', downloadCount: 0, avgRating: 0,
          ratingCount: 0, featured: false, publisherId: 'p', publisherName: null, latestVersion: '1.0.0',
          formCount: 0, appCount: 0, nodeCount: 3, formatVersion: 2,
          createdAt: '2026-01-10 00:00:00', updatedAt: '2026-01-10 00:00:00',
          versions: [{ id: 'v1', version: '1.0.0', changelog: null, form_count: 0, app_count: 0, node_count: 3, created_at: '2026-01-10 00:00:00' }],
        } as PackDetail,
      },
    } as Awaited<ReturnType<typeof api.getPackDetail>>);
    vi.spyOn(api, 'getPackRatings').mockResolvedValue({ data: { ratings: [], userRating: null } } as never);
    vi.spyOn(api, 'getInstalledPacks').mockResolvedValue({ data: { installations: [] } } as never);
    vi.spyOn(api, 'getDemoApps').mockResolvedValue({ data: { apps: [] } } as never);
    vi.spyOn(api, 'downloadPack').mockResolvedValue({ data: { pack: { formatVersion: 2, package: { id: 'acme.ext' } }, catalogId: 'cat-1', versionId: 'v1' } } as never);
    vi.spyOn(api, 'proposePackageInstallPlan').mockResolvedValue({
      data: {
        planId: 'plan-1', planDigest: 'digest-1', expiresInSeconds: 600, trust: 'community', action: 'install',
        capabilities: { forms: 0, apps: 0, hasScreens: false, hasCustomLogic: false, logicScripts: 0, connectors: [], permissions: [] },
        resolution: { ok: true, resolved: [], missingOptional: [], problems: [] },
      },
    } as never);
    const refresh = vi.fn(async () => undefined);
    useInstalledNodeStore.setState({ refresh });
    useAuthStore.setState({ user: { id: 'u1', email: 'u1@example.com' } as never });
    window.matchMedia = vi.fn().mockReturnValue({ matches: false, addListener: vi.fn(), removeListener: vi.fn(), addEventListener: vi.fn(), removeEventListener: vi.fn() });
    host = document.createElement('div');
    document.body.appendChild(host);
    await act(async () => {
      root = createRoot(host!);
      root.render(
        <MemoryRouter initialEntries={['/packs/ext']}>
          <Routes><Route path="/packs/:slug" element={<PackDetailPage />} /></Routes>
        </MemoryRouter>,
      );
    });
    await act(settle);
    await act(settle);
    await act(async () => buttonNamed('Install pack')!.click());
    return { refresh };
  }

  it('refreshes the flow nodes and words the toast for an extension', async () => {
    const { refresh } = await openReview();
    vi.spyOn(api, 'confirmPackageInstallPlan').mockResolvedValue({ data: { forms: [], apps: [] } } as never);

    await act(async () => buttonNamed('Install')!.click());
    await act(settle);

    expect(refresh).toHaveBeenCalledTimes(1);
    expect(useToastStore.getState().toasts).toEqual([expect.objectContaining({ title: 'Extension installed' })]);
  });

  it('shows the extension node count in the listing and version history', async () => {
    await openReview();
    expect(host!.querySelector('dl')?.textContent).toContain('3 flow nodes');
    const versions = Array.from(host!.querySelectorAll('button')).find(b => b.textContent?.includes('Version history'));
    await act(async () => versions!.click());
    expect(host!.textContent).toContain('3 flow nodes · latest');
    expect(host!.textContent).not.toContain('0 forms, 0 apps');
  });

  it('closes the review when a confirm fails, since the plan cannot be used again', async () => {
    await openReview();
    vi.spyOn(api, 'confirmPackageInstallPlan').mockResolvedValue({ error: 'dependency missing' } as never);

    await act(async () => buttonNamed('Install')!.click());
    await act(settle);

    expect(useToastStore.getState().toasts).toEqual([expect.objectContaining({ message: 'dependency missing' })]);
    expect(host!.textContent).not.toContain('Review what this package can do');
  });

  it('focuses the review, uses the existing plan on a second visit and returns focus on cancel', async () => {
    const cancel = vi.spyOn(api, 'cancelPackageInstallPlan').mockResolvedValue({ data: { success: true } } as never);
    const confirm = vi.spyOn(api, 'confirmPackageInstallPlan');
    await openReview();
    const review = host!.querySelector('#pack-install-review');
    expect(review).toBeTruthy();
    expect(document.activeElement).toBe(review);
    await act(async () => {
      buttonNamed('Review installation')!.focus();
      buttonNamed('Review installation')!.click();
    });
    expect(document.activeElement).toBe(review);
    expect(api.proposePackageInstallPlan).toHaveBeenCalledTimes(1);
    await act(async () => buttonNamed('Cancel')!.click());
    expect(cancel).toHaveBeenCalledWith('plan-1');
    expect(confirm).not.toHaveBeenCalled();
    expect(host!.querySelector('#pack-install-review')).toBeNull();
    expect(document.activeElement).toBe(buttonNamed('Install pack'));
  });
});

describe('PackDetailPage version history', () => {
  it('dates a version by the UTC instant the server stored, from its offset-less datetime', async () => {
    // The catalog sends pack_versions.created_at as MySQL stores it. Pinned to a zone where
    // 20:00 UTC is already the next day, so reading it as local time shows the wrong date.
    const zone = process.env.TZ;
    process.env.TZ = 'Australia/Sydney';
    try {
      vi.spyOn(api, 'getPackDetail').mockResolvedValue({
        data: {
          pack: {
            id: 'cat-1', slug: 'crm', name: 'CRM', description: null, icon: null, screenshot: null, screenshots: [],
            tags: [], category: null, visibility: 'public', status: 'published', downloadCount: 0, avgRating: 0,
            ratingCount: 0, featured: false, publisherId: 'p', publisherName: null, latestVersion: '1.0.0',
            formCount: 1, appCount: 0, createdAt: '2026-01-10 00:00:00', updatedAt: '2026-01-10 00:00:00',
            versions: [{ id: 'v1', version: '1.0.0', changelog: null, form_count: 1, app_count: 0, created_at: '2026-07-01 20:00:00' }],
          } as PackDetail,
        },
      } as Awaited<ReturnType<typeof api.getPackDetail>>);
      vi.spyOn(api, 'getPackRatings').mockResolvedValue({ data: { ratings: [], userRating: null } } as unknown as Awaited<ReturnType<typeof api.getPackRatings>>);
      vi.spyOn(api, 'getInstalledPacks').mockResolvedValue({ data: { installations: [] } } as unknown as Awaited<ReturnType<typeof api.getInstalledPacks>>);
      vi.spyOn(api, 'getDemoApps').mockResolvedValue({ data: { apps: [] } } as unknown as Awaited<ReturnType<typeof api.getDemoApps>>);
      window.matchMedia = vi.fn().mockReturnValue({ matches: false, addListener: vi.fn(), removeListener: vi.fn(), addEventListener: vi.fn(), removeEventListener: vi.fn() });

      host = document.createElement('div');
      document.body.appendChild(host);
      await act(async () => {
        root = createRoot(host!);
        root.render(
          <MemoryRouter initialEntries={['/packs/crm']}>
            <Routes><Route path="/packs/:slug" element={<PackDetailPage />} /></Routes>
          </MemoryRouter>,
        );
      });
      await act(settle);
      await act(settle);
      const toggle = Array.from(host.querySelectorAll('button')).find((b) => b.textContent?.includes('Version history'));
      expect(toggle).toBeTruthy();
      await act(async () => { toggle!.click(); });

      const date = new Date(Date.UTC(2026, 6, 1, 20)).toLocaleDateString();
      const line = Array.from(host.querySelectorAll('span')).find((s) => s.textContent?.includes('1 form, 0 apps'));
      expect(line?.textContent?.split(' ·')[0]).toBe(date);
    } finally {
      if (zone === undefined) delete process.env.TZ; else process.env.TZ = zone;
    }
  });
});
