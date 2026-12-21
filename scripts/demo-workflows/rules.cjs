'use strict';

// These are deliberate negative UI steps (for example attempting a second
// allocation or releasing an unready item). The upstream scenario must also
// pass its own rendered error and follow-up assertions. All other errors fail.
const routes = {
  2: 'reservations/2/confirm', 7: 'sites/:id/returns', 8: 'holds/1/fulfil',
  17: 'orders/demo-ord-01/release', 24: 'pours/:id/dockets', 26: 'allocations',
  44: 'jobs/:id/stages/:id/start', 45: 'jobs/:id/reserve', 61: 'bookings/demo_bk_1/move',
  63: 'bookings', 73: 'roasts/demo-rst-9kg/bags', 80: 'returns', 81: 'tickets/demo-tkt-01/collect',
  92: 'revisions/demo_rev_crossover/lines',
  86: 'packets/demo_pkt_1/release', 90: 'plans/demo_pln_01/payments', 97: 'readings',
  114: 'dispatches', 120: 'kits/demo_kit_02/complete', 128: 'periods/demo_per_202603/close',
  125: 'trips/demo_trp_1/close', 132: 'appointments', 137: 'legs/demo-leg-2/depart', 149: 'bookings',
  157: 'vouchers/:id/redeem', 166: 'sessions/ses_[0-9a-f]+/lock', 176: 'events/ev_[0-9a-f]+/publish',
  195: 'appearances',
  196: 'bookings/demo_bkg_2/confirm', 197: 'events/demo-evt-wedding/apply-artwork',
  200: 'resets/demo-reset-1/complete', 206: 'placements', 209: 'orders',
  214: 'requests/demo-req-01/approve', 216: 'decisions', 218: 'releases/demo_rel_1/items',
  219: '(?:events/demo-evt-01/mark-ready|checks/demo-chk-08/resolve)',
  221: 'uploads', 227: 'approvals', 229: 'tenders/demo-tnd-2/submit',
  231: 'offers/demo-ofr-03/approve', 236: 'departures/demo-dep-1/clear',
  239: 'bookings/demo-bkg-02/check-out', 244: 'bags/demo-bag-01a/collect',
};
module.exports = function negativeStep(slug, [method, url, code]) {
  const id = Number(slug.slice(3,6));
  if (!routes[id] || method !== 'POST' || code !== ([26,61,92,97].includes(id) ? 422 : 409)) return false;
  return new RegExp('^/api/'+routes[id].replaceAll(':id','[a-zA-Z0-9_-]+')+'$').test(url);
};
