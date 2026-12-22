// FL-SAVE-001 — truthful save state: a failed server sync is STICKY in saveErrors (per
// failed slice) until a later save of that slice succeeds; flushFormSaves() runs pending
// debounced saves, retries failures once, and reports honestly so publish/preview/retry
// callers can refuse to announce success the server never acknowledged.
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { Form } from '../types/form';

vi.mock('../lib/api', () => ({
  api: {
    isDemoMode: vi.fn(() => false),
    isAdminActing: vi.fn(() => false),
    setAdminActing: vi.fn(),
    updateForm: vi.fn(),
    getForms: vi.fn(async () => ({ data: { forms: [] } })),
  },
  isDemoLocalFormId: vi.fn(() => false),
}));
vi.mock('./toastStore', () => ({
  toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() },
}));

// E2EE sign-first path (blocker 2): saveFormPart dynamically imports formCrypto
// to sign field changes on published private forms. Default: not private.
const { getFormPrivacyMock, signSchemaMock, forgetFormKeysMock } = vi.hoisted(() => ({
  getFormPrivacyMock: vi.fn(async () => false),
  signSchemaMock: vi.fn(),
  forgetFormKeysMock: vi.fn(),
}));
vi.mock('../lib/crypto/formCrypto', () => ({
  getFormPrivacy: getFormPrivacyMock,
  signPrivateFormSchema: signSchemaMock,
  forgetFormKeys: forgetFormKeysMock,
}));

import { api } from '../lib/api';
import { clearAllDebounceTimers, flushFormSaves, markFormSaved, useFormStore } from './formStore';

const mockedUpdateForm = vi.mocked(api.updateForm);

const FORM_ID = 'form-save-test';

function seedForm(): Form {
  return {
    id: FORM_ID,
    title: 'Save test',
    description: '',
    status: 'draft',
    fields: [],
    settings: {} as Form['settings'],
    theme: {} as Form['theme'],
    createdAt: new Date().toISOString(),
    updatedAt: new Date().toISOString(),
  } as unknown as Form;
}

beforeEach(() => {
  clearAllDebounceTimers();
  mockedUpdateForm.mockReset();
  getFormPrivacyMock.mockReset().mockResolvedValue(false);
  signSchemaMock.mockReset();
  useFormStore.setState({
    forms: [seedForm()],
    storageMode: 'api',
    isInitialized: true,
    savingFormIds: {},
    saveErrors: {},
  });
});

