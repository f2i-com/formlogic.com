// @vitest-environment jsdom
// Typing 1.05 into a record's number field: on the way there "1.0" is the number 1, and writing
// that back into the box took the ".0" out from under the cursor, so 1.05 came out as 15.
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';

vi.mock('../../lib/api', () => ({
  api: {
    isAdminActing: () => false,
    isDemoMode: () => false,
    getAppResponseById: vi.fn(async () => ({ data: { response: { id: 'r1', answers: { price: 7, stars: 3 }, submittedAt: '2026-12-01 00:00:00' } } })),
  },
}));
vi.mock('./RelatedRecordsPanel', () => ({ RelatedRecordsPanel: () => null }));

import { useAppRuntimeStore } from '../../stores/appRuntimeStore';
import { AppResponseDetail } from './AppResponseDetail';

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;

const before = useAppRuntimeStore.getState();
const updateResponse = vi.fn(async () => true);
let root: Root;
let host: HTMLElement;

beforeEach(async () => {
  useAppRuntimeStore.setState({
    config: {
      app: { id: 'a1', name: 'Shop', slug: 'shop' },
      forms: [{ formId: 'f1', displayName: 'Prices', fields: [
        { id: 'price', label: 'Price', type: 'number' }, { id: 'stars', label: 'Stars', type: 'rating' },
      ] }],
    },
    canEdit: () => true, canDelete: () => false, canViewOwn: () => true, canViewAll: () => true, updateResponse,
  } as never);
  host = document.createElement('div');
  document.body.appendChild(host);
  root = createRoot(host);
  await act(async () => root.render(
    <MemoryRouter initialEntries={['/app/shop/form/f1/responses/r1?edit=1']}>
      <Routes><Route path="/app/:appSlug/form/:formId/responses/:responseId" element={<AppResponseDetail />} /></Routes>
    </MemoryRouter>,
  ));
  await act(async () => { await new Promise((resolve) => setTimeout(resolve, 0)); });
});
afterEach(async () => {
  await act(async () => root.unmount());
  host.remove();
  useAppRuntimeStore.setState(before, true);
});

const inputs = () => host.querySelectorAll<HTMLInputElement>('input[type="number"]');
const type = (input: HTMLInputElement, text: string) => act(async () => {
  Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!.call(input, text);
  input.dispatchEvent(new Event('input', { bubbles: true }));
});

it('keeps every keystroke of a decimal, and saves it as a number', async () => {
  expect([...inputs()].map((input) => input.value)).toEqual(['7', '3']);
  for (const text of ['1', '1.0', '1.05']) {
    await type(inputs()[0], text);
    expect(inputs()[0].value).toBe(text);
  }
  const save = [...host.querySelectorAll('button')].find((b) => /save/i.test(b.textContent ?? ''))!;
  await act(async () => save.click());
  expect(JSON.stringify(updateResponse.mock.calls[0])).toContain('"price":1.05');
});
