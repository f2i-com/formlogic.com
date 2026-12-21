'use strict';

// Bundled apps use a common shell but different forms and confirmation screens.
// Use the selected sample day. A unique reference must round-trip through the sandbox.
const flows = {
  'agrilog-farm': ['job-new', 'Schedule a paddock job', { assigned_to: '$', notes: 'Check soil moisture' }, '', 'jobs'],
  'aokie-receptionist': ['call-new', 'Log a simulated inbound call', { caller_name: '$', caller_phone: '0400000000', opening_turn: 'Could I book a visit?' }],
  'brewdesk-cafe-ops': ['pos-add', 'Send a counter order to the barista', {}, '', 'barista'],
  'catercraft-catering': ['job-new', 'Prepare a catering quote', { event_name: '$', venue_address: 'Studio 2' }],
  'cleanshift-cleaning': ['job-new', 'Schedule a team clean', { start_time: '17:15', notes: '$' }],
  'clinic-appointment-intake': ['appt-new', 'Book a consultation with a provider', { appt_time: '17:15', room: '$' }],
  'counterflow-retail-ops': ['today-log-sale', 'Sell a stock item and check movements', { reference: '$', reason: '$' }, '', 'movements'],
  'customer-service': ['ticket-new', 'Create a support ticket', { customer_name: 'Sam Example', email: 'sam@example.invalid', subject: '$', description: 'Please send a duplicate receipt.' }],
  'event-management': ['att-new', 'Register an event guest', { attendee_name: '$', email: 'guest@example.invalid' }, 'checkin'],
  'finance-os-au': ['wb-new-client', 'Onboard an Australian prospect', { first_name: '$', last_name: 'Example' }, '', 'clients'],
  'finance-os-us': ['desk-new-client', 'Onboard a US prospect', { first_name: '$', last_name: 'Example' }, '', 'clients'],
  'fitstudio-coaching': ['session-new', 'Schedule a coaching session', { session_time: '17:15', notes: '$' }],
  'fleetflow-fleet': ['cmd-log-trip', 'Record a vehicle trip', { destination: '$', fuel_cost: '15.00' }, '', 'trips'],
  'grillstack-burger-ops': ['pos-add', 'Send a counter order to the kitchen', {}, '', 'kds'],
  'hr-people': ['cand-new', 'Add a candidate to hiring', { first_name: '$', last_name: 'Example', email: 'candidate@example.invalid' }, '', 'hiring'],
  'inventory-purchase-orders': ['today-new-po', 'Create a purchase order with a line item', {}],
  'job-invoice-management': ['job-new', 'Register a consulting job', { title: '$', estimated_value: '200.00' }, '', 'jobs'],
  'mechanic-workshop': ['card-new', 'Book a vehicle into the workshop', { complaint: '$', technician: 'Sam' }],
  'ohs-qms': ['ohs-inc-new', 'Log a workplace incident', { incident_title: '$', location: 'South gate', description: 'Uneven step reported at the entrance.' }, 'incidents'],
  'passmaster-restaurant': ['floor-new-res', 'Make a dinner reservation', { guest_name: '$', res_time: '18:15' }, '', 'reservations'],
  'pawroute-pet-care': ['walk-new', 'Book a solo walk', { walk_time: '17:15', walk_notes: '$' }],
  'plumbing-field-service': ['job-new', 'Book a plumbing repair', { description: '$', assigned_tech: 'Sam', scheduled_time: '17:15' }],
  'property-maintenance': ['req-new', 'Log a property maintenance request', { description: '$' }],
  'repairbench-device-repair': ['quick-intake', 'Open a device repair ticket', { brand: 'Test', model: '$', issue_type: 'Screen', condition_notes: 'Screen scratch' }],
  'salon-beauty-studio': ['appt-new', 'Book a salon service with a stylist', { appt_time: '17:15', notes: '$' }],
  'sitepulse-site-diary': ['diary-new', 'Record the daily site diary', { work_completed: '$' }, '', 'diary'],
  'stayready-short-stay': ['turnover-new', 'Schedule a cleaner turnover', { start_time: '17:15', notes: '$' }],
  'tutortrack-tutoring': ['lesson-new', 'Book a tutoring lesson', { start_time: '17:15', fee: '55.00', notes: '$' }],
  'venueops-venue-hire': ['bk-new', 'Reserve a venue space', { client_name: '$', start_time: '06:00', end_time: '06:30' }],
};

