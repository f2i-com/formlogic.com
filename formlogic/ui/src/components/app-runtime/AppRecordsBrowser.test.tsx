// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { useAppRuntimeStore } from '../../stores/appRuntimeStore';
import { DEFAULT_APP_SETTINGS, DEFAULT_APP_THEME } from '../../types/app';
import { AppRecordsBrowser } from './AppRecordsBrowser';
import { AppDataTable } from './AppDataTable';
import { AppResponseDetail } from './AppResponseDetail';

const api = vi.hoisted(() => ({
  isDemoMode: vi.fn(() => false),
  getAppResponseById: vi.fn(),
}));
vi.mock('../../lib/api', () => ({ api }));
vi.mock('./RelatedRecordsPanel', () => ({ RelatedRecordsPanel: () => null }));
vi.mock('./RecordScreenPanel', () => ({ RecordScreenPanel: () => null }));
vi.mock('./LinkedRecordInput', () => ({ LinkedRecordInput: () => null }));

const record = { id: 'r1', status: 'submitted', answers: { name: 'Alice', tier: 'p' } };
const second = { ...record, id: 'r2', answers: { name: 'Bell', tier: 'p' } };
const people = {
  formId: 'people', displayName: 'People', settings: {},
  fields: [
    { id: 'name', type: 'short_text', label: 'Name' },
    { id: 'tier', type: 'dropdown', label: 'Tier', properties: { options: [{ value: 'p', label: 'Priority' }] } },
  ],
};
const page = vi.fn(async (_form: string, options: { offset: number }) => ({ rows: [options.offset ? second : record], total: 26 }));
const local = vi.fn(async () => [second, record]);
let container: HTMLDivElement;
let root: Root;
const grid = '/app/demo/form/people/responses';

function CurrentUrl() {
  const location = useLocation();
  return <output>{location.pathname}{location.search}</output>;
}

async function mount(path: string) {
  await act(async () => root.render(
    <MemoryRouter initialEntries={[path]}>
      <CurrentUrl />
      <Routes>
        <Route path="/app/:appSlug/records" element={<AppRecordsBrowser />} />
        <Route path="/app/:appSlug/form/:formId/responses" element={<AppDataTable />} />
        <Route path="/app/:appSlug/form/:formId/responses/:responseId" element={<AppResponseDetail />} />
      </Routes>
    </MemoryRouter>,
  ));
}

const find = (selector: string) => document.querySelector<HTMLElement>(selector)!;
const click = (selector: string) => act(async () => find(selector).click());
const change = (label: string, value: string) => act(async () => {
  const input = find(`[aria-label="${label}"]`);
  Object.getOwnPropertyDescriptor(Object.getPrototypeOf(input), 'value')!.set!.call(input, value);
  input.dispatchEvent(new Event(input instanceof HTMLSelectElement ? 'change' : 'input', { bubbles: true }));
});

beforeEach(() => {
  vi.clearAllMocks();
  vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
  vi.stubGlobal('ResizeObserver', class { observe() {} disconnect() {} });
  vi.stubGlobal('matchMedia', () => ({ matches: true, addEventListener() {}, removeEventListener() {} }));
  api.isDemoMode.mockReturnValue(false);
  api.getAppResponseById.mockResolvedValue({ data: { response: second } });
  container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);
  useAppRuntimeStore.setState({
    appSlug: 'demo',
    config: {
      app: { id: 'demo', name: 'Demo', slug: 'demo', ownerId: 'owner', status: 'published', settings: DEFAULT_APP_SETTINGS, theme: DEFAULT_APP_THEME, navConfig: [], createdAt: '', updatedAt: '' },
      forms: [
        people,
        { ...people, formId: 'empty', displayName: 'Empty', menuHidden: true },
        { ...people, formId: 'private', displayName: 'Private' },
        { ...people, formId: 'hidden', displayName: 'Data only', hidden: true },
        { ...people, formId: 'settings', displayName: 'Settings', settings: { singleRecord: true } },
      ],
      userPermissions: {},
    },
    isOwner: () => false,
    canViewAll: id => id !== 'private', canViewOwn: () => false,
    canSubmit: () => true, canEdit: () => false, canDelete: () => false, canExport: () => false,
    runReportBatch: async () => [26, 0, 1].map(value => ({ viz: 'kpi', value })),
    fetchResponsePage: page, fetchResponses: local,
  });
});

