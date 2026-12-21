import { useState } from 'react';
import type { Inspection } from './workspaceModel';

const states: Record<string,string> = {
  unsent:'No request sent', review:'Waiting for owner review', accepted:'Approved for reservation',
  recover:'Booking found · receipt pending', delivered:'Reservation recorded', reviewed:'Handoff acknowledged',
  rejected:'Request declined',
};

export function HireReview({ view, busy, act }: {
  view: Inspection;
  busy: boolean;
  act: (operation: string, values: Record<string,unknown>) => Promise<void>;
}) {
  const [reason,setReason]=useState('');
  const [confirm,setConfirm]=useState(false);
  const { stock,hireStatus,hireSide,canRespond,token,firstDay,lastDay,quantity,component,kit,zone,
    loadRef,eta,booking,failure,attempts }=view.state;
  if (!hireStatus || !token) return <p>Refresh to check the current request.</p>;
  const send=(op:string)=>{
    setConfirm(false);
    void act(op,{confirm:token,...(op==='decline'?{reason}:{})});
  };
  const button='rounded-lg min-h-10 px-4 py-2 font-semibold text-sm disabled:opacity-50 focus-visible:outline-2 ';
  const primary=button+'bg-primary-700 text-white hover:bg-primary-800';
  const secondary=button+'border border-slate-400';
  const receiver=hireSide==='receiver';
  return <section className="space-y-4 rounded-xl border border-slate-300 p-4 dark:border-slate-700">
    <header>
      <p className="text-sm text-slate-600 dark:text-slate-300">{stock?'Internal equipment':'Courier handoff'}</p>
      <h4 className="font-semibold">{states[hireStatus] ?? 'Check current request'}</h4>
    </header>
    {stock && quantity && <dl className="grid gap-3 text-sm sm:grid-cols-2">
      <div><dt>Kit and component</dt><dd className="break-all font-medium">{kit} · {component}</dd></div>
      <div><dt>Quantity</dt><dd className="font-medium">{quantity} each</dd></div>
      <div><dt>First day</dt><dd className="font-medium">{firstDay}</dd></div>
      <div><dt>Last day included</dt><dd className="font-medium">{lastDay}</dd></div>
      <div><dt>Site time zone</dt><dd>{zone}</dd></div>
      <div><dt>Charge and deposit</dt><dd>None</dd></div>
      {receiver && booking && <div><dt>Equipment booking</dt><dd className="font-semibold">#{booking}</dd></div>}
    </dl>}
    {!stock && loadRef && <dl className="space-y-2 text-sm">
      <div><dt>Load reference for this stop</dt><dd className="break-all font-mono text-xs">{loadRef}</dd></div>
      {receiver && eta && <div><dt>Local delivery time</dt>
        <dd><time dateTime={eta.utc}>{new Date(eta.utc).toLocaleString(undefined,{timeZone:eta.zone})}</time> · {eta.zone}</dd></div>}
    </dl>}
    <p className="text-sm text-slate-600 dark:text-slate-300">{stock
      ? 'Equipment Hire checks availability when reserving. The party customer and their payment details stay private.'
      : 'The courier keeps the address and timing. Acknowledging this message leaves the run, driver and goods unchanged.'}</p>
    {hireStatus==='accepted' && failure && <p role="alert">{failure==='reservation_conflict'
      ? 'Check available units and the mapped asset before retrying.'
      : 'Check the receiving app and refresh before retrying. A saved receipt can be recovered.'}</p>}
    {hireStatus==='rejected' && <p>Review the mapping and reconnect before requesting again.</p>}
    {!receiver && view.canPropose && <button className={primary} disabled={busy} onClick={()=>send('propose')}>
      {stock?'Request equipment review':'Send handoff for review'}</button>}
    {receiver && canRespond && hireStatus==='review' && <div className="flex flex-wrap gap-2">
      <button className={primary} disabled={busy} onClick={()=>send('approve')}>{stock?'Approve request':'Acknowledge handoff'}</button>
      <select aria-label="Reason for declining" disabled={busy} value={reason} onChange={e=>setReason(e.target.value)}
        className="min-h-10 rounded-lg border border-slate-300 bg-transparent px-2 text-sm dark:bg-slate-950">
        <option value="">Reason for declining</option>
        <option value="duplicate">Duplicate request</option>
        <option value="incorrect_mapping">Incorrect match</option>
        <option value="ineligible">Unavailable</option>
        <option value="declined">No longer needed</option>
      </select>
      <button className={secondary} disabled={busy || !reason} onClick={()=>send('decline')}>Decline request</button>
    </div>}
    {stock && receiver && canRespond && hireStatus==='accepted' && ((attempts??0)>=5
      ? <p>Retry limit reached. Check the booking history before reconnecting.</p>
      : confirm ? <div className="space-y-2">
        <p>Reserve {quantity} units of {view.map.destination.code} through {lastDay} for this depot?</p>
        <div className="flex flex-wrap gap-2">
          <button className={primary} disabled={busy} onClick={()=>send('reserve')}>Confirm reservation</button>
          <button className={secondary} disabled={busy} onClick={()=>setConfirm(false)}>Cancel</button>
        </div>
      </div> : <button className={primary} disabled={busy} onClick={()=>setConfirm(true)}>Reserve equipment</button>)}
    {stock && receiver && canRespond && hireStatus==='recover' && <button className={primary} disabled={busy}
      onClick={()=>send('reserve')}>Recover existing booking receipt</button>}
  </section>;
}
