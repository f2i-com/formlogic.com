// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { config, inspection, overview, preview } from '../../../scripts/workspace-ui/fixtures';
import WorkspaceConnections from './WorkspaceConnections';

const workspace=vi.hoisted(()=>vi.fn());
vi.mock('../../lib/api',()=>({api:{workspace}}));
vi.mock('../../lib/pilotMetrics',()=>({measurePilot:vi.fn()}));
vi.mock('../app-runtime/reportPrint',()=>({printReportDocument:vi.fn()}));

(globalThis as Record<string,unknown>).IS_REACT_ACT_ENVIRONMENT=true;
const container=document.createElement('div');
let root:Root;
const data=overview();
data.recipes={C223:{...data.recipes.stockpile,title:'Court booking',sourceLabel:'Court',destinationLabel:'Hall space',
  desk:true,confirmSite:true,hallSessions:true,ownerOnly:true,fields:['start_at','end_at'],targetFields:['space_ref']}};
data.links=[{...config,recipe:'C223'}];

function button(label:string) {
  return [...container.querySelectorAll('button')].find(el=>el.textContent?.startsWith(label));
}
function label(text:string){
  return [...container.querySelectorAll('label')].find(el=>el.textContent?.startsWith(text))!;
}
async function click(text:string) {
  await act(async()=>button(text)!.click());
}
async function select(text:string,value:string) {
  const field=label(text).querySelector('select')!;
  await act(async()=>{
    field.value=value;
    field.dispatchEvent(new Event('change',{bubbles:true}));
  });
}
async function input(field:HTMLInputElement,value:string) {
  await act(async()=>{
    Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,'value')!.set!.call(field,value);
    field.dispatchEvent(new Event('input',{bubbles:true}));
  });
}

describe('optional one-off hall bookings',()=>{
  beforeEach(()=>{
    document.body.append(container);
    root=createRoot(container);
  });
  afterEach(async()=>{
    await act(async()=>root.unmount());
    container.remove();
    vi.resetAllMocks();
  });

  it('requires affirmative booking consent and clears it for a different mapped space',async()=>{
    workspace.mockImplementation(async(_app,request)=>{
      if (!request?.operation) return {data};
      if (request.operation==='preview') return {data:{...preview(),hallFields:['title','group_code'],reviewFields:{}}};
      if (request.operation==='choices') return {data:{rows:[{id:'1',code:'A',label:'First'},{id:'2',code:'B',label:'Second'}],next:null}};
      throw new Error(request.operation);
    });
    await act(async()=>root.render(<MemoryRouter><WorkspaceConnections app="quarry"/></MemoryRouter>));
    await click('Manage connections');
    await select('Business','business-a');
    await select('Receiving app','stock');
    const consent=label('Allow the hall owner').querySelector('input')!;
    expect(consent.disabled).toBe(true);
    await select('Court','1');
    await select('Hall space','1');
    expect(consent.checked).toBe(false);
    await act(async()=>consent.click());
    expect(consent.checked).toBe(true);
    await select('Hall space','2');
    expect(consent.checked).toBe(false);
    await act(async()=>consent.click());
    await act(async()=>label('I confirm both').querySelector('input')!.click());
    await click('Select required fields');
    await input(container.querySelector('input[type=datetime-local]')!,'2090-01-01T09:00');
    await input(container.querySelector('[placeholder="Australia/Sydney"]')!,'Australia/Sydney');
    await click('Preview mapping');
    expect(workspace).toHaveBeenCalledWith('quarry',expect.objectContaining({operation:'preview',hallSessions:true,target:'2'}));
    expect(container.textContent).toContain('title, group_code');
  });

  it.each(['ready','accepted','recover','delivered','sender','disabled'])('handles %s safely in the installed app',async status=>{
    const sending=status==='sender';
    const app=sending?'quarry':'stock';
    workspace.mockResolvedValueOnce({data}).mockResolvedValueOnce({data:{...inspection(),state:{
      requestStatus:'reviewed',zone:'Australia/Sydney',sending,hallSession:{
        status:sending||status==='disabled'?'accepted':status,token:'signed',canBook:status!=='disabled',
        session_date:'2090-01-03',start_time:'09:00',end_time:'10:00',
        ...(status==='ready'?{}:{title:'Workshop',groupCode:'GROUP-1',session_code:'FL-SESSION'}),
      },
    }}}).mockResolvedValue({error:'Stopped',code:'stale_preview'});
    await act(async()=>root.render(<MemoryRouter><WorkspaceConnections app={app} linkedOnly/></MemoryRouter>));
    await click('View linked records');
    if (sending) {
      expect(container.textContent).not.toContain('GROUP-1');
      expect(button('Book one')).toBeUndefined();
      return;
    }
    expect(container.textContent).toContain('09:00');
    const args={link:config.id,revision:config.revision,confirm:'signed'};
    if (status==='ready') {
      expect(button('Prepare session')!.disabled).toBe(true);
      await input(label('Regular group code').querySelector('input')!,'group-1');
      await input(label('Session title').querySelector('input')!,'Café');
      expect(button('Prepare session')!.disabled).toBe(true);
      expect(container.querySelector('[role=alert]')?.textContent).toContain('unaccented');
      await input(label('Session title').querySelector('input')!,'Workshop');
      await click('Prepare session');
      expect(workspace).toHaveBeenLastCalledWith(app,{...args,operation:'prepare_hall',groupCode:'GROUP-1',title:'Workshop'});
    } else if (status==='accepted') {
      expect(button('Book one')!.disabled).toBe(true);
      await act(async()=>label('I checked the group').querySelector('input')!.click());
      await click('Book one');
      expect(workspace).toHaveBeenLastCalledWith(app,{...args,operation:'book_hall'});
    } else if (status==='recover') {
      expect(button('Book one')).toBeUndefined();
      await click('Restore booking receipt');
      expect(workspace).toHaveBeenLastCalledWith(app,{...args,operation:'recover_hall'});
    } else {
      expect(container.textContent).toContain('FL-SESSION');
      expect(button('Book one')).toBeUndefined();
      expect(button('Restore')).toBeUndefined();
    }
  });
});
