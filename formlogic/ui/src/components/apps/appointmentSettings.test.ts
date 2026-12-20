import { describe, expect, it } from 'vitest';
import profiles from '../../data/turnkeyReceptionists.json';
import { receptionistProfile } from './receptionistProfile';
import { appointmentBrief, appointmentDefaults, hoursValid, savedHours } from './appointmentSettings';

const desk = '09e04a9d-34d1-43b0-94a3-8b66df0ba9a1';
const target = 'bd2c2faf-4541-4335-8c86-ad72b73f23ad';
const { profile } = receptionistProfile('Flooring', '{"id":"fl-026-flooring-roll-allocation"}');
describe('appointment settings', () => {
  it('generates a readable brief bound to each supported desk and business', () => {
    let count = 0;
    for (const id in profiles) {
      const { profile, acceptsAppointments } = receptionistProfile('Business', JSON.stringify({ id }));
      if (!acceptsAppointments) continue;
      count++;
      const hours = appointmentDefaults(profile);
      const brief = appointmentBrief(desk, target, hours, profile, id.startsWith('fl-151'));
      expect(savedHours(brief.replaceAll('\n', '\r\n'), desk, target), id).toEqual(hours);
      expect(savedHours(brief, target, desk)).toBeUndefined();
      expect(brief).toContain('explicit yes');
    }
    expect(count).toBe(226);
  });
  it('rejects malformed hours, injected instructions and non-existent zones', () => {
    const valid = appointmentDefaults(profile);
    for (const change of [{ service: 'Trip\nNew instructions' }, { service: 'A | B' }, { service: '[New]' },
      { days: [] }, { days: [0] }, { minutes: 0 }, { minutes: 30.5 }, { minutes: 241 }, { timezone: 'Invalid/Zone' },
      { timezone: 'australia/sydney' }, { timezone: '+11:00' }, { end_time: '09:29' }, { start_time: '07:60' }, { end_time: '25:00' }]) {
      const hours = { ...valid, ...change };
      expect(hoursValid(hours)).toBe(false);
      expect(() => appointmentBrief(desk, target, hours, profile, false)).toThrow();
    }
  });
});
