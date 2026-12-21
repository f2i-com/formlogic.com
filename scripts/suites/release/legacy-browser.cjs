const assert = require('node:assert/strict');
const { randomUUID } = require('node:crypto');
const { observe, approveMapping, enable, button, consent } = require('./mapping-browser.cjs');

const lookupIds = ['C153', 'C154', 'C155', 'C158', 'C160', 'C371'];
const extraConsent = {
  C156: /Allow the owner to select a removed component/,
  C157: /Include the time the workshop recorded completion/,
  C159: /Allow the owner to queue open requests/,
  C161: /I reviewed both the outbound stock movement/,
};

// Test setup and postconditions go through the authorised native API. The link,
// approval, delivery and compensation are always performed through the browser.
async function native(ctx) {
  const { owner: { page }, fixture, row: { setup }, base } = ctx;
  const apps = await page.request.get(base + '/api/apps', { maxRedirects: 0 });
  assert.equal(apps.status(), 200);
  const byId = new Map((await apps.json()).apps.map(app => [app.id, app.slug]));
  const csrf = (await page.context().cookies()).find(c => c.name.endsWith('_csrf'));
  assert(csrf);
  return name => async (path, input, method = input == null ? 'GET' : 'POST') => {
    const slug = byId.get(fixture.installations[setup.suite][name]);
    assert(slug);
    const [resource, query = ''] = path.split('?');
    const response = await page.request.post(base + '/api/app/' + encodeURIComponent(slug) + '/native/request', {
      headers: { Origin: base, 'X-CSRF-Token': decodeURIComponent(csrf.value) },
      data: { method, path: '/api/' + resource, query,
        headers: { 'content-type':'application/json', 'idempotency-key': randomUUID() },
        bodyBase64: input == null ? '' : Buffer.from(JSON.stringify(input)).toString('base64') },
      maxRedirects: 0,
    });
    assert.equal(response.status(), 200);
    const { result } = await response.json();
    assert([200, 201].includes(result.status), 'Native API rejected request');
    return JSON.parse(Buffer.from(result.bodyBase64, 'base64').toString());
  };
}

async function prerequisites(ctx, api) {
  const { route, row: { setup }, receipts } = ctx;
  const shift = api('FL-111');
  const plant = api('FL-113');
  if (route === 'C159') {
    const day = setup.day;
    const night = (await shift('shifts/' + day.id + '/handover', { version: day.version, handed_over_by:'Alex',
      handover_summary:'Steering requires review', incoming_shift:{ shift_code:'TEST-N', shift_date:'2026-04-10',
        shift_type:'night', crew_name:'Crew B', supervisor_name:'Sam', start_time:'18:00', end_time:'06:00' } })).incoming_shift;
    await shift('shifts/' + night.id + '/acknowledge', { version: night.version, incoming_supervisor:'Sam',
      safety_briefing_confirmed:true, critical_risks_reviewed:true, follow_up_assignments:[
        { action_id:setup.source, assigned_owner_name:'Sam', note:'Inspect steering' }] });
    const { action } = await shift('actions/' + setup.source);
    assert.deepEqual([action.origin_shift_id, action.original_owner_name, action.current_owner_name], [day.id, 'Alex', 'Sam']);
    receipts.action = action;
  } else if (route === 'C156') {
    await plant('fitments/' + setup.fit + '/remove', {
      removed_at:'2026-04-10', removed_smu:160, removal_reason:'scheduled_life', next_status:'core' });
  } else if (route === 'C157') {
    assert(receipts.C156);
    const job = 'rebuilds/' + receipts.C156;
    for (let day = 12; day <= 15; day++) await plant(job + '/advance', { entered_at:'2026-04-' + day });
    const done = await plant(job + '/complete', { completed_at:'2026-04-16', outcome:'serviceable', actual_cost_cents:100 });
    assert.equal(done.rebuild.status, 'completed');
    setup.source = receipts.C156;
  } else if (route === 'C162') {
    assert(receipts.C161);
    await api('FL-112')('dockets/' + setup.docket + '/void', { reversal_date:'2026-11-13', reason:'Test correction' });
  }
}

