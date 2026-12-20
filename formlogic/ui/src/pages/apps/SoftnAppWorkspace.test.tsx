// @vitest-environment jsdom
/**
 * The SoftN app's page: its sections are addresses (the overview at the page itself, then data,
 * api, members, edit, automations, history, domains and settings); an app with nothing installed starts from its setup choices; one
 * arriving from "Create app" or the chat opens straight into the editor it asked for, once;
 * editor changes are installed at once while the app is not published and kept as a draft to
 * publish once it is; Publish makes a draft app live.
 */
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { NativeProject } from '../../lib/nativeHosting';
import type { NativeProjectDraft } from '../../components/studio/useNativeProjectDraft';

const mocks = vi.hoisted(() => ({
  aiReady: true,
  getNativeProject: vi.fn(),
  saveNativeProject: vi.fn(),
  installNativeStarter: vi.fn(),
  publishApp: vi.fn(),
  getAppDomains: vi.fn(),
  createAppDomain: vi.fn(),
  getAppAi: vi.fn(),
  getNativeDataSummary: vi.fn(),
  getAppUsers: vi.fn(),
  listFlows: vi.fn(),
  getAppForms: vi.fn(),
  getAppForm: vi.fn(),
  getApps: vi.fn(),
  getAppsFormUsage: vi.fn(),
  composeApps: vi.fn(),
  getAppResponses: vi.fn(),
  updateAppResponse: vi.fn(),
  createAppResponse: vi.fn(),
  getAppResponseById: vi.fn(),
  runNativeContainerRequest: vi.fn(),
  getAppSignInCodes: vi.fn(),
  withMediaBytes: vi.fn(),
  keepUnchanged: vi.fn(),
  dataManager: null as null | { table?: string; view?: string; query?: string; onNavigate(table: string | undefined, view: string, query?: string, options?: { replace?: boolean }): void },
  editor: null as null | { kind: string; brief?: unknown; applyLabel?: string; onApply(bytes: Uint8Array): Promise<void>; onClose(): void },
  source: null as null | { draft: NativeProjectDraft; initialTab: string; onClose(): void; surface: string; saveLabel: string },
  history: null as null | { app: { name: string }; version: number; open?: number; file?: string; backend: boolean; readOnly: boolean; waiting: string | null; onRestored(result: { version: number; restored: number; databaseAhead: string[] }): void },
  appApi: null as null | { app: { name: string }; access?: string; manifest?: string; version: number; dirty: boolean; readOnly: boolean },
  designer: null as null | { mode: string; access?: string; waiting?: string | null; onCreate(design: unknown): Promise<boolean>; onMode(mode: string): void; onClose(): void },
}));
vi.mock('../../components/design/DatabaseDesigner', () => ({
  DatabaseDesigner: (props: NonNullable<typeof mocks.designer>) => { mocks.designer = props; return <p data-testid="designer">designer {props.mode}, {props.access}</p>; },
}));
vi.mock('../../hooks/usePublicConfig', () => ({ usePublicConfig: () => ({ plans: { siteAiEnabled: false } }) }));
vi.mock('../../lib/api', () => ({ api: {
  getApps: mocks.getApps, composeApps: mocks.composeApps, getAppForm: mocks.getAppForm, getAppsFormUsage: mocks.getAppsFormUsage,
  getAppResponses: mocks.getAppResponses, updateAppResponse: mocks.updateAppResponse,
  createAppResponse: mocks.createAppResponse, getAppResponseById: mocks.getAppResponseById,
  runNativeContainerRequest: mocks.runNativeContainerRequest,
  getNativeProject: mocks.getNativeProject, saveNativeProject: mocks.saveNativeProject, installNativeStarter: mocks.installNativeStarter, publishApp: mocks.publishApp,
  getAppDomains: mocks.getAppDomains, createAppDomain: mocks.createAppDomain,
  getAppAi: mocks.getAppAi,
  getNativeDataSummary: mocks.getNativeDataSummary, getAppUsers: mocks.getAppUsers, listFlows: mocks.listFlows, getAppForms: mocks.getAppForms,
  getAppSignInCodes: mocks.getAppSignInCodes,
  listNativeAppUploads: async () => ({
    data: {
      uploads: [],
      total: 0,
      stats: { totalFiles: 0, approvedFiles: 0, quarantinedFiles: 0, totalBytes: 0, quotaBytes: 250 * 1024 * 1024 },
      policy: { access: 'owner', maxFileSizeMb: 10, maxTotalStorageMb: 250, allowedCategories: ['images', 'documents'], requireQuarantineReview: false },
    },
  }),
  getNativeAppSeo: async () => ({
    data: {
      indexable: true,
      indexabilityReason: 'Public and indexable.',
      published: true,
      access: 'application',
      settings: { allowIndexing: true, defaultDescription: '', extraRoutes: [] },
      pages: [{ path: '/', title: 'Recipes', description: '', canonicalUrl: 'https://forms.example/app/recipes', source: 'index.html' }],
      sitemapUrl: 'https://forms.example/app/recipes/sitemap.xml',
      robotsUrl: 'https://forms.example/robots.txt',
      customDomain: null,
    },
  }),
  getPassKinds: async () => ({ data: { passes: [] } }),
  isAdminActing: () => false, isDemoMode: () => false,
} }));
vi.mock('../../hooks/useAiReady', () => ({ useAiReady: () => ({ ready: mocks.aiReady, reason: null, recheck: async () => mocks.aiReady }) }));
vi.mock('../../lib/nativeHosting', async importOriginal => ({
  ...await importOriginal<typeof import('../../lib/nativeHosting')>(),
  exportNativeProject: () => new Uint8Array([1]),
  importNativeProject: async () => ({ version: 0, files: { 'manifest.json': '{"id":"a"}', 'ui/main.ui': '<Text>Changed</Text>' }, assets: {}, access: 'application' }),
  declaresFormlogicAi: (project: { files: Record<string, string> }) => 'formlogicAi' in JSON.parse(project.files['manifest.json'] ?? '{}'),
  declaresFormlogicPayments: () => false,
  phoneCodeProvider: (project: { files: Record<string, string> }) => JSON.parse(project.files['manifest.json'] ?? '{}').config?.app?.verificationProvider ?? null,
}));
// The page holds the app's media by name: their bytes are read for a download or an editor, and a save names what the server has.
vi.mock('../../lib/nativeMedia', () => ({ withMediaBytes: mocks.withMediaBytes, keepUnchanged: mocks.keepUnchanged, pictureUrl: () => '' }));
// The settings of an app with a backend, which read the server themselves.
vi.mock('../../components/apps/PhoneSignInPanel', () => ({ PhoneSignInPanel: () => <p>phone sign-in</p> }));
vi.mock('../../components/apps/AppAiPanel', () => ({ AppAiPanel: () => <p>ai settings</p> }));
vi.mock('../../components/studio/AppEditorDialog', () => ({
  AppEditorDialog: (props: NonNullable<typeof mocks.editor>) => { mocks.editor = props; return <p>editor:{props.kind}</p>; },
}));
vi.mock('../../components/data', () => ({
  DataManager: (props: NonNullable<typeof mocks.dataManager>) => { mocks.dataManager = props; return <p data-testid="data-manager">data:{props.table ?? ''}:{props.view}</p>; },
}));
vi.mock('../../components/apps/SoftnMembers', () => ({
  SoftnMembers: ({ app, project }: { app: { name: string }; project: { access?: string } }) => <p data-testid="softn-members">members of {app.name}, {project.access}</p>,
}));
vi.mock('../../components/studio/AppEngineSelect', () => ({ AppEngineSelect: () => null }));
vi.mock('../../components/studio/NativeAppPanel', () => ({
  NativeEditorView: (props: NonNullable<typeof mocks.source>) => {
    mocks.source = props;
    return <p data-testid="source-editor">source editor: {props.surface}, {props.saveLabel}</p>;
  },
}));
vi.mock('../../components/apps/SoftnAutomations', () => ({
  SoftnAutomations: ({ app }: { app: { name: string } }) => <p data-testid="softn-automations">automations of {app.name}</p>,
}));
vi.mock('../../components/apps/SoftnHistory', () => ({
  SoftnHistory: (props: NonNullable<typeof mocks.history>) => { mocks.history = props; return <p data-testid="softn-history">history of {props.app.name}, version {props.version}, open {String(props.open)}, file {String(props.file)}</p>; },
}));
vi.mock('../../components/apps/SoftnApi', () => ({
  SoftnApi: (props: NonNullable<typeof mocks.appApi>) => { mocks.appApi = props; return <p data-testid="softn-api">api of {props.app.name}, version {props.version}</p>; },
}));
vi.mock('../../components/studio/NativeAppView', () => ({ NativeAppView: ({ slug }: { slug: string }) => <p>running {slug}</p> }));

const { SoftnAppWorkspace } = await import('./SoftnAppWorkspace');
const { useAppStore } = await import('../../stores/appStore');
const { useUIStore } = await import('../../stores/uiStore');
const { useAuthStore } = await import('../../stores/authStore');
const { toast } = await import('../../stores/toastStore');

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;
let root: Root;
let container: HTMLDivElement;

const installed = (version: number): NativeProject => ({ version, home: true, access: 'members', files: { 'manifest.json': '{"id":"a"}', 'ui/main.ui': '<Text>Hi</Text>' }, assets: {} });
const app = (status: 'draft' | 'published') => ({ id: 'app-1', name: 'Recipes', slug: 'recipes', status, ownerId: 'u1', canManage: true, settings: { softnApp: true }, theme: {}, navConfig: [] });

