// Synthetic accounts and disposable app installations only. All traffic stays on loopback.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { createRequire } = require('node:module');
const { authorityJourney } = require('./mapping-browser.cjs');
const { chromium, expect: baseExpect } = createRequire(path.resolve(__dirname, '../../../formlogic/ui/package.json'))('@playwright/test');
const expect = baseExpect.configure({ timeout: 30000 });
const [base, file, out, action = 'send'] = process.argv.slice(2);
const mobile = { width: 390, height: 844 };
const desktop = { width: 1440, height: 960 };
const ids = {};
const results = [];
let route = 'initialisation';
let stage = 'validating synthetic fixtures';

async function session(browser) {
  const context = await browser.newContext({ viewport: mobile, reducedMotion: 'reduce', serviceWorkers: 'block' });
  await context.route('**/*', request => new URL(request.request().url()).origin === base ? request.continue() : request.abort());
  const page = await context.newPage();
  page.setDefaultTimeout(30000);
  const errors = [];
  page.on('pageerror', err => errors.push(err.name));
  const seen = [];
  page.on('request', req => {
    if (req.method() === 'POST' &&
        /^\/api\/(?:apps\/[^/]+\/workspace|suite-installations\/[^/]+\/(?:review|setup)|suite-handoffs)$/.test(new URL(req.url()).pathname)) {
      seen.push(Date.now());
    }
  });
  page.on('response', res => {
    if (res.status() === 429) errors.push('rate-limited');
  });
  return { page, errors, authenticated: false, seen };
}

async function enter(actor, address, email, password) {
  const page = actor.page;
  await page.goto(base + address);
  if (actor.authenticated) return;
  await page.waitForURL(url => url.pathname === '/login');
  assert(email && password);
  await page.locator('input[type=email]').fill(email);
  await page.locator('input[type=password]').fill(password);
  await page.locator('input[type=password]').press('Enter');
  await page.waitForURL(url => url.pathname === address.split('?')[0]);
  actor.authenticated = true;
}

async function exchange(page, endpoint, operation, trigger) {
  stage = operation;
  const [response] = await Promise.all([
    page.waitForResponse(res => res.url() === base + endpoint && res.request().method() === 'POST' &&
      res.request().postDataJSON()?.operation === operation),
    trigger(),
  ]);
  const data = await response.json();
  const status = response.status();
  if (status !== 200) {
    console.error(route, operation, status, /^[a-z_0-9]+$/.test(data?.code) ? data.code : 'unavailable');
  }
  assert.equal(status, 200);
  const body = response.request().postDataJSON();
  return { data, body };
}

async function layout(page, viewport, name) {
  stage = 'layout ' + name;
  await page.setViewportSize(viewport);
  await page.evaluate(() => document.fonts.ready);
  await expect.poll(() => page.evaluate(() =>
    document.documentElement.scrollWidth <= innerWidth + 1 &&
    [...document.querySelectorAll('.su-panel,.su-setup,.su-facts')].every(el => !el.clientWidth || el.scrollWidth <= el.clientWidth + 2)
  )).toBe(true);
  await page.screenshot({ path: path.join(out, route + '-' + name + '.png'), fullPage: true });
}

async function answer(page, field, value) {
  stage = 'evidence ' + field.key;
  const id = 'setup-answer-' + field.key;
  const input = page.getByTestId(id);
  assert.notEqual(value, undefined, 'Missing typed answer');
  switch (field.type) {
    case 'check':
      assert.equal(value, true);
      await expect(input).not.toBeChecked();
      return input.check();
    case 'select':
      return input.selectOption(String(value));
    case 'list':
      assert(Array.isArray(value) && field.options, 'Expected published roster member choices');
      if (!value.length) return page.getByTestId(id + '-none').check();
      for (const selected of value) {
        const option = field.options.find(c => c.id === selected);
        assert(option);
        await input.getByRole('checkbox', { name: option.label, exact: true }).check();
      }
      return;
    case 'instant':
      assert.match(value, /^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/);
      return input.fill(value.slice(0, -1));
    case 'integer':
    case 'date':
    case 'text':
      return input.fill(String(value));
    default: throw new Error('Unknown field type');
  }
}

