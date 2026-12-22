// A row of GET /forms has no questions. Whatever puts rows back into the store (a pack, an app's
// Manage forms page, a visit to Forms) must not cost a form an edit the server does not have, and
// nothing may ever send a row's empty list of questions as if someone had deleted them.
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { Form } from '../types/form';

vi.mock('../lib/api', () => ({
  api: {
    isDemoMode: vi.fn(() => false),
    isAdminActing: vi.fn(() => false),
    setAdminActing: vi.fn(),
    isAuthenticated: vi.fn(() => true),
    getForm: vi.fn(),
    getForms: vi.fn(),
    updateForm: vi.fn(),
    createForm: vi.fn(),
    deleteForm: vi.fn(),
  },
}));
vi.mock('./toastStore', () => ({
  toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() },
}));
vi.mock('../lib/crypto/formCrypto', () => ({
  getFormPrivacy: vi.fn(async () => false),
  signPrivateFormSchema: vi.fn(),
  forgetFormKeys: vi.fn(),
}));

import { api } from '../lib/api';
import { clearAllDebounceTimers, flushFormSaves, useFormStore } from './formStore';

const mocked = {
  getForm: vi.mocked(api.getForm),
  getForms: vi.mocked(api.getForms),
  updateForm: vi.mocked(api.updateForm),
  createForm: vi.mocked(api.createForm),
  deleteForm: vi.mocked(api.deleteForm),
};

const questions = ['name', 'amount', 'notes'].map((id, order) => (
  { id, type: 'short_text', label: id, required: false, order, properties: {} })) as Form['fields'];

function form(id: string, overrides: Partial<Form> = {}): Form {
  return {
    id, title: `Form ${id}`, description: '', status: 'published', fields: questions, fieldCount: 3, fieldsRevision: 'r1',
    settings: {}, theme: {}, responseCount: 0,
    createdAt: '2026-07-01 00:00:00', updatedAt: '2026-07-10 00:00:00',
    ...overrides,
  } as unknown as Form;
}
const row = (id: string, overrides: Partial<Form> = {}) => form(id, { fields: [], fieldsRevision: undefined, ...overrides });
const listAnswers = (...forms: Form[]) => mocked.getForms.mockResolvedValue({ data: { forms } } as never);
const store = () => useFormStore.getState();
const held = (id: string) => store().forms.find((f) => f.id === id);
/** Every list of questions that was sent to the server. */
const sentFields = () => mocked.updateForm.mock.calls.map(([, data]) => data).filter((data) => 'fields' in data).map((data) => data.fields);

beforeEach(() => {
  clearAllDebounceTimers();
  Object.values(mocked).forEach((m) => m.mockReset());
  mocked.getForm.mockImplementation(async (id: string) => ({ data: { form: form(id) } }) as never);
  useFormStore.setState({
    forms: [], storageMode: 'api', isInitialized: true, isLoading: false, error: null,
    activeFormId: null, savingFormIds: {}, saveErrors: {}, fieldHistory: {},
  });
});

describe('an edit of the questions that did not reach the server', () => {
  it('survives a refresh of the list, and a rename then sends it instead of an empty form', async () => {
    useFormStore.setState({ forms: [form('f1')] });
    mocked.updateForm.mockResolvedValue({ error: 'boom', status: 500 } as never);
    store().updateField('f1', 'name', { label: 'Your name' });
    await flushFormSaves('f1');
    expect(store().saveErrors.f1).toEqual(['fields']);

    // An app's Manage forms page asks for the list when it opens.
    listAnswers(row('f1'));
    await store().refreshForms();
    expect(held('f1')?.fields.map((f) => f.label)).toEqual(['Your name', 'amount', 'notes']);

    // Back in Forms, with the server answering again: the rename flushes everything still unsaved.
    mocked.updateForm.mockClear();
    mocked.updateForm.mockResolvedValue({ data: { form: form('f1') } } as never);
    await store().updateForm('f1', { title: 'Renamed' });
    expect(await flushFormSaves('f1')).toEqual({ ok: true });

    expect(sentFields().map((fields) => fields?.map((f) => f.label))).toEqual([['Your name', 'amount', 'notes']]);
    expect(store().saveErrors.f1).toBeUndefined();
  });

  it('survives a refresh that lands while its save is still waiting', async () => {
    useFormStore.setState({ forms: [form('f1')] });
    store().updateField('f1', 'name', { label: 'Your name' });
    listAnswers(row('f1', { responseCount: 7 }));

    await store().refreshForms();

    expect(held('f1')?.fields[0].label).toBe('Your name');
    // The count is the server's to say, whatever else is kept.
    expect(held('f1')?.responseCount).toBe(7);
  });
});