afterEach(async () => {
  await act(async () => root.unmount());
  container.remove();
  vi.unstubAllGlobals();
});

it('filters only navigable forms, respects singleton limits and restores the hub on return', async () => {
  await mount('/app/demo/records');
  expect(container.textContent).not.toMatch(/Private|Data only/);
  expect(document.querySelector('[aria-label="Add new Settings"]')).toBeNull();
  expect(document.querySelector('[aria-label="Add new Empty"]')).toBeTruthy();
  await change('Filter forms by records', 'filled');
  await change('Search forms', 'peop');
  expect(container.textContent).toContain('1 matching form');
  await click('button.group');
  await click('button[aria-label="Back to records"]');
  expect((find('[aria-label="Search forms"]') as HTMLInputElement).value).toBe('peop');
  await change('Search forms', '');
  await change('Filter forms by records', 'empty');
  expect(container.textContent).toContain('Empty');
  expect(container.textContent).not.toContain('People');
});

it('keeps a chart filter through the initial load and clears it without dropping unrelated parameters', async () => {
  await mount(grid + '?drill=tier&value=Priority&keep=1');
  expect(page).toHaveBeenCalledTimes(1);
  expect(page).toHaveBeenLastCalledWith('people', expect.objectContaining({ search: 'Priority' }));
  await click('button[aria-label="Clear filter Tier: Priority"]');
  expect(find('output').textContent).toBe(grid + '?keep=1');
  expect(page).toHaveBeenLastCalledWith('people', expect.objectContaining({ search: undefined }));
});

it('restores the sorted page, columns, selection and private search after reading a record', async () => {
  await mount(grid);
  await change('Search records', 'Bell');
  await act(async () => { await new Promise(resolve => setTimeout(resolve, 330)); });
  await change('Sort records', 'answer_name');
  await click('[aria-label="Sort descending"]');
  await click('button[aria-label="Toggle columns"]');
  await click('#col-vis-panel input');
  await act(async () => { document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' })); });
  expect(document.activeElement).toBe(find('button[aria-label="Toggle columns"]'));
  await click('button[aria-label="Next page"]');
  await click('tr[aria-label="Open Bell"]');
  expect(find('h1').textContent).toBe('Bell');
  expect(find('output').textContent).toBe(grid + '/r2');
  await click('button[aria-label="Back to records"]');
  expect(page).toHaveBeenLastCalledWith('people', expect.objectContaining({ offset: 25, search: 'Bell', sort: 'name', sortDir: 'desc' }));
  expect(find('output').textContent).toBe(grid);
  expect(find('thead').textContent).not.toContain('Submitted');
  expect(document.activeElement).toBe(find('tr[aria-label="Open Bell"]'));
});

it('searches choice labels and sorts browser-local rows without refetching', async () => {
  api.isDemoMode.mockReturnValue(true);
  await mount(grid);
  await change('Search records', 'priority');
  await change('Sort records', 'answer_name');
  expect(find('tbody tr').textContent).toContain('Alice');
  await click('[aria-label="Sort descending"]');
  expect(find('tbody tr').textContent).toContain('Bell');
  await change('Search records', 'absent');
  expect(container.textContent).toContain('No records match your search');
  expect(local).toHaveBeenCalledTimes(1);
  expect(page).not.toHaveBeenCalled();
});

it('never requests details for an inaccessible form', async () => {
  await mount('/app/demo/form/private/responses/r1');
  expect(container.textContent).toContain('No access');
  expect(api.getAppResponseById).not.toHaveBeenCalled();
});
