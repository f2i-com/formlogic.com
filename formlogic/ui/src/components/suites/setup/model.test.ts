import { describe, expect, it } from 'vitest';
import type { Field } from './client';
import { setupKind } from './entry';
import { answers, day, validForm, validReference } from './model';

const permissions: Record<string, string> = {
  C026: 'time.site', C356: 'time.production', C388: 'time.care', C389: 'time.interpreter', C402: 'time.apprentice',
  C088: 'custody.key', C285: 'custody.uniform', C434: 'custody.accessory', C444: 'custody.starter',
  C218: 'learning.signoff', C220: 'learning.course', C282: 'induction.task',
  C442: 'requirements.read', C447: 'vacancy.request',
  C145: 'transfer.horse', C165: 'transfer.seal', C036: 'finance.cleaning', C127: 'finance.options',
  C168: 'finance.standby', C440: 'finance.expense',
  C075: 'confirmedRelease', C176: 'confirmedRelease', C253: 'confirmedRelease', C260: 'confirmedRelease', C281: 'confirmedRelease',
};
describe('setup eligibility', () => {
  it.each(Object.entries(permissions))('requires exact scope and active installation for %s', (id, requires) => {
    const route = { id, requires, state: 'draft', ready: true, setupEnabled: true, sourceId: 'a', destinationId: 'b' };
    expect(setupKind('active', route)).toBe(requires === 'confirmedRelease' ? 'authority' : id === 'C442' ? 'lookup' : 'review');
    expect(setupKind('paused', route)).toBeUndefined();
    expect(setupKind('active', { ...route, setupEnabled: false })).toBeUndefined();
    expect(setupKind('active', { ...route, ready: undefined })).toBeUndefined();
    expect(setupKind('active', { ...route, state: 'blocked' })).toBeUndefined();
    expect(setupKind('active', { ...route, requires: 'confirmedPrivate' })).toBeUndefined();
    expect(setupKind('active', { ...route, sourceId: undefined })).toBeUndefined();
  });
});

describe('typed evidence', () => {
  it('keeps UTC instants independent of the browser clock and validates dates and integer bounds', () => {
    const fields: Field[] = [
      { key: 'instant', type: 'instant', label: 'Time' }, { key: 'offset', type: 'integer', label: 'Offset', min: -720, max: 840 },
    ];
    const draft = { instant: '2028-03-26T02:01', offset: '-720', secret: 'discard this' };
    expect(answers(fields, draft)).toEqual({ instant: '2028-03-26T02:01:00Z', offset: -720 });
    for (const offset of ['1.5', '841', '-721', '1e2', '']) expect(() => answers(fields, { ...draft, offset })).toThrow();
    expect(day('2028-02-29')).toBe(true);
    expect(day('2027-02-29')).toBe(false);
    expect(() => answers(fields, { ...draft, instant: '2027-02-29T10:00' })).toThrow();
  });
  it('validates every nested row against its own field definition', () => {
    const fields: Field[] = [{ key: 'lines', type: 'list', label: 'Lines', children: [
      { key: 'option', label: 'Option', type: 'select', options: [{ id: 'a', label: 'A' }, { id: 'b', label: 'B' }] },
      { key: 'quantity', label: 'Count', type: 'integer', min: 1 },
    ] }];
    expect(answers(fields, { lines: [{ option: 'b', quantity: '3' }, { option: 'a', quantity: '15' }] }))
      .toEqual({ lines: [{ option: 'b', quantity: 3 }, { option: 'a', quantity: 15 }] });
    expect(() => answers(fields, { lines: [{ option: 'x', quantity: '1' }] })).toThrow();
    expect(() => answers(fields, { lines: [] })).toThrow();
  });
  it('only accepts explicitly confirmed empty lists or sorted unique current members', () => {
    const fields: Field[] = [{ key: 'members', type: 'list', label: 'Members', min: 0, options: [
      { id: 'B', label: 'Team B' }, { id: 'A', label: 'Team A' },
    ] }];
    expect(answers(fields, { members: ['B', 'A'] })).toEqual({ members: ['A', 'B'] });
    expect(answers(fields, { members: [] })).toEqual({ members: [] });
    expect(() => answers(fields, {})).toThrow();
    expect(() => answers(fields, { members: ['A', 'A'] })).toThrow();
    expect(() => answers(fields, { members: ['C'] })).toThrow();
  });
  it('rejects unsupported form schemas and incorrect evidence alphabets', () => {
    const field: Field = { key: 'review', label: 'Review', type: 'text' };
    expect(validForm({ revision: 'one', summary: [], fields: [field, field] })).toBe(false);
    expect(validForm({ revision: 'one', summary: [], fields: [{ ...field, key: 'constructor' }] })).toBe(false);
    expect(validReference('DOC-1/A', true)).toBe(true);
    expect(validReference('DOC-1/A', false)).toBe(false);
    expect(validReference('Sensitive notes', true)).toBe(false);
  });
});
