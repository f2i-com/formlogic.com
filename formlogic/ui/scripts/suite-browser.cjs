// Started only by suite-browser.py with a local disposable MySQL server.
const { chromium, expect } = require('@playwright/test');
const { execFileSync } = require('node:child_process');
const { randomUUID } = require('node:crypto');
const { basename, dirname, join, resolve } = require('node:path');
const { existsSync, mkdirSync, writeFileSync, readFileSync } = require('node:fs');
const assert = require('node:assert/strict');
const [port, backend, mode, screenshots] = process.argv.slice(2);
const origin = 'http://127.0.0.1:' + port;
assert(/^\d{1,5}$/.test(port) && process.env.APP_URL === origin && process.env.DB_HOST === '127.0.0.1');
assert(/^fl_test_[0-9a-f]{16}$/.test(process.env.DB_DATABASE));
assert(resolve(backend) === join(dirname(dirname(backend)), process.env.DB_DATABASE, 'backend'));
assert(basename(dirname(dirname(backend))).startsWith('fl-suite-ui-') && !existsSync(join(backend, '.env')));

async function checkPublic(page, errors, screenshot) {
  const catalogue = JSON.parse(readFileSync(join(backend, 'resources/suites/catalogue.v1.json'), 'utf8'));
  const verified = [];
  const seen = new Set();
  const unique = rows => [...new Set(rows)].sort();
  const details = async path => {
    const response = await page.request.get(origin + '/api/suites' + path, { maxRedirects: 0 });
    assert.equal(response.status(), 200, 'GET /api/suites' + path);
    const result = await response.json();
    assert.equal(result.installEnabled, false);
    return result;
  };
  const directory = await details('');
  assert.equal(directory.suites.length, 25);
  assert.deepEqual(directory.suites.map(item => item.slug).sort(), Object.keys(catalogue.suites).sort());
  const plans = [];
  page.on('request', request => {
    const path = new URL(request.url()).pathname;
    if (/^\/api\/suite/.test(path) && request.method() !== 'GET') plans.push(path);
  });
  async function inspect(width, expected, suite) {
    await page.setViewportSize({ width, height: 900 });
    assert.equal(await page.locator('.su').evaluate(node => node.scrollWidth > node.clientWidth + 1), false);
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1), false);
    if (!suite) {
      assert.deepEqual((await page.locator('.su-card').evaluateAll(rows => rows.map(a => a.getAttribute('href')))).sort(), expected);
      return;
    }
    const apps = await page.locator('.su a[href^="/packs/"]').evaluateAll(rows =>
      rows.map(a => [a.getAttribute('href'), a.textContent]));
    assert.deepEqual(apps.sort(), expected);
    const rendered = await page.locator('.su-scope:visible').evaluateAll(rows =>
      rows.map(row => [row.querySelector('summary strong').textContent, row.querySelector('summary .su-sub').textContent]));
    const routes = suite.core.routes.map(key => {
      const row = catalogue.routes[key];
      return [row.purpose, catalogue.apps[row.source].name + ' → ' + catalogue.apps[row.destination].name];
    });
    assert.deepEqual(rendered.sort(), routes.sort());
    await expect(page.locator('.su-check input:checked')).toHaveCount(expected.length);
    await expect(page.getByText(/Suite installation is paused/)).toBeVisible();
    await expect(page.locator('.su-action')).toHaveCount(0);
  }
  await page.goto(origin + '/suites');
  await expect(page.locator('.su-card')).toHaveCount(25);
  for (const width of [1440, 360]) {
    await inspect(width, directory.suites.map(row => '/suites/' + row.slug).sort());
    await screenshot('public-directory-' + width);
  }
  const suiteList = [catalogue.suites.mining, ...directory.suites.filter(suite => suite.slug !== 'mining')];
  for (const suite of suiteList) {
    const path = '/' + suite.slug;
    const response = await details(path);
    const definition = catalogue.suites[suite.slug];
    assert.deepEqual(response.suite.core, definition.core);
    assert.deepEqual(response.suite.options, definition.options);
    const starts = [definition.core, ...definition.options];
    const ids = unique([...starts.flatMap(item => item.routes), ...definition.optional_proposals]);
    const expectedApps = unique([...starts.flatMap(item => item.apps),
      ...ids.flatMap(key => [catalogue.routes[key].source, catalogue.routes[key].destination])]);
    assert.deepEqual(response.routes.map(row => row.id).sort(), ids);
    assert.deepEqual(response.apps.map(row => row.id).sort(), expectedApps);
    const byStart = (type, id) => starts.filter(start => start[type].includes(id)).map(start => start.id ?? definition.id).sort();
    for (const { selected_by, ...row } of response.apps) {
      assert.deepEqual(row, catalogue.apps[row.id]);
      if (selected_by) assert.deepEqual(selected_by, byStart('apps', row.id));
    }
    for (const { grantedFields, requested_by, ...row } of response.routes) {
      const { requested_by: _all, ...global } = catalogue.routes[row.id];
      assert.deepEqual(row, global);
      assert.deepEqual(grantedFields ?? [], []);
      assert.deepEqual(requested_by, byStart('routes', row.id));
      seen.add(row.id);
    }
    await page.goto(origin + '/suites' + path);
    await expect(page.locator('.su-title h1')).toHaveText(definition.name);
    const expected = definition.core.apps.map(key => ['/packs/' + catalogue.apps[key].slug, catalogue.apps[key].name]).sort();
    for (const width of [1440, 360]) {
      await inspect(width, expected, definition);
      if (suite.slug === 'mining') await screenshot('public-mining-' + width);
    }
    verified.push({ slug: suite.slug, widths: [1440, 360], apps: expected.length, routes: definition.core.routes.length });
  }
  assert.deepEqual(plans, []);
  assert.deepEqual(errors, []);
  assert.equal([...seen].filter(id => id.startsWith('C')).length, 450);
  assert.deepEqual([...seen].sort(), Object.keys(catalogue.routes).sort());
  const summary = { verified, uniqueRoutesCompared: seen.size, errors, plans };
  if (screenshots) writeFileSync(join(screenshots, 'public-browser.json'), JSON.stringify(summary, null, 2));
  console.log('PASS', verified.length, 'cores at 1440 and 360 px,', seen.size, 'unique API route designs, no suite writes');
}

async function guestApps(page, url) {
  const home = await (await page.request.get(origin + '/api' + new URL(url).pathname)).json();
  const { apps } = await (await page.request.get(origin + '/api/apps')).json();
  const slug = id => apps.find(app => app.id === home.apps.find(app => app.id === id).appId).slug;
  const csrf = (await page.context().cookies()).find(cookie => cookie.name.endsWith('_csrf'));
  assert(csrf);
  const guest = key => async (path, body) => {
    const response = await page.request.post(origin + '/api/app/' + encodeURIComponent(slug(key)) + '/native/request', {
      headers: { Origin: origin, 'X-CSRF-Token': decodeURIComponent(csrf.value) },
      data: { method: body ? 'POST' : 'GET', path: '/api/' + path, query: '',
        headers: { 'content-type': 'application/json', 'idempotency-key': randomUUID() },
        bodyBase64: body ? Buffer.from(JSON.stringify(body)).toString('base64') : '' },
      maxRedirects: 0,
    });
    const envelope = await response.json();
    assert(response.ok(), key + ' ' + path + ' ' + response.status() + ' ' + (envelope.code || envelope.message));
    const result = envelope.result;
    const decoded = Buffer.from(result.bodyBase64, 'base64').toString();
    assert([200,201].includes(result.status), key + ' ' + path + ' ' + (body?.item_code ?? '') + ' ' + result.status + ' ' + decoded.slice(0,180));
    return JSON.parse(decoded);
  };
  guest.installedId = key => home.apps.find(app => app.id === key).appId;
  return guest;
}

