import type { SuiteJob } from '../../lib/suites';

const interrupted = 'formlogic.suite.confirmation';

// Only remember the opaque plan ID. A job must also be returned by the current
// owner's authenticated context before it can be resumed. No saved request,
// grant, identity, target, or digest is trusted after a reload.
export function pendingConfirmation(): string | null {
  try { return sessionStorage.getItem(interrupted); }
  catch { return null; }
}

export function rememberConfirmation(planId: string) {
  try { sessionStorage.setItem(interrupted, planId); }
  catch { /* History is available even if browser storage is disabled. */ }
}

export function forgetConfirmation(planId: string) {
  try {
    if (pendingConfirmation() === planId) sessionStorage.removeItem(interrupted);
  } catch { /* The server's job history remains authoritative. */ }
}

export const complete = (job: SuiteJob) => ['succeeded', 'setup_required'].includes(job.state);
export const restorable = (job: SuiteJob, revision: number) => complete(job) &&
  !!job.revision && job.revision < revision &&
  ['install', 'resume', 'repair', 'upgrade', 'update', 'rollback'].includes(job.action ?? '');

export function stepName(key: string, name?: string) {
  if (name) return name;
  if (key.startsWith('app:')) return 'Prepare app';
  const labels: Record<string, string> = {
    business: 'Check business and site', drafts: 'Prepare connections', home: 'Publish business home',
    suspend: 'Pause affected connections',
  };
  return labels[key] || 'Check installation';
}
