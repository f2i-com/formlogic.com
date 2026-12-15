import { describe, expect, it } from 'vitest';
import type { FormField } from '../../types/form';
import { answerError, firstInvalidAnswer } from './answerValidation';

const field = (type: FormField['type'], id = 'answer'): FormField =>
  ({ id, type, label: 'Question', required: true, order: 0, properties: {} });

describe('validation in preview and on a published form', () => {
  it('distinguishes empty answers from valid zero and false answers', () => {
    expect(answerError(field('short_text'), '  ', true)).toBe('This field is required');
    expect(answerError(field('signature'), 'typed:  ', true)).toBe('This field is required');
    expect(answerError(field('checkboxes'), [], true)).toBe('This field is required');
    expect(answerError(field('number'), 0, true)).toBeUndefined();
    expect(answerError(field('multiple_choice'), false, true)).toBeUndefined();
    expect(answerError(field('email'), '', false)).toBeUndefined();
  });

  it('returns the first skipped conditional question on a final submit, ignoring layout', () => {
    const fields = [field('section', 'person'), field('email', 'mail'), field('short_text', 'name')];
    const required = (f: FormField) => f.id !== 'name';
    expect(firstInvalidAnswer(fields, { name: 'Ada' }, required)).toEqual({ id: 'mail', message: 'This field is required' });
    expect(firstInvalidAnswer(fields, { mail: 'ada' }, required)?.message).toMatch(/valid email/);
    expect(firstInvalidAnswer(fields, { mail: 'ada@example.test' }, required)).toBeUndefined();
  });

  it('applies decimal steps from the minimum and checks both boundaries', () => {
    const seats = { ...field('number'), properties: { min: 0.1, max: 3, step: 0.2 } };
    expect(answerError(seats, 0, true)).toMatch(/Minimum/);
    expect(answerError(seats, 0.3, true)).toBeUndefined();
    expect(answerError(seats, 0.4, true)).toMatch(/multiple/);
    expect(answerError(seats, 4, true)).toMatch(/Maximum/);
  });

  it('respects custom error messages and ignores malformed regular expressions', () => {
    const code = field('short_text');
    code.validation = [{ id: 'letters', type: 'pattern', value: '^[A-Z]+$', message: 'Use capital letters' }];
    expect(answerError(code, 'abc', true)).toBe('Use capital letters');
    code.validation[0].value = '[';
    expect(answerError(code, 'abc', true)).toBeUndefined();
  });
});
