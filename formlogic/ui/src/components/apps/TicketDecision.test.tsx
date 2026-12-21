// @vitest-environment jsdom
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { expect, it, vi } from 'vitest';
import { inspection } from '../../../scripts/workspace-ui/fixtures';
import { TicketDecision } from './TicketDecision';

(globalThis as Record<string,unknown>).IS_REACT_ACT_ENVIRONMENT=true;

it('requires a separate receiver decision and applies only the current token',async()=>{
  const parent=document.createElement('div');
  const root=createRoot(parent);
  const actOnTicket=vi.fn(async()=>{});
  const draw=async(ticketStatus:string,sending=false,canRespond=true)=>{
    const state={ticketStatus,sending,canRespond,token:ticketStatus+'-token',ticketCode:'TKT1'};
    const view={...inspection(),state,canPropose:sending && ticketStatus==='unsent'};
    await act(async()=>root.render(<MemoryRouter><TicketDecision destination="support" view={view} busy={false} act={actOnTicket}/></MemoryRouter>));
  };
  const button=()=>parent.querySelector('button');
  try {
    await draw('unsent',false,false);
    expect(button()).toBeNull();
    await draw('unsent',true,false);
    await act(async()=>button()!.click());
    expect(actOnTicket).toHaveBeenLastCalledWith('propose',{confirm:'unsent-token'});
    await draw('review',true,false);
    expect(button()).toBeNull();
    await draw('review');
    expect(parent.textContent).not.toContain('Create approved ticket');
    await act(async()=>button()!.click());
    expect(actOnTicket).toHaveBeenLastCalledWith('approve',{confirm:'review-token'});
    for (const status of ['accepted','recover']) {
      await draw(status);
      await act(async()=>button()!.click());
      expect(actOnTicket).toHaveBeenLastCalledWith('openTicket',{confirm:status+'-token'});
    }
    await draw('delivered',false,false);
    expect(parent.textContent).toContain('TKT1');
    expect(button()).toBeNull();
  } finally {
    await act(async()=>root.unmount());
  }
});