async function checkLookup(page, button, consume, screenshot, errors) {
  await page.goto(origin + '/suites/equipment-hire');
  await page.getByLabel('Business name').fill('Example hire');
  await page.getByLabel('Site name or code').fill('West');
  const planned = page.waitForResponse(r => r.url().endsWith('/api/suite-plans'));
  await button('Check workspace').click();
  const plan = await (await planned).json();
  assert.equal(plan.canInstallApps, true, JSON.stringify(plan.blockers));
  assert.equal(plan.apps.length, 5);
  const lookup = plan.connections.find(row => row.id === 'C001');
  assert.equal(lookup.state, 'draft', lookup.reason);
  assert(!lookup.enabled);
  await button('Install suite').click();
  await consume('Hire depot');
  const url = page.url();
  const guest = await guestApps(page, url);
  const register = guest('FL-243');
  const hire = guest('FL-001');
  await register('setup', { organisation_name: 'Depot', default_site_name: 'West',
    default_location_code: 'W01', asset_prefix: 'DRL', currency: 'AUD', default_unit: 'unit' });
  const { location } = await register('locations', { location_code: 'W01', name: 'West yard', site_name: 'West' });
  const { asset: source } = await register('assets', { asset_code: 'DRL-003', name: 'Drill', category: 'Tools',
    location_id: location.id, serial_number: 'TEST-00123', purchase_price_cents: 333333, notes: 'Restricted notes' });
  await hire('setup', { depot_name: 'West', currency: 'AUD' });
  const { asset: item } = await hire('assets', { sku: 'DRL-003', name: 'Fleet item', category: 'Tools',
    tracking_mode: 'bulk', total_qty: 1, quantity_unit: 'each', daily_rate_cents: 2500 });
  await page.reload();
  await button('Review connections').click();
  const row = page.locator('.su-scope').filter({ hasText: lookup.purpose });
  await row.locator('summary').first().click();
  await row.getByRole('button', { name: 'Review a new mapping' }).click();
  const selects = row.locator('select:not([disabled])');
  await selects.nth(0).selectOption(String(source.id));
  await selects.nth(1).selectOption(String(item.id));
  await row.getByRole('button', { name: 'Select required fields' }).click();
  const site = row.getByRole('checkbox', { name: /I confirm both installations cover/ });
  if (await site.count()) await site.check();
  await row.locator('input[type=datetime-local]').fill(new Date(Date.now()+3600_000*24).toISOString().slice(0,16));
  await row.getByRole('button', { name: 'Preview mapping' }).click();
  const allow = row.getByRole('button', { name: 'Connect read-only' });
  await expect(allow).toBeDisabled();
  await row.getByRole('checkbox', { name: /I confirm both installations belong/ }).check();
  await allow.click();
  await expect(row.locator('summary').first()).toContainText('Active');
  await row.locator('summary').first().click();
  await expect(row.getByText('Partial access')).toBeVisible();
  await row.getByRole('link', { name: 'Open the receiving connection' }).click();
  const result = page.locator('section[aria-label="Connections"]');
  await expect(result.getByText(/Live asset reference/)).toBeVisible();
  await expect(result).not.toContainText(/TEST-00123|Restricted notes|333333|serial_no/);
  await expect(button('Review commands')).toHaveCount(0);
  await screenshot('lookup-reference');
  const state = await (await page.request.get(origin + '/api' + new URL(url).pathname)).json();
  const active = state.connections.filter(row => row.enabled);
  assert.deepEqual(active.map(row => row.id), ['C001']);
  assert(active[0].grantedFields.includes('asset_ref') && !active[0].grantedFields.includes('serial_no'));
  assert.equal(state.fullyConnected, false);
  assert.deepEqual(errors, []);
  const verified = ['C001 site assets created', 'Owner selected exact asset and SKU, expiry and consent',
    'Live reference only, serial number, price and restricted notes absent', 'No commands or automatic approvals'];
  if (screenshots) writeFileSync(join(screenshots, 'lookup-browser.json'), JSON.stringify({ verified, errors }, null, 2));
  console.log('PASS', verified.join(', '));
}

async function approvedScenario(guest) {
  const qa = guest('FL-216');
  const migration = guest('FL-217');
  const day = n => new Date(Date.now()+n*86400000).toISOString().slice(0,10);
  await qa('setup', { workspace_name:'West', release_coordinator_name:'Test', product_name:'Example',
    default_reviewer_roles:['business_tester','qa_lead','product_owner','release_coordinator'],
    default_environment:'uat', currency:'AUD', date_format:'DD/MM/YYYY', effort_unit:'mins', load_demo:false, version:1 });
  const scenario = await qa('scenarios', { scenario_code:'SCN-EMAIL', title:'Check email format',
    module_area:'Imports', priority:'high', reviewer_role:'business_tester', is_mandatory:true,
    expected_result:'Reject malformed email addresses' });
  const build = await qa('builds', { build_code:'RC-01', build_seq:1, release_name:'Candidate', environment:'uat',
    uat_start_date:day(0), target_release_date:day(7), scenario_ids:[scenario.id], internal_notes:'Confidential' });
  const run = (await qa('runs')).items.find(item => item.scenario_id === scenario.id);
  await qa('runs/' + run.id + '/outcomes', { executed_build_id:build.id, result:'passed', actual_outcome:'Confidential', duration_mins:20 });
  await qa('decisions', { build_id:build.id, decision:'approved', summary_notes:'Result accepted' });
  await migration('setup', { practice_name:'West', default_target_profile:'Contacts', default_matching_key:'email',
    default_duplicate_policy:'flag_for_review', max_preview_rows:500, row_unit_label:'rows', currency:'AUD',
    date_format:'DD/MM/YYYY', seed_starter_columns:false, version:1 });
  await migration('columns', { column_code:'COL-EMAIL', column_key:'email', label:'Email', data_type:'email',
    is_required:true, is_matching_key:true, default_transform:'lowercase', validation_rule:'Valid email required', internal_notes:'Confidential' });
  const record = await migration('imports', { import_code:'IMP-01', title:'Contacts', client_name:'Confidential',
    source_file_name:'contacts.csv', matching_key:'email', duplicate_policy:'flag_for_review', csv_text:'email\nConfidential@example.test' });
  await migration('imports/' + record.import.id + '/submit-review', {});
  await migration('imports/' + record.import.id + '/approve', { signoff_ref:'IMPORT-01' });
  return scenario.id;
}

async function spaCancellation(guest) {
  const spa = guest('FL-157');
  const waitlist = guest('FL-245');
  const day = n => new Date(Date.now()+86400000*n).toISOString().slice(0,10);
  await spa('setup', { spa_name:'West', currency:'AUD', load_demo:false, version:1 });
  const pack = (await spa('packages', { package_code:'PKG01', name:'Quiet hour', package_type:'entitlement_bundle',
    sale_price_cents:10000, included_items:[{ service_name:'Massage', total_units:1, duration_minutes:60, unit_value_cents:10000 }] })).package;
  const { voucher } = await spa('vouchers', { package_id:pack.id, purchaser_name:'Confidential', recipient_name:'Confidential',
    issued_date:day(-2), expiry_date:day(365), sale_price_cents:10000 });
  const { booking } = await spa('bookings', { appointment_ref:'APT-01', voucher_id:voucher.id,
    entitlement_id:voucher.entitlements[0].id, service_name:'Massage', client_name:'Confidential',
    booking_date:day(30), start_time:'11:00', duration_minutes:60, units_reserved:1 });
  const cancelled = await spa('bookings/' + booking.id + '/cancel', { version:booking.version });
  assert.equal(cancelled.booking.status,'cancelled');
  await waitlist('setup', { business_name:'West', currency:'AUD', version:1, load_demo:false });
  await waitlist('services', { service_code:'SVC01', name:'Local service', duration_minutes:60 });
  return booking.id;
}