// A follow-up must address the newly created record, never the first sample row.
// Each entry names the management endpoint, UI action and persisted state to verify.
const transitions = {
  'agrilog-farm': ['jobs', 'job-status', 'In progress', 'start the job'],
  'aokie-receptionist': ['calls', 'call-to-booking', 'Confirmed', 'convert the call into a confirmed appointment'],
  'brewdesk-cafe-ops': ['tickets', 'ticket-bump', 'Pulling shots', 'start a barista ticket'],
  'catercraft-catering': ['jobs', 'job-stage', 'Confirmed', 'confirm the event'],
  'cleanshift-cleaning': ['jobs', 'job-bump', 'En Route', 'dispatch the team'],
  'clinic-appointment-intake': ['appointments', 'appt-status', 'Checked In', 'check in the patient'],
  'customer-service': ['tickets', 'ticket-quick-resolve', 'Resolved', 'resolve it'],
  'event-management': ['attendees', 'att-toggle-ci', true, 'check the guest in', 'checked_in'],
  'finance-os-au': ['clients', 'client-edit', 'contact@example.invalid', 'update contact details', 'email'],
  'finance-os-us': ['clients', 'us-client-edit', 'contact@example.invalid', 'update contact details', 'email'],
  'fitstudio-coaching': ['sessions', 'session-status', 'Checked In', 'check in the client'],
  'grillstack-burger-ops': ['tickets', 'ticket-bump', 'Cooking', 'start cooking the ticket'],
  'hr-people': ['candidates', 'cand-stage', 'Screening', 'advance the candidate to screening', 'stage'],
  'inventory-purchase-orders': ['pos', 'po-receive-all', 'Received', 'receive the stock'],
  'job-invoice-management': ['jobs', 'job-advance', 'Quoted', 'advance it to quoted'],
  'mechanic-workshop': ['cards', 'card-status', 'Diagnosing', 'start diagnosis'],
  'ohs-qms': ['incidents', 'ohs-inc-advance', 'Investigating', 'open the investigation', 'investigation_status'],
  'passmaster-restaurant': ['reservations', 'res-seat', 'Seated', 'seat the party'],
  'pawroute-pet-care': ['walks', 'walk-start', 'In Progress', 'start the walk'],
  'plumbing-field-service': ['jobs', 'job-status', 'En Route', 'mark the technician en route'],
  'property-maintenance': ['requests', 'req-status', 'Triaged', 'triage it'],
  'repairbench-device-repair': ['jobs', 'job-advance', 'Diagnosing', 'start diagnosis'],
  'salon-beauty-studio': ['appointments', 'appt-bump', 'Confirmed', 'check the client in'],
  'sitepulse-site-diary': ['diaries', 'diary-sign', 'Sam Example', 'sign off on the entry', 'signed_by'],
  'stayready-short-stay': ['command', 'turnover-bump', 'Cleaning', 'start the clean'],
  'tutortrack-tutoring': ['lessons', 'lesson-complete-log', 'Completed', 'complete it with a progress note'],
  'venueops-venue-hire': ['bookings', 'bk-status', 'Completed', 'complete the booking'],
};

function records(value, mark) {
  if (!value || typeof value !== 'object') return [];
  const children = Object.values(value);
  if (value.id && children.some(field => typeof field === 'string' && field.includes(mark))) return [value];
  return children.flatMap(child => records(child, mark));
}

