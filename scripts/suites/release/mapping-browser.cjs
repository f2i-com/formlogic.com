// Local-only helpers called from the guarded owner and suite browser runners.
// Inspect actual FormLogic HTTP replies while interacting through the product.
const assert = require('node:assert/strict');

const button = (page, name) => page.getByRole('button', { name, exact: true });
const consent = (row, name) => row.getByRole('checkbox', { name }).check();

async function observe(page, suffix, operation, trigger) {
  const response = page.waitForResponse(r => {
    const req = r.request();
    if (req.method() !== 'POST' || !r.url().endsWith(suffix)) return false;
    const body = req.postDataJSON();
    return (body.decisions?.[0] ?? body).operation === operation;
  });
  const [r] = await Promise.all([response, trigger()]);
  const body = r.request().postDataJSON();
  const data = await r.json();
  const result = data.results?.[0] ?? data;
  if (!r.ok() || result.success === false) {
    console.error(operation, r.status(), /^[a-z_]+$/.test(result.code) ? result.code : 'unavailable');
  }
  assert.equal(r.status(), 200);
  assert.notEqual(result.success, false);
  return { body: body.decisions?.[0] ?? body, data: result };
}

async function approveMapping(ctx, row, inbox) {
  const { owner: { page }, route, step, layout, mobile, desktop, expect } = ctx;
  const decision = (op, name) => observe(page, '/review', op, () => button(row, name).click());
  step('preview mapping');
  await expect(button(row, 'Preview mapping')).toBeEnabled();
  const { data, body } = await decision('preview', 'Preview mapping');
  assert.equal(body.routeId, route);
  assert.equal(data.success, true);
  const digest = data.preview.digest;
  assert.match(digest, /^[a-f0-9]{64}$/);
  const name = inbox ? 'Connect for inbox review' : 'Connect read-only';
  await expect(button(row, name)).toBeDisabled();
  await expect(row.getByText('3. Check permissions and confirm')).toBeVisible();
  if (inbox) await expect(row.getByText('Evidence for independent review')).toBeVisible();
  await layout(page, mobile, 'mapping-mobile');
  await layout(page, desktop, 'mapping-desktop');
  step('owner activation');
  await consent(row, /I confirm both installations belong/);
  const link = await decision('activate', name);
  assert.deepEqual(link.body, { ...body, operation: 'activate', enrol: true, confirm: digest });
  assert(link.data.linkId);
  await expect(row.locator('summary').first()).toContainText(/Read only|Active/);
  if (!await row.evaluate(r => r.open)) await row.locator('summary').first().click();
  return { digest, body, preview: data.preview, link: link.data };
}

async function enable(ctx, row, inbox) {
  const { owner: { page }, step, expect } = ctx;
  step('enable commands');
  const name = inbox ? 'Manage review requests in the source app' : 'Manage permissions and delivery in the source app';
  await row.getByRole('link', { name }).click();
  await button(page, 'Review commands').click();
  const { data } = await observe(page, '/workspace', 'enable', () => button(page, 'Enable commands').click());
  assert.equal(data.status, 'commands');
  await expect(button(page, 'Enable commands')).toHaveCount(0);
}

function releasedFacts(id, facts) {
  for (const [key, value] of Object.entries(facts)) {
    if (key.endsWith('_ref')) assert.match(value, /^[a-f0-9]{40,64}$/);
  }
  switch (id) {
    case 'C075': return assert.deepEqual([facts.quantity, facts.unit], ['2', 'pane']);
    case 'C176':
      assert.deepEqual(Object.keys(facts).sort(), ['plot_ref','receipt_ref','received_at','sample_ref']);
      return assert.match(JSON.stringify(facts.received_at), /2026-01-01T14:00:00/);
    case 'C253': return assert.deepEqual([facts.quantity, facts.unit, facts.print_size], ['3','prints','A4']);
    case 'C260': return assert.deepEqual([facts.quantity, facts.unit], ['5','copies']);
    case 'C281': return assert(facts.due_date >= new Date().toISOString().slice(0, 10));
    default: assert.fail('Unknown evidence workflow');
  }
}