async function checkDecision(page, button, consume, screenshot, errors) {
  const windowCheck = mode === 'window';
  await page.goto(origin + (windowCheck ? '/suites/personal-care?presets=S16-M05' : '/suites/technology?presets=S22-M02'));
  await page.getByLabel('Business name').fill('Example release');
  await page.getByLabel('Site name or code').fill('West');
  const planned = page.waitForResponse(r => r.url().endsWith('/api/suite-plans'));
  await button('Check workspace').click();
  const plan = await (await planned).json();
  assert.equal(plan.canInstallApps, true, JSON.stringify(plan.blockers));
  const lookup = plan.connections.find(row => row.id === (windowCheck ? 'C208' : 'C435'));
  assert.equal(lookup.state, 'draft', lookup.reason);
  assert(!lookup.enabled);
  await button('Install suite').click();
  await consume(windowCheck ? 'Spa' : 'Web release');
  const url = page.url();
  const guest = await guestApps(page, url);
  const subject = windowCheck ? await spaCancellation(guest) : await approvedScenario(guest);
  await page.reload();
  await button('Review connections').click();
  const row = page.locator('.su-scope').filter({ hasText: lookup.purpose });
  await row.locator('summary').first().click();
  await row.getByRole('button', { name: 'Review a new mapping' }).click();
  const selects = row.locator('select:not([disabled])');
  await selects.nth(0).selectOption(String(subject));
  await selects.nth(1).selectOption({ index:1 });
  if (!windowCheck) await expect(selects.nth(1)).toContainText('v1');
  await row.getByRole('checkbox', { name: /I confirm both installations cover/ }).check();
  await row.getByRole('checkbox', { name:windowCheck ? /I matched the cancelled service/ : /I matched this acceptance scenario/ }).check();
  await row.getByRole('button', { name: 'Select required fields' }).click();
  await row.locator('input[type=datetime-local]').fill(new Date(Date.now()+86400000).toISOString().slice(0,16));
  const preview = row.getByRole('button', { name:'Preview mapping' });
  await expect(preview).toBeDisabled();
  await row.getByLabel('Decision reference').fill('VALIDATE-01');
  if (windowCheck) {
    await row.getByLabel('Site time zone').fill('Australia/Sydney');
    await row.getByRole('button', { name:'End within five minutes' }).click();
    await row.getByRole('checkbox',{ name:/I approve this private lookup/ }).check();
    await expect(preview).toBeDisabled();
    await row.getByRole('checkbox',{ name:/window is still free/ }).check();
  } else {
    await row.getByLabel('Schema revision').fill('1');
    await row.getByRole('checkbox', { name:/this version of the validation rule/ }).check();
  }
  await preview.click();
  const allow = row.getByRole('button', { name:'Connect read-only' });
  await expect(allow).toBeDisabled();
  await expect(row.getByRole('button', { name:'Add to reviewed group' })).toHaveCount(0);
  await row.getByRole('checkbox', { name:/I confirm both installations belong/ }).check();
  await screenshot(mode + '-phone');
  await allow.click();
  await expect(row.locator('summary').first()).toContainText('Active');
  await row.locator('summary').first().click();
  await row.getByRole('link', { name:'Open the receiving connection' }).click();
  await page.setViewportSize({ width:1440, height:900 });
  const panel = page.locator('section[aria-label="Connections"]');
  await expect(panel.getByText(/Source revision/)).toBeVisible();
  await expect(panel).not.toContainText(/Confidential|contacts\.csv|VALIDATE-01|Valid email required/);
  await expect(button('Review commands')).toHaveCount(0);
  const state = await (await page.request.get(origin + '/api' + new URL(url).pathname)).json();
  const active = state.connections.filter(row => row.enabled);
  assert.deepEqual(active.map(row => row.id), [lookup.id]);
  assert.deepEqual([...active[0].grantedFields].sort(), windowCheck ? ['duration_min','service_code','start_at'] : ['revision_ref','scenario_ref','schema_ref']);
  if (windowCheck) {
    assert(active[0].expiresAt > Date.now()/1000 && active[0].expiresAt <= Date.now()/1000 + 300);
    await expect(panel.getByText('Start at', { exact:true })).toBeVisible();
    await expect(panel.getByText('Duration min', { exact:true })).toBeVisible();
    await expect(panel).toContainText('SVC01');
    await expect(panel).not.toContainText(/APT-01|Massage|Quiet hour/);
  }
  assert.deepEqual(errors, []);
  const verified = windowCheck ? ['S16-M05 guest APIs created and cancelled a spa appointment',
    'C208 owner confirmed service, private lookup and window for under five minutes',
    'Live receiving view showed start and duration against the local service code. No commands or voucher details'] : ['S22-M02 guest APIs approved one release and import', 'C435 signed-off column and scenario, local decision and explicit expiry',
    'Separate read-only approval and live receiving reference', 'No raw rows, private rule text or command approval'];
  if (process.env.PRIVATE_TEST_ENGINE === '1') verified.push('Private PHP runtime in disposable host only');
  if (screenshots) writeFileSync(join(screenshots, mode + '-browser.json'), JSON.stringify({ verified, errors }, null, 2));
  console.log('PASS', verified.join(', '));
}

async function packedKit(party, day) {
  await party('setup', { business_name: 'West', currency: 'AUD', turnaround_days: 1 });
  const { component } = await party('components', { sku: 'MRQ-01', name: 'Tent', total_qty: 9, daily_rate_cents: 0, quantity_unit: 'each' });
  const { kit } = await party('kits', { code: 'K01', name: 'Example tent', guest_capacity: 50,
    package_price_cents: 123456, items: [{ component_id: component.id, qty_required: 3 }] });
  const { reservation } = await party('reservations', { event_name: 'Example', customer_name: 'Private guest',
    customer_contact: 'Private contact', delivery_date: day, event_date: '2030-10-06', collection_date: '2030-10-07', kits: [{ kit_id: kit.id, qty: 1 }] });
  await party('reservations/' + reservation.id + '/confirm', {});
  const { load } = await party('loads', { van_name: 'Private van', load_date: day, load_type: 'delivery',
    van_capacity_kg: 1500, reservation_ids: [reservation.id] });
  await party('loads/' + load.id + '/pack-order/' + reservation.id, {});
  return { reference: load.id, code: load.load_code, snapshot: () => party('loads') };
}

async function issuedLine(hire, day) {
  await hire('setup', { depot_name: 'West', currency: 'AUD' });
  const { asset } = await hire('assets', { sku: 'DRL-003', name: 'Drill', category: 'Tools', tracking_mode: 'bulk',
    total_qty: 2, quantity_unit: 'each', daily_rate_cents: 2500 });
  const { booking } = await hire('bookings', { customer_name: 'Private client', period_type: 'day',
    start_date: day, end_date: '2030-10-07', lines: [{ asset_id: asset.id, qty: 1, checkout_condition: 'good' }] });
  assert.equal(booking.status, 'active');
  assert.equal(booking.lines[0].status, 'out');
  return { reference: booking.lines[0].id, code: booking.booking_code, snapshot: () => hire('bookings/' + booking.id) };
}

