import profiles from '../../data/turnkeyReceptionists.json';

const guidance = {
  booking: 'For a booking, agree on a preferred local date and time, read them back and use request_appointment once. Explain that the team must confirm the request. Leave changes and cancellations to the team.',
  order: 'Ask for item names, quantities, changes and when the customer needs them. Read back the final corrected order and callback number. Tell the caller the team will check and confirm. Do not place orders, accept payment or create appointments. Pass changes to existing orders to staff.',
  support: 'Keep the issue private. Take a short message for the team to follow up. Do not disclose records, change accounts or create appointments.',
  enquiry: 'Ask when the team can call back and summarise the enquiry for them. Do not create an appointment.',
};

export type ReceptionistProfile = {
  service: string;
  mode: keyof typeof guidance;
  intake: string;
};

export const requestTypes = {
  booking: 'Booking requests', order: 'Order requests', support: 'Support calls', enquiry: 'Enquiries',
};

const walking: ReceptionistProfile = {
  service: 'Dog walking',
  mode: 'booking',
  intake: 'Ask for the suburb, number of dogs, their names, the preferred walking day and time, a 30, 45 or 60 minute walk and any handling needs. Record the service as Dog walking. Repeat the details so staff can check the transcript. Leave keys and access codes for the team to arrange privately.',
};

const takeaway: ReceptionistProfile = {
  service: 'Takeaway food',
  mode: 'order',
  intake: 'Pickup only. Use the supplied menu for items and prices. Ask one short question, then stop and wait for the caller. Ask about dietary needs and allergies. Never assume none. Leave unanswered questions and all allergy checks to staff. Never guarantee ingredient safety. Check sizes, changes, pickup day and time including AM or PM. Leave delivery and substitutions to staff. Only take a request. Never say it was sent or accepted. Wait for the caller to confirm the readback.',
};

// Early SoftN archives omitted the optional manifest ID. Match their original
// manifest names even when the owner renames the installed workspace.
const legacyNames = new Map([
  ['Wedding Seating & Guest Responses', 'fl-191'],
  ['Photo Booth Hire & Event Templates', 'fl-197'],
  ['Voice-Over Script & Pickup Management', 'fl-207'],
  ['FL-217 · Data Import Mapping & Reconciliation', 'fl-217'],
  ['Meeting Room AV Support & Equipment Checks', 'fl-219'],
  ['Staff Rostering & Shift Swaps', 'fl-231'],
  ['Work Vehicle Pool Reservations', 'fl-239'],
  ['Customer Order Pickup & Collection Queue', 'fl-244'],
]);
const records = new Map(Object.entries(profiles));
const byCode = new Map(Object.entries(profiles).map(([slug, p]) => [slug.slice(0, 6), p]));

export function receptionistProfile(appName: string, manifest?: string) {
  let id = '', name = '';
  try {
    const meta = JSON.parse(manifest ?? '{}');
    if (typeof meta.id === 'string') id = meta.id;
    if (typeof meta.name === 'string') name = meta.name;
    if ((!id || /^formlogic\.app\.[a-f0-9-]{36}$/.test(id)) && legacyNames.has(name) && records.has(meta.slug) &&
        meta.slug.slice(0, 6) === legacyNames.get(name)) id = meta.slug;
  } catch { /* An incomplete editor draft can still use the generic setup. */ }
  return profileForPack(appName, id, name);
}

export function profileForPack(appName: string, id: string, name = '') {

  // A mutable workspace name or a partial FL code is never an identity.
  const record = id ? records.get(id) : byCode.get(legacyNames.get(name) ?? '');
  const walkSchedule = id === 'dog-walking';
  const foodOrders = id === 'food-orders';
  const profile: ReceptionistProfile = walkSchedule ? walking : foodOrders ? takeaway
    : record && Object.hasOwn(guidance, record.mode) ? { ...record, mode: record.mode as ReceptionistProfile['mode'] }
    : { service: appName, mode: 'enquiry',
      // Keep the legacy question suggestion without assigning a booking profile or connecting a schedule.
      intake: /^dog[ -]walking$/i.test(appName.trim())
        ? 'For a dog walking enquiry, ask for the suburb and number of dogs. Leave the details for staff.'
        : 'Ask what the caller needs and take a short message.' };
  const mapped = walkSchedule || foodOrders || (!!record && Object.hasOwn(guidance, record.mode));
  // Use the same catalogue gate for onboarding and the owner's calendar.
  // A workspace name alone cannot opt an unrelated native project in.
  const acceptsAppointments = !!record && !walkSchedule && !foodOrders && profile.mode !== 'order' &&
    (records.has(id) || (!id && legacyNames.has(name)));
  const reviewOnly = profile.mode === 'enquiry' || profile.mode === 'support';
  return { profile, walkSchedule, foodOrders, acceptsAppointments, mapped, reviewOnly };
}

export const reviewMarker = '[FormLogic Review only v1]';

export function suggestedBrief(profile: ReceptionistProfile) {
  const review = profile.mode === 'support' || profile.mode === 'enquiry';
  return [
    ...(review ? [reviewMarker, 'Only take a message for human review. Never book, post, change or void records.'] : []),
    'Handle calls about ' + profile.service + '. Ask for the caller’s name and callback number.',
    profile.intake, guidance[profile.mode],
    'Never promise availability, quote unverified prices, or ask for payment details or access codes. Leave checks against business records to staff.',
  ].join(' ');
}