async function prepare(owner, fixture, data) {
  stage = 'owner login';
  const { suite, source, target, reviewer, answers, evidence, period } = data;
  assert.match(suite, /^[a-zA-Z0-9_-]{1,36}$/);
  const { page } = owner;
  const home = '/suite-installations/' + suite;
  const endpoint = '/api' + home + '/setup';
  const input = id => page.getByTestId('setup-' + id);
  const step = (op, control = op) => exchange(page, endpoint, op, () => input(control).click());
  await page.setViewportSize(mobile);
  await enter(owner, home + '?view=review&focus=' + route, fixture.ownerEmail, fixture.ownerPassword);
  stage = 'open owner setup';
  const entry = page.getByTestId('suite-setup-' + route);
  await expect(entry).toBeVisible();
  const { data: info } = await exchange(page, endpoint, 'describe', () => entry.click());
  assert.equal(info.route, route);
  assert.equal(info.kind, ['C075','C176','C253','C260','C281'].includes(route) ? 'authority' : route === 'C442' ? 'lookup' : 'review');
  stage = 'select records';
  await expect(input('form')).toBeDisabled();
  await input('source').selectOption(String(source));
  if (info.kind === 'authority') {
    await expect(input('target')).toHaveCount(0);
    await expect(input('reviewer')).toHaveCount(0);
  } else {
    await input('target').selectOption(String(target));
    await input('reviewer').selectOption(String(reviewer));
  }
  const { data: form } = await step('form');
  await expect(input('preview')).toBeDisabled();
  for (const field of form.fields) await answer(page, field, answers[field.key]);
  stage = 'certification';
  await input('evidence').fill(evidence);
  if (data.expires) {
    const minutes = Math.ceil((data.expires - Date.now() / 1000) / 60);
    const choices = await input('expiry').locator('option').evaluateAll(options => options.map(option => Number(option.value)));
    const minimum = ['C253', 'C260'].includes(route) ? 2880 : 15;
    const duration = choices.find(n => n >= Math.max(minutes, minimum));
    assert(duration);
    await input('expiry').selectOption(String(duration));
  }
  if (info.finance) {
    await input('period').fill(period);
    await input('open-period').check();
    await input('no-duplicate').check();
  }
  await input('site').check();
  await input('confirm-evidence').check();
  const preview = await step('preview');
  assert.equal(preview.body.revision, form.revision);
  assert.equal(preview.body.source, String(source));
  if (info.kind !== 'authority') {
    assert.equal(preview.body.target, String(target));
    assert.equal(preview.body.reviewer, String(reviewer));
  }
  for (const field of form.fields) assert.deepEqual(preview.body.answers[field.key], answers[field.key]);
  await expect(input('grant')).toBeDisabled();
  await layout(page, mobile, 'owner-mobile');
  await layout(page, desktop, 'owner-desktop');
  await input('approve').check();
  const grant = await step('grant');
  assert.deepEqual(grant.body, { ...preview.body, operation: 'grant', confirm: preview.data.confirm, manual: true });
  const receipt = grant.data;
  assert(receipt.id);
  ids[route] = receipt.id;
  if (info.kind === 'review') {
    await expect(input('link')).toHaveCount(0);
    const send = await step('send');
    assert.equal(send.body.id, receipt.id);
    assert.equal(send.body.manual, true);
    assert.equal(send.data.id, receipt.id);
  } else await expect(input('send')).toHaveCount(0);
  // An owner who returns later must be able to identify and manage this exact approval.
  const { data: fresh } = await exchange(page, endpoint, 'describe', () => page.reload());
  stage = 'verify owner history';
  const history = fresh.history.find(item => item.id === receipt.id);
  assert(history && history.label.includes(evidence));
  assert.equal(history.canSend, false);
  assert.equal(history.canRevoke, true);
  if (info.kind !== 'authority') assert(history.label.includes(String(reviewer).slice(-6)));
  const saved = page.locator('details.su-setup-history');
  await expect(saved).toBeVisible();
  if (!await saved.evaluate(el => el.open)) await saved.locator('summary').click();
  await expect(saved.getByText(history.label, { exact: true })).toBeVisible();
  if (info.kind === 'authority') {
    await expect(input('link')).toBeVisible();
    const href = await input('link').getAttribute('href');
    assert(href.startsWith(home + '?view=review'));
  } else {
    await expect(input('link')).toHaveValue(base + '/suite-handoffs/' + receipt.id);
  }
  return { info, receipt, input, step };
}