async function damagedPair(guest) {
  const hire = guest('FL-001');
  const plant = guest('FL-097');
  await hire('setup', { depot_name: 'West', currency: 'AUD' });
  const serial = '9007199254749880001';
  const { asset } = await hire('assets', { sku: 'DRL-003', name: 'Drill', category: 'Tools', tracking_mode: 'serialised',
    total_qty: 1, serial_numbers: [serial], quantity_unit: 'each', daily_rate_cents: 2500 });
  const { booking } = await hire('bookings', { customer_name: 'Private client', period_type: 'day',
    start_date: '2030-10-05', end_date: '2030-10-07',
    lines: [{ asset_id: asset.id, qty: 1, asset_unit_id: asset.units[0].id, checkout_condition: 'good' }] });
  await hire('bookings/' + booking.id + '/returns', { lines: [{ booking_line_id: booking.lines[0].id,
    qty_returned: 1, return_condition: 'damaged', placed_in_maintenance: true, inspector_notes: 'Private issue' }] });
  await plant('setup', { plant_name: 'West', version: 1 });
  if (process.env.PRIVATE_TEST_ENGINE === '1') {
    await plant('machines', { asset_code:'CNC-01', name:'Other machine', serial_number:'unrelated', meter_unit:'hrs', initial_meter_value:'0.0' });
    const { machine } = await plant('machines', { asset_code:'CNC-02', name:'Matched unit', serial_number:serial, meter_unit:'hrs', initial_meter_value:'0.0' });
    assert.equal(machine.serial_number, serial);
    return { source: {}, target: machine.id, snapshot: () => Promise.all([hire('bookings/' + booking.id), plant('orders')]) };
  }
  // FL-097 machine creation currently throws in this local guest engine. Seed
  // only the two destination choices in our disposable host. The signed pack,
  // suite policy, inspection and acknowledgement paths stay unchanged.
  const fixture = String.raw`
    if (PHP_SAPI !== 'cli' || !preg_match('/^fl_test_[a-f0-9]{16}$/D', getenv('DB_DATABASE'))
      || getenv('DB_HOST') !== '127.0.0.1' || basename(dirname(getcwd())) !== getenv('DB_DATABASE')) exit(1);
    define('FORMLOGIC_SUITE_WORKER',true);
    $container = require 'public/index.php';
    $container->get(FormLogic\Services\NativeAppService::class)->withDatabase($argv[1], static function(PDO $db) use ($argv) {
      if ($db->query('SELECT plant_name FROM settings')->fetchColumn() !== 'West'
        || $db->query('SELECT COUNT(*) FROM machines')->fetchColumn() != 0) exit(2);
      $insert=$db->prepare("INSERT INTO machines (id,asset_code,name,serial_number,created_at,updated_at)
        VALUES (?,?,?,?,datetime('now'),datetime('now'))");
      $insert->execute(['m1','CNC-01','Other machine','unrelated']);
      $insert->execute(['m2','CNC-02','Matched unit',$argv[2]]);
    },true);
  `;
  execFileSync('php', ['-d', 'memory_limit=512M', '-r', fixture, guest.installedId('FL-097'), serial],
    { cwd: backend, windowsHide: true, timeout: 60000 });
  return { source: {}, target: 'm2', snapshot: () => Promise.all([hire('bookings/' + booking.id), plant('orders')]) };
}

async function courierPair(guest, issued) {
  const party = guest('FL-002');
  const courier = guest('FL-033');
  const day = '2030-10-05';
  await courier('setup', { depot_name: 'West', service_areas: ['West'], delivery_outcomes: ['Delivered','Missing'], currency: 'AUD', version: 1 });
  const source = issued ? await issuedLine(guest('FL-001'), day) : await packedKit(party, day);
  const { run } = await courier('runs', { run_code: 'R01', run_date: day, driver_name: 'Private driver', vehicle_rego: 'QA01', service_area: 'West' });
  let target;
  for (const [index, ref] of ['unrelated', source.code].entries()) {
    const { consignment } = await courier('consignments', { consignment_code: 'C0' + index, sender_name: 'Private sender',
      external_ref_id: ref, recipient_name: 'Private venue', pickup_address: 'Private origin',
      delivery_address: 'Private destination', service_area: 'West', booked_on: day,
      parcels: [{ parcel_barcode: 'LOCAL00' + index, weight_grams: 2000 }] });
    const { stop } = await courier('runs/' + run.id + '/stops', { consignment_id: consignment.id,
      stop_type: 'delivery', eta_window: '2030-10-05T09:30:00+10:00' });
    target = stop.id;
  }
  return { source, target, snapshot: () => Promise.all([source.snapshot(), courier('runs/' + run.id)]) };
}

async function dutyPair(guest) {
  const club = guest('FL-179');
  const volunteer = guest('FL-182');
  await club('setup', { club_name: 'West', seed_demo: false, currency: 'AUD' });
  const { event } = await club('events', { event_code: 'FISH-04', title: 'Private club event', waterway: 'Harbour',
    start_date: '2030-10-05', end_date: '2030-10-06', entry_fee_cents: 0 });
  await volunteer('setup', { org_name: 'Example venue', primary_hub_name: 'West', default_roles: ['Marshal'],
    load_demo: false, version: 1 });
  const { site } = await volunteer('sites', { site_code: 'CLUB', name: 'West', internal_notes: 'Private entry' });
  const { skill } = await volunteer('skills', { skill_code: 'MAR', name: 'Marshal', category: 'role' });
  const duty = { site_id: site.id, title: 'Private club duty', role_required: 'Marshal', required_skill_id: skill.id,
    start_time: '09:00', end_time: '12:00', required_volunteers: 1, max_volunteers: 2 };
  await volunteer('shifts', { ...duty, shift_code: 'OUTSIDE', shift_date: '2030-10-07' });
  const { shift } = await volunteer('shifts', { ...duty, shift_code: 'RIGHT-DAY', shift_date: '2030-10-05' });
  return { source: { reference: event.id }, target: shift.id, snapshot: () => Promise.all([
    club('events'), volunteer('shifts'), volunteer('requests'),
  ]) };
}

async function supplyPair(guest) {
  const tailor = guest('FL-160');
  const reorder = guest('FL-249');
  await tailor('setup', { atelier_name: 'West', currency: 'AUD', load_demo: false, version: 1,
    initial_fabrics:[{ fabric_code:'NAVY', name:'Private Fabric', colour_name:'Navy', metres_in_stock_tenths:10 }],
    initial_templates:[{ template_code:'T01', name:'House template', garment_type:'three_piece', fit_profile:'tailored',
      chest_mm:1020, waist_mm:860, hip_mm:1000, shoulder_mm:465, sleeve_left_mm:645, sleeve_right_mm:645,
      jacket_length_mm:755, trouser_outseam_mm:1050, trouser_inseam_mm:805, neck_mm:400 }] });
  const fabric = (await tailor('fabrics')).items[0];
  const template = (await tailor('templates')).items[0];
  const client = (await tailor('clients', { name:'Private client', party_role:'groom' })).item;
  const day = n => new Date(Date.now()+n*86400000).toISOString().slice(0,10);
  const order = (await tailor('commissions', { client_id:client.id, fabric_id:fabric.id, template_id:template.id,
    garment_type:'three_piece', lapel_style:'peak', vent_style:'double_vent', canvas_type:'full_canvas',
    order_date:day(0), target_collection_date:day(40), price_cents:240000 })).item;
  const frozen = await tailor('commissions/' + order.id + '/freeze-cutting-sheet', { version:order.version });
  assert.equal(frozen.item.status,'cutting_frozen');
  await reorder('setup', { business_name:'West', currency:'AUD', default_unit:'each' });
  if (process.env.PRIVATE_TEST_ENGINE === '1') await reorder('items', { item_code:'F01', name:'Other unit', base_unit:'each', reorder_point_qty:5, default_reorder_qty:4 });
  const { item } = await reorder('items', { item_code:'F02', name:'Fabric', base_unit:'m', reorder_point_qty:5, default_reorder_qty:4 });
  return { source:{ reference:order.id }, target:item.id, snapshot:()=>Promise.all([
    tailor('commissions/' + order.id), tailor('fabrics'), reorder('items'), reorder('baskets'),
  ]) };
}

