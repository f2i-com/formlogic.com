import { describe, expect, it } from 'vitest';
import type { App } from '../../types/app';
import { nextAppSort, sortedApps } from './appSort';

describe('Apps library ordering', () => {
  const apps = [
    { name: 'Team 10', updatedAt: '2026-04-01T10:30:00Z' },
    { name: 'team 2', updatedAt: '2026-04-02T09:00:00Z' },
  ] as App[];

  it('orders numbers naturally and preserves the source list for reset', () => {
    expect(sortedApps(apps, {}, 'name').map(a => a.name)).toEqual(['team 2', 'Team 10']);
    expect(sortedApps(apps, {}, '')).toBe(apps);
    expect(apps[0].name).toBe('Team 10');
  });

  it('starts date ordering with the newest app, then reverses, then resets', () => {
    const newest = nextAppSort('changed', '');
    const oldest = nextAppSort('changed', newest);
    expect(sortedApps(apps, {}, newest)[0]).toBe(apps[1]);
    expect(sortedApps(apps, {}, oldest)[0]).toBe(apps[0]);
    expect(nextAppSort('changed', oldest)).toBe('');
  });
});
