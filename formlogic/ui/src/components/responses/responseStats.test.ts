import { describe, expect, it } from 'vitest';
import { averageDuration, formatDuration, hasAnswer, previewOrder, responseDays } from './responseStats';

describe('Response dates', () => {
  const now = new Date(2026, 11, 16, 0, 15).getTime();
  it('compares adjacent calendar weeks and agrees with the chart even just after midnight', () => {
    const stats = responseDays(now, [], [
      { date: '2026-12-02', count: 90 },
      { date: '2026-12-03', count: 5 },
      { date: '2026-12-09', count: 15 },
      { date: '2026-12-10', count: 38 },
      { date: '2026-12-16', count: 2 },
    ]);
    expect(stats.series).toHaveLength(30);
    expect(stats.series.slice(-7).map(day => day.count)).toEqual([38, 0, 0, 0, 0, 0, 2]);
    expect(stats).toMatchObject({ today: 2, thisWeek: 40, pct: 100 });
  });

  it('buckets local records by local date and avoids a new-activity label for an empty week', () => {
    const row = (day: number) => ({ submittedAt: new Date(2026, 11, day, 23, 59).toISOString() });
    expect(responseDays(now, [row(9), row(10), row(15)])).toMatchObject({ today: 0, thisWeek: 2, pct: 100 });
    expect(responseDays(now, [row(15)]).pct).toBeNull();
    expect(responseDays(now, []).pct).toBeUndefined();
  });
});

it('excludes missing durations and carries rounding into the next minute', () => {
  const rows = [0, 10_000, 20_000].map(completionTime => ({ submittedAt: '', completionTime }));
  expect(averageDuration(rows)).toBe(15_000);
  expect(formatDuration(0)).toBe('—');
  expect(formatDuration(100)).toBe('<1s');
  expect(formatDuration(59_999)).toBe('1m 0s');
});

it('keeps zeroes and negative answers visible while moving blank fields to the end', () => {
  const fields = ['blank', 'price', 'approved', 'options'].map(id => ({ id }));
  const rows = [{ answers: { blank: ' ', price: 0, approved: false, options: [] } }];
  expect(previewOrder(fields, rows).map(field => field.id)).toEqual(['price', 'approved', 'blank', 'options']);
  expect(fields[0].id).toBe('blank');
  expect(hasAnswer(null)).toBe(false);
  expect(hasAnswer(['yes'])).toBe(true);
});
