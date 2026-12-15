// What the list of flows says about a flow besides its name: what starts it, and how its last
// run went. Kept apart from the table so the words are tested without drawing it.
import { flowEventLabel } from './flowEventCatalog';
import type { FlowBinding, FlowDefinition, FlowRunLog } from '../../types/flows';

/** Rows a page of the list holds. Each row on screen asks for its flow's triggers once. */
export const FLOWS_PER_PAGE = 12;

export interface FlowListView {
  query: string;
  scope: string;
  status: 'all' | 'enabled' | 'disabled';
  page: number;
  focusId?: string;
}

export const DEFAULT_FLOW_VIEW: FlowListView = { query: '', scope: 'all', status: 'all', page: 1 };

/** Match across fields so "billing overdue" can find "Overdue reminders" in the Billing app. */
export function flowSearch(query: string) {
  const terms = query.toLowerCase().trim().split(/\s+/);
  return ({ flow, where }: { flow: FlowDefinition; where: string }) => {
    const text = `${flow.name} ${flow.slug} ${where} ${flow.description ?? ''}`.toLowerCase();
    return terms.every((term) => text.includes(term));
  };
}

export interface TriggerSummary {
  /** What the cell says: "Form submitted · Support Ticket", "Form submitted + 2 more", "No trigger". */
  text: string;
  /** Every trigger on a line of its own, for the cell's hover. Empty when there is none. */
  detail: string;
  /** None of the triggers is on: the flow has triggers and still starts by itself on nothing. */
  allOff: boolean;
}

function triggerLine(binding: FlowBinding, formTitle: (formId: string) => string | undefined): string {
  const form = binding.formId ? formTitle(binding.formId) : undefined;
  return form ? `${flowEventLabel(binding.event)} · ${form}` : flowEventLabel(binding.event);
}

/** One line for the "Starts on" column, from the flow's triggers. Triggers that are on come first. */
export function triggerSummary(bindings: readonly FlowBinding[], formTitle: (formId: string) => string | undefined): TriggerSummary {
  if (bindings.length === 0) return { text: 'No trigger', detail: '', allOff: false };
  const ordered = [...bindings.filter((binding) => binding.enabled), ...bindings.filter((binding) => !binding.enabled)];
  const allOff = !ordered[0].enabled;
  const first = triggerLine(ordered[0], formTitle);
  const text = `${first}${ordered.length > 1 ? ` + ${ordered.length - 1} more` : ''}${allOff ? ' (off)' : ''}`;
  const detail = ordered.map((binding) => `${triggerLine(binding, formTitle)}${binding.enabled ? '' : ' (off)'}`).join('\n');
  return { text, detail, allOff };
}

/**
 * The table and Recent runs must agree on which history a run opens. Slugs are unique
 * only within their app or workspace. Never guess by slug when a known id is gone.
 */
export function indexFlowRuns(runs: readonly FlowRunLog[], flows: readonly FlowDefinition[]) {
  const byId = new Map(flows.map((flow) => [flow.id, flow]));
  const bySlug = new Map(flows.map((flow) => [`${flow.appId ?? ''}/${flow.slug}`, flow]));
  const lastByFlow = new Map<string, FlowRunLog>();
  const flowByRun = new Map<string, FlowDefinition>();
  for (const run of runs) {
    const flow = run.flowDefinitionId
      ? byId.get(run.flowDefinitionId)
      : run.flow && bySlug.get(`${run.appId ?? ''}/${run.flow}`);
    if (!flow) continue;
    flowByRun.set(run.runId, flow);
    // The server lists newest first.
    if (!lastByFlow.has(flow.id)) lastByFlow.set(flow.id, run);
  }
  return { lastByFlow, flowByRun };
}

/** Which rows a page of the list shows: `size` flows from the `page`th page (1-based, held in range). */
export function pageOf<T>(rows: readonly T[], page: number, size: number): { rows: T[]; page: number; pages: number; from: number; to: number } {
  const pages = Math.max(1, Math.ceil(rows.length / size));
  const current = Math.min(Math.max(1, page), pages);
  const start = (current - 1) * size;
  const shown = rows.slice(start, start + size);
  return { rows: shown, page: current, pages, from: shown.length ? start + 1 : 0, to: start + shown.length };
}
