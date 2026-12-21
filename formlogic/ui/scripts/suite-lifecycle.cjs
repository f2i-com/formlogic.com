// Destructive-looking changes in this file only run against the synthetic owner
// and isolated disposable host created by suite-browser.py.
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { expect } = require('@playwright/test');

module.exports = async function checkLifecycle({
  page, entry, home, suite, backend, catalogue, api, installed, button, confirm, checkpoint, fits, screenshot,
}) {
  const original = home.apps.map(a => a.appId).sort();
  const link = name => page.getByRole('link', { name, exact: true });
  const check = (changed, state) => {
    assert.equal(changed.state, state);
    assert.equal(changed.installationId, home.installationId);
    assert.equal(changed.businessId, home.businessId);
    assert.equal(changed.siteId, home.siteId);
    assert(changed.connections.every(r => !r.enabled && !r.linkId && !r.grantedFields?.length));
  };
  async function retained() {
    const { apps } = await api('/apps');
    assert(original.every(id => apps.some(a => a.id === id)));
  }
  entry.lifecycle = [];
  let revision = home.revision;
  async function change(label, state = 'active', approval) {
    if (approval) {
      await expect(button(label)).toBeDisabled();
      await page.getByRole('checkbox', { name: approval }).check();
    }
    await expect(button(label)).toBeEnabled();
    await fits();
    const changed = await confirm(label, suite.name);
    check(changed, state);
    assert.equal(changed.revision, ++revision);
    if (label === 'Apply changes') {
      assert.equal(changed.apps.length, original.length - 1);
      await retained();
    } else if (state === 'detached') {
      assert.deepEqual(changed.apps, []);
      await retained();
    } else {
      assert.deepEqual(changed.apps.map(a => a.appId).sort(), original);
      if (state === 'active') installed(changed, suite);
    }
    entry.lifecycle.push(label);
    checkpoint();
    return changed;
  }

  // Queue a real upgrade, then stop it before any step can run.
  await link('Upgrade suite').click();
  await button('Upgrade suite').click();
  await page.waitForURL('**/suite-jobs/*');
  const jobPath = new URL(page.url()).pathname;
  await button('Stop after current step').click();
  await expect(page.getByText(/Stopping after the current step/)).toBeVisible();
  const result = execFileSync('php', ['-d', 'memory_limit=512M', 'bin/suite-worker.php', '--cancel-only'],
    { cwd: backend, windowsHide: true, timeout: 120000, encoding: 'utf8' });
  assert.equal(JSON.parse(result).cancelSteps, 1);
  await page.reload();
  await expect(page.getByText(/Installation stopped/)).toBeVisible();
  assert.equal((await api(jobPath)).state, 'cancelled');
  await link('Open suite home').click();
  await expect(page.locator('.su-title h1')).toHaveText(suite.name);
  const current = await api(new URL(page.url()).pathname);
  check(current, 'active');
  assert.equal(current.revision, revision);
  assert.deepEqual(current.apps.map(a => a.appId).sort(), original);
  entry.lifecycle.push('Cancelled queued upgrade');

  await link('Upgrade suite').click();
  await change('Upgrade suite');
  await page.setViewportSize({ width: 390, height: 844 });
  await link('Change workflows').click();
  const app = home.apps.find(a => a.id !== home.home);
  await page.getByRole('checkbox', { name: 'Include ' + catalogue.apps[app.id].name, exact: true }).uncheck();
  await page.getByRole('checkbox', { name: /checked the missing apps/ }).check();
  const edited = await change('Apply changes');
  assert.deepEqual(edited.exclude, [app.id]);
  assert(!edited.apps.some(a => a.id === app.id));
  assert(!edited.connections.some(r => [r.source, r.destination].includes(app.id)));

  await link('Previous changes').click();
  await expect(page.locator('.su-title h1')).toHaveText('Installation history');
  await page.reload();
  await page.locator('.su-item').filter({ hasText: 'Install · Revision 1' }).getByRole('link', { name: 'Preview restore' }).click();
  await expect(page.locator('.su-title h1')).toHaveText('Restore an earlier selection');
  await screenshot(suite.id + '-restore');
  await change('Restore selection', 'active', /Restore this earlier selection/);
  await link('Pause suite').click();
  await change('Pause suite', 'paused', /Pause this suite/);
  await link('Resume suite').click();
  await change('Resume suite', 'active', /Resume suite setup/);
  await page.setViewportSize({ width: 1440, height: 910 });
  await link('Detach suite').click();
  await change('Detach suite', 'detached', /Detach this suite/);
  await expect(page.locator('.su-title')).toContainText('Suite detached');
  await link('Resume suite').click();
  await change('Resume suite', 'active', /Resume suite setup/);
  await fits();
};
