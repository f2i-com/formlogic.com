// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { LinkedRecord } from '../../lib/api';
import { LinkedRecordInput } from './LinkedRecordInput';

const records = [
  { id: '1', display: 'Ann', fields: {}, submittedAt: '' },
  { id: '2', display: 'Bo', fields: {}, submittedAt: '' },
] as LinkedRecord[];
const lookup = vi.fn(async (_form: string, options: { ids?: string[] }) => (options.ids ? records.filter((r) => options.ids!.includes(r.id)) : records));
let container: HTMLDivElement;
let root: Root;

beforeEach(() => {
  (globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;
  container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);
  lookup.mockClear();
});

afterEach(async () => {
  await act(async () => root.unmount());
  container.remove();
});

const show = (value: unknown, allowMultiple: boolean, onChange = vi.fn()) =>
  act(async () => root.render(
    <LinkedRecordInput formId="jobs" targetFormId="clients" value={value} allowMultiple={allowMultiple} onChange={onChange} primaryColor="#123456" lookup={lookup} />,
  ));

// A record of a table keyed by whole numbers can hold its links as numbers.
it('opens a record whose link is a number', async () => {
  await show(2, false);
  expect(container.textContent).toContain('Bo');
  expect(lookup).toHaveBeenCalledWith('jobs', expect.objectContaining({ ids: ['2'] }));
});

it('takes one of several numbered links away and leaves the others as text', async () => {
  const onChange = vi.fn();
  await show([1, 2], true, onChange);
  expect(container.textContent).toContain('Ann');
  await act(async () => container.querySelector<HTMLButtonElement>('[aria-label="Remove selection"]')!.click());
  expect(onChange).toHaveBeenCalledWith(['2']);
});
