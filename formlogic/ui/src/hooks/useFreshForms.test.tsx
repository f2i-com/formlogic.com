// @vitest-environment jsdom
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';

const mode = vi.hoisted(() => ({ demo: false }));
vi.mock('../lib/api', () => ({ api: { isDemoMode: () => mode.demo, isAdminActing: () => false, getForms: async () => ({ data: { forms: [] } }) } }));

import { useFormStore } from '../stores/formStore';
import { useFreshForms } from './useFreshForms';

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;

const before = useFormStore.getState().refreshForms;
const refreshForms = vi.fn(async () => {});
beforeEach(() => {
  mode.demo = false;
  refreshForms.mockClear();
  useFormStore.setState({ refreshForms, isInitialized: true, isLoading: false });
});
afterEach(() => useFormStore.setState({ refreshForms: before }));

function Page() { useFreshForms(); return null; }
async function visit() {
  const root = createRoot(document.createElement('div'));
  await act(async () => root.render(<Page />));
  await act(async () => root.render(<Page />));
  await act(async () => root.unmount());
}

it('reads the list once on each visit', async () => {
  await visit();
  expect(refreshForms).toHaveBeenCalledTimes(1);
  await visit();
  expect(refreshForms).toHaveBeenCalledTimes(2);
});

it('adds nothing to a read that is under way', async () => {
  useFormStore.setState({ isLoading: true });
  await visit();
  useFormStore.setState({ isLoading: false, isInitialized: false });
  await visit();
  expect(refreshForms).not.toHaveBeenCalled();
});

it('takes the session’s first load as this visit’s read, until the list changes', async () => {
  useFormStore.setState({ storageMode: 'api', isInitialized: false });
  await useFormStore.getState().initialize();
  await visit();
  expect(refreshForms).not.toHaveBeenCalled();
  useFormStore.setState({ forms: [] });
  await visit();
  expect(refreshForms).toHaveBeenCalledTimes(1);
});

it('takes a load of a while ago for old', async () => {
  useFormStore.setState({ storageMode: 'api', isInitialized: false });
  await useFormStore.getState().initialize();
  const later = Date.now() + 6000;
  const clock = vi.spyOn(Date, 'now').mockReturnValue(later);
  await visit();
  clock.mockRestore();
  expect(refreshForms).toHaveBeenCalledTimes(1);
});

it('leaves the demo’s own copy of its forms alone', async () => {
  mode.demo = true;
  await visit();
  expect(refreshForms).not.toHaveBeenCalled();
});
