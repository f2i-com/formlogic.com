// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { config, inspection, overview, preview } from '../../../scripts/workspace-ui/fixtures';
import WorkspaceConnections from './WorkspaceConnections';
import { HireReview } from './HireReview';
import type { Inspection } from './workspaceModel';

const workspace=vi.hoisted(()=>vi.fn());
vi.mock('../../lib/api',()=>({api:{workspace}}));
vi.mock('../../lib/pilotMetrics',()=>({measurePilot:vi.fn()}));
vi.mock('../app-runtime/reportPrint',()=>({printReportDocument:vi.fn()}));

(globalThis as Record<string,unknown>).IS_REACT_ACT_ENVIRONMENT=true;
const container=document.createElement('div');
let root:Root;
const run=vi.fn<(operation:string,data:Record<string,unknown>)=>Promise<void>>().mockResolvedValue(undefined);

function button(text:string) {
  return [...container.querySelectorAll('button')].find(b=>b.textContent?.startsWith(text));
}
async function click(text:string) {
  expect(button(text),text).toBeTruthy();
  await act(async()=>button(text)!.click());
}
async function select(label:string,value:string) {
  const element=[...container.querySelectorAll('label')].find(item=>item.textContent?.startsWith(label))!.querySelector('select')!;
  await act(async()=>{
    element.value=value;
    element.dispatchEvent(new Event('change',{bubbles:true}));
  });
}
async function input(field:HTMLInputElement,value:string) {
  await act(async()=>{
    Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,'value')!.set!.call(field,value);
    field.dispatchEvent(new Event('input',{bubbles:true}));
    field.dispatchEvent(new Event('change',{bubbles:true}));
  });
}
async function display(state:Inspection['state']) {
  const view={...inspection(),map:{source:{id:'1',code:'KIT01'},destination:{id:'2',code:'DEP01'}},
    state:{hireSide:'receiver' as const,canRespond:true,token:'review-token',...state}};
  await act(async()=>root.render(<HireReview view={view} busy={false} act={run}/>));
}