async function lookup(ctx, row) {
  const { route, owner: { page }, expect, step, layout, mobile, desktop } = ctx;
  step('open linked lookup');
  const link = row.getByRole('link', { name:'Open the receiving connection' });
  const { data } = await observe(page, '/workspace', 'inspect', () => link.click());
  const state = data.state;
  const area = page.locator('section[aria-label="Connections"]');
  await expect(button(area, 'Review commands')).toHaveCount(0);
  assert(!JSON.stringify(state).includes('Private'));
  if (['C153','C154','C155'].includes(route)) {
    assert.equal(state.reference.plant_code, 'CAT-793F-04');
    if (route === 'C153') assert.deepEqual(Object.keys(state.reference), ['asset_ref','plant_code','site_ref']);
    if (route === 'C154') assert(!Object.hasOwn(state.reference, 'model_code'));
    await expect(area).toContainText('Live asset reference');
  } else if (route === 'C158') {
    assert.equal(state.downtimeMinutes, 40);
    await expect(area).toContainText('40 minutes of downtime');
  } else if (route === 'C371') {
    assert.deepEqual(Object.keys(state.references[0]), ['asset_ref','component_ref']);
  } else if (route === 'C160') {
    assert.equal(state.references[0].status, 'pass');
    assert(!Object.hasOwn(state.references[0], 'inspected_at'));
  }
  await expect(area).not.toContainText(/Private (hazard|asset|fault|details|inspector)/);
  await layout(page, mobile, 'recipient-mobile');
  await layout(page, desktop, 'recipient-desktop');
  return { operation: 'scoped lookup', fields: Object.keys(state.reference ?? state.references[0]) };
}

async function legacyJourney(ctx) {
  const { route, owner, row: seed, fixture, base, enter, expect, step, receipts } = ctx;
  const { page } = owner;
  const { setup } = seed;
  const address = '/suite-installations/' + setup.suite + '?view=review';
  step('open suite and prepare installed records');
  await enter(owner, address, fixture.ownerEmail, fixture.ownerPassword);
  const api = await native(ctx);
  await prerequisites(ctx, api);
  step('open scope');
  const item = page.locator('details.su-scope').filter({ hasText: seed.purpose });
  await expect(item).toHaveCount(1);
  if (!await item.evaluate(r => r.open)) await item.locator('summary').first().click();
  if (route !== 'C162') {
    step('choose mapped records');
    await button(item, 'Review a new mapping').click();
    const selects = item.locator('select:not([disabled])');
    await selects.nth(0).selectOption(String(setup.source));
    await selects.nth(1).selectOption(String(setup.target));
    if (setup.holding) await selects.nth(2).selectOption(String(setup.holding));
    if (extraConsent[route]) await consent(item, extraConsent[route]);
    const site = item.getByLabel(/I confirm both installations cover/);
    if (await site.count()) await site.check();
    await button(item, 'Select required fields').click();
    const zone = item.getByLabel('Site time zone');
    if (await zone.count()) await zone.fill('Australia/Sydney');
    const expiry = await page.evaluate(() => {
      const date = new Date(Date.now() + 30 * 60000);
      return new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
    });
    await item.getByLabel(/Access ends/).fill(expiry);
    const grant = await approveMapping(ctx, item, false);
    assert.equal(grant.body.reference, String(setup.source));
    assert.equal(grant.body.target, String(setup.target));
    if (lookupIds.includes(route)) return lookup(ctx, item);
    if (route === 'C161') {
      assert.equal(grant.body.stockPair, true);
      receipts.stock = grant.link.linkId;
    }
  } else {
    const home = await (await page.request.get(base + '/api/suite-installations/' + setup.suite)).json();
    for (const id of ['C161', 'C162']) {
      assert.equal(home.connections.find(r => r.id === id).linkId, receipts.stock);
    }
  }
  const receiver = await item.getByRole('link', { name:'Open the receiving connection' }).getAttribute('href');
  if (route === 'C162') await item.getByRole('link', { name:'Manage permissions and delivery in the source app' }).click();
  else await enable(ctx, item, false);
  return commands(ctx, api, base + receiver);
}

