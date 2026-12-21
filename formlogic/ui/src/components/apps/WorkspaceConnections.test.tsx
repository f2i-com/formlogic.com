// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { config, dispatch, inspection, overview, reply } from '../../../scripts/workspace-ui/fixtures';
import WorkspaceConnections, { Wizard } from './WorkspaceConnections';
import { reconciliation, reportCsv, tonnes } from './workspaceModel';

const workspace = vi.hoisted(() => vi.fn());
const measurePilot = vi.hoisted(() => vi.fn());
const printReportDocument = vi.hoisted(() => vi.fn());
vi.mock('../app-runtime/reportPrint', () => ({printReportDocument}));
vi.mock('../../lib/api', () => ({api: { workspace }}));
vi.mock('../../lib/pilotMetrics', () => ({measurePilot}));

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;
const container = document.createElement('div');
let root: Root;

function button(label: string) {
  return [...container.querySelectorAll('button')].find(el => el.textContent?.startsWith(label));
}
async function click(label: string) {
  const el = button(label);
  expect(el, label).toBeTruthy();
  await act(async () => el!.click());
}
function select(label: string) {
  return [...container.querySelectorAll('label')].find(el => el.textContent?.startsWith(label))!.querySelector('select')!;
}
async function choose(label: string, value: string) {
  const field = select(label);
  await act(async () => {
    field.value = value;
    field.dispatchEvent(new Event('change', { bubbles: true }));
  });
}
async function mount() {
  await act(async () => root.render(<MemoryRouter><WorkspaceConnections app="quarry" /></MemoryRouter>));
}
async function wizard() {
  await mount();
  await click('Manage connections');
  await choose('Business','business-a');
  expect(select('Receiving app').querySelector('option[value=other]')).toBeNull();
  expect(select('Receiving app').querySelector('option[value=private]')).toBeNull();
  await choose('Receiving app','stock');
  await choose('Product','product-07');
  await choose('Source stockpile','pile-01');
  await choose('Outbound holding pile','pile-02');
  expect(button('Preview mapping')!.disabled).toBe(true);
  await click('Select required fields');
}
async function linked() {
  await mount();
  await click('Manage connections');
  await click('Outbound stock transfer');
}
async function consent() {
  await act(async () => container.querySelector<HTMLInputElement>('input[type=checkbox]')!.click());
}

