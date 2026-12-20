import { api } from '../../lib/api';

type ResourceOption = { id: string; name: string; room_id?: string };
export type ResourceList = { timezone: string; resources: ResourceOption[]; accounts: ResourceOption[]; extras: ResourceOption[] };
export type Selection = { resource: string; account: string; extra: string };
export const blankSelection: Selection = { resource: '', account: '', extra: '' };
export type ResourceDesk = {
  kind: 'hire' | 'room'; label: string; account?: string; extras?: boolean; help: string;
};

const hire: ResourceDesk = {
  kind: 'hire', label: 'Equipment',
  help: 'Reserve one unit for one calendar day. Minutes set the pickup window. Staff handle handover, returns, deposits and payment.',
};
const practice: ResourceDesk = {
  kind: 'room', label: 'Practice room', account: 'Practitioner', extras: true,
  help: 'The room, practitioner and any selected equipment must all be available. Choose a staff-managed practitioner for telephone reservations.',
};
const meeting: ResourceDesk = {
  kind: 'room', label: 'Meeting room',
  help: 'Create a meeting for one attendee. Allow time for the room’s preparation checks. Staff arrange additional attendees and AV services.',
};
const studio: ResourceDesk = {
  kind: 'room', label: 'Recording room', account: 'Studio project',
  help: 'Reserve studio time under a dedicated project for phone bookings. Staff arrange the engineer and any other equipment.',
};
const hall: ResourceDesk = {
  kind: 'room', label: 'Hall space', account: 'Booking group',
  help: 'Create a single session for the selected space. Use a staff-managed group dedicated to phone bookings. Staff handle charges and recurring sessions.',
};
export function resourceDesk(manifest?: string): ResourceDesk | undefined {
  if (!manifest) return;
  try {
    const { id, name, slug } = JSON.parse(manifest);
    switch (id) {
      case 'fl-001-equipment-hire': return hire;
      case 'fl-149-practice-room-bookings': return practice;
      case 'fl-188-community-hall-bookings': return hall;
      case 'fl-210-recording-studio-mixes': return studio;
      case 'fl-219-meeting-room-av-checks': return meeting;
    }
    if ((!id || /^formlogic\.app\.[a-f0-9-]{36}$/.test(id)) && slug === 'fl-219-meeting-room-av-checks'
        && name === 'Meeting Room AV Support & Equipment Checks') return meeting;
  } catch { /* A partially edited manifest cannot support direct reservations. */ }
}

const idPattern = /^(?!-$)[\w.:-]{1,96}$/;
export function savedSelection(brief: string, app: string, spec?: ResourceDesk): Selection | undefined {
  if (!brief.includes('[Appointment resource')) return;
  const lines = brief.trim().split(/\r?\n/);
  const m = /^\[Appointment resource: (room|hire) \| ([a-f0-9-]{36}) \| ([\w.:-]{1,96}) \| ([\w.:-]{1,96}) \| ([\w.:-]{1,96})\]$/.exec(lines[4]);
  if (!m || m[1] !== spec?.kind || m[2] !== app || m[3] === '-' || !!spec.account !== (m[4] !== '-') ||
      (!spec.extras && m[5] !== '-') || brief.split('[Appointment resource').length !== 2) {
    throw new Error('The resource settings do not match this app. Review the dedicated receptionist’s saved instructions.');
  }
  return { resource: m[3], account: m[4] === '-' ? '' : m[4], extra: m[5] === '-' ? '' : m[5] };
}
export function binding(spec: ResourceDesk, app: string, choice: Selection) {
  const { resource, account, extra } = choice;
  if (!idPattern.test(resource) || (spec.account ? !idPattern.test(account) : !!account) ||
      (extra && (!spec.extras || !idPattern.test(extra)))) throw new Error('Choose a valid resource for this desk.');
  return [spec.kind, app, resource, account || '-', extra || '-'].join(' | ');
}
export function selectionName(spec: ResourceDesk, list: ResourceList | undefined, choice: Selection) {
  if (!list || (spec.account && !list.accounts.some(a => a.id === choice.account))) return '';
  const item = list.resources.find(r => r.id === choice.resource);
  const extra = list.extras.find(e => e.id === choice.extra && (!e.room_id || e.room_id === choice.resource));
  if (!item || (choice.extra && !extra)) return '';
  return item.name + (extra ? ' with ' + extra.name : '');
}
export async function resourceList(slug: string): Promise<ResourceList> {
  const { data, error } = await api.runNativeContainerRequest(slug, {
    method: 'GET', path: '/api/aokie/resources', query: '', headers: {}, bodyBase64: '',
  });
  const unavailable = new Error('Could not load bookable resources. Check the app version (1.1 or later), owner access and setup.');
  if (error || data?.result?.status !== 200) throw unavailable;
  const list = JSON.parse(new TextDecoder().decode(Uint8Array.from(atob(data.result.bodyBase64), c => c.charCodeAt(0))));
  if (typeof list?.timezone !== 'string') throw unavailable;
  for (const group of [list.resources, list.accounts, list.extras]) {
    if (!Array.isArray(group) || new Set(group.map(r => r?.id)).size !== group.length ||
        !group.every(r => typeof r?.id === 'string' && idPattern.test(r.id) && typeof r.name === 'string' && r.name.trim())) throw unavailable;
  }
  return list;
}
