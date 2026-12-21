import { describe, expect, it } from 'vitest';
import profiles from '../../data/turnkeyReceptionists.json';
import { composeAgentPayload, type Draft } from '../../data/packs/aokie-receptionist/screens/receptionist-settings/agentPayload';
import { receptionistProfile, suggestedBrief } from './receptionistProfile';

describe('turnkey receptionist profiles', () => {
  it('has one unique set of questions per app', () => {
    expect(Object.keys(profiles).map(k => k.slice(0, 6)).sort()).toEqual(
      Array.from({ length: 250 }, (_, i) => 'fl-' + String(i + 1).padStart(3, '0')),
    );
    expect(new Set(Object.values(profiles).map(p => p.intake)).size).toBe(250);
  });

  it.each(Object.entries(profiles))('carries the %s profile into the OAIY brief after a rename', (id, spec) => {
    const { profile, walkSchedule, acceptsAppointments } = receptionistProfile('My business', JSON.stringify({ id }));
    expect(acceptsAppointments).toBe(spec.mode !== 'order');
    expect(walkSchedule).toBe(false);
    expect(profile).toEqual(spec);
    const instructions = suggestedBrief(profile);
    const payload = composeAgentPayload({
      instructions, business_name: 'My business', business_info: '', call_route: 'oaiy', greeting: 'Hello!',
    } as Draft, undefined, '', 'http://localhost/');
    expect(payload.persona).toContain(spec.intake);
    expect(payload.greeting).toBe('Hello!');
    expect(instructions.includes('request_appointment')).toBe(spec.mode === 'booking');
    expect(instructions.length).toBeLessThan(1000);
  });

  it('never elects a profile from a display name, partial code or conflicting ID', () => {
    for (const title of ['Dog walking', 'FL-112 Quarry', 'FL-151', 'Food orders']) {
      const missing = receptionistProfile(title, '{"id":"unexpected","name":"FL-151 Barber"}');
      expect(missing).toMatchObject({ mapped: false, acceptsAppointments: false, reviewOnly: true, profile: { mode: 'enquiry' } });
    }
    const quarry = receptionistProfile('My renamed cafe', '{"id":"fl-112-quarry-weighbridge-dockets"}');
    expect(quarry).toMatchObject({ mapped: true, reviewOnly: true, profile: { mode: 'support' } });
    expect(suggestedBrief(quarry.profile)).toMatch(/^\[FormLogic Review only v1\]/);
  });

  it('recognises the old photo booth manifest and keeps dog wash and walk bookings separate', () => {
    expect(receptionistProfile('Renamed', '{"name":"FL-217 · Data Import Mapping & Reconciliation"}').acceptsAppointments).toBe(true);
    expect(receptionistProfile('FL-217', '{}').acceptsAppointments).toBe(false);
    expect(receptionistProfile('Renamed', '{"id":"other","name":"Photo Booth Hire & Event Templates"}').acceptsAppointments).toBe(false);
    expect(receptionistProfile('Renamed', '{"name":"Photo Booth Hire & Event Templates"}').profile).toEqual(profiles['fl-197-photo-booth-hire']);
    expect(receptionistProfile('Dog walking', '{"id":"fl-135-mobile-dog-wash-routes"}').profile.service).toBe('Mobile dog washing');
    expect(receptionistProfile('Dog walking', '{}').walkSchedule).toBe(false);
    expect(receptionistProfile('Renamed', '{"id":"dog-walking"}').walkSchedule).toBe(true);
    expect(receptionistProfile('Other', '{').profile.mode).toBe('enquiry');
  });
});