beforeEach(() => {
  mocks.aiReady = true;
  for (const mock of [mocks.getNativeProject, mocks.saveNativeProject, mocks.installNativeStarter, mocks.publishApp]) mock.mockReset();
  mocks.withMediaBytes.mockReset().mockImplementation(async (_id: string, project: NativeProject) => project);
  mocks.keepUnchanged.mockReset().mockImplementation(async (project: NativeProject) => project);
  mocks.editor = null;
  mocks.saveNativeProject.mockImplementation(async (_id: string, project: NativeProject, expected: number) => ({ data: { project: { ...project, version: expected + 1 } } }));
  mocks.publishApp.mockResolvedValue({ data: { app: app('published'), version: 1 } });
  mocks.getAppDomains.mockReset().mockResolvedValue({ data: { domains: [] } });
  mocks.createAppDomain.mockReset();
  mocks.getNativeDataSummary.mockReset().mockResolvedValue({ data: { installed: true, tables: [] } });
  mocks.getAppUsers.mockReset().mockResolvedValue({ data: { users: [], count: 0 } });
  mocks.listFlows.mockReset().mockResolvedValue({ data: { flows: [] } });
  mocks.getAppForms.mockReset().mockResolvedValue({ data: { forms: [] } });
  mocks.getAppSignInCodes.mockReset().mockResolvedValue({ data: { plugin: null, provider: null, fields: [], values: {}, kept: {}, keptWithoutPlugin: false } });
  mocks.dataManager = null;
  mocks.history = null;
  mocks.appApi = null;
  useAuthStore.setState({ user: { id: 'u1', email: 'owner@example.test' } as never });
  useUIStore.getState().setSoftnOpen(null);
  container = document.createElement('div');
  document.body.append(container);
});
afterEach(async () => { await act(async () => root.unmount()); container.remove(); });

/** The page at one of its addresses: the overview unless a section is named. */
async function render(status: 'draft' | 'published', project: NativeProject | null, at = '', listed: { formCount?: number; canManage?: boolean; name?: string } = {}) {
  useAppStore.setState({ apps: [{ ...app(status), ...listed }] as never, fetchApps: vi.fn(async () => {}) });
  mocks.getNativeProject.mockResolvedValue({ data: { available: true, ready: true, preflight: { ok: true, checks: [] }, project } });
  root = createRoot(container);
  await act(async () => root.render(<MemoryRouter initialEntries={[`/apps/app-1/web${at}`]}><Routes><Route path="/apps/:appId/web/*" element={<SoftnAppWorkspace />} /><Route path="/app/recipes" element={<p>Recipes runtime</p>} /></Routes></MemoryRouter>));
  await act(async () => {});
}
const button = (text: RegExp) => [...document.body.querySelectorAll('button')].find(b => text.test(b.textContent ?? '')) as HTMLButtonElement | undefined;
/** The section the page says it is showing. */
const section = () => container.querySelector('nav[aria-label="App sections"] a[aria-current="page"]')?.textContent;
const withBackend = (version: number): NativeProject => ({ ...installed(version), files: { 'manifest.json': '{"id":"a","server":{"entry":"server/main.logic"}}', 'ui/main.ui': '<Text>Hi</Text>' } });