async function authorityJourney(ctx) {
  const { owner: { page }, reviewer, row: seed, action, route, base, enter, fixture,
    layout, mobile, desktop, expect, step } = ctx;
  const row = page.locator('details.su-scope').filter({ has: page.getByTestId('suite-setup-' + route) });
  step('map issued evidence');
  await button(row, 'Review a new mapping').click();
  const records = row.locator('select:not([disabled])');
  for (const index of [0, 1]) {
    const select = records.nth(index);
    await expect(select.locator('option')).toHaveCount(2);
    await select.selectOption({ index: 1 });
  }
  await consent(row, /I confirm both installations cover/);
  await button(row, 'Select required fields').click();
  await row.getByLabel('Site time zone').fill('Australia/Sydney');
  // Browser and PHP offsets can differ. Set the input using the device's wall clock.
  const expiry = await page.evaluate(() => {
    const date = new Date(Date.now() + 30 * 60000);
    return new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
  });
  await row.getByLabel(/Access ends/).fill(expiry);
  const reviewerPicker = row.getByLabel('Independent reviewer');
  await expect(reviewerPicker).toHaveValue('');
  await expect(reviewerPicker.locator('option')).toHaveCount(2);
  await reviewerPicker.selectOption(String(fixture.reviewer));
  await row.getByLabel('Decision reference').fill(seed.setup.evidence);
  if (route === 'C075') await consent(row, /I checked the accounting period is open/);
  if (['C176','C253','C260'].includes(route)) await consent(row, /I approve sharing the selected private references/);
  await consent(row, /I agree to an inbox review/);
  await expect(button(row, 'Preview mapping')).toBeDisabled();
  await consent(row, /I checked the original release documentation/);
  const mapping = await approveMapping(ctx, row, true);
  assert.equal(mapping.body.reviewerId, fixture.reviewer);
  assert.equal(mapping.body.confirmedRelease, true);
  assert.equal(mapping.body.reviewOnly, true);
  const fields = mapping.preview.reviewFields;
  releasedFacts(route, fields);

  step('independent viewer before proposal');
  const address = new URL(await row.getByLabel('Reviewer link').inputValue());
  assert.equal(address.origin, base);
  assert(address.pathname.endsWith('/review/' + mapping.link.linkId));
  const member = reviewer.page;
  await member.setViewportSize(mobile);
  const inspect = async trigger => (await observe(member, '/workspace', 'inspect', trigger)).data.state;
  const waiting = await inspect(() => enter(reviewer, address.pathname, fixture.reviewerEmail, fixture.reviewerPassword));
  assert.equal(waiting.requestStatus, 'unsent');
  assert.equal(waiting.canRespond, false);
  assert.deepEqual(waiting.references, []);
  assert.equal(waiting.decisionToken, null);
  await expect(member.getByText('Waiting for the source app to send a request')).toBeVisible();
  await enable(ctx, row, true);
  step('send proposal');
  const send = await observe(page, '/workspace', 'propose', () => button(page, 'Send for review').click());
  assert.equal(send.body.confirm, mapping.digest);
  assert.equal(send.data.status, 'review');
  await expect(page.getByText('Waiting for independent review')).toBeVisible();
  await expect(page.getByLabel('Reviewer link')).toHaveValue(address.href);
  step('deny review by sender');
  await page.goto(address.href);
  await expect(page.getByText(/review is unavailable|Access required/)).toBeVisible();
  await expect(button(page, 'Approve for follow-up')).toHaveCount(0);

  step('review exact approved references');
  const pending = await inspect(() => member.reload());
  assert.equal(pending.requestStatus, 'review');
  assert.equal(pending.canRespond, true);
  assert.deepEqual(pending.references, [fields]);
  assert(pending.decisionToken);
  await expect(member.getByText('Review this request', { exact: true })).toBeVisible();
  await expect(button(member, 'Approve for follow-up')).toBeDisabled();
  await layout(member, mobile, 'recipient-mobile');
  const decline = action === 'decline';
  const op = decline ? 'decline' : 'acknowledge';
  const status = decline ? 'rejected' : 'reviewed';
  step('independent decision');
  if (decline) {
    await member.getByText('Decline request', { exact: true }).click();
    await member.getByLabel('Reason', { exact: true }).selectOption('duplicate');
  } else {
    await consent(member, /I independently verified the evidence/);
  }
  const decision = await observe(member, '/workspace', op, () =>
    button(member, decline ? 'Confirm decline' : 'Approve for follow-up').click());
  assert.equal(decision.body.confirm, pending.decisionToken);
  if (!decline) assert.equal(decision.body.manualApproval, true);
  assert.equal(decision.data.status, status);
  step('reopen independent decision');
  const confirmation = member.getByText(decline ? 'Declined' : 'Accepted for follow-up', { exact: true });
  // The decision triggers an immediate background inspect. Let it settle
  // before observing a separate request from a new document.
  await expect(confirmation).toBeVisible();
  await member.setViewportSize(desktop);
  const saved = await inspect(() => member.reload());
  assert.equal(saved.requestStatus, status);
  assert.equal(saved.canRespond, false);
  await expect(button(member, 'Approve for follow-up')).toHaveCount(0);
  await expect(confirmation).toBeVisible();
  await layout(member, desktop, 'recipient-desktop');
  return { fields: Object.keys(fields).sort(), beforeSend: 'withheld', sender: 'denied', decision: status,
    persisted: true, operation: 'independent review only' };
}

module.exports = { authorityJourney, observe, approveMapping, enable, button, consent };
