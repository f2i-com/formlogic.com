import { useState } from 'react';
import { ArrowRight, RotateCcw, ShieldCheck } from 'lucide-react';
import { tonnes } from './workspaceModel';

const steps = [
  ['Review outbound docket', 'An 18.000 t docket is waiting at the weighbridge.'],
  ['Approve dispatch', 'Check the matching product and source stockpile. The actual stock is unchanged.'],
  ['Review void', 'Movement 001 is posted. The original docket has now been voided.'],
  ['Approve return', 'A linked return is ready. Movement 001 remains in the history.'],
  ['', 'Movement 002 returned the material. Both entries remain visible.'],
];

/** Isolated teaching example. No SDK, API, browser storage, guest identities or business grants. */
export function MiningExample() {
  const [stock,setStock]=useState(false);
  const [step,setStep]=useState(0);
  const [proposed,setProposed]=useState(false);
  const [shift,setShift]=useState(1);
  const actual=step<2 || step===4?100000:82000;
  const proposedKg=step===1?82000:step===3?100000:actual;
  const quiet='rounded-lg border border-current aria-pressed:bg-indigo-600 aria-pressed:text-white aria-pressed:border-indigo-600 px-3 py-2 text-sm font-semibold disabled:opacity-50';
  return <section aria-label="Mining workflow example" className="my-8 min-w-0 rounded-3xl border border-indigo-400/40 bg-indigo-400/5 p-5 sm:p-7">
    <div className="flex flex-wrap items-center justify-between gap-3">
      <strong className="inline-flex items-center gap-2 text-sm"><ShieldCheck aria-hidden="true" size={18}/> Fictional site · Local example</strong>
      <button className="inline-flex items-center gap-2 text-sm" type="button" onClick={()=>{setShift(1);setProposed(false);setStep(0);}}>
        <RotateCcw aria-hidden="true" size={15}/>Reset example</button>
    </div>
    <h2>Follow one record across two apps</h2>
    <p>Only this page changes. These examples use sample values and never connect an installed app.</p>
    <div className="my-4 flex flex-wrap gap-2">
      <button className={quiet} type="button" aria-pressed={!stock} onClick={()=>setStock(false)}>Shift handover</button>
      <button className={quiet} type="button" aria-pressed={stock} onClick={()=>setStock(true)}>Stock reconciliation</button>
    </div>
    <div className="rounded-2xl border border-indigo-400/30 p-4 sm:p-6">
      {stock ? <>
        <strong>Site A · Quarry aggregate · Docket 00012</strong>
        <div aria-live="polite">
          <dl className="my-5 grid grid-cols-1 gap-3 sm:grid-cols-2">
            {[['Actual stock',actual],['Proposed stock',proposedKg]].map(([key,value])=>
              <div key={key}><dt className="text-sm">{key}</dt><dd className="text-3xl font-bold tabular-nums">{tonnes(Number(value))}</dd></div>)}
          </dl>
          <p>{steps[step][1]}</p>
          {step>=2 && <p>001 · Dispatch to holding pile · −18.000&nbsp;t</p>}
          {step===4 && <p>002 · Return from holding pile · +18.000&nbsp;t</p>}
        </div>
        {step<4 && <button className="industry-button mt-4" type="button" onClick={()=>setStep(Math.min(4,step+1))}>{steps[step][0]}<ArrowRight aria-hidden="true" size={16}/></button>}
      </> : <>
        <strong>Site A · CAT-793F-04 · Bearing inspection</strong>
        <div className="my-4 space-y-2" aria-live="polite">
          <p>Raised on shift 1 by Alex. Now on shift {shift} with {shift===1?'Alex':'Sam'}.</p>
          <p>Action open · {proposed?'1 rebuild proposal awaiting review':'No rebuild requested'}</p>
          <p>A rebuild cannot release the machine or close this safety action.</p>
        </div>
        <div className="flex flex-wrap gap-3">
          <button type="button" className="industry-button" disabled={proposed} onClick={()=>setProposed(true)}>{proposed?'Proposal recorded':'Propose a rebuild'}</button>
          <button type="button" className={quiet} disabled={shift===3} onClick={()=>setShift(Math.min(3,shift+1))}>Carry to next shift</button>
        </div>
      </>}
    </div>
  </section>;
}
