export type Outcome = 'reviewed' | 'rejected';
export type HandoffRequest =
  | { operation: 'inspect'; id: string }
  | { operation: Outcome; id: string; confirm: string; manual: true };

export interface HandoffReceipt {
  status: 'pending' | 'lookup' | Outcome;
  route: string;
  purpose: string;
  fields: Record<string, string | number> | [];
  digest?: string;
  confirm?: string;
  evidence?: string;
  period?: string;
}

// Render only the checked release fields. A new route or wider disclosure needs a UI review.
const scope: Record<string, string> = {
  C026: 'job_ref work_date duration_min',
  C036: 'job_ref visit_ref duration_min',
  C088: 'key_ref return_ref returned_at',
  C127: 'build_ref option_ref amount_minor currency',
  C145: 'animal_ref origin_ref destination_ref move_date',
  C165: 'dispatch_ref sample_ref container_ref sealed_at',
  C168: 'event_ref contract_ref duration_min approved_at',
  C218: 'apprentice_ref category_ref decision_ref verified_at',
  C220: 'worker_ref skill_ref certificate_ref issued_at',
  C282: 'starter_ref action_ref due_date',
  C285: 'worker_ref issue_ref item_ref quantity unit',
  C356: 'job_ref operation_ref duration_min',
  C388: 'worker_ref job_ref duration_min',
  C389: 'worker_ref job_ref duration_min',
  C402: 'worker_ref job_ref duration_min',
  C434: 'worker_ref accessory_ref quantity unit',
  C440: 'job_ref receipt_ref amount_minor currency',
  C442: 'role_ref skill_ref',
  C444: 'worker_ref asset_ref confirmed_at',
  C447: 'role_ref site_ref start_at end_at shortage_count',
};
const finance = new Set(['C036', 'C127', 'C168', 'C440']);
const proof = (value: unknown) => typeof value === 'string' && /^[0-9a-f]{64}$/.test(value);

export function validReceipt(row: HandoffReceipt | undefined): row is HandoffReceipt {
  if (!row || typeof row.route !== 'string' || !Object.hasOwn(scope, row.route) ||
      typeof row.purpose !== 'string' || !row.purpose.trim() ||
      !row.fields || typeof row.fields !== 'object') return false;
  const { route, status, fields } = row;
  if (route === 'C442' ? status !== 'lookup' || row.digest !== undefined
    : !['pending', 'reviewed', 'rejected'].includes(status) || !proof(row.digest)) return false;
  if (status === 'pending' ? !proof(row.confirm) : row.confirm !== undefined) return false;
  const withheld = status === 'pending' && finance.has(route);
  if (withheld) {
    if (typeof row.evidence !== 'string' || !/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/.test(row.evidence) ||
        typeof row.period !== 'string' || !/^\d{4}-\d\d-\d\d$/.test(row.period)) return false;
  } else if (row.evidence !== undefined || row.period !== undefined) return false;
  if (status === 'rejected' || withheld) return Object.keys(fields).length === 0;
  if (Array.isArray(fields)) return false;
  const expected = scope[route].split(' ');
  return Object.keys(fields).length === expected.length && expected.every(key => {
    const value = fields[key];
    return Object.hasOwn(fields, key) && (key.endsWith('_ref') ? proof(value)
      : typeof value === 'string' ? value.length > 0 && value.length <= 128
      : Number.isSafeInteger(value) && value > 0);
  });
}
