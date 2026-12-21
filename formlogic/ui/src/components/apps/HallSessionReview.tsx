import { useState } from 'react';
import type { Inspection } from './workspaceModel';

const titles={
  ready:'Prepare an optional hall booking',
  accepted:'Confirm the one-off session',
  recover:'Session found in the hall calendar',
  delivered:'Session booked',
};
const input='mt-1 block w-full rounded-lg border border-slate-400 bg-transparent px-3 py-2';
const button='min-h-10 rounded-lg bg-primary-700 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-800 disabled:opacity-50';

export function HallSessionReview({view,busy,act}:{
  view:Inspection;busy:boolean;act:(op:string,values:Record<string,unknown>)=>Promise<void>;
}) {
  const [group,setGroup]=useState('');
  const [title,setTitle]=useState('');
  const [checked,setChecked]=useState(false);
  const session=view.state.hallSession;
  if(!session || view.state.sending || view.state.requestStatus!=='reviewed') return null;
  const {status,token,canBook}=session;
  const titleSafe=/^[ -~]{1,160}$/.test(title.trim());
  const valid=/^[A-Z0-9._-]{1,40}$/.test(group.trim()) && titleSafe;
  const save=(op:string)=>{
    setChecked(false);
    void act(op,{confirm:token,...(op==='prepare_hall'?{groupCode:group.trim(),title:title.trim()}:{})});
  };
  return <section className="space-y-3 rounded-xl border border-slate-300 p-4 text-sm dark:border-slate-600">
    <h5 className="font-semibold">{titles[status]}</h5>
    <dl className="grid gap-3 sm:grid-cols-2">
      <div><dt>Hall space</dt><dd className="font-medium">{view.map.destination.code}</dd></div>
      <div><dt>{session.session_date} · {view.state.zone}</dt><dd className="font-medium">{session.start_time} – {session.end_time}</dd></div>
      {session.groupCode && <div><dt>Regular group</dt><dd>{session.groupCode}</dd></div>}
      {session.title && <div><dt>Session title</dt><dd className="break-words">{session.title}</dd></div>}
      {session.session_code && <div className="sm:col-span-2"><dt>Session code</dt><dd className="break-all font-mono">{session.session_code}</dd></div>}
    </dl>
    {status!=='delivered' && !canBook && <p>Booking commands are disabled.</p>}
    {canBook && status==='ready' && <>
      <p>Enter an active group from Community Hall Bookings. Use a title that the group can see. FormLogic saves these details for the hall owner. Preparing a session locks the details and leaves the space available until confirmation.</p>
      <div className="grid gap-3 sm:grid-cols-2">
        <label>Regular group code<input className={input} value={group} disabled={busy} maxLength={40} onChange={e=>setGroup(e.target.value.toUpperCase())}/></label>
        <label>Session title<input className={input} value={title} disabled={busy} maxLength={160} onChange={e=>setTitle(e.target.value)}/></label>
      </div>
      <p role={title.trim() && !titleSafe?'alert':undefined}>The hall connection currently supports titles with unaccented English letters, numbers, spaces and basic punctuation only.</p>
      <button type="button" className={button} disabled={busy || !valid} onClick={()=>save('prepare_hall')}>Prepare session for confirmation</button>
    </>}
    {canBook && status==='accepted' && <>
      <p>The hall will check availability again. Handle any fees separately in the hall app.</p>
      <label className="flex items-start gap-2">
        <input className="mt-1" type="checkbox" checked={checked} disabled={busy} onChange={e=>setChecked(e.target.checked)}/>
        I checked the group, title, space and local time and approve this booking.
      </label>
      <button type="button" className={button} disabled={!checked || busy} onClick={()=>save('book_hall')}>Book one session</button>
    </>}
    {canBook && status==='recover' && <>
      <p>The hall already saved this session. Restore the receipt to finish.</p>
      <button type="button" className={button} disabled={busy} onClick={()=>save('recover_hall')}>Restore booking receipt</button>
    </>}
    {status==='delivered' && <p>Use this session code in Community Hall Bookings for changes or cancellation.</p>}
  </section>;
}