async function parkingVisit(guest) {
  const parking = guest('FL-059');
  const visitors = guest('FL-237');
  await parking('setup', { building_name:'West', currency:'AUD', version:1 });
  const { household } = await parking('households', { unit_number:'UNIT-01', resident_name:'Private resident' });
  const bay = (await parking('bays')).bays.find(bay => bay.bay_type === 'visitor');
  const { reservation } = await parking('reservations', { bay_id:bay.id, household_id:household.id,
    visitor_name:'Private visitor', visitor_rego:'QA-V01', booking_date:new Date(Date.now()+86400000*7).toISOString().slice(0,10),
    start_time:'09:00', end_time:'10:30' });
  assert.equal(reservation.status,'confirmed');
  await visitors('setup', { site_name:'West', currency:'AUD', version:1 });
  const { host } = await visitors('hosts', { host_code:'HST-01', full_name:'Private host' });
  return { source:{ reference:reservation.id }, target:host.id,
    snapshot:()=>Promise.all([parking('reservations'), visitors('visits')]) };
}

async function memberPair(guest) {
  const club = guest('FL-181');
  const fishing = guest('FL-179');
  const day = n => new Date(Date.now()+n*86400000).toISOString().slice(0,10);
  await club('setup', { club_name:'West', currency:'AUD', version:1, load_demo:false });
  const { item: plan } = await club('plans', { plan_code:'ASSOC', name:'Associate', plan_type:'individual',
    annual_fee_cents:0, max_members:1, max_dependants:0 });
  const { item: season } = await club('seasons', { season_code:'CURRENT', name:'Current season', start_date:day(-10),
    end_date:day(300), renewal_due_date:day(-10), grace_end_date:day(-5) });
  const { item: member } = await club('members', { member_code:'LOCALMEMBER', full_name:'Private member',
    plan_id:plan.id, joined_date:day(-15) });
  const { renewal } = await club('renewals', { season_id:season.id, member_id:member.id });
  assert.equal(renewal.status,'active');
  await fishing('setup', { club_name:'West', seed_demo:false, currency:'AUD' });
  const { event } = await fishing('events', { event_code:'FISH-08', title:'Club day', waterway:'Estuary',
    start_date:day(15), end_date:day(16), entry_fee_cents:0 });
  const { division } = await fishing('divisions', { event_id:event.id, division_code:'OPEN-1', name:'Open',
    age_group:'open', scoring_mode:'points', is_junior:0 });
  const { angler } = await fishing('anglers', { full_name:'Private member', division_id:division.id, is_junior:0 });
  return { source:{}, target:angler.id, snapshot:()=>Promise.all([club('members'), club('renewals'), fishing('anglers')]) };
}

async function assetPair(guest) {
  const register = guest('FL-243');
  const cameras = guest('FL-003');
  await register('setup', { organisation_name:'Depot', default_site_name:'West',
    default_location_code:'W01', asset_prefix:'CAM', currency:'AUD', default_unit:'unit' });
  await register('locations', { location_code:'W01', name:'West yard', site_name:'West' });
  const { settings } = await cameras('bootstrap');
  await cameras('setup', { house_name:'West', version:settings.version, label_prefix:'CAM',
    currency:'AUD', date_format:'DD/MM/YYYY', gst_percent:10, barcode_format:'CODE128' });
  await cameras('gear', { asset_tag:'CAM-01', serial_number:'0000712-A', gear_type:'camera_body', name:'Private gear',
    mount_type:'PL', daily_rate_cents:145000, replacement_value_cents:9800000 });
  return { source:{}, target:null, snapshot:async () => [
    (await cameras('bootstrap')).gear, (await register('assets')).assets,
  ] };
}

async function financePair(guest) {
  const glass = guest('FL-015');
  const packages = guest('FL-242');
  const { settings } = await glass('bootstrap');
  await glass('setup', { version:settings.version, business_name:'West', currency:'AUD', date_format:'DD/MM/YYYY',
    gst_percent:10, min_callout_cents:12000, hourly_labour_cents:8500, ext_standard_pane_cents:550,
    int_standard_pane_cents:450, ext_shopfront_pane_cents:900, int_shopfront_pane_cents:700,
    ext_french_louvre_cents:850, int_french_louvre_cents:750, ext_skylight_balustrade_cents:1100,
    int_skylight_balustrade_cents:850, flyscreen_rate_cents:400, track_sill_rate_cents:350 });
  const { property } = await glass('properties', { property_code:'SHOP-01', property_name:'Shop front', property_type:'storefront',
    client_name:'Private client', contact_name:'Private visitor', address:'Private street', suburb:'West' });
  const { elevation } = await glass('properties/' + property.id + '/elevations', {
    elevation_name:'Glass front', floor_level:0, sort_order:1 });
  await glass('elevations/' + elevation.id + '/panes', { pane_type:'shopfront', pane_count:12,
    unit:'panels', access_method:'ground', include_internal:true, flyscreen_count:0, track_sill_count:4 });
  const { quote } = await glass('properties/' + property.id + '/quotes', {
    quote_date:'2026-10-01', valid_until:'2026-10-31', selected_scope:'both', include_tracks:true });
  await glass('quotes/' + quote.id + '/accept', { round_name:'Shopfront', frequency:'fortnightly',
    start_date:'2026-10-04', generate_visits_count:1, preferred_day:'Tuesday', assigned_cleaner:'Private cleaner' });
  await packages('setup', { business_name:'West', currency:'AUD', date_format:'DD/MM/YYYY', quantity_unit:'each',
    tax_rate_bps:1000, default_validity_days:30, default_deposit_pct:25, quote_prefix:'TEST' });
  return { source:{}, target:null, snapshot:async () => [
    (await glass('bootstrap')).quotes, (await packages('bootstrap')).quotes,
  ] };
}