module.exports = async function bundled({ page, frame, slug, width, expect, assert }) {
  const app = slug.replace(/-softn$/, '');
  const flow = flows[app];
  const waitForData = 35000;
  assert(flow, 'No bundled workflow for ' + slug);
  const [start, task, fields, before, after] = flow;
  const mark = 'Demo' + width + Date.now().toString(36).slice(-4);
  const action = name => frame.locator(`[data-action="${name}"]:visible`).first();
  const navigate = async path => {
    const nav = frame.locator(`.tk-rail a[href="#/${path}"]`).first();
    if (await frame.locator('.tk-nav-trigger').isVisible()) await frame.locator('.tk-nav-trigger').click();
    await nav.click();
  };
  const firstOption = async select => {
    // The order builder mounts before its supplier list arrives.
    const first = select.locator('option[value]:not([value=""]):not(:disabled)').first();
    await first.waitFor({ state: 'attached', timeout: waitForData });
    const value = await first.getAttribute('value');
    assert(value, 'No guest records to choose from');
    await select.selectOption(value);
  };
  // The listing can be taller than the browser, especially with the branding toolbar.
  // Bring its viewport into the middle before using the sheet at the bottom of the app.
  const viewer = await frame.frameElement();
  const centreViewer = () => viewer.evaluate(el => el.scrollIntoView({ block: 'center', behavior: 'instant' }));
  const clickInSheet = async button => {
    // A long sheet can scroll both its own body and the outside listing.
    await button.evaluate(el => el.scrollIntoView({ block: 'center', behavior: 'instant' }));
    await centreViewer();
    await button.click();
  };
  await centreViewer();
  await expect(frame.locator('.tk-page')).toBeVisible({ timeout: waitForData });
  await expect(frame.locator('.k-busy.is-on, .k-skeleton:visible')).toHaveCount(0, { timeout: waitForData });
  if (before) await navigate(before);
  await action(start).click();
  let submit;
  if (start === 'pos-add') {
    await frame.locator('[data-docket-field="docketCustomer"]').fill(mark);
    submit = action('docket-fire');
  } else if (start === 'today-new-po') {
    await firstOption(frame.locator('[data-po-field="supplier_id"]'));
    await action('po-line-add').click();
    await frame.locator('[data-po-field="notes"]').fill(mark);
    submit = frame.locator('[data-action="po-save"][data-status="Ordered"]');
  } else {
    const form = frame.locator('.k-dialog form').last();
    await expect(form).toBeVisible();
    for (const select of await form.locator('select[required]').all()) {
      if (!(await select.inputValue())) await firstOption(select);
    }
    for (const [name, value] of Object.entries(fields)) {
      const field = form.locator(`[name="${name}"]`);
      if (await field.evaluate(el => el.tagName === 'SELECT')) await field.selectOption(value);
      else await field.fill(value === '$' ? mark : value);
    }
    submit = form.locator('button[type="submit"]');
  }
  const readbacks = [];
  const odometers = new Map();
  const watch = response => {
    if (!response.url().endsWith('/demo/request')) return;
    const request = response.request().postDataJSON();
    if (request.method === 'GET') {
      response.json().then(data => {
        if (request.path === '/api/vehicles') {
          for (const vehicle of data.vehicles) odometers.set(Number(vehicle.id), Number(vehicle.odometer_km));
        }
        for (const record of records(data, mark)) readbacks.push({ path: request.path.split('?')[0], record });
      }).catch(() => {});
    }
  };
  page.on('response', watch);
  try {
    const [result] = await Promise.all([
      page.waitForResponse(response => response.url().endsWith('/demo/request') &&
        response.request().postDataJSON()?.method === 'POST', { timeout: waitForData }),
      clickInSheet(submit),
    ]);
    assert(result.ok(), task + ' failed at save with status ' + result.status());
    await expect(frame.locator('.k-dialog')).toHaveCount(0, { timeout: 10000 });
    if (after) {
      await expect(frame.locator('.k-busy.is-on')).toHaveCount(0, { timeout: waitForData });
      await navigate(after);
    }
    await expect.poll(() => readbacks.length, { timeout: waitForData, message: 'Saved reference was not read back from the demo' }).toBeGreaterThan(0);
    await expect(frame.locator('.tk-main')).toContainText(mark, { timeout: waitForData });
    const step = transitions[app];
    if (app === 'counterflow-retail-ops') {
      const { product, movement } = await result.json();
      assert.equal(Number(movement.quantity_change), -1);
      assert.equal(Number(product.current_stock), Number(movement.stock_after));
      await expect.poll(() => readbacks.some(({ path, record }) =>
        path === '/api/movements' && record.id === movement.id &&
        Number(record.stock_after) === Number(product.current_stock))).toBe(true);
      return task + ' against the updated stock balance';
    }
    if (app === 'fleetflow-fleet') {
      const { trip, vehicleOdometerUpdated } = await result.json();
      assert(vehicleOdometerUpdated);
      assert.equal(Number(trip.distance_km), Number(trip.end_odometer) - Number(trip.start_odometer));
      await expect.poll(() => odometers.get(Number(trip.vehicle_id))).toBe(Number(trip.end_odometer));
      return task + ' and verify both mileage and the updated vehicle odometer';
    }
    assert(step, 'Missing follow-up for ' + slug);
    const [collection, next, target, label, key = 'status'] = step;
    const matching = list => list.filter(row => row.path.split('/')[2] === collection);
    await expect.poll(() => matching(readbacks).length, {
      timeout: waitForData, message: 'No saved reference found on ' + collection,
    }).toBeGreaterThan(0);
    const saved = matching(readbacks).at(-1).record;
    const id = Number(saved.id);
    assert(Number.isSafeInteger(id) && id > 0, 'Expected a saved record ID');
    const byId = `[data-id="${id}"]`;
    const follow = frame.locator(`[data-action="${next}"]${byId}:visible`).first();
    const sheet = frame.locator('.k-dialog form').last();
    const confirm = sheet.locator('button[type="submit"]');
    const advance = async () => {
      if (next === 'cand-stage') {
        await frame.locator(`[data-change="cand-stage"]${byId}`).selectOption(target);
      } else if (next === 'call-to-booking') {
        await action(next).click();
        await expect(sheet.locator('[name="caller_name"]')).toHaveValue(mark);
        await sheet.locator('[name="service"]').fill('Studio visit');
        await sheet.locator('[name="status"]').selectOption(target);
        await clickInSheet(confirm);
      } else if (next.endsWith('client-edit')) {
        const select = next === 'client-edit' ? 'select-client' : 'us-select-client';
        await frame.locator(`[data-action="${select}"]${byId}`).click();
        await follow.click();
        await sheet.locator('[name="email"]').fill(target);
        await clickInSheet(confirm);
      } else if (next === 'diary-sign') {
        await follow.click();
        await sheet.locator('[name="signed_by"]').fill(target);
        await clickInSheet(confirm);
      } else if (next === 'po-receive-all') {
        await follow.click();
        await frame.locator('.k-dialog .k-btn--primary').click();
      } else if (next === 'lesson-complete-log') {
        await follow.click();
        await sheet.locator('[name="notes"]').fill('Completed exercises for ' + mark);
        await clickInSheet(confirm);
      } else if (next === 'res-seat') {
        await follow.click();
        await clickInSheet(confirm);
      } else if (['job-advance', 'ticket-quick-resolve', 'att-toggle-ci', 'walk-start'].includes(next)) {
        await follow.click();
      } else {
        await frame.locator(`[data-action="${next}"]${byId}[data-status="${target}"]:visible`).first().click();
      }
    };
    readbacks.length = 0;
    const [changed] = await Promise.all([
      page.waitForResponse(response => response.url().endsWith('/demo/request') &&
        ['POST', 'PUT'].includes(response.request().postDataJSON()?.method), { timeout: waitForData }),
      advance(),
    ]);
    assert(changed.ok(), 'Could not ' + label + ' (HTTP ' + changed.status() + ')');
    await expect(frame.locator('.k-dialog')).toHaveCount(0, { timeout: waitForData });
    if (next === 'call-to-booking') {
      // Changing tabs while the call list refreshes can race a second load.
      await expect.poll(() => matching(readbacks).length, { timeout: waitForData }).toBeGreaterThan(0);
      await navigate('bookings');
      await expect(frame.locator('.tk-main')).toContainText(mark, { timeout: waitForData });
    }
    const verified = () => {
      if (next === 'call-to-booking') {
        return readbacks.some(({ path, record }) => path === '/api/appointments' &&
          Number(record.call_id) === id && record.status === target);
      }
      return matching(readbacks).some(({ record }) => Number(record.id) === id &&
        (target === true ? [true, 1, '1'].includes(record[key]) : record[key] === target));
    };
    await expect.poll(verified, { timeout: waitForData, message: 'Unable to verify ' + label + ' in the refreshed record' }).toBe(true);
    return task + ', ' + label + ' and verify the saved result';
  } finally {
    page.off('response', watch);
  }
};
