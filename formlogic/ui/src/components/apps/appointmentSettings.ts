import { api } from '../../lib/api';
import { bytesToBase64 } from '../../lib/nativeHosting';
import type { ReceptionistProfile } from './receptionistProfile';

export type Hours = {
  service: string; minutes: number; days: number[]; start_time: string; end_time: string; timezone: string;
};
export type BarberSettings = Hours & {
  enabled: boolean; version: number; barber_id: string; chair_id: string; allow_timed_appointments: boolean;
  services: { service: string; minutes: number }[];
  stations: { barber_id: string; chair_id: string; barber_name: string; chair_name: string }[];
};
export function appointmentDefaults(profile: ReceptionistProfile): Hours {
  const service = profile.service === 'Flooring measure and quote' ? 'Flooring consultation' :
    /appointment|consultation/i.test(profile.service) ? profile.service.replace(/ appointments?$/i, '') : 'Consultation';
  return { service, minutes: 30, days: [1, 2, 3, 4, 5], start_time: '09:00', end_time: '17:00',
    timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || 'Australia/Sydney' };
}
export function hoursValid(h: Hours) {
  const clock = (t: string) => Number(t.slice(0, 2)) * 60 + Number(t.slice(3));
  // Require a named IANA zone that the server can load. Intl also accepts
  // fixed offsets and arbitrary casing, both unsafe for the saved brief.
  if (!/^[A-Za-z_][A-Za-z0-9/+_-]{0,63}$/.test(h.timezone)) return false;
  try {
    const zone = new Intl.DateTimeFormat('en', { timeZone: h.timezone }).resolvedOptions().timeZone;
    if (zone !== h.timezone && zone.toLowerCase() === h.timezone.toLowerCase()) return false;
  } catch { return false; }
  return !!h.days.length && h.days.every(d => Number.isInteger(d) && d >= 1 && d <= 7) &&
    h.service.trim() === h.service && /^[^\p{C}[\]|]{2,64}$/u.test(h.service) &&
    Number.isInteger(h.minutes) && h.minutes >= 10 && h.minutes <= 240 &&
    [h.start_time, h.end_time].every(t => /^(?:[01]\d|2[0-3]):[0-5]\d$/.test(t)) &&
    clock(h.end_time) - clock(h.start_time) >= h.minutes;
}
export function appointmentBrief(desk: string, target: string, h: Hours, profile: ReceptionistProfile, barber: boolean, resource?: string) {
  if (!hoursValid(h)) throw new Error('Check the service, length, time zone and working hours.');
  return [
    '[FormLogic Appointments v1: ' + desk + ']',
    '[Appointment app: ' + target + ']',
    '[Appointment service: ' + h.service + ' | ' + h.minutes + ']',
    '[Appointment hours: ' + [...h.days].sort().join('') + ' | ' + h.start_time + ' | ' + h.end_time + ' | ' + h.timezone + ']',
    ...(resource ? [
      '[Appointment resource: ' + resource + ']',
      resource.startsWith('hire | ') ? 'You may reserve one ' + h.service + ' for a single calendar day. Ask for a pickup day and time. The ' + h.minutes + ' minutes are for pickup only.' :
        'You may reserve ' + h.service + ' for ' + h.minutes + ' minutes. Ask for the booking day and time.',
      'Only reserve the named resource. Leave prices, payment and any additional requirements to staff. Confirm only what the business app saved.',
    ] : [
    'Handle calls about ' + profile.service + '. You may book one ' + h.service + ' appointment per call for ' + h.minutes + ' minutes in ' + h.timezone + '.',
    barber ? 'Book only the configured haircut or treatment. Leave other services and barber preferences to staff.' :
      'This books time with a staff member only. Never promise that equipment, seats, rooms, visits, classes, deliveries or other resources are reserved.',
    ]),
    'Ask for the caller’s name, day and start time. Use the incoming number for contact. Never ask for payment, sensitive information or access codes.',
    'Use check_appointment for the requested time. If busy, ask for another time and check again. Read back the available day, time, service and duration. Wait for an explicit yes, then use book_appointment. Only confirm after a booked result. Refer changes, cancellations or an uncertain result to staff.',
  ].join('\n');
}
export function savedHours(brief: string, desk: string, target: string): Hours | undefined {
  const lines = brief.trim().replaceAll('\r', '').split('\n');
  if (lines[0] !== '[FormLogic Appointments v1: ' + desk + ']' || lines[1] !== '[Appointment app: ' + target + ']') return;
  const service = /^\[Appointment service: (.+) \| (\d+)\]$/.exec(lines[2]);
  const hours = /^\[Appointment hours: ([1-7]+) \| (\d\d:\d\d) \| (\d\d:\d\d) \| (.+)\]$/.exec(lines[3]);
  if (!service || !hours) return;
  const value = { service: service[1], minutes: Number(service[2]), days: Array.from(hours[1], Number),
    start_time: hours[2], end_time: hours[3], timezone: hours[4] };
  return hoursValid(value) ? value : undefined;
}

export async function barberSettings(slug: string, change?: object): Promise<BarberSettings> {
  const { data, error } = await api.runNativeContainerRequest(slug, {
    method: change ? 'PUT' : 'GET', path: '/api/aokie/settings', query: '',
    headers: { 'content-type': 'application/json' }, bodyBase64: change ?
      bytesToBase64(new TextEncoder().encode(JSON.stringify(change))) : '',
  });
  if (error || !data?.result) throw new Error('Check access to the barber app.');
  const result = JSON.parse(new TextDecoder().decode(Uint8Array.from(atob(data.result.bodyBase64), c => c.charCodeAt(0))));
  if (data.result.status !== 200) throw new Error(result?.error || 'Check the barber app version and station settings.');
  if (change) return barberSettings(slug);
  if (!Array.isArray(result?.stations) || !Array.isArray(result?.services)) throw new Error('Upgrade the barber app to 1.1 or later.');
  return result;
}