async function receive(reviewer, fixture, setup, seed) {
  const { page } = reviewer;
  const url = '/suite-handoffs/' + setup.receipt.id;
  const endpoint = '/api/suite-handoffs';
  const inspect = () => exchange(page, endpoint, 'inspect', () =>
    enter(reviewer, url, fixture.reviewerEmail, fixture.reviewerPassword));
  await page.setViewportSize(mobile);
  const { data } = await inspect();
  const lookup = setup.info.kind === 'lookup';
  assert.equal(data.status, lookup ? 'lookup' : 'pending');
  assert.equal(data.route, route);
  await expect(page.getByRole('heading', { name: setup.info.purpose, exact: true })).toBeVisible();
  await layout(page, mobile, 'recipient-mobile');
  const button = name => page.getByRole('button', { name, exact: true });
  const status = lookup ? 'lookup' : action === 'decline' ? 'rejected' : 'reviewed';
  if (lookup) {
    await expect(button('Record review')).toHaveCount(0);
    await expect(page.getByText('Read only', { exact: true })).toBeVisible();
  } else {
    if (setup.info.finance) {
      assert.equal(Object.keys(data.fields).length, 0);
      assert.equal(data.evidence, seed.evidence);
      assert.equal(data.period, seed.period);
    }
    await expect(button('Record review')).toBeDisabled();
    if (action === 'decline') await button('Decline').click();
    else await page.getByRole('checkbox', { name: /independently/ }).check();
    const outcome = await exchange(page, endpoint, status, () =>
      button(action === 'decline' ? 'Confirm decline' : 'Record review').click());
    assert.equal(outcome.body.manual, true);
    assert.equal(outcome.body.confirm, data.confirm);
    assert.equal(outcome.data.status, status);
  }
  await page.setViewportSize(desktop);
  const observed = await inspect();
  assert.equal(observed.data.status, status);
  await expect(page.getByText(lookup ? 'Read only' : action === 'decline' ? 'Declined' : 'Review recorded',
    { exact: true })).toBeVisible();
  await layout(page, desktop, 'recipient-desktop');
  return status;
}

// Both HTTP routes use the host's 30-per-minute, per-authenticated-user limiter.
async function reserve(actor, calls) {
  while (actor.seen.length && actor.seen[0] <= Date.now() - 61000) actor.seen.shift();
  // An idle workspace periodically refreshes its grants. Leave it while the
  // test is waiting to avoid consuming another user's turn at the limiter.
  if (actor.seen.length + calls > 29) await actor.page.goto('about:blank');
  while (actor.seen.length + calls > 29) {
    const delay = actor.seen[0] + 61000 - Date.now();
    if (delay > 0) await actor.page.waitForTimeout(delay);
    while (actor.seen.length && actor.seen[0] <= Date.now() - 61000) actor.seen.shift();
  }
}

