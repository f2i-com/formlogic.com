// The bridge's `agentRuns` capability on FormLogic's side: kept out of AppEditorDialog.tsx so
// that file only exports a component (react-refresh rule).

/**
 * The bridge's `agentRuns` capability, as FormLogic speaks it (SoftN's HOSTED_AGENT_RUNS_VERSION):
 * Studio may be opened with a request for its agent, and reports how the agent is doing.
 */
export const EDITOR_AGENT_RUNS_VERSION = 3;
export type EditorRunCommand = 'stop' | 'continue' | 'confirm' | 'decline';
/** A request for Studio's agent to carry out once the app is open: build a new app, or change this one. */
export interface EditorBrief { prompt: string; kind: 'build' | 'edit' }
export type EditorAgentState = 'idle' | 'running' | 'waiting' | 'paused' | 'stopped' | 'finished' | 'failed';
export interface EditorAgentStatus { state: EditorAgentState; step?: string; summary?: string; reason?: string }
export interface EditorAgentProgress extends EditorAgentStatus {
  runId: string;
  role: 'planner' | 'coder' | 'repair';
  steps: number;
  prompt?: string;
  question?: string;
  confirm?: boolean;
  questionId?: string;
  canContinue?: boolean;
  live?: string;
  plan: { text: string; status: 'pending' | 'active' | 'done' }[];
  entries: { id: string; kind: 'text' | 'tool'; text: string; subject?: string; result?: string; status?: string; changed?: boolean; at?: number }[];
  messages: { id: string; text: string; status: 'queued' | 'delivered' }[];
}
export interface EditorRunnerBridge {
  connected: (send: (runId: string, messageId: string, text: string) => Promise<unknown>) => void;
  progress: (value: EditorAgentProgress) => void;
}
const AGENT_STATES: readonly EditorAgentState[] = ['idle', 'running', 'waiting', 'paused', 'stopped', 'finished', 'failed'];
const text = (value: unknown, max: number) => (typeof value === 'string' && value.trim() ? value.trim().slice(0, max) : undefined);
/** An `agent-status` message as the editor sent it, or null when it is not one. */
export function readAgentStatus(data: unknown): EditorAgentStatus | null {
  if (!data || typeof data !== 'object') return null;
  const message = data as Record<string, unknown>;
  if (message.kind !== 'agent-status' || !AGENT_STATES.includes(message.state as EditorAgentState)) return null;
  return { state: message.state as EditorAgentState, step: text(message.step, 200), summary: text(message.summary, 2000), reason: text(message.reason, 1000) };
}

export function readAgentProgress(data: Record<string, unknown>): EditorAgentProgress | null {
  if (data.kind !== 'agent-progress' || typeof data.runId !== 'string' || !data.runId || data.runId.length > 150 ||
      !AGENT_STATES.includes(data.state as EditorAgentState) || !['planner', 'coder', 'repair'].includes(String(data.role))) return null;
  const progress: EditorAgentProgress = {
    runId: data.runId, role: data.role as EditorAgentProgress['role'], state: data.state as EditorAgentState,
    steps: typeof data.steps === 'number' && Number.isFinite(data.steps) ? data.steps : 0,
    step: text(data.step, 200), summary: text(data.summary, 2000), reason: text(data.reason, 1000),
    prompt: text(data.prompt, 8000), question: text(data.question, 2000), live: text(data.live, 8000),
    confirm: data.confirm === true, questionId: text(data.questionId, 100), canContinue: data.canContinue === true,
    plan: [], entries: [], messages: [],
  };
  if (Array.isArray(data.plan)) for (const item of data.plan.slice(0, 40)) {
    if (typeof item?.text === 'string' && ['pending', 'active', 'done'].includes(item.status)) progress.plan.push({ text: item.text.slice(0, 1000), status: item.status });
  }
  if (Array.isArray(data.entries)) for (const entry of data.entries.slice(-60)) {
    if (typeof entry?.id === 'string' && (entry.kind === 'text' || entry.kind === 'tool') && typeof entry.text === 'string') {
      progress.entries.push({ id: entry.id.slice(0, 150), kind: entry.kind, text: entry.text.slice(0, 1200),
        subject: text(entry.subject, 240), result: text(entry.result, 1500), status: text(entry.status, 24),
        changed: entry.kind === 'tool' && entry.status === 'ok' && entry.changed === true, at: Number.isFinite(entry.at) ? entry.at : undefined });
    }
  }
  if (Array.isArray(data.messages)) for (const item of data.messages.slice(-60)) {
    if (typeof item?.id === 'string' && typeof item.text === 'string' && ['queued', 'delivered'].includes(item.status)) {
      progress.messages.push({ id: item.id.slice(0, 150), text: item.text.slice(0, 8000), status: item.status });
    }
  }
  return progress;
}
