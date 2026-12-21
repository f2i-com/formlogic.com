/**
 * From formlogic/ui run node scripts/qualify-quarry-browser.mjs PATH_TO_COMPILED_QUARRY_ARCHIVE.
 * Serving the actual pack detail React UI, native PHP sandbox and guest frame stays entirely on loopback.
 */
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { mkdirSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { basename, resolve, join } from 'node:path';
import { chromium } from 'playwright';
import { createServer } from 'vite';

const slug = 'fl-112-quarry-weighbridge-dockets';
const archive = resolve(process.argv[2] || '');
assert.equal(basename(archive), slug + '.softn', 'Pass a trusted compiled FL-112 archive.');
const listing = {
  ...JSON.parse(readFileSync('src/data/starter-catalog.json', 'utf8'))[0],
  slug, id: 'softn-pack-' + slug, itemType: 'softn_app', bundledSoftnPack: true, demoEnabled: true,
  name: 'Quarry Weighbridge & Customer Dockets',
  description: 'Weigh trucks, issue customer dockets and reconcile aggregate dispatches by product, truck and account.',
  category: 'Mining, quarrying & heavy industry', tags: ['quarry', 'dispatch'], appCount: 2, formCount: 1,
  formTitles: ['Dockets'], appNames: ['Quarry Weighbridge', 'Docket reports'],
  sourceVisibility: 'open', installation: { runtime: 'php', modes: ['bundle', 'softn_only','link_forms'], revision: 'v1' },
};
const output = resolve('test-results/quarry-browser');
mkdirSync(output, { recursive: true });
const root = mkdtempSync(join(tmpdir(), 'fl-quarry-'));
const key = randomBytes(32).toString('hex');
const host = '127.0.0.1';
process.env.VITE_API_URL = '/api';
process.env.VITE_API_PROXY_TARGET = 'off';
process.env.VITE_PILOT_METRICS = '0';
const server = await createServer({ server: { host, port: 4392, strictPort: true }, logLevel: 'error' });
let browser;
try {
  await server.listen();
  const origin = 'http://' + host + ':4392';
  function invoke(action) {
    return JSON.parse(execFileSync('php', ['../backend/tests/Qualification/quarryBrowser.php'], {
      env: { ...process.env, QUARRY_ARCHIVE: archive, QUARRY_RUN_DIR: root, QUARRY_RUN_KEY: key },
      input: JSON.stringify({ origin, ...action }), encoding: 'utf8', maxBuffer: 4_000_000, timeout: 60_000,
    }));
  }
  browser = await chromium.launch();
  for (const width of [1440,390]) {
    const page = await browser.newPage({ serviceWorkers: 'block', viewport: { width, height: 1180 }, reducedMotion:'reduce' });
    const demo = '/api/packs/catalog/' + slug + '/demo/';
    const errors = [];
    page.on('pageerror', () => errors.push('page error'));
    let starts = 0;
    let failFirstScript = width === 1440;
    await page.route('**/*', async route => {
      const request = route.request();
      const url = new URL(request.url());
      const path = url.pathname;
      if (url.origin !== origin) return route.abort();
      if (!path.startsWith('/api/')) return route.continue();
      if (path === '/api/auth/me') return route.fulfill({ status:401, json:{ message:'Sign in' } });
      if (path === '/api/packs/catalog/' + slug) return route.fulfill({ json:{ pack:listing } });
      if (path === demo + 'session') {
        starts++;
        const result = invoke({ route:'session' });
        assert.equal(result.seedStatus, 'ready');
        assert.equal(result.frameSignal, 1);
        return route.fulfill({ json:result });
      }
      const headers = { 'access-control-allow-origin': '*', 'cache-control':'no-store' };
      if (path.startsWith(demo + 'frame/')) {
        const [token, ...parts] = path.slice((demo + 'frame/').length).split('/');
        if (failFirstScript && parts.join('/') === 'app.js') {
          failFirstScript = false;
          return route.fulfill({status:503, headers, contentType:'text/plain', body:'Temporary fixture failure'});
        }
        const result = invoke({ route:'frame', token, path:parts.join('/') });
        return route.fulfill({ status:result.status, contentType:result.contentType, headers, body:result.body });
      }
      if (path === demo + 'request') {
        const payload = JSON.parse(request.postData());
        const result = invoke({ route:'request', payload });
        assert.equal(result.status, 200);
        return route.fulfill({ status:result.status, headers, json:result.body });
      }
      return route.fulfill({ json:{ apps:[], forms:[], packs:[], ratings:[], notices:[], installations:[] } });
    });
    await page.goto(origin + '/packs/' + slug);
    const panel = page.getByRole('region', { name:'Interactive live sandbox' });
    const launch = panel.getByRole('button', { name:'Launch Live Sandbox' });
    await launch.waitFor();
    assert.equal(starts, 0);
    await launch.press('Enter');
    if (width === 1440) {
      await panel.getByRole('button', {name:'Reload viewer'}).click({timeout:30000});
      assert.equal(failFirstScript, false);
    }
    const frame = panel.frameLocator('iframe');
    await frame.locator('#nav-reconciliation').click({timeout: 50000});
    await panel.getByRole('button', {name:/Try a task/}).press('Enter');
    const recon = frame.locator('#tab-reconciliation');
    const text = await recon.innerText();
    assert.match(text, /AUD/);
    assert.doesNotMatch(text, /USD/);
    assert.match(text, /4,?857\.60/);
    assert.match(text, /3,?590\.40/);
    assert.match(text, /1,?267\.20/);
    assert.match(text, /100(\.0+)? t/);
    assert.equal(starts, 1);
    assert.equal(await panel.getByRole('alert').count(), 0);
    assert.deepEqual(errors, []);
    await panel.evaluate(element => element.scrollIntoView({ block:'center', behavior:'instant' }));
    await panel.screenshot({ path:join(output, 'quarry-' + width + '.png') });
    // Test the pack's print stylesheet in the guest frame. The host shell itself hides unauthorised
    // print content and the sandbox deliberately lacks permission to open a system dialog.
    const guest = page.frames().find(f => f.url().includes(demo + 'frame/'));
    assert.ok(guest);
    await page.emulateMedia({ media:'print' });
    assert.ok(await guest.evaluate(() => window.matchMedia('print').matches));
    assert.match(await guest.locator('#tab-reconciliation').innerText(), /4,?857\.60/);
    console.log('FL-112 ' + width + 'px screen and guest print-media DOM totals verified');
    await page.close();
  }
} finally {
  await browser?.close();
  await server.close();
  rmSync(root, { recursive:true, force:true });
}
