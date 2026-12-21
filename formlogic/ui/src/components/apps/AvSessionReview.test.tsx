// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { inspection } from '../../../scripts/workspace-ui/fixtures';
import { AvSessionReview } from './AvSessionReview';

(globalThis as Record<string,unknown>).IS_REACT_ACT_ENVIRONMENT=true;
const container=document.createElement('div');
let root:Root;
const run=vi.fn().mockResolvedValue(undefined);

describe('receiver-only AV preparation',()=>{
  beforeEach(()=>{
    document.body.append(container);
    root=createRoot(container);
  });
  afterEach(async()=>{
    await act(async()=>root.unmount());
    container.remove();
    vi.clearAllMocks();
  });

  it.each(['ready','accepted','recover','delivered','sender'] as const)('shows the %s action',async state=>{
    const status=state==='sender'?'accepted':state;
    await act(async()=>root.render(<AvSessionReview view={{...inspection(),state:{
      sending:state==='sender',requestStatus:'reviewed',zone:'Australia/Sydney',avSession:{
        status,token:'proof',canBook:true,start_time:'10:00',end_time:'11:00',event_date:'2090-01-03',
        organiser_name:'Local',checks:['Screen','Audio'],prep_check_time:'09:30',
      },
    }}} busy={false} act={run}/>));
    const button=container.querySelector('button');
    if (state==='sender') {
      expect(container.textContent).toBe('');
      return;
    }
    if (state==='ready') {
      expect(button!.disabled).toBe(true);
      const inputs=container.querySelectorAll('input');
      expect([...inputs].map(i=>i.value)).toEqual(['','','','']);
      for (const [index,value] of ['Event','Local','12','Video'].entries()) {
        await act(async()=>{
          Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,'value')!.set!.call(inputs[index],value);
          inputs[index].dispatchEvent(new Event('input',{bubbles:true}));
        });
      }
      await act(async()=>button!.click());
      expect(run).toHaveBeenCalledWith('prepare_av',{confirm:'proof',title:'Event',organiser_name:'Local',
        attendee_count:12,conferencing_platform:'Video'});
    } else if (state==='delivered') {
      expect(button).toBeNull();
    } else {
      expect(container.textContent).toContain('Screen, Audio');
      expect(container.textContent).toContain('09:30');
      if (state==='accepted') {
        expect(button!.disabled).toBe(true);
        await act(async()=>container.querySelector('input')!.click());
      }
      await act(async()=>button!.click());
      expect(run).toHaveBeenCalledWith(state==='recover'?'recover_av':'book_av',{confirm:'proof'});
    }
  });
});
