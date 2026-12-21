// Only called by suite-browser.cjs after its disposable account and host checks.
const assert = require('node:assert/strict');
const { readFileSync, writeFileSync, mkdirSync } = require('node:fs');
const { join } = require('node:path');
const { createHash } = require('node:crypto');
const { expect } = require('@playwright/test');

// SoftN's guest UI lives in a closed shadow root. Chromium exposes its
// accessibility tree without modifying the sandbox or its application code.
async function openGuest(page, id, app, lead, screenshots, screenshot) {
  const guest = page.locator('iframe[sandbox]');
  await expect(guest).toBeVisible({ timeout: 35000 });
  const session = await page.context().newCDPSession(page);
  try {
    for (const width of [1440, 390]) {
      await page.setViewportSize({ width, height: 910 });
      await expect.poll(async () => {
        const box = await guest.boundingBox();
        return !!box && box.width >= width * .95 && box.height > 300;
      }, { message: 'Guest viewport too small for ' + app.id }).toBe(true);
      await expect.poll(async () => {
        const { frameTree } = await session.send('Page.getFrameTree');
        if (frameTree.childFrames?.length !== 1) return 'Waiting for the guest frame';
        const frameId = frameTree.childFrames[0].frame.id;
        const { nodes } = await session.send('Accessibility.getFullAXTree', { frameId });
        const buttons = nodes.filter(n => n.role?.value === 'button' && n.name?.value?.trim()
          && !['Start again', 'Reload', 'Try again'].includes(n.name.value.trim())).length;
        const content = nodes.filter(n => n.role?.value === 'StaticText').map(n => n.name?.value || '').join(' ').trim();
        const stopped = / stopped: /i.test(content);
        if (!stopped && buttons > 0 && content.length > 50) return 'interactive';
        const diagnostics = { suite: id, app: app.id, width, buttons, textLength: content.length, stopped };
        if (screenshots) writeFileSync(join(screenshots, 'last-loading.json'), JSON.stringify(diagnostics));
        return JSON.stringify(diagnostics);
      }, { timeout: 45000, message: 'Interactive guest did not load for ' + app.id }).toBe('interactive');
      if (app.id === lead) await screenshot(id + '-lead-' + width);
    }
  } finally { await session.detach(); }
}

