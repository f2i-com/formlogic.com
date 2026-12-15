// FormLogic Flows workspace - "New flow" dialog.
//
// Picks a starter template, creation scope (Workspace or an installed app), and name. Templates
// that rely on an Aokie connector can auto-target the only installed app that grants Aokie.
import { useId, useMemo, useState } from 'react';
import { ArrowRight, Check, Braces, Flag, GitBranch, ListFilter, Sparkles, Zap, ClipboardList, FileText, MessageSquare, PhoneIncoming, Plug, Workflow, type LucideIcon } from 'lucide-react';
import { Modal } from '../ui/Modal';
import { Button } from '../ui/Button';
import { cn } from '../../lib/utils';
import { deriveFlowConnectors } from './flowConnectors';
import { FLOW_STARTER_TEMPLATES, buildFlowCreateInput, flowStarterTemplatesForConnectors, type FlowStarterTemplate } from './starterTemplates';
import type { AppListItem } from '../../types/app';

/** Icon per starter template (keeps lucide out of the data module). */
const TEMPLATE_ICON: Record<string, LucideIcon> = {
  blank: Workflow,
  'form-submission': FileText,
  'caller-lookup': PhoneIncoming,
  'call-summary': ClipboardList,
  'sms-auto-draft': MessageSquare,
};

const STEP_STYLE: Record<string, [string, LucideIcon]> = {
  input: ['Trigger', Zap],
  output: ['Output', Flag],
  template: ['Template', FileText],
  formlogic_list_responses: ['Lookup', ListFilter],
  condition: ['Condition', GitBranch],
  llm_chat: ['AI chat', Sparkles],
  logic_block: ['Logic', Braces],
};

function StarterPreview({ template }: { template: FlowStarterTemplate }) {
  const steps = template.flowJson.nodes;
  return (
    <section aria-label="Starting steps" className="rounded-xl border border-slate-200 bg-slate-50/80 px-3 py-4 dark:border-slate-700 dark:bg-slate-950/40">
      <div className="mb-4 flex justify-between gap-2 text-sm font-semibold text-slate-900 dark:text-white">
        Starting steps
        <span className="text-xs font-normal text-slate-600 dark:text-slate-400">{steps.length} steps</span>
      </div>
      <ol className="flex justify-center">
        {steps.map((node, index) => {
          const [label, Icon] = STEP_STYLE[node.type] ?? [node.id, Workflow];
          return (
            <li key={node.id} className="relative flex min-w-0 max-w-32 flex-1 flex-col items-center gap-1.5">
              {index > 0 && <span aria-hidden="true" className="absolute top-5 right-1/2 w-full border-t border-dashed border-slate-400 dark:border-slate-500" />}
              <span className={cn('relative grid size-10 place-items-center rounded-xl border shadow-sm',
                node.type === 'input' ? 'border-primary-200 bg-primary-100 text-primary-700 dark:border-primary-400/30 dark:bg-indigo-950 dark:text-primary-300' :
                node.type === 'output' ? 'border-emerald-200 bg-emerald-100 text-emerald-800 dark:border-emerald-400/30 dark:bg-emerald-950 dark:text-emerald-300' :
                  'border-slate-200 bg-white text-slate-700 dark:border-slate-600 dark:bg-slate-800 dark:text-slate-200')}>
                <Icon aria-hidden="true" className="size-4" />
              </span>
              <span className="text-xs font-medium text-slate-700 dark:text-slate-300">{label}</span>
            </li>
          );
        })}
      </ol>
      <p className="mt-4 text-xs leading-5 text-slate-600 dark:text-slate-400">{template.description}</p>
    </section>
  );
}

/** Up to this many apps are a button each under "Create in"; more are one list to choose from. */
const SCOPE_BUTTONS = 4;

function connectorIdsForApps(apps: AppListItem[]): string[] {
  return [...new Set(apps.flatMap((app) => deriveFlowConnectors(app).map((connector) => connector.id)))].sort();
}

