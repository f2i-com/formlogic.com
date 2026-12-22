// @vitest-environment jsdom
import { act, useEffect, useState } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { FormField } from '../../types/form';
import { renderEditField } from './renderEditField';
import { answersChanged } from './answerChanges';

vi.mock('../../lib/api', () => ({ api: { lookupOwnedRecords: vi.fn(async () => ({ data: { records: [] } })) } }));

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;

let root: Root;
let host: HTMLElement;
let value: unknown;
beforeEach(() => {
  host = document.createElement('div');
  document.body.appendChild(host);
  root = createRoot(host);
});
afterEach(() => { act(() => root.unmount()); host.remove(); });

const field = (type: FormField['type'], properties: object = {}) => ({ id: 'f', type, label: 'Amount', required: false, properties, order: 0 }) as unknown as FormField;
function Editor({ of, start, inputId }: { of: FormField; start: unknown; inputId?: string }) {
  const [held, setHeld] = useState(start);
  useEffect(() => { value = held; });
  return <><span id="amount-label">Amount</span>{renderEditField(of, held, setHeld, { formId: 'form', inputId })}</>;
}
const show = (of: FormField, start: unknown, inputId?: string) => act(async () => root.render(<Editor of={of} start={start} inputId={inputId} />));
/** One keystroke leaves this text in the box. */
const type = (text: string) => act(async () => {
  const input = host.querySelector('input')!;
  Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!.call(input, text);
  input.dispatchEvent(new Event('input', { bubbles: true }));
});

describe('editing a number answer', () => {
  it('takes 1.05, though 1.0 on the way there is only 1', async () => {
    await show(field('number'), 7);
    for (const text of ['1', '1.0', '1.05']) {
      await type(text);
      expect(host.querySelector('input')!.value).toBe(text);
    }
    expect(value).toBe(1.05);
  });

  it('empties to no answer', async () => {
    await show(field('number'), 7);
    await type('');
    expect(value).toBeNull();
    expect(host.querySelector('input')!.value).toBe('');
  });
});

describe('what an edited field is called', () => {
  it.each<[FormField['type'], object]>([
    ['short_text', {}], ['long_text', {}], ['number', {}], ['date', {}], ['time', {}], ['datetime', {}],
    ['dropdown', { options: [] }], ['calculated', {}], ['address' as FormField['type'], {}],
  ])('names a %s by its label', async (kind, properties) => {
    await show(field(kind, properties), '', 'amount');
    const control = host.querySelector('input, textarea, select')!;
    expect(control.id).toBe('amount');
    expect(control.getAttribute('aria-labelledby')).toBe('amount-label');
  });

  it.each<[FormField['type'], object]>([
    ['checkboxes', { options: [{ id: 'a', label: 'A', value: 'a' }] }], ['linked_record', { targetFormId: 'other' }],
  ])('names the group of a %s', async (kind, properties) => {
    await show(field(kind, properties), undefined, 'amount');
    expect(host.querySelector('[role="group"]')?.getAttribute('aria-labelledby')).toBe('amount-label');
  });
});

describe('answersChanged', () => {
  it.each<[string, unknown, Record<string, unknown>, boolean]>([
    ['nothing', { a: 1, b: ['x'] }, { a: 1, b: ['x'] }, false],
    ['a box emptied that never had an answer', {}, { a: '', b: [], c: null }, false],
    ['another value', { a: 1 }, { a: 2 }, true],
    ['an answer taken out', { a: 'x' }, { a: '' }, true],
    ['an answer added', {}, { a: 0 }, true],
    ['another choice in a list', { a: ['x'] }, { a: ['x', 'y'] }, true],
    ['a record with no readable answers', 'ciphertext', {}, false],
  ])('%s', (_name, saved, edited, changed) => expect(answersChanged(saved, edited)).toBe(changed));
});