describe('a copy without its questions', () => {
  it('never sends them, reports the save as failed, and has the real ones for the next try', async () => {
    useFormStore.setState({ forms: [row('f1')], saveErrors: { f1: ['fields'] } });
    mocked.updateForm.mockResolvedValue({ data: { form: form('f1') } } as never);

    expect(await flushFormSaves('f1')).toEqual({ ok: false });
    expect(mocked.updateForm).not.toHaveBeenCalled();
    expect(store().saveErrors.f1).toEqual(['fields']);

    expect(await flushFormSaves('f1')).toEqual({ ok: true });
    expect(sentFields()).toEqual([questions]);
  });

  it('never sends them while the server cannot be reached either', async () => {
    useFormStore.setState({ forms: [row('f1')], saveErrors: { f1: ['fields'] } });
    mocked.getForm.mockResolvedValue({ error: 'down', status: 500 } as never);

    expect(await flushFormSaves('f1')).toEqual({ ok: false });
    expect(await flushFormSaves('f1')).toEqual({ ok: false });
    expect(mocked.updateForm).not.toHaveBeenCalled();
  });

  it('still saves a form whose last question was deleted on purpose', async () => {
    useFormStore.setState({ forms: [form('f1', { fields: [questions[0]], fieldCount: 1 })] });
    mocked.updateForm.mockResolvedValue({ data: { form: form('f1', { fields: [] }) } } as never);

    store().deleteField('f1', 'name');
    expect(await flushFormSaves('f1')).toEqual({ ok: true });

    expect(sentFields()).toEqual([[]]);
  });
});

