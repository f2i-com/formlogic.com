import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { Building2, ChevronRight, Pause } from 'lucide-react';
import { api } from '../../lib/api';
import { softnWorkspacePath } from '../../lib/hostedAppPaths';
import type { Overview, Page } from './workspaceModel';

interface Row {
  id:string; source:string; sourceName:string; destinationName:string; site:string;
  recipe:string; status:string; revision:number; expiresAt:number | null;
}
interface Directory extends Page<Row> { active:number; label:string; digest:string }
const button='inline-flex items-center gap-2 min-h-10 rounded-lg border border-slate-300 px-3 text-sm font-medium disabled:opacity-50 dark:border-slate-600';
const hint='text-sm text-slate-600 dark:text-slate-300';

export function BusinessConnections({app,overview,labels,refresh}:{
  app:string; overview:Overview; labels:Record<string,string>; refresh:()=>void;
}) {
  const [business,choose]=useState(overview.instances.find(i=>i.id===app)?.business || overview.businesses[0]?.id || '');
  const [page,setPage]=useState<Directory>();
  const [cursor,setCursor]=useState('');
  const [confirm,setConfirm]=useState(false);
  const [busy,setBusy]=useState(false);
  const [failure,setFailure]=useState(false);
  const [generation,reload]=useState(0);
  function change(businessId:string,after=''){
    setConfirm(false);setPage(undefined);setFailure(false);choose(businessId);setCursor(after);reload(n=>n+1);
  }
  useEffect(()=>{
    if(!business) return;
    let current=true;
    void api.workspace<Directory>(app,{operation:'directory',business,cursor}).then(res=>{
      if(!current) return;
      setFailure(!res.data);setPage(res.data);
    });
    return ()=>{current=false;};
  },[app,business,cursor,generation]);
  async function pause(){
    if(!page || busy) return;
    setBusy(true);
    const result=await api.workspace<{paused:number}>(app,{operation:'pause_business',business,confirm:page.digest});
    setBusy(false);setConfirm(false);
    if(!result.data){setFailure(true);setPage(undefined);return;}
    refresh();
  }
  return <div className="space-y-4">
    <div className="grid gap-3 sm:grid-cols-2">
      <label className="min-w-0 font-medium">Business group
        <select className="mt-1 block min-h-10 w-full rounded-lg border border-slate-300 bg-transparent px-2 dark:bg-slate-950" value={business} disabled={busy}
          onChange={e=>change(e.target.value)}>{overview.businesses.map(i=><option value={i.id} key={i.id}>{i.label}</option>)}</select>
      </label>
      <p className={hint}>Review the connections you own across all sites. Open a source app to inspect its permissions, approvals and activity.</p>
    </div>
    {failure ? <div role="alert">Access or configuration changed. <button className={button} onClick={()=>change(business)}>Refresh list</button></div>
      : !page ? <p role="status">Checking connections…</p> : <>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h4 className="flex items-center gap-2 font-semibold"><Building2 aria-hidden className="size-4"/>{page.label} · {page.active} active links</h4>
        {page.active>0 && <button className={button} onClick={()=>setConfirm(true)} disabled={busy}><Pause aria-hidden className="size-4"/>Pause all in this business</button>}
      </div>
      {confirm && <div className="space-y-3 rounded-xl border border-amber-500 p-4">
        <p>Pause all {page.active} active links in {page.label}, including other pages? This stops linked reads and holds pending deliveries. Existing records and receipts stay in place. Each link needs a fresh preview before it can resume.</p>
        <div className="flex flex-wrap gap-2"><button className={button} disabled={busy} onClick={()=>void pause()}>Confirm business pause</button>
          <button className={button} disabled={busy} onClick={()=>setConfirm(false)}>Cancel</button></div>
      </div>}
      {!page.rows.length && <p className={hint}>No connections on this page.</p>}
      <ul className="divide-y divide-slate-200 rounded-xl border border-slate-200 dark:divide-slate-700 dark:border-slate-700">
        {page.rows.map(row=><li className="flex flex-wrap items-center justify-between gap-3 p-3" key={row.id}>
          <div className="min-w-0">
            <p className="font-medium">{row.sourceName} → {row.destinationName}</p>
            <p className={hint}>{overview.recipes[row.recipe]?.title??labels[row.recipe]??row.recipe} · {row.site} · Revision {row.revision}</p>
            {row.expiresAt!=null && <p className={hint}>Access ends {new Date(row.expiresAt*1000).toLocaleString()}</p>}
          </div>
          <Link className={button} to={softnWorkspacePath(row.source)+'?connection='+encodeURIComponent(row.id)}>
            <span>{row.status}</span> · Open <ChevronRight aria-hidden className="size-4"/>
          </Link>
        </li>)}
      </ul>
      <div className="flex flex-wrap gap-2">
        {cursor && <button className={button} disabled={busy} onClick={()=>change(business)}>First page</button>}
        {page.next && <button className={button} disabled={busy} onClick={()=>change(business,page.next!)}>Next connections</button>}
      </div>
    </>}
  </div>;
}
