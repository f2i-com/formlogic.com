// @vitest-environment jsdom
// Several tabs opened together, in a browser that has not been told where the forms are kept. Each
// starts on this device's storage; the first to be ready moves the account to the cloud and saves
// that. The others were already loaded, and must not take the saved choice for one they have made.
import { afterEach, beforeEach, expect, it, vi } from 'vitest';

vi.mock('../lib/api', () => ({
  api: {
    isDemoMode: vi.fn(() => false), isAdminActing: vi.fn(() => false), setAdminActing: vi.fn(), isAuthenticated: vi.fn(() => true),
    getForm: vi.fn(), getForms: vi.fn(), updateForm: vi.fn(), createForm: vi.fn(), deleteForm: vi.fn(),
  },
}));
vi.mock('./toastStore', () => ({ toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() } }));

import { api } from '../lib/api';
import { setSessionOwner } from '../lib/sessionGeneration';
import { useFormStore } from './formStore';

const MODE = 'formlogic_storage_mode';
beforeEach(() => {
  localStorage.clear(); vi.clearAllMocks();
  vi.mocked(api.getForms).mockResolvedValue({ data: { forms: [{ id: 'cloud', title: 'In the cloud' }] } } as unknown as Awaited<ReturnType<typeof api.getForms>>);
  useFormStore.setState({ storageMode: 'local', forms: [], isInitialized: false, isLoading: false, error: null });
  setSessionOwner('member');
});
afterEach(() => setSessionOwner(null));

it('follows another tab of the account to the cloud', async () => {
  localStorage.setItem(MODE, 'api');
  await useFormStore.getState().initialize();
  expect(useFormStore.getState()).toMatchObject({ storageMode: 'api', isInitialized: true });
  expect(useFormStore.getState().forms.map(form => form.id)).toEqual(['cloud']);
});

it.each([['the member chose this device', 'local', 'member'], ['nobody has chosen', null, 'member'], ['nobody is signed in', 'api', null]])('stays on this device when %s', async (_name, saved, owner) => {
  if (saved) localStorage.setItem(MODE, saved);
  setSessionOwner(owner);
  await useFormStore.getState().initialize();
  expect(useFormStore.getState()).toMatchObject({ storageMode: 'local', isInitialized: true });
  expect(api.getForms).not.toHaveBeenCalled();
});
