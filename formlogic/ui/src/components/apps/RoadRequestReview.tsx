import { useState } from 'react';
import type { Delivery, RoadBounds } from './workspaceModel';

const categories = [
  ['pothole_rutting','Potholes or rutting'], ['corrugations','Corrugations'],
  ['windrow_berm','Windrow or berm'], ['drainage_washout','Drainage or washout'],
  ['dust_visibility','Dust or visibility'], ['spillage_rock','Spillage or rock'],
];
const control='mt-1 block min-h-10 w-full rounded-lg border border-slate-300 bg-white px-2 dark:border-slate-600 dark:bg-slate-950';
const button='min-h-10 rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium disabled:opacity-50 dark:border-slate-600';

type Props = {
  event: Delivery; bounds: RoadBounds; section: string; busy: boolean;
  run: (operation:string, data:Record<string,unknown>)=>Promise<void>;
};

export function RoadRequestReview({event,bounds,section,busy,run}: Props) {
  const [open,setOpen]=useState(false);
  const [category,setCategory]=useState('');
  const [severity,setSeverity]=useState('');
  const [position,setPosition]=useState('');
  const metres=Number(position);
  const valid=!!category && !!severity && /^\d+$/.test(position) && Number.isSafeInteger(metres)
    && metres>=bounds.start && metres<=bounds.end && !!event.reviewToken;
  if (!open) return <button type="button" className={button} disabled={busy || !event.reviewToken}
    onClick={()=>setOpen(true)}>Prepare road request</button>;
  return <fieldset className="w-full min-w-0 space-y-3 rounded-lg bg-slate-50 p-3 text-sm dark:bg-slate-800" disabled={busy}>
    <legend className="px-1 font-semibold">New road request for {section}</legend>
    <p>Check the issue at the site. Choose the local road assessment for action {event.code}. Shift notes stay private.</p>
    <div className="grid min-w-0 gap-3 sm:grid-cols-2">
      <label>Defect category<select className={control} value={category} onChange={e=>setCategory(e.target.value)}>
        <option value="">Choose a category</option>
        {categories.map(([value,label])=><option key={value} value={value}>{label}</option>)}
      </select></label>
      <label>Road severity<select className={control} value={severity} onChange={e=>setSeverity(e.target.value)}>
        <option value="">Choose severity</option>
        {['Low','Medium','High','Critical'].map(value=><option key={value} value={value.toLowerCase()}>{value}</option>)}
      </select></label>
      <label>Chainage in metres ({bounds.start}–{bounds.end})<input className={control} inputMode="numeric"
        value={position} onChange={e=>setPosition(e.target.value)} maxLength={6}/></label>
    </div>
    <p>Approval queues one open request with the action and original shift references. The road team reviews the issue. No work order, safety sign-off or shift closure is created.</p>
    <div className="flex flex-wrap gap-2">
      <button type="button" className={button+' bg-primary-700 text-white'} disabled={!valid}
        onClick={()=>void run('approve',{event:event.id,confirm:event.id,reviewToken:event.reviewToken,road:{category,severity,metres}})}>
        Approve and queue road request
      </button>
      <button type="button" className={button} onClick={()=>setOpen(false)}>Cancel</button>
    </div>
  </fieldset>;
}
