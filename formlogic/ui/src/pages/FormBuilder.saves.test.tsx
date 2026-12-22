// @vitest-environment jsdom
// The builder says a thing was saved when the server said so; a form can be taken offline where it
// was published; a form that does not open says so where the link led; and nothing selected in one
// form stays selected in the next.
import { act, useEffect } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter, Route, Routes, useLocation, useNavigate, type NavigateFunction } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi, type MockInstance } from 'vitest';

vi.mock('../components/builder', () => ({
  ScriptEditor: ({ isOpen, onSave }: { isOpen: boolean; onSave: (script: string) => void }) => (isOpen
    ? <button type="button" onClick={() => onSave('ctx.db.addTag("vip");')}>save script</button> : null),
  SortableFieldCard: ({ field: { id }, onDelete }: { field: { id: string }; onDelete: (id: string) => void }) => (
    <button type="button" onClick={() => onDelete(id)}>delete {id}</button>),
  FieldPalette: () => null, FieldSettingsPanel: () => null,
  FormFlowsPanel: () => null, useFormPreview: () => ({ openPreview: () => undefined, previewChooser: null }),
}));
vi.mock('../components/builder/EmbedModal', () => ({ EmbedModal: () => null }));
vi.mock('../components/chat/SiteChatWidget', () => ({ SiteChatWidget: () => null }));
vi.mock('../components/custom-screen/ScreenModal', () => ({ ScreenModal: () => null }));
vi.mock('../components/studio/SoftnExportPanel', () => ({ SoftnExportPanel: () => null }));
vi.mock('../lib/crypto/formCrypto', () => ({ getFormPrivacy: async () => false }));

import { api } from '../lib/api';
import { clearAllDebounceTimers, useFormStore } from '../stores/formStore';
import { useToastStore } from '../stores/toastStore';
import type { Form, FormField } from '../types/form';
import FormBuilder from './FormBuilder';

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;

const field = (id: string) => ({ id, type: 'short_text', label: `The ${id}`, required: false, properties: {}, order: 0 }) as unknown as FormField;
const form = (id: string, more: Partial<Form> = {}) => ({
  id, title: `Form ${id}`, fields: [field('name')], _fieldsLoaded: true, settings: {}, theme: {}, status: 'draft', responseCount: 0, ...more,
}) as unknown as Form;

let root: Root;
let host: HTMLElement;
let at = '';
let go: NavigateFunction;
let update: MockInstance<typeof api.updateForm>;
const Where = () => {
  const { pathname } = useLocation();
  const navigate = useNavigate();
  useEffect(() => { at = pathname; go = navigate; });
  return null;
};

beforeEach(() => {
  clearAllDebounceTimers();
  window.matchMedia = vi.fn().mockReturnValue({ matches: false, addListener: vi.fn(), removeListener: vi.fn(), addEventListener: vi.fn(), removeEventListener: vi.fn() });
  vi.spyOn(api, 'listFormFlowBindings').mockResolvedValue({ data: { bindings: [] } } as never);
  vi.spyOn(api, 'getFormAppContexts').mockResolvedValue({ data: { contexts: [] } } as never);
  vi.spyOn(api, 'getForm').mockImplementation(async (id) => {
    const held = useFormStore.getState().forms.find((each) => each.id === id);
    return (held ? { data: { form: held } } : { error: 'Form not found', status: 404 }) as never;
  });
  update = vi.spyOn(api, 'updateForm').mockImplementation(async (id, body) => ({ data: { form: { id, ...body } } }) as never);
  useToastStore.setState({ toasts: [] });
  host = document.createElement('div');
  document.body.appendChild(host);
  root = createRoot(host);
});
afterEach(async () => {
  await act(async () => root.unmount());
  host.remove();
  clearAllDebounceTimers();
  useFormStore.setState({ forms: [], storageMode: 'local', saveErrors: {}, savingFormIds: {} });
  vi.restoreAllMocks();
});

const settle = () => act(async () => { await new Promise((resolve) => setTimeout(resolve, 20)); });
async function open(...forms: Form[]) {
  useFormStore.setState({ forms, storageMode: 'api', isInitialized: true, isLoading: false, savingFormIds: {}, saveErrors: {}, selectedFieldId: null, activeFormId: null });
  await act(async () => root.render(
    <MemoryRouter initialEntries={['/builder/f1']}><Where />
      <Routes><Route path="/builder/:formId" element={<FormBuilder />} /><Route path="*" element={null} /></Routes>
    </MemoryRouter>,
  ));
  await settle();
}
const button = (label: string, within: ParentNode = document) => [...within.querySelectorAll('button')].find((b) =>
  b.getAttribute('aria-label') === label || b.textContent?.trim() === label);
