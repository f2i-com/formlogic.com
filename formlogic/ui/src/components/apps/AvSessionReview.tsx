import { useState } from 'react';
import type { Inspection } from './workspaceModel';

const input='mt-1 block w-full rounded-lg border border-slate-400 bg-transparent px-3 py-2';
const button='min-h-10 rounded-lg bg-primary-700 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-800 disabled:opacity-50';

export function AvSessionReview({view,busy,act}:{
  view:Inspection;busy:boolean;act:(op:string,values:Record<string,unknown>)=>Promise<void>;
}) {
  const [title,setTitle]=useState('');
  const [name,setName]=useState('');
  const [platform,setPlatform]=useState('');
  const [count,setCount]=useState('');
  const [checked,setChecked]=useState(false);
  const item=view.state.avSession;
  if (!item || view.state.sending || view.state.requestStatus!=='reviewed') return null;
  const {status,token,canBook}=item;
  const valid=[name,title,platform].every(x=>/^[ -~]+$/.test(x.trim())) && /^[1-9]\d{0,3}$/.test(count) && Number(count)<=2000;
  return <section className="space-y-3 rounded-xl border border-slate-300 p-4 text-sm dark:border-slate-600">
    <h5 className="font-semibold">{status==='delivered'?'AV checks scheduled':status==='recover'?'AV event found':'Schedule AV preparation'}</h5>
    <p>{view.map.destination.code} · {item.event_date??item.session_date} · {item.start_time} – {item.end_time} · {view.state.zone}</p>
    {status==='ready' && canBook && <>
      <p>Enter verified local details using unaccented English letters, numbers, spaces and basic punctuation. Preparing locks these details in FormLogic for the AV owner. The sender cannot see them.</p>
      <div className="grid gap-3 sm:grid-cols-2">
        <label>Event title<input className={input} value={title} maxLength={180} disabled={busy} onChange={e=>setTitle(e.target.value)}/></label>
        <label>Organiser name<input className={input} value={name} maxLength={140} disabled={busy} onChange={e=>setName(e.target.value)}/></label>
        <label>Attendee count<input className={input} value={count} type="number" min={1} max={2000} disabled={busy} onChange={e=>setCount(e.target.value)}/></label>
        <label>Conferencing platform<input className={input} value={platform} maxLength={80} disabled={busy} onChange={e=>setPlatform(e.target.value)}/></label>
      </div>
      <button type="button" className={button} disabled={!valid || busy} onClick={()=>void act('prepare_av',{confirm:token,
        title:title.trim(),organiser_name:name.trim(),attendee_count:Number(count),conferencing_platform:platform.trim()})}>Prepare AV checks</button>
    </>}
    {status!=='ready' && <>
      <p className="break-words">{item.title} · {item.organiser_name} · {item.attendee_count} attendees · {item.conferencing_platform}</p>
      <p>Prep starts at {item.prep_check_time}. Room checklist · {item.checks?.join(', ')}</p>
      <p className="break-all">Event code · {item.event_code}</p>
    </>}
    {status==='accepted' && canBook && <>
      <label className="flex items-start gap-2"><input type="checkbox" checked={checked} disabled={busy} onChange={e=>setChecked(e.target.checked)}/>
        I checked the room, times, local details and checklist. Schedule one AV event with these pending checks.</label>
      <button type="button" className={button} disabled={!checked || busy} onClick={()=>{setChecked(false);void act('book_av',{confirm:token});}}>Schedule AV event</button>
    </>}
    {status==='recover' && canBook && <button type="button" className={button} disabled={busy} onClick={()=>void act('recover_av',{confirm:token})}>Restore event receipt</button>}
    {status==='delivered' && <p>Use the event code in the AV app to perform the checks.</p>}
  </section>;
}
