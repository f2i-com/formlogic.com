// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { AppReport, AppRuntimeForm } from '../../types/app';
import { ReportBuilder } from './ReportBuilder';

vi.mock('./ReportResultView', () => ({ ReportResultView: () => null }));

const forms = [{
  formId: 'reviews', displayName: 'Reviews', settings: {},
  fields: [
    { id: 'name', type: 'short_text', label: 'Name' },
    { id: 'average', type: 'calculated', label: 'Average' },
  ],
}] as unknown as AppRuntimeForm[];
let container: HTMLDivElement;
let root: Root;

beforeEach(() => {
  (globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;
  container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);
});

afterEach(async () => {
  await act(async () => root.unmount());
  container.remove();
});

const options = (label: string) => [...document.querySelectorAll<HTMLOptionElement>(`select[aria-label="${label}"] option`)].map((o) => o.value);

it('averages a calculated field, and filters it as a number or as text', async () => {
  const report = {
    id: 'r', name: 'Scores', type: 'builder',
    spec: { formId: 'reviews', viz: 'kpi', measure: { fn: 'avg', field: 'average' }, filters: [{ field: 'average', op: 'ne', value: 'n/a' }] },
  } as unknown as AppReport;
  await act(async () => root.render(<ReportBuilder report={report} forms={forms} runReport={async () => null} onClose={vi.fn()} onSave={vi.fn()} />));

  expect(options('Measure field')).toContain('average');
  expect(options('Measure field')).not.toContain('name');
  const text = document.documentElement.innerHTML;
  expect(text).toContain('value="gt"');
  expect(text).toContain('value="contains"');
  expect([...document.querySelectorAll('input')].some((i) => i.value === 'n/a')).toBe(true);
});
