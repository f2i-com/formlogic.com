import {useState} from 'react';
import type {AssessmentOptions, Delivery} from './workspaceModel';

const control='mt-1 block min-h-10 w-full rounded-lg border border-slate-300 bg-white px-2 dark:border-slate-600 dark:bg-slate-950';
const button='min-h-10 rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium disabled:opacity-50 dark:border-slate-600';

type Props = {
  event:Delivery; machine:string; options:AssessmentOptions; busy:boolean;
  run:(operation:string,data:Record<string,unknown>)=>Promise<void>;
};

export function RebuildApproval({event,machine,options,busy,run}:Props) {
  const [open,setOpen]=useState(false);
  const [coreId,setCoreId]=useState('');
  const [code,setCode]=useState('');
  const [opened,setOpened]=useState('');
  const core=options.components.find(c=>c.id===coreId);
  const fault=options.faults.find(f=>f.code===code);
  const omitFault=code==='-';
  if (!options.components.length) return <p className="w-full text-sm">
    No eligible removed cores for {machine}. Check the fitment history in Component Rebuilds, then refresh.
  </p>;
  if (!open) return <button type="button" className={button} disabled={busy || !event.reviewToken}
    onClick={()=>setOpen(true)}>Choose component for assessment</button>;
  const valid=core && (fault || omitFault) && opened>=core.removed && opened<=options.today && event.reviewToken;
  return <fieldset disabled={busy} className="w-full min-w-0 space-y-3 rounded-lg bg-slate-50 p-3 text-sm dark:bg-slate-800">
    <legend className="px-1 font-semibold">Internal assessment for {machine}</legend>
    <p>Match action {event.code} to the serial removed from this machine. Check the fault yourself. Shift notes stay private.</p>
    <div className="grid min-w-0 gap-3 sm:grid-cols-2">
      <label className="sm:col-span-2">Removed core<select className={control} value={coreId} onChange={e=>{
        setCoreId(e.target.value);setCode('');setOpened('');
      }}>
        <option value="">Choose a serial</option>
        {options.components.map(c=><option key={c.id} value={c.id}>{c.code} · {c.label} · Removed {c.removed}</option>)}
      </select></label>
      <label>Workshop fault<select className={control} value={code} onChange={e=>setCode(e.target.value)}>
        <option value="">Choose a code or omit</option>
        {options.faults.map(f=><option key={f.code} value={f.code}>{f.code}</option>)}
        <option value="-">Record without a fault code</option>
      </select></label>
      <label>Opening date<input type="date" className={control} min={core?.removed} max={options.today}
        value={opened} onChange={e=>setOpened(e.target.value)}/></label>
    </div>
    <p>Approval queues one internal rebuild for assessment. Delivery moves the selected core into rebuild.
      The shift action stays open and requires a separate safety review.</p>
    <div className="flex flex-wrap gap-2">
      <button type="button" className={button+' bg-primary-700 text-white'} disabled={!valid} onClick={()=>{
        if (valid) void run('approve',{event:event.id,confirm:event.id,reviewToken:event.reviewToken,assessment:{
          component:core.id,componentVersion:core.version,fitment:core.fitment,fitmentVersion:core.fitmentVersion,
          opened,faultCode:fault?.code??'',faultVersion:fault?.version??0,omitFault,
        }});
      }}>Approve and queue assessment</button>
      <button type="button" className={button} onClick={()=>{setOpen(false);setCoreId('');setCode('');setOpened('');}}>Cancel</button>
    </div>
  </fieldset>;
}
