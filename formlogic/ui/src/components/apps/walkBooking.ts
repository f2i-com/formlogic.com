import { api } from '../../lib/api';
import { bytesToBase64 } from '../../lib/nativeHosting';

export type Appointment = { id: string; answers: Record<string, string> };
const fields = ['call_id', 'caller_name', 'phone', 'service', 'date', 'time', 'status', 'notes'] as const;

export function appointment(value: unknown): Appointment | null {
  const row = value as { id?: string; answers?: Record<string, unknown> };
  if (typeof row?.id !== 'string' || !/^[\w-]{1,128}$/.test(row.id) || row.answers?.status !== 'requested') return null;
  const answers: Record<string, string> = {};
  for (const key of fields) {
    const answer = row.answers[key];
    answers[key] = typeof answer === 'string' ? answer : '';
  }
  return { id: row.id, answers };
}

async function unchanged(slug: string, form: string, row: Appointment) {
  const current = await api.getAppResponseById(slug, form, row.id);
  const latest = appointment(current.data?.response);
  return !current.error && latest?.id === row.id && fields.every(k => row.answers[k] === latest.answers[k]);
}

// A live appointment includes the time and caller, but the dog and pickup
// details are in the transcript. Offer only explicit caller wording for review.
// A suggestion must not include speech from the receptionist, instructions for
// entering a house, or a guess between conflicting details.
export function walkSuggestion(turns: { speaker: string; text: string }[]) {
  const callers = turns.filter(turn => turn.speaker === 'Caller').map(turn => turn.text.trim());
  const pairs = new Map<string, { dog: string; suburb: string }>();
  const lengths = new Set<number>();
  for (const line of callers) {
    if (/\b(?:instead|actually|sorry|change|cancel|correction|not|another dog|other dog|dogs)\b/i.test(line)) return null;
    const pair = /\b[Mm]y dog (?:named |called )?(\p{Lu}[\p{L}'’-]{0,39}) in (\p{Lu}[\p{L}'’-]{0,30}(?: \p{Lu}[\p{L}'’-]{0,30}){0,2})(?=[.,!?]|$)/u.exec(line);
    if (pair) pairs.set(pair[0], { dog: pair[1], suburb: pair[2] });
    for (const match of line.matchAll(/\b(30|45|60|thirty|forty[- ]five|sixty)[ -]minutes?\b/gi)) {
      const value = match[1].toLowerCase();
      lengths.add(Number(value) || (value === 'thirty' ? 30 : value === 'sixty' ? 60 : 45));
    }
  }
  if (pairs.size !== 1 || lengths.size !== 1) return null;
  return { ...Array.from(pairs.values())[0], minutes: Array.from(lengths)[0] };
}

export function walkNotes(notes: string, call: string) {
  // Keep custom operator notes intact. Replace the stock internal call ID and
  // turn reference with guidance that is useful at the point of booking.
  const standard = /^Booking request recorded during call ([\w-]+) from caller agreement turn \d+\. Caller: .+\. This is a request only; the team must confirm it\.$/;
  if (call && standard.exec(notes)?.[1] === call) {
    return 'Awaiting confirmation. Read the transcript to check dog names, pickup suburb, duration and handling needs.';
  }
  return notes;
}

export type SavedWalk = {
  id: number; version: number; source_id: string; status: 'confirmed' | 'completed' | 'cancelled';
  dog_name: string; client_name: string; phone: string; suburb: string; notes: string;
  walk_date: string; start_time: string; minutes: number;
};

export async function findWalk(slug: string, source: string): Promise<SavedWalk | null> {
  const failure = 'Could not verify the schedule. Check the walk or try again.';
  const { data, error } = await api.runNativeContainerRequest(slug, {
    method: 'GET', path: '/api/walks/source/' + encodeURIComponent(source), query: '', headers: {}, bodyBase64: '',
  });
  if (error || data?.result?.status !== 200) throw new Error(failure);
  let walk: SavedWalk | null;
  try {
    walk = JSON.parse(new TextDecoder().decode(Uint8Array.from(atob(data.result.bodyBase64), c => c.charCodeAt(0)))).walk;
  } catch { throw new Error(failure); }
  if (walk === null) return null;
  if (!walk || walk.source_id !== source || !Number.isSafeInteger(walk.id) || !Number.isSafeInteger(walk.version) ||
      !['confirmed', 'completed', 'cancelled'].includes(walk.status) || ![30, 45, 60].includes(walk.minutes) ||
      !/^\d{4}-\d{2}-\d{2}$/.test(walk.walk_date) || !/^(?:[01]\d|2[0-3]):[0-5]\d$/.test(walk.start_time) ||
      ![walk.dog_name, walk.client_name, walk.phone, walk.suburb, walk.notes ?? ''].every(s => typeof s === 'string')) {
    throw new Error(failure);
  }
  return walk;
}

export async function saveWalk(slug: string, form: string, row: Appointment, values: FormData) {
  if (!await unchanged(slug, form, row)) throw new Error('Could not verify this request is still current. Refresh and review it again.');
  const body = { ...Object.fromEntries(values), minutes: Number(values.get('minutes')), source_id: row.id };
  const { data, error } = await api.runNativeContainerRequest(slug, {
    method: 'POST', path: '/api/walks', query: '', headers: { 'content-type': 'application/json' },
    bodyBase64: bytesToBase64(new TextEncoder().encode(JSON.stringify(body))),
  });
  if (!data?.result) throw new Error(error || 'Could not verify the booking. Check the schedule before retrying.');
  const { status, bodyBase64 } = data.result;
  const result = JSON.parse(new TextDecoder().decode(Uint8Array.from(atob(bodyBase64), c => c.charCodeAt(0))));
  if (status !== 201 || result?.ok !== true || !Number.isSafeInteger(result.id)) {
    throw new Error(typeof result?.error === 'string' ? result.error : 'Could not verify the booking. Check the schedule.');
  }
  return { id: result.id as number, walk_date: String(values.get('walk_date')), start_time: String(values.get('start_time')) };
}

// The two writes are independent. A retry must never issue another booking or
// confirm the original time after a staff member moved or cancelled the walk.
export async function confirmWalk(slug: string, form: string, row: Appointment,
  walk: Pick<SavedWalk, 'id' | 'start_time' | 'walk_date'> & { version?: number }, verify: boolean) {
  if (!await unchanged(slug, form, row)) throw new Error('Check the current request in Aokie before confirming.');
  if (verify) {
    const latest = await findWalk(slug, row.id);
    if (latest?.status !== 'confirmed' || latest.id !== walk.id || latest.walk_date !== walk.walk_date ||
        latest.start_time !== walk.start_time || (walk.version !== undefined && latest.version !== walk.version)) {
      throw new Error('The schedule changed. Review this walk again.');
    }
  }
  const saved = await api.updateAppResponse(slug, form, row.id, {
    answers: { status: 'confirmed', date: walk.walk_date, time: walk.start_time },
  });
  if (!saved.data || saved.error) throw new Error('Could not confirm the update in Aokie.');
}
