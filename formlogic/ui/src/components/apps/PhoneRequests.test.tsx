// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { PhoneRequests } from './PhoneRequests';

const api = vi.hoisted(() => ({ getAppForms: vi.fn(), getAppResponses: vi.fn() }));
vi.mock('../../lib/api', () => ({ api }));
vi.mock('./WalkRequests', () => ({
  WalkRequests: ({ appointments, pendingKey }: { appointments: string; pendingKey: string }) =>
    <div data-form={appointments}>{pendingKey?.includes('10:30') ? 'Updated request' : 'Open request'}</div>,
}));
vi.mock('./FoodOrderRequests', () => ({
  FoodOrderRequests: ({ onClose }: { onClose: () => void }) => <button id="close" onClick={onClose}>Close</button>,
}));
(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;
const container = document.createElement('div');
const forms = [{ formId: 'shared', settings: { packFormId: 'orders' } }];
const order = {
  id: 'row', answers: {
    status: 'new', source: 'call', order_app_id: 'k1', call_id: 'c1', phone: '0491570006',
    pickup_date: '2026-12-21', pickup_time: '19:15', order_items: '[{"name":"Garlic bread","quantity":2}]',
  },
};
let root: Root;
beforeEach(() => {
  vi.useFakeTimers();
  document.body.append(container);
  root = createRoot(container);
  api.getAppForms.mockResolvedValue({ data: { forms } });
  api.getAppResponses.mockResolvedValue({ data: { responses: [] } });
});
afterEach(async () => {
  await act(async () => root.unmount());
  container.remove();
  vi.restoreAllMocks();
  vi.resetAllMocks();
  vi.useRealTimers();
});

const mount = () => act(async () => {
  root.render(<PhoneRequests kind="food-orders" id="k1" slug="cafe" name="Cafe" manifest='{"id":"food-orders"}' />);
});
const walks = () => act(async () => {
  root.render(<PhoneRequests kind="dog-walking" id="w1" slug="walks" name="Walks" manifest='{"id":"dog-walking"}' />);
});
describe('walk requests', () => {
  const linked = ['calls', 'appointments'].map(key => ({ formId: key + '-form', settings: { packFormId: key } }));
  it('checks both forms on focus and hides disconnected or ambiguous desks', async () => {
    api.getAppForms.mockResolvedValue({ data: { forms: linked.slice(1) } });
    await walks();
    expect(api.getAppResponses).not.toHaveBeenCalled();
    api.getAppForms.mockResolvedValue({ data: { forms: linked } });
    await act(async () => { window.dispatchEvent(new Event('focus')); });
    expect(api.getAppResponses).toHaveBeenCalledWith('walks', 'appointments-form', {
      answersEq: { status: 'requested' }, limit: 21,
    });
    api.getAppForms.mockResolvedValue({ data: { forms: [...linked, linked[1]] } });
    await act(async () => { window.dispatchEvent(new Event('focus')); });
    await act(async () => vi.advanceTimersByTimeAsync(12000));
    expect(container.textContent).toBe('');
    expect(api.getAppResponses).toHaveBeenCalledTimes(1);
  });

  it('updates a corrected request but keeps name and notes out of the schedule bar', async () => {
    api.getAppForms.mockResolvedValue({ data: { forms: linked } });
    const row = { id: 'abc', answers: {
      date: '2026-12-21', time: '09:30', caller_name: 'Private', notes: 'Quiet dog', status: 'requested',
    } };
    api.getAppResponses.mockResolvedValue({ data: { responses: [row, { id: 'bad', answers: { status: 'confirmed' } }] } });
    await walks();
    expect(container.textContent).toContain('1 awaiting review');
    expect(container.textContent).toContain('09:30');
    expect(container.textContent).not.toMatch(/Private|Quiet dog/);
    await act(async () => container.querySelector('button')!.click());
    expect(container.querySelector('[data-form="appointments-form"]')?.textContent).toBe('Open request');
    row.answers.time = '10:30';
    await act(async () => vi.advanceTimersByTimeAsync(5000));
    expect(container.textContent).toContain('Updated request');
  });
});

describe('kitchen phone orders', () => {
  it('does not start polling for an unlinked or ambiguous desk', async () => {
    api.getAppForms.mockResolvedValue({ data: { forms: [...forms, ...forms] } });
    await mount();
    await act(async () => vi.advanceTimersByTimeAsync(10000));
    expect(api.getAppResponses).not.toHaveBeenCalled();
    expect(container.textContent).toBe('');
  });

  it('shows the corrected quantities in the owner bar, then rechecks on return from review', async () => {
    await mount();
    expect(container.textContent).toContain('No requests waiting');
    expect(api.getAppResponses).toHaveBeenCalledWith('cafe', 'shared', {
      answersEq: { source: 'call', status: 'new', order_app_id: 'k1' }, limit: 21,
    });
    api.getAppResponses.mockResolvedValueOnce({ data: { responses: [
      order, { ...order, answers: { ...order.answers, order_app_id: 'other' } },
      { ...order, answers: { ...order.answers, status: 'confirmed' } },
    ] } });
    await act(async () => vi.advanceTimersByTimeAsync(5000));
    expect(container.textContent).toContain('1 awaiting review');
    expect(container.textContent).toContain('2 × Garlic bread');
    expect(container.textContent).not.toContain(order.answers.phone);
    await act(async () => container.querySelector('button')!.click());
    await act(async () => container.querySelector<HTMLButtonElement>('#close')!.click());
    expect(container.textContent).toContain('No requests waiting');
  });

  it('recovers on its own after a dropped connection and stops polling after forms are removed', async () => {
    api.getAppResponses.mockRejectedValueOnce(new Error('offline'));
    await mount();
    expect(container.textContent).toContain('Retry');
    await act(async () => vi.advanceTimersByTimeAsync(15000));
    expect(container.textContent).toContain('No requests waiting');
    api.getAppForms.mockResolvedValue({ data: { forms: [] } });
    await act(async () => vi.advanceTimersByTimeAsync(60000));
    expect(container.textContent).toBe('');
    const calls = api.getAppResponses.mock.calls.length;
    await act(async () => vi.advanceTimersByTimeAsync(60000));
    expect(api.getAppResponses).toHaveBeenCalledTimes(calls);
  });

  it('pauses while hidden and recovers from a transient error', async () => {
    const state = vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('hidden');
    await mount();
    expect(api.getAppForms).not.toHaveBeenCalled();
    state.mockReturnValue('visible');
    api.getAppResponses.mockResolvedValueOnce({ error: 'offline' });
    await act(async () => { document.dispatchEvent(new Event('visibilitychange')); });
    expect(container.textContent).toContain('Retry');
    await act(async () => container.querySelector('button')!.click());
    expect(container.textContent).toContain('No requests waiting');
  });
});