async function memberForQuote(page, guest) {
  assert(!process.env.SMTP_HOST);
  const other = await page.context().browser().newPage({ viewport:{ width:1440, height:900 }, serviceWorkers:'block' });
  await other.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
  const email = 'review-' + randomUUID() + '@example.test';
  const registered = await other.request.post(origin + '/api/auth/register', {
    data:{ email, password:randomUUID() + 'Az8!', name:'Example reviewer', timezone:'Australia/Sydney' },
    headers:{ Origin:origin }, maxRedirects:0,
  });
  assert(registered.ok(), 'Reviewer registration failed');
  async function post(client, path, data, method = 'POST') {
    const csrf = (await client.context().cookies()).find(cookie => cookie.name.endsWith('_csrf'));
    assert(csrf);
    const response = await client.request.fetch(origin + '/api/apps/' + path, { method,
      data, maxRedirects:0, headers:{ Origin:origin, 'X-CSRF-Token':decodeURIComponent(csrf.value) },
    });
    const body = await response.json();
    assert(response.ok(), 'Local test membership ' + response.status() + ' ' + body.message);
    return body;
  }
  for (const key of ['FL-015','FL-242']) {
    const id = guest.installedId(key);
    const { role: { id:roleId } } = await post(page, id + '/roles', { name:'Review team' });
    await page.goto(origin + '/apps/' + id + '/roles');
    const role = page.locator('#app-role-list button').filter({ hasText:/^Review team$/ });
    await expect(role).toBeAttached();
    if (!await role.isVisible()) await page.locator('[aria-controls=app-role-list]').click();
    await role.click();
    await page.locator('summary').filter({ hasText:'App-wide response access' }).click();
    const view = page.getByLabel('View all responses in this app');
    const update = page.getByLabel('Edit all responses in this app');
    await expect(view).toBeDisabled();
    await expect(update).toBeDisabled();
    await expect(page.getByText(/all current and future members/)).toBeVisible();
    await page.getByRole('button', { name:/I understand the scope/ }).click();
    const save = page.getByRole('button', { name:'Save permissions' });
    await expect(save).toBeDisabled();
    await view.check();
    await expect(update).not.toBeChecked();
    await update.check();
    const path = '/api/apps/' + id + '/roles/' + roleId + '/permissions';
    const saving = page.waitForResponse(r => r.url().endsWith(path) && r.request().method() === 'PUT');
    await save.click();
    assert((await saving).ok(), 'Role update failed');
    const readBack = await page.request.get(origin + path, { maxRedirects:0 });
    assert(readBack.ok(), 'Role permission verification failed');
    const { permissions } = await readBack.json();
    assert.deepEqual(permissions.map(p => p.permission).sort(), ['edit_responses','view_all_responses']);
    assert(permissions.every(p => p.formId == null));
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1), false);
    const { invitation } = await post(page, id + '/invitations', { email, roleId });
    await post(other, 'invitations/accept', { token:invitation.token });
  }
  return other;
}

const inboxCases = {
  asset: { preset:'equipment-hire?presets=S01-M02', suite:'Studio gear', count:3, id:'C306', create:assetPair,
    source:'Available camera equipment', target:'Receiving location', consent:/no inventory or custody changes/,
    setup:'Guest APIs created a camera and a receiving location',
    scope:'Owner confirmed an open period, asset code and private serial release', unchanged:'gear and register assets' },
  finance: { preset:'trades', suite:'Field service', count:5, id:'C029', create:financePair,
    source:'Accepted window cleaning quote', target:'Quote review desk', consent:/independent review only/,
    setup:'Guest APIs accepted an October quote and configured quote review',
    scope:'Owner chose a separate eligible member, period and evidence reference', unchanged:'quote and receiving quotes' },
  member: { preset:'sport?presets=S18-M08', suite:'Fishing', count:3, id:'C410', create:memberPair,
    source:'Member and season codes', target:'Angler', consent:/I matched this member/,
    setup:'Guest APIs renewed one fee-free individual membership and registered an angler',
    scope:'Private review with 24-hour access and local evidence', unchanged:'members, renewals and anglers' },
  visit: { preset:'property?presets=S06-M06', suite:'Parking', count:2, id:'C094', create:parkingVisit,
    source:'Confirmed visitor bay', target:'Active local host', consent:/local contact and active host/,
    setup:'Guest APIs confirmed one visitor bay and created a local host',
    scope:'Separate local decision, privacy and host checks', unchanged:'parking reservations and visitor sign-ins' },
  supply: { preset: 'personal-care?presets=S16-M06', suite: 'Tailoring', count: 3, id: 'C398', create: supplyPair,
    source: 'Frozen cutting sheet and stock', target: 'Matching reorder item', consent: /ruled out pending supply/,
    setup: 'Guest APIs created a frozen cutting sheet, one metre in stock and a matching reorder item',
    scope: 'Explicit four-metre cut, matched metre item and approved shortage review', unchanged: 'cutting sheet, fabric, items and baskets' },
  repair: { preset: 'equipment-hire', suite: 'Hire depot', count: 5, id: 'C002', create: damagedPair,
    source: 'Damaged return', target: 'Matching local machine', consent: /damaged serialised unit/,
    setup: process.env.PRIVATE_TEST_ENGINE === '1'
      ? 'Hire API recorded one damaged unit. Private engine created both machines via guest API'
      : 'Hire API recorded one damaged unit. Two local machines seeded as fixtures',
    scope: 'Confirmed damaged unit, machine and open period', unchanged: 'returned booking and work orders' },
  duty: { preset: 'sport?presets=S18-M08', suite: 'Fishing', count: 3, id: 'C230', create: dutyPair,
    source: 'Club event', target: 'Proposed duty and times', consent: /selected duty and shift times/,
    setup: 'Guest APIs created a club event, site, role and two shifts',
    scope: 'Confirmed a duty and time within the selected event', unchanged: 'events, shifts and requests' },
  inbox: { preset: 'equipment-hire?presets=S01-M01', suite: 'Party packages', count: 4, id: 'C005',
    create: guest => courierPair(guest, false), source: 'Ready delivery load', target: 'Matching courier consignment',
    setup: 'Real guest APIs created one packed load and two consignments', unchanged: 'loads and run' },
  issued: { preset: 'equipment-hire', suite: 'Hire depot', count: 5, id: 'C303',
    create: guest => courierPair(guest, true), source: 'Issued booking line', target: 'Planned delivery stop',
    consent: /courier stop appointment/, scope: 'Separate courier appointment, address and recipient confirmation',
    setup: 'Real guest APIs created one issued hire line and two consignments', unchanged: 'booking and run' },
};

