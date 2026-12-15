// From formlogic/ui, point PREVIEW_ORIGIN at a local build with the seeded demo.
// --landing, --docs, --doctor and --examples can be run independently.
import { chromium } from '@playwright/test';
import { fileURLToPath } from 'node:url';
import { resolve } from 'node:path';
import { mkdir } from 'node:fs/promises';

const ui = fileURLToPath(new URL('../', import.meta.url));
const origin = new URL(process.env.PREVIEW_ORIGIN || 'http://127.0.0.1:5173');
if (!['127.0.0.1', 'localhost', '[::1]'].includes(origin.hostname)) throw new Error('Use a local FormLogic installation.');
const output = resolve(ui, '../../docs/images');
const screens = resolve(ui, 'public/screenshots');
await mkdir(resolve(output, 'packs'), { recursive: true });
await mkdir(screens, { recursive: true });
const enabled = name => process.argv.length === 2 || process.argv.includes('--' + name);
const browser = await chromium.launch({ channel: process.env.PREVIEW_CHANNEL || undefined });

async function openSite(width = 1440, height = 960) {
  const ctx = await browser.newContext({
    baseURL: origin.origin, serviceWorkers: 'block', reducedMotion: 'reduce',
    viewport: { width, height },
  });
  await ctx.route('**/*', route => {
    const request = new URL(route.request().url());
    if (request.origin === origin.origin || ['data:', 'blob:'].includes(request.protocol)) return route.continue();
    return route.abort();
  });
  const page = await ctx.newPage();
  page.setDefaultTimeout(16000);
  return page;
}

async function capture(page, ...files) {
  await page.evaluate(() => document.fonts.ready);
  await page.waitForTimeout(450);
  for (const path of files) {
    await page.screenshot({ path, animations: 'disabled' });
    console.log(path);
  }
}

async function landing() {
  const page = await openSite(1440, 1360);
  await page.goto('/');
  await page.getByRole('heading', { level: 1 }).waitFor();
  await page.locator('.fl-intro__art img, .fl-tour-image img').evaluateAll(imgs => Promise.all(imgs.map(img => img.decode())));
  await capture(page, resolve(output, 'landing.png'));
  await page.context().close();
}

async function documentation() {
  for (const [name, width, height] of [['desktop', 1440, 950], ['mobile', 390, 844]]) {
    const page = await openSite(width, height);
    await page.goto('/docs');
    await page.getByRole('heading', { name: 'FormLogic documentation' }).waitFor();
    await page.getByRole('link', { name: /^Create a form/ }).first().waitFor();
    await capture(page, resolve(output, 'docs-' + name + '.png'));
    await page.context().close();
  }
}

async function doctor() {
  const page = await openSite();
  // Only the local React build is real here. Never photograph a host's configuration.
  const user = { id: 'review', email: 'review@example.test', name: 'Site administrator', isAdmin: true, mfaEnabled: true };
  const fixtures = {
    '/auth/me': { user }, '/admin/overview': { stats: {}, maintenance: { enabled: false } },
    '/forms': { forms: [] }, '/apps': { apps: [] }, '/notices': { notices: [] },
    '/health/deep': { status: 'ok', timestamp: new Date().toISOString(), checks: {
      database: { ok: true, critical: true, detail: 'Database connection ready' },
      sandboxRuntime: { ok: true, critical: true, detail: 'ZIPP runtime launcher and shared prelude available' },
      storage: { ok: true, critical: true, detail: 'Upload directory is writable' },
      scheduled_backup: { ok: true, critical: false, detail: 'No scheduled backup yet', warning: 'Set up a daily backup schedule.' },
    } },
  };
  await page.route('**/api/**', route => route.fulfill({ json: fixtures[new URL(route.request().url()).pathname.slice(4)] ?? {} }));
  await page.goto('/admin/doctor');
  await page.getByText('All critical checks passing', { exact: false }).first().waitFor();
  await capture(page, resolve(output, 'doctor.png'));
  await page.context().close();
}

async function examples() {
  const page = await openSite();
  const catalog = await (await page.request.get('/api/demo/apps')).json();
  await page.goto('/demo');
  await page.waitForURL('**/dashboard');
  const forms = await (await page.request.get('/api/forms')).json();
  const example = forms.forms.find(form => form.title === 'Site photo report' && form.logicScript);
  if (!example) throw new Error('Seed the demo forms first.');
  await page.goto('/builder/' + encodeURIComponent(example.id));
  await page.locator('button').filter({ hasText: /^Script$/ }).first().click();
  await page.getByRole('dialog').first().waitFor();
  await page.waitForTimeout(1000);
  await capture(page, resolve(screens, 'script-editor.png'));

  for (const key of ['brewdesk', 'counterflow', 'fitstudio', 'fleetflow', 'ohs', 'plumbing', 'salon', 'stayready']) {
    const app = catalog.apps.find(entry => entry.catalogSlug?.startsWith(key + '-'));
    if (!app) throw new Error('No seeded demo for ' + key);
    await page.goto('/app/' + encodeURIComponent(app.slug));
    await page.locator('svg.recharts-surface').first().waitFor();
    const dismiss = page.getByRole('button', { name: 'Got it', exact: true }).first();
    if (await dismiss.isVisible()) await dismiss.click();
    await page.waitForTimeout(1100);
    const names = [resolve(output, 'packs', key + '.png')];
    if (key === 'plumbing') names.push(resolve(screens, 'app-dashboard.png'));
    await capture(page, ...names);
  }
  await page.context().close();
}

try {
  if (enabled('landing')) await landing();
  if (enabled('docs')) await documentation();
  if (enabled('doctor')) await doctor();
  if (enabled('examples')) await examples();
} finally {
  await browser.close();
}
