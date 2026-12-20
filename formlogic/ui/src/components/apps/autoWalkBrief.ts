import { api } from '../../lib/api';
import { bytesToBase64 } from '../../lib/nativeHosting';

export function automaticWalkBrief(desk: string, target: string) {
  return [
    '[FormLogic Dog Walking v1: ' + desk + ']',
    '[Dog Walking app: ' + target + ']',
    'Take one dog walk booking per call in the business’s local time. Ask for the caller’s name, dog’s name, pickup suburb, day, start time, duration (30, 45 or 60 minutes) and any handling needs. Use the incoming number for contact. Never ask for access codes.',
    'Check the Dog Walking schedule with check_dog_walk. If busy, ask for a different start and check again. Never promise a slot from memory.',
    'After check_dog_walk reports available, read the day, time, duration and dog back, ask for confirmation, then call book_dog_walk on the caller’s yes. Check again after any change. Only say booked after a booked result. If the schedule cannot be reached, offer staff follow-up.',
  ].join('\n');
}

// Read the destination only from the owner's reviewed settings. A transcript,
// the model and even an incoming plugin event cannot choose another app.
export function walkDestination(instructions: string, desk: string): string | undefined {
  const ids = instructions.match(/\[FormLogic Dog Walking v1:/g);
  const targets = instructions.match(/\[Dog Walking app:/g);
  if (ids?.length !== 1 || targets?.length !== 1) return;
  const match = /^\[FormLogic Dog Walking v1: ([a-f0-9-]{36})\]\s+\[Dog Walking app: ([a-f0-9-]{36})\](?:\s|$)/.exec(instructions.trim());
  if (match?.[1] === desk && match[2] !== desk) return match[2];
}

export async function walkEndpoint(slug: string, action: 'settings' | 'availability' | 'book', body?: object) {
  const { data, error } = await api.runNativeContainerRequest(slug, {
    method: body ? 'POST' : 'GET', path: '/api/aokie/' + action, query: '',
    headers: body ? { 'content-type': 'application/json' } : {},
    bodyBase64: body ? bytesToBase64(new TextEncoder().encode(JSON.stringify(body))) : '',
  });
  if (error || !data?.result) throw new Error('Cannot reach Dog Walking. Check access and upgrade to version 1.2 or later.');
  const result: Record<string, unknown> = JSON.parse(new TextDecoder().decode(
    Uint8Array.from(atob(data.result.bodyBase64), c => c.charCodeAt(0))));
  return { status: data.result.status, result };
}

export async function validateWalkBrief(brief: string, desk: string, id: string, slug: string, route?: string) {
  if (!/\[(?:FormLogic Dog Walking|Dog Walking app)/i.test(brief)) return;
  if (walkDestination(brief, desk) !== id) throw new Error('Use the automatic booking brief for this app and keep both routing lines intact.');
  if (route && route !== 'oaiy') throw new Error('Select OAIY in Receptionist Settings before enabling automatic bookings.');
  const { status, result } = await walkEndpoint(slug, 'settings');
  if (status !== 200 || result?.enabled !== true) {
    throw new Error('Set your walking hours and enable phone bookings in Dog Walking 1.2 or later first.');
  }
}
