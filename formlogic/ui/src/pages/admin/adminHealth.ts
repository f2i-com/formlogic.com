import type { DeepHealthCheck } from '../../lib/api';

/** What a check of GET /api/health/deep says, and what it is called: System health lists them all,
    and the overview names the ones that need attention. */
export type Severity = 'ok' | 'warn' | 'fail';

export function severityOf(check: DeepHealthCheck): Severity {
  if (check.critical && !check.ok) return 'fail';
  if (!check.ok || check.warning) return 'warn';
  return 'ok';
}

const LABELS: Record<string, string> = {
  database: 'Database',
  // 'quickjs' is the historical /api/health/deep check id, kept for monitors; it checks the ZIPP runtime.
  quickjs: 'ZIPP runtime',
  paypal: 'Billing (PayPal)',
  webhook_worker: 'Webhook retry worker',
  scheduled_backup: 'Nightly backups',
  data_encryption: 'Encryption of stored data',
  backup_sealing: 'Sealed nightly backups',
  dual_store: 'Dual-store consistency',
  document_converter: 'Document converters',
  ai: 'AI service',
};

export function checkName(key: string): string {
  if (LABELS[key]) return LABELS[key];
  if (key.startsWith('writable:')) return 'Writable: ' + key.slice('writable:'.length);
  if (key.startsWith('tool:')) return 'Tool: ' + key.slice('tool:'.length);
  return key.replace(/[_:]/g, ' ').replace(/\b\w/g, (m) => m.toUpperCase());
}

/** "1 warning", "9 warnings". */
export const counted = (n: number, one: string, many = `${one}s`) => `${n.toLocaleString()} ${n === 1 ? one : many}`;
