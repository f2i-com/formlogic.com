import { dispatch, inspection, reply } from './fixtures';

// Only loaded by the isolated browser harness. No API or telemetry leaves this page.
export const api = { workspace: async (_app: string, body?: Record<string, unknown>) => {
  if (body?.operation !== 'inspect') return { data: reply(body) };
  const view = inspection();
  const delivered = { ...dispatch, status: 'delivered', attempts: 1, date: '2026-12-15' };
  const cancelled = { ...delivered, code: 'WB-1047', resource_id: 'doc-1047', quantityKg: 3150 };
  view.events.push(
    { ...cancelled, id: 'event-17b', kind: 'docket.voided', receipt: 'M-172' },
    { ...cancelled, id: 'event-17a', receipt: 'M-171' },
    { ...delivered, id: 'event-16', code: 'WB-1046', resource_id: 'doc-1046', quantityKg: 7251, receipt: 'M-170' },
  );
  return { data: view };
} };
export function measurePilot() { throw new Error('No metrics expected in the read-only browser fixture'); }
