import { describe, expect, it } from 'vitest';
import { hasCopiedMenu, menuInfo, removeCopiedMenu } from './foodMenu';
import { receptionistProfile, suggestedBrief } from './receptionistProfile';
import { composeAgentPayload, type Draft } from '../../data/packs/aokie-receptionist/screens/receptionist-settings/agentPayload';

describe('Food Orders menu for OAIY', () => {
  const pizza = { id: 1, name: 'Margherita pizza', price_cents: 1950 };

  it('replaces the previous snapshot without duplicating or discarding business information', () => {
    const info = menuInfo('Open 5–8', [pizza]) + '\nClosed Sundays';
    const next = menuInfo(info, [{ ...pizza, price_cents: 2100 }]);
    expect(next).toBe('Open 5–8\n\n[Pickup menu]\nPickup prices in AUD\nMargherita pizza $21.00\n[/Pickup menu]\nClosed Sundays');
    expect(menuInfo(next, [{ ...pizza, price_cents: 2100 }])).toEqual(next);
  });

  it('removes only a complete copied menu and keeps surrounding business information', () => {
    const info = menuInfo('Hours and address', [pizza]) + '\nDine-in by booking';
    expect(hasCopiedMenu(info)).toBe(true);
    expect(removeCopiedMenu(info)).toBe('Hours and address\n\nDine-in by booking');
    expect(removeCopiedMenu('Hours only')).toBe('Hours only');
    expect(hasCopiedMenu('[/Pickup menu]')).toBe(true);
    expect(() => removeCopiedMenu('[/Pickup menu]')).toThrow(/markers/);
    expect(() => removeCopiedMenu(info + info)).toThrow(/markers/);
  });

  it('rejects accidental truncation, duplicate blocks and empty menus', () => {
    expect(() => menuInfo('x'.repeat(3990), [pizza])).toThrow('4000');
    expect(() => menuInfo('[Pickup menu]', [pizza])).toThrow('markers');
    expect(() => menuInfo(menuInfo('', [pizza]).repeat(2), [pizza])).toThrow('markers');
    expect(() => menuInfo('Open', [])).toThrow('live menu');
  });

  it('passes the menu and the order brief to the OAIY phone route only on the food pack', () => {
    const { profile, foodOrders } = receptionistProfile('Renamed café', '{"id":"food-orders"}');
    expect(foodOrders).toBe(true);
    expect(receptionistProfile('Food Orders', '{}').foodOrders).toBe(false);
    const payload = composeAgentPayload({ business_name: 'My café', greeting: 'Welcome!', instructions: suggestedBrief(profile),
      call_route: 'oaiy', business_info: menuInfo('Open 5–8', [pizza]) } as Draft, undefined, '', 'http://localhost/');
    expect(payload.persona).toContain('Margherita pizza $19.50');
    expect(suggestedBrief(profile).length).toBeLessThan(1000);
    expect(payload.persona).toContain('stop and wait for the caller');
    expect(payload.persona).toContain('Never assume none.');
    expect(payload.persona).toContain('Never say it was sent or accepted.');
    expect(payload.persona).toContain('Wait for the caller to confirm the readback.');
    expect(payload.persona).toContain('Do not place orders, accept payment or create appointments.');
    expect(payload.realtimeVoiceMode).toBe('desktop_realtime');
  });
});