describe('what happens here while the list is being read', () => {
  /** Runs `during` between the request for the list and its answer. */
  async function refreshWhile(during: () => unknown, ...forms: Form[]) {
    let answer!: () => void;
    mocked.getForms.mockImplementationOnce(() => new Promise((resolve) => { answer = () => resolve({ data: { forms } } as never); }));
    const reading = store().refreshForms();
    await vi.waitFor(() => expect(answer).toBeDefined());
    await during();
    answer();
    await reading;
  }

  it('leaves the form open in the builder with its questions', async () => {
    useFormStore.setState({ forms: [form('open'), form('other')] });
    await refreshWhile(() => store().setActiveForm('open'), row('open'), row('other'));
    expect(held('open')?.fields).toHaveLength(3);
    // Any other form becomes a row, and is read again when it is opened.
    expect(held('other')?.fields).toHaveLength(0);
  });

  it('keeps a form made meanwhile, and does not bring back one deleted meanwhile', async () => {
    useFormStore.setState({ forms: [form('old')] });
    const made = form('new', { fields: [], fieldCount: 0 });
    mocked.createForm.mockResolvedValue({ data: { form: made } } as never);
    mocked.deleteForm.mockResolvedValue({ data: { success: true } } as never);

    await refreshWhile(async () => {
      await store().createForm('New');
      await store().deleteForm('old');
    }, row('old'));

    expect(store().forms.map((f) => f.id)).toEqual(['new']);
  });

  it('keeps a name saved meanwhile over the older one in the list', async () => {
    useFormStore.setState({ forms: [row('f1')] });
    mocked.updateForm.mockResolvedValue({ data: { form: form('f1') } } as never);
    await refreshWhile(async () => {
      await store().updateForm('f1', { title: 'New name' });
      await flushFormSaves('f1');
    }, row('f1'));
    expect(held('f1')?.title).toBe('New name');
  });

  it('also keeps a change pending before a list read that arrives after the save', async () => {
    useFormStore.setState({ forms: [row('f1')] });
    mocked.updateForm.mockResolvedValue({ data: { form: form('f1') } } as never);
    await store().updateForm('f1', { title: 'Awaiting save' });
    await refreshWhile(() => flushFormSaves('f1'), row('f1'));
    expect(held('f1')?.title).toBe('Awaiting save');
  });

  it('keeps the last list and its edits when a later page fails to load', async () => {
    const firstPage = Array.from({ length: 200 }, (_, n) => row('page-' + n));
    useFormStore.setState({ forms: [...firstPage, row('last')] });
    await store().updateForm('last', { title: 'Keep me' });
    mocked.getForms.mockResolvedValueOnce({ data: { forms: firstPage } } as never)
      .mockResolvedValueOnce({ error: 'Second page unavailable' } as never);
    await store().refreshForms();
    expect(store().error).toBeTruthy();
    expect(held('last')?.title).toBe('Keep me');
    mocked.updateForm.mockResolvedValue({ data: { form: form('last') } } as never);
    await flushFormSaves('last');
    expect(mocked.updateForm).toHaveBeenCalledWith('last', { title: 'Keep me' });
  });

  it('leaves the forms alone when they moved to this device', async () => {
    useFormStore.setState({ forms: [form('f1')] });
    await refreshWhile(() => useFormStore.setState({ storageMode: 'local' }), row('f1'));
    expect(held('f1')?.fields).toHaveLength(3);
    expect(store().isLoading).toBe(false);
  });
});

it('keeps a rename when opening the form during its save, including the retry after a refusal', async () => {
  useFormStore.setState({ forms: [row('f1')] });
  let refuse!: () => void;
  mocked.updateForm.mockImplementationOnce(() => new Promise(resolve => {
    refuse = () => resolve({ error: 'Try again' } as never);
  })).mockResolvedValue({ data: { form: form('f1') } } as never);
  await store().updateForm('f1', { title: 'Keep me' });
  const saving = flushFormSaves('f1');
  await vi.waitFor(() => expect(refuse).toBeDefined());
  await store().loadFullForm('f1');
  refuse();
  expect(await saving).toEqual({ ok: true });
  expect(held('f1')).toMatchObject({ title: 'Keep me', fields: questions });
  expect(mocked.updateForm).toHaveBeenNthCalledWith(2, 'f1', { title: 'Keep me' });
});

it('a simultaneous flush waits for the first save before reporting success', async () => {
  useFormStore.setState({ forms: [row('f1')] });
  let refuse!: () => void;
  mocked.updateForm.mockImplementationOnce(() => new Promise(resolve => {
    refuse = () => resolve({ error: 'Offline' } as never);
  })).mockResolvedValue({ error: 'Still offline' } as never);
  await store().updateForm('f1', { title: 'Pending' });
  const first = flushFormSaves('f1');
  await vi.waitFor(() => expect(refuse).toBeDefined());
  const second = flushFormSaves('f1');
  refuse();
  expect(await Promise.all([first, second])).toEqual([{ ok: false }, { ok: false }]);
});

it('drops a form deleted somewhere else, and takes what else changed there', async () => {
  useFormStore.setState({ forms: [row('gone'), row('f1')] });
  listAnswers(row('f1', { title: 'Renamed there', responseCount: 4 }));
  await store().refreshForms();
  expect(store().forms.map((f) => [f.id, f.title, f.responseCount])).toEqual([['f1', 'Renamed there', 4]]);
});