function recommendedScope(template: FlowStarterTemplate, apps: AppListItem[]): string | null {
  if (!template.requiresConnector) return null;
  const appsWithConnector = apps.filter((app) => deriveFlowConnectors(app).some((connector) => connector.id === template.requiresConnector));
  return appsWithConnector.length === 1 ? appsWithConnector[0].id : null;
}

export function NewFlowDialog({
  isOpen,
  onClose,
  onCreate,
  creating,
  apps = [],
  initialTemplate = null,
  fixedAppId,
  embedded = false,
}: {
  isOpen: boolean;
  onClose: () => void;
  onCreate: (input: { name: string; slug: string; description: string; template: FlowStarterTemplate; appId: string | null }) => void;
  creating: boolean;
  apps?: AppListItem[];
  initialTemplate?: FlowStarterTemplate | null;
  /** App Studio creates automations in the app the author is editing. */
  fixedAppId?: string;
  /** Reuse the creation form as the Automations workspace landing view. */
  embedded?: boolean;
}) {
  const formId = useId();
  const availableConnectorIds = useMemo(() => connectorIdsForApps(apps), [apps]);
  const visibleTemplates = useMemo(() => flowStarterTemplatesForConnectors(availableConnectorIds), [availableConnectorIds]);
  const initial = visibleTemplates.find((candidate) => candidate.id === initialTemplate?.id) ?? visibleTemplates[0] ?? FLOW_STARTER_TEMPLATES[0];
  const [templateId, setTemplateId] = useState<string>(initial.id);
  const [name, setName] = useState<string>(initial.name);
  const [scopeAppId, setScopeAppId] = useState<string | null>(() => fixedAppId ?? recommendedScope(initial, apps));
  // Once the author edits a field, template switches stop overwriting that field.
  const [nameEdited, setNameEdited] = useState(false);
  const [scopeEdited, setScopeEdited] = useState(false);

  const template = visibleTemplates.find((t) => t.id === templateId) ?? visibleTemplates[0] ?? FLOW_STARTER_TEMPLATES[0];
  const autoScopeAppId = useMemo(() => recommendedScope(template, apps), [template, apps]);

  // Reset ONLY on the closed→open transition, during render (React's "adjusting state when
  // props change" pattern — no effect, so no cascading render). `apps` can change identity
  // while the dialog is open (async load, demo overlay) and must never wipe a typed name.
  const [prevOpen, setPrevOpen] = useState(isOpen);
  if (prevOpen !== isOpen) {
    setPrevOpen(isOpen);
    if (isOpen) {
      const nextTemplate = visibleTemplates.find((candidate) => candidate.id === initialTemplate?.id) ?? visibleTemplates[0] ?? FLOW_STARTER_TEMPLATES[0];
      setTemplateId(nextTemplate.id);
      setName(nextTemplate.name);
      setNameEdited(false);
      setScopeEdited(false);
      setScopeAppId(fixedAppId ?? recommendedScope(nextTemplate, apps));
    }
  }

  const pickTemplate = (t: FlowStarterTemplate) => {
    setTemplateId(t.id);
    if (!nameEdited) setName(t.name);
    if (!scopeEdited) setScopeAppId(fixedAppId ?? recommendedScope(t, apps));
  };

  const selectedApp = apps.find((app) => app.id === scopeAppId);
  const connectorUnavailable = !!template.requiresConnector && (!selectedApp || !deriveFlowConnectors(selectedApp).some((connector) => connector.id === template.requiresConnector));
  const canCreate = name.trim().length > 0 && !connectorUnavailable && (!scopeAppId || !!selectedApp);
  const submit = () => {
    if (creating || !canCreate) return;
    onCreate({ ...buildFlowCreateInput(template.id, name), appId: scopeAppId });
  };

  // The Automations page calls the thing a flow, as its editor does; the App Studio's
  // Automations step, which opens this as a dialog, calls it an automation.
  const noun = embedded ? 'flow' : 'automation';
  const footer = (<div className="flex flex-wrap items-center justify-between gap-3">
        <p className="text-xs text-gray-500 dark:text-slate-400">You can edit and test each step next.</p>
        <div className="flex gap-2">
          {/* On the page the list of flows is the section beside this one: no button back to it here. */}
          {!embedded && <Button type="button" variant="ghost" onClick={onClose} disabled={creating}>Cancel</Button>}
          <Button type="submit" form={formId} isLoading={creating} disabled={creating || !canCreate}>Create {noun} <ArrowRight className="ml-2 h-4 w-4" /></Button>
        </div>
      </div>);
  const content = (
      // With room (the page, not the dialog) the name and the place stand beside the starting
      // points: a name field as wide as the window read as a search bar.
      <form id={formId}
        onSubmit={(e) => { e.preventDefault(); submit(); }}
        className="@container/newflow px-4 py-4 sm:px-6 sm:py-5"
      >
        <div className="grid gap-x-8 gap-y-5 @4xl/newflow:grid-cols-2">
        <div className="min-w-0 space-y-5">
        <div>
          <label className="mb-3 flex items-center gap-2 text-sm font-semibold text-gray-800 dark:text-slate-200" htmlFor="new-flow-name">
            <span aria-hidden="true" className="flex h-6 w-6 items-center justify-center rounded-full bg-gray-100 text-xs text-gray-500 dark:bg-slate-800 dark:text-slate-400">1</span> {embedded ? 'Flow name' : 'Automation name'}
          </label>
          <input
            id="new-flow-name"
            value={name}
            onChange={(e) => { setName(e.target.value); setNameEdited(true); }}
            placeholder={template.name}
            autoComplete="off"
            required
            maxLength={100}
            className="h-11 w-full rounded-lg border border-gray-300 bg-white px-3 text-base text-gray-900 focus:outline-none focus:ring-2 focus:ring-primary-500 dark:border-slate-600 dark:bg-slate-800 dark:text-white sm:h-10 sm:text-sm"
          />
        </div>

        <fieldset>
          <legend className="mb-3 flex items-center gap-2 text-sm font-semibold text-gray-800 dark:text-slate-200"><span aria-hidden="true" className="flex h-6 w-6 items-center justify-center rounded-full bg-gray-100 text-xs text-gray-500 dark:bg-slate-800 dark:text-slate-400">2</span> Create in</legend>
          <div className="grid grid-cols-1 gap-2 @md/newflow:grid-cols-2">
            {!fixedAppId && <ScopeButton
              active={scopeAppId === null}
              label="Workspace"
              description={`Run this ${noun} on demand or from a form.`}
              icon={Workflow}
              onClick={() => { setScopeAppId(null); setScopeEdited(true); }}
            />}
            {/* A button an app while they are few. An owner of many apps chooses from a list in one
                box instead: a dozen buttons stood between the name and the starting points. */}
            {!fixedAppId && apps.length > SCOPE_BUTTONS ? (
              <label
                className={cn(
                  'flex items-start gap-3 rounded-xl border p-3 transition-colors focus-within:ring-2 focus-within:ring-primary-500',
                  selectedApp
                    ? 'border-primary-400 bg-primary-50/70 ring-1 ring-primary-400/40 dark:border-primary-500/60 dark:bg-primary-500/10 dark:ring-primary-500/30'
                    : 'border-gray-200 dark:border-slate-700',
                )}
              >
                <span className={cn('mt-0.5 flex h-8 w-8 flex-none items-center justify-center rounded-lg', selectedApp ? 'bg-primary-600 text-primary-foreground' : 'bg-gray-100 text-gray-500 dark:bg-slate-700 dark:text-slate-300')}>
                  <Plug className="h-4 w-4" aria-hidden="true" />
                </span>
                <span className="min-w-0 flex-1">
                  <span className={cn('block text-sm font-semibold', selectedApp ? 'text-primary-800 dark:text-primary-200' : 'text-gray-900 dark:text-white')}>One of your apps</span>
                  <select
                    aria-label="Create in an app"
                    value={selectedApp?.id ?? ''}
                    onChange={(event) => { setScopeAppId(event.target.value || null); setScopeEdited(true); }}
                    className="mt-1.5 h-10 w-full min-w-0 rounded-lg border border-gray-300 bg-white px-2 text-sm text-gray-900 focus:outline-none dark:border-slate-600 dark:bg-slate-800 dark:text-white"
                  >
                    <option value="">Choose an app…</option>
                    {apps.map((app) => <option key={app.id} value={app.id}>{app.name}</option>)}
                  </select>
                  <span className="mt-1.5 block text-xs leading-relaxed text-gray-500 dark:text-slate-400">
                    {selectedApp && deriveFlowConnectors(selectedApp).some((connector) => connector.id === 'aokie')
                      ? "Can also run on this app's events, like an incoming phone call."
                      : "Can also run on the app's own events."}
                  </span>
                </span>
              </label>
            ) : apps.filter(app => !fixedAppId || app.id === fixedAppId).map((app) => {
              const hasAokie = deriveFlowConnectors(app).some((connector) => connector.id === 'aokie');
              return (
                <ScopeButton
                  key={app.id}
                  active={scopeAppId === app.id}
                  label={app.name}
                  description={hasAokie ? "Can also run on this app's events, like an incoming phone call." : "Can also run on this app's own events."}
                  icon={Plug}
                  onClick={() => { setScopeAppId(app.id); setScopeEdited(true); }}
                />
              );
            })}
          </div>
          {/* Re-scoping is not a field flip — triggers live on different routes per scope —
              so this is a one-way choice. State it here rather than letting the owner
              discover it when the trigger they want is not offered. */}
          <p className="mt-2 text-xs leading-5 text-gray-600 dark:text-slate-400">
            Only apps can use their own events and connectors. This location cannot be changed later.
          </p>
          {autoScopeAppId && !scopeEdited && scopeAppId === autoScopeAppId && (
            <p className="mt-2 text-[11px] text-primary-600 dark:text-primary-300">
              We selected the only app connected to Aokie.
            </p>
          )}
        </fieldset>
        {embedded && <div className="hidden @4xl/newflow:block"><StarterPreview template={template} /></div>}
        </div>

        <div className="min-w-0 space-y-4">
        <fieldset>
          <legend className="mb-3 flex items-center gap-2 text-sm font-semibold text-gray-800 dark:text-slate-200"><span aria-hidden="true" className="flex h-6 w-6 items-center justify-center rounded-full bg-gray-100 text-xs text-gray-500 dark:bg-slate-800 dark:text-slate-400">3</span> Choose a starting point</legend>
          <div className="grid grid-cols-1 gap-2 @md/newflow:grid-cols-2 @4xl/newflow:grid-cols-1">
            {visibleTemplates.map((t) => {
              const active = t.id === template.id;
              const Icon = TEMPLATE_ICON[t.id] ?? FileText;
              return (
                <button
                  key={t.id}
                  type="button"
                  onClick={() => pickTemplate(t)}
                  aria-pressed={active}
                  className={cn(
                    'group relative flex items-center gap-3 rounded-xl border p-3 text-left transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500',
                    active
                      ? 'border-primary-400 bg-primary-50/70 ring-1 ring-primary-400/40 dark:border-primary-500/60 dark:bg-primary-500/10 dark:ring-primary-500/30'
                      : 'border-gray-200 hover:border-gray-300 hover:bg-gray-50 dark:border-slate-700 dark:hover:border-slate-600 dark:hover:bg-slate-800/50',
                  )}
                >
                  <span
                    className={cn(
                      'mt-0.5 flex h-9 w-9 flex-none items-center justify-center rounded-lg transition-colors',
                      active
                        ? 'bg-primary-600 text-primary-foreground'
                        : 'bg-gray-100 text-gray-500 group-hover:text-gray-700 dark:bg-slate-700 dark:text-slate-300 dark:group-hover:text-white',
                    )}
                  >
                    <Icon className="h-5 w-5" />
                  </span>
                  <span className="min-w-0 flex-1">
                    <span className="flex items-center gap-1.5">
                      <span className={cn('block break-words text-sm font-semibold', active ? 'text-primary-800 dark:text-primary-200' : 'text-gray-900 dark:text-white')}>
                        {t.name}
                      </span>
                      {active && <Check className="h-3.5 w-3.5 flex-none text-primary-600 dark:text-primary-400" />}
                    </span>
                    <span className="mt-0.5 block text-xs leading-5 text-gray-600 dark:text-slate-400">{t.summary}</span>
                    {t.appHint && (
                      <span className="mt-1 inline-flex items-center gap-1 text-xs font-medium text-slate-600 dark:text-slate-400">
                        <Plug className="h-2.5 w-2.5" /> {t.appHint}
                      </span>
                    )}
                  </span>
                </button>
              );
            })}
          </div>
        </fieldset>

        <details className={cn('text-sm text-slate-600 dark:text-slate-300', embedded && '@4xl/newflow:hidden')}>
          <summary className="mb-2 cursor-pointer text-primary-700 dark:text-primary-300">Preview the {template.flowJson.nodes.length} starting steps</summary>
          <StarterPreview template={template} />
        </details>

        {connectorUnavailable && <p role="alert" className="rounded-xl bg-amber-50 p-4 text-sm text-amber-800 dark:bg-amber-500/10 dark:text-amber-200">Choose an app with Aokie access for this template, or select a different starting point.</p>}
        </div>
        </div>
      </form>
  );
  if (embedded) return (
    <section className="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm dark:border-slate-700 dark:bg-slate-900">
      {/* A panel's small title and one line about it: the section's name is in the page's
          navigation already, so there is no banner over the first field. */}
      <div className="px-4 pt-4 sm:px-6 sm:pt-5">
        <h2 className="text-lg font-semibold tracking-tight text-gray-900 dark:text-white">New flow</h2>
        <p className="mt-1 text-xs leading-5 text-gray-500 dark:text-slate-400">Nothing runs until you test the flow or connect a trigger.</p>
      </div>
      {content}
      <div className="border-t border-gray-100 bg-gray-50/70 px-4 py-3 dark:border-slate-800 dark:bg-slate-800/30 sm:px-5">{footer}</div>
    </section>
  );
  return (
    <Modal isOpen={isOpen} onClose={() => { if (!creating) onClose(); }} title="Create an automation"
      description="Choose a starting point. Then add steps, test the result and connect a trigger." size="xl" footer={footer}>
      {content}
    </Modal>
  );
}

