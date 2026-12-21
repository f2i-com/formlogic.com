// @vitest-environment jsdom
import {act} from 'react';
import {createRoot} from 'react-dom/client';
import {expect,it,vi} from 'vitest';
import {RebuildApproval} from './RebuildApproval';
import {reconciliation,type Delivery} from './workspaceModel';

(globalThis as Record<string,unknown>).IS_REACT_ACT_ENVIRONMENT=true;

it('needs an explicit core, local fault choice and date in range, then clears the selection after changes',async()=>{
  const parent=document.createElement('div');
  const root=createRoot(parent);
  const event:Delivery={id:'request',resource_id:'action',code:'A-1',kind:'rebuild.requested',status:'review',
    reviewToken:'v1',receipt:null,attempts:0,failure_code:null,retry_at:null,date:null};
  const core={id:'part',code:'M1',label:'Motor',version:2,fitment:'F2',fitmentVersion:3,removed:'2026-04-11'};
  const options={today:'2026-04-13',components:[core],faults:[{code:'HOT',version:4}]};
  const run=vi.fn(async()=>{});
  const mount=async(row:Delivery)=>act(async()=>root.render(<RebuildApproval key={row.reviewToken} event={row}
    machine="CAT-1" options={options} run={run} busy={false}/>));
  const first=()=>parent.querySelector('button')!;
  const choose=async(i:number,value:string)=>act(async()=>{
    const select=parent.querySelectorAll('select')[i];
    select.value=value;
    select.dispatchEvent(new Event('change',{bubbles:true}));
  });
  const edit=async(value:string)=>act(async()=>{
    const date=parent.querySelector('input')!;
    Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,'value')!.set!.call(date,value);
    date.dispatchEvent(new Event('input',{bubbles:true}));
  });
  try {
    await mount(event);
    await act(async()=>first().click());
    expect(first().disabled).toBe(true);
    await choose(0,'part');
    await edit('2026-04-12');
    expect(first().disabled).toBe(true);
    await choose(1,'HOT');
    for (const day of ['2026-04-10','2026-04-14']) {
      await edit(day);
      expect(first().disabled).toBe(true);
    }
    await edit('2026-04-11');
    expect(first().disabled).toBe(false);
    await act(async()=>first().click());
    const details={component:'part',componentVersion:2,fitment:'F2',fitmentVersion:3,opened:'2026-04-11'};
    expect(run).toHaveBeenCalledWith('approve',{event:'request',confirm:'request',reviewToken:'v1',
      assessment:{...details,faultCode:'HOT',faultVersion:4,omitFault:false}});
    await choose(1,'-');
    await act(async()=>first().click());
    expect(run).toHaveBeenLastCalledWith('approve',{event:'request',confirm:'request',reviewToken:'v1',
      assessment:{...details,faultCode:'',faultVersion:0,omitFault:true}});
    await mount({...event,reviewToken:'v2'});
    expect(parent.querySelector('input')).toBeNull();
    expect(reconciliation([event])[0]).toContain('Rebuild ID');
  } finally {
    await act(async()=>root.unmount());
  }
});
