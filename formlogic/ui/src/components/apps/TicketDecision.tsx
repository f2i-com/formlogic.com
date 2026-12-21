import { Link } from 'react-router-dom';
import { softnWorkspacePath } from '../../lib/hostedAppPaths';
import type { Inspection } from './workspaceModel';

const button='min-h-10 rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium disabled:opacity-50 dark:border-slate-600';
type Props={
  view:Inspection; destination:string; busy:boolean;
  act:(operation:string,data:Record<string,unknown>)=>Promise<void>;
};

export function TicketDecision({view,destination,busy,act}:Props) {
  const state=view.state;
  const status=state.ticketStatus;
  const waiting=busy || !state.token || !!state.retryAt && state.retryAt>view.asOf;
  const send=(op:string)=>void act(op,{confirm:state.token});
  return <div className="space-y-3 break-words rounded-xl border border-slate-200 p-4 text-sm dark:border-slate-700">
    <h4 className="font-medium">Internal support ticket · {status}</h4>
    {state.subject && <>
      <p>{state.subject}</p>
      <p>Client {view.map.destination.code} · {state.category} · {state.priority} priority</p>
      <p>IT Support uses the client’s local primary contact. This creates no time entry or invoice.</p>
    </>}
    {status==='unsent' && !state.sending && <p>The sender has not released this issue.</p>}
    {view.canPropose && <button className={button} disabled={waiting} onClick={()=>send('propose')}>Send for ticket review</button>}
    {state.sending && ['accepted','review','recover'].includes(status??'') &&
      <p>Continue in <Link className="underline" to={softnWorkspacePath(destination)}>IT Support</Link> to review or post this ticket.</p>}
    {state.canRespond && status==='review' && <div className="flex flex-wrap gap-2">
      <button className={button} disabled={waiting} onClick={()=>send('approve')}>Approve internal ticket</button>
      <button className={button} disabled={waiting} onClick={()=>void act('decline',{confirm:state.token,reason:'declined'})}>Decline request</button>
    </div>}
    {state.canRespond && (status==='accepted' || status==='recover') &&
      <button className={button+' bg-primary-700 text-white'} disabled={waiting} onClick={()=>send('openTicket')}>
        {status==='recover'?'Recover ticket receipt':'Create approved ticket'}
      </button>}
    {status==='delivered' && <p>Ticket {state.ticketCode} opened in IT Support.</p>}
    {status==='conflict' && <p role="alert">Delivery stopped. Check the approved record and ticket number in both apps.</p>}
    {state.retryAt && <p>Refresh to retry after {new Date(state.retryAt*1000).toLocaleTimeString()}.</p>}
  </div>;
}