async function run() {
  assert.match(base, /^http:\/\/127\.0\.0\.1:\d+$/);
  assert.equal(path.basename(file), 'browser.json');
  assert(path.basename(path.dirname(fs.realpathSync(file))).startsWith('fl-workspace-'));
  assert(['send','revoke','decline'].includes(action));
  const fixture = JSON.parse(fs.readFileSync(file, 'utf8'));
  assert(fixture.cases?.length);
  assert(fixture.ownerEmail !== fixture.reviewerEmail);
  fs.mkdirSync(out, { recursive: true });
  const browser = await chromium.launch();
  try {
    if (fixture.legacy) {
      assert.equal(action, 'send');
      const owner = await session(browser);
      const { legacyJourney } = require('./legacy-browser.cjs');
      const receipts = {};
      const outsider = fixture.reviewerEmail ? await session(browser) : null;
      for (const row of fixture.cases) {
        route = row.route;
        console.log('Checking installed wizard', route);
        await reserve(owner, ['C153', 'C154', 'C155', 'C158', 'C160', 'C371'].includes(route) ? 6 : 18);
        const result = await legacyJourney({ owner, outsider, fixture, row, route, base, receipts, enter, layout,
          mobile, desktop, expect, step: value => { stage = value; } });
        assert.deepEqual(owner.errors, []);
        results.push({ route, ...result, viewports: [390, 1440] });
        fs.writeFileSync(path.join(out, 'owner-results.json'), JSON.stringify(results, null, 2) + '\n');
        console.log('Verified', route, result.operation);
      }
      return;
    }
    let owner, ownerEmail;
    const reviewer = await session(browser);
    const account = row => row.ownerEmail || fixture.ownerEmail;
    const cases = [...fixture.cases].sort((a, b) => account(a).localeCompare(account(b)));
    for (const row of cases) {
      if (ownerEmail !== account(row)) {
        if (owner) await owner.page.context().close();
        ownerEmail = account(row);
        assert(ownerEmail && ownerEmail !== fixture.reviewerEmail);
        owner = await session(browser);
      }
      const data = row.setup;
      route = data.route;
      assert.match(route, /^C\d{3}$/);
      assert(!Object.hasOwn(ids, route));
      const mappingJourney = ['C075','C176','C253','C260','C281'].includes(route) && action !== 'revoke';
      const ownerCalls = mappingJourney ? 20 : action === 'revoke' ? 7 : 6;
      const reviewerCalls = mappingJourney ? 7 : action === 'revoke' ? 4 : 3;
      await reserve(owner, ownerCalls);
      await reserve(reviewer, reviewerCalls);
      console.log('Checking owner and assigned member', route);
      const setup = await prepare(owner, { ...fixture, ownerEmail }, data);
      const authority = setup.info.kind === 'authority';
      const recipient = authority ? 'standard-wizard' : await receive(reviewer, fixture, setup, data);
      if (action === 'revoke') {
        await setup.input('revoke').click();
        const revoked = await setup.step('revoke', 'confirm-revoke');
        assert.equal(revoked.body.manual, true);
        assert.equal(revoked.data.canRevoke, false);
        await expect(setup.input('link')).toHaveCount(0);
        if (!authority) {
          await reviewer.page.reload();
          await expect(reviewer.page.getByRole('alert').filter({ hasText: 'unavailable' })).toBeVisible();
        }
      }
      let mapping;
      if (authority && action !== 'revoke') {
        await setup.input('link').click();
        await expect(owner.page.getByTestId('suite-setup-' + route)).toBeVisible();
        await expect(owner.page.getByRole('button', { name: 'Review a new mapping', exact: true }).first()).toBeVisible();
        mapping = await authorityJourney({ owner, reviewer, fixture, row, action, route, base,
          enter, layout, mobile, desktop, expect, step: value => { stage = value; } });
      }
      assert.deepEqual(owner.errors, []);
      assert.deepEqual(reviewer.errors, []);
      const result = { route, owner: setup.info.kind === 'review' ? 'sent' : 'granted', recipient,
        history: 'reopened', revoked: action === 'revoke', viewports: [390, 1440], ...(mapping && { mapping }) };
      results.push(result);
      fs.writeFileSync(path.join(out, 'owner-receipts.json'), JSON.stringify(ids));
      fs.writeFileSync(path.join(out, 'owner-results.json'), JSON.stringify(results, null, 2) + '\n');
      console.log('Verified', route, result.owner, result.recipient, '390 and 1440 px');
    }
  } finally {
    await browser.close();
  }
}
run().catch(error => {
  // Avoid printing login parameters, DOM fragments, grant tokens or authorised record data.
  console.error('Owner browser failure', route, stage, error.name, error.stack?.match(/(?:owner|mapping|legacy)-browser\.cjs:\d+/)?.[0] || '');
  process.exitCode = 1;
});
