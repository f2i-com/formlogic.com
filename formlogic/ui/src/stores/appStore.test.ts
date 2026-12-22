// The app store. Adding a form to an app: the forms list holds rows without questions, and the server takes a
// form it already knows as an update. Sending the row first emptied every form added this way.
import { beforeEach, expect, it, vi } from 'vitest';
import type { Form } from '../types/form';

vi.mock('../lib/api', () => ({
  api: {
    isDemoMode: vi.fn(() => false),
    isAdminActing: vi.fn(() => false),
    createForm: vi.fn(async () => ({ data: { form: {} } })),
    getAppRoles: vi.fn(),
    getAppForms: vi.fn(),
    addAppForm: vi.fn(async () => ({ data: { forms: [{}] } })),
  },
}));
vi.mock('./toastStore', () => ({
  toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() },
}));

import { api } from '../lib/api';
import { useAppStore } from './appStore';
import { useFormStore } from './formStore';

const row = { id: 'f1', title: 'Intake', status: 'published', fields: [], fieldCount: 3, settings: {}, theme: {} } as unknown as Form;
const sent = () => vi.mocked(api.createForm).mock.calls.map(([data]) => data);

beforeEach(() => {
  vi.clearAllMocks();
  vi.mocked(api.isAdminActing).mockReturnValue(false);
});

it('sends nothing of a form that is in the cloud already', async () => {
  useFormStore.setState({ forms: [row], storageMode: 'api' });
  expect(await useAppStore.getState().addFormToApp('a1', 'f1')).toBe(true);
  expect(sent()).toEqual([]);
  expect(api.addAppForm).toHaveBeenCalledWith('a1', 'f1', undefined);
});

it('sends nothing of another account’s form either, whatever this admin’s own storage is', async () => {
  vi.mocked(api.isAdminActing).mockReturnValue(true);
  useFormStore.setState({ forms: [row], storageMode: 'local' });
  await useAppStore.getState().addFormToApp('a1', 'f1');
  expect(sent()).toEqual([]);
});

it('takes a form kept on this device to the server, without questions it does not hold', async () => {
  const fields = [{ id: 'name', type: 'short_text', label: 'Name' }] as Form['fields'];
  useFormStore.setState({ forms: [row, { ...row, id: 'made-here', fields, fieldCount: undefined }], storageMode: 'local' });
  await useAppStore.getState().addFormToApp('a1', 'made-here');
  await useAppStore.getState().addFormToApp('a1', 'f1');
  expect(sent()[0]).toMatchObject({ id: 'made-here', fields });
  expect(sent()[1]).not.toHaveProperty('fields');
});

it('tells roles and forms that could not be read from an app that has none', async () => {
  vi.mocked(api.getAppRoles).mockResolvedValueOnce({ error: 'Service unavailable', status: 503 }).mockResolvedValueOnce({ data: { roles: [] } } as never);
  vi.mocked(api.getAppForms).mockResolvedValueOnce({ error: 'Service unavailable', status: 503 }).mockResolvedValueOnce({ data: { forms: [] } } as never);
  const { fetchRoles, fetchAppForms } = useAppStore.getState();
  expect([await fetchRoles('a1'), await fetchAppForms('a1')]).toEqual([null, null]);
  expect([await fetchRoles('a1'), await fetchAppForms('a1')]).toEqual([[], []]);
});