async function click(target: HTMLElement | undefined) {
  expect(target).toBeDefined();
  await act(async () => target!.click());
  await settle();
}
const toasts = () => useToastStore.getState().toasts.map((toast) => `${toast.type}: ${toast.title}`);
const fail = () => update.mockResolvedValue({ error: 'Service unavailable', status: 503 } as never);
const status = () => useFormStore.getState().forms[0].status;

describe('saving the script', () => {
  const save = async () => {
    await click([...document.querySelectorAll('button')].find((b) => /script|logic/i.test(b.getAttribute('aria-label') ?? '')));
    await click(button('save script'));
  };

  it('says so once the server has it', async () => {
    await open(form('f1'));
    await save();
    expect(update).toHaveBeenCalledWith('f1', { logicScript: 'ctx.db.addTag("vip");' });
    expect(toasts()).toEqual(['success: Script saved']);
  });

  it('does not say so when the server refused it', async () => {
    await open(form('f1'));
    fail();
    await save();
    expect(toasts()).not.toContain('success: Script saved');
    expect(toasts().some((toast) => toast.startsWith('error:'))).toBe(true);
  });
});

describe('taking a form offline', () => {
  const unpublish = async () => {
    await click(button('More options'));
    await click(button('Unpublish', document.querySelector('[role="menu"]')!));
    expect(document.querySelector('[role="dialog"]')?.textContent).toContain('Take this form offline?');
    expect(update).not.toHaveBeenCalled();
    await click(button('Unpublish', document.querySelector('[role="dialog"]')!));
  };

  it('is offered for a published form only', async () => {
    await open(form('f1'));
    await click(button('More options'));
    expect(button('Unpublish')).toBeUndefined();
  });

  it('asks, and then sends the status and nothing else', async () => {
    await open(form('f1', { status: 'published' }));
    await unpublish();
    expect(update).toHaveBeenCalledTimes(1);
    expect(update).toHaveBeenCalledWith('f1', { status: 'draft' });
    expect(status()).toBe('draft');
    expect(toasts()).toEqual(['success: Form unpublished']);
  });

  it('goes on saying Published when the server still serves it', async () => {
    await open(form('f1', { status: 'published' }));
    fail();
    await unpublish();
    expect(status()).toBe('published');
    expect(toasts()).toContain('error: Still published');
    expect(toasts()).not.toContain('success: Form unpublished');
  });
});

describe('a form that does not open', () => {
  it('says so there, and opens it when another try works', async () => {
    await open();
    expect(at).toBe('/builder/f1');
    expect(host.textContent).toContain('This form could not be opened');
    vi.mocked(api.getForm).mockResolvedValue({ data: { form: form('f1') } } as never);
    await click(button('Try again'));
    expect(host.querySelector<HTMLInputElement>('input[aria-label="Form title"]')?.value).toBe('Form f1');
  });

  it('leads to Forms', async () => {
    await open();
    await click(button('Go to Forms'));
    expect(at).toBe('/forms');
  });
});

describe('the selected field', () => {
  it('is let go on opening another form, which may have a field of the same id', async () => {
    await open(form('f1'), form('f2', { fields: [field('other'), field('name')] }));
    await act(async () => useFormStore.getState().setSelectedField('name'));
    await act(async () => { go('/builder/f2'); });
    expect(useFormStore.getState().selectedFieldId).not.toBe('name');
    expect(useFormStore.getState().activeFormId).toBe('f2');
    await act(async () => { go('/forms'); });
    expect(useFormStore.getState()).toMatchObject({ activeFormId: null, selectedFieldId: null });
  });
});

it('does not call deleting a field final, since Undo brings back what went with it', async () => {
  const total = { ...field('total'), conditionalLogic: { enabled: true, conditions: [{ fieldId: 'name', operator: 'equals', value: 'x' }] } } as unknown as FormField;
  await open(form('f1', { fields: [field('name'), total] }));
  const before = useFormStore.getState().forms[0].fields;
  await click(button('delete name'));
  const dialog = [...document.querySelectorAll('[role="dialog"]')].find((each) => each.textContent?.includes('The name'))!;
  expect(dialog.textContent).toContain('Undo brings everything back.');
  await click([...dialog.querySelectorAll('button')].find((b) => /delete/i.test(b.textContent ?? '')));
  expect(useFormStore.getState().forms[0].fields.map((each) => each.id)).toEqual(['total']);
  await act(async () => useFormStore.getState().undoFields('f1'));
  expect(useFormStore.getState().forms[0].fields).toEqual(before);
});
