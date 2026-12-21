import { describe, expect, it } from 'vitest';
import type { PlannedRoute, SuiteJob } from '../../lib/suites';
import { health, nextStep } from './health';
import { restorable, stepName } from './installation';
import { setupKind } from './setup/entry';

const live: PlannedRoute = {
  id: 'C202', source: 'FL-151', destination: 'FL-158', purpose: 'Chair check', state: 'active',
  mode: 'Lookup', fields: ['chair_ref'], policies: ['read-only'], enabled: true, stage: 'eligible', limit: '',
};
const base = { state: 'active', deliveryEnabled: true, fullyConnected: true, connections: [live], pendingReviews: 0, failedDeliveries: 0 };

describe('business home', () => {
  it('keeps actual permission and delivery states separate', () => {
    expect(health(base).label).toBe('Operational');
    expect(health({ ...base, state: 'paused' }).label).toBe('Paused');
    expect(health({ ...base, state: 'installing' }).label).toBe('Installing');
    expect(health({ ...base, connections: [] }).label).toBe('Installed');
    expect(health({ ...base, rolloutAllowed: false }).label).toBe('Paused');
    expect(health({ ...base, deliveryEnabled: false }).label).toBe('Sharing paused');
    expect(health({ ...base, pendingReviews: 1 }).label).toBe('Waiting for reviewer');
    expect(health({ ...base, failedDeliveries: 1 }).label).toBe('Requires repair');
    expect(health({ ...base, needsRepair: true }).label).toBe('Requires repair');
    expect(health({ ...base, fullyConnected: false }).label).toBe('Partially operational');
    expect(health({ ...base, connections: [{ ...live, partial: true }] }).label).toBe('Partially operational');
    expect(health({ ...base, connections: [{ ...live, reviewOnly: true }] }).label).toBe('Partially operational');
    for (const override of [{ state: 'blocked' }, { state: 'draft' }, { enabled: false }, { releaseMatch: false }]) {
      expect(health({ ...base, connections: [{ ...live, ...override }] }).label).toBe('Setup required');
    }
    expect(health({ ...base, connections: [{ ...live, state: 'draft', ready: true }] }).label).toBe('Awaiting permission');
    expect(nextStep({ ...live, remedy: 'Ask the chair owner' })).toBe('Ask the chair owner');
    expect(nextStep({ ...live, releaseMatch: false })).toContain('upgrade');
  });

  it('requires an explicit recovery capability to withdraw while paused', () => {
    const route = { id: 'C165', state: 'paused', ready: false, sourceId: 'a', destinationId: 'b' };
    expect(setupKind('paused', route)).toBeUndefined();
    expect(setupKind('paused', { ...route, withdrawEnabled: true })).toBe('withdraw');
    expect(setupKind('paused', { ...route, withdrawEnabled: true, sourceId: undefined })).toBeUndefined();
    expect(setupKind('active', { ...route, withdrawEnabled: true, reason: 'access_required' })).toBeUndefined();
  });

  it('offers only completed, earlier selections for restore', () => {
    const job: SuiteJob = {
      jobId: 'job', slug: 'personal-care', name: 'Salon', completed: 5, total: 5,
      revision: 2, state: 'setup_required', action: 'update',
    };
    expect(restorable(job, 3)).toBe(true);
    expect(restorable(job, 2)).toBe(false);
    expect(restorable({ ...job, action: 'pause' }, 4)).toBe(false);
    expect(restorable({ ...job, state: 'failed' }, 4)).toBe(false);
    expect(stepName('app:FL-151', 'Barber')).toBe('Barber');
    expect(stepName('app:FL-151')).not.toContain('FL-');
  });
});
