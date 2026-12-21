// @vitest-environment jsdom
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { expect, it, vi } from 'vitest';
import { RoadRequestReview } from './RoadRequestReview';
import { reconciliation, type Delivery } from './workspaceModel';

(globalThis as Record<string,unknown>).IS_REACT_ACT_ENVIRONMENT=true;

it('binds local road details to the reviewed version and rejects out of section values',async()=>{
  const parent=document.createElement('div');
  const root=createRoot(parent);
  const event: Delivery={id:'event', resource_id:'action', code:'ACTION-1', kind:'road.requested', status:'review',
    reviewToken:'approved-version', receipt:null, attempts:0, failure_code:null, retry_at:null, date:null};
  const run=vi.fn(async()=>{});
  const mount=async(row:Delivery)=>act(async()=>root.render(<RoadRequestReview key={row.reviewToken} event={row} section="SEC-N1"
    bounds={{start:100,end:500}} busy={false} run={run}/>));
  const first=()=>parent.querySelector('button')!;
  const edit=async(value:string)=>act(async()=>{
    const input=parent.querySelector('input')!;
    Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,'value')!.set!.call(input,value);
    input.dispatchEvent(new Event('input',{bubbles:true}));
  });
  try {
    await mount({...event,reviewToken:undefined});
    expect(first().disabled).toBe(true);
    await mount(event);
    await act(async()=>first().click());
    expect(first().disabled).toBe(true);
    const [category,severity]=parent.querySelectorAll('select');
    await act(async()=>{
      category.value='corrugations';
      category.dispatchEvent(new Event('change',{bubbles:true}));
    });
    await act(async()=>{
      severity.value='low';
      severity.dispatchEvent(new Event('change',{bubbles:true}));
    });
    for (const value of ['99','501','100.5','1e2']) {
      await edit(value);
      expect(first().disabled).toBe(true);
    }
    await edit('100');
    expect(first().disabled).toBe(false);
    await act(async()=>first().click());
    expect(run).toHaveBeenCalledWith('approve',{event:'event',confirm:'event',reviewToken:'approved-version',
      road:{category:'corrugations',severity:'low',metres:100}});
    await mount({...event,reviewToken:'changed'});
    expect(parent.querySelector('input')).toBeNull();
    expect(reconciliation([event])[0]).toContain('Road request ID');
  } finally {
    await act(async()=>root.unmount());
  }
});
