import { beforeEach, describe, expect, it, vi } from 'vitest';
import { api, type FormAnalytics } from './api';
import { readDashboardActivity } from './dashboardActivity';

vi.mock('./api', () => ({ api: { getDashboardActivity: vi.fn(), getFormAnalytics: vi.fn() } }));

const batch = vi.mocked(api.getDashboardActivity);
const individual = vi.mocked(api.getFormAnalytics);
const offset = -210;
const ids = (count: number) => Array.from({ length: count }, (_, i) => `form-${i}`);

function activity(id: string) {
  const totalResponses = Number(id.slice(5));
  return {
    totalResponses,
    lastResponseAt: totalResponses ? '2026-11-04 09:00:00' : null,
    responsesByDate: totalResponses ? [{ date: '2026-11-04', count: totalResponses }] : [],
  };
}

const analytics = (id: string): FormAnalytics => ({
  ...activity(id), completionRate: 0, averageCompletionTime: 0,
});

describe('readDashboardActivity', () => {
  beforeEach(() => {
    batch.mockReset();
    individual.mockReset().mockImplementation(async id => ({ data: { analytics: analytics(id) } }));
  });

  it('keeps form order across 32-form batches even when later replies arrive first', async () => {
    const forms = ids(67);
    const { signal } = new AbortController();
    batch.mockImplementation(async group => {
      if (group[0] === forms[32]) await Promise.resolve();
      const entries = [...group].reverse().map(id => [id, activity(id)]);
      return { data: { activity: Object.fromEntries(entries) } };
    });

    expect(await readDashboardActivity(forms, offset, signal)).toStrictEqual(forms.map(activity));
    expect(batch.mock.calls).toEqual([
      [forms.slice(0, 32), offset, signal],
      [forms.slice(32, 64), offset, signal],
      [forms.slice(64), offset, signal],
    ]);
    expect(individual).not.toHaveBeenCalled();
  });

  it('preserves positions for missing forms and ignores inherited or unrelated keys', async () => {
    batch.mockResolvedValue({ data: { activity: {
      'form-0': activity('form-0'), 'form-2': activity('form-2'), extra: activity('form-9'),
    } } });
    const result = await readDashboardActivity([...ids(3), 'constructor'], offset, new AbortController().signal);
    expect(result).toStrictEqual([activity('form-0'), undefined, activity('form-2'), undefined]);
    expect(individual).not.toHaveBeenCalled();
  });

  it('leaves failed batches available for cache fallback without retrying every form', async () => {
    batch.mockResolvedValueOnce({ status: 503, error: 'Busy' })
      .mockResolvedValueOnce({ data: { activity: { 'form-32': activity('form-32') } } })
      .mockResolvedValueOnce({ error: 'Offline', transportFailure: true });
    const result = await readDashboardActivity(ids(65), offset, new AbortController().signal);
    expect(result).toStrictEqual(ids(65).map((id, i) => i === 32 ? activity(id) : undefined));
    expect(batch).toHaveBeenCalledTimes(3);
    expect(individual).not.toHaveBeenCalled();
  });

  it.each([404, 405])('probes once and falls back to individual reads after HTTP %i', async status => {
    const forms = ids(34);
    batch.mockResolvedValue({ status, error: 'Unsupported endpoint' });
    const result = await readDashboardActivity(forms, offset, new AbortController().signal);
    expect(batch).toHaveBeenCalledTimes(1);
    expect(individual.mock.calls).toEqual(forms.map(id => [id, offset]));
    expect(result).toStrictEqual(forms.map(analytics));
  });

  it.each([2, 33])('starts no requests for %i forms when already cancelled', async count => {
    const controller = new AbortController();
    controller.abort();
    expect(await readDashboardActivity(ids(count), offset, controller.signal)).toStrictEqual([]);
    expect(batch).not.toHaveBeenCalled();
    expect(individual).not.toHaveBeenCalled();
  });

  it.each([2, 33])('discards individual reads cancelled partway through %i forms', async count => {
    const controller = new AbortController();
    batch.mockResolvedValue({ status: 405 });
    individual.mockImplementationOnce(async id => {
      controller.abort();
      return { data: { analytics: analytics(id) } };
    });
    expect(await readDashboardActivity(ids(count), offset, controller.signal)).toStrictEqual([]);
    expect(individual).toHaveBeenCalledTimes(1);
  });

  it('does not start fallback reads if navigation cancels the initial probe', async () => {
    const controller = new AbortController();
    batch.mockResolvedValue({ status: 404 });
    const result = readDashboardActivity(ids(65), offset, controller.signal);
    controller.abort();
    expect(await result).toEqual([]);
    expect(individual).not.toHaveBeenCalled();
  });

  it('discards partial activity and stops scheduling batches when cancelled after the probe', async () => {
    const controller = new AbortController();
    batch.mockResolvedValueOnce({ data: { activity: { 'form-0': activity('form-0') } } })
      .mockImplementation(async () => {
        controller.abort();
        return { error: 'Aborted' };
      });
    expect(await readDashboardActivity(ids(96), offset, controller.signal)).toEqual([]);
    expect(batch).toHaveBeenCalledTimes(2);
    expect(individual).not.toHaveBeenCalled();
  });

  it.each([0, 1, 2])('skips the batch endpoint for %i forms', async count => {
    const forms = ids(count);
    const result = await readDashboardActivity(forms, offset, new AbortController().signal);
    expect(result).toStrictEqual(forms.map(analytics));
    expect(individual.mock.calls).toEqual(forms.map(id => [id, offset]));
    expect(batch).not.toHaveBeenCalled();
  });

  it('retains the other form when one individual read rejects', async () => {
    individual.mockRejectedValueOnce(new Error('Offline'));
    const result = await readDashboardActivity(ids(2), offset, new AbortController().signal);
    expect(result).toStrictEqual([undefined, analytics('form-1')]);
  });
});
