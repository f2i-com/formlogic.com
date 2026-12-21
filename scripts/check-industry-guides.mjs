// Run explicitly against a disposable, fully staged deployment. Default output is
// non-sensitive route evidence only. A preview creates a temporary sandbox.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { parseArgs } from 'node:util';

const { chromium } = createRequire(new URL('../formlogic/ui/package.json', import.meta.url))('playwright');
const { values: { url, login } } = parseArgs({
  options: { url: { type: 'string' }, login: { type: 'boolean', default: false } },
});
assert(url, 'Use --url http://127.0.0.1:PORT against a disposable server');
const base = new URL(url);
assert(base.protocol === 'http:' && base.hostname === '127.0.0.1' && base.port
  && !base.username && !base.password && !base.search && !base.hash && base.pathname === '/',
'Expected a local origin with a port and no credentials or path');
if (login) {
  assert.equal(process.env.E2E_BASE_URL, base.origin, 'Set the disposable E2E_BASE_URL to match --url');
  assert(process.env.E2E_EMAIL && process.env.E2E_PASSWORD, 'Set disposable E2E account details');
}
const definitions = JSON.parse(readFileSync(new URL('../formlogic/backend/resources/catalogue-industries.json', import.meta.url)));
const previews = new Set(['mining', 'construction', 'hospitality', 'automotive']);
const results = [];
const browser = await chromium.launch({ channel: 'chrome' });
try {
  const context = await browser.newContext({ baseURL: base.origin, serviceWorkers: 'block' });
  await context.route('**/*', route => {
    const target = new URL(route.request().url());
    return target.origin === base.origin ? route.continue() : route.abort();
  });
  const get = path => context.request.get(path, { maxRedirects: 0, timeout: 30000 });
  const sitemap = await (await get('/sitemap.xml')).text();
  const root = await (await get('/api/industries')).json();
  assert.deepEqual(root.groups.map(group => group.slug).sort(), Object.keys(definitions).sort(), 'Incomplete staging inventory');
  assert.equal((await get('/industries/unknown')).status(), 404);
  assert.match((await get('/industries/mining?q=test')).headers()['x-robots-tag'], /noindex/);
  const page = await context.newPage();
  page.setDefaultTimeout(30000);
  const errors = [];
  page.on('pageerror', error => errors.push(error.name));
  for (const [industry, definition] of Object.entries(definitions)) {
    const path = '/industries/' + industry;
    const row = { industry, outcome: 'failed' };
    results.push(row);
    try {
      const directory = await (await get('/api' + path)).json();
      const apps = directory.selected.apps;
      const hero = apps[0].slug;
      assert(definition.listings.includes(hero) && /^[a-z0-9-]+$/.test(hero));
      assert.equal(apps[0].demoEnabled, true);
      const initial = await get(path);
      const html = await initial.text();
      assert.equal(initial.status(), 200);
      assert(html.includes('rel="canonical"') && html.includes('/packs/' + hero));
      assert(sitemap.includes('/industries/' + industry + '</loc>'));
      const detail = await get('/api/packs/catalog/' + hero);
      assert.equal(detail.status(), 200);
      assert.equal((await detail.json()).pack.slug, hero);
      Object.assign(row, { hero, apps: apps.length, initialHtml: initial.status(), detail: detail.status(), preview: 'not exercised' });
      if (previews.has(industry)) {
        await page.goto(path);
        const button = page.getByRole('button', { name: /^Try / }).first();
        await button.waitFor();
        assert.equal(await page.locator('iframe').count(), 0);
        await button.click();
        const frame = page.frameLocator('iframe[src*="/demo/frame/"]').first();
        await frame.locator('#root > *').first().waitFor();
        await frame.locator('body').evaluate(body => new Promise((resolve, reject) => {
          const ready = () => body.innerText.trim().length > 150;
          if (ready()) return resolve();
          const observer = new MutationObserver(() => {
            if (ready()) { observer.disconnect(); clearTimeout(timer); resolve(); }
          });
          const timer = setTimeout(() => { observer.disconnect(); reject(new Error('No app content')); }, 20000);
          observer.observe(body, { childList: true, subtree: true, characterData: true });
        }));
        await page.getByRole('button', { name: 'Close preview' }).click();
        row.preview = 'rendered';
      }
      row.outcome = 'passed';
    } catch (error) {
      row.failure = error.name;
      process.exitCode = 1;
    }
  }

  if (login) {
    await page.goto('/industries/mining?q=quarry&view=list');
    await page.getByRole('link', { name: 'Install options' }).click();
    await page.getByRole('button', { name: 'Sign in to install' }).first().click();
    await page.waitForURL(location => location.origin === base.origin && location.pathname === '/login');
    try {
      await page.locator('input[type=email]').fill(process.env.E2E_EMAIL);
      await page.locator('input[type=password]').fill(process.env.E2E_PASSWORD);
      await page.locator('button[type=submit]').click();
    } catch {
      throw new Error('The disposable login form could not be submitted');
    }
    await page.getByRole('button', { name: 'Back to industry', exact: true }).click();
    await page.waitForURL('**/industries/mining?q=quarry&view=list');
    console.error('Signed-in return preserved both filters');
  }
  assert.equal(errors.length, 0, 'A page script failed');
} finally {
  console.log(JSON.stringify(results, null, 2));
  await browser.close();
}