describe('SoftnAppWorkspace', () => {
  describe('optional Aokie front desk', () => {
    const source = { id: 'desk', slug: 'reception', name: 'Reception', canManage: true, settings: { aokieWorkspace: true } };
    const forms = ['calls', 'appointments', 'hardware-events', 'receptionist-settings', 'customers'].map(key => ({
      formId: 'id-' + key, settings: { packFormId: key }, displayName: 'Renamed',
    }));
    beforeEach(() => {
      mocks.getApps.mockReset().mockResolvedValue({ data: { apps: [source] } });
      for (const mock of [mocks.getAppResponses, mocks.createAppResponse, mocks.updateAppResponse,
        mocks.getAppResponseById, mocks.runNativeContainerRequest]) mock.mockReset();
      mocks.composeApps.mockReset().mockResolvedValue({ data: { sharedFormIds: ['id-calls', 'id-appointments'] } });
      mocks.getAppForms.mockImplementation(async id => ({ data: { forms: id === source.id ? forms : [] } }));
    });

    it('offers a brief, requires review and shares only Calls and Appointments without phone grants', async () => {
      await render('draft', withBackend(1), '', { formCount: 0, name: 'Dog walking' });
      expect(mocks.getApps).not.toHaveBeenCalled();
      await act(async () => button(/^Set up Aokie$/)!.click());
      const dialog = document.querySelector('[role="dialog"]')!;
      expect(dialog.querySelector('textarea')?.value).toContain('number of dogs');
      expect(dialog.querySelector('a[href="/app/reception/form/id-receptionist-settings"]')).toBeTruthy();
      expect(dialog.querySelector('a[href="/app/reception/form/id-hardware-events"]')).toBeTruthy();
      const share = button(/^Share calls and appointments$/)!;
      expect(share.disabled).toBe(true);
      expect(mocks.composeApps).not.toHaveBeenCalled();
      await act(async () => dialog.querySelector<HTMLInputElement>('input[type=checkbox]')!.click());
      await act(async () => share.click());
      expect(mocks.composeApps).toHaveBeenCalledWith('app-1', {
        sourceAppId: 'desk', formIds: ['id-calls', 'id-appointments'], moveAutomation: false, approvedConnectorGrants: [],
      });
      expect(dialog.querySelector('a[href="/app/reception/aokie"]')).toBeTruthy();
      expect(button(/^Share calls and appointments$/)).toBeUndefined();
      expect(useAppStore.getState().fetchApps).toHaveBeenCalledWith(true);
    });

    const walking = { ...installed(1), files: { 'manifest.json': '{"id":"dog-walking"}' } };
    const linked = async () => {
      mocks.getAppForms.mockResolvedValue({ data: { forms } });
      await render('published', walking, '', { formCount: 2 });
    };
    const settings = (answers?: Record<string, string>) => ({
      data: { scope: 'all', responses: answers ? [{ id: 's1', answers }] : [] },
    });

    it('saves the first brief only on explicit approval after reviewing settings', async () => {
      mocks.getAppResponses.mockResolvedValue(settings());
      mocks.createAppResponse.mockImplementation(async (_slug, _form, body) => {
        mocks.getAppResponses.mockResolvedValue(settings(body.answers));
        return { data: { response: { id: 's1' } } };
      });
      await linked();
      await act(async () => button(/^Manage Aokie$/)!.click());
      await act(async () => button(/^Review Aokie settings$/)!.click());
      expect(mocks.createAppResponse).not.toHaveBeenCalled();
      await act(async () => button(/^Save to Aokie$/)!.click());
      expect(mocks.createAppResponse).toHaveBeenCalledWith('reception', 'id-receptionist-settings', {
        answers: { greeting: expect.any(String), instructions: expect.stringContaining('request_appointment'), call_route: 'oaiy', reply_mode: 'agent', active: 'yes', sms_enabled: 'no' },
        idempotencyKey: 'receptionist-initial-id-receptionist-settings',
      });
      expect(document.body.textContent).toContain('Saved in Aokie');
      expect(mocks.updateAppResponse).not.toHaveBeenCalled();
    });

    it('preserves the existing greeting, route, screening and business details on a reviewed update', async () => {
      mocks.getAppResponses.mockResolvedValue(settings({ greeting: 'Welcome!', instructions: 'Old brief', model: 'existing' }));
      mocks.updateAppResponse.mockImplementation(async (_slug, _form, _id, body) => {
        mocks.getAppResponses.mockResolvedValue(settings(body.answers));
        return { data: { response: { id: 's1' } } };
      });
      await linked();
      await act(async () => button(/^Manage Aokie$/)!.click());
      await act(async () => button(/^Review Aokie settings$/)!.click());
      expect(document.body.textContent).toContain('Old brief');
      expect(button(/^Replace greeting and brief$/)!.disabled).toBe(true);
      await act(async () => button(/^Use requests only$/)!.click());
      await act(async () => button(/^Replace greeting and brief$/)!.click());
      expect(mocks.updateAppResponse).toHaveBeenCalledWith('reception', 'id-receptionist-settings', 's1', {
        answers: { greeting: 'Welcome!', instructions: expect.stringContaining('handling needs') },
      });
    });

    it('does not overwrite a brief that changed during setup', async () => {
      mocks.getAppResponses.mockResolvedValueOnce(settings({ instructions: 'Old' })).mockResolvedValue(settings({ instructions: 'New' }));
      await linked();
      await act(async () => button(/^Manage Aokie$/)!.click());
      await act(async () => button(/^Review Aokie settings$/)!.click());
      await act(async () => button(/^Replace greeting and brief$/)!.click());
      expect(document.body.textContent).toContain('settings changed');
      expect(mocks.updateAppResponse).not.toHaveBeenCalled();
    });

    it.each(['booked', 'overlap', 'stale', 'partial'])('reviews a dog walk request and handles %s', async outcome => {
      const row = { id: 'req1', answers: { status: 'requested', service: 'Dog walking', caller_name: 'Jo', phone: '0400000000', date: '2027-02-20', time: '10:00' } };
      mocks.getAppResponses.mockResolvedValueOnce({ data: { responses: [row] } }).mockResolvedValue({ data: { responses: [] } });
      mocks.getAppResponseById.mockResolvedValue({ data: { response: outcome === 'stale' ? null : row } });
      mocks.runNativeContainerRequest.mockResolvedValue({ data: { result: outcome === 'overlap'
        ? { status: 409, bodyBase64: btoa('{"error":"Overlap with another walk"}') }
        : { status: 201, bodyBase64: btoa('{"ok":true,"id":42}') } } });
      mocks.updateAppResponse.mockResolvedValue(outcome === 'partial' ? { error: 'Unable to save.' } : { data: { response: row } });
      await linked();
      await act(async () => button(/^Review walk requests$/)!.click());
      expect(mocks.getAppResponses).toHaveBeenCalledWith('recipes', 'id-appointments', expect.objectContaining({ answersEq: { status: 'requested' } }));
      await act(async () => button(/^Review$/)!.click());
      expect(mocks.runNativeContainerRequest).not.toHaveBeenCalled();
      const form = document.querySelector<HTMLFormElement>('#book-walk')!;
      for (const [name, value] of Object.entries({ dog_name: 'Pip', suburb: 'Enmore', minutes: '45' })) {
        (form.elements.namedItem(name) as HTMLInputElement).value = value;
      }
      await act(async () => button(/^Confirm walk$/)!.click());
      if (outcome === 'stale') {
        expect(mocks.runNativeContainerRequest).not.toHaveBeenCalled();
        expect(document.body.textContent).toContain('still current');
        return;
      }
      const [slug, input] = mocks.runNativeContainerRequest.mock.calls[0];
      expect(slug).toBe('recipes');
      expect(input.path).toBe('/api/walks');
      expect(JSON.parse(atob(input.bodyBase64))).toMatchObject({ dog_name: 'Pip', source_id: 'req1', minutes: 45, suburb: 'Enmore', client_name: 'Jo' });
      if (outcome === 'overlap') {
        expect(mocks.updateAppResponse).not.toHaveBeenCalled();
        expect(document.body.textContent).toContain('Overlap with another walk');
        return;
      }
      expect(mocks.updateAppResponse).toHaveBeenCalledWith('recipes', 'id-appointments', 'req1', { answers: { status: 'confirmed', date: '2027-02-20', time: '10:00' } });
      expect(document.body.textContent).toContain(outcome === 'partial' ? 'The walk is on the schedule' : 'Walk booked');
    });

    describe('food pickup', () => {
      const food = { ...installed(1), files: { 'manifest.json': '{"id":"food-orders"}' } };
      const result = (status: number, data: unknown) => ({ data: { result: { status, bodyBase64: btoa(JSON.stringify(data)) } } });
      const dish = { id: 1, name: 'Pizza', price_cents: 1950, active: 1, is_demo: 0 };
      const menu = result(200, { items: [dish, { ...dish, id: 2, name: 'Sample', is_demo: 1 }, { ...dish, id: 3, name: 'Gone', active: 0 }] });
      const row = { id: 'order1', answers: { order_app_id: 'app-1', call_id: 'call_1', status: 'new', source: 'call',
        caller_name: 'Jo', phone: '0400000000', pickup_date: '2027-02-20', pickup_time: '18:30',
        order_items: '[{"name":"Pizza","quantity":3,"price_cents":1}]', notes: 'Check these details.' } };
      beforeEach(() => {
        mocks.getAppForms.mockResolvedValue({ data: { forms: [...forms, { formId: 'id-orders', settings: { packFormId: 'orders' } }] } });
        mocks.getAppForm.mockReset().mockResolvedValue({ data: { form: { fields: [{ id: 'order_app_id' }, { id: 'order_items' }] } } });
        mocks.getAppResponses.mockResolvedValue(settings());
        mocks.runNativeContainerRequest.mockResolvedValue(menu);
      });
      const open = async () => {
        await render('published', food, '', { formCount: 3 });
        await act(async () => button(/^Manage Aokie$/)!.click());
        await act(async () => button(/^Review Aokie settings$/)!.click());
      };

      it('adds only Orders to a previously shared desk, without any connector permissions', async () => {
        mocks.getAppForms.mockResolvedValueOnce({ data: { forms: forms.slice(0, 2) } })
          .mockResolvedValueOnce({ data: { forms: forms.slice(0, 2) } });
        const formIds = ['id-calls', 'id-appointments', 'id-orders'];
        mocks.composeApps.mockResolvedValue({ data: { sharedFormIds: formIds } });
        await render('published', food, '', { formCount: 2 });
        await act(async () => button(/^Set up Aokie$/)!.click());
        const share = button(/^Share calls, appointments and orders$/)!;
        expect(share.disabled).toBe(true);
        await act(async () => document.querySelector<HTMLInputElement>('[role="dialog"] input[type=checkbox]')!.click());
        await act(async () => share.click());
        expect(mocks.composeApps).toHaveBeenCalledWith('app-1', { sourceAppId: 'desk', formIds, moveAutomation: false, approvedConnectorGrants: [] });
        expect(container.querySelector('a[href="/app/recipes/form/id-orders"]')).toBeTruthy();
      });

      it('checks the existing order destination before sharing any records', async () => {
        mocks.getAppResponses.mockResolvedValue(settings({ order_app_id: 'different-shop' }));
        mocks.getAppForms.mockResolvedValueOnce({ data: { forms: [] } });
        await render('published', food, '', { formCount: 0 });
        await act(async () => button(/^Set up Aokie$/)!.click());
        await act(async () => document.querySelector<HTMLInputElement>('[role="dialog"] input[type=checkbox]')!.click());
        await act(async () => button(/^Share calls, appointments and orders$/)!.click());
        expect(document.body.textContent).toContain('another app');
        expect(mocks.composeApps).not.toHaveBeenCalled();
      });

      it('reviews a live menu without samples, preserves business details and sets the target explicitly', async () => {
        mocks.getAppResponses.mockResolvedValue(settings({ business_info: 'Open 5–8', greeting: 'Hello' }));
        mocks.updateAppResponse.mockImplementation(async (_slug, _form, _id, body) => {
          mocks.getAppResponses.mockResolvedValue(settings(body.answers));
          return { data: { response: { id: 's1' } } };
        });
        await open();
        expect(mocks.runNativeContainerRequest).not.toHaveBeenCalled();
        await act(async () => button(/^Use current menu$/)!.click());
        expect(mocks.updateAppResponse).not.toHaveBeenCalled();
        await act(async () => button(/^Save reviewed settings$/)!.click());
        const answers = mocks.updateAppResponse.mock.calls[0][3].answers;
        expect(answers).toMatchObject({ greeting: 'Hello', order_app_id: 'app-1', instructions: expect.stringContaining('pickup') });
        expect(answers.business_info).toMatch(/Open 5–8[\s\S]*Pizza \$19.50/);
        expect(answers.business_info).not.toMatch(/Gone|Sample/);
        expect(document.body.textContent).toContain('Saved in Aokie');
        await act(async () => document.querySelector<HTMLInputElement>('[role="dialog"] input[type=checkbox]')!.click());
        await act(async () => button(/^Save reviewed settings$/)!.click());
        expect(mocks.updateAppResponse.mock.calls[1][3].answers.order_app_id).toBe('');
      });

      it.each(['another business', 'old starter', 'menu changed'])('protects the settings for %s', async situation => {
        mocks.getAppResponses.mockResolvedValue(settings({ order_app_id: situation === 'another business' ? 'other' : '' }));
        if (situation === 'old starter') mocks.getAppForm.mockResolvedValue({ data: { form: { fields: [] } } });
        await open();
        if (situation === 'menu changed') {
          await act(async () => button(/^Use current menu$/)!.click());
          mocks.runNativeContainerRequest.mockResolvedValue(result(200, { items: [{ ...dish, price_cents: 2200 }] }));
          await act(async () => button(/^Save reviewed settings$/)!.click());
        }
        expect(document.querySelector('[role=alert]')?.textContent).toMatch(/another app|1.3|menu changed/);
        expect(mocks.updateAppResponse).not.toHaveBeenCalled();
      });

      const openOrder = async (withLookup = false) => {
        mocks.getAppResponses.mockResolvedValueOnce({ data: { responses: [row] } });
        mocks.getAppResponseById.mockResolvedValue({ data: { response: row } });
        await render('published', withLookup
          ? { ...food, files: { 'manifest.json': '{"id":"food-orders","version":"1.1.0"}' } }
          : food, '', { formCount: 3 });
        await act(async () => button(/^Review food orders$/)!.click());
        await act(async () => button(/^Review order$/)!.click());
      };

      it('clears approval, preserves customer edits and requests a new menu match after a rename', async () => {
        await openOrder();
        const approval = document.querySelector<HTMLInputElement>('#food-ticket [type=checkbox]')!;
        const name = document.querySelector<HTMLInputElement>('#food-ticket [name=client_name]')!;
        name.value = 'Jo Green';
        await act(async () => approval.click());
        expect(button(/^Send to kitchen$/)!.disabled).toBe(false);
        mocks.runNativeContainerRequest.mockResolvedValue(result(200, { items: [{ ...dish, price_cents: 2050 }] }));
        await act(async () => button(/^Refresh menu$/)!.click());
        expect(approval.checked).toBe(false);
        expect(document.body.textContent).toContain('Total $61.50');
        mocks.runNativeContainerRequest.mockResolvedValue(result(200, { items: [{ ...dish, name: 'Different pizza' }] }));
        await act(async () => button(/^Refresh menu$/)!.click());
        expect(document.querySelector<HTMLSelectElement>('#dish-0')!.value).toBe('');
        expect(approval.disabled).toBe(true);
        await act(async () => button(/^Back$/)!.click());
        await act(async () => button(/^Keep editing$/)!.click());
        expect(name.value).toBe('Jo Green');
        await act(async () => button(/^Back$/)!.click());
        mocks.getAppResponses.mockResolvedValueOnce({ data: { responses: [row] } });
        await act(async () => button(/^Discard$/)!.click());
        expect(button(/^Review order$/)).toBeTruthy();
      });

      it.each([true, false])('only reads the transcript for the exact source and call (linked %s)', async linked => {
        await openOrder();
        mocks.getAppsFormUsage.mockReset().mockResolvedValue({ data: { apps: [{
          appId: source.id, canManage: true, forms: [{ formId: linked ? 'id-orders' : 'other' }],
        }] } });
        mocks.getAppForms.mockResolvedValue({ data: { forms: ['orders', 'transcript-turns'].map(key => ({
          formId: 'id-' + key, settings: { packFormId: key },
        })) } });
        mocks.getAppResponses.mockClear().mockResolvedValue({ data: { scope: 'all', responses: [
          { answers: { call_id: 'call_1', speaker: 'caller', text: 'Actually three', turn_index: 2, source: 'audio_model' } },
          { answers: { call_id: 'call_1', speaker: 'caller', text: 'Two pizzas', turn_index: 0 } },
          { answers: { call_id: 'unrelated', speaker: 'caller', text: 'Different caller', turn_index: 1 } },
        ] } });
        expect(mocks.getAppsFormUsage).not.toHaveBeenCalled();
        await act(async () => button(/^Read transcript$/)!.click());
        expect(document.body.textContent).not.toContain('Different caller');
        if (!linked) {
          expect(mocks.getAppResponses).not.toHaveBeenCalled();
          expect(document.body.textContent).toContain('Check which receptionist');
          return;
        }
        expect(mocks.getAppResponses).toHaveBeenCalledWith('reception', 'id-transcript-turns', { answersEq: { call_id: 'call_1' }, limit: 200 });
        expect(document.body.textContent).toMatch(/Two pizzas.*Corrected.*Actually three/);
        await act(async () => button(/^Hide transcript$/)!.click());
        expect(document.body.textContent).not.toContain('Actually three');
      });

      const ticket = { id: 23, source_id: 'call_1', status: 'accepted', version: 1, total_cents: 5850, notes: 'No olives',
        client_name: 'Jo', phone: '0400000000', pickup_date: '2027-02-20', pickup_time: '18:30',
        lines: [{ item_name: 'Pizza', quantity: 3, price_cents: 1950 }] };

      it.each(['ok', 'cancelled', 'changed', 'stale request', 'wrong call', 'invalid total', 'offline'])('recovers an existing kitchen ticket without placing a second order (%s)', async outcome => {
        const prior = outcome === 'wrong call' ? { ...ticket, source_id: 'other' } :
          outcome === 'invalid total' ? { ...ticket, total_cents: 1 } : outcome === 'cancelled' ? { ...ticket, status: 'cancelled' } : ticket;
        mocks.runNativeContainerRequest.mockResolvedValueOnce(result(200, { items: [] }))
          .mockResolvedValueOnce(outcome === 'offline' ? { error: 'Unavailable' } : result(200, { ticket: prior }))
          .mockResolvedValue(result(200, { ticket: outcome === 'changed' ? { ...ticket, version: 2, status: 'cancelled' } : ticket }));
        mocks.updateAppResponse.mockResolvedValue({ data: { response: row } });
        await openOrder(true);
        expect(mocks.runNativeContainerRequest.mock.calls[1][1].path).toBe('/api/orders/source/call_1');
        expect(button(/^Send to kitchen$/)).toBeUndefined();
        if (outcome === 'stale request') mocks.getAppResponseById.mockResolvedValue({ data: { response: null } });
        if (['ok', 'changed', 'stale request'].includes(outcome)) {
          await act(async () => button(/^Update Aokie only$/)!.click());
        } else expect(button(/^Update Aokie only$/)).toBeUndefined();
        expect(mocks.runNativeContainerRequest.mock.calls.every(([, req]) => req.method === 'GET')).toBe(true);
        if (outcome === 'ok') {
          expect(mocks.updateAppResponse).toHaveBeenCalledExactlyOnceWith('recipes', 'id-orders', 'order1', {
            answers: { status: 'confirmed', total: 58.5, pickup_date: '2027-02-20', pickup_time: '18:30' },
          });
        } else {
          expect(mocks.updateAppResponse).not.toHaveBeenCalled();
          expect(document.querySelector('[role=alert]')).toBeTruthy();
        }
      });

      it.each(['accepted', 'changed', 'repriced', 'partial'])('reviews a call before creating a ticket (%s)', async situation => {
        const other = { id: 's2', answers: { ...row.answers, caller_name: 'Another business', order_app_id: 'elsewhere' } };
        mocks.getAppResponses.mockResolvedValue({ data: { responses: [other, row] } });
        mocks.getAppResponseById.mockResolvedValue({ data: { response: situation === 'changed' ? other : row } });
        mocks.updateAppResponse.mockResolvedValue(situation === 'partial' ? { error: 'Save failed.' } : { data: { response: row } });
        mocks.runNativeContainerRequest.mockResolvedValueOnce(menu).mockResolvedValue(situation === 'repriced'
          ? result(409, { error: 'Price changed.' }) : result(201, { id: 1, ok: true, total_cents: 5850 }));
        await render('published', food, '', { formCount: 3 });
        await act(async () => button(/^Review food orders$/)!.click());
        expect(document.body.textContent).not.toContain('Another business');
        await act(async () => button(/^Review order$/)!.click());
        expect(document.body.textContent).toContain('Total $58.50');
        const send = button(/^Send to kitchen$/)!;
        expect(send.disabled).toBe(true);
        await act(async () => document.querySelector<HTMLInputElement>('#food-ticket [type=checkbox]')!.click());
        await act(async () => send.click());
        if (situation === 'changed') {
          expect(mocks.runNativeContainerRequest).toHaveBeenCalledTimes(1);
          expect(document.body.textContent).toContain('may have changed');
          return;
        }
        const [slug, input] = mocks.runNativeContainerRequest.mock.calls[1];
        expect(slug).toBe('recipes');
        expect(input.path).toBe('/api/orders');
        expect(JSON.parse(atob(input.bodyBase64))).toMatchObject({ source_id: 'call_1', notes: '',
          lines: [{ item_id: 1, item_name: 'Pizza', quantity: 3, price_cents: 1950 }] });
        if (situation === 'repriced') {
          expect(mocks.updateAppResponse).not.toHaveBeenCalled();
          expect(document.body.textContent).toContain('Price changed.');
          return;
        }
        expect(mocks.updateAppResponse).toHaveBeenCalledWith('recipes', 'id-orders', 'order1', { answers: {
          status: 'confirmed', total: 58.5, pickup_date: '2027-02-20', pickup_time: '18:30',
        } });
        expect(document.body.textContent).toContain(situation === 'partial' ? 'reconcile' : 'Kitchen ticket #1 confirmed');
        if (situation === 'partial') {
          expect(document.body.textContent).toContain('Ticket #1 saved');
          expect(button(/^Review order$/)).toBeUndefined();
        }
      });
    });

    it('keeps the setup private to the owner', async () => {
      useAuthStore.setState({ user: { id: 'manager', email: 'manager@example.test' } as never });
      await render('published', withBackend(1));
      expect(container.querySelector('section[aria-label="Aokie receptionist"]')).toBeNull();
    });

    it('offers the starter when there is no eligible source and discovers a new install on refresh', async () => {
      mocks.getApps.mockResolvedValueOnce({ data: { apps: [{ ...source, canManage: false }, { ...source, status: 'archived' }, app('draft')] } });
      await render('published', withBackend(1), '', { formCount: 0 });
      await act(async () => button(/^Set up Aokie$/)!.click());
      expect(document.querySelector('a[href="/packs/aokie-receptionist"]')).toBeTruthy();
      expect(document.querySelector('[role="dialog"] select')).toBeNull();
      await act(async () => button(/^Refresh list$/)!.click());
      expect(document.querySelector('[role="dialog"] select')).toBeTruthy();
      expect(mocks.composeApps).not.toHaveBeenCalled();
    });

    it('recognises an existing connection after reload and avoids duplicates', async () => {
      mocks.getAppForms.mockResolvedValue({ data: { forms } });
      await render('published', installed(1), '', { formCount: 2 });
      expect(container.querySelector('a[href="/app/recipes/aokie"]')).toBeTruthy();
      await act(async () => button(/^Manage Aokie$/)!.click());
      expect(document.querySelector('[role="dialog"] a[href="/apps/app-1/studio/data"]')).toBeTruthy();
      expect(button(/^Share calls and appointments$/)).toBeUndefined();
    });

    it('blocks combining different sources under the same keys', async () => {
      mocks.getAppForms.mockResolvedValueOnce({ data: { forms: [{ ...forms[0], formId: 'unrelated' }] } });
      await render('draft', installed(1), '', { formCount: 1 });
      await act(async () => button(/^Set up Aokie$/)!.click());
      expect(document.querySelector('[role="dialog"] [role="alert"]')?.textContent).toContain('another source');
      expect(button(/^Share calls and appointments$/)).toBeUndefined();
    });

    it('requires a fresh review when switching apps and reports a refused connection', async () => {
      mocks.getApps.mockResolvedValue({ data: { apps: [source, { ...source, id: 'two', slug: 'second' }] } });
      mocks.getAppForms.mockImplementation(async id => ({ data: { forms: id === 'app-1' ? [] : forms } }));
      mocks.composeApps.mockResolvedValue({ error: 'Both apps must belong to you.', status: 403 });
      await render('draft', installed(1), '', { formCount: 0 });
      await act(async () => button(/^Set up Aokie$/)!.click());
      const select = document.querySelector<HTMLSelectElement>('[role="dialog"] select')!;
      const choose = (id: string) => act(async () => {
        select.value = id;
        select.dispatchEvent(new Event('change', { bubbles: true }));
      });
      const review = () => act(async () => document.querySelector<HTMLInputElement>('[role="dialog"] input[type=checkbox]')!.click());
      await choose('desk');
      await review();
      await choose('two');
      expect(button(/^Share calls and appointments$/)?.disabled).toBe(true);
      await review();
      await act(async () => button(/^Share calls and appointments$/)!.click());
      expect(document.querySelector('[role="dialog"] [role="alert"]')?.textContent).toContain('belong to you');
      expect(document.querySelector('a[href="/app/recipes/aokie"]')).toBeNull();
    });
  });

  describe('what the App Studio did for a SoftN app', () => {
    it('has automations as a section of the page, for the owner of an app with a backend', async () => {
      await render('published', withBackend(1), '/automations');
      expect(section()).toBe('Automations');
      expect(container.querySelector('[data-testid="softn-automations"]')!.textContent).toBe('automations of Recipes');
    });

    it('says on the overview what runs by itself, with the way into the section', async () => {
      mocks.listFlows.mockResolvedValue({ data: { flows: [{ id: 'f1', enabled: true }, { id: 'f2', enabled: false }, { id: 'f3', enabled: true }] } });
      await render('published', withBackend(1));
      const card = container.querySelector('section[aria-label="Automations"]')!;
      expect(card.textContent).toContain('3 automations · 2 running');
      expect(card.querySelector('a')!.getAttribute('href')).toBe('/apps/app-1/web/automations');
      expect(mocks.listFlows).toHaveBeenCalledWith('app-1');
      await act(async () => root.unmount());
      // None yet: it says so, and what one would be for.
      mocks.listFlows.mockResolvedValue({ data: { flows: [] } });
      await render('published', withBackend(1));
      expect(container.querySelector('section[aria-label="Automations"]')!.textContent).toContain('Nothing runs by itself yet');
      await act(async () => root.unmount());
      // A read that fails is not "nothing yet".
      mocks.listFlows.mockResolvedValue({ error: 'Server error', status: 500 });
      await render('published', withBackend(1));
      expect(container.querySelector('section[aria-label="Automations"]')!.textContent).not.toContain('Nothing runs by itself yet');
      await act(async () => root.unmount());
      // An app with no backend has no such section, so no card and no request for it.
      mocks.listFlows.mockClear();
      await render('published', installed(1));
      expect(container.querySelector('section[aria-label="Automations"]')).toBeNull();
      expect(mocks.listFlows).not.toHaveBeenCalled();
    });

    it('leaves the section out for an app with no backend, and says why at its address', async () => {
      await render('published', installed(1), '/automations');
      expect([...container.querySelectorAll('nav[aria-label="App sections"] a')].map(a => a.textContent)).not.toContain('Automations');
      expect(container.querySelector('[data-testid="softn-automations"]')).toBeNull();
      expect(container.textContent).toContain('This app has no database on the server yet.');
      expect(container.querySelector('a[href="/apps/app-1/web/data"]:not(nav a)')!.textContent).toBe('Add a backend');
    });

    it('shows attached forms in navigation when opening the app from an older list response', async () => {
      mocks.getAppForms.mockResolvedValue({ data: { forms: [{ id: 'af1', formId: 'f1' }, { id: 'af2', formId: 'f2' }] } });
      await render('published', withBackend(1), '/edit');
      expect(mocks.getAppForms).toHaveBeenCalledWith('app-1');
      expect(container.querySelector('nav a[href="/apps/app-1/studio/data"]')?.textContent).toBe('Forms');
      await act(async () => root.unmount());
      mocks.getAppForms.mockResolvedValue({ error: 'Server error', status: 500 });
      await render('published', withBackend(1), '/settings');
      expect(container.querySelector('nav a[href="/apps/app-1/studio/data"]')).toBeNull();
    });

    it('uses the list attachment count and offers creation before the first form', async () => {
      await render('published', withBackend(1), '/settings', { formCount: 0 });
      expect(button(/^Add a form$/)).toBeDefined();
      expect(mocks.getAppForms).not.toHaveBeenCalled();
      await act(async () => root.unmount());
      await render('published', installed(1), '', { formCount: 1 });
      expect(container.querySelector('nav a[href="/apps/app-1/studio/data"]')?.textContent).toBe('Forms');
      expect(container.querySelector('section[aria-label="Data"] a[href="/apps/app-1/studio/data"]')?.textContent).toBe('Manage forms');
      expect(container.textContent).toContain('1 attached form');
      await act(async () => root.unmount());
      await render('published', installed(1), '', { formCount: 0 });
      expect(container.querySelector('section[aria-label="Data"] a[href="/apps/app-1/studio/data?new=form"]')?.textContent).toBe('Add a form');
      expect(mocks.getAppForms).not.toHaveBeenCalled();
    });

    it('opens a member bookmark in the running app before fetching management data', async () => {
      await render('published', installed(1), '/edit', { canManage: false });
      expect(container.textContent).toContain('Recipes runtime');
      expect(mocks.getNativeProject).not.toHaveBeenCalled();
      expect(mocks.getAppForms).not.toHaveBeenCalled();
    });

    it('opens the database designer over the Data section of an app with no backend, and installs the backend it makes', async () => {
      await render('draft', installed(1), '/data?design=diagram');
      expect(container.querySelector('[data-testid="designer"]')!.textContent).toBe('designer diagram, members');
      const { importSql } = await import('../../lib/sqlSchema');
      const { TASKS_SQLITE } = await import('../../lib/__fixtures__/schemas');
      let madeHere = false;
      await act(async () => { madeHere = await mocks.designer!.onCreate(importSql(TASKS_SQLITE, 'members').design); });
      // A draft app's backend is installed at once: the designer may forget the design.
      expect(madeHere).toBe(true);
      const saved = mocks.saveNativeProject.mock.calls.at(-1)![1] as NativeProject;
      expect(JSON.parse(saved.files['manifest.json']).server.routes.map((route: { method: string; path: string }) => `${route.method} ${route.path}`))
        .toEqual(['GET /api/projects', 'POST /api/projects', 'PUT /api/projects', 'DELETE /api/projects', 'GET /api/tasks', 'POST /api/tasks', 'PUT /api/tasks', 'DELETE /api/tasks']);
      expect(saved.files['server/migrations/001.sql']).toContain('CREATE TABLE tasks');
      expect(saved.files['ui/main.ui']).toBe('<Text>Hi</Text>');
      expect(container.textContent).toContain('Backend made: 2 tables and 8 routes for its page.');
      expect(container.querySelector('[data-testid="designer"]')).toBeNull();
      await act(async () => root.unmount());
      // An app that has a backend gets no designer at that address; an older address still opens it.
      await render('draft', withBackend(1), '/data?design=diagram');
      expect(container.querySelector('[data-testid="designer"]')).toBeNull();
      await act(async () => root.unmount());
      await render('draft', installed(1), '/data?design=steps');
      expect(container.querySelector('[data-testid="designer"]')!.textContent).toBe('designer diagram, members');
    });

    it('shows the phone sign-in codes, and links to them, only for an app whose manifest names a provider for its codes', async () => {
      const links = () => [...container.querySelectorAll('a')].map(a => a.textContent ?? '');
      for (const at of ['/settings', '']) {
        await render('published', withBackend(1), at);
        expect(container.textContent).not.toContain('phone sign-in');
        expect(links().some(text => text.includes('Phone sign-in codes'))).toBe(false);
        await act(async () => root.unmount());
      }
      const texting: NativeProject = { ...withBackend(1), files: { ...withBackend(1).files, 'manifest.json': '{"id":"a","server":{"entry":"server/main.logic"},"config":{"app":{"verificationProvider":"twilio-verify"}}}' } };
      await render('published', texting, '/settings');
      expect(container.textContent).toContain('phone sign-in');
      expect(links()).toContain('Phone sign-in codes');
      await act(async () => root.unmount());
      await render('published', texting);
      expect(links().some(text => text.includes('Phone sign-in codes'))).toBe(true);
    });

    it('still shows the phone sign-in codes where details are kept for an app that names no provider now, so they can be forgotten', async () => {
      mocks.getAppSignInCodes.mockResolvedValue({ data: { plugin: null, provider: null, fields: [], values: {}, kept: {}, keptWithoutPlugin: true } });
      await render('published', withBackend(1), '/settings');
      await act(async () => {});
      expect(mocks.getAppSignInCodes).toHaveBeenCalledWith('app-1');
      expect(container.textContent).toContain('phone sign-in');
    });

    it('keeps form sections out of the menu until the owner adds a first form', async () => {
      for (const at of ['', '/edit', '/members', '/automations', '/history', '/domains', '/settings']) {
        await render('published', withBackend(1), at);
        expect(container.querySelectorAll('nav a[href*="/studio"]')).toHaveLength(0);
        const formsActions = [...container.querySelectorAll('a[href*="/studio"]')].map(a => a.textContent);
        expect(formsActions).toEqual(at === '' ? ['Add a form'] : []);
        expect(button(/App Studio/)).toBeUndefined();
        await act(async () => root.unmount());
      }
      await render('published', withBackend(1));
    });

    it('edits a first custom API in the workspace draft and installs only the version its owner saves', async () => {
      await render('published', installed(1), '/data');
      await act(async () => button(/^Write a custom API/)!.click());
      expect(mocks.source!.initialTab).toBe('backend');
      expect(mocks.source!.draft.project!.files['server/main.logic']).toContain('function appStatus(req)');
      const next = mocks.source!.draft.project!;
      const files = { ...next.files, 'server/main.logic': next.files['server/main.logic'].replace('"ok"', '"ready"') };
      await act(async () => { mocks.source!.draft.edit({ ...next, files }); mocks.source!.onClose(); });
      expect(mocks.saveNativeProject).not.toHaveBeenCalled();
      expect(container.querySelector('[data-testid="data-manager"]')).toBeNull();
      expect(container.textContent).toContain('Your backend is in the draft.');
      const edit = container.querySelector<HTMLAnchorElement>('nav a[href$="/edit"]')!;
      await act(async () => edit.click());
      await act(async () => button(/^Edit the source code$/)!.click());
      expect(mocks.source!.draft.project!.files['server/main.logic']).toContain('"ready"');
      await act(async () => { await mocks.source!.draft.save(); mocks.source!.onClose(); });
      expect(mocks.saveNativeProject).toHaveBeenCalledWith('app-1', expect.objectContaining({ files }), 1);
      expect(container.textContent).toContain('Version 2');
    });

    it('saves a first backend from Data after the editor closes and leaves the app unpublished', async () => {
      await render('draft', installed(1), '/data');
      await act(async () => button(/^Write a custom API/)!.click());
      await act(async () => mocks.source!.onClose());
      await act(async () => container.querySelector<HTMLAnchorElement>('nav a[href="/apps/app-1/web"]')!.click());
      expect(container.textContent).toContain('Your draft includes a backend');
      expect(mocks.getNativeDataSummary).not.toHaveBeenCalled();
      await act(async () => container.querySelector<HTMLAnchorElement>('section[aria-label="Data"] a')!.click());
      mocks.saveNativeProject.mockResolvedValueOnce({ error: 'Could not install this version.' });
      await act(async () => button(/^Save backend$/)!.click());
      expect(container.textContent).toContain('Could not install this version.');
      expect(button(/^Save backend$/)).toBeDefined();
      await act(async () => button(/^Save backend$/)!.click());
      expect(container.querySelector('[data-testid="data-manager"]')).not.toBeNull();
      expect(mocks.publishApp).not.toHaveBeenCalled();
      await act(async () => container.querySelector<HTMLAnchorElement>('nav a[href="/apps/app-1/web"]')!.click());
      const data = container.querySelector('section[aria-label="Data"]')!;
      expect(data.textContent).toContain('1 API route');
      expect(data.querySelector('a[href$="/api"]')).not.toBeNull();
    });
    it('opens the files as source code and nothing else, saying what saving them does', async () => {
      await render('published', withBackend(1), '/edit');
      await act(async () => button(/^Edit the source code$/)!.click());
      expect(document.querySelector('[data-testid="source-editor"]')!.textContent).toBe('source editor: source, Publish changes');
      await act(async () => root.unmount());
      // Not live yet: saving the files makes a version only its owner sees.
      await render('draft', withBackend(1), '/edit');
      await act(async () => button(/^Edit the source code$/)!.click());
      expect(document.querySelector('[data-testid="source-editor"]')!.textContent).toBe('source editor: source, Save changes');
    });
  });

  describe('sections', () => {
    it('opens on the overview, which says what the app holds and starts nothing', async () => {
      mocks.getNativeDataSummary.mockResolvedValue({ data: { installed: true, tables: ['bookings', 'rooms'], summary: { tables: [{ name: 'bookings', rows: 8214, columns: 9 }, { name: 'rooms', rows: 12, columns: 3 }], bytes: 3145728, hiddenTables: 1 } } });
      mocks.getAppUsers.mockResolvedValue({ data: { users: [], count: 4 } });
      await render('published', withBackend(7));
      expect(section()).toBe('Overview');
      expect(container.textContent).toContain('Live, version 7');
      expect(container.textContent).toContain('2 tables · 8,226 rows · 3.0 MB');
      expect(container.textContent).toContain('You and 3 other people can use it.');
      // The largest table is a link into the data section, at that table.
      expect((container.querySelector('a[href="/apps/app-1/web/data/bookings"]') as HTMLAnchorElement).textContent).toContain('8,214');
      // The app itself runs under Edit: an owner looking at ten apps starts none of them.
      expect(container.querySelector('[data-testid="softn-app-preview"]')).toBeNull();
    });

    it('keeps table links when the backend supplies names without row counts', async () => {
      mocks.getNativeDataSummary.mockResolvedValue({ data: { installed: true, tables: ['field notes'] } });
      await render('published', withBackend(2));
      const data = container.querySelector('section[aria-label="Data"]')!;
      expect(data.textContent).toContain('1 table');
      expect(data.querySelector('a[href$="/data/field%20notes"]')?.textContent).toBe('field notes');
      expect(data.textContent).not.toContain('0 rows');
    });

    it('shows the installed audience and release when a recovered draft changes access', async () => {
      const live = { ...withBackend(2), access: 'application' as const };
      const kept = { ...live, access: 'members' as const };
      window.localStorage.setItem('formlogic:native-draft:u1:app-1', JSON.stringify({ baseVersion: 2, savedAt: new Date().toISOString(), project: kept }));
      try {
        await render('published', live);
        await act(async () => button(/^Recover them$/)!.click());
        expect(container.querySelector('section[aria-label="People"]')?.textContent).toContain('Anyone with the link');
        expect(container.querySelector('section[aria-label="Release"]')?.textContent).toContain('Publish changes');
        expect(mocks.getAppUsers).not.toHaveBeenCalled();
      } finally {
        window.localStorage.removeItem('formlogic:native-draft:u1:app-1');
      }
    });

    it('gives every section an address, and takes the table and the view from it', async () => {
      await render('published', withBackend(1), '/data/bookings/structure');
      expect(section()).toBe('Data');
      expect(container.querySelector('[data-testid="data-manager"]')!.textContent).toBe('data:bookings:structure');
      expect([...container.querySelectorAll('nav[aria-label="App sections"] a')].map(a => a.getAttribute('href'))).toEqual([
        '/apps/app-1/web', '/apps/app-1/web/edit', '/apps/app-1/web/data', '/apps/app-1/web/api', '/apps/app-1/web/automations', '/apps/app-1/web/members', '/apps/app-1/web/files', '/apps/app-1/web/domains', '/apps/app-1/web/history', '/apps/app-1/web/settings']);
      // The data manager asks for another table: the address follows, and the default view is left out of it.
      await act(async () => mocks.dataManager!.onNavigate('rooms', 'browse'));
      expect(container.querySelector('[data-testid="data-manager"]')!.textContent).toBe('data:rooms:browse');
      await act(async () => mocks.dataManager!.onNavigate('rooms', 'export'));
      expect(container.querySelector('[data-testid="data-manager"]')!.textContent).toBe('data:rooms:export');
    });

    it('keeps what is being looked at in a table in the address, and hands it back to the data manager', async () => {
      await render('published', withBackend(1), '/data/bookings?q=nuts&sort=starts_at');
      expect(mocks.dataManager!.query).toBe('q=nuts&sort=starts_at');
      // A linked ID: another table, filtered to the row it points at, with that row open.
      await act(async () => mocks.dataManager!.onNavigate('customers', 'browse', 'filter=%5B%5D&row=%7B%22id%22%3A%221458%22%7D'));
      expect(container.querySelector('[data-testid="data-manager"]')!.textContent).toBe('data:customers:browse');
      expect(mocks.dataManager!.query).toBe('filter=%5B%5D&row=%7B%22id%22%3A%221458%22%7D');
      // Opening a table from the list asks for no query: the address has none.
      await act(async () => mocks.dataManager!.onNavigate('rooms', 'browse'));
      expect(mocks.dataManager!.query).toBe('');
    });

    it('sends an address that names no section to the overview', async () => {
      await render('published', installed(1), '/records');
      expect(section()).toBe('Overview');
    });

    it('offers a backend, not an empty table list, to an app that keeps its data in each browser', async () => {
      await render('published', installed(1), '/data');
      expect(container.querySelector('[data-testid="data-manager"]')).toBeNull();
      expect(container.querySelector('section[aria-label="Data"] h2')?.textContent).toBe('Add a backend');
      expect(mocks.getNativeDataSummary).not.toHaveBeenCalled();
    });
  });

  it('opens and dismisses Sections, keeps keyboard focus, and names the current table view', async () => {
    await render('published', withBackend(2), '/data/visits/structure');
    const trail = container.querySelector('nav[aria-label="Current app location"]')!;
    expect([...trail.querySelectorAll('li')].map(part => part.textContent)).toEqual(['Data', 'visits', 'Structure']);
    expect(trail.querySelector('a[href="/apps/app-1/web/data/visits"]')).not.toBeNull();
    const toggle = button(/^Sections$/)!;
    const links = container.querySelector<HTMLElement>('nav[aria-label="App sections"]')!;
    expect(toggle.getAttribute('aria-controls')).toBe(links.id);
    expect(links.hidden).toBe(true);
    await act(async () => toggle.click());
    expect(toggle.getAttribute('aria-expanded')).toBe('true');
    const history = links.querySelector<HTMLAnchorElement>('a[href$="/history"]')!;
    history.focus();
    await act(async () => history.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true })));
    expect(links.hidden).toBe(true);
    expect(document.activeElement).toBe(toggle);
    await act(async () => toggle.click());
    await act(async () => history.click());
    expect(links.hidden).toBe(true);
    expect(trail.querySelector('[aria-current="page"]')?.textContent).toBe('History');
    expect(document.activeElement).toBe(toggle);
  });

  // Every version a later one replaced, and going back to one.
  describe('history', () => {
    it('appears with the management sections for apps with and without a backend', async () => {
      await render('published', withBackend(3), '/history');
      expect(section()).toBe('History');
      expect(container.querySelector('[data-testid="softn-history"]')!.textContent).toBe('history of Recipes, version 3, open undefined, file undefined');
      const names = [...container.querySelectorAll('nav[aria-label="App sections"] a')].map(a => a.textContent);
      expect(names.slice(-5)).toEqual(['Members', 'Files', 'Domains', 'History', 'Settings']);
      expect(mocks.history).toMatchObject({ backend: true, readOnly: false, waiting: null });
      await act(async () => root.unmount());
      // A JavaScript app or a SoftN app with no backend has versions too.
      await render('draft', installed(2), '/history');
      expect(section()).toBe('History');
      expect(mocks.history).toMatchObject({ version: 2, backend: false });
    });

    it('takes the version that is open, and the file open in it, from the address', async () => {
      await render('published', withBackend(9), '/history/7?file=server%2Fmain.logic');
      expect(section()).toBe('History');
      expect(mocks.history).toMatchObject({ open: 7, file: 'server/main.logic' });
      await act(async () => root.unmount());
      // Anything but a version's number there is no version.
      await render('published', withBackend(9), '/history/seven');
      expect(mocks.history!.open).toBeUndefined();
    });

    it('reads the project again and reloads the preview once a version is gone back to', async () => {
      await render('published', withBackend(3), '/history');
      expect(mocks.getNativeProject).toHaveBeenCalledTimes(1);
      mocks.getNativeProject.mockResolvedValue({ data: { available: true, ready: true, preflight: { ok: true, checks: [] }, project: withBackend(4) } });
      await act(async () => mocks.history!.onRestored({ version: 4, restored: 2, databaseAhead: [] }));
      await act(async () => {});
      expect(mocks.getNativeProject).toHaveBeenCalledTimes(2);
      expect(mocks.history!.version).toBe(4);
      expect(container.textContent).toContain('Version 4');
    });

    it('is the owner\'s alone: nobody else is offered it, or shown it at its address', async () => {
      useAuthStore.setState({ user: { id: 'manager', email: 'manager@example.test' } as never });
      await render('published', withBackend(3), '/history/2');
      expect([...container.querySelectorAll('nav[aria-label="App sections"] a')].map(a => a.textContent)).not.toContain('History');
      expect(container.querySelector('[data-testid="softn-history"]')).toBeNull();
      expect(container.textContent).toContain('Only the app’s owner sees its earlier versions and goes back to one.');
    });
  });

  // The app's API (components/apps/SoftnApi): a section after Data, for the owner of an app with a backend.
  describe('api', () => {
    it('is a section after Data that shows the live app: its installed manifest, who can use it and its version', async () => {
      await render('published', withBackend(5), '/api');
      expect(section()).toBe('API');
      const names = [...container.querySelectorAll('nav[aria-label="App sections"] a')].map(a => a.textContent);
      expect(names.slice(names.indexOf('Data'), names.indexOf('Data') + 2)).toEqual(['Data', 'API']);
      expect(container.querySelector('[data-testid="softn-api"]')!.textContent).toBe('api of Recipes, version 5');
      expect(mocks.appApi).toMatchObject({ access: 'members', manifest: '{"id":"a","server":{"entry":"server/main.logic"}}', dirty: false, readOnly: false });
    });

    it('is not offered for an app with no backend, and says why at its address', async () => {
      await render('published', installed(1), '/api');
      expect([...container.querySelectorAll('nav[aria-label="App sections"] a')].map(a => a.textContent)).not.toContain('API');
      expect(container.querySelector('[data-testid="softn-api"]')).toBeNull();
      expect(container.textContent).toContain('This app has no backend, so it has no API.');
      expect(container.querySelector('a[href="/apps/app-1/web/data"]:not(nav a)')!.textContent).toBe('Add a backend');
    });

    it('is the owner\'s alone: nobody else is offered it, or shown it at its address', async () => {
      useAuthStore.setState({ user: { id: 'manager', email: 'manager@example.test' } as never });
      await render('published', withBackend(3), '/api');
      expect([...container.querySelectorAll('nav[aria-label="App sections"] a')].map(a => a.textContent)).not.toContain('API');
      expect(container.querySelector('[data-testid="softn-api"]')).toBeNull();
      expect(container.textContent).toContain('Only the app’s owner sees its API and the calls it has had.');
    });

    it('stays while the live app has a backend that an unpublished draft takes out: the live one still answers calls', async () => {
      window.localStorage.clear();
      // A draft kept in this browser, without the backend the installed version has, taken back.
      window.localStorage.setItem('formlogic:native-draft:u1:app-1', JSON.stringify({ baseVersion: 2, savedAt: new Date().toISOString(), project: installed(2) }));
      await render('published', withBackend(2), '/api');
      await act(async () => button(/^Recover them$/)!.click());
      await act(async () => {});
      expect([...container.querySelectorAll('nav[aria-label="App sections"] a')].map(a => a.textContent)).toContain('API');
      expect(container.querySelector('[data-testid="softn-api"]')).not.toBeNull();
      expect(mocks.appApi).toMatchObject({ manifest: '{"id":"a","server":{"entry":"server/main.logic"}}', dirty: true });
      window.localStorage.clear();
    });

    it('says who may call the live routes from the live app, not from an unpublished draft', async () => {
      window.localStorage.clear();
      // The live app is open to anyone with the link; a draft kept in this browser lets members alone in, and is taken
      // back. The section said "Only people you invite" of routes anyone with the link could still call.
      const live: NativeProject = { ...withBackend(2), access: 'application' };
      const kept: NativeProject = { ...withBackend(2), access: 'members', files: { ...withBackend(2).files, 'ui/main.ui': '<Text>Draft</Text>' } };
      window.localStorage.setItem('formlogic:native-draft:u1:app-1', JSON.stringify({ baseVersion: 2, savedAt: new Date().toISOString(), project: kept }));
      await render('published', live, '/api');
      await act(async () => button(/^Recover them$/)!.click());
      await act(async () => {});
      expect(mocks.appApi).toMatchObject({ dirty: true, version: 2, access: 'application' });
      window.localStorage.clear();
    });
  });

  // Who can use the app is a section of its own page: it used to send the owner into App Studio.
  describe('members', () => {
    it('is a section of the app\'s own page, and the overview and the settings lead to it', async () => {
      await render('published', installed(1), '/members');
      expect(section()).toBe('Members');
      expect(container.querySelector('[data-testid="softn-members"]')!.textContent).toBe('members of Recipes, members');
      await act(async () => root.unmount());
      await render('published', installed(1));
      expect((container.querySelector('a[href="/apps/app-1/web/members"]:not(nav a)') as HTMLAnchorElement).textContent).toBe('Members');
      expect(container.querySelector('a[href="/apps/app-1/studio/access"]')).toBeNull();
      await act(async () => root.unmount());
      await render('published', installed(1), '/settings');
      expect([...container.querySelectorAll('#settings-access a')].map(a => a.getAttribute('href'))).toEqual(['/apps/app-1/web/members']);
    });

    it('is the owner\'s alone: nobody else is offered it, or shown it at its address', async () => {
      useAuthStore.setState({ user: { id: 'manager', email: 'manager@example.test' } as never });
      await render('published', installed(1), '/members');
      expect([...container.querySelectorAll('nav[aria-label="App sections"] a')].map(a => a.textContent)).not.toContain('Members');
      expect(container.querySelector('[data-testid="softn-members"]')).toBeNull();
      expect(container.textContent).toContain('Only the app’s owner manages who can use it.');
    });
  });

  it('lets the owner give the app a domain, opening the app itself by default', async () => {
    await render('published', installed(1), '/domains');
    await act(async () => {});
    expect(section()).toBe('Domains');
    expect(container.textContent).toContain('Custom domains');
    expect(container.textContent).toContain('full screen on your domain');
    expect((container.querySelector('select[aria-label="Domain mode"]') as HTMLSelectElement).value).toBe('runtime_direct');
  });

  it('shows the domains panel to the owner alone, as the server allows', async () => {
    useAuthStore.setState({ user: { id: 'manager', email: 'manager@example.test' } as never });
    await render('published', installed(1), '/domains');
    expect(container.textContent).not.toContain('Custom domains');
    expect(mocks.getAppDomains).not.toHaveBeenCalled();
  });

  // An app that asks for AI and has it off: one line for its owner, leading to its AI settings.
  describe('"This app can use AI"', () => {
    const asksForAi = (version: number): NativeProject => ({
      ...installed(version),
      files: { 'manifest.json': '{"id":"a","server":{"entry":"server/main.logic"},"formlogicAi":{"uses":["pictures"]}}', 'ui/main.ui': '<Text>Hi</Text>' },
    });
    const prompt = () => container.querySelector('[data-testid="app-ai-prompt"]');
    beforeEach(() => {
      window.localStorage.clear();
      mocks.getAppAi.mockReset().mockResolvedValue({ data: { declared: { uses: ['pictures'], purpose: 'Draws.', table: 'ai_jobs', deliver: '/deliver' }, settings: { mode: 'off' } } });
    });

    it('tells the owner, and opens the app\'s AI settings', async () => {
      await render('published', asksForAi(1));
      expect(mocks.getAppAi).toHaveBeenCalledWith('app-1');
      expect(prompt()?.textContent).toBe('This app can use AI. Set it up');
      await act(async () => button(/^Set it up$/)!.click());
      expect(section()).toBe('Settings');
      expect(container.querySelector('#app-ai-settings')!.textContent).toContain('ai settings');
      // On the settings themselves the line would only repeat the panel below it.
      expect(prompt()).toBeNull();
    });

    it('never tells anyone but the owner', async () => {
      useAuthStore.setState({ user: { id: 'manager', email: 'manager@example.test' } as never });
      await render('published', asksForAi(1));
      expect(prompt()).toBeNull();
      expect(mocks.getAppAi).not.toHaveBeenCalled();
    });

    it('says nothing for an app that does not ask for AI', async () => {
      await render('published', installed(1));
      expect(prompt()).toBeNull();
      expect(mocks.getAppAi).not.toHaveBeenCalled();
    });
  });

  // navigator.clipboard does not exist on plain HTTP, and the click did nothing at all.
  describe('Copy link', () => {
    const copyButton = () => [...container.querySelectorAll('button')].find(b => /recipes$/.test(b.textContent ?? '')) as HTMLButtonElement;
    afterEach(() => { delete (document as { execCommand?: unknown }).execCommand; });

    it('works where only the older way of copying does', async () => {
      const execCommand = vi.fn(() => true);
      Object.assign(document, { execCommand });
      await render('published', installed(1));
      await act(async () => copyButton().click());
      expect(execCommand).toHaveBeenCalledWith('copy');
      expect(container.textContent).toContain('Link copied');
    });

    it('says so when nothing could copy', async () => {
      const failed = vi.spyOn(toast, 'error');
      Object.assign(document, { execCommand: () => false });
      await render('published', installed(1));
      await act(async () => copyButton().click());
      expect(failed).toHaveBeenCalledWith('Copy failed', expect.any(String));
      expect(container.textContent).not.toContain('Link copied');
    });
  });

  it('previews the app in place at the width chosen, never framing a page of FormLogic', async () => {
    await render('draft', installed(1), '/edit');
    const preview = container.querySelector('[data-testid="softn-app-preview"]')!;
    expect(preview.textContent).toBe('running recipes');
    // A FormLogic page may not be framed: the browser refused the preview on a real server.
    expect(container.querySelector('iframe')).toBeNull();
    await act(async () => (container.querySelector('button[aria-label="Phone width"]') as HTMLButtonElement).click());
    expect(container.querySelector('[data-testid="softn-app-preview"]')!.className).toContain('w-[390px]');
  });

  it('offers the ways to start for an app with nothing installed, and opens the Visual Builder on the starter', async () => {
    await render('draft', null);
    expect(container.textContent).toContain('Set up Recipes');
    mocks.installNativeStarter.mockResolvedValue({ data: { project: installed(1) } });
    mocks.getNativeProject.mockResolvedValue({ data: { available: true, ready: true, preflight: { ok: true, checks: [] }, project: installed(1) } });
    await act(async () => button(/Start building/)!.click());
    await act(async () => {});
    expect(mocks.installNativeStarter).toHaveBeenCalledWith('app-1', 'javascript');
    expect(mocks.editor?.kind).toBe('builder');
  });

  it('retries the chosen starter in the same app and opens its preview in the chosen editor', async () => {
    useUIStore.getState().setSoftnOpen({ appId: 'app-1', editor: 'studio', template: 'vue', preview: true });
    await render('draft', null);
    expect(container.textContent).toContain('Install the Vue starter');
    mocks.installNativeStarter.mockResolvedValueOnce({ error: 'Still unavailable' });
    await act(async () => button(/Retry in Studio/)!.click());
    expect(container.textContent).toContain('Still unavailable');
    expect(mocks.editor).toBeNull();
    mocks.installNativeStarter.mockResolvedValue({ data: { project: installed(1) } });
    mocks.getNativeProject.mockResolvedValue({ data: { available: true, ready: true, preflight: { ok: true, checks: [] }, project: installed(1) } });
    await act(async () => button(/Retry in Studio/)!.click());
    expect(mocks.installNativeStarter).toHaveBeenLastCalledWith('app-1', 'vue');
    expect(mocks.editor).toMatchObject({ kind: 'studio', preview: true });
  });

  it('opens AI Studio on the request it was brought here with, once', async () => {
    useUIStore.getState().setSoftnOpen({ appId: 'app-1', editor: 'studio', brief: { prompt: 'A recipe box.', kind: 'build' } });
    await render('draft', installed(1));
    expect(mocks.editor?.kind).toBe('studio');
    expect(mocks.editor?.brief).toEqual({ prompt: 'A recipe box.', kind: 'build' });
    expect(mocks.editor?.applyLabel).toBe('Save changes');
    expect(useUIStore.getState().softnOpen).toBeNull();
    // Back from the editor, the page shows the app running with what was changed.
    await act(async () => mocks.editor!.onClose());
    expect(section()).toBe('Edit');
    expect(container.textContent).toContain('Change your app');
  });

  it('opens Studio for manual editing when this account has no connected AI', async () => {
    mocks.aiReady = false;
    await render('draft', installed(1), '/edit');
    expect(button(/Make this change/)!.disabled).toBe(true);
    const studio = button(/Open AI Studio/)!;
    expect(studio.disabled).toBe(false);
    await act(async () => studio.click());
    expect(mocks.editor).toMatchObject({ kind: 'studio', brief: undefined });
  });

  it('installs editor changes at once while the app is not published, so the preview shows them', async () => {
    useUIStore.getState().setSoftnOpen({ appId: 'app-1', editor: 'builder' });
    await render('draft', installed(1));
    await act(async () => { await mocks.editor!.onApply(new Uint8Array([2])); });
    expect(mocks.saveNativeProject).toHaveBeenCalledWith('app-1', expect.objectContaining({ access: 'members', home: true, files: expect.objectContaining({ 'ui/main.ui': '<Text>Changed</Text>' }) }), 1);
  });

  it('keeps editor changes to a published app as a draft until Publish changes', async () => {
    useUIStore.getState().setSoftnOpen({ appId: 'app-1', editor: 'builder' });
    await render('published', installed(3));
    expect(mocks.editor?.applyLabel).toBe('Keep changes');
    await act(async () => { await mocks.editor!.onApply(new Uint8Array([2])); });
    await act(async () => mocks.editor!.onClose());
    expect(mocks.saveNativeProject).not.toHaveBeenCalled();
    expect(container.textContent).toContain('You have changes that are not live yet');
    await act(async () => button(/Publish changes/)!.click());
    expect(mocks.saveNativeProject).toHaveBeenCalledWith('app-1', expect.anything(), 3);
    expect(mocks.publishApp).not.toHaveBeenCalled();
  });

  it('publishes a draft app', async () => {
    await render('draft', installed(1));
    expect(container.textContent).toContain('Draft, version 1');
    await act(async () => button(/^Publish$/)!.click());
    expect(mocks.publishApp).toHaveBeenCalledWith('app-1');
  });

  describe('the app’s media', () => {
    const named = (): NativeProject => ({ ...installed(2), assets: { 'assets/model.glb': { kept: 'a'.repeat(64), size: 24_000_000 } } });
    const created = vi.fn(() => 'blob:download');
    beforeEach(() => {
      created.mockClear();
      Object.assign(URL, { createObjectURL: created, revokeObjectURL: vi.fn() });
    });

    it('are read by name, and their bytes only for a download', async () => {
      const project = named();
      await render('draft', project, '/edit');
      expect(mocks.getNativeProject).toHaveBeenCalledWith('app-1', { media: 'refs' });
      expect(mocks.withMediaBytes).not.toHaveBeenCalled();
      await act(async () => button(/Download app ZIP/)!.click());
      expect(mocks.withMediaBytes).toHaveBeenCalledWith('app-1', project);
      expect(created).toHaveBeenCalledTimes(1);
    });

    it('says why a download could not be had, and downloads nothing', async () => {
      mocks.withMediaBytes.mockRejectedValue(new Error('assets/model.glb is no longer on the server as this page has it: the app was changed since the page was opened. Reload the page and try again.'));
      await render('draft', named(), '/edit');
      await act(async () => button(/Download app ZIP/)!.click());
      expect(container.textContent).toContain('assets/model.glb is no longer on the server');
      expect(created).not.toHaveBeenCalled();
    });

    it('are read before an editor opens on the app', async () => {
      useUIStore.getState().setSoftnOpen({ appId: 'app-1', editor: 'builder' });
      const project = named();
      await render('draft', project);
      expect(mocks.withMediaBytes).toHaveBeenCalledWith('app-1', project);
      expect(mocks.editor?.kind).toBe('builder');
    });

    it('hold back uploads while they are read for an editor, which then opens', async () => {
      let arrive: (project: NativeProject) => void = () => {};
      mocks.withMediaBytes.mockImplementation(() => new Promise<NativeProject>(resolve => { arrive = resolve; }));
      const project = named();
      await render('draft', project, '/edit');
      await act(async () => button(/Edit visually/)!.click());
      expect(button(/Upload a new version/)!.disabled, 'no new version comes in under the editor').toBe(true);
      expect(button(/Edit visually/)!.disabled).toBe(true);
      await act(async () => arrive(project));
      expect(mocks.editor?.kind).toBe('builder');
    });

    it('keep what was typed for AI Studio where the editor could not be opened', async () => {
      mocks.withMediaBytes.mockRejectedValue(new Error('The app’s media could not be downloaded. Check your connection and try again.'));
      await render('draft', named(), '/edit');
      const area = container.querySelector('#softn-change') as HTMLTextAreaElement;
      const setValue = Object.getOwnPropertyDescriptor(HTMLTextAreaElement.prototype, 'value')!.set!;
      await act(async () => { setValue.call(area, 'Add a search box'); area.dispatchEvent(new Event('input', { bubbles: true })); });
      await act(async () => button(/Make this change/)!.click());
      expect(container.textContent).toContain('Check your connection');
      expect((container.querySelector('#softn-change') as HTMLTextAreaElement).value).toBe('Add a search box');
      expect(mocks.editor).toBeNull();
    });

    it('go back to the server by name where it has them, as keepUnchanged makes the draft', async () => {
      const kept = { 'assets/model.glb': { kept: 'b'.repeat(64), size: 24_000_000 } };
      mocks.keepUnchanged.mockImplementation(async (project: NativeProject) => ({ ...project, assets: kept }));
      useUIStore.getState().setSoftnOpen({ appId: 'app-1', editor: 'builder' });
      await render('draft', installed(1));
      await act(async () => { await mocks.editor!.onApply(new Uint8Array([2])); });
      expect(mocks.keepUnchanged).toHaveBeenCalledWith(expect.objectContaining({ files: expect.objectContaining({ 'ui/main.ui': '<Text>Changed</Text>' }) }), installed(1));
      expect(mocks.saveNativeProject).toHaveBeenCalledWith('app-1', expect.objectContaining({ assets: kept }), 1);
    });
  });

  describe('what the app may ask of FormLogic’s own page', () => {
    const realUpdate = useAppStore.getState().updateApp;
    // The store's own save, without the server: the app's settings become what was sent.
    const updateApp = vi.fn(async (id: string, data: Record<string, unknown>) => {
      useAppStore.setState(state => ({ apps: state.apps.map(candidate => candidate.id === id ? { ...candidate, ...data } as never : candidate) }));
      return true;
    });
    beforeEach(() => { updateApp.mockClear(); useAppStore.setState({ updateApp: updateApp as never }); });
    afterEach(() => { useAppStore.setState({ updateApp: realUpdate }); });
    const toggle = (name: string) => [...container.querySelectorAll<HTMLButtonElement>('button[role="switch"]')]
      .find(control => document.getElementById(control.getAttribute('aria-labelledby') ?? '')?.textContent === name)!;
    const settingsSent = () => (updateApp.mock.calls[updateApp.mock.calls.length - 1][1] as { settings: Record<string, unknown> }).settings;

    it('has a switch for listening and one for the apps it makes, both off until the owner turns them on', async () => {
      await render('published', installed(1), '/settings');
      const listening = container.querySelector('#settings-listening')!;
      expect(listening.textContent).toContain('Listening');
      expect(listening.textContent).toContain('Let people speak to this app');
      expect(listening.textContent).toContain('FormLogic listens when they press the app’s microphone and gives the app only the words. Needs the site’s speech server.');
      const apps = container.querySelector('#settings-apps')!;
      expect(apps.textContent).toContain('Apps it makes');
      expect(apps.textContent).toContain('Let this app offer the apps it makes');
      expect(apps.textContent).toContain('It offers them to the people using it, to add to their own. FormLogic asks them each time.');
      expect(toggle('Let people speak to this app').getAttribute('aria-checked')).toBe('false');
      expect(toggle('Let this app offer the apps it makes').getAttribute('aria-checked')).toBe('false');
      // And each is among the settings on the page, beside the files one.
      expect([...container.querySelectorAll('nav[aria-label="Settings on this page"] a')].map(link => link.textContent)).toEqual(expect.arrayContaining(['Files on this device', 'Listening', 'Apps it makes']));
    });

    it('saves Listening as softnListen, on the settings the app has now, and takes it away again', async () => {
      await render('published', installed(1), '/settings');
      await act(async () => toggle('Let people speak to this app').click());
      expect(updateApp).toHaveBeenCalledWith('app-1', { settings: { softnApp: true, softnListen: 'allow' } });
      expect(toggle('Let people speak to this app').getAttribute('aria-checked')).toBe('true');
      expect(toggle('Let this app offer the apps it makes').getAttribute('aria-checked')).toBe('false');
      await act(async () => toggle('Let people speak to this app').click());
      expect(settingsSent()).toEqual({ softnApp: true });
      expect(toggle('Let people speak to this app').getAttribute('aria-checked')).toBe('false');
    });

    it('saves Apps it makes as softnApps, beside what is already set', async () => {
      await render('published', installed(1), '/settings');
      // Set since the page was opened (the files choice, listening): merged onto a fresh read, never written over.
      useAppStore.setState(state => ({ apps: state.apps.map(candidate => ({ ...candidate, settings: { ...candidate.settings, softnFiles: 'ask', softnListen: 'allow' } }) as never) }));
      await act(async () => {});
      await act(async () => toggle('Let this app offer the apps it makes').click());
      expect(settingsSent()).toEqual({ softnApp: true, softnFiles: 'ask', softnListen: 'allow', softnApps: 'allow' });
      expect(toggle('Let this app offer the apps it makes').getAttribute('aria-checked')).toBe('true');
      await act(async () => toggle('Let this app offer the apps it makes').click());
      expect(settingsSent()).toEqual({ softnApp: true, softnFiles: 'ask', softnListen: 'allow' });
    });

    it('are the owner’s to set: nobody else is shown them', async () => {
      useAuthStore.setState({ user: { id: 'manager', email: 'manager@example.test' } as never });
      await render('published', installed(1), '/settings');
      expect(container.querySelector('#settings-listening')).toBeNull();
      expect(container.querySelector('#settings-apps')).toBeNull();
      expect(container.querySelector('#settings-access')).not.toBeNull();
    });
  });
});