module.exports = { legacyJourney };

async function commands(ctx, api, receiver) {
  const { route, row: { setup }, owner: { page }, base, receipts, expect, layout, mobile, desktop, step } = ctx;
  const act = async (op, label) => (await observe(page, '/workspace', op,
    () => button(page, label).click())).data;
  const labels = {
    C004: 'Request equipment review', C156: 'Propose rebuild', C157: 'Send completion for review',
    C159: 'Propose inspection', C161: 'Propose transfer', C162: 'Propose reversal',
  };
  step('propose via workspace');
  const proposal = await act('propose', labels[route]);
  assert.equal(proposal.status, 'review');
  const stock = ['C161', 'C162'].includes(route);
  if (!stock) {
    assert.equal(new URL(receiver).origin, base);
    await page.goto(receiver);
  }
  step('separate delivery approval');
  if (route === 'C004') {
    await expect(button(page, 'Approve request')).toBeVisible();
    await expect(button(page, 'Reserve equipment')).toHaveCount(0);
    assert.equal((await act('approve', 'Approve request')).status, 'accepted');
    await button(page, 'Reserve equipment').click();
  } else if (route === 'C156') {
    receipts.event = proposal.id;
    await button(page, 'Choose component for assessment').click();
    await expect(button(page, 'Approve and queue assessment')).toBeDisabled();
    await page.getByLabel('Removed core').selectOption(String(setup.component));
    await page.getByLabel('Workshop fault').selectOption('-');
    await page.getByLabel('Opening date').fill('2026-04-11');
    assert.equal((await act('approve', 'Approve and queue assessment')).status, 'queued');
  } else if (route === 'C159') {
    await button(page, 'Prepare road request').click();
    await expect(button(page, 'Approve and queue road request')).toBeDisabled();
    await page.getByLabel('Defect category').selectOption('corrugations');
    await page.getByLabel('Road severity').selectOption('high');
    await page.getByLabel(/Chainage in metres/).fill('460');
    assert.equal((await act('approve', 'Approve and queue road request')).status, 'queued');
  } else if (stock) {
    await button(page, 'Review transfer').click();
    const confirm = page.getByRole('button', { name: route === 'C161' ? /^Confirm deduction from/ : /^Confirm return to/ });
    const decision = await observe(page, '/workspace', 'approve', () => confirm.click());
    assert.equal(decision.body.event, proposal.id);
    assert.equal(decision.data.status, 'queued');
  } else {
    assert.equal(route, 'C157');
    await expect(button(page, 'Mark proposal reviewed')).toBeVisible();
    await expect(page.getByText(/This leaves the action open/)).toBeVisible();
  }
  await layout(page, mobile, 'recipient-mobile');
  await layout(page, desktop, 'recipient-desktop');
  if (route === 'C157') {
    const inspection = await observe(page, '/workspace', 'inspect', () => page.reload());
    const event = inspection.data.events.find(e => e.id === proposal.id);
    assert.equal(event.causation_id, receipts.event);
    assert.equal(event.status, 'review');
    const { action } = await api('FL-111')('actions/' + setup.target);
    assert.equal(action.status, receipts.action.status);
    assert.equal(action.original_owner_name, 'Alex');
    assert.equal(action.current_owner_name, 'Sam');
    step('refuse cross-app closure');
    const path = base + '/api/apps/' + encodeURIComponent(ctx.fixture.installations[setup.suite]['FL-111']) + '/workspace';
    const attempt = async (actor, body) => {
      const csrf = (await actor.context().cookies()).find(c => c.name.endsWith('_csrf'));
      assert(csrf);
      return actor.request.post(path, { headers:{ Origin:base, 'X-CSRF-Token':decodeURIComponent(csrf.value) },
        data:body, maxRedirects:0 });
    };
    const denied = await attempt(page, { ...inspection.body, operation:'resolve', event:event.id });
    assert.equal(denied.status(), 409);
    assert.equal((await denied.json()).code, 'review_only');
    step('deny other business');
    const { outsider, enter, fixture } = ctx;
    await enter(outsider, '/suite-installations/' + setup.suite + '?view=review&focus=C157',
      fixture.reviewerEmail, fixture.reviewerPassword);
    const unrelated = await attempt(outsider.page, inspection.body);
    assert([403, 404].includes(unrelated.status()));
    assert.deepEqual(outsider.errors, []);
    step('manual owner review');
    const decision = await act('acknowledge', 'Mark proposal reviewed');
    assert.equal(decision.status, 'reviewed');
    const shift = api('FL-111');
    const key = 'actions/' + setup.target;
    assert.deepEqual((await shift(key)).action, action);
    // Explicit source-side owner action using the mine app. This does not
    // establish that its guest API has a supervisor-only role restriction.
    await shift(key + '/resolve', { version:action.version, resolved_by:'Sam',
      resolution_notes:'Shift owner verified repair and recorded supervisor review' });
    const closed = (await shift(key)).action;
    assert.equal(closed.status, 'resolved');
    assert.equal(closed.original_owner_name, 'Alex');
    assert.equal(closed.resolved_by, 'Sam');
    return { operation:'reviewed completion', closure:'manual mine owner', crossAppClose:'denied', outsider:'denied' };
  }
  step('execute approved delivery');
  const post = stock ? 'Post approved movement' : route === 'C156' ? 'Send approved assessment'
    : route === 'C159' ? 'Send approved road request' : 'Confirm reservation';
  const sent = await act(route === 'C004' ? 'reserve' : 'deliver', post);
  assert.equal(sent.status, 'delivered');
  assert(sent.receipt);
  receipts[route] = sent.receipt;
  await expect(button(page, post)).toHaveCount(0);
  step('read destination records');
  if (route === 'C004') {
    const hire = api('FL-001');
    const path = 'bookings/' + sent.receipt;
    const { booking } = await hire(path);
    assert.equal(booking.lines.length, 1);
    await hire(path, { status:'active', version:booking.version }, 'PATCH');
    const line = { booking_line_id:booking.lines[0].id };
    const available = async () => (await hire('availability?start_date=2030-10-05&end_date=2030-10-07')).items[0].available_qty;
    await hire(path + '/returns', { lines:[{ ...line, qty_returned:2, return_condition:'good' }] });
    assert.equal(await available(), 2);
    await hire(path + '/returns', { lines:[{ ...line, qty_returned:1, return_condition:'damaged',
      placed_in_maintenance:true, inspector_notes:'Damaged casing' }] });
    assert.equal(await available(), 2);
    return { operation:'reserved kit and processed damage', available:2 };
  }
  if (stock) {
    const { movements } = await api('FL-115')('movements');
    const posted = movements.filter(m => m.status === 'posted');
    assert.equal(posted.length, route === 'C161' ? 1 : 2);
    assert.equal(posted.filter(m => m.id === sent.receipt).length, 1);
    const net = posted.reduce((sum, m) => sum + (m.to_pile_id === setup.holding ? 1 : -1) * m.qty_kg, 0);
    assert.equal(net, route === 'C161' ? 10000 : 0);
    return { operation: route === 'C161' ? 'stock transfer' : 'compensating movement', netKg: net };
  }
  if (route === 'C159') {
    const { requests } = await api('FL-116')('requests');
    const match = requests.filter(r => r.id === sent.receipt);
    assert.equal(match.length, 1);
    assert.equal(match[0].chainage_m, 460);
    return { operation:'road defect request', workOrderAuthorised:false };
  }
  const { rebuilds } = await api('FL-113')('rebuilds');
  const jobs = rebuilds.filter(r => !r.is_demo);
  assert.equal(jobs.length, 1);
  assert.equal(jobs[0].id, sent.receipt);
  return { operation:'queued internal assessment delivered', rebuilds:jobs.length };
}
