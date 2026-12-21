import { afterEach, expect, it, vi } from 'vitest';
import { measurePilot } from './pilotMetrics';

const pilotEvent=vi.hoisted(()=>vi.fn());
vi.mock('./api',()=>({api:{pilotEvent}}));
afterEach(()=>{
  vi.unstubAllEnvs();
  vi.unstubAllGlobals();
  vi.clearAllMocks();
});

it('uses keys locally to suppress retries and sends only the event category',async()=>{
  vi.stubEnv('VITE_PILOT_METRICS','1');
  const key='private-reference';
  measurePilot('first_linked_task',key);
  measurePilot('first_linked_task',key);
  await vi.dynamicImportSettled();
  expect(pilotEvent.mock.calls).toEqual([['first_linked_task']]);
});

it('respects both privacy preferences and default opt-out',async()=>{
  vi.stubEnv('VITE_PILOT_METRICS','');
  measurePilot('listing','a');
  vi.stubEnv('VITE_PILOT_METRICS','1');
  vi.stubGlobal('navigator',{doNotTrack:'1'});
  measurePilot('listing','b');
  vi.stubGlobal('navigator',{globalPrivacyControl:true});
  measurePilot('listing','c');
  await vi.dynamicImportSettled();
  expect(pilotEvent).not.toHaveBeenCalled();
});
