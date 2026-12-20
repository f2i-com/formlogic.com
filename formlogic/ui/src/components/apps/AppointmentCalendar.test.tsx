// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { AppointmentCalendar } from './AppointmentCalendar';

const api = vi.hoisted(() => ({ getAppForms: vi.fn(), getAppResponses: vi.fn() }));
vi.mock('../../lib/api', () => ({ api }));
(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;
const container = document.createElement('div');
const linked = ['calls', 'appointments'].map(key => ({ formId: key + '-form', settings: { packFormId: key } }));
const manifest = { id: 'fl-001-equipment-hire' };
const answers = {
  status: 'confirmed', service: 'Equipment consultation', caller_name: 'Samantha', notes: 'Meet at reception',
  duration_minutes: '45', date: '2030-03-03', time: '09:15',
};
const first = { id: 'booking1', answers };
const results = (responses: unknown[]) => ({ data: { scope: 'all', responses, count: responses.length } });
let root: Root;
beforeEach(() => {
  vi.useFakeTimers();
  vi.setSystemTime(new Date(2030, 2, 2, 11, 45));
  document.body.append(container);
  root = createRoot(container);
  api.getAppForms.mockResolvedValue({ data: { forms: linked } });
  api.getAppResponses.mockResolvedValue(results([first]));
});
afterEach(async () => {
  await act(async () => root.unmount());
  container.remove();
  vi.resetAllMocks();
  vi.useRealTimers();
});

const mount = (meta: Record<string, string> = manifest) => act(async () => {
  root.render(<AppointmentCalendar id="workspace" slug="hire" name="My workspace" manifest={JSON.stringify(meta)} />);
});
const open = () => act(async () => container.querySelector<HTMLButtonElement>('button')!.click());
const dialog = () => document.querySelector('[role="dialog"]');

describe('Native app owner appointments', () => {
  it('keeps dedicated, order and non-catalogue apps out of the agenda', async () => {
    for (const id of ['dog-walking', 'food-orders', 'fl-017-locksmith-key-register', 'personal-project']) await mount({ id });
    expect(api.getAppForms).not.toHaveBeenCalled();
    expect(container.textContent).toBe('');
  });

  it('finds legacy apps by original name and requires both forms to be linked unambiguously', async () => {
    api.getAppForms.mockResolvedValueOnce({ data: { forms: linked.slice(1) } });
    await mount({ name: 'Photo Booth Hire & Event Templates' });
    expect(api.getAppForms).toHaveBeenCalledWith('workspace');
    expect(api.getAppResponses).not.toHaveBeenCalled();
    expect(container.textContent).toBe('');
    await act(async () => { window.dispatchEvent(new Event('focus')); });
    expect(api.getAppResponses).toHaveBeenCalledWith('hire', 'appointments-form',
      { limit: 100, offset: 0, answersGte: { date: '2030-03-02' } });
    await open();
    api.getAppForms.mockResolvedValue({ data: { forms: [...linked, linked[1]] } });
    await act(async () => { window.dispatchEvent(new Event('focus')); });
    expect(dialog()).toBeNull();
    expect(container.textContent).toBe('');
  });

  it('shows only upcoming visits in local time order, and reserves names and notes for the dialog', async () => {
    api.getAppResponses.mockResolvedValue(results([
      { id: 'later', answers: { ...answers, service: 'Follow-up', time: '15:30', status: 'requested' } },
      { id: 'cancel', answers: { ...answers, status: 'cancelled' } },
      { id: 'past', answers: { ...answers, date: '2030-03-02', time: '11:44' } },
      { id: 'invalid', answers: { ...answers, date: '2030-02-31' } },
      first,
    ]));
    await mount();
    const bar = container.querySelector('aside[aria-label="Aokie appointments"]');
    expect(bar?.textContent).toContain('09:15');
    expect(bar?.textContent).not.toMatch(/Samantha|Meet at reception/);
    expect(bar?.querySelector('button')?.textContent?.trim()).toBe('View calendar');
    await open();
    const rows = dialog()!.querySelectorAll('li');
    expect(rows).toHaveLength(2);
    for (const value of ['Equipment consultation', '09:15', '45 min', 'Confirmed', 'Samantha', 'Meet at reception']) {
      expect(rows[0].textContent).toContain(value);
    }
    expect(rows[1].textContent).toContain('Requested');
    expect(rows[0].querySelector('a')?.getAttribute('href')).toBe('/app/hire/form/appointments-form/responses/booking1');
    expect(dialog()?.querySelector('a[href="/app/hire/form/appointments-form?new=1"]')?.textContent).toContain('block time');
  });

  it('refreshes a new confirmed visit on its own and supports manual refresh', async () => {
    api.getAppResponses.mockResolvedValue(results([]));
    await mount();
    await open();
    expect(dialog()?.textContent).toContain('No upcoming appointments');
    api.getAppResponses.mockResolvedValue(results([first]));
    await act(async () => vi.advanceTimersByTimeAsync(5000));
    expect(dialog()?.textContent).toContain('Samantha');
    expect(container.textContent).toContain('09:15');
    api.getAppResponses.mockResolvedValue(results([]));
    const refresh = [...dialog()!.querySelectorAll('button')].find(b => b.textContent?.includes('Refresh'));
    await act(async () => refresh!.click());
    expect(dialog()?.textContent).toContain('No upcoming appointments');
  });
});
