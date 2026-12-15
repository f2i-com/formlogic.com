// @vitest-environment jsdom
// App Studio and its shared app navigation, including direct links and the standalone picker.
import React, { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { AppStudio } from './AppStudio';
import { useAuthStore } from '../../stores/authStore';
import { api } from '../../lib/api';
import { bumpSessionGeneration } from '../../lib/sessionGeneration';
import { toast } from '../../stores/toastStore';

type AuthUser = NonNullable<ReturnType<typeof useAuthStore.getState>['user']>;

const h = vi.hoisted(() => {
  const app = {
    id: 'a1',
    name: 'Plumbing Operations',
    slug: 'plumbing-ops',
    ownerId: 'u1',
    status: 'published',
    settings: { landingPage: 'dashboard' },
    theme: { primaryColor: '#6366f1' },
    navConfig: [],
    publishedVersion: 2,
    publishedAt: '2026-07-20 10:00:00',
    createdAt: '2026-07-01 00:00:00',
    updatedAt: '2026-07-20 10:00:00',
  };
  const form = {
    id: 'f1',
    title: 'Repair request',
    fields: [
      { id: 'customer', type: 'short_text', label: 'Customer', required: true, properties: {}, order: 0 },
      { id: 'problem', type: 'long_text', label: 'Problem', required: false, properties: {}, order: 1 },
    ],
    settings: {},
    theme: {},
    createdAt: '2026-07-01 00:00:00',
    updatedAt: '2026-07-22 10:00:00',
    status: 'published',
    responseCount: 12,
  };
  return { app, form };
});

vi.mock('../../hooks/usePublicConfig', () => ({ usePublicConfig: () => ({ plans: { siteAiEnabled: false } }) }));
vi.mock('../../lib/api', () => ({
  api: {
    getAppsSummary: vi.fn(async () => ({ data: { apps: {} } })),
    getNativeRecords: vi.fn(async () => ({ data: { installed: false, tables: [] } })),
    getNativeEntry: vi.fn(async () => ({ data: { home: false } })),
    getApp: vi.fn(async () => ({ data: { app: h.app } })),
    getAppForms: vi.fn(async () => ({
      data: { forms: [{ id: 'af1', appId: 'a1', formId: 'f1', displayName: 'Repair request', sortOrder: 0, isVisible: true, settings: {} }] },
    })),
    updateAppForm: vi.fn(async () => ({ data: {} })),
    getForm: vi.fn(async () => ({ data: { form: h.form } })),
    listFlows: vi.fn(async () => ({
      data: { flows: [{ id: 'fl1', ownerUserId: 'u1', appId: 'a1', name: 'Notify dispatch', slug: 'notify', description: null, engine: 'v1', flowJson: { nodes: [{ id: 'trigger', type: 'input' }, { id: 'out', type: 'output' }], edges: [] }, inputSchema: null, outputSchema: null, nodeCapabilities: [], version: 1, enabled: true, createdAt: '2026-07-01 00:00:00', updatedAt: '2026-07-19 10:00:00' }] },
    })),
    listFlowBindings: vi.fn(async () => ({ data: { bindings: [] } })),
    getAppRoles: vi.fn(async () => ({
      data: { roles: [
        { id: 'r1', appId: 'a1', name: 'Owner', isSystem: true, sortOrder: 0 },
        { id: 'r2', appId: 'a1', name: 'Member', isSystem: true, sortOrder: 2 },
      ] },
    })),
    listBlueprints: vi.fn(async () => ({ data: { blueprints: [] } })),
    listAppVersions: vi.fn(async () => ({
      data: { versions: [
        { id: 'v2', version: 2, label: null, publishedBy: 'u1', createdAt: '2026-07-20 10:00:00' },
        { id: 'v1', version: 1, label: 'First release', publishedBy: 'u1', createdAt: '2026-07-18 10:00:00' },
      ] },
    })),
    getAppDomains: vi.fn(async () => ({ data: { domains: [] } })),
    getAppUsers: vi.fn(async () => ({ data: { users: [{ id: 'au1', status: 'active' }], count: 1 } })),
    getAppInvitations: vi.fn(async () => ({ data: { invitations: [] } })),
    getAppsFormUsage: vi.fn(async () => ({ data: { apps: [] } })),
    getAppRolePermissions: vi.fn(async () => ({ data: { permissions: [] } })),
    getResponses: vi.fn(async () => ({ data: { responses: [], count: 0 } })),
    isAdminActing: () => false,
    isDemoMode: () => false,
  },
}));

// AI readiness (FL-23) resolves out-of-band — pin it "ready" so the AI
// affordances render deterministically.
vi.mock('../../client-runtime/flows/aiDefault', () => ({
  getAiReadiness: vi.fn(async () => ({ ready: true })),
}));

// Chrome pieces with their own data dependencies — not under test here.
vi.mock('../../components/auth/UserMenu', () => ({ UserMenu: () => null }));
vi.mock('../../components/auth/AuthModal', () => ({ AuthModal: () => null }));
vi.mock('../../components/vault/VaultChip', () => ({ VaultChip: () => null }));

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

let container: HTMLDivElement;
let root: Root;
const pathRef = { current: '' };

function PathProbe() {
  const location = useLocation();
  React.useEffect(() => {
    pathRef.current = `${location.pathname}${location.search}`;
  });
  return null;
}

beforeEach(() => {
  vi.clearAllMocks();
  bumpSessionGeneration();
  pathRef.current = '';
  vi.spyOn(window, 'scrollTo').mockImplementation(() => {});
  useAuthStore.setState({ user: { id: 'u1', email: 'o@example.com', name: 'Owner' } as unknown as AuthUser });
  container = document.createElement('div');
  document.body.appendChild(container);
  root = createRoot(container);
});

afterEach(async () => {
  await act(async () => root.unmount());
  container.remove();
  useAuthStore.setState({ user: null });
});

async function renderStudio(path: string) {
  await act(async () => {
    root.render(
      <MemoryRouter initialEntries={[path]}>
        <PathProbe />
        <Routes>
          <Route path="/apps/:appId/studio" element={<AppStudio />} />
          <Route path="/apps/:appId/studio/:step" element={<AppStudio />} />
          <Route path="/apps/:appId/settings" element={<div />} />
          <Route path="/apps/:appId/web/*" element={<div data-testid="softn-page" />} />
          <Route path="/app/:slug" element={<div data-testid="app-runtime" />} />
          <Route path="/apps" element={<div />} />
        </Routes>
      </MemoryRouter>
    );
  });
  // Let the parallel data fetches resolve.
  await act(async () => { await Promise.resolve(); });
}

describe('AppStudio', () => {
  it('opens the runtime for a member and keeps owner navigation out of the page', async () => {
    vi.mocked(api.getApp).mockResolvedValueOnce({ data: { app: { ...h.app, ownerId: 'another-user', canManage: false } } } as never);
    await renderStudio('/apps/a1/studio/data?new=form');
    expect(pathRef.current).toBe('/app/plumbing-ops');
    expect(container.querySelector('[data-testid="app-runtime"]')).not.toBeNull();
    expect(document.querySelector('[role="dialog"]')).toBeNull();
    expect(api.getNativeRecords).not.toHaveBeenCalled();
  });

  it('uses the manage capability even when the app response omits its owner ID', async () => {
    vi.mocked(api.getApp).mockResolvedValueOnce({ data: { app: { ...h.app, ownerId: undefined, canManage: true } } } as never);
    await renderStudio('/apps/a1/studio/plan');
    expect(container.querySelector('header h1')?.textContent).toBe(h.app.name);
    expect(container.querySelector('nav[aria-label="App sections"]')).not.toBeNull();
  });

  // The studio is for forms apps: a SoftN app is managed on its own page, which has what each part
  // of the studio did for it. Every address of the studio that names one lands on the matching part.
  it('sends an address that names a SoftN app to that app\'s own page, section for section', async () => {
    const settings = h.app.settings;
    const forms = vi.mocked(api.getAppForms).getMockImplementation();
    h.app.settings = { softnApp: true } as never;
    // A SoftN app as almost all are: it holds no forms.
    vi.mocked(api.getAppForms).mockImplementation(async () => ({ data: { forms: [] } }) as never);
    try {
      for (const [from, to] of [
        ['', '/apps/a1/web/settings'], ['/data', '/apps/a1/web/data'], ['/screens', '/apps/a1/web/edit'], ['/automations', '/apps/a1/web/automations'],
        ['/access', '/apps/a1/web/members'], ['/publish', '/apps/a1/web'], ['/plan', '/apps/a1/web'], ['/nonsense', '/apps/a1/web/settings'],
      ]) {
        await renderStudio(`/apps/a1/studio${from}`);
        expect(pathRef.current, `studio${from}`).toBe(to);
        expect(container.querySelector('[data-testid="softn-page"]')).not.toBeNull();
        // Nothing of the studio is drawn for it: no section row, no banner about it.
        expect(container.textContent).not.toContain('Data & forms');
        await act(async () => root.unmount());
        root = createRoot(container);
      }
    } finally {
      h.app.settings = settings;
      vi.mocked(api.getAppForms).mockImplementation(forms!);
    }
  });

  // Some SoftN apps made before the two kinds were told apart also hold forms. Their forms, the
  // relations between them and their screens have no other home, so such an app keeps its studio.
  it('keeps a mixed app’s forms and web project reachable in the same section picker', async () => {
    const settings = h.app.settings;
    h.app.settings = { softnApp: true } as never;
    try {
      vi.mocked(api.getAppsSummary).mockResolvedValueOnce({ data: { apps: { a1: { installed: true, backend: true } } } } as never);
      await renderStudio('/apps/a1/studio/data');
      expect(pathRef.current).toBe('/apps/a1/studio/data');
      expect(container.querySelector('[data-testid="softn-page"]')).toBeNull();
      expect(container.querySelector('nav[aria-label="App sections"] a[href="/apps/a1/web/edit"]')?.textContent).toBe('Edit');
      // Its forms are there to be worked on.
      expect(container.textContent).toContain('Repair request');
      await act(async () => { window.dispatchEvent(new KeyboardEvent('keydown', { key: 'k', ctrlKey: true, bubbles: true })); });
      const results = document.body.querySelector('[role="group"][aria-label="Sections"]')!;
      expect(results.textContent).toContain('Form records');
      expect(results.textContent).toContain('API');
      const edit = Array.from(results.querySelectorAll('button')).find(result => result.textContent === 'Edit')!;
      await act(async () => edit.click());
      expect(pathRef.current).toBe('/apps/a1/web/edit');
    } finally {
      h.app.settings = settings;
    }
  });

  it('offers the first FormLogic form on a web app and returns to its data section on cancel', async () => {
    vi.mocked(api.getApp).mockResolvedValueOnce({ data: { app: { ...h.app, settings: { softnApp: true } } } } as never);
    vi.mocked(api.getAppForms).mockResolvedValueOnce({ data: { forms: [] } } as never);
    await renderStudio('/apps/a1/studio/data?new=form');
    const dialog = document.body.querySelector<HTMLElement>('[role="dialog"]')!;
    expect(dialog.textContent).toContain('Add your first form');
    const close = dialog.querySelector<HTMLButtonElement>('button[aria-label="Close modal"]')!;
    await act(async () => close.click());
    expect(pathRef.current).toBe('/apps/a1/web/data');
  });

  it('does not send a SoftN app away on a read of its forms that failed: it may hold some', async () => {
    const settings = h.app.settings;
    h.app.settings = { softnApp: true } as never;
    vi.mocked(api.getAppForms).mockResolvedValueOnce({ error: 'Server error (500)', status: 500 } as never);
    try {
      await renderStudio('/apps/a1/studio/data');
      expect(pathRef.current).toBe('/apps/a1/studio/data');
      expect(container.querySelector('[data-testid="softn-page"]')).toBeNull();
    } finally {
      h.app.settings = settings;
    }
  });

  it.each(['/apps/a1/studio/plan', '/apps/a1/studio'])('waits for initial data and opens Overview without mounting Data: %s', async path => {
    let finishForms!: (value: Awaited<ReturnType<typeof api.getAppForms>>) => void;
    vi.mocked(api.getAppForms).mockReturnValueOnce(new Promise(resolve => { finishForms = resolve; }));
    await renderStudio(path);
    expect(container.querySelector('[aria-label="Loading App Studio"]')).toBeTruthy();
    expect(container.querySelector('h2')).toBeNull();
    expect(api.getAppsFormUsage).not.toHaveBeenCalled();
    await act(async () => { finishForms({ data: { forms: [] } }); });
    expect(pathRef.current).toBe('/apps/a1/studio/plan');
    expect(container.querySelector('h2')?.textContent).toBe('Overview');
    expect(api.getAppsFormUsage).not.toHaveBeenCalled();
    expect(api.getApp).toHaveBeenCalledTimes(1);
  });

  it.each([
    { visible: false, settings: {}, message: 'This form is excluded from the app.' },
    { visible: true, settings: { hidden: true }, message: 'This form stores records only.' },
  ])('explains unavailable screens before rendering custom content: $message', async ({ visible, settings, message }) => {
    vi.mocked(api.getAppForms).mockResolvedValueOnce({ data: { forms: [{ id: 'af1', appId: 'a1', formId: 'f1', displayName: 'Service bookings', sortOrder: 0, isVisible: visible, settings }] } } as never);
    vi.mocked(api.getForm).mockResolvedValueOnce({ data: { form: { ...h.form, customScreen: { enabled: true, html: '<h1>Custom content</h1>' } } } } as never);
    await renderStudio('/apps/a1/studio/screens');
    const screen = Array.from(container.querySelectorAll('button')).find(button => button.textContent?.startsWith('Service bookings'))!;
    await act(async () => { screen.click(); });
    const preview = container.querySelector('[aria-label="desktop app preview"]')!;
    expect(preview.textContent).toContain('Service bookings');
    expect(preview.textContent).toContain(message);
    expect(preview.textContent).not.toContain('Open screen editor');
    const source = container.querySelector('select[aria-label="Preview data"]') as HTMLSelectElement;
    await act(async () => { source.value = 'real'; source.dispatchEvent(new Event('change', { bubbles: true })); });
    expect(api.getResponses).not.toHaveBeenCalled();
  });

  it('identifies custom dashboards instead of drawing a generated home', async () => {
    vi.mocked(api.getApp).mockResolvedValueOnce({ data: { app: { ...h.app, customScreen: { kind: 'dashboard', dashboard: { widgets: [{ id: 'w1', type: 'metric' }] } }, theme: { ...h.app.theme, fontFamily: 'Georgia', logoUrl: '/app-logo.png' } } } } as never);
    await renderStudio('/apps/a1/studio/screens');
    const preview = container.querySelector('[aria-label="desktop app preview"]') as HTMLElement;
    expect(preview.style.fontFamily).toBe('Georgia');
    expect(preview.querySelector('img')?.getAttribute('src')).toBe('/app-logo.png');
    expect(preview.textContent).toContain('Widget dashboard');
    expect(preview.textContent).not.toContain('Quick actions');
    expect(preview.textContent).toContain('Open screen editor');
  });

  it('undoes a placement change using fresh settings', async () => {
    const getForms = vi.mocked(api.getAppForms);
    const original = getForms.getMockImplementation()!;
    const update = vi.mocked(api.updateAppForm);
    let attachment = { id: 'af1', appId: 'a1', formId: 'f1', displayName: 'Repair request', sortOrder: 0, isVisible: true, settings: { otherSetting: 'kept' } as Record<string, unknown> };
    getForms.mockImplementation(async () => ({ data: { forms: [attachment] } }) as never);
    update.mockImplementation(async (_app, _form, patch) => { attachment = { ...attachment, ...patch } as typeof attachment; return { data: {} } as never; });
    const undo = vi.spyOn(toast, 'undo').mockImplementation(() => 'test-undo');
    try {
      await renderStudio('/apps/a1/studio/screens');
      const screen = Array.from(container.querySelectorAll('button')).find(button => button.textContent?.startsWith('Repair requestGenerated'))!;
      await act(async () => { screen.click(); });
      const exclude = Array.from(container.querySelectorAll('button')).find(button => button.textContent?.startsWith('Not in this app'))!;
      await act(async () => { exclude.click(); });
      expect(attachment.isVisible).toBe(false);
      attachment.settings.otherSetting = 'changed elsewhere';
      const revert = undo.mock.calls[0][1];
      await act(async () => { revert(); await Promise.resolve(); });
      expect(attachment.isVisible).toBe(true);
      expect(attachment.settings.otherSetting).toBe('changed elsewhere');
      expect(update).toHaveBeenCalledTimes(2);
    } finally {
      getForms.mockImplementation(original);
      update.mockReset();
      undo.mockRestore();
    }
  });

  it('renders the Data step with the app identity and real form data', async () => {
    await renderStudio('/apps/a1/studio/data');
    expect(container.textContent).toContain('Plumbing Operations');
    expect(container.textContent).toContain('Data & forms');
    expect(container.textContent).toContain('Repair request');
    expect(container.textContent).toContain('2 fields');
    expect(container.textContent).toContain('12 records');
    // Live/version state, at the end of the section row.
    expect(container.textContent).toContain('Live v2');
  });

  it('shows unpublished changes derived from resource timestamps', async () => {
    // form updatedAt (07-22) and flow updatedAt (07-19 → NOT counted) vs publish (07-20)
    await renderStudio('/apps/a1/studio/data');
    expect(container.textContent).toContain('1 change to publish');
  });

  it('renders the Publish step with preflight and version history', async () => {
    await renderStudio('/apps/a1/studio/publish');
    expect(container.textContent).toContain('Review & publish');
    expect(container.textContent).not.toContain('1 form configured');
    const passedChecks = Array.from(container.querySelectorAll('button')).find(button => /Show \d+ passed checks/.test(button.textContent ?? ''))!;
    expect(passedChecks.getAttribute('aria-expanded')).toBe('false');
    await act(async () => { passedChecks.click(); });
    expect(passedChecks.getAttribute('aria-expanded')).toBe('true');
    expect(container.textContent).toContain('1 form configured');
    expect(container.textContent).toContain('Release log');
    expect(container.textContent).toContain('First release');
    expect(container.textContent).toContain('Publish version 3');
    expect(container.textContent).toContain('Changes in version 3');
    expect(container.textContent).toContain('Updated the Repair request form');
  });

  it('explains that saved changes in a published app are already live', async () => {
    await renderStudio('/apps/a1/studio/screens');

    expect(container.textContent).toContain('Saved edits are already live for members');
    expect(container.textContent).toContain('Open draft');
    expect(container.querySelector('button[aria-label="Tablet preview"]')).toBeTruthy();
    expect(container.querySelector('select[aria-label="Preview data"]')).toBeTruthy();

    const compare = Array.from(container.querySelectorAll('button')).find((button) => button.textContent?.trim() === 'Review saved changes')!;
    expect(compare).toBeTruthy();
    await act(async () => { compare.click(); });
    expect(document.body.textContent).toContain('Changes since last publish');
    expect(document.body.textContent).toContain('Members see saved changes immediately in a published app.');
    expect(document.body.textContent).not.toContain('No saved Studio change replaces it until Publish.');
    expect(document.body.textContent).toContain('Live v2');
    expect(document.body.textContent).toContain('Repair request');
  });

  it('opens the command palette with Ctrl/Cmd+K and exposes app resources', async () => {
    await renderStudio('/apps/a1/studio/data');

    await act(async () => {
      window.dispatchEvent(new KeyboardEvent('keydown', { key: 'k', ctrlKey: true, bubbles: true }));
    });

    expect(document.body.textContent).toContain('Search App Studio');
    expect(document.body.textContent).toContain('Open app');
    expect(document.body.textContent).toContain('Repair request');
    expect(document.body.textContent).toContain('Notify dispatch');
    const search = document.body.querySelector('input[aria-label="Search App Studio commands"]')!;
    expect(search).toBeTruthy();
    // Combobox wiring: arrowing the list has to announce the active option, since
    // focus never leaves the search field.
    expect(search.getAttribute('role')).toBe('combobox');
    expect(search.getAttribute('aria-activedescendant')).toBeTruthy();
  });

  it('keeps an app published outside the versioned flow publishable', async () => {
    vi.mocked(api.getApp).mockResolvedValueOnce({
      data: {
        app: {
          ...h.app,
          publishedVersion: undefined,
          publishedAt: null,
        },
      },
    } as never);
    vi.mocked(api.listAppVersions).mockResolvedValueOnce({ data: { versions: [] } } as never);

    await renderStudio('/apps/a1/studio/publish');

    expect(container.textContent).not.toContain('Not published yet');
    expect(container.textContent).toContain('Current release');
    expect(container.textContent).toContain('No recorded releases yet');
    // Live but with no publishedAt (published from a raw status flip, or before
    // versioning existed): publishing has to stay possible, otherwise the only way
    // to release an edit is to take the live app offline first.
    expect(container.textContent).toContain('Publish version 1');
    const publish = Array.from(container.querySelectorAll('button')).find((b) => b.textContent?.trim() === 'Publish changes')!;
    expect(publish).toBeTruthy();
    expect(publish.disabled).toBe(false);
  });

  it('opens an existing forms app at Overview', async () => {
    await renderStudio('/apps/a1/studio');
    expect(pathRef.current).toBe('/apps/a1/studio/plan');
    expect(container.querySelector('h2')?.textContent).toBe('Overview');
    expect(container.querySelector('nav[aria-label="Previous and next Studio sections"]')).toBeNull();
    const contents = container.querySelector('section[aria-labelledby="studio-app-contents"]')!;
    expect(contents.querySelector('a[href="/apps/a1/records"]')?.textContent).toContain('12 records');
    expect(api.getResponses).not.toHaveBeenCalled();
  });

  it('links a suggested fix to the attached form that needs fields', async () => {
    vi.mocked(api.getAppForms).mockResolvedValueOnce({ data: { forms: [
      { formId: 'f1', displayName: 'Repair request', settings: {}, form: h.form },
      { formId: 'f2', displayName: 'Invoice', settings: {}, form: { ...h.form, id: 'f2', title: 'Invoice', fields: [] } },
    ] } } as never);
    await renderStudio('/apps/a1/studio/plan');
    const suggestion = container.querySelector<HTMLAnchorElement>('a[href="/apps/a1/studio/data?form=f2"]')!;
    expect(suggestion.textContent).toContain('Finish Invoice');
    await act(async () => suggestion.click());
    expect(container.querySelector('button[aria-current="true"]')?.textContent).toContain('Invoice');
  });

  it('keeps the section picker operable with arrow keys, Home, End and Escape', async () => {
    await renderStudio('/apps/a1/studio/data');
    const nav = container.querySelector<HTMLElement>('nav[aria-label="App sections"]')!;
    const picker = container.querySelector<HTMLButtonElement>('button[aria-controls="' + nav.id + '"]')!;
    const press = (key: string) => act(async () => {
      document.activeElement!.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }));
    });
    picker.focus();
    await press('ArrowDown');
    expect(document.activeElement).toBe(nav.querySelector('[aria-current="page"]'));
    await press('End');
    expect(document.activeElement).toBe([...nav.querySelectorAll('a')].at(-1));
    await press('Home');
    expect(document.activeElement).toBe(nav.querySelector('a'));
    await press('Escape');
    expect(nav.hidden).toBe(true);
    expect(document.activeElement).toBe(picker);
    expect(pathRef.current).toBe('/apps/a1/studio/data');
  });

  it('uses the shared section picker to switch between forms, app records and publishing', async () => {
    await renderStudio('/apps/a1/studio/data');
    const nav = container.querySelector<HTMLElement>('nav[aria-label="App sections"]')!;
    expect(nav.hidden).toBe(true);
    const picker = container.querySelector<HTMLButtonElement>('button[aria-controls="' + nav.id + '"]')!;
    await act(async () => picker.click());
    expect(nav.hidden).toBe(false);
    expect(nav.querySelector<HTMLAnchorElement>('a[aria-current="page"]')?.textContent).toBe('Forms');
    expect(nav.querySelector('a[href="/apps/a1/records"]')?.textContent).toBe('Records');
    expect(nav.querySelector('a[href="/apps/a1/settings"]')?.textContent).toBe('Settings');
    await act(async () => nav.querySelector<HTMLAnchorElement>('a[href="/apps/a1/studio/publish"]')!.click());
    expect(pathRef.current).toBe('/apps/a1/studio/publish');
    expect(nav.hidden).toBe(true);
    expect(nav.querySelector('a[aria-current="page"]')?.textContent).toBe('Publish');
    expect(container.querySelector('h2')?.textContent).toBe('Review & publish');
  });

  // The frame every app page has: the page Header with the app's name and Back, the sections
  // in one row with the app's state at its end, and no banner above the section.
  it('stands in the page frame: a header with Back, no section banner', async () => {
    await renderStudio('/apps/a1/studio/data');
    expect(container.querySelector('header h1')?.textContent).toBe('Plumbing Operations');
    expect(container.textContent).not.toMatch(/Section \d of \d/);
    // The section's name is painted once, in the nav; its heading is for the outline only.
    expect(container.querySelector('h2')?.className).toContain('sr-only');
    await act(async () => { container.querySelector<HTMLButtonElement>('header button[aria-label="Back to apps"]')!.click(); });
    expect(pathRef.current).toBe('/apps');
  });

  it('opens the app menu from the header, which a narrow screen shows in place of the actions', async () => {
    await renderStudio('/apps/a1/studio/data');
    const menu = container.querySelector<HTMLButtonElement>('header button[aria-label="Plumbing Operations — app actions"]')!;
    expect(menu.getAttribute('aria-haspopup')).toBe('dialog');
    await act(async () => { menu.click(); });
    const sheet = document.body.querySelector('[role="dialog"][aria-label="App actions"]')!;
    expect(sheet).toBeTruthy();
    // Every action the header holds on a wide screen, by the same name.
    for (const name of ['Open app', 'Review & publish', 'Search App Studio']) {
      expect(sheet.querySelector(`button[aria-label="${name}"]`), name).toBeTruthy();
    }
  });

  it('reports a failed app load as a retryable error, not a deleted app', async () => {
    vi.mocked(api.getApp).mockResolvedValueOnce({ error: 'Server error (500)' } as never);

    await renderStudio('/apps/a1/studio/data');

    expect(container.textContent).toContain("Couldn't load this app");
    expect(container.textContent).toContain('Server error (500)');
    expect(container.textContent).not.toContain('It may have been deleted');
    expect(Array.from(container.querySelectorAll('button')).some((b) => b.textContent?.includes('Try again'))).toBe(true);
  });

  it('reports a real 404 as a missing app', async () => {
    vi.mocked(api.getApp).mockResolvedValueOnce({ error: 'App not found', status: 404 } as never);

    await renderStudio('/apps/a1/studio/data');

    expect(container.textContent).toContain('App not found');
    expect(container.textContent).toContain('It may have been deleted');
    expect(Array.from(container.querySelectorAll('button')).some((b) => b.textContent?.includes('Try again'))).toBe(false);
  });

  it('an invalid step falls back to Data', async () => {
    await renderStudio('/apps/a1/studio/bogus');
    expect(container.textContent).toContain('Data & forms');
  });

  it('renders the Access step on its people, with the app roles one tab along', async () => {
    await renderStudio('/apps/a1/studio/access');
    expect(container.textContent).toContain('Users & roles');
    // Inviting someone is what an owner comes here for, so the section opens on its people.
    expect(container.querySelector('#access-tab-people')!.getAttribute('aria-selected')).toBe('true');
    expect([...container.querySelectorAll('[role="tablist"][aria-label="Access sections"] [role="tab"]')].map((tab) => tab.getAttribute('aria-label')))
      .toEqual(['People & invites', 'Roles', 'Sign-up']);
    await act(async () => { container.querySelector<HTMLButtonElement>('#access-tab-roles')!.click(); });
    expect(container.textContent).toContain('App roles');
    expect(container.textContent).toContain('Owner');
  });

  it('opens app settings from the same section picker as a web app', async () => {
    await renderStudio('/apps/a1/studio/data');
    const settings = container.querySelector<HTMLAnchorElement>('nav[aria-label="App sections"] a[href="/apps/a1/settings"]')!;
    expect(settings).toBeTruthy();
    await act(async () => { settings.click(); });
    expect(pathRef.current).toBe('/apps/a1/settings');
  });
});
