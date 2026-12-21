// @vitest-environment jsdom
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, expect, it, vi } from 'vitest';
import { inspection } from '../../../scripts/workspace-ui/fixtures';
import { RoomReview } from './RoomReview';
import type { Inspection } from './workspaceModel';

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;
const host = document.createElement('div');
const root = createRoot(host);
afterEach(() => act(() => root.render(null)));

async function show(state: Inspection['state'], canPropose = false) {
  const actOnRequest = vi.fn().mockResolvedValue(undefined);
  const view = {...inspection(),state,canPropose};
  await act(async () => root.render(<RoomReview view={view} busy={false} act={actOnRequest}/>));
  return actOnRequest;
}

it('shows the approved booking and allows only the sender to request an AV review', async () => {
  const send = await show({
    avSide:'sender',avStatus:'unsent',references:[{
      booking_ref:'booking-alias',
      start_at:{utc:'2031-11-01T04:00:00Z',zone:'Australia/Sydney'},
      end_at:{utc:'2031-11-01T04:30:00Z',zone:'Australia/Sydney'},
    }],
  },true);
  expect(host.textContent).toContain('booking-alias');
  expect(host.textContent).toContain('2031');
  expect(host.querySelectorAll('button')).toHaveLength(1);
  await act(async () => host.querySelector('button')!.click());
  expect(send).toHaveBeenCalledWith('propose',{confirm:'enable-03'});
});

it('waits for release and leaves acknowledged requests read-only', async () => {
  await show({avSide:'receiver',avStatus:'unsent'});
  expect(host.querySelectorAll('button')).toHaveLength(0);
  const review = await show({avSide:'receiver',avStatus:'review',canRespond:true});
  const buttons = host.querySelectorAll('button');
  expect(buttons).toHaveLength(2);
  expect(buttons[1].disabled).toBe(true);
  await act(async () => {
    const reason = host.querySelector('select')!;
    reason.value='duplicate';
    reason.dispatchEvent(new Event('change',{bubbles:true}));
  });
  await act(async () => buttons[0].click());
  await act(async () => buttons[1].click());
  expect(review.mock.calls).toEqual([['acknowledge',{confirm:'enable-03'}],['decline',{confirm:'enable-03', reason:'duplicate'}]]);
  await show({avSide:'receiver',avStatus:'reviewed'});
  expect(host.querySelectorAll('button')).toHaveLength(0);
});