async function checkInbox(page, button, consume, screenshot, errors) {
  const current = inboxCases[mode];
  const desk = mode !== 'inbox';
  const steps = [];
  await page.goto(origin + '/suites/' + current.preset);
  await page.getByLabel('Business name').fill('Example venue');
  await page.getByLabel('Site name or code').fill('West');
  const planned = page.waitForResponse(r => r.url().endsWith('/api/suite-plans'));
  await button('Check workspace').click();
  const plan = await (await planned).json();
  assert.equal(plan.canInstallApps, true, JSON.stringify(plan.blockers));
  assert.equal(plan.apps.length, current.count);
  const delivery = plan.connections.find(row => row.id === current.id);
  assert.equal(delivery.state, 'draft', delivery.reason);
  assert.equal(delivery.reviewOnly, true);
  await expect(page.locator('aside strong').filter({ hasText: /Inbox review only/ })).toBeVisible();
  await button('Install suite').click();
  await consume(current.suite);
  const url = page.url();
  const guest = await guestApps(page, url);
  const { source, target, snapshot } = await current.create(guest);
  const reviewer = mode === 'finance' ? await memberForQuote(page, guest) : null;
  if (reviewer) reviewer.on('pageerror', error => errors.push(error.name));
  const before = await snapshot();
  if (['finance','asset'].includes(mode)) {
    assert.equal(before[0].length, 1);
    assert.equal(before[1].length, 0);
  }
  steps.push(current.setup);
  if (reviewer) {
    steps.push('Owner acknowledged app-wide access in both role editors and saved both grants for a dedicated role. Separate member accepted local invitations');
    await page.goto(url);
  } else await page.reload();
  await button('Review connections').click();
  const row = page.locator('.su-scope').filter({ hasText: delivery.purpose });
  await row.locator('summary').first().click();
  await row.getByRole('button', { name: 'Review a new mapping' }).click();
  const inspection = row.getByRole('combobox', { name: current.source });
  await expect(inspection.locator('option')).toHaveCount(2);
  await inspection.selectOption(source.reference == null ? { index: 1 } : String(source.reference));
  const stop = row.getByRole('combobox', { name: current.target });
  await stop.selectOption(target === null ? {index:1} : String(target));
  await expect(stop.locator('option')).toHaveCount(2);
  await row.getByRole('checkbox', { name: /I confirm both installations cover/ }).check();
  await row.getByRole('button', { name: 'Select required fields' }).click();
  await row.getByLabel('Site time zone').fill('Australia/Sydney');
  await row.locator('input[type=datetime-local]').fill(new Date(Date.now()+3600_000*24).toISOString().slice(0,16));
  const preview = row.getByRole('button', { name: 'Preview mapping' });
  await expect(preview).toBeDisabled();
  if (mode === 'asset') {
    await row.getByLabel('Decision reference').fill('CHECK-306');
    await row.getByLabel('Receiving asset code').fill('CAM-501');
    await row.getByLabel(/period is open, quantities/).check();
    await row.getByLabel(/selected private references/).check();
  }
  if (reviewer) {
    const chooser = row.getByLabel('Independent reviewer');
    await expect(chooser).toHaveValue('');
    await expect(chooser.locator('option')).toHaveCount(2);
    await chooser.selectOption({ index:1 });
    await row.getByLabel('Decision reference').fill('QUOTE-029');
    await row.getByLabel('Accounting period end').fill('2026-10-31');
  }
  if (mode === 'member') {
    await row.getByLabel('Decision reference').fill('CHECK-410');
    await row.getByRole('button',{ name:'End within 24 hours' }).click();
  }
  if (mode === 'visit') {
    await row.getByLabel('Decision reference').fill('CHECK-094');
    await row.getByRole('checkbox',{ name:/this private handoff/ }).check();
  }
  if (mode === 'supply') await row.getByLabel('Approved cut length in tenths of a metre').fill('40');
  await row.getByRole('checkbox', { name: /I agree to an inbox review/ }).check();
  if (current.consent) {
    await expect(preview).toBeDisabled();
    await row.getByRole('checkbox', { name: current.consent }).check();
    steps.push(current.scope);
  }
  await preview.click();
  await expect(row.getByRole('button', { name: 'Add to reviewed group' })).toHaveCount(0);
  if (mode === 'asset') {
    await expect(row).toContainText('0000712-A');
    await expect(row).not.toContainText(/Private gear|9800000/);
  }
  if (mode === 'member') {
    await expect(row.getByText('Active flag', {exact:true})).toBeVisible();
    await expect(row).not.toContainText(/Private member/);
  }
  if (mode === 'visit') await expect(row).not.toContainText(/Private resident|Private visitor|Private host|QA-V01/);
  if (mode === 'supply') {
    await expect(row.getByText('3', {exact:true})).toBeVisible();
    await expect(row).not.toContainText(/Private client|Private Fabric|240000/);
  }
  const digest = reviewer ? await row.getByText('Digest',{exact:true}).locator('..').locator('dd').innerText() : null;
  if (reviewer) assert.match(digest,/^[a-f0-9]{64}$/);
  const connect = row.getByRole('button', { name: 'Connect for inbox review' });
  await expect(connect).toBeDisabled();
  await row.getByRole('checkbox', { name: /I confirm both installations belong/ }).check();
  await screenshot('inbox-phone');
  await connect.click();
  await expect(row.locator('summary').first()).toContainText('Read only');
  await row.locator('summary').first().click();
  const destination = reviewer ? await row.getByLabel('Reviewer link').inputValue()
    : origin + await row.getByRole('link', { name: 'Open the receiving inbox' }).getAttribute('href');
  steps.push('Only matching target offered. Separate consent, expiry and read-only grant. No batch');
  if (reviewer) {
    assert.equal(new URL(destination).origin, origin);
    const waiting = reviewer.waitForResponse(response => response.url().endsWith('/workspace') &&
      response.request().method() === 'POST' && response.request().postDataJSON().operation === 'inspect');
    await reviewer.goto(destination);
    const pending = await (await waiting).json();
    assert.equal(pending.state.requestStatus, 'unsent');
    assert.equal(pending.state.canRespond, false);
    assert.equal(pending.state.decisionToken, null);
    assert.deepEqual(pending.state.references, []);
    assert(!('evidenceRef' in pending.state) && !('financePeriod' in pending.state));
    assert(!JSON.stringify(pending).includes('QUOTE-029'));
    await expect(reviewer.getByText('Waiting for the source app to send a request')).toBeVisible();
    await expect(reviewer.getByRole('button', { name:'Approve evidence' })).toHaveCount(0);
    await expect(reviewer.locator('.su')).not.toContainText(/Price minor|Private client|Private street|QUOTE-029|Period ending/);
    steps.push('Before proposal, the receiving account had no evidence reference, finance period, approval token or price');
  }
  await row.getByRole('link', { name: 'Manage review requests in the source app' }).click();
  await button('Review commands').click();
  await button('Enable commands').click();
  await button(desk ? 'Send for review' : 'Send handoff for review').click();
  if (reviewer) {
    await expect(page.getByText('Waiting for independent review')).toBeVisible();
    await expect(page.getByLabel('Reviewer link')).toHaveValue(destination);
    await expect(button('Approve evidence')).toHaveCount(0);
    await page.goto(destination);
    await expect(page.getByText(/review is unavailable|Access required/)).toBeVisible();
    await expect(button('Approve evidence')).toHaveCount(0);
    await reviewer.reload();
    await expect(reviewer.getByText(digest,{exact:true})).toBeVisible();
    const approve = reviewer.getByRole('button', {name:'Approve evidence'});
    await expect(approve).toBeDisabled();
    await expect(reviewer.getByText(/Evidence reference · QUOTE-029/)).toBeVisible();
    await expect(reviewer.locator('.su')).not.toContainText(/Price minor|Private client|Private street/);
    await reviewer.getByLabel(/I independently verified the evidence/).check();
    await approve.click();
    await expect(reviewer.getByText('Accepted for follow-up')).toBeVisible();
    const amount = reviewer.getByText('Price minor', {exact:true}).locator('..').locator('dd');
    await expect(amount).toHaveText(String(before[0][0].total_inc_gst_cents));
    await expect(reviewer.locator('.su')).not.toContainText(/Private client|Private street/);
    await reviewer.close();
    steps.push('Sender could not approve even through the receiver address. Reviewer verified the matching digest, then saw the exact quote price after attestation');
  } else {
    await expect(page.getByText(desk ? 'Sent · awaiting review' : 'Waiting for owner review')).toBeVisible();
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto(destination);
    const acknowledge = button(desk ? 'Accept for follow-up' : 'Acknowledge handoff');
    await expect(acknowledge).toBeVisible();
    await expect(page.locator('section[aria-label="Connections"]')).not.toContainText(/Private|123456|QA-V01|LOCALMEMBER/);
    if (desk) {
      await expect(acknowledge).toBeDisabled();
      await page.getByRole('checkbox', { name: /I checked the mapping/ }).check();
    }
    await acknowledge.click();
    await expect(page.getByText(desk ? 'Accepted for follow-up' : 'Handoff acknowledged')).toBeVisible();
    await screenshot('inbox-acknowledged');
  }
  const after = await snapshot();
  assert.deepEqual(after, before);
  await page.goto(url);
  await expect(page.locator('.su-title')).toContainText('Apps installed');
  assert.deepEqual(errors, []);
  steps.push('Explicit enable, sender proposal, receiver acknowledgement, unchanged ' + current.unchanged);
  if (process.env.PRIVATE_TEST_ENGINE === '1') steps.push('Private PHP runtime in disposable host only');
  if (screenshots) writeFileSync(join(screenshots, mode + '-browser.json'), JSON.stringify({ steps, errors }, null, 2));
  console.log('PASS', steps.join(', '));
}