describe('internal equipment and courier owner checks',()=>{
  beforeEach(()=>{
    document.body.append(container);
    root=createRoot(container);
  });
  afterEach(async()=>{
    await act(async()=>root.unmount());
    container.remove();
    vi.clearAllMocks();
  });

  it('only requests consignment choices for the current ready load and resets stale matches',async()=>{
    const data=overview();
    data.links=[];
    const recipe={...data.recipes.stockpile,source:'party',destination:'courier',ownerOnly:true,hireReview:true,
      confirmSite:true,fields:['load_ref'],targetFields:['stop_ref','window_at'],effect:'Ready loads only.'};
    data.recipes={C005:recipe};
    data.instances=[{...data.instances[0],type:'party'},{...data.instances[1],type:'courier'}];
    workspace.mockImplementation(async (app,request)=>{
      if (!request?.operation) return {data};
      if (request.operation==='preview') return {data:{...preview(),...recipe}};
      if (request.operation==='choices') {
        const rows=request.instance===app
          ? [{id:'1',code:'LOAD01',label:'Ready'},{id:'2',code:'LOAD02',label:'Ready'}]
          : [{id:'stop'+request.reference,code:'REF'+request.reference,label:'Pending delivery'}];
        return {data:{rows,next:null}};
      }
      throw new Error(request.operation);
    });
    await act(async()=>root.render(<MemoryRouter><WorkspaceConnections app="quarry"/></MemoryRouter>));
    await click('Manage connections');
    await select('Business','business-a');
    await select('Receiving app','stock');
    expect(container.textContent).toContain('Choose a ready load');
    expect(container.textContent).not.toContain('Optional member');
    expect(workspace).not.toHaveBeenCalledWith('quarry',expect.objectContaining({instance:'stock'}));
    await select('Ready delivery load','1');
    expect(workspace).toHaveBeenCalledWith('quarry',expect.objectContaining({instance:'stock',reference:'1'}));
    await select('Matching courier consignment','stop1');
    await select('Ready delivery load','2');
    expect(container.textContent).not.toContain('REF1');
    await select('Matching courier consignment','stop2');
    await act(async()=>container.querySelector<HTMLInputElement>('input[type=checkbox]')!.click());
    await click('Select required fields');
    const expiry=container.querySelector<HTMLInputElement>('input[type=datetime-local]')!;
    expect(expiry.required).toBe(true);
    await input(expiry,'2030-10-01T14:00');
    await input(container.querySelector<HTMLInputElement>('[placeholder="Australia/Sydney"]')!,'Australia/Sydney');
    await click('Preview mapping');
    expect(workspace).toHaveBeenCalledWith('quarry',expect.objectContaining({
      operation:'preview',confirmedSite:true,recipe:'C005',zone:'Australia/Sydney',target:'stop2',reference:'2',
      expiresAt:expect.any(Number),selection:{fields:['load_ref'],targetFields:['stop_ref','window_at']},
    }));
  });

  it('requires receiver approval and a separate confirmation before reserving',async()=>{
    const state={stock:true,quantity:'3',component:'M01',kit:'K01',firstDay:'2030-10-05',lastDay:'2030-10-08',zone:'Australia/Sydney'};
    await display({...state,hireStatus:'review'});
    expect(button('Reserve equipment')).toBeUndefined();
    expect(button('Decline request')?.disabled).toBe(true);
    await click('Approve request');
    expect(run).toHaveBeenCalledWith('approve',{confirm:'review-token'});
    await display({...state,hireStatus:'accepted'});
    await click('Reserve equipment');
    expect(container.textContent).toContain('3 units of DEP01 through 2030-10-08');
    expect(run).toHaveBeenCalledTimes(1);
    await click('Cancel');
    await click('Reserve equipment');
    await click('Confirm reservation');
    expect(run).toHaveBeenLastCalledWith('reserve',{confirm:'review-token'});
    await display({...state,hireStatus:'recover'});
    expect(button('Reserve equipment')).toBeUndefined();
    await click('Recover existing booking receipt');
    await display({...state,hireStatus:'delivered',booking:'113'});
    expect(container.textContent).toContain('#113');
    expect(button('Reserve equipment')).toBeUndefined();
  });

  it('only offers acknowledgement or refusal for the matched handoff',async()=>{
    const card={stock:false,hireStatus:'review',loadRef:'opaque',eta:{zone:'Australia/Sydney',utc:'2030-10-04T23:30:00.000000Z'}};
    await display(card);
    expect(container.textContent).toContain('Australia/Sydney');
    expect(button('Reserve equipment')).toBeUndefined();
    await click('Acknowledge handoff');
    expect(run).toHaveBeenCalledWith('approve',{confirm:'review-token'});
    const field=container.querySelector('select')!;
    await act(async()=>{
      field.value='incorrect_mapping';
      field.dispatchEvent(new Event('change',{bubbles:true}));
    });
    await click('Decline request');
    expect(run).toHaveBeenLastCalledWith('decline',{confirm:'review-token',reason:'incorrect_mapping'});
    await display({...card,hireSide:'sender',canRespond:false});
    expect(button('Acknowledge handoff')).toBeUndefined();
    expect(container.textContent).not.toContain('Australia/Sydney');
  });

  it('sends the one mapped request through the connection panel without a guest payload',async()=>{
    const data=overview();
    data.recipes.C004={...data.recipes.stockpile,hireReview:true};
    data.links=[{...config,recipe:'C004'}];
    workspace.mockImplementation(async (_app,request)=>{
      if (request?.operation==='propose') return {data:{status:'review'}};
      if (request?.operation==='inspect') return {data:{...inspection(),events:[],rows:[],
        state:{hireStatus:'unsent',hireSide:'sender',stock:true,token:'snapshot'}}};
      return {data};
    });
    await act(async()=>root.render(<MemoryRouter><WorkspaceConnections app="quarry"/></MemoryRouter>));
    await click('Manage connections');
    await click('Reserve internal equipment');
    await click('Request equipment review');
    expect(workspace).toHaveBeenCalledWith('quarry',{operation:'propose',confirm:'snapshot',link:config.id,revision:config.revision});
    expect(button('Approve request')).toBeUndefined();
  });
});