describe('workspace connection decisions', () => {
  beforeEach(() => {
    document.body.append(container);
    root = createRoot(container);
    workspace.mockImplementation(async (_app, data) => ({ data: reply(data) }));
  });
  afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    vi.resetAllMocks();
  });

  it('starts only standalone recipes in the app while keeping suite links and bound approvals available', async () => {
    const data = overview();
    const desk = { ...data.recipes.stockpile, desk:true, ownerOnly:true };
    const lookup = { ...data.recipes.stockpile, factoryLookup:true, lookup:true };
    data.recipes = {
      C029:{ ...desk, title:'Cost review', requiresReviewer:true, finance:true },
      C306:{ ...desk, title:'Asset review' }, C303:{ ...desk, title:'Courier review' },
      C224:{ ...desk, title:'Duty request' }, C315:{ ...lookup, title:'Drawing comparison' },
      X002:{ ...desk, title:'Private pickup' },
      C117:{ ...desk, title:'Serving request' }, C136:{ ...lookup, title:'Original lookup' },
      C137:{ ...lookup, title:'Second lookup' }, ...data.recipes,
    };
    data.links = [{ ...config, recipe:'C029' }];
    workspace.mockResolvedValueOnce({ data });
    await mount();
    await click('Manage connections');
    expect([...select('Workflow').options].map(option => option.value)).toEqual(['C117','C136','C137','stockpile']);
    expect(button('Set up Cost review')).toBeUndefined();
    expect(button('Set up Asset review')).toBeUndefined();
    expect(button('Set up Serving request')).toBeTruthy();
    expect(button('Cost review')).toBeTruthy();
    expect(container.textContent).toContain('Review this connection from its installed business suite.');
    const bound = { ...data, instances:data.instances.map(instance => ({ ...instance, business:'business-a' })) };
    const html = renderToStaticMarkup(<MemoryRouter><Wizard app="quarry" overview={bound} onDone={() => {}}
      binding={{ recipe:'C029', routeId:'C029', reviewOnly:true, installationId:'installed', revision:1,
        businessId:'business-a', destinationId:'stock' }}/></MemoryRouter>);
    expect(html).toContain('Cost review');
    expect(html).toContain('Preview mapping');
    expect(html).not.toContain('Serving request');
  });

  it('keeps earlier links visible while paging through a large installation', async () => {
    workspace.mockResolvedValueOnce({data:{...overview(),linksNext:'page2'}})
      .mockResolvedValueOnce({data:{links:[config,{...config,id:'older-link'}],linksNext:null}});
    await mount();
    await click('Manage connections');
    await click('Show more connections');
    expect(workspace).toHaveBeenLastCalledWith('quarry',{operation:'link_page',cursor:'page2'});
    expect(container.textContent).toContain('2 configured');
    expect(container.textContent).toContain('older-');
    expect(button('Show more connections')).toBeUndefined();
  });

  it.each([
    ['C117','each portion of the frozen dish'],['C120','each returned cup'],
    ['C254','original due date'],['C256','original due date'],['C261','original due date'],['C428','original due date'],
  ])('requires an explicit review for %s and resets it on remapping', async (recipe, explanation)=>{
    const data=overview();
    data.links=[];
    const request={...data.recipes.stockpile,desk:true,ownerOnly:true,confirmSite:true,
      title:'Review request',sourceLabel:'Selected source',destinationLabel:'Local item'};
    workspace.mockResolvedValueOnce({data:{...data,recipes:{[recipe]:request}}});
    await mount();
    await click('Manage connections');
    await choose('Business','business-a');
    await choose('Receiving app','stock');
    await choose('Selected source','product-07');
    await choose('Local item','pile-01');
    const label=[...container.querySelectorAll('label')].find(l=>l.textContent?.includes(explanation));
    expect(label).toBeDefined();
    const input=label!.querySelector('input')!;
    expect(input.required).toBe(true);
    expect(input.disabled).toBe(false);
    if(recipe==='C117'||recipe==='C120'){
      expect(input.type).toBe('checkbox');
      expect(input.checked).toBe(false);
      await act(async()=>input.click());
      expect(input.checked).toBe(true);
    } else {
      expect(input.type).toBe('datetime-local');
      expect(input.value).toBe('');
      await act(async()=>{
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,'value')!.set!.call(input,'2090-10-01T10:30');
        input.dispatchEvent(new Event('input',{bubbles:true}));
      });
      expect(input.value).toBe('2090-10-01T10:30');
    }
    await choose('Local item','');
    if(input.type==='checkbox') expect(input.checked).toBe(false);
    else expect(input.value).toBe('');
    expect(container.textContent).not.toContain('Optional member ID');
  });

  it.each(['sender','accept','decline'])('handles a review-only request in the installed app (%s)',async scenario=>{
    const sending=scenario==='sender';
    const base=overview();
    const recipe={...base.recipes.stockpile,desk:true,title:'Request survey gauge check',ownerOnly:true};
    workspace.mockResolvedValueOnce({data:{...base,recipes:{C053:recipe},links:[{...config,recipe:'C053'}]}})
      .mockResolvedValueOnce({data:{...inspection(),digest:'approved',canPropose:sending,state:{
        requestStatus:sending?'unsent':'review',sending,canRespond:!sending,decisionToken:'current',
        references:[{check_due_date:'2027-10-01'}]}}})
      .mockResolvedValue({error:'Stopped',code:'stale_preview'});
    const app=sending?'quarry':'stock';
    await act(async()=>root.render(<MemoryRouter><WorkspaceConnections app={app} linkedOnly /></MemoryRouter>));
    await click('View linked records');
    expect(container.textContent).toContain('2027-10-01');
    expect(button('Propose rebuild')).toBeUndefined();
    if(sending) await click('Send for review');
    else if(scenario==='accept'){
      expect(button('Accept for follow-up')!.disabled).toBe(true);
      await consent();
      await click('Accept for follow-up');
    }else{
      expect(button('Confirm decline')!.disabled).toBe(true);
      await choose('Reason','duplicate');
      await click('Confirm decline');
    }
    expect(workspace).toHaveBeenLastCalledWith(app,{operation:sending?'propose':scenario==='accept'?'acknowledge':'decline',
      link:config.id,revision:config.revision,confirm:sending?'approved':'current',...(scenario==='decline'?{reason:'duplicate'}:{})});
    expect(container.textContent).not.toContain('2027-10-01');
  });

  it('hides both exports from a member or a link without owner export consent', async () => {
    workspace.mockResolvedValueOnce({data:{...overview(),owner:false}})
      .mockResolvedValueOnce({data:{...inspection(),owner:false,reportToken:'ignored'}})
      .mockResolvedValueOnce({data:inspection()});
    await linked();
    for (const label of ['Download CSV','Print report']) expect(button(label)).toBeUndefined();
    await click('Test and refresh');
    for (const label of ['Download CSV','Print report']) expect(button(label)).toBeUndefined();
  });

  it('refreshes export rights and clears the cached inspection after a refusal', async () => {
    workspace.mockResolvedValueOnce({data:overview()})
      .mockResolvedValueOnce({data:{...inspection(),reportToken:'fresh'}})
      .mockResolvedValueOnce({error:'PRIVATE',code:'report_changed'});
    await linked();
    await click('Download CSV');
    expect(workspace).toHaveBeenLastCalledWith('quarry',{operation:'export',format:'csv',
      link:config.id,eventCursor:'',confirm:'fresh',revision:config.revision});
    expect(container.textContent).toContain('The report changed');
    expect(container.textContent).not.toContain('100.000 t');
    expect(container.textContent).not.toContain('PRIVATE');
    expect(button('Download CSV')).toBeUndefined();
    expect(button('Review transfer')).toBeUndefined();
  });

  it('pages the queue independently, rechecks the chosen page and prints only released rows', async () => {
    workspace.mockImplementation(async (_app,data) => {
      if (data?.operation==='export') return {data:{asOf:1797396000,partial:true,events:[{...dispatch,code:'RELEASED'}]}};
      if (data?.operation!=='inspect') return {data:reply(data)};
      return {data:{...inspection(),reportToken:data.eventCursor?'second':'first',
        eventNext:data.eventCursor?null:'signed',partial:true}};
    });
    await linked();
    expect(container.textContent).not.toContain('82.000 t');
    await click('Older events');
    expect(workspace).toHaveBeenLastCalledWith('quarry',expect.objectContaining({
      operation:'inspect',cursor:'',eventCursor:'signed'}));
    expect(button('Older events')).toBeUndefined();
    await click('Print report');
    expect(workspace).toHaveBeenCalledWith('quarry',{operation:'export',format:'print',link:config.id,
      eventCursor:'signed',confirm:'second',revision:config.revision});
    expect(printReportDocument).toHaveBeenCalledTimes(1);
    const report=renderToStaticMarkup(printReportDocument.mock.calls[0][0]);
    expect(report).toContain('RELEASED');
    expect(report).not.toContain(dispatch.code);
    expect(report).toContain('entries on this page');
    await click('Newer events');
    expect(button('Newer events')).toBeUndefined();
    await click('Older events');
    await click('Latest events');
    expect(button('Older events')).toBeDefined();
  });

  it('avoids a second projection when the ledger already committed a queued request', async () => {
    const current=inspection();
    current.state.actualKg=82000;
    current.events=[{...dispatch,status:'queued',receipt:'mov-1',failure_code:'ack_pending'}];
    workspace.mockResolvedValueOnce({data:overview()}).mockResolvedValueOnce({data:current});
    await linked();
    expect(container.textContent).not.toContain('64.000 t');
    expect(container.textContent?.match(/82\.000 t/g)).toHaveLength(2);
    expect(container.textContent).toContain('Already posted');
    expect(button('Propose transfer')).toBeUndefined();
  });

  it('keeps the member view on granted links and omits enrolment and owner actions', async () => {
    workspace.mockResolvedValueOnce({data:{...overview(),owner:false,instances:[],businesses:[]}})
      .mockResolvedValueOnce({data:{...inspection(),owner:false,canPropose:false,digest:null}});
    await act(async()=>root.render(<MemoryRouter><WorkspaceConnections app="quarry" linkedOnly /></MemoryRouter>));
    await click('View linked records');
    expect(container.textContent).toContain('100.000 t');
    for (const key of ['New link','Propose','Review transfer','Disconnect','Pause']) expect(button(key)).toBeUndefined();
  });

  it('drops a delayed overview after switching to another installation', async () => {
    let finish!: (value: unknown) => void;
    workspace.mockReturnValueOnce(new Promise(resolve => { finish=resolve; }))
      .mockResolvedValueOnce({data:{enabled:false}});
    const render = (id:string) => act(async () => root.render(
      <MemoryRouter><WorkspaceConnections key={id} app={id} /></MemoryRouter>,
    ));
    await render('quarry');
    expect(container.textContent).toBe('');
    await render('other');
    await act(async () => finish({data:overview()}));
    expect(container.textContent).toBe('');
    expect(workspace).toHaveBeenCalledTimes(2);
  });

  it('does not offer an inspection or commands for a paused link', async () => {
    const data=overview();
    data.links=[{...config,status:'paused'}];
    workspace.mockResolvedValueOnce({data});
    await linked();
    expect(container.textContent).toContain('inactive');
    expect(workspace).toHaveBeenCalledTimes(1);
    expect(button('Propose transfer')).toBeUndefined();
  });

  it('hides a disabled deployment, with no secondary requests', async () => {
    workspace.mockResolvedValueOnce({data:{enabled:false}});
    await mount();
    expect(container.textContent).toBe('');
    expect(workspace).toHaveBeenCalledTimes(1);
  });

  it('hides a disabled trial even when the workspace supports other apps', async () => {
    const known = overview();
    workspace.mockResolvedValueOnce({data:{...known, owner:true, links:[],
      instances:known.instances.filter(item=>item.id!=='quarry')}});
    await mount();
    expect(container.textContent).toBe('');
    expect(workspace).toHaveBeenCalledTimes(1);
  });

  it('still exposes existing links when an owner disables a trial', async () => {
    workspace.mockResolvedValueOnce({data:{...overview(),owner:true,instances:[],links:[config]}});
    await mount();
    await click('Manage connections');
    expect(button('Outbound stock transfer')).toBeDefined();
  });

  it('allows retry after an unavailable overview and does not expose raw errors', async () => {
    workspace.mockResolvedValueOnce({error:'database path secret'});
    await mount();
    expect(container.textContent).not.toContain('secret');
    await click('Retry connections');
    expect(button('Manage connections')).toBeDefined();
  });

  it.each([
    ['C035','Cleaning site','Solar site','site_ref'],
    ['C269','Reviewed import','Scenario with a current outcome','import_ref'],
    ['C187','Boarded horse','Lesson horse','horse_ref'],
    ['C259','Voice take','Studio take','take_ref'],
    ['C342','Referral operator','Travel supplier','operator_ref'],
    ['C432','Hosting client code','Retainer client code','client_ref'],
    ['C041','Drawing project','Builder project','drawing_ref'],
    ['C071','Pool vehicle','Tyre vehicle by external code','vehicle_ref'],
    ['C151','Irrigation meter','Utility water meter','meter_ref'],
    ['C174','Salvage tag','Furniture product','item_ref'],
    ['C210','Loaned sample','Garment','sample_ref'],
  ])('checks the site for %s and invalidates a withdrawn preview',async(recipe,left,right,field)=>{
    const data=overview();
    data.links=[];
    data.recipes={[recipe]:{...data.recipes.stockpile,lookup:true,confirmSite:true,actions:[],events:[],
      fields:[field],targetFields:['local_code']}};
    workspace.mockResolvedValueOnce({data});
    await mount();
    await click('Manage connections');
    await choose('Business','business-a');
    await choose('Receiving app','stock');
    await choose(left,'product-07');
    await choose(right,'pile-01');
    await click('Select required fields');
    expect(button('Preview mapping')!.disabled).toBe(true);
    await consent();
    await click('Preview mapping');
    expect(workspace).toHaveBeenCalledWith('quarry',expect.objectContaining({
      recipe,confirmedSite:true,selection:{fields:[field],targetFields:['local_code']},
    }));
    expect(button('Connect read-only')).toBeDefined();
    await consent();
    expect(button('Preview mapping')!.disabled).toBe(true);
  });

  it('displays a held furniture item without a reservation command',async()=>{
    const data=overview();
    data.links=[{...config,recipe:'C174',status:'read'}];
    data.recipes={C174:{...data.recipes.stockpile,lookup:true,actions:[],events:[]}};
    workspace.mockResolvedValueOnce({data}).mockResolvedValueOnce({data:{
      ...inspection(),canPropose:false,state:{sourceRevision:1,references:[{available_flag:false,condition_code:'good'}]},
    }});
    await mount();
    await click('Manage connections');
    await click('Reusable furniture');
    expect(container.textContent).toMatch(/available flagNo/i);
    expect(button('Enable')).toBeUndefined();
    expect(button('Propose')).toBeUndefined();
  });

  it('sends only explicitly selected fields and clears the preview when withdrawn',async()=>{
    await wizard();
    await click('Preview mapping');
    expect(workspace).toHaveBeenCalledWith('quarry',expect.objectContaining({
      selection: {fields:['docket','product','net_kg'],targetFields:['pile','quantity_kg']},
    }));
    await consent();
    await click('Clear selected fields');
    expect(button('Connect read-only')).toBeUndefined();
    expect(button('Preview mapping')!.disabled).toBe(true);
  });

  it('requires an explicit coded reason before dismissal',async()=>{
    await linked();
    await click('Dismiss');
    expect(button('Confirm dismissal')!.disabled).toBe(true);
    await choose('Reason for dismissal','duplicate');
    workspace.mockResolvedValueOnce({data:{status:'dismissed'}});
    await click('Confirm dismissal');
    expect(workspace).toHaveBeenCalledWith('quarry',expect.objectContaining({operation:'dismiss',reason:'duplicate',event:dispatch.id}));
  });

  it('requires consent for the current digest and discards it on any mapping change', async () => {
    await wizard();
    await click('Preview mapping');
    expect(document.activeElement?.textContent).toContain('Check permissions');
    expect(button('Connect read-only')!.disabled).toBe(true);
    await consent();
    expect(button('Connect read-only')!.disabled).toBe(false);
    await choose('Source stockpile','pile-02');
    expect(button('Connect read-only')).toBeUndefined();
    await choose('Source stockpile','pile-01');
    await click('Preview mapping');
    expect(button('Connect read-only')!.disabled).toBe(true);
    await consent();
    workspace.mockResolvedValueOnce({data:{id:config.id}});
    await click('Connect read-only');
    expect(workspace).toHaveBeenCalledWith('quarry',expect.objectContaining({
      operation:'activate', confirm:'preview-03', enrol:true, role:'read', business:'business-a',
      reference:'product-07', destination:'stock', target:'pile-01', holding:'pile-02',
    }));
    expect(measurePilot).toHaveBeenCalledWith('connection_enabled',config.id);
  });

  it('resets the proposed member grant and drops a destination when business changes', async () => {
    await wizard();
    async function member(value: string) {
      const input = container.querySelector<HTMLInputElement>('input[maxlength="36"]')!;
      await act(async () => {
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,'value')!.set!.call(input,value);
        input.dispatchEvent(new Event('input', {bubbles:true}));
      });
    }
    await member('member1');
    await choose('Allow this member','propose');
    expect(select('Allow this member').value).toBe('propose');
    await member('member2');
    expect(select('Allow this member').value).toBe('read');
    await choose('Business','');
    expect(select('Receiving app').value).toBe('');
    expect(button('Preview mapping')!.disabled).toBe(true);
  });

  it('can retry a failed page against the same cursor and keeps earlier choices', async () => {
    let pages=0;
    workspace.mockImplementation(async (_app, body) => {
      if (body?.operation !== 'choices' || body.instance !== 'quarry') return {data:reply(body)};
      if (body.cursor==='p2') {
        if (++pages===1) return {error:'offline'};
        return {data:{rows:[{id:'second',code:'02',label:'Another product'}],next:null}};
      }
      return {data:{...reply(body),next:'p2'}};
    });
    await wizard();
    await click('More records');
    expect(container.querySelector('[role=alert]')).toBeTruthy();
    await click('Retry records');
    expect([...select('Product').options].map(o=>o.value)).toEqual(['','product-07','second']);
    expect(select('Product').value).toBe('product-07');
    expect(container.querySelector('[role=alert]')).toBeNull();
    expect(pages).toBe(2);
  });

  it('requires a new preview when the server rejects stale approval', async () => {
    await wizard();
    await click('Preview mapping');
    await consent();
    workspace.mockResolvedValueOnce({error:'sensitive internal detail',code:'stale_preview'});
    await click('Connect read-only');
    expect(container.querySelector('[role=alert]')?.textContent).toContain('proposal changed');
    expect(container.textContent).not.toContain('sensitive');
    expect(button('Connect read-only')).toBeUndefined();
    expect(measurePilot).not.toHaveBeenCalled();
    await click('Preview mapping');
    expect(button('Connect read-only')!.disabled).toBe(true);
  });

  it('keeps actual stock separate and requires explicit review before a deduction', async () => {
    await linked();
    expect(container.textContent).toContain('100.000 t');
    expect(container.textContent).toContain('82.000 t');
    const count = workspace.mock.calls.length;
    await click('Review transfer');
    expect(workspace).toHaveBeenCalledTimes(count);
    workspace.mockResolvedValueOnce({data:{status:'queued'}});
    await click('Confirm deduction');
    expect(workspace).toHaveBeenCalledWith('quarry', {
      operation:'approve', link:config.id, revision:config.revision, event:dispatch.id, confirm:dispatch.id,
    });
    expect(workspace.mock.calls.some(([,data]) => data?.operation === 'deliver')).toBe(false);
    expect(measurePilot).not.toHaveBeenCalled();
  });

  it('hides live data and approval controls when permissions are withdrawn', async () => {
    await linked();
    await click('Review transfer');
    workspace.mockResolvedValueOnce({error:'hidden',code:'not_permitted'});
    await click('Test and refresh');
    expect(container.textContent).not.toContain('100.000 t');
    expect(button('Confirm deduction')).toBeUndefined();
    expect(container.querySelector('[role=alert]')?.textContent).toContain('access');
  });

  it('shows no commands or review controls on a read-only link', async () => {
    const data=overview();
    data.links=[{...config,status:'read'}];
    data.flags.write=false;
    workspace.mockResolvedValueOnce({data});
    await linked();
    expect(button('Review commands')).toBeUndefined();
    expect(button('Propose transfer')).toBeUndefined();
    expect(button('Review transfer')).toBeUndefined();
    await click('Disconnect');
    expect(container.textContent).toContain('audit history remain');
    await click('Cancel');
    expect(workspace.mock.calls.some(([,body]) => body?.operation === 'revoke')).toBe(false);
  });

  it('shows the projected return once and excludes a delivered movement from pending totals', async () => {
    const view=inspection();
    view.state.actualKg=82000;
    view.events=[{...dispatch,status:'delivered'}, {...dispatch,id:'return',kind:'docket.voided'}];
    workspace.mockResolvedValueOnce({data:overview()}).mockResolvedValueOnce({data:view});
    await linked();
    expect([...container.querySelectorAll('dd')].map(el => el.textContent)).toEqual(['82.000 t','100.000 t']);
    await click('Review transfer');
    expect(button('Confirm return')).toBeDefined();
  });
});