describe('FL-SAVE-001 truthful save state', () => {
  it('a failed meta save is sticky in saveErrors and flushFormSaves reports ok:false', async () => {
    mockedUpdateForm.mockResolvedValue({ error: 'boom' } as never);

    await useFormStore.getState().updateForm(FORM_ID, { title: 'New title' });
    // updateForm resolves immediately (it only schedules the write) — the flush is
    // what actually runs it, and it must NOT claim success.
    const { ok } = await flushFormSaves(FORM_ID);

    expect(ok).toBe(false);
    expect(useFormStore.getState().saveErrors[FORM_ID]).toContain('meta');
  });

  it('a later successful save of the failed slice clears the sticky error', async () => {
    mockedUpdateForm.mockResolvedValue({ error: 'boom' } as never);
    await useFormStore.getState().updateForm(FORM_ID, { title: 'New title' });
    await flushFormSaves(FORM_ID);
    expect(useFormStore.getState().saveErrors[FORM_ID]).toEqual(['meta']);

    mockedUpdateForm.mockResolvedValue({ data: { form: seedForm() } } as never);
    const { ok } = await flushFormSaves(FORM_ID);

    expect(ok).toBe(true);
    expect(useFormStore.getState().saveErrors[FORM_ID]).toBeUndefined();
    // The Saving… counter must not be left stuck by the retry pass.
    expect(useFormStore.getState().savingFormIds[FORM_ID]).toBeUndefined();
  });

  it('tracks failures per slice: a theme failure does not blame meta', async () => {
    mockedUpdateForm.mockResolvedValue({ error: 'boom' } as never);
    useFormStore.getState().updateFormTheme(FORM_ID, { primaryColor: '#123456' });
    await flushFormSaves(FORM_ID);
    expect(useFormStore.getState().saveErrors[FORM_ID]).toEqual(['theme']);
  });

  it('a thrown network error is recorded the same as an error-valued response', async () => {
    mockedUpdateForm.mockRejectedValue(new Error('offline'));
    await useFormStore.getState().updateForm(FORM_ID, { title: 'Offline edit' });
    const { ok } = await flushFormSaves(FORM_ID);
    expect(ok).toBe(false);
    expect(useFormStore.getState().saveErrors[FORM_ID]).toContain('meta');
  });

  it('flushFormSaves with nothing pending and no errors is an ok no-op', async () => {
    const { ok } = await flushFormSaves(FORM_ID);
    expect(ok).toBe(true);
    expect(mockedUpdateForm).not.toHaveBeenCalled();
  });

  it('retryFormSaves retries ONLY the failed slices', async () => {
    mockedUpdateForm.mockResolvedValue({ error: 'boom' } as never);
    useFormStore.getState().updateFormTheme(FORM_ID, { primaryColor: '#123456' });
    await flushFormSaves(FORM_ID);
    mockedUpdateForm.mockClear();

    mockedUpdateForm.mockResolvedValue({ data: { form: seedForm() } } as never);
    const ok = await useFormStore.getState().retryFormSaves(FORM_ID);

    expect(ok).toBe(true);
    expect(mockedUpdateForm).toHaveBeenCalledTimes(1);
    expect(mockedUpdateForm.mock.calls[0][1]).toHaveProperty('theme');
  });

  it('setFormLocal mutates locally without scheduling a server write (publish rollback)', async () => {
    useFormStore.getState().setFormLocal(FORM_ID, { status: 'draft' });
    await flushFormSaves(FORM_ID);
    expect(mockedUpdateForm).not.toHaveBeenCalled();
    expect(useFormStore.getState().forms[0].status).toBe('draft');
  });

  it('deleting a form drops its sticky save errors', async () => {
    mockedUpdateForm.mockResolvedValue({ error: 'boom' } as never);
    await useFormStore.getState().updateForm(FORM_ID, { title: 'x' });
    await flushFormSaves(FORM_ID);
    expect(useFormStore.getState().saveErrors[FORM_ID]).toBeDefined();

    vi.mocked(api).deleteForm = vi.fn(async () => ({ data: { success: true } })) as never;
    await useFormStore.getState().deleteForm(FORM_ID);
    expect(useFormStore.getState().saveErrors[FORM_ID]).toBeUndefined();
  });

  it('offers to go on without a copy when the bin could not keep one, and only then', async () => {
    const { toast } = await import('./toastStore');
    const deleteForm = vi.fn(async (_id: string, opts?: { withoutCopy?: boolean }) => (opts?.withoutCopy
      ? { data: { success: true } }
      : { error: 'Nothing was deleted: a copy could not be saved to the recycle bin.', code: 'bin_unavailable' }));
    vi.mocked(api).deleteForm = deleteForm as never;

    await useFormStore.getState().deleteForm(FORM_ID);

    expect(useFormStore.getState().forms.map((f) => f.id)).toEqual([FORM_ID]);
    const offer = vi.mocked(toast.error).mock.lastCall?.[2];
    expect(offer?.action.label).toBe('Delete without a copy');
    expect(deleteForm).toHaveBeenCalledTimes(1);

    // Nothing goes for good on one click in a toast.
    const confirm = vi.fn(() => false);
    vi.stubGlobal('window', { confirm });
    offer?.action.onClick();
    expect(confirm).toHaveBeenCalledWith(expect.stringContaining('gone for good'));
    expect(deleteForm).toHaveBeenCalledTimes(1);

    confirm.mockReturnValue(true);
    offer?.action.onClick();
    vi.unstubAllGlobals();
    await vi.waitFor(() => expect(useFormStore.getState().forms).toEqual([]));
    expect(deleteForm).toHaveBeenLastCalledWith(FORM_ID, { withoutCopy: true });

    useFormStore.setState({ forms: [seedForm()] });
    vi.mocked(api).deleteForm = vi.fn(async () => ({ error: 'Not allowed', code: 'forbidden' })) as never;
    await useFormStore.getState().deleteForm(FORM_ID);
    expect(vi.mocked(toast.error).mock.lastCall?.[2]).toBeUndefined();
  });

  it('a published PRIVATE form signs field changes into the same save (encryptionSchema attached)', async () => {
    getFormPrivacyMock.mockResolvedValue(true);
    signSchemaMock.mockResolvedValue({
      encryptionSchema: {
        schema: { schemaJson: '[]', schemaHash: 'abc' },
        manifest: { signature: 'sig', signerKeyId: 'kid', expiresAt: null },
      },
      schemaVersion: 2,
    });
    useFormStore.setState({ forms: [{ ...seedForm(), status: 'published' }] });
    mockedUpdateForm.mockResolvedValue({ data: { form: seedForm() } } as never);

    useFormStore.getState().setFields(FORM_ID, [
      { id: 'f1', type: 'short_text', label: 'Name', required: false, properties: {}, order: 0 } as Form['fields'][number],
    ]);
    const { ok } = await flushFormSaves(FORM_ID);

    expect(ok).toBe(true);
    expect(signSchemaMock).toHaveBeenCalledWith(FORM_ID, expect.any(String));
    expect(forgetFormKeysMock).toHaveBeenCalledWith(FORM_ID);
    const payload = mockedUpdateForm.mock.calls.at(-1)?.[1] as Record<string, unknown>;
    expect(payload).toHaveProperty('fields');
    expect(payload).toHaveProperty('encryptionSchema');
  });

  it('a published private form whose schema cannot be signed (vault locked) FAILS the save loudly', async () => {
    getFormPrivacyMock.mockResolvedValue(true);
    signSchemaMock.mockRejectedValue(Object.assign(new Error('Unlock your vault first'), { code: 'vault_locked' }));
    useFormStore.setState({ forms: [{ ...seedForm(), status: 'published' }] });

    useFormStore.getState().setFields(FORM_ID, [
      { id: 'f1', type: 'short_text', label: 'Name', required: false, properties: {}, order: 0 } as Form['fields'][number],
    ]);
    const { ok } = await flushFormSaves(FORM_ID);

    expect(ok).toBe(false);
    expect(useFormStore.getState().saveErrors[FORM_ID]).toContain('fields');
    expect(mockedUpdateForm).not.toHaveBeenCalled();
  });
});