module.exports = async function checkHomes({ page, origin, backend, errors, screenshot, screenshots, consume, button }) {
  assert.equal(process.env.SUITES_DELIVERY, '0');
  const catalogue = JSON.parse(readFileSync(join(backend, 'resources/suites/catalogue.v1.json'), 'utf8'));
  const rows = Object.values(catalogue.suites);
  const ids = process.env.FORMLOGIC_TEST_INDUSTRIES ? process.env.FORMLOGIC_TEST_INDUSTRIES.split(',') : ['S16', 'S12', ...rows.map(s => s.id).filter(id => !['S16', 'S12'].includes(id))];
  assert.equal(new Set(ids).size, ids.length);
  assert(ids.every(id => rows.some(s => s.id === id)));
  const lifecycle = process.env.FORMLOGIC_TEST_LIFECYCLE === '1';
  const proof = {
    scope: 'Disposable MySQL. Core selection, consent boundary, installed app opening, responsive home and repair. No business transaction.',
    pins: createHash('sha256').update(readFileSync(join(backend, 'resources/suites/pack-pins.json'))).digest('hex'),
    widths: [390, 1440], lifecycle, cases: [],
  };
  if (screenshots) mkdirSync(screenshots, { recursive: true });
  function checkpoint() {
    if (screenshots) writeFileSync(join(screenshots, 'homes.json'), JSON.stringify(proof, null, 2) + '\n');
  }
  let confirmations = 0;
  const violations = [];
  page.on('request', request => {
    const url = new URL(request.url());
    if (request.method() === 'GET') return;
    if (/^\/api\/suite-plans\/[^/]+\/install$/.test(url.pathname)) ++confirmations;
    if (/^\/api\/suite-installations\/[^/]+\/(?:review|setup)$/.test(url.pathname)) violations.push('unexpected permission request');
  });
  async function fits() {
    assert(await page.locator('.su').evaluate(root => root.scrollWidth <= root.clientWidth + 1 && document.documentElement.scrollWidth <= innerWidth + 1));
    assert.deepEqual(errors, []);
    assert.deepEqual(violations, []);
  }
  const api = async path => {
    const response = await page.request.get(origin + '/api' + path);
    assert.equal(response.status(), 200, path.split('/')[1]);
    return response.json();
  };
  async function confirm(label, name) {
    const before = confirmations;
    const request = page.waitForResponse(r => /\/suite-plans\/[^/]+\/install$/.test(r.url()));
    await button(label).click();
    const response = await request;
    assert.equal(response.status(), 202, label);
    await consume(name);
    assert.equal(confirmations, before + 1);
    const path = new URL(page.url()).pathname;
    return api(path);
  }
  function installed(home, suite) {
    assert.equal(home.slug, suite.slug);
    assert.equal(home.siteId, 'North');
    assert.equal(home.state, 'active');
    assert.deepEqual(home.apps.map(a => a.id).sort(), [...suite.core.apps].sort());
    assert.deepEqual(home.connections.map(a => a.id).sort(), [...suite.core.routes].sort());
    assert(home.connections.every(r => !r.enabled && !r.linkId && !r.grantedFields?.length));
    assert.equal(new Set(home.apps.map(a => a.appId)).size, suite.core.apps.length);
  }
  for (const id of ids) {
    const suite = rows.find(s => s.id === id);
    const entry = { suite: id, opened: [], widths: [], repaired: false, elapsedMs: {} };
    const began = Date.now();
    proof.cases.push(entry);
    try {
      await page.setViewportSize({ width: 390, height: 844 });
      const planned = page.waitForResponse(r => r.url() === origin + '/api/suite-plans');
      await page.goto(origin + '/suites/' + suite.slug);
      if (proof.cases.length === 1) {
        await page.getByLabel('Business name').fill('Example operations');
        await page.getByLabel('Site name or code').fill('North');
        await button('Check workspace').click();
      }
      const response = await planned;
      assert.equal(response.status(), 201);
      const plan = await response.json();
      entry.elapsedMs.navigationToPlan = Date.now() - began;
      assert.deepEqual(plan.selection.selections, [id]);
      assert.deepEqual(plan.blockers, []);
      assert.equal(plan.siteId, 'North');
      assert.equal(plan.charges, 0);
      await expect(button('Install suite')).toBeEnabled();
      await fits();
      const confirmAt = Date.now();
      const home = await confirm('Install suite', suite.name);
      entry.elapsedMs.confirmationToHome = Date.now() - confirmAt;
      installed(home, suite);
      const url = page.url();
      for (const width of proof.widths) {
        await page.setViewportSize({ width, height: 910 });
        await page.reload();
        await expect(page.locator('.su-title h1')).toHaveText(suite.name);
        await expect(page.locator('.su-shortcuts [data-suite-app]')).toHaveCount(home.apps.length);
        await expect(page.locator('.su-tiles h2')).toHaveText(home.tiles.map(t => String(t.value ?? 'Unavailable')));
        await fits();
        await screenshot(id + '-home-' + width);
        await button('Review connections').click();
        await expect(page.locator('.su-scope')).toHaveCount(home.connections.length);
        await fits();
        await page.getByText('Back to suite home', { exact: true }).click();
        entry.widths.push(width);
        checkpoint();
      }
      for (const app of home.apps) {
        assert(app.launchSlug, 'Home missing a verified installed app address');
        const link = page.locator('.su-shortcuts [data-suite-app="' + app.id + '"]');
        await expect(link).toHaveAttribute('href', '/app/' + encodeURIComponent(app.launchSlug) + '/native');
        await expect(link).toContainText(app.name);
        await link.click();
        await expect(page).toHaveURL(origin + '/app/' + encodeURIComponent(app.launchSlug) + '/native');
        await openGuest(page, id, app, home.home, screenshots, screenshot);
        assert.deepEqual(errors, []);
        entry.opened.push({ id: app.id, version: app.version });
        checkpoint();
        await page.goto(url);
      }
      await page.getByRole('link', { name: 'Repair suite', exact: true }).click();
      await expect(button('Repair suite')).toBeEnabled();
      const repaired = await confirm('Repair suite', suite.name);
      installed(repaired, suite);
      assert.equal(repaired.installationId, home.installationId);
      assert.deepEqual(repaired.apps.map(a => a.appId).sort(), home.apps.map(a => a.appId).sort());
      assert.deepEqual(errors, []);
      assert.deepEqual(violations, []);
      entry.repaired = true;
      if (lifecycle) {
        checkpoint();
        await require('./suite-lifecycle.cjs')({
          page, entry, home: repaired, suite, backend, catalogue, api, installed, button, confirm, checkpoint, fits, screenshot,
        });
      }
      entry.elapsedMs.total = Date.now() - began;
      checkpoint();
      console.log('PASS', id, home.apps.length, 'apps and', home.connections.length, 'ungranted connections.');
    } catch (error) {
      checkpoint();
      await screenshot(id + '-failure');
      throw error;
    }
  }
  assert.equal((await api('/suite-context')).installations.length, ids.length);
  assert.equal(confirmations, (lifecycle ? 10 : 2) * ids.length);
  console.log('PASS', ids.length, 'business homes with repair in', proof.widths, 'widths');
};