describe('workspace reconciliation', () => {
  it('represents integer kg exactly and rejects non-integer and unsafe input', () => {
    expect([0,1,-1,18001,1.25,Number.NaN,Number.MAX_SAFE_INTEGER+1].map(tonnes))
      .toEqual(['0.000 t','0.001 t','−0.001 t','18.001 t','Unavailable','Unavailable','Unavailable']);
  });
  it('totals only delivered verified movements and subtracts returns in kg', () => {
    const posted={...dispatch,status:'delivered',receipt:'movement-1'};
    const reversed={...posted,id:'return',kind:'docket.voided',receipt:'movement-2'};
    const held={...posted,id:'invalid',failure_code:'manual_movement'};
    expect(reconciliation([reversed])[1][4]).toBe('−18.000 t');
    expect(reconciliation([posted,dispatch,held]).at(-1)?.[4]).toBe('18.000 t');
    expect(reconciliation([posted,reversed,dispatch,held]).at(-1)?.[4]).toBe('0.000 t');
    expect(reconciliation([])).toHaveLength(1);
  });
  it('retains document and movement references, escapes quotes and neutralises formulas', () => {
    const record={...dispatch,receipt:'receipt-9',code:'  =HYPERLINK("x")'};
    expect(reconciliation([record])[1]).toEqual([record.code,'doc-1048','receipt-9','2026-12-16','18.000 t','review','','event-18']);
    expect(reportCsv([record])).toContain(`"'  =HYPERLINK(""x"")","doc-1048","receipt-9"`);
    expect(reportCsv([record])).toMatch(/\r\n$/);
  });
});