describe('what a save of the title, status, settings… sends', () => {
  const sent = () => mockedUpdateForm.mock.calls.map(([, data]) => data);
  const saved = { data: { form: seedForm() } } as never;

  it('is only what was changed here, so an old copy does not undo what another tab did', async () => {
    // This tab's copy is a draft with no script; the form has since been published with one.
    mockedUpdateForm.mockResolvedValue(saved);
    await useFormStore.getState().updateForm(FORM_ID, { title: 'Renamed' });
    await flushFormSaves(FORM_ID);
    expect(sent()).toEqual([{ title: 'Renamed' }]);
  });

  it('gathers the changes of one save, and starts empty for the next', async () => {
    mockedUpdateForm.mockResolvedValue(saved);
    await useFormStore.getState().updateForm(FORM_ID, { title: 'One' });
    await useFormStore.getState().updateForm(FORM_ID, { status: 'published', title: 'Two' });
    await flushFormSaves(FORM_ID);
    await useFormStore.getState().updateForm(FORM_ID, { logicScript: 'x = 1' });
    await flushFormSaves(FORM_ID);
    expect(sent()).toEqual([{ title: 'Two', status: 'published' }, { logicScript: 'x = 1' }]);
  });

  it('includes a change that was refused, in the retry and in the next save', async () => {
    mockedUpdateForm.mockResolvedValueOnce({ error: 'boom' } as never).mockResolvedValueOnce({ error: 'boom' } as never);
    await useFormStore.getState().updateForm(FORM_ID, { title: 'Kept' });
    await flushFormSaves(FORM_ID);

    mockedUpdateForm.mockReset().mockResolvedValue(saved);
    await useFormStore.getState().updateForm(FORM_ID, { status: 'published' });
    expect(await flushFormSaves(FORM_ID)).toEqual({ ok: true });
    expect(sent()).toEqual([{ title: 'Kept', status: 'published' }]);
  });

  it('does not take a later save that landed for the earlier one that failed', async () => {
    let refuse!: () => void;
    mockedUpdateForm.mockImplementationOnce(() => new Promise((resolve) => { refuse = () => resolve({ error: 'boom' } as never); }));
    await useFormStore.getState().updateForm(FORM_ID, { title: 'Slow' });
    const first = flushFormSaves(FORM_ID);
    await vi.waitFor(() => expect(refuse).toBeDefined());
    mockedUpdateForm.mockResolvedValue(saved);
    await useFormStore.getState().updateForm(FORM_ID, { status: 'published' });
    const second = flushFormSaves(FORM_ID);
    refuse();
    await Promise.all([first, second]);
    expect(Object.assign({}, ...sent().slice(1))).toEqual({ title: 'Slow', status: 'published' });
    expect(useFormStore.getState().saveErrors[FORM_ID]).toBeUndefined();
  });

  it('says null for an icon that was taken off, which leaving it out never told the server', async () => {
    mockedUpdateForm.mockResolvedValue(saved);
    await useFormStore.getState().updateForm(FORM_ID, { icon: undefined });
    await flushFormSaves(FORM_ID);
    expect(sent()).toEqual([{ icon: null }]);
  });

  it('keeps a refused name when the form is then opened', async () => {
    mockedUpdateForm.mockResolvedValue({ error: 'boom' } as never);
    await useFormStore.getState().updateForm(FORM_ID, { title: 'Refused' });
    await flushFormSaves(FORM_ID);
    vi.mocked(api).getForm = vi.fn(async () => ({ data: { form: { ...seedForm(), description: 'theirs' } } })) as never;

    await useFormStore.getState().loadFullForm(FORM_ID, { force: true });

    expect(useFormStore.getState().forms[0]).toMatchObject({ title: 'Refused', description: 'theirs' });
    mockedUpdateForm.mockReset().mockResolvedValue(saved);
    await flushFormSaves(FORM_ID);
    expect(sent()).toEqual([{ title: 'Refused' }]);
  });

  it('is nothing after one write that held it all, unless something was changed since', async () => {
    mockedUpdateForm.mockResolvedValue({ error: 'boom' } as never);
    await useFormStore.getState().updateForm(FORM_ID, { title: 'In the publish' });
    await flushFormSaves(FORM_ID);
    markFormSaved(FORM_ID);
    expect(useFormStore.getState().saveErrors[FORM_ID]).toBeUndefined();

    mockedUpdateForm.mockReset().mockResolvedValue(saved);
    await useFormStore.getState().updateForm(FORM_ID, { status: 'draft' });
    markFormSaved(FORM_ID);
    await flushFormSaves(FORM_ID);
    expect(sent()).toEqual([{ status: 'draft' }]);
  });
});
