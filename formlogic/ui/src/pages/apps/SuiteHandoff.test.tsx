// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { bumpSessionGeneration } from '../../lib/sessionGeneration';
import SuiteHandoff from './SuiteHandoff';

const { post, account } = vi.hoisted(() => ({
  post: vi.fn(), account: { user: { id: 'reviewer', isDemo: false }, storageMode: 'api' },
}));
vi.mock('../../lib/api', () => ({ api: { suiteHandoff: post } }));
vi.mock('../../stores/authStore', () => ({ useAuthStore: (select: (s: unknown) => unknown) => select(account) }));
vi.mock('../../stores/formStore', () => ({ useFormStore: (select: (s: unknown) => unknown) => select(account) }));

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;
const id = 'a'.repeat(32);
const digest = 'b'.repeat(64);
const confirm = 'c'.repeat(64);
const reference = 'd'.repeat(64);
const finance = { route: 'C127', purpose: 'Review variation', status: 'pending', confirm, digest, fields: [],
  evidence: 'INV-01', period: '2026-10-31' };
const amounts = { build_ref: reference, option_ref: reference, amount_minor: 4750, currency: 'AUD' };
const task = { route: 'C282', purpose: 'Add induction follow-up', status: 'pending', confirm, digest,
  fields: { starter_ref: reference, action_ref: reference, due_date: '2026-11-01' } };
const box = document.createElement('div');
let root: Root;
function button(label: string) {
  return [...box.querySelectorAll('button')].find(el => el.textContent === label)!;
}
async function click(label: string) {
  await act(async () => button(label).click());
}
async function open(key = id) {
  await act(async () => root.render(<MemoryRouter initialEntries={['/suite-handoffs/' + key]}>
    <Routes><Route path="/suite-handoffs/:id" element={<SuiteHandoff />} /></Routes>
  </MemoryRouter>));
}
beforeEach(() => {
  root = createRoot(box);
  account.user.isDemo = false;
  account.storageMode = 'api';
  post.mockReset();
});
afterEach(() => act(() => root.unmount()));

describe('private recipient handoff', () => {
  it('opens via inspect and records an independent financial review only after manual confirmation', async () => {
    post.mockResolvedValueOnce({ data: finance }).mockResolvedValueOnce({ data: {
      route: finance.route, purpose: finance.purpose, status: 'reviewed', digest, fields: amounts,
    } });
    await open();
    expect(post).toHaveBeenCalledWith({ operation: 'inspect', id });
    expect(box.textContent).toContain(finance.evidence);
    expect(box.textContent).toContain(finance.period);
    expect(box.textContent).toContain(digest);
    expect(box.textContent).not.toContain(confirm);
    expect(button('Record review').disabled).toBe(true);
    await act(async () => box.querySelector('input')!.click());
    await act(async () => { button('Record review').click(); button('Record review').click(); });
    expect(post).toHaveBeenCalledTimes(2);
    expect(post).toHaveBeenLastCalledWith({ operation: 'reviewed', id, manual: true, confirm });
    expect(box.textContent).toContain('Review recorded');
    expect(box.textContent).toContain('4750');
    expect(box.textContent).not.toContain(finance.evidence);
    expect(box.querySelector('button')).toBeNull();
  });

  it('requires a separate decline action and clears all previously visible details', async () => {
    post.mockResolvedValueOnce({ data: task }).mockResolvedValueOnce({ data: {
      route: task.route, purpose: task.purpose, status: 'rejected', fields: [], digest,
    } });
    await open();
    expect(box.textContent).toContain(reference);
    await click('Decline');
    await click('Cancel');
    expect(post).toHaveBeenCalledTimes(1);
    await click('Decline');
    await click('Confirm decline');
    expect(post).toHaveBeenLastCalledWith({ operation: 'rejected', id, manual: true, confirm });
    expect(box.textContent).toContain('Declined');
    expect(box.textContent).not.toContain(reference);
    expect(box.querySelector('button')).toBeNull();
  });

  it('renders the protected role lookup without a decision action', async () => {
    post.mockResolvedValueOnce({ data: { status: 'lookup', route: 'C442', purpose: 'Role requirements',
      fields: { role_ref: reference, skill_ref: reference } } });
    await open();
    expect(post).toHaveBeenCalledWith({ id, operation: 'inspect' });
    expect(box.textContent).toContain('Read only');
    expect(box.textContent).toContain('Skill reference');
    expect(box.querySelector('button,input')).toBeNull();
  });

  it('clears failed decisions, hides private errors and never retries the decision', async () => {
    post.mockResolvedValueOnce({ data: task }).mockResolvedValueOnce({ error: 'sensitive', status: 409 })
      .mockResolvedValueOnce({ data: task });
    await open();
    await act(async () => box.querySelector('input')!.click());
    await click('Record review');
    expect(box.textContent).toContain('unavailable');
    expect(box.textContent).not.toContain('sensitive');
    expect(box.textContent).not.toContain(reference);
    await click('Check again');
    expect(post).toHaveBeenLastCalledWith({ id, operation: 'inspect' });
    expect(button('Record review').disabled).toBe(true);
  });

  it('drops late results on account change', async () => {
    let finish!: (value: unknown) => void;
    post.mockReturnValueOnce(new Promise(resolve => { finish = resolve; })).mockResolvedValueOnce({ status: 403, error: 'private' });
    await open();
    await act(async () => bumpSessionGeneration());
    await act(async () => finish({ data: task }));
    expect(box.textContent).toContain('unavailable');
    expect(box.textContent).not.toContain(reference);
  });

  it.each([
    { ...finance, fields: amounts },
    { ...task, fields: { ...task.fields, person: 'sensitive' } },
    { ...task, confirm: undefined },
    { route: 'C442', purpose: 'Role requirements', status: 'lookup', digest, fields: { role_ref: reference, skill_ref: reference } },
    { ...task, status: 'lookup', confirm: undefined },
    { ...task, fields: { ...task.fields, starter_ref: 'sensitive' } },
    { ...task, route: 'C999' },
  ])('fails closed for a mismatched scope or partial response %#', async data => {
    post.mockResolvedValueOnce({ data });
    await open();
    expect(box.textContent).toContain('unavailable');
    expect(box.textContent).not.toContain('sensitive');
    expect(box.textContent).not.toContain('4750');
    expect(box.querySelector('input')).toBeNull();
  });

  it.each(['demo', 'local', 'malformed'])('avoids API calls in %s context', async reason => {
    account.user.isDemo = reason === 'demo';
    account.storageMode = reason === 'local' ? 'local' : 'api';
    await open(reason === 'malformed' ? 'invalid' : id);
    expect(post).not.toHaveBeenCalled();
  });
});
