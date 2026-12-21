import { api } from '../../../lib/api';

export interface Choice { id: string; label: string }
export interface History extends Choice {
  status: string;
  expires: number;
  canSend: boolean;
  canRevoke: boolean;
  link?: string;
}
export interface Description {
  route: string;
  purpose: string;
  sourceApp: string;
  destinationApp: string;
  site: string;
  kind: 'review' | 'lookup' | 'authority';
  finance: boolean;
  fields: string[];
  sources: Choice[];
  targets: Choice[];
  reviewers: Choice[];
  history: History[];
}
export interface Field {
  key: string;
  label: string;
  type: 'text' | 'integer' | 'date' | 'instant' | 'check' | 'select' | 'list';
  help?: string;
  min?: number;
  max?: number;
  options?: Choice[];
  children?: Field[];
}
export interface FormInfo { summary: string[]; fields: Field[]; revision: string }
export interface Preview { summary: string[]; confirm: string; fields: Record<string, string | number> }
export interface Pair { source: string; target?: string }
export interface Evidence extends Pair {
  answers: Record<string, unknown>;
  reviewer?: string;
  evidence: string;
  expires: number;
  revision: string;
  period?: string;
  confirmSite: true;
  confirmEvidence: true;
  confirmOpenPeriod?: true;
  confirmNoDuplicate?: true;
}
type Command = { route: string } & (
  | { operation: 'describe' | 'history' }
  | ({ operation: 'form' } & Pair)
  | ({ operation: 'preview' } & Evidence)
  | ({ operation: 'grant'; confirm: string; manual: true } & Evidence)
  | { operation: 'send' | 'revoke'; id: string; manual: true }
);
type Results = {
  describe: Description;
  history: { history: History[] };
  form: FormInfo;
  preview: Preview;
  grant: History;
  send: History;
  revoke: History;
};

interface Problem { error: string; data?: never }
interface Success<T> { error?: never; data: T }

function explanation(status?: number, code?: string) {
  if (code === 'suite_rollout_restricted') return 'Ask the administrator to check pilot access before setting up this connection.';
  if (status === 401 || status === 403) return 'Sign in with the suite owner account and check that both apps are available at this site.';
  if (code === 'setup_required') return 'Complete setup in both apps before choosing records.';
  if (code === 'membership_changed') return 'Refresh the list and choose a member with current permissions in both apps.';
  if (code === 'period_required') return 'Check the open accounting period and confirm there are no duplicate entries.';
  if (status === 409 || code === 'stale_preview' || code === 'mapping_changed' || code === 'release_unavailable') {
    return 'The records, permissions or time limit changed. Refresh and check the original evidence again.';
  }
  if (status === 404) return 'This connection is unavailable. Check the current suite and app versions.';
  if (status === 422) return 'Check the selected records, dates and evidence against the originals. All fields are required.';
  if (status === 429) return 'Too many attempts. Wait a moment before checking the setup again.';
  return 'FormLogic could not verify this step. Refresh to check the current status.';
}

export async function setup<T extends Command>(suite: string, body: T): Promise<Success<Results[T['operation']]> | Problem> {
  try {
    const result = await api.suiteSetup<Results[T['operation']]>(suite, body);
    if (result.data && !result.error) return { data: result.data };
    return { error: explanation(result.status, result.code) };
  } catch {
    return { error: explanation() };
  }
}
