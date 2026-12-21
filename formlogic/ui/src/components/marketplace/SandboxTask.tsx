import { useState } from 'react';
import { measurePilot } from '../../lib/pilotMetrics';

const tasks: Record<string, [string, string]> = {
  'fl-111-mine-shift-handover': ['Review a shift change', 'Open the handover preview. Four unresolved actions should be offered for carry-over. Close it without submitting.'],
  'fl-112-quarry-weighbridge-dockets': ['Reconcile dispatched tonnes', 'Open daily reconciliation and compare product and truck totals. Both should show 100 t active, with 10 t voided separately.'],
  'fl-113-mining-component-rebuilds': ['Trace an outside rebuild', 'Open the sample rebuilds and find the open job. You should see its component and outside workshop.'],
  'fl-115-ore-stockpile-reconciliation': ['Inspect a stockpile', 'Open the sample site and select one of its five stockpiles. Compare the recorded movements with the calculated balance for the period.'],
  'fl-116-haul-road-maintenance': ['Check a grader work order', 'Open DEMO-WO-301. It should link two defect reports on the first section. The next section’s report stays separate.'],
  'fl-117-heavy-equipment-standby': ['Check overlapping stoppages', 'Compare the sample stoppages starting at 08:00 and 08:10. Together they should account for 40 minutes of downtime.'],
};

export function SandboxTask({ slug, onDismiss, onInstall }: { slug: string; onDismiss: () => void; onInstall?: () => void }) {
  const [step, setStep] = useState<'offered' | 'started' | 'dismissed'>('offered');
  const task = tasks[slug];
  if (!task || step === 'dismissed') return null;
  const path = '/packs/' + encodeURIComponent(slug);
  return (
    <aside aria-label="Sample task" className="space-y-2 border-b border-slate-200 bg-primary-50 px-4 py-3 text-sm text-slate-800 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100">
      <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
        <button type="button" aria-expanded={step === 'started'} className="font-semibold underline underline-offset-4" onClick={() => {
          if (step === 'started') setStep('offered');
          else {
            setStep('started');
            measurePilot('sample', slug);
          }
        }}>{step === 'started' ? 'Hide task' : 'Try a task'} · {task[0]}</button>
        <a className="underline underline-offset-4" onClick={onInstall} href={(window.location.pathname === path ? '' : path) + '#install-app'}>Install your own copy</a>
        <button type="button" className="ml-auto underline underline-offset-4" onClick={() => { setStep('dismissed'); onDismiss(); }}>Dismiss task</button>
      </div>
      {step === 'started' && <p role="status">{task[1]}</p>}
      <p className="text-xs leading-5">Use fictional data only. Reset sandbox replaces this entire temporary copy. Reset Demo Data inside the app only resets its sample records.</p>
    </aside>
  );
}
