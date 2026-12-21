// Run from formlogic/ui. Separate Vite config intentionally has no proxy or service worker.
import { chromium, expect } from '@playwright/test';
import { createServer } from 'vite';
import { resolve } from 'node:path';
import { mkdir, readFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';

const here = fileURLToPath(new URL('.', import.meta.url));
const out = resolve(here, '../../../../docs/workspace/evidence');
const mock = resolve(here, 'mock.ts');

// Extend only this harness's in-memory API. Both exports need the token from
// the current inspection and must fetch a fresh, narrowed page from the fixture.
async function prepareReports() {
  const { api } = await import('/scripts/workspace-ui/mock.ts');
  const { config } = await import('/scripts/workspace-ui/fixtures.ts');
  const workspace = api.workspace;
  let token;
  let revision = 0;
  api.workspace = async (app, body) => {
    if (body?.operation === 'export') {
      if (!token || body.confirm !== token || app !== config.source || body.link !== config.id ||
          body.revision !== config.revision || body.eventCursor !== '' || !['csv','print'].includes(body.format)) {
        return { error: 'Review this page again', code: 'report_changed' };
      }
      const { data } = await workspace(app, { operation: 'inspect', link: config.id, revision: config.revision });
      const events = data.events.map(({id, resource_id, kind, code, date, quantityKg, receipt, status, failure_code}) =>
        ({id, resource_id, kind, code, date, quantityKg, receipt, status, failure_code}));
      await window.recordReportRelease(body.format);
      return { data: { events, asOf: data.asOf, expiresAt: null, partial: false } };
    }
    const result = await workspace(app, body);
    if (body?.operation === 'preview') result.data.ownerExport = true;
    if (body?.operation === 'inspect' && result.data.owner) {
      token = 'fixture-page-' + ++revision;
      result.data.reportToken = token;
    }
    return result;
  };
}

const server = await createServer({
  root: resolve(here, '../..'), configFile: false, envDir: false, publicDir: false,
  esbuild: { jsx: 'automatic' }, cacheDir: 'node_modules/.vite-workspace-fixture',
  optimizeDeps: { entries: ['scripts/workspace-ui/entry.tsx'] },
  server: { host: '127.0.0.1', port: 0, hmr: false },
  resolve: { alias: { '../../lib/api': mock, '../../lib/pilotMetrics': mock } },
});
let browser;
try {
  await server.listen();
  const base = 'http://127.0.0.1:' + server.httpServer.address().port;
  browser = await chromium.launch();
  if (process.argv.includes('--capture')) await mkdir(out, {recursive:true});
  const capture = async (page, name) => {
    if (process.argv.includes('--capture')) await page.screenshot({ path: resolve(out, 'connections-'+name+'.png'), fullPage: true });
  };
  for (const width of [360,390,768,1440]) {
    const page = await browser.newPage({ viewport: { width, height: 860 }, timezoneId: 'Australia/Sydney', locale: 'en-AU' });
    const failures = [];
    const releases = [];
    await page.exposeFunction('recordReportRelease', format => { releases.push(format); });
    page.on('pageerror', error => failures.push(error.message));
    await page.route('**/*', route => {
      const url = new URL(route.request().url());
      if (url.origin === base && !url.pathname.startsWith('/api/')) return route.continue();
      failures.push(url.pathname);
      return route.abort();
    });
    await page.emulateMedia({ reducedMotion:'reduce', colorScheme:width===360?'dark':'light' });
    await page.goto(base+'/scripts/workspace-ui/');
    await page.evaluate(prepareReports);
    if (width===360) await page.evaluate(() => document.documentElement.classList.add('dark'));
    const button = name => page.getByRole('button', { name });
    const enter = async (key='Enter') => page.keyboard.press(key);
    const fits = async stage => {
      const extra = await page.evaluate(() => document.documentElement.scrollWidth - innerWidth);
      expect(extra, stage+' at '+width+'px').toBe(0);
    };
    await expect(button('Manage connections')).toBeVisible({timeout:15000});
    await enter('Tab');
    await expect(button('Manage connections')).toBeFocused();
    await enter();
    await page.getByLabel(/^Business/).selectOption('business-a');
    await page.getByLabel(/^Receiving app/).focus();
    await enter('ArrowDown');
    await expect(page.getByLabel(/^Receiving app/)).toHaveValue('stock');
    await page.getByLabel(/^Product/).selectOption('product-07');
    await page.getByLabel(/^Source stockpile/).selectOption('pile-01');
    await page.getByLabel(/^Outbound holding pile/).selectOption('pile-02');
    await expect(button('Preview mapping')).toBeDisabled();
    await button('Select required fields').click();
    await button('Preview mapping').focus();
    await enter();
    await expect(page.getByRole('heading',{name:/Check permissions/})).toBeFocused();
    await expect(button('Connect read-only')).toBeDisabled();
    await enter('Tab');
    await expect(page.getByText('Permitted fields and units')).toBeFocused();
    await enter();
    await expect(page.getByText('net_kg · whole kg',{exact:true})).toBeVisible();
    await enter();
    await enter('Tab');
    await expect(page.getByRole('checkbox')).toBeFocused();
    await enter('Space');
    await expect(button('Connect read-only')).toBeEnabled();
    await fits('wizard');
    if (width>=768) {
      await page.evaluate(() => { document.body.style.zoom = '2'; });
      await fits('200% CSS zoom');
      await page.evaluate(() => { document.body.style.zoom = ''; });
    }
    if (width===390 || width===1440) await capture(page,'preview-'+width);
    await enter('Escape');
    await expect(button('Manage connections')).toBeFocused();
    await enter();
    await button(/Outbound stock transfer/).click();
    await expect(page.getByText('82.000 t',{exact:true})).toBeVisible();
    await button('Review transfer').click();
    await expect(button(/Confirm deduction/)).toBeVisible();
    await fits('transfer');
    if (width===360) await capture(page,'transfer-'+width);
    await page.getByText(/Reconciliation report/).click();
    const table = page.locator('table');
    const shown = await table.locator('tr').allTextContents();
    await expect(table.getByRole('row',{name:/Net dispatched/})).toContainText('7.251 t');
    await expect(button('Download CSV')).toBeEnabled();
    const [download] = await Promise.all([page.waitForEvent('download'), button('Download CSV').click()]);
    expect(download.suggestedFilename()).toBe('reconciliation.csv');
    const csv = await readFile(await download.path(),'utf8');
    expect(csv).toContain('"WB-1048","doc-1048"');
    expect(csv).toContain('"Net dispatched","","","","7.251 t"');
    expect(csv).toContain('"WB-1047","doc-1047","M-172","2026-12-15","−3.150 t"');
    await expect(table.getByRole('row',{name:/M-172/})).toContainText('−3.150 t');
    await fits('report');
    // Suppress only the OS dialog. Exercise the real isolated report mount and print styles.
    await page.evaluate(() => { window.print = () => { document.body.dataset.printed = 'yes'; }; });
    await button('Print report').click();
    await page.waitForSelector('body[data-printed="yes"]');
    expect(releases).toEqual(['csv','print']);
    await page.emulateMedia({media:'print'});
    await expect(page.getByRole('columnheader',{name:'Trace'})).toBeVisible();
    await expect(button('Print report')).toBeHidden();
    await expect(page.getByText('Net dispatched').filter({visible:true})).toBeVisible();
    expect(await page.locator('#fl-print-root tr').allTextContents()).toEqual(shown);
    const clipped = await page.locator('#fl-print-root table').evaluate(t => t.scrollWidth > t.parentElement.clientWidth+1);
    expect(clipped).toBe(false);
    if (width===768) {
      if (process.argv.includes('--capture')) await page.locator('#fl-print-root').screenshot({path:resolve(out,'connections-print-768.png')});
      const pdf = await page.pdf({format:'A4',printBackground:true});
      expect(pdf.length).toBeGreaterThan(1000);
    }
    console.log(width,'keyboard and layout pass. Print table overflow:',clipped);
    expect(failures).toEqual([]);
    await page.close();
  }
} finally {
  await browser?.close();
  await server.close();
}