function ScopeButton({ active, label, description, icon: Icon, onClick }: {
  active: boolean;
  label: string;
  description: string;
  icon: LucideIcon;
  onClick: () => void;
}) {
  return (
    <button
      type="button"
      onClick={onClick}
      aria-pressed={active}
      className={cn(
        'group flex items-start gap-3 rounded-xl border p-3 text-left transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500',
        active
          ? 'border-primary-400 bg-primary-50/70 ring-1 ring-primary-400/40 dark:border-primary-500/60 dark:bg-primary-500/10 dark:ring-primary-500/30'
          : 'border-gray-200 hover:border-gray-300 hover:bg-gray-50 dark:border-slate-700 dark:hover:border-slate-600 dark:hover:bg-slate-800/50',
      )}
    >
      <span
        className={cn(
          'mt-0.5 flex h-8 w-8 flex-none items-center justify-center rounded-lg transition-colors',
          active
            ? 'bg-primary-600 text-primary-foreground'
            : 'bg-gray-100 text-gray-500 group-hover:text-gray-700 dark:bg-slate-700 dark:text-slate-300 dark:group-hover:text-white',
        )}
      >
        <Icon className="h-4 w-4" />
      </span>
      <span className="min-w-0 flex-1">
        <span className={cn('block break-words text-sm font-semibold', active ? 'text-primary-800 dark:text-primary-200' : 'text-gray-900 dark:text-white')}>
          {label}
        </span>
        <span className="mt-0.5 block text-xs leading-relaxed text-gray-500 dark:text-slate-400">{description}</span>
      </span>
      {active && <Check className="mt-1 h-3.5 w-3.5 flex-none text-primary-600 dark:text-primary-400" />}
    </button>
  );
}