async function run() {
  const browser = await chromium.launch();
  const errors = [];
  const page = await browser.newPage({ viewport: { width: 360, height: 844 }, serviceWorkers: 'block', reducedMotion: 'reduce' });
  page.setDefaultTimeout(18000);
  await page.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
  page.on('pageerror', e => errors.push(e.name));
  page.on('response', r => {
    const path = new URL(r.url()).pathname;
    if (path.startsWith('/api/suite') && r.status() >= 400) console.log('Suite HTTP error', r.status());
  });
  const screenshot = async name => {
    if (!screenshots) return;
    mkdirSync(screenshots, { recursive: true });
    await page.screenshot({ path: join(screenshots, name + '.png') });
  };
  const button = name => page.getByRole('button', { name, exact: true });
  const verified = [];
  const consume = async (name = 'Mine operations') => {
    await page.waitForURL('**/suite-jobs/*');
    await expect(page.locator('.su progress')).toBeVisible();
    await page.reload();
    await expect(page.locator('.su progress')).toBeVisible();
    const result = execFileSync('php', ['-d', 'memory_limit=512M', 'bin/suite-worker.php', '--once'],
      { cwd: backend, windowsHide: true, timeout: mode === 'homes' ? 240000 : 60000, encoding: 'utf8' });
    assert(JSON.parse(result).steps > 0);
    await page.waitForURL(/\/suite-installations\/[a-f0-9]+$/);
    await expect(page.locator('.su-title')).toContainText(name);
  };
  try {
    if (mode === 'public') return await checkPublic(page, errors, screenshot);
    assert(['owner', 'homes', 'lookup', 'schema', 'window', ...Object.keys(inboxCases)].includes(mode));
    const email = 'suite-' + randomUUID() + '@example.test';
    const password = randomUUID() + 'Az8!';
    const signup = await page.request.post(origin + '/api/auth/register', {
      data: { email, password, name: 'Example owner', timezone: 'Australia/Sydney' },
      headers: { Origin: origin }, maxRedirects: 0,
    });
    assert(signup.ok(), 'Disposable account registration failed ' + signup.status());
    if (mode === 'homes') return await require('./suite-homes.cjs')({
      page, origin, backend, errors, screenshot, screenshots, consume, button,
    });
    if (mode === 'schema' || mode === 'window') {
      await checkDecision(page, button, consume, screenshot, errors);
      return;
    }
    if (mode === 'lookup') {
      await checkLookup(page, button, consume, screenshot, errors);
      return;
    }
    if (Object.hasOwn(inboxCases, mode)) {
      await checkInbox(page, button, consume, screenshot, errors);
      return;
    }
    await page.context().clearCookies();
    await page.goto(origin + '/suites/mining?presets=S12-M01&siteId=ignored');
    await expect(page.locator('.su-title h1')).toHaveText('Quarry and claims');
    await page.getByRole('link', { name: 'Sign in to review installation' }).click();
    await page.locator('input[type=email]').fill(email);
    await page.locator('input[type=password]').fill(password);
    await page.locator('form button[type=submit]').click();
    await page.waitForURL(origin + '/suites/mining?presets=S12-M01');
    await expect(page.locator('.su-title h1')).toHaveText('Quarry and claims');
    await expect(page.getByLabel('Business name')).toHaveValue('');
    await button('Reset to Mine operations').click();
    verified.push('Sign-in return retained only the validated S12-M01 preset');
    await page.getByLabel('Business name').fill('Example Mining');
    await page.getByLabel('Site name or code').fill('North');
    const planned = page.waitForResponse(r => r.url().endsWith('/api/suite-plans'));
    await button('Check workspace').click();
    const plan = await (await planned).json();
    assert(plan.canInstallApps, 'Plan unavailable ' + JSON.stringify(plan.blockers ?? plan.code));
    assert.equal(plan.apps.length, 5);
    assert.equal(plan.connections.length, 9);
    assert.equal(plan.connections.find(r => r.id === 'C156').state, 'blocked');
    assert.equal(plan.charges, 0);
    await button('Install suite').click();
    await consume();
    await expect(page.locator('.su').getByRole('link', { name: /Mine Shift Handover/ })).toBeVisible();
    await expect(page.locator('.su-title')).toContainText('Apps installed');
    await screenshot('mine-phone');
    const url = page.url();
    await page.setViewportSize({ width: 1440, height: 960 });
    await page.reload();
    await expect(page.locator('.su-tiles h2')).toHaveCount(3);
    await screenshot('mine-desktop');
    await button('Review connections').click();
    await page.locator('summary').filter({ hasText: 'Identify shift plant' }).click();
    await screenshot('mine-review');
    await page.goto(url);
    await page.getByRole('link', { name: 'Repair suite' }).click();
    await expect(page.getByText(/0 new · 5 reused/)).toBeVisible();
    await button('Repair suite').click();
    await consume();
    assert.equal(page.url(), url);
    verified.push('S12 install, refresh during job, 5 apps, 9 routes, phone + desktop, repair reused all 5');
    const apply = async (action, label, status, choices) => {
      await page.getByRole('link', { name: action, exact: true }).click();
      if (choices) await choices();
      const applyButton = button(label);
      await expect(applyButton).toBeEnabled();
      await applyButton.click();
      await consume();
      assert.equal(page.url(), url);
      await expect(page.locator('.su-title')).toContainText(status);
      verified.push(action);
    };
    await apply('Change workflows', 'Apply changes', 'Apps installed', async () => {
      await page.getByText(/Start a different workflow/).click();
      await button('Include Quarry and claims').click();
      await expect(page.getByText(/4 new · 5 reused/)).toBeVisible();
      await expect(page.getByText(/14 connections · .*blocked/)).toBeVisible();
    });
    await expect(page.locator('.su a[href^="/apps/"]')).toHaveCount(9);
    await apply('Change workflows', 'Apply changes', 'Apps installed', async () => {
      await page.getByText(/Start a different workflow/).click();
      await button('Remove Quarry and claims').click();
      await expect(page.getByText(/0 new · 5 reused/)).toBeVisible();
    });
    await expect(page.locator('.su a[href^="/apps/"]')).toHaveCount(5);
    for (const [label, status] of [['Pause suite', 'Suite paused'], ['Resume suite', 'Apps installed'],
      ['Detach suite', 'Suite detached'], ['Resume suite', 'Apps installed']]) {
      await apply(label, label, status, async () => {
        await page.locator('[aria-label="Installation details"] input[type=checkbox]').check();
      });
    }
    const records = await (await page.request.get(origin + '/api/apps')).json();
    assert.equal(records.apps.length, 9);
    assert.deepEqual(errors, []);
    const report = { verified, retainedApps: records.apps.length,
      initialRoutes: plan.connections.map(row => ({ id: row.id, state: row.state, reason: row.reason })) };
    if (screenshots) writeFileSync(join(screenshots, 'suite-browser.json'), JSON.stringify(report, null, 2));
    console.log('PASS', verified.join(', '));
  } catch (error) {
    await screenshot('failure');
    const active = await page.locator('.su-scope[open] form').first().innerText({ timeout: 200 }).catch(() => '');
    if (active) console.error('Mapping', active.slice(-450));
    console.error('Screen', new URL(page.url()).pathname.split('/')[1], (await page.locator('.su').textContent({ timeout: 1200 }).catch(() => '')).slice(-500));
    throw error;
  } finally {
    await browser.close();
  }
}
run().catch(error => { console.error(error.message.slice(0, 480)); process.exitCode = 1; });
