import {useEffect, useState} from 'react';
import {listFaultCodes, saveFaultCode, type FaultCode} from '../api';

/** Owner settings only. Retired codes remain available for historical receipts. */
export function FaultCodes() {
  const [codes,setCodes]=useState<FaultCode[]>([]);
  const [name,setName]=useState('');
  const [busy,setBusy]=useState(true);
  const [message,setMessage]=useState('');
  const [failed,setFailed]=useState(false);
  const [refresh,setRefresh]=useState(0);
  useEffect(()=>{
    let current=true;
    setBusy(true);
    setFailed(false);
    void listFaultCodes().then(rows=>{
      if (current) setCodes(rows);
    }).catch(()=>{
      if (current) setFailed(true);
    }).finally(()=>{
      if (current) setBusy(false);
    });
    return ()=>{current=false;};
  },[refresh]);
  const valid=/^[A-Z0-9][A-Z0-9_-]{0,31}$/.test(name);
  const exists=codes.some(row=>row.code===name);
  async function change(code:string,active:boolean,version:number) {
    if (busy || failed) return;
    setBusy(true);
    setMessage('');
    try {
      await saveFaultCode({code,active,version});
      if (!version) setName('');
      setMessage(code+(active?' is active.':' is retired.'));
    } catch {
      setMessage('Could not save this change. Review the latest codes before trying again.');
    } finally {
      setRefresh(value=>value+1);
    }
  }
  return <section aria-labelledby="fault-heading" style={{marginTop:24}}>
    <h2 id="fault-heading" className="qr-card-title">Workshop fault codes</h2>
    <p>Choose which codes the owner can use when approving assessments from Shift Handover.
      Retiring a code preserves past jobs. Pending approvals using it need another review.</p>
    {failed ? <div role="alert">The workshop list is unavailable. <button type="button" className="qr-btn"
      onClick={()=>setRefresh(value=>value+1)}>Reload codes</button></div> : <>
      <form onSubmit={event=>{
        event.preventDefault();
        if (valid && !exists) void change(name,true,0);
      }}>
        <div className="qr-field">
          <label htmlFor="workshop-fault">New code</label>
          <input className="qr-input" id="workshop-fault" maxLength={32} aria-describedby="fault-format"
            disabled={busy} required value={name} onChange={e=>setName(e.target.value.toUpperCase())}/>
          <small id="fault-format">Use letters, numbers, underscores or hyphens. Start with a letter or number.</small>
          {exists && <span role="status">This code is already listed below.</span>}
        </div>
        <button className="qr-btn qr-btn-primary" type="submit" disabled={busy || !valid || exists}>Add code</button>
      </form>
      {!busy && !codes.length && <p>No codes configured. The reviewer can explicitly omit a code.</p>}
      {codes.map(row=><div key={row.code} className="qr-row-between" style={{marginTop:10,flexWrap:'wrap'}}>
        <span style={{overflowWrap:'anywhere'}}><strong>{row.code}</strong> · {row.active?'Active':'Retired'}</span>
        <button type="button" className="qr-btn" disabled={busy} aria-label={(row.active?'Retire ':'Restore ')+row.code}
          onClick={()=>void change(row.code,!row.active,row.version)}>{row.active?'Retire':'Restore'}</button>
      </div>)}
    </>}
    <p role="status">{busy?'Checking workshop codes…':message}</p>
  </section>;
}
