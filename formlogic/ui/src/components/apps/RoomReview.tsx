import { useState } from 'react';
import type { Inspection } from './workspaceModel';

const progress: Record<string, string> = {
  unsent: 'No request sent',
  review: 'Waiting for AV review',
  reviewed: 'Request acknowledged',
  rejected: 'Request declined',
};

export function RoomReview({ view, busy, act }: {
  view: Inspection;
  busy: boolean;
  act: (operation: string, values: Record<string,unknown>) => Promise<void>;
}) {
  const { avStatus, avSide, references, canRespond } = view.state;
  const [reason,setReason] = useState('');
  const data = references?.[0];
  const clock = (key: string) => {
    const value = data?.[key];
    if (!value || typeof value !== 'object') return 'Unavailable';
    return new Date(value.utc).toLocaleString(undefined, {
      timeZone: value.zone, weekday: 'short', month: 'short', day: 'numeric', year: 'numeric',
      hour: '2-digit', minute: '2-digit', timeZoneName: 'short',
    });
  };
  const submit = (operation: string) => void act(operation, {confirm:view.digest,...(operation==='decline'?{reason}:{})});
  const button = 'min-h-10 rounded-lg px-4 py-2 text-sm font-semibold focus-visible:outline-2 disabled:opacity-50 ';
  return <section className="space-y-3 rounded-xl border border-slate-200 p-4 dark:border-slate-700">
    <h4 className="font-semibold">{progress[avStatus ?? ''] ?? 'Room AV review'}</h4>
    {data ? <dl className="grid gap-3 text-sm sm:grid-cols-2">
      <div><dt>Starts</dt><dd className="font-medium">{clock('start_at')}</dd></div>
      <div><dt>Ends</dt><dd className="font-medium">{clock('end_at')}</dd></div>
      <div className="sm:col-span-2"><dt>Booking reference for this link</dt>
        <dd className="break-all font-mono text-xs">{String(data.booking_ref ?? '')}</dd></div>
    </dl> : <p>Send a request from the booking app to see its time here.</p>}
    <p className="text-sm text-slate-600 dark:text-slate-300">The AV team still schedules equipment checks in the receiving app. This review leaves both calendars unchanged.</p>
    {avSide==='sender' && view.canPropose &&
      <button className={button+'bg-primary-700 text-white'} disabled={busy} onClick={()=>submit('propose')}>Send AV check request</button>}
    {avSide==='receiver' && canRespond && <div className="flex flex-wrap gap-2">
      <button className={button+'bg-primary-700 text-white'} disabled={busy} onClick={()=>submit('acknowledge')}>Acknowledge request</button>
      <select aria-label="Reason for declining" value={reason} onChange={event=>setReason(event.target.value)}
        className="min-h-10 rounded-lg border border-slate-300 bg-transparent px-2 text-sm dark:bg-slate-950">
        <option value="">Reason for declining</option>
        <option value="duplicate">Duplicate request</option>
        <option value="incorrect_mapping">Wrong room</option>
        <option value="ineligible">Unavailable</option>
        <option value="declined">Check unnecessary</option>
      </select>
      <button className={button+'border border-slate-400'} disabled={busy || !reason} onClick={()=>submit('decline')}>Decline request</button>
    </div>}
  </section>;
}
