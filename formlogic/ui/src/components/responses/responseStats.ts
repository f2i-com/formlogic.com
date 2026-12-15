import { parseServerDate } from '../../lib/utils';

interface Timing {
  submittedAt: string;
  completionTime?: number;
}

export function dayKey(d: Date) {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

// The analytics API already groups by browser-local day. Keep those keys intact
// so the chart, its data table and both weekly totals agree across UTC offsets.
export function responseDays(now: number, rows: Timing[], totals?: { date: string; count: number }[]) {
  const counts = new Map<string, number>();
  if (totals) {
    for (const { date, count } of totals) counts.set(date, count);
  } else {
    for (const row of rows) {
      const key = dayKey(parseServerDate(row.submittedAt));
      counts.set(key, (counts.get(key) ?? 0) + 1);
    }
  }
  const formatter = new Intl.DateTimeFormat(undefined, { month: 'short', day: 'numeric' });
  const series = Array.from({ length: 30 }, (_, index) => {
    const d = new Date(now);
    d.setDate(d.getDate() + index - 29);
    const date = dayKey(d);
    return { date, day: formatter.format(d), count: counts.get(date) ?? 0 };
  });
  const thisWeek = series.slice(-7).reduce((sum, d) => sum + d.count, 0);
  const previous = series.slice(-14, -7).reduce((sum, d) => sum + d.count, 0);
  return {
    series, thisWeek, today: series[series.length - 1].count,
    pct: previous ? Math.round((thisWeek - previous) / previous * 100) : thisWeek ? null : undefined,
  };
}

export function hasAnswer(value: unknown) {
  if (typeof value === 'string') return !!value.trim();
  if (Array.isArray(value)) return value.length > 0;
  return value != null;
}

// Prefer fields that contain data in the initial preview. Keep the original
// order within each group and leave all fields available to the picker.
export function previewOrder<T extends { id: string }>(
  fields: T[],
  rows: { answers: Record<string, unknown> }[],
) {
  const sample = rows.slice(0, 25);
  const filled: T[] = [];
  const empty: T[] = [];
  for (const field of fields) {
    const found = sample.some(row => hasAnswer(row.answers?.[field.id]));
    (found ? filled : empty).push(field);
  }
  return [...filled, ...empty];
}

export function averageDuration(rows: Timing[]) {
  let count = 0;
  let total = 0;
  for (const { completionTime } of rows) {
    if (completionTime && completionTime > 0) {
      count++;
      total += completionTime;
    }
  }
  return count ? total / count : 0;
}

export function formatDuration(ms?: number) {
  if (!ms || ms <= 0) return '—';
  if (ms < 1000) return '<1s';
  const seconds = Math.round(ms / 1000);
  if (seconds < 60) return `${seconds}s`;
  return `${Math.floor(seconds / 60)}m ${seconds % 60}s`;
}
